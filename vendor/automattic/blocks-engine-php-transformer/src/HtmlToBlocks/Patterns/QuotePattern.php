<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

use const XML_TEXT_NODE;

final class QuotePattern implements PatternRecognizerInterface
{
    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime $runtime,
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock,
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier $sourceElementClassifier
    ) {
    }

    use PatternDomHelpersTrait;

    private const STRUCTURAL_CONTENT_PATTERN = '/<(?:address|article|aside|blockquote|details|div|dl|figure|h[1-6]|hr|main|menu|nav|ol|p|pre|section|table|ul)\b/i';

    public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        return $this->matchBlockquote($element, $context);
    }

    public function matchBlockquote(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        $quotes = $context->quoteContext();
        $converter = $context->recursiveConverter();
        if ( null === $quotes || null === $converter ) {
            return null;
        }

        // A structured attribution is a layout subtree, not citation RichText.
        // Flattening its footer drops decorative rules, flex geometry and margins.
        $footer = SourceDom::firstChildElement($element, 'footer');
        $attribution = '';
        if ($footer instanceof DOMElement) {
            foreach ($footer->childNodes as $child) {
                // Decorative rules alone do not make a phrasing citation structural.
                if ($child instanceof DOMElement && !SourceDom::isAriaHidden($child)) {
                    $attribution .= $child->ownerDocument->saveHTML($child);
                }
            }
        }
        // A footer that lays out its children (a rule beside the name) is a
        // layout container too. A bare RichText cite drops that layout and
        // the footer's own font, so the name falls back to quote defaults.
        if ($footer instanceof DOMElement && (preg_match(self::STRUCTURAL_CONTENT_PATTERN, $attribution) || $quotes->attributionOwnsLayout($footer) || $quotes->attributionOwnsPresentation($footer))) {
            $fallbacks = array();
            $children = $converter->children($element, $fallbacks, true);
            foreach ($children as &$child) {
                if ('footer' === ($child['attrs']['tagName'] ?? '')) {
                    // Attribution is not a site landmark. Keep its layout but
                    // do not let shell extraction mistake it for the site footer.
                    $attributes = $child['attrs'];
                    $attributes['tagName'] = 'div';
                    $child = $this->createBlock->createBlock('core/group', $attributes, $child['innerBlocks'], $footer);
                }
            }
            unset($child);
            return new PatternRecognitionResult(
                $this->createBlock->createBlock('core/quote', $context->presentationAttributes($element), $children, $element),
                $fallbacks
            );
        }

        // RichText citations cannot represent a layout container. Keep such
        // footers in generic lowering so their spacing and children survive.
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement
                && in_array(strtolower($child->tagName), array('cite'), true)
                && $this->hasStructuredCitationContent($child) ) {
                $fallbacks = array();
                $innerBlocks = $converter->childrenWithoutTags($element, $fallbacks, array('cite', 'footer'));
                $innerBlocks[] = $this->createBlock->createBlock(
                    'core/group',
                    array_merge($context->presentationAttributes($child), array('tagName' => 'div')),
                    $converter->children($child, $fallbacks, false),
                    $child
                );
                return new PatternRecognitionResult(
                    $this->createBlock->createBlock('core/quote', $context->presentationAttributes($element), $innerBlocks, $element),
                    $fallbacks
                );
            }
        }

        $citation = $quotes->citationFromElement($element);
        $value = $quotes->quotationContent($element);
        if ( ! $this->runtime->hasVisibleText($value) ) {
            // Hand-made pages indent images with a bare blockquote. Keep the
            // lowered children; only a blockquote that lowers to nothing is dropped.
            $fallbacks = array();
            $innerBlocks = $converter->childrenWithoutTags($element, $fallbacks, array( 'cite', 'footer' ));
            if ( array() === $innerBlocks ) {
                return null;
            }
            return new PatternRecognitionResult(
                $this->createBlock->createBlock('core/quote', $context->presentationAttributes($element), $innerBlocks, $element),
                $fallbacks
            );
        }

        $createBlock = $this->createBlock->createBlock(...);
        if ( SourceDom::hasClass($element, 'wp-block-pullquote') ) {
            return new PatternRecognitionResult($createBlock('core/pullquote', array_filter(array_merge($context->presentationAttributes($element), array(
                'value'    => $value,
                'citation' => $citation,
            )), static fn ($value): bool => '' !== $value), array(), $element));
        }

        $fallbacks = array();
        $innerBlocks = $this->phrasingQuoteChildren($element, $value, $context, $quotes);
        if ( array() === $innerBlocks ) {
            $innerBlocks = $converter->childrenWithoutTags($element, $fallbacks, array( 'cite', 'footer' ));
        }
        if ( array() === $innerBlocks ) {
            $innerBlocks[] = $createBlock('core/paragraph', array( 'content' => $value ));
        }

        return new PatternRecognitionResult(
            $createBlock('core/quote', array_filter(array_merge($context->presentationAttributes($element), array( 'citation' => $citation )), static fn ($value): bool => '' !== $value), $innerBlocks, $element),
            $fallbacks
        );
    }

    private function hasStructuredCitationContent(DOMElement $element): bool
    {
        foreach ($element->getElementsByTagName('*') as $descendant) {
            if (preg_match('/^(?:div|p|h[1-6]|ul|ol|table)$/', strtolower($descendant->tagName))
                && '' !== trim($descendant->textContent)) {
                return true;
            }
        }
        return false;
    }

    public function matchFigureBlockquote(DOMElement $figure, DOMElement $blockquote, PatternContext $context): ?PatternRecognitionResult
    {
        $quotes = $context->quoteContext();
        $converter = $context->recursiveConverter();
        if ( null === $quotes || null === $converter ) {
            return null;
        }

        $citation = $quotes->citationFromElement($blockquote);
        $caption = SourceDom::firstChildElement($figure, 'figcaption');
        // The figure collapses into core/quote only when it holds just the
        // blockquote, its caption, and aria-hidden decoration. Any other
        // child (a rating row, an author card) has no place in the quote, and
        // a caption carrying block content cannot become the RichText
        // citation. Leave those figures to generic lowering so every child
        // survives as its own block.
        foreach ( $figure->childNodes as $child ) {
            if ( $child instanceof DOMElement
                && ! $child->isSameNode($blockquote)
                && ! ( $caption instanceof DOMElement && $child->isSameNode($caption) )
                && ! SourceDom::isAriaHidden($child) ) {
                return null;
            }
        }
        if ( '' === $citation && $caption instanceof DOMElement && preg_match(self::STRUCTURAL_CONTENT_PATTERN, SourceDom::innerHtml($caption)) ) {
            return null;
        }
        // A caption with its own font metrics needs its own block line box.
        // An inline RichText citation sits in the native cite's larger strut;
        // styling a span cannot preserve the source figure's height. Keep the
        // figure and lower both children independently instead.
        if ( '' === $citation && $caption instanceof DOMElement && $quotes->captionNeedsLineBox($caption) ) {
            return null;
        }
        // A quote writes its citation last, so a caption above the quotation
        // keeps its place only as a sibling.
        if ( '' === $citation && $caption instanceof DOMElement && $this->precedes($caption, $blockquote) ) {
            return null;
        }
        if ( '' === $citation && $caption instanceof DOMElement ) {
            $citation = $quotes->figureCaptionContent($caption);
            $captionClass = trim(SourceDom::attr($caption, 'class'));
            if ( '' !== $captionClass ) {
                $citation = '<span class="' . htmlspecialchars($captionClass, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $citation . '</span>';
            }
        }

        $value = $quotes->quotationContent($blockquote);
        if ( ! $this->runtime->hasVisibleText($value) ) {
            return null;
        }

        // The figure and the blockquote each have the browser's margins until the
        // author sets them, and the quote is one box for both. A phrasing
        // quotation has a paragraph to carry the blockquote's authored margin;
        // any other one-sided margin needs both boxes.
        // A pullquote saves both boxes.
        $isPullquote = SourceDom::hasClass($figure, 'wp-block-pullquote') || SourceDom::hasClass($blockquote, 'wp-block-pullquote');
        $quoteChildren = $this->phrasingQuoteChildren($blockquote, $value, $context, $quotes);
        $figureSides = $isPullquote ? array() : $quotes->authoredMarginSides($figure);
        $blockquoteSides = $isPullquote ? array() : $quotes->authoredMarginSides($blockquote);
        $browserSides = array_diff($blockquoteSides, $figureSides);
        if ( array() !== array_diff($figureSides, $blockquoteSides) || ( array() === $quoteChildren && array() !== $browserSides ) ) {
            return null;
        }

        $createBlock = $this->createBlock->createBlock(...);
        $attrs = array_filter(array_merge($context->presentationAttributes($figure), array( 'citation' => $citation )), static fn ($value): bool => is_array($value) ? array() !== $value : '' !== $value);

        foreach ( $browserSides as $side ) {
            // A rule for `blockquote` reaches the quote, never the figure.
            $attrs['style']['spacing']['margin'][$side] = in_array($side, array( 'top', 'bottom' ), true) ? '1em' : '40px';
        }

        if ( $isPullquote ) {
            return new PatternRecognitionResult($createBlock('core/pullquote', array_merge($attrs, array( 'value' => $value )), array(), $figure));
        }

        $fallbacks = array();
        $innerBlocks = array();
        foreach ( $figure->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || $child->isSameNode($blockquote) || ( $caption instanceof DOMElement && $child->isSameNode($caption) ) ) {
                continue;
            }
            $content = SourceDom::innerHtml($child);
            if ( ! SourceDom::isAriaHidden($child) || ! $this->runtime->hasVisibleText($content) ) {
                continue;
            }
            $innerBlocks[] = $createBlock('core/paragraph', array_merge($context->presentationAttributes($child), array( 'content' => $content )), array(), $child);
        }
        if ( array() !== $quoteChildren ) {
            // Preserve authored spacing on the existing carrier, not an extra
            // RichText element. Keep the synthetic class to neutralize theme
            // paragraph defaults where the source has no authored margins.
            $spacing = $quotes->figureQuotationSpacing($blockquote);
            $quoteChildren[0] = $createBlock('core/paragraph', array(
                'content' => $value,
                'className' => 'blocks-engine-synthetic-paragraph' . (array() !== $spacing ? ' blocks-engine-source-box-paragraph' : ''),
                'style' => array_filter(array(
                    'typography' => $quotes->figureQuotationTypography($blockquote),
                    'spacing' => $spacing,
                )),
            ));
        }
        $innerBlocks = array_merge($innerBlocks, $quoteChildren);
        if ( array() === $innerBlocks ) {
            $innerBlocks = $converter->childrenWithoutTags($blockquote, $fallbacks, array( 'cite', 'footer' ));
        }
        if ( array() === $innerBlocks ) {
            $innerBlocks[] = $createBlock('core/paragraph', array( 'content' => $value ));
        }

        return new PatternRecognitionResult($createBlock('core/quote', $attrs, $innerBlocks, $figure), $fallbacks);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function phrasingQuoteChildren(DOMElement $element, string $value, PatternContext $context, QuotePatternContext $quotes): array
    {
        // A blockquote may be wrapped in phrasing elements while still carrying
        // structural descendants. Send that shape through child lowering so the
        // structural nodes become inner blocks rather than paragraph RichText.
        if ( preg_match(self::STRUCTURAL_CONTENT_PATTERN, $value) ) {
            return array();
        }

        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($child->tagName);
            if ( in_array($tagName, array( 'cite', 'footer' ), true) ) {
                continue;
            }
            if ( 'br' === $tagName || $this->sourceElementClassifier->isInlineContentElement($tagName) ) {
                continue;
            }

            return array();
        }

        return array( $this->createBlock->createBlock('core/paragraph', array_filter(array(
            'content'   => $value,
            'className' => 'blocks-engine-synthetic-paragraph',
        ), static fn (string $value): bool => '' !== $value)) );
    }

    private function precedes(DOMElement $element, DOMElement $sibling): bool
    {
        for ( $node = $element->nextSibling; null !== $node; $node = $node->nextSibling ) {
            if ( $node->isSameNode($sibling) ) {
                return true;
            }
        }
        return false;
    }
}
