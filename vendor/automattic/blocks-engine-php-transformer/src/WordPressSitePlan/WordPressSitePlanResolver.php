<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use InvalidArgumentException;

/** Resolves declared asset tokens using explicit runtime destination context. */
final class WordPressSitePlanResolver
{
    public const RESOLUTION_SCHEMA = 'blocks-engine/wordpress-site-plan-resolution/v1';
    /** @param array<string,mixed> $plan @param array<string,mixed> $context @return array<string,mixed> */
    public function resolve(array $plan, array $context): array
    {
        WordPressSitePlan::assertValid($plan);
        if (($plan['plan_identity'] ?? null) !== WordPressSitePlan::planIdentity($plan)) throw new InvalidArgumentException('WordPress site plan identity is stale.');
        if (isset($context['approved_plan_identity'])) {
            if (!is_array($context['approved_plan_identity']) || $context['approved_plan_identity'] !== WordPressSitePlan::planIdentity($plan)) throw new InvalidArgumentException('WordPress site plan does not match the externally approved plan identity.');
        }
        if (isset($plan['resolution'])) throw new InvalidArgumentException('WordPress site plan is already a resolved projection.');
        if (true === ($context['require_proven_dynamic_client_assets'] ?? false) && 'not_proven' === ($plan['reference_semantics']['dynamic_client_assets']['status'] ?? null)) throw new InvalidArgumentException('WordPress site plan cannot prove dynamic client asset references.');
        $capabilities = self::normalizeRuntimeCapabilities($context['runtime_capabilities'] ?? array());
        $unsupportedOptional = self::unsupportedOptionalCapabilities($plan['runtime_declarations'], $capabilities);
        $themeUri = self::normalizeThemeUri($context['theme_uri'] ?? null);
        $attachments = self::normalizeAttachments($context['attachment_resolutions'] ?? array(), $plan['assets']);
        $references = self::references($plan['reference_tokens'], $themeUri, $attachments);
        foreach ($plan['pages'] as &$page) {
            $page['resolved_block_markup'] = self::resolveMarkup($page['canonical_block_markup'], $references, $attachments);
            // Bound post fields render the same references as block markup.
            foreach ($page['metadata']['post_meta'] ?? array() as $key => $value) if (is_string($value)) $page['metadata']['post_meta'][$key] = self::resolvePayload($value, $references);
        }
        unset($page);
        foreach ($plan['template_parts'] as &$part) $part['resolved_block_markup'] = self::resolveMarkup($part['canonical_block_markup'], $references, $attachments);
        unset($part);
        foreach ($plan['templates'] as &$template) $template['resolved_block_markup'] = self::resolveMarkup($template['canonical_block_markup'], $references, $attachments);
        unset($template);
        foreach ($plan['menus'] as &$menu) if (is_string($menu['block_markup'] ?? null)) $menu['resolved_block_markup'] = self::resolvePayload($menu['block_markup'], $references);
        unset($menu);
        if (isset($plan['synced_patterns'])) foreach ($plan['synced_patterns'] as &$pattern) $pattern['resolved_block_markup'] = self::resolveMarkup($pattern['canonical_block_markup'], $references, $attachments);
        unset($pattern);
        // Resolve provider anchors against the actual materialized documents,
        // not the captured source aliases used for archive reporting.
        $bindingDocuments = array_merge($plan['pages'], $plan['template_parts'], $plan['synced_patterns'] ?? array(), $plan['templates']);
        $findings = array();
        $plan['runtime_declarations'] = self::resolveEntityBindings($plan['runtime_declarations'], $bindingDocuments, $references, $attachments, $findings);
        $plan['runtime_entity_resolution'] = self::resolveManifestEntities($plan['runtime_declarations'], $plan['runtime_entity_records'], $bindingDocuments, $references, $attachments, $findings);
        $resolvedTargets = array();
        foreach ($plan['assets'] as $asset) if (isset($attachments[$asset['token']])) $resolvedTargets[$asset['target_path']] = true;
        $plan['writes'] = array_values(array_filter($plan['writes'], static fn(array $write): bool => !isset($resolvedTargets[$write['target_path']])));
        $tokensById = array_column($plan['reference_tokens'], null, 'token');
        foreach ($plan['writes'] as &$write) if ('utf8' === $write['payload']['encoding']) { $write['canonical_payload'] = $write['payload']['data']; $write['canonical_payload_hash'] = WordPressSitePlan::contentHash($write['canonical_payload']); $write['payload']['data'] = self::resolveIndexedWritePayload($write['canonical_payload'], $tokensById, $themeUri, $write['target_path'], $attachments); $write['payload_hash'] = WordPressSitePlan::contentHash($write['payload']['data']); }
        unset($write);
        foreach (array('pages', 'template_parts') as $documents) foreach ($plan[$documents] as &$document) foreach (array('links', 'scripts') as $kind) { if (!is_array($document['document_metadata'][$kind] ?? null)) continue; foreach ($document['document_metadata'][$kind] as &$declaration) if (is_string($declaration['asset_reference'] ?? null)) $declaration['resolved_url'] = self::resolvePayload($declaration['asset_reference'], $references); }
        unset($declaration, $document);
        $plan['resolution'] = array('schema' => self::RESOLUTION_SCHEMA, 'theme_uri' => $themeUri, 'runtime_capabilities' => $capabilities, 'asset_publication_references' => self::publicationReferences($plan['runtime_declarations'], $plan['reference_tokens'], $plan['writes'], $themeUri, $attachments), 'unsupported_optional_capabilities' => $unsupportedOptional);
        if (array() !== $attachments) $plan['resolution']['attachment_resolutions'] = $attachments;
        if (array() !== $findings) return WordPressSitePlan::withFindings($plan, $findings);
        WordPressSitePlan::assertValid($plan);
        return $plan;
    }

    /** @param mixed $value @param array<int,array<string,mixed>> $assets @return array<string,array{id:int,url:string}> */
    public static function normalizeAttachments(mixed $value, array $assets): array
    {
        if (!is_array($value)) throw new InvalidArgumentException('Attachment resolutions must be a token map.');
        $byToken = array_column($assets, null, 'token');
        foreach ($value as $token => $attachment) {
            $url = is_array($attachment) ? ($attachment['url'] ?? null) : null;
            $parts = is_string($url) ? parse_url($url) : false;
            if ('media_library' !== ($byToken[$token]['destination'] ?? null) || !is_array($attachment) || array_diff(array_keys($attachment), array('id', 'url')) || !is_int($attachment['id'] ?? null) || $attachment['id'] < 1 || !is_string($url) || preg_match('/[\x00-\x20\x7f"\'<>\\\\]/', $url) || !is_array($parts) || !in_array($parts['scheme'] ?? null, array('http', 'https'), true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) throw new InvalidArgumentException('Invalid attachment resolution or non-media asset token.');
        }
        ksort($value, SORT_STRING);
        return $value;
    }

    /** Bind attachment IDs, then resolve URLs unless publishing portable theme markup. */
    public static function resolveMarkup(string $markup, array $references, array $attachments = array(), bool $preserveTokens = false): string
    {
        if (array() === $attachments) return $preserveTokens ? $markup : self::resolvePayload($markup, $references);
        $runtime = new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
        $visit = static function (array $blocks) use (&$visit, $runtime, $attachments): array {
            foreach ($blocks as &$block) {
                $attrs = &$block['attrs'];
                $name = $block['blockName'];
                $field = 'core/media-text' === $name ? 'mediaUrl' : ('core/video' === $name ? 'src' : 'url');
                $url = $attrs[$field] ?? '';
                if (in_array($name, array('core/image', 'core/media-text'), true) && preg_match('/<img\b[^>]*\bsrc=["\']([^"\']*)["\']/i', $block['innerHTML'], $match)) $url = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
                if ('core/video' === $name && preg_match('/<video\b[^>]*\bsrc=["\']([^"\']*)["\']/i', $block['innerHTML'], $match)) $url = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
                foreach ($attachments as $token => $attachment) {
                    $canonical = WordPressSitePlan::TOKEN_PREFIX . $token . '}}';
                    if ($url === $canonical && in_array($name, array('core/image', 'core/cover', 'core/media-text', 'core/video'), true)) {
                        $attrs['core/media-text' === $name ? 'mediaId' : 'id'] = $attachment['id'];
                        $attrs[$field] = $canonical;
                        if (in_array($name, array('core/image', 'core/cover'), true) || ('core/media-text' === $name && 'image' === ($attrs['mediaType'] ?? null))) {
                            $classes = array('wp-image-' . $attachment['id']);
                            if ('core/media-text' === $name) $classes[] = 'size-' . (($attrs['mediaSizeSlug'] ?? '') ?: 'full');
                            // Cover innerHTML/innerContent exclude inner blocks; only its background image owns this ID.
                            $selector = 'core/cover' === $name ? 'wp-block-cover__image-background' : null;
                            $addClass = static fn(string $html): string => self::bindImageClasses($html, $classes, $selector, 'core/media-text' === $name);
                            $block['innerHTML'] = $addClass($block['innerHTML']);
                            foreach ($block['innerContent'] as &$piece) if (is_string($piece)) $piece = $addClass($piece);
                            unset($piece);
                        }
                    }
                    if (($attrs['style']['background']['backgroundImage']['url'] ?? null) === $canonical) {
                        $attrs['style']['background']['backgroundImage']['id'] = $attachment['id'];
                        $attrs['style']['background']['backgroundImage']['source'] = 'file';
                    }
                }
                unset($attrs);
                $block['innerBlocks'] = $visit($block['innerBlocks']);
            }
            unset($block);
            return $blocks;
        };
        $bound = $runtime->serializeBlocks($visit($runtime->parseBlocks($markup)));
        return $preserveTokens ? $bound : self::resolvePayload($bound, $references);
    }

    /** @param array<int,string> $classes */
    private static function bindImageClasses(string $html, array $classes, ?string $selector, bool $replaceSize): string
    {
        return (string) preg_replace_callback('/<img\b[^>]*>/i', static function (array $match) use ($classes, $selector, $replaceSize): string {
            $tag = $match[0];
            $hasClass = preg_match('/\bclass=(["\'])(.*?)\1/s', $tag, $attribute);
            $existing = $hasClass ? preg_split('/\s+/', trim($attribute[2]), -1, PREG_SPLIT_NO_EMPTY) : array();
            if (null !== $selector && !in_array($selector, $existing, true)) return $tag;
            $existing = array_values(array_filter($existing, static fn(string $class): bool => !preg_match('/^wp-image-\d+$/', $class) && (!$replaceSize || !str_starts_with($class, 'size-'))));
            $value = implode(' ', array_merge($existing, $classes));
            if ($hasClass) return (string) preg_replace_callback('/\bclass=(["\'])(.*?)\1/s', static fn(array $attribute): string => 'class=' . $attribute[1] . $value . $attribute[1], $tag, 1);
            return substr($tag, 0, 4) . ' class="' . $value . '"' . substr($tag, 4);
        }, $html);
    }

    /**
     * Project a canonical byte offset into the resolved document. Token-only
     * resolution is prefix-local. Attachment resolution re-serializes blocks,
     * so a prefix ending inside an open parent block would not serialize like
     * the whole document; mark the offset and resolve the whole document instead.
     * The marker itself can affect attachment rewriting (e.g. its `>` can end
     * a partial img tag). In that case the marker cannot prove the offset.
     *
     * @param array<string,string> $references @param array<string,array{id:int,url:string}> $attachments
     */
    private static function resolvedOffset(string $canonical, int $offset, string $resolved, array $references, array $attachments): ?int
    {
        if (array() === $attachments) return strlen(self::resolveMarkup(substr($canonical, 0, $offset), $references));
        $marker = '<!-- blocks-engine-binding-anchor-' . bin2hex(random_bytes(8)) . ' -->';
        $marked = self::resolveMarkup(substr($canonical, 0, $offset) . $marker . substr($canonical, $offset), $references, $attachments);
        $position = strpos($marked, $marker);
        if (false === $position || substr_count($marked, $marker) !== 1 || str_replace($marker, '', $marked) !== $resolved) return null;
        return $position;
    }

    /** @param array<string,string> $references */
    public static function resolvePayload(string $content, array $references): string
    {
        $resolved = strtr($content, $references);
        if (str_contains($resolved, WordPressSitePlan::TOKEN_PREFIX)) throw new InvalidArgumentException('WordPress site plan contains unresolved reference tokens.');
        return $resolved;
    }
    /** @param array<int,array<string,mixed>> $tokens */
    public static function resolveWritePayload(string $content, array $tokens, string $themeUri, string $targetPath, array $attachments = array()): string
    {
        return self::resolveIndexedWritePayload($content, array_column($tokens, null, 'token'), $themeUri, $targetPath, $attachments);
    }
    /** Resolve only references actually used by this write. @param array<string,array<string,mixed>> $tokensById */
    private static function resolveIndexedWritePayload(string $content, array $tokensById, string $themeUri, string $targetPath, array $attachments = array()): string
    {
        $tokens = self::tokensInPayload($content, $tokensById);
        if (array() !== $attachments && (str_starts_with($targetPath, 'templates/') || str_starts_with($targetPath, 'parts/'))) return self::resolveMarkup($content, array(), $attachments, true);
        if ('functions.php' === $targetPath) {
            // Publish only IDs: the generated runtime looks up URLs on the current host.
            // Only tokens functions.php already lists in its template asset table are published.
            $ids = array();
            foreach ($attachments as $token => $attachment) {
                $key = WordPressSitePlan::TOKEN_PREFIX . $token . '}}';
                if (str_contains($content, $key)) $ids[$key] = $attachment['id'];
            }
            if (array() === $ids) return $content;
            return str_replace('$blocks_engine_template_attachment_ids = array();', '$blocks_engine_template_attachment_ids = ' . var_export($ids, true) . ';', $content);
        }
        if (str_starts_with($targetPath, 'templates/') || str_starts_with($targetPath, 'parts/')) return $content;
        if (str_ends_with(strtolower($targetPath), '.css')) $content = self::resolveCustomPropertyTokens($content, $tokens, $themeUri, $attachments);
        return self::resolvePayload($content, self::referencesForWrite($tokens, $themeUri, $targetPath, $attachments));
    }
    /**
     * A relative url() inside a custom property resolves against the stylesheet
     * that substitutes the var(), not the one declaring it, so a stylesheet-relative
     * path breaks whenever the consumer lives elsewhere. These tokens resolve to
     * the theme's root-relative URL, which survives a host change like the
     * relative paths do; attachments on another host keep their absolute URL.
     * @param array<int,array<string,mixed>> $tokens
     */
    private static function resolveCustomPropertyTokens(string $css, array $tokens, string $themeUri, array $attachments): string
    {
        if (!str_contains($css, WordPressSitePlan::TOKEN_PREFIX)) return $css;
        $theme = parse_url($themeUri);
        $themePath = rtrim(is_array($theme) ? (string) ($theme['path'] ?? '') : '', '/');
        $references = array();
        foreach ($tokens as $reference) {
            if (!is_array($reference) || !is_string($reference['token'] ?? null) || !is_string($reference['target_path'] ?? null)) continue;
            $url = $themePath . '/' . self::encodeAssetPath($reference['target_path']);
            $attachment = $attachments[$reference['token']]['url'] ?? null;
            if (is_string($attachment)) {
                $parts = parse_url($attachment);
                $sameHost = is_array($theme) && is_array($parts) && isset($parts['path']) && ($theme['scheme'] ?? null) === ($parts['scheme'] ?? null) && ($theme['host'] ?? null) === ($parts['host'] ?? null) && ($theme['port'] ?? null) === ($parts['port'] ?? null);
                $url = $sameHost ? $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '') : $attachment;
            }
            $references[WordPressSitePlan::TOKEN_PREFIX . $reference['token'] . '}}'] = $url;
        }
        return preg_replace_callback(self::CUSTOM_PROPERTY_DECLARATION, static fn(array $match): string => strtr($match[0], $references), $css) ?? $css;
    }
    /** @param array<string,array<string,mixed>> $tokensById @return array<int,array<string,mixed>> */
    private static function tokensInPayload(string $content, array $tokensById): array
    {
        preg_match_all('/' . preg_quote(WordPressSitePlan::TOKEN_PREFIX, '/') . '([^{}]+)\}\}/', $content, $matches);
        $used = array();
        foreach (array_unique($matches[1]) as $id) if (isset($tokensById[$id])) $used[] = $tokensById[$id];
        return $used;
    }
    /** A custom-property declaration up to its terminating `;` or `}`; quoted strings and plan tokens are opaque. */
    private const CUSTOM_PROPERTY_DECLARATION = '/(?<=[{;\s])--[A-Za-z0-9_-]+\s*:(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\{\{[^{}]*\}\}|[^;{}"\'])*/';
    /**
     * The bytes `resolveWritePayload()` will publish, when they do not depend on
     * the destination: stylesheets resolve tokens to relative paths, and a write
     * without tokens is published as is. Other token-bearing writes resolve to
     * the theme URI, so their bytes are unknown before resolution (null).
     * @param array<int,array<string,mixed>> $tokens
     */
    public static function destinationIndependentPayload(string $content, array $tokens, string $targetPath): ?string
    {
        if ('functions.php' === $targetPath || str_starts_with($targetPath, 'templates/') || str_starts_with($targetPath, 'parts/') || !str_contains($content, WordPressSitePlan::TOKEN_PREFIX)) return $content;
        if (!str_ends_with(strtolower($targetPath), '.css')) return null;
        $tokens = self::tokensInPayload($content, array_column($tokens, null, 'token'));
        // Custom-property tokens resolve to the theme's root-relative URL.
        if (self::resolveCustomPropertyTokens($content, $tokens, '', array()) !== $content) return null;
        $resolved = strtr($content, self::referencesForWrite($tokens, '', $targetPath));
        return str_contains($resolved, WordPressSitePlan::TOKEN_PREFIX) ? null : $resolved;
    }
    /** @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $pages @param array<string,string> $references @param list<array<string,mixed>> $findings @return array<int,array<string,mixed>> */
    private static function resolveEntityBindings(array $declarations, array $pages, array $references, array $attachments, array &$findings, bool $normalize = true): array
    {
        $pagesBySource = array_column($pages, null, 'source_path');
        $canonicalIndexes = array(); $resolvedIndexes = array();
        foreach ($declarations as $declarationIndex => $declaration) {
            if (!is_array($declaration['payload']['entities'] ?? null)) continue;
            foreach ($declaration['payload']['entities'] as $entityIndex => $entity) {
                if (!is_array($entity['bindings'] ?? null)) continue;
                $entity = EntityMarkup::map($entity, static fn(string $markup): string => self::resolveMarkup($markup, $references, $attachments));
                $lostBinding = false;
                foreach ($entity['bindings'] as $bindingIndex => $binding) {
                    if (!is_array($binding) || 'generic/block-binding/v1' !== ($binding['schema'] ?? null) || !is_string($binding['source_path'] ?? null) || !is_string($binding['search_block_markup'] ?? null) || !is_int($binding['occurrence'] ?? null)) continue;
                    $page = $pagesBySource[$binding['source_path']] ?? null;
                    if (!is_array($page) || !is_string($page['canonical_block_markup'] ?? null) || !is_string($page['resolved_block_markup'] ?? null)) continue;
                    $canonical = $page['canonical_block_markup']; $resolved = $page['resolved_block_markup'];
                    $canonicalIndex = $canonicalIndexes[$binding['source_path']] ??= new BlockMarkupIndex($canonical);
                    $resolvedIndex = $resolvedIndexes[$binding['source_path']] ??= new BlockMarkupIndex($resolved);
                    $canonicalOffset = BindingAnchors::occurrenceOffset($canonical, $binding['search_block_markup'], $binding['occurrence']);
                    $canonicalRange = null;
                    foreach ($canonicalIndex->ranges() as $candidate) if ($candidate['offset'] === $canonicalOffset && $binding['search_block_markup'] === substr($canonical, $candidate['offset'], $candidate['length'])) { $canonicalRange = $candidate; break; }
                    if (null === $canonicalRange) throw new InvalidArgumentException('WordPress site plan runtime binding cannot be resolved from its canonical source document anchor.');
                    $search = self::resolveMarkup($binding['search_block_markup'], $references, $attachments);
                    $resolvedOffset = self::resolvedOffset($canonical, $canonicalOffset, $resolved, $references, $attachments);
                    $projected = $binding;
                    $projected['search_block_markup'] = $search;
                    $matched = null === $resolvedOffset ? null : BindingAnchors::atOffset($projected, $resolvedIndex, $resolvedOffset);
                    if (null === $matched) {
                        // Attachment serialization can change when the probe lands inside
                        // HTML that the attachment class rewrite scans. Recover by ordinal
                        // among complete blocks, never by guessing across a count change.
                        $before = self::matchingBlockOffsets($canonicalIndex, $binding['search_block_markup']);
                        $after = self::matchingBlockOffsets($resolvedIndex, $search);
                        $ordinal = array_search($canonicalOffset, $before, true);
                        if (false !== $ordinal && count($before) === count($after)) $matched = BindingAnchors::atOffset($projected, $resolvedIndex, $after[$ordinal]);
                    }
                    if (null === $matched) {
                        preg_match('/^<!--\s*wp:([^\s>]+?)(?=\s|\/-->)/', $binding['search_block_markup'], $name);
                        $blockName = $name[1] ?? 'unknown';
                        $findings[] = array(
                            'code' => 'runtime_binding_resolved_anchor_detached',
                            'severity' => 'error',
                            'unit' => 'runtime_binding',
                            'source_path' => $binding['source_path'],
                            'entity_id' => $entity['id'] ?? $entity['slug'] ?? $entity['form']['id'] ?? null,
                            'block_name' => str_contains($blockName, '/') ? $blockName : 'core/' . $blockName,
                            'message' => 'The resolved document has no unambiguous match for the runtime binding; the binding was omitted.',
                        );
                        unset($entity['bindings'][$bindingIndex]);
                        $lostBinding = true;
                        continue;
                    }
                    $entity['bindings'][$bindingIndex] = $matched;
                }
                if ($lostBinding) {
                    // Keep an explicit empty list so consumers replace, not reuse, canonical bindings.
                    $entity['bindings'] = array_values($entity['bindings']);
                    // A script proof cannot outlive its last binding on the source.
                    if (!empty($entity['superseded_scripts'])) {
                        $sources = array_column($entity['bindings'], 'source_path');
                        $entity['superseded_scripts'] = array_values(array_filter($entity['superseded_scripts'], static fn(array $script): bool => in_array($script['source_path'], $sources, true)));
                    }
                }
                $declarations[$declarationIndex]['payload']['entities'][$entityIndex] = $entity;
            }
        }
        foreach ($declarations as &$declaration) unset($declaration['payload_hash'], $declaration['content_hash']);
        unset($declaration);
        return $normalize ? RuntimeDeclarations::normalizeList($declarations, false, true) : $declarations;
    }

    /** @return list<int> */
    private static function matchingBlockOffsets(BlockMarkupIndex $index, string $search): array
    {
        $offsets = array();
        foreach ($index->ranges() as $range) {
            if ($range['length'] === strlen($search) && substr_compare($index->markup, $search, $range['offset'], $range['length']) === 0) $offsets[] = $range['offset'];
        }
        return $offsets;
    }
    /** @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $records @param array<int,array<string,mixed>> $pages @param array<string,string> $references @param list<array<string,mixed>> $findings @return array<int,array<string,mixed>> */
    private static function resolveManifestEntities(array $declarations, array $records, array $pages, array $references, array $attachments, array &$findings): array
    {
        $resolved = array();
        foreach ($declarations as $declaration) {
            $payload = $declaration['payload'] ?? null;
            if (!is_array($payload) || RuntimeEntityManifest::SCHEMA !== ($payload['schema'] ?? null)) continue;
            $entities = RuntimeEntityManifest::resolve($payload, $records);
            $expanded = self::resolveEntityBindings(array(array('payload' => array('entities' => $entities))), $pages, $references, $attachments, $findings, false);
            $resolved[] = array('reconciliation_identity' => $declaration['reconciliation_identity'], 'kind' => $declaration['kind'], 'type' => $declaration['type'] ?? null, 'entity_schema' => $payload['entity_schema'], 'entities' => $expanded[0]['payload']['entities']);
        }
        return $resolved;
    }
    public static function normalizeThemeUri(mixed $value): string
    {
        if (!is_string($value) || '' === $value || preg_match('/[\x00-\x20\x7f]/', $value) || false === ($parts = parse_url($value))) throw new InvalidArgumentException('WordPress site plan resolution requires a valid theme_uri.');
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), array('http', 'https'), true) || '' === $parts['host']) throw new InvalidArgumentException('WordPress site plan resolution requires an absolute http(s) theme_uri without credentials, query, or fragment.');
        if (isset($parts['port']) && (!is_int($parts['port']) || $parts['port'] < 1 || $parts['port'] > 65535)) throw new InvalidArgumentException('WordPress site plan resolution theme_uri has an invalid port.');
        $path = $parts['path'] ?? '';
        if (!is_string($path) || ('' !== $path && !str_starts_with($path, '/')) || str_contains($path, '\\') || preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)|%2f|%5c|%2e~i', $path)) throw new InvalidArgumentException('WordPress site plan resolution theme_uri has an ambiguous path.');
        $authority = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return strtolower($parts['scheme']) . '://' . $authority . rtrim($path, '/');
    }
    /** @param array<int,array<string,mixed>> $tokens @return array<string,string> */
    public static function references(array $tokens, string $themeUri, array $attachments = array()): array { $references = array(); foreach ($tokens as $reference) if (is_array($reference) && is_string($reference['token'] ?? null) && is_string($reference['target_path'] ?? null)) $references['{{wordpress-site-plan:asset:' . $reference['token'] . '}}'] = $attachments[$reference['token']]['url'] ?? $themeUri . '/' . self::encodeAssetPath($reference['target_path']); return $references; }
    /** @param array<int,array<string,mixed>> $tokens @return array<string,string> */
    public static function referencesForWrite(array $tokens, string $themeUri, string $origin, array $attachments = array()): array
    {
        // Block template files are parsed relative to the rendered page, not this
        // file. Their canonical tokens are resolved by the generated theme runtime.
        if (str_starts_with($origin, 'templates/') || str_starts_with($origin, 'parts/')) return array();
        if (!str_ends_with(strtolower($origin), '.css')) return self::references($tokens, $themeUri, $attachments);
        $references = array();
        foreach ($tokens as $reference) if (is_array($reference) && is_string($reference['token'] ?? null) && is_string($reference['target_path'] ?? null)) $references['{{wordpress-site-plan:asset:' . $reference['token'] . '}}'] = isset($attachments[$reference['token']]['url']) ? self::stylesheetAttachmentUrl($attachments[$reference['token']]['url'], $themeUri, $origin) : self::encodeAssetPath(self::relativePath($origin, $reference['target_path']));
        return $references;
    }
    /**
     * Theme files are not rewritten when a site moves, so an attachment on the
     * theme's own host is referenced relative to the stylesheet. Uploads and
     * themes move together; another host (a CDN) keeps its absolute URL.
     */
    private static function stylesheetAttachmentUrl(string $url, string $themeUri, string $origin): string
    {
        $theme = parse_url($themeUri); $attachment = parse_url($url);
        if (!is_array($theme) || !is_array($attachment) || !isset($theme['host'], $attachment['host'], $attachment['path'])) return $url;
        foreach (array('scheme', 'host', 'port') as $part) if (($theme[$part] ?? null) !== ($attachment[$part] ?? null)) return $url;
        $from = trim(($theme['path'] ?? '') . '/' . $origin, '/');
        $relative = self::relativePath($from, ltrim($attachment['path'], '/'));
        return $relative . (isset($attachment['query']) ? '?' . $attachment['query'] : '');
    }
    private static function encodeAssetPath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private static function relativePath(string $origin, string $target): string
    {
        $directory = self::directory($origin);
        $from = '.' === $directory ? array() : explode('/', $directory); $to = explode('/', $target);
        while (array() !== $from && array() !== $to && $from[0] === $to[0]) { array_shift($from); array_shift($to); }
        return str_repeat('../', count($from)) . implode('/', $to);
    }

    // Static Site Importer loads this file standalone; avoid new class dependencies.
    private static function directory(string $path): string
    {
        if ( '' === $path ) {
            return '';
        }
        $trimmed = rtrim($path, '/');
        $separator = strrpos($trimmed, '/');
        if ( false === $separator ) {
            return str_starts_with($path, '/') ? '/' : '.';
        }

        $directory = rtrim(substr($trimmed, 0, $separator), '/');
        return '' === $directory ? '/' : $directory;
    }

    /** @return array<int,string> */
    public static function normalizeRuntimeCapabilities(mixed $capabilities): array
    {
        if (!is_array($capabilities) || !array_is_list($capabilities) || array_filter($capabilities, static fn(mixed $capability): bool => !is_string($capability) || !preg_match('/^[a-z][a-z0-9_-]{0,127}$/', $capability)) || count($capabilities) !== count(array_unique($capabilities))) throw new InvalidArgumentException('WordPress site plan runtime capabilities must be a unique bounded list.');
        sort($capabilities, SORT_STRING); return $capabilities;
    }
    /** @param array<int,array<string,mixed>> $declarations @param array<int,string> $capabilities @return array<int,string> */
    public static function unsupportedOptionalCapabilities(array $declarations, array $capabilities): array
    {
        $unsupported = array(); foreach ($declarations as $declaration) if ('asset_publication' === ($declaration['kind'] ?? null) && !in_array($declaration['destination']['capability'], $capabilities, true)) { if ($declaration['destination']['required']) throw new InvalidArgumentException('WordPress site plan requires an unsupported runtime capability.'); $unsupported[] = $declaration['reconciliation_identity']; }
        sort($unsupported, SORT_STRING); return $unsupported;
    }
    /** @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $tokens @param array<int,array<string,mixed>> $writes @return array<int,array<string,mixed>> */
    public static function publicationReferences(array $declarations, array $tokens, array $writes, string $themeUri, array $attachments = array()): array
    {
        $tokensById = array_column($tokens, null, 'token');
        $writesByIdentity = array_column($writes, null, 'reconciliation_identity');
        $resolved = array();
        foreach ($declarations as $declaration) if ('asset_publication' === ($declaration['kind'] ?? null)) foreach ($declaration['reference_targets'] as $target) { $canonical = WordPressSitePlan::TOKEN_PREFIX . $target['token'] . '}}'; $write = $writesByIdentity[$target['write_reconciliation_identity']] ?? null; $references = is_array($write) && is_string($write['target_path'] ?? null) ? self::referencesForWrite(isset($tokensById[$target['token']]) ? array($tokensById[$target['token']]) : array(), $themeUri, $write['target_path'], $attachments) : array(); $url = $references[$canonical] ?? null; if (!is_string($url)) throw new InvalidArgumentException('Asset publication reference token is not declared.'); $resolved[] = array('declaration_reconciliation_identity' => $declaration['reconciliation_identity'], 'target_path' => $target['target_path'], 'write_reconciliation_identity' => $target['write_reconciliation_identity'], 'canonical_token' => $canonical, 'count' => $target['count'], 'context' => $target['context'], 'expected_resolved_url' => $url); }
        return $resolved;
    }
    /**
     * Prove a resolved plan's resolution: rebuild every reference, publication
     * reference, capability list and resolved payload from the canonical plan
     * and its resolution context, and require the plan to hold exactly those.
     * A canonical (unresolved) plan has nothing to prove.
     *
     * @param array<string,bool> $tokens @param array<string,array<string,mixed>> $writes
     */
    public static function assertResolved(array $plan, array $tokens, array $writes): void
    {
        if (!isset($plan['resolution'])) return;
        $resolution = $plan['resolution'];
        if (!is_array($resolution) || array_keys(array_diff_key($resolution, array('attachment_resolutions' => true))) !== array('schema', 'theme_uri', 'runtime_capabilities', 'asset_publication_references', 'unsupported_optional_capabilities') || self::RESOLUTION_SCHEMA !== ($resolution['schema'] ?? null) || !is_string($resolution['theme_uri'] ?? null) || !is_array($resolution['runtime_capabilities'] ?? null) || !is_array($resolution['asset_publication_references'] ?? null) || !is_array($resolution['unsupported_optional_capabilities'] ?? null) || self::normalizeThemeUri($resolution['theme_uri']) !== $resolution['theme_uri']) throw new InvalidArgumentException('WordPress site plan resolution is malformed or fabricated.');
        $attachments = self::normalizeAttachments($resolution['attachment_resolutions'] ?? array(), $plan['assets']);
        $references = self::references($plan['reference_tokens'], $resolution['theme_uri'], $attachments);
        $expectedPublicationReferences = self::publicationReferences($plan['runtime_declarations'], $plan['reference_tokens'], $plan['writes'], $resolution['theme_uri'], $attachments);
        try { $capabilities = self::normalizeRuntimeCapabilities($resolution['runtime_capabilities']); $unsupported = self::unsupportedOptionalCapabilities($plan['runtime_declarations'], $capabilities); } catch (InvalidArgumentException) { throw new InvalidArgumentException('WordPress site plan publication resolution is malformed or stale.'); }
        if ($resolution['runtime_capabilities'] !== $capabilities || $resolution['asset_publication_references'] !== $expectedPublicationReferences || $resolution['unsupported_optional_capabilities'] !== $unsupported) throw new InvalidArgumentException('WordPress site plan publication resolution is malformed or stale.');
        foreach (array('pages', 'template_parts', 'templates') as $kind) foreach ($plan[$kind] as $document) {
            if (!is_array($document) || !is_string($document['canonical_block_markup'] ?? null) || !is_string($document['resolved_block_markup'] ?? null) || self::resolveMarkup($document['canonical_block_markup'], $references, $attachments) !== $document['resolved_block_markup']) throw new InvalidArgumentException("WordPress site plan resolved {$kind} payload is not canonical.");
        }
        foreach ($plan['menus'] as $menu) if (is_string($menu['block_markup'] ?? null)) {
            if (!is_string($menu['resolved_block_markup'] ?? null) || self::resolvePayload($menu['block_markup'], $references) !== $menu['resolved_block_markup']) throw new InvalidArgumentException('WordPress site plan resolved navigation content is not canonical.');
        }
        foreach ($writes as $write) {
            if ('utf8' !== ($write['payload']['encoding'] ?? null)) { if (isset($write['canonical_payload'], $write['canonical_payload_hash'])) throw new InvalidArgumentException('WordPress site plan binary write cannot carry a resolution projection.'); continue; }
            if (!is_string($write['canonical_payload'] ?? null) || !WordPressSitePlan::hash($write['canonical_payload_hash'] ?? null) || $write['canonical_payload_hash'] !== WordPressSitePlan::contentHash($write['canonical_payload']) || self::resolveWritePayload($write['canonical_payload'], $plan['reference_tokens'], $resolution['theme_uri'], $write['target_path'], $attachments) !== $write['payload']['data']) throw new InvalidArgumentException('WordPress site plan resolved write payload is not canonical.');
            if (!LocalBrowserReferences::isVerbatimWrite($write['kind'], $write['target_path'])) LocalBrowserReferences::assertNoneInWrite($write['target_path'], $write['canonical_payload'], $write['source_path']);
        }
        self::assertResolvedMetadata($plan, $references);
    }
    /** @param array<string,string> $references */
    private static function assertResolvedMetadata(array $plan, array $references): void
    {
        foreach (array('pages', 'template_parts') as $kind) foreach ($plan[$kind] as $document) foreach (array_merge($document['document_metadata']['links'] ?? array(), $document['document_metadata']['scripts'] ?? array(), $document['document_metadata']['head']['elements'] ?? array()) as $declaration) {
            if (!is_array($declaration)) throw new InvalidArgumentException('WordPress site plan resolved metadata declaration is invalid.');
            if (is_string($declaration['asset_reference'] ?? null)) {
                if (!is_string($declaration['resolved_url'] ?? null) || self::resolvePayload($declaration['asset_reference'], $references) !== $declaration['resolved_url']) throw new InvalidArgumentException('WordPress site plan resolved metadata URL is missing, stale, or tampered.');
                continue;
            }
            if (array_key_exists('resolved_url', $declaration)) throw new InvalidArgumentException('WordPress site plan external metadata URL must not carry a resolved alias.');
        }
    }
}
