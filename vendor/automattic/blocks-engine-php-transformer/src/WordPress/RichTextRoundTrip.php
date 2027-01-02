<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

use DOMElement;

/**
 * Whether markup stored in a `rich-text` block attribute survives the editor's
 * parse and save (`@wordpress/rich-text` create() then toHTMLString()).
 *
 * Text, `<br>` and elements that wrap text round-trip. An element with no text
 * (after whitespace collapsing) is kept only as an object replacement: create()
 * drops it when it has no attributes, and toHTMLString() saves it as a start tag
 * without children or end tag. So only an attributed void element survives;
 * any other textless element changes the saved markup and the editor flags the
 * block invalid unless a deprecated save happens to match.
 *
 * A textless element that wraps such an object (a link around an image) is not
 * empty: its value holds the object, so create() applies it as a format around
 * that object and toHTMLString() saves it back unchanged.
 */
final class RichTextRoundTrip
{
    private const VOID_TAGS = array( 'area', 'base', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

    /** Whether the children of `$container`, saved as a rich-text value, survive. */
    public static function keepsContent(DOMElement $container): bool
    {
        return array() === self::lossyElements($container);
    }

    /**
     * The outermost descendants of `$container` that a rich-text round trip
     * drops or rewrites.
     *
     * @return list<DOMElement>
     */
    public static function lossyElements(DOMElement $container): array
    {
        $lossy = array();
        foreach ( $container->getElementsByTagName('*') as $element ) {
            $tagName = strtolower($element->tagName);
            if ( 'br' === $tagName || '' !== trim($element->textContent, " \n\r\t\f") ) {
                continue;
            }
            if ( in_array($tagName, self::VOID_TAGS, true) ? $element->hasAttributes() : self::holdsObject($element) ) {
                continue;
            }
            if ( array() !== $lossy && self::contains(end($lossy), $element) ) {
                continue;
            }
            $lossy[] = $element;
        }

        return $lossy;
    }

    private static function contains(DOMElement $ancestor, DOMElement $element): bool
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->isSameNode($ancestor) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether a descendant of `$element` survives as a line break or object. */
    private static function holdsObject(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            $tagName = strtolower($descendant->tagName);
            if ( 'br' === $tagName || ( $descendant->hasAttributes() && in_array($tagName, self::VOID_TAGS, true) ) ) {
                return true;
            }
        }

        return false;
    }
}
