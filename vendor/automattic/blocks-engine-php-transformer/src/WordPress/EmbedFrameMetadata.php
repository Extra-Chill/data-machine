<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

/**
 * The core/embed metadata contract for a frame no oEmbed provider serves.
 *
 * Translation records the source iframe's bounded attributes under this key;
 * the generated theme reads them to render the source's own bare iframe.
 * Both layers depend on this vocabulary, never on each other.
 */
final class EmbedFrameMetadata
{
    /** core/embed `metadata` key holding the source frame's bounded attributes. */
    public const KEY = 'blocksEngineIframe';

    /**
     * Whether the frame has no height in pixels of its own: a percentage of
     * its container, or none because a stylesheet rule states it.
     *
     * @param array<string, mixed> $frame
     */
    public static function isSizedElsewhere(array $frame): bool
    {
        $height = trim((string) ($frame['height'] ?? ''));

        return '' === $height || str_ends_with($height, '%');
    }
}
