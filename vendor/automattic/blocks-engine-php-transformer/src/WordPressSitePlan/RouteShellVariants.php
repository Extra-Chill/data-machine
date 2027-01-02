<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;
use Automattic\BlocksEngine\PhpTransformer\Support\RequestToken;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache;

/** Identifies route-specific shell parts and normalizes route-local presentation for sharing. */
final class RouteShellVariants
{
    /** Page key holding each area's bracketed route-edge shell, by area, until shell extraction ends. */
    public const ROUTE_EDGE_ROWS = '_route_edge_shells';

    public function __construct(
        private readonly RouteLinks $links,
        private readonly ShellCandidateDiscovery $discovery,
        private readonly ShellRuntimeBindings $bindings
    ) {
    }

    /**
     * The copy a landmark shows: its text runs and its navigation items'
     * labels and destinations, which live in block attributes.
     *
     * @return list<string>
     */
    private static function chromeCopy(string $markup): array
    {
        $copy = self::textRuns($markup);
        preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s+(\{.*?\})\s*\/?-->/s', $markup, $items);
        foreach ($items[1] as $json) {
            $attrs = json_decode($json, true);
            // A label is rich text: compare the words it shows, not its
            // generated classes, which carry the route's current-item state.
            if (is_array($attrs)) $copy[] = implode(' ', self::textRuns((string) ($attrs['label'] ?? ''))) . "\0" . (string) ($attrs['url'] ?? '');
        }
        return $copy;
    }

    /**
     * Authored classes on a landmark's menus, without generated ones: the
     * menu's own presentation (a dark start-page bar), not item state.
     *
     * @return list<string>
     */
    private static function navigationClasses(string $markup): array
    {
        preg_match_all('/<!--\s*wp:navigation\s+(\{.*?\})\s*\/?-->/s', $markup, $menus);
        $classes = array();
        foreach ($menus[1] as $json) {
            $tokens = preg_split('/\s+/', (string) (json_decode($json, true)['className'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            $authored = array_values(array_filter($tokens, static fn(string $class): bool => !str_starts_with($class, 'blocks-engine-')));
            sort($authored);
            $classes[] = implode(' ', $authored);
        }
        return $classes;
    }

    public static function textRuns(string $markup): array
    {
        $source = preg_replace(array('/<!--.*?-->/s', '#<(script|style|template)\b[^>]*>.*?</\1\s*>#is'), '', $markup) ?? '';
        $runs = array();
        foreach (preg_split('/<[^>]*>/', $source) ?: array() as $run) {
            $run = trim(preg_replace('/\s+/u', ' ', html_entity_decode($run, ENT_QUOTES | ENT_HTML5)) ?? '');
            if (preg_match('/[\p{L}\p{N}]/u', $run)) $runs[$run] = $run;
        }
        return array_values($runs);
    }

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param list<int> $indexes
     * @return array<string,mixed> Each route's ancestor context, by page source path.
     */
    public static function routeAncestorContexts(array $pages, array $indexes, callable $context): array
    {
        $contexts = array();
        foreach ($indexes as $index) $contexts[(string) $pages[$index]['source_path']] = $context($index);
        return $contexts;
    }

    /**
     * A shared landmark can have route-local presentation. Keep those
     * variants editable without substituting the dominant route's paint.
     * A matching source anchor or authored landmark wrapper proves shell
     * ownership; unrelated article headers must not be promoted. A route
     * whose header is the shared one plus menu items into its own sections
     * gets a variant too, and is no longer reported as an exclusion.
     *
     * A route's own document-level header or footer (the page's banner or
     * contentinfo landmark, outside any content region) is that route's site
     * chrome even when its copy differs from the shared part's, such as a
     * different call to action. Templates never bind a part over content
     * that still carries such a landmark, so it moves to a route variant
     * once it shares a destination, image or text with the shared part.
     *
     * Bindings stay anchored on the route markup as each variant leaves it:
     * a later area (a mobile header after a desktop footer in a device
     * bundle) must read its own bindings at their current positions.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $parts @param array<int,array<string,mixed>> $diagnostics @param array<int,array<string,mixed>> $runtimeDeclarations @param array{ids:array<string,true>,patterns:list<array{0:string,1:string}>,classes?:array<string,true>,markers?:array<string,true>} $stylesheetIds
     * @param \Closure(string, array<string,mixed>): ?string $withoutNestedShell
     * @param \Closure(array<int,array<string,mixed>>, array<string,string>, array<string,string>): array<int,array<string,mixed>> $reanchorPageBindings Declarations, route markup before and after, by source path.
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>}
     */
    public function withRouteLocalShellVariants(array $pages, array $parts, array $diagnostics, array $runtimeDeclarations, \Closure $withoutNestedShell, \Closure $reanchorPageBindings, array $stylesheetIds = array('ids' => array(), 'patterns' => array())): array
    {
        $reanchor = static fn(array $declarations, array $before, array $after): array => $before['canonical_block_markup'] === $after['canonical_block_markup'] ? $declarations
            : $reanchorPageBindings($declarations, array($before['source_path'] => $before['canonical_block_markup']), array($after['source_path'] => $after['canonical_block_markup']));
        foreach ($parts as $part) {
            $area = (string) ($part['area'] ?? '');
            if (!in_array($area, array('header', 'footer'), true)) continue;
            $partIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($part['canonical_block_markup']);
            $anchors = array();
            $wrappers = array();
            foreach ($partIndex->tokens() as $token) {
                if ($token['closing']) continue;
                $attrs = json_decode($token['attributes'], true);
                if ($area !== ($attrs['tagName'] ?? null)) continue;
                $wrapper = array($attrs['style'] ?? array(), $attrs['className'] ?? '');
                if (!empty($attrs['anchor'])) $anchors[$attrs['anchor']] = $wrapper;
                elseif (!empty($attrs['className'])) $wrappers[] = $wrapper;
            }
            // A page-level footer has no enclosing wrapper, which the capture
            // edge pass requires of footer candidates.
            $captureEdges = 'header' === $area;
            // Compare the landmark, not the part: a route-edge part can also
            // carry chrome before it (a skip link) that the route row lacks.
            $partRows = $this->discovery->nestedLandmarkCandidates($partIndex, (string) $part['source_path'], $area, $captureEdges);
            $partLandmark = 1 === count($partRows) ? $partRows[0]['markup'] : $part['canonical_block_markup'];
            $partCopy = self::chromeCopy($partLandmark);
            $partNavigationClasses = self::navigationClasses($partLandmark);
            $entryTie = 1 === count($part['provenance']['sources'] ?? array());
            foreach ($pages as $index => $page) {
                // Do not promote a second occurrence on a route that already
                // contributed its shell, or one retained for unsafe placement.
                if (isset($part['provenance']['sources'][$page['source_path']])) continue;
                $excluded = array_filter($diagnostics, static fn(array $d): bool => $area === ($d['area'] ?? null) && (bool) array_filter($d['exclusions'] ?? array(), static fn(array $e): bool => $page['source_path'] === ($e['source_path'] ?? null) && 'non_equivalent' === ($e['reason'] ?? null)));
                if (array() === $excluded) continue;
                $pageIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($page['canonical_block_markup']);
                $rows = $this->discovery->nestedLandmarkCandidates($pageIndex, $page['source_path'], $area, $captureEdges);
                // Without a landmark block, the route's own chrome edge is its
                // shell, as it is for the routes the shared part came from.
                $edgeRow = array() === $rows && array() !== ($rows = self::routeEdgeRows($page, $area));
                // Nor need the shared part have come from a landmark: the route's
                // version is then found the same way, by its place and its menu.
                $unlabeled = array() === $rows && array() !== ($rows = $this->discovery->unlabeledChromeRows($pageIndex, $page['source_path'], $area));
                $bundle = $this->routeDeviceBundlePart($pages, $index, $area, $rows, $parts, $partLandmark, $runtimeDeclarations, $withoutNestedShell, $stylesheetIds['markers'] ?? array());
                if (null !== $bundle) {
                    [$pages, $parts, $diagnostic, $runtimeDeclarations] = $bundle;
                    $diagnostics[] = $diagnostic;
                    $runtimeDeclarations = $reanchor($runtimeDeclarations, $page, $pages[$index]);
                    continue;
                }
                if (1 !== count($rows)) continue;
                $row = $rows[0];
                $anchorVariant = 'header' === $area && $this->addsOnlySameDocumentAnchorItems($page, $part, $pages, $stylesheetIds);
                $tokens = (new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($row['markup']))->tokens();
                $attrs = json_decode($tokens[0]['attributes'] ?? '', true);
                $wrapper = array($attrs['style'] ?? array(), $attrs['className'] ?? '');
                $sharedWrapper = $anchors[$attrs['anchor'] ?? ''] ?? null;
                // An unanchored landmark can still prove route-shell ownership
                // through the same authored wrapper and copy. Keep its layout
                // in a route-local part rather than freezing the donor's paint.
                if (null === $sharedWrapper && empty($attrs['anchor']) && in_array($wrapper, $wrappers, true)) $sharedWrapper = $wrapper;
                // The shared header's copy proves this is the site chrome in a
                // route-specific presentation (#6723), not an article header:
                // it moves to its own variant part rather than staying content.
                $copy = self::chromeCopy($row['markup']);
                // A bracketed route edge is proven chrome by the repeated
                // blocks around it {@see bracketedEdgeLength()}. A page
                // landmark is when it shares what the site part shows, or when
                // the site part is the entry route's alone: the two page
                // landmarks tied, so each is its route's chrome by declaration.
                // A page hero in a header element can hold a menu too, so for
                // headers menu items alone do not prove chrome.
                // A section or div named footer that ends the page is that
                // route's footer as a contentinfo landmark is.
                $pageChrome = $edgeRow || $unlabeled && self::sharesChrome($row['markup'], $partLandmark, 'footer' === $area) || (!empty($row['named_page_footer']) || (!empty($row['document_level']) || !empty($row['page_landmark'])) && $area === ShellLandmarkPolicy::landmarkKind((string) ($attrs['tagName'] ?? ''))) && ($entryTie || self::sharesChrome($row['markup'], $partLandmark, 'footer' === $area));
                if (!$anchorVariant && !$pageChrome && (array() === $copy || $copy !== $partCopy)) continue;
                $bindings = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, array($row));
                if ($bindings['blocked']) continue;
                // Navigation-only exclusions (which item is current) remain
                // route-owned unless the copy (a menu with other items or
                // another order), layout, menu styling or device visibility
                // differs. A bound control, however, must move with its shell
                // into an editable part, even when block layout is identical.
                if (!$anchorVariant && ($copy === $partCopy || array() !== $bindings['refs']) && (!empty($attrs['anchor']) || (array() === $bindings['refs'] && str_contains($row['markup'], '<!-- wp:navigation '))) && $wrapper === $sharedWrapper
                    && self::navigationClasses($row['markup']) === $partNavigationClasses
                    && self::descendantShellLayout($row['markup']) === self::descendantShellLayout($part['canonical_block_markup'])
                    && self::deviceVisibility($row['markup']) === self::deviceVisibility($partLandmark)) continue;
                $hoist = array() === $bindings['refs'] ? null : $this->bindings->sharedShellBindingHoist($runtimeDeclarations, $pages, array($index), array($index => $bindings['refs']), $row + array('template_part_markup' => $row['markup']), $area);
                if (array() !== $bindings['refs'] && null === $hoist) continue;
                $edges = array($index => array($row + array('identity' => $row['identity_markup'], 'nested' => true, 'unlabeled' => $unlabeled)));
                $slug = $area . '-' . substr(hash('sha256', $page['source_path']), 0, 12);
                $partSourcePath = 'wordpress-site-plan/shared/' . $slug . '#' . $area;
                $variantDeclarations = null === $hoist ? $runtimeDeclarations : ShellRuntimeBindings::applySharedShellBindingHoist($runtimeDeclarations, $hoist, $partSourcePath);
                $variants = $this->edgeVariantParts($pages, $edges, array(array('indexes' => array($index), 'length' => 1)), $area, array_fill_keys(array_column($parts, 'slug'), true), $variantDeclarations, $slug);
                // Routes whose variant is an earlier route's, apart from which
                // menu item is current, render that part rather than a copy.
                [$twin, $twinMarkup] = (null === $hoist && 1 === count($variants['parts']) ? self::routeVariantTwin($parts, $variants['parts'][0], $pages) : null) ?? array(null, '');
                if (null !== $twin) {
                    $parts[$twin]['canonical_block_markup'] = $twinMarkup;
                    $parts[$twin]['content_hash'] = WordPressSitePlan::contentHash($twinMarkup);
                    $reserved = array_fill_keys(array_column($parts, 'slug'), true);
                    unset($reserved[$parts[$twin]['slug']]);
                    $shared = $this->edgeVariantParts($pages, $edges, array(array('indexes' => array($index), 'length' => 1)), $area, $reserved, $variantDeclarations, $parts[$twin]['slug']);
                    $parts[$twin]['placement']['source_paths'][] = $page['source_path'];
                    $parts[$twin]['provenance']['sources'] += $shared['parts'][0]['provenance']['sources'] ?? array();
                    ksort($parts[$twin]['provenance']['sources'], SORT_STRING);
                    $variants = array('pages' => $shared['pages'], 'parts' => array(), 'diagnostics' => array());
                }
                if (array() !== $variants['parts'] || null !== $twin) $runtimeDeclarations = $variantDeclarations;
                if (($anchorVariant || $pageChrome) && (array() !== $variants['parts'] || null !== $twin)) {
                    foreach ($diagnostics as &$diagnostic) {
                        if ($area === ($diagnostic['area'] ?? null) && isset($diagnostic['exclusions'])) $diagnostic['exclusions'] = array_values(array_filter($diagnostic['exclusions'], static fn(array $exclusion): bool => $page['source_path'] !== ($exclusion['source_path'] ?? null)));
                    }
                    unset($diagnostic);
                }
                $pages = $variants['pages'];
                $runtimeDeclarations = $reanchor($runtimeDeclarations, $page, $pages[$index]);
                array_push($parts, ...$variants['parts']);
                array_push($diagnostics, ...$variants['diagnostics']);
            }
        }
        return array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $runtimeDeclarations, 'diagnostics' => $diagnostics);
    }

    /**
     * The bracketed route edge recorded for a route {@see bracketedEdgeLength()},
     * while its range still holds the markup the edge pass recorded.
     *
     * @param array<string,mixed> $page
     * @return list<array<string,mixed>>
     */
    private static function routeEdgeRows(array $page, string $area): array
    {
        $row = $page[self::ROUTE_EDGE_ROWS][$area] ?? null;
        if (!is_array($row) || substr((string) $page['canonical_block_markup'], $row['offset'], $row['length']) !== $row['markup']) return array();
        return array($row);
    }

    /**
     * A route that keeps one copy of its chrome per device document cannot
     * join a part built from routes with one copy: its shell candidate is a
     * device bundle. Bind that bundle to the route's own template as a
     * route variant part, as the dominant bundle part is bound, instead of
     * leaving every device copy in post content. Routes with the same bundle
     * markup share one part, as do routes whose bundles differ only in
     * engine markers no stylesheet names {@see sameBundleMarkup()}.
     * Runtime bindings in the bundle (a cart link) move with it, as they do
     * for the dominant bundle part.
     *
     * @param array<int,array<string,mixed>> $pages @param list<array<string,mixed>> $rows @param array<int,array<string,mixed>> $parts @param array<int,array<string,mixed>> $runtimeDeclarations
     * @param \Closure(string, array<string,mixed>): ?string $withoutNestedShell
     * @param array<string,true> $styledMarkers Engine markers a stylesheet selector names.
     * @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>,2:array<string,mixed>,3:array<int,array<string,mixed>>}|null
     */
    private function routeDeviceBundlePart(array $pages, int $index, string $area, array $rows, array $parts, string $partLandmark, array $runtimeDeclarations, \Closure $withoutNestedShell, array $styledMarkers = array()): ?array
    {
        $page = $pages[$index];
        $candidates = array_values(array_filter($page['shell_candidates'] ?? array(), static fn(array $candidate): bool => $area === ($candidate['area'] ?? null)));
        if (1 !== count($candidates) || empty($candidates[0]['device_document_bundle']) || count($rows) < 2) return null;
        $candidate = $candidates[0];
        if ('header' === $area && ShellCandidateDiscovery::leavesStyledHeaderAncestors($this->discovery->markupIndex($page['canonical_block_markup']), $rows)) return null;
        // Each device copy must show the shared part's chrome. A copy is
        // already its document's own landmark, so the menu items it shares
        // count too: a header that is only the site menu shows nothing else.
        foreach ($rows as $row) if (!self::sharesChrome($row['markup'], $partLandmark)) return null;
        $bindings = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, $rows);
        if ($bindings['blocked']) return null;
        $hoist = array() === $bindings['refs'] ? null : $this->bindings->sharedShellBindingHoist($runtimeDeclarations, $pages, array($index), array($index => $bindings['refs']), $candidate, $area);
        if (array() !== $bindings['refs'] && null === $hoist) return null;
        $withoutShell = $withoutNestedShell($page['canonical_block_markup'], $candidate);
        if (null === $withoutShell || '' === trim($withoutShell) || $this->discovery->retainsResponsiveVariantLandmark($withoutShell, $area)) return null;
        $templateSlug = TemplateSlugs::forPage($page);
        $markup = (string) $candidate['template_part_markup'];
        $pages[$index]['canonical_block_markup'] = $withoutShell;
        $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($withoutShell);
        foreach ($parts as $key => $part) {
            if ('route_device_bundle' !== ($part['provenance']['reason'] ?? null) || $area !== $part['area'] || !self::sameBundleMarkup($markup, (string) $part['canonical_block_markup'], $styledMarkers)) continue;
            $joined = null === $hoist ? $runtimeDeclarations : ShellRuntimeBindings::joinSharedShellBindings($runtimeDeclarations, $bindings['refs'], (string) $part['source_path']);
            if (null === $joined) continue;
            $parts[$key]['placement']['template_slugs'][] = $templateSlug;
            $parts[$key]['placement']['excluded_template_slugs'] = array_values(array_diff($part['placement']['excluded_template_slugs'], array($templateSlug)));
            $parts[$key]['provenance']['sources'][$page['source_path']] = ArrayField::string($candidate, 'source_hash');
            if (is_array($candidate['ancestor_context'] ?? null)) $parts[$key]['ancestor_context'] = self::bundleAncestorContext($pages, $area, array_merge_recursive((array) ($part['ancestor_context'] ?? array()), array_intersect_key($candidate['ancestor_context'], array('classes' => true, 'ids' => true))));
            ksort($parts[$key]['provenance']['sources'], SORT_STRING);
            return array($pages, $parts, array('code' => 'wordpress_site_plan_shell_route_variant_extracted', 'severity' => 'info', 'message' => "Bound a route's device {$area} copies to an existing route variant part.", 'area' => $area, 'slug' => $part['slug'], 'page_count' => 1, 'source_paths' => array($page['source_path'])), $joined);
        }
        // A bound part applies to every route override it does not exclude.
        $otherOverrides = array();
        // The route's generic template (page.html for the front page) also
        // renders this shell when it serves no other captured route and no
        // part binds that area there: otherwise the pages authored later,
        // which it renders, get no site header or footer at all.
        $generic = TemplateSlugs::genericForPage($page, array());
        $templateSlugs = array($templateSlug);
        foreach ($pages as $otherIndex => $other) {
            if (!empty($other['synthetic'])) continue;
            $otherSlug = TemplateSlugs::forPage($other);
            if ($otherSlug !== $templateSlug && 1 === preg_match('/^(?:page|single)-[a-z0-9_-]+$/', $otherSlug)) $otherOverrides[$otherSlug] = true;
            if ($otherIndex !== $index && $generic === TemplateSlugs::genericForPage($other, array())) $generic = null;
        }
        foreach ($parts as $part) if (null !== $generic && $area === $part['area'] && TemplateSlugs::partBindsTemplate($part, $generic)) $generic = null;
        if (null !== $generic && $generic !== $templateSlug) $templateSlugs[] = $generic;
        $slug = $area . '-' . substr(hash('sha256', $page['source_path']), 0, 12);
        $sourcePath = 'wordpress-site-plan/shared/' . $slug;
        $title = self::routeVariantTitle($area, $page, count($parts) + 1);
        $parts[] = array('source_path' => $sourcePath . '#' . $area, 'slug' => $slug, 'title' => $title, 'post_type' => 'wp_template_part', 'parent_source_path' => '', 'entrypoint' => false, 'area' => $area, 'tag_name' => 'div', 'placement' => array('kind' => 'shared_shell', 'source_path' => $sourcePath, 'template_slugs' => $templateSlugs, 'excluded_template_slugs' => array_keys($otherOverrides)), 'canonical_block_markup' => $markup, 'metadata' => array(), 'document_metadata' => array('source_context' => array('source_path' => $sourcePath . '#' . $area, 'kind' => 'template_part'), 'title' => $title, 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => array(), 'links' => array(), 'scripts' => array()), 'provenance' => ShellExtraction::shellProvenance($area, 'extracted', 'route_device_bundle', array(array($candidate)), hash('sha256', (string) $candidate['identity_markup'])), 'reconciliation_identity' => WordPressSitePlan::identity('template-part', $sourcePath . '#' . $area, 'parts/' . $slug . '.html'), 'content_hash' => WordPressSitePlan::contentHash($markup)) + (is_array($candidate['ancestor_context'] ?? null) ? array('ancestor_context' => self::bundleAncestorContext($pages, $area, $candidate['ancestor_context'])) : array());
        $runtimeDeclarations = null === $hoist ? $runtimeDeclarations : ShellRuntimeBindings::applySharedShellBindingHoist($runtimeDeclarations, $hoist, $sourcePath . '#' . $area);
        return array($pages, $parts, array('code' => 'wordpress_site_plan_shell_route_variant_extracted', 'severity' => 'info', 'message' => "Extracted a route's device {$area} copies as an editable template part.", 'area' => $area, 'slug' => $slug, 'page_count' => 1, 'source_paths' => array($page['source_path'])), $runtimeDeclarations);
    }

    /**
     * A route variant part's ancestor context, with each ancestor class that
     * some route's {$area} lacks listed as route state (`route_classes`, as
     * {@see ShellExtraction} lists a population's). Other routes' parts keep
     * the same landmark id, so a rule re-anchored through a class only these
     * routes carry (`#frame.landing #header`) must stay on the routes
     * carrying it rather than reach every part with that root.
     *
     * @param array<int,array<string,mixed>> $pages @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private static function bundleAncestorContext(array $pages, string $area, array $context): array
    {
        foreach (array('classes', 'ids') as $kind) $context[$kind] = array_values(array_unique(array_map('strval', (array) ($context[$kind] ?? array()))));
        $carriers = array();
        $routes = 0;
        foreach ($pages as $page) {
            if (!empty($page['synthetic'])) continue;
            $classes = array();
            $seen = false;
            foreach ($page['shell_candidates'] ?? array() as $candidate) {
                if ($area !== ($candidate['area'] ?? null) || !is_array($candidate['ancestor_context'] ?? null)) continue;
                $seen = true;
                foreach ((array) ($candidate['ancestor_context']['classes'] ?? array()) as $class) $classes[(string) $class] = true;
            }
            if (!$seen) continue;
            ++$routes;
            foreach (array_keys($classes) as $class) $carriers[$class][] = (string) $page['source_path'];
        }
        $routeClasses = array();
        foreach ($context['classes'] as $class) if (count($carriers[$class] ?? array()) < $routes) $routeClasses[$class] = $carriers[$class] ?? array();
        unset($context['route_classes']);
        if (array() !== $routeClasses) $context['route_classes'] = $routeClasses;
        return $context;
    }

    /**
     * Whether two route bundles are one chrome. Engine markers are seeded
     * by the route that compiled them (its whole author stylesheet and the
     * element's document context), so one source header compiled on routes
     * loading different page CSS carries different markers on each route
     * even where nothing else differs. Styled markers are renamed by the
     * rules they carry and agree across routes; unstyled ones keep their
     * route seed. A marker no stylesheet selector
     * names styles nothing: it is generated noise, not identity, whatever
     * its kind. A marker a selector names stays identity, since the other
     * route's rules would not reach the shared copy. A hidden input's
     * per-request token ({@see RequestToken}) differs on every page view.
     *
     * @param array<string,true> $styledMarkers Engine markers a stylesheet selector names.
     */
    private static function sameBundleMarkup(string $markup, string $partMarkup, array $styledMarkers): bool
    {
        if ($markup === $partMarkup) return true;
        [$markup, $partMarkup] = array(RequestToken::withoutMarkupValues($markup), RequestToken::withoutMarkupValues($partMarkup));
        $pattern = EngineMarker::pattern();
        $neutral = static fn(string $value): string => preg_replace_callback($pattern, static fn(array $match): string => 'blocks-engine-' . EngineMarker::markerKind($match[0]), $value) ?? $value;
        if ($neutral($markup) !== $neutral($partMarkup)) return false;
        preg_match_all($pattern, $markup, $own);
        preg_match_all($pattern, $partMarkup, $shared);
        foreach (array_merge(array_diff($own[0], $shared[0]), array_diff($shared[0], $own[0])) as $marker) {
            if (isset($styledMarkers[$marker])) return false;
        }
        return true;
    }

    /**
     * Key of the route variant part that is the same chrome as `$variant`,
     * with the markup that serves both routes: their common markup, or its
     * resting form where they differ only in which menu item is current.
     *
     * @param array<int,array<string,mixed>> $parts @param array<string,mixed> $variant @param array<int,array<string,mixed>> $pages
     * @return array{0:int,1:string}|null
     */
    private static function routeVariantTwin(array $parts, array $variant, array $pages): ?array
    {
        $markup = (string) $variant['canonical_block_markup'];
        $twins = array_filter($parts, static fn(array $part): bool => 'route_variant' === ($part['provenance']['reason'] ?? null) && $variant['area'] === ($part['area'] ?? null));
        foreach ($twins as $key => $part) if ($markup === ($part['canonical_block_markup'] ?? null)) return array($key, $markup);
        $resting = self::restingVariantMarkup($variant, $pages);
        if (null === $resting) return null;
        $identity = self::withOrderedNavigationItems($resting);
        foreach ($twins as $key => $part) {
            $shared = self::restingVariantMarkup($part, $pages);
            if (null !== $shared && $identity === self::withOrderedNavigationItems($shared)) return array($key, $shared);
        }
        return null;
    }

    /**
     * Markup whose menu items list their attributes and classes in one order.
     * A rested current item takes them from its peers, in the peers' order.
     */
    private static function withOrderedNavigationItems(string $markup): string
    {
        return preg_replace_callback('/(<!--\s*wp:navigation-(?:link|submenu)\s+)(\{.*?\})(\s*\/?-->)/s', static function (array $match): string {
            $attrs = json_decode($match[2], true);
            if (!is_array($attrs)) return $match[0];
            if (is_string($attrs['className'] ?? null)) {
                $classes = preg_split('/\s+/', $attrs['className'], -1, PREG_SPLIT_NO_EMPTY) ?: array();
                sort($classes, SORT_STRING);
                $attrs['className'] = implode(' ', $classes);
            }
            ChromeIdentity::ksortRecursive($attrs);
            return $match[1] . BlockAttributes::encode($attrs) . $match[3];
        }, $markup) ?? $markup;
    }

    /**
     * A route variant with no menu item current. Null where a plain link is
     * marked current: the theme restores the current item of navigation
     * blocks only, so a shared part would lose that mark.
     *
     * @param array<string,mixed> $part @param array<int,array<string,mixed>> $pages
     */
    private static function restingVariantMarkup(array $part, array $pages): ?string
    {
        $markup = (string) ($part['canonical_block_markup'] ?? '');
        if (1 === preg_match('/<a\b[^>]*\saria-current\s*=/i', $markup)) return null;
        $source = $part['placement']['source_paths'][0] ?? null;
        foreach ($pages as $page) if ($source === $page['source_path']) return self::withoutEdgeCurrentState($markup, $page);
        return null;
    }

    /**
     * Whether two landmarks show or point to some of the same things. One
     * design can hold a link in a menu that another holds as plain text.
     */
    private static function sharesChrome(string $markup, string $partLandmark, bool $menuItems = true): bool
    {
        $references = static fn(string $landmark): array => array_merge(self::chromeReferences($landmark), $menuItems ? self::menuItemReferences($landmark) : array());
        return array() !== array_intersect($references($markup), $references($partLandmark));
    }

    /**
     * What a landmark shows and points to: its text runs, link destinations
     * and image sources. Two renditions of one site's chrome share some.
     *
     * @return list<string>
     */
    private static function chromeReferences(string $markup): array
    {
        preg_match_all('/\s(?:href|src)="([^"#][^"]*)"/i', $markup, $urls);
        return array_values(array_unique(array_merge(self::textRuns($markup), array_map(static fn(string $url): string => 'url:' . html_entity_decode($url, ENT_QUOTES | ENT_HTML5), $urls[1]))));
    }

    /**
     * The labels and destinations of a landmark's menu items, in the form
     * {@see chromeReferences()} reports markup text and links. Native menu
     * items keep both in block attributes, which markup text never shows.
     *
     * @return list<string>
     */
    public static function menuItemReferences(string $markup): array
    {
        preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s+(\{.*?\})\s*\/?-->/s', $markup, $items);
        $references = array();
        foreach ($items[1] as $json) {
            $attrs = json_decode($json, true);
            if (!is_array($attrs)) continue;
            array_push($references, ...self::textRuns((string) ($attrs['label'] ?? '')));
            $url = (string) ($attrs['url'] ?? '');
            if ('' !== $url && !str_starts_with($url, '#')) $references[] = 'url:' . $url;
        }
        return array_values(array_unique($references));
    }

    /**
     * Whether a route's header is the shared part's header plus menu items that
     * link into the route's own sections (`#contact` beside `id="contact"`).
     * Such items are per-route anchors, not another header design. Identity
     * is compared as clustering compares it, so generated ids do not count.
     *
     * @param array<string,mixed> $page @param array<string,mixed> $part @param array<int,array<string,mixed>> $pages @param array{ids:array<string,true>,patterns:list<array{0:string,1:string}>,classes?:array<string,true>} $stylesheetIds
     */
    private function addsOnlySameDocumentAnchorItems(array $page, array $part, array $pages, array $stylesheetIds): bool
    {
        $own = array_values(array_filter($page['shell_candidates'] ?? array(), static fn(array $candidate): bool => 'header' === ($candidate['area'] ?? null)));
        if (1 !== count($own)) return false;
        $member = null;
        foreach ($pages as $candidatePage) {
            if (!isset($part['provenance']['sources'][$candidatePage['source_path'] ?? ''])) continue;
            $rows = array_values(array_filter($candidatePage['shell_candidates'] ?? array(), static fn(array $candidate): bool => 'header' === ($candidate['area'] ?? null)));
            if (1 === count($rows)) { $member = array($candidatePage, $rows[0]); break; }
        }
        if (null === $member) return false;
        $markup = $this->links->withoutShellSelfReferences((string) ($own[0]['identity_markup'] ?? $own[0]['markup']), $page, $pages);
        $content = (string) $page['canonical_block_markup'];
        $stripped = preg_replace_callback('/<!--\s*wp:navigation-link\s+(\{.*?\})\s*\/-->/s', static function (array $match) use ($content): string {
            $url = (string) (json_decode($match[1], true)['url'] ?? '');
            if (!preg_match('/^#([^\s#"]+)$/', $url, $fragment)) return $match[0];
            $id = preg_quote($fragment[1], '/');
            return preg_match('/\bid="' . $id . '"|"anchor":"' . $id . '"/', $content) ? '' : $match[0];
        }, $markup) ?? $markup;
        if ($stripped === $markup) return false;
        $shared = $this->links->withoutShellSelfReferences((string) ($member[1]['identity_markup'] ?? $member[1]['markup']), $member[0], $pages);
        [$left, $right] = self::canonicalizeRouteNumberedShellIds(array($shared, $stripped), $stylesheetIds, array((string) ($member[1]['markup'] ?? ''), (string) ($own[0]['markup'] ?? '')));
        return $left === $right;
    }

    /**
     * Device gates by block position, independent of menu state and style classes.
     *
     * @return array<int,array{only:?string,hide:list<string>}>
     */
    private static function deviceVisibility(string $markup): array
    {
        $visibility = array(); $position = 0;
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup))->tokens() as $token) {
            if ($token['closing']) continue;
            ++$position;
            $attrs = json_decode($token['attributes'], true);
            if (!is_array($attrs)) continue;
            $gate = PostDeviceDocuments::deviceVisibility($attrs);
            if (null === $gate['only'] && array() === $gate['hide']) continue;
            sort($gate['hide'], SORT_STRING);
            $visibility[$position] = $gate;
        }
        return $visibility;
    }

    /** Layout evidence below the landmark, excluding menu-item state and paint. */
    private static function descendantShellLayout(string $markup): array
    {
        $layout = array();
        $tokens = (new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup))->tokens();
        foreach ($tokens as $token) {
            if ($token['closing']) continue;
            $attrs = json_decode($token['attributes'], true);
            if (!ShellCandidateDiscovery::isGroupBlock($token['token']) || 'header' === ($attrs['tagName'] ?? '')) continue;
            $style = array_intersect_key($attrs['style'] ?? array(), array_flip(array('spacing', 'dimensions', 'layout', 'position', 'shadow')));
            // CSS-owned layout is represented by a scoped class rather than
            // block style attributes. Preserve that layout identity too.
            $classes = preg_split('/\s+/', trim($attrs['className'] ?? ''));
            if (in_array('blocks-engine-css-owned-layout', $classes, true)) {
                $style['css_layout_classes'] = array_values(array_filter($classes, static fn(string $class): bool => str_starts_with($class, 'route-class-')));
            }
            if (array() !== $style) $layout[] = $style;
        }
        return $layout;
    }

    /**
     * Route edges are the primary shell candidates. Where the blocks opening
     * (header) or closing (footer) the most routes are not exactly that
     * area's landmark candidate (a skip link, utility bar, background layer or
     * drawer travels with it, or there is no landmark), those routes offer the
     * edge instead, so shared-shell placement moves all of it. The landmark
     * candidates remain the fallback: they stand where no edge repeats, where
     * a landmark cluster spans more routes, and where a landmark carries its
     * own placement contract.
     *
     * When routes repeat more than one chrome design for an area, there is no
     * single site-wide header or footer: each repeated design becomes its
     * own editable part. Frame hoisting binds these parts in route templates,
     * including captured posts. Unmatched edges remain route-owned.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,true> $reservedSlugs
     * @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array{pages:array<int,array<string,mixed>>,parts:list<array<string,mixed>>,diagnostics:list<array<string,mixed>>}
     */
    public function edgeShells(array $pages, array $reservedSlugs, array $runtimeDeclarations): array
    {
        $parts = array(); $diagnostics = array();
        $applicable = array_filter($pages, static fn(array $page): bool => empty($page['synthetic']));
        if (count($applicable) < 2) return compact('pages', 'parts', 'diagnostics');
        foreach (array('header', 'footer') as $area) {
            if (isset($reservedSlugs[$area])) continue;
            $landmarks = array(); $clusters = array(); $repeats = array();
            foreach ($applicable as $index => $page) {
                $rows = array_values(array_filter($page['shell_candidates'] ?? array(), static fn(array $candidate): bool => $area === ($candidate['area'] ?? null)));
                if (count($rows) > 1 && substr_count((string) $page['canonical_block_markup'], '"tagName":"main"') > 1) continue 2;
                // Legacy and responsive-copy candidates own placement
                // contracts an edge does not reproduce.
                foreach ($rows as $row) {
                    if (array() !== ($row['additional_ranges'] ?? array())) continue 3;
                    if (isset($row['legacy_content_markup']) || isset($row['legacy_container_opening'])) {
                        if (count($rows) > 1) continue 3;
                        continue 2;
                    }
                }
                $landmarks[$index] = $rows;
                foreach ($rows as $row) $repeats[ShellCandidateDiscovery::landmarkIdentity($row)][$index] = true;
                if (1 === count($rows)) $clusters[ShellCandidateDiscovery::landmarkIdentity($rows[0])][] = $index;
            }
            // A leading block that differs on every route can still open with
            // repeated chrome: a fixed canvas holds the navigation and the
            // route's own elements as siblings. Look inside it only then, so
            // a wrapper that repeats whole keeps its own element in the part.
            foreach (array(false, true) as $openLead) {
                $edges = array();
                foreach (array_keys($applicable) as $index) {
                    $edge = self::routeEdge(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) $pages[$index]['canonical_block_markup']), $pages[$index], $area, $runtimeDeclarations, $this->bindings, $openLead);
                    if (array() !== $edge) $edges[$index] = $edge;
                }
                $edges = self::normalizeEdgeLinks($edges, $pages);
                $groups = self::edgeGroups($edges, $pages);
                if (array() !== $groups || 'header' !== $area) break;
            }
            $largestCluster = max(array_map('count', $clusters) ?: array(0));
            // Once an area has shared chrome, route-unique landmarks belong
            // to the same variant-part path, not to editable post content.
            // Without a repeated edge, retain the existing route ownership.
            if (array() !== $groups) {
                $grouped = array_merge(...array_column($groups, 'indexes'));
                foreach ($edges as $index => $edge) {
                    if (in_array($index, $grouped, true) || 1 !== count($landmarks[$index] ?? array())) continue;
                    $position = $this->discovery->edgeLandmarkIndex((string) $pages[$index]['canonical_block_markup'], $edge, (string) $landmarks[$index][0]['markup']);
                    if (null === $position) continue;
                    $sharedLandmark = $landmarks[$groups[0]['indexes'][0]][0] ?? null;
                    if (null === $sharedLandmark || self::textRuns($landmarks[$index][0]['markup']) !== self::textRuns($sharedLandmark['markup'])) continue;
                    $groups[] = array('indexes' => array($index), 'length' => $position + 1);
                }
            }
            // Variants are distinct designs: they differ from their first
            // block, so no chrome would be copied into two parts, and no
            // landmark repeats on more routes than any of them (that landmark
            // is the site's single shell; the edges only differ around it).
            $firstBlocks = array_map(static fn(array $group): string => $edges[$group['indexes'][0]][0]['identity'], $groups);
            if (isset($groups[1]) && count(array_unique($firstBlocks)) === count($groups) && max(array_map(static fn(array $group): int => count($group['indexes']), $groups)) >= $largestCluster) {
                $variants = $this->edgeVariantParts($pages, $edges, $groups, $area, $reservedSlugs, $runtimeDeclarations);
                $pages = $variants['pages'];
                array_push($parts, ...$variants['parts']);
                array_push($diagnostics, ...$variants['diagnostics']);
                continue;
            }
            $group = $groups[0] ?? null;
            if (null === $group || count($group['indexes']) < $largestCluster) continue;
            // With a landmark the edge holds it at the same position on every
            // route and extends outward from it: the blocks before a header,
            // the blocks after a footer. Between the landmark and the content
            // it continues only through chrome (a drawer, a navigation overlay,
            // an empty scrim); a block with its own content there, such as a
            // hero, stays page content even when every route repeats it.
            $landmarkEnd = null;
            foreach ($group['indexes'] as $index) {
                if (array() === ($landmarks[$index] ?? array())) continue;
                // A landmark the edge's routes repeat is chrome, so the shared
                // edge must hold it. One unique among them is that page's own
                // content (a page-title or article header) and does not bound
                // the edge.
                $at = -1;
                foreach ($landmarks[$index] as $landmark) {
                    if (self::sourceWitnesses(array_keys(array_intersect_key($repeats[ShellCandidateDiscovery::landmarkIdentity($landmark)] ?? array(), array_flip($group['indexes']))), $pages) < 2) continue;
                    $position = $this->discovery->edgeLandmarkIndex((string) $pages[$index]['canonical_block_markup'], array_slice($edges[$index], 0, $group['length']), (string) ($landmark['markup'] ?? ''));
                    if (null === $position) continue 3;
                    $at = max($at, $position);
                }
                if (-1 === $at) continue;
                if (null !== $landmarkEnd && $landmarkEnd !== $at + 1) continue 2;
                $landmarkEnd = $at + 1;
            }
            // A complete landmark can keep its context-aware placement only
            // when every route has one at the same depth. Mixed depths, missing
            // top-level candidates and wrapper contracts need the aligned edge
            // to own the cluster rather than splitting it by discovery path.
            $length = $landmarkEnd ?? $group['length'];
            $first = $group['indexes'][0];
            while ($length < $group['length'] && ShellCandidateDiscovery::isOutOfFlowChrome(substr((string) $pages[$first]['canonical_block_markup'], $edges[$first][$length]['offset'], $edges[$first][$length]['length']))) ++$length;
            if (null !== $landmarkEnd && 1 === $length
                && count(array_unique(array_map(static fn(int $index): bool => $edges[$index][0]['nested'], $group['indexes']))) === 1
                && !array_filter($group['indexes'], static fn(int $index): bool => empty($landmarks[$index]) || !empty($landmarks[$index][0]['wrapper_contract_shell']))) continue;
            $nested = !empty($edges[$group['indexes'][0]][0]['nested']);
            $identity = hash('sha256', implode("\0", array_column(array_slice($edges[$group['indexes'][0]], 0, $length), 'identity')));
            foreach ($group['indexes'] as $index) {
                $range = self::edgeRange($edges[$index], $length);
                $markup = substr((string) $pages[$index]['canonical_block_markup'], $range['offset'], $range['length']);
                $candidate = array('area' => $area, 'markup' => $markup, 'template_part_markup' => ShellCandidateDiscovery::landmarkPartMarkup(self::withoutEdgeCurrentState($markup, $pages[$index]), $area), 'identity_markup' => 'route-edge:' . $identity, 'source_path' => $pages[$index]['source_path'], 'offset' => $range['offset'], 'length' => $range['length'], 'route_edge' => true);
                if ($nested) $candidate += array('nested_shell' => true, 'additional_ranges' => array());
                $pages[$index]['shell_candidates'] = array_merge(array_values(array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $row): bool => $area !== ($row['area'] ?? null))), array($candidate));
            }
            $shared = array_slice($edges[$first], 0, $length);
            foreach ($edges as $index => $edge) {
                // Only a route with no candidate of its own: a landmark keeps
                // its own placement path.
                if (in_array($index, $group['indexes'], true) || array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $row): bool => $area === ($row['area'] ?? null))) continue;
                $end = self::bracketedEdgeLength($shared, $edge);
                if (null === $end || $nested !== !empty($edge[0]['nested'])) continue;
                $range = self::edgeRange($edge, $end);
                $markup = substr((string) $pages[$index]['canonical_block_markup'], $range['offset'], $range['length']);
                if (!self::carriesChrome($markup)) continue;
                $candidate = array('area' => $area, 'markup' => $markup, 'template_part_markup' => ShellCandidateDiscovery::landmarkPartMarkup(self::withoutEdgeCurrentState($markup, $pages[$index]), $area), 'identity_markup' => 'route-edge:' . hash('sha256', implode("\0", array_column(array_slice($edge, 0, $end), 'identity'))), 'source_path' => $pages[$index]['source_path'], 'offset' => $range['offset'], 'length' => $range['length'], 'route_edge' => true);
                if ($nested) $candidate += array('nested_shell' => true, 'additional_ranges' => array());
                $pages[$index]['shell_candidates'] = array_merge(array_values(array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $row): bool => $area !== ($row['area'] ?? null))), array($candidate));
                // Population passes consume shell candidates; keep the edge
                // so a route left out of every part can still become a variant.
                $pages[$index][self::ROUTE_EDGE_ROWS][$area] = $candidate;
            }
        }
        return compact('pages', 'parts', 'diagnostics');
    }

    /**
     * One inline part per repeated edge group. A group whose edge carries a
     * runtime binding stays page-owned. An edge that is exactly the area's
     * landmark keeps that landmark as the part's semantic wrapper.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,list<array{offset:int,length:int,identity:string,nested:bool}>> $edges
     * @param list<array{indexes:list<int>,length:int}> $groups
     * @param array<string,true> $reservedSlugs
     * @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array{pages:array<int,array<string,mixed>>,parts:list<array<string,mixed>>,diagnostics:list<array<string,mixed>>}
     */
    private function edgeVariantParts(array $pages, array $edges, array $groups, string $area, array $reservedSlugs, array $runtimeDeclarations, ?string $routeSlug = null): array
    {
        $parts = array(); $diagnostics = array();
        // The variant most routes use is the area's own part; each other one
        // is named after the first route that uses it.
        $mainGroup = null;
        foreach ($groups as $key => $group) if (null === $mainGroup || count($group['indexes']) > count($groups[$mainGroup]['indexes'])) $mainGroup = $key;
        foreach ($groups as $groupKey => $group) {
            $identity = hash('sha256', implode("\0", array_column(array_slice($edges[$group['indexes'][0]], 0, $group['length']), 'identity')));
            $slug = $routeSlug ?? ($groupKey === $mainGroup ? $area : $area . '-' . substr($identity, 0, 12));
            if (isset($reservedSlugs[$slug])) continue;
            $ranges = array();
            foreach ($group['indexes'] as $index) {
                $ranges[$index] = self::edgeRange($edges[$index], $group['length']);
                if (array() !== $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $pages[$index], array($ranges[$index]))['refs']) continue 2;
            }
            // Edge identity ignores rule-match classes; take the copy that
            // carries the group's most common set of them, with the
            // source-tag markers the other routes' selectors need.
            $copies = array();
            foreach ($ranges as $index => $range) $copies[$index] = substr((string) $pages[$index]['canonical_block_markup'], $range['offset'], $range['length']);
            $copy = ChromeIdentity::commonRuleMatchCopies($copies)[0];
            $sourceMarkup = ChromeIdentity::sharingSourceTagMarkers($copies)[$copy];
            // A route-local landmark is already compiled in its resting page
            // context. Edge normalization would strip its authored paint.
            $markup = null !== $routeSlug || 1 === count($group['indexes']) ? (empty($edges[$copy][0]['unlabeled']) ? $sourceMarkup : ShellCandidateDiscovery::landmarkPartMarkup($sourceMarkup, $area)) : ShellCandidateDiscovery::landmarkPartMarkup(self::withoutEdgeCurrentState($sourceMarkup, $pages[$copy]), $area);
            $first = $group['indexes'][0];
            $reference = '<!-- wp:template-part {"slug":"' . $slug . '","area":"' . $area . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
            // Replace from the end of each page so earlier offsets stay valid.
            foreach ($group['indexes'] as $index) {
                $page = (string) $pages[$index]['canonical_block_markup'];
                $at = $ranges[$index]['offset'];
                $end = $at + $ranges[$index]['length'];
                // A partial landmark is route content, not the shared part's
                // frame. Put the reference before it and retain its remainder.
                $insert = $at;
                foreach (ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($page)) as $node) {
                    if ($node['offset'] < $at && $node['end'] > $end && preg_match('/"tagName":"' . $area . '"/', $node['attributes'])) $insert = $node['offset'];
                }
                $pages[$index]['canonical_block_markup'] = substr($page, 0, $insert) . $reference . substr($page, $insert, $at - $insert) . substr($page, $end);
                $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($pages[$index]['canonical_block_markup']);
                // The part now owns this route's area; its candidates name
                // markup that left the page.
                if (null === $routeSlug) $pages[$index]['shell_candidates'] = array_values(array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $row): bool => $area !== ($row['area'] ?? null)));
            }
            $title = null === $routeSlug && $groupKey === $mainGroup ? ucfirst($area) : self::routeVariantTitle($area, $pages[$first], count($parts) + 1);
            $sourcePath = 'wordpress-site-plan/shared/' . $slug;
            $sources = array_values(array_map(static fn(int $index): string => $pages[$index]['source_path'], $group['indexes']));
            $candidates = array_map(static fn(int $index): array => array(array('source_path' => $pages[$index]['source_path'], 'identity_markup' => 'route-edge:' . $identity)), $group['indexes']);
            $parts[] = array('source_path' => $sourcePath . '#' . $area, 'slug' => $slug, 'title' => $title, 'post_type' => 'wp_template_part', 'parent_source_path' => '', 'entrypoint' => false, 'area' => $area, 'tag_name' => 'div', 'placement' => array('kind' => 'inline_shared_shell', 'source_path' => $sourcePath, 'source_paths' => $sources, 'variant' => count($parts) + 1), 'canonical_block_markup' => $markup, 'metadata' => array(), 'document_metadata' => array('source_context' => array('source_path' => $sourcePath . '#' . $area, 'kind' => 'template_part'), 'title' => $title, 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => array(), 'links' => array(), 'scripts' => array()), 'provenance' => ShellExtraction::shellProvenance($area, 'extracted', 'route_variant', $candidates, $identity), 'reconciliation_identity' => WordPressSitePlan::identity('template-part', $sourcePath . '#' . $area, 'parts/' . $slug . '.html'), 'content_hash' => WordPressSitePlan::contentHash($markup));
            $diagnostics[] = array('code' => 'wordpress_site_plan_shell_route_variant_extracted', 'severity' => 'info', 'message' => "Extracted a repeated route-specific {$area} as an editable template part.", 'area' => $area, 'slug' => $slug, 'page_count' => count($sources), 'source_paths' => $sources);
        }
        return compact('pages', 'parts', 'diagnostics');
    }

    /**
     * One part where two route variants of an area are the same chrome and
     * differ only because one was compiled from routes captured without a box
     * tree {@see UncompiledRouteCopy}. The variant more routes use keeps its
     * name and takes the markup that serves both; the other one's routes
     * reference it. A variant that owns a runtime binding stays apart.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $parts @param array<int,array<string,mixed>> $runtimeDeclarations @param array<int,array<string,mixed>> $assets
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,diagnostics:list<array<string,mixed>>}
     */
    public static function sharedAcrossBoxTrees(array $pages, array $parts, array $runtimeDeclarations, array $assets): array
    {
        $diagnostics = array(); $inventory = null; $declared = null;
        $variants = array_filter($parts, static fn(array $part): bool => 'route_variant' === ($part['provenance']['reason'] ?? null) && 'inline_shared_shell' === ($part['placement']['kind'] ?? null));
        $serves = static fn(int $key): array => array($parts[$key]['slug'] === $parts[$key]['area'], count($parts[$key]['provenance']['sources'] ?? array()));
        foreach (array_keys($variants) as $left) foreach (array_keys($variants) as $right) {
            if ($left >= $right || !isset($parts[$left], $parts[$right]) || $parts[$left]['area'] !== $parts[$right]['area']) continue;
            if (UncompiledRouteCopy::isCompiled($parts[$left]['canonical_block_markup']) === UncompiledRouteCopy::isCompiled($parts[$right]['canonical_block_markup'])) continue;
            $inventory ??= self::stylesheetReferencedShellIds($assets, self::pageSourcePaths($pages));
            $markup = UncompiledRouteCopy::serving($parts[$left]['canonical_block_markup'], $parts[$right]['canonical_block_markup'], $inventory);
            if (null === $markup) continue;
            $declared ??= (string) json_encode($runtimeDeclarations, JSON_UNESCAPED_SLASHES);
            if (str_contains($declared, $parts[$left]['placement']['source_path']) || str_contains($declared, $parts[$right]['placement']['source_path'])) continue;
            [$kept, $dropped] = $serves($right) > $serves($left) ? array($right, $left) : array($left, $right);
            $from = '"slug":"' . $parts[$dropped]['slug'] . '","area":"' . $parts[$dropped]['area'] . '"';
            $to = '"slug":"' . $parts[$kept]['slug'] . '","area":"' . $parts[$kept]['area'] . '"';
            foreach ($pages as &$page) {
                if (!str_contains((string) $page['canonical_block_markup'], $from)) continue;
                $page['canonical_block_markup'] = str_replace($from, $to, $page['canonical_block_markup']);
                $page['content_hash'] = WordPressSitePlan::contentHash($page['canonical_block_markup']);
            }
            unset($page);
            $parts[$kept]['canonical_block_markup'] = $markup;
            $parts[$kept]['content_hash'] = WordPressSitePlan::contentHash($markup);
            $parts[$kept]['placement']['source_paths'] = array_values(array_unique(array_merge($parts[$kept]['placement']['source_paths'], $parts[$dropped]['placement']['source_paths'])));
            $parts[$kept]['provenance']['sources'] += $parts[$dropped]['provenance']['sources'];
            ksort($parts[$kept]['provenance']['sources'], SORT_STRING);
            $diagnostics[] = array('code' => 'wordpress_site_plan_shell_route_variants_shared', 'severity' => 'info', 'message' => "Shared one {$parts[$kept]['area']} between routes captured with and without a box tree.", 'area' => $parts[$kept]['area'], 'slug' => $parts[$kept]['slug'], 'replaced_slug' => $parts[$dropped]['slug'], 'source_paths' => $parts[$dropped]['placement']['source_paths']);
            unset($parts[$dropped]);
        }
        return array('pages' => $pages, 'parts' => array_values($parts), 'diagnostics' => $diagnostics);
    }

    /**
     * Readable title for a route variant that is not the area's main part:
     * the area and the first route using it, `Header (Pricing)`. A route
     * without a title falls back to its slug, then to the variant number.
     *
     * @param array<string,mixed> $page
     */
    public static function routeVariantTitle(string $area, array $page, int $variant): string
    {
        foreach (array('title', 'slug') as $field) {
            $name = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) ($page[$field] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ('' !== $name) return ucfirst($area) . ' (' . $name . ')';
        }
        return ucfirst($area) . ' Variant ' . $variant;
    }

    /**
     * The edge blocks of one route, outermost first for a header and last
     * first for a footer, each with its byte range and route-free identity.
     *
     * @param array<string,mixed> $page
     * @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return list<array{offset:int,length:int,identity:string,nested:bool}>
     */
    public static function routeEdge(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $page, string $area, array $runtimeDeclarations, ShellRuntimeBindings $bindings, bool $openLead = false): array
    {
        $markup = $index->markup;
        // Device-split documents keep their existing correspondence contract;
        // never extract only the desktop edge from a multi-document bundle.
        if (substr_count($markup, '"tagName":"main"') > 1) return array();
        $base = 0; $depth = 0;
        $ranges = $index->topLevel();
        // Empty embed holders beside the app frame stay page-owned and do
        // not count against its sole rendering wrapper.
        while (true) {
            $rendering = array_values(array_filter($ranges, static fn(array $range): bool => !ShellCandidateDiscovery::hasEmptyContent(substr($markup, $base + $range['offset'], $range['length']))));
            if (1 !== count($rendering)) break;
            $wrapper = $rendering[0];
            $block = substr($markup, $base + $wrapper['offset'], $wrapper['length']);
            if (!ShellCandidateDiscovery::isGroupBlock($block) || preg_match('/^<!--\s*wp:group\s+\{[^}]*"tagName":"main"/', $block)) return array();
            $children = $index->children($wrapper);
            if (array() === $children) return array();
            $ranges = $children;
            ++$depth;
        }
        $ranges = $rendering;
        if (count($ranges) < 2) return array();
        // A landmark may frame both the repeated navbar and route-owned hero.
        // Open that frame only when it has content of its own after chrome;
        // intact link-only landmarks retain their authored wrapper.
        $position = 'header' === $area ? 0 : count($ranges) - 1;
        $outer = $ranges[$position];
        $block = substr($markup, $base + $outer['offset'], $outer['length']);
        // A banner wrapper can hold that landmark after a backdrop of its own
        // (a background slider, an overlay), behind leading blocks with no
        // heading or navigation (a skip link). When every heading of the
        // wrapper is in the landmark, the landmark's children are the edge:
        // the backdrop and the lead stay with the route's hero.
        $landmark = 'header' === $area ? self::wrappedHeaderLandmark($index, $ranges) : null;
        if (null !== $landmark) {
            $children = $index->children($landmark['range']);
            if (count($children) > 1) {
                array_splice($ranges, 0, $landmark['position'] + 1, $children);
                $depth += $landmark['levels'] + 1;
            }
        } elseif ('header' === $area && ShellCandidateDiscovery::isGroupBlock($block) && preg_match('/"tagName":"header"/', $block) && str_contains($block, '<!-- wp:heading')) {
            $children = $index->children($outer);
            if (count($children) > 1) {
                array_splice($ranges, $position, 1, $children);
                ++$depth;
            }
        } elseif ($openLead && 'header' === $area && ShellCandidateDiscovery::isGroupBlock($block) && ShellCandidateDiscovery::containsNavigation($block) && 1 !== preg_match('/^<!--\s*wp:group\s+\{[^}]*"tagName":"(?:header|footer|main|nav)"/', $block)) {
            $children = $index->children($outer);
            $levels = 1;
            while (ShellCandidateDiscovery::isExtraDepthWrapper($block, $children)) {
                $block = substr($markup, $children[0]['offset'], $children[0]['length']);
                $children = $index->children($children[0]);
                ++$levels;
            }
            if (count($children) > 1 && ShellCandidateDiscovery::containsNavigation(substr($markup, $children[0]['offset'], $children[0]['length']))) {
                array_splice($ranges, $position, 1, $children);
                $depth += $levels;
            }
        }
        if ('footer' === $area) $ranges = array_reverse($ranges);
        $edge = array(); $contentFollows = false;
        $other = 'header' === $area ? 'footer' : 'header';
        foreach ($ranges as $range) {
            $offset = $base + $range['offset'];
            $block = substr($markup, $offset, $range['length']);
            if (ShellCandidateDiscovery::isCapturedModalDialogBlock($block) || ShellCandidateDiscovery::hasEmptyContent($block)) continue;
            // Main content, an existing part, or a block a binding blocks ends
            // the edge with content beyond it; the other area's landmark ends
            // it without.
            if (str_contains($block, 'wp:template-part') || ShellCandidateDiscovery::containsMainLandmark($block)) { $contentFollows = true; break; }
            if (preg_match('/"tagName":"' . $other . '"|<' . $other . '\b/', $block)) break;
            if ($bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, array(array('offset' => $offset, 'length' => $range['length'])))['blocked']) { $contentFollows = true; break; }
            $edge[] = array('offset' => $offset, 'length' => $range['length'], 'identity' => self::edgeBlockIdentity(self::withoutEdgeCurrentState($block, $page)), 'nested' => 0 < $depth);
        }
        // Chrome frames content: when only the other area's chrome or the
        // page end follows the edge, its innermost block is the content.
        if (!$contentFollows) array_pop($edge);
        return $edge;
    }

    /**
     * The header landmark a route opens with when it is not the first block
     * itself: the first block that holds it comes after leads with no heading
     * or navigation, or wraps it as the last child at each level after a
     * backdrop. The wrapper has no heading or navigation outside it.
     *
     * @param list<array{offset:int,length:int}> $ranges
     * @return array{position:int,range:array{offset:int,length:int},levels:int}|null
     */
    private static function wrappedHeaderLandmark(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $ranges): ?array
    {
        $block = static fn(array $range): string => substr($index->markup, $range['offset'], $range['length']);
        $chrome = static fn(string $markup): array => array(substr_count($markup, '<!-- wp:heading'), preg_match_all('/<!--\s*wp:navigation\b/', $markup));
        $position = 0;
        while (isset($ranges[$position + 1]) && !preg_match('/"tagName":"header"/', $block($ranges[$position]))) {
            if (array(0, 0) !== $chrome($block($ranges[$position]))) return null;
            ++$position;
        }
        $outer = $ranges[$position]; $levels = 0;
        while (1 !== preg_match('/^<!--\s*wp:group\s+\{[^}]*"tagName":"header"/', $block($outer))) {
            $children = $index->children($outer);
            $last = end($children);
            if (false === $last || !ShellCandidateDiscovery::isGroupBlock($block($last)) || !preg_match('/"tagName":"header"/', $block($last))) return null;
            $outer = $last;
            ++$levels;
        }
        if ((0 === $position && 0 === $levels) || 0 === $chrome($block($outer))[0] || $chrome($block($ranges[$position])) !== $chrome($block($outer))) return null;
        return array('position' => $position, 'range' => $outer, 'levels' => $levels);
    }

    /**
     * Plain anchors do not have core/navigation's current-item machinery.
     * Infer author state tokens only from self links, never from a name such
     * as "active" alone. Engine paint/geometry classes remain intact.
     *
     * @param array<string,mixed> $page
     */
    private static function withoutEdgeCurrentState(string $markup, array $page): string
    {
        $self = array(); $rest = array();
        preg_match_all('/<a\b[^>]*>/i', $markup, $anchors);
        foreach ($anchors[0] as $anchor) {
            if (!preg_match('/\bhref="([^"]*)"/', $anchor, $href)) continue;
            preg_match('/\sclass="([^"]*)"/', $anchor, $classes);
            $tokens = preg_split('/\s+/', trim($classes[1] ?? '')) ?: array();
            $current = html_entity_decode($href[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') === ($page['route']['path'] ?? null);
            foreach ($tokens as $token) {
                if ($current && str_contains($anchor, 'aria-current=')) $self[$token] = true;
                else $rest[$token] = true;
            }
        }
        $state = array_diff_key($self, $rest);
        foreach (array_keys($state) as $token) if ('' === $token || str_starts_with($token, 'blocks-engine-') || str_starts_with($token, 'be-') || str_starts_with($token, 'wp-')) unset($state[$token]);
        $markup = preg_replace_callback('/<a\b[^>]*>/i', static function (array $match) use ($page, $state): string {
            $anchor = $match[0];
            if (!preg_match('/\bhref="([^"]*)"/', $anchor, $href) || html_entity_decode($href[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') !== ($page['route']['path'] ?? null)) return $anchor;
            $anchor = preg_replace('/\saria-current="[^"]*"/', '', $anchor) ?? $anchor;
            return preg_replace_callback('/\sclass="([^"]*)"/', static function (array $classes) use ($state): string {
                $tokens = array_values(array_filter(preg_split('/\s+/', trim($classes[1])) ?: array(), static fn(string $token): bool => !isset($state[$token])));
                return array() === $tokens ? '' : ' class="' . implode(' ', $tokens) . '"';
            }, $anchor) ?? $anchor;
        }, $markup) ?? $markup;
        // layout-shell attributes duplicate the anchor's author class list.
        $markup = preg_replace_callback('/"className":"([^"]*)"/', static function (array $match) use ($state): string {
            return '"className":"' . implode(' ', array_filter(explode(' ', $match[1]), static fn(string $token): bool => !isset($state[$token]))) . '"';
        }, $markup) ?? $markup;
        // A current-item rule (`[aria-current] .label`) gives the menu labels a
        // rich-text carrier only on routes where the menu holds the current
        // item. There the carrier is route state too.
        if (str_contains($markup, 'blocks-engine-current-navigation-item')) {
            $markup = preg_replace_callback('/<!--\s*wp:(navigation-(?:link|submenu)) (\{.*?\}) (\/)?-->/s', static function (array $match): string {
                $attrs = json_decode($match[2], true);
                if (!is_string($attrs['label'] ?? null) || !str_contains($attrs['label'], 'blocks-engine-')) return $match[0];
                $label = preg_replace('/\sdata-blocks-engine-richtext-marker="[^"]*"/', '', $attrs['label']) ?? $attrs['label'];
                $attrs['label'] = preg_replace_callback('/\sclass="([^"]*)"/', static function (array $class): string {
                    $tokens = array_filter(explode(' ', $class[1]), static fn(string $token): bool => '' !== $token && 'blocks-engine-role-richtext' !== $token && !str_starts_with($token, EngineMarker::SUBJECT_BASE_CLASS));
                    return array() === $tokens ? '' : ' class="' . implode(' ', $tokens) . '"';
                }, $label) ?? $label;
                return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . ' ' . ($match[3] ?? '') . '-->';
            }, $markup) ?? $markup;
        }
        return RestingNavigation::markup($markup);
    }

    /**
     * Compare blocks with the same shape before allowing a small minority of
     * link destinations to vary. HTML anchors and layout-shell href copies
     * are not parallel arrays: text anchors have no wrapper. Build a value
     * set per cluster and replace those values in both representations.
     * Fixed links that are self on just one route must normalize on every
     * route, including their non-self copies.
     *
     * @param array<int,array> $edges
     * @param array<int,array> $pages
     * @return array<int,array>
     */
    private static function normalizeEdgeLinks(array $edges, array $pages): array
    {
        $clusters = array();
        $hrefPattern = '/(?<=\\bhref=")[^"]*|(?<="href":")[^"]*/';
        foreach ($edges as $index => $edge) foreach ($edge as $position => $range) {
            $markup = self::withoutEdgeCurrentState(substr((string) $pages[$index]['canonical_block_markup'], $range['offset'], $range['length']), $pages[$index]);
            $shape = self::edgeBlockIdentity(preg_replace($hrefPattern, 'edge-link', $markup) ?? $markup);
            $clusters[$position . ':' . $shape][$index] = array('position' => $position, 'markup' => $markup);
        }
        foreach ($clusters as $cluster) {
            if (count($cluster) < 2) continue;
            $links = array(); $values = array();
            foreach ($cluster as $index => $row) {
                // Menu items count as links too: a header whose menu is a
                // navigation block still has mostly stable links when only
                // its language switch follows the route.
                preg_match_all('/<a\\b[^>]*\\bhref="([^"]*)"|<!-- wp:navigation-(?:sub)?link (\\{.*?\\}) \\/?-->/', $row['markup'], $matches);
                $links[$index] = array_map(static fn(string $href, string $attrs): string => '' !== $attrs ? (string) (json_decode($attrs, true)['url'] ?? '') : $href, $matches[1], $matches[2]);
            }
            $first = reset($links);
            if (array() === $first) continue;
            $varying = 0;
            foreach ($first as $slot => $href) {
                $targets = array_unique(array_column($links, $slot));
                if (count($targets) > 1) {
                    ++$varying;
                    foreach ($targets as $target) $values[$target] = true;
                }
                foreach ($links as $index => $routeLinks) if (html_entity_decode($routeLinks[$slot], ENT_QUOTES | ENT_HTML5, 'UTF-8') === ($pages[$index]['route']['path'] ?? null)) $values[$routeLinks[$slot]] = true;
            }
            if (0 === $varying || $varying > min(3, intdiv(count($first), 3))) continue;
            foreach ($cluster as $index => $row) {
                $markup = preg_replace_callback($hrefPattern, static fn(array $match): string => isset($values[$match[0]]) ? 'edge-link' : $match[0], $row['markup']) ?? $row['markup'];
                $edges[$index][$row['position']]['identity'] = self::edgeBlockIdentity($markup);
            }
        }
        return $edges;
    }

    /** Routes repeat the same chrome blocks, so each block's identity is derived once per run. */
    private static function edgeBlockIdentity(string $block): string
    {
        return (string) CssRuleTreeCache::memo('edge-block-identity', $block, static fn (): array => array(self::deriveEdgeBlockIdentity($block)))[0];
    }

    private static function deriveEdgeBlockIdentity(string $block): string
    {
        $markup = ChromeIdentity::withoutRuleMatchClasses(ChromeIdentity::markup(RestingNavigation::markup($block, true)));
        $markup = preg_replace('/\b(?:id|anchor)="[^"]*"/i', '', $markup) ?? $markup;
        $markup = preg_replace('/"anchor":"[^"]*"/', '', $markup) ?? $markup;
        // A class list is a set: removing a route's current-state class can
        // leave a repeated token on the selected item only. Which item is
        // current is route state wherever it is marked: a class naming a
        // current state outside a navigation block (a device-only copy of a
        // menu item), or a responsive capture alias, which stands for a class
        // the capture saw only in the small-viewport document and so falls
        // on each route's own disclosed panel and current item.
        $markup = preg_replace_callback('/("className"\s*:\s*"|\bclass=")([^"]*)"/', static fn(array $match): string => $match[1] . implode(' ', array_unique(array_filter(preg_split('/\s+/', trim($match[2])) ?: array(), static fn(string $class): bool => !str_starts_with($class, CaptureEvidence::RESPONSIVE_CLASS_PREFIX) && !SourceClassIdentity::containsCurrentStateToken($class)))) . '"', $markup) ?? $markup;
        $markup = preg_replace(array('/\s+class=""/', '/,"className":""|"className":"",?/', '/\s*\{\}(?=\s*\/?-->)/'), '', $markup) ?? $markup;
        return hash('sha256', preg_replace('/\s+/', ' ', trim($markup)) ?? trim($markup));
    }

    /**
     * Routes grouped by the chrome edge they share, best first: each group is
     * its routes and the edge's block count. Each prefix length proposes the
     * largest set of routes that share it; the edge that moves the most chrome
     * out of pages wins, so a banner most routes repeat is not cut short by
     * one route that shares only the top bar above it. A route joins one
     * group. The edge stops at the first block where its routes disagree and
     * must hold more than a lone skip link: chrome carries navigation, a
     * landmark or links.
     *
     * @param array<int,list<array{offset:int,length:int,identity:string,nested:bool}>> $edges
     * @param array<int,array<string,mixed>> $pages
     * @return list<array{indexes:list<int>,length:int}>
     */
    private static function edgeGroups(array $edges, array $pages): array
    {
        $groups = array();
        $witnesses = static fn(array $indexes): int => self::sourceWitnesses($indexes, $pages);
        while (true) {
            $best = null;
            for ($length = 1; ; ++$length) {
                $byPrefix = array();
                foreach ($edges as $index => $edge) if (count($edge) >= $length) $byPrefix[implode("\0", array_column(array_slice($edge, 0, $length), 'identity'))][] = $index;
                $byPrefix = array_filter($byPrefix, static fn(array $indexes): bool => $witnesses($indexes) >= 2);
                if (array() === $byPrefix) break;
                foreach ($byPrefix as $indexes) {
                    $score = $witnesses($indexes) * array_sum(array_column(array_slice($edges[$indexes[0]], 0, $length), 'length'));
                    if (null === $best || $score > $best['score'] || ($score === $best['score'] && self::holdsEntry($indexes, $pages) > self::holdsEntry($best['indexes'], $pages))) $best = array('score' => $score, 'indexes' => $indexes, 'length' => $length);
                }
            }
            if (null === $best) return $groups;
            $indexes = $best['indexes'];
            usort($indexes, static fn(int $left, int $right): int => (int) empty($pages[$left]['entrypoint']) <=> (int) empty($pages[$right]['entrypoint']) ?: $left <=> $right);
            $range = self::edgeRange($edges[$indexes[0]], $best['length']);
            if (self::carriesChrome(substr((string) $pages[$indexes[0]]['canonical_block_markup'], $range['offset'], $range['length']))) $groups[] = array('indexes' => $indexes, 'length' => $best['length']);
            foreach ($indexes as $index) unset($edges[$index]);
        }
    }

    /**
     * How many of a route's edge blocks the shared edge brackets: the route's
     * edge opens with one of the shared edge's blocks and reaches the shared
     * edge's last block, holding its own blocks between them. Repetition on
     * both sides proves the blocks between are that route's presentation of
     * the same chrome (a home page's heading logo), not page content.
     *
     * @param list<array{offset:int,length:int,identity:string,nested:bool}> $shared
     * @param list<array{offset:int,length:int,identity:string,nested:bool}> $edge
     */
    private static function bracketedEdgeLength(array $shared, array $edge): ?int
    {
        $identities = array_column($shared, 'identity');
        $last = end($identities);
        if (count($identities) < 2 || !in_array($edge[0]['identity'] ?? null, array_slice($identities, 0, -1), true)) return null;
        foreach ($edge as $position => $block) {
            if (0 === $position || $block['identity'] !== $last) continue;
            // Some block between the two must be the route's own.
            $between = array_column(array_slice($edge, 1, $position - 1), 'identity');
            return array() !== array_diff($between, $identities) ? $position + 1 : null;
        }
        return null;
    }

    /**
     * Byte range of a route's first $length edge blocks.
     *
     * @param list<array{offset:int,length:int,identity:string,nested:bool}> $edge
     * @return array{offset:int,length:int}
     */
    public static function edgeRange(array $edge, int $length): array
    {
        $blocks = array_slice($edge, 0, $length);
        $offset = min(array_column($blocks, 'offset'));
        return array('offset' => $offset, 'length' => max(array_map(static fn(array $block): int => $block['offset'] + $block['length'], $blocks)) - $offset);
    }

    /**
     * Distinct source documents among routes. One document published at two
     * paths is one witness: copy it repeats is not chrome other routes share.
     *
     * @param array<int,int> $indexes @param array<int,array<string,mixed>> $pages
     */
    private static function sourceWitnesses(array $indexes, array $pages): int
    {
        return count(array_unique(array_map(static fn(int $index): string => (string) ($pages[$index]['provenance']['hash'] ?? $index), $indexes)));
    }

    /** @param list<int> $indexes @param array<int,array<string,mixed>> $pages */
    private static function holdsEntry(array $indexes, array $pages): int
    {
        foreach ($indexes as $index) if (!empty($pages[$index]['entrypoint'])) return 1;
        return 0;
    }

    /** Chrome carries navigation, a header/footer/nav landmark or links. */
    private static function carriesChrome(string $markup): bool
    {
        if (str_contains($markup, '<!-- wp:navigation ') || preg_match('/"tagName":"(?:header|footer|nav)"/', $markup) || preg_match('/<(?:header|footer|nav)\b/i', $markup)) return true;
        return preg_match_all('/<a\b[^>]*\bhref=/i', $markup) >= 2;
    }

    /**
     * A frame container's List View label (`metadata.name`) is derived from
     * the heading it held, so each route's article frame is named after that
     * route's own title once the heading moves into post content. The label
     * is comment-only and never rendered: frames that differ only by it are
     * one layout, and the label is dropped from them rather than naming a
     * shared template after one of its routes.
     *
     * @param array<int,array{opening:string,closing:string,content:string}> $frames
     * @return array<int,array{opening:string,closing:string,content:string}>
     */
    public static function withoutRouteListViewNames(array $frames): array
    {
        $unnamed = static fn(string $markup): string => preg_replace_callback('/<!-- wp:([a-z0-9\/-]+) (\{.*?\})(\s*\/?)-->/s', static function (array $match): string {
            $attrs = json_decode($match[2], true);
            if (!is_array($attrs) || !isset($attrs['metadata']['name'])) return $match[0];
            unset($attrs['metadata']['name']);
            if (array() === $attrs['metadata']) unset($attrs['metadata']);
            return '<!-- wp:' . $match[1] . (array() === $attrs ? '' : ' ' . BlockAttributes::encode($attrs)) . $match[3] . '-->';
        }, $markup) ?? $markup;
        $layouts = array();
        foreach ($frames as $index => $frame) {
            $plain = array('opening' => $unnamed($frame['opening']), 'closing' => $unnamed($frame['closing']));
            $layouts[self::frameIdentity($plain)][$index] = $plain;
        }
        foreach ($layouts as $members) {
            if (1 === count(array_unique(array_map(static fn(int $index): string => self::frameIdentity($frames[$index]), array_keys($members))))) continue;
            foreach ($members as $index => $plain) $frames[$index] = $plain + $frames[$index];
        }
        return $frames;
    }

    /** @param array{opening:string,closing:string} $frame */
    public static function frameIdentity(array $frame): string
    {
        return (string) preg_replace('/blocks-engine-dialog(?:-trigger)?-[0-9a-f]{16}/', 'blocks-engine-dialog', EngineMarker::withoutDocumentSeeds($frame['opening'] . "\0" . $frame['closing']));
    }

    /**
     * Wordmark evidence is cross-route, not a class-name convention. Only the
     * comparison copy ignores route state; the emitted leaf is a live site title.
     */
    public static function withWordmarkRouteState(array $pages, array $assets, ?DesignSystem $designSystem = null): array
    {
        $properties = array('color', 'text-decoration', 'text-decoration-line', 'font-size', 'font-family', 'font-style', 'font-weight', 'letter-spacing', 'line-height', 'text-transform');
        // Only rules a wordmark element could be a candidate for are kept.
        // Every route's sheet of a device-selected capture carries thousands
        // of gated arms, and keeping each one's parsed selector held over
        // 100 MB while the shells were extracted (#8039). The limits still
        // count every rule with a declaration, retained or not.
        $subjectKeys = self::wordmarkSubjectKeys($pages);
        $offered = 0;
        $retain = static function (array $parsed) use ($subjectKeys, &$offered): bool {
            ++$offered;
            return self::wordmarkSubjectCandidate($parsed, $subjectKeys);
        };
        // A truncated analysis leaves the pages as they are, so neither stops
        // short of the rule limit nor walks the stylesheets past it: every
        // scanned selector is offered to the filter, so offering one more than
        // the limit is exactly when keeping every rule would have truncated.
        $analysis = (new \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer())->analyze(
            array_values(array_filter($assets, static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null))),
            '', array('*'), 4000000, 50000, 100000, 16, $retain, 50000
        );
        if ($analysis['truncated'] || $offered > 50000) return $pages;
        $entry = null;
        $entryTitle = '';
        foreach ($pages as $page) {
            if (empty($page['entrypoint'])) continue;
            $entry = $page['route']['path'] ?? '/';
            $entryTitle = trim(preg_replace('/\s+/u', ' ', (string) ($page['document_metadata']['title'] ?? '')) ?? '');
        }
        if (null === $entry) return $pages;
        $subjectIndex = \Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex::build($analysis['rules']);
        $fragments = array();
        $evidence = array(); $applicable = 0;
        foreach ($pages as $index => $page) {
            if (!empty($page['synthetic'])) continue;
            ++$applicable;
            foreach ($page['shell_candidates'] ?? array() as $candidateIndex => $candidate) {
                // A bundled part has multiple presentation owners; rewriting
                // just its primary range would discard the other device scopes.
                if ('header' !== $candidate['area'] || !empty($candidate['device_document_bundle'])) continue;
                $markup = $candidate['rest_markup'] ?? $candidate['markup'];
                $nodes = ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup));
                foreach ($nodes as $node) {
                    if (!in_array($node['name'], array('group', 'heading', 'paragraph'), true)) continue;
                    $fragment = substr($markup, $node['offset'], $node['end'] - $node['offset']);
                    if (array_key_exists($fragment, $fragments)) {
                        if (false === $fragments[$fragment]) continue;
                        [$text, $classes, $styles, $links, $presentation, $valid] = $fragments[$fragment];
                    } else {
                        $fragments[$fragment] = false;
                        $dom = HtmlSerialization::parseDocument('<body>' . $fragment . '</body>');
                        $body = $dom->getElementsByTagName('body')->item(0);
                        if (null === $body) continue;
                        $text = trim(preg_replace('/\s+/u', ' ', $body->textContent) ?? '');
                        if ('' === $text) continue;
                        // The shape decides first: resolving the author's rules for
                        // every nested block of every route's header is costly.
                        if (!self::hasWordmarkShape($body, $entry)) continue;
                        $classes = array(); $styles = array(); $links = array(); $valid = true;
                        $presentation = array('text-decoration-line' => 'none');
                        foreach ($body->getElementsByTagName('*') as $element) {
                            foreach (preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array() as $class) {
                                if ('' !== $class && !str_starts_with($class, 'wp-block-') && !str_starts_with($class, 'blocks-engine-synthetic-') && !str_starts_with($class, 'blocks-engine-propagated-') && !preg_match('/^has-(?:.+-font-(?:size|family)|text-color|.+-color)$/', $class)) $classes[$class] = true;
                            }
                            foreach (CssValueSplitter::splitTopLevel($element->getAttribute('style'), array(';')) as $style) {
                                $style = trim($style);
                                // Bare links are lowered to a zero-margin paragraph;
                                // typography is compared through the resolved presentation.
                                if ('' !== $style && !preg_match('/^(?:color|text-decoration(?:-line)?|font-size|font-family|font-style|font-weight|letter-spacing|line-height|text-transform)\s*:/', $style) && !preg_match('/^margin-(?:top|right|bottom|left):0$/', $style)) $styles[$style] = true;
                            }
                            // Core Site Title cannot retain the inner anchor's box
                            // or conditional presentation. Classes alone are not
                            // evidence: unconditional typography can be promoted.
                            if ('a' === $element->tagName && '' !== trim($element->getAttribute('class')) && self::wordmarkAnchorNeedsPresentation($element, $subjectIndex, $properties)) { $valid = false; break; }
                            $presentation = self::wordmarkPresentation($element, $presentation, $subjectIndex, $properties, $designSystem);
                            if ('a' === $element->tagName) {
                                // Core's live title replaces this anchor. Conditional
                                // visibility belongs to that source box, not its new
                                // paragraph carrier; leave responsive wordmarks intact.
                                foreach (\Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex::entries($element, $subjectIndex) as $visibilityEntry) {
                                    $rule = $visibilityEntry['rule'];
                                    if (null === $rule['condition'] || !\Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::matches($element, $rule['parsed_selector'])['matches']) continue;
                                    foreach ($rule['declarations'] as $declaration) {
                                        if ('display' === $declaration['name']) $valid = false;
                                    }
                                }
                                $links[] = html_entity_decode($element->getAttribute('href'));
                            }
                        }
                        ksort($classes); ksort($styles);
                        $fragments[$fragment] = array($text, $classes, $styles, $links, $presentation, $valid);
                    }
                    if (!$valid || count($links) > 1 || (!empty($links) && $links[0] !== $entry) || (empty($page['entrypoint']) && array($entry) !== $links)) continue;
                    $signature = hash('sha256', json_encode(array($text, array_keys($classes), array_keys($styles), $presentation)));
                    $leaf = $node;
                    while (1 === count($leaf['children'])) $leaf = $nodes[$leaf['children'][0]];
                    $attrs = json_decode($leaf['attributes'], true) ?: array();
                    unset($attrs['level'], $attrs['content']);
                    $attrs['level'] = 0;
                    $attrs['isLink'] = true;
                    $attrs['metadata']['blocksEngineWordmark'] = true;
                    foreach (array('font-size' => 'fontSize', 'font-family' => 'fontFamily', 'font-style' => 'fontStyle', 'font-weight' => 'fontWeight', 'letter-spacing' => 'letterSpacing', 'line-height' => 'lineHeight', 'text-decoration-line' => 'textDecoration', 'text-transform' => 'textTransform') as $property => $attribute) {
                        if (isset($presentation[$property])) {
                            unset($attrs[$attribute]);
                            $attrs['style']['typography'][$attribute] = $presentation[$property];
                        }
                    }
                    if (isset($presentation['color'])) {
                        $color = json_decode($presentation['color'], true);
                        $attrs['style']['color']['text'] = is_array($color)
                            ? sprintf('rgba(%s,%s,%s,%s)', ...$color) : $presentation['color'];
                        unset($attrs['textColor']);
                    }
                    // Core's link must not acquire the theme's generic anchor
                    // colour or underline after moving presentation to the title.
                    $attrs['style']['elements']['link']['color']['text'] = 'inherit';
                    $attrs['style']['elements']['link']['typography']['textDecoration'] = $presentation['text-decoration-line'] ?? 'none';
                    $evidence[$signature][$index][] = array('candidate' => $candidateIndex, 'offset' => $node['offset'], 'length' => $node['end'] - $node['offset'], 'leaf_offset' => $leaf['offset'], 'leaf_length' => $leaf['end'] - $leaf['offset'], 'attributes' => $attrs, 'entrypoint_heading' => !empty($page['entrypoint']) && 'heading' === $leaf['name'], 'matches_site_title' => '' !== $entryTitle && $text === $entryTitle);
                }
            }
        }
        foreach ($evidence as $signature => $routes) {
            if ($applicable < 2 || count($routes) !== $applicable) continue;
            // Ambiguous repeated labels are not structural wordmark evidence.
            if (array_filter($routes, static fn(array $matches): bool => 1 !== count($matches))) continue;
            // Every copy of the shared part carries the entrypoint's evidence,
            // irrespective of which route supplies the extracted template part.
            $entrypointHeading = false;
            foreach ($routes as $matches) if ($matches[0]['entrypoint_heading']) $entrypointHeading = true;
            foreach ($routes as $index => $matches) {
                $match = $matches[0];
                $attrs = $match['attributes'];
                $attrs['metadata']['blocksEngineWordmarkHeading'] = $entrypointHeading;
                $replacement = '<!-- wp:site-title ' . BlockAttributes::encode($attrs) . ' /-->';
                $candidate = &$pages[$index]['shell_candidates'][$match['candidate']];
                $markup = $candidate['rest_markup'] ?? $candidate['markup'];
                $identity = substr_replace($markup, '<!-- shared-wordmark:' . $signature . ' -->', $match['offset'], $match['length']);
                $candidate['identity_markup'] = ChromeIdentity::markup($identity);
                $candidate['wordmark_route_state'] = true;
                // Shared branding establishes shell identity even when its label
                // is not the configured site title. Keep that authored leaf:
                // core/site-title would replace it with the entry document title.
                if (!$match['matches_site_title']) {
                    unset($candidate);
                    continue;
                }
                $part = substr_replace($markup, $replacement, $match['leaf_offset'], $match['leaf_length']);
                $candidate['template_part_markup'] = ShellCandidateDiscovery::landmarkPartMarkup(RestingNavigation::markup($part), 'header');
                unset($candidate);
            }
        }
        return $pages;
    }

    /**
     * A menu can mark the served route's link with nothing but a class swap:
     * no aria-current, no current/active token. Cross-route evidence names it
     * anyway: a link's look on the routes it does not name is its resting
     * presentation. The comparison and part copies give the link naming the
     * served route that resting look; the navigation keeps its current-item
     * markers, so WordPress paints whichever item is current per request.
     *
     * A submenu whose descendant link names the served route is its current
     * ancestor and can carry an active look of its own; on the routes outside
     * it, the same submenu rests, so it is given that resting look too. A link
     * naming an ancestor of the served route (a section above its post) can
     * wear the current look as well, so it is no evidence of a resting look. Links
     * and submenus are compared by area, label, URL and occurrence, so a menu
     * repeated in one header (a bar and its drawer) keeps each copy's look.
     * Resting looks are read among candidates of one design, the same markup
     * apart from classes and route numbers, so a route with another header
     * does not contradict the evidence of the routes that share one.
     *
     * @param array<int,array<string,mixed>> $pages
     * @return array<int,array<string,mixed>>
     */
    public static function withRouteCurrentLinksAtRest(array $pages): array
    {
        $item = '/<!--\s*(\/)?wp:navigation-(link|submenu)(?:\s+(\{.*?\}))?\s*(\/)?-->/s';
        $isMarker = static fn (string $class): bool => 1 === preg_match('/^blocks-engine-(?:current-navigation-|navigation-current-)/', $class);
        $classes = static fn (array $attrs): array => array_values(array_filter(preg_split('/\s+/', trim((string) ($attrs['className'] ?? ''))) ?: array()));
        $atRest = static function (array $attrs) use ($isMarker, $classes): array {
            $kept = array_values(array_filter($classes($attrs), static fn (string $class): bool => !$isMarker($class)));
            if (array() === $kept) unset($attrs['className']); else $attrs['className'] = implode(' ', $kept);
            return $attrs;
        };
        $urlPath = static fn (array $attrs): ?string => is_string($attrs['url'] ?? null) && !str_contains($attrs['url'], '#')
            ? ('' === ($path = rtrim(explode('?', $attrs['url'])[0], '/')) ? '/' : $path) : null;
        $names = static fn (array $attrs, string $route): bool => $urlPath($attrs) === $route;
        $namesAncestor = static fn (array $attrs, string $route): bool => !in_array($urlPath($attrs), array(null, '/'), true) && str_starts_with($route, $urlPath($attrs) . '/');
        // An item's attributes as the shell identity sees them, without
        // generated markers (a label's per-document semantic class) or the
        // rule-match classes only some routes compiled.
        $asIdentity = static fn (array $attrs): array => json_decode(preg_replace('/^<!-- wp:navigation-submenu (.*) -->$/s', '$1', ChromeIdentity::withoutRuleMatchClasses(ChromeIdentity::markup('<!-- wp:navigation-submenu ' . BlockAttributes::encode($attrs) . ' -->'))) ?? '', true) ?: array();
        // Each menu item of a candidate, in order: its key, attributes, comment
        // range, and whether it names the route or (a submenu) holds one that does.
        $items = static function (string $markup, string $area, string $route) use ($item, $names, $asIdentity): array {
            preg_match_all($item, $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            $rows = array(); $open = array(); $seen = array();
            foreach ($matches as $match) {
                if ('' !== ($match[1][0] ?? '')) {
                    array_pop($open);
                    continue;
                }
                $attrs = json_decode($match[3][0] ?? '', true);
                if (!is_array($attrs)) $attrs = array();
                $identity = json_encode(array($match[2][0], isset($attrs['label']) ? ($asIdentity(array('label' => $attrs['label']))['label'] ?? null) : null, rtrim((string) ($attrs['url'] ?? ''), '/')));
                $seen[$identity] = ($seen[$identity] ?? 0) + 1;
                $current = $names($attrs, $route);
                $rows[] = array('kind' => $match[2][0], 'key' => $area . "\0" . $identity . "\0" . $seen[$identity], 'attrs' => $attrs, 'offset' => $match[0][1], 'length' => strlen($match[0][0]), 'current' => $current, 'holds' => false, 'closed' => '' !== ($match[4][0] ?? ''), 'valid' => isset($match[3][0]) && '' !== $match[3][0] && is_array(json_decode($match[3][0], true)));
                $index = array_key_last($rows);
                if ($current) foreach ($open as $parent) $rows[$parent]['holds'] = true;
                if ('submenu' === $match[2][0] && !$rows[$index]['closed']) $open[] = $index;
            }
            return $rows;
        };
        // A menu item's presentation is what route state repaints, so it is
        // not part of the design: the item counts by its label and URL.
        $design = static fn (array $candidate): string => hash('sha256', (string) preg_replace(array('/"className"\s*:\s*"[^"]*"|\sclass="[^"]*"/', '/[0-9]+/'), array('', '#'), (string) preg_replace_callback($item, static function (array $match): string {
            $attrs = json_decode($match[3] ?? '', true);
            return '' !== $match[1] || !is_array($attrs) ? $match[0] : '<!-- wp:navigation-' . $match[2] . ' ' . BlockAttributes::encode(array_intersect_key($attrs, array('label' => true, 'url' => true))) . ' ' . ($match[4] ?? '') . '-->';
        }, (string) ($candidate['identity_markup'] ?? $candidate['markup']))));
        $resting = array(); $held = array(); $exact = array();
        foreach ($pages as $page) {
            if (!empty($page['synthetic'])) continue;
            $route = (string) ($page['route']['path'] ?? '');
            foreach ($page['shell_candidates'] ?? array() as $candidate) {
                foreach ($items($candidate['markup'], $design($candidate) . "\0" . $candidate['area'], $route) as $row) {
                    if (!$row['valid'] || $row['current'] || $namesAncestor($row['attrs'], $route)) continue;
                    $rest = $atRest($row['attrs']);
                    // One look is one presentation: per-document generated markers
                    // (an item's anchor or label semantic class) do not split it.
                    $look = BlockAttributes::encode($asIdentity($rest));
                    if ($row['holds']) $held[$row['key']][$look] = $rest;
                    else {
                        $resting[$row['key']][$look] = $rest;
                        // A look ignores inline presentation; the exact rest keeps it.
                        $exact[$row['key']][ChromeIdentity::markup('<!-- wp:navigation-link ' . BlockAttributes::encode($rest) . ' /-->')] = true;
                    }
                }
            }
        }
        // A submenu holding the served route on every route (an overflow menu
        // listing all items) never rests. Route state only adds classes, to
        // the item or its anchor, so when one observed look is contained in
        // every other, it is the rest. Looks compare as the shell identity
        // sees them, without generated markers.
        $contained = static function (array $look, array $other) use ($classes, $asIdentity): bool {
            $parts = static function (array $attrs) use ($classes, $asIdentity): array {
                $attrs = $asIdentity($attrs);
                $anchor = $classes($attrs['metadata']['blocksEngineNavigationAnchor'] ?? array());
                $item = $classes($attrs);
                unset($attrs['className'], $attrs['metadata']['blocksEngineNavigationAnchor']['className']);
                return array($item, $anchor, $attrs);
            };
            [$lookItem, $lookAnchor, $lookRest] = $parts($look);
            [$otherItem, $otherAnchor, $otherRest] = $parts($other);
            return array() === array_diff($lookItem, $otherItem) && array() === array_diff($lookAnchor, $otherAnchor) && $lookRest === $otherRest;
        };
        foreach ($held as $key => $looks) {
            if (isset($resting[$key]) || count($looks) < 2) continue;
            $base = array_filter($looks, static function (array $look) use ($looks, $contained): bool {
                foreach ($looks as $other) if (!$contained($look, $other)) return false;
                return true;
            });
            if (1 === count($base)) $resting[$key] = $base;
        }
        // Each candidate's rested copy, and its identity view: a rested item
        // read as the routes it does not name show it, without its current
        // markers, so it keeps its own resting presentation rather than
        // adopting its peers' (an item that rests unlike its peers, such as a
        // site title link, would otherwise compare differently on its own route).
        $plans = array(); $groups = array();
        foreach ($pages as $pageIndex => $page) {
            if (!empty($page['synthetic']) || !is_array($page['shell_candidates'] ?? null)) continue;
            $route = (string) ($page['route']['path'] ?? '');
            foreach ($page['shell_candidates'] as $candidateIndex => $candidate) {
                $markup = $candidate['markup'];
                $rested = $markup; $identityMarkup = $markup;
                $group = $design($candidate) . "\0" . $candidate['area'];
                $rows = $items($markup, $group, $route);
                // Without an item naming the route, the navigation runtime marks
                // the item naming its longest ancestor current (the served
                // section), so that item's captured state rests too.
                $section = null;
                if (!array_filter($rows, static fn (array $row): bool => $row['current'])) {
                    foreach ($rows as $position => $row) {
                        if ($row['valid'] && $namesAncestor($row['attrs'], $route) && (null === $section || strlen((string) $urlPath($row['attrs'])) > strlen((string) $urlPath($rows[$section]['attrs'])))) $section = $position;
                    }
                }
                foreach (array_reverse($rows, true) as $position => $row) {
                    if (!$row['valid']) continue;
                    // Only one resting look is evidence of the item's own presentation.
                    $rest = $resting[$row['key']] ?? array();
                    if (1 !== count($rest)) continue;
                    $rest = reset($rest);
                    // The item keeps its own label; only its markers are per document.
                    if (isset($row['attrs']['label'])) $rest['label'] = $row['attrs']['label'];
                    // An item that already wears the resting look, as the shell
                    // identity sees it, keeps its own copy: the stored rest is
                    // one route's raw attributes, and an evidence route's carry
                    // carriers and inline values no other route renders.
                    $wearsRest = BlockAttributes::encode($asIdentity($rest)) === BlockAttributes::encode($asIdentity($atRest($row['attrs'])));
                    if (!($row['current'] || $position === $section || ('submenu' === $row['kind'] && $row['holds']))) continue;
                    if ($wearsRest) {
                        // The identity drops a current item's own presentation.
                        // An item that wears exactly its one observed rest (a
                        // site title link resting unlike its peers) is read
                        // without its current markers, as the routes it does
                        // not name show it, rather than in its peers' look.
                        $exactRest = $exact[$row['key']] ?? array();
                        if (array(ChromeIdentity::markup('<!-- wp:navigation-link ' . BlockAttributes::encode($atRest($row['attrs'])) . ' /-->') => true) === $exactRest) {
                            $identityMarkup = substr_replace($identityMarkup, '<!-- wp:navigation-' . $row['kind'] . ' ' . BlockAttributes::encode($atRest($row['attrs'])) . ($row['closed'] ? ' /-->' : ' -->'), $row['offset'], $row['length']);
                        }
                        continue;
                    }
                    $markers = array_values(array_filter($classes($row['attrs']), $isMarker));
                    if (array() !== $markers) $rest['className'] = trim(($rest['className'] ?? '') . ' ' . implode(' ', $markers));
                    $comment = '<!-- wp:navigation-' . $row['kind'] . ' ' . BlockAttributes::encode($rest) . ($row['closed'] ? ' /-->' : ' -->');
                    $rested = substr_replace($rested, $comment, $row['offset'], $row['length']);
                    $identityMarkup = substr_replace($identityMarkup, $comment, $row['offset'], $row['length']);
                }
                $plans[$pageIndex][$candidateIndex] = compact('group', 'rested', 'identityMarkup');
                if ($identityMarkup !== $rested) $groups[$group] = true;
            }
        }
        // Recompute only copies this candidate's own derivation reproduces.
        $derive = static fn (array $candidate): ?\Closure => match ($candidate['identity_markup'] ?? null) {
            ChromeIdentity::markup($candidate['markup']) => ChromeIdentity::markup(...),
            ShellCandidateDiscovery::nestedChromeIdentity($candidate['markup']) => ShellCandidateDiscovery::nestedChromeIdentity(...),
            ShellCandidateDiscovery::deviceCopyIdentity($candidate['markup']) => ShellCandidateDiscovery::deviceCopyIdentity(...),
            default => null,
        };
        $derivations = array();
        foreach ($plans as $pageIndex => $candidatePlans) foreach ($candidatePlans as $candidateIndex => $plan) {
            if (!isset($groups[$plan['group']])) continue;
            $derivation = $derive($pages[$pageIndex]['shell_candidates'][$candidateIndex]);
            $derivations[$pageIndex][$candidateIndex] = $derivation;
            // The identity view must reach every copy of a design or none: a
            // copy whose identity came from elsewhere (an isolated source
            // artifact) keeps it, so its peers keep their peer-adopting identity.
            if (null === $derivation) $groups[$plan['group']] = false;
        }
        foreach ($plans as $pageIndex => $candidatePlans) foreach ($candidatePlans as $candidateIndex => $plan) {
            $candidate = &$pages[$pageIndex]['shell_candidates'][$candidateIndex];
            $markup = $candidate['markup'];
            $identityView = true === ($groups[$plan['group']] ?? null);
            $identitySource = $identityView ? $plan['identityMarkup'] : $plan['rested'];
            if ($identitySource !== $markup) {
                $derivation = $derivations[$pageIndex][$candidateIndex] ?? $derive($candidate);
                if (null !== $derivation && ($candidate['template_part_markup'] ?? null) === ShellCandidateDiscovery::landmarkPartMarkup(RestingNavigation::markup($markup), $candidate['area'])) {
                    $candidate['identity_markup'] = $derivation($identitySource);
                    if ($plan['rested'] !== $markup) {
                        $candidate['rest_markup'] = $plan['rested'];
                        $candidate['template_part_markup'] = ShellCandidateDiscovery::landmarkPartMarkup(RestingNavigation::markup($plan['rested']), $candidate['area']);
                    }
                }
            }
            unset($candidate);
        }
        return $pages;
    }

    /** Presentation that cannot move from the authored link to Core's title. */
    private static function wordmarkAnchorNeedsPresentation(\DOMElement $element, array $subjectIndex, array $properties): bool
    {
        $rules = array_column(\Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex::entries($element, $subjectIndex), 'rule');
        $rules[] = array('declarations' => \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer::declarations($element->getAttribute('style'), array('*')), 'inline' => true);
        foreach ($rules as $rule) {
            if (empty($rule['inline']) && !\Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::matches($element, $rule['parsed_selector'])['matches']) continue;
            foreach ($rule['declarations'] as $declaration) {
                $name = $declaration['name'];
                $value = trim(preg_replace('/\s*!important\s*$/i', '', $declaration['value']) ?? $declaration['value']);
                if (null !== ($rule['condition'] ?? null)) return true;
                if (in_array($name, $properties, true)) continue;
                // Lowering bare links adds zero paragraph margins; those do
                // not require preserving an independently styled anchor box.
                if (preg_match('/^margin(?:-(?:top|right|bottom|left))?$/', $name) && preg_match('/^0(?:px)?$/', $value)) continue;
                return true;
            }
        }
        return false;
    }

    /**
     * Ids and classes of every element in a fragment withWordmarkRouteState()
     * reads: header candidates' group, heading and paragraph blocks, parsed as
     * that pass parses them. Editor anchor classes stand for their ids too, as
     * CssSubjectIndex::entries() reads them.
     *
     * @param array<int,array<string,mixed>> $pages
     * @return array{ids:array<string,true>,classes:array<string,true>}
     */
    public static function wordmarkSubjectKeys(array $pages): array
    {
        $keys = array('ids' => array(), 'classes' => array());
        $seen = array();
        foreach ($pages as $page) {
            if (!empty($page['synthetic'])) continue;
            foreach ($page['shell_candidates'] ?? array() as $candidate) {
                if ('header' !== $candidate['area'] || !empty($candidate['device_document_bundle'])) continue;
                $markup = $candidate['rest_markup'] ?? $candidate['markup'];
                foreach (ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup)) as $node) {
                    if (!in_array($node['name'], array('group', 'heading', 'paragraph'), true)) continue;
                    $fragment = substr($markup, $node['offset'], $node['end'] - $node['offset']);
                    if (isset($seen[$fragment])) continue;
                    $seen[$fragment] = true;
                    $body = HtmlSerialization::parseDocument('<body>' . $fragment . '</body>')->getElementsByTagName('body')->item(0);
                    if (null === $body) continue;
                    foreach ($body->getElementsByTagName('*') as $element) {
                        if ($element->hasAttribute('id')) $keys['ids'][$element->getAttribute('id')] = true;
                        foreach (preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($element->getAttribute('class'))) ?: array() as $class) {
                            $keys['classes'][$class] = true;
                            $anchoredId = EngineMarker::editorAnchorId($class);
                            if (null !== $anchoredId) $keys['ids'][$anchoredId] = true;
                        }
                    }
                }
            }
        }
        return $keys;
    }

    /**
     * Whether CssSubjectIndex::entries() can return a rule with this selector
     * for an element carrying only these ids and classes. Tag, attribute and
     * universal subjects always can.
     *
     * @param array<string,mixed> $parsed
     * @param array{ids:array<string,true>,classes:array<string,true>} $keys
     */
    public static function wordmarkSubjectCandidate(array $parsed, array $keys): bool
    {
        foreach (\Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex::buckets($parsed) as [$bucket, $key]) {
            if (('ids' !== $bucket && 'classes' !== $bucket) || isset($keys[$bucket][$key])) return true;
        }
        return false;
    }

    /**
     * A wordmark is a single text leaf, possibly wrapped in a logo container,
     * that links to the entry page if anywhere. Never swallow sibling copy or
     * navigation.
     */
    private static function hasWordmarkShape(\DOMElement $body, string $entry): bool
    {
        $links = 0;
        foreach ($body->getElementsByTagName('*') as $element) {
            if (!in_array($element->tagName, array('div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'a'), true)) return false;
            $children = 0;
            foreach ($element->childNodes as $child) if ($child instanceof \DOMElement || ($child instanceof \DOMText && '' !== trim($child->textContent))) ++$children;
            if ($children > 1) return false;
            if ('a' === $element->tagName && (++$links > 1 || html_entity_decode($element->getAttribute('href')) !== $entry)) return false;
        }
        return true;
    }

    /** Resolve the single text leaf through its wrappers, not block-support placement. */
    private static function wordmarkPresentation(\DOMElement $element, array $inherited, array $subjectIndex, array $properties, ?DesignSystem $designSystem): array
    {
        $facts = array();
        $rules = array_column(\Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex::entries($element, $subjectIndex), 'rule');
        $rules[] = array('declarations' => \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer::declarations($element->getAttribute('style'), $properties), 'inline' => true, 'specificity' => array(0, 0, 0), 'order' => PHP_INT_MAX);
        foreach ($rules as $rule) {
            if (empty($rule['inline']) && (null !== $rule['condition'] || !\Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::matches($element, $rule['parsed_selector'])['matches'])) continue;
            foreach ($rule['declarations'] as $declaration) {
                if (!in_array($declaration['name'], $properties, true)) continue;
                $value = $declaration['value'];
                $important = (bool) preg_match('/\s*!important\s*$/i', $value);
                $value = trim(preg_replace('/\s*!important\s*$/i', '', $value) ?? $value);
                $property = 'text-decoration' === $declaration['name'] ? 'text-decoration-line' : $declaration['name'];
                \Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade::apply($facts, $property, array_merge($rule, array('important' => $important, 'value' => $value)));
            }
        }
        foreach ($facts as $property => $fact) {
            $value = $fact['value'];
            // Output presets retain the captured value as their fallback.
            $value = preg_replace('/var\(--wp--preset--[^,()]+,\s*([^()]+)\)/', '$1', $value) ?? $value;
            if (in_array(strtolower($value), array('inherit', 'unset', 'currentcolor'), true)) continue;
            if ('color' === $property) {
                // Compare the paint, not whether a route already bound it to
                // a preset. The extracted site title binds its own color.
                if (str_starts_with($value, 'var(--wp--preset--color--') && str_ends_with($value, ')')) {
                    $slug = substr($value, strlen('var(--wp--preset--color--'), -1);
                    $value = $designSystem?->color($slug) ?? $value;
                }
                $color = \Automattic\BlocksEngine\PhpTransformer\Css\CssColor::parse($value);
                if (null !== $color) $value = json_encode($color);
            }
            $inherited[$property] = $value;
        }
        ksort($inherited);
        return $inherited;
    }

    /**
     * Canonicalize route-numbered authored ids only when the same stem varies
     * across candidates and nothing references the ids. References inside the
     * shells (href="#…", aria-controls, for) keep their per-route targets, and
     * a stylesheet selector that names any candidate's id (`#top-202`,
     * `[id="top-202"]`) carries per-route presentation: the shared part keeps
     * one page's id, so the other page would lose the styling written for its
     * own. Stylesheet references are read with the shared-chrome scoping
     * inventory (stylesheetReferencedShellIds), not a second CSS parser.
     *
     * Ids are read from block anchors, rendered `id` attributes and the JSON
     * wrapper attributes of layout shells. Builders number tracking data
     * attributes per route too (`data-track="Logo.Link.75449.click"`); a data
     * value whose digit runs differ on every candidate, with identical text
     * around them, is the same route-numbered handle. Positions are compared
     * among candidates whose numbered values share one stem sequence, so a
     * structurally different candidate (another design) neither blocks nor
     * joins them.
     */
    public static function canonicalizeRouteNumberedShellIds(array $markups, array $stylesheetIds = array('ids' => array(), 'patterns' => array()), array $sourceMarkups = array()): array
    {
        $rows = array(); $groups = array();
        foreach ($markups as $index => $markup) {
            preg_match_all('/"anchor"\s*:\s*"([^"]+)"|"id"\s*:\s*"([^"]+)"|\bid="([^"]+)"|"(data-[\w-]+)"\s*:\s*"([^"]*)"|\s(data-[\w-]+)="([^"]*)"/', $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            $row = array();
            foreach ($matches as $match) {
                $data = '' !== ($match[4][0] ?? '') ? 4 : ('' !== ($match[6][0] ?? '') ? 6 : null);
                if (null !== $data) {
                    [$value, $offset] = $match[$data + 1];
                    if (!preg_match('/[0-9]/', $value)) continue;
                    $row[] = array('data', $value, $offset, $match[$data][0] . '=' . preg_replace('/[0-9]+/', '#', $value));
                    continue;
                }
                $group = '' !== $match[1][0] ? 1 : ('' !== ($match[2][0] ?? '') ? 2 : 3);
                [$value, $offset] = $match[$group];
                // The route number is the id's one digit run, whether a trailing
                // suffix (top-101, top_101, top101), a builder's instance prefix
                // (n-101-navId-mobile) or the whole id (`id="5"`). The stem keeps
                // its separators, so the placeholder stays a valid id.
                $row[] = array('id', $value, $offset, preg_match('/^([^0-9]*)[0-9]+([^0-9]*)$/', $value, $stem) ? $stem[1] . '#' . $stem[2] : $value);
            }
            $rows[$index] = $row;
            $groups[json_encode(array_column($row, 3))][] = $index;
        }
        $replace = array();
        foreach ($groups as $indexes) {
            if (count($indexes) < 2) continue;
            foreach ($rows[$indexes[0]] as $position => [$kind, , , $stem]) {
                if ($stem === $rows[$indexes[0]][$position][1]) continue;
                // A candidate whose id is referenced keeps it, and so stays out of
                // a part the others share; the rest canonicalize among themselves.
                $variants = array(); $kept = array();
                foreach ($indexes as $index) {
                    $value = $rows[$index][$position][1];
                    if ('data' !== $kind && self::stylesheetTargetsId($value, $stylesheetIds)) continue;
                    if ('data' !== $kind && preg_match('/(?:href\s*=\s*["\']#' . preg_quote($value, '/') . '["\']|(?:aria-controls|for)\s*=\s*["\']' . preg_quote($value, '/') . '["\'])/i', $markups[$index])) continue;
                    $variants[$value] = true;
                    $kept[] = $index;
                }
                if (count($variants) < 2 || ('data' === $kind && count($variants) !== count($indexes))) continue;
                foreach ($kept as $index) $replace[$index][$position] = str_replace('#', '__route__', 'data' === $kind ? substr($stem, strpos($stem, '=') + 1) : $stem);
            }
        }
        foreach ($replace as $index => $positions) {
            krsort($positions);
            $followed = array();
            foreach ($positions as $position => $to) {
                [$kind, $from, $offset] = $rows[$index][$position];
                $markups[$index] = substr_replace($markups[$index], $to, $offset, strlen($from));
                if ('id' === $kind) $followed[] = array($from, $to);
            }
            // A value naming a canonicalized id (a builder's `toggleid`, a
            // dialog's trigger list) is the same route number, so it follows.
            foreach ($followed as [$from, $to]) {
                $markups[$index] = preg_replace('/(="|(?<=[\[,:])")' . preg_quote($from, '/') . '"/', '${1}' . $to . '"', $markups[$index]) ?? $markups[$index];
            }
        }
        return self::withoutDocumentGeneratedIds($markups, $stylesheetIds, $sourceMarkups);
    }

    /**
     * Builders stamp every element id of a document with that document's
     * instance (`comp-a1_r_comp-p7`, `comp-b2_r_comp-p7` on one route,
     * `…_r_comp-q4` on the next) and often repeat the id as a class token,
     * which survives on blocks whose identity copy drops the id. A digit-bearing
     * id segment that two or more ids of one shell carry, and no other
     * candidate does, is such a stamp. An id, or a class naming one, that
     * carries the stamp, that no other candidate carries and that no stylesheet
     * selector or reference inside the shell names, identifies the document
     * rather than the chrome, so it leaves the identity. A lone differing id is
     * not a stamp, and shared, referenced and ordinary class tokens stay, so
     * shells that differ in content or styling never merge on this ground.
     * `$sourceMarkups` holds each candidate's full markup when its identity
     * copy omits ids.
     *
     * @param array<int,string> $markups @param array{ids:array<string,true>,patterns:list<array{0:string,1:string}>,classes?:array<string,true>} $inventory @param array<int,string> $sourceMarkups
     * @return array<int,string>
     */
    private static function withoutDocumentGeneratedIds(array $markups, array $inventory, array $sourceMarkups = array()): array
    {
        if (count($markups) < 2) return $markups;
        $idPattern = '/"anchor"\s*:\s*"([^"]+)"|\bid="([^"]+)"/';
        // Builders also restate a stamped id in a data attribute (a test hook
        // such as `data-testid="svgRoot-<id>"`), which carries the same stamp.
        $dataPattern = '/"data-[\w-]+"\s*:\s*"([^"]+)"|\sdata-[\w-]+="([^"]+)"/';
        $segments = static fn(string $id): array => array_values(array_unique(array_filter(preg_split('/[-_]+/', $id) ?: array(), static fn(string $segment): bool => 1 === preg_match('/[0-9]/', $segment))));
        // Routes rendered from one dynamic page carry one stamp and identical
        // shells: they are one document instance, counted once.
        $instances = array();
        foreach ($markups as $index => $markup) $instances[$index] = hash('sha256', $markup);
        $elementIds = array(); $dataValues = array(); $segmentDocuments = array();
        foreach ($markups as $index => $markup) {
            preg_match_all($idPattern, $markup . ($sourceMarkups[$index] ?? ''), $matches);
            $elementIds[$index] = array_values(array_unique(array_filter(array_merge($matches[1], $matches[2]))));
            preg_match_all($dataPattern, $markup, $matches);
            $dataValues[$index] = array_values(array_diff(array_unique(array_filter(array_merge($matches[1], $matches[2]))), $elementIds[$index]));
            foreach (array_merge($elementIds[$index], $dataValues[$index]) as $id) foreach ($segments($id) as $segment) $segmentDocuments[$segment][$instances[$index]][$id] = true;
        }
        $tokens = array(); $counts = array();
        foreach ($markups as $index => $markup) {
            $stamps = array();
            foreach ($segmentDocuments as $segment => $documents) if (1 === count($documents) && count($documents[$instances[$index]] ?? array()) > 1) $stamps[$segment] = true;
            $tokens[$index] = array();
            if (array() === $stamps) continue;
            $ids = array_flip($elementIds[$index]);
            preg_match_all($idPattern, $markup, $matches);
            foreach (array_merge($matches[1], $matches[2]) as $id) if ('' !== $id) $tokens[$index][$id] = 'id';
            preg_match_all('/"className"\s*:\s*"([^"]*)"|\bclass="([^"]*)"/', $markup, $matches);
            foreach (preg_split('/\s+/', implode(' ', array_merge($matches[1], $matches[2]))) ?: array() as $class) {
                if (isset($ids[$class]) && !isset($tokens[$index][$class])) $tokens[$index][$class] = 'class';
            }
            foreach ($dataValues[$index] as $value) if (!isset($tokens[$index][$value]) && 1 === preg_match('/^[\w-]+$/', $value)) $tokens[$index][$value] = 'data';
            $tokens[$index] = array_filter($tokens[$index], static fn(string $kind, int|string $token): bool => array() !== array_intersect_key($stamps, array_flip($segments((string) $token))), ARRAY_FILTER_USE_BOTH);
            foreach (array_keys($tokens[$index]) as $token) $counts[$token][$instances[$index]] = true;
        }
        foreach ($tokens as $index => $documentTokens) {
            foreach ($documentTokens as $token => $kind) {
                $token = (string) $token;
                if (1 !== count($counts[$token]) || isset($inventory['classes'][$token]) || self::stylesheetTargetsId($token, $inventory)) continue;
                $quoted = preg_quote($token, '/');
                if (preg_match('/(?:href="[^"]*#|"url"\s*:\s*"[^"]*#|(?:aria-[\w-]+|for)="(?:[^"]*\s)?)' . $quoted . '(?![\w-])/i', $markups[$index])) continue;
                $markups[$index] = preg_replace('/(?<![\w-])' . $quoted . '(?![\w-])/', '__document_id__', $markups[$index]) ?? $markups[$index];
            }
        }
        return $markups;
    }

    /** @param array<int,array<string,mixed>> $pages @return list<string> */
    public static function pageSourcePaths(array $pages): array
    {
        return array_values(array_filter(array_map(static fn(array $page): string => (string) ($page['source_path'] ?? ''), $pages)));
    }

    /**
     * The id hooks (`#id`, `[id…]`) that stylesheets applying to any of the
     * given pages name. This is the shared-chrome scoping inventory: plan
     * assets already carry their route instances and scopes, and rule preludes
     * are read with the same style-rule visitor the scoping uses.
     *
     * Engine markers are listed on their own: RichText markers are named
     * through their carrier's style attribute (`mark[style*=…]`) as well as
     * classes, and any marker a selector names is identity, not noise.
     *
     * @param array<int,array<string,mixed>> $assets @param list<string> $sourcePaths @return array{ids:array<string,true>,patterns:list<array{0:string,1:string}>,classes:array<string,true>,class_patterns:list<string>,markers:array<string,true>,device_scoped_styles:bool}
     */
    public static function stylesheetReferencedShellIds(array $assets, array $sourcePaths): array
    {
        $inventory = array('ids' => array(), 'patterns' => array(), 'classes' => array(), 'class_patterns' => array(), 'markers' => array(), 'device_scoped_styles' => false);
        if (array() === $sourcePaths) return $inventory;
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || '' === trim($asset['content']) || !StylesheetActivation::active($asset)) continue;
            if (!self::stylesheetAppliesToPages($asset, $sourcePaths)) continue;
            $editorPreview = 'editor-static-state' === ($asset['source'] ?? '');
            (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$inventory, $editorPreview): void {
                // Only the capture visibility rules can safely lose their wrappers.
                if (!$editorPreview && (str_contains($prelude, CaptureEvidence::DESKTOP_DOCUMENT_CLASS) || str_contains($prelude, CaptureEvidence::MOBILE_DOCUMENT_CLASS))) {
                    if (!in_array(trim($prelude), array('.' . CaptureEvidence::DESKTOP_DOCUMENT_CLASS, '.' . CaptureEvidence::MOBILE_DOCUMENT_CLASS), true)
                        || !preg_match('/^\s*display\s*:\s*(?:none|contents)\s*(?:!important)?\s*;?\s*$/i', $body)) {
                        $inventory['device_scoped_styles'] = true;
                    }
                }
                foreach ((bool) preg_match_all('/\.(-?[_a-zA-Z][\w-]*)/', $prelude, $classes) ? $classes[1] : array() as $class) $inventory['classes'][(string) $class] = true;
                foreach ((bool) preg_match_all('/\[\s*class\s*[*~^$|]?=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]\s]+))/i', $prelude, $patterns, PREG_SET_ORDER) ? $patterns : array() as $pattern) $inventory['class_patterns'][] = trim((string) end($pattern));
                foreach ((bool) preg_match_all(EngineMarker::pattern(), $prelude, $markers) ? $markers[0] : array() as $marker) $inventory['markers'][(string) $marker] = true;
                foreach (self::selectorIdReferences($prelude) as $reference) {
                    if (is_string($reference)) $inventory['ids'][$reference] = true;
                    else $inventory['patterns'][] = $reference;
                }
            });
        }
        return $inventory;
    }

    /** Whether a stylesheet asset styles one of the pages: a route instance, a scope naming one, or a global resource. */
    public static function stylesheetAppliesToPages(array $asset, array $sourcePaths): bool
    {
        $instances = array_column($asset['stylesheet_instances'] ?? array(), 'source_path');
        if (array() !== array_intersect($instances, $sourcePaths)) return true;
        $global = false;
        foreach ($asset['scopes'] ?? array() as $scope) {
            if (!is_array($scope)) continue;
            if ('global' === ($scope['kind'] ?? null) || !isset($scope['source_path'])) $global = true;
            elseif (in_array((string) $scope['source_path'], $sourcePaths, true)) return true;
        }
        // A resource with no document occurrence and no page scope loads on every route.
        return $global || (array() === $instances && array() === ($asset['scopes'] ?? array()));
    }

    /**
     * Id references in one selector prelude: `#id` tokens (including inside
     * `:not()` and `:is()`, whose match also depends on the id), and `[id…]`
     * values — word lists for `~=`, match patterns for the substring forms.
     *
     * @return list<string|array{0:string,1:string}>
     */
    private static function selectorIdReferences(string $selector): array
    {
        $references = array();
        foreach ((bool) preg_match_all('/#(-?[_a-zA-Z][\w-]*)/', $selector, $matches) ? $matches[1] : array() as $id) $references[] = (string) $id;
        foreach ((bool) preg_match_all('/\[\s*id\s*([*~^$|]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]\s]+))\s*[^\]]*\]/i', $selector, $matches, PREG_SET_ORDER) ? $matches : array() as $match) {
            $value = '' !== ($match[2] ?? '') ? (string) $match[2] : ('' !== ($match[3] ?? '') ? (string) $match[3] : (string) ($match[4] ?? ''));
            if ('~=' === $match[1]) {
                foreach (preg_split('/\s+/', trim($value)) ?: array() as $word) if ('' !== $word) $references[] = $word;
            } else {
                $references[] = array($match[1], $value);
            }
        }
        return $references;
    }

    /** Whether the stylesheet inventory names a candidate id: a literal `#id`, a `[id…]` value, or a substring of one. */
    private static function stylesheetTargetsId(string $id, array $inventory): bool
    {
        if (isset($inventory['ids'][$id])) return true;
        foreach ($inventory['patterns'] ?? array() as $pattern) {
            [$operator, $value] = $pattern;
            if ('' === $value) continue;
            if ('^=' === $operator) $matched = str_starts_with($id, $value);
            elseif ('$=' === $operator) $matched = str_ends_with($id, $value);
            elseif ('*=' === $operator) $matched = str_contains($id, $value);
            elseif ('|=' === $operator) $matched = $value === $id || str_starts_with($id, $value . '-');
            else $matched = $value === $id;
            if ($matched) return true;
        }
        return false;
    }
}
