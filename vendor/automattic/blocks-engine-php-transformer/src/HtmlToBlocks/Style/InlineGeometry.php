<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\CssUrlRewriter;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * Inline geometry carrier classes and block layout attributes.
 *
 * CssCascade and CssValueInspector are used directly; the StyleResolver
 * operations it needs are explicit constructor closures.
 */
final class InlineGeometry
{
    private ?StyleAttributeMapper $styleAttributeMapper = null;

    /**
     * @param Closure(string): array<string, string> $cssDeclarations
     * @param Closure(DOMElement, array<string, string>): array<string, string> $stripFrozenHiddenState
     * @param Closure(string): list<array{property: string, value: string, important: bool}> $mediaTextInlineDeclarationEntries
     * @param Closure(DOMElement, array<string, string>): bool $inlineDisplayOverridesAuthorLayout
     * @param Closure(DOMElement): bool $authorResolvedDisplayEstablishesFlexOrGrid
     * @param Closure(DOMElement, array<string, string>, array<string, string>, array<int, string>): array<string, string> $inlineAuthorOverrideDeclarations
     * @param Closure(DOMElement, array<string, string>, array<int, string>): array<string, string> $inlineInheritedTextAlignDeclaration
     * @param Closure(DOMElement, array<string, string>, array<int, string>): array<string, string> $inlineCustomPropertyDeclarations
     * @param Closure(DOMElement): string $geometryStructuralPath
     * @param Closure(DOMElement): array<string, string> $structuralPresentationDeclarations
     * @param Closure(DOMElement, string): bool $hasConditionalStyleFamily
     * @param Closure(string): string $responsivePropertyFamily
     * @param Closure(DOMElement): bool $hasConditionalGridTemplateColumns
     * @param Closure(DOMElement, list<string>): array{int, int, int} $authorNormalDeclarationSpecificity
     * @param Closure(DOMElement, list<string>): array{int, int, int} $authorImportantDeclarationSpecificity
     * @param Closure(DOMElement, array<int, string>): array<string, array<int, string>> $conditionalAuthorDeclaredPropertyValues
     * @param Closure(DOMElement, array<int, string>): array<string, list<string>> $authorDeclaredValuesAtAnyViewport
     * @param (Closure(DOMElement, string): bool)|null $deviceOverlayChanges
     */
    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession $session,
        private readonly StyleResolutionContext $context,
        private readonly Closure $cssDeclarations,
        private readonly Closure $stripFrozenHiddenState,
        private readonly Closure $mediaTextInlineDeclarationEntries,
        private readonly Closure $inlineDisplayOverridesAuthorLayout,
        private readonly Closure $authorResolvedDisplayEstablishesFlexOrGrid,
        private readonly Closure $inlineAuthorOverrideDeclarations,
        private readonly Closure $inlineInheritedTextAlignDeclaration,
        private readonly Closure $inlineCustomPropertyDeclarations,
        private readonly Closure $geometryStructuralPath,
        private readonly Closure $structuralPresentationDeclarations,
        private readonly Closure $hasConditionalStyleFamily,
        private readonly Closure $responsivePropertyFamily,
        private readonly Closure $hasConditionalGridTemplateColumns,
        private readonly Closure $authorNormalDeclarationSpecificity,
        private readonly Closure $authorImportantDeclarationSpecificity,
        private readonly Closure $conditionalAuthorDeclaredPropertyValues,
        private readonly Closure $authorDeclaredValuesAtAnyViewport,
        private readonly ?Closure $deviceOverlayChanges = null
    ) {
    }

    /**
     * @return list<string>
     */
    public function layoutCarrierProperties(): array
    {
        return array(
            'display',
            'flex-direction',
            'flex-wrap',
            'align-items',
            'justify-content',
            'gap',
            'row-gap',
            'column-gap',
            'grid-gap',
        );
    }

    /**
     * @return list<string>
     */
    public function flexAlignmentCarrierProperties(): array
    {
        return array_values(array_diff($this->layoutCarrierProperties(), array( 'display' )));
    }

    /**
     * @return list<string>
     */
    public function listMarkerCarrierProperties(): array
    {
        return array(
            'list-style',
            'list-style-type',
            'list-style-position',
            'list-style-image',
        );
    }

    /**
     * @return list<string>
     */
    public function geometryProperties(): array
    {
        return array_merge($this->layoutCarrierProperties(), $this->listMarkerCarrierProperties(), array(
            'width',
            'height',
            'min-width',
            'min-height',
            'max-width',
            'max-height',
            'aspect-ratio',
            'box-sizing',
            'flex',
            'flex-basis',
            'flex-grow',
            'flex-shrink',
            // Grid-item placement is inline geometry too. Converted native
            // blocks cannot retain these declarations in their saved markup.
            'grid-area',
            'grid-column',
            'grid-column-start',
            'grid-column-end',
            'grid-row',
            'grid-row-start',
            'grid-row-end',
            'order',
            'object-fit',
            'object-position',
        ));
    }

    /**
     * @return list<string>
     */
    public function positioningCarrierProperties(): array
    {
        return array(
            'float',
            'clear',
            'position',
            'top',
            'right',
            'bottom',
            'left',
            'inset',
            'overflow',
            'overflow-x',
            'overflow-y',
            'z-index',
        );
    }

    /**
     * Insets that only place a box when its used `position` is not `static`.
     *
     * @return list<string>
     */
    public function offsetCarrierProperties(): array
    {
        return array(
            'top',
            'right',
            'bottom',
            'left',
            'inset',
            'z-index',
        );
    }

    /**
     * @param array<string, string> $declarations
     * @return list<string>
     */
    public function positioningPropertiesFor(DOMElement $element, array $declarations): array
    {
        if ( $this->inlineDeclaresPositioning($element, $declarations) ) {
            return $this->positioningCarrierProperties();
        }

        // An inline `clear` ends the float context on its own (#7649); carry it
        // even when nothing else positions the box.
        $clear = '' !== CssValueInspector::declared($declarations, 'clear') ? array( 'clear' ) : array();
        if ( ! $this->inlineDeclaresOffsets($declarations) ) {
            return $clear;
        }

        return array_merge($clear, $this->authorResolvedPositionCarriesOffsets($element, $declarations) ? $this->offsetCarrierProperties() : array());
    }

    /**
     * Inline insets on an out-of-flow control land on the child block. A
     * synthesized core/buttons wrapper must not become their containing block.
     */
    public function hasChildOwnedPositionedOffsets(DOMElement $element): bool
    {
        $declarations = ($this->cssDeclarations)(SourceDom::attr($element, 'style'));
        $hasInset = false;
        foreach ( array( 'top', 'right', 'bottom', 'left', 'inset' ) as $property ) {
            if ( '' !== trim((string) ($declarations[ $property ] ?? '')) ) {
                $hasInset = true;
                break;
            }
        }
        if ( ! $hasInset ) {
            return false;
        }

        $position = CssValueInspector::comparable(
            (string) (($this->structuralPresentationDeclarations)($element)['position'] ?? '')
        );

        return in_array($position, array( 'absolute', 'fixed', 'sticky' ), true);
    }

    /**
     * @param array<string, string> $declarations
     */
    private function inlineDeclaresOffsets(array $declarations): bool
    {
        foreach ( $this->offsetCarrierProperties() as $property ) {
            if ( '' !== trim((string) ($declarations[ $property ] ?? '')) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $declarations
     */
    public function inlineDeclaresPositioning(DOMElement $element, array $declarations): bool
    {
        $float = CssValueInspector::declared($declarations, 'float');
        if ( '' !== $float && 'none' !== $float ) {
            return true;
        }

        $position = CssValueInspector::declared($declarations, 'position');
        if ( in_array($position, array( 'relative', 'fixed', 'sticky' ), true) ) {
            return true;
        }

        return 'absolute' === $position && $this->hasProvablePositionedAncestor($element);
    }

    /**
     * Class-owned positioning keeps per-element inline
     * insets. Inline `position` stays on the existing inlineDeclaresPositioning
     * path so unanchored absolute layers are not pinned through the carrier.
     *
     * @param array<string, string> $declarations
     */
    private function authorResolvedPositionCarriesOffsets(DOMElement $element, array $declarations): bool
    {
        $inlinePosition = CssValueInspector::declared($declarations, 'position');
        if ( in_array($inlinePosition, array( 'relative', 'absolute', 'fixed', 'sticky' ), true) ) {
            return false;
        }

        $position = CssValueInspector::comparable(
            (string) (($this->structuralPresentationDeclarations)($element)['position'] ?? '')
        );

        return in_array($position, array( 'relative', 'absolute', 'fixed', 'sticky' ), true);
    }

    /**
     * @return list<string>
     */
    public function namedFragmentTargetProperties(): array
    {
        return array(
            'position',
            'top',
            'right',
            'bottom',
            'left',
            'inset',
            'overflow',
            'pointer-events',
        );
    }

    public function isNamedFragmentTarget(DOMElement $element): bool
    {
        if ( '' === trim(SourceDom::attr($element, 'id')) ) {
            return false;
        }
        if ( 0 < SourceDom::childElementCount($element) || '' !== trim((string) $element->textContent) ) {
            return false;
        }

        $position = strtolower(trim((string) (($this->cssDeclarations)(SourceDom::attr($element, 'style'))['position'] ?? '')));

        return in_array($position, array( 'absolute', 'fixed' ), true);
    }

    /**
     * @return list<string>
     */
    public function backgroundCarrierProperties(): array
    {
        return array(
            'background',
            'background-image',
            'background-position',
            'background-size',
            'background-repeat',
            'background-attachment',
            'background-origin',
            'background-clip',
            '-webkit-background-clip',
            'background-blend-mode',
        );
    }

    /**
     * A carrier restating an element's inline background paint and alpha.
     *
     * The standard carrier above declines background properties for childless
     * elements, because a childless painted box is normally lowered to a
     * background image block by the flow-container path. An author-owned layout
     * container keeps a childless painted box as its own visual boundary
     * instead — there the inline paint is the reason the box exists, so it
     * must ride: restate exactly the background declarations and authored inline alpha through the same
     * generated stylesheet, tiering, and URL rewriting as the standard
     * carrier. Every other inline property is excluded, so class-owned rules
     * and the preserved className keep owning the box's geometry. Callers that
     * save native background colour support can opt out of carrying fully
     * mapped solid colours, avoiding an important rule that defeats editing.
     */
    public function emptyElementBackgroundCarrierClassName(DOMElement $element, bool $nativeBackgroundColor = false, bool $preserveCascade = false): string
    {
        $declarations = ($this->cssDeclarations)(SourceDom::attr($element, 'style'));
        $inlineBackground = (string) ($declarations['background'] ?? $declarations['background-image'] ?? $declarations['background-color'] ?? '');
        if ( '' === trim($inlineBackground) && ! array_key_exists('opacity', $declarations) ) {
            return '';
        }

        $excludedProperties = array_values(array_unique(array_merge(
            $this->geometryProperties(),
            $this->positioningCarrierProperties(),
            $this->namedFragmentTargetProperties()
        )));

        $forced = array_merge($this->backgroundCarrierProperties(), array( 'background-color' ));
        // A fully mapped solid colour is saved by native background support.
        // Restating it as !important would prevent editor recolouring. Complex
        // backgrounds still need their carrier (images, gradients and layers).
        $background = array_intersect_key($declarations, array_flip(array( 'background', 'background-color' )));
        $mapped = $this->styleAttributeMapper()->map($background);
        if ( $nativeBackgroundColor && isset($mapped['style']['color']['background']) && array() === $mapped['leftover'] ) {
            $nativeProperties = array_keys($background);
            $excludedProperties = array_merge($excludedProperties, $nativeProperties);
            $forced = array_values(array_diff($forced, $nativeProperties));
        }
        // A source inline opacity belongs to this empty painted boundary. Core
        // background supports cannot represent alpha on that boundary without
        // also applying it to content, so keep the authored alpha alongside
        // its inline background paint in the same carrier.
        if (array_key_exists('opacity', $declarations)) {
            $forced[] = 'opacity';
        }

        return $this->className($element, $excludedProperties, $forced, preserveForcedPriority: $preserveCascade);
    }

    /**
     * Carry the source box properties a transparent figure cannot honour.
     *
     * @param list<string> $redundantProperties Box declarations the rendered image already satisfies.
     */
    public function syntheticFlexImageBoxClassName(DOMElement $element, array $redundantProperties = array()): string
    {
        // The synthetic figure is display:contents. Box spacing and item
        // alignment therefore belong to the rendered image, not its wrapper.
        // Stylesheet-owned boxes are projected at each rule's cascade position,
        // including media conditions. Do not freeze their desktop values into
        // an unconditional important carrier.
        $resolved = ($this->cssDeclarations)(SourceDom::attr($element, 'style'));
        $box = array_diff_key(
            array_filter($resolved, NativeImageLeafPresentation::isBoxProperty(...), ARRAY_FILTER_USE_KEY),
            array_flip($redundantProperties)
        );
        if ( array() === $box ) {
            return '';
        }
        $inline = ($this->cssDeclarations)(SourceDom::attr($element, 'style'));
        return $this->className($element, array_values(array_diff(array_keys($inline), array_keys($box))), array_keys($box), $box, false, true);
    }

    /**
     * Core supports cannot serialize arbitrary box dimensions. Keep only source
     * inline geometry in a generated stylesheet; class-owned declarations are
     * already retained by author stylesheet materialization.
     *
     * @param array<string, string> $declarationOverrides Values replacing
     *        inline declarations the element already has.
     */
    public function className(
        DOMElement $element,
        array $excludedProperties = array(),
        array $forcedProperties = array(),
        array $forcedDeclarations = array(),
        bool $carrierOwnsInlineGeometry = false,
        bool $imageLeaf = false,
        bool $buttonLinkShadow = false,
        array $declarationOverrides = array(),
        bool $preserveForcedPriority = false,
        string $targetSuffix = ''
    ): string {
        $declarations = $carrierOwnsInlineGeometry
            ? $this->mediaTextInlineCascadeDeclarations(SourceDom::attr($element, 'style'))
            : ($this->cssDeclarations)(SourceDom::attr($element, 'style'));
        // A caller that re-expresses a captured value (a viewport-fluid
        // offset in place of its capture-width pixels) replaces it here.
        $declarations = array_merge($declarations, array_intersect_key($declarationOverrides, $declarations));
        $declarations = ($this->stripFrozenHiddenState)($element, $declarations);
        if (in_array('opacity', $forcedProperties, true)) {
            $inlineDeclarations = ($this->cssDeclarations)(SourceDom::attr($element, 'style'));
            if (array_key_exists('opacity', $inlineDeclarations)) {
                $declarations['opacity'] = $inlineDeclarations['opacity'];
            }
        }
        $geometry = array();
        $properties = $this->geometryProperties();
        if ( $this->isNamedFragmentTarget($element) ) {
            $properties = array_merge($properties, $this->namedFragmentTargetProperties());
        }
        $properties = array_merge($properties, $this->positioningPropertiesFor($element, $declarations));
        if ( ($this->inlineDisplayOverridesAuthorLayout)($element, $declarations) ) {
            $inlineDisplay = CssValueInspector::declared($declarations, 'display');
            if ( ! in_array($inlineDisplay, array( 'flex', 'inline-flex' ), true) ) {
                $properties = array_values(array_diff(
                    $properties,
                    array( 'flex-direction', 'flex-wrap', 'align-items', 'justify-content', 'gap', 'row-gap', 'column-gap' )
                ));
            }
        } else {
            $properties = array_values(array_diff($properties, $this->layoutCarrierProperties()));
            // The author stylesheet, not the inline style, establishes this
            // element's flex/grid formatting context, so its inline alignment
            // declarations are still the source's own and still need carrying.
            // A <div> reaches the same rescue through cssOwnedFlexAttributes();
            // a <p> or <ul> never can, because that path is gated on
            // ShellLandmarkPolicy::isFlowContainerTag(). Gate on the inline
            // intersection so no `gap` or `align-items` the author's media
            // queries own can be synthesized here.
            if ( ($this->authorResolvedDisplayEstablishesFlexOrGrid)($element) ) {
                $properties = array_merge($properties, array_values(array_intersect(
                    $this->flexAlignmentCarrierProperties(),
                    array_keys($declarations)
                )));
            }
        }
        // Hidden declarations still present here survived the frozen-state
        // strip, which keeps only intentional hiding (a positioned alternate
        // layer, an inactive state, a decorative node). Carry them, or the
        // hidden layer renders over the content it alternates with.
        if ('hidden' === CssValueInspector::declared($declarations, 'visibility')) {
            $properties[] = 'visibility';
        }
        // A video's controls work only while it takes the pointer, which a
        // wrapper's `pointer-events:none` would otherwise deny it.
        if ('video' === strtolower($element->tagName)) {
            $properties[] = 'pointer-events';
        }
        $opacity = CssValueInspector::declared($declarations, 'opacity');
        if (is_numeric($opacity) && 0.0 === (float) $opacity) {
            $properties[] = 'opacity';
        }
        // An inline overflow other than visible clips or scrolls the source
        // box's content (a carousel viewport hiding its off-screen slides, a
        // collapsed panel). Core supports cannot express it; carry it.
        foreach ( array( 'overflow', 'overflow-x', 'overflow-y' ) as $overflow ) {
            if ( ! in_array(CssValueInspector::declared($declarations, $overflow), array( '', 'visible' ), true) ) {
                $properties[] = $overflow;
            }
        }
        $inlineBackground = (string) ($declarations['background'] ?? $declarations['background-image'] ?? '');
        $textClippedBackground = in_array(strtolower(trim((string) ($declarations['background-clip'] ?? ''))), array('text'), true)
            || in_array(strtolower(trim((string) ($declarations['-webkit-background-clip'] ?? ''))), array('text'), true);
        if ( ($textClippedBackground || preg_match('/\burl\s*\(/i', $inlineBackground))
            && ( 0 < SourceDom::childElementCount($element) || '' !== trim((string) $element->textContent) )
        ) {
            $properties = array_merge($properties, $this->backgroundCarrierProperties());
        }
        $unsupportedProperties = array_fill_keys($this->unsupportedInlineProperties($declarations), true);
        $properties = array_merge($properties, array_keys($unsupportedProperties));
        $carried = array_values(array_unique(array_merge($properties, $forcedProperties)));
        foreach ($carried as $property) {
            if (in_array($property, $excludedProperties, true)) {
                continue;
            }
            // A forced declaration stands in only for its own forced property.
            // Mapper-synthesized values (blockGap serialized as `gap`) must not
            // invent a declaration the source never made: a `gap` would
            // overwrite the axis a lone row-gap/column-gap leaves at normal.
            $fallback = in_array($property, $forcedProperties, true) ? ($forcedDeclarations[$property] ?? '') : '';
            $rawValue = trim((string) ($declarations[$property] ?? $fallback));
            $value = isset($unsupportedProperties[$property])
                ? CssValueInspector::carriableDeclarationValue($rawValue)
                : trim(preg_replace('/\s*!\s*important\s*$/i', '', $rawValue) ?? $rawValue);
            if (in_array($property, array( 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height' ), true)
                && preg_match('/^(?:\d+|\d*\.\d+)$/', $value)
            ) {
                $value .= 'px';
            }
            if ( in_array($property, array( 'background', 'background-image', 'list-style', 'list-style-image' ), true)
                || ( isset($unsupportedProperties[$property]) && 1 === preg_match('/\burl\s*\(/i', $value) )
            ) {
                $value = CssUrlRewriter::rewrite($value, fn (string $url): string => $this->context->resolvedAssetImageUrl($url));
            }
            if ('grid-template-columns' === $property) {
                $value = $this->containerSafeGridTemplateColumns($value);
            }
            // A `;` inside a url() or string (`url("data:image/png;base64,…")`)
            // does not end the declaration; only a top-level one does.
            if ('' !== $value && ! preg_match('~[{}<>]|/\*~', $value)
                && array( trim($value) ) === CssValueSplitter::splitTopLevel($value, array( ';' ))
            ) {
                $geometry[$property] = $value;
            }
        }

        // Inline declarations that exist in order to OVERRIDE author CSS. The
        // "drop it and rely on the preserved className plus the carried author
        // CSS" premise inverts for these: dropping them does not fall back to
        // the same styling, it falls back to the OPPOSITE styling.
        $overrideDeclarations = ($this->inlineAuthorOverrideDeclarations)(
            $element,
            $declarations,
            $geometry,
            array_merge($excludedProperties, $forcedProperties)
        );
        foreach ($overrideDeclarations as $property => $value) {
            $geometry[$property] = $value;
        }

        if ( $this->isNormalFlowViewportWidthGeometry($element, $geometry)
            || $this->isCapturedViewportWidthBreakout($element, $geometry, $declarations)
        ) {
            // A WordPress flow container is commonly inset from the viewport.
            // Re-anchor a carried 100vw box to that viewport and clip oversized
            // cover descendants within the source's full-bleed carrier.
            $geometry['position'] = 'relative';
            $geometry['left'] = '50%';
            $geometry['margin-left'] = '-50vw';
            $geometry['margin-right'] = '-50vw';
            $geometry['overflow-x'] = 'clip';
        }

        // Core paragraph and heading supports have no native justify value.
        // Stylesheet declarations keep their author selectors; only inline
        // justify needs a carrier here, at its original cascade priority.
        $inlineTextAlign = (string) ($declarations['text-align'] ?? '');
        if ( 'justify' === CssValueInspector::comparable($inlineTextAlign)
            && in_array(strtolower($element->tagName), array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ), true)
            && ! in_array('text-align', $excludedProperties, true) ) {
            $geometry['text-align'] = 'justify';
            if ( ! CssValueInspector::isImportant($inlineTextAlign) ) {
                $overrideDeclarations['text-align'] = 'justify';
            }
        } elseif ( array() !== $geometry || 'figure' === strtolower($element->tagName) ) {
            // Other alignments only ride an existing container carrier. Minting
            // one just for alignment would promote bare wrappers to core/group.
            // A figure keeps its own box in every block it lowers to.
            foreach (($this->inlineInheritedTextAlignDeclaration)($element, $declarations, $excludedProperties) as $property => $value) {
                $geometry[$property] = $value;
                $overrideDeclarations[$property] = $value;
            }
        }

        // Core block supports drop arbitrary custom properties when parsing a
        // saved style attribute. Carry them in the generated stylesheet instead.
        foreach (($this->inlineCustomPropertyDeclarations)($element, $declarations, array_values($geometry)) as $property => $value) {
            $geometry[$property] = $value;
        }

        if (null !== $this->deviceOverlayChanges) {
            foreach (array_keys($geometry) as $property) {
                if (!SourceDeclarations::declares($declarations, $property) && ($this->deviceOverlayChanges)($element, $property)) unset($geometry[$property]);
            }
        }
        $this->capAbsoluteWidthToContainingBlock($element, $geometry);

        if (array() === $geometry) {
            return '';
        }

        // Emit carried declarations in source order. For declarations sharing
        // a priority tier, last-write-wins is decided by rule order, and an
        // alphabetical sort silently flips shorthand/longhand winners (grid vs
        // grid-template-columns, gap vs column-gap). Values not present inline
        // (forced/custom-property fallbacks) sort last.
        $sourceOrder = array_flip(array_keys($declarations));
        uksort($geometry, static fn (string $a, string $b): int => (($sourceOrder[$a] ?? PHP_INT_MAX) <=> ($sourceOrder[$b] ?? PHP_INT_MAX)) ?: strcmp($a, $b));
        $normalPriorityDeclarations = array();
        $normalPriorityOverrides = array();
        $importantDeclarations = array();
        $linkShadowDeclarations = array();
        $sourceImportantProperties = array();
        $forcedPropertyLookup = array_fill_keys($forcedProperties, true);
        $inlineLayoutPropertyLookup = array_fill_keys(array_merge($this->layoutCarrierProperties(), self::itemPlacementProperties()), true);
        $inlineListMarkerPropertyLookup = array_fill_keys($this->listMarkerCarrierProperties(), true);
        // Keep normal-priority carriers non-important: specificity can restore
        // inline precedence without incorrectly beating source !important rules.
        // Background-image heroes pin a definite box through :root .carrier
        // (0,2,0). Other height carriers still need !important to beat IDs.
        if ( isset($geometry['height']) && preg_match('/\burl\s*\(/i', $inlineBackground) ) {
            $overrideDeclarations['height'] = $geometry['height'];
        }
        $overridePropertyLookup = array_fill_keys(array_keys($overrideDeclarations), true);
        $deviceProperties = array();
        $deviceStyles = json_decode($element->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
        if ( is_array($deviceStyles) ) {
            foreach ( $deviceStyles as $deviceStyle ) {
                if ( is_string($deviceStyle) ) $deviceProperties += SourceDeclarations::parse($deviceStyle);
            }
        }
        $droppedOn = $this->devicesDroppingInline($geometry, $declarations, is_array($deviceStyles) ? $deviceStyles : array());
        if (array() === $geometry) {
            return '';
        }
        foreach ($geometry as $property => $value) {
            // Device runtimes replace the inline style after load. A promoted
            // important carrier would freeze the default document's geometry.
            if ( SourceDeclarations::declares($deviceProperties, $property) ) {
                $normalPriorityDeclarations[] = $property . ':' . $value;
                $normalPriorityOverrides[] = $property;
                continue;
            }
            // core/button's carrier sits on the wrapper, but the link paints
            // the background that would cover a wrapper-owned inset shadow.
            if ( $buttonLinkShadow && 'box-shadow' === $property ) {
                $linkShadowDeclarations[] = $property . ':' . $value . ' !important';
                continue;
            }
            // A conditional stylesheet can override normal inline paint with
            // !important. Do not promote the inline background above it.
            if ( $preserveForcedPriority && isset($forcedPropertyLookup[$property])
                && ! CssValueInspector::isImportant((string) ($declarations[$property] ?? '')) ) {
                $normalPriorityDeclarations[] = $property . ':' . $value;
                array_push($normalPriorityOverrides, ...('background' === $property ? $forcedProperties : array($property)));
                continue;
            }
            if ( ('iframe' === strtolower($element->tagName) && ! CssValueInspector::isImportant((string) ($declarations[$property] ?? '')))
                || isset($inlineListMarkerPropertyLookup[$property])
                || isset($overridePropertyLookup[$property])
                || ( isset($inlineLayoutPropertyLookup[$property]) && ! CssValueInspector::isImportant((string) ($declarations[$property] ?? '')) && ! isset($forcedPropertyLookup[$property])
                    && ! ( 'display' === $property && 'contents' === CssValueInspector::comparable($value) ) )
            ) {
                // Preserve source inline layout and list markers over a later
                // plain author class without introducing !important.
                $normalPriorityDeclarations[] = $property . ':' . $value;
                $normalPriorityOverrides[] = $property;
                continue;
            }

            // A converted inline declaration must continue to outrank authored
            // normal selectors, including ID selectors. Authored !important
            // rules retain their normal cascade priority through specificity.
            $importantDeclarations[] = $property . ':' . $value . ' !important';
            if ( CssValueInspector::isImportant((string) ($declarations[$property] ?? '')) ) {
                $sourceImportantProperties[] = $property;
            }
        }
        $signature = implode(';', array_merge($normalPriorityDeclarations, $importantDeclarations, $linkShadowDeclarations));
        $signature .= $targetSuffix;
        if ( array() !== $linkShadowDeclarations ) $signature .= "\nbutton-link-shadow";
        if ( array() !== $droppedOn ) $signature .= "\ndropped-on:" . json_encode($droppedOn, JSON_THROW_ON_ERROR);
        $className = $this->session->layoutGeometryState()->allocateCarrier(($this->geometryStructuralPath)($element) . "\n" . $signature . ($imageLeaf ? "\nimage-leaf" : ''));
        $importantCompound = '.' . $className;
        $boostedImportantDeclarations = array();
        if ( array() !== $sourceImportantProperties ) {
            // An inline `!important` declaration outranks every author rule,
            // `!important` ones included. Its carrier is only a class rule, so
            // it has to out-specify each author `!important` rule declaring the
            // same property on this element (an ID-scoped device projection of
            // a resting drawer offset, for one). Declarations promoted from
            // normal inline priority stay at plain carrier specificity.
            $importantCompound = $this->importantTierCarrierCompound($element, $className, $sourceImportantProperties);
            if ( '.' . $className !== $importantCompound ) {
                $boosted = array_fill_keys($sourceImportantProperties, true);
                $plain = array();
                foreach ( $importantDeclarations as $declaration ) {
                    if ( isset($boosted[ substr($declaration, 0, (int) strpos($declaration, ':')) ]) ) $boostedImportantDeclarations[] = $declaration;
                    else $plain[] = $declaration;
                }
                $importantDeclarations = $plain;
            }
        }
        $rules = array();
        foreach ( $this->declarationsByDroppingDevices($normalPriorityDeclarations, $droppedOn) as [$declared, $devices] ) {
            $root = ':root' . ( array() === $devices ? '' : ':where(' . $this->unselectedDevices($devices) . ')' );
            $compound = $this->normalTierCarrierCompound($element, $className, $normalPriorityOverrides);
            $selector = $imageLeaf ? NativeImageLeafPresentation::selectors($root . ' .wp-block-image' . $compound) : $root . ' ' . $compound . $targetSuffix;
            $rules[] = $selector . '{' . implode(';', $declared) . '}';
        }
        foreach ( array(
            array( $importantDeclarations, '.' . $className ),
            array( $boostedImportantDeclarations, $importantCompound ),
        ) as [$tier, $compound] ) {
            foreach ( $this->declarationsByDroppingDevices($tier, $droppedOn) as [$declared, $devices] ) {
                $scope = $this->unselectedDeviceScope($devices);
                $selector = $imageLeaf ? NativeImageLeafPresentation::selectors($scope . '.wp-block-image' . $compound) : $scope . $compound . $targetSuffix;
                $rules[] = $selector . '{' . implode(';', $declared) . '}';
            }
        }
        foreach ( $this->declarationsByDroppingDevices($linkShadowDeclarations, $droppedOn) as [$declared, $devices] ) {
            $rules[] = $this->unselectedDeviceScope($devices) . '.' . $className . '>.wp-block-button__link{' . implode(';', $declared) . '}';
        }
        if ('video' === strtolower($element->tagName) && isset($geometry['object-fit'], $geometry['width'], $geometry['height'])) {
            // core/video places the source box carrier on a new figure. Its
            // native video must fill that box and inherit the carried crop;
            // the injected figure contributes no browser-default margin.
            $rules[] = ':where(figure.' . $className . '){margin:0}';
            $rules[] = '.' . $className . '>video{display:block;width:100%;height:100%;object-fit:inherit;object-position:inherit}';
        }
        if ('img' === strtolower($element->tagName) && ! $imageLeaf && isset($geometry['object-position'])) {
            // The carrier is on the figure, which has no picture to place.
            $rules[] = '.' . $className . '>img,.' . $className . '>a>img{object-position:inherit!important}';
        }
        $position = CssValueInspector::comparable(
            (string) (($this->structuralPresentationDeclarations)($element)['position'] ?? '')
        );
        if ( 'fixed' === $position ) {
            // Preserve the source box on the frontend. In the editor, keep it
            // in the canvas flow so viewport chrome cannot cover editable blocks.
            $rules[] = ':root .editor-styles-wrapper ' . $importantCompound . '{position:relative !important;inset:auto !important;z-index:auto !important}';
        } elseif ( 'absolute' === $position && $this->fillsFixedParent($element, $geometry) ) {
            // A box that fills a fixed viewport layer is that layer's scroll
            // area. The editor keeps the layer in flow, where an out-of-flow
            // fill adds no height: the layer collapses and clips the page into
            // a short scroll box. Lay the fill out in flow there as well.
            $rules[] = ':root .editor-styles-wrapper ' . $importantCompound . '{position:relative !important;inset:auto !important;height:auto !important;overflow:visible !important}';
        }
        $float = strtolower(CssValueInspector::declared($geometry, 'float'));
        if ( in_array($float, array( 'left', 'right' ), true) ) {
            // WordPress flow groups are flex containers. Float is ignored on a
            // flex item, so the parent that owns the floated box has to be a
            // block formatting context for the source wrapping to survive.
            $rules[] = '.wp-block-group:has(> .' . $className . '){display:block !important}';
        }
        $this->session->layoutGeometryState()->registerRule($className, implode("\n", $rules));

        return $className;
    }

    /**
     * Devices whose captured inline style no longer declares a carried property.
     *
     * The device runtime replaces the inline style, which removes a declaration
     * the device lacks. A class rule outlives that, so it has to stop matching.
     *
     * @param array<string, string> $geometry
     * @param array<string, string> $declarations
     * @param array<mixed> $deviceStyles
     * @return array<string, list<string>>
     */
    private function devicesDroppingInline(array $geometry, array $declarations, array $deviceStyles): array
    {
        $dropped = array();
        foreach ( $deviceStyles as $device => $style ) {
            if ( ! is_string($style) || 1 !== preg_match('/^[a-z][a-z0-9_-]{0,63}$/', (string) $device) ) continue;
            $declaredThere = SourceDeclarations::parse($style);
            foreach ( array_keys($geometry) as $property ) {
                if ( SourceDeclarations::declares($declarations, $property) && ! SourceDeclarations::declares($declaredThere, $property) ) {
                    $dropped[ $property ][] = (string) $device;
                }
            }
        }

        return $dropped;
    }

    /**
     * @param list<string> $declarations
     * @param array<string, list<string>> $droppedOn
     * @return list<array{0: list<string>, 1: list<string>}>
     */
    private function declarationsByDroppingDevices(array $declarations, array $droppedOn): array
    {
        $groups = array();
        foreach ( $declarations as $declaration ) {
            $devices = $droppedOn[ substr($declaration, 0, (int) strpos($declaration, ':')) ] ?? array();
            $key = implode(' ', $devices);
            $groups[ $key ] ??= array( array(), $devices );
            $groups[ $key ][0][] = $declaration;
        }

        return array_values($groups);
    }

    /** @param list<string> $devices */
    private function unselectedDevices(array $devices): string
    {
        return implode('', array_map(static fn (string $device): string => ':not([' . CaptureEvidence::SELECTED_DOCUMENT . '="' . $device . '"])', $devices));
    }

    /** @param list<string> $devices */
    private function unselectedDeviceScope(array $devices): string
    {
        // Zero specificity: the carrier keeps its place in the cascade.
        return array() === $devices ? '' : ':where(:root' . $this->unselectedDevices($devices) . ') ';
    }

    /**
     * Inline declarations that no block support stores and no dedicated
     * carrier rule owns, e.g. `backdrop-filter`, `transform`, `filter`.
     *
     * A class rule's declaration that maps to no block support survives on
     * the preserved className and the materialized author stylesheet. An
     * inline declaration has no such rule, so the element's generated carrier
     * restates it instead. Declarations a block support stores (background
     * colour, border, typography, spacing, ...) stay on that support and are
     * not duplicated here. Properties with their own carrier policy above
     * (geometry, positioning, layout, list markers, background paint,
     * text-align, custom properties) keep that policy.
     *
     * @param array<string, string> $declarations
     * @return list<string>
     */
    private function unsupportedInlineProperties(array $declarations): array
    {
        if ( array() === $declarations ) {
            return array();
        }

        $owned = array_fill_keys(array_merge(
            $this->geometryProperties(),
            $this->positioningCarrierProperties(),
            $this->namedFragmentTargetProperties(),
            $this->backgroundCarrierProperties(),
            array( 'background-color', 'text-align', 'all' )
        ), true);
        $properties = array();
        foreach ( array_keys($this->styleAttributeMapper()->map($declarations)['leftover']) as $property ) {
            $property = (string) $property;
            // The observed misspelling is inert, not unsupported CSS to carry.
            // Keep arbitrary real/new properties on the fallback carrier path.
            if ( 'whitespace' === $property || isset($owned[ $property ]) || str_starts_with($property, '--') ) {
                continue;
            }
            $properties[] = $property;
        }

        return $properties;
    }

    private function styleAttributeMapper(): StyleAttributeMapper
    {
        return $this->styleAttributeMapper ??= new StyleAttributeMapper();
    }

    /**
     * Carrier compound that out-specifies every matching author `!important`
     * rule declaring one of the properties; the plain carrier class when none
     * reaches its specificity.
     *
     * @param list<string> $properties
     */
    private function importantTierCarrierCompound(DOMElement $element, string $className, array $properties): string
    {
        [$ids, $classes] = ($this->authorImportantDeclarationSpecificity)($element, $properties);
        if ( 0 < $ids ) {
            return '.' . $className . ':is(.' . $className . ',' . str_repeat('#' . $className, $ids + 1) . ')';
        }

        return str_repeat('.' . $className, $classes + 1);
    }

    /**
     * The carrier class compound for the non-important tier.
     *
     * A source inline declaration outranks every normal author rule, but its
     * restated carrier must beat the most specific matching normal author
     * rule, independently of asset order. Repeat classes, or use an :is() ID
     * arm when needed; the class arm always matches. Unlike !important this
     * leaves source important declarations in the higher cascade tier.
     * Only declarations already owned by this carrier are weighted: stylesheet
     * paint remains in the author cascade, including hover/state rules (#3053).
     *
     * @param list<string> $overrides
     */
    private function normalTierCarrierCompound(DOMElement $element, string $className, array $overrides): string
    {
        if ( array() === $overrides ) {
            return '.' . $className;
        }
        [$ids, $classes] = ($this->authorNormalDeclarationSpecificity)($element, $overrides);
        // Author margin rules are published up to two class tiers above their
        // source weight, to beat Core's flow resets (marginShimmedSelectors()).
        $margins = array_values(array_filter($overrides, static fn (string $property): bool => str_starts_with($property, 'margin')));
        $margin = array() === $margins ? array( 0, 0, 0 ) : ($this->authorNormalDeclarationSpecificity)($element, $margins);
        if ( array( 0, 0, 0 ) !== $margin ) {
            $classes = max($classes, $margin[1] + 2);
        }
        // `:root` contributes one class-level unit, so a single carrier class
        // already beats any rule with fewer than two.
        if ( 0 < $ids ) {
            return '.' . $className . ':is(.' . $className . ',' . str_repeat('#' . $className, $ids + 1) . ')';
        }

        return str_repeat('.' . $className, max(1, $classes));
    }

    /**
     * Keep the responsive replaced-media cap from #2206. Ordinary boxes may
     * intentionally overflow their containing block (#4328), so their carriers
     * must only restate authored constraints, not synthesize a percentage cap.
     *
     * @param array<string, string> $geometry
     */
    private function capAbsoluteWidthToContainingBlock(DOMElement $element, array &$geometry): void
    {
        if ( ! in_array(strtolower($element->tagName), array( 'img', 'iframe', 'video' ), true) ) {
            return;
        }
        if ( isset($geometry['max-width']) || ! isset($geometry['width']) ) {
            return;
        }
        if ( ! CssValueInspector::isAbsoluteLength($geometry['width']) ) {
            return;
        }
        $geometry['max-width'] = '100%';
    }

    /**
     * Inline grid-item placement declarations the geometry carrier owns.
     *
     * @return list<string>
     */
    public static function itemPlacementProperties(): array
    {
        return array_merge(self::gridItemPlacementProperties(), array('order'));
    }

    /** @return list<string> */
    public static function gridItemPlacementProperties(): array
    {
        return array(
            'grid-area',
            'grid-column',
            'grid-column-start',
            'grid-column-end',
            'grid-row',
            'grid-row-start',
            'grid-row-end',
        );
    }

    /**
     * Whether the parent element is emitted as a core grid layout container
     * whose children WordPress renders through the layout support, so a
     * child's placement can become native `style.layout` data.
     *
     * A structurally grid parent (inline or class-owned `display:grid`) keeps
     * its native layout attribute only when the track list is exactly
     * expressible (`minimumColumnWidth` or `columnCount`); every other
     * structural grid is demoted to CSS ownership, which drops the layout
     * attribute. Parents that reach a grid layout attribute without
     * structural display (a `data-layout` attribute) are not demoted.
     */
    public function isCoreGridContainerParent(DOMElement $parent, string $mergedStyle): bool
    {
        $layout = $this->layoutAttribute($parent, $mergedStyle);
        if ( array() === $layout || 'grid' !== (string) ( $layout['type'] ?? '' ) ) {
            return false;
        }

        $display = CssValueInspector::comparable(
            (string) ( ($this->structuralPresentationDeclarations)($parent)['display'] ?? '' )
        );
        if ( in_array($display, array( 'grid', 'inline-grid' ), true) ) {
            return '' !== (string) ( $layout['minimumColumnWidth'] ?? '' ) || isset( $layout['columnCount'] );
        }

        return true;
    }

    /**
     * Whether a resolved declaration map (inline plus matching non-conditional
     * author rules; see {@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver::structuralPresentationDeclarations()})
     * states any grid-item placement property, regardless of whether the
     * winning declaration came from the element's own `style` attribute or a
     * matched class/id selector.
     *
     * @param array<string, string> $declarations
     */
    public function declaresGridPlacement(array $declarations): bool
    {
        foreach ( $this->gridItemPlacementProperties() as $property ) {
            if ( '' !== trim((string) ( $declarations[ $property ] ?? '' )) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve inline grid-item placement declarations into the core 7.1
     * child layout values WordPress renders from `style.layout`
     * (`wp_get_layout_child_values()`,
     * `wp_get_child_layout_style_rules()`): positive-integer start lines and
     * `span N`, with start/end line pairs converted to start + span.
     *
     * Negative lines and named lines stay on the carrier and return the
     * matching reason code; other unresolvable forms (functions, `subgrid`,
     * shorthand/longhand mixes whose source order decides the winner, span
     * anchored to an end line) also stay on the carrier, silently, because
     * they are the pre-existing carrier behavior rather than a placement the
     * native attributes could express but declined to.
     *
     * `grid-area` is atomic: it is converted only when every axis resolves,
     * because the carrier restates the whole shorthand.
     *
     * @param array<string, string> $declarations
     * @return array{placement: array<string, int>, converted: list<string>, reason: ?string}
     */
    public function resolveGridChildPlacement(array $declarations): array
    {
        $none = array( 'placement' => array(), 'converted' => array(), 'reason' => null );
        $area = trim((string) ( $declarations['grid-area'] ?? '' ));
        $axisShorthands = array();
        foreach ( array( 'column', 'row' ) as $axis ) {
            $axisShorthands[ $axis ] = array(
                'shorthand' => trim((string) ( $declarations[ 'grid-' . $axis ] ?? '' )),
                'start' => trim((string) ( $declarations[ 'grid-' . $axis . '-start' ] ?? '' )),
                'end' => trim((string) ( $declarations[ 'grid-' . $axis . '-end' ] ?? '' )),
            );
        }
        $hasAxisDeclaration = false;
        foreach ( $axisShorthands as $axisDeclaration ) {
            if ( '' !== $axisDeclaration['shorthand'] || '' !== $axisDeclaration['start'] || '' !== $axisDeclaration['end'] ) {
                $hasAxisDeclaration = true;
                break;
            }
        }

        if ( '' !== $area ) {
            // grid-area plus an axis shorthand/longhand: the used value
            // depends on source order, which a flat declaration map cannot
            // recover.
            if ( $hasAxisDeclaration ) {
                return $none;
            }
            if ( 'subgrid' === strtolower($area) ) {
                return $none;
            }
            $components = CssValueSplitter::splitTopLevel($area, array( '/' ));
            if ( array() === $components || 4 < count($components) ) {
                return $none;
            }
            $rowStart = $this->gridPlacementComponent((string) $components[0]);
            $columnStart = 1 < count($components) ? $this->gridPlacementComponent((string) $components[1]) : null;
            $rowEnd = 2 < count($components) ? $this->gridPlacementComponent((string) $components[2]) : null;
            $columnEnd = 3 < count($components) ? $this->gridPlacementComponent((string) $components[3]) : null;
            $row = $this->resolveGridAxisPlacement('row', $rowStart, $rowEnd);
            $column = $this->resolveGridAxisPlacement('column', $columnStart, $columnEnd);
            if ( null !== $row['reason'] ) {
                return array( 'placement' => array(), 'converted' => array(), 'reason' => $row['reason'] );
            }
            if ( null !== $column['reason'] ) {
                return array( 'placement' => array(), 'converted' => array(), 'reason' => $column['reason'] );
            }
            if ( array() === $row['values'] && array() === $column['values'] ) {
                return $none;
            }
            if ( array() === $row['values'] || array() === $column['values'] ) {
                // One axis of the shorthand is unrepresentable; the carrier
                // restates the whole shorthand, so nothing converts.
                return $none;
            }

            return array(
                'placement' => $column['values'] + $row['values'],
                'converted' => array( 'grid-area' ),
                'reason' => null,
            );
        }

        $placement = array();
        $converted = array();
        $reason = null;
        foreach ( $axisShorthands as $axis => $axisDeclaration ) {
            $properties = array();
            if ( '' !== $axisDeclaration['shorthand'] ) {
                if ( '' !== $axisDeclaration['start'] || '' !== $axisDeclaration['end'] ) {
                    continue;
                }
                if ( 'subgrid' === strtolower($axisDeclaration['shorthand']) ) {
                    continue;
                }
                $components = CssValueSplitter::splitTopLevel($axisDeclaration['shorthand'], array( '/' ));
                if ( array() === $components || 2 < count($components) ) {
                    continue;
                }
                $start = $this->gridPlacementComponent((string) $components[0]);
                $end = 1 < count($components) ? $this->gridPlacementComponent((string) $components[1]) : null;
                $properties = array( 'grid-' . $axis );
            } elseif ( '' !== $axisDeclaration['start'] || '' !== $axisDeclaration['end'] ) {
                $start = '' !== $axisDeclaration['start'] ? $this->gridPlacementComponent($axisDeclaration['start']) : null;
                $end = '' !== $axisDeclaration['end'] ? $this->gridPlacementComponent($axisDeclaration['end']) : null;
                $properties = array();
                if ( '' !== $axisDeclaration['start'] ) {
                    $properties[] = 'grid-' . $axis . '-start';
                }
                if ( '' !== $axisDeclaration['end'] ) {
                    $properties[] = 'grid-' . $axis . '-end';
                }
            } else {
                continue;
            }

            $resolved = $this->resolveGridAxisPlacement($axis, $start, $end);
            if ( null !== $resolved['reason'] ) {
                $reason = $resolved['reason'];
                continue;
            }
            if ( array() !== $resolved['values'] ) {
                $placement = $placement + $resolved['values'];
                $converted = array_merge($converted, $properties);
            }
        }

        if ( null !== $reason ) {
            return array( 'placement' => $placement, 'converted' => $converted, 'reason' => $reason );
        }

        if ( array() === $placement ) {
            return $none;
        }

        return array( 'placement' => $placement, 'converted' => $converted, 'reason' => null );
    }

    /**
     * Convert one axis's start/end placement components into the native
     * start/span pair. Only forms WordPress's child layout support can
     * render back (`<start>`, `span N`, `<start> / span N`, `<start> / <end>`
     * with end > start) are representable.
     *
     * @param array{kind: string, line?: int, span?: int}|null $start
     * @param array{kind: string, line?: int, span?: int}|null $end
     * @return array{values: array<string, int>, reason: ?string}
     */
    private function resolveGridAxisPlacement(string $axis, ?array $start, ?array $end): array
    {
        $unresolved = static fn (): array => array( 'values' => array(), 'reason' => null );
        foreach ( array( $start, $end ) as $component ) {
            if ( null === $component ) {
                continue;
            }
            if ( 'negative' === $component['kind'] ) {
                return array( 'values' => array(), 'reason' => 'grid_placement_negative_line' );
            }
            if ( 'named' === $component['kind'] ) {
                return array( 'values' => array(), 'reason' => 'grid_placement_named_lines' );
            }
            if ( 'other' === $component['kind'] ) {
                return $unresolved();
            }
        }

        $startKind = $start['kind'] ?? null;
        $endKind = $end['kind'] ?? null;
        $startKey = 'row' === $axis ? 'rowStart' : 'columnStart';
        $spanKey = 'row' === $axis ? 'rowSpan' : 'columnSpan';

        $values = static fn (?int $line, ?int $span): array => array_filter(
            array( $startKey => $line, $spanKey => $span ),
            static fn ($value): bool => null !== $value
        );

        if ( 'line' === $startKind && 'span' === $endKind ) {
            return array( 'values' => $values($start['line'], $end['span']), 'reason' => null );
        }
        if ( 'line' === $startKind && ( null === $endKind || 'auto' === $endKind ) ) {
            return array( 'values' => $values($start['line'], null), 'reason' => null );
        }
        if ( 'line' === $startKind && 'line' === $endKind ) {
            // An end line at or before the start is ignored by the grid
            // placement algorithm, so the start stands alone.
            if ( $end['line'] > $start['line'] ) {
                return array( 'values' => $values($start['line'], $end['line'] - $start['line']), 'reason' => null );
            }

            return array( 'values' => $values($start['line'], null), 'reason' => null );
        }
        if ( 'span' === $startKind && ( null === $endKind || 'auto' === $endKind ) ) {
            return array( 'values' => $values(null, $start['span']), 'reason' => null );
        }
        if ( 'span' === $endKind && ( null === $startKind || 'auto' === $startKind ) ) {
            return array( 'values' => $values(null, $end['span']), 'reason' => null );
        }

        // A bare end line anchors the box backwards from that line, and a
        // span in the start position with an end line counts back from it;
        // neither has a native start/span representation. `auto`/`auto`
        // carries no placement at all.
        return $unresolved();
    }

    /**
     * Parse one grid line placement component into its kind.
     *
     * @return array{kind: string, line?: int, span?: int}|null
     */
    private function gridPlacementComponent(string $component): ?array
    {
        $component = strtolower(trim((string) ( preg_replace('/\s*!\s*important\s*$/i', '', $component) ?? $component )));
        if ( '' === $component ) {
            return null;
        }
        if ( 'auto' === $component ) {
            return array( 'kind' => 'auto' );
        }
        if ( in_array($component, array( 'subgrid', 'inherit', 'initial', 'unset', 'revert', 'revert-layer', 'dense' ), true) ) {
            return array( 'kind' => 'other' );
        }
        if ( 1 === preg_match('/^span(?:\s+([0-9]+))?$/', $component, $matches) ) {
            return array( 'kind' => 'span', 'span' => max(1, (int) ( $matches[1] ?? 1 )) );
        }
        if ( 1 === preg_match('/^span\s+[0-9]+\s+\S/', $component) || 1 === preg_match('/^span\s+[^0-9\s]/', $component) ) {
            return array( 'kind' => 'named' );
        }
        if ( 1 === preg_match('/^([0-9]+)$/', $component, $matches) ) {
            return array( 'kind' => 'line', 'line' => (int) $matches[1] );
        }
        if ( 1 === preg_match('/^-[0-9]+$/', $component) ) {
            return array( 'kind' => 'negative' );
        }
        if ( 1 === preg_match('/^[a-z_][a-z0-9_-]*$/', $component) ) {
            return array( 'kind' => 'named' );
        }

        return array( 'kind' => 'other' );
    }

    /**
     * @return array<string, string>
     */
    public function layoutAttribute(DOMElement $element, string $mergedStyle = ''): array
    {
        $declared = trim(SourceDom::attr($element, 'data-layout'));
        if ( '' === $declared ) {
            $declared = trim(SourceDom::attr($element, 'data-wp-layout'));
        }

        if ( '' !== $declared ) {
            $decoded = json_decode($declared, true);
            $type = is_array($decoded) ? (string) ($decoded['type'] ?? '') : $declared;
            if ( in_array($type, array( 'constrained', 'flex', 'flow', 'grid' ), true) ) {
                return array( 'type' => $type );
            }
        }

        $inlineStyle = strtolower(SourceDom::attr($element, 'style'));
        $mergedDeclarations = ($this->cssDeclarations)($mergedStyle);
        $inlineDeclarations = ($this->cssDeclarations)($inlineStyle);
        $display = static fn (array $declarations, string $type): bool => in_array(CssValueInspector::declared($declarations, 'display'), array( $type, 'inline-' . $type ), true);
        $vertical = static fn (array $declarations): bool => in_array(CssValueInspector::declared($declarations, 'flex-direction'), array( 'column', 'column-reverse' ), true);
        if ( $display($inlineDeclarations, 'flex') ) {
            $layout = array( 'type' => 'flex' );
            // flex-direction: column / column-reverse is a vertical main axis. A
            // core/group flex layout defaults to a horizontal Row, so the
            // orientation must be made explicit or the children render
            // side-by-side instead of stacked. Row / row-reverse / default flex
            // keeps the implicit horizontal orientation.
            if ( $vertical($inlineDeclarations) ) {
                $layout['orientation'] = 'vertical';
            }
            $justifyContent = $this->layoutJustifyContent((string) ($inlineDeclarations['justify-content'] ?? $mergedDeclarations['justify-content'] ?? ''));
            if ( '' !== $justifyContent ) {
                $layout['justifyContent'] = $justifyContent;
            }
            $flexWrap = $this->layoutFlexWrap((string) ($inlineDeclarations['flex-wrap'] ?? $mergedDeclarations['flex-wrap'] ?? ''));
            if ( '' !== $flexWrap ) {
                $layout['flexWrap'] = $flexWrap;
            }

            return $this->withRowNoWrap($element, $this->withRowCrossAxisStretch($element, $layout, $inlineDeclarations, $mergedDeclarations));
        }
        $styleDeclarations = '' !== trim($mergedStyle) ? $mergedDeclarations : $inlineDeclarations;
        if ( $display($styleDeclarations, 'flex') && ! $vertical($styleDeclarations) ) {
            if ( ! $display($inlineDeclarations, 'flex') && $this->hasOwnStyleHook($element) ) {
                return array();
            }

            return $this->withRowNoWrap($element, $this->withRowCrossAxisStretch($element, array( 'type' => 'flex' ), $inlineDeclarations, $mergedDeclarations));
        }
        if ( $display($styleDeclarations, 'grid') ) {
            // Core's grid holds on every device. A box another captured device
            // lays out differently keeps its tracks in CSS, where that device's
            // own classes and inline style replace them.
            foreach ( null === $this->deviceOverlayChanges ? array() : array( 'display', 'grid-template-columns' ) as $property ) {
                if ( ($this->deviceOverlayChanges)($element, $property) ) return array( 'type' => 'grid' );
            }
            $trackList = (string) ($mergedDeclarations['grid-template-columns'] ?? $inlineDeclarations['grid-template-columns'] ?? '');
            $minimumColumnWidth = $this->autoRepeatMinimumColumnWidth($trackList);
            if ( '' !== $minimumColumnWidth ) {
                return array( 'type' => 'grid', 'minimumColumnWidth' => $minimumColumnWidth );
            }
            $columnCount = $this->equalFlexibleTrackColumnCount($trackList);
            if ( 0 < $columnCount && ! ($this->hasConditionalGridTemplateColumns)($element) ) {
                return array( 'type' => 'grid', 'columnCount' => $columnCount );
            }
            if ( ! $display($inlineDeclarations, 'grid') && $this->hasOwnStyleHook($element) ) {
                return array();
            }

            return array( 'type' => 'grid' );
        }

        $inlineOwnsLayout = false;
        foreach (array_keys($inlineDeclarations) as $property) {
            if ('layout' === ($this->responsivePropertyFamily)($property)) {
                $inlineOwnsLayout = true;
                break;
            }
        }
        if (! $inlineOwnsLayout && ($this->hasConditionalStyleFamily)($element, 'layout')) {
            return array();
        }

        // A class name is not evidence of `display: grid`. A grid-looking token
        // (`mz_grid`, `grid-3`, `card-grid`, `features`) on a container whose
        // cascade resolves a non-grid display — or no display at all — keeps
        // the flow/default layout; the class token alone minted grid layout
        // here and squeezed full-width children into narrow columns
        // (Automattic/blocks-engine#4302). Grid layout needs cascade evidence:
        // resolved `display: grid` plus a track list core can express.
        return array();
    }

    /**
     * @return array<string, string>
     */
    private function mediaTextInlineCascadeDeclarations(string $style): array
    {
        $cascade = array();
        $order = 0;
        foreach (($this->mediaTextInlineDeclarationEntries)($style) as $entry) {
            CssCascade::apply($cascade, $entry['property'], array(
                'value' => $entry['value'],
                'important' => $entry['important'],
                'inline' => true,
                'specificity' => array( 0, 0, 0 ),
                'order' => $order,
            ));
            ++$order;
        }

        $declarations = array();
        foreach ($cascade as $property => $entry) {
            $declarations[$property] = $entry['value'] . ($entry['important'] ? ' !important' : '');
        }

        return $declarations;
    }

    /**
     * Whether an absolute box spans the full height of a fixed parent.
     *
     * @param array<string, string> $geometry
     */
    private function fillsFixedParent(DOMElement $element, array $geometry): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement || 'fixed' !== CssValueInspector::comparable(
            (string) (($this->structuralPresentationDeclarations)($parent)['position'] ?? '')
        ) ) {
            return false;
        }
        $zero = static fn (string $value): bool => 1 === preg_match('/^0(?:\.0+)?(?:px|%|r?em|v[hw])?$/', $value);

        return '100%' === CssValueInspector::declared($geometry, 'height')
            || $zero(CssValueInspector::declared($geometry, 'inset'))
            || ( $zero(CssValueInspector::declared($geometry, 'top')) && $zero(CssValueInspector::declared($geometry, 'bottom')) );
    }

    private function hasProvablePositionedAncestor(DOMElement $element): bool
    {
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( in_array(strtolower($parent->tagName), array( 'body', 'html' ), true) ) {
                return false;
            }
            // Resolve authored CSS as well as inline containing-block declarations.
            $position = CssValueInspector::comparable(
                (string) (($this->structuralPresentationDeclarations)($parent)['position'] ?? '')
            );
            if ( in_array($position, array( 'relative', 'absolute', 'fixed', 'sticky' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A viewport-wide box the source pulled back to the viewport edge itself.
     *
     * Sites that break a section out of an inset container commonly measure the
     * offset while rendering and write it onto the element, so the captured
     * document carries a pixel offset that is only true at the width it was
     * captured at. The same breakout expressed against the viewport resolves at
     * every width, so the measured offset is replaced rather than carried.
     *
     * @param array<string, string> $geometry
     * @param array<string, string> $declarations
     */
    private function isCapturedViewportWidthBreakout(DOMElement $element, array $geometry, array $declarations): bool
    {
        if ( '100vw' !== strtolower(trim((string) preg_replace('/\s+/', '', (string) ($geometry['width'] ?? '')))) ) {
            return false;
        }
        $offset = strtolower(trim((string) preg_replace(
            '/\s*!\s*important\s*$/i',
            '',
            (string) ($declarations['left'] ?? '')
        )));
        if ( 1 !== preg_match('/^-\s*(?:\d+|\d*\.\d+)(?:px|rem|em|%)$/', $offset) ) {
            return false;
        }
        $position = strtolower(trim((string) preg_replace(
            '/\s*!\s*important\s*$/i',
            '',
            (string) (($this->structuralPresentationDeclarations)($element)['position'] ?? 'static')
        )));

        return in_array($position, array( '', 'static', 'relative' ), true);
    }

    private function isNormalFlowViewportWidthGeometry(DOMElement $element, array $geometry): bool
    {
        $width = strtolower(trim((string) preg_replace('/\s+/', '', (string) ($geometry['width'] ?? ''))));
        if ( '100vw' !== $width || $this->isCappedToContainer($element) ) {
            return false;
        }

        $position = strtolower(trim((string) preg_replace(
            '/\s*!\s*important\s*$/i',
            '',
            (string) (($this->structuralPresentationDeclarations)($element)['position'] ?? 'static')
        )));

        return '' === $position || 'static' === $position;
    }

    /** A percentage max-width keeps a `100vw` box inside its container. */
    private function isCappedToContainer(DOMElement $element): bool
    {
        $maxWidth = CssValueInspector::declared(($this->structuralPresentationDeclarations)($element), 'max-width');

        return 1 === preg_match('/^(\d+|\d*\.\d+)%$/', $maxWidth, $match) && 100.0 >= (float) $match[1];
    }

    private function hasOwnStyleHook(DOMElement $element): bool
    {
        return '' !== trim(SourceDom::attr($element, 'class')) || '' !== trim(SourceDom::attr($element, 'id'));
    }

    private function layoutJustifyContent(string $value): string
    {
        $value = strtolower(trim($value));
        $map = array(
            'flex-start'    => 'left',
            'start'         => 'left',
            'left'          => 'left',
            'center'        => 'center',
            'flex-end'      => 'right',
            'end'           => 'right',
            'right'         => 'right',
            'space-between' => 'space-between',
        );

        return $map[ $value ] ?? '';
    }

    /**
     * Core's horizontal flex layout centres its items on the cross axis
     * (`.is-layout-flex{align-items:center}`) unless `verticalAlignment` says
     * otherwise. A source row's `align-items` defaults to `normal`, which for
     * flex items is `stretch`: items start at the top of the row and fill its
     * height. A row that resolves no `align-items` (or `normal`/`stretch`)
     * therefore states `verticalAlignment: stretch`, or core drops its shorter
     * items to the vertical centre (Automattic/blocks-engine#5256).
     *
     * Only rows: in a column the cross axis is horizontal and core reads
     * `verticalAlignment` as main-axis justification. A row whose alignment a
     * media query restates keeps core's default, so a generated container rule
     * cannot outrank the author's breakpoint.
     *
     * @param array<string, string> $layout
     * @param array<string, string> $inlineDeclarations
     * @param array<string, string> $mergedDeclarations
     * @return array<string, string>
     */
    private function withRowCrossAxisStretch(DOMElement $element, array $layout, array $inlineDeclarations, array $mergedDeclarations): array
    {
        $direction = CssValueInspector::comparable((string) ($inlineDeclarations['flex-direction'] ?? $mergedDeclarations['flex-direction'] ?? ''));
        if ( 'vertical' === ($layout['orientation'] ?? '') || str_starts_with($direction, 'column') ) {
            return $layout;
        }

        $alignItems = CssValueInspector::comparable((string) ($inlineDeclarations['align-items'] ?? $mergedDeclarations['align-items'] ?? ''));
        if ( '' === $alignItems ) {
            $placeItems = CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::comparable((string) ($inlineDeclarations['place-items'] ?? $mergedDeclarations['place-items'] ?? '')));
            $alignItems = (string) ($placeItems[0] ?? '');
        }
        if ( ! in_array($alignItems, array( '', 'normal', 'stretch' ), true)
            || array() !== ($this->conditionalAuthorDeclaredPropertyValues)($element, array( 'align-items', 'place-items' ))
        ) {
            return $layout;
        }

        $layout['verticalAlignment'] = 'stretch';

        return $layout;
    }

    /**
     * Core's flex layout wraps its items (`.is-layout-flex{flex-wrap:wrap}`)
     * unless `flexWrap` says `nowrap`. A source row's `flex-wrap` defaults to
     * `nowrap`, so a row that never wraps keeps its items on one line and lets
     * them shrink, while the converted row drops whole items to a second line
     * once it runs out of room (a header's menu falling under its brand on a
     * phone, Automattic/blocks-engine#7859). Such a row states `nowrap`.
     *
     * Only rows, like the cross-axis default above: a column wraps only under
     * a fixed height. A row whose source wraps at any viewport keeps core's
     * default, so a generated container rule cannot outrank the author's
     * breakpoint.
     *
     * @param array<string, string> $layout
     * @return array<string, string>
     */
    private function withRowNoWrap(DOMElement $element, array $layout): array
    {
        if ( isset($layout['flexWrap']) || 'vertical' === ($layout['orientation'] ?? '') ) {
            return $layout;
        }

        foreach ( ($this->authorDeclaredValuesAtAnyViewport)($element, array( 'flex-direction', 'flex-wrap', 'flex-flow' )) as $values ) {
            foreach ( $values as $value ) {
                if ( CssValueInspector::mayWrapOrStackFlexRow((string) $value) ) {
                    return $layout;
                }
            }
        }

        $layout['flexWrap'] = 'nowrap';

        return $layout;
    }

    private function layoutFlexWrap(string $value): string
    {
        $value = strtolower(trim($value));
        return in_array($value, array( 'wrap', 'nowrap' ), true) ? $value : '';
    }

    /**
     * A carried `grid-template-columns` value is a measurement, not authored
     * responsive CSS: it rides in on an element's inline `style` attribute
     * (see CSS_OWNED_GRID_CARRIER_PROPERTIES in HtmlCompilation), most often a
     * single viewport's resolved pixel width. Carried unconditionally, a fixed
     * track never shrinks with its container and a grid child can end up wider
     * than the container that holds it (Automattic/blocks-engine#1895,
     * Automattic/blocks-engine#1898).
     *
     * Each bare absolute-length track (`px`, `rem`, `em`, `ch`, `ex`, `cm`,
     * `mm`, `in`, `pt`, `pc`, `q`, or a viewport unit) is wrapped in
     * `min(<track>, 100%)` — the same idiom core already uses to keep a fixed
     * `minimumColumnWidth` container-safe (see autoRepeatMinimumColumnWidth()
     * below: `repeat(auto-fill, minmax(min(<width>, 100%), 1fr))`). The
     * desktop measurement is preserved up to the container's available width,
     * so nothing changes until the container is actually narrower than the
     * carried track, at which point the track — and so the grid child —
     * clamps to the container instead of overflowing it.
     *
     * Tracks that are already container- or content-relative (`fr`, `%`,
     * `auto`, `min-content`, `max-content`, `minmax(...)`, `repeat(...)`,
     * `fit-content(...)`, `calc(...)`, `var(...)`, named line groups) are left
     * untouched: they already adapt, and wrapping a `%` track in `min(x, 100%)`
     * would be a no-op at best and change intent at worst.
     */
    private function containerSafeGridTemplateColumns(string $value): string
    {
        $trimmed = trim($value);
        if (in_array(strtolower($trimmed), array( '', 'none', 'masonry', 'subgrid' ), true)) {
            return $value;
        }

        $tracks = CssValueSplitter::splitTopLevelWhitespace($trimmed);
        if (array() === $tracks) {
            return $value;
        }

        $safeTracks = array_map(static function (string $track): string {
            if (1 === preg_match(
                '/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:px|rem|em|ch|ex|cm|mm|in|pt|pc|q|vw|vh|vmin|vmax)$/i',
                $track
            )) {
                return 'min(' . $track . ', 100%)';
            }

            return $track;
        }, $tracks);

        return implode(' ', $safeTracks);
    }

    /**
     * A track list of exactly repeat(auto-fill, minmax(<width>, 1fr)) is
     * natively expressible as WordPress grid layout: core renders
     * minimumColumnWidth as repeat(auto-fill, minmax(min(<width>, 100%), 1fr)).
     *
     * auto-fit is deliberately excluded. wp-includes/block-supports/layout.php
     * hardcodes auto-fill in every branch that renders minimumColumnWidth, so
     * the attribute cannot express auto-fit at all. The two keywords differ in
     * rendered geometry — auto-fit collapses tracks left empty, auto-fill
     * retains them — so converting auto-fit would keep the empty tracks and
     * squeeze the real content into part of the measure. Like every other track
     * list WordPress cannot express (fixed counts, asymmetric tracks, nested
     * functions), auto-fit returns '' and stays under author CSS ownership.
     */
    private function autoRepeatMinimumColumnWidth(string $tracks): string
    {
        if ( 1 === preg_match('/^repeat\(\s*auto-fill\s*,\s*minmax\(\s*([0-9]*\.?[0-9]+(?:px|rem|em|ch|ex|vw|vh|vmin|vmax|%))\s*,\s*1fr\s*\)\s*\)$/i', trim($tracks), $matches)
            && 0.0 < (float) $matches[1]
        ) {
            return strtolower($matches[1]);
        }

        return '';
    }

    /**
     * A track list of exactly N equal flexible tracks — `repeat(N, 1fr)`,
     * `repeat(N, minmax(0, 1fr))`, or N space-separated `1fr` tokens — is
     * natively expressible as WordPress grid layout: core renders
     * `columnCount` as `repeat(N, minmax(0, 1fr))`
     * (wp-includes/block-supports/layout.php).
     *
     * `1fr` and `minmax(0, 1fr)` differ only when a track's own content is
     * wider than its flexible share: a bare `1fr` track can grow past that
     * share to fit oversized content, `minmax(0, 1fr)` cannot grow past it.
     * That divergence is accepted only for the three forms above, where the
     * source already declared every track identical — the same idiom core's
     * own `columnCount` rendering uses. Every other track list (mixed sizes,
     * fixed tracks, `auto`, named lines, `grid-template-areas`, a single
     * `repeat()` mixing non-1fr sizes) stays under CSS ownership.
     */
    private function equalFlexibleTrackColumnCount(string $tracks): int
    {
        $trimmed = trim($tracks);
        if ( '' === $trimmed ) {
            return 0;
        }

        if ( 1 === preg_match(
            '/^repeat\(\s*([1-9][0-9]*)\s*,\s*(?:1fr|minmax\(\s*0(?:px)?\s*,\s*1fr\s*\))\s*\)$/i',
            $trimmed,
            $matches
        ) ) {
            return (int) $matches[1];
        }

        $trackList = CssValueSplitter::splitTopLevelWhitespace($trimmed);
        if ( array() === $trackList ) {
            return 0;
        }
        foreach ( $trackList as $track ) {
            if ( '1fr' !== strtolower(trim($track)) ) {
                return 0;
            }
        }

        return count($trackList);
    }

}
