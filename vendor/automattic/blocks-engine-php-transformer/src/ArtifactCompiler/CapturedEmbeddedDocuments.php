<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\EmbeddedDocument;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/** Validates the frame references without opening their opaque payloads. */
final class CapturedEmbeddedDocuments
{
    /** @param array<int,array<string,mixed>> $files @return list<array<string,mixed>> */
    public static function diagnostics(array $files): array
    {
        $documents = array_fill_keys(array_column($files, 'path'), true);
        $diagnostics = array();
        foreach ($files as $file) {
            if ('html' !== $file['kind'] || false === stripos($file['content'], CaptureEvidence::EMBEDDED_DOCUMENT)) continue;
            foreach (HtmlTagScanner::scan($file['content'], 'iframe') as $tag) {
                $attributes = HtmlTagScanner::attributes($tag['tag']);
                if (!isset($attributes[CaptureEvidence::EMBEDDED_DOCUMENT])) continue;
                $src = $attributes['src'] ?? '';
                $path = EmbeddedDocument::sourcePath($src);
                if (null !== $path && isset($documents[$path]) && !isset($attributes['srcdoc'])) continue;
                $invalid = null === $path || isset($attributes['srcdoc']);
                $diagnostics[] = ArtifactDiagnostics::make(
                    $invalid ? 'embedded_document_invalid_source' : 'embedded_document_missing_file',
                    'warning',
                    $invalid ? 'A marked iframe must name a canonical embedded document and must not have srcdoc.' : 'A marked iframe has no usable embedded document file.',
                    array('path' => $file['path'], 'src' => substr($src, 0, 256))
                );
            }
        }
        return $diagnostics;
    }
}
