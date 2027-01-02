<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\EmbeddedDocument;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

/** Inventories materialized references, never source selectors. */
final class AssetConsumers
{
    /** @param array<string,mixed> $plan @return array<string,list<array<string,mixed>>> */
    public static function inventory(array $plan): array
    {
        $consumers = array();
        $runtime = new Runtime();
        foreach (array('pages', 'templates', 'template_parts', 'synced_patterns') as $kind) foreach ($plan[$kind] ?? array() as $document) {
            self::visitBlocks($runtime->parseBlocks($document['canonical_block_markup']), array('kind' => 'block', 'document_kind' => $kind, 'document' => $document['source_path'] ?? $document['slug']), array(), $consumers);
        }
        foreach ($plan['writes'] as $write) {
            if (!str_ends_with(strtolower($write['target_path']), '.css') || 'utf8' !== $write['payload']['encoding']) continue;
            $content = $write['canonical_payload'] ?? $write['payload']['data'];
            preg_match_all('/\{\{wordpress-site-plan:asset:([^}]+)\}\}/', $content, $matches);
            foreach (array_unique($matches[1]) as $token) $consumers[$token][] = array('kind' => 'stylesheet', 'target_path' => $write['target_path'], 'count' => substr_count($content, WordPressSitePlan::TOKEN_PREFIX . $token . '}}'));
        }
        $productImages = ProductImages::referencedPaths($plan);
        foreach ($plan['assets'] as $asset) {
            if (isset($productImages[$asset['source_path']]) && ProductImages::isImage($asset)) $consumers[$asset['token']][] = array('kind' => 'declaration', 'type' => 'products', 'source_path' => $asset['source_path']);
        }
        return $consumers;
    }

    /** Walk one document at a time without leaving self-referencing closures. */
    private static function visitBlocks(array $blocks, array $document, array $path, array &$consumers): void
    {
        foreach ($blocks as $index => $block) {
            $position = array_merge($path, array($index));
            $record = $document + array('block_name' => $block['blockName'], 'block_path' => $position);
            self::recordValue($block['attrs'], '', $record, $consumers);
            $html = implode('', array_filter($block['innerContent'], 'is_string'));
            // Core/image URL is sourced from its saved img, not comment JSON.
            if ('core/image' === $block['blockName']) {
                $html = (string) preg_replace_callback('/<img\b[^>]*\bsrc=["\']([^"\']*)["\'][^>]*>/i', static function (array $match) use ($record, &$consumers): string {
                    self::recordValue(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), 'url', $record, $consumers);
                    return '';
                }, $html);
            }
            self::recordValue($html, 'innerHTML', $record, $consumers);
            self::visitBlocks($block['innerBlocks'], $document, $position, $consumers);
        }
    }

    private static function recordValue(mixed $value, string $attribute, array $record, array &$consumers): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) self::recordValue($item, '' === $attribute ? (string) $key : $attribute . '.' . $key, $record, $consumers);
            return;
        }
        if (!is_string($value)) return;
        preg_match_all('/\{\{wordpress-site-plan:asset:([^}]+)\}\}/', $value, $matches);
        foreach (array_unique($matches[1]) as $token) $consumers[$token][] = $record + array('attribute_path' => $attribute, 'count' => substr_count($value, WordPressSitePlan::TOKEN_PREFIX . $token . '}}'));
    }

    /**
     * SVGs whose text needs an embedded web font. The font is embedded into
     * the theme write, and an SVG served as an image cannot load fonts from
     * elsewhere, so these stay theme assets even when a block references them.
     *
     * @param array<string,mixed> $plan @return array<string,true>
     */
    public static function fontEmbeddingSvgs(array $plan): array
    {
        return array_fill_keys(array_column($plan['theme']['font_materialization']['webfont_contract']['svg_consumers'] ?? array(), 'source_path'), true);
    }

    /** @param list<array<string,mixed>> $consumers @param array<string,true>|null $unreferenced @param array<string,true> $fontEmbeddingSvgs */
    public static function destination(array $consumers, array $asset, ?array $unreferenced = null, array $fontEmbeddingSvgs = array()): string
    {
        // A withheld asset has no payload, so there is nothing to materialize.
        if (!CompiledAssets::hasPayload($asset)) return 'none';
        if (EmbeddedDocument::ROLE === ($asset['role'] ?? null) && str_starts_with($asset['target_path'], EmbeddedDocument::TARGET_DIRECTORY)) {
            foreach ($consumers as $consumer) {
                if ('core/embed' === ($consumer['block_name'] ?? null) && 'url' === ($consumer['attribute_path'] ?? null)) return 'theme';
            }
            return 'none';
        }
        if (isset($fontEmbeddingSvgs[$asset['source_path'] ?? ''])) return 'theme';
        foreach ($consumers as $consumer) if ('block' === $consumer['kind']) return 'media_library';
        if (null !== $unreferenced && isset($unreferenced[$asset['token'] ?? ''])) return 'none';
        return 'theme';
    }

    /**
     * Why an asset bound for the media library still needs a theme write: a
     * stylesheet that consumes it has no portable relative URL to an upload,
     * so each stylesheet consumer is an explicit, counted fallback.
     *
     * @param list<array<string,mixed>> $consumers @return list<array<string,mixed>>
     */
    public static function themeWriteReasons(array $consumers, string $destination): array
    {
        if ('media_library' !== $destination) return array();
        $reasons = array();
        foreach ($consumers as $consumer) {
            if ('stylesheet' === $consumer['kind']) $reasons[] = array('reason' => 'attachment_url_required', 'target_path' => $consumer['target_path'], 'count' => $consumer['count']);
            if ('declaration' === $consumer['kind']) $reasons[] = array('reason' => 'product_image_reference', 'source_path' => $consumer['source_path']);
        }
        return $reasons;
    }

    /**
     * Image assets no plan member references. Static references are declared
     * tokens only, and plan metadata (featured images, reports) names assets
     * by target path, so an image whose token and target path are absent from
     * every page, template, part, pattern, menu, theme, runtime record and
     * other write is unreachable. Script references must be proven before
     * absence counts. An image's own write never references it; an SVG write
     * can reference another image, so pruned SVGs stop counting until the set
     * is stable.
     *
     * @param array<string,mixed> $plan
     * @return array<string,true>|null Null when unreferenced assets cannot be proven.
     */
    public static function unreferencedImages(array $plan): ?array
    {
        if ('proven' !== ($plan['reference_semantics']['dynamic_script_references'] ?? null)) return null;
        $images = array();
        $productImages = ProductImages::referencedPaths($plan);
        foreach ($plan['assets'] as $asset) {
            if (isset($productImages[$asset['source_path']])) continue;
            if ('asset' === ($asset['kind'] ?? null) && str_starts_with((string) ($asset['mime_type'] ?? ''), 'image/')) $images[$asset['token']] = $asset['target_path'];
        }
        if (array() === $images) return array();
        $imageTargets = array_flip($images);
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $base = json_encode(array_diff_key($plan, array('assets' => true, 'reference_tokens' => true, 'writes' => true, 'plan_identity' => true)), $flags)
            . json_encode(array_values(array_filter($plan['writes'], static fn(array $write): bool => !isset($imageTargets[$write['target_path']]) && 'theme_bootstrap' !== ($write['kind'] ?? null) && !str_starts_with($write['target_path'], EmbeddedDocument::TARGET_DIRECTORY))), $flags);
        $imagePayloads = array();
        foreach ($plan['writes'] as $write) if (isset($imageTargets[$write['target_path']]) && 'utf8' === ($write['payload']['encoding'] ?? null)) $imagePayloads[$write['target_path']] = (string) ($write['canonical_payload'] ?? $write['payload']['data'] ?? '');
        // Scan each text once for the references it makes rather than
        // rescanning the whole plan for every image. A reference the scan
        // cannot represent is searched literally.
        // Only image tokens and targets are looked up, so each scan keeps just
        // those hits rather than every token and quoted string it encloses.
        $wanted = array('tokens' => array_fill_keys(array_map('strval', array_keys($images)), true), 'quoted' => $imageTargets);
        $baseReferences = self::references($base, $wanted);
        $payloadReferences = array_map(static fn (string $payload): array => self::references($payload, $wanted), $imagePayloads);
        $unreferenced = array();
        do {
            $tokens = $baseReferences['tokens'];
            $quoted = $baseReferences['quoted'];
            $texts = array($base);
            foreach ($imagePayloads as $target => $payload) {
                if (isset($unreferenced[$imageTargets[$target]])) continue;
                $texts[] = $payload;
                $tokens += $payloadReferences[$target]['tokens'];
                $quoted += $payloadReferences[$target]['quoted'];
            }
            $next = array();
            foreach ($images as $token => $target) {
                $referenced = !str_contains((string) $token, '}') && !str_contains($target, '"')
                    ? isset($tokens[(string) $token]) || isset($quoted[$target])
                    : self::contains($texts, WordPressSitePlan::TOKEN_PREFIX . $token . '}}') || self::contains($texts, '"' . $target . '"');
                if (!$referenced) $next[$token] = true;
            }
            $stable = $next === $unreferenced;
            $unreferenced = $next;
        } while (!$stable);
        return $unreferenced;
    }

    /**
     * The wanted asset tokens a text references, and the wanted quote-free
     * strings it encloses in double quotes, overlapping enclosures included:
     * exactly the values `str_contains()` finds for a `}`-free token or
     * `"`-free target.
     *
     * The text is most of the serialized plan, and JSON quotes every key and
     * value in it, so the scan walks delimiters and never lists the enclosures.
     *
     * @param array{tokens: array<string,mixed>, quoted: array<string,mixed>} $wanted
     * @return array{tokens: array<string,true>, quoted: array<string,true>}
     */
    private static function references(string $text, array $wanted): array
    {
        $references = array('tokens' => array(), 'quoted' => array());
        $prefix = strlen(WordPressSitePlan::TOKEN_PREFIX);
        for ($offset = 0; false !== ($start = strpos($text, WordPressSitePlan::TOKEN_PREFIX, $offset));) {
            $offset = $start + $prefix;
            $end = strpos($text, '}', $offset);
            if (false === $end) break;
            if ('}' !== ($text[$end + 1] ?? '')) continue;
            $token = substr($text, $offset, $end - $offset);
            if (isset($wanted['tokens'][$token])) $references['tokens'][$token] = true;
        }
        // A quote closes one enclosure and opens the next.
        $lengths = array_fill_keys(array_map(static fn (int|string $value): int => strlen((string) $value), array_keys($wanted['quoted'])), true);
        for ($open = strpos($text, '"'); false !== $open && false !== ($close = strpos($text, '"', $open + 1)); $open = $close) {
            $length = $close - $open - 1;
            if (!isset($lengths[$length])) continue;
            $value = substr($text, $open + 1, $length);
            if (isset($wanted['quoted'][$value])) $references['quoted'][$value] = true;
        }
        return $references;
    }

    /** @param list<string> $texts */
    private static function contains(array $texts, string $needle): bool
    {
        foreach ($texts as $text) if (str_contains($text, $needle)) return true;
        return false;
    }

    /**
     * Records every asset's consumers, destination and theme-write reasons on
     * the finished plan. An image nothing references and a stylesheet no view
     * loads are not materialized; the row and token remain so the plan still reports what the source carried.
     *
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    public static function assign(array $plan): array
    {
        $consumers = self::inventory($plan);
        $unreferenced = array_merge(self::unreferencedImages($plan) ?? array(), DocumentScripts::unreferencedInline($plan), UndeliveredStylesheets::tokens($plan));
        $fontEmbeddingSvgs = self::fontEmbeddingSvgs($plan);
        $unwritten = array();
        foreach ($plan['assets'] as &$asset) {
            $asset['consumers'] = $consumers[$asset['token']] ?? array();
            $asset['destination'] = self::destination($asset['consumers'], $asset, $unreferenced, $fontEmbeddingSvgs);
            $asset['theme_write_reasons'] = self::themeWriteReasons($asset['consumers'], $asset['destination']);
            if ('none' === $asset['destination']) $unwritten[$asset['target_path']] = true;
        }
        unset($asset);
        if (array() !== $unwritten) $plan['writes'] = array_values(array_filter($plan['writes'], static fn(array $write): bool => !isset($unwritten[$write['target_path']])));
        return $plan;
    }
}
