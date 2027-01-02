<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\EmbeddedDocument;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CaptureReplayScripts;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\ReferenceAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Support\InlineBodyStyle;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

/**
 * Normalizes loose website artifact envelopes into compiler-ready file records.
 *
 * @internal Artifact normalization is owned by ArtifactCompiler.
 */
final class ArtifactNormalizer
{
    /** Role of a declared capture report: compiler evidence, never a site asset. */
    public const CAPTURE_REPORT_ROLE = 'capture-report';

    public const DEFAULT_MAX_FILES = 500;

    /** Labels the WHATWG Encoding Standard maps to windows-1252. */
    private const WINDOWS_1252_LABELS = array('ansi_x3.4-1968', 'ascii', 'cp1252', 'cp819', 'csisolatin1', 'ibm819', 'iso-8859-1', 'iso-ir-100', 'iso8859-1', 'iso88591', 'iso_8859-1', 'iso_8859-1:1987', 'l1', 'latin1', 'us-ascii', 'windows-1252', 'x-cp1252');

    private const UTF8_LABELS = array('unicode-1-1-utf-8', 'unicode11utf8', 'unicode20utf8', 'utf-8', 'utf8', 'x-unicode20utf8');

    /** Windows-1252 code points for bytes 0x80-0x9F; unassigned bytes keep their C1 control, as browsers decode them. */
    private const WINDOWS_1252_C1 = array(
        0x20AC, 0x81, 0x201A, 0x0192, 0x201E, 0x2026, 0x2020, 0x2021, 0x02C6, 0x2030, 0x0160, 0x2039, 0x0152, 0x8D, 0x017D, 0x8F,
        0x90, 0x2018, 0x2019, 0x201C, 0x201D, 0x2022, 0x2013, 0x2014, 0x02DC, 0x2122, 0x0161, 0x203A, 0x0153, 0x9D, 0x017E, 0x0178,
    );
    public const DEFAULT_MAX_FILE_BYTES = 5242880;
    public const DEFAULT_MAX_TOTAL_BYTES = 52428800;
    public const MAX_FILES = 5000;
    public const MAX_FILE_BYTES = 10485760;
    public const MAX_TOTAL_BYTES = 335544320;
    // Reference-backed media is carried as a digest and never read, so it is
    // bounded on its own budget instead of the budget for parsed source bytes.
    public const DEFAULT_MAX_MEDIA_FILE_BYTES = 67108864;
    public const DEFAULT_MAX_MEDIA_TOTAL_BYTES = 536870912;
    // The file budget bounds what the compiler parses; media it never opens is
    // counted on its own file budget.
    public const DEFAULT_MAX_MEDIA_FILES = 5000;
    public const MAX_MEDIA_FILES = 20000;
    public const MAX_MEDIA_FILE_BYTES = 134217728;
    public const MAX_MEDIA_TOTAL_BYTES = 1073741824;
    // A capture report the artifact declares in `reports` is evidence about the
    // capture, not page source: only the few reports a projector names are ever
    // decoded, and none of them is converted to blocks or rewritten. Its bytes
    // are hydrated, so they stay bounded, but on their own budget rather than
    // the one sized for what the compiler parses.
    public const DEFAULT_MAX_REPORT_FILE_BYTES = 16777216;
    public const DEFAULT_MAX_REPORT_TOTAL_BYTES = 67108864;
    public const MAX_REPORT_FILE_BYTES = 33554432;
    public const MAX_REPORT_TOTAL_BYTES = 134217728;
    /** Extensions whose referenced payloads the compiler hydrates and parses. */
    public const REFERENCE_TEXT_EXTENSIONS = array('css', 'html', 'htm', 'js', 'mjs', 'json', 'md', 'markdown', 'mdx', 'svg');
    /** Non-`text/*` mime types whose referenced payloads the compiler hydrates. */
    public const REFERENCE_TEXT_MIME_TYPES = array('application/javascript', 'application/json', 'application/ecmascript');
    private const MAX_REJECTION_SAMPLES = 10;
    private const MAX_REJECTION_SAMPLE_PATH_BYTES = 256;
    private const SAMPLE_ROLES = array('entry', 'document', 'stylesheet', 'script', 'image', 'audio', 'video', 'font', 'data', 'asset');
    private const SAMPLE_TYPES = array('html', 'css', 'js', 'jsx', 'tsx', 'json', 'markdown', 'mdx', 'blocks', 'asset');

    /**
     * Publish projected text as the sole payload before another normalization.
     * Source provenance remains source-owned; old transport bytes no longer
     * describe this file and must not overwrite the projection on rehydration.
     * @param array<string,mixed> $file
     * @return array<string,mixed>
     */
    public static function withTextPayload(array $file, string $content): array
    {
        unset($file['content_base64'], $file['payload_reference']);
        $file['content'] = $content;
        $file['bytes'] = strlen($content);
        $file['encoding'] = 'text';
        $file['binary'] = false;
        return $file;
    }

    /**
     * @param array<string, mixed> $artifact
     * @return array{files: array<int, array<string, mixed>>, diagnostics: array<int, array<string, mixed>>, rejected_count: int, bytes: int, limits: array{max_files:int,max_file_bytes:int,max_total_bytes:int}, entrypoints: array<int, string>, source_hash: string, hash_payload: string, runtime_declarations: array<int,array<string,mixed>>, truncation_impact: array<string,mixed>|null}
     */
    public function normalize(array $artifact): array
    {
        return $this->normalizeArtifact($artifact, true);
    }

    /**
     * Normalize an internal partition envelope whose inline payloads were
     * already expanded and validated by a full normalize() pass.
     *
     * @param array<string, mixed> $artifact
     * @return array{files: array<int, array<string, mixed>>, diagnostics: array<int, array<string, mixed>>, rejected_count: int, bytes: int, limits: array{max_files:int,max_file_bytes:int,max_total_bytes:int}, entrypoints: array<int, string>, source_hash: string, hash_payload: string, runtime_declarations: array<int,array<string,mixed>>, truncation_impact: array<string,mixed>|null}
     */
    public function normalizeExpanded(array $artifact): array
    {
        return $this->normalizeArtifact($artifact, false);
    }

    /**
     * @param array<string, mixed> $artifact
     * @return array{files: array<int, array<string, mixed>>, diagnostics: array<int, array<string, mixed>>, rejected_count: int, bytes: int, limits: array{max_files:int,max_file_bytes:int,max_total_bytes:int}, entrypoints: array<int, string>, source_hash: string, hash_payload: string, runtime_declarations: array<int,array<string,mixed>>, truncation_impact: array<string,mixed>|null}
     */
    private function normalizeArtifact(array $artifact, bool $expandInlineFiles): array
    {
        $runtimeDeclarations = RuntimeDeclarations::normalize($artifact);
        $diagnostics = array();
        $files = array();
        $entrypoints = array();
        $rejected = 0;
        $rejectionCounts = array();
        $rejectionSamples = array();
        $bytes = 0;
        $mediaBytes = 0;
        $mediaFiles = 0;
        $reportBytes = 0;
        $sidecarBytes = 0;
        $truncationImpact = null;
        $seenPaths = array();
        $limits = $this->limits($artifact);
        $declaredReports = self::declaredReports($artifact);

        foreach ( array('entrypoint', 'entry', 'main') as $key ) {
            if ( is_string($artifact[$key] ?? null) ) {
                $entrypoints[] = $artifact[$key];
            }
        }
        if ( is_array($artifact['entrypoints'] ?? null) ) {
            foreach ( $artifact['entrypoints'] as $entrypoint ) {
                if ( is_string($entrypoint) ) {
                    $entrypoints[] = $entrypoint;
                }
            }
        }

        // Quarantine the reserved namespace before any HTML intake pass.
        $rawFiles = $embeddedFiles = array();
        foreach ($this->rawFiles($artifact) as $file) {
            if (EmbeddedDocument::isSourcePath((string) $file['path'])) {
                $embeddedFiles[] = $file;
            } else {
                $rawFiles[] = $file;
            }
        }
        $entrypoints = array_values(array_filter($entrypoints, static fn(string $path): bool => !EmbeddedDocument::isSourcePath($path)));
        // Box-tree sidecars bind the bytes the capture saw: hash each document
        // now, before include expansion or any projector rewrites it.
        $intakeScriptlessHashes = array();
        $intakeHashes = $expandInlineFiles ? $this->boxTreeIntakeHashes($rawFiles, $intakeScriptlessHashes) : array();
        // Partition envelopes already contain the canonical expansion. Reuse
        // it rather than rescanning every source document for inline payloads.
        if ($expandInlineFiles) {
            $rawFiles = (new HtmlFragmentIncludes())->expand($rawFiles, $entrypoints, $limits, fn(array $file, string $path): array => $this->payload($file, $path), $declaredReports, $diagnostics);
            $rawFiles = CaptureWidthGatedFontVariants::complete($rawFiles, fn(array $file, string $path): string => $this->payload($file, $path)['content']);
            $rawFiles = CaptureDeviceStyleDefaults::complete($rawFiles, fn(array $file, string $path): string => $this->payload($file, $path)['content']);
            $rawFiles = CaptureDeviceSharedRules::complete($rawFiles, fn(array $file, string $path): string => $this->payload($file, $path)['content']);
            $rawFiles = $this->sourceFilesBeforeGeneratedExpansions(
                $this->contentAddressInlineFiles($this->withInlineScriptFiles($this->withInlineStyleFiles($rawFiles))),
                $limits['max_files']
            );
        }
        $rawFiles = array_values(self::reportsBeforeSidecars($rawFiles));
        $documentPaths = self::documentPaths($rawFiles);
        $rawFiles = array_merge($rawFiles, $embeddedFiles);
        $safeEntrypoints = array();
        foreach ( array_unique($entrypoints) as $entrypoint ) {
            $path = ArtifactPath::safeRelativePath($entrypoint);
            if ( '' === $path ) {
                $diagnostics[] = ArtifactDiagnostics::make('unsafe_entrypoint_path', 'warning', 'An artifact entrypoint was ignored because its path is empty, absolute, or escapes the artifact root.', array('path' => $entrypoint));
                continue;
            }
            $safeEntrypoints[] = $path;
        }

        foreach ( $rawFiles as $index => $file ) {
            $isMedia = self::isReferenceBackedBinary($file);
            if ( $isMedia && $mediaFiles >= $limits['max_media_files'] ) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'media_file_limit_exceeded', $file, ArtifactPath::safeRelativePath((string) ($file['path'] ?? '')), null);
                if ( 1 === $rejectionCounts['media_file_limit_exceeded'] ) {
                    $diagnostics[] = ArtifactDiagnostics::make('media_file_limit_exceeded', 'warning', 'Additional referenced media files were ignored because the media file limit was reached.', array('max_media_files' => $limits['max_media_files']));
                }
                continue;
            }
            if ( ! $isMedia && count($files) - $mediaFiles >= $limits['max_files'] ) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'file_limit_exceeded', $file, ArtifactPath::safeRelativePath((string) ($file['path'] ?? '')), null);
                if ( null === $truncationImpact ) {
                    // Only non-media rows are omitted by this budget. Media
                    // later in the list still passes through its own limits.
                    $omitted = array_values(array_filter(array_slice($rawFiles, $index), static fn(array $candidate): bool => ! self::isReferenceBackedBinary($candidate)));
                    $truncationImpact = $this->truncationImpact($omitted, $files);
                    $diagnostics[] = ArtifactDiagnostics::make('file_limit_exceeded', 'warning', 'Additional artifact files were ignored because the file limit was reached.', array('max_files' => $limits['max_files'], 'truncation_impact' => $truncationImpact));
                }
                continue;
            }

            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            if ( '' === $path ) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'unsafe_artifact_path', $file, '', null);
                $diagnostics[] = ArtifactDiagnostics::make('unsafe_artifact_path', 'warning', 'An artifact file was ignored because its path is empty, absolute, or escapes the artifact root.', array('index' => $index));
                continue;
            }

            $embedded = EmbeddedDocument::isSourcePath($path);
            $documentHash = EmbeddedDocument::hashAtPath($path, EmbeddedDocument::SOURCE_DIRECTORY);
            if ($embedded && (null === $documentHash || $file['path'] !== $path || isset($seenPaths[$path]))) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'embedded_document_invalid_file', $file, $path, null);
                $diagnostics[] = ArtifactDiagnostics::make('embedded_document_invalid_file', 'warning', 'An embedded document does not have a unique canonical capture path.', array('path' => $path));
                continue;
            }
            $payload = $this->payload($file, $path);
            if ($embedded && $payload['accepted'] && ($payload['bytes'] > EmbeddedDocument::MAX_BYTES || ($payload['payload_reference']['sha256'] ?? hash('sha256', $payload['content'])) !== $documentHash)) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'embedded_document_invalid_file', $file, $path, $payload['bytes']);
                $diagnostics[] = ArtifactDiagnostics::make('embedded_document_invalid_file', 'warning', 'An embedded document exceeds its byte limit or does not match its capture digest.', array('path' => $path));
                continue;
            }
            $diagnostics = array_merge($diagnostics, $payload['diagnostics']);
            if ( ! $payload['accepted'] ) {
                ++$rejected;
                foreach ($payload['diagnostics'] as $diagnostic) {
                    $this->recordRejection($rejectionCounts, $rejectionSamples, (string) ($diagnostic['code'] ?? 'invalid_artifact_payload'), $file, $path, $payload['bytes']);
                }
                continue;
            }

            // A reference-backed media payload is kept closed behind its digest,
            // so it costs no parsed bytes. Budget it on its own axis instead of
            // charging it against what the compiler actually reads.
            $referenceMedia = self::isReferenceBackedBinary(array('path' => $path) + $file);
            // A declared capture report is hydrated but never converted, so it
            // is bounded on the report budget rather than the parse budget.
            $capturedReport = ! $embedded && ! $referenceMedia && (isset($declaredReports[$path]) || \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isSidecarPath($path));

            // The report total bounds evidence every stage holds at once. A
            // sidecar that belongs to one document is read with that document
            // and released, so only its own size is bounded.
            $sidecarDocument = null;
            if ( $capturedReport && BoxTree::isSidecarPath($path) ) {
                if ( ! is_array($payload['payload_reference'] ?? null) ) {
                    $sidecarDocument = BoxTreeIndex::boundDocument($path, $payload['content'], $documentPaths);
                } elseif ( is_string($file[BoxTree::SIDECAR_SOURCE_FIELD] ?? null) && $file[BoxTree::SIDECAR_SOURCE_FIELD] === BoxTree::pairedDocument($path, $documentPaths) ) {
                    // Staged preparation read it once to learn its document.
                    $sidecarDocument = $file[BoxTree::SIDECAR_SOURCE_FIELD];
                    $payload['binary'] = false;
                    $payload['encoding'] = 'text';
                }
            }

            if ( $referenceMedia && $payload['bytes'] > $limits['max_media_file_bytes'] ) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'artifact_media_file_too_large', $file, $path, $payload['bytes']);
                $diagnostics[] = ArtifactDiagnostics::make('artifact_media_file_too_large', 'warning', 'A referenced media file was ignored because it exceeds the per-file media byte limit.', array('path' => $path, 'bytes' => $payload['bytes'], 'max_media_file_bytes' => $limits['max_media_file_bytes']));
                continue;
            }

            if ( $capturedReport && $payload['bytes'] > $limits['max_report_file_bytes'] ) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'artifact_report_file_too_large', $file, $path, $payload['bytes']);
                $diagnostics[] = ArtifactDiagnostics::make('artifact_report_file_too_large', 'warning', 'A declared capture report was ignored because it exceeds the per-file report byte limit.', array('path' => $path, 'bytes' => $payload['bytes'], 'max_report_file_bytes' => $limits['max_report_file_bytes']));
                continue;
            }

            if ( $capturedReport && null === $sidecarDocument && $reportBytes + $payload['bytes'] > $limits['max_report_total_bytes'] ) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'artifact_report_total_too_large', $file, $path, $payload['bytes']);
                $diagnostics[] = ArtifactDiagnostics::make('artifact_report_total_too_large', 'warning', 'Capture evidence was ignored because the bundle report byte limit was reached.', array('path' => $path, 'bytes' => $payload['bytes'], 'max_report_total_bytes' => $limits['max_report_total_bytes']));
                continue;
            }

            if ( ! $embedded && ! $referenceMedia && ! $capturedReport && $payload['bytes'] > $limits['max_file_bytes'] ) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'artifact_file_too_large', $file, $path, $payload['bytes']);
                $diagnostics[] = ArtifactDiagnostics::make('artifact_file_too_large', 'warning', 'An artifact file was ignored because it exceeds the per-file byte limit.', array('path' => $path, 'bytes' => $payload['bytes'], 'max_file_bytes' => $limits['max_file_bytes']));
                continue;
            }

            if ( $referenceMedia && $mediaBytes + $payload['bytes'] > $limits['max_media_total_bytes'] ) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'artifact_media_total_too_large', $file, $path, $payload['bytes']);
                $diagnostics[] = ArtifactDiagnostics::make('artifact_media_total_too_large', 'warning', 'A referenced media file was ignored because the bundle media byte limit was reached.', array('path' => $path, 'bytes' => $payload['bytes'], 'max_media_total_bytes' => $limits['max_media_total_bytes']));
                continue;
            }

            if ( ! $referenceMedia && ! $capturedReport && ( $bytes - $mediaBytes - $reportBytes - $sidecarBytes ) + $payload['bytes'] > $limits['max_total_bytes'] ) {
                ++$rejected;
                $this->recordRejection($rejectionCounts, $rejectionSamples, 'artifact_total_too_large', $file, $path, $payload['bytes']);
                $diagnostics[] = ArtifactDiagnostics::make('artifact_total_too_large', 'warning', 'An artifact file was ignored because the bundle byte limit was reached.', array('path' => $path, 'bytes' => $payload['bytes'], 'max_total_bytes' => $limits['max_total_bytes']));
                continue;
            }

            $intakePath = $path;
            $path = self::dedupePath($path, $seenPaths);
            $seenPaths[$path] = true;
            $mimeType = $embedded ? EmbeddedDocument::TARGET_MIME : $this->mimeType((string) ($file['mime_type'] ?? $file['mime'] ?? $file['media_type'] ?? (str_contains((string) ($file['type'] ?? ''), '/') ? $file['type'] : '')), $path);
            $kind = $embedded || 'image/svg+xml' === $mimeType ? 'asset' : $this->kind((string) ($file['kind'] ?? $file['type'] ?? ''), $path, $payload['content'], $mimeType);
            if ( 'css' === $kind && ! $capturedReport && ! $payload['binary'] ) {
                $payload['content'] = MediaCondition::withoutAlwaysMetConditions($payload['content']);
                $payload['bytes'] = strlen($payload['content']);
            }
            $declaredRole = ArtifactPath::sanitizeKey((string) ($file['role'] ?? ''));
            $role = $embedded ? EmbeddedDocument::ROLE : ($capturedReport ? self::CAPTURE_REPORT_ROLE : $this->role($declaredRole, $kind, $mimeType, $path));
            $intent = $this->intent((string) ($file['intent'] ?? ''), $kind, $role);
            $binary = $payload['binary'] || ( ! $this->isTextKind($kind) && $this->isBinaryMimeType($mimeType) );
            $contentBase64 = $payload['content_base64'];
            if ( $binary && '' === $contentBase64 && !is_array($payload['payload_reference'] ?? null) ) {
                $contentBase64 = base64_encode($payload['content']);
            }
            $entrypoint = !$embedded && (in_array($path, $safeEntrypoints, true) || ! empty($file['entrypoint']) || 'entry' === $declaredRole);
            $transportHash = '' !== $contentBase64 ? hash('sha256', $contentBase64) : null;
            $hash = $documentHash ?? $transportHash ?? hash('sha256', $payload['content']);
            if ( $entrypoint && ! in_array($path, $safeEntrypoints, true) ) {
                $safeEntrypoints[] = $path;
            }

            $normalized = array(
                'path'       => $path,
                'content'    => $embedded ? '' : $payload['content'],
                'kind'       => $kind,
                'bytes'      => $payload['bytes'],
                'source'     => (string) ($file['source'] ?? 'artifact'),
                'mime_type'  => $mimeType,
                'role'       => $role,
                'encoding'   => $payload['encoding'],
                'binary'     => $binary,
                'entrypoint' => $entrypoint,
                'provenance' => array(
                    'source_path' => $path,
                    'source'      => (string) ($file['source'] ?? 'artifact'),
                    'hash'        => $hash,
                ),
            );
            $rawSha256 = $documentHash ?? (is_array($payload['payload_reference'] ?? null)
                ? $payload['payload_reference']['sha256']
                : ($binary ? hash('sha256', '' !== $contentBase64 ? (string) base64_decode($contentBase64, true) : $payload['content']) : null));
            if ($binary) {
                $normalized['raw_sha256'] = $rawSha256;
                // The established wire digest hashes canonical base64. A raw-byte
                // digest alone cannot yield it without hydrating the payload.
                if (null !== $transportHash) $normalized['transport_sha256'] = $transportHash;
            }
            if ( '' !== $contentBase64 || ($embedded && !isset($payload['payload_reference'])) ) {
                $normalized['content_base64'] = $contentBase64;
                $normalized['transport_sha256'] ??= hash('sha256', $contentBase64);
            }
            if ( is_array($payload['payload_reference'] ?? null) ) {
                $normalized['payload_reference'] = $payload['payload_reference'];
            }
            if ( null !== $sidecarDocument ) {
                $normalized[BoxTree::SIDECAR_SOURCE_FIELD] = $sidecarDocument;
                if ( isset($normalized['payload_reference']) ) $normalized['provenance']['hash'] = $rawSha256;
            }
            if ( '' !== $intent ) {
                $normalized['intent'] = $intent;
            }
            if ( 'html' === $kind ) {
                $intakeHash = $expandInlineFiles
                    ? ( $intakeHashes[$intakePath] ?? null )
                    // A partition envelope carries the digest its full pass took.
                    : ( $file[BoxTree::INTAKE_HASH_FIELD] ?? null );
                if ( is_string($intakeHash) && 1 === preg_match('/^[a-f0-9]{64}$/D', $intakeHash) ) {
                    $normalized[BoxTree::INTAKE_HASH_FIELD] = $intakeHash;
                }
                $scriptlessHash = $expandInlineFiles
                    ? ( $intakeScriptlessHashes[$intakePath] ?? null )
                    : ( $file[BoxTree::INTAKE_SCRIPTLESS_HASH_FIELD] ?? null );
                if ( is_string($scriptlessHash) && 1 === preg_match('/^[a-f0-9]{64}$/D', $scriptlessHash) ) {
                    $normalized[BoxTree::INTAKE_SCRIPTLESS_HASH_FIELD] = $scriptlessHash;
                }
            }
            if ( !$embedded && is_array($file['metadata'] ?? null) ) {
                $metadata = array();
                if (is_array($file['metadata']['structured_data'] ?? null)) {
                    $structured = array();
                    $structuredBytes = 0;
                    foreach (array_slice($file['metadata']['structured_data'], 0, 32) as $record) {
                        if (!is_array($record) || 'application/ld+json' !== ($record['type'] ?? null) || !is_array($record['data'] ?? null)) continue;
                        $encoded = json_encode($record['data']);
                        if (!is_string($encoded) || strlen($encoded) > 262144 || !is_array(json_decode($encoded, true, 24))) continue;
                        $structuredBytes += strlen($encoded);
                        if ($structuredBytes > 262144) break;
                        $structured[] = array('type' => 'application/ld+json', 'data' => $record['data']);
                    }
                    if (array() !== $structured) $metadata['structured_data'] = $structured;
                }
                if ( is_string($file['metadata']['route_path'] ?? null) && '' !== trim($file['metadata']['route_path']) ) {
                    $metadata['route_path'] = trim($file['metadata']['route_path']);
                }
                if ( is_string($file['metadata']['post_type'] ?? null) && preg_match('/^[a-z0-9_-]{1,20}$/', strtolower($file['metadata']['post_type'])) ) {
                    $metadata['post_type'] = strtolower($file['metadata']['post_type']);
                }
                if ( is_array($file['metadata']['template_surface'] ?? null) ) {
                    $metadata['template_surface'] = $file['metadata']['template_surface'];
                }
                if ( is_array($file['metadata']['compilation'] ?? null) ) {
                    $metadata['compilation'] = $file['metadata']['compilation'];
                }
                $declaredContent = DeclaredContent::sanitize($file['metadata']['declared_content'] ?? null);
                if ( null !== $declaredContent ) {
                    $metadata['declared_content'] = $declaredContent;
                }
                if ( array() !== $metadata ) {
                    $normalized['metadata'] = $metadata;
                }
            }
            if ('html' === $kind) {
                $hooks = $artifact['script_hooks'] ?? null;
                $script = is_array($hooks) ? ($hooks[$path] ?? null) : null;
                $script ??= $file['script_hooks'] ?? null;
                if (is_string($script)) $normalized['script_hooks'] = substr($script, 0, RuntimeScriptEvidenceAnalyzer::MAX_SCRIPT_BYTES);
            }
            if ( ! isset($normalized['metadata']['template_surface']) && 'html' === $kind ) {
                $surface = $this->htmlTemplateSurfaceDeclaration($payload['content']);
                if ( null !== $surface ) {
                    $normalized['metadata']['template_surface'] = $surface;
                }
            }
            if ( isset($normalized['metadata']['template_surface']) ) {
                $normalized['metadata']['template_surface'] = $this->canonicalTemplateSurfaceDeclaration(
                    $normalized['metadata']['template_surface'],
                    $path
                );
            }
            foreach ( array('placement', 'type', 'media', 'source_media', CaptureEvidence::DEVICE_STYLE, 'source_path', 'selector', 'stylesheet_index', 'superseded_by') as $field ) {
                if ( isset($file[$field]) && is_scalar($file[$field]) && '' !== trim((string) $file[$field]) ) {
                    $normalized[$field] = (string) $file[$field];
                }
            }
            if (is_array($file['inline_references'] ?? null)) $normalized['inline_references'] = $file['inline_references'];
            if ( is_int($file['stylesheet_link_position'] ?? null) ) {
                $normalized['stylesheet_link_position'] = $file['stylesheet_link_position'];
            }
            foreach ( array('defer', 'async') as $field ) {
                if ( isset($file[$field]) ) {
                    $normalized[$field] = (bool) $file[$field];
                }
            }

            if ( 'mdx' === $kind ) {
                $diagnostics[] = ArtifactDiagnostics::make('mdx_source_document_detected', 'warning', 'MDX source document support is partial; the source was preserved and inspectable document/component metadata was extracted.', array('path' => $path));
            }

            $bytes += $normalized['bytes'];
            if ( $referenceMedia ) {
                $mediaBytes += $normalized['bytes'];
                ++$mediaFiles;
            } elseif ( null !== $sidecarDocument ) {
                $sidecarBytes += $normalized['bytes'];
            } elseif ( $capturedReport ) {
                $reportBytes += $normalized['bytes'];
            }
            $files[] = $normalized;
        }

        if ($expandInlineFiles) {
            array_push($diagnostics, ...CapturedEmbeddedDocuments::diagnostics($files));
        }
        $runtimeDeclarations = RuntimeDeclarations::bindAssetPublications($runtimeDeclarations, $files);
        $layoutGeometryProof = LayoutGeometryProof::normalize(is_array($artifact['layout_geometry_proof'] ?? null) ? $artifact['layout_geometry_proof'] : LayoutGeometryProof::declaredReport($files), $files);
        $diagnostics = array_merge($diagnostics, $layoutGeometryProof['diagnostics']);
        foreach ($files as &$file) {
            if ('html' === $file['kind']) $file['layout_geometry_proof'] = $layoutGeometryProof['proof'];
        }
        unset($file);
        if (is_string($artifact['script_hooks'] ?? null)) {
            $entry = ArtifactInput::entryFile($files, $safeEntrypoints);
            foreach ($files as &$file) {
                if ('html' !== ($file['kind'] ?? null) || $file['path'] !== ($entry['path'] ?? null)) continue;
                $file['script_hooks'] = substr($artifact['script_hooks'], 0, RuntimeScriptEvidenceAnalyzer::MAX_SCRIPT_BYTES);
                break;
            }
            unset($file);
        }
        $sourceHash = self::sourceHash($files, $runtimeDeclarations);
        if ( 0 < $rejected ) {
            ksort($rejectionCounts);
            $diagnostics[] = ArtifactDiagnostics::make('artifact_inputs_rejected', 'warning', 'One or more artifact inputs were ignored during normalization.', array(
                'rejected_count' => $rejected,
                'rejected_by_code' => $rejectionCounts,
                'samples' => $rejectionSamples,
                'samples_omitted' => max(0, $rejected - count($rejectionSamples)),
            ));
        }
        return array(
            'files'          => $files,
            'diagnostics'    => ArtifactDiagnostics::dedupe($diagnostics),
            'rejected_count' => $rejected,
            'bytes'          => $bytes,
            'limits'         => $limits,
            'entrypoints'    => array_values(array_unique($safeEntrypoints)),
            'source_hash'    => $sourceHash,
            'hash_payload'   => $sourceHash,
            'runtime_declarations' => $runtimeDeclarations,
            'layout_geometry_proof' => $layoutGeometryProof['proof'],
            'truncation_impact' => $truncationImpact,
        );
    }

    /**
     * Is this file carried as a portable payload reference the compiler keeps
     * closed? Such a file contributes no parsed bytes, so it is budgeted as
     * media. The rule is the single source of truth shared with StagedTransport.
     *
     * @param array<string,mixed> $file
     */
    public static function isReferenceBackedBinary(array $file): bool
    {
        if (!isset($file['payload_reference'])) return false;
        if (EmbeddedDocument::isSourcePath((string) ($file['path'] ?? ''))) return true;
        $mime = strtolower((string) ($file['mime_type'] ?? $file['type'] ?? ''));
        if ('image/svg+xml' === $mime || str_ends_with(strtolower((string) ($file['path'] ?? '')), '.svg')) return false;
        $extension = strtolower(pathinfo((string) ($file['path'] ?? ''), PATHINFO_EXTENSION));
        // A companion text file consumes the source budget even when the
        // producer omits its MIME type. It is copied, not parsed as source.
        if ('' === $mime && 'txt' === $extension) $mime = 'text/plain';
        return !str_starts_with($mime, 'text/')
            && !in_array($mime, self::REFERENCE_TEXT_MIME_TYPES, true)
            && !in_array($extension, self::REFERENCE_TEXT_EXTENSIONS, true);
    }

    /**
     * Box-tree sidecars are optional evidence, declared or not. They come
     * last, smallest first, so budget pressure drops the largest before it can
     * displace a declared report or a smaller sidecar. Preserve source order
     * for all other inputs and for equal-sized sidecars.
     *
     * @param array<array-key,array<string,mixed>> $files
     * @return array<array-key,array<string,mixed>>
     */
    /**
     * Box-tree intake is off by default (#7352): the import is the import of
     * the same capture without sidecars, and the withheld evidence is
     * reported rather than silently ignored.
     *
     * @param array<int,array<string,mixed>> $files
     * @return array{trees:array<string,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>}
     */

    /**
     * SHA-256 of each source document's original bytes, by safe path, when
     * the artifact carries box-tree sidecars; otherwise none. Each inline
     * document's {@see BoxTree::scriptlessHash()} goes to $scriptless.
     *
     * @param array<int,array<string,mixed>> $files
     * @param array<string,string> $scriptless
     * @param-out array<string,string> $scriptless
     * @return array<string,string>
     */
    private function boxTreeIntakeHashes(array $files, array &$scriptless = array()): array
    {
        $hasSidecar = false;
        foreach ($files as $file) {
            if (BoxTree::isSidecarPath(ArtifactPath::safeRelativePath((string) ($file['path'] ?? '')))) { $hasSidecar = true; break; }
        }
        if (! $hasSidecar) return array();
        $hashes = array();
        foreach ($files as $file) {
            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            if ('' === $path || isset($hashes[$path]) || ! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), array('html', 'htm'), true)) continue;
            $payload = $this->payload($file, $path);
            if (! $payload['accepted']) continue;
            // A payload reference names its bytes by their digest.
            if (is_string($payload['payload_reference']['sha256'] ?? null)) $hashes[$path] = strtolower($payload['payload_reference']['sha256']);
            elseif (! $payload['binary']) {
                $hashes[$path] = hash('sha256', $payload['content']);
                $scriptless[$path] = BoxTree::scriptlessHash($payload['content']);
            }
        }
        return $hashes;
    }

    public static function reportsBeforeSidecars(array $files): array
    {
        $normalizer = new self();
        $sizes = array();
        foreach ($files as $key => $file) {
            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            if (\Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isSidecarPath($path)) {
                $sizes[$key] = $normalizer->payload($file, $path)['bytes'];
            }
        }
        uksort($files, static function (int|string $left, int|string $right) use ($sizes): int {
            if (!isset($sizes[$left])) return isset($sizes[$right]) ? -1 : 0;
            if (!isset($sizes[$right])) return 1;
            return $sizes[$left] <=> $sizes[$right];
        });
        return $files;
    }

    /**
     * Safe paths of the artifact's HTML documents, as keys.
     *
     * @param array<array-key,array<string,mixed>> $files
     * @return array<string,true>
     */
    public static function documentPaths(array $files): array
    {
        $paths = array();
        foreach ($files as $file) {
            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            if (!EmbeddedDocument::isSourcePath($path) && 1 === preg_match('/\.html?$/i', $path)) $paths[$path] = true;
        }
        return $paths;
    }

    /** @param array<string,int> $counts @param array<int,array<string,mixed>> $samples @param array<string,mixed> $file */
    private function recordRejection(array &$counts, array &$samples, string $code, array $file, string $path, ?int $bytes): void
    {
        $counts[$code] = ($counts[$code] ?? 0) + 1;
        if (count($samples) >= self::MAX_REJECTION_SAMPLES) return;
        $samples[] = $this->rejectionSample($code, $file, $path, $bytes);
    }

    /** @param array<string,mixed> $file @return array<string,mixed> */
    private function rejectionSample(string $code, array $file, string $path, ?int $bytes): array
    {
        $sample = array('code' => $code);
        if ('' !== $path) $sample['path'] = mb_strcut($path, 0, self::MAX_REJECTION_SAMPLE_PATH_BYTES, 'UTF-8');
        if (null !== $bytes) $sample['bytes'] = $bytes;
        $role = ArtifactPath::sanitizeKey((string) ($file['role'] ?? ''));
        if (in_array($role, self::SAMPLE_ROLES, true)) $sample['declared_role'] = $role;
        $type = ArtifactPath::sanitizeKey((string) ($file['type'] ?? ''));
        if (in_array($type, self::SAMPLE_TYPES, true)) $sample['declared_type'] = $type;
        return $sample;
    }

    /**
     * Bounded evidence for files omitted solely because the file limit was
     * reached. Only references from admitted files can affect the compiled
     * output, so those determine whether the omission is a gating loss.
     *
     * @param array<int,array<string,mixed>> $omittedFiles
     * @param array<int,array<string,mixed>> $admittedFiles
     * @return array<string,mixed>
     */
    private function truncationImpact(array $omittedFiles, array $admittedFiles): array
    {
        $byClass = array(
            'generated' => array('count' => 0, 'bytes' => 0),
            'source' => array('count' => 0, 'bytes' => 0),
        );
        $omittedPaths = array();
        $pathSamples = array();
        $seenPaths = array_fill_keys(array_column($admittedFiles, 'path'), true);
        foreach ( $omittedFiles as $file ) {
            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            if ( '' === $path ) {
                continue;
            }
            $payload = $this->payload($file, $path);
            if ( ! $payload['accepted'] ) {
                continue;
            }
            // Omitted rows share the same canonical namespace as admitted rows.
            // A later duplicate becomes assets/logo-2.svg, not assets/logo.svg.
            $path = self::dedupePath($path, $seenPaths);
            $seenPaths[$path] = true;
            $class = in_array((string) ($file['source'] ?? ''), array('inline-style', 'inline-script'), true) ? 'generated' : 'source';
            ++$byClass[$class]['count'];
            $byClass[$class]['bytes'] += $payload['bytes'];
            $omittedPaths[$path] = $class;
            $pathSamples[] = array('path' => $path, 'source_class' => $class, 'bytes' => $payload['bytes']);
        }
        usort($pathSamples, static fn(array $left, array $right): int => strcmp($left['path'], $right['path']));

        $referenceSamples = array();
        $references = new ReferenceAnalyzer();
        foreach ( $admittedFiles as $file ) {
            if ( ! empty($file['binary']) ) {
                continue;
            }
            $path = (string) ($file['path'] ?? '');
            $candidates = 'css' === ($file['kind'] ?? '')
                ? $references->cssReferenceCandidates((string) ($file['content'] ?? ''), $path)
                : (in_array($file['kind'] ?? '', array('html', 'blocks'), true) ? $references->htmlReferenceCandidates((string) ($file['content'] ?? ''), $path) : array());
            foreach ( $candidates as $candidate ) {
                $resolvedPath = ArtifactPath::resolveRelativePath($candidate['url'], $path);
                if ( ! isset($omittedPaths[$resolvedPath]) ) {
                    continue;
                }
                $referenceSamples[] = array(
                    'source_path' => $path,
                    'selector' => $candidate['selector'],
                    'attribute' => $candidate['attribute'],
                    'resolved_path' => $resolvedPath,
                    'source_class' => $omittedPaths[$resolvedPath],
                );
            }
        }
        usort($referenceSamples, static fn(array $left, array $right): int => strcmp(json_encode($left) ?: '', json_encode($right) ?: ''));

        $omittedCount = $byClass['generated']['count'] + $byClass['source']['count'];
        $omittedBytes = $byClass['generated']['bytes'] + $byClass['source']['bytes'];
        $impact = array(
            'schema' => 'blocks-engine/artifact-truncation-impact/v1',
            'completeness' => array() === $referenceSamples ? 'warning' : 'gating_loss',
            'omitted_count' => $omittedCount,
            'omitted_bytes' => $omittedBytes,
            'omitted_by_source_class' => $byClass,
            'omitted_path_samples' => array_slice($pathSamples, 0, 10),
            'reference_reachability' => array(
                'referenced_omitted_count' => count(array_unique(array_column($referenceSamples, 'resolved_path'))),
                'reference_samples' => array_slice($referenceSamples, 0, 10),
            ),
        );
        $impact['evidence_hash'] = hash('sha256', RuntimeDeclarations::canonicalJson($impact));
        return $impact;
    }

    /** @param array<string,mixed> $artifact @return array{max_files:int,max_file_bytes:int,max_total_bytes:int,max_media_files:int,max_media_file_bytes:int,max_media_total_bytes:int,max_report_file_bytes:int,max_report_total_bytes:int} */
    private function limits(array $artifact): array
    {
        $requested = ArrayField::array($artifact, 'compiler_limits');
        return array(
            'max_files'       => min(self::MAX_FILES, max(1, (int) ($requested['max_files'] ?? self::DEFAULT_MAX_FILES))),
            'max_file_bytes'  => min(self::MAX_FILE_BYTES, max(1, (int) ($requested['max_file_bytes'] ?? self::DEFAULT_MAX_FILE_BYTES))),
            'max_total_bytes' => min(self::MAX_TOTAL_BYTES, max(1, (int) ($requested['max_total_bytes'] ?? self::DEFAULT_MAX_TOTAL_BYTES))),
            'max_media_files'       => min(self::MAX_MEDIA_FILES, max(1, (int) ($requested['max_media_files'] ?? self::DEFAULT_MAX_MEDIA_FILES))),
            'max_media_file_bytes'  => min(self::MAX_MEDIA_FILE_BYTES, max(1, (int) ($requested['max_media_file_bytes'] ?? self::DEFAULT_MAX_MEDIA_FILE_BYTES))),
            'max_media_total_bytes' => min(self::MAX_MEDIA_TOTAL_BYTES, max(1, (int) ($requested['max_media_total_bytes'] ?? self::DEFAULT_MAX_MEDIA_TOTAL_BYTES))),
            'max_report_file_bytes'  => min(self::MAX_REPORT_FILE_BYTES, max(1, (int) ($requested['max_report_file_bytes'] ?? self::DEFAULT_MAX_REPORT_FILE_BYTES))),
            'max_report_total_bytes' => min(self::MAX_REPORT_TOTAL_BYTES, max(1, (int) ($requested['max_report_total_bytes'] ?? self::DEFAULT_MAX_REPORT_TOTAL_BYTES))),
        );
    }

    /**
     * The capture reports this artifact declares, as a path lookup set.
     *
     * `reports` is the same declaration the source manifest already carries for
     * these files; it is what keeps them addressable at the artifact root
     * instead of under the website tree. Reusing it here means one declaration
     * decides both where a report lives and which budget bounds it.
     *
     * @param array<string,mixed> $artifact
     * @return array<string,true>
     */
    public static function declaredReports(array $artifact): array
    {
        $reports = array();
        foreach (ArrayField::array($artifact, 'reports') as $report) {
            if (!is_string($report)) continue;
            $path = ArtifactPath::safeRelativePath($report);
            if ('' !== $path) $reports[$path] = true;
        }
        return $reports;
    }

    /**
     * @param array<string, mixed> $artifact
     * @return array<int, array<string, mixed>>
     */
    private function rawFiles(array $artifact): array
    {
        $files = array();
        foreach ( array('files', 'artifacts', 'outputs') as $key ) {
            if ( ! is_array($artifact[$key] ?? null) ) {
                continue;
            }
            foreach ( $artifact[$key] as $path => $file ) {
                if ( is_array($file) ) {
                    $pathSource = $file['path'] ?? $file['name'] ?? $path;
                    $file['path'] = is_scalar($pathSource) ? (string) $pathSource : '';
                    $file['source'] = is_scalar($file['source'] ?? null) ? (string) $file['source'] : $key;
                    $files[] = $file;
                    continue;
                }
                if ( is_string($file) ) {
                    $files[] = array(
                        'path'    => is_string($path) ? $path : 'artifact-' . $path . '.html',
                        'content' => $file,
                        'kind'    => '',
                        'source'  => $key,
                    );
                }
            }
        }
        foreach ( array('html', 'generated_html', 'content', 'body') as $key ) {
            if ( is_string($artifact[$key] ?? null) && '' !== trim($artifact[$key]) ) {
                $files[] = array(
                    'path'    => 'index.html',
                    'content' => $artifact[$key],
                    'kind'    => 'html',
                    'source'  => $key,
                );
            }
        }
        foreach ( array(
            'css'        => 'style.css',
            'styles'     => 'style.css',
            'javascript' => 'site.js',
            'js'         => 'site.js',
            'script'     => 'site.js',
        ) as $key => $path ) {
            if ( is_string($artifact[$key] ?? null) && '' !== trim($artifact[$key]) ) {
                $files[] = array(
                    'path'    => $path,
                    'content' => $artifact[$key],
                    'kind'    => str_contains($path, '.css') ? 'css' : 'js',
                    'source'  => $key,
                );
            }
        }

        return $files;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private function withInlineStyleFiles(array $files): array
    {
        $expanded = array();
        foreach ( $files as $file ) {
            $expanded[] = $file;

            if (!empty($file['metadata']['compilation']['included_component'])) continue;

            $content = $this->payload($file, (string) ($file['path'] ?? ''))['content'];
            if ( ! $this->isHtmlLikeFile($file) || '' === trim($content) ) {
                continue;
            }

            // A page's <style> and <link> elements form one cascade sequence.
            // Record how many stylesheet links precede each <style> so later
            // enqueue ordering can place it between the same links.
            $linkOffsets = array();
            foreach ( StyleTagScanner::scanLinks($content) as $link ) {
                $rel = preg_split('/\s+/', strtolower(trim(HtmlTagScanner::attribute($link['tag'], 'rel')))) ?: array();
                if ( in_array('stylesheet', $rel, true) && '' !== HtmlTagScanner::attribute($link['tag'], 'href') ) {
                    $linkOffsets[] = $link['offset'];
                }
            }
            $styles = array();
            foreach ( StyleTagScanner::scan($content) as $style ) {
                $attributes = $style['attributes'];
                // Each sheet is its own stylesheet: close what its end leaves
                // open before anything is appended or joined to it.
                $css = CssSyntaxScanner::closedAtEnd(trim($style['content']));
                if ( '' === $css || ! StyleTagScanner::isCssType(HtmlTagScanner::attribute($attributes, 'type')) ) {
                    continue;
                }
                $linkPosition = count(array_filter($linkOffsets, static fn(int $offset): bool => $offset < $style['offset']));
                // A sheet delivered under its own media never applies a nested
                // @media its delivery excludes. A device-selected sheet's
                // `media` is inert capture state, not its delivery, so it keeps
                // every block.
                if ( '' === HtmlTagScanner::attribute($attributes, CaptureEvidence::DEVICE_STYLE) && ! array_key_exists(CaptureEvidence::SOURCE_MEDIA, HtmlTagScanner::attributes($attributes)) ) {
                    $css = MediaCondition::withoutUnreachableBlocks($css, HtmlTagScanner::attribute($attributes, 'media'));
                }
                $styles[] = array( 'content' => $css, 'media' => HtmlTagScanner::attribute($attributes, 'media'), 'source_media' => array_key_exists(CaptureEvidence::SOURCE_MEDIA, \Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner::attributes($attributes)) ? StyleTagScanner::authorMedia($attributes) : null, CaptureEvidence::DEVICE_STYLE => HtmlTagScanner::attribute($attributes, CaptureEvidence::DEVICE_STYLE), 'type' => HtmlTagScanner::attribute($attributes, 'type'), 'link_position' => $linkPosition );
            }
            // Spacing and custom properties inline on <body> are data the
            // reader sees, but the document is re-wrapped in a bare <body>
            // before it reaches the transformer, so it is gone by then. Carry
            // it as authored CSS while the source document is still intact.
            // It rides on the last inline stylesheet, which keeps both the
            // precedence inline style had and the file count the caller's
            // compiler budget was reserved against.
            $bodySpacing = InlineBodyStyle::rule($content);
            if ( '' !== $bodySpacing ) {
                if ( array() === $styles ) {
                    $styles[] = array( 'content' => $bodySpacing, 'media' => '', 'type' => '' );
                } else {
                    $last = count($styles) - 1;
                    $styles[$last]['content'] = $styles[$last]['content'] . "\n" . $bodySpacing;
                }
            }
            foreach ( $styles as $index => $style ) {
                $expanded[] = $this->withInheritedCompilation($file, array(
                    'path'      => '',
                    'content'   => $style['content'],
                    'kind'      => 'css',
                    'mime_type' => 'text/css',
                    'role'      => 'stylesheet',
                    'intent'    => 'style',
                    'source'    => 'inline-style',
                    'source_path' => ArtifactPath::safeRelativePath((string) ($file['path'] ?? 'index.html')),
                    'stylesheet_index' => $index + 1,
                    'stylesheet_link_position' => $style['link_position'] ?? null,
                    'media' => $style['media'],
                    'source_media' => $style['source_media'] ?? null,
                    'type' => $style['type'],
                ) + ('' !== ($style[CaptureEvidence::DEVICE_STYLE] ?? '') ? array(CaptureEvidence::DEVICE_STYLE => $style[CaptureEvidence::DEVICE_STYLE]) : array()));
            }
        }

        return $expanded;
    }

    /** @param array<int,array<string,mixed>> $files @return array<int,array<string,mixed>> */
    private function sourceFilesBeforeGeneratedExpansions(array $files, int $maxFiles): array
    {
        if (count(array_filter($files, static fn(array $file): bool => !self::isReferenceBackedBinary($file))) <= $maxFiles) return $files;
        $sourceFiles = array();
        $generatedFiles = array();
        foreach ($files as $file) {
            if (isset($file['inline_references'])) {
                $generatedFiles[] = $file;
            } else {
                $sourceFiles[] = $file;
            }
        }
        return array_merge($sourceFiles, $generatedFiles);
    }

    /**
     * @param array<string, mixed> $file
     */
    private function isHtmlLikeFile(array $file): bool
    {
        $kind = strtolower((string) ($file['kind'] ?? $file['type'] ?? ''));
        $mimeType = strtolower((string) ($file['mime_type'] ?? $file['mime'] ?? $file['media_type'] ?? ''));
        $path = strtolower((string) ($file['path'] ?? ''));

        return ( in_array($kind, array( '', 'html' ), true) || str_contains($kind, 'html') )
            && ( '' === $mimeType || str_contains($mimeType, 'html') )
            && ( '' === $path || preg_match('/\.html?$/', $path) || 'index.html' === $path );
    }

    /**
     * One-owner expansions follow that owner; assets referenced by distinct
     * owners belong to the shared partition, with ownership on each reference.
     * @param array<string,mixed> $file
     * @return array<string,mixed>|null
     */
    public static function inlineExpansionOwnership(array $file): ?array
    {
        if (!isset($file['inline_references'])) return null;
        $owners = array();
        foreach ($file['inline_references'] as $reference) {
            $owner = $reference['metadata']['compilation'] ?? array('scope' => 'page', 'id' => $reference['source_path']);
            if (!in_array($owner, $owners, true)) $owners[] = $owner;
        }
        return 1 === count($owners) ? $owners[0] : array('scope' => 'shared');
    }

    /**
     * Content owns the payload; occurrences own page-local cascade/runtime facts.
     * Re-scanning HTML is safe: identical occurrence records are set members.
     * @param list<array<string,mixed>> $files
     * @return list<array<string,mixed>>
     */
    public function contentAddressInlineFiles(array $files): array
    {
        $result = array();
        $indexes = array();
        foreach ($files as $file) {
            if (!in_array($file['source'] ?? '', array('inline-style', 'inline-script'), true)) {
                $result[] = $file;
                continue;
            }
            $references = $file['inline_references'] ?? array(array_intersect_key($file, array_flip(array('source_path', 'stylesheet_index', 'stylesheet_link_position', 'media', 'source_media', CaptureEvidence::DEVICE_STYLE, 'placement', 'selector', 'defer', 'async', 'superseded_by', 'metadata'))));
            // Address the same canonical bytes payload() will publish, including
            // inline bodies extracted from base64 HTML or resolved includes.
            $file['content'] = $this->normalizeContent($file['content']);
            $digest = hash('sha256', ($file['intent'] ?? '') . "\0" . ($file['type'] ?? '') . "\0" . $file['content']);
            $path = isset($file['inline_references']) ? $file['path'] : 'inline/' . $digest . '.' . $file['kind'];
            if (!isset($indexes[$path])) {
                $indexes[$path] = count($result);
                foreach (array('source_path', 'stylesheet_index', 'stylesheet_link_position', 'media', 'source_media', CaptureEvidence::DEVICE_STYLE, 'placement', 'selector', 'defer', 'async', 'superseded_by', 'metadata') as $field) unset($file[$field]);
                $file['path'] = $path;
                $file['inline_references'] = array();
                $result[] = $file;
            }
            $index = $indexes[$path];
            foreach ($references as $reference) {
                // normalize() stringifies scalar ordering fields.
                if (isset($reference['stylesheet_index'])) $reference['stylesheet_index'] = (string) $reference['stylesheet_index'];
                if (!in_array($reference, $result[$index]['inline_references'], true)) $result[$index]['inline_references'][] = $reference;
            }
        }
        return $result;
    }

    /**
     * Iterate occurrences when consuming page-local facts, not asset identity.
     * @param list<array<string,mixed>> $files
     * @return list<array<string,mixed>>
     */
    public static function inlineOccurrences(array $files): array
    {
        $rows = array();
        foreach ($files as $file) {
            // Direct projector inputs can be unnormalized occurrence records.
            if (in_array($file['source'] ?? '', array('inline-style', 'inline-script'), true)) {
                $file['kind'] = 'inline-style' === $file['source'] ? 'css' : 'js';
            }
            if (!isset($file['inline_references'])) { $rows[] = $file; continue; }
            $references = $file['inline_references'];
            unset($file['inline_references']);
            foreach ($references as $reference) $rows[] = array_replace($file, $reference);
        }
        return $rows;
    }

    /**
     * Inline occurrences inherit explicit parent compilation ownership.
     * The ordinary page owner is implicit in the reference's source_path.
     *
     * @param array<string,mixed> $file
     * @param array<string,mixed> $expandedFile
     * @return array<string,mixed>
     */
    private function withInheritedCompilation(array $file, array $expandedFile): array
    {
        if ( is_array($file['metadata']['compilation'] ?? null) ) {
            $ownership = array_intersect_key($file['metadata']['compilation'], array_flip(array('scope', 'id')));
            if ($ownership !== array('scope' => 'page', 'id' => ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''))) && isset($ownership['scope'])) $expandedFile['metadata'] = array('compilation' => $ownership);
        }
        return $expandedFile;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    private function withInlineScriptFiles(array $files): array
    {
        $expanded = array();
        foreach ( $files as $file ) {
            $expanded[] = $file;

            if (!empty($file['metadata']['compilation']['included_component'])) continue;

            $content = $this->payload($file, (string) ($file['path'] ?? ''))['content'];
            if ( ! $this->isHtmlLikeFile($file) || '' === trim($content) ) {
                continue;
            }

            $scriptIndex = 0;
            foreach ( HtmlTagScanner::scan($content, 'script') as $script ) {
                ++$scriptIndex;
                if (CaptureReplayScripts::isReplayScript($script['tag']) || array_key_exists(CaptureEvidence::CHOICE_RUNTIME, HtmlTagScanner::attributes($script['tag']))) continue;
                $attributes = $script['attributes'];
                $body = trim($script['content']);
                if ( '' === $body || '' !== HtmlTagScanner::attribute($attributes, 'src') || ! $this->isExecutableScriptType(HtmlTagScanner::attribute($attributes, 'type')) ) {
                    continue;
                }

                $expanded[] = $this->withInheritedCompilation($file, array(
                    'path'        => '',
                    'content'     => $body,
                    'kind'        => 'js',
                    'mime_type'   => 'text/javascript',
                    'role'        => 'script',
                    'intent'      => 'behavior',
                    'source'      => 'inline-script',
                    'placement'   => $script['placement'],
                    'type'        => HtmlTagScanner::attribute($attributes, 'type'),
                    'defer'       => $this->hasBooleanAttribute($attributes, 'defer'),
                    'async'       => $this->hasBooleanAttribute($attributes, 'async'),
                    'superseded_by' => HtmlTagScanner::attribute($attributes, 'data-blocks-engine-superseded-by'),
                    'source_path' => ArtifactPath::safeRelativePath((string) ($file['path'] ?? 'index.html')),
                    'selector'    => 'script:nth-of-type(' . $scriptIndex . ')',
                ));
            }
        }

        return $expanded;
    }

    private function isExecutableScriptType(string $type): bool
    {
        $type = strtolower(trim($type));
        return '' === $type || in_array($type, array('module', 'text/javascript', 'application/javascript', 'text/ecmascript', 'application/ecmascript'), true);
    }

    private function hasBooleanAttribute(string $attributes, string $name): bool
    {
        return array_key_exists(strtolower($name), HtmlTagScanner::attributes($attributes));
    }

    /**
     * @param array<string, mixed> $file
     * @return array{accepted: bool, content: string, content_base64: string, encoding: string, binary: bool, bytes: int, diagnostics: array<int, array<string, mixed>>, payload_reference?: array{schema:string,id:string,bytes:int,sha256:string}}
     */
    public function payload(array $file, string $path): array
    {
        if (is_array($file['payload_reference'] ?? null)) {
            $reference = $file['payload_reference'];
            if ('blocks-engine/payload-reference/v1' !== ($reference['schema'] ?? null) || !is_string($reference['id'] ?? null) || '' === $reference['id'] || !is_int($reference['bytes'] ?? null) || $reference['bytes'] < 0 || !is_string($reference['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/', $reference['sha256'])) {
                return array('accepted' => false, 'content' => '', 'content_base64' => '', 'encoding' => 'reference', 'binary' => false, 'bytes' => 0, 'diagnostics' => array(ArtifactDiagnostics::make('invalid_payload_reference', 'warning', 'An artifact file was ignored because its payload reference is invalid.', array('path' => $path))));
            }
            return array('accepted' => true, 'content' => '', 'content_base64' => '', 'encoding' => 'reference', 'binary' => true, 'bytes' => $reference['bytes'], 'diagnostics' => array(), 'payload_reference' => array('schema' => $reference['schema'], 'id' => $reference['id'], 'bytes' => $reference['bytes'], 'sha256' => $reference['sha256']));
        }
        $embedded = EmbeddedDocument::isSourcePath($path);
        if ( is_string($file['content_base64'] ?? null) ) {
            $base64 = preg_replace('/\s+/', '', $file['content_base64']) ?? '';
            $decoded = base64_decode($base64, true);
            if ( false === $decoded ) {
                return array('accepted' => false, 'content' => '', 'content_base64' => '', 'encoding' => 'base64', 'binary' => false, 'bytes' => 0, 'diagnostics' => array(ArtifactDiagnostics::make('invalid_base64_content', 'warning', 'An artifact file was ignored because content_base64 is not valid base64.', array('path' => $path))));
            }

            if ($embedded) {
                return array('accepted' => true, 'content' => $decoded, 'content_base64' => $base64, 'encoding' => 'base64', 'binary' => true, 'bytes' => strlen($decoded), 'diagnostics' => array());
            }
            $binary = $this->looksBinary($decoded);
            $diagnostics = array();
            if ( ! $binary ) {
                $transcoded = $this->utf8Text($file, $path, $decoded) ?? $decoded;
                if ( $transcoded !== $decoded ) {
                    $decoded = $transcoded;
                    $base64 = base64_encode($decoded);
                }
            }
            if ( ! $binary && is_string($file['content'] ?? null) && '' !== $file['content'] && $file['content'] !== $decoded ) {
                $diagnostics[] = ArtifactDiagnostics::make('content_base64_preferred', 'info', 'Both content and content_base64 were provided; decoded content_base64 was used as the canonical payload.', array('path' => $path));
            }

            return array('accepted' => true, 'content' => $binary ? '' : $decoded, 'content_base64' => $base64, 'encoding' => 'base64', 'binary' => $binary, 'bytes' => strlen($decoded), 'diagnostics' => $diagnostics);
        }

        $contentKey = array_key_exists('content', $file) ? 'content' : (array_key_exists('body', $file) ? 'body' : (array_key_exists('text', $file) ? 'text' : null));
        if (null === $contentKey || !is_string($file[$contentKey])) {
            return array('accepted' => false, 'content' => '', 'content_base64' => '', 'encoding' => 'text', 'binary' => false, 'bytes' => 0, 'diagnostics' => array(ArtifactDiagnostics::make('missing_file_payload', 'warning', 'An artifact file was ignored because it has no explicit text or base64 payload.', array('path' => $path))));
        }
        $content = $file[$contentKey];
        if ($embedded) {
            return array('accepted' => true, 'content' => $content, 'content_base64' => '', 'encoding' => 'base64', 'binary' => true, 'bytes' => strlen($content), 'diagnostics' => array());
        }
        $text = $this->utf8Text($file, $path, $content);
        if ( null !== $text ) {
            $content = $this->normalizeContent($text);
        }
        return array('accepted' => true, 'content' => $content, 'content_base64' => '', 'encoding' => 'text', 'binary' => false, 'bytes' => strlen($content), 'diagnostics' => array());
    }

    /**
     * The single text-intake boundary: a text artifact's bytes decoded to
     * UTF-8 (see toUtf8()), or null when the file is not text. Resource
     * payloads belong to the capture: importers verify their raw bytes
     * against recorded digests, even when the payload is text (SVG), so they
     * and non-text kinds are left alone. Resolved includes were already
     * normalized when their fragments were read.
     *
     * @param array<string, mixed> $file
     */
    private function utf8Text(array $file, string $path, string $content): ?string
    {
        $mimeType = $this->mimeType((string) ($file['mime_type'] ?? $file['mime'] ?? $file['media_type'] ?? (str_contains((string) ($file['type'] ?? ''), '/') ? $file['type'] : '')), $path);
        $kind = $this->kind((string) ($file['kind'] ?? $file['type'] ?? ''), $path, $content, $mimeType);
        if ( ! $this->isTextKind($kind) || preg_match('#^(image|font|audio|video)/#', $mimeType) || ! empty($file['metadata']['compilation']['resolved_html_includes']) ) {
            return null;
        }
        return self::toUtf8($content, $kind);
    }

    /**
     * Decodes a text artifact's bytes to UTF-8 once, at intake, so everything
     * downstream (DOM parsing, JSON encoding, digests) can assume UTF-8.
     *
     * Valid UTF-8 is returned byte-identical, BOM included. Other bytes are
     * decoded with the encoding the text declares: a UTF-16 byte order mark,
     * an HTML `<meta charset>` in the first 1024 bytes, or a leading CSS
     * `@charset`. Undeclared bytes are decoded as Windows-1252, the superset
     * of Latin-1 browsers use for undeclared legacy pages.
     *
     * @param string $kind The artifact kind (`html`, `css`, `js`, ...), which decides where a declaration may appear.
     */
    private static function toUtf8(string $bytes, string $kind): string
    {
        if (1 === preg_match('//u', $bytes)) return $bytes;

        if (str_starts_with($bytes, "\xFF\xFE")) return self::convertEncoding(substr($bytes, 2), 'UTF-16LE') ?? self::fromWindows1252($bytes);
        if (str_starts_with($bytes, "\xFE\xFF")) return self::convertEncoding(substr($bytes, 2), 'UTF-16BE') ?? self::fromWindows1252($bytes);
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) return mb_scrub($bytes, 'UTF-8');

        $label = self::declaredCharset($bytes, $kind);
        if (null === $label || in_array($label, self::WINDOWS_1252_LABELS, true)) return self::fromWindows1252($bytes);
        if (in_array($label, self::UTF8_LABELS, true)) return mb_scrub($bytes, 'UTF-8');

        return self::convertEncoding($bytes, $label) ?? self::fromWindows1252($bytes);
    }

    /** The lowercase encoding label the text declares for itself, if any. */
    private static function declaredCharset(string $bytes, string $kind): ?string
    {
        if ('html' === $kind && 1 === preg_match('/<meta\b[^>]*?\bcharset\s*=\s*["\']?\s*([a-z0-9._:-]+)/i', substr($bytes, 0, 1024), $match)) {
            return strtolower($match[1]);
        }
        if ('css' === $kind && 1 === preg_match('/^@charset "([^"]{1,64})";/', $bytes, $match)) {
            return strtolower(trim($match[1]));
        }
        return null;
    }

    private static function convertEncoding(string $bytes, string $encoding): ?string
    {
        try {
            $decoded = mb_convert_encoding($bytes, 'UTF-8', $encoding);
        } catch (\ValueError) {
            return null;
        }
        return is_string($decoded) && 1 === preg_match('//u', $decoded) ? $decoded : null;
    }

    private static function fromWindows1252(string $bytes): string
    {
        return (string) preg_replace_callback('/[\x80-\xFF]/', static function (array $match): string {
            $byte = ord($match[0]);
            return (string) mb_chr($byte < 0xA0 ? self::WINDOWS_1252_C1[$byte - 0x80] : $byte, 'UTF-8');
        }, $bytes);
    }

    private function kind(string $kind, string $path, string $content, string $mimeType): string
    {
        $kind = ArtifactPath::sanitizeKey($kind);
        if ( in_array($kind, array('html', 'css', 'js', 'jsx', 'tsx', 'json', 'markdown', 'mdx', 'asset', 'blocks'), true) ) {
            return $kind;
        }
        if ( str_contains($mimeType, '/') ) {
            if ( str_contains($mimeType, 'html') ) {
                return 'html';
            }
            if ( 'text/css' === $mimeType ) {
                return 'css';
            }
            if ( in_array($mimeType, array('application/javascript', 'text/javascript', 'application/ecmascript', 'text/ecmascript'), true) ) {
                return 'js';
            }
            if ( 'application/json' === $mimeType ) {
                return 'json';
            }
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($extension) {
            'html', 'htm' => 'html',
            'css' => 'css',
            'js', 'mjs' => 'js',
            'jsx' => 'jsx',
            'tsx' => 'tsx',
            'json' => 'json',
            'md', 'markdown' => 'markdown',
            'mdx' => 'mdx',
            default => str_contains($content, '<!-- wp:') ? 'blocks' : 'asset',
        };
    }

    private function mimeType(string $mimeType, string $path): string
    {
        if ( 'svg' === strtolower(pathinfo($path, PATHINFO_EXTENSION)) ) {
            return 'image/svg+xml';
        }
        $mimeType = strtolower(trim($mimeType));
        if ( preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mimeType) ) {
            return $mimeType;
        }
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'html', 'htm' => 'text/html',
            'css' => 'text/css',
            'js', 'mjs' => 'application/javascript',
            'jsx' => 'text/jsx',
            'tsx' => 'text/tsx',
            'json' => 'application/json',
            'md', 'markdown' => 'text/markdown',
            'mdx' => 'text/mdx',
            'txt' => 'text/plain',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'bmp' => 'image/bmp',
            'ico' => 'image/x-icon',
            'eot' => 'application/vnd.ms-fontobject',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'wav' => 'audio/wav',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            'pdf' => 'application/pdf',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'otf' => 'font/otf',
            default => 'application/octet-stream',
        };
    }

    private function isBinaryMimeType(string $mimeType): bool
    {
        return ! str_starts_with($mimeType, 'text/') && ! in_array($mimeType, array('application/json', 'application/javascript', 'image/svg+xml'), true);
    }

    private function isTextKind(string $kind): bool
    {
        return in_array($kind, array('html', 'css', 'js', 'jsx', 'tsx', 'json', 'markdown', 'mdx', 'blocks'), true);
    }

    private function role(string $role, string $kind, string $mimeType, string $path): string
    {
        $role = ArtifactPath::sanitizeKey($role);
        if ( '' !== $role ) {
            return $role;
        }
        if ( 'html' === $kind ) {
            return preg_match('#(^|/)index\.html?$#i', $path) ? 'entry' : 'document';
        }
        if ( 'css' === $kind ) {
            return 'stylesheet';
        }
        if ( 'js' === $kind ) {
            return 'script';
        }
        if ( str_starts_with($mimeType, 'image/') ) {
            return 'image';
        }
        if ( str_starts_with($mimeType, 'audio/') ) {
            return 'audio';
        }
        if ( str_starts_with($mimeType, 'video/') ) {
            return 'video';
        }
        if ( 'application/pdf' === $mimeType ) {
            return 'document';
        }
        if ( str_starts_with($mimeType, 'font/') ) {
            return 'font';
        }
        if ( in_array($kind, array('json', 'markdown'), true) ) {
            return 'data';
        }

        return 'asset';
    }

    private function intent(string $intent, string $kind, string $role): string
    {
        $intent = ArtifactPath::sanitizeKey($intent);
        if ( '' !== $intent ) {
            return $intent;
        }
        if ( 'css' === $kind || 'stylesheet' === $role ) {
            return 'style';
        }
        if ( 'js' === $kind || 'script' === $role ) {
            return 'behavior';
        }

        return '';
    }

    private function looksBinary(string $content): bool
    {
        return str_contains($content, "\0");
    }

    private function normalizeContent(mixed $content): string
    {
        if ( is_string($content) ) {
            if ( ! str_contains($content, "\r") ) {
                return $content;
            }
            return preg_replace('/\r\n?/', "\n", $content) ?? $content;
        }
        if ( is_scalar($content) ) {
            return (string) $content;
        }

        return '';
    }

    /**
     * The first free `<base>-<n><ext>` name when `$path` is already taken.
     * `$seen` is keyed by path; with `$foldCase` both the lookup and the
     * probes use lowercase keys, so a name is taken when any spelling of it
     * is, as on a case-insensitive filesystem.
     *
     * @param array<string, mixed> $seen
     */
    public static function dedupePath(string $path, array $seen, bool $foldCase = false): string
    {
        $key = static fn(string $candidate): string => $foldCase ? strtolower($candidate) : $candidate;
        if ( ! isset($seen[$key($path)]) ) {
            return $path;
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $base = '' === $extension ? $path : substr($path, 0, -1 - strlen($extension));
        $suffix = '' === $extension ? '' : '.' . $extension;
        $index = 2;
        while ( isset($seen[$key($base . '-' . $index . $suffix)]) ) {
            ++$index;
        }

        return $base . '-' . $index . $suffix;
    }

    /**
     * The canonical source hash: file paths, kinds, MIME types and content (or
     * payload digests), plus the runtime declarations.
     *
     * @param array<int, array<string, mixed>> $files
     */
    public static function sourceHash(array $files, array $runtimeDeclarations): string
    {
        // Source identity is independent of transport and preparation order.
        usort($files, static fn(array $left, array $right): int => strcmp((string) $left['path'], (string) $right['path']));
        $context = hash_init('sha256');
        foreach ( $files as $file ) {
            // A page sidecar can still be behind its reference: name it by its digest either way.
            if ( EmbeddedDocument::isSourcePath($file['path']) ) $content = (string) $file['raw_sha256'];
            elseif ( isset($file[BoxTree::SIDECAR_SOURCE_FIELD]) ) $content = (string) ($file['payload_reference']['sha256'] ?? hash('sha256', (string) ($file['content'] ?? '')));
            else $content = isset($file['content_base64']) ? (string) $file['content_base64'] : (isset($file['payload_reference']) ? (string) $file['payload_reference']['sha256'] : (string) ($file['content'] ?? ''));
            hash_update($context, $file['path'] . "\0" . $file['kind'] . "\0" . ($file['mime_type'] ?? '') . "\0");
            hash_update($context, $content);
            hash_update($context, "\0");
        }
        hash_update($context, "\n" . RuntimeDeclarations::canonicalJson($runtimeDeclarations));
        return hash_final($context);
    }

    /** @return array<string,string>|null */
    private function htmlTemplateSurfaceDeclaration(string $html): ?array
    {
        if ( ! preg_match('/<main\b([^>]*)>/i', $html, $match) ) {
            return null;
        }
        $role = HtmlTagScanner::attribute((string) $match[1], 'data-template-type');
        $slug = HtmlTagScanner::attribute((string) $match[1], 'data-template-slug');
        if ( '' === $role || '' === $slug || ! $this->isTemplateSurfaceRole($role) ) {
            return null;
        }
        return array('schema' => 'blocks-engine/template-surface/v1', 'role' => $role, 'slug' => $slug, 'declaration_provenance' => array('schema' => 'blocks-engine/template-surface-provenance/v1', 'kind' => 'html_attributes'));
    }

    private function isTemplateSurfaceRole(string $role): bool
    {
        return in_array(strtolower($role), array('404', 'archive', 'attachment', 'author', 'category', 'date', 'home', 'search', 'single', 'tag', 'taxonomy'), true);
    }

    /** @param array<string,mixed> $surface @return array<string,mixed> */
    private function canonicalTemplateSurfaceDeclaration(array $surface, string $sourcePath): array
    {
        $role = is_string($surface['role'] ?? null) ? strtolower(trim($surface['role'])) : '';
        $slug = is_string($surface['slug'] ?? null) ? strtolower(trim($surface['slug'])) : '';
        $surface['logical_surface_id'] ??= $role . ':' . $slug;
        $surface['responsive_variant_id'] ??= $sourcePath;
        $provenance = ArrayField::array($surface, 'declaration_provenance');
        $provenance['schema'] ??= 'blocks-engine/template-surface-provenance/v1';
        $provenance['kind'] ??= 'artifact_metadata';
        $provenance['source_path'] ??= $sourcePath;
        $surface['declaration_provenance'] = $provenance;
        unset($surface['provenance']);
        return $surface;
    }

}
