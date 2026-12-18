<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ChromeJournal\ChromeJournalStore;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CoreHtmlFallbackEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\BlockCompilationOutput;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CatalogProductEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Css\AuthorCascadeLayerOrder;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgSanitizer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentIdentityException;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ValidationException;
use DOMElement;
use DOMXPath;

/**
 * Compilation of source pages and shared inline shells.
 *
 * @internal
 */
final class ArtifactPageCompiler
{
    public CssRuleTreeCache $cssRuleTrees;

    public ?HtmlTransformerAnalysisCache $htmlTransformerAnalysisCache = null;

    /** Observational only: excludes receipt cache hits. */
    public int $htmlDocumentTransformCount = 0;

    /** Whether the artifact offers a purchase affordance; decided once per compile. */
    private ?bool $sourceHasPurchaseAffordance = null;

    /** @var array<string,mixed> Optional normalized proof for the current artifact. */
    public array $layoutGeometryProof = array();

    /** @var list<string> {@see RepeatedSubtrees} of the artifact being compiled. */
    public array $repeatedSubtrees = array();

    public ?ChromeJournalStore $chromeJournals = null;

    /** Counts shared inline shell conversions, not page conversions. */
    private int $sharedShellCompilationCount = 0;

    /** @param null|\Closure(string,string):void $beforeDocumentTransform */
    public function __construct(
        private readonly ArtifactFileIndex $fileIndex,
        private readonly RuntimeScriptSelectors $runtimeSelectors,
        private readonly ArtifactAssets $assets,
        private readonly ArtifactStylesheets $stylesheets,
        private readonly bool $cacheHtmlAnalysis,
        private readonly ?\Closure $beforeDocumentTransform
    ) {
        $this->cssRuleTrees = new CssRuleTreeCache();
    }

    public function resetForArtifact(): void
    {
        $this->sourceHasPurchaseAffordance = null;
        $this->htmlTransformerAnalysisCache = $this->cacheHtmlAnalysis ? new HtmlTransformerAnalysisCache() : null;
    }

    public function sourceHasPurchaseAffordance(array $files): bool
    {
        return $this->sourceHasPurchaseAffordance ??= \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer::sourceHasPurchaseAffordance($files, static fn (string $path): array => self::boxTreeForSource($files, $path));
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array{blocks: array<int, array<string, mixed>>, serialized_blocks: string, diagnostics: array<int, array<string, mixed>>, fallbacks: array<int, array<string, mixed>>, assets: array<int, array<string, mixed>>, runtime_islands: array<int, array<string, mixed>>, generated_blocks: array<int, array<string, mixed>>, gutenberg_gaps: array<int, array<string, mixed>>, interaction_candidates: array<int, array<string, mixed>>, superseded_selectors: array<int, string>, author_stylesheet_projections: array<int, array<string, mixed>>, runtime_script_projections: array<int, array<string, mixed>>, shell_artifacts: array<int, array<string, mixed>>, core_html_fallback_evidence: array<string, mixed>, document_root_markers: array<int, string>}
     */
    public function compileEntryBlocks(string $html, string $entryPath, array $files, string $generatedBlockNamespace = '', array $runtimeDeclarations = array()): array
    {
        $result = $this->compileHtmlDocumentBlocks($html, $entryPath, $files, 'artifact-entry', $generatedBlockNamespace, true, $runtimeDeclarations);

        return array(
            'blocks'            => $result['blocks'],
            'serialized_blocks' => $result['serialized_blocks'],
            'diagnostics'       => $result['diagnostics'],
            'fallbacks'         => $result['fallbacks'],
            'assets'            => $result['assets'],
            'runtime_islands'   => $result['runtime_islands'],
            'generated_blocks'  => $result['generated_blocks'],
            'gutenberg_gaps'    => $result['gutenberg_gaps'],
            'interaction_candidates' => $result['interaction_candidates'],
            'superseded_selectors' => $result['superseded_selectors'],
            'author_stylesheet_projections' => $result['author_stylesheet_projections'],
            'runtime_script_projections' => $result['runtime_script_projections'],
            'shell_artifacts' => $result['shell_artifacts'],
            'core_html_fallback_evidence' => $result['core_html_fallback_evidence'],
            'runtime_block_paths' => $result['runtime_block_paths'],
            'visual_block_paths' => $result['visual_block_paths'],
            'editability_report' => $result['editability_report'],
            'responsive_counterpart_contracts' => $result['responsive_counterpart_contracts'],
            'reusable_components' => $result['reusable_components'],
            'layout_geometry_proof' => $result['layout_geometry_proof'],
            'document_root_markers' => $result['document_root_markers'],
            'design_usage' => $result['design_usage'],
        );
    }

    public function compileHtmlDocumentBlocks(string $html, string $sourcePath, array $files, string $sourceScope, string $generatedBlockNamespace = '', bool $extractGlobalShell = false, array $runtimeDeclarations = array(), int $globalShellContextDepth = 0): array
    {
        return $this->cssRuleTrees->runPage(fn () => $this->compileHtmlDocumentBlocksWithCssRuleTrees($html, $sourcePath, $files, $sourceScope, $generatedBlockNamespace, $extractGlobalShell, $runtimeDeclarations, $globalShellContextDepth));
    }

    private function compileHtmlDocumentBlocksWithCssRuleTrees(string $html, string $sourcePath, array $files, string $sourceScope, string $generatedBlockNamespace, bool $extractGlobalShell, array $runtimeDeclarations, int $globalShellContextDepth): array
    {
        ++$this->htmlDocumentTransformCount;
        if ( '' === trim($html) ) {
            return array(
                'blocks'            => array(),
                'serialized_blocks' => '',
                'diagnostics'       => array(),
                'fallbacks'         => array(),
                'assets'            => array(),
                'runtime_islands'   => array(),
                'generated_blocks'  => array(),
                'gutenberg_gaps'    => array(),
                'interaction_candidates' => array(),
                'superseded_selectors' => array(),
                'author_stylesheet_projections' => array(),
                'runtime_script_projections' => array(),
                'shell_artifacts' => array(),
                'core_html_fallback_evidence' => CoreHtmlFallbackEvidence::fromBlocks(array(), array(), array()),
                'document_root_markers' => array(),
                'design_usage' => array(),
                'reusable_components' => array(),
                'runtime_block_paths' => array(),
                'visual_block_paths' => array(),
                'editability_report' => null,
                'responsive_counterpart_contracts' => array(),
                'layout_geometry_proof' => array(),
            );
        }

        $themePreferenceOwnership = $this->themePreferenceOwnershipForSource($runtimeDeclarations, $sourcePath);
        $stylesheetAssets = $this->stylesheets->stylesheetAssetsForSource($html, $sourcePath, $files, true);
        $stylesheetPayloads = $this->stylesheets->linkedStylesheetPayloads($stylesheetAssets, $sourcePath, $files);
        $layerOrderCss = implode("\n", array_map(fn(array $stylesheet): string => $this->stylesheets->stylesheetOccurrenceContent($stylesheet, $files), $stylesheetAssets));
        $analysisCache = $this->cacheHtmlAnalysis
            ? $this->htmlTransformerAnalysisCache ??= new HtmlTransformerAnalysisCache()
            : new HtmlTransformerAnalysisCache();
        $runtimeDomSelectors = $this->runtimeSelectors->runtimeDomSelectors($html, $sourcePath, $files);
        $runtimeProjectionSelectors = $this->runtimeSelectors->runtimeProjectionSelectors($html, $sourcePath, $files);
        $runtimeProjectionScriptAssets = $this->assets->runtimeProjectionScriptAssetsForSource($html, $sourcePath, $files);
        foreach ($themePreferenceOwnership as $ownership) {
            $ownerPath = $ownership['runtime_script_path'] ?? null;
            if (!is_string($ownerPath) || array_filter($runtimeProjectionScriptAssets, static fn(array $asset): bool => $ownerPath === ($asset['path'] ?? null))) continue;
            $ownerAsset = null;
            foreach ($files as $file) if ($ownerPath === ($file['path'] ?? null) && is_string($file['content'] ?? null)) { $ownerAsset = $file; break; }
            if (is_array($ownerAsset) && hash('sha256', $ownerAsset['content']) === ($ownership['runtime_script_sha256'] ?? null)) {
                // The capture declaration binds this browser-observed asset even
                // when a static snapshot has intentionally omitted the source
                // app's script tag before compilation. The asset is analysis
                // evidence only; it is not re-enqueued into the generated page.
                $runtimeProjectionScriptAssets[] = array('path' => $ownerPath, 'content' => $ownerAsset['content']);
            } elseif (is_string($ownership['runtime_script_content'] ?? null)
                && hash('sha256', $ownership['runtime_script_content']) === ($ownership['runtime_script_sha256'] ?? null)) {
                // SSI's inert-script policy can remove executable source files
                // before compilation. The canonical browser evidence retains
                // the exact bounded bytes needed for analysis without reviving
                // the source script in the imported page.
                $runtimeProjectionScriptAssets[] = array('path' => $ownerPath, 'content' => $ownership['runtime_script_content']);
            }
        }
        if (null !== $this->beforeDocumentTransform) {
            ($this->beforeDocumentTransform)($sourcePath, $sourceScope);
        }
        $result = (new HtmlTransformer(analysisCache: $analysisCache))->transform($this->safeHtmlDocumentHtml($html, $sourcePath, $files), array(
            'source'                    => $sourcePath,
            'source_scope'              => $sourceScope,
            'native_document_context'   => true,
            'site_selector_pruner'      => preg_match('/<html\b/i', $html) ? $this->stylesheets->siteSelectorPruner($files) : null,
            'source_has_purchase_affordance' => $this->sourceHasPurchaseAffordance($files),
            // Product evidence for card recognition: the caller's declared catalog.
            'catalog_products'          => CatalogProductEvidence::optionFromRuntimeDeclarations($runtimeDeclarations),
            'declarative_state_html'    => $html,
            'structured_data'           => $this->documentStructuredData($sourcePath, $files),
            'static_css'                => trim(implode("\n", array_column($stylesheetPayloads, 'content'))),
            'stylesheet_payloads'       => $stylesheetPayloads,
            // Rule analysis reads each occurrence with its imports expanded in
            // place, conditions attached; projections keep the authored bytes.
            'author_stylesheet_assets'  => $this->stylesheets->authorStylesheetAssetsWithImports($stylesheetAssets, $files),
            'author_layer_order'        => (new AuthorCascadeLayerOrder())->statement($layerOrderCss),
            'shared_stylesheet_paths'   => FileOwnership::sharedStylesheetPaths($files),
            'skip_author_stylesheet_materialization' => true,
            'asset_metadata'            => $this->assets->assetMetadataForSource($sourcePath, $files, $html),
            'runtime_script_metadata'   => $this->assets->runtimeScriptMetadataForSource($html, $sourcePath, $files),
            'runtime_dom_selectors'     => $runtimeDomSelectors,
            'runtime_behavioral_selectors' => $runtimeDomSelectors,
            'runtime_projection_selectors' => $runtimeProjectionSelectors,
            'runtime_projection_script_assets' => $runtimeProjectionScriptAssets,
            'theme_preference_ownership' => $themePreferenceOwnership,
            'runtime_canvas_selectors'  => $this->runtimeSelectors->runtimeCanvasSelectors($html, $sourcePath, $files),
            'generated_block_namespace' => $generatedBlockNamespace,
            'generated_asset_root'       => $this->assets->generatedAssetRoot,
            'extract_global_shell'       => $extractGlobalShell,
            'global_shell_context_depth' => $globalShellContextDepth,
            'chrome_journal'             => null !== $this->chromeJournals && array() !== $this->repeatedSubtrees && in_array($sourceScope, array('artifact-entry', 'artifact-document'), true)
                ? array('selectors' => $this->repeatedSubtrees, 'store' => $this->chromeJournals)
                : null,
            // A shared shell's projection joins every page's stylesheet, where
            // a rule it left unprojected would bypass the page's projection.
            'project_only_matched_author_rules' => 'artifact-shared-shell' === $sourceScope,
            'layout_geometry_proof'      => $this->layoutGeometryProofForSource($files, $sourcePath),
            'box_tree'                   => self::boxTreeForSource($files, $sourcePath),
        ));
        $blockCompilationOutput = $result->blockCompilationOutput;
        if (!$blockCompilationOutput instanceof BlockCompilationOutput) {
            throw new \LogicException('HTML compilation must provide BlockCompilationOutput.');
        }

        return array(
            'step_timings'      => $result->metrics['step_timings'] ?? array(),
            'blocks'            => $result->blocks,
            'serialized_blocks' => $result->serializedBlocks,
            'diagnostics'       => array_merge($result->diagnostics, $this->stylesheets->takeImportDiagnostics()),
            'fallbacks'         => $result->fallbacks,
            'core_html_fallback_evidence' => $blockCompilationOutput->coreHtmlFallbackEvidence,
            'runtime_block_paths' => $blockCompilationOutput->runtimeBlockPaths,
            'visual_block_paths' => $blockCompilationOutput->visualBlockPaths,
            'editability_report' => $blockCompilationOutput->editabilityReport,
            'responsive_counterpart_contracts' => $blockCompilationOutput->responsiveCounterpartContracts,
            'layout_geometry_proof' => $blockCompilationOutput->layoutGeometryProof,
            'reusable_components' => $blockCompilationOutput->reusableComponents,
            'assets'            => $result->assets,
            'runtime_islands'   => InlineScriptIslands::withInlineScripts(
                $blockCompilationOutput->runtimeIslands,
                $sourcePath,
                $files
            ),
            'generated_blocks'  => $blockCompilationOutput->generatedBlocks,
            'gutenberg_gaps'    => $blockCompilationOutput->gutenbergGaps,
            'interaction_candidates' => $blockCompilationOutput->interactionCandidates,
            'superseded_selectors' => array_values(array_filter(
                $blockCompilationOutput->supersededSelectors,
                static fn (mixed $selector): bool => is_string($selector) && '' !== $selector
            )),
            'author_stylesheet_projections' => $blockCompilationOutput->authorStylesheetProjections,
            'runtime_script_projections' => $blockCompilationOutput->runtimeScriptProjections,
            'shell_artifacts' => $blockCompilationOutput->shellArtifacts,
            'document_root_markers' => $blockCompilationOutput->documentRootMarkers,
            'design_usage' => $blockCompilationOutput->designUsage,
        );
    }

    /**
     * The route's box-tree evidence for wrapper folds and the purchase-affordance
     * visibility check (ADR 0006): the `box-tree/**.json` sidecar whose
     * `source_path` names this document and whose
     * `source_hash` is the SHA-256 of the document's original artifact
     * bytes. That digest is taken once, at intake, before any normalizer or
     * projector re-serializes the document ({@see BoxTree::INTAKE_HASH_FIELD});
     * the bytes compiled here may differ, but node ids are attributes and
     * survive, and an element a projector creates has no id and stays
     * load-bearing. A sidecar whose `scriptless_source_hash` matches the
     * intake bytes' {@see BoxTree::scriptlessHash()} binds too: a host's
     * client-script policy removed only markup that has no box. v2 and v3
     * sidecars read through {@see BoxTree::read()}.
     * Missing, stale, ambiguous or malformed evidence yields none, and the
     * route converts as without it.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, mixed>
     */
    private static function boxTreeForSource(array $files, string $sourcePath): array
    {
        $digests = array(BoxTree::INTAKE_HASH_FIELD => 'source_hash', BoxTree::INTAKE_SCRIPTLESS_HASH_FIELD => BoxTree::SCRIPTLESS_HASH_KEY);
        $intake = array();
        foreach ($files as $file) {
            if ($sourcePath !== ($file['path'] ?? null) || 'html' !== ($file['kind'] ?? null)) continue;
            foreach ($digests as $field => $key) {
                if (is_string($file[$field] ?? null) && '' !== $file[$field]) $intake[$key] = $file[$field];
            }
        }
        if (array() === $intake) return array();
        $found = array();
        foreach ($files as $file) {
            if (!BoxTree::isSidecarPath((string) ($file['path'] ?? '')) || !is_string($file['content'] ?? null)) continue;
            if (strlen($file['content']) > BoxTree::MAX_BYTES) continue;
            // Read the binding before decoding the whole tree.
            $named = array_filter($intake, static fn (string $hash): bool => str_contains($file['content'], $hash) || str_contains($file['content'], strtoupper($hash)));
            if (array() === $named) continue;
            $tree = BoxTree::read(json_decode($file['content'], true));
            if (null === $tree || $sourcePath !== ($tree['source_path'] ?? null)) continue;
            $bound = false;
            foreach ($named as $key => $hash) {
                if (is_string($tree[$key] ?? null) && hash_equals($hash, strtolower($tree[$key]))) $bound = true;
            }
            if (!$bound) continue;
            $found[] = $tree;
        }
        return 1 === count($found) ? $found[0] : array();
    }

    private function layoutGeometryProofForSource(array $files, string $sourcePath): array
    {
        foreach ($files as $file) {
            if ($sourcePath !== ($file['path'] ?? null) || 'html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null)) continue;
            $proof = is_array($file['layout_geometry_proof'] ?? null) ? $file['layout_geometry_proof'] : $this->layoutGeometryProof;
            $structure = null;
            $reductions = array_values(array_filter($proof['reductions'] ?? array(), static function (mixed $reduction) use ($sourcePath, $file, &$structure): bool {
                return is_array($reduction) && $sourcePath === ($reduction['source_path'] ?? null) && LayoutGeometryProof::boundTo($reduction, $file['content'], $structure);
            }));
            return array() === $reductions ? array() : array('schema' => LayoutGeometryProof::SCHEMA, 'reductions' => $reductions);
        }
        return array();
    }

    /**
     * @param array<int, array<string, mixed>> $files
     */
    /** @return array<int,mixed> JSON-LD records an inert script policy moved into document metadata. */
    private function documentStructuredData(string $sourcePath, array $files): array
    {
        foreach ($files as $file) {
            if ($sourcePath === ($file['path'] ?? null) && is_array($file['metadata']['structured_data'] ?? null)) return $file['metadata']['structured_data'];
        }
        return array();
    }

    private function safeHtmlDocumentHtml(string $html, string $entryPath, array $files): string
    {
        $html = $this->withoutMaterializedScriptTags($html, $entryPath, $files);
        $html = $this->withoutMaterializedStyleTags($html, $entryPath, $files);
        $html = $this->withInlinedSvgSpriteSymbols($html, $entryPath, $files);
        if ( ! array_filter($files, static fn (array $file): bool => 'image/svg+xml' === ($file['mime_type'] ?? '')) ) {
            return $html;
        }
        $parts = array();
        $offset = 0;
        foreach ( HtmlTagScanner::scan($html, 'img') as $image ) {
            $src = HtmlTagScanner::attribute($image['attributes'], 'src');
            $asset = '' !== $src ? $this->fileIndex->findAssetByHtmlReference($src, $entryPath, $files) : null;
            if ( is_array($asset) && ! $this->assets->isSafeImageAsset($asset) ) {
                $parts[] = substr($html, $offset, $image['offset'] - $offset);
                $offset = $image['end_offset'];
            }
        }
        if ( array() === $parts ) {
            return $html;
        }
        $parts[] = substr($html, $offset);
        return implode('', $parts);
    }

    /**
     * An SVG `<use>` that names a symbol in a sprite file shipped with the
     * artifact (`href="/icons.svg#mail"`) renders that symbol in the source.
     * Copy each referenced symbol, and the definitions it references in turn,
     * into a hidden sprite in the document and point the `<use>` at the local
     * copy, so the icon survives as same-document artwork.
     *
     * @param array<int, array<string, mixed>> $files
     */
    private function withInlinedSvgSpriteSymbols(string $html, string $entryPath, array $files): string
    {
        if ( ! preg_match('/<use\b[^>]*\s(?:xlink:)?href\s*=\s*["\'][^"\'#]+#/i', $html) ) {
            return $html;
        }

        $sprites = array();
        $definitions = array();
        $html = preg_replace_callback('/(<use\b[^>]*?\s(?:xlink:)?href\s*=\s*)(["\'])([^"\'#]+)#([^"\']+)\2/i', function (array $match) use ($entryPath, $files, &$sprites, &$definitions): string {
            $path = html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5);
            if ( ! array_key_exists($path, $sprites) ) {
                $asset = $this->fileIndex->findAssetByHtmlReference($path, $entryPath, $files);
                $content = is_array($asset) && 'image/svg+xml' === ($asset['mime_type'] ?? '') ? (string) ($asset['content'] ?? '') : '';
                $sprite = SvgSanitizer::parse($content);
                $sprites[$path] = null !== $sprite && SvgSanitizer::accepts($sprite) ? new DOMXPath($sprite) : null;
            }
            $xpath = $sprites[$path];
            $id = html_entity_decode($match[4], ENT_QUOTES | ENT_HTML5);
            if ( ! $xpath instanceof DOMXPath || ! $this->collectSvgSpriteDefinition($xpath, $id, $definitions) ) {
                return $match[0];
            }

            return $match[1] . $match[2] . '#' . htmlspecialchars($id, ENT_QUOTES) . $match[2];
        }, $html) ?? $html;
        if ( array() === $definitions ) {
            return $html;
        }

        // One <defs> per definition, so an icon copies only what it uses.
        $sprite = SvgSanitizer::markup('<svg xmlns:xlink="http://www.w3.org/1999/xlink" aria-hidden="true" style="display:none"><defs>' . implode('</defs><defs>', $definitions) . '</defs></svg>');
        $count = 0;
        $html = preg_replace_callback('/<body\b[^>]*>/i', static fn (array $body): string => $body[0] . $sprite, $html, 1, $count) ?? $html;

        return $count > 0 ? $html : $sprite . $html;
    }

    /** @param array<string, string> $definitions */
    private function collectSvgSpriteDefinition(DOMXPath $xpath, string $id, array &$definitions): bool
    {
        if ( isset($definitions[$id]) ) {
            return true;
        }
        $nodes = '' === $id || str_contains($id, '"') ? false : $xpath->query('//*[@id="' . $id . '"]');
        $node = false !== $nodes ? $nodes->item(0) : null;
        if ( ! $node instanceof DOMElement ) {
            return false;
        }
        $definitions[$id] = SvgSanitizer::fromElement($node);
        preg_match_all('/\burl\(\s*["\']?#([^\s"\')]+)|\bhref\s*=\s*["\']#([^"\']+)/i', $definitions[$id], $references, PREG_SET_ORDER);
        foreach ( $references as $reference ) {
            $this->collectSvgSpriteDefinition($xpath, '' !== $reference[1] ? $reference[1] : $reference[2], $definitions);
        }

        return true;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     */
    private function withoutMaterializedScriptTags(string $html, string $entryPath, array $files): string
    {
        $scriptIndex = 0;
        $hasDeclaredScriptFiles = false;
        foreach ( $files as $file ) {
            if ( is_array($file) && 'inline-script' !== ($file['source'] ?? '') && ArtifactFileIndex::isMaterializedScriptAsset($file) ) {
                $hasDeclaredScriptFiles = true;
                break;
            }
        }

        return preg_replace_callback('/<script\b([^>]*)>(.*?)<\/script>/is', function (array $matches) use ($entryPath, $files, $hasDeclaredScriptFiles, &$scriptIndex): string {
            ++$scriptIndex;
            $src = HtmlTagScanner::attribute((string) $matches[1], 'src');
            if ( '' !== $src ) {
                $asset = $this->fileIndex->findAssetByHtmlReference($src, $entryPath, $files);
                if ( ! is_array($asset) || ! ArtifactFileIndex::isMaterializedScriptAsset($asset) ) {
                    return $hasDeclaredScriptFiles ? (string) $matches[0] : '';
                }

                return '';
            }

            $asset = $this->assets->findInlineScriptAsset($entryPath, $scriptIndex, $files);
            if ( ! is_array($asset) ) {
                return $hasDeclaredScriptFiles ? (string) $matches[0] : '';
            }

            return '';
        }, $html) ?? $html;
    }

    /**
     * Inline CSS is materialized as a stylesheet asset during normalization.
     * Remove only styles backed by that asset before block conversion so CSS is
     * not also classified as unsupported body content.
     *
     * @param array<int, array<string, mixed>> $files
     */
    private function withoutMaterializedStyleTags(string $html, string $entryPath, array $files): string
    {
        $files = ArtifactNormalizer::inlineOccurrences($files);
        $styleIndex = 0;
        return preg_replace_callback('/<style\b([^>]*)>(.*?)<\/style>/is', function (array $matches) use ($entryPath, $files, &$styleIndex): string {
            $attributes = (string) $matches[1];
            if ( ! StyleTagScanner::isCssType(HtmlTagScanner::attribute($attributes, 'type')) || '' === trim((string) $matches[2]) ) {
                return (string) $matches[0];
            }

            ++$styleIndex;
            foreach ( $files as $file ) {
                if ( 'inline-style' === ($file['source'] ?? '') && $entryPath === ($file['source_path'] ?? '') && $styleIndex === (int) ($file['stylesheet_index'] ?? 0) && 'css' === ($file['kind'] ?? '') ) {
                    return '';
                }
            }

            return (string) $matches[0];
        }, $html) ?? $html;
    }

    /**
     * Compile non-entry HTML documents once so their stylesheet projections are
     * available before theme assets are materialized.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, array<string, mixed>>
     */
    public function compileHtmlSourceDocuments(array $files, string $entryPath, string $generatedBlockNamespace = '', array $runtimeDeclarations = array(), array &$omittedPages = array()): array
    {
        $documents = array();
        foreach ( $files as $file ) {
            if ( 'html' !== ($file['kind'] ?? '') || HtmlFragmentIncludes::isTemplatePartFile($file) ) {
                continue;
            }
            $path = (string) ($file['path'] ?? '');
            if ( '' === $path || $entryPath === $path ) {
                continue;
            }
            // Stylesheet occurrence records are per-document: a stylesheet this
            // page links but the entry page does not has no record in the
            // entry-annotated file set and would be dropped from its cascade.
            // Staged compilation annotates each page from its own source; the
            // whole-artifact driver does the same so both see one conversion.
            $documentFiles = $files;
            $this->assets->indexFiles($documentFiles);
            try {
                $documents[$path] = $this->compileHtmlDocumentBlocks((string) ($file['content'] ?? ''), $path, $documentFiles, 'artifact-document', $generatedBlockNamespace, true, $runtimeDeclarations);
            } catch ( \InvalidArgumentException $error ) {
                $omittedPages[$path] = self::omittedPageOrRethrow($path, $error);
            }
        }
        $this->assets->indexFiles($files);
        return $documents;
    }

    /** @param array<int,array<string,mixed>> $runtimeDeclarations @return array<int,array<string,mixed>> */
    private function themePreferenceOwnershipForSource(array $runtimeDeclarations, string $sourcePath): array
    {
        foreach ($runtimeDeclarations as $declaration) {
            if (ThemePreferenceOwnership::DECLARATION_KIND !== ($declaration['kind'] ?? null)
                || ThemePreferenceOwnership::DECLARATION_TYPE !== ($declaration['type'] ?? null)
                || $sourcePath !== ($declaration['source_path'] ?? null)) continue;
            $ownership = $declaration['payload']['ownership'] ?? null;
            if (!is_array($ownership) || $sourcePath !== ($ownership['source_path'] ?? null)) return array();
            return array($ownership);
        }
        return array();
    }

    private static function withoutBoxTreeNodeIds(string $markup): string
    {
        return preg_replace('/\s' . preg_quote(\Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::NODE_ATTRIBUTE, '/') . '="[^"]*"/', '', $markup) ?? $markup;
    }

    private function membersSharingLandmarkStyles(array $members, string $area, int|string $variant, array $files, string $entryPath): array
    {
        $counts = array();
        $loaded = array();
        foreach ($members as $path => $document) {
            // Only the landmark's own `id` attributes; `data-*-id` values (capture node ids) are not selectors.
            preg_match_all('/(?<![\w-])id="([^"]+)"/', (string) $document['rows'][$area][$variant]['markup'], $idMatches);
            $head = preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $document['content'], $headMatch) ? $headMatch[1] : '';
            preg_match_all('/<(?:link\b[^>]*|style\b[^>]*>.*?<\/style)\s*>/is', $head, $styleMatches);
            $loaded[$path] = array();
            // Capture node ids on head elements are route-local evidence.
            foreach (array_unique(array_map(self::withoutBoxTreeNodeIds(...), $styleMatches[0])) as $style) {
                $href = preg_match('/^<link\b[^>]*\bhref="([^"]+)"/i', $style, $hrefMatch) ? (string) strtok(html_entity_decode($hrefMatch[1]), '?#') : null;
                // Root-relative hrefs resolve from the site root, the entry's directory.
                $css = null === $href ? $style : (string) ($this->fileIndex->findAssetByHtmlReference($href, str_starts_with($href, '/') ? $entryPath : (string) $path, $files)['content'] ?? '');
                foreach (array_unique($idMatches[1]) as $id) {
                    if (str_contains($css, $id)) { $loaded[$path][$style] = true; $counts[$style] = ($counts[$style] ?? 0) + 1; break; }
                }
            }
        }
        $shared = array_keys(array_filter($counts, static fn(int $count): bool => 2 * $count > count($members)));
        $conforming = array_filter($members, static fn(string $path): bool => array() === array_diff_key(array_flip($shared), $loaded[$path]), ARRAY_FILTER_USE_KEY);
        $sharing = $conforming;
        return array($conforming, $sharing);
    }

    /**
     * Compile route-shared nested shell landmarks in isolation so generated
     * support classes and CSS are canonical rather than page-seeded.
     *
     * @param array<int,array<string,mixed>> $files
     * @return array{artifacts:array<int,array<string,mixed>>,assets:array<int,array<string,mixed>>,author_stylesheet_projections:array<int,array<string,mixed>>,runtime_script_projections:array<int,array<string,mixed>>}
     */
    public function compileSharedInlineShells(array $files, string $entryPath, string $generatedBlockNamespace): array
    {
        $documents = array();
        foreach ($files as $file) {
            if ('html' !== ($file['kind'] ?? null) || HtmlFragmentIncludes::isTemplatePartFile($file) || !is_string($file['content'] ?? null) || '' === trim($file['content'])) continue;
            $dom = HtmlSerialization::parseDocument((string) $file['content']);
            $rows = array('header' => array(), 'footer' => array());
            $body = $dom->getElementsByTagName('body')->item(0);
            if (!$body instanceof \DOMElement) continue;
            $walk = static function (\DOMElement $parent, bool $insideContent = false) use (&$walk, &$rows, $dom): void {
                foreach ($parent->childNodes as $child) {
                    if (!$child instanceof \DOMElement) continue;
                    $tag = strtolower($child->tagName);
                    $content = $insideContent || in_array($tag, array('main', 'article', 'section', 'aside'), true);
                    $area = ShellLandmarkPolicy::landmarkKind($tag, trim($child->getAttribute('role')));
                    if (!$content && isset($rows[$area])) {
                        $markup = $dom->saveHTML($child);
                        if (is_string($markup) && '' !== $markup) $rows[$area][] = array('markup' => $markup, 'identity' => SourceShells::identity($markup), 'context' => SourceShells::ancestorContext($child));
                    }
                    $walk($child, $content);
                }
            };
            $walk($body);
            foreach ($rows as &$areaRows) foreach ($areaRows as &$row) {
                $row['source_identity'] = 'markup:' . hash('sha256', \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity::markup($row['identity']));
                // Include provenance describes transport, not a different shell.
                // An expanded include and identical inline markup must share the
                // same compilation group and its canonical support assets.
            }
            unset($areaRows, $row);
            // Shared stylesheet comparison must not see route-specific capture IDs.
            $documents[(string) $file['path']] = array('content' => $dom->documentElement instanceof DOMElement ? SourceDom::outerHtml($dom->documentElement) : (string) $file['content'], 'rows' => $rows);
        }
        if (count($documents) < 2) return array('artifacts' => array(), 'assets' => array(), 'author_stylesheet_projections' => array(), 'runtime_script_projections' => array());

        $artifacts = array();
        $assets = array();
        $generatedBlocks = array();
        $authorStylesheetProjections = array();
        $runtimeScriptProjections = array();
        foreach (array('header', 'footer') as $area) {
            $groups = array();
            foreach ($documents as $path => $document) {
                foreach ($document['rows'][$area] as $variant => $row) {
                    $groups[$variant][$row['source_identity']][$path] = $document;
                }
            }
            foreach ($groups as $variant => $variantGroups) foreach ($variantGroups as $sourceIdentity => $members) {
                // A member whose landmark styles come from another stylesheet
                // renders it under other rules and keeps its own copy, unless
                // its observed geometry proves it renders alike. Either way the
                // stylesheets most members load alone shape the shared shell.
                [$styleMembers, $members] = $this->membersSharingLandmarkStyles($members, $area, $variant, $files, $entryPath);
                if (count($members) < 2 || array() === $styleMembers) continue;
                $sourcePath = isset($styleMembers[$entryPath]) ? $entryPath : (string) array_key_first($styleMembers);
                // Identity excludes capture-only entrance state, but the emitted
                // part must retain it. Prefer a member that observed entrances,
                // even when the entry route was too short to trigger them.
                $canonicalSource = $members[$sourcePath]['rows'][$area][$variant]['markup'];
                $evidenceSourcePath = $sourcePath;
                foreach ($styleMembers as $memberPath => $member) {
                    $candidate = $member['rows'][$area][$variant]['markup'];
                    if (SourceShells::evidenceCount($candidate) > SourceShells::evidenceCount($canonicalSource)) {
                        $canonicalSource = $candidate;
                        $evidenceSourcePath = $memberPath;
                    }
                }
                $canonicalMarkup = SourceShells::identity($canonicalSource, false);
                $head = preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $members[$sourcePath]['content'], $headMatch) ? $headMatch[1] : '';
                // A route-only stylesheet must not seed the shared part, even
                // when that route is the entrypoint. Only style sources common
                // to this source group shape the shell; carried CSS stays local.
                $memberContents = array_map(static fn(array $document): string => self::withoutBoxTreeNodeIds($document['content']), $styleMembers);
                $head = preg_replace_callback('/<(?:link\b[^>]*|style\b[^>]*>.*?<\/style)\s*>/is', static function (array $match) use ($memberContents): string {
                    $style = self::withoutBoxTreeNodeIds($match[0]);
                    foreach ($memberContents as $content) {
                        if (!str_contains($content, $style)) return '';
                    }
                    return $match[0];
                }, $head) ?? $head;
                // The landmark keeps the ancestor context its members share, so
                // author rules scoped by an ancestor (`#app .button`, inherited
                // custom properties) resolve as they do on every member page.
                // Member-specific ancestor attributes are dropped like route-only
                // stylesheets, keeping the shell canonical rather than page-seeded.
                $context = SourceShells::sharedAncestorContext(array_map(static fn(array $member): array => $member['rows'][$area][$variant]['context'], $styleMembers));
                $open = ''; $close = '';
                foreach (array_slice($context, 2) as $ancestor) { $open .= '<' . $ancestor['tag'] . SourceShells::attributes($ancestor['attributes']) . '>'; $close = '</' . $ancestor['tag'] . '>' . $close; }
                $synthetic = '<!doctype html><html' . SourceShells::attributes($context[0]['attributes'] ?? array()) . '><head>' . $head . '</head><body' . SourceShells::attributes($context[1]['attributes'] ?? array()) . '>' . $open . $canonicalMarkup . $close . '</body></html>';
                ++$this->sharedShellCompilationCount;
                $compiled = $this->compileHtmlDocumentBlocks($synthetic, $evidenceSourcePath, $files, 'artifact-shared-shell', $generatedBlockNamespace, true, array(), max(0, count($context) - 2));
                $generatedBlocks = array_merge($generatedBlocks, $compiled['generated_blocks'] ?? array());
                $shell = current(array_filter($compiled['shell_artifacts'], static fn(array $candidate): bool => $area === ($candidate['area'] ?? null)));
                if (!is_array($shell)) continue;
                $slug = 1 === count($groups) ? $area : $area . '-' . ($variant + 1);
                if (count($variantGroups) > 1) $slug .= '-' . substr(hash('sha256', $sourceIdentity), 0, 12);
                $artifacts[] = array_merge($shell, array(
                    'slug' => $slug,
                    'source_path' => $sourcePath . '#' . $slug,
                    'source_paths' => array_keys($members),
                    'source_hash' => hash('sha256', $canonicalMarkup),
                    'variant' => $variant + 1,
                    'placement' => array('kind' => 'inline_shared_shell', 'source_path' => 'wordpress-site-plan/shared/' . $slug, 'source_paths' => array_keys($members), 'variant' => $variant + 1, 'equal_source_identity' => true, 'evidence_source_path' => $evidenceSourcePath),
                ));
                foreach ($compiled['assets'] as $asset) {
                    if (!is_array($asset)) continue;
                    $asset['compilation'] = array('scope' => 'shared', 'source_paths' => array_keys($members));
                    $assets[] = $asset;
                }
                // Keep site-wide reconciliation (including richtext reset
                // exclusions) unless the synthetic ancestors carry state that
                // is not common to every route. Other landmark identities still
                // count: sharing markup is not evidence of sharing route state.
                $siteContexts = array();
                foreach ($documents as $document) {
                    $siteContexts[] = $document['rows'][$area][$variant]['context'] ?? array();
                }
                $siteContext = SourceShells::sharedAncestorContext($siteContexts);
                $contextMatches = null;
                if ($context !== $siteContext) {
                    $siteOpen = ''; $siteClose = '';
                    foreach (array_slice($siteContext, 2) as $ancestor) { $siteOpen .= '<' . $ancestor['tag'] . SourceShells::attributes($ancestor['attributes']) . '>'; $siteClose = '</' . $ancestor['tag'] . '>' . $siteClose; }
                    $siteSynthetic = '<!doctype html><html' . SourceShells::attributes($siteContext[0]['attributes'] ?? array()) . '><head>' . $head . '</head><body' . SourceShells::attributes($siteContext[1]['attributes'] ?? array()) . '>' . $siteOpen . $canonicalMarkup . $siteClose . '</body></html>';
                    $contextMatches = new \Automattic\BlocksEngine\PhpTransformer\Css\RouteSelectorMatchIndex(array(
                        'member' => HtmlSerialization::parseDocument($synthetic),
                        'site' => HtmlSerialization::parseDocument($siteSynthetic),
                    ));
                }
                foreach ($compiled['author_stylesheet_projections'] as $projection) {
                    // Only scope stylesheets whose projection actually depends
                    // on the additional member context, not unrelated resets.
                    if (null !== $contextMatches && $this->sharedShellStylesheetDependsOnContext($projection, $synthetic, $sourcePath, $files, $contextMatches)) $projection['member_owners'] = array_keys($members);
                    $authorStylesheetProjections[] = $projection;
                }
                $runtimeScriptProjections = array_merge($runtimeScriptProjections, $compiled['runtime_script_projections']);
            }
        }
        return array(
            'artifacts' => $artifacts,
            'assets' => $assets,
            'generated_blocks' => $generatedBlocks,
            'author_stylesheet_projections' => $authorStylesheetProjections,
            'runtime_script_projections' => $runtimeScriptProjections,
        );
    }

    /**
     * Compare rule reachability in the two source contexts, not a second block
     * compilation. Visit the original stylesheet (including imports): projected
     * selectors may already have replaced the ancestor with a generated marker.
     * The existing selector index handles functional selectors and interaction
     * states; no declarations or cascade are resolved here.
     */
    private function sharedShellStylesheetDependsOnContext(array $projection, string $html, string $sourcePath, array $files, \Automattic\BlocksEngine\PhpTransformer\Css\RouteSelectorMatchIndex $matches): bool
    {
        $depends = false;
        $transformer = new CssStylesheetTransformer();
        $assets = $this->stylesheets->authorStylesheetAssetsWithImports($this->stylesheets->stylesheetAssetsForSource($html, $sourcePath, $files, true), $files);
        foreach ($assets as $asset) {
            if (($asset['path'] ?? null) !== $projection['path']) continue;
            $transformer->visitStyleRules($asset['content'], static function (string $prelude) use ($matches, &$depends): void {
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                    $member = $matches->matchedElements($selector, 'member');
                    $site = $matches->matchedElements($selector, 'site');
                    // An arm the index cannot evaluate cannot disprove context dependence.
                    if (null === $member || null === $site || count($member) !== count($site)) $depends = true;
                }
            });
        }
        return $depends;
    }

    public function htmlDocumentBlockMarkup(string $html): string
    {
        if ( '' === trim($html) ) {
            return '';
        }

        $result = ( new HtmlTransformer() )->transform($html, array(
            'source'       => 'html-document',
            'source_scope' => 'artifact-document',
        ))->toArray();

        return isset($result['serialized_blocks']) && is_scalar($result['serialized_blocks']) ? trim((string) $result['serialized_blocks']) : '';
    }

    /**
     * A non-entrypoint page that fails to convert is a representability limit of
     * that page, not of the site: it is dropped and named, and the rest compiles.
     * Identity and plan-validation failures are integrity violations and keep
     * failing the compile, as does everything that is not an
     * InvalidArgumentException (LogicException, runtime and engine errors).
     *
     * @return array{source_path:string,reason_code:string,message:string}
     */
    public static function omittedPageOrRethrow(string $sourcePath, \InvalidArgumentException $error): array
    {
        if ($error instanceof DocumentIdentityException || $error instanceof ValidationException) {
            throw $error;
        }
        return array(
            'source_path' => $sourcePath,
            'reason_code' => ArtifactCompiler::PAGE_OMITTED_REASON_CODE,
            'message' => mb_strcut($error->getMessage(), 0, 256, 'UTF-8'),
        );
    }

    /**
     * Shared shells were classified across every page before one was dropped; a
     * dropped page is no longer a source of them.
     *
     * @param array<string,mixed> $compilation
     * @param array<int,string> $omittedPaths
     * @return array<string,mixed>
     */
    public function withoutOmittedInlineShellSources(array $compilation, array $omittedPaths): array
    {
        $keep = static fn(mixed $paths): mixed => is_array($paths) ? array_values(array_diff($paths, $omittedPaths)) : $paths;
        foreach ($compilation['artifacts'] ?? array() as $index => $artifact) {
            if (is_array($artifact['source_paths'] ?? null)) $compilation['artifacts'][$index]['source_paths'] = $keep($artifact['source_paths']);
            if (is_array($artifact['placement']['source_paths'] ?? null)) $compilation['artifacts'][$index]['placement']['source_paths'] = $keep($artifact['placement']['source_paths']);
        }
        return $compilation;
    }
}
