<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/**
 * One header can be see-through on most routes and dark on one, painted by
 * rules that read each page's own body classes. The shared template part holds
 * one copy, so a group colour stated on it would override those rules on every
 * other route. Such a colour stays in the stylesheet.
 */
final class RouteVaryingPaint
{
    private const GROUP = '/<!-- wp:group( \{.*?\})? -->(\s*)(<[a-z][^>]*>)/s';

    /**
     * Remove the group colours that differ between route copies of one shell.
     *
     * @param list<string> $copies Route-compiled copies of the same source shell.
     */
    public static function without(string $markup, array $copies): string
    {
        $colors = self::colors($markup);
        $varying = array();
        foreach ($copies as $copy) {
            $others = $copy === $markup ? $colors : self::colors($copy);
            // Copies with other blocks have no counterpart to compare.
            if (count($others) !== count($colors)) continue;
            foreach ($colors as $position => $own) {
                foreach ($own as $kind => $value) {
                    if ('' !== $value && $value !== $others[$position][$kind]) $varying[$position][$kind] = true;
                }
            }
        }
        if (array() === $varying) return $markup;
        $position = -1;
        return preg_replace_callback(self::GROUP, static function (array $match) use ($varying, &$position): string {
            $kinds = $varying[++$position] ?? array();
            $attrs = array() === $kinds ? null : json_decode(trim($match[1]), true);
            if (!is_array($attrs)) return $match[0];
            $tag = $match[3];
            foreach (array_keys($kinds) as $kind) {
                [$preset, $property, $class] = self::names($kind);
                $dropped = array($class);
                if (isset($attrs[$preset])) $dropped[] = 'has-' . $attrs[$preset] . '-' . $property;
                unset($attrs[$preset], $attrs['style']['color'][$kind]);
                $tag = preg_replace('/(?<=[\s"])(?:' . implode('|', array_map('preg_quote', $dropped)) . ')(?:\s+|(?="))/', '', $tag) ?? $tag;
                $tag = preg_replace('/(\sstyle="(?:[^"]*;)?)' . $property . ':[^;"]*;?/', '$1', $tag) ?? $tag;
            }
            if (array() === ($attrs['style']['color'] ?? null)) unset($attrs['style']['color']);
            if (array() === ($attrs['style'] ?? null)) unset($attrs['style']);
            $tag = str_replace(array(' style=""', ';">'), array('', '">'), $tag);
            return '<!-- wp:group' . (array() === $attrs ? '' : ' ' . BlockAttributes::encode($attrs)) . ' -->' . $match[2] . $tag;
        }, $markup) ?? $markup;
    }

    /** @return list<array{background:string,text:string}> Stated colours of each group, in document order. */
    private static function colors(string $markup): array
    {
        preg_match_all(self::GROUP, $markup, $groups);
        return array_map(static function (string $json): array {
            $attrs = json_decode(trim($json), true);
            $colors = array();
            foreach (array('background', 'text') as $kind) {
                $colors[$kind] = (string) ($attrs[self::names($kind)[0]] ?? $attrs['style']['color'][$kind] ?? '');
            }
            return $colors;
        }, $groups[1]);
    }

    /** @return array{string,string,string} Preset attribute, CSS property and marker class. */
    private static function names(string $kind): array
    {
        return 'text' === $kind ? array('textColor', 'color', 'has-text-color') : array('backgroundColor', 'background-color', 'has-background');
    }
}
