<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CodeWindowPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\FigureQuotePattern;
use DOMElement;

/** Converts figures and their captions through the ordered figure strategies. */
final class FigureElementConverter implements ElementConverter
{
    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock,
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver $presentationResolver,
        private readonly FigureElementContext $context)
    {
    }

    public function handles(string $tagName): bool
    {
        return 'figure' === $tagName || 'figcaption' === $tagName;
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        if ( ! $this->handles($tagName) ) {
            return ConversionOutcome::unhandled();
        }

        if ( 'figcaption' === $tagName ) {
            $content = SourceDom::innerHtml($element);
            if ( ! $this->context->hasVisibleText($content) ) {
                return ConversionOutcome::handled(null);
            }

            // <figcaption> has no user-agent block margins; the emitted <p>
            // would gain the paragraph's 1em on any side the author left unset.
            $attrs = $this->presentationResolver->presentationAttributes($element);
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), HtmlCompilation::LOWERED_PARAGRAPH_CLASS);

            return ConversionOutcome::handled($this->createBlock->createBlock(
                'core/paragraph',
                array_merge($attrs, array( 'content' => $content )),
                array(),
                $element
            ));
        }

        self::restoreSavedTableClasses($element);

        $gallery = $this->context->mediaGalleryBlock($element, $fallbacks);
        if ( null !== $gallery ) {
            return ConversionOutcome::handled($gallery);
        }

        $codeWindow = $this->context->recognizePatterns($element, $fallbacks, array( CodeWindowPattern::class ));
        if ( null !== $codeWindow ) {
            return ConversionOutcome::handled($codeWindow);
        }

        // core/image and core/video keep one caption. Later captions are
        // content a lone media block has nowhere to keep.
        if ( 1 < count(array_keys(SourceDom::directChildTags($element), 'figcaption', true)) ) {
            return ConversionOutcome::handled($this->context->convertGeneric($element, $fallbacks));
        }

        $caption = SourceDom::firstChildElement($element, 'figcaption');
        if ( $caption instanceof DOMElement
            && null === SourceDom::firstChildElement($element, 'blockquote')
            && GenericFigureLowering::captionStacksLines($caption)
        ) {
            return ConversionOutcome::handled($this->context->convertGeneric($element, $fallbacks));
        }

        $linkedMedia = $this->context->linkedMediaAnchor($element);
        if ( $linkedMedia instanceof DOMElement ) {
            if ( $this->context->hasPaintedOverlay($linkedMedia) ) {
                return ConversionOutcome::handled($this->context->convertGeneric($element, $fallbacks));
            }
            $linkedPicture = SourceDom::firstChildElement($linkedMedia, 'picture');
            if ( $linkedPicture instanceof DOMElement ) {
                return ConversionOutcome::handled($this->context->convertPicture($linkedPicture, $element, $linkedMedia));
            }

            $linkedImage = SourceDom::firstChildElement($linkedMedia, 'img');
            if ( $linkedImage instanceof DOMElement ) {
                return ConversionOutcome::handled($this->context->convertImage($linkedImage, $element, null, $linkedMedia));
            }
        }

        $image = $this->context->mediaElement($element, 'img');
        if ( $image instanceof DOMElement ) {
            return ConversionOutcome::handled($this->context->convertImage($image, $element));
        }

        $picture = $this->context->mediaElement($element, 'picture');
        if ( $picture instanceof DOMElement ) {
            return ConversionOutcome::handled($this->context->convertPicture($picture, $element));
        }

        $blockquote = SourceDom::firstChildElement($element, 'blockquote');
        if ( $blockquote instanceof DOMElement ) {
            $quote = $this->context->recognizePatterns($element, $fallbacks, array( FigureQuotePattern::class ));
            if ( null !== $quote ) {
                return ConversionOutcome::handled($quote);
            }
        }

        return ConversionOutcome::handled($this->context->convertGeneric($element, $fallbacks));
    }

    /**
     * `core/table` saves its block classes on the figure it wraps the table in.
     * Reading that markup back means returning them to the table they came
     * from; left on the figure they become a wrapper group, so converting the
     * engine's own output would add a level on every pass.
     */
    private static function restoreSavedTableClasses(DOMElement $figure): void
    {
        $classes = SourceDom::tokens($figure->getAttribute('class'));
        if ( ! in_array('wp-block-table', $classes, true) ) {
            return;
        }
        $table = SourceDom::firstChildElement($figure, 'table');
        if ( ! $table instanceof DOMElement ) {
            return;
        }
        // core/table saves its caption attribute as the figure's figcaption.
        // Reading it back as the table's caption keeps it on the table block
        // instead of splitting it into a sibling paragraph inside a new group.
        $figcaption = SourceDom::firstChildElement($figure, 'figcaption');
        if ( $figcaption instanceof DOMElement && null === SourceDom::firstChildElement($table, 'caption') && $figure->ownerDocument instanceof \DOMDocument ) {
            $caption = $figure->ownerDocument->createElement('caption');
            while ( null !== $figcaption->firstChild ) {
                $caption->appendChild($figcaption->firstChild);
            }
            $table->insertBefore($caption, $table->firstChild);
            $figure->removeChild($figcaption);
        }
        $kept = array();
        $moved = array();
        foreach ( $classes as $class ) {
            if ( '' === $class ) {
                continue;
            }
            if ( 'wp-block-table' === $class || str_starts_with($class, 'blocks-engine-') ) {
                $kept[] = $class;
            } else {
                $moved[] = $class;
            }
        }
        if ( array() === $moved ) {
            return;
        }
        $tableClasses = SourceDom::tokens($table->getAttribute('class'));
        $table->setAttribute('class', implode(' ', array_values(array_unique(array_filter(array_merge($moved, $tableClasses), static fn (string $class): bool => '' !== $class)))));
        $figure->setAttribute('class', implode(' ', $kept));
    }
}
