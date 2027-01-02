<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssPropertyName;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\HtmlDimensionAttribute;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use DOMElement;

/**
 * Recognizes strict two-pane media/text containers and emits core/media-text.
 *
 * Gate decision tree:
 *
 * exactly two element children? -------- no --> null
 * |
 * +-- exactly one pure image side? ------ no --> null
 * |
 * +-- one side laid over the other? ----- yes -> null
 * |
 * +-- text padding tied to the row? ----- yes -> null
 * |
 * +-- strict media/layout gates pass? ---- no --> null
 * |
 * +-- flex text pane alone grows? ------- yes -> null
 * |
 * +-- icon beside one text element? ----- yes -> null
 * |
 * +-- convert text child once
 * |
 * +-- text-bearing block? -------------- no --> null
 * |
 * `-- core/media-text
 */
final class MediaTextPattern implements PatternRecognizerInterface
{
    /** Marks a block whose text column's padding is the source's, not core's default. */
    public const SOURCE_PADDING_CLASS = 'blocks-engine-media-text-source-padding';

    /**
     * The narrowest media column of a full-width, evenly split core/media-text:
     * half of the 600px below which the block stacks its panes.
     */
    private const NARROWEST_MEDIA_COLUMN = 300.0;

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock
    ) {
    }

    use PatternDomHelpersTrait;
    use PatternGateHelpersTrait;

    public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        $converter = $context->recursiveConverter();
        $media = $context->mediaContext();
        if ( null === $converter || null === $media ) {
            return null;
        }

        if ( $media->hasSourceOwnedGridGeometry($element) ) {
            return null;
        }

        // Text laid over the image (positioned at some breakpoint, or sharing
        // its grid cell) is one layered box, not two panes. The source layout
        // keeps both layers in place at every width.
        $panes = $this->strictElementChildren($element);
        if ( null !== $panes && 2 === count($panes) && null !== $element->getElementsByTagName('img')->item(0) && $media->overlaysSiblings($element, $panes[0], $panes[1]) ) {
            return null;
        }

        // The content element comes between the row and its text column, so a
        // padding rule such as `.row > .text` would no longer reach the column.
        // Core's own markup already has that element.
        if ( null !== $panes && 2 === count($panes) && ! SourceDom::hasClass($element, 'wp-block-media-text') ) {
            foreach ( $panes as $pane ) {
                if ( null === $this->pureMediaResolution($pane) && $media->paddingDependsOnParent($pane) ) {
                    return null;
                }
            }
        }

        $fallbacks = array();
        $block = $this->match(
            $element,
            $fallbacks,
            array($converter, 'children'),
            array($converter, 'element'),
            $media->mediaTextAttributes(...),
            $media->mediaTextStyle(...),
            SourceDom::htmlAttributes(...),
            $media->resolveImageUrl(...),
            $this->createBlock->createBlock(...),
            $media->fullSourceStyle(...),
            $media->documentRootFontSize(...),
            $media->imageFixedPixelSize(...)
        );

        return null === $block ? null : new PatternRecognitionResult($block, $fallbacks);
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @param callable(DOMElement, array<int, array<string, mixed>>&, bool): array<int, array<string, mixed>> $convertChildren
     * @param callable(DOMElement, array<int, array<string, mixed>>&, bool): (array<string, mixed>|null) $convertElement
     * @param callable(DOMElement, array<int, string>): array<string, mixed> $presentationAttributes
     * @param callable(DOMElement): string $mergedPresentationStyle
     * @param callable(DOMElement): array<string, string> $htmlAttributes
     * @param callable(string): string $resolveAssetUrl
     * @param callable(string, array<string, mixed>, array<int, array<string, mixed>>, DOMElement|null): array<string, mixed> $createBlock
     * @param callable(DOMElement): string $fullPresentationStyle Superset of the gate-only media style, including
     *        `position` (the same source CoverPattern reads background/position facts from).
     * @param callable(DOMElement): ?float $documentRootFontSize CSS root size used to resolve rem dimensions.
     * @param (callable(DOMElement): array{width: ?float, height: ?float})|null $imageFixedPixelSize The image's
     *        used pixel size per axis where its attributes or author CSS (on the image or a sizing wrapper it
     *        fills) fix it -- the same resolution core/image emission uses.
     * @return array<string, mixed>|null
     */
    public function match(
        DOMElement $element,
        array &$fallbacks,
        callable $convertChildren,
        callable $convertElement,
        callable $presentationAttributes,
        callable $mergedPresentationStyle,
        callable $htmlAttributes,
        callable $resolveAssetUrl,
        callable $createBlock,
        callable $fullPresentationStyle,
        callable $documentRootFontSize,
        ?callable $imageFixedPixelSize = null
    ): ?array {
        $elementChildren = $this->strictElementChildren($element);
        if ( null === $elementChildren || 2 !== count($elementChildren) ) {
            return null;
        }
        // core/media-text cannot carry a pane's native `hidden` state, so a
        // hidden pane would render. Ordinary lowering keeps it on its block.
        foreach ( $elementChildren as $child ) {
            if ( $child->hasAttribute('hidden') ) {
                return null;
            }
        }

        $mediaCandidates = array();
        foreach ( $elementChildren as $index => $child ) {
            $resolution = $this->pureMediaResolution($child);
            if ( null !== $resolution ) {
                $mediaCandidates[ $index ] = $resolution;
            }
        }

        if ( 1 !== count($mediaCandidates) ) {
            return null;
        }

        $mediaIndex = (int) array_key_first($mediaCandidates);
        $textIndex  = 0 === $mediaIndex ? 1 : 0;
        $resolution = $mediaCandidates[ $mediaIndex ];
        if ( $this->containsMediaElement($elementChildren[ $textIndex ]) ) {
            return null;
        }

        $mediaType = strtolower($resolution['media']->tagName);
        // core/media-text also regenerates attachment candidates; it cannot
        // serialize authored selection. Let ordinary image lowering retain the
        // responsive-media primitive inside the source layout instead.
        if ( 'img' === $mediaType && (new SourceElementClassifier())->hasResponsiveImageSources($resolution['media']) ) {
            return null;
        }
        // core/media-text cannot retain native video playback attributes or
        // the source pane layout. Keep videos editable through core/video
        // inside the ordinary source group layout instead.
        if ( 'video' === $mediaType ) {
            return null;
        }

        // A sibling taken out of normal flow (`position: absolute`/`fixed`)
        // can never be a flex/grid item, so it can never be the container's
        // second pane, no matter what content it holds — a play-button
        // control laid over a video with `inset:0`, a badge over an image,
        // etc. Splitting it into media-text's two panes would fabricate a
        // side-by-side layout the source never renders and steal half the
        // media's width. Declining here leaves the container to ordinary
        // flow lowering, which keeps the media and the positioned control
        // together in one box so the source's positioning CSS still applies
        // and the control stays reachable. Uses $fullPresentationStyle, not
        // $mergedPresentationStyle: mediaTextStyle's allow list is a fixed
        // set of layout-gate properties that omits `position` entirely.
        try {
            $textElementStyle = $fullPresentationStyle($elementChildren[ $textIndex ]);
        } catch ( \Throwable ) {
            return null;
        }
        if ( $this->declaresUnresolvableGateValue($textElementStyle, array( 'position' )) ) {
            return null;
        }
        $textElementPosition = strtolower($this->normalizedCssValue(
            (string) ($this->styleDeclarations($textElementStyle)['position'] ?? '')
        ));
        if ( in_array($textElementPosition, array( 'absolute', 'fixed' ), true) ) {
            return null;
        }

        try {
            $containerStyle = $mergedPresentationStyle($element);
        } catch ( \Throwable ) {
            return null;
        }

        if ( $this->declaresUnresolvableGateValue($containerStyle, array( 'display', 'flex-direction', 'flex-flow', 'direction' )) ) {
            return null;
        }

        $displayType   = $this->containerDisplayType($containerStyle);
        $flexDirection = $this->flexDirectionFromStyle($containerStyle);
        if ( 'flex' === $displayType && in_array($flexDirection, array( 'column', 'column-reverse', 'row-reverse' ), true) ) {
            return null;
        }

        // Conversion requires an authored horizontal mechanism: display
        // flex/grid or a grid template. Without one the source renders
        // stacked, and emitting the block would fabricate a side-by-side
        // layout. Core's own wp-block-media-text markup is exempt — its grid
        // comes from core stylesheets, not author CSS.
        $hasGridTemplateColumns = $this->hasGridTemplateColumns($containerStyle);
        if (
            null === $displayType
            && ! $hasGridTemplateColumns
            && ! SourceDom::hasClass($element, 'wp-block-media-text')
        ) {
            return null;
        }

        if ( $this->inheritedDirectionBlocksConversion($element, $mergedPresentationStyle, $htmlAttributes) ) {
            return null;
        }

        $childStyles = array();
        try {
            foreach ( $elementChildren as $index => $child ) {
                $childStyles[ $index ] = $mergedPresentationStyle($child);
                if ( $this->declaresUnresolvableGateValue($childStyles[ $index ], array( 'order', 'float' )) ) {
                    return null;
                }
                $childDeclarations = $this->styleDeclarations($childStyles[ $index ]);
                $float = strtolower($this->normalizedCssValue((string) ($childDeclarations['float'] ?? '')));
                if ( in_array($float, array( 'left', 'right', 'inline-start', 'inline-end' ), true) ) {
                    return null;
                }
                $order = strtolower($this->normalizedCssValue((string) ($childDeclarations['order'] ?? '')));
                $isInitialOrder = in_array($order, array( 'initial', 'unset' ), true)
                    || ( is_numeric($order) && 0.0 === (float) $order );
                if ( '' !== $order && ! $isInitialOrder ) {
                    return null;
                }
            }
            $mediaStyle = $fullPresentationStyle($resolution['media']);
            $rootFontSize = $documentRootFontSize($element);
            $fixedSize = 'img' === $mediaType && null !== $imageFixedPixelSize
                ? $imageFixedPixelSize($resolution['media'])
                : null;
        } catch ( \Throwable ) {
            return null;
        }

        // Out-of-flow media (`position: absolute`/`fixed`) sizes against its
        // containing block — typically the source media wrapper that sets
        // `position: relative`, a min-height and overflow clipping — not a grid
        // track. core/media-text replaces that wrapper with its own figure, so
        // the media would resolve against a distant ancestor (often the
        // viewport) and cover the text pane. Keep the authored wrapper through
        // ordinary flow lowering, mirroring the out-of-flow text-pane gate.
        if ( $this->declaresUnresolvableGateValue($mediaStyle, array( 'position' )) ) {
            return null;
        }
        $mediaPosition = strtolower($this->normalizedCssValue(
            (string) ($this->styleDeclarations($mediaStyle)['position'] ?? '')
        ));
        if ( in_array($mediaPosition, array( 'absolute', 'fixed' ), true) ) {
            return null;
        }

        // A flex row whose items are all content-sized (none grows, and the
        // media declares no percentage width) leaves free space that the
        // author distributes with `justify-content` -- a brand/logo link and
        // an action pushed to opposite ends of a header bar. core/media-text
        // has no free space: its two grid tracks always fill the row, so the
        // panes stretch and the distribution is lost (and in the editor the
        // media column takes the full row inside the author flex layout).
        // Keep the authored row through native group lowering.
        if ( 'flex' === $displayType && $this->distributesFreeSpaceBetweenContentSizedPanes($containerStyle, $childStyles[ $textIndex ], $childStyles[ $mediaIndex ]) ) {
            return null;
        }

        // Items that divide the row themselves (`width:43%`, `flex:1`) lose
        // that in core/media-text: the photo's own box is replaced, and a share
        // left on the photo or text becomes a share of its pane. The row's
        // authored `display:flex` also outranks core's grid, so the panes size
        // to their content instead.
        if ( 'flex' === $displayType
            && ( $this->takesShareOfRow($childStyles[ $textIndex ]) || $this->takesShareOfRow($childStyles[ $mediaIndex ]) )
        ) {
            return null;
        }

        // Core's panes have no bounds of their own, so a bounded column cannot
        // keep its authored geometry.
        if ( 'flex' === $displayType ) {
            foreach ( $childStyles as $childStyle ) {
                $declarations = $this->styleDeclarations($childStyle);
                foreach ( array( 'min-width', 'max-width' ) as $property ) {
                    $value = $this->normalizedCssValue((string) ($declarations[$property] ?? ''));
                    if ( '' !== $value && ! in_array($value, array( 'none', 'auto', '0', '0px' ), true) ) {
                        return null;
                    }
                }
            }
        }

        // The generated media figure discards the source wrapper chain. Keep
        // authored boxes in ordinary group/image lowering for grids as well as
        // flex rows, using the full style resolver (not the layout gate subset).
        for ( $wrapper = $resolution['media']->parentNode; $wrapper instanceof DOMElement && $wrapper !== $element; $wrapper = $wrapper->parentNode ) {
            try {
                $wrapperDeclarations = $this->styleDeclarations($mergedPresentationStyle($wrapper) . ';' . $fullPresentationStyle($wrapper));
            } catch ( \Throwable ) {
                return null;
            }
            // Whether the media wrapper is kept is WrapperDecision's (#7471).
            if ( WrapperDecision::mediaTextMediaWrapper($wrapperDeclarations)->isPreserve() ) {
                return null;
            }
        }

        // A small, explicitly sized image beside short text is an icon lockup,
        // not a two-pane media/text section. Let normal group lowering retain
        // the authored row so both the image and text stay editable.
        if ( 'img' === $mediaType && $this->isCompactIconTextPair($resolution['media'], $elementChildren[ $textIndex ], $mediaStyle, $rootFontSize, $fixedSize) ) {
            return null;
        }

        // The same lockup with a larger icon: nothing in the row splits its
        // width, so core/media-text would only enlarge the image to a column.
        if ( 'img' === $mediaType
            && 'flex' === $displayType
            && 0.0 >= $this->flexGrow($childStyles[ $textIndex ])
            && 0.0 >= $this->flexGrow($childStyles[ $mediaIndex ])
            && null === $this->mediaWidthFromMediaStyle($childStyles[ $mediaIndex ])
            && $this->isNarrowImageBesideSingleText($resolution['media'], $elementChildren[ $textIndex ], $fixedSize)
        ) {
            return null;
        }

        try {
            $mediaAttributes = $htmlAttributes($resolution['media']);
            $sourceUrl       = trim((string) ($mediaAttributes['src'] ?? ''));
            if ( '' === $sourceUrl ) {
                return null;
            }
            $mediaUrl = trim($resolveAssetUrl($sourceUrl));
            if ( '' === $this->safeMediaUrl($mediaUrl) ) {
                return null;
            }
        } catch ( \Throwable ) {
            return null;
        }

        // Width gates are resolvable from styles alone, so they run BEFORE the
        // text side is converted: convertElement is not side-effect free
        // (block-binding occurrence counters), and a post-conversion decline
        // re-converts the subtree through the fallback path.
        $useGridTemplateColumns = 'flex' !== $displayType && $hasGridTemplateColumns;
        $mediaWidth = $useGridTemplateColumns
            ? $this->mediaWidthFromContainerStyle($containerStyle, $mediaIndex)
            : null;
        if ( null === $mediaWidth && $useGridTemplateColumns ) {
            // A grid template that yields no percentage/fr-derived width (px,
            // minmax(), var(), none, 3+ tracks) cannot be represented by
            // mediaWidth; emitting the block would silently render 50/50.
            return null;
        }
        if ( null === $mediaWidth ) {
            $mediaWidth = $this->mediaWidthFromMediaStyle($childStyles[ $mediaIndex ]);
        }
        if ( null !== $mediaWidth ) {
            $mediaWidth = max(15, min(85, $mediaWidth));
        }

        $localFallbacks = array();
        try {
            $textBlock = $convertElement($elementChildren[ $textIndex ], $localFallbacks, true);
        } catch ( \Throwable ) {
            return null;
        }

        $innerBlocks = null === $textBlock ? array() : array( $textBlock );
        if (
            'core/group' === ($textBlock['blockName'] ?? null)
            && $this->isHoistableTextSideGroupAttrs($textBlock['attrs'] ?? array(), $elementChildren[ $textIndex ])
            && is_array($textBlock['innerBlocks'] ?? null)
        ) {
            $innerBlocks = $textBlock['innerBlocks'];
        }

        if ( array() === $innerBlocks || ! $this->containsTextBearingBlock($innerBlocks) ) {
            return null;
        }

        try {
            $attrs = $presentationAttributes(
                $element,
                array( 'display', 'grid-template-columns', 'align-items', 'gap' )
            );
        } catch ( \Throwable ) {
            return null;
        }
        unset($attrs['layout']);

        $attrs['mediaType'] = 'image';
        $attrs['mediaUrl']  = $mediaUrl;

        // core/media-text's save() puts `className` on the outer wrapper
        // `<div>` only — never on the generated `<figure
        // class="wp-block-media-text__media">` pane. When the matched
        // container is itself wrapped by a source `<figure>` (a "frame" div,
        // a link anchor, ...), that figure's classes have nowhere else to
        // land that an author selector keyed on the figure tag itself
        // (`figure.is-visible`, a scroll-reveal state class, ...) can still
        // match: the wrapper is a `<div>`, so it is never a match for
        // `figure.<class>`, and the media pane is the only `<figure>` left in
        // the emitted markup. `mediaFigureClassName` carries the source
        // figure's classes onto that pane; BlockFactory merges it into the
        // pane's class list and strips the internal key back out of the
        // serialized comment attrs. This is independent of how many wrapper
        // levels sit between the source figure and the matched container —
        // enclosingSourceFigure() walks through all of them — and of how the
        // enclosing figure itself later gets represented once its own
        // wrapper coalesces (its class carries forward here regardless).
        $sourceFigure = $this->enclosingSourceFigure($element);
        $figureClassName = $sourceFigure instanceof DOMElement ? trim(SourceDom::attr($sourceFigure, 'class')) : '';
        if ( '' !== $figureClassName ) {
            $attrs['mediaFigureClassName'] = $figureClassName;
        }

        // `mediaTextImageMarker` is a distinct carrier for a different
        // problem: an author selector keyed on the source `<img>` itself
        // (`img.photo`), which AuthorStylesheetProjector re-targets onto this
        // marker on the block's own wrapper. Unrelated to the figure-class
        // carrier above; both may be present at once.
        $mediaTextImageMarker = (string) ($attrs['mediaTextImageMarker'] ?? '');
        unset($attrs['mediaTextImageMarker']);
        $attrs['className'] = SourceDom::mergeClassNames(
            (string) ($attrs['className'] ?? ''),
            $mediaTextImageMarker
        );
        // A row the author laid out never had core's stylesheet padding its
        // text column. Core's own markup without author layout did.
        if ( null !== $displayType || $hasGridTemplateColumns ) {
            $attrs['className'] = SourceDom::mergeClassNames($attrs['className'], self::SOURCE_PADDING_CLASS);
        }
        if ( '' === $attrs['className'] ) {
            unset($attrs['className']);
        }

        if ( 'img' === $mediaType && '' !== (string) ($mediaAttributes['alt'] ?? '') ) {
            $attrs['mediaAlt'] = (string) $mediaAttributes['alt'];
        }
        if ( 1 === $mediaIndex ) {
            $attrs['mediaPosition'] = 'right';
        }

        if ( null !== $mediaWidth && 50 !== $mediaWidth ) {
            $attrs['mediaWidth'] = $mediaWidth;
        }

        $verticalAlignment = in_array($displayType, array( 'flex', 'grid' ), true)
            ? $this->verticalAlignmentFromStyle($containerStyle)
            : null;
        if ( null !== $verticalAlignment ) {
            $attrs['verticalAlignment'] = $verticalAlignment;
        }

        if ( $resolution['anchor'] instanceof DOMElement ) {
            try {
                $anchorAttributes = $htmlAttributes($resolution['anchor']);
            } catch ( \Throwable ) {
                return null;
            }

            $href = $this->safeLinkUrl((string) ($anchorAttributes['href'] ?? ''));
            if ( '' !== $href ) {
                $attrs['href'] = $href;

                // Link metadata is only meaningful alongside an emitted href:
                // core sources these attributes from `figure a`, so without an
                // anchor they can never round-trip — and a rejected href must
                // not leave its rel/target/class text behind.
                foreach ( array(
                    'target' => 'linkTarget',
                    'rel'    => 'rel',
                    'class'  => 'linkClass',
                ) as $sourceName => $attributeName ) {
                    $value = trim((string) ($anchorAttributes[ $sourceName ] ?? ''));
                    if ( '' !== $value ) {
                        $attrs[ $attributeName ] = $value;
                    }
                }
            }
        }

        try {
            $block = $createBlock('core/media-text', $attrs, $innerBlocks, $element);
        } catch ( \Throwable ) {
            return null;
        }

        array_push($fallbacks, ...$localFallbacks);

        return $block;
    }

    /**
     * @return array<int, DOMElement>|null
     */
    private function strictElementChildren(DOMElement $element): ?array
    {
        $children = array();
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return null;
                }
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return null;
            }
            $children[] = $child;
        }

        return $children;
    }

    private function safeLinkUrl(string $url): string
    {
        return $this->safeUrlWithSchemes($url, array( 'http', 'https', 'mailto', 'tel' ), false);
    }

    private function safeMediaUrl(string $url): string
    {
        return $this->safeUrlWithSchemes($url, array( 'http', 'https' ), true);
    }

    /**
     * @param array<int, string> $allowedSchemes
     */
    private function safeUrlWithSchemes(string $url, array $allowedSchemes, bool $allowImageData): string
    {
        $url = trim($url);
        if ( '' === $url || preg_match('/[\x00-\x1f\x7f]/', $url) ) {
            return '';
        }

        if ( str_starts_with($url, '//') ) {
            return $url;
        }

        if ( ! preg_match('/^([a-z][a-z0-9+.-]*)\s*:/i', $url, $matches) ) {
            return $url;
        }

        $scheme = strtolower($matches[1]);
        if ( in_array($scheme, $allowedSchemes, true) && preg_match('/^' . preg_quote($scheme, '/') . ':/i', $url) ) {
            return $url;
        }

        if ( $allowImageData && 'data' === $scheme && preg_match('/^data:image\/([a-z0-9.+-]+)(?:[;,])/i', $url, $dataMatches) ) {
            return in_array(strtolower($dataMatches[1]), array( 'svg', 'svg+xml' ), true) ? '' : $url;
        }

        return '';
    }

    /**
     * A converted text side is hoisted into the media-text content area when
     * its wrapper group carries nothing the block would lose: no attrs at all,
     * or only transformer-generated css-owned layout marker classes. Those
     * markers compensate core group flow defaults inside a preserved author
     * layout — inside core/media-text the block owns the pane layout, so the
     * wrapper is pure noise. A marker-prefixed class that already appears in
     * the SOURCE element's class attribute is author-authored, not generated,
     * and may carry author stylesheet rules — never hoist it away.
     *
     * @param array<string, mixed> $attrs
     */
    private function isHoistableTextSideGroupAttrs(array $attrs, DOMElement $textSide): bool
    {
        // Whether the text side's group is hoisted is WrapperDecision's (#7471).
        return WrapperDecision::mediaTextTextSideGroup($attrs, $textSide)->isFold();
    }

    /**
     * True when any of the given gate properties carries a var() reference the
     * static pipeline cannot resolve. Gates must fail closed on such values —
     * treating them as absent silently converts with the default layout.
     *
     * Scans raw declarations (no validity filter) so unresolvable values are
     * seen even though the value validators exclude them elsewhere.
     *
     * @param array<int, string> $properties
     */
    private function declaresUnresolvableGateValue(string $style, array $properties): bool
    {
        foreach ( CssRuleAnalyzer::declarationList($style) as [ 'name' => $name, 'value' => $value ] ) {
            if ( ! in_array($name, $properties, true) ) {
                continue;
            }
            if ( 1 === preg_match('/var\s*\(/i', $value) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the effective text direction the way inheritance does: nearest
     * ancestor (self included) with an explicit CSS `direction` or `dir`
     * attribute wins. Declines on rtl, on `dir="auto"`, and on any direction
     * value the static pipeline cannot resolve.
     */
    private function inheritedDirectionBlocksConversion(
        DOMElement $element,
        callable $mergedPresentationStyle,
        callable $htmlAttributes
    ): bool {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            try {
                $style = $mergedPresentationStyle($node);
                $attributes = $htmlAttributes($node);
            } catch ( \Throwable ) {
                return true;
            }

            if ( $this->declaresUnresolvableGateValue($style, array( 'direction' )) ) {
                return true;
            }
            $direction = strtolower($this->normalizedCssValue((string) ($this->styleDeclarations($style)['direction'] ?? '')));
            if ( in_array($direction, array( 'ltr', 'rtl' ), true) ) {
                return 'rtl' === $direction;
            }

            $dir = strtolower(trim((string) ($attributes['dir'] ?? '')));
            if ( 'auto' === $dir ) {
                return true;
            }
            if ( in_array($dir, array( 'ltr', 'rtl' ), true) ) {
                return 'rtl' === $dir;
            }
        }

        return false;
    }

    private function containsMediaElement(DOMElement $element): bool
    {
        if ( in_array(strtolower($element->tagName), array( 'img', 'video' ), true) ) {
            return true;
        }

        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->containsMediaElement($child) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{width: ?float, height: ?float}|null $fixedSize Resolved used size of the image, or null
     *        when the caller supplies no resolver and only the dimension attributes can be read.
     */
    private function isCompactIconTextPair(DOMElement $media, DOMElement $text, string $mediaStyle, ?float $rootFontSize, ?array $fixedSize): bool
    {
        // An image whose used size is fixed on both axes at icon/avatar scale
        // -- by its width/height attributes or by author CSS on it or on the
        // sizing wrapper it fills -- is never one pane of a media/text split:
        // core/media-text stretches its media to the media column, so the
        // icon would render at the column width instead of its fixed size.
        $width = null === $fixedSize ? $this->compactHtmlDimension(SourceDom::attr($media, 'width')) : $fixedSize['width'];
        $height = null === $fixedSize ? $this->compactHtmlDimension(SourceDom::attr($media, 'height')) : $fixedSize['height'];
        if ( null !== $width
            && null !== $height
            && 0 < $width
            && 0 < $height
            && 64 >= $width
            && 64 >= $height ) {
            return true;
        }

        $simpleText = preg_match('/^(?:h[1-6]|p|span)$/', strtolower($text->tagName));
        if ( ! $simpleText && ! $this->hasCompactPortraitPresentation($mediaStyle) ) {
            return false;
        }

        $declarations = $this->styleDeclarations($mediaStyle);

        $width = $this->compactPixelDimension($this->normalizedCssValue((string) ($declarations['width'] ?? '')), $rootFontSize);
        $heightValue = strtolower($this->normalizedCssValue((string) ($declarations['height'] ?? 'auto')));
        $height = $this->compactPixelDimension($heightValue, $rootFontSize);

        $compact = null !== $width
            && 64 >= $width
            && ( 'auto' === $heightValue || ( null !== $height && 64 >= $height ) );
        return $compact && ( $simpleText || ( null !== $height && 64 >= $height ) );
    }

    /**
     * Whether an image of fixed width, narrower than any media column, sits
     * beside a heading or paragraph that is itself the row's other item. Text in
     * its own box stays a candidate text pane.
     *
     * @param array{width: ?float, height: ?float}|null $fixedSize See {@see isCompactIconTextPair()}.
     */
    private function isNarrowImageBesideSingleText(DOMElement $media, DOMElement $text, ?array $fixedSize): bool
    {
        $width = null === $fixedSize ? $this->compactHtmlDimension(SourceDom::attr($media, 'width')) : $fixedSize['width'];
        if ( null === $width || 0.0 >= $width || self::NARROWEST_MEDIA_COLUMN <= $width ) {
            return false;
        }

        return 1 === preg_match('/^(?:h[1-6]|p|span)$/', strtolower($text->tagName));
    }

    private function hasCompactPortraitPresentation(string $mediaStyle): bool
    {
        $declarations = $this->styleDeclarations($mediaStyle);
        $objectFit = strtolower($this->normalizedCssValue((string) ($declarations['object-fit'] ?? '')));
        $borderRadius = strtolower($this->normalizedCssValue((string) ($declarations['border-radius'] ?? '')));
        return 'cover' === $objectFit || '' !== $borderRadius;
    }

    private function compactPixelDimension(string $value, ?float $rootFontSize): ?float
    {
        if ( ! preg_match('/^\s*(\d+(?:\.\d+)?)\s*(px|rem)\s*$/i', $value, $matches) ) {
            return null;
        }

        $dimension = (float) $matches[1];
        // Captured utility stylesheets commonly express fixed dimensions in
        // rem (`w-12`/`h-12` -> 3rem). Only compare those to the compact-media
        // pixel threshold when the source root size is known.
        if ( 'rem' === strtolower($matches[2]) ) {
            if ( null === $rootFontSize ) {
                return null;
            }
            $dimension *= $rootFontSize;
        }

        return 0 < $dimension ? $dimension : null;
    }

    private function compactHtmlDimension(string $value): ?float
    {
        $dimension = HtmlDimensionAttribute::pixels($value);

        return null !== $dimension && 0 < $dimension ? $dimension : null;
    }

    /**
     * @return array{media: DOMElement, anchor: DOMElement|null}|null
     */
    private function pureMediaResolution(DOMElement $element, ?DOMElement $anchor = null): ?array
    {
        if ( $element->hasAttribute('hidden') ) {
            return null;
        }
        $tagName = strtolower($element->tagName);
        if ( in_array($tagName, array( 'img', 'video' ), true) ) {
            if ( ! $this->hasOnlyIgnorableChildren($element) ) {
                return null;
            }

            return array(
                'media'  => $element,
                'anchor' => $anchor,
            );
        }

        if ( ! in_array($tagName, array( 'figure', 'div', 'a', 'picture' ), true) ) {
            return null;
        }
        if ( 'a' === $tagName ) {
            if ( $anchor instanceof DOMElement ) {
                return null;
            }
            $anchor = $element;
        }

        if ( 'picture' === $tagName ) {
            $image = $this->purePictureImage($element);
            return $image instanceof DOMElement
                ? array( 'media' => $image, 'anchor' => $anchor )
                : null;
        }

        $child = $this->strictSingleMediaChild($element);
        if ( ! $child instanceof DOMElement ) {
            return null;
        }

        return $this->pureMediaResolution($child, $anchor);
    }

    private function purePictureImage(DOMElement $picture): ?DOMElement
    {
        $image = null;
        if ( ! $this->collectPurePictureImage($picture, $image) ) {
            return null;
        }

        return $image;
    }

    private function collectPurePictureImage(DOMElement $element, ?DOMElement &$image): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return false;
                }
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return false;
            }

            $tagName = strtolower($child->tagName);
            if ( 'source' === $tagName ) {
                if ( ! $this->collectPurePictureImage($child, $image) ) {
                    return false;
                }
                continue;
            }
            if ( 'img' !== $tagName || $image instanceof DOMElement || ! $this->hasOnlyIgnorableChildren($child) ) {
                return false;
            }
            $image = $child;
        }

        return true;
    }

    private function hasOnlyIgnorableChildren(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }

            return false;
        }

        return true;
    }

    private function strictSingleMediaChild(DOMElement $element): ?DOMElement
    {
        $candidate = null;
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return null;
                }
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return null;
            }
            if ( $candidate instanceof DOMElement ) {
                return null;
            }
            $candidate = $child;
        }

        return $candidate;
    }

    /**
     * The nearest ancestor `<figure>` that wraps the matched container
     * through nothing but a chain of sole-element-child wrappers (a "frame"
     * div, a link anchor, ...), or null when no such figure exists. Reuses
     * {@see strictSingleMediaChild()} at each step so the chain matches the
     * exact wrapper shape the media-resolution walk itself already accepts —
     * a sibling of any kind (another tile, a caption, ...) stops the walk,
     * because the figure would then also own content this media-text block
     * does not represent.
     */
    private function enclosingSourceFigure(DOMElement $element): ?DOMElement
    {
        $child = $element;
        $node = $element->parentNode instanceof DOMElement ? $element->parentNode : null;
        while ( $node instanceof DOMElement ) {
            if ( $this->strictSingleMediaChild($node) !== $child ) {
                return null;
            }
            if ( 'figure' === strtolower($node->tagName) ) {
                return $node;
            }
            $child = $node;
            $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null;
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function styleDeclarations(string $style): array
    {
        $declarations = array();
        $important = array();
        foreach ( CssRuleAnalyzer::declarationList($style) as [ 'name' => $name, 'value' => $value ] ) {
            if ( '' === $name || '' === $value || CssPropertyName::startsLikeNumber($name) || ! $this->isValidMediaTextCssDeclaration($name, $value) ) {
                continue;
            }

            $valueIsImportant = $this->cssValueIsImportant($value);
            if ( isset($declarations[ $name ]) && ($important[ $name ] ?? false) && ! $valueIsImportant ) {
                continue;
            }

            $declarations[ $name ] = $value;
            $important[ $name ] = $valueIsImportant;
        }

        return $declarations;
    }

    private function hasGridTemplateColumns(string $style): bool
    {
        $declarations = $this->styleDeclarations($style);
        return '' !== $this->normalizedCssValue((string) ($declarations['grid-template-columns'] ?? ''));
    }

    private function mediaWidthFromContainerStyle(string $style, int $mediaIndex): ?int
    {
        $declarations = $this->styleDeclarations($style);
        $template = $this->normalizedCssValue((string) ($declarations['grid-template-columns'] ?? ''));
        if ( '' === $template ) {
            return null;
        }

        $tracks = \Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter::splitTopLevelWhitespace($template);
        if ( 2 !== count($tracks) ) {
            return null;
        }

        $mediaPercentage = $this->percentageValue($tracks[ $mediaIndex ]);
        if ( null !== $mediaPercentage ) {
            return $mediaPercentage;
        }

        // Core's own save shape pairs one percentage track with `auto`
        // (`N% auto` / `auto N%`), so an auto media track beside a percentage
        // text track expresses the complement.
        if ( 'auto' === strtolower(trim($tracks[ $mediaIndex ])) ) {
            $textPercentage = $this->percentageValue($tracks[ 0 === $mediaIndex ? 1 : 0 ]);
            if ( null !== $textPercentage ) {
                return 100 - $textPercentage;
            }
        }

        $firstFr  = $this->frValue($tracks[0]);
        $secondFr = $this->frValue($tracks[1]);
        if ( null === $firstFr || null === $secondFr || 0.0 >= $firstFr + $secondFr || ! is_finite($firstFr + $secondFr) ) {
            return null;
        }

        return (int) round(100 * ( 0 === $mediaIndex ? $firstFr : $secondFr ) / ($firstFr + $secondFr));
    }

    private function mediaWidthFromMediaStyle(string $style): ?int
    {
        $declarations = $this->styleDeclarations($style);
        foreach ( array( 'flex-basis', 'width' ) as $property ) {
            $value = $this->percentageValue($this->normalizedCssValue((string) ($declarations[ $property ] ?? '')));
            if ( null !== $value ) {
                return $value;
            }
        }

        return null;
    }

    private function takesShareOfRow(string $style): bool
    {
        return 0.0 < $this->flexGrow($style) || 100 > ( $this->mediaWidthFromMediaStyle($style) ?? 100 );
    }

    private function distributesFreeSpaceBetweenContentSizedPanes(string $containerStyle, string $textStyle, string $mediaStyle): bool
    {
        if ( 0.0 < $this->flexGrow($textStyle) || 0.0 < $this->flexGrow($mediaStyle) || null !== $this->mediaWidthFromMediaStyle($mediaStyle) ) {
            return false;
        }

        $justify = strtolower($this->normalizedCssValue((string) ($this->styleDeclarations($containerStyle)['justify-content'] ?? '')));

        return in_array($justify, array( 'space-between', 'space-around', 'space-evenly' ), true);
    }

    private function flexGrow(string $style): float
    {
        $grow = $this->normalizedCssValue((string) ($this->styleDeclarations($style)['flex-grow'] ?? ''));
        return is_numeric($grow) ? (float) $grow : 0.0;
    }

    private function containerDisplayType(string $style): ?string
    {
        $display = strtolower($this->normalizedCssValue((string) ($this->styleDeclarations($style)['display'] ?? '')));
        return array(
            'flex'        => 'flex',
            'inline-flex' => 'flex',
            'grid'        => 'grid',
            'inline-grid' => 'grid',
        )[ $display ] ?? null;
    }

    private function flexDirectionFromStyle(string $style): string
    {
        $direction = '';
        $directionIsImportant = false;
        $hasDirection = false;
        foreach ( CssRuleAnalyzer::declarationList($style) as [ 'name' => $name, 'value' => $rawValue ] ) {
            $value = strtolower($this->normalizedCssValue($rawValue));
            $candidate = null;
            if ( 'flex-direction' === $name ) {
                if ( ! $this->isValidMediaTextCssDeclaration($name, $rawValue) ) {
                    continue;
                }
                $candidate = $value;
            } elseif ( 'flex-flow' === $name ) {
                if ( ! $this->isValidMediaTextCssDeclaration($name, $rawValue) ) {
                    continue;
                }
                $candidate = 'row';
                foreach ( \Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter::splitTopLevelWhitespace($value) as $component ) {
                    if ( in_array($component, array( 'row', 'row-reverse', 'column', 'column-reverse' ), true) ) {
                        $candidate = $component;
                        break;
                    }
                }
            }

            if ( null === $candidate ) {
                continue;
            }

            $candidateIsImportant = $this->cssValueIsImportant($rawValue);
            if ( $hasDirection && $directionIsImportant && ! $candidateIsImportant ) {
                continue;
            }

            $direction = $candidate;
            $directionIsImportant = $candidateIsImportant;
            $hasDirection = true;
        }

        return $direction;
    }

    private function verticalAlignmentFromStyle(string $style): ?string
    {
        $declarations = $this->styleDeclarations($style);
        $alignItems = strtolower($this->normalizedCssValue((string) ($declarations['align-items'] ?? '')));

        return array(
            'flex-start' => 'top',
            'start'      => 'top',
            'center'     => 'center',
            'flex-end'   => 'bottom',
            'end'        => 'bottom',
        )[ $alignItems ] ?? null;
    }

    private function normalizedCssValue(string $value): string
    {
        return trim(preg_replace('/\s*!\s*important\s*$/i', '', $value) ?? $value);
    }

    private function cssValueIsImportant(string $value): bool
    {
        return 1 === preg_match('/\s*!\s*important\s*$/i', $value);
    }

    private function isValidMediaTextCssDeclaration(string $property, string $rawValue): bool
    {
        $value = strtolower($this->normalizedCssValue($rawValue));
        $cssWide = array( 'inherit', 'initial', 'revert', 'revert-layer', 'unset' );
        if ( in_array($value, $cssWide, true) ) {
            return true;
        }

        return CssValueInspector::isValidMediaTextLayoutValue($property, $value);
    }

    private function percentageValue(string $value): ?int
    {
        if ( ! preg_match('/^(?:\d+(?:\.\d*)?|\.\d+)%$/', trim($value), $matches) ) {
            return null;
        }

        $percentage = (float) rtrim($matches[0], '%');
        if ( 0 > $percentage || 100 < $percentage ) {
            return null;
        }

        return (int) round($percentage);
    }

    private function frValue(string $value): ?float
    {
        if ( ! preg_match('/^(?:\d+(?:\.\d*)?|\.\d+)fr$/i', trim($value), $matches) ) {
            return null;
        }

        return (float) substr($matches[0], 0, -2);
    }
}
