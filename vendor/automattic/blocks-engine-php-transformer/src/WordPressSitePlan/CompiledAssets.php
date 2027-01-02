<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\EmbeddedDocument;
use Automattic\BlocksEngine\PhpTransformer\StaticSite\FontMaterialization\FontMaterializationPlanBuilder;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\CarriedAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\DocumentVariantIds;
use Closure;
use InvalidArgumentException;

/**
 * The theme asset rows a site plan builds from the compiler's assets.
 *
 * Each materializable compiled asset becomes one row under `assets/`, with a
 * target path, a token derived from that target, its payload or payload
 * reference, and the stylesheet facts that place it. A payload reference
 * (`blocks-engine/payload-reference/v1`) carries a non-SVG binary by id
 * instead of bytes. Two assets that resolve to one target are merged when
 * their bytes match and renumbered when they differ, and either way the run
 * records a unit finding.
 */
final class CompiledAssets
{
    /** @param mixed $assets @param Closure(array<string,mixed>):void $recordFinding @return array<int,array<string,mixed>> */
    public static function rows(mixed $assets, Closure $recordFinding): array
    {
        if ( ! is_array($assets) ) throw new InvalidArgumentException('Compiled site assets must be an array.');
        $rows = array();
        $rowByTarget = array();
        foreach ( $assets as $asset ) {
            if ( ! is_array($asset) || ! WordPressSitePlan::safePath($asset['path'] ?? null) ) throw new InvalidArgumentException('Compiled site asset lacks a safe source identity.');
            // The compiler retains rejected source assets for diagnostics. They have no
            // payload and therefore are not materializable theme artifacts; withheld()
            // declares them once the plan's writes are final.
            if ( ! self::hasPayload($asset) ) continue;
            $compiledTarget = $asset['target_path'] ?? $asset['path'];
            if ( ! WordPressSitePlan::safePath($compiledTarget) ) throw new InvalidArgumentException('Compiled site asset lacks a safe target identity.');
            $target = 'assets/' . str_replace('\\', '/', $compiledTarget);
            if ( ! WordPressSitePlan::safePath($target) ) throw new InvalidArgumentException('Compiled site asset lacks a safe target identity.');
            if (!self::allows($target, $asset)) {
                $recordFinding(array('code' => 'wordpress_site_plan_disallowed_asset', 'unit' => 'asset', 'source_path' => $asset['path'], 'target_path' => $target, 'message' => 'The asset type is not permitted in theme writes.'));
                continue;
            }
            $assetContent = is_string($asset['content'] ?? null) ? $asset['content'] : null;
            $payload = is_string($asset['content_base64'] ?? null) ? $asset['content_base64'] : (string) ($assetContent ?? '');
            $reference = self::payloadReference($asset['payload_reference'] ?? null);
            if (null !== $reference && !self::referenceBackedBinary($asset)) throw new InvalidArgumentException('WordPress site plan payload references are limited to non-SVG binary assets.');
            $transportHash = is_string($asset['content_base64'] ?? null) ? WordPressSitePlan::contentHash($asset['content_base64']) : null;
            $contentHash = $reference['sha256'] ?? $transportHash ?? WordPressSitePlan::contentHash($payload);
            $priorReferences = array();
            if (isset($rowByTarget[strtolower($target)])) [$target, $priorReferences] = self::collidingTarget($rows, $rowByTarget, $target, (string) $asset['path'], $contentHash, $recordFinding);
            $rows[] = array_filter(array('source_path' => $asset['path'], 'target_path' => $target, 'token' => 'asset-' . substr(hash('sha256', $target), 0, 16), 'source' => WordPressSitePlan::value($asset, 'source'), 'source_role' => WordPressSitePlan::value($asset, 'source_role'), 'pipeline_sanitized' => $asset['pipeline_sanitized'] ?? null, 'kind' => WordPressSitePlan::value($asset, 'kind'), 'role' => WordPressSitePlan::value($asset, 'role'), 'stylesheet_placement' => WordPressSitePlan::value($asset, 'stylesheet_placement'), 'stylesheet_target' => 'css' === ($asset['kind'] ?? '') ? (WordPressSitePlan::value($asset, 'stylesheet_target') ?? 'both') : null, 'intent' => WordPressSitePlan::value($asset, 'intent'), 'mime_type' => WordPressSitePlan::value($asset, 'mime_type'), 'media' => WordPressSitePlan::value($asset, 'media'), 'placement' => WordPressSitePlan::value($asset, 'placement'), 'defer' => !empty($asset['defer']) ? true : null, 'async' => !empty($asset['async']) ? true : null, 'selector' => WordPressSitePlan::value($asset, 'selector'), 'references' => is_array($asset['references'] ?? null) || array() !== $priorReferences ? self::mergedReferences($priorReferences, ArrayField::array($asset, 'references')) : null, 'bytes' => (int) ($asset['bytes'] ?? 0), 'hash' => WordPressSitePlan::value($asset, 'hash'), 'content' => $assetContent, 'content_base64' => $asset['content_base64'] ?? null, 'payload_reference' => $reference, 'raw_sha256' => $reference['sha256'] ?? ($asset['raw_sha256'] ?? null), 'transport_sha256' => $transportHash, 'binary' => ! empty($asset['binary']), 'compilation' => is_array($asset['compilation'] ?? null) ? $asset['compilation'] : null, 'stylesheet_link_position' => is_int($asset['stylesheet_link_position'] ?? null) ? $asset['stylesheet_link_position'] : null, 'reconciliation_identity' => WordPressSitePlan::identity('asset', $asset['path'], $target), 'content_hash' => $contentHash), static fn(mixed $value): bool => null !== $value);
            $rowByTarget[strtolower($target)] = array_key_last($rows);
            if (isset($asset['inline_references'])) $rows[array_key_last($rows)]['inline_references'] = $asset['inline_references'];
            if (isset($asset['source_media']) && is_string($asset['source_media'])) $rows[array_key_last($rows)]['source_media'] = $asset['source_media'];
            if (isset($asset[CaptureEvidence::DEVICE_STYLE])) $rows[array_key_last($rows)][CaptureEvidence::DEVICE_STYLE] = $asset[CaptureEvidence::DEVICE_STYLE];
            if (isset($asset['stylesheet_activation'])) {
                $rows[array_key_last($rows)]['stylesheet_activation'] = $asset['stylesheet_activation'];
                $rows[array_key_last($rows)]['stylesheet_source_path'] = $asset['stylesheet_source_path'] ?? $asset['path'];
            }
        }
        $rows = array_values($rows);
        $assetsByPath = array_column($assets, null, 'path');
        foreach ($rows as &$row) {
            $source = $assetsByPath[$row['source_path']];
            if (is_string($source['stylesheet_parent'] ?? null)) $row['stylesheet_parent'] = $source['stylesheet_parent'];
            if (is_int($source['stylesheet_inline_order'] ?? null)) $row['stylesheet_inline_order'] = $source['stylesheet_inline_order'];
        }
        unset($row);
        return $rows;
    }

    /**
     * Declarations for the source assets the compiler withheld (an SVG it
     * rejected as unsafe has no payload). Each is a row with no payload, so
     * the plan still accounts for the source file and its destination
     * resolves to `none`: nothing references it and its bytes are never
     * written. A withheld asset whose target an emitted row already holds is
     * left undeclared rather than colliding with it.
     *
     * @param array<int,array<string,mixed>> $assets Compiled assets.
     * @param array<int,array<string,mixed>> $rows The plan's asset rows.
     * @return array<int,array<string,mixed>>
     */
    public static function withheld(array $assets, array $rows): array
    {
        $taken = array_fill_keys(array_map('strtolower', array_column($rows, 'target_path')), true);
        $withheld = array();
        foreach ($assets as $asset) {
            if (self::hasPayload($asset)) continue;
            $target = 'assets/' . str_replace('\\', '/', (string) ($asset['target_path'] ?? $asset['path']));
            $hash = $asset['raw_sha256'] ?? $asset['hash'] ?? null;
            if (isset($taken[strtolower($target)]) || !WordPressSitePlan::safePath($target) || !self::allows($target, $asset) || !WordPressSitePlan::hash($hash)) continue;
            $taken[strtolower($target)] = true;
            $withheld[] = array_filter(array('source_path' => $asset['path'], 'target_path' => $target, 'token' => 'asset-' . substr(hash('sha256', $target), 0, 16), 'source' => WordPressSitePlan::value($asset, 'source'), 'kind' => WordPressSitePlan::value($asset, 'kind'), 'role' => WordPressSitePlan::value($asset, 'role'), 'mime_type' => WordPressSitePlan::value($asset, 'mime_type'), 'bytes' => (int) ($asset['bytes'] ?? 0), 'hash' => WordPressSitePlan::value($asset, 'hash'), 'raw_sha256' => $asset['raw_sha256'] ?? null, 'binary' => !empty($asset['binary']), 'reconciliation_identity' => WordPressSitePlan::identity('asset', $asset['path'], $target), 'content_hash' => $hash), static fn(mixed $value): bool => null !== $value);
        }
        return $withheld;
    }

    /** @param array<string,mixed> $asset */
    public static function hasPayload(array $asset): bool
    {
        return is_string($asset['content'] ?? null) || is_string($asset['content_base64'] ?? null) || null !== self::payloadReference($asset['payload_reference'] ?? null);
    }

    /**
     * Keep variant-scoped author rules on the ids the page actually renders.
     *
     * When a captured desktop/mobile pair shares an id, the mobile copy is
     * rendered as `<id>--data-blocks-engine-capture-mobile` so the page keeps unique ids. The delivered
     * stylesheets still address the source id (`:where(.data-blocks-engine-capture-mobile-document)
     * #<id>`), so without this pass every mobile id rule misses its element.
     * It runs after shared-chrome extraction, which reasons about the source
     * ids, and only changes selectors scoped to a non-default document variant.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<int,array<string,mixed>>
     */
    public static function withVariantScopedIdSelectors(array $assets): array
    {
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference'])) continue;
            $content = DocumentVariantIds::scopeIdSelectors($asset['content']);
            if ($content === $asset['content']) continue;
            $asset = self::withRewrittenTextContent($asset, $content);
        }
        unset($asset);
        return $assets;
    }

    /**
     * An asset whose text was rewritten in place. Its transport twin
     * (`content_base64` and `transport_sha256`) described the bytes as
     * delivered, so it is dropped rather than left to contradict the content.
     *
     * @param array<string,mixed> $asset
     * @return array<string,mixed>
     */
    public static function withRewrittenTextContent(array $asset, string $content): array
    {
        $asset['content'] = $content;
        $asset['bytes'] = strlen($content);
        $asset['content_hash'] = WordPressSitePlan::contentHash($content);
        if (array_key_exists('hash', $asset)) $asset['hash'] = $asset['content_hash'];
        unset($asset['content_base64'], $asset['transport_sha256']);
        return $asset;
    }

    /** @param array<int,mixed> $prior @param array<int,mixed> $references @return array<int,mixed> */
    public static function mergedReferences(array $prior, array $references): array
    {
        foreach ($references as $reference) if (!in_array($reference, $prior, true)) $prior[] = $reference;
        return $prior;
    }

    /**
     * Two compiled assets that resolve to one theme target cannot both be
     * written. When their bytes are identical they are one asset: the earlier
     * row is removed and the later one, whose position wins the cascade for
     * the same rules, keeps every reference. Otherwise the later asset gets a
     * deterministic numbered target (`name-2.css`) and a token derived from
     * it. Either way the plan records a `wordpress_site_plan_colliding_asset_target`
     * finding; the strict validator keeps rejecting a plan that still collides.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param array<string,int> $rowByTarget
     * @param Closure(array<string,mixed>):void $recordFinding
     * @return array{0:string,1:array<int,mixed>} The target for the incoming asset and references carried over from a removed duplicate.
     */
    private static function collidingTarget(array &$rows, array $rowByTarget, string $target, string $sourcePath, string $contentHash, Closure $recordFinding): array
    {
        $index = $rowByTarget[strtolower($target)];
        $prior = $rows[$index];
        $finding = array('code' => 'wordpress_site_plan_colliding_asset_target', 'unit' => 'asset', 'source_path' => $sourcePath, 'colliding_source_path' => (string) $prior['source_path'], 'target_path' => $target);
        if ($contentHash === ($prior['content_hash'] ?? null)) {
            unset($rows[$index]);
            $recordFinding($finding + array('message' => 'Two assets resolved to one target with identical content; they were written once.', 'reason_code' => 'identical_content', 'resolved_target_path' => $target));
            return array($target, ArrayField::array($prior, 'references'));
        }
        $dot = strrpos($target, '.');
        $slash = strrpos($target, '/');
        $stem = false !== $dot && (false === $slash || $dot > $slash) ? substr($target, 0, $dot) : $target;
        $extension = $stem === $target ? '' : substr($target, strlen($stem));
        for ($suffix = 2; isset($rowByTarget[strtolower($candidate = $stem . '-' . $suffix . $extension)]); ++$suffix);
        $recordFinding($finding + array('message' => 'Two assets resolved to one target with different content; the later one was given a suffixed target.', 'reason_code' => 'colliding_asset_target', 'resolved_target_path' => $candidate));
        return array($candidate, array());
    }

    /** @param array<string,mixed> $asset */
    public static function allows(string $target, array $asset): bool
    {
        $mime = $asset['mime_type'] ?? null;
        if (str_starts_with($target, EmbeddedDocument::TARGET_DIRECTORY)) {
            $hash = EmbeddedDocument::hashAtPath($target, EmbeddedDocument::TARGET_DIRECTORY);
            $source = $asset['source_path'] ?? $asset['path'] ?? null;
            return null !== $hash && $source === EmbeddedDocument::SOURCE_DIRECTORY . $hash . '.html'
                && $hash === ($asset['raw_sha256'] ?? null) && ($asset['bytes'] ?? PHP_INT_MAX) <= EmbeddedDocument::MAX_BYTES
                && EmbeddedDocument::ROLE === ($asset['role'] ?? null) && EmbeddedDocument::TARGET_MIME === $mime
                && !empty($asset['binary']) && !isset($asset['content']);
        }
        if (!str_starts_with($target, 'assets/') || !CarriedAsset::allows($target, $mime, allowVariantDirectory: true)) {
            return false;
        }
        // A withheld asset has no payload to write, so its type cannot carry markup.
        if (!CarriedAsset::isSvg($target, $mime) || !self::hasPayload($asset)) {
            return true;
        }
        $content = $asset['content'] ?? null;
        return is_string($content) && !isset($asset['payload_reference']) && CarriedAsset::passiveSvg($content)
            && (!isset($asset['content_base64']) || (is_string($asset['content_base64']) && base64_decode($asset['content_base64'], true) === $content));
    }

    /** @param array<string,mixed> $asset */
    public static function referenceBackedBinary(array $asset): bool { return !empty($asset['binary']) && 'image/svg+xml' !== strtolower((string) ($asset['mime_type'] ?? '')) && !str_ends_with(strtolower((string) ($asset['source_path'] ?? $asset['path'] ?? '')), '.svg'); }

    /** @return array{schema:string,id:string,bytes:int,sha256:string}|null */
    public static function payloadReference(mixed $reference): ?array { if (!is_array($reference) || 'blocks-engine/payload-reference/v1' !== ($reference['schema'] ?? null) || !is_string($reference['id'] ?? null) || '' === $reference['id'] || !is_int($reference['bytes'] ?? null) || $reference['bytes'] < 0 || !WordPressSitePlan::hash($reference['sha256'] ?? null)) return null; return array('schema' => $reference['schema'], 'id' => $reference['id'], 'bytes' => $reference['bytes'], 'sha256' => $reference['sha256']); }

    /**
     * The theme's font materialization plan still proves against the plan's
     * own assets: each plan row maps back to the compiled asset it came from,
     * with the `assets/` prefix removed, and every webfont SVG consumer names
     * one of those assets and its write.
     *
     * @param array<string,mixed> $theme @param array<int,array<string,mixed>> $assets @param array<string,array<string,mixed>> $writesByTarget
     */
    public static function assertFontMaterialization(array $theme, array $assets, array $writesByTarget): void
    {
        if (!array_key_exists('font_materialization', $theme)) return;
        $fontMaterialization = $theme['font_materialization'];
        if (!is_array($fontMaterialization)) throw new InvalidArgumentException('WordPress site plan font materialization is structurally invalid.');
        $assetsBySource = array_column($assets, null, 'source_path');
        $fontAssets = array();
        foreach ($assets as $asset) {
            $targetPath = (string) ($asset['target_path'] ?? '');
            $fontAssets[] = array('source' => $asset['source'] ?? null, 'path' => $asset['source_path'] ?? null, 'target_path' => str_starts_with($targetPath, 'assets/') ? substr($targetPath, 7) : $targetPath, 'mime_type' => $asset['mime_type'] ?? null, 'content' => $asset['content'] ?? null);
        }
        foreach (($fontMaterialization['webfont_contract']['svg_consumers'] ?? array()) as $consumer) {
            $asset = is_array($consumer) ? ($assetsBySource[$consumer['source_path'] ?? ''] ?? null) : null;
            $targetPath = is_array($asset) ? (string) ($asset['target_path'] ?? '') : '';
            $writePath = str_starts_with($targetPath, 'assets/') ? substr($targetPath, 7) : $targetPath;
            if (!is_array($asset) || $writePath !== ($consumer['write_path'] ?? null) || !isset($writesByTarget[$targetPath])) throw new InvalidArgumentException('WordPress site plan webfont SVG consumer is detached from canonical assets or writes.');
        }
        FontMaterializationPlanBuilder::assertPlan($fontMaterialization, $fontAssets);
    }
}
