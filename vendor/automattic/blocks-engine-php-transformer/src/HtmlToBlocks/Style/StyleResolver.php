<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\WordPress\GeneratedGutenbergClassPolicy;
use DOMElement;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/**
 * Resolves source CSS into native block presentation attributes.
 */
final class StyleResolver implements ElementPresentationResolver
{
    /** @var array<string,true>|null */
    private ?array $scopedAnchorIdentities = null;

    /** Viewport the desktop cascade is evaluated at: the capture's desktop reference. */
    public const DESKTOP_REFERENCE_WIDTH = 1440.0;

    /**
     * Viewport the collapsed (phone) cascade is evaluated at: the capture's
     * mobile reference. Core's responsive overlay is the menu below 600px, and
     * this width sits inside that range below every common menu breakpoint,
     * so the values it resolves are what the source paints while its own menu
     * is collapsed.
     */
    public const MOBILE_REFERENCE_WIDTH = 390.0;

    /** @var array<string, array<string, string>> {@see authorStructuralDeclarations()} without the inline style, by element key. */
    private array $authorStructuralRules = array();
    /** The match cache, and its revision, that {@see $authorStructuralRules} was read from. */
    private ?\Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache $authorStructuralMatches = null;
    private int $authorStructuralRevision = 0;

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession $session,
        private readonly StyleResolutionContext $context,
        private readonly HtmlTransformerAnalysisCache $analysisCache
    ) {
        $this->cascade = new SourceCascade($session->sourceStyleResolutionState());
        $this->authorViewport = new AuthorViewportDeclarations($session, $this->cascade);
        $this->customProperties = new CustomPropertyResolver($session, $this->cascade, $this->authorViewport);
    }

    /** The source document's cascade. */
    public readonly SourceCascade $cascade;

    /** Author declarations resolved at a reference viewport. */
    public readonly AuthorViewportDeclarations $authorViewport;

    /** `var()` resolution against the source custom properties. */
    public readonly CustomPropertyResolver $customProperties;

    private ?StyleAttributeMapper $styleAttributeMapper = null;

    private ?HighValueStyleBoundaryPolicy $highValueStyleBoundaryPolicy = null;
    /** @var array{0:int,1:bool}|null Rule count and whether any rule paints a url() background. */
    private ?array $backgroundPhotoRules = null;

    private ?InlineGeometry $inlineGeometry = null;

    private ?ImageBoxResolver $imageBox = null;

    private ?TypographyResolver $typography = null;

    private ?InlineStyleResolver $inlineStyle = null;

    private ?ConditionalStyleResolver $conditionalStyle = null;

    private ?HiddenStateResolver $hiddenState = null;

    private ?MediaTextPresentationResolver $mediaTextPresentation = null;

    private ?StylesheetRuleAnalyzer $stylesheetRuleAnalyzer = null;

    /**
     * Whether an element's block keeps a native core grid layout attribute,
     * keyed by the presentation cache's element key. Parents are queried once
     * per placed child, so the layout resolution is memoized per transform.
     *
     * @var array<string, bool>
     */
    private array $coreGridParentCache = array();

    public function styleAttributeMapper(): StyleAttributeMapper
    {
        return $this->styleAttributeMapper ??= new StyleAttributeMapper();
    }

    private function highValueStyleBoundaryPolicy(): HighValueStyleBoundaryPolicy
    {
        return $this->highValueStyleBoundaryPolicy ??= new HighValueStyleBoundaryPolicy();
    }

    private function inlineGeometry(): InlineGeometry
    {
        return $this->inlineGeometry ??= new InlineGeometry($this->session,
            $this->context,
            SourceDeclarations::parse(...),
            $this->hiddenState()->stripFrozenHiddenState(...),
            $this->mediaTextPresentation()->mediaTextInlineDeclarationEntries(...),
            $this->inlineStyle()->inlineDisplayOverridesAuthorLayout(...),
            $this->inlineStyle()->authorResolvedDisplayEstablishesFlexOrGrid(...),
            $this->inlineStyle()->inlineAuthorOverrideDeclarations(...),
            $this->typography()->inlineInheritedTextAlignDeclaration(...),
            $this->inlineStyle()->inlineCustomPropertyDeclarations(...),
            $this->geometryStructuralPath(...),
            $this->structuralPresentationDeclarations(...),
            $this->conditionalStyle()->hasConditionalStyleFamily(...),
            ResponsivePropertyFamily::of(...),
            $this->conditionalStyle()->hasConditionalGridTemplateColumns(...),
            $this->authorNormalDeclarationSpecificity(...),
            $this->authorImportantDeclarationSpecificity(...),
            $this->conditionalStyle()->conditionalAuthorDeclaredPropertyValues(...),
            $this->conditionalStyle()->authorDeclaredValuesAtAnyViewport(...),
            $this->authorViewport->overlayChanges(...)
        );
    }

    /** Source image sizing and placement. */
    public function imageBox(): ImageBoxResolver
    {
        return $this->imageBox ??= new ImageBoxResolver($this->session,
            $this->cascade,
            $this->authorViewport,
            $this->customProperties,
            $this->inlineGeometry(...),
            $this->authorStructuralDeclarations(...),
            $this->structuralPresentationDeclarations(...),
            $this->conditionalStyle()->authorDeclaredValuesAtAnyViewport(...),
            $this->conditionalStyle()->authoredControlPresentation(...),
            $this->conditionalStyle()->conditionedCustomProperties(...),
            $this->stylesheetRuleAnalyzer()->cssDeclarationString(...),
            $this->authorNormalDeclarationSpecificity(...),
            $this->authorImportantDeclarationSpecificity(...),
            $this->authorDeclaredPropertyValues(...),
            $this->geometryStructuralPath(...),
            $this->conditionalStyle()->conditionsApplyAtReferenceViewport(...)
        );
    }

    /** Source inline styles: geometry and positioning, display, author overrides and custom properties. */
    public function inlineStyle(): InlineStyleResolver
    {
        return $this->inlineStyle ??= new InlineStyleResolver($this->session,
            $this->context,
            $this->customProperties,
            $this->inlineGeometry(...),
            $this->styleAttributeMapper(...),
            self::stylesheetCascadeFact(...),
            $this->conditionalStyle()->declarationSequence(...),
            $this->geometryStructuralPath(...),
            $this->defaultTagDisplay(...),
            $this->structuralPresentationDeclarations(...),
            $this->authorDeclaredPropertyValues(...),
            $this->customPropertiesReferencedByValues(...),
            $this->presentationAttributes(...)
        );
    }

    /** Source declarations across viewports and author condition stacks. */
    public function conditionalStyle(): ConditionalStyleResolver
    {
        return $this->conditionalStyle ??= new ConditionalStyleResolver($this->session,
            $this->context,
            $this->cascade,
            $this->authorViewport,
            $this->customProperties,
            $this->inlineGeometry(...),
            $this->inlineStyle(...),
            $this->presentationDeclarations(...),
            $this->structuralPresentationDeclarations(...),
            $this->specificityResolvedPresentationStyle(...),
            $this->resolvedCascadeStyle(...),
            $this->stylesheetRuleAnalyzer()->isSupportedCssSelector(...),
            $this->unsupportedSelectorReferencesElement(...)
        );
    }

    /** Source visibility and editor repair of frozen hidden states. */
    public function hiddenState(): HiddenStateResolver
    {
        return $this->hiddenState ??= new HiddenStateResolver($this->session,
            $this->context,
            $this->cascade,
            $this->conditionalStyle(...),
            $this->inlineStyle(...),
            $this->stylesheetRuleAnalyzer()->isSupportedCssSelector(...)
        );
    }

    /** Source presentation for native media-text blocks. */
    public function mediaTextPresentation(): MediaTextPresentationResolver
    {
        return $this->mediaTextPresentation ??= new MediaTextPresentationResolver($this->session,
            $this->stylesheetRuleAnalyzer(),
            $this->resolvedPresentationAttributes(...)
        );
    }

    /** Author stylesheet rule classification and declaration formatting. */
    public function stylesheetRuleAnalyzer(): StylesheetRuleAnalyzer
    {
        return $this->stylesheetRuleAnalyzer ??= new StylesheetRuleAnalyzer($this->context,
            $this->cascade,
            $this->imageBox(...),
            $this->mediaTextPresentation(...),
            $this->customPropertiesReferencedByValues(...)
        );
    }

    /** Source typography: font sizes, root font size, inherited text and font faces. */
    public function typography(): TypographyResolver
    {
        return $this->typography ??= new TypographyResolver($this->session,
            $this->cascade,
            $this->customProperties,
            self::stylesheetCascadeFact(...),
            $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration(...),
            $this->conditionalStyle()->declaredPresentation(...),
            $this->authorDeclaredPropertyValues(...),
            $this->beforePseudoDeclarations(...),
            $this->documentRoot(...),
            $this->conditionalStyle()->hasConditionalStyleFamily(...),
            $this->authorViewport->differsByCaptureDevice(...),
            $this->authorViewport->overlayChanges(...),
            $this->presentationDeclarations(...),
            $this->resolvedSvgCascadeValue(...),
            $this->specificityResolvedPresentationStyle(...),
            $this->structuralPresentationDeclarations(...)
        );
    }

    /**
     * Resolve an element's presentation into canonical block attributes.
     *
     * The merged CSS is translated into the canonical block `style` OBJECT
     * (typography/color/spacing/border) plus the `layout` attribute. Class-owned
     * vertical flex CSS stays owned by the preserved `className` to avoid
     * WordPress `is-vertical` layout classes overriding source CSS. A raw inline
     * `style` STRING is never emitted on a block: declarations that do not map to
     * a block support are dropped and ride on `className` instead (#261). Frozen
     * responsive/JS hidden base states are normalized away (#259).
     *
     * @return array<string, mixed>
     */
    public function presentationAttributes(DOMElement $element, array $excludedGeometryProperties = array(), array $forcedGeometryProperties = array()): array
    {
        return $this->resolvedPresentationAttributes($element, $excludedGeometryProperties, $forcedGeometryProperties, false);
    }

    /**
     * A lowered heading no longer receives the browser's heading box defaults.
     * Map only missing declarations; authored (including responsive) values
     * remain owned by the ordinary presentation/selector projection paths.
     *
     * @return array<string, mixed>
     */
    public function headingContainerAttributes(DOMElement $element, array $attrs): array
    {
        $defaults = HostBlockGapEncoder::headingBoxDefaults(strtolower($element->tagName));
        foreach (array_keys($defaults) as $property) {
            if (!$this->conditionalStyle()->declaredPresentation($element, $property)->isEmpty()
                || (str_starts_with($property, 'margin-') && !$this->conditionalStyle()->declaredPresentation($element, 'margin')->isEmpty())
            ) {
                unset($defaults[$property]);
            }
        }
        $mapped = $this->styleAttributeMapper()->map($defaults);
        return array_replace_recursive(array('style' => $mapped['style'] ?? array()), $attrs);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedPresentationAttributes(
        DOMElement $element,
        array $excludedGeometryProperties,
        array $forcedGeometryProperties,
        bool $carrierOwnsInlineGeometry
    ): array
    {
        $cache = $this->session->presentationResolutionCache();
        $cacheKey = $cache->elementKey($element)
            . ':' . implode(',', $excludedGeometryProperties)
            . ':' . implode(',', $forcedGeometryProperties)
            . ':' . ($carrierOwnsInlineGeometry ? 'carrier' : 'inline');
        if ( isset($cache->attributes[$cacheKey]) ) {
            return $cache->attributes[$cacheKey];
        }

        $declarations = $this->conditionalStyle()->classOwnedResponsiveDeclarations(
            $element,
            $this->presentationDeclarations($element)
        );
        $declarations = $this->classOwnedBackgroundPaintDeclarations($element, $declarations);
        $liveValues = array();
        foreach ($declarations as $property => $value) {
            if (str_contains($value, 'var(') && $this->authorViewport->overlayChanges($element, $property)) $liveValues[$value] = true;
        }
        $mapped       = $this->styleAttributeMapper()->map(
            $this->resolvedAuthorPaintDeclarations($element, $declarations),
            fn (string $value): ?string => isset($liveValues[$value]) ? null : $this->customProperties->resolve($value, $element)
        );
        // Core draws a solid border for a saved width without a style.
        if ( isset($mapped['style']['border']['width']) && ! isset($mapped['style']['border']['style'])
            && $this->authorViewport->overlayChanges($element, 'border-style')
            && $this->authorViewport->soleDeviceStylesNoBorder($element) ) {
            $mapped['style']['border']['style'] = 'none';
        }
        if ( ! isset($mapped['style']['border']['width']) && $this->inlineStyleClearsAuthorBorder($element) ) {
            $mapped['style']['border']['width'] = '0px';
        }
        $forcedGeometryDeclarations = array() === $forcedGeometryProperties
            ? array()
            : SourceDeclarations::parse((string) ($this->styleAttributeMapper()->serialize($mapped['style'] ?? array())['style'] ?? ''));

        $nativeGridPlacement = $this->nativeGridChildPlacement($element);
        if ( array() !== $nativeGridPlacement['excluded'] ) {
            $excludedGeometryProperties = array_values(array_unique(array_merge(
                $excludedGeometryProperties,
                $nativeGridPlacement['excluded']
            )));
        }

        $anchor = SourceDom::anchorAttributeValue(SourceDom::attr($element, 'id'));
        $variantIdSuffix = '' === $anchor ? '' : $this->documentVariantIdDisambiguationSuffix($element, $anchor);
        $attrs = array_filter(array_merge($mapped['attrs'] ?? array(), array(
            // A non-default responsive document variant (e.g. the mobile
            // counterpart of a desktop document) can reuse the very same
            // source id as its default-variant counterpart's copy of the
            // same wrapper. Both compile into the same page, so when that
            // id is genuinely shared across variants it must not survive
            // unchanged on both: that produces duplicate ids, which is
            // invalid HTML and breaks same-page anchor navigation to that
            // id. An id unique to its own variant (no other variant
            // declares it) is left exactly as authored.
            'anchor'    => '' === $anchor ? '' : $anchor . $variantIdSuffix,
            'className' => $this->mergePresentationClassNames(
                $this->inlineStyle()->inlineStyleDeclaresAllReset($element) ? '' : $this->context->promotedClassName(SourceDom::attr($element, 'class')),
                $this->editorAnchorClassName($element, '' !== $variantIdSuffix),
                $this->viewportRootHeightClassName($element),
                $this->inlineStyle()->inlineGeometryClassName(
                    $element,
                    $excludedGeometryProperties,
                    $forcedGeometryProperties,
                    $forcedGeometryDeclarations,
                    $carrierOwnsInlineGeometry
                )
            ),
            'inlineGeometryStyle' => $this->inlineStyle()->inlineGeometryStyle($element, $excludedGeometryProperties, $forcedGeometryProperties),
            'style'     => $mapped['style'],
            'layout'    => $this->inlineGeometry()->layoutAttribute($element, $this->stylesheetRuleAnalyzer()->cssDeclarationString($declarations)),
        )), static fn ($value): bool => is_array($value) ? array() !== $value : '' !== trim((string) $value));

        // Purely additive, cross-route current hooks cannot be frozen into a
        // block's className. Selector projection restores their runtime paint;
        // class swaps retain their resting half and existing item-level logic.
        // The proof is per navigation item: the same utility authored on
        // body content (a price in `text-primary`) is not route state.
        if (isset($attrs['className']) && $this->session->reusableComponentState()->carriesRestingNavigation($element)) {
            $attrs['className'] = implode(' ', array_filter(SourceDom::tokens($attrs['className']), fn(string $class): bool => !$this->session->authorSelectorProjectionState()->isAdditiveCurrentNavigationClass($class)));
            if ('' === $attrs['className']) unset($attrs['className']);
        }

        if ( array() !== $nativeGridPlacement['placement'] ) {
            $style = ArrayField::array($attrs, 'style');
            // The keys are core's child layout values
            // (wp_get_layout_child_values()), rendered by
            // wp_get_child_layout_style_rules() for children of a
            // layout.type=grid container; they do not serialize into the
            // wrapper's inline style. Merged rather than assigned: other
            // resolution on this element may already have populated
            // style.layout (e.g. selfStretch/flexSize for a flex-item child),
            // and grid placement must not clobber it.
            $existingChildLayout = ArrayField::array($style, 'layout');
            $style['layout'] = array_merge($existingChildLayout, $nativeGridPlacement['placement']);
            $attrs['style'] = $style;
        }

        $cache->attributes[$cacheKey] = $attrs;

        return $attrs;
    }

    /**
     * Some source selectors mix static box presentation with a runtime-owned
     * transform/visibility declaration on the same source class. A replaced
     * component cannot keep that class around its rebuilt slides; transfer only
     * missing, unconditional core-supported geometry to the native block attrs.
     * Conditional families are left to the source stylesheet cascade.
     *
     * @param array<string, string> $base
     * @return array<string, string>
     */
    private function mergeUnownedStaticGeometryDeclarations(DOMElement $element, array $base): array
    {
        $properties = array_fill_keys(array(
            'display', 'flex-direction', 'flex-wrap', 'justify-content', 'align-items', 'align-content',
            'gap', 'row-gap', 'column-gap', 'grid-template-columns', 'grid-template-rows',
            'grid-auto-flow', 'grid-auto-columns', 'grid-auto-rows',
            'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
            'position', 'overflow', 'overflow-x', 'overflow-y', 'box-sizing',
            'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
            'margin-block', 'margin-block-start', 'margin-block-end', 'margin-inline', 'margin-inline-start', 'margin-inline-end',
            'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
            'padding-block', 'padding-block-start', 'padding-block-end', 'padding-inline', 'padding-inline-start', 'padding-inline-end',
        ), true);
        $missing = array_fill_keys(array_diff_key($properties, $base), true);
        if (array() === $missing) {
            return $base;
        }
        $owned = array();
        foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) {
            if (!empty($rule['conditions'])) {
                continue;
            }
            $matched = false;
            foreach (ArrayField::array($rule, 'selectors') as $selectorRecord) {
                $selector = trim((string) ($selectorRecord['selector'] ?? ''));
                if ('' !== $selector && $this->session->sourceStyleResolutionState()->matches($element, $selector)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                continue;
            }
            $geometry = array_intersect_key(ArrayField::array($rule, 'declarations'), $missing);
            if (array() !== $geometry) {
                $owned = SourceDeclarations::merge($owned, $geometry);
            }
        }
        return SourceDeclarations::merge($base, $owned);
    }

    /**
     * Native core 7.1 grid child placement for this element, when the parent
     * element is emitted as a core grid layout container (issue #2139 step
     * 1).
     *
     * Placement resolves from the resting cascaded-value stream (matched
     * non-conditional author rules plus the inline style), so class-authored
     * and inline placement convert alike. Author rules are never rewritten:
     * converted properties leave only the per-element inline geometry
     * carrier, and a class-owned rule is restated natively from the same
     * resolved value. Placement with a media-query variant stays entirely
     * author/carrier owned.
     *
     * The parent check runs first because it is memoized and most elements
     * are not grid items. Under a parent that is not a core grid, only inline
     * placement is diagnosed; the parent keeps the subtree CSS-owned, so
     * class-authored placement there loses nothing.
     *
     * @return array{placement: array<string, int>, excluded: list<string>}
     */
    private function nativeGridChildPlacement(DOMElement $element): array
    {
        $parent = $element->parentNode instanceof DOMElement ? $element->parentNode : null;
        if ( null === $parent || ! $this->parentEmitsCoreGridLayout($parent) ) {
            $inline = SourceDeclarations::inline($element);
            if ( $this->inlineGeometry()->declaresGridPlacement($inline) ) {
                $this->recordGridPlacementCarrierFinding($element, 'grid_placement_parent_not_core_grid');
            }

            return array( 'placement' => array(), 'excluded' => array() );
        }

        $geometry = $this->inlineGeometry();
        // Grid placement is outside the classification allow-list that feeds
        // structuralPresentationDeclarations(), so it resolves from the
        // generic cascaded-value stream: matched resting author rules plus
        // the inline style, without media-conditional rules.
        $placementDeclarations = array_intersect_key(
            $this->cascade->declarations($element),
            array_fill_keys($geometry->gridItemPlacementProperties(), true)
        );
        if ( ! $geometry->declaresGridPlacement($placementDeclarations) ) {
            return array( 'placement' => array(), 'excluded' => array() );
        }
        $resolved = $this->structuralPresentationDeclarations($element);

        // Absolutely positioned grid children place their containing block
        // through grid-area; that projection (issue #2139 step 2) is not the
        // native child layout core renders here.
        $position = CssValueInspector::comparable((string) ( $resolved['position'] ?? '' ));
        if ( in_array($position, array( 'absolute', 'fixed' ), true) ) {
            return array( 'placement' => array(), 'excluded' => array() );
        }

        $resolution = $geometry->resolveGridChildPlacement($placementDeclarations);
        if ( null !== $resolution['reason'] ) {
            $this->recordGridPlacementCarrierFinding($element, $resolution['reason']);
        }
        if ( array() === $resolution['placement'] ) {
            return array( 'placement' => array(), 'excluded' => array() );
        }

        if ( $this->conditionalStyle()->hasConditionalGridPlacement($element) ) {
            // The placement varies under a media query and the transformer
            // has no destination viewport breakpoint mapping. Core's
            // unconditional child-layout rule and the author's media-query
            // rule tie on specificity, so emitting the base placement natively
            // could override the responsive variant depending on stylesheet
            // order. The whole placement stays author/carrier owned.
            $this->recordGridPlacementCarrierFinding($element, 'grid_placement_responsive_unmapped');

            return array( 'placement' => array(), 'excluded' => array() );
        }

        return array( 'placement' => $resolution['placement'], 'excluded' => $resolution['converted'] );
    }

    /** Inline placement routed to the button save box that participates in layout. */
    public function buttonItemPlacementClassName(DOMElement $element, string $targetSuffix): string
    {
        $properties = InlineGeometry::itemPlacementProperties();
        $inline = SourceDeclarations::inline($element);
        if (array() === array_intersect_key($inline, array_fill_keys($properties, true))) {
            return '';
        }

        return $this->inlineGeometry()->className(
            $element,
            array_diff(array_keys($inline), $properties),
            targetSuffix: $targetSuffix
        );
    }

    /** Whether this element's block is emitted with a native grid layout. */
    public function emitsCoreGridLayout(DOMElement $element): bool
    {
        return $this->parentEmitsCoreGridLayout($element);
    }

    /**
     * Whether the block hosting this element's parent is emitted with a
     * native `layout.type: grid` attribute, mirroring the layout attribute
     * and CSS-ownership demotion the emitters apply.
     */
    private function parentEmitsCoreGridLayout(DOMElement $parent): bool
    {
        $cache = $this->session->presentationResolutionCache();
        $key = $cache->elementKey($parent) . ':core-grid-parent';
        if ( isset($this->coreGridParentCache[$key]) ) {
            return $this->coreGridParentCache[$key];
        }

        $declarations = $this->conditionalStyle()->classOwnedResponsiveDeclarations(
            $parent,
            $this->presentationDeclarations($parent)
        );

        return $this->coreGridParentCache[$key] = $this->inlineGeometry()->isCoreGridContainerParent(
            $parent,
            $this->stylesheetRuleAnalyzer()->cssDeclarationString($declarations)
        );
    }

    private function recordGridPlacementCarrierFinding(DOMElement $element, string $reason): void
    {
        $this->session->transformationEvidenceState()->recordGridPlacementCarrierFinding(
            SourceDom::elementSelector($element),
            $reason
        );
    }

    /** Preserve authored inline CSS except typography already supplied by the parent. */
    public function serializedInlineStyle(DOMElement $element): string
    {
        $style = SourceDeclarations::attributeText(SourceDom::attr($element, 'style'));
        // Lowered RichText carriers already own their effective declarations;
        // their synthetic ancestry is not the original inheritance context.
        $declarations = SourceDeclarations::parse($style);
        if ('mark' === strtolower($element->tagName)
            && ('none' === SourceDom::attr($element, 'role') || isset($declarations['--blocks-engine-richtext-marker']))) return $style;
        $effective = $this->typography()->withoutRedundantInheritedTypography($element, $declarations);

        return $effective === $declarations ? $style : $this->stylesheetRuleAnalyzer()->cssDeclarationString($effective);
    }

    /**
     * Serialize RichText without unpainted flex/grid boundary whitespace or
     * redundant inherited typography. Resolve styles against source ancestry.
     * Outer anchor markup also needs semantic selector carriers; inner RichText
     * materialization owns its own carrier and declaration projection.
     */
    public function richTextSerializationSource(DOMElement $element, bool $carrySemanticClasses = false): DOMElement
    {
        $blockifiesChildren = function (DOMElement $container): bool {
            $display = CssValueInspector::comparable($this->authorViewport->reference($container, array( 'display' ))['display'] ?? '');

            return 1 === preg_match('/(?<![\w-])(?:inline-)?(?:flex|grid)(?![\w-])/', $display);
        };
        $serialized = SourceDom::withoutBlockifiedBoundaryWhitespace($element, $blockifiesChildren);
        $clone = SourceDom::canonicalizedSerializationClone($serialized);
        SourceDom::removeInteractivityAttributes($clone);
        \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CommentTextRunBoundaries::mergeBlockifiedRuns($element, $clone, $blockifiesChildren);
        if ( \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CommentTextRunBoundaries::hasEmptySeams($clone) && $this->movesTextAcrossClip($element) ) {
            \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CommentTextRunBoundaries::keepEmptySeamsIn($clone);
        }
        SourceDom::projectInlineStyles($element, $clone, $this->serializedInlineStyle(...));
        // A menu link kept as rich text is saved at rest, like a whole menu kept
        // as markup; the served route restores its current item.
        $this->session->reusableComponentState()->withRestingNavigationEvidence($element, $clone);
        RouteStateProjector::withRestingNavigation($clone);
        if ( $carrySemanticClasses ) {
            $targets = array_merge(array($clone), iterator_to_array($clone->getElementsByTagName('*')));
            foreach (array_merge(array($element), iterator_to_array($element->getElementsByTagName('*'))) as $index => $source) {
                if ( 'true' !== SourceDom::attr($source, 'aria-hidden') ) {
                    // Copy identity only: materializing these descendants would drop
                    // decorative wrappers and could freeze class-owned CSS inline.
                    $projections = $this->session->authorSelectorProjectionState();
                    $path = SourceDom::sourceElementIdentity($source);
                    $semantic = $projections->semanticMarker($path);
                    if ( '' !== $semantic ) {
                        $targets[$index]->setAttribute('class', SourceDom::mergeClassNames(
                            SourceDom::attr($targets[$index], 'class'),
                            implode(' ', $projections->semanticCarrierClasses($semantic, $path))
                        ));
                    }
                }
            }
        }
        $this->collapseUnpaintedWhitespace($element, $clone);
        return $clone;
    }

    /**
     * Give a RichText value's clone the white space its source paints.
     *
     * RichText stores a literal line ending as a line break, so one that
     * follows a `<br>` would show the author a second break.
     */
    public function collapseUnpaintedWhitespace(DOMElement $element, DOMElement $clone): void
    {
        // RichText parses literal line endings as spaces. Canonicalize collapsed
        // text before saving too, so the initial frontend and editable value
        // agree. Resolve against source ancestry, not the detached clone; pre
        // and pre-line content must retain its meaningful line endings.
        $sources = array_merge(array($element), iterator_to_array($element->getElementsByTagName('*')));
        $targets = array_merge(array($clone), iterator_to_array($clone->getElementsByTagName('*')));
        $paintsSpaces = new \SplObjectStorage();
        $collapsesSpaces = new \SplObjectStorage();
        foreach ($sources as $index => $source) {
            $collapse = '';
            for ($ancestor = $source; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                $declarations = $this->authorViewport->reference($ancestor, array('white-space', 'white-space-collapse'));
                $collapse = CssValueInspector::comparable($declarations['white-space-collapse'] ?? $declarations['white-space'] ?? '');
                if (!in_array($collapse, array('', 'inherit', 'unset'), true)) break;
            }
            if (!in_array($collapse, array('', 'normal', 'nowrap', 'collapse', 'initial'), true)) {
                if (!in_array($collapse, array('pre-line', 'preserve-breaks'), true)) {
                    self::keepPaintedSpaceRuns($targets[$index], $clone, 'pre-wrap' === $collapse);
                    $paintsSpaces[$targets[$index]] = true;
                }
                continue;
            }
            $collapsesSpaces[$targets[$index]] = $source;
            $endsWithSpace = false;
            foreach ($targets[$index]->childNodes as $child) {
                if ($child instanceof \DOMText) {
                    $text = preg_replace('/[ \t\r\n\f]+/', ' ', $child->nodeValue ?? '') ?? '';
                    if ($endsWithSpace) $text = ltrim($text, ' ');
                    $child->nodeValue = $text;
                    if ('' !== $text) $endsWithSpace = str_ends_with($text, ' ');
                } elseif (!$child instanceof \DOMComment) {
                    $endsWithSpace = false;
                }
            }
        }
        $this->dropLineEdgeSpaces($element, $clone, array_combine(array_map('spl_object_id', $targets), $sources), $collapsesSpaces);
        if ($paintsSpaces->count() > 0) {
            self::keepPaintedBoundarySpaces($clone, $paintsSpaces);
            self::keepPaintedBlankLine($clone, $paintsSpaces);
        }
    }

    /**
     * CSS removes a collapsible space at the start and the end of a line. An
     * editable RichText is `white-space: pre-wrap` and paints it: the line
     * after `<br> ` starts one space late, and a centred one is off by half of
     * it. Drop the spaces a break or the edge of the text block makes
     * invisible, wherever inline elements put them. A break that some viewport
     * or device hides joins its two lines there, so its space stays. So does
     * the space beside a word that `::before` or `::after` generates, and the
     * one in a paragraph that some viewport or device lays out inline.
     *
     * @param array<int, DOMElement> $sources Source elements by the object id of their clone.
     * @param \SplObjectStorage<DOMElement, DOMElement> $collapsesSpaces Clones whose own text collapses.
     */
    private function dropLineEdgeSpaces(DOMElement $element, DOMElement $clone, array $sources, \SplObjectStorage $collapsesSpaces): void
    {
        if ('' === trim($clone->textContent, ' ') || (1 !== preg_match('/^ | $/', $clone->textContent) && 0 === $clone->getElementsByTagName('br')->length)) return;
        $textBlock = 1 === preg_match('/^(?:p|h[1-6])$/i', $element->tagName) && $this->ownsItsLinesEverywhere($element);
        $atLineStart = $textBlock;
        // Text since the last painted glyph or box, whose spaces end a line if a break follows.
        $tail = array();
        $endLine = function () use (&$tail, $clone, $sources): void {
            foreach (array_reverse($tail) as $text) {
                if ($this->meetsGeneratedBox($text, 'after', $clone, $sources)) break;
                $text->data = rtrim($text->data, ' ');
                if ('' !== $text->data) break;
            }
            $tail = array();
        };
        $leaves = iterator_to_array((new \DOMXPath($clone->ownerDocument))->query('.//text()|.//*[not(node())]', $clone) ?: array(), false);
        foreach ($leaves as $index => $node) {
            if ($node instanceof \DOMText) {
                if (!$node->parentNode instanceof DOMElement || !isset($collapsesSpaces[$node->parentNode])) {
                    $atLineStart = false;
                    $tail = array();
                    continue;
                }
                if ($atLineStart && str_starts_with($node->data, ' ') && !$this->meetsGeneratedBox($node, 'before', $clone, $sources)) $node->data = ltrim($node->data, ' ');
                if ('' === $node->data) continue;
                $atLineStart = false;
                if ('' !== trim($node->data, ' ')) $tail = array();
                $tail[] = $node;
            } elseif ($node instanceof DOMElement) {
                $source = $sources[spl_object_id($node)] ?? null;
                $next = $leaves[$index + 1] ?? null;
                $spaced = array() !== $tail && str_ends_with(end($tail)->data, ' ') || $next instanceof \DOMText && str_starts_with($next->data, ' ');
                $atLineStart = $spaced && 'br' === strtolower($node->tagName) && null !== $source && $this->breaksLineEverywhere($source);
                if ($atLineStart) $endLine();
                $tail = array();
            }
        }
        if ($textBlock) $endLine();
    }

    /** Whether the element is a box of its own lines, not part of a line around it, on every viewport and device. */
    private function ownsItsLinesEverywhere(DOMElement $element): bool
    {
        $displays = array($this->authorViewport->reference($element, array('display'))['display'] ?? '');
        foreach ($this->authorViewport->sampleWidths() as $width) {
            $displays[] = $this->authorViewport->atViewport($element, array('display'), $width)['display'] ?? '';
        }
        foreach ($displays as $display) {
            if (1 === preg_match('/^(?:inline|contents)/', CssValueInspector::comparable($display))) return false;
        }

        return !$this->authorViewport->differsByCaptureDevice($element, 'display');
    }

    /**
     * Whether a `::before` box precedes the text on its line, or an `::after`
     * box follows it: one of an element the text starts, or ends.
     *
     * @param array<int, DOMElement> $sources Source elements by the object id of their clone.
     */
    private function meetsGeneratedBox(\DOMText $text, string $pseudo, DOMElement $root, array $sources): bool
    {
        for ($node = $text; !$node->isSameNode($root); $node = $parent) {
            for ($sibling = $node; $sibling = 'before' === $pseudo ? $sibling->previousSibling : $sibling->nextSibling;) {
                if ($sibling instanceof DOMElement || ($sibling instanceof \DOMText && '' !== $sibling->data)) return false;
            }
            $parent = $node->parentNode;
            if (!$parent instanceof DOMElement) return false;
            $source = $sources[spl_object_id($parent)] ?? null;
            if (null !== $source && $this->mayGeneratePseudoElementBox($source, array($pseudo))) return true;
        }

        return false;
    }

    /** Whether no captured device and no viewport hides the line break. */
    private function breaksLineEverywhere(DOMElement $break): bool
    {
        foreach (SourceDom::tokens($break->getAttribute('class')) as $class) {
            if (1 !== preg_match('/^(?:' . preg_quote(EngineMarker::DEVICE_ONLY_CLASS_PREFIX, '/') . '|' . preg_quote(EngineMarker::DEVICE_HIDE_CLASS_PREFIX, '/') . ')/', $class) && !CaptureEvidence::isDeviceIslandClass($class)) continue;
            return false;
        }
        // Device copies folded into one block hide the breaks of one copy where the other showed.
        for ($element = $break->parentNode; $element instanceof DOMElement; $element = $element->parentNode) {
            if (str_contains($element->getAttribute('class'), EngineMarker::DEVICE_COPY_CLASS_PREFIX)) return false;
        }
        foreach ($this->authorViewport->sampleWidths() as $width) {
            if ('none' === CssValueInspector::comparable($this->authorViewport->atViewport($break, array('display'), $width)['display'] ?? '')) return false;
        }

        return !$this->authorViewport->differsByCaptureDevice($break, 'display');
    }

    /**
     * A paragraph or heading whose only content is a painted space is a blank
     * line: the space gives it a line box, so it holds its line height between
     * its neighbours. RichText drops that space as an empty value and the
     * lines below move up. A no-break space keeps the line, as it does for a
     * longer run ({@see self::keepPaintedSpaceRuns()}) and a lone break. An
     * empty inline, a break or an image makes it more than a blank line.
     *
     * @param \SplObjectStorage<DOMElement, mixed> $paintsSpaces Elements whose own text keeps its spaces.
     */
    private static function keepPaintedBlankLine(DOMElement $root, \SplObjectStorage $paintsSpaces): void
    {
        if (1 !== preg_match('/^(?:p|h[1-6])$/i', $root->tagName) || 1 !== preg_match('/^ +$/', $root->textContent)) return;
        $xpath = new \DOMXPath($root->ownerDocument);
        if (0 < $xpath->query('.//*[not(node())]', $root)->length) return;
        foreach ($xpath->query('.//text()[. != ""]', $root) ?: array() as $text) {
            if ($text instanceof \DOMText && $text->parentNode instanceof DOMElement && isset($paintsSpaces[$text->parentNode])) {
                $text->data = substr_replace($text->data, "\u{00A0}", 0, 1);
                return;
            }
        }
    }

    /**
     * RichText also drops a space that meets another space across an element
     * boundary, even where the cascade paints both (two `pre-wrap` spans that
     * hold one space each). Make the first a no-break space, so the editor
     * keeps both. The second stays a space: a line that breaks in the gap must
     * start at the next word, not with a painted no-break space. Two
     * collapsible spaces stay as they are, since the front end paints one
     * space for them, as RichText does. So does a gap that ends its line,
     * whose spaces hang unpainted.
     *
     * @param \SplObjectStorage<DOMElement, mixed> $paintsSpaces Elements whose own text keeps its spaces.
     */
    private static function keepPaintedBoundarySpaces(DOMElement $root, \SplObjectStorage $paintsSpaces): void
    {
        $previous = null;
        $meeting = array();
        foreach ((new \DOMXPath($root->ownerDocument))->query('.//text()[. != ""] | .//*[not(node())]', $root) ?: array() as $node) {
            if (!$node instanceof \DOMText) {
                // A line break or an image: spaces on its two sides never meet.
                $previous = null;
                $meeting = array();
                continue;
            }
            if ($previous instanceof \DOMText && str_ends_with($previous->data, ' ') && str_starts_with($node->data, ' ')) {
                $previousPaints = $previous->parentNode instanceof DOMElement && isset($paintsSpaces[$previous->parentNode]);
                if ($previousPaints || ($node->parentNode instanceof DOMElement && isset($paintsSpaces[$node->parentNode]))) {
                    // A collapsible space with no word before it may itself be
                    // unpainted (it can start the line); keep the painted one.
                    $meeting[] = $previousPaints || '' !== rtrim($previous->data, ' ') ? array($previous, -1) : array($node, 0);
                }
            }
            if ('' !== trim($node->data, ' ')) {
                foreach ($meeting as [$text, $offset]) $text->data = substr_replace($text->data, "\u{00A0}", $offset, 1);
                $meeting = array();
            }
            $previous = $node;
        }
    }

    /**
     * RichText collapses every run of spaces to one, and drops a space at the
     * edge of its value, even where the cascade paints them (a `pre-wrap` gap
     * between two words), so the editor would show less space than the front
     * end. Alternate no-break spaces into each run, with one at an edge of the
     * text: both views then paint every space, and the run still wraps.
     *
     * A `pre-wrap` run that ends its line hangs when the line is full. No-break
     * spaces there would wrap onto a line of their own, so it stays plain.
     */
    private static function keepPaintedSpaceRuns(DOMElement $element, DOMElement $root, bool $hangsAtLineEnd): void
    {
        foreach ($element->childNodes as $child) {
            $text = $child instanceof \DOMText ? (string) $child->nodeValue : '';
            if (!str_contains($text, '  ')) continue;
            if ($hangsAtLineEnd && str_ends_with($text, '  ') && '' !== trim($root->textContent, ' ') && self::endsLine($child, $root)) {
                $hanging = substr($text, strlen(rtrim($text, ' ')));
                $text = rtrim($text, ' ');
            } else {
                $hanging = '';
            }
            $child->nodeValue = (string) preg_replace_callback('/ {2,}/', static function (array $run) use ($text): string {
                $length = strlen($run[0][0]);
                $atEnd = $run[0][1] + $length === strlen($text);
                $spaces = '';
                for ($i = 0; $i < $length; $i++) $spaces .= 0 === $i % 2 || ($atEnd && $i === $length - 1) ? "\u{00A0}" : ' ';
                return $spaces;
            }, $text, -1, $count, PREG_OFFSET_CAPTURE) . $hanging;
        }
    }

    /** Whether only spaces follow a text node before a line break or the end of the value. */
    private static function endsLine(\DOMNode $node, DOMElement $root): bool
    {
        while (!$node->isSameNode($root)) {
            for ($next = $node->nextSibling; null !== $next; $next = $next->nextSibling) {
                if ($next instanceof \DOMComment) continue;
                if ($next instanceof DOMElement && 'br' === strtolower($next->tagName)) return true;
                if (!$next instanceof \DOMText || '' !== trim($next->data, ' ')) return false;
            }
            if (!$node->parentNode instanceof DOMElement) return true;
            $node = $node->parentNode;
        }
        return true;
    }

    /**
     * Which cascade a table cell's authored padding and border come from.
     *
     * Core's `.wp-block-table td, th { padding; border }` is unlayered, so it
     * beats every author rule inside an `@layer`. Returns the property
     * families (`padding`, `border`) that author rules set on this cell, each
     * mapped to whether every such declaration is layered.
     *
     * @return array<string, bool>
     */
    public function tableCellBoxLayering(DOMElement $cell): array
    {
        return $this->authorPropertyFamilyLayering($cell, array(
            'padding' => '/^padding(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?(?:-(?:width|style|color))?$/',
            'border' => '/^border(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?(?:-(?:width|style|color))?$/',
        ));
    }

    /**
     * Whether every matching author rule for each family is layered.
     * Absent families are omitted; an unlayered declaration vetoes the family.
     * By default state rules are excluded. Cascade bridges include potential
     * state subjects too, so an unlayered hover rule is never rolled back.
     *
     * @param array<string, string> $propertyFamilies Family => property-name regex.
     * @return array<string, bool>
     */
    public function authorPropertyFamilyLayering(DOMElement $element, array $propertyFamilies, bool $includeStates = false): array
    {
        $authorStyles = $this->session->authorStyleAnalysis();
        $selectorCache = $authorStyles->selectorMatchCache();
        $families = array();
        foreach ( $authorStyles->propertyFamilyRules($propertyFamilies) as $entry ) {
            $rule = $entry['rule'];
            $matched = false;
            foreach ( ArrayField::array($rule, 'selectors') as $record ) {
                $selector = (string) ( $record['selector'] ?? '' );
                if ( '' === $selector ) continue;
                if ( $this->selectorCarriesPseudoState($selector) ) {
                    if ( ! $includeStates ) continue;
                    $selector = preg_replace('/:(?:hover|focus-visible|focus-within|focus|active|visited|any-link|link|disabled|enabled|target)(?![\\w(-])/i', '', $selector) ?? $selector;
                    $parsed = $this->session->sourceStyleResolutionState()->parsedSelector($selector);
                } else {
                    $parsed = ArrayField::array($record, 'parsed');
                }
                $match = $selectorCache->matches($element, $selector, $parsed);
                if ( ( $match['supported'] ?? false ) && ( $match['matches'] ?? false ) ) {
                    $matched = true;
                    break;
                }
            }
            if ( ! $matched ) {
                continue;
            }
            $layered = false;
            foreach ( ArrayField::array($rule, 'conditions') as $condition ) {
                if ( 1 === preg_match('/^@layer\b/i', trim((string) preg_replace('#/\*.*?\*/#s', '', (string) $condition))) ) {
                    $layered = true;
                }
            }
            foreach ( $entry['families'] as $family ) {
                $families[ $family ] = ( $families[ $family ] ?? true ) && $layered;
            }
        }

        return $families;
    }

    /**
     * Preserve layered responsive margin winners on the emitted block root.
     * WordPress layout defaults are unlayered and therefore outrank normal
     * author declarations retained inside a named cascade layer.
     */
    public function responsiveBlockMarginTopClassName(DOMElement $element): string
    {
        if (! $this->conditionalStyle()->hasConditionalDeclarationForProperties($element, array('margin-top', 'margin'))) return '';
        $inline = SourceDeclarations::inline($element);
        if (array_intersect_key($inline, array_flip(array('margin', 'margin-top', 'margin-block', 'margin-block-start'))) !== array()) {
            return '';
        }

        $sequence = $this->conditionalStyle()->declarationSequence($element, 'margin-top');
        if (array() === $sequence) {
            return '';
        }
        $fact = self::stylesheetCascadeFact(...);

        $baseWinner = null;
        foreach ($sequence as $entry) {
            if (array() !== $entry['queries']) continue;
            if (null === $baseWinner || CssCascade::wins($fact($entry), $fact($baseWinner))) $baseWinner = $entry;
        }
        $conditionalWinners = array();
        foreach ($sequence as $entry) {
            if (array() === $entry['queries'] || (null !== $baseWinner && ! CssCascade::wins($fact($entry), $fact($baseWinner)))) continue;
            $condition = implode('{', $entry['queries']);
            $current = $conditionalWinners[$condition] ?? null;
            if (null === $current || CssCascade::wins($fact($entry), $fact($current))) $conditionalWinners[$condition] = $entry;
        }
        $winners = array_merge(null === $baseWinner ? array() : array($baseWinner), array_values($conditionalWinners));
        if (array() === $conditionalWinners || array() === array_filter($winners, static fn (array $entry): bool => null !== $entry['layerRank'])) {
            return '';
        }
        foreach ($winners as $entry) {
            if ($entry['important']) return '';
        }

        // These group-source tags have no user-agent block margin. When only
        // a conditional author rule exists, carry that real zero baseline too,
        // rather than letting an unlayered WordPress block default fill it in.
        if ( null === $baseWinner && !in_array(strtolower($element->tagName), array('article', 'aside', 'div', 'footer', 'header', 'main', 'nav', 'section'), true) ) return '';
        $base = null === $baseWinner ? '0px' : CssValueInspector::carriableDeclarationValue($baseWinner['value']);
        $conditional = array();
        $orderedConditionalWinners = array();
        foreach ($conditionalWinners as $condition => $entry) {
            $orderedConditionalWinners[] = array(
                'condition' => $condition,
                'entry' => $entry,
                'position' => count($orderedConditionalWinners),
            );
        }
        usort($orderedConditionalWinners, static function (array $left, array $right) use ($fact): int {
            $leftWins = CssCascade::wins($fact($left['entry']), $fact($right['entry']));
            $rightWins = CssCascade::wins($fact($right['entry']), $fact($left['entry']));
            if ($leftWins === $rightWins) {
                return $left['position'] <=> $right['position'];
            }

            // Projected rules use one generated selector, so specificity and
            // source order must be represented by output order when their
            // responsive conditions overlap. Emit the source cascade loser
            // first so the winning declaration remains last in the browser.
            return $leftWins ? 1 : -1;
        });
        foreach ($orderedConditionalWinners as $winner) {
            $condition = $winner['condition'];
            $entry = $winner['entry'];
            $value = CssValueInspector::carriableDeclarationValue($entry['value']);
            if ('' !== $value) $conditional[$condition] = $value;
        }
        if ('' === $base && array() === $conditional) return '';

        // Content-addressed like responsive typography: equal margins share a marker.
        $marker = 'blocks-engine-responsive-margin-top-' . substr(hash(
            'sha256',
            $base . "\n" . serialize($conditional)
        ), 0, 12);
        $this->session->generatedSupportStylesheetState()->registerResponsiveBlockMarginTop($marker, $base, $conditional);

        return $marker;
    }

    /** A declaration-sequence entry as a stylesheet-origin CssCascade::wins() fact. */
    private static function stylesheetCascadeFact(array $entry): array
    {
        return array(
            'important' => $entry['important'],
            'inline' => false,
            'layer' => $entry['layerRank'],
            'specificity' => $entry['specificity'],
            'order' => $entry['order'],
        );
    }

    /** Whether an unconditional universal/type rule supplies a shared zero box.
     * Scoped resets remain instance-owned when they win the source cascade:
     * their inline zeros may be needed to neutralise WordPress element chrome.
     * Class, state and responsive resets remain instance-owned.
     */
    public function hasGlobalZeroBox(DOMElement $element, string $box, string $side): bool
    {
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule) {
            $selector = trim((string) ($rule['selector'] ?? ''));
            $parsed = CssSelectorMatcher::parse($selector);
            if (!($parsed['supported'] ?? false)) continue;
            $specificity = CssSelectorMatcher::specificityCounts($parsed);
            if (0 !== $specificity['ids'] || 0 !== $specificity['classes'] || 1 < $specificity['types']) continue;
            foreach ($rule['conditions'] ?? array() as $condition) {
                if (1 !== preg_match('/^@layer\b/i', trim($condition))) continue 2;
            }
            $value = CssValueInspector::withoutImportant((string) ($rule['declarations'][$box] ?? ''));
            if (!CssValueInspector::isZeroLength($value)) continue;
            // The device-document gate scopes every rule of a device sheet.
            // The output still carries it, so it does not scope the reset.
            if (!str_contains(EngineMarker::withoutDeviceDocumentGate($selector), ':where(')) return true;

            // Compare the source winner, not just the presence of a reset. Keep
            // pending var() values in the shared cascade so an unresolved logical
            // margin can still defeat a physical zero from the reset.
            $cascade = array();
            $sequence = 0;
            $rules = array_merge($this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, 'static'), $this->session->sourceStyleResolutionState()->matchingRules($element, 'cascaded-values'));
            usort($rules, static fn(array $left, array $right): int => ($left['cascadeOrder'] ?? 0) <=> ($right['cascadeOrder'] ?? 0));
            foreach ($rules as $matched) {
                $this->applyZeroBoxCascade($cascade, $matched['sourceSpacingDeclarations'] ?? array(), $box, $side, false, $this->cascade->specificity((string) $matched['selector']), $sequence, $matched['layerRank'] ?? null);
            }
            $this->applyZeroBoxCascade($cascade, SourceDeclarations::inline($element), $box, $side, true, array(PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX), $sequence);
            return isset($cascade[$box . '-' . $side]) && !CssValueInspector::isZeroLength($cascade[$box . '-' . $side]['value']);
        }
        return false;
    }

    /** Rank overlapping spacing declarations without resolving pending values. */
    private function applyZeroBoxCascade(array &$cascade, array $declarations, string $box, string $side, bool $inline, array $specificity, int &$sequence, ?int $layer = null): void
    {
        $physical = $box . '-' . $side;
        $axis = in_array($side, array('top', 'bottom'), true) ? 'block' : 'inline';
        $edge = in_array($side, array('top', 'left'), true) ? 'start' : 'end';
        foreach ($declarations as $property => $value) {
            if (!in_array($property, array($box, $physical, $box . '-' . $axis, $box . '-' . $axis . '-' . $edge, 'all'), true)) continue;
            // Expand literal shorthands per side; keep pending var() values
            // intact when expansion cannot supply a physical longhand.
            $expanded = SourceDeclarations::parse($property . ':' . $value);
            $value = $expanded[$physical] ?? $value;
            $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration($cascade, 'all' === $property ? 'all' : $physical, $value, $inline, $specificity, ++$sequence, $layer);
        }
    }

    /**
     * Value a rule states for this element that the matcher cannot evaluate.
     *
     * Selectors using `:is`, `:where`, `:not` or `:has` are not matched
     * structurally, so declarations they carry never reach the cascade. When
     * such a rule names this element by id or class, the value is still the
     * source's stated intent for it, and losing it silently drops the element
     * to the destination default.
     *
     * A selector the matcher does evaluate only counts where it matches, and
     * a conditional rule only where its condition holds at the reference
     * viewport: a phone rule is not the value the document renders with.
     *
     * Later rules win, matching declaration order, since specificity cannot be
     * compared for a selector that was never parsed.
     */
    public function unsupportedSelectorDeclaration(DOMElement $element, string $property): string
    {
        $value = '';
        foreach ( $this->unsupportedSelectorRuleCandidates($element) as $rule ) {
            $declared = trim((string) ( $rule['declarations'][$property] ?? '' ));
            $selector = (string) ( $rule['selector'] ?? '' );
            if ( '' === $declared
                || ! $this->unsupportedSelectorReferencesElement($selector, $element)
                // The matcher reads this one, and it names the element only as
                // part of another subject's path (`.item .label`).
                || ( $this->stylesheetRuleAnalyzer()->isSupportedCssSelector($selector) && ! $this->session->sourceStyleResolutionState()->matches($element, $selector) )
                || ! $this->conditionalStyle()->conditionsApplyAtReferenceViewport(ArrayField::array($rule, 'conditions'))
            ) {
                continue;
            }
            $value = $declared;
        }

        return $value;
    }

    /**
     * The functional-pseudo rules (static, then conditional, in source order)
     * whose selectors can name the element's id or one of its classes.
     *
     * @return list<array<string, mixed>>
     */
    private function unsupportedSelectorRuleCandidates(DOMElement $element): array
    {
        $index = $this->session->sourceStyleResolutionState()->ruleCandidateIndexes['unsupported-selector'] ??= $this->unsupportedSelectorRuleIndex();
        $runs = SelectorNameRuns::naming($element);
        if ( null === $runs ) {
            return $index['rules'];
        }
        $orders = array();
        foreach ( $runs as $run ) {
            $orders += $index['names'][$run] ?? array();
        }
        ksort($orders);
        return array_values(array_intersect_key($index['rules'], $orders));
    }

    /** @return array{rules: list<array<string, mixed>>, names: array<string, array<int, true>>} */
    private function unsupportedSelectorRuleIndex(): array
    {
        $index = array( 'rules' => array(), 'names' => array() );
        foreach ( array( $this->session->sourceStyleResolutionState()->staticRules(), $this->session->sourceStyleResolutionState()->conditionalRules() ) as $rules ) {
            foreach ( $rules as $rule ) {
                $selector = (string) ( $rule['selector'] ?? '' );
                if ( 1 !== preg_match('/:(?:is|where|not|has)\s*\(/i', $selector) ) {
                    continue;
                }
                $order = count($index['rules']);
                $index['rules'][] = $rule;
                foreach ( SelectorNameRuns::spelled($selector) as $run ) {
                    $index['names'][$run][$order] = true;
                }
            }
        }
        return $index;
    }

    private function unsupportedSelectorReferencesElement(string $selector, DOMElement $element): bool
    {
        $id = trim(SourceDom::attr($element, 'id'));
        if ( '' !== $id && 1 === preg_match('/#' . preg_quote($id, '/') . '(?![\w-])/', $selector) ) {
            return true;
        }
        foreach ( SourceDom::tokens(SourceDom::attr($element, 'class')) as $className ) {
            if ( '' !== $className && 1 === preg_match('/' . CssIdent::classSelectorRegex($className) . '(?![\w-])/', $selector) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Author-rule paint that reads a source custom property inside functional
     * notation (the `rgb(var(--channels))` channel-triple idiom, or a nested
     * fallback chain) as the colour it computes at the element's scope.
     *
     * The mapper already resolves a bare `var()` colour this way so preset
     * matching does not need the source ancestors; a nested reference was
     * stored verbatim instead, a block literal that no palette preset can
     * match. Conditional redefinitions were already demoted by
     * {@see ConditionalStyleResolver::classOwnedResponsiveDeclarations()}, and
     * the author rule is still projected, so a reference the source proves
     * invalid is left to it rather than written to the block. Inline paint
     * keeps its authored value and cascade slot.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private function resolvedAuthorPaintDeclarations(DOMElement $element, array $declarations): array
    {
        $inline = null;
        foreach ( $declarations as $property => $value ) {
            if ( ! preg_match('/^(?:color|background-color|border(?:-(?:top|right|bottom|left))?-color)$/', $property)
                || 1 !== preg_match('/^[a-z-]+\(.*var\(\s*--(?!wp--preset--)/is', trim($value))
            ) {
                continue;
            }
            $inline ??= SourceDeclarations::inline($element);
            if ( isset($inline[ $property ]) && CssValueInspector::withoutImportant($inline[ $property ]) === CssValueInspector::withoutImportant($value) ) {
                continue;
            }
            $resolved = $this->customProperties->resolve($value, $element);
            if ( ! str_contains($resolved, 'var(') && null !== CssColor::parse($resolved) ) {
                $declarations[ $property ] = $resolved;
            } elseif ( $this->customProperties->isProvenInvalid($value, $element) ) {
                unset($declarations[ $property ]);
            }
        }

        return $declarations;
    }

    /**
     * Background support emits inline declarations and `has-background`, which
     * changes the cascade for matched stylesheet rules. Keep author-owned paint
     * in the projected stylesheet; source inline declarations retain support
     * mapping because their cascade ownership is already inline.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private function classOwnedBackgroundPaintDeclarations(DOMElement $element, array $declarations): array
    {
        if ( $this->isSolitaryBackgroundColorDeclaration($declarations) ) {
            // A single, plain `background-color` with no accompanying image,
            // gradient, or positioning is exactly the shape `color` already
            // promotes to native text-color support: nothing about it depends
            // on the author's own selector to keep painting correctly. Baking
            // it inline the same way wins the cascade unconditionally instead
            // of depending on the projected author stylesheet out-ranking an
            // unlayered theme default (#1894, #1896) -- the defect behind a
            // solid authored button fill losing to `wp-element-button`.
            return $declarations;
        }

        $inline = SourceDeclarations::inline($element);
        foreach ( array(
            'background',
            'background-color',
            'background-image',
            'background-position',
            'background-size',
            'background-repeat',
            'background-attachment',
            'background-origin',
            'background-clip',
            'background-blend-mode',
        ) as $property ) {
            if ( ! isset($inline[ $property ]) ) {
                unset($declarations[ $property ]);
            }
        }

        return $declarations;
    }

    /**
     * Whether the captured declarations describe nothing more than a flat,
     * single-layer background color -- no shorthand, image, gradient, or
     * positioning that would need the author's own class to keep owning the
     * paint. Layered/positioned paint (the case {@see classOwnedBackgroundPaintDeclarations()}
     * exists for) still stays class-owned.
     *
     * @param array<string, string> $declarations
     */
    private function isSolitaryBackgroundColorDeclaration(array $declarations): bool
    {
        if ( ! isset($declarations['background-color']) || '' === trim((string) $declarations['background-color']) ) {
            return false;
        }
        foreach ( array(
            'background',
            'background-image',
            'background-position',
            'background-size',
            'background-repeat',
            'background-attachment',
            'background-origin',
            'background-clip',
            'background-blend-mode',
        ) as $property ) {
            if ( isset($declarations[ $property ]) && '' !== trim((string) $declarations[ $property ]) ) {
                return false;
            }
        }

        return true;
    }

    /** Longhands an ordinary `font` shorthand sets (and resets). */
    public const FONT_SHORTHAND_LONGHANDS = array( 'font-style', 'font-variant', 'font-weight', 'font-size', 'line-height', 'font-family' );

    /**
     * Whether an interaction-state rule (`:hover`, `:focus`, `:focus-visible`,
     * `:focus-within`, `:active`) whose resting selector matches the element
     * declares a property of the family.
     */
    public function hasStateStyleFamily(DOMElement $element, string $family): bool
    {
        return isset($this->session->sourceStyleResolutionState()->stateStyleFamilies($element, $this->computeStateStyleFamilies(...))[$family]);
    }

    /**
     * Whether an interaction-state rule matching the element gives the
     * property a value that a block's own setting would override. An
     * `!important` one still applies over the setting.
     */
    public function hasStateValueBlockSettingOverrides(DOMElement $element, string $property): bool
    {
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'state-families') as $rule ) {
            if ( isset($rule['declarations'][ $property ]) && ! CssValueInspector::isImportant((string) $rule['declarations'][ $property ]) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every family a `:checked` rule matching the element declares. Unlike a
     * hovered or focused look, a chosen one is on the page from the start.
     *
     * @return array<string, true>
     */
    public function checkedStyleFamilies(DOMElement $element): array
    {
        $families = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'state-families') as $rule ) {
            $families += $rule['checked'] ? $rule['families'] : array();
        }

        return $families;
    }

    /** {@see AuthorStyleAnalysis::movesInState()} */
    public function movesInState(string $selector): bool
    {
        return $this->session->authorStyleAnalysis()->movesInState($selector);
    }

    /** {@see AuthorStyleAnalysis::mayTakeOtherTextColor()} */
    public function mayTakeOtherTextColor(DOMElement $element, string $color): bool
    {
        return $this->session->authorStyleAnalysis()->mayTakeOtherTextColor($element, $color);
    }

    /**
     * Every family an interaction-state rule matching the element declares,
     * found once per element through the state rules' resting-selector index.
     *
     * @return array<string, true>
     */
    private function computeStateStyleFamilies(DOMElement $element): array
    {
        $families = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'state-families') as $rule ) {
            if ( array() !== array_diff_key($rule['families'], $families) ) {
                $families += $rule['families'];
            }
        }
        return $families;
    }

    /**
     * The value interaction-state rules for one state (`hover`) whose resting
     * selector matches the element give a property, by specificity and then
     * source order: null when none declares it, '' when the most specific
     * rules disagree and one carries `!important`, which order cannot settle.
     */
    public function stateDeclaredValue(DOMElement $element, string $state, string $property): ?string
    {
        $winner = null;
        $winnerSpecificity = null;
        foreach ( $this->session->sourceStyleResolutionState()->navigationStateRules() as $rule ) {
            if ( $state !== ($rule['state'] ?? null) || ! is_string($rule['declarations'][ $property ] ?? null) || ! $this->session->sourceStyleResolutionState()->matches($element, (string) ($rule['base_selector'] ?? '')) ) {
                continue;
            }
            $value = trim((string) $rule['declarations'][ $property ]);
            if ( 1 === preg_match('/!\s*important\s*$/i', $value) ) {
                return '';
            }
            $specificity = $this->cascade->specificity((string) ($rule['base_selector'] ?? ''));
            if ( null === $winnerSpecificity || ($specificity <=> $winnerSpecificity) >= 0 ) {
                $winner = $value;
                $winnerSpecificity = $specificity;
            }
        }

        return $winner;
    }

    /** @param array<string, string> $declarations */
    public function inheritedTextCarrier(array $declarations): string
    {
        if (array() === $declarations) return '';
        // Shorthands and longhands must retain their resolved cascade order.
        $body = '';
        foreach ($declarations as $name => $value) {
            $body .= $name . ':' . CssValueInspector::withoutImportant($value) . '!important;';
        }
        $className = $this->session->layoutGeometryState()->allocateCarrier('inherited-text:' . $body);
        $this->session->layoutGeometryState()->registerRule($className, '.' . $className . '{' . $body . '}');
        return $className;
    }

    /**
     * `core/embed`'s save() is a rigid, two-level `<figure><div
     * class="wp-block-embed__wrapper">` shape with no attribute path onto
     * that inner wrapper div at all — `customClassName` only ever reaches
     * the outer `<figure>`. An authored ABSOLUTE height therefore can't be
     * carried the way {@see inlineGeometryClassName()} carries other exact
     * dimensions (which puts the generated class directly on the box that
     * needs the declaration): the box that needs `height` here is the
     * wrapper, not the figure the transform is allowed to add a class to.
     *
     * This registers a descendant-selector rule instead — `.<carrier>
     * .wp-block-embed__wrapper{height:<value>}` — in the same generated
     * stylesheet {@see inlineGeometryClassName()} feeds, keyed off a carrier
     * class landing on the figure. Paired with core's own
     * `wp-has-aspect-ratio` (`.wp-has-aspect-ratio iframe{position:absolute;
     * inset:0;width:100%;height:100%}`), the wrapper's own fixed height —
     * not a proportional `wp-embed-aspect-*` padding-top — becomes the box
     * the eventual oEmbed-injected iframe stretches to fill.
     */
    public function embedWrapperHeightClassName(DOMElement $iframe, string $heightValue): string
    {
        $signature = $this->geometryStructuralPath($iframe) . "\nembed-wrapper-height\n" . $heightValue;
        $className = $this->session->layoutGeometryState()->allocateCarrier($signature);
        $this->session->layoutGeometryState()->registerRule(
            $className,
            '.' . $className . ' .wp-block-embed__wrapper{height:' . $heightValue . '!important}'
        );

        return $className;
    }

    /**
     * An absolutely positioned box whose extent is its containing block's:
     * all four insets pinned to zero, or a full width and height from a
     * pinned top-left corner.
     */
    public function positionedLayerCoversContainingBlock(DOMElement $element): bool
    {
        return CssValueInspector::coversContainingBlock($this->structuralPresentationDeclarations($element));
    }

    /**
     * A source document root commonly inherits `height:100%` through html and
     * body. Block content gains WordPress-owned ancestors, which makes that
     * percentage indefinite and can collapse absolute page layers to a header.
     */
    private function viewportRootHeightClassName(DOMElement $element): string
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement
            || ( 'body' !== strtolower($parent->tagName) && ! SourceDom::isDocumentVariantRoot($parent) )
            || '' === SourceDom::safeAnchor(SourceDom::attr($element, 'id'))
        ) {
            return '';
        }

        $height = CssValueInspector::comparable((string) ($this->structuralPresentationDeclarations($element)['height'] ?? ''));
        if ( '100%' !== $height ) {
            return '';
        }

        $rule = 'height:100vh!important';
        $className = $this->session->layoutGeometryState()->allocateCarrier(
            'viewport-root-height' . "\n" . $this->geometryStructuralPath($element) . "\n" . $rule
        );
        $this->session->layoutGeometryState()->registerRule($className, '.' . $className . '{' . $rule . '}');
        return $className;
    }

    /**
     * The transformed tag's own default display. An inline `display` differing
     * from it is overriding the ELEMENT'S default, with no author rule involved.
     *
     * Unlisted tags fall back to `block` rather than to CSS's true `inline`
     * default: the population here is HTML5 sectioning and content elements, and
     * a `block` fallback keeps an unrecognized tag a no-op instead of minting a
     * carrier from a guess.
     */
    public function defaultTagDisplay(DOMElement $element): string
    {
        $defaults = array(
            'a' => 'inline', 'abbr' => 'inline', 'b' => 'inline', 'bdi' => 'inline', 'bdo' => 'inline',
            'br' => 'inline', 'cite' => 'inline', 'code' => 'inline', 'data' => 'inline', 'dfn' => 'inline',
            'em' => 'inline', 'i' => 'inline', 'img' => 'inline', 'kbd' => 'inline', 'label' => 'inline',
            'mark' => 'inline', 'picture' => 'inline', 'q' => 'inline', 's' => 'inline', 'samp' => 'inline',
            'small' => 'inline', 'span' => 'inline', 'strong' => 'inline', 'sub' => 'inline',
            'sup' => 'inline', 'svg' => 'inline', 'time' => 'inline', 'u' => 'inline', 'var' => 'inline',
            'wbr' => 'inline',
            'button' => 'inline-block', 'input' => 'inline-block', 'select' => 'inline-block',
            'textarea' => 'inline-block',
            'li' => 'list-item',
            'table' => 'table', 'caption' => 'table-caption', 'colgroup' => 'table-column-group',
            'col' => 'table-column', 'thead' => 'table-header-group', 'tbody' => 'table-row-group',
            'tfoot' => 'table-footer-group', 'tr' => 'table-row', 'td' => 'table-cell', 'th' => 'table-cell',
        );

        return $defaults[ strtolower($element->tagName) ] ?? 'block';
    }

    /**
     * Author-declared values for the given properties, from the matching rules
     * THE COLLECTED RULE SET RETAINS.
     *
     * KNOWN LIMITATION, load-bearing: `staticStyleRules` and
     * `conditionalStyleRules` are filtered through `safeVisualDeclarations()`
     * before they are stored, so only properties on that allowlist are
     * visible here. `position`, `inset`, `top`, `right`, `bottom`, `left`,
     * `z-index` and `direction` are on it; `overflow`, `overflow-x/y`,
     * `transform`, `transition`, `animation`, `opacity`, `visibility`,
     * `float`, `clear`, `align-self`, `justify-self`, `white-space` and `cursor`
     * are NOT. For those, an author declaration cannot register, the inline
     * override falls into the "no author rule declares it" branch, and it is
     * dropped unless it is on the narrow unmatched allowlist — while the
     * materialized author stylesheet still asserts the opposite value verbatim.
     * The conflict rescue is therefore property-dependent by construction, and
     * closing it means collecting an unfiltered rule set, which is a change to
     * every rule-collection path rather than to this one.
     *
     * Pseudo-state selectors are unsupported by the matcher and so never register
     * here: a `:hover` box-shadow does not make a resting-state inline
     * box-shadow redundant.
     *
     * @param array<int, string> $properties
     * @return array<string, array<int, string>>
     */
    public function authorDeclaredPropertyValues(DOMElement $element, array $properties): array
    {
        $cache = $this->session->sourceStyleResolutionState();
        sort($properties, SORT_STRING);
        $cacheKey = $this->session->presentationResolutionCache()->elementKey($element) . ':' . implode(',', $properties);
        if ( isset($cache->authorDeclaredPropertyValues[ $cacheKey ]) ) {
            return $cache->authorDeclaredPropertyValues[ $cacheKey ];
        }

        $wanted = array_fill_keys($properties, true);
        $declared = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule ) {
            foreach ( $rule['declarations'] as $property => $value ) {
                $property = strtolower((string) $property);
                if ( isset($wanted[ $property ]) ) {
                    $declared[ $property ][] = CssValueInspector::comparable((string) $value);
                }
                // The `background` shorthand resets every longhand it does not
                // set, `background-image` included, so a rule that declares it
                // is also the rule's stated `background-image` value even
                // though the parser never sees that literal property name.
                // Without this, an author rule painting an image through the
                // shorthand is invisible here, an inline `background-image`
                // override can never find the conflicting value it exists to
                // beat, and the override is wrongly dropped.
                if ( 'background' === $property && isset($wanted['background-image']) ) {
                    $declared['background-image'][] = CssValueInspector::comparable(
                        $this->backgroundShorthandImageValue((string) $value)
                    );
                }
            }
        }

        $cache->authorDeclaredPropertyValues[ $cacheKey ] = $declared;

        return $declared;
    }

    /**
     * Highest specificity among the matching author rules that declare any of
     * the given properties without `!important`, at any viewport.
     *
     * A source inline declaration outranks every such rule whatever its
     * specificity. A carrier that restates the inline value in a generated
     * stylesheet only keeps that priority when its selector is more specific
     * than each rule it competes with, because it cannot rely on rule order.
     *
     * @param list<string> $properties
     * @return array{int, int, int}
     */
    public function authorNormalDeclarationSpecificity(DOMElement $element, array $properties): array
    {
        return $this->authorDeclarationSpecificity($element, $properties, false);
    }

    /**
     * Whether an inline alignment, stored as core's two-class
     * `:root .has-text-align-*`, loses to an author rule it outranks in the source.
     */
    public function ownAlignmentLosesAsBlockAttribute(DOMElement $element, string $alignment): bool
    {
        $inline = SourceDeclarations::inline($element)['text-align'] ?? '';
        if ( '' === $alignment || $alignment !== CssValueInspector::comparable(CssValueInspector::withoutImportant($inline)) ) {
            return false;
        }
        $values = $this->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'text-align' ))['text-align'] ?? array();
        if ( array( $alignment ) === array_values(array_unique(array_map(static fn (string $value): string => CssValueInspector::comparable(CssValueInspector::withoutImportant($value)), $values))) ) {
            return false;
        }
        [$ids, $classes] = $this->authorNormalDeclarationSpecificity($element, array( 'text-align' ));

        return 0 < $ids || 1 < $classes;
    }

    /**
     * Highest specificity among the matching author rules that declare any of
     * the given properties with `!important`, at any viewport. A generated
     * `!important` override has to be more specific than each of them.
     *
     * @param list<string> $properties
     * @return array{int, int, int}
     */
    public function authorImportantDeclarationSpecificity(DOMElement $element, array $properties): array
    {
        return $this->authorDeclarationSpecificity($element, $properties, true);
    }

    /**
     * @param list<string> $properties
     * @return array{int, int, int}
     */
    private function authorDeclarationSpecificity(DOMElement $element, array $properties, bool $important): array
    {
        $wanted = array_fill_keys(array_map('strtolower', $properties), true);
        // An inline shorthand also has to beat a rule for one of its longhands.
        if ( isset($wanted['list-style']) ) {
            $wanted += array_fill_keys(self::LIST_STYLE_LONGHANDS, true);
        }
        $highest = array( 0, 0, 0 );
        // Cascade-only properties (`transform`, `visibility`, ...) live beside
        // the classified declarations: on a conditional rule itself, and in
        // the cascaded-value stream for a resting rule.
        $rules = array_merge($this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional'), $this->session->sourceStyleResolutionState()->matchingRules($element, 'cascaded-values'));
        foreach ( $rules as $rule ) {
            foreach ( ( $rule['declarations'] ?? array() ) + ( $rule['cascadedDeclarations'] ?? array() ) as $property => $value ) {
                $property = strtolower((string) $property);
                // A shorthand competes with every longhand it sets or resets,
                // even when the author never spells out that longhand.
                $longhands = SourceDeclarations::WHITE_SPACE_SHORTHAND_LONGHANDS[$property] ?? self::BOX_SHORTHAND_LONGHANDS[$property]
                    ?? ('list-style' === $property ? self::LIST_STYLE_LONGHANDS : array());
                if ( (! isset($wanted[$property]) && ! array_intersect_key($wanted, array_fill_keys($longhands, true)))
                    || $important !== CssValueInspector::isImportant((string) $value) ) {
                    continue;
                }
                $specificity = $this->cascade->specificity((string) ( $rule['selector'] ?? '' ));
                if ( ($specificity <=> $highest) > 0 ) {
                    $highest = $specificity;
                }
                break;
            }
        }

        return $highest;
    }

    /**
     * The `background-image` longhand a `background` shorthand implies.
     * Mirrors `StyleAttributeMapper::backgroundColor()`'s treatment of the
     * shorthand's color token: a shorthand without an image function paints
     * the same "no image" state as an explicit `background-image: none`.
     */
    private function backgroundShorthandImageValue(string $shorthand): string
    {
        return preg_match('/\b(?:url\s*\(|[a-z-]*gradient\s*\()/i', $shorthand)
            ? trim($shorthand)
            : 'none';
    }

    /** Whether any author selector names this element type, at any place in it. */
    public function authorNamesType(string $tag): bool
    {
        return $this->session->authorStyleAnalysis()->namesType($tag);
    }

    public function geometryStructuralPath(DOMElement $element): string
    {
        $segments = array();
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            $index = 1;
            for ($sibling = $node->previousSibling; null !== $sibling; $sibling = $sibling->previousSibling) {
                if ($sibling instanceof DOMElement && strtolower($sibling->tagName) === strtolower($node->tagName)) {
                    ++$index;
                }
            }
            $segments[] = strtolower($node->tagName) . ':' . $index;
        }

        return implode('/', array_reverse($segments));
    }

    /**
     * @param array<string|int, string> $values
     * @return array<string, true>
     */
    private function customPropertiesReferencedByValues(array $values): array
    {
        $properties = array();
        foreach ($values as $value) {
            if (preg_match_all('/\bvar\(\s*(--[-_a-zA-Z0-9]+)/', $value, $matches)) {
                foreach ($matches[1] as $property) {
                    $properties[$property] = true;
                }
            }
        }

        return $properties;
    }

    public function mergePresentationClassNames(string ...$classNames): string
    {
        $classes = array();
        foreach ($classNames as $className) {
            foreach (SourceDom::tokens($className) as $class) {
                if ('' !== $class && ! in_array($class, $classes, true)) {
                    $classes[] = $class;
                }
            }
        }

        return implode(' ', $classes);
    }

    public function generatedGeometryCss(string $serializedBlocks): string
    {
        return $this->session->layoutGeometryState()->cssForSerializedBlocks($serializedBlocks);
    }

    /** A fixed inline height only clips converted descendants when overflow clips. */
    public function hasTopologyUnsafeFixedHeight(DOMElement $element): bool
    {
        $height = CssValueInspector::comparable((string) (SourceDeclarations::inline($element)['height'] ?? ''));
        $overflow = CssValueInspector::comparable((string) ($this->structuralPresentationDeclarations($element)['overflow'] ?? ''));

        return 1 === preg_match('/^[1-9][0-9]*(?:\.\d+)?px$/', $height)
            && in_array($overflow, array('hidden', 'clip'), true);
    }

    /**
     * @return array<string, string>
     */
    public function presentationDeclarations(DOMElement $element): array
    {
        $cache = $this->session->presentationResolutionCache();
        $cacheKey = $cache->elementKey($element);
        if ( isset($cache->declarations[$cacheKey]) ) {
            return $cache->declarations[$cacheKey];
        }

        $style = $this->mergedPresentationStyle($element);
        $declarations = $this->hiddenState()->stripFrozenHiddenState($element, SourceDeclarations::parse($style));
        // Elements below the high-value boundary skip declaration merging, so
        // an inline `all` reset can still reach here verbatim. It maps to no
        // block support and must not leak into layout/style resolution.
        if ( SourceDeclarations::isAllReset((string) ($declarations['all'] ?? '')) ) {
            unset($declarations['all']);
        }
        $cache->declarations[$cacheKey] = $this->typography()->withoutRedundantInheritedTypography($element, $declarations);

        return $cache->declarations[$cacheKey];
    }

    /**
     * Source identity and variable scope needed when a generated component root
     * replaces the matched source element. Root hooks remain attached to the
     * generated stage; presentation hooks used by the source control topology
     * are routed to the generated control host.
     *
     * @return array{className: string, stageClassName: string, controlClassName: string, attributes: array<string, string>, controlAttributes: array<string, string>, customProperties: array<string, string>}
     */
    public function sourceCustomPropertyScope(DOMElement $element, array $presentationTargets = array(), array $replacedSlides = array()): array
    {
        $classes = array();
        $controlClasses = array();
        $attributes = array();
        $controlAttributes = array();
        $properties = array();
        $customPropertyEntries = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule) {
            $declarations = array_merge($rule['declarations'] ?? array(), $rule['cascadedDeclarations'] ?? array());
            $customNames = array_filter(array_keys($declarations), static fn ($name): bool => str_starts_with((string) $name, '--'));
            if (array() === $customNames) {
                continue;
            }
            $selector = (string) ($rule['selector'] ?? '');
            foreach (SourceDom::boundedClassTokens(SourceDom::attr($element, 'class')) as $class) {
                if (1 === preg_match('/' . CssIdent::classSelectorRegex($class) . '(?![a-zA-Z0-9_-])/', $selector)) {
                    $classes[$class] = true;
                }
            }
            if (preg_match_all('/\[\s*((?:data|aria)-[a-zA-Z0-9_-]+)(?:\s*[~|^$*]?=)?/', $selector, $matches)) {
                foreach (array_unique($matches[1]) as $name) {
                    $value = SourceDom::attr($element, $name);
                    if ('' !== $value) {
                        $attributes[$name] = $value;
                    }
                }
            }
            foreach ($customNames as $name) {
                $properties[(string) $name] = true;
                $customPropertyEntries[(string) $name][] = array(
                    'value' => trim((string) ($declarations[$name] ?? '')),
                    'conditions' => array_values(array_map('trim', $rule['conditions'] ?? array())),
                );
            }
        }
        // A generated carousel owns the control nodes but their authored
        // presentation rules can be scoped through the source component's root
        // classes/attributes. Keep only root identity hooks named by selectors
        // that actually matched those emitted control/topology source nodes.
        // This does not restore runtime slide hooks such as `.slider .slide`.
        $rootClasses = SourceDom::boundedClassTokens(SourceDom::attr($element, 'class'));
        $runtimeOwnedRootClasses = array();
        $runtimeProperties = array_fill_keys(array('transform', 'translate', 'rotate', 'scale', 'animation', 'animation-name', 'animation-play-state', 'opacity', 'visibility'), true);
        $authorRules = $this->session->authorStyleAnalysis()->styleRules();
        foreach ($authorRules as $authorRule) {
            $declarations = ArrayField::array($authorRule, 'declarations');
            if (array() === $declarations) {
                continue;
            }
            $customNames = array_filter(array_keys($declarations), static fn ($name): bool => str_starts_with((string) $name, '--'));
            $conditions = array_values(array_map('trim', ArrayField::array($authorRule, 'conditions')));
            foreach (ArrayField::array($authorRule, 'selectors') as $authorSelector) {
                $selector = trim((string) ($authorSelector['selector'] ?? ''));
                if ('' === $selector) {
                    continue;
                }
                if ($this->session->sourceStyleResolutionState()->matches($element, $selector)) {
                    if (preg_match_all('/\[\s*((?:data|aria)-[a-zA-Z0-9_-]+)(?:\s*[~|^$*]?=)?/', $selector, $identityMatches)) {
                        foreach (array_unique($identityMatches[1]) as $name) {
                            $value = SourceDom::attr($element, $name);
                            if ('' !== $value && strlen($value) <= 512 && ! preg_match('/(?:controller|current-context|current-styles|animation-state|controllers-bound)/i', $name)) {
                                $attributes[$name] = $value;
                            }
                        }
                    }
                }
                if (array() !== $customNames && $this->session->sourceStyleResolutionState()->matches($element, $selector)) {
                    foreach ($rootClasses as $class) {
                        if (1 === preg_match('/' . CssIdent::classSelectorRegex($class) . '(?![a-zA-Z0-9_-])/', $selector)) {
                            $classes[$class] = true;
                        }
                    }
                    if (preg_match_all('/\[\s*((?:data|aria)-[a-zA-Z0-9_-]+)(?:\s*[~|^$*]?=)?/', $selector, $matches)) {
                        foreach (array_unique($matches[1]) as $name) {
                            $value = SourceDom::attr($element, $name);
                            if ('' !== $value && strlen($value) <= 512 && ! preg_match('/(?:controller|current-context|current-styles|animation-state|controllers-bound)/i', $name)) {
                                $attributes[$name] = $value;
                            }
                        }
                    }
                    foreach ($customNames as $name) {
                        $properties[(string) $name] = true;
                        $customPropertyEntries[(string) $name][] = array(
                            'value' => trim((string) ($declarations[$name] ?? '')),
                            'conditions' => $conditions,
                        );
                    }
                }
                foreach ($presentationTargets as $target) {
                    if (!$target instanceof DOMElement || !$this->session->sourceStyleResolutionState()->matches($target, $selector)) {
                        continue;
                    }
                    foreach ($rootClasses as $class) {
                        if (1 === preg_match('/' . CssIdent::classSelectorRegex($class) . '(?![a-zA-Z0-9_-])/', $selector)) {
                            $controlClasses[$class] = true;
                        }
                    }
                    if (preg_match_all('/\[\s*((?:data|aria)-[a-zA-Z0-9_-]+)(?:\s*[~|^$*]?=)?/', $selector, $matches)) {
                        foreach (array_unique($matches[1]) as $name) {
                            $value = SourceDom::attr($element, $name);
                            if ('' !== $value && strlen($value) <= 512 && ! preg_match('/(?:controller|current-context|current-styles|animation-state|controllers-bound)/i', $name)) {
                                $controlAttributes[$name] = $value;
                                $attributes[$name] = $value;
                            }
                        }
                    }
                }
                foreach ($replacedSlides as $slide) {
                    if (!$slide instanceof DOMElement || !$this->session->sourceStyleResolutionState()->matches($slide, $selector)
                        || ! $this->hasSourceSlideRuntimeState($declarations, $runtimeProperties)
                    ) {
                        continue;
                    }
                    foreach ($rootClasses as $class) {
                        if (1 === preg_match('/' . CssIdent::classSelectorRegex($class) . '(?![a-zA-Z0-9_-])/', $selector)) {
                            $runtimeOwnedRootClasses[$class] = true;
                        }
                    }
                }
            }
        }
        foreach ($presentationTargets as $target) {
            if (!$target instanceof DOMElement || $target === $element) {
                continue;
            }
            foreach ($this->session->sourceStyleResolutionState()->matchingRules($target, 'static-conditional') as $rule) {
                $selector = (string) ($rule['selector'] ?? '');
                foreach ($rootClasses as $class) {
                    if (1 === preg_match('/' . CssIdent::classSelectorRegex($class) . '(?![a-zA-Z0-9_-])/', $selector)) {
                        $controlClasses[$class] = true;
                    }
                }
                if (preg_match_all('/\[\s*((?:data|aria)-[a-zA-Z0-9_-]+)(?:\s*[~|^$*]?=)?/', $selector, $matches)) {
                    foreach (array_unique($matches[1]) as $name) {
                        $value = SourceDom::attr($element, $name);
                        if ('' !== $value && strlen($value) <= 512 && ! preg_match('/(?:controller|current-context|current-styles|animation-state|controllers-bound)/i', $name)) {
                            $controlAttributes[$name] = $value;
                            $attributes[$name] = $value;
                        }
                    }
                }
            }
        }
        $replacementClasses = SourceDom::boundedClassTokens(SourceDom::attr($element, 'class'));
        foreach ($replacedSlides as $slide) {
            if (!$slide instanceof DOMElement) {
                continue;
            }
            $slideClasses = SourceDom::boundedClassTokens(SourceDom::attr($slide, 'class'));
            foreach ($this->session->sourceStyleResolutionState()->matchingRules($slide, 'cascaded-values') as $rule) {
                $selector = (string) ($rule['selector'] ?? '');
                $declarations = array_merge($rule['declarations'] ?? array(), $rule['cascadedDeclarations'] ?? array());
                if (! $this->hasSourceSlideRuntimeState($declarations, $runtimeProperties)) {
                    continue;
                }
                foreach ($replacementClasses as $class) {
                    $namesRootClass = 1 === preg_match('/' . CssIdent::classSelectorRegex($class) . '(?![a-zA-Z0-9_-])/', $selector);
                    $namesSlide = false;
                    foreach ($slideClasses as $slideClass) {
                        $namesSlide = $namesSlide || 1 === preg_match('/' . CssIdent::classSelectorRegex($slideClass) . '(?![a-zA-Z0-9_-])/', $selector);
                    }
                    if ($namesRootClass && $namesSlide) {
                        $runtimeOwnedRootClasses[$class] = true;
                    }
                }
            }
        }
        $presentationClasses = array_values(array_filter(
            array_unique(array_merge(array_keys($classes), SourceDom::boundedClassTokens($this->presentationClassName(SourceDom::attr($element, 'class'))))),
            static fn (string $class): bool => !isset($runtimeOwnedRootClasses[$class]) && isset($classes[$class])
        ));
        // The component's presentation classes and source marker also scope
        // authored control CSS. Rebind them to the generated control host rather
        // than the slide stage, so source runtime selectors cannot retarget slides.
        foreach (SourceDom::boundedClassTokens($this->presentationClassName(SourceDom::attr($element, 'class'))) as $class) {
            $controlClasses[$class] = true;
        }
        foreach ($this->sourceAttributeSelectorMarkers($element) as $marker) {
            $controlClasses[$marker] = true;
        }
        $controlAttributes += $attributes;
        // Stylesheet declarations keep their own selector and media-condition
        // ownership when the emitted root carries the matched class/attribute
        // identity above. Serializing a cascade winner inline would freeze a
        // reference-viewport value and defeat source media rules. Only direct
        // inline custom properties are restated on the replacement root.
        $available = array_filter(
            SourceDeclarations::inline($element),
            static fn (string $name): bool => str_starts_with($name, '--'),
            ARRAY_FILTER_USE_KEY
        );
        foreach ($customPropertyEntries as $name => $entries) {
            $unique = array();
            foreach ($entries as $entry) {
                $unique[serialize($entry)] = $entry;
            }
            $customPropertyEntries[$name] = array_values($unique);
        }
        $scopedDeclarations = array();
        foreach ($customPropertyEntries as $name => $entries) {
            if (isset($available[$name])) {
                continue;
            }
            foreach ($entries as $entry) {
                $value = $entry['value'];
                if ('' === $value || preg_match('/[;{}<>]/', $value)) {
                    continue;
                }
                $conditions = $entry['conditions'];
                $scopeKey = serialize($conditions);
                $scopedDeclarations[$scopeKey]['conditions'] = $conditions;
                // Replaying every source condition preserves viewport ownership;
                // the last value for a variable under one condition wins in
                // source order without pinning the base/reference viewport.
                $scopedDeclarations[$scopeKey]['declarations'][$name] = $value;
            }
        }
        // The replacement root needs a per-instance binding: source class or
        // data hooks may be shared by otherwise independent components.
        // Keep source IDs as identity too, since author selectors may depend on
        // them, but never use a source-specific attribute as the restatement key.
        // The node path keeps instances in one document apart; the declarations
        // are all the scope binds. Hashing the element's markup instead would
        // fold descendant content (product photos, copy) into an otherwise
        // shared template's identity.
        ksort($scopedDeclarations, SORT_STRING);
        $scopeToken = substr(hash('sha256', (string) ($element->getNodePath() ?? '') . "\n" . serialize(array_values($scopedDeclarations))), 0, 16);
        $scopeAttribute = 'data-be-source-scope';
        $scopeValue = 'scope-' . $scopeToken;
        $attributes[$scopeAttribute] = $scopeValue;
        $sourceScopeSelector = '[' . $scopeAttribute . '="' . $scopeValue . '"]';
        $sourceId = SourceDom::attr($element, 'id');
        if ('' !== $sourceId) {
            $attributes['id'] = $sourceId;
        }
        $serializationMarker = $scopeValue;
        foreach ($scopedDeclarations as $scope) {
            $declarations = $scope['declarations'];
            ksort($declarations, SORT_STRING);
            $this->session->generatedSupportStylesheetState()->registerSourceCustomPropertyScope(
                $serializationMarker,
                $sourceScopeSelector,
                $scope['conditions'],
                $declarations
            );
        }
        $customProperties = array();
        // Inline-only variables are just as authored as stylesheet variables.
        // Controls commonly consume these through var() without any stylesheet
        // declaration of the property itself.
        foreach ($available as $name => $value) {
            if ('' !== $value && !preg_match('/[;{}<>]/', $value)) {
                $customProperties[$name] = $value;
            }
        }
        ksort($customProperties, SORT_STRING);

        return array(
            'className' => implode(' ', $presentationClasses),
            'stageClassName' => $this->safeStageClassName($element, $replacedSlides),
            'controlClassName' => implode(' ', array_keys($controlClasses)),
            'attributes' => $attributes,
            'controlAttributes' => $controlAttributes,
            'customProperties' => $customProperties,
        );
    }

    /**
     * Whether any of `$properties` resolves to a non-zero structural
     * declaration. Reads the raw matched declarations rather than the
     * post-projection presentation set: box-model properties such as padding
     * are consumed into block-supports attributes and would otherwise be
     * invisible here.
     *
     * @param array<int, string> $properties
     */
    public function hasNonZeroStructuralDeclaration(DOMElement $element, array $properties): bool
    {
        $declarations = $this->structuralPresentationDeclarations($element);
        foreach ( $properties as $property ) {
            if ( isset($declarations[$property]) && CssValueInspector::isNonZero((string) $declarations[$property]) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve structural context even when the element is not itself a style
     * boundary. Child classification still needs parent flex/grid semantics.
     *
     * @return array<string, string>
     */
    public function structuralPresentationDeclarations(DOMElement $element): array
    {
        $cache = $this->session->sourceStyleResolutionState();
        $cacheKey = $this->session->presentationResolutionCache()->elementKey($element);
        if ( isset($cache->structuralDeclarations[$cacheKey]) ) {
            ++$this->analysisCache->sourceStructuralDeclarationHits;
            return $cache->structuralDeclarations[$cacheKey];
        }
        ++$this->analysisCache->sourceStructuralDeclarationBuilds;

        // Fold declarations weakest first in the shared cascade order
        // (importance, inline, layer, specificity of the matching selector
        // arm, source order), so `div.row{flex-direction:row}` keeps beating
        // a later `.row{flex-direction:column}` the way a browser resolves it.
        $entries = array();
        $order = 0;
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            $specificity = $rule['mediaTextSpecificity'] ?? $this->cascade->specificity((string) $rule['selector']);
            $ruleOrder = (int) ($rule['cascadeOrder'] ?? $order);
            foreach ( $rule['declarations'] as $property => $value ) {
                $entries[] = SourceCascade::entry((string) $property, (string) $value, false, $specificity, $ruleOrder, $rule['layerRank'] ?? null);
            }
            ++$order;
        }
        foreach ( SourceDeclarations::inline($element) as $property => $value ) {
            $entries[] = SourceCascade::entry((string) $property, (string) $value, true, array( 0, 0, 0 ), PHP_INT_MAX, null);
        }
        // Stable: equal facts (one rule's declarations) keep declaration order.
        $entries = self::inCascadeWinOrder($entries);

        $declarations = array();
        foreach ( $entries as $entry ) {
            $declarations = SourceDeclarations::merge($declarations, array( $entry['property'] => $entry['value'] ));
        }

        return $cache->structuralDeclarations[$cacheKey] = $declarations;
    }

    /**
     * Cascade entries weakest first, as a stable sort by
     * {@see CssCascade::wins()} orders them. Each entry's win order is
     * compared as one precomputed key, (importance, inline, layer,
     * specificity, source order), instead of two wins() calls per comparison.
     *
     * @param list<array{important: bool, inline: bool, specificity: array<int, int>, order: int, layer: int|null}> $entries
     * @return list<array{important: bool, inline: bool, specificity: array<int, int>, order: int, layer: int|null}>
     */
    private static function inCascadeWinOrder(array $entries): array
    {
        $keys = array();
        foreach ( $entries as $index => $entry ) {
            $important = (bool) $entry['important'];
            $layer = $entry['layer'] ?? null;
            // Unlayered declarations beat layered ones, later layers earlier
            // ones; importance reverses both.
            $layerKey = null === $layer ? ($important ? -INF : INF) : ($important ? -$layer : $layer);
            $specificity = $entry['specificity'];
            $keys[$index] = array( (int) $important, (int) (bool) ($entry['inline'] ?? false), $layerKey, $specificity[0] ?? 0, $specificity[1] ?? 0, $specificity[2] ?? 0, $entry['order'] );
        }
        $positions = array_keys($entries);
        usort($positions, static fn (int $left, int $right): int => $keys[$left] <=> $keys[$right]);
        $sorted = array();
        foreach ( $positions as $position ) {
            $sorted[] = $entries[$position];
        }
        return $sorted;
    }

    /**
     * Detached `html` stand-ins for body-rooted analysis documents. Retained so
     * the element-keyed resolution caches never see a recycled wrapper.
     *
     * @var \WeakMap<\DOMDocument, DOMElement>|null
     */
    private ?\WeakMap $detachedDocumentRoots = null;

    /** The source's `html` element, or its stand-in when analysis parsed only the body. */
    public function documentRoot(DOMElement $context): ?DOMElement
    {
        $document = $context->ownerDocument;
        if (null === $document) return null;
        $root = $document->documentElement;
        return $root instanceof DOMElement && 'html' === strtolower($root->tagName) ? $root : $this->analysisDocumentRoot($document);
    }

    private function analysisDocumentRoot(\DOMDocument $document): DOMElement
    {
        $this->detachedDocumentRoots ??= new \WeakMap();
        if (!isset($this->detachedDocumentRoots[$document])) {
            // Give the stand-in its own document so :root has its normal DOM
            // meaning without reparenting or mutating the body-only source.
            $standIn = new \DOMDocument();
            $root = $standIn->createElement('html');
            $standIn->appendChild($root);
            $this->detachedDocumentRoots[$document] = $root;
        }
        return $this->detachedDocumentRoots[$document];
    }

    /**
     * Source-owned static box geometry for replacement wrappers, with matched
     * unconditional author declarations included even when a parent runtime
     * class cannot remain on the generated stage.
     *
     * @return array<string, string>
     */
    public function sourceGeometryPresentationDeclarations(DOMElement $element): array
    {
        return $this->mergeUnownedStaticGeometryDeclarations($element, $this->structuralPresentationDeclarations($element));
    }

    /**
     * Resolves matching author rules even when the element is below the native
     * presentation boundary. Media materializers use this only to decide whether
     * source CSS, rather than an intrinsic asset attribute, owns its media box.
     *
     * @return array<string, string>
     */
    public function authorStructuralDeclarations(DOMElement $element): array
    {
        $authorStyles = $this->session->authorStyleAnalysis();
        $selectorCache = $authorStyles->selectorMatchCache();
        // Kept exactly as long as the matches it merges.
        if ( $selectorCache !== $this->authorStructuralMatches || $selectorCache->revision() !== $this->authorStructuralRevision ) {
            $this->authorStructuralMatches = $selectorCache;
            $this->authorStructuralRevision = $selectorCache->revision();
            $this->authorStructuralRules = array();
        }
        $key = $selectorCache->elementKey($element);
        if ( ! isset($this->authorStructuralRules[$key]) ) {
            $declarations = array();
            foreach ( $selectorCache->styleRuleCandidates($element, 'author-structural', $authorStyles->styleRuleMatchIndex()) as $rule ) {
                if ( $selectorCache->matches($element, (string) ($rule['selector'] ?? ''), $rule['parsed'] ?? array(), true)['matches'] ) {
                    $declarations = SourceDeclarations::merge($declarations, $rule['declarations'] ?? array());
                }
            }
            $this->authorStructuralRules[$key] = $declarations;
        }

        return SourceDeclarations::merge($this->authorStructuralRules[$key], SourceDeclarations::inline($element));
    }

    /**
     * Whether an author animation moves this element's text across the edge
     * of an overflow clip: an element at or above it runs an animation, and an
     * ancestor of that moving content clips its overflow (a scrolling
     * marquee or ticker). The clip edge then passes through the text as it
     * moves, and the browser leaves each text run that falls wholly outside
     * it unpainted on its own, so the source's run boundaries are part of
     * what the visitor sees at any moment.
     */
    public function movesTextAcrossClip(DOMElement $element): bool
    {
        $moving = false;
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $declared = $this->conditionalStyle()->authorDeclaredValuesAtAnyViewport($node, array( 'animation', 'animation-name', 'overflow', 'overflow-x', 'overflow-y' ));
            if ( $moving ) {
                foreach ( array( 'overflow', 'overflow-x', 'overflow-y' ) as $property ) {
                    foreach ( $declared[$property] ?? array() as $value ) {
                        if ( 1 === preg_match('/(?<![\w-])(?:hidden|clip)(?![\w-])/i', $value) ) {
                            return true;
                        }
                    }
                }
            }
            foreach ( array( 'animation', 'animation-name' ) as $property ) {
                foreach ( $declared[$property] ?? array() as $value ) {
                    $value = strtolower(trim(preg_replace('/!\s*important\s*$/i', '', $value) ?? $value));
                    if ( ! in_array($value, array( '', 'none', 'initial', 'inherit', 'unset', 'revert', 'revert-layer' ), true) ) {
                        $moving = true;
                    }
                }
            }
        }

        return false;
    }

    private const LIST_STYLE_LONGHANDS = array('list-style-type', 'list-style-position', 'list-style-image');

    /**
     * Shorthand reset families projected by this resolver. Pending font and
     * logical box substitutions still reset longhands before value resolution.
     * Include intermediate shorthands as well as terminal longhands so border
     * resets compete at every level without parsing or expanding CSS values.
     */
    public const BOX_SHORTHAND_LONGHANDS = array(
        'font' => self::FONT_SHORTHAND_LONGHANDS,
        'margin-block' => array('margin-top', 'margin-bottom'),
        'margin-inline' => array('margin-left', 'margin-right'),
        'padding-block' => array('padding-top', 'padding-bottom'),
        'padding-inline' => array('padding-left', 'padding-right'),
        'background' => array('background-color', 'background-image', 'background-position', 'background-size',
            'background-repeat', 'background-attachment', 'background-origin', 'background-clip'),
        'padding' => array('padding-top', 'padding-right', 'padding-bottom', 'padding-left'),
        'margin' => array('margin-top', 'margin-right', 'margin-bottom', 'margin-left'),
        'inset' => array('top', 'right', 'bottom', 'left'),
        'border' => array('border-top', 'border-right', 'border-bottom', 'border-left', 'border-width', 'border-style', 'border-color',
            'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
            'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
            'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color'),
        'border-top' => array('border-top-width', 'border-top-style', 'border-top-color'),
        'border-right' => array('border-right-width', 'border-right-style', 'border-right-color'),
        'border-bottom' => array('border-bottom-width', 'border-bottom-style', 'border-bottom-color'),
        'border-left' => array('border-left-width', 'border-left-style', 'border-left-color'),
        'border-width' => array('border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width'),
        'border-style' => array('border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style'),
        'border-color' => array('border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color'),
        'border-radius' => array('border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius'),
    );

    /**
     * Whether an existing cascade entry beats an incoming declaration:
     * using the shared importance, inline, layer, specificity and order ranking.
     *
     * @param array{important: bool, inline: bool, specificity: array<int, int>, sequence: int, layer: int|null} $current
     * @param array{important: bool, inline: bool, specificity: array<int, int>, sequence: int, layer: int|null} $incoming
     */
    public static function mediaTextCascadeEntryOutranks(array $current, array $incoming): bool
    {
        // The incoming declaration wins exact ties. Keep the box-family reset
        // handling above, but do not give it a separate, layer-blind cascade.
        return ! CssCascade::wins(
            $incoming + array('order' => $incoming['sequence']),
            $current + array('order' => $current['sequence'])
        );
    }

    /**
     * The editor-anchor class re-expressing the source id. A copy whose id was
     * renamed for a document variant carries it whatever its tag: author `#id`
     * selectors are projected as `:is(#id,.blocks-engine-editor-anchor-id)`
     * ({@see ScopedAnchorSelectorProjection}), and the class is the only hook
     * left on that copy (e.g. a layout-table cell lowered to a column).
     */
    private function editorAnchorClassName(DOMElement $element, bool $renamedForVariant = false): string
    {
        $anchor = SourceDom::safeAnchor(SourceDom::attr($element, 'id'));
        if ( '' === $anchor ) {
            return '';
        }
        // Author #id rules for an id shared across document variants are
        // projected as :is(#id,.anchor-class), so every copy needs the class:
        // the editor wrapper's id is block-<clientId>, not the source id.
        // An attribute-ancestry rule that binds its subject by this id is
        // restated on the class in the editor sheet as well.
        if ( ! $renamedForVariant && ! in_array(strtolower($element->tagName), array('article', 'aside', 'div', 'footer', 'header', 'main', 'section'), true)
            && ! $this->session->authorSelectorProjectionState()->isBoundByOwnId($element->getNodePath() ?? '') ) {
            $this->scopedAnchorIdentities ??= ScopedAnchorSelectorProjection::identities($this->session->authorStyleAnalysis());
            if ( ! isset($this->scopedAnchorIdentities[ $anchor ]) ) {
                return '';
            }
        }
        return EngineMarker::editorAnchorClass($anchor);
    }

    public function fragmentAnchor(DOMElement $element): string
    {
        $id = SourceDom::namedFragmentTargetId($element);
        return '' === $id ? '' : $id . $this->documentVariantIdDisambiguationSuffix($element, $id);
    }

    /**
     * The suffix that disambiguates `$id` on `$element` from another
     * responsive document variant's copy of the same id, or '' when no
     * other variant actually declares it. Captured desktop/mobile document
     * pairs commonly reuse ids on genuinely distinct elements that happen to
     * sit in only one variant (e.g. a mobile-only component root); those
     * stay exactly as authored, so only an id proven to recur under a
     * different {@see SourceDom::documentVariantRoot()} is disambiguated.
     */
    private function documentVariantIdDisambiguationSuffix(DOMElement $element, string $id): string
    {
        $suffix = SourceDom::documentVariantIdSuffix($element);
        if ( '' === $suffix ) {
            return '';
        }
        $ownRoot = SourceDom::documentVariantRoot($element);
        foreach ( $this->session->authorStyleAnalysis()->sourceElementsById($id) as $candidate ) {
            if ( ! $element->isSameNode($candidate) ) {
                $candidateRoot = SourceDom::documentVariantRoot($candidate);
                if ( ! ( $candidateRoot instanceof DOMElement && $ownRoot instanceof DOMElement && $candidateRoot->isSameNode($ownRoot) ) ) {
                    return $suffix;
                }
            }
        }
        return '';
    }

    public function mergedPresentationStyle(DOMElement $element): string
    {
        $cache = $this->session->presentationResolutionCache();
        $cacheKey = $cache->elementKey($element);
        if ( isset($cache->mergedStyles[$cacheKey]) ) {
            return $cache->mergedStyles[$cacheKey];
        }

        $inlineStyle = SourceDom::attr($element, 'style');
        if ( array() === SourceCascade::presentationalHints($element) && (array() === $this->session->sourceStyleResolutionState()->staticRules() || (! $this->isHighValueStyledElement($element) && ! $this->hasGenericRecognitionDemand($element))) ) {
            $cache->mergedStyles[$cacheKey] = $inlineStyle;
            return $inlineStyle;
        }

        // Recognition can decide whether to read stylesheet presentation, but
        // anything projected from it must use the authored cascade winner.
        $cache->mergedStyles[$cacheKey] = $this->specificityResolvedPresentationStyle($element);

        return $cache->mergedStyles[$cacheKey];
    }

    /**
     * Resolve the authored resting cascade for recognition and presentation.
     * A later low-specificity rule cannot replace an earlier, stronger rule
     * when its declarations become rendered block attributes.
     *
     * @param ?callable(string): bool $excludeSelector Rules whose selector it accepts do not apply.
     * @param bool $inline Whether the element's own style attribute applies.
     */
    public function specificityResolvedPresentationStyle(DOMElement $element, ?callable $excludeSelector = null, bool $inline = true): string
    {
        return $this->resolvedCascadeStyle($element, 'static', self::DESKTOP_REFERENCE_WIDTH, $excludeSelector, $inline);
    }
    /**
     * The longhands of `$declarations`, authored under `$selector`, that
     * another matching author rule beats on `$element` in the resting desktop
     * cascade: it is more specific at the same importance, or important
     * against a normal declaration. A restatement of the weaker rule must not
     * gain the weight to override that winner.
     *
     * @return array<string, true>
     */
    public function outrankedAuthorLonghands(DOMElement $element, string $selector, string $declarations): array
    {
        $wanted = array();
        foreach ( CssRuleAnalyzer::declarationList($declarations) as [ 'name' => $name, 'value' => $value ] ) {
            $important = CssValueInspector::isImportant($value);
            foreach ( array_keys(SourceDeclarations::parse($name . ':' . CssValueInspector::withoutImportant($value))) as $longhand ) {
                $wanted[strtolower((string) $longhand)] = $important;
            }
        }
        $specificity = $this->cascade->specificity($selector);
        $outranked = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            if ( ! empty($rule['conditions']) && ! $this->cascade->conditionsApplyAtViewport($rule['conditions'], self::DESKTOP_REFERENCE_WIDTH) ) {
                continue;
            }
            $stronger = $this->cascade->specificity((string) $rule['selector']) > $specificity;
            foreach ( $rule['declarations'] as $property => $value ) {
                $important = CssValueInspector::isImportant((string) $value);
                foreach ( array_keys(SourceDeclarations::parse($property . ':' . CssValueInspector::withoutImportant((string) $value))) as $longhand ) {
                    $longhand = strtolower((string) $longhand);
                    if ( isset($wanted[$longhand]) && ( $important ? ( ! $wanted[$longhand] || $stronger ) : ( ! $wanted[$longhand] && $stronger ) ) ) {
                        $outranked[$longhand] = true;
                    }
                }
            }
        }
        return $outranked;
    }

    /**
     * Carry the image positions Core's focal point cannot hold onto Core's
     * image, not the emptied background wrapper: an offset by length, and the
     * positions media rules own.
     */
    public function responsiveCoverPositionClassName(DOMElement $element): string
    {
        $resolver = new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CoverStyleResolver();
        $style = $this->coverPresentationStyle($element);
        $base = $resolver->objectPositionFromStyle($style);
        $sequence = $this->conditionalStyle()->declarationSequence($element, 'background-position');
        $inlinePosition = SourceDeclarations::inline($element)['background-position'] ?? null;
        $fact = self::stylesheetCascadeFact(...);
        $baseEntry = null;
        foreach ($sequence as $entry) {
            if (array() === $entry['queries'] && (null === $baseEntry || CssCascade::wins($fact($entry), $fact($baseEntry)))) {
                $baseEntry = $entry;
            }
        }
        $conditional = array();
        foreach ($sequence as $entry) {
            if (array() === $entry['queries'] || (null !== $baseEntry && !CssCascade::wins($fact($entry), $fact($baseEntry)))) continue;
            if (null !== $inlinePosition && (CssValueInspector::isImportant($inlinePosition) || !$entry['important'])) continue;
            $key = serialize($entry['queries']);
            if (!isset($conditional[$key]) || CssCascade::wins($fact($entry), $fact($conditional[$key]))) $conditional[$key] = $entry;
        }
        usort($conditional, static fn (array $a, array $b): int => CssCascade::wins($fact($a), $fact($b)) ? (CssCascade::wins($fact($b), $fact($a)) ? 0 : 1) : -1);
        $rules = array();
        // Core saves no inline position without a focal point, so an editor's
        // focal point still wins over this rule.
        if ('' !== $base && '50% 50%' !== $base && null === $resolver->focalPointFromStyle($style)) {
            $rules[] = '.%s>.wp-block-cover__image-background{object-position:' . $base . '}';
            // An offset by length can move the image off part of the box,
            // where the source painted its background colour.
            $color = $resolver->backgroundColorFromStyle($style);
            if ('' !== $color) $rules[] = '.%s{background-color:' . $color . '}';
        }
        foreach ($conditional as $entry) {
            $position = $resolver->objectPositionFromStyle($style . ';background-position:' . $entry['value']);
            if ('' === $position || $position === $base) continue;
            // Core saves the base object-position inline, so the scoped override
            // must be important even when the source declaration is not.
            $rule = '.%s>.wp-block-cover__image-background{object-position:' . $position . '!important}';
            foreach (array_reverse($entry['queries']) as $query) $rule = $query . '{' . $rule . '}';
            $rules[] = $rule;
        }
        if (array() === $rules) return '';
        $className = 'blocks-engine-cover-position-' . substr(hash('sha256', serialize($rules)), 0, 12);
        $this->session->layoutGeometryState()->registerRule($className, str_replace('.%s', '.' . $className, implode("\n", $rules)));
        return $className;
    }

    /**
     * Promote only a viewport-invariant photo/overlay to editable cover media.
     * Other conditional presentation remains stylesheet-owned.
     */
    public function coverPresentationStyle(DOMElement $element): string
    {
        $style = $this->mergedPresentationStyle($element);
        $extractor = new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\BackgroundImageExtractor();
        if ( '' !== $extractor->urlFromStyle($style)
            || array() === $this->session->sourceStyleResolutionState()->conditionalRules()
        ) {
            return $style;
        }

        $base = SourceDeclarations::parse($style);
        foreach ( array( 'background', 'background-image' ) as $property ) {
            if ( isset($base[$property]) && 'none' !== CssValueInspector::comparable($base[$property]) ) {
                return $style;
            }
        }

        $signature = null;
        $widestImage = '';
        $widths = array_merge(array( 1.0 ), $this->conditionalStyle()->propertyViewportWidths($element, array( 'background', 'background-image', 'all' )));
        sort($widths, SORT_NUMERIC);
        foreach ( $widths as $width ) {
            $declarations = SourceDeclarations::parse($this->resolvedCascadeStyle($element, 'static-conditional', $width));
            $image = '';
            // The cascade replays shorthands and longhands in winning order.
            foreach ( $declarations as $property => $value ) {
                if ( 'background' === $property || 'background-image' === $property ) {
                    $image = $value;
                }
            }
            $url = $extractor->urlFromStyle('background-image:' . $image);
            if ( '' === $url || 1 !== preg_match_all('/\burl\(\s*(?:(["\'])(.*?)\1|([^)]*))\s*\)/is', $image) ) {
                return $style;
            }
            // Only known size suffixes / resizing parameters establish rendition
            // identity; unrelated filenames must not become an editable photo.
            // Builders number renditions (`photo-2.webp`, `photo-6.jpg`) and
            // swap formats per density, so neither suffix nor extension counts.
            $identity = (string) preg_replace('/(?:[-_@](?:small|medium|large|\d+x\d+|\d{1,2}x?))?\.(?:jpe?g|png|webp|avif|gif)(?=[?#]|$)/i', '', $url);
            $identity = (string) preg_replace('/([?&])(?:w|h|width|height|rs)=[^&#]*/i', '$1', $identity);
            $identity = rtrim(str_replace('?&', '?', $identity), '?&');
            $overlay = preg_replace('/\burl\(\s*(?:(["\'])(.*?)\1|([^)]*))\s*\)/is', 'url()', $image);
            $current = array( $identity, $overlay );
            if ( null !== $signature && $signature !== $current ) {
                return $style;
            }
            $signature = $current;
            $widestImage = $image;
        }

        return $style . ';background-image:' . $widestImage;
    }

    /**
     * Resolve an element's authored resting cascade over one rule collection.
     *
     * The two callers above were the same thirty-five lines twice over, differing
     * only in which collection they read. What separates them is that choice, not
     * the resolution, so the resolution is written once and each caller is the
     * sentence that names its collection.
     *
     * Rules a media query conditions are skipped unless they apply at the
     * given viewport (the reference one by default). That test is a no-op for the static collection, whose
     * rules carry no conditions by construction, so it does not need to be a
     * parameter.
     *
     * @param ?callable(string): bool $excludeSelector Rules whose selector it accepts do not apply.
     */
    private function resolvedCascadeStyle(DOMElement $element, string $collection, float $viewportWidth = self::DESKTOP_REFERENCE_WIDTH, ?callable $excludeSelector = null, bool $inline = true): string
    {
        $state = $this->session->sourceStyleResolutionState();
        $style = $inline ? SourceDom::attr($element, 'style') : '';
        // The winners depend only on the matched rules, the viewport and the
        // inline style, so they are remembered with the matched rules. An
        // exclusion callback is opaque and always resolves afresh.
        $hints = SourceCascade::presentationalHints($element);
        if ( null !== $excludeSelector ) {
            $winners = $this->cascadeWinners($state->matchingRules($element, $collection), $viewportWidth, $excludeSelector, $style);
            return $this->stylesheetRuleAnalyzer()->cssDeclarationString(array_replace($hints, $winners));
        }

        return $state->derivedFromMatchingRules(
            $element,
            $collection,
            'cascade-style' . "\0" . $viewportWidth . "\0" . $style . "\0" . serialize($hints),
            fn (array $rules): array => array(
                'style' => $this->stylesheetRuleAnalyzer()->cssDeclarationString(array_replace($hints, $this->cascadeWinners($rules, $viewportWidth, null, $style))),
            )
        )['style'];
    }

    /**
     * Provenance of class observations, in the same shorthand/cascade order
     * as presentation values. Desktop rules fill missing resting families.
     *
     * @return array<string, string> `0` for a recipe, `!context` otherwise.
     */
    public function classRecipeOrigins(DOMElement $element): array
    {
        return $this->recipeOrigins($element, 'static') + $this->recipeOrigins($element, 'static-conditional');
    }

    /**
     * classRecipeOrigins() limited to the unconditional rules, which every
     * resolved element has already matched: a property only a conditional
     * rule sets has no origin here.
     *
     * @return array<string, string>
     */
    public function staticRecipeOrigins(DOMElement $element): array
    {
        return $this->recipeOrigins($element, 'static');
    }

    /**
     * Remembered with the matched rules, which with the inline style decide it.
     *
     * @return array<string, string>
     */
    private function recipeOrigins(DOMElement $element, string $collection): array
    {
        $inline = SourceDom::attr($element, 'style');
        return $this->session->sourceStyleResolutionState()->derivedFromMatchingRules(
            $element,
            $collection,
            'recipe-origins' . "\0" . $inline,
            fn (array $rules): array => $this->cascadeWinners($rules, self::DESKTOP_REFERENCE_WIDTH, null, $inline, true)
        );
    }

    /** Whether an unconditional rule that needs an ancestor or position sets the property on the element, even to the value its own recipe gives it. */
    public function contextRuleSets(DOMElement $element, string $property): bool
    {
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            if ( isset($rule['declarations'][$property]) && ! $this->isClassRecipeSelector((string) $rule['selector']) ) return true;
        }
        return false;
    }

    /** Whether an unconditional rule gated to one captured device's document sets the property on the element. */
    public function deviceSheetSets(DOMElement $element, string $property): bool
    {
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            $selector = (string) $rule['selector'];
            if ( isset($rule['declarations'][$property]) && EngineMarker::withoutDeviceDocumentGate($selector) !== $selector ) return true;
        }
        return false;
    }

    /**
     * The resting text colour an author class recipe on the element itself
     * paints (`.text-muted{color:…}`), resolved to a static value, or '' when
     * the colour is not a class's alone to hand to native colour support:
     * an inline source colour, a contextual or element selector (`.card
     * button`), a media-conditional rule or custom property, `!important`,
     * or a CSS-wide keyword. Those keep their stylesheet ownership, since an
     * inline block colour would freeze them at every width and context.
     */
    public function classRecipeTextColor(DOMElement $element): string
    {
        return $this->classRecipeValue($element, 'color');
    }

    /** The resting font stack a class recipe on the element itself sets, on the terms of {@see classRecipeTextColor()}. */
    public function classRecipeFontFamily(DOMElement $element): string
    {
        return $this->classRecipeValue($element, 'font-family', 'font', $this->typography()->restingFontShorthand($element));
    }

    /** The resting value a class recipe on the element itself gives a text property, on the terms of {@see classRecipeTextColor()}. */
    public function classRecipeTypography(DOMElement $element, string $property): string
    {
        return in_array($property, self::FONT_SHORTHAND_LONGHANDS, true)
            ? $this->classRecipeValue($element, $property, 'font', $this->typography()->restingFontShorthand($element, $property))
            : $this->classRecipeValue($element, $property);
    }

    /**
     * @param string|null $shorthand A shorthand whose conditional rules also change the property.
     * @param string|null $pending The deciding shorthand when only its resolved value names the property (`font:var(--type)`).
     */
    private function classRecipeValue(DOMElement $element, string $property, ?string $shorthand = null, ?string $pending = null): string
    {
        $properties = null === $shorthand ? array( $property ) : array( $property, $shorthand );
        if ( array() !== array_intersect_key(SourceDeclarations::inline($element), array_flip($properties)) ) return '';
        $classes = SourceDom::boundedClassTokens(SourceDom::attr($element, 'class'));
        if ( array() === array_filter($classes, static fn (string $class): bool => ! str_starts_with($class, 'blocks-engine-')) ) return '';
        if ( '0' !== (string) ( $this->staticRecipeOrigins($element)[null === $pending ? $property : $shorthand] ?? '' ) ) return '';
        foreach ( $properties as $family ) if ( $this->conditionalStyle()->hasConditionalStyleFamily($element, $family) ) return '';
        if ( $this->conditionalStyle()->readsConditionalCustomProperty($element, $properties) ) return '';
        $value = trim(null === $pending
            ? (string) ( SourceDeclarations::parse($this->specificityResolvedPresentationStyle($element))[$property] ?? '' )
            : ( CssFontShorthand::expand($this->customProperties->resolveCascaded($pending, $element), true)[$property] ?? '' ));
        if ( '' === $value || CssValueInspector::isImportant($value) || CssValueInspector::isImportant((string) $pending)
            || in_array(strtolower($value), array( 'inherit', 'unset', 'initial', 'revert', 'revert-layer', 'currentcolor', 'transparent' ), true) ) return '';
        $resolved = trim($this->customProperties->resolve($value, $element));
        // An undefined author custom property has no static value to own.
        if ( '' === $resolved || 1 === preg_match('/var\(\s*--(?!wp--preset--)/i', $resolved) || 1 === preg_match('/[;{}<>"]/', $resolved) ) return '';

        return $resolved;
    }

    /**
     * Only a selector that matches the element by itself, with no ancestry or position, defines a portable recipe.
     * A captured document's device gate is no author scope: every rule of that document carries it.
     */
    private function isClassRecipeSelector(string $selector): bool
    {
        $parsed = $this->session->sourceStyleResolutionState()->parsedSelector(EngineMarker::withoutDeviceDocumentGate($selector));
        if (!($parsed['supported'] ?? false) || count($parsed['compounds']) !== 1 || array() !== $parsed['combinators']) return false;
        $compound = $parsed['compounds'][0];
        // Functional selectors can hide ancestry or position constraints.
        // Conservatively retain their ownership in the source stylesheet.
        return empty($compound['not']) && empty($compound['any']) && empty($compound['has'])
            && empty($compound['nth_child']) && empty($compound['nth_type'])
            && empty($compound['first_child']) && empty($compound['last_child']) && empty($compound['last_type'])
            && empty($compound['empty']) && empty($compound['root']) && empty($compound['resting_state_negations'])
            && null === ($parsed['pseudo_state_suffix_span'] ?? null);
    }

    /**
     * Serialized cascade winners of matched rules at one viewport, with the
     * inline style applied over them.
     *
     * @param list<array<string, mixed>> $rules
     * @return array<string, string>
     */
    private function cascadeWinners(array $rules, float $viewportWidth, ?callable $excludeSelector, string $inlineStyle, bool $recipeOrigins = false): array
    {
        $cascade = array();
        $sequence = 0;
        $recipes = array();
        foreach ( $rules as $rule ) {
            if ( ( ! empty($rule['conditions']) && ! $this->cascade->conditionsApplyAtViewport($rule['conditions'], $viewportWidth) )
                || ( null !== $excludeSelector && $excludeSelector((string) $rule['selector']) )
            ) {
                continue;
            }

            $specificity = $this->cascade->specificity($rule['selector']);
            $isRecipe = $recipeOrigins && $this->isClassRecipeSelector((string) $rule['selector']);
            foreach ( $rule['declarations'] as $property => $value ) {
                if ($recipeOrigins) $recipes[$sequence + 1] = $isRecipe;
                $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration($cascade, (string) $property, (string) $value, false, $specificity, ++$sequence, $rule['layerRank'] ?? null);
            }
        }

        foreach ( SourceDeclarations::parse($inlineStyle) as $property => $value ) {
            $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration($cascade, (string) $property, (string) $value, true, array( PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX ), ++$sequence);
        }

        // Replay surviving declarations weakest first. Families may overlap
        // without containing each other (border-top and border-width), so the
        // insertion order alone cannot preserve their per-longhand winners.
        // Keeping the authored shorthand also preserves resets for components
        // that our presentation mappers do not parse.
        uasort($cascade, fn (array $left, array $right): int => self::mediaTextCascadeEntryOutranks($left, $right) ? 1 : -1);
        // What the element's own recipes and inline style give it without any
        // context rule. A context rule (`.header .label`) that only restates
        // that value changes nothing the element renders, so the recipe still
        // owns the property: every element with the class renders it alike.
        $recipeCascade = array();
        if ( $recipeOrigins ) {
            $sequence = 0;
            foreach ( $rules as $rule ) {
                if ( ( ! empty($rule['conditions']) && ! $this->cascade->conditionsApplyAtViewport($rule['conditions'], $viewportWidth) )
                    || ( null !== $excludeSelector && $excludeSelector((string) $rule['selector']) )
                ) {
                    continue;
                }
                $specificity = $this->cascade->specificity($rule['selector']);
                foreach ( $rule['declarations'] as $property => $value ) {
                    ++$sequence;
                    if ( $recipes[$sequence] ?? false ) {
                        $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration($recipeCascade, (string) $property, (string) $value, false, $specificity, $sequence, $rule['layerRank'] ?? null);
                    }
                }
            }
            foreach ( SourceDeclarations::parse($inlineStyle) as $property => $value ) {
                $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration($recipeCascade, (string) $property, (string) $value, true, array( PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX ), ++$sequence);
            }
        }
        $declarations = array();
        foreach ( $cascade as $property => $entry ) {
            if ( "\0all" !== $property ) {
                $restated = isset($recipeCascade[$property])
                    && $recipeCascade[$property]['value'] === $entry['value']
                    && $recipeCascade[$property]['important'] === $entry['important'];
                $declarations[$property] = $recipeOrigins
                    ? (($entry['inline'] || ($recipes[$entry['sequence']] ?? false) || $restated) ? '0' : '!context')
                    : $entry['value'] . ($entry['important'] ? ' !important' : '');
            }
        }

        return $declarations;
    }

    /**
     * Resolve gap shorthand and longhands as one cascade family.
     *
     * @return array{row-gap?: string, column-gap?: string}
     */
    public function specificityResolvedGapDeclarations(DOMElement $element): array
    {
        $cascade = array();
        $sequence = 0;
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            $specificity = $this->cascade->specificity($rule['selector']);
            $entries = $rule['mediaTextDeclarations'] ?? array();
            foreach ( $rule['declarations'] ?? array() as $property => $value ) {
                if ( ! in_array(strtolower((string) $property), array( 'gap', 'row-gap', 'column-gap' ), true) ) {
                    continue;
                }
                $entries[] = array(
                    'property' => (string) $property,
                    'value' => (string) $value,
                    'important' => str_contains(strtolower((string) $value), '!important'),
                );
            }
            foreach ( $entries as $entry ) {
                $this->applyGapCascadeDeclaration(
                    $cascade,
                    (string) ($entry['property'] ?? ''),
                    (string) ($entry['value'] ?? '') . (! empty($entry['important']) ? ' !important' : ''),
                    false,
                    $specificity,
                    ++$sequence
                );
            }
        }

        foreach ( $this->mediaTextPresentation()->mediaTextInlineDeclarationEntries(SourceDom::attr($element, 'style')) as $entry ) {
            $this->applyGapCascadeDeclaration(
                $cascade,
                (string) ($entry['property'] ?? ''),
                (string) ($entry['value'] ?? '') . (! empty($entry['important']) ? ' !important' : ''),
                true,
                array( PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX ),
                ++$sequence
            );
        }

        $resolved = array();
        foreach ( array( 'row-gap', 'column-gap' ) as $property ) {
            if ( isset($cascade[$property]) ) {
                $resolved[$property] = $cascade[$property]['value'] . ($cascade[$property]['important'] ? ' !important' : '');
            }
        }
        return $resolved;
    }

    /**
     * @param array<string, array{value: string, important: bool, inline: bool, specificity: array{int, int, int}, sequence: int}> $cascade
     * @param array{int, int, int} $specificity
     */
    private function applyGapCascadeDeclaration(array &$cascade, string $property, string $value, bool $inline, array $specificity, int $sequence): void
    {
        $property = strtolower(trim($property));
        if ( 'gap' === $property ) {
            $important = 1 === preg_match('/\s*!\s*important\s*$/i', $value);
            $plain = trim(preg_replace('/\s*!\s*important\s*$/i', '', $value) ?? $value);
            $parts = CssValueSplitter::splitTopLevelWhitespace($plain);
            if ( 1 > count($parts) || 2 < count($parts) ) {
                return;
            }
            $suffix = $important ? ' !important' : '';
            $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration($cascade, 'row-gap', $parts[0] . $suffix, $inline, $specificity, $sequence);
            $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration($cascade, 'column-gap', ($parts[1] ?? $parts[0]) . $suffix, $inline, $specificity, $sequence);
            return;
        }

        if ( in_array($property, array( 'row-gap', 'column-gap' ), true) ) {
            $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration($cascade, $property, $value, $inline, $specificity, $sequence);
        }
    }

    private function isHighValueStyledElement(DOMElement $element): bool
    {
        return $this->highValueStyleBoundaryPolicy()->matches($element);
    }

    /**
     * Image crop and painted-photo recognition are structural and
     * selector-driven, not name-driven: utility-class builders give a hero no
     * vocabulary token, only rules that paint it.
     */
    private function hasGenericRecognitionDemand(DOMElement $element): bool
    {
        $img = 'img' === strtolower($element->tagName);
        // Only a painted flow box holding content can be a cover (section and
        // article already resolve); empty decorative layers (grain, texture)
        // keep their stylesheet ownership.
        if ( ! $img && ( 'div' !== strtolower($element->tagName) || ! $this->hasBackgroundPhotoRules() || '' === trim($element->textContent) ) ) {
            return false;
        }
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule ) {
            if ( $img && array_intersect(array('aspect-ratio', 'object-fit', 'object-position'), array_keys($rule['declarations'])) ) {
                return true;
            }
            if ( ! $img && 1 === preg_match('/\burl\(/i', ($rule['declarations']['background-image'] ?? '') . ($rule['declarations']['background'] ?? '')) ) {
                return true;
            }
        }

        return false;
    }

    private function hasBackgroundPhotoRules(): bool
    {
        $state = $this->session->sourceStyleResolutionState();
        $count = count($state->staticRules()) + count($state->conditionalRules());
        if ( $count !== ($this->backgroundPhotoRules[0] ?? -1) ) {
            $found = false;
            foreach ( array_merge($state->staticRules(), $state->conditionalRules()) as $rule ) {
                if ( 1 === preg_match('/\burl\(/i', ($rule['declarations']['background-image'] ?? '') . ($rule['declarations']['background'] ?? '')) ) {
                    $found = true;
                    break;
                }
            }
            $this->backgroundPhotoRules = array( $count, $found );
        }

        return $this->backgroundPhotoRules[1];
    }

    /** A parent selector's box declarations need a box on the lowered child. */
    public function sourceChildHasParentBoxStyling(DOMElement $element, bool $retainedLayoutLink = false): bool
    {
        $state = $this->session->sourceStyleResolutionState();
        foreach ( $state->matchingRules($element, 'static-conditional') as $rule ) {
            $selector = (string) ($rule['selector'] ?? '');
            if ( ! str_contains($selector, '>') ) continue;
            $combinators = $retainedLayoutLink ? $state->parsedSelector($selector)['combinators'] : array();
            foreach ( $rule['declarations'] ?? array() as $property => $value ) {
                // A projected direct-child margin still targets the retained
                // link. Keep that link in the layout so its auto margin can
                // absorb free space instead of resolving to zero inside a p.
                if ( '>' === end($combinators)
                    && ( 'margin' === $property || str_starts_with($property, 'margin-') )
                    && in_array('auto', CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::comparable($value)), true) ) {
                    continue;
                }
                if ( preg_match('/^(?:margin|padding|border|background|width|height|min-width|max-width|min-height|max-height|inline-size|block-size|min-inline-size|max-inline-size|min-block-size|max-block-size|box-shadow|overflow|position|inset|top|right|bottom|left|transform|opacity|float|clear|flex|align-self|justify-self|grid)(?:-|$)/', $property) ) return true;
            }
        }
        return false;
    }

    /** @return list<string> Authored interaction states that paint a background on this element. */
    public function sourceBackgroundInteractionStates(DOMElement $element): array
    {
        $states = array();
        foreach ( $this->session->sourceStyleResolutionState()->navigationStateRules() as $rule ) {
            $state = strtolower((string) ($rule['state'] ?? ''));
            if ( ! in_array($state, array('hover', 'focus', 'focus-visible', 'active'), true) ) continue;
            if ( ! $this->session->sourceStyleResolutionState()->matches($element, (string) ($rule['base_selector'] ?? '')) ) continue;
            foreach ( array('background', 'background-color') as $property ) {
                $value = CssValueInspector::comparable((string) ($rule['declarations'][$property] ?? ''));
                if ( '' !== $value
                    && ! CssValueInspector::isTransparentColor($value)
                    && ! in_array($value, array('none', 'initial', 'inherit', 'unset', 'revert'), true)
                ) {
                    $states[$state] = true;
                    break;
                }
            }
        }
        return array_keys($states);
    }

    /**
     * Whether a selector targets a pseudo-state or pseudo-element rather than the
     * element's resting state. Such rules (`:hover`, `:focus`, `:active`,
     * `:visited`, `:focus-visible`, `:focus-within`, `::before`/`::after`, and the
     * single-colon legacy `:before`/`:after`) describe transient or generated
     * presentation. They must never be folded into an element's RESTING inline
     * style — they belong in the verbatim materialized stylesheet, where they fire
     * on real interaction. Selectors carrying one of these are excluded from the
     * inline-style resolution rule set entirely (not stripped-and-kept), so a
     * `.btn-primary:hover{background:#f0ac22}` rule no longer overrides the correct
     * resting `.btn-primary` declarations on the element.
     */
    public static function selectorCarriesPseudoState(string $selector): bool
    {
        return 1 === preg_match('/:{1,2}(?:hover|focus-visible|focus-within|focus|active|visited|before|after)\b|(?<!:not\(|\\\\):disabled\b/i', $selector);
    }

    public function presentationClassName(string $className): string
    {
        $classes = SourceDom::tokens($className);
        $classes = array_filter($classes, fn (string $class): bool => '' !== $class
            && (! self::isBehaviorHookClassName($class) || $this->hasAuthorClassSelector($class))
            && ! GeneratedGutenbergClassPolicy::isGeneratedClassName($class)
            && ! self::isTransformerMarkerClassName($class));

        return implode(' ', array_values(array_unique($classes)));
    }

    public function promotedClassName(string $className): string
    {
        if ( '' === trim($className) || ! $this->session->sourceStyleResolutionState()->hasClassPromotions() ) {
            return $this->presentationClassName($className);
        }

        $classes = SourceDom::tokens($className);
        foreach ( $classes as $class ) {
            foreach ( $this->session->sourceStyleResolutionState()->classPromotions($class) as $terminalClass ) {
                if ( ! in_array($terminalClass, $classes, true) ) {
                    $classes[] = $terminalClass;
                }
            }
        }

        return $this->presentationClassName(implode(' ', $classes));
    }

    /** Source identities for descendants serialized directly into RichText. */
    public function richTextSourceMarkers(DOMElement $element): array
    {
        $projections = $this->session->authorSelectorProjectionState();
        return array_merge(
            array($projections->tagMarker(strtolower($element->tagName))),
            $projections->sourceProjectionMarkersForPath($element->getNodePath() ?? ''),
            $this->sourceAttributeSelectorMarkers($element)
        );
    }

    public function innerHtml(DOMElement $element, bool $keepEvidence = false): string
    {
        return SourceDom::innerHtml($element, $this->serializedInlineStyle(...), $keepEvidence);
    }

    /**
     * Source classes may style a replacement stage, except for hooks whose
     * matching source rules position, hide, or animate the replaced slides.
     *
     * @param array<int, DOMElement> $replacedSlides
     */
    public function safeStageClassName(DOMElement $sourceElement, array $replacedSlides): string
    {
        $classes = array_values(array_unique(array_merge(
            array_values(array_filter(SourceDom::boundedClassTokens(SourceDom::attr($sourceElement, 'class')), static fn (string $class): bool => !str_starts_with($class, 'blocks-engine-'))),
            $this->sourceAttributeSelectorMarkers($sourceElement)
        )));
        $runtimeProperties = array_fill_keys(array('transform', 'translate', 'rotate', 'scale', 'animation', 'animation-name', 'animation-play-state', 'opacity', 'visibility'), true);
        $unsafe = array();
        foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) {
            $declarations = ArrayField::array($rule, 'declarations');
            if (! $this->hasSourceSlideRuntimeState($declarations, $runtimeProperties)) {
                continue;
            }
            foreach (ArrayField::array($rule, 'selectors') as $selectorRecord) {
                $selector = trim((string) ($selectorRecord['selector'] ?? ''));
                if ('' === $selector) {
                    continue;
                }
                $targetsSlide = false;
                foreach ($replacedSlides as $slide) {
                    if ($slide instanceof DOMElement && $this->session->sourceStyleResolutionState()->matches($slide, $selector)) {
                        $targetsSlide = true;
                        break;
                    }
                }
                if (!$targetsSlide) {
                    continue;
                }
                foreach ($classes as $class) {
                    if (1 === preg_match('/' . CssIdent::classSelectorRegex($class) . '(?![a-zA-Z0-9_-])/', $selector)) {
                        $unsafe[$class] = true;
                    }
                }
            }
        }
        return implode(' ', array_values(array_filter($classes, static fn (string $class): bool => ! isset($unsafe[$class]))));
    }

    /**
     * Source gutters already participate in slide widths; do not add a second gap.
     *
     * @param list<DOMElement> $slides
     */
    public function carouselTrackGap(array $slides): string
    {
        foreach ($slides as $slide) {
            if (!$slide instanceof DOMElement) continue;
            $values = $this->conditionalStyle()->authorDeclaredValuesAtAnyViewport($slide, array('padding-left', 'padding-right', 'padding-inline-start', 'padding-inline-end', 'margin-left', 'margin-right'));
            foreach ($values as $propertyValues) {
                foreach ($propertyValues as $value) {
                    $value = CssValueInspector::comparable($value);
                    if (!in_array($value, array('', '0', '0px', 'auto', 'normal'), true)) return '0px';
                }
            }
        }
        return '';
    }

    /** Source list classes for the generated track, excluding slide runtime hooks. */
    public function safeTrackClassName(DOMElement $sourceList, array $replacedSlides): string
    {
        return $this->safeStageClassName($sourceList, $replacedSlides);
    }

    /** Authored state classes whose rules match a pagination item when selected. @return list<string> */
    public function paginationActiveClasses(DOMElement $item): array
    {
        $original = SourceDom::attr($item, 'class');
        $classes = array();
        try {
            (new CssStylesheetTransformer())->visitStyleRules($this->session->authorStyleAnalysis()->combinedCss(), function (string $prelude, string $body) use ($item, $original, &$classes): void {
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                    if (!preg_match_all('/\.([a-zA-Z_][a-zA-Z0-9_-]*(?:active|current|selected)[a-zA-Z0-9_-]*|active|current|selected)(?![a-zA-Z0-9_-])/', $selector, $matches)) {
                        continue;
                    }
                    foreach ($matches[1] as $class) {
                        $item->setAttribute('class', $original . ' ' . $class);
                        $parsed = CssSelectorMatcher::parse($selector);
                        foreach (array_merge(array($item), iterator_to_array($item->getElementsByTagName('*'))) as $target) {
                            if (CssSelectorMatcher::matches($target, $parsed)['matches']) {
                                $classes[$class] = true;
                            }
                        }
                    }
                }
            });
        } finally {
            $item->setAttribute('class', $original);
        }
        return array_keys($classes);
    }

    /** @return list<string> Attribute identities needed by projected source selectors. */
    public function sourceAttributeSelectorMarkers(DOMElement $element): array
    {
        return $this->session->authorSelectorProjectionState()->sourceAttributeSelectorMarkers($element->getNodePath() ?? '');
    }

    /** @param array<string, string> $declarations @param array<string, true> $runtimeProperties */
    private function hasSourceSlideRuntimeState(array $declarations, array $runtimeProperties): bool
    {
        return array() !== array_intersect_key($declarations, $runtimeProperties)
            || 'none' === CssValueInspector::declared($declarations, 'display');
    }

    /**
     * Whether the element's own inline style removes a border its stylesheet
     * rules paint. The mapper omits a border that paints nothing, and those
     * rules still reach the block, so the reset has to be stated.
     */
    private function inlineStyleClearsAuthorBorder(DOMElement $element): bool
    {
        if ( ! str_contains(strtolower(SourceDom::attr($element, 'style')), 'border') ) {
            return false;
        }
        $paints = fn (array $declarations): bool => array() !== array_diff_key($this->styleAttributeMapper()->paintedBorder($declarations), array( 'radius' => true ));
        if ( $paints($this->presentationDeclarations($element)) ) {
            return false;
        }
        foreach ( array( 'static', 'static-conditional' ) as $collection ) {
            $declarations = array();
            foreach ( $this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, $collection) as $rule ) {
                foreach ( $rule['declarations'] as $property => $value ) {
                    // A later declaration also moves behind the ones it follows.
                    unset($declarations[ $property ]);
                    $declarations[ $property ] = $value;
                }
            }
            if ( $paints($declarations) ) {
                return true;
            }
        }

        return false;
    }

    private function hasAuthorClassSelector(string $className): bool
    {
        foreach ( $this->session->authorStyleAnalysis()->styleRules() as $rule ) {
            foreach ( $rule['selectors'] as $selector ) {
                foreach ( $selector['parsed']['compounds'] ?? array() as $compound ) {
                    $parts = array_merge(array($compound));
                    foreach ( $compound['not'] ?? array() as $negated ) {
                        array_push($parts, ...($negated['compounds'] ?? array()));
                    }
                    foreach ( $compound['has'] ?? array() as $group ) {
                        foreach ( $group['alternatives'] ?? array() as $alternative ) {
                            array_push($parts, ...($alternative['compounds'] ?? array()));
                        }
                    }
                    foreach ( $parts as $part ) {
                        if ( in_array($className, $part['classes'] ?? array(), true) ) {
                            return true;
                        }
                    }
                }
                // Retain references in selectors outside the matcher's subset,
                // including generated content and functional pseudo-classes.
                if ( ! ($selector['parsed']['supported'] ?? false)
                    && preg_match('/' . CssIdent::classSelectorRegex($className) . '(?![a-zA-Z0-9_-])/', $selector['selector']) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Transformer-generated marker and carrier classes found in SOURCE markup
     * (re-ingested transformer output) must be re-derived, not preserved as
     * author classes: a preserved css-owned-grid marker would trip the
     * grid-class heuristics and the carried margin reset. Emitted classNames
     * are unaffected — this filters ingestion only.
     */
    private static function isTransformerMarkerClassName(string $className): bool
    {
        return str_starts_with($className, 'blocks-engine-')
            || str_starts_with($className, 'be-inline-geometry-');
    }

    private static function isBehaviorHookClassName(string $className): bool
    {
        return 1 === preg_match('/^js(?:$|[-_:]|[A-Z])/', $className);
    }

    /**
     * The element's resolved presentation declarations, as a property map.
     *
     * Reading presentation took a three-call incantation —
     * `cssDeclarations(customProperties->resolve(specificityResolvedPresentationStyle($el), $el))`
     * — written out at nine call sites across the converters, the pattern
     * contexts and the projectors.
     *
     * They did not agree: some passed the element when expanding `var()` and
     * some did not, which is the difference between resolving a custom property
     * in the element's own cascade and resolving it against the document's
     * global scope. Two readings of the same question, chosen per call site by
     * whoever wrote it. This is the element-scoped one, which is the reading
     * that can see a property an ancestor rebound.
     *
     * Each declaration resolves independently so an invalid token cannot undo
     * substitution in sibling declarations. Native supports can require fully
     * resolved values; refusals remain owned by projected author CSS.
     *
     * @param array<string, string>|null $declarations Optional filtered presentation stream.
     * @return array<string, string>
     */
    public function resolvedPresentationDeclarations(DOMElement $element, ?array $declarations = null, bool $requireResolved = false): array
    {
        $declarations ??= SourceDeclarations::parse($this->specificityResolvedPresentationStyle($element));
        foreach ( $declarations as $property => $value ) {
            $resolved = $this->customProperties->resolve($value, $element);
            if ( $requireResolved && ! str_starts_with($property, '--') && str_contains($resolved, 'var(') ) {
                unset($declarations[$property]);
                $this->session->transformationEvidenceState()->recordConversionDiagnostic(array(
                    'code' => 'html_unresolved_native_style',
                    'severity' => 'warning',
                    'loss_class' => 'native_conversion',
                    'selector' => SourceDom::elementSelector($element),
                    'message' => 'Left unresolved ' . $property . ' to author CSS instead of native block supports.',
                ));
                continue;
            }
            $declarations[$property] = $resolved;
        }
        return $declarations;
    }

    /**
     * Whether a table caption renders below its table. `caption-side`
     * inherits and defaults to `top`, so the nearest declared value from the
     * caption outward decides.
     */
    public function captionRendersBelow(DOMElement $caption): bool
    {
        for ( $node = $caption; $node instanceof DOMElement; $node = $node->parentNode ) {
            $side = strtolower(trim((string) ($this->structuralPresentationDeclarations($node)['caption-side'] ?? '')));
            $side = trim((string) preg_replace('/\s*!important$/', '', $side));
            if ( '' === $side || 'inherit' === $side || 'unset' === $side ) {
                continue;
            }
            return in_array($side, array( 'bottom', 'block-end' ), true);
        }
        return false;
    }

    /** Whether an author stylesheet reads `[open]`, so a `<details>` may paint differently per state. */
    public function readsOpenAttribute(): bool
    {
        return SourceDisclosureState::readsOpen($this->session->sourceStyleResolutionState()->formLayoutCss());
    }

    public function resolvedDeclaration(DOMElement $element, string $property): string
    {
        $declarations = $this->resolvedPresentationDeclarations($element);

        return strtolower(trim(CssValueInspector::withoutImportant((string) ($declarations[ $property ] ?? ''))));
    }

    /** SVG/state presentation also needs the unfiltered paint and motion stream. */
    public function resolvedSourceStateDeclarations(DOMElement $element): array
    {
        return array_merge(
            $this->resolvedPresentationDeclarations($element),
            SourceDeclarations::parse($this->customProperties->resolve($this->resolvedCascadeStyle($element, 'cascaded-values'), $element))
        );
    }

    /** State paint can change solely through a token read by resting paint. */
    public function statePaintValue(DOMElement $element, string $state, string $property): ?string
    {
        // Presentation declarations may already contain substituted tokens.
        // Read the unfiltered author cascade so state overrides can replace
        // a custom property before the resting paint reader is evaluated.
        $resting = SourceDeclarations::parse($this->resolvedCascadeStyle($element, 'cascaded-values'))[$property] ?? null;
        $declared = $this->stateDeclaredValue($element, $state, $property);
        if (null !== $declared) return $this->resolveStateCssVariablesInValue($declared, $element, $state);
        if (null === $resting || !str_contains($resting, 'var(')) return null;
        $value = $this->resolveStateCssVariablesInValue($resting, $element, $state);
        return $value !== $this->customProperties->resolve($resting, $element) ? $value : null;
    }

    /** Resolve state-local tokens as well as the resting inherited tokens. */
    public function resolveStateCssVariablesInValue(string $value, DOMElement $element, string $state): string
    {
        $properties = $this->cascade->customProperties($element, true);
        $cascade = array();
        $sequence = 0;
        foreach ($this->session->sourceStyleResolutionState()->navigationStateRules() as $rule) {
            if ($state !== $rule['state'] || !$this->session->sourceStyleResolutionState()->matches($element, (string) $rule['base_selector'])) continue;
            foreach ($rule['customProperties'] ?? array() as $name => $declared) {
                $this->mediaTextPresentation()->applyMediaTextCascadeDeclaration($cascade, $name, $declared, false, $this->cascade->specificity((string) $rule['selector']), ++$sequence, null);
            }
        }
        foreach ($cascade as $name => $winner) $properties[$name] = $winner['value'];
        return $this->customProperties->expand($value, $properties);
    }

    /**
     * The element's own resolved value for one paint property — the author
     * cascade winner on `$element` at the desktop reference viewport, with any
     * `var()` reference expanded against its ancestor-scoped custom properties.
     * Returns null when `$element` declares nothing for `$property` (the caller
     * decides whether to keep walking its ancestors, since that is an
     * SVG-inheritance decision, not a CSS-cascade-resolution one).
     *
     * A materialized SVG is a standalone image, so its paint is baked once.
     * It is read where {@see AuthorViewportDeclarations::reference()} reads the
     * root fill and stroke: a responsive capture scopes each document's
     * stylesheet under a width query, and importance and specificity decide
     * the winner exactly as they do in the browser.
     */
    public function resolvedSvgCascadeValue(DOMElement $element, string $property): ?string
    {
        $declared = trim((string) ($this->authorViewport->reference($element, array($property))[$property] ?? ''));
        $declared = trim(preg_replace('/\s*!\s*important\s*$/i', '', $declared) ?? $declared);
        if ( '' === $declared ) {
            return null;
        }

        return false === strpos($declared, 'var(')
            ? $declared
            : $this->customProperties->expand($declared, $this->cascade->customProperties($element));
    }

    /** Resolve inherited SVG paint using the source cascade and presentation attributes. */
    public function resolvedInheritedSvgPaintValue(DOMElement $element, string $property): string
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $value = trim($this->resolvedSvgCascadeValue($node, $property) ?? SourceDom::attr($node, $property));
            if ( in_array(strtolower($value), array( '', 'inherit', 'unset' ), true) ) {
                continue;
            }

            if ( 'currentcolor' === strtolower($value) ) {
                if ( 'color' === $property ) {
                    continue;
                }

                return $this->resolvedInheritedSvgPaintValue($element, 'color') ?: '#000000';
            }

            return $value;
        }

        return '';
    }

    /** SVG text layout and presentation properties a standalone image must carry. */
    public const SVG_TEXT_CASCADE_PROPERTIES = array(
        'alignment-baseline', 'baseline-shift', 'dominant-baseline',
        'font-family', 'font-weight', 'font-style', 'font-size', 'letter-spacing', 'text-anchor',
    );

    /**
     * Cascade-winning `::before` declarations at the desktop reference
     * viewport.
     *
     * @return array<string, string> Values without their `!important` flag.
     */
    public function beforePseudoDeclarations(DOMElement $element): array
    {
        return $this->pseudoElementDeclarations($element, 'before');
    }

    /**
     * Cascade-winning declarations of a pseudo-element at the desktop
     * reference viewport: importance, then specificity, then source order.
     *
     * @return array<string, string> Values without their `!important` flag.
     */
    public function pseudoElementDeclarations(DOMElement $element, string $pseudo): array
    {
        $state = $this->session->sourceStyleResolutionState();
        $entries = array();
        $order = 0;
        foreach ($state->pseudoElementRules() as $rule) {
            ++$order;
            if ($pseudo !== ($rule['pseudo'] ?? '') || !$state->matches($element, (string) $rule['selector'])) continue;
            if (!empty($rule['conditions']) && !$this->cascade->conditionsApplyAtViewport($rule['conditions'], self::DESKTOP_REFERENCE_WIDTH)) continue;
            $specificity = $this->cascade->specificity((string) $rule['selector']);
            foreach ($rule['declarations'] as $property => $value) {
                $entries[] = SourceCascade::entry(strtolower((string) $property), (string) $value, false, $specificity, $order, null);
            }
        }
        usort($entries, static fn (array $left, array $right): int => CssCascade::wins($left, $right)
            ? (CssCascade::wins($right, $left) ? 0 : 1) : -1);
        $declarations = array();
        foreach ($entries as $entry) {
            $declarations[$entry['property']] = trim(preg_replace('/\s*!\s*important\s*$/i', '', $entry['value']) ?? $entry['value']);
        }
        return $declarations;
    }

    /**
     * Whether the author cascade paints real generated content on this
     * element's `::before` or `::after`: the winning `content` declaration,
     * by specificity then source order, draws something other than nothing.
     */
    public function paintsGeneratedContent(DOMElement $element): bool
    {
        foreach ($this->winningGeneratedContent($element) as $content) {
            if (in_array($content, array('""', "''", 'open-quote', 'close-quote', 'no-open-quote', 'no-close-quote'), true)) continue;
            return true;
        }
        return false;
    }

    /**
     * Whether the author cascade gives this element a `::before` or
     * `::after` box: the winning `content` declaration generates one, even an
     * empty string that only carries the pseudo-element's own background.
     */
    public function generatesPseudoElementBox(DOMElement $element): bool
    {
        return array() !== $this->winningGeneratedContent($element);
    }

    /**
     * Whether any author rule, under any condition, gives this element a
     * `::before` or `::after` box, even one another rule removes elsewhere.
     *
     * @param list<string> $pseudos
     */
    public function mayGeneratePseudoElementBox(DOMElement $element, array $pseudos = array('before', 'after')): bool
    {
        $state = $this->session->sourceStyleResolutionState();
        foreach ($state->pseudoElementRules() as $rule) {
            $content = $rule['declarations']['content'] ?? null;
            if (is_string($content) && in_array((string) ($rule['pseudo'] ?? ''), $pseudos, true)
                && self::contentGeneratesBox($content) && $state->matches($element, (string) $rule['selector'])) return true;
        }
        return false;
    }

    private static function contentGeneratesBox(string $content): bool
    {
        return !in_array(self::comparableContent($content), array('', 'none', 'normal', 'initial', 'unset', 'revert', 'inherit'), true);
    }

    private static function comparableContent(string $content): string
    {
        return strtolower(trim((string) preg_replace('/\s*!\s*important\s*$/i', '', trim($content))));
    }

    /**
     * The winning `content` of each of the element's `::before`/`::after`, by
     * specificity then source order, lowercased, without `!important`, and
     * omitted when it generates no box.
     *
     * @return array<string, string> Keyed by pseudo-element name.
     */
    private function winningGeneratedContent(DOMElement $element): array
    {
        $state = $this->session->sourceStyleResolutionState();
        $winners = array();
        foreach (array_values($state->pseudoElementRules()) as $order => $rule) {
            $pseudo = (string) ($rule['pseudo'] ?? '');
            $content = $rule['declarations']['content'] ?? null;
            if (!is_string($content) || !in_array($pseudo, array('before', 'after'), true) || !$state->matches($element, (string) $rule['selector'])) continue;
            $rank = array(CssSelectorMatcher::specificity(CssSelectorMatcher::parse((string) $rule['selector'])), $order);
            if (!isset($winners[$pseudo]) || $rank >= $winners[$pseudo]['rank']) $winners[$pseudo] = array('rank' => $rank, 'content' => $content);
        }
        $generated = array();
        foreach ($winners as $pseudo => $winner) {
            if (self::contentGeneratesBox($winner['content'])) {
                $generated[$pseudo] = self::comparableContent($winner['content']);
            }
        }
        return $generated;
    }

    /**
     * The `data-*` attributes this element's `::before`/`::after` generated
     * content reads through `attr()`, in any viewport. An element that
     * lowers to a new carrier must keep these, or its generated content
     * resolves to an empty string.
     *
     * @return list<string> Lowercase attribute names the element carries.
     */
    public function generatedContentDataAttributes(DOMElement $element): array
    {
        return $this->session->sourceStyleResolutionState()->generatedContentDataAttributes($element);
    }

    public function specificityResolvedSvgCascadeValue(DOMElement $element, string $property): ?string
    {
        if ( ! in_array($property, self::SVG_TEXT_CASCADE_PROPERTIES, true) ) {
            return null;
        }

        $declared = trim((string) (SourceDeclarations::parse($this->specificityResolvedPresentationStyle($element))[$property] ?? ''));
        $declared = trim(preg_replace('/\s*!\s*important\s*$/i', '', $declared) ?? $declared);
        if ( '' === $declared ) {
            return null;
        }

        return $declared;
    }

    /** Whether a `<br>` run in this parent belongs to the anonymous flex or grid item wrapping the text around it. */
    public function breakContinuesItem(DOMElement $parent): bool
    {
        return in_array(strtolower($this->resolvedPresentationDeclarations($parent)['display'] ?? 'block'), array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true);
    }

    /** A `<br>` after an inline paragraph ends its line in flow; in a flex or grid parent that paragraph is an item of its own. */
    public function breakEndsInlineLine(DOMElement $break): bool
    {
        $parent = $break->parentNode;
        return ! $parent instanceof DOMElement || ! $this->breakContinuesItem($parent);
    }

    /** Whether the element's text runs right to left, by CSS or a `dir` attribute. */
    public function isRightToLeft(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $authored = $this->authorViewport->collapsed($node, array('direction'))['direction'] ?? '';
            foreach ( array(CssValueInspector::withoutImportant($authored), $node->getAttribute('dir')) as $direction ) {
                $direction = strtolower(trim($direction));
                if ( in_array($direction, array('ltr', 'rtl'), true) ) return 'rtl' === $direction;
            }
        }
        return false;
    }
}
