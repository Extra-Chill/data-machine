<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText;

/** Builds declaration-boundary selectors for RichText marker carriers. */
final class RichTextMarkerSelector
{
    /** @return list<string> */
    public static function markSelectors(string $marker): array
    {
        $declaration = '--blocks-engine-richtext-marker:' . $marker;
        return array(
            'mark[style*="' . $declaration . ';"]',
            'mark[style$="' . $declaration . '"]',
        );
    }

    /**
     * The `<mark>` style arms plus a tag-free data-attribute arm: a marker
     * carrier may be any inline element (`span`, `em`, `strong`, `code`, `a`…).
     */
    public static function carrierSelectorList(string $marker): string
    {
        return implode(',', array_merge(
            self::markSelectors($marker),
            array('[data-blocks-engine-richtext-marker="' . $marker . '"]')
        ));
    }
}
