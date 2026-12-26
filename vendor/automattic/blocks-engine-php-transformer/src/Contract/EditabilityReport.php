<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Contract;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ContentOnlySectionProjection;

/** Measures bounded editability risks independently of visual-parity evidence. */
final class EditabilityReport
{
    public const SCHEMA = 'blocks-engine/php-transformer/editability-report/v2';
    private const MAX_REPORTED_SIGNALS = 100;
    private const MAX_NORMALIZATION_PATH_ENTRIES = 24;

    /** @param array<int,array<string,mixed>> $blocks @return array<string,mixed> */
    public function fromBlocks(array $blocks, string $sourcePath = '', string $serializedBlocks = '', string $generatedCarrierCss = '', array $runtimeBlockPaths = array(), array $visualBlockPaths = array(), array $sourceProvenance = array(), array $generatedBlocks = array()): array
    {
        $metrics = array(
            'block_count' => 0,
            'leaf_block_count' => 0,
            'content_block_count' => 0,
            'wrapper_block_count' => 0,
            'empty_wrapper_count' => 0,
            'empty_visual_group_count' => 0,
            'empty_runtime_group_count' => 0,
            'max_nesting_depth' => 0,
            'raw_html_block_count' => 0,
            'html_bearing_attribute_count' => 0,
            'html_bearing_table_cell_count' => 0,
            'structural_rich_text_attribute_count' => 0,
            'structural_rich_text_attribute_bytes' => 0,
            'source_marker_class_count' => 0,
            'generated_geometry_class_count' => 0,
            'custom_wrapper_block_count' => 0,
            'layout_shell_wrapper_count' => 0,
            'layout_shell_editable_descendant_count' => 0,
            'responsive_counterpart_count' => 0,
            'serialized_bytes' => '' === $serializedBlocks ? 0 : strlen($serializedBlocks),
        );
        $runtimeBlockPaths = array_map(static fn (string $path): string => str_replace('.innerBlocks', '', $path), $runtimeBlockPaths);
        $visualBlockPaths = array_map(static fn (string $path): string => str_replace('.innerBlocks', '', $path), $visualBlockPaths);
        $walk = new EditabilityWalk($metrics, $sourcePath, $generatedCarrierCss, array_fill_keys($runtimeBlockPaths, true), array_fill_keys($visualBlockPaths, true), $this->provenanceByBlockPath($sourceProvenance), GeneratedBlockEditingSurface::rawHtmlBlockNames($generatedBlocks));
        $walk->walk($blocks, 1, array());
        $metrics = $walk->metrics;
        $blockTypes = $walk->blockTypes;
        $signals = $walk->signals;
        $deepestBlock = $walk->deepestBlock;
        ksort($blockTypes, SORT_STRING);
        $policyWrapperCount = $metrics['wrapper_block_count'] - $metrics['empty_visual_group_count'] - $metrics['empty_runtime_group_count'];
        $metrics['wrapper_to_content_ratio'] = 0 === $metrics['content_block_count']
            ? (float) $policyWrapperCount
            : round($policyWrapperCount / $metrics['content_block_count'], 4);

        $signalCount = count($signals);
        return array(
            'schema' => self::SCHEMA,
            'scope' => array_filter(array('source_path' => $sourcePath), static fn(string $value): bool => '' !== $value),
            'metrics' => $metrics,
            'deepest_block' => $deepestBlock,
            'normalization_evidence' => $this->normalizationEvidence($blocks, (string) ($deepestBlock['block_path'] ?? '')),
            'block_types' => $blockTypes,
            'signals' => $this->boundedSignals($signals),
            'signal_totals' => array(
                'observed' => $signalCount,
                'reported' => min($signalCount, self::MAX_REPORTED_SIGNALS),
                'omitted' => max(0, $signalCount - self::MAX_REPORTED_SIGNALS),
                'truncated' => $signalCount > self::MAX_REPORTED_SIGNALS,
            ),
        );
    }

    /** @param array<string,array<string,mixed>> $documents @return array<string,mixed> */
    public function fromDocuments(array $documents): array
    {
        ksort($documents, SORT_STRING);
        $reports = array();
        $totals = array();
        $blockTypes = array();
        $signals = array();
        $signalCount = 0;
        $keptWrappers = array();
        foreach ($documents as $sourcePath => $document) {
            $report = is_array($document['editability_report'] ?? null) ? $document['editability_report'] : $this->fromBlocks(
                ArrayField::array($document, 'blocks'),
                (string) $sourcePath,
                ArrayField::string($document, 'serialized_blocks'),
                ArrayField::string($document, 'generated_carrier_css'),
                ArrayField::array($document, 'runtime_block_paths'),
                ArrayField::array($document, 'visual_block_paths'),
                ArrayField::array($document, 'source_provenance'),
                ArrayField::array($document, 'generated_blocks')
            );
            $reports[] = array(
                'source_path' => (string) $sourcePath,
                'metrics' => $report['metrics'],
                'deepest_block' => $report['deepest_block'],
                'normalization_evidence' => $report['normalization_evidence'],
                'block_types' => $report['block_types'],
                'signals' => $report['signals'],
                'signal_totals' => $report['signal_totals'],
            );
            $index = array_key_last($reports);
            if (is_array($report['kept_wrappers'] ?? null)) {
                $reports[$index]['kept_wrappers'] = $report['kept_wrappers'];
                $keptWrappers[(string) $sourcePath] = $report['kept_wrappers'];
            }
            if (is_array($document['template_surface'] ?? null)) $reports[$index]['template_surface_declaration'] = $document['template_surface'];
            if (is_array($document['provenance'] ?? null)) $reports[$index]['provenance'] = $document['provenance'];
            foreach ($report['metrics'] as $key => $value) {
                if ('max_nesting_depth' === $key) {
                    $totals[$key] = max((int) ($totals[$key] ?? 0), (int) $value);
                } elseif ('wrapper_to_content_ratio' !== $key) {
                    $totals[$key] = ($totals[$key] ?? 0) + $value;
                }
            }
            foreach ($report['block_types'] as $name => $count) $blockTypes[$name] = ($blockTypes[$name] ?? 0) + $count;
            $signals = array_merge($signals, $report['signals']);
            $signalCount += $report['signal_totals']['observed'];
        }
        $totals['document_count'] = count($reports);
        $policyWrapperCount = ($totals['wrapper_block_count'] ?? 0) - ($totals['empty_visual_group_count'] ?? 0) - ($totals['empty_runtime_group_count'] ?? 0);
        $totals['wrapper_to_content_ratio'] = 0 === ($totals['content_block_count'] ?? 0)
            ? (float) $policyWrapperCount
            : round($policyWrapperCount / $totals['content_block_count'], 4);
        ksort($blockTypes, SORT_STRING);

        return array_merge(array(
            'schema' => self::SCHEMA,
            'metrics' => $totals,
            'block_types' => $blockTypes,
            'documents' => $reports,
            'signals' => $this->boundedSignals($signals),
            'signal_totals' => array(
                'observed' => $signalCount,
                'reported' => min($signalCount, self::MAX_REPORTED_SIGNALS),
                'omitted' => max(0, $signalCount - self::MAX_REPORTED_SIGNALS),
                'truncated' => $signalCount > self::MAX_REPORTED_SIGNALS,
            ),
        ), array() === $keptWrappers ? array() : array('kept_wrappers' => $this->keptWrapperRoutes($keptWrappers)));
    }

    /**
     * Why each single-child wrapper of this document was kept (#8239): the
     * ledger of kept wrappers, each with the refusal every decision path
     * recorded for it (path, reason, stage and detail), the tally of those
     * refusals by path and reason, and the tally of the kept wrappers on the
     * deepest block's ancestry, the chain that sets the document's depth.
     * `sole_blockers` (#8254) counts, by path and guard, the kept wrappers
     * that guard alone refuses on that path, and how many of them hold the
     * deepest chain: lifting the guard would fold up to that many wrappers.
     * A document whose wrappers all folded carries none.
     *
     * @param array<string,mixed> $report From fromBlocks().
     * @param list<array{block_path: string, block_name: string, source_selector: string, refusals: list<array{path: string, reason: string, stage?: string, detail?: string, refusing?: list<string>}>}> $keptWrappers
     * @return array<string,mixed>
     */
    public function withKeptWrappers(array $report, array $keptWrappers): array
    {
        if (array() === $keptWrappers) return $report;
        $route = (string) ($report['scope']['source_path'] ?? '');
        $deepestPath = (string) ($report['deepest_block']['block_path'] ?? '');
        $deepestChain = array_values(array_filter($keptWrappers, static fn (array $kept): bool => '' !== $deepestPath
            && ($deepestPath === $kept['block_path'] || str_starts_with($deepestPath, $kept['block_path'] . '.'))));
        $count = count($keptWrappers);
        $report['kept_wrappers'] = array(
            'count' => $count,
            'by_reason' => self::refusalTally($keptWrappers),
            'deepest_chain' => array(
                'block_path' => $deepestPath,
                'count' => count($deepestChain),
                'by_reason' => self::refusalTally($deepestChain),
            ),
            'sole_blockers' => self::soleBlockerTally($keptWrappers, $deepestChain),
            'ledger' => array_map(static fn (array $kept): array => array_filter(array('route' => $route), static fn (string $value): bool => '' !== $value) + $kept, array_slice($keptWrappers, 0, self::MAX_REPORTED_SIGNALS)),
            'ledger_totals' => array(
                'observed' => $count,
                'reported' => min($count, self::MAX_REPORTED_SIGNALS),
                'omitted' => max(0, $count - self::MAX_REPORTED_SIGNALS),
                'truncated' => $count > self::MAX_REPORTED_SIGNALS,
            ),
        );
        return $report;
    }

    /**
     * Refusal counts by decision path, then reason, most frequent first.
     *
     * @param list<array{refusals: list<array{path: string, reason: string}>}> $keptWrappers
     * @return array<string,array<string,int>>
     */
    private static function refusalTally(array $keptWrappers): array
    {
        $tally = array();
        foreach ($keptWrappers as $kept) {
            foreach ($kept['refusals'] as $refusal) {
                $tally[$refusal['path']][$refusal['reason']] = ($tally[$refusal['path']][$refusal['reason']] ?? 0) + 1;
            }
        }
        return self::sortedTally($tally);
    }

    /**
     * By decision path and guard, the kept wrappers whose only refusal on
     * that path is the guard (`wrappers`), and how many of those are on the
     * deepest chain (`deepest_chain`), most wrappers first.
     *
     * @param list<array{refusals: list<array{path: string, reason: string, refusing?: list<string>}>}> $keptWrappers
     * @param list<array{refusals: list<array{path: string, reason: string, refusing?: list<string>}>}> $deepestChain
     * @return array<string,array<string,array{wrappers: int, deepest_chain: int}>>
     */
    private static function soleBlockerTally(array $keptWrappers, array $deepestChain): array
    {
        $tally = array();
        foreach (array('wrappers' => $keptWrappers, 'deepest_chain' => $deepestChain) as $key => $wrappers) {
            foreach ($wrappers as $kept) {
                foreach ($kept['refusals'] as $refusal) {
                    $refusing = $refusal['refusing'] ?? array($refusal['reason']);
                    if (1 !== count($refusing)) continue;
                    $tally[$refusal['path']][$refusing[0]] ??= array('wrappers' => 0, 'deepest_chain' => 0);
                    ++$tally[$refusal['path']][$refusing[0]][$key];
                }
            }
        }
        return self::sortedSoleBlockers($tally);
    }

    /**
     * @param array<string,array<string,array{wrappers: int, deepest_chain: int}>> $tally
     * @return array<string,array<string,array{wrappers: int, deepest_chain: int}>>
     */
    private static function sortedSoleBlockers(array $tally): array
    {
        ksort($tally, SORT_STRING);
        foreach ($tally as &$guards) {
            uksort($guards, static fn (string $left, string $right): int => array($guards[$right]['wrappers'], $guards[$right]['deepest_chain'], $left) <=> array($guards[$left]['wrappers'], $guards[$left]['deepest_chain'], $right));
        }
        unset($guards);
        return $tally;
    }

    /**
     * @param array<string,array<string,int>> $tally
     * @return array<string,array<string,int>>
     */
    private static function sortedTally(array $tally): array
    {
        ksort($tally, SORT_STRING);
        foreach ($tally as &$reasons) {
            uksort($reasons, static fn (string $left, string $right): int => array($reasons[$right], $left) <=> array($reasons[$left], $right));
        }
        unset($reasons);
        return $tally;
    }

    /**
     * The site-wide kept-wrapper tally and sole-blocker wrapper counts and,
     * per route, its tally, the reasons that hold its deepest chain and its
     * sole blockers.
     *
     * @param array<string,array<string,mixed>> $byRoute Each document's `kept_wrappers`, by route.
     * @return array<string,mixed>
     */
    private function keptWrapperRoutes(array $byRoute): array
    {
        $count = 0;
        $tally = array();
        $soleBlockers = array();
        $routes = array();
        foreach ($byRoute as $route => $kept) {
            $count += (int) ($kept['count'] ?? 0);
            foreach (is_array($kept['by_reason'] ?? null) ? $kept['by_reason'] : array() as $path => $reasons) {
                foreach ($reasons as $reason => $hits) $tally[$path][$reason] = ($tally[$path][$reason] ?? 0) + $hits;
            }
            foreach (is_array($kept['sole_blockers'] ?? null) ? $kept['sole_blockers'] : array() as $path => $guards) {
                foreach ($guards as $guard => $held) $soleBlockers[$path][$guard] = ($soleBlockers[$path][$guard] ?? 0) + (int) ($held['wrappers'] ?? 0);
            }
            $routes[$route] = array(
                'count' => (int) ($kept['count'] ?? 0),
                'by_reason' => $kept['by_reason'] ?? array(),
                'deepest_chain' => $kept['deepest_chain'] ?? array(),
                'sole_blockers' => $kept['sole_blockers'] ?? array(),
            );
        }
        return array('count' => $count, 'by_reason' => self::sortedTally($tally), 'sole_blockers' => self::sortedTally($soleBlockers), 'routes' => $routes);
    }

    /**
     * Site-level design-system metrics from the WordPress site plan: preset
     * share, palette size, unused font families and generated-to-source CSS
     * bytes (see WordPressSitePlan\DesignSystem::metrics()).
     *
     * @param array<string,mixed> $report @param array<string,mixed> $designSystem @return array<string,mixed>
     */
    public function withDesignSystem(array $report, array $designSystem): array
    {
        if (!is_array($designSystem['metrics'] ?? null)) return $report;
        $report['design_system'] = array('schema' => (string) ($designSystem['schema'] ?? ''), 'metrics' => $designSystem['metrics']);
        return $report;
    }

    /**
     * Page sections the site plan locked as contentOnly, per document and in
     * total. Measured on final plan pages: the lock is a site-plan projection.
     *
     * @param array<string,mixed> $report @param array<int,array<string,mixed>> $pages @return array<string,mixed>
     */
    public function withContentOnlySections(array $report, array $pages): array
    {
        $bySource = array();
        foreach ($pages as $page) if (is_array($page) && is_string($page['source_path'] ?? null)) $bySource[$page['source_path']] = ContentOnlySectionProjection::count(array($page));
        if (is_array($report['documents'] ?? null)) foreach ($report['documents'] as &$document) {
            if (is_array($document['metrics'] ?? null) && isset($bySource[$document['source_path'] ?? ''])) $document['metrics']['content_only_section_count'] = $bySource[$document['source_path']];
        }
        unset($document);
        if (is_array($report['metrics'] ?? null)) $report['metrics']['content_only_section_count'] = array_sum($bySource);
        return $report;
    }

    /** @param array<string,mixed> $report @param array<int,array<string,mixed>> $templates @return array<string,mixed> */
    public function withTemplateSurfaceSelection(array $report, array $templates): array
    {
        $selected = array();
        foreach ($templates as $template) if (is_array($template['template_surface'] ?? null) && is_string($template['source_path'] ?? null)) $selected[$template['source_path']] = $template;
        if (!is_array($report['documents'] ?? null)) return $report;
        foreach ($report['documents'] as &$document) {
            $template = $selected[$document['source_path'] ?? ''] ?? null;
            if (!is_array($template)) continue;
            $document['template_surface_selection'] = array('schema' => 'blocks-engine/template-surface-selection/v1', 'role' => $template['template_surface']['role'], 'slug' => $template['template_surface']['slug'], 'selected_source_path' => $template['source_path'], 'source_variants' => $template['template_surface']['source_variants'], 'declaration_provenance' => $template['template_surface']['declaration_provenance'], 'source_provenance' => $template['template_surface']['source_provenance']);
        }
        unset($document);
        return $report;
    }

    /**
     * @param array<int,array<string,mixed>> $blocks
     * @param array<int,int> $path
     * @param array<string,int|float> $metrics
     * @param array<string,int> $blockTypes
     * @param array<int,array<string,mixed>> $signals
     */

    /** @param array<int,array<string,mixed>> $sourceProvenance @return array<string,array<string,mixed>> */
    private function provenanceByBlockPath(array $sourceProvenance): array
    {
        $resolved = array();
        foreach ($sourceProvenance as $provenance) {
            if (!is_array($provenance) || !is_string($provenance['block_path'] ?? null)) continue;
            $path = preg_replace('/(?:^blocks\.|\.innerBlocks\.)/', '.', $provenance['block_path']);
            if (!is_string($path) || !preg_match('/^\.\d+(?:\.\d+)*$/', $path)) continue;
            $resolved[ltrim($path, '.')] = array_filter(array_intersect_key($provenance, array_flip(array('tag', 'selector', 'source_attributes', 'source_fragment', 'source_digest', 'source_bytes', 'source_path', 'context'))), static fn(mixed $value): bool => is_array($value) || '' !== $value);
        }
        return $resolved;
    }

    /** @param array<int,array<string,mixed>> $blocks @return array<string,mixed> */
    private function normalizationEvidence(array $blocks, string $deepestPath): array
    {
        if (!preg_match('/^\d+(?:\.\d+)*$/', $deepestPath)) return array();
        $current = $blocks;
        $entries = array();
        $firstBoundary = null;
        foreach (array_slice(explode('.', $deepestPath), 0, self::MAX_NORMALIZATION_PATH_ENTRIES) as $depth => $index) {
            $block = $current[(int) $index] ?? null;
            if (!is_array($block)) break;
            $name = (string) ($block['blockName'] ?? 'core/freeform');
            $entry = array('block_path' => implode('.', array_slice(explode('.', $deepestPath), 0, $depth + 1)), 'block_name' => $name);
            if (EditabilityWalk::isLayoutShell($name)) {
                $entry['kind'] = 'layout_shell';
                $entry['wrapper_count'] = count(is_array($block['attrs']['wrappers'] ?? null) ? $block['attrs']['wrappers'] : array());
                $entry['reason_code'] = 'folded_wrapper_chain';
            }
            $boundary = $block['_wrapper_normalization_boundary'] ?? null;
            if (is_string($boundary) && '' !== $boundary) {
                $entry['boundary_reason_code'] = $boundary;
                if (null === $firstBoundary) $firstBoundary = array('block_path' => $entry['block_path'], 'block_name' => $name, 'reason_code' => $boundary);
            }
            if (isset($entry['kind']) || isset($entry['boundary_reason_code'])) $entries[] = $entry;
            $current = ArrayField::array($block, 'innerBlocks');
        }
        return array_filter(array('path' => $entries, 'first_boundary' => $firstBoundary), static fn(mixed $value): bool => null !== $value && array() !== $value);
    }

    /** @param array<int,array<string,mixed>> $signals @return array<int,array<string,mixed>> */
    private function boundedSignals(array $signals): array
    {
        // Preserve actionable policy failures when a noisy document reaches the
        // evidence cap; aggregate counts still describe omitted lower-priority facts.
        usort($signals, static fn(array $left, array $right): int => ('structural_rich_text_attribute' === ($right['kind'] ?? '')) <=> ('structural_rich_text_attribute' === ($left['kind'] ?? '')));
        return array_slice($signals, 0, self::MAX_REPORTED_SIGNALS);
    }
}
