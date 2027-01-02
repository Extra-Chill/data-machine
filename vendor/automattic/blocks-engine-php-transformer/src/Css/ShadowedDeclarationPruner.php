<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/**
 * Drops declarations a later declaration of the same property always
 * overrides, in the same style rule or in a later rule that applies wherever
 * the earlier one does.
 *
 * Source stylesheets restate a property inside one block (a framework's
 * default `font-size:48px` before the theme's own value), and preset
 * binding turns the later value into `var(--wp--preset--…)`. The earlier
 * declaration still ships on every route, for every arm the rule was
 * projected onto, yet it never decides a computed value.
 *
 * An earlier declaration only matters when a browser rejects the later one
 * at parse time (the `display:-webkit-box;display:flex` fallback idiom). So
 * an earlier declaration is dropped only when the later one is certain to be
 * accepted wherever the earlier one is, and wins the cascade within the block:
 * - it is a custom property, which accepts any value;
 * - its value references `var()`, which defers validation to computed-value
 *   time (an invalid substitution yields `unset`, never the earlier value);
 * - its value is long-settled grammar ({@see BaselineCssValue});
 * - or its value is the earlier value itself.
 * Importance decides first: a later normal declaration never shadows an
 * earlier `!important` one. Blocks with comments, nested rules, or names
 * that are not plain properties (IE `*zoom` hacks) are left as written.
 *
 * A source that restyles itself (a theme layered over a theme, successive
 * `:root` palettes) restates whole selectors the same way. Selector arms are
 * compared as text, so both rules weigh the same on every element
 * ({@see CssStylesheetTransformer::withoutOverriddenDeclarations()}).
 */
final class ShadowedDeclarationPruner
{
    private const IMPORTANT = '/!\s*important\s*$/i';

    public static function prune(string $css): string
    {
        $transformer = new CssStylesheetTransformer();
        return $transformer->withoutOverriddenDeclarations($transformer->transformStyleRules($css, static fn (string $prelude, string $body): string => $prelude . '{' . self::withoutShadowedDeclarations($body) . '}'));
    }

    /** The declaration block without declarations a later one always overrides. */
    public static function withoutShadowedDeclarations(string $body): string
    {
        if ( ! str_contains($body, ';') || str_contains($body, '{') || str_contains($body, '/*') ) {
            return $body;
        }
        $declarations = CssValueSplitter::splitTopLevel($body, array( ';' ));
        $parsed = array_map(self::parsed(...), $declarations);
        $kept = array();
        $dropped = false;
        foreach ( $declarations as $index => $declaration ) {
            $earlier = $parsed[ $index ];
            if ( null !== $earlier && self::overriddenLater($earlier, $parsed, $index) ) {
                $dropped = true;
                continue;
            }
            $kept[] = $declaration;
        }
        return $dropped ? implode(';', $kept) : $body;
    }

    /**
     * @param array{property: string, value: string, important: bool} $earlier
     * @param array<int, array{property: string, value: string, important: bool}|null> $parsed
     */
    private static function overriddenLater(array $earlier, array $parsed, int $index): bool
    {
        for ( $later = $index + 1, $count = count($parsed); $later < $count; ++$later ) {
            $candidate = $parsed[ $later ];
            if ( null === $candidate || $candidate['property'] !== $earlier['property'] ) {
                continue;
            }
            if ( $earlier['important'] && ! $candidate['important'] ) {
                continue;
            }
            if ( $candidate['value'] === $earlier['value'] || self::alwaysAccepted($candidate) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether no browser that supports the property drops the declaration.
     *
     * @param array{property: string, value: string, important: bool} $declaration
     */
    public static function alwaysAccepted(array $declaration): bool
    {
        return str_starts_with($declaration['property'], '--')
            || 1 === preg_match('/(?<![\w-])var\(/i', (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/s', '""', $declaration['value']))
            || BaselineCssValue::accepts($declaration['property'], $declaration['value']);
    }

    /**
     * One declaration's property, value and importance, or null for text that
     * is not a plain declaration.
     *
     * @return array{property: string, value: string, important: bool}|null
     */
    public static function parsed(string $declaration): ?array
    {
        if ( ! preg_match('/^\s*(--[^\s:]+|-?[a-zA-Z][a-zA-Z0-9-]*)\s*:(.*)$/s', $declaration, $match) ) {
            return null;
        }
        $value = trim($match[2]);
        return array(
            'property'  => str_starts_with($match[1], '--') ? $match[1] : strtolower($match[1]),
            'value'     => trim((string) preg_replace(self::IMPORTANT, '', $value)),
            'important' => 1 === preg_match(self::IMPORTANT, $value),
        );
    }
}
