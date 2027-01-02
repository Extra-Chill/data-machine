<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

/** Canonical, content-cached reader; never rewrites the captured sidecar. */
final class CapturedInteractionReport
{
    private const MAX_PAGES = ArtifactNormalizer::DEFAULT_MAX_FILES;
    public const MAX_COMPONENTS_PER_PAGE = 64;
    public const MAX_COMPONENTS = 1024;
    public const MAX_EXPANDED_BYTES = ArtifactNormalizer::DEFAULT_MAX_REPORT_FILE_BYTES;

    /** The dialog field {@see self::read()} adds: the state's markup with the node ids its verified box tree is keyed by. */
    public const STAMPED_MARKUP = 'stampedMarkup';

    public static function rejected(): array
    {
        return array('_reader_diagnostics' => array(array(
            'code' => CapturedInteractionBudget::REPORT_LIMIT_CODE,
            'severity' => 'warning',
            'message' => 'The captured interaction report exceeded its entry or expanded size limits.',
            'source' => self::class,
        )));
    }

    /** Keep a bounded cache across projector instances and repeated route work. */
    private static array $cache = array();

    /** @var array<string, list<array<string, mixed>>> Verified state box trees, by the key of their decoded report. */
    private static array $stateTreeCache = array();

    /** Same four-entry bound as decoding; keys retain hashes, not page HTML. */
    private static array $resolvedCache = array();

    public static function read(array $files): ?array
    {
        $report = self::decoded($files);
        if (!self::valid($report)) return $report;
        $capturedPages = CapturedStateUrls::capturedPages($files);
        $key = CapturedComponentStates::inputKey($report, $files) . hash('sha256', serialize($capturedPages));
        if (array_key_exists($key, self::$resolvedCache)) return self::$resolvedCache[$key];
        $report = CapturedComponentStates::shareEvidence($report, $files);
        if (self::valid($report)) {
            self::keepStampedMarkup($report, $capturedPages);
            self::cleanMarkup($report, $capturedPages);
        }
        if (4 <= count(self::$resolvedCache)) array_shift(self::$resolvedCache);
        return self::$resolvedCache[$key] = $report;
    }

    /**
     * The box trees of opened states that describe the exact markup of a state
     * in the report. Every node id is a state's, so none can speak for a node
     * of a page document.
     *
     * @return list<array<string, mixed>>
     */
    public static function stateBoxTrees(array $files): array
    {
        self::decoded($files, $key);
        return self::$stateTreeCache[$key ?? ''] ?? array();
    }

    private static function decoded(array $files, ?string &$key = null): ?array
    {
        foreach ($files as $file) {
            if (!is_string($file['path'] ?? null) || 'interaction-states.json' !== basename($file['path'])) continue;
            $content = $file['content'] ?? null;
            if (!is_string($content)) return null;
            $key = hash('xxh128', $content);
            if (!array_key_exists($key, self::$cache)) {
                if (4 <= count(self::$cache)) {
                    unset(self::$stateTreeCache[array_key_first(self::$cache)]);
                    array_shift(self::$cache);
                }
                $trees = array();
                self::$cache[$key] = self::decode($content, $trees);
                if (array() !== $trees) self::$stateTreeCache[$key] = $trees;
            }
            return self::$cache[$key];
        }
        return null;
    }

    public static function valid(?array $report): bool
    {
        return null !== $report
            && in_array($report['schema'] ?? null, array(CaptureEvidence::CAPTURED_INTERACTIONS_V2_SCHEMA, CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA), true)
            && is_array($report['pages'] ?? null);
    }

    /** Reader warnings from decoding and reference expansion, without resolving shared HTML evidence. */
    public static function diagnostics(array $files): array
    {
        return array_merge(CaptureReceiptReport::diagnostics($files), self::decoded($files)['_reader_diagnostics'] ?? array());
    }

    /** Merge projector findings, reporting the shared reader warning only once. */
    public static function mergeDiagnostics(array ...$groups): array
    {
        $result = array();
        $readerSeen = array();
        foreach ($groups as $group) foreach ($group as $diagnostic) {
            $code = $diagnostic['code'] ?? '';
            if (in_array($code, array('captured_interaction_ref_unresolved', CapturedInteractionBudget::REPORT_LIMIT_CODE, CapturedInteractionBudget::SHARED_LIMIT_CODE, 'capture_receipt_rejected'), true)) {
                if (isset($readerSeen[$code])) continue;
                $readerSeen[$code] = true;
            }
            $result[] = $diagnostic;
        }
        return $result;
    }

    /**
     * Keep a dialog's markup with its node ids where {@see self::verifyStateBoxTrees()}
     * left the state its reference, before cleaning removes them.
     *
     * @param array<string, true>|null $capturedPages
     */
    private static function keepStampedMarkup(array &$report, ?array $capturedPages): void
    {
        foreach ($report['pages'] as &$page) {
            if (!is_array($page) || !is_array($page['components'] ?? null)) continue;
            $sourceUrl = is_string($page['sourceUrl'] ?? null) ? $page['sourceUrl'] : '';
            foreach ($page['components'] as &$component) {
                if (!is_array($component) || !is_array($component['states'] ?? null)) continue;
                foreach ($component['states'] as &$state) {
                    if (!is_array($state) || !is_array($state['evidence'] ?? null) || !is_array($state['evidence']['dialog'] ?? null)) continue;
                    unset($state['evidence']['dialog'][self::STAMPED_MARKUP]);
                    if (isset($state['boxTree']) && is_string($state['evidence']['dialog']['html'] ?? null)) {
                        $state['evidence']['dialog'][self::STAMPED_MARKUP] = CapturedStateUrls::html($state['evidence']['dialog']['html'], $sourceUrl, $capturedPages);
                    }
                }
                unset($state);
            }
            unset($component);
        }
        unset($page);
    }

    /**
     * Take the `stateBoxTrees` table out of the report and return the trees
     * bound to the markup of a state that names them. A state keeps its
     * `boxTree` reference only when its own markup is verified, so an unproven
     * one reads exactly as a state captured without evidence.
     *
     * @return list<array<string, mixed>>
     */
    private static function verifyStateBoxTrees(array &$report): array
    {
        $table = is_array($report['stateBoxTrees'] ?? null) && count($report['stateBoxTrees']) <= self::MAX_COMPONENTS ? $report['stateBoxTrees'] : array();
        unset($report['stateBoxTrees']);
        /** @var array<string, array<string, mixed>|null> $trees */
        $trees = array();
        $owners = array();
        $verified = array();
        $verify = static function (mixed &$component) use ($table, &$trees, &$owners, &$verified): void {
            if (!is_array($component) || !is_array($component['states'] ?? null)) return;
            foreach ($component['states'] as &$state) {
                if (!is_array($state) || !array_key_exists('boxTree', $state)) continue;
                $ref = is_array($state['boxTree']) ? $state['boxTree']['ref'] ?? null : null;
                $dialog = is_array($state['evidence'] ?? null) ? $state['evidence']['dialog'] ?? null : null;
                $markup = is_array($dialog) ? $dialog['html'] ?? null : $state['html'] ?? null;
                $bound = false;
                if (is_string($ref) && is_string($markup) && is_array($table[$ref] ?? null) && self::describes($table[$ref], $markup)) {
                    if (!array_key_exists($ref, $trees)) $trees[$ref] = self::stateTree($table[$ref], $ref, $owners);
                    $bound = null !== $trees[$ref];
                }
                if ($bound) $verified[$ref] = $trees[$ref];
                else unset($state['boxTree']);
            }
            unset($state);
        };
        if (is_array($report['sharedComponents'] ?? null)) {
            foreach ($report['sharedComponents'] as &$component) $verify($component);
            unset($component);
        }
        foreach ($report['pages'] as &$page) {
            if (!is_array($page) || !is_array($page['components'] ?? null)) continue;
            foreach ($page['components'] as &$component) $verify($component);
            unset($component);
        }
        unset($page);
        return array_values($verified);
    }

    /** Whether a tree is bound to this exact markup, under either digest a page sidecar may use. */
    private static function describes(array $tree, string $markup): bool
    {
        $hash = $tree['source_hash'] ?? null;
        if (is_string($hash) && hash_equals(hash('sha256', $markup), strtolower($hash))) return true;
        $scriptless = $tree[BoxTree::SCRIPTLESS_HASH_KEY] ?? null;
        return is_string($scriptless) && hash_equals(BoxTree::scriptlessHash($markup), strtolower($scriptless));
    }

    /**
     * @param array<string, string> $owners The reference that first used each state's id prefix.
     * @return array<string, mixed>|null
     */
    private static function stateTree(array $entry, string $ref, array &$owners): ?array
    {
        $tree = BoxTree::read($entry);
        if (null === $tree || !is_array($tree['viewports'] ?? null) || !is_array($tree['nodes'] ?? null)) return null;
        $prefixes = array();
        foreach ($tree['nodes'] as $id => $_) {
            if (!BoxTree::isStateNodeId($id)) return null;
            $prefixes[strstr($id, ':', true)] = true;
        }
        // One tree numbers one state, and no other tree reuses its numbers.
        if (1 !== count($prefixes)) return null;
        $prefix = (string) array_key_first($prefixes);
        if ($ref !== ($owners[$prefix] ??= $ref)) return null;
        return array('viewports' => $tree['viewports'], 'nodes' => $tree['nodes']);
    }

    /** Clean all captured HTML shards, including nested semantic evidence and snapshots.
     * The original sidecar stays untouched; only markup consumed by projectors is cleaned.
     *
     * @param array<string, true>|null $capturedPages
     */
    private static function cleanMarkup(array &$evidence, ?array $capturedPages, ?string $sourceUrl = null): void
    {
        $sourceUrl = is_string($evidence['sourceUrl'] ?? null) ? $evidence['sourceUrl'] : $sourceUrl;
        foreach ($evidence as $key => &$value) {
            if (is_array($value)) {
                self::cleanMarkup($value, $capturedPages, $sourceUrl);
            } elseif (is_string($key) && is_string($value) && str_ends_with(strtolower($key), 'html')) {
                $corroborated = ($evidence[$key . 'Bytes'] ?? null) === strlen($value);
                if (false !== stripos($value, BoxTree::NODE_ATTRIBUTE)) {
                    $document = \Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization::parseFragment('<div>' . $value . '</div>');
                    $root = $document->documentElement;
                    if ($root instanceof \DOMElement) {
                        BoxTree::removeEvidenceAttributes($root);
                        $html = '';
                        foreach ($root->childNodes as $child) $html .= $document->saveHTML($child);
                        $value = $html;
                        unset($html, $child);
                    }
                    unset($root, $document);
                }
                if (null !== $sourceUrl) $value = CapturedStateUrls::html($value, $sourceUrl, $capturedPages);
                // Do not turn invalid capture sizes into valid evidence during cleanup.
                if ($corroborated) $evidence[$key . 'Bytes'] = strlen($value);
            }
        }
        unset($value);
    }

    /** @param list<array<string, mixed>> $stateTrees Receives the verified state box trees. */
    private static function decode(string $content, array &$stateTrees): ?array
    {
        if (strlen($content) > self::MAX_EXPANDED_BYTES) return self::rejected();
        $report = json_decode($content, true);
        if (!is_array($report)) return null;
        $report['_reader_diagnostics'] = array();
        if (!self::valid($report)) return $report;
        if (count($report['pages']) > self::MAX_PAGES) return self::rejected();
        $stateTrees = self::verifyStateBoxTrees($report);
        $shared = is_array($report['sharedComponents'] ?? null) ? $report['sharedComponents'] : array();
        $bytes = strlen($content);
        $sizes = $missing = array();
        $count = 0;
        $exceeded = false;
        foreach ($report['pages'] as $page) {
            if (!is_array($page) || !is_array($page['components'] ?? null)) continue;
            $entries = count($page['components']);
            $count += $entries;
            $exceeded = $exceeded || $entries > self::MAX_COMPONENTS_PER_PAGE || $count > self::MAX_COMPONENTS;
            foreach ($page['components'] as $component) {
                $ref = self::ref($component);
                if (null === $ref) continue;
                if (self::resolves($ref, $shared)) {
                    $bytes += $sizes[$ref] ??= strlen(serialize($shared[$ref]));
                } elseif (count($missing) < self::MAX_COMPONENTS) {
                    $missing[] = array('source_url' => $page['sourceUrl'] ?? null, 'ref' => $component['ref']);
                }
            }
        }
        if ($exceeded || $bytes > self::MAX_EXPANDED_BYTES) {
            $admitted = CapturedInteractionBudget::admitPages($report['pages'], $shared);
            // Pages now hold what they use, so nothing else may count against the size limit.
            $report = array('schema' => $report['schema'], 'pages' => $admitted['pages'], '_reader_diagnostics' => array());
            if (null !== $admitted['diagnostic']) $report['_reader_diagnostics'][] = $admitted['diagnostic'];
        } else {
            foreach ($report['pages'] as &$page) {
                if (!is_array($page) || !is_array($page['components'] ?? null)) continue;
                $components = array();
                foreach ($page['components'] as $component) {
                    $ref = self::ref($component);
                    if (null === $ref) $components[] = $component;
                    elseif (self::resolves($ref, $shared)) $components[] = $shared[$ref];
                }
                $page['components'] = $components;
            }
            unset($page);
        }
        if ($missing) {
            $report['_reader_diagnostics'][] = array(
                'code' => 'captured_interaction_ref_unresolved',
                'severity' => 'warning',
                'message' => 'Unresolved captured interaction references were skipped.',
                'source' => self::class,
                'context' => array('references' => $missing),
            );
        }
        return $report;
    }

    /** The shared id a page entry names: null for an inline component, false for an unusable id. */
    public static function ref(mixed $component): string|false|null
    {
        if (!is_array($component) || !array_key_exists('ref', $component)) return null;
        return is_string($component['ref']) ? $component['ref'] : false;
    }

    /** @param array<int|string,mixed> $shared */
    public static function resolves(string|false $ref, array $shared): bool
    {
        return false !== $ref && is_array($shared[$ref] ?? null) && !array_key_exists('ref', $shared[$ref]);
    }
}
