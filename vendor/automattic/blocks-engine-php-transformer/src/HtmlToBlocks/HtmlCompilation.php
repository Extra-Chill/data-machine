<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ChromeJournal\ChromeJournal;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ChromeJournal\ChromeJournalStore;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssNestingFlattener;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CaptureReplayScripts;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\Contract\BlockCompilationOutput;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\ConversionFindingContract;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityReport;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CommentTextRunBoundaries;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CoreBlockCapabilityMatrix;
use Automattic\BlocksEngine\PhpTransformer\Contract\CoreHtmlFallbackEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformationOptions;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredCarouselBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredMarqueeRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CustomBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\DescriptionListBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\VisualIframeBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolutionContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\IntrinsicVisualMediaHeight;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StateColorOwnership;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StaticClassPromotions;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EmptyElementFootprint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EngineSupportCss;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DesignUsageCollector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\HostBlockGapEncoder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextInlinePolicy;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\DeviceLineBreaks;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextStylingHookNormalizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CapturedDialogConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CapturedChoiceGroupConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CapturedListboxConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CapturedSelectableSetConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CapturedCollectionConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CustomElementRuntimeDependency;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ElementConversionPrelude;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InertScaffoldingSuppressor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\NativeGetFormControlConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\PhrasingSvgConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ProjectedNavigationConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ScrollStateConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CopyToClipboardConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ThemeToggleConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ButtonElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ButtonElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ButtonLinkDispatchContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ButtonLinkDispatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\AuthoredFormControlBlockConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\AuthoredMotionMarkerConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormControlMetadataBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\TableAttributesBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\LinkWrapperPropagator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormCompositionPlanner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormDispatchContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormDispatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormFallbackFindingBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormFallbackFindingContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FigureElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FigureElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FlowContainerElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FlowContainerElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ListElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ListElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ListStructure;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\MediaDispatchElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\MediaDispatchElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\OrderedElementConverterRegistry;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\PatternElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\QuoteElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\DescriptionListElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\DescriptionListElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\MetadataGridConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\DetailsElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\DetailsElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\SvgElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\SvgElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\SvgTextRunLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InlineContentElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InlineContentElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormRuntimeRequirementAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormRuntimeIslandRecorder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\NativeGetFormBlockBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormSuccessPanelMetadataBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ReadableFormControlBlockConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ReadableFormBlockBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\PseudoFormAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeResourceElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\TableElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\TableElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\UnsupportedElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\UnsupportedElementRecorder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperCoalescer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RichTextElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RichTextElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\SearchBlockConversionContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\SearchBlockConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\LoginBlockConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\TextLeafElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\TextLeafElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\BlockBindingBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\CommerceFallbackReporter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackDiagnostic;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\GutenbergGaps;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\InteractionFallbackReporter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CoverPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ButtonPatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CodeWindowPatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\DetailsPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ColumnsPatternContext;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\SchemaProductEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\LogoPatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\MarkupPatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\MediaPatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ParameterTablePattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternRecognizerRegistry;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ProbeBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\QuotePatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorSemanticContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorSemanticPreparer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleRuleProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStylesheetMaterialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStylesheetProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationStyleProjectionContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationStyleProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NativeButtonChrome;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\GeneratedBlockStyleProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DisclosureControlPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ImageDimensionResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjectionContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjectionFacts;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SocialSourceStyleProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StylesheetAnalysisComposer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StylesheetAssetStage;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\BackgroundImageExtractor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedNavigationPanels;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedOverflowMenu;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DeclarativeCounterMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DefaultCommentAttributes;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DomHelpersTrait;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorLayoutOwnership;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NonRenderedMetadata;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\HeadMetadataReport;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceProvenance;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleSuppressionContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleSuppressor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\OwnSaveShapeInverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedDisclosureIcon;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedGlyphColor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\QuirksModeSource;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\RuntimeScriptProjections;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceInterItemSpaces;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\TransformOptions;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ImageUrlResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgMaterializer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMElement;
use DOMNode;

/** Run-scoped compiler for one HTML document. */
final class HtmlCompilation extends SourceBlockCreator implements RichTextInlinePolicy, PatternTreeConverter, Elements\AuthorLayoutLowering
{
    use DomHelpersTrait;

    private readonly AuthorLayoutOwnership $authorLayoutOwnership;
    private readonly Elements\LayoutTableLowering $layoutTables;

    /** Author CSS visible to the document, captured once per transform for element-dispatch checks. */
    private string $documentAuthorCss = '';

    /** @var array<string, list<string>> Engine classes per capture node id, from the rule match table. */
    private array $ruleMatchClasses = array();

    /** @var array<string, string> Compiled resting arm => original selector, from the rule match table. */
    private array $ruleMatchSources = array();

    /**
     * Reference viewport width (px) for resolving responsive image constraints
     * (aspect-ratio/object-fit) to the single value WordPress' core/image carries.
     * min-width @media overrides at or below this width may win over the base rule.
     */
    private const DESKTOP_REFERENCE_WIDTH = 1440;

    /**
     * Tag-only script selectors that must keep their native DOM shape when a
     * first-party runtime binds directly to them.
     *
     * @var array<int, string>
     */
    private const RUNTIME_TAG_SELECTORS = array( 'button', 'input', 'select', 'textarea', 'ul', 'ol', 'li', 'span', 'menu', 'menuitem' );

    private readonly BlockFactory $blockFactory;
    private readonly TableAttributesBuilder $tableAttributesBuilder;
    private readonly Elements\LinkedIconTextRowLowering $linkedIconTextRows;

    private readonly BlockMaterializer $blockMaterializer;

    private readonly TableClassificationPolicy $tableClassificationPolicy;

    private readonly PatternRecognizerRegistry $patternRecognizers;

    private const MAX_SPECULATIVE_ELEMENT_VISITS = 4096;
    private int $speculativeConversionDepth = 0;
    private int $speculativeElementVisits = 0;

    private function canSpeculate(): bool
    {
        return $this->speculativeConversionDepth < 2 && $this->speculativeElementVisits < self::MAX_SPECULATIVE_ELEMENT_VISITS;
    }

    /** @var \SplObjectStorage<DOMElement,true>|null */
    private ?\SplObjectStorage $declinedCovers = null;

    private readonly StyleResolver $styleResolver;
    private readonly SourceInterItemSpaces $sourceInterItemSpaces;
    private ?IntrinsicVisualMediaHeight $intrinsicVisualMediaHeight = null;
    private readonly ImageUrlResolver $imageUrls;
    private readonly ImageDimensionResolver $imageDimensions;
    private readonly Elements\ImageLowering $imageLowering;
    private ?Elements\FillLayerImageLowering $fillLayerImages = null;
    private ?Elements\OverlaidImageLinkLowering $overlaidImageLinks = null;
    private readonly EmptyElementFootprint $emptyElementFootprint;

    private readonly SourceBlockAttributeProjector $sourceBlockAttributeProjector;

    private readonly StylesheetAnalysisComposer $stylesheetAnalysisComposer;

    private readonly StylesheetAssetStage $stylesheetAssetStage;

    private readonly AuthorSelectorSemanticPreparer $authorSelectorSemanticPreparer;

    private readonly AuthorStylesheetProjector $authorStylesheetProjector;

    private readonly NavigationStyleProjector $navigationStyleProjector;

    private readonly SvgMaterializer $svgMaterializer;

    private readonly RichTextMaterializer $richTextMaterializer;
    private readonly RichTextStylingHookNormalizer $richTextStylingHooks;
    private readonly Style\SourceElementVisibility $sourceVisibility;
    private readonly Elements\StandaloneBreakLowering $standaloneBreaks;
    private readonly Elements\InlineFlowLowering $inlineFlows;
    private readonly AuthoredMarqueeRecognizer $authoredMarqueeRecognizer;

    private readonly NavigationToggleSuppressor $navigationToggleSuppressor;

    private readonly RuntimeIslandAnalyzer $runtimeIslands;
    private ?Elements\HiddenDisclosures $hiddenDisclosures = null;
    private readonly Elements\GeneratedComponentLowering $generatedComponents;
    private readonly Elements\LayoutShellLowering $layoutShells;
    private readonly Elements\SyntheticImageFigureFlow $syntheticImageFigureFlow;
    private readonly Support\SourceDocumentEnvelope $documentEnvelope;
    private readonly Support\GeneratedComponentCandidates $generatedComponentCandidates;
    private readonly Elements\AnchorLowering $anchors;
    private readonly Elements\RenderNeutralElements $renderNeutral;
    private readonly Elements\EmptyInlineGeometryLowering $emptyInlineGeometry;
    private readonly Elements\CustomWrapperConventions $wrapperConventions;
    private readonly Diagnostics\FallbackReconciliation $fallbackReconciliation;
    private readonly Elements\GlobalShellArtifacts $globalShellArtifacts;
    private readonly Elements\ParagraphImageUnwrapping $paragraphImages;
    private readonly Elements\TextlessMediaLowering $textlessMedia;
    private readonly Elements\EmptyVisualRetentionPolicy $emptyVisualRetention;
    private readonly Elements\AuthorLayoutBlockLowering $authorLayout;
    private readonly Elements\StructuralRichTextContainerLowering $structuralRichTextContainers;
    private readonly SourceProvenance $sourceProvenance;

    private readonly FormRuntimeIslandRecorder $formRuntimeIslandRecorder;

    private readonly InteractionFallbackReporter $interactionFallbackReporter;

    private readonly AuthoredFormControlBlockConverter $authoredFormControlBlockConverter;

    /** @var list<DOMElement> Neutral convention instances retained as author selector hooks. */
    private array $retainedCustomWrapperHooks = array();

    private readonly ElementConversionPrelude $elementPrelude;
    private readonly InertScaffoldingSuppressor $inertScaffolding;
    private ?Diagnostics\ScriptHookEvidence $scriptHooks = null;
    private ?Elements\ScriptHookSlotConverter $scriptHookSlots = null;
    /** Element conversion steps, in dispatch order. */
    private readonly OrderedElementConverterRegistry $elementConverters;

    private readonly WrapperCoalescer $wrapperCoalescer;

    /** Converts the page's repeated subtrees through the site's journals. */
    private ?ChromeJournal $chromeJournal = null;

    private readonly UnsupportedElementRecorder $unsupportedRecorder;

    private readonly PatternContext $patternContext;

    private readonly PatternContext $patternProbeContext;

    private readonly ProjectedNavigationConverter $projectedNavigation;

    private readonly SourceElementClassifier $sourceElementClassifier;

    private readonly SourceElementDescription $sourceElementDescription;
    private readonly CommerceFallbackReporter $commerceReporter;
    private readonly Diagnostics\FallbackBindingFinalizer $fallbackBindings;
    private readonly NavigationBlockNormalizer $navigationBlockNormalizer;

    private readonly Diagnostics\CompilationValidation $validation;

    private readonly ReusableComponentRecognizer $reusableComponentRecognizer;

    private HtmlTransformerSession $session;

    private const SYNTHETIC_PARAGRAPH_CLASS = SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS;
    private const SYNTHETIC_SVG_PARAGRAPH_CLASS = SourceBlockAttributeProjector::SYNTHETIC_SVG_PARAGRAPH_CLASS;

    private const SYNTHETIC_ANCHOR_UNDECORATED_CLASS = SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS;

    private const SYNTHETIC_IMAGE_FIGURE_CLASS = SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS;

    private const INLINE_LAYOUT_CARRIER_CLASS = AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS;

    public const EMPTY_VISUAL_GROUP_CLASS = EngineMarker::EMPTY_VISUAL_GROUP_CLASS;
    /**
     * Marks a core/paragraph lowered from a margin-styled text-only div. The
     * source div has no user-agent block margins, but the emitted <p> would
     * gain the paragraph's 1em UA margin on any side the author left unset.
     */
    public const LOWERED_PARAGRAPH_CLASS = 'blocks-engine-lowered-paragraph';

    /**
     * Marks an emptied block that exists only as a runtime target. Emitted
     * here and read back by {@see NavigationStyleProjector}, which projects the
     * editor static-state CSS that hides it.
     */
    public const EMPTY_RUNTIME_TARGET_CLASS = 'blocks-engine-empty-runtime-target';

    private const CSS_OWNED_INLINE_FLOW_CLASS = SourceBlockAttributeProjector::CSS_OWNED_INLINE_FLOW_CLASS;

    private const CSS_OWNED_LAYOUT_ITEM_CLASS = SourceBlockAttributeProjector::CSS_OWNED_LAYOUT_ITEM_CLASS;

    private readonly NavigationToggleRecognizer $navigationToggleRecognizer;

    public function __construct(
        private readonly Runtime $runtime = new Runtime(),
        private readonly HtmlTransformerAnalysisCache $analysisCache = new HtmlTransformerAnalysisCache()
    )
    {
        $this->sourceElementClassifier = new SourceElementClassifier();
        $commercePattern = $this->createCommercePattern();
        $this->sourceElementDescription = new SourceElementDescription($this->sourceElementClassifier, $commercePattern);
        $this->session = new HtmlTransformerSession($this->runtime, $this->sourceElementDescription);
        parent::__construct($this->session);
        $this->stylesheetAssetStage = new StylesheetAssetStage($this->session);
        $this->blockFactory      = new BlockFactory();
        $backgroundImageExtractor = new BackgroundImageExtractor();
        $this->tableClassificationPolicy = new TableClassificationPolicy();
        $this->navigationBlockNormalizer = new NavigationBlockNormalizer($this->normalizedNavigationLabel(...));
        $this->reusableComponentRecognizer = new ReusableComponentRecognizer();
        $this->styleResolver = new StyleResolver($this->session, $this->createStyleResolutionContext(), $this->analysisCache);
        $this->navigationToggleRecognizer = $this->createNavigationToggleRecognizer();
        $this->validation = new Diagnostics\CompilationValidation(
            $this->runtime,
            $this->session,
            $this->analysisCache->cssFontAnalysis,
            $this->navigationToggleRecognizer,
            fn (DOMElement $element): bool => $this->styleResolver->conditionalStyle()->isDisplayNoneAtEveryViewport($element)
                || $this->styleResolver->hiddenState()->isVisuallyClippedBox($element)
        );
        $this->sourceInterItemSpaces = new SourceInterItemSpaces($this->styleResolver, $this->sourceElementClassifier);
        $this->imageUrls = new ImageUrlResolver($this->session);
        $mediaLowering = new Elements\MediaLowering($this, $this->styleResolver, $this->imageUrls);
        $this->imageDimensions = new ImageDimensionResolver($this->styleResolver, $this->session);
        $this->svgMaterializer = new SvgMaterializer($this, $this->session, $this->sourceElementClassifier,
            $this->styleResolver,
            $this->runtime
        );
        $this->richTextMaterializer = new RichTextMaterializer($this->styleResolver, $this->svgMaterializer, $this->session, $this);
        $this->imageLowering = new Elements\ImageLowering(
            $this,
            $this->blockFactory,
            $this->styleResolver,
            $backgroundImageExtractor,
            $this->sourceElementDescription,
            $this->session,
            $this->imageUrls,
            $this->imageDimensions,
            $this->sourceElementClassifier,
            $this->richTextMaterializer
        );
        $this->emptyElementFootprint = new EmptyElementFootprint($this->styleResolver, $this->sourceElementClassifier,
            new HostBlockGapEncoder($this->styleResolver, $this->blockFactory, $this->session),
            $this->session->sourceStyleResolutionState()
        );
        $linkWrapperPropagator = new LinkWrapperPropagator($this->styleResolver, $this->blockFactory);
        $generatedBlockStyleProjector = new GeneratedBlockStyleProjector($this->runtime, $this->styleResolver, $this->session);
        $this->sourceBlockAttributeProjector = new SourceBlockAttributeProjector($this->styleResolver, $generatedBlockStyleProjector);
        $this->stylesheetAnalysisComposer = new StylesheetAnalysisComposer($this->styleResolver, $this->analysisCache);
        $this->navigationStyleProjector = new NavigationStyleProjector($this->session,
            $this->createNavigationStyleProjectionContext(),
            $this->styleResolver
        );
        $capturedDisclosureDialogs = new Elements\CapturedDisclosureDialog($this->styleResolver);
        $flankedSeparators = new Elements\FlankedSeparatorLowering($this, $this->styleResolver, $this->sourceElementClassifier);
        $this->sourceVisibility = new Style\SourceElementVisibility($this->styleResolver);
        $this->structuralRichTextContainers = new Elements\StructuralRichTextContainerLowering($this, $this, $this->richTextMaterializer, $this->styleResolver);
        $this->richTextStylingHooks = new RichTextStylingHookNormalizer($this->styleResolver, $this->richTextMaterializer, $this->session, $this->sourceElementClassifier);
        $this->standaloneBreaks = new Elements\StandaloneBreakLowering($this, $this->styleResolver, $this->richTextStylingHooks);
        $inlineFlows = $this->inlineFlows = new Elements\InlineFlowLowering($this, $this, $this->styleResolver, $this->sourceElementClassifier, $this->richTextMaterializer, $this->runtime, $this->standaloneBreaks, $this->session);
        $authoredStateButtons = new Elements\AuthoredStateButtonLowering($this->session, $this->svgMaterializer);
        $this->linkedIconTextRows = new Elements\LinkedIconTextRowLowering(
            $this,
            $this->styleResolver,
            $this->imageLowering,
            $linkWrapperPropagator,
            $this->svgMaterializer,
            $this->richTextMaterializer,
            $this->runtime
        );
        $inlineSvgTextGroups = new Elements\InlineSvgTextGroupLowering(
            $this,
            $this->session,
            $this->sourceElementClassifier,
            $this->styleResolver,
            $this->svgMaterializer,
            $this->richTextMaterializer,
            $this->runtime
        );
        $navigationPattern = new Patterns\NavigationPattern($this, $this->navigationToggleRecognizer);
        $this->patternRecognizers = PatternRecognizerRegistry::createDefault($this, $this->runtime, $this->sourceElementClassifier, $this->richTextMaterializer, $this->navigationToggleRecognizer, $navigationPattern);
        $this->authoredMarqueeRecognizer = new AuthoredMarqueeRecognizer($this->sourceElementClassifier, $this->richTextMaterializer, $this->runtime, $this->session,
            fn (DOMElement $element, string $className): string => $this->sourceBlockAttributeProjector->sourceProjectionClassName($element, $this->sourceBlockAttributeProjectionContext(), $className)
        );
        $this->patternProbeContext = $this->createProbePatternContext();
        $this->navigationToggleSuppressor = new NavigationToggleSuppressor($this->session,
            $this->createNavigationToggleSuppressionContext(),
            $this->styleResolver,
            $this->navigationToggleRecognizer
        );
        $this->tableAttributesBuilder = new TableAttributesBuilder($this->styleResolver, $this->navigationToggleSuppressor, $this->session, $this->richTextMaterializer->markupWithOwnedTextColors(...), $this->richTextMaterializer->contentWithMaterializedSvgImages(...));
        $formControlMetadataBuilder = new FormControlMetadataBuilder(
            $this->styleResolver,
            $this->session,
            $this->richTextStylingHooks->formContextContent(...),
            function (DOMElement $element): array {
                if ( '' === $this->session->authorStyleAnalysis()->combinedCss() ) {
                    return array();
                }
                $path = $element->getNodePath() ?? '';
                $classes = $this->session->authorSelectorProjectionState()->controlCarrierClasses($path);
                $marker = $this->session->authorSelectorProjectionState()->controlMarker($path);
                if ( '' !== $marker ) {
                    $rule = $this->controlCarrierLayerRevertRule($element, $marker);
                    if ( '' !== $rule ) {
                        $this->session->generatedSupportStylesheetState()->registerNativeButton($marker, $rule);
                    }
                }
                return $classes;
            },
            $this->styleResolver
        );
        $pseudoFormAnalyzer = new PseudoFormAnalyzer($formControlMetadataBuilder);
        $this->runtimeIslands = new RuntimeIslandAnalyzer($this->session, $this->sourceElementClassifier, $pseudoFormAnalyzer);
        $this->generatedComponents = new Elements\GeneratedComponentLowering($this->session, $this->runtimeIslands, $this, $this);
        $this->renderNeutral = new Elements\RenderNeutralElements($this->session, $this->sourceElementClassifier, $this->sourceElementDescription, $this->runtimeIslands, $this->emptyElementFootprint);
        $styledClassBoundaries = new Support\StyledSourceClassBoundary($this->session);
        $this->emptyVisualRetention = new Elements\EmptyVisualRetentionPolicy(
            $this->styleResolver,
            $this->session,
            $this->sourceElementClassifier,
            $this->sourceElementDescription,
            $this->runtimeIslands,
            $this->emptyElementFootprint,
            $this->sourceVisibility,
            $this->renderNeutral,
            $styledClassBoundaries,
            $this->generatedComponents
        );
        $listStructure = new ListStructure(
            $this->sourceElementClassifier,
            fn (): HtmlTransformerSession => $this->session,
            $this->authorDeclaredValuesAtAnyViewport(...),
            fn (DOMElement $element): bool => $this->emptyElementFootprint->hasEmptyVisualBlockDisplay($element, includeInline: false)
                && $this->emptyVisualRetention->shouldPreserveEmptyVisualElement($element)
        );
        $this->inertScaffolding = new InertScaffoldingSuppressor(
            $this->styleResolver,
            $this->runtimeIslands,
            $this->sourceElementClassifier,
            $this->emptyVisualRetention->soleElementChild(...),
            $this->emptyVisualRetention->shouldPreserveEmptyVisualElement(...),
            $this->emptyVisualRetention->isUnaddressedBox(...),
            $this->session
        );
        $this->layoutShells = new Elements\LayoutShellLowering($this, $this->session, $this->styleResolver, $this->runtimeIslands);
        $this->sourceProvenance = new SourceProvenance(
            $this->session,
            $this->sourceElementDescription,
            $this->runtimeIslands
        );
        $this->wrapperCoalescer = new WrapperCoalescer(
            $this->sourceElementClassifier,
            $this->runtimeIslands,
            $this->styleResolver,
            $this,
            $this->session,
            $this->sourceElementDescription,
            $this->emptyVisualRetention->soleElementChild(...),
            $this->imageLowering->isImageOnlyAnchor(...),
            $this->emptyVisualRetention->preservesScriptStateWrapper(...),
            $this,
            $this->emptyVisualRetention->onlyShowsPerDevice(...),
            $this->withDeviceVisibility(...)
        );
        $this->authorLayoutOwnership = new AuthorLayoutOwnership(
            $this->styleResolver,
            $this->sourceElementClassifier,
            $this->runtimeIslands,
            $this->wrapperCoalescer,
            $this->session,
            $this->runtime,
            $listStructure
        );
        $this->authorLayout = new Elements\AuthorLayoutBlockLowering(
            $this,
            $this,
            $this->session,
            $this->styleResolver,
            $this->richTextMaterializer,
            $this->runtime,
            $this->emptyVisualRetention,
            $this->layoutShells,
            $this->wrapperCoalescer,
            $this->authorLayoutOwnership
        );
        $emptyFeatureShells = new Elements\EmptyInteractiveFeatureShell($this->runtimeIslands, $this->wrapperCoalescer, $this->emptyElementFootprint);
        $this->generatedComponentCandidates = new Support\GeneratedComponentCandidates($this->session, $this->sourceElementClassifier);
        $this->documentEnvelope = new Support\SourceDocumentEnvelope($this->styleResolver);
        $customVideoHosts = new Elements\CustomVideoHostLowering($this->session, $this->styleResolver, $this->imageUrls, $this->runtimeIslands, $mediaLowering, $this->imageLowering, $this->authorLayoutOwnership, $this);
        $listItemLowering = new Elements\ListItemLowering($this, $this, $this->runtime, $this->session, $this->styleResolver, $listStructure, $this->richTextMaterializer, $this->wrapperCoalescer, $this->authorLayoutOwnership, $this->renderNeutral, $this->emptyVisualRetention);
        $structuredInlineItemLowering = new Elements\StructuredInlineItemLowering($this, $this->session, $this->runtime, $this->sourceElementClassifier, $this->styleResolver, $inlineSvgTextGroups, $this->richTextMaterializer);
        $inlineTextWrappers = new Elements\InlineTextWrapperLowering(
            $this,
            $this,
            $this->session,
            $this->sourceElementClassifier,
            $this->styleResolver,
            $this->richTextMaterializer,
            $this->richTextStylingHooks,
            $structuredInlineItemLowering,
            $this->authorLayoutOwnership,
            $this->emptyVisualRetention,
            $this->runtime,
            $this->runtimeIslands
        );
        $inertElements = new Elements\InertElements($this->styleResolver, $this->sourceElementClassifier, $this->sourceVisibility, $this->runtimeIslands);
        $this->emptyInlineGeometry = new Elements\EmptyInlineGeometryLowering($this, $this->session, $this->sourceElementClassifier, $this->emptyElementFootprint, $authoredStateButtons, $this->layoutShells, $this->runtimeIslands);
        $this->wrapperConventions = new Elements\CustomWrapperConventions($this->renderNeutral);
        $emptyVisualSpacers = new Elements\EmptyVisualSpacerLowering($this, $this, $this->session, $this->styleResolver, $this->emptyElementFootprint, $this->runtimeIslands);
        $this->fallbackReconciliation = new Diagnostics\FallbackReconciliation($this->runtimeIslands);
        $inlineCheckableControls = new Elements\InlineCheckableControlLowering($this, $this->runtime, $this->session, $this->sourceElementClassifier, $this->richTextMaterializer, $authoredStateButtons, $this->runtimeIslands, $this->layoutShells);
        $this->globalShellArtifacts = new Elements\GlobalShellArtifacts($this, $this, $this->runtime, $this->session, $this->navigationBlockNormalizer);
        $linkCarriers = new Elements\LinkCarrierLowering($this, $this, $this->runtime, $this->styleResolver, $this->runtimeIslands, $this->layoutShells);
        $namePriceRows = new Elements\NamePriceRowLowering($this, $this, $this->styleResolver, $this->sourceElementDescription);
        $mediaGalleries = new Elements\MediaGalleryLowering($this->sourceElementClassifier, $this->styleResolver, $this->imageLowering, $this);
        $customImageHosts = new Elements\CustomImageHostLowering($this, $this->blockFactory, $this->styleResolver, $this->session, $this->sourceElementClassifier, $this->sourceElementDescription, $this->imageLowering, $this->layoutShells, $this->runtimeIslands, $this->authorLayoutOwnership, $this->imageDimensions, $this->imageUrls, $this->renderNeutral);
        $this->anchors = new Elements\AnchorLowering($this, $this, $this->styleResolver, $this->session, $this->sourceElementClassifier, $this->sourceElementDescription, $this->imageLowering, $this->imageUrls, $this->layoutShells, $linkWrapperPropagator, $this->runtimeIslands, $customImageHosts, $this->wrapperCoalescer->foldedLinkWrapper(...), $this->emptyVisualRetention, $this->emptyElementFootprint, $this->richTextMaterializer);
        $this->layoutTables = new Elements\LayoutTableLowering(
            $this,
            $this->session,
            $this->styleResolver,
            $this->blockFactory,
            $this,
            $this->tableAttributesBuilder,
            $this->tableClassificationPolicy
        );
        $this->syntheticImageFigureFlow = new Elements\SyntheticImageFigureFlow($this->styleResolver, $this->sourceElementClassifier, $this->tableClassificationPolicy, $this->layoutTables);
        $definitionLists = new Elements\DefinitionListLowering($this, $this->runtime, $this->styleResolver);
        $this->paragraphImages = new Elements\ParagraphImageUnwrapping($this->session, $this->styleResolver, $this->blockFactory, $this->imageLowering, $this->anchors);
        $structuredCardLists = new Elements\StructuredCardListLowering(
            $this,
            $this->styleResolver,
            $this->authorLayoutOwnership,
            $this->richTextMaterializer,
            $this->sourceElementClassifier,
            $this->runtime,
            $this,
            $this->richTextStylingHooks
        );
        $this->authorSelectorSemanticPreparer = new AuthorSelectorSemanticPreparer($this->sourceElementClassifier,
            new AuthorSelectorSemanticContext(
                $this->authorLayoutOwnership,
                $listStructure,
                $this->styleResolver,
                $this->wrapperCoalescer,
                $this->emptyVisualRetention->shouldPreserveEmptyVisualElement(...),
                $this->session,
                $this->tableClassificationPolicy,
                $this->paragraphImages,
                $this->runtimeIslands,
                $this->emptyElementFootprint
            ),
            $this->stylesheetAnalysisComposer,
            $this->styleResolver,
            $this->analysisCache
        );
        $authorStyleRuleProjector = new AuthorStyleRuleProjector($this->styleResolver, $this->authorSelectorSemanticPreparer);
        $this->authorStylesheetProjector = new AuthorStylesheetProjector(
            $this->styleResolver,
            $this->authorSelectorSemanticPreparer,
            $authorStyleRuleProjector,
            $this->session->sourceStyleResolutionState()
        );
        $textLeafConverter = new TextLeafElementConverter($this->richTextMaterializer, $this->runtime, $this, $this->styleResolver, $this->sourceElementClassifier, $this->createTextLeafElementContext());
        $richTextConverter = new RichTextElementConverter($this, $this->styleResolver, $this->richTextMaterializer, $this->runtime, $this->createRichTextElementContext(), $this->authorLayoutOwnership);
        $svgConverter = new SvgElementConverter($this, $this->sourceElementClassifier, $this->styleResolver, new SvgElementContext(
            $inertElements->isInertHiddenSvgStorage(...),
            $this->runtimeIslands,
            $this->svgMaterializer->sanitizeInlineSvgMarkup(...),
            SourceDom::isSafeSvgContent(...),
            SourceDom::svgHasDrawableContent(...),
            function (DOMElement $element, array &$fallbacks): void {
                $this->session->fallbackEmitter()->captureInlineSvgFallback($element, $fallbacks);
            },
            $this->svgMaterializer->omitsEmptyPaintDecoration(...),
            (new Elements\ForeignObjectFitTextLowering($this, $richTextConverter, $this->styleResolver, $this->blockFactory))->block(...)
        ), $this->svgMaterializer, new SvgTextRunLowering(
            $this->styleResolver,
            $this->styleResolver->customProperties->resolve(...),
            $this,
            $this->session
        ));
        $imageFrames = new Elements\PositionedImageFrameLowering($this->imageLowering, $this->session, $this->runtimeIslands, $this->sourceElementDescription, $this->styleResolver);
        $this->fillLayerImages = new Elements\FillLayerImageLowering($this->imageLowering, $this->session, $this->runtimeIslands, $this->sourceElementDescription, $this->styleResolver);
        $this->overlaidImageLinks = new Elements\OverlaidImageLinkLowering($this->blockFactory, $linkWrapperPropagator, $this->session, $this->styleResolver, $this->emptyElementFootprint, $this->runtimeIslands, $this->sourceElementDescription);
        $inlineContentConverter = new InlineContentElementConverter($this->sourceElementClassifier, $this, $this->richTextMaterializer, new InlineContentElementContext(
            $this,
            $this->runtimeIslands,
            $inlineSvgTextGroups->fromElement(...),
            $this->authorLayoutOwnership->ownsPositioningGeometry(...),
            $inlineTextWrappers->positionedInlineCarrierBlock(...),
            // A span marked only through the device-document gate keeps its
            // RichText marker rather than becoming a group of its own.
            fn (DOMElement $element): bool => $this->session->authorSelectorProjectionState()->hasSemanticMarker($element)
                && ! ('' !== $this->authorLayoutOwnership->richTextMarker($element)
                    && $this->session->authorSelectorProjectionState()->marksOnlyThroughDeviceGate(SourceDom::sourceElementIdentity($element))),
            $this->authorLayoutOwnership->richTextMarker(...),
            $listStructure,
            $this->emptyVisualRetention->shouldPreserveEmptyVisualElement(...),
            $emptyVisualSpacers->emptyVisualSpacerBlock(...),
            $this->session->rememberNativeDisclosure(...),
            $this->runtimeIslands->retainsRuntimeTextLeafInRichText(...),
            $this->session->authorSelectorProjectionState()->semanticMarkersForElement(...),
            $this->emptyVisualRetention->isPseudoPaintedRichTextInline(...)
        ), $this->styleResolver, $this->runtime, $this->sourceBlockAttributeProjector, $imageFrames, fn (DOMElement $element, array $childBlock): ?array => $this->wrapperCoalescer->foldedInlineWrapper($element, $childBlock), $this->authorLayoutOwnership);
        $this->authoredFormControlBlockConverter = new AuthoredFormControlBlockConverter(
            $formControlMetadataBuilder,
            $this->styleResolver->conditionalStyle()->authoredPresentationDeclarations(...),
            $this->styleResolver,
            $this,
            $this->session,
            $this->runtime,
            $this->sourceTagProjectedClone(...),
            fn (DOMElement $label): string => $this->richTextMaterializer->content($label, array( 'input', 'select', 'textarea' )),
            $this->richTextStylingHooks->inlineContent(...),
            $this->wrapperCoalescer,
            $this->styleResolver->classRecipeTextColor(...),
            fn (DOMElement $control): ?DOMElement => $this->sourceTagProjectedClone($control, $this->svgMaterializer->materializeControlSpriteImages(...)),
            $this->svgMaterializer->controlArtworkImageBlock(...),
            function (DOMElement $input): ?array {
                $fallbacks = array();
                return $this->patterns($input, $fallbacks, array( Patterns\ButtonPattern::class ));
            },
            fn (DOMElement $button): string => NativeButtonChrome::userAgentTextClasses($button, $this->styleResolver)
        );
        $this->blockMaterializer = new BlockMaterializer($this->blockFactory, $this->runtimeIslands, $this->styleResolver->authorViewport);
        $this->projectedNavigation = new ProjectedNavigationConverter(
            $this->navigationToggleSuppressor,
            $this->styleResolver,
            $this->navigationStyleProjector,
            $this->session,
            $this,
            $this,
            $this->runtimeIslands,
            $this->svgMaterializer->inlineSvgMarkup(...),
            $this->blockMaterializer->withDeviceVisibility(...)
        );
        $this->patternContext = $this->createPatternContext();
        $navigationContext = $this->patternContext->navigationContext();
        if ( null !== $navigationContext ) {
            $modelBuilder = new Patterns\NavigationModelBuilder();
            $discovery = $navigationPattern->discovery;
            $this->session->navigationProjectionState()->installModelBuilder(
                static fn (DOMElement $root): Patterns\NavigationModel => $modelBuilder->buildModel($root, $navigationContext, $discovery)
            );
        }
        $this->interactionFallbackReporter = new InteractionFallbackReporter(
            $this->navigationToggleSuppressor,
            $this->runtimeIslands,
            $this->runtime,
            $this->session,
            $this->sourceElementDescription
        );
        $blockBindings = new BlockBindingBuilder($this->runtime, $this->session->transformationProvenanceState());
        $formFallbackContext = new FormFallbackFindingContext(
            $this->session,
            $this->runtimeIslands->runtimeDomSelectorsForElement(...),
            $this->sourceElementDescription,
            $blockBindings->binding(...),
            fn (DOMElement $element, string $value): string => $this->styleResolver->customProperties->resolve($value, $element),
            $this->svgMaterializer->inlineSvgMarkup(...),
            $this->styleResolver
        );
        $this->commerceReporter = new CommerceFallbackReporter(
            $commercePattern,
            $this->runtime,
            $this->session->transformationProvenanceState(),
            $this->runtimeIslands,
            $this->sourceElementDescription,
            $formControlMetadataBuilder,
            $this->session,
            $formFallbackContext,
            $blockBindings,
            $this->sourceVisibility
        );
        $this->fallbackBindings = new Diagnostics\FallbackBindingFinalizer($this, $this->session, $this->commerceReporter);
        $runtimeResourceConverter = new RuntimeResourceElementConverter(
            $this->session,
            $this,
            (new Elements\InertCanvasLowering($this, $this->session, $this->styleResolver, $this->emptyElementFootprint, $this->runtimeIslands))->convert(...)
        );
        $this->formRuntimeIslandRecorder = new FormRuntimeIslandRecorder(
            $formControlMetadataBuilder,
            $this->runtimeIslands->recordRuntimeIsland(...),
            $this->session
        );
        $readableFormControlBlockConverter = new ReadableFormControlBlockConverter(
            $formControlMetadataBuilder,
            $this->authoredFormControlBlockConverter,
            $this->formRuntimeIslandRecorder,
            $this->runtime,
            $this->runtimeIslands,
            $this->styleResolver,
            $this,
            $this->session
        );
        $nativeGetFormBlockBuilder = new NativeGetFormBlockBuilder(
            $this,
            function (DOMElement $element): array {
                $attrs = $this->styleResolver->presentationAttributes($element);
                $alignment = $this->styleResolver->typography()->inheritedTextAlignmentDeclaration($element);
                if (in_array($alignment, array('left', 'center', 'right'), true)) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), 'has-text-align-' . $alignment);
                }
                return $attrs;
            },
            $this,
            $this->session
        );
        $searchBlockConverter = new SearchBlockConverter($this->styleResolver, $this->session, $this, $this->svgMaterializer, $this->runtimeIslands, $this->createSearchBlockConversionContext(), $formControlMetadataBuilder, $pseudoFormAnalyzer);
        $formDispatcher = $this->createFormDispatcher($formControlMetadataBuilder, $pseudoFormAnalyzer, $formFallbackContext, $readableFormControlBlockConverter, $nativeGetFormBlockBuilder, $searchBlockConverter);
        $buttonLinkDispatcher = new ButtonLinkDispatcher($this->sourceElementClassifier, $this->createButtonLinkDispatchContext());
        $buttonConverter = new ButtonElementConverter($this->sourceElementClassifier, $this, $this->styleResolver, new ButtonElementContext(
            $searchBlockConverter->isReplacedSearchClusterControl(...),
            $this,
            $buttonLinkDispatcher->convertButton(...),
            $this->runtimeIslands,
            $this->runtimeAuthoredButton(...),
            $this->convertButtonWrapperGroup(...),
            $this->imageDimensions->minimumPixelSize(...),
            $this->styleResolver,
            $this->emptyElementFootprint
        ), function (DOMElement $button): ?array {
            $parent = $button->parentNode;
            if ( ! $parent instanceof DOMElement || ( 'p' !== $parent->tagName && ! InlineContentElementConverter::handlesTag($parent->tagName) )
                || ! $this->authorLayoutOwnership->hasIndependentControlItems($parent) ) {
                return null;
            }
            return $this->authoredFormControlBlockConverter->runtimeButton($button);
        });
        $detailsConverter = new DetailsElementConverter(new DetailsElementContext(
            $capturedDisclosureDialogs->fromDetails(...),
            $this->capturedDialogBlock(...),
            $this
        ));
        $specializedElementConverters = new OrderedElementConverterRegistry(array(
            $detailsConverter,
            $buttonConverter,
            $svgConverter,
        ));
        $tableConverter = new TableElementConverter($this->styleResolver, $this, $this->createTableElementContext());
        $parameterTableConverter = new PatternElementConverter(
            $this,
            array( ParameterTablePattern::class )
        );
        $tableConverters = new OrderedElementConverterRegistry(array(
            $tableConverter,
            $parameterTableConverter,
        ));
        $postStructuralElementConverters = new OrderedElementConverterRegistry(array(
            $textLeafConverter,
            $tableConverters,
            $specializedElementConverters,
            $runtimeResourceConverter,
        ));
        $figureConverter = new FigureElementConverter($this, $this->styleResolver, new FigureElementContext(
            $mediaGalleries->mediaGalleryBlockFromElement(...),
            $this,
            $this->imageLowering->figureLinkedMediaAnchor(...),
            fn (DOMElement $anchor): bool => $this->anchors->hasPaintedOverlay($anchor),
            $this->imageLowering->convertPicture(...),
            fn (DOMElement $image, ?DOMElement $figure = null, ?DOMElement $picture = null, ?DOMElement $link = null): ?array => $this->imageLowering->convertImage($image, $figure, $picture, $link),
            $this->figureMediaElement(...),
            (new Elements\GenericFigureLowering($this, $this, $this->styleResolver, $this->runtime, $this->emptyVisualRetention, $emptyVisualSpacers, $this->emptyElementFootprint, $this->session))->block(...),
            $this->runtime->hasVisibleText(...)
        ));
        $quoteConverter = new QuoteElementConverter($this);
        $listConverter = new ListElementConverter($this->styleResolver, $this, new ListElementContext(
            $this,
            $this->session->runtimeBehaviorState()->rememberAccordionDisclosureRoot(...),
            $structuredCardLists->isStructuredCardList(...),
            $structuredCardLists->decomposeStructuredCardList(...),
            $listStructure->listContainsStructuralItemContent(...),
            $listItemLowering->decomposeStructuralList(...),
            $listItemLowering->listItems(...),
            $this->authorLayoutOwnership
        ));
        $descriptionListGenerator = new DescriptionListBlockGenerator(
            $this->sourceElementClassifier,
            $this->session
        );
        $authoredCarouselGenerator = new AuthoredCarouselBlockGenerator(
            $this->sourceElementClassifier,
            $this->styleResolver,
            $this,
            $this->blockFactory,
            $this->runtime,
            $this->session,
            // Carousel slides are editable native images inside authored
            // holders; the carousel owns slide presentation.
            fn (DOMElement $element, ?DOMElement $link = null): ?array => $this->imageLowering->convertImage($element, null, null, $link, nativeImage: true),
            $this
        );
        $visualIframeGenerator = new VisualIframeBlockGenerator(
            $this->sourceElementClassifier,
            $this->styleResolver,
            $this,
            $this->runtimeIslands,
            $this->session,
            $inertElements->isInertRuntimeMediaPlaceholder(...),
            $this->sourceVisibility->startsHidden(...),
            $this->sourceElementDescription,
            fn (DOMElement $element, array &$fallbacks): array => $this->convertChildren($element, $fallbacks, true)
        );
        $this->textlessMedia = new Elements\TextlessMediaLowering($visualIframeGenerator, $this->paragraphImages, $mediaLowering);
        $customBlockGenerator = new CustomBlockGenerator(
            $this->sourceElementClassifier,
            $this->styleResolver,
            $this,
            fn (DOMElement $element): bool => $this->runtimeIslands->isSafeTransparentCustomElement($element),
            $this,
            fn (DOMElement $element): bool => $this->session->authorSelectorProjectionState()->hasSemanticMarker($element),
            function (array $elements, array $innerBlocks, DOMElement $sourceElement): array {
                return $this->layoutShells->blockForElements($elements, $innerBlocks, $sourceElement);
            }
        );
        $metadataGrid = new MetadataGridConverter(
            $this,
            $this->styleResolver,
            $this->sourceElementClassifier,
            $this->richTextMaterializer,
            $this->runtime
        );
        $descriptionListConverter = new DescriptionListElementConverter($this->sourceElementClassifier, $this, $this->styleResolver, $this->richTextMaterializer, new DescriptionListElementContext(
            $descriptionListGenerator->convert(...),
            $metadataGrid->convert(...),
            $definitionLists->definitionListItems(...),
            $this->authorLayoutOwnership,
            $this,
            $this->runtime->hasVisibleText(...)
        ));
        $structuralContentConverters = new OrderedElementConverterRegistry(array(
            $inlineContentConverter,
            $listConverter,
            $descriptionListConverter,
            $quoteConverter,
            $figureConverter,
        ));
        $flowContainerConverter = new FlowContainerElementConverter($this->sourceElementClassifier, $this, $this->styleResolver, new FlowContainerElementContext(
            runtimeAppShellBlock: fn (DOMElement $element, array &$fallbacks): ?array => $this->runtimeIslands->recordRuntimeAppShell($element) ? $this->htmlPreservationBlock($element) : null,
            tree: $this,
            authorLayoutOwnership: $this->authorLayoutOwnership,
            runtimeDomTargets: $this->runtimeIslands,
            sourceElementClassifier: $this->sourceElementClassifier,
            paragraphBlockFromInlineContentWrapper: $inlineTextWrappers->paragraphBlockFromInlineContentWrapper(...),
            iconLabelRowParagraph: $inlineTextWrappers->iconLabelRowParagraph(...),
            inlineAddressableRunGroupBlock: $inlineTextWrappers->inlineAddressableRunGroupBlock(...),
            proofBackedWrapperCoalescing: $this->boundedProofBackedCoalescing(...),
            isInertEmptyElement: $this->emptyVisualRetention->isInertOutOfFlowEmptyElement(...),
            patternContext: $this->patternContext,
            visualTextWrapperBlock: $inlineTextWrappers->visualTextWrapperBlockFromElement(...),
            coalescedSingleGroupWrapper: $this->wrapperCoalescer->coalescedSingleGroupWrapper(...),
            withImageLine: $this->wrapperCoalescer->withImageLine(...),
            wrapperDisposition: $this->emptyVisualRetention->wrapperDisposition(...),
            wrapperRetentionRefusals: $this->emptyVisualRetention->wrapperRetentionRefusals(...)
        ),
            $emptyFeatureShells,
            $formDispatcher,
            $flankedSeparators,
            $this->imageLowering,
            $this->authorLayout,
            $this->generatedComponents,
            $this->emptyVisualRetention,
            $this->session,
            $this->runtimeIslands,
            $metadataGrid,
            $mediaGalleries,
            $namePriceRows,
            $inlineFlows,
            $searchBlockConverter,
            $readableFormControlBlockConverter,
            $this->authoredMarqueeRecognizer,
            $authoredCarouselGenerator,
            $emptyVisualSpacers,
            $imageFrames,
            new Patterns\NavigationPattern($this, $this->navigationToggleRecognizer)
        );
        $mediaDispatchConverter = new MediaDispatchElementConverter(new MediaDispatchElementContext(
            $this,
            fn (DOMElement $element): ?array => $this->imageLowering->convertImage($element),
            $this->imageLowering->convertPicture(...),
            $visualIframeGenerator->convert(...),
            $mediaLowering->fromElement(...),
            $this->anchors->imageBlockFromAnchor(...)
        ));
        $this->unsupportedRecorder = new UnsupportedElementRecorder($this->session, $this->createUnsupportedElementContext(), $formControlMetadataBuilder);
        $capturedDialogConverter = new CapturedDialogConverter(
            $this->session,
            $this,
            $this->styleResolver
        );
        $this->elementPrelude = new ElementConversionPrelude(
            new NativeGetFormControlConverter(
                $nativeGetFormBlockBuilder,
                $this->authoredFormControlBlockConverter,
                $formControlMetadataBuilder,
                $this->styleResolver,
                $this,
                $this->runtimeIslands
            ),
            $this->inertScaffolding,
            $this->projectedNavigation,
            new PhrasingSvgConverter($this->svgMaterializer, $this, $inertElements, $this->styleResolver),
             $capturedDialogConverter,
             new CapturedChoiceGroupConverter(
                 $this->session,
                 $this,
                 $this->styleResolver,
             ),
             new CapturedListboxConverter($this->authoredFormControlBlockConverter),
             new CapturedSelectableSetConverter(
                $this,
                $this->styleResolver,
                $this,
                $this->session,
                $this->tabTriggerPresentation()
            ),
            new ScrollStateConverter(
                $this,
                $this->styleResolver,
                fn (DOMElement $element, string $className): string => $this->sourceBlockAttributeProjector->sourceProjectionClassName($element, $this->sourceBlockAttributeProjectionContext(), $className),
                $this->blockMaterializer->withDeviceVisibility(...)
            ),
            new ThemeToggleConverter(
                $this->svgMaterializer,
                $this->session,
                $this->styleResolver
            ),
            new CopyToClipboardConverter(
                $this->session,
                $this,
                $this->blockMaterializer->withDeviceVisibility(...),
                $this->authoredFormControlBlockConverter->inlineSvgButton(...)
            ),
            $formDispatcher,
            $searchBlockConverter,
            $this->runtimeIslands,
            $this->styleResolver,
            $this,
            $this->richTextMaterializer,
            $this->runtime,
            $this->sourceElementClassifier,
            $this->session->transformationProvenanceState(),
            $this,
            $linkCarriers->linkedRuntimeControlBlockFromAnchor(...),
            $this->authorLayoutOwnership,
            $this->boundedProofBackedCoalescing(...),
            $this->wrapperCoalescer->layoutGeometryProofFor(...),
            $this->session,
            capturedCollection: new CapturedCollectionConverter(
                $this->session,
                $this,
                new StateColorOwnership($this->styleResolver, $this->session->sourceStyleResolutionState(), $this->session->authorSelectorProjectionState())
            )
        );
        $this->elementConverters = new OrderedElementConverterRegistry(array(
            new Elements\PostNavigationLinkConverter($this->styleResolver, $this),
            new AuthoredMotionMarkerConverter($this->session, $this),
            $this->elementPrelude,
            $inlineCheckableControls,
            $richTextConverter,
            new Elements\TagScopedElementConverter(array( 'address' ), $textLeafConverter),
            new Elements\ShellLandmarkConverter($this->session, $this->styleResolver, $this, $this),
            $searchBlockConverter,
            $customImageHosts,
            $customVideoHosts,
            new Elements\ImagelessPictureConverter($this->sourceElementClassifier, $flowContainerConverter),
            new Elements\ImageMapElementConverter(),
            $mediaDispatchConverter,
            new Elements\FocusRevealedSkipLinkConverter($this->styleResolver, $this->session),
            new Elements\ReducedModeButtonConverter($this->session, $this->styleResolver, $this->sourceElementClassifier, $this->runtime, $this),
            new Elements\AnchorElementConverter($buttonLinkDispatcher, $emptyVisualSpacers, $this->emptyVisualRetention, $this->unsupportedRecorder),
            new Elements\PageLayoutBlockquoteConverter($flowContainerConverter),
            $structuralContentConverters,
            new Elements\LabelElementConverter($readableFormControlBlockConverter, $flowContainerConverter),
            // These delegates own disjoint tags; their declaration order is the
            // pre-existing precedence before form, navigation, and flow dispatch.
            $postStructuralElementConverters,
            new Elements\NavigationElementConverter($this, $this->session, $this->sourceElementClassifier, $this->authorLayoutOwnership, $this->richTextMaterializer, $this->runtime, $this->sourceBlockAttributeProjector, $this->styleResolver, $this),
            $flowContainerConverter,
            new Elements\AuthoredCarouselElementConverter($authoredCarouselGenerator, $this->runtimeIslands, $this->styleResolver, $this, $this),
            new Elements\NavigationHostConverter($this, $this, $this->styleResolver, $navigationPattern->discovery),

            $this->generatedComponents,
            new Elements\StandaloneFormControlConverter($readableFormControlBlockConverter, $this->formRuntimeIslandRecorder),
            $linkCarriers,
            new Elements\RenderNeutralFlowWrapperConverter($this->renderNeutral, $flowContainerConverter),
            $customBlockGenerator,
            $inertElements,
            new Elements\OrphanListItemConverter($this->runtimeIslands, $this->sourceElementClassifier, $this->richTextMaterializer, $this, $this->layoutShells, $this),
            new Elements\ScriptOwnedCheckoutRegionConverter($commercePattern, $this),
            new Elements\TransparentUnknownElementConverter($this->renderNeutral, $this->session, $this->generatedComponents, $flowContainerConverter, $this, $this->blockFactory),
            new Elements\CustomElementRuntimeConverter($this->session, $this->styleResolver, $this->sourceElementDescription, $this->runtimeIslands, $this->renderNeutral, $this->generatedComponents, $this),
        ));
    }

    /**
     * @param list<string> $properties
     * @return array<string, list<string>>
     */
    private function authorDeclaredValuesAtAnyViewport(DOMElement $element, array $properties): array
    {
        return $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, $properties);
    }

    /** Collaborator surface for {@see StyleResolver}. */
    private function createStyleResolutionContext(): StyleResolutionContext
    {
        return new StyleResolutionContext(
            fn (string $selector): array => $this->session->sourceStyleResolutionState()->parsedSelector($selector),
            fn (string $className): string => $this->styleResolver->promotedClassName($className),
            fn (string $url): string => $this->imageUrls->resolvedAssetUrl($url)
        );
    }

    private function createNavigationToggleRecognizer(): NavigationToggleRecognizer
    {
        // The panel probes run during recognition, after the suppressor is constructed.
        return new NavigationToggleRecognizer(
            $this->styleResolver,
            fn (DOMElement $element): bool => $this->navigationToggleSuppressor->isAssociatedNavigationTarget($element),
            fn (DOMElement $element): bool => $this->navigationToggleSuppressor->isEquivalentNavigationVariantCandidate($element),
            fn (DOMElement $element): bool => $this->navigationToggleSuppressor->isHiddenAtDefaultViewport($element)
        );
    }

    /** Collaborator surface for {@see NavigationToggleSuppressor}. */
    private function createNavigationToggleSuppressionContext(): NavigationToggleSuppressionContext
    {
        return new NavigationToggleSuppressionContext(
            $this->sourceVisibility,
            PatternRecognizerRegistry::createDefault(new ProbeBlockCreator(), $this->runtime, $this->sourceElementClassifier, $this->richTextMaterializer, $this->navigationToggleRecognizer),
            $this->patternProbeContext
        );
    }

    /** Collaborator surface for {@see SearchBlockConverter}. */
    private function createSearchBlockConversionContext(): SearchBlockConversionContext
    {
        return new SearchBlockConversionContext(
            $this->styleResolver,
        );
    }

    /** Collaborator surface for {@see NavigationStyleProjector}. */
    private function createNavigationStyleProjectionContext(): NavigationStyleProjectionContext
    {
        return new NavigationStyleProjectionContext(
            fn (string $selector): array => $this->session->sourceStyleResolutionState()->parsedSelector($selector),
            $this->stylesheetAssetStage->generated(...)
        );
    }

    /**
     * Collaborator surface for {@see ButtonLinkDispatcher}.
     */
    private function createButtonLinkDispatchContext(): ButtonLinkDispatchContext
    {
        return new ButtonLinkDispatchContext(
            $this->sourceElementClassifier,
            $this->styleResolver,
            $this,
            $this,
            $this->patternContext,
            $this->runtimeIslands,
            $this->formRuntimeIslandRecorder,
            $this->anchors,
            $this->runtime,
            $this->runtimeAuthoredButton(...),
            $this->richTextStylingHooks
        );
    }

    /**
     * Collaborator surface for {@see TableElementConverter}.
     */
    private function createTableElementContext(): TableElementContext
    {
        return new TableElementContext(
            $this->tableClassificationPolicy,
            $this->layoutTables->nestedLayoutTableColumnsBlock(...),
            $this->layoutTables->singleColumnLayoutTableGroupBlock(...),
            $this->layoutTables->mediaLayoutTableColumnsBlock(...),
            $this->layoutTables->tableEndingInTablesBlock(...),
            $this->tableAttributesBuilder->tableAttributes(...),
            function (DOMElement $table): bool {
                $roundTrips = function (DOMElement $table, ?\Closure $prepareCell = null): bool {
                    // A probe: the cells' SVG images materialize for real when the table is built.
                    $assets = $this->session->assetMaterializationState();
                    $checkpoint = $assets->checkpoint();
                    try {
                        return $this->tableClassificationPolicy->cellsRoundTripRichText($table, $this->richTextMaterializer->contentWithMaterializedSvgImages(...), $prepareCell);
                    } finally {
                        $assets->restore($checkpoint);
                    }
                };
                return $roundTrips($table) || $this->tableAttributesBuilder->reconcileTextlessCellElements(
                    $table,
                    $this->emptyVisualRetention->isPseudoPaintedRichTextInline(...),
                    $this->emptyElementFootprint->rendersNothing(...),
                    // An empty element can still be a link target, script mount point or event owner.
                    fn (DOMElement $element): bool => array() !== array_filter(
                            SourceDom::subtreeElements($element),
                            fn (DOMElement $node): bool => '' !== SourceDom::attr($node, 'id') || '' !== SourceDom::attr($node, 'name')
                                || $this->emptyVisualRetention->blockEmptyVisualIdentity($node)
                                || $this->emptyVisualRetention->inlineEmptyVisualIdentity($node)
                        ),
                    $roundTrips
                );
            },
            (new Elements\RowlessTableLowering($this, $this->session, $this->styleResolver, $this->emptyElementFootprint, $this->runtimeIslands, $this->layoutTables))->block(...)
        );
    }

    /**
     * Collaborator surface for {@see UnsupportedElementRecorder}.
     */
    private function createUnsupportedElementContext(): UnsupportedElementContext
    {
        return new UnsupportedElementContext(
            $this->session,
            $this->generatedComponents->generatedBlock(...),
            $this->sourceElementDescription,
                    );
    }

    /**
     * Collaborator surface for {@see RichTextElementConverter}.
     */
    private function createRichTextElementContext(): RichTextElementContext
    {
        return new RichTextElementContext(
            $this->authoredMarqueeRecognizer->authoredMarqueeBlock(...),
            $this->emptyVisualRetention->hasEmptyVisualInlineChild(...),
            $this->authorLayoutOwnership->hasBoxChromeWrapperStyling(...),
            $this->runtimeIslands,
            fn (DOMElement $element): ?array => $this->paragraphImages->unwrappedParagraphImageBlock($element),
            $this->anchors->mixedMediaLinkGroupFromParagraph(...),
            $this->linkedIconTextRows->fromParagraph(...),
            $this->text(...),
            $this,
            $this->emptyInlineGeometry->emptyInlineGeometryBlock(...),
            function (DOMElement $element, array &$fallbacks): ?array {
                $block = $this->patterns($element, $fallbacks, array( DetailsPattern::class ));
                if ( null !== $block ) {
                    $this->session->rememberNativeDisclosure($element);
                }
                return $block;
            },
            $this->svgMaterializer->decorativeTextSvgBlock(...),
            function (DOMElement $element, array &$fallbacks): ?array {
                return $this->textlessMedia->mediaBlockFromTextlessElement($element, $fallbacks);
            },
            $this->emptyVisualRetention->shouldPreserveEmptyVisualElement(...),
            $this->paragraphImages->boxedImageMark(...),
            $this->emptyVisualRetention->hasMeaningfulTextlessInline(...)
        );
    }

    private ?\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CodePresentation $codePresentation = null;
    private ?\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\TabTriggerPresentation $tabTriggerPresentation = null;

    /**
     * Collaborator surface for {@see TextLeafElementConverter}. Enumerating the
     * operations here is the point: the converter cannot reach transformer
     * state that is not listed.
     */
    private function createTextLeafElementContext(): TextLeafElementContext
    {
        return new TextLeafElementContext(
            $this->codePresentation ??= new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CodePresentation($this->styleResolver),
            $this
        );
    }

    /** @var array<string, string> Source box modifiers retained across island reduction. */
    private array $reducedButtonSourceBoxes = array();

    private function sourceBlockAttributeProjectionContext(): SourceBlockAttributeProjectionContext
    {
        return new SourceBlockAttributeProjectionContext(
            $this->session->authorStyleAnalysis(),
            $this->session->authorSelectorProjectionState(),
            $this->session->generatedSupportStylesheetState(),
            $this->reducedButtonSourceBoxes
        );
    }

    /** Backs {@see DomHelpersTrait::sourceTagProjectedClone()} with the session's author-selector tag markers. */
    protected function fallbackSourceTagMarker(string $tagName): string
    {
        return $this->session->authorSelectorProjectionState()->tagMarker($tagName);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function transform(string $html, array $options = array()): TransformerResult
    {
        [$html, $options] = self::withFlatNestedStyleRules($html, $options);
        [$html, $options, $this->ruleMatchClasses, $this->ruleMatchSources] = Style\RuleMatchSelectorCompilation::applyWithSources($html, $options);
        return $this->transformTimed($html, $options, new \Automattic\BlocksEngine\PhpTransformer\Support\StepTimer('transform.source_preparation'));
    }

    /**
     * Drop what only this document's conversion reads. The compilation is
     * cyclic, so the collector would otherwise trace every remembered match
     * and rule before it could free them.
     */
    public function release(): void
    {
        $this->wrapperCoalescer->release();
        $this->styleResolver->authorViewport->releaseOverlay();
        $this->session->release();
    }

    /**
     * Selector analysis and projection read flat style rules only. Desugar
     * native CSS nesting in every author stylesheet input first, so nested
     * rules are matched against the source like their flat equivalents.
     *
     * @param array<string, mixed> $options
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function withFlatNestedStyleRules(string $html, array $options): array
    {
        $styles = StyleTagScanner::scan($html);
        foreach ( array_reverse($styles) as $style ) {
            $content = $style['content'];
            $flat = self::flatStylesheet($content);
            if ( $flat === $content ) {
                continue;
            }
            $contentEnd = strrpos(substr($html, 0, $style['end_offset']), '</');
            if ( false === $contentEnd || substr($html, $contentEnd - strlen($content), strlen($content)) !== $content ) {
                continue;
            }
            $html = substr_replace($html, $flat, $contentEnd - strlen($content), strlen($content));
        }
        if ( is_string($options['static_css'] ?? null) ) {
            $options['static_css'] = self::flatStylesheet($options['static_css']);
        }
        foreach ( array( 'stylesheet_payloads', 'author_stylesheet_assets' ) as $key ) {
            if ( ! is_array($options[$key] ?? null) ) {
                continue;
            }
            foreach ( $options[$key] as $index => $asset ) {
                foreach ( array( 'content', 'cascade_content' ) as $field ) {
                    if ( is_array($asset) && is_string($asset[$field] ?? null) ) {
                        $options[$key][$index][$field] = self::flatStylesheet($asset[$field]);
                    }
                }
            }
        }
        return array( $html, $options );
    }

    /**
     * The flat rules the browser applies: nesting desugared and the
     * statements it ignores for their position dropped
     * ({@see CssStylesheetTransformer::withoutIgnoredStatements()}).
     */
    private static function flatStylesheet(string $css): string
    {
        return CssNestingFlattener::flatten(( new CssStylesheetTransformer() )->withoutIgnoredStatements($css));
    }

    /**
     * Put each compiled author selector's engine class on the source elements
     * the capture matched ({@see Style\RuleMatchSelectorCompilation}), before
     * any stage reads the source document, and record the original selectors
     * for compiled resting arms.
     */
    private function applyRuleMatchClasses(\DOMDocument $document): void
    {
        $this->session->authorSelectorProjectionState()->installCompiledSelectorSources($this->ruleMatchSources);
        if (array() === $this->ruleMatchClasses) return;
        $evidence = $this->session->boxTreeWrapperEvidence();
        foreach (iterator_to_array($document->getElementsByTagName('*')) as $element) {
            if (! $element instanceof DOMElement) continue;
            $classes = $this->ruleMatchClasses[$evidence->nodeId($element) ?? ''] ?? array();
            if (array() === $classes) continue;
            $element->setAttribute('class', trim($element->getAttribute('class') . ' ' . implode(' ', $classes)));
        }
    }

    /** @param array<string, mixed> $options */
    private function transformTimed(string $html, array $options, \Automattic\BlocksEngine\PhpTransformer\Support\StepTimer $timer): TransformerResult
    {
        $timer->start('transform.source_preparation');
        $selectedDocumentVisibility = EngineMarker::usesSelectedDocumentVisibility((string) ($options['declarative_state_html'] ?? $html));
        $this->blockMaterializer->configureDeviceVisibility($selectedDocumentVisibility);
        $validationEvidence = \Automattic\BlocksEngine\PhpTransformer\Contract\ValidationEvidencePolicy::fromOptions($options);
        $context = TransformationOptions::context($options);
        $startedAt = hrtime(true);
        $this->session->installTransformOptions($options);
        $this->documentAuthorCss = '';
        $sharedStylesheetPaths = TransformOptions::sharedStylesheetPaths($options);
        $staticCss = (string) ($options['static_css'] ?? '');
        $styleAnalysis = $this->stylesheetAnalysisComposer->composedStyleAnalysis(
            $this->stylesheetAnalysisComposer->stylesheetPayloads($html, $staticCss, $options)
        );
        $this->session->sourceStyleResolutionState()->installStylesheetAnalysis(StaticClassPromotions::detect($html), $styleAnalysis, $this->styleResolver->hiddenState()->hiddenStateStyleRules(...));
        $provenance               = array(
            array_merge(array(
                'source_format' => 'html',
                'input_bytes'   => strlen($html),
                'transformer'   => HtmlTransformer::class,
            ), $this->session->transformationProvenanceState()->fallback()),
        );

        $timer->start('transform.source_parse');
        $sourceBodyClasses = $this->documentEnvelope->documentBodyClassNames($html);
        // A site file, a whole document or anything with author CSS; `html` names a source without a path.
        $isPage = ! in_array($this->session->sourcePath(), array( '', 'html' ), true) || '' !== trim($staticCss) || 1 === preg_match('/<(?:!doctype|html|body|style)\b/i', $html);
        $this->session->installSourceDocument($this->documentEnvelope->documentRootTheme($html), NativeGetFormBlockBuilder::declaredDocumentHosts($html), $isPage);
        $normalizedHtml = CaptureReplayScripts::withoutReplayScripts(
            SourceDom::normalizeHtml5VoidElements($this->documentEnvelope->documentBodyHtml($this->documentEnvelope->protectHeadingParagraphs($this->documentEnvelope->normalizeExplicitPlaintextElements($html)), $this->session->boxTreeWrapperEvidence()->hasEvidence()))
        );
        $document = HtmlSerialization::parseFragment('<body>' . $normalizedHtml . '</body>');
        Support\SourceDocumentEnvelope::restoreHeadingParagraphs($document);
        // Site evidence names source boxes: find them before lowering edits the document.
        $sourceBody = $document->getElementsByTagName('body')->item(0);
        if ($sourceBody instanceof DOMElement) $this->wrapperCoalescer->keepSharedPageFrame(Support\SharedPageFrame::elements($sourceBody, ArrayField::array($options, 'shared_page_frame')));
        $scriptHooks = $this->scriptHooks = $sourceBody instanceof DOMElement && is_string($options['script_hooks'] ?? null)
            ? new Diagnostics\ScriptHookEvidence($sourceBody, $options['script_hooks'])
            : null;
        $hookAnchors = array();
        // Read capture node identity into the evidence and remove the carrier
        // before any stage reads or serializes the source document.
        $this->session->boxTreeWrapperEvidence()->bindSourceDocument($document, $html);
        $this->applyRuleMatchClasses($document);
        // Product JSON-LD may arrive as document metadata after an inert script policy removed its tag.
        $singleProduct = SchemaProductEvidence::singleProduct((string) ($options['declarative_state_html'] ?? $html), is_array($options['structured_data'] ?? null) ? $options['structured_data'] : array());
        $hasSingleProduct = null !== $singleProduct;
        $singleProductSoldOut = 'outofstock' === ($singleProduct['stock_status'] ?? null);
        CommerceStructureRecognizer::registerSourceDocument($document, $hasSingleProduct, Patterns\CatalogProductEvidence::fromOption($options['catalog_products'] ?? null));
        if ( Support\SourceDocumentEnvelope::isDocument($html) ) {
            Classification\FormControlClassifier::registerWholeDocument($document);
        }

        $resultComposer = new HtmlResultComposer();
        $selectorCache = $this->session->sourceStyleResolutionState()->selectorMatchCache;

        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return $timer->result($resultComposer->emptyBody($html, $provenance, $context, $startedAt, $selectorCache));
        }
        $timer->start('transform.source_normalization');
        SourceDom::removeIntegerKeyAttributes($body);
        SourceDom::removeNonRenderingSvgAttributes($body);
        SourceDom::unwrapLineBreakOnlyLinks($body);
        SourceDom::normalizeHashbangPlaceholders($body);
        // Resolve before dispatch: controls, rich text, and preserved markup
        // serialize source images without passing through native image lowering.
        $this->imageUrls->resolveSourceImages($body);
        $this->imageUrls->embedSvgRasterImages($body);
        \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgDefinitionClips::rewriteInlineStyles($body, $this->styleResolver);
        CapturedNavigationPanels::restoreNative($body);
        CapturedNavigationPanels::restoreRestingStates($body);
        // Capture evidence, not content: read before anything serializes the source.
        $this->session->installCapturedGlyphColors(CapturedGlyphColor::detach($body));
        $this->session->installCapturedDisclosureClasses(CapturedDisclosureIcon::detachStateClasses($body));
        $this->session->installCapturedDisclosureIcons(CapturedDisclosureIcon::detach($body));
        $this->session->reusableComponentState()->liftRestingNavigation($body, $this->session->authorSelectorProjectionState());
        $authorDeclares = fn (DOMElement $element, array $properties): bool => array() !== $this->styleResolver->authorDeclaredPropertyValues($element, $properties);
        if ( QuirksModeSource::isQuirksMode($html) ) {
            QuirksModeSource::normalize($body, $this->styleResolver->authorDeclaredPropertyValues(...));
        }
        Support\PageLayoutBlockquote::normalize($body, $authorDeclares);

        if ( array() !== $sourceBodyClasses ) {
            $body->setAttribute('class', implode(' ', $sourceBodyClasses));
        }

        // Body-only parsing must retain the html ancestor that owns inherited
        // custom properties and participates in authored root selectors.
        \Automattic\BlocksEngine\PhpTransformer\Support\DocumentRootAttributes::restoreRoot($body, $html);
        $this->session->installCapturedButtonActions(CopyToClipboardConverter::detachActions($body));
        // Document metadata (`<link>`, `<meta>`, `<base>`, `<title>`) generates no
        // rendered box and belongs in `<head>`, but browsers tolerate it anywhere
        // in `<body>` and static captures occasionally leak it into content
        // (templating artifacts, crawler quirks). Left in place it carries no
        // visual or textual content of its own, yet its raw tag still matches the
        // generic element gates every other converter relies on, so an otherwise
        // convertible parent falls back to a core/html block. Pruning it before
        // any element dispatch begins keeps the parent eligible for native
        // conversion and keeps every downstream pass — style matching, selector
        // projection, rich-text materialization — from ever observing it.
        NonRenderedMetadata::prune($body);
        // Before anything reads an image's surroundings.
        $deviceImageNotes = Support\DeviceImageSources::fold($body);
        // Before author selectors are prepared: a marker recorded for a
        // redundant hide would outlive the class.
        SourceDom::dropNestedDeviceIslandClasses($body);
        // Prune before selector/layout analysis so neither frames nor emptied
        // checkout wrappers can contribute a block or captured box geometry.
        $paymentWidgetFindings = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\PaymentProcessorWidgetPruner::prune($body);
        // Saved block markup re-enters as source; invert save shapes that moved
        // source identity onto synthesized wrappers before anything reads them.
        OwnSaveShapeInverter::invert($body, fn (DOMElement $element): bool => array() !== $this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional'));
        $this->navigationBlockNormalizer->hydrateDuplicateSubmenus($body);
        DeclarativeCounterMaterializer::materialize($body, (string) ($options['declarative_state_html'] ?? ''));
        // Remove wrapper-convention custom elements before author selectors are
        // prepared, so style projection and component promotion both observe the
        // content rather than the source's wrapping convention.
        $this->documentAuthorCss = $this->stylesheetAnalysisComposer->combinedAuthorStylesheet($html, $staticCss);
        $this->retainedCustomWrapperHooks = $this->wrapperConventions->unwrapConventionWrappers($body, $this->documentAuthorCss);
        // The popup that orders a product listing becomes a select a shop can wire.
        // Author styles are not prepared yet, so card artwork counts without being materialized.
        $commerce = new CommerceStructureRecognizer(
            $this->sourceElementClassifier,
            static fn (DOMElement $svg): ?array => SourceDom::svgHasDrawableContent($svg) ? array( 'src' => '', 'alt' => '' ) : null
        );
        (new Elements\ListingSortPopupLowering($commerce, $authorDeclares))->lower($body, static fn (): bool => (bool) ($options['source_has_purchase_affordance'] ?? $commerce->hasPurchaseAffordance($body)));
        Elements\DatePickerLowering::lower($body);
        $timer->start('transform.author_selector_preparation');
        // The boxes of options no visitor can open stay while markers are
        // named, which read the elements around them, but no rule is read for them.
        $optionLists = new Elements\UnopenedOptionLists($this->session, $authorDeclares);
        $unopenedOptions = $this->session->usesFallbackReductionMode() ? array() : $optionLists->options($body, (string) ($options['declarative_state_html'] ?? $html));
        $this->authorSelectorSemanticPreparer->prepare($html, $staticCss, $body, $options, $this->session, $optionLists::boxes($unopenedOptions));
        $optionLists->keepText($unopenedOptions);
        $this->session->fallbackEmitter()->configure($this->session->transformationProvenanceState()->fallback(), $this->session->runtimeBehaviorState()->runtimeScriptMetadata(), $this->session->runtimeSelectorState(), $this->session->authorSelectorProjectionState()->tagMarkers());
        // Author-selector preparation marks source nodes for later projection.
        // General style matching begins only after those source mutations settle.
        $this->session->sourceStyleResolutionState()->invalidateSelectorMatches();
        $this->styleResolver->inlineStyle()->dropAuthorOverriddenInlineDeclarations($body);
        $this->session->sourceStyleResolutionState()->invalidateSelectorMatches();
        // The title of a frame a picture fills is the picture's.
        (new Elements\ImageFrameTitleLowering($this->session->boxTreeWrapperEvidence(), $this->session->authorStyleAnalysis(), $this->runtimeIslands))->lower($body);
        // Before any element is lowered, a solid layer the capture proves lies
        // behind a box's content becomes the box's background, and an empty
        // solid fill that covers its paint-free layer becomes the layer's.
        $fills = new Elements\SolidFillLayerLowering($this->session->boxTreeWrapperEvidence(), $this->session->authorStyleAnalysis(), $this->session->sourceStyleResolutionState(), $this->styleResolver, $this->runtimeIslands);
        if (0 < (new Elements\CoveringLayerLowering($this->session->boxTreeWrapperEvidence(), $this->session->authorStyleAnalysis(), $this->styleResolver, $this->runtimeIslands, $fills, $this->session->authorSelectorProjectionState()))->lower($body)) {
            $this->session->sourceStyleResolutionState()->invalidateSelectorMatches();
        }
        $fills->lower($body);
        // Author-written desktop/mobile copies of one content lower to one block.
        if ((new Elements\AuthorDeviceCopyLowering($this->styleResolver, $this->session->layoutGeometryState(), $this->session->authorSelectorProjectionState()))->lower($body, $this->session->authorStyleAnalysis()->combinedCss())) {
            $this->session->sourceStyleResolutionState()->invalidateSelectorMatches();
        }
        $this->hiddenDisclosures = new Elements\HiddenDisclosures($this->session->sourceStyleResolutionState(), $this->session->authorSelectorProjectionState(), $this->runtimeIslands);
        $this->hiddenDisclosures->wrapPairs($body);
        // A menu row's "More" panel becomes the submenu of the item that opens it.
        if ( CapturedOverflowMenu::nest($body, $this->styleResolver->hiddenState()->isVisuallyHiddenAtRest(...)) ) {
            $this->session->sourceStyleResolutionState()->invalidateSelectorMatches();
        }
        $this->styleResolver->hiddenState()->collectEditorHiddenStateFindings($body);
        $this->session->reusableComponentState()->installRecognition($this->reusableComponentRecognizer->recognize($body));
        $chromeJournal = $options['chrome_journal'] ?? null;
        $this->chromeJournal = is_array($chromeJournal) && ($chromeJournal['store'] ?? null) instanceof ChromeJournalStore
            ? new ChromeJournal($this->session, $chromeJournal['store'], $body, ArrayField::array($chromeJournal, 'selectors'), $options)
            : null;

        // Preserve the binding through converters that save only the link URL.
        foreach ($body->getElementsByTagName('a') as $link) {
            if ('true' === trim($link->getAttribute(CaptureEvidence::AUTHOR_PROFILE))) {
                $link->setAttribute('href', \Automattic\BlocksEngine\PhpTransformer\Support\AuthorProfileReference::source($link->getAttribute('href')));
            }
            $link->removeAttribute(CaptureEvidence::AUTHOR_PROFILE);
        }
        $timer->start('transform.conversion');
        $fallbacks = array_map(
            fn (array $finding): array => FallbackDiagnostic::build($finding, $this->session->transformationProvenanceState()->fallback()),
            $paymentWidgetFindings
        );
        \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DocumentReferenceIndex::install($document, $this->documentAuthorCss);
        \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\InteractiveSurface::indexDocument($document);
        try {
            FormRuntimeRequirementAnalyzer::indexSourceBehavior($document, (string) ($options['declarative_state_html'] ?? ''));
            // Sub-steps name the conversion work that precedes the body walk.
            $interactionCandidates = $timer->measure('transform.conversion.source_relationships', function () use ($body): array {
                $interactionCandidates = $this->interactionFallbackReporter->interactionCandidates($body);
                $this->navigationToggleSuppressor->collectProjectedNavigationRelationships($body);
                $this->navigationToggleSuppressor->collectSupersededNavToggleSelectors($body);
                $this->navigationToggleSuppressor->collectSpentMenuCloseControls($body, $this->runtimeIslands);
                $this->navigationToggleSuppressor->collectSupersededCapturedSubmenuSelectors($body);
                $this->generatedComponentCandidates->collectGeneratedComponentCandidates($body);
                return $interactionCandidates;
            });
            $shellArtifacts = !array_key_exists('extract_global_shell', $options) || !empty($options['extract_global_shell'])
                ? $timer->measure('transform.conversion.global_shell', fn (): array => $this->globalShellArtifacts->globalShellArtifacts($body, (string) ($options['source'] ?? 'html'), false, max(0, (int) ($options['global_shell_context_depth'] ?? 0))))
                : array();
            $blocks = $this->navigationBlockNormalizer->normalize($this->convertChildren($body, $fallbacks, true), $this->session->transformationProvenanceState()->sources(), $this->session->transformationProvenanceState()->sourceBaseHiddenStates(), $this->session->transformationProvenanceState()->sourceCollapsedWrapperHiddenStates());
        } finally {
            FormRuntimeRequirementAnalyzer::releaseSourceBehavior($document);
            \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\InteractiveSurface::releaseDocument($document);
            \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DocumentReferenceIndex::release($document);
        }
        $blocks = $this->wrapperCoalescer->compressProjectedGroupChains($blocks);
        $timer->start('transform.fallback_reduction');
        $fallbacks = array_merge($fallbacks, $this->session->transformationEvidenceState()->responsiveImageFallbacks());
        $this->fallbackReconciliation->reconcileNativeListItemFallbacks($fallbacks, $blocks);
        $this->fallbackReconciliation->reconcileFormControlGroupFallbacks($body, $fallbacks);
        if (! $this->session->usesFallbackReductionMode()) {
            $blocks = $this->reduceCoreHtmlFallbackBlocks($blocks, $body);
        }
        $this->runtimeIslands->recordRuntimeIslandsForPreservedHtmlBlocks($blocks);
        $this->interactionFallbackReporter->appendInteractiveControlBehaviorLossFallbacks($body, $fallbacks);
        $this->commerceReporter->appendProductGridFallbacks($body, $fallbacks, $blocks, $options['source_has_purchase_affordance'] ?? null);
        $this->commerceReporter->appendCommerceControlsFallbacks($body, $fallbacks, $hasSingleProduct, $singleProductSoldOut, true === ($options['defer_card_products'] ?? false));
        $this->commerceReporter->appendCheckoutViewFallbacks($body, $fallbacks);
        // Inserted into a theme the engine does not own, core's flow layout
        // spaces group children with the host's block gap; encode the
        // source spacing on the blocks instead.
        if ( is_string($options['host_block_gap'] ?? null) && '' !== trim($options['host_block_gap']) ) {
            $blocks = (new HostBlockGapEncoder(
                $this->styleResolver,
                $this->blockFactory,
                $this->session,
                $this->styleResolver->typography()->documentRootFontSize($body) ?? 16.0
            ))->encode($blocks);
        }
        // A fallback's readable tree is the content a provider puts on the page
        // in place of the preserved island, so its blocks need the same
        // generated stylesheet as the page's own blocks. Serialized first:
        // serializing resets the runtime diagnostics of the page serialization.
        $timer->start('transform.serialization');
        // Geometry remains element-addressed throughout lowering. Only now,
        // after topology and appended-rule mutations, publish shared identities
        // in every tree (including chrome captured before the page walk).
        if (! $this->session->usesFallbackReductionMode()) {
            $geometryIdentity = new Style\DeclarationAddressedClasses();
            $geometryReplacements = $this->session->layoutGeometryState()->canonicalizeCarriers();
            $geometryAssets = $this->session->assetMaterializationState()->checkpoint();
            $geometryReplacements += $geometryIdentity->assetPathReplacements($geometryAssets, $geometryReplacements);
            $blocks = $geometryIdentity->rewrite($blocks, $geometryReplacements);
            $fallbacks = $geometryIdentity->rewrite($fallbacks, $geometryReplacements);
            $shellArtifacts = $geometryIdentity->rewrite($shellArtifacts, $geometryReplacements);
            $this->session->assetMaterializationState()->restore($geometryIdentity->rewrite($geometryAssets, $geometryReplacements));
        }
        // Every pass that moves an id or a form has run, so the tree now shows
        // which containers hold the form that prints these ids itself.
        $projections = $this->session->authorSelectorProjectionState();
        $blocks = Elements\CommentFormIds::release($blocks, $projections);
        $resolveImage = fn (string $url): string => $this->imageUrls->resolvedAssetUrl($url);
        $blocks = Support\DeviceImageSources::releaseInline($blocks, $deviceImageNotes, $resolveImage);
        Elements\AccordionPanelIds::release($blocks, $projections);
        foreach ( $shellArtifacts as &$shellArtifact ) {
            $shellBlocks = Support\DeviceImageSources::releaseInline(Elements\CommentFormIds::release($shellArtifact['_binding_blocks'], $projections), $deviceImageNotes, $resolveImage);
            Elements\AccordionPanelIds::release($shellBlocks, $projections);
            if ( $shellBlocks !== $shellArtifact['_binding_blocks'] ) {
                $shellArtifact['_binding_blocks'] = $shellBlocks;
                $shellArtifact['block_markup'] = $this->runtime->serializeBlocks($shellBlocks);
            }
        }
        unset($shellArtifact);
        $readableMarkup = '';
        foreach ($fallbacks as &$fallback) {
            if ( is_array($fallback['readable_blocks'] ?? null) && array() !== $fallback['readable_blocks'] ) {
                $fallback['readable_blocks'] = Support\DeviceImageSources::releaseInline($fallback['readable_blocks'], $deviceImageNotes, $resolveImage);
                $readableMarkup .= $this->runtime->serializeBlocks(DefaultCommentAttributes::strip($fallback['readable_blocks']));
                // A fieldset's legend travels as its group's label, outside the markup.
                if ( str_contains((string) json_encode($fallback['readable_blocks']), self::LOWERED_PARAGRAPH_CLASS) ) {
                    $readableMarkup .= ' ' . self::LOWERED_PARAGRAPH_CLASS;
                }
            }
        }
        unset($fallback);
        $this->fallbackBindings->anchorPurchaseControlRuns($blocks, $fallbacks);
        $serializedBlocks = $this->runtime->serializeBlocks(DefaultCommentAttributes::strip($blocks));
        $this->fallbackBindings->finalize($fallbacks, $blocks, $serializedBlocks);
        $cartLinks = $this->commerceReporter->cartOpenerDeclarations($body);
        // Chrome may serialize differently from its page copy. Resolve each
        // opener against the exact captured part, preserving that identity.
        $resolvedCartLinks = array();
        foreach ( $shellArtifacts as &$shellArtifact ) {
            $partLinks = 'artifact-shared-shell' === ($options['source_scope'] ?? '')
                ? array_values(array_filter($cartLinks, static fn (array $link): bool => str_starts_with($link['selector'], $shellArtifact['_binding_source_selector'] . ' > ')))
                : array();
            $this->fallbackBindings->finalize($partLinks, $shellArtifact['_binding_blocks'], $shellArtifact['block_markup']);
            foreach ( $partLinks as $link ) {
                if ( empty($link['binding']) ) continue;
                $link['binding']['source_path'] = $shellArtifact['source_path'];
                $link['_binding_owner_markup'] = $shellArtifact['block_markup'];
                $resolvedCartLinks[] = $link;
                $cartLinks = array_values(array_filter($cartLinks, static fn (array $candidate): bool => $candidate['selector'] !== $link['selector']));
            }
            $scriptHooks?->collect($shellArtifact['_binding_blocks'], $this->session->transformationProvenanceState(), $hookAnchors);
            unset($shellArtifact['_binding_blocks'], $shellArtifact['_binding_source_selector']);
        }
        unset($shellArtifact);
        $this->fallbackBindings->finalize($cartLinks, $blocks, $serializedBlocks);
        $resolvedCartLinks = array_merge($resolvedCartLinks, array_values(array_filter($cartLinks, static fn (array $link): bool => ! empty($link['binding']))));
        $reusableComponentRecognition = $this->session->reusableComponentState()->report($this->session->assetMaterializationState()->assets());
        // Resolve against emitted blocks while the existing source provenance
        // IDs are still attached. Declaration-addressed classes are rewritten below.
        $authorLayoutTopologyFindings = $this->session->transformationEvidenceState()->authorLayoutTopologyFindings($blocks);
        // Capture ownership before resolveBlockPaths consumes the internal IDs.
        // Shared-shell compilation can materialize a source control more than
        // once; the collector observes each DOM identity only once.
        $buttonElements = $this->session->transformationProvenanceState()->sourceElementsOfBlockType($blocks, 'core/button');
        $keptWrappers = $this->session->wrapperRefusalLedger()->keptWrappers($blocks, $this->session->transformationProvenanceState());
        $scriptHooks?->collect($blocks, $this->session->transformationProvenanceState(), $hookAnchors);
        $sourceProvenance = $this->session->transformationProvenanceState()->resolveBlockPaths($blocks);
        $responsiveCounterpartContracts = (new ResponsiveCorrespondence())->declare($blocks, $sourceProvenance);
        $this->session->authorSelectorProjectionState()->confirmRichTextCarriers($serializedBlocks);
        $authorStylesheets = new AuthorStylesheetMaterialization(
            $this->session,
            $this->styleResolver,
            $this->authorStylesheetProjector,
            $this->navigationStyleProjector,
            $this->stylesheetAssetStage,
            $serializedBlocks,
            $sharedStylesheetPaths,
            ! empty($options['project_only_matched_author_rules']),
            ! empty($options['native_document_context']),
            $this->session->sourcePath(),
            $selectedDocumentVisibility
        );
        $authorStylesheetProjections = $timer->measure('transform.serialization.author_stylesheet_projections', fn (): array => $authorStylesheets->projections());
        $runtimeScriptProjections = RuntimeScriptProjections::collect($this->session);
        $timer->start('transform.stylesheet_materialization');
        $closedStateRepairs = $authorStylesheets->materialize(
            $html,
            $staticCss,
            true !== ($options['skip_author_stylesheet_materialization'] ?? false),
            $serializedBlocks . $readableMarkup,
            $sourceProvenance,
            $authorStylesheetProjections,
            is_string($options['author_layer_order'] ?? null) ? $options['author_layer_order'] : null
        );
        // The editor reaches anchored source boxes through their editor anchor
        // classes; the after-author content-box restatements follow the
        // author rules there as they do on the front end.
        $this->navigationStyleProjector->materializeEditorStaticStateStylesheet(
            $authorStylesheets->canvasCss()
            . ( '' === $authorStylesheets->contentBoxCss() ? '' : "\n\n" . $authorStylesheets->contentBoxCss() ),
            $serializedBlocks,
            $closedStateRepairs
        );
        // Publish declaration addresses only after every generated support
        // family has contributed. Provisional source bindings never escape
        // this compilation boundary as the identity of a control's styles.
        $timer->start('transform.class_identity_rewrite');
        $classIdentity = new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DeclarationAddressedClasses();
        $assets = $this->session->assetMaterializationState()->checkpoint();
        // Author projections may already be materialized; count each source
        // sheet once, then the generated sheets in their cascade placements.
        // Isolated fallback fragments transfer structured support records to
        // their owning compilation. Keep provisional keys until that owner
        // has collected its complete rule set and finalizes once.
        $classReplacements = $this->session->usesFallbackReductionMode() ? array() : $classIdentity->replacements(array_merge(
            $authorStylesheetProjections,
            array_values(array_filter($assets, static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && (array() === $authorStylesheetProjections || 'author-css' !== ($asset['source'] ?? ''))))
        ));
        // Projection records can still refer to their original source-bound
        // geometry names. Rebase those late-produced facts as well.
        $classReplacements += $geometryReplacements ?? array();
        $classReplacements += $classIdentity->assetPathReplacements($assets, $classReplacements);
        $blocks = $classIdentity->rewrite($blocks, $classReplacements);
        $fallbacks = $classIdentity->rewriteBindings($fallbacks, $serializedBlocks, $classReplacements);
        foreach ( $resolvedCartLinks as $link ) {
            $ownerMarkup = $link['_binding_owner_markup'] ?? $serializedBlocks;
            unset($link['_binding_owner_markup']);
            $link = $classIdentity->rewriteBindings($link, $ownerMarkup, $classReplacements);
            $this->session->transformationEvidenceState()->recordConversionDiagnostic($link);
        }
        $serializedBlocks = $classIdentity->rewrite($serializedBlocks, $classReplacements);
        $sourceProvenance = $classIdentity->rewrite($sourceProvenance, $classReplacements);
        $shellArtifacts = $classIdentity->rewrite($shellArtifacts, $classReplacements);
        $authorStylesheetProjections = $classIdentity->rewrite($authorStylesheetProjections, $classReplacements);
        $runtimeScriptProjections = $classIdentity->rewrite($runtimeScriptProjections, $classReplacements);
        $responsiveCounterpartContracts = $classIdentity->rewrite($responsiveCounterpartContracts, $classReplacements);
        $reusableComponentRecognition = $classIdentity->rewrite($reusableComponentRecognition, $classReplacements);
        $projectedSelectorBindings = $classIdentity->rewrite($authorStylesheets->projectedSelectorBindings(), $classReplacements);
        $this->session->assetMaterializationState()->restore($classIdentity->rewrite($assets, $classReplacements));
        // Projection has finished its broad selector scans. Validation and
        // design usage can rebuild candidates on demand, while keeping the
        // already matched rules and cumulative conversion counters.
        $selectorCache->releaseCandidateLists();
        $this->session->authorStyleAnalysis()->selectorMatchCache()->releaseCandidateLists();
        $validation = $this->validation->validate($timer, $body, $blocks, $serializedBlocks, $sourceProvenance, $shellArtifacts, $fallbacks, $html, $staticCss, $validationEvidence, $projectedSelectorBindings, $this->session->sourcePath());
        $validationOutcome = $validation->outcome;
        $diagnostics = $validation->diagnostics;
        foreach ( $this->session->transformationEvidenceState()->glyphColorUndecodableFindings() as $finding ) {
            $diagnostics[] = ConversionFindingContract::withClassification($finding);
        }
        $headMetadata = HeadMetadataReport::fromHtml($html);
        $authorLayoutTopologyFindings = $classIdentity->rewrite($authorLayoutTopologyFindings, $classReplacements);
        $this->session->sourceStyleResolutionState()->recordMatchWork($this->analysisCache);
        $nativeTargetBlocks = $this->runtime->availableCoreBlockNames();
        $bundledSnapshotBlocks = $this->runtime->bundledCoreBlockNames();
        $runtimeRegisteredBlocks = $this->runtime->runtimeRegisteredCoreBlockNames();
        $capabilityMatrix = (new CoreBlockCapabilityMatrix($this->runtime))->coverage($nativeTargetBlocks, $runtimeRegisteredBlocks);
        $supportedBlocks = $capabilityMatrix['supported_blocks'];
        $ownershipPaths = BlockCompilationOutput::editabilityOwnershipPaths($sourceProvenance);
        $generatedCarrierCss = $this->session->assetMaterializationState()->engineSupportCss();
        // Selector projection may install engine marker classes on the analysis
        // document root (root-owned attribute states). Only the real root
        // registry can materialize them, so they travel with the compilation
        // facts instead of dying with the analysis DOM.
        $documentRootMarkers = EngineMarker::onDocumentRoot($document);
        // Design usage is observation after conversion. Cache metrics report
        // conversion work, so they are read before the collector reuses the
        // resolver's caches.
        $conversionSelectorCache = clone $selectorCache;
        $timer->start('transform.validation.design_usage');
        $designUsageCollector = new DesignUsageCollector($this->styleResolver, $this->session->boxTreeWrapperEvidence());
        $designUsage = $designUsageCollector->collect($body, $buttonElements, $this->session->transformationEvidenceState()->providerFormSubmits());
        foreach ( $designUsageCollector->schemeColorFindings() as $finding ) {
            $diagnostics[] = ConversionFindingContract::withClassification($finding + array('source' => HtmlTransformer::class));
        }
        $timer->start('transform.validation.editability');
        $editabilityReport = (new EditabilityReport())->fromBlocks($blocks, (string) ($options['source'] ?? ''), $serializedBlocks, $generatedCarrierCss, $ownershipPaths['runtime'], $ownershipPaths['visual'], $sourceProvenance, $this->session->requireGeneratedBlockRegistry()->definitions());
        $editabilityReport = (new EditabilityReport())->withKeptWrappers($editabilityReport, $keptWrappers);
        $timer->start('transform.result_composition');
        $blockCompilationOutput = new BlockCompilationOutput(
            sourceProvenance: $sourceProvenance,
            editabilityReport: $editabilityReport,
            responsiveCounterpartContracts: $responsiveCounterpartContracts,
            layoutGeometryProof: $this->session->layoutGeometryState()->proofProvenance(),
            reusableComponents: $reusableComponentRecognition,
            runtimeIslands: $this->session->runtimeDomState()->islands(),
            generatedBlocks: $this->session->requireGeneratedBlockRegistry()->definitions(),
            gutenbergGaps: GutenbergGaps::collect($this->session, $blocks),
            interactionCandidates: $interactionCandidates,
            supersededSelectors: $this->session->runtimeSelectorState()->supersededSelectors(),
            authorStylesheetProjections: $authorStylesheetProjections,
            runtimeScriptProjections: $runtimeScriptProjections,
            shellArtifacts: $shellArtifacts,
            coreHtmlFallbackEvidence: CoreHtmlFallbackEvidence::fromBlocks($blocks, $fallbacks, $sourceProvenance),
            validationOutcome: $validationOutcome,
            documentRootMarkers: $documentRootMarkers,
            designUsage: $designUsage,
            scriptHookEvidence: null === $scriptHooks ? array() : array(
                'rows' => $scriptHooks->rows($this->session->runtimeSelectorState()->supersededSelectors()),
                'anchors' => $classIdentity->rewrite($hookAnchors, $classReplacements),
                'inline_owners' => $classIdentity->rewrite($scriptHooks->inlineOwners(), $classReplacements),
            )
        );

        return $timer->result($resultComposer->result(array(
            'source' => HtmlTransformer::class,
            'html' => $html,
            'blocks' => $blocks,
            'serialized_blocks' => $serializedBlocks,
            'assets' => $this->session->assetMaterializationState()->assets(),
            'fallbacks' => $fallbacks,
            'provenance' => $provenance,
            'context' => $context,
            'started_at' => $startedAt,
            'selector_cache' => $conversionSelectorCache,
            'diagnostics' => array_merge($diagnostics, $this->session->transformationEvidenceState()->conversionDiagnostics()),
            'supported_blocks' => $supportedBlocks,
            'native_target_blocks' => $nativeTargetBlocks,
            'bundled_snapshot_blocks' => $bundledSnapshotBlocks,
            'runtime_registered_blocks' => $runtimeRegisteredBlocks,
            'capability_matrix' => $capabilityMatrix,
            'head_metadata' => $headMetadata,
            'runtime_dom_contracts' => $this->session->runtimeDomState()->preservations(),
            'runtime_dom_fallbacks' => $this->session->runtimeDomState()->fallbacks(),
            'block_validity_report' => $validation->blockValidityReport,
            'semantic_parity_report' => $validation->semanticParityReport,
            'content_round_trip_report' => $validation->contentRoundTripReport,
            'source_media_retention_report' => $validation->sourceMediaRetentionReport,
            'dead_projected_selectors_report' => $validation->deadProjectedSelectorsReport,
            'presentation_signals' => $this->session->transformationProvenanceState()->presentationSignals(),
            'frozen_hidden_state' => $this->session->transformationEvidenceState()->frozenHiddenStateFindings(),
            'dropped_link_wrappers' => $this->session->transformationEvidenceState()->droppedLinkWrapperFindings(),
            'gutenberg_incompatibilities' => $this->session->transformationEvidenceState()->gutenbergIncompatibilities(),
            'author_layout_topology_findings' => $authorLayoutTopologyFindings,
            'structure_signals' => $this->session->transformationProvenanceState()->structureSignals(),
            'script_metadata' => $this->session->runtimeBehaviorState()->scriptMetadata(),
            'source_target_projections' => $this->session->sourceTargetProjectionState()->correspondences(),
            'responsive_geometry_ambiguities' => $this->session->transformationEvidenceState()->responsiveGeometryAmbiguities(),
            'responsive_height_ambiguities' => $this->session->transformationEvidenceState()->responsiveHeightAmbiguities(),
            'grid_placement_carrier_findings' => $this->session->transformationEvidenceState()->gridPlacementCarrierFindings(),
            'unscoped_core_selector_drops' => $this->session->transformationEvidenceState()->unscopedCoreSelectorDrops(),
            'has_description_list_block' => $this->session->requireGeneratedBlockRegistry()->has(DescriptionListBlockGenerator::class),
        ), $blockCompilationOutput));
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @return array<int, array<string, mixed>>
     */
    public function reduceCoreHtmlFallbackBlocks(array $blocks, ?DOMElement $sourceRoot = null): array
    {
        return (new Elements\CoreHtmlIslandReducer(
            $this->runtimeIslands,
            $this->sourceBlockAttributeProjector,
            $this->session,
            function (string $html, array $sourceBoxes): array {
                $fragment = new self($this->runtime, $this->analysisCache);
                $fragment->reducedButtonSourceBoxes = $sourceBoxes;

                return array(
                    $fragment->transform($html, array( 'extract_global_shell' => false, 'fallback_reduction_mode' => true, 'destination_block_supports' => $this->session->destinationBlockSupports() ))->toArray(),
                    $fragment->session,
                );
            }
        ))->reduce($blocks, $sourceRoot);
    }

    private function convertChildren(DOMNode $parent, array &$fallbacks, bool $captureUnsupported = false, bool $preserveLinkContainers = false): array
    {
        $blocks = array();
        $unsupportedRuntimeMediaOwner = null;
        $ownerFallbackIndex = null;
        // The inline paragraph a following `<br>` ends a line of.
        $lineIndex = null;
        // The last node of the flex or grid item run already converted.
        $itemRunEnd = null;
        // Each converted child with the blocks it became.
        $converted = array();

        foreach ( $parent->childNodes as $child ) {
            if ( null !== $itemRunEnd ) {
                if ( $itemRunEnd === $child ) {
                    $itemRunEnd = null;
                }
                continue;
            }
            $itemRun = XML_TEXT_NODE === $child->nodeType || ($child instanceof DOMElement && 'br' === strtolower($child->tagName))
                ? $this->standaloneBreaks->itemRun($child)
                : null;
            if ( null !== $itemRun ) {
                $blocks[] = $this->createBlock('core/paragraph', array(
                    'className' => self::SYNTHETIC_PARAGRAPH_CLASS,
                    'content'   => implode('<br>', array_map($this->runtime->escapeHtml(...), $itemRun['texts'])),
                ));
                $lineIndex = null;
                $itemRunEnd = $itemRun['last'] === $child ? null : $itemRun['last'];
                continue;
            }
            if ( XML_TEXT_NODE === $child->nodeType ) {
                $text = trim($child->textContent ?? '');
                if ( '' !== $text ) {
                    $converted[] = array( $child, count($blocks) );
                    $blocks = array_merge($blocks, $this->text($text));
                    $lineIndex = Elements\StandaloneBreakLowering::inlineParagraphIndex($blocks);
                }
                continue;
            }

            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            // A bare text run in a flow container is already a synthetic
            // paragraph. Keep its adjacent script-owned value in that line.
            if (null !== $lineIndex && 'strong' === strtolower($child->tagName)
                && null !== $this->scriptHookInlineSlot($child) && '' === trim($child->textContent) && 0 === $child->childElementCount) {
                $content = BlockFactory::paragraphContent($blocks[$lineIndex]);
                if (null !== $content) {
                    $attrs = $blocks[$lineIndex]['attrs'];
                    $attrs['content'] = $content . $this->richTextMaterializer->content($child, includeElement: true);
                    $blocks[$lineIndex] = $this->blockFactory->rebuild($blocks[$lineIndex], $attrs);
                    continue;
                }
            }
            $converted[] = array( $child, count($blocks) );
            if ( 'br' === strtolower($child->tagName) && null !== $lineIndex && $this->styleResolver->breakEndsInlineLine($child) ) {
                $blocks[$lineIndex] = Elements\StandaloneBreakLowering::endLine($blocks[$lineIndex]);
                continue;
            }
            $lineIndex = null;
            $blockCount = count($blocks);

            if ( $unsupportedRuntimeMediaOwner instanceof DOMElement
                && 'svg' === strtolower($child->tagName)
                && $this->sourceElementClassifier->isDependentRuntimeMediaMask($child)
                && is_int($ownerFallbackIndex)
            ) {
                $this->recordDependentRuntimeMediaMaskLoss($unsupportedRuntimeMediaOwner, $child, $fallbacks, $ownerFallbackIndex);
                $unsupportedRuntimeMediaOwner = null;
                $ownerFallbackIndex = null;
                continue;
            }

            // Pairing is deliberately bounded to adjacent element siblings.
            $unsupportedRuntimeMediaOwner = null;
            $ownerFallbackIndex = null;
            if ( $this->standaloneBreaks->isBreak($child) ) {
                $blankLines = $this->standaloneBreaks->blocksFromBreak($child);
                if ( null !== $blankLines ) {
                    $blocks = array_merge($blocks, $blankLines);
                    continue;
                }
            }
            // WordPress supplies this document root at render time. Keep the
            // source DOM intact for selector/style analysis, but emit its children
            // as document siblings rather than an authored layout group.
            if ('div' === strtolower($child->tagName)
                && SourceDom::hasClass($child, 'wp-site-blocks')
                && $parent instanceof DOMElement
                && ('body' === strtolower($parent->tagName) || SourceDom::isDocumentVariantRoot($parent))
                && SourceDom::hasWordPressTemplateParts($child)
            ) {
                $blocks = array_merge($blocks, $this->convertChildren($child, $fallbacks, $captureUnsupported, $preserveLinkContainers));
                continue;
            }
            // A paint-free fill layer is its image's figure and its overlays.
            $layerBlocks = $preserveLinkContainers ? null : $this->fillLayerImages?->blocks(
                $child,
                function (DOMElement $overlay) use (&$fallbacks, $captureUnsupported): ?array {
                    return $this->convertElement($overlay, $fallbacks, $captureUnsupported);
                }
            );
            if ( null !== $layerBlocks ) {
                $blocks = array_merge($blocks, $layerBlocks);
                continue;
            }
            $fallbackOffset = count($fallbacks);
            // Link preservation needs the source box, not a generated block.
            // A plain div has no native attributes requiring shell transport;
            // keep its children editable without introducing Core flow spacing.
            $block = $preserveLinkContainers && 'div' === strtolower($child->tagName) && 0 === $child->attributes->length
                ? $this->createBlock('core/group', $this->authorLayoutOwnership->cssOwnedGroupAttributes($child), $this->convertChildren($child, $fallbacks, $captureUnsupported, true), $child)
                : $this->convertElement($child, $fallbacks, $captureUnsupported);
            if ( null !== $block ) {
                // Retain the public source boundary rather than private metadata.
                if (SourceDom::hasClass($child, 'wp-block-post-content')) {
                    $block['attrs']['className'] = trim(($block['attrs']['className'] ?? '') . ' wp-block-post-content');
                }
                $blocks[] = $block;
                $lineIndex = $blockCount + 1 === count($blocks) ? Elements\StandaloneBreakLowering::inlineParagraphIndex($blocks) : null;
            } elseif ( $this->sourceElementClassifier->isRuntimeMediaSurfaceElement($child) ) {
                $ownerSelector = SourceDom::elementSelector($child);
                for ( $index = $fallbackOffset; $index < count($fallbacks); ++$index ) {
                    if ( $ownerSelector === ($fallbacks[$index]['selector'] ?? null)
                        && in_array((string) ($fallbacks[$index]['diagnostic_code'] ?? ''), array( 'html_iframe_embed_fallback', 'html_unsupported_element', CustomElementRuntimeDependency::UNPROVEN_CODE ), true)
                    ) {
                        $unsupportedRuntimeMediaOwner = $child;
                        $ownerFallbackIndex = $index;
                        break;
                    }
                }
            }
        }

        if ( $parent instanceof DOMElement ) {
            $blocks = $this->inlineFlows->joinPhrasingRuns($parent, $converted, $blocks);
        }

        return $preserveLinkContainers ? $blocks : ($this->overlaidImageLinks?->fold($parent, $blocks) ?? $blocks);
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    private function recordDependentRuntimeMediaMaskLoss(DOMElement $owner, DOMElement $mask, array &$fallbacks, int $fallbackIndex): void
    {
        $boundedHtml = SourceDom::boundedFallbackHtml(SourceDom::safeFallbackHtml($mask, $this->session->authorSelectorProjectionState()->tagMarkers()));
        $fallbacks[$fallbackIndex]['dependent_losses'][] = array(
            'relationship' => 'runtime_media_mask',
            'disposition' => 'omitted',
            'reason' => 'owner_surface_unsupported',
            'owner_selector' => SourceDom::elementSelector($owner),
            'selector' => SourceDom::elementSelector($mask),
            'tag' => 'svg',
            'html' => $boundedHtml['html'],
            'html_bytes' => $boundedHtml['bytes'],
            'html_truncated' => $boundedHtml['truncated'],
        );
    }

    /**
     * Wires everything only form dispatch uses: readable-form layout, composition
     * planning, runtime preservation, fallback findings, and login forms.
     */
    private function createFormDispatcher(
        FormControlMetadataBuilder $formControlMetadataBuilder,
        PseudoFormAnalyzer $pseudoFormAnalyzer,
        FormFallbackFindingContext $formFallbackContext,
        ReadableFormControlBlockConverter $readableFormControlBlockConverter,
        NativeGetFormBlockBuilder $nativeGetFormBlockBuilder,
        SearchBlockConverter $searchBlockConverter
    ): FormDispatcher
    {
        $readableFormBlockBuilder = new ReadableFormBlockBuilder(
            $formControlMetadataBuilder,
            $readableFormControlBlockConverter,
            $this->formRuntimeIslandRecorder,
            $this->runtimeIslands,
            fn (DOMElement $element): array => $this->authorLayoutOwnership->cssOwnedGroupAttributes($element),
            $this->authorLayoutOwnership,
            $this->styleResolver,
            $this,
            function (array $elements, array $innerBlocks, DOMElement $sourceElement): array {
                return $this->layoutShells->blockForElements($elements, $innerBlocks, $sourceElement, false, true);
            },
            // A field box keeps the frames the author styles: attributes, or a tag the author's selectors address.
            function (array $elements): ?array {
                $styled = array_values(array_filter($elements, fn (DOMElement $element): bool => $element->hasAttributes() || '' !== $this->session->authorSelectorProjectionState()->tagMarker($element->tagName)));
                return array() === $styled ? null : $this->layoutShells->blockForElements($styled, array(), $styled[0], true);
            },
            $this->session,
            $this,
            $this->renderNeutral,
            $this->standaloneBreaks,
            fn (DOMElement $form, array $block): ?array => $this->wrapperCoalescer->foldedForm($form, $block)
        );
        $formCompositionPlanner = new FormCompositionPlanner(
            $this->session,
            $this,
            $this->styleResolver,
            $this
        );
        $formRuntimeRequirementAnalyzer = new FormRuntimeRequirementAnalyzer(
            $this->runtimeIslands
        );
        $formSuccessPanelMetadataBuilder = new FormSuccessPanelMetadataBuilder(
            $this->session,
            $this->styleResolver->innerHtml(...)
        );
        $formFallbackFindingBuilder = new FormFallbackFindingBuilder($this->session,
            $formFallbackContext,
            $formControlMetadataBuilder,
            $formSuccessPanelMetadataBuilder,
            $pseudoFormAnalyzer
        );
        $loginBlockConverter = new LoginBlockConverter(
            $this,
            $this->session,
            $this->styleResolver,
            fn (DOMElement $form): array => $this->authorLayoutOwnership->isAuthorOwnedLayout($form)
                ? $this->authorLayoutOwnership->cssOwnedGroupAttributes($form, topologyChanged: true)
                : $this->styleResolver->presentationAttributes($form),
            function (DOMElement $control): ?array {
                $fallbacks = array();
                return $this->patterns($control, $fallbacks, array( Patterns\ButtonPattern::class ));
            }
        );
        return new FormDispatcher(new FormDispatchContext(
            $loginBlockConverter->loginBlockFromForm(...),
            $searchBlockConverter->searchBlockFromForm(...),
            $nativeGetFormBlockBuilder->build(...),
            $formCompositionPlanner->compose(...),
            fn (DOMElement $element, ?array $readableFormBlock, ?array $bindingBlock = null): array => $formFallbackFindingBuilder->build($element, $readableFormBlock, $bindingBlock, $readableFormBlockBuilder->layoutGraph()),
            $this->formRuntimeIslandRecorder->recordForm(...),
            $readableFormBlockBuilder->build(...),
            $formRuntimeRequirementAnalyzer->requiresPreservation(...),
            $pseudoFormAnalyzer->isProviderPseudoForm(...)
        ), $this, function (DOMElement $form): ?array {
            $control = $this->createCommercePattern()->cartControlForCardForm($form);
            if ( null === $control ) {
                return null;
            }
            $button = $this->authoredFormControlBlockConverter->button($control, true);
            return null !== $button ? $this->createBlock($button['blockName'], $button['attrs'], array(), $control) : null;
        });
    }

    private function createPatternContext(): PatternContext
    {
        return new PatternContext(
            $this->styleResolver,
            $this,
            new NavigationPatternContext(
                $this->styleResolver,
                $this->session,
                $this->navigationStyleProjector,
                $this->navigationToggleSuppressor,
                $this->runtimeIslands,
                $this->session->sourceTargetProjectionState(),
                $this->svgMaterializer,
                $this->projectedNavigation,
                isHiddenPresentationScaffolding: fn (DOMElement $element): bool => $this->inertScaffolding->isHiddenPresentationScaffolding($element, insideNavigation: true),
                emptyElementFootprint: $this->emptyElementFootprint,
                withDeviceVisibility: fn (array $attrs, DOMElement $element): array => $this->blockMaterializer->withDeviceVisibility($attrs, $element)
            ),
            new MediaPatternContext($this->styleResolver, $this->imageUrls, $this->imageDimensions, $this->session),
            new ColumnsPatternContext($this->styleResolver),
            new MarkupPatternContext(
                $this->session,
                $this->svgMaterializer->withReferencedDefinitions(...)
            ),
            new ButtonPatternContext(
                $this->styleResolver,
                $this->richTextMaterializer,
                $this,
                $this->session,
                $this->runtimeIslands
            ),
            new QuotePatternContext($this->styleResolver),
            new CodeWindowPatternContext($this->codePresentation ??= new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CodePresentation($this->styleResolver)),
            new LogoPatternContext(
                $this->styleResolver,
                function (DOMElement $element, array &$fallbacks): void { $this->session->fallbackEmitter()->captureInlineSvgFallback($element, $fallbacks); }
            ),
            $this->imageLowering,
            $this->sourceVisibility,
            new DisclosureControlPresentation(
                $this->styleResolver,
                $this->session->generatedSupportStylesheetState(),
                $this->svgMaterializer
            ),
            $this->styleResolver,
            $this->session,
            $this->richTextStylingHooks->inlineContent(...),
            $this->tabTriggerPresentation()
        );
    }

    private function tabTriggerPresentation(): \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\TabTriggerPresentation
    {
        return $this->tabTriggerPresentation ??= new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\TabTriggerPresentation($this->styleResolver, $this->session, $this->styleResolver->authorViewport);
    }

    /**
     * @param list<array<string, mixed>> $fallbacks
     * @return list<array<string, mixed>>
     */
    public function children(DOMElement $element, array &$fallbacks, bool $captureUnsupported, bool $preserveLinkContainers = false): array
    {
        $localFallbacks = array();
        $blocks = $this->convertChildren($element, $localFallbacks, $captureUnsupported, $preserveLinkContainers);
        $fallbacks = array_merge($fallbacks, $localFallbacks);

        return $blocks;
    }

    /**
     * @param list<array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    public function element(DOMElement $element, array &$fallbacks, bool $captureUnsupported): ?array
    {
        $localFallbacks = array();
        $block = $this->convertElement($element, $localFallbacks, $captureUnsupported);
        $fallbacks = array_merge($fallbacks, $localFallbacks);

        return $block;
    }

    /**
     * @param list<array<string, mixed>> $fallbacks
     * @param list<string> $excludedTags
     * @return list<array<string, mixed>>
     */
    public function childrenWithoutTags(DOMElement $element, array &$fallbacks, array $excludedTags): array
    {
        $localFallbacks = array();
        $blocks = $this->convertChildrenWithoutTags($element, $localFallbacks, $excludedTags);
        $fallbacks = array_merge($fallbacks, $localFallbacks);

        return $blocks;
    }

    /**
     * @param list<array<string, mixed>> $fallbacks
     * @param list<class-string<\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternRecognizerInterface>> $allowed
     * @return array<string, mixed>|null
     */
    public function patterns(DOMElement $element, array &$fallbacks, array $allowed): ?array
    {
        if ( $this->runtimeIslands->retainsDataAttributeRuntimeTargetInShell($element) ) {
            return null;
        }
        $cover = array(\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CoverPattern::class) === $allowed;
        if ($cover) {
            $declined = $this->declinedCovers ??= new \SplObjectStorage();
            if (!$this->canSpeculate() || isset($declined[$element])) return null;
            ++$this->speculativeConversionDepth;
        }
        try {
            $result = $this->patternRecognizers->firstMatch($element, $this->patternContext, $allowed);
        } finally {
            if ($cover) --$this->speculativeConversionDepth;
        }
        // A nested attempt may have exhausted its speculative depth; do not
        // cache its result for a later, non-speculative attempt.
        if (isset($declined) && null === $result && 0 === $this->speculativeConversionDepth) {
            $declined[$element] = true;
        }
        if (null === $result) return null;
        // Results own fallback payloads until their block wins the ordered stage.
        // Assign rather than mutating a variadic argument so reference-backed
        // child conversion diagnostics retain their exact order.
        $fallbacks = array_merge($fallbacks, $result->fallbacks());
        return $result->block();
    }

    private function boundedProofBackedCoalescing(DOMElement $element, array &$fallbacks): ?array
    {
        if (!$this->canSpeculate()) return null;
        ++$this->speculativeConversionDepth;
        try {
            return $this->wrapperCoalescer->proofBackedWrapperCoalescing($element, $fallbacks);
        } finally {
            --$this->speculativeConversionDepth;
        }
    }

    private function createProbePatternContext(): PatternContext
    {
        return new PatternContext(
            presentation: $this->styleResolver,
            navigationContext: new NavigationPatternContext(
                $this->styleResolver,
                $this->session,
                publishesSubjects: false,
                isHiddenPresentationScaffolding: fn (DOMElement $element): bool => $this->inertScaffolding->isHiddenPresentationScaffolding($element, insideNavigation: true),
                emptyElementFootprint: $this->emptyElementFootprint
            ),
            markupContext: new MarkupPatternContext(
                $this->session,
                $this->svgMaterializer->withReferencedDefinitions(...)
            ),
            codeWindowContext: new CodeWindowPatternContext($this->codePresentation ??= new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CodePresentation($this->styleResolver)),
            logoContext: new LogoPatternContext(
                $this->styleResolver
            ),
            images: $this->imageLowering,
            visibility: $this->sourceVisibility,
             disclosure: new DisclosureControlPresentation(
                 $this->styleResolver,
                 $this->session->generatedSupportStylesheetState(),
                 $this->svgMaterializer
             ),
             styles: $this->styleResolver
         );
    }

    /**
     * The block with an interaction host's named source hooks carried onto its
     * root, as the capture contract requires when the host folds.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function withInteractionHooks(DOMElement $host, array $block): array
    {
        $hooks = \Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute::interactionAttributes($host) ?? array();
        if ( '' === (string) ($block['blockName'] ?? '') || ! is_array($block['attrs'] ?? null) ) {
            return $block;
        }
        $attrs = $block['attrs'];
        $carried = $attrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] ?? array();
        if (array_diff_key($hooks, $carried) === array()) {
            return $block;
        }
        $attrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] = $carried + $hooks;
        return $this->blockFactory->rebuild($block, $attrs);
    }

    /**
     * The sole child that replaces a retained custom-wrapper hook, or null when
     * the hook keeps its own Group.
     *
     * A hook stays in the source DOM only so author selectors that key on its
     * data attributes, such as `[data-interact-key="…"] :is(.image):is(#comp)`,
     * still match during selector preparation. Projection binds those rules through the
     * matched descendant, never through the hook's block, because the block
     * wrapper drops the data attribute. A hook that is boxless with its styles
     * prepared and wraps exactly one element has no box or rule of its own to
     * keep, so its Group would only add a nesting level.
     */
    private function boxlessWrapperHookChild(DOMElement $element): ?DOMElement
    {
        // Whether the hook's Group folds into its child is WrapperDecision's (#7471).
        return WrapperDecision::retainedWrapperHook(
            $element,
            in_array($element, $this->retainedCustomWrapperHooks, true),
            fn (): bool => $this->runtimeIslands->isSafeTransparentCustomElement($element, true),
            fn (): bool => $this->renderNeutral->isBoxlessWrapper($element)
        )['child'];
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    private function convertElement(DOMElement $element, array &$fallbacks, bool $captureUnsupported = false): ?array
    {
        // A folded child converts with its box's declarations, decided outside
        // the subtree, so it always converts.
        if ( true === $this->chromeJournal?->covers($element) ) {
            return $this->chromeJournal->convert($element, $fallbacks, fn (array &$fallbacks): ?array => $this->convertElement($element, $fallbacks, $captureUnsupported));
        }
        if ($this->speculativeConversionDepth > 0) ++$this->speculativeElementVisits;
        $interactionHost = $element->hasAttribute(CaptureEvidence::INTERACTION_HOST);
        $capturedComposer = Elements\WordPressCommentForm::isCapturedComposer($element);
        $hookChild = $capturedComposer ? null : $this->boxlessWrapperHookChild($element);
        if ( null !== $hookChild ) {
            $block = $this->convertElement($hookChild, $fallbacks, $captureUnsupported);
            // A boxless interaction host folds onto its only child: its named
            // hooks carry onto that surviving root instead of adding a level.
            return $interactionHost && is_array($block) ? $this->withInteractionHooks($element, $block) : $block;
        }
        $tagName = strtolower($element->tagName);
        // No block took this part as the panel its button opens.
        if ( $this->hiddenDisclosures?->opensByButton($element) && ! $this->runtimeIslands->isRuntimeDomTarget($element) ) {
            $element->removeAttribute('hidden');
        }

        // An adopted dialog panel's bindings belong to the panel before any
        // converter claims it; its shell then converts it as ordinary content.
        $adopted = $this->elementPrelude->adoptedDialogPanel($element, $fallbacks);
        if ( $adopted->handled ) {
            return $adopted->block;
        }

        // A boxless host is not a cohesive component: keep its selector identity
        // on a native Group, without folding its child (the actual grid/flex
        // item) into that Group. Author projection carries display:contents and
        // attribute compounds onto the native carrier's selector classes.
        // Unlike transparent flattening, this path retains the host and child
        // boundaries, so descendant motion structure does not make it unsafe.
        if ( str_contains($tagName, '-') && !$capturedComposer && $this->runtimeIslands->isSafeTransparentCustomElement($element, true)
            && ( $interactionHost || in_array($element, $this->retainedCustomWrapperHooks, true)
                || 'contents' === strtolower(trim((string) ($this->styleResolver->structuralPresentationDeclarations($element)['display'] ?? ''))) )
        ) {
            // A host that lays its children out in a grid follows the same
            // choice between core's grid and the author's CSS as any other box.
            $attrs = $this->authorLayoutOwnership->isCssOwnedGridElement($element)
                ? $this->authorLayoutOwnership->cssOwnedGroupAttributes($element)
                : $this->styleResolver->presentationAttributes($element);
            $block = $this->createBlock('core/group', $attrs, $this->convertChildren($element, $fallbacks, $captureUnsupported), $element);
            $block['_native_custom_wrapper_hook'] = true;
            return $block;
        }

        $outcome = $this->elementConverters->convert($element, $tagName, $fallbacks, $captureUnsupported);
        if (null !== $this->scriptHooks && in_array($tagName, array('label', 'input', 'select', 'textarea'), true)) {
            $field = $this->scriptHookSlots()->field($element, $this->scriptHooks, $outcome->block);
            if (null !== $field) return $field;
        }
        if (null === $outcome->block && $this->scriptHooks?->retains($element)) {
            $slot = $this->scriptHookSlots()->emptySlot($element, $tagName);
            if (null !== $slot) return $slot;
        }
        if ( $outcome->handled ) {
            $block = $outcome->block;
            // A folded flow wrapper can return its child's Group directly,
            // bypassing materialization of the source host itself.
            if ($interactionHost && 'core/group' === ($block['blockName'] ?? null)) {
                $block = $this->withInteractionHooks($element, $block);
            }
            return $block;
        }

        // Last disposition before the unsupported gate: a custom element whose
        // whole subtree renders nothing is transport scaffolding, not lost
        // content, so omit it without recording a fallback downstream importers
        // would count as an unsupported reduction.
        if ( $this->renderNeutral->isEmptyRenderNeutralCustomElement($element, $this->documentAuthorCss) ) {
            return null;
        }

        if ( $captureUnsupported ) {
            return $this->unsupportedRecorder->record($element, $tagName, $fallbacks);
        }

        return null;
    }

    private function scriptHookSlots(): Elements\ScriptHookSlotConverter
    {
        return $this->scriptHookSlots ??= new Elements\ScriptHookSlotConverter(
            $this, $this->styleResolver, $this->authorLayoutOwnership, $this->imageLowering,
            $this->authoredFormControlBlockConverter, $this->inertScaffolding
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function text(string $text): array
    {
        $blocks = array();
        if ( false === strpbrk($text, '<>&') && $this->runtime->isShortcodeOnly($text) ) {
            $blocks[] = $this->createBlock('core/shortcode', array( 'text' => $this->runtime->preserveShortcodeText($text) ));
            return $blocks;
        }

        // A source text run has no paragraph box of its own: the paragraph is
        // only the validity carrier, so it renders in its parent's box.
        $blocks[] = $this->createBlock('core/paragraph', array(
            'className' => self::SYNTHETIC_PARAGRAPH_CLASS,
            'content'   => $this->runtime->escapeHtml($text),
        ));
        return $blocks;
    }

    /** @return array<string, mixed> */
    private function runtimeAuthoredButton(DOMElement $element, bool $iconOnlyArtwork = false): array
    {
        $this->formRuntimeIslandRecorder->recordControl($element);

        return $this->authoredFormControlBlockConverter->runtimeButton($element, $iconOnlyArtwork);
    }

    /** @return array<string, mixed>|null */
    public function percentageSizedFormButton(DOMElement $button): ?array
    {
        if ( ! $this->buttonHasPercentageSize($button) ) {
            return null;
        }
        $this->session->authorSelectorProjectionState()->markRetainedSourcePath($button->getNodePath() ?? '');
        return $this->authoredFormControlBlockConverter->button($button, true);
    }

    /** Keep containing-block-relative sizes on the original, editable control. */
    private function buttonHasPercentageSize(DOMElement $button): bool
    {
        // Standalone CTA buttons have their own wrapper sizing projection.
        // Form controls instead need to remain items of their source form row.
        $form = $button->parentNode;
        while ( $form instanceof DOMElement && 'form' !== strtolower($form->tagName) ) {
            $form = $form->parentNode;
        }
        if ( ! $form instanceof DOMElement ) {
            return false;
        }
        $sizes = array( 'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height' );
        // Retain conditional rules rather than testing only the resting viewport.
        foreach ( $this->styleResolver->conditionalStyle()->authoredControlPresentation($button, $sizes) as $declarations ) {
            foreach ( $declarations as $value ) {
                if ( str_contains($this->styleResolver->customProperties->resolve($value, $button), '%') ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<int, array<string, mixed>> $innerBlocks
     * @return array<string, mixed>
     */
    public function createBlock(string $name, array $attrs = array(), array $innerBlocks = array(), ?DOMElement $sourceElement = null, ?DOMElement $logicalSourceElement = null): array
    {
        if ( $sourceElement instanceof DOMElement && 'details' === strtolower($sourceElement->tagName) ) {
            $this->session->authorSelectorProjectionState()->recordDisclosureBlock($sourceElement, $name);
        }
        if ('core/social-link' === $name && $sourceElement instanceof DOMElement) {
            $anchor = 'a' === strtolower($sourceElement->tagName) ? $sourceElement : $sourceElement->getElementsByTagName('a')->item(0);
            if ($anchor instanceof DOMElement) {
                $this->session->authorSelectorProjectionState()->markSocialAnchor($anchor);
                $attrs = (new SocialSourceStyleProjector($this->styleResolver, $this->session->sourceStyleResolutionState()))->project($attrs, $anchor, $this->session->authorStyleAnalysis(), $this->session->sourceTargetProjectionState(), !str_contains((string) ($attrs['className'] ?? ''), 'blocks-engine-social-source-item'));
            }
        }
        if ( 'core/cover' === $name && $sourceElement instanceof DOMElement ) {
            $positionClass = $this->styleResolver->responsiveCoverPositionClassName($sourceElement);
            if ( '' !== $positionClass ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $positionClass);
            }
            // A hero stating no colour of its own inherits its text colour,
            // which core's default white cover text would otherwise replace.
            if ( ! isset($attrs['textColor']) && ! isset($attrs['style']['color']['text']) && array() === $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($sourceElement, array( 'color' )) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), CoverPattern::INHERIT_COLOR_CLASS);
            }
            // Core lays a cover out as a flex box, which holds the margins of
            // the content. They collapse through a source block that only its
            // content sizes, so that cover stays a block.
            $layout = array_filter($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($sourceElement, array( 'display', 'height', 'block-size', 'min-height', 'min-block-size', 'aspect-ratio' )));
            if ( ! isset($attrs['contentPosition']) && array() === array_diff_key($layout, array( 'display' => true ))
                && array() === array_filter($layout['display'] ?? array(), static fn (string $value): bool => 'block' !== CssValueInspector::comparable($value)) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), CoverPattern::BLOCK_FLOW_CLASS);
            }
            // The cover's positioned media follows the authored ::before in
            // tree order; keep it beneath the generated content, as a source
            // background paints.
            if ( $this->styleResolver->generatesPseudoElementBox($sourceElement) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), CoverPattern::UNDER_GENERATED_CONTENT_CLASS);
            }
        }
        if ( 'core/cover' === $name && $sourceElement instanceof DOMElement && in_array(CoverPattern::CONSUMED_BACKGROUND_CLASS, preg_split('/\s+/', (string) ($attrs['className'] ?? '')) ?: array(), true) ) {
            $this->session->authorSelectorProjectionState()->markConsumedCoverBackground($sourceElement->getNodePath() ?? '');
        }
        // Keep native save markup valid; the existing render filter restores
        // live-region semantics that core's block supports cannot serialize.
        if ($sourceElement instanceof DOMElement && $this->scriptHooks?->retains($sourceElement)
            && 0 === $sourceElement->childElementCount && '' === trim($sourceElement->textContent)
            && Diagnostics\ScriptHookEvidence::isLiveRegion($sourceElement)
            && in_array($name, array('core/group', 'core/paragraph', 'core/heading', 'core/list'), true)) {
            foreach (array('aria-live', 'role', 'aria-atomic') as $attribute) {
                if ($sourceElement->hasAttribute($attribute)) {
                    $attrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY][$attribute] = $sourceElement->getAttribute($attribute);
                }
            }
        }
        // Control boxes transport source attributes through runtime metadata.
        // Forms must also keep their core/group identity for provider substitution;
        // their hidden state travels through the generic runtime attributes.
        if ( 'core/group' === $name && ! str_contains((string) ($attrs['className'] ?? ''), SourceBlockAttributeProjector::HIDDEN_RICH_TEXT_MARKER_CLASS) && 'form' !== ($attrs['tagName'] ?? '') && ! isset($attrs['metadata']['blocksEngineControlBox']) && $sourceElement instanceof DOMElement && !isset($innerBlocks[0]['attrs']['metadata'][RenderMetadataVocabulary::COMMENT_AREA]) && $this->emptyVisualRetention->scriptStateNeedsLayoutShell($sourceElement) ) {
            return $this->layoutShells->scriptStateBlock($sourceElement, $innerBlocks);
        }
        // A tagged nav that needs no layout shell, and the landmark of a custom
        // element menu host, keep their accessible name on their own Group.
        if ( 'core/group' === $name && 'nav' === ($attrs['tagName'] ?? '') && $sourceElement instanceof DOMElement && 'nav' === strtolower($sourceElement->tagName) && ! isset($attrs['ariaLabel'])
            && ( SourceDom::isDeviceVisibilityCarrier($sourceElement) || str_contains($sourceElement->parentNode->nodeName ?? '', '-') ) && '' !== ( $label = trim(SourceDom::attr($sourceElement, 'aria-label')) ) ) {
            $attrs['ariaLabel'] = $label;
        }
        if ( 'core/heading' === $name ) {
            $attrs['content'] = $this->richTextMaterializer->headingPhrasingContent((string) ($attrs['content'] ?? ''));
        }
        if ( $sourceElement instanceof DOMElement ) {
            $container = $this->structuralRichTextContainers->containerBlock($name, $attrs, $sourceElement, $logicalSourceElement);
            if ( null !== $container ) {
                return $container;
            }
        }

        $preserveInlineLayoutLeaf = ! empty($attrs['preserveInlineLayoutLeaf']);
        unset($attrs['preserveInlineLayoutLeaf']);
        // Source comments (framework text-split markers such as React's
        // `<!-- -->`) are not RichText content: the editor shows each one as a
        // chip. The text-run boundaries they make still shape the text.
        $richTextAttribute = match ($name) {
            'core/paragraph', 'core/heading' => 'content',
            'core/button' => 'text',
            default => null,
        };
        if ( null !== $richTextAttribute && isset($attrs[$richTextAttribute]) ) {
            $attrs[$richTextAttribute] = CommentTextRunBoundaries::apply((string) $attrs[$richTextAttribute]);
        }
        // Pass CSS-owned topology changes to IntrinsicVisualMediaHeight::apply()
        // so its independent height carrier cannot re-pin an unsafe constraint.
        $unsafeFixedHeightTopologyChange = ! empty($attrs['unsafeFixedHeightTopologyChange']);
        unset($attrs['unsafeFixedHeightTopologyChange']);
        if ( ! $preserveInlineLayoutLeaf ) {
            $attrs = $this->richTextStylingHooks->hoistContentWrappingSpans($name, $attrs, $sourceElement);
        }
        // RichText keeps no class on a line break; a device-only break
        // carries its device class on a format element instead.
        $richTextAttribute = 'core/list-item' === $name ? 'content' : $richTextAttribute;
        if ( null !== $richTextAttribute && isset($attrs[$richTextAttribute]) ) {
            $attrs[$richTextAttribute] = DeviceLineBreaks::carry((string) $attrs[$richTextAttribute]);
        }
        // A RichText carrier whose only classes are its role and subject
        // classes carries no authored class.
        if ( 'core/paragraph' === $name && ! $preserveInlineLayoutLeaf && ! $sourceElement instanceof DOMElement
            && str_contains((string) preg_replace('/\sclass="(?:\s*blocks-engine-(?:role-richtext|subject)[a-z0-9-]*)+\s*"/', '', (string) ($attrs['content'] ?? '')), 'class=')
        ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_PARAGRAPH_CLASS);
        }
        if ( $sourceElement instanceof DOMElement && in_array($name, array( 'core/paragraph', 'core/heading' ), true) ) {
            $textAlign = $this->styleResolver->typography()->inheritedTextAlignmentDeclaration($sourceElement);
            if ( in_array($textAlign, array( 'left', 'center', 'right' ), true) ) {
                $attrs['style']['typography']['textAlign'] = $textAlign;
            }
            if ( $this->styleResolver->ownAlignmentLosesAsBlockAttribute($sourceElement, (string) ($attrs['style']['typography']['textAlign'] ?? '')) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), EngineSupportCss::OWN_TEXT_ALIGNMENT_CLASS);
            }
        }

        if ( $sourceElement instanceof DOMElement
            && in_array($name, array( 'core/paragraph', 'core/heading' ), true)
            && $this->richTextMaterializer->requiresHtmlFallbackForElement($sourceElement, (string) ($attrs['content'] ?? '')) ) {
            $materialized = $this->richTextMaterializer->contentWithMaterializedSvgImages($sourceElement, (string) ($attrs['content'] ?? ''));
            if ( null !== $materialized ) {
                $attrs['content'] = $materialized;
            }
            $attrs['content'] = $this->richTextMaterializer->stripDecorativeSvg((string) ($attrs['content'] ?? ''));
            if ( $this->richTextMaterializer->requiresHtmlFallbackForElement($sourceElement, (string) ($attrs['content'] ?? '')) ) {
                return $this->createBlock('core/html', array( 'content' => SourceDom::safeFallbackHtml($sourceElement, $this->session->authorSelectorProjectionState()->tagMarkers()) ), array(), $sourceElement);
            }
        }

        $sourceMaterializationFacts = null;
        if ( $sourceElement instanceof DOMElement ) {
            $sourceTagName = strtolower($sourceElement->tagName);
            if ( in_array($name, array( 'core/group', 'core/column', 'core/columns' ), true) ) {
                $attrs = ($this->intrinsicVisualMediaHeight ??= new IntrinsicVisualMediaHeight($this->styleResolver, $this->session->sourceStyleResolutionState()))->apply($sourceElement, $attrs, $unsafeFixedHeightTopologyChange);
            }
            $logicalControl = $logicalSourceElement ?? $sourceElement;
            $logicalControlPath = $logicalControl->getNodePath() ?? '';
            $sourceControlPath = $sourceElement->getNodePath() ?? '';
            $logicalControlTag = strtolower($logicalControl->tagName);
            $hasAuthorControlProjection = in_array($name, array( 'core/button', 'core/buttons' ), true)
                && ('a' === $logicalControlTag || Classification\FormControlClassifier::isNativeButton($logicalControl))
                // Input selectors must follow the control when its tag changes.
                && ('input' === $logicalControlTag
                    || $this->session->authorSelectorProjectionState()->isControlPath($logicalControlPath)
                    || $this->session->authorSelectorProjectionState()->isControlPath($sourceControlPath)
                    || ('' !== $this->session->authorStyleAnalysis()->combinedCss()
                        && (( 'a' === $logicalControlTag
                                && ('' !== trim(SourceDom::attr($logicalControl, 'class')) || '' !== trim(SourceDom::attr($logicalControl, 'id'))))
                            || ( Classification\FormControlClassifier::isNativeButton($sourceElement)
                                && ('' !== trim(SourceDom::attr($sourceElement, 'class')) || '' !== trim(SourceDom::attr($sourceElement, 'id')))))));
            // Accordion headings project inherited control typography; keep the
            // standard fallback for properties core does not support (line-height).
            $preserveGeneratedStyle = 'core/accordion-heading' === $name
                || ('core/button' === $name && $this->sourceElementClassifier->hasLogoBrandSignal($sourceElement))
                || ('core/spacer' === $name && $this->emptyElementFootprint->isEmptyVisualInlineCandidate($sourceElement));
            $imageFigureFlow = 'core/image' === $name && 'figure' !== $sourceTagName
                ? $this->syntheticImageFigureFlow->syntheticImageFigureFlow($sourceElement)
                : Elements\SyntheticImageFigureFlow::BOX;
            $attrs = $this->sourceBlockAttributeProjector->project(
                $name,
                $attrs,
                $innerBlocks,
                $sourceElement,
                $logicalControl,
                new SourceBlockAttributeProjectionFacts(
                    $this->sourceElementClassifier->isInlineSourceElement($sourceTagName),
                    'core/group' === $name
                        && $this->authorLayoutOwnership->isDirectChildOfAuthorOwnedLayout($sourceElement)
                        && $this->session->authorSelectorProjectionState()->hasSemanticMarker($sourceElement),
                    $hasAuthorControlProjection,
                    'core/button' === $name && '' !== $logicalControlPath && $hasAuthorControlProjection
                        && $this->authorLayoutOwnership->isDirectChildOfAuthorFlexLayout($logicalControl),
                    $preserveGeneratedStyle,
                    in_array($imageFigureFlow, array( Elements\SyntheticImageFigureFlow::INLINE, Elements\SyntheticImageFigureFlow::POSITIONED_STRUT ), true),
                    in_array($imageFigureFlow, array( Elements\SyntheticImageFigureFlow::STRUT, Elements\SyntheticImageFigureFlow::POSITIONED_STRUT ), true)
                ),
                $this->sourceBlockAttributeProjectionContext()
            );
            // The block is projected as the paragraph it would be, so the
            // heading keeps every class and style that paragraph has.
            if ( 'core/paragraph' === $name && $this->isRoleHeadingText($sourceElement, (string) ($attrs['content'] ?? '')) ) {
                $name = 'core/heading';
                $attrs['level'] = SourceDom::roleHeadingLevel($sourceElement);
                $attrs['content'] = $this->richTextMaterializer->headingPhrasingContent((string) $attrs['content']);
                // A source `p` keeps its user-agent margins; any other source had none.
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), SourceBlockAttributeProjector::SYNTHETIC_HEADING_CLASS, 'p' === $sourceTagName ? Elements\FormFieldFrame::PARAGRAPH_CLASS : '');
            }
            $sourceMaterializationFacts = new SourceBlockMaterializationFacts(
                $sourceElement,
                $sourceTagName,
                SourceDom::elementSelector($sourceElement),
                $this->sourceProvenance->entry($name, $sourceElement),
                // The ancestor-aware, conditional-CSS-resolving check only earns
                // its extra selector-matching cost for core/navigation, the one
                // block NavigationBlockNormalizer deduplicates by this signal.
                'core/navigation' === $name
                    ? $this->sourceVisibility->orAncestorStartsHidden($sourceElement)
                    : $this->sourceVisibility->startsHidden($sourceElement),
                SourceDom::htmlAttributes($sourceElement),
                $this->sourceElementDescription->structureSignals($sourceElement, $attrs),
                // A populated group whose box is responsive and stylesheet-owned
                // carries no block style, yet must stay independently editable
                // rather than folding into a layout-shell wrapper list.
                'core/group' === $name && (array() === $innerBlocks || $this->emptyVisualRetention->responsiveStylesheetOwnsWrapperBox($sourceElement))
                    ? $this->emptyVisualRetention->emptyVisualTopologyEvidence($sourceElement)
                    : array(),
                'core/navigation' === $name && $this->sourceVisibility->wrapperHiddenAtCollapsedViewport($sourceElement)
            );
        }

        if ( $sourceElement instanceof DOMElement && 'core/group' === $name ) {
            $innerBlocks = $this->withPropagatedWrapperTextAlignment($innerBlocks, $sourceElement);
        } elseif ( $sourceElement instanceof DOMElement && 'core/quote' === $name && ! isset($attrs['textAlign']) ) {
            // The quote aligns natively. Its generated paragraph is laid out
            // inline, so an alignment stored there would not move any line.
            $alignment = $this->styleResolver->typography()->generatedRichTextAlignment($sourceElement);
            if ( '' !== $alignment ) $attrs['textAlign'] = $alignment;
        }

        // Every RichText carrier a block stores passes through here, so this is
        // where each one gets its role and subject classes; the saved markup
        // is built from these attributes and so carries them too.
        $attrs = $this->session->authorSelectorProjectionState()->withRichTextCarrierAttrs($attrs);

        $provenance = $this->session->transformationProvenanceState();
        $block = $this->blockMaterializer->materialize($name, $attrs, $innerBlocks, $sourceMaterializationFacts, $provenance);

        return $this->sourceInterItemSpaces->apply($block, $sourceElement, $provenance);
    }

    /** Whether the element is announced as a heading and holds only the block's text. */
    private function isRoleHeadingText(DOMElement $element, string $content): bool
    {
        return null !== SourceDom::roleHeadingLevel($element)
            && $this->runtime->hasVisibleText($content)
            && ! $this->sourceElementClassifier->hasFlowContentChildren($element);
    }

    /**
     * The source `<img>` a core/media-text block paints: the only image of
     * its media pane, which MediaTextPattern resolved as a single-media chain.
     */
    private function mediaTextSourceImage(DOMElement $sourceElement, bool $mediaOnRight): ?DOMElement
    {
        $panes = array_values(array_filter(iterator_to_array($sourceElement->childNodes), static fn(\DOMNode $node): bool => $node instanceof DOMElement));
        $pane = $panes[$mediaOnRight ? 1 : 0] ?? null;
        if (!$pane instanceof DOMElement) return null;
        if ('img' === strtolower($pane->tagName)) return $pane;
        $images = $pane->getElementsByTagName('img');
        return 1 === $images->length && $images->item(0) instanceof DOMElement ? $images->item(0) : null;
    }

    /**
     * Give a text wrapper's generated inner RichText blocks the wrapper's own
     * alignment.
     *
     * A wrapper that owns box chrome stays a core/group, which carries no
     * native text alignment, and the source alignment reaches neither the block tree nor the generated stylesheet (see
     * TypographyResolver::generatedRichTextAlignment()). The paragraph generated for
     * the wrapper's own text is where the alignment belongs natively.
     *
     * Scoped to phrasing-only wrappers, so the inner blocks ARE that wrapper's own
     * text rather than an arbitrary layout subtree, and only the text alignment
     * inheritance the source already expressed is restated. A block that resolved
     * its own alignment keeps it: explicit descendant alignment wins.
     *
     * @param array<int, array<string, mixed>> $innerBlocks
     * @return array<int, array<string, mixed>>
     */
    private function withPropagatedWrapperTextAlignment(array $innerBlocks, DOMElement $sourceElement): array
    {
        if ( array() === $innerBlocks || ! $this->sourceElementClassifier->hasOnlyPhrasingChildren($sourceElement) ) {
            return $innerBlocks;
        }

        $alignment = $this->styleResolver->typography()->generatedRichTextAlignment($sourceElement);
        if ( '' === $alignment ) {
            return $innerBlocks;
        }

        foreach ( $innerBlocks as $index => $innerBlock ) {
            if ( ! is_array($innerBlock)
                || ! in_array((string) ($innerBlock['blockName'] ?? ''), array( 'core/paragraph', 'core/heading' ), true)
                || '' !== trim((string) ($innerBlock['attrs']['align'] ?? ''))
            ) {
                continue;
            }
            $innerBlocks[ $index ] = $this->blockFactory->rebuild(
                $innerBlock,
                array_merge(ArrayField::array($innerBlock, 'attrs'), array( 'align' => $alignment ))
            );
        }

        return $innerBlocks;
    }

    /** Read lazily: the projector is built after the closure that needs it. */
    private function controlCarrierLayerRevertRule(DOMElement $element, string $marker): string
    {
        return $this->authorStylesheetProjector->controlCarrierLayerRevertRule($element, $marker);
    }

    /**
     * Read lazily: the prelude is built after the converter that needs it.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>
     */
    private function capturedDialogBlock(DOMElement $element, array &$fallbacks): array
    {
        return $this->elementPrelude->capturedDialogBlock($element, $fallbacks);
    }

    /** Read lazily: closures built before the retention policy call it. */
    public function retainsEmptyRichTextInline(DOMElement $element): bool
    {
        return null !== $this->scriptHookInlineSlot($element)
            || $this->emptyVisualRetention->retainsEmptyRichTextInline($element);
    }

    public function isEmptyInlineFragmentTarget(DOMElement $element, bool $movesToBlock = false): bool
    {
        return $this->emptyVisualRetention->isEmptyInlineFragmentTarget($element, $movesToBlock);
    }

    public function scriptHookInlineSlot(DOMElement $element): ?int
    {
        return $this->scriptHooks?->inlineSlot($element);
    }

    public function richTextMarker(DOMElement $element): string
    {
        return $this->authorLayoutOwnership->richTextMarker($element);
    }

    private function createCommercePattern(): CommerceStructureRecognizer
    {
        return new CommerceStructureRecognizer(
            $this->sourceElementClassifier,
            fn (DOMElement $element): ?array => $this->svgMaterializer->inlineSvgImageReference($element)
        );
    }

    /**
     * @param array<int, string> $excludedTags
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<int, array<string, mixed>>
     */
    private function convertChildrenWithoutTags(DOMElement $element, array &$fallbacks, array $excludedTags): array
    {
        $blocks = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), $excludedTags, true) ) {
                continue;
            }

            if ( XML_TEXT_NODE === $child->nodeType ) {
                $text = trim($child->textContent ?? '');
                if ( '' !== $text ) {
                    $blocks = array_merge($blocks, $this->text($text));
                }
                continue;
            }

            if ( $child instanceof DOMElement ) {
                $block = $this->convertElement($child, $fallbacks, true);
                if ( null !== $block ) {
                    $blocks[] = $block;
                }
            }
        }

        return $blocks;
    }

    /**
     * Preserve a block-content button as one native control container: a
     * core/group around the editable inner blocks its children convert to,
     * whose metadata publishes the source `<button>` (its type/ARIA attributes
     * and authored classes intact) on the front end. core/button stores its
     * label as phrasing RichText, so a heading, an icon or a photo inside the
     * control would be erased to plain text or alt text; this keeps them
     * editable core blocks while the published box keeps the control's
     * semantics, selectors and hitbox. Every block-content button takes this
     * one path, so sibling controls of one source shape lower to one core
     * structure however deep their artwork sits (#7952).
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    public function convertButtonWrapperGroup(DOMElement $button, array &$fallbacks): ?array
    {
        $children = $this->convertChildren($button, $fallbacks, true, true);
        if ( array() === $children ) {
            return null;
        }

        $attributes = array();
        foreach ($button->attributes as $attribute) {
            $attributes[strtolower($attribute->nodeName)] = $attribute->nodeValue ?? '';
        }
        unset($attributes[EngineMarker::WRAPPED_NATIVE_DIALOG_TRIGGER]);
        if (!isset($attributes['type'])) $attributes['type'] = 'submit';
        // The published box keeps the button's look. Without a name, a tab
        // stop or anything it does, it must not offer itself as a control.
        if (Classification\FormControlClassifier::isUnansweredPictureButton($button) && !$this->runtimeIslands->isRuntimeDomTarget($button)) $attributes['inert'] = '';
        return $this->createBlock('core/group', array(
            'tagName' => 'button',
            'className' => SourceDom::mergeClassNames(SourceDom::attr($button, 'class'), NativeButtonChrome::KEPT_BUTTON_CLASS),
            'metadata' => array('blocksEngineControlBox' => $attributes, 'blocksEngineControlTagName' => 'button'),
        ), $children, $button);
    }

    /**
     * GeneratedComponentLowering is built before the author layout lowering
     * it falls back to, so it reaches it through the compiler.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function authorLayoutBlockFromElement(DOMElement $element, array &$fallbacks): array
    {
        return $this->authorLayout->authorLayoutBlockFromElement($element, $fallbacks);
    }

    private function figureMediaElement(DOMElement $figure, string $tagName): ?DOMElement
    {
        return SourceDom::figureMediaElement($figure, $tagName);
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withDeviceVisibility(array $attrs, DOMElement $element): array
    {
        return $this->blockMaterializer->withDeviceVisibility($attrs, $element);
    }
}
