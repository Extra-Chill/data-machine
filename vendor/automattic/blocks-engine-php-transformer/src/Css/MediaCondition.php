<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/** Intersection of media query lists, without changing query-level negation. */
final class MediaCondition
{
    /** A width in CSS pixels no browser viewport is narrower than. */
    private const NARROWEST_VIEWPORT = 100.0;

    /**
     * Whether any alternative of a media query list can match a screen. A
     * list that names only `print` or `speech` never renders on screen at
     * any width, so it states nothing about the page's viewport boxes.
     */
    public static function targetsScreen(string $condition): bool
    {
        foreach (CssValueSplitter::splitTopLevel($condition, array(',')) as $alternative) {
            $alternative = strtolower(trim($alternative));
            $negated = str_starts_with($alternative, 'not ');
            $type = (string) preg_replace('/^(?:not|only)\s+/', '', $alternative);
            $type = strtok($type, " \t\n(") ?: '';
            if ($negated || ! in_array($type, array('print', 'speech'), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether every `@media` prelude among nested at-rule preludes can match a screen.
     *
     * @param array<int, string> $conditions
     */
    public static function allTargetScreen(array $conditions): bool
    {
        foreach ($conditions as $condition) {
            if (preg_match('/^@media\s*(.*)$/is', trim((string) $condition), $media) && ! self::targetsScreen($media[1])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Null means the intersection needs nested @media rules. In particular,
     * appending to `not screen and (...)` would negate the NEW condition too.
     * Media types cannot be parenthesized as MQ4 conditions, so nesting is the
     * simplest lossless alternative rather than inventing a single query.
     */
    public static function combine(string $left, string $right): ?string
    {
        $left = trim($left);
        $right = trim($right);
        if ('' === $left || 'all' === strtolower($left)) return $right;
        if ('' === $right || 'all' === strtolower($right)) return $left;
        if (strlen($left) + strlen($right) > 16384) return null;
        $leftQueries = CssValueSplitter::splitTopLevel($left, array(','));
        $rightQueries = CssValueSplitter::splitTopLevel($right, array(','));
        // Keeping separate wrappers is lossless when flattening is too costly.
        if (count($leftQueries) * count($rightQueries) > 64) return null;
        $result = array();
        foreach ($leftQueries as $a) {
            foreach ($rightQueries as $b) {
                if ($a === $b) {
                    $result[] = $a;
                    continue;
                }
                if (preg_match('/^not\s+[a-z]/i', $a) || preg_match('/^not\s+[a-z]/i', $b)) return null;
                preg_match('/^(?:only\s+)?([a-z][a-z0-9-]*)(?:\s+and\s+(.+))?$/is', $a, $typeA);
                preg_match('/^(?:only\s+)?([a-z][a-z0-9-]*)(?:\s+and\s+(.+))?$/is', $b, $typeB);
                $types = array();
                $conditions = array();
                $only = false;
                foreach (array(array($a, $typeA), array($b, $typeB)) as [$query, $type]) {
                    if (array() !== $type) {
                        if ('all' !== strtolower($type[1])) $types[] = strtolower($type[1]);
                        $only = $only || str_starts_with(strtolower($query), 'only ');
                        if (isset($type[2])) $conditions[] = $type[2];
                    } else {
                        // Parenthesizing also preserves MQ4 `or` and condition-level `not`.
                        $conditions[] = '(' === $query[0] && !preg_match('/\)\s+(?:or|and)\s+/i', $query) ? $query : '(' . $query . ')';
                    }
                }
                $types = array_values(array_unique($types));
                if (count($types) > 1) continue; // Distinct media types cannot both match.
                $prefix = $types[0] ?? ($only ? 'all' : '');
                if ($only && '' !== $prefix) $prefix = 'only ' . $prefix;
                $result[] = implode(' and ', array_merge('' !== $prefix ? array($prefix) : array(), $conditions)) ?: 'all';
            }
        }
        return implode(', ', array_unique($result)) ?: 'not all';
    }

    /**
     * Removes `@media` blocks that can never apply under the media the whole
     * stylesheet is delivered with. A capture that serves one copy of a page
     * stylesheet per viewport (`media="(min-width:1024px)"` and
     * `media="(max-width:1023px)"`) leaves each copy carrying the other
     * viewport's `@media (max-width:1023px)` / `@media (min-width:1024px)`
     * blocks: dead bytes in every published stylesheet. Only a provable
     * disjunction is removed (see disjoint()); anything else stays.
     */
    public static function withoutUnreachableBlocks(string $css, string $delivery): string
    {
        $delivery = trim($delivery);
        if ('' === $delivery || 'all' === strtolower($delivery)) return $css;
        return self::withoutMedia($css, static fn(string $condition): ?string => self::disjoint($delivery, $condition) ? 'block' : null);
    }

    /**
     * Unwraps `@media` blocks whose only condition is a minimum width every
     * viewport meets. Mobile-first sources write their base styles in one
     * (`@media (min-width:1px)`), where they would read as a breakpoint's
     * variation instead of the resting style. The rules keep their place in
     * the cascade, because a media query adds no specificity.
     */
    public static function withoutAlwaysMetConditions(string $css): string
    {
        return self::withoutMedia($css, static fn(string $condition): ?string => 1 === preg_match('/^(?:(?:only\s+)?all\s+and\s+)?\(\s*min-width\s*:\s*(\d+(?:\.\d+)?|\.\d+)px\s*\)$/i', trim($condition), $width)
            && self::NARROWEST_VIEWPORT >= (float) $width[1] ? 'wrapper' : null);
    }

    /**
     * Removes each `@media` rule's whole `block`, or only its `wrapper`, as
     * the callback answers for its condition; null keeps the rule.
     *
     * @param callable(string):?string $removes
     */
    private static function withoutMedia(string $css, callable $removes): string
    {
        if (false === stripos($css, '@media')) return $css;
        $tree = new CssRuleTree($css);
        if (!$tree->wellFormed) return $css;
        $removals = array();
        $walk = static function (int $scope) use (&$walk, &$removals, $tree, $css, $removes): void {
            foreach ($tree->rules($scope) as $rule) {
                if ('{' !== ($css[$rule['boundary']] ?? '')) continue;
                $prelude = substr($css, $rule['start'], $rule['boundary'] - $rule['start']);
                $plain = trim(CssSyntaxScanner::withoutComments($prelude));
                $removed = preg_match('/^@media\s*(.+)$/is', $plain, $match) ? $removes($match[1]) : null;
                if (null !== $removed) {
                    // Keep comments (licenses) that precede the rule.
                    $at = strripos($prelude, '@');
                    $start = false === $at ? $rule['start'] : $rule['start'] + $at;
                    if ('block' === $removed) {
                        $removals[$start] = $rule['end'] + 1;
                        continue;
                    }
                    $removals[$start] = $rule['boundary'] + 1;
                    $removals[$rule['end']] = $rule['end'] + 1;
                }
                if (preg_match('/^@(?:media|supports|layer)\b/i', $plain)) $walk($rule['boundary']);
            }
        };
        $walk(-1);
        krsort($removals);
        foreach ($removals as $start => $end) $css = substr_replace($css, '', $start, $end - $start);
        return $css;
    }

    /**
     * True only when no viewport can satisfy both media query lists: every
     * pair of their queries names different media types or width ranges that
     * do not meet. A query this cannot read (negation, `or`, non-px widths)
     * is assumed to match, so the answer is never a false positive.
     */
    public static function disjoint(string $left, string $right): bool
    {
        foreach (CssValueSplitter::splitTopLevel($left, array(',')) as $a) {
            $a = self::query($a);
            if (null === $a) return false;
            foreach (CssValueSplitter::splitTopLevel($right, array(',')) as $b) {
                $b = self::query($b);
                if (null === $b) return false;
                $types = null !== $a['type'] && null !== $b['type'] && $a['type'] !== $b['type'];
                if (!$types && max($a['min'], $b['min']) <= min($a['max'], $b['max'])) return false;
            }
        }
        return true;
    }

    /**
     * True only when every viewport that satisfies `$narrow` satisfies `$wide`
     * too: each query of the first lies within the media type and width range
     * of one query of the second. The wide queries must state nothing but a
     * type and pixel widths, so the answer is never a false positive.
     */
    public static function implies(string $narrow, string $wide): bool
    {
        $ranges = array();
        foreach (CssValueSplitter::splitTopLevel($wide, array(',')) as $query) {
            $range = self::query($query);
            if (null !== $range && $range['exact']) $ranges[] = $range;
        }
        foreach (CssValueSplitter::splitTopLevel($narrow, array(',')) as $query) {
            $query = self::query($query);
            if (null === $query) return false;
            $within = false;
            foreach ($ranges as $range) {
                $within = $within || ((null === $range['type'] || $range['type'] === $query['type']) && $range['min'] <= $query['min'] && $range['max'] >= $query['max']);
            }
            if (!$within) return false;
        }
        return true;
    }

    /** Whether one condition is `(min-width:Npx)` and the other the `(max-width)` just below it. */
    public static function splitEveryWidth(string $left, string $right): bool
    {
        $edges = array();
        foreach (array($left, $right) as $condition) {
            if (!preg_match('/^(?:(?:only\s+)?(?:all|screen)\s+and\s+)?\(\s*(min|max)-width\s*:\s*(\d+(?:\.\d+)?|\.\d+)px\s*\)$/i', trim($condition), $edge)) return false;
            $edges[strtolower($edge[1])] = (float) $edge[2];
        }
        return 2 === count($edges) && $edges['min'] >= $edges['max'] && $edges['min'] - $edges['max'] <= 1.0;
    }

    /** @return array{type:?string,min:float,max:float,exact:bool}|null `exact` when type and widths say all of the query. */
    private static function query(string $query): ?array
    {
        $query = strtolower(trim($query));
        if ('' === $query || preg_match('/(?<![\w-])(?:not|or)(?![\w-])/', $query)) return null;
        $query = (string) preg_replace('/^only\s+/', '', $query);
        $parsed = array('type' => null, 'min' => 0.0, 'max' => INF, 'exact' => true);
        foreach (CssValueSplitter::splitTopLevelWhitespace($query) as $index => $part) {
            $part = trim($part);
            if ('' === $part || 'and' === $part) continue;
            if ('(' !== $part[0]) {
                if (0 !== $index || !preg_match('/^[a-z][a-z0-9-]*$/', $part)) return null;
                if ('all' !== $part) $parsed['type'] = $part;
                continue;
            }
            // Any other feature only narrows the query; it never widens it.
            if (!preg_match('/^\(\s*(min-|max-)?width\s*:\s*(\d+(?:\.\d+)?|\.\d+)(px)?\s*\)$/', $part, $feature) || ('' === ($feature[3] ?? '') && 0.0 !== (float) $feature[2])) {
                $parsed['exact'] = false;
                continue;
            }
            $value = (float) $feature[2];
            if ('max-' !== $feature[1]) $parsed['min'] = max($parsed['min'], $value);
            if ('min-' !== $feature[1]) $parsed['max'] = min($parsed['max'], $value);
        }
        return $parsed;
    }

    /** @param array<int,string> $conditions */
    public static function wrap(string $css, array $conditions): string
    {
        foreach (array_reverse($conditions) as $condition) {
            if ('' !== trim($condition) && 'all' !== strtolower(trim($condition))) $css = '@media ' . $condition . '{' . $css . '}';
        }
        return $css;
    }
}
