<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/**
 * Declaration names: those that cannot be CSS properties, and the standard
 * property a vendor-prefixed name stands for.
 *
 * A declaration name must be an identifier. Some generators write broken
 * declarations such as `0: none`; the name starts like a number, so browsers
 * drop the declaration. PHP also stores a name like `0` or `12` as an int
 * array key, and a map of declarations keyed by name would then give string
 * code an int, which throws a TypeError under strict_types. Parsers that build
 * such maps skip these names, the same way a browser does.
 */
final class CssPropertyName
{
    /**
     * True for names that start like a CSS number (`0`, `12`, `-1`, `+1`,
     * `.5`, `1px`). Every name PHP would store as an int key is one of them.
     */
    public static function startsLikeNumber(string $name): bool
    {
        return 1 === preg_match('/^[+-]?\.?[0-9]/', $name);
    }

    /**
     * True for a declaration only browsers no longer in use read: a
     * name marked with a leading character no property name starts with
     * (`_height`, `*zoom`), or one with their prefix (`-ms-flex`) or that of
     * Konqueror (`-khtml-user-select`). No current
     * browser has a property by such a name, not even as an alias, so each
     * drops the declaration and it says nothing about what renders.
     */
    public static function isIgnoredHack(string $name): bool
    {
        return 1 === preg_match('/^(?:[_*]|-(?:ms|khtml)-)/i', $name);
    }

    /**
     * The name without its vendor prefix (`-webkit-`, `-moz-`, `-ms-`,
     * `-o-`): `-moz-tab-size` gives `tab-size`. A browser that knows the
     * prefixed name treats it as an alias of that property; one that does not
     * drops the declaration. Lowercases the name. Custom properties and
     * unprefixed names are returned as they are.
     */
    public static function unprefixed(string $name): string
    {
        return (string) preg_replace('/^-(?:webkit|moz|ms|o)-/', '', strtolower($name));
    }
}
