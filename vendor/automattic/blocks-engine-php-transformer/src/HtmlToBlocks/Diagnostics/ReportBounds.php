<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\Utf8Text;

use function is_array;
use function is_string;
use function strlen;

/** Retention limits for one source-derived diagnostic record. */
final class ReportBounds
{
    public static function record(array $fields): array
    {
        $items = 2048;
        return self::fields($fields, $items, 0);
    }

    private static function fields(array $fields, int &$items, int $depth): array
    {
        if ($depth >= 12) return array();
        $result = array();
        foreach ($fields as $key => $value) {
            if ($items-- <= 0) break;
            if (is_string($key) && strlen($key) > 512) continue;
            $result[$key] = match (true) {
                is_array($value) => self::fields($value, $items, $depth + 1),
                is_string($value) && strlen($value) > 4096 => Utf8Text::prefix($value, 4096),
                default => $value,
            };
        }
        return $result;
    }
}
