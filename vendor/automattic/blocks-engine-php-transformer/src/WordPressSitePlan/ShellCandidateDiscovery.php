<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;

/** Finds header and footer candidates and their positions in the source block tree. */
final class ShellCandidateDiscovery
{
    /** @var array<string,\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex> Block indexes of page markup this extraction has read, by markup. */
    private array $markupIndexes = array();
    /** @var array<string,array<string,array<int,array<string,mixed>>>> Unattributed landmark rows of page markup, by area and markup. */
    private array $documentLandmarks = array();
    private static int $landmarkScans = 0;
    /** What the captured pages say follows their footers. */
    public readonly ClosedDialogTails $closedDialogTails;

    public function __construct(
        private readonly RouteLinks $links,
        private readonly ShellRuntimeBindings $bindings = new ShellRuntimeBindings()
    ) {
        $this->closedDialogTails = new ClosedDialogTails();
    }

    /**
     * Capture-document siblings after the root owning main are page chrome,
     * not article content. Keep their device scope when moving them to the
     * shared single template. Visibility is deliberately irrelevant: hidden
     * blocks inside main (and ordinary authored wrappers) remain content.
     * Runtime-bound siblings stay put rather than stranding their bindings.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $runtimeDeclarations
     * @param array<int,array<string,mixed>> $runtimeEntityRecords
     * @return array{pages:array<int,array<string,mixed>>,chrome:array<string,string>,diagnostics:array<int,array<string,mixed>>}
     */
    public function separateCaptureDocumentChrome(array $pages, array $runtimeDeclarations, array $runtimeEntityRecords = array()): array
    {
        $this->bindings->resolveManifestEntities($runtimeDeclarations, $runtimeEntityRecords);
        $chrome = array();
        $variants = array();
        $diagnostics = array();
        $postCount = count(array_filter($pages, static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
        foreach ($pages as $index => $page) {
            if ('post' !== ($page['post_type'] ?? null)) continue;
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            $nodes = self::blockNodes(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup));
            $removals = array();
            foreach (self::topLevelNodeIds($nodes) as $id) {
                $wrapper = $nodes[$id];
                $children = $wrapper['children'];
                if (count($children) < 2) continue;
                $opening = substr($markup, $wrapper['offset'], $nodes[$children[0]]['offset'] - $wrapper['offset']);
                if (!preg_match('/\bclass="([^"]*)"/', $opening, $match)) continue;
                $classes = preg_split('/\s+/', $match[1]) ?: array();
                if (array() === array_filter($classes, CaptureEvidence::isDeviceDocumentClass(...))) continue;
                $roots = array();
                foreach ($children as $position => $child) {
                    if (self::nodesHoldMain($markup, $nodes, array($child))) $roots[] = $position;
                }
                if (1 !== count($roots)) continue;
                // The content root contains main; main itself is not the root.
                // In a flat header/main/footer document the footer remains the
                // shell extractor's responsibility, not a trailing scaffold.
                $root = $nodes[$children[$roots[0]]];
                if (preg_match('/"tagName"\s*:\s*"main"/', $root['attributes'])) continue;
                $leading = array_slice($children, 0, $roots[0]);
                $trailing = array_slice($children, $roots[0] + 1);
                if (array() === $leading && array() === $trailing) continue;
                $closing = substr($markup, $nodes[$children[count($children) - 1]]['end'], $wrapper['end'] - $nodes[$children[count($children) - 1]]['end']);
                $device = CaptureEvidence::deviceDocumentProfile((string) current(array_filter($classes, CaptureEvidence::isDeviceDocumentClass(...)))) ?? 'desktop';
                $sides = array_fill_keys($leading, 'leading') + array_fill_keys($trailing, 'trailing');
                foreach ($sides as $child => $side) {
                    $range = array('offset' => $nodes[$child]['offset'], 'length' => $nodes[$child]['end'] - $nodes[$child]['offset']);
                    $bindings = $this->bindings->runtimeBindingsInRanges($runtimeDeclarations, $page, array($range));
                    if ($bindings['blocked'] || array() !== $bindings['refs']) continue;
                    $sibling = substr($markup, $range['offset'], $range['length']);
                    // Compare complete sibling content, not just its outer shell:
                    // avatar lists and other per-request data are not design.
                    $identity = ChromeIdentity::document($sibling);
                    $variants[$device]['opening'] ??= $opening;
                    $variants[$device]['closing'] ??= $closing;
                    $variants[$device]['siblings'][$identity]['copies'][$sibling][(string) $page['source_path']] = true;
                    $variants[$device]['siblings'][$identity]['position'] = $side;
                    $variants[$device]['siblings'][$identity]['sides'][$side] = true;
                    $variants[$device]['siblings'][$identity]['sources'][(string) $page['source_path']] = true;
                    $removals[] = $range;
                }
            }
            if (array() === $removals) continue;
            usort($removals, static fn(array $a, array $b): int => $b['offset'] <=> $a['offset']);
            foreach ($removals as $range) $markup = substr_replace($markup, '', $range['offset'], $range['length']);
            $pages[$index]['canonical_block_markup'] = $markup;
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($markup);
        }
        $shared = '';
        foreach ($variants as $variant) {
            $leading = ''; $trailing = '';
            [$placed, $omitted] = self::sharedDocumentSiblings($variant['siblings'], $postCount);
            foreach ($placed as $sibling) {
                if ('leading' === $sibling['position']) $leading .= $sibling['markup']; else $trailing .= $sibling['markup'];
            }
            foreach ($omitted as $sibling) {
                preg_match('/"anchor"\s*:\s*"([^"]+)"|\bid="([^"]+)"|\bclass="([^"]+)"/', $sibling['markup'], $label);
                $anchor = $label[1] ?? '';
                if ('' === $anchor) $anchor = $label[2] ?? '';
                if ('' === $anchor) $anchor = $label[3] ?? 'unlabelled sibling';
                foreach (array_keys($sibling['sources']) as $source) {
                    $diagnostics[] = array('code' => 'wordpress_site_plan_document_chrome_varying_omitted', 'severity' => 'info', 'source_path' => $source, 'anchor_or_class' => $anchor, 'message' => 'Omitted per-post document chrome (' . $anchor . '); per-request output is not shared template design.');
                }
            }
            if ('' !== $leading || '' !== $trailing) $shared .= $variant['opening'] . $leading . '<!-- wp:post-content /-->' . $trailing . $variant['closing'];
        }
        if ('' !== $shared) $chrome['single'] = $shared;
        return array('pages' => $pages, 'chrome' => $chrome, 'diagnostics' => $diagnostics);
    }

    /**
     * The siblings every post holds, and those that stay out of the template.
     *
     * Siblings on one side with the same content are copies of one element. A
     * post can hold several of them (a hidden and a visible one), so as many
     * are placed as every post has, those most posts agree on first. A dialog
     * is placed when only some posts have it: their buttons still open it.
     *
     * @param array<string,array{copies:array<string,array<string,true>>,position:string,sides:array<string,true>,sources:array<string,true>}> $siblings
     * @return array{0:list<array{markup:string,position:string}>,1:list<array{markup:string,sources:array<string,true>}>}
     */
    private static function sharedDocumentSiblings(array $siblings, int $postCount): array
    {
        // Sorts are stable, so source order settles a tie.
        $mostPosts = static fn(array $left, array $right): int => count($right) <=> count($left);
        $groups = array();
        foreach ($siblings as $identity => $sibling) {
            uasort($sibling['copies'], $mostPosts);
            $siblings[$identity]['markup'] = (string) array_key_first($sibling['copies']);
            $group = 1 === count($sibling['sides']) ? $sibling['position'] . ChromeIdentity::documentContent($siblings[$identity]['markup']) : $identity;
            $groups[$group][$identity] = $sibling['sources'];
        }
        $placed = array();
        $omitted = array();
        foreach ($groups as $members) {
            $held = array_count_values(array_merge(...array_map('array_keys', array_values($members))));
            $shared = count($held) === $postCount ? min($held) : 0;
            // A closed dialog shows nothing until its own button opens it, so
            // posts captured without it are no reason to take it from the rest.
            if (0 === $shared && array() !== self::dialogTriggerIds($siblings[array_key_first($members)]['markup'])) $shared = min($held);
            $slots = array_slice(array_keys($members), 0, $shared);
            uasort($members, $mostPosts);
            $chosen = array_slice(array_keys($members), 0, $shared);
            // A copy first seen on a later post takes the place of the one it replaces.
            $moved = array_diff($chosen, $slots);
            foreach ($slots as $slot) $placed[$slot] = $siblings[in_array($slot, $chosen, true) ? $slot : array_shift($moved)];
            // A post is only missing a copy when it holds more than were placed.
            foreach (array_diff(array_keys($members), $chosen) as $identity) {
                $sources = array_filter($members[$identity], static fn(string $source): bool => $held[$source] > $shared, ARRAY_FILTER_USE_KEY);
                if (array() !== $sources) $omitted[$identity] = array('sources' => $sources) + $siblings[$identity];
            }
        }
        // Placed and omitted siblings keep the order the posts have them in.
        $inOrder = static fn(array $rows): array => array_values(array_intersect_key(array_replace($siblings, $rows), $rows));
        return array($inOrder($placed), $inOrder($omitted));
    }

    /**
     * Compare generated markers by their emitted rules, including conditional
     * context. The emitted copy keeps its original class, so support-CSS
     * projection still sees its rules.
     *
     * Without any applying rule a control, attribute or typography marker stays
     * significant: a runtime binding or an unseen stylesheet can still name it.
     * A presentational marker (text, semantic or source-tag) that no rule of
     * the page's stylesheets applies to is inert there and leaves identity,
     * like a route that never allocated it.
     *
     * Whether an arm applies is read without its dynamic state suffix (`:hover`
     * cannot select an element its stateless arm misses). An arm the matcher
     * cannot read is first broadened by dropping its functional pseudo-classes;
     * it applies unless that broader arm, which selects every element the
     * original does, matches nothing here.
     *
     * @param array{assets: array<int|string, array{arms: list<array{0: list<string>, 1: string, 2: string}>, classes: array<string, list<int>>}>} $markerArms
     *        Marker arms of each stylesheet, shared by every comparison of one
     *        footer pass. Parsed arms come from the matcher's bounded cache:
     *        a pass-long copy of every parsed arm grew with the arms.
     */
    public static function engineMarkerChromeIdentity(string $markup, string $source, array $assets, array &$markerArms, string $documentMarkup): string
    {
        preg_match_all('/\bblocks-engine-responsive-typography-[a-f0-9]+\b/', $markup, $typography);
        $classes = array_unique(array_merge(EngineMarker::all($markup), $typography[0]));
        if (array() === $classes) return $markup;
        $replacements = array();
        $inert = array();
        // Read the original copy, not its normalized identity, with its document
        // ancestors intact. Boundary comments add no selector-visible wrapper.
        // Parsed only when an arm has to be matched against the copy.
        $elements = null;
        // Whether an arm applies depends on the arm and this copy's elements,
        // not on which of its marker classes is being compared. Compacted
        // marker groups name hundreds of markers in one arm.
        $applies = array();
        // Inline style elements can name a marker outside the stylesheets.
        $evidenced = !str_contains($documentMarkup, '<style');
        foreach ($classes as $class) {
            $kind = EngineMarker::withoutDocumentSeeds($class);
            if ($kind === $class) $kind = 'blocks-engine-responsive-typography';
            $rules = array();
            $stylesheets = 0;
            foreach ($assets as $assetIndex => $asset) {
                if ('css' !== ($asset['kind'] ?? null) || !StylesheetActivation::active($asset) || !RouteShellVariants::stylesheetAppliesToPages($asset, array($source))) continue;
                ++$stylesheets;
                $index = $markerArms['assets'][$assetIndex] ??= self::stylesheetMarkerArms((string) ($asset['content'] ?? ''));
                // A grouped rule can name several documents' copies. Compare
                // only the arms emitted for this marker, not its neighbours.
                foreach ($index['classes'][$class] ?? array() as $armIndex) {
                    [$ancestors, $arm, $body] = $index['arms'][$armIndex];
                    if (!isset($applies[$arm])) {
                        $parsed = CssSelectorMatcher::parse($arm);
                        if (!$parsed['supported'] && null !== ($broader = self::broaderArm($arm))) $parsed = CssSelectorMatcher::parse($broader);
                        $applies[$arm] = !$parsed['supported'];
                        if (!$applies[$arm]) {
                            $elements ??= self::chromeBoundaryElements(HtmlSerialization::parseDocument('<html><body>' . $documentMarkup . '</body></html>'));
                            foreach ($elements as $element) {
                                $match = CssSelectorMatcher::matches($element, $parsed, true);
                                $applies[$arm] = !$match['supported'] || $match['matches'];
                                if ($applies[$arm]) break;
                            }
                        }
                    }
                    if ($applies[$arm]) $rules[] = array($ancestors, str_replace($class, $kind, trim($arm)), trim($body));
                }
            }
            if (array() !== $rules) $replacements[$class] = $kind . '-' . RuntimeDeclarations::hash($rules);
            elseif ($evidenced && $stylesheets > 0 && self::presentationalMarker($class)) $inert[] = preg_quote($class, '/');
        }
        $markup = strtr($markup, $replacements);
        if (array() === $inert) return $markup;
        $inert = '(?:' . implode('|', $inert) . ')(?![\w-])';
        return preg_replace(array('/\s+' . $inert . '/', '/(?<=")' . $inert . '\s*/'), '', $markup) ?? $markup;
    }

    private static function presentationalMarker(string $class): bool
    {
        $kind = EngineMarker::markerKind($class);
        return null !== $kind && (in_array($kind, array('richtext', 'semantic'), true) || str_starts_with($kind, 'source-'));
    }

    /**
     * The arm without its functional pseudo-classes (`:is()`, `:where()`,
     * `:not()`, `:has()` and the like), or null when nothing was dropped or
     * the arm addresses a pseudo-element. Each drop only removes a condition
     * from its compound, so the result selects every element the arm does.
     */
    private static function broaderArm(string $arm): ?string
    {
        if (str_contains($arm, '::')) return null;
        $broader = '';
        $length = strlen($arm);
        $dropped = false;
        for ($i = 0; $i < $length; ++$i) {
            $char = $arm[$i];
            if ('"' === $char || "'" === $char) {
                $end = $i + 1;
                while ($end < $length && $arm[$end] !== $char) $end += '\\' === $arm[$end] ? 2 : 1;
                $broader .= substr($arm, $i, $end - $i + 1);
                $i = $end;
                continue;
            }
            if ('\\' === $char) {
                $broader .= substr($arm, $i, 2);
                ++$i;
                continue;
            }
            if ('[' === $char) {
                $end = strpos($arm, ']', $i);
                if (false === $end) return null;
                $broader .= substr($arm, $i, $end - $i + 1);
                $i = $end;
                continue;
            }
            if (':' === $char && 1 === preg_match('/\\G:[A-Za-z-]+\\(/', $arm, $match, 0, $i)) {
                $depth = 0;
                for ($end = $i + strlen($match[0]) - 1; $end < $length; ++$end) {
                    if ('(' === $arm[$end]) ++$depth;
                    elseif (')' === $arm[$end] && 0 === --$depth) break;
                }
                if ($end >= $length) return null;
                $i = $end;
                $dropped = true;
                // A compound left with no simple selector still selects any element.
                if ('' === $broader || preg_match('/[\\s>+~]$/', $broader)) $broader .= '*';
                continue;
            }
            $broader .= $char;
        }
        return $dropped ? $broader : null;
    }

    /**
     * Elements between the `engine-chrome-start` and `engine-chrome-end`
     * boundary comments, in document order: those with a start comment before
     * them and an end comment after their subtree (XPath `preceding::` and
     * `following::`). One walk numbers every node in document order, so each
     * element is decided by its own position and the end of its subtree; the
     * equivalent XPath scans the document on both axes for every element,
     * quadratic in the page.
     *
     * @return list<\DOMElement>
     */
    public static function chromeBoundaryElements(\DOMDocument $document): array
    {
        $position = 0;
        $firstStart = null;
        $lastEnd = null;
        $spans = array();
        $visit = static function (\DOMNode $node) use (&$visit, &$position, &$firstStart, &$lastEnd, &$spans): void {
            foreach ($node->childNodes as $child) {
                $start = ++$position;
                if ($child instanceof \DOMComment) {
                    if ('engine-chrome-start' === $child->data) $firstStart ??= $start;
                    elseif ('engine-chrome-end' === $child->data) $lastEnd = $start;
                } elseif ($child instanceof \DOMElement) {
                    $visit($child);
                    $spans[$start] = array($child, $position);
                }
            }
        };
        $visit($document);
        if (null === $firstStart || null === $lastEnd) return array();
        ksort($spans);
        $elements = array();
        foreach ($spans as $start => [$element, $end]) {
            if ($start > $firstStart && $lastEnd > $end) $elements[] = $element;
        }
        return $elements;
    }

    /**
     * Selector arms of one stylesheet that name a generated-marker class
     * (`.class` not continued by another identifier character), in source
     * order with the rule's conditional ancestors and body, and the arms
     * naming each such class.
     *
     * @return array{arms: list<array{0: list<string>, 1: string, 2: string}>, classes: array<string, list<int>>}
     */
    private static function stylesheetMarkerArms(string $stylesheet): array
    {
        $index = array('arms' => array(), 'classes' => array());
        if (!str_contains($stylesheet, '.blocks-engine-')) return $index;
        (new CssStylesheetTransformer())->visitStyleRules($stylesheet, static function (string $selector, string $body, array $ancestors) use (&$index): void {
            if (!str_contains($selector, '.blocks-engine-')) return;
            foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
                if (!preg_match_all('/\.(blocks-engine-[\w-]*)/', $arm, $named)) continue;
                $armIndex = count($index['arms']);
                $index['arms'][] = array($ancestors, $arm, $body);
                foreach (array_unique($named[1]) as $class) $index['classes'][$class][] = $armIndex;
            }
        });
        return $index;
    }

    /** Landmark scans run since process start, observable for bounded-work tests. */
    public static function landmarkScans(): int
    {
        return self::$landmarkScans;
    }

    /** One block index per distinct markup until releaseReadings(). */
    public function markupIndex(string $markup): \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex
    {
        return $this->markupIndexes[$markup] ??= new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
    }

    /**
     * Landmark rows of one markup and area without a source path. The scan is
     * a pure function of both, so areas, clusters and type populations share it.
     *
     * @return array<int,array<string,mixed>>
     */
    public function documentLandmarks(string $markup, string $area): array
    {
        return $this->documentLandmarks[$area][$markup] ??= $this->nestedLandmarkCandidates($this->markupIndex($markup), '', $area);
    }

    /**
     * Drops the block indexes and landmark rows of every markup read so far.
     * Extraction shares them between its passes; the plan's later stages read
     * rewritten markup and would only carry them to the end of the run.
     */
    public function releaseReadings(): void
    {
        $this->markupIndexes = array();
        $this->documentLandmarks = array();
    }

    /** @param array<string,mixed> $document @return array<int,array<string,mixed>> */
    public function shellCandidates(array $document, AssetReferenceCanonicalizer $references, string $canonical): array
    {
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($canonical);
        $candidates = array();
        foreach ($document['shell_artifacts'] ?? array() as $candidate) {
            if (!is_array($candidate) || !in_array($candidate['area'] ?? null, array('header', 'footer'), true) || !is_string($candidate['block_markup'] ?? null) || '' === trim($candidate['block_markup'])) continue;
            $sourcePath = WordPressSitePlan::value($document, 'source_path');
            $markup = $this->links->markup($references->content($candidate['block_markup'], $sourcePath), $sourcePath);
            // One rendered part serves every route; a page's own current item
            // is restored at render time, never frozen into the shared part.
            $templatePartMarkup = self::landmarkPartMarkup(RestingNavigation::markup($markup), (string) $candidate['area']);
            // Resolve this declared candidate's block-tree position now, while it is
            // still guaranteed unique for its area. Later removal reuses this
            // position directly instead of re-deriving it by searching for the
            // candidate's bytes, which a coincidental duplicate elsewhere in the
            // page could otherwise make ambiguous.
            $range = $this->topLevelShellRange($index, (string) $candidate['area'], $markup);
            $identity = ChromeIdentity::markup($markup);
            $row = array('area' => $candidate['area'], 'markup' => $markup, 'template_part_markup' => $templatePartMarkup, 'identity_markup' => $identity, 'source_path' => $sourcePath, 'source_hash' => ArrayField::string($candidate, 'source_hash'));
            if (is_array($range)) { $row['offset'] = $range['offset']; $row['length'] = $range['length']; }
            if ('header' === $row['area'] && is_array($range)) $row = $this->withLeadingHeaderChrome($index, $row);
            if ('header' === $row['area'] && is_array($range) && !isset($row['shared_leading'])) $row = self::withLeadingAnnouncements($index, $row);
            $candidates[] = $row;
        }
        $sourcePath = WordPressSitePlan::value($document, 'source_path');
        $occupiedAreas = array_column($candidates, 'area');
        $nestedLandmarks = $this->nestedLandmarkShellCandidates($index, $sourcePath, $occupiedAreas);
        if (array() === $nestedLandmarks) {
            return $this->withSameDocumentFragments(array_merge($candidates, $this->nestedChromeCandidates($index, $sourcePath, $occupiedAreas)), $sourcePath);
        }
        // A labelled landmark claims only its own area. Unlabeled chrome still
        // supplies the other one, so a page with a nested <footer> and an
        // unlabeled leading masthead shares both.
        $occupiedAreas = array_merge($occupiedAreas, array_column($nestedLandmarks, 'area'));
        return $this->withSameDocumentFragments(array_merge($candidates, $nestedLandmarks, $this->unlabeledChromeCandidates($index, $sourcePath, $occupiedAreas)), $sourcePath);
    }

    /**
     * Route links have already been resolved to plan paths. Only the owning
     * route's fragment links are portable to every page rendering this shell.
     * Keep source markup and ranges intact for structural removal.
     */
    private function withSameDocumentFragments(array $candidates, string $sourcePath): array
    {
        $normalize = function (string $markup) use ($sourcePath): string {
            return preg_replace_callback('/("(?:url|href)"\s*:\s*"|\bhref\s*=\s*[\'"])([^"\']+)([\'"])/i', fn(array $match): string =>
                $match[1] . $this->links->shellFragmentReference($match[2], $sourcePath) . $match[3], $markup) ?? $markup;
        };
        foreach ($candidates as &$candidate) {
            $markup = $normalize($candidate['markup']);
            if ($markup === $candidate['markup']) continue;
            $candidate['identity_markup'] = ChromeIdentity::markup($markup);
            $candidate['template_part_markup'] = $normalize($candidate['template_part_markup']);
            if (isset($candidate['inline_template_part_markup'])) $candidate['inline_template_part_markup'] = $normalize($candidate['inline_template_part_markup']);
        }
        unset($candidate);
        return $candidates;
    }

    /**
     * Nested unlabeled chrome: a leading sibling that contains navigation and
     * is not the main content, plus an optional trailing colophon group.
     *
     * The last-wrapper two-child shape (checkbox toggle + group of navigation
     * and page content) is one instance of that model and keeps its legacy
     * container fields so existing theme reconstruction stays intact.
     *
     * @param array<int,string> $occupiedAreas
     * @return array<int,array<string,mixed>>
     */
    private function nestedChromeCandidates(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, string $sourcePath, array $occupiedAreas = array()): array
    {
        $markup = $index->markup;
        $legacy = $this->legacyTwoChildChromeCandidate($index, $sourcePath);
        if (array() !== $legacy) {
            return $legacy;
        }
        return $this->unlabeledChromeCandidates($index, $sourcePath, $occupiedAreas);
    }

    /** @return array<int,array<string,mixed>> */
    private function legacyTwoChildChromeCandidate(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, string $sourcePath): array
    {
        $markup = $index->markup;
        $topLevel = $index->topLevel();
        foreach ($topLevel as $position => $wrapperRange) {
            $wrapper = substr($markup, $wrapperRange['offset'], $wrapperRange['length']);
            $preceding = $topLevel[$position - 1] ?? null;
            $toggle = is_array($preceding) ? substr($markup, $preceding['offset'], $preceding['length']) : '';
            // The responsive core/navigation overlay supersedes the only allowed
            // sibling: its legacy authored checkbox toggle.
            if (count($topLevel) !== $position + 1 || (0 < $position && (1 !== $position || !self::isCheckboxBlock($toggle)))) {
                continue;
            }
            $children = $index->children($wrapperRange);
            if (2 !== count($children) || !self::isGroupBlock($wrapper)) {
                continue;
            }
            $navigationChildren = array_values(array_filter(
                $children,
                static fn(array $range): bool => str_contains(substr($markup, $range['offset'], $range['length']), '<!-- wp:navigation ')
            ));
            if (1 !== count($navigationChildren)) {
                continue;
            }
            $chromeRange = $navigationChildren[0];
            $contentRange = current(array_filter($children, static fn(array $range): bool => $range !== $chromeRange));
            if (!is_array($contentRange) || !self::isGroupBlock(substr($markup, $contentRange['offset'], $contentRange['length']))) {
                continue;
            }
            $chrome = substr($markup, $chromeRange['offset'], $chromeRange['length']);
            // The navigation child holds the page itself when it also holds
            // the main landmark; its sibling is then a trailing layer.
            if (self::containsMainLandmark($chrome)) {
                continue;
            }
            $content = substr($markup, $contentRange['offset'], $contentRange['length']);
            $opening = self::blockOpeningMarkup($wrapper);
            if (null === $opening) {
                continue;
            }
            $contentOffset = $contentRange['offset'];
            $identity = ChromeIdentity::markup($chrome);
            if ('' === $identity) {
                continue;
            }
            return array(array(
                'area' => 'header',
                'markup' => $chrome,
                'template_part_markup' => self::landmarkPartMarkup(RestingNavigation::markup($chrome), 'header'),
                'identity_markup' => $identity,
                'source_path' => $sourcePath,
                'source_hash' => hash('sha256', $chrome),
                'legacy_container_opening' => $opening,
                'legacy_container_closing' => '<!-- /wp:group -->',
                'legacy_content_markup' => $content,
                'legacy_content_range' => array('offset' => $contentOffset, 'length' => $contentRange['length']),
                'legacy_page_markup' => $markup,
            ));
        }
        return array();
    }

    /**
     * A page's one header or footer that no landmark names: chrome found by its
     * place and its menu. Repeated or per-device copies are not a single row.
     *
     * @return list<array<string,mixed>>
     */
    public function unlabeledChromeRows(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, string $sourcePath, string $area): array
    {
        return array_values(array_filter(
            $this->unlabeledChromeCandidates($index, $sourcePath, array('header' === $area ? 'footer' : 'header')),
            static fn (array $row): bool => array() === $row['additional_ranges'] && !$row['device_document_bundle'] && !isset($row['device_copies'])
        ));
    }

    /**
     * @param array<int,string> $occupiedAreas
     * @return array<int,array<string,mixed>>
     */
    private function unlabeledChromeCandidates(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, string $sourcePath, array $occupiedAreas): array
    {
        $markup = $index->markup;
        $headers = array();
        $footers = array();
        $this->collectNestedChrome($index, $index->topLevel(), $headers, $footers);
        $candidates = array();
        foreach (array('header' => $headers, 'footer' => $footers) as $area => $rows) {
            if (in_array($area, $occupiedAreas, true) || array() === $rows) {
                continue;
            }
            // Repeated chrome must agree within a document scope, not across
            // devices. The ordered scope identities still compare across routes.
            $scoped = array();
            foreach ($rows as $row) $scoped[$row['capture_scope']][] = $row;
            ksort($scoped, SORT_STRING);
            $identities = array();
            foreach ($scoped as $scope => $scopeRows) {
                $unique = array_unique(array_column($scopeRows, 'identity_markup'));
                if (1 !== count($unique)) continue 2;
                $identities[$scope] = reset($unique);
            }
            $row = $rows[0];
            if ('' === ($row['identity_markup'] ?? '')) {
                continue;
            }
            $additional = array();
            foreach (array_slice($rows, 1) as $extra) {
                $additional[] = array(
                    'offset' => $extra['offset'],
                    'length' => $extra['length'],
                    'markup' => $extra['markup'],
                ) + (isset($extra['leading_spacers']) ? array('leading_spacers' => $extra['leading_spacers']) : array());
            }
            $partMarkups = array();
            foreach (array(true, false) as $withSpacers) $partMarkups[] = self::chromePartMarkup($row, $area, $withSpacers);
            $identity = $row['identity_markup'];
            if (1 < count(array_unique($identities)) || (1 < count($scoped) && !isset($scoped['']))) {
                if (isset($scoped[''])) continue;
                // Labelled landmarks (including leading chrome) already have
                // a responsive absorption path; do not preempt that ownership.
                if (array() !== $this->nestedLandmarkCandidates($index, $sourcePath, $area)) continue;
                $partMarkups = array();
                foreach (array(true, false) as $withSpacers) {
                    $pieces = array();
                    foreach ($scoped as $scopeRows) {
                        $variant = $scopeRows[0];
                        $pieces[] = self::variantVisibilityGroup($variant['capture_scope'], self::chromePartMarkup($variant, $area, $withSpacers), $variant['capture_scope_shell'] ?? null);
                    }
                    $partMarkups[] = implode("\n", $pieces);
                }
                $identity = json_encode($identities, JSON_THROW_ON_ERROR);
            }
            [$partMarkup, $inlinePartMarkup] = $partMarkups;
            $candidates[] = array(
                'area' => $area,
                'markup' => $row['markup'],
                'template_part_markup' => $partMarkup,
                'identity_markup' => $identity,
                'source_path' => $sourcePath,
                'source_hash' => $row['source_hash'],
                'nested_shell' => true,
                'device_document_bundle' => count($scoped) > 1 && !isset($scoped['']),
                'offset' => $row['offset'],
                'length' => $row['length'],
                'additional_ranges' => $additional,
            ) + (!empty($row['device_copies']) ? array('device_copies' => true) : array())
                + (isset($row['leading_spacers']) ? array('leading_spacers' => $row['leading_spacers']) : array())
                // A part referenced in place leaves the spacers where they are.
                + ($inlinePartMarkup !== $partMarkup ? array('inline_template_part_markup' => $inlinePartMarkup) : array());
        }
        return $candidates;
    }

    /**
     * @param array<int,array<string,mixed>> $headers
     * @param array<int,array<string,mixed>> $footers
     * @param array<int,array{offset:int,length:int}>|null $leading The empty blocks that precede `$ranges` in document order within their capture document, or null once content precedes them.
     */
    public function collectNestedChrome(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $ranges, array &$headers, array &$footers, string $captureScope = '', ?array $captureShell = null, ?array $leading = array()): void
    {
        $markup = $index->markup;
        if (array() === $ranges) return;
        // Empty decoration groups ahead of the header do not move it: the first
        // block that holds anything is the one that may be the header.
        $lead = 0;
        while ($lead < count($ranges) - 1 && self::isEmptyVisualGroup(substr($markup, $ranges[$lead]['offset'], $ranges[$lead]['length']))) ++$lead;
        // A text-only announcement bar above the navigation is part of the
        // masthead: the header runs from it through the navigation block,
        // whether it opens the main landmark or the document itself.
        $navAt = $lead;
        $leadsDocument = self::leadsMainDocument($index, $ranges[$lead]['offset']) || in_array($ranges[$lead], $index->topLevel(), true);
        while ($leadsDocument && $navAt < $lead + 2 && $navAt < count($ranges) - 1 && self::isLeadingAnnouncement(substr($markup, $ranges[$navAt]['offset'], $ranges[$navAt]['length']))) ++$navAt;
        if (!self::containsNavigation(substr($markup, $ranges[$navAt]['offset'], $ranges[$navAt]['length']))) $navAt = $lead;
        // A sibling bar that repeats the same menu is another device's copy
        // of the masthead (a desktop bar and a mobile bar, each shown by its
        // own media query), so the header runs through it as well.
        $menuAt = $navAt;
        $firstMenuBox = substr($markup, $ranges[$navAt]['offset'], $ranges[$navAt]['length']);
        $menu = self::menuItems($firstMenuBox);
        while ($navAt + 2 < count($ranges)) {
            $next = substr($markup, $ranges[$navAt + 1]['offset'], $ranges[$navAt + 1]['length']);
            if (array() !== $menu && $menu === self::menuItems($next)) { ++$navAt; continue; }
            // A drawer and an inline menu need not lower to the same menu
            // items. Complementary capture gates on the same authored header
            // prove that these adjacent boxes are one masthead all the same.
            $end = $ranges[$navAt]['offset'] + $ranges[$navAt]['length'];
            if ($navAt === $menuAt && '' === trim(substr($markup, $end, $ranges[$navAt + 1]['offset'] - $end)) && self::isDeviceHeaderPair($firstMenuBox, $next)) ++$navAt;
            break;
        }
        if (2 <= count($ranges) - $navAt) {
            $head = $ranges[$navAt];
            $start = $ranges[$lead]['offset'];
            $first = substr($markup, $start, $head['offset'] + $head['length'] - $start);
            // Capture documents are detection roots, not chrome: descend into
            // each device document instead of claiming its route content.
            if (!str_contains($first, CaptureEvidence::DOCUMENT_SCOPE) && self::containsNavigation($first) && !self::containsMainLandmark($first) && !self::chromeSplitIsInside($index, $head)) {
                // A hidden menu or dialog mounted after the block is not page
                // content. When only such layers follow a block that holds the
                // page heading, that block is the route itself, not chrome.
                $restHasContent = false;
                $restInFlow = false;
                foreach (array_slice($ranges, $navAt + 1) as $range) {
                    $sibling = substr($markup, $range['offset'], $range['length']);
                    if (self::isEmptyVisualGroup($sibling)) continue;
                    $restHasContent = true;
                    if (!self::isOutOfFlowChrome($sibling)) {
                        $restInFlow = true;
                        break;
                    }
                }
                if (!$restInFlow && 1 === preg_match('/<h1\b/i', $first)) $restHasContent = false;
                if ($restHasContent) {
                    $headers[] = self::withLeadingSpacers($markup, $this->nestedChromeRow($first, $start, strlen($first)), null === $leading ? null : array_merge($leading, array_slice($ranges, 0, $lead))) + array('capture_scope' => $captureScope, 'capture_scope_shell' => $captureShell) + ($navAt > $menuAt ? array('device_copies' => true) : array());
                    // A projected modal dialog mounts at the end of its document;
                    // it renders in the top layer, so the footer is the last
                    // sibling before it.
                    $lastIndex = count($ranges) - 1;
                    while ($lastIndex > $navAt && self::isCapturedModalDialogBlock(substr($markup, $ranges[$lastIndex]['offset'], $ranges[$lastIndex]['length']))) --$lastIndex;
                    $last = $ranges[$lastIndex];
                    $lastMarkup = substr($markup, $last['offset'], $last['length']);
                    if ($lastIndex > $navAt && self::isFooterChrome($lastMarkup)) {
                        $footers[] = $this->nestedChromeRow($lastMarkup, $last['offset'], $last['length']) + array('capture_scope' => $captureScope, 'capture_scope_shell' => $captureShell);
                    }
                    return;
                }
            }
        }
        foreach ($ranges as $position => $range) {
            $block = substr($markup, $range['offset'], $range['length']);
            // The empty blocks before this one still lead whatever it holds.
            $childLeading = $leading;
            if (null !== $childLeading && 0 < $position) {
                $previous = $ranges[$position - 1];
                $childLeading = self::hasEmptyContent(substr($markup, $previous['offset'], $previous['length'])) ? array_merge($childLeading, array($previous)) : null;
            }
            $leading = $childLeading;
            // Modal content is not document chrome, even when its editable
            // owner serializes as a Group. Never mine its children for parts.
            if (self::isCapturedModalDialogBlock($block)) continue;
            // A complete labelled shell owns its descendants. Looking for
            // unlabeled chrome inside it can mistake its link row for another
            // header and its trailing controls for a footer when a preceding
            // document sibling prevents the outer first-child match.
            $openingBlock = strstr($block, '-->', true) ?: '';
            if (1 === preg_match('/"tagName":"(?:header|footer)"|"role":"(?:banner|contentinfo)"/', $openingBlock)
                && !self::containsMainLandmark($block) && !str_contains($block, '<!-- wp:heading')) continue;
            $children = $index->children($range);
            if (array() === $children) continue;
            $opening = substr($markup, $range['offset'], $children[0]['offset'] - $range['offset']);
            $scope = $captureScope;
            $shell = $captureShell;
            // A capture document starts its own document order.
            if (str_contains($opening, CaptureEvidence::DOCUMENT_SCOPE)) $childLeading = array();
            if (str_contains($opening, CaptureEvidence::DOCUMENT_SCOPE) && preg_match('/\bclass="([^"]*)"/', $opening, $match)) {
                $classes = array_values(array_unique(preg_split('/\s+/', trim($match[1])) ?: array()));
                sort($classes, SORT_STRING);
                $scope = implode(' ', $classes);
                $shell = null;
                if (preg_match('/^<!--\s*wp:(\S+)\s+(\{.*?\})\s*-->/s', $opening, $comment)) {
                    $attrs = json_decode($comment[2], true);
                    foreach ($classes as $class) {
                        if (self::isResponsiveVariantClass($class) && is_array($attrs)) $shell = self::deviceDocumentShell($comment[1], $attrs, $class);
                    }
                }
            }
            $this->collectNestedChrome($index, $children, $headers, $footers, $scope, $shell, $childLeading);
        }
    }

    /**
     * An empty block that only reserves height (a spacer, or a box with a
     * minimum height) and comes before the header in document order holds
     * the header down from the top of its document. A header that leaves the
     * page renders before all page content, so those blocks leave with it and
     * keep their place above it. Only a run with nothing but empty blocks
     * before the header counts.
     *
     * @param array<string,mixed> $row
     * @param array<int,array{offset:int,length:int}>|null $leading
     * @return array<string,mixed>
     */
    private static function withLeadingSpacers(string $markup, array $row, ?array $leading): array
    {
        $spacers = array();
        foreach ($leading ?? array() as $range) {
            $block = substr($markup, $range['offset'], $range['length']);
            if (self::hasEmptyContent($block) && self::reservesHeight($block)) $spacers[] = array('offset' => $range['offset'], 'length' => $range['length'], 'markup' => $block);
        }
        if (array() === $spacers) return $row;
        $row['leading_spacers'] = $spacers;
        $row['identity_markup'] .= "\n" . ChromeIdentity::markup(implode('', array_column($spacers, 'markup')));
        return $row;
    }

    private static function reservesHeight(string $block): bool
    {
        return 1 === preg_match('/<!--\s*wp:spacer\b|"dimensions":\{[^{}]*"minHeight":/', $block);
    }

    /**
     * The template part markup for chrome rows, with each row's leading
     * spacers ahead of its landmark when the part leaves the page.
     *
     * @param array<string,mixed> $row
     */
    private static function chromePartMarkup(array $row, string $area, bool $withSpacers): string
    {
        $spacers = $withSpacers ? implode('', array_column($row['leading_spacers'] ?? array(), 'markup')) : '';
        return $spacers . self::landmarkPartMarkup(RestingNavigation::markup($row['markup']), $area);
    }

    /** @return array<string,mixed> */
    private function nestedChromeRow(string $candidateMarkup, int $offset, int $length): array
    {
        return array(
            'markup' => $candidateMarkup,
            'identity_markup' => self::nestedChromeIdentity($candidateMarkup),
            'source_hash' => hash('sha256', $candidateMarkup),
            'offset' => $offset,
            'length' => $length,
        );
    }

    public static function nestedChromeIdentity(string $markup): string
    {
        return ChromeIdentity::markup(self::unwrapChromeContainers($markup));
    }

    /**
     * Peel engine-introduced layout-transparent carriers and extra single-child
     * unlabeled wrappers so chrome that sits at different wrapper depths still
     * shares one identity. Layout-transparent wrappers are marked by a
     * `wrappers` attribute or `display:contents`, not by generated block names.
     */
    private static function unwrapChromeContainers(string $markup): string
    {
        $markup = trim($markup);
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
        while (preg_match('/^<!--\s*wp:\S+/', $markup)) {
            $children = 1 === count($index->topLevel()) ? $index->atDepth(1) : array();
            if (array() === $children) {
                break;
            }
            if (!self::isLayoutTransparentBlock($markup) && !self::isExtraDepthWrapper($markup, $children)) {
                break;
            }
            $inner = '';
            foreach ($children as $range) {
                $inner .= substr($markup, $range['offset'], $range['length']);
            }
            if ('' === $inner || $inner === $markup) {
                break;
            }
            $markup = trim($inner);
            $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
        }
        return $markup;
    }

    private static function isLayoutTransparentBlock(string $markup): bool
    {
        if (!preg_match('/^<!--\s*wp:\S+\s+(\{.*?\})\s*-->/s', ltrim($markup), $match)) {
            return false;
        }
        $attrs = json_decode($match[1], true);
        if (!is_array($attrs) || isset($attrs['metadata']['blocksEngineDialog'])) {
            return false;
        }
        if (isset($attrs['wrappers']) && is_array($attrs['wrappers'])) {
            return true;
        }
        if (isset($attrs['config'])) {
            return true;
        }
        $style = $attrs['style'] ?? null;
        if (is_array($style) && 'contents' === ($style['display'] ?? null)) {
            return true;
        }
        return is_string($style) && 1 === preg_match('/display\s*:\s*contents/i', $style);
    }

    /** @param array<int,array{offset:int,length:int}> $children */
    public static function isExtraDepthWrapper(string $markup, array $children): bool
    {
        if (1 !== count($children) || !self::isGroupBlock($markup)) {
            return false;
        }
        if (!preg_match('/^<!--\s*wp:group(?:\s+(\{.*?\}))?\s*-->/s', ltrim($markup), $match)) {
            return false;
        }
        $attrs = isset($match[1]) && '' !== $match[1] ? json_decode($match[1], true) : array();
        $tag = is_array($attrs) ? strtolower((string) ($attrs['tagName'] ?? 'div')) : 'div';
        return !in_array($tag, array('header', 'footer', 'main', 'nav'), true);
    }

    /**
     * The sorted labels and destinations of the menu items a block holds.
     *
     * @return list<string>
     */
    private static function menuItems(string $markup): array
    {
        if (!self::containsNavigation($markup) || self::containsMainLandmark($markup)) return array();
        $items = RouteShellVariants::menuItemReferences($markup);
        sort($items, SORT_STRING);
        return $items;
    }

    public static function containsNavigation(string $markup): bool
    {
        return str_contains($markup, '<!-- wp:navigation ') || str_contains($markup, '<!-- wp:navigation{');
    }

    /**
     * True when the chrome/content split lives among this block's children, so
     * the walker should enter it instead of treating the whole block as header.
     * Extra wrappers around header-only chrome have no later content child and
     * stay the header candidate.
     */
    private static function chromeSplitIsInside(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $range): bool
    {
        $markup = $index->markup;
        $children = $index->children($range);
        if (count($children) < 2) {
            return false;
        }
        $first = substr($markup, $children[0]['offset'], $children[0]['length']);
        if (!self::containsNavigation($first) || self::containsMainLandmark($first)) {
            return false;
        }
        foreach (array_slice($children, 1) as $range) {
            $sibling = substr($markup, $range['offset'], $range['length']);
            if (self::containsMainLandmark($sibling) || self::isHeadingBlock($sibling)) {
                return true;
            }
            // A block that runs from the navigation to the page footer is the
            // page itself, even when its content holds no heading.
            if (self::containsAreaLandmark($sibling, 'footer') && !self::isOutOfFlowChrome($sibling)) {
                return true;
            }
            if (!self::isEmptyVisualGroup($sibling) && !self::isFooterChrome($sibling) && !self::containsNavigation($sibling)) {
                return true;
            }
        }
        return false;
    }

    public static function containsMainLandmark(string $markup): bool
    {
        return str_contains($markup, '"tagName":"main"')
            || str_contains($markup, '<main ')
            || str_contains($markup, '<main>')
            || str_contains($markup, '<!-- wp:post-content')
            || ShellLandmarkPolicy::containsNamedMainLandmark($markup);
    }

    private static function isEmptyVisualGroup(string $markup): bool
    {
        if (!preg_match('/^<!--\s*wp:group(?:\s+(\{.*?\}))?\s*-->/s', ltrim($markup), $match)) {
            return false;
        }
        $attrs = isset($match[1]) && '' !== $match[1] ? json_decode($match[1], true) : array();
        $className = is_array($attrs) ? (string) ($attrs['className'] ?? '') : '';
        if (str_contains($className, 'blocks-engine-empty-visual-group')) {
            return true;
        }
        return 1 >= substr_count($markup, '<!-- wp:');
    }

    private static function isFooterChrome(string $markup): bool
    {
        if (self::isCapturedModalDialogBlock($markup) || self::containsMainLandmark($markup) || self::isEmptyVisualGroup($markup) || self::containsNavigation($markup) || self::isHeadingBlock($markup)) {
            return false;
        }
        if (str_contains($markup, '<!-- wp:heading') || str_contains($markup, '<!-- wp:post-content')) {
            return false;
        }
        return 1 === preg_match('/^<!--\s*wp:group(?:\s|\{)/', ltrim($markup));
    }

    public static function isCapturedModalDialogBlock(string $markup): bool
    {
        // Only a modal: a dropdown flows in its document like a source panel.
        if (1 === preg_match('#^<!--\s*wp:[a-z0-9-]+/captured-dialog(?:\s+(\{.*?\}))?\s*/?-->#s', ltrim($markup), $match)) {
            return 'dropdown' !== ((json_decode($match[1] ?? '', true) ?: array())['presentation'] ?? null);
        }
        if (1 !== preg_match('#^<!--\s*wp:group\s+(\{.*?\})\s*-->#s', ltrim($markup), $match)) return false;
        $shell = json_decode($match[1], true)['metadata']['blocksEngineDialog'] ?? null;
        return is_array($shell) && 'dropdown' !== ($shell['attributes']['data-blocks-engine-presentation'] ?? null);
    }

    /** @return list<array{offset:int,length:int}> The ranges of the captured modal dialogs in a page. */
    private static function capturedModalDialogRanges(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index): array
    {
        $openings = array();
        foreach ($index->tokens() as $token) {
            if ((str_contains($token['attributes'], 'blocksEngineDialog') || str_ends_with($token['name'], '/captured-dialog')) && self::isCapturedModalDialogBlock($token['token'])) $openings[$token['offset']] = true;
        }
        return array() === $openings ? array() : array_values(array_filter($index->ranges(), static fn(array $range): bool => isset($openings[$range['offset']])));
    }

    /** @param list<array{offset:int,length:int}> $ranges */
    private static function isWithinRanges(int $offset, array $ranges): bool
    {
        foreach ($ranges as $range) if ($offset > $range['offset'] && $offset < $range['offset'] + $range['length']) return true;
        return false;
    }

    /** @return list<string> The ids of the controls that open a captured dialog block. */
    public static function dialogTriggerIds(string $markup): array
    {
        if (1 !== preg_match('#^<!--\s*wp:[a-z0-9/-]+\s+(\{.*?\})\s*/?-->#s', ltrim($markup), $match)) return array();
        $attrs = json_decode($match[1], true);
        $triggers = $attrs['triggerIds'] ?? $attrs['metadata']['blocksEngineDialog']['attributes']['data-blocks-engine-triggers'] ?? '';
        return array_values(array_filter(is_array($triggers) ? $triggers : (preg_split('/\s+/', (string) $triggers) ?: array()), static fn(mixed $id): bool => is_string($id) && '' !== $id));
    }

    /** A block holding nothing but one in-page fragment link (a skip link). */
    private static function isFragmentLinkOnly(string $markup): bool
    {
        $html = trim(preg_replace('/<!--.*?-->/s', '', $markup) ?? '');
        $html = trim(preg_replace('/^<p\b[^>]*>|<\/p>$/i', '', $html) ?? '');
        return 1 === preg_match('/^<a\b[^>]*\bhref="#[^"]*"[^>]*>[^<]*<\/a>$/i', $html);
    }

    /**
     * A short text-only paragraph or group (an announcement bar): no heading,
     * landmark, navigation, media or nested part, so it holds no page content.
     */
    private static function isLeadingAnnouncement(string $markup): bool
    {
        if (1 !== preg_match('/^<!--\s*wp:(?:paragraph|group|[a-z0-9-]+\/layout-shell)(?:\s|\/|-)/', ltrim($markup)) || self::isCapturedModalDialogBlock($markup) || self::containsNavigation($markup) || self::containsMainLandmark($markup)) return false;
        // A decorative inline icon (an empty-alt image inside the bar's text,
        // such as an external-link glyph) is phrasing, not media.
        $media = preg_replace('/<img\b(?=[^>]*\balt="")[^>]*>/i', '', $markup) ?? $markup;
        if (str_contains($markup, '<!-- wp:heading') || str_contains($markup, 'wp:template-part') || str_contains($markup, '<!-- wp:image') || 1 === preg_match('/"tagName":"(?:header|footer|nav|section|article|aside)"|<h[1-6]\b|<(?:img|picture|video|audio|iframe|svg|canvas|form|input|button)\b/i', $media)) return false;
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('/<!--.*?-->/s', '', $markup) ?? ''))) ?? '');
        return '' !== $text && mb_strlen($text) <= 200;
    }

    /**
     * True when the block at $offset opens the page inside its main landmark:
     * every block before it is one of its ancestors and one is the main.
     */
    private static function leadsMainDocument(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, int $offset): bool
    {
        $main = false;
        foreach ($index->tokens() as $token) {
            if ($token['offset'] >= $offset) break;
            if ($token['closing'] || $token['self_closing']) return false;
            $main = $main || 1 === preg_match('/"tagName":"main"/', $token['attributes']);
        }
        return $main;
    }

    /**
     * A header nested in a body-level view that comes after a body-level
     * <nav> sibling belongs to that view (an SPA page, a panel), not to the
     * site chrome: the leading <nav> already is the masthead. Only a sibling
     * whose own element is the nav landmark counts, so capture-variant
     * documents and site wrappers never qualify as that earlier chrome, and a
     * header that opens its own wrapper ahead of a main landmark never matches.
     *
     * A body-level header after that <nav> is the page's banner (a hero)
     * when it holds the page heading and no navigation of its own.
     */
    private static function followsDocumentNavigation(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $row): bool
    {
        if (!empty($row['document_level']) && (self::containsNavigation($row['markup']) || 1 !== preg_match('/<h1\b/i', $row['markup']))) return false;
        $navBefore = false;
        foreach ($index->topLevel() as $range) {
            if ($range['offset'] + $range['length'] <= $row['offset']) {
                $navBefore = $navBefore || self::isNavLandmarkBlock(substr($index->markup, $range['offset'], $range['length']));
                continue;
            }
            if ($range['offset'] > $row['offset']) return false;
            if (!$navBefore) return false;
            // The view wrapping the header: a header followed by a main
            // landmark in that wrapper is the wrapper's own masthead.
            $after = substr($index->markup, $row['offset'] + $row['length'], $range['offset'] + $range['length'] - $row['offset'] - $row['length']);
            return 1 !== preg_match('/<!--\s*wp:[a-z\/-]+\s+\{[^}]*"tagName":"main"/', $after) && !str_contains($after, '<main');
        }
        return false;
    }

    /**
     * Headers of different designs in sibling body-level views (a site view
     * beside an app view a script swaps in) are not copies of one masthead.
     * The view that also ends in the page's only footer is the site page, so
     * the header leading it is the shell; other views keep theirs as content.
     *
     * @param array<int,array<string,mixed>> $headers @return array<int,array<string,mixed>>
     */
    private function footerViewHeader(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $headers): array
    {
        if (2 > count(array_unique(array_column($headers, 'identity_markup')))) return $headers;
        foreach ($headers as $row) if (null !== self::responsiveVariantClass($row)) return $headers;
        $footers = $this->documentLandmarks($index->markup, 'footer');
        if (1 !== count($footers)) return $headers;
        $footer = $footers[0];
        foreach ($index->topLevel() as $view) {
            if ($view['offset'] > $footer['offset'] || $view['offset'] + $view['length'] < $footer['offset'] + $footer['length']) continue;
            $kept = array_values(array_filter($headers, static fn(array $row): bool => $row['offset'] >= $view['offset'] && $row['offset'] + $row['length'] <= $footer['offset']));
            return 1 === count($kept) ? $kept : $headers;
        }
        return $headers;
    }

    /** A body-level block whose own element is the navigation landmark. */
    private static function isNavLandmarkBlock(string $block): bool
    {
        if (1 === preg_match('/^<!--\s*wp:navigation(?:\s|\{|\/)/', ltrim($block))) return true;
        if (1 !== preg_match('/^<!--\s*wp:[a-z\/-]+\s+(\{.*?\})\s*\/?-->/s', ltrim($block), $match)) return false;
        $attrs = json_decode($match[1], true);
        return is_array($attrs) && 'nav' === ShellLandmarkPolicy::landmarkKind((string) ($attrs['tagName'] ?? ''), (string) ($attrs['role'] ?? ''));
    }

    private static function isHeadingBlock(string $markup): bool
    {
        return 1 === preg_match('/^<!--\s*wp:heading(?:\s|\{)/', ltrim($markup));
    }

    /**
     * A detached header cannot leave styled route wrappers behind. Classes
     * are enough to establish that dependency: their rules may live entirely
     * in a stylesheet, and can target the wrapper or its descendants.
     * Device document scopes are carried by the bundle itself.
     *
     * @param list<array{offset:int,length:int}> $ranges
     */
    public static function leavesStyledHeaderAncestors(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $ranges, bool $carriesSoleWrapper = false): bool
    {
        $tokens = null;
        foreach ($ranges as $range) {
            $parent = $index->parent($range);
            if (null !== $parent && $carriesSoleWrapper && 1 === count($ranges) && null !== self::soleChromeWrapper($index->markup, $range)) {
                $parent = $index->parent($parent);
            }
            for (; null !== $parent; $parent = $index->parent($parent)) {
                $tokens ??= array_column($index->tokens(), 'attributes', 'offset');
                $attrs = json_decode($tokens[$parent['offset']] ?? '', true);
                if (!is_array($attrs)) continue;
                foreach (array('style', 'layout', 'backgroundColor', 'textColor', 'gradient', 'fontSize', 'fontFamily', 'borderColor') as $key) {
                    if (!empty($attrs[$key])) return true;
                }
                $className = (string) ($attrs['className'] ?? '');
                foreach ((array) ($attrs['wrappers'] ?? array()) as $wrapper) {
                    if (!is_array($wrapper)) continue;
                    $attributes = ArrayField::array($wrapper, 'attributes');
                    if (!empty($attributes['style'])) return true;
                    if (isset($attributes[CaptureEvidence::DOCUMENT_SCOPE])) {
                        // A layout shell can mirror the device wrapper's classes,
                        // or only some of them (its engine marker without the
                        // scope and body classes). The bundle carries them all.
                        $className = implode(' ', array_diff(preg_split('/\s+/', trim($className)) ?: array(), preg_split('/\s+/', trim((string) ($attributes['class'] ?? ''))) ?: array()));
                    } elseif ('' !== trim((string) ($attributes['class'] ?? ''))) {
                        return true;
                    }
                }
                foreach (preg_split('/\s+/', trim($className), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) {
                    if (!self::isResponsiveVariantClass($class)) return true;
                }
            }
        }
        return false;
    }

    /**
     * The group block whose only content is the chrome at `$range`, and the
     * page with that group and the chrome both removed.
     *
     * @param array{offset:int,length:int} $range
     * @return array{opening:string,closing:string,page:string}|null
     */
    public static function soleChromeWrapper(string $markup, array $range): ?array
    {
        $before = substr($markup, 0, $range['offset']);
        $after = substr($markup, $range['offset'] + $range['length']);
        if (!preg_match('/(<!--\s*wp:group\s+\{[^>]*?\}\s*-->\s*<(div|section)\b[^>]*>)\s*$/s', $before, $open)) return null;
        if (!preg_match('/^\s*(<\/' . $open[2] . '>\s*<!--\s*\/wp:group\s*-->)/s', $after, $close)) return null;
        // A wrapper nested in another group's opening is still only a wrapper;
        // its comment must open exactly one block.
        if (1 !== preg_match_all('/<!--\s*wp:/', $open[1])) return null;
        return array(
            'opening' => trim($open[1]),
            'closing' => trim($close[1]),
            'page' => substr($before, 0, strlen($before) - strlen($open[0])) . substr($after, strlen($close[0])),
        );
    }

    /** @param array<int,string> $occupiedAreas @return array<int,array<string,mixed>> */
    private function nestedLandmarkShellCandidates(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, string $sourcePath, array $occupiedAreas): array
    {
        $markup = $index->markup;
        $candidates = array();
        foreach (array('header', 'footer') as $area) {
            if (in_array($area, $occupiedAreas, true)) continue;
            $rows = $this->nestedLandmarkCandidates($index, $sourcePath, $area);
            if ('header' === $area) $rows = array_values(array_filter($rows, static fn(array $row): bool => !self::followsDocumentNavigation($index, $row)));
            if ('header' === $area) $rows = $this->footerViewHeader($index, $rows);
            if (array() === $rows) continue;
            if (!empty($rows[0]['document_level']) && 1 < count($rows)) continue;
            $identities = array_column($rows, 'identity_markup');
            $scoped = array();
            foreach ($rows as $variant) {
                $scope = self::responsiveVariantClass($variant);
                if (null === $scope) { $scoped = array(); break; }
                $scoped[$scope][] = $variant;
            }
            // Device variants need not agree with each other: a route with
            // separate desktop and mobile documents compares its ordered device
            // bundle across routes, preserving each variant's controls. A
            // footer may bundle variants of one document; a header only bundles
            // across documents (each scope element's block attributes name
            // the scope once), so device-only header wrappers inside one
            // document keep the leading-chrome contract.
            $bundle = count($scoped) > 1 && 1 !== count(array_unique($identities)) && ('footer' === $area ? str_contains($markup, CaptureEvidence::DOCUMENT_SCOPE) : preg_match_all('/"' . preg_quote(CaptureEvidence::DOCUMENT_SCOPE, '/') . '"\s*:/', $markup) > 1);
            if (!$bundle && 1 !== count(array_unique($identities))) continue;
            $pieces = array(); $scopeIdentities = array();
            if ($bundle) {
                ksort($scoped, SORT_STRING);
                foreach ($scoped as $scope => $variants) {
                    if (1 !== count(array_unique(array_column($variants, 'identity_markup')))) continue 2;
                    $variant = $variants[0];
                    $scopeIdentities[$scope] = $variant['identity_markup'];
                    $classes = $variant['ancestor_context']['variant_classes'][$scope] ?? array($scope);
                    $pieces[] = self::variantVisibilityGroup(implode(' ', $classes), self::landmarkPartMarkup(RestingNavigation::markup($variant['markup']), $area), $variant['ancestor_context']['variant_shells'][$scope] ?? null);
                }
            }
            $row = $rows[0];
            if ('header' === $area && 1 === count($rows)) $row = $this->withLeadingHeaderChrome($index, $row);
            // The bundle identity keeps each device's markup as markup, so
            // identity normalization (route-numbered and document-stamped ids)
            // reads it like any other shell.
            $identity = $bundle ? implode("\n", array_map(static fn(string $scope, string $markup): string => '<!-- device-scope ' . $scope . " -->\n" . $markup, array_keys($scopeIdentities), $scopeIdentities)) : $row['identity_markup'];
            // A device copy with nothing to render (a bare or frame-only
            // landmark) does not distinguish the shell: one capture keeps
            // the empty desktop frame, another drops it. When one device copy
            // holds all the content, it alone is the shell's identity, read
            // the same as a route whose only copy it is.
            if ($bundle) {
                $shown = array_filter($scoped, static fn(array $variants): bool => !self::isContentFreeLandmark((string) $variants[0]['markup']));
                if (1 === count($shown)) $identity = self::withoutDeviceCopyIdentity($scopeIdentities[array_key_first($shown)]);
            } elseif (1 === count($scoped)) {
                $identity = self::withoutDeviceCopyIdentity($identity);
            }
            if ('' === $identity) continue;
            $partMarkup = $bundle ? implode("\n", $pieces) : self::landmarkPartMarkup(RestingNavigation::markup($row['markup']), $area);
            $additional = array();
            foreach (array_slice($rows, 1) as $extra) $additional[] = array('offset' => $extra['offset'], 'length' => $extra['length'], 'markup' => $extra['markup']);
            // The candidate's own block-tree offset is carried forward so removal
            // never needs to re-derive its position by searching for its bytes.
            $documentShell = $bundle ? null : self::singleCopyDocumentShell($row, $scoped);
            $candidates[] = array('document_edge' => $row['document_edge'] ?? false, 'area' => $area, 'markup' => $row['markup'], 'template_part_markup' => $partMarkup, 'identity_markup' => $identity, 'source_path' => $sourcePath, 'source_hash' => $row['source_hash'], 'nested_shell' => true, 'device_document_bundle' => $bundle, 'shared_only' => !empty($row['document_level']), 'page_landmark' => !$bundle && 1 === count($rows) && !empty($row['page_landmark']), 'wrapper_contract_shell' => !empty($row['wrapper_contract_shell']), 'offset' => $row['offset'], 'length' => $row['length'], 'additional_ranges' => $additional, 'ancestor_context' => $row['ancestor_context'] ?? null) + (isset($row['shared_leading']) ? array('shared_leading' => $row['shared_leading']) : array()) + (null !== $documentShell ? array('document_shell' => $documentShell) : array());
        }
        return $candidates;
    }

    /**
     * Landmark markup that renders nothing a visitor reads or uses: no text,
     * media, link, control, or inline style. Its wrappers are frame only,
     * including empty columns lowered from a float or layout-table frame. A
     * column whose only inline style is its width (`flex-basis`) stays frame.
     */
    private static function isContentFreeLandmark(string $markup): bool
    {
        if (array() !== RouteShellVariants::textRuns($markup)) return false;
        $markup = (string) preg_replace('/(<div\b[^>]*?\bclass="wp-block-column\b[^"]*") style="flex-basis:[^";]+;?"/', '$1', $markup);
        if (preg_match('/<(?:a|img|svg|picture|video|audio|iframe|canvas|object|embed|input|button|select|textarea|form)\b|\sstyle="|"style":|<!--\s*wp:(?!group\b|html\b|columns?\b)[a-z]/i', $markup)) return false;
        return true;
    }

    /** The identity of chrome a route holds in one device copy only. */
    public static function deviceCopyIdentity(string $markup): string
    {
        return self::withoutDeviceCopyIdentity(self::nestedChromeIdentity($markup));
    }

    /**
     * Shell identity without the marks a capture adds to a device copy: the
     * variant id suffix (`footer-1--data-blocks-engine-capture-mobile`) and
     * the responsive fragment attribute that pairs it with its counterpart.
     * A route captured without the counterpart carries neither.
     */
    private static function withoutDeviceCopyIdentity(string $identity): string
    {
        $identity = preg_replace(self::deviceIdSuffixPattern(), '', $identity) ?? $identity;
        $identity = preg_replace('/\s' . preg_quote(CaptureEvidence::RESPONSIVE_FRAGMENT, '/') . '="[^"]*"/', '', $identity) ?? $identity;
        $identity = preg_replace('/"' . preg_quote(CaptureEvidence::RESPONSIVE_FRAGMENT, '/') . '":"[^"]*",?/', '', $identity) ?? $identity;
        $identity = str_replace(array(',}', '"blocksEngineRuntimeAttributes":{}'), array('}', ''), $identity);
        $identity = preg_replace('/,?"metadata":\{,?\}/', '', $identity) ?? $identity;
        return str_replace(array('{,', ',}'), array('{', '}'), $identity);
    }

    /** A capture's device id suffix; block attributes JSON-escape its hyphens (`\u002d\u002d`). */
    private static function deviceIdSuffixPattern(): string
    {
        return '/(?:--|\\\\u002d\\\\u002d)' . preg_quote(substr(CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX, 2), '/') . '([a-z0-9]+)(?![\w-])/';
    }

    /**
     * The devices named by the ids in a landmark copy, in name order. The
     * desktop copy keeps the source ids and names none.
     *
     * @return list<string>
     */
    public static function deviceCopies(string $markup): array
    {
        preg_match_all(self::deviceIdSuffixPattern(), $markup, $matches);
        $devices = array_values(array_unique($matches[1]));
        sort($devices);
        return $devices;
    }

    /**
     * The device document a single landmark copy sits in. A capture scopes
     * its rules to that document (`:where([data-be-d="desktop"]) …`), so a
     * part detached from it repeats the wrapper, as a device bundle does for
     * each of its copies. A nested device gate stays route content: only
     * its enclosing document moves with the part.
     *
     * @param array<string,mixed> $row @param array<string,list<array<string,mixed>>> $scoped
     * @return array{block:string,wrapper:array{tagName:string,attributes:array<string,mixed>}}|null
     */
    private static function singleCopyDocumentShell(array $row, array $scoped): ?array
    {
        if (1 !== count($scoped)) return null;
        $shell = $row['ancestor_context']['variant_shells'][array_key_first($scoped)] ?? null;
        if (is_array($shell) && !empty($shell['gate'])) $shell = array_values($shell['outer'] ?? array())[0] ?? null;
        if (!is_array($shell)) return null;
        $attributes = $shell['wrapper']['attributes'] ?? array();
        return isset($attributes[EngineMarker::DEVICE_SCOPE_ATTRIBUTE]) || isset($attributes[CaptureEvidence::DEVICE_DOCUMENT]) ? $shell : null;
    }

    /**
     * Announcement bars (a utility or language bar) directly before a
     * top-level header render above it on every route, so the header shell
     * starts at the first of them and keeps their source order. Only the
     * contiguous run ending at the header counts; a skip link or any other
     * block ends it, so skip links keep their own handling on every route.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function withLeadingAnnouncements(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $row): array
    {
        $before = array_values(array_filter($index->topLevel(), static fn (array $range): bool => $range['offset'] < $row['offset']));
        $start = null;
        for ($i = count($before) - 1; $i >= 0; --$i) {
            $markup = substr($index->markup, $before[$i]['offset'], $before[$i]['length']);
            if (self::isFragmentLinkOnly($markup) || !self::isLeadingAnnouncement($markup)) break;
            $start = $before[$i]['offset'];
        }
        if (null === $start) return $row;
        $markup = substr($index->markup, $start, $row['offset'] + $row['length'] - $start);
        return array_replace($row, array(
            'markup' => $markup,
            'identity_markup' => ChromeIdentity::markup($markup),
            'source_hash' => hash('sha256', $markup),
            'template_part_markup' => self::landmarkPartMarkup(RestingNavigation::markup($markup), 'header'),
            'offset' => $start,
            'length' => strlen($markup),
        ));
    }

    /**
     * Compare the leading chrome, not a route heading appended inside its header.
     * Retain the landmark extent so extraction can unwrap the route-owned remainder.
     */
    private function withLeadingHeaderChrome(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $row): array
    {
        $children = $index->children($row);
        $count = 0;
        $navigation = false;
        foreach ($children as $child) {
            $block = substr($index->markup, $child['offset'], $child['length']);
            if (!self::isCapturedModalDialogBlock($block) && (self::containsMainLandmark($block) || str_contains($block, '<!-- wp:heading'))) break;
            $navigation = $navigation || self::containsNavigation($block);
            ++$count;
        }
        if (!$navigation || 0 === $count || count($children) === $count) return $row;
        $end = $children[$count - 1]['offset'] + $children[$count - 1]['length'];
        $last = $children[count($children) - 1];
        $closing = $last['offset'] + $last['length'];
        $pruned = substr($index->markup, $row['offset'], $end - $row['offset'])
            . substr($index->markup, $closing, $row['offset'] + $row['length'] - $closing);
        return array_replace($row, array(
            'markup' => $pruned,
            'identity_markup' => ChromeIdentity::markup($pruned),
            'source_hash' => hash('sha256', $pruned),
            'template_part_markup' => self::landmarkPartMarkup(RestingNavigation::markup($pruned), 'header'),
            'nested_shell' => true,
            // Keep the original landmark for restoration and structural removal.
            'shared_leading' => array('markup' => substr($index->markup, $row['offset'], $row['length']), 'end' => $end, 'closing' => $closing),
        ));
    }

    /** @return array<int,array<string,mixed>> */
    public function nestedLandmarkCandidates(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, string $sourcePath, string $area, bool $includeCaptureEdges = true): array
    {
        // Keep the existing shell-main rule, with an exception for a unique
        // document-edge landmark inside main/section. Article/aside landmarks
        // remain content even when they happen to sit at a document edge.
        ++self::$landmarkScans;
        $markup = $index->markup;
        $tokens = $index->tokens();
        $dialogs = self::capturedModalDialogRanges($index);
        $landmarks = array();
        foreach ($tokens as $token) {
            if ($token['closing'] || self::isWithinRanges($token['offset'], $dialogs)) continue;
            $attrs = json_decode($token['attributes'], true);
            if (is_array($attrs) && $area === ShellLandmarkPolicy::landmarkKind((string) ($attrs['tagName'] ?? ''), (string) ($attrs['role'] ?? ''))) $landmarks[] = $token['offset'];
        }
        $uniqueLandmark = 1 === count($landmarks) ? $landmarks[0] : null;
        // Shell mains are recorded per capture document: each device copy of
        // an app-shell page wraps its own header and footer in its own main.
        $rows = array(); $stack = array(); $shellMains = array(); $documentEnds = array();
        foreach ($index->topLevel() as $range) $documentEnds[$range['offset']] = $range['offset'] + $range['length'];
        foreach ($tokens as $token) {
            $offset = $token['offset']; $closing = $token['closing']; $selfClosing = $token['self_closing'];
            if ($closing) {
                $open = array_pop($stack);
                if (!is_array($open) || empty($open['candidate'])) continue;
                $length = $offset + strlen($token['token']) - $open['offset']; $candidateMarkup = substr($markup, $open['offset'], $length);
                // A section/div named footer is the route's footer only when no
                // block follows it in its top-level document block, or only
                // closed dialogs do, or only its own responsive copy does
                // (checked once every row is known).
                $tailStart = $offset + strlen($token['token']);
                $followed = !empty($open['named_footer']) && 1 === preg_match('/<!--\s*wp:/', substr($markup, $tailStart, $open['document_end'] - $tailStart));
                $dialogsOnly = $this->closedDialogTails->holds(substr($markup, $tailStart, $open['document_end'] - $tailStart));
                $rows[] = ($followed && !$dialogsOnly ? array('followed_tail' => array($tailStart, $open['document_end'])) : array()) + ($dialogsOnly ? array('dialog_tail' => array($tailStart, $open['document_end'])) : array()) + array('document_edge' => $open['document_edge'], 'main_ancestors' => $open['main_ancestors'], 'document_scope' => $open['document_scope'], 'area' => $area, 'markup' => $candidateMarkup, 'identity_markup' => ChromeIdentity::markup($candidateMarkup), 'source_path' => $sourcePath, 'source_hash' => hash('sha256', $candidateMarkup), 'offset' => $open['offset'], 'length' => $length, 'document_level' => empty($stack), 'page_landmark' => !empty($open['page_landmark']), 'wrapper_contract_shell' => !empty($open['wrapper_contract_shell']), 'named_page_footer' => !empty($open['named_page_footer']), 'ancestor_context' => self::ancestorContext($stack) + array('preceded' => !empty($open['preceded'])) + (array() !== ($open['backdrop_ids'] ?? array()) ? array('backdrop_ids' => $open['backdrop_ids']) : array()) + array('static_start_ids' => $open['static_start_ids'] ?? array()));
                continue;
            }
            $name = $token['name']; $attributes = $token['attributes']; $attrs = '' === $attributes ? array() : json_decode($attributes, true);
            $edgeLandmark = $offset === $uniqueLandmark;
            if ($edgeLandmark) {
                foreach ($stack as $ancestor) {
                    if (in_array($ancestor['tag_name'] ?? '', array('article', 'aside', 'nav'), true)) $edgeLandmark = false;
                }
                if ('header' === $area) {
                    $edgeLandmark = $edgeLandmark && count($stack) === count(array_filter($tokens, static fn(array $t): bool => $t['offset'] < $offset));
                } else {
                    // After the landmark closes, only enclosing block closings
                    // may remain, or closed dialogs: it ends the document, not
                    // merely a section.
                    $depth = 0; $ended = null;
                    foreach ($tokens as $following) {
                        if ($following['offset'] < $offset) continue;
                        if (null !== $ended && !$following['closing']) { $edgeLandmark = $this->closedDialogTails->holds(substr($markup, $ended)); break; }
                        if (!$following['self_closing']) $depth += $following['closing'] ? -1 : 1;
                        if (0 === $depth) $ended ??= $following['offset'] + strlen($following['token']);
                    }
                }
            }
            // A header or footer inside a captured dialog titles the dialog.
            $disallowedAncestor = self::isWithinRanges($offset, $dialogs); $mainAncestors = array(); $documentScope = -1;
            foreach ($stack as $ancestor) if ($ancestor['capture_document']) $documentScope = $ancestor['offset'];
            foreach ($stack as $ancestor) {
                if ('main' === ($ancestor['tag_name'] ?? null)) $mainAncestors[] = $ancestor['offset'];
                elseif (ShellLandmarkPolicy::isContentRegionTag((string) ($ancestor['tag_name'] ?? ''))) { $disallowedAncestor = true; break; }
            }
            $tagName = is_array($attrs) ? ($attrs['tagName'] ?? null) : null;
            $role = is_array($attrs) && is_string($attrs['role'] ?? null) ? $attrs['role'] : '';
            $className = is_array($attrs) && is_string($attrs['className'] ?? null) ? $attrs['className'] : '';
            $anchor = is_array($attrs) && is_string($attrs['anchor'] ?? null) ? $attrs['anchor'] : '';
            $variantScopeClasses = array();
            $scopeClassNames = array($className);
            $variantScopeShells = array();
            foreach ((array) ($attrs['wrappers'] ?? array()) as $wrapper) {
                if (!is_array($wrapper)) continue;
                $wa = ArrayField::array($wrapper, 'attributes');
                $scopeClassNames[] = (string) ($wa['class'] ?? '');
                // A nested device-only subtree and its device-hidden sibling are
                // the two device variants of one landmark. Their wrapper is the
                // gate the capture's visibility CSS selects, so it is the shell.
                $scope = isset($wa[CaptureEvidence::DEVICE_ONLY]) ? 'site-document-variant-' . $wa[CaptureEvidence::DEVICE_ONLY] : (isset($wa[CaptureEvidence::DEVICE_HIDE]) ? CaptureEvidence::DESKTOP_DOCUMENT_CLASS : null);
                if (null === $scope) continue;
                $scopeClassNames[] = $scope;
                if (str_ends_with($name, '/layout-shell')) $variantScopeShells[$scope] = array('gate' => true, 'block' => $name, 'wrapper' => array('tagName' => is_string($wrapper['tagName'] ?? null) ? $wrapper['tagName'] : 'div', 'attributes' => array_intersect_key($wa, array_flip(array('class', CaptureEvidence::DEVICE_ONLY, CaptureEvidence::DEVICE_HIDE)))));
            }
            foreach ($scopeClassNames as $scopeClassName) {
                $scopeClasses = array_values(array_filter(preg_split('/\s+/', trim($scopeClassName)) ?: array()));
                foreach ($scopeClasses as $scopeClass) {
                    if (self::isResponsiveVariantClass($scopeClass)) $variantScopeClasses[$scopeClass] = $scopeClasses;
                }
            }
            foreach (array_keys($variantScopeClasses) as $scopeClass) {
                if (isset($variantScopeShells[$scopeClass])) continue;
                $shell = self::deviceDocumentShell($name, is_array($attrs) ? $attrs : array(), $scopeClass);
                if (null !== $shell) $variantScopeShells[$scopeClass] = $shell;
            }
            $hasShellWrapperContract = false;
            if (is_array($attrs) && is_array($attrs['wrappers'] ?? null)) {
                $hasShellWrapperContract = true;
                foreach ($attrs['wrappers'] as $wrapper) {
                    if (!is_array($wrapper)) continue;
                    $wrapperAttributes = ArrayField::array($wrapper, 'attributes');
                    if ('' === $role && is_string($wrapperAttributes['role'] ?? null)) $role = $wrapperAttributes['role'];
                    if ('' === $anchor && is_string($wrapperAttributes['id'] ?? null)) $anchor = $wrapperAttributes['id'];
                    $wrapperClass = trim((string) ($wrapperAttributes['class'] ?? ''));
                    if ('' !== $wrapperClass) $className = trim($className . ' ' . $wrapperClass);
                    if (null === $tagName && is_string($wrapper['tagName'] ?? null) && in_array($wrapper['tagName'], array('header', 'footer', 'main', 'article', 'section', 'aside'), true)) $tagName = $wrapper['tagName'];
                }
            }
            // Semantic shell landmarks can be direct document children when the
            // source has no layout wrapper. The footer still requires an
            // enclosing wrapper, and article-owned landmarks stay excluded.
            // Without the wrapper contract, a section/div named footer by class
            // or id is a footer candidate too, once it proves page-final.
            $footerName = self::footerAreaFromName($className, $anchor);
            $landmark = ShellLandmarkPolicy::landmarkKind((string) $tagName, $role);
            $namedFooter = '' === $landmark && !$hasShellWrapperContract && 'footer' === $footerName && in_array($tagName ?? 'div', array('div', 'section'), true);
            $footerClass = $hasShellWrapperContract ? $footerName : null;
            $tagName = $landmark ?: ($footerClass ?? $tagName);
            $kind = $namedFooter ? 'footer' : $tagName;
            if (!isset($shellMains[$documentScope]) && !$disallowedAncestor && 'header' === $landmark && self::isShellLandmarkBlock($name)) $shellMains[$documentScope] = $mainAncestors;
            $candidate = (!$includeCaptureEdges || 'header' === $area || 0 < count($stack)) && (!$disallowedAncestor || $edgeLandmark) && $area === $kind && (self::isShellLandmarkBlock($name) || ('footer' === $area && $hasShellWrapperContract && 'footer' === $footerClass));
            // Whether page content precedes the landmark inside its ancestors: a
            // block other than the enclosing openings started or ended before it.
            $preceded = false;
            $backdropIds = array();
            if ($candidate && 0 < count($stack)) {
                $between = substr($markup, $stack[0]['offset'], $offset - $stack[0]['offset']);
                $preceded = preg_match_all('/<!--\s*wp:/', $between) > count($stack) || 0 < preg_match_all('/<!--\s*\/wp:/', $between);
                if ($preceded) $backdropIds = self::backdropAncestorIds($markup, $stack, $offset);
            }
            // Inside app layout wrappers but outside any content region or
            // capture device document, a header or footer is still the page's
            // banner or contentinfo, as a body-level one is (#7863, #8746).
            if (!$selfClosing) $stack[] = array('document_edge' => $edgeLandmark && (array() !== $mainAncestors || $disallowedAncestor), 'page_landmark' => $candidate && !$disallowedAncestor && array() === $mainAncestors && -1 === $documentScope && 'footer' !== $footerClass && !$namedFooter, 'offset' => $offset, 'inner_offset' => $offset + strlen($token['token']), 'tag_name' => $tagName, 'candidate' => $candidate, 'named_footer' => $candidate && $namedFooter, 'named_page_footer' => $candidate && $namedFooter && !$disallowedAncestor && array() === $mainAncestors && -1 === $documentScope, 'document_end' => $stack[0]['document_end'] ?? $documentEnds[$offset] ?? strlen($markup), 'main_ancestors' => $edgeLandmark ? array() : $mainAncestors, 'capture_document' => str_contains($attributes, CaptureEvidence::DOCUMENT_SCOPE), 'document_scope' => $documentScope, 'wrapper_contract_shell' => $candidate && $hasShellWrapperContract && 'footer' === $area && 'footer' === $footerClass, 'preceded' => $preceded, 'backdrop_ids' => $backdropIds, 'static_start_ids' => $candidate ? self::precedingStaticStartIds($index, $stack, $offset) : array(), 'anchor' => $anchor, 'class_name' => $className, 'variant_scope_classes' => $variantScopeClasses, 'variant_scope_shells' => $variantScopeShells);
        }
        $rows = array_values(array_filter($rows, static fn(array $row): bool => array() === array_diff($row['main_ancestors'], $shellMains[$row['document_scope']] ?? array())));
        $rows = array_values(array_filter($rows, static fn(array $row): bool => !isset($row['followed_tail']) || self::endsWithOwnCopies($index, $row, $rows)));
        usort($rows, static fn(array $left, array $right): int => $left['offset'] <=> $right['offset']);
        // Block-tree ranges are either nested or disjoint. A same-area landmark
        // inside another belongs to that outer shell, not to a responsive variant.
        // Filter here so every consumer (including additional_ranges) receives
        // disjoint ranges before identities and variant counts are considered.
        $disjoint = array(); $outerEnd = -1;
        foreach ($rows as $row) {
            $end = $row['offset'] + $row['length'];
            if ($end <= $outerEnd) continue;
            $disjoint[] = $row;
            $outerEnd = $end;
        }
        $rows = $includeCaptureEdges ? $this->captureScopeEdges($index, $disjoint, $area) : $disjoint;
        foreach ($rows as $variant => &$row) { unset($row['main_ancestors'], $row['document_scope'], $row['followed_tail'], $row['dialog_tail']); $row['variant'] = $variant; } unset($row);
        return $rows;
    }

    /**
     * Give each capture document its own route edge. The responsive shell
     * machinery then compares and removes the complete edge, not just its
     * landmark. Unscoped documents keep the ordinary route_edge pass.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function captureScopeEdges(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $rows, string $area): array
    {
        $markup = $index->markup;
        if (!str_contains($markup, CaptureEvidence::DOCUMENT_SCOPE)) return $rows;
        $stack = array(); $scopes = array();
        foreach ($index->tokens() as $token) {
            if ($token['closing']) {
                $open = array_pop($stack);
                if (!is_array($open) || !$open['scope']) continue;
                $scopes[] = array('offset' => $open['offset'], 'length' => $token['offset'] + strlen($token['token']) - $open['offset']);
            } elseif (!$token['self_closing']) {
                $openingEnd = strpos($markup, '>', $token['offset'] + strlen($token['token']));
                $opening = false === $openingEnd ? '' : substr($markup, $token['offset'], $openingEnd + 1 - $token['offset']);
                $stack[] = array('offset' => $token['offset'], 'scope' => str_contains($opening, CaptureEvidence::DOCUMENT_SCOPE));
            }
        }
        foreach ($scopes as $scope) {
            $children = $index->children($scope);
            if (array() === $children) continue;
            $base = $children[0]['offset'];
            $last = $children[count($children) - 1];
            $document = substr($markup, $base, $last['offset'] + $last['length'] - $base);
            $edge = RouteShellVariants::routeEdge(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($document), array(), $area, array(), $this->bindings);
            foreach ($rows as &$row) {
                if ($row['offset'] < $scope['offset'] || $row['offset'] + $row['length'] > $scope['offset'] + $scope['length']) continue;
                $at = $this->edgeLandmarkIndex($document, $edge, $row['markup']);
                if (null === $at) continue;
                $length = $at + 1;
                while ($length < count($edge) && self::isOutOfFlowChrome(substr($document, $edge[$length]['offset'], $edge[$length]['length']))) ++$length;
                $range = RouteShellVariants::edgeRange($edge, $length);
                $row['offset'] = $base + $range['offset'];
                $row['length'] = $range['length'];
                $row['markup'] = substr($markup, $row['offset'], $row['length']);
                $row['identity_markup'] = ChromeIdentity::markup($row['markup']);
                $row['source_hash'] = hash('sha256', $row['markup']);
                $row['template_part_markup'] = self::landmarkPartMarkup($row['markup'], $area);
                $row['capture_scope_edge'] = $length > 1;
            }
            unset($row);
        }
        return $rows;
    }

    /**
     * The ids and classes of the blocks enclosing a nested landmark. Hoisted into
     * a template part, the landmark leaves them behind, so author rules that
     * reached it through them need re-anchoring (see WordPressSitePlan).
     *
     * @param array<int,array<string,mixed>> $stack
     * @return array{ids:array<int,string>,classes:array<int,string>,variant_classes:array<string,list<string>>,variant_shells:array<string,array{block:string,wrapper:array{tagName:string,attributes:array<string,mixed>}}>}
     */
    private static function ancestorContext(array $stack): array
    {
        $ids = array(); $classes = array(); $variantClasses = array(); $variantShells = array(); $documentShells = array();
        foreach ($stack as $ancestor) {
            if (empty($ancestor['candidate']) && '' !== ($ancestor['anchor'] ?? '')) $ids[] = (string) $ancestor['anchor'];
            if (!empty($ancestor['candidate'])) continue;
            $ancestorClasses = array_values(array_filter(preg_split('/\s+/', trim((string) ($ancestor['class_name'] ?? ''))) ?: array()));
            foreach ($ancestorClasses as $class) {
                $classes[] = $class;
            }
            // Reuse the specific serialized document wrapper, not classes
            // merged from other coalesced layout wrappers around post content.
            foreach ($ancestor['variant_scope_classes'] ?? array() as $scope => $scopeClasses) {
                $variantClasses[$scope] = $scopeClasses;
            }
            foreach ($ancestor['variant_scope_shells'] ?? array() as $scope => $shell) {
                // A device gate nested in a device document keeps that document
                // around it: the document's rules select through its marker.
                if (!empty($shell['gate'])) $shell['outer'] = array_values($documentShells);
                else $documentShells[$scope] = $shell;
                $variantShells[$scope] = $shell;
            }
        }
        return array('ids' => array_values(array_unique($ids)), 'classes' => array_values(array_unique($classes)), 'variant_classes' => $variantClasses, 'variant_shells' => $variantShells);
    }

    /**
     * The ids of the ancestors that enclose page content preceding a nested
     * landmark: the outer ancestors down to the deepest one in which a block
     * opens before the next ancestor (or the landmark) does. In the source,
     * those ancestors sized what preceded the chrome (a page background
     * layer, say) to a box that also held the chrome. Ancestors below that
     * point hold only the chrome and the content after it.
     *
     * @param array<int,array<string,mixed>> $stack
     * @return list<string>
     */
    private static function backdropAncestorIds(string $markup, array $stack, int $offset): array
    {
        $deepest = -1;
        foreach ($stack as $level => $ancestor) {
            $start = (int) ($ancestor['inner_offset'] ?? $ancestor['offset']);
            $end = isset($stack[$level + 1]) ? (int) $stack[$level + 1]['offset'] : $offset;
            if (1 === preg_match('/<!--\s*\/?wp:/', substr($markup, $start, max(0, $end - $start)))) $deepest = $level;
        }
        $ids = array();
        for ($level = 0; $level <= $deepest; ++$level) {
            if (!empty($stack[$level]['candidate'])) continue;
            $id = (string) ($stack[$level]['anchor'] ?? '');
            if ('' === $id) {
                foreach (preg_split('/\s+/', trim((string) ($stack[$level]['class_name'] ?? ''))) ?: array() as $class) {
                    $id = (string) EngineMarker::editorAnchorId($class);
                    if ('' !== $id) break;
                }
            }
            if ('' !== $id) $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }

    /**
     * Preceding siblings at every ancestor level have a static block start
     * independent of that chrome. Keep their hooks before removing it.
     *
     * @param array<int,array<string,mixed>> $stack
     * @return list<string>
     */
    private static function precedingStaticStartIds(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $stack, int $offset): array
    {
        $ids = array();
        foreach ($stack as $level => $ancestor) {
            $start = (int) ($ancestor['inner_offset'] ?? $ancestor['offset']);
            $end = (int) ($stack[$level + 1]['offset'] ?? $offset);
            $tokens = array_filter($index->tokens(), static fn(array $token): bool => $token['offset'] >= $start && $token['offset'] < $end);
            $depth = 0;
            foreach ($tokens as $token) {
                if ($token['closing']) { --$depth; continue; }
                $sibling = 0 === $depth;
                if (!$token['self_closing']) ++$depth;
                if (!$sibling) continue;
                $attrs = json_decode($token['attributes'], true);
                $id = (string) ($attrs['anchor'] ?? '');
                if ('' === $id) foreach (preg_split('/\s+/', trim((string) ($attrs['className'] ?? ''))) ?: array() as $class) {
                    $id = (string) EngineMarker::editorAnchorId($class);
                    if ('' !== $id) break;
                }
                if ('' === $id) {
                    // A generated class marks every element of a kind, not this one.
                    $classes = preg_grep('/^(?:blocks-engine-|$)/', preg_split('/\s+/', trim((string) ($attrs['className'] ?? ''))) ?: array(), PREG_GREP_INVERT) ?: array();
                    if (array() !== $classes) $id = '.' . reset($classes);
                }
                if ('' !== $id) $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    /** @param array<string,mixed> $candidate */
    public static function landmarkIdentity(array $candidate): string
    {
        return hash('sha256', ($candidate['identity_markup'] ?? $candidate['markup'] ?? ''));
    }

    /**
     * Position, counted from the page edge, of the edge block that holds the
     * landmark candidate, or null when the edge does not hold it. A candidate
     * that starts with leading chrome spans whole edge blocks and ends at the
     * landmark's own block.
     *
     * @param list<array{offset:int,length:int,identity:string,nested:bool}> $edge
     */
    public function edgeLandmarkIndex(string $markup, array $edge, string $landmark): ?int
    {
        if ('' === $landmark) return null;
        foreach ($edge as $position => $block) {
            $at = strpos(substr($markup, $block['offset'], $block['length']), $landmark);
            if (false !== $at) return $position;
        }
        $starts = array_column($edge, 'offset');
        foreach ($edge as $position => $block) {
            $start = $block['offset'] + $block['length'] - strlen($landmark);
            if (in_array($start, $starts, true) && $landmark === substr($markup, $start, strlen($landmark))) return $position;
        }
        return null;
    }

    /**
     * Whether a block is chrome rather than page content: it carries site
     * navigation beside nothing but links and controls, its own element is a
     * dialog, drawer or hidden layer, or it holds no text or media at all (an
     * overlay or scrim). A region holding navigation beside its own copy, such
     * as a page body opening with breadcrumbs, is page content.
     */
    public static function isOutOfFlowChrome(string $block): bool
    {
        if (1 === preg_match('/<!--\s*wp:navigation\b/', $block)) {
            $rest = preg_replace('/<!--\s*\/?wp:navigation(?:-[a-z]+)?\b.*?-->/s', '', $block) ?? $block;
            return self::hasEmptyContent(preg_replace('#<(a|button)\b[^>]*>.*?</\1\s*>#is', '', $rest) ?? $rest);
        }
        $html = preg_replace('/<!--.*?-->/s', '', $block) ?? '';
        if (1 !== preg_match('/<([a-z][a-z0-9-]*)\b([^>]*)>/i', $html, $tag)) return false;
        if (self::hasEmptyContent($block)) return true;
        if (in_array(strtolower($tag[1]), array('nav', 'dialog'), true)) return true;
        $attributes = $tag[2];
        if (1 === preg_match('/\srole=["\']?(?:dialog|alertdialog|navigation|menu)\b/i', $attributes)) return true;
        return 1 === preg_match('/\saria-(?:hidden=["\']?true|modal=["\']?true)\b|\shidden(?:[\s=>]|$)/i', $attributes);
    }

    public static function hasEmptyContent(string $block): bool
    {
        if (1 === preg_match('/<!--\s*wp:navigation\b/', $block)) return false;
        $html = preg_replace('/<!--.*?-->/s', '', $block) ?? '';
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? $html;
        return '' === trim(html_entity_decode(strip_tags($html))) && 1 !== preg_match('/<(?:img|picture|video|audio|iframe|svg|canvas|object|embed|input|select|textarea|button)\b/i', $html);
    }

    /**
     * Block tree of a markup string: every block with its offsets, parent and children.
     *
     * @return array<int,array{name:string,attributes:string,offset:int,end:int,parent:?int,children:array<int,int>}>
     */
    public static function blockNodes(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index): array
    {
        $markup = $index->markup;
        $nodes = array(); $stack = array();
        foreach ($index->tokens() as $token) {
            $end = $token['offset'] + strlen($token['token']);
            if ($token['closing']) {
                $open = array_pop($stack);
                if (null === $open) return array();
                $nodes[$open]['end'] = $end;
                continue;
            }
            $id = count($nodes);
            $parent = array() === $stack ? null : $stack[count($stack) - 1];
            $nodes[$id] = array('name' => $token['name'], 'attributes' => $token['attributes'], 'offset' => $token['offset'], 'end' => $end, 'parent' => $parent, 'children' => array());
            if (null !== $parent) $nodes[$parent]['children'][] = $id;
            if (!$token['self_closing']) $stack[] = $id;
        }
        return array() === $stack ? $nodes : array();
    }

    /** @param array<int,array<string,mixed>> $nodes @return array<int,int> */
    public static function topLevelNodeIds(array $nodes): array
    {
        return array_keys(array_filter($nodes, static fn(array $node): bool => null === $node['parent']));
    }

    /** @param array<int,array<string,mixed>> $nodes @param array<int,int> $ids */
    public static function nodesHoldMain(string $markup, array $nodes, array $ids): bool
    {
        foreach ($ids as $id) if (preg_match('/"tagName":"main"/', substr($markup, $nodes[$id]['offset'], $nodes[$id]['end'] - $nodes[$id]['offset']))) return true;
        return false;
    }

    public function retainsResponsiveVariantLandmark(string $markup, string $area): bool
    {
        if (1 !== preg_match('/(?:' . preg_quote(CaptureEvidence::ATTRIBUTE_PREFIX, '/') . '[a-z][a-z0-9_-]{0,63}-document|' . preg_quote(CaptureEvidence::DESKTOP_ONLY_CLASS, '/') . '|' . preg_quote(CaptureEvidence::MOBILE_ONLY_CLASS, '/') . '|site-document-variant-[a-z][a-z0-9_-]{0,31})/', $markup)) {
            return false;
        }
        return array() !== $this->documentLandmarks($markup, $area);
    }

    /** @param array<string,mixed> $row */
    public static function responsiveVariantClass(array $row): ?string
    {
        $classes = $row['ancestor_context']['classes'] ?? array();
        if (preg_match('/^<!--\s*wp:group\s+(\{.*?\})\s*-->/s', (string) ($row['markup'] ?? ''), $match)) {
            $attrs = json_decode($match[1], true);
            if (is_array($attrs) && is_string($attrs['className'] ?? null)) $classes = array_merge($classes, preg_split('/\s+/', $attrs['className']) ?: array());
        }
        $variantScopes = $row['ancestor_context']['variant_classes'] ?? array();
        if (is_array($variantScopes) && array() !== $variantScopes) return (string) array_key_last($variantScopes);
        foreach ($classes as $class) if (self::isResponsiveVariantClass((string) $class)) return (string) $class;
        return null;
    }

    public static function isResponsiveVariantClass(string $class): bool
    {
        return CaptureEvidence::isDeviceDocumentClass($class)
            || CaptureEvidence::isDeviceIslandClass($class)
            || 1 === preg_match('/^site-document-variant-[a-z][a-z0-9_-]{0,31}$/', $class);
    }

    /**
     * A hoisted variant's device wrapper: its device document, nested
     * device-only gate or root device island. Its rules and visibility
     * CSS select the device attributes, so a class-only group would detach
     * every device-gated rule from the part.
     *
     * @param array{block:string,wrapper:array{tagName:string,attributes:array<string,mixed>}}|null $shell
     */
    public static function variantVisibilityGroup(string $variantClass, string $innerMarkup, ?array $shell = null): string
    {
        if (null !== $shell) {
            foreach (array_merge(array($shell), array_reverse($shell['outer'] ?? array())) as $wrap) {
                $tag = $wrap['wrapper']['tagName'];
                $opening = '<' . $tag;
                foreach ($wrap['wrapper']['attributes'] as $name => $value) {
                    $opening .= true === $value ? ' ' . $name . '=""' : ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                }
                $innerMarkup = '<!-- wp:' . $wrap['block'] . ' ' . BlockAttributes::encode(array('wrappers' => array($wrap['wrapper']))) . ' -->' . $opening . '>' . $innerMarkup . '</' . $tag . '><!-- /wp:' . $wrap['block'] . ' -->';
            }
            return $innerMarkup;
        }
        $class = htmlspecialchars($variantClass, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $attrs = json_encode(array('className' => $variantClass), JSON_UNESCAPED_SLASHES);
        return '<!-- wp:group ' . $attrs . ' -->' . "\n" . '<div class="wp-block-group ' . $class . '">' . $innerMarkup . '</div>' . "\n" . '<!-- /wp:group -->';
    }

    /**
     * The layout-shell wrapper that carries a capture device document or a
     * root device island (desktop-only/mobile-only), as a
     * shared part may repeat it: its tag, classes and device attributes. The
     * document id and scope marker stay with the page's own document.
     *
     * @param array<string,mixed> $attrs
     * @return array{block:string,wrapper:array{tagName:string,attributes:array<string,mixed>}}|null
     */
    private static function deviceDocumentShell(string $blockName, array $attrs, string $scopeClass): ?array
    {
        if (!str_ends_with($blockName, '/layout-shell')) return null;
        foreach ((array) ($attrs['wrappers'] ?? array()) as $wrapper) {
            $attributes = is_array($wrapper) && is_array($wrapper['attributes'] ?? null) ? $wrapper['attributes'] : array();
            if (!in_array($scopeClass, preg_split('/\s+/', trim((string) ($attributes['class'] ?? ''))) ?: array(), true)) continue;
            $kept = array_intersect_key($attributes, array_flip(array('class', EngineMarker::DEVICE_SCOPE_ATTRIBUTE, CaptureEvidence::DEVICE_DOCUMENT)));
            // A device island's class is itself the gate its visibility CSS selects.
            if (!isset($kept[EngineMarker::DEVICE_SCOPE_ATTRIBUTE]) && !isset($kept[CaptureEvidence::DEVICE_DOCUMENT]) && !CaptureEvidence::isDeviceIslandClass($scopeClass)) return null;
            return array('block' => $blockName, 'wrapper' => array('tagName' => is_string($wrapper['tagName'] ?? null) ? $wrapper['tagName'] : 'div', 'attributes' => $kept));
        }
        return null;
    }

    /**
     * @return array{offset:int,length:int}|null
     */
    public function topLevelShellRange(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, string $area, string $candidateMarkup = '', ?int $offset = null): ?array
    {
        $markup = $index->markup;
        $tokens = array_column($index->tokens(), null, 'offset');
        if ('' !== $candidateMarkup) {
            // Trust an already-known block-tree position over a fresh search: a
            // byte-identical top-level sibling elsewhere in the page must not
            // manufacture ambiguity for a candidate whose position is already
            // structurally proven.
            if (null !== $offset && $offset >= 0 && $candidateMarkup === substr($markup, $offset, strlen($candidateMarkup))) {
                return array('offset' => $offset, 'length' => strlen($candidateMarkup));
            }
            $matches = array();
            foreach ($index->topLevel() as $range) if ($candidateMarkup === substr($markup, $range['offset'], $range['length'])) $matches[] = $range;
            if (1 === count($matches)) return $matches[0];
            if (1 < count($matches)) return null;
        }
        $candidate = null;
        foreach ($index->topLevel() as $range) {
            $token = $tokens[$range['offset']] ?? null;
            if (!is_array($token) || ('group' !== $token['name'] && !str_ends_with($token['name'], '/layout-shell'))) continue;
            $decoded = json_decode($token['attributes'], true);
            if (!is_array($decoded)) continue;
            $tagName = 'group' === $token['name'] ? ($decoded['tagName'] ?? null) : ($decoded['wrappers'][0]['tagName'] ?? null);
            if ($area !== $tagName) continue;
            if (null !== $candidate) return null;
            $candidate = array('start' => $range['offset'], 'end' => $range['offset'] + $range['length']);
        }
        if (!is_array($candidate) || !is_int($candidate['end'])) return null;
        return array('offset' => $candidate['start'], 'length' => $candidate['end'] - $candidate['start']);
    }

    public static function isGroupBlock(string $markup): bool
    {
        if (1 !== preg_match('/^<!--\s*wp:group(?:\s+(\{.*?\}))?\s*-->/s', ltrim($markup), $match)) return false;
        // Runtime-owned dialog boundaries were opaque companion blocks before
        // their contents became core Groups. They are still not layout shells.
        return !isset((json_decode($match[1] ?? '{}', true) ?: array())['metadata']['blocksEngineDialog']);
    }

    private static function isCheckboxBlock(string $markup): bool { return preg_match('/^<!--\s*wp:[a-z][a-z0-9-]*\/authored-input\s+\{[^}]*"type":"checkbox"/', $markup) === 1; }

    private static function blockOpeningMarkup(string $markup): ?string
    {
        if (!preg_match('/^(<!--\s*wp:group(?:\s+[^>]*?)?-->)(<div\b[^>]*>)/s', $markup, $match)) return null;
        return $match[1] . $match[2];
    }

    private static function isDeviceHeaderPair(string $first, string $second): bool
    {
        $header = static function (string $markup): array {
            $end = strpos($markup, '-->');
            if (false === $end || !preg_match('~^<!--\s*wp:[^\s/]+/layout-shell\s+(\{.*\})\s*$~sD', substr($markup, 0, $end), $match)) return array();
            $attrs = json_decode($match[1], true);
            $wrapper = $attrs['wrappers'][0] ?? null;
            return is_array($wrapper) && 'header' === ($wrapper['tagName'] ?? null) ? ArrayField::array($wrapper, 'attributes') : array();
        };
        $left = $header($first);
        $right = $header($second);
        // Compare both source orders; the non-primary capture id carries
        // the profile suffix, but both boxes retain their own id in the part.
        foreach (array(array($left, $right), array($right, $left)) as [$only, $other]) {
            $profile = $only[CaptureEvidence::DEVICE_ONLY] ?? null;
            $id = $other['id'] ?? '';
            if (is_string($profile) && '' !== $profile && is_string($id) && '' !== $id
                && $profile === ($other[CaptureEvidence::DEVICE_HIDE] ?? null)
                && !isset($only[CaptureEvidence::DEVICE_HIDE]) && !isset($other[CaptureEvidence::DEVICE_ONLY])
                && $id . CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX . $profile === ($only['id'] ?? null)) return true;
        }
        return false;
    }

    private static function isShellLandmarkBlock(string $name): bool
    {
        return 'group' === $name || str_ends_with($name, '/scroll-state');
    }

    /**
     * A named footer followed only by its responsive copies still ends the
     * page: a desktop copy and a mobile copy of one footer, each in its own
     * visibility wrapper. Every block after it must sit inside a later
     * candidate with the same identity, or be a wrapper around one.
     *
     * @param array<string,mixed> $row
     * @param list<array<string,mixed>> $rows
     */
    private static function endsWithOwnCopies(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $row, array $rows): bool
    {
        [$from, $to] = $row['followed_tail'];
        // Closed dialogs after the last copy end the page with it.
        foreach ($rows as $copy) if ($copy['offset'] >= $from && $to === ($copy['dialog_tail'][1] ?? null)) $to = $copy['dialog_tail'][0];
        $copies = array_filter($rows, static fn(array $copy): bool => $copy['document_scope'] === $row['document_scope'] && $copy['offset'] >= $from && $copy['offset'] < $to && $copy['identity_markup'] === $row['identity_markup']);
        if (array() === $copies) return false;
        $ends = array();
        foreach ($index->ranges() as $range) $ends[$range['offset']] = $range['offset'] + $range['length'];
        foreach ($index->tokens() as $token) {
            if ($token['closing'] || $token['offset'] < $from || $token['offset'] >= $to) continue;
            foreach ($copies as $copy) {
                $copyEnd = $copy['offset'] + $copy['length'];
                if ($token['offset'] >= $copy['offset'] && $token['offset'] < $copyEnd) continue 2;
                if ($token['offset'] < $copy['offset'] && ($ends[$token['offset']] ?? 0) >= $copyEnd) continue 2;
            }
            return false;
        }
        return true;
    }

    /** An element named footer by one of its classes or by its id. */
    public static function footerAreaFromName(string $className, string $anchor): ?string
    {
        // Non-primary document ids carry an engine suffix; it is not part
        // of the authored landmark name (block JSON has already been decoded).
        $anchor = preg_replace('/' . preg_quote(CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX, '/') . '[a-z][a-z0-9_-]*$/', '', $anchor) ?? $anchor;
        foreach (preg_split('/\s+/', trim($className . ' ' . $anchor)) ?: array() as $class) {
            if (in_array(strtolower($class), array('footer', 'site-footer', 'page-footer', 'widget-footer', 'colophon', 'site-info'), true)) return 'footer';
        }
        return null;
    }

    /**
     * A part's content is its landmark box: the part renders exactly one
     * area landmark and Core's template-part wrapper only transports it.
     * Chrome without that landmark (an edge of skip link, bar and nav, an
     * unlabeled masthead) gets a synthetic, frontend-boxless group with the area tag. Chrome that
     * already holds the landmark keeps it as authored: another landmark
     * around it would nest the two.
     */
    public static function landmarkPartMarkup(string $markup, string $area): string
    {
        if ('' === trim($markup) || self::containsAreaLandmark($markup, $area)) return $markup;
        return '<!-- wp:group {"tagName":"' . $area . '","className":"blocks-engine-shell-landmark"} --><' . $area . ' class="wp-block-group blocks-engine-shell-landmark">' . $markup . '</' . $area . '><!-- /wp:group -->';
    }

    private static function containsAreaLandmark(string $markup, string $area): bool
    {
        $role = 'header' === $area ? 'banner' : 'contentinfo';
        return str_contains($markup, '"tagName":"' . $area . '"') || str_contains($markup, '"role":"' . $role . '"') || 1 === preg_match('/<' . preg_quote($area, '/') . '[\s>]|\srole="' . $role . '"/i', $markup);
    }
}
