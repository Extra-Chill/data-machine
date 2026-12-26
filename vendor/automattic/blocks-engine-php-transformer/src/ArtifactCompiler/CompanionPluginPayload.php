<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\CarriedAsset;

/**
 * Producer for the WordPress companion-plugin payload.
 *
 * Packages generated block definitions into a product-neutral payload that a
 * WordPress materializer can turn into a theme-independent plugin.
 *
 * Contract (consumed by scaffold(), keys it reads):
 *   - site_slug   (string)  per-site naming; SSI may override at install time.
 *   - site_name   (string)  optional human-readable name; defaults to slug.
 *   - mu_plugin   (bool)    optional; emit as a must-use loader.
 *   - blocks[]    (array)   each: name, block_json, optional static render or
 *                            audited renderer identifier, view_js, assets{}.
 *   - preserved_js[] (array) each: content, handle, src, block, selector,
 *                            source_path. Populated from the generic runtime
 *                            island package for downstream plugin materialization.
 *
 * When the artifact carries no custom blocks (mapping still prefers
 * core/Automattic blocks with a core/html fallback, and no subtree qualified for
 * generation), the payload is empty and the compiler omits it. This class does
 * not decide what becomes a custom block; it packages two sources into the
 * scaffold contract: block types the artifact already declares via block.json,
 * and the static-render blocks the transformer generated at core/html fallbacks
 * (issue #497), which already arrive in the per-block shape.
 */
final class CompanionPluginPayload
{
    /**
     * Product-neutral contract identifier owned by Blocks Engine.
     */
    public const SCHEMA = 'blocks-engine/wordpress-companion-plugin/v1';

    /**
     * Build the companion-plugin payload from detected generated blocks.
     *
     * @param array<int, array<string, mixed>> $blockTypes      Block-type artifacts from BlockTypes::detect().
     * @param array<int, array<string, mixed>> $files           Normalized artifact files (carry content).
     * @param array<string, mixed>             $artifact        Raw artifact envelope (for site identity).
     * @param array<int, array<string, mixed>> $generatedBlocks     Static-render blocks generated at core/html fallbacks (issue #497).
     * @param array<string, mixed>             $runtimeIslandPackage Generic runtime-island package.
     * @param array<int, array<string, mixed>> $editorScripts Editor-only scripts for existing core blocks.
     * @param array<string, bool>               $themeOwnedRequiredScripts Theme-owned required scripts keyed by source path and selector.
     * @return array<string, mixed> Empty array when there are no generated blocks or scripts.
     */
    public function fromBlockTypes(array $blockTypes, array $files, array $artifact, array $generatedBlocks = array(), array $runtimeIslandPackage = array(), array $editorScripts = array(), array $themeOwnedRequiredScripts = array()): array
    {
        $blocks = array();
        $seenNames = array();
        foreach ( $blockTypes as $blockType ) {
            if ( ! is_array($blockType) ) {
                continue;
            }
            $block = $this->buildBlock($blockType, $files);
            if ( array() !== $block ) {
                $blocks[] = $block;
                $seenNames[(string) ($block['name'] ?? '')] = true;
            }
        }

        // Append generated custom blocks (the classify -> route ->
        // generate producer link). These already arrive in scaffold()'s per-block
        // shape, so they only need normalizing and name-deduping against detected
        // block types.
        foreach ( $generatedBlocks as $generatedBlock ) {
            $block = $this->normalizeGeneratedBlock($generatedBlock);
            if ( array() === $block ) {
                continue;
            }
            $name = (string) $block['name'];
            if ( isset($seenNames[$name]) ) {
                continue;
            }
            $seenNames[$name] = true;
            $blocks[] = $block;
        }

        $preservedJs = $this->preservedJs($runtimeIslandPackage, $themeOwnedRequiredScripts);
        if ( array() === $blocks && array() === $preservedJs && array() === $editorScripts ) {
            return array();
        }

        $payload = array(
            'schema' => self::SCHEMA,
            'provenance' => (new GeneratedArtifactProvenance())->fromArtifactInputs(
                $blockTypes,
                $files,
                $artifact,
                $generatedBlocks,
                $runtimeIslandPackage,
                $editorScripts,
                $themeOwnedRequiredScripts
            ),
            'blocks' => $blocks,
            'preserved_js' => $preservedJs,
        );
        if ( array() !== $editorScripts ) {
            $payload['editor_scripts'] = $editorScripts;
        }

        $siteSlug = $this->siteSlug($artifact);
        if ( '' !== $siteSlug ) {
            $payload['site_slug'] = $siteSlug;
        }
        $siteName = $this->siteName($artifact);
        if ( '' !== $siteName ) {
            $payload['site_name'] = $siteName;
        }
        if ( $this->muPlugin($artifact) ) {
            $payload['mu_plugin'] = true;
        }

        return $payload;
    }

    /**
     * Map preserved first-party runtime scripts into SSI's companion payload.
     *
     * @param array<string, mixed> $runtimeIslandPackage
     * @param array<string, bool>  $themeOwnedRequiredScripts
     * @return array<int, array<string, string>>
     */
    private function preservedJs(array $runtimeIslandPackage, array $themeOwnedRequiredScripts): array
    {
        $entries = array();
        $seen = array();
        $islands = array_values(array_filter(
            ArrayField::array($runtimeIslandPackage, 'islands'),
            static fn (mixed $island): bool => is_array($island)
        ));
        usort($islands, static fn (array $left, array $right): int => ('script' === ($right['kind'] ?? '')) <=> ('script' === ($left['kind'] ?? '')));
        foreach ( $islands as $island ) {
            if ( ! is_array($island) || 'preserve' !== ($island['disposition'] ?? '') ) {
                continue;
            }
            $handleHint = $this->sanitizeSlug((string) ($island['handle_hint'] ?? 'runtime'));
            foreach ( $island['scripts'] ?? array() as $index => $script ) {
                if ( ! is_array($script) || 'telemetry' === ($script['role'] ?? '') ) {
                    continue;
                }
                $content = is_scalar($script['content'] ?? null) ? trim((string) $script['content']) : '';
                if ( '' === $content ) {
                    continue;
                }
                $selector = is_scalar($script['selector'] ?? null) ? (string) $script['selector'] : ( is_scalar($island['selector'] ?? null) ? (string) $island['selector'] : '' );
                $sourcePath = is_scalar($island['source_path'] ?? null) ? (string) $island['source_path'] : '';
                if ( isset($themeOwnedRequiredScripts[$sourcePath . "\n" . $selector]) ) {
                    continue;
                }
                $handle = trim($handleHint . '-' . ((int) $index + 1), '-');
                $block = '';
                $signature = hash('sha256', $block . "\0" . $content);
                if ( isset($seen[$signature]) ) {
                    continue;
                }
                $seen[$signature] = true;
                $entries[] = array_filter(array(
                    'handle'      => $handle,
                    'content'     => $content,
                    'block'       => $block,
                    'selector'    => $selector,
                    'source_path' => $sourcePath,
                ), static fn (string $value): bool => '' !== $value);
            }
        }

        return $entries;
    }

    /**
     * Consumer-supplied generated-block namespace (`block_namespace`), or the
     * per-site fallback.
     *
     * A declared `block_namespace` wins when it is a valid WordPress block
     * namespace (`^[a-z][a-z0-9-]*$`, not the reserved `core`), so the consumer
     * owns every generated block name in one place. When absent or invalid the
     * derivation falls back to `ssi-<site_slug>` (or '' with no resolvable site
     * identity) exactly as before, so existing callers keep their output.
     *
     * @param array<string, mixed> $artifact Raw artifact envelope.
     */
    public function blockNamespace(array $artifact): string
    {
        $namespace = is_scalar($artifact['block_namespace'] ?? null) ? trim((string) $artifact['block_namespace']) : '';
        if ( '' !== $namespace && $this->isValidBlockNamespace($namespace) ) {
            return $namespace;
        }

        $slug = $this->siteSlug($artifact);

        return '' === $slug ? '' : 'ssi-' . $slug;
    }

    /**
     * Whether a namespace is one WordPress accepts for a block name prefix.
     */
    private function isValidBlockNamespace(string $namespace): bool
    {
        return 'core' !== $namespace && 1 === preg_match('/^[a-z][a-z0-9-]*$/', $namespace);
    }

    /**
     * Canonical, transport-independent site identity resolved from the raw
     * artifact envelope.
     *
     * Inline compilation and staged receipt composition present different raw
     * envelopes for the same artifact, but they resolve the same identity, so
     * this projection is what derived records (e.g. provenance) hash instead
     * of the envelope itself.
     *
     * @param array<string, mixed> $artifact Raw artifact envelope.
     * @return array<string, mixed> Always carries all four identity facts.
     */
    public function siteIdentity(array $artifact): array
    {
        return array(
            'block_namespace' => $this->blockNamespace($artifact),
            'site_slug'       => $this->siteSlug($artifact),
            'site_name'       => $this->siteName($artifact),
            'mu_plugin'       => $this->muPlugin($artifact),
        );
    }

    /**
     * Normalize a generated-block entry to scaffold()'s per-block contract.
     * Generated blocks already declare a sanitizable name, a block_json object,
     * and static render HTML or an audited renderer identifier. Producer-only
     * diagnostic keys (e.g. signature) are dropped so only contract keys reach SSI.
     *
     * @param array<string, mixed> $block Generated-block entry from the transformer.
     * @return array<string, mixed> Empty array when the entry is unusable.
     */
    private function normalizeGeneratedBlock(array $block): array
    {
        $name = is_scalar($block['name'] ?? null) ? $this->sanitizeSlug((string) $block['name']) : '';
        if ( '' === $name ) {
            return array();
        }

        $blockJson = ArrayField::array($block, 'block_json');
        if ( array() === $blockJson ) {
            return array();
        }

        $normalized = array(
            'name'       => $name,
            'block_json' => $blockJson,
        );

        if ( is_scalar($block['render'] ?? null) && '' !== (string) $block['render'] ) {
            $normalized['render'] = (string) $block['render'];
        }
        if ( is_scalar($block['renderer'] ?? null) && '' !== (string) $block['renderer'] ) {
            $normalized['renderer'] = (string) $block['renderer'];
        }
        if ( is_scalar($block['view_js'] ?? null) && '' !== (string) $block['view_js'] ) {
            $normalized['view_js'] = (string) $block['view_js'];
        }
        if ( is_array($block['assets'] ?? null) && array() !== $block['assets'] ) {
            $normalized['assets'] = $block['assets'];
        }
        // The view module is carried in its own slot and lands as `view.js`
        // beside the declared assets, so it can be depended on by that name.
        $dependencyAssets = $normalized['assets'] ?? array();
        if ( isset($normalized['view_js']) ) {
            $dependencyAssets['view.js'] = $normalized['view_js'];
        }
        $scriptDependencies = $this->normalizeScriptDependencies($block['script_dependencies'] ?? null, $dependencyAssets);
        if ( array() !== $scriptDependencies ) {
            $normalized['script_dependencies'] = $scriptDependencies;
        }

        return $normalized;
    }

    /**
     * Retain script dependency declarations only for emitted JavaScript assets.
     *
     * @param mixed                $dependencies
     * @param array<string, mixed> $assets
     * @return array<string, array<int, string>>
     */
    private function normalizeScriptDependencies(mixed $dependencies, array $assets): array
    {
        if ( ! is_array($dependencies) ) {
            return array();
        }

        $normalized = array();
        foreach ( $dependencies as $path => $handles ) {
            if ( ! is_string($path) || 1 !== preg_match('#^(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+\.js$#', $path) || ! is_scalar($assets[$path] ?? null) || ! is_array($handles) ) {
                continue;
            }

            $validHandles = array();
            foreach ( $handles as $handle ) {
                // A classic script states a handle; a script module states its
                // import specifier, which is how `@wordpress/interactivity`
                // reaches the generated asset manifest.
                if ( ! is_string($handle) || 1 !== preg_match('#^(?:@[a-z0-9][a-z0-9._-]*/)?[A-Za-z0-9][A-Za-z0-9._-]*$#', $handle) || isset($validHandles[$handle]) ) {
                    continue;
                }
                $validHandles[$handle] = true;
            }
            if ( array() !== $validHandles ) {
                $normalized[$path] = array_keys($validHandles);
            }
        }

        return $normalized;
    }

    /**
     * Build one block entry conforming to scaffold()'s per-block contract.
     *
     * @param array<string, mixed>             $blockType One BlockTypes::detect() entry.
     * @param array<int, array<string, mixed>> $files     Normalized artifact files.
     * @return array<string, mixed> Empty array when the block cannot be packaged.
     */
    private function buildBlock(array $blockType, array $files): array
    {
        $name = is_scalar($blockType['slug'] ?? null) ? (string) $blockType['slug'] : '';
        if ( '' === $name ) {
            $fqn = is_scalar($blockType['name'] ?? null) ? (string) $blockType['name'] : '';
            $name = '' === $fqn ? '' : (string) substr(strrchr('/' . $fqn, '/') ?: '', 1);
        }
        if ( '' === $name ) {
            return array();
        }

        $blockJson = ArrayField::array($blockType, 'block_json');
        if ( array() === $blockJson ) {
            return array();
        }

        $directory = is_scalar($blockType['directory'] ?? null) ? (string) $blockType['directory'] : '';
        $fields = array('editorScript', 'script', 'viewScript', 'viewScriptModule', 'editorStyle', 'style', 'viewStyle');
        $rootPaths = array();
        if ('' === $directory) {
            foreach ($fields as $field) {
                foreach ((array) ($blockJson[$field] ?? array()) as $ref) {
                    $path = self::metadataFilePath($ref);
                    if (null !== $path) $rootPaths[] = $path;
                }
            }
        }
        $contents = $this->blockFileContents($files, $directory, $rootPaths);
        unset($blockJson['render'], $contents['block.json']);
        // File-backed variations are loaded as PHP by WordPress.
        if (is_string($blockJson['variations'] ?? null)) unset($blockJson['variations']);
        foreach ($fields as $field) {
            if (!isset($blockJson[$field])) continue;
            $value = $blockJson[$field];
            $allowed = static function (mixed $ref) use ($contents, $field): bool {
                if (!is_string($ref)) return false;
                $path = self::metadataFilePath($ref);
                if (null === $path) return true;
                return isset($contents[$path]) && (bool) preg_match(str_ends_with(strtolower($field), 'style') ? '/\.css$/i' : '/\.m?js$/i', $path);
            };
            if (is_array($value)) $blockJson[$field] = array_values(array_filter($value, $allowed));
            elseif (!$allowed($value)) unset($blockJson[$field]);
        }
        $viewJsRel = $this->relativePath($this->firstReferencedFilePath($blockType, 'view_script'), $directory);

        $block = array(
            'name'       => $name,
            'block_json' => $blockJson,
        );

        if ('view.js' === $viewJsRel && isset($contents[$viewJsRel])) {
            $block['view_js'] = $contents[$viewJsRel];
            unset($contents[$viewJsRel]);
        }
        if (array() !== $contents) {
            ksort($contents);
            $block['assets'] = $contents;
        }

        return $block;
    }

    private static function metadataFilePath(mixed $ref): ?string
    {
        if (!is_string($ref) || !str_starts_with($ref, 'file:')) return null;
        $path = substr($ref, 5);
        return str_starts_with($path, './') ? substr($path, 2) : $path;
    }

    /**
     * Collect block-directory file contents keyed by path relative to the block.
     *
     * @param array<int, array<string, mixed>> $files     Normalized artifact files.
     * @param string                           $directory Block source directory.
     * @param list<string>                      $rootPaths Explicit root block references.
     * @return array<string, string>
     */
    private function blockFileContents(array $files, string $directory, array $rootPaths): array
    {
        $prefix = '' === $directory ? '' : rtrim($directory, '/') . '/';
        $contents = array();
        foreach ( $files as $file ) {
            $path = is_scalar($file['path'] ?? null) ? (string) $file['path'] : '';
            if ( '' === $path ) {
                continue;
            }
            if ( '' !== $prefix && ! str_starts_with($path, $prefix) ) {
                continue;
            }
            $relative = $this->relativePath($path, $directory);
            $mime = $file['mime_type'] ?? null;
            if (!CarriedAsset::allows($relative, $mime) || ('' === $directory && !in_array($relative, $rootPaths, true))) continue;
            $content = $this->fileContent($file);
            if (!CarriedAsset::isSvg($relative, $mime) || CarriedAsset::passiveSvg($content)) $contents[$relative] = $content;
        }

        return $contents;
    }

    /**
     * Decode a normalized file's content, base64-decoding binary payloads.
     *
     * @param array<string, mixed> $file Normalized file record.
     */
    private function fileContent(array $file): string
    {
        if ( ! empty($file['binary']) && is_scalar($file['content_base64'] ?? null) ) {
            $decoded = base64_decode((string) $file['content_base64'], true);
            if ( false !== $decoded ) {
                return $decoded;
            }
        }

        return is_scalar($file['content'] ?? null) ? (string) $file['content'] : '';
    }

    /**
     * Resolve the first resolved file path for a block asset contract field.
     *
     * @param array<string, mixed> $blockType BlockTypes::detect() entry.
     * @param string               $field     Asset contract field, e.g. render.
     */
    private function firstReferencedFilePath(array $blockType, string $field): string
    {
        $references = $blockType['assets'][$field] ?? null;
        if ( ! is_array($references) ) {
            return '';
        }
        foreach ( $references as $reference ) {
            if ( is_array($reference) && 'file' === ($reference['type'] ?? '') && is_scalar($reference['path'] ?? null) ) {
                return (string) $reference['path'];
            }
        }

        return '';
    }

    /**
     * Reduce an artifact-absolute path to a block-directory-relative path.
     */
    private function relativePath(string $path, string $directory): string
    {
        $path = trim($path);
        if ( '' === $path ) {
            return '';
        }
        $prefix = '' === $directory ? '' : rtrim($directory, '/') . '/';
        if ( '' !== $prefix && str_starts_with($path, $prefix) ) {
            return substr($path, strlen($prefix));
        }

        return '' === $prefix ? $path : '';
    }

    /**
     * Sanitized per-site slug from the raw artifact, when carried.
     *
     * @param array<string, mixed> $artifact Raw artifact envelope.
     */
    private function siteSlug(array $artifact): string
    {
        $candidates = array(
            $artifact['site_slug'] ?? null,
            is_array($artifact['site'] ?? null) ? ($artifact['site']['slug'] ?? null) : null,
            is_array($artifact['site'] ?? null) ? ($artifact['site']['name'] ?? null) : null,
            $artifact['name'] ?? null,
        );
        foreach ( $candidates as $candidate ) {
            if ( ! is_scalar($candidate) ) {
                continue;
            }
            $slug = $this->sanitizeSlug((string) $candidate);
            if ( '' !== $slug ) {
                return $slug;
            }
        }

        return '';
    }

    /**
     * Human-readable site name from the raw artifact, when carried.
     *
     * @param array<string, mixed> $artifact Raw artifact envelope.
     */
    private function siteName(array $artifact): string
    {
        $candidates = array(
            $artifact['site_name'] ?? null,
            is_array($artifact['site'] ?? null) ? ($artifact['site']['name'] ?? null) : null,
            is_array($artifact['site'] ?? null) ? ($artifact['site']['title'] ?? null) : null,
        );
        foreach ( $candidates as $candidate ) {
            if ( is_scalar($candidate) && '' !== trim((string) $candidate) ) {
                return trim((string) $candidate);
            }
        }

        return '';
    }

    /**
     * Whether the artifact requests a must-use companion plugin.
     *
     * @param array<string, mixed> $artifact Raw artifact envelope.
     */
    private function muPlugin(array $artifact): bool
    {
        if ( ! empty($artifact['mu_plugin']) ) {
            return true;
        }
        if ( is_array($artifact['site'] ?? null) && ! empty($artifact['site']['mu_plugin']) ) {
            return true;
        }

        return false;
    }

    /**
     * Lowercase, hyphen-delimited slug; portable since WP is not loaded here.
     */
    private function sanitizeSlug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', '-', $value);

        return trim((string) $value, '-');
    }
}
