<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/** Serialize identifiers for CSS selectors (CSSOM serialize-an-identifier, ASCII). */
final class CssIdent
{
    public static function escape(string $ident): string
    {
        // Most identifiers need no escaping: name characters only, not opening
        // with a digit or with a hyphen and a digit. Return those unchanged
        // without the per-character scan below.
        if ( 1 === preg_match('/^(?!-?[0-9])[A-Za-z0-9_-]+$/D', $ident) ) {
            return $ident;
        }

        $escaped = '';
        $length = strlen($ident);
        for ( $offset = 0; $offset < $length; $offset++ ) {
            $ord = ord($ident[ $offset ]);
            $leadingDigit = ( 0 === $offset && $ord >= 0x30 && $ord <= 0x39 )
                || ( 1 === $offset && $ord >= 0x30 && $ord <= 0x39 && '-' === ( $ident[0] ?? '' ) );
            if ( 0 === $ord ) {
                $escaped .= "\u{FFFD}";
                continue;
            }
            if ( $leadingDigit || ( $ord >= 0x01 && $ord <= 0x1f ) || 0x7f === $ord ) {
                $escaped .= '\\' . dechex($ord) . ' ';
                continue;
            }
            if ( 1 === preg_match('/[A-Za-z0-9_-]/', $ident[ $offset ]) ) {
                $escaped .= $ident[ $offset ];
                continue;
            }
            $escaped .= '\\' . $ident[ $offset ];
        }

        return $escaped;
    }

    /** Decode CSS escapes in an identifier or string (`hover\:bg-primary\/90` names `hover:bg-primary/90`). */
    public static function unescape(string $value): string
    {
        if ( ! str_contains($value, '\\') ) {
            return $value;
        }

        return preg_replace_callback('/\\\\(?:([0-9a-fA-F]{1,6})(?:\r\n|\s)?|\r\n|[\r\n\f]|(.))/s', static function (array $match): string {
            if ( '' === ($match[1] ?? '') ) {
                // An escaped line break continues a string and adds nothing.
                return $match[2] ?? '';
            }
            $code = (int) hexdec($match[1]);
            return 0 === $code || $code > 0x10FFFF || ( $code >= 0xD800 && $code <= 0xDFFF ) ? "\u{FFFD}" : (string) mb_chr($code, 'UTF-8');
        }, $value) ?? $value;
    }

    /** @param list<string> $classNames */
    public static function compoundClassSelector(array $classNames): string
    {
        $selector = '';
        foreach ( $classNames as $className ) {
            if ( '' !== $className ) {
                $selector .= '.' . self::escape($className);
            }
        }

        return $selector;
    }

    public static function classSelectorRegex(string $className, string $delimiter = '/'): string
    {
        $unescaped = preg_quote($className, $delimiter);
        $escaped = preg_quote(self::escape($className), $delimiter);
        if ( $unescaped === $escaped ) {
            return '\.' . $unescaped;
        }

        return '\.(?:' . $unescaped . '|' . $escaped . ')';
    }
}
