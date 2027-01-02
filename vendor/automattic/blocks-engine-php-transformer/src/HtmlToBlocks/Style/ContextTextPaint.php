<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Static contextual text paint carried into a text block's or text
 * wrapper's colour and typography support, before site-plan preset binding.
 */
final class ContextTextPaint
{
    /** @var \WeakMap<\DOMDocument, array<string, list<DOMElement>>> Classed elements by presentation class list. */
    private \WeakMap $elementsByClassList;

    /** @var \WeakMap<\DOMDocument, array<string, bool>> Whether a class list's elements differ in text colour. */
    private \WeakMap $variedClassLists;

    public function __construct(private readonly StyleResolver $styleResolver)
    {
        $this->elementsByClassList = new \WeakMap();
        $this->variedClassLists = new \WeakMap();
    }

    /**
     * Text paint a descendant or marker selector (`.banner p`) gives a native
     * text block, carried into the block's colour and typography support.
     * Class-list observations cannot identify such an element, so without
     * the handoff its paint stays in the projected rule, where Global Styles
     * cannot reach it. Only the static winner moves: a property a state
     * (unless its rule is `!important`, which still outranks the block's
     * colour), media condition (unless its rules agree at every width),
     * `!important` or conditional custom property varies
     * stays with the stylesheet, as does an element-local class recipe,
     * which site-plan preset binding already owns. The exception is a class
     * list whose elements differ in colour (`.label` beside `.hero .label`):
     * no one observation describes it, so each text block takes its own. So
     * does a paragraph with no class, whose colour a type rule (`p`) sets: no
     * observation names it at all. It stays with the stylesheet if another
     * state could change it. A heading's type rule becomes the theme's
     * heading element style instead.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function apply(string $name, array $attrs, DOMElement $sourceElement): array
    {
        // A group can be the source's own colour boundary, whether its rule
        // names a theme token or a plain colour: its paragraphs inherit from
        // it, not from a surrounding block. Put that colour on the group
        // rather than duplicating it on every descendant. Keep its responsive
        // type scale in the stylesheet.
        // A RichText mark already owns its paint; do not duplicate it on the
        // generated paragraph around it.
        $marker = SourceDom::attr($sourceElement, 'data-blocks-engine-richtext-marker');
        $group = 'core/group' === $name;
        $paragraph = 'core/paragraph' === $name;
        $quote = 'core/quote' === $name;
        // A list owns the colour its items inherit. A `<select>` also imports as
        // a list, but its colour belongs to the form control.
        $list = 'core/list-item' === $name
            || ( 'core/list' === $name && in_array(strtolower($sourceElement->tagName), array( 'ul', 'ol' ), true) );
        if ( ( ! $paragraph && 'core/heading' !== $name && ! $group && ! $list && ! $quote )
            || ( '' !== $marker && str_contains((string) ( $attrs['content'] ?? '' ), '--blocks-engine-richtext-marker:' . $marker) ) ) {
            return $attrs;
        }
        // A classed text leaf keeps its class-list binding for paint its
        // class recipe gives it. Its colour, and a paragraph's font, move
        // only when a context rule (`.story-header .intro`) sets them:
        // class-list observations see the class recipe alone, so no other
        // path gives them a native owner. A group can carry a component class
        // without a class recipe for its colour. In that case the contextual
        // winner belongs to this instance.
        // A text wrapper is an intermediate paint owner, not a layout group.
        // Don't pin inherited color on a page section or a mixed-content card.
        $looseText = $group && self::wrapsLooseText($sourceElement);
        // Its font is still its own to give: the text and buttons inside inherit it.
        $ownsColor = ! $group || $looseText || $this->wrapsParagraphText($sourceElement);
        $presentation = $this->styleResolver->specificityResolvedPresentationStyle($sourceElement);
        $resting = SourceDeclarations::parse($presentation);
        if ( ! $ownsColor || $this->styleResolver->authorViewport->overlayChanges($sourceElement, 'color') ) {
            unset($resting['color']);
        }
        // Media rules that together cover every width with one colour leave
        // no resting rule behind, but the colour is as static as one.
        $everyWidthColor = ! $ownsColor || $this->styleResolver->authorViewport->overlayChanges($sourceElement, 'color') || isset($resting['color']) || ! $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($sourceElement, 'color') ? '' : $this->styleResolver->conditionalStyle()->viewportInvariantConditionalValue($sourceElement, 'color');
        if ( '' !== $everyWidthColor ) {
            $resting['color'] = $everyWidthColor;
        }
        // A `font` shorthand with a fluid size or a token (`clamp(…)/1.3
        // var(--serif)`) stays whole, so it has no family longhand.
        // The paragraphs made of a wrapper's loose text have no class to be
        // observed by, so the wrapper is the only owner their font can have.
        // A quote's paragraphs inherit its font, so the quote owns it for them,
        // as a list item or a group does for the text and buttons it holds.
        // A heading states its own too: preset binding drops it again where
        // the theme's heading style gives the same font.
        $ownsFont = ($paragraph || $group || $quote || in_array($name, array( 'core/heading', 'core/list-item' ), true))
            && !$this->styleResolver->authorViewport->overlayChanges($sourceElement, 'font-family');
        $fontShorthand = $ownsFont ? $this->styleResolver->typography()->restingFontShorthand($sourceElement) : null;
        $setsFont = $ownsFont && ( null !== $fontShorthand || isset($resting['font-family']) );
        if ( ! isset($resting['color']) && ! $setsFont ) {
            return $attrs;
        }
        // A contextual typography recipe can bind the wrapper's font and
        // color together. Promote its invariant family with its color,
        // leaving the recipe's responsive sizes in CSS.
        $typographyRecipe = $group && str_contains((string) ( $resting['color'] ?? '' ), 'var(')
            && str_contains(SourceDeclarations::verbatim($presentation)['font'] ?? '', 'var(');
        // Only a context selector's paint: a class recipe is the site plan's,
        // unless one device's own sheet paints it, which another device's may
        // paint otherwise, the colour it reads is the instance's own, its
        // class list paints more than one colour (below) or, for a paragraph,
        // it has no class list for the site plan to observe (`p{color:…}`).
        $origins = $this->styleResolver->staticRecipeOrigins($sourceElement);
        $wanted = array();
        $contextColor = '' !== $everyWidthColor || '!context' === ( $origins['color'] ?? null )
            || ( isset($resting['color']) && $this->styleResolver->deviceSheetSets($sourceElement, 'color') )
            || ( ! $group && isset($resting['color']) && $this->readsInstanceCustomProperty($sourceElement, (string) $resting['color']) )
            || ( ! $group && isset($resting['color']) && $this->classListVariesInColor($sourceElement) )
            || ( $paragraph && isset($resting['color']) && '' === $this->classListKey($sourceElement)
                && ! $this->styleResolver->mayTakeOtherTextColor($sourceElement, (string) $resting['color']) );
        if ( ! $quote && isset($resting['color']) && $contextColor && ! isset($attrs['textColor']) && ! isset($attrs['style']['color']['text'])
            && ! $this->styleResolver->hasStateValueBlockSettingOverrides($sourceElement, 'color') ) {
            $wanted['color'] = array( 'color' );
        }
        $fontProperty = null !== $fontShorthand ? 'font' : 'font-family';
        // A paragraph made around a lone link does not carry the link's
        // classes, so no class-list observation gives it their recipe either.
        $aroundLink = $paragraph && null !== $fontShorthand && 'a' === strtolower($sourceElement->tagName);
        // `.item .title` restating `.title` or `h3` is one more rule that can
        // keep a Global Styles font from the heading.
        $restatedByContext = 'core/heading' === $name && $this->styleResolver->contextRuleSets($sourceElement, $fontProperty);
        if ( $setsFont && ( $aroundLink || '!context' === ( $origins[$fontProperty] ?? null ) || $restatedByContext || $this->styleResolver->deviceSheetSets($sourceElement, $fontProperty) ) && ! isset($attrs['fontFamily']) && ! isset($attrs['style']['typography']['fontFamily'])
            && ! $this->styleResolver->hasStateStyleFamily($sourceElement, 'font')
            && ! $this->styleResolver->hasStateStyleFamily($sourceElement, 'font-family')
            && ! $this->styleResolver->conditionalStyle()->variesFontFamily($sourceElement, null === $fontShorthand
                ? $this->styleResolver->customProperties->resolve((string) $resting['font-family'], $sourceElement)
                : $this->styleResolver->conditionalStyle()->viewportInvariantFontFamily($sourceElement, $fontShorthand)) ) {
            if ( null === $fontShorthand ) {
                $wanted['font-family'] = array( 'font', 'font-family' );
            } else {
                // The presentation keeps the `!important` that
                // restingFontShorthand() drops.
                $attrs = $this->withInvariantFamily($attrs, $sourceElement, (string) ( $resting['font'] ?? '' ));
            }
        }
        // The recipe's family is the wrapper's too when every breakpoint
        // keeps it: the shorthand's token is then redefined only to scale the
        // size, which stays in the stylesheet, while the family moves to
        // native typography support where Global Styles can reach it.
        if ( $ownsFont && $typographyRecipe && '!context' === ( $origins['font'] ?? null ) && ! isset($resting['font-family']) && ! isset($attrs['fontFamily']) && ! isset($attrs['style']['typography']['fontFamily'])
            && ! $this->styleResolver->hasStateStyleFamily($sourceElement, 'font')
            && ! $this->styleResolver->hasStateStyleFamily($sourceElement, 'font-family')
            && ! $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($sourceElement, 'font')
            && ! $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($sourceElement, 'font-family') ) {
            $attrs = $this->withInvariantFamily($attrs, $sourceElement, (string) ( SourceDeclarations::verbatim($presentation)['font'] ?? '' ));
        }
        if ( array() === $wanted ) {
            return $attrs;
        }
        $declarations = $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($sourceElement, $resting);
        if ( '' !== $everyWidthColor ) {
            $declarations['color'] = $everyWidthColor;
        } elseif ( ($paragraph || 'core/heading' === $name) && isset($wanted['color'], $resting['color']) && ! isset($declarations['color'])
            && $sourceElement->hasAttribute(CaptureEvidence::DEVICE_CLASS)
            && ! $this->styleResolver->conditionalStyle()->valueReadsDynamicCustomProperty($sourceElement, $resting['color']) ) {
            $color = $this->styleResolver->customProperties->resolve($resting['color'], $sourceElement);
            $shared = $this->styleResolver->authorViewport->sharedSwappedTextColor($sourceElement, $color);
            if (null !== $shared) $declarations['color'] = $shared;
        }
        // variesFontFamily() read the same family at every breakpoint.
        if ( isset($wanted['font-family']) ) {
            $declarations['font-family'] = $resting['font-family'];
        }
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
     * The family a whole `font` shorthand renders at every breakpoint, as
     * native typography support. Its size and leading stay in the stylesheet.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withInvariantFamily(array $attrs, DOMElement $sourceElement, string $font): array
    {
        $family = $this->styleResolver->conditionalStyle()->viewportInvariantFontFamily($sourceElement, $font);
        // A system font (`font: caption`) or a CSS-wide keyword names no family.
        $mapped = null === $family || in_array(strtolower($family), array( 'inherit', 'unset', 'initial', 'revert', 'revert-layer' ), true)
            ? array()
            : $this->styleResolver->styleAttributeMapper()->map(array( 'font-family' => $family ), static fn (string $value): string => $value);
        if ( isset($mapped['style']['typography']['fontFamily']) ) {
            $attrs['style']['typography']['fontFamily'] = $mapped['style']['typography']['fontFamily'];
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
     * Whether the document's elements with this element's class list differ in
     * resting text colour, or in whether a media condition changes it. Their
     * class-list observations then disagree, and the site plan binds none of
     * them (see DesignUsageCollector::recordClassStyles()).
     */
    private function classListVariesInColor(DOMElement $sourceElement): bool
    {
        $document = $sourceElement->ownerDocument;
        $key = $this->classListKey($sourceElement);
        if ( null === $document || '' === $key ) {
            return false;
        }
        $varied = $this->variedClassLists[$document] ?? array();
        if ( ! isset($varied[$key]) ) {
            $seen = array();
            foreach ( $this->elementsWithClassList($document, $key) as $element ) {
                $seen[$this->colorSignature($element)] = true;
                if ( count($seen) > 1 ) {
                    break;
                }
            }
            $varied[$key] = count($seen) > 1;
            $this->variedClassLists[$document] = $varied;
        }
        return $varied[$key];
    }

    /** @return list<DOMElement> */
    private function elementsWithClassList(\DOMDocument $document, string $key): array
    {
        if ( ! isset($this->elementsByClassList[$document]) ) {
            $index = array();
            foreach ( $document->getElementsByTagName('*') as $element ) {
                $classes = $this->classListKey($element);
                if ( '' !== $classes ) {
                    $index[$classes][] = $element;
                }
            }
            $this->elementsByClassList[$document] = $index;
        }
        return $this->elementsByClassList[$document][$key] ?? array();
    }

    private function classListKey(DOMElement $element): string
    {
        $classes = SourceDom::tokens($this->styleResolver->presentationClassName(SourceDom::attr($element, 'class')));
        sort($classes, SORT_STRING);
        return implode(' ', $classes);
    }

    private function colorSignature(DOMElement $element): string
    {
        $value = (string) ( SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($element))['color'] ?? '' );
        $resolved = $this->styleResolver->customProperties->resolve($value, $element);
        return implode("\0", array(
            CssColor::hex($resolved) ?? $resolved,
            $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'color') ? 'conditional' : '',
        ));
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

    /**
     * Whether the group wraps text no text element holds
     * (`<div><div><span>12 €</span></div></div>`), which imports as synthetic
     * paragraphs. An icon, a select or an empty link beside the text is not
     * that text: the icon takes no text paint, the select keeps the paint it
     * had, and the link (a fade or a click area over the text) has no text.
     */
    private static function wrapsLooseText(DOMElement $sourceElement): bool
    {
        if ( SourceDom::hasDirectText($sourceElement) ) {
            return false;
        }
        $text = false;
        $pending = array( $sourceElement );
        while ( null !== ( $element = array_pop($pending) ) ) {
            $text = $text || SourceDom::hasDirectText($element);
            foreach ( $element->childNodes as $child ) {
                if ( ! $child instanceof DOMElement || in_array(strtolower($child->tagName), array( 'svg', 'img', 'select' ), true)
                    || ( 'a' === strtolower($child->tagName) && null === $child->firstElementChild && '' === trim($child->textContent) ) ) {
                    continue;
                }
                if ( ! in_array(strtolower($child->tagName), array( 'div', 'span' ), true) ) {
                    return false;
                }
                $pending[] = $child;
            }
        }
        return $text;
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
}
