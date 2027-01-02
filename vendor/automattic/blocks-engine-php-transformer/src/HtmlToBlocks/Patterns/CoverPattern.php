<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorLayoutOwnership;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\BackgroundImageExtractor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use Throwable;

/**
 * Recognizes background-image hero containers and emits core/cover blocks.
 *
 * Gate decision tree:
 *
 * style = mergedPresentationStyle(element)
 * |
 * +-- background URL? -------- no --> null
 * |
 * +-- hero sized? ------------ no --> null
 * |
 * +-- repeating background? -- yes -> null
 * |
 * +-- convert children once
 * |
 * +-- text-bearing block? ---- no --> null
 * |
 * `-- core/cover
 */
final class CoverPattern implements PatternRecognizerInterface
{
    use PatternGateHelpersTrait;

    public const CONSUMED_BACKGROUND_CLASS = 'blocks-engine-cover-consumed-background';
    /** A hero painted by its inline style: only the padding its author declared applies. */
    public const SOURCE_PADDING_CLASS = 'blocks-engine-cover-source-padding';
    /** A column hero: the inner container and wrapper group fill it to project main-axis alignment. */
    public const FILL_CLASS = 'blocks-engine-cover-fill';
    /** A flex/grid hero with an authored gap: the wrapper group lays out its children with that gap. */
    public const GAP_CLASS = 'blocks-engine-cover-gap';
    /** The group a flex/grid hero lays its children out in: the engine's own box, not a source child. */
    public const LAYOUT_CLASS = 'blocks-engine-cover-layout';
    /**
     * Prefix of the class carrying a source child's stacking order onto the
     * inner container (`blocks-engine-cover-stack-<z-index>`).
     */
    public const STACK_CLASS_PREFIX = 'blocks-engine-cover-stack-';
    /**
     * A hero with no min-height of its own, whether its content, an
     * aspect-ratio or a height sizes it: core's default cover min-height must
     * not floor it.
     */
    public const SOURCE_SIZED_CLASS = 'blocks-engine-cover-source-sized';
    /**
     * A hero in block flow that its content alone sizes: core's flex box would
     * hold the margins of its first and last child, which collapse through it.
     */
    public const BLOCK_FLOW_CLASS = 'blocks-engine-cover-block-flow';
    /**
     * A hero that declares no colour of its own at any viewport inherits its
     * text colour: core's default white cover text must not replace it.
     */
    public const INHERIT_COLOR_CLASS = 'blocks-engine-cover-inherit-color';
    /**
     * A hero whose source generates a ::before/::after box: its background
     * media (image, video, overlay) must paint beneath that generated content.
     */
    public const UNDER_GENERATED_CONTENT_CLASS = 'blocks-engine-cover-under-generated-content';

    private CoverStyleResolver $styleResolver;
    private BackgroundImageExtractor $backgroundImageExtractor;

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock
    )
    {
        $this->styleResolver = new CoverStyleResolver();
        $this->backgroundImageExtractor = new BackgroundImageExtractor();
    }

    public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        $converter = $context->recursiveConverter();
        $media = $context->mediaContext();
        if ( null === $converter || null === $media ) {
            return null;
        }

        $fallbacks = array();
        $block = $this->match(
            $element,
            $fallbacks,
            array($converter, 'children'),
            $context->presentationAttributes(...),
            $media->coverStyle(...),
            SourceDom::htmlAttributes(...),
            $media->resolveImageUrl(...),
            $this->createBlock->createBlock(...),
            $media->hasConditionalMinHeight(...),
            $media->presentationDeclarations(...),
            $media->isSizedWithoutMinHeight(...),
            $media->paintDeclarations(...)
        );

        return null === $block ? null : new PatternRecognitionResult($block, $fallbacks);
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @param callable(DOMElement, array<int, array<string, mixed>>&, bool): array<int, array<string, mixed>> $convertChildren
     * @param callable(DOMElement, array<int, string>): array<string, mixed> $presentationAttributes
     * @param callable(DOMElement): string $mergedPresentationStyle
     * @param callable(DOMElement): array<string, string> $htmlAttributes
     * @param callable(string): string $resolveAssetUrl
     * @param callable(string, array<string, mixed>, array<int, array<string, mixed>>, DOMElement|null): array<string, mixed> $createBlock
     * @param (callable(DOMElement, string=): bool)|null $hasConditionalMinHeight
     * @param (callable(DOMElement): array<string, string>)|null $presentationDeclarations
     * @param (callable(DOMElement): bool)|null $isSizedWithoutMinHeight
     * @param (callable(DOMElement): array<string, string>)|null $paintDeclarations
     * @return array<string, mixed>|null
     */
    public function match(
        DOMElement $element,
        array &$fallbacks,
        callable $convertChildren,
        callable $presentationAttributes,
        callable $mergedPresentationStyle,
        callable $htmlAttributes,
        callable $resolveAssetUrl,
        callable $createBlock,
        ?callable $hasConditionalMinHeight = null,
        ?callable $presentationDeclarations = null,
        ?callable $isSizedWithoutMinHeight = null,
        ?callable $paintDeclarations = null
    ): ?array {
        try {
            $style = $mergedPresentationStyle($element);
        } catch ( Throwable ) {
            return null;
        }

        $backgroundUrl = '';
        try {
            if ( null !== $this->styleRejectionGate($style, $backgroundUrl) ) {
                return null;
            }
            if ( null !== $this->columnsRejectionGate($element, $style, $presentationDeclarations) ) {
                return null;
            }
        } catch ( Throwable ) {
            return null;
        }

        $localFallbacks = array();
        try {
            $children = $convertChildren($element, $localFallbacks, true);
        } catch ( Throwable ) {
            return null;
        }

        // An empty full-bleed first child that only tints the photo is the
        // cover's own overlay: inside the inner container it would tint just
        // the content box, so it becomes the cover's dim instead. A hero that
        // paints its own overlay keeps the layer: the cover has one overlay.
        $overlayLayer = $this->heroPaintsOverlay($style) ? null : $this->overlayLayer($element, $paintDeclarations, $hasConditionalMinHeight);
        // One block per source child ties the first block to the layer.
        if ( null !== $overlayLayer && count($children) === SourceDom::childElementCount($element) && $this->isEmptyGroup($children[0] ?? null) ) {
            array_shift($children);
        } else {
            $overlayLayer = null;
        }

        if ( null !== $this->navigationRejectionGate($children) ) {
            return null;
        }

        if ( null !== $this->textRejectionGate(array() !== $children && $this->containsTextBearingBlock($children)) ) {
            return null;
        }

        $minHeight = null;
        try {
            $minHeight = $this->styleResolver->minHeightFromStyle($style);
        } catch ( Throwable ) {
            $minHeight = null;
        }

        // A definite source height (fixed `height`, no `min-height`) fixes the
        // hero box: core sizes wp-block-cover__image-background to the wrapper
        // and already clips overflow, so the cover must keep that fixed box or
        // in-flow overlay content grows the hero past the source section and
        // pushes the following sections down. The height rides the generated
        // geometry carrier (className + authored stylesheet), the one channel
        // core/cover's save() round-trips verbatim — an inline wrapper height
        // would diverge from save() and flag the block for editor recovery.
        $inlineHeight = strtolower(trim((string) ($this->styleResolver->declarations(SourceDom::attr($element, 'style'))['height'] ?? '')));
        $heightIsAuto = 'auto' === $inlineHeight;
        $excludedProperties = array( 'background', 'background-image', 'background-size', 'background-position', 'background-repeat', 'min-height' );
        if ( ! $heightIsAuto && ( null === $minHeight || empty($minHeight['definite']) ) ) {
            $excludedProperties[] = 'height';
        }
        try {
            $attrs = $presentationAttributes($element, $excludedProperties);
        } catch ( Throwable ) {
            $attrs = array();
        }
        unset($attrs['layout']);
        // The cover now owns every background layer (url, overlay, gradient).
        // A stylesheet-painted background stays reachable through the source
        // classes the wrapper keeps, so it must stop painting under the cover
        // image; an inline background is dropped with the inline style.
        $inlineDeclarations = $this->styleResolver->declarations(SourceDom::attr($element, 'style'));
        $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' '
            . (isset($inlineDeclarations['background']) || isset($inlineDeclarations['background-image']) ? self::SOURCE_PADDING_CLASS : self::CONSUMED_BACKGROUND_CLASS));
        $this->removeConsumedDimensions($attrs);
        $declarations = $this->layoutDeclarations($element, $style, $presentationDeclarations);
        $display = CssValueInspector::declared($declarations, 'display');
        $ownsLayout = in_array($display, array( 'flex', 'grid' ), true);
        // A block-level hero whose sole child fills it (height:100%) and is
        // itself the flex/grid box positions the content on that child's
        // behalf, so the child's alignment becomes the cover's position.
        $alignment = $ownsLayout ? $declarations : $this->fillingChildAlignment($element, $presentationDeclarations);
        if ( null !== $alignment ) {
            $alignDisplay = CssValueInspector::declared($alignment, 'display');
            $column = 'grid' === $alignDisplay || 'column' === CssValueInspector::declared($alignment, 'flex-direction');
            $align = CssValueInspector::declared($alignment, 'align-items') ?: 'stretch';
            $justify = CssValueInspector::declared($alignment, 'justify-content') ?: 'normal';
            $vertical = 'flex' === $alignDisplay && $column ? $justify : $align;
            $horizontal = 'flex' === $alignDisplay && $column ? $align : $justify;
            // A stacked hero whose inline axis stretches (column flex cross
            // axis, grid track) gives its content the full hero width. Core
            // shrinks the inner container to its content for any left/right
            // position, so keep the inline token centered (full-width inner
            // container) and stretch the stacked children instead.
            $fillsInline = $column && in_array(CssValueInspector::comparable($horizontal), array( 'normal', 'stretch' ), true);
            $horizontalToken = $fillsInline ? 'center' : $this->positionToken($horizontal, 'left', 'right');
            $attrs['contentPosition'] = $this->positionToken($vertical, 'top', 'bottom') . ' ' . $horizontalToken;
            // Covers add padding by default; an unpadded source side must
            // remain so. A padded side missing from the attributes is owned by
            // the author stylesheet (it varies by breakpoint), so an inline
            // zero would override it at every width.
            foreach ( $this->unpaddedSides($declarations) as $side ) {
                $attrs['style']['spacing']['padding'][$side] ??= '0';
            }
        }
        if ( $ownsLayout ) {
            $layout = array(
                'type' => 'flex',
                'orientation' => $column ? 'vertical' : 'horizontal',
                'flexWrap' => 'nowrap',
                'justifyContent' => $fillsInline ? 'stretch' : $horizontalToken,
                'verticalAlignment' => $this->positionToken($vertical, 'top', 'bottom'),
            );
            // Flex items retain UA/authored margins rather than Core's layout
            // resets, just like a plain source stack. Keep the default gap at
            // zero; an authored gap is inherited below.
            $groupAttrs = AuthorLayoutOwnership::withCssOwnedFlow(array('className' => self::LAYOUT_CLASS, 'layout' => $layout));
            $children = array($createBlock('core/group', $groupAttrs, $children, null));
            // The stacked children are laid out by the wrapper group inside
            // the inner container, not by the cover wrapper that keeps the
            // authored gap; the group inherits it at every breakpoint.
            if ( array() !== array_intersect_key($declarations, array_flip(array( 'gap', 'row-gap', 'column-gap' ))) ) {
                $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . self::GAP_CLASS);
            }
            // Source CSS may align the cover itself, but the wrapper group
            // owns the children. Give it the available height so its native
            // verticalAlignment can position them on the source main axis.
            if ( 'flex' === $display && $column ) {
                $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . self::FILL_CLASS);
            }
        }

        // A source child stacked above an authored ::before/::after overlay of
        // the container (`z-index` on a grid/flex item or positioned child)
        // is now nested in the inner container (z-index:auto), so the overlay
        // would paint over it. Carry the child's stacking order onto the
        // inner container, the wrapper that is now the cover's in-flow child.
        if ( null !== $presentationDeclarations ) {
            $stackOrder = $this->childStackOrder($element, $presentationDeclarations, in_array($display, array( 'flex', 'grid', 'inline-flex', 'inline-grid' ), true));
            if ( $stackOrder > 0 ) {
                $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . self::STACK_CLASS_PREFIX . $stackOrder);
            }
        }

        try {
            $resolvedUrl = $resolveAssetUrl($backgroundUrl);
            if ( '' !== $resolvedUrl ) {
                $attrs['url'] = $resolvedUrl;
            }
        } catch ( Throwable ) {
            // Keep independently derivable attributes.
        }

        $attrs['alt'] = '';
        try {
            $attrs['alt'] = $this->backgroundImageExtractor->altFromAttributes($htmlAttributes($element));
        } catch ( Throwable ) {
            // Empty alt is safe default.
        }

        $dim = array(
            'dimRatio'           => 0,
            'customOverlayColor' => '',
        );
        try {
            $dim = $this->styleResolver->dimFromStyle($style);
        } catch ( Throwable ) {
            // Keep no-overlay defaults.
        }
        if ( null !== $overlayLayer ) {
            $dim = $overlayLayer;
        }
        $attrs['dimRatio'] = (int) ($dim['dimRatio'] ?? 0);

        $overlayColor = (string) ($dim['customOverlayColor'] ?? '');
        if ( preg_match('/^#[0-9a-f]{6}$/', $overlayColor) ) {
            $attrs['customOverlayColor'] = $overlayColor;
        }
        // Background properties are excluded from presentation attributes, so
        // recover the overlay from the resolved source before promoting it.
        $overlayGradient = $this->styleResolver->overlayGradientFromStyle($style);
        if ( ! isset($attrs['style']['color']['gradient']) && '' !== $overlayGradient && ! $this->isUniformOverlayGradient($overlayGradient) ) {
            $attrs['style']['color']['gradient'] = $overlayGradient;
        }
        $this->promoteDesignGradient($attrs, $dim);
        $this->removeConsumedGradient($attrs);

        if ( $heightIsAuto ) {
            $attrs['minHeight'] = 0;
            $attrs['minHeightUnit'] = 'px';
            $styleSupport = isset($attrs['style']) && is_array($attrs['style']) ? $attrs['style'] : array();
            $spacing = isset($styleSupport['spacing']) && is_array($styleSupport['spacing']) ? $styleSupport['spacing'] : array();
            $spacing['padding'] = array(
                'top' => '0',
                'right' => '0',
                'bottom' => '0',
                'left' => '0',
            );
            $styleSupport['spacing'] = $spacing;
            $attrs['style'] = $styleSupport;
        } elseif ( null !== $minHeight && ! (null !== $hasConditionalMinHeight && $hasConditionalMinHeight($element, empty($minHeight['definite']) ? 'min-height' : 'height')) ) {
            // A conditional rule varying the source min-height (or the fixed
            // height it came from) stays in the author stylesheet: an inline
            // minHeight would freeze the base value.
            $attrs['minHeight'] = $minHeight['minHeight'];
            $attrs['minHeightUnit'] = $minHeight['minHeightUnit'];
        }
        // Core's default min-height would replace the size the source content
        // or stylesheet gives a hero that declares none.
        if ( ! isset($attrs['minHeight']) && null !== $isSizedWithoutMinHeight && $isSizedWithoutMinHeight($element) ) {
            $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . self::SOURCE_SIZED_CLASS);
        }
        // Core falls back to a scrolling background on touch devices itself.
        if ( $this->styleResolver->hasFixedBackgroundAttachment($style) ) {
            $attrs['hasParallax'] = true;
        }

        try {
            $focalPoint = $this->styleResolver->focalPointFromStyle($style);
            if ( null !== $focalPoint ) {
                $attrs['focalPoint'] = $focalPoint;
            }
        } catch ( Throwable ) {
            // Omit underivable focal-point attributes.
        }

        $sourceTag = strtolower($element->tagName);
        if ( 'div' !== $sourceTag && in_array($sourceTag, BlockFactory::COVER_TAG_NAMES, true) ) {
            $attrs['tagName'] = $sourceTag;
        }

        try {
            $block = $createBlock('core/cover', $attrs, $children, $element);
        } catch ( Throwable ) {
            return null;
        }

        array_push($fallbacks, ...$localFallbacks);

        return $block;
    }

    public function rejectionGate(string $style, bool $hasTextBearingChildren): ?string
    {
        $backgroundUrl = '';
        try {
            $styleGate = $this->styleRejectionGate($style, $backgroundUrl);
            if ( null !== $styleGate ) {
                return $styleGate;
            }

            return $this->textRejectionGate($hasTextBearingChildren);
        } catch ( Throwable ) {
            return 'no_background_url';
        }
    }

    private function styleRejectionGate(string $style, string &$backgroundUrl): ?string
    {
        $backgroundUrl = $this->styleResolver->backgroundUrlFromStyle($style);
        if ( '' === $backgroundUrl ) {
            return 'no_background_url';
        }

        if ( $this->hasMultipleBackgroundUrlLayers($style) ) {
            return 'multi_layer_background';
        }

        if ( ! $this->styleResolver->meetsHeroSizeGate($style) ) {
            return 'not_hero_sized';
        }

        if ( $this->styleResolver->hasRepeatingBackground($style) ) {
            return 'repeating_background';
        }

        return null;
    }

    /**
     * @param (callable(DOMElement): array<string, string>)|null $presentationDeclarations
     */
    private function columnsRejectionGate(DOMElement $element, string $style, ?callable $presentationDeclarations = null): ?string
    {
        $declarations = $this->layoutDeclarations($element, $style, $presentationDeclarations);
        $display      = CssValueInspector::declared($declarations, 'display');
        if ( in_array($display, array( 'grid', 'flex' ), true) ) {
            foreach ( array( 'align-items', 'justify-content' ) as $property ) {
                if ( ! in_array((string) ($declarations[$property] ?? 'normal'), array( 'normal', 'stretch', 'start', 'end', 'flex-start', 'flex-end', 'center' ), true) ) {
                    return 'unsupported_alignment';
                }
            }
        }
        if ( 'grid' === $display ) {
            $tracks = trim((string) ($declarations['grid-template-columns'] ?? 'none'));
            return in_array($tracks, array( 'none', '1fr', '100%' ), true) ? null : 'columns_layout';
        }
        if ( 'flex' !== $display ) {
            return null;
        }

        $direction = CssValueInspector::declared($declarations, 'flex-direction') ?: 'row';
        if ( ! in_array($direction, array( 'row', 'column' ), true) ) {
            return 'columns_layout';
        }
        if ( 'row' === $direction && SourceDom::childElementCount($element) >= 2 && ! isset($declarations['justify-content']) ) {
            return 'columns_layout';
        }
        return null;
    }

    /**
     * The cover's declarations with its layout properties computed: a
     * `display:var(--display)` style token decides whether the hero lays out
     * its children as a flex/grid box just as a literal value does.
     *
     * @param (callable(DOMElement): array<string, string>)|null $presentationDeclarations
     * @return array<string, string>
     */
    private function layoutDeclarations(DOMElement $element, string $style, ?callable $presentationDeclarations): array
    {
        $declarations = $this->styleResolver->declarations($style);
        if ( null === $presentationDeclarations ) {
            return $declarations;
        }
        $resolved = null;
        foreach ( array( 'display', 'flex-direction', 'align-items', 'justify-content' ) as $property ) {
            if ( ! str_contains((string) ($declarations[$property] ?? ''), 'var(') ) {
                continue;
            }
            try {
                $resolved ??= $presentationDeclarations($element);
            } catch ( Throwable ) {
                return $declarations;
            }
            $value = (string) ($resolved[$property] ?? '');
            if ( '' !== $value && ! str_contains($value, 'var(') ) {
                $declarations[$property] = $value;
            }
        }

        return $declarations;
    }

    /**
     * Physical sides the resolved source style leaves unpadded.
     *
     * @param array<string, string> $declarations
     * @return array<int, string>
     */
    private function unpaddedSides(array $declarations): array
    {
        $sides = array( 'top' => '', 'right' => '', 'bottom' => '', 'left' => '' );
        foreach ( $declarations as $property => $value ) {
            $value = CssValueInspector::comparable((string) $value);
            if ( 'padding' === $property ) {
                $values = CssValueInspector::hasPositionalSides($value) ? CssValueInspector::expandBoxShorthand($value) : array( $value, $value, $value, $value );
                $sides = array_combine(array_keys($sides), $values);
            } elseif ( str_starts_with($property, 'padding-') && isset($sides[substr($property, 8)]) ) {
                $sides[substr($property, 8)] = $value;
            }
        }

        return array_keys(array_filter($sides, static fn (string $value): bool => 1 === preg_match('/^(?:[+-]?0*\.?0+(?:[a-z]+|%)?)?$/', $value)));
    }

    /**
     * Declarations of the cover's sole element child when that child fills
     * the cover's height (height:100%) and lays out the content as a flex or
     * grid box with alignment a cover position can express.
     *
     * @param (callable(DOMElement): array<string, string>)|null $childDeclarations
     * @return array<string, string>|null
     */
    private function fillingChildAlignment(DOMElement $element, ?callable $childDeclarations): ?array
    {
        if ( null === $childDeclarations || 1 !== SourceDom::childElementCount($element) || SourceDom::hasDirectText($element) ) {
            return null;
        }
        $child = SourceDom::elementElementChildren($element)[0] ?? null;
        if ( ! $child instanceof DOMElement ) {
            return null;
        }
        try {
            $declarations = $childDeclarations($child);
        } catch ( Throwable ) {
            return null;
        }
        if ( '100%' !== CssValueInspector::comparable(CssValueInspector::declared($declarations, 'height')) ) {
            return null;
        }
        $display = CssValueInspector::declared($declarations, 'display');
        if ( ! in_array($display, array( 'flex', 'grid' ), true) ) {
            return null;
        }
        if ( 'flex' === $display && ! in_array(CssValueInspector::declared($declarations, 'flex-direction') ?: 'row', array( 'row', 'column' ), true) ) {
            return null;
        }
        foreach ( array( 'align-items', 'justify-content' ) as $property ) {
            if ( ! in_array(CssValueInspector::comparable((string) ($declarations[$property] ?? 'normal')), array( 'normal', 'stretch', 'start', 'end', 'flex-start', 'flex-end', 'center' ), true) ) {
                return null;
            }
        }

        return $declarations;
    }

    /**
     * Highest positive `z-index` a direct source child declares where it takes
     * effect (flex/grid item or positioned box), or 0.
     *
     * @param callable(DOMElement): array<string, string> $childDeclarations
     */
    private function childStackOrder(DOMElement $element, callable $childDeclarations, bool $itemsHonorZIndex): int
    {
        $order = 0;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            try {
                $declarations = $childDeclarations($child);
            } catch ( Throwable ) {
                continue;
            }
            $zIndex = trim(CssValueInspector::declared($declarations, 'z-index'));
            if ( ! preg_match('/^\+?\d+$/', $zIndex) ) {
                continue;
            }
            $position = CssValueInspector::comparable((string) ($declarations['position'] ?? 'static'));
            if ( ! $itemsHonorZIndex && in_array($position, array( '', 'static' ), true) ) {
                continue;
            }
            $order = max($order, (int) $zIndex);
        }

        return $order;
    }

    /**
     * The tint of a hero's overlay layer: its first child, empty, stretched
     * over the positioned hero (`position:absolute; inset:0`) with a
     * background colour as its only paint, made translucent by `opacity` or
     * the colour's alpha, and painted under every later sibling (each one
     * positioned, so it stacks above the layer). Null for any other child: a
     * child with content, a partial or offset layer, an image or gradient
     * layer, a layer that varies by breakpoint, or one with other effects.
     *
     * @param (callable(DOMElement): array<string, string>)|null $declarationsOf
     * @param (callable(DOMElement, string=): bool)|null $isConditional
     * @return array{dimRatio:int, customOverlayColor:string}|null
     */
    private function overlayLayer(DOMElement $element, ?callable $declarationsOf, ?callable $isConditional): ?array
    {
        if ( null === $declarationsOf ) {
            return null;
        }
        $layer = null;
        $later = array();
        foreach ( $element->childNodes as $node ) {
            if ( $node instanceof DOMElement ) {
                if ( null === $layer ) {
                    $layer = $node;
                } else {
                    $later[] = $node;
                }
            } elseif ( XML_TEXT_NODE === $node->nodeType && '' !== trim((string) $node->textContent) ) {
                return null;
            }
        }
        if ( null === $layer || array() === $later || 0 !== SourceDom::childElementCount($layer) || '' !== trim($layer->textContent) ) {
            return null;
        }
        try {
            if ( in_array(CssValueInspector::declared($declarationsOf($element), 'position'), array( '', 'static' ), true) ) {
                return null;
            }
            foreach ( $later as $sibling ) {
                if ( in_array(CssValueInspector::declared($declarationsOf($sibling), 'position'), array( '', 'static' ), true) ) {
                    return null;
                }
            }
            $declarations = $declarationsOf($layer);
            foreach ( array( 'display', 'visibility', 'position', 'opacity', 'background-color', 'background-image' ) as $property ) {
                if ( null !== $isConditional && $isConditional($layer, $property) ) {
                    return null;
                }
            }
        } catch ( Throwable ) {
            return null;
        }
        if ( ! CssValueInspector::coversContainingBlock($declarations)
            || CssValueInspector::hidesBox($declarations)
            || ! in_array(CssValueInspector::declared($declarations, 'z-index'), array( '', 'auto', '0' ), true)
            || ! in_array(CssValueInspector::declared($declarations, 'background-image'), array( '', 'none' ), true) ) {
            return null;
        }
        $neutral = array( '', 'none', 'normal', '0', '0px' );
        foreach ( array( 'box-shadow', 'filter', 'backdrop-filter', 'mix-blend-mode', 'transform', 'clip-path', 'mask', 'mask-image', 'border-radius' ) as $property ) {
            if ( ! in_array(CssValueInspector::declared($declarations, $property), $neutral, true) ) {
                return null;
            }
        }
        foreach ( $declarations as $property => $value ) {
            if ( 1 !== preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-width)?$/', (string) $property) ) {
                continue;
            }
            foreach ( CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::comparable((string) $value)) as $token ) {
                if ( CssValueInspector::isBorderWidthToken($token) && ! CssValueInspector::isZeroLength($token) || in_array($token, array( 'thin', 'medium', 'thick' ), true) ) {
                    return null;
                }
            }
        }
        $color = CssColor::parse(CssValueInspector::declared($declarations, 'background-color'));
        $opacity = CssValueInspector::declared($declarations, 'opacity');
        if ( null === $color || 1 !== preg_match('/^(\d*\.?\d+)(%?)$/', '' === $opacity ? '1' : $opacity, $match) ) {
            return null;
        }
        $dimRatio = (int) round($color[3] * min(1.0, (float) $match[1] / ('%' === $match[2] ? 100 : 1)) * 100);
        if ( $dimRatio <= 0 || $dimRatio >= 100 ) {
            return null;
        }

        return array(
            'dimRatio'           => $dimRatio,
            'customOverlayColor' => sprintf('#%02x%02x%02x', (int) round($color[0]), (int) round($color[1]), (int) round($color[2])),
        );
    }

    /** Whether the hero's own background already carries an overlay layer. */
    private function heroPaintsOverlay(string $style): bool
    {
        try {
            return 0 !== (int) ($this->styleResolver->dimFromStyle($style)['dimRatio'] ?? 0)
                || '' !== $this->styleResolver->overlayGradientFromStyle($style);
        } catch ( Throwable ) {
            return true;
        }
    }

    /**
     * @param mixed $block
     */
    private function isEmptyGroup($block): bool
    {
        return is_array($block) && 'core/group' === ($block['blockName'] ?? null) && array() === ($block['innerBlocks'] ?? array());
    }

    private function positionToken(string $value, string $start, string $end): string
    {
        return match ($value) {
            'center' => 'center',
            'end', 'flex-end' => $end,
            default => $start,
        };
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    private function navigationRejectionGate(array $blocks): ?string
    {
        // Keep background-only navigation shells extractable, but allow heroes
        // with their own heading. Menu headings are not hero content.
        return $this->containsBlockNamed($blocks, 'core/navigation')
            && ! $this->containsBlockNamed($blocks, 'core/heading', 'core/navigation') ? 'nav_shell' : null;
    }

    private function textRejectionGate(bool $hasTextBearingChildren): ?string
    {
        return $hasTextBearingChildren ? null : 'no_text_content';
    }
    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    private function containsBlockNamed(array $blocks, string $blockName, ?string $excludedSubtree = null): bool
    {
        foreach ( $blocks as $block ) {
            if ( ! is_array($block) ) {
                continue;
            }

            if ( null !== $excludedSubtree && $excludedSubtree === ($block['blockName'] ?? null) ) {
                continue;
            }

            if ( $blockName === ($block['blockName'] ?? null) ) {
                return true;
            }

            $innerBlocks = $block['innerBlocks'] ?? array();
            if ( is_array($innerBlocks) && $this->containsBlockNamed($innerBlocks, $blockName, $excludedSubtree) ) {
                return true;
            }
        }

        return false;
    }

    private function hasMultipleBackgroundUrlLayers(string $style): bool
    {
        $value = $this->winningBackgroundValue($style);
        if ( '' === $value ) {
            return false;
        }

        $urlLayers = 0;
        foreach ( CssValueSplitter::splitTopLevel($value, array( ',' )) as $layer ) {
            if ( preg_match('/\burl\s*\(/i', $layer) && 2 <= ++$urlLayers ) {
                return true;
            }
        }

        return false;
    }

    private function winningBackgroundValue(string $style): string
    {
        $declarations = $this->styleResolver->declarations($style);
        foreach ( array_reverse(array_keys($declarations)) as $name ) {
            if ( in_array($name, array( 'background', 'background-image' ), true) ) {
                return (string) $declarations[ $name ];
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function removeConsumedDimensions(array &$attrs): void
    {
        if ( ! isset($attrs['style']) || ! is_array($attrs['style']) ) {
            return;
        }
        if ( isset($attrs['style']['dimensions']) && is_array($attrs['style']['dimensions']) ) {
            unset($attrs['style']['dimensions']['minHeight']);
        }
        $this->pruneEmptySupportStyle($attrs);
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function removeConsumedGradient(array &$attrs): void
    {
        if ( ! isset($attrs['style']) || ! is_array($attrs['style']) ) {
            return;
        }
        if ( isset($attrs['style']['color']) && is_array($attrs['style']['color']) ) {
            unset($attrs['style']['color']['gradient']);
        }
        $this->pruneEmptySupportStyle($attrs);
    }

    /**
     * @param array<string, mixed>                           $attrs
     * @param array{dimRatio:int, customOverlayColor:string} $dim
     */
    private function promoteDesignGradient(array &$attrs, array $dim): void
    {
        $gradient = $attrs['style']['color']['gradient'] ?? null;
        if ( ! is_string($gradient) ) {
            return;
        }

        $layers         = CssValueSplitter::splitTopLevel($gradient, array( ',' ));
        $gradientLayers = array();
        $hasDesignLayer = false;
        foreach ( $layers as $layer ) {
            if ( preg_match('/\burl\s*\(/i', $layer) ) {
                continue;
            }
            $gradientLayers[] = $layer;
            if ( ! $this->isUniformOverlayGradient($layer) ) {
                $hasDesignLayer = true;
            }
        }

        if ( $hasDesignLayer ) {
            $attrs['dimRatio'] = 100;
            $attrs['customGradient'] = implode(',', $gradientLayers);
            unset($attrs['customOverlayColor']);
            return;
        }

        $kept           = array();
        $consumedOverlay = false;
        foreach ( $gradientLayers as $layer ) {
            if ( ! $consumedOverlay && $this->isConsumedOverlayGradient($layer, $dim) ) {
                $consumedOverlay = true;
                continue;
            }
            $kept[] = $layer;
        }
        if ( array() !== $kept ) {
            $attrs['customGradient'] = implode(',', $kept);
        }
    }

    private function isUniformOverlayGradient(string $layer): bool
    {
        try {
            $candidate = $this->styleResolver->dimFromStyle('background:' . $layer . ',url(cover-gradient-probe)');
        } catch ( Throwable ) {
            return false;
        }

        if (
            0 !== (int) ($candidate['dimRatio'] ?? 0)
            && preg_match('/^#[0-9a-f]{6}$/', (string) ($candidate['customOverlayColor'] ?? ''))
        ) {
            return true;
        }

        if ( ! preg_match('/^((?:repeating-)?(linear|radial|conic))-gradient\s*\((.*)\)$/is', trim($layer), $matches) ) {
            return false;
        }

        $type  = strtolower($matches[2]);
        $stops = CssValueSplitter::splitTopLevel($matches[3], array( ',' ));
        if ( count($stops) >= 3 && $this->isGradientPrelude($type, $stops[0]) ) {
            array_shift($stops);
        }
        if ( count($stops) < 2 ) {
            return false;
        }

        $first = $this->normalizedGradientStopColor((string) array_shift($stops));
        if ( null === $first ) {
            return false;
        }
        foreach ( $stops as $stop ) {
            if ( $first !== $this->normalizedGradientStopColor($stop) ) {
                return false;
            }
        }

        return true;
    }

    private function isGradientPrelude(string $type, string $value): bool
    {
        $value = trim($value);
        if ( 'linear' === $type ) {
            return $this->isGradientDirection($value);
        }
        if ( 'conic' === $type ) {
            return (bool) preg_match('/^(?:from|at)\b/i', $value);
        }

        return (bool) preg_match(
            '/^(?:circle|ellipse|closest-side|closest-corner|farthest-side|farthest-corner)(?:\s|$)|\bat\b|^(?:calc|min|max|clamp)\(|^[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:%|[a-z]+)/i',
            $value
        );
    }

    private function isGradientDirection(string $value): bool
    {
        return (bool) preg_match(
            '/^(?:[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:deg|grad|rad|turn)|to\s+[a-z]+(?:\s+[a-z]+)?)$/i',
            trim($value)
        );
    }

    private function normalizedGradientStopColor(string $stop): ?string
    {
        $stop = strtolower(trim($stop));
        if ( preg_match('/^#([0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})(?:\s|$)/', $stop, $matches) ) {
            $hex = $matches[1];
            if ( strlen($hex) <= 4 ) {
                $hex = implode('', array_map(static fn (string $digit): string => $digit . $digit, str_split($hex)));
            }
            if ( 6 === strlen($hex) ) {
                $hex .= 'ff';
            }

            return sprintf(
                '%d,%d,%d,%.6F',
                hexdec(substr($hex, 0, 2)),
                hexdec(substr($hex, 2, 2)),
                hexdec(substr($hex, 4, 2)),
                hexdec(substr($hex, 6, 2)) / 255
            );
        }

        $alpha = '(0(?:\.\d+)?|1(?:\.0+)?|\.\d+)';
        if ( preg_match('/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})(?:\s*,\s*' . $alpha . ')?\s*\)/', $stop, $matches) ) {
            $red       = (int) $matches[1];
            $green     = (int) $matches[2];
            $blue      = (int) $matches[3];
            $alphaValue = isset($matches[4]) && '' !== $matches[4] ? (float) $matches[4] : 1.0;
            if ( $red > 255 || $green > 255 || $blue > 255 ) {
                return null;
            }

            return sprintf('%d,%d,%d,%.6F', $red, $green, $blue, $alphaValue);
        }

        if ( preg_match('/^rgba?\(\s*(\d{1,3})\s+(\d{1,3})\s+(\d{1,3})(?:\s*\/\s*' . $alpha . ')?\s*\)/', $stop, $matches) ) {
            $red       = (int) $matches[1];
            $green     = (int) $matches[2];
            $blue      = (int) $matches[3];
            $alphaValue = isset($matches[4]) && '' !== $matches[4] ? (float) $matches[4] : 1.0;
            if ( $red > 255 || $green > 255 || $blue > 255 ) {
                return null;
            }

            return sprintf('%d,%d,%d,%.6F', $red, $green, $blue, $alphaValue);
        }

        if ( ! preg_match('/^([a-z][a-z0-9-]*(?:\([^)]*\))?)(?:\s|$)/', $stop, $matches) ) {
            return null;
        }

        return 'literal:' . (string) preg_replace('/\s+/', '', $matches[1]);
    }

    /**
     * @param array{dimRatio:int, customOverlayColor:string} $dim
     */
    private function isConsumedOverlayGradient(string $layer, array $dim): bool
    {
        $overlayColor = (string) ($dim['customOverlayColor'] ?? '');
        $dimRatio     = (int) ($dim['dimRatio'] ?? 0);
        if ( 0 === $dimRatio || ! preg_match('/^#[0-9a-f]{6}$/', $overlayColor) ) {
            return false;
        }

        try {
            $candidate = $this->styleResolver->dimFromStyle('background:' . $layer . ',url(cover-gradient-probe)');
        } catch ( Throwable ) {
            return false;
        }

        return $dimRatio === ($candidate['dimRatio'] ?? 0)
            && $overlayColor === ($candidate['customOverlayColor'] ?? '');
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function pruneEmptySupportStyle(array &$attrs): void
    {
        if ( isset($attrs['style']['dimensions']) && array() === $attrs['style']['dimensions'] ) {
            unset($attrs['style']['dimensions']);
        }
        if ( isset($attrs['style']['color']) && array() === $attrs['style']['color'] ) {
            unset($attrs['style']['color']);
        }
        if ( isset($attrs['style']) && array() === $attrs['style'] ) {
            unset($attrs['style']);
        }
    }

}
