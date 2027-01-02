<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;

/**
 * Drops the rules of a stylesheet that a later stylesheet states again on
 * every view that loads the first: only the later statement can decide a value.
 */
final class RestatedStylesheetRules
{
    /**
     * @param list<array<string,mixed>> $assets
     * @return list<array<string,mixed>>
     */
    public static function prune(array $assets): array
    {
        $partTargets = $links = $stated = array();
        foreach ($assets as $asset) foreach ($asset['stylesheet_parts'] ?? array() as $path) $partTargets[(string) $path] = true;
        foreach ($assets as $index => $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || '' === trim($asset['content']) || isset($asset['payload_reference']) || 'both' !== ($asset['stylesheet_target'] ?? 'both')
                || isset($asset['stylesheet_parts']) || isset($asset['stylesheet_replays']) || isset($asset['stylesheet_parent']) || isset($partTargets[$asset['target_path'] ?? ''])
                || in_array('css-import', array_column($asset['references'] ?? array(), 'context'), true)) continue;
            foreach ($asset['stylesheet_instances'] ?? array() as $instance) $links[$index][(string) $instance['source_path']][] = $instance;
        }
        $transformer = new CssStylesheetTransformer();
        foreach ($links as $index => $documents) {
            $later = array();
            foreach ($links as $other => $others) {
                if ($other === $index || array() !== array_diff_key($documents, $others) || !self::follows($assets[$index], $documents, $assets[$other], $others, $other > $index)) continue;
                $stated[$other] ??= $transformer->statedArms($assets[$other]['content']);
                foreach ($stated[$other] as $arm => $declarations) $later[$arm] = array_merge($later[$arm] ?? array(), $declarations);
            }
            if (array() === $later) continue;
            $content = $transformer->withoutRestatedArms($assets[$index]['content'], $later);
            if ($content === $assets[$index]['content']) continue;
            $assets[$index] = CompiledAssets::withRewrittenTextContent($assets[$index], $content);
            unset($stated[$index]);
        }
        return $assets;
    }

    /**
     * Whether every load of the first sheet is followed by a load of the
     * second that applies whenever the first does.
     *
     * @param array<string,mixed> $asset
     * @param array<string,list<array<string,mixed>>> $documents Its links by document.
     * @param array<string,mixed> $other
     * @param array<string,list<array<string,mixed>>> $others
     */
    private static function follows(array $asset, array $documents, array $other, array $others, bool $laterInPlan): bool
    {
        // Views without a document of their own borrow sheets in plan order.
        $global = static fn(array $sheet): bool => in_array('global', array_column($sheet['scopes'] ?? array(), 'kind'), true);
        if (!empty($asset['frame_fallback']) && (!$laterInPlan || empty($other['frame_fallback']))) return false;
        if ($global($asset) && (!$laterInPlan || !$global($other))) return false;
        foreach (array('source_media', 'stylesheet_activation') as $field) if (($asset[$field] ?? null) !== ($other[$field] ?? null)) return false;
        // The same relative URL names another file from another directory.
        $origin = static fn(array $sheet): string => ArtifactPath::directory((string) ($sheet['reference_origin'] ?? $sheet['source_path']));
        if ($origin($asset) !== $origin($other) && 1 === preg_match('/url\((?!\s*["\']?data:)|image-set\(/i', $asset['content'])) return false;
        foreach ($documents as $source => $instances) {
            foreach ($instances as $instance) {
                $followed = false;
                foreach ($others[$source] as $next) {
                    $followed = $followed || ($next['order'] > $instance['order'] && self::conditions($next) === self::conditions($instance)
                        && array() === array_diff(self::devices($instance), self::devices($next)) && (array() === self::devices($instance)) === (array() === self::devices($next)));
                }
                if (!$followed) return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed> $instance @return list<mixed> */
    private static function conditions(array $instance): array
    {
        return array($instance['media'], $instance['type'], $instance[CaptureEvidence::SOURCE_MEDIA] ?? null);
    }

    /** @param array<string,mixed> $instance @return list<string> */
    private static function devices(array $instance): array
    {
        return preg_split('/\s+/', (string) ($instance[CaptureEvidence::DEVICE_STYLE] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
    }
}
