<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/**
 * The numeric font weights a site's stylesheets and markup can request.
 *
 * Selectors, conditions and the cascade are ignored: every declaration counts,
 * and a custom property may take any value declared for it or its fallback.
 * `bolder` and `lighter` compute to whole hundreds or to the inherited weight,
 * so keywords request nothing between hundreds. `font-variation-settings` is
 * not read: it sets the axis after a face is chosen, whichever face that is.
 */
final class RequestedFontWeights
{
    private const KEYWORDS = array('', 'normal', 'bold', 'bolder', 'lighter', 'inherit', 'initial', 'unset', 'revert', 'revert-layer');
    private const SYSTEM_FONTS = array('caption', 'icon', 'menu', 'message-box', 'small-caption', 'status-bar');
    private const MAX_ALTERNATIVES = 256;

    /**
     * @param list<string> $stylesheets
     * @param list<string> $markups Documents whose style and font-weight attributes request weights.
     * @return list<float>|null Null when some declaration's weight cannot be determined.
     */
    public static function find(array $stylesheets, array $markups): ?array
    {
        $requests = array();
        $definitions = array();
        $animated = false;
        $read = static function (string $css) use (&$requests, &$definitions, &$animated): void {
            foreach (CssValueSplitter::splitTopLevel(CssSyntaxScanner::withoutComments($css), array(';', '{', '}')) as $declaration) {
                if (1 !== preg_match('/^\s*(font|font-weight|(?:-webkit-)?transition(?:-property)?)\s*:(.*)$/is', $declaration, $match)) continue;
                $name = strtolower($match[1]);
                if (!str_starts_with($name, 'font')) $animated = $animated || 1 === preg_match('/(?<![\w-])font(?:-weight)?(?![\w-])/i', $match[2]);
                else $requests[$name][trim($match[2])] = true;
            }
            foreach (CssRuleAnalyzer::customProperties($css) as ['name' => $name, 'value' => $value]) $definitions[$name][$value] = true;
        };
        foreach ($stylesheets as $css) {
            // A face's own font-weight describes the face; it requests nothing.
            $css = preg_replace('/@font-face\s*\{[^{}]*\}/i', '', CssSyntaxScanner::withoutComments($css)) ?? $css;
            $read($css);
            preg_match_all('/@property\s+(--[\w-]+)\s*\{[^{}]*?initial-value\s*:([^;{}]*)/i', $css, $registered, PREG_SET_ORDER);
            foreach ($registered as [, $name, $value]) $definitions[$name][trim($value)] = true;
            if (!str_contains(strtolower($css), 'keyframes')) continue;
            (new CssStylesheetTransformer())->visitKeyframeRules($css, static function (string $name, string $body) use (&$animated): void {
                $animated = $animated || 1 === preg_match('/(?<![\w-])font(?:-weight)?\s*:/i', $body);
            });
        }
        foreach ($markups as $markup) {
            preg_match_all('/\s(style|font-weight)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $markup, $attributes, PREG_SET_ORDER);
            foreach ($attributes as $attribute) {
                $value = html_entity_decode($attribute[4] ?? $attribute[3] ?? $attribute[2], ENT_QUOTES | ENT_HTML5);
                if ('style' === strtolower($attribute[1])) $read($value);
                else $requests['font-weight'][trim($value)] = true;
            }
        }
        // Weights in between are requested while a weight animates.
        if ($animated) return null;
        $weights = array();
        foreach ($requests as $name => $values) foreach (array_keys($values) as $value) {
            $alternatives = self::alternatives((string) $value, $definitions, array());
            if (null === $alternatives) return null;
            foreach ($alternatives as $alternative) {
                $alternative = strtolower(trim(preg_replace('/!\s*important\s*$/i', '', $alternative) ?? $alternative));
                $found = 'font' === $name ? self::shorthandWeights($alternative) : self::weight($alternative);
                if (null === $found) return null;
                array_push($weights, ...$found);
            }
        }
        return array_values(array_unique($weights));
    }

    /** @return list<float>|null */
    private static function weight(string $value): ?array
    {
        if (in_array($value, self::KEYWORDS, true)) return array();
        return is_numeric($value) ? array((float) $value) : null;
    }

    /**
     * The only unitless number a `font` value holds before its `/` is the weight.
     *
     * @return list<float>|null
     */
    private static function shorthandWeights(string $value): ?array
    {
        if (in_array($value, self::KEYWORDS, true) || in_array($value, self::SYSTEM_FONTS, true)) return array();
        $weights = array();
        foreach (CssValueSplitter::splitTopLevelWhitespace($value) as $token) {
            $parts = CssValueSplitter::splitTopLevel($token, array('/'));
            $token = $parts[0] ?? '';
            if (is_numeric($token)) $weights[] = (float) $token;
            // A function is the size when it holds a length or percentage.
            elseif (1 === preg_match('/^[a-z-]+\(/', $token) && 1 !== preg_match('/\d(?:[a-z]|%)/', $token)) return null;
            if (count($parts) > 1 || '' === $token) break;
        }
        return $weights;
    }

    /**
     * Every text `$value` can become once its var() references are replaced.
     * A cyclic definition is invalid and yields no text.
     *
     * @param array<string,array<string,true>> $definitions
     * @param array<string,true> $active
     * @return list<string>|null Null when a reference has no known value or there are too many.
     */
    private static function alternatives(string $value, array $definitions, array $active): ?array
    {
        $start = stripos($value, 'var(');
        if (false === $start) return array($value);
        $close = CssSyntaxScanner::matchingClose($value, $start + 3);
        if (null === $close) return null;
        $arguments = explode(',', substr($value, $start + 4, $close - $start - 4), 2);
        $name = trim($arguments[0]);
        $candidates = array_map('strval', array_keys($definitions[$name] ?? array()));
        if (array() === $candidates && !isset($arguments[1])) return null;
        $replacements = array();
        if (!isset($active[$name])) foreach ($candidates as $candidate) {
            $expanded = self::alternatives($candidate, $definitions, $active + array($name => true));
            if (null === $expanded) return null;
            foreach ($expanded as $text) $replacements[$text] = true;
        }
        if (isset($arguments[1])) {
            $expanded = self::alternatives($arguments[1], $definitions, $active);
            if (null === $expanded) return null;
            foreach ($expanded as $text) $replacements[$text] = true;
        }
        $rest = self::alternatives(substr($value, $close + 1), $definitions, $active);
        if (null === $rest || count($replacements) * count($rest) > self::MAX_ALTERNATIVES) return null;
        $texts = array();
        foreach (array_keys($replacements) as $replacement) foreach ($rest as $suffix) $texts[] = substr($value, 0, $start) . $replacement . $suffix;
        return $texts;
    }
}
