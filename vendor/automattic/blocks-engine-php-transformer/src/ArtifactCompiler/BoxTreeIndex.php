<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

/**
 * Index raw sidecars by source path without retaining their decoded node tables.
 * A sidecar still behind its payload reference is read when its document asks
 * for it, and is not kept.
 */
final class BoxTreeIndex
{
    /** @var array<string,list<string|array{schema:string,id:string,bytes:int,sha256:string}>> */
    private array $sidecars = array();

    /** @param array<int,array<string,mixed>> $files */
    public function __construct(array $files, private readonly ?PayloadReader $reader = null)
    {
        foreach ($files as $file) {
            $document = $file[BoxTree::SIDECAR_SOURCE_FIELD] ?? null;
            if (null !== $reader && is_string($document) && is_array($file['payload_reference'] ?? null)) {
                if ($file['payload_reference']['bytes'] <= BoxTree::MAX_BYTES) $this->sidecars[$document][] = $file['payload_reference'];
                continue;
            }
            $content = $file['content'] ?? null;
            if (!is_string($content) || strlen($content) > BoxTree::MAX_BYTES || !BoxTree::isSidecarPath((string) ($file['path'] ?? ''))) continue;
            $path = self::sourcePath($content);
            if (null !== $path) $this->sidecars[$path][] = $content;
        }
    }

    /**
     * The document a sidecar names. A sidecar can hold a megabyte of nodes, so
     * one that spells the key once, with a plain value, is not decoded for it.
     * forSource() decodes the bound sidecar and checks the name it declares.
     */
    private static function sourcePath(string $content): ?string
    {
        $at = strpos($content, '"source_path"');
        if (false !== $at && false === strpos($content, '"source_path"', $at + 1) && 1 === preg_match('/\G"source_path"\s*:\s*"([^"\\\\]*+)"/', $content, $match, 0, $at)) return $match[1];
        $path = json_decode($content, true)['source_path'] ?? null;
        return is_string($path) ? $path : null;
    }

    /**
     * The one document of the artifact this sidecar belongs to: the document
     * its path pairs it with, when the sidecar names that document too.
     *
     * @param array<string,mixed> $documents Artifact document paths as keys.
     */
    public static function boundDocument(string $path, string $content, array $documents): ?string
    {
        $document = BoxTree::pairedDocument($path, $documents);
        return null !== $document && $document === self::sourcePath($content) ? $document : null;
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
        foreach ($candidates as $sidecar) {
            $content = is_string($sidecar) ? $sidecar : ArtifactCompiler::readPayload($sidecar, $this->reader);
            $named = array_filter($intake, static fn (string $hash): bool => str_contains($content, $hash) || str_contains($content, strtoupper($hash)));
            if (array() === $named) continue;
            $tree = BoxTree::read(json_decode($content, true));
            if (null === $tree || $sourcePath !== ($tree['source_path'] ?? null)) continue;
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
