<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

/**
 * Selection and normalization of captured artifact inputs.
 *
 * @internal
 */
final class ArtifactInput
{
    /** @param array<string,mixed> $artifact @return array<string,mixed> */
    public static function composeInputArtifact(array $artifact): array
    {
        unset($artifact['_captured_source_css_bytes']);
        if (!isset($artifact['document_variants'])) return $artifact;
        // Responsive composition adds scoped and control CSS. Capture the
        // original documents before that first compilation step, too.
        $normalized = (new ArtifactNormalizer())->normalize($artifact);
        $bytes = self::sourceCssBytes($normalized['files']);
        $artifact = (new ResponsiveDocumentVariants())->compose($artifact);
        $artifact['_captured_source_css_bytes'] = $bytes;
        return $artifact;
    }

    /**
     * Count captured author CSS before any compiler projections. Normalization
     * also extracts inline styles into synthetic CSS files; read their original
     * HTML instead so whitespace is preserved and body-style projections do not
     * enter the source total. One hash set deduplicates all captured CSS content.
     *
     * @param array<int,array<string,mixed>> $files
     */
    public static function sourceCssBytes(array $files): int
    {
        $bytes = array();
        foreach ($files as $file) {
            $content = (string) ($file['content'] ?? '');
            if ('css' === ($file['kind'] ?? null) && 'inline-style' !== ($file['source'] ?? null)) {
                $bytes[hash('sha256', $content)] = strlen($content);
            } elseif ('html' === ($file['kind'] ?? null)) {
                foreach (StyleTagScanner::scan($content) as $style) {
                    $css = $style['content'];
                    $bytes[hash('sha256', $css)] = strlen($css);
                }
            }
        }
        return array_sum($bytes);
    }

    /**
     * @param array<int,array<string,mixed>> $files
     * @return array<int,array<string,mixed>>
     */
    public static function sortedByPath(array $files): array
    {
        usort($files, static fn(array $left, array $right): int => strcmp((string) ($left['path'] ?? ''), (string) ($right['path'] ?? '')));
        return $files;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<int, string> $entrypoints
     * @return array<string, mixed>|null
     */
    public static function entryFile(array $files, array $entrypoints): ?array
    {
        foreach ( $entrypoints as $entrypoint ) {
            foreach ( $files as $file ) {
                if ( $entrypoint === $file['path'] && self::isEntryFile($file) ) {
                    return $file;
                }
            }
        }
        foreach ( array('index.html', 'index.htm', 'static-site/index.html', 'public/index.html') as $preferred ) {
            foreach ( $files as $file ) {
                if ( $preferred === strtolower((string) $file['path']) && self::isEntryFile($file) ) {
                    return $file;
                }
            }
        }
        foreach ( $files as $file ) {
            if ( self::isEntryFile($file) ) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $file
     */
    private static function isEntryFile(array $file): bool
    {
        if ( ! empty($file['binary']) ) {
            return false;
        }

        return 'html' === ($file['kind'] ?? '') || 'blocks' === ($file['kind'] ?? '') || self::isBlockMarkup((string) ($file['content'] ?? ''));
    }

    /**
     * Serialized block markup starts with a block comment. An HTML document
     * can carry block comments in its text (block-editor content pasted into
     * a page builder widget); it is still HTML and must be converted.
     */
    public static function isBlockMarkup(string $content): bool
    {
        return str_starts_with(ltrim($content), '<!-- wp:');
    }
}
