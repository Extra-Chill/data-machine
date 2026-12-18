<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use DOMElement;

/** The simple span identity that a native paragraph can retain through RichText edits. */
final class AddressableInlineLayoutLeaf
{
    /**
     * A text-only span whose only source attribute is its class: a paragraph
     * can be that span. A span inside a link stays in a carrier, which keeps the link
     * pushed down around its text.
     */
    public static function isPlainTextSpan(DOMElement $element): bool
    {
        if ('span' !== strtolower($element->tagName) || 0 !== SourceDom::childElementCount($element) || '' === trim($element->textContent)) return false;
        foreach (\Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::authoredAttributes($element) as $attribute) {
            if ('class' !== strtolower($attribute->name) && 'data-blocks-engine-richtext-marker' !== strtolower($attribute->name)) return false;
        }
        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            if ('a' === strtolower($ancestor->tagName)) return false;
        }
        return true;
    }

    /** @return array{id: string, class_name: string, display: string}|null */
    public static function identity(DOMElement $element, StyleResolver $styles): ?array
    {
        if ('span' !== strtolower($element->tagName)
            || 0 !== SourceDom::childElementCount($element)
            || '' !== SourceDom::attr($element, 'style')
        ) return null;
        $id = SourceDom::attr($element, 'id');
        if (1 !== preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,199}$/', $id)) return null;
        foreach (\Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::authoredAttributes($element) as $attribute) {
            if (!in_array(strtolower($attribute->name), array('id', 'class'), true)) return null;
        }
        $display = $styles->conditionalStyle()->declaredPresentation($element, 'display');
        if ($display->isConditional()) return null;
        return array('id' => $id, 'class_name' => SourceDom::attr($element, 'class'), 'display' => $display->base());
    }
}
