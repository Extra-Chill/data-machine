<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/**
 * Reads the geometry a `background` shorthand sets, and whether it paints.
 *
 * Each layer is `<bg-image> || <bg-position> [ / <bg-size> ]? || …`, and a
 * layer that omits the position or size resets it to its initial value. So
 * `background: url(a.jpg) center / cover no-repeat` sizes the image exactly
 * like `background-size: cover`.
 */
final class CssBackgroundShorthand
{
    private const POSITION = '/^(?:left|right|top|bottom|center|0|[+-]?(?:\d+|\d*\.\d+)(?:[a-z]+|%)|calc\(.*\))$/is';
    private const SIZE = '/^(?:auto|cover|contain|0|[+-]?(?:\d+|\d*\.\d+)(?:[a-z]+|%)|calc\(.*\))$/is';

    /**
     * The `background-position` and `background-size` lists the shorthand
     * sets, one entry per layer. Empty when a layer cannot be read without
     * substitution or does not follow the grammar. A `var()` that cannot be
     * part of a stated position (`var(--paper) url(a.jpg) center bottom / cover`)
     * hides neither list.
     *
     * @return array{background-position?:string, background-size?:string}
     */
    public static function geometry(string $value): array
    {
        $value = trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value));
        if ( '' === $value ) {
            return array();
        }

        $positions = array();
        $sizes = array();
        foreach ( CssValueSplitter::splitTopLevel($value, array( ',' )) as $layer ) {
            $segments = CssValueSplitter::splitTopLevel($layer, array( '/' ));
            if ( 2 < count($segments) ) {
                return array();
            }
            $tokens = CssValueSplitter::splitTopLevelWhitespace($segments[0]);
            $position = self::positionTokens($tokens, isset($segments[1]));
            $size = array();
            if ( isset($segments[1]) ) {
                foreach ( CssValueSplitter::splitTopLevelWhitespace($segments[1]) as $token ) {
                    if ( 2 > count($size) && preg_match(self::SIZE, $token) ) {
                        $size[] = $token;
                        continue;
                    }
                    break;
                }
                // A slash separates a position from a size; neither may be absent.
                if ( null === $position || array() === $position || array() === $size ) {
                    return array();
                }
            }
            if ( null === $position || 4 < count($position) ) {
                return array();
            }
            if ( 1 === preg_match('/\bvar\s*\(/i', $layer) && ! self::variablesStayOutsideGeometry($tokens, $position, $size, $segments[1] ?? '') ) {
                return array();
            }
            $positions[] = array() !== $position ? implode(' ', $position) : '0% 0%';
            $sizes[] = array() !== $size ? implode(' ', $size) : 'auto';
        }

        return array(
            'background-position' => implode(', ', $positions),
            'background-size' => implode(', ', $sizes),
        );
    }

    /**
     * The colour a `background` shorthand sets: `transparent` when its final
     * layer names none, and a lone `var()` or CSS-wide keyword as it stands.
     * Empty when a reference hides which token is the colour.
     */
    public static function color(string $value): string
    {
        $value = trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value));
        $layers = CssValueSplitter::splitTopLevel($value, array( ',' ));
        $tokens = CssValueSplitter::splitTopLevelWhitespace(str_replace('/', ' / ', trim((string) end($layers))));
        if ( 1 === count($layers) && preg_match('/^(?:var\(.*\)|inherit|initial|unset|revert|revert-layer)$/is', $value) && 1 === count(CssValueSplitter::splitTopLevelWhitespace($value)) ) {
            return $value;
        }
        if ( 1 === preg_match('/\bvar\s*\(/i', $value) ) {
            return '';
        }
        foreach ( $tokens as $token ) {
            if ( 'currentcolor' === strtolower($token) || null !== CssColor::parse($token)
                || 1 === preg_match('/^(?:hwb|lab|lch|oklab|oklch|color|color-mix|light-dark)\(/i', $token) ) {
                return $token;
            }
            // A bare word the grammar does not know may be a colour.
            if ( 1 === preg_match('/^[a-z]+$/i', $token) && self::paints($token) ) {
                return '';
            }
        }

        return 'transparent';
    }

    /**
     * Whether a `background`/`background-color` value paints: an image in any
     * layer, or a final-layer color that is not transparent. Position, size,
     * repeat, attachment, box and `none` tokens alone (`background:0 0`, the
     * minified `background:none`) leave the box unpainted. An unrecognized
     * token such as `var(--fill)` or `currentcolor` is assumed to paint.
     */
    public static function paints(string $value): bool
    {
        $value = strtolower(trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value)));
        $layers = CssValueSplitter::splitTopLevel($value, array( ',' ));
        $lastLayer = count($layers) - 1;
        foreach ( $layers as $index => $layer ) {
            foreach ( CssValueSplitter::splitTopLevelWhitespace(str_replace('/', ' ', $layer)) as $token ) {
                if ( '' === $token || 1 === preg_match('/^(?:none|transparent|inherit|initial|unset|revert(?:-layer)?|auto|cover|contain|left|right|top|bottom|center|(?:no-)?repeat(?:-[xy])?|space|round|scroll|fixed|local|(?:border|padding|content)-box|text|[+-]?(?:\d+|\d*\.\d+)(?:[a-z]+|%)?)$/', $token) ) {
                    continue;
                }
                $color = $index === $lastLayer ? CssColor::parse($token) : null;
                if ( null !== $color && 0.0 === $color[3] ) {
                    continue;
                }
                return true;
            }
        }
        return false;
    }

    /**
     * Whether no `var()` of a layer can hold a part of its position or size: the
     * layer states a position, in full or apart from every variable, and no
     * variable where a size could still go on.
     *
     * @param list<string> $tokens   The layer up to its slash.
     * @param list<string> $position The position stated in them.
     * @param list<string> $size     The size stated after the slash.
     */
    private static function variablesStayOutsideGeometry(array $tokens, array $position, array $size, string $afterSlash): bool
    {
        $sizeIsWhole = array() === $size || 2 === count($size) || in_array(strtolower($size[0]), array( 'cover', 'contain' ), true);
        if ( array() === $position || 1 === preg_match('/\bvar\s*\(/i', implode(' ', array_merge($position, $size)))
            || ( ! $sizeIsWhole && 1 === preg_match('/\bvar\s*\(/i', $afterSlash) ) ) {
            return false;
        }
        if ( 2 <= count($position) ) {
            return true;
        }
        $at = (int) array_search($position[0], $tokens, true);
        foreach ( array( $at - 1, $at + 1 ) as $beside ) {
            if ( 1 === preg_match('/^var\s*\(/i', $tokens[ $beside ] ?? '') ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The layer's position tokens. They form one run; when a size follows,
     * the run ends the segment before the slash.
     *
     * @param list<string> $tokens
     * @return list<string>|null
     */
    private static function positionTokens(array $tokens, bool $sized): ?array
    {
        $run = array();
        $ended = false;
        foreach ( $tokens as $token ) {
            if ( preg_match(self::POSITION, $token) ) {
                if ( $ended ) {
                    return null;
                }
                $run[] = $token;
                continue;
            }
            if ( array() !== $run ) {
                $ended = true;
            }
        }

        return $sized && $ended ? null : $run;
    }
}
