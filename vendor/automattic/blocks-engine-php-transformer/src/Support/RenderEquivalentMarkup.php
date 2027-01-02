<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssPropertyName;

/**
 * One spelling for markup that renders identically but serializes differently.
 *
 * The same component captured from two pages can differ only in how it was
 * written down: a server-rendered string versus a browser-reserialized DOM
 * (`style="display:grid" class="x"` versus `class="x" style="display: grid;"`),
 * a zero box length spelled `0px`, `0%` or `calc(0px)`, or a capture diagnostic
 * attribute (`data-blocks-engine-capture-anchor-unresolved`) recording how one page was observed.
 * Anything comparing such components for identity reads them through this
 * canonical form; emitted markup is never rewritten by it.
 */
final class RenderEquivalentMarkup
{
    /** Capture diagnostics that describe how a page was observed, not what it renders. */
    private const DIAGNOSTIC_ATTRIBUTES = array(CaptureEvidence::ANCHOR_UNRESOLVED);

    /**
     * Whether a single CSS value is a zero length or percentage: `0`, `0px`,
     * `0%`, `-0em`, and a `calc()` that wraps only such a zero (`calc(0px)`).
     */
    public static function isZeroLength(string $value): bool
    {
        $value = strtolower(trim($value));
        while ( preg_match('/^calc\(\s*(.*?)\s*\)$/', $value, $inner) ) {
            $value = $inner[1];
        }
        return 1 === preg_match('/^[+-]?0*(?:\.0+)?(?:[a-z]+|%)?$/', $value) && 1 === preg_match('/0/', $value);
    }

    /** One spelling, `0px`, for a zero box length; any other value is returned unchanged. */
    public static function canonicalZeroLength(string $value): string
    {
        return self::isZeroLength($value) ? '0px' : $value;
    }

    /** When comparing resting chrome, ignore sampled entrance evidence and stagger delays. */
    public static function canonical(string $html, bool $ignoreMotion = false): string
    {
        return preg_replace_callback('/<([a-zA-Z][a-zA-Z0-9-]*)(\s[^<>]*?)?(\/?)>/', static function (array $match) use ($ignoreMotion): string {
            $attributes = trim($match[2] ?? '');
            if ('' === $attributes) return $match[0];
            if (!preg_match_all('/([^\s=\/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/', $attributes, $pairs, PREG_SET_ORDER)) return $match[0];
            $parsed = array();
            foreach ($pairs as $pair) {
                $name = strtolower($pair[1]);
                if (in_array($name, self::DIAGNOSTIC_ATTRIBUTES, true) || ($ignoreMotion && CaptureEvidence::VIEWPORT_ENTRANCE === $name)) continue;
                $value = $pair[2] ?? '';
                if ('' === $value && isset($pair[3]) && '' !== $pair[3]) $value = $pair[3];
                if ('' === $value && isset($pair[4]) && '' !== $pair[4]) $value = $pair[4];
                $hasValue = isset($pair[2]) || isset($pair[3]) || isset($pair[4]);
                if ('style' === $name) {
                    $value = self::canonicalStyle($value, $ignoreMotion);
                    if ($ignoreMotion && '' === $value) continue;
                }
                if ('class' === $name) {
                    $classes = preg_split('/\s+/', trim($value)) ?: array();
                    sort($classes, SORT_STRING);
                    $value = implode(' ', $classes);
                }
                $parsed[$name] = $hasValue ? $name . '="' . $value . '"' : $name;
            }
            ksort($parsed, SORT_STRING);
            return '<' . $match[1] . (array() === $parsed ? '' : ' ' . implode(' ', $parsed)) . $match[3] . '>';
        }, $html) ?? $html;
    }

    /**
     * Device-inline evidence (`{"mobile":"…"}`) carries each device's inline
     * declarations as the capturing client serialized them, so one route may
     * read `grid-row` and `grid-column` back as the `grid-area` shorthand.
     * One spelling per device, like the element's own style; anything that is
     * not a device map of declaration strings is returned unchanged.
     *
     * A device's entry replaces the element's whole style attribute, and a
     * device without one keeps it. Given that style, an entry repeating it is
     * left out: it renders what no entry renders. An empty string means no
     * device changes the element.
     */
    public static function canonicalDeviceStyles(string $value, bool $ignoreMotion = false, ?string $ownStyle = null): string
    {
        $styles = json_decode($value, true);
        if (!is_array($styles) || array() === $styles) return $value;
        foreach ($styles as $device => $style) {
            if (!is_string($device) || !is_string($style)) return $value;
            $styles[$device] = self::canonicalStyle($style, $ignoreMotion);
        }
        if (null !== $ownStyle) {
            $ownStyle = self::canonicalStyle($ownStyle, $ignoreMotion);
            $styles = array_filter($styles, static fn (string $style): bool => $style !== $ownStyle);
            if (array() === $styles) return '';
        }
        ksort($styles);
        return (string) json_encode($styles, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Inline declarations as `property:value;…`, optionally ignoring resting-chrome stagger delays. */
    public static function canonicalStyle(string $style, bool $ignoreMotion = false): string
    {
        /** @var array<string,string> $declarations */
        $declarations = array();
        foreach (self::splitDeclarations($style) as $declaration) {
            $colon = strpos($declaration, ':');
            if (false === $colon) continue;
            $property = strtolower(trim(substr($declaration, 0, $colon)));
            $value = trim(substr($declaration, $colon + 1));
            if ($ignoreMotion && in_array($property, array('transition-delay', 'animation-delay'), true)) continue;
            if ('' === $property || '' === $value || CssPropertyName::startsLikeNumber($property)) continue;
            if (preg_match('/^(?:margin|padding)(?:-(?:top|right|bottom|left))?$/', $property)) {
                $value = implode(' ', array_map(static fn (string $token): string => self::canonicalZeroLength($token), self::splitTokens($value)));
            }
            // A browser reserializes `grid-row` and `grid-column` as the
            // `grid-area` shorthand; read both spellings as the longhands.
            if ('grid-area' === $property && 4 === count($lines = array_map('trim', explode('/', $value)))) {
                $declarations['grid-row'] = $lines[0] . ' / ' . $lines[2];
                $declarations['grid-column'] = $lines[1] . ' / ' . $lines[3];
                continue;
            }
            $declarations[$property] = preg_replace('/\s+/', ' ', str_starts_with($property, '--') ? $value : self::serializedNumbers($value));
        }
        foreach ($declarations as $property => $value) {
            if (in_array($property, array('grid-row', 'grid-column'), true)) $declarations[$property] = preg_replace('/\s*\/\s*/', ' / ', $value);
        }
        // Distinct properties that no shorthand in the list overlaps apply in any
        // order; only then is their written order not part of the rendering.
        $names = array_keys($declarations);
        $overlap = false;
        foreach ($names as $name) foreach ($names as $other) if ($name !== $other && str_starts_with($other, $name . '-')) $overlap = true;
        if (!$overlap) ksort($declarations, SORT_STRING);
        return implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($declarations), $declarations));
    }

    /**
     * Numbers as a browser serializes a style it parsed: at most six
     * significant digits. A server writes `padding-bottom:119.5260663507109%`;
     * the same element rendered by the client reads back `119.526%`. Custom
     * properties keep their tokens verbatim, so they are left alone.
     */
    private static function serializedNumbers(string $value): string
    {
        if (str_contains($value, '"') || str_contains($value, "'") || 1 === preg_match('/\burl\(/i', $value)) return $value;
        return preg_replace_callback('/(?<![\w.#-])([+-]?)(\d*\.\d+|\d+\.?\d*)(?![\d.])(?=[a-z%]|[^\w-]|$)/i', static function (array $match): string {
            $digits = strlen(ltrim(str_replace('.', '', $match[2]), '0'));
            if ($digits <= 6 || !str_contains($match[2], '.')) return $match[0];
            $number = (float) $match[2];
            if (0.0 === $number) return $match[0];
            $rounded = round($number, max(0, 5 - (int) floor(log10($number))));
            $text = rtrim(rtrim(sprintf('%.10F', $rounded), '0'), '.');
            return $match[1] . $text;
        }, $value) ?? $value;
    }

    /** @return list<string> */
    private static function splitDeclarations(string $style): array
    {
        return self::splitOutsideParentheses($style, ';');
    }

    /** @return list<string> */
    private static function splitTokens(string $value): array
    {
        return array_values(array_filter(self::splitOutsideParentheses(trim($value), ' '), static fn (string $token): bool => '' !== trim($token)));
    }

    /** @return list<string> */
    private static function splitOutsideParentheses(string $value, string $separator): array
    {
        $parts = array();
        $current = '';
        $depth = 0;
        $length = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $char = $value[$i];
            if ('(' === $char) ++$depth;
            elseif (')' === $char) $depth = max(0, $depth - 1);
            if (0 === $depth && ($char === $separator || (' ' === $separator && ctype_space($char)))) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $parts[] = $current;
        return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => '' !== $part));
    }
}
