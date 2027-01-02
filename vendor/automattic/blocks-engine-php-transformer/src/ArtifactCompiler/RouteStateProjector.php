<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssElementCandidateIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationDiscovery;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\RenderEquivalentMarkup;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PageRoute;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;

/**
 * Removes the state a client router painted on a captured route's links, so
 * each source document compiles its chrome as it rests on every route.
 *
 * A current link carries `aria-current` or `data-status="active"`. Route
 * state is judged against the document's resting links, not a link's
 * siblings, so a router that marks every link of a menu current is still
 * recognised by the links it left resting elsewhere. When the document holds
 * a resting link, each current link and each of its single-link wrappers
 * (such as its `li`) loses `data-status` and the current-state class tokens
 * (`active`, `nav-item--current`) that no resting link or wrapper at that
 * depth carries, with the disclosure classes (`expanded`) a builder adds to
 * the served item. A menu item holding a submenu wraps one link, its label, so
 * a current parent item rests too. Other tokens are the link's own
 * identity, even when only the current link has them.
 *
 * `aria-current` stays where WordPress restores it: on a menu link to the
 * page, whose state navigation re-derives on the served route. A link to a
 * fragment names a section, not the page. An explicitly marked entry in a
 * menu of document links can still be current within that set; a bare
 * same-document jump or a brand link is not such a menu entry.
 * WordPressCompatCss replays author state selectors against the served
 * route's `aria-current`.
 *
 * Route chrome (header and footer landmarks) can carry two other kinds of
 * route state. A capture-resolved fragment target placed inside the chrome
 * is the route's own scroll target, so it moves out to just before the
 * landmark and stays on the route. A class token that the same chrome
 * element (same tag and id) carries on some routes but not on others is
 * route state when no author rule renders it at rest: every rule naming it
 * either sets only transition timing or also requires a class the element
 * does not have. A token no rule names may be a script hook or an authored
 * variant, so it stays. A capture's responsive projection hook whose
 * every rule restates the element's own inline declarations records only a
 * reserialized style, not a width-scoped presentation, so it goes too.
 */
final class RouteStateProjector
{
    private const MAX_ROUTE_STATE_LINKS = 4096;
    private const STACKING_TAG = '/<[a-z][^<>]*+>/i';
    private const STACKING_STYLE = '/\sstyle="([^"<>]*+)"/i';
    private const STACKING_INDEX = '/\bz-index\s*:\s*([+-]?\d+)/i';

    private static function stackingIndex(string $tag): ?string
    {
        return preg_match(self::STACKING_STYLE, $tag, $style) && preg_match(self::STACKING_INDEX, $style[1], $match) ? $match[1] : null;
    }
    /**
     * @param array<int, array<string, mixed>> $files
     * @return array{files:array<int, array<string, mixed>>}
     */
    public function project(array $files, string $entryPath = ''): array
    {
        // Normalized artifacts carry their entrypoint on the files themselves,
        // including when projection is invoked by the staged transport.
        if ('' === $entryPath) {
            foreach ($files as $file) {
                if (!empty($file['entrypoint'])) {
                    $entryPath = (string) $file['path'];
                    break;
                }
            }
        }
        $files = self::withoutUnstyledScriptClasses($files);
        // A projection hook that only restates inline style is gone before
        // alignment reads chrome vocabulary, or it would be renamed into a
        // route class that no later step recognizes as capture evidence.
        $files = self::withoutRestatingProjectionHooks($files);
        $files = self::withEquivalentProjectionHooksNamedOnce($files);
        // Route bindings record class names, so they read the aligned ones.
        $files = self::withRouteAlignedChromeClasses($files);
        $files = self::withMarkedMenuRowItem($files, $entryPath);
        $files = self::bindNavigationRuns(self::bindRetainedLabels($files, $entryPath));
        $files = self::bindCurrentNavigationSources($files);
        $files = self::withRestingChrome($files);
        foreach ($files as &$file) {
            if ('html' !== ($file['kind'] ?? null) || ! is_string($file['content'] ?? null)) {
                continue;
            }
            $file['content'] = self::normalize($file['content'], true);
            // Lowering can move inline paint to generated CSS classes. Carry
            // sibling order explicitly so removing generated class hashes from
            // shell identity cannot hide a genuine stacking reorder.
            $identity = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeStackingIdentity::normalize($file['content']);
            $stacking = array();
            preg_replace_callback(self::STACKING_TAG, static function (array $match) use (&$stacking): string {
                $rank = self::stackingIndex($match[0]);
                if (null !== $rank) $stacking[] = $rank;
                return '';
            }, $identity);
            $position = 0;
            $file['content'] = preg_replace_callback(self::STACKING_TAG, static function (array $match) use ($stacking, &$position): string {
                $rank = self::stackingIndex($match[0]);
                if (null === $rank) return $match[0];
                $rank = $stacking[$position++] ?? $rank;
                $class = 'be-stacking-order-' . str_replace('-', 'negative-', $rank);
                if (preg_match('/\bclass="/', $match[0])) return preg_replace('/\bclass="/', 'class="' . $class . ' ', $match[0], 1) ?? $match[0];
                return substr_replace($match[0], ' class="' . $class . '"', -1, 0);
            }, $file['content']) ?? $file['content'];
        }
        unset($file);

        return array('files' => $files);
    }

    /**
     * A plain row of links that a captured menu panel repeats is a menu, but
     * nothing in it names the served page: at most a class that says nothing
     * by itself. Mark the item that links to its own page, so what only that
     * item wears reads as current state, as in any other menu.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private static function withMarkedMenuRowItem(array $files, string $entryPath): array
    {
        foreach ($files as $index => $file) {
            $html = $file['content'] ?? null;
            if ('html' !== ($file['kind'] ?? null) || !is_string($html) || !str_contains($html, CaptureEvidence::DIALOG_TRIGGER) || 1 !== preg_match('/\saria-haspopup\s*=\s*["\']?menu\b/i', $html)) continue;
            $path = (string) ($file['path'] ?? '');
            $document = HtmlSerialization::parseFragment($html);
            $changed = false;
            foreach ((new DOMXPath($document))->query('//*[@' . CaptureEvidence::DIALOG_TRIGGER . ']/../*') ?: array() as $row) {
                if (!$row instanceof DOMElement || !NavigationDiscovery::isCapturedMenuRow($row)) continue;
                $own = array();
                foreach ($row->childNodes as $item) {
                    if (!$item instanceof DOMElement) continue;
                    if (self::marksCurrent($item)) continue 2;
                    $link = 'a' === strtolower($item->tagName) ? $item : $item->getElementsByTagName('a')->item(0);
                    $href = trim((string) $link?->getAttribute('href'));
                    if ('' === $href || ArtifactPath::namesSection($href) || str_starts_with($href, '//') || 1 === preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) continue;
                    $target = ArtifactPath::resolveRelativePath(ltrim($href, '/'), str_starts_with($href, '/') ? $entryPath : $path);
                    if (self::labelRoute($target) === self::labelRoute($path)) $own[] = $item;
                }
                if (1 !== count($own)) continue;
                $own[0]->setAttribute('aria-current', 'page');
                $changed = true;
            }
            if ($changed) $files[$index]['content'] = HtmlSerialization::documentHtml($document);
        }
        return $files;
    }

    /**
     * Discover the site's current-page runs once, before per-route lowering.
     * The annotation carries only navigation ownership, never a selected item.
     */
    private static function bindNavigationRuns(array $files): array
    {
        $documents = array();
        $runs = array();
        $qualified = array();
        foreach ($files as $index => $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null)) continue;
            $document = HtmlSerialization::parseFragment($file['content']);
            if ($document->getElementsByTagName('a')->length > self::MAX_ROUTE_STATE_LINKS) continue;
            $documents[$index] = $document;
            foreach ((new DOMXPath($document))->query('//*[a[@href]]') ?: array() as $element) {
                if (!$element instanceof DOMElement) continue;
                $signature = MenuVocabulary::linkRunSignature($element, (string) ($file['path'] ?? ''));
                if (null === $signature) continue;
                $runs[$index][] = array($element, $signature);
                if (MenuVocabulary::isCurrentPageLinkRun($element)) $qualified[$signature] = true;
            }
        }
        foreach ($runs as $index => $rows) {
            $changed = false;
            foreach ($rows as [$element, $signature]) {
                if (!isset($qualified[$signature])) continue;
                $element->setAttribute('data-blocks-engine-navigation-run', 'true');
                // Recheck placement: a matching run in article content is not chrome.
                if (!MenuVocabulary::isCurrentPageLinkRun($element)) {
                    $element->removeAttribute('data-blocks-engine-navigation-run');
                    continue;
                }
                $changed = true;
            }
            if ($changed) $files[$index]['content'] = HtmlSerialization::documentHtml($documents[$index]);
        }
        return $files;
    }

    /**
     * Compare the same single-link item across captures. Only a demonstrated
     * current/resting pair can own a binding; unrelated label differences remain
     * authored content. Retained labels bind attributes; ordinary navigation
     * labels bind inline paint on the link and its descendants. Runs that do
     * not lower to navigation only rest, since they have no render hook.
     */
    private static function bindRetainedLabels(array $files, string $entryPath): array
    {
        $documents = array();
        $groups = array();
        $menus = array();
        $root = PageRoute::entryRoot(array(array('entrypoint' => true, 'source_path' => $entryPath)));
        $sharedIds = self::sharedMenuIds($files);
        foreach ($files as $index => $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null) || !preg_match('/<nav\b|<header\b|\brole=["\']?(?:navigation|banner)\b/i', $file['content'])) continue;
            $document = HtmlSerialization::parseFragment($file['content']);
            if ($document->getElementsByTagName('a')->length > self::MAX_ROUTE_STATE_LINKS) continue;
            $documents[$index] = $document;
            $xpath = new DOMXPath($document);
            // A menu is keyed by its place among the navigation landmarks of
            // its own capture document and chrome region, not its absolute
            // path: a route that wraps the same header (a sticky or pinned
            // layer) still holds the same menu, and a route's own body
            // navigation does not shift a later document's header menu.
            $menuKeys = new \SplObjectStorage();
            $ordinals = array();
            foreach ($xpath->query('//*[self::nav or @role="navigation"]') ?: array() as $landmark) {
                if (!$landmark instanceof DOMElement) continue;
                $region = self::navigationRegion($xpath, $landmark);
                $ordinals[$region] = ($ordinals[$region] ?? -1) + 1;
                $menuKeys[$landmark] = $region . ':' . (self::sharedMenuId($landmark, $sharedIds) ?? $ordinals[$region] . ':' . strtolower($landmark->tagName));
            }
            // A header's run of links is a menu too, even outside a navigation landmark.
            $linkCounts = self::linkCounts($document);
            foreach ($xpath->query('//*[self::nav or @role="navigation" or self::header or @role="banner"]//a[@href]') ?: array() as $link) {
                if (!$link instanceof DOMElement) continue;
                $label = $link;
                while ($label->parentNode instanceof DOMElement && !self::isNavigationLandmark($label->parentNode) && 'label' !== strtolower($label->tagName) && 1 === $linkCounts[$label->parentNode][0]) $label = $label->parentNode;
                $nodes = array(); $shape = array(); $current = false;
                foreach (SourceDom::subtreeElements($label) as $node) {
                    if ('input' === strtolower($node->tagName)) continue;
                    $nodes[] = $node; $shape[] = $node->tagName;
                    foreach ($node->attributes as $attribute) {
                        if (('class' === $attribute->name || str_starts_with($attribute->name, 'data-')) && 1 === preg_match(RenderMetadataPolicy::ROUTE_ATTRIBUTES, $attribute->name) && MenuVocabulary::containsCurrentStateToken($attribute->value)) $current = true;
                        if ('aria-current' === $attribute->name && !in_array(strtolower($attribute->value), array('', 'false'), true)) $current = true;
                    }
                }
                // Translation and authored content are not route state. Peers
                // must keep the same link text as well as structural ownership.
                $href = trim($link->getAttribute('href'));
                if ('' === $href || ArtifactPath::namesSection($href) || str_starts_with($href, '//')) continue;
                // An absolute URL names a route outside the capture: the item
                // never targets its own route, yet still rests like its peers.
                $absolute = 1 === preg_match('~^https?://~i', $href);
                if (!$absolute && preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) continue;
                $target = $absolute ? $href : ArtifactPath::resolveRelativePath(ltrim($href, '/'), str_starts_with($href, '/') ? $entryPath : (string) ($file['path'] ?? ''));
                $navigation = $link->parentNode;
                while ($navigation instanceof DOMElement && !self::isNavigationLandmark($navigation)) $navigation = $navigation->parentNode;
                $landmark = $navigation instanceof DOMElement;
                if (!$landmark) {
                    // Outside a landmark, the menu is the run holding the item:
                    // three or more single-link items, apart from a brand link.
                    $navigation = $label->parentNode;
                    if (!$navigation instanceof DOMElement || $linkCounts[$navigation][0] < 3) continue;
                    // A wrapped header link run can replay paint just like a nav landmark.
                    $landmark = MenuVocabulary::isHeaderLinkRun($navigation);
                }
                $menu = (string) ($menuKeys[$navigation] ?? $navigation->getNodePath());
                // A dialog's role="navigation" menu keeps its own markup rather
                // than lowering as navigation links (a <nav> still lowers as
                // core/navigation), so its links carry their route state like a label.
                $dialog = false;
                if ('nav' !== strtolower($navigation->tagName)) {
                    for ($cursor = $navigation; $cursor instanceof DOMElement; $cursor = $cursor->parentNode) $dialog = $dialog || 'dialog' === strtolower($cursor->tagName) || 'dialog' === SourceDom::role($cursor);
                }
                $self = self::labelRoute($target) === self::labelRoute((string) ($file['path'] ?? ''));
                $menus[$menu][$index]['self'] = ($menus[$menu][$index]['self'] ?? 0) + (int) $self;
                $menus[$menu][$index]['explicit'] = ($menus[$menu][$index]['explicit'] ?? false) || $current;
                $key = $menu . ':' . $target . ':' . implode('/', $shape) . ':' . trim($label->textContent);
                // A menu in the page's own content is saved per page, so it
                // keeps the state its own route painted; chrome is shared.
                $content = $xpath->query('ancestor::main[1]', $navigation)?->item(0) instanceof DOMElement && 'body' === substr(self::navigationRegion($xpath, $navigation), -4);
                $groups[$key][] = array('content' => $content, 'index' => $index, 'nodes' => $nodes, 'current' => $current, 'self' => $self, 'menu' => $menu, 'retained' => $dialog || 'label' === strtolower($label->tagName), 'landmark' => $landmark);
            }
        }
        $changed = array();
        foreach ($groups as $rows) {
            // Explicit state owns the menu. Href inference is only a candidate:
            // every capture must have at most one self-targeting peer, and the
            // same item's inline paint must demonstrate a stable pair.
            $menuRows = $menus[$rows[0]['menu']];
            $inferredCurrent = !array_filter($menuRows, static fn(array $menu): bool => $menu['explicit'] || $menu['self'] > 1)
                && self::hasSelfTargetPaintPair($rows);
            if ($inferredCurrent) {
                foreach ($rows as &$row) $row['current'] = $row['self'];
                unset($row);
            }
            $resting = array_values(array_filter($rows, static fn(array $row): bool => !$row['current']));
            $selected = array_values(array_filter($rows, static fn(array $row): bool => $row['current']));
            if (array() === $resting || array() === $selected) continue;
            foreach ($rows[0]['nodes'] as $position => $sourceNode) {
                $names = array();
                foreach ($rows as $row) foreach ($row['nodes'][$position]->attributes as $attr) $names[$attr->name] = true;
                $binding = array('rest' => array(), 'current' => array());
                $restingItem = array('rest' => array(), 'current' => array());
                foreach (array_keys($names) as $name) {
                    if (1 !== preg_match(RenderMetadataPolicy::ROUTE_ATTRIBUTES, $name)) continue;
                    if (!$rows[0]['retained'] && $rows[0]['landmark'] && 'style' !== $name) {
                        $restingState = self::restingState($rows, $position, $name);
                        if (null !== $restingState) {
                            $restingItem['rest'] += $restingState['rest'];
                            $restingItem['current'] += $restingState['current'];
                        }
                    }
                    // Explicitly marked navigation anchors already project
                    // their paint as scoped current-item CSS. Only bind the
                    // anchor itself when its paint was the current-state cue.
                    if (!$rows[0]['retained'] && ('style' !== $name
                        || (!$inferredCurrent && 'a' === strtolower($sourceNode->tagName)))) continue;
                    $values = static function (array $peers) use ($position, $name): array {
                        return array_values(array_unique(array_map(static fn(array $row): ?string => $row['nodes'][$position]->hasAttribute($name) ? $row['nodes'][$position]->getAttribute($name) : null, $peers), SORT_REGULAR));
                    };
                    if ('style' === $name) {
                        $styles = array_map(static fn(array $row): array => self::inlineDeclarations($row['nodes'][$position]->getAttribute('style')), $rows);
                        $properties = array_unique(array_merge(...array_map('array_keys', $styles)));
                        $routeProperties = array(); $restingPaint = array();
                        foreach ($properties as $property) {
                            $restValues = array(); $activeValues = array();
                            foreach ($rows as $i => $row) {
                                if ($row['current']) $activeValues[] = $styles[$i][$property] ?? null;
                                else $restValues[] = $styles[$i][$property] ?? null;
                            }
                            $restValues = array_values(array_unique($restValues, SORT_REGULAR));
                            $activeValues = array_values(array_unique($activeValues, SORT_REGULAR));
                            // Stacking order follows the moving current item even
                            // on resting siblings; other paint needs a stable
                            // current/resting pair at declaration granularity.
                            if ((1 === count($restValues) && 1 === count($activeValues) && $restValues !== $activeValues)
                                || ('z-index' === $property && count(array_unique(array_column($styles, $property))) > 1)) {
                                $routeProperties[] = $property;
                                if ('z-index' !== $property && 1 === count($restValues) && null !== $restValues[0]) $restingPaint[$property] = $restValues[0];
                            }
                        }
                        if (array() === $routeProperties) continue;
                        $bases = $styles;
                        foreach ($bases as &$base) {
                            foreach ($routeProperties as $property) unset($base[$property]);
                            ksort($base, SORT_STRING);
                        }
                        unset($base);
                        // Never hide a varying authored declaration behind a
                        // route binding for a different property on this node.
                        if (1 !== count(array_unique(array_map('serialize', $bases)))) continue;
                        $canonical = $bases[0];
                        $serialize = static fn(array $declarations): ?string => array() === $declarations ? null : implode(';', array_map(static fn(string $key, string $value): string => $key . ':' . $value, array_keys($declarations), $declarations));
                        // Shared markup wears the resting paint, so it reads
                        // right before the served route replays its own.
                        $restingStyle = $canonical + $restingPaint;
                        ksort($restingStyle, SORT_STRING);
                        $binding['rest']['style'] = $serialize($restingStyle);
                        $binding['current']['style'] = $serialize($styles[array_search(true, array_column($rows, 'current'), true)]);
                        foreach ($rows as $i => $row) {
                            $path = (string) ($files[$row['index']]['path'] ?? '');
                            $route = self::labelRoute(PageRoute::withoutEntryRoot($path, $root));
                            $binding['routes'][$route]['style'] = $serialize($styles[$i]);
                        }
                        ksort($binding['routes'], SORT_STRING);
                        continue;
                    }
                    $rest = $values($resting); $active = $values($selected);
                    // Builders number data handles per route (`Link.Active.5678`):
                    // the same handle at rest differs only in its digit runs, so
                    // each capture replays its own value on its own route.
                    $numbered = static fn(array $values): array => array_values(array_unique(array_map(static fn(?string $value): ?string => null === $value || !str_starts_with($name, 'data-') ? $value : preg_replace('/[0-9]+/', '#', $value), $values), SORT_REGULAR));
                    // A class token every current copy has and no resting copy
                    // has (or the reverse) is route state, even when another
                    // route's copy differs in its other tokens.
                    $tokens = static fn(array $values): array => array_map(static fn(?string $value): array => SourceDom::tokens((string) $value), $values);
                    $marks = static fn(array $own, array $other): array => array_diff(array_intersect(...array_merge($own, array(array_merge(...$own)))), array_merge(...$other));
                    $paired = 'class' === $name
                        ? array() !== $marks($tokens($active), $tokens($rest)) || array() !== $marks($tokens($rest), $tokens($active))
                        : 1 === count($numbered($rest)) && 1 === count($numbered($active)) && $numbered($rest) !== $numbered($active);
                    if (!$paired) continue;
                    $binding['rest'][$name] = $rest[0]; $binding['current'][$name] = $active[0];
                    if (1 === count($rest) && 1 === count($active)) continue;
                    foreach ($rows as $row) {
                        $node = $row['nodes'][$position];
                        $binding['routes'][self::labelRoute(PageRoute::withoutEntryRoot((string) ($files[$row['index']]['path'] ?? ''), $root))][$name] = $node->hasAttribute($name) ? $node->getAttribute($name) : null;
                    }
                    ksort($binding['routes'], SORT_STRING);
                }
                if (array() !== $restingItem['rest'] && array() !== array_filter($rows, static fn(array $row): bool => !$row['content'])) {
                    // Native navigation re-derives the served item itself, so
                    // the evidence only rests a menu kept as markup.
                    foreach ($rows as $row) {
                        $row['nodes'][$position]->setAttribute(self::RESTING_STATE_ATTRIBUTE, (string) json_encode($restingItem, JSON_UNESCAPED_SLASHES));
                        $changed[$row['index']] = true;
                    }
                }
                if (array() === $binding['rest']) continue;
                foreach ($rows as $row) {
                    $node = $row['nodes'][$position];
                    foreach ($binding['rest'] as $name => $value) {
                        if (null === $value) $node->removeAttribute($name); else $node->setAttribute($name, $value);
                    }
                    $changed[$row['index']] = true;
                    // A run that does not become navigation has no
                    // current-item hook, so it only rests.
                    if (!$row['landmark']) continue;
                    $node->setAttribute('data-blocks-engine-route-state', (string) json_encode($binding, JSON_UNESCAPED_SLASHES));
                }
            }
        }
        foreach (array_keys($changed) as $index) $files[$index]['content'] = HtmlSerialization::documentHtml($documents[$index]);
        return $files;
    }

    /**
     * The capture document and chrome region (header, footer or body) a
     * navigation sits in. Menus are counted within it, so a header menu is
     * the same menu on every route wherever the page's own navigations fall
     * in source order. An app that renders the whole route inside one
     * `<main>` root still places its header and footer there, so only an
     * article's own header or footer is content.
     */
    private static function navigationRegion(DOMXPath $xpath, DOMElement $navigation): string
    {
        $scope = $xpath->query('ancestor::*[@' . CaptureEvidence::DOCUMENT_SCOPE . '][1]', $navigation)?->item(0);
        $scope = $scope instanceof DOMElement ? (int) $xpath->evaluate('count(preceding::*[@' . CaptureEvidence::DOCUMENT_SCOPE . '])', $scope) : -1;
        $chrome = null;
        for ($node = $navigation->parentNode; null === $chrome && $node instanceof DOMElement; $node = $node->parentNode) {
            if (self::isChromeLandmark($node) && !SourceDom::hasAncestorTag($node, array('article'))) $chrome = $node;
        }
        // The capture moves the menu panel it opened, and only on the routes
        // where it did, so a modal's navigation is counted apart from the
        // navigation around it. A panel without the modal role stayed where
        // the source has it, and counts there on every route.
        $panel = 0 < ($xpath->query('ancestor::*[(@role="dialog" and @aria-modal="true") or (@data-blocks-engine-captured-dialog and not(@data-blocks-engine-placement="in-place"))]', $navigation)?->length ?? 0) ? 'panel:' : '';
        return $scope . ':' . $panel . (!$chrome instanceof DOMElement ? 'body' : ('footer' === strtolower($chrome->tagName) || 'contentinfo' === SourceDom::role($chrome) ? 'footer' : 'header'));
    }

    /**
     * The `nav` ids more than one capture carries. A header can hold a phone
     * menu and a desktop menu with the same links, and a route can lack one of
     * them, so counting menus alone would pair two different ones. An id
     * ending in a number may itself be a count, so it names nothing.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, true>
     */
    private static function sharedMenuIds(array $files): array
    {
        $counts = array();
        foreach ($files as $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null)) continue;
            preg_match_all('/<nav\b[^>]*?\sid\s*=\s*["\']([^"\']+)["\']/i', $file['content'], $ids);
            foreach (array_unique($ids[1]) as $id) $counts[$id] = ($counts[$id] ?? 0) + 1;
        }
        return array_fill_keys(array_map('strval', array_keys(array_filter($counts, static fn(int $count, int|string $id): bool => $count > 1 && 1 !== preg_match('/(?:^|[-_:])\d+$/', (string) $id), ARRAY_FILTER_USE_BOTH))), true);
    }

    /** @param array<string, true> $sharedIds */
    private static function sharedMenuId(DOMElement $navigation, array $sharedIds): ?string
    {
        $id = $navigation->getAttribute('id');
        return 'nav' === strtolower($navigation->tagName) && isset($sharedIds[$id]) ? '#' . $id : null;
    }

    private static function isNavigationLandmark(DOMElement $element): bool
    {
        return 'nav' === strtolower($element->tagName) || 'navigation' === SourceDom::role($element);
    }

    /** Use the same route identity for self-target evidence and replay bindings. */
    public static function labelRoute(string $path): string
    {
        return '/' . trim((string) preg_replace('~(?:^|/)index(?:\\.html?)?$|\\.html?$~i', '', ArtifactPath::stripQueryAndFragment($path)), '/');
    }

    /** Href alone (or capture-varying stacking order alone) is not state evidence. */
    private static function hasSelfTargetPaintPair(array $rows): bool
    {
        $selected = array_filter($rows, static fn(array $row): bool => $row['self']);
        $resting = array_filter($rows, static fn(array $row): bool => !$row['self']);
        if (array() === $selected || array() === $resting) return false;
        foreach ($rows[0]['nodes'] as $position => $node) {
            // A wrapper around the link is not its paint; the link itself is.
            if (0 === $position && 'a' !== strtolower($node->tagName)) continue;
            $styles = array_map(static fn(array $row): array => self::inlineDeclarations($row['nodes'][$position]->getAttribute('style')), $rows);
            foreach (array_unique(array_merge(...array_map('array_keys', $styles))) as $property) {
                if ('z-index' === $property) continue;
                $active = array(); $rest = array();
                foreach ($rows as $i => $row) {
                    if ($row['self']) $active[] = $styles[$i][$property] ?? null;
                    else $rest[] = $styles[$i][$property] ?? null;
                }
                $active = array_values(array_unique($active, SORT_REGULAR));
                $rest = array_values(array_unique($rest, SORT_REGULAR));
                if (1 === count($active) && 1 === count($rest) && $active !== $rest) return true;
            }
        }
        return false;
    }

    /** @return array<string, string> Last declaration of each property wins. */
    private static function inlineDeclarations(string $style): array
    {
        return array_column(CssRuleAnalyzer::declarations($style, array('*')), 'value', 'name');
    }

    public const CURRENT_SOURCES_ATTRIBUTE = 'data-blocks-engine-current-sources';

    public const CURRENT_SECTION_ATTRIBUTE = 'data-blocks-engine-current-section';

    /** The classes the same parent wears only on the pages its submenu names, not on its own page: a menu it opens there. */
    public const OPEN_SECTION_ATTRIBUTE = 'data-blocks-engine-open-section';

    /**
     * How a navigation item rests, recorded without changing it: the class
     * tokens and attribute values only its current copies carry, across the
     * captures, and what its resting copies carry instead.
     */
    public const RESTING_STATE_ATTRIBUTE = 'data-blocks-engine-route-resting';

    /**
     * The route state one attribute of the same navigation item carries: class
     * tokens every current copy has and no resting copy has (or the reverse),
     * or one current value against one resting value. Other differences are
     * the item's own content.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{rest:array<string, mixed>, current:array<string, mixed>}|null
     */
    private static function restingState(array $rows, int $position, string $name): ?array
    {
        $selected = array_values(array_filter($rows, static fn(array $row): bool => $row['current']));
        $resting = array_values(array_filter($rows, static fn(array $row): bool => !$row['current']));
        $value = static fn(array $row): ?string => $row['nodes'][$position]->hasAttribute($name) ? $row['nodes'][$position]->getAttribute($name) : null;
        if ('class' === $name) {
            $tokens = static fn(array $peers): array => array_map(static fn(array $row): array => SourceDom::tokens((string) $value($row)), $peers);
            $only = static fn(array $own, array $other): array => array_values(array_diff(array_intersect(...array_merge($own, array(array_merge(...$own)))), array_merge(...$other)));
            $current = $only($tokens($selected), $tokens($resting));
            $rest = $only($tokens($resting), $tokens($selected));
            return array() === $current && array() === $rest ? null : array('rest' => array('class' => $rest), 'current' => array('class' => $current));
        }
        $current = array_values(array_unique(array_map($value, $selected), SORT_REGULAR));
        $rest = array_values(array_unique(array_map($value, $resting), SORT_REGULAR));
        if (1 !== count($current) || 1 !== count($rest) || $current === $rest) return null;
        return array('rest' => array($name => $rest[0]), 'current' => array($name => $current[0]));
    }

    /**
     * Markup kept as one component for every route rests its navigation items
     * on the evidence the captures recorded, and binds each item's current
     * state to the served route instead.
     */
    public static function withRestingNavigation(DOMElement $root): void
    {
        $nodes = array();
        if ($root->hasAttribute(self::RESTING_STATE_ATTRIBUTE)) $nodes[] = $root;
        foreach ($root->getElementsByTagName('*') as $node) if ($node->hasAttribute(self::RESTING_STATE_ATTRIBUTE)) $nodes[] = $node;
        foreach ($nodes as $node) {
            $state = json_decode($node->getAttribute(self::RESTING_STATE_ATTRIBUTE), true);
            $node->removeAttribute(self::RESTING_STATE_ATTRIBUTE);
            if (!is_array($state) || !is_array($state['rest'] ?? null) || !is_array($state['current'] ?? null)) continue;
            // The binding resolves against its item's own link: the node
            // itself, the link it holds, or the link holding it.
            $link = null;
            if ('a' === strtolower($node->tagName)) $link = 'self';
            elseif (null !== $node->getElementsByTagName('a')->item(0)) $link = 'next';
            else for ($cursor = $node->parentNode; $cursor instanceof DOMElement && null === $link; $cursor = $cursor->parentNode) if ('a' === strtolower($cursor->tagName)) $link = 'previous';
            if (null === $link) continue;
            $binding = array('rest' => array(), 'current' => array());
            foreach ($state['rest'] as $name => $value) {
                if (1 !== preg_match(RenderMetadataPolicy::ROUTE_ATTRIBUTES, (string) $name)) continue;
                if ('class' === $name) {
                    $restTokens = array_map('strval', (array) $value);
                    $currentTokens = array_map('strval', (array) ($state['current']['class'] ?? array()));
                    $classes = self::classes($node);
                    $binding['rest']['class'] = implode(' ', array_values(array_unique(array_merge(array_diff($classes, $currentTokens), $restTokens))));
                    $binding['current']['class'] = implode(' ', array_values(array_unique(array_merge(array_diff($classes, $restTokens), $currentTokens))));
                    continue;
                }
                $current = $state['current'][$name] ?? null;
                if ((null !== $value && !is_string($value)) || (null !== $current && !is_string($current))) continue;
                $binding['rest'][$name] = $value;
                $binding['current'][$name] = $current;
            }
            foreach ($binding['rest'] as $name => $value) {
                if (null === $value || '' === $value && 'class' === $name) $node->removeAttribute($name); else $node->setAttribute($name, (string) $value);
            }
            if ('self' !== $link) $binding['link'] = $link;
            $node->setAttribute('data-blocks-engine-route-state', (string) json_encode($binding, JSON_UNESCAPED_SLASHES));
        }
    }

    private static function sortedClasses(string $classes): string
    {
        $list = SourceDom::tokens($classes);
        sort($list, SORT_STRING);
        return implode(' ', array_unique($list));
    }

    private const NAVIGATION_ROOT = "self::nav or @role='navigation' or ((self::ul or self::ol) and (@role='menu' or @role='menubar'))";

    /**
     * A navigation item the source marks current (a current-state class token
     * or aria-current on the item or its own link) on some captures and at rest
     * on others is route state. When its own link does not name exactly the
     * captures that mark it (a URL-less dropdown toggle, a section parent that
     * stays current on its child pages), the served URL cannot re-derive it, so
     * every capture's copy of the item records the captures that marked it:
     * none, for an item a marking navigation never marks.
     * An item is the same item across captures at the same position in the
     * same-ordered navigation, with the same label. A navigation is a `<nav>`,
     * a `role="navigation"` landmark, or a WAI-ARIA `menu`/`menubar` list
     * outside one: builders mark a header menu up as either.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private static function bindCurrentNavigationSources(array $files): array
    {
        $documents = array();
        $items = array();
        $sharedIds = self::sharedMenuIds($files);
        foreach ($files as $index => $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null) || 1 !== preg_match('/<nav\b|\brole=["\']?(?:navigation|menu|menubar)\b/i', $file['content'])) continue;
            $document = HtmlSerialization::parseFragment($file['content']);
            if ($document->getElementsByTagName('a')->length > self::MAX_ROUTE_STATE_LINKS) continue;
            $documents[$index] = $document;
            $xpath = new DOMXPath($document);
            $positions = array();
            foreach ($xpath->query('//*[' . self::NAVIGATION_ROOT . '][not(ancestor::*[' . self::NAVIGATION_ROOT . '])]') ?: array() as $navigation) {
                if (!$navigation instanceof DOMElement) continue;
                // Navigations count within their captured document and chrome
                // region: a page's own navigations (a list's pager before the
                // banner it fixes over the page) do not shift its header's.
                $region = self::navigationRegion($xpath, $navigation);
                $positions[$region] = ($positions[$region] ?? -1) + 1;
                $position = $region . ':' . (self::sharedMenuId($navigation, $sharedIds) ?? $positions[$region]);
                $itemPaths = self::relativeItemPaths($navigation);
                foreach ($xpath->query('.//li | .//a[not(ancestor::li)]', $navigation) ?: array() as $item) {
                    if (!$item instanceof DOMElement) continue;
                    $link = 'a' === strtolower($item->tagName) ? $item : null;
                    $current = self::marksCurrent($item);
                    foreach ($item->childNodes as $child) {
                        if (!$child instanceof DOMElement || !in_array(strtolower($child->tagName), array('a', 'button'), true)) continue;
                        $link ??= $child;
                        $current = $current || self::marksCurrent($child);
                    }
                    $boxed = false;
                    if (null === $link && 'li' === strtolower($item->tagName)) {
                        // A link may sit in a box inside its item.
                        foreach ($xpath->query('.//a | .//button', $item) ?: array() as $candidate) {
                            for ($cursor = $candidate->parentNode; $cursor instanceof DOMElement && !$cursor->isSameNode($item); $cursor = $cursor->parentNode) {
                                if (in_array(strtolower($cursor->tagName), array('ul', 'ol'), true) || 'menu' === $cursor->getAttribute('role')) continue 2;
                            }
                            $link = $candidate instanceof DOMElement ? $candidate : null;
                            $boxed = null !== $link;
                            break;
                        }
                    }
                    if (null === $link) continue;
                    $key = $position . $itemPaths[$item] . ':' . trim((string) preg_replace('/\s+/', ' ', $link->textContent));
                    // A panel the capture opened is in its document twice: as
                    // recorded, and as the dialog adopted from it.
                    $copies = array_merge($items[$key][$index]['copies'] ?? array(), array($item));
                    $items[$key][$index] = array('copies' => $copies, 'navigation' => $position, 'node' => $item, 'current' => $current, 'href' => trim($link->getAttribute('href')), 'classes' => $link->getAttribute('class'), 'section' => $item !== $link && null !== $xpath->query('.//ul | .//ol | .//*[@role="menu"]', $item)?->item(0));
                    // A boxed submenu toggle is evidence only of its section. A
                    // plain boxed link's item is current by its own mark, its
                    // link's, or that of a box between them.
                    if ($boxed && $items[$key][$index]['section']) {
                        $items[$key][$index]['current'] = false;
                        $items[$key][$index]['section_only'] = true;
                    } elseif ($boxed) {
                        for ($cursor = $link; !$current && $cursor instanceof DOMElement && !$cursor->isSameNode($item); $cursor = $cursor->parentNode) $current = self::marksCurrent($cursor);
                        $items[$key][$index]['current'] = $current;
                    }
                }
            }
        }
        $route = static fn(string $path): string => trim((string) preg_replace('~(?:^|/)index(?:\.html?)?$|\.html?$~i', '', ArtifactPath::stripQueryAndFragment($path)), '/');
        // A navigation that marks its served item in some capture marks it in
        // every capture: an item it never marks is never current, even on the
        // route its own link names (a store's Home on the front page).
        $marking = array();
        foreach ($items as $rows) foreach ($rows as $row) if ($row['current']) $marking[$row['navigation']] = true;
        $markedClasses = array();
        foreach ($items as $rows) foreach ($rows as $row) if ($row['current'] || self::marksCurrent($row['node'])) $markedClasses[$row['navigation']] = ($markedClasses[$row['navigation']] ?? array()) + array_fill_keys(self::classes($row['node']), true);
        $changed = array();
        foreach ($items as $rows) {
            // A URL-less submenu parent whose own link reads differently by
            // route is painted as the section holding the served item. So is
            // a parent that dresses like a marked item only where it holds one.
            $first = reset($rows);
            if (count($rows) > 1 && $first['section'] && ((('' === $first['href'] || '#' === $first['href'][0])
                && count(array_unique(array_map(static fn(array $row): string => self::sortedClasses($row['classes']), $rows))) > 1)
                || self::dressesAsCurrentSection($rows, $markedClasses[$first['navigation']] ?? array()))) {
                [$sectionClasses, $openClasses] = self::sectionClasses($rows);
                foreach ($rows as $index => $row) {
                    foreach ($row['copies'] as $copy) {
                        $copy->setAttribute(self::CURRENT_SECTION_ATTRIBUTE, implode(' ', $sectionClasses));
                        if (array() !== $openClasses) $copy->setAttribute(self::OPEN_SECTION_ATTRIBUTE, implode(' ', $openClasses));
                    }
                    $changed[$index] = true;
                }
            }
            if ($first['section_only'] ?? false) continue;
            $current = array_keys(array_filter($rows, static fn(array $row): bool => $row['current']));
            if (count($current) === count($rows) || (array() === $current && !isset($marking[$first['navigation']]))) continue;
            $named = array(); $targeted = false;
            foreach ($rows as $index => $row) {
                $path = (string) ($files[$index]['path'] ?? '');
                $href = $row['href'];
                if ('' === $href || ArtifactPath::namesSection($href) || str_starts_with($href, '//') || preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) continue;
                $target = str_starts_with($href, '/') ? ltrim($href, '/') : ArtifactPath::resolveRelativePath($href, $path);
                if ($route($target) === $route($path)) $named[] = $index;
                $targeted = $targeted || $route($target) === $route($path) || ArtifactPath::targetsDocument($href, $path);
            }
            if (array() === $current ? !$targeted : $named === $current) continue;
            $sources = (string) json_encode(array_values(array_map(static fn(int $index): string => (string) ($files[$index]['path'] ?? ''), $current)), JSON_UNESCAPED_SLASHES);
            foreach ($rows as $index => $row) {
                foreach ($row['copies'] as $copy) $copy->setAttribute(self::CURRENT_SOURCES_ATTRIBUTE, $sources);
                $changed[$index] = true;
            }
        }
        foreach (array_keys($changed) as $index) {
            $html = HtmlSerialization::documentHtml($documents[$index]);
            if (is_string($html)) $files[$index]['content'] = $html;
        }
        return $files;
    }

    /**
     * Whether a submenu parent wears a class of its navigation's marked items
     * on every capture where its submenu holds the marked item, and on no
     * capture where neither is marked. Builders name such a class with a hash,
     * so what wears it is the only evidence of what it means.
     *
     * @param array<int, array<string, mixed>> $rows The parent's copies by capture.
     * @param array<string, true> $markedClasses
     */
    private static function dressesAsCurrentSection(array $rows, array $markedClasses): bool
    {
        $dress = null; $resting = array();
        foreach ($rows as $row) {
            if ($row['current'] || self::marksCurrent($row['node'])) continue;
            $holds = self::holdsCurrent($row['node']);
            $classes = array_fill_keys(self::classes($row['node']), true);
            if ($holds) $dress = null === $dress ? $classes : array_intersect_key($dress, $classes); else $resting += $classes;
        }
        return null !== $dress && array() !== $resting && array() !== array_diff_key(array_intersect_key($dress, $markedClasses), $resting);
    }

    private static function holdsCurrent(DOMElement $item): bool
    {
        foreach ($item->getElementsByTagName('*') as $descendant) {
            if (in_array(strtolower($descendant->tagName), array('li', 'a'), true) && self::marksCurrent($descendant)) return true;
        }
        return false;
    }

    /**
     * The classes a submenu parent wears on every capture of its section, its
     * own page and the pages its submenu names, and on no other capture; and
     * those it wears on every page its submenu names but not on its own.
     *
     * @param array<int, array<string, mixed>> $rows The parent's copies by capture.
     * @return array{list<string>, list<string>}
     */
    private static function sectionClasses(array $rows): array
    {
        $own = array(); $below = null; $resting = array();
        foreach ($rows as $row) {
            $classes = self::classes($row['node']);
            if ($row['current'] || self::marksCurrent($row['node'])) $own[] = $classes;
            elseif (self::holdsCurrent($row['node'])) $below = null === $below ? $classes : array_intersect($below, $classes);
            else $resting = array_merge($resting, $classes);
        }
        $worn = array_unique(array_diff($below ?? (array() === $own ? array() : array_intersect(...array_merge($own, array($own[0])))), $resting));
        $shared = array_filter($worn, static fn (string $class): bool => array() === array_filter($own, static fn (array $classes): bool => !in_array($class, $classes, true)));
        $onOwn = array_merge(array(), ...$own);

        return array(array_values($shared), array_values(array_diff($worn, $shared, $onOwn)));
    }

    /**
     * A capture's responsive projection hook names one route's width-scoped
     * rules, so the same chrome element carries a differently named hook on
     * each route that recorded one. When every rule naming the hook restates
     * the element's own inline declarations, the hook records a reserialized
     * style, not a presentation, and chrome drops it on every route.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private static function withoutRestatingProjectionHooks(array $files): array
    {
        // Only a site with several routes has chrome to share.
        $chrome = 0; $documents = array();
        foreach ($files as $index => $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null) || !preg_match('/<(?:header|footer)\b|\srole\s*=\s*["\']?(?:banner|contentinfo)/i', $file['content'])) continue;
            ++$chrome;
            if (str_contains($file['content'], CaptureEvidence::RESPONSIVE_PROJECTION_CLASS_PREFIX)) $documents[] = $index;
        }
        if ($chrome < 2 || array() === $documents) return $files;
        $stylesheets = null;
        $hook = '/^' . preg_quote(CaptureEvidence::RESPONSIVE_PROJECTION_CLASS_PREFIX, '/') . '[a-f0-9]{12}$/';
        foreach ($documents as $index) {
            $document = HtmlSerialization::parseFragment($files[$index]['content']);
            $xpath = new DOMXPath($document);
            $changed = false;
            foreach (self::chromeLandmarks($xpath) as $landmark) {
                if (!$landmark instanceof DOMElement) continue;
                foreach ($xpath->query('descendant-or-self::*[contains(@class, "' . CaptureEvidence::RESPONSIVE_PROJECTION_CLASS_PREFIX . '")]', $landmark) ?: array() as $hooked) {
                    if (!$hooked instanceof DOMElement) continue;
                    $classes = self::classes($hooked);
                    $kept = array_values(array_filter($classes, static function (string $class) use ($hooked, $files, $hook, &$stylesheets): bool {
                        if (!preg_match($hook, $class)) return true;
                        $stylesheets ??= self::stylesheets($files);
                        return !self::restatesInlineStyle($class, $hooked->getAttribute('style'), $stylesheets);
                    }));
                    if ($kept === $classes) continue;
                    if (array() === $kept) $hooked->removeAttribute('class'); else $hooked->setAttribute('class', implode(' ', $kept));
                    $changed = true;
                }
            }
            if (!$changed) continue;
            $html = HtmlSerialization::documentHtml($document);
            if (is_string($html)) $files[$index]['content'] = $html;
        }
        return $files;
    }

    /**
     * A capture names a projection hook from the text of its element's style,
     * so a route whose client reserialized that style (`grid-row` and
     * `grid-column` read back as `grid-area`, spaces after colons) names the
     * same chrome element's hook differently, for the same width-scoped
     * presentation. Chrome hooks whose one rule reads the same are one hook:
     * every file names them by the first name and states its rule in that
     * name's words, which leaves each document's cascade unchanged. A hook
     * with several rules, a rule beyond its own sole selector, or a
     * declaration that is not `!important` keeps its name and its words.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private static function withEquivalentProjectionHooksNamedOnce(array $files): array
    {
        $hook = '/' . preg_quote(CaptureEvidence::RESPONSIVE_PROJECTION_CLASS_PREFIX, '/') . '[a-f0-9]{12}(?![A-Za-z0-9_-])/';
        $chrome = 0; $worn = array();
        foreach ($files as $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null) || !preg_match('/<(?:header|footer)\b|\srole\s*=\s*["\']?(?:banner|contentinfo)/i', $file['content'])) continue;
            ++$chrome;
            if (!str_contains($file['content'], CaptureEvidence::RESPONSIVE_PROJECTION_CLASS_PREFIX)) continue;
            $xpath = new DOMXPath(HtmlSerialization::parseFragment($file['content']));
            foreach (self::chromeLandmarks($xpath) as $landmark) {
                foreach ($xpath->query('descendant-or-self::*[contains(@class, "' . CaptureEvidence::RESPONSIVE_PROJECTION_CLASS_PREFIX . '")]', $landmark) ?: array() as $hooked) {
                    if (!$hooked instanceof DOMElement) continue;
                    foreach (self::classes($hooked) as $class) if (preg_match($hook, $class)) $worn[$class] = true;
                }
            }
        }
        if ($chrome < 2 || count($worn) < 2) return $files;
        $readings = array();
        foreach (self::stylesheets($files) as $css) {
            if (!str_contains($css, CaptureEvidence::RESPONSIVE_PROJECTION_CLASS_PREFIX)) continue;
            (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $ancestors) use (&$readings, $worn, $hook): void {
                if (!preg_match_all($hook, $prelude, $named)) return;
                foreach (array_unique($named[0]) as $class) {
                    if (!isset($worn[$class])) continue;
                    $declarations = CssRuleAnalyzer::declarationList($body);
                    $important = array() !== $declarations && array() === array_filter($declarations, static fn(array $declaration): bool => !preg_match('/!\s*important$/i', $declaration['value']));
                    if ('.' . $class !== trim($prelude) || str_contains($body, '{') || !$important) {
                        $readings[$class] = false;
                        continue;
                    }
                    if (false === ($readings[$class] ?? null)) continue;
                    $context = strtolower((string) preg_replace('/\s+/', '', implode("\0", $ancestors)));
                    $reading = array($context . "\0" . RenderEquivalentMarkup::canonicalStyle((string) preg_replace('/\s*!\s*important\s*(?=;|$)/i', '', $body)), trim($body));
                    // One rule per hook (each route's copy of it alike), so its words can be restated by name.
                    $readings[$class] = !isset($readings[$class]) || $readings[$class] === $reading ? $reading : false;
                }
            });
        }
        $groups = array();
        foreach (array_filter($readings) as $class => $reading) $groups[$reading[0]][] = $class;
        $renames = array();
        foreach ($groups as $classes) {
            if (count($classes) < 2) continue;
            sort($classes, SORT_STRING);
            foreach (array_slice($classes, 1) as $class) $renames[$class] = $classes[0];
        }
        if (array() === $renames) return $files;
        $rule = '/\.(' . CaptureEvidence::RESPONSIVE_PROJECTION_CLASS_PREFIX . '[a-f0-9]{12})(\s*\{)[^{}]*\}/';
        foreach ($files as &$file) {
            if (!in_array($file['kind'] ?? null, array('html', 'css'), true) || !is_string($file['content'] ?? null) || !str_contains($file['content'], CaptureEvidence::RESPONSIVE_PROJECTION_CLASS_PREFIX)) continue;
            $content = (string) preg_replace_callback($rule, static fn(array $match): string => isset($renames[$match[1]]) ? '.' . $renames[$match[1]] . $match[2] . $readings[$renames[$match[1]]][1] . '}' : $match[0], $file['content']);
            $file['content'] = (string) preg_replace_callback($hook, static fn(array $match): string => $renames[$match[0]] ?? $match[0], $content);
        }
        unset($file);
        return $files;
    }

    private static function marksCurrent(DOMElement $element): bool
    {
        return MenuVocabulary::containsCurrentStateToken($element->getAttribute('class'))
            || ($element->hasAttribute('aria-current') && !in_array(strtolower(trim($element->getAttribute('aria-current'))), array('', 'false'), true));
    }

    /** @return list<DOMElement> */
    private static function chromeLandmarks(DOMXPath $xpath): array
    {
        $landmarks = iterator_to_array($xpath->query('//header | //footer | //*[@role="banner"] | //*[@role="contentinfo"]') ?: array(), false);
        return array_values(array_filter($landmarks, static fn(mixed $landmark): bool => $landmark instanceof DOMElement && self::isChromeLandmark($landmark)));
    }

    /**
     * The device copies of one landmark stand next to each other and are shared
     * as one part. A target placed between them would part them, and only one
     * would be shared. Every device hides one of the two, so ahead of both the
     * target has the position it has between them.
     */
    private static function firstDeviceCopy(DOMElement $landmark): DOMElement
    {
        $previous = $landmark->previousElementSibling;
        if (!$previous instanceof DOMElement || $previous->tagName !== $landmark->tagName) return $landmark;
        foreach (array(array($previous, $landmark), array($landmark, $previous)) as [$only, $other]) {
            $device = $only->getAttribute(CaptureEvidence::DEVICE_ONLY);
            if ('' !== $device && $device === $other->getAttribute(CaptureEvidence::DEVICE_HIDE)) return $previous;
        }
        return $landmark;
    }

    /**
     * Only a site with several routes has chrome to share; a single document
     * keeps its authored bytes.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private static function withRestingChrome(array $files): array
    {
        $documents = array();
        foreach ($files as $index => $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null) || !preg_match('/<(?:header|footer)\b|\srole\s*=\s*["\']?(?:banner|contentinfo)/i', $file['content'])) continue;
            $documents[$index] = null;
        }
        if (count($documents) < 2) return $files;
        $changed = array();
        $elements = array();
        $restingRules = null;
        $rulesByClass = array();
        foreach (array_keys($documents) as $index) {
            $document = HtmlSerialization::parseFragment($files[$index]['content']);
            $documents[$index] = $document;
            $xpath = new DOMXPath($document);
            $landmarks = array();
            foreach (self::chromeLandmarks($xpath) as $landmark) {
                $outer = $landmark;
                for ($cursor = $landmark->parentNode; $cursor instanceof DOMElement; $cursor = $cursor->parentNode) if (self::isChromeLandmark($cursor)) $outer = $cursor;
                if ($outer === $landmark) $landmarks[] = $landmark;
            }
            foreach ($landmarks as $landmark) {
                // Each target keeps its document order ahead of the landmark.
                $first = self::firstDeviceCopy($landmark);
                foreach (iterator_to_array($xpath->query('.//*[@' . CaptureEvidence::ANCHOR_TARGET . ']', $landmark) ?: array()) as $target) {
                    if (!$target instanceof DOMElement || null !== $target->firstElementChild || '' !== trim($target->textContent) || !$landmark->parentNode instanceof \DOMNode) continue;
                    $landmark->parentNode->insertBefore($target, $first);
                    $changed[$index] = true;
                }
                $nodes = array_merge(array($landmark), iterator_to_array($xpath->query('.//*[@id]', $landmark) ?: array()));
                foreach ($nodes as $node) {
                    if (!$node instanceof DOMElement || '' === trim($node->getAttribute('id'))) continue;
                    $elements[strtolower($node->tagName) . '#' . $node->getAttribute('id')][$index][] = $node;
                }
            }
        }
        foreach ($elements as $occurrences) {
            if (count($occurrences) < 2) continue;
            $nodes = array();
            foreach ($occurrences as $index => $rows) {
                if (1 !== count($rows)) continue 2;
                $nodes[$index] = $rows[0];
            }
            $sets = array_map(static fn(DOMElement $node): array => array_fill_keys(self::classes($node), true), $nodes);
            $union = array();
            $common = reset($sets);
            foreach ($sets as $set) {
                $union += $set;
                $common = array_intersect_key($common, $set);
            }
            $varying = array_diff_key($union, $common);
            if (array() === $varying || count($varying) > 64) continue;
            if (null === $restingRules) {
                $restingRules = array();
                foreach (self::stylesheets($files) as $css) {
                    foreach (self::styleRules($css) as $rule) {
                        $restingRules[] = $rule;
                        if (preg_match_all('/\.([A-Za-z0-9_\x{80}-\x{10FFFF}-]+)/u', $rule['prelude'], $classes)) {
                            foreach (array_unique($classes[1]) as $class) $rulesByClass[$class][] = $rule;
                        }
                    }
                }
            }
            foreach (array_keys($varying) as $class) {
                $token = (string) $class;
                if (!isset($rulesByClass[$token])) continue;
                foreach ($nodes as $index => $node) {
                    if (isset($sets[$index][$token]) && !self::restsWithoutClass($token, $sets[$index], $rulesByClass[$token], $restingRules, $node)) continue 2;
                }
                foreach ($nodes as $index => $node) {
                    if (!isset($sets[$index][$token])) continue;
                    unset($sets[$index][$token]);
                    // Only the token leaves; the rest keep their spelling (a builder may repeat one).
                    $kept = array_values(array_filter(SourceDom::tokens($node->getAttribute('class')), static fn(string $class): bool => $class !== $token));
                    if (array() === $kept) $node->removeAttribute('class');
                    else $node->setAttribute('class', implode(' ', $kept));
                    $changed[$index] = true;
                }
            }
        }
        foreach (array_keys($changed) as $index) {
            $html = HtmlSerialization::documentHtml($documents[$index]);
            if (is_string($html)) $files[$index]['content'] = $html;
        }
        return $files;
    }

    /**
     * A capture carries class tokens a source script sets: a width-scoped
     * alias of a token it toggles with the viewport (whose name encodes the
     * breakpoint measured on its own route), and a reveal state such as
     * `visible` that a priority menu sets once it has measured. When no
     * stylesheet names the token it renders nothing, yet it differs between
     * routes (a capture taken before the script ran lacks it), so the same
     * chrome stops comparing as one design. Such an unstyled token is
     * dropped; a styled one keeps its name. Current-state tokens (`active`)
     * stay: they mark the served route.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private static function withoutUnstyledScriptClasses(array $files): array
    {
        $prefix = CaptureEvidence::VIEWPORT_CLASS_PREFIX;
        $scriptClass = '/^(?:' . preg_quote($prefix, '/') . '[a-f0-9]{12}|' . SourceClassIdentity::REVEAL_STATE . ')$/i';
        $stylesheets = null;
        $styled = array();
        $isStyled = static function (string $class) use ($files, &$stylesheets, &$styled): bool {
            if (isset($styled[$class])) return $styled[$class];
            $stylesheets ??= self::stylesheets($files);
            $pattern = '/\.' . preg_quote($class, '/') . '(?![A-Za-z0-9_-])/';
            foreach ($stylesheets as $css) if (str_contains($css, $class) && preg_match($pattern, $css)) return $styled[$class] = true;
            return $styled[$class] = false;
        };
        $drops = static fn(string $class): bool => 1 === preg_match($scriptClass, $class) && !SourceClassIdentity::containsCurrentStateToken($class) && !$isStyled($class);
        foreach ($files as $index => $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null)) continue;
            $content = preg_replace_callback('/(\sclass\s*=\s*)(["\'])(.*?)\2/is', static function (array $match) use ($drops): string {
                $classes = SourceDom::tokens($match[3]);
                $kept = array_values(array_filter($classes, static fn(string $class): bool => !$drops($class)));
                return $kept === $classes ? $match[0] : $match[1] . $match[2] . implode(' ', $kept) . $match[2];
            }, $file['content']);
            if (is_string($content)) $files[$index]['content'] = $content;
        }
        return $files;
    }

    /**
     * Atomic CSS builders name a document's utility classes in the order that
     * document first uses them, so the same chrome control can carry
     * `c2-19` on one route and `c2-1c` on another for the same declaration,
     * while `c2-19` means something else on the second route. A class is read
     * by its meaning: every rule of the document's own sheets (its style
     * elements, then the stylesheet files it links) that names it, with the class itself left out of the selector and with the
     * classes chrome does not wear (a route-numbered page scope such as
     * `.framer-7gg9x` around `.framer-1499lr3`) read as an ancestor slot. On chrome
     * (navigation and landmark subtrees), a meaning whose class name differs
     * across routes, or whose name means something else on another route, is
     * given one content-addressed name on every route: the element swaps the
     * class and its document gains a copy of each rule right after the
     * original, so the cascade is unchanged. A builder can serve one route's
     * atomic sheet as a file that route links, so a linked file is read as
     * that route's sheet. Classes that also appear in a stylesheet file no
     * chrome document links, or only in compound or functional selectors,
     * keep their names.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private static function withRouteAlignedChromeClasses(array $files): array
    {
        $documents = array(); $sheets = array(); $stylesheetFiles = array(); $stylesheetPaths = null;
        foreach ($files as $index => $file) {
            if (!is_string($file['content'] ?? null)) continue;
            if ('inline-style' === ($file['source'] ?? null)) {
                foreach ($file['inline_references'] ?? array($file) as $reference) $sheets[(string) ($reference['source_path'] ?? '')][(int) ($reference['stylesheet_index'] ?? 0)] = $index;
            } elseif ('css' === ($file['kind'] ?? null)) {
                $stylesheetFiles[(string) ($file['path'] ?? '')] = $index;
            } elseif ('html' === ($file['kind'] ?? null) && preg_match('/<(?:nav|header|footer)\b|\srole\s*=\s*["\']?(?:navigation|banner|contentinfo)/i', $file['content'])) {
                $documents[$index] = null;
            }
        }
        // A document's sheets: its style elements in order, then the files it links.
        foreach ($sheets as &$own) ksort($own);
        unset($own);
        foreach (array_keys($documents) as $index) {
            $path = (string) ($files[$index]['path'] ?? '');
            foreach (StyleTagScanner::scanLinks($files[$index]['content']) as $link) {
                if (!StyleTagScanner::isStylesheetRel(StyleTagScanner::attribute($link['tag'], 'rel')) || !StyleTagScanner::isCssType(StyleTagScanner::attribute($link['tag'], 'type'))) continue;
                $href = trim(StyleTagScanner::attribute($link['tag'], 'href'));
                if ('' === $href || str_starts_with($href, '//') || preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) continue;
                $linked = $stylesheetFiles[ArtifactPath::resolveLinkedPath($href, $path, $stylesheetPaths ??= array_fill_keys(array_keys($stylesheetFiles), true))] ?? null;
                if (null !== $linked && !in_array($linked, $sheets[$path] ?? array(), true)) $sheets[$path][] = $linked;
            }
        }
        // A file only one chrome document links is that route's own sheet. A
        // file several routes link is shared vocabulary, read like a file
        // no chrome document links: its classes mean the same everywhere.
        $links = array();
        foreach (array_keys($documents) as $index) foreach ($sheets[(string) ($files[$index]['path'] ?? '')] ?? array() as $sheet) $links[$sheet] = ($links[$sheet] ?? 0) + 1;
        $global = '';
        foreach ($stylesheetFiles as $sheet) {
            if (1 === ($links[$sheet] ?? 0)) continue;
            $global .= "\n" . $files[$sheet]['content'];
            foreach ($sheets as &$own) $own = array_values(array_filter($own, static fn(int $held): bool => $held !== $sheet));
            unset($own);
        }
        $sheets = array_filter($sheets);
        $documents = array_filter($documents, static fn($unused, int $index): bool => isset($sheets[(string) ($files[$index]['path'] ?? '')]), ARRAY_FILTER_USE_BOTH);
        if (count($documents) < 2) return $files;
        $transformer = new CssStylesheetTransformer();
        // An escape continues a class name (`.gap-3\.5` names `gap-3.5`), so
        // a name followed by one is not that shorter class.
        $classPattern = '/\.(-?[A-Za-z_][A-Za-z0-9_-]*+)(?!\\\\)/';
        $named = static fn(string $class): string => '/\.' . preg_quote($class, '/') . '(?![A-Za-z0-9_\\\\-])/';
        $scoped = array(); $meanings = array(); $worn = array();
        foreach (array_keys($documents) as $index) {
            $document = HtmlSerialization::parseFragment($files[$index]['content']);
            $documents[$index] = $document;
            foreach ((new DOMXPath($document))->query('//*[self::nav or self::header or self::footer or @role="navigation" or @role="banner" or @role="contentinfo"]/descendant-or-self::*[@class]') ?: array() as $element) {
                if (!$element instanceof DOMElement) continue;
                $scoped[$index][] = $element;
                foreach (self::classes($element) as $class) $worn[$class] = true;
            }
        }
        $sheetRules = array(); $namedHere = array(); $classRules = array(); $overLimit = array();
        foreach (array_keys($documents) as $index) {
            // Each class's rules in this document's own sheets, in order.
            $rules = array(); $unaliasable = array();
            foreach ($sheets[(string) $files[$index]['path']] as $sheet) {
                // A sheet reads the same in every document holding it.
                if (!isset($sheetRules[$sheet])) {
                    $sheetRules[$sheet] = array(array(), array());
                    $transformer->visitStyleRules(CssSyntaxScanner::withoutComments((string) $files[$sheet]['content']), static function (string $prelude, string $body, array $ancestors) use (&$sheetRules, &$overLimit, $sheet, $classPattern, $named, $worn): void {
                        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                            if (!preg_match_all($classPattern, $selector, $classes)) continue;
                            $names = array_unique($classes[1]);
                            if (strlen($selector) > 4096 || count($classes[1]) > 32) {
                                $overLimit += array_fill_keys($names, true);
                                continue;
                            }
                            $tokenized = CssSelectorTokenizer::tokenize(trim($selector));
                            if (!$tokenized['supported']) {
                                $sheetRules[$sheet][1] += array_fill_keys($names, true);
                                continue;
                            }
                            $blocked = array();
                            foreach ($tokenized['compounds'] as $compound) {
                                $count = preg_match_all($classPattern, $compound, $compoundClasses);
                                if ($count > 1 || str_contains($compound, '(')) $blocked += array_fill_keys($compoundClasses[1], true);
                            }
                            $reading = self::selectorReading($selector);
                            $context = implode("\0", $ancestors);
                            $declarations = RenderEquivalentMarkup::canonicalStyle($body);
                            foreach ($names as $class) {
                                if (isset($blocked[$class])) { $sheetRules[$sheet][1][$class] = true; continue; }
                                // Copies keep each route's own scope, so the slot only lets equal rules meet.
                                $read = preg_replace_callback($classPattern, static fn(array $other): string => isset($worn[$other[1]]) ? $other[0] : ".\x02", (string) preg_replace($named($class), ".\x01", $reading));
                                $sheetRules[$sheet][0][$class][] = array($context, $read, $declarations, trim($selector));
                            }
                        }
                    });
                }
                foreach ($sheetRules[$sheet][0] as $class => $read) $rules[$class] = array_merge($rules[$class] ?? array(), $read);
                $unaliasable += $sheetRules[$sheet][1];
            }
            $namedHere[$index] = array_fill_keys(array_keys($rules), true) + $unaliasable;
            foreach ($rules as $class => $meaning) {
                // Engine-minted classes (re-ingested control bindings) are no route vocabulary.
                if (str_starts_with($class, 'blocks-engine-') || isset($unaliasable[$class]) || preg_match($named($class), $global)) continue;
                $classRules[$index][$class] = $meaning;
                $meanings[$index][$class] = self::classMeaning(self::ruleReadings($meaning));
            }
        }
        // A class named in an oversized selector is not safe to rewrite in
        // any route, even if shorter rules elsewhere also name it.
        foreach ($classRules as $index => $rules) {
            $classRules[$index] = array_diff_key($rules, $overLimit);
            $meanings[$index] = array_diff_key($meanings[$index], $overLimit);
        }
        // A rule that selects nothing in a document says nothing there about
        // what its class means. Copies of one panel carry different dead
        // rules (states it is not in, parts it does not render) depending on
        // which route captured them, so a class read differently across
        // routes is read again from the rules its document can apply.
        $classReadings = array();
        foreach ($meanings as $classes) foreach ($classes as $class => $meaning) $classReadings[$class][$meaning] = true;
        $candidateIndexes = array();
        foreach ($classRules as $index => $classes) {
            foreach ($classes as $class => $rules) {
                if (count($classReadings[$class]) < 2) continue;
                $candidates = $candidateIndexes[$index] ??= new CssElementCandidateIndex($documents[$index]->getElementsByTagName('*'));
                $live = array_values(array_filter($rules, static function (array $rule) use ($candidates): bool {
                    $selector = CssSelectorMatcher::parse($rule[3]);
                    // A selector the matcher cannot read may still apply.
                    return !($selector['supported'] ?? false) || array() !== $candidates->matching($selector, true);
                }));
                if (array() !== $live) $meanings[$index][$class] = self::classMeaning(self::ruleReadings($live));
            }
        }
        $names = array(); $readings = array();
        foreach ($meanings as $index => $classes) {
            foreach ($classes as $class => $meaning) {
                $readings[$class][$meaning] = true;
                $names[$meaning][$index][] = $class;
            }
        }
        // A meaning is route-numbered when routes name it differently, or when
        // one of its names reads differently on another route.
        $unstable = array();
        foreach ($names as $meaning => $routes) {
            if (1 < count(array_unique(array_map(static fn(array $classes): string => implode(' ', $classes), $routes)))) { $unstable[$meaning] = true; continue; }
            foreach (reset($routes) as $class) if (count($readings[$class]) > 1) $unstable[$meaning] = true;
        }
        if (array() === $unstable) return $files;
        // A class with one meaning wherever a sheet names it reads as nothing
        // on a route whose own sheets never name it: wearing its alias there
        // changes nothing, and keeps that chrome equal to the other routes'.
        $aligned = array();
        foreach ($readings as $class => $classMeanings) {
            if (1 === count($classMeanings) && isset($unstable[array_key_first($classMeanings)])) $aligned[$class] = 'route-class-' . substr((string) array_key_first($classMeanings), 0, 12);
        }
        $sheetAliases = array();
        foreach (array_keys($documents) as $index) {
            $classes = $meanings[$index] ?? array();
            $aliases = array();
            foreach ($classes as $class => $meaning) if (isset($unstable[$meaning])) $aliases[$class] = 'route-class-' . substr($meaning, 0, 12);
            foreach ($aligned as $class => $alias) if (!isset($namedHere[$index][$class])) $aliases[$class] = $alias;
            if (array() === $aliases) continue;
            $used = array();
            foreach ($scoped[$index] ?? array() as $element) {
                $classList = self::classes($element);
                foreach ($classList as $class) if (isset($aliases[$class])) $used[$class] = $aliases[$class];
                $aliased = array_values(array_unique(array_map(static fn(string $class): string => $aliases[$class] ?? $class, $classList)));
                if ($aliased !== $classList) $element->setAttribute('class', implode(' ', $aliased));
            }
            // Only aliases chrome now wears need their rules copied.
            if (array() === $used) continue;
            foreach ($sheets[(string) $files[$index]['path']] as $sheet) $sheetAliases[$sheet] = ($sheetAliases[$sheet] ?? array()) + $used;
            $html = HtmlSerialization::documentHtml($documents[$index]);
            if (is_string($html)) $files[$index]['content'] = $html;
        }
        // Each rule naming an aliased class gains a copy for its alias right
        // after it, so both names keep their place in the cascade. A selector
        // naming several aliased classes also gains one copy naming all of
        // them, because aligned chrome wears every alias at once.
        $withCopies = static fn(string $css, array $aliases): string => $transformer->transform($css, static function (string $prelude, string $body) use ($aliases, $classPattern, $named): string|array {
            $copies = array();
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                preg_match_all($classPattern, $selector, $classes);
                $aliased = array_values(array_filter(array_unique($classes[1]), static fn(string $class): bool => isset($aliases[$class])));
                $sets = array_map(static fn(string $class): array => array($class), $aliased);
                if (count($aliased) > 1) $sets[] = $aliased;
                foreach ($sets as $set) {
                    $copy = trim($selector);
                    foreach ($set as $class) $copy = (string) preg_replace($named($class), '.' . $aliases[$class], $copy);
                    $copies[] = $copy;
                }
            }
            return array() === $copies ? $prelude : array(array('prelude' => $prelude, 'body' => $body), array('prelude' => implode(',', array_unique($copies)), 'body' => $body));
        });
        $restyled = array();
        foreach ($sheetAliases as $sheet => $aliases) {
            $content = $withCopies((string) $files[$sheet]['content'], $aliases);
            if ($content === $files[$sheet]['content']) continue;
            $files[$sheet] = AuthorStylesheetFiles::withContent($files[$sheet], $content);
            // A linked file keeps its copies; a style element is re-read below.
            if ('inline-style' !== ($files[$sheet]['source'] ?? null)) continue;
            foreach ($files[$sheet]['inline_references'] ?? array($files[$sheet]) as $reference) {
                $restyled[(string) ($reference['source_path'] ?? '')][(int) ($reference['stylesheet_index'] ?? 0)] = $aliases;
            }
        }
        // Inline sheets are re-read from their document's style elements when
        // a staged compile normalizes one page, so those elements carry the
        // same copies: an aliased class never outlives its rules.
        foreach ($files as $index => $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null) || !isset($restyled[(string) ($file['path'] ?? '')])) continue;
            $files[$index]['content'] = AuthorStylesheetFiles::withStyleElements($file['content'], static function (string $css, int $position) use ($restyled, $file, $withCopies): string {
                $aliases = $restyled[(string) $file['path']][$position] ?? null;
                return null === $aliases ? $css : $withCopies($css, $aliases);
            });
        }
        return $files;
    }

    private static function isChromeLandmark(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array('header', 'footer'), true) || (in_array(SourceDom::role($element), array('banner', 'contentinfo'), true) && '' !== ShellLandmarkPolicy::elementLandmarkKind($element));
    }

    /**
     * Author CSS of the artifact: stylesheet files and document style elements.
     *
     * @param array<int, array<string, mixed>> $files
     * @return list<string>
     */
    private static function stylesheets(array $files): array
    {
        $sheets = array();
        foreach ($files as $file) {
            if (!is_string($file['content'] ?? null)) continue;
            if ('css' === ($file['kind'] ?? null) || preg_match('/\.css$/i', (string) ($file['path'] ?? ''))) $sheets[] = $file['content'];
            elseif ('html' === ($file['kind'] ?? null)) {
                foreach (StyleTagScanner::scan($file['content']) as $style) $sheets[] = $style['content'];
            }
        }
        return array_values(array_map(static fn(string $css): string => CssSyntaxScanner::withoutComments($css), $sheets));
    }

    /**
     * Whether an element with `$classes` renders the same at rest without
     * `$token`. At least one rule must name the token, and each of its
     * selectors must either require a class the element lacks, apply only
     * transition timing, or restate a property's initial value (a component
     * root's `box-shadow:none`) that no other rule or inline style gives the
     * element, so the element computes that value with or without it.
     *
     * @param array<string, true> $classes
     * @param list<array{prelude:string,body:?string}> $namedRules
     * @param list<array{prelude:string,body:?string}> $rules
     */
    private static function restsWithoutClass(string $token, array $classes, array $namedRules, array $rules, DOMElement $element): bool
    {
        $resets = array();
        $pattern = '/\.' . preg_quote($token, '/') . '(?![A-Za-z0-9_\x{80}-\x{10FFFF}-])/u';
        $named = false;
        foreach ($namedRules as $rule) {
                if (!preg_match($pattern, $rule['prelude'])) continue;
                if (strlen($rule['prelude']) > 8192) return false;
                $named = true;
                if (null === $rule['body']) return false;
                $selectors = CssStylesheetTransformer::splitSelectorList($rule['prelude']);
                if (null === $selectors) return false;
                $timingOnly = null;
                foreach ($selectors as $selector) {
                    if (!preg_match($pattern, $selector)) continue;
                    $tokens = CssSelectorTokenizer::tokenize(trim($selector));
                    if (!$tokens['supported']) return false;
                    $unmatched = false;
                    foreach ($tokens['compounds'] as $compound) {
                        if (!preg_match($pattern, $compound)) continue;
                        // A functional pseudo-class can match without the classes it names.
                        if (str_contains($compound, '(')) return false;
                        preg_match_all('/\.(-?[A-Za-z_\x{80}-\x{10FFFF}][A-Za-z0-9_\x{80}-\x{10FFFF}-]*)/u', $compound, $required);
                        if (array() !== array_diff_key(array_fill_keys($required[1], true), $classes)) $unmatched = true;
                    }
                    if ($unmatched) continue;
                    $timingOnly ??= self::setsOnlyTransitionTiming($rule['body']);
                    if ($timingOnly) continue;
                    $initial = self::initialValueProperties($rule['body']);
                    if (null === $initial) return false;
                    $resets += $initial;
                }
        }
        return $named && (array() === $resets || self::onlyResetsState($token, array_keys($resets), $rules, $element));
    }

    /**
     * Whether a selector's subject compound can select the element at rest:
     * it requires no class, id or type the element lacks, and no user-action
     * state (`:hover`, `:focus`). An `:is()` or `:where()` of simple
     * alternatives needs one of them to fit; any other functional
     * pseudo-class can match without what it names.
     */
    private static function subjectCanMatch(string $selector, DOMElement $element): bool
    {
        $tokens = CssSelectorTokenizer::tokenize($selector);
        $compound = $tokens['supported'] ? (string) end($tokens['compounds']) : (string) preg_replace('/^.*[\s>+~]/s', '', $selector);
        if (preg_match('/:(?:hover|active|focus(?:-visible|-within)?)(?![A-Za-z-])/i', $compound)) return false;
        if (preg_match_all('/:(?:is|where)\(([^()]*)\)/i', $compound, $groups)) {
            foreach ($groups[1] as $group) {
                $fits = false;
                foreach (explode(',', $group) as $alternative) if (self::subjectCanMatch(trim($alternative), $element)) { $fits = true; break; }
                if (!$fits) return false;
            }
        }
        $compound = (string) preg_replace('/::?[A-Za-z-]+(?:\((?:[^()]|\([^()]*\))*\))?/', '', $compound);
        if (preg_match('/^([A-Za-z][A-Za-z0-9-]*)/', $compound, $type) && strtolower($type[1]) !== strtolower($element->tagName)) return false;
        preg_match_all('/\.(-?[A-Za-z_\x{80}-\x{10FFFF}][A-Za-z0-9_\x{80}-\x{10FFFF}-]*)/u', $compound, $classes);
        if (array() !== array_diff($classes[1], self::classes($element))) return false;
        preg_match_all('/#(-?[A-Za-z_\x{80}-\x{10FFFF}][A-Za-z0-9_\x{80}-\x{10FFFF}-]*)/u', $compound, $ids);
        foreach ($ids[1] as $id) if ($id !== $element->getAttribute('id')) return false;
        return true;
    }

    /**
     * Non-inherited properties whose initial value a component's own sheet
     * commonly restates on its root. Only these keywords are read; anything
     * else means the rule may change how the element renders.
     */
    private const INITIAL_VALUES = array(
        'box-shadow' => 'none', 'filter' => 'none', 'backdrop-filter' => 'none', 'transform' => 'none',
        'clip-path' => 'none', 'mask-image' => 'none', 'background-image' => 'none', 'outline-style' => 'none',
    );

    /**
     * The properties a rule body sets, when it sets each of them only to its
     * initial value (with or without `!important`); null otherwise.
     *
     * @return array<string, true>|null
     */
    private static function initialValueProperties(string $body): ?array
    {
        $properties = array();
        foreach (explode(';', $body) as $declaration) {
            if ('' === trim($declaration)) continue;
            $colon = strpos($declaration, ':');
            if (false === $colon) return null;
            $property = strtolower(trim(substr($declaration, 0, $colon)));
            $value = strtolower(trim((string) preg_replace('/!\s*important\s*$/i', '', substr($declaration, $colon + 1))));
            if (!isset(self::INITIAL_VALUES[$property]) || (self::INITIAL_VALUES[$property] !== $value && 'initial' !== $value)) return null;
            $properties[$property] = true;
        }
        return array() === $properties ? null : $properties;
    }

    /**
     * Whether nothing but rules naming `$token` gives the element any of
     * `$properties`: no inline declaration, and no other rule whose selector
     * matches it. A selector the matcher cannot read may match, so it counts.
     *
     * @param list<string> $properties
     * @param list<array{prelude:string,body:?string}> $rules
     */
    private static function onlyResetsState(string $token, array $properties, array $rules, DOMElement $element): bool
    {
        $property = '/(?<![A-Za-z0-9-])(?:' . implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), $properties)) . ')\s*:/i';
        if (preg_match($property, $element->getAttribute('style'))) return false;
        $named = '/\.' . preg_quote($token, '/') . '(?![A-Za-z0-9_\x{80}-\x{10FFFF}-])/u';
        foreach ($rules as $rule) {
            if (null === $rule['body'] || !preg_match($property, $rule['body']) || preg_match($named, $rule['prelude'])) continue;
            if (strlen($rule['prelude']) > 8192) return false;
            foreach (CssStylesheetTransformer::splitSelectorList($rule['prelude']) ?? array($rule['prelude']) as $selector) {
                if (!self::subjectCanMatch(trim($selector), $element)) continue;
                $matched = CssSelectorMatcher::matches($element, CssSelectorMatcher::parse(trim($selector)), true);
                if (!$matched['supported'] || $matched['matches']) return false;
            }
        }
        return true;
    }

    /**
     * Whether every rule naming the hook selects it alone and declares, without
     * `!important`, exactly the element's inline declarations.
     *
     * @param list<string> $stylesheets
     */
    private static function restatesInlineStyle(string $hook, string $style, array $stylesheets): bool
    {
        $inline = RenderEquivalentMarkup::canonicalStyle($style);
        if ('' === $inline) return false;
        $named = false;
        foreach ($stylesheets as $css) {
            if (!str_contains($css, $hook)) continue;
            foreach (self::styleRules($css) as $rule) {
                if (!str_contains($rule['prelude'], $hook)) continue;
                if ('.' . $hook !== $rule['prelude'] || null === $rule['body']) return false;
                $declarations = preg_replace('/\s*!\s*important\s*(?=;|$)/i', '', $rule['body']) ?? $rule['body'];
                if (RenderEquivalentMarkup::canonicalStyle($declarations) !== $inline) return false;
                $named = true;
            }
        }
        return $named;
    }

    private static function setsOnlyTransitionTiming(string $body): bool
    {
        $names = 0;
        foreach (explode(';', $body) as $declaration) {
            if ('' === trim($declaration)) continue;
            $colon = strpos($declaration, ':');
            if (false === $colon || !preg_match('/^transition(?:-[a-z-]+)?$/', strtolower(trim(substr($declaration, 0, $colon))))) return false;
            ++$names;
        }
        return $names > 0;
    }

    /**
     * Style rules of a stylesheet, through conditional group rules. A rule
     * holding nested blocks has a null body: its effect is not read here.
     *
     * @return list<array{prelude: string, body: ?string}>
     */
    private static function styleRules(string $css): array
    {
        $rules = array();
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body) use (&$rules): void {
            $rules[] = array('prelude' => trim($prelude), 'body' => str_contains($body, '{') ? null : $body);
        });
        return $rules;
    }

    /**
     * The compiler retains page-item state until navigation can lift its paint
     * to runtime selectors. Standalone normalization still removes router
     * tokens. A fragment cannot name the current page, but an explicit
     * non-page state can mark the current entry in a navigation set.
     */
    public static function normalize(string $html, bool $preserveNavigationPresentation = false): string
    {
        if (! preg_match('/\saria-current\s*=|\sdata-status\s*=\s*["\']?active|\sstyle\s*=\s*(?:"[\s;]*"|\'[\s;]*\')/i', $html)) {
            return $html;
        }
        $document = HtmlSerialization::parseFragment($html);

        $changed = false;
        $xpath = new DOMXPath($document);
        // An inline style with no declarations has no resting presentation.
        // Remove it on the source DOM, before labels or identities serialize it.
        foreach ($xpath->query('//*[@style]') ?: array() as $element) {
            if ('' === trim($element->getAttribute('style'), "; \t\n\r\0\x0B")) {
                $element->removeAttribute('style');
                $changed = true;
            }
        }
        if ($document->getElementsByTagName('a')->length > self::MAX_ROUTE_STATE_LINKS) {
            return $changed ? HtmlSerialization::documentHtml($document) : $html;
        }
        $current = array();
        $resting = array();
        $linkCounts = self::linkCounts($document);
        foreach ($xpath->query('//a[@href]') ?: array() as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }
            if (self::isCurrent($link)) {
                $current[] = self::chain($link, $linkCounts);
            } else {
                $resting[] = self::chain($link, $linkCounts);
            }
        }
        if (array() === $current) {
            return $changed ? HtmlSerialization::documentHtml($document) : $html;
        }

        if (array() !== $resting) {
            $restingClasses = array();
            foreach ($resting as $chain) {
                foreach ($chain as $level => $element) {
                    foreach (self::classes($element) as $class) {
                        $restingClasses[$level][$class] = true;
                    }
                }
            }
            foreach ($current as $chain) {
                foreach ($chain as $level => $element) {
                    $state = array_values(array_filter(self::classes($element), static fn(string $class): bool => ! isset($restingClasses[$level][$class]) && (MenuVocabulary::containsCurrentStateToken($class) || in_array($class, SourceClassIdentity::DISCLOSURE_CLASSES, true) || 'page_item' === $class || 1 === preg_match('/^page-item-\d+$/', $class))));
                    if (array() === $state) {
                        continue;
                    }
                    // Keep page-item evidence for navigation's current-paint
                    // projection, but not router state on fragment links (Core
                    // cannot restore those as the current page).
                    $link = 'a' === strtolower($element->tagName) ? $element : $element->getElementsByTagName('a')->item(0);
                    if ($preserveNavigationPresentation && self::inMenu($element) && $link instanceof DOMElement && !ArtifactPath::namesSection($link->getAttribute('href'))) continue;
                    $elementState = array_filter($state, static fn(string $class): bool => ('page_item' !== $class && 1 !== preg_match('/^page-item-\d+$/', $class)) || AuthorSelectorProjectionState::hasWordPressCurrentSignal($element));
                    if (array() === $elementState) {
                        continue;
                    }
                    $changed = true;
                    $classes = array_values(array_diff(self::classes($element), $elementState));
                    if (array() === $classes) {
                        $element->removeAttribute('class');
                    } else {
                        $element->setAttribute('class', implode(' ', $classes));
                    }
                }
            }
        }

        foreach ($current as $chain) {
            $link = $chain[0];
            if (array() !== $resting && $link->hasAttribute('data-status')) {
                $link->removeAttribute('data-status');
                $changed = true;
            }
            $inMenu = self::inMenu($link);
            $currentEntry = $preserveNavigationPresentation && $inMenu && self::isCurrentFragmentEntry($link);
            if ($link->hasAttribute('aria-current') && ((ArtifactPath::namesSection($link->getAttribute('href')) && !$currentEntry) || (array() !== $resting && !$inMenu))) {
                $link->removeAttribute('aria-current');
                $changed = true;
            }
        }
        // An unchanged document keeps its authored bytes, so it compiles
        // exactly as its peers that carry no route state.
        if (! $changed) {
            return $html;
        }

        $output = HtmlSerialization::documentHtml($document);
        return is_string($output) ? $output : $html;
    }

    /** An explicit current entry in a set of links to sections of documents. */
    public static function isCurrentFragmentEntry(DOMElement $link): bool
    {
        $href = trim($link->getAttribute('href'));
        $value = strtolower(trim($link->getAttribute('aria-current')));

        return ArtifactPath::namesSection($href) && !str_starts_with($href, '#')
            && in_array($value, array('true', 'location', 'step', 'date', 'time'), true);
    }

    private static function isCurrent(DOMElement $link): bool
    {
        $ariaCurrent = strtolower(trim($link->getAttribute('aria-current')));
        return ($link->hasAttribute('aria-current') && 'false' !== $ariaCurrent)
            || 'active' === strtolower(trim($link->getAttribute('data-status')));
    }

    private static function inMenu(DOMElement $link): bool
    {
        for ($cursor = $link->parentNode; $cursor instanceof DOMElement; $cursor = $cursor->parentNode) {
            if ('nav' === strtolower($cursor->tagName) || 'navigation' === strtolower($cursor->getAttribute('role')) || MenuVocabulary::isCurrentPageLinkRun($cursor)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The link and the wrappers that hold only it, innermost first, up to
     * the enclosing navigation.
     *
     * @param \SplObjectStorage<DOMElement,array{int,int}> $linkCounts
     * @return list<DOMElement>
     */
    private static function chain(DOMElement $link, \SplObjectStorage $linkCounts): array
    {
        $chain = array($link);
        for ($cursor = $link->parentNode; $cursor instanceof DOMElement; $cursor = $cursor->parentNode) {
            $tag = strtolower($cursor->tagName);
            if (in_array($tag, array('nav', 'body', 'html', 'header', 'footer', 'main'), true) || 'navigation' === strtolower($cursor->getAttribute('role'))) {
                break;
            }
            if (1 !== $linkCounts[$cursor]['li' === $tag ? 1 : 0]) {
                break;
            }
            $chain[] = $cursor;
        }

        return $chain;
    }

    /** @return \SplObjectStorage<DOMElement,string> */
    private static function relativeItemPaths(DOMElement $root): \SplObjectStorage
    {
        $paths = new \SplObjectStorage();
        $walk = static function (DOMElement $parent, string $prefix) use (&$walk, $paths): void {
            $totals = $seen = array();
            for ($child = $parent->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
                $tag = $child->nodeName;
                $totals[$tag] = ($totals[$tag] ?? 0) + 1;
            }
            for ($child = $parent->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
                $tag = $child->nodeName;
                $seen[$tag] = ($seen[$tag] ?? 0) + 1;
                $path = $prefix . '/' . $tag . ($totals[$tag] > 1 ? '[' . $seen[$tag] . ']' : '');
                if ('li' === $tag || 'a' === $tag) $paths[$child] = $path;
                $walk($child, $path);
            }
        };
        $walk($root, '');
        return $paths;
    }

    /**
     * Count all descendant links and those outside descendant list scopes.
     * @return \SplObjectStorage<DOMElement,array{int,int}>
     */
    private static function linkCounts(\DOMDocument $document): \SplObjectStorage
    {
        $counts = new \SplObjectStorage();
        $visit = static function (DOMElement $element) use (&$visit, $counts): array {
            $all = $own = 0;
            for ($child = $element->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
                [$descendantLinks, $ownLinks] = $visit($child);
                $tag = strtolower($child->tagName);
                $all += $descendantLinks + (int) ('a' === $tag);
                if (!in_array($tag, array('ul', 'ol'), true)) $own += $ownLinks + (int) ('a' === $tag);
            }
            return $counts[$element] = array($all, $own);
        };
        foreach ($document->childNodes as $root) {
            if ($root instanceof DOMElement) $visit($root);
        }
        return $counts;
    }

    /**
     * A selector as it reads, not as it is spelled: a minifier that drops the
     * quotes around an identifier attribute value (`[fill=currentColor]`) or
     * the spaces around a combinator writes the same selector, and must not
     * make one route's copy of a rule mean something else than another's.
     */
    private static function selectorReading(string $selector): string
    {
        $selector = (string) preg_replace_callback('/\[\s*([A-Za-z_-][A-Za-z0-9_:-]*)\s*([~|^$*]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]\s"\']+))\s*(\s[iIsS])?\s*\]/', static function (array $match): string {
            $value = '' !== ($match[3] ?? '') ? $match[3] : ('' !== ($match[4] ?? '') ? $match[4] : ($match[5] ?? ''));
            $value = 1 === preg_match('/^-?[A-Za-z_][A-Za-z0-9_-]*$/', $value) ? $value : '"' . addcslashes($value, '"\\') . '"';
            return '[' . $match[1] . $match[2] . $value . (isset($match[6]) ? ' ' . strtolower(trim($match[6])) : '') . ']';
        }, trim($selector));
        $state = CssSyntaxScanner::state();
        $reading = '';
        $space = '';
        for ($offset = 0, $length = strlen($selector); $offset < $length;) {
            $combinator = 0 === $state['brackets'] && '' === $state['quote'] && str_contains('>+~', $selector[$offset]);
            $next = CssSyntaxScanner::consume($selector, $offset, $state) ?? ($offset + 1);
            if ($combinator) {
                $reading .= $selector[$offset];
                $space = '';
                $next += strspn($selector, " \t\r\n\v\f", $next);
            } elseif ($next === $offset + 1 && str_contains(" \t\r\n\v\f", $selector[$offset])) {
                $space = ' ';
            } else {
                $reading .= $space . substr($selector, $offset, $next - $offset);
                $space = '';
            }
            $offset = $next;
        }
        return (string) preg_replace('/\s+/', ' ', $reading . $space);
    }

    /**
     * A rule's reading without the selector it was read from.
     *
     * @param list<array{0:string,1:string,2:string,3:string}> $rules
     * @return list<array{0:string,1:string,2:string}>
     */
    private static function ruleReadings(array $rules): array
    {
        return array_map(static fn(array $rule): array => array($rule[0], $rule[1], $rule[2]), $rules);
    }

    /**
     * What a class's own rules resolve to on one route. Builders restate a
     * component's CSS per page, repeating a rule or emitting its breakpoint
     * override before or after the base rule. Those spellings render alike:
     * a declaration a later unconditional (or same-condition) one replaces is
     * dead, and one restating the value already in force there is redundant.
     * Rules whose properties overlap through shorthands keep their written
     * order, since replacing one would need the shorthand's expansion.
     *
     * @param list<array{0:string,1:string,2:string}> $readings Condition, selector reading, canonical declarations.
     */
    private static function classMeaning(array $readings): string
    {
        // A rule restated later under the same condition and selector wins
        // wherever the earlier copy would, so only the last copy reads.
        $last = array();
        foreach ($readings as $position => $reading) $last[implode("\0", $reading)] = $position;
        $readings = array_values(array_intersect_key($readings, array_flip($last)));
        $ordered = hash('sha256', implode("\n", array_map(static fn(array $reading): string => implode("\0", $reading), $readings)));
        $parsed = array(); $names = array();
        foreach ($readings as [$condition, $read, $style]) {
            $declarations = array();
            foreach (preg_split('/;(?![^(]*\))/', $style) ?: array() as $declaration) {
                if ('' === $declaration) continue;
                $colon = strpos($declaration, ':');
                if (false === $colon || str_contains($declaration, '"') || str_contains($declaration, "'")) return $ordered;
                $property = substr($declaration, 0, $colon);
                $declarations[$property] = substr($declaration, $colon + 1);
                if (!str_starts_with($property, '--')) $names[$property] = true;
            }
            $parsed[] = array($condition, $read, $declarations);
        }
        foreach (array_keys($names) as $name) foreach (array_keys($names) as $other) {
            if ($name !== $other && str_starts_with((string) $other, $name . '-')) return $ordered;
        }
        $live = array();
        foreach ($parsed as [$condition, $read, $declarations]) {
            foreach ($declarations as $property => $value) {
                $key = $read . "\0" . $property;
                $entries = $live[$key] ?? array();
                $important = 1 === preg_match('/!\s*important$/i', $value);
                $last = end($entries);
                $anyImportant = (bool) array_filter($entries, static fn(array $entry): bool => $entry[2]);
                // Where the entry in force already covers this condition with
                // this value, restating it changes nothing.
                if (false !== $last && ('' === $last[0] || $condition === $last[0]) && $value === $last[1] && $important === $last[2] && ($important || !$anyImportant)) continue;
                $entries = array_values(array_filter($entries, static fn(array $entry): bool => !(('' === $condition || $condition === $entry[0]) && ($important || !$entry[2]))));
                $entries[] = array($condition, $value, $important);
                $live[$key] = $entries;
            }
        }
        ksort($live, SORT_STRING);
        return hash('sha256', (string) json_encode($live, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return list<string> */
    private static function classes(DOMElement $element): array
    {
        return array_values(array_unique(array_filter(SourceDom::tokens($element->getAttribute('class')), static fn(string $class): bool => '' !== $class)));
    }
}
