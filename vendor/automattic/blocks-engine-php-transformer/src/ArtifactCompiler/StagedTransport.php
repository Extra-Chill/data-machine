<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ChromeJournal\ChromeJournalStore;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ChromeJournal\MemoryChromeJournalStore;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\EmbeddedDocument;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\TransformOptions;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\DeterministicRowDeduplicator;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;

/**
 * Staged prepare/compilePage/compose transport for ArtifactCompiler.
 *
 * ArtifactCompiler remains the public facade and owns canonical compile()
 * plus envelope finalize. Site-plan production is derived by
 * WordPressSitePlanComposer. No Context bag: trait methods use the compiler
 * host `$this` for document compilation.
 */
trait StagedTransport
{
    /** Deterministic work counters for staged regression tests. */
    private int $stagePartitionCount = 0;

    /** @var array<string,mixed>|null The last validated, reference-free plan. */
    private ?array $verifiedWorkerPlan = null;
    /** @var list<list<int|string>> */
    private array $workerPlanZeroPaths = array();
    private ?PreparedPageAnalysis $workerAnalysis = null;

    /**
     * Prepare the immutable, serializable shared portion of an artifact.
     *
     * File ownership is declared with `metadata.compilation`: `{scope:
     * "shared"}` or `{scope: "page", id: "..."}`. Unannotated HTML files
     * are page-owned by their normalized path; all other files are shared.
     *
     * @param array<string,mixed> $artifact
     * @return array<string,mixed>
     */
    public function prepareShared(array $artifact, ?PayloadReader $payloadReader = null): array
    {
        return \Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner::run(fn () => $this->pages->cssRuleTrees->run(fn () => $this->prepareSharedWithCssRuleTrees($artifact, $payloadReader)));
    }

    private function prepareSharedWithCssRuleTrees(array $artifact, ?PayloadReader $payloadReader = null): array
    {
        $this->releaseWorkerAnalysis();
        $artifact = ArtifactInput::composeInputArtifact($artifact);
        if (null !== $payloadReader && $this->containsPayloadReferences($artifact)) {
            return $this->prepareReferencedStage($artifact, 'shared', '', $payloadReader);
        }
        $partition = $this->stagePartition($artifact, 'shared');
        $entryPath = (string) ($partition['entrypoints'][0] ?? '');
        $sharedArtifact = $this->artifactEnvelope($partition, $partition['shared']);
        $normalized = (new ArtifactNormalizer())->normalizeExpanded($sharedArtifact);
        $normalized = self::withCanonicalIdentity($normalized, $partition);
        $sharedArtifact['files'] = $normalized['files'];
        $this->retainSharedCssRuleTrees($normalized['files']);

        $plan = array(
            'schema' => self::SHARED_PLAN_SCHEMA,
            'artifact' => $sharedArtifact,
            'limits' => $normalized['limits'],
            'diagnostics' => $normalized['diagnostics'],
            'summary' => array('file_count' => count($normalized['files']), 'bytes' => $normalized['bytes'], 'rejected_count' => $normalized['rejected_count']),
            'analysis' => $this->sharedPlanAnalysis($normalized, $partition, $entryPath, $artifact),
            'compiler_options' => $this->receiptCompilerOptions(),
        );
        $plan['shared_reduction'] = array(
            'files_source' => 'artifact',
            'component_facts' => ComponentDetection::collectFacts($sharedArtifact['files']),
            'glyph_colors' => $this->sharedGlyphColors($normalized['files'], $partition['pages']),
            'inline_shell_compilation' => $this->compileSharedInlineShellReduction($partition, $artifact),
        );
        $plan['shared_reduction_digest'] = $this->planDigest($plan['shared_reduction']);
        $plan['digest'] = $this->planDigest($this->sharedPlanDigestInput($plan));
        return $plan;
    }

    /**
     * Prepare one page-owned artifact portion against an immutable shared plan.
     *
     * @param array<string,mixed> $artifact
     * @param array<string,mixed> $sharedPlan
     * @return array<string,mixed>
     */
    public function preparePage(array $artifact, array $sharedPlan, string $pageId, ?PayloadReader $payloadReader = null): array
    {
        $this->assertSharedPlan($sharedPlan);
        $artifact = ArtifactInput::composeInputArtifact($artifact);
        if (null !== $payloadReader && $this->containsPayloadReferences($artifact)) {
            return $this->prepareReferencedStage($artifact, 'page', $pageId, $payloadReader, $sharedPlan);
        }
        $partition = $this->stagePartition($artifact, 'page', $pageId, $sharedPlan);
        if (!isset($partition['pages'][$pageId])) {
            throw new \InvalidArgumentException('The requested page ownership id is not present in the artifact.');
        }
        return $this->pagePlanFromPartition($partition, $sharedPlan, $pageId);
    }

    /**
     * Prepare every page plan after one whole-artifact normalization and
     * ownership partition. The returned plans remain independently
     * serializable and compilable by separate workers.
     *
     * @param array<string,mixed> $artifact
     * @param array<string,mixed> $sharedPlan
     * @return array<string,array<string,mixed>>
     */
    public function preparePages(array $artifact, array $sharedPlan, ?PayloadReader $payloadReader = null): array
    {
        return $this->pages->cssRuleTrees->run(fn () => $this->preparePagesWithCssRuleTrees($artifact, $sharedPlan, $payloadReader));
    }

    private function preparePagesWithCssRuleTrees(array $artifact, array $sharedPlan, ?PayloadReader $payloadReader = null): array
    {
        $this->releaseWorkerAnalysis();
        $this->assertSharedPlan($sharedPlan);
        $artifact = ArtifactInput::composeInputArtifact($artifact);
        if (null !== $payloadReader && $this->containsPayloadReferences($artifact)) {
            [$hydratedArtifact, $references] = $this->hydrateReferencedStage($artifact, 'pages', '', $payloadReader, $sharedPlan);
            $partition = $this->stagePartition($hydratedArtifact, 'pages', '', null, $payloadReader);
            unset($hydratedArtifact);
            $plans = array();
            foreach ($sharedPlan['analysis']['page_ids'] ?? array() as $pageId) {
                $plan = $this->pagePlanFromPartition($partition, $sharedPlan, (string) $pageId);
                // Preserve the reference-path envelope's serialized key order.
                $ordered = array();
                foreach (array('schema', 'artifact', 'limits', 'diagnostics', 'summary', 'compiler_options', 'shared_digest', 'page_id', 'output_schema', 'layout_geometry_proof') as $key) $ordered[$key] = $plan[$key];
                $plan = $ordered;
                $this->restorePayloadReferences($plan, $references);
                $plan['digest'] = $this->planDigest($this->pagePlanDigestInput($plan));
                $plans[$pageId] = $plan;
                unset($partition['pages'][$pageId]);
            }
            return $plans;
        }

        $partition = $this->stagePartition($artifact, 'pages');
        $plans = array();
        foreach (array_keys($partition['pages']) as $pageId) {
            $plans[$pageId] = $this->pagePlanFromPartition($partition, $sharedPlan, $pageId);
        }
        return $plans;
    }

    /**
     * @param array<string,mixed> $partition
     * @param array<string,mixed> $sharedPlan
     * @return array<string,mixed>
     */
    private function pagePlanFromPartition(array $partition, array $sharedPlan, string $pageId): array
    {
        $pageArtifact = $this->artifactEnvelope($partition, $partition['pages'][$pageId]);
        $normalized = (new ArtifactNormalizer())->normalizeExpanded($pageArtifact);
        $normalized = self::withCanonicalIdentity($normalized, $partition);
        $pageArtifact['files'] = $normalized['files'];

        $plan = array(
            'schema' => self::PAGE_PLAN_SCHEMA,
            'shared_digest' => $sharedPlan['digest'],
            'page_id' => $pageId,
            'artifact' => $pageArtifact,
            'limits' => $normalized['limits'],
            'diagnostics' => $normalized['diagnostics'],
            'summary' => array('file_count' => count($normalized['files']), 'bytes' => $normalized['bytes'], 'rejected_count' => $normalized['rejected_count']),
            'compiler_options' => $this->receiptCompilerOptions(),
            'output_schema' => TransformerResult::SCHEMA,
            'layout_geometry_proof' => $this->pageLayoutGeometryProof($partition['layout_geometry_proof'], $pageArtifact['files']),
        );
        $plan['digest'] = $this->planDigest($this->pagePlanDigestInput($plan));
        return $plan;
    }

    /**
     * Compile the HTML owned by one page against an immutable shared plan.
     * The returned receipt is serializable and may be retained across an
     * interrupted fan-out before terminal composition.
     *
     * @param array<string,mixed> $artifact
     * @param array<string,mixed> $sharedPlan
     * @return array<string,mixed>
     */
    public function compilePage(array $artifact, array $sharedPlan, string $pageId, ?PayloadReader $payloadReader = null): array
    {
        $pagePlan = $this->preparePage($artifact, $sharedPlan, $pageId, $payloadReader);
        return $this->compilePreparedPage($sharedPlan, $pagePlan, $payloadReader);
    }

    /**
     * Compile one serialized page plan without receiving the source artifact.
     * Workers of one import that share a journal store convert the subtrees
     * pages repeat once; without one, pages share within this call.
     */
    public function compilePreparedPage(array $sharedPlan, array $pagePlan, ?PayloadReader $payloadReader = null, ?ChromeJournalStore $chromeJournals = null): array
    {
        return $this->pages->cssRuleTrees->run(fn () => $this->compilePreparedPageWithCompiler($sharedPlan, $pagePlan, $this->preparedPageCompiler($chromeJournals), $payloadReader));
    }

    /**
     * Compile multiple independently serializable page plans while retaining
     * bounded shared analysis across calls for the same validated shared plan.
     *
     * @param array<string,mixed> $sharedPlan
     * @param array<int|string,array<string,mixed>> $pagePlans
     * @return array<string,array<string,mixed>>
     */
    public function compilePreparedPages(array $sharedPlan, array $pagePlans, ?PayloadReader $payloadReader = null, ?ChromeJournalStore $chromeJournals = null): array
    {
        return $this->pages->cssRuleTrees->run(fn () => $this->compilePreparedPagesWithCssRuleTrees($sharedPlan, $pagePlans, $payloadReader, $chromeJournals));
    }

    private function compilePreparedPagesWithCssRuleTrees(array $sharedPlan, array $pagePlans, ?PayloadReader $payloadReader, ?ChromeJournalStore $chromeJournals): array
    {
        $this->verifyWorkerPlan($sharedPlan);
        $stageCompiler = $this->preparedPageCompiler($chromeJournals);
        $receipts = array();
        foreach ($pagePlans as $pagePlan) {
            if (!is_array($pagePlan) || !is_string($pagePlan['page_id'] ?? null) || isset($receipts[$pagePlan['page_id']])) {
                throw new \InvalidArgumentException('Prepared page batches require unique page plans with string page ids.');
            }
            try {
                $receipts[$pagePlan['page_id']] = $this->pages->cssRuleTrees->runPage(fn () => $this->compilePreparedPageWithCompiler($sharedPlan, $pagePlan, $stageCompiler, $payloadReader, true));
            } finally {
                // Page-owned files, sidecars and the page's pruner clone end with its receipt.
                $stageCompiler->pages->resetSourceEvidence();
                $stageCompiler->stylesheets->resetSiteSelectorPruner();
            }
        }
        $this->pages->htmlTransformerAnalysisCache = $stageCompiler->pages->htmlTransformerAnalysisCache;
        $this->stylesheets->stylesheetAssetDiscoveryCount = $stageCompiler->stylesheets->stylesheetAssetDiscoveryCount;
        return $receipts;
    }

    /** @param array<int, array<string, mixed>> $files */
    private function retainSharedCssRuleTrees(array $files): void
    {
        foreach ($files as $file) {
            if ('css' === ($file['kind'] ?? null)) $this->pages->cssRuleTrees->retain((string) ($file['content'] ?? ''));
        }
    }

    private function preparedPageCompiler(?ChromeJournalStore $chromeJournals = null): self
    {
        $compiler = new self(beforeDocumentTransform: $this->beforeDocumentTransform);
        $compiler->pages->chromeJournals = $chromeJournals ?? new MemoryChromeJournalStore();
        $compiler->pages->cssRuleTrees = $this->pages->cssRuleTrees;
        $compiler->pages->htmlTransformerAnalysisCache = $this->pages->htmlTransformerAnalysisCache ?? new HtmlTransformerAnalysisCache();
        $compiler->assets->shareGlyphMemo($this->assets);
        return $compiler;
    }

    /**
     * A shared plan is immutable for the whole batch, and verifying its
     * reduction digest rehashes every shared fact. Callers that already
     * verified this exact plan declare it so one batch validates once.
     *
     * @param array<string,mixed> $sharedPlan @param array<string,mixed> $pagePlan @return array<string,mixed>
     */
    private function compilePreparedPageWithCompiler(array $sharedPlan, array $pagePlan, self $stageCompiler, ?PayloadReader $payloadReader, bool $sharedPlanVerified = false): array
    {
        $startedAt = hrtime(true);
        $initialTransformCount = $stageCompiler->pages->htmlDocumentTransformCount;
        if (!$sharedPlanVerified) $this->verifyWorkerPlan($sharedPlan);
        $this->assertPagePlan($pagePlan, $sharedPlan);
        $stageCompiler->assets->seedGlyphMemo($sharedPlan['shared_reduction']['glyph_colors'] ?? array());
        $analysis = $this->preparedPageAnalysis($sharedPlan, $payloadReader);
        $this->retainSharedCssRuleTrees($analysis->files);
        $pageArtifact = $this->materializePlanArtifact($pagePlan['artifact'], $payloadReader);
        $pageLayoutGeometryProof = ArrayField::array($pagePlan, 'layout_geometry_proof');
        foreach ($pageArtifact['files'] as &$pageFile) {
            if ('html' === ($pageFile['kind'] ?? null)) $pageFile['layout_geometry_proof'] = $pageLayoutGeometryProof;
        }
        unset($pageFile);
        $files = ArtifactInput::sortedByPath(array_merge($analysis->files, $pageArtifact['files']));

        $entryPath = (string) ($sharedPlan['analysis']['entry_path'] ?? '');
        $stageCompiler->assets->generatedAssetRoot = (string) ($sharedPlan['analysis']['generated_asset_root'] ?? '');
        $stageCompiler->pages->destinationBlockSupports = TransformOptions::destinationBlockSupports($sharedPlan['artifact']);
        $stageCompiler->pages->repeatedSubtrees = ArrayField::array($sharedPlan['analysis'], 'repeated_subtrees');
        $stageCompiler->pages->sharedPageFrame = ArrayField::array($sharedPlan['analysis'], 'shared_page_frame');

        $selectorEvidence = self::selectorEvidence($sharedPlan['analysis']);
        $stageCompiler->stylesheets->resetSiteSelectorPruner(null === $selectorEvidence ? null : static fn () => $analysis->selectorPruner($selectorEvidence, $pageArtifact['files'], $sharedPlan['analysis']['site_selector_facts'] ?? null));
        $localTrees = new BoxTreeIndex($pageArtifact['files']);
        $stageCompiler->pages->usePreparedSourceEvidence($analysis->boxTrees(), $localTrees, static fn (): bool => $sharedPlan['analysis']['purchase_affordance'] ?? $analysis->purchaseAffordance($pageArtifact['files'], $files, $localTrees));

        $compiledDocuments = array();
        $stepTimings = array();
        $omittedPages = array();
        foreach ($pageArtifact['files'] as $file) {
            if ('html' !== ($file['kind'] ?? null) || HtmlFragmentIncludes::isTemplatePartFile($file)) {
                continue;
            }
            $path = (string) ($file['path'] ?? '');
            if ($pagePlan['page_id'] !== FileOwnership::of($file)['id']) {
                continue;
            }
            // The owned document supplies ordered instances; shared files
            // supply resource bytes, exactly as in whole compilation.
            $documentFiles = $files;
            $stageCompiler->assets->glyphPayloadReader = $payloadReader;
            $stageCompiler->assets->indexFiles($documentFiles);
            $document = $stageCompiler->pages->compilePageDocument(
                $file,
                $entryPath,
                $documentFiles,
                (string) ($sharedPlan['analysis']['block_namespace'] ?? ''),
                ArrayField::array($pagePlan['artifact'], 'runtime_declarations'),
                $omittedPages
            );
            if (null === $document) continue;
            // Keep ordered observations out of digest-bound document payloads.
            array_push($stepTimings, ...($document['step_timings'] ?? array()));
            unset($document['step_timings']);
            $compiledDocuments[$path] = $document;
        }
        ksort($compiledDocuments, SORT_STRING);
        if (array() !== $omittedPages) {
            // The receipt owns nothing of a dropped page, so composition sees the
            // same site whole compilation produces without it.
            $pageArtifact['files'] = FileOwnership::withoutOmittedPages($pageArtifact['files'], array_keys($omittedPages));
            $files = FileOwnership::withoutOmittedPages($files, array_keys($omittedPages));
        }
        // The page's own sidecar ends here: composition keeps the site-wide
        // evidence the shared plan holds, so a receipt carries only its row.
        foreach ($pageArtifact['files'] as &$pageFile) {
            unset($pageFile['script_hooks']);
            if (!isset($pageFile[BoxTree::SIDECAR_SOURCE_FIELD])) continue;
            $pageFile['content'] = '';
            unset($pageFile['content_base64']);
        }
        unset($pageFile);
        $pageDocuments = SourceDocuments::compile($pageArtifact, $stageCompiler->pages->destinationBlockSupports);
        $entryBlocks = null;
        foreach ($pageArtifact['files'] as $file) {
            if (($file['path'] ?? null) === $entryPath && 'html' === ($file['kind'] ?? null)) {
                $entryBlocks = $compiledDocuments[$entryPath] ?? null;
                break;
            }
        }
        // A receipt owns every page-derived input required by final reduction.
        // Text is hydrated here; binary references deliberately stay portable.
        $pagePlan['receipt_schema'] = self::COMPACT_RECEIPT_SCHEMA;
        $pagePlan['artifact'] = $pageArtifact;
        $pagePlan['compiled_documents'] = $compiledDocuments;
        $pagePlan['owned_document_paths'] = array_keys($compiledDocuments);
        $pagePlan['shared_reduction_digest'] = $sharedPlan['shared_reduction_digest'];
        $pagePlan['terminal_reduction'] = $stageCompiler->collectPageReduction(
            $pagePlan,
            $pageArtifact,
            $pageDocuments,
            $compiledDocuments,
            $entryBlocks,
            $files,
            $entryPath
        );
        unset($pagePlan['terminal_reduction']['files'], $pagePlan['terminal_reduction']['entry_blocks']);
        if (array() !== $omittedPages) {
            ksort($omittedPages, SORT_STRING);
            $pagePlan['terminal_reduction']['omitted_pages'] = array_values($omittedPages);
        }
        // Final reduction reads a non-entry document through its serialized
        // markup and precomputed editability report; its parsed block tree is
        // the largest per-page payload and composition never reads it. Only
        // the entry document keeps its tree, which terminal reports walk.
        foreach ($pagePlan['compiled_documents'] as $path => $document) {
            if ($path !== $entryPath && is_array($document['editability_report'] ?? null)) {
                unset($pagePlan['compiled_documents'][$path]['blocks']);
            }
        }
        /*
         * Observational work data is deliberately excluded from the receipt
         * digest so independently resumed work has stable canonical identity.
         */
        $pagePlan['work'] = array(
            'compiled_document_count' => count($compiledDocuments),
            'html_document_transform_count' => $stageCompiler->pages->htmlDocumentTransformCount - $initialTransformCount,
            'normalization_count' => 0,
            'analysis_count' => 3,
            'compile_duration_ms' => (hrtime(true) - $startedAt) / 1e6,
            'step_timings' => $stepTimings,
        );
        $pagePlan['digest'] = $this->planDigest($this->pagePlanDigestInput($pagePlan));

        return $pagePlan;
    }

    /**
     * Collect the uncapped, serializable facts produced by exactly one page
     * worker. No terminal ordering or result-level caps are applied here.
     *
     * @param array<string,mixed> $pagePlan
     * @param array<string,mixed> $pageArtifact
     * @param array<string,mixed> $pageDocuments
     * @param array<string,array<string,mixed>> $compiledDocuments
     * @param array<string,mixed>|null $entryBlocks
     * @param array<int,array<string,mixed>> $files
     * @return array<string,mixed>
     */
    private function collectPageReduction(array $pagePlan, array $pageArtifact, array $pageDocuments, array $compiledDocuments, ?array $entryBlocks, array $files, string $entryPath): array
    {
        return array(
            'files' => $pageArtifact['files'],
            'normalization' => array(
                'diagnostics' => $pagePlan['diagnostics'] ?? array(),
                'rejected_count' => (int) ($pagePlan['summary']['rejected_count'] ?? 0),
                'bytes' => (int) ($pagePlan['summary']['bytes'] ?? 0),
            ),
            'source_documents' => $pageDocuments,
            'owned_transformable_paths' => $this->ownedTransformablePaths($pageArtifact['files'], (string) $pagePlan['page_id']),
            'entry_blocks' => $entryBlocks,
            'component_facts' => ComponentDetection::collectFacts($pageArtifact['files'], $pageDocuments['components']),
            'block_types' => BlockTypes::detect($files, $pageDocuments['diagnostics']),
        );
    }

    /**
     * Compose independently prepared plans in canonical page-id and path order.
     *
     * Composition is a single call that costs roughly as much as compiling the
     * pages did, so a caller driving a long batch has no way to tell a slow
     * compose from a stalled one. $onProgress reports staged completion so that
     * caller can surface it. It receives the stage name, the units finished and
     * the units expected, and is advisory: composition ignores its return value
     * and never lets a reporting failure change the composed result.
     *
     * Within finalization, `finalize_artifact.<step>` events from the timer
     * report step entries as `(i, i + 1)`, where `i` counts entries starting
     * at 1 and the growing total is not a completion estimate. Counted work
     * reports completed items against a fixed total for that loop or operation.
     * `finalize_artifact` at `1/1` is the completion signal for the whole span.
     *
     * For reference-backed receipts, a fresh composer needs a reader that
     * serves shared payloads. Without an explicit reader, the compiler that
     * compiled this exact plan can reuse its verified shared files. Receipt
     * composition never reads page payloads.
     *
     * @param array<string,mixed> $sharedPlan
     * @param array<int,array<string,mixed>> $pagePlans
     * @param null|callable(string,int,int):void $onProgress
     */
    public function compose(array $sharedPlan, array $pagePlans, ?PayloadReader $payloadReader = null, ?callable $onProgress = null): TransformerResult
    {
        return $this->pages->cssRuleTrees->run(fn () => $this->composeWithCssRuleTrees($sharedPlan, $pagePlans, $payloadReader, $onProgress));
    }

    private function composeWithCssRuleTrees(array $sharedPlan, array $pagePlans, ?PayloadReader $payloadReader = null, ?callable $onProgress = null): TransformerResult
    {
        $hasReceipts = false;
        foreach ($pagePlans as $candidate) if ($this->isTerminalReceiptSchema($candidate['receipt_schema'] ?? null)) { $hasReceipts = true; break; }
        $cachedSharedFiles = null;
        if ($hasReceipts && null === $payloadReader && $this->verifiedWorkerPlan === $sharedPlan && $this->sameWorkerPlanZeros($sharedPlan)) {
            // Keep only the verified files for same-instance receipt composition,
            // not the worker's selector analysis or sidecar index.
            $cachedSharedFiles = $this->workerAnalysis?->files;
        }
        $this->releaseWorkerAnalysis();
        $timer = new \Automattic\BlocksEngine\PhpTransformer\Support\StepTimer('compose.receipt_validation');
        // A compiler instance may have performed page work previously; terminal
        // receipt metrics describe this invocation only.
        $this->pages->htmlDocumentTransformCount = 0;
        $this->assertSharedPlan($sharedPlan);
        // Receipts are validated before shared text is read through the reader.
        $sharedArtifact = $hasReceipts ? $sharedPlan['artifact'] : $this->materializePlanArtifact($sharedPlan['artifact'], $payloadReader);
        $files = $hasReceipts ? array() : $sharedArtifact['files'];
        $seen = array();
        usort($pagePlans, static fn(array $left, array $right): int => strcmp((string) ($left['page_id'] ?? ''), (string) ($right['page_id'] ?? '')));
        $compiledDocuments = array();
        $reductions = array();
        $omittedPaths = array();
        $pageTotal = count($pagePlans);
        $this->reportProgress($onProgress, 'compose_pages', 0, $pageTotal);
        foreach ($pagePlans as $pagePlan) {
            $this->assertPagePlan($pagePlan, $sharedPlan);
            if (isset($seen[$pagePlan['page_id']])) {
                throw new \InvalidArgumentException(sprintf('Composition received more than one staged page plan for page id "%s".', $pagePlan['page_id']));
            }
            $seen[$pagePlan['page_id']] = true;
            $isReceipt = $this->isTerminalReceiptSchema($pagePlan['receipt_schema'] ?? null);
            if (!$isReceipt) {
                if ($hasReceipts) throw new \InvalidArgumentException('Composition requires a compiled receipt for every page plan.');
                $pageArtifact = $this->materializePlanArtifact($pagePlan['artifact'], $payloadReader);
                $files = array_merge($files, $pageArtifact['files']);
                continue;
            }
            if (!isset($sharedPlan['shared_reduction'])) throw new \InvalidArgumentException('Compiled terminal receipts require the digest-bound shared reduction supplied by their shared plan.');
            $reduction = $pagePlan['terminal_reduction'] ?? null;
            $pageFiles = $pagePlan['artifact']['files'] ?? null;
            if (!is_array($reduction) || !is_array($pageFiles) || !is_array($reduction['source_documents'] ?? null) || !is_array($reduction['component_facts'] ?? null)) throw new \InvalidArgumentException('A compiled page receipt requires a complete terminal reduction.');
            if (($pagePlan['shared_reduction_digest'] ?? null) !== ($sharedPlan['shared_reduction_digest'] ?? null)) throw new \InvalidArgumentException('A compiled page receipt is bound to another shared reduction.');
            $pageArtifact = array('files' => $pageFiles);
            $files = array_merge($files, $pageFiles);
            $expected = $this->ownedHtmlPaths($pageArtifact['files'], (string) $pagePlan['page_id']);
            if ($expected !== array_keys($pagePlan['compiled_documents']) || $expected !== ($pagePlan['owned_document_paths'] ?? null)) throw new \InvalidArgumentException('A compiled page receipt does not exactly cover its owned HTML documents.');
            $expectedTransformable = $this->ownedTransformablePaths($pageArtifact['files'], (string) $pagePlan['page_id']);
            $receivedTransformable = $reduction['owned_transformable_paths'] ?? null;
            $receivedSourcePaths = array_map(static fn(array $document): string => (string) ($document['source_path'] ?? ''), $reduction['source_documents']['documents']);
            sort($receivedSourcePaths, SORT_STRING);
            $expectedSourcePaths = array_values(array_filter($expectedTransformable, static fn(string $path): bool => !isset($pagePlan['compiled_documents'][$path])));
            if ($expectedTransformable !== $receivedTransformable || $expectedSourcePaths !== $receivedSourcePaths) throw new \InvalidArgumentException('A compiled page receipt does not exactly cover its owned transformable sources.');
            foreach ($pagePlan['compiled_documents'] as $path => $document) {
                if (!is_string($path) || !is_array($document) || isset($compiledDocuments[$path])) {
                    throw new \InvalidArgumentException('A compiled page plan contains invalid or duplicate document output.');
                }
                $compiledDocuments[$path] = $document;
            }
            $this->assertOmittedPages($reduction['omitted_pages'] ?? array(), (string) ($sharedPlan['analysis']['entry_path'] ?? ''), $omittedPaths);
            $reduction['files'] = $pageFiles;
            $reduction['entry_blocks'] = $pagePlan['compiled_documents'][(string) ($sharedPlan['analysis']['entry_path'] ?? '')] ?? null;
            $reductions[] = $reduction;
            $this->reportProgress($onProgress, 'compose_pages', count($reductions), $pageTotal);
        }
        if ($hasReceipts) {
            $expectedPageIds = is_array($sharedPlan['analysis']['page_ids'] ?? null) ? $sharedPlan['analysis']['page_ids'] : array();
            if (array() !== $expectedPageIds && array_values($expectedPageIds) !== array_keys($seen)) {
                throw new \InvalidArgumentException('Composition requires exactly one compiled page plan for every page declared by the shared plan.');
            }
            $sharedArtifact['files'] = $cachedSharedFiles ?? $this->sharedReductionFiles($sharedPlan, $payloadReader);
            $files = array_merge($sharedArtifact['files'], $files);
        }
        $files = (new ArtifactNormalizer())->contentAddressInlineFiles($files);
        $this->assertUniqueComposedPaths($files);
        if (array() !== $omittedPaths) {
            // An omitted page is a declared source document that no receipt
            // compiled and no receipt still carries.
            $declared = array_flip(is_array($sharedPlan['analysis']['source_paths'] ?? null) ? $sharedPlan['analysis']['source_paths'] : array());
            $composedPaths = array_flip(array_map(static fn(array $file): string => (string) ($file['path'] ?? ''), $files));
            foreach (array_keys($omittedPaths) as $path) {
                if (!isset($declared[$path]) || isset($compiledDocuments[$path]) || isset($composedPaths[$path])) {
                    throw new \InvalidArgumentException('A compiled page receipt omits a page that is undeclared or still compiled.');
                }
            }
        }
        if (!$hasReceipts) {
            // Legacy prepared envelopes intentionally retain their existing
            // fallback semantics; v2 receipts always use bounded assembly.
            // Only this path composes an artifact from the merged page files;
            // receipt composition reduces from $sharedArtifact instead, so
            // sorting them here would build a copy it never reads.
            $artifact = $sharedArtifact;
            $artifact['files'] = self::sortedBySourcePaths(
                $files,
                is_array($sharedPlan['analysis']['source_paths'] ?? null) ? $sharedPlan['analysis']['source_paths'] : array()
            );
            $artifact['_captured_source_css_bytes'] = $sharedPlan['analysis']['source_css_bytes'];
            return $timer->result($this->compileArtifact($artifact));
        }
        $this->reportProgress($onProgress, 'reduce_receipts', 0, 1);
        $timer->start('compose.receipt_reduction');
        $terminalReduction = $this->reduceCompiledReceipts($sharedPlan, $sharedArtifact, $reductions, $compiledDocuments);
        $this->reportProgress($onProgress, 'reduce_receipts', 1, 1);
        $this->reportProgress($onProgress, 'finalize_artifact', 0, 1);
        if (null !== $onProgress) {
            $report = fn (string $step, int $done, int $total) => $this->reportProgress($onProgress, 'finalize_artifact.' . $step, $done, $total);
            $entered = 0;
            $timer->setObserver(static function (string $step) use ($report, &$entered): void {
                ++$entered;
                $report($step, $entered, $entered + 1);
            }, $report);
        }
        $this->pages->resetSourceEvidence();
        $this->stylesheets->pageSidecarEvidence = ArrayField::string($sharedPlan['analysis'], 'sidecar_selector_evidence');
        try {
            $result = $this->finalizeArtifact($terminalReduction['artifact'], $terminalReduction, $timer);
        } finally {
            $this->stylesheets->pageSidecarEvidence = '';
        }
        $this->reportProgress($onProgress, 'finalize_artifact', 1, 1);
        return $result;
    }

    /**
     * A receipt may name the pages its worker dropped. Each row is the plan's
     * omitted-page record, no page is omitted twice, and the entrypoint can
     * never be one of them.
     *
     * @param array<string,true> $omittedPaths Omitted paths seen in earlier receipts; extended in place.
     */
    private function assertOmittedPages(mixed $rows, string $entryPath, array &$omittedPaths): void
    {
        if (!is_array($rows) || !array_is_list($rows)) throw new \InvalidArgumentException('A compiled page receipt requires its omitted pages as a list.');
        foreach ($rows as $row) {
            $keys = is_array($row) ? array_keys($row) : array();
            sort($keys);
            if (array('message', 'reason_code', 'source_path') !== $keys || !is_string($row['source_path']) || '' === $row['source_path'] || !is_string($row['reason_code']) || !is_string($row['message'])) {
                throw new \InvalidArgumentException('A compiled page receipt carries a malformed omitted page.');
            }
            if ($row['source_path'] === $entryPath) throw new \InvalidArgumentException('A compiled page receipt cannot omit the entrypoint page.');
            if (isset($omittedPaths[$row['source_path']])) throw new \InvalidArgumentException('Composition received more than one omission for the same page.');
            $omittedPaths[$row['source_path']] = true;
        }
    }

    /**
     * Report composition progress to an advisory observer.
     *
     * Observation must not be able to change what composition produces, so a
     * throwing observer is swallowed rather than allowed to abort a batch that
     * had already succeeded. Errors are not rethrown for the same reason.
     *
     * @param null|callable(string,int,int):void $onProgress
     */
    private function reportProgress(?callable $onProgress, string $stage, int $completed, int $total): void
    {
        if (null === $onProgress) {
            return;
        }
        try {
            $onProgress($stage, $completed, $total);
        } catch (\Throwable) {
            // An advisory reporter cannot fail composition.
        }
    }

    /**
     * Terminal assembly for v2 receipts. It deliberately accepts reductions,
     * not page envelopes or a PayloadReader: all page payload access and page
     * transforms have completed in compilePreparedPage().
     *
     * @param array<int,array<string,mixed>> $reductions
     * @param array<string,array<string,mixed>> $compiledDocuments
     */
    private function reduceCompiledReceipts(array $sharedPlan, array $sharedArtifact, array $reductions, array $compiledDocuments): array
    {
        $sharedReduction = $sharedPlan['shared_reduction'];
        $files = $sharedArtifact['files'];
        $sharedArtifact['files'] = $files;
        $documents = array('documents' => array(), 'components' => array(), 'diagnostics' => array());
        $componentFacts = array($sharedReduction['component_facts']);
        $blockTypes = array();
        $entryBlocks = null;
        $omittedPages = array();
        foreach ($reductions as $reduction) {
            foreach ($reduction['omitted_pages'] ?? array() as $omittedPage) $omittedPages[$omittedPage['source_path']] = $omittedPage;
            $files = array_merge($files, $reduction['files']);
            foreach ($reduction['source_documents']['documents'] as $document) $documents['documents'][] = $document;
            $documents['components'] = array_merge($documents['components'], $reduction['source_documents']['components']);
            $documents['diagnostics'] = array_merge($documents['diagnostics'], $reduction['source_documents']['diagnostics']);
            $componentFacts[] = $reduction['component_facts'];
            $blockTypes = array_merge($blockTypes, $reduction['block_types'] ?? array());
            if (is_array($reduction['entry_blocks'] ?? null)) $entryBlocks = $reduction['entry_blocks'];
        }
        // Page normalization re-extracts inline assets also carried by the
        // shared plan. Merge their occurrence records here, just as compose's
        // validation assembly does; terminal reduction must use that identity.
        $files = (new ArtifactNormalizer())->contentAddressInlineFiles($files);
        $this->assertUniqueComposedPaths($files);
        $sourcePaths = is_array($sharedPlan['analysis']['source_paths'] ?? null) ? $sharedPlan['analysis']['source_paths'] : array();
        $files = self::sortedBySourcePaths($files, $sourcePaths);
        $documents['documents'] = self::sortedBySourcePaths($documents['documents'], $sourcePaths, 'source_path');
        $documents['diagnostics'] = ArtifactDiagnostics::dedupe(array_merge(...array_map(
            static fn(array $document): array => ArrayField::array($document, 'diagnostics'),
            $documents['documents']
        )));
        $compiledDocuments = self::orderedMapBySourcePaths($compiledDocuments, $sourcePaths);
        // Shared preparation already supplied this bounded normalization. Page
        // normalizations were performed by their individual receipt workers.
        $sharedNormalized = array(
            'diagnostics' => $sharedPlan['analysis']['canonical_diagnostics'] ?? ($sharedPlan['diagnostics'] ?? array()),
            'rejected_count' => $sharedPlan['analysis']['canonical_rejected_count'] ?? ($sharedPlan['summary']['rejected_count'] ?? 0),
            'limits' => $sharedPlan['limits'],
            'entrypoints' => $sharedArtifact['entrypoints'],
            'runtime_declarations' => $sharedArtifact['runtime_declarations'],
            'truncation_impact' => null,
        );
        $bytes = array_sum(array_map(static fn(array $file): int => (int) ($file['bytes'] ?? 0), $files));
        $diagnostics = $sharedNormalized['diagnostics'];
        $rejected = $sharedNormalized['rejected_count'];
        $normalized = array_merge($sharedNormalized, array(
            'files' => $files,
            'source_css_bytes' => $sharedPlan['analysis']['source_css_bytes'],
            'entrypoints' => $sharedArtifact['entrypoints'],
            'bytes' => $sharedPlan['analysis']['canonical_bytes'] ?? $bytes,
            'diagnostics' => ArtifactDiagnostics::dedupe($diagnostics),
            'rejected_count' => $rejected,
            'source_hash' => $sharedPlan['analysis']['canonical_source_hash'] ?? ArtifactNormalizer::sourceHash($files, $sharedArtifact['runtime_declarations']),
        ));
        $artifact = $sharedArtifact;
        $artifact['files'] = $files;
        return array(
            'artifact' => $artifact,
            'normalized' => $normalized,
            'source_documents' => $documents,
            'components' => ComponentDetection::finalizeFacts(ComponentDetection::mergeFacts($componentFacts), (string) ($sharedPlan['analysis']['entry_path'] ?? '')),
            'block_types' => DeterministicRowDeduplicator::dedupe($blockTypes),
            'entry_blocks' => $entryBlocks,
            'omitted_pages' => $omittedPages,
            'compiled_documents' => array_filter($compiledDocuments, fn(string $path): bool => $path !== ($sharedPlan['analysis']['entry_path'] ?? ''), ARRAY_FILTER_USE_KEY),
            'inline_shell_compilation' => $sharedReduction['inline_shell_compilation'] ?? array('artifacts' => array(), 'assets' => array(), 'author_stylesheet_projections' => array(), 'runtime_script_projections' => array()),
            'captured_dialogs' => $sharedPlan['analysis']['captured_dialogs'] ?? array('diagnostics' => array(), 'projected_count' => 0),
        );
    }

    /**
     * Partition an envelope before normalization so preparing one stage never
     * parses, expands, or transforms payloads owned by another stage.
     *
     * @return array{shared:array<int,array<string,mixed>>,pages:array<string,array<int,array<string,mixed>>>,entrypoints:array<int,string>,limits:array<string,int>,runtime_declarations:array<int,array<string,mixed>>,layout_geometry_proof:array<string,mixed>,schema:string,reports:array<int,string>,input_keys:array<int,string>,identity:array<string,mixed>,source_paths:array<int,string>}
     */
    private function stagePartition(array $artifact, string $scope, string $pageId = '', ?array $sharedPlan = null, ?PayloadReader $payloadReader = null, array $sidecarEvidence = array()): array
    {
        ++$this->stagePartitionCount;
        // Normalize the complete input once so file-level entrypoint flags,
        // roles, rejection diagnostics, and source order have exactly the same
        // meaning as inline compilation before ownership partitions are made.
        $normalized = (new ArtifactNormalizer())->normalize($artifact);
        $sourceCssBytes = $artifact['_captured_source_css_bytes'] ?? ArtifactInput::sourceCssBytes($normalized['files']);
        $selectorEvidence = $sidecarSources = array();
        if ('shared' === $scope) {
            // Condense each page sidecar on its own: the site keeps the names
            // it spells, never a second copy of its node table.
            $siteFiles = array();
            foreach ($normalized['files'] as $file) {
                if (!isset($file[BoxTree::SIDECAR_SOURCE_FIELD])) { $siteFiles[] = $file; continue; }
                $sidecarSources[$file['path']] = $file[BoxTree::SIDECAR_SOURCE_FIELD];
                if (!isset($file['payload_reference'])) $sidecarEvidence[] = ArtifactStylesheets::sidecarSelectorEvidence((string) $file['content']);
            }
            $selectorEvidence = $this->stylesheets->selectorEvidence($siteFiles);
            unset($siteFiles);
        }
        $projection = (new CaptureProjection())->project($normalized['files'], RouteLinks::sourceUrl(array($artifact['provenance'] ?? null)), null === $sharedPlan ? null : ArrayField::array($sharedPlan['analysis'] ?? array(), 'href_conditions'), $payloadReader);
        // The evidence is read before `[href]` conditions become classes, and a
        // rule whose class nothing names would be dropped as unused.
        if ('shared' === $scope && array() !== $projection['href_conditions']) {
            $selectorEvidence[] = '<a class="' . implode(' ', array_keys($projection['href_conditions'])) . '"></a>';
        }
        $capturedDialogs = $projection['captured_dialogs'];
        $rawFiles = $projection['files'];
        // A later partition-envelope normalization must not lose the implicit
        // page ownership of already-expanded inline assets.
        foreach ($rawFiles as &$file) {
            $inlineOwnership = ArtifactNormalizer::inlineExpansionOwnership($file);
            if (null !== $inlineOwnership && !isset($file['metadata']['compilation'])) {
                $file['metadata']['compilation'] = $inlineOwnership;
            }
        }
        unset($file);
        // A page's sidecar travels with the page, so no other worker reads it.
        $owners = array();
        foreach ($rawFiles as $file) if ('html' === ($file['kind'] ?? null) && !HtmlFragmentIncludes::isComponentPath((string) $file['path'])) $owners[$file['path']] = FileOwnership::of($file);
        foreach ($rawFiles as &$file) {
            $owner = $owners[$file[BoxTree::SIDECAR_SOURCE_FIELD] ?? ''] ?? null;
            if (null !== $owner && 'page' === $owner['scope'] && !isset($file['metadata']['compilation'])) $file['metadata']['compilation'] = $owner;
        }
        unset($file);
        $shared = array();
        $pages = array();
        $sourcePaths = array();
        $canonicalProvenanceHashes = array();
        foreach ($rawFiles as $file) {
            $path = (string) ($file['path'] ?? '');
            $safePath = ArtifactPath::safeRelativePath($path);
            if ('' !== $safePath && !in_array($safePath, $sourcePaths, true)) $sourcePaths[] = $safePath;
            if ('' !== $safePath && is_string($file['provenance']['hash'] ?? null)) $canonicalProvenanceHashes[$safePath] = $file['provenance']['hash'];
            $ownership = $file['metadata']['compilation'] ?? null;
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $fileScope = EmbeddedDocument::isSourcePath($path) ? 'shared' : (is_array($ownership) && is_string($ownership['scope'] ?? null)
                ? $ownership['scope']
                : (HtmlFragmentIncludes::isComponentPath($path) ? 'shared' : (in_array($extension, array('html', 'htm', 'md', 'markdown', 'mdx'), true) ? 'page' : 'shared')));
            $filePageId = is_array($ownership) && is_string($ownership['id'] ?? null) ? $ownership['id'] : $path;
            if ('page' === $fileScope) $pages[$filePageId][] = $file;
            else $shared[] = $file;
        }
        ksort($pages, SORT_STRING);
        $identity = array();
        foreach (array('site_slug', 'site_name', 'block_namespace', 'class_namespace') as $key) if (is_string($artifact[$key] ?? null)) $identity[$key] = $artifact[$key];
        $destinationBlockSupports = TransformOptions::destinationBlockSupports($artifact);
        if (array() !== $destinationBlockSupports) $identity['destination_block_supports'] = $destinationBlockSupports;
        // The source origin resolves captured same-site absolute links; every
        // stage has to know it, just as the whole compilation does.
        if (is_string($artifact['provenance']['source_url'] ?? null)) $identity['provenance'] = array('source_url' => $artifact['provenance']['source_url']);
        return array(
            'shared' => 'shared' === $scope ? $shared : array(),
            'pages' => 'page' === $scope ? (isset($pages[$pageId]) ? array($pageId => $pages[$pageId]) : array()) : $pages,
            'entrypoints' => $normalized['entrypoints'],
            'limits' => $normalized['limits'],
            'runtime_declarations' => $normalized['runtime_declarations'],
            'layout_geometry_proof' => $normalized['layout_geometry_proof'],
            'schema' => ArrayField::string($artifact, 'schema'),
            // Every stage re-normalizes its own envelope, so the report
            // declaration has to travel with it or a partition would budget a
            // declared report as page source.
            'reports' => array_keys(ArtifactNormalizer::declaredReports($artifact)),
            'input_keys' => array_values(array_filter(array_keys($artifact), 'is_string')),
            'identity' => $identity,
            'source_paths' => $sourcePaths,
            'source_css_bytes' => $sourceCssBytes,
            'site_selector_evidence' => $selectorEvidence,
            'sidecar_selector_evidence' => UnreachableSelectorPruner::mergedCondensedEvidence($sidecarEvidence),
            'sidecar_sources' => $sidecarSources,
            'canonical_source_hash' => $normalized['source_hash'],
            'canonical_bytes' => $normalized['bytes'],
            'canonical_provenance_hashes' => $canonicalProvenanceHashes,
            'canonical_diagnostics' => array_merge($normalized['diagnostics'], $capturedDialogs['diagnostics']),
            'canonical_rejected_count' => $normalized['rejected_count'],
            'captured_dialogs' => $capturedDialogs,
            'href_conditions' => $projection['href_conditions'],
        );
    }

    private static function withCanonicalIdentity(array $normalized, array $partition): array
    {
        foreach ($normalized['files'] as &$file) {
            if (isset($partition['canonical_provenance_hashes'][$file['path']])) $file['provenance']['hash'] = $partition['canonical_provenance_hashes'][$file['path']];
        }
        unset($file);
        return $normalized;
    }

    /**
     * @param array{entrypoints:array<int,string>,limits:array<string,int>,runtime_declarations:array<int,array<string,mixed>>,layout_geometry_proof:array<string,mixed>,schema:string,reports:array<int,string>,input_keys:array<int,string>} $partition
     * @param array<int,array<string,mixed>> $files
     * @return array<string,mixed>
     */
    private function artifactEnvelope(array $partition, array $files): array
    {
        $artifact = array(
            'files' => $files,
            'entrypoints' => $partition['entrypoints'],
            'compiler_limits' => $partition['limits'],
            'runtime_declarations' => $partition['runtime_declarations'],
            // Preserve the original generic source-operation identity across
            // serialized staged transport without exposing a consumer identity.
            'source_operation' => array('schema' => 'blocks-engine/php-transformer/source-operation/v1', 'input_keys' => $partition['input_keys']),
        );
        if (array() !== ($partition['reports'] ?? array())) {
            $artifact['reports'] = $partition['reports'];
        }
        if ('' !== $partition['schema']) {
            $artifact['schema'] = $partition['schema'];
        }
        foreach (ArrayField::array($partition, 'identity') as $key => $value) $artifact[$key] = $value;
        return $artifact;
    }

    /** @param array<string,mixed> $proof @param array<int,array<string,mixed>> $files @return array<string,mixed> */
    private function pageLayoutGeometryProof(array $proof, array $files): array
    {
        $paths = array_fill_keys(array_map(
            static fn(array $file): string => (string) ($file['path'] ?? ''),
            array_filter($files, static fn(array $file): bool => 'html' === ($file['kind'] ?? null))
        ), true);
        $reductions = array_values(array_filter(
            ArrayField::array($proof, 'reductions'),
            static fn(array $reduction): bool => isset($paths[(string) ($reduction['source_path'] ?? '')])
        ));
        return array() === $reductions ? array() : array('schema' => LayoutGeometryProof::SCHEMA, 'reductions' => $reductions);
    }

    /** @param array<string,mixed> $artifact */
    private function containsPayloadReferences(array $artifact): bool
    {
        foreach (ArrayField::array($artifact, 'files') as $file) {
            if (is_array($file) && isset($file['payload_reference'])) return true;
        }
        return false;
    }

    /**
     * Hydrate text for the requested scope, retaining binary references. The
     * pages scope holds at most the same text payloads as inline preparation.
     *
     * A sidecar that belongs to one page stays behind its reference; the third
     * element is the selector evidence read from those sidecars.
     *
     * @param array<string,mixed>|null $sharedPlan
     * @return array{0:array<string,mixed>,1:array<string,array<string,mixed>>,2:list<string>}
     */
    private function hydrateReferencedStage(array $artifact, string $scope, string $pageId, PayloadReader $payloadReader, ?array $sharedPlan = null): array
    {
        [$droppedSidecars, $pageSidecars, $sidecarEvidence] = $this->assertReferenceLimits($artifact, $payloadReader, 'shared' === $scope, ArrayField::array($sharedPlan['analysis'] ?? array(), 'sidecar_sources'));
        $references = array();
        $hydratedArtifact = $artifact;
        $hydratedArtifact['files'] = array();
        foreach (ArrayField::array($artifact, 'files') as $key => $file) {
            if (!is_array($file)) continue;
            $path = is_string($file['path'] ?? null) ? $file['path'] : (is_string($key) ? $key : '');
            $ownership = $file['metadata']['compilation'] ?? null;
            $fileScope = is_array($ownership) && is_string($ownership['scope'] ?? null) ? $ownership['scope'] : (HtmlFragmentIncludes::isComponentPath($path) ? 'shared' : (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), array('html', 'htm', 'md', 'markdown', 'mdx'), true) ? 'page' : 'shared'));
            $filePageId = is_array($ownership) && is_string($ownership['id'] ?? null) ? $ownership['id'] : $path;
            // Shared preparation establishes the digest-bound canonical source
            // catalog. Page workers subsequently hydrate only their page plus
            // the shared inputs they need.
            $required = 'pages' === $scope || 'shared' === $scope || 'shared' === $fileScope || ('page' === $scope && $pageId === $filePageId);
            // Only this stage says which sidecars belong to a page; a caller cannot.
            unset($file[BoxTree::SIDECAR_SOURCE_FIELD]);
            if (isset($file['payload_reference'])) {
                $reference = $this->payloadReference($file['payload_reference']);
                $references[$path] = $reference;
                if (isset($pageSidecars[$key])) $file[BoxTree::SIDECAR_SOURCE_FIELD] = $pageSidecars[$key];
                elseif ($required && !isset($droppedSidecars[$key]) && !ArtifactNormalizer::isReferenceBackedBinary($file)) {
                    $content = self::readPayload($reference, $payloadReader);
                    unset($file['payload_reference']);
                    $file['content'] = $content;
                }
            }
            $hydratedArtifact['files'][] = $file;
        }
        // Includes can name any local HTML fragment, not just a parts/ filename.
        // Follow only dependencies of hydrated owned/shared text; unrelated page
        // payloads stay closed. Digest verification remains readPayload's job.
        $includeRoot = HtmlFragmentIncludes::virtualRoot($hydratedArtifact['files'], array_values(array_filter(array_merge(
            array($artifact['entrypoint'] ?? $artifact['entry'] ?? $artifact['main'] ?? ''),
            ArrayField::array($artifact, 'entrypoints')
        ), static fn($path): bool => is_string($path) && '' !== $path)));
        $byPath = array();
        foreach ($hydratedArtifact['files'] as $index => $file) $byPath[$file['path']] = $index;
        $queue = array_keys($byPath);
        $scanned = array();
        for ($index = 0; $index < count($queue); ++$index) {
            $path = $queue[$index];
            $file = $hydratedArtifact['files'][$byPath[$path]];
            if (isset($scanned[$path]) || EmbeddedDocument::isSourcePath($path) || !preg_match('/\.html?$/i', $path) || !is_string($file['content'] ?? null)) continue;
            $scanned[$path] = true;
            foreach (HtmlFragmentIncludes::directives($file['content'], $path, false) as $directive) {
                $target = $includeRoot . substr($directive['virtual'], 1);
                if (!isset($byPath[$target]) || EmbeddedDocument::isSourcePath($target)) continue;
                $targetIndex = $byPath[$target];
                if (!isset($hydratedArtifact['files'][$targetIndex]['payload_reference'])) continue;
                $hydratedArtifact['files'][$targetIndex]['content'] = self::readPayload($this->payloadReference($hydratedArtifact['files'][$targetIndex]['payload_reference']), $payloadReader);
                unset($hydratedArtifact['files'][$targetIndex]['payload_reference']);
                $queue[] = $target;
            }
        }
        return array($hydratedArtifact, $references, $sidecarEvidence);
    }

    /** Prepare one ownership partition and restore unchanged portable payloads. */
    private function prepareReferencedStage(array $artifact, string $scope, string $pageId, PayloadReader $payloadReader, ?array $sharedPlan = null): array
    {
        [$hydratedArtifact, $references, $sidecarEvidence] = $this->hydrateReferencedStage($artifact, $scope, $pageId, $payloadReader, $sharedPlan);
        // Reference-backed callers receive the same whole-artifact
        // normalization and captured-dialog projection as inline callers.
        $partition = $this->stagePartition($hydratedArtifact, $scope, $pageId, $sharedPlan, $payloadReader, $sidecarEvidence);
        unset($sidecarEvidence);
        $stageFiles = 'shared' === $scope ? $partition['shared'] : ($partition['pages'][$pageId] ?? array());
        $planArtifact = $this->artifactEnvelope($partition, $stageFiles);
        $normalized = (new ArtifactNormalizer())->normalizeExpanded($planArtifact);
        $normalized = self::withCanonicalIdentity($normalized, $partition);
        $planArtifact['files'] = $normalized['files'];
        $plan = array(
            'schema' => 'shared' === $scope ? self::SHARED_PLAN_SCHEMA : self::PAGE_PLAN_SCHEMA,
            'artifact' => $planArtifact,
            'limits' => $normalized['limits'],
            'diagnostics' => $normalized['diagnostics'],
            'summary' => array('file_count' => count($normalized['files']), 'bytes' => $normalized['bytes'], 'rejected_count' => $normalized['rejected_count']),
            'compiler_options' => $this->receiptCompilerOptions(),
        );
        if ('shared' === $scope) {
            $this->retainSharedCssRuleTrees($normalized['files']);
            $entryPath = (string) ($partition['entrypoints'][0] ?? '');
            $plan['analysis'] = $this->sharedPlanAnalysis($normalized, $partition, $entryPath, $hydratedArtifact);
            $plan['shared_reduction'] = array(
                'files_source' => 'artifact',
                'component_facts' => ComponentDetection::collectFacts($planArtifact['files']),
                'glyph_colors' => $this->sharedGlyphColors($planArtifact['files'], $partition['pages'], $payloadReader),
                'inline_shell_compilation' => $this->compileSharedInlineShellReduction($partition, $hydratedArtifact, $payloadReader),
            );
            $plan['shared_reduction_digest'] = $this->planDigest($plan['shared_reduction']);
        }
        if ('page' === $scope) {
            $plan['shared_digest'] = (string) ($sharedPlan['digest'] ?? '');
            $plan['page_id'] = $pageId;
            $plan['output_schema'] = TransformerResult::SCHEMA;
            $plan['layout_geometry_proof'] = $this->pageLayoutGeometryProof($partition['layout_geometry_proof'], $planArtifact['files']);
        }
        // Workers hydrate the shared reduction from these digest-bound references.
        $this->restorePayloadReferences($plan, $references);
        $plan['digest'] = $this->planDigest('shared' === $scope ? $this->sharedPlanDigestInput($plan) : $this->pagePlanDigestInput($plan));
        return $plan;
    }

    /**
     * Inspect shared images once; the digest-bound reduction travels to workers.
     * Keep the captured-colour fast path: if all pages bypass an asset's decoder,
     * shared preparation must not open that payload either.
     */
    private function sharedGlyphColors(array $files, array $pages, ?PayloadReader $payloadReader = null): array
    {
        $compiler = $this->preparedPageCompiler();
        $compiler->assets->glyphPayloadReader = $payloadReader;
        $compiler->assets->indexFiles($files);
        $capturedEverywhere = null;
        foreach ($pages as $pageFiles) {
            foreach ($pageFiles as $pageFile) {
                if ('html' !== ($pageFile['kind'] ?? null)) continue;
                $captured = array_filter($compiler->assets->capturedGlyphAssetPaths((string) ($pageFile['content'] ?? ''), (string) $pageFile['path'], $files));
                $capturedEverywhere = null === $capturedEverywhere ? $captured : array_intersect_key($capturedEverywhere, $captured);
            }
        }
        $colors = array();
        foreach ($compiler->assets->fileIndex->imageFiles() as $file) {
            if (isset($capturedEverywhere[$file['path']])) continue;
            $hash = (string) ($file['raw_sha256'] ?? $file['payload_reference']['sha256'] ?? '');
            if ('' !== $hash) $colors[$hash] = $compiler->assets->glyphColorForFile($file);
        }
        ksort($colors, SORT_STRING);
        return $colors;
    }

    /** Restore only unchanged payloads; projections must retain their new bytes. */
    private function restorePayloadReferences(array &$plan, array $references): void
    {
        foreach ($plan['artifact']['files'] as &$file) {
            if (!isset($references[$file['path']])) continue;
            if (isset($file['payload_reference'], $file[BoxTree::SIDECAR_SOURCE_FIELD])) unset($file['content']);
            if (!hash_equals($references[$file['path']]['sha256'], hash('sha256', (string) ($file['content'] ?? '')))) continue;
            unset($file['content'], $file['content_base64']);
            $file['payload_reference'] = $references[$file['path']];
        }
        unset($file);
    }

    /** Reject unbounded reference declarations before a reader can allocate.
     *
     * A sidecar that belongs to one document of the artifact is read here once,
     * one at a time, to confirm its document and collect its selector evidence.
     * It then stays behind its reference until its page needs it, so only its
     * own size is bounded. Every other sidecar is charged to the report total.
     *
     * @param array<string,mixed> $artifact
     * @param array<string,mixed> $knownSources Sidecar path => document, from the shared plan.
     * @return array{0:array<array-key,true>,1:array<array-key,string>,2:list<string>} Sidecars to drop, page sidecars by document, and their evidence.
     */
    private function assertReferenceLimits(array $artifact, PayloadReader $payloadReader, bool $collectEvidence, array $knownSources): array
    {
        $requested = ArrayField::array($artifact, 'compiler_limits');
        $maxFile = min(ArtifactNormalizer::MAX_FILE_BYTES, max(1, (int) ($requested['max_file_bytes'] ?? ArtifactNormalizer::DEFAULT_MAX_FILE_BYTES)));
        $maxTotal = min(ArtifactNormalizer::MAX_TOTAL_BYTES, max(1, (int) ($requested['max_total_bytes'] ?? ArtifactNormalizer::DEFAULT_MAX_TOTAL_BYTES)));
        $maxMediaFile = min(ArtifactNormalizer::MAX_MEDIA_FILE_BYTES, max(1, (int) ($requested['max_media_file_bytes'] ?? ArtifactNormalizer::DEFAULT_MAX_MEDIA_FILE_BYTES)));
        $maxMediaTotal = min(ArtifactNormalizer::MAX_MEDIA_TOTAL_BYTES, max(1, (int) ($requested['max_media_total_bytes'] ?? ArtifactNormalizer::DEFAULT_MAX_MEDIA_TOTAL_BYTES)));
        $maxReportFile = min(ArtifactNormalizer::MAX_REPORT_FILE_BYTES, max(1, (int) ($requested['max_report_file_bytes'] ?? ArtifactNormalizer::DEFAULT_MAX_REPORT_FILE_BYTES)));
        $maxReportTotal = min(ArtifactNormalizer::MAX_REPORT_TOTAL_BYTES, max(1, (int) ($requested['max_report_total_bytes'] ?? ArtifactNormalizer::DEFAULT_MAX_REPORT_TOTAL_BYTES)));
        $reports = ArtifactNormalizer::declaredReports($artifact);
        $total = 0;
        $mediaTotal = 0;
        $reportTotal = 0;
        $droppedSidecars = $pageSidecars = $evidence = array();
        $normalizer = new ArtifactNormalizer();
        $files = array_filter(ArrayField::array($artifact, 'files'), 'is_array');
        $documents = ArtifactNormalizer::documentPaths($files);
        foreach (ArtifactNormalizer::reportsBeforeSidecars($files) as $key => $file) {
            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            $sidecar = \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isSidecarPath($path);
            if (!isset($file['payload_reference'])) {
                if (!EmbeddedDocument::isSourcePath($path) && (isset($reports[$path]) || $sidecar)) {
                    $payload = $normalizer->payload($file, $path);
                    if ($sidecar && null !== BoxTreeIndex::boundDocument($path, $payload['content'], $documents)) continue;
                    if ($payload['accepted'] && $payload['bytes'] <= $maxReportFile && $reportTotal + $payload['bytes'] <= $maxReportTotal) $reportTotal += $payload['bytes'];
                }
                continue;
            }
            $reference = $this->payloadReference($file['payload_reference']);
            // Reference-backed media is never opened by a reader, so its bytes
            // cannot cause the allocation this budget exists to bound. It is
            // still bounded, on the media budget, so growth stays refusable.
            if (ArtifactNormalizer::isReferenceBackedBinary($file)) {
                if ($reference['bytes'] > $maxMediaFile) throw new \InvalidArgumentException('A reference-backed media payload exceeds the compiler per-file media byte limit.');
                $mediaTotal += $reference['bytes'];
                if ($mediaTotal > $maxMediaTotal) throw new \InvalidArgumentException('Reference-backed media payloads exceed the compiler aggregate media byte limit.');
                continue;
            }
            // A declared capture report is hydrated, so it stays bounded, but on
            // the report budget: it is evidence about the capture, not page
            // source the compiler converts.
            if ($sidecar && $reference['bytes'] <= $maxReportFile && null !== ($document = BoxTree::pairedDocument($path, $documents))) {
                if ($document === ($knownSources[$path] ?? null)) {
                    $pageSidecars[$key] = $document;
                    continue;
                }
                $content = self::readPayload($reference, $payloadReader);
                // Text intake must leave the bytes alone, or the digest would not name what the page reads.
                if ($document === BoxTreeIndex::boundDocument($path, $content, $documents) && $content === $normalizer->payload(array('path' => $path, 'content' => $content), $path)['content']) {
                    $pageSidecars[$key] = $document;
                    if ($collectEvidence) $evidence[] = ArtifactStylesheets::sidecarSelectorEvidence($content);
                    unset($content);
                    continue;
                }
                unset($content);
            }
            if ($sidecar) {
                if ($reference['bytes'] > $maxReportFile || $reportTotal + $reference['bytes'] > $maxReportTotal) $droppedSidecars[$key] = true;
                else $reportTotal += $reference['bytes'];
                continue;
            }
            if (isset($reports[$path])) {
                if ($reference['bytes'] > $maxReportFile) throw new \InvalidArgumentException('A declared capture report exceeds the compiler per-file report byte limit.');
                $reportTotal += $reference['bytes'];
                if ($reportTotal > $maxReportTotal) throw new \InvalidArgumentException('Declared capture reports exceed the compiler aggregate report byte limit.');
                continue;
            }
            if ($reference['bytes'] > $maxFile) throw new \InvalidArgumentException('A payload reference exceeds the compiler per-file byte limit.');
            $total += $reference['bytes'];
            if ($total > $maxTotal) throw new \InvalidArgumentException('Payload references exceed the compiler aggregate byte limit.');
        }
        return array($droppedSidecars, $pageSidecars, $evidence);
    }

    /** @param mixed $reference @return array{schema:string,id:string,bytes:int,sha256:string} */
    private function payloadReference(mixed $reference): array
    {
        if (!is_array($reference) || 'blocks-engine/payload-reference/v1' !== ($reference['schema'] ?? null) || !is_string($reference['id'] ?? null) || '' === $reference['id'] || !is_int($reference['bytes'] ?? null) || $reference['bytes'] < 0 || !is_string($reference['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/', $reference['sha256'])) {
            throw new \InvalidArgumentException('A payload reference requires a schema, id, byte count, and sha256 hex digest.');
        }
        return array('schema' => $reference['schema'], 'id' => $reference['id'], 'bytes' => $reference['bytes'], 'sha256' => $reference['sha256']);
    }

    /** @internal Read one reference and verify its bytes. @param array{schema:string,id:string,bytes:int,sha256:string} $reference */
    public static function readPayload(array $reference, PayloadReader $payloadReader): string
    {
        $content = $payloadReader->read($reference);
        if (strlen($content) !== $reference['bytes'] || !hash_equals($reference['sha256'], hash('sha256', $content))) {
            throw new \InvalidArgumentException('The payload reader returned bytes that do not match the payload reference.');
        }
        return $content;
    }

    /** @param array<string,mixed> $artifact @return array<string,mixed> */
    private function materializePlanArtifact(array $artifact, ?PayloadReader $payloadReader): array
    {
        foreach ($artifact['files'] as &$file) {
            if (!isset($file['payload_reference'])) continue;
            if (null === $payloadReader) throw new \InvalidArgumentException('Composition requires a payload reader for referenced staged payloads.');
            $reference = $this->payloadReference($file['payload_reference']);
            if (ArtifactNormalizer::isReferenceBackedBinary($file)) continue;
            $content = self::readPayload($reference, $payloadReader);
            unset($file['payload_reference']);
            if (!empty($file['binary'])) {
                $file['content'] = '';
                $file['content_base64'] = base64_encode($content);
            } else {
                $file['content'] = $content;
            }
        }
        unset($file);
        return $artifact;
    }

    /** @return array<int,array<string,mixed>> */
    private function sharedReductionFiles(array $sharedPlan, ?PayloadReader $payloadReader): array
    {
        if (is_array($sharedPlan['shared_reduction']['files'] ?? null)) {
            return $sharedPlan['shared_reduction']['files'];
        }
        return $this->materializePlanArtifact($sharedPlan['artifact'], $payloadReader)['files'];
    }

    /** @param array<string,mixed> $sharedPlan */
    private function preparedPageAnalysis(array $sharedPlan, ?PayloadReader $payloadReader): PreparedPageAnalysis
    {
        $verified = $this->verifiedWorkerPlan;
        if ($verified !== $sharedPlan || !$this->sameWorkerPlanZeros($sharedPlan)) {
            return new PreparedPageAnalysis($this->sharedReductionFiles($sharedPlan, $payloadReader));
        }
        // Reader-supplied text was checked against the verified plan's digests
        // when it was read, so later batches of that plan can reuse it.
        return $this->workerAnalysis ??= new PreparedPageAnalysis($this->sharedReductionFiles($verified, $payloadReader));
    }

    /** @param array<string,mixed> $hashInput */
    private function planDigest(array $hashInput): string
    {
        return RuntimeDeclarations::hash($hashInput, self::MAX_PLAN_DIGEST_DEPTH);
    }

    /**
     * Drop worker-scoped page analysis. Composition and preparation never read
     * it, and a host that compiles in process composes on the same instance:
     * the memoized shared files, sidecar index and selector pruner would
     * otherwise stay alive on top of composition's own peak.
     */
    private function releaseWorkerAnalysis(): void
    {
        $this->verifiedWorkerPlan = null;
        $this->workerAnalysis = null;
        $this->workerPlanZeroPaths = array();
    }

    /** @param array<string,mixed> $sharedPlan */
    private function verifyWorkerPlan(array $sharedPlan): void
    {
        // A digest string alone is not proof: callers can change a plan without
        // updating it. Compare against the validated value, using PHP's COW
        // fast path when a worker hands back the same array.
        if ($this->verifiedWorkerPlan === $sharedPlan && $this->sameWorkerPlanZeros($sharedPlan)) return;
        $this->releaseWorkerAnalysis();
        $this->assertSharedPlan($sharedPlan);
        $zeroPaths = array();
        if (self::canMemoizeWorkerPlan($sharedPlan, array(), $zeroPaths)) {
            $this->verifiedWorkerPlan = $sharedPlan;
            $this->workerPlanZeroPaths = $zeroPaths;
        }
    }

    /** @param array<mixed> $value @param list<int|string> $path @param list<list<int|string>> $zeroPaths */
    private static function canMemoizeWorkerPlan(array $value, array $path, array &$zeroPaths): bool
    {
        foreach ($value as $key => $item) {
            if (null !== \ReflectionReference::fromArrayElement($value, $key)) return false;
            if (0.0 === $item) $zeroPaths[] = array_merge($path, array($key));
            if (is_array($item) && !self::canMemoizeWorkerPlan($item, array_merge($path, array($key)), $zeroPaths)) return false;
        }
        return true;
    }

    /** @param array<string,mixed> $plan */
    private function sameWorkerPlanZeros(array $plan): bool
    {
        // PHP's strict comparison equates 0.0 and -0.0, but JSON does not.
        foreach ($this->workerPlanZeroPaths as $path) {
            $previous = $this->verifiedWorkerPlan;
            $current = $plan;
            foreach ($path as $key) {
                $previous = $previous[$key];
                $current = $current[$key];
            }
            if (fdiv(1.0, $previous) !== fdiv(1.0, $current)) return false;
        }
        return true;
    }

    /** @param array<string,mixed> $sharedPlan */
    private function assertSharedPlan(array $sharedPlan): void
    {
        if (($sharedPlan['schema'] ?? null) !== self::SHARED_PLAN_SCHEMA) {
            throw new \InvalidArgumentException('A staged shared plan must declare the staged shared plan schema.');
        }
        if (!is_array($sharedPlan['artifact'] ?? null) || !is_array($sharedPlan['artifact']['files'] ?? null)) {
            throw new \InvalidArgumentException('A staged shared plan requires its serialized artifact payload.');
        }
        $filesSource = $sharedPlan['shared_reduction']['files_source'] ?? null;
        $hasFiles = is_array($sharedPlan['shared_reduction']['files'] ?? null) || 'artifact' === $filesSource;
        if (!$hasFiles || !is_array($sharedPlan['shared_reduction']['component_facts'] ?? null) || !is_string($sharedPlan['shared_reduction_digest'] ?? null) || !hash_equals($this->planDigest($sharedPlan['shared_reduction']), $sharedPlan['shared_reduction_digest'])) {
            throw new \InvalidArgumentException('A staged shared plan requires a valid digest-bound shared reduction.');
        }
        if (array_key_exists('glyph_colors', $sharedPlan['shared_reduction'])) {
            $colors = $sharedPlan['shared_reduction']['glyph_colors'];
            if (!is_array($colors)) throw new \InvalidArgumentException('Shared glyph colours must be keyed by raw sha256.');
            foreach ($colors as $hash => $glyph) {
                if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/', $hash) || !is_array($glyph) || !is_string($glyph['color'] ?? null) || !is_bool($glyph['undecodable'] ?? null)) {
                    throw new \InvalidArgumentException('Shared glyph colours require raw sha256 keys and inspection results.');
                }
            }
        }
        if (!$this->compatibleReceiptOptions($sharedPlan['compiler_options'] ?? null)) {
            throw new \InvalidArgumentException('A staged shared plan was prepared with incompatible compiler options.');
        }
        $this->assertPlanDigest(
            $this->sharedPlanDigestInput($sharedPlan),
            $sharedPlan['digest'] ?? null,
            'shared'
        );
    }

    /**
     * Per-plan validity only; cross-plan invariants (page-id uniqueness,
     * path collisions) are enforced by compose().
     *
     * @param array<string,mixed> $pagePlan
     * @param array<string,mixed> $sharedPlan
     */
    private function assertPagePlan(array $pagePlan, array $sharedPlan): void
    {
        if (($pagePlan['schema'] ?? null) !== self::PAGE_PLAN_SCHEMA) {
            throw new \InvalidArgumentException('A staged page plan must declare the staged page plan schema.');
        }
        if (!is_string($pagePlan['page_id'] ?? null) || '' === $pagePlan['page_id']) {
            throw new \InvalidArgumentException('A staged page plan requires a nonblank page id.');
        }
        if (($pagePlan['shared_digest'] ?? null) !== $sharedPlan['digest']) {
            throw new \InvalidArgumentException('A staged page plan must be bound to the supplied shared plan digest.');
        }
        if (!is_array($pagePlan['artifact']['files'] ?? null)) {
            throw new \InvalidArgumentException('A staged page plan requires its serialized artifact payload.');
        }
        if (!$this->compatibleReceiptOptions($pagePlan['compiler_options'] ?? null) || ($pagePlan['output_schema'] ?? null) !== TransformerResult::SCHEMA) {
            throw new \InvalidArgumentException('A staged page plan was prepared with incompatible compiler options or output schema.');
        }
        if (isset($pagePlan['compiled_documents']) && !in_array(($pagePlan['receipt_schema'] ?? null), array(self::COMPACT_RECEIPT_SCHEMA), true)) {
            throw new \InvalidArgumentException('A compiled page plan requires the compiled page receipt schema.');
        }
        $this->assertPlanDigest(
            $this->pagePlanDigestInput($pagePlan),
            $pagePlan['digest'] ?? null,
            'page'
        );
    }

    /** @param array<string,mixed> $pagePlan @return array<string,mixed> */
    private function pagePlanDigestInput(array $pagePlan): array
    {
        $input = array('shared_digest' => $pagePlan['shared_digest'], 'page_id' => $pagePlan['page_id'], 'artifact' => $pagePlan['artifact']);
        if (array_key_exists('layout_geometry_proof', $pagePlan)) $input['layout_geometry_proof'] = $pagePlan['layout_geometry_proof'];
        if (isset($pagePlan['compiled_documents'])) {
            $input['receipt_schema'] = $pagePlan['receipt_schema'] ?? null;
            $input['compiled_documents'] = $pagePlan['compiled_documents'];
            $input['owned_document_paths'] = $pagePlan['owned_document_paths'] ?? null;
            $input['shared_reduction_digest'] = $pagePlan['shared_reduction_digest'] ?? null;
            if ($this->isTerminalReceiptSchema($pagePlan['receipt_schema'] ?? null)) $input['terminal_reduction'] = $pagePlan['terminal_reduction'] ?? null;
        }
        $input['compiler_options'] = $pagePlan['compiler_options'] ?? null;
        $input['output_schema'] = $pagePlan['output_schema'] ?? null;
        return $input;
    }

    /** @param array<string,mixed> $sharedPlan @return array<string,mixed> */
    private function sharedPlanDigestInput(array $sharedPlan): array
    {
        $input = array('artifact' => $sharedPlan['artifact']);
        $input['analysis'] = $sharedPlan['analysis'] ?? null;
        if (isset($sharedPlan['shared_reduction'])) {
            $input['shared_reduction'] = $sharedPlan['shared_reduction'];
            $input['shared_reduction_digest'] = $sharedPlan['shared_reduction_digest'] ?? null;
        }
        $input['compiler_options'] = $sharedPlan['compiler_options'] ?? null;
        return $input;
    }

    /** @return array<string,string> */
    private function receiptCompilerOptions(): array
    {
        return array(
            'compiled_page_schema' => self::COMPACT_RECEIPT_SCHEMA,
            'output_schema' => TransformerResult::SCHEMA,
            // Shared plans name shared text by reference and selector evidence by
            // shared file path; workers from before that change must reject them.
            'shared_text' => 'references',
        );
    }

    /** @param mixed $options */
    private function compatibleReceiptOptions(mixed $options): bool
    {
        return $options === $this->receiptCompilerOptions();
    }

    private function isTerminalReceiptSchema(mixed $schema): bool
    {
        return self::COMPACT_RECEIPT_SCHEMA === $schema;
    }

    /** @param array<string,mixed> $analysis @return list<string|array{file:string}>|null */
    private static function selectorEvidence(array $analysis): ?array
    {
        $evidence = $analysis['site_selector_evidence'] ?? null;
        if (is_array($evidence) && '' !== ($analysis['sidecar_selector_evidence'] ?? '')) $evidence[] = $analysis['sidecar_selector_evidence'];
        return $evidence;
    }

    /** Shared-plan analysis: the normalized shared analysis plus the partition's entry and canonical facts. */
    private function sharedPlanAnalysis(array $normalized, array $partition, string $entryPath, array $artifact): array
    {
        $files = array_merge($normalized['files'], ...array_values($partition['pages']));
        $boxTrees = new BoxTreeIndex($files);
        $analysis = array_merge($this->sharedAnalysis($normalized, array_keys($partition['pages'])), array(
            'site_selector_evidence' => self::selectorEvidenceFileReferences($partition['site_selector_evidence'], $normalized['files']),
            'sidecar_selector_evidence' => $partition['sidecar_selector_evidence'],
            'sidecar_sources' => $partition['sidecar_sources'],
            'entry_path' => $entryPath,
            'generated_asset_root' => '.' === dirname($entryPath) ? '' : trim(dirname($entryPath), '/'),
            'block_namespace' => (new CompanionPluginPayload())->blockNamespace($artifact),
            'source_paths' => $partition['source_paths'],
            'repeated_subtrees' => RepeatedSubtrees::selectors(array_merge(...array_values($partition['pages']))),
            'shared_page_frame' => ArtifactPageCompiler::sharedPageFrame(array_merge(...array_values($partition['pages']))),
            // A listing page often sells nothing itself: its cards link to the
            // product pages that do, which a page worker does not receive.
            'purchase_affordance' => CommerceStructureRecognizer::sourceHasPurchaseAffordance($files, static fn (string $path): array => $boxTrees->forSource($files, $path)),
            // Preserve whole-artifact semantics before synthetic stylesheet
            // occurrence records are introduced by page workers.
            'canonical_source_hash' => $partition['canonical_source_hash'],
            'canonical_bytes' => $partition['canonical_bytes'],
            'canonical_diagnostics' => $partition['canonical_diagnostics'],
            'canonical_rejected_count' => $partition['canonical_rejected_count'],
            'captured_dialogs' => $partition['captured_dialogs'],
            'source_css_bytes' => $partition['source_css_bytes'],
        ), array() === $partition['href_conditions'] ? array() : array('href_conditions' => $partition['href_conditions']));
        // Every page worker needs to know which names the site uses, and
        // reading that out of the evidence costs a worker more than a small
        // page's own conversion.
        $evidence = self::selectorEvidence($analysis);
        if (null !== $evidence) $analysis['site_selector_facts'] = (new PreparedPageAnalysis($normalized['files']))->selectorFacts($evidence);
        return $analysis;
    }

    /**
     * Name a shared file instead of repeating its text: selector evidence is
     * mostly whole capture reports the shared files already carry, and a
     * serialized copy doubled the plan every worker reads. The reports of
     * page-owned documents have no shared file to name; their JSON travels
     * condensed to what the pruner can ask of it.
     *
     * @param list<string> $evidence @param array<int,array<string,mixed>> $files
     * @return list<string|array{file:string}>
     */
    private static function selectorEvidenceFileReferences(array $evidence, array $files): array
    {
        $paths = array();
        foreach ($files as $file) {
            if (is_string($file['content'] ?? null) && '' !== $file['content'] && is_string($file['path'] ?? null)) $paths[hash('sha256', $file['content'])] ??= $file['path'];
        }
        foreach ($evidence as &$text) {
            $path = $paths[hash('sha256', $text)] ?? null;
            if (null !== $path) $text = array('file' => $path);
        }
        unset($text);
        // The small texts lead: a search for a common name then ends before the
        // whole reports. Order never changes what the evidence contains.
        $texts = array_values(array_filter($evidence, 'is_string'));
        return array_merge(UnreachableSelectorPruner::condensedEvidence($texts), array_values(array_filter($evidence, 'is_array')));
    }

    /** @param array<string,mixed> $normalized @return array<string,mixed> */
    private function sharedAnalysis(array $normalized, array $pageIds = array()): array
    {
        $stylesheets = array();
        $sources = array();
        foreach ($normalized['files'] as $file) {
            $path = (string) ($file['path'] ?? '');
            if ('' === $path) continue;
            $sources[] = array('path' => $path, 'kind' => (string) ($file['kind'] ?? ''), 'hash' => (string) ($file['provenance']['hash'] ?? ''));
            if ('css' === ($file['kind'] ?? null)) {
                $stylesheets[] = array('path' => $path, 'media' => (string) ($file['media'] ?? ''), 'hash' => (string) ($file['provenance']['hash'] ?? ''));
            }
        }
        sort($pageIds, SORT_STRING);
        return array('stylesheets' => $stylesheets, 'sources' => $sources, 'page_ids' => $pageIds);
    }

    /** @param array<string,mixed> $hashInput */
    private function assertPlanDigest(array $hashInput, mixed $digest, string $label): void
    {
        if (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/', $digest)) {
            throw new \InvalidArgumentException(sprintf('A staged %s plan requires a sha256 hex digest.', $label));
        }
        if (!hash_equals($this->planDigest($hashInput), $digest)) {
            throw new \InvalidArgumentException(sprintf('The staged %s plan digest does not match its serialized artifact payload.', $label));
        }
    }

    /**
     * Composed plans must not collide on artifact paths: a silent
     * dedupe-rename during the final compile would ship files under an
     * identity no plan's digest ever covered. Uniqueness is checked on the
     * canonical path identity the final compile will use.
     *
     * @param array<int,array<string,mixed>> $files
     */
    private function assertUniqueComposedPaths(array $files): void
    {
        $seenPaths = array();
        foreach ($files as $file) {
            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            if ('' !== $path && isset($seenPaths[$path])) {
                throw new \InvalidArgumentException(sprintf('Composed staged plans collide on artifact path "%s".', $path));
            }
            $seenPaths[$path] = true;
        }
    }

    /** @param array<int,array<string,mixed>> $files @return array<int,string> */
    private function ownedHtmlPaths(array $files, string $pageId): array
    {
        $paths = array();
        foreach ($files as $file) {
            if ('html' === ($file['kind'] ?? null) && !HtmlFragmentIncludes::isTemplatePartFile($file) && $pageId === FileOwnership::of($file)['id']) $paths[] = (string) $file['path'];
        }
        sort($paths, SORT_STRING);
        return $paths;
    }

    /** @param array<int,array<string,mixed>> $files @return array<int,string> */
    private function ownedTransformablePaths(array $files, string $pageId): array
    {
        $paths = array();
        foreach ($files as $file) {
            if (in_array($file['kind'] ?? null, array('html', 'markdown', 'mdx'), true) && !HtmlFragmentIncludes::isTemplatePartFile($file) && $pageId === FileOwnership::of($file)['id']) $paths[] = (string) $file['path'];
        }
        sort($paths, SORT_STRING);
        return $paths;
    }

    /** @param array<int,array<string,mixed>> $rows @param array<int,string> $sourcePaths @return array<int,array<string,mixed>> */
    private static function sortedBySourcePaths(array $rows, array $sourcePaths, string $pathField = 'path'): array
    {
        if (array() === $sourcePaths) return 'path' === $pathField ? ArtifactInput::sortedByPath($rows) : array_values($rows);
        $order = array_flip($sourcePaths);
        $fallback = count($order) * 2;
        $decorated = array();
        foreach (array_values($rows) as $index => $row) {
            $path = (string) ($row[$pathField] ?? '');
            if (isset($order[$path])) {
                $rank = $order[$path] * 2;
            } else {
                $expansionSource = 'path' === $pathField ? (string) ($row['inline_references'][0]['source_path'] ?? '') : '';
                $rank = isset($order[$expansionSource]) ? $order[$expansionSource] * 2 + 1 : $fallback + $index;
            }
            $decorated[] = array('rank' => $rank, 'index' => $index, 'row' => $row);
        }
        usort($decorated, static fn(array $left, array $right): int => $left['rank'] <=> $right['rank'] ?: $left['index'] <=> $right['index']);
        return array_column($decorated, 'row');
    }

    /** @param array<string,array<string,mixed>> $rows @param array<int,string> $sourcePaths @return array<string,array<string,mixed>> */
    private static function orderedMapBySourcePaths(array $rows, array $sourcePaths): array
    {
        $ordered = array();
        foreach ($sourcePaths as $path) if (isset($rows[$path])) $ordered[$path] = $rows[$path];
        foreach ($rows as $path => $row) if (!isset($ordered[$path])) $ordered[$path] = $row;
        return $ordered;
    }

    /** @param array<string,mixed> $partition @param array<string,mixed> $artifact */
    private function compileSharedInlineShellReduction(array $partition, array $artifact, ?PayloadReader $payloadReader = null): array
    {
        $files = array_merge($partition['shared'], ...array_values($partition['pages']));
        $files = self::sortedBySourcePaths($files, $partition['source_paths']);
        // Match whole compilation's linked-stylesheet preparation before
        // shared shell layout and presentation are classified, including its
        // selected fallback HTML when no requested entrypoint exists.
        $entry = ArtifactInput::entryFile($files, $partition['entrypoints']);
        $entryPath = (string) ($entry['path'] ?? '');
        $this->assets->generatedAssetRoot = '.' === dirname($entryPath) ? '' : trim(dirname($entryPath), '/');
        $previousReader = $this->assets->glyphPayloadReader;
        $this->assets->glyphPayloadReader = $payloadReader;
        $this->assets->indexFiles($files);
        $this->pages->sidecarReader = $payloadReader;
        $this->pages->resetSourceEvidence();
        $this->pages->destinationBlockSupports = TransformOptions::destinationBlockSupports($artifact);
        $this->pages->sourceUrl = RouteLinks::sourceUrl(array($artifact['provenance'] ?? null));
        try {
            return $this->pages->compileSharedInlineShells($files, $entryPath, (new CompanionPluginPayload())->blockNamespace($artifact));
        } finally {
            $this->pages->resetSourceEvidence();
            $this->pages->sidecarReader = null;
            $this->assets->glyphPayloadReader = $previousReader;
        }
    }
}
