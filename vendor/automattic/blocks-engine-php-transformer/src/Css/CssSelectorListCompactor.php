<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use function array_key_exists;
use function count;
use function in_array;
use function strlen;

/** Lossless, rule-local selector factoring at the projection serialization boundary. */
final class CssSelectorListCompactor
{
    private const PSEUDO_ELEMENT = '/::|:(?:before|after|first-line|first-letter)\\b/i';

    /** @var array<string, string> Bounded, document-independent serialization cache. */
    private static array $stylesheets = array();
    private static int $cachedBytes = 0;

    /**
     * @param bool $markerLists Also merge arms that differ only by one
     *     page-local marker class in a `:where()` into `:where(.m1,.m2,…)`.
     *     Used for the site-wide sheet, where routes contribute marker arms.
     */
    public static function stylesheet(string $css, bool $markerLists = false): string
    {
        $key = hash('xxh128', $css) . ($markerLists ? ':m' : '');
        if ( isset(self::$stylesheets[ $key ]) ) {
            return self::$stylesheets[ $key ];
        }
        $result = self::compactStylesheet($css, $markerLists);
        if ( count(self::$stylesheets) >= 128 || self::$cachedBytes + strlen($result) > 2097152 ) {
            self::$stylesheets = array();
            self::$cachedBytes = 0;
        }
        if ( strlen($result) <= 2097152 ) {
            self::$stylesheets[ $key ] = $result;
            self::$cachedBytes += strlen($result);
        }
        return $result;
    }

    private static function compactStylesheet(string $css, bool $markerLists = false): string
    {
        if ( ! str_contains($css, ',') || preg_match('/@namespace\b/i', $css) ) {
            return $css;
        }
        return (new CssStylesheetTransformer())->transform($css, static fn(string $prelude): string => self::compact($markerLists ? self::mergeMarkerLists($prelude) : $prelude));
    }

    /**
     * Final delivery spelling of the arms that reach a button's link through
     * an engine carrier (`.m1.t>:where(.wp-block-button__link):not(…)`).
     * Folding repeated declaration blocks puts one such arm per carrier in a
     * rule. Those that differ in one compound of equal specificity share an
     * `:is()` list, and alternatives that differ only in their leading class
     * spell their common tail once, `:is(.m1.t,.m2.t)` as `:is(.m1,.m2).t`.
     * Matched elements and specificity are unchanged, and every other arm
     * stays as it is. Run it only after every pass that reads or prunes
     * individual arms: expand() and factoredArms() do not split shared tails.
     */
    public static function factorButtonLinkCarriersInStylesheet(string $css): string
    {
        if ( ! str_contains($css, '.wp-block-button__link') || preg_match('/@namespace\b/i', $css) ) {
            return $css;
        }
        return (new CssStylesheetTransformer())->transform($css, static function (string $prelude): string {
            if ( ! str_contains($prelude, ',') || ! str_contains($prelude, '.wp-block-button__link') || str_contains($prelude, '/*') ) {
                return $prelude;
            }
            $others = $links = array();
            foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm ) {
                if ( str_contains($arm, '.blocks-engine-') && str_contains($arm, '.wp-block-button__link') ) {
                    $links[] = trim($arm);
                } else {
                    $others[] = trim($arm);
                }
            }
            $arms = CssStylesheetTransformer::splitSelectorList(self::compact(implode(',', $links)));
            if ( count($links) < 2 || null === $arms ) {
                return $prelude;
            }
            $factored = implode(',', array_merge($others, array_map(self::withSharedTails(...), $arms)));
            return strlen($factored) < strlen($prelude) ? $factored : $prelude;
        });
    }

    /** A support rule folded from several carriers, with their shared text written once. */
    public static function nativeParts(string $prelude): string
    {
        return self::compact(self::mergeWhereLists($prelude, true));
    }

    /**
     * Final spelling of a list pairing every carrier with every native part:
     * `:is(.a.m1,.a.m2,.b.m1,.b.m2)` as `:is(.a,.b):is(.m1,.m2)`, and
     * `:is(.a.m1,.a.m2)` as `.a:is(.m1,.m2)`. Matched elements and
     * specificity are unchanged.
     */
    public static function factorClassPairs(string $css): string
    {
        $class = '\.-?[a-zA-Z_][a-zA-Z0-9_-]*';

        return (string) preg_replace_callback(
            '/:is\((' . $class . $class . '(?:,' . $class . $class . ')+)\)/',
            static function (array $list): string {
                $first = $second = $pairs = array();
                foreach ( explode(',', $list[1]) as $pair ) {
                    [, $left, $right] = explode('.', $pair);
                    $first[ '.' . $left ] = $second[ '.' . $right ] = $pairs[ $pair ] = true;
                }
                // Every listed pair is in the product, so equal counts prove
                // that the product adds none.
                if ( count($pairs) !== count($first) * count($second) ) {
                    return $list[0];
                }
                $spell = static fn (array $classes): string => 1 === count($classes) ? (string) key($classes) : ':is(' . implode(',', array_keys($classes)) . ')';

                return $spell($first) . $spell($second);
            },
            $css
        );
    }

    /** One arm with the shared tails of its compound-leading `:is()` lists spelled once. */
    private static function withSharedTails(string $arm): string
    {
        if ( ! str_contains($arm, ':is(') ) {
            return $arm;
        }
        // An unsupported selector has no compounds.
        $tokens = CssSelectorTokenizer::tokenize($arm);
        // Rewrite from the end, so earlier spans keep their offsets.
        foreach ( array_reverse($tokens['compound_spans'], true) as $position => $span ) {
            $compound = $tokens['compounds'][ $position ];
            $close = str_starts_with($compound, ':is(') ? CssSyntaxScanner::matchingClose($compound, 3) : null;
            $alternatives = null === $close ? null : CssStylesheetTransformer::splitSelectorList(substr($compound, 4, $close - 4));
            if ( null === $alternatives ) {
                continue;
            }
            $heads = array();
            foreach ( $alternatives as $index => $alternative ) {
                $alternative = trim($alternative);
                // Only the strict grammar leaves the forgiving list: any
                // other tail could invalidate the whole rule outside it.
                if ( preg_match('/^(\.[a-zA-Z0-9_-]+)([.#:].+)$/D', $alternative, $match) && null !== self::plainCompoundWeight($alternative) ) {
                    $heads[ $match[2] ][] = $match[1];
                } else {
                    $heads[ "\0" . $index ] = array($alternative);
                }
            }
            $output = array();
            foreach ( $heads as $tail => $classes ) {
                $tail = "\0" === $tail[0] ? '' : $tail;
                $list = implode(',', array_map(static fn(string $class): string => $class . $tail, $classes));
                $shared = ':is(' . implode(',', $classes) . ')' . $tail;
                $output[] = count($classes) > 1 && strlen($shared) < strlen($list) ? $shared : $list;
            }
            // A list left with one shared tail needs no list around it.
            $list = 1 === count($heads) && str_starts_with($output[0], ':is(') ? $output[0] : ':is(' . implode(',', $output) . ')';
            $arm = substr_replace($arm, $list . substr($compound, $close + 1), $span['start'], $span['end'] - $span['start']);
        }
        return $arm;
    }

    /**
     * Merge arms identical but for the page-local marker inside one
     * top-level `:where(marker)`: `X:where(.m1)Y,X:where(.m2)Y` becomes
     * `X:where(.m1,.m2)Y`. A marker is a plain class, or a RichText carrier
     * (`mark[style*=…]`, `mark[style$=…]`, `span[data-…-marker=…]`) whose
     * lists never mix with class lists. `:where()` weighs nothing and matches
     * when any argument does, so the list is equivalent, also when Y ends in
     * a pseudo-element: `X:where(.m1,.m2)::before` generates exactly the
     * boxes `X:where(.m1)::before,X:where(.m2)::before` do. expand() splits
     * such lists back into arms.
     */
    public static function mergeMarkerLists(string $prelude): string
    {
        return self::mergeWhereLists($prelude, false);
    }

    /**
     * Route pruning can leave arms differing only in a projected role or
     * carrier guard, e.g. `.x:where(.richtext.subject),.x:where(.group.subject)`.
     * Spell their common selector once. Unlike page markers, these lists need
     * not be expanded again: this runs only on the final delivery copy.
     */
    public static function mergeClassWhereListsInStylesheet(string $css): string
    {
        if ( ! str_contains($css, ':where(') || ! str_contains($css, ',') ) {
            return $css;
        }
        return (new CssStylesheetTransformer())->transformStyleRules($css, static fn(string $prelude, string $body): string => self::mergeWhereLists($prelude, true) . '{' . $body . '}');
    }

    private static function mergeWhereLists(string $prelude, bool $anyClass): string
    {
        if ( ! str_contains($prelude, ',') || ! ($anyClass ? str_contains($prelude, ':where(') : preg_match(self::PAGE_MARKER, $prelude)) ) {
            return $prelude;
        }
        $arms = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms || count($arms) < 2 ) {
            return $prelude;
        }
        $groups = array();
        $order = array();
        foreach ( $arms as $index => $arm ) {
            $arm = trim($arm);
            $key = "\1" . $index;
            $markers = array();
            $list = self::whereList($arm, $anyClass);
            if ( null !== $list ) {
                [$kind, $prefix, $markers, $suffix] = $list;
                $key = $kind . "\0" . $prefix . "\0" . $suffix;
            }
            if ( ! isset($groups[ $key ]) ) {
                $order[] = $key;
                $groups[ $key ] = array('arm' => $arm, 'markers' => array());
            }
            foreach ( $markers as $marker ) {
                $groups[ $key ]['markers'][ $marker ] = true;
            }
        }
        if ( count($order) === count($arms) ) {
            return $prelude;
        }
        $output = array();
        foreach ( $order as $key ) {
            $group = $groups[ $key ];
            if ( array() === $group['markers'] ) {
                $output[] = $group['arm'];
                continue;
            }
            [, $prefix, $suffix] = explode("\0", $key, 3);
            $output[] = $prefix . ':where(' . implode(',', array_keys($group['markers'])) . ')' . $suffix;
        }
        return implode(',', $output);
    }

    /** One RichText carrier selector of a page-local marker. */
    public const RICHTEXT_CARRIER = '(?:mark\[style\*="--blocks-engine-richtext-marker:blocks-engine-richtext-[a-f0-9]{12}-[0-9]+;"\]|mark\[style\$="--blocks-engine-richtext-marker:blocks-engine-richtext-[a-f0-9]{12}-[0-9]+"\]|(?:span)?\[data-blocks-engine-richtext-marker="blocks-engine-richtext-[a-f0-9]{12}-[0-9]+"\])';

    /**
     * The first eligible top-level `:where()` of an arm, as [kind, prefix,
     * alternatives, suffix]. Read class lists with strings blanked so that
     * neither a parenthesis nor a class inside a quoted attribute value
     * counts as selector structure. RichText carrier lists stay separate
     * from class lists.
     *
     * @return array{0:string,1:string,2:list<string>,3:string}|null
     */
    private static function whereList(string $arm, bool $anyClass): ?array
    {
        if ( str_contains($arm, '/*') || str_contains($arm, '\\') ) {
            return null;
        }
        $kind = 'c';
        $pattern = $anyClass ? self::CLASS_WHERE : self::MARKER_WHERE;
        $structure = $arm;
        if ( false !== strpbrk($arm, '"\'') ) {
            if ( false === strpbrk((string) preg_replace('/' . self::RICHTEXT_CARRIER . '/', '', $arm), '"\'') ) {
                $kind = 'r';
                $pattern = '/:where\(((?:' . self::RICHTEXT_CARRIER . ',)*' . self::RICHTEXT_CARRIER . ')\)/';
            } else {
                $structure = self::withBlankStrings($arm);
                if ( null === $structure ) {
                    return null;
                }
            }
        }
        if ( ! preg_match_all($pattern, $structure, $matches, PREG_OFFSET_CAPTURE) ) {
            return null;
        }
        foreach ( $matches[0] as $index => [$text, $offset] ) {
            $before = substr($structure, 0, $offset);
            if ( substr_count($before, '(') !== substr_count($before, ')') || ($anyClass && preg_match(self::PSEUDO_ELEMENT, $before)) ) {
                continue;
            }
            return array($kind, substr($arm, 0, $offset), explode(',', $matches[1][ $index ][0]), substr($arm, $offset + strlen($text)));
        }
        return null;
    }

    /**
     * The selector with every quoted string's contents replaced by `_`, byte
     * for byte, so offsets into it are offsets into the selector. Null for
     * an escape, a comment or an unterminated string.
     */
    private static function withBlankStrings(string $selector): ?string
    {
        if ( str_contains($selector, '\\') || str_contains($selector, '/*') ) {
            return null;
        }
        $blank = $selector;
        $quote = '';
        $length = strlen($selector);
        for ( $offset = 0; $offset < $length; ++$offset ) {
            $run = strcspn($selector, '' === $quote ? '"\'' : $quote, $offset);
            if ( '' !== $quote && $run > 0 ) {
                $blank = substr_replace($blank, str_repeat('_', $run), $offset, $run);
            }
            $offset += $run;
            $quote = '' === $quote ? ( $selector[ $offset ] ?? '' ) : ( $offset < $length ? '' : $quote );
        }
        return '' === $quote ? $blank : null;
    }

    /** A `:where()` listing only compounds of plain classes. */
    private const CLASS_WHERE = '/:where\(((?:\.(?:-?[a-zA-Z_]|--)[a-zA-Z0-9_-]*)+(?:,(?:\.(?:-?[a-zA-Z_]|--)[a-zA-Z0-9_-]*)+)*)\)/';

    /** A `:where()` whose arguments are page-local marker classes only. */
    private const MARKER_WHERE = '/:where\(((?:\.blocks-engine-[a-z-]+-[a-f0-9]{12}-[0-9]+,)*\.blocks-engine-[a-z-]+-[a-f0-9]{12}-[0-9]+)\)/';

    /**
     * Inverse of compact() for page-local marker lists: expand every whole
     * compound `:is(m1,m2,…)` whose alternatives share one specificity in the
     * strict grammar, and at least one names a page-local block marker, back
     * into one arm per alternative. Equal specificity and strict alternatives
     * make the arm list cascade-equivalent to the packed form, so two pages'
     * projections of one source rule align arm by arm before reconciliation.
     */
    public static function expand(string $prelude): string
    {
        if ( ! preg_match(self::PAGE_MARKER, $prelude) ) {
            return $prelude;
        }
        $arms = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms ) {
            return $prelude;
        }
        $output = array();
        $changed = false;
        while ( array() !== $arms ) {
            $arm = trim((string) array_shift($arms));
            $expanded = self::expandArm($arm);
            if ( null === $expanded ) {
                $output[] = $arm;
                continue;
            }
            $changed = true;
            array_unshift($arms, ...$expanded);
        }
        return $changed ? implode(',', $output) : $prelude;
    }

    /** Page-local block marker class (`blocks-engine-<kind>-<hash>-<n>`). */
    public const PAGE_MARKER = '/(?<![a-zA-Z0-9_-])blocks-engine-[a-z-]+-[a-f0-9]{12}-[0-9]+(?![a-zA-Z0-9_-])/';

    /** @return list<string>|null */
    private static function expandArm(string $arm): ?array
    {
        // Richtext carriers use style attributes rather than marker classes.
        $identity = 'blocks-engine-richtext-[a-f0-9]{12}-[0-9]+';
        $richtext = '(?:mark\\[style\\*="--blocks-engine-richtext-marker:' . $identity . ';"\\]|mark\\[style\\$="--blocks-engine-richtext-marker:' . $identity . '"\\]|(?:span)?\\[data-blocks-engine-richtext-marker="' . $identity . '"\\])';
        if ( ! str_contains($arm, '\\') && preg_match_all('/:where\\(((?:' . $richtext . ',)+' . $richtext . ')\\)/', $arm, $lists, PREG_OFFSET_CAPTURE) ) {
            foreach ( $lists[0] as $index => [$text, $offset] ) {
                $before = substr($arm, 0, $offset);
                if ( substr_count($before, '(') !== substr_count($before, ')') ) continue;
                $suffix = substr($arm, $offset + strlen($text));
                return array_map(static fn(string $marker): string => $before . ':where(' . $marker . ')' . $suffix, explode(',', $lists[1][$index][0]));
            }
        }
        $structure = false === strpbrk($arm, '"\'') ? $arm : self::withBlankStrings($arm);
        if ( null !== $structure && ! str_contains($arm, '\\') && preg_match_all(self::MARKER_WHERE, $structure, $matches, PREG_OFFSET_CAPTURE) ) {
            foreach ( $matches[0] as $index => [$text, $offset] ) {
                $before = substr($structure, 0, $offset);
                if ( ! str_contains($matches[1][ $index ][0], ',') || substr_count($before, '(') !== substr_count($before, ')') ) {
                    continue;
                }
                $before = substr($arm, 0, $offset);
                $suffix = substr($arm, $offset + strlen($text));
                return array_map(static fn(string $marker): string => $before . ':where(' . $marker . ')' . $suffix, explode(',', $matches[1][ $index ][0]));
            }
        }
        if ( ! str_contains($arm, ':is(') ) {
            return null;
        }
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if ( ! $tokens['supported'] ) {
            return null;
        }
        foreach ( $tokens['compound_spans'] as $position => $span ) {
            $compound = $tokens['compounds'][ $position ];
            if ( ! str_starts_with($compound, ':is(') || ! str_ends_with($compound, ')') || ! preg_match(self::PAGE_MARKER, $compound) ) {
                continue;
            }
            $alternatives = CssStylesheetTransformer::splitSelectorList(substr($compound, 4, -1));
            if ( null === $alternatives || count($alternatives) < 2 ) {
                continue;
            }
            $weights = array();
            foreach ( $alternatives as $alternative ) {
                $weights[ (string) self::plainCompoundWeight(trim($alternative)) ] = true;
            }
            if ( 1 !== count($weights) || isset($weights['']) ) {
                continue;
            }
            $prefix = substr($arm, 0, $span['start']);
            $suffix = substr($arm, $span['end']);
            return array_map(static fn(string $alternative): string => $prefix . trim($alternative) . $suffix, $alternatives);
        }
        return null;
    }

    /**
     * Merge arms identical but for `:nth-child(k)` at one position, for every
     * k from 1 to b, into one `:nth-child(-n+b)` arm. An element matches the
     * merged arm exactly when it matches one of them, with the same
     * specificity, so the list stays equivalent whatever the sibling count.
     */
    public static function mergeNthChildRuns(string $prelude): string
    {
        if ( ! str_contains($prelude, ':nth-child(') || ! str_contains($prelude, ',') ) {
            return $prelude;
        }
        $arms = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms || count($arms) < 2 ) {
            return $prelude;
        }
        $arms = array_map('trim', $arms);
        $changed = false;
        do {
            $runs = array();
            foreach ( $arms as $index => $arm ) {
                if ( str_contains($arm, '/*') || false !== strpbrk($arm, '\\"\'') || ! preg_match_all('/:nth-child\((\d+)\)/', $arm, $matches, PREG_OFFSET_CAPTURE) ) {
                    continue;
                }
                foreach ( $matches[0] as $position => [$text, $offset] ) {
                    $key = substr($arm, 0, $offset) . "\0" . substr($arm, $offset + strlen($text));
                    $runs[ $key ][ (int) $matches[1][ $position ][0] ] ??= $index;
                }
            }
            $merged = false;
            foreach ( $runs as $key => $members ) {
                $last = 0;
                while ( isset($members[ $last + 1 ]) ) {
                    ++$last;
                }
                if ( $last < 2 ) {
                    continue;
                }
                [$before, $after] = explode("\0", $key, 2);
                $first = PHP_INT_MAX;
                foreach ( range(1, $last) as $k ) {
                    $first = min($first, $members[ $k ]);
                    unset($arms[ $members[ $k ] ]);
                }
                // The merged arm takes the place of the run's earliest member.
                $arms[ $first ] = $before . ':nth-child(-n+' . $last . ')' . $after;
                ksort($arms);
                $merged = $changed = true;
                break;
            }
        } while ( $merged );
        return $changed ? implode(',', $arms) : $prelude;
    }

    /**
     * The stylesheet with every style rule prelude passed through
     * withoutRedundantSelectorWhitespace(). Declaration blocks, at-rule
     * preludes and comments are kept byte for byte.
     */
    public static function withoutRedundantSelectorWhitespaceInStylesheet(string $css): string
    {
        if ( ! preg_match('/\s[,>+~]|[,>+~]\s/', $css) ) {
            return $css;
        }
        return (new CssStylesheetTransformer())->transformStyleRules($css, static fn(string $prelude, string $body): string => self::withoutRedundantSelectorWhitespace($prelude) . '{' . $body . '}');
    }

    /**
     * The selector list without top-level whitespace that separates no
     * tokens: none beside a `,`, `>`, `+` or `~` combinator or at either
     * end, and every other run collapsed to one space (a descendant
     * combinator). Strings, comments, escapes (including an escape's
     * terminating space), attribute brackets and functional pseudo-class
     * arguments are kept byte for byte, so `[class~="a b"]`, `.a\ b` and
     * `:has(> img)` are unchanged. Every arm matches the same elements with
     * the same specificity. A malformed selector is returned unchanged.
     */
    public static function withoutRedundantSelectorWhitespace(string $prelude): string
    {
        $state     = CssSyntaxScanner::state();
        $output    = '';
        $length    = strlen($prelude);
        $pending   = false;
        $delimiter = ',';
        for ( $offset = 0; $offset < $length; ) {
            $character = $prelude[ $offset ];
            $inert = $state['comment'] || $state['url'] || '' !== $state['quote'] || 0 < $state['brackets'] || 0 < $state['parens'];
            if ( ! $inert && CssSyntaxScanner::isCssWhitespace($character) ) {
                $pending = true;
                ++$offset;
                continue;
            }
            if ( $pending && ! in_array($delimiter, array( ',', '>', '+', '~' ), true) && ! in_array($character, array( ',', '>', '+', '~' ), true) ) {
                $output .= ' ';
            }
            $pending = false;
            $end = CssSyntaxScanner::inertEnd($prelude, $offset, $state, $inert ? '' : " \t\r\n\f,>+~");
            if ( $end > $offset ) {
                $output .= substr($prelude, $offset, $end - $offset);
                $delimiter = '';
                $offset = $end;
                continue;
            }
            $next = CssSyntaxScanner::consume($prelude, $offset, $state);
            if ( null === $next ) {
                return $prelude;
            }
            $delimiter = ! $inert && $next === $offset + 1 && '' === $state['quote'] && ! $state['comment'] && in_array($character, array( ',', '>', '+', '~' ), true) ? $character : '';
            $output .= substr($prelude, $offset, $next - $offset);
            $offset = $next;
        }
        return CssSyntaxScanner::isComplete($state) && ! $state['comment'] && '' === $state['quote'] ? $output : $prelude;
    }

    /**
     * The stylesheet with every selector arm dropped that another arm of the
     * same rule already covers. See withoutSubsumedArms().
     */
    public static function withoutSubsumedArmsInStylesheet(string $css): string
    {
        if ( ! str_contains($css, ',') || ! str_contains($css, ':') ) {
            return $css;
        }
        return (new CssStylesheetTransformer())->transformStyleRules($css, static fn(string $prelude, string $body): string => self::withoutSubsumedArms($prelude) . '{' . $body . '}');
    }

    /**
     * Drop each arm that matches a subset of another arm of the same list
     * with the same specificity. Projection restates a source arm with
     * zero-specificity restrictions (`.btn:not(:where(.role))`,
     * `:where(.marker)` beside `*`), and folding repeated declaration blocks
     * puts the restatement in one list with the original. Removing every
     * top-level `:where(…)` and `:not(:where(…))` from such an arm, or
     * removing just one of them, only widens what it matches and leaves its
     * specificity unchanged. When a relaxed arm is itself in the list, it
     * matches every element the restricted arm matches at the same weight,
     * so the rule applies exactly as before. Validity is unchanged
     * too, since `:where()` is forgiving. Arms with comments, escapes,
     * namespaces or nesting are left alone.
     */
    public static function withoutSubsumedArms(string $prelude): string
    {
        if ( ! str_contains($prelude, ',') || ! str_contains($prelude, ':where(') ) {
            return $prelude;
        }
        $arms = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms || count($arms) < 2 ) {
            return $prelude;
        }
        $present = array();
        foreach ( $arms as $arm ) {
            $canonical = self::canonicalArm(trim($arm));
            if ( null !== $canonical ) {
                $present[ $canonical ] = true;
            }
        }
        $kept = array();
        foreach ( $arms as $arm ) {
            foreach ( array_slice(self::coveringForms($arm), 1) as $broader ) {
                if ( isset($present[ $broader ]) ) {
                    continue 2;
                }
            }
            $kept[] = $arm;
        }
        if ( count($kept) === count($arms) || array() === $kept ) {
            return $prelude;
        }
        // Comments ahead of the first arm (licenses) stay ahead of the rule.
        if ( $kept[0] !== $arms[0] && preg_match('#^(?:\s*/\*.*?\*/)+\s*#s', $arms[0], $leading) ) {
            $kept[0] = $leading[0] . ltrim($kept[0]);
        }
        return implode(',', $kept);
    }

    /**
     * The canonical spellings of the arms that match at least every element
     * $arm matches with the same specificity: $arm itself, then $arm without
     * all or one of its top-level zero-weight restrictions. Route variants
     * often still share a guard: `.x:where(:root *)` covers
     * `.x:not(:where(.role)):where(:root *)` without covering the root.
     * Empty when the arm cannot be read safely.
     *
     * @return list<string>
     */
    public static function coveringForms(string $arm): array
    {
        $arm = trim($arm);
        return CssRuleTreeCache::memo('covering-forms', $arm, static fn (): array => self::readCoveringForms($arm));
    }

    /** @return list<string> */
    private static function readCoveringForms(string $arm): array
    {
        $canonical = self::canonicalArm($arm);
        if ( null === $canonical ) {
            return array();
        }
        if ( false === stripos($arm, ':where(') ) {
            return array($canonical);
        }
        $guards = array();
        $relaxed = self::relaxedArm($arm, $guards);
        if ( null === $relaxed || array() === $guards ) {
            return array($canonical);
        }
        $forms = array($canonical, self::canonicalArm($relaxed) ?? $canonical);
        // Bounded linear work in the arm length, rather than enumerating
        // all subsets of restrictions.
        if ( count($guards) > 1 && count($guards) <= 8 ) {
            $ends = " \t\n\r\f>+~";
            foreach ( $guards as [$start, $length] ) {
                $before = 0 === $start ? '' : $arm[ $start - 1 ];
                $after = $arm[ $start + $length ] ?? '';
                $atEnd = '' === $after || str_contains($ends, $after);
                $wholeCompound = ('' === $before || str_contains($ends, $before)) && $atEnd;
                $form = self::canonicalArm(substr_replace($arm, $wholeCompound ? '*' : '', $start, $length));
                if ( null !== $form ) {
                    $forms[] = $form;
                }
            }
        }
        return array_values(array_unique($forms));
    }

    /**
     * The arm without top-level zero-weight guards, and their byte spans.
     *
     * @param list<array{int, int}> $guards
     */
    private static function relaxedArm(string $arm, array &$guards): ?string
    {
        if ( '' === $arm || str_contains($arm, '/*') || false !== strpbrk($arm, '\\|&') ) {
            return null;
        }
        $out = '';
        $pseudoElement = false;
        for ( $i = 0, $length = strlen($arm); $i < $length; ++$i ) {
            $char = $arm[ $i ];
            if ( '[' === $char || '(' === $char ) {
                $close = CssSyntaxScanner::matchingClose($arm, $i);
                if ( null === $close ) {
                    return null;
                }
                $out .= substr($arm, $i, $close - $i + 1);
                $i = $close;
                continue;
            }
            // Nothing after a pseudo-element is relaxed: a `:where()` there
            // could be what makes a browser reject the whole list.
            if ( ':' === $char && ( ':' === ($arm[ $i + 1 ] ?? '') || preg_match('/\G:(?:before|after|first-line|first-letter)\b/i', $arm, $match, 0, $i) ) ) {
                $pseudoElement = true;
            }
            if ( ':' === $char && ! $pseudoElement ) {
                $piece = null;
                if ( 0 === substr_compare($arm, ':where(', $i, 7, true) ) {
                    $close = CssSyntaxScanner::matchingClose($arm, $i + 6);
                    $piece = null === $close ? null : $close;
                } elseif ( 0 === substr_compare($arm, ':not(:where(', $i, 12, true) ) {
                    $inner = CssSyntaxScanner::matchingClose($arm, $i + 11);
                    $close = null === $inner ? null : CssSyntaxScanner::matchingClose($arm, $i + 4);
                    $piece = null !== $close && $close === $inner + 1 ? $close : null;
                }
                if ( null !== $piece ) {
                    // Do not join tokens across a guard in malformed syntax,
                    // for example `.foo:where(.bar)baz` becoming `.foobaz`.
                    if ( isset($arm[ $piece + 1 ]) && ! str_contains(".#:[ \t\n\r\f>+~", $arm[ $piece + 1 ]) ) {
                        return null;
                    }
                    // A compound left without a simple selector is `*`.
                    if ( '' === $out || false !== strpos(" \t\n\r\f>+~", substr($out, -1)) ) {
                        $out .= '*';
                    }
                    $guards[] = array($i, $piece - $i + 1);
                    $i = $piece;
                    continue;
                }
            }
            $run = 1 + strcspn($arm, '[(:', $i + 1);
            $out .= substr($arm, $i, $run);
            $i += $run - 1;
        }
        return $out;
    }

    /**
     * The arm with normalized combinator whitespace and without a `*` that
     * other simple selectors in its compound make implicit, or null when it
     * cannot be read safely.
     */
    private static function canonicalArm(string $arm): ?string
    {
        if ( '' === $arm || str_contains($arm, '/*') || false !== strpbrk($arm, '\\|&') ) {
            return null;
        }
        $out = '';
        $combinator = null;
        for ( $i = 0, $length = strlen($arm); $i < $length; ++$i ) {
            $char = $arm[ $i ];
            if ( false !== strpos(" \t\n\r\f", $char) ) {
                $combinator ??= ' ';
                continue;
            }
            if ( false !== strpos('>+~', $char) ) {
                $combinator = $char;
                continue;
            }
            if ( null !== $combinator ) {
                $out .= $combinator;
                $combinator = null;
            }
            if ( '[' === $char || '(' === $char ) {
                $close = CssSyntaxScanner::matchingClose($arm, $i);
                if ( null === $close ) {
                    return null;
                }
                $out .= substr($arm, $i, $close - $i + 1);
                $i = $close;
                continue;
            }
            if ( '*' === $char && isset($arm[ $i + 1 ]) && false !== strpos('.#:[', $arm[ $i + 1 ]) ) {
                continue;
            }
            $run = 1 + strcspn($arm, " \t\n\r\f>+~[(*", $i + 1);
            $out .= substr($arm, $i, $run);
            $i += $run - 1;
        }
        return null === $combinator ? $out : null;
    }

    /**
     * The arms compact() factored into one `:is()` compound, split back out:
     * `X :is(.a,.b) Y` becomes `X .a Y` and `X .b Y`. Only a list of plain
     * compounds with one weight is split, the lists compact() writes, so
     * every arm keeps the specificity it had inside the list. A condition
     * appended to the list compound later (`:is(.a,.b):where(:root.r)`)
     * follows each arm. A selector without such a list is its own only arm.
     *
     * @return list<string>
     */
    public static function factoredArms(string $selector, int $limit = 64): array
    {
        $selector = trim($selector);
        if ( ! str_contains($selector, ':is(') ) {
            return array($selector);
        }
        $tokens = CssSelectorTokenizer::tokenize($selector);
        if ( ! $tokens['supported'] ) {
            return array($selector);
        }
        foreach ( $tokens['compound_spans'] as $position => $span ) {
            $compound = $tokens['compounds'][ $position ];
            if ( ! str_starts_with($compound, ':is(') ) {
                continue;
            }
            $close = CssSyntaxScanner::matchingClose($compound, 3);
            if ( null === $close ) {
                continue;
            }
            $alternatives = CssStylesheetTransformer::splitSelectorList(substr($compound, 4, $close - 4));
            if ( null === $alternatives || count($alternatives) < 2 ) {
                continue;
            }
            $weights = array();
            foreach ( $alternatives as $alternative ) {
                $weights[ (string) self::plainCompoundWeight(trim($alternative)) ] = true;
            }
            if ( 1 !== count($weights) || isset($weights['']) ) {
                continue;
            }
            $prefix = substr($selector, 0, $span['start']);
            $suffix = substr($compound, $close + 1) . substr($selector, $span['end']);
            $arms = array();
            foreach ( $alternatives as $alternative ) {
                foreach ( self::factoredArms($prefix . trim($alternative) . $suffix, $limit) as $arm ) {
                    $arms[] = $arm;
                    if ( count($arms) > $limit ) {
                        return array($selector);
                    }
                }
            }
            return $arms;
        }
        return array($selector);
    }

    public static function compact(string $prelude): string
    {
        if ( ! str_contains($prelude, ',') ) {
            return $prelude;
        }
        if ( isset(self::$compacted[ $prelude ]) ) {
            return self::$compacted[ $prelude ];
        }
        $result = self::compactUncached($prelude);
        if ( count(self::$compacted) >= 4096 || self::$compactedBytes + strlen($prelude) + strlen($result) > 8388608 ) {
            self::$compacted = array();
            self::$compactedBytes = 0;
        }
        self::$compacted[ $prelude ] = $result;
        self::$compactedBytes += strlen($prelude) + strlen($result);
        return $result;
    }

    /** Final spelling, after consumers that inspect individual selector arms. */
    public static function factorDeliveredStylesheet(string $css): string
    {
        if ( ! str_contains($css, ',') || preg_match('/@namespace\b/i', $css) ) {
            return $css;
        }
        return (new CssStylesheetTransformer())->transform($css, static function (string $prelude): string {
            if ( ! str_contains($prelude, ',') || str_contains($prelude, '/*') ) {
                return $prelude;
            }
            return CssRuleTreeCache::memo('delivered-selector-factoring', $prelude, static function () use ($prelude): array {
                $factored = self::compactUncached(self::mergeMarkerLists($prelude), true);
                $arms = CssStylesheetTransformer::splitSelectorList($factored);
                if ( null !== $arms ) {
                    $factored = implode(',', array_map(self::withSharedTails(...), $arms));
                }
                return array( strlen($factored) < strlen($prelude) ? $factored : $prelude );
            })[0];
        });
    }

    private static function compactUncached(string $prelude, bool $delivery = false): string
    {
        // Projection may already have wrapped per-node alternatives in :is().
        // Normalize those lists too: identical projected markers otherwise grow
        // with every occurrence of a repeated component on the page.
        $prelude = self::compactNestedLists($prelude);
        $arms = CssStylesheetTransformer::splitSelectorList($prelude);
        if (null !== $arms) $prelude = implode(',', array_unique(array_map('trim', $arms)));
        $prelude = self::mergeNthChildRuns($prelude);
        if ( ! str_contains($prelude, ',') ) {
            return $prelude;
        }
        $arms = CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms || count($arms) < 2 ) {
            return $prelude;
        }
        $groups = array();
        foreach ( $arms as $index => $arm ) {
            $arm = trim($arm);
            $tokens = CssSelectorTokenizer::tokenize($arm);
            if ( ! $tokens['supported'] ) {
                continue;
            }
            foreach ( $tokens['compound_spans'] as $position => $span ) {
                $compound = $tokens['compounds'][ $position ];
                // A pseudo-element (legacy single-colon forms included) never
                // goes in :is(); the compounds before it may, and it stays in
                // the shared suffix: `:is(.a,.b) .x::before`.
                if ( preg_match(self::PSEUDO_ELEMENT, $compound) ) {
                    continue;
                }
                $weight = self::plainCompoundWeight($compound, $delivery);
                if ( null === $weight ) {
                    continue;
                }
                $prefix = substr($arm, 0, $span['start']);
                $suffix = substr($arm, $span['end']);
                $key = $prefix . "\0" . $suffix . "\0" . $weight;
                $groups[ $key ][] = array($index, $compound, $prefix, $suffix);
            }
        }
        $used = array();
        $replacements = array();
        foreach ( $groups as $group ) {
            $available = array();
            foreach ( $group as $entry ) {
                if ( ! isset($used[ $entry[0] ]) ) {
                    $available[] = $entry;
                }
            }
            if ( count($available) < 2 ) {
                continue;
            }
            $first = $available[0];
            $merged = $first[2] . ':is(' . implode(',', array_unique(array_column($available, 1))) . ')' . $first[3];
            $originalBytes = count($available) - 1;
            foreach ( $available as $entry ) {
                $originalBytes += strlen($arms[ $entry[0] ]);
            }
            if ( strlen($merged) >= $originalBytes ) {
                continue;
            }
            // All arms belong to ONE rule: even nonadjacent arms may be
            // grouped without crossing a cascade boundary. Never merge rules.
            $replacements[ $first[0] ] = $merged;
            foreach ( $available as $entry ) {
                $used[ $entry[0] ] = true;
            }
        }
        if ( array() === $replacements ) {
            return $prelude;
        }
        $output = array();
        foreach ( $arms as $index => $arm ) {
            if ( isset($replacements[ $index ]) ) {
                $output[] = $replacements[ $index ];
            } elseif ( ! isset($used[ $index ]) ) {
                $output[] = $arm;
            }
        }
        return implode(',', $output);
    }

    /**
     * Bounded memo of compact() by prelude. Projection compacts one rule's
     * selector list per projected rule, and a page restates the same lists
     * across rules and passes; the result depends on the text alone.
     *
     * @var array<string, string>
     */
    private static array $compacted = array();

    private static int $compactedBytes = 0;

    private static int $nestedListScans = 0;

    /**
     * Selector bytes compactNestedLists() has scanned since process start;
     * observable for tests. A list is scanned once per distinct prelude, and
     * each scan is linear in the list's length (#6752).
     */
    public static function nestedListScanBytes(): int
    {
        return self::$nestedListScans;
    }

    private static function compactNestedLists(string $selector): string
    {
        // Do not interpret punctuation inside comments or quoted syntax.
        // Attribute strings are skipped as a whole below.
        if (str_contains($selector, '/*') || ! str_contains($selector, '(')) return $selector;
        $out = '';
        $length = strlen($selector);
        self::$nestedListScans += $length;
        for ($i = 0; $i < $length; ) {
            // Copy plain runs whole: only escapes, brackets and parentheses
            // need reading.
            $run = strcspn($selector, '\\[(', $i);
            if ($run > 0) {
                $out .= substr($selector, $i, $run);
                $i += $run;
                if ($i >= $length) break;
            }
            $char = $selector[$i];
            if ('\\' === $char) {
                $out .= substr($selector, $i, 2);
                $i += 2;
                continue;
            }
            $close = CssSyntaxScanner::matchingClose($selector, $i);
            if (null === $close) return $selector;
            $inner = substr($selector, $i + 1, $close - $i - 1);
            // Only the output's tail can name the pseudo-class, so test that
            // tail rather than the whole output (which made the scan
            // quadratic in the list length).
            if ('(' === $char && preg_match('/:(?:is|where|not|has)$/i', substr($out, -8))) {
                $inner = self::compact($inner);
            }
            $out .= $char . $inner . $selector[$close];
            $i = $close + 1;
        }
        return $out;
    }

    /** @var array<string, string|null> Bounded syntax-only cache; never holds document state. */
    private static array $weights = array();

    private static function plainCompoundWeight(string $compound, bool $delivery = false): ?string
    {
        $key = $delivery ? "\0" . $compound : $compound;
        if ( array_key_exists($key, self::$weights) ) {
            return self::$weights[ $key ];
        }
        if ( count(self::$weights) >= 4096 ) {
            self::$weights = array();
        }
        return self::$weights[ $key ] = self::computeCompoundWeight($compound, $delivery);
    }

    private static function computeCompoundWeight(string $compound, bool $delivery): ?string
    {
        // Deliberately a small, universally valid grammar. Unknown
        // pseudos, namespaces, escapes and nesting are NOT moved
        // into a forgiving list: doing so could turn an invalid rule into a
        // matching one. Shared context remains outside :is() byte-for-byte.
        $identifier = '(?:[a-zA-Z_][a-zA-Z0-9_-]*|-[a-zA-Z_][a-zA-Z0-9_-]*|--[a-zA-Z0-9_-]+)';
        if ( '' === $compound ) {
            return null;
        }
        if ( ! preg_match('/^(?:(' . $identifier . '|\*))?((?:[.#]' . $identifier . ')*)$/D', $compound, $match) ) {
            // Admit simple attribute tests and logical lists only when every
            // argument is in the same strict grammar. Never move a selector
            // that could become valid only by entering a forgiving list.
            $attribute = $delivery ? '|\\[' . $identifier . '(?:=(?:' . $identifier . '|"[a-zA-Z0-9_-]+"))?\\]' : '';
            $alternatives = $delivery ? '(?:,(?&compound))*' : '';
            $grammar = '~^(?&compound)$(?(DEFINE)(?<compound>(?:' . $identifier . '|\\*)?(?:(?:[.#]' . $identifier . ')' . $attribute . '|:(?:where|is|not)\\((?&compound)' . $alternatives . '\\))+))~D';
            if ( ! preg_match($grammar, $compound) ) {
                return null;
            }
            if ( ! $delivery ) {
                $parsed = CssSelectorMatcher::parse($compound, false);
                return $parsed['supported'] ? implode(':', CssSelectorMatcher::specificityCounts($parsed)) : null;
            }
            $specificity = CssSpecificity::of($compound);
            return null === $specificity ? null : implode(':', $specificity);
        }
        $simples = $match[2] ?? '';
        return substr_count($simples, '#') . ':' . substr_count($simples, '.') . ':' . (isset($match[1]) && '' !== $match[1] && '*' !== $match[1] ? '1' : '0');
    }
}
