<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\TransformOptions;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformationOptions;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\GeneratedBlockRegistry;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackEmitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\GeneratedSupportStylesheetState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutGeometryState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\PresentationResolutionCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\BoxTreeWrapperEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperRefusalLedger;
use DOMElement;

/**
 * Mutable data accumulated while converting one HTML document.
 *
 * A fresh session is installed for every transform so a reused transformer
 * retains only its immutable collaborators and shared analysis cache.
 */
final class HtmlTransformerSession
{
    private readonly TransformationEvidenceState $transformationEvidenceState;
    private readonly TransformationProvenanceState $transformationProvenanceState;
    private readonly RuntimeBehaviorState $runtimeBehaviorState;
    private readonly NavigationProjectionState $navigationProjectionState;
    private readonly SourceTargetProjectionState $sourceTargetProjectionState;
    private readonly RuntimeDomState $runtimeDomState;
    private readonly ReusableComponentState $reusableComponentState;
    private ?GeneratedBlockRegistry $generatedBlockRegistry = null;
    private ?AssetMaterializationState $assetMaterializationState = null;
    private RuntimeSelectorState $runtimeSelectorState;
    private ?AuthorStyleAnalysis $authorStyleAnalysis = null;
    private readonly AuthorSelectorProjectionState $authorSelectorProjectionState;
    private readonly GeneratedSupportStylesheetState $generatedSupportStylesheetState;
    private bool $preserveShellLandmarks = false;
    private bool $fallbackReductionMode = false;
    private bool $sharedChromePaired = false;
    /** @var array<string, list<string>> {@see TransformOptions::destinationBlockSupports()} */
    private array $destinationBlockSupports = array();
    private string $sourcePath = '';
    private string $sourceRootTheme = '';
    private bool $sourceIsPage = false;
    /** @var list<string> */
    private array $declaredDocumentHosts = array();
    /** @var \SplObjectStorage<DOMElement, string>|null Captured `data-blocks-engine-capture-glyph-color` values keyed by glyph element. */
    private ?\SplObjectStorage $capturedGlyphColors = null;
    /** @var \SplObjectStorage<DOMElement, array{open: bool, svg: DOMElement}>|null */
    private ?\SplObjectStorage $capturedDisclosureIcons = null;

    /** @var \SplObjectStorage<DOMElement, array{open: list<string>, focus: list<string>}>|null */
    private ?\SplObjectStorage $capturedDisclosureClasses = null;
    /** @var \SplObjectStorage<DOMElement, array{action: string, mediaToken: string}>|null */
    private ?\SplObjectStorage $capturedButtonActions = null;
    private readonly PresentationResolutionCache $presentationResolutionCache;
    private readonly SourceStyleResolutionState $sourceStyleResolutionState;
    private ?LayoutGeometryState $layoutGeometryState = null;
    private ?BoxTreeWrapperEvidence $boxTreeWrapperEvidence = null;
    private readonly WrapperRefusalLedger $wrapperRefusalLedger;
    private readonly FallbackEmitter $fallbackEmitter;

    private bool $compilesSharedShell = false;

    public function __construct(Runtime $runtime, SourceElementDescription $sourceElementDescription)
    {
        $this->reusableComponentState = new ReusableComponentState();
        $this->presentationResolutionCache = new PresentationResolutionCache();
        $this->sourceStyleResolutionState = new SourceStyleResolutionState();
        $this->runtimeDomState = new RuntimeDomState();
        $this->authorSelectorProjectionState = new AuthorSelectorProjectionState();
        $this->fallbackEmitter = new FallbackEmitter($runtime, $sourceElementDescription, $this->reusableComponentState, $this->authorSelectorProjectionState);
        $this->generatedSupportStylesheetState = new GeneratedSupportStylesheetState();
        $this->transformationProvenanceState = new TransformationProvenanceState();
        $this->transformationEvidenceState = new TransformationEvidenceState();
        $this->runtimeBehaviorState = new RuntimeBehaviorState();
        $this->navigationProjectionState = new NavigationProjectionState();
        $this->sourceTargetProjectionState = new SourceTargetProjectionState();
        $this->runtimeSelectorState = new RuntimeSelectorState(array(), array(), array());
        $this->wrapperRefusalLedger = new WrapperRefusalLedger();
    }

    public function installAuthorStyleAnalysis(AuthorStyleAnalysis $analysis): void
    {
        $this->authorStyleAnalysis = $analysis;
        $this->authorSelectorProjectionState->installAuthorStyles($analysis);
    }

    /** Forget the document's style analysis and matches once it is converted. */
    public function release(): void
    {
        $this->sourceStyleResolutionState->invalidateSelectorMatches();
        $this->authorStyleAnalysis = null;
        $this->authorSelectorProjectionState->releaseAuthorStyles();
    }

    public function authorStyleAnalysis(): AuthorStyleAnalysis
    {
        return $this->authorStyleAnalysis
            ?? throw new \LogicException('Author styles have not been prepared for this transform.');
    }

    public function authorStyleRuleCandidates(DOMElement $element, ?CssSelectorMatchCache $selectorCache = null): array
    {
        $index = $this->authorStyleAnalysis()->styleRuleCandidateIndex();
        $selectorCache ??= $this->sourceStyleResolutionState()->selectorMatchCache;
        return $selectorCache->styleRuleCandidates($element, 'author-rules', $index);
    }

    /** Candidates for callers that match the original selector, without rewriting its subject. */
    public function authorStyleMatchCandidates(DOMElement $element): array
    {
        return $this->sourceStyleResolutionState()->selectorMatchCache->styleRuleCandidates(
            $element,
            'author-structural',
            $this->authorStyleAnalysis()->styleRuleMatchIndex()
        );
    }

    public function installLayoutGeometryState(LayoutGeometryState $state): void
    {
        $this->layoutGeometryState = $state;
    }

    public function layoutGeometryState(): LayoutGeometryState
    {
        return $this->layoutGeometryState
            ?? throw new \LogicException('Layout geometry state has not been prepared for this transform.');
    }

    /** Box-tree evidence for this route; empty when the import carries none. */
    public function boxTreeWrapperEvidence(): BoxTreeWrapperEvidence
    {
        return $this->boxTreeWrapperEvidence ??= new BoxTreeWrapperEvidence();
    }

    /** Why each single-child wrapper of this route was kept (#8239). */
    public function wrapperRefusalLedger(): WrapperRefusalLedger
    {
        return $this->wrapperRefusalLedger;
    }

    public function installGeneratedBlockRegistry(GeneratedBlockRegistry $registry): void
    {
        $this->generatedBlockRegistry = $registry;
    }

    public function requireGeneratedBlockRegistry(): GeneratedBlockRegistry
    {
        return $this->generatedBlockRegistry
            ?? throw new \LogicException('Generated block registry has not been prepared for this transform.');
    }

    public function generatedBlockRegistry(): ?GeneratedBlockRegistry
    {
        return $this->generatedBlockRegistry;
    }

    public function installAssetMaterializationState(AssetMaterializationState $state): void
    {
        $this->assetMaterializationState = $state;
    }

    public function hasAssetMaterializationState(): bool
    {
        return null !== $this->assetMaterializationState;
    }

    public function assetMaterializationState(): AssetMaterializationState
    {
        return $this->assetMaterializationState
            ?? throw new \LogicException('Asset materialization state has not been prepared for this transform.');
    }

    public function runtimeDomState(): RuntimeDomState
    {
        return $this->runtimeDomState;
    }

    public function installRuntimeSelectorState(RuntimeSelectorState $state): void
    {
        $this->runtimeSelectorState = $state;
    }

    public function runtimeSelectorState(): RuntimeSelectorState
    {
        return $this->runtimeSelectorState;
    }

    public function sourceStyleResolutionState(): SourceStyleResolutionState
    {
        return $this->sourceStyleResolutionState;
    }

    public function reusableComponentState(): ReusableComponentState
    {
        return $this->reusableComponentState;
    }

    public function authorSelectorProjectionState(): AuthorSelectorProjectionState
    {
        return $this->authorSelectorProjectionState;
    }

    public function generatedSupportStylesheetState(): GeneratedSupportStylesheetState
    {
        return $this->generatedSupportStylesheetState;
    }

    public function transformationProvenanceState(): TransformationProvenanceState
    {
        return $this->transformationProvenanceState;
    }

    public function transformationEvidenceState(): TransformationEvidenceState
    {
        return $this->transformationEvidenceState;
    }

    public function runtimeBehaviorState(): RuntimeBehaviorState
    {
        return $this->runtimeBehaviorState;
    }

    /** Records a native disclosure root and supersedes the local-disclosure runtime selectors inside it. */
    public function rememberNativeDisclosure(DOMElement $root): void
    {
        $this->runtimeBehaviorState->rememberNativeDisclosureRoot($root->getNodePath() ?? '');
        foreach ( array_merge(array( $root ), iterator_to_array($root->getElementsByTagName('*'), false)) as $node ) {
            if ( $node instanceof DOMElement && 'true' === strtolower($node->getAttribute(CaptureEvidence::LOCAL_DISCLOSURE)) ) {
                $this->runtimeSelectorState()->supersede('[' . CaptureEvidence::LOCAL_DISCLOSURE . ']');
                if ( '' !== $node->getAttribute('id') ) {
                    $this->runtimeSelectorState()->supersede('#' . $node->getAttribute('id'));
                }
            }
        }
    }

    /** Records the tab controls of the first tablist inside a native tabs root. */
    public function rememberNativeTabControls(DOMElement $tabsRoot): void
    {
        foreach ( $tabsRoot->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || 'tablist' !== SourceDom::role($child) ) {
                continue;
            }
            foreach ( $child->getElementsByTagName('*') as $candidate ) {
                if ( $candidate instanceof DOMElement && 'tab' === SourceDom::role($candidate) ) {
                    $this->runtimeBehaviorState->rememberNativeTabControl($candidate->getNodePath() ?? '');
                }
            }
            break;
        }
    }

    public function navigationProjectionState(): NavigationProjectionState
    {
        return $this->navigationProjectionState;
    }

    public function sourceTargetProjectionState(): SourceTargetProjectionState
    {
        return $this->sourceTargetProjectionState;
    }

    /** Artifact path of the document being compiled, for example `website/about/index.html`. */
    public function installSourcePath(string $sourcePath): void
    {
        $this->sourcePath = $sourcePath;
    }

    public function sourcePath(): string
    {
        return $this->sourcePath;
    }

    /**
     * Facts the source document declares outside its body.
     *
     * @param string $rootTheme Theme class (`dark` or `light`) on the source `<html>`, or empty.
     * @param list<string> $declaredHosts Hosts the source document declares as its own.
     * @param bool $isPage Whether the source is a page rather than a bare fragment, which cannot tell what styles its elements.
     */
    public function installSourceDocument(string $rootTheme, array $declaredHosts, bool $isPage): void
    {
        $this->sourceIsPage = $isPage;
        $this->sourceRootTheme = $rootTheme;
        $this->declaredDocumentHosts = $declaredHosts;
    }

    public function sourceIsPage(): bool
    {
        return $this->sourceIsPage;
    }

    public function sourceRootTheme(): string
    {
        return $this->sourceRootTheme;
    }

    /** @return list<string> */
    public function declaredDocumentHosts(): array
    {
        return $this->declaredDocumentHosts;
    }

    /** @param \SplObjectStorage<DOMElement, string> $colors */
    public function installCapturedGlyphColors(\SplObjectStorage $colors): void
    {
        $this->capturedGlyphColors = $colors;
    }

    /** Captured rendered colour of a glyph element, or empty when there is none. */
    public function capturedGlyphColor(DOMElement $glyph): string
    {
        return null !== $this->capturedGlyphColors && isset($this->capturedGlyphColors[$glyph]) ? $this->capturedGlyphColors[$glyph] : '';
    }

    /** @param \SplObjectStorage<DOMElement, array{open: bool, svg: DOMElement}> $icons */
    public function installCapturedDisclosureIcons(\SplObjectStorage $icons): void
    {
        $this->capturedDisclosureIcons = $icons;
    }

    /** @param \SplObjectStorage<DOMElement, array{open: list<string>, focus: list<string>}> $classes */
    public function installCapturedDisclosureClasses(\SplObjectStorage $classes): void
    {
        $this->capturedDisclosureClasses = $classes;
    }

    /**
     * The classes a disclosure control was observed to have only while its panel is open, and only while it holds the focus.
     *
     * @return array{open: list<string>, focus: list<string>}
     */
    public function capturedDisclosureClasses(DOMElement $control): array
    {
        return null !== $this->capturedDisclosureClasses && isset($this->capturedDisclosureClasses[$control]) ? $this->capturedDisclosureClasses[$control] : array( 'open' => array(), 'focus' => array() );
    }

    /**
     * The icon observed in place of a disclosure control's own icon, and whether the open or the closed state shows it.
     *
     * @return array{open: bool, svg: DOMElement}|null
     */
    public function capturedDisclosureIcon(DOMElement $svg): ?array
    {
        return null !== $this->capturedDisclosureIcons && isset($this->capturedDisclosureIcons[$svg]) ? $this->capturedDisclosureIcons[$svg] : null;
    }

    /** @param \SplObjectStorage<DOMElement, array{action: string, mediaToken: string}> $actions */
    public function installCapturedButtonActions(\SplObjectStorage $actions): void
    {
        $this->capturedButtonActions = $actions;
    }

    /** @return array{action: string, mediaToken: string}|null */
    public function capturedButtonAction(DOMElement $button): ?array
    {
        return $this->capturedButtonActions[$button] ?? null;
    }

    public function configurePolicy(bool $preserveShellLandmarks, bool $fallbackReductionMode): void
    {
        $this->preserveShellLandmarks = $preserveShellLandmarks;
        $this->fallbackReductionMode = $fallbackReductionMode;
    }

    public function preservesShellLandmarks(): bool
    {
        return $this->preserveShellLandmarks;
    }

    /** Whether no shared chrome is left to pair, so a device variant holding a landmark no longer needs its shell. */
    public function sharedChromeIsPaired(): bool
    {
        return $this->sharedChromePaired;
    }

    public function usesFallbackReductionMode(): bool
    {
        return $this->fallbackReductionMode;
    }

    /** @return array<string, list<string>> */
    public function destinationBlockSupports(): array
    {
        return $this->destinationBlockSupports;
    }

    public function presentationResolutionCache(): PresentationResolutionCache
    {
        return $this->presentationResolutionCache;
    }

    public function fallbackEmitter(): FallbackEmitter
    {
        return $this->fallbackEmitter;
    }

    /**
     * Install the per-transform state read from transform options: provenance,
     * generated block registry, asset materialization, policy, runtime
     * behavior and selector evidence, source path, and layout geometry proof.
     *
     * @param array<string, mixed> $options
     */

    /**
     * The state element conversion writes, by name, for a chrome journal to
     * record and replay. Author style analysis replays through its marker
     * allocations; style resolution, presentation caches and the fallback
     * emitter are derived from the document, not written by conversion.
     *
     * @return array<string,object>
     */
    public function journaledStates(): array
    {
        return array_filter(array(
            'transformationEvidenceState' => $this->transformationEvidenceState,
            'transformationProvenanceState' => $this->transformationProvenanceState,
            'runtimeBehaviorState' => $this->runtimeBehaviorState,
            'navigationProjectionState' => $this->navigationProjectionState,
            'sourceTargetProjectionState' => $this->sourceTargetProjectionState,
            'runtimeDomState' => $this->runtimeDomState,
            'reusableComponentState' => $this->reusableComponentState,
            'generatedBlockRegistry' => $this->generatedBlockRegistry,
            'assetMaterializationState' => $this->assetMaterializationState,
            'runtimeSelectorState' => $this->runtimeSelectorState,
            'authorSelectorProjectionState' => $this->authorSelectorProjectionState,
            'generatedSupportStylesheetState' => $this->generatedSupportStylesheetState,
            'layoutGeometryState' => $this->layoutGeometryState,
        ));
    }

    /**
     * Whether the document is a landmark compiled apart from its pages. Its
     * styles join every page, whose other elements it cannot see.
     */
    public function compilesSharedShell(): bool
    {
        return $this->compilesSharedShell;
    }

    public function installTransformOptions(array $options): void
    {
        $this->compilesSharedShell = 'artifact-shared-shell' === ($options['source_scope'] ?? '');
        $this->transformationProvenanceState()->installFallback(TransformationOptions::provenance($options));
        $this->installGeneratedBlockRegistry(new GeneratedBlockRegistry(TransformOptions::generatedBlockNamespaceFromOptions($options)));
        $this->installAssetMaterializationState(new AssetMaterializationState(
            trim((string) ($options['generated_asset_root'] ?? ''), '/'),
            TransformOptions::assetMetadataFromOptions($options)
        ));
        $this->destinationBlockSupports = TransformOptions::destinationBlockSupports($options);
        $this->configurePolicy(! empty($options['extract_global_shell']), ! empty($options['fallback_reduction_mode']));
        // Only an artifact compile pairs shared chrome after conversion; a
        // standalone document or fragment has none left to pair.
        $this->sharedChromePaired = (bool) ($options['shared_chrome_paired']
            ?? ! ( array_key_exists('extract_global_shell', $options) || str_starts_with((string) ($options['source_scope'] ?? ''), 'artifact-') ));
        $this->runtimeBehaviorState()->installRuntimeScriptMetadata(TransformOptions::runtimeScriptMetadataFromOptions($options));
        $this->runtimeBehaviorState()->installRuntimeProjectionScriptAssets(
            ArrayField::array($options, 'runtime_projection_script_assets')
        );
        $this->runtimeBehaviorState()->installThemePreferenceOwnership(
            ArrayField::array($options, 'theme_preference_ownership')
        );
        $this->installSourcePath((string) ($options['source'] ?? 'html'));
        $this->installRuntimeSelectorState(new RuntimeSelectorState(
            TransformOptions::runtimeSelectorsFromOptions($options, 'runtime_dom_selectors'),
            TransformOptions::runtimeSelectorsFromOptions($options, 'runtime_behavioral_selectors'),
            TransformOptions::runtimeSelectorsFromOptions($options, 'runtime_canvas_selectors'),
            is_array($options['runtime_motion_names'] ?? null) ? array_values(array_filter($options['runtime_motion_names'], is_string(...))) : null,
            is_array($options['runtime_custom_properties'] ?? null) ? array_values(array_filter($options['runtime_custom_properties'], is_string(...))) : null
        ));
        $this->boxTreeWrapperEvidence = new BoxTreeWrapperEvidence(ArrayField::array($options, 'box_tree'), ArrayField::array($options, 'state_box_trees'));
        $this->wrapperRefusalLedger->reset();
        $this->installLayoutGeometryState(new LayoutGeometryState(
            is_array($options['layout_geometry_proof']['reductions'] ?? null) ? $options['layout_geometry_proof']['reductions'] : array()
        ));
    }
}
