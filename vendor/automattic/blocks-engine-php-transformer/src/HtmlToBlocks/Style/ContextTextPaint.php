<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Static contextual text paint carried into a text block's or text
 * wrapper's colour and typography support, before site-plan preset binding.
 */
final class ContextTextPaint
{
    public function __construct(private readonly StyleResolver $styleResolver)
    {
    }

    /**
     * Text paint a descendant or marker selector (`.banner p`) gives a native
     * text block, carried into the block's colour and typography support.
     * Class-list observations cannot identify such an element, so without
     * the handoff its paint stays in the projected rule, where Global Styles
     * cannot reach it. Only the static winner moves: a property a state,
     * media condition, `!important` or conditional custom property varies
     * stays with the stylesheet, as does an element-local class recipe,
     * which site-plan preset binding already owns.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function apply(string $name, array $attrs, DOMElement $sourceElement): array
    {
        // A group can be the source's own colour boundary when it binds a
        // theme token: its paragraphs inherit from it, not from a surrounding
        // block. Put that token's colour on the group rather than duplicating
        // it on every descendant. Keep its responsive type scale in the
        // stylesheet.
        // A RichText mark already owns its paint; do not duplicate it on the
        // generated paragraph around it.
        $marker = SourceDom::attr($sourceElement, 'data-blocks-engine-richtext-marker');
        $group = 'core/group' === $name;
        $paragraph = 'core/paragraph' === $name;
        if ( ( ! $paragraph && 'core/heading' !== $name && ! $group )
            || ( '' !== $marker && str_contains((string) ( $attrs['content'] ?? '' ), '--blocks-engine-richtext-marker:' . $marker) ) ) {
            return $attrs;
        }
        // A classed text leaf keeps its class-list binding for paint its
        // class recipe gives it, and for its font. Its colour moves only when
        // a context rule (`.story-header .intro`) paints it: class-list
        // observations see the class recipe alone, so no other path gives
        // that colour a native owner. A group can carry a component class
        // without a class recipe for its colour. In that case the contextual
        // winner belongs to this instance.
        $classed = ! $group && $this->hasAuthorClass($sourceElement);
        // A text wrapper is an intermediate paint owner, not a layout group.
        // Don't pin inherited color on a page section or a mixed-content card.
        if ( $group && ! $this->wrapsParagraphText($sourceElement) ) {
            return $attrs;
        }
        $presentation = $this->styleResolver->specificityResolvedPresentationStyle($sourceElement);
        $resting = SourceDeclarations::parse($presentation);
        // A contextual typography recipe can bind the wrapper's font and
        // color together. Promote its color and invariant family, leaving
        // ordinary layout palettes and the recipe's responsive sizes in CSS.
        if ( ( $group && ( ! str_contains($resting['color'] ?? '', 'var(')
                || ! str_contains(SourceDeclarations::verbatim($presentation)['font'] ?? '', 'var(') ) )
            || ( ! isset($resting['color']) && ( $classed || ! $paragraph || ! isset($resting['font-family']) ) ) ) {
            return $attrs;
        }
        // Only a context selector's paint: a class recipe is the site plan's,
        // unless the colour it reads is the instance's own (below).
        $origins = $this->styleResolver->staticRecipeOrigins($sourceElement);
        $wanted = array();
        $contextColor = '!context' === ( $origins['color'] ?? null )
            || ( ! $group && isset($resting['color']) && $this->readsInstanceCustomProperty($sourceElement, (string) $resting['color']) );
        if ( isset($resting['color']) && $contextColor && ! isset($attrs['textColor']) && ! isset($attrs['style']['color']['text'])
            && ! $this->styleResolver->hasStateStyleFamily($sourceElement, 'color') ) {
            $wanted['color'] = array( 'color' );
        }
        if ( $paragraph && ! $classed && isset($resting['font-family']) && '!context' === ( $origins['font-family'] ?? null ) && ! isset($attrs['fontFamily']) && ! isset($attrs['style']['typography']['fontFamily'])
            && ! $this->styleResolver->hasStateStyleFamily($sourceElement, 'font')
            && ! $this->styleResolver->hasStateStyleFamily($sourceElement, 'font-family')
            && ! $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($sourceElement, 'font') ) {
            $wanted['font-family'] = array( 'font', 'font-family' );
        }
        // The recipe's family is the wrapper's too when every breakpoint
        // keeps it: the shorthand's token is then redefined only to scale the
        // size, which stays in the stylesheet, while the family moves to
        // native typography support where Global Styles can reach it.
        if ( $group && '!context' === ( $origins['font'] ?? null ) && ! isset($resting['font-family']) && ! isset($attrs['fontFamily']) && ! isset($attrs['style']['typography']['fontFamily'])
            && ! $this->styleResolver->hasStateStyleFamily($sourceElement, 'font')
            && ! $this->styleResolver->hasStateStyleFamily($sourceElement, 'font-family')
            && ! $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($sourceElement, 'font')
            && ! $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($sourceElement, 'font-family') ) {
            $family = $this->styleResolver->conditionalStyle()->viewportInvariantFontFamily($sourceElement, (string) ( SourceDeclarations::verbatim($presentation)['font'] ?? '' ));
            $mapped = null === $family ? array() : $this->styleResolver->styleAttributeMapper()->map(array( 'font-family' => $family ), static fn (string $value): string => $value);
            if ( isset($mapped['style']['typography']['fontFamily']) ) {
                $attrs['style']['typography']['fontFamily'] = $mapped['style']['typography']['fontFamily'];
            }
        }
        if ( array() === $wanted ) {
            return $attrs;
        }
        $declarations = $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($sourceElement, $resting);
        $relativeValues = array( 'inherit', 'unset', 'initial', 'revert', 'revert-layer', 'currentcolor' );
        foreach ( $wanted as $property => $spellings ) {
            $value = (string) ( $declarations[$property] ?? '' );
            if ( '' === $value || CssValueInspector::isImportant($value)
                || in_array(strtolower(trim($value)), $relativeValues, true)
                || ( $group
                    ? $this->styleResolver->conditionalStyle()->valueReadsDynamicCustomProperty($sourceElement, $value)
                    : $this->styleResolver->conditionalStyle()->readsConditionalCustomProperty($sourceElement, $spellings) ) ) {
                continue;
            }
            $resolved = $this->styleResolver->customProperties->resolve($value, $sourceElement);
            // An unresolved variable or an alias for an inherited/reset value
            // is not an explicit colour boundary.
            if ( 1 === preg_match('/var\(\s*--(?!wp--preset--)/i', $resolved)
                || ( $group && in_array(strtolower(trim($resolved)), $relativeValues, true) ) ) {
                continue;
            }
            $mapped = $this->styleResolver->styleAttributeMapper()->map(
                array( $property => $resolved ),
                static fn (string $value): string => $value
            );
            if ( 'color' === $property && isset($mapped['style']['color']['text']) ) {
                $attrs['style']['color']['text'] = $mapped['style']['color']['text'];
            } elseif ( 'font-family' === $property && isset($mapped['style']['typography']['fontFamily']) ) {
                $attrs['style']['typography']['fontFamily'] = $mapped['style']['typography']['fontFamily'];
            }
        }
        return $attrs;
    }

    /**
     * Whether a class recipe's colour reads a custom property the element's
     * own context redefines (`.case{--ink:…}` around `.label{color:var(--ink)}`),
     * so it renders a different colour than the class gives at the root. The
     * class then paints one colour per instance: class-list observations
     * disagree and the site plan cannot bind the class, so the instance's
     * static colour is the text block's own, like a context selector's. A
     * token the element defines itself (its own recipe or inline style) is
     * part of its class or carrier, not of its context, and one the document
     * root or body redefines (a `.dark` theme class) is the page's.
     */
    private function readsInstanceCustomProperty(DOMElement $sourceElement, string $value): bool
    {
        $parent = $sourceElement->parentNode;
        $page = $sourceElement->ownerDocument?->getElementsByTagName('body')->item(0) ?? $sourceElement->ownerDocument?->documentElement;
        if ( ! str_contains($value, 'var(') || ! $parent instanceof DOMElement || ! $page instanceof DOMElement
            || $parent === $page || isset(SourceDeclarations::inline($sourceElement)['color']) ) {
            return false;
        }
        $resolver = $this->styleResolver->customProperties;
        $inContext = $resolver->resolve($value, $parent);
        return $resolver->resolve($value, $sourceElement) === $inContext && $inContext !== $resolver->resolve($value, $page);
    }

    /**
     * Whether the group directly wraps paragraph content, rather than layout
     * or controls. A rich-text wrapper whose only flow is a list of
     * paragraphs (`<div><ul><li><p>…`) wraps paragraph text as much as one
     * holding a paragraph beside its list. So does one whose only flow is
     * headings (`<div><h3>…`): a rich-text title is the same text wrapper.
     * So does one whose flow is quotations of text (`<div><blockquote>…`),
     * which import as quotes of paragraphs.
     */
    private function wrapsParagraphText(DOMElement $sourceElement): bool
    {
        $tags = SourceDom::directChildTags($sourceElement);
        if ( array() !== array_diff($tags, array('p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote'))
            || SourceDom::hasDirectText($sourceElement) ) {
            return false;
        }
        if ( in_array('blockquote', $tags, true) ) {
            foreach ( $sourceElement->childNodes as $quote ) {
                if ( $quote instanceof DOMElement && 'blockquote' === strtolower($quote->tagName) && ! self::quotesParagraphText($quote) ) {
                    return false;
                }
            }
            return true;
        }
        if ( in_array('p', $tags, true) ) {
            return true;
        }
        if ( array() !== $tags && array() === array_diff($tags, array('h1', 'h2', 'h3', 'h4', 'h5', 'h6')) ) {
            return true;
        }
        foreach ( $sourceElement->childNodes as $list ) {
            if ( $list instanceof DOMElement && in_array(strtolower($list->tagName), array( 'ul', 'ol' ), true) && self::listsParagraphText($list) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether a quotation holds only text: inline content or paragraphs, no nested layout. */
    private static function quotesParagraphText(DOMElement $quote): bool
    {
        $tags = SourceDom::directChildTags($quote);
        $inline = array( 'p', 'a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'del', 'em', 'i', 'ins', 'kbd', 'mark', 'q', 's', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'wbr' );
        return ( array() !== $tags || SourceDom::hasDirectText($quote) ) && array() === array_diff($tags, $inline);
    }

    /** Whether every item of a list holds only paragraph text. */
    private static function listsParagraphText(DOMElement $list): bool
    {
        $items = 0;
        foreach ( $list->childNodes as $item ) {
            if ( ! $item instanceof DOMElement ) {
                continue;
            }
            $tags = SourceDom::directChildTags($item);
            if ( 'li' !== strtolower($item->tagName) || SourceDom::hasDirectText($item)
                || ! in_array('p', $tags, true) || array() !== array_diff($tags, array('p')) ) {
                return false;
            }
            ++$items;
        }
        return $items > 0;
    }

    /** Whether the source element carries a class its author wrote, as opposed to an engine marker. */
    private function hasAuthorClass(DOMElement $sourceElement): bool
    {
        foreach ( preg_split('/\s+/', trim(SourceDom::attr($sourceElement, 'class'))) ?: array() as $class ) {
            if ( '' !== $class && ! str_starts_with($class, 'blocks-engine-') ) {
                return true;
            }
        }
        return false;
    }
}
