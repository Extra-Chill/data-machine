<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use function count;
use function strlen;

/**
 * Bounded, source-preserving CSS rule analysis for consumers that need declared
 * cascade facts without implementing a second stylesheet parser.
 */
final class CssRuleAnalyzer
{
    private const LEGACY_GAP_NAMES = array( 'grid-gap' => 'gap', 'grid-row-gap' => 'row-gap', 'grid-column-gap' => 'column-gap' );

    private ?CssRuleTreeCache $ruleTrees = null;

    /** @return array<string, true> Id selectors, independent of declaration values. */
    public static function referencedIds(string $css): array
    {
        $ids = array();
        $tree = CssRuleTreeCache::parse($css);
        for ($offset = 0; null !== ($boundary = $tree->nextBoundary($offset));) {
            if (';' === $css[$boundary]) { $offset = $boundary + 1; continue; }
            $end = $tree->blockEnd($boundary);
            if (null === $end) break;
            $prelude = trim(CssSyntaxScanner::withoutComments(substr($css, $offset, $boundary - $offset)));
            if (preg_match('/^@(media|supports|container|layer|scope|starting-style)\b/i', $prelude)) {
                $ids += self::referencedIds(substr($css, $boundary + 1, $end - $boundary - 1));
            }
            if (!str_starts_with($prelude, '@')) {
                foreach (CssSelectorMatcher::referencedIds($prelude) as $id) $ids[$id] = true;
            }
            $offset = $end + 1;
        }
        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $stylesheets
     * @param list<string> $properties
     * @param callable(array<string, mixed>, string): bool|null $retainSelector Called with the parsed selector and its source text, so a retention filter can memoize matches per selector without re-deriving a key.
     * @param int|null $maxScannedSelectors Work budget for selectors accepted by the retention filter; rejected selectors are bounded by stylesheet bytes instead.
     * @param callable(list<array{name: string, value: string}>): bool|null $keepRule Called with a rule's declarations. A rule it turns down still takes its place in the order and the limits, but its parsed selectors are not returned.
     * @return array{rules: list<array<string, mixed>>, diagnostics: list<string>, truncated: bool}
     */
    public function analyze(array $stylesheets, string $inlineCss, array $properties, int $maxCssBytes, int $maxRules, int $maxSelectors, int $maxConditionDepth, ?callable $retainSelector = null, ?int $maxScannedSelectors = null, ?callable $keepRule = null): array
    {
        $result = array( 'rules' => array(), 'diagnostics' => array(), 'truncated' => false );
        $counters = array( 'order' => 0, 'retained' => 0, 'scanned' => 0, 'max_scanned' => $maxScannedSelectors ?? $maxSelectors );
        ++self::$analyses;
        $named = array_fill_keys($properties, true);

        foreach ( $stylesheets as $sheet ) {
            // cascade_content is the sheet with its @imports expanded where they occur.
            $css = (string) ( $sheet['cascade_content'] ?? $sheet['content'] ?? '' );
            $path = (string) ( $sheet['source_path'] ?? $sheet['path'] ?? '' );
            $stream = $this->stylesheetStream($css, $path, $this->linkCondition($sheet), $maxCssBytes, $maxConditionDepth);
            if ( ! $this->replay($stream, $path, (string) ( $sheet['source_hash'] ?? '' ), $named, $maxRules, $maxSelectors, $retainSelector, $result, $counters, $sheet['capture_devices'] ?? array(), $keepRule) ) {
                break;
            }
        }

        if ( array() === $stylesheets && '' !== trim($inlineCss) ) {
            $stream = $this->stylesheetStream($inlineCss, 'inline-style', null, $maxCssBytes, $maxConditionDepth);
            $this->replay($stream, 'inline-style', hash('sha256', $inlineCss), $named, $maxRules, $maxSelectors, $retainSelector, $result, $counters);
        }

        $result['diagnostics'] = array_values(array_unique($result['diagnostics']));
        return $result;
    }

    /**
     * Parsed stylesheets shared by every analysis in the process. A page asks
     * the same questions of the same stylesheets once per form, widget, and
     * pass; only the selector retention and limits differ between callers.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private static array $streams = array();
    /**
     * The cache is bounded by the selector entries it holds, not by stream
     * count: one page can need hundreds of small streams (stylesheets times
     * property lists), while a few huge stylesheets must still evict. 100k
     * entries accommodates large pages without retaining unbounded streams.
     */
    private const STREAM_CACHE_ENTRY_BUDGET = 100000;
    /**
     * Entries do not bound bytes: a projected stylesheet's selectors can be
     * long marker lists whose parsed form is many times their text, and one
     * stream per route copy of a shared sheet then retained hundreds of
     * megabytes. The streams' serialized size bounds the cache too. Their
     * nested entries take about twice that size in heap: a 32 MiB budget
     * held about 66 MB of a device-selected capture's 512 MB import (#8039).
     * A stylesheet over this budget with its parsed selectors is cached
     * without them when that fits: walking it again for every analysis costs
     * far more than parsing the selectors an analysis reads.
     */
    private const STREAM_CACHE_BYTE_BUDGET = 8388608;
    private static int $streamEntries = 0;
    private static int $streamBytes = 0;
    /** @var array<string, int> */
    private static array $streamSizes = array();
    /**
     * The analysis that last read each stream. Analyses read a page's sheets
     * in the same order every time, so evicting the oldest stream for the
     * next one would drop each stream just before it is asked for again: a
     * page whose streams barely exceed the budget would walk all of them on
     * every analysis. A stream the previous analysis read therefore stays,
     * and the one that does not fit beside such streams is not retained.
     *
     * @var array<string, int>
     */
    private static array $streamReads = array();
    private static int $analyses = 0;
    private static int $stylesheetWalks = 0;
    private static int $streamedRules = 0;

    /** Selector entries streamed on cache misses, observable independently of timing. */
    public static function streamedRules(): int
    {
        return self::$streamedRules;
    }

    /** Number of stylesheet walks performed since process start; observable for tests. */
    public static function stylesheetWalks(): int
    {
        return self::$stylesheetWalks;
    }

    /**
     * The retention-independent analysis of one stylesheet: its style rules
     * with all selectors and declarations, and their diagnostics, in source
     * order. Each rule records where its condition or layer block ends, so a
     * replay that reaches a limit can leave that block exactly as the walk
     * would have.
     *
     * @return list<array<string, mixed>>
     */
    private function stylesheetStream(string $css, string $path, ?array $condition, int $maxCssBytes, int $maxConditionDepth): array
    {
        $key = hash('xxh128', $css) . "\0" . serialize(array( $path, $condition, $maxCssBytes, $maxConditionDepth ));
        if ( isset(self::$streams[ $key ]) ) {
            $stream = self::$streams[ $key ];
            unset(self::$streams[ $key ]);
            self::$streamReads[ $key ] = self::$analyses;
            return self::$streams[ $key ] = $stream;
        }
        ++self::$stylesheetWalks;
        $walk = new CssStylesheetWalk($this->ruleTrees ??= new CssRuleTreeCache(), $path, array('*'), $maxCssBytes, $maxConditionDepth, self::STREAM_CACHE_BYTE_BUDGET);
        $stream = $walk->stream($css, $condition);
        $entries = self::entryCount($stream);
        self::$streamedRules += self::entryCount(array_filter($stream, static fn (array $entry): bool => isset($entry['selectors'])));
        $bytes = $walk->bytes();
        if ( $entries > self::STREAM_CACHE_ENTRY_BUDGET || $bytes > self::STREAM_CACHE_BYTE_BUDGET ) {
            return $stream;
        }
        while ( self::$streamEntries + $entries > self::STREAM_CACHE_ENTRY_BUDGET || self::$streamBytes + $bytes > self::STREAM_CACHE_BYTE_BUDGET ) {
            $oldest = (string) array_key_first(self::$streams);
            if ( self::$streamReads[ $oldest ] >= self::$analyses - 1 ) {
                return $stream;
            }
            self::$streamEntries -= self::entryCount(self::$streams[ $oldest ]);
            self::$streamBytes   -= self::$streamSizes[ $oldest ];
            unset(self::$streams[ $oldest ], self::$streamSizes[ $oldest ], self::$streamReads[ $oldest ]);
        }
        self::$streamEntries         += $entries;
        self::$streamBytes           += $bytes;
        self::$streamSizes[ $key ]    = $bytes;
        self::$streamReads[ $key ]    = self::$analyses;
        return self::$streams[ $key ] = $stream;
    }

    /**
     * What the entry budget counts: each selector and each diagnostic.
     *
     * @param list<array<string, mixed>> $stream
     */
    private static function entryCount(array $stream): int
    {
        return array_sum(array_map(static fn (array $entry): int => count($entry['selectors'] ?? array( $entry )), $stream));
    }

    /**
     * Apply one caller's retention and limits to a stylesheet stream.
     *
     * @param list<array<string, mixed>> $stream
     * @param array<string, true> $named Selected property names; see {@see named()}.
     * @param array{rules: list<array<string, mixed>>, diagnostics: list<string>, truncated: bool} $result
     * @param array{order: int, retained: int, scanned: int, max_scanned: int} $counters
     * @param list<string> $captureDevices Captured devices the sheet is limited to, empty when it applies to all.
     * @return bool False once the selector scan limit stops the analysis.
     */
    private function replay(array $stream, string $path, string $hash, array $named, int $maxRules, int $maxSelectors, ?callable $retainSelector, array &$result, array &$counters, array $captureDevices = array(), ?callable $keepRule = null): bool
    {
        for ( $index = 0, $count = count($stream); $index < $count; ) {
            $entry = $stream[ $index ];
            if ( isset($entry['diagnostic']) ) {
                $result['diagnostics'][] = $entry['diagnostic'];
                $result['truncated'] = $result['truncated'] || $entry['truncated'];
                ++$index;
                continue;
            }
            ++$index;
            $declarations = self::named($entry['declarations'], $named);
            if ( array() === $declarations ) {
                continue;
            }
            $kept = null === $keepRule || $keepRule($declarations);
            foreach ( $entry['selectors'] as $selector ) {
                // Unrelated rules must not exhaust a consumer's cascade budget.
                // Parsing the full stream remains bounded by maxCssBytes.
                $parsed = $kept || null !== $retainSelector ? $selector['parsed_selector'] ?? CssSelectorMatcher::parse($selector['selector']) : null;
                if ( null !== $retainSelector && ! $retainSelector($parsed, $selector['selector']) ) {
                    continue;
                }
                if ( ++$counters['scanned'] > $counters['max_scanned'] ) {
                    $result['truncated'] = true;
                    $result['diagnostics'][] = 'css_selector_scan_limit';
                    return false;
                }
                if ( $counters['retained'] >= $maxSelectors || count($result['rules']) >= $maxRules ) {
                    $result['truncated'] = true;
                    $result['diagnostics'][] = 'css_rule_or_selector_limit';
                    $index = $entry['block_end'];
                    break;
                }
                ++$counters['retained'];
                if ( ! $kept ) {
                    ++$counters['order'];
                    continue;
                }
                $result['rules'][] = array(
                    'selector' => $selector['selector'],
                    'parsed_selector' => $parsed,
                    'declarations' => $declarations,
                    'condition' => $entry['condition'],
                    'layer' => $entry['layer'],
                    'path' => $path,
                    'hash' => $hash,
                    'order' => $counters['order']++,
                    'specificity' => $selector['specificity'],
                ) + ( array() === $captureDevices ? array() : array( 'capture_devices' => $captureDevices ) );
            }
        }
        return true;
    }

    /** @param array<string, mixed> $sheet */
    private function linkCondition(array $sheet): ?array
    {
        // `media="all"` matches every medium, so it gates nothing.
        $media = trim((string) ($sheet['media'] ?? ''));
        return '' === $media || 'all' === strtolower($media) ? null : array( 'kind' => 'media', 'query' => $media );
    }

    /**
     * Name/value pairs of a declaration list (a rule body or a `style`
     * attribute) in source order. `;` splits only at top level, outside
     * strings, comments and functions; a segment without `:` is skipped.
     * Rules nested in the body are not its declarations and are skipped.
     * Names are trimmed and lowercased, except case-sensitive custom
     * properties; values are trimmed. A declaration only old Internet Explorer
     * reads is skipped, as browsers drop it.
     *
     * @return list<array{name: string, value: string}>
     */
    public static function declarationList(string $css): array
    {
        if ( str_contains($css, '{') ) {
            $tree = CssRuleTreeCache::parse($css);
            if ( $tree->recoverable ) {
                $css = $tree->declarationText();
            }
        }
        $declarations = array();
        foreach ( CssValueSplitter::splitTopLevel($css, array( ';' )) as $declaration ) {
            $colon = strpos($declaration, ':');
            if ( false === $colon ) {
                continue;
            }
            $name = trim(substr($declaration, 0, $colon));
            $name = str_starts_with($name, '--') ? $name : strtolower($name);
            $value = trim(substr($declaration, $colon + 1));
            if ( str_contains($value, '\\') && self::isInternetExplorerHack($name, $value) ) {
                continue;
            }
            $declarations[] = array( 'name' => $name, 'value' => $value );
        }
        return $declarations;
    }

    /**
     * Whether the value ends in the `\9` or `\0` suffix (`width:auto\9`) that
     * only old Internet Explorer ignored. The escape is part of the last token,
     * so every other browser reads an unknown keyword or unit and drops the
     * declaration. Properties that take an author-defined name accept any
     * identifier, and a value with `var()` always parses; those are kept.
     */
    private static function isInternetExplorerHack(string $name, string $value): bool
    {
        return 1 === preg_match('~\\\\[09]/?\s*(?:!\s*important\s*)?$~i', $value)
            && 1 !== preg_match('/^(?:--|font(?:-family)?$|(?:-\w+-)?(?:animation|transition)|counter-|grid|list-style|will-change$|container|page$)|-name$/', $name)
            && ! str_contains(strtolower($value), 'var(');
    }

    /**
     * Every `--name: value` custom-property declaration in `$css`, in source
     * order with values trimmed. Reads a rule body or a whole stylesheet.
     * Declarations split only at top-level `;`, `{` and `}`, so a value keeps
     * the `;` inside a string or function such as a `data:` URI.
     *
     * @return list<array{name: string, value: string}>
     */
    public static function customProperties(string $css): array
    {
        if ( ! str_contains($css, '--') ) {
            return array();
        }
        $properties = array();
        foreach ( CssValueSplitter::splitTopLevel(CssSyntaxScanner::withoutComments($css), array( ';', '{', '}' )) as $declaration ) {
            if ( 1 === preg_match('/^(--[A-Za-z0-9_-]+)\s*:\s*(.*)$/s', $declaration, $match) && '' !== trim($match[2]) ) {
                $properties[] = array( 'name' => $match[1], 'value' => trim($match[2]) );
            }
        }
        return $properties;
    }

    /**
     * The declarations of `$body` named in `$properties`, values with
     * whitespace collapsed. Properties may include '*' for every declaration
     * and '--*' for every custom property. An unterminated string, comment or
     * function makes the whole list unreadable.
     *
     * @param list<string> $properties
     * @return list<array{name: string, value: string}>
     */
    public static function declarations(string $body, array $properties): array
    {
        if ( ! self::isComplete($body) ) {
            return array();
        }
        $declarations = array();
        foreach ( self::named(self::declarationList($body), array_fill_keys($properties, true)) as [ 'name' => $name, 'value' => $value ] ) {
            if ( '' !== $value ) {
                $declarations[] = array( 'name' => $name, 'value' => preg_replace('/\s+/', ' ', $value) ?? $value );
            }
        }
        return $declarations;
    }

    /**
     * The declarations a property list selects, in source order. CSS parses
     * the legacy `grid-*gap` names as aliases, so a list that names only the
     * modern property selects both spellings under that name.
     *
     * @param list<array{name: string, value: string}> $declarations
     * @param array<string, true> $properties The list's names as keys.
     * @return list<array{name: string, value: string}>
     */
    private static function named(array $declarations, array $properties): array
    {
        if ( isset($properties['*']) ) {
            return $declarations;
        }
        $custom = isset($properties['--*']);
        $named = array();
        foreach ( $declarations as $declaration ) {
            if ( ! isset($properties[$declaration['name']]) ) {
                $declaration['name'] = self::LEGACY_GAP_NAMES[$declaration['name']] ?? $declaration['name'];
            }
            if ( isset($properties[$declaration['name']]) || ( $custom && str_starts_with($declaration['name'], '--') ) ) {
                $named[] = $declaration;
            }
        }
        return $named;
    }

    private static function isComplete(string $css): bool
    {
        if ( CssSyntaxScanner::isBalanced($css) ) return true;
        $state = CssSyntaxScanner::state();
        for ( $offset = 0, $length = strlen($css); $offset < $length; ) {
            $offset = CssSyntaxScanner::inertEnd($css, $offset, $state);
            if ( $offset >= $length ) break;
            $next = CssSyntaxScanner::consume($css, $offset, $state);
            if ( null === $next ) {
                return false;
            }
            $offset = $next;
        }
        return CssSyntaxScanner::isComplete($state);
    }
}
