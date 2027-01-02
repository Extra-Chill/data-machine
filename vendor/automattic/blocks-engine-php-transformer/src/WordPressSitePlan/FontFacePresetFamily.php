<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssFontFamily;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/**
 * Spells the `fontFamily` of a theme.json preset that has `fontFace` entries.
 *
 * WordPress names those faces after the preset's own stack: it takes the text
 * before the first comma, strips the quotes at its ends, and quotes it again
 * only when it contains a space and no quote. `'a.b'` is printed as `a.b`,
 * which is not a CSS name, so the browser drops the rule. An escaped
 * identifier without a literal comma or quote passes through unchanged. @internal
 */
final class FontFacePresetFamily
{
    /**
     * The stack with its first family spelled so the printed @font-face names
     * it; the stack as given when it already does. Null when the first family
     * is not valid CSS, so the source sets no text in it.
     */
    public static function stack(string $stack): ?string
    {
        $families = CssValueSplitter::splitTopLevel($stack, array(','));
        $family = $families[0] ?? '';
        if (!CssFontFamily::isValid($family)) return null;
        $name = CssFontFamily::name($family);
        if ('' === $name) return null;
        $printed = self::printed($stack);
        if (CssFontFamily::isValid($printed) && CssFontFamily::name($printed) === $name) return $stack;
        $families[0] = self::identifier($name);
        return implode(', ', $families);
    }

    /** The family WP_Font_Face_Resolver and WP_Font_Face print for a preset's stack. */
    private static function printed(string $stack): string
    {
        $family = trim(explode(',', $stack)[0], "\"'");
        return str_contains($family, ' ') && !str_contains($family, '"') && !str_contains($family, "'") ? '"' . $family . '"' : $family;
    }

    /** The name as an identifier with no comma, quote or whitespace in it. */
    private static function identifier(string $name): string
    {
        return (string) preg_replace_callback(
            '/^-?[0-9]|^-$|[^A-Za-z0-9_\x80-\xff-]/',
            static function (array $match): string {
                $character = substr($match[0], -1);
                // Six digits need no space to end the escape.
                $escape = 1 === preg_match('/[0-9\s,"\'\x00-\x1f\x7f]/', $character) ? sprintf('\\%06x', ord($character)) : '\\' . $character;
                return substr($match[0], 0, -1) . $escape;
            },
            $name
        );
    }
}
