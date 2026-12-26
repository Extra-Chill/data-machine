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
 */
final class RichTextRoundTrip
{
    private const VOID_TAGS = array( 'area', 'base', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

    /** Whether the children of `$container`, saved as a rich-text value, survive. */
    public static function keepsContent(DOMElement $container): bool
    {
        foreach ( $container->getElementsByTagName('*') as $element ) {
            $tagName = strtolower($element->tagName);
            if ( 'br' === $tagName || '' !== trim($element->textContent, " \n\r\t\f") ) {
                continue;
            }
            if ( ! $element->hasAttributes() || ! in_array($tagName, self::VOID_TAGS, true) ) {
                return false;
            }
        }

        return true;
    }
}
