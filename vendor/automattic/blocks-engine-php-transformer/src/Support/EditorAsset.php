<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/** Loads editor scripts bundled with the transformer package. */
final class EditorAsset
{
    /** @param string $relative Package-authored path under resources/editor/. */
    public static function load(string $relative): string
    {
        $script = file_get_contents(dirname(__DIR__, 2) . '/resources/editor/' . $relative);
        if ( false === $script ) {
            throw new \RuntimeException('Unable to read bundled editor asset: ' . $relative);
        }

        // Match nowdoc semantics: omit the final line ending, not other whitespace.
        if ( str_ends_with($script, "\r\n") ) {
            return substr($script, 0, -2);
        }
        return str_ends_with($script, "\n") ? substr($script, 0, -1) : $script;
    }
}
