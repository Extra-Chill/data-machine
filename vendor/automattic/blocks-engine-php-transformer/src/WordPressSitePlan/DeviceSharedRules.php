<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;

/**
 * One stylesheet for the rules that two devices' stylesheets state alike.
 *
 * A capture links each device's sheets on every document, and a browser
 * downloads the inert ones too. Where a builder writes the same rules into its
 * phone and its desktop sheet, every view ships them twice. They move into a
 * sheet both devices load, just ahead of the earlier of the two.
 * {@see DeviceStylesheetTwins} is the case of whole sheets that are alike.
 */
final class DeviceSharedRules
{
    public const SUFFIX = '.shared-devices.css';
    /** Below this, the shared rules save less than another request costs. */
    private const MIN_SHARED_BYTES = 4096;

    /**
     * @param list<array<string,mixed>> $assets
     * @return list<array<string,mixed>>
     */
    public static function separate(array $assets): array
    {
        $names = $parents = $partTargets = $timeline = $groups = array();
        foreach ($assets as $asset) {
            $names[strtolower((string) ($asset['target_path'] ?? ''))] = $names[strtolower((string) ($asset['source_path'] ?? ''))] = true;
            if (is_string($asset['stylesheet_parent'] ?? null)) $parents[$asset['stylesheet_parent']] = true;
            foreach ($asset['stylesheet_parts'] ?? array() as $path) $partTargets[(string) $path] = true;
        }
        foreach ($assets as $index => $asset) {
            foreach (array_merge($asset['stylesheet_instances'] ?? array(), ...array_column($asset['stylesheet_replays'] ?? array(), 'stylesheet_instances')) as $instance) $timeline[(string) $instance['source_path']][] = array($instance['order'], $instance);
            if (isset($parents[$asset['source_path'] ?? '']) || isset($partTargets[$asset['target_path'] ?? ''])) continue;
            $key = self::key($asset);
            if (null !== $key) $groups[$key][] = $index;
        }
        $transformer = new CssStylesheetTransformer();
        $added = array();
        foreach ($groups as $members) {
            foreach ($members as $position => $first) {
                $best = $twin = null;
                foreach (isset($added[$first]) ? array() : array_slice($members, $position + 1) as $second) {
                    if (isset($added[$second]) || $assets[$first]['content'] === $assets[$second]['content']) continue;
                    if (min(strlen($assets[$first]['content']), strlen($assets[$second]['content'])) < max(self::MIN_SHARED_BYTES, strlen($best['shared'] ?? '') + 1)) continue;
                    if (!self::separable($assets, $first, $second, $timeline)) continue;
                    $rules = $transformer->separateSharedRules($assets[$first]['content'], $assets[$second]['content']);
                    if (null !== $rules && strlen($rules['shared']) >= max(self::MIN_SHARED_BYTES, strlen($best['shared'] ?? '') + 1)) [$best, $twin] = array($rules, $second);
                }
                if (null === $best) continue;
                $target = preg_replace('/\.css$/i', '', (string) $assets[$first]['target_path']) . self::SUFFIX;
                $source = preg_replace('/\.css$/i', '', (string) $assets[$first]['source_path']) . self::SUFFIX;
                if (isset($names[strtolower($target)]) || isset($names[strtolower($source)])) continue;
                $names[strtolower($target)] = $names[strtolower($source)] = true;
                $shared = CompiledAssets::withRewrittenTextContent($assets[$first], $best['shared']);
                $shared['path'] = $shared['target_path'] = $target;
                $shared['token'] = 'asset-' . substr(hash('sha256', $target), 0, 16);
                // URLs still resolve against the origin both sheets share.
                $shared['reference_origin'] = $assets[$first]['reference_origin'] ?? $assets[$first]['source_path'];
                $shared['source_path'] = $source;
                $shared['reconciliation_identity'] = WordPressSitePlan::identity('asset', $source, $target);
                $shared['scopes'] = array_values(array_unique(array_merge($assets[$first]['scopes'], $assets[$twin]['scopes']), SORT_REGULAR));
                $shared['stylesheet_instances'] = self::instances($assets[$first], $assets[$twin]);
                $assets[$first] = CompiledAssets::withRewrittenTextContent($assets[$first], $best['first']);
                $assets[$twin] = CompiledAssets::withRewrittenTextContent($assets[$twin], $best['second']);
                $added[$first] = $shared;
                $added[$twin] = array();
            }
        }
        if (array() === $added) return $assets;
        $result = array();
        foreach ($assets as $index => $asset) {
            if (!empty($added[$index])) $result[] = $added[$index];
            $result[] = $asset;
        }
        return self::repositioned($result);
    }

    /** What two sheets must have in common, or null for one that is not a device's own. @param array<string,mixed> $asset */
    private static function key(array $asset): ?string
    {
        if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference']) || 'both' !== ($asset['stylesheet_target'] ?? 'both')
            || isset($asset['stylesheet_parts']) || isset($asset['stylesheet_replays']) || isset($asset['stylesheet_parent']) || empty($asset['stylesheet_instances'])
            || in_array('css-import', array_column($asset['references'] ?? array(), 'context'), true)) return null;
        $media = $sources = array();
        foreach ($asset['stylesheet_instances'] as $instance) {
            $source = (string) $instance['source_path'];
            // A sheet a document links twice has no one place to share from.
            if (isset($sources[$source]) || array() === self::devices($instance) || 'not all' !== $instance['media'] || !isset($instance[CaptureEvidence::SOURCE_MEDIA])) return null;
            $sources[$source] = true;
            $media[$instance[CaptureEvidence::SOURCE_MEDIA] . "\0" . $instance['type']] = true;
        }
        if (1 !== count($media)) return null;
        return serialize(array(
            array_key_first($media), ArtifactPath::directory((string) $asset['target_path']), ArtifactPath::directory((string) ($asset['reference_origin'] ?? $asset['source_path'])),
            !empty($asset['frame_fallback']), self::isGlobal($asset),
            array_intersect_key($asset, array_flip(array('source', 'source_media', 'media', 'stylesheet_activation', 'stylesheet_placement'))),
        ));
    }

    /**
     * Whether rules of the second sheet can load where the first one does:
     * no document gives both to one device, and no sheet between them applies
     * to a device of the second.
     *
     * @param list<array<string,mixed>> $assets
     * @param array<string,list<array{0:int,1:array<string,mixed>}>> $timeline Each document's sheets.
     */
    private static function separable(array $assets, int $first, int $second, array $timeline): bool
    {
        $earlier = array_column($assets[$first]['stylesheet_instances'], null, 'source_path');
        $together = false;
        $devices = array();
        foreach ($assets[$second]['stylesheet_instances'] as $instance) {
            $own = self::devices($instance);
            $devices += $own;
            $other = $earlier[$instance['source_path']] ?? null;
            if (null === $other) continue;
            $together = true;
            if ($other['order'] >= $instance['order']) return false;
            foreach ($timeline[(string) $instance['source_path']] as [$order, $between]) {
                if ($order < $other['order'] || $order >= $instance['order']) continue;
                $applies = self::devices($between);
                if (array() === $applies || array() !== array_intersect_key($applies, $own)) return false;
            }
        }
        if (!$together) return false;
        // Views without a document of their own borrow sheets in plan order.
        if (empty($assets[$first]['frame_fallback']) && !self::isGlobal($assets[$first])) return true;
        for ($index = $first; $index < $second; ++$index) {
            $asset = $assets[$index];
            if ('css' !== ($asset['kind'] ?? null) || (empty($asset['frame_fallback']) && !self::isGlobal($asset))) continue;
            if (empty($asset['stylesheet_instances'])) return false;
            foreach ($asset['stylesheet_instances'] as $instance) {
                $applies = self::devices($instance);
                if (array() === $applies || array() !== array_intersect_key($applies, $devices)) return false;
            }
        }
        return true;
    }

    /**
     * Each document's place for the shared rules: that of the first of the two
     * sheets it links, for every device either one serves.
     *
     * @param array<string,mixed> $first
     * @param array<string,mixed> $second
     * @return list<array<string,mixed>>
     */
    private static function instances(array $first, array $second): array
    {
        $instances = array_column($first['stylesheet_instances'], null, 'source_path');
        foreach ($second['stylesheet_instances'] as $instance) {
            $source = $instance['source_path'];
            if (!isset($instances[$source])) { $instances[$source] = $instance; continue; }
            $devices = self::devices($instances[$source]) + self::devices($instance);
            ksort($devices);
            $instances[$source][CaptureEvidence::DEVICE_STYLE] = implode(' ', array_keys($devices));
        }
        return array_values($instances);
    }

    /**
     * Shared rules take the place they were given and the sheets from there on
     * move up one, so every position still holds one resource per context.
     *
     * @param list<array<string,mixed>> $assets
     * @return list<array<string,mixed>>
     */
    private static function repositioned(array $assets): array
    {
        $places = array();
        foreach ($assets as $asset) {
            if (!str_ends_with((string) ($asset['source_path'] ?? ''), self::SUFFIX)) continue;
            foreach ($asset['stylesheet_instances'] as $instance) $places[(string) $instance['source_path']][] = $instance['order'];
        }
        $move = static function (array $instances, bool $shared) use ($places): array {
            foreach ($instances as $position => $instance) {
                $ahead = array_filter($places[(string) $instance['source_path']] ?? array(), static fn(int $order): bool => $shared ? $order < $instance['order'] : $order <= $instance['order']);
                $instances[$position]['order'] += count($ahead);
            }
            return $instances;
        };
        foreach ($assets as $index => $asset) {
            if (isset($asset['stylesheet_instances'])) $assets[$index]['stylesheet_instances'] = $move($asset['stylesheet_instances'], str_ends_with((string) ($asset['source_path'] ?? ''), self::SUFFIX));
            foreach ($asset['stylesheet_replays'] ?? array() as $replay => $row) if (isset($row['stylesheet_instances'])) $assets[$index]['stylesheet_replays'][$replay]['stylesheet_instances'] = $move($row['stylesheet_instances'], false);
        }
        return $assets;
    }

    /** @param array<string,mixed> $asset */
    private static function isGlobal(array $asset): bool
    {
        return in_array('global', array_column($asset['scopes'] ?? array(), 'kind'), true);
    }

    /** @param array<string,mixed> $instance @return array<string,true> */
    private static function devices(array $instance): array
    {
        return array_fill_keys(preg_split('/\s+/', (string) ($instance[CaptureEvidence::DEVICE_STYLE] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
    }
}
