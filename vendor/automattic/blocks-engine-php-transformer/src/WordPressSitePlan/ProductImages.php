<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Closure;

/** Artifact image references carried by products rather than rendered markup. */
final class ProductImages
{
    /**
     * Each declared relative image path with its candidate artifact paths. A
     * catalog row names images relative to the website root (the entry
     * document's directory), as page markup does; a bare artifact path still
     * resolves for an artifact without a wrapper directory. A catalog over the
     * declaration byte limit is factored into an entity manifest whose rows
     * live in `runtime_entity_records`.
     *
     * @param list<array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $entityRecords
     * @return array<string,list<string>>
     */
    private static function candidates(array $declarations, string $siteRoot, array $entityRecords): array
    {
        $candidates = array();
        foreach ($declarations as $declaration) {
            $payload = $declaration['payload'] ?? array();
            $manifest = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null);
            if ('entity_collection' !== ($declaration['kind'] ?? null) || 'products' !== ($declaration['type'] ?? null) || 'generic/products/v1' !== ($manifest ? ($payload['entity_schema'] ?? null) : ($payload['schema'] ?? null))) continue;
            foreach ($manifest ? RuntimeEntityManifest::resolve($payload, $entityRecords) : ($payload['entities'] ?? array()) as $row) {
                $values = array($row['image'] ?? null);
                foreach ($row['images'] ?? array() as $image) $values[] = $image['src'] ?? null;
                foreach ($row['gallery']['images'] ?? array() as $image) {
                    if (is_string($image['src'] ?? null)) $values[] = ArtifactPath::stripQueryAndFragment($image['src']);
                }
                foreach ($row['variants'] ?? array() as $variant) $values[] = $variant['image'] ?? null;
                foreach ($values as $value) {
                    if (!is_string($value) || '' === $value || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $value)) continue;
                    $path = ltrim($value, '/');
                    $candidates[$value] ??= array_values(array_unique('' === $siteRoot || str_starts_with($path, $siteRoot . '/') ? array($path) : array($siteRoot . '/' . $path, $path)));
                }
            }
        }
        return $candidates;
    }

    /** @param list<array<string,mixed>> $declarations @param array<int,array<string,mixed>> $entityRecords @return list<string> */
    public static function paths(array $declarations, string $siteRoot = '', array $entityRecords = array()): array
    {
        return array_values(array_unique(array_merge(...array_values(self::candidates($declarations, $siteRoot, $entityRecords)) ?: array(array()))));
    }

    /** @param array<string,mixed> $asset */
    public static function isImage(array $asset): bool
    {
        return str_starts_with((string) ($asset['mime_type'] ?? ''), 'image/');
    }

    /** @param list<array<string,mixed>> $assets @param list<array<string,mixed>> $declarations @param Closure(array<string,mixed>):void $recordFinding @param array<int,array<string,mixed>> $entityRecords @param list<array<string,mixed>> $compiledAssets */
    public static function diagnose(array $assets, array $declarations, Closure $recordFinding, string $siteRoot = '', array $entityRecords = array(), array $compiledAssets = array()): void
    {
        $bySource = array_column($assets, null, 'source_path');
        $compiledByPath = array_column($compiledAssets, null, 'path');
        foreach (self::candidates($declarations, $siteRoot, $entityRecords) as $value => $paths) {
            $found = array_values(array_filter($paths, static fn(string $path): bool => isset($bySource[$path])));
            $reason = !WordPressSitePlan::safePath($paths[0]) ? 'unsafe_path' : (array() === $found ? 'missing_image' : (!self::isImage($bySource[$found[0]]) ? 'non_image' : null));
            // A known non-image may have been filtered out of materializable assets.
            if ('missing_image' === $reason) {
                foreach ($paths as $path) {
                    if (!isset($compiledByPath[$path])) continue;
                    if (!self::isImage($compiledByPath[$path])) $reason = 'non_image';
                    break;
                }
            }
            if (null !== $reason) $recordFinding(array('code' => 'wordpress_site_plan_product_image_unavailable', 'unit' => 'asset', 'source_path' => (string) $value, 'reason_code' => $reason, 'message' => 'A declared product image is not a safe, materializable artifact image.'));
        }
    }

    /** @param array<string,mixed> $plan @return array<string,true> */
    public static function referencedPaths(array $plan): array
    {
        return array_fill_keys(self::paths(RuntimeDeclarations::materialize($plan['runtime_declarations'] ?? array(), $plan['runtime_records'] ?? array()), PageRoute::entryRoot($plan['pages'] ?? array()), $plan['runtime_entity_records'] ?? array()), true);
    }
}
