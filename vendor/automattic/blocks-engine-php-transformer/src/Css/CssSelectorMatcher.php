<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/** Parses a conservative CSS selector subset and matches it without mutating a DOM. */
final class CssSelectorMatcher
{
    /**
     * Id tokens, including those in functional pseudos or unsupported selectors.
     * Strings, comments and attribute-selector values are not id selectors.
     *
     * @return list<string>
     */
    public static function referencedIds(string $selector): array
    {
        $ids = array();
        $state = CssSyntaxScanner::state();
        for ($offset = 0, $length = strlen($selector); $offset < $length;) {
            if (!$state['comment'] && '' === $state['quote'] && !$state['url'] && 0 === $state['brackets'] && '#' === $selector[$offset]) {
                ++$offset;
                $id = self::identifier($selector, $offset);
                if (null !== $id) $ids[$id] = true;
                continue;
            }
            $offset = CssSyntaxScanner::consume($selector, $offset, $state) ?? ($offset + 1);
        }
        return array_map('strval', array_keys($ids));
    }

    /**
     * Parse the An+B microsyntax, without the unsupported `of S` extension.
     *
     * @return array{a:int,b:int}|null
     */
    public static function parseNthExpression(string $argument): ?array
    {
        $argument = strtolower(trim($argument, " \t\n\r\f"));
        if ( 'odd' === $argument || 'even' === $argument ) {
            return array( 'a' => 2, 'b' => 'odd' === $argument ? 1 : 0 );
        }
        if ( preg_match('/^[+-]?[0-9]+$/D', $argument) ) {
            return array( 'a' => 0, 'b' => (int) $argument );
        }
        if ( ! preg_match('/^([+-]?)([0-9]*)n(?:[ \t\n\r\f]*([+-])[ \t\n\r\f]*([0-9]+))?$/D', $argument, $parts) ) {
            return null;
        }
        $a = '' === $parts[2] ? 1 : (int) $parts[2];
        $b = isset($parts[4]) ? (int) $parts[4] : 0;
        return array( 'a' => '-' === $parts[1] ? -$a : $a, 'b' => '-' === ($parts[3] ?? '') ? -$b : $b );
    }

    /** @param array{a:int,b:int} $expression */
    private static function matchesNthExpression(int $index, array $expression): bool
    {
        $a = $expression['a'];
        $difference = $index - $expression['b'];
        return 0 === $a ? 0 === $difference : 0 === $difference % $a && $difference / $a >= 0;
    }

    /**
     * A static pseudo-element paints on a host; its declarations do not style that host.
     *
     * @return array{selector:string,suffix:string,parsed:array<string,mixed>}|null
     */
    public static function pseudoElementHost(string $selector): ?array
    {
        $selector = trim($selector);
        if (1 !== preg_match('/(:{1,2}(?:before|after))$/i', $selector, $suffix)) return null;
        $host = substr($selector, 0, -strlen($suffix[1]));
        if ('' === trim($host)) $host = '*';
        $parsed = self::parse($host);
        if (!$parsed['supported'] || null !== $parsed['pseudo_state_suffix_span']) return null;
        return array('selector' => $host, 'suffix' => $suffix[1], 'parsed' => $parsed);
    }

    /**
     * HTML matches these attributes' values ASCII-case-insensitively in
     * selectors unless the selector carries an explicit `s` flag (HTML,
     * "Selectors": case-sensitivity of selectors). Every other attribute is
     * matched case-sensitively.
     *
     * Keyed for O(1) membership because every attribute match tests it.
     */
    private const CASE_INSENSITIVE_ATTRIBUTES = array(
        'accept' => true, 'accept-charset' => true, 'align' => true, 'alink' => true, 'axis' => true,
        'bgcolor' => true, 'charset' => true, 'checked' => true, 'clear' => true, 'codetype' => true,
        'color' => true, 'compact' => true, 'declare' => true, 'defer' => true, 'dir' => true,
        'direction' => true, 'disabled' => true, 'enctype' => true, 'face' => true, 'frame' => true,
        'hreflang' => true, 'http-equiv' => true, 'lang' => true, 'language' => true, 'link' => true,
        'media' => true, 'method' => true, 'multiple' => true, 'nohref' => true, 'noresize' => true,
        'noshade' => true, 'nowrap' => true, 'readonly' => true, 'rel' => true, 'rev' => true,
        'rules' => true, 'scope' => true, 'scrolling' => true, 'selected' => true, 'shape' => true,
        'target' => true, 'text' => true, 'type' => true, 'valign' => true, 'valuetype' => true,
        'vlink' => true,
    );

    /**
     * @param bool $cache Whether to insert a new parse into the shared cache.
     * @return array{supported: bool, reason: string|null, compounds: list<array<string, mixed>>, combinators: list<string>, type_spans: list<array{start: int, end: int, name: string, compound: int}>, rightmost_compound_span: array{start: int, end: int}|null, pseudo_state_suffix_span: array{start: int, end: int}|null, rightmost_rewrite_end: int|null}
     */
    public static function parse(string $selector, bool $cache = true): array
	{
		if ( strlen($selector) > self::MAX_SELECTOR_BYTES ) {
			return self::unsupported('selector-limit');
		}
		if ( array_key_exists($selector, self::$parsed) ) {
			return self::$parsed[$selector];
		}
		$parsed = self::withinNestingLimit($selector) ? self::parseUncached($selector) : self::unsupported('selector-limit');
		// Callers that retain their own match data need not also populate
		// the shared cache with a second representation of it.
		if ( ! $cache ) {
			return $parsed;
		}
		$bytes = strlen(serialize($parsed));
		if ( $bytes > self::PARSE_CACHE_BYTE_BUDGET ) {
			return $parsed;
		}
		// Past either bound, drop the oldest entries instead of freezing the cache.
		foreach ( self::$parsedBytes as $oldest => $size ) {
			if ( count(self::$parsed) < self::PARSE_CACHE_ENTRY_BUDGET && self::$parsedTotal + $bytes <= self::PARSE_CACHE_BYTE_BUDGET ) break;
			unset(self::$parsed[$oldest], self::$parsedBytes[$oldest]);
			self::$parsedTotal -= $size;
		}
		self::$parsed[$selector] = $parsed;
		self::$parsedBytes[$selector] = $bytes;
		self::$parsedTotal += $bytes;
		return $parsed;
	}

    /**
     * Parsed selectors shared by every caller in the process, oldest first.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $parsed = array();
    /** @var array<string, int> Serialized size of each cached parse. */
    private static array $parsedBytes = array();
    private static int $parsedTotal = 0;
    private const PARSE_CACHE_ENTRY_BUDGET = 10000;
    /**
     * Entries do not bound bytes: a device-gated arm nests its selector in
     * `:where()` and `:not()` gates, and its parse is many times its text.
     * 10,000 such parses retained about 150 MB of heap, enough to exhaust
     * a 512 MB import. The parses' serialized size bounds the cache too;
     * their heap size is about four times it, so 2 MiB holds about 8 MB.
     */
    private const PARSE_CACHE_BYTE_BUDGET = 2097152;

    /** Serialized bytes the parse cache holds; observable for tests. */
    public static function parseCacheBytes(): int
    {
        return self::$parsedTotal;
    }

    private const MAX_SELECTOR_BYTES = 8192;
    private const MAX_MATCH_STEPS = 50000;

    private static function withinNestingLimit(string $selector): bool
    {
        $state = CssSyntaxScanner::state();
        for ( $offset = 0, $length = strlen($selector); $offset < $length; ) {
            $offset = CssSyntaxScanner::inertEnd($selector, $offset, $state);
            if ( $offset === $length ) break;
            $offset = CssSyntaxScanner::consume($selector, $offset, $state);
            if ( null === $offset || $state['parens'] > 24 ) return false;
        }
        return true;
    }

	/** @return array<string, mixed> */
	private static function parseUncached(string $selector): array
    {
        if ( 1 !== preg_match('//u', $selector) ) {
            return self::unsupported('invalid-utf8');
        }

        $unwrapped = self::parseWhollyZeroedSelector($selector);
        if ( null !== $unwrapped ) {
            return $unwrapped;
        }

        $tokens = CssSelectorTokenizer::tokenize($selector);
        if ( ! $tokens['supported'] || count($tokens['compounds']) > 128 ) {
            return self::unsupported('tokenization');
        }

        $compounds = array();
        $typeSpans = array();
        $suffix = null;
        $lastCompound = count($tokens['compounds']) - 1;
        foreach ( $tokens['compounds'] as $index => $compound ) {
            $parsed = self::parseCompound($compound, $tokens['compound_spans'][ $index ]['start'], $index === $lastCompound);
            if ( null === $parsed ) {
                return self::unsupported('unsupported-selector');
            }
            $compounds[] = $parsed['compound'];
            if ( null !== $parsed['type_span'] ) {
                $typeSpans[] = array_merge($parsed['type_span'], array( 'compound' => $index ));
            }
            if ( null !== $parsed['suffix'] ) {
                $suffix = $parsed['suffix'];
            }
        }
        if ( in_array('||', $tokens['combinators'], true) ) {
            return self::unsupported('column-combinator');
        }

        $rightmost = $tokens['compound_spans'][ $lastCompound ];
        return array(
            'supported' => true,
            'reason' => null,
            'compounds' => $compounds,
            'combinators' => $tokens['combinators'],
            'type_spans' => $typeSpans,
            'rightmost_compound_span' => $rightmost,
            'pseudo_state_suffix_span' => $suffix,
            'rightmost_rewrite_end' => $suffix['start'] ?? $rightmost['end'],
        );
    }

    /**
     * Type tokens inside selector-taking functions, measured against the source.
     * Keep these separate from type_spans: its consumers use outer compound
     * indexes to identify the selector's subject. This lexical walk also reads
     * type tokens the parsed selector does not record, such as `:has()`
     * arguments, including for selectors outside the static matcher's subset.
     *
     * @return list<array{start:int,end:int,name:string,negated:bool}>
     */
    public static function functionalTypeSpans(string $selector): array
    {
        if ( strlen($selector) > self::MAX_SELECTOR_BYTES || !self::withinNestingLimit($selector) ) return array();
        $flat = CssRuleTreeCache::memo('functional-types', $selector, static function () use ($selector): array {
            $flat = array();
            foreach (self::functionalTypeSpansUncached($selector) as $span) {
                array_push($flat, $span['start'], $span['end'], $span['name'], (int) $span['negated']);
            }
            return $flat;
        });
        $spans = array();
        for ($i = 0, $count = count($flat); $i < $count; $i += 4) {
            $spans[] = array('start' => $flat[$i], 'end' => $flat[$i + 1], 'name' => $flat[$i + 2], 'negated' => (bool) $flat[$i + 3]);
        }
        return $spans;
    }

    private static function functionalTypeSpansUncached(string $selector): array
    {
        $spans = array();
        $state = CssSyntaxScanner::state();
        $length = strlen($selector);
        for ( $offset = 0; $offset < $length; ) {
            if ( ':' === $selector[$offset] && CssSyntaxScanner::isTopLevel($state) ) {
                $nameEnd = $offset + 1;
                $name = self::identifier($selector, $nameEnd);
                if ( null !== $name && '(' === ($selector[$nameEnd] ?? '') ) {
                    $closing = CssSyntaxScanner::matchingClose($selector, $nameEnd);
                    if ( null === $closing ) {
                        break;
                    }
                    if ( in_array(strtolower($name), array( 'not', 'is', 'where', 'has' ), true) ) {
                        $argument = substr($selector, $nameEnd + 1, $closing - $nameEnd - 1);
                        $alternatives = CssStylesheetTransformer::splitSelectorList($argument) ?? array();
                        $cursor = 0;
                        foreach ( $alternatives as $alternative ) {
                            $start = strpos($argument, $alternative, $cursor);
                            if ( false === $start ) {
                                continue;
                            }
                            $cursor = $start + strlen($alternative);
                            $base = $nameEnd + 1 + $start;
                            // Blank a relative combinator without changing byte offsets.
                            $relative = preg_replace('/^(\s*)[>+~]/', '$1 ', $alternative);
                            $tokens = CssSelectorTokenizer::tokenize($relative);
                            foreach ( $tokens['compound_spans'] as $compoundSpan ) {
                                $typeStart = $compoundSpan['start'];
                                self::skipIgnorable($relative, $typeStart);
                                $typeEnd = $typeStart;
                                $type = self::identifier($relative, $typeEnd);
                                if ( null !== $type ) {
                                    $spans[] = array( 'start' => $base + $typeStart, 'end' => $base + $typeEnd, 'name' => $type, 'negated' => 'not' === strtolower($name) );
                                }
                            }
                            foreach ( self::functionalTypeSpans($alternative) as $span ) {
                                $span['start'] += $base;
                                $span['end'] += $base;
                                $spans[] = $span;
                            }
                        }
                    }
                    $offset = $closing + 1;
                    continue;
                }
            }
            $offset = CssSyntaxScanner::consume($selector, $offset, $state) ?? ($offset + 1);
        }
        return $spans;
    }

    /** @param array<string, mixed> $selector */
    public static function specificity(array $selector): int
    {
        $weight = self::specificityCounts($selector);
        return 100 * $weight['ids'] + 10 * $weight['classes'] + $weight['types'];
    }

    /** @param array<string, mixed> $selector @return array{ids:int,classes:int,types:int} */
    public static function specificityCounts(array $selector, bool $includeState = true): array
    {
        $weight = array('ids' => 0, 'classes' => 0, 'types' => 0);
        if ( ! ($selector['supported'] ?? false) ) {
            return $weight;
        }
        foreach ( $selector['compounds'] as $compound ) {
            foreach (self::compoundSpecificityCounts($compound) as $kind => $count) $weight[$kind] += $count;
        }
        if ( $includeState && null !== ($selector['pseudo_state_suffix_span'] ?? null) ) {
            ++$weight['classes'];
        }
        return $weight;
    }

    /**
     * Specificity of one compound, discounting everything `:where()` contributed.
     *
     * `:where()` matches without adding specificity — that is the whole reason
     * the engine emits it when projecting author rules, so the author's own
     * ranking survives the rewrite. The tokenizer already records which simple
     * selectors came from inside it, under `zero_specificity`, and this is the
     * reading that honours it: without the discount `:where(.a.b)` scored 20
     * where CSS says 0, and a projected rule outranked the author rule it was
     * derived from.
     *
     * @param array<string, mixed> $compound
     * @return array{ids:int,classes:int,types:int}
     */
    private static function compoundSpecificityCounts(array $compound): array
    {
        // Everything inside a wholly-wrapping `:where()` scores zero, including
        // the structural pseudo-classes and negations a per-simple-selector
        // discount cannot reach.
        if ( true === ( $compound['forced_zero_specificity'] ?? false ) ) {
            return array('ids' => 0, 'classes' => 0, 'types' => 0);
        }

        $zero = $compound['zero_specificity'] ?? array();

        $ids = count($compound['ids']) - (int) ( $zero['ids'] ?? 0 );
        $classes = count($compound['classes']) - (int) ( $zero['classes'] ?? 0 )
            + count($compound['attributes']) - (int) ( $zero['attributes'] ?? 0 )
            + ( null !== $compound['nth_child'] ? 1 : 0 )
            + ( null !== ($compound['nth_type'] ?? null) ? 1 : 0 )
            + (int) ($compound['empty'] ?? false)
            + (int) $compound['first_child']
            + (int) $compound['last_child']
            + (int) ( $compound['last_type'] ?? false )
            + (int) ( $compound['root'] ?? false )
            + ( $compound['resting_state_negations'] ?? 0 );
        $types = ( null === $compound['type'] ? 0 : 1 ) - (int) ( $zero['types'] ?? 0 );

        $weight = array('ids' => $ids, 'classes' => $classes, 'types' => $types);
        foreach ( $compound['not'] as $negated ) {
            foreach ( $negated['compounds'] as $negatedCompound ) {
                foreach (self::compoundSpecificityCounts($negatedCompound) as $kind => $count) $weight[$kind] += $count;
            }
        }
        foreach ( $compound['has'] ?? array() as $group ) {
            // `:has()` weighs as its most specific argument, like `:is()`.
            $largest = array('ids' => 0, 'classes' => 0, 'types' => 0);
            foreach ($group['alternatives'] as $alternative) {
                $largest = max($largest, self::specificityCounts(array('supported' => true, 'compounds' => $alternative['compounds'])));
            }
            foreach ($largest as $kind => $count) $weight[$kind] += $count;
        }
        foreach (self::selectorListArgumentSpecificity($compound) as $kind => $count) $weight[$kind] += $count;
        return $weight;
    }

    /**
     * What a compound's `:is()`/`:where()` selector-list arguments add to its
     * specificity, split into id, class and type counts for callers that
     * rebuild a selector's weight simple selector by simple selector.
     *
     * @param array<string, mixed> $compound
     * @return array{ids: int, classes: int, types: int}
     */
    public static function selectorListArgumentSpecificity(array $compound): array
    {
        $weight = array('ids' => 0, 'classes' => 0, 'types' => 0);
        foreach ( $compound['any'] ?? array() as $group ) {
            if (0 === $group['specificity']) continue;
            $largest = array('ids' => 0, 'classes' => 0, 'types' => 0);
            foreach ($group['alternatives'] as $alternative) {
                $largest = max($largest, self::specificityCounts(array('supported' => true, 'compounds' => $alternative['compounds'])));
            }
            foreach ($largest as $kind => $count) $weight[$kind] += $count;
        }
        return $weight;
    }

    /**
     * Parse the selector list inside `:is()` or `:where()`.
     *
     * The compound form above folds a single argument into the surrounding
     * compound, which cannot express "any of". A list keeps each alternative as
     * its own selector: the compound matches when one of them matches the same
     * element, which is exactly how `:is()` and `:where()` evaluate. `:is()`
     * weighs as its most specific alternative and `:where()` as zero. An
     * alternative this matcher cannot read keeps the whole selector
     * unsupported rather than matching on the alternatives it can read.
     *
     * @param list<string> $alternatives
     * @return array{alternatives: list<array{compounds: list<array<string, mixed>>, combinators: list<string>}>, specificity: int, classPositions?: array<string, int>}|null
     */
    private static function parseSelectorListArgument(array $alternatives, bool $zeroSpecificity): ?array
    {
        $group = array( 'alternatives' => array(), 'specificity' => 0 );
        foreach ( $alternatives as $alternative ) {
            $alternative = trim($alternative);
            if ( '' === $alternative ) {
                return null;
            }
            $parsed = self::parseUncached($alternative);
            if ( ! ($parsed['supported'] ?? false) || null !== ($parsed['pseudo_state_suffix_span'] ?? null) ) {
                return null;
            }
            $group['alternatives'][] = array( 'compounds' => $parsed['compounds'], 'combinators' => $parsed['combinators'] );
            if ( ! $zeroSpecificity ) {
                $group['specificity'] = max($group['specificity'], self::specificity($parsed));
            }
        }

        // A list of bare classes needs one match step per alternative. Look
        // up the first hit by class token instead of calling matchesAt for
        // every alternative (including all the misses on non-root elements).
        $positions = array();
        foreach ($alternatives as $position => $alternative) {
            if (1 !== preg_match('/^\.([a-zA-Z_][a-zA-Z0-9_-]*)$/D', trim($alternative), $class)) return $group;
            $positions[$class[1]] ??= $position;
        }
        $group['classPositions'] = $positions;
        return $group;
    }

    /**
     * Parse the relative selector list inside `:has()`.
     *
     * A relative selector is anchored at the element the pseudo-class is
     * tested against: an alternative may lead with a child or sibling
     * combinator, and a bare one implies a descendant relationship. The
     * parsed form records that leading relationship as the alternative's
     * `anchor` so matching can enumerate the right candidates. An argument
     * this matcher cannot read keeps the whole selector unsupported rather
     * than matching on the alternatives it can read.
     *
     * @return array{alternatives: list<array{compounds: list<array<string, mixed>>, combinators: list<string>, anchor: string}>, specificity: int, subtreeKey: ?string, directChildren: bool}|null
     */
    private static function parseRelativeSelectorListArgument(string $argument): ?array
    {
        $alternatives = CssStylesheetTransformer::splitSelectorList($argument);
        if ( null === $alternatives ) {
            return null;
        }
        $group = array( 'alternatives' => array(), 'specificity' => 0, 'subtreeKey' => $argument, 'directChildren' => true );
        foreach ( $alternatives as $alternative ) {
            $alternative = trim($alternative);
            if ( '' === $alternative ) {
                return null;
            }
            $anchor = ' ';
            if ( 1 === preg_match('/^[>+~]\s*/', $alternative, $lead) ) {
                $anchor = rtrim($lead[0]);
                $alternative = ltrim(substr($alternative, strlen($lead[0])));
                if ( '' === $alternative ) {
                    return null;
                }
            }
            $parsed = self::parseUncached($alternative);
            if ( ! ($parsed['supported'] ?? false) || null !== ($parsed['pseudo_state_suffix_span'] ?? null) ) {
                return null;
            }
            // Start strictly inside the anchor, and never read back out of
            // it through a functional pseudo's complex selector.
            if ( '+' === $anchor || '~' === $anchor ) $group['subtreeKey'] = null;
            if ( '>' !== $anchor || count($parsed['compounds']) !== 1 ) $group['directChildren'] = false;
            foreach ( $parsed['compounds'] as $compound ) {
                if ( ! self::isSubjectOnlyCompound($compound) ) $group['subtreeKey'] = null;
            }
            $group['alternatives'][] = array( 'compounds' => $parsed['compounds'], 'combinators' => $parsed['combinators'], 'anchor' => $anchor );
            $group['specificity'] = max($group['specificity'], self::specificity($parsed));
        }

        return $group;
    }

    /**
     * Match from the rightmost compound. Only hover, focus, active, and visited
     * are detachable dynamic suffixes; callers must explicitly account for them.
     *
     * @param array<string, mixed> $selector Result of parse().
     * @return array{supported: bool, matches: bool}
     */
    public static function matches(DOMElement $element, array $selector, bool $accountForPseudoStateSuffix = false, ?CssSelectorMatchCache $cache = null): array
    {
        if ( ! ($selector['supported'] ?? false) ) {
            return array( 'supported' => false, 'matches' => false );
        }
        if ( null !== ($selector['pseudo_state_suffix_span'] ?? null) && ! $accountForPseudoStateSuffix ) {
            return array( 'supported' => false, 'matches' => false );
        }
        $memo = array();
        $steps = self::MAX_MATCH_STEPS;
        $matches = self::matchesAt($element, $selector['compounds'], $selector['combinators'], count($selector['compounds']) - 1, $cache, $memo, $steps);
        if ( $steps < 0 ) {
            return array('supported' => false, 'matches' => false);
        }
        return array('supported' => true, 'matches' => $matches);
    }

    /**
     * The elements a parsed selector matches, in the given order.
     *
     * Equivalent to filtering with matches(), but a descendant combinator's
     * ancestor walk is remembered per element for the call: candidates under
     * the same container (thousands of form controls inside one section)
     * answer `.section input` from their first shared ancestor instead of each
     * rewalking the whole chain (Automattic/blocks-engine#6789).
     *
     * @param iterable<DOMElement> $elements
     * @param array<string, mixed> $selector Result of parse().
     * @return list<DOMElement>
     */
    public static function filterMatching(iterable $elements, array $selector, bool $accountForPseudoStateSuffix = false, ?CssSelectorMatchCache $cache = null): array
    {
        if ( ! ($selector['supported'] ?? false) ) {
            return array();
        }
        if ( null !== ($selector['pseudo_state_suffix_span'] ?? null) && ! $accountForPseudoStateSuffix ) {
            return array();
        }
        $compounds = $selector['compounds'];
        $combinators = $selector['combinators'];
        $last = count($compounds) - 1;
        $memo = array();
        $matches = array();
        foreach ( $elements as $element ) {
            $steps = self::MAX_MATCH_STEPS;
            if ( self::matchesAt($element, $compounds, $combinators, $last, $cache, $memo, $steps) ) {
                $matches[] = $element;
            }
            if ( $steps < 0 ) return array();
        }
        return $matches;
    }

    /**
     * Whether a parsed selector's result depends only on the subject element's
     * own tag name and attributes.
     *
     * That holds for one compound without combinators whose negations and
     * selector-list arguments are themselves such compounds. Structural
     * pseudo-classes (`:nth-*`, `:first-child`, `:last-child`, `:root`) read the
     * element's position, and a combinator reads its neighbours, so either
     * keeps the result tied to the element. A compound carrying any part this
     * method does not recognise is treated as positional: a selector match
     * cache may share a subject-only result between elements with equal
     * attributes, and only a proven-local selector is safe to share.
     *
     * @param array<string, mixed> $selector Result of parse().
     */
    public static function dependsOnlyOnSubject(array $selector): bool
    {
        if ( ! ($selector['supported'] ?? false) ) {
            return false;
        }
        return self::isSubjectOnlyComplex($selector['compounds'] ?? array(), $selector['combinators'] ?? array());
    }

    /** @param mixed $compounds @param mixed $combinators */
    private static function isSubjectOnlyComplex($compounds, $combinators): bool
    {
        return is_array($compounds) && 1 === count($compounds) && array() === $combinators
            && is_array($compounds[0] ?? null) && self::isSubjectOnlyCompound($compounds[0]);
    }

    /**
     * Whether a selector reads only its subject and the subject's ancestors:
     * their tag names, attributes and depth. Every combinator is a descendant
     * or child combinator and no compound, nested ones included, reads sibling
     * position, descendants or text. `:root` reads only depth. Two elements
     * whose ancestor chains carry identical tags and attributes therefore get
     * the same result, wherever and in whichever document they occur.
     *
     * @param array<string, mixed> $selector
     */
    public static function dependsOnlyOnAncestors(array $selector): bool
    {
        if ( ! ($selector['supported'] ?? false) ) {
            return false;
        }
        return self::isAncestorOnlyComplex($selector['compounds'] ?? null, $selector['combinators'] ?? null);
    }

    /** @param mixed $compounds @param mixed $combinators */
    private static function isAncestorOnlyComplex($compounds, $combinators): bool
    {
        if ( ! is_array($compounds) || array() === $compounds || ! is_array($combinators) || count($combinators) !== count($compounds) - 1 ) {
            return false;
        }
        foreach ( $combinators as $combinator ) {
            if ( ' ' !== $combinator && '>' !== $combinator ) {
                return false;
            }
        }
        foreach ( $compounds as $compound ) {
            if ( ! is_array($compound) || ! self::isSubjectOnlyCompound($compound, true) ) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, mixed> $compound */
    private static function isSubjectOnlyCompound(array $compound, bool $ancestors = false): bool
    {
        static $known = array(
            'type' => true, 'universal' => true, 'classes' => true, 'ids' => true, 'attributes' => true,
            'not' => true, 'any' => true, 'nth_child' => true, 'nth_type' => true, 'first_child' => true,
            'last_child' => true, 'root' => true, 'resting_state_negations' => true,
            'zero_specificity' => true, 'forced_zero_specificity' => true,
        );
        foreach ( $compound as $key => $value ) {
            if ( ! isset($known[ $key ]) ) {
                return false;
            }
        }
        if ( null !== ($compound['nth_child'] ?? null) || null !== ($compound['nth_type'] ?? null)
            || ! empty($compound['first_child']) || ! empty($compound['last_child']) || ( ! $ancestors && ! empty($compound['root']) )
        ) {
            return false;
        }
        $complex = static fn (array $selector): bool => $ancestors
            ? self::isAncestorOnlyComplex($selector['compounds'] ?? null, $selector['combinators'] ?? null)
            : self::isSubjectOnlyComplex($selector['compounds'] ?? null, $selector['combinators'] ?? null);
        foreach ( $compound['not'] ?? array() as $negated ) {
            if ( ! is_array($negated) || ! $complex($negated) ) {
                return false;
            }
        }
        foreach ( $compound['any'] ?? array() as $group ) {
            foreach ( (is_array($group) ? ($group['alternatives'] ?? null) : null) ?? array(null) as $alternative ) {
                if ( ! is_array($alternative) || ! $complex($alternative) ) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * A selector that is nothing but `:where(...)` is its argument, scored zero.
     *
     * `parseCompound()` reads an `:is()`/`:where()` argument as a single
     * compound, so a complex one — anything carrying a combinator — makes the
     * whole selector unsupported and invisible to the resolver. Tailwind v4
     * writes every sibling-spacing utility in exactly that shape
     * (`:where(.space-y-8>:not(:last-child))`), and losing it did not merely
     * drop the spacing: the resolver fell back to the preflight `margin:0` and
     * baked that zero inline, where the author's rule could no longer win it.
     *
     * Handling the wholly-wrapped case needs no nested matching. `:where(X)`
     * selects exactly what `X` selects and contributes no specificity, so the
     * argument is parsed on its own and every compound is scored zero. Spans
     * stay measured against the original selector by shifting them past the
     * prefix, so selector rewriting still edits the real text.
     *
     * @return array<string, mixed>|null
     */
    private static function parseWhollyZeroedSelector(string $selector): ?array
    {
        $trimmed = trim($selector);
        if ( 0 !== stripos($trimmed, ':where(') || ! str_ends_with($trimmed, ')') ) {
            return null;
        }

        $prefix = strlen(':where(');
        $depth = 0;
        $length = strlen($trimmed);
        for ( $offset = $prefix - 1; $offset < $length; ++$offset ) {
            $character = $trimmed[ $offset ];
            if ( '(' === $character ) {
                ++$depth;
                continue;
            }
            if ( ')' !== $character ) {
                continue;
            }
            --$depth;
            if ( 0 !== $depth ) {
                continue;
            }
            // The wrapper has to close on the last character. Anything else is a
            // compound such as `:where(.a).b`, which the normal path handles.
            if ( $offset !== $length - 1 ) {
                return null;
            }
            break;
        }
        if ( 0 !== $depth ) {
            return null;
        }

        $inner = substr($trimmed, $prefix, -1);
        if ( '' === trim($inner) ) {
            return null;
        }

        if ( 1 !== count(CssStylesheetTransformer::splitSelectorList($inner) ?? array()) ) {
            return null;
        }
        $parsed = self::parseUncached($inner);
        if ( ! $parsed['supported'] ) {
            return $parsed;
        }

        $shift = strlen($selector) - strlen(ltrim($selector)) + $prefix;
        foreach ( $parsed['compounds'] as $index => $compound ) {
            $compound['forced_zero_specificity'] = true;
            $parsed['compounds'][ $index ] = $compound;
        }
        foreach ( $parsed['type_spans'] as $index => $span ) {
            $parsed['type_spans'][ $index ]['start'] += $shift;
            $parsed['type_spans'][ $index ]['end'] += $shift;
        }
        foreach ( array( 'rightmost_compound_span', 'pseudo_state_suffix_span' ) as $key ) {
            if ( is_array($parsed[ $key ] ?? null) ) {
                $parsed[ $key ]['start'] += $shift;
                $parsed[ $key ]['end'] += $shift;
            }
        }
        if ( null !== ( $parsed['rightmost_rewrite_end'] ?? null ) ) {
            $parsed['rightmost_rewrite_end'] += $shift;
        }

        return $parsed;
    }

    /** @return array{compound: array<string, mixed>, suffix: array{start: int, end: int}|null, type_span: array{start: int, end: int, name: string}|null}|null */
    private static function parseCompound(string $source, int $sourceStart, bool $isRightmost): ?array
    {
        $compound = array( 'type' => null, 'universal' => false, 'classes' => array(), 'ids' => array(), 'attributes' => array(), 'not' => array(), 'any' => array(), 'nth_child' => null, 'first_child' => false, 'last_child' => false, 'root' => false, 'resting_state_negations' => 0, 'zero_specificity' => array( 'types' => 0, 'classes' => 0, 'ids' => 0, 'attributes' => 0 ) );
        $offset = 0;
        $suffix = null;
        $typeSpan = null;
        $hasSimple = false;
        $length = strlen($source);

        while ( $offset < $length ) {
            self::skipIgnorable($source, $offset);
            if ( $offset >= $length ) {
                break;
            }

            $character = $source[ $offset ];
            if ( ':' === $character ) {
                $start = $offset;
                ++$offset;
                if ( ':' === ($source[ $offset ] ?? '') ) {
                    return null;
                }
                $name = self::identifier($source, $offset);
                if ( null === $name ) {
                    return null;
                }
                $lowerName = strtolower($name);
                if ( in_array($lowerName, array( 'is', 'where' ), true) && '(' === ($source[ $offset ] ?? '') ) {
                    $listClosing = CssSyntaxScanner::matchingClose($source, $offset);
                    $alternatives = null === $listClosing ? null : CssStylesheetTransformer::splitSelectorList(substr($source, $offset + 1, $listClosing - $offset - 1));
                    if ( is_array($alternatives) && count($alternatives) > 1 ) {
                        $group = self::parseSelectorListArgument($alternatives, 'where' === $lowerName);
                        if ( null === $group ) {
                            return null;
                        }
                        $compound['any'][] = $group;
                        $offset = $listClosing + 1;
                        $hasSimple = true;
                        continue;
                    }
                    if ( null === $listClosing || null === $alternatives ) {
                        return null;
                    }
                    $argument = self::parseUncached($alternatives[0] ?? '');
                    if ( ! $argument['supported'] || null !== $argument['pseudo_state_suffix_span'] ) {
                        return null;
                    }
                    $selectedCompound = $argument['compounds'][0];
                    // A complex or structural argument cannot be flattened.
                    if ( count($argument['compounds']) > 1 || !empty($selectedCompound['root']) || !empty($selectedCompound['not']) || !empty($selectedCompound['any']) || !empty($selectedCompound['has']) || !empty($selectedCompound['first_child']) || !empty($selectedCompound['last_child']) || null !== ($selectedCompound['nth_child'] ?? null) || null !== ($selectedCompound['nth_type'] ?? null) ) {
                        $compound['any'][] = array(
                            'alternatives' => array(array('compounds' => $argument['compounds'], 'combinators' => $argument['combinators'])),
                            'specificity' => 'where' === $lowerName ? 0 : self::specificity($argument),
                        );
                        $offset = $listClosing + 1;
                        $hasSimple = true;
                        continue;
                    }
                    if ( null !== $selectedCompound['type'] && null !== $compound['type'] ) {
                        return null;
                    }
                    $compound['type'] ??= $selectedCompound['type'];
                    $compound['universal'] = $compound['universal'] || $selectedCompound['universal'];
                    foreach ( array( 'classes', 'ids', 'attributes' ) as $key ) {
                        array_push($compound[$key], ...$selectedCompound[$key]);
                    }
                    if ( 'is' === $lowerName && empty($selectedCompound['forced_zero_specificity']) ) {
                        foreach ($selectedCompound['zero_specificity'] as $key => $count) {
                            $compound['zero_specificity'][$key] += $count;
                        }
                    }
                    if ( 'where' === $lowerName || !empty($selectedCompound['forced_zero_specificity']) ) {
                        $compound['zero_specificity']['types'] += null === $selectedCompound['type'] ? 0 : 1;
                        foreach ( array( 'classes', 'ids', 'attributes' ) as $key ) {
                            $compound['zero_specificity'][$key] += count($selectedCompound[$key]);
                        }
                    }
                    $offset = $listClosing + 1;
                    $hasSimple = true;
                    continue;
                }
                if ( 'not' === $lowerName && '(' === ($source[ $offset ] ?? '') ) {
                    $closing = CssSyntaxScanner::matchingClose($source, $offset);
                    if ( null === $closing ) {
                        return null;
                    }
                    $argument = trim(substr($source, $offset + 1, $closing - $offset - 1));
                    // A negated dynamic state describes the resting document, which is
                    // exactly what a static snapshot represents, so it always holds here.
                    if ( 1 === preg_match('/^(?::(?:hover|focus|focus-visible|focus-within|active|visited)\s*)+$/i', $argument) ) {
                        $compound['resting_state_negations'] += preg_match_all('/:/', $argument);
                        $offset = $closing + 1;
                        $hasSimple = true;
                        continue;
                    }
                    // Treat enabled gating as part of the detachable state
                    // suffix, not a source-only predicate. Projection must put
                    // it back on the lowered control alongside hover/focus.
                    if ( $isRightmost && ':disabled' === strtolower($argument) ) {
                        $suffix ??= array('start' => $sourceStart + $start, 'end' => $sourceStart + $closing + 1);
                        $suffix['end'] = $sourceStart + $closing + 1;
                        $offset = $closing + 1;
                        $hasSimple = true;
                        continue;
                    }
                    // Selectors Level 4 allows complex selectors — arguments
                    // carrying descendant, child, or sibling combinators —
                    // inside `:not()`. Parsing the argument as one compound
                    // silently dropped those combinators, so a source
                    // exclusion such as `.a:not(.wrapper .a)` was evaluated
                    // as `.a:not(.wrapper.a)` and flipped into a false
                    // match. Parse the argument as a full selector and
                    // evaluate it against the source DOM instead; anything
                    // the matcher cannot parse keeps the whole selector
                    // unsupported so the declaration stays source-owned.
                    if ( '' === $argument ) {
                        return null;
                    }
                    $alternatives = CssStylesheetTransformer::splitSelectorList($argument);
                    if (null === $alternatives) return null;
                    $negated = self::parseUncached(count($alternatives) > 1 ? ':is(' . $argument . ')' : $argument);
                    if ( ! ($negated['supported'] ?? false) || null !== ($negated['pseudo_state_suffix_span'] ?? null) ) {
                        return null;
                    }
                    $compound['not'][] = array( 'compounds' => $negated['compounds'], 'combinators' => $negated['combinators'] );
                    $offset = $closing + 1;
                    $hasSimple = true;
                    continue;
                }
                // `:has()` tests relationships the element has to other elements:
                // a descendant, child, or sibling standing in its argument. A rule
                // such as `section:not(.plain, :has(.section))` paints the
                // section's own box through that relationship, so the matcher
                // must read it or the engine drops the section as an unstyled
                // wrapper. The argument is a relative selector list: each
                // alternative may lead with a combinator, and a bare one implies
                // a descendant relationship to the element under test.
                if ( 'has' === $lowerName && '(' === ($source[ $offset ] ?? '') ) {
                    $listClosing = CssSyntaxScanner::matchingClose($source, $offset);
                    if ( null === $listClosing ) {
                        return null;
                    }
                    $group = self::parseRelativeSelectorListArgument(substr($source, $offset + 1, $listClosing - $offset - 1));
                    if ( null === $group ) {
                        return null;
                    }
                    $compound['has'][] = $group;
                    $offset = $listClosing + 1;
                    $hasSimple = true;
                    continue;
                }
                if ('empty' === $lowerName && '(' !== ($source[$offset] ?? '')) {
                    $compound['empty'] = true;
                    $hasSimple = true;
                    continue;
                }
                if ( in_array($lowerName, array( 'first-child', 'last-child' ), true) && '(' !== ($source[ $offset ] ?? '') ) {
                    $compound['first-child' === $lowerName ? 'first_child' : 'last_child'] = true;
                    $hasSimple = true;
                    continue;
                }
                if ( in_array($lowerName, array( 'first-of-type', 'last-of-type' ), true) && '(' !== ($source[ $offset ] ?? '') ) {
                    if ( 'first-of-type' === $lowerName ) {
                        $compound['nth_type'] = array( 'a' => 0, 'b' => 1 );
                    } else {
                        $compound['last_type'] = true;
                    }
                    $hasSimple = true;
                    continue;
                }
                // `:root` is the document element, and a resting-state structural
                // selector like `:first-child`. The engine emits `:root`-scoped
                // support CSS in several projectors as a specificity device, and
                // author stylesheets use bare `:root` to declare custom
                // properties, so rejecting it left this matcher unable to read
                // selectors the engine itself writes.
                if ( 'root' === $lowerName && '(' !== ($source[ $offset ] ?? '') ) {
                    $compound['root'] = true;
                    $hasSimple = true;
                    continue;
                }
                if ( in_array($lowerName, array('nth-child', 'nth-of-type'), true) && '(' === ($source[ $offset ] ?? '') ) {
                    $closing = strpos($source, ')', $offset + 1);
                    if ( false === $closing ) {
                        return null;
                    }
                    $argument = trim(substr($source, $offset + 1, $closing - $offset - 1));
                    $expression = self::parseNthExpression($argument);
                    if ( null === $expression ) {
                        return null;
                    }
                    $compound['nth-child' === $lowerName ? 'nth_child' : 'nth_type'] = $expression;
                    $offset = $closing + 1;
                    $hasSimple = true;
                    continue;
                }
                if ( '(' === ($source[ $offset ] ?? '') || ! $isRightmost || ! in_array($lowerName, array( 'hover', 'focus', 'active', 'visited' ), true) ) {
                    return null;
                }
                if ( null === $suffix ) {
                    $suffix = array( 'start' => $sourceStart + $start, 'end' => $sourceStart + $offset );
                } else {
                    $suffix['end'] = $sourceStart + $offset;
                }
                continue;
            }
            if ( null !== $suffix ) {
                return null;
            }

            if ( '.' === $character || '#' === $character ) {
                ++$offset;
                $name = self::identifier($source, $offset);
                if ( null === $name ) {
                    return null;
                }
                $key = '.' === $character ? 'classes' : 'ids';
                $compound[ $key ][] = $name;
                $hasSimple = true;
                continue;
            }
            if ( '[' === $character ) {
                $attribute = self::attribute($source, $offset);
                if ( null === $attribute ) {
                    return null;
                }
                $compound['attributes'][] = $attribute;
                $hasSimple = true;
                continue;
            }
            if ( '*' === $character ) {
                if ( $hasSimple || $compound['universal'] ) {
                    return null;
                }
                ++$offset;
                $compound['universal'] = true;
                $hasSimple = true;
                continue;
            }
            if ( $hasSimple || '|' === $character ) {
                return null;
            }
            $start = $offset;
            $name = self::identifier($source, $offset);
            if ( null === $name ) {
                return null;
            }
            $compound['type'] = $name;
            $typeSpan = array( 'start' => $sourceStart + $start, 'end' => $sourceStart + $offset, 'name' => $name );
            $hasSimple = true;
        }

        return $hasSimple ? array( 'compound' => $compound, 'suffix' => $suffix, 'type_span' => $typeSpan ) : null;
    }

    /** @return array{name: string, operator: string|null, value: string|null, flag: string|null}|null */
    private static function attribute(string $source, int &$offset): ?array
    {        ++$offset;
        self::skipIgnorable($source, $offset);
        $name = self::identifier($source, $offset);
        if ( null === $name ) {
            return null;
        }
        $name = strtolower($name); // HTML attribute names are ASCII-case-insensitive.
        self::skipIgnorable($source, $offset);
        if ( ']' === ($source[ $offset ] ?? '') ) {
            ++$offset;
            return array( 'name' => $name, 'operator' => null, 'value' => null, 'flag' => null );
        }

        $operator = self::attributeOperator($source, $offset);
        if ( null === $operator ) {
            return null;
        }
        self::skipIgnorable($source, $offset);
        $value = self::attributeValue($source, $offset);
        if ( null === $value ) {
            return null;
        }
        self::skipIgnorable($source, $offset);

        $flag = null;
        if ( ']' !== ($source[ $offset ] ?? '') ) {
            $flag = self::identifier($source, $offset);
            if ( null !== $flag ) {
                $flag = strtolower($flag);
            }
            if ( ! in_array($flag, array( 'i', 's' ), true) ) {
                return null;
            }
            self::skipIgnorable($source, $offset);
        }
        if ( ']' !== ($source[ $offset ] ?? '') ) {
            return null;
        }
        ++$offset;

        return array( 'name' => $name, 'operator' => $operator, 'value' => $value, 'flag' => $flag );
    }

    private static function attributeOperator(string $source, int &$offset): ?string
    {
        foreach ( array( '~=', '|=', '^=', '$=', '*=', '=' ) as $candidate ) {
            if ( substr($source, $offset, strlen($candidate)) === $candidate ) {
                $offset += strlen($candidate);
                return $candidate;
            }
        }
        return null;
    }

    private static function attributeValue(string $source, int &$offset): ?string
    {
        $quote = $source[ $offset ] ?? '';
        if ( '"' !== $quote && "'" !== $quote ) {
            return self::identifier($source, $offset);
        }

        ++$offset;
        $value = '';
        while ( $offset < strlen($source) && $source[ $offset ] !== $quote ) {
            if ( "\n" === $source[ $offset ] || "\r" === $source[ $offset ] || "\f" === $source[ $offset ] ) {
                return null;
            }
            $escape = self::escape($source, $offset);
            if ( null === $escape ) {
                $value .= $source[ $offset ];
                ++$offset;
                continue;
            }
            $value .= $escape;
        }
        if ( $quote !== ($source[ $offset ] ?? '') ) {
            return null;
        }
        ++$offset;
        return $value;
    }

    private static function identifier(string $source, int &$offset): ?string
    {
        $start = $offset;
        $first = self::identifierFirstCharacter($source, $offset);
        if ( null === $first ) {
            $offset = $start;
            return null;
        }
        $value = $first;
        while ( $offset < strlen($source) ) {
            $escape = self::escape($source, $offset);
            if ( null !== $escape ) {
                $value .= $escape;
                continue;
            }
            if ( ! self::isIdentifierCharacter($source[ $offset ]) ) {
                break;
            }
            $value .= $source[ $offset ];
            ++$offset;
        }
        return $value;
    }

    private static function identifierFirstCharacter(string $source, int &$offset): ?string
    {
        $escape = self::escape($source, $offset);
        if ( null !== $escape ) {
            return $escape;
        }
        $character = $source[ $offset ] ?? '';
        if ( '-' === $character ) {
            ++$offset;
            $next = self::escape($source, $offset);
            if ( null !== $next ) {
                return '-' . $next;
            }
            if ( '-' !== ($source[ $offset ] ?? '') && ! self::isIdentifierStartCharacter($source[ $offset ] ?? '') ) {
                return null;
            }
            return '-';
        }
        if ( ! self::isIdentifierStartCharacter($character) ) {
            return null;
        }
        ++$offset;
        return $character;
    }

    private static function escape(string $source, int &$offset): ?string
    {
        if ( '\\' !== ($source[ $offset ] ?? '') ) {
            return null;
        }
        $escaped = $source[ $offset + 1 ] ?? '';
        if ( '' === $escaped || "\n" === $escaped || "\r" === $escaped || "\f" === $escaped ) {
            return null;
        }
        $end = CssSyntaxScanner::escapeEnd($source, $offset);
        if ( null === $end ) {
            return null;
        }
        $raw = substr($source, $offset + 1, $end - $offset - 1);
        $offset = $end;
        $hex = preg_replace('/[\x09\x0A\x0C\x0D\x20].*$/', '', $raw);
        if ( '' === $hex || ! ctype_xdigit($hex) ) {
            return $raw;
        }
        $codepoint = hexdec($hex);
        if ( 0 === $codepoint || $codepoint > 0x10ffff || ($codepoint >= 0xd800 && $codepoint <= 0xdfff) ) {
            return "\xef\xbf\xbd";
        }
        return self::utf8($codepoint);
    }

    private static function skipIgnorable(string $source, int &$offset): void
    {
        $length = strlen($source);
        while ( $offset < $length ) {
            if ( CssSyntaxScanner::isCssWhitespace($source[ $offset ]) ) {
                ++$offset;
                continue;
            }
            if ( '/*' !== substr($source, $offset, 2) ) {
                return;
            }
            $end = strpos($source, '*/', $offset + 2);
            if ( false === $end ) {
                $offset = $length;
                return;
            }
            $offset = $end + 2;
        }
    }

    /** @param list<array<string, mixed>> $compounds @param list<string> $combinators */
    /**
     * @param array<string, array{bool, DOMElement}> $memo Ancestor-walk
     *        results for one selector, keyed by compound index and element
     *        id; each entry holds its element so the id stays unique.
     * @param int $steps Remaining work. A negative value aborts matching,
     *        including when a false result would otherwise satisfy a negation.
     */
    private static function matchesAt(DOMElement $element, array $compounds, array $combinators, int $index, ?CssSelectorMatchCache $cache, array &$memo, int &$steps): bool
    {
        if ( --$steps < 0 || ! self::matchesCompound($element, $compounds[ $index ], $cache, $steps) ) {
            return false;
        }
        if ( 0 === $index ) {
            return true;
        }

        $combinator = $combinators[ $index - 1 ];
        if ( '>' === $combinator ) {
            return $element->parentNode instanceof DOMElement && self::matchesAt($element->parentNode, $compounds, $combinators, $index - 1, $cache, $memo, $steps);
        }
        if ( '+' === $combinator ) {
            $previous = $element->previousElementSibling;
            return null !== $previous && self::matchesAt($previous, $compounds, $combinators, $index - 1, $cache, $memo, $steps);
        }
        if ( '~' === $combinator ) {
            for ( $previous = $element->previousElementSibling; null !== $previous; $previous = $previous->previousElementSibling ) {
                if ( self::matchesAt($previous, $compounds, $combinators, $index - 1, $cache, $memo, $steps) ) {
                    return true;
                }
                if ( $steps < 0 ) return false;
            }
            return false;
        }

        // Whether some ancestor of $element matches compounds[0..index-1]:
        // walk up until an ancestor whose answer is already known, then record
        // the answer for every ancestor visited on the way.
        $visited = array();
        $found = false;
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            $key = ($index - 1) . ':' . spl_object_id($parent);
            if ( isset($memo[ $key ]) ) {
                $found = $memo[ $key ][0];
                break;
            }
            if ( self::matchesAt($parent, $compounds, $combinators, $index - 1, $cache, $memo, $steps) ) {
                $found = true;
                $memo[ $key ] = array( true, $parent );
                break;
            }
            if ( $steps < 0 ) return false;
            $visited[ $key ] = $parent;
        }
        // An ancestor above a visited one answers for it too: true when one
        // matched, false when none did up to the root.
        foreach ( $visited as $key => $node ) {
            $memo[ $key ] = array( $found, $node );
        }
        return $found;
    }

    /** @param array<string, mixed> $compound */
    private static function matchesCompound(DOMElement $element, array $compound, ?CssSelectorMatchCache $cache, int &$steps): bool
    {
        if ( null !== $compound['type'] && 0 !== strcasecmp($element->tagName, $compound['type']) ) {
            return false;
        }
        $actualId = array() !== $compound['ids'] ? (null !== $cache ? ($cache->attribute($element, 'id') ?? '') : $element->getAttribute('id')) : '';
        $classes = null;
        foreach ( $compound['ids'] as $id ) {
            if ( $actualId !== $id ) {
                // An element that stands in for the id's holder carries the id
                // as its editor anchor class (a projected captured dialog whose
                // source panel id stays on the capture's hidden copy).
                $classes ??= $cache?->classTokens($element) ?? (preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($element->getAttribute('class'))) ?: array());
                if ( ! in_array(EngineMarker::editorAnchorClass($id), $classes, true) ) {
                    return false;
                }
            }
        }
        if ( array() !== $compound['classes'] ) {
            $classes ??= $cache?->classTokens($element) ?? (preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($element->getAttribute('class'))) ?: array());
            foreach ( $compound['classes'] as $class ) {
                if ( ! in_array($class, $classes, true) ) {
                    return false;
                }
            }
        }
        foreach ( $compound['attributes'] as $attribute ) {
            if ( ! self::matchesAttribute($element, $attribute, $cache) ) {
                return false;
            }
        }
        foreach ( $compound['not'] as $negated ) {
            $memo = array();
            if ( self::matchesAt($element, $negated['compounds'], $negated['combinators'], count($negated['compounds']) - 1, $cache, $memo, $steps) || $steps < 0 ) {
                return false;
            }
        }
        foreach ( $compound['any'] ?? array() as $group ) {
            if (null !== $cache && isset($group['classPositions'])) {
                $limit = $position = count($group['alternatives']);
                foreach ($classes ??= $cache->classTokens($element) as $class) {
                    $position = min($position, $group['classPositions'][$class] ?? $limit);
                    if (0 === $position) break;
                }
                $steps -= min($position + 1, $limit);
                if ($steps < 0 || $position === $limit) return false;
                continue;
            }
            $matched = false;
            foreach ( $group['alternatives'] as $alternative ) {
                $memo = array();
                if ( self::matchesAt($element, $alternative['compounds'], $alternative['combinators'], count($alternative['compounds']) - 1, $cache, $memo, $steps) ) {
                    $matched = true;
                    break;
                }
                if ( $steps < 0 ) return false;
            }
            if ( ! $matched ) {
                return false;
            }
        }
        foreach ( $compound['has'] ?? array() as $group ) {
            if ( ! self::matchesHasGroup($element, $group, $cache, $steps) ) {
                return false;
            }
        }
        $childIndex = null;
        if ($compound['empty'] ?? false) {
            foreach ($element->childNodes as $child) {
                if ( --$steps < 0 ) return false;
                if ($child instanceof DOMElement || ($child instanceof \DOMText && '' !== $child->textContent)) return false;
            }
        }
        if ( null !== $compound['nth_child'] ) {
            $childIndex = 1;
            for ( $previous = $element->previousElementSibling; null !== $previous; $previous = $previous->previousElementSibling ) {
                if ( --$steps < 0 ) return false;
                ++$childIndex;
            }
        }
        if ( null !== $compound['nth_child'] && ! self::matchesNthExpression($childIndex, $compound['nth_child']) ) {
            return false;
        }
        if (null !== ($compound['nth_type'] ?? null)) {
            $typeIndex = 1;
            for ($previous = $element->previousElementSibling; null !== $previous; $previous = $previous->previousElementSibling) {
                if ( --$steps < 0 ) return false;
                if (strtolower($previous->tagName) === strtolower($element->tagName)) ++$typeIndex;
            }
            if (!self::matchesNthExpression($typeIndex, $compound['nth_type'])) return false;
        }
        if ( ! empty($compound['last_type']) ) {
            for ( $next = $element->nextElementSibling; null !== $next; $next = $next->nextElementSibling ) {
                if ( --$steps < 0 ) return false;
                if ( strtolower($next->tagName) === strtolower($element->tagName) ) return false;
            }
        }
        if ( $compound['first_child'] && null !== $element->previousElementSibling ) {
            return false;
        }
        if ( $compound['last_child'] && null !== $element->nextElementSibling ) {
            return false;
        }
        if ( ($compound['root'] ?? false) && ( null === $element->ownerDocument || $element !== $element->ownerDocument->documentElement ) ) {
            return false;
        }
        return true;
    }

    /**
     * Whether one of the element's `:has()` relationships holds.
     *
     * The argument names other elements — a descendant, child, or sibling —
     * and may constrain a whole chain between them, so each alternative is
     * matched outward from the element: its leading relationship nominates
     * the candidates, and the rest of the chain is walked rightward from
     * them. That direction matters because a relative selector scopes its
     * leftmost compound to the element under test; walking the chain
     * leftward from a rightmost candidate, as negations do, could satisfy
     * `:has(.a .b)` through an `.a` above the element.
     *
     * @param array{alternatives: list<array{compounds: list<array<string, mixed>>, combinators: list<string>, anchor: string}>, specificity: int, subtreeKey?: ?string, directChildren?: bool} $group
     */
    private static function matchesHasGroup(DOMElement $element, array $group, ?CssSelectorMatchCache $cache, int &$steps): bool
    {
        $key = $group['subtreeKey'] ?? null;
        $subtree = null === $key ? null : $cache?->subtreeKey($element, $group['directChildren'] ?? false);
        if (null === $subtree || null === $cache || null === $key) return self::walkHasGroup($element, $group, $cache, $steps);
        $result = $cache->hasResult($key, $subtree);
        if (null !== $result) {
            // Reuse the answer, not its match budget. In particular, a
            // budget failure must not become a successful negation.
            $steps -= $result >> 1;
            return $steps >= 0 && 1 === ($result & 1);
        }
        $before = $steps;
        $matches = self::walkHasGroup($element, $group, $cache, $steps);
        if ($steps >= 0) $cache->storeHasResult($key, $subtree, (($before - $steps) << 1) | (int) $matches);
        return $matches;
    }

    /** @param array{alternatives: list<array{compounds: list<array<string, mixed>>, combinators: list<string>, anchor: string}>} $group */
    private static function walkHasGroup(DOMElement $element, array $group, ?CssSelectorMatchCache $cache, int &$steps): bool
    {
        foreach ( $group['alternatives'] as $alternative ) {
            $compounds = $alternative['compounds'];
            $combinators = $alternative['combinators'];
            $anchor = $alternative['anchor'];
            if ( '+' === $anchor ) {
                $next = $element->nextElementSibling;
                if ( null !== $next && self::matchesRelativeFrom($next, $compounds, $combinators, 0, $cache, $steps) ) {
                    return true;
                }
                if ( $steps < 0 ) return false;
                continue;
            }
            if ( '~' === $anchor ) {
                for ( $next = $element->nextElementSibling; null !== $next; $next = $next->nextElementSibling ) {
                    if ( self::matchesRelativeFrom($next, $compounds, $combinators, 0, $cache, $steps) ) {
                        return true;
                    }
                    if ( $steps < 0 ) return false;
                }
                continue;
            }
            $candidates = '>' === $anchor ? self::childElements($element) : self::descendantElements($element);
            foreach ( $candidates as $candidate ) {
                if ( self::matchesRelativeFrom($candidate, $compounds, $combinators, 0, $cache, $steps) ) {
                    return true;
                }
                if ( $steps < 0 ) return false;
            }
        }
        return false;
    }

    /**
     * Match one compound of a `:has()` argument and continue rightward
     * through the argument's own combinators, away from the anchor element.
     *
     * @param list<array<string, mixed>> $compounds @param list<string> $combinators
     */
    private static function matchesRelativeFrom(DOMElement $element, array $compounds, array $combinators, int $index, ?CssSelectorMatchCache $cache, int &$steps): bool
    {
        if (null !== $cache) ++$cache->relativeChecks;
        if ( --$steps < 0 || ! self::matchesCompound($element, $compounds[ $index ], $cache, $steps) ) {
            return false;
        }
        if ( count($compounds) - 1 === $index ) {
            return true;
        }
        $combinator = $combinators[ $index ];
        if ( '>' === $combinator ) {
            foreach ( self::childElements($element) as $child ) {
                if ( self::matchesRelativeFrom($child, $compounds, $combinators, $index + 1, $cache, $steps) ) {
                    return true;
                }
                if ( $steps < 0 ) return false;
            }
            return false;
        }
        if ( '+' === $combinator ) {
            $next = $element->nextElementSibling;
            return null !== $next && self::matchesRelativeFrom($next, $compounds, $combinators, $index + 1, $cache, $steps);
        }
        if ( '~' === $combinator ) {
            for ( $next = $element->nextElementSibling; null !== $next; $next = $next->nextElementSibling ) {
                if ( self::matchesRelativeFrom($next, $compounds, $combinators, $index + 1, $cache, $steps) ) {
                    return true;
                }
                if ( $steps < 0 ) return false;
            }
            return false;
        }
        foreach ( self::descendantElements($element) as $descendant ) {
            if ( self::matchesRelativeFrom($descendant, $compounds, $combinators, $index + 1, $cache, $steps) ) {
                return true;
            }
            if ( $steps < 0 ) return false;
        }
        return false;
    }

    /** @return iterable<DOMElement> */
    private static function childElements(DOMElement $element): iterable
    {
        for ( $child = $element->firstElementChild; null !== $child; $child = $child->nextElementSibling ) {
            yield $child;
        }
    }

    /** @return iterable<DOMElement> */
    private static function descendantElements(DOMElement $element): iterable
    {
        $node = $element->firstElementChild;
        while ( $node instanceof DOMElement ) {
            yield $node;
            if ( null !== $node->firstElementChild ) {
                $node = $node->firstElementChild;
                continue;
            }
            while ( $node !== $element && $node instanceof DOMElement && null === $node->nextElementSibling ) {
                $node = $node->parentNode;
            }
            $node = $node === $element || !$node instanceof DOMElement ? null : $node->nextElementSibling;
        }
    }

    /** @param array{name: string, operator: string|null, value: string|null, flag: string|null} $attribute */
    private static function matchesAttribute(DOMElement $element, array $attribute, ?CssSelectorMatchCache $cache): bool
    {
        if ( null !== $cache ) {
            $actual = $cache->attribute($element, $attribute['name']);
            if ( null === $actual ) {
                return false;
            }
        } elseif ( ! $element->hasAttribute($attribute['name']) ) {
            return false;
        } else {
            $actual = $element->getAttribute($attribute['name']);
        }
        if ( null === $attribute['operator'] ) {
            return true;
        }

        $expected = (string) $attribute['value'];
        $flag = $attribute['flag'] ?? ( isset(self::CASE_INSENSITIVE_ATTRIBUTES[ strtolower($attribute['name']) ]) ? 'i' : null );
        if ( 'i' === $flag ) {
            $actual = strtolower($actual);
            $expected = strtolower($expected);
        }
        return match ( $attribute['operator'] ) {
            '=' => $actual === $expected,
            '~=' => in_array($expected, preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($actual)) ?: array(), true),
            '|=' => $actual === $expected || str_starts_with($actual, $expected . '-'),
            '^=' => '' !== $expected && str_starts_with($actual, $expected),
            '$=' => '' !== $expected && str_ends_with($actual, $expected),
            '*=' => '' !== $expected && str_contains($actual, $expected),
        };
    }


    private static function isIdentifierStartCharacter(string $character): bool
    {
        return ctype_alpha($character) || '_' === $character || ('' !== $character && ord($character) >= 0x80);
    }

    private static function isIdentifierCharacter(string $character): bool
    {
        return self::isIdentifierStartCharacter($character) || ctype_digit($character) || '-' === $character;
    }

    private static function utf8(int $codepoint): string
    {
        if ( $codepoint <= 0x7f ) {
            return chr($codepoint);
        }
        if ( $codepoint <= 0x7ff ) {
            return chr(0xc0 | ($codepoint >> 6)) . chr(0x80 | ($codepoint & 0x3f));
        }
        if ( $codepoint <= 0xffff ) {
            return chr(0xe0 | ($codepoint >> 12)) . chr(0x80 | (($codepoint >> 6) & 0x3f)) . chr(0x80 | ($codepoint & 0x3f));
        }
        return chr(0xf0 | ($codepoint >> 18)) . chr(0x80 | (($codepoint >> 12) & 0x3f)) . chr(0x80 | (($codepoint >> 6) & 0x3f)) . chr(0x80 | ($codepoint & 0x3f));
    }

    /** @return array{supported: false, reason: string, compounds: list<array<string, mixed>>, combinators: list<string>, type_spans: list<array{start: int, end: int, name: string, compound: int}>, rightmost_compound_span: null, pseudo_state_suffix_span: null, rightmost_rewrite_end: null} */
    private static function unsupported(string $reason): array
    {
        return array( 'supported' => false, 'reason' => $reason, 'compounds' => array(), 'combinators' => array(), 'type_spans' => array(), 'rightmost_compound_span' => null, 'pseudo_state_suffix_span' => null, 'rightmost_rewrite_end' => null );
    }
}
