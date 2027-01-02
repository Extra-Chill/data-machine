<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/** Internal link destinations carry evidence through RichText, image and navigation lowering. */
final class AuthorProfileReference
{
    public const PREFIX = '#blocks-engine-author-profile-';

    public static function source(string $href): string
    {
        return self::PREFIX . 'source-' . hash('sha256', trim($href));
    }
}
