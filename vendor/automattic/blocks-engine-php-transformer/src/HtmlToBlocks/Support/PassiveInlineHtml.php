<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;

/** Serialize source label and expression content without active markup. */
final class PassiveInlineHtml
{
    public static function content(DOMElement $element, bool $tabLabel = false): string
    {
        $html = '';
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                $html .= HtmlSerialization::text($child->textContent);
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ( in_array($tag, array('script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'form', 'template', 'noscript', 'svg'), true) ) {
                continue;
            }
            if ( $tabLabel ? 'span' !== $tag : ! in_array($tag, array('a', 'abbr', 'b', 'br', 'code', 'em', 'i', 'img', 'kbd', 'mark', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u', 'var'), true) ) {
                $html .= self::content($child, $tabLabel);
                continue;
            }
            $attrs = array();
            foreach ( $child->attributes as $attribute ) {
                $name = strtolower($attribute->name);
                $value = $attribute->value;
                if ( $tabLabel ? 'class' !== $name : ! in_array($name, array('class', 'id', 'style', 'title', 'aria-label', 'aria-hidden', 'alt', 'width', 'height', 'href', 'src', 'target', 'rel'), true) ) {
                    continue;
                }
                if ( SourceDom::isFallbackUrlAttribute($name) && ! SourceDom::safeFallbackUrl($value, $name, $tag) ) {
                    continue;
                }
                $attrs[$name] = $value;
            }
            $html .= '<' . $tag . HtmlSerialization::attributes($attrs, array_keys($attrs)) . '>';
            if ( ! in_array($tag, array('br', 'img'), true) ) {
                $html .= self::content($child, $tabLabel) . '</' . $tag . '>';
            }
        }
        return $html;
    }
}
