<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ChromeJournal\MemoryChromeJournalStore;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\ConversionReportProjection;
use Automattic\BlocksEngine\PhpTransformer\Contract\CoreHtmlFallbackEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityPolicy;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityReport;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\FormatBridge\FormatBridge;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\MotionSequenceBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LiveClockBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssStylesheetChunker;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\TransformOptions;
use Automattic\BlocksEngine\PhpTransformer\Support\DeterministicRowDeduplicator;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;

final class ArtifactCompiler
{
    use \Automattic\BlocksEngine\PhpTransformer\Support\CountsBlocks;

    use StagedTransport;

    public const MAX_PLAN_DIGEST_DEPTH = 512;

    /**
     * The shared sheet is downloaded once and cached across routes; page
     * copies cost a separate download per page. Allow the greater of this
     * factor times the largest copy, one tenth of total copy bytes, and the
     * floor below. Measure scoped variants and split-rule overhead before
     * compaction; exceeding the bound falls back to page copies.
     */
    public const ROUTE_SCOPE_BYTES_FACTOR = 3;

    /** Cached shared overhead may replace up to 10% of total per-page copy download bytes. */
    public const ROUTE_SCOPE_COPY_TOTAL_DIVISOR = 10;

    /** Route-scoping overhead always allowed, e.g. for routes that only drop rules (their copy is empty). */
    public const ROUTE_SCOPE_BYTES_FLOOR = 8192;

    public const INPUT_SCHEMA = 'blocks-engine/php-transformer/site-artifact/v1';
    // Plans are a published v1 transport contract. Receipts are additive: v2
    // carries terminal reductions while v1 receipts remain composable.
    public const SHARED_PLAN_SCHEMA = 'blocks-engine/php-transformer/staged-shared-plan/v1';
    public const PAGE_PLAN_SCHEMA = 'blocks-engine/php-transformer/staged-page-plan/v1';
    public const COMPACT_RECEIPT_SCHEMA = 'blocks-engine/php-transformer/compiled-page-receipt/v3';
    /** Diagnostic recorded for each non-entrypoint page dropped by a page-scoped compile limit. */
    public const PAGE_OMITTED_DIAGNOSTIC_CODE = 'page_compile_omitted';
    public const PAGE_OMITTED_REASON_CODE = 'page_compile_representability_limit';

    private readonly RuntimeScriptEvidenceAnalyzer $runtimeScriptEvidenceAnalyzer;

    /** Collects the selectors runtime scripts depend on. */
    private readonly RuntimeScriptSelectors $runtimeSelectors;

    /** Promotes conversion findings into runtime declarations. */
    private readonly RuntimeDeclarationPromotion $runtimeDeclarationPromotion;

    private readonly ArtifactAssets $assets;
    private readonly ArtifactPageCompiler $pages;
    private readonly ArtifactReports $reports;
    private readonly ArtifactStylesheets $stylesheets;

    public function cssTokenizationCounts(): array
    {
        return $this->pages->cssRuleTrees->tokenizations();
    }

    /**
     * @param null|\Closure(string,string):void $beforeDocumentTransform Called with the source path and source scope
     *        immediately before a page document is converted. A throw is treated exactly like a throw from the
     *        converter itself, so a consumer can prove its handling of per-page compile failures.
     */
    public function __construct(
        bool $cacheHtmlAnalysis = true,
        int $stylesheetSelectorBudget = CssStylesheetChunker::MAX_SELECTOR_RECORDS,
        private readonly ?\Closure $beforeDocumentTransform = null
    )
    {
        $this->runtimeScriptEvidenceAnalyzer = new RuntimeScriptEvidenceAnalyzer();
        $fileIndex = new ArtifactFileIndex();
        $this->runtimeSelectors = new RuntimeScriptSelectors($this->runtimeScriptEvidenceAnalyzer, $fileIndex);
        $this->runtimeDeclarationPromotion = new RuntimeDeclarationPromotion();
        $this->stylesheets = new ArtifactStylesheets($fileIndex, $stylesheetSelectorBudget);
        $this->assets = new ArtifactAssets($fileIndex, $this->runtimeScriptEvidenceAnalyzer, $this->stylesheets);
        $this->pages = new ArtifactPageCompiler($fileIndex, $this->runtimeSelectors, $this->assets, $this->stylesheets, $cacheHtmlAnalysis, $beforeDocumentTransform);
        $this->reports = new ArtifactReports($this->pages, $this->stylesheets, new DocumentTitles());
    }

    /** @return array<string, int> */
    public function htmlAnalysisCacheMetrics(): array
    {
        $cache = $this->pages->htmlTransformerAnalysisCache;
        if ( ! $cache instanceof HtmlTransformerAnalysisCache ) {
            return array();
        }

        return array(
            'style_builds' => $cache->styleBuilds,
            'style_hits' => $cache->styleHits,
            'style_evictions' => $cache->styleEvictions,
            'style_bytes' => $cache->styleBytes,
            'style_evicted_bytes' => $cache->styleEvictedBytes,
            'author_builds' => $cache->authorSelectorBuilds,
            'author_hits' => $cache->authorSelectorHits,
            'author_evictions' => $cache->authorSelectorEvictions,
            'author_bytes' => $cache->authorSelectorBytes,
            'author_evicted_bytes' => $cache->authorSelectorEvictedBytes,
            'author_class_token_builds' => $cache->authorSelectorClassTokenBuilds,
            'author_class_token_hits' => $cache->authorSelectorClassTokenHits,
            'author_attribute_reads' => $cache->authorSelectorAttributeReads,
            'author_match_result_builds' => $cache->authorSelectorMatchResultBuilds,
            'author_match_result_hits' => $cache->authorSelectorMatchResultHits,
            'author_style_rule_builds' => $cache->authorStyleRuleBuilds,
            // Selector matching dominates per-page work, so its executions,
            // evictions and peak occupancy are reported rather than left to a
            // reader who would otherwise infer cost from the build counts above.
            'source_selector_match_executions' => $cache->sourceSelectorMatchExecutions,
            'source_selector_match_hits' => $cache->sourceSelectorMatchHits,
            'source_selector_match_misses' => $cache->sourceSelectorMatchMisses,
            'source_selector_match_evictions' => $cache->sourceSelectorMatchEvictions,
            'source_selector_match_peak_entries' => $cache->sourceSelectorMatchPeakEntries,
            'source_selector_class_token_builds' => $cache->sourceSelectorClassTokenBuilds,
            'source_selector_class_token_hits' => $cache->sourceSelectorClassTokenHits,
            'source_selector_attribute_reads' => $cache->sourceSelectorAttributeReads,
            // `rules_skipped` counts rules the candidate index excluded, so a
            // large value is the index working, not work being wasted.
            'source_style_candidate_rule_checks' => $cache->sourceStyleCandidateRuleChecks,
            'source_style_candidate_rules_skipped' => $cache->sourceStyleCandidateRulesSkipped,
            'source_style_candidate_rule_hits' => $cache->sourceStyleCandidateRuleHits,
            'source_style_candidate_rule_misses' => $cache->sourceStyleCandidateRuleMisses,
            'source_style_candidate_rule_evictions' => $cache->sourceStyleCandidateRuleEvictions,
            'source_style_candidate_rule_peak_entries' => $cache->sourceStyleCandidateRulePeakEntries,
            'source_style_candidate_rule_peak_retained' => $cache->sourceStyleCandidateRulePeakRetained,
            'source_structural_declaration_builds' => $cache->sourceStructuralDeclarationBuilds,
            'source_structural_declaration_hits' => $cache->sourceStructuralDeclarationHits,
            'stylesheet_asset_discoveries' => $this->stylesheets->stylesheetAssetDiscoveryCount,
        );
    }

    /**
     * Resolve the runtime selector context used when a caller converts one
     * source document or landmark separately from full artifact compilation.
     *
     * @param array<int|string, mixed> $files
     * @return array<string, mixed>
     */
    public function runtimeContextForSource(string $html, string $sourcePath, array $files): array
    {
        return $this->pages->cssRuleTrees->run(fn () => $this->runtimeContextForSourceWithCssRuleTrees($html, $sourcePath, $files));
    }

    private function runtimeContextForSourceWithCssRuleTrees(string $html, string $sourcePath, array $files): array
    {
        $normalized = ( new ArtifactNormalizer() )->normalize(array(
            'entrypoint' => $sourcePath,
            'files'      => $files,
        ));
        $this->assets->indexFiles($normalized['files']);
        $runtimeDomSelectors = $this->runtimeSelectors->runtimeDomSelectors($html, $sourcePath, $normalized['files']);

        return array(
            'runtime_script_metadata'  => $this->assets->runtimeScriptMetadataForSource($html, $sourcePath, $normalized['files']),
            'runtime_dom_selectors'    => $runtimeDomSelectors,
            'runtime_behavioral_selectors' => $runtimeDomSelectors,
            'runtime_motion_names'     => $this->runtimeSelectors->runtimeMotionNames($html, $sourcePath, $normalized['files']),
            'runtime_custom_properties' => $this->runtimeSelectors->runtimeCustomProperties($html, $sourcePath, $normalized['files']),
            'runtime_canvas_selectors' => $this->runtimeSelectors->runtimeCanvasSelectors($html, $sourcePath, $normalized['files']),
        );
    }

    /**
     * @param array<string, mixed> $artifact
     * @param array<string, mixed> $options `script_hooks` is script text for the entry document or a map keyed by source path. Staged callers put the same field on the artifact.
     */
    public function compile(array $artifact, array $options = array()): TransformerResult
    {
        if (isset($options['script_hooks'])) $artifact['script_hooks'] = $options['script_hooks'];
        return $this->pages->cssRuleTrees->run(fn () => $this->compileWithCssRuleTrees($artifact));
    }

    private function compileWithCssRuleTrees(array $artifact): TransformerResult
    {
        $this->pages->htmlDocumentTransformCount = 0;
        return $this->compileArtifact(ArtifactInput::composeInputArtifact($artifact));
    }

    /**
     * Assemble a normalized artifact into its terminal result. Kept separate
     * from the public inline entry point so staged composition cannot recurse
     * through whole-artifact compilation.
     *
     * @param array<string, mixed> $artifact
     */
    private function compileArtifact(array $artifact): TransformerResult
    {
        $this->reports->resetForArtifact();
        $this->stylesheets->resetForArtifact();
        $this->pages->resetForArtifact();
        $normalized = (new ArtifactNormalizer())->normalize($artifact);
        $normalized['source_css_bytes'] = $artifact['_captured_source_css_bytes'] ?? ArtifactInput::sourceCssBytes($normalized['files']);
        $this->pages->layoutGeometryProof = ArrayField::array($normalized, 'layout_geometry_proof');
        $projection = (new CaptureProjection())->project($normalized['files'], RouteLinks::sourceUrl(array($artifact['provenance'] ?? null)));
        $normalized['files'] = $projection['files'];
        $this->pages->repeatedSubtrees = RepeatedSubtrees::selectors($normalized['files']);
        $this->pages->sharedPageFrame = ArtifactPageCompiler::sharedPageFrame($normalized['files']);
        $this->pages->chromeJournals = new MemoryChromeJournalStore();
        return $this->finalizeArtifact($artifact, array(
            'normalized' => $normalized,
            'inline_compilation' => true,
            'captured_dialogs' => $projection['captured_dialogs'],
        ));
    }

    /**
     * Finalize collected facts into the canonical transformer envelope. Receipt
     * composition enters here only after all page payload access and content
     * work is done. WordPress site-plan production is derived afterward.
     *
     * @param array<string,mixed> $artifact
     * @param array<string,mixed> $reduction
     */
    private function finalizeArtifact(array $artifact, array $reduction, ?\Automattic\BlocksEngine\PhpTransformer\Support\StepTimer $timer = null): TransformerResult
    {
        $timer ??= new \Automattic\BlocksEngine\PhpTransformer\Support\StepTimer('compose.artifact_assembly');
        $startedAt = hrtime(true);
        $inline = !empty($reduction['inline_compilation']);
        [$envelope, $runtimeParity] = $this->assembleArtifact($artifact, $reduction, $timer, $startedAt);
        // Assembly owns projected source documents, selector evidence and other
        // scratch data. None of those locals belong on top of site-plan composition.
        return $timer->result((new WordPressSitePlanComposer())->compose(
            $envelope,
            array(
                // Process counters are not part of the canonical reports.
                'html_document_transform_count' => $this->pages->htmlDocumentTransformCount,
                'normalization_count' => $inline ? 1 : 0,
                'analysis_count' => $inline ? 1 : 0,
                'terminal_reduction_count' => 1,
            ),
            $startedAt,
            $runtimeParity,
            $timer
        ));
    }

    /** @return array{TransformerResult, \Closure(): array} */
    private function assembleArtifact(array $artifact, array $reduction, \Automattic\BlocksEngine\PhpTransformer\Support\StepTimer $timer, int $startedAt): array
    {
        $timer->start('compose.artifact_assembly');
        $this->pages->destinationBlockSupports = TransformOptions::destinationBlockSupports($artifact);
        $this->pages->sourceUrl = RouteLinks::sourceUrl(array($artifact['provenance'] ?? null));
        $normalized = $reduction['normalized'];
        $routeIdentities = array();
        foreach ($normalized['files'] as $file) {
            if ('html' !== ($file['kind'] ?? '')) continue;
            $source = (string) $file['path'];
            $routeIdentities[] = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan::identity('page', $source, $source);
        }
        $this->stylesheets->routeClasses = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext::routeClasses($routeIdentities);
        $this->stylesheets->routeSets = array();
        $capturedDialogs = is_array($reduction['captured_dialogs'] ?? null) ? $reduction['captured_dialogs'] : array('diagnostics' => array(), 'projected_count' => 0);
        $entry = ArtifactInput::entryFile($normalized['files'], $normalized['entrypoints']);
        $documents = is_array($reduction['source_documents'] ?? null) ? $reduction['source_documents'] : SourceDocuments::compile($normalized, $this->pages->destinationBlockSupports);
        $diagnostics = array_merge($this->reports->operatorFacingNormalizationDiagnostics($normalized['diagnostics']), $capturedDialogs['diagnostics'], $documents['diagnostics'], $this->assets->svgAssetDiagnostics($normalized['files']));

        if ( null === $entry && array() === $documents['documents'] ) {
            $diagnostics[] = ArtifactDiagnostics::make('missing_entry_html', 'error', 'No HTML entry file was available to compile.');
        }

        $entryPath = is_array($entry) ? (string) $entry['path'] : '';
        $this->assets->generatedAssetRoot = '.' === dirname($entryPath) ? '' : trim(dirname($entryPath), '/');
        $html = is_array($entry) ? (string) $entry['content'] : '';
        $components = is_array($reduction['components'] ?? null) ? $reduction['components'] : ComponentDetection::detect($normalized['files'], $entryPath, $documents['components']);
        $blockTypes = is_array($reduction['block_types'] ?? null) ? $reduction['block_types'] : BlockTypes::detect($normalized['files'], $diagnostics);
        $companionPluginPayloadBuilder = new CompanionPluginPayload();
        $normalized['files'] = LinkedStylesheets::withDocumentMedia($normalized['files']);
        $normalized['files'] = LinkedStylesheets::separateUnlinked($normalized['files'], $normalized['runtime_declarations']);
        $this->assets->indexFiles($normalized['files']);
        $entryBlocks = is_array($reduction['entry_blocks'] ?? null) ? $reduction['entry_blocks'] : $this->pages->compileEntryBlocks($html, $entryPath, $normalized['files'], $companionPluginPayloadBuilder->blockNamespace($artifact), $normalized['runtime_declarations']);
        // Staged receipts carry the pages their workers omitted; whole compilation
        // discovers them here. Both reach the same page-omitted accounting below.
        $omittedPages = ArrayField::array($reduction, 'omitted_pages');
        $compiledHtmlDocuments = is_array($reduction['compiled_documents'] ?? null) ? $reduction['compiled_documents'] : $this->pages->compileHtmlSourceDocuments($normalized['files'], $entryPath, $companionPluginPayloadBuilder->blockNamespace($artifact), $normalized['runtime_declarations'], $omittedPages);
        $inlineShellCompilation = is_array($reduction['inline_shell_compilation'] ?? null)
            ? $reduction['inline_shell_compilation']
            : $this->pages->compileSharedInlineShells($normalized['files'], $entryPath, $companionPluginPayloadBuilder->blockNamespace($artifact));
        if (array() !== $omittedPages) {
            $normalized['files'] = FileOwnership::withoutOmittedPages($normalized['files'], array_keys($omittedPages));
            $inlineShellCompilation = $this->pages->withoutOmittedInlineShellSources($inlineShellCompilation, array_keys($omittedPages));
            $this->assets->indexFiles($normalized['files']);
        }
        $authorStylesheetProjections = array_merge(
            $entryBlocks['author_stylesheet_projections'],
            $inlineShellCompilation['author_stylesheet_projections'] ?? array()
        );
        $runtimeScriptProjections = array_merge(
            $entryBlocks['runtime_script_projections'],
            $inlineShellCompilation['runtime_script_projections'] ?? array()
        );
        $allDiagnostics = $this->reports->entryTransformDiagnostics($entryBlocks['diagnostics'], $entryPath);
        $allFallbacks = $entryBlocks['fallbacks'];
        foreach (ArtifactReports::capturedDialogLossFallbacks($capturedDialogs['diagnostics']) as $fallback) $allFallbacks[] = $fallback;
        foreach (array_merge(CaptureReceiptReport::diagnostics($normalized['files']), CaptureReceiptReport::normalizationDiagnostics($normalized['diagnostics'])) as $receiptDiagnostic) {
            if (!in_array($receiptDiagnostic, $diagnostics, true)) $diagnostics[] = $receiptDiagnostic;
            foreach (ArtifactReports::receiptLossFallbacks($receiptDiagnostic, $normalized['files']) as $fallback) $allFallbacks[] = $fallback;
        }
        $allGeneratedBlocks = array_merge($entryBlocks['generated_blocks'], $inlineShellCompilation['generated_blocks'] ?? array());
        $allGutenbergGaps = $entryBlocks['gutenberg_gaps'];
        $coreHtmlFallbackEvidence = array($entryBlocks['core_html_fallback_evidence']);
        // A projection belongs to the page that produced it. Template surfaces
        // render across many posts, so their projections stay site-wide.
        $filesByPath = array_column($normalized['files'], null, 'path');
        $ownedBy = function (array $projections, string $sourcePath) use ($filesByPath): array {
            $file = $filesByPath[$sourcePath] ?? array( 'path' => $sourcePath, 'kind' => 'html' );
            $ownership = FileOwnership::of($file);
            $owner = 'page' === $ownership['scope'] && ! isset($file['metadata']['template_surface']) ? $ownership['id'] : '';
            return array_map(static fn (array $projection): array => $projection + array( 'owner' => $owner ), $projections);
        };
        $authorStylesheetProjections = array_merge(
            $ownedBy($entryBlocks['author_stylesheet_projections'], $entryPath),
            $inlineShellCompilation['author_stylesheet_projections'] ?? array()
        );
        foreach ( $compiledHtmlDocuments as $sourcePath => $compiledHtmlDocument ) {
            $authorStylesheetProjections = array_merge($authorStylesheetProjections, $ownedBy($compiledHtmlDocument['author_stylesheet_projections'] ?? array(), (string) $sourcePath));
            $runtimeScriptProjections = array_merge($runtimeScriptProjections, $compiledHtmlDocument['runtime_script_projections'] ?? array());
            $allDiagnostics = array_merge($allDiagnostics, $this->reports->entryTransformDiagnostics($compiledHtmlDocument['diagnostics'] ?? array(), (string) $sourcePath));
            $allFallbacks = array_merge($allFallbacks, $compiledHtmlDocument['fallbacks'] ?? array());
            $allGeneratedBlocks = array_merge($allGeneratedBlocks, $compiledHtmlDocument['generated_blocks'] ?? array());
            $allGutenbergGaps = array_merge($allGutenbergGaps, $compiledHtmlDocument['gutenberg_gaps'] ?? array());
            $coreHtmlFallbackEvidence[] = $compiledHtmlDocument['core_html_fallback_evidence'] ?? array();
        }
        $allGutenbergGaps = DeterministicRowDeduplicator::dedupe($allGutenbergGaps);
        $runtimeDeclarationDiagnostics = array();
        $runtimeEntityRecords = array();
        $normalized['runtime_declarations'] = $this->runtimeDeclarationPromotion->cartLinkRuntimeDeclarations($normalized['runtime_declarations'], $allDiagnostics, $entryPath);
        $normalized['runtime_declarations'] = $this->runtimeDeclarationPromotion->runtimeDeclarationsFromFallbacks($normalized['runtime_declarations'], $allFallbacks, $entryPath, $normalized['files'], fn (): bool => $this->pages->sourceHasPurchaseAffordance($normalized['files']), $runtimeDeclarationDiagnostics, $runtimeEntityRecords, fn (string $html, string $source): array => $this->stylesheets->authorStylesheetAssetsWithImports($this->stylesheets->stylesheetAssetsForSource($html, $source, $normalized['files']), $normalized['files']), $allFallbacks, $this->pages->sourceUrl);
        $normalized['runtime_declarations'] = $this->runtimeDeclarationPromotion->withoutCartLinksInsideCartScopes($normalized['runtime_declarations'], $runtimeEntityRecords, $runtimeDeclarationDiagnostics);
        // Internal fallback markers are consumed above and never part of the
        // published contract. Ambiguous description candidates were used to
        // build the unrepresented-text diagnostic; remove them from findings
        // too, keeping their controls identical to the declared form entity.
        $allFallbacks = $this->reports->withoutInternalFindingMarkers($allFallbacks);
        $allDiagnostics = $this->reports->withoutInternalFindingMarkers($allDiagnostics);
        $pageMarkup = array();
        $pageMarkup[(string) ($ownedBy(array(array()), $entryPath)[0]['owner'] ?? '')] = $entryBlocks['serialized_blocks'];
        foreach ($compiledHtmlDocuments as $sourcePath => $document) {
            $pageMarkup[(string) ($ownedBy(array(array()), (string) $sourcePath)[0]['owner'] ?? '')] = $document['serialized_blocks'];
        }
        // These are the template-part candidates consumed by compiledSiteReport
        // and WordPressSitePlan's shell extraction. serialized_blocks alone omits
        // extracted chrome. Use a conservative union of all candidate parts.
        $sharedMarkup = '';
        $parts = array_merge($this->reports->compiledSiteTemplateParts($normalized['files']), $entryBlocks['shell_artifacts'], $inlineShellCompilation['artifacts']);
        foreach ($compiledHtmlDocuments as $document) $parts = array_merge($parts, $document['shell_artifacts'] ?? array());
        // Pages sharing chrome each carry an identical copy of the same part;
        // one copy is the same selector evidence.
        foreach (array_unique(array_map(static fn (array $part): string => (string) ($part['block_markup'] ?? ''), $parts)) as $partMarkup) $sharedMarkup .= "\n" . $partMarkup;
        // Every route may render these parts, so they are evidence for each of
        // them. They stay one text beside the pages' own: a copy per route
        // grows with routes times parts.
        $markupEvidence = array_values($pageMarkup);
        $markupEvidence[0] .= "\n" . $sharedMarkup;
        // Keep source bytes intact through compilation: provenance, orphan
        // assets and cross-route factoring all depend on the authored inventory.
        // Only prune the published projections after that factoring is complete.
        $authoredFiles = $normalized['files'];
        $normalized['files'] = $this->stylesheets->applyAuthorStylesheetProjections($normalized['files'], $authorStylesheetProjections, $entryBlocks['author_stylesheet_projections'], (string) ($ownedBy(array(array()), $entryPath)[0]['owner'] ?? ''), $pageMarkup, $allDiagnostics, $sharedMarkup, $timer);
        $normalized['files'] = $this->stylesheets->withoutUnreachableSelectors($normalized['files']);
        $normalized['files'] = $this->stylesheets->projectNavigationStylesheets($normalized['files']);
        $wordpressCompatAssets = $this->stylesheets->wordpressCompatAssetsForDocuments($normalized['files'], $authoredFiles, $diagnostics);
        $normalized['files'] = $this->stylesheets->chunkProjectedStylesheets($normalized['files']);
        foreach ($normalized['files'] as $file) {
            if ($entryPath === ($file['path'] ?? null) && is_string($file['content'] ?? null)) {
                $html = $file['content'];
                break;
            }
        }
        $this->assets->indexFiles($normalized['files']);
        $normalized['files'] = RuntimeScriptRewrites::applyToFiles($normalized['files'], $runtimeScriptProjections);
        $runtimeIslandPackage = RuntimeScriptRewrites::applyToPackage(
            ( new RuntimeIslandPackageBuilder() )->fromRuntimeIslands($entryBlocks['runtime_islands'], $normalized['files'], $entryPath),
            $runtimeScriptProjections
        );
        $referenceReports = $this->assets->referenceReports($normalized['files'], $entryPath);
        $manifestAssets = $this->assets->assetManifest($normalized['files'], $entryPath, $referenceReports['asset_references'], $html);
        $entryOwnership = is_array($entry) ? FileOwnership::of($entry) : array('scope' => 'page', 'id' => $entryPath);
        $generatedAssets = $this->assets->generatedAssetsForDocuments($entryBlocks['assets'], $entryOwnership, $compiledHtmlDocuments, $normalized['files'], $inlineShellCompilation['assets']);
        $rootInlineAsset = $this->stylesheets->documentInlineStyleAsset($normalized['files'], $authoredFiles);
        if (null !== $rootInlineAsset) $generatedAssets[] = $rootInlineAsset;
        $presentationalHintAsset = $this->stylesheets->documentPresentationalHintAsset($normalized['files']);
        if (null !== $presentationalHintAsset) $generatedAssets[] = $presentationalHintAsset;
        $projectedAdminBarAsset = $this->stylesheets->projectedViewportChromeAsset($normalized['files'], $markupEvidence);
        if (null !== $projectedAdminBarAsset) {
            $generatedAssets[] = $projectedAdminBarAsset;
        }
        $assets = ArtifactAssets::orderedAssets($generatedAssets, $manifestAssets, $wordpressCompatAssets);
        $assets = $this->assets->pruneAbsentSupportSubjects($assets, $authoredFiles, implode("\n", $markupEvidence));
        $assets = $this->assets->deduplicateVisualAssets($assets);
        $assets = $this->assets->coalesceStylesheetAssets($assets);
        // Both pruners read the same consumer evidence; build it once.
        // Staged transport compiles one route at a time; use the whole site's
        // evidence so a definition consumed on another route survives.
        $consumerEvidence = array_merge($this->stylesheets->selectorEvidence($authoredFiles), $markupEvidence);
        $definitionPruner = new \Automattic\BlocksEngine\PhpTransformer\Css\UnusedDefinitionPruner(
            array_values(array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($assets, static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')))),
            $consumerEvidence
        );
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? '') || !is_string($asset['content'] ?? null)) continue;
            $content = $definitionPruner->prune($asset['content']);
            if ($content !== $asset['content']) $asset = ArtifactNormalizer::withTextPayload($asset, $content);
        }
        unset($asset, $definitionPruner);
        $propertyPruner = new \Automattic\BlocksEngine\PhpTransformer\Css\UnusedCustomPropertyPruner(
            array_values(array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($assets, static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')))),
            $consumerEvidence
        );
        unset($consumerEvidence);
        // The last reader is done; release the per-file evidence as well.
        $this->stylesheets->resetSiteSelectorPruner();
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? '') || !is_string($asset['content'] ?? null)) continue;
            $content = $propertyPruner->prune($asset['content']);
            // Projection can give several author rules one long selector
            // list; ship that list once. Engine stylesheets are named by their
            // content and are reconciled with later page copies by it.
            // Build annotations and formatting are not runtime CSS, yet every
            // published byte counts towards the theme's weight; keep /*!
            // license banners and literal strings. Repeated declaration
            // blocks are folded by the site plan once preset bindings, which
            // can tell such rules apart, have been applied.
            if ('files' === ($asset['source'] ?? null)) {
                $content = \Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner::withoutComments($content, true);
                $content = (new CssStylesheetTransformer())->mergeRepeatedSelectorRules($content);
                $content = \Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner::withoutRedundantWhitespace($content);
            }
            if ($content !== $asset['content']) $asset = ArtifactNormalizer::withTextPayload($asset, $content);
        }
        unset($asset, $propertyPruner);
        $diagnostics = ArtifactDiagnostics::dedupe(array_merge($diagnostics, $allDiagnostics, $runtimeDeclarationDiagnostics, $this->reports->omittedPageDiagnostics($omittedPages)));
        $serializedBlocks = $entryBlocks['serialized_blocks'];
        if ( '' === $serializedBlocks && ! empty($documents['documents'][0]['block_markup']) ) {
            $serializedBlocks = (string) $documents['documents'][0]['block_markup'];
        }
        $fallbackEvidence = CoreHtmlFallbackEvidence::merge($coreHtmlFallbackEvidence);
        $sourceReports = array(
            'core_html_fallback_evidence' => $fallbackEvidence,
            'reusable_components' => $this->reports->reusableComponentEvidence($entryPath, $entryBlocks['reusable_components'], $compiledHtmlDocuments, $generatedAssets),
            'layout_geometry_proof' => array_merge($entryBlocks['layout_geometry_proof'] ?? array(), ...array_values(array_map(static fn(array $document): array => $document['layout_geometry_proof'] ?? array(), $compiledHtmlDocuments))),
            'artifact' => $this->reports->artifactInputReport($artifact, $normalized, $entryPath, $html, $referenceReports),
        );
        $sourceReports += ArtifactReports::capturedInteractionReports($capturedDialogs);
        // Companion save functions may reconstruct hooks from attributes.
        // Carry their declared vocabulary through the existing runtime contract.
        foreach (array_column($allGeneratedBlocks, null, 'name') as $generated) {
            if (empty($generated['runtime_class_names'])) continue;
            $normalized['runtime_declarations'][] = array(
                'kind' => 'class_contract',
                'type' => (string) $generated['name'],
                'source_path' => $entryPath,
                'payload' => array('schema' => 'blocks-engine/runtime-class-contract/v1', 'classes' => $generated['runtime_class_names']),
            );
        }
        $normalized['runtime_declarations'] = RuntimeDeclarations::normalizeList($normalized['runtime_declarations']);
        $compiledSite = $this->reports->compiledSiteReport($normalized, $entryPath, $documents['documents'], $assets, $blockTypes, $serializedBlocks, $entryBlocks['shell_artifacts'], $compiledHtmlDocuments, $inlineShellCompilation['artifacts'], ArrayField::array($entryBlocks, 'document_root_markers'), ArrayField::array($entryBlocks, 'design_usage'), $authoredFiles);
        $hookEvidence = array();
        foreach (array($entryPath => $entryBlocks) + $compiledHtmlDocuments as $path => $document) {
            if (isset($document['script_hook_evidence'])) $hookEvidence[$path] = $document['script_hook_evidence'];
        }
        if (array() !== $hookEvidence) $compiledSite['script_hook_evidence'] = $hookEvidence;
        $compiledSite['source_css_bytes'] = $normalized['source_css_bytes'];
        $compiledSite['runtime_entity_records'] = $runtimeEntityRecords;
        // The theme's class namespace: the site plan publishes engine classes in it.
        $classNamespace = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher::namespaceSlug($artifact['class_namespace'] ?? null);
        if (null !== $classNamespace) $compiledSite['class_namespace'] = $classNamespace;
        $sourceReports['compiled_site'] = $compiledSite;
        $identityFailures = DocumentIdentity::compiledSiteFailures($compiledSite);
        foreach ( DocumentIdentity::diagnostics($identityFailures) as $identityDiagnostic ) {
            $diagnostics[] = array_merge($identityDiagnostic, array('source' => self::class));
        }
        $fileMetadata = array_column($normalized['files'], null, 'path');
        $editabilityDocuments = $this->reports->editabilityDocuments($entryPath, $entryBlocks, $compiledHtmlDocuments, $fileMetadata);
        $editabilityReport = (new EditabilityReport())->fromDocuments($editabilityDocuments);
        $editabilityPolicy = (new EditabilityPolicy())->evaluate($editabilityReport, $entryPath);
        $sourceReports['editability_report'] = $editabilityReport;
        $sourceReports['editability_policy'] = $editabilityPolicy;
        foreach (ArtifactReports::editabilityPolicyDiagnostics($editabilityPolicy) as $policyDiagnostic) $diagnostics[] = $policyDiagnostic;
        $responsiveCounterpartReports = array();
        foreach (array_merge(array($entryPath => $entryBlocks), $compiledHtmlDocuments) as $reportSourcePath => $compiledDocument) {
            if (is_array($compiledDocument['responsive_counterpart_contracts'] ?? null) && array() !== $compiledDocument['responsive_counterpart_contracts']) {
                $responsiveCounterpartReports[(string) $reportSourcePath] = $compiledDocument['responsive_counterpart_contracts'];
            }
        }
        if (array() !== $responsiveCounterpartReports) {
            $sourceReports['responsive_counterpart_contracts'] = $this->reports->mergeResponsiveCounterpartContracts($responsiveCounterpartReports);
            $declaredCount = (int) ($sourceReports['responsive_counterpart_contracts']['metrics']['declared_count'] ?? 0);
            if (0 < $declaredCount) {
                $diagnostics[] = ArtifactDiagnostics::make('responsive_counterparts_declared', 'info', sprintf('Declared %d responsive counterpart pair(s) from stable source provenance.', $declaredCount), array(
                    'schema' => \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ResponsiveCorrespondence::SCHEMA,
                    'declared_count' => $declaredCount,
                ));
            }
        }
        if ( array() !== $allGutenbergGaps ) {
            $sourceReports['gutenberg_gaps'] = $allGutenbergGaps;
        }
        $editorScripts = ArtifactReports::responsiveEditorScripts($sourceReports['responsive_counterpart_contracts']['editor_module'] ?? null);
        if ($this->reports->hasUnreproducedSourceMotion($normalized['files'])) {
            $namespace = $companionPluginPayloadBuilder->blockNamespace($artifact);
            if ('' !== $namespace) {
                $allGeneratedBlocks[] = (new MotionSequenceBlockGenerator())->definition($namespace . '/' . MotionSequenceBlockGenerator::LOCAL_NAME);
                $allGeneratedBlocks[] = (new LiveClockBlockGenerator())->definition($namespace . '/' . LiveClockBlockGenerator::LOCAL_NAME);
            }
        }
        $themeOwnedRequiredScripts = RuntimeIslandPackageBuilder::themeOwnedRequiredScriptOccurrences($runtimeIslandPackage, $compiledSite['pages'] ?? array());
        $companionPluginPayload = $companionPluginPayloadBuilder->fromBlockTypes($blockTypes, $normalized['files'], $artifact, $allGeneratedBlocks, $runtimeIslandPackage, $editorScripts, $themeOwnedRequiredScripts);
        if ( array() !== $companionPluginPayload ) {
            $sourceReports['companion_plugin_payload'] = $companionPluginPayload;
        }
        if ( array() !== $entryBlocks['superseded_selectors'] ) {
            $sourceReports['superseded_selectors'] = $entryBlocks['superseded_selectors'];
        }
        if ( array() !== $entryBlocks['runtime_islands'] ) {
            $sourceReports['runtime_islands'] = $entryBlocks['runtime_islands'];
            if ( array() !== $runtimeIslandPackage ) {
                $sourceReports['runtime_island_package'] = $runtimeIslandPackage;
            }
        }
        $provenance = $this->reports->sourceProvenance($artifact, $normalized['source_hash']);
        $metrics = array(
            'input_bytes'           => $normalized['bytes'],
            'block_count'           => $this->countBlocks($entryBlocks['blocks']),
            'fallback_count'        => \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackDiagnostic::countableFallbackCount($allFallbacks),
            'diagnostic_count'      => count($diagnostics),
            'transform_duration_ms' => (hrtime(true) - $startedAt) / 1e6,
            'output_bytes'          => strlen($serializedBlocks),
        );
        $sourceReports['conversion_report'] = ConversionReportProjection::fromResultParts('artifact', $entryBlocks['blocks'], $allFallbacks, $sourceReports, $assets, $provenance, $metrics);

        return array(
            new TransformerResult(
                status: ArtifactDiagnostics::status($diagnostics),
                components: $components,
                blockTypes: $blockTypes,
                sourceReports: $sourceReports,
                blocks: $entryBlocks['blocks'],
                serializedBlocks: $serializedBlocks,
                documents: $documents['documents'],
                assets: $assets,
                diagnostics: $diagnostics,
                fallbacks: $allFallbacks,
                provenance: $provenance,
                metrics: $metrics
            ),
            $this->runtimeParity($normalized['files'], $html, $serializedBlocks, $entryPath, $entryBlocks['runtime_islands'], $referenceReports['asset_references'], $entryBlocks['interaction_candidates'], $entryBlocks['superseded_selectors'], $allGeneratedBlocks)
        );
    }

    /** Capture only the evidence the deferred parity report actually reads. */
    private function runtimeParity(array $files, string $html, string $markup, string $entryPath, array $islands, array $references, array $interactions, array $selectors, array $generated): \Closure
    {
        return fn(): array => (new RuntimeDependencyParityReport($this->runtimeScriptEvidenceAnalyzer))->fromArtifact($files, $html, $markup, $entryPath, $islands, $references, $interactions, $selectors, $generated);
    }

    /**
     * Compile a standalone source fragment through the canonical format bridge.
     *
     * @param array<string,mixed> $options Transformer context/provenance options.
     */
    public function compileFragment(string $content, string $source = 'fragment', string $format = 'html', array $options = array()): TransformerResult
    {
        return $this->pages->cssRuleTrees->run(fn () => $this->compileFragmentWithCssRuleTrees($content, $source, $format, $options));
    }

    private function compileFragmentWithCssRuleTrees(string $content, string $source = 'fragment', string $format = 'html', array $options = array()): TransformerResult
    {
        $bridge = new FormatBridge();
        return $bridge->convertResult($content, $format, 'blocks', array_merge(array(
            'source'       => $source,
            'source_scope' => 'artifact-fragment',
        ), $options));
    }
}
