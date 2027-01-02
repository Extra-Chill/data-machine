<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/**
 * The specificity of one complex selector, read from its text (Selectors 4
 * §17). Unlike {@see CssSelectorMatcher::specificityCounts()} it needs no
 * selector the matcher can also match, so states, pseudo-elements and
 * selector-list arguments all have a weight. Null when a part is not read.
 */
final class CssSpecificity
{
    private const IDENTIFIER = '(?:[a-zA-Z0-9_-]|[^\x00-\x7F]|\\\\[0-9a-fA-F]{1,6}\s?|\\\\[^0-9a-fA-F\n])+';

    /** Single-colon spellings of pseudo-elements. */
    private const LEGACY_ELEMENTS = array('before', 'after', 'first-line', 'first-letter');

    /** @return array{0: int, 1: int, 2: int}|null Ids, classes and types. */
    public static function of(string $selector): ?array
    {
        $weight = array(0, 0, 0);
        for ($i = 0, $length = strlen($selector); $i < $length;) {
            $char = $selector[$i];
            if (false !== strpos(" \t\n\r\f>+~*", $char)) {
                ++$i;
                continue;
            }
            if ('[' === $char) {
                $close = CssSyntaxScanner::matchingClose($selector, $i);
                if (null === $close) return null;
                ++$weight[1];
                $i = $close + 1;
                continue;
            }
            if (!preg_match('/\G(::?|[.#])?(' . self::IDENTIFIER . ')/', $selector, $match, 0, $i)) return null;
            $i += strlen($match[0]);
            if ('#' === $match[1]) { ++$weight[0]; continue; }
            if ('.' === $match[1]) { ++$weight[1]; continue; }
            if ('' === $match[1]) { ++$weight[2]; continue; }
            $name = strtolower($match[2]);
            $functional = '(' === ($selector[$i] ?? '');
            if ('::' === $match[1] || in_array($name, self::LEGACY_ELEMENTS, true)) {
                if ($functional) return null;
                ++$weight[2];
                continue;
            }
            if (!$functional) { ++$weight[1]; continue; }
            $close = CssSyntaxScanner::matchingClose($selector, $i);
            if (null === $close) return null;
            $argument = substr($selector, $i + 1, $close - $i - 1);
            $i = $close + 1;
            if ('where' === $name) continue;
            if (in_array($name, array('is', 'not', 'has'), true)) {
                $largest = self::largest($argument);
                if (null === $largest) return null;
                foreach ($largest as $kind => $count) $weight[$kind] += $count;
                continue;
            }
            // `:nth-child(… of S)` also weighs S; `:host()` is not read.
            if (preg_match('/\sof\s/i', $argument) || str_starts_with($name, 'host')) return null;
            ++$weight[1];
        }
        return $weight;
    }

    /** @return array{0: int, 1: int, 2: int}|null The heaviest selector of a list. */
    private static function largest(string $list): ?array
    {
        $largest = array(0, 0, 0);
        foreach (CssValueSplitter::splitTopLevel($list, array(',')) as $arm) {
            $weight = self::of($arm);
            if (null === $weight) return null;
            $largest = max($largest, $weight);
        }
        return $largest;
    }
}
