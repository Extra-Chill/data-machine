<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CaptureReplayScripts;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityPolicy;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

/**
 * Assembly of compiled-site, source and editability reports and their diagnostics.
 *
 * @internal
 */
final class ArtifactReports
{
    /** @var array<string, string> */
    private array $themeStaticCssCache = array();

    public function __construct(
        private readonly ArtifactPageCompiler $pages,
        private readonly ArtifactStylesheets $stylesheets,
        private readonly DocumentTitles $titles
    ) {}

    public function resetForArtifact(): void
    {
        $this->themeStaticCssCache = array();
    }

    /** @param array<int, array<string, mixed>> $files */
    public function hasUnreproducedSourceMotion(array $files): bool
    {
        $receipt = CaptureReceiptReport::read($files);
        return null !== $receipt
            && CaptureEvidence::SOURCE_INTERACTIVITY_SCHEMA === ($receipt['sourceInteractivity']['schema'] ?? null)
            && is_int($receipt['sourceInteractivity']['unreproduced_route_count'] ?? null)
            && $receipt['sourceInteractivity']['unreproduced_route_count'] > 0;
    }

    /**
     * Captured interactions that exceeded a projection limit or lost their
     * reference are content loss, reported as fallbacks.
     *
     * @param list<array<string,mixed>> $projectionDiagnostics
     * @return list<array<string,mixed>>
     */
    public static function capturedDialogLossFallbacks(array $projectionDiagnostics): array
    {
        $fallbacks = array();
        foreach ($projectionDiagnostics as $projectionDiagnostic) {
            $code = (string) ($projectionDiagnostic['code'] ?? '');
            if (!str_contains($code, 'limit_exceeded') && 'captured_interaction_ref_unresolved' !== $code) continue;
            $fallbacks[] = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackDiagnostic::build(array(
                'diagnostic_code' => $code,
                'severity' => 'error',
                'summary' => $projectionDiagnostic['message'],
                'source' => $projectionDiagnostic['source'] ?? ArtifactCompiler::class,
                'context' => $projectionDiagnostic['context'] ?? array(),
                'conversion_classification' => 'unsupported',
                'loss_class' => 'content_loss',
                'diagnostic_class' => 'content_loss',
            ));
        }
        return $fallbacks;
    }

    /**
     * A rejected capture receipt loses every captured control on its pages:
     * one content-loss fallback per control, or one when none are readable.
     *
     * @param array<string,mixed> $receiptDiagnostic
     * @param array<int,array<string,mixed>> $files
     * @return list<array<string,mixed>>
     */
    public static function receiptLossFallbacks(array $receiptDiagnostic, array $files): array
    {
        $fallbacks = array();
        $lostControls = array();
        foreach (CapturedInteractionReport::read($files)['pages'] ?? array() as $page) {
            foreach ($page['components'] ?? array() as $component) {
                if (is_array($component)) $lostControls[] = array('source_url' => $page['sourceUrl'] ?? null, 'component' => $component['id'] ?? null);
            }
        }
        // A rejected receipt is a loss even when the interaction sidecar is
        // absent or unreadable; never turn unknown control loss into success.
        if (array() === $lostControls) $lostControls[] = array();
        foreach ($lostControls as $control) $fallbacks[] = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackDiagnostic::build(array(
            'diagnostic_code' => $receiptDiagnostic['code'],
            'severity' => 'error',
            'summary' => $receiptDiagnostic['message'],
            'source' => $receiptDiagnostic['context']['path'],
            'context' => array_merge($receiptDiagnostic['context'], $control),
            'conversion_classification' => 'unsupported',
            'loss_class' => 'content_loss',
            'diagnostic_class' => 'content_loss',
        ));
        return $fallbacks;
    }

    /**
     * What the compiler accepted: inventory counts, limits, entry HTML size,
     * references and runtime declarations.
     *
     * @param array<string,mixed> $artifact
     * @param array<string,mixed> $normalized
     * @param array<string,mixed> $referenceReports
     * @return array<string,mixed>
     */
    public function artifactInputReport(array $artifact, array $normalized, string $entryPath, string $html, array $referenceReports): array
    {
        return array(
            'schema'          => ArtifactCompiler::INPUT_SCHEMA,
            'original_schema' => ArrayField::string($artifact, 'schema'),
            'entry_path'      => $entryPath,
            'entrypoints'     => $normalized['entrypoints'],
            'file_count'      => count($normalized['files']),
            'accepted_count'  => count($normalized['files']),
            'rejected_count'  => $normalized['rejected_count'],
            'bytes'           => $normalized['bytes'],
            'files_by_kind'   => $this->countBy($normalized['files'], 'kind'),
            'files_by_role'   => $this->countBy($normalized['files'], 'role'),
            'files_by_mime'   => $this->countBy($normalized['files'], 'mime_type'),
            'files_by_source' => $this->countBy($normalized['files'], 'source'),
            'files_by_intent' => $this->countBy($normalized['files'], 'intent'),
            'truncation_impact' => $normalized['truncation_impact'],
            'limits'          => array(
                'max_files'       => $normalized['limits']['max_files'],
                'max_media_files' => $normalized['limits']['max_media_files'],
                'max_file_bytes'  => $normalized['limits']['max_file_bytes'],
                'max_total_bytes' => $normalized['limits']['max_total_bytes'],
            ),
            'source_hash'     => $normalized['source_hash'],
            'html'            => array(
                'bytes'         => strlen($html),
                'element_count' => preg_match_all('/<\s*[a-z][a-z0-9:-]*(?:\s|>|\/)/i', $html),
            ),
            'internal_links'    => $referenceReports['internal_links'],
            'asset_references'  => $referenceReports['asset_references'],
            'image_references'  => $referenceReports['image_references'],
            'runtime_declarations' => $normalized['runtime_declarations'],
        );
    }

    /**
     * Counts of captured interactions projected natively, and the runtime
     * they replaced; empty when nothing was projected.
     *
     * @param array<string,mixed> $capturedDialogs
     * @return array<string,mixed>
     */
    public static function capturedInteractionReports(array $capturedDialogs): array
    {
        $sourceReports = array();
        $interactionReport = array('schema' => 'blocks-engine/captured-interactions/v1');
        if (0 < $capturedDialogs['projected_count']) {
            $interactionReport['projected_dialog_count'] = $capturedDialogs['projected_count'];
        }
        if (0 < ($capturedDialogs['projected_selectable_set_count'] ?? 0)) {
            $interactionReport['projected_selectable_set_count'] = $capturedDialogs['projected_selectable_set_count'];
        }
        if (0 < ($capturedDialogs['projected_choice_group_count'] ?? 0)) {
            $interactionReport['projected_choice_group_count'] = $capturedDialogs['projected_choice_group_count'];
        }
        if (isset($interactionReport['projected_dialog_count']) || isset($interactionReport['projected_selectable_set_count']) || isset($interactionReport['projected_choice_group_count'])) {
            $sourceReports['captured_interactions'] = $interactionReport;
        }
        if (array() !== ($capturedDialogs['native_runtime_replacements'] ?? array())) {
            $sourceReports['native_runtime_replacements'] = $capturedDialogs['native_runtime_replacements'];
        }
        return $sourceReports;
    }

    /**
     * Each compiled document's blocks, carriers and provenance, as the
     * editability report reads them.
     *
     * @param array<string,mixed> $entryBlocks
     * @param array<string,array<string,mixed>> $compiledHtmlDocuments
     * @param array<string,array<string,mixed>> $fileMetadata
     * @return array<string,array<string,mixed>>
     */
    public function editabilityDocuments(string $entryPath, array $entryBlocks, array $compiledHtmlDocuments, array $fileMetadata): array
    {
        $entryFile = $fileMetadata[$entryPath] ?? array();
        $editabilityDocuments = array($entryPath => array('blocks' => $entryBlocks['blocks'], 'serialized_blocks' => $entryBlocks['serialized_blocks'], 'generated_carrier_css' => $this->cssAssetContent($entryBlocks['assets']), 'runtime_block_paths' => $entryBlocks['runtime_block_paths'], 'visual_block_paths' => $entryBlocks['visual_block_paths'], 'editability_report' => $entryBlocks['editability_report'], 'template_surface' => $entryFile['metadata']['template_surface'] ?? null, 'provenance' => $entryFile['provenance'] ?? null));
        foreach ($compiledHtmlDocuments as $sourcePath => $compiledHtmlDocument) {
            $sourceFile = $fileMetadata[$sourcePath] ?? array();
            $editabilityDocuments[(string) $sourcePath] = array(
                'blocks' => ArrayField::array($compiledHtmlDocument, 'blocks'),
                'serialized_blocks' => ArrayField::string($compiledHtmlDocument, 'serialized_blocks'),
                'generated_carrier_css' => $this->cssAssetContent(ArrayField::array($compiledHtmlDocument, 'assets')),
                'runtime_block_paths' => $compiledHtmlDocument['runtime_block_paths'],
                'visual_block_paths' => $compiledHtmlDocument['visual_block_paths'],
                'editability_report' => $compiledHtmlDocument['editability_report'],
                'template_surface' => $sourceFile['metadata']['template_surface'] ?? null,
                'provenance' => $sourceFile['provenance'] ?? null,
            );
        }
        return $editabilityDocuments;
    }

    /**
     * @param array<string,mixed> $editabilityPolicy
     * @return list<array<string,mixed>>
     */
    public static function editabilityPolicyDiagnostics(array $editabilityPolicy): array
    {
        $diagnostics = array();
        foreach (array('failures' => array('editability_policy_failed', 'error'), 'findings' => array('editability_policy_degraded', 'warning')) as $key => list($code, $severity)) {
            foreach ($editabilityPolicy[$key] as $failure) {
                $diagnostics[] = ArtifactDiagnostics::make($code, $severity, (string) $failure['message'], array(
                    'policy_schema' => EditabilityPolicy::SCHEMA,
                    'metric' => $failure['metric'],
                    'actual' => $failure['actual'],
                    'maximum' => $failure['maximum'],
                    'source_path' => $failure['source_path'] ?? '',
                ));
            }
        }
        return $diagnostics;
    }

    /**
     * The responsive counterpart editor module, as a companion editor script.
     *
     * @return list<array{handle:string,content:string,dependencies:array<mixed>}>
     */
    public static function responsiveEditorScripts(mixed $editorModule): array
    {
        $editorScripts = array();
        if ( is_array($editorModule)
            && is_string($editorModule['handle'] ?? null)
            && is_string($editorModule['content'] ?? null)
            && is_array($editorModule['script_dependencies'] ?? null)
        ) {
            $editorScripts[] = array(
                'handle'       => $editorModule['handle'],
                'content'      => $editorModule['content'],
                'dependencies' => $editorModule['script_dependencies'],
            );
        }
        return $editorScripts;
    }

    /**
     * The artifact's provenance, with its source URL when that is a plain
     * http(s) URL without credentials.
     *
     * @param array<string,mixed> $artifact
     * @return list<array<string,mixed>>
     */
    public function sourceProvenance(array $artifact, mixed $sourceHash): array
    {
        $provenance = array(
            array(
                'source_format' => 'artifact',
                'input_keys'    => $this->sourceOperationInputKeys($artifact),
                'source_hash'   => $sourceHash,
            ),
        );
        $sourceUrl = is_array($artifact['provenance'] ?? null) && is_string($artifact['provenance']['source_url'] ?? null)
            ? trim($artifact['provenance']['source_url'])
            : '';
        $sourceUrlParts = '' !== $sourceUrl ? parse_url($sourceUrl) : false;
        if ( is_array($sourceUrlParts) && in_array(strtolower((string) ($sourceUrlParts['scheme'] ?? '')), array( 'http', 'https' ), true) && '' !== (string) ($sourceUrlParts['host'] ?? '') && !isset($sourceUrlParts['user'], $sourceUrlParts['pass']) ) {
            $provenance[0]['source_url'] = $sourceUrl;
        }
        return $provenance;
    }

    /**
     * Detailed normalization warnings remain available on normalized artifacts
     * and staged plans. Terminal results expose their bounded aggregate only.
     *
     * @param array<int,array<string,mixed>> $diagnostics
     * @return array<int,array<string,mixed>>
     */
    public function operatorFacingNormalizationDiagnostics(array $diagnostics): array
    {
        $rejectionCodes = array_fill_keys(array(
            'file_limit_exceeded',
            'unsafe_artifact_path',
            'invalid_payload_reference',
            'invalid_base64_content',
            'missing_file_payload',
            'artifact_file_too_large',
            'artifact_total_too_large',
        ), true);
        return array_values(array_filter(
            $diagnostics,
            static fn(array $diagnostic): bool => !isset($rejectionCodes[$diagnostic['code'] ?? ''])
        ));
    }

    /** @param array<int,array<string,mixed>> $assets */
    private function cssAssetContent(array $assets): string
    {
        $content = array();
        foreach ($assets as $asset) if ('css' === ($asset['kind'] ?? '') && 'engine-support' === ($asset['source'] ?? '') && is_string($asset['content'] ?? null)) $content[] = $asset['content'];
        return implode("\n", $content);
    }

    /**
     * Merge per-document responsive counterpart contracts into one bounded
     * artifact report. Counterpart entries gain their owning source path so a
     * consumer can attribute every declared pair, and the editor module is
     * carried once.
     *
     * @param array<string, array<string, mixed>> $reports Keyed by source path.
     * @return array<string, mixed>
     */
    public function mergeResponsiveCounterpartContracts(array $reports): array
    {
        $merged = array(
            'schema' => \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ResponsiveCorrespondence::SCHEMA,
            'pairing_rule' => 'stable_source_id_and_variant_structure_only',
            'counterparts' => array(),
            'metrics' => array('declared_count' => 0, 'declined_count' => 0, 'document_count' => count($reports)),
        );
        $editorModule = array();
        ksort($reports, SORT_STRING);
        foreach ($reports as $sourcePath => $report) {
            foreach (ArrayField::array($report, 'counterparts') as $counterpart) {
                if (!is_array($counterpart)) {
                    continue;
                }
                $counterpart['source_path'] = (string) $sourcePath;
                $merged['counterparts'][] = $counterpart;
            }
            foreach (ArrayField::array($report, 'declined') as $declinedEntry) {
                if (is_array($declinedEntry)) {
                    $declinedEntry['source_path'] = (string) $sourcePath;
                    $merged['declined'][] = $declinedEntry;
                }
            }
            foreach (array('declared_count', 'declined_count') as $metric) {
                $merged['metrics'][$metric] += (int) ($report['metrics'][$metric] ?? 0);
            }
            if (array() === $editorModule && is_array($report['editor_module'] ?? null)) {
                $editorModule = $report['editor_module'];
            }
        }
        if (array() !== $merged['counterparts']) {
            usort($merged['counterparts'], static function (array $left, array $right): int {
                return [$left['source_path'], $left['token']] <=> [$right['source_path'], $right['token']];
            });
        }
        if (array() !== $editorModule) {
            $merged['editor_module'] = $editorModule;
        }
        return $merged;
    }

    /** @param array<string, mixed> $entryEvidence @param array<string, array<string, mixed>> $documents @param array<int, array<string, mixed>> $assets */
    public function reusableComponentEvidence(string $entryPath, array $entryEvidence, array $documents, array $assets): array
    {
        $candidates = array();
        $append = static function (string $sourcePath, array $evidence) use (&$candidates): void {
            foreach (ArrayField::array($evidence, 'candidates') as $candidate) {
                if (is_array($candidate) && is_string($candidate['fingerprint'] ?? null) && is_string($candidate['path'] ?? null) && is_string($candidate['tag'] ?? null)) $candidates[$candidate['fingerprint']][] = array('source_path' => $sourcePath, 'path' => $candidate['path'], 'tag' => $candidate['tag']);
            }
        };
        $append($entryPath, $entryEvidence);
        foreach ($documents as $sourcePath => $document) $append((string) $sourcePath, ArrayField::array($document, 'reusable_components'));
        $mapped = array();
        foreach ($assets as $asset) foreach (ArrayField::array($asset, 'component_occurrence_counts') as $fingerprint => $count) if (is_string($fingerprint) && is_int($count)) $mapped[$fingerprint] = (int) ($mapped[$fingerprint] ?? 0) + $count;
        $components = array();
        foreach ($candidates as $fingerprint => $occurrences) {
            if (count($occurrences) < 2) continue;
            $tag = $occurrences[0]['tag'];
            $mappedCount = (int) ($mapped[$fingerprint] ?? 0);
            $retained = min(count($occurrences), 8);
            $omitted = count($occurrences) - $retained;
            $components[] = array('fingerprint' => $fingerprint, 'tag' => $tag, 'occurrence_count' => count($occurrences), 'mapping' => 'svg' === $tag && $mappedCount === count($occurrences) ? 'shared_core_image_asset' : ('svg' === $tag ? 'capability_gap:svg_instances_not_all_core_image_assets' : 'capability_gap:no_safe_reusable_block_mapping'), 'mapped_asset_occurrence_count' => $mappedCount, 'occurrence_limit' => 8, 'retained_occurrence_count' => $retained, 'omitted_occurrence_count' => $omitted, 'truncated' => 0 < $omitted, 'truncation_reason' => 0 < $omitted ? 'max_occurrences' : '', 'incomplete' => 0 < $omitted, 'occurrences' => array_slice($occurrences, 0, 8));
        }
        usort($components, static fn(array $a, array $b): int => $b['occurrence_count'] <=> $a['occurrence_count'] ?: strcmp($a['fingerprint'], $b['fingerprint']));
        $documentScans = array();
        $scan = static function (string $sourcePath, array $evidence) use (&$documentScans): void { $documentScans[] = array('source_path' => $sourcePath, 'scanned_node_count' => (int) ($evidence['scanned_node_count'] ?? 0), 'candidate_count' => (int) ($evidence['candidate_count'] ?? 0), 'omitted_candidate_count' => (int) ($evidence['omitted_candidate_count'] ?? 0), 'truncated' => array_values(ArrayField::array($evidence, 'truncated'))); };
        $scan($entryPath, $entryEvidence);
        foreach ($documents as $sourcePath => $document) $scan((string) $sourcePath, ArrayField::array($document, 'reusable_components'));
        $truncated = array_values(array_unique(array_merge(...array_map(static fn(array $scan): array => $scan['truncated'], $documentScans))));
        $componentOmitted = max(0, count($components) - 32);
        $documentOmitted = max(0, count($documentScans) - 64);
        if (0 < $componentOmitted) $truncated[] = 'max_components';
        if (0 < $documentOmitted) $truncated[] = 'max_documents';
        if (array_filter($components, static fn(array $component): bool => !empty($component['incomplete']))) $truncated[] = 'max_occurrences';
        $truncated = array_values(array_unique($truncated));
        return array('schema' => 'blocks-engine/reusable-component-recognition/v1', 'limits' => array('max_components' => 32, 'max_documents' => 64), 'retained_component_count' => min(count($components), 32), 'omitted_component_count' => $componentOmitted, 'components' => array_slice($components, 0, 32), 'scanned_node_count' => array_sum(array_column($documentScans, 'scanned_node_count')), 'candidate_count' => array_sum(array_column($documentScans, 'candidate_count')), 'omitted_candidate_count' => array_sum(array_column($documentScans, 'omitted_candidate_count')), 'retained_document_count' => min(count($documentScans), 64), 'omitted_document_count' => $documentOmitted, 'truncated' => $truncated, 'incomplete' => array() !== $truncated, 'documents' => array_slice($documentScans, 0, 64));
    }

    /** @param array<string,mixed> $artifact @return array<int,string> */
    private function sourceOperationInputKeys(array $artifact): array
    {
        $sourceOperation = $artifact['source_operation'] ?? null;
        $inputKeys = is_array($sourceOperation) ? ($sourceOperation['input_keys'] ?? null) : null;
        if (is_array($sourceOperation) && 'blocks-engine/php-transformer/source-operation/v1' === ($sourceOperation['schema'] ?? null) && is_array($inputKeys) && array_is_list($inputKeys)) {
            foreach ($inputKeys as $key) {
                if (!is_string($key) || '' === $key) {
                    return array_values(array_filter(array_keys($artifact), 'is_string'));
                }
            }
            return $inputKeys;
        }
        return array_values(array_filter(array_keys($artifact), 'is_string'));
    }

    /**
     * Collect the `<link>` tags declared across the artifact's HTML sources so
     * downstream font materialization can detect linked web-font stylesheets
     * (e.g. Google Fonts) without re-parsing every document. Deduplicated to
     * stay bounded for multi-page sites that repeat a shared `<head>`.
     *
     * @param array<int, array<string, mixed>> $files
     */
    private function themeFontLinkHtml(array $files): string
    {
        $tags = array();
        foreach ( $files as $file ) {
            if ( 'html' !== ($file['kind'] ?? '') || ! is_string($file['content'] ?? null) ) {
                continue;
            }
            foreach ( StyleTagScanner::scanLinks((string) $file['content']) as $link ) {
                $tags[trim($link['tag'])] = true;
            }
        }

        return implode("\n", array_keys($tags));
    }

    /**
     * Aggregate the artifact's authored CSS (linked stylesheet files plus inline
     * `<style>` blocks) so downstream font materialization can read generic
     * `font-family` declarations. Deduplicated and order-preserving.
     *
     * @param array<int, array<string, mixed>> $files
     */
    private function themeStaticCss(array $files): string
    {
		$cacheKey = 'authored';
		if ( array_key_exists($cacheKey, $this->themeStaticCssCache) ) {
			return $this->themeStaticCssCache[$cacheKey];
		}
        $blocks = array();
        foreach ( $files as $file ) {
            $content = is_string($file['content'] ?? null) ? (string) $file['content'] : '';
            if ( '' === trim($content) ) {
                continue;
            }

            if ( 'css' === ($file['kind'] ?? '') ) {
                $blocks[trim($content)] = true;
                continue;
            }

            if ( 'html' === ($file['kind'] ?? '') && preg_match_all('/<style\b[^>]*>(.*?)<\/style>/is', $content, $matches) ) {
                foreach ( $matches[1] as $style ) {
                    $style = trim((string) $style);
                    if ( '' !== $style ) {
                        $blocks[$style] = true;
                    }
                }
            }
        }

        $css = implode("\n", array_keys($blocks));

		return $this->themeStaticCssCache[$cacheKey] = $css;
    }

    /** @return array<int,array{path:string,content:string,source_hash:string}> */
    private function themeFontCssSources(array $files): array
    {
        $sources = array();
        foreach ( $files as $file ) {
            if ( 'css' !== ($file['kind'] ?? '') || ! is_string($file['content'] ?? null) || strlen($file['content']) === strspn($file['content'], " \t\n\r\0\x0B") ) continue;
            $sources[] = array('path' => (string) ($file['path'] ?? 'css:input'), 'content' => $file['content'], 'source_hash' => (string) ($file['provenance']['hash'] ?? hash('sha256', $file['content'])));
        }
        return ArtifactInput::sortedByPath($sources);
    }

    private function hasHtmlAttribute(string $tag, string $name): bool
    {
        return array_key_exists(strtolower($name), HtmlTagScanner::attributes($tag));
    }

    /**
     * @param array{files: array<int, array<string, mixed>>, bytes: int, source_hash: string} $artifact
     * @param array<int, array<string, mixed>> $documents
     * @param array<int, array<string, mixed>> $assets
     * @param array<int, array<string, mixed>> $blockTypes
     * @param array<int, array<string, mixed>> $authoredFiles Site files before stylesheet projection, whose
     *                                                       author rules page titles read.
     * @return array<string, mixed>
     */
    public function compiledSiteReport(array $artifact, string $entryPath, array $documents, array &$assets, array $blockTypes, string $serializedBlocks, array $entryShellArtifacts = array(), array $compiledHtmlDocuments = array(), array $inlineShellArtifacts = array(), array $entryDocumentRootMarkers = array(), array $entryDesignUsage = array(), array $authoredFiles = array()): array
    {
        $authoredStylesheets = fn (string $html, string $path): array => array() === $authoredFiles ? array() : $this->stylesheets->authorStylesheetAssetsWithImports($this->stylesheets->stylesheetAssetsForSource($html, $path, $authoredFiles), $authoredFiles);
        $pages = array();
        $assetPayloadsByPath = array();
        foreach ( $assets as $asset ) {
            $path = (string) ($asset['path'] ?? '');
            $payload = is_string($asset['visual_payload'] ?? null) ? $asset['visual_payload'] : (is_string($asset['content_base64'] ?? null) ? $asset['content_base64'] : (string) ($asset['content'] ?? ''));
            $assetPayloadsByPath[$path][$payload] = true;
        }
        $titleCounts = array();
        foreach ( $artifact['files'] as $file ) {
            if ( 'html' !== ($file['kind'] ?? '') || HtmlFragmentIncludes::isTemplatePartFile($file) ) {
                continue;
            }
            $declaration = HtmlTagScanner::scan((string) ($file['content'] ?? ''), 'title')[0] ?? null;
            if ( null !== $declaration ) {
                $key = trim(html_entity_decode(strip_tags($declaration['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $titleCounts[$key] = ($titleCounts[$key] ?? 0) + 1;
            }
        }
        $sharedTitle = $this->titles->sharedDocumentTitleSegment($artifact['files'], $entryPath);
        $siteNameSegments = $sharedTitle['segments'];
        $siteNameEdge = $sharedTitle['edge'];
        $entryNavigationLabel = $this->titles->entryNavigationLabel($artifact['files'], $siteNameSegments);
        $entryTitle = '';
        $entryDocumentTitle = '';
        foreach ( $artifact['files'] as $file ) {
            if ( $entryPath === ($file['path'] ?? '') ) {
                $entryHtml = (string) ($file['content'] ?? '');
                $entryTitle = $this->titles->titleFromHtml($entryHtml, $entryPath, $entryPath, '', $siteNameSegments, $siteNameEdge, $entryNavigationLabel, '', $titleCounts, $artifact['files'], $file['metadata']['declared_content']['title'] ?? null, $authoredStylesheets($entryHtml, $entryPath));
                $entryTitles = HtmlTagScanner::scan($entryHtml, 'title');
                if ( isset($entryTitles[0]) ) {
                    $entryDocumentTitle = $entryTitles[0]['content'];
                }
                break;
            }
        }
        foreach ( $artifact['files'] as $file ) {
            if ( 'html' !== ($file['kind'] ?? '') || HtmlFragmentIncludes::isTemplatePartFile($file) ) {
                continue;
            }

            $path = (string) ($file['path'] ?? '');
            $title = $this->titles->titleFromHtml((string) ($file['content'] ?? ''), $path, $entryPath, $entryTitle, $siteNameSegments, $siteNameEdge, $entryNavigationLabel, $entryDocumentTitle, $titleCounts, $artifact['files'], $file['metadata']['declared_content']['title'] ?? null, $authoredStylesheets((string) ($file['content'] ?? ''), $path));
            $slug = ArtifactPath::slug($path, $entryPath);
            $content = (string) ($file['content'] ?? '');
            $compiledBlocks = $path === $entryPath
                ? array('serialized_blocks' => $serializedBlocks, 'assets' => array(), 'shell_artifacts' => $entryShellArtifacts, 'document_root_markers' => $entryDocumentRootMarkers, 'design_usage' => $entryDesignUsage)
                : ($compiledHtmlDocuments[$path] ?? $this->pages->compileHtmlDocumentBlocks($content, $path, $artifact['files'], 'artifact-document', '', true));
            foreach ( $compiledBlocks['assets'] ?? array() as $generatedAsset ) {
                if ( is_array($generatedAsset) ) {
                    if ( 'css' === ($generatedAsset['kind'] ?? null) ) {
                        $generatedAsset['compilation'] = array('scope' => 'page', 'id' => $path);
                    }
                    $generatedAssetPath = (string) ($generatedAsset['path'] ?? '');
                    $payload = is_string($generatedAsset['visual_payload'] ?? null) ? $generatedAsset['visual_payload'] : (is_string($generatedAsset['content_base64'] ?? null) ? $generatedAsset['content_base64'] : (string) ($generatedAsset['content'] ?? ''));
                    if ( isset($assetPayloadsByPath[$generatedAssetPath][$payload]) ) {
                        continue;
                    }
                    $assets[] = $generatedAsset;
                    $assetPayloadsByPath[$generatedAssetPath][$payload] = true;
                }
            }
            $blockMarkup = (string) ($compiledBlocks['serialized_blocks'] ?? '');
            if ( '' === $blockMarkup && '' !== trim($content) ) {
                $blockMarkup = $compiledBlocks['fallback_block_markup'] ?? $this->pages->htmlDocumentBlockMarkup($content);
            }
            $bodyFormat = '' !== trim($blockMarkup) ? 'blocks' : 'html';
            $pages[] = array_filter(
                array(
                    'source_path'    => $path,
                    'kind'           => 'html',
                    'role'           => $file['role'] ?? 'document',
                    'entrypoint'     => $path === $entryPath,
                    'slug'           => $slug,
                    'title'          => $title,
                    'metadata'       => array_merge($this->documentMetadata($path, 'html', (string) ($file['role'] ?? 'document'), $slug, $title, $bodyFormat), is_string($file['metadata']['route_path'] ?? null) ? array('route_path' => $file['metadata']['route_path']) : array(), is_string($file['metadata']['post_type'] ?? null) ? array('post_type' => $file['metadata']['post_type'], 'post_type_declaration' => 'metadata:post_type') : array(), is_array($file['metadata']['template_surface'] ?? null) ? array('template_surface' => $file['metadata']['template_surface']) : array(), is_array($file['metadata']['structured_data'] ?? null) ? array('structured_data' => $file['metadata']['structured_data']) : array(), is_array($file['metadata']['declared_content'] ?? null) ? array('declared_content' => $file['metadata']['declared_content']) : array()),
                    'document_metadata' => $this->fullDocumentMetadata($content, $path, $artifact['files'], $path === $entryPath ? $assets : ($compiledBlocks['assets'] ?? array()), ArrayField::array($compiledBlocks, 'document_root_markers')),
                    'html'           => $file['content'] ?? '',
                    'body_format'    => $bodyFormat,
                    'block_markup'   => $blockMarkup,
                    'shell_artifacts' => ArrayField::array($compiledBlocks, 'shell_artifacts'),
                    'runtime_islands' => ArrayField::array($compiledBlocks, 'runtime_islands'),
                    'design_usage'   => ArrayField::array($compiledBlocks, 'design_usage'),
                    'bytes'          => $file['bytes'] ?? 0,
                    'mime_type'      => $file['mime_type'] ?? 'text/html',
                    'asset_references' => $this->assetReferencePaths($assets),
                    'provenance'     => $file['provenance'] ?? array(),
                ),
                static fn (mixed $value): bool => array() !== $value
            );
        }

        foreach ( $documents as $document ) {
            $pages[] = array_filter(
                array(
                    'source_path'  => $document['source_path'] ?? '',
                    'kind'         => $document['kind'] ?? 'document',
                    'role'         => 'document',
                    'entrypoint'   => false,
                    'slug'         => $document['slug'] ?? '',
                    'title'        => $document['title'] ?? '',
                    'metadata'     => $this->documentMetadata(
                        (string) ($document['source_path'] ?? ''),
                        (string) ($document['kind'] ?? 'document'),
                        'document',
                        (string) ($document['slug'] ?? ''),
                        (string) ($document['title'] ?? ''),
                        (string) ($document['body_format'] ?? ''),
                        $document
                    ),
                    'body_format'  => $document['body_format'] ?? '',
                    'block_markup' => $document['block_markup'] ?? '',
                    'provenance'   => $document['provenance'] ?? array(),
                ),
                static fn (mixed $value): bool => array() !== $value
            );
        }

        $templateParts = $this->compiledSiteTemplateParts($artifact['files']);
        // Preserve the v1 report's established entry-shell shape while the v2
        // plan uses complete shell candidates for cross-page comparison.
        $partSlugs = array_fill_keys(array_column($templateParts, 'slug'), true);
        foreach ( $entryShellArtifacts as $shellArtifact ) {
            if ( ! is_array($shellArtifact) ) {
                continue;
            }
            $slug = (string) ($shellArtifact['slug'] ?? '');
            if ( isset($partSlugs[$slug]) ) {
                $shellArtifact['slug'] = 'entry-' . $slug;
            }
            $partSlugs[(string) $shellArtifact['slug']] = true;
            $templateParts[] = $shellArtifact;
        }

        return array(
            'schema'      => 'blocks-engine/php-transformer/compiled-site/v1',
            'source_hash' => $artifact['source_hash'],
            'entry_path'  => $entryPath,
            'pages'       => $pages,
            'assets'      => $this->compiledSiteAssets($assets),
            'template_parts' => $templateParts,
            'inline_shell_artifacts' => $inlineShellArtifacts,
            'visual_repair' => $this->compiledSiteVisualRepair($assets, $artifact['files']),
            'runtime_declarations' => $artifact['runtime_declarations'],
            'theme'       => array_filter(
                array(
                    'stylesheets' => $this->assetPathsByIntentOrRole($assets, 'style', 'stylesheet'),
                    'scripts'     => $this->assetPathsByIntentOrRole($assets, 'behavior', 'script'),
                    'fonts'       => $this->assetPathsByRole($assets, 'font'),
                    'images'      => $this->assetPathsByRole($assets, 'image'),
                    'font_link_html' => $this->themeFontLinkHtml($artifact['files']),
                    'static_css'  => $this->themeStaticCss($artifact['files']),
                    'font_css_sources' => $this->themeFontCssSources($artifact['files']),
                    'template_parts' => array_values(array_map(
                        static fn (array $part): string => (string) ($part['source_path'] ?? ''),
                        $templateParts
                    )),
                    'block_types' => array_values(array_map(
                        static fn (array $blockType): string => (string) ($blockType['name'] ?? ''),
                        $blockTypes
                    )),
                ),
                static fn (mixed $value): bool => '' !== $value && array() !== $value
            ),
            'totals'      => array(
                'pages'       => count($pages),
                'assets'      => count($assets),
                'input_bytes' => $artifact['bytes'],
            ),
        );
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function documentMetadata(string $sourcePath, string $kind, string $role, string $slug, string $title, string $bodyFormat, array $document = array()): array
    {
        return array_filter(
            array(
                'source_path' => $sourcePath,
                'kind'        => $kind,
                'role'        => $role,
                'post_type'   => $document['post_type'] ?? ('document' === $role ? 'page' : ''),
                'slug'        => $slug,
                'title'       => $title,
                'excerpt'     => $document['excerpt'] ?? '',
                'date'        => $document['date'] ?? '',
                'template'    => $document['template'] ?? '',
                'taxonomies'  => $document['taxonomies'] ?? array(),
                'frontmatter' => $document['frontmatter'] ?? array(),
                'body_format' => $bodyFormat,
            ),
            static fn (mixed $value): bool => '' !== $value && array() !== $value
        );
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<int, string> $projectedRootMarkers Engine marker classes the
     * compilation installed on the analysis document root; the root registry
     * must materialize them or projected `:root:not(.marker)` predicates would
     * invert their source truth on every rendered route.
     */
    private function fullDocumentMetadata(string $html, string $sourcePath, array $files, array $generatedAssets = array(), array $projectedRootMarkers = array()): array
    {
        $reference = static fn(string $value): array => array('url' => $value);
        $attributes = function (string $tag, array $names): array {
            $values = array();
            foreach ($names as $name) {
                if (!$this->hasHtmlAttribute($tag, $name)) continue;
                $value = HtmlTagScanner::attribute($tag, $name);
                // HTML's empty and invalid-value CORS states both select anonymous.
                $values[in_array($name, array(CaptureEvidence::DEVICE_STYLE, CaptureEvidence::SOURCE_MEDIA), true) ? $name : str_replace('-', '_', $name)] = 'crossorigin' === $name && '' === $value ? 'anonymous' : $value;
            }
            return $values;
        };
        $inlineScripts = array();
        // The head projection and loading metadata must resolve the same
        // source-owned occurrence, including scripts already materialized by
        // artifact normalization (not only scripts generated during block
        // conversion).
        foreach (ArtifactNormalizer::inlineOccurrences(array_merge($files, $generatedAssets)) as $asset) if ('inline-script' === ($asset['source'] ?? null) && $sourcePath === ($asset['source_path'] ?? null) && is_string($asset['selector'] ?? null) && is_string($asset['path'] ?? null)) $inlineScripts[$asset['selector']] = $asset['path'];
        $meta = array(); $links = array(); $scripts = array();
        foreach (HtmlTagScanner::scan($html, 'meta') as $declaration) {
            $tag = $declaration['tag'];
            $row = $attributes($tag, array('charset', 'name', 'property', 'http-equiv', 'content'));
            if (array() !== $row) { $row = array_merge(array('order' => count($meta), 'placement' => $declaration['placement']), $row); $meta[] = $row; }
        }
        foreach (HtmlTagScanner::scan($html, 'link') as $link) {
            $tag = $link['tag']; $href = HtmlTagScanner::attribute($tag, 'href');
            if ('' === $href) continue;
            $links[] = array_merge(array('order' => count($links), 'placement' => $link['placement']), $attributes($tag, array('rel', 'type', 'media', 'integrity', 'crossorigin', 'referrerpolicy', 'as', 'fetchpriority', 'sizes', 'hreflang', CaptureEvidence::DEVICE_STYLE, CaptureEvidence::SOURCE_MEDIA)), $reference($href));
        }
        $scriptIndex = 0;
        foreach (HtmlTagScanner::scan($html, 'script') as $script) {
            $open = $script['tag']; $src = HtmlTagScanner::attribute($open, 'src');
            $selector = 'script:nth-of-type(' . (++$scriptIndex) . ')';
            // Template content is inert: a captured document never clones it, so
            // its scripts are not references the plan loads or must prove.
            if ($script['inert']) continue;
            // A static-site interpreter of the inert motion markers is replaced by
            // the view scripts of the blocks those markers lower to.
            if ($this->hasHtmlAttribute($open, 'data-blocks-engine-marker-runtime')) continue;
            // Capture replay interpreters are discarded at normalization (their
            // evidence lowers into blocks or the engine runtime), so they have no asset to load.
            if (CaptureReplayScripts::isReplayScript($open)) continue;
            $async = $this->hasHtmlAttribute($open, 'async'); $defer = $this->hasHtmlAttribute($open, 'defer'); $module = 'module' === strtolower(HtmlTagScanner::attribute($open, 'type'));
            $supersededBy = HtmlTagScanner::attribute($open, 'data-blocks-engine-superseded-by');
            $inlineBodyHash = hash('sha256', trim($script['content']));
            $inline = isset($inlineScripts[$selector]) ? $reference($inlineScripts[$selector]) : array('source_kind' => 'inline', 'body_hash' => $inlineBodyHash);
            if ( '' !== $supersededBy ) $inline = array_merge($inline, array('selector' => $selector, 'superseded_by' => $supersededBy, 'body_hash' => $inlineBodyHash));
            $scripts[] = array_merge(array('order' => count($scripts), 'placement' => $script['placement'], 'async' => $async, 'defer' => $defer, 'module' => $module, 'nomodule' => $this->hasHtmlAttribute($open, 'nomodule'), 'effective_loading' => $async ? 'async' : (($defer || $module) ? 'defer' : 'blocking')), $attributes($open, array('type', 'integrity', 'crossorigin', 'referrerpolicy', 'fetchpriority')), '' !== $src ? $reference($src) : $inline);
        }
        $titles = HtmlTagScanner::scan($html, 'title');
        $title = isset($titles[0]) ? trim(html_entity_decode(strip_tags($titles[0]['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : $this->titles->titleFromHtml($html, $sourcePath);
        $routeIdentity = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan::identity('page', $sourcePath, $sourcePath);
        $metadata = array('source_context' => array('source_path' => $sourcePath, 'kind' => 'html'), ...\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext::metadataFromHtml($html, $routeIdentity, $this->stylesheets->routeClasses[$routeIdentity] ?? null), 'title' => $title, 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => $meta, 'links' => $links, 'scripts' => $scripts);
        $metadata = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext::withRouteSets($metadata, $this->stylesheets->routeSets);
        if ( array() !== $projectedRootMarkers ) {
            $rootClasses = array_values(array_filter(SourceDom::tokens((string) ($metadata['root_attributes']['class'] ?? '')), static fn(string $class): bool => '' !== $class));
            $metadata['root_attributes']['class'] = implode(' ', array_unique(array_merge($rootClasses, $projectedRootMarkers)));
        }
        $comments = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WordPressComments::entities($html, $sourcePath);
        if (array() !== $comments) $metadata['comment_entities'] = $comments;
        return $metadata;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    public function compiledSiteTemplateParts(array $files): array
    {
        $parts = array();
        foreach ( $files as $file ) {
            $path = (string) ($file['path'] ?? '');
            if ( ! HtmlFragmentIncludes::isTemplatePartFile($file) ) {
                continue;
            }

            // Resolved component chrome is bound by ShellExtraction from each
            // page's actual block tree, not emitted again as an unbound part.
            if (!empty($file['metadata']['compilation']['included_component'])) continue;

            $slug = ArtifactPath::slug($path);
            $area = ShellLandmarkPolicy::templatePartArea($path, (string) ($file['role'] ?? ''));
            $tagName = ShellLandmarkPolicy::templatePartTagName($path, (string) ($file['role'] ?? ''));
            $parts[] = array_filter(
                array(
                    'source_path'  => $path,
                    'slug'         => $slug,
                    'title'        => ArtifactPath::title($path),
                    'area'         => $area,
                    'tag_name'     => $tagName,
                    'body_format'  => (string) ($file['kind'] ?? ''),
                    'block_markup' => $this->pages->htmlDocumentBlockMarkup((string) ($file['content'] ?? '')),
                    'document_metadata' => $this->fullDocumentMetadata((string) ($file['content'] ?? ''), $path, $files),
                    'runtime_islands' => array(),
                    'bytes'        => $file['bytes'] ?? 0,
                    'provenance'   => $file['provenance'] ?? array(),
                    'placement'    => 'aside' === $tagName
                        ? array('kind' => 'shared_shell', 'source_path' => $path, 'template_slugs' => array('index', 'page', 'front-page'))
                        : array('kind' => 'unbound'),
                ),
                static fn (mixed $value): bool => '' !== $value && array() !== $value
            );
        }

        return $parts;
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     * @return array<string, mixed>
     */
    private function compiledSiteVisualRepair(array $assets, array $files): array
    {
        $stylesheets = array_values(array_filter($assets, fn (array $asset): bool => $this->isVisualRepairStylesheet($asset)));
        $css = '';
        foreach ( $stylesheets as $asset ) {
            if ( isset($asset['content']) && is_string($asset['content']) ) {
                $css .= ('' === $css ? '' : "\n") . $asset['content'];
            }
        }
        $navigationCompatCss = implode("\n", array_column(array_filter($assets, static fn(array $asset): bool => 'wordpress-compat' === ($asset['source'] ?? '')), 'content'));
        if ( '' !== $navigationCompatCss ) {
            $css .= ('' === $css ? '' : "\n") . $navigationCompatCss;
        }

        return array_filter(
            array(
                'stylesheets' => array_values(array_map(
                    static fn (array $asset): array => array_filter(
                        array(
                            'path'      => $asset['path'] ?? '',
                            'role'      => $asset['role'] ?? '',
                            'intent'    => $asset['intent'] ?? '',
                            'mime_type' => $asset['mime_type'] ?? '',
                            'bytes'     => $asset['bytes'] ?? 0,
                        ),
                        static fn (mixed $value): bool => '' !== $value
                    ),
                    $stylesheets
                )),
                'css'         => $css,
                'compat_css'  => $navigationCompatCss,
            ),
            static fn (mixed $value): bool => '' !== $value && array() !== $value
        );
    }

    /**
     * @param array<string, mixed> $asset
     */
    private function isVisualRepairStylesheet(array $asset): bool
    {
        $path = (string) ($asset['path'] ?? '');
        $role = (string) ($asset['role'] ?? '');
        $intent = (string) ($asset['intent'] ?? '');
        return 'css' === ($asset['kind'] ?? '') && ('visual-repair' === $role || 'visual-repair' === $intent || preg_match('/(?:^|[-_\/])visual[-_]repair(?:[-_\/]|\.)/i', $path));
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     * @return array<int, array<string, mixed>>
     */
    private function compiledSiteAssets(array $assets): array
    {
        return array_values(array_map(
            static fn (array $asset): array => array_filter(
                array(
                    'source'           => $asset['source'] ?? '',
                    'path'             => $asset['path'] ?? '',
                    'target_path'      => $asset['target_path'] ?? $asset['path'] ?? '',
                    'kind'             => $asset['kind'] ?? '',
                    'role'             => $asset['role'] ?? '',
                    'stylesheet_placement' => $asset['stylesheet_placement'] ?? '',
                    'stylesheet_activation' => $asset['stylesheet_activation'] ?? null,
                    'stylesheet_source_path' => $asset['stylesheet_source_path'] ?? null,
                    'stylesheet_target' => 'css' === ($asset['kind'] ?? '') ? ($asset['stylesheet_target'] ?? 'both') : '',
                    'intent'           => $asset['intent'] ?? '',
                    'media_type'       => $asset['media_type'] ?? $asset['mime_type'] ?? '',
                    'media'            => $asset['media'] ?? '',
                    'source_media'     => $asset['source_media'] ?? null,
                    'mime_type'        => $asset['mime_type'] ?? '',
                    'bytes'            => $asset['bytes'] ?? 0,
                    'binary'           => $asset['binary'] ?? false,
                    'content_encoding' => $asset['content_encoding'] ?? $asset['encoding'] ?? '',
                    'content'          => $asset['content'] ?? null,
                    'content_base64'   => $asset['content_base64'] ?? null,
                    'payload_reference' => $asset['payload_reference'] ?? null,
                    'raw_sha256'       => $asset['raw_sha256'] ?? null,
                    'transport_sha256' => $asset['transport_sha256'] ?? null,
                    'hash'             => $asset['hash'] ?? $asset['provenance']['hash'] ?? '',
                    'source_hash'      => $asset['source_hash'] ?? '',
                    'source_bytes'     => 'css' === ($asset['kind'] ?? null) ? ($asset['source_bytes'] ?? null) : null,
                    'source_role'      => $asset['source_role'] ?? '',
                    'keep_source'      => $asset['keep_source'] ?? null,
                    'pipeline_sanitized' => $asset['pipeline_sanitized'] ?? null,
                    'placement'        => $asset['placement'] ?? '',
                    'type'             => $asset['type'] ?? '',
                    'defer'            => $asset['defer'] ?? false,
                    'async'            => $asset['async'] ?? false,
                    'source_path'      => $asset['source_path'] ?? '',
                    'selector'         => $asset['selector'] ?? '',
                    'references'       => $asset['references'] ?? array(),
                    'compilation'      => 'css' === ($asset['kind'] ?? null) ? ($asset['compilation'] ?? null) : null,
                    'stylesheet_link_position' => 'css' === ($asset['kind'] ?? null) && is_int($asset['stylesheet_link_position'] ?? null) ? $asset['stylesheet_link_position'] : null,
                    'inline_references' => $asset['inline_references'] ?? null,
                    'stylesheet_parent' => $asset['stylesheet_parent'] ?? null,
                    'stylesheet_inline_order' => $asset['stylesheet_inline_order'] ?? null,
                ),
                static fn (mixed $value, string $key): bool => (in_array($key, array('content', 'source_media', 'content_base64'), true) && is_string($value)) || (null !== $value && '' !== $value),
                ARRAY_FILTER_USE_BOTH
            ),
            $assets
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     * @return array<int, string>
     */
    private function assetReferencePaths(array $assets): array
    {
        return array_values(array_map(static fn (array $asset): string => (string) ($asset['path'] ?? ''), $assets));
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     * @return array<int, string>
     */
    private function assetPathsByIntentOrRole(array $assets, string $intent, string $role): array
    {
        return array_values(array_map(
            static fn (array $asset): string => (string) ($asset['path'] ?? ''),
            array_filter($assets, static fn (array $asset): bool => $intent === ($asset['intent'] ?? '') || $role === ($asset['role'] ?? ''))
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     * @return array<int, string>
     */
    private function assetPathsByRole(array $assets, string $role): array
    {
        return array_values(array_map(
            static fn (array $asset): string => (string) ($asset['path'] ?? ''),
            array_filter($assets, static fn (array $asset): bool => $role === ($asset['role'] ?? ''))
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $findings
     * @return array<int, array<string, mixed>>
     */
    public function withoutInternalFindingMarkers(array $findings): array
    {
        return array_map(static function (mixed $finding): mixed {
            if ( ! is_array($finding) ) return $finding;
            unset($finding['_collection_binding_declined'], $finding['_requires_card_product']);
            if ( is_array($finding['controls'] ?? null) ) {
                foreach ( $finding['controls'] as &$control ) {
                    if ( is_array($control) ) unset($control['_unresolved_description_candidates']);
                }
                unset($control);
            }
            return $finding;
        }, $findings);
    }

    /**
     * @param array<int, array<string, mixed>> $diagnostics
     * @return array<int, array<string, mixed>>
     */
    public function entryTransformDiagnostics(array $diagnostics, string $sourcePath = ''): array
    {
        $diagnostics = array_values(array_filter(
            $diagnostics,
            static fn (array $diagnostic): bool => 'html_to_blocks_core_slice' !== ($diagnostic['code'] ?? '')
        ));
        if ( '' !== $sourcePath ) foreach ( $diagnostics as &$diagnostic ) if ( !isset($diagnostic['source_path']) ) $diagnostic['source_path'] = $sourcePath;
        unset($diagnostic);
        return $diagnostics;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<string, int>
     */
    private function countBy(array $files, string $field): array
    {
        $counts = array();
        foreach ( $files as $file ) {
            $value = (string) ($file[$field] ?? '');
            if ( '' === $value ) {
                continue;
            }
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    /**
     * One warning per dropped page, in source-path order. This is the only place
     * the plan records the omitted set; a consumer reads the diagnostics whose
     * code is PAGE_OMITTED_DIAGNOSTIC_CODE.
     *
     * @param array<string,array{source_path:string,reason_code:string,message:string}> $omittedPages
     * @return array<int,array<string,mixed>>
     */
    public function omittedPageDiagnostics(array $omittedPages): array
    {
        ksort($omittedPages, SORT_STRING);
        $diagnostics = array();
        foreach ($omittedPages as $page) {
            $diagnostics[] = array(
                'code' => ArtifactCompiler::PAGE_OMITTED_DIAGNOSTIC_CODE,
                'severity' => 'warning',
                'message' => $page['message'],
                'source' => ArtifactCompiler::class,
                'unit' => 'page',
                'source_path' => $page['source_path'],
                'reason_code' => $page['reason_code'],
                'pattern_family' => 'site_plan_document',
                'repair_bucket' => 'restore_compiled_document_identity',
            );
        }
        return $diagnostics;
    }
}
