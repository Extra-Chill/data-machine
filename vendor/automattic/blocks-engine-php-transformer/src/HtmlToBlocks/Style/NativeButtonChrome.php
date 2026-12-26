<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;

/**
 * The browser's own button chrome on a source `<button>`.
 *
 * A `<button>` paints the user-agent control for each chrome family its
 * author never states: a `buttonface` fill, the user-agent border and square
 * corners. Lowered to core/button, the same element would take the theme's
 * button fill and pill radius instead, and any author radius (even the square
 * `0px` default) switches the browser off its native frame. Callers revert
 * those families to the user-agent stylesheet rather than restating a
 * computed value, so the editor keeps ownership through inline block styles.
 */
final class NativeButtonChrome
{
    /** Declarations that replace every family of the user-agent chrome. */
    private const ALL_CHROME_PROPERTY = '/^(?:all|-webkit-appearance|appearance)$/';

    /** Declarations that replace one family of the user-agent chrome. */
    private const FAMILY_PROPERTY = array(
        'background' => '/^background(?:-.+)?$/',
        'border'     => '/^border(?!-collapse$|-spacing$|(?:-[a-z]+)*-radius$)(?:-.+)?$/',
        'radius'     => '/^border(?:-[a-z]+)*-radius$/',
    );

    /** Whether the button paints every family of the user-agent chrome. */
    public static function userAgentPainted(DOMElement $element, StyleResolver $resolver): bool
    {
        return count(self::FAMILY_PROPERTY) === count(self::userAgentFamilies($element, $resolver));
    }

    /** Whether the button shows the user-agent `buttonface` fill. */
    public static function userAgentBackground(DOMElement $element, StyleResolver $resolver): bool
    {
        return in_array('background', self::userAgentFamilies($element, $resolver), true);
    }

    /**
     * The chrome families (`background`, `border`, `radius`) a `<button>`
     * leaves to the user-agent stylesheet, at any viewport.
     *
     * @return list<string>
     */
    public static function userAgentFamilies(DOMElement $element, StyleResolver $resolver): array
    {
        if ( 'button' !== strtolower($element->tagName) ) {
            return array();
        }
        $families = self::FAMILY_PROPERTY;
        foreach ( array_keys($resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, null)) as $property ) {
            if ( 1 === preg_match(self::ALL_CHROME_PROPERTY, (string) $property) ) {
                return array();
            }
            foreach ( $families as $family => $pattern ) {
                if ( 1 === preg_match($pattern, (string) $property) ) {
                    unset($families[$family]);
                }
            }
        }

        return array_keys($families);
    }

    /** Whether the author states the button's foreground; otherwise it is the user-agent `buttontext`. */
    public static function ownsColor(DOMElement $element, StyleResolver $resolver): bool
    {
        return array() !== $resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'color' ));
    }
}
