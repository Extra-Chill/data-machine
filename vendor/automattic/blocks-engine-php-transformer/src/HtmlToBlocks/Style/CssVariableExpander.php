<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;

use function array_key_exists;
use function is_string;
use function strlen;

/** Bounded substitution shared by element-scoped custom-property resolvers. */
final class CssVariableExpander
{
    private const MAX_EXPANSION_DEPTH = 128;
    private const MAX_EXPANDED_BYTES = 4096;

    /**
     * A defined variable replaces its whole reference without evaluating the
     * fallback. Otherwise expand the fallback, including nested functions. A
     * variable defined by a missing one (`--a:var(--missing)`) is as undefined
     * as that one, so its reference takes the fallback too. Missing, cyclic,
     * oversized or malformed values remain invalid (null).
     * A reference `$keep` accepts stays as written: it is a live runtime value,
     * not a cycle, and must not invalidate the rest of the value.
     *
     * @param callable(string): ?string $resolve
     * @param (callable(string): bool)|null $keep
     * @param array<string, true> $active References on the current dependency path.
     */
    public static function expand(string $value, callable $resolve, int $depth = 0, ?callable $keep = null, array $active = array()): ?string
    {
        if ( ! str_contains($value, 'var(') && $depth <= self::MAX_EXPANSION_DEPTH ) {
            return strlen($value) > self::MAX_EXPANDED_BYTES ? null : trim($value);
        }
        $steps = 4096;
        $memo = array();
        $expanded = self::expandValue($value, $resolve, $depth, $keep, $active, $steps, $memo);
        return false === $expanded ? null : $expanded;
    }

    /**
     * @param callable(string): ?string $resolve
     * @param (callable(string): bool)|null $keep
     * @return string|false|null False when a reference is undefined; null when the value cannot be expanded.
     */
    private static function expandValue(string $value, callable $resolve, int $depth, ?callable $keep, array $active, int &$steps, array &$memo): string|false|null
    {
        if ( $depth > self::MAX_EXPANSION_DEPTH || strlen($value) > self::MAX_EXPANDED_BYTES ) {
            return null;
        }
        $result = '';
        $offset = 0;
        while ( false !== ($start = strpos($value, 'var(', $offset)) ) {
            if ( --$steps < 0 ) {
                return null;
            }
            // Most references name a variable and nothing else.
            $close = $start + 4 + strcspn($value, "()\"'\\/[]", $start + 4);
            if ( ')' !== ( $value[$close] ?? '' ) ) {
                $close = CssSyntaxScanner::matchingClose($value, $start + 3);
            }
            if ( null === $close ) {
                return null;
            }
            $arguments = substr($value, $start + 4, $close - $start - 4);
            $comma = self::topLevelComma($arguments);
            $name = trim(null === $comma ? $arguments : substr($arguments, 0, $comma));
            if ( 1 !== preg_match('/^--[A-Za-z0-9_-]+$/D', $name) ) {
                return null;
            }
            if ( null !== $keep && $keep($name) ) {
                $result .= substr($value, $offset, $close + 1 - $offset);
                $offset = $close + 1;
                continue;
            }
            if ( isset($active[$name]) ) {
                return null;
            }
            // Memoize by depth as well: a hit must not bypass the path limit.
            if ( array_key_exists($name, $memo[$depth] ?? array()) ) {
                $replacement = $memo[$depth][$name];
            } else {
                $resolved = $resolve($name);
                $replacement = null === $resolved ? false : self::expandValue($resolved, $resolve, $depth + 1, $keep, $active + array($name => true), $steps, $memo);
                $memo[$depth][$name] = $replacement;
            }
            if ( false === $replacement && null !== $comma ) {
                $replacement = self::expandValue(trim(substr($arguments, $comma + 1)), $resolve, $depth + 1, $keep, $active, $steps, $memo);
            }
            if ( ! is_string($replacement) ) {
                return $replacement;
            }
            $result .= substr($value, $offset, $start - $offset) . $replacement;
            if ( strlen($result) > self::MAX_EXPANDED_BYTES ) {
                return null;
            }
            $offset = $close + 1;
        }
        $result .= substr($value, $offset);

        return strlen($result) > self::MAX_EXPANDED_BYTES ? null : trim($result);
    }

    private static function topLevelComma(string $arguments): ?int
    {
        $depth = 0;
        for ( $index = strcspn($arguments, '(),'), $length = strlen($arguments); $index < $length; $index += 1 + strcspn($arguments, '(),', $index + 1) ) {
            $character = $arguments[$index];
            if ( '(' === $character ) {
                ++$depth;
            } elseif ( ')' === $character ) {
                --$depth;
            } elseif ( ',' === $character && 0 === $depth ) {
                return $index;
            }
        }
        return null;
    }
}
