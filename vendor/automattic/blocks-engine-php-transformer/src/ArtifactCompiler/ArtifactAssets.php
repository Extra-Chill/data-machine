<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\EmbeddedDocument;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FillRenditionViewBox;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CaptureReplayScripts;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\ReferenceAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedGlyphColor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\MonochromeGlyphColor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgSanitizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ImageUrlResolver;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\DeterministicRowDeduplicator;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

/**
 * Source asset metadata and assembly of the published asset inventory.
 *
 * @internal
 */
final class ArtifactAssets
{
    public string $generatedAssetRoot = '';

    /**
     * Raw-byte SHA-256 results retained across page indexing for this instance.
     *
     * @var array<string, array{color:string, undecodable:bool}>
     */
    private array $glyphColorByHash = array();

    /** Counts actual image inspections, not memo lookups. */
    private int $glyphColorInspectionCount = 0;

    /** Rasters larger than this keep their reference instead of embedding in an SVG image. */
    private const SVG_RASTER_EMBED_MAX_BYTES = 524288;

    /** @var array<string, array{width: int, height: int}|null> */
    private array $imageDimensionsByHash = array();

    private const IMAGE_DIMENSIONS_MAX_BYTES = 8 * 1024 * 1024;

    /** An icon's drawing travels in the stylesheet; a larger file is an illustration. */
    private const GLYPH_ARTWORK_MAX_BYTES = 16384;

    public ?PayloadReader $glyphPayloadReader = null;

    public function __construct(
        public readonly ArtifactFileIndex $fileIndex,
        private readonly RuntimeScriptEvidenceAnalyzer $runtimeScriptEvidenceAnalyzer,
        private readonly ArtifactStylesheets $stylesheets
    ) {}

    /** Page workers share the memo across batches, but keep distinct payload readers. */
    public function shareGlyphMemo(self $owner): void
    {
        $this->glyphColorByHash = &$owner->glyphColorByHash;
        $this->glyphColorInspectionCount = &$owner->glyphColorInspectionCount;
    }

    /** @param array<string, array{color:string, undecodable:bool}> $colors */
    public function seedGlyphMemo(array $colors): void
    {
        $this->glyphColorByHash = array_replace($this->glyphColorByHash, $colors);
    }

    /**
     * The manifest in load order. Runtime loads it in array order, so placement
     * metadata keeps engine support on its intended side of the authored
     * stylesheets; WordPress compatibility assets load last.
     *
     * @return list<array<string,mixed>>
     */
    public static function orderedAssets(array $generatedAssets, array $manifestAssets, array $wordpressCompatAssets): array
    {
        $beforeAuthorAssets = array_values(array_filter($generatedAssets, static fn (array $asset): bool => 'before-author' === ($asset['stylesheet_placement'] ?? '')));
        $afterAuthorAssets = array_values(array_filter($generatedAssets, static fn (array $asset): bool => 'after-author' === ($asset['stylesheet_placement'] ?? '')));
        $otherGeneratedAssets = array_values(array_filter($generatedAssets, static fn (array $asset): bool => ! in_array($asset, $beforeAuthorAssets, true) && ! in_array($asset, $afterAuthorAssets, true)));
        $assets = array_merge($beforeAuthorAssets, $manifestAssets, $otherGeneratedAssets, $afterAuthorAssets);
        $assets = array_merge($assets, $wordpressCompatAssets);
        return $assets;
    }

    /**
     * @param array<int,array<string,mixed>> $entryAssets
     * @param array{scope:string,id:string} $entryOwnership
     * @param array<string,array<string,mixed>> $compiledHtmlDocuments
     * @param array<int,array<string,mixed>> $files
     * @param array<int,array<string,mixed>> $sharedShellAssets
     * @return array<int,array<string,mixed>>
     */
    public function generatedAssetsForDocuments(array $entryAssets, array $entryOwnership, array $compiledHtmlDocuments, array $files, array $sharedShellAssets = array()): array
    {
        $assets = array();
        $assetIndexes = array();
        $append = static function (array $documentAssets, array $ownership) use (&$assets, &$assetIndexes): void {
            foreach ( $documentAssets as $asset ) {
                if ( ! is_array($asset) ) {
                    continue;
                }
                if ( 'css' === ($asset['kind'] ?? null) ) {
                    $asset['compilation'] ??= $ownership;
                }
                $payload = is_string($asset['visual_payload'] ?? null) ? $asset['visual_payload'] : (is_string($asset['content_base64'] ?? null) ? $asset['content_base64'] : (string) ($asset['content'] ?? ''));
                $identity = hash('sha256', (string) ($asset['path'] ?? '') . "\0" . $payload);
                if ( ! isset($assetIndexes[$identity]) ) {
                    $assetIndexes[$identity] = count($assets);
                    $assets[] = $asset;
                    continue;
                }
                $index = $assetIndexes[$identity];
                if (is_string($asset['visual_payload'] ?? null)) {
                    $assets[$index]['content'] = $asset['visual_payload'];
                    $assets[$index]['bytes'] = strlen($asset['visual_payload']);
                    $assets[$index]['hash'] = hash('sha256', $asset['visual_payload']);
                    $assets[$index]['source_hash'] = $assets[$index]['hash'];
                    $assets[$index]['visual_payload'] = $asset['visual_payload'];
                }
                $occurrences = is_array($assets[$index]['component_occurrences'] ?? null) ? $assets[$index]['component_occurrences'] : array();
                foreach (ArrayField::array($asset, 'component_occurrences') as $occurrence) {
                    if (count($occurrences) < 8 && !in_array($occurrence, $occurrences, true)) $occurrences[] = $occurrence;
                }
                if (array() !== $occurrences) $assets[$index]['component_occurrences'] = $occurrences;
                $counts = is_array($assets[$index]['component_occurrence_counts'] ?? null) ? $assets[$index]['component_occurrence_counts'] : array();
                foreach (ArrayField::array($asset, 'component_occurrence_counts') as $fingerprint => $count) if (is_string($fingerprint) && is_int($count)) $counts[$fingerprint] = (int) ($counts[$fingerprint] ?? 0) + $count;
                if (array() !== $counts) $assets[$index]['component_occurrence_counts'] = $counts;
                $assets[$index]['component_occurrences_omitted'] = max(0, array_sum($counts) - count($occurrences));
                if ( 'css' !== ($asset['kind'] ?? null) ) {
                    continue;
                }
                $existingOwnership = $assets[$index]['compilation'] ?? null;
                $assetOwnership = $asset['compilation'] ?? null;
                if ( $existingOwnership !== $assetOwnership ) {
                    // Sharing bytes does not make document-owned rules site-wide.
                    // Retain every consumer; only an actually shared compilation
                    // may erase that bounded set of document owners.
                    $sources = static fn(array $owner): array => 'page' === ($owner['scope'] ?? null) ? array($owner['id']) : ($owner['source_paths'] ?? array());
                    $existingSources = $sources($existingOwnership ?? array());
                    $assetSources = $sources($assetOwnership ?? array());
                    $assets[$index]['compilation'] = array('scope' => 'shared');
                    if (array() !== $existingSources && array() !== $assetSources) {
                        $assets[$index]['compilation']['source_paths'] = array_values(array_unique(array_merge($existingSources, $assetSources)));
                    }
                }
            }
        };

        // A shared shell is compiled under only the ancestor context its
        // members share, so its support states the route-free baseline of the
        // chrome. Each route's own compilation resolves the same chrome under
        // that route's full context (a route class on <body> can select other
        // values) and publishes the same selectors. The baseline therefore
        // loads first and every route's support refines it; loaded after,
        // it would override route-specific values with equal specificity.
        // Identical support bytes may also belong to the evidence page; the
        // page then merges into the shell's row and both keep their owners.
        $append($sharedShellAssets, array('scope' => 'shared'));
        $append($entryAssets, $entryOwnership);
        $filesByPath = array_column($files, null, 'path');
        foreach ( $compiledHtmlDocuments as $sourcePath => $compiledHtmlDocument ) {
            $file = $filesByPath[$sourcePath] ?? array('path' => $sourcePath, 'kind' => 'html');
            $append(
                ArrayField::array($compiledHtmlDocument, 'assets'),
                FileOwnership::of($file)
            );
        }

        return $assets;
    }

    /** @param array<int, array<string, mixed>> $assets @return array<int, array<string, mixed>> */
    public function deduplicateVisualAssets(array $assets): array
    {
        $deduplicated = array();
        $indexes = array();
        foreach ($assets as $asset) {
            $payload = is_string($asset['visual_payload'] ?? null) ? $asset['visual_payload'] : null;
            $canonicalPayload = $payload ?? (string) ($asset['content'] ?? '');
            if ('inline-svg' === ($asset['source'] ?? null)) {
                // The content-addressed filename is already the visual payload
                // identity. Some later projections retain only the public asset
                // fields, so use that stable path at this final boundary too.
                $payload = '';
            }
            if (null === $payload) {
                $deduplicated[] = $asset;
                continue;
            }
            $identity = hash('sha256', (string) ($asset['path'] ?? '') . "\0" . $payload);
            if (!isset($indexes[$identity])) {
                $indexes[$identity] = count($deduplicated);
                $deduplicated[] = $asset;
                continue;
            }
            $index = $indexes[$identity];
            $deduplicated[$index]['content'] = $canonicalPayload;
            $deduplicated[$index]['bytes'] = strlen($canonicalPayload);
            $deduplicated[$index]['hash'] = hash('sha256', $canonicalPayload);
            $deduplicated[$index]['source_hash'] = $deduplicated[$index]['hash'];
            $rows = is_array($deduplicated[$index]['component_occurrences'] ?? null) ? $deduplicated[$index]['component_occurrences'] : array();
            $incomingRows = ArrayField::array($asset, 'component_occurrences');
            $alreadyIncluded = array() !== $incomingRows;
            foreach ($incomingRows as $row) {
                if (!in_array($row, $rows, true)) $alreadyIncluded = false;
                if (count($rows) < 8 && !in_array($row, $rows, true)) $rows[] = $row;
            }
            $deduplicated[$index]['component_occurrences'] = $rows;
            if (!$alreadyIncluded) foreach (ArrayField::array($asset, 'component_occurrence_counts') as $fingerprint => $count) if (is_string($fingerprint) && is_int($count)) $deduplicated[$index]['component_occurrence_counts'][$fingerprint] = (int) ($deduplicated[$index]['component_occurrence_counts'][$fingerprint] ?? 0) + $count;
            $deduplicated[$index]['component_occurrences_omitted'] = max(0, array_sum(is_array($deduplicated[$index]['component_occurrence_counts'] ?? null) ? $deduplicated[$index]['component_occurrence_counts'] : array()) - count($rows));
        }
        return $deduplicated;
    }

    /**
     * Coalesce only adjacent stylesheet assets with the same runtime contract.
     * Keeping the run contiguous preserves the existing cascade order while
     * bounding bootstrap records for fragmented inline author styles.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<int,array<string,mixed>>
     */
    public function coalesceStylesheetAssets(array $assets): array
    {
        $coalesced = array();
        $run = array();
        $runKey = '';
        $flush = static function () use (&$coalesced, &$run, &$runKey): void {
            if ( array() === $run ) {
                return;
            }
            if ( 1 === count($run) ) {
                $coalesced[] = $run[0];
                $run = array();
                $runKey = '';
                return;
            }
            $content = implode("\n", array_map(static fn (array $asset): string => rtrim((string) $asset['content']) . "\n", $run));
            $hash = hash('sha256', $content);
            $pathHash = hash('sha256', $runKey . "\0" . $content);
            $bundle = $run[0];
            $bundle['source'] = 'stylesheet-bundle';
            $bundle['path'] = 'assets/css/stylesheet-bundle-' . substr($pathHash, 0, 16) . '.css';
            $bundle['target_path'] = $bundle['path'];
            $bundle['content'] = $content;
            $bundle['bytes'] = strlen($content);
            $bundle['hash'] = $hash;
            $bundle['source_hash'] = $hash;
            $bundle['source_paths'] = array_values(array_map(static fn (array $asset): string => (string) ($asset['path'] ?? ''), $run));
            $bundle['source_hashes'] = array_values(array_map(static fn (array $asset): string => (string) ($asset['hash'] ?? ''), $run));
            $coalesced[] = $bundle;
            $run = array();
            $runKey = '';
        };
        foreach ( $assets as $asset ) {
            if ( ! $this->isCoalescibleStylesheetAsset($asset) ) {
                $flush();
                $coalesced[] = $asset;
                continue;
            }
            $key = $this->stylesheetBundleKey($asset);
            if ( array() !== $run && $key !== $runKey ) {
                $flush();
            }
            $run[] = $asset;
            $runKey = $key;
        }
        $flush();
        return $coalesced;
    }

    /** @param array<string,mixed> $asset */
    private function isCoalescibleStylesheetAsset(array $asset): bool
    {
        return 'css' === ($asset['kind'] ?? null)
            && 'stylesheet' === ($asset['role'] ?? null)
            && 'inline-style' === ($asset['source'] ?? null)
            && !isset($asset['inline_references'])
            && is_string($asset['content'] ?? null)
            && '' !== (string) $asset['content'];
    }

    /** @param array<string,mixed> $asset */
    private function stylesheetBundleKey(array $asset): string
    {
        return json_encode(array(
            'compilation' => $asset['compilation'] ?? array('scope' => 'shared'),
            'source' => $asset['source'] ?? '',
            'target' => $asset['stylesheet_target'] ?? 'both',
            'placement' => $asset['stylesheet_placement'] ?? '',
            'media' => $asset['media'] ?? '',
            // A linked stylesheet between two <style> elements splits the run.
            'link_position' => $asset['stylesheet_link_position'] ?? null,
        ), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Drop impossible engine replay/capture rules before bundling and plan enqueue projection. */
    public function pruneAbsentSupportSubjects(array $assets, array $files, string $markup): array
    {
        $captureHashes = array();
        foreach ($files as $file) {
            if ('html' !== ($file['kind'] ?? '') || !is_string($file['content'] ?? null)) continue;
            // Document root attributes survive on the served WordPress shell,
            // outside serialized post and template-part markup.
            foreach (array('html', 'body') as $tag) {
                if (preg_match('/<' . $tag . '\\b[^>]*>/i', $file['content'], $root)) $markup .= preg_replace('/^<' . $tag . '\\b/i', '<div', $root[0]) . '</div>';
            }
            foreach (StyleTagScanner::scan($file['content']) as $style) {
                if (StyleTagScanner::isCaptureOnly($style['attributes'])) $captureHashes[hash('sha256', trim($style['content']))] = true;
            }
        }
        $subjects = new SupportCssSubjects($markup);
        $result = array();
        foreach ($assets as $asset) {
            if ('css' === ($asset['kind'] ?? '') && is_string($asset['content'] ?? null)
                && (in_array($asset['source'] ?? '', array('wordpress-compat'), true)
                    || isset($captureHashes[$asset['source_hash'] ?? '']) || isset($captureHashes[hash('sha256', trim($asset['content']))]))) {
                $content = $subjects->stylesheet($asset['content']);
                if ('' === trim($content)) continue;
                if ($content !== $asset['content']) {
                    $hash = hash('sha256', $content);
                    $asset['content'] = $content;
                    $asset['bytes'] = strlen($content);
                    $asset['hash'] = $hash;
                    $asset['path'] = $asset['target_path'] = 'assets/css/' . ($asset['source'] ?? 'support') . '-' . substr(hash('sha256', json_encode($asset['compilation'] ?? array()) . "\0" . $content), 0, 16) . '.css';
                }
            }
            $result[] = $asset;
        }
        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<string, mixed>|null
     */
    public function findInlineScriptAsset(string $entryPath, int $scriptIndex, array $files): ?array
    {
        $files = ArtifactNormalizer::inlineOccurrences($files);
        $selector = 'script:nth-of-type(' . $scriptIndex . ')';
        foreach ( $files as $file ) {
            if ( 'inline-script' !== ($file['source'] ?? '') || $entryPath !== ($file['source_path'] ?? '') || $selector !== ($file['selector'] ?? '') || ! ArtifactFileIndex::isMaterializedScriptAsset($file) ) {
                continue;
            }

            return $file;
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array{internal_links: array<int, array<string, mixed>>, asset_references: array<int, array<string, mixed>>, image_references: array<int, array<string, mixed>>}
     */
    public function referenceReports(array $files, string $entryPath): array
    {
        return ( new ReferenceAnalyzer() )->referenceReports(
            $files,
            fn (array $file): bool => ArtifactFileIndex::isLinkableDocument($file),
            fn (array $asset): bool => $this->isSafeImageAsset($asset),
            '.' === dirname($entryPath) ? '' : dirname($entryPath)
        );
    }

    /**
     * @param array<string, mixed> $file
     * @return array{color:string, undecodable:bool}
     */
    public function glyphColorForFile(array $file): array
    {
        // Normalized binary files already carry the raw-byte digest, including
        // payload references. Look it up before reading or decoding any bytes.
        $hash = (string) ($file['raw_sha256'] ?? $file['payload_reference']['sha256'] ?? '');
        if ( '' !== $hash && isset($this->glyphColorByHash[$hash]) ) {
            return $this->glyphColorByHash[$hash];
        }

        $bytes = $this->embeddedFileBytes($file);
        if ( '' === $bytes ) {
            return array('color' => '', 'undecodable' => false);
        }
        if ( '' === $hash ) {
            $hash = hash('sha256', $bytes);
        }
        if ( ! isset($this->glyphColorByHash[$hash]) ) {
            ++$this->glyphColorInspectionCount;
            $this->glyphColorByHash[$hash] = MonochromeGlyphColor::inspect($bytes);
        }

        return $this->glyphColorByHash[$hash];
    }

    /** @param array<string, mixed> $file */
    private function embeddedFileBytes(array $file, int $referenceLimit = 65536): string
    {
        if ( is_string($file['content_base64'] ?? null) && '' !== $file['content_base64'] ) {
            $decoded = base64_decode($file['content_base64'], true);
            if ( is_string($decoded) && '' !== $decoded ) {
                return $decoded;
            }
        }

        $content = ArrayField::string($file, 'content');
        if ( '' !== $content ) {
            return $content;
        }

        $reference = $file['payload_reference'] ?? null;
        if ( ! is_array($reference) || null === $this->glyphPayloadReader ) {
            return '';
        }
        $declaredBytes = (int) ($reference['bytes'] ?? 0);
        if ( $declaredBytes < 1 || $declaredBytes > $referenceLimit ) {
            return '';
        }

        try {
            $payload = $this->glyphPayloadReader->read($reference);
        } catch ( \Throwable ) {
            return '';
        }
        if ( strlen($payload) !== $declaredBytes ) {
            return '';
        }
        $sha = (string) ($reference['sha256'] ?? '');
        if ( '' !== $sha && ! hash_equals($sha, hash('sha256', $payload)) ) {
            return '';
        }

        return $payload;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<string, array<string, mixed>>
     */
    public function assetMetadataForSource(string $sourcePath, array $files, string $html): array
    {
        $metadata = array();
        if (false !== stripos($html, CaptureEvidence::EMBEDDED_DOCUMENT)) {
            foreach ($files as $file) {
                if (EmbeddedDocument::ROLE === $file['role'] && str_starts_with($file['path'], EmbeddedDocument::SOURCE_DIRECTORY)) {
                    $metadata['/' . substr($file['path'], strlen('website/'))] = array('path' => $file['path'], 'role' => EmbeddedDocument::ROLE);
                }
            }
        }
        [$capturedGlyphPaths, $annotatedGlyphPaths] = $this->glyphCapturePaths($html, $sourcePath, $files);
        $candidates = $this->fileIndex->isIndexed() ? $this->fileIndex->imageFiles() : $files;
        $boxFillOriginals = $this->capturedBoxFillOriginals($files, $candidates);
        $svgRasterPaths = $this->svgImageRasterPaths($html, $sourcePath, $files);
        $glyphSources = array() !== $annotatedGlyphPaths ? $this->sharpestGlyphFiles($html, $sourcePath, $files) : array();
        $measuredPaths = $this->widthFamilyAssetPaths($html, $sourcePath, $files) + $this->fillRenditionAssetPaths($html, $sourcePath, $files);
        foreach ( $candidates as $file ) {
            if ( ArtifactFileIndex::isMaterializedHtmlDocument($file) ) {
                continue;
            }

            $path = (string) ($file['path'] ?? '');
            $mimeType = (string) ($file['mime_type'] ?? '');
            if ( ! str_starts_with($mimeType, 'image/') ) {
                continue;
            }
            if ( '' === $path ) {
                continue;
            }

            $asset = array(
                'url'       => $path,
                'path'      => $path,
                'mime_type' => $mimeType,
            );
            // Capture already recorded the rendered colour on every reference.
            $glyph = ($capturedGlyphPaths[$path] ?? false) ? array('color' => '', 'undecodable' => false) : $this->glyphColorForFile($file);
            if ( '' !== $glyph['color'] ) {
                $asset['glyph_color'] = $glyph['color'];
            }
            if ( $glyph['undecodable'] ) {
                $asset['glyph_color_undecodable'] = true;
            }
            if ( isset($boxFillOriginals[$path]) ) {
                $asset['box_fill_original'] = $boxFillOriginals[$path];
            }
            if ( isset($svgRasterPaths[$path]) ) {
                $dataUri = $this->rasterDataUri($file, $mimeType, self::SVG_RASTER_EMBED_MAX_BYTES);
                if ( '' !== $dataUri ) {
                    $asset[ImageUrlResolver::SVG_RASTER_DATA_URI] = $dataUri;
                }
            }

            // One annotated reference is enough to identify the file's alpha
            // as glyph artwork, even when other references still need decoding
            // for their colour (for example, in another responsive snapshot).
            if ( 'image/svg+xml' !== $mimeType && ( isset($annotatedGlyphPaths[$path]) || '' !== $glyph['color'] ) ) {
                $sharpest = $glyphSources[$path]['file'] ?? $file;
                $asset['glyph_image'] = $this->rasterDataUri($sharpest, (string) ($sharpest['mime_type'] ?? $mimeType), self::GLYPH_ARTWORK_MAX_BYTES)
                    ?: $this->rasterDataUri($file, $mimeType, self::GLYPH_ARTWORK_MAX_BYTES);
                // An ordinary screen shows the plain file. The sharper one
                // scaled down draws other edges.
                $plain = isset($glyphSources[$path]) ? $this->rasterDataUri($file, $mimeType, self::GLYPH_ARTWORK_MAX_BYTES) : '';
                if ( ! in_array($plain, array( '', $asset['glyph_image'] ), true) ) {
                    $asset['glyph_image_set'] = 'image-set(url("' . $plain . '") 1x,url("' . $asset['glyph_image'] . '") ' . $glyphSources[$path]['density'] . 'x)';
                }
            }

            if ( isset($measuredPaths[$path]) || ( 'image/svg+xml' === $mimeType && isset($capturedGlyphPaths[$path]) ) ) {
                $dimensions = $this->imageDimensions($file);
                if ( null !== $dimensions ) {
                    $asset['image_dimensions'] = $dimensions;
                }
                if ( 'image/svg+xml' === $mimeType ) {
                    $asset['glyph_svg'] = $this->embeddedFileBytes($file, self::GLYPH_ARTWORK_MAX_BYTES);
                }
            }

            foreach ( $this->assetLookupKeysForSource($path, $sourcePath) as $key ) {
                $metadata[$key] = $asset;
            }
        }

        return $metadata;
    }

    /**
     * Width-descriptor images need intrinsic size evidence for choosing an
     * attachment (as captured SVG icons do for choosing an icon size). Index
     * their references, not every raster in the site.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, true>
     */
    private function widthFamilyAssetPaths(string $html, string $sourcePath, array $files): array
    {
        if ( false === stripos($html, 'srcset') ) return array();
        $paths = array();
        foreach ( HtmlTagScanner::scan($html, 'img') as $image ) {
            $attributes = HtmlTagScanner::attributes($image['tag']);
            $candidates = SrcsetParser::parse($attributes['srcset'] ?? '');
            if ( array() === $candidates ) continue;
            foreach ( $candidates as $candidate ) {
                if ( 1 !== preg_match('/^[1-9]\d*w$/i', $candidate['descriptor']) ) continue 2;
            }
            foreach ( array_merge(array($attributes['src'] ?? ''), array_column($candidates, 'url')) as $url ) {
                $asset = $this->fileIndex->findAssetByHtmlReference($url, $sourcePath, $files);
                if ( is_string($asset['path'] ?? null) ) $paths[$asset['path']] = true;
            }
        }
        return $paths;
    }

    /**
     * Images whose host declares a centered fill of an original need intrinsic
     * size evidence: only the file tells a crop of it from the whole photo.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, true>
     */
    private function fillRenditionAssetPaths(string $html, string $sourcePath, array $files): array
    {
        if ( false === stripos($html, 'data-image-info') ) return array();
        $paths = array();
        $inHost = false;
        foreach ( HtmlTagScanner::scan($html, '*') as $element ) {
            if ( $inHost && 1 === preg_match('/^<source\b/i', $element['tag']) ) {
                // A device that loads a crop of its own is framed by that file.
                foreach ( SrcsetParser::urls(HtmlTagScanner::attribute($element['tag'], 'srcset')) as $file ) {
                    $asset = $this->fileIndex->findAssetByHtmlReference($file, $sourcePath, $files);
                    if ( is_string($asset['path'] ?? null) ) $paths[$asset['path']] = true;
                }
            }
            if ( 1 === preg_match('/^<(?:picture|source)\b/i', $element['tag']) ) continue;
            if ( $inHost && 1 === preg_match('/^<img\b/i', $element['tag']) ) {
                $asset = $this->fileIndex->findAssetByHtmlReference(HtmlTagScanner::attribute($element['tag'], 'src'), $sourcePath, $files);
                if ( is_string($asset['path'] ?? null) ) $paths[$asset['path']] = true;
            }
            $inHost = false !== stripos($element['tag'], 'data-image-info')
                && null !== FillRenditionViewBox::centeredFillOriginal(HtmlTagScanner::attribute($element['tag'], 'data-image-info'));
        }
        return $paths;
    }

    /**
     * Files the page's images show at their own pixel width: the width each
     * `<img>` states is the width of its file. Images under 100px are icons,
     * whose files are not opened here.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, array{width: int, height: int}> Artifact path => file size.
     */
    public function intrinsicWidthImages(string $html, string $sourcePath, array $files): array
    {
        $sizes = array();
        foreach ( HtmlTagScanner::scan($html, 'img') as $image ) {
            $attributes = HtmlTagScanner::attributes($image['tag']);
            $width = trim($attributes['width'] ?? '');
            if ( 1 !== preg_match('/^[1-9]\d{2,5}$/D', $width) ) continue;
            $file = $this->fileIndex->findAssetByHtmlReference($attributes['src'] ?? '', $sourcePath, $files);
            if ( ! is_string($file['path'] ?? null) || isset($sizes[$file['path']]) ) continue;
            $size = $this->imageDimensions($file);
            if ( (int) $width === ($size['width'] ?? null) ) $sizes[$file['path']] = $size;
        }
        return $sizes;
    }

    /**
     * @param array<string, mixed> $file
     * @return array{width: int, height: int}|null
     */
    private function imageDimensions(array $file): ?array
    {
        $hash = (string) ($file['raw_sha256'] ?? $file['payload_reference']['sha256'] ?? '');
        if ( '' !== $hash && array_key_exists($hash, $this->imageDimensionsByHash) ) {
            return $this->imageDimensionsByHash[$hash];
        }
        $bytes = $this->embeddedFileBytes($file, self::IMAGE_DIMENSIONS_MAX_BYTES);
        if ( '' === $bytes ) return null;
        $size = @getimagesizefromstring($bytes);
        $dimensions = false !== $size && $size[0] > 0 && $size[1] > 0
            ? array('width' => $size[0], 'height' => $size[1]) : self::svgRootDimensions($bytes);
        if ( '' !== $hash ) $this->imageDimensionsByHash[$hash] = $dimensions;
        return $dimensions;
    }

    /**
     * The pixel size an SVG file's root element gives it.
     *
     * @return array{width: int, height: int}|null
     */
    private static function svgRootDimensions(string $bytes): ?array
    {
        if ( 1 !== preg_match('/<svg\b[^>]*>/i', $bytes, $root) ) return null;
        $attributes = HtmlTagScanner::attributes($root[0]);
        $pixels = array_map(static fn (string $name): int => 1 === preg_match('/^\s*(\d+(?:\.\d+)?)(?:px)?\s*$/i', $attributes[$name] ?? '', $value) ? (int) round((float) $value[1]) : 0, array('width', 'height'));

        return 0 < min($pixels) ? array('width' => $pixels[0], 'height' => $pixels[1]) : null;
    }

    /**
     * Artifact paths of the rasters an SVG `<image>` or `<feImage>` on the page
     * paints. An SVG lowered to a standalone image document cannot fetch them,
     * so their bytes travel with the metadata to be embedded (#8023).
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, true>
     */
    private function svgImageRasterPaths(string $html, string $sourcePath, array $files): array
    {
        if ( 1 !== preg_match('/<(?:image|feImage)\b/i', $html) ) {
            return array();
        }

        $paths = array();
        foreach ( array( 'image', 'feImage' ) as $tagName ) {
            foreach ( HtmlTagScanner::scan($html, $tagName) as $image ) {
                $attributes = HtmlTagScanner::attributes($image['tag']);
                $asset = $this->fileIndex->findAssetByHtmlReference((string) ($attributes['href'] ?? $attributes['xlink:href'] ?? ''), $sourcePath, $files);
                $path = is_array($asset) ? (string) ($asset['path'] ?? '') : '';
                if ( '' !== $path ) {
                    $paths[$path] = true;
                }
            }
        }

        return $paths;
    }

    /**
     * A bounded base64 `data:` URI for a raster an SVG embeds, or ''.
     *
     * @param array<string, mixed> $file
     */
    private function rasterDataUri(array $file, string $mimeType, int $maxBytes): string
    {
        $type = strtolower(trim(explode(';', $mimeType, 2)[0]));
        if ( ! in_array($type, array( 'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif' ), true) ) {
            return '';
        }
        $bytes = $this->embeddedFileBytes($file);
        if ( '' === $bytes || strlen($bytes) > $maxBytes ) {
            return '';
        }

        return 'data:' . $type . ';base64,' . base64_encode($bytes);
    }

    /**
     * The highest-density `srcset` file of each captured glyph image, by the
     * path of its `src`: a mask has no `srcset` of its own to choose from.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, array<string, mixed>>
     */
    private function sharpestGlyphFiles(string $html, string $sourcePath, array $files): array
    {
        $sources = array();
        foreach ( HtmlTagScanner::scan($html, 'img') as $image ) {
            $attributes = HtmlTagScanner::attributes($image['tag']);
            if ( '' === CapturedGlyphColor::normalize($attributes[CaptureEvidence::GLYPH_COLOR] ?? '') ) {
                continue;
            }
            $density = 1.0;
            $sharpest = '';
            foreach ( SrcsetParser::parse($attributes['srcset'] ?? '') as $candidate ) {
                if ( 1 === preg_match('/^(\d+(?:\.\d+)?)x$/', trim((string) $candidate['descriptor']), $match) && (float) $match[1] > $density ) {
                    $density = (float) $match[1];
                    $sharpest = $candidate['url'];
                }
            }
            $asset = '' === $sharpest ? null : $this->fileIndex->findAssetByHtmlReference($attributes['src'] ?? '', $sourcePath, $files);
            $file = null === $asset ? null : $this->fileIndex->findAssetByHtmlReference($sharpest, $sourcePath, $files);
            if ( is_array($file) ) {
                $sources[(string) ($asset['path'] ?? '')] = array( 'file' => $file, 'density' => $density );
            }
        }

        return $sources;
    }

    /**
     * Whether every `<img>` reference to each image path carries a valid
     * captured glyph colour. Only those images can skip decoding for colour.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, bool>
     */
    public function capturedGlyphAssetPaths(string $html, string $sourcePath, array $files): array
    {
        return $this->glyphCapturePaths($html, $sourcePath, $files)[0];
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array{array<string, bool>,array<string, true>} By path: all references annotated, and at least one annotated.
     */
    private function glyphCapturePaths(string $html, string $sourcePath, array $files): array
    {
        if ( ! str_contains($html, CaptureEvidence::GLYPH_COLOR) ) {
            return array(array(), array());
        }

        $fullyAnnotated = array();
        $annotated = array();
        foreach ( HtmlTagScanner::scan($html, 'img') as $image ) {
            $attributes = HtmlTagScanner::attributes($image['tag']);
            $asset = $this->fileIndex->findAssetByHtmlReference($attributes['src'] ?? '', $sourcePath, $files);
            $path = is_array($asset) ? (string) ($asset['path'] ?? '') : '';
            if ( '' === $path ) {
                continue;
            }
            $hasColor = '' !== CapturedGlyphColor::normalize($attributes[CaptureEvidence::GLYPH_COLOR] ?? '');
            $fullyAnnotated[$path] = ($fullyAnnotated[$path] ?? true) && $hasColor;
            if ($hasColor) $annotated[$path] = true;
        }

        return array($fullyAnnotated, $annotated);
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    public function runtimeScriptMetadataForSource(string $html, string $sourcePath, array $files): array
    {
        $metadata = array();
        foreach ( HtmlTagScanner::scan($html, 'script') as $index => $script ) {
            if (CaptureReplayScripts::isReplayScript($script['tag'])) continue;
            $tag = $script['tag'];
            $src = HtmlTagScanner::attribute((string) $tag, 'src');
            if ( '' === $src ) {
                continue;
            }

            $asset = $this->fileIndex->findAssetByHtmlReference($src, $sourcePath, $files);
            if ( ! is_array($asset) || ! ArtifactFileIndex::isMaterializedScriptAsset($asset) ) {
                continue;
            }

            $metadata[] = array_filter(array(
                'path'               => (string) ($asset['path'] ?? ''),
                'selector'           => 'script:nth-of-type(' . ($index + 1) . ')',
                'attributes'         => array_filter(array(
                    'src'   => $src,
                    'type'  => HtmlTagScanner::attribute((string) $tag, 'type'),
                    'async' => HtmlTagScanner::attribute((string) $tag, 'async'),
                    'defer' => HtmlTagScanner::attribute((string) $tag, 'defer'),
                ), static fn (string $value): bool => '' !== $value),
                'script_role'        => 'runtime',
                'script_source_kind' => 'external',
            ), static fn (mixed $value): bool => '' !== $value && array() !== $value);
        }

        return DeterministicRowDeduplicator::dedupe($metadata);
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array{path: string, content: string}>
     */
    public function runtimeProjectionScriptAssetsForSource(string $html, string $sourcePath, array $files): array
    {
        $assets = array();
        $scriptIndex = 0;
        foreach ( HtmlTagScanner::scan($html, 'script') as $script ) {
            ++$scriptIndex;
            if (CaptureReplayScripts::isReplayScript($script['tag'])) continue;
            $src = HtmlTagScanner::attribute($script['tag'], 'src');
            $asset = '' === $src
                ? $this->findInlineScriptAsset($sourcePath, $scriptIndex, $files)
                : $this->fileIndex->findAssetByHtmlReference($src, $sourcePath, $files);
            if ( ! is_array($asset) || ! ArtifactFileIndex::isMaterializedScriptAsset($asset) || ! is_string($asset['path'] ?? null) || ! is_string($asset['content'] ?? null) ) {
                continue;
            }
            $assets[] = array('path' => $asset['path'], 'content' => $asset['content']);
        }

        return DeterministicRowDeduplicator::dedupe($assets);
    }

    /**
     * @return array<int, string>
     */
    /**
     * Captured box fill renditions whose original the capture also exported:
     * rendition artifact path => original artifact path. A capture localizes
     * media references, so the `<original>/v1/fill/w_W,h_H,al_c,...` source URL
     * survives only in the receipt's asset records.
     *
     * @param array<int, array<string, mixed>> $files
     * @param array<int, array<string, mixed>> $images
     * @return array<string, string>
     */
    private function capturedBoxFillOriginals(array $files, array $images): array
    {
        $assets = CaptureReceiptReport::read($files)['assets'] ?? null;
        if ( ! is_array($assets) ) {
            return array();
        }
        $imagePaths = array();
        foreach ( $images as $image ) {
            if ( is_string($image['path'] ?? null) && str_starts_with((string) ($image['mime_type'] ?? ''), 'image/') ) {
                $imagePaths[$image['path']] = true;
            }
        }
        $pathBySource = array();
        foreach ( $assets as $asset ) {
            if ( is_array($asset) && is_string($asset['path'] ?? null) && is_string($asset['source_url'] ?? null) && isset($imagePaths[$asset['path']]) ) {
                $pathBySource[$asset['source_url']] = $asset['path'];
            }
        }
        $originals = array();
        foreach ( $pathBySource as $source => $path ) {
            $original = $pathBySource[ImageUrlResolver::boxFillOriginal($source)] ?? null;
            if ( null !== $original && $original !== $path ) {
                $originals[$path] = $original;
            }
        }

        return $originals;
    }

    private function assetLookupKeysForSource(string $assetPath, string $sourcePath): array
    {
        $keys = array($assetPath, '/' . $assetPath);
        $relativePath = $this->relativePathFromSource($assetPath, $sourcePath);
        if ( '' !== $relativePath ) {
            $keys[] = $relativePath;
            if ( ! str_starts_with($relativePath, '../') ) {
                $keys[] = './' . $relativePath;
            }
        }
        $root = trim($this->generatedAssetRoot, '/');
        if ( '' !== $root && str_starts_with($assetPath, $root . '/') ) {
            $webRelative = substr($assetPath, strlen($root) + 1);
            if ( '' !== $webRelative ) {
                $keys[] = '/' . $webRelative;
            }
        }

        return array_values(array_unique(array_filter($keys, static fn (string $key): bool => '' !== $key)));
    }

    private function relativePathFromSource(string $assetPath, string $sourcePath): string
    {
        $sourceDir = '' === $sourcePath || ! str_contains($sourcePath, '/') ? '' : dirname($sourcePath);
        if ( '' === $sourceDir ) {
            return $assetPath;
        }

        $sourceParts = explode('/', $sourceDir);
        $assetParts = explode('/', $assetPath);
        while ( array() !== $sourceParts && array() !== $assetParts && $sourceParts[0] === $assetParts[0] ) {
            array_shift($sourceParts);
            array_shift($assetParts);
        }

        return implode('/', array_merge(array_fill(0, count($sourceParts), '..'), $assetParts));
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    public function assetManifest(array $files, string $entryPath, array $assetReferences = array(), string $entryHtml = ''): array
    {
        $assets = array();
        $unsupportedStylesheets = $this->unsupportedStylesheetPaths($entryHtml, $entryPath);
        $documentLinkMedia = LinkedStylesheets::documentLinkMedia($files);
        $portableTargets = $this->portableTargetPaths($files);
        foreach ( $files as $file ) {
            if ( \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isSidecarPath($file['path']) || $entryPath === $file['path'] || ArtifactNormalizer::CAPTURE_REPORT_ROLE === $file['role'] || ArtifactFileIndex::isMaterializedHtmlDocument($file) || isset($unsupportedStylesheets[$file['path'] ?? '']) ) {
                continue;
            }
            $asset = array(
                'source'           => $file['source'] ?? 'artifact',
                'path'             => $file['path'],
                'target_path'      => EmbeddedDocument::ROLE === $file['role'] && EmbeddedDocument::isSourcePath($file['path'])
                    ? EmbeddedDocument::assetPath($file['path']) : ($portableTargets[$file['path']] ?? $file['path']),
                'kind'             => $file['kind'],
                'bytes'            => $file['bytes'],
                'media_type'       => $file['mime_type'],
                'mime_type'        => $file['mime_type'],
                'role'             => $file['role'],
                'encoding'         => $file['encoding'],
                'content_encoding' => $file['encoding'],
                'binary'           => $file['binary'],
                'hash'             => $file['provenance']['hash'] ?? '',
                'source_hash'      => $file['provenance']['projected_from_hash'] ?? ($file['provenance']['hash'] ?? ''),
                'source_bytes'     => (int) ($file['provenance']['projected_from_bytes'] ?? $file['bytes']),
                'provenance'       => $file['provenance'],
            );
            if (isset($file['inline_references'])) $asset['inline_references'] = $file['inline_references'];
            $unsafeSvg = $this->isUnsafeSvgAsset($file);
            if ( ! $unsafeSvg && isset($file['content_base64']) && ('' !== $file['content_base64'] || EmbeddedDocument::ROLE === $file['role']) ) {
                $asset['content_base64'] = $file['content_base64'];
            }
            if ( is_string($file['raw_sha256'] ?? null) ) {
                $asset['raw_sha256'] = $file['raw_sha256'];
            }
            if ( ! $unsafeSvg && is_array($file['payload_reference'] ?? null) ) {
                $asset['payload_reference'] = $file['payload_reference'];
                $asset['raw_sha256'] = $file['raw_sha256'] ?? $file['payload_reference']['sha256'];
            }
            if ( is_string($file['transport_sha256'] ?? null) ) {
                $asset['transport_sha256'] = $file['transport_sha256'];
            }
            if ( empty($file['binary']) && ! $unsafeSvg ) {
                $asset['content'] = $file['content'];
            }
            if ( ! empty($file['intent']) ) {
                $asset['intent'] = $file['intent'];
            }
            foreach ( array('placement', 'type', 'source_path', 'selector') as $field ) {
                if ( isset($file[$field]) && is_scalar($file[$field]) && '' !== trim((string) $file[$field]) ) {
                    $asset[$field] = (string) $file[$field];
                }
            }
            if ( isset($file['media']) && is_scalar($file['media']) && '' !== trim((string) $file['media']) ) {
                $asset['media'] = (string) $file['media'];
            } elseif ( isset($documentLinkMedia[$file['path']]) ) {
                // Only the entry document annotates the site-wide file set. A
                // stylesheet linked solely from other pages keeps the media
                // every linking page gives it, or it would apply at all widths.
                $asset['media'] = $documentLinkMedia[$file['path']];
            }
            if (isset($file['source_media']) && is_string($file['source_media'])) $asset['source_media'] = $file['source_media'];
            if ( 'css' === ($file['kind'] ?? null) ) {
                if (isset($file['stylesheet_activation'])) {
                    $asset['stylesheet_activation'] = $file['stylesheet_activation'];
                    $asset['stylesheet_source_path'] = $file['stylesheet_source_path'];
                }
                if (is_array($file['metadata']['compilation'] ?? null) || isset($file['inline_references']) || in_array($file['source'] ?? '', array('inline-style', 'inline-script'), true)) {
                    $asset['compilation'] = FileOwnership::of($file);
                }
                if ( is_int($file['stylesheet_link_position'] ?? null) ) {
                    $asset['stylesheet_link_position'] = $file['stylesheet_link_position'];
                }
                if (is_string($file['metadata']['page_stylesheet_of'] ?? null)) $asset['stylesheet_parent'] = $file['metadata']['page_stylesheet_of'];
                if (isset($file['stylesheet_index'])) $asset['stylesheet_inline_order'] = (int) $file['stylesheet_index'];
            }
            foreach ( array('defer', 'async') as $field ) {
                if ( isset($file[$field]) ) {
                    $asset[$field] = (bool) $file[$field];
                }
            }
            $references = $this->referencesForAsset((string) $file['path'], $assetReferences);
            if (isset($file['stylesheet_activation'], $file['references'])) $references = $file['references'];
            if ( array() !== $references ) {
                $asset['references'] = $references;
            }
            $assets[] = $asset;
        }
        if ( '' === $entryHtml ) {
            return $assets;
        }
        $orderedPaths = array();
        $pageStylesheets = array();
        $pageStylesheetParents = array();
        foreach ( $files as $file ) {
            if ( is_string($file['metadata']['page_stylesheet_of'] ?? null) ) {
                $parent = $file['metadata']['page_stylesheet_of'];
                $pageStylesheets[$parent][] = (string) $file['path'];
                $pageStylesheetParents[(string) $file['path']] = $parent;
            }
        }
        // The page's attribute-specific projection follows the shared copy at
        // the same source stylesheet boundary, before the next linked sheet.
        foreach ( array_column($this->stylesheets->stylesheetAssetsForSource($entryHtml, $entryPath, $files), 'path') as $path ) {
            $path = $pageStylesheetParents[$path] ?? $path;
            array_push($orderedPaths, $path, ...($pageStylesheets[$path] ?? array()));
        }
        $ordered = array();
        $consumed = array();
        foreach ( $orderedPaths as $path ) {
            if ( isset($consumed[$path]) ) {
                continue;
            }
            foreach ( $assets as $asset ) {
                if ( $path === ($asset['path'] ?? '') ) {
                    $ordered[] = $asset;
                    $consumed[$path] = true;
                    break;
                }
            }
        }
        foreach ( $assets as $asset ) {
            if ( isset($consumed[$asset['path'] ?? '']) ) {
                continue;
            }
            $ordered[] = $asset;
        }
        return $ordered;
    }

    /** @return array<string, true> */
    private function unsupportedStylesheetPaths(string $html, string $sourcePath): array
    {
        $unsupported = array();
        $supported = array();
        foreach ( StyleTagScanner::scanLinks($html) as $link ) {
            $tag = $link['tag'];
            if ( ! StyleTagScanner::isStylesheetRel(HtmlTagScanner::attribute((string) $tag, 'rel')) ) {
                continue;
            }
            $path = ArtifactPath::linkedFilePath(HtmlTagScanner::attribute((string) $tag, 'href'), $sourcePath);
            if ( '' === $path ) {
                continue;
            }
            if ( StyleTagScanner::isCssType(HtmlTagScanner::attribute((string) $tag, 'type')) ) {
                $supported[$path] = true;
            } else {
                $unsupported[$path] = true;
            }
        }
        foreach ( $supported as $path => $_true ) {
            unset($unsupported[$path]);
        }
        return $unsupported;
    }

    /**
     * Theme asset targets must be portable to any WordPress host:
     *
     * - No path segment contains `..`. Hosts such as WordPress.com's `_static/??`
     *   stylesheet concatenator reject such paths, so runs of dots collapse to
     *   one (`_..x.css` becomes `_.x.css`) and the extension is kept.
     * - Targets follow the site plan's case-insensitive collision policy: two
     *   files whose targets differ only by letter case would land in one file
     *   on a case-insensitive filesystem, so the plan rejects them.
     *
     * Files are grouped by their lowercased collapsed path. Within a group, an
     * already portable path keeps its name (byte-order-first when several do),
     * and every other file gets a numbered target (`photo-2.png`) that no other
     * file uses in any case. The outcome does not depend on file order.
     * Source paths stay as captured: references resolve by exact source path,
     * and each asset's token hashes its own target.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, string> Source path to target path, for renamed files only.
     */
    private function portableTargetPaths(array $files): array
    {
        $groups = array();
        $reserved = array();
        foreach ( $files as $file ) {
            $path = (string) ($file['path'] ?? '');
            if ( '' === $path ) {
                continue;
            }
            $reserved[strtolower($path)] = true;
            $collapsed = self::collapseDotRuns($path);
            $groups[strtolower($collapsed)][$path] = $collapsed;
        }
        $targets = array();
        ksort($groups, SORT_STRING);
        foreach ( $groups as $spellings ) {
            $paths = array_map('strval', array_keys($spellings));
            // Portable spellings first, then byte order.
            usort($paths, static fn(string $left, string $right): int => (($left !== $spellings[$left]) <=> ($right !== $spellings[$right])) ?: strcmp($left, $right));
            foreach ( $paths as $index => $path ) {
                if ( 0 === $index && $path === $spellings[$path] ) {
                    continue;
                }
                $target = ArtifactNormalizer::dedupePath($spellings[$path], $reserved, true);
                $reserved[strtolower($target)] = true;
                $targets[$path] = $target;
            }
        }
        return $targets;
    }

    /**
     * Collapse every run of two or more dots to a single dot, so no path
     * segment contains `..`.
     */
    private static function collapseDotRuns(string $path): string
    {
        return preg_replace('/\.{2,}/', '.', $path) ?? $path;
    }

    /**
     * @param array<int, array<string, mixed>> $assetReferences
     * @return array<int, array<string, mixed>>
     */
    private function referencesForAsset(string $path, array $assetReferences): array
    {
        $references = array();
        foreach ( $assetReferences as $reference ) {
            if ( $path !== ($reference['asset_path'] ?? '') ) {
                continue;
            }

            $references[] = array_filter(
                array(
                    'source_path' => $reference['source_path'] ?? '',
                    'selector'    => $reference['selector'] ?? '',
                    'element'     => $reference['element'] ?? '',
                    'attribute'   => $reference['attribute'] ?? '',
                    'value'       => $reference['value'] ?? '',
                    'url'         => $reference['url'] ?? '',
                    'context'     => $reference['context'] ?? '',
                    'rel'         => $reference['rel'] ?? '',
                ),
                static fn (mixed $value): bool => '' !== $value
            );
        }

        return $references;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    public function svgAssetDiagnostics(array $files): array
    {
        $diagnostics = array();
        foreach ( $files as $file ) {
            if ( ! $this->isUnsafeSvgAsset($file) ) {
                continue;
            }

            $diagnostics[] = ArtifactDiagnostics::make('unsafe_svg_asset', 'warning', 'An SVG image file contains markup or styles that are not allowed. Its content was not exposed and page images that use it were removed.', array('path' => $file['path']));
        }

        return $diagnostics;
    }

    /**
     * @param array<string, mixed> $asset
     */
    public function isSafeImageAsset(array $asset): bool
    {
        return ! $this->isUnsafeSvgAsset($asset);
    }

    /**
     * @param array<string, mixed> $file
     */
    private function isUnsafeSvgAsset(array $file): bool
    {
        if ( 'image/svg+xml' !== ($file['mime_type'] ?? '') ) {
            return false;
        }
        $bytes = isset($file['content_base64']) ? base64_decode($file['content_base64'], true) : ($file['content'] ?? '');
        $document = is_string($bytes) && ! isset($file['payload_reference']) ? SvgSanitizer::parse($bytes) : null;
        return null === $document || ! SvgSanitizer::accepts($document);
    }

    /**
     * Build immutable lookup state for one normalized artifact compilation.
     *
     * @param array<int, array<string, mixed>> $files
     */
    public function indexFiles(array $files): void
    {
        $this->fileIndex->index($files);
        $this->runtimeScriptEvidenceAnalyzer->resetCache();
    }
}
