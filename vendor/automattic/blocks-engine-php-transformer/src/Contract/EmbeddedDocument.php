<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Contract;

use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;

/** Paths and sandbox permissions shared by the capture and theme asset formats. */
final class EmbeddedDocument
{
    public const URL_DIRECTORY = '/embedded-documents/';
    public const SOURCE_DIRECTORY = 'website' . self::URL_DIRECTORY;
    public const TARGET_DIRECTORY = 'assets/embedded-documents/';
    /** Stored as plain text: opened directly it runs nothing. Only the theme's sandboxed response serves it as HTML. */
    public const TARGET_MIME = 'text/plain';
    public const QUERY_VAR = 'blocks-engine-document';
    public const ROLE = 'embedded-document';
    public const MAX_BYTES = 10485760;

    public const SANDBOX_PERMISSIONS = array('allow-scripts', 'allow-forms', 'allow-popups', 'allow-downloads');

    public static function isSourcePath(string $path): bool
    {
        return str_starts_with($path, self::SOURCE_DIRECTORY)
            || str_starts_with(ArtifactPath::safeRelativePath($path), self::SOURCE_DIRECTORY);
    }

    public static function hashAtPath(string $path, string $directory): ?string
    {
        $extension = self::TARGET_DIRECTORY === $directory ? 'txt' : 'html';
        return str_starts_with($path, $directory) && 1 === preg_match('/\A([a-f0-9]{64})\.' . $extension . '\z/', substr($path, strlen($directory)), $match)
            ? $match[1] : null;
    }

    /** Asset path of a captured document, before the theme's `assets/` prefix. */
    public static function assetPath(string $sourcePath): string
    {
        return 'embedded-documents/' . self::hashAtPath($sourcePath, self::SOURCE_DIRECTORY) . '.txt';
    }

    public static function sourcePath(string $url): ?string
    {
        return null === self::hashAtPath($url, self::URL_DIRECTORY) ? null : 'website' . $url;
    }

    public static function sandbox(string $value): string
    {
        $tokens = preg_split('/[ \t\r\n\f]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array();
        return implode(' ', array_intersect(self::SANDBOX_PERMISSIONS, $tokens));
    }
}
