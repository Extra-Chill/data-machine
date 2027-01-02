<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;

/**
 * One link for a stylesheet that several captured devices load as separate,
 * byte-identical files.
 *
 * A capture lists each device's sheets on every document and activates one
 * device's, but a browser downloads the inert ones too. Naming every device on
 * one link serves the same bytes to all of them.
 */
final class DeviceStylesheetTwins
{
    /**
     * Folds a device's link into its later twin on the same view, unless a link
     * between them applies to one of its devices. No device's ordered
     * stylesheet sequence changes, so neither does any cascade.
     *
     * @param list<array<string,mixed>> $enqueues ThemeBootstrap's ordered stylesheet enqueues.
     * @return list<array<string,mixed>>
     */
    public static function fold(array $enqueues): array
    {
        $later = array();
        // Back to front: a run of twins (A B, A B) clears its own way.
        for ($index = count($enqueues) - 1; $index >= 0; --$index) {
            $key = self::key($enqueues[$index]);
            if (null === $key) continue;
            $twin = $later[$key] ?? null;
            $folded = null === $twin ? null : self::folded($enqueues, $index, $twin);
            if (null === $folded) { $later[$key] = $index; continue; }
            $enqueues[$twin] = $folded;
            unset($enqueues[$index]);
        }
        return array_values($enqueues);
    }

    /** What two links must share, or null for a link that is not one device set's. @param array<string,mixed> $enqueue */
    private static function key(array $enqueue): ?string
    {
        $asset = $enqueue['asset'];
        $content = $asset['content'] ?? null;
        if (array() === self::devices($enqueue) || !isset($enqueue[CaptureEvidence::SOURCE_MEDIA]) || !is_string($content) || '' === trim($content)) return null;
        // Only a view's own sequence or the fallback sequence is known whole.
        if (!isset($enqueue['route']) && empty($enqueue['fallback'])) return null;
        return serialize(array(
            $enqueue['route'] ?? null, $enqueue['condition'], !empty($enqueue['fallback']), $enqueue[CaptureEvidence::SOURCE_MEDIA],
            hash('xxh128', $content), ArtifactPath::directory((string) $asset['target_path']),
            array_intersect_key($asset, array_flip(array('source', 'source_media', 'stylesheet_activation', 'stylesheet_placement', 'stylesheet_target'))),
        ));
    }

    /**
     * The later link carrying both device sets, or null when folding could
     * change what a device applies.
     *
     * @param array<int,array<string,mixed>> $enqueues
     * @return ?array<string,mixed>
     */
    private static function folded(array $enqueues, int $index, int $twin): ?array
    {
        $earlier = $enqueues[$index];
        $later = $enqueues[$twin];
        $devices = self::devices($earlier);
        if (array() !== array_intersect_key($devices, self::devices($later))) return null;
        // A reference resolves against the file that wrote it (embedded bytes
        // need no file), and a sheet's first mention of a layer orders it in
        // views that select no device.
        if (preg_match('/url\((?!\s*["\']?data:)|image-set\(|@import|@layer/i', (string) $earlier['asset']['content'])) return null;
        // A sheet starts inert unless it is the default device's.
        foreach (array($earlier, $later) as $link) if (empty($link['default_device_media']) && 'not all' !== $link['media']) return null;
        for ($between = $index + 1; $between < $twin; ++$between) {
            $other = $enqueues[$between] ?? null;
            if (null === $other || (isset($other['route']) && ($earlier['route'] ?? null) !== $other['route'])) continue;
            $applies = self::devices($other);
            if (array() === $applies || array() !== array_intersect_key($applies, $devices)) return null;
        }
        if (!empty($earlier['default_device_media'])) $later = array_replace($later, array_intersect_key($earlier, array('media' => true, 'default_device_media' => true)));
        $devices += self::devices($later);
        ksort($devices);
        $later[CaptureEvidence::DEVICE_STYLE] = implode(' ', array_keys($devices));
        return $later;
    }

    /** @param array<string,mixed> $enqueue @return array<string,true> */
    private static function devices(array $enqueue): array
    {
        return array_fill_keys(preg_split('/\s+/', (string) ($enqueue[CaptureEvidence::DEVICE_STYLE] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
    }
}
