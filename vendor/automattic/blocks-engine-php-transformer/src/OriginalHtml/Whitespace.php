<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

/** White space as browsers' scripts see it: a no-break space counts, so `&nbsp;` alone is no text. */
final class Whitespace
{
    public const CHARACTERS = '[\s\p{Z}\x{FEFF}]';

    public static function trim(string $text): string
    {
        return (string) preg_replace('/^' . self::CHARACTERS . '+|' . self::CHARACTERS . '+$/u', '', $text);
    }

    public static function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /** @return array{string,string,string} Leading space, text, trailing space. */
    public static function split(string $text): array
    {
        preg_match('/^' . self::CHARACTERS . '*/u', $text, $before);
        $rest = substr($text, strlen($before[0] ?? ''));
        preg_match('/' . self::CHARACTERS . '*$/u', $rest, $after);
        $tail = $after[0] ?? '';

        return array($before[0] ?? '', '' === $tail ? $rest : substr($rest, 0, -strlen($tail)), $tail);
    }
}
