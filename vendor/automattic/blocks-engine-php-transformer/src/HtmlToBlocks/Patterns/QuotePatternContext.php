<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CommentTextRunBoundaries;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

final class QuotePatternContext
{
    public function __construct(
        private readonly StyleResolver $styleResolver
    ) {
    }

    /**
     * Resolve only text styles for the paragraph replacing a consumed blockquote.
     * Do not resolve box presentation: that can register generated geometry even
     * when the caller subsequently discards the box attributes.
     *
     * @return array<string, mixed>
     */
    public function figureQuotationTypography(DOMElement $blockquote): array
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($blockquote);
        $typography = array_intersect_key($declarations, array_flip(array(
            'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'text-transform',
        )));
        $mapped = $this->styleResolver->styleAttributeMapper()->map(
            $typography,
            fn (string $value): string => $this->styleResolver->customProperties->resolve($value, $blockquote)
        );
        return $mapped['style']['typography'] ?? array();
    }

    /** @return array<string, mixed> Authored margins for the existing text carrier. */
    public function figureQuotationSpacing(DOMElement $blockquote): array
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($blockquote);
        $margins = array_intersect_key($declarations, array_flip(array(
            'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        )));
        $mapped = $this->styleResolver->styleAttributeMapper()->map(
            $margins,
            fn (string $value): string => $this->styleResolver->customProperties->resolve($value, $blockquote)
        );
        return $mapped['style']['spacing'] ?? array();
    }

    /**
     * The quotation's RichText. Under a clip that author motion carries it
     * across, the text runs the source split with empty comments
     * (`“<!---->{quote}<!---->”`) are painted one by one, so they keep
     * their boundaries ({@see StyleResolver::movesTextAcrossClip()}).
     */
    public function quotationContent(DOMElement $blockquote): string
    {
        $content = SourceDom::innerHtmlWithoutTags($this->paintedClone($blockquote), array( 'cite', 'footer' ));
        return str_contains($content, '<!---->') && $this->styleResolver->movesTextAcrossClip($blockquote)
            ? CommentTextRunBoundaries::keepEmptySeams($content)
            : $content;
    }

    /** The element as RichText reads it, without white space its source never paints. */
    private function paintedClone(DOMElement $element): DOMElement
    {
        $clone = $element->cloneNode(true);
        if ( ! $clone instanceof DOMElement ) {
            throw new \LogicException('Cloning a DOMElement must produce a DOMElement.');
        }
        $this->styleResolver->collapseUnpaintedWhitespace($element, $clone);
        return $clone;
    }

    /** Whether collapsing the caption would discard its independent line box. */
    public function captionNeedsLineBox(DOMElement $caption): bool
    {
        $authored = $this->styleResolver->structuralPresentationDeclarations($caption);
        foreach ( array( 'font-size', 'line-height' ) as $property ) {
            if ( isset($authored[$property]) && '' !== $this->styleResolver->typography()->authoredInheritedPropertyWinner($caption, $property) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The sides whose margin the author sets, at any viewport.
     *
     * @return list<string>
     */
    public function authoredMarginSides(DOMElement $element): array
    {
        $sides = array(
            'top' => array( 'margin', 'margin-top', 'margin-block', 'margin-block-start' ),
            'right' => array( 'margin', 'margin-right', 'margin-inline', 'margin-inline-end', 'margin-inline-start' ),
            'bottom' => array( 'margin', 'margin-bottom', 'margin-block', 'margin-block-end' ),
            'left' => array( 'margin', 'margin-left', 'margin-inline', 'margin-inline-start', 'margin-inline-end' ),
        );
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array_values(array_unique(array_merge(...array_values($sides)))));
        return array_keys(array_filter($sides, static fn (array $properties): bool => array() !== array_filter(array_intersect_key($declared, array_flip($properties)))));
    }

    /** Preserve the typography of the caption consumed by a native quote. */
    public function figureCaptionContent(DOMElement $caption): string
    {
        $content = SourceDom::innerHtml($this->paintedClone($caption));
        $declarations = array();
        $authored = $this->styleResolver->structuralPresentationDeclarations($caption);
        foreach (array('font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'text-transform', 'color') as $property) {
            $value = isset($authored[$property]) ? $this->styleResolver->typography()->authoredInheritedPropertyWinner($caption, $property) : '';
            if ('' !== $value) {
                $declarations[$property] = $value;
            }
        }
        $style = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations);
        // The caption was a block, not an inline run inside the figure's
        // inherited line box. Keep its typography on that block so a larger
        // parent strut cannot increase the quote's height and move later flow.
        return '' === $style ? $content : '<span style="display:block;' . htmlspecialchars($style, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $content . '</span>';
    }

    /** Whether the attribution's own flex or grid layout places its children. */
    public function attributionOwnsLayout(DOMElement $attribution): bool
    {
        $display = strtolower(trim((string) ($this->styleResolver->structuralPresentationDeclarations($attribution)['display'] ?? '')));
        return in_array($display, array('flex', 'inline-flex', 'grid', 'inline-grid'), true);
    }

    /**
     * Whether the author styles the attribution itself. Core's cite is another
     * element: it is italic and no footer rule reaches it.
     */
    public function attributionOwnsPresentation(DOMElement $attribution): bool
    {
        return array() !== $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($attribution, null);
    }

    public function citationFromElement(DOMElement $element): string
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'cite', 'footer', 'figcaption' ), true) ) {
                $content = SourceDom::innerHtmlWithProjectedMarkers(
                    $child,
                    $this->styleResolver->richTextSourceMarkers(...),
                    $this->styleResolver->serializedInlineStyle(...),
                    $this->styleResolver->collapseUnpaintedWhitespace(...)
                );
                // The native quote already saves a cite carrier. Wrapping its
                // contents in source-container classes changes selector topology.
                return $content;
            }
        }

        return '';
    }
}
