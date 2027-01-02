<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;

use function count;
use function in_array;
use function is_array;

/**
 * Source image sizing and placement: image shape declarations, the box,
 * crop and frame carriers a core/image leaf or figure needs, and whether an
 * image axis is viewport-owned.
 *
 * StyleResolver composes this class. The cascade and declaration lookups it
 * shares with StyleResolver are explicit constructor closures.
 */
final class ImageBoxResolver
{
    /** Property families (see ResponsivePropertyFamily) that shape or paint an element's own box. */
    private const BOX_FAMILIES = array(
        'margin', 'padding', 'border', 'background', 'box-shadow', 'opacity', 'filter', 'backdrop-filter', 'clip-path',
        'transform', 'rotate', 'scale', 'translate', 'position', 'top', 'right', 'bottom', 'left', 'inset', 'float',
        'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height', 'aspect-ratio', 'box-sizing',
        'overflow', 'overflow-x', 'overflow-y',
    );

    /**
     * @param Closure(): InlineGeometry $inlineGeometry
     * @param Closure(DOMElement): array<string, string> $authorStructuralDeclarations
     * @param Closure(DOMElement): array<string, string> $structuralPresentationDeclarations
     * @param Closure(DOMElement, ?array<int, string>): array<string, list<string>> $authorDeclaredValuesAtAnyViewport
     * @param Closure(DOMElement, list<string>): array<string, array<string, string>> $authoredControlPresentation
     * @param Closure(string, DOMElement, list<string>): array<string, string> $conditionedCustomProperties
     * @param Closure(array<string, string>): string $cssDeclarationString
     * @param Closure(DOMElement, list<string>): array{int, int, int} $authorNormalDeclarationSpecificity
     * @param Closure(DOMElement, list<string>): array<string, array<int, string>> $authorDeclaredPropertyValues
     * @param Closure(DOMElement): string $geometryStructuralPath
     * @param Closure(list<string>): bool $conditionsApplyAtReferenceViewport
     */
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly SourceCascade $cascade,
        private readonly AuthorViewportDeclarations $authorViewport,
        private readonly CustomPropertyResolver $customProperties,
        private readonly Closure $inlineGeometry,
        private readonly Closure $authorStructuralDeclarations,
        private readonly Closure $structuralPresentationDeclarations,
        private readonly Closure $authorDeclaredValuesAtAnyViewport,
        private readonly Closure $authoredControlPresentation,
        private readonly Closure $conditionedCustomProperties,
        private readonly Closure $cssDeclarationString,
        private readonly Closure $authorNormalDeclarationSpecificity,
        private readonly Closure $authorImportantDeclarationSpecificity,
        private readonly Closure $authorDeclaredPropertyValues,
        private readonly Closure $geometryStructuralPath,
        private readonly Closure $conditionsApplyAtReferenceViewport
    ) {
    }

    /** Restate source caption margins that differ from core/image's defaults. */
    public function imageCaptionMarginClassName(DOMElement $caption): string
    {
        $declarations = ($this->authorStructuralDeclarations)($caption);
        $margins = array('top' => '0', 'bottom' => '0');
        foreach ($declarations as $property => $value) {
            $value = trim(CssValueInspector::withoutImportant($value));
            if ('margin' === $property) {
                $sides = CssValueInspector::expandBoxShorthand($value);
                $margins = array('top' => $sides[0], 'bottom' => $sides[2]);
            } elseif (in_array($property, array('margin-top', 'margin-bottom'), true)) {
                $margins[substr($property, 7)] = $value;
            }
        }
        $restatements = array();
        foreach (array('top' => '.5em', 'bottom' => '1em') as $side => $default) {
            $value = $margins[$side];
            if (in_array($value, array('initial', 'unset', 'revert', 'revert-layer'), true)) {
                $value = '0';
            }
            $comparable = preg_replace('/^0\./', '.', CssValueInspector::comparable($value));
            if ($comparable !== $default) {
                $restatements[] = 'margin-' . $side . ':' . $value;
            }
        }
        if (array() === $restatements) {
            return '';
        }
        $className = $this->session->layoutGeometryState()->allocateCarrier(($this->geometryStructuralPath)($caption) . "\nimage-caption-margin\n" . implode(';', $restatements));
        // The figure's carrier plus the caption type outranks core's single
        // class + :where(figcaption), without !important or load-order reliance.
        $this->session->layoutGeometryState()->registerRule($className, '.' . $className . ' figcaption{' . implode(';', $restatements) . '}');
        return $className;
    }

    /**
     * Restate the inline paint and type of a figure's image or caption.
     *
     * core/image saves both parts itself, so neither can keep a source style
     * attribute. Author rules reach them by selector; only inline declarations
     * need a carrier, and those outrank any author rule that is not important.
     */
    public function figurePartInlineStyleClassName(DOMElement $part, string $partSelector): string
    {
        $restatements = array();
        foreach (SourceDeclarations::inline($part) as $property => $value) {
            if (1 !== preg_match('/^(?:color|background(?:-color|-image)?|border(?:-[a-z-]+)?|box-shadow|padding(?:-[a-z]+)?|font(?:-[a-z]+)?|line-height|letter-spacing|text-(?:align|transform|decoration|shadow)|white-space)$/', $property)) {
                continue;
            }
            $value = CssValueInspector::carriableDeclarationValue($value);
            if ('' !== $value) {
                $restatements[] = $property . ':' . $value . '!important';
            }
        }
        if (array() === $restatements) {
            return '';
        }
        $className = $this->session->layoutGeometryState()->allocateCarrier(($this->geometryStructuralPath)($part) . "\nfigure-part-inline-style\n" . implode(';', $restatements));
        $this->session->layoutGeometryState()->registerRule($className, '.' . $className . ' ' . $partSelector . '{' . implode(';', $restatements) . '}');
        return $className;
    }

    /**
     * Restate a bare block image's inline auto side margins on its figure.
     *
     * The synthetic figure takes the image's width, so the image fills it and
     * its own auto margins no longer place it on the line.
     */
    public function injectedFigureAutoMarginClassName(DOMElement $image): string
    {
        $inline = SourceDeclarations::inline($image);
        $declared = ($this->authorDeclaredPropertyValues)($image, array('display'))['display'] ?? array();
        $display = $inline['display'] ?? (array() === $declared ? '' : end($declared));
        if ('block' !== CssValueInspector::comparable($display)) {
            return '';
        }
        $sides = isset($inline['margin']) ? CssValueInspector::expandBoxShorthand(CssValueInspector::withoutImportant($inline['margin'])) : array();
        $margins = array();
        foreach (array('right' => 1, 'left' => 3) as $side => $index) {
            if ('auto' === CssValueInspector::comparable($inline['margin-' . $side] ?? $sides[$index] ?? '')) {
                $margins[] = 'margin-' . $side . ':auto';
            }
        }
        if (array() === $margins) {
            return '';
        }
        $className = $this->session->layoutGeometryState()->allocateCarrier(($this->geometryStructuralPath)($image) . "\ninjected-figure-auto-margin\n" . implode(';', $margins));
        $this->session->layoutGeometryState()->registerRule($className, ':root .' . $className . '{' . implode(';', $margins) . '}');
        return $className;
    }

    /** Carry box spacing lost on a display:contents synthetic image figure. */
    public function syntheticFlexImageBoxClassName(DOMElement $image): string
    {
        return ($this->inlineGeometry)()->syntheticFlexImageBoxClassName(
            $image,
            $this->imageAutoWidthResolvesToIntrinsicWidth($image) ? array( 'width' ) : array()
        );
    }

    /**
     * An authored `width:auto` that only restates the image's natural width.
     *
     * With no width/height attribute and no constrained height axis or ratio,
     * a replaced element's `width:auto` resolves to its intrinsic width once
     * loaded. WordPress renders the attachment's own width/height attributes,
     * which already say that width before the bitmap arrives. Restating
     * `width:auto` would override those attributes and leave a lazy image
     * without a used size (0x0) until it loads.
     */
    public function imageAutoWidthResolvesToIntrinsicWidth(DOMElement $image): bool
    {
        if ( 'img' !== strtolower($image->tagName) || $image->hasAttribute('width') || $image->hasAttribute('height') ) {
            return false;
        }
        $declarations = $this->imageShapeDeclarations($image);
        if ( ! isset($declarations['width']) || 'auto' !== CssValueInspector::comparable(CssValueInspector::withoutImportant((string) $declarations['width']['value'])) ) {
            return false;
        }
        if ( $this->imageAxisVariesByViewport($image, 'width') ) {
            return false;
        }
        foreach ( array( 'height', 'min-height', 'max-height', 'aspect-ratio' ) as $property ) {
            if ( '' !== $this->comparableImageShapeConstraintValue($declarations, $property) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Inline background declarations an `<img>` paints in its own box.
     *
     * A source image can paint its picture as an inline background over a
     * transparent placeholder `src` (an atlas or sprite photo positioned and
     * scaled into the box). The painted image and the position and size that
     * crop it belong to the image's box. core/image saves className on the
     * figure, whose box can differ from the image's (author rules size and
     * offset the leaf), so these declarations ride the leaf together rather
     * than the figure, and the background image keeps its rewritten asset URL.
     *
     * @return list<string>
     */
    public function imageLeafBackgroundProperties(DOMElement $image): array
    {
        if ( 'img' !== strtolower($image->tagName) ) {
            return array();
        }
        $declarations = SourceDeclarations::inline($image);
        $paint = ($declarations['background-image'] ?? '') . ' ' . ($declarations['background'] ?? '');
        if ( 1 !== preg_match('/\b(?:url|image-set|[a-z-]*gradient)\s*\(/i', $paint) ) {
            return array();
        }

        return array_values(array_intersect(($this->inlineGeometry)()->backgroundCarrierProperties(), array_keys($declarations)));
    }

    /**
     * Whether an out-of-flow image resolves its offsets and percentages against
     * its own link. core/image keeps that link between its figure and the
     * image, so the image is still positioned there; the figure must not take
     * the image's position, or the link's box leaves the flow with it.
     */
    public function imageIsPositionedByLink(DOMElement $image): bool
    {
        $link = $image->parentNode;
        if ( 'img' !== strtolower($image->tagName) || ! $link instanceof DOMElement || 'a' !== strtolower($link->tagName) ) {
            return false;
        }

        return 'absolute' === CssValueInspector::declared(($this->structuralPresentationDeclarations)($image), 'position')
            && in_array(CssValueInspector::declared(($this->structuralPresentationDeclarations)($link), 'position'), array( 'relative', 'absolute', 'fixed', 'sticky' ), true);
    }

    /**
     * Carry runtime-authored inline image placement on the native image leaf.
     *
     * When the image keeps its source figure, the figure block is that box,
     * not the image, so the image's own relative offsets have no other
     * carrier. A relatively positioned image (a focal-point crop that shifts
     * the image inside its clipping frame, `position:relative;top:-156px`)
     * keeps those offsets on the leaf. Without a source figure the synthetic
     * figure takes the image's positioning instead, unless the image's own
     * link positions it ({@see self::imageIsPositionedByLink()}).
     */
    public function imageLeafPlacementClassName(DOMElement $image, bool $sourceFigure = false, bool $positionedByLink = false): string
    {
        $declarations = SourceDeclarations::inline($image);
        $placement = array_merge(
            array_keys(array_filter($declarations, NativeImageLeafPresentation::isPlacementProperty(...), ARRAY_FILTER_USE_KEY)),
            $this->imageLeafBackgroundProperties($image)
        );
        if ( $positionedByLink ) {
            // The box properties already ride their own leaf carrier.
            $box = array_keys(array_filter($declarations, NativeImageLeafPresentation::isBoxProperty(...), ARRAY_FILTER_USE_KEY));
            return ($this->inlineGeometry)()->className($image, array_values(array_diff($box, $placement)), $placement, array(), false, true);
        }
        $overrides = array();
        if ( $sourceFigure ) {
            $position = CssValueInspector::declared($declarations, 'position');
            if ( '' === $position ) {
                $position = CssValueInspector::comparable((string) (($this->structuralPresentationDeclarations)($image)['position'] ?? ''));
            }
            if ( 'relative' === $position ) {
                $placement = array_merge($placement, array_keys(array_intersect_key(
                    $declarations,
                    array_flip(array( 'position', 'top', 'right', 'bottom', 'left', 'inset' ))
                )));
                $overrides = $this->fluidCropOffsets($image, $declarations);
            }
        } elseif ( 'relative' === CssValueInspector::declared($declarations, 'position')
            && array() !== ($this->authorDeclaredValuesAtAnyViewport)($image, array( 'top', 'right', 'bottom', 'left', 'inset' ))
        ) {
            // The synthetic figure takes the inline position, but a stylesheet
            // offset still reaches the image, where it needs that position too.
            $placement[] = 'position';
        }
        if ( ! $sourceFigure && isset($declarations['vertical-align']) && 'a' === strtolower($image->parentNode?->nodeName ?? '') ) {
            // An unlinked image inherits this from its figure. The link between
            // them does not pass it on.
            $placement[] = 'vertical-align';
        }
        if ( array() === $placement ) {
            return '';
        }
        return ($this->inlineGeometry)()->className($image, array_values(array_diff(array_keys($declarations), $placement)), $placement, array(), false, true, false, $overrides);
    }

    /**
     * Re-express a cover crop's captured pixel offsets for every viewport.
     *
     * A crop runtime sizes the image to cover
     * its clipping frame with viewport units (`height:max(449px, 66.64vw)`)
     * and writes the offset that centres the focal point as pixels measured
     * at the capture width (`top:-226.312px`). Those pixels are only right at
     * that width: narrower, the frame is covered horizontally and the image
     * must shift left with no vertical offset. The runtime offset is
     * `-clamp(0, focal * size - frame / 2, size - frame)`, which CSS states
     * directly with the frame as the percentage basis of `top`/`left`.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private function fluidCropOffsets(DOMElement $image, array $declarations): array
    {
        $focal = array_map('trim', explode(',', $image->getAttribute('data-image-focal-point')));
        $overrides = array();
        foreach (array( 'left' => array( 'width', 'right', 0 ), 'top' => array( 'height', 'bottom', 1 ) ) as $offset => [$size, $opposite, $axis]) {
            $value = CssValueInspector::comparable(CssValueInspector::withoutImportant((string) ($declarations[$offset] ?? '')));
            $extent = CssValueInspector::comparable(CssValueInspector::withoutImportant((string) ($declarations[$size] ?? '')));
            if (
                1 !== preg_match('/^(?:0|-?(?:\d+|\d*\.\d+)px)$/', $value)
                || 0.0 < (float) $value
                || isset($declarations[$opposite])
                || 1 !== preg_match('/\d(?:[sld]?v[whib]|[sld]?vmin|[sld]?vmax)\b/', $extent)
                || 1 !== preg_match('/^[\d\s.,+\-*\/a-z()]+$/', $extent)
                || str_contains($extent, '%')
            ) {
                continue;
            }
            $point = isset($focal[$axis]) && is_numeric($focal[$axis]) ? max(0.0, min(1.0, (float) $focal[$axis])) : 0.5;
            $point = rtrim(rtrim(number_format($point, 4, '.', ''), '0'), '.');
            $point = '' === $point ? '0' : $point;
            $overrides[$offset] = 'calc(-1 * clamp(0px, ' . $point . ' * ' . $extent . ' - 50%, ' . $extent . ' - 100%))';
        }

        return $overrides;
    }

    /**
     * A source image laid out as a flex or grid item. Its core/image figure
     * becomes `display:contents` so the image keeps that item box.
     */
    public function imageIsFlexOrGridItem(DOMElement $image): bool
    {
        $parent = $image->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }

        // An absolutely positioned child is out of flow, not a flex/grid item.
        // Its figure carries the author's positioned geometry, so it must keep
        // a real box instead of the transparent flex-item treatment.
        $position = CssValueInspector::comparable((string) (($this->structuralPresentationDeclarations)($image)['position'] ?? ''));
        if ( in_array($position, array( 'absolute', 'fixed' ), true) ) {
            return false;
        }

        // A responsive capture states each document's layout only inside its
        // media condition, so the parent is a flex item container whenever any
        // viewport says so. Where it is plain flow instead, the figure's
        // `display:contents` still leaves the image in its parent as the
        // source had it.
        $displays = ($this->authorDeclaredValuesAtAnyViewport)($parent, array( 'display' ))['display'] ?? array();
        $displays[] = (string) (($this->structuralPresentationDeclarations)($parent)['display'] ?? '');
        foreach ( $displays as $display ) {
            if ( in_array(CssValueInspector::comparable($display), array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether source conditions own this image axis. Conditional declarations
     * stay in CSS even when desktop and mobile reference samples agree.
     */
    public function imageAxisVariesByViewport(DOMElement $image, string $property): bool
    {
        // Sampling two viewports misses intermediate breakpoints and cannot
        // evaluate container/supports queries. Any conditional declaration owns
        // this axis in CSS; it must never become a native inline dimension.
        foreach ($this->conditionsRestateDeclaration($image, $property) ? array() : $this->session->sourceStyleResolutionState()->matchingRules($image, 'image-shape') as $rule) {
            if ($property === ($rule['property'] ?? '') && ! $this->ruleHoldsAtEveryViewport($rule)) return true;
        }
        $desktop = CssValueInspector::comparable(CssValueInspector::withoutImportant($this->authorViewport->reference($image, array( $property ))[$property] ?? ''));
        $mobile = CssValueInspector::comparable(CssValueInspector::withoutImportant($this->authorViewport->collapsed($image, array( $property ))[$property] ?? ''));

        return $desktop !== $mobile || $this->authorViewport->differsByCaptureDevice($image, $property);
    }

    public function hasUnconditionalDeclaration(DOMElement $image, string $property): bool
    {
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($image, 'image-shape') as $rule) {
            if ($property === ($rule['property'] ?? '') && $this->ruleHoldsAtEveryViewport($rule)) return true;
        }
        return false;
    }

    /**
     * Whether every rule for this property states the value an unconditional
     * rule states too, so its conditions change nothing (a builder's
     * `img{height:100%}` restated per breakpoint).
     */
    public function conditionsRestateDeclaration(DOMElement $image, string $property): bool
    {
        $values = array();
        $unconditional = false;
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($image, 'image-shape') as $rule) {
            if ($property !== ($rule['property'] ?? '')) continue;
            $unconditional = $unconditional || $this->ruleHoldsAtEveryViewport($rule);
            $values[CssValueInspector::comparable(CssValueInspector::withoutImportant((string) $rule['value']))] = true;
        }

        return $unconditional && 1 === count($values);
    }

    /**
     * Whether every author rule for this property, conditioned or not, states
     * a value the callback accepts.
     *
     * @param callable(string): bool $accepts Receives the comparable value.
     */
    public function everyStatedValue(DOMElement $image, string $property, callable $accepts): bool
    {
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($image, 'image-shape') as $rule) {
            if ($property === ($rule['property'] ?? '')
                && ! $accepts(CssValueInspector::comparable(CssValueInspector::withoutImportant((string) $rule['value'])))) {
                return false;
            }
        }

        return true;
    }

    /**
     * A layer, a known-true `@supports` or a media-type-only query holds at
     * every viewport, so it does not condition the axis.
     *
     * @param array<string, mixed> $rule
     */
    private function ruleHoldsAtEveryViewport(array $rule): bool
    {
        foreach ($rule['conditions'] ?? array() as $condition) {
            if (! ConditionalStyleResolver::conditionResolvesStatically($condition)) return false;
        }

        return true;
    }

    /**
     * Whether the source image's width is `auto` only because nothing sized it,
     * while its height is limited.
     *
     * WordPress adds the attachment's width and height attributes to a Media
     * Library image when it renders. The source image had none, so the browser
     * derived its width from the limited height. The added width would instead
     * be limited on its own and distort the image.
     *
     * @param array<string, array<string, mixed>> $declarations
     */
    private function imageWidthFollowsClampedHeight(DOMElement $image, array $declarations): bool
    {
        if ($image->hasAttribute('width') || isset($declarations['width'])) {
            return false;
        }
        foreach (array('height', 'max-height') as $property) {
            if ('' !== $this->comparableImageShapeConstraintValue($declarations, $property)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A source `<img>` box constrained by author CSS `min-width`/`max-width`/
     * `min-height`/`max-height` — properties core/image cannot express as a
     * native block attribute at all — or by a `width`/`height` the caller's
     * own native width/height resolution above could not carry as one.
     *
     * core/image's save() puts `className` on the generated `<figure>` — or,
     * when the source `<img>` is itself the anchor of a link, on the same
     * figure one level further out — never on the descendant `<img>` that
     * actually paints. An author class establishing this box therefore sizes
     * a box nothing renders, and the image falls back to its intrinsic
     * width/height attributes. This carries the resolved box through the
     * same be-inline-geometry primitive {@see
     * SvgMaterializer::inlineSvgImageAttributesFromMarkup()} already uses for
     * a materialized inline SVG's box (see also #1624 for the analogous
     * button-icon failure this mirrors), targeting a descendant `img`
     * selector so it reaches the `<img>` whether or not a source `<a>`
     * still sits between the figure and it.
     *
     * A `width`/`height` this resolves is a safety net only: it fires
     * exclusively when the caller's own native attribute for that axis is
     * still empty (and, for height, no native aspectRatio already implies
     * it), so an already-successful native width/height/aspectRatio/scale
     * carry is left untouched.
     *
     * `$widthResolvesToAuto`/`$heightResolvesToAuto` cover the remaining gap
     * on the free axis of a class-sized image (e.g. Tailwind's `h-10 w-auto
     * max-w-[200px]`): when {@see
     * ImageDimensionResolver::authorResolvesDimensionToAuto()} already
     * suppressed the caller's native attribute for that axis because the
     * author explicitly resolved it to `auto`, this box is the only place
     * left to say so, or the axis is left unstated and falls to whichever
     * `width`/`height` WordPress core's OWN block-library stylesheet happens
     * to declare for `.wp-block-image img` in that rendering context —
     * `width:auto` on the frontend (matching the author by accident) but
     * `width:100%` in the editor canvas (stretching the image to fill the
     * figure, then clamped by max-width instead of derived from height and
     * the intrinsic aspect ratio). Restating the author's own `auto` here
     * makes the box identical in both contexts instead of depending on which
     * context-specific core default happens to agree with it. This reuses
     * the same author-stated-auto detection the caller already ran to
     * suppress the native attribute, rather than re-deriving it from the
     * declarations a second time.
     *
     * The box also neutralizes core block-library's responsive
     * `.wp-block-image img{max-width:100%}` clamp when the source leaves
     * max-width at its initial `none` AND the width is derived -- not
     * carried --: no native width while the height is fixed or viewport-scoped, so the browser
     * sizes the width from that height through the aspect (or intrinsic)
     * ratio. There the clamp is what distorts or crops the image (issue
     * #3320); an image the source itself clamps keeps core's default.
     */
    public function imageBoxConstraintClassName(
        DOMElement $image,
        string $nativeWidth,
        string $nativeHeight,
        bool $hasNativeAspectRatio,
        bool $widthResolvesToAuto = false,
        bool $heightResolvesToAuto = false,
        ?DOMElement $figure = null
    ): string {
        $declarations = $this->imageShapeDeclarations($image);
        $box = array();
        foreach (array('width', 'min-width', 'max-width') as $property) {
            if ('width' === $property) {
                if ('' !== $nativeWidth || $this->imageAxisVariesByViewport($image, $property)) {
                    continue;
                }
                if ($this->imageAutoWidthResolvesToIntrinsicWidth($image)) {
                    // The rendered width attribute already states this box.
                    continue;
                }
                if ($widthResolvesToAuto || $this->imageWidthFollowsClampedHeight($image, $declarations)) {
                    $box['width'] = 'auto';
                    continue;
                }
            }
            $value = $this->comparableImageShapeConstraintValue($declarations, $property);
            if ('' !== $value) {
                $box[$property] = $value;
            }
        }
        foreach (array('height', 'min-height', 'max-height') as $property) {
            if ('height' === $property) {
                if ('' !== $nativeHeight || $hasNativeAspectRatio || $this->imageAxisVariesByViewport($image, $property)) {
                    continue;
                }
                if ($heightResolvesToAuto) {
                    $box['height'] = 'auto';
                    continue;
                }
            }
            $value = $this->comparableImageShapeConstraintValue($declarations, $property);
            if ('' !== $value) {
                $box[$property] = $value;
            }
        }
        // The source image's preferred ratio belongs to the painting <img>,
        // never core/image's container-wide <figure>. Native crop promotion
        // already carries it; otherwise preserve it here, including free axes.
        if (! $hasNativeAspectRatio && ($declarations['aspect-ratio']['inline'] ?? false)) {
            $aspectRatio = $this->comparableImageShapeConstraintValue($declarations, 'aspect-ratio');
            if ('' !== $aspectRatio) {
                $box['aspect-ratio'] = $aspectRatio;
            }
        }
        // Core block-library CSS clamps every image with
        // `.wp-block-image img{max-width:100%}`. That clamp assumes the source
        // clamps too. When the source's computed max-width is the initial
        // `none` -- no author rule constrains the image -- and the width is
        // not carried natively while a definite height is carried (or the
        // width is viewport-derived), the browser derives the width from
        // that height through the aspect (or intrinsic)
        // ratio, exactly as the source did; core's clamp is then the one
        // declaration that breaks the box, because it snaps the width to the
        // container while the height stays fixed, distorting or cropping the
        // image (`height:82px;width:auto;aspect-ratio:82/82;object-fit:cover`
        // in a 69px container renders 69x82 instead of the source's 82x82).
        // Restate the source's `none` on the carrier so the derived width
        // keeps overflowing the way the source let it. An image the source
        // itself clamps (an author `max-width`, or a carried width such as
        // `width:100%`) keeps core's responsive default untouched. Percentage
        // heights depend on the containing block and may become auto when
        // positioning moves to a wrapper; they must not lift the clamp.
        // A definite width the source does not clamp (a focal-point crop
        // sized `width:1440px` or `width:max(674px, 100vw)` inside a narrower
        // clipping frame), inline or, when no native width carries it, from
        // the stylesheet at both reference viewports, overflowed its
        // container the same way.
        if (
            (('' === $nativeWidth
                && (1 === preg_match('/^(?:\d+|\d*\.\d+)(?:px|em|rem|ch|ex|cap|ic|lh|rlh|cm|mm|q|in|pt|pc|[sld]?v[whib]|[sld]?vmin|[sld]?vmax)?$/i', $nativeHeight)
                    || $this->imageHasViewportDerivedWidth($image)))
                || $this->imageInlineWidthIsDefinite($declarations)
                || ('' === $nativeWidth && $this->imageCascadedWidthIsDefinite($image)))
            && ! isset($box['max-width'])
            && ! $this->imageAxisVariesByViewport($image, 'max-width')
            && $this->imageComputedMaxWidthIsNone($declarations)
        ) {
            $box['max-width'] = 'none';
        }
        $box = array_merge($box, $this->flattenedImageFrameBox($image, $figure));
        if (array() === $box) {
            return '';
        }

        // Stylesheet declarations already reach the image through projection.
        // Replaying a reference-viewport winner here would escape its layer,
        // conditions and source order. Only inline values and structural
        // defaults (properties absent from the source cascade) need a carrier.
        foreach ($box as $property => $value) {
            if (isset($declarations[$property]) && ! ($declarations[$property]['inline'] ?? false)
                && CssValueInspector::comparable((string) $declarations[$property]['value']) === CssValueInspector::comparable($value)) {
                unset($box[$property]);
            }
        }
        if (array() === $box) return '';
        ksort($box);
        $declarationList = array();
        $inlineDeclarationList = array();
        $inlineProperties = array();
        $importantInlineDeclarationList = array();
        $importantInlineProperties = array();
        // core/image's save writes `height:auto` inline whenever the block has
        // a width and no height. A height this carrier states for the same
        // image is the source's used height, so it has to outrank that inline
        // value; otherwise the image falls back to the file's aspect ratio.
        $coreWritesInlineAutoHeight = '' !== $nativeWidth && '' === $nativeHeight;
        foreach ($box as $property => $value) {
            $sourceImportant = (bool) ($declarations[$property]['important'] ?? false);
            $overridesCoreAuto = 'height' === $property && $coreWritesInlineAutoHeight
                && 'auto' !== CssValueInspector::comparable($value);
            $important = ($sourceImportant || $overridesCoreAuto) && ! CssValueInspector::isImportant($value) ? '!important' : '';
            if (($declarations[$property]['inline'] ?? false) && ! $sourceImportant) {
                $inlineDeclarationList[] = $property . ':' . $value . $important;
                $inlineProperties[] = $property;
                continue;
            }
            if (($declarations[$property]['inline'] ?? false)
                && array(0, 0, 0) !== ($this->authorImportantDeclarationSpecificity)($image, array($property))) {
                $importantInlineDeclarationList[] = $property . ':' . $value . $important;
                $importantInlineProperties[] = $property;
                continue;
            }
            $declarationList[] = $property . ':' . $value . $important;
        }
        $signature = ($this->geometryStructuralPath)($image) . "\nimage-box-constraint\n" . implode(';', array_merge($declarationList, $importantInlineDeclarationList, $inlineDeclarationList));
        $className = $this->session->layoutGeometryState()->allocateCarrier($signature);
        $rules = array() === $declarationList ? '' : '.' . $className . ' img{' . implode(';', $declarationList) . '}';
        if (array() !== $inlineDeclarationList) {
            // A source inline declaration outranks every normal author rule.
            $rules .= self::outrankingImageSelector($className, ($this->authorNormalDeclarationSpecificity)($image, $inlineProperties))
                . '{' . implode(';', $inlineDeclarationList) . '}';
        }
        if (array() !== $importantInlineDeclarationList) {
            // An inline `!important` declaration outranks every author rule,
            // `!important` ones included.
            $rules .= self::outrankingImageSelector($className, ($this->authorImportantDeclarationSpecificity)($image, $importantInlineProperties))
                . '{' . implode(';', $importantInlineDeclarationList) . '}';
        }
        $this->session->layoutGeometryState()->registerRule($className, $rules);

        return $className;
    }

    /**
     * The carrier's image selector, more specific than an author image rule.
     *
     * Projection moves an author image rule's subject onto the figure and adds
     * the leaf step (`.photo{}` becomes `.photo.wp-block-image>img`, one class
     * and one type more), so the carrier must out-specify the source rule by
     * more than that.
     *
     * @param array{int, int, int} $specificity
     */
    private static function outrankingImageSelector(string $className, array $specificity): string
    {
        [$ids, $classes] = $specificity;
        $compound = 0 < $ids
            ? '.' . $className . ':is(.' . $className . ',' . str_repeat('#' . $className, $ids + 1) . ')'
            : str_repeat('.' . $className, $classes + 1);

        return ':root ' . $compound . ' img';
    }

    /**
     * The height cap of an image whose own padding moved to its figure.
     *
     * A `border-box` cap includes the image's padding. The figure takes that
     * padding along with the author's class, and projection repeats the cap
     * on the image inside it, which would then be as tall as the whole
     * source box and overflow the figure by the padding.
     */
    public function paddedFigureImageCapClassName(DOMElement $image): string
    {
        $properties = array('max-height', 'box-sizing', 'padding', 'padding-top', 'padding-bottom', 'padding-block', 'padding-block-start', 'padding-block-end');
        $normalize = static fn (array $declarations): array => array_map(static fn (string $value): string => trim(CssValueInspector::withoutImportant($value)), $declarations);
        $box = $normalize($this->authorViewport->reference($image, $properties));
        $cap = $box['max-height'] ?? '';
        if ('border-box' !== strtolower($box['box-sizing'] ?? '') || ! self::isCarriableLength($cap)
            || $normalize($this->authorViewport->collapsed($image, $properties)) != $box
            || $this->imageAxisVariesByViewport($image, 'max-height')
            || array() === $this->paddingMovedToFigure($image)) {
            return '';
        }
        $sides = isset($box['padding']) ? CssValueInspector::expandBoxShorthand($box['padding']) : array('0', '0', '0', '0');
        $block = isset($box['padding-block']) ? CssValueInspector::expandBoxShorthand($box['padding-block']) : array($sides[0], '', $sides[2]);
        $insets = array(
            $box['padding-block-start'] ?? $box['padding-top'] ?? $block[0],
            $box['padding-block-end'] ?? $box['padding-bottom'] ?? (isset($box['padding-block']) ? $block[1] : $block[2]),
        );
        $insets = array_values(array_filter($insets, static fn (string $inset): bool => 1 !== preg_match('/^0(?:\.0+)?[a-z]*$/i', $inset)));
        if (array() === $insets || array() !== array_filter($insets, static fn (string $inset): bool => ! self::isCarriableLength($inset))) {
            return '';
        }
        $value = 'calc(' . $cap . ' - ' . implode(' - ', $insets) . ')';
        $className = $this->session->layoutGeometryState()->allocateCarrier(($this->geometryStructuralPath)($image) . "\npadded-image-cap\n" . $value);
        // Projection adds a class and the leaf step to the author's selector.
        [$ids, $classes] = ($this->authorNormalDeclarationSpecificity)($image, array('max-height'));
        $compound = 0 < $ids
            ? '.' . $className . ':is(.' . $className . ',' . str_repeat('#' . $className, $ids + 1) . ')'
            : str_repeat('.' . $className, $classes + 1);
        $this->session->layoutGeometryState()->registerRule($className, ':root ' . $compound . ' img{max-height:' . $value . '}');

        return $className;
    }

    /** @return list<string> Selectors whose padding follows the image's class to its figure; a bare `img` rule stays on the image. */
    private function paddingMovedToFigure(DOMElement $image): array
    {
        $state = $this->session->sourceStyleResolutionState();
        $moved = array();
        foreach ($state->matchingRules($image, 'static-conditional') as $rule) {
            if (array() === preg_grep('/^padding(?:-|$)/', array_map(strval(...), array_keys($rule['declarations'] ?? array())))) {
                continue;
            }
            $parsed = $state->parsedSelector((string) $rule['selector']);
            if (CssSelectorCompoundInspector::isBareImageSubject(CssSelectorCompoundInspector::rightmost($parsed['compounds'] ?? array()))) {
                return array();
            }
            $moved[] = (string) $rule['selector'];
        }

        return $moved;
    }

    private static function isCarriableLength(string $value): bool
    {
        return '' !== $value && 1 === preg_match('/^(?:\d*\.?\d+[a-z]+|(?:calc|min|max|clamp|var)\([^{}<>;%]*\))$/i', $value);
    }

    /**
     * Image lowering removes the frame between a source figure and its image.
     * Preserve its overflow on the replacement figure, including conditional
     * rules: this is a source sizing constraint, not a default for all grids.
     */
    public function flattenedImageFrameOverflowClassName(DOMElement $image, ?DOMElement $figure): string
    {
        $frame = $image->parentNode;
        if (! $figure instanceof DOMElement || ! $frame instanceof DOMElement
            || $frame->isSameNode($figure) || ! $frame->parentNode?->isSameNode($figure)) {
            return '';
        }
        $properties = array('overflow', 'overflow-x', 'overflow-y');
        $groups = ($this->authoredControlPresentation)($frame, $properties);
        if (array() === array_filter($groups)) return '';
        $className = $this->session->layoutGeometryState()->allocateCarrier(
            'flattened-image-frame-overflow:' . ($frame->getNodePath() ?? '') . serialize($groups)
        );
        $this->session->layoutGeometryState()->registerRule($className, $this->restatedBoxRules('.' . $className, $frame, $groups));
        return $className;
    }

    /**
     * The figure carrier that makes the link inside a core/image the box of a
     * source mat (`a.frame > div.mat > img` lowered as `figure.frame > a.mat >
     * img`): the mat's clip, ratio, corners and paint stay on a box of its own
     * between the frame and the image, where the source draws them. Core lays
     * the link out inline-block, engine support makes a propagated link
     * box-less with the figure's corners, and rules that reach the source link
     * by tag (`a{padding}`) still match the moved one while the figure already
     * carries them, so the box is restated above all of these.
     *
     * @param list<string> $properties The mat declarations the link's box carries.
     */
    public function imageMatLinkClassName(DOMElement $mat, DOMElement $link, array $properties): string
    {
        $groups = ($this->authoredControlPresentation)($mat, $properties);
        $groups[''] = array_merge(
            array_fill_keys($this->boxFamiliesReachingUnnamedLink($link), 'initial'),
            array('display' => 'block', 'border-radius' => '0'),
            $groups[''] ?? array()
        );
        $geometry = $this->session->layoutGeometryState();
        $className = $geometry->allocateCarrier('image-mat-link:' . ($mat->getNodePath() ?? '') . serialize($groups));
        $geometry->registerRule($className, $this->restatedBoxRules(':root figure.' . $className . '>a', $mat, $groups, true));

        return $className;
    }

    /**
     * Box property families that author rules, in any viewport or state, give
     * this link without naming its class or id: the ones that follow the
     * `<a>` when its identity moves to another element.
     *
     * @return list<string>
     */
    private function boxFamiliesReachingUnnamedLink(DOMElement $link): array
    {
        $author = $this->session->authorStyleAnalysis();
        $families = array();
        foreach ($author->styleRules() as $rule) {
            $reached = array_intersect(array_map(ResponsivePropertyFamily::of(...), array_keys($rule['declarations'] ?? array())), self::BOX_FAMILIES);
            if (array() === $reached) continue;
            foreach ($rule['selectors'] ?? array() as $record) {
                $parsed = $record['parsed'] ?? array();
                $compounds = $parsed['compounds'] ?? array();
                $subject = end($compounds);
                if (! is_array($subject) || array() !== ($subject['classes'] ?? array()) || array() !== ($subject['ids'] ?? array())) continue;
                if ($author->selectorMatchCache()->matches($link, (string) ($record['selector'] ?? ''), $parsed, true)['matches']) {
                    $families += array_fill_keys($reached, true);
                    break;
                }
            }
        }

        return array_keys($families);
    }

    /**
     * Restate a removed or moved box's authored declarations on a selector,
     * keeping each value under the conditions it was authored in.
     *
     * @param array<string, array<string, string>> $groups Result of authoredControlPresentation().
     */
    private function restatedBoxRules(string $selector, DOMElement $box, array $groups, bool $important = false): string
    {
        $rules = '';
        foreach ($groups as $conditions => $values) {
            if (array() === $values) continue;
            $stack = '' === $conditions ? array() : explode('{', $conditions);
            foreach ($values as $property => $value) {
                $value = $this->customProperties->expand($value, ($this->conditionedCustomProperties)($value, $box, $stack));
                $values[$property] = $important ? CssValueInspector::withoutImportant($value) . '!important' : $value;
            }
            $rule = $selector . '{' . ($this->cssDeclarationString)($values) . '}';
            foreach (array_reverse($stack) as $condition) {
                $rule = $condition . '{' . $rule . '}';
            }
            $rules .= $rule;
        }

        return $rules;
    }

    /**
     * A collapsed media frame is the image's reference box, not the figure's:
     * putting its ratio on the figure would include the caption in the crop.
     * For a filling image the same box can live on the replaced element. Its
     * padding/background form the frame and object-fit paints in the content
     * box (including the centering of a flex frame), without changing save HTML.
     * Native image emission also uses this result to leave height to the frame:
     * the source percentage refers to the removed wrapper, not the figure.
     *
     * @return array<string, string>
     */
    public function flattenedImageFrameBox(DOMElement $image, ?DOMElement $figure): array
    {
        $frame = $image->parentNode;
        if (! $figure instanceof DOMElement || ! $frame instanceof DOMElement
            || ($frame !== $figure && $frame->parentNode !== $figure) || 'div' !== strtolower($frame->tagName)) {
            return array();
        }
        $fill = $this->authorViewport->reference($image, array('width', 'height'));
        if ('100%' !== ($fill['width'] ?? '') || '100%' !== ($fill['height'] ?? '')) {
            return array();
        }
        $properties = array('position', 'aspect-ratio', 'overflow', 'overflow-x', 'overflow-y', 'box-sizing', 'background', 'background-color',
            'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left');
        $box = $this->authorViewport->reference($frame, $properties);
        if (isset($box['padding'])) {
            foreach (CssValueInspector::expandBoxShorthand($box['padding']) as $side => $value) {
                $box['padding-' . array('top', 'right', 'bottom', 'left')[$side]] ??= $value;
            }
            unset($box['padding']);
        }
        // A percentage padding frame is the same ratio box, with its image
        // taken out of flow. Move the ratio onto the image and restore flow.
        if (! isset($box['aspect-ratio']) && 'relative' === ($box['position'] ?? '')
            && 'hidden' === ($box['overflow'] ?? '')
            && preg_match('/^([0-9.]+)%$/', $box['padding-bottom'] ?? '', $ratio)
            && (float) $ratio[1] > 0
            && 'absolute' === ($this->authorViewport->reference($image, array('position'))['position'] ?? '')) {
            $box['aspect-ratio'] = '100 / ' . $ratio[1];
            unset($box['padding-bottom']);
            $box['position'] = 'static !important';
        } else {
            unset($box['position']);
        }
        if (($frame === $figure && ! isset($box['position']))
            || ! isset($box['aspect-ratio']) || ! preg_match('#^[0-9.]+\s*(?:/\s*[0-9.]+)?$#', $box['aspect-ratio'])) {
            return array();
        }
        // A content-box frame's auto width excludes its padding. Reproduce
        // that used width rather than adding padding outside a 100% image.
        $box['width'] = '100%';
        if ('border-box' !== ($box['box-sizing'] ?? 'content-box')) {
            $box['box-sizing'] = 'content-box';
            $box['width'] = 'calc(100% - ' . ($box['padding-left'] ?? '0px') . ' - ' . ($box['padding-right'] ?? '0px') . ')';
        }
        $box['height'] = 'auto';
        $box['display'] = 'block';
        return $box;
    }

    /**
     * A responsive height cannot be carried as one native block attribute.
     * It still derives an auto width in the browser, including a percentage
     * height supplied by a definite wrapper. Read the same resolved viewport
     * cascades that kept that height out of the native attributes; do not pin
     * either dimension to a reference viewport's value.
     */
    private function imageHasViewportDerivedWidth(DOMElement $image): bool
    {
        if (! $this->imageAxisVariesByViewport($image, 'height')) {
            return false;
        }
        foreach (array(
            $this->authorViewport->reference($image, array('width', 'height')),
            $this->authorViewport->collapsed($image, array('width', 'height')),
        ) as $declarations) {
            $width = CssValueInspector::comparable(CssValueInspector::withoutImportant($this->customProperties->resolveCascaded($declarations['width'] ?? '', $image)));
            $height = CssValueInspector::comparable(CssValueInspector::withoutImportant($this->customProperties->resolveCascaded($declarations['height'] ?? '', $image)));
            if ('auto' === $width && '' !== $height
                && ! in_array($height, array('auto', 'initial', 'unset', 'inherit', 'revert', 'revert-layer'), true)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a responsive image relies on its candidate's density-corrected size. */
    public function responsiveImageUsesSourceSize(DOMElement $image): bool
    {
        if ('img' !== strtolower($image->tagName) || $image->hasAttribute('width') || $image->hasAttribute('height')) {
            return false;
        }
        $candidates = SrcsetParser::parse(SourceDom::attr($image, 'srcset'));
        foreach ($candidates as $candidate) {
            if (! preg_match('/^[1-9][0-9]*w$/', $candidate['descriptor'])) {
                return false;
            }
        }

        return array() !== $candidates;
    }

    /** Preserve source overflow on responsive media emitted without a figure. */
    public function responsiveImageOverflowClassName(DOMElement $image): string
    {
        if ('img' !== strtolower($image->tagName)
            || ! $this->imageHasViewportDerivedWidth($image)
            || $this->imageAxisVariesByViewport($image, 'max-width')
            || ! $this->imageComputedMaxWidthIsNone($this->imageShapeDeclarations($image))) {
            return '';
        }

        $className = $this->session->layoutGeometryState()->allocateCarrier(($this->geometryStructuralPath)($image) . "\nresponsive-image-overflow");
        $this->session->layoutGeometryState()->registerRule($className, 'img.' . $className . '{max-width:none!important}');
        return $className;
    }

    /**
     * Whether the image's winning width is an inline definite length that
     * does not depend on its container (`1440px`, `max(674px, 100vw)`).
     *
     * @param array<string, array<string, mixed>> $declarations
     */
    private function imageInlineWidthIsDefinite(array $declarations): bool
    {
        return ($declarations['width']['inline'] ?? false)
            && self::isContainerIndependentLength((string) ($declarations['width']['value'] ?? ''));
    }

    /**
     * Whether the image's winning width, from any rule, is a definite length
     * that does not depend on its container at both reference viewports.
     */
    private function imageCascadedWidthIsDefinite(DOMElement $image): bool
    {
        foreach (array(
            $this->authorViewport->reference($image, array('width')),
            $this->authorViewport->collapsed($image, array('width')),
        ) as $declarations) {
            if (! self::isContainerIndependentLength($this->customProperties->resolveCascaded($declarations['width'] ?? '', $image))) {
                return false;
            }
        }

        return true;
    }

    private static function isContainerIndependentLength(string $value): bool
    {
        $value = CssValueInspector::comparable(CssValueInspector::withoutImportant($value));

        return '' !== $value
            && ! str_contains($value, '%')
            && ! str_contains($value, 'var(')
            && 1 === preg_match('/^(?:(?:\d+|\d*\.\d+)(?:px|[sld]?v[whib]|[sld]?vmin|[sld]?vmax)|(?:max|min|clamp|calc)\([\d\s.,+\-*\/a-z()]*\))$/', $value)
            && 1 === preg_match('/\d/', $value);
    }

    /** Whether the cascade leaves this image's max-width at its initial `none`. */
    private function imageComputedMaxWidthIsNone(array $declarations): bool
    {
        $value = strtolower(trim(CssValueInspector::withoutImportant((string) ($declarations['max-width']['value'] ?? ''))));

        return '' === $value || 'none' === $value;
    }

    /**
     * `auto` (and the keywords that compute to it) stays excluded here even
     * though {@see imageBoxConstraintClassName()} now carries an author-
     * stated `auto` explicitly on the `width`/`height` axis itself: for
     * `min-width`/`max-width`/`min-height`/`max-height` an `auto` is simply
     * the property's own initial value, i.e. "no constraint on this axis",
     * not a carryable instruction the way a plain axis's `auto` is. Kept
     * excluded for `width`/`height` too, since that case is handled by the
     * caller passing `$widthResolvesToAuto`/`$heightResolvesToAuto` instead
     * of this generic value comparison — {@see
     * ImageDimensionResolver::authorResolvesDimensionToAuto()} is the single
     * place that decides an axis is author-stated `auto`.
     *
     * @param array<string, array<string, mixed>> $declarations
     */
    private function comparableImageShapeConstraintValue(array $declarations, string $property): string
    {
        $value = trim(CssValueInspector::withoutImportant((string) ($declarations[$property]['value'] ?? '')));
        if (
            '' === $value
            || in_array(strtolower($value), array('auto', 'inherit', 'initial', 'unset', 'revert', 'revert-layer', 'none'), true)
            || preg_match('~[{}<>;]|/\*~', $value)
        ) {
            return '';
        }

        return $value;
    }

    /**
     * A bare source <img> serializes inside a generated
     * <figure class="wp-block-image">. An authored percentage height on the
     * image then resolves against that auto-height figure instead of the
     * source container and collapses the image to its intrinsic ratio. Carry
     * height:100% on the injected figure so authored percentage sizing keeps
     * resolving against the original container box. When the container height
     * is auto the figure percentage computes back to auto. Responsive heights
     * instead belong to the projected author cascade, without this carry.
     *
     * An image the source links adds a second injected box to that same chain:
     * core/image serializes it as <figure><a><img></a></figure>, and that <a>
     * is an inline-level, auto-height element the source never had. Carrying
     * the height only as far as the figure leaves the authored percentage
     * resolving against the link instead, so the image still collapses to its
     * intrinsic ratio while the identical unlinked image renders correctly.
     * Restate the fill on the injected link so the chain reaches the image
     * unbroken. The link box is generated, not authored, so sizing it overrides
     * nothing the source said.
     */
    public function injectedFigureHeightClassName(DOMElement $image): string
    {
        if ( ! $this->authorStylesDriveImageHeight($image)
            || $this->imageAxisVariesByViewport($image, 'height') ) {
            // Responsive figure geometry is already owned by the projected
            // author rules. A permanent important fill would override them.
            return '';
        }

        return $this->figureHeightCarrier($image, true);
    }

    /**
     * The classes of a figure that took its frame's place, and its height with
     * it: {@see injectedFigureHeightClassName()} filled that frame, and would
     * now beat its height. The link inside still fills the figure.
     *
     * @param list<string> $classes
     * @return list<string>
     */
    public function withoutInjectedFigureHeight(array $classes, DOMElement $image): array
    {
        $carrier = $this->injectedFigureHeightClassName($image);
        if ( '' === $carrier || ! in_array($carrier, $classes, true) ) {
            return $classes;
        }
        $link = $this->figureHeightCarrier($image, false);

        return array_values(array_filter(array_map(static fn (string $class): string => $class === $carrier ? $link : $class, $classes)));
    }

    private function figureHeightCarrier(DOMElement $image, bool $fillsFrame): string
    {
        $rule = 'height:100% !important';
        $linkRule = $this->hasAncestorLink($image) && ! $this->authorStylesDriveImageBox($this->imageLinkAncestor($image))
            ? '>a{display:block !important;width:100% !important;' . $rule . '}'
            : '';
        if ( ! $fillsFrame && '' === $linkRule ) {
            return '';
        }
        $figureRule = $fillsFrame ? $rule : '';
        $className = $this->session->layoutGeometryState()->allocateCarrier('figure-height' . "\n" . ($this->geometryStructuralPath)($image) . "\n" . $figureRule . $linkRule);
        $this->session->layoutGeometryState()->registerRule(
            $className,
            ('' === $figureRule ? '' : '.' . $className . '{' . $figureRule . '}') . ('' === $linkRule ? '' : '.' . $className . $linkRule)
        );

        return $className;
    }

    /**
     * Whether a source ancestor link can reach this image, and therefore
     * whether the generated block can carry one. core/image only ever emits
     * its link anchor around the <img>, so no other element can appear in
     * between.
     */
    private function hasAncestorLink(DOMElement $element): bool
    {
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( 'a' === strtolower($ancestor->tagName) ) {
                return true;
            }
        }

        return false;
    }

    /** The nearest source ancestor anchor of an image, the anchor core/image rebuilds as its link. */
    private function imageLinkAncestor(DOMElement $image): ?DOMElement
    {
        for ( $ancestor = $image->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( 'a' === strtolower($ancestor->tagName) ) {
                return $ancestor;
            }
        }

        return null;
    }

    /**
     * Whether author stylesheet rules size this element's box: they declare
     * `width` or `height` on it, so the box survives the conversion and keeps
     * sizing the element in the rebuilt markup. Such a box is authored, not
     * generated, so a generated fill must not rest over it (the inline
     * geometry carrier's premise in reverse).
     */
    private function authorStylesDriveImageBox(DOMElement $element): bool
    {
        $declared = ($this->authorDeclaredPropertyValues)($element, array( 'width', 'height' ));

        foreach ( $declared as $values ) {
            foreach ( $values as $value ) {
                $value = strtolower(trim(CssValueInspector::withoutImportant((string) $value)));
                if ( '' !== $value && ! in_array($value, array( 'auto', 'initial', 'unset', 'revert', 'revert-layer' ), true) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function authorStylesDriveImageHeight(DOMElement $image): bool
    {
        $declarations = ($this->structuralPresentationDeclarations)($image);
        foreach ( array( 'height', 'min-height' ) as $property ) {
            if ( $this->isCssPercentageValue((string) ($declarations[$property] ?? '')) ) {
                return true;
            }
        }

        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($image, 'conditional') as $rule ) {
            foreach ( array( 'height', 'min-height' ) as $property ) {
                if ( $this->isCssPercentageValue((string) ($rule['declarations'][$property] ?? '')) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isCssPercentageValue(string $value): bool
    {
        $value = trim(preg_replace('/\s*!\s*important\s*$/i', '', $value) ?? $value);

        return 1 === preg_match('/^\d+(?:\.\d+)?%$/', $value);
    }

    /**
     * Image box and crop declarations, with logical sizes (`inline-size`,
     * `block-size` and their min/max forms) read as the physical axis they
     * size in horizontal writing: `.frame img{block-size:100%}` fills the
     * frame's height exactly as `height:100%` would.
     *
     * @return list<array{property: string, value: string}>
     */
    public function imageShapeDeclarationEntries(string $style): array
    {
        $entries = array();
        foreach (CssRuleAnalyzer::declarationList($style) as ['name' => $property, 'value' => $value]) {
            $value = preg_replace('/\s+/', ' ', $value) ?? $value;
            $property = (string) preg_replace(array('/^((?:min-|max-)?)inline-size$/', '/^((?:min-|max-)?)block-size$/'), array('$1width', '$1height'), $property);
            if (in_array($property, array('width', 'height', 'min-width', 'max-width', 'min-height', 'max-height', 'aspect-ratio', 'object-fit', 'object-position'), true) && '' !== $value) {
                $entries[] = array('property' => $property, 'value' => $value);
            }
        }

        return $entries;
    }

    /** Resolve image box and crop declarations at the desktop reference viewport. */
    public function imageShapeDeclarations(DOMElement $element): array
    {
        $facts = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($element, 'image-shape') as $rule) {
            if (!($this->conditionsApplyAtReferenceViewport)($rule['conditions'])) continue;
            CssCascade::apply($facts, $rule['property'], array(
                'value' => $rule['value'],
                'important' => CssValueInspector::isImportant($rule['value']),
                'specificity' => $this->cascade->specificity($rule['selector']), 'order' => $rule['order'], 'inline' => false, 'layer' => $rule['layer'] ?? null, 'conditions' => $rule['conditions'],
                'selector' => $rule['selector'],
            ));
        }
        foreach ($this->imageShapeDeclarationEntries(SourceDom::attr($element, 'style')) as $order => $entry) {
            CssCascade::apply($facts, $entry['property'], array(
                'value' => $entry['value'], 'important' => CssValueInspector::isImportant($entry['value']), 'conditions' => array(),
                'specificity' => array(PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX), 'order' => PHP_INT_MAX - 1000 + $order, 'inline' => true, 'layer' => null,
            ));
        }
        return $facts;
    }
}
