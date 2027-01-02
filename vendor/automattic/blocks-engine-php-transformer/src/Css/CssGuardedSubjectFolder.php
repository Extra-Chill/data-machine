<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/**
 * Spells a guard shared by many subjects once.
 *
 * A repair written per subject (`:root .a:not(G){B}:root .b:not(G){B}`)
 * repeats its whole guard and declaration block for each of them. Subjects
 * of equal specificity that differ only in the head of one compound share
 * the rest as `:root :is(.a,.b):not(G){B}`. `:is()` weighs as much as its
 * heaviest argument, so each element keeps the matched rules, weights and
 * values it had.
 *
 * Only heads built from ids and classes join a list: every browser parses
 * them, so the forgiving list never hides a selector that used to be
 * invalid. The guard stays outside the list, byte for byte.
 */
final class CssGuardedSubjectFolder
{
    private const HEAD = '/^(?:[.#](?:[a-zA-Z_][a-zA-Z0-9_-]*|-[a-zA-Z_][a-zA-Z0-9_-]*|--[a-zA-Z0-9_-]+))+$/D';

    /** The arms of one selector list, folded; the list unchanged when nothing shrinks. */
    public static function selectorList(string $prelude): string
    {
        if ( ! str_contains($prelude, ',') || ! str_contains($prelude, ':') || str_contains($prelude, '/*') ) {
            return $prelude;
        }
        $arms = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms || count($arms) < 2 ) {
            return $prelude;
        }
        $groups = $output = array();
        foreach ( $arms as $index => $arm ) {
            $arm = trim($arm);
            $output[ $index ] = $arm;
            $parts = self::parts($arm);
            if ( null !== $parts ) {
                $groups[ $parts['key'] ][ $index ] = $parts;
            }
        }
        foreach ( $groups as $group ) {
            if ( count($group) < 2 ) {
                continue;
            }
            $first = array_key_first($group);
            $folded = self::joined($group);
            if ( strlen($folded) >= array_sum(array_map(static fn (int $index): int => strlen($output[ $index ]) + 1, array_keys($group))) - 1 ) {
                continue;
            }
            $output = array_diff_key($output, $group) + array( $first => $folded );
        }
        ksort($output);
        $result = implode(',', $output);

        return strlen($result) < strlen($prelude) ? $result : $prelude;
    }

    /**
     * What an arm shares with its siblings, and the head it does not. The
     * head leads the last compound that also carries a guard. Null when no
     * compound has both.
     *
     * @return array{key: string, prefix: string, heads: list<string>, rest: string}|null
     */
    public static function parts(string $arm): ?array
    {
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if ( ! $tokens['supported'] ) {
            return null;
        }
        foreach ( array_reverse($tokens['compound_spans'], true) as $position => $span ) {
            $compound = $tokens['compounds'][ $position ];
            if ( str_starts_with($compound, ':is(') ) {
                $close = CssSyntaxScanner::matchingClose($compound, 3);
                $length = null === $close ? 0 : $close + 1;
            } else {
                $length = strcspn($compound, ':[\\');
            }
            // Without a guard the list compactor already shares the compound.
            if ( 0 === $length || $length === strlen($compound) ) {
                continue;
            }
            $heads = self::heads(substr($compound, 0, $length));
            if ( null === $heads ) {
                continue;
            }
            $weight = max(array_map(static fn (string $head): array => array( substr_count($head, '#'), substr_count($head, '.') ), $heads));
            $prefix = substr($arm, 0, $span['start']);
            $rest = substr($compound, $length) . substr($arm, $span['end']);

            return array(
                'key' => $prefix . "\0" . $rest . "\0" . implode(':', $weight),
                'prefix' => $prefix,
                'heads' => $heads,
                'rest' => $rest,
            );
        }

        return null;
    }

    /** @param non-empty-array<array{prefix: string, heads: list<string>, rest: string}> $group */
    public static function joined(array $group): string
    {
        $first = $group[ array_key_first($group) ];
        $heads = array_values(array_unique(array_merge(...array_column($group, 'heads'))));

        return $first['prefix'] . ( 1 === count($heads) ? $heads[0] : ':is(' . implode(',', $heads) . ')' ) . $first['rest'];
    }

    /** @return list<string>|null The id and class compounds a head lists, or null for any other head. */
    private static function heads(string $head): ?array
    {
        $head = trim($head);
        if ( 1 === preg_match(self::HEAD, $head) ) {
            return array( $head );
        }
        if ( ! str_starts_with($head, ':is(') || strlen($head) - 1 !== CssSyntaxScanner::matchingClose($head, 3) ) {
            return null;
        }
        $heads = array();
        foreach ( CssStylesheetTransformer::splitSelectorList(substr($head, 4, -1)) ?? array( '' ) as $alternative ) {
            $nested = self::heads($alternative);
            if ( null === $nested ) {
                return null;
            }
            array_push($heads, ...$nested);
        }

        return $heads;
    }
}
