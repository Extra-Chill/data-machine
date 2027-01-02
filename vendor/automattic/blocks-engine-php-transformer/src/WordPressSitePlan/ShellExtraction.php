<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\RenderEquivalentMarkup;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Support\StepTimer;

/**
 * Selects shared header/footer parts and removes their source occurrences.
 *
 * Candidates are identified once against the block tree (comment-token
 * ancestry, not a serialized-string search), and that same structural
 * position is threaded through to removal. A byte-identical fragment
 * appearing more than once in a page's canonical markup therefore no
 * longer manufactures false ambiguity: the candidate already knows where
 * it lives. When no structural position is available (a declared
 * top-level shell artifact carries only markup, not an offset), removal
 * falls back to the previous string-search behavior, preserving output
 * for the existing corpus.
 */
final class ShellExtraction
{
    /** @var array<string,array{position:array<string,mixed>,occurrence:mixed}> Source-markup anchors of bindings re-anchored while shells leave routes, by their current anchor. */
    private array $reanchoredOrigins = array();
    private readonly ShellRuntimeBindings $bindings;
    public readonly ShellCandidateDiscovery $discovery;
    public readonly RouteShellVariants $routeVariants;

    public function __construct(private readonly RouteLinks $links, private readonly ?DesignSystem $designSystem = null)
    {
        $this->bindings = new ShellRuntimeBindings();
        $this->discovery = new ShellCandidateDiscovery($links, $this->bindings);
        $this->routeVariants = new RouteShellVariants($links, $this->discovery, $this->bindings);
    }

    /**
     * Isolated artifacts prove equal source landmarks across routes. Responsive
     * variants retain page-compiled presentation inside their device shells;
     * isolated identity must not replace selector-derived classes on those boxes.
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $artifacts
     * @return array<int,array<string,mixed>>
     */
    public function withSourceSharedShellIdentity(array $pages, array $artifacts, array $runtimeDeclarations = array(), array $runtimeEntityRecords = array()): array
    {
        $this->bindings->resolveManifestEntities($runtimeDeclarations, $runtimeEntityRecords);
        $pages = $this->withSharedMenuEvidence($pages, $artifacts, $runtimeDeclarations);
        $identities = array();
        foreach ($pages as $page) foreach ($page['shell_candidates'] ?? array() as $candidate) {
            $identities[$candidate['area']][$candidate['identity_markup'] ?? $candidate['markup']] = true;
        }
        // Equality may ignore sampled capture evidence. Emit the contextual
        // copy that actually observed it, rather than the entry route's resting
        // copy or the isolated compilation's incomplete selector context.
        $presentations = array();
        foreach ($pages as $page) {
            $variants = array();
            foreach ($page['shell_candidates'] ?? array() as $candidate) {
                $area = $candidate['area'];
                $variant = ($variants[$area] ?? 0) + 1;
                $variants[$area] = $variant;
                $artifact = self::sourceSharedShellArtifact($artifacts, $page, $area, $variant, $candidate['markup']);
                if (null === $artifact) continue;
                $key = $artifact['canonical_block_markup'];
                $markup = $candidate['markup'];
                $score = ($page['source_path'] === ($artifact['placement']['evidence_source_path'] ?? null)) ? 1 : 0;
                if (!isset($presentations[$key]) || $score > $presentations[$key]['score']) {
                    $presentations[$key] = array('markup' => $markup, 'score' => $score);
                }
            }
        }
        // A route outside every isolated group (its landmark styles arrive in
        // another stylesheet) still compiles the same shell as the members
        // whose route-compiled identity it shares. It adopts that group's
        // identity, so re-identifying members cannot split them from it.
        $variantIdentities = array(); $sourceRows = array(); $adoptable = array();
        foreach ($pages as $page) {
            $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($page['canonical_block_markup']);
            foreach (array('header', 'footer') as $area) {
                $sourceRows[$page['source_path']][$area] = $this->discovery->nestedLandmarkCandidates($index, '', $area);
                foreach ($sourceRows[$page['source_path']][$area] as $position => $row) {
                    $variantIdentities[$area][$position + 1][$row['identity_markup']] = true;
                    $artifact = null === ShellCandidateDiscovery::responsiveVariantClass($row) ? null : self::sourceSharedShellArtifact($artifacts, $page, $area, $position + 1, $row['markup']);
                    if (null !== $artifact) $adoptable['variant'][$area][$position + 1][$row['identity_markup']][(string) $artifact['source_path']] = $artifact;
                }
            }
            $variants = array();
            foreach ($page['shell_candidates'] ?? array() as $candidate) {
                $variant = ($variants[$candidate['area']] ?? 0) + 1;
                $variants[$candidate['area']] = $variant;
                if (null !== ShellCandidateDiscovery::responsiveVariantClass($candidate) || !empty($candidate['device_document_bundle'])) continue;
                $artifact = self::sourceSharedShellArtifact($artifacts, $page, $candidate['area'], $variant, $candidate['markup']);
                if (null !== $artifact) $adoptable['primary'][$candidate['area']][$variant][$candidate['identity_markup'] ?? $candidate['markup']][(string) $artifact['source_path']] = $artifact;
            }
        }
        $rested = RouteShellVariants::withRouteCurrentLinksAtRest($pages);
        $joined = self::joinedSourceGroups($artifacts, $pages, $rested);
        $restedRows = null;
        foreach ($pages as $pageIndex => &$page) {
            // Record identities against the original variant rows: primary-shell
            // removal can change offsets and authored positions before absorption.
            $page['_source_shared_variant_identities'] = array();
            foreach (array('header', 'footer') as $area) {
                $variant = 0;
                foreach ($sourceRows[$page['source_path']][$area] as $row) {
                    ++$variant;
                    $class = ShellCandidateDiscovery::responsiveVariantClass($row);
                    if (null === $class || !empty($row['capture_scope_edge']) || count($variantIdentities[$area][$variant]) < 2) continue;
                    $artifact = self::sourceSharedShellArtifact($artifacts, $page, $area, $variant, $row['markup']) ?? self::adoptedSourceSharedShellArtifact($artifacts, $adoptable['variant'] ?? array(), $page, $area, $variant, $row['identity_markup']);
                    $shown = $row['markup'];
                    if (null === $artifact && isset($adoptable['variant'][$area][$variant])) {
                        // The route's own menu item can wear an authored
                        // current class that only its peers' copies reveal:
                        // the shell equals the members' at rest, not as captured.
                        $restedRows ??= self::sourceRowsAtRest($pages, $sourceRows);
                        $atRest = $restedRows[$page['source_path']][$area][$variant - 1];
                        $artifact = self::adoptedSourceSharedShellArtifact($artifacts, $adoptable['variant'], $page, $area, $variant, $atRest['identity_markup']);
                        $shown = $atRest['rest_markup'] ?? $atRest['markup'];
                    }
                    if (null === $artifact) continue;
                    // Source rows count every landmark, compiled rows only those
                    // that kept content: an empty `<footer></footer>` leaves no
                    // block, so the same position can name another copy. Either
                    // copy may be the empty one, so the text must match both ways.
                    $rowRuns = RouteShellVariants::textRuns($row['markup']);
                    $artifactRuns = RouteShellVariants::textRuns((string) $artifact['canonical_block_markup']);
                    if (array() !== array_diff($rowRuns, $artifactRuns) || array() !== array_diff($artifactRuns, $rowRuns)) continue;
                    $bindings = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, array($row));
                    if ($bindings['blocked']) continue;
                    $identity = array('identity_markup' => ChromeIdentity::markup($artifact['canonical_block_markup']));
                    // The isolated artifact proves identity, not presentation:
                    // its stylesheet context can differ from the page's and
                    // omit selector-derived attribute classes. Emit the
                    // compiled page landmark under its original device shell.
                    // A runtime-bound landmark keeps the exact compiled payload
                    // its bindings address, for the hoister; source equality
                    // still proves it is one shell across routes whose own
                    // stylesheets resolve the landmark box differently.
                    if (array() === $bindings['refs']) $identity['template_part_markup'] = ShellCandidateDiscovery::landmarkPartMarkup(RestingNavigation::markup($shown), $area);
                    // A device copy's candidate is identified without the marks
                    // the capture adds to that copy; its source row keeps them.
                    foreach (array($row['identity_markup'], ShellCandidateDiscovery::deviceCopyIdentity($row['markup'])) as $key) {
                        $page['_source_shared_variant_identities'][$area][$class][$key] = $identity;
                    }
                }
            }
            if (!is_array($page['shell_candidates'] ?? null)) continue;
            $areaVariants = array();
            foreach ($page['shell_candidates'] as $candidateIndex => &$candidate) {
                $variant = ($areaVariants[$candidate['area']] ?? 0) + 1;
                $areaVariants[$candidate['area']] = $variant;
                // Keep viewport-owned presentation and anchors on the primary
                // candidate; absorption emits the canonical variant separately.
                if (null !== ShellCandidateDiscovery::responsiveVariantClass($candidate)) {
                    $candidate = self::withVariantSourceIdentity($candidate, $page['_source_shared_variant_identities'][$candidate['area']] ?? array());
                    continue;
                }
                if (!empty($candidate['device_document_bundle'])) continue;
                // Already-equivalent compiled shells keep their existing
                // context-sensitive support assets and presentation intact.
                if (count($identities[$candidate['area']]) < 2) continue;
                // Runtime-bound source blocks must retain the exact compiled
                // payload their bindings address; the hoister owns those shells.
                // Source equality still proves their identity: route-compiled
                // copies of one source header differ in presentation context,
                // and would otherwise split one shell into route variants.
                $bound = false;
                if (isset($candidate['offset'], $candidate['length'])) {
                    $bindings = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, array($candidate));
                    if ($bindings['blocked']) continue;
                    $bound = array() !== $bindings['refs'];
                }
                $atRest = $rested[$pageIndex]['shell_candidates'][$candidateIndex];
                $own = self::sourceSharedShellArtifact($artifacts, $page, $candidate['area'], $variant, $candidate['markup']);
                $group = null === $own ? $joined['identities'][$candidate['area']][$variant][$atRest['identity_markup'] ?? $atRest['markup']] ?? null : $joined['groups'][(string) $own['source_path']] ?? null;
                if (null !== $group && self::coversText($group['artifact'], $candidate)) {
                    $candidate['identity_markup'] = ChromeIdentity::markup((string) $group['artifact']['canonical_block_markup']);
                    if (!$bound) $candidate['template_part_markup'] = ShellCandidateDiscovery::landmarkPartMarkup(RestingNavigation::markup($group['presentation'] ?? $atRest['rest_markup'] ?? $atRest['markup']), $candidate['area']);
                    continue;
                }
                $artifact = $own ?? self::adoptedSourceSharedShellArtifact($artifacts, $adoptable['primary'] ?? array(), $page, $candidate['area'], $variant, $candidate['identity_markup'] ?? $candidate['markup']);
                $shown = $candidate['markup'];
                if (null === $artifact) {
                    // As for a device copy above: equal to the members at rest.
                    $artifact = self::adoptedSourceSharedShellArtifact($artifacts, $adoptable['primary'] ?? array(), $page, $candidate['area'], $variant, $atRest['identity_markup'] ?? $atRest['markup']);
                    $shown = $atRest['rest_markup'] ?? $atRest['markup'];
                }
                if (null === $artifact) continue;
                $markup = (string) $artifact['canonical_block_markup'];
                // Area and position match an artifact to a candidate, not its
                // extent: chrome detected around the landmark (an off-canvas
                // drawer) is absent from a landmark-only artifact.
                if (!self::coversText($artifact, $candidate)) continue;
                $candidate['identity_markup'] = ChromeIdentity::markup($markup);
                if ($bound) continue;
                // Source equality proves ownership, not presentation: isolated
                // compilation lacks the route's complete selector context.
                $presentation = ($presentations[$markup]['score'] ?? 0) > 0 ? $presentations[$markup]['markup'] : $shown;
                $candidate['template_part_markup'] = ShellCandidateDiscovery::landmarkPartMarkup(RestingNavigation::markup($presentation), $candidate['area']);
            }
            unset($candidate);
        }
        unset($page);
        return $pages;
    }

    /**
     * Every route's landmark rows with their route-current links at rest.
     *
     * @param array<int,array<string,mixed>> $pages @param array<string,array<string,list<array<string,mixed>>>> $sourceRows
     * @return array<string,array<string,list<array<string,mixed>>>>
     */
    private static function sourceRowsAtRest(array $pages, array $sourceRows): array
    {
        // The caller iterates its pages by reference, so a copied row can still
        // be the caller's own: each page is rebuilt, never written to.
        $rowPages = array();
        foreach ($pages as $page) {
            $candidates = array();
            foreach ($sourceRows[$page['source_path']] as $area => $rows) foreach ($rows as $row) {
                $candidates[] = array('template_part_markup' => ShellCandidateDiscovery::landmarkPartMarkup(RestingNavigation::markup($row['markup']), $area)) + $row;
            }
            $rowPages[] = array('shell_candidates' => $candidates) + $page;
        }
        $rested = array();
        foreach (RouteShellVariants::withRouteCurrentLinksAtRest($rowPages) as $page) {
            foreach ($page['shell_candidates'] as $row) $rested[$page['source_path']][$row['area']][] = $row;
        }
        return $rested;
    }

    /**
     * The capture opens a menu on some routes only, but the toggle and panel
     * are the site's: routes with the same header at rest take the copy
     * compiled on the route that opened it, before any pass compares them.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $artifacts @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array<int,array<string,mixed>>
     */
    private function withSharedMenuEvidence(array $pages, array $artifacts, array $runtimeDeclarations): array
    {
        $byPath = array_flip(array_map('strval', array_column($pages, 'source_path')));
        foreach ($artifacts as $artifact) {
            $placement = $artifact['placement'] ?? array();
            $donor = $pages[$byPath[$placement['evidence_source_path'] ?? ''] ?? -1] ?? null;
            if (null === $donor || empty($placement['resting_source_paths'])) continue;
            $area = (string) $artifact['area'];
            $opened = $this->soleShellCandidate($donor, $area);
            if (null === $opened || array() !== $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $donor, array($opened))['refs']) continue;
            // Source markup equality misses a route that differs only in what an
            // earlier pass made equal, such as the link to its own translation.
            // Its compiled shell equals a resting member's, so it joins them.
            $paths = array_fill_keys(array_map('strval', $placement['resting_source_paths']), true);
            $restingIdentities = array();
            foreach (array_keys($paths) as $path) {
                $resting = isset($byPath[$path]) ? $this->soleShellCandidate($pages[$byPath[$path]], $area) : null;
                if (null !== $resting) $restingIdentities[$resting['identity_markup'] ?? $resting['markup']] = true;
            }
            foreach ($byPath as $path => $index) {
                $resting = $this->soleShellCandidate($pages[$index], $area);
                if (null === $resting || (!isset($paths[$path]) && !isset($restingIdentities[$resting['identity_markup'] ?? $resting['markup']]))) continue;
                $bindings = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $pages[$index], array($resting));
                if ($bindings['blocked'] || array() !== $bindings['refs']) continue;
                $markup = substr_replace($pages[$index]['canonical_block_markup'], $opened['markup'], $resting['offset'], $resting['length']);
                $candidates = self::withShiftedCandidateOffsets($pages[$index]['shell_candidates'], array(array('end' => $resting['offset'] + $resting['length'], 'delta' => $opened['length'] - $resting['length'])));
                foreach ($candidates as &$candidate) {
                    if ($area === $candidate['area']) $candidate = array_merge($candidate, array_intersect_key($opened, array_flip(array('markup', 'identity_markup', 'template_part_markup', 'length'))));
                }
                unset($candidate);
                $pages[$index] = array_merge($pages[$index], array('canonical_block_markup' => $markup, 'content_hash' => WordPressSitePlan::contentHash($markup), 'shell_candidates' => $candidates));
            }
        }
        return $pages;
    }

    /**
     * The page's one shell of an area, at its current range. A later pass can
     * change the page and the candidate together and leave the recorded range
     * behind, so the range is read from the page again.
     *
     * @param array<string,mixed> $page
     * @return array<string,mixed>|null
     */
    private function soleShellCandidate(array $page, string $area): ?array
    {
        $rows = array_values(array_filter($page['shell_candidates'] ?? array(), static fn(array $candidate): bool => $area === $candidate['area']));
        if (1 !== count($rows) || !isset($rows[0]['offset'], $rows[0]['length']) || isset($rows[0]['legacy_content_markup']) || array() !== ($rows[0]['additional_ranges'] ?? array())) return null;
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($page['canonical_block_markup']);
        $range = $this->discovery->topLevelShellRange($index, $area, $rows[0]['markup'], $rows[0]['offset']);
        if (null === $range || $rows[0]['markup'] !== substr($index->markup, $range['offset'], $range['length'])) return null;
        return array_merge($rows[0], $range);
    }

    /**
     * The isolated group that compiled this page's landmark at one position.
     * The two sides count positions apart: source landmarks include copies the
     * page's own rows leave out, so one position can name the phone copy on one
     * side and the desktop copy on the other. Both hold the same menu text, so
     * the capture's device ids must agree as well.
     *
     * @param array<int,array<string,mixed>> $artifacts @param array<string,mixed> $page
     * @return array<string,mixed>|null
     */
    private static function sourceSharedShellArtifact(array $artifacts, array $page, string $area, int $variant, string $markup): ?array
    {
        $matches = array_values(array_filter($artifacts, static fn(array $artifact): bool =>
            ($artifact['area'] ?? null) === $area
            && ($artifact['placement']['variant'] ?? 1) === $variant
            && !empty($artifact['placement']['equal_source_identity'])
            && in_array($page['source_path'], $artifact['placement']['source_paths'] ?? array(), true)
        ));
        // Membership and authored position must identify exactly one group.
        return 1 === count($matches) && ShellCandidateDiscovery::deviceCopies($markup) === ShellCandidateDiscovery::deviceCopies((string) $matches[0]['canonical_block_markup']) ? $matches[0] : null;
    }

    /**
     * Whether an isolated artifact holds all of a candidate's text.
     *
     * @param array<string,mixed> $artifact @param array<string,mixed> $candidate
     */
    private static function coversText(array $artifact, array $candidate): bool
    {
        return array() === array_diff(RouteShellVariants::textRuns($candidate['markup']), RouteShellVariants::textRuns((string) $artifact['canonical_block_markup']));
    }

    /**
     * The isolated groups that hold one shell. The section of the current item
     * can split one source shell into several groups. A group holds the shell a
     * member compiles as captured, or the one all its members compile at rest:
     * a single route can rest on a look only a different header shows.
     *
     * @param array<int,array<string,mixed>> $artifacts @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $rested
     * @return array{groups:array<string,array<string,mixed>>,identities:array<string,array<int,array<string,array<string,mixed>>>>}
     */
    private static function joinedSourceGroups(array $artifacts, array $pages, array $rested): array
    {
        $rows = array(); $members = array();
        foreach ($rested as $pageIndex => $page) {
            $variants = array();
            foreach ($page['shell_candidates'] ?? array() as $candidateIndex => $candidate) {
                $area = $candidate['area'];
                $variant = $variants[$area] = ($variants[$area] ?? 0) + 1;
                if (null !== ShellCandidateDiscovery::responsiveVariantClass($candidate) || !empty($candidate['device_document_bundle'])) continue;
                $artifact = self::sourceSharedShellArtifact($artifacts, $page, $area, $variant, $candidate['markup']);
                if (null === $artifact || !self::coversText($artifact, $candidate)) continue;
                $path = (string) $artifact['source_path'];
                $rows[$path]['artifact'] = $artifact;
                if ($page['source_path'] === ($artifact['placement']['evidence_source_path'] ?? null)) $rows[$path]['presentation'] = $candidate['rest_markup'] ?? $candidate['markup'];
                $identity = $candidate['identity_markup'] ?? $candidate['markup'];
                $captured = $pages[$pageIndex]['shell_candidates'][$candidateIndex];
                $members[$area][$variant][$path][$identity] = ($members[$area][$variant][$path][$identity] ?? false) || $identity === ($captured['identity_markup'] ?? $captured['markup']);
            }
        }
        $joined = array('groups' => array(), 'identities' => array());
        foreach ($members as $area => $variants) foreach ($variants as $variant => $groups) {
            $root = array_combine(array_keys($groups), array_keys($groups)); $holders = array();
            foreach ($groups as $path => $identities) foreach ($identities as $identity => $captured) {
                if (!$captured && count($identities) > 1) continue;
                $first = $root[$holders[$identity] ??= $path];
                $from = $root[$path];
                foreach ($root as $other => $target) if ($target === $from) $root[$other] = $first;
            }
            $sizes = array_count_values($root);
            foreach ($root as $path => $first) if ($sizes[$first] > 1) $joined['groups'][$path] = $rows[$first];
            foreach ($holders as $identity => $path) if (isset($joined['groups'][$path])) $joined['identities'][$area][$variant][$identity] = $joined['groups'][$path];
        }
        return $joined;
    }

    /**
     * The one isolated group whose members compile this route's shell
     * identity, for a route that belongs to no group at this position.
     *
     * @param array<int,array<string,mixed>> $artifacts @param array<string,array<int,array<string,array<string,array<string,mixed>>>>> $adoptable @param array<string,mixed> $page
     * @return array<string,mixed>|null
     */
    private static function adoptedSourceSharedShellArtifact(array $artifacts, array $adoptable, array $page, string $area, int $variant, string $identity): ?array
    {
        foreach ($artifacts as $artifact) {
            if (($artifact['area'] ?? null) === $area && ($artifact['placement']['variant'] ?? 1) === $variant && in_array($page['source_path'], $artifact['placement']['source_paths'] ?? array(), true)) return null;
        }
        $groups = $adoptable[$area][$variant][$identity] ?? array();
        return 1 === count($groups) ? current($groups) : null;
    }

    /** Preserve page ranges/markup while comparing proven source identities. */
    private static function withVariantSourceIdentity(array $row, array $identities): array
    {
        $class = ShellCandidateDiscovery::responsiveVariantClass($row);
        $identity = $identities[$class ?? ''][$row['identity_markup']] ?? null;
        if (is_array($identity)) $row = array_replace($row, $identity);
        return $row;
    }

    /**
     * Move repeated siblings with a hoisted footer, not with post content.
     * Evidence comes from the original block-tree siblings in every contributing
     * route and document scope. Varying siblings or non-equivalent runtime
     * entities stay per-page; equivalent bindings move with their chrome.
     * Siblings after the footer move by position; siblings before it move only
     * as the unbroken run that ends at the footer, so the run stops at the
     * first varying sibling or the main landmark. When every route the part
     * serves is one page at several addresses, nothing varies: the repetition
     * says nothing about chrome, and the run would be the page's own content.
     *
     * @return array{pages:array,parts:array,runtime_declarations:array}
     */
    public function withSharedFooterAdjacentChrome(array $originals, array $pages, array $parts, array $declarations, array $records = array(), array $assets = array(), ?StepTimer $timer = null): array
    {
        $this->bindings->resolveManifestEntities($declarations, $records);
        // Every footer tail of every source compares its markers against the
        // same stylesheets: index their marker arms once, not per comparison.
        $markerArms = array('assets' => array());
        $footers = array_filter($parts, static fn (array $part): bool => 'footer' === ($part['area'] ?? null) && in_array($part['placement']['kind'] ?? null, array('shared_shell', 'inline_shared_shell'), true));
        $done = 0;
        $total = count($footers);
        if ($total > 0) $timer?->progress('compose.site_plan.shell_extraction.footer_parts', 0, $total);
        foreach ($footers as $partIndex => $part) {
            // An inline shell names the routes it serves in its placement.
            $sources = 'inline_shared_shell' === $part['placement']['kind'] ? array_values((array) ($part['placement']['source_paths'] ?? array())) : array_keys($part['provenance']['sources'] ?? array());
            $evidence = array();
            $leadingIsChrome = self::holdsDistinctPages($pages, $sources);
            foreach ($originals as $original) {
                if (!in_array($original['source_path'], $sources, true)) continue;
                $markup = $original['canonical_block_markup'];
                $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
                $nodes = ShellCandidateDiscovery::blockNodes($index);
                foreach ($this->discovery->nestedLandmarkCandidates($index, '', 'footer', false) as $row) {
                    $scope = ShellCandidateDiscovery::responsiveVariantClass($row) ?? '';
                    foreach ($nodes as $id => $node) {
                        if ($node['offset'] !== $row['offset'] || $node['end'] !== $row['offset'] + $row['length']) continue;
                        $siblings = null === $node['parent'] ? ShellCandidateDiscovery::topLevelNodeIds($nodes) : $nodes[$node['parent']]['children'];
                        $position = (int) array_search($id, $siblings, true);
                        // Leading siblings are read nearest first. Inside the main
                        // landmark they are the page's own content.
                        $adjacent = array('leading' => !$leadingIsChrome || self::withinMainLandmark($nodes, $id, $markup) ? array() : array_reverse(array_slice($siblings, 0, $position)), 'trailing' => array_slice($siblings, $position + 1));
                        foreach ($adjacent as $side => $sideIds) foreach ($sideIds as $sidePosition => $tailId) {
                            $tail = $nodes[$tailId];
                            $range = array('offset' => $tail['offset'], 'length' => $tail['end'] - $tail['offset']);
                            $content = substr($markup, $range['offset'], $range['length']);
                            if ('leading' === $side && ShellCandidateDiscovery::containsMainLandmark($content)) break;
                            $bindings = $this->bindings->runtimeBindingsInRanges($declarations, $original, array($range));
                            if ($bindings['blocked']) continue;
                            $identity = ChromeIdentity::document($content, $markup);
                            $identity = ShellCandidateDiscovery::engineMarkerChromeIdentity($identity, $original['source_path'], $assets, $markerArms, substr_replace($markup, '<!--engine-chrome-start-->' . $content . '<!--engine-chrome-end-->', $range['offset'], $range['length']));
                            $evidence[$scope][$side][$sidePosition][$identity][$original['source_path']] = array('content' => $content, 'refs' => $bindings['refs']);
                        }
                    }
                }
            }
            $partMarkup = $part['canonical_block_markup'];
            $insertions = array();
            $pendingBindings = array();
            foreach ($this->discovery->nestedLandmarkCandidates(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($partMarkup), '', 'footer', false) as $row) {
                $scope = ShellCandidateDiscovery::responsiveVariantClass($row) ?? '';
                $leading = '';
                $positions = $evidence[$scope]['leading'] ?? array();
                for ($sidePosition = 0; isset($positions[$sidePosition]); ++$sidePosition) {
                    $moved = $this->movedFooterSibling($positions[$sidePosition], $sources, $scope, $pages, $originals, $declarations);
                    if (null === $moved) break;
                    $pendingBindings[] = $moved['binding'];
                    $leading = $moved['content'] . $leading;
                }
                $trailing = '';
                foreach ($evidence[$scope]['trailing'] ?? array() as $identities) {
                    $moved = $this->movedFooterSibling($identities, $sources, $scope, $pages, $originals, $declarations);
                    if (null === $moved) continue;
                    $pendingBindings[] = $moved['binding'];
                    $trailing .= $moved['content'];
                }
                if ('' !== $leading) $insertions[$row['offset']] = $leading;
                if ('' !== $trailing) $insertions[$row['offset'] + $row['length']] = $trailing;
            }
            krsort($insertions, SORT_NUMERIC);
            foreach ($insertions as $offset => $content) $partMarkup = substr_replace($partMarkup, $content, $offset, 0);
            $combined = array('keep' => array(), 'drop' => array());
            foreach ($pendingBindings as [$originalIndexes, $bindingRefs, $first]) {
                $first['template_part_markup'] = $partMarkup;
                $hoist = $this->bindings->sharedShellBindingHoist($declarations, $originals, $originalIndexes, $bindingRefs, $first, 'footer');
                if (null === $hoist) throw new \LogicException('Trailing chrome binding lost its part anchor.');
                $combined['keep'] = array_merge($combined['keep'], $hoist['keep']);
                $combined['drop'] = array_merge($combined['drop'], $hoist['drop']);
            }
            $declarations = ShellRuntimeBindings::applySharedShellBindingHoist($declarations, $combined, $part['source_path']);
            $parts[$partIndex]['canonical_block_markup'] = $partMarkup;
            $parts[$partIndex]['content_hash'] = WordPressSitePlan::contentHash($partMarkup);
            $timer?->progress('compose.site_plan.shell_extraction.footer_parts', ++$done, $total);
        }
        return array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $declarations);
    }

    /**
     * Whether the sources hold at least two different pages once their shells left.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param list<string> $sources
     */
    private static function holdsDistinctPages(array $pages, array $sources): bool
    {
        $first = null;
        foreach ($pages as $page) {
            if (!in_array($page['source_path'], $sources, true)) continue;
            $identity = ChromeIdentity::document($page['canonical_block_markup']);
            $first ??= $identity;
            if ($identity !== $first) return true;
        }
        return false;
    }

    /**
     * Whether one of the node's ancestor blocks is the main landmark. Only each
     * ancestor's own markup before its first child is read.
     *
     * @param array<int,array<string,mixed>> $nodes
     */
    private static function withinMainLandmark(array $nodes, int $id, string $markup): bool
    {
        for ($parent = $nodes[$id]['parent']; null !== $parent; $parent = $nodes[$parent]['parent']) {
            $node = $nodes[$parent];
            $head = substr($markup, $node['offset'], ($nodes[$node['children'][0] ?? -1]['offset'] ?? $node['end']) - $node['offset']);
            if (ShellCandidateDiscovery::containsMainLandmark($head)) return true;
        }
        return false;
    }

    /**
     * Remove one footer sibling from every contributing page when all of them
     * hold the same copy once, beside a footer that already left the page, and
     * its runtime bindings can follow the part. Pages stay untouched otherwise.
     *
     * @param array<string,array<string,array{content:string,refs:array}>> $identities
     * @param list<string> $sources
     * @return array{content:string,binding:array}|null
     */
    private function movedFooterSibling(array $identities, array $sources, string $scope, array &$pages, array $originals, array $declarations): ?array
    {
        if (1 !== count($identities)) return null;
        $contents = reset($identities);
        if (count($contents) !== count($sources) || count($sources) < 2) return null;
        // Validate all removals before moving any occurrence. Ambiguous
        // copies or a retained footer cannot prove ownership.
        $removals = array();
        foreach ($pages as $index => $page) {
            $content = $contents[$page['source_path']]['content'] ?? null;
            if (null === $content) continue;
            $current = $page['canonical_block_markup'];
            $matches = array();
            $currentIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($current);
            $currentNodes = ShellCandidateDiscovery::blockNodes($currentIndex);
            foreach ($currentNodes as $node) {
                if ($content !== substr($current, $node['offset'], $node['end'] - $node['offset'])) continue;
                $classes = '';
                for ($parent = $node['parent']; null !== $parent; $parent = $currentNodes[$parent]['parent']) {
                    $ancestor = $currentNodes[$parent];
                    $openingEnd = $currentNodes[$ancestor['children'][0]]['offset'];
                    $classes .= substr($current, $ancestor['offset'], $openingEnd - $ancestor['offset']);
                }
                if ('' !== $scope && !str_contains($classes, $scope)) continue;
                $matches[] = $node['offset'];
            }
            if (1 !== count($matches)) continue;
            $retained = false;
            foreach ($this->discovery->nestedLandmarkCandidates($currentIndex, '', 'footer', false) as $remaining) {
                if ((ShellCandidateDiscovery::responsiveVariantClass($remaining) ?? '') === $scope) $retained = true;
            }
            if (!$retained) $removals[$index] = array('offset' => $matches[0], 'content' => $content);
        }
        if (count($removals) !== count($sources)) return null;
        $bindingRefs = array();
        $originalIndexes = array();
        foreach ($originals as $originalIndex => $original) {
            if (!isset($contents[$original['source_path']])) continue;
            $originalIndexes[] = $originalIndex;
            $bindingRefs[$originalIndex] = $contents[$original['source_path']]['refs'];
        }
        $firstSource = (string) array_key_first($contents);
        $first = array('source_path' => $firstSource, 'template_part_markup' => $contents[$firstSource]['content']);
        if (null === $this->bindings->sharedShellBindingHoist($declarations, $originals, $originalIndexes, $bindingRefs, $first, 'footer')) return null;
        foreach ($removals as $index => $removal) {
            $pages[$index]['canonical_block_markup'] = substr_replace($pages[$index]['canonical_block_markup'], '', $removal['offset'], strlen($removal['content']));
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($pages[$index]['canonical_block_markup']);
        }
        return array('content' => $contents[$firstSource]['content'], 'binding' => array($originalIndexes, $bindingRefs, $first));
    }

    /**
     * Bind producer-owned parts to equivalent landmarks at their authored
     * positions, including repeated device documents. A conflicting part stays
     * unbound and continues to reserve its slug; runtime anchors stay page-owned.
     *
     * @return array{pages:array,parts:array}
     */
    public function bindExplicitParts(array $pages, array $parts, array $declarations, array $records = array()): array
    {
        $this->bindings->resolveManifestEntities($declarations, $records);
        foreach ($parts as &$part) {
            $area = $part['area'] ?? '';
            if ('unbound' !== ($part['placement']['kind'] ?? null) || !in_array($area, array('header', 'footer'), true)) continue;
            $identity = ChromeIdentity::markup(ShellCandidateDiscovery::landmarkPartMarkup($part['canonical_block_markup'], $area));
            $sources = array();
            foreach ($pages as &$page) {
                if (!empty($page['synthetic'])) continue;
                $rows = $this->discovery->nestedLandmarkCandidates(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($page['canonical_block_markup']), $page['source_path'], $area, false);
                if (array() === $rows) continue;
                foreach ($rows as $row) {
                    if ($identity !== ChromeIdentity::markup($row['markup'])) continue 2;
                    $bindings = $this->bindings->runtimeBindingsInRanges($declarations, $page, array($row));
                    if ($bindings['blocked'] || array() !== $bindings['refs']) continue 2;
                }
                usort($rows, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
                $markup = $page['canonical_block_markup'];
                $reference = '<!-- wp:template-part {"slug":"' . $part['slug'] . '","area":"' . $area . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
                foreach ($rows as $row) $markup = substr_replace($markup, $reference, $row['offset'], $row['length']);
                $page['canonical_block_markup'] = $markup;
                $page['content_hash'] = WordPressSitePlan::contentHash($markup);
                $sources[] = $page['source_path'];
            }
            unset($page);
            if (array() !== $sources) {
                $part['placement'] = array('kind' => 'inline_shared_shell', 'source_path' => $part['source_path'], 'source_paths' => $sources);
                $part['tag_name'] = 'div';
            }
        }
        unset($part);
        return array('pages' => $pages, 'parts' => $parts);
    }

    /**
     * Restores each page's semantic shell candidates before binding positions
     * are derived. Extracted parts contain only their inner markup; the page
     * owns the landmark wrapper until extraction is accepted.
     *
     * @param array<int,array<string,mixed>> $pages
     * @return array<int,array<string,mixed>>
     */
    public function withRestoredCandidates(array $pages): array
    {
        foreach ($pages as &$page) {
            foreach ($page['shell_candidates'] ?? array() as $candidate) {
                // A candidate still at its block-tree position needs no restoring.
                if (isset($candidate['offset'], $candidate['markup']) && $candidate['markup'] === substr($page['canonical_block_markup'], $candidate['offset'], strlen($candidate['markup']))) continue;
                // A leading-chrome candidate still owns its original landmark
                // until extraction accepts it; restoring the pruned part loses content.
                $restored = $this->replaceTopLevelShell($page['canonical_block_markup'], (string) ($candidate['area'] ?? ''), (string) ($candidate['shared_leading']['markup'] ?? $candidate['markup'] ?? ''));
                if (null !== $restored) $page['canonical_block_markup'] = $restored;
            }
            $page['content_hash'] = WordPressSitePlan::contentHash($page['canonical_block_markup']);
        }
        unset($page);
        return $pages;
    }

    /**
     * The markup a template renders for a shell part, outside the route's
     * content. A single-copy landmark keeps the device document its rules
     * select through when every route the part serves sits in a document of
     * that device. The copy carries only the scope marker: the device
     * runtime overlays the selected document's body classes onto the first
     * element naming that document, and that element must stay the route's
     * own document, which a part rendered before it would otherwise take.
     *
     * @param array<string,mixed> $candidate @param list<mixed> $members The candidates of every route the part serves.
     */
    private static function detachedPartMarkup(array $candidate, array $members): string
    {
        $markup = (string) $candidate['template_part_markup'];
        $device = static fn(mixed $shell): ?string => is_array($shell) ? (string) ($shell['wrapper']['attributes'][EngineMarker::DEVICE_SCOPE_ATTRIBUTE] ?? $shell['wrapper']['attributes'][CaptureEvidence::DEVICE_DOCUMENT] ?? '') : null;
        $scope = $device($candidate['document_shell'] ?? null);
        if (null === $scope) return $markup;
        foreach ($members as $member) if (!is_array($member) || $device($member['document_shell'] ?? null) !== $scope) return $markup;
        $scopeOnly = static function (mixed $wrap) use ($device): mixed {
            if (!is_array($wrap) || !isset($wrap['wrapper']['attributes'][CaptureEvidence::DEVICE_DOCUMENT])) return $wrap;
            $wrap['wrapper']['attributes'][EngineMarker::DEVICE_SCOPE_ATTRIBUTE] = $device($wrap);
            unset($wrap['wrapper']['attributes'][CaptureEvidence::DEVICE_DOCUMENT]);
            return $wrap;
        };
        $shell = $scopeOnly($candidate['document_shell']);
        if (isset($shell['outer'])) $shell['outer'] = array_map($scopeOnly, (array) $shell['outer']);
        return ShellCandidateDiscovery::variantVisibilityGroup('', $markup, $shell);
    }

    /** @param array<int,array<string,mixed>> $pages @param array<string,true> $reservedSlugs @param array<int,array<string,mixed>> $runtimeDeclarations @param array<int,array<string,mixed>> $assets @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>} */
    public function inlineSharedShells(array $pages, array $reservedSlugs, array $runtimeDeclarations, array $canonicalArtifacts = array(), array $runtimeEntityRecords = array(), array $assets = array()): array
    {
        $this->bindings->resolveManifestEntities($runtimeDeclarations, $runtimeEntityRecords);
        if (count(array_filter($pages, static fn(array $page): bool => empty($page['synthetic']))) < 2) return array('pages' => $pages, 'parts' => array(), 'runtime_declarations' => $runtimeDeclarations, 'diagnostics' => array());
        $stylesheetIds = RouteShellVariants::stylesheetReferencedShellIds($assets, RouteShellVariants::pageSourcePaths($pages));
        $parts = array(); $diagnostics = array();
        foreach (array('header', 'footer') as $area) {
            $applicable = array_filter($pages, static fn(array $page): bool => empty($page['synthetic']));
            $sourcePaths = array_values(array_map(static fn(array $page): string => $page['source_path'], $applicable));
            $areaArtifacts = array_values(array_filter($canonicalArtifacts, static fn(array $artifact): bool => $area === ($artifact['area'] ?? null)));
            usort($areaArtifacts, static fn(array $left, array $right): int => ($left['variant'] ?? 0) <=> ($right['variant'] ?? 0));
            $candidates = array(); $variantCount = null; $rejected = false; $variantBindings = array();
            foreach ($applicable as $index => $page) {
                $rows = $this->discovery->nestedLandmarkCandidates(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($page['canonical_block_markup']), $page['source_path'], $area);
                if (!empty($rows[0]['document_level']) && 1 < count($rows)) { $rejected = true; break; }
                foreach ($rows as $row) if (null !== ShellCandidateDiscovery::responsiveVariantClass($row)) continue 3;
                if (array() === $rows) { $rejected = true; break; }
                $count = self::logicalNestedVariantCount($rows);
                if (null !== $variantCount && $variantCount !== $count) { $rejected = true; break; }
                $variantCount = $count; $candidates[$index] = $rows;
                foreach ($rows as $candidate) {
                    $found = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, array(array('offset' => $candidate['offset'], 'length' => $candidate['length'])));
                    if ($found['blocked']) { $rejected = true; break 2; }
                    if (array() !== $found['refs']) $variantBindings[$candidate['variant']][$index] = $found['refs'];
                }
            }
            if ($rejected || null === $variantCount || 1 === $variantCount) continue;
            $expectedSources = $sourcePaths; sort($expectedSources, SORT_STRING);
            $canonical = count($areaArtifacts) === $variantCount;
            foreach ($areaArtifacts as $artifact) {
                $artifactSources = $artifact['placement']['source_paths'] ?? array();
                if (!is_array($artifactSources)) { $canonical = false; break; }
                sort($artifactSources, SORT_STRING);
                if ($artifactSources !== $expectedSources) { $canonical = false; break; }
            }
            $variants = array();
            for ($variant = 0; $variant < $variantCount; ++$variant) {
                if ($canonical) {
                    $variants[] = (string) ($areaArtifacts[$variant]['content_hash'] ?? '');
                    continue;
                }
                $identities = array(); foreach ($candidates as $rows) $identities[] = $rows[$variant]['identity_markup'];
                $identities = RouteShellVariants::canonicalizeRouteNumberedShellIds($identities, $stylesheetIds);
                if (1 !== count(array_unique($identities))) { $rejected = true; break; }
                $variants[] = $identities[0];
            }
            if ($rejected) continue;
            $slugs = array();
            for ($variant = 0; $variant < $variantCount; ++$variant) {
                $slug = 1 === $variantCount ? $area : $area . '-' . ($variant + 1);
                if (isset($reservedSlugs[$slug])) { $rejected = true; break; }
                $slugs[] = $slug;
            }
            if ($rejected) continue;
            foreach ($candidates as $index => $rows) foreach ($rows as $candidate) {
                if ($candidate['markup'] !== substr($pages[$index]['canonical_block_markup'], $candidate['offset'], $candidate['length'])) { $rejected = true; break 2; }
            }
            if ($rejected) continue;
            // A runtime binding inside a variant moves into that variant's part
            // when every page binds the same entities there, as for a shared shell.
            $partMarkups = array(); $hoists = array();
            foreach ($slugs as $variant => $slug) {
                $first = $candidates[array_key_first($candidates)][$variant];
                $partMarkups[$variant] = ShellCandidateDiscovery::landmarkPartMarkup(RestingNavigation::markup($canonical ? (string) ($areaArtifacts[$variant]['canonical_block_markup'] ?? '') : $first['markup']), $area);
                if (!isset($variantBindings[$variant])) continue;
                $hoists[$slug] = $this->bindings->sharedShellBindingHoist($runtimeDeclarations, $pages, array_keys($candidates), $variantBindings[$variant], array('source_path' => $first['source_path'], 'template_part_markup' => $partMarkups[$variant]), $area);
                if (null === $hoists[$slug]) { $rejected = true; break; }
            }
            if ($rejected) continue;
            foreach ($candidates as $index => $rows) {
                usort($rows, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
                $markup = $pages[$index]['canonical_block_markup'];
                $edits = array();
                foreach ($rows as $candidate) {
                    $variant = $candidate['variant']; $slug = $slugs[$variant];
                    $reference = '<!-- wp:template-part {"slug":"' . $slug . '","area":"' . $area . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
                    $markup = substr($markup, 0, $candidate['offset']) . $reference . substr($markup, $candidate['offset'] + $candidate['length']);
                    $edits[] = array('end' => $candidate['offset'] + $candidate['length'], 'delta' => strlen($reference) - $candidate['length']);
                }
                // Later areas remove their shells by recorded offsets.
                if (is_array($pages[$index]['shell_candidates'] ?? null)) $pages[$index]['shell_candidates'] = self::withShiftedCandidateOffsets($pages[$index]['shell_candidates'], $edits);
                $pages[$index]['canonical_block_markup'] = $markup;
                $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($markup);
            }
            foreach ($slugs as $variant => $slug) {
                $first = $candidates[array_key_first($candidates)][$variant];
                $artifact = $canonical ? $areaArtifacts[$variant] : array();
                $sourcePath = 'wordpress-site-plan/shared/' . $slug;
                $candidateRows = array(); foreach ($candidates as $index => $rows) $candidateRows[$index] = array($rows[$variant]);
                $title = ucfirst($area) . (1 === $variantCount ? '' : ' Variant ' . ($variant + 1));
                $partMarkup = $partMarkups[$variant];
                $parts[] = array('source_path' => $sourcePath . '#' . $area, 'slug' => $slug, 'title' => $title, 'post_type' => 'wp_template_part', 'parent_source_path' => '', 'entrypoint' => false, 'area' => $area, 'tag_name' => 'div', 'placement' => array('kind' => 'inline_shared_shell', 'source_path' => $sourcePath, 'source_paths' => $sourcePaths, 'variant' => $variant + 1), 'canonical_block_markup' => $partMarkup, 'metadata' => array(), 'document_metadata' => array('source_context' => array('source_path' => $sourcePath . '#' . $area, 'kind' => 'template_part'), 'title' => $title, 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => array(), 'links' => array(), 'scripts' => array()), 'provenance' => self::shellProvenance($area, 'extracted', 'inline_responsive_variant', $candidateRows, hash('sha256', $variants[$variant])), 'reconciliation_identity' => WordPressSitePlan::identity('template-part', $sourcePath . '#' . $area, 'parts/' . $slug . '.html'), 'content_hash' => WordPressSitePlan::contentHash($partMarkup));
            }
            if (array() !== $hoists) {
                $drops = array();
                foreach ($hoists as $slug => $hoist) {
                    $runtimeDeclarations = ShellRuntimeBindings::applySharedShellBindingHoist($runtimeDeclarations, array('keep' => $hoist['keep'], 'drop' => array()), 'wordpress-site-plan/shared/' . $slug . '#' . $area);
                    array_push($drops, ...$hoist['drop']);
                }
                $runtimeDeclarations = ShellRuntimeBindings::applySharedShellBindingHoist($runtimeDeclarations, array('keep' => array(), 'drop' => $drops), '');
                foreach ($runtimeDeclarations as &$declaration) unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); unset($declaration);
                $runtimeDeclarations = RuntimeDeclarations::normalizeForComposition($runtimeDeclarations);
            }
            $diagnostics[] = array('code' => 'wordpress_site_plan_shell_inline_extracted', 'severity' => 'info', 'message' => "Extracted nested responsive {$area} variants at their authored page positions.", 'area' => $area, 'variant_count' => $variantCount, 'page_count' => count($applicable), 'source_paths' => $sourcePaths);
        }
        return array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $runtimeDeclarations, 'diagnostics' => $diagnostics);
    }

    /**
     * Move the recorded positions of shell candidates that follow replaced
     * page ranges, so a candidate still addresses its own bytes after an
     * earlier shell was swapped for a shorter template-part reference.
     * Positions inside a replaced range are left as they were.
     *
     * @param array<int,array<string,mixed>> $candidates
     * @param list<array{end:int,delta:int}> $edits
     * @return array<int,array<string,mixed>>
     */
    public static function withShiftedCandidateOffsets(array $candidates, array $edits): array
    {
        $shift = static function (mixed $position) use ($edits): mixed {
            if (!is_int($position)) return $position;
            $moved = $position;
            foreach ($edits as $edit) if ($position >= $edit['end']) $moved += $edit['delta'];
            return $moved;
        };
        foreach ($candidates as &$candidate) {
            if (!is_array($candidate)) continue;
            if (array_key_exists('offset', $candidate)) $candidate['offset'] = $shift($candidate['offset']);
            if (is_array($candidate['additional_ranges'] ?? null)) foreach ($candidate['additional_ranges'] as &$range) if (is_array($range) && array_key_exists('offset', $range)) $range['offset'] = $shift($range['offset']);
            unset($range);
            if (is_array($candidate['shared_leading'] ?? null)) foreach (array('end', 'closing') as $key) if (array_key_exists($key, $candidate['shared_leading'])) $candidate['shared_leading'][$key] = $shift($candidate['shared_leading'][$key]);
        }
        unset($candidate);
        return $candidates;
    }

    /**
     * Byte ranges of a document's blocks that runtime entity bindings anchor on.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param array<string,mixed> $document
     * @return list<array{offset:int,length:int}>
     */
    private function boundBlockRanges(array $declarations, array $document): array
    {
        $markup = (string) ($document['canonical_block_markup'] ?? '');
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
        $ranges = array();
        foreach ($declarations as $declaration) foreach ($this->bindings->entities($declaration) as $entity) foreach (is_array($entity) ? ($entity['bindings'] ?? array()) : array() as $binding) {
            if (($binding['source_path'] ?? null) !== ($document['source_path'] ?? null)) continue;
            $position = $binding['position'] ?? null;
            $search = $binding['search_block_markup'] ?? null;
            if (!is_string($search) || '' === $search) continue;
            if (BindingAnchors::positionMatches($position, $index, $search)) { $ranges[] = array('offset' => $position['offset'], 'length' => $position['length']); continue; }
            // A manifest record keeps the position it was compiled with, which
            // page canonicalization can shift; protect every block it may name.
            for ($offset = strpos($markup, $search); false !== $offset; $offset = strpos($markup, $search, $offset + strlen($search))) $ranges[] = array('offset' => $offset, 'length' => strlen($search));
        }
        return $ranges;
    }

    /**
     * Factor footer copy that is identical across otherwise distinct footer
     * wrappers. The original wrappers stay where they were authored, while one
     * editable template part owns the shared paragraph.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>}
     */
    public function factorSharedFooterContent(array $pages, array $parts, array $runtimeDeclarations = array(), array $runtimeEntityRecords = array()): array
    {
        $this->bindings->resolveManifestEntities($runtimeDeclarations, $runtimeEntityRecords);
        // A block a runtime entity binding anchors on is replaced whole by its
        // provider (a form's labels live inside it), so its copy never moves.
        $bound = array();
        foreach (array('page' => $pages, 'part' => $parts) as $kind => $rows) foreach ($rows as $index => $row) {
            $ranges = $this->boundBlockRanges($runtimeDeclarations, $row);
            if (array() !== $ranges) $bound[$kind . ':' . $index] = $ranges;
        }
        $documents = array(); $pageRegionCounts = array();
        foreach ($pages as $index => $page) {
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            $regions = $this->footerContentRegions($markup, (string) ($page['source_path'] ?? ''));
            $pageRegionCounts[$index] = count($regions);
            foreach ($regions as $regionIndex => $region) $documents[] = array('kind' => 'page', 'index' => $index, 'region_index' => $regionIndex, 'source_path' => (string) ($page['source_path'] ?? ''), 'markup' => $markup, 'region' => $region);
        }
        foreach ($parts as $index => $part) {
            // The footer a lone page keeps for itself is one footer, not a repeated one.
            if ('entry_shell' === ($part['placement']['kind'] ?? null) && !in_array('front-page', $part['placement']['template_slugs'] ?? array(), true)) continue;
            if ('footer' !== ($part['area'] ?? null) || 'inline_shared_shell' === ($part['placement']['kind'] ?? null) || in_array($part['provenance']['reason'] ?? null, array('responsive_variant_partition', 'route_device_bundle'), true)) continue;
            $markup = (string) ($part['canonical_block_markup'] ?? '');
            $regions = $this->footerContentRegions($markup, (string) ($part['source_path'] ?? ''), true);
            if (array() === $regions) continue;
            $sourcePaths = array();
            if ('shared_shell' === ($part['placement']['kind'] ?? null) && is_array($part['provenance']['sources'] ?? null)) {
                $excluded = array_fill_keys($part['placement']['excluded_template_slugs'] ?? array(), true);
                foreach ($pages as $page) {
                    if (!empty($page['synthetic']) || !isset($part['provenance']['sources'][$page['source_path'] ?? ''])) continue;
                    if (!empty($page['entrypoint'])) $selected = in_array('front-page', $part['placement']['template_slugs'] ?? array(), true);
                    elseif ('page' !== ($page['post_type'] ?? null)) $selected = in_array('single', $part['placement']['template_slugs'] ?? array(), true) && !isset($excluded[TemplateSlugs::forPage($page)]);
                    else $selected = in_array('page', $part['placement']['template_slugs'] ?? array(), true) && !isset($excluded[TemplateSlugs::forPage($page)]);
                    if ($selected) $sourcePaths[] = (string) $page['source_path'];
                }
            }
            if (array() === $sourcePaths) $sourcePaths[] = (string) ($part['source_path'] ?? '');
            foreach ($sourcePaths as $sourcePath) foreach ($regions as $regionIndex => $region) $documents[] = array('kind' => 'part', 'index' => $index, 'region_index' => $regionIndex, 'source_path' => $sourcePath, 'markup' => $markup, 'region' => $region);
        }
        if (2 > count($documents)) return array('pages' => $pages, 'parts' => $parts, 'diagnostics' => array());

        $clusters = array();
        foreach ($documents as $documentIndex => $document) {
            $regionMarkup = substr($document['markup'], $document['region']['offset'], $document['region']['length']);
            foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($regionMarkup))->ranges() as $range) {
                $block = substr($regionMarkup, $range['offset'], $range['length']);
                if (!preg_match('/^<!--\s*wp:paragraph\b/', ltrim($block))) continue;
                $absolute = $document['region']['offset'] + $range['offset'];
                foreach ($bound[$document['kind'] . ':' . $document['index']] ?? array() as $protected) {
                    if ($absolute >= $protected['offset'] && $absolute + $range['length'] <= $protected['offset'] + $protected['length']) continue 2;
                }
                $text = preg_replace('/<!--.*?-->/s', ' ', $block) ?? $block;
                $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
                $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
                if ('' === $text) continue;
                $identity = ChromeIdentity::markup($block);
                $key = hash('sha256', $identity);
                $clusters[$key]['identity'] = $identity;
                $clusters[$key]['text_length'] = strlen($text);
                $clusters[$key]['source_paths'][$document['source_path']] = true;
                // One shared part can represent many routes, but its content
                // is already stored once. Only distinct physical owners can
                // justify another shared-content extraction.
                $clusters[$key]['owners'][$document['kind'] . ':' . $document['index']] = true;
                if ('page' === $document['kind']) $clusters[$key]['page_regions'][$document['index']][$document['region_index']] = true;
                $clusters[$key]['documents'][$documentIndex][] = array(
                    'kind' => $document['kind'],
                    'index' => $document['index'],
                    'source_path' => $document['source_path'],
                    'offset' => $document['region']['offset'] + $range['offset'],
                    'length' => $range['length'],
                    'markup' => $block,
                );
            }
        }
        foreach ($clusters as &$candidateCluster) {
            foreach ($candidateCluster['page_regions'] ?? array() as $pageIndex => $coveredRegions) {
                if (count($coveredRegions) !== ($pageRegionCounts[$pageIndex] ?? 0)) $candidateCluster['incomplete_responsive_regions'] = true;
            }
        }
        unset($candidateCluster);
        $clusters = array_filter($clusters, static fn(array $cluster): bool => empty($cluster['incomplete_responsive_regions']) && count($cluster['owners'] ?? array()) >= 2);
        uasort($clusters, static fn(array $left, array $right): int => count($right['source_paths'] ?? array()) <=> count($left['source_paths'] ?? array()) ?: ($right['text_length'] ?? 0) <=> ($left['text_length'] ?? 0));
        $cluster = reset($clusters);
        if (!is_array($cluster) || count($cluster['source_paths'] ?? array()) < 2) return array('pages' => $pages, 'parts' => $parts, 'diagnostics' => array());

        $baseSlug = 'footer-content';
        $slug = $baseSlug;
        $existingSlugs = array_fill_keys(array_column($parts, 'slug'), true);
        for ($suffix = 2; isset($existingSlugs[$slug]); ++$suffix) $slug = $baseSlug . '-' . $suffix;
        $excludedTemplateSlugs = array();
        foreach ($parts as $existingPart) foreach ($existingPart['placement']['excluded_template_slugs'] ?? array() as $templateSlug) if (is_string($templateSlug)) $excludedTemplateSlugs[$templateSlug] = true;
        $reference = '<!-- wp:template-part {"slug":"' . $slug . '","area":"footer","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
        $pageReplacements = array();
        $partReplacements = array();
        $sources = array();
        foreach ($cluster['documents'] as $occurrences) foreach ($occurrences as $occurrence) {
            $target = 'page' === $occurrence['kind'] ? 'page' : 'part';
            $key = $occurrence['index'];
            if ('page' === $target) $pageReplacements[$key][] = $occurrence; else $partReplacements[$key][] = $occurrence;
            if ('' !== $occurrence['source_path']) $sources[$occurrence['source_path']] = hash('sha256', $occurrence['markup']);
        }
        // A document can author several footers that carry the same copy (a
        // platform footer and an alternate one). Each keeps its own reference,
        // so record how many a source holds for the binding proof.
        $referencesPerSource = array();
        foreach ($pageReplacements as $index => $replacements) {
            usort($replacements, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
            $markup = (string) $pages[$index]['canonical_block_markup'];
            foreach ($replacements as $replacement) if (substr($markup, $replacement['offset'], $replacement['length']) === $replacement['markup']) $markup = substr($markup, 0, $replacement['offset']) . $reference . substr($markup, $replacement['offset'] + $replacement['length']);
            $placed = substr_count($markup, $reference);
            if ($placed > 1) $referencesPerSource[(string) ($pages[$index]['source_path'] ?? '')] = $placed;
            $pages[$index]['canonical_block_markup'] = $markup;
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($markup);
        }
        foreach ($partReplacements as $index => $replacements) {
            $unique = array();
            foreach ($replacements as $replacement) $unique[$replacement['offset'] . ':' . $replacement['length']] = $replacement;
            $replacements = array_values($unique);
            usort($replacements, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
            $markup = (string) $parts[$index]['canonical_block_markup'];
            foreach ($replacements as $replacement) if (substr($markup, $replacement['offset'], $replacement['length']) === $replacement['markup']) $markup = substr($markup, 0, $replacement['offset']) . $reference . substr($markup, $replacement['offset'] + $replacement['length']);
            $parts[$index]['canonical_block_markup'] = $markup;
            $parts[$index]['content_hash'] = WordPressSitePlan::contentHash($markup);
        }

        ksort($sources, SORT_STRING);
        $sourcePath = 'wordpress-site-plan/shared/footer-content';
        // The identity is a comparison form without RichText markers and
        // engine classes. Emit a real occurrence, as the other extractors do.
        $firstOccurrences = reset($cluster['documents']);
        $partMarkup = (string) ($firstOccurrences[0]['markup'] ?? $cluster['identity']);
        $part = array(
            'source_path' => $sourcePath . '#footer',
            'slug' => $slug,
            'title' => 'Footer Content',
            'post_type' => 'wp_template_part',
            'parent_source_path' => '',
            'entrypoint' => false,
            'area' => 'footer',
            'tag_name' => 'div',
            'placement' => array('kind' => 'inline_shared_shell', 'source_path' => $sourcePath, 'source_paths' => array_keys($sources), 'variant' => 1, 'excluded_template_slugs' => array_keys($excludedTemplateSlugs)) + (array() !== $referencesPerSource ? array('references_per_source' => $referencesPerSource) : array()),
            'canonical_block_markup' => $partMarkup,
            'metadata' => array(),
            'document_metadata' => array('source_context' => array('source_path' => $sourcePath . '#footer', 'kind' => 'template_part'), 'title' => 'Footer Content', 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => array(), 'links' => array(), 'scripts' => array()),
            'provenance' => array('schema' => 'blocks-engine/shell-extraction/v1', 'area' => 'footer', 'decision' => 'extracted', 'reason' => 'shared_inner_content', 'sources' => $sources, 'shell_identity' => hash('sha256', $partMarkup)),
            'reconciliation_identity' => WordPressSitePlan::identity('template-part', $sourcePath . '#footer', 'parts/' . $slug . '.html'),
            'content_hash' => WordPressSitePlan::contentHash($partMarkup),
        );
        return array(
            'pages' => $pages,
            'parts' => array_merge($parts, array($part)),
            'diagnostics' => array(array('code' => 'wordpress_site_plan_footer_content_shared', 'severity' => 'info', 'message' => 'Extracted identical footer copy into one editable inline template part while retaining each route wrapper.', 'area' => 'footer', 'source_count' => count($sources), 'slug' => $slug)),
        );
    }

    /** @return array<int,array{offset:int,length:int}> */
    private function footerContentRegions(string $markup, string $sourcePath, bool $wholePart = false): array
    {
        if ($wholePart) return array(array('offset' => 0, 'length' => strlen($markup)));
        return array_values(array_map(static fn(array $candidate): array => array('offset' => $candidate['offset'], 'length' => $candidate['length']), $this->discovery->nestedLandmarkCandidates(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup), $sourcePath, 'footer')));
    }

    /** Compare capture navigation with its unscoped, non-responsive fallback. */
    private static function captureEdgeIdentity(string $markup): string
    {
        $markup = preg_replace_callback('/<!--\s*wp:navigation\s+(\{.*?\})\s*(\/)?-->/s', static function (array $match): string {
            $attrs = json_decode($match[1], true);
            if (!is_array($attrs)) return $match[0];
            unset($attrs['overlayMenu'], $attrs['customOverlayBackgroundColor']);
            if (isset($attrs['className'])) {
                $attrs['className'] = trim(preg_replace('/\bblocks-engine-(?:native-responsive-navigation|navigation-overlay-[a-f0-9]+)\b/', '', $attrs['className']) ?? $attrs['className']);
                if ('' === $attrs['className']) unset($attrs['className']);
            }
            return '<!-- wp:navigation ' . BlockAttributes::encode($attrs) . ' ' . ($match[2] ?? '') . '-->';
        }, $markup) ?? $markup;
        return ChromeIdentity::markup($markup);
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function logicalNestedVariantCount(array $rows): int
    {
        $identities = array_column($rows, 'identity_markup');
        if (array() !== $identities && 1 === count(array_unique($identities))) return 1;
        return count($rows);
    }

    /**
     * Resolve one route population inside an extraction. The nested pass ends
     * by anchoring the bindings left on its routes on the markup it received
     * {@see withSourceAnchoredPageBindings()} and starts its own anchor
     * record, so the enclosing pass keeps its record across it. The caller
     * then anchors those bindings on the routes' final population markup
     * {@see withPopulationAnchoredBindings()}.
     *
     * @param array<int,array<string,mixed>> $subset @param array<string,true> $reservedSlugs @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>}
     */
    private function populationSharedShells(array $subset, array $reservedSlugs, array $runtimeDeclarations, array $runtimeEntityRecords, bool $partitionTypes, bool $partitionHeaders, array $assets, array $areas = array('footer', 'header')): array
    {
        $origins = $this->reanchoredOrigins;
        $resolved = $this->sharedShells($subset, $reservedSlugs, $runtimeDeclarations, $runtimeEntityRecords, $partitionTypes, $partitionHeaders, $assets, $areas);
        $this->reanchoredOrigins = $origins;
        return $resolved;
    }

    /**
     * Bindings left on a population's routes anchored on the markup the
     * population gave them: its parts left the routes and its part slugs were
     * renamed in them. A later area of the enclosing pass (a footer variant
     * after a population header left the route) reads them at their current
     * positions instead of as blocks that cannot move with that area.
     *
     * @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $subset Routes as the population received them. @param array<int,array<string,mixed>> $pages
     * @return array<int,array<string,mixed>>
     */
    private function withPopulationAnchoredBindings(array $declarations, array $subset, array $pages): array
    {
        return $this->withReanchoredPageBindings($declarations, array_column($subset, 'canonical_block_markup', 'source_path'), array_column(array_intersect_key($pages, $subset), 'canonical_block_markup', 'source_path'));
    }

    /** @param array<string,mixed> $candidate A shell candidate of this markup. */
    private static function insideSection(string $markup, array $candidate): bool
    {
        if ('header' !== $candidate['area'] || empty($candidate['nested_shell']) || !is_int($candidate['offset'] ?? null)) return false;
        $before = substr($markup, 0, $candidate['offset']);

        return preg_match_all('/<section\b/', $before) > substr_count($before, '</section>');
    }

    /**
     * Whether the page shows content after its footer (a call bar for phones).
     * Dialogs and hidden layers take no place there.
     *
     * @param array<string,mixed> $candidate A shell candidate of this markup.
     */
    private function precedesContent(string $markup, array $candidate): bool
    {
        if ('footer' !== $candidate['area'] || !is_int($candidate['offset'] ?? null)) return false;
        $end = $candidate['offset'] + strlen($candidate['markup']);
        $nodes = ShellCandidateDiscovery::blockNodes($this->discovery->markupIndex($markup));
        foreach ($nodes as $node) {
            // Siblings of the footer and of the boxes around it.
            if ($node['offset'] < $end || (null !== $node['parent'] && $nodes[$node['parent']]['offset'] >= $candidate['offset'])) continue;
            $block = substr($markup, $node['offset'], $node['end'] - $node['offset']);
            if (isset(json_decode($node['attributes'], true)['metadata']['blocksEngineRuntimeAttributes']['hidden'])
                || ShellCandidateDiscovery::isCapturedModalDialogBlock($block) || ShellCandidateDiscovery::isOutOfFlowChrome($block)) continue;
            return true;
        }
        return false;
    }

    /** @param array<int,array<string,mixed>> $pages @param array<string,true> $reservedSlugs @param array<int,array<string,mixed>> $runtimeDeclarations @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>} */
    public function sharedShells(array $pages, array $reservedSlugs = array(), array $runtimeDeclarations = array(), array $runtimeEntityRecords = array(), bool $partitionTypes = true, bool $partitionHeaders = true, array $assets = array(), array $areas = array('footer', 'header')): array
    {
        $this->bindings->resolveManifestEntities($runtimeDeclarations, $runtimeEntityRecords);
        $this->reanchoredOrigins = array();
        $pages = RouteShellVariants::withWordmarkRouteState(RouteShellVariants::withRouteCurrentLinksAtRest($pages), $assets, $this->designSystem);
        // The rule analyses it freed are the largest working set of the extraction.
        gc_mem_caches();
        // Route-numbered id canonicalization must not merge a shell whose id an
        // applying stylesheet names, so the shared-chrome scoping inventory of
        // stylesheet selectors is computed for the candidate pages up front.
        $stylesheetIds = RouteShellVariants::stylesheetReferencedShellIds($assets, RouteShellVariants::pageSourcePaths(array_filter($pages, static fn(array $page): bool => empty($page['synthetic']))));
        $parts = array(); $diagnostics = array(); $unremovable = array(); $uncoveredRoutes = array();
        $areas = array_values(array_intersect(array('footer', 'header'), $areas));
        while (null !== ($area = array_shift($areas))) {
            // A multilingual capture has independent shell populations. A
            // dominant language must not leave every other language's header
            // inline, nor supply its menu as their template fallback.
            $languages = array();
            foreach ($pages as $index => $page) {
                if (!empty($page['synthetic'])) continue;
                $language = strtolower((string) ($page['document_metadata']['root_attributes']['lang'] ?? ''));
                $languages[$language][] = $index;
            }
            if ($partitionHeaders && 'header' === $area && count($languages) > 1 && !isset($languages['']) && !isset($reservedSlugs[$area])) {
                $population = $this->languageHeaderPopulations($pages, $reservedSlugs, $runtimeDeclarations, $runtimeEntityRecords, $partitionTypes, $assets);
                $pages = $population['pages'];
                $reservedSlugs = $population['reserved_slugs'];
                $runtimeDeclarations = $population['runtime_declarations'];
                array_push($parts, ...$population['parts']);
                array_push($diagnostics, ...$population['diagnostics']);
                continue;
            }
            $templateSlugs = array(); $excludedTemplateSlugs = array();
            // Aligned edges have already replaced equivalent wrapper contracts.
            // Distinct authored wrappers still need the inner-copy fallback.
            if ('footer' === $area && array_reduce($pages, static fn(bool $found, array $page): bool => $found || (bool) array_filter($page['shell_candidates'] ?? array(), static fn(array $candidate): bool => 'footer' === ($candidate['area'] ?? null) && !empty($candidate['wrapper_contract_shell'])), false)) {
                $diagnostics[] = array('code' => 'wordpress_site_plan_shell_wrapper_variant_retained', 'severity' => 'info', 'message' => 'The footer wrapper contract remains route-owned while identical footer copy is factored into a shared inner template part.', 'area' => 'footer');
                continue;
            }
            // A part owned by another route population reserves a name, not
            // the semantic area. Remaining candidates can still share a part.
            $partSlug = $area;
            for ($suffix = 2; isset($reservedSlugs[$partSlug]); ++$suffix) $partSlug = $area . '-' . $suffix;
            $applicable = array_filter($pages, static fn(array $page): bool => empty($page['synthetic']));
            if (array() === $applicable) continue;
            [$candidates, $clusterIdentities, $clusters, $excluded] = $this->areaClusters($pages, $applicable, $area, $unremovable[$area] ?? array(), $stylesheetIds);
            $identity = array_key_first($clusters);
            $cluster = null === $identity ? null : $clusters[$identity];
            $runnerUp = array_values($clusters)[1] ?? null;
            // A cluster cannot establish a fallback for a type it never contains.
            // Resolve those disjoint populations independently, including ties
            // between equally sized page and post shells.
            $types = array();
            foreach ($applicable as $index => $page) $types[$page['post_type']][] = $index;
            $disjointType = false;
            foreach ($types as $indexes) {
                if (is_array($cluster) && array() === array_intersect($indexes, $cluster['indexes'])) $disjointType = true;
            }
            $responsive = (bool) array_filter($applicable, fn(array $page): bool => $this->discovery->retainsResponsiveVariantLandmark($page['canonical_block_markup'], $area));
            if ($partitionTypes && count($types) > 1 && $disjointType && !$responsive) {
                $population = $this->typePopulations($pages, $types, $cluster, $area, $reservedSlugs, $runtimeDeclarations, $runtimeEntityRecords, $assets);
                $diagnostics = self::withoutAdoptedBindingRetentions($diagnostics, $area, array_filter(array_intersect_key($population['pages'], $uncoveredRoutes[$area] ?? array()), static fn(array $page, int $index): bool => $page['canonical_block_markup'] !== $pages[$index]['canonical_block_markup'], ARRAY_FILTER_USE_BOTH));
                $pages = $population['pages'];
                $runtimeDeclarations = $population['runtime_declarations'];
                array_push($parts, ...$population['parts']);
                array_push($diagnostics, ...$population['diagnostics']);
                continue;
            }
            // When other captured routes have no candidate for this area,
            // the entry page alone can establish the shared shell. Use the
            // normal placement below so fallbacks get it and bare routes don't.
            $entryOnly = is_array($cluster) && 1 === count($cluster['indexes']) && 1 < count($applicable) && !empty($pages[$cluster['indexes'][0]]['entrypoint']) && array() === array_diff_key($candidates, array($cluster['indexes'][0] => true)) && 1 === count($clusters);
            // Two routes that each carry a different shell always tie 1:1, so
            // no cluster can dominate. When both shells are page-level
            // landmarks (a body <header> is the banner, a body <footer> the
            // contentinfo), they are site chrome by declaration rather than by
            // repetition: the entry page establishes the shared shell, and the
            // other route keeps its own, as a route variant part when it proves
            // to be route chrome {@see RouteShellVariants::withRouteLocalShellVariants()}.
            // Routes without any candidate for the area (a bare sign-in card)
            // cast no vote, so they do not keep the two shelled routes tied.
            $entryTie = false;
            if (2 === count($candidates) && 2 === count($clusters) && array() === array_filter($candidates, static fn(array $rows): bool => !self::isPageLandmark($rows[0], $area))) {
                foreach ($clusters as $tied) if (!empty($pages[$tied['indexes'][0]]['entrypoint'])) { $cluster = $tied; $entryTie = true; }
                // One design whose entry copy links its own sections in place
                // (`#about`) cannot render elsewhere: the other route, whose
                // links already leave the page, supplies the site shell.
                if ($entryTie) foreach ($clusters as $tied) if ($tied !== $cluster && self::linksInPlace((string) ($clusterIdentities[$cluster['indexes'][0]] ?? ''), (string) ($clusterIdentities[$tied['indexes'][0]] ?? ''))) { $cluster = $tied; break; }
            }
            if (!is_array($cluster) || (!$entryOnly && !$entryTie && count($cluster['indexes']) < count($applicable) && (count($cluster['indexes']) < 2 || (is_array($runnerUp) && count($cluster['indexes']) === count($runnerUp['indexes']))))) {
                $partitioned = $this->viewportPartitionWithoutCandidate($pages, array_keys($applicable), $area, $runtimeDeclarations, $partSlug);
                if (null === $partitioned) {
                    $reason = array() === $clusters ? 'incomplete' : 'non_equivalent';
                    $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_' . ('incomplete' === $reason ? 'incomplete' : 'ambiguous'), 'severity' => 'info', 'message' => "{$area} shell candidates do not establish a dominant semantic cluster.", 'area' => $area, 'provenance' => self::shellProvenance($area, 'retained', $reason, $candidates));
                    $native = $partitionTypes && $partitionHeaders && $area === $partSlug ? $this->nativeTemplateShell($clusters, $clusterIdentities, $pages, $applicable, $area, $partSlug, $candidates) : null;
                    if (null !== $native) { $parts[] = $native; $diagnostics[] = array('code' => 'wordpress_site_plan_shell_native_template_fallback', 'severity' => 'info', 'message' => "Routes keep their own {$area}; templates without a source route use the {$area} from {$native['placement']['source_path']}.", 'area' => $area, 'source_path' => $native['placement']['source_path']); }
                    continue;
                }
                foreach ($partitioned['pages'] as $index => $withoutShell) {
                    $pages[$index]['canonical_block_markup'] = $withoutShell;
                    $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($withoutShell);
                }
                $runtimeDeclarations = $partitioned['runtime_declarations'];
                $parts[] = $partitioned['part'];
                $diagnostics[] = $partitioned['diagnostic'];
                continue;
            }
            $first = $cluster['candidate'];
            if (1 === count($applicable) && !empty($first['shared_only'])) continue;
            $inlineShell = $this->sharesInlineShell($pages, $applicable, $cluster['indexes'], $candidates, $area);
            foreach ($applicable as $index => $page) if (!in_array($index, $cluster['indexes'], true)) $excluded[$index] = isset($candidates[$index]) ? 'non_equivalent' : 'missing';
            $assignment = self::shellTemplateSlugs($applicable, array_flip($cluster['indexes']));
            if (null === $assignment) {
                $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_ambiguous', 'severity' => 'info', 'message' => "{$area} shell exclusions cannot be assigned distinct route templates.", 'area' => $area, 'provenance' => self::shellProvenance($area, 'retained', 'route_template_ambiguous', $candidates));
                continue;
            }
            [$templateSlugs, $excludedTemplateSlugs] = $assignment;
            $withoutShells = array();
            foreach ($cluster['indexes'] as $index) {
                $page = $pages[$index];
                $candidate = $candidates[$index][0];
                $withoutShell = $inlineShell
                    ? $this->replaceShellInPlace($page['canonical_block_markup'], $candidate, $area, $partSlug)
                    : (isset($candidate['legacy_content_markup'])
                    ? (($candidate['legacy_page_markup'] ?? null) === $page['canonical_block_markup'] ? $candidate['legacy_content_markup'] : null)
                    : (!empty($candidate['nested_shell'])
                        ? $this->withoutNestedShell($page['canonical_block_markup'], $candidate)
                        : $this->withoutTopLevelShell($page['canonical_block_markup'], $area, $candidate['markup'], $candidate['offset'] ?? null)));
                // One route whose shell cannot be located keeps it page-owned;
                // the rest of the cluster still shares the part.
                if (null === $withoutShell && count($cluster['indexes']) > 2) {
                    $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_ambiguous', 'severity' => 'info', 'message' => "{$area} shell remains page-owned on {$page['source_path']} because its candidate cannot be removed unambiguously.", 'area' => $area, 'source_path' => $page['source_path'], 'provenance' => self::shellProvenance($area, 'retained', 'ambiguous'));
                    $unremovable[$area][$index] = true;
                    array_unshift($areas, $area);
                    continue 2;
                }
                if (null === $withoutShell) {
                    $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_ambiguous', 'severity' => 'warning', 'message' => "{$area} shell candidate cannot be removed unambiguously from {$page['source_path']}.", 'area' => $area, 'source_path' => $page['source_path'], 'provenance' => self::shellProvenance($area, 'retained', 'removal_ambiguous', $candidates));
                    continue 2;
                }
                if ( '' === trim($withoutShell) && empty($page['empty_source_body']) ) {
                    $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_only_content', 'severity' => 'info', 'message' => "{$area} shell remains page-owned because removing it would leave the page empty.", 'area' => $area, 'source_path' => $page['source_path'], 'provenance' => self::shellProvenance($area, 'retained', 'only_content', $candidates));
                    continue 2;
                }
                $withoutShells[$index] = $withoutShell;
            }
            [$templateWrappers, $withoutShells] = $this->templateChromeWrappers($pages, $applicable, $cluster['indexes'], $candidates, $area, $inlineShell, $withoutShells);
            [$shellBindings, $retainedForRuntimeBinding] = $this->shellBindings($runtimeDeclarations, $pages, $cluster['indexes'], $candidates, $area);
            // The part keeps one member's copy whole. Chrome identity ignores
            // viewport-entrance evidence, so prefer the member that observed
            // the most entrances; a binding hoist addresses that exact copy,
            // so fall back to the cluster's own copy when it cannot.
            $representative = self::entranceRepresentative($pages, $first, $cluster['indexes'], $candidates);
            $hoistable = array() !== $shellBindings && !$retainedForRuntimeBinding;
            $bindingHoist = $hoistable ? $this->bindings->sharedShellBindingHoist($runtimeDeclarations, $pages, $cluster['indexes'], $shellBindings, $representative, $area) : null;
            if ($hoistable && null === $bindingHoist && $representative !== $first) $bindingHoist = $this->bindings->sharedShellBindingHoist($runtimeDeclarations, $pages, $cluster['indexes'], $shellBindings, $representative = $first, $area);
            $first = $representative;
            // Routes whose bound entities the canonical copy does not stand for
            // (a route stylesheet restyles the form) keep their shell
            // page-owned, as an unremovable shell does; the rest of the
            // cluster still shares the part.
            $canonical = ShellRuntimeBindings::canonicalRoute($pages, $cluster['indexes'], $first);
            $uncovered = array() === $shellBindings || $retainedForRuntimeBinding || null !== $bindingHoist || null === $canonical ? array() : $this->bindings->uncoveredShellBindingRoutes($runtimeDeclarations, $cluster['indexes'], $shellBindings, $canonical);
            if (array() !== $uncovered && count($cluster['indexes']) - count($uncovered) >= 2) {
                foreach ($uncovered as $index) {
                    $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_runtime_binding', 'severity' => 'info', 'message' => "{$area} shell remains page-owned on {$pages[$index]['source_path']} because its runtime entity binding differs from the shared part's.", 'area' => $area, 'source_path' => $pages[$index]['source_path'], 'provenance' => self::shellProvenance($area, 'retained', 'runtime_binding'));
                    $unremovable[$area][$index] = true;
                    $uncoveredRoutes[$area][$index] = true;
                }
                array_unshift($areas, $area);
                continue;
            }
            if ($retainedForRuntimeBinding || (array() !== $shellBindings && null === $bindingHoist)) {
                $retainedSource = array() !== $shellBindings ? $pages[array_key_first($shellBindings)]['source_path'] : $pages[$cluster['indexes'][0]]['source_path'];
                $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_runtime_binding', 'severity' => 'info', 'message' => "{$area} shell remains page-owned because it contains a runtime entity binding anchor that cannot move into a shared part.", 'area' => $area, 'source_path' => $retainedSource, 'provenance' => self::shellProvenance($area, 'retained', 'runtime_binding', $candidates));
                continue;
            }
            $absorbed = null;
            foreach ($withoutShells as $index => $withoutShell) {
                $variants = $this->scopedVariantLandmarks($pages[$index]['canonical_block_markup'], $area);
                if ($this->discovery->retainsResponsiveVariantLandmark($withoutShell, $area) || (!$inlineShell && empty($first['device_document_bundle']) && is_array($variants) && count($variants) > 1)) {
                    $absorbed = $this->absorbResponsiveVariantLandmarks($pages, $cluster['indexes'], $area, $candidates, $withoutShells, $runtimeDeclarations);
                    break;
                }
            }
            if (null !== $bindingHoist && null !== $absorbed) {
                $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_runtime_binding', 'severity' => 'info', 'message' => "{$area} shell remains page-owned because its runtime entity binding sits in a responsive variant.", 'area' => $area, 'source_path' => $pages[$cluster['indexes'][0]]['source_path'], 'provenance' => self::shellProvenance($area, 'retained', 'runtime_binding', $candidates));
                continue;
            }
            if (false === $absorbed) {
                $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_ambiguous', 'severity' => 'info', 'message' => "{$area} shell remains page-owned because a responsive document variant still contains that landmark.", 'area' => $area, 'source_path' => $pages[$cluster['indexes'][0]]['source_path'], 'provenance' => self::shellProvenance($area, 'retained', 'responsive_variant_retained', $candidates));
                continue;
            }
            if (is_array($absorbed)) {
                // Absorption cleans device documents only. A matching top-level
                // footer already passed removal and binding checks, and has no
                // nested landmark for variant adoption to rediscover.
                if (!$inlineShell && !$stylesheetIds['device_scoped_styles'] && null !== $absorbed['common_footer']) {
                    $primary = CaptureEvidence::DESKTOP_DOCUMENT_CLASS;
                    // Ignore generated rule-match classes as areaClusters() does.
                    $primaryIdentity = ChromeIdentity::withoutRuleMatchClasses($absorbed['identities'][$primary]);
                    $copies = array('device' => $absorbed['common_footer']);
                    $unmarked = ChromeIdentity::withoutRuleMatchClasses($copies['device']);
                    foreach (array_diff_key($withoutShells, $absorbed['pages']) as $index => $clean) {
                        $candidate = $candidates[$index][0];
                        if (!empty($candidate['nested_shell']) || !empty($candidate['device_document_bundle']) || null !== ShellCandidateDiscovery::responsiveVariantClass($candidate)) continue;
                        if ($primaryIdentity !== ChromeIdentity::withoutRuleMatchClasses($candidate['identity_markup'] ?? $candidate['markup'])) continue;
                        if ($this->discovery->retainsResponsiveVariantLandmark($clean, $area)) continue;
                        $copy = ShellCandidateDiscovery::landmarkPartMarkup(RestingNavigation::markup($candidate['markup']), $area);
                        if (ChromeIdentity::withoutRuleMatchClasses($copy) !== $unmarked) {
                            // Carry over missing source tag markers only when the
                            // device copy already has every marker the page needs.
                            [$device, $copy] = ChromeIdentity::sharingSourceTagMarkers(array($copies['device'], $copy));
                            if ($device !== $copies['device'] || RenderEquivalentMarkup::canonical(ChromeIdentity::withoutRuleMatchClasses($copy)) !== RenderEquivalentMarkup::canonical($unmarked)) continue;
                        }
                        $copies[$index] = $copy;
                    }
                    // A compiled selector needs its matching class on the shared copy.
                    $shared = $copies[ChromeIdentity::commonRuleMatchCopies($copies)[0]];
                    if ($shared === $copies['device'] || $unmarked === $copies['device']) {
                        unset($copies['device']);
                        foreach ($copies as $index => $copy) {
                            if ($copy !== $shared && $copy !== $unmarked && RenderEquivalentMarkup::canonical($copy) !== RenderEquivalentMarkup::canonical($shared)) continue;
                            $absorbed['pages'][$index] = $withoutShells[$index];
                            $absorbed['markup'] = $shared;
                        }
                    }
                }
                [$withoutShells, $excluded] = $this->withAdoptedVariantShells($pages, $absorbed['pages'], $excluded, $area, $absorbed['identities'], $runtimeDeclarations);
                $assignment = self::shellTemplateSlugs($applicable, $withoutShells);
                if (null === $assignment) {
                    $diagnostics[] = array('code' => 'wordpress_site_plan_shell_retained_ambiguous', 'severity' => 'info', 'message' => "{$area} shell exclusions cannot be assigned distinct route templates.", 'area' => $area, 'provenance' => self::shellProvenance($area, 'retained', 'route_template_ambiguous', $candidates));
                    continue;
                }
                [$templateSlugs, $excludedTemplateSlugs] = $assignment;
            }
            $singlePage = 1 === count($applicable) && 1 === count($cluster['indexes']);
            // Entry shells can own bindings too. Anchor the hoist on the
            // actual part source, which differs from shared shells on one-page sites.
            $sourcePath = $singlePage ? $pages[array_key_first($applicable)]['source_path'] : 'wordpress-site-plan/shared/' . $partSlug;
            // A lone page's banner that also holds its opening section paints
            // both. No other route shares its menu bar, so the page keeps the
            // whole banner and only the other templates take the bar alone. The
            // same holds for a bar inside the opening section: taken out, it
            // stands above that section's background and adds its own height.
            // Content behind a footer would end up before it in the same way.
            $keepsBanner = $singlePage && !$inlineShell && (isset($first['shared_leading']) || self::insideSection($pages[$cluster['indexes'][0]]['canonical_block_markup'], $first) || $this->precedesContent($pages[$cluster['indexes'][0]]['canonical_block_markup'], $first)) && null === $absorbed && null === $bindingHoist && !empty($pages[$cluster['indexes'][0]]['entrypoint']);
            $beforeShells = array();
            foreach ($keepsBanner ? array() : $withoutShells as $index => $withoutShell) {
                $beforeShells[$pages[$index]['source_path']] = $pages[$index]['canonical_block_markup'];
                $pages[$index]['canonical_block_markup'] = $withoutShell;
                $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($withoutShell);
            }
            if (null !== $bindingHoist) $runtimeDeclarations = ShellRuntimeBindings::applySharedShellBindingHoist($runtimeDeclarations, $bindingHoist, $sourcePath . '#' . $area);
            $runtimeDeclarations = $this->withReanchoredPageBindings($runtimeDeclarations, $beforeShells, array_column(array_intersect_key($pages, $withoutShells), 'canonical_block_markup', 'source_path'));
            foreach ($runtimeDeclarations as &$declaration) unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); unset($declaration);
            $runtimeDeclarations = RuntimeDeclarations::normalizeForComposition($runtimeDeclarations);
            $placement = $inlineShell ? 'inline_shared_shell' : ($singlePage ? 'entry_shell' : 'shared_shell');
            if ($inlineShell) { $templateSlugs = array(); $excludedTemplateSlugs = array(); }
            elseif ($singlePage) $templateSlugs = $keepsBanner ? array_values(array_diff(WordPressSitePlan::NATIVE_TEMPLATE_SLUGS, array('front-page'))) : WordPressSitePlan::NATIVE_TEMPLATE_SLUGS;
            $partMarkup = is_array($absorbed) ? ShellCandidateDiscovery::landmarkPartMarkup($absorbed['markup'], $area) : ($inlineShell ? ($first['inline_template_part_markup'] ?? $first['template_part_markup']) : self::detachedPartMarkup($first, array_map(static fn(int $index): mixed => $candidates[$index][0] ?? null, array_keys($withoutShells))));
            // An entry shell renders on every route, but its in-page sections exist only on the entry page.
            if ($singlePage && !$inlineShell) $partMarkup = $this->links->qualifyShellFragments($partMarkup, $pages[array_key_first($applicable)]['source_path']);
            $ancestorContext = is_array($absorbed) ? ($absorbed['ancestor_context'] ?? null) : self::populationAncestorContext($first['ancestor_context'] ?? null, RouteShellVariants::routeAncestorContexts($pages, array_keys($withoutShells), static fn(int $index): mixed => $candidates[$index][0]['ancestor_context'] ?? null));
            $container = isset($first['legacy_container_opening']) ? array('opening' => $first['legacy_container_opening'], 'closing' => $first['legacy_container_closing']) : null;
            $parts[] = array('source_path' => $sourcePath . '#' . $area, 'slug' => $partSlug, 'title' => ucfirst($area), 'post_type' => 'wp_template_part', 'parent_source_path' => '', 'entrypoint' => false, 'area' => $area, 'tag_name' => 'div', 'placement' => array_filter(array('kind' => $placement, 'source_path' => $sourcePath, 'source_paths' => $inlineShell ? array_values(array_map(static fn(int $index): string => $pages[$index]['source_path'], $cluster['indexes'])) : null, 'template_slugs' => $templateSlugs, 'excluded_template_slugs' => $excludedTemplateSlugs, 'container' => $inlineShell ? null : $container, 'template_wrappers' => !$singlePage && !$inlineShell ? $templateWrappers : array()), static fn(mixed $value): bool => array() !== $value && null !== $value), 'canonical_block_markup' => $partMarkup, 'metadata' => array(), 'document_metadata' => array('source_context' => array('source_path' => $sourcePath . '#' . $area, 'kind' => 'template_part'), 'title' => ucfirst($area), 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => array(), 'links' => array(), 'scripts' => array()), 'provenance' => self::shellProvenance($area, 'extracted', is_array($absorbed) ? 'responsive_variant_partition' : (!empty($first['route_edge']) ? 'route_edge' : 'canonical'), array_intersect_key($candidates, array_flip($cluster['indexes'])), $identity), 'reconciliation_identity' => WordPressSitePlan::identity('template-part', $sourcePath . '#' . $area, 'parts/' . $partSlug . '.html'), 'content_hash' => WordPressSitePlan::contentHash($partMarkup)) + (is_array($ancestorContext) ? array('ancestor_context' => $ancestorContext) : array());
            // A template-bound area stays template-bound for every population
            // that repeats one design of it, so those routes keep their own
            // wrappers in content instead of forking route templates around them.
            // Type and language populations rebind their parts afterwards.
            // Routes left out only because their bound entities differ from
            // the shared part's can still share one copy among themselves.
            if ('shared_shell' === $placement && count($uncoveredRoutes[$area] ?? array()) >= 2) {
                $dominantPart = (int) array_key_last($parts);
                $population = $this->uncoveredBindingPopulation($pages, array_keys($uncoveredRoutes[$area]), $applicable, $area, $dominantPart, $parts, $reservedSlugs, $runtimeDeclarations, $runtimeEntityRecords, $assets);
                $pages = $population['pages'];
                $parts = $population['parts'];
                $runtimeDeclarations = $population['runtime_declarations'];
                $diagnostics = self::withoutAdoptedBindingRetentions($diagnostics, $area, array_intersect_key($pages, $population['indexes']));
                array_push($diagnostics, ...$population['diagnostics']);
                $excluded = array_diff_key($excluded, $population['indexes']);
                $excludedTemplateSlugs = $parts[$dominantPart]['placement']['excluded_template_slugs'] ?? array();
            }
            if ('shared_shell' === $placement && $partitionTypes && $partitionHeaders) {
                $population = $this->templateBoundShellPopulations($pages, $clusters, $identity, $candidates, $area, $excludedTemplateSlugs, $reservedSlugs + array($partSlug => true) + array_fill_keys(array_column($parts, 'slug'), true), $runtimeDeclarations);
                $pages = $population['pages'];
                $runtimeDeclarations = $population['runtime_declarations'];
                array_push($parts, ...$population['parts']);
                array_push($diagnostics, ...$population['diagnostics']);
                $excluded = array_diff_key($excluded, $population['indexes']);
            }
            // A route left out for its bound entities does show this area's
            // shell. Its device copies can still move into a part of their own
            // below; a route with one document keeps its shell in content.
            if ('shared_shell' === $placement) foreach (array_intersect_key($excluded, $uncoveredRoutes[$area] ?? array()) as $index => $_) {
                $bundled = array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $candidate): bool => $area === ($candidate['area'] ?? null) && !empty($candidate['device_document_bundle']));
                if (array() !== $bundled) $excluded[$index] = 'non_equivalent';
            }
            $diagnostics[] = array('code' => $singlePage ? 'wordpress_site_plan_shell_entry_extracted' : 'wordpress_site_plan_shell_extracted', 'severity' => 'info', 'message' => $singlePage ? "Extracted the entry {$area} shell for the front-page template." : "Extracted the dominant semantically equivalent {$area} shell cluster.", 'area' => $area, 'page_count' => count($cluster['indexes']), 'applicable_page_count' => count($applicable), 'exclusions' => array_map(static fn(int $index, string $reason): array => array('source_path' => $pages[$index]['source_path'], 'reason' => $reason), array_keys($excluded), $excluded));
        }
        ['pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $runtimeDeclarations, 'diagnostics' => $diagnostics] = $this->routeVariants->withRouteLocalShellVariants($pages, $parts, $diagnostics, $runtimeDeclarations, $this->withoutNestedShell(...), $this->withReanchoredPageBindings(...), $stylesheetIds);
        foreach ($uncoveredRoutes as $area => $indexes) {
            $placed = array_filter(array_intersect_key($pages, $indexes), static fn(array $page): bool => array() !== array_filter($parts, static fn(array $part): bool => $area === $part['area'] && isset($part['provenance']['sources'][$page['source_path']])));
            $diagnostics = self::withoutAdoptedBindingRetentions($diagnostics, $area, $placed);
        }
        if ($partitionTypes && $partitionHeaders) $parts = self::withNewPageShell($pages, $parts);
        $runtimeDeclarations = $this->withSourceAnchoredPageBindings($runtimeDeclarations);
        $pages = self::withSharedTriggerDialogs($pages, $parts);
        foreach ($pages as &$page) unset($page['shell_candidates'], $page['_source_shared_variant_identities']); unset($page);
        return array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $runtimeDeclarations, 'diagnostics' => $diagnostics);
    }

    /**
     * Give each route's dialogs the ids of the buttons in its shared part.
     *
     * A captured dialog names its buttons by ids hashed from its own content.
     * Routes whose shells differ only in those ids share one part, which holds
     * one route's ids, so a route with another dialog lost the button's link
     * to it. Ids are paired by the order the buttons have in both copies.
     *
     * @param array<int,array<string,mixed>> $pages Holding their `shell_candidates`.
     * @param array<int,array<string,mixed>> $parts
     * @return array<int,array<string,mixed>>
     */
    private static function withSharedTriggerDialogs(array $pages, array $parts): array
    {
        $hashes = static fn(string $markup): array => preg_match_all('/"blocks-engine-dialog-trigger-([0-9a-f]{16})-\d+"/', $markup, $found) ? $found[1] : array();
        foreach ($parts as $part) {
            $shared = $hashes((string) ($part['canonical_block_markup'] ?? ''));
            if (array() === $shared) continue;
            foreach ($pages as $index => $page) {
                if (!isset($part['provenance']['sources'][$page['source_path'] ?? ''])) continue;
                foreach ($page['shell_candidates'] ?? array() as $candidate) {
                    $own = $part['area'] === ($candidate['area'] ?? null) ? $hashes((string) ($candidate['markup'] ?? '')) : array();
                    if ($own === $shared || count($own) !== count($shared)) continue;
                    $renamed = array_combine($own, $shared);
                    $markup = (string) $page['canonical_block_markup'];
                    $rest = str_replace($own, '', $markup);
                    // One id for two dialogs, or an id the page uses itself, stays.
                    if (array_map(static fn(string $hash): string => $renamed[$hash], $own) !== $shared || count(array_unique($renamed)) !== count($renamed) || $rest !== str_replace($shared, '', $rest)) continue;
                    $pages[$index]['canonical_block_markup'] = strtr($markup, $renamed);
                    $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($pages[$index]['canonical_block_markup']);
                    break;
                }
            }
        }
        return $pages;
    }

    /**
     * When the front page is the only captured page, page.html renders no
     * captured route, only the pages authored after the import. An area no
     * part binds there (the front page has none, or keeps its own) takes the
     * part the other generic templates render; the front page keeps its
     * design through front-page.html.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $parts
     * @return array<int,array<string,mixed>>
     */
    private static function withNewPageShell(array $pages, array $parts): array
    {
        foreach ($pages as $page) if (empty($page['synthetic']) && empty($page['entrypoint']) && 'page' === ($page['post_type'] ?? 'page')) return $parts;
        foreach (array('header', 'footer') as $area) {
            $bound = array_filter($parts, static fn(array $part): bool => $area === $part['area'] && array() !== ($part['placement']['template_slugs'] ?? array()));
            if (array() !== array_filter($bound, static fn(array $part): bool => TemplateSlugs::partBindsTemplate($part, 'page'))) continue;
            foreach ($bound as $key => $part) if (TemplateSlugs::partBindsTemplate($part, 'index')) {
                $parts[$key]['placement']['template_slugs'][] = 'page';
                break;
            }
        }
        return $parts;
    }

    /**
     * Diagnostics without the runtime-binding retentions of routes whose
     * shell a later population moved into a part after all.
     *
     * @param array<int,array<string,mixed>> $diagnostics @param array<int,array<string,mixed>> $adopted
     * @return array<int,array<string,mixed>>
     */
    private static function withoutAdoptedBindingRetentions(array $diagnostics, string $area, array $adopted): array
    {
        $sources = array_fill_keys(array_map(static fn(array $page): string => (string) $page['source_path'], $adopted), true);
        return array_values(array_filter($diagnostics, static fn(array $diagnostic): bool => 'wordpress_site_plan_shell_retained_runtime_binding' !== ($diagnostic['code'] ?? null) || $area !== ($diagnostic['area'] ?? null) || !isset($sources[$diagnostic['source_path'] ?? ''])));
    }

    /**
     * Share one part among the routes a shared part left out only because
     * their bound entities differ from its own (a route stylesheet restyles
     * the footer form). Their shells are still equivalent to each other, so
     * they resolve as their own population, as a post-type population does
     * {@see typePopulations()}, and that part carries their own binding.
     * Equivalence is not loosened: routes the population's own canonical copy
     * does not cover keep their shell page-owned.
     *
     * When the population is every route its generic template serves (all
     * the posts), that template binds the part instead of the dominant one,
     * so a route authored later renders the same shell and the routes need no
     * override templates. Otherwise the routes' override templates bind it.
     *
     * @param array<int,array<string,mixed>> $pages @param list<int> $indexes @param array<int,array<string,mixed>> $applicable @param array<int,array<string,mixed>> $parts @param array<string,true> $reservedSlugs @param array<int,array<string,mixed>> $runtimeDeclarations @param array<int,array<string,mixed>> $runtimeEntityRecords @param array<int,array<string,mixed>> $assets
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>,diagnostics:list<array<string,mixed>>,indexes:array<int,true>}
     */
    private function uncoveredBindingPopulation(array $pages, array $indexes, array $applicable, string $area, int $dominant, array $parts, array $reservedSlugs, array $runtimeDeclarations, array $runtimeEntityRecords, array $assets): array
    {
        $unchanged = array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $runtimeDeclarations, 'diagnostics' => array(), 'indexes' => array());
        $subset = array();
        foreach ($indexes as $index) {
            $subset[$index] = $pages[$index];
            $subset[$index]['shell_candidates'] = array_values(array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $candidate): bool => $area === ($candidate['area'] ?? null)));
        }
        // The population resolves under a free slug, so moving its entities
        // to the final slug cannot touch the entities the dominant part anchors.
        $reserved = $reservedSlugs + array_fill_keys(array_column($parts, 'slug'), true);
        $resolved = $this->populationSharedShells($subset, $reserved, $runtimeDeclarations, $runtimeEntityRecords, false, true, $assets, array($area));
        $members = array();
        foreach ($resolved['pages'] as $index => $page) if ($page['canonical_block_markup'] !== $subset[$index]['canonical_block_markup']) $members[$index] = true;
        $part = $resolved['parts'][0] ?? null;
        if (1 !== count($resolved['parts']) || 'shared_shell' !== ($part['placement']['kind'] ?? null) || $area !== ($part['area'] ?? null) || count($members) < 2) return $unchanged;
        $types = array_values(array_unique(array_map(static fn(int $index): string => (string) $pages[$index]['post_type'], array_keys($members))));
        $overrides = array_values(array_unique(array_map(static fn(int $index): string => TemplateSlugs::forPage($pages[$index]), array_keys($members))));
        // The generic template can bind the part only when every route it
        // serves is a member: no other route would render this shell.
        $generic = 1 === count($types) ? ('page' === $types[0] ? 'page' : 'single') : null;
        foreach ($applicable as $index => $page) {
            if (null === $generic) break;
            $member = isset($members[$index]);
            if (!empty($page['entrypoint']) ? $member : !$member && $generic === ('page' === $page['post_type'] ? 'page' : 'single')) $generic = null;
        }
        $templateSlugs = null === $generic ? $overrides : array($generic);
        $dominantExcluded = $parts[$dominant]['placement']['excluded_template_slugs'] ?? array();
        if (null !== $generic) {
            $parts[$dominant]['placement']['template_slugs'] = array_values(array_diff($parts[$dominant]['placement']['template_slugs'] ?? array(), array($generic)));
            $parts[$dominant]['placement']['excluded_template_slugs'] = array_values(array_diff($dominantExcluded, $overrides));
            if (array() === $parts[$dominant]['placement']['excluded_template_slugs']) unset($parts[$dominant]['placement']['excluded_template_slugs']);
        }
        $slug = $base = $area . '-' . (1 === count($types) ? $types[0] : substr(hash('sha256', implode("\0", array_column(array_intersect_key($pages, $members), 'source_path'))), 0, 12));
        for ($suffix = 2; isset($reserved[$slug]); ++$suffix) $slug = $base . '-' . $suffix;
        $oldSlug = $part['slug'];
        $oldSource = $part['source_path'];
        $sourcePath = 'wordpress-site-plan/shared/' . $slug;
        $title = ucfirst($area) . ' (' . (1 === count($types) ? ucfirst(str_replace('_', ' ', $types[0])) : 'Variant ' . (count($parts) + 1)) . ')';
        $part['slug'] = $slug;
        $part['title'] = $part['document_metadata']['title'] = $title;
        $part['source_path'] = $part['document_metadata']['source_context']['source_path'] = $sourcePath . '#' . $area;
        $part['placement']['source_path'] = $sourcePath;
        $part['placement']['template_slugs'] = $templateSlugs;
        $otherOverrides = null === $generic ? array_values(array_diff($dominantExcluded, $overrides)) : array();
        if (array() !== $otherOverrides) $part['placement']['excluded_template_slugs'] = $otherOverrides; else unset($part['placement']['excluded_template_slugs']);
        if (isset($part['placement']['template_wrappers'])) {
            $wrappers = array();
            foreach ($part['placement']['template_wrappers'] as $templateSlug => $wrapper) if (in_array($templateSlug, $templateSlugs, true) || in_array($templateSlug, $overrides, true)) $wrappers[$templateSlug] = $wrapper;
            if (array() !== $wrappers) $part['placement']['template_wrappers'] = $wrappers; else unset($part['placement']['template_wrappers']);
        }
        $part['reconciliation_identity'] = WordPressSitePlan::identity('template-part', $part['source_path'], 'parts/' . $slug . '.html');
        $parts[] = $part;
        $runtimeDeclarations = self::withMovedEntitySource($resolved['runtime_declarations'], $oldSource, $part['source_path']);
        foreach (array_keys($members) as $index) {
            $page = $resolved['pages'][$index];
            $page['shell_candidates'] = array_values(array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $candidate): bool => $area !== ($candidate['area'] ?? null)));
            $page['canonical_block_markup'] = str_replace('"slug":"' . $oldSlug . '"', '"slug":"' . $slug . '"', $page['canonical_block_markup']);
            $page['content_hash'] = WordPressSitePlan::contentHash($page['canonical_block_markup']);
            $pages[$index] = $page;
        }
        $runtimeDeclarations = RuntimeDeclarations::normalizeForComposition($this->withPopulationAnchoredBindings($runtimeDeclarations, array_intersect_key($subset, $members), $pages));
        $sources = array_values(array_map(static fn(int $index): string => (string) $pages[$index]['source_path'], array_keys($members)));
        $diagnostics = $resolved['diagnostics'];
        $diagnostics[] = array('code' => 'wordpress_site_plan_shell_binding_population_extracted', 'severity' => 'info', 'message' => "Extracted the {$area} that routes with their own runtime entity binding share as one template part bound to their templates.", 'area' => $area, 'slug' => $slug, 'page_count' => count($sources), 'source_paths' => $sources, 'template_slugs' => $templateSlugs);
        return array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $runtimeDeclarations, 'diagnostics' => $diagnostics, 'indexes' => $members);
    }

    /**
     * Bind each further repeated design of a template-bound area as its own
     * template part, placed after the content like the dominant part.
     *
     * A route population whose shell is one source-equal design (proven by
     * clustering, not by its route-compiled bytes) gets one part. Its routes'
     * override templates bind that part, and the shell leaves their content
     * while the wrappers around it (a page root, a route grid) stay route
     * content, as they do on the dominant routes. Binding the shell in place
     * instead would hoist each route's own page-root frame into a template
     * of its own, forking one template per route around the same part.
     *
     * A population is left to route-local handling when its routes do not all
     * own an override template, a shell carries a runtime binding its members
     * do not share (or one that cannot move), a responsive variant, or a shell cannot be removed unambiguously.
     *
     * @param array<int,array<string,mixed>> $pages @param array<string,array{candidate:array<string,mixed>,indexes:array<int,int>}> $clusters @param array<int,array<int,array<string,mixed>>> $candidates @param list<string> $excludedTemplateSlugs @param array<string,true> $reservedSlugs @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array{pages:array<int,array<string,mixed>>,parts:list<array<string,mixed>>,diagnostics:list<array<string,mixed>>,indexes:array<int,true>,runtime_declarations:array<int,array<string,mixed>>}
     */
    private function templateBoundShellPopulations(array $pages, array $clusters, ?string $dominant, array $candidates, string $area, array $excludedTemplateSlugs, array $reservedSlugs, array $runtimeDeclarations): array
    {
        $parts = array(); $diagnostics = array(); $extracted = array();
        $overrides = array_flip($excludedTemplateSlugs);
        foreach ($clusters as $clusterIdentity => $cluster) {
            if ($clusterIdentity === $dominant || count($cluster['indexes']) < 2) continue;
            $templateSlugs = array();
            foreach ($cluster['indexes'] as $index) {
                $slug = TemplateSlugs::forPage($pages[$index]);
                if (!empty($pages[$index]['entrypoint']) ? 'front-page' !== $slug : !isset($overrides[$slug])) continue 2;
                $templateSlugs[$slug] = true;
            }
            if (count($templateSlugs) !== count($cluster['indexes'])) continue;
            [$bindings, $retained] = $this->shellBindings($runtimeDeclarations, $pages, $cluster['indexes'], $candidates, $area);
            if ($retained) continue;
            $withoutShells = array();
            foreach ($cluster['indexes'] as $index) {
                $candidate = $candidates[$index][0];
                if (!empty($candidate['device_document_bundle']) || isset($candidate['legacy_content_markup'])) continue 2;
                $markup = $pages[$index]['canonical_block_markup'];
                if ('header' === $area && ShellCandidateDiscovery::leavesStyledHeaderAncestors($this->discovery->markupIndex($markup), $this->nestedShellRanges($markup, $candidate, $area), empty($candidate['additional_ranges']))) continue 2;
                $variants = $this->scopedVariantLandmarks($markup, $area);
                if (is_array($variants) && count($variants) > 1) continue 2;
                $withoutShell = !empty($candidate['nested_shell'])
                    ? $this->withoutNestedShell($pages[$index]['canonical_block_markup'], $candidate)
                    : $this->withoutTopLevelShell($pages[$index]['canonical_block_markup'], $area, $candidate['markup'], $candidate['offset'] ?? null);
                if (null === $withoutShell || '' === trim($withoutShell) || $this->discovery->retainsResponsiveVariantLandmark($withoutShell, $area)) continue 2;
                $withoutShells[$index] = $withoutShell;
            }
            $members = array_intersect_key($pages, $withoutShells);
            [$wrappers, $withoutShells] = $this->templateChromeWrappers($pages, $members, $cluster['indexes'], $candidates, $area, false, $withoutShells);
            $wrappers = array_intersect_key($wrappers, $templateSlugs);
            // Other routes' override templates keep their own population's part.
            $otherOverrides = array();
            foreach ($pages as $index => $page) {
                $slug = TemplateSlugs::forPage($page);
                if (!isset($withoutShells[$index]) && !isset($templateSlugs[$slug]) && 1 === preg_match('/^(?:page|single)-[a-z0-9_-]+$/', $slug)) $otherOverrides[$slug] = true;
            }
            $first = $this->populationRepresentative($pages, $candidates, array_keys($withoutShells), $area) ?? $cluster['candidate'];
            // Bindings move with the part as they do for the dominant part:
            // every member binds the same entities, and the part keeps one.
            $hoist = array() === $bindings ? null : $this->bindings->sharedShellBindingHoist($runtimeDeclarations, $pages, $cluster['indexes'], $bindings, $first, $area);
            if (array() !== $bindings && null === $hoist) continue;
            $partSlug = $area . '-' . substr(hash('sha256', $clusterIdentity), 0, 12);
            for ($suffix = 2; isset($reservedSlugs[$partSlug]); ++$suffix) $partSlug = $area . '-' . substr(hash('sha256', $clusterIdentity), 0, 12) . '-' . $suffix;
            $reservedSlugs[$partSlug] = true;
            $sourcePath = 'wordpress-site-plan/shared/' . $partSlug;
            $title = RouteShellVariants::routeVariantTitle($area, $pages[$cluster['indexes'][0]], count($parts) + 2);
            $partMarkup = self::detachedPartMarkup($first, array_map(static fn(int $index): mixed => $candidates[$index][0] ?? null, array_keys($withoutShells)));
            $parts[] = array('source_path' => $sourcePath . '#' . $area, 'slug' => $partSlug, 'title' => $title, 'post_type' => 'wp_template_part', 'parent_source_path' => '', 'entrypoint' => false, 'area' => $area, 'tag_name' => 'div', 'placement' => array_filter(array('kind' => 'shared_shell', 'source_path' => $sourcePath, 'template_slugs' => array_keys($templateSlugs), 'excluded_template_slugs' => array_keys($otherOverrides), 'template_wrappers' => $wrappers), static fn(mixed $value): bool => array() !== $value), 'canonical_block_markup' => $partMarkup, 'metadata' => array(), 'document_metadata' => array('source_context' => array('source_path' => $sourcePath . '#' . $area, 'kind' => 'template_part'), 'title' => $title, 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => array(), 'links' => array(), 'scripts' => array()), 'provenance' => self::shellProvenance($area, 'extracted', 'route_population', array_intersect_key($candidates, $withoutShells), $clusterIdentity), 'reconciliation_identity' => WordPressSitePlan::identity('template-part', $sourcePath . '#' . $area, 'parts/' . $partSlug . '.html'), 'content_hash' => WordPressSitePlan::contentHash($partMarkup)) + (is_array($first['ancestor_context'] ?? null) ? array('ancestor_context' => self::populationAncestorContext($first['ancestor_context'], RouteShellVariants::routeAncestorContexts($pages, array_keys($withoutShells), static fn(int $index): mixed => $candidates[$index][0]['ancestor_context'] ?? null))) : array());
            $beforeShells = array();
            foreach ($withoutShells as $index => $withoutShell) {
                $beforeShells[$pages[$index]['source_path']] = $pages[$index]['canonical_block_markup'];
                $pages[$index]['canonical_block_markup'] = $withoutShell;
                $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($withoutShell);
                $extracted[$index] = true;
            }
            if (null !== $hoist) $runtimeDeclarations = ShellRuntimeBindings::applySharedShellBindingHoist($runtimeDeclarations, $hoist, $sourcePath . '#' . $area);
            if (array() !== $bindings) {
                $runtimeDeclarations = $this->withReanchoredPageBindings($runtimeDeclarations, $beforeShells, array_column(array_intersect_key($pages, $withoutShells), 'canonical_block_markup', 'source_path'));
                foreach ($runtimeDeclarations as &$declaration) unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); unset($declaration);
                $runtimeDeclarations = RuntimeDeclarations::normalizeForComposition($runtimeDeclarations);
            }
            $sources = array_values(array_map(static fn(int $index): string => (string) $pages[$index]['source_path'], array_keys($withoutShells)));
            $diagnostics[] = array('code' => 'wordpress_site_plan_shell_route_population_extracted', 'severity' => 'info', 'message' => "Extracted a {$area} design repeated by several routes as one template part bound to their templates.", 'area' => $area, 'slug' => $partSlug, 'page_count' => count($sources), 'source_paths' => $sources);
        }
        return array('pages' => $pages, 'parts' => $parts, 'diagnostics' => $diagnostics, 'indexes' => $extracted, 'runtime_declarations' => $runtimeDeclarations);
    }

    /**
     * The compiled shell a population part renders on every member route.
     *
     * Source equality settles one presentation for every route: the copy the
     * evidence source compiled. A route whose author selectors retire (an
     * evidence route) cannot render that copy when it names author hooks
     * only: its own compilation carries the shell's presentation as engine
     * carriers and presets instead. A population holding such routes renders
     * their compiled copy, whose carriers follow the part into shared chrome
     * on every member route. The most repeated evidence-route compilation
     * wins, then the first route; null keeps the settled presentation.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<int,array<string,mixed>>> $candidates @param list<int> $indexes
     * @return array<string,mixed>|null
     */
    /**
     * The ancestor context of a part shared by a route population. Routes
     * adopting one chrome design can still have hoisted it out of different
     * ancestors (a page root container named after each page), and rules
     * written for each route's own ancestors styled the chrome on that route.
     * The part keeps every adopting route's ancestor hooks, so those rules
     * follow it to the template instead of only the representative route's.
     *
     * An ancestor class only some adopting routes carry is route state
     * (`#frame.landing`): `route_classes` lists the routes carrying each, so
     * a rule re-anchored onto the part stays on those routes.
     *
     * @param array<string,mixed>|null $context
     * @param array<string,mixed> $routeContexts Each adopting route's ancestor context, by page source path.
     * @return array<string,mixed>|null
     */
    private static function populationAncestorContext(?array $context, array $routeContexts): ?array
    {
        if (!is_array($context)) return $context;
        $classRoutes = array();
        $routes = 0;
        foreach ($routeContexts as $route => $routeContext) {
            if (!is_array($routeContext)) continue;
            ++$routes;
            foreach (array('classes', 'ids') as $kind) {
                $context[$kind] = array_values(array_unique(array_merge((array) ($context[$kind] ?? array()), array_map('strval', (array) ($routeContext[$kind] ?? array())))));
            }
            foreach ((array) ($routeContext['classes'] ?? array()) as $class) $classRoutes[(string) $class][(string) $route] = true;
        }
        $routeClasses = array_map('array_keys', array_filter($classRoutes, static fn(array $carriers): bool => count($carriers) < $routes));
        if (array() !== $routeClasses) $context['route_classes'] = $routeClasses;
        return $context;
    }

    private function populationRepresentative(array $pages, array $candidates, array $indexes, string $area): ?array
    {
        return null;
    }

    /**
     * Point runtime entities and bindings owned by a renamed shared part at
     * its new source path. Composition declarations are materialized before
     * shell binding hoists, so only the moved part's owner changes; the
     * touched declarations drop their derived identity and hashes.
     *
     * Entities another population had already anchored on the old source
     * ({@see anchoredEntities()}) stay where they are: populations resolve
     * under one part slug before each is renamed.
     *
     * @param array<int,array<string,mixed>> $declarations @param array<string,true> $settled
     * @return array<int,array<string,mixed>>
     */
    private static function withMovedEntitySource(array $declarations, string $oldSource, string $newSource, array $settled = array()): array
    {
        foreach ($declarations as &$declaration) {
            if (!isset($declaration['payload']['entities'])) continue;
            foreach ($declaration['payload']['entities'] as &$entity) {
                if (isset($settled[self::anchoredEntityKey($entity)])) continue;
                if (($entity['source_path'] ?? null) === $oldSource) $entity['source_path'] = $newSource;
                foreach ($entity['bindings'] ?? array() as $key => $binding) {
                    if (($binding['source_path'] ?? null) === $oldSource) $entity['bindings'][$key]['source_path'] = $newSource;
                }
            }
            unset($entity, $declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']);
        }
        unset($declaration);
        return $declarations;
    }

    /**
     * The entities each runtime declaration anchors, keyed by owner and
     * identity.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @return array<string,true>
     */
    private static function anchoredEntities(array $declarations): array
    {
        $keys = array();
        foreach ($declarations as $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entity) if (is_array($entity)) $keys[self::anchoredEntityKey($entity)] = true;
        return $keys;
    }

    /** @param array<string,mixed> $entity */
    private static function anchoredEntityKey(array $entity): string
    {
        return (string) ($entity['source_path'] ?? '') . "\0" . (string) ($entity['fallback_identity'] ?? hash('sha256', (string) json_encode($entity['bindings'] ?? array())));
    }

    /**
     * Resolve each translated header population on its own. Document language
     * is not shell identity: translated posts can still carry the original
     * header, so pages join the population with that header, and only the
     * entry population keeps the portable slug. Language parts are placed at
     * the authored position, so no locale's shell reaches unrelated routes.
     *
     * @param array<int,array<string,mixed>> $pages @param array<string,true> $reservedSlugs @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>,reserved_slugs:array<string,true>}
     */
    private function languageHeaderPopulations(array $pages, array $reservedSlugs, array $runtimeDeclarations, array $runtimeEntityRecords, bool $partitionTypes, array $assets): array
    {
        $parts = array(); $diagnostics = array();
        $populations = array();
        $entryIdentity = null;
        foreach ($pages as $index => $page) {
            if (!empty($page['synthetic'])) continue;
            $headers = array_values(array_filter($page['shell_candidates'] ?? array(), static fn(array $candidate): bool => 'header' === $candidate['area']));
            if (1 !== count($headers)) continue;
            $identity = hash('sha256', $headers[0]['identity_markup'] ?? $headers[0]['markup']);
            $populations[$identity][] = $index;
            if (!empty($page['entrypoint'])) $entryIdentity = $identity;
        }
        foreach ($populations as $identity => $indexes) {
            $language = strtolower((string) ($pages[$indexes[0]]['document_metadata']['root_attributes']['lang'] ?? ''));
            $subset = array();
            foreach ($indexes as $index) {
                $subset[$index] = $pages[$index];
                $subset[$index]['shell_candidates'] = array_values(array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $candidate): bool => 'header' === $candidate['area']));
            }
            $populationReserved = $reservedSlugs;
            unset($populationReserved['header']);
            $resolved = $this->populationSharedShells($subset, $populationReserved, $runtimeDeclarations, $runtimeEntityRecords, $partitionTypes, false, $assets);
            $runtimeDeclarations = $resolved['runtime_declarations'];
            $adoptedSources = array();
            foreach ($resolved['pages'] as $index => $page) {
                if ($page['canonical_block_markup'] !== $subset[$index]['canonical_block_markup']) $adoptedSources[] = $page['source_path'];
            }
            // Language parts are placed at the authored position. This
            // avoids installing a locale's shell on unrelated routes.
            $renames = array();
            foreach ($resolved['parts'] as &$part) {
                $old = $part['slug'];
                $slug = $old . ($identity === $entryIdentity ? '' : '-' . explode('-', $language)[0]);
                for ($suffix = 2; isset($reservedSlugs[$slug]); ++$suffix) $slug = $old . '-' . $language . '-' . $suffix;
                $reservedSlugs[$slug] = true;
                $renames[$old] = $slug;
                $oldSource = $part['source_path'];
                $part['slug'] = $slug;
                $part['source_path'] = 'wordpress-site-plan/shared/' . $slug . '#header';
                $part['placement'] = array('kind' => 'inline_shared_shell', 'source_path' => 'wordpress-site-plan/shared/' . $slug, 'source_paths' => $adoptedSources);
                $part['document_metadata']['source_context']['source_path'] = $part['source_path'];
                $part['reconciliation_identity'] = WordPressSitePlan::identity('template-part', $part['source_path'], 'parts/' . $slug . '.html');
                $runtimeDeclarations = self::withMovedEntitySource($runtimeDeclarations, $oldSource, $part['source_path']);
            }
            unset($part);
            foreach ($resolved['pages'] as $index => $page) {
                $markup = $page['canonical_block_markup'];
                foreach ($renames as $old => $slug) {
                    $markup = str_replace('"slug":"' . $old . '"', '"slug":"' . $slug . '"', $markup);
                    if (in_array($page['source_path'], $adoptedSources, true) && !str_contains($markup, '"slug":"' . $slug . '"')) $markup = '<!-- wp:template-part {"slug":"' . $slug . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->' . $markup;
                }
                $page['canonical_block_markup'] = $markup;
                $page['content_hash'] = WordPressSitePlan::contentHash($markup);
                $pages[$index] = $page;
            }
            $runtimeDeclarations = $this->withPopulationAnchoredBindings($runtimeDeclarations, $subset, $pages);
            array_push($parts, ...$resolved['parts']);
            array_push($diagnostics, ...$resolved['diagnostics']);
            $runtimeDeclarations = RuntimeDeclarations::normalizeForComposition($runtimeDeclarations);
        }
        return array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $runtimeDeclarations, 'diagnostics' => $diagnostics, 'reserved_slugs' => $reservedSlugs);
    }

    /**
     * Group the pages' single candidates for one area into semantic clusters,
     * largest first. Builder sites number chrome ids per route
     * (logo-container-75450 versus logo-container-236894), so the cluster key
     * compares canonical identities: unreferenced ids that share a stem
     * across the area's candidates collapse to that stem. Each candidate
     * keeps its own markup for removal and for the emitted part.
     *
     * Rule-match classes are left out of the key
     * ({@see ChromeIdentity::withoutRuleMatchClasses()}); the part is taken
     * from a candidate with the cluster's most common set of them, and
     * carries the source-tag markers of every candidate
     * ({@see ChromeIdentity::sharingSourceTagMarkers()}).
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $applicable @param array<int,true> $unremovable
     * @return array{0:array<int,array<int,array<string,mixed>>>,1:array<int,string>,2:array<string,array<string,mixed>>,3:array<int,string>}
     */
    private function areaClusters(array $pages, array $applicable, string $area, array $unremovable, array $stylesheetIds): array
    {
        $candidates = array(); $clusters = array(); $excluded = array();
        foreach ($applicable as $index => $page) if (!isset($unremovable[$index])) foreach ($page['shell_candidates'] ?? array() as $candidate) if ($area === ($candidate['area'] ?? null)) $candidates[$index][] = $candidate;
        $identityPages = array(); $identityInputs = array(); $sourceMarkups = array();
        foreach ($candidates as $index => $rows) {
            if (1 !== count($rows)) continue;
            $identityPages[] = $index;
            $identityInputs[] = ChromeIdentity::withoutRuleMatchClasses($this->links->withoutShellSelfReferences((string) ($rows[0]['identity_markup'] ?? $rows[0]['markup']), $pages[$index], $pages));
            $sourceMarkups[] = (string) ($rows[0]['markup'] ?? '');
        }
        $clusterIdentities = array_combine($identityPages, RouteShellVariants::canonicalizeRouteNumberedShellIds($identityInputs, $stylesheetIds, $sourceMarkups));
        foreach ($applicable as $index => $page) {
            $rows = $candidates[$index] ?? array();
            if (1 !== count($rows)) { $excluded[$index] = count($rows) > 1 ? 'multiple' : 'missing'; continue; }
            $clusters[hash('sha256', $area . "\0" . $clusterIdentities[$index])]['indexes'][] = $index;
        }
        foreach ($clusters as &$cluster) {
            // The part serves the whole cluster, including routes that select
            // its elements through markers only their own copy carries.
            foreach (array('template_part_markup', 'inline_template_part_markup') as $field) {
                $copies = array();
                foreach ($cluster['indexes'] as $index) if (is_string($candidates[$index][0][$field] ?? null)) $copies[$index] = $candidates[$index][0][$field];
                foreach (ChromeIdentity::sharingSourceTagMarkers($copies) as $index => $markup) $candidates[$index][0][$field] = $markup;
            }
            $common = ChromeIdentity::commonRuleMatchCopies(array_map(static fn(int $index): string => (string) ($candidates[$index][0]['markup'] ?? ''), array_combine($cluster['indexes'], $cluster['indexes'])));
            foreach ($common as $index) {
                $candidate = $candidates[$index][0];
                if (!isset($cluster['candidate']) || (!empty($pages[$index]['entrypoint']) && !empty($candidate['wordmark_route_state'])) || self::prefersScrollStateCarrier($candidate, $cluster['candidate'])) $cluster['candidate'] = $candidate;
            }
            // Source equality can group routes whose own rules paint the shell
            // apart; the part states only the colours all of them show.
            $copies = array_map(static fn(int $index): string => (string) ($candidates[$index][0]['markup'] ?? ''), $cluster['indexes']);
            foreach (array('template_part_markup', 'inline_template_part_markup') as $field) {
                if (is_string($cluster['candidate'][$field] ?? null)) $cluster['candidate'][$field] = RouteVaryingPaint::without($cluster['candidate'][$field], $copies);
            }
        }
        unset($cluster);
        uasort($clusters, static fn(array $left, array $right): int => count($right['indexes']) <=> count($left['indexes']) ?: strcmp($left['candidate']['source_path'], $right['candidate']['source_path']));
        return array($candidates, $clusterIdentities, $clusters, $excluded);
    }

    /**
     * Resolve post-type populations the dominant cluster never reaches on
     * their own. Types represented in the dominant cluster remain one
     * population and retain the site's portable header/footer part slugs.
     *
     * @param array<int,array<string,mixed>> $pages @param array<string,array<int,int>> $types @param array<string,mixed> $cluster @param array<string,true> $reservedSlugs @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>}
     */
    private function typePopulations(array $pages, array $types, array $cluster, string $area, array $reservedSlugs, array $runtimeDeclarations, array $runtimeEntityRecords, array $assets): array
    {
        $parts = array(); $diagnostics = array();
        $dominantIndexes = array();
        foreach ($types as $type => $indexes) {
            if (array() === array_intersect($indexes, $cluster['indexes'])) continue;
            array_push($dominantIndexes, ...$indexes);
            unset($types[$type]);
        }
        $types = array('' => $dominantIndexes) + $types;
        foreach ($types as $type => $indexes) {
            $dominant = '' === $type;
            $subset = array();
            foreach ($indexes as $index) {
                $subset[$index] = $pages[$index];
                $subset[$index]['shell_candidates'] = array_values(array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $candidate): bool => $area === $candidate['area']));
            }
            $settled = self::anchoredEntities($runtimeDeclarations);
            $resolved = $this->populationSharedShells($subset, $reservedSlugs, $runtimeDeclarations, $runtimeEntityRecords, false, true, $assets);
            // The dominant part's report names every route whose source lacks
            // the area, also those of the other types.
            if ($dominant) foreach ($resolved['diagnostics'] as &$diagnostic) if (isset($diagnostic['exclusions'])) {
                foreach (array_diff_key($pages, $subset) as $page) if (empty($page['synthetic']) && !in_array($area, array_column($page['shell_candidates'] ?? array(), 'area'), true)) $diagnostic['exclusions'][] = array('source_path' => $page['source_path'], 'reason' => 'missing');
            }
            unset($diagnostic);
            $renames = array();
            $runtimeDeclarations = $resolved['runtime_declarations'];
            foreach ($resolved['parts'] as &$part) {
                $oldSlug = $part['slug'];
                $baseSlug = $dominant ? $oldSlug : $oldSlug . '-' . $type;
                $slug = $baseSlug;
                for ($suffix = 2; isset($reservedSlugs[$slug]); ++$suffix) $slug = $baseSlug . '-' . $suffix;
                $renames[$oldSlug] = $slug;
                $oldSource = $part['source_path'];
                $part['slug'] = $slug;
                $part['source_path'] = 'wordpress-site-plan/shared/' . $slug . '#' . $area;
                $part['placement']['source_path'] = 'wordpress-site-plan/shared/' . $slug;
                $part['document_metadata']['source_context']['source_path'] = $part['source_path'];
                $part['reconciliation_identity'] = WordPressSitePlan::identity('template-part', $part['source_path'], 'parts/' . $slug . '.html');
                if (in_array($part['placement']['kind'], array('shared_shell', 'entry_shell'), true)) {
                    $allowed = $dominant
                        ? array_merge(WordPressSitePlan::NATIVE_QUERY_TEMPLATE_SLUGS, array_values(array_unique(array_map(static fn(array $page): string => 'page' === $page['post_type'] ? 'page' : 'single', $subset))))
                        : array('page' === $type ? 'page' : 'single');
                    if (array_filter($subset, static fn(array $page): bool => !empty($page['entrypoint']))) $allowed[] = 'front-page';
                    if (array() !== array_intersect($indexes, $cluster['indexes'])) $allowed = array_merge($allowed, WordPressSitePlan::NATIVE_QUERY_TEMPLATE_SLUGS);
                    $part['placement']['template_slugs'] = array_values(array_intersect($part['placement']['template_slugs'] ?? array(), $allowed));
                    $populationTypes = array_values(array_unique(array_column($subset, 'post_type')));
                    // A dominant shell can serve several singular post types.
                    // Keep the whole population when binding route overrides.
                    unset($part['placement']['post_type']);
                    $part['placement']['post_types'] = $populationTypes;
                }
                $runtimeDeclarations = self::withMovedEntitySource($runtimeDeclarations, $oldSource, $part['source_path'], $settled);
            }
            unset($part);
            foreach ($resolved['pages'] as $index => $page) {
                $page['shell_candidates'] = array_values(array_filter($pages[$index]['shell_candidates'] ?? array(), static fn(array $candidate): bool => $area !== $candidate['area']));
                foreach ($renames as $oldSlug => $slug) $page['canonical_block_markup'] = str_replace('"slug":"' . $oldSlug . '"', '"slug":"' . $slug . '"', $page['canonical_block_markup']);
                $page['content_hash'] = WordPressSitePlan::contentHash($page['canonical_block_markup']);
                $pages[$index] = $page;
            }
            $runtimeDeclarations = $this->withPopulationAnchoredBindings($runtimeDeclarations, $subset, $pages);
            array_push($parts, ...$resolved['parts']);
            array_push($diagnostics, ...$resolved['diagnostics']);
            $runtimeDeclarations = RuntimeDeclarations::normalizeForComposition($runtimeDeclarations);
        }
        return array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $runtimeDeclarations, 'diagnostics' => $diagnostics);
    }

    /**
     * Shared ownership does not imply detached placement. When any occurrence
     * is nested, bind every occurrence at its source position and leave
     * route-owned ancestors and sibling order intact. A single document's
     * newly recognized page-edge landmark belongs in every template;
     * established multi-route layout bindings stay put. A heterogeneous
     * responsive bundle has its own visibility owner, so nesting it beneath
     * one viewport would hide the other; those keep the partition contract.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $applicable @param array<int,int> $clusterIndexes @param array<int,array<int,array<string,mixed>>> $candidates
     */
    private function sharesInlineShell(array $pages, array $applicable, array $clusterIndexes, array $candidates, string $area): bool
    {
        $inlineShell = (bool) array_filter($clusterIndexes, fn(int $index): bool => (count($applicable) > 1 || empty($candidates[$index][0]['document_edge'])) && $this->hasLayoutAncestor($this->discovery->markupIndex($pages[$index]['canonical_block_markup']), $candidates[$index][0], $area));
        foreach ($clusterIndexes as $index) {
            if (!empty($candidates[$index][0]['device_document_bundle'])) return false;
            $variants = $this->scopedVariantLandmarks($pages[$index]['canonical_block_markup'], $area);
            if (!is_array($variants) || count($variants) < 2) continue;
            $variantIdentities = array();
            foreach ($variants as $rows) $variantIdentities = array_merge($variantIdentities, array_column($rows, 'identity_markup'));
            // Device documents are independent detection roots, not authored
            // layout ancestors. Even equal variants must move together under
            // their visibility scopes rather than leave references in content.
            if (count(array_unique($variantIdentities)) > 1 || str_contains($pages[$index]['canonical_block_markup'], CaptureEvidence::DOCUMENT_SCOPE)) return false;
        }
        return $inlineShell;
    }

    /**
     * A wrapper whose only content is chrome moves to that route's template
     * around the shared part. Keep its authored attributes per route; another
     * page may render the same part unwrapped.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $applicable @param array<int,int> $clusterIndexes @param array<int,array<int,array<string,mixed>>> $candidates @param array<int,string> $withoutShells
     * @return array{0:array<string,array{opening:string,closing:string}>,1:array<int,string>}
     */
    private function templateChromeWrappers(array $pages, array $applicable, array $clusterIndexes, array $candidates, string $area, bool $inlineShell, array $withoutShells): array
    {
        $templateWrappers = array();
        $pageWrappers = array();
        foreach ($clusterIndexes as $index) {
            if ($inlineShell) continue;
            if (empty($candidates[$index][0]['nested_shell']) || array() !== ($candidates[$index][0]['additional_ranges'] ?? array())) continue;
            $ranges = $this->nestedShellRanges($pages[$index]['canonical_block_markup'], $candidates[$index][0], $area);
            if (1 !== count($ranges)) continue;
            $wrapper = ShellCandidateDiscovery::soleChromeWrapper($pages[$index]['canonical_block_markup'], $ranges[0]);
            if (null === $wrapper) continue;
            $slug = TemplateSlugs::forPage($pages[$index]);
            $templateWrappers[$slug] = array('opening' => $wrapper['opening'], 'closing' => $wrapper['closing']);
            if ('page' === ($pages[$index]['post_type'] ?? null) && empty($pages[$index]['entrypoint'])) $pageWrappers[$index] = $templateWrappers[$slug];
            $withoutShells[$index] = $wrapper['page'];
        }
        $innerPages = array_filter($applicable, static fn(array $page): bool => 'page' === ($page['post_type'] ?? null) && empty($page['entrypoint']));
        if (array() !== $innerPages && count($pageWrappers) === count($innerPages) && 1 === count(array_unique(array_map('serialize', $pageWrappers)))) $templateWrappers['page'] = reset($pageWrappers);
        return array($templateWrappers, $withoutShells);
    }

    /**
     * Runtime entity bindings anchored inside each route's shell. The flag is
     * true when a binding blocks the move; the refs found so far still name
     * the retained route.
     *
     * @param array<int,array<string,mixed>> $runtimeDeclarations @param array<int,array<string,mixed>> $pages @param array<int,int> $clusterIndexes @param array<int,array<int,array<string,mixed>>> $candidates
     * @return array{0:array<int,mixed>,1:bool}
     */
    private function shellBindings(array $runtimeDeclarations, array $pages, array $clusterIndexes, array $candidates, string $area): array
    {
        $shellBindings = array();
        foreach ($clusterIndexes as $index) {
            $page = $pages[$index];
            $candidate = $candidates[$index][0];
            $legacyContentRange = $candidate['legacy_content_range'] ?? null;
            if (is_array($legacyContentRange)) {
                if ($this->shellContainsRuntimeBindingOutsideRange($runtimeDeclarations, $page, $legacyContentRange['offset'], $legacyContentRange['length'])) {
                    return array($shellBindings, true);
                }
                continue;
            }
            $found = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, $this->nestedShellRanges($page['canonical_block_markup'], $candidate, $area));
            if ($found['blocked']) {
                return array($shellBindings, true);
            }
            if (array() !== $found['refs']) $shellBindings[$index] = $found['refs'];
        }
        return array($shellBindings, false);
    }

    /**
     * Routes whose chrome differs only in where its internal links point
     * (the home page links its own sections as `#about` and leaves out its
     * own nav item; inner pages link `/` and `/#about`) keep that chrome
     * page-owned, but it is still one site design. Templates with no source
     * route (404, search, archives, plugin templates that include the theme's
     * header and footer parts) get it from an inner route, whose links already
     * leave the page they sit on. The part binds only to native templates no
     * source route renders, so no page shows it next to its own copy. Chrome
     * that differs in anything else (text, external URLs, ids, classes,
     * styles) is route content, and native templates stay without it.
     *
     * @param array<string,array<string,mixed>> $clusters
     * @param array<int,string> $identities
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $applicable
     * @param array<int,list<array<string,mixed>>> $candidates
     * @return array<string,mixed>|null
     */
    private function nativeTemplateShell(array $clusters, array $identities, array $pages, array $applicable, string $area, string $partSlug, array $candidates): ?array
    {
        if (array() === $clusters) return null;
        $designs = array();
        foreach ($clusters as $cluster) $designs[self::withoutInternalLinkTargets((string) ($identities[$cluster['indexes'][0]] ?? ''))] = true;
        if (1 !== count($designs)) return null;
        $size = count(reset($clusters)['indexes']);
        $donor = null;
        foreach ($clusters as $identity => $cluster) {
            if (count($cluster['indexes']) < $size) break;
            $inner = array_values(array_filter($cluster['indexes'], static fn(int $index): bool => empty($pages[$index]['entrypoint'])));
            if (array() === $inner) continue;
            $donor = array('identity' => $identity, 'index' => $inner[0], 'indexes' => $cluster['indexes']);
            break;
        }
        if (null === $donor) return null;
        $candidate = $candidates[$donor['index']][0];
        $routeTemplates = array();
        foreach ($applicable as $page) $routeTemplates[] = TemplateSlugs::genericForPage($page, array());
        $templateSlugs = array_values(array_diff(WordPressSitePlan::NATIVE_QUERY_TEMPLATE_SLUGS, $routeTemplates));
        if (array() === $templateSlugs || !is_string($candidate['template_part_markup'] ?? null)) return null;
        $sourcePath = (string) $pages[$donor['index']]['source_path'];
        $markup = self::detachedPartMarkup($candidate, array_map(static fn(int $index): mixed => $candidates[$index][0] ?? null, $donor['indexes']));
        return array('source_path' => 'wordpress-site-plan/shared/' . $partSlug . '#' . $area, 'slug' => $partSlug, 'title' => ucfirst($area), 'post_type' => 'wp_template_part', 'parent_source_path' => '', 'entrypoint' => false, 'area' => $area, 'tag_name' => 'div', 'placement' => array('kind' => 'shared_shell', 'source_path' => $sourcePath, 'template_slugs' => $templateSlugs), 'canonical_block_markup' => $markup, 'metadata' => array(), 'document_metadata' => array('source_context' => array('source_path' => 'wordpress-site-plan/shared/' . $partSlug . '#' . $area, 'kind' => 'template_part'), 'title' => ucfirst($area), 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => array(), 'links' => array(), 'scripts' => array()), 'provenance' => self::shellProvenance($area, 'extracted', 'native_template_fallback', array_intersect_key($candidates, array_flip($donor['indexes'])), $donor['identity']), 'reconciliation_identity' => WordPressSitePlan::identity('template-part', 'wordpress-site-plan/shared/' . $partSlug . '#' . $area, 'parts/' . $partSlug . '.html'), 'content_hash' => WordPressSitePlan::contentHash($markup)) + (is_array($candidate['ancestor_context'] ?? null) ? array('ancestor_context' => $candidate['ancestor_context']) : array());
    }

    /** Whether a shell candidate is its page's header or footer landmark: at the top level, or nested outside any content region. @param array<string,mixed> $candidate */
    private static function isPageLandmark(array $candidate, string $area): bool
    {
        if (!empty($candidate['nested_shell']) && empty($candidate['page_landmark'])) return false;
        $tokens = (new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) ($candidate['markup'] ?? '')))->tokens();
        $attrs = json_decode($tokens[0]['attributes'] ?? '', true);
        return $area === ShellLandmarkPolicy::landmarkKind((string) ($attrs['tagName'] ?? ''));
    }

    /**
     * Whether a tied entry shell is the other route's design (equal apart from
     * internal link targets) but links in-page fragments (`#about`) the other
     * route's copy does not, so it cannot render on other routes.
     */
    private static function linksInPlace(string $entry, string $other): bool
    {
        $fragments = static fn(string $markup): int => (int) preg_match_all('~(?:\bhref="|"url":")#[^"]+"~', str_replace('\\/', '/', $markup));
        return self::withoutInternalLinkTargets($entry) === self::withoutInternalLinkTargets($other) && 0 < $fragments($entry) && 0 === $fragments($other);
    }

    /** Shell identity markup without the route state of its internal links. */
    private static function withoutInternalLinkTargets(string $markup): string
    {
        $internal = '(?:#|/(?!/)|\.\.?/)[^"]*';
        $markup = (string) preg_replace('~<!-- wp:navigation-link \{(?:(?!-->).)*?"url":"' . $internal . '"(?:(?!-->).)*?/-->~s', '', str_replace('\\/', '/', $markup));
        return (string) preg_replace(array('~\bhref="' . $internal . '"~', '~"url":"' . $internal . '"~'), array('href=""', '"url":""'), $markup);
    }

    /**
     * Move the layout frame around an in-place shared header/footer out of the
     * page and into the route's template.
     *
     * An inline shell stays at its source position, so the page content held
     * the app wrapper, the header and footer references and every sibling of
     * the main content. Here the page keeps only the blocks that sit between
     * the header and the footer. The wrapper, the references and the
     * surrounding chrome become the template, with post-content in the gap. The
     * template renders the same block tree as before, so the front end keeps
     * its heights and positions. The post-content wrapper element is dropped
     * at render time for the same reason (see the marker class).
     *
     * A page is left alone when the split is not clearly safe: no main content
     * between the shells, a main landmark inside the frame, a second reference,
     * or a runtime binding anchored in the frame. A page with no heading or
     * main landmark still splits when it leads, at the top level, with the
     * exact header opening that another route's heading or main proves.
     *
     * A native archive is left alone too: its captured markup becomes its own
     * template, with no post-content slot to frame, so a hoisted wrapper would
     * be lost with the page template it moved to.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $runtimeDeclarations
     * @param array<int,array<string,mixed>> $assets Stylesheets that prove an entry route's out-of-flow blocks can leave the view.
     * @param array<int,string> $archiveSources Source paths of native archives.
     * @return array{pages:array<int,array<string,mixed>>,frames:array<string,array{opening:string,closing:string,shells:array<int,string>,main?:array{opening:string,closing:string}}>,generic_source:?string}
     */
    public function hoistInlineShellFrames(array $pages, array $parts, array $runtimeDeclarations, array $assets = array(), array $archiveSources = array()): array
    {
        $areas = array();
        foreach ($parts as $part) if ('inline_shared_shell' === ($part['placement']['kind'] ?? null) && in_array($part['area'] ?? null, array('header', 'footer'), true)) $areas[(string) $part['slug']] = (string) $part['area'];
        if (array() === $areas) return $this->hoistPageMainFrames($pages, array(), null, $parts, $runtimeDeclarations, $archiveSources);
        $lift = new NestedFooterLift($assets, array_column($parts, 'canonical_block_markup', 'slug'));
        foreach ($pages as $index => $page) {
            if (!empty($page['synthetic'])) continue;
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            $frame = $this->shellFrame($markup, $areas);
            $lifted = null === $frame ? null : $lift->lift($markup, strlen($markup) - strlen($frame['closing']), $areas, $page);
            // The lift is kept when the page still has a frame, and no binding
            // is anchored on the wrappers whose range it changes.
            if (null === $lifted || null === $this->shellFrame($lifted['markup'], $areas)) continue;
            $found = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, array($lifted['wrapper']));
            if ($found['blocked'] || array() !== $found['refs']) continue;
            $pages[$index]['canonical_block_markup'] = $lifted['markup'];
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($lifted['markup']);
        }
        // Without a heading/main landmark, repeated wrapper structure can
        // still prove the content boundary. Require the exact frame on every
        // route that references the same parts; a route-specific chain retains
        // in-place transport. A route with a header of its own, in its content
        // or as a part only it renders, says nothing about the others' frame.
        $invariant = array();
        $rendered = array();
        foreach ($pages as $index => $page) {
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            if (!empty($page['synthetic']) || !preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $markup, $slugs) || array() === ($shells = array_intersect_key($areas, array_flip($slugs[1])))) continue;
            $rendered[$index] = $shells;
            $candidate = $this->shellFrame($markup, $areas, true);
            if (null !== $candidate) $invariant[$index] = self::withContentDialogs($candidate);
        }
        // Which part a route puts in the frame (a header variant of its own) is
        // not a difference of the frame.
        $identity = static fn(array $frame): string => (string) preg_replace_callback('/"slug":"([^"]+)"/', static fn(array $match): string => isset($areas[$match[1]]) ? '"slug":"' . $areas[$match[1]] . '"' : $match[0], RouteShellVariants::frameIdentity($frame));
        $identities = array_map($identity, $invariant);
        $invariant = array_filter($invariant, static function (int $index) use ($identities, $rendered): bool {
            $same = array_keys($identities, $identities[$index], true);
            $shells = array_replace(...array_map(static fn(int $route): array => $rendered[$route], $same));
            return count($same) >= 2 && array() === array_filter(array_diff_key($rendered, array_flip($same)), static fn(array $other): bool => array() !== array_intersect_key($other, $shells));
        }, ARRAY_FILTER_USE_KEY);
        // A header that some routes render bare at the top level and others
        // inside a wrapper is inline only because of that wrapper. On those
        // routes the header leading the page or its sole-child wrapper chain
        // bounds the content, as it does when a top-level header leaves pages.
        $placements = array();
        foreach ($pages as $page) {
            if (!empty($page['synthetic'])) continue;
            foreach (ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) ($page['canonical_block_markup'] ?? ''))) as $node) {
                if ('template-part' === $node['name'] && preg_match('/"slug":"([^"]+)"/', $node['attributes'], $match) && 'header' === ($areas[$match[1]] ?? null)) $placements[$match[1]][null === $node['parent'] ? 'bare' : 'wrapped'] = true;
            }
        }
        $mixedHeaders = array_keys(array_filter($placements, static fn(array $kinds): bool => 2 === count($kinds)));
        $archives = array_fill_keys($archiveSources, true);
        $frames = array();
        $split = array();
        $provenOpenings = array();
        $unproven = array();
        foreach ($pages as $index => $page) {
            if (!empty($page['synthetic']) || isset($archives[$page['source_path'] ?? ''])) continue;
            $leadingHeader = (bool) array_filter($mixedHeaders, static fn(string $slug): bool => str_contains((string) ($page['canonical_block_markup'] ?? ''), '"slug":"' . $slug . '"'));
            $frame = $this->shellFrame((string) ($page['canonical_block_markup'] ?? ''), $areas, false, true, $leadingHeader);
            $frame = null === $frame ? ($invariant[$index] ?? null) : self::withContentDialogs($frame);
            if (null === $frame) {
                $unproven[$index] = $page;
                continue;
            }
            $found = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, $frame['ranges']);
            // A route-owned footer with a runtime binding stays page content;
            // the header frame can still move without it.
            if (($found['blocked'] || array() !== $found['refs']) && !empty($frame['route_footer'])) {
                $frame = $this->shellFrame((string) $page['canonical_block_markup'], $areas, false, false, $leadingHeader);
                if (null === $frame) continue;
                $frame = self::withContentDialogs($frame);
                $found = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, $frame['ranges']);
            }
            if ($found['blocked'] || array() !== $found['refs']) continue;
            if (1 === preg_match('/<h1\b/i', $frame['content']) || ShellCandidateDiscovery::containsMainLandmark($frame['content'])) $provenOpenings[$frame['opening']] = true;
            unset($frame['route_footer'], $frame['ranges']);
            $split[$index] = $frame;
        }
        // A page with neither landmark nor heading that leads, at the top
        // level, with the exact opening another route's heading or main proved
        // has the same content boundary. Its later blocks all stay content.
        foreach ($unproven as $index => $page) {
            $frame = $this->shellFrame((string) ($page['canonical_block_markup'] ?? ''), $areas, false, true, true);
            if (null === $frame || '' !== trim($frame['closing']) || !isset($provenOpenings[$frame['opening']])) continue;
            $found = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, array(array('offset' => 0, 'length' => strlen($frame['opening']))));
            if ($found['blocked'] || array() !== $found['refs']) continue;
            $split[$index] = $frame;
        }
        ksort($split);
        $split = $this->discovery->closedDialogTails->withRouteDialogsInContent($split);
        $split = RouteShellVariants::withoutRouteListViewNames($split);
        // Frames that differ only by each route's own container identity are
        // one layout; RouteFrameIdentities::stylesheets() follows the rename.
        ['frames' => $split, 'aliases' => $routeAliases, 'boxes' => $sharedBoxes] = RouteFrameIdentities::shared($split, $pages, $parts, $assets);
        // The generic page template carries the frame most inner pages share in
        // structure (compared without per-document marker seeds and dialog ids),
        // so a page made later in WordPress gets the site chrome. Its marker
        // rules are site-wide chrome rules, so any page of that shape can use it.
        // A page with another structure, or none, gets a route template.
        $inner = array_filter($pages, static fn(array $page): bool => 'page' === ($page['post_type'] ?? null) && empty($page['entrypoint']) && empty($page['synthetic']));
        // A frame around a route's own variant of an area the generic page
        // template already binds as a shared part is that route's alone.
        $boundAreas = array();
        foreach ($parts as $part) if ('shared_shell' === ($part['placement']['kind'] ?? null) && in_array('page', $part['placement']['template_slugs'] ?? array(), true)) $boundAreas[(string) ($part['area'] ?? '')] = true;
        // So is a frame around a part only that route renders as its own
        // variant of the area: other pages render the site part instead.
        $routeVariants = array();
        foreach ($parts as $part) if (isset($areas[(string) $part['slug']]) && 'route_variant' === ($part['provenance']['reason'] ?? null) && 1 === count($part['placement']['source_paths'] ?? array())) $routeVariants[(string) $part['slug']] = true;
        $groups = array();
        foreach (array_intersect_key($split, $inner) as $index => $frame) {
            preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $frame['opening'] . $frame['closing'], $slugs);
            foreach ($slugs[1] as $slug) if (isset($areas[$slug]) && (isset($boundAreas[$areas[$slug]]) || isset($routeVariants[$slug]))) continue 2;
            $groups[RouteShellVariants::frameIdentity($frame)][] = $index;
        }
        $generic = null;
        // A header written after the content is that route's own order: a new
        // page takes such a frame only when no page leads with its header.
        $leadsWithHeader = static fn(array $indexes): bool => array() === array_filter($areas, static fn(string $area, string $slug): bool => 'header' === $area && str_contains($split[$indexes[0]]['closing'], '"slug":"' . $slug . '"'), ARRAY_FILTER_USE_BOTH);
        // Several routes can share a frame around their own variant of an area.
        // The site part is the one most captured routes render, posts and the
        // entry included. A new page takes a frame that holds only site parts
        // when some page has one, however many pages share a variant's frame.
        $routeCounts = array();
        foreach ($parts as $part) if (isset($areas[(string) $part['slug']])) $routeCounts[$areas[(string) $part['slug']]][(string) $part['slug']] = count($part['placement']['source_paths'] ?? array());
        $variantSlugs = array();
        foreach ($routeCounts as $counts) foreach ($counts as $slug => $count) if ($count < max($counts)) $variantSlugs[] = (string) $slug;
        $rendersSiteParts = static fn(array $indexes): bool => array() === array_filter($variantSlugs, static fn(string $slug): bool => str_contains($split[$indexes[0]]['opening'] . $split[$indexes[0]]['closing'], '"slug":"' . $slug . '"'));
        $rank = static fn(array $indexes): array => array($leadsWithHeader($indexes), $rendersSiteParts($indexes), count($indexes));
        foreach ($groups as $indexes) if (null === $generic || $rank($indexes) > $rank($generic)) $generic = $indexes;
        $genericSource = null !== $generic ? (string) $pages[$generic[0]]['source_path'] : null;
        $generic = null !== $generic ? $split[$generic[0]] : null;
        $postGroups = array();
        foreach ($split as $index => $frame) if ('post' === $pages[$index]['post_type']) $postGroups[RouteShellVariants::frameIdentity($frame)][] = $index;
        $postGeneric = null;
        foreach ($postGroups as $indexes) if (null === $postGeneric || count($indexes) > count($postGeneric)) $postGeneric = $indexes;
        $postCount = count(array_filter($pages, static fn(array $page): bool => empty($page['synthetic']) && 'post' === $page['post_type']));
        $splitPostCount = array_sum(array_map('count', $postGroups));
        $postFrame = null !== $postGeneric && $postCount === $splitPostCount ? $split[$postGeneric[0]] : null;
        // Partition every assigned lifecycle by frame, not just same-slug
        // overrides. A shared key must never let the last cluster overwrite
        // another route's header/footer. Identical overrides are shared later.
        $excludedTemplates = array();
        foreach ($parts as $part) foreach ($part['placement']['excluded_template_slugs'] ?? array() as $slug) $excludedTemplates[$slug] = true;
        $assigned = array_filter(array('page' => $generic, 'single' => $postFrame));
        foreach ($split as $index => $frame) {
            $page = $pages[$index];
            $routeKey = TemplateSlugs::forPage($page);
            $slug = !empty($page['entrypoint']) ? 'front-page' : ($page['route_template'] ?? (isset($inner[$index]) && null !== $generic ? 'page' : ('post' === $page['post_type'] && null !== $postFrame ? 'single' : $routeKey)));
            // Exclusions already require a route override. Its content may be
            // stripped only when that override receives the captured frame.
            if (isset($excludedTemplates[$routeKey])) $slug = $routeKey;
            if (isset($assigned[$slug]) && RouteShellVariants::frameIdentity($assigned[$slug]) !== RouteShellVariants::frameIdentity($frame)) {
                $slug = TemplateSlugs::forPage(array_diff_key($page, array('route_template' => true)));
                $pages[$index]['route_template'] = $slug;
                $pages[$index]['metadata']['post_meta']['_wp_page_template'] = $slug;
            }
            $assigned[$slug] = $frame;
            preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $frame['opening'] . $frame['closing'], $slugs);
            $frames[$slug] = array('opening' => $frame['opening'], 'closing' => $frame['closing'], 'shells' => array_values(array_unique($slugs[1])));
            $pages[$index]['canonical_block_markup'] = $frame['content'];
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($frame['content']);
        }
        if (null !== $generic && !isset($frames['page'])) {
            preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $generic['opening'] . $generic['closing'], $slugs);
            $frames['page'] = array('opening' => $generic['opening'], 'closing' => $generic['closing'], 'shells' => array_values(array_unique($slugs[1])));
        }
        // Use the shared cluster rather than entry-only wrappers or an
        // incomplete entry frame. Preserve a distinct entry cluster (for
        // example another language) when it owns different shared parts.
        $fallback = $frames['front-page'] ?? $frames['page'] ?? null;
        // The entry frame is a distinct cluster (another language) only when
        // another route renders the same parts; with its own header variant
        // or footer it is the entry route's alone.
        $entryCluster = false;
        foreach ($frames as $slug => $frame) {
            if ('front-page' !== $slug && isset($frames['front-page']) && array() === array_diff($frame['shells'], $frames['front-page']['shells']) && array() === array_diff($frames['front-page']['shells'], $frame['shells'])) $entryCluster = true;
        }
        if (isset($frames['page']) && (!$entryCluster || array() === array_diff($fallback['shells'] ?? array(), $frames['page']['shells']))) {
            $fallback = $frames['page'];
        }
        // The entry route's own variant of an area that a shared part already
        // binds on the fallback templates is that route's alone.
        $fallbackBound = array();
        foreach ($parts as $part) if ('shared_shell' === ($part['placement']['kind'] ?? null) && in_array('index', $part['placement']['template_slugs'] ?? array(), true)) $fallbackBound[(string) ($part['area'] ?? '')] = true;
        foreach ($fallback['shells'] ?? array() as $slug) {
            if (isset($areas[$slug], $fallbackBound[$areas[$slug]])) { $fallback = $fallback === ($frames['page'] ?? null) ? null : ($frames['page'] ?? null); break; }
        }
        // An entry route whose frame cannot move keeps its chrome in its own
        // content. When the frame holds both shells in one body-level view
        // beside blocks of the route's own (an app view with forms, dialogs),
        // that view alone is still the site frame of every other template.
        $entry = null;
        foreach ($pages as $index => $page) if (!empty($page['entrypoint']) && empty($page['synthetic']) && !isset($split[$index])) $entry = $index;
        // The entry route renders that frame too when its own blocks beside
        // the view render the same from inside the view's content gap.
        if (null === $fallback && null !== $entry && null !== ($view = $this->viewFrame($pages[$entry], $areas, $runtimeDeclarations, $parts))) {
            $fallback = array_diff_key($view, array('segments' => true));
            $frames['front-page'] = array('opening' => '', 'closing' => '', 'shells' => array());
            $partMarkup = array();
            foreach ($parts as $part) $partMarkup[(string) ($part['slug'] ?? '')] = (string) ($part['canonical_block_markup'] ?? '');
            if (OutOfFlowSiblings::movable($view['segments'], $partMarkup, $assets, $pages[$entry])) {
                $content = $view['segments']['leading'] . $view['segments']['content'] . $view['segments']['trailing'];
                $frames['front-page'] = $fallback;
                $pages[$entry]['canonical_block_markup'] = $content;
                $pages[$entry]['content_hash'] = WordPressSitePlan::contentHash($content);
            }
        }
        if (null !== $fallback) {
            // The entry route's hero media around its header is that route's
            // own; front-page keeps it, the generic templates do not.
            if ($fallback !== ($frames['page'] ?? null)) $fallback = self::withoutRouteMedia($fallback);
            $hasCapturedPosts = (bool) array_filter($pages, static fn(array $page): bool => 'post' === ($page['post_type'] ?? null));
            foreach (array('single', 'index', 'archive', 'search', '404') as $slug) {
                // Captured posts retain occurrence-owned chrome in their layout.
                if ('single' === $slug && $hasCapturedPosts) continue;
                $frames[$slug] = $fallback;
            }
            // With no inner route framed by the site parts (a single page, or
            // inner routes that render their own variants or no shell), the
            // generic page template still renders the site frame.
            if (!isset($frames['page']) && null === $generic) {
                $frames['page'] = $fallback;
                $genericSource = (string) $pages[array_key_first($split) ?? $entry]['source_path'];
            }
        }
        // A page that keeps its chrome in its own content must not also get the
        // generic frame, so it renders through a plain route template.
        if (isset($frames['page'])) foreach ($inner as $index => $page) if (!isset($split[$index])) $frames[TemplateSlugs::forPage($page)] = array('opening' => '', 'closing' => '', 'shells' => array());
        return $this->hoistPageMainFrames($pages, $frames, $genericSource, $parts, $runtimeDeclarations, $archiveSources)
            + array('route_aliases' => $routeAliases, 'shared_boxes' => $sharedBoxes);
    }

    /**
     * Wrap the existing frame's content gap in a page-wide main. Choose the
     * opening independently for each page template, after the shell layout
     * is settled, so page mains never become the fallback for posts or archives.
     * The main stays beside the frame's own markup: later passes that move the
     * frame's chrome into parts then edit one copy, which the templates of
     * captured pages (inside the main) and of new pages (without it) share.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,array{opening:string,closing:string,shells:array<int,string>}> $frames
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,string> $archiveSources
     * @return array{pages:array<int,array<string,mixed>>,frames:array<string,array{opening:string,closing:string,shells:array<int,string>,main?:array{opening:string,closing:string}}>,generic_source:?string}
     */
    private function hoistPageMainFrames(array $pages, array $frames, ?string $genericSource, array $parts, array $declarations, array $archiveSources): array
    {
        $plain = array('opening' => '', 'closing' => '', 'shells' => array());
        $overrides = TemplateSlugs::overrides($parts, array_keys($frames));
        $groups = array();
        $wrappers = array();
        $slugs = array();
        $markups = array();
        foreach ($pages as $index => $page) {
            if ('page' !== ($page['post_type'] ?? null) || !empty($page['synthetic']) || in_array($page['source_path'], $archiveSources, true)) continue;
            $route = TemplateSlugs::forPage($page);
            $entry = !empty($page['entrypoint']);
            $slug = $entry || isset($overrides[$route]) || isset($page['route_template']) ? $route : 'page';
            $base = $frames[$slug] ?? $plain;
            if (ShellCandidateDiscovery::containsMainLandmark($base['opening'])) continue;
            $slugs[$index] = $slug;
            $markups[$index] = (string) $page['canonical_block_markup'];
        }
        foreach (PageMainFrame::sharedSplits($markups) as $index => $wrapper) {
            $page = $pages[$index];
            $slug = $slugs[$index];
            if (null !== $wrapper) {
                $found = $this->bindings->runtimeBindingsInRanges($declarations, $page, $wrapper['ranges'], true);
                if ($found['blocked'] || array() !== $found['refs']) $wrapper = null;
            }
            $wrappers[$index] = $wrapper;
            // Unlike shell frame identities, page main anchors and authored
            // classes must agree; they identify the content and its styles.
            $groups[$slug][null === $wrapper ? '' : $wrapper['opening'] . "\0" . $wrapper['closing']][] = $index;
        }
        foreach ($groups as $slug => $openings) {
            $base = $frames[$slug] ?? $plain;
            $winner = '';
            foreach ($openings as $key => $indexes) if (count($indexes) > count($openings[$winner] ?? array())) $winner = $key;
            if ('' === $winner) continue;
            foreach ($openings as $key => $indexes) foreach ($indexes as $index) {
                $target = $slug;
                if ($key !== $winner) {
                    $target = TemplateSlugs::forPage(array_diff_key($pages[$index], array('route_template' => true)));
                    $pages[$index]['route_template'] = $target;
                    $pages[$index]['metadata']['post_meta']['_wp_page_template'] = $target;
                }
                $wrapper = $wrappers[$index];
                $frames[$target] = $base;
                if (null === $wrapper) continue;
                $main = array('opening' => $wrapper['opening'], 'closing' => $wrapper['closing']);
                $frames[$target]['main'] = $main;
                $content = $wrapper['content'];
                $pages[$index]['canonical_block_markup'] = $content;
                $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($content);
                if ('page' === $target && $index === $openings[$winner][0]) $genericSource = (string) $pages[$index]['source_path'];
                // If no captured inner page uses page.html, the entry can
                // lend its main to pages authored after the import.
                if ('front-page' === $target && !isset($groups['page']) && !ShellCandidateDiscovery::containsMainLandmark($frames['page']['opening'] ?? '')) {
                    $frames['page'] ??= $plain;
                    $frames['page']['main'] = $main;
                    $genericSource = (string) $pages[$index]['source_path'];
                }
            }
        }
        return array('pages' => $pages, 'frames' => $frames, 'generic_source' => $genericSource);
    }

    /**
     * The frame of the one body-level block that holds a page's header and
     * footer references, without the page's other body-level blocks.
     *
     * @param array<string,mixed> $page
     * @param array<string,string> $areas Inline shell part slug to its area.
     * @param array<int,array<string,mixed>> $runtimeDeclarations
     * @param array<int,array<string,mixed>> $parts
     * @return array{opening:string,closing:string,shells:array<int,string>,segments:array{leading:string,opening:string,content:string,closing:string,trailing:string}}|null
     */
    private function viewFrame(array $page, array $areas, array $runtimeDeclarations, array $parts): ?array
    {
        $markup = (string) ($page['canonical_block_markup'] ?? '');
        $nodes = ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup));
        $views = array();
        foreach ($nodes as $id => $node) {
            if ('template-part' !== $node['name'] || !preg_match('/"slug":"([^"]+)"/', $node['attributes'], $match) || !isset($areas[$match[1]])) continue;
            for ($top = $id; null !== $nodes[$top]['parent']; $top = $nodes[$top]['parent']);
            $views[$areas[$match[1]]][$top] = true;
        }
        if (2 !== count($views) || array_keys($views['header']) !== array_keys($views['footer']) || 1 !== count($views['header'])) return null;
        $view = $nodes[array_key_first($views['header'])];
        if ('template-part' === $view['name']) return null;
        $frame = $this->shellFrame(substr($markup, $view['offset'], $view['end'] - $view['offset']), $areas);
        if (null === $frame) return null;
        $ranges = array(array('offset' => $view['offset'], 'length' => strlen($frame['opening'])), array('offset' => $view['end'] - strlen($frame['closing']), 'length' => strlen($frame['closing'])));
        $found = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, $ranges);
        if ($found['blocked'] || array() !== $found['refs']) return null;
        $segments = array('leading' => substr($markup, 0, $view['offset']), 'opening' => $frame['opening'], 'content' => $frame['content'], 'closing' => $frame['closing'], 'trailing' => substr($markup, $view['end']));
        preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $frame['opening'] . $frame['closing'], $slugs);
        return array('opening' => $frame['opening'], 'closing' => $frame['closing'], 'shells' => array_values(array_unique($slugs[1])), 'segments' => $segments);
    }

    /**
     * Fold runtime-bound chrome that leads the shared header into the header
     * part.
     *
     * A site wrapper can hold, in order, a
     * floating cart, the header, `main` and the footer. Everything before the
     * header becomes the template frame opening, where no runtime binding can
     * anchor, so a bound cart link there kept the whole frame (and both shell
     * references) in page content. When every route that renders an inline
     * header (the shared one or a route's own variant of it) repeats the same
     * leading run, and that run carries the bindings,
     * the run joins the header part, as `foldFrameTrailingChrome()` does for
     * the footer side, and its bindings re-anchor on the part. Sibling order
     * is unchanged: the run still renders immediately before the header.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $assets
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,runtime_declarations:array<int,array<string,mixed>>}
     */
    public function withLeadingBoundChromeInHeader(array $pages, array $parts, array $declarations, array $assets = array()): array
    {
        $unchanged = array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => $declarations);
        $headers = array_keys(array_filter($parts, static fn(array $part): bool => 'header' === ($part['area'] ?? null) && 'inline_shared_shell' === ($part['placement']['kind'] ?? null)));
        if (array() === $headers) return $unchanged;
        $assetKeys = array();
        foreach ($assets as $asset) if (is_string($asset['token'] ?? null) && is_string($asset['content'] ?? null)) $assetKeys[WordPressSitePlan::TOKEN_PREFIX . $asset['token'] . '}}'] = 'asset:' . hash('sha256', (string) preg_replace('/\s' . preg_quote(BoxTree::NODE_ATTRIBUTE, '/') . '="[^"]*"/', '', $asset['content']));
        // A route-local header variant (a home page whose header differs) is
        // still led by the same run: every inline header reference must be.
        $folds = array();
        foreach ($headers as $partIndex) {
            $slug = preg_quote((string) $parts[$partIndex]['slug'], '/');
            $runs = array();
            foreach ($pages as $index => $page) {
                if (!empty($page['synthetic'])) continue;
                $markup = (string) ($page['canonical_block_markup'] ?? '');
                $nodes = ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup));
                $refs = array_keys(array_filter($nodes, static fn(array $node): bool => 'template-part' === $node['name'] && 1 === preg_match('/"slug":"' . $slug . '"/', $node['attributes'])));
                if (array() === $refs) continue;
                if (1 !== count($refs)) return $unchanged;
                $parent = $nodes[$refs[0]]['parent'];
                $siblings = null === $parent ? ShellCandidateDiscovery::topLevelNodeIds($nodes) : $nodes[$parent]['children'];
                if ($siblings[0] === $refs[0]) return $unchanged;
                $start = $nodes[$siblings[0]]['offset'];
                $length = $nodes[$refs[0]]['offset'] - $start;
                $run = substr($markup, $start, $length);
                if (str_contains($run, 'wp:template-part') || ShellCandidateDiscovery::containsMainLandmark($run)) return $unchanged;
                $runs[$index] = array('start' => $start, 'length' => $length, 'run' => $run, 'identity' => strtr(ChromeIdentity::markup($run), $assetKeys));
            }
            if (array() !== $runs) $folds[$partIndex] = $runs;
        }
        $identities = array();
        foreach ($folds as $runs) foreach ($runs as $run) $identities[] = $run['identity'];
        if (count($identities) < 2 || 1 !== count(array_unique($identities))) return $unchanged;
        foreach ($folds as $partIndex => $runs) {
            // The run must carry the bindings. Read them after any earlier
            // fold, which re-anchored and dropped entities.
            $bindings = array();
            foreach ($runs as $index => $run) {
                $found = $this->bindings->runtimeBindingsInRanges($declarations, $pages[$index], array(array('offset' => $run['start'], 'length' => $run['length'])));
                if ($found['blocked'] || array() === $found['refs']) return $unchanged;
                $bindings[$index] = $found['refs'];
            }
            $canonical = array_key_first($runs);
            $partMarkup = $runs[$canonical]['run'] . $parts[$partIndex]['canonical_block_markup'];
            $hoist = $this->bindings->sharedShellBindingHoist($declarations, $pages, array_keys($runs), $bindings, array('source_path' => $pages[$canonical]['source_path'], 'template_part_markup' => $partMarkup), 'header');
            if (null === $hoist) return $unchanged;
            [$pages, $parts, $declarations] = $this->foldLeadingRun($pages, $parts, $declarations, $partIndex, $runs, $hoist);
        }
        return array('pages' => $pages, 'parts' => $parts, 'runtime_declarations' => RuntimeDeclarations::normalizeForComposition($declarations));
    }

    /**
     * Move one header part's leading runs out of its routes and into the part.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array{start:int,length:int,run:string,identity:string}> $runs
     * @param array<string,mixed> $hoist
     * @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>,2:array<int,array<string,mixed>>}
     */
    private function foldLeadingRun(array $pages, array $parts, array $declarations, int $partIndex, array $runs, array $hoist): array
    {
        $partSource = (string) $parts[$partIndex]['source_path'];
        $leading = $runs[array_key_first($runs)]['run'];
        $partMarkup = $leading . $parts[$partIndex]['canonical_block_markup'];
        // Bindings already on the part, and page bindings after each run, keep
        // their anchors across the moved blocks.
        $leadingBlocks = count((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($leading))->ranges());
        $sourceRuns = array();
        foreach ($runs as $index => $run) $sourceRuns[(string) $pages[$index]['source_path']] = $run + array('blocks' => count((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($run['run']))->ranges()));
        foreach ($declarations as &$declaration) {
            if (!is_array($declaration['payload']['entities'] ?? null)) continue;
            foreach ($declaration['payload']['entities'] as &$entity) {
                if (!is_array($entity['bindings'] ?? null)) continue;
                foreach ($entity['bindings'] as &$binding) {
                    if (!is_array($binding['position'] ?? null)) continue;
                    $source = (string) ($binding['source_path'] ?? '');
                    if ($partSource === $source) {
                        $binding['position']['block_index'] += $leadingBlocks;
                        $binding['position']['offset'] += strlen($leading);
                        if (is_string($binding['search_block_markup'] ?? null) && '' !== $binding['search_block_markup']) $binding['occurrence'] = (int) ($binding['occurrence'] ?? 1) + substr_count($leading, $binding['search_block_markup']);
                    } elseif (isset($sourceRuns[$source]) && $binding['position']['offset'] >= $sourceRuns[$source]['start'] + $sourceRuns[$source]['length']) {
                        $binding['position']['block_index'] -= $sourceRuns[$source]['blocks'];
                        $binding['position']['offset'] -= $sourceRuns[$source]['length'];
                    }
                }
                unset($binding);
            }
            unset($entity);
        }
        unset($declaration);
        $declarations = ShellRuntimeBindings::applySharedShellBindingHoist($declarations, $hoist, $partSource);
        foreach ($declarations as &$declaration) unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']);
        unset($declaration);
        foreach ($runs as $index => $run) {
            $pages[$index]['canonical_block_markup'] = substr_replace((string) $pages[$index]['canonical_block_markup'], '', $run['start'], $run['length']);
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($pages[$index]['canonical_block_markup']);
        }
        $parts[$partIndex]['canonical_block_markup'] = $partMarkup;
        $parts[$partIndex]['content_hash'] = WordPressSitePlan::contentHash($partMarkup);
        return array($pages, $parts, $declarations);
    }

    /**
     * Fold the chrome that follows the content slot in every template frame
     * into the footer part.
     *
     * A frame repeats its trailing siblings (the footer wrapper around the
     * part reference, and site-wide layers such as a consent banner or chat
     * widget) verbatim in every template. When every frame ends with the same
     * run (before any trailing modal dialog) and that run holds the one inline
     * footer reference, the run is the
     * footer: it moves into the part and each frame keeps one reference. The
     * reference renders as a layout-transparent transport wrapper, so sibling
     * order and paint are unchanged.
     *
     * @param array<string,array{opening:string,closing:string,shells:array<int,string>}> $frames
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $pages
     * @return array{frames:array<string,array{opening:string,closing:string,shells:array<int,string>}>,parts:array<int,array<string,mixed>>}
     */
    public function foldFrameTrailingChrome(array $frames, array $parts, array $pages): array
    {
        $unchanged = array('frames' => $frames, 'parts' => $parts);
        $footers = array_keys(array_filter($parts, static fn(array $part): bool => 'footer' === ($part['area'] ?? null) && 'inline_shared_shell' === ($part['placement']['kind'] ?? null)));
        if (1 !== count($footers)) return $unchanged;
        $partIndex = $footers[0];
        $slug = (string) $parts[$partIndex]['slug'];
        $reference = '/<!--\s*wp:template-part\s+\{[^}]*"slug":"' . preg_quote($slug, '/') . '"[^}]*\}\s*\/-->/';
        foreach ($pages as $page) if (1 === preg_match($reference, (string) ($page['canonical_block_markup'] ?? ''))) return $unchanged;
        // Another part rendering this one (a device-document footer around
        // shared footer copy) would nest the folded footer inside itself.
        foreach ($parts as $index => $part) if ($index !== $partIndex && 1 === preg_match($reference, (string) ($part['canonical_block_markup'] ?? ''))) return $unchanged;
        $slot = '<!-- wp:post-content {"className":"blocks-engine-frame-slot"} /-->';
        $runs = array();
        foreach ($frames as $template => $frame) {
            if (!in_array($slug, $frame['shells'], true)) continue;
            $markup = $frame['opening'] . $slot . $frame['closing'];
            $nodes = ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup));
            $slotId = null;
            foreach ($nodes as $id => $node) if ($node['offset'] === strlen($frame['opening'])) { $slotId = $id; break; }
            if (null === $slotId) return $unchanged;
            $parent = $nodes[$slotId]['parent'];
            $siblings = null === $parent ? ShellCandidateDiscovery::topLevelNodeIds($nodes) : $nodes[$parent]['children'];
            $trailing = array_slice($siblings, (int) array_search($slotId, $siblings, true) + 1);
            // A modal dialog mounted at the end belongs to its header trigger
            // and renders in the top layer; it stays in the frame.
            while (array() !== $trailing && ShellCandidateDiscovery::isCapturedModalDialogBlock(substr($markup, $nodes[end($trailing)]['offset'], $nodes[end($trailing)]['end'] - $nodes[end($trailing)]['offset']))) array_pop($trailing);
            if (array() === $trailing) return $unchanged;
            $start = $nodes[$trailing[0]]['offset'];
            $end = $nodes[$trailing[count($trailing) - 1]]['end'];
            $run = substr($markup, $start, $end - $start);
            if (1 !== preg_match_all($reference, $run, $found)) return $unchanged;
            // Everything the frame holds after the slot outside this run (its
            // closing wrappers) must not reference the part again.
            if (1 !== preg_match_all($reference, $frame['closing'])) return $unchanged;
            $runs[$template] = array('run' => $run, 'start' => $start - strlen($frame['opening']) - strlen($slot), 'reference' => $found[0][0]);
        }
        if (array() === $runs || 1 !== count(array_unique(array_map(static fn(array $run): string => RouteShellVariants::frameIdentity(array('opening' => $run['run'], 'closing' => '')), $runs)))) return $unchanged;
        $first = reset($runs);
        $partMarkup = (string) preg_replace_callback($reference, static fn(): string => (string) $parts[$partIndex]['canonical_block_markup'], $first['run'], 1);
        foreach ($runs as $template => $run) {
            $frames[$template]['closing'] = substr_replace($frames[$template]['closing'], $run['reference'], $run['start'], strlen($run['run']));
        }
        $parts[$partIndex]['canonical_block_markup'] = $partMarkup;
        $parts[$partIndex]['content_hash'] = WordPressSitePlan::contentHash($partMarkup);
        return array('frames' => $frames, 'parts' => $parts);
    }

    /**
     * Fold the chrome that precedes the header in every template frame into
     * the header part.
     *
     * A frame can open with page-level layers ahead of the wrappers that hold
     * the header (a search overlay, skip controls, a fixed backdrop), each a
     * preceding sibling of one of the header reference's ancestors. Every
     * template repeats that run verbatim. When every frame that renders the
     * one inline header opens with the same run, the run is header chrome: it
     * moves, in source order, to the start of the part, and each frame keeps
     * only its wrappers and the reference. Document order is unchanged: the
     * run still renders immediately before the header's own blocks, though
     * layers that were siblings of an outer wrapper now nest inside the part.
     * An inert holder opening the frame (no content, no paint) is page-owned
     * and stays where it is. A run made only of bare decorative boxes also
     * stays, so the frame's own child selectors still reach it. A layer in
     * a mixed run selected through a child or sibling combinator, or one a
     * wrapper around the header would move or resize, stays with everything
     * before it; only the suffix can fold into the header.
     *
     * @param array<string,array{opening:string,closing:string,shells:array<int,string>}> $frames
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $declarations
     * @param list<string> $stylesheets
     * @param array<int,array<string,mixed>> $assets The same stylesheets, as plan assets.
     * @return array{frames:array<string,array{opening:string,closing:string,shells:array<int,string>}>,parts:array<int,array<string,mixed>>}
     */
    public function foldFrameLeadingChrome(array $frames, array $parts, array $pages, array $declarations, array $stylesheets = array(), array $assets = array()): array
    {
        $unchanged = array('frames' => $frames, 'parts' => $parts);
        $headers = array_keys(array_filter($parts, static fn(array $part): bool => 'header' === ($part['area'] ?? null) && 'inline_shared_shell' === ($part['placement']['kind'] ?? null)));
        if (1 !== count($headers)) return $unchanged;
        $partIndex = $headers[0];
        $slug = (string) $parts[$partIndex]['slug'];
        $reference = '/<!--\s*wp:template-part\s+\{[^}]*"slug":"' . preg_quote($slug, '/') . '"[^}]*\}\s*\/-->/';
        foreach ($pages as $page) if (1 === preg_match($reference, (string) ($page['canonical_block_markup'] ?? ''))) return $unchanged;
        foreach ($parts as $index => $part) if ($index !== $partIndex && 1 === preg_match($reference, (string) ($part['canonical_block_markup'] ?? ''))) return $unchanged;
        // Bindings anchored in the part are positioned from its start.
        if (str_contains((string) json_encode($declarations), json_encode((string) $parts[$partIndex]['source_path']))) return $unchanged;
        $boxIndex = false;
        $boxRules = static function () use ($assets, &$boxIndex): ?array {
            if (false === $boxIndex) $boxIndex = null === ($rules = MarkedRender::rules($assets, OutOfFlowSiblings::BOX_PROPERTIES)) ? null : CssSubjectIndex::build($rules);
            return $boxIndex;
        };
        $runs = array();
        foreach ($frames as $template => $frame) {
            if (!in_array($slug, $frame['shells'], true)) continue;
            if (1 !== preg_match_all($reference, $frame['opening'] . $frame['closing'], $found, PREG_OFFSET_CAPTURE) || $found[0][0][1] >= strlen($frame['opening'])) return $unchanged;
            $nodes = ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($frame['opening'] . '<!-- wp:post-content /-->' . $frame['closing']));
            $cursor = null;
            foreach ($nodes as $id => $node) if ($node['offset'] === $found[0][0][1]) { $cursor = $id; break; }
            if (null === $cursor) return $unchanged;
            // A part inside a hero header is only its navbar. Keep the
            // preceding layers (such as a backdrop or skip link) in their
            // original wrappers instead of moving them inside the landmark.
            $parent = $nodes[$cursor]['parent'];
            if ('route_edge' === ($parts[$partIndex]['provenance']['reason'] ?? null) && null !== $parent && str_contains($nodes[$parent]['attributes'], '"tagName":"header"')) {
                $remainder = substr($frame['opening'], $nodes[$cursor]['end'], $nodes[$parent]['end'] - $nodes[$cursor]['end']);
                if (str_contains($remainder, '<!-- wp:heading')) return $unchanged;
            }
            // The preceding siblings of the reference and of each ancestor,
            // outermost first, which is their document order.
            $ranges = array();
            for (; null !== $cursor; $cursor = $nodes[$cursor]['parent']) {
                $parent = $nodes[$cursor]['parent'];
                $siblings = null === $parent ? ShellCandidateDiscovery::topLevelNodeIds($nodes) : $nodes[$parent]['children'];
                $preceding = array_map(static fn(int $id): array => array('start' => $nodes[$id]['offset'], 'end' => $nodes[$id]['end']), array_slice($siblings, 0, (int) array_search($cursor, $siblings, true)));
                $ranges = array_merge($preceding, $ranges);
            }
            // An inert holder (no content and no paint, such as an emptied
            // embed) opening the frame is page-owned; it stays in place.
            while (array() !== $ranges) {
                $block = substr($frame['opening'], $ranges[0]['start'], $ranges[0]['end'] - $ranges[0]['start']);
                if (!ShellCandidateDiscovery::hasEmptyContent($block) || 1 === preg_match('/^<!--[^>]*blocks-engine-empty-visual-group/', $block)) break;
                array_shift($ranges);
            }
            $blocks = array_map(static fn(array $range): string => substr($frame['opening'], $range['start'], $range['end'] - $range['start']), $ranges);
            // A run of only bare decorative boxes stays in the frame, where
            // ThemeTemplates::shareFrameChrome() shares it unwrapped so
            // child and sibling selectors against the frame keep matching.
            if (array() !== $blocks && array() === array_filter($blocks, static fn(string $block): bool => !ShellCandidateDiscovery::hasEmptyContent($block) || 1 !== preg_match('/^<!--[^>]*blocks-engine-empty-visual-group/', $block))) return $unchanged;
            $run = implode('', $blocks);
            if ('' === $run || str_contains($run, 'wp:template-part') || ShellCandidateDiscovery::containsMainLandmark($run)) return $unchanged;
            $lastBound = self::lastPositionBoundRange($frame, $found[0][0][1], $ranges, $positionSelectors ??= self::positionSelectors($stylesheets), $boxRules);
            if (null !== $lastBound) {
                $ranges = array_slice($ranges, $lastBound + 1);
                if (array() === $ranges) return $unchanged;
                $run = implode('', array_slice($blocks, $lastBound + 1));
            }
            $runs[$template] = array('run' => $run, 'ranges' => $ranges);
        }
        // Frames of different routes can encode the same wrappers differently
        // (folded or native groups), so the runs are compared as chrome. The
        // part keeps the encoding most frames share.
        if (count($runs) < 2 || 1 !== count(array_unique(array_map(static fn(array $run): string => ChromeIdentity::markup($run['run']), $runs)))) return $unchanged;
        $encodings = array();
        foreach ($runs as $run) $encodings[RouteShellVariants::frameIdentity(array('opening' => $run['run'], 'closing' => ''))][] = $run['run'];
        usort($encodings, static fn(array $a, array $b): int => count($b) <=> count($a));
        foreach ($runs as $template => $run) {
            foreach (array_reverse($run['ranges']) as $range) $frames[$template]['opening'] = substr_replace($frames[$template]['opening'], '', $range['start'], $range['end'] - $range['start']);
        }
        $partMarkup = $encodings[0][0] . $parts[$partIndex]['canonical_block_markup'];
        $parts[$partIndex]['canonical_block_markup'] = $partMarkup;
        $parts[$partIndex]['content_hash'] = WordPressSitePlan::contentHash($partMarkup);
        return array('frames' => $frames, 'parts' => $parts);
    }

    /**
     * Selectors whose subject is related to its parent or a sibling.
     *
     * @param list<string> $stylesheets
     * @return list<array<string,mixed>>
     */
    private static function positionSelectors(array $stylesheets): array
    {
        $selectors = array();
        $transformer = new CssStylesheetTransformer();
        foreach ($stylesheets as $stylesheet) {
            if (false === strpbrk($stylesheet, '>+~')) continue;
            $transformer->visitStyleRules($stylesheet, static function (string $prelude) use (&$selectors): void {
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                    $selector = trim($selector);
                    if (isset($selectors[$selector]) || false === strpbrk($selector, '>+~')) continue;
                    $parsed = CssSelectorMatcher::parse($selector);
                    if ($parsed['supported'] && in_array(end($parsed['combinators']), array('>', '+', '~'), true)) $selectors[$selector] = $parsed;
                }
            });
        }
        return array_values($selectors);
    }

    /**
     * Find the last run layer whose root has position-dependent styling in
     * its original frame, or another box inside the wrappers of the header.
     * All earlier layers must stay to preserve order.
     *
     * @param array{opening:string,closing:string} $frame
     * @param int $reference Offset of the header reference in the opening.
     * @param list<array{start:int,end:int}> $ranges
     * @param list<array<string,mixed>> $selectors
     * @param \Closure(): ?array<string,mixed> $boxRules Index of the rules that place or size a box, null when unreadable.
     */
    private static function lastPositionBoundRange(array $frame, int $reference, array $ranges, array $selectors, \Closure $boxRules): ?int
    {
        $opening = $frame['opening'];
        $marker = 'data-blocks-engine-fold-range';
        while (str_contains($opening, $marker) || str_contains($frame['closing'], $marker)) $marker .= '-x';
        // Work backwards so inserting a marker never shifts unprocessed offsets.
        $opening = substr_replace($opening, '<i ' . $marker . '-header=""></i>', $reference, 0);
        foreach (array_reverse($ranges, true) as $index => $range) {
            $block = substr($opening, $range['start'], $range['end'] - $range['start']);
            if (1 !== preg_match('/\A<!--.*?-->\s*<[a-zA-Z][a-zA-Z0-9-]*/s', $block, $tag)) continue;
            $opening = substr_replace($opening, ' ' . $marker . '="' . $index . '"', $range['start'] + strlen($tag[0]), 0);
        }
        $document = HtmlSerialization::parseDocument('<div class="wp-site-blocks">' . $opening . $frame['closing'] . '</div>');
        $lastBound = null;
        $xpath = new \DOMXPath($document);
        $header = $xpath->query('//*[@' . $marker . '-header]')->item(0);
        foreach ($xpath->query('//*[@' . $marker . ']') ?: array() as $element) {
            if (!$element instanceof \DOMElement) continue;
            foreach ($selectors as $selector) {
                if (CssSelectorMatcher::matches($element, $selector, true)['matches']) {
                    $lastBound = max($lastBound ?? 0, (int) $element->getAttribute($marker));
                    break;
                }
            }
            // The wrappers around the header that the layer is outside of.
            $wrappers = array();
            for ($wrapper = $header?->parentNode; $wrapper instanceof \DOMElement && !$wrapper->isSameNode($element->parentNode); $wrapper = $wrapper->parentNode) $wrappers[] = $wrapper;
            if (array() === $wrappers) continue;
            $index = $boxRules();
            if (null === $index || !OutOfFlowSiblings::keepsBox($element, $wrappers, $index)) $lastBound = max($lastBound ?? 0, (int) $element->getAttribute($marker));
        }
        return $lastBound;
    }

    /**
     * Move the modal dialogs that the content opens from the frame closing to
     * the end of the content. A projected dialog mounts at the end of its
     * document, so it lands after the footer, but it belongs to the route that
     * holds its trigger: in the frame, its form binding would keep the whole
     * shell in the page, and its markup would give the route its own template.
     * It renders in the top layer, so its place does not change what it shows.
     *
     * `ranges` are the parts of the page markup that remain the frame.
     *
     * @param array{opening:string,closing:string,content:string,route_footer?:true} $frame
     * @return array{opening:string,closing:string,content:string,route_footer?:true,ranges:list<array{offset:int,length:int}>}
     */
    private static function withContentDialogs(array $frame): array
    {
        $closing = $frame['closing'];
        $base = strlen($frame['opening']) + strlen($frame['content']);
        $ranges = array(array('offset' => 0, 'length' => strlen($frame['opening'])));
        $kept = '';
        $position = 0;
        // The closing also holds the ends of wrappers the opening starts, which
        // the index leaves out: only blocks that start in the closing are ranges.
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($closing))->ranges() as $range) {
            if ($range['offset'] < $position) continue;
            $dialog = substr($closing, $range['offset'], $range['length']);
            $triggers = ShellCandidateDiscovery::isCapturedModalDialogBlock($dialog) ? ShellCandidateDiscovery::dialogTriggerIds($dialog) : array();
            if (array() === $triggers || str_contains($dialog, 'wp:template-part')) continue;
            foreach ($triggers as $id) if (!str_contains($frame['content'], '"' . $id . '"')) continue 2;
            $frame['content'] .= $dialog;
            $kept .= substr($closing, $position, $range['offset'] - $position);
            $ranges[] = array('offset' => $base + $position, 'length' => $range['offset'] - $position);
            $position = $range['offset'] + $range['length'];
        }
        $ranges[] = array('offset' => $base + $position, 'length' => strlen($closing) - $position);
        return array('closing' => $kept . substr($closing, $position), 'ranges' => $ranges) + $frame;
    }

    /**
     * A route whose footer joined no shared part still authors it as a footer
     * landmark after the content, beside the shared header. It is chrome of
     * that route's frame, not post content: it moves verbatim into the frame
     * closing (`route_footer`), so it neither stays a page shell copy nor
     * changes paint.
     *
     * @param array<string,string> $areas Inline shell part slug to its area.
     * @return array{opening:string,closing:string,content:string,route_footer?:true}|null
     */
    private function shellFrame(string $markup, array $areas, bool $allowInvariantChain = false, bool $foldRouteFooter = true, bool $allowLeadingHeader = false): ?array
    {
        $nodes = ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup));
        if (array() === $nodes) return null;
        $refs = array();
        foreach ($nodes as $id => $node) {
            if ('template-part' !== $node['name'] || !preg_match('/"slug":"([^"]+)"/', $node['attributes'], $match) || !isset($areas[$match[1]])) continue;
            if (isset($refs[$areas[$match[1]]])) return null;
            $refs[$areas[$match[1]]] = $id;
        }
        if (array() === $refs) return null;
        $level = null;
        foreach ($refs as $id) {
            $chain = array();
            for ($up = $nodes[$id]['parent']; null !== $up; $up = $nodes[$up]['parent']) $chain[] = $up;
            $level = null === $level ? $chain : array_values(array_intersect($level, $chain));
        }
        $parent = array() === $level ? null : $level[0];
        // A single reference needs a main landmark or a page heading beside it.
        // Plain main wrappers can be flattened during HTML transformation; a
        // heading still identifies their content, unlike incidental shell text.
        while (true) {
            $siblings = null === $parent ? ShellCandidateDiscovery::topLevelNodeIds($nodes) : $nodes[$parent]['children'];
            $positions = array();
            foreach ($refs as $area => $id) {
                $cursor = $id;
                while ($nodes[$cursor]['parent'] !== $parent) $cursor = $nodes[$cursor]['parent'];
                $positions[$area] = (int) array_search($cursor, $siblings, true);
            }
            $from = isset($positions['header']) ? $positions['header'] + 1 : 0;
            $to = isset($positions['footer']) ? $positions['footer'] - 1 : count($siblings) - 1;
            // A footer at the end of a sole-child wrapper chain, or a header
            // leading one, also has an unambiguous content gap, provided
            // other routes prove that frame.
            $chain = $allowInvariantChain && null !== $parent && 1 === count($refs)
                && (isset($positions['footer']) ? $positions['footer'] === count($siblings) - 1 : 0 === $positions['header']);
            // So does a header leading the page or such a chain, where allowed.
            $chain = $chain || ($allowLeadingHeader && isset($positions['header']) && !isset($positions['footer']) && 0 === $positions['header']);
            // Blocks beside the outermost wrapper (a fixed background video)
            // belong to a frame every route repeats: they compare with it.
            for ($up = $parent; $chain && null !== $up; $up = $nodes[$up]['parent']) {
                $peers = null !== $nodes[$up]['parent'] ? $nodes[$nodes[$up]['parent']]['children'] : ($allowInvariantChain ? array($up) : ShellCandidateDiscovery::topLevelNodeIds($nodes));
                if (1 !== count($peers) || 'group' !== $nodes[$up]['name']) $chain = false;
            }
            if ($from <= $to && ($chain || count($refs) > 1 || self::nodesHoldPageHeading($markup, $nodes, array_slice($siblings, $from, $to - $from + 1)) || ShellCandidateDiscovery::nodesHoldMain($markup, $nodes, array_slice($siblings, $from, $to - $from + 1)))) break;
            // A header nested in a fixed canvas leads its route's own elements
            // there, and the footer follows the canvas: the gap is the header's
            // later siblings when only wrapper closings separate them. A footer
            // nested beside the content mirrors it: the gap is the footer's
            // earlier siblings when only wrapper openings follow the header.
            if (isset($positions['header'], $positions['footer']) && $positions['header'] + 1 === $positions['footer']) {
                $header = $siblings[$positions['header']];
                $gap = self::nestedShellGap($nodes, $refs['header'], $header, true);
                // Blocks after a nested header can be the route's own.
                $headerEnd = $nodes[$refs['header']]['end'];
                if (null === $gap && !str_contains(substr($markup, $headerEnd, $nodes[$header]['end'] - $headerEnd), '<!-- wp:')) $gap = self::nestedShellGap($nodes, $refs['footer'], $siblings[$positions['footer']], false);
                if (null !== $gap) {
                    [$siblings, $from, $to] = $gap;
                    break;
                }
            }
            // A header written after the content sits directly before the footer:
            // the gap is then every block before it, when they hold the page.
            if (isset($positions['header'], $positions['footer']) && 0 < $positions['header'] && $positions['header'] + 1 === $positions['footer']) {
                $leading = array_slice($siblings, 0, $positions['header']);
                if (self::nodesHoldPageHeading($markup, $nodes, $leading) || ShellCandidateDiscovery::nodesHoldMain($markup, $nodes, $leading)) {
                    [$from, $to] = array(0, $positions['header'] - 1);
                    break;
                }
            }
            if (null === $parent || count($refs) > 1) return null;
            $parent = $nodes[$parent]['parent'];
        }
        $routeFooter = false;
        if ($foldRouteFooter && isset($positions['header']) && !isset($positions['footer']) && $to > $from && $to === count($siblings) - 1) {
            $last = $nodes[$siblings[$to]];
            $footer = substr($markup, $last['offset'], $last['end'] - $last['offset']);
            $rest = array_slice($siblings, $from, $to - $from);
            if ('group' === $last['name'] && 1 === preg_match('/"tagName":"footer"/', $last['attributes']) && !ShellCandidateDiscovery::containsMainLandmark($footer) && !str_contains($footer, 'wp:template-part') && (self::nodesHoldPageHeading($markup, $nodes, $rest) || ShellCandidateDiscovery::nodesHoldMain($markup, $nodes, $rest))) {
                --$to;
                $routeFooter = true;
            }
        }
        $start = $nodes[$siblings[$from]]['offset'];
        $end = $nodes[$siblings[$to]]['end'];
        $opening = substr($markup, 0, $start);
        $closing = substr($markup, $end);
        $content = substr($markup, $start, $end - $start);
        if ('' === trim($content) || str_contains($content, 'wp:template-part')) return null;
        // A main that encloses the content gap is the page frame: a masthead
        // as its first child or a page-final footer as its last stays in that
        // main, which moves with them into the template. A main beside the
        // gap would leave the content outside its own landmark. A closed popup
        // (a side cart) can hold a main of its own, which is never the page's.
        foreach ($nodes as $id => $node) if ('group' === $node['name'] && 1 === preg_match('/"tagName":"main"/', $node['attributes']) && ($node['end'] <= $start || $node['offset'] >= $end) && !self::isInCapturedModalDialog($markup, $nodes, $id)) return null;
        // A frame belongs to one captured device document. When the shells sit
        // in one of several device documents, the others are page content, not
        // chrome around it.
        preg_match_all('/' . '(?:' . preg_quote(EngineMarker::DEVICE_SCOPE_ATTRIBUTE, '/') . '|' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . ')' . '(?:":"|=")([^"]+)"/', $opening . $closing, $documents);
        if (count(array_unique($documents[1])) > 1) return null;
        return array('opening' => $opening, 'closing' => $closing, 'content' => $content) + ($routeFooter ? array('route_footer' => true) : array());
    }

    /** @param array<int,array{name:string,attributes:string,offset:int,end:int,parent:?int,children:array<int,int>}> $nodes */
    private static function isInCapturedModalDialog(string $markup, array $nodes, int $id): bool
    {
        for ($up = $id; null !== $up; $up = $nodes[$up]['parent']) {
            if (ShellCandidateDiscovery::isCapturedModalDialogBlock(substr($markup, $nodes[$up]['offset'], $nodes[$up]['end'] - $nodes[$up]['offset']))) return true;
        }
        return false;
    }

    /**
     * The siblings after a nested header (or before a nested footer), when each
     * wrapper from its parent up to $outer is its own parent's last (or first)
     * child.
     *
     * @param array<int,array{name:string,attributes:string,offset:int,end:int,parent:?int,children:array<int,int>}> $nodes
     * @return array{0:array<int,int>,1:int,2:int}|null
     */
    private static function nestedShellGap(array $nodes, int $shell, int $outer, bool $after): ?array
    {
        $parent = $nodes[$shell]['parent'];
        if ($shell === $outer || null === $parent) return null;
        for ($up = $parent; $up !== $outer; $up = $nodes[$up]['parent']) {
            $peers = $nodes[$nodes[$up]['parent']]['children'];
            if (!self::isFrameWrapper($nodes[$up]['name']) || ($after ? end($peers) : $peers[0]) !== $up) return null;
        }
        $siblings = $nodes[$parent]['children'];
        $position = (int) array_search($shell, $siblings, true);
        [$from, $to] = $after ? array($position + 1, count($siblings) - 1) : array(0, $position - 1);
        return $from <= $to ? array($siblings, $from, $to) : null;
    }

    /**
     * The frame without the media containers (a cover, or a group with a
     * background image) that hold its shell references: each is replaced by
     * the template parts and the content slot it holds, in order, so its
     * image and the route's own copy beside the header do not repeat.
     *
     * @param array{opening:string,closing:string,shells:array<int,string>} $frame
     * @return array{opening:string,closing:string,shells:array<int,string>}
     */
    private static function withoutRouteMedia(array $frame): array
    {
        $slot = '<!-- wp:blocks-engine/frame-slot /-->';
        $markup = $frame['opening'] . $slot . $frame['closing'];
        while (true) {
            $nodes = ShellCandidateDiscovery::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup));
            $media = null;
            foreach ($nodes as $node) {
                if ('cover' !== $node['name'] && !str_contains($node['attributes'], '"backgroundImage"')) continue;
                if (str_contains(substr($markup, $node['offset'], $node['end'] - $node['offset']), 'wp:template-part')) { $media = $node; break; }
            }
            if (null === $media) break;
            $kept = '';
            foreach ($nodes as $node) {
                if ($node['offset'] > $media['offset'] && $node['end'] <= $media['end'] && in_array($node['name'], array('template-part', 'blocks-engine/frame-slot'), true)) $kept .= substr($markup, $node['offset'], $node['end'] - $node['offset']);
            }
            $markup = substr($markup, 0, $media['offset']) . $kept . substr($markup, $media['end']);
        }
        [$opening, $closing] = explode($slot, $markup, 2);
        return array('opening' => $opening, 'closing' => $closing) + $frame;
    }

    /** A group, a cover (a hero the header overlays) or a transient layout shell. */
    private static function isFrameWrapper(string $name): bool
    {
        return in_array($name, array('group', 'cover'), true) || str_ends_with($name, '/layout-shell');
    }

    /** @param array<int,array<string,mixed>> $nodes @param array<int,int> $ids */
    private static function nodesHoldPageHeading(string $markup, array $nodes, array $ids): bool
    {
        foreach ($ids as $id) if (preg_match('/<h1\\b/i', substr($markup, $nodes[$id]['offset'], $nodes[$id]['end'] - $nodes[$id]['offset']))) return true;
        return false;
    }

    /** Whether a recognized occurrence has an actual block-tree ancestor. */
    private function hasLayoutAncestor(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $candidate, string $area): bool
    {
        $markup = $index->markup;
        if (empty($candidate['nested_shell'])) return false;
        $roots = array(); $starts = array(); $ends = array();
        foreach ($index->topLevel() as $range) {
            $roots[$range['offset'] . ':' . $range['length']] = true;
            $starts[$range['offset']] = true;
            $ends[$range['offset'] + $range['length']] = true;
        }
        if (isset($candidate['shared_leading'])) return !isset($roots[$candidate['offset'] . ':' . $candidate['length']]);
        foreach ($this->nestedShellRanges($markup, $candidate, $area) as $range) {
            // Device copies of a masthead (a desktop bar and a mobile bar)
            // that are whole top-level siblings sit at document level, as
            // one top-level bar does.
            if (!empty($candidate['device_copies']) && isset($starts[$range['offset']], $ends[$range['offset'] + $range['length']])) continue;
            if (!isset($roots[$range['offset'] . ':' . $range['length']])) return true;
        }
        return false;
    }

    /** Replace the exact shell occurrence without changing its layout ancestry. */
    private function replaceShellInPlace(string $markup, array $candidate, string $area, ?string $slug = null): ?string
    {
        $reference = '<!-- wp:template-part {"slug":"' . ($slug ?? $area) . '","area":"' . $area . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
        if (!empty($candidate['nested_shell'])) return $this->withoutNestedShell($markup, $candidate, $reference);
        $range = $this->discovery->topLevelShellRange(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup), $area, $candidate['markup'], $candidate['offset'] ?? null);
        if (null === $range) return null;
        return substr($markup, 0, $range['offset']) . $reference . substr($markup, $range['offset'] + $range['length']);
    }

    /** @param array<int,array<string,mixed>> $declarations @param array<string,mixed> $page */
    private function shellContainsRuntimeBinding(array $declarations, array $page, int $offset, int $length): bool
    {
        $found = $this->bindings->runtimeBindingsInRanges($declarations, $page, array(array('offset' => $offset, 'length' => $length)));
        return $found['blocked'] || array() !== $found['refs'];
    }

    /**
     * Bindings left on a route re-anchored after a shell left its markup. The
     * blocks they bind did not change, only where they sit: a binding past the
     * removed shell keeps its stale block position otherwise, and a later area
     * (a mobile header after a desktop footer in a device bundle) then reads
     * its own runtime binding as one that cannot move. A bound block keeps its
     * ordinal among equal blocks while the shell removal drops none of them;
     * a binding whose equal blocks changed in number keeps its old position.
     * The re-anchoring serves the later areas of this extraction only: each
     * binding's source-markup anchor is remembered and restored afterwards
     * (see withSourceAnchoredPageBindings), the anchor later stages read.
     *
     * @param array<int,array<string,mixed>> $declarations @param array<string,string> $before @param array<string,string> $after Route markup by source path.
     * @return array<int,array<string,mixed>>
     */
    private function withReanchoredPageBindings(array $declarations, array $before, array $after): array
    {
        $indexes = array();
        foreach ($declarations as &$declaration) {
            if (RuntimeEntityManifest::SCHEMA === ($declaration['payload']['schema'] ?? null)) continue;
            foreach ($declaration['payload']['entities'] ?? array() as $entityIndex => $entity) foreach (is_array($entity) && is_array($entity['bindings'] ?? null) ? $entity['bindings'] : array() as $bindingIndex => $binding) {
                $source = $binding['source_path'] ?? null; $search = $binding['search_block_markup'] ?? null;
                if (!is_string($source) || !isset($before[$source], $after[$source]) || !is_string($search) || '' === $search || !is_array($binding['position'] ?? null)) continue;
                $oldIndex = $indexes['before' . "\0" . $source] ??= new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($before[$source]);
                if (!BindingAnchors::positionMatches($binding['position'], $oldIndex, $search)) continue;
                $newIndex = $indexes['after' . "\0" . $source] ??= new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($after[$source]);
                $equal = static fn(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index): array => array_filter($index->ranges(), static fn(array $range): bool => $search === substr($index->markup, $range['offset'], $range['length']));
                $old = array_keys($equal($oldIndex)); $new = $equal($newIndex);
                if (count($old) !== count($new)) continue;
                $ordinal = array_search($binding['position']['block_index'], $old, true);
                $blockIndex = array_keys($new)[$ordinal];
                $range = $new[$blockIndex];
                $position = array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => $blockIndex, 'offset' => $range['offset'], 'length' => $range['length']);
                $occurrence = \Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner::occurrenceAtOffset($after[$source], $search, $range['offset']);
                $origin = $this->reanchoredOrigins[self::bindingAnchorKey($source, $search, $binding['position'])] ?? array('position' => $binding['position'], 'occurrence' => $binding['occurrence'] ?? null);
                unset($this->reanchoredOrigins[self::bindingAnchorKey($source, $search, $binding['position'])]);
                $this->reanchoredOrigins[self::bindingAnchorKey($source, $search, $position)] = $origin;
                $declaration['payload']['entities'][$entityIndex]['bindings'][$bindingIndex]['position'] = $position;
                $declaration['payload']['entities'][$entityIndex]['bindings'][$bindingIndex]['occurrence'] = $occurrence;
            }
        }
        unset($declaration);
        return $declarations;
    }

    /**
     * Bindings still on a route anchored on its source markup again, as they
     * were before shells left it.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @return array<int,array<string,mixed>>
     */
    private function withSourceAnchoredPageBindings(array $declarations): array
    {
        if (array() === $this->reanchoredOrigins) return $declarations;
        foreach ($declarations as &$declaration) {
            if (RuntimeEntityManifest::SCHEMA === ($declaration['payload']['schema'] ?? null)) continue;
            foreach ($declaration['payload']['entities'] ?? array() as $entityIndex => $entity) foreach (is_array($entity) && is_array($entity['bindings'] ?? null) ? $entity['bindings'] : array() as $bindingIndex => $binding) {
                $source = $binding['source_path'] ?? null; $search = $binding['search_block_markup'] ?? null;
                if (!is_string($source) || !is_string($search) || !is_array($binding['position'] ?? null)) continue;
                $origin = $this->reanchoredOrigins[self::bindingAnchorKey($source, $search, $binding['position'])] ?? null;
                if (null === $origin) continue;
                $declaration['payload']['entities'][$entityIndex]['bindings'][$bindingIndex]['position'] = $origin['position'];
                if (null === $origin['occurrence']) unset($declaration['payload']['entities'][$entityIndex]['bindings'][$bindingIndex]['occurrence']);
                else $declaration['payload']['entities'][$entityIndex]['bindings'][$bindingIndex]['occurrence'] = $origin['occurrence'];
            }
        }
        unset($declaration);
        $this->reanchoredOrigins = array();
        return $declarations;
    }

    /** @param array<string,mixed> $position */
    private static function bindingAnchorKey(string $source, string $search, array $position): string
    {
        return $source . "\0" . hash('sha256', $search) . "\0" . (int) ($position['block_index'] ?? -1) . "\0" . (int) ($position['offset'] ?? -1);
    }

    private function shellContainsRuntimeBindingOutsideRange(array $declarations, array $page, int $offset, int $length): bool
    {
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($page['canonical_block_markup']);
        foreach ($declarations as $declaration) foreach ($this->bindings->entities($declaration) as $entity) foreach (is_array($entity) ? ($entity['bindings'] ?? array()) : array() as $binding) {
            $position = $binding['position'] ?? null;
            if (($binding['source_path'] ?? null) !== ($page['source_path'] ?? null)) continue;
            $search = $binding['search_block_markup'] ?? null;
            if (!is_string($search) || !BindingAnchors::positionMatches($position, $index, $search)) continue;
            $range = $index->ranges()[$position['block_index']] ?? null;
            if (is_array($range) && ($range['offset'] < $offset || $range['offset'] + $range['length'] > $offset + $length)) return true;
        }
        return false;
    }

    /** @param array<int,array<int,array<string,mixed>>> $candidates @return array<string,mixed> */
    public static function shellProvenance(string $area, string $decision, string $reason, array $candidates = array(), ?string $identity = null): array
    {
        $sources = array();
        foreach ($candidates as $rows) foreach ($rows as $candidate) if (is_array($candidate) && is_string($candidate['source_path'] ?? null)) $sources[$candidate['source_path']] = ArrayField::string($candidate, 'source_hash');
        ksort($sources, SORT_STRING);
        return array_filter(array('schema' => 'blocks-engine/shell-extraction/v1', 'area' => $area, 'decision' => $decision, 'reason' => $reason, 'sources' => $sources, 'shell_identity' => $identity), static fn(mixed $value): bool => null !== $value);
    }

    private function withoutTopLevelShell(string $markup, string $area, string $candidateMarkup = '', ?int $offset = null): ?string
    {
        return $this->replaceTopLevelShell($markup, $area, '', $candidateMarkup, $offset);
    }

    /** @param array<int,array<string,mixed>> $pages @param array<int,int> $indexes @param array<int,array<string,mixed>> $runtimeDeclarations @return array{pages:array<int,string>,part:array<string,mixed>,diagnostic:array<string,mixed>,runtime_declarations:array<int,array<string,mixed>>}|null */
    private function viewportPartitionWithoutCandidate(array $pages, array $indexes, string $area, array $runtimeDeclarations, string $partSlug): ?array
    {
        $applicable = array();
        foreach ($indexes as $index) $applicable[$index] = $pages[$index];
        $absorbed = $this->absorbResponsiveVariantLandmarks($pages, $indexes, $area, array(), array(), $runtimeDeclarations);
        if (!is_array($absorbed)) return null;
        $excluded = array_fill_keys(array_keys(array_diff_key($applicable, $absorbed['pages'])), 'non_equivalent');
        [$withoutShells, $excluded] = $this->withAdoptedVariantShells($pages, $absorbed['pages'], $excluded, $area, $absorbed['identities'], $runtimeDeclarations);
        $assignment = self::shellTemplateSlugs($applicable, $withoutShells);
        if (null === $assignment) return null;
        [$templateSlugs, $excludedTemplateSlugs] = $assignment;
        foreach ($runtimeDeclarations as &$declaration) unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']);
        unset($declaration);
        $runtimeDeclarations = RuntimeDeclarations::normalizeForComposition($runtimeDeclarations);
        $sourcePath = 'wordpress-site-plan/shared/' . $partSlug;
        $partMarkup = ShellCandidateDiscovery::landmarkPartMarkup($absorbed['markup'], $area);
        $ancestorContext = is_array($absorbed['ancestor_context'] ?? null) ? $absorbed['ancestor_context'] : null;
        $provenanceCandidates = array();
        foreach (array_keys($withoutShells) as $index) $provenanceCandidates[$index] = array(array('source_path' => (string) $pages[$index]['source_path'], 'source_hash' => ''));
        $part = array('source_path' => $sourcePath . '#' . $area, 'slug' => $partSlug, 'title' => ucfirst($area), 'post_type' => 'wp_template_part', 'parent_source_path' => '', 'entrypoint' => false, 'area' => $area, 'tag_name' => 'div', 'placement' => array_filter(array('kind' => 'shared_shell', 'source_path' => $sourcePath, 'template_slugs' => $templateSlugs, 'excluded_template_slugs' => $excludedTemplateSlugs), static fn(mixed $value): bool => array() !== $value && null !== $value), 'canonical_block_markup' => $partMarkup, 'metadata' => array(), 'document_metadata' => array('source_context' => array('source_path' => $sourcePath . '#' . $area, 'kind' => 'template_part'), 'title' => ucfirst($area), 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => array(), 'links' => array(), 'scripts' => array()), 'provenance' => self::shellProvenance($area, 'extracted', 'responsive_variant_partition', $provenanceCandidates, hash('sha256', implode("\0", $absorbed['identities']))), 'reconciliation_identity' => WordPressSitePlan::identity('template-part', $sourcePath . '#' . $area, 'parts/' . $partSlug . '.html'), 'content_hash' => WordPressSitePlan::contentHash($partMarkup)) + (is_array($ancestorContext) ? array('ancestor_context' => $ancestorContext) : array());
        $diagnostic = array('code' => 'wordpress_site_plan_shell_extracted', 'severity' => 'info', 'message' => "Extracted the dominant semantically equivalent {$area} shell cluster.", 'area' => $area, 'page_count' => count($withoutShells), 'applicable_page_count' => count($applicable), 'exclusions' => array_map(static fn(int $index, string $reason): array => array('source_path' => $pages[$index]['source_path'], 'reason' => $reason), array_keys($excluded), $excluded));
        return array('pages' => $withoutShells, 'part' => $part, 'diagnostic' => $diagnostic, 'runtime_declarations' => $runtimeDeclarations);
    }

    /**
     * The generic fallback templates always carry the dominant shell; excluded
     * routes get their own override templates. 'single' is bound even when no
     * captured route is a post. 'search' is never an applicable
     * page in its own right (WordPress synthesizes it), so it rides along
     * wherever 'index' is bound: both are the site's generic, non-singular
     * fallback templates. Null when two excluded routes need one override.
     *
     * @param array<int,array<string,mixed>> $applicable
     * @param array<int,mixed> $selected Applicable pages that carry the shell, by index.
     * @return array{0:list<string>,1:list<string>}|null Template slugs and excluded template slugs.
     */
    private static function shellTemplateSlugs(array $applicable, array $selected): ?array
    {
        if (count($selected) === count($applicable)) return array(WordPressSitePlan::NATIVE_TEMPLATE_SLUGS, array());
        $templateSlugs = array_merge(WordPressSitePlan::NATIVE_QUERY_TEMPLATE_SLUGS, array('single'));
        $overrides = array();
        foreach ($applicable as $index => $page) {
            $carries = isset($selected[$index]);
            if (!empty($page['entrypoint'])) { if ($carries) $templateSlugs[] = 'front-page'; continue; }
            $templateSlugs[] = 'page' === ($page['post_type'] ?? null) ? 'page' : 'single';
            if ($carries) continue;
            $slug = TemplateSlugs::forPage($page);
            if (isset($overrides[$slug])) return null;
            $overrides[$slug] = true;
        }
        return array(array_values(array_unique($templateSlugs)), array_keys($overrides));
    }

    /**
     * Excluded pages whose responsive variants still match the absorbed shell
     * identities adopt it too, unless a variant landmark carries a runtime binding.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,string> $withoutShells @param array<int,string> $excluded Exclusion reasons by index.
     * @param array<int,string> $identities @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array{0:array<int,string>,1:array<int,string>} Pages without shells, and the exclusions that remain.
     */
    private function withAdoptedVariantShells(array $pages, array $withoutShells, array $excluded, string $area, array $identities, array $runtimeDeclarations): array
    {
        foreach (array_keys($excluded) as $index) {
            if ($this->variantLandmarksContainRuntimeBinding($pages[$index], $area, $runtimeDeclarations)) continue;
            $adopted = $this->stripMatchingVariantLandmarks($pages[$index]['canonical_block_markup'], $area, $identities, true);
            if (null === $adopted || $this->discovery->retainsResponsiveVariantLandmark($adopted, $area)) continue;
            $withoutShells[$index] = $adopted;
            unset($excluded[$index]);
        }
        return array($withoutShells, $excluded);
    }

    /**
     * Hoist viewport-partitioned chrome into one part instead of leaving the
     * other variant page-owned. Returns false when the landmarks are not a
     * consistent per-viewport set, so the caller keeps the page-owned guard.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,int> $indexes
     * @param array<int,array<int,array<string,mixed>>> $candidates
     * @param array<int,string> $withoutShells
     * @param array<int,array<string,mixed>> $runtimeDeclarations
     * @return array{pages:array<int,string>,markup:string,common_footer:?string,identities:array<string,string>,ancestor_context:array<string,mixed>}|false|null
     */
    private function absorbResponsiveVariantLandmarks(array $pages, array $indexes, string $area, array $candidates, array $withoutShells, array $runtimeDeclarations): array|false|null
    {
        $byPage = array();
        $cleanOriginal = array();
        foreach ($indexes as $index) {
            $scoped = $this->scopedVariantLandmarks($pages[$index]['canonical_block_markup'], $area);
            if (null === $scoped || count($scoped) < 2) continue;
            $sourceIdentities = $pages[$index]['_source_shared_variant_identities'][$area] ?? array();
            foreach ($scoped as &$rows) {
                foreach ($rows as &$row) $row = self::withVariantSourceIdentity($row, $sourceIdentities);
                unset($row);
            }
            unset($rows);
            $blocked = false;
            foreach ($scoped as $rows) {
                if (1 !== count(array_unique(array_column($rows, 'identity_markup')))) $blocked = true;
                foreach ($rows as $row) {
                    if ($this->shellContainsRuntimeBinding($runtimeDeclarations, $pages[$index], $row['offset'], $row['length'])) $blocked = true;
                }
            }
            if ($blocked) continue;
            $candidate = $candidates[$index][0] ?? null;
            $byPage[$index] = $scoped;
            $cleanOriginal[$index] = !is_array($candidate) || !$this->candidateOverlapsVariantLandmark((string) ($candidate['markup'] ?? ''), $candidate, $scoped);
        }
        if (array() === $byPage) return false;
        $variantClasses = array_keys($byPage[array_key_first($byPage)]);
        usort($variantClasses, static fn(string $left, string $right): int => self::responsiveVariantRank($left) <=> self::responsiveVariantRank($right) ?: strcmp($left, $right));
        $signatures = array();
        foreach ($byPage as $index => $scoped) {
            $sig = array();
            foreach ($variantClasses as $class) {
                if (!isset($scoped[$class]) || !is_array($scoped[$class])) continue 2;
                $sig[$class] = $scoped[$class][0]['identity_markup'];
            }
            $key = hash('sha256', implode("\0", $sig));
            $signatures[$key]['indexes'][] = $index;
            $signatures[$key]['sig'] = $sig;
        }
        uasort($signatures, static fn(array $left, array $right): int => count($right['indexes']) <=> count($left['indexes']));
        $dominant = reset($signatures);
        if (!is_array($dominant) || count($dominant['indexes']) < 2) return false;
        $identities = $dominant['sig'];
        $kept = array_fill_keys($dominant['indexes'], true);
        $pieces = array();
        $primaryContext = null;
        $backdropIds = array();
        $staticStartIds = array();
        $unwrapped = array();
        $sourceIndex = $dominant['indexes'][0];
        foreach ($variantClasses as $class) {
            $scoped = $byPage[$sourceIndex][$class];
            $candidate = $candidates[$sourceIndex][0] ?? null;
            $owned = is_array($candidate) && $this->candidateOwnsVariant($candidate, $scoped);
            $inner = RestingNavigation::markup($scoped[0]['template_part_markup'] ?? ($owned ? (string) $candidate['markup'] : (string) $scoped[0]['markup']));
            if ('' === trim($inner)) return false;
            if (null === $primaryContext && 0 === self::responsiveVariantRank($class)) $primaryContext = $scoped[0]['ancestor_context'] ?? null;
            foreach ((array) ($scoped[0]['ancestor_context']['backdrop_ids'] ?? array()) as $id) $backdropIds[(string) $id] = true;
            foreach ((array) ($scoped[0]['ancestor_context']['static_start_ids'] ?? array()) as $id) $staticStartIds[(string) $id] = true;
            $scopeClasses = $scoped[0]['ancestor_context']['variant_classes'][$class] ?? array($class);
            $shell = $scoped[0]['ancestor_context']['variant_shells'][$class] ?? null;
            if (null === $shell && array($class) === $scopeClasses) $unwrapped[$class] = $inner;
            $pieces[$class] = ShellCandidateDiscovery::variantVisibilityGroup(implode(' ', $scopeClasses), $inner, $shell);
        }
        if (null === $primaryContext) {
            $firstClass = $variantClasses[0];
            $primaryContext = $byPage[array_key_first($byPage)][$firstClass][0]['ancestor_context'] ?? null;
        }
        $cleaned = array();
        foreach (array_keys($kept) as $index) {
            $fromOriginal = !empty($cleanOriginal[$index]);
            $markup = $this->stripMatchingVariantLandmarks($fromOriginal ? $pages[$index]['canonical_block_markup'] : $withoutShells[$index], $area, $identities, $fromOriginal, $pages[$index]['_source_shared_variant_identities'][$area] ?? array());
            if (null === $markup || $this->discovery->retainsResponsiveVariantLandmark($markup, $area)) return false;
            $cleaned[$index] = $markup;
        }
        // The part renders every variant, so the backdrop ancestors of each
        // variant document are detached from it.
        $context = is_array($primaryContext) ? $primaryContext : array();
        $primaryClass = null;
        foreach ($variantClasses as $class) if (0 === self::responsiveVariantRank($class)) { $primaryClass = $class; break; }
        $primaryClass ??= $variantClasses[0];
        $context = (array) self::populationAncestorContext($context, RouteShellVariants::routeAncestorContexts($pages, array_keys($kept), static fn(int $index): mixed => $byPage[$index][$primaryClass][0]['ancestor_context'] ?? null));
        if (array() !== $backdropIds) $context['backdrop_ids'] = array_map('strval', array_keys($backdropIds));
        if (array() !== $staticStartIds) $context['static_start_ids'] = array_map('strval', array_keys($staticStartIds));
        // Plain routes may not load the device visibility stylesheet. Share
        // one copy only when both simple document wrappers hold the same blocks.
        $commonFooter = null;
        if ('footer' === $area && array(CaptureEvidence::DESKTOP_DOCUMENT_CLASS, CaptureEvidence::MOBILE_DOCUMENT_CLASS) === $variantClasses
            && isset($unwrapped[CaptureEvidence::DESKTOP_DOCUMENT_CLASS], $unwrapped[CaptureEvidence::MOBILE_DOCUMENT_CLASS])
            && $unwrapped[CaptureEvidence::DESKTOP_DOCUMENT_CLASS] === $unwrapped[CaptureEvidence::MOBILE_DOCUMENT_CLASS]) {
            $commonFooter = $unwrapped[CaptureEvidence::DESKTOP_DOCUMENT_CLASS];
        }
        return array('pages' => $cleaned, 'markup' => implode("\n", $pieces), 'common_footer' => $commonFooter, 'identities' => $identities, 'ancestor_context' => $context);
    }

    /**
     * @param array<string,string> $identities
     */
    private function stripMatchingVariantLandmarks(string $markup, string $area, array $identities, bool $requireAll, array $sourceIdentities = array()): ?string
    {
        $rows = $this->discovery->nestedLandmarkCandidates(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup), '', $area);
        $remove = array();
        $present = array();
        $scopeless = array() !== $rows;
        foreach ($rows as $row) if (null !== ShellCandidateDiscovery::responsiveVariantClass($row)) { $scopeless = false; break; }
        if ($scopeless) {
            // A plain document carries no capture-document scopes (as when one
            // viewport capture fails). It is adopted when its landmark equals
            // the rank-0 (primary) variant identity.
            $classes = array_keys($identities);
            usort($classes, static fn(string $left, string $right): int => self::responsiveVariantRank($left) <=> self::responsiveVariantRank($right) ?: strcmp($left, $right));
            $primary = array() === $classes ? null : $identities[$classes[0]];
            foreach ($rows as $row) {
                $edge = RouteShellVariants::routeEdge(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup), array(), $area, array(), $this->bindings);
                $at = $this->discovery->edgeLandmarkIndex($markup, $edge, $row['markup']);
                if (null !== $at) {
                    $range = RouteShellVariants::edgeRange($edge, $at + 1);
                    $edgeMarkup = substr($markup, $range['offset'], $range['length']);
                    if (self::captureEdgeIdentity((string) $primary) === self::captureEdgeIdentity($edgeMarkup)) $row = array_replace($row, $range, array('markup' => $edgeMarkup, 'identity_markup' => $primary));
                }
                if (null === $primary || $primary !== $row['identity_markup']) return null;
                $remove[] = $row;
            }
        } else {
            foreach ($rows as $row) {
                $row = self::withVariantSourceIdentity($row, $sourceIdentities);
                $class = ShellCandidateDiscovery::responsiveVariantClass($row);
                if (null === $class) return null;
                if (!isset($identities[$class]) || $identities[$class] !== $row['identity_markup']) return null;
                $present[$class] = true;
                $remove[] = $row;
            }
            if ($requireAll) foreach (array_keys($identities) as $class) if (!isset($present[$class])) return null;
        }
        usort($remove, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
        foreach ($remove as $row) {
            if ($row['markup'] !== substr($markup, $row['offset'], $row['length'])) return null;
            $markup = substr($markup, 0, $row['offset']) . substr($markup, $row['offset'] + $row['length']);
        }
        return '' === trim($markup) ? null : $markup;
    }

    /** @param array<string,mixed> $page @param array<int,array<string,mixed>> $runtimeDeclarations */
    private function variantLandmarksContainRuntimeBinding(array $page, string $area, array $runtimeDeclarations): bool
    {
        foreach ($this->discovery->nestedLandmarkCandidates(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($page['canonical_block_markup']), '', $area) as $row) {
            if (null === ShellCandidateDiscovery::responsiveVariantClass($row)) continue;
            if ($this->shellContainsRuntimeBinding($runtimeDeclarations, $page, $row['offset'], $row['length'])) return true;
        }
        return false;
    }

    /** @return array<string,array<int,array<string,mixed>>>|null */
    private function scopedVariantLandmarks(string $markup, string $area): ?array
    {
        $scoped = array();
        foreach ($this->discovery->documentLandmarks($markup, $area) as $row) {
            $class = ShellCandidateDiscovery::responsiveVariantClass($row);
            if (null === $class) return null;
            $scoped[$class][] = $row;
        }
        return $scoped;
    }

    /** @param array<string,array<int,array<string,mixed>>> $scoped */
    private function candidateOverlapsVariantLandmark(string $candidateMarkup, array $candidate, array $scoped): bool
    {
        $offset = isset($candidate['offset']) && is_int($candidate['offset']) ? $candidate['offset'] : null;
        $length = isset($candidate['length']) && is_int($candidate['length']) ? $candidate['length'] : strlen($candidateMarkup);
        foreach ($scoped as $rows) foreach ($rows as $row) {
            if ('' !== $candidateMarkup && (str_contains($candidateMarkup, $row['markup']) || str_contains($row['markup'], $candidateMarkup))) return true;
            if (null !== $offset && $row['offset'] >= $offset && $row['offset'] < $offset + $length) return true;
        }
        return false;
    }

    /** @param array<string,mixed> $candidate @param array<int,array<string,mixed>> $rows */
    private function candidateOwnsVariant(array $candidate, array $rows): bool
    {
        $candidateMarkup = (string) ($candidate['markup'] ?? '');
        $offset = isset($candidate['offset']) && is_int($candidate['offset']) ? $candidate['offset'] : null;
        $length = isset($candidate['length']) && is_int($candidate['length']) ? $candidate['length'] : strlen($candidateMarkup);
        foreach ($rows as $row) {
            if ('' !== $candidateMarkup && (str_contains($candidateMarkup, $row['markup']) || $candidateMarkup === $row['markup'])) return true;
            if (null !== $offset && $row['offset'] >= $offset && $row['offset'] < $offset + $length) return true;
        }
        return false;
    }

    private static function responsiveVariantRank(string $class): int
    {
        if (in_array($class, array(CaptureEvidence::DESKTOP_DOCUMENT_CLASS, CaptureEvidence::DESKTOP_ONLY_CLASS, 'site-document-variant-default'), true)) return 0;
        if (in_array($class, array(CaptureEvidence::MOBILE_DOCUMENT_CLASS, CaptureEvidence::MOBILE_ONLY_CLASS), true)) return 1;
        return 2;
    }

    /** @param array<string,mixed> $candidate */
    private function withoutNestedShell(string $markup, array $candidate, string $replacement = ''): ?string
    {
        $identity = (string) ($candidate['identity_markup'] ?? '');
        $area = (string) ($candidate['area'] ?? '');
        $matches = array();
        if ('' !== $identity && '' !== $area) {
            foreach ($this->discovery->nestedLandmarkCandidates(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup), (string) ($candidate['source_path'] ?? ''), $area) as $row) {
                if ($identity === ($row['identity_markup'] ?? null)) $matches[] = $row;
            }
            if (array() === $matches) {
                $headers = array();
                $footers = array();
                $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
                $this->discovery->collectNestedChrome($index, $index->topLevel(), $headers, $footers);
                foreach (('footer' === $area ? $footers : $headers) as $row) {
                    if ($identity === ($row['identity_markup'] ?? null)) {
                        $matches[] = $row;
                    }
                }
            }
        }
        if (array() === $matches) {
            $ranges = $this->nestedShellRanges($markup, $candidate, $area);
            if (array() === $ranges) return null;
            $matches = $ranges;
            $rows = array_merge(array($candidate), $candidate['additional_ranges'] ?? array());
        } else {
            $rows = $matches;
        }
        // A part that leaves the page takes the spacers above its chrome; one
        // referenced in place leaves them where they are. Each spacer keeps
        // its distance to its own chrome, which may have moved since discovery.
        if ('' === $replacement) {
            foreach ($rows as $row) {
                if (!is_array($row) || array() === ($row['leading_spacers'] ?? array())) continue;
                $range = $this->nestedShellRange($markup, (string) ($row['markup'] ?? ''), isset($row['offset']) && is_int($row['offset']) ? $row['offset'] : null);
                // Chrome that cannot be located stays, and so do its spacers.
                if (null === $range) continue;
                foreach ($row['leading_spacers'] as $spacer) {
                    $offset = $range['offset'] - ($row['offset'] - $spacer['offset']);
                    if ($offset < 0 || $spacer['markup'] !== substr($markup, $offset, $spacer['length'])) return null;
                    $matches[] = array('offset' => $offset, 'length' => $spacer['length']);
                }
            }
        }
        usort($matches, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
        foreach ($matches as $row) $markup = substr($markup, 0, $row['offset']) . (empty($row['landmark_end']) ? $replacement : '') . substr($markup, $row['offset'] + $row['length']);
        return $markup;
    }

    /**
     * One range per shell copy. Leading chrome is one copy in two ranges; the
     * second only closes its landmark, so a reference replaces the first alone.
     *
     * @param array<string,mixed> $candidate
     * @return array<int,array{offset:int,length:int,landmark_end?:true}>
     */
    private function nestedShellRanges(string $markup, array $candidate, string $area): array
    {
        if (!empty($candidate['nested_shell'])) {
            $leading = $candidate['shared_leading'] ?? null;
            if (is_array($leading)) {
                $box = $this->nestedShellRange($markup, $leading['markup'], $candidate['offset']);
                if (null === $box) return array();
                $shift = $box['offset'] - $candidate['offset'];
                // Unwrap the landmark as its chrome leaves, retaining native route blocks.
                return array(
                    array('offset' => $box['offset'], 'length' => $leading['end'] - $candidate['offset']),
                    array('offset' => $leading['closing'] + $shift, 'length' => $candidate['offset'] + $candidate['length'] - $leading['closing'], 'landmark_end' => true),
                );
            }
            $ranges = array();
            $primary = $this->nestedShellRange($markup, (string) ($candidate['markup'] ?? ''), isset($candidate['offset']) && is_int($candidate['offset']) ? $candidate['offset'] : null);
            if (is_array($primary)) $ranges[] = $primary;
            foreach ($candidate['additional_ranges'] ?? array() as $extra) {
                if (!is_array($extra) || !is_string($extra['markup'] ?? null)) continue;
                $range = $this->nestedShellRange($markup, $extra['markup'], isset($extra['offset']) && is_int($extra['offset']) ? $extra['offset'] : null);
                if (is_array($range)) $ranges[] = $range;
            }
            return $ranges;
        }
        $range = $this->discovery->topLevelShellRange(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup), $area, (string) ($candidate['markup'] ?? ''), isset($candidate['offset']) && is_int($candidate['offset']) ? $candidate['offset'] : null);
        return is_array($range) ? array($range) : array();
    }

    /**
     * @return array{offset:int,length:int}|null
     */
    private function nestedShellRange(string $markup, string $candidateMarkup, ?int $offset = null): ?array
    {
        if ('' === $candidateMarkup) return null;
        // The candidate already knows its block-tree position (computed by
        // ancestry, not by searching for its bytes). Trusting it here — after
        // confirming it still holds this content — is what makes a page with
        // two byte-identical shell fragments extract deterministically instead
        // of an unrelated duplicate elsewhere in the page manufacturing
        // ambiguity for a structurally unique candidate.
        if (null !== $offset && $offset >= 0 && $candidateMarkup === substr($markup, $offset, strlen($candidateMarkup))) {
            return array('offset' => $offset, 'length' => strlen($candidateMarkup));
        }
        $found = strpos($markup, $candidateMarkup);
        if (false === $found) return null;
        if (false !== strpos($markup, $candidateMarkup, $found + 1)) return null;
        return array('offset' => $found, 'length' => strlen($candidateMarkup));
    }

    public function replaceTopLevelShell(string $markup, string $area, string $replacement, string $candidateMarkup = '', ?int $offset = null): ?string
    {
        $range = $this->discovery->topLevelShellRange(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup), $area, $candidateMarkup, $offset);
        return is_array($range) ? substr($markup, 0, $range['offset']) . $replacement . substr($markup, $range['offset'] + $range['length']) : null;
    }

    /**
     * The member whose copy a shared part keeps. Members' captures can differ
     * in which viewport entrances they observed (an element already visible
     * when the observer attached records only its settled state), and the
     * rest of each copy's state settled the same race, so the part keeps one
     * whole member copy rather than combining evidence across members: the
     * member that observed the most entrances among those the cluster's own
     * preferences (the entry route's wordmark, scroll state) treat alike.
     * Among equal entrance counts, prefer the member that observed the most
     * startup canvases: the runtime cannot prove an entrance on a canvas its
     * evidence does not name. Ties keep the cluster's copy, then the earliest
     * member.
     *
     * @param array<int,array<string,mixed>> $pages @param array<string,mixed> $first @param list<int> $indexes @param array<int,array<int,array<string,mixed>>> $candidates
     * @return array<string,mixed>
     */
    private static function entranceRepresentative(array $pages, array $first, array $indexes, array $candidates): array
    {
        foreach ($indexes as $index) if (!empty($first['wordmark_route_state']) && !empty($pages[$index]['entrypoint']) && ($pages[$index]['source_path'] ?? null) === ($first['source_path'] ?? null)) return $first;
        $entrances = static function (array $row): array {
            $markup = (string) ($row['template_part_markup'] ?? '');
            // The evidence's quotes are literal, entities, or block-comment escapes of either.
            return array(substr_count($markup, CaptureEvidence::VIEWPORT_ENTRANCE), (int) preg_match_all('/started(?:"|&quot;|\\\\u0022|\\\\u0026quot;):/', $markup));
        };
        $best = $first;
        $most = $entrances($first);
        foreach ($indexes as $index) {
            $candidate = $candidates[$index][0] ?? null;
            if (!is_array($candidate) || $entrances($candidate) <= $most || self::prefersScrollStateCarrier($first, $candidate) || self::prefersScrollStateCarrier($candidate, $first)) continue;
            $best = $candidate;
            $most = $entrances($candidate);
        }
        return $best;
    }

    /** @param array<string,mixed> $candidate @param array<string,mixed> $current */
    private static function prefersScrollStateCarrier(array $candidate, array $current): bool
    {
        $hasState = static fn(array $row): bool => str_contains((string) ($row['markup'] ?? ''), '/scroll-state') || str_contains((string) ($row['markup'] ?? ''), 'blocksEngineScrollState');
        return $hasState($candidate) && !$hasState($current);
    }

}
