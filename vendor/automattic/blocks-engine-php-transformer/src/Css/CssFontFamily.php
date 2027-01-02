<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/** Family names in a CSS `font-family` stack. */
final class CssFontFamily
{
    /**
     * Family names in source order, unquoted and with CSS escapes decoded, so
     * `'a.b'` and `a\.b` are the same name. Commas split the stack only at
     * top level, so `var(--font, Arial)` and quoted names stay whole.
     *
     * @return list<string>
     */
    public static function names(string $stack): array
    {
        $names = array();
        foreach (CssValueSplitter::splitTopLevel($stack, array(',')) as $name) {
            $name = self::name($name);
            if ('' !== trim($name)) $names[] = $name;
        }
        return $names;
    }

    /** The name a single family spelling stands for, as names() reads it. */
    public static function name(string $spelling): string
    {
        $name = trim($spelling);
        $quote = $name[0] ?? '';
        $name = strlen($name) > 1 && ('"' === $quote || "'" === $quote) && str_ends_with($name, $quote)
            ? substr($name, 1, -1)
            : trim($name, "\"'");
        return CssIdent::unescape($name);
    }

    /**
     * Identity of a whole stack: equal for stacks that list the same families
     * in the same order, however each is cased, spaced, quoted or escaped.
     */
    public static function stackKey(string $stack): string
    {
        return strtolower(str_replace(' ', '', implode("\n", self::names($stack))));
    }

    /**
     * Whether CSS accepts the spelling as one family name: a string, or
     * identifiers. Browsers drop a declaration that names `8bit` or `a.b`
     * without quotes.
     */
    public static function isValid(string $spelling): bool
    {
        $escape = '\\\\(?:[0-9a-f]{1,6}\s?|[^0-9a-f\r\n\f])';
        $identifier = '(?:--|-?(?:[a-z_\x80-\xff]|' . $escape . '))(?:[a-z0-9_\x80-\xff-]|' . $escape . ')*';
        return 1 === preg_match('/^(?:"(?:[^"\\\\\r\n\f]|\\\\.)*"|\'(?:[^\'\\\\\r\n\f]|\\\\.)*\'|' . $identifier . '(?:\s+' . $identifier . ')*)$/isD', trim($spelling));
    }
}
