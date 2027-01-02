<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Tile sizes, spacing and caption look of an image slideshow whose source is a
 * horizontally scrolling row, for core/gallery to keep instead of a grid.
 */
final class ScrollStripPresentation
{
    public const CLASS_NAME = 'blocks-engine-slideshow-strip';

    private const CAPTION_TYPE = array('color', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'text-transform', 'text-align');

    private readonly SourceElementClassifier $classifier;

    public function __construct(
        private readonly StyleResolver $styles,
        private readonly LayoutGeometryState $geometry
    ) {
        $this->classifier = new SourceElementClassifier();
    }

    /**
     * @param list<DOMElement> $images Unique stage images in source order.
     * @param list<array<string, mixed>> $converted Their core/image attributes.
     * @return array{gallery: array<string, mixed>, images: list<array<string, mixed>>}|null Null when the source is not such a row.
     */
    public function resolve(DOMElement $root, array $images, array $converted): ?array
    {
        if ( ! (self::scrollTest($this->styles))($images[0], $root) ) {
            return null;
        }
        $phone = $this->phoneImages($root, $images);
        $tiles = array();
        foreach ( $images as $index => $image ) {
            $width = self::pixels((string) ($converted[$index]['width'] ?? ''));
            $height = self::pixels((string) ($converted[$index]['height'] ?? ''));
            if ( ( null === $width || null === $height ) && isset($tiles[0]) && $this->stepsEvenly($images, $index) ) {
                // A slider sizes a slide's image only once it comes into view.
                $width = (float) $tiles[0]['width'];
                $height = (float) $tiles[0]['height'];
            }
            if ( null === $width || null === $height || $width <= 0.0 || $height <= 0.0 ) {
                return null;
            }
            $tiles[] = array_filter(array(
                'width'     => $width . 'px',
                'height'    => $height . 'px',
                'scale'     => 'cover',
                'className' => trim($this->captionClassName($image) . ' ' . $this->phoneSizeClassName($phone, $index)),
            ), static fn (string $value): bool => '' !== $value);
        }

        $gap = 'gap:' . $this->gap($images[0], $images[1], $root, (float) $tiles[0]['width']) . 'px';
        $phoneWidth = isset($phone[0], $phone[1]) ? $this->inlinePixels($phone[0], 'width') : null;
        $phoneGap = null === $phoneWidth ? '' : 'gap:' . $this->gap($phone[0], $phone[1], $root, $phoneWidth) . 'px';
        $gapClass = $this->geometry->allocateCarrier("slideshow-strip-gap\n" . $gap . "\n" . $phoneGap);
        $selector = '.wp-block-gallery.' . self::CLASS_NAME . '.has-nested-images.' . $gapClass;
        $this->geometry->registerRule($gapClass, ':root ' . $selector . '{' . $gap . '}' . ('' === $phoneGap ? '' : "\n" . self::phoneRule($selector, $phoneGap . '!important')));

        return array(
            'gallery' => array(
                'columns'   => min(8, count($images)),
                'imageCrop' => false,
                'className' => self::CLASS_NAME . ' ' . $gapClass,
            ),
            'images' => $tiles,
        );
    }

    /**
     * Whether an image's tile and the one after it start whole steps from the
     * first, so the tile is as wide as the first.
     *
     * @param list<DOMElement> $images
     */
    private function stepsEvenly(array $images, int $index): bool
    {
        $first = $this->positionedLeft($images[0]);
        $second = $this->positionedLeft($images[1]);
        $left = $this->positionedLeft($images[$index]);
        if ( null === $first || null === $second || null === $left || $second <= $first ) {
            return false;
        }
        $step = $second - $first;
        $next = isset($images[$index + 1]) ? $this->positionedLeft($images[$index + 1]) : $left + $step;

        return null !== $next && abs($left - $first - $index * $step) < 1.0 && abs($next - $left - $step) < 1.0;
    }

    /**
     * The same tiles in a phone-only copy of the strip, keyed like $images.
     * Copies can use other image files, so tiles pair by link and caption, or
     * by order in a strip without either.
     *
     * @param list<DOMElement> $images
     * @return array<int, DOMElement>
     */
    private function phoneImages(DOMElement $root, array $images): array
    {
        $copies = array();
        $unnamed = array();
        foreach ( $root->getElementsByTagName('img') as $image ) {
            $key = $this->tileKey($image);
            if ( isset($copies[$key]) || ! $this->isPhoneOnly($image, $root) ) {
                continue;
            }
            if ( '' === $key ) {
                $unnamed[] = $image;
            } else {
                $copies[$key] = $image;
            }
        }
        if ( array() === $copies && array() === array_filter(array_map($this->tileKey(...), $images)) ) {
            return array_slice($unnamed, 0, count($images));
        }

        return array() === $copies ? array() : array_filter(array_map(fn (DOMElement $image): ?DOMElement => $copies[$this->tileKey($image)] ?? null, $images));
    }

    private function tileKey(DOMElement $image): string
    {
        $link = $this->classifier->slideshowImageLink($image);

        return trim((null === $link ? '' : SourceDom::attr($link, 'href')) . "\n" . $this->classifier->slideshowImageCaption($image));
    }

    private function isPhoneOnly(DOMElement $image, DOMElement $root): bool
    {
        for ( $node = $image->parentNode; $node instanceof DOMElement && ! $node->isSameNode($root); $node = $node->parentNode ) {
            if ( 'mobile' === SourceDom::attr($node, CaptureEvidence::DEVICE_ONLY) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, DOMElement> $phone */
    private function phoneSizeClassName(array $phone, int $index): string
    {
        if ( ! isset($phone[$index]) ) {
            return '';
        }
        $width = $this->inlinePixels($phone[$index], 'width');
        $height = $this->inlinePixels($phone[$index], 'height');
        if ( ( null === $width || null === $height ) && isset($phone[0], $phone[1]) && $this->stepsEvenly($phone, $index) ) {
            $width = $this->inlinePixels($phone[0], 'width');
            $height = $this->inlinePixels($phone[0], 'height');
        }
        if ( null === $width || null === $height || $width <= 0.0 || $height <= 0.0 ) {
            return '';
        }
        // A tile as wide as the captured phone narrows with a narrower one.
        $size = 'width:' . $width . 'px!important;max-width:100%!important;height:auto!important;aspect-ratio:' . $width . '/' . $height . '!important';
        $className = $this->geometry->allocateCarrier("slideshow-strip-phone-size\n" . $size);
        $figure = '.wp-block-gallery.' . self::CLASS_NAME . '>figure.wp-block-image.' . $className;
        $this->geometry->registerRule($className, self::phoneRule($figure, 'max-width:100%!important') . "\n" . self::phoneRule($figure . ' img', $size));

        return $className;
    }

    /** A rule for the captured phone document, or Core's phone viewport where no document is selected. */
    private static function phoneRule(string $selector, string $css): string
    {
        $selected = CaptureEvidence::SELECTED_DOCUMENT;

        return 'html[' . $selected . '="mobile"] ' . $selector . '{' . $css . '}'
            . "\n" . '@media(max-width:480px){html:not([' . $selected . ']) ' . $selector . '{' . $css . '}}';
    }

    private function inlinePixels(DOMElement $image, string $property): ?float
    {
        return self::pixels(SourceDeclarations::inline($image)[$property] ?? '');
    }

    /**
     * Whether the row around an image scrolls sideways within a root.
     *
     * @return callable(DOMElement, DOMElement): bool
     */
    public static function scrollTest(StyleResolver $styles): callable
    {
        return static fn (DOMElement $image, DOMElement $root): bool => self::scrollsHorizontally($styles, $image, $root);
    }

    private static function scrollsHorizontally(StyleResolver $styles, DOMElement $image, DOMElement $root): bool
    {
        for ( $node = $image->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $declared = $styles->conditionalStyle()->authorDeclaredValuesAtAnyViewport($node, array('overflow', 'overflow-x'));
            foreach ( array_intersect_key(SourceDeclarations::inline($node), array('overflow' => 1, 'overflow-x' => 1)) as $property => $value ) {
                $declared[$property][] = $value;
            }
            foreach ( array_merge(...array_values($declared)) as $value ) {
                if ( 1 === preg_match('/^(?:auto|scroll)\b/', CssValueInspector::comparable($value)) ) {
                    return true;
                }
            }
            if ( $node->isSameNode($root) ) {
                break;
            }
        }

        return false;
    }

    /** The space between two neighbouring tiles, in pixels. */
    private function gap(DOMElement $first, DOMElement $second, DOMElement $root, float $width): float
    {
        $left = $this->positionedLeft($first);
        $next = $this->positionedLeft($second);
        if ( null !== $left && null !== $next ) {
            return max(0.0, round($next - $left - $width, 2));
        }
        $slide = $this->classifier->slideshowSlide($first);
        for ( $node = $slide?->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $gap = self::pixels($this->styles->specificityResolvedGapDeclarations($node)['column-gap'] ?? '');
            if ( null !== $gap ) {
                return $gap;
            }
            if ( $node->isSameNode($root) ) {
                break;
            }
        }
        if ( ! $slide instanceof DOMElement ) {
            return 0.0;
        }
        $declarations = $this->styles->resolvedPresentationDeclarations($slide);
        $sides = isset($declarations['margin']) ? CssValueInspector::expandBoxShorthand($declarations['margin']) : array();

        return (self::pixels($declarations['margin-left'] ?? $sides[3] ?? '') ?? 0.0) + (self::pixels($declarations['margin-right'] ?? $sides[1] ?? '') ?? 0.0);
    }

    /** Left offset of the outermost positioned box in a tile's slide. */
    private function positionedLeft(DOMElement $image): ?float
    {
        $slide = $this->classifier->slideshowSlide($image);
        $left = null;
        for ( $node = $slide instanceof DOMElement ? $image->parentNode : null; $node instanceof DOMElement; $node = $node->parentNode ) {
            $declarations = $this->styles->resolvedPresentationDeclarations($node);
            if ( 'absolute' === CssValueInspector::comparable($declarations['position'] ?? '') ) {
                $inset = isset($declarations['inset']) ? CssValueInspector::expandBoxShorthand($declarations['inset']) : array();
                $left = self::pixels($declarations['left'] ?? $inset[3] ?? '');
            }
            if ( $node->isSameNode($slide) ) {
                break;
            }
        }

        return $left;
    }

    /**
     * Carrier restating the source caption's type and box. Core's gallery
     * caption is a small centred line on a shaded, blurred band.
     */
    private function captionClassName(DOMElement $image): string
    {
        $text = $this->firstTextElement($this->classifier->slideshowSlide($image));
        if ( null === $text ) {
            return '';
        }
        $caption = array('background' => 'none', 'text-shadow' => 'none');
        foreach ( self::CAPTION_TYPE as $property ) {
            $value = CssValueInspector::carriableDeclarationValue($this->styles->resolvedPresentationDeclarations($text, array($property => $this->styles->typography()->authoredInheritedPropertyWinner($text, $property)))[$property] ?? '');
            if ( '' !== $value ) {
                $caption[$property] = $value;
            }
        }
        $overlaid = false;
        $box = array();
        for ( $node = $text; $node instanceof DOMElement && ! SourceDom::elementContains($node, $image); $node = $node->parentNode ) {
            $declarations = $this->styles->resolvedPresentationDeclarations($node);
            $padding = array_filter($declarations, static fn (string $value, string $property): bool => str_starts_with($property, 'padding') && CssValueInspector::isNonZero($value), ARRAY_FILTER_USE_BOTH);
            if ( array() === $box && array() !== $padding ) {
                $box = $padding + array_intersect_key($declarations, array_flip(array('height', 'box-sizing', 'background-color')));
            }
            $overlaid = $overlaid || 'absolute' === CssValueInspector::comparable($declarations['position'] ?? '');
        }
        $caption += array('padding' => '0');
        foreach ( $box as $property => $value ) {
            $value = CssValueInspector::carriableDeclarationValue($value);
            if ( '' !== $value ) {
                $caption[$property] = $value;
            }
        }
        if ( isset($caption['height']) ) {
            $caption['overflow'] = 'hidden';
        }
        if ( str_contains($this->classifier->slideshowImageCaption($image), "\n") ) {
            $caption = $this->withLineMargin($caption, $this->lineMargin($text, $image));
        }
        if ( ! $overlaid ) {
            $caption['position'] = 'static';
        }
        $css = implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($caption), $caption));
        $className = $this->geometry->allocateCarrier("slideshow-strip-caption\n" . $css);
        $figure = ':root .wp-block-gallery.' . self::CLASS_NAME . '.has-nested-images>figure.wp-block-image.' . $className;
        $this->geometry->registerRule($className, $figure . '>figcaption{' . $css . '}' . "\n" . $figure . '::before{content:none}');

        return $className;
    }

    /** Margin under the caption's first line, in pixels. */
    private function lineMargin(DOMElement $text, DOMElement $image): float
    {
        for ( $node = $text; $node instanceof DOMElement && ! SourceDom::elementContains($node, $image); $node = $node->parentNode ) {
            $declarations = $this->styles->resolvedPresentationDeclarations($node);
            $margin = self::pixels($declarations['margin-bottom'] ?? CssValueInspector::expandBoxShorthand($declarations['margin'] ?? '')[2]);
            if ( null !== $margin && $margin > 0.0 ) {
                return $margin;
            }
            if ( null !== $node->nextElementSibling ) {
                break;
            }
        }

        return 0.0;
    }

    /**
     * A caption separates its lines with `<br>`, which holds no margin. Widen
     * the line spacing by it, and take the half above the first line (and,
     * when the box grows with its text, below the last) out of the padding.
     *
     * @param array<string, string> $caption
     * @return array<string, string>
     */
    private function withLineMargin(array $caption, float $margin): array
    {
        $lineHeight = self::pixels($caption['line-height'] ?? '');
        $sides = CssValueInspector::expandBoxShorthand($caption['padding']);
        $top = self::pixels($caption['padding-top'] ?? $sides[0]);
        $bottom = self::pixels($caption['padding-bottom'] ?? $sides[2]);
        $half = $margin / 2;
        if ( 0.0 === $margin || null === $lineHeight || null === $top || null === $bottom || min($top, $bottom) < $half ) {
            return $caption;
        }
        $caption['line-height'] = $lineHeight + $margin . 'px';
        unset($caption['padding-top'], $caption['padding-bottom']);

        return $caption + array(
            'padding-top'    => $top - $half . 'px',
            'padding-bottom' => $bottom + (isset($caption['height']) ? $half : -$half) . 'px',
        );
    }

    private function firstTextElement(?DOMElement $element): ?DOMElement
    {
        foreach ( $element?->childNodes ?? array() as $child ) {
            if ( $child instanceof \DOMText && '' !== trim($child->data, " \t\n\r\0\x0B\u{00A0}") ) {
                return $element;
            }
            if ( $child instanceof DOMElement && ! in_array(strtolower($child->tagName), array('script', 'style', 'template', 'noscript', 'svg', 'button'), true) ) {
                $found = $this->firstTextElement($child);
                if ( null !== $found ) {
                    return $found;
                }
            }
        }

        return null;
    }

    private static function pixels(string $value): ?float
    {
        return 1 === preg_match('/^(-?\d+(?:\.\d+)?)(px)?$/i', CssValueInspector::comparable($value), $matches) && (isset($matches[2]) || 0.0 === (float) $matches[1]) ? (float) $matches[1] : null;
    }
}
