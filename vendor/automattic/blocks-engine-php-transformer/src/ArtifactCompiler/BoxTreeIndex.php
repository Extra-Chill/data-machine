<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

/** Index raw sidecars by source path without retaining their decoded node tables. */
final class BoxTreeIndex
{
    /** @var array<string,list<string>> */
    private array $sidecars = array();

    /** @param array<int,array<string,mixed>> $files */
    public function __construct(array $files)
    {
        foreach ($files as $file) {
            $content = $file['content'] ?? null;
            if (!is_string($content) || strlen($content) > BoxTree::MAX_BYTES || !BoxTree::isSidecarPath((string) ($file['path'] ?? ''))) continue;
            $path = json_decode($content, true)['source_path'] ?? null;
            if (is_string($path)) $this->sidecars[$path][] = $content;
        }
    }

    public function hasSource(string $path): bool
    {
        return isset($this->sidecars[$path]);
    }

    /**
     * Bind to the original intake bytes, not the potentially reserialized HTML.
     * Scriptless evidence binds too when the host removed only client scripts.
     * Missing, stale, ambiguous or malformed evidence yields no tree.
     *
     * @param array<int,array<string,mixed>> $files
     * @return array<string,mixed>
     */
    public function forSource(array $files, string $sourcePath, ?self $local = null): array
    {
        $candidates = $this->sidecars[$sourcePath] ?? array();
        if (null !== $local && $local->hasSource($sourcePath)) $candidates = array_merge($candidates, $local->sidecars[$sourcePath]);
        if (array() === $candidates) return array();

        $digests = array(BoxTree::INTAKE_HASH_FIELD => 'source_hash', BoxTree::INTAKE_SCRIPTLESS_HASH_FIELD => BoxTree::SCRIPTLESS_HASH_KEY);
        $intake = array();
        foreach ($files as $file) {
            if ($sourcePath !== ($file['path'] ?? null) || 'html' !== ($file['kind'] ?? null)) continue;
            foreach ($digests as $field => $key) {
                if (is_string($file[$field] ?? null) && '' !== $file[$field]) $intake[$key] = $file[$field];
            }
        }
        if (array() === $intake) return array();
        $found = array();
        foreach ($candidates as $content) {
            $named = array_filter($intake, static fn (string $hash): bool => str_contains($content, $hash) || str_contains($content, strtoupper($hash)));
            if (array() === $named) continue;
            $tree = BoxTree::read(json_decode($content, true));
            if (null === $tree) continue;
            foreach ($named as $key => $hash) {
                if (!is_string($tree[$key] ?? null) || !hash_equals($hash, strtolower($tree[$key]))) continue;
                if (array() !== $found) return array();
                $found = $tree;
                break;
            }
        }
        return $found;
    }
}
