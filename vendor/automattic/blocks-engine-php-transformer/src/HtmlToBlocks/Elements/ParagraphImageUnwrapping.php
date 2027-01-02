<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LinkUrlSanitizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Unwraps a paragraph that holds only an image, picture or image-only
 * anchor into the image block, keeping the paragraph's selector identity.
 */
final class ParagraphImageUnwrapping
{
    /** Inline properties of the paragraph that lay out its line and its margins, which the figure takes over. */
    private const LINE_PROPERTIES = array( 'text-align', 'font', 'font-size', 'font-family', 'line-height', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left' );

    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver,
        private readonly BlockFactory $blockFactory,
        private readonly ImageLowering $imageLowering,
        private readonly AnchorLowering $anchors
    ) {
    }

    /**
     * The image block a paragraph unwraps into keeps the paragraph's selector
     * identity, so rules that matched the paragraph in the source (type,
     * structural position, its box) still reach the block that replaced it.
     *
     * @return array<string, mixed>|null
     */
    public function unwrappedParagraphImageBlock(DOMElement $paragraph, bool $ignoreLineBreaks = false): ?array
    {
        $block = $this->imageBlockFromParagraph($paragraph, $ignoreLineBreaks);
        if ( null === $block ) {
            return null;
        }
        $path = $paragraph->getNodePath() ?? '';
        $projections = $this->session->authorSelectorProjectionState();
        $marker = $projections->ensureSemanticMarker($path);
        $child = $this->paragraphImageChild($paragraph, $ignoreLineBreaks);
        $image = $child instanceof DOMElement && 'img' === strtolower($child->tagName) ? $child : $child?->getElementsByTagName('img')->item(0);
        if ( $image instanceof DOMElement ) {
            $projections->recordUnwrappedImageCarrier($image->getNodePath() ?? '', $marker);
        }
        $attrs = $block['attrs'];
        // A floated image is not on the paragraph's line, and the paragraph's margins are not the float's.
        $floats = $image instanceof DOMElement && ( in_array(strtolower(trim($image->getAttribute('align'))), array( 'left', 'right' ), true)
            || $this->declaresFloat($image) || $this->declaresFloat($child) );
        $attrs['className'] = SourceDom::mergeClassNames(
            (string) ( $attrs['className'] ?? '' ),
            $this->styleResolver->inlineStyle()->inlineGeometryClassName($paragraph, array(), $floats ? array( 'text-align' ) : self::LINE_PROPERTIES),
            ...$projections->semanticCarrierClasses($marker, $path)
        );
        // The figure stands in for the paragraph, a real source box with its
        // own margins. A box-less figure (`display:contents`) would drop that
        // box; the image instead stays on the figure's line, as it sat on the
        // paragraph's. A paragraph that is itself a flex or grid box places the
        // image inside the figure the same way.
        $classes = array_diff(SourceDom::tokens((string) $attrs['className']), array( SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS ));
        $attrs['className'] = implode(' ', $classes);
        $boxless = array( SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS );
        $onLine = array() !== array_intersect($classes, $boxless) && $this->imageIsStatic($image);
        if ( $onLine || $this->paragraphImageSetsLineBox($paragraph, $ignoreLineBreaks) ) {
            $attrs['className'] = SourceDom::mergeClassNames(
                implode(' ', $onLine ? array_diff($classes, $boxless) : $classes),
                SourceBlockAttributeProjector::PARAGRAPH_LINE_BOX_IMAGE_FIGURE_CLASS,
                in_array('', $this->resolvedVerticalMargins($paragraph), true) ? UserAgentMarginBox::PARAGRAPH_IMAGE_CLASS : '',
                $image instanceof DOMElement ? (new WrapperImageLine($this->session, $this->styleResolver))->widthClass($paragraph, $image) : ''
            );
        }

        return $this->blockFactory->rebuild($block, $attrs);
    }

    /** Whether the element's style floats it at any viewport. */
    private function declaresFloat(DOMElement $element): bool
    {
        $floats = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'float' ))['float'] ?? array();

        return array() !== array_diff(array_map(static fn (string $value): string => CssValueInspector::comparable(CssValueInspector::withoutImportant($value)), $floats), array( 'none' ));
    }

    /** An unpositioned image: a box-less figure has no placement to carry for it. */
    private function imageIsStatic(?DOMElement $image): bool
    {
        return $image instanceof DOMElement
            && in_array($this->styleResolver->resolvedDeclaration($image, 'position'), array( '', 'static' ), true);
    }

    /**
     * An inline image with an authored vertical margin sizes its paragraph's
     * line box: the margin sits inside the paragraph and never collapses with
     * its siblings. A blockified image would let that margin collapse through
     * the figure, so the figure keeps the image on a line instead.
     */
    private function paragraphImageSetsLineBox(DOMElement $paragraph, bool $ignoreLineBreaks = false): bool
    {
        $child = $this->paragraphImageChild($paragraph, $ignoreLineBreaks);
        $image = $child instanceof DOMElement && 'img' === strtolower($child->tagName) ? $child : $child?->getElementsByTagName('img')->item(0);
        if ( ! $image instanceof DOMElement
            || ! in_array($this->styleResolver->resolvedDeclaration($image, 'display'), array( '', 'inline', 'inline-block' ), true)
            || ! in_array($this->styleResolver->resolvedDeclaration($image, 'float'), array( '', 'none' ), true)
            || ! in_array($this->styleResolver->resolvedDeclaration($image, 'position'), array( '', 'static', 'relative' ), true) ) {
            return false;
        }
        foreach ( $this->resolvedVerticalMargins($image) as $value ) {
            if ( '' !== $value && ! in_array($value, array( '0', '0px', 'auto' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The element's resolved top and bottom margins, from the `margin`
     * shorthand or its longhands, whichever the cascade declared last.
     *
     * @return array{top: string, bottom: string}
     */
    private function resolvedVerticalMargins(DOMElement $element): array
    {
        $margins = array( 'top' => '', 'bottom' => '' );
        foreach ( $this->styleResolver->resolvedPresentationDeclarations($element) as $property => $value ) {
            $value = strtolower(trim(CssValueInspector::withoutImportant((string) $value)));
            if ( 'margin' === $property ) {
                [ $top, , $bottom ] = CssValueInspector::expandBoxShorthand($value);
                $margins = array( 'top' => $top, 'bottom' => $bottom );
            } elseif ( 'margin-top' === $property || 'margin-bottom' === $property ) {
                $margins[ substr($property, 7) ] = $value;
            }
        }

        return $margins;
    }

    /**
     * The inline mark a paragraph wraps its sole image in that lays out its
     * own box, or null. The paragraph then holds a styled container rather
     * than a bare image: unwrapping straight to the image would drop the
     * box (its float, width, margins) the image sits in.
     */
    public function boxedImageMark(DOMElement $paragraph): ?DOMElement
    {
        $boxedMark = null;

        return null !== $this->soleImageChild($paragraph, false, $boxedMark) ? $boxedMark : null;
    }

    /**
     * Whether an inline mark is laid out as its own box at any viewport: a
     * display other than inline, or a float. Such a mark is not passive
     * formatting around the image.
     */
    private function establishesBox(DOMElement $mark): bool
    {
        $declared = $this->styleResolver->authorDeclaredPropertyValues($mark, array( 'display', 'float' ));
        $inline = SourceDeclarations::inline($mark);
        foreach ( array( 'display', 'float' ) as $property ) {
            if ( isset($inline[ $property ]) ) {
                $declared[ $property ][] = CssValueInspector::comparable((string) $inline[ $property ]);
            }
        }
        foreach ( $declared['display'] ?? array() as $display ) {
            if ( ! in_array(trim($display), array( '', 'inline', 'contents', 'none' ), true) ) {
                return true;
            }
        }
        foreach ( $declared['float'] ?? array() as $float ) {
            if ( ! in_array(trim($float), array( '', 'none' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Route a paragraph containing a single image (or image-only link) through
     * the existing core/image primitive. Passive inline marks around that image
     * add no text formatting to preserve. Mixed content and multiple images
     * remain on the paragraph RichText route.
     *
     * @return array<string, mixed>|null
     */
    private function imageBlockFromParagraph(DOMElement $paragraph, bool $ignoreLineBreaks = false): ?array
    {
        $child = $this->paragraphImageChild($paragraph, $ignoreLineBreaks);
        if ( ! $child instanceof DOMElement ) {
            return null;
        }

        $tagName = strtolower($child->tagName);
        if ( 'img' === $tagName ) {
            return $this->imageLowering->convertImage($child);
        }
        if ( 'picture' === $tagName ) {
            return $this->imageLowering->convertPicture($child);
        }

        if ( '' !== LinkUrlSanitizer::sanitize(SourceDom::attr($child, 'href')) ) {
            return $this->anchors->imageBlockFromAnchor($child);
        }

        $image = SourceDom::firstChildElement($child, 'img');
        return $image instanceof DOMElement ? $this->imageLowering->convertImage($image) : null;
    }

    /**
     * The image, picture or image-only anchor a paragraph wraps on its own
     * (through passive inline marks), which unwraps the paragraph into a
     * core/image block instead of a paragraph.
     */
    public function paragraphImageChild(DOMElement $paragraph, bool $ignoreLineBreaks = false): ?DOMElement
    {
        $boxedMark = null;
        $child = $this->soleImageChild($paragraph, $ignoreLineBreaks, $boxedMark);

        return null === $boxedMark ? $child : null;
    }

    /**
     * The image, picture or image-only anchor an element wraps on its own
     * through inline marks; `$boxedMark` receives the outermost of those marks
     * that lays out its own box.
     */
    private function soleImageChild(DOMElement $paragraph, bool $ignoreLineBreaks, ?DOMElement &$boxedMark): ?DOMElement
    {
        $child = null;
        foreach ( $paragraph->childNodes as $node ) {
            if ( $node instanceof DOMElement ) {
                if ( $ignoreLineBreaks && 'br' === strtolower($node->tagName) ) {
                    continue;
                }
                if ( $child instanceof DOMElement ) {
                    return null;
                }
                $child = $node;
                continue;
            }
            if ( '' !== trim($node->textContent ?? '') ) {
                return null;
            }
        }

        if ( ! $child instanceof DOMElement ) {
            return null;
        }
        if ( SourceDom::isInlineImageMark($child) ) {
            if ( null === $boxedMark && $this->establishesBox($child) ) {
                $boxedMark = $child;
            }
            return $this->soleImageChild($child, $ignoreLineBreaks, $boxedMark);
        }
        $tagName = strtolower($child->tagName);
        if ( in_array($tagName, array( 'img', 'picture' ), true) || ( 'a' === $tagName && $this->imageLowering->isImageOnlyAnchor($child) ) ) {
            return $child;
        }

        return null;
    }
}
