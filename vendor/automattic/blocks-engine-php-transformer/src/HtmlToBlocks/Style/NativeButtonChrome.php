<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;

/**
 * The browser's own button chrome on a source `<button>`.
 *
 * A `<button>` whose author never states its background, border, corners or
 * appearance paints the user-agent control: a `buttonface` fill and the
 * platform's native frame. Lowered to core/button, the same element would
 * take the theme's button fill and pill radius instead, and any author radius
 * (even the square `0px` default) switches the browser off its native frame.
 * Callers revert those families to the user-agent stylesheet rather than
 * restating a computed value, so the editor keeps ownership through inline
 * block styles.
 */
final class NativeButtonChrome
{
    /** Families whose author declaration replaces the user-agent chrome. */
    private const CHROME_PROPERTY = '/^(?:all|-webkit-appearance|appearance|background(?:-.+)?|border(?!-collapse$|-spacing$)(?:-.+)?)$/';

    public static function userAgentPainted(DOMElement $element, StyleResolver $resolver): bool
    {
        if ( 'button' !== strtolower($element->tagName) ) {
            return false;
        }
        foreach ( array_keys($resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, null)) as $property ) {
            if ( 1 === preg_match(self::CHROME_PROPERTY, (string) $property) ) {
                return false;
            }
        }

        return true;
    }

    /** Whether the author states the button's foreground; otherwise it is the user-agent `buttontext`. */
    public static function ownsColor(DOMElement $element, StyleResolver $resolver): bool
    {
        return array() !== $resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'color' ));
    }
}
