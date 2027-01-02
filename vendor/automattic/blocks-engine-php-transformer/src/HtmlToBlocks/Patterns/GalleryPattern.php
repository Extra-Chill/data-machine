<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\UserAgentMarginBox;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;

use const XML_TEXT_NODE;

final class GalleryPattern implements PatternRecognizerInterface
{
    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock
    ) {
    }

    use PatternDomHelpersTrait;

    public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        $images = $context->images();
        if ( null === $images ) {
            return null;
        }

        $block = $this->match(
            $element,
            fn (DOMElement $image, ?DOMElement $figure = null, ?DOMElement $picture = null, ?DOMElement $link = null): ?array => $images->convertImage($image, $figure, $picture, $link),
            $images->convertPicture(...),
            $images->figureLinkedMediaAnchor(...),
            $context->presentationAttributes(...),
            SourceDom::innerHtml(...),
            $this->createBlock->createBlock(...),
            $context
        );

        return null === $block ? null : new PatternRecognitionResult($block);
    }

    /**
     * @param callable(DOMElement, DOMElement|null, DOMElement|null, DOMElement|null): (array<string, mixed>|null) $convertImageElement
     * @param callable(DOMElement, DOMElement|null, DOMElement|null): (array<string, mixed>|null) $convertPictureElement
     * @param callable(DOMElement): (DOMElement|null) $figureLinkedMediaAnchor
     * @param callable(DOMElement): array<string, mixed> $presentationAttributes
     * @param callable(DOMElement): string $innerHtml
     * @param callable(string, array<string, mixed>, array<int, array<string, mixed>>, DOMElement|null): array<string, mixed> $createBlock
     * @return array<string, mixed>|null
     */
    public function match(DOMElement $element, callable $convertImageElement, callable $convertPictureElement, callable $figureLinkedMediaAnchor, callable $presentationAttributes, callable $innerHtml, callable $createBlock, ?PatternContext $context = null): ?array
    {
        $surface = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\InteractiveSurface::classify($element);
        if (null !== $surface && 'carousel' !== $surface['kind']) return null;
        $images = array();
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }

            if ( ! $child instanceof DOMElement ) {
                return null;
            }

            $tagName = strtolower($child->tagName);
            if ( 'figcaption' === $tagName ) {
                continue;
            }

            if ( 'figure' === $tagName ) {
                $linkedMedia = $figureLinkedMediaAnchor($child);
                if ( $linkedMedia instanceof DOMElement ) {
                    $linkedPicture = SourceDom::firstChildElement($linkedMedia, 'picture');
                    if ( $linkedPicture instanceof DOMElement ) {
                        $images[] = $convertPictureElement($linkedPicture, $child, $linkedMedia);
                        continue;
                    }

                    $linkedImage = SourceDom::firstChildElement($linkedMedia, 'img');
                    if ( $linkedImage instanceof DOMElement ) {
                        $images[] = $convertImageElement($linkedImage, $child, null, $linkedMedia);
                        continue;
                    }
                }

                $image = SourceDom::firstChildElement($child, 'img');
                if ( $image instanceof DOMElement ) {
                    $images[] = $convertImageElement($image, $child, null, null);
                    continue;
                }

                $picture = SourceDom::firstChildElement($child, 'picture');
                if ( $picture instanceof DOMElement ) {
                    $images[] = $convertPictureElement($picture, $child, null);
                    continue;
                }
            }

            if ( 'img' === $tagName ) {
                $images[] = $convertImageElement($child, null, null, null);
                continue;
            }

            if ( 'picture' === $tagName ) {
                $images[] = $convertPictureElement($child, null, null);
                continue;
            }

            return $this->matchImageSlideshow($element, $convertImageElement, $createBlock, $presentationAttributes, $context);
        }

        $images = array_values(array_filter($images));
        // Core Gallery only permits native Image children. An image needing
        // an identity wrapper must retain its structure through normal flow.
        if ( array_filter($images, static fn (array $image): bool => 'core/image' !== ($image['blockName'] ?? null)) ) {
            return null;
        }
        if ( count($images) < 2 ) {
            return $this->matchImageSlideshow($element, $convertImageElement, $createBlock, $presentationAttributes, $context);
        }

        $attrs = $presentationAttributes($element);
        $caption = SourceDom::firstChildElement($element, 'figcaption');
        if ( $caption instanceof DOMElement ) {
            $attrs['caption'] = $innerHtml($caption);
        }

        if ( 'figure' !== strtolower($element->tagName) ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), UserAgentMarginBox::PLAIN_GALLERY_CLASS);
        }

        return $createBlock('core/gallery', array_filter($attrs, static fn ($value): bool => is_array($value) ? array() !== $value : '' !== trim((string) $value)), $images, $element);
    }

    /**
     * @param callable(DOMElement, DOMElement|null, DOMElement|null, DOMElement|null): (array<string, mixed>|null) $convertImageElement
     * @param callable(string, array<string, mixed>, array<int, array<string, mixed>>, DOMElement|null): array<string, mixed> $createBlock
     * @param callable(DOMElement): array<string, mixed> $presentationAttributes
     * @return array<string, mixed>|null
     */
    private function matchImageSlideshow(DOMElement $element, callable $convertImageElement, callable $createBlock, callable $presentationAttributes, ?PatternContext $context): ?array
    {
        $classifier = new SourceElementClassifier();
        $stageImages = $classifier->imageSlideshowStageImages($element, $context?->scrollTest());
        if ( count($stageImages) < 2 ) {
            return null;
        }

        $converted = array();
        foreach ( $stageImages as $stageImage ) {
            $image = $convertImageElement($stageImage, null, null, null);
            if ( ! is_array($image) || 'core/image' !== ( $image['blockName'] ?? null ) ) {
                return null;
            }
            $converted[] = $image['attrs'] ?? array();
        }

        $strip = $context?->scrollStrip($element, $stageImages, $converted);

        $images = array();
        foreach ( $stageImages as $index => $stageImage ) {
            $source = $converted[$index];
            $caption = str_replace("\n", '<br>', HtmlSerialization::text($classifier->slideshowImageCaption($stageImage)));
            $attrs = array_filter(array(
                'url'     => (string) ( $source['url'] ?? '' ),
                'alt'     => (string) ( $source['alt'] ?? '' ),
                'id'      => $source['id'] ?? null,
                'caption' => $caption ?: ( $source['caption'] ?? null ),
            ), static fn ($value): bool => null !== $value && '' !== $value);
            if ( '' === (string) ( $attrs['url'] ?? '' ) ) {
                return null;
            }
            $link = $classifier->slideshowImageLink($stageImage);
            if ( $link instanceof DOMElement && null !== $context?->images() ) {
                $attrs = array_merge($attrs, $context->images()->slideLinkAttributes($link, $stageImage));
            }
            $images[] = $createBlock('core/image', array_merge($attrs, $strip['images'][$index] ?? array()), array(), null);
        }

        if ( null !== $strip ) {
            // The slideshow's box may be placed by its own layout rules, which
            // can also lay out its children. It stays a group around the strip.
            $host = $presentationAttributes($element);
            $gallery = $createBlock('core/gallery', $strip['gallery'], $images, null);

            return isset($host['className']) || isset($host['anchor']) ? $createBlock('core/group', $host, array( $gallery ), $element) : $gallery;
        }
        $layout = $classifier->imageSlideshowGalleryLayout($element);
        $layout['className'] = 'blocks-engine-slideshow-gallery';

        return $createBlock('core/gallery', $layout, $images, null);
    }

}
