<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use function count;
use function in_array;
use function strlen;

/** Internal byte scanner shared by CSS source-preserving primitives. */
final class CssSyntaxScanner
{
    /**
     * A whole string, comment or balanced group, read as one unit by a regular
     * expression. What the scanner treats specially (an escape, an unquoted
     * `url(` body, an unclosed or crossed group) does not match and is still
     * read unit by unit.
     */
    public const WHOLE_GROUP = '(?:"[^"\\\\]*+"|\'[^\'\\\\]*+\'|/\*[^*]*+\*++(?:[^/*][^*]*+\*++)*+/'
        . '|(?<g>(?<![uU][rR][lL])\((?<i>[^\\\\"\'/()[\]]++|"[^"\\\\]*+"|\'[^\'\\\\]*+\'|/\*[^*]*+\*++(?:[^/*][^*]*+\*++)*+/|/(?!\*)|(?&g))*+\)|\[(?&i)*+\]))';

    /** Whole strings, comments and balanced groups at top level, with the inert text between them. */
    public const OPAQUE_RUN = '~\G(?:' . self::WHOLE_GROUP . '|/(?!\*)|[^\\\\"\'/()[\]{};]++)++~';

    /** The rest of a block that holds no other block, to its closing brace. */
    public const FLAT_BLOCK = '~\G(?:' . self::WHOLE_GROUP . '|/(?!\*)|[^\\\\"\'/()[\]{}]++)*+}~';

    /** @return array{quote: string, comment: bool, url: bool, parens: int, brackets: int} */
    public static function state(): array
    {
        return array( 'quote' => '', 'comment' => false, 'url' => false, 'parens' => 0, 'brackets' => 0 );
    }

    /**
     * End of the inert byte run starting at $offset, without changing state.
     * The byte at the returned offset still needs consume() (unless at EOF).
     * Callers inspecting delimiters must include them in $stops, including
     * whitespace when relevant. Stops only apply outside comments, strings
     * and unquoted url() bodies, where those bytes can be structure.
     *
     * @param array{quote: string, comment: bool, url: bool, parens: int, brackets: int} $state
     */
    public static function inertEnd(string $value, int $offset, array $state, string $stops = ''): int
    {
        if ( $state['comment'] ) {
            $end = strpos($value, '*/', $offset);
            return false === $end ? strlen($value) : $end;
        }
        if ( $state['url'] ) {
            return $offset + strcspn($value, '\\)', $offset);
        }
        if ( '' !== $state['quote'] ) {
            return $offset + strcspn($value, '\\' . $state['quote'], $offset);
        }
        return $offset + strcspn($value, "\\\"'/()[]" . $stops, $offset);
    }

    /**
     * Consume one CSS lexical unit and return the next byte offset.
     *
     * @param array{quote: string, comment: bool, url: bool, parens: int, brackets: int} $state
     */
    public static function consume(string $value, int $offset, array &$state): ?int
    {
        $character = $value[ $offset ];
        $next      = $value[ $offset + 1 ] ?? '';
        if ( $state['comment'] ) {
            if ( '*' === $character && '/' === $next ) {
                $state['comment'] = false;
                return $offset + 2;
            }
            return $offset + 1;
        }
        if ( $state['url'] ) {
            // An unquoted url() body is one token: comment openers, quotes and
            // `(` inside it are literal bytes, and only an escape or the `)`
            // that closes the token is structure.
            if ( '\\' === $character ) {
                return self::escapeEnd($value, $offset);
            }
            if ( ')' === $character ) {
                $state['url'] = false;
                --$state['parens'];
            }
            return $offset + 1;
        }
        if ( '' !== $state['quote'] ) {
            if ( '\\' === $character ) {
                return self::escapeEnd($value, $offset);
            }
            if ( $character === $state['quote'] ) {
                $state['quote'] = '';
            }
            return $offset + 1;
        }
        if ( '/' === $character && '*' === $next ) {
            $state['comment'] = true;
            return $offset + 2;
        }
        if ( '"' === $character || "'" === $character ) {
            $state['quote'] = $character;
            return $offset + 1;
        }
        if ( '\\' === $character ) {
            return self::escapeEnd($value, $offset);
        }
        if ( '(' === $character ) {
            ++$state['parens'];
            $state['url'] = self::opensUnquotedUrl($value, $offset);
        } elseif ( ')' === $character ) {
            if ( 0 === $state['parens'] ) {
                return null;
            }
            --$state['parens'];
        } elseif ( '[' === $character ) {
            ++$state['brackets'];
        } elseif ( ']' === $character ) {
            if ( 0 === $state['brackets'] ) {
                return null;
            }
            --$state['brackets'];
        }
        return $offset + 1;
    }

    /**
     * Whether the `(` at $open starts an unquoted `url(` token. Per CSS Syntax
     * the `url` identifier must stand alone (`myurl(` is an ordinary function)
     * and the first non-whitespace byte after `(` must not be a quote, which
     * would make it a `url()` function holding a string.
     */
    private static function opensUnquotedUrl(string $value, int $open): bool
    {
        if ( $open < 3 || 0 !== substr_compare($value, 'url', $open - 3, 3, true) ) {
            return false;
        }
        $before = $open > 3 ? $value[ $open - 4 ] : '';
        if ( '' !== $before && ( ctype_alnum($before) || '-' === $before || '_' === $before || '\\' === $before || ord($before) >= 0x80 ) ) {
            return false;
        }
        $length = strlen($value);
        $offset = $open + 1;
        while ( $offset < $length && self::isCssWhitespace($value[ $offset ]) ) {
            ++$offset;
        }
        return $offset >= $length || ( '"' !== $value[ $offset ] && "'" !== $value[ $offset ] );
    }

    /**
     * The value with every comment removed. Comment openers inside strings and
     * unquoted url() bodies are literal and kept. A comment that sat between
     * two name characters leaves one space so the tokens stay apart; any
     * other comment leaves nothing (a comment is not whitespace, so `.a`, a
     * comment and `.b` with no space between form the compound `.a.b`).
     * An unterminated comment runs to
     * the end of the value and is dropped with it. Publication may opt to
     * preserve /*! license banners while dropping build-only annotations.
     */
    public static function withoutComments(string $value, bool $preserveLicenses = false, ?callable $onRemoval = null): string
    {
        if ( ! str_contains($value, '/*') ) {
            return $value;
        }
        $state  = self::state();
        $output = '';
        $length = strlen($value);
        for ( $offset = 0; $offset < $length; ) {
            $end = self::inertEnd($value, $offset, $state);
            if ( $end > $offset ) {
                $output .= substr($value, $offset, $end - $offset);
                $offset = $end;
                continue;
            }
            $next = self::consume($value, $offset, $state);
            if ( null === $next ) {
                return $output . substr($value, $offset);
            }
            if ( $state['comment'] ) {
                $start = $offset;
                $next = self::inertEnd($value, $next, $state);
                if ( $next < $length ) {
                    $next = (int) self::consume($value, $next, $state);
                }
                if ($preserveLicenses && '!' === ($value[$start + 2] ?? '')) {
                    $output .= substr($value, $start, $next - $start);
                    $state['comment'] = false;
                    $offset = $next;
                    continue;
                }
                $before = $start > 0 ? $value[ $start - 1 ] : '';
                $after  = $value[ $next ] ?? '';
                $replacement = self::isNameCharacter($before) && self::isNameCharacter($after) ? ' ' : '';
                if (null !== $onRemoval) $onRemoval($start, $next - $start, $replacement);
                $output .= $replacement;
                $state['comment'] = false;
                $offset = $next;
                continue;
            }
            $output .= substr($value, $offset, $next - $offset);
            $offset = $next;
        }

        return $output;
    }

    private static function isNameCharacter(string $character): bool
    {
        return '' !== $character && ( ctype_alnum($character) || '-' === $character || '_' === $character || ord($character) >= 0x80 );
    }

    /**
     * The stylesheet with whitespace that separates no tokens removed: each
     * run collapses to one space, and none is kept beside `{`, `}`, `;` or
     * `,`, after `:` or `(`, or before `)`, and a block's last `;` goes.
     * Strings, comments, unquoted url()
     * bodies and escapes (including an escaped delimiter such as `\,` or
     * an escape's terminating space) are kept byte for byte, so every
     * selector, value and descendant combinator is unchanged. `--x: ;` keeps
     * its space. Malformed input is returned unchanged.
     */
    public static function withoutRedundantWhitespace(string $value): string
    {
        $state     = self::state();
        $output    = '';
        $length    = strlen($value);
        $pending   = false;
        // The structural delimiter last emitted, or '' after any other unit.
        $delimiter = '{';
        for ( $offset = 0; $offset < $length; ) {
            $inert = $state['comment'] || $state['url'] || '' !== $state['quote'];
            $character = $value[ $offset ];
            if ( ! $inert && self::isCssWhitespace($character) ) {
                $pending = true;
                ++$offset;
                continue;
            }
            if ( $pending ) {
                $tight = in_array($delimiter, array( '{', '}', ';', ',', ':', '(' ), true)
                    || in_array($character, array( '{', '}', ';', ',', ')' ), true);
                if ( ! $tight || ( ':' === $delimiter && ( ';' === $character || '}' === $character ) ) ) {
                    $output .= ' ';
                }
                $pending = false;
            }
            // Copy ordinary bytes in runs. Only lexical transitions,
            // whitespace and delimiters can change the compactor state.
            $end = self::inertEnd($value, $offset, $state, " \t\r\n\f{};,:()");
            if ( $end > $offset ) {
                $output .= substr($value, $offset, $end - $offset);
                $delimiter = '';
                $offset = $end;
                continue;
            }
            // A block's last declaration needs no terminating `;`.
            if ( ! $inert && '}' === $character && ';' === $delimiter ) {
                $output = substr($output, 0, -1);
            }
            $next = self::consume($value, $offset, $state);
            if ( null === $next ) {
                return $value;
            }
            $delimiter = ! $inert && $next === $offset + 1 && '' === $state['quote'] && ! $state['comment'] && false !== strpos('{};,:()', $character) ? $character : '';
            $output .= substr($value, $offset, $next - $offset);
            $offset = $next;
        }
        return self::isComplete($state) && ! $state['comment'] && '' === $state['quote'] ? $output : $value;
    }

    public static function isCssWhitespace(string $character): bool
    {
        return " " === $character || "\t" === $character || "\n" === $character || "\r" === $character || "\f" === $character;
    }

    /**
     * Offset of the `}` closing the block opened at $open, or null when the
     * block never closes.
     *
     * Every caller that needs block structure was counting braces itself, and
     * each copy missed something: a brace inside a quoted value, inside a
     * comment, or — the one that bites on Tailwind output — inside an escaped
     * identifier such as `.a\{b` or `.w-\[calc\(100\%\)\]`. Consuming through
     * this scanner is what makes those not count as structure.
     */
    public static function matchingBrace(string $value, int $open): ?int
    {
        if ( '{' !== ($value[ $open ] ?? '') ) {
            return null;
        }

        $length = strlen($value);
        $state = self::state();
        $depth = 0;
        $offset = $open;

        while ( $offset < $length ) {
            $offset = self::inertEnd($value, $offset, $state, '{}');
            if ( $offset >= $length ) break;
            if ( self::isTopLevel($state) ) {
                if ( '{' === $value[ $offset ] ) {
                    ++$depth;
                    ++$offset;
                    continue;
                }
                if ( '}' === $value[ $offset ] ) {
                    if ( 0 === --$depth ) {
                        return $offset;
                    }
                    ++$offset;
                    continue;
                }
            }
            $offset = self::consume($value, $offset, $state) ?? ( $offset + 1 );
        }

        return null;
    }

    /**
     * Whether the value is plain text and whole groups from start to end. A
     * value with an escape or an unquoted `url(` is not proven balanced here.
     */
    public static function isBalanced(string $value): bool
    {
        return strlen($value) === strcspn($value, "\\\"'/()[]")
            || 1 === preg_match('~^(?:[^\\\\"\'/()[\]]++|/(?!\*)|' . self::WHOLE_GROUP . ')*+$~D', $value);
    }

    /** Offset of the last byte of the whole group at $open, or null when the scanner has to read it unit by unit. */
    public static function wholeGroupEnd(string $value, int $open): ?int
    {
        return 1 === preg_match('~\G' . self::WHOLE_GROUP . '~', $value, $group, 0, $open) ? $open + strlen($group[0]) - 1 : null;
    }

    /**
     * Offset of the `)`, `]` or quote closing the group opened at $open, or
     * null when it never closes. Strings, comments, escapes and unquoted
     * `url()` bodies are consumed as tokens, so `[title="a)"]`, `.w-\(` and
     * `var(--a, ")")` close where the browser closes them. Bytes that cannot
     * change the state are skipped a run at a time, as matchingBrace() does.
     */
    public static function matchingClose(string $value, int $open): ?int
    {
        $end = self::wholeGroupEnd($value, $open);
        if ( null !== $end ) {
            return $end;
        }
        $state = self::state();
        $length = strlen($value);
        for ( $offset = $open; $offset < $length; ) {
            $next = self::consume($value, $offset, $state);
            if ( null === $next ) {
                return null;
            }
            if ( self::isTopLevel($state) ) {
                return $next - 1;
            }
            $offset = self::inertEnd($value, $next, $state);
        }

        return null;
    }

    /**
     * The stylesheet as CSS Syntax reads it to its end, written so that
     * nothing is left open.
     *
     * The end of a stylesheet closes an unterminated comment, string, function
     * or block, so `.a{opacity:0;` as a whole `<style>` is a complete rule.
     * A top-level style rule whose prelude reaches the end without a block is
     * a parse error and is dropped. Joined to a following sheet, either would
     * otherwise swallow every rule after it.
     */
    public static function closedAtEnd(string $css): string
    {
        // Each stage joins the same few sheets, nearly all already closed.
        static $closed = array();
        $key = hash('xxh128', $css, true);
        if ( isset($closed[ $key ]) ) return $css;
        $result = self::closeAtEnd($css);
        if ( $result === $css ) {
            if ( count($closed) >= 4096 ) $closed = array();
            $closed[ $key ] = true;
        }
        return $result;
    }

    /** Stylesheets read to their end, not counting ones known to be closed. */
    public static int $sheetsReadToEnd = 0;

    private static function closeAtEnd(string $css): string
    {
        ++self::$sheetsReadToEnd;
        $length = strlen($css);
        $state = self::state();
        $atTop = true;
        $blocks = 0;
        $statement = 0;
        for ( $offset = 0; $offset < $length; ) {
            // Whole groups and blocks without another block leave nothing
            // open, so they are passed in one step.
            $offset = self::inertEnd($css, $offset, $state, '{};');
            if ( $offset >= $length ) break;
            $character = $css[ $offset ];
            if ( $atTop && '{' !== $character && '}' !== $character && ';' !== $character && 1 === preg_match(self::OPAQUE_RUN, $css, $run, 0, $offset) ) {
                $offset += strlen($run[0]);
                continue;
            }
            if ( $atTop && ( '{' === $character || '}' === $character || ';' === $character ) ) {
                if ( '{' === $character && 1 === preg_match(self::FLAT_BLOCK, $css, $block, 0, $offset + 1) ) {
                    $offset += 1 + strlen($block[0]);
                    if ( 0 === $blocks ) $statement = $offset;
                    continue;
                }
                if ( ';' !== $character ) $blocks = max(0, $blocks + ( '{' === $character ? 1 : -1 ));
                if ( 0 === $blocks && '{' !== $character ) $statement = $offset + 1;
                ++$offset;
                continue;
            }
            $offset = self::consume($css, $offset, $state) ?? ( $offset + 1 );
            $atTop = self::isTopLevel($state);
        }
        if ( 0 === $blocks ) {
            $rest = trim(self::withoutComments(substr($css, $statement)));
            if ( '' !== $rest && '@' !== $rest[0] ) return substr($css, 0, $statement);
        }
        if ( $state['comment'] ) return $css . '*/' . str_repeat('}', $blocks);

        return $css . $state['quote'] . str_repeat(')', max(0, $state['parens'])) . str_repeat(']', max(0, $state['brackets'])) . str_repeat('}', $blocks);
    }

    /** @param array{quote: string, comment: bool, url: bool, parens: int, brackets: int} $state */
    public static function isTopLevel(array $state): bool
    {
        return '' === $state['quote'] && ! $state['comment'] && 0 === $state['parens'] && 0 === $state['brackets'];
    }

    /** @param array{quote: string, comment: bool, url: bool, parens: int, brackets: int} $state */
    public static function isComplete(array $state): bool
    {
        return self::isTopLevel($state);
    }

    /** Consume a CSS escape beginning at the supplied backslash. */
    public static function escapeEnd(string $value, int $offset): ?int
    {
        if ( '\\' !== ($value[ $offset ] ?? '') ) {
            return null;
        }
        return self::consumeEscape($value, $offset);
    }

    private static function consumeEscape(string $value, int $offset): ?int
    {
        $length = strlen($value);
        $offset++;
        if ( $offset >= $length ) {
            return null;
        }
        if ( ! ctype_xdigit($value[ $offset ]) ) {
            if ( "\r" === $value[ $offset ] && "\n" === ($value[ $offset + 1 ] ?? '') ) {
                return $offset + 2;
            }
            return $offset + 1;
        }
        $end = $offset;
        while ( $end < $length && $end < $offset + 6 && ctype_xdigit($value[ $end ]) ) {
            ++$end;
        }
        if ( $end < $length && self::isCssWhitespace($value[ $end ]) ) {
            return "\r" === $value[ $end ] && "\n" === ($value[ $end + 1 ] ?? '') ? $end + 2 : $end + 1;
        }
        return $end;
    }
}
