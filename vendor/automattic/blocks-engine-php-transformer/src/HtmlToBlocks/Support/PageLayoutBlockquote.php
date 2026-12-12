<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use DOMElement;

/**
 * A blockquote used only to indent page layout.
 *
 * Hand-written pages often wrap the whole body (layout tables, forms) in a
 * `<blockquote>` for its default indent. Such a blockquote lowers as a
 * generic container, which has no default margins, so its user-agent indent
 * is written out as plain styles before conversion. These are user-agent
 * rules, so an author rule that sets the margin still wins.
 */
final class PageLayoutBlockquote
{
    /** Page structure a quotation does not hold. */
    private const PAGE_LAYOUT_TAGS = array( 'table', 'form' );

    /** User-agent blockquote margins, with the logical longhand for each side. */
    private const MARGINS = array(
        'top' => array( '1em', 'margin-block', 'margin-block-start' ),
        'right' => array( '40px', 'margin-inline', 'margin-inline-end' ),
        'bottom' => array( '1em', 'margin-block', 'margin-block-end' ),
        'left' => array( '40px', 'margin-inline', 'margin-inline-start' ),
    );

    public static function wrapsPageLayout(DOMElement $element): bool
    {
        if ( 'blockquote' !== strtolower($element->tagName) ) {
            return false;
        }
        foreach ( self::PAGE_LAYOUT_TAGS as $tagName ) {
            if ( $element->getElementsByTagName($tagName)->length > 0 ) {
                return true;
            }
        }
        return false;
    }

    /** @param callable(DOMElement, list<string>): bool $authorDeclares Whether an author rule sets any of the properties on the element. */
    public static function normalize(DOMElement $root, callable $authorDeclares): void
    {
        foreach ( $root->getElementsByTagName('blockquote') as $blockquote ) {
            if ( ! self::wrapsPageLayout($blockquote) ) {
                continue;
            }
            $style = trim($blockquote->getAttribute('style'));
            $inline = SourceDeclarations::parse($style);
            $indent = '';
            foreach ( self::MARGINS as $side => [$value, $logicalShorthand, $logical] ) {
                if ( isset($inline['margin']) || isset($inline['margin-' . $side]) || isset($inline[$logicalShorthand])
                    || $authorDeclares($blockquote, array( 'margin', 'margin-' . $side, $logicalShorthand, $logical )) ) {
                    continue;
                }
                $indent .= 'margin-' . $side . ':' . $value . ';';
            }
            if ( '' !== $indent ) {
                $blockquote->setAttribute('style', rtrim($indent . $style, ';'));
            }
        }
    }
}
