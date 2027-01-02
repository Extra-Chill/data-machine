<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * Support rules that move a fixed layer below the WordPress admin bar need
 * `body.admin-bar`, a class WordPress prints only when it shows that bar.
 * Visitors never see it, so those rules leave the sheet everyone loads and
 * ship in one the bootstrap enqueues directly after it when the bar shows.
 */
final class AdminBarStylesheets
{
    /** On an extract: load it only when WordPress shows the admin bar. */
    public const FIELD = 'admin_bar_only';
    private const SUFFIX = '.admin-bar.css';
    /** Below this, an extract saves visitors less than one more request costs. */
    private const MIN_EXTRACT_BYTES = 200;
    private const ADMIN_BAR_ARM = '/(?<!\\\\)\.admin-bar(?![\w\\\\-])/';

    /**
     * Only the engine's own sheets: a source can use the class for itself. A
     * sheet placed by its occurrences in documents stays whole.
     *
     * @param list<array<string,mixed>> $assets
     * @return list<array<string,mixed>>
     */
    public static function split(array $assets): array
    {
        $taken = array_fill_keys(array_map('strtolower', array_merge(array_column($assets, 'target_path'), array_column($assets, 'source_path'))), true);
        $split = array();
        foreach ($assets as $asset) {
            $css = $asset['content'] ?? null;
            $parts = 'css' === ($asset['kind'] ?? null) && 'engine-support' === ($asset['source'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? 'both') && is_string($css)
                && array() === array_filter(array_intersect_key($asset, array_flip(array('payload_reference', 'stylesheet_instances', 'stylesheet_parent', 'stylesheet_parts', 'stylesheet_replays', RouteStylesheetDeliveries::FIELD, RouteSharedRules::FIELD))))
                && 1 === preg_match(self::ADMIN_BAR_ARM, $css) && 1 !== preg_match('/@(?:import|scope)\b|@layer(?:\s|\/\*.*?\*\/)*\{/is', $css)
                ? EditorCanvasStylesheets::separate($css, false, self::ADMIN_BAR_ARM) : null;
            $target = preg_replace('/\.css$/i', '', (string) ($asset['target_path'] ?? '')) . self::SUFFIX;
            $source = preg_replace('/\.css$/i', '', (string) ($asset['source_path'] ?? '')) . self::SUFFIX;
            if (null === $parts || strlen($parts[1]) < self::MIN_EXTRACT_BYTES || isset($taken[strtolower($target)]) || isset($taken[strtolower($source)])) {
                $split[] = $asset;
                continue;
            }
            if ('' === trim($parts[0])) {
                $split[] = array_replace($asset, array('stylesheet_target' => 'frontend', self::FIELD => true));
                continue;
            }
            $split[] = CompiledAssets::withRewrittenTextContent($asset, $parts[0]);
            $split[] = array_replace(
                CompiledAssets::withRewrittenTextContent($asset, $parts[1]),
                isset($asset['path']) ? array('path' => $target) : array(),
                array('source_path' => $source, 'target_path' => $target, 'token' => 'asset-' . substr(hash('sha256', $target), 0, 16), 'reconciliation_identity' => WordPressSitePlan::identity('asset', $source, $target), 'reference_origin' => $asset['reference_origin'] ?? $asset['source_path'], 'stylesheet_target' => 'frontend', self::FIELD => true)
            );
        }
        return $split;
    }
}
