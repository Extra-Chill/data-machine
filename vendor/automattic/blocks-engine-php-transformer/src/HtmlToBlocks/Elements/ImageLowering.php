<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ImageDimensionResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NativeImageLeafPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackDiagnostic;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\BackgroundImageExtractor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ImageUrlResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LinkUrlSanitizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DeviceImageSources;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterializer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CoverStyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\ResponsiveMediaBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\Css\CssBackgroundShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use DOMElement;

final class ImageLowering
{
    public const RESPONSIVE_IMAGE_SOURCE_SIZE_CLASS = 'blocks-engine-responsive-image-source-size';
    public const BACKGROUND_IMAGE_CLASS = 'blocks-engine-background-image';
    public const BACKGROUND_IMAGE_HOST_CLASS = 'blocks-engine-background-image-host';
    /** An unsized background's image, alone in flow inside its table cell host. */
    public const BACKGROUND_IMAGE_CELL_CLASS = 'blocks-engine-background-image-cell';
    public const BACKGROUND_IMAGE_SCALE_CLASS_PREFIX = 'blocks-engine-background-image-';
    /** A core/image figure that is its source background host's own box. */
    public const BACKGROUND_IMAGE_FIGURE_HOST_CLASS = 'blocks-engine-background-image-figure-host';
    /**
     * Set on a host while a generated component converts it as one of its own
     * boxes (a carousel slide): the component styles that box as a group, so
     * the host keeps its group around the image instead of folding into it.
     */
    public const KEEP_BACKGROUND_HOST_BOX_ATTRIBUTE = 'data-blocks-engine-keep-background-host-box';

    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly BlockFactory $blockFactory,
        private readonly StyleResolver $styleResolver,
        private readonly BackgroundImageExtractor $backgroundImageExtractor,
        private readonly SourceElementDescription $sourceElementDescription,
        private readonly HtmlTransformerSession $session,
        private readonly ImageUrlResolver $imageUrls,
        private readonly ImageDimensionResolver $imageDimensions,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly ?RichTextMaterializer $richText = null
    ) {
    }

    /**
     * A caption is RichText like a paragraph, but it bypasses paragraph
     * lowering. Its inline elements keep their source markup and also carry
     * their resolved text colour inline, as paragraph RichText does, so the
     * caption's text colour is owned by the content instead of a retained
     * author class that silently overrides the block's colour control.
     * core/image has no caption colour support, so a colour a rule paints on
     * the caption itself moves to a mark around its content the same way.
     * An inline SVG icon becomes the same materialized RichText image object
     * a paragraph's icon becomes, so it survives in the caption.
     */
    private function captionContent(DOMElement $caption): string
    {
        if ( null === $this->richText ) {
            return SourceDom::innerHtml($caption);
        }
        $content = $this->richText->markupWithOwnedTextColors($caption, false, true);

        return $this->richText->contentWithMaterializedSvgImages($caption, $content) ?? $content;
    }

    /**
     * Binds each source caption element to the element that stands for it in
     * the emitted caption, so author rules written for the source caption
     * keep matching. The emitted caption can differ from the source: a colour
     * mark may wrap an element's content, and an inline SVG is an image
     * object. Source elements with no counterpart get no subject.
     *
     * @param list<array{0: DOMElement, 1: string}> $subjects
     */
    private function installCaptionSubjects(DOMElement $source, DOMElement $target, string $selector, array &$subjects): void
    {
        $sourceChildren = self::childElements($source);
        $targetChildren = self::childElements($target);
        if ( 1 === count($targetChildren) && self::isColorMark($targetChildren[0])
            && ! ( 1 === count($sourceChildren) && 'mark' === strtolower($sourceChildren[0]->tagName) ) ) {
            $selector .= ' > mark';
            $targetChildren = self::childElements($targetChildren[0]);
        }
        $position = 0;
        foreach ( $sourceChildren as $child ) {
            $match = $targetChildren[$position] ?? null;
            $sourceTag = strtolower($child->tagName);
            $targetTag = $match instanceof DOMElement ? strtolower($match->tagName) : '';
            if ( $sourceTag !== $targetTag && ! ( 'svg' === $sourceTag && 'img' === $targetTag ) ) {
                if ( 'svg' === $sourceTag ) {
                    continue;
                }
                return;
            }
            ++$position;
            $childSelector = $selector . ' > ' . $targetTag . ':nth-child(' . $position . ')';
            $subjects[] = array($child, $childSelector);
            if ( 'svg' !== $sourceTag && $match instanceof DOMElement ) {
                $this->installCaptionSubjects($child, $match, $childSelector, $subjects);
            }
        }
    }

    /** @return list<DOMElement> */
    private static function childElements(DOMElement $element): array
    {
        $children = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $children[] = $child;
            }
        }
        return $children;
    }

    private static function isColorMark(DOMElement $element): bool
    {
        return 'mark' === strtolower($element->tagName) && 'none' === SourceDom::attr($element, 'role');
    }

    /**
     * A box that paints a photo and holds nothing but an empty link stretched
     * over it (`<div class="photo"><a href style="position:absolute;inset:0">`)
     * is a linked image: the link is the photo's own destination, not text
     * content over a hero.
     *
     * @return array<string, mixed>|null
     */
    public function linkedBackgroundImageBlock(DOMElement $element): ?array
    {
        $link = null;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( $link instanceof DOMElement || 'a' !== strtolower($child->tagName) ) {
                    return null;
                }
                $link = $child;
            } elseif ( $child instanceof \DOMText && '' !== trim($child->textContent) ) {
                return null;
            }
        }
        if ( ! $link instanceof DOMElement
            || 0 < SourceDom::childElementCount($link)
            || '' !== trim($link->textContent)
            || '' !== SourceDom::attr($link, 'role')
            || '' === LinkUrlSanitizer::sanitize(SourceDom::attr($link, 'href'))
            || str_starts_with(trim(SourceDom::attr($link, 'href')), '#')
            || ! $this->styleResolver->positionedLayerCoversContainingBlock($link)
            || $this->styleResolver->generatesPseudoElementBox($link)
            || '' !== $this->backgroundImageExtractor->urlFromStyle($this->styleResolver->mergedPresentationStyle($link)) ) {
            return null;
        }
        // The link covers this box only when the box is its containing block.
        $host = $this->styleResolver->resolvedPresentationDeclarations($element);
        if ( in_array(CssValueInspector::declared($host, 'position'), array( '', 'static' ), true)
            && in_array(CssValueInspector::declared($host, 'transform'), array( '', 'none' ), true) ) {
            return null;
        }

        $block = $this->backgroundImageBlock($element, $link);
        $image = 'core/group' === ($block['blockName'] ?? '') ? ($block['innerBlocks'][0] ?? null) : $block;

        // Only a sized photo fills the box the link covers.
        return null !== $block && '' !== (string) ($image['attrs']['href'] ?? '') ? $block : null;
    }

    /**
     * @param DOMElement|null $link An empty link that covers the whole element.
     * @return array<string, mixed>|null
     */
    public function backgroundImageBlock(DOMElement $element, ?DOMElement $link = null): ?array
    {
        $style = $this->styleResolver->mergedPresentationStyle($element);
        $url = $this->backgroundImageExtractor->urlFromStyle($style);
        if ( '' === $url ) {
            return null;
        }

        $conditional = $this->styleResolver->conditionalStyle();
        if ( array() !== $conditional->declaredPresentation($element, 'background-image')->conditional()
            || array() !== $conditional->declaredPresentation($element, 'background')->conditional() ) {
            // Leave the paint on the host so projected author CSS keeps the
            // original cascade, including shorthand resets and no-image ranges.
            $attrs = $this->styleResolver->presentationAttributes($element);
            $attrs['className'] = SourceDom::mergeClassNames(
                (string) ($attrs['className'] ?? ''),
                $this->styleResolver->inlineStyle()->emptyElementBackgroundCarrierClassName($element, preserveCascade: true)
            );
            return $this->blocks->createBlock('core/group', $attrs, array(), $element);
        }

        // A `background` shorthand resets size and position, so whichever of
        // it and the longhands comes last supplies them.
        $declarations = $this->styleResolver->presentationDeclarations($element);
        $declarations = array_replace($declarations, self::backgroundGeometry($declarations));
        // The inline URL can be sized and positioned by author stylesheets,
        // including link/import media conditions active at the reference viewport.
        $author = $this->styleResolver->authorViewport->reference($element, array('background-size', 'background-position'));
        foreach (array('background-size', 'background-position') as $property) {
            $value = $conditional->declaredPresentation($element, $property)->resolvedValue();
            if ('' !== $value) {
                $declarations[$property] = $value;
            } elseif (isset($author[$property])) {
                $declarations[$property] = $author[$property];
            }
        }
        $declarations = array_replace($declarations, self::backgroundGeometry(SourceDeclarations::inline($element)));
        if ( (new CoverStyleResolver())->hasRepeatingBackground($style) ) {
            $attrs = $this->styleResolver->presentationAttributes($element);
            $attrs['style']['background'] = array_filter(array(
                'backgroundImage'    => array( 'url' => $this->imageUrls->resolvedAssetUrl($url) ),
                'backgroundRepeat'   => $declarations['background-repeat'] ?? 'repeat',
                // Core defaults a missing size to cover, not CSS's initial auto.
                'backgroundSize'     => $declarations['background-size'] ?? 'auto',
                'backgroundPosition' => $declarations['background-position'] ?? '',
            ), static fn ($value): bool => '' !== $value);

            return $this->blocks->createBlock('core/group', $attrs, array(), $element);
        }

        $background = (string) ($declarations['background-image'] ?? $declarations['background'] ?? 'url(' . $url . ')');
        $background = preg_replace('/\s*!\s*important\s*$/i', '', $background) ?? $background;
        $layers = $this->backgroundImageLayers($background);
        $urlLayer = null;
        foreach ( $layers as $index => $layer ) {
            if ( $url === $this->backgroundImageExtractor->urlFromStyle('background-image:' . $layer) ) {
                $urlLayer = $index;
                break;
            }
        }
        // A fixed background is sized and positioned against the viewport and
        // stays put while its box scrolls; an image filling the box can do
        // neither. Core's group background can, and keeps the photo
        // replaceable. It holds one image and no link or alternative text, so
        // a photo with any of those stays an image.
        $attachment = $this->fixedAttachment($element, $style);
        if ( null !== $attachment && null === $link && 1 === count($layers)
            && '' === $this->backgroundImageExtractor->altFromAttributes(SourceDom::htmlAttributes($element)) ) {
            $attrs = $this->styleResolver->presentationAttributes($element);
            $attrs['style']['background'] = array_filter(array(
                'backgroundImage'      => array( 'url' => $this->imageUrls->resolvedAssetUrl($url) ),
                'backgroundRepeat'     => self::backgroundRepeat($declarations),
                'backgroundSize'       => $declarations['background-size'] ?? 'auto',
                'backgroundPosition'   => $declarations['background-position'] ?? '',
                'backgroundAttachment' => $attachment,
            ), static fn ($value): bool => '' !== $value);

            return $this->blocks->createBlock('core/group', $attrs, array(), $element);
        }

        // Layered backgrounds list one size and position per layer; the image
        // takes its own layer's values (the list repeats when it is shorter).
        if ( null !== $urlLayer ) {
            foreach ( array('background-size', 'background-position') as $property ) {
                $values = CssValueSplitter::splitTopLevel((string) ($declarations[$property] ?? ''), array( ',' ));
                if ( 1 < count($values) ) {
                    $declarations[$property] = trim($values[$urlLayer % count($values)]);
                }
            }
        }

        $width = trim((string) ($declarations['width'] ?? ''));
        $height = trim((string) ($declarations['height'] ?? ''));
        $scale = strtolower(trim((string) ($declarations['background-size'] ?? '')));

        $sized = in_array($scale, array( 'cover', 'contain' ), true);
        $className = self::BACKGROUND_IMAGE_CLASS;
        $positionCarrier = '';
        if ( $sized ) {
            $className .= ' ' . self::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX . $scale;
            $position = CssValueInspector::carriableDeclarationValue((string) ($declarations['background-position'] ?? ''));
            // Backgrounds default to top-left, whereas object-position defaults to center.
            $position = '' !== $position ? $position : '0% 0%';
            // core/image cannot save object-position itself. The figure
            // carries the focal point and its direct or linked img inherits it, agreeing with
            // the image projection bridge's own `object-position:inherit`
            // (same specificity) whichever stylesheet loads last.
            $carrier = $this->session->layoutGeometryState()->allocateCarrier('background-image-position' . "\n" . $position);
            $this->session->layoutGeometryState()->registerRule($carrier, '.' . $carrier . '{object-position:' . $position . '}.' . $carrier . '>img,.' . $carrier . '>a>img{object-position:inherit}');
            $className .= ' ' . $carrier;
            $positionCarrier = $carrier;
        }

        // An empty sized host whose box core/image can carry becomes the
        // image figure itself (#4397): the figure takes the host's classes,
        // anchor and source identity, so every author rule sizes, rounds and
        // places it as it did the host, and its image fills it as the
        // background did.
        $alt = $this->backgroundImageExtractor->altFromAttributes(SourceDom::htmlAttributes($element));
        $linkAttrs = array();
        if ( $sized && $link instanceof DOMElement ) {
            $linkAttrs = $this->imageLinkAttributes($link, false);
            $alt = '' !== $alt ? $alt : $this->backgroundImageExtractor->altFromAttributes(SourceDom::htmlAttributes($link));
        }
        $hostAttrs = $sized ? $this->styleResolver->presentationAttributes($element) : array();
        if ( $sized
            && ! $element->hasAttribute(self::KEEP_BACKGROUND_HOST_BOX_ATTRIBUTE)
            && self::hostFoldsIntoFigure($hostAttrs)
            && ! $this->styleResolver->generatesPseudoElementBox($element) ) {
            if ( null !== $urlLayer ) {
                $layers[$urlLayer] = 'none';
            }
            $rule = '{background-image:' . implode(',', $layers) . ' !important}';
            $paint = $this->session->layoutGeometryState()->allocateCarrier('materialized-background' . "\n" . $rule);
            $this->session->layoutGeometryState()->registerRule($paint, ':root .' . $paint . $rule);
            $hostAttrs['className'] = SourceDom::mergeClassNames((string) ($hostAttrs['className'] ?? ''), $paint, $positionCarrier, self::BACKGROUND_IMAGE_FIGURE_HOST_CLASS, self::BACKGROUND_IMAGE_FIGURE_HOST_CLASS . '-' . $scale);
            $hostAttrs['url'] = $this->imageUrls->resolvedAssetUrl($url);
            $hostAttrs['alt'] = $alt;
            $hostAttrs['scale'] = $scale;
            $hostAttrs = array_merge($hostAttrs, $linkAttrs);

            return $this->blocks->createBlock('core/image', $hostAttrs, array(), $element);
        }

        // When the host survives below, only it owns the source identity.
        // Its synthetic paint must not acquire the host's selector markers;
        // it is still a figure the source never had.
        if ( $sized ) {
            $className .= ' ' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS;
        } elseif ( 'table-cell' === CssValueInspector::declared($declarations, 'display') ) {
            $className .= ' ' . self::BACKGROUND_IMAGE_CELL_CLASS;
        }
        $image = $this->blocks->createBlock('core/image', array_filter(array(
            'url'       => $this->imageUrls->resolvedAssetUrl($url),
            'alt'       => $alt,
            // A painted background never contributes intrinsic size, so the
            // materialized image resolves its box from the source element.
            // A sized one sits inside that element and fills its padding box:
            // restating the element's own width there would apply a percentage
            // twice, and core pairs a lone width with an inline `height:auto`
            // that lays the photo out at its intrinsic ratio.
            'className' => $className,
            'width'     => ! $sized && ! in_array(strtolower($width), array( '', 'auto' ), true) ? $width : '',
            'height'    => ! $sized && ! in_array(strtolower($height), array( '', 'auto' ), true) ? $height : '',
            'scale'     => $sized ? $scale : '',
            ...$linkAttrs,
        ), static fn (string $value): bool => '' !== $value), array(), $sized ? null : $element);

        if ( ! $sized ) {
            return $image;
        }

        // The image is now a child of the original painted box. Keep its
        // colour and other layers, but replace only the handed-off URL layer
        // with none (rather than shifting the remaining layers' geometry).
        if ( null !== $urlLayer ) {
            $layers[$urlLayer] = 'none';
        }
        $rule = '{background-image:' . implode(',', $layers) . ' !important}';
        $carrier = $this->session->layoutGeometryState()->allocateCarrier('materialized-background' . "\n" . $rule);
        $this->session->layoutGeometryState()->registerRule($carrier, ':root .' . $carrier . $rule);
        $attrs = $this->styleResolver->presentationAttributes($element);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $carrier, self::BACKGROUND_IMAGE_HOST_CLASS);
        if ( $this->styleResolver->generatesPseudoElementBox($element) ) {
            // A background paints beneath the element's own ::before and
            // ::after. The figure is a positioned child, so a positioned
            // ::before (an overlay wash, say) would paint under it in tree
            // order. Stack the figure below the host's generated content
            // inside a stacking context the host owns, so it never drops
            // behind the host's own background colour or its ancestors.
            $stackRule = '{isolation:isolate}';
            $stack = $this->session->layoutGeometryState()->allocateCarrier('background-image-under-generated-content' . "\n" . $stackRule);
            $this->session->layoutGeometryState()->registerRule($stack, ':root .' . $stack . $stackRule . ':root .' . $stack . '>.' . self::BACKGROUND_IMAGE_CLASS . '{z-index:-1}');
            $attrs['className'] = SourceDom::mergeClassNames((string) $attrs['className'], $stack);
        }
        return $this->blocks->createBlock('core/group', $attrs, array( $image ), $element);
    }

    /**
     * How a host fixes its background to the viewport: 'fixed' when it does
     * at every width, '' when a media rule decides (the author stylesheet
     * keeps matching the host, and an inline value would override it), or
     * null when the background always scrolls.
     */
    private function fixedAttachment(DOMElement $element, string $style): ?string
    {
        $covers = new CoverStyleResolver();
        $inline = SourceDeclarations::inline($element);
        $inlineOwns = isset($inline['background']) || isset($inline['background-attachment']);
        $conditional = array_filter(
            $this->styleResolver->conditionalStyle()->declaredPresentation($element, 'background-attachment')->conditional(),
            // An inline declaration, or a shorthand's reset, beats every
            // rule that is not important.
            static fn (string $value, string $queries): bool => '' !== $queries && ( ! $inlineOwns || CssValueInspector::isImportant($value) ),
            ARRAY_FILTER_USE_BOTH
        );
        $fixed = $covers->hasFixedBackgroundAttachment($style);
        if ( array() === $conditional ) {
            return $fixed ? 'fixed' : null;
        }
        foreach ( $conditional as $value ) {
            $fixed = $fixed || 'fixed' === CssValueInspector::comparable(CssValueInspector::withoutImportant($value));
        }

        return $fixed ? '' : null;
    }

    /**
     * The background repeat an ordered declaration list sets, from its
     * longhand or a later `background` shorthand.
     *
     * @param array<string, string> $declarations
     */
    private static function backgroundRepeat(array $declarations): string
    {
        $repeat = 'repeat';
        foreach ( $declarations as $property => $value ) {
            if ( 'background-repeat' === $property ) {
                $repeat = CssValueInspector::withoutImportant($value);
            } elseif ( 'background' === $property ) {
                $tokens = array_intersect(
                    CssValueSplitter::splitTopLevelWhitespace(strtolower(CssValueInspector::withoutImportant($value))),
                    array( 'repeat', 'no-repeat', 'repeat-x', 'repeat-y', 'round', 'space' )
                );
                $repeat = array() !== $tokens ? implode(' ', $tokens) : 'repeat';
            }
        }

        return $repeat;
    }

    /**
     * The background size and position an ordered declaration list sets,
     * from its longhands or a later `background` shorthand.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private static function backgroundGeometry(array $declarations): array
    {
        $geometry = array();
        foreach ( $declarations as $property => $value ) {
            if ( 'background' === $property ) {
                $geometry = array_replace($geometry, CssBackgroundShorthand::geometry($value));
            } elseif ( 'background-size' === $property || 'background-position' === $property ) {
                $geometry[$property] = $value;
            }
        }
        return $geometry;
    }

    /**
     * Whether a background host's own block attributes are ones core/image
     * saves on its figure: classes, an anchor, block metadata, and border,
     * shadow or margin styles. Anything else (padding, colour, layout, a
     * tag name other than the group's div) needs the group.
     *
     * @param array<string, mixed> $attrs
     */
    public static function hostFoldsIntoFigure(array $attrs): bool
    {
        if ( array() !== array_diff(array_keys($attrs), array( 'className', 'anchor', 'metadata', 'style' )) ) {
            return false;
        }
        $style = $attrs['style'] ?? array();
        if ( ! is_array($style) || array() !== array_diff(array_keys($style), array( 'border', 'shadow', 'spacing' )) ) {
            return false;
        }
        $spacing = $style['spacing'] ?? array();

        return is_array($spacing) && array() === array_diff(array_keys($spacing), array( 'margin' ));
    }

    /**
     * The image token of each background layer ('none' when a layer has
     * none). Shorthand layers also contain position, repeat and colour tokens.
     *
     * @return list<string>
     */
    private function backgroundImageLayers(string $background): array
    {
        $layers = array();
        foreach ( CssValueSplitter::splitTopLevel($background, array( ',' )) as $layer ) {
            $image = 'none';
            foreach ( CssValueSplitter::splitTopLevelWhitespace($layer) as $token ) {
                if ( preg_match('/^(?:url|[a-z-]*gradient|image|image-set|cross-fade|var)\(/i', $token) ) {
                    $image = $token;
                    break;
                }
            }
            $layers[] = $image;
        }
        return $layers;
    }

    /** @return array<string, mixed> */
    public function responsiveMediaBlock(DOMElement $element): array
    {
        if ( $this->hasUnsafeResponsiveImageSources($element) ) {
            return $this->responsiveImageFallbackBlock($element);
        }

        $this->session->requireGeneratedBlockRegistry()->register(ResponsiveMediaBlockGenerator::class, ( new ResponsiveMediaBlockGenerator() )->definition($this->session->requireGeneratedBlockRegistry()->namespace()));

        $overflowClass = $this->styleResolver->imageBox()->responsiveImageOverflowClassName($element);
        $contentElement = $element;
        if ( '' !== $overflowClass ) {
            $contentElement = clone $element;
            $contentElement->setAttribute('class', SourceDom::mergeClassNames($contentElement->getAttribute('class'), $overflowClass));
        }

        $sourceImages = array_merge(array($element), SourceDom::descendantElements($element));
        $contentImages = null;
        foreach ( $sourceImages as $index => $candidate ) {
            if ( ! $this->styleResolver->imageBox()->responsiveImageUsesSourceSize($candidate) ) {
                continue;
            }
            if ( null === $contentImages ) {
                if ( $contentElement === $element ) {
                    $contentElement = clone $element;
                }
                $contentImages = array_merge(array($contentElement), SourceDom::descendantElements($contentElement));
            }
            $target = $contentImages[$index];
            $target->setAttribute('class', SourceDom::mergeClassNames($target->getAttribute('class'), self::RESPONSIVE_IMAGE_SOURCE_SIZE_CLASS));
        }

        return $this->blocks->createBlock(
            $this->session->requireGeneratedBlockRegistry()->blockName(ResponsiveMediaBlockGenerator::LOCAL_NAME),
            array( 'content' => SourceDom::safeFallbackHtml($contentElement, $this->session->authorSelectorProjectionState()->tagMarkers()), 'kind' => 'media' ),
            array(),
            $element
        );
    }

    /** @return array<string, mixed> */
    private function responsiveImageFallbackBlock(DOMElement $element): array
    {
        if ( ! $this->hasUnsafeResponsiveImageSources($element) ) {
            $generated = $this->session->fallbackEmitter()->maybeGenerateCustomBlock(
                $element,
                $this->session->requireGeneratedBlockRegistry(),
                true
            );
            if ( null !== $generated ) {
                return $this->blocks->createBlock($generated['blockName'], $generated['attrs'], array(), $element);
            }
        }

        $boundedHtml = SourceDom::boundedFallbackHtml(SourceDom::safeFallbackHtml($element, $this->session->authorSelectorProjectionState()->tagMarkers()));
        $selector = SourceDom::elementSelector($element);
        if ( ! $this->session->transformationEvidenceState()->hasResponsiveImageFallback($selector) ) {
            $this->session->transformationEvidenceState()->recordResponsiveImageFallback($selector, FallbackDiagnostic::build(array(
                'type'            => 'html',
                'reason'          => 'responsive_image_fallback',
                'diagnostic_code' => 'html_responsive_image_fallback',
                'message'         => 'Responsive image sources were preserved as sanitized core/html because core/image cannot serialize srcset, sizes, or picture source selection.',
                'source_format'   => 'html',
                'tag'             => strtolower($element->tagName),
                'selector'        => $selector,
                'attributes'      => SourceDom::htmlAttributes($element),
                'context'         => $this->sourceElementDescription->sourceContext($element),
                'classification'  => $this->session->fallbackEmitter()->classifyFallbackSubtree($element),
                'html'            => $boundedHtml['html'],
                'html_bytes'      => $boundedHtml['bytes'],
                'html_truncated'  => $boundedHtml['truncated'],
            ), $this->session->transformationProvenanceState()->fallback()));
        }

        return $this->blocks->createBlock('core/html', array( 'content' => SourceDom::safeFallbackHtml($element, $this->session->authorSelectorProjectionState()->tagMarkers()) ), array(), $element);
    }

    public function hasUnsafeResponsiveImageSources(DOMElement $element): bool
    {
        foreach ( array_merge(array($element), SourceDom::descendantElements($element)) as $candidate ) {
            if ( ! $candidate instanceof DOMElement || ! in_array(strtolower($candidate->tagName), array( 'img', 'source' ), true) ) {
                continue;
            }

            foreach ( SrcsetParser::parse(SourceDom::attr($candidate, 'srcset')) as $source ) {
                if ( '' === $this->imageUrls->safeUrl($source['url'])
                    || preg_match('/^(?:javascript|blob)\s*:/i', trim($source['url'])) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether core/image takes over the link as its lightbox. A hidden label in the link needs the link itself. */
    private function imageLinkBecomesLightbox(DOMElement $link): bool
    {
        foreach ( $link->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->isHiddenImageLinkLabel($child) ) {
                return false;
            }
        }

        return $this->imageLinkOpensNativeLightbox($link);
    }

    /**
     * Link attributes for a gallery image from its slide's link. The link's
     * own classes stay behind: they may lay an empty link over the tile, and
     * core/image saves the link around the image instead.
     *
     * @return array<string, mixed>
     */
    public function slideLinkAttributes(DOMElement $link, DOMElement $image): array
    {
        if ( $this->imageLinkBecomesLightbox($link) ) {
            return array('lightbox' => array('enabled' => true));
        }
        $href = LinkUrlSanitizer::sanitize(SourceDom::attr($link, 'href'));
        if ( '' === $href ) {
            return array();
        }

        return array_filter(array(
            'alt'             => $this->linkedImageAlt($image, $link),
            'href'            => $href,
            'linkDestination' => 'custom',
            'linkTarget'      => SourceDom::attr($link, 'target'),
            'rel'             => SourceDom::attr($link, 'rel'),
        ), static fn (string $value): bool => '' !== trim($value));
    }

    /** Whether core/image saves the source link around the image. */
    private function imageKeepsLink(DOMElement $link): bool
    {
        return '' !== LinkUrlSanitizer::sanitize(SourceDom::attr($link, 'href')) && ! $this->imageLinkBecomesLightbox($link);
    }

    public function imageLinkOpensNativeLightbox(DOMElement $link): bool
    {
        $href = LinkUrlSanitizer::sanitize(SourceDom::attr($link, 'href'));
        if ( '' === $href ) {
            return false;
        }

        $path = (string) parse_url($href, PHP_URL_PATH);
        if ( 1 !== preg_match('/\.(?:jpe?g|png|gif|webp|avif|bmp)$/i', $path) ) {
            return false;
        }

        foreach ( array( 'data-lightbox', 'data-fancybox', 'data-featherlight', 'data-glightbox' ) as $attribute ) {
            if ( '' !== trim(SourceDom::attr($link, $attribute)) ) {
                return true;
            }
        }

        $identity = strtolower(SourceDom::attr($link, 'rel') . ' ' . SourceDom::attr($link, 'class'));

        return 1 === preg_match('/(?:^|[^a-z0-9])(?:lightbox|fancybox|colorbox|magnific|photoswipe|prettyphoto)(?:[^a-z0-9]|$)/', $identity);
    }

    /** @param array<int, array<string, mixed>> $blocks */
    public function enableNativeLightboxOnImages(array &$blocks): bool
    {
        $enabled = false;
        foreach ( $blocks as $index => $block ) {
            if ( ! is_array($block) ) {
                continue;
            }

            if ( 'core/image' === (string) ($block['blockName'] ?? '') ) {
                $attrs = ArrayField::array($block, 'attrs');
                if ( '' === (string) ($attrs['href'] ?? '') ) {
                    $attrs['lightbox'] = array( 'enabled' => true );
                    $blocks[ $index ] = $this->blockFactory->rebuild($block, $attrs);
                    $enabled = true;
                }
                continue;
            }

            if ( is_array($block['innerBlocks'] ?? null) && $this->enableNativeLightboxOnImages($blocks[ $index ]['innerBlocks']) ) {
                $enabled = true;
            }
        }

        return $enabled;
    }

    /**
     * Whether a link shows text beside its image. Hidden labels and
     * aria-hidden decoration do not count: core/image carries the link's name
     * through alt, so only visible text would be lost by lowering to an image.
     */
    public function hasVisibleLinkText(DOMElement $link): bool
    {
        foreach ( $link->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( 'true' === strtolower(SourceDom::attr($child, 'aria-hidden')) || $this->isHiddenImageLinkLabel($child) ) {
                    continue;
                }
                if ( $this->hasVisibleLinkText($child) ) {
                    return true;
                }
                continue;
            }
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent, " \t\n\r\0\x0B\u{00A0}") ) {
                return true;
            }
        }

        return false;
    }

    public function isHiddenImageLinkLabel(DOMElement $element): bool
    {
        if ( 0 < $element->getElementsByTagName('img')->length
            || 0 < $element->getElementsByTagName('svg')->length
            || in_array(strtolower($element->tagName), array('img', 'picture', 'svg', 'video', 'audio', 'button', 'input'), true) ) {
            return false;
        }
        $style = $this->styleResolver->resolvedPresentationDeclarations($element);
        return $element->hasAttribute('hidden')
            || 1 === preg_match('/(?:^|[\s_-])(?:visually-hidden|sr-only|screen-reader-only|screen-reader-text)(?:$|[\s_-])/', strtolower(SourceDom::attr($element, 'class')))
            || 'none' === strtolower(trim($style['display'] ?? ''))
            || 1 === preg_match('/^rect\(\s*0(?:px)?[\s,]+0(?:px)?[\s,]+0(?:px)?[\s,]+0(?:px)?\s*\)$/i', trim($style['clip'] ?? ''))
            || 'inset(50%)' === strtolower(str_replace(' ', '', $style['clip-path'] ?? ''))
            || in_array(strtolower(trim($style['visibility'] ?? '')), array('hidden', 'collapse'), true);
    }

    /**
     * Whether an author aspect ratio fixes the shape of the box an image fills:
     * the image's own, or one on the chain of boxes whose height it takes as
     * 100%. A centre crop for one box of a fixed shape is the same picture in
     * every box of that shape, so the captured rendition is correct at every
     * width; only a box whose shape follows the viewport needs the original.
     */
    private function boxKeepsItsShape(DOMElement $image): bool
    {
        $element = $image;
        for ( $depth = 0; $depth < 4 && $element instanceof DOMElement; ++$depth ) {
            $inline = array_column(CssRuleAnalyzer::declarations(SourceDom::attr($element, 'style'), array( 'aspect-ratio' )), 'value');
            $ratio = strtolower(CssValueInspector::withoutImportant(array() !== $inline ? (string) end($inline) : $this->styleResolver->conditionalStyle()->declaredPresentation($element, 'aspect-ratio')->resolvedValue()));
            if ( '' !== $ratio && 'auto' !== $ratio ) {
                return true;
            }
            $height = strtolower(trim($this->styleResolver->conditionalStyle()->declaredPresentation($element, 'height')->resolvedValue()));
            if ( $element === $image ) {
                $height = strtolower(trim((string) ($this->styleResolver->imageBox()->imageShapeDeclarations($image)['height']['value'] ?? $height)));
            }
            if ( '100%' !== CssValueInspector::withoutImportant($height) ) {
                return false;
            }
            $element = $element->parentNode;
        }

        return false;
    }

    /**
     * A box fill rendition covering a box the author sized is the original
     * covering that box: the builder re-requests the crop for the box each
     * viewport gives the image, so the captured file is the capture viewport's
     * crop only (a 1440x560 strip zooms into a 768x520 box). Lower the original
     * the rendition was cut from, so the attachment covers the box at every
     * width. The crop is about the centre, so only the default position agrees,
     * and the box must not take its size from the file.
     */
    private function replayBoxFillOriginal(DOMElement $image): void
    {
        $captured = $this->imageUrls->capturedOriginal($image);
        $original = $captured ?? $this->imageUrls->boxFillOriginalReference(SourceDom::attr($image, 'src'));
        if ( '' === $original ) {
            return;
        }
        foreach ( SrcsetParser::urls(SourceDom::attr($image, 'srcset')) as $candidate ) {
            // The signal describes src, not the other responsive candidates.
            if ( null !== $captured || $original !== $this->imageUrls->boxFillOriginalReference($candidate) ) {
                return;
            }
        }
        $shape = $this->styleResolver->imageBox()->imageShapeDeclarations($image);
        $value = fn (string $property): string => strtolower(CssValueInspector::withoutImportant(
            $this->styleResolver->customProperties->resolve((string) ($shape[$property]['value'] ?? ''), $image)
        ));
        if ( 'cover' !== $value('object-fit')
            || ! in_array($value('object-position'), array( '', 'center', 'center center', '50%', '50% 50%' ), true) ) {
            return;
        }
        $outOfFlow = in_array(strtolower($this->styleResolver->conditionalStyle()->declaredPresentation($image, 'position')->resolvedValue()), array( 'absolute', 'fixed' ), true);
        foreach ( array( 'width', 'height' ) as $axis ) {
            $size = $value($axis);
            // A percentage of an auto-height container is auto, the file's height.
            $definite = 1 === preg_match('/^\d*\.?\d+(?:px|r?em|vh|vw|svh|dvh|lvh)$/', $size)
                || (1 === preg_match('/^\d*\.?\d+%$/', $size) && ('width' === $axis || $outOfFlow));
            if ( ! $definite ) {
                return;
            }
        }
        if ( $this->boxKeepsItsShape($image) ) {
            return;
        }
        $image->setAttribute('src', $original);
        $image->removeAttribute('srcset');
        $image->removeAttribute('sizes');
    }

    /**
     * core/image keeps only the image inside its link, so the image is the
     * link's whole content and its alt is the link's accessible name. When the
     * source named the link with something else (`aria-label`, text such as a
     * screen-reader-only label, or a title) and left the image unnamed, carry
     * that name on the image rather than leave the link nameless.
     */
    private function linkedImageAlt(DOMElement $image, ?DOMElement $link): string
    {
        $alt = SourceDom::attr($image, 'alt');
        if ( ! $link instanceof DOMElement || '' !== trim($alt) ) {
            return $alt;
        }
        return $this->imageLinkAccessibleName($link, $image) ?: $alt;
    }

    public function imageLinkAccessibleName(DOMElement $link, DOMElement $image): string
    {
        $text = '';
        foreach ( $this->textNodesOutside($link, $image) as $node ) {
            $text .= ' ' . $node->textContent;
        }
        foreach ( array( trim(SourceDom::attr($link, 'aria-label')), trim(preg_replace('/\s+/u', ' ', $text) ?? ''), trim(SourceDom::attr($link, 'title')) ) as $name ) {
            if ( '' !== $name ) {
                return $name;
            }
        }
        return '';
    }

    /** @return list<\DOMText> */
    private function textNodesOutside(DOMElement $element, DOMElement $excluded): array
    {
        $nodes = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof \DOMText ) {
                $nodes[] = $child;
            } elseif ( $child instanceof DOMElement && ! $child->isSameNode($excluded)
                && ! $child->hasAttribute('hidden') && ! SourceDom::isAriaHidden($child)
                && ! in_array(strtolower($child->tagName), array( 'script', 'style', 'template', 'noscript', 'svg' ), true) ) {
                array_push($nodes, ...$this->textNodesOutside($child, $excluded));
            }
        }
        return $nodes;
    }

    /**
     * @param array<int, string> $figureMarkers Engine classes the caller knows the figure needs.
     * @param bool $keepsFrame The caller keeps the box between the figure and the image, so none of it folds into them.
     * @return array<string, mixed>|null
     */
    public function convertImage(DOMElement $image, ?DOMElement $figure = null, ?DOMElement $picture = null, ?DOMElement $link = null, bool $nativeImage = false, array $figureMarkers = array(), bool $keepsFrame = false, bool $allowEmpty = false): ?array
    {
        $foldedFrameFigure = $keepsFrame ? null : $figure;
        $this->imageDimensions->fillParentImageViewportPair($image);
        if ( null === $picture ) {
            $this->replayBoxFillOriginal($image);
        }
        if ( $picture instanceof DOMElement && $this->sourceElementClassifier->hasPictureSourceSelection($picture) ) {
            return $this->responsiveMediaBlock($link ?? $figure ?? $picture ?? $image);
        }
        // Outside <picture>, HTML defines a w-descriptor srcset as one image at
        // several resolutions, but real pages can list crops unlike src.
        // Preserve x families (whose rendered width depends on
        // density without a known display width) and other non-lowerable sources.
        $hasDisplayWidth = fn (): bool => $this->imageDimensions->hasAuthorDisplayWidth($image);
        // Independent gallery figures are editable images, not responsive
        // alternatives. Their authored selection travels in image metadata,
        // just as it does for native images without a figure wrapper.
        $mediaParent = ($figure ?? $image)->parentNode;
        $independentGalleryImage = $mediaParent instanceof DOMElement
            && $this->sourceElementClassifier->hasGalleryMediaItems($mediaParent)
            && ! $this->sourceElementClassifier->hasResponsiveMediaAlternatives($mediaParent);
        $observedWidths = null;
        $observedSource = '';
        // Local query aliases keep their density selection even when the box
        // evidence was captured before those URLs were made distinct.
        $sharedFileWidthFamily = null === $picture && $this->imageUrls->hasSharedFileWidthFamily($image);
        if ( ! $nativeImage && ! $independentGalleryImage && ! $sharedFileWidthFamily && $this->sourceElementClassifier->requiresResponsiveImageCarrier($image, $hasDisplayWidth) ) {
            // Complete box evidence can replace the size a width family derived
            // from candidate selection. The attachment can then own selection.
            if ( null === $picture && '' !== trim(SourceDom::attr($image, 'src')) && $this->sourceElementClassifier->hasWidthDescriptorFamily($image) ) {
                $observedWidths = $this->session->boxTreeWrapperEvidence()->borderBoxWidths($image);
                if ( null !== $observedWidths ) {
                    $observedSource = $this->imageUrls->observedWidthFamilySource($image, $observedWidths);
                }
            }
            if ( '' === $observedSource ) {
                return $this->responsiveMediaBlock($link ?? $figure ?? $picture ?? $image);
            }
        }
        // core/image saves no <picture>. Without a source figure or link, its
        // <figure> is the box that stands in for the picture, so the picture's
        // identity (and the author rules selecting it) moves there rather than
        // riding only in selection metadata where no saved markup carries it.
        // A linked picture keeps its box inside the link, where core cannot
        // put a figure.
        if ( null === $figure && null === $link && $picture instanceof DOMElement && $this->pictureCarriesIdentity($picture) ) {
            $figure = $picture;
        }

        $originalUrl = '' !== $observedSource ? $observedSource : $this->imageUrls->sourceUrl($image);
        $url = $this->imageUrls->resolvedAssetUrl($originalUrl);
        if ( '' === $url && (!$allowEmpty || '' !== $originalUrl || '' !== trim(SourceDom::attr($image, 'src'))) ) {
            return null;
        }

        $positionedByLink = null === $figure && $link instanceof DOMElement && $link === $image->parentNode
            && $this->imageKeepsLink($link) && $this->styleResolver->imageBox()->imageIsPositionedByLink($image);
        $attrs = $this->imagePresentationAttributes($image, $figure, $positionedByLink);
        // Site-logo's rounded style belongs to its wrapper, not the source
        // image. Keep the native style, but also give the replacement figure
        // the wrapper's radius: projected logo rules make a/img inherit it and
        // outrank core/image's zero-specificity rounded-image rule.
        $logo = $image->parentNode;
        if ( $logo instanceof DOMElement && 'a' === strtolower($logo->tagName) ) {
            $logo = $logo->parentNode;
        }
        if ( $logo instanceof DOMElement
            && SourceDom::hasClass($logo, 'wp-block-site-logo')
            && SourceDom::hasClass($logo, 'is-style-rounded') ) {
            $radius = array_intersect_key(
                $this->styleResolver->resolvedPresentationDeclarations($logo),
                array_flip(array('border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius'))
            );
            $attrs['className'] = SourceDom::mergeClassNames(
                (string) ($attrs['className'] ?? ''),
                'is-style-rounded',
                $this->styleResolver->inlineStyle()->inlineGeometryClassName($logo, array(), array_keys($radius), $radius)
            );
        }
        // Boxes flattened between the figure and the image take their inline
        // custom properties with them, yet the image's `var()` readers inherit
        // them (`<div style="--width:118px"><img>` under `.logo img{width:
        // var(--width)}`). Restate them on the figure, innermost box last.
        if ( $figure instanceof DOMElement ) {
            $flattened = array();
            for ( $node = $image->parentNode; $node instanceof DOMElement && ! $node->isSameNode($figure); $node = $node->parentNode ) {
                if ( $node !== $picture && $node !== $link ) {
                    array_unshift($flattened, $node);
                }
            }
            foreach ( $node instanceof DOMElement ? $flattened : array() as $node ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $this->styleResolver->inlineStyle()->inlineCustomPropertyCarrierClassName($node));
            }
        }
        $width = $this->imageDimensions->imageDisplayDimension($image, 'width');
        $height = $this->imageDimensions->imageDisplayDimension($image, 'height');
        if ( ( '' !== $this->imageDimensions->parentSizedDimension($image, 'width')
                || '' !== $this->imageDimensions->parentSizedDimension($image, 'height') )
            && ! $this->imageDimensions->fillsGridArea($image) ) {
            // An image that fills a fixed-size sizing wrapper on both axes (an
            // avatar `.av{width:36px;height:36px} .av img{width:100%;height:100%}`,
            // or `width:inherit;height:inherit` under the same wrapper)
            // has a fixed used size. Wrappers can be flattened or restyled by
            // core, so carry that size itself rather than a percentage of a
            // box that may no longer exist.
            $fixedSize = $this->imageDimensions->fixedPixelSize($image);
            if ( null !== $fixedSize['width'] && null !== $fixedSize['height'] ) {
                $width = $this->cssPixelValue($fixedSize['width']);
                $height = $this->cssPixelValue($fixedSize['height']);
            }
        }
        if ( '100%' === $width && $foldedFrameFigure instanceof DOMElement && $this->imageDimensions->fillsShrinkToFitFrame($image, $foldedFrameFigure) ) {
            $width = 'auto';
            $lineAlign = $link instanceof DOMElement ? '' : $this->imageDimensions->inlineFrameVerticalAlign($image, $foldedFrameFigure);
            if ( '' !== $lineAlign ) {
                // The frame sat on the figure's line, where `text-align`
                // placed it. Its image takes that place; the projected block
                // display would pin it to the start of the figure.
                $geometry = $this->session->layoutGeometryState();
                $carrier = $geometry->allocateCarrier('image-inline-frame' . "\n" . $lineAlign);
                $geometry->registerRule($carrier, ':root figure.' . $carrier . '>img{display:inline-block!important;vertical-align:' . $lineAlign . '!important}');
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $carrier);
            }
        }
        if ( array() !== $this->styleResolver->imageBox()->flattenedImageFrameBox($image, $foldedFrameFigure) ) {
            // The folded frame derives height from its ratio. The source's
            // percentage height referred to the wrapper we no longer emit.
            $height = '';
        }
        if ( '' !== $width || '' !== $height ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), 'is-resized');
        }
        $ownWidth = '' === $width ? $this->imageDimensions->attributeWidthBelowConditionalRules($image) : '';
        if ( '' !== $ownWidth ) {
            $geometry = $this->session->layoutGeometryState();
            $carrier = $geometry->allocateCarrier('image-own-width' . "\n" . $ownWidth);
            $geometry->registerRule($carrier, ':where(.' . $carrier . '>img,.' . $carrier . '>a>img){width:' . $ownWidth . '}');
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $carrier);
        }

        $attrs = array_filter(array_merge($attrs, array(
            'url'    => $url,
            'alt'    => $this->linkedImageAlt($image, $link),
            'title'  => SourceDom::attr($image, 'title'),
            'width'  => $width,
            'height' => $height,
        )), static fn ($value): bool => '' !== $value);

        $attrs = array_filter(array_merge($attrs, $this->imageIdentityAttributes($image, $figure)), static fn ($value): bool => '' !== $value);
        if ( '' !== $url ) {
            $attrs = array_filter(array_merge($attrs, $this->assetMetadataImageAttributes($originalUrl)), static fn ($value): bool => '' !== $value);
        } else {
            // Core saves an img without src. An empty alt keeps it unpainted.
            $attrs['alt'] = '';
        }

        // A shape constraint (aspect-ratio + object-fit) applied to the <img> via
        // a wrapper the transform flattens (e.g. `.hero-frame img`) is lost once
        // the carrier element is gone. Promote it to native aspectRatio/scale
        // attributes so WordPress reproduces the authored crop. `+` never
        // overrides an attribute already resolved above. A property a source
        // condition also sets stays in the projected stylesheet instead, so
        // the saved inline style cannot outrank the conditioned value.
        $shape = $this->imageDimensions->shapeConstraint($image, $width, $height);
        $lowered = $this->imageDimensions->shapeConstraintAttributes($image, $shape);
        $attrs += $lowered;
        // A fixed width AND height that already state the promoted ratio are the
        // image's used size (a 42px x 42px avatar with `aspect-ratio:42/42`),
        // not file metadata competing with a stylesheet-owned crop. Keep them
        // beside aspectRatio/scale; dropping them would let the image render
        // at the uploaded file's natural size.
        if (isset($shape['aspectRatio'])
            && ! $this->imageDimensions->statesAspectRatio((string) ($attrs['width'] ?? ''), (string) ($attrs['height'] ?? ''), (string) $shape['aspectRatio'])
        ) {
            $intrinsic = array();
            foreach (array( 'width', 'height' ) as $property) {
                $intrinsic[$property] = $this->imageDimensions->imageDimensionIsIntrinsicAttribute($image, $property);
            }
            foreach (array( 'width', 'height' ) as $property) {
                $other = 'width' === $property ? 'height' : 'width';
                // An HTML dimension is a presentational hint for the CSS
                // property of the same name. When author CSS states the other
                // axis and leaves this one alone, the hint is this axis' used
                // size and aspect-ratio no longer applies (both axes are
                // definite), so it stays. Only a pair the CSS leaves wholly
                // to the attributes describes the file rather than the box.
                if ($intrinsic[$property] && ($intrinsic[$other] || '' === (string) ($attrs[$other] ?? ''))) {
                    // HTML dimensions describe the file, not a stylesheet-owned
                    // crop. Keeping either as a core/image style overrides it.
                    unset($attrs[$property]);
                }
            }
        }

        // core/image's save() puts className on the <figure>, never the
        // descendant <img>. A box the author established with min-width/
        // max-width/min-height/max-height — or a width/height the native
        // attribute resolution above could not carry — needs to reach the
        // <img> itself or nothing renders it. Carry it through the same
        // be-inline-geometry primitive materialized SVG artwork already uses
        // for its own box (see SvgMaterializer), targeting a descendant `img`
        // selector so a source anchor still wrapping the image does not
        // matter.
        //
        // A free axis the author resolved to `auto` (Tailwind's `w-auto`/
        // `h-auto`, or a plain `width:auto`) is the same condition that
        // already suppressed this axis's native width/height attribute above
        // — reuse that exact detection rather than re-deriving it, so the
        // carrier restates the author's `auto` instead of leaving the axis
        // to whichever `width`/`height` core's own block-library stylesheet
        // declares for `.wp-block-image img` in the current rendering
        // context (frontend `width:auto` vs. editor-canvas `width:100%`).
        $boxCarrier = $this->styleResolver->imageBox()->imageBoxConstraintClassName(
            $image,
            (string) ($attrs['width'] ?? ''),
            (string) ($attrs['height'] ?? ''),
            isset($lowered['aspectRatio']),
            '' === (string) ($attrs['width'] ?? '') && $this->imageDimensions->authorResolvesDimensionToAuto($image, 'width'),
            '' === (string) ($attrs['height'] ?? '') && $this->imageDimensions->authorResolvesDimensionToAuto($image, 'height'),
            $foldedFrameFigure
        );
        if ( '' !== $boxCarrier ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $boxCarrier);
        }

        $paddedCap = $this->styleResolver->imageBox()->paddedFigureImageCapClassName($image);
        if ( '' !== $paddedCap ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $paddedCap);
        }

        $frameOverflow = $this->styleResolver->imageBox()->flattenedImageFrameOverflowClassName($image, $foldedFrameFigure);
        if ( '' !== $frameOverflow ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $frameOverflow);
        }

        if ( null !== $observedWidths ) {
            $attrs['className'] = SourceDom::mergeClassNames(
                (string) ($attrs['className'] ?? ''),
                $this->observedSourceSizeClassName($image, $observedWidths)
            );
        } elseif ( null === $picture
            && ($sharedFileWidthFamily || $this->sourceElementClassifier->hasSameResourceWidthFamily($image))
            && $this->styleResolver->imageBox()->responsiveImageUsesSourceSize($image)
            && ! $hasDisplayWidth() ) {
            // Let the browser's selected density size the image. For an
            // identical-URL family, retain the existing captured-size carrier;
            // for distinct queries it can override the corrected selection.
            $attrs['className'] = SourceDom::mergeClassNames(
                (string) ($attrs['className'] ?? ''),
                self::RESPONSIVE_IMAGE_SOURCE_SIZE_CLASS,
                $sharedFileWidthFamily ? '' : $this->observedSourceSizeClassName(null, $this->session->boxTreeWrapperEvidence()->borderBoxWidths($image))
            );
        }

        if ( $figure instanceof DOMElement ) {
            $caption = SourceDom::firstChildElement($figure, 'figcaption');
            if ( $caption instanceof DOMElement ) {
                $attrs['caption'] = $this->captionContent($caption);
                // Core saves only wp-element-caption on this inner part. Bind
                // author rules to a figure carrier, including rich-text subjects
                // whose selectors depended on the source caption's classes.
                $projections = $this->session->authorSelectorProjectionState();
                $captionCarrier = $projections->ensureSemanticMarker($caption->getNodePath() ?? '');
                $captionSelector = '.' . $captionCarrier . ' > figcaption.wp-element-caption';
                $subjects = array(array($caption, $captionSelector));
                $emitted = HtmlSerialization::parseFragment('<body>' . $attrs['caption'] . '</body>')->getElementsByTagName('body')->item(0);
                if ( $emitted instanceof DOMElement ) {
                    $this->installCaptionSubjects($caption, $emitted, $captionSelector, $subjects);
                }
                foreach ( $subjects as [ $subject, $selector ] ) {
                    $projections->installInnerSubject($subject->getNodePath() ?? '', $selector);
                }
                $captionMarginClassName = $this->styleResolver->imageBox()->imageCaptionMarginClassName($caption);
                if ( '' !== $captionMarginClassName ) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $captionMarginClassName);
                }
                $attrs['className'] = SourceDom::mergeClassNames(
                    (string) ($attrs['className'] ?? ''),
                    $this->styleResolver->imageBox()->figurePartInlineStyleClassName($caption, 'figcaption'),
                    $captionCarrier
                );
            }
            if ( UserAgentMarginBox::figureKeepsBrowserMargin($figure, $this->styleResolver) ) {
                $attrs = UserAgentMarginBox::withClass($attrs, $figure);
            }
        }

        $linkAnchor = '';
        if ( $link instanceof DOMElement ) {
            $linkAnchor = SourceDom::anchorAttributeValue(SourceDom::attr($link, 'id'));
            if ( '' !== $linkAnchor ) {
                $selectorAnchor = SourceDom::safeAnchor($linkAnchor);
                if ( '' !== $selectorAnchor ) {
                    $projections = $this->session->authorSelectorProjectionState();
                    $projections->installImageLinkMarker($selectorAnchor, $link->getNodePath() ?? '');
                    $attrs['className'] = SourceDom::mergeClassNames(
                        (string) ($attrs['className'] ?? ''),
                        ...$projections->semanticCarrierClasses($projections->ensureImageWrapperMarker($image->getNodePath() ?? ''), $image->getNodePath() ?? '')
                    );
                }
                if ( empty($attrs['anchor']) || $linkAnchor === $attrs['anchor'] ) {
                    $attrs['anchor'] = $linkAnchor;
                    $linkAnchor = '';
                }
            }
            // A source link whose only job is to open the same image larger is
            // a lightbox trigger, not a destination. Core owns that behavior
            // natively, so project it onto the image instead of leaving a link
            // that navigates away from the page. Core ignores its lightbox when
            // the image also carries a link, so the link attributes are dropped.
            if ( $this->imageLinkBecomesLightbox($link) ) {
                $attrs['lightbox'] = array( 'enabled' => true );
            } elseif ( $this->imageKeepsLink($link) ) {
                if ('' !== $this->session->authorStyleAnalysis()->combinedCss()) {
                    $projections = $this->session->authorSelectorProjectionState();
                    $path = $link->getNodePath() ?? '';
                    $marker = $projections->ensureSemanticMarker($path);
                    $projections->installInnerSubject($path, ':where(.' . $marker . ')', '', true);
                }
                $attrs = array_filter(array_merge($attrs, $this->imageLinkAttributes($link, $positionedByLink)), static fn ($value): bool => '' !== $value);
                if ( $figure instanceof DOMElement && SourceDom::elementContains($link, $figure) ) {
                    // The source link wrapped the container; core/image moves it
                    // inside. It must not insert a new containing block or line
                    // box between that container and an absolutely positioned
                    // image. A static block keeps the link focusable, which
                    // `display:contents` does not in Chromium.
                    $geometry = $this->session->layoutGeometryState();
                    $carrier = $geometry->allocateCarrier('image-link-container-swap');
                    // In a flex or grid container the image was the item, sized
                    // against the container's content box. The link is the item
                    // now: it fills that box and lays the image out the same
                    // way, or percentage sizes resolve against the shrunken link.
                    $laysOutImage = ! SourceDom::firstChildElement($figure, 'figcaption') instanceof DOMElement
                        && array() !== preg_grep('/^(?:inline-)?(?:flex|grid)\b/i', $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($figure, array( 'display' ))['display'] ?? array());
                    $box = $laysOutImage
                        ? 'display:inherit!important;flex-direction:inherit!important;align-items:inherit!important;justify-content:inherit!important;justify-items:inherit!important;box-sizing:border-box!important;width:100%!important;height:100%!important'
                        : 'display:block!important;width:auto!important;height:auto!important';
                    $geometry->registerRule($carrier, ':root figure.' . $carrier . '>a{position:static!important;' . $box . '}');
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $carrier);
                }
            }
        }

        // A hidden layout placeholder does not paint the card thumbnail. Keep
        // the wrapper's painted image on the leaf before wrappers are flattened.
        // The normal URL resolver and site-plan tokenization own this URL too.
        $presentation = $this->styleResolver->authorViewport->collapsed($image, array('opacity', 'visibility'))
            + $this->styleResolver->resolvedSourceStateDeclarations($image);
        $opacity = CssValueInspector::comparable((string) ($presentation['opacity'] ?? ''));
        $visibility = CssValueInspector::comparable((string) ($presentation['visibility'] ?? ''));
        if (('' !== $opacity && is_numeric($opacity) && 0.0 === (float) $opacity)
            || 'hidden' === $visibility
        ) {
            $wrapper = $image->parentNode;
            if ($wrapper instanceof DOMElement) {
                $background = $this->backgroundImageExtractor->urlFromStyle($this->styleResolver->mergedPresentationStyle($wrapper));
                if (null !== $background && '' !== $background) {
                    $attrs['metadata']['blocksEngineVisibleImage'] = array('url' => $this->imageUrls->resolvedAssetUrl($background));
                }
            }
        }

        // A linked image may become a listing card's per-post featured image.
        // Its authored width/height state the box the card reserved, which the
        // lowered figure no longer carries once author CSS makes it fluid.
        if ( $link instanceof DOMElement ) {
            $intrinsicWidth = trim(SourceDom::attr($image, 'width'));
            $intrinsicHeight = trim(SourceDom::attr($image, 'height'));
            if ( 1 === preg_match('/^[1-9]\d{0,5}$/', $intrinsicWidth) && 1 === preg_match('/^[1-9]\d{0,5}$/', $intrinsicHeight) ) {
                $attrs['metadata'] = array_merge(ArrayField::array($attrs, 'metadata'), array( 'blocksEngineIntrinsicSize' => array( 'width' => (int) $intrinsicWidth, 'height' => (int) $intrinsicHeight ) ));
            }
        }

        if ('' === $url) {
            // The factory also emits this scope class on the figure. Include
            // it in className so core's save() can reproduce the empty block.
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), 'blocks-engine-image');
        }
        $savedUrl = (string) ($attrs['url'] ?? '');
        $selection = $this->authoredImageSelection($image, $savedUrl, $picture, $figure === $picture, null === $observedWidths);
        $selection = array_merge($selection, DeviceImageSources::selection($image, fn (string $url): string => $this->imageUrls->resolvedAssetUrl($url)));
        if ( isset($selection['sources']) ) {
            $selection += array( 'src' => $savedUrl );
        }
        $deviceInline = self::deviceImageStyles($image);
        if ( '' !== $deviceInline ) {
            $selection += array( 'src' => $savedUrl );
            $selection['deviceInline'] = $deviceInline;
        }
        if ( array() !== $selection ) {
            $attrs['metadata'] = array_merge(ArrayField::array($attrs, 'metadata'), array( 'blocksEngineImageSelection' => $selection ));
        }
        $imageMap = $this->imageMap($image, $savedUrl);
        if ( array() !== $imageMap ) {
            $attrs['metadata'] = array_merge(ArrayField::array($attrs, 'metadata'), array( 'blocksEngineImageMap' => $imageMap ));
        }

        // A figure the engine synthesized holds an image that sat outside one.
        if ($figure instanceof DOMElement && ! in_array(SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS, SourceDom::tokens(SourceDom::attr($figure, 'class')), true)) {
            $attrs['className'] = SourceDom::mergeClassNames(
                (string) ($attrs['className'] ?? ''),
                $this->styleResolver->imageBox()->figurePartInlineStyleClassName($image, 'img')
            );
            $imagePresentation = SourceDeclarations::inline($image);
            foreach (array('display', 'vertical-align') as $property) {
                if (! isset($imagePresentation[$property])) {
                    $value = $this->styleResolver->conditionalStyle()->declaredPresentation($image, $property)->resolvedValue();
                    if ('' !== $value) $imagePresentation[$property] = $value;
                }
            }
            $display = $imagePresentation['display'] ?? $this->styleResolver->defaultTagDisplay($image);
            if ('inline' === CssValueInspector::comparable($display)) {
                // Retain the authored figure box; only the replaced leaf was inline.
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), SourceBlockAttributeProjector::INLINE_IMAGE_LEAF_CLASS);
                if ('baseline' === CssValueInspector::comparable($imagePresentation['vertical-align'] ?? 'baseline')) {
                    // Core's bottom alignment would remove the source line-box strut.
                    $attrs['className'] = SourceDom::mergeClassNames((string) $attrs['className'], SourceBlockAttributeProjector::BASELINE_IMAGE_LEAF_CLASS);
                    if ($link instanceof DOMElement) {
                        $linkPresentation = SourceDeclarations::inline($link);
                        foreach (array('display', 'vertical-align') as $property) {
                            if (! isset($linkPresentation[$property])) {
                                $value = $this->styleResolver->conditionalStyle()->declaredPresentation($link, $property)->resolvedValue();
                                if ('' !== $value) $linkPresentation[$property] = $value;
                            }
                        }
                        if ('inline' === CssValueInspector::comparable($linkPresentation['display'] ?? $this->styleResolver->defaultTagDisplay($link))
                            && 'baseline' === CssValueInspector::comparable($linkPresentation['vertical-align'] ?? 'baseline')) {
                            $attrs['className'] = SourceDom::mergeClassNames((string) $attrs['className'], SourceBlockAttributeProjector::INLINE_IMAGE_LINK_CLASS);
                        }
                    }
                }
            }
        } elseif ($link instanceof DOMElement && $this->isBlockImageInInlineLink($image, $link)) {
            // The source's block-level image broke out of its inline link and
            // sized and aligned (e.g. `mx-auto`) against the link's container,
            // which the synthetic figure now stands in for. Core's inline-block
            // anchor would shrink-wrap the image and pin it to the line start;
            // keep the source link inline so the image lays out on the figure.
            // A floated source image escaped its inline link the same way, so
            // following siblings wrapped beside it; an inline-block anchor
            // would contain the float and push that text below the image.
            // An inline image's percentage width reads that container too; an
            // inline-block anchor would shrink to the image's own width, and
            // would first give up the link's side margins.
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), SourceBlockAttributeProjector::INLINE_IMAGE_LINK_CLASS);
        }
        if ( array() !== $figureMarkers ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ...$figureMarkers);
        }
        $block = $this->blocks->createBlock('core/image', $attrs, array(), $figure ?? $image);
        // core/image saves the class list and anchor on the <figure>; an author
        // subject naming the <img> by class or id must find them there.
        $this->session->authorSelectorProjectionState()->recordImageFigure(
            $image->getNodePath() ?? '',
            (string) ( $block['attrs']['className'] ?? '' ),
            (string) ( $block['attrs']['anchor'] ?? '' ),
            $link instanceof DOMElement,
            $positionedByLink || $this->imageNeedsSeparateFigureBox($image, $figure)
                ? $this->session->authorSelectorProjectionState()->imageWrapperMarker($image->getNodePath() ?? '') : '',
            (string) ( $block['attrs']['linkClass'] ?? '' )
        );
        if ( '' !== $linkAnchor ) {
            // A native image has only one anchor. Keep an existing figure/image
            // identity and the link's fragment target on separate native hosts.
            return $this->blocks->createBlock('core/group', array(
                'anchor' => $linkAnchor,
                'layout' => array('type' => 'default'),
            ), array($block));
        }

        return $block;
    }

    /**
     * How each captured device sizes and crops the image itself, for the
     * overlay to apply on the `<img>`. The block's root is the figure, which
     * takes the evidence of the element it stands for, and that can be a host
     * around the image.
     */
    private static function deviceImageStyles(DOMElement $image): string
    {
        $devices = json_decode($image->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
        $box = static fn (array $declarations): array => array_intersect_key($declarations, array_flip(array( 'width', 'height', 'aspect-ratio', 'object-fit', 'object-position' )));
        $own = $box(SourceDeclarations::inline($image));
        $styles = array();
        foreach ( is_array($devices) ? $devices : array() as $device => $style ) {
            $declared = is_string($style) ? $box(SourceDeclarations::parse($style)) : array();
            if ( array() !== $declared && $declared !== $own ) {
                $styles[$device] = implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($declared), $declared));
            }
        }
        return array() === $styles ? '' : (string) json_encode($styles, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The authored candidates, slot sizes and loading of a lowered family.
     *
     * core/image saves no srcset or sizes, and attachment-generated candidates
     * describe file widths rather than authored descriptors, so the browser
     * would select different bytes. The selection rides in block metadata and
     * is restored at render while the image still shows the source `src`.
     * Authored `loading` belongs to it: when candidates share a URL, the first
     * fetch fixes the image's density, so eager and lazy copies render apart.
     *
     * A src-only image keeps just its authored `loading` and `fetchpriority`:
     * core/image saves neither, and core's default would load the first
     * content images eagerly although the source deferred them. An image
     * without authored values records nothing, so core's defaults apply.
     *
     * @return array<string, mixed>
     */
    private function authoredImageSelection(DOMElement $image, string $src, ?DOMElement $picture, bool $pictureIsFigure, bool $replayCandidates): array
    {
        $loading       = strtolower(trim(SourceDom::attr($image, 'loading')));
        $loading       = in_array($loading, array( 'lazy', 'eager' ), true) ? $loading : '';
        $fetchpriority = strtolower(trim(SourceDom::attr($image, 'fetchpriority')));
        $fetchpriority = in_array($fetchpriority, array( 'high', 'low', 'auto' ), true) ? $fetchpriority : '';
        // Captured renditions and observation-sized families don't replay
        // candidates, but retain their authored loading hints.
        $rendered = null !== $picture && '' !== SourceDom::capturedPictureRendition($image);
        if ( ! $replayCandidates || $rendered || (null === $picture && array() === SrcsetParser::parse(SourceDom::attr($image, 'srcset'))) ) {
            // A family that replays no candidates of its own says so, even
            // without loading hints: the single-source runtime otherwise
            // suppresses WordPress's generated candidates.
            if ( $replayCandidates && '' === $loading && '' === $fetchpriority ) {
                return array();
            }
            return array_filter(array(
                'src'           => $src,
                'loading'       => $loading,
                'fetchpriority' => $fetchpriority,
            ), static fn (string $value): bool => '' !== $value) + ( $replayCandidates ? array() : array( 'generatedCandidates' => true ) );
        }
        if ( $this->hasUnsafeResponsiveImageSources($picture ?? $image) ) {
            return array();
        }
        $sizes   = trim(SourceDom::attr($image, 'sizes'));

        // The HTML spec applies the `auto` keyword only to lazy-loaded images;
        // any other image ignores a leading `auto` and uses the rest of the
        // list (`auto, 50vw` is `50vw`, a bare `auto` is no sizes at all).
        if ( 'lazy' !== $loading ) {
            $sizes = (string) preg_replace('/^auto(?:\s*,\s*|$)/i', '', $sizes, 1);
        }

        $selection = array_filter(array(
            'src'     => $src,
            'srcset'  => SrcsetParser::rewrite(SourceDom::attr($image, 'srcset'), fn (string $url): string => $this->imageUrls->resolvedAssetUrl($url)),
            'sizes'   => $sizes,
            'loading' => $loading,
        ), static fn (string $value): bool => '' !== $value);
        if ( $picture instanceof DOMElement ) {
            $selection['image'] = array();
            // The figure carries what the source gave a plain image.
            foreach ( $picture->hasAttribute(CaptureEvidence::DEVICE_SOURCES) ? array() : array('class', 'style', 'id') as $name ) {
                if ( $image->hasAttribute($name) ) {
                    $selection['image'][$name] = SourceDom::attr($image, $name);
                }
            }
            $selection['picture'] = array();
            // The figure already carries the identity of a picture it stands
            // in for; restoring it on the picture would apply its rules twice.
            foreach ( $pictureIsFigure ? array() : $picture->attributes as $attribute ) {
                if ( CaptureEvidence::DEVICE_SOURCES === $attribute->name ) {
                    continue;
                }
                if ( in_array($attribute->name, array('class', 'style', 'id', 'title', 'dir', 'lang', 'hidden', 'role'), true) || str_starts_with($attribute->name, 'aria-') || str_starts_with($attribute->name, 'data-') ) {
                    $selection['picture'][$attribute->name] = $attribute->value;
                }
            }
            $selection['sources'] = array();
            foreach ( $picture->getElementsByTagName('source') as $source ) {
                $attributes = array();
                foreach ( array('media', 'type', 'srcset', 'sizes') as $name ) {
                    if ( $source->hasAttribute($name) ) {
                        $attributes[$name] = 'srcset' === $name
                            ? SrcsetParser::rewrite(SourceDom::attr($source, $name), fn (string $url): string => $this->imageUrls->resolvedAssetUrl($url))
                            : SourceDom::attr($source, $name);
                    }
                }
                $selection['sources'][] = $attributes;
            }
        }
        return $selection;
    }

    /**
     * The client-side image map an image's `usemap` names.
     *
     * core/image saves no `usemap` and has no place for a `<map>`, so the map
     * rides in block metadata and is restored at render while the image still
     * shows the source `src`. Area hrefs stay in an `href` field, so route
     * rewriting reaches them as it reaches other links.
     *
     * @return array<string, mixed>
     */
    private function imageMap(DOMElement $image, string $src): array
    {
        $map = SourceDom::imageMap($image);
        if ( null === $map ) {
            return array();
        }
        $areas = array();
        foreach ( $map->getElementsByTagName('area') as $area ) {
            $attributes = array();
            foreach ( array('shape', 'coords', 'alt', 'title', 'target', 'rel') as $attribute ) {
                if ( $area->hasAttribute($attribute) ) {
                    $attributes[$attribute] = $area->getAttribute($attribute);
                }
            }
            // An area without a safe href stays a dead region, as one without href is.
            $href = $area->hasAttribute('href') ? LinkUrlSanitizer::sanitize($area->getAttribute('href')) : '';
            if ( '' !== $href ) {
                $attributes['href'] = $href;
            }
            $areas[] = $attributes;
        }

        return array() === $areas ? array() : array( 'name' => SourceDom::attr($map, 'name') ?: SourceDom::attr($map, 'id'), 'src' => $src, 'areas' => $areas );
    }

    /**
     * @return array<string, string>
     */
    private function imageLinkAttributes(DOMElement $link, bool $positionsImage): array
    {
        // The synthetic figure is display:contents; the link still owns its
        // source box, including spacing that core/image cannot serialize, the
        // font size its `em` lengths use, and the float or clear that places it.
        $inline = SourceDeclarations::inline($link);
        $boxProperties = array_keys(array_filter($inline, NativeImageLeafPresentation::isBoxProperty(...), ARRAY_FILTER_USE_KEY));
        // A size relative to its parent would count twice where the figure
        // carries it as well.
        if ( 1 === preg_match('/^(?:[\d.]+(?:px|pt|rem)|(?:xx?-)?small|medium|(?:x{1,3}-)?large)$/', CssValueInspector::comparable((string) ($inline['font-size'] ?? ''))) ) {
            $boxProperties[] = 'font-size';
        }
        $attrs = array(
            'href'            => LinkUrlSanitizer::sanitize(SourceDom::attr($link, 'href')),
            'linkDestination' => 'custom',
            'linkTarget'      => SourceDom::attr($link, 'target'),
            'rel'             => SourceDom::attr($link, 'rel'),
            'linkClass'       => SourceDom::mergeClassNames(
                SourceDom::attr($link, 'class'),
                $this->styleResolver->inlineStyle()->inlineCustomPropertyCarrierClassName($link),
                $this->styleResolver->inlineStyle()->inlineGeometryClassName($link, $positionsImage ? array() : array_values(array_diff(
                    array_keys($inline),
                    array_merge(array('display', 'float', 'clear'), $boxProperties)
                )), $boxProperties),
                ...$this->session->authorSelectorProjectionState()->sourceProjectionMarkersForPath($link->getNodePath() ?? '')
            ),
        );

        return array_filter($attrs, static fn (string $value): bool => '' !== trim($value));
    }

    /**
     * @return array<string, int|string>
     */
    public function assetMetadataImageAttributes(string $url): array
    {
        $asset = $this->imageUrls->assetMetadata($url);
        if ( null === $asset ) {
            return array();
        }

        $attrs = array();
        if ( isset($asset['id']) && ( is_int($asset['id']) || ( is_string($asset['id']) && ctype_digit($asset['id']) ) ) ) {
            $attrs['id'] = (int) $asset['id'];
        }

        if ( isset($asset['url']) && is_string($asset['url']) ) {
            $resolvedUrl = $this->imageUrls->resolvedAssetUrl($url);
            if ( '' !== $resolvedUrl ) {
                $attrs['url'] = $resolvedUrl;
            }
        }

        return $attrs;
    }

    private function isBlockImageInInlineLink(DOMElement $image, DOMElement $link): bool
    {
        return 'inline' === $this->sourceDisplay($link)
            && ('block' === $this->sourceDisplay($image) || $this->isFloatedSourceImage($image)
                || ('inline' === $this->sourceDisplay($image) && ($this->hasPercentage($image, 'width')
                    || ($this->hasPercentage($image, 'max-width') && $this->hasSideMargin($link)))));
    }

    private function hasPercentage(DOMElement $image, string $property): bool
    {
        return array() !== array_filter(
            $this->styleResolver->authorViewport->reference($image, array( $property )),
            static fn (string $value): bool => str_contains($value, '%')
        );
    }

    private function hasSideMargin(DOMElement $link): bool
    {
        $sides = array();
        foreach ( $this->styleResolver->authorViewport->reference($link, array( 'margin', 'margin-left', 'margin-right' )) as $property => $value ) {
            $value = $this->styleResolver->customProperties->resolveCascaded(CssValueInspector::withoutImportant($value), $link);
            if ( 'margin' === $property ) {
                list( , $sides['right'], , $sides['left'] ) = CssValueInspector::expandBoxShorthand($value);
            } else {
                $sides[substr($property, 7)] = $value;
            }
        }
        foreach ( array( 'left', 'right' ) as $side ) {
            $margin = CssValueInspector::comparable($sides[$side] ?? '');
            if ( ! in_array($margin, array( '', 'auto', 'initial', 'unset', 'revert' ), true) && ! CssValueInspector::isZeroLength($margin) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A floated image escapes its inline link: following siblings wrap beside
     * it. Core's inline-block anchor would contain the float instead.
     */
    private function isFloatedSourceImage(DOMElement $image): bool
    {
        $float = CssValueInspector::declared($this->styleResolver->authorViewport->reference($image, array( 'float' )), 'float');

        return in_array($float, array( 'left', 'right', 'inline-start', 'inline-end' ), true);
    }

    private function sourceDisplay(DOMElement $element): string
    {
        $value = SourceDeclarations::inline($element)['display'] ?? $this->styleResolver->conditionalStyle()->declaredPresentation($element, 'display')->resolvedValue();
        // A copy for one device is hidden at the other's width; read it where it shows.
        foreach ( array( StyleResolver::DESKTOP_REFERENCE_WIDTH, StyleResolver::MOBILE_REFERENCE_WIDTH ) as $width ) {
            if ( 'none' === CssValueInspector::comparable($value) ) {
                $value = $this->styleResolver->authorViewport->atViewport($element, array( 'display' ), $width)['display'] ?? '';
            }
        }

        return CssValueInspector::comparable('' !== $value ? $value : $this->styleResolver->defaultTagDisplay($element));
    }

    /** Keep independently styled source boxes distinct without changing inert class transport. */
    private function imageNeedsSeparateFigureBox(DOMElement $image, ?DOMElement $figure): bool
    {
        return $figure instanceof DOMElement
            && ('' !== $this->nonCoreImageClassName($image)
                || in_array(CssValueInspector::comparable($this->styleResolver->conditionalStyle()->declaredPresentation($image, 'position')->resolvedValue()), array( 'absolute', 'fixed' ), true))
            && array() !== $this->styleResolver->conditionalStyle()->authoredPresentationDeclarations($figure)
            && array() !== $this->styleResolver->conditionalStyle()->authoredPresentationDeclarations($image);
    }

    /** @return array<string, string> */
    private function imagePresentationAttributes(DOMElement $image, ?DOMElement $figure, bool $positionedByLink): array
    {
        $inlineImagePlacement = array_keys(array_filter(SourceDeclarations::inline($image), NativeImageLeafPresentation::isPlacementProperty(...), ARRAY_FILTER_USE_KEY));
        $link = $image->parentNode;
        $syntheticLinkedFigure = ! $figure instanceof DOMElement && $link instanceof DOMElement && 'a' === strtolower($link->tagName);
        $imageBoxProperties = $syntheticLinkedFigure
            ? array_keys(array_filter(SourceDeclarations::inline($image), NativeImageLeafPresentation::isBoxProperty(...), ARRAY_FILTER_USE_KEY))
            : array();
        // A synthetic figure must not inherit the image's preferred ratio:
        // imageBoxConstraintClassName() carries it on the painting leaf instead.
        // Inline background paint likewise rides the leaf
        // (imageLeafPlacementClassName()), not the figure's box.
        // When the injected figure fills its container, its height belongs to
        // that fill alone. The image keeps its own inline height on the leaf,
        // so copying it onto the figure too would apply a percentage twice
        // whenever the figure's geometry rule lands after the fill rule.
        // An image its link positions stays inside that link's box, so the link
        // is the box the figure has to give a height to.
        $figureHeightClassName = $figure instanceof DOMElement ? '' : $this->styleResolver->imageBox()->injectedFigureHeightClassName($positionedByLink ? $link : $image);
        $leafProperties = $positionedByLink
            ? array_keys(SourceDeclarations::inline($image))
            : array_merge($inlineImagePlacement, $imageBoxProperties, array('aspect-ratio'), '' === $figureHeightClassName ? array() : array('height'), $this->styleResolver->imageBox()->imageLeafBackgroundProperties($image));
        $attrs = $this->styleResolver->presentationAttributes($figure ?? $image, $figure instanceof DOMElement ? array() : $leafProperties);
        if ( ! $figure instanceof DOMElement ) {
            // Native spacing is serialized on the figure even when geometry
            // excludes it. Source image margins are carried on the leaf instead.
            unset($attrs['style']['spacing']['margin']);
        }
        if ( ! $figure instanceof DOMElement && ! $syntheticLinkedFigure && ! $positionedByLink ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $this->styleResolver->imageBox()->injectedFigureAutoMarginClassName($image));
        }
        if ( $syntheticLinkedFigure ) {
            // The figure replaces the link in its parent's layout. The image's
            // percentage box and crop still belong to the leaf inside that link.
            $attrs['className'] = SourceDom::mergeClassNames(
                (string) ($attrs['className'] ?? ''),
                $positionedByLink ? '' : $this->styleResolver->inlineStyle()->inlineGeometryClassName($link),
                $this->styleResolver->imageBox()->syntheticFlexImageBoxClassName($image)
            );
        }
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $this->styleResolver->imageBox()->imageLeafPlacementClassName($image, $figure instanceof DOMElement, $positionedByLink));
        if ( $figure instanceof DOMElement ) {
            // Separate source boxes must keep separate selector ownership. Only
            // inert identities retain the historical class transport.
            $styledLeaf = $this->imageNeedsSeparateFigureBox($image, $figure);
            $marker = $styledLeaf ? $this->session->authorSelectorProjectionState()->ensureImageWrapperMarker($image->getNodePath() ?? '') : '';
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $this->nonCoreImageFigureClassName($figure), $styledLeaf ? $marker : $this->nonCoreImageClassName($image), ...$this->session->authorSelectorProjectionState()->semanticMarkersForElement($image));
        } else {
            if ( $positionedByLink ) {
                // Author rules follow the marker to the leaf; its classes on
                // the figure would position that box as well.
                $attrs['className'] = SourceDom::mergeClassNames(
                    implode(' ', array_diff(SourceDom::tokens($attrs['className']), SourceDom::tokens($this->nonCoreImageClassName($image)))),
                    $this->session->authorSelectorProjectionState()->ensureImageWrapperMarker($image->getNodePath() ?? ''),
                    SourceBlockAttributeProjector::LINK_POSITIONED_IMAGE_FIGURE_CLASS
                );
            }
            $attrs['className'] = $this->styleResolver->mergePresentationClassNames((string) ($attrs['className'] ?? ''), $figureHeightClassName);
        }

        return array_filter($attrs, static fn ($value): bool => is_array($value) ? array() !== $value : '' !== trim((string) $value));
    }

    /**
     * A carrier restating the captured border-box width of a density-sized
     * image as a share of each captured viewport, narrowest first. Viewports
     * whose observation the previous share already reproduces add no rule.
     *
     * The observations say nothing about viewports narrower than the first
     * one. There an image whose candidates are distinct resources keeps the
     * width its authored `sizes` slot gives it, as in the source. The first
     * share covers them for a same-resource family (whose first fetch fixes
     * its density) or when `sizes` cannot be restated as CSS.
     *
     * @param list<array{viewport: float, width: float, height: float}>|null $observations
     */
    private function observedSourceSizeClassName(?DOMElement $slotSizedImage, ?array $observations): string
    {
        if ( null === $observations || array() === $observations ) {
            return '';
        }
        $slots = null === $slotSizedImage ? null : $this->sizesSlots(SourceDom::attr($slotSizedImage, 'sizes'));
        $ranges = array();
        $share = null;
        foreach ( $observations as $observation ) {
            if ( null !== $share && abs($share * $observation['viewport'] / 100 - $observation['width']) <= 0.5 ) {
                continue;
            }
            $share = round($observation['width'] / $observation['viewport'] * 100, 4);
            $ranges[] = array( array() === $ranges && null === $slots ? 0.0 : $observation['viewport'], $share );
        }
        $geometry = $this->session->layoutGeometryState();
        $carrier = $geometry->allocateCarrier('responsive-image-source-size' . "\n" . json_encode(array( $ranges, $slots )));
        $rules = array();
        $below = '(max-width:' . $this->cssPixelValue($observations[0]['viewport'] - 0.02) . ')';
        foreach ( $slots ?? array() as [ $condition, $value ] ) {
            $rules[] = '@media ' . $below . ('' === $condition ? '' : ' and ' . $condition) . '{:root figure.' . $carrier . ' img{width:' . $value . '}}';
        }
        foreach ( $ranges as [ $minWidth, $value ] ) {
            $rule = ':root figure.' . $carrier . ' img{width:' . rtrim(rtrim(sprintf('%.4F', $value), '0'), '.') . 'vw}';
            $rules[] = 0.0 === $minWidth ? $rule : '@media (min-width:' . $this->cssPixelValue($minWidth) . '){' . $rule . '}';
        }
        $geometry->registerRule($carrier, implode("\n", $rules));

        return $carrier;
    }

    /**
     * An image `sizes` list as CSS width rules in cascade order: the default
     * slot first and the first listed condition last, so it wins. Without
     * `sizes` a width-descriptor family's slot is 100vw. Null when an entry
     * is not a px or vw length under an `and`-joined media feature condition.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private function sizesSlots(string $sizes): ?array
    {
        $slots = array();
        $default = '100vw';
        foreach ( '' === trim($sizes) ? array() : explode(',', $sizes) as $entry ) {
            $feature = '\([a-z-]+\s*:\s*\d*\.?\d+(?:px|em|rem)\)';
            if ( 1 !== preg_match('/^\s*(?:(' . $feature . '(?:\s+and\s+' . $feature . ')*)\s+)?(\d*\.?\d+(?:px|vw))\s*$/i', $entry, $match) ) {
                return null;
            }
            if ( '' === $match[1] ) {
                $default = $match[2];
                break;
            }
            $slots[] = array( trim($match[1]), $match[2] );
        }

        return array_merge(array( array( '', $default ) ), array_reverse($slots));
    }

    private function cssPixelValue(float $pixels): string
    {
        $formatted = rtrim(rtrim(number_format($pixels, 4, '.', ''), '0'), '.');

        return ('' === $formatted ? '0' : $formatted) . 'px';
    }

    /**
     * @return array<string, int|string>
     */
    private function imageIdentityAttributes(DOMElement $image, ?DOMElement $figure = null): array
    {
        $attrs = array();
        $className = trim(SourceDom::attr($image, 'class') . ' ' . ( $figure instanceof DOMElement ? SourceDom::attr($figure, 'class') : '' ));
        if ( preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $className, $matches) ) {
            $attrs['id'] = (int) $matches[1];
        }
        if ( preg_match('/(?:^|\s)size-([a-z0-9_-]+)(?:\s|$)/i', $className, $matches) ) {
            $attrs['sizeSlug'] = strtolower($matches[1]);
        }

        return $attrs;
    }

    private function nonCoreImageClassName(DOMElement $image): string
    {
        $classes = array_filter(SourceDom::tokens(SourceDom::attr($image, 'class')), static function (string $className): bool {
            return ! preg_match('/^(?:wp-image-\d+|size-[a-z0-9_-]+)$/i', $className);
        });

        return implode(' ', $classes);
    }

    private function nonCoreImageFigureClassName(DOMElement $figure): string
    {
        $classes = array_filter(SourceDom::tokens(SourceDom::attr($figure, 'class')), static function (string $className): bool {
            return ! preg_match('/^(?:wp-block-image|size-[a-z0-9_-]+)$/i', $className);
        });

        return implode(' ', $classes);
    }

    /** Whether author CSS can address the picture as a box of its own. */
    private function pictureCarriesIdentity(DOMElement $picture): bool
    {
        // The capture wrote this picture around a plain image, which has the identity.
        if ( $picture->hasAttribute(CaptureEvidence::DEVICE_SOURCES) ) {
            return false;
        }
        foreach ( array( 'class', 'id', 'style' ) as $name ) {
            if ( '' !== trim(SourceDom::attr($picture, $name)) ) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed>|null */
    public function convertPicture(DOMElement $picture, ?DOMElement $figure = null, ?DOMElement $link = null): ?array
    {
        $image = SourceDom::firstChildElement($picture, 'img');
        if ( ! $image instanceof DOMElement ) {
            return null;
        }
        $this->imageDimensions->fillParentImageViewportPair($image);

        if ( $this->sourceElementClassifier->hasPictureSourceSelection($picture) ) {
            return $this->responsiveMediaBlock($link ?? $figure ?? $picture);
        }

        return $this->convertImage($image, $figure, $picture, $link);
    }

    public function figureLinkedMediaAnchor(DOMElement $figure): ?DOMElement
    {
        $anchor = null;
        foreach ( $figure->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'figcaption' === strtolower($child->tagName) ) {
                continue;
            }

            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }

            if ( ! $child instanceof DOMElement || 'a' !== strtolower($child->tagName) || null !== $anchor ) {
                return null;
            }

            $anchor = $child;
        }

        return $anchor instanceof DOMElement && $this->isImageOnlyAnchor($anchor) ? $anchor : null;
    }

    public function isImageOnlyAnchor(DOMElement $anchor): bool
    {
        $imageChildren = 0;
        foreach ( $anchor->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( in_array(strtolower($child->tagName), array( 'img', 'picture' ), true) || SourceDom::imageOnlyCarrierElement($child) instanceof DOMElement ) {
                    ++$imageChildren;
                    continue;
                }
                if ( $this->isHiddenImageLinkLabel($child) ) {
                    continue;
                }
                // Lightbox links commonly append empty overlay elements beside
                // their image. They are decoration, not additional link content.
                if ( '' !== trim($child->textContent ?? '') ) {
                    return false;
                }
                continue;
            }

            if ( '' !== trim($child->textContent ?? '') ) {
                return false;
            }
        }

        return 1 === $imageChildren;
    }
}
