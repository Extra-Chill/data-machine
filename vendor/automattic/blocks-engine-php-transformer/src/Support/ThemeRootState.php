<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/** @internal The theme preference state that may be replayed on the document root. */
final class ThemeRootState
{
    public const ATTRIBUTE = '^(?:class|data-(?![Ww][Pp]-)[A-Za-z0-9_.:-]{1,59})$';
    public const TOKEN = '^[A-Za-z0-9_-]{1,128}$';

    public static function allowsAttribute(mixed $name): bool
    {
        return is_string($name) && 1 === preg_match('/' . self::ATTRIBUTE . '/D', $name);
    }

    public static function allowsToken(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match('/' . self::TOKEN . '/D', $value);
    }
}
