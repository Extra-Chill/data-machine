<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\DocumentVariantIds;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\RenderEquivalentMarkup;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;

/**
 * The canonical form two captures of the same chrome share.
 *
 * Each captured page renders its header, footer or panel with per-document
 * detail: generated ids and hashes, the current menu item, scroll and panel
 * snapshot state, and class order. Two captures are the same chrome when
 * their identities are equal, so shared template parts and post chrome are
 * matched on identity rather than on raw markup.
 *
 * Stateless: every method is a pure function of its inputs.
 */
final class ChromeIdentity
{
    public static function document(string $markup, ?string $document = null): string
    {
        // Only generated identity is ignored; authored ids, classes and all
        // content remain significant. Device variants are compared separately.
        $markup = preg_replace('/be-inline-geometry-[a-f0-9]{16}(?:-[a-f0-9]{16})?/', '', $markup) ?? $markup;
        $references = array();
        preg_match_all('/\s(?:href|for|aria-[\w-]+)\s*=\s*([\'\"])(.*?)\1/is', $document ?? $markup, $attributes, PREG_SET_ORDER);
        foreach ($attributes as $attribute) {
            foreach (preg_split('/\s+/', html_entity_decode($attribute[2], ENT_QUOTES | ENT_HTML5)) ?: array() as $value) {
                $references[ltrim($value, '#')] = true;
            }
        }
        return self::runtimeStateIdentity($markup, $references);
    }

    /** Normalize the observation on its own element or block, never on its peers. */
    private static function runtimeStateIdentity(string $markup, ?array $references = null): string
    {
        $attribute = CaptureEvidence::RUNTIME_STATE_CLASSES;
        $hasEvidence = str_contains($markup, $attribute) || str_contains($markup, CaptureEvidence::VIEWPORT_ENTRANCE);
        if (!$hasEvidence && null === $references) return $markup;
        $pieces = $hasEvidence
            ? preg_split('/(<!--.*?-->|<[a-zA-Z](?:[^<>"\']++|"[^"]*"|\'[^\']*\')*>)/s', $markup, -1, PREG_SPLIT_DELIM_CAPTURE) ?: array($markup)
            : array($markup);
        $suffix = (string) DocumentVariantIds::suffixForClass(CaptureEvidence::MOBILE_DOCUMENT_CLASS);
        // Block attribute JSON escapes hyphens; rendered HTML keeps them literal.
        $withoutDeviceSuffix = static fn (string $piece): string => preg_replace('/' . preg_quote($suffix, '/') . '\b/', '', str_replace(str_replace('--', '\\u002d\\u002d', $suffix), $suffix, $piece)) ?? $piece;
        $blockState = null;
        foreach ($pieces as &$piece) {
            if (str_starts_with($piece, '<!--') && str_contains($piece, 'wp:')) $blockState = null;
            if (str_contains($piece, $attribute) || str_contains($piece, CaptureEvidence::VIEWPORT_ENTRANCE) || null !== $blockState) {
                if (preg_match('/^<!--\s*wp:(\S+)\s+(\{.*\})\s*(\/?)-->$/s', $piece, $block)) {
                    $attrs = json_decode($block[2], true);
                    if (is_array($attrs) && self::stripRuntimeStateFromBlock($attrs, $blockState)) {
                        if ('/' === $block[3]) $blockState = null;
                        if (null !== $references && isset($attrs['className']) && is_string($attrs['className'])) $attrs['className'] = self::documentClassIdentity($attrs['className'], false);
                        $encoded = BlockAttributes::encode($attrs);
                        $piece = '<!-- wp:' . $block[1] . ('' === $encoded ? '' : ' ' . $encoded) . ' ' . ($block[3] ? '/' : '') . '-->';
                        if (null !== $references) $piece = $withoutDeviceSuffix($piece);
                        continue;
                    }
                } elseif (preg_match('/^<([a-zA-Z][^\s\/>]*)/', $piece, $tag)) {
                    $attrs = HtmlTagScanner::attributes($piece);
                    // A block's evidence covers all of its own HTML up to its
                    // first inner block: a synthetic paragraph records the
                    // state of the link it wraps.
                    if (is_string($blockState)) $attrs[$attribute] ??= $blockState;
                    if (isset($attrs[$attribute]) || isset($attrs[CaptureEvidence::VIEWPORT_ENTRANCE])) {
                        self::stripRuntimeStateFromBlock($attrs);
                        if (null !== $references && isset($attrs['class'])) {
                            $attrs['class'] = self::documentClassIdentity($attrs['class'], false);
                        }
                        $piece = '<' . $tag[1] . HtmlSerialization::attributes($attrs, array_keys($attrs)) . (str_ends_with($piece, '/>') ? '/>' : '>');
                        if (null !== $references) $piece = $withoutDeviceSuffix($piece);
                        continue;
                    }
                }
            }
            if (null === $references) continue;
            $piece = preg_replace_callback('/("(?:anchor|id)"\s*:\s*"|\sid\s*=\s*[\'\"])(yui_\d+_[\w-]+)([\'\"])/', static fn(array $match): string => isset($references[$match[2]]) ? $match[0] : $match[1] . $match[3], $piece) ?? $piece;
            $piece = $withoutDeviceSuffix($piece);
            $piece = preg_replace_callback('/("(?:className|class)"\s*:\s*"|\bclass=")([^"]*)"/', static fn(array $match): string => $match[1] . self::documentClassIdentity($match[2], true) . '"', $piece) ?? $piece;
        }
        return implode('', $pieces);
    }

    private static function documentClassIdentity(string $value, bool $legacy): string
    {
        $classes = array_filter(preg_split('/\s+/', trim($value)) ?: array(), static fn(string $class): bool => !str_starts_with($class, EngineMarker::EDITOR_ANCHOR_PREFIX));
        if ($legacy && in_array('sqs-slide-layer-content', $classes, true)) $classes = array_diff($classes, array('scroll'));
        sort($classes, SORT_STRING);
        return implode(' ', $classes);
    }

    /**
     * Class tokens a viewport entrance adds (its recorded after state minus
     * its before state) are the same runtime state as declared runtime-state
     * classes: a route captured before or after the entrance ran renders one
     * chrome.
     */
    private static function viewportEntranceClasses(mixed $evidence): string
    {
        $class = is_string($evidence) ? (json_decode($evidence, true)['attributes']['class'] ?? null) : null;
        if (!is_string($class['before'] ?? null) || !is_string($class['after'] ?? null)) return '';
        return implode(' ', array_diff(
            preg_split('/[\t\n\f\r ]+/', $class['after'], -1, PREG_SPLIT_NO_EMPTY) ?: array(),
            preg_split('/[\t\n\f\r ]+/', $class['before'], -1, PREG_SPLIT_NO_EMPTY) ?: array()
        ));
    }

    /** Remove capture evidence and its listed tokens from serialized attribute maps. */
    private static function stripRuntimeStateFromBlock(array &$attrs, ?string &$blockState = null): bool
    {
        $name = CaptureEvidence::RUNTIME_STATE_CLASSES;
        $state = $attrs[$name] ?? $attrs['metadata']['blocksEngineRuntimeAttributes'][$name] ?? null;
        $entrance = self::viewportEntranceClasses($attrs[CaptureEvidence::VIEWPORT_ENTRANCE] ?? $attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::VIEWPORT_ENTRANCE] ?? null);
        if ('' !== $entrance) $state = trim((is_string($state) ? $state : '') . ' ' . $entrance);
        $changed = is_string($state);
        if ($changed) {
            $blockState = $state;
            unset($attrs[$name], $attrs['metadata']['blocksEngineRuntimeAttributes'][$name]);
            foreach (array('class', 'className') as $key) {
                if (!is_string($attrs[$key] ?? null)) continue;
                $classes = array_diff(
                    preg_split('/[\t\n\f\r ]+/', $attrs[$key], -1, PREG_SPLIT_NO_EMPTY) ?: array(),
                    preg_split('/[\t\n\f\r ]+/', $state, -1, PREG_SPLIT_NO_EMPTY) ?: array()
                );
                if (array() === $classes) unset($attrs[$key]); else $attrs[$key] = implode(' ', $classes);
            }
            if (array() === ($attrs['metadata']['blocksEngineRuntimeAttributes'] ?? null)) unset($attrs['metadata']['blocksEngineRuntimeAttributes']);
            if (array() === ($attrs['metadata'] ?? null)) unset($attrs['metadata']);
        }
        foreach ($attrs as &$value) {
            if (is_array($value)) $changed = self::stripRuntimeStateFromBlock($value) || $changed;
        }
        return $changed;
    }

    /**
     * A captured panel's snapshot (`data-blocks-engine-capture-existing-panel`)
     * is capture evidence of the panel's resting presentation, recorded per
     * route. Its HTML carries that route's current-page state and route-numbered
     * ids (a drawer's active link, `nav-414-navId-mobile`), so routes sharing one
     * drawer record different snapshots. The compiler already projected the
     * panel from it, so the plan carries it as evidence nothing renders. Chrome
     * identity compares the snapshot's structure instead: element names, link
     * targets and text.
     */
    private static function capturedPanelStructureIdentity(string $markup): string
    {
        if (!str_contains($markup, CaptureEvidence::EXISTING_PANEL)) return $markup;
        $name = preg_quote(CaptureEvidence::EXISTING_PANEL, '/');
        // Serialized block attributes escape quotes as \u0022, so the value has none.
        $markup = preg_replace_callback('/"' . $name . '":"([^"]*)"/', static function (array $match): string {
            $snapshot = json_decode('"' . $match[1] . '"');
            return is_string($snapshot) ? '"' . CaptureEvidence::EXISTING_PANEL . '":"' . self::capturedPanelSnapshotStructure($snapshot) . '"' : $match[0];
        }, $markup) ?? $markup;

        return preg_replace_callback('/\s' . $name . '="([^"]*)"/', static fn (array $match): string => ' ' . CaptureEvidence::EXISTING_PANEL . '="' . self::capturedPanelSnapshotStructure(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5)) . '"', $markup) ?? $markup;
    }

    private static function capturedPanelSnapshotStructure(string $snapshot): string
    {
        $decoded = json_decode($snapshot, true);
        if (!is_array($decoded)) return hash('sha256', $snapshot);
        array_walk_recursive($decoded, static function (&$value, $key): void {
            if ('html' !== $key || !is_string($value)) return;
            $signature = array();
            $walk = static function (\DOMNode $node) use (&$walk, &$signature): void {
                foreach ($node->childNodes as $child) {
                    if ($child instanceof \DOMElement) {
                        $signature[] = '<' . strtolower($child->tagName) . ($child->hasAttribute('href') ? ' ' . $child->getAttribute('href') : '') . '>';
                        $walk($child);
                        $signature[] = '</>';
                    } elseif (XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent)) {
                        $signature[] = trim((string) $child->textContent);
                    }
                }
            };
            $walk(HtmlSerialization::parseFragment('<div>' . $value . '</div>'));
            $value = 'structure:' . hash('sha256', implode("\0", $signature));
        });

        return hash('sha256', (string) json_encode($decoded));
    }

    public static function markup(string $markup): string
    {
        $markup = self::runtimeStateIdentity($markup);
        $markup = self::dialogPanelStateIdentity($markup);
        $markup = self::nativeWrapperEncoding($markup);
        // Emission-only landmark transport must not prevent producer/capture matching.
        $markup = str_replace(array(',"className":"blocks-engine-shell-landmark"', ' blocks-engine-shell-landmark'), '', $markup);
        $markup = RestingNavigation::markup($markup, true);
        $markup = self::capturedPanelStructureIdentity($markup);
        $markup = self::normalizeRenderIds($markup);
        $markup = self::withoutScrollStateCarrierIdentity($markup);
        $markup = self::withoutCaptureNodeIds($markup);
        $markup = self::withoutMarkerSubjectClasses($markup);
        $markup = preg_replace('/\s*' . EngineMarker::patternBody() . '/', '', $markup) ?? $markup;
        $markup = preg_replace('/\s*(?:' . EngineMarker::specificityPatternBody('specificity-class') . '|blocks-engine-disclosure-summary-[a-f0-9]{6,}(?:-\d+)?)/', '', $markup) ?? $markup;
        // A captured dialog's generated id, and its triggers' ids, carry a per-document hash;
        // the capture's own panel handle (id, panel attribute, aria-controls) carries a per-document ordinal.
        $markup = preg_replace('/\b' . preg_quote(CaptureEvidence::DIALOG_CLASS, '/') . '-\d+\b/', CaptureEvidence::DIALOG_CLASS, $markup) ?? $markup;
        $markup = preg_replace('/blocks-engine-dialog-trigger-[a-f0-9]+-(\d+)/', 'blocks-engine-dialog-trigger-$1', $markup) ?? $markup;
        $markup = preg_replace('/blocks-engine-dialog-[a-f0-9]{16}\b/', 'blocks-engine-dialog', $markup) ?? $markup;
        $markup = preg_replace('/\s*be-inline-geometry-[a-f0-9]{16}(?:-[a-f0-9]{16})?/', '', $markup) ?? $markup;
        $markup = preg_replace('/--blocks-engine-richtext-marker:\s*blocks-engine-richtext-[a-f0-9]+-\d+;?/', '', $markup) ?? $markup;
        $markup = preg_replace('/(?:\.\.\/)+assets\//', 'assets/', $markup) ?? $markup;
        if (!preg_match('/<pre\b|white-space\s*:\s*(?:pre|break-spaces)/i', $markup)) $markup = preg_replace('/\s*\n\s*/', "\n", $markup) ?? $markup;
        $markup = preg_replace('/\bblock-[a-f0-9]{16,}\b/', 'block', $markup) ?? $markup;
        $markup = preg_replace('/("url":"[^"#\s]+)#(?:\\\\u0022|[^"\\\\])+/', '$1', $markup) ?? $markup;
        $markup = preg_replace_callback('/"className":"([^"]*)"/', static function (array $match): string {
            $classes = preg_split('/\s+/', trim($match[1])) ?: array();
            sort($classes, SORT_STRING);
            return '"className":"' . implode(' ', $classes) . '"';
        }, $markup) ?? $markup;
        $markup = RestingNavigation::withoutMenuSelection($markup);
        $markup = preg_replace_callback('/\sclass="([^"]*)"/', static fn (array $match): string => ' class="' . implode(' ', array_filter(preg_split('/\s+/', trim($match[1])) ?: array(), static fn (string $class): bool => !self::isInheritedNavigationLinkColor($class))) . '"', $markup) ?? $markup;
        // Block comments were canonicalized as JSON above; only the rendered HTML
        // between them is read as tags.
        $markup = implode('', array_map(static fn (string $piece): string => str_starts_with($piece, '<!--') ? $piece : RenderEquivalentMarkup::canonical($piece, true), preg_split('/(<!--.*?-->)/s', $markup, -1, PREG_SPLIT_DELIM_CAPTURE) ?: array($markup)));
        return ChromeStackingIdentity::normalize(ShellLandmarkPolicy::withoutResponsiveCorrespondenceMarkup($markup));
    }

    /**
     * Box-tree node ids are route-local capture observations: the same chrome
     * captured on two routes carries different ones. They are evidence for the
     * compiler, never authored markup, wherever they survive (rendered HTML or
     * a block attribute that keeps source attributes).
     */
    private static function withoutCaptureNodeIds(string $markup): string
    {
        $name = preg_quote(BoxTree::NODE_ATTRIBUTE, '/');
        $markup = preg_replace('/\s' . $name . '\s*=\s*(?:\\\\u0022|\\\\"|"|&quot;)[^"\\\\&]*(?:\\\\u0022|\\\\"|"|&quot;)/', '', $markup) ?? $markup;
        return preg_replace('/"' . $name . '"\s*:\s*"[^"]*",|,"' . $name . '"\s*:\s*"[^"]*"|"' . $name . '"\s*:\s*"[^"]*"/', '', $markup) ?? $markup;
    }

    /**
     * A subject class restates one class token of its carrier. When that token
     * is itself an allocated engine marker (a state marker the page's own
     * cascade added before projection), the restatement is as generated as the
     * marker and leaves identity with it.
     */
    private static function withoutMarkerSubjectClasses(string $markup): string
    {
        if (!preg_match_all('/' . EngineMarker::patternBody() . '/', $markup, $markers)) return $markup;
        // One fixed pattern for the subject-class token shape and a set lookup:
        // an alternation of every marker's subject class outgrows PCRE's
        // pattern size on large sites.
        $subjects = array();
        foreach (array_unique($markers[0]) as $marker) $subjects[EngineMarker::subjectClassClass($marker)] = true;
        return preg_replace_callback('/\s*(' . preg_quote(EngineMarker::SUBJECT_CLASS_PREFIX, '/') . '[a-f0-9]{12})(?![\w-])/', static fn(array $match): string => isset($subjects[$match[1]]) ? '' : $match[0], $markup) ?? $markup;
    }

    /** Compare captured dialog HTML with the same primitive as live source chrome. */
    private static function dialogPanelStateIdentity(string $markup): string
    {
        if (!str_contains($markup, CaptureEvidence::DIALOG_PANEL_STATE)) return $markup;
        $normalize = static function (string $snapshot): string {
            $state = json_decode($snapshot, true);
            if (!is_array($state) || !is_string($state['html'] ?? null)) return $snapshot;
            $state['html'] = \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\SourceShells::identity('<div>' . $state['html'] . '</div>');
            return (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        };
        $walk = static function (array $attrs) use (&$walk, $normalize): array {
            foreach ($attrs as $key => $value) {
                if (is_array($value)) $attrs[$key] = $walk($value);
                elseif (is_string($value) && (CaptureEvidence::DIALOG_PANEL_STATE === $key || ('value' === $key && CaptureEvidence::DIALOG_PANEL_STATE === ($attrs['name'] ?? null)))) $attrs[$key] = $normalize($value);
            }
            return $attrs;
        };
        $markup = preg_replace_callback('/<!--\s*wp:(\S+)\s+(\{.*?\})\s*(\/?)-->/s', static function (array $match) use ($walk): string {
            $attrs = json_decode($match[2], true);
            return is_array($attrs) ? '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($walk($attrs)) . ' ' . $match[3] . '-->' : $match[0];
        }, $markup) ?? $markup;
        return preg_replace_callback('/(' . preg_quote(CaptureEvidence::DIALOG_PANEL_STATE, '/') . '=")([^"]*)(")/', static fn(array $match): string => $match[1] . htmlspecialchars($normalize(html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5)), ENT_QUOTES | ENT_HTML5, 'UTF-8') . $match[3], $markup) ?? $markup;
    }

    /** Expand folded wrappers for comparison only; saved templates keep their depth budget. */
    private static function nativeWrapperEncoding(string $markup): string
    {
        $stack = array();
        // The generated-block namespace is consumer-owned.
        return preg_replace_callback('/<!--\s*(\/?)wp:([a-z0-9-]+)\/layout-shell\b(.*?)-->/s', static function (array $match) use (&$stack): string {
            if ('' !== $match[1]) return array_pop($stack) ?? $match[0];
            $attrs = json_decode(trim($match[3]), true);
            if (!is_array($attrs['wrappers'] ?? null)) {
                $stack[] = '<!-- /wp:' . $match[2] . '/layout-shell -->';
                return $match[0];
            }
            $opening = '';
            $closing = '';
            foreach ($attrs['wrappers'] as $wrapper) {
                $tag = $wrapper['tagName'] ?? 'div';
                $attributes = $wrapper['attributes'] ?? array();
                $group = array();
                if ('div' !== $tag) $group['tagName'] = $tag;
                if (isset($attributes['class'])) $group['className'] = $attributes['class'];
                if (isset($attributes['id'])) $group['anchor'] = $attributes['id'];
                $opening .= '<!-- wp:group ' . BlockAttributes::encode($group) . ' -->';
                // Insert each native boundary between the saved wrapper tags.
                $opening .= '<' . $tag;
                foreach ($attributes as $name => $value) $opening .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
                $opening .= '>';
                $closing = '</' . $tag . '><!-- /wp:group -->' . $closing;
            }
            $stack[] = $closing;
            return $opening;
        }, self::withoutFoldedWrapperHtml($markup)) ?? $markup;
    }

    /** Remove only the saved wrapper tags that the comparison expansion recreates. */
    private static function withoutFoldedWrapperHtml(string $markup): string
    {
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
        $edits = array();
        foreach ($index->ranges() as $range) {
            $block = substr($markup, $range['offset'], $range['length']);
            if (!preg_match('/^<!-- wp:([a-z0-9-]+)\/layout-shell (\{.*?\}) -->/s', $block, $match)) continue;
            $attrs = json_decode($match[2], true);
            if (!is_array($attrs['wrappers'] ?? null)) continue;
            $children = $index->children($range);
            if (array() === $children) continue;
            $start = $range['offset'] + strlen($match[0]);
            $end = $children[array_key_last($children)]['offset'] + $children[array_key_last($children)]['length'];
            $edits[$start] = $children[0]['offset'] - $start;
            $edits[$end] = $range['offset'] + $range['length'] - strlen('<!-- /wp:' . $match[1] . '/layout-shell -->') - $end;
        }
        krsort($edits);
        foreach ($edits as $offset => $length) $markup = substr_replace($markup, '', $offset, $length);
        return $markup;
    }

    private static function withoutScrollStateCarrierIdentity(string $markup): string
    {
        $markup = preg_replace('/<!--\s*(\/?)wp:[a-z0-9-]+\/scroll-state\b/', '<!-- $1wp:group', $markup) ?? $markup;
        $markup = preg_replace('/\s*data-blocks-engine-scroll-state="true"/', '', $markup) ?? $markup;
        $markup = preg_replace('/\s*data-blocks-engine-scroll-state-config="[^"]*"/', '', $markup) ?? $markup;
        $markup = preg_replace('/\s*(?:wp-block-group|blocks-engine-empty-visual-group|blocks-engine-css-owned-layout|' . preg_quote(EngineMarker::EDITOR_ANCHOR_PREFIX, '/') . '[A-Za-z0-9_-]+)\b/', '', $markup) ?? $markup;
        $markup = preg_replace('/class="\s+/', 'class="', $markup) ?? $markup;
        $markup = self::canonicalizeIdentityBlockComments($markup);
        return self::withoutEmptyGroupStyleIdentity($markup);
    }

    /**
     * A resting navigation-link colour of `inherit` asks the link to use its
     * navigation's colour, which is what core navigation renders by default.
     * Whether a page's cascade restated that default does not change the chrome.
     */
    private static function isInheritedNavigationLinkColor(string $class): bool
    {
        static $inherited = null;
        if (null === $inherited) {
            $inherited = array();
            for ($mask = 0; $mask <= 15; ++$mask) $inherited['blocks-engine-navigation-link-color-' . hash('sha256', "inherit\0" . $mask)] = true;
        }
        return isset($inherited[$class]);
    }

    private static function canonicalizeIdentityBlockComments(string $markup): string
    {
        return preg_replace_callback('/<!--\s*wp:(?!\/).*?-->/s', static function (array $match): string {
            if (!preg_match('/^<!--\s*wp:(\S+)\s+(\{.*\})\s*(\/?)-->$/s', $match[0], $parts)) return $match[0];
            $attrs = json_decode($parts[2], true);
            if (!is_array($attrs)) return $match[0];
            unset($attrs['config'], $attrs['metadata']['blocksEngineScrollState'], $attrs['metadata']['blocksEngineNavigationOpener']);
            if (isset($attrs['metadata']) && array() === $attrs['metadata']) unset($attrs['metadata']);
            if (in_array($attrs['metadata']['name'] ?? null, array('Header', 'Footer'), true) && 1 === count($attrs['metadata'])) unset($attrs['metadata']);
            if (array('typography' => array('lineHeight' => '1')) === ($attrs['style'] ?? null)) unset($attrs['style']);
            foreach (array('margin', 'padding') as $box) {
                if (!is_array($attrs['style']['spacing'][$box] ?? null)) continue;
                foreach ($attrs['style']['spacing'][$box] as $side => $value) if (is_string($value)) $attrs['style']['spacing'][$box][$side] = RenderEquivalentMarkup::canonicalZeroLength($value);
            }
            // Rendered HTML a block carries as an attribute (its content, a
            // label's markup) reads like the HTML between block comments.
            foreach ($attrs as $name => $value) if (is_string($value) && ('content' === $name || preg_match('/<[a-zA-Z]/', $value))) $attrs[$name] = RenderEquivalentMarkup::canonical($value, true);
            if (is_string($attrs['className'] ?? null)) {
                $classes = array_values(array_filter(preg_split('/\s+/', trim($attrs['className'])) ?: array(), static fn(string $class): bool => '' !== $class && 'wp-block-group' !== $class && 'blocks-engine-empty-visual-group' !== $class && 'blocks-engine-css-owned-layout' !== $class && null === EngineMarker::editorAnchorId($class) && !self::isInheritedNavigationLinkColor($class)));
                sort($classes, SORT_STRING);
                if (array() === $classes) unset($attrs['className']); else $attrs['className'] = implode(' ', $classes);
            }
            self::canonicalizeIdentityStyles($attrs);
            self::ksortRecursive($attrs);
            $encoded = BlockAttributes::encode($attrs);
            return '' !== $encoded ? '<!-- wp:' . $parts[1] . ' ' . $encoded . ' ' . $parts[3] . '-->' : $match[0];
        }, $markup) ?? $markup;
    }

    /** Canonicalize declaration strings, leaving Core's structured style objects intact.
     * @param array<string,mixed> $attrs
     */
    private static function canonicalizeIdentityStyles(array &$attrs): void
    {
        foreach ($attrs as $name => &$value) {
            if (CaptureEvidence::VIEWPORT_ENTRANCE === $name) {
                unset($attrs[$name]);
            } elseif (CaptureEvidence::DEVICE_INLINE === $name && is_string($value)) {
                $value = RenderEquivalentMarkup::canonicalDeviceStyles($value, true);
            } elseif (is_array($value)) {
                $hadValues = array() !== $value;
                self::canonicalizeIdentityStyles($value);
                if ($hadValues && array() === $value) unset($attrs[$name]);
            } elseif (is_string($value) && str_contains($value, ':') && ('style' === $name || str_ends_with((string) $name, 'Style'))) {
                $value = RenderEquivalentMarkup::canonicalStyle($value, true);
                if ('' === $value) unset($attrs[$name]);
            }
        }
    }

    /** @param array<string,mixed> $value */
    private static function ksortRecursive(array &$value): void
    {
        ksort($value);
        foreach ($value as &$child) if (is_array($child)) self::ksortRecursive($child);
    }

    private static function withoutEmptyGroupStyleIdentity(string $markup): string
    {
        return preg_replace_callback('/<!-- wp:group (\{[^>]*\}) -->(\s*<[a-z0-9]+[^>]*>\s*<\/[a-z0-9]+>\s*)<!-- \/wp:group -->/', static function (array $match): string {
            $attrs = json_decode($match[1], true);
            if (!is_array($attrs) || !isset($attrs['style'])) return $match[0];
            unset($attrs['style']);
            self::ksortRecursive($attrs);
            $encoded = BlockAttributes::encode($attrs);
            $html = preg_replace('/\sstyle="[^"]*"/', '', $match[2]) ?? $match[2];
            return '' !== $encoded ? '<!-- wp:group ' . $encoded . ' -->' . $html . '<!-- /wp:group -->' : $match[0];
        }, $markup) ?? $markup;
    }

    /** Timestamp-like builder ids and React useId tokens are render noise, not authored anchors. */
    private static function normalizePerRenderIdTokens(string $value): string
    {
        return preg_replace('/(?:^id[0-9]{13}$|:r[0-9a-z]+:|«r[0-9a-z]+»|_r_[0-9a-z]+_)/iu', 'id-render', $value) ?? $value;
    }

    private static function normalizeRenderIds(string $markup): string
    {
        $html = static fn(string $value): string => preg_replace_callback('/\\b(id|for|aria-controls|aria-labelledby|aria-describedby|data-element-id)=("|\')([^"\']*)\\2/i', static fn(array $m): string => $m[1] . '=' . $m[2] . self::normalizePerRenderIdTokens($m[3]) . $m[2], $value) ?? $value;
        $normalize = static function (array $attrs) use (&$normalize, $html): array {
            foreach ($attrs as $key => $value) {
                if (is_array($value)) $attrs[$key] = $normalize($value);
                elseif (is_string($value)) $attrs[$key] = in_array($key, array('anchor', 'id', 'for', 'aria-controls', 'aria-labelledby', 'aria-describedby', 'data-element-id'), true) ? self::normalizePerRenderIdTokens($value) : $html($value);
            }
            return $attrs;
        };
        $markup = preg_replace_callback('/<!--\\s*wp:(\\S+)\\s+(\\{.*?\\})\\s*(\\/?)-->/s', static function (array $m) use ($normalize): string {
            $attrs = json_decode($m[2], true);
            return is_array($attrs) ? '<!-- wp:' . $m[1] . ' ' . BlockAttributes::encode($normalize($attrs)) . ' ' . $m[3] . '-->' : $m[0];
        }, $markup) ?? $markup;
        return $html($markup);
    }
}
