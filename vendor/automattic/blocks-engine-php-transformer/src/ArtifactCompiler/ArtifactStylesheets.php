<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\CssUrlRewriter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\AdminBarAccommodation;
use Automattic\BlocksEngine\PhpTransformer\Css\TemplatePartStickyContainment;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssStylesheetChunker;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;

/**
 * Discovery, projection and compatibility handling of artifact stylesheets.
 *
 * @internal
 */
final class ArtifactStylesheets
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $stylesheetOccurrenceCache = array();

    /** @var array<string,string> Collision-free root classes keyed by site route identity. */
    public array $routeClasses = array();

    public array $routeSets = array();

    /** @var array<string, true> Source resources imported into an authored layer. */
    private array $layeredNavigationImports = array();

    /** @var array<string, true> */
    private array $limitedImports = array();

    private WordPressCompatCss $wordpressCompat;

    /** Observational only: counts source stylesheet discovery passes. */
    public int $stylesheetAssetDiscoveryCount = 0;

    /** Number of distinct source paths projected by the latest compose. */
    private int $authorStylesheetProjectionCount = 0;

    /** Every file field that fileSelectorEvidence() and selectorStylesheets() read. */
    private const SELECTOR_EVIDENCE_INPUTS = array('path', 'kind', 'role', 'content', 'content_base64', 'metadata');

    /** @var array<string, array{inputs: list<mixed>, evidence?: list<string>, stylesheets?: list<string>}> Results by path, for the files of the latest call only. */
    private array $selectorEvidenceByPath = array();

    /** Evidence of page sidecars composition no longer carries; see {@see self::sidecarSelectorEvidence()}. */
    public string $pageSidecarEvidence = '';

    /** @var array|null The subject and stylesheet evidence the pruner indexes. */
    private ?array $siteSelectorPrunerEvidence = null;

    private ?UnreachableSelectorPruner $siteSelectorPruner = null;

    /** @var null|\Closure(): UnreachableSelectorPruner */
    private ?\Closure $preparedSelectorPruner = null;

    public function __construct(
        private readonly ArtifactFileIndex $fileIndex,
        private readonly int $stylesheetSelectorBudget = CssStylesheetChunker::MAX_SELECTOR_RECORDS
    ) {
        $this->wordpressCompat = new WordPressCompatCss();
    }

    public function resetForArtifact(): void
    {
        $this->stylesheetOccurrenceCache = array();
        $this->layeredNavigationImports = array();
        $this->limitedImports = array();
        $this->resetSiteSelectorPruner();
        $this->wordpressCompat = new WordPressCompatCss();
    }

    /**
     * @param array<int,array<string,mixed>> $files
     * @return array<int,array<string,mixed>>
     */
    public function projectNavigationStylesheets(array $files): array
    {
        foreach ($files as $document) {
            if ('html' !== ($document['kind'] ?? '') || !is_string($document['content'] ?? null) || !empty($document['metadata']['compilation']['included_component'])) continue;
            $documentFiles = $files;
            foreach ($this->stylesheetAssetsForSource($document['content'], $document['path'], $documentFiles) as $stylesheet) {
                // The canonical import walk also records which resource rules
                // must share their importing layer rather than a replay layer.
                $this->stylesheetOccurrenceContent($stylesheet, $documentFiles);
            }
        }
        foreach ($files as &$file) {
            if ('css' !== ($file['kind'] ?? '') || !is_string($file['content'] ?? null)) continue;
            $content = $this->wordpressCompat->projectNavigationStylesheet($file['content'], $files, isset($this->layeredNavigationImports[$file['path']]));
            if ($content !== $file['content']) $file = $this->projectedStylesheetFile($file, $file['path'], $content);
        }
        unset($file);
        return $files;
    }

    /**
     * Keep source stylesheet boundaries intact for payload-addressed analysis.
     *
     * @param list<array{path: string, content: string, source_hash: string}> $stylesheets
     * @param array<int, array<string, mixed>> $files
     * @return list<array{content: string, source_hash: string, media: string, capture_devices: list<string>}>
     */
    public function linkedStylesheetPayloads(array $stylesheets, string $sourcePath, array $files): array
    {
        $payloads = array();
        foreach ( $stylesheets as $stylesheet ) {
            if (!StylesheetActivation::active($stylesheet)) continue;
            // Analysis must see imported rules at their authored occurrence,
            // with import media/supports/layer qualifiers still attached.
            $content = $this->stylesheetOccurrenceContent(array('content' => (string) ($stylesheet['content'] ?? ''), 'path' => (string) ($stylesheet['path'] ?? $sourcePath)) + $stylesheet, $files);
            if ( '' !== trim($content) ) {
                $payloads[] = array(
                    'content' => $this->artifactRelativeStylesheetContent($content, (string) ($stylesheet['source_path'] ?? $sourcePath), $files),
                    'source_hash' => hash('sha256', $content),
                    'media' => (string) ($stylesheet['media'] ?? ''),
                    'capture_devices' => $stylesheet['capture_devices'] ?? array(),
                );
            }
        }

        return $payloads;
    }

    /**
     * Preserve authored stylesheet boundaries and document order for selector
     * projection. Inline CSS is normalized as its own asset by ArtifactNormalizer.
     *
     * @param array<int, array<string, mixed>> $files
     * @return list<array{path: string, content: string, source_hash: string}>
     */
    public function stylesheetAssetsForSource(string $html, string $sourcePath, array $files, bool $excludeDeviceRuntime = false): array
    {
        $files = ArtifactNormalizer::inlineOccurrences($files);
        $byPath = array();
        $inline = array();
        foreach ( $files as $file ) {
            if ( 'css' !== ($file['kind'] ?? '') || ! is_string($file['path'] ?? null) || ! is_string($file['content'] ?? null) || isset($file['metadata']['page_stylesheet_of']) ) {
                continue;
            }
            $byPath[$file['path']] = $file;
            if ( 'inline-style' === ($file['source'] ?? '') && $sourcePath === ($file['source_path'] ?? '') ) {
                $inline[(int) ($file['stylesheet_index'] ?? 0)] = $file;
            }
        }
        $excludeDeviceRuntime = $excludeDeviceRuntime && str_contains($html, CaptureEvidence::DEVICE_VISIBILITY);
        $cacheKey = hash('xxh128', $sourcePath . "\0" . (int) $excludeDeviceRuntime . "\0" . $html);
        if (isset($this->stylesheetOccurrenceCache[$cacheKey])) {
            // Cache occurrence identity/order, not projected declaration bytes.
            // The replay reads the final payload after source-selector projection.
            return array_map(static function (array $asset) use ($byPath): array {
                $file = $byPath[$asset['path']] ?? null;
                if (is_array($file)) {
                    $asset['content'] = $file['content'];
                    $asset['source_hash'] = (string) ($file['provenance']['hash'] ?? hash('sha256', $file['content']));
                }
                return $asset;
            }, $this->stylesheetOccurrenceCache[$cacheKey]);
        }
        ++$this->stylesheetAssetDiscoveryCount;
        $assets = array();
        $seenPaths = array();
        $inlineIndex = 0;
        $activation = StylesheetActivation::links($html);
        $tags = array_map(
            static fn (array $style): array => array('kind' => 'style', 'offset' => $style['offset'], 'attributes' => $style['attributes'], 'content' => $style['content']),
            StyleTagScanner::scan($html)
        );
        foreach ( StyleTagScanner::scanLinks($html) as $link ) {
            $tags[] = array('kind' => 'link', 'offset' => $link['offset'], 'tag' => $link['tag']);
        }
        usort($tags, static fn (array $left, array $right): int => $left['offset'] <=> $right['offset']);
        foreach ( $tags as $tagRecord ) {
            if ( 'style' === $tagRecord['kind'] ) {
                $attributes = $tagRecord['attributes'];
                if ( ! StyleTagScanner::isCssType(HtmlTagScanner::attribute($attributes, 'type')) ) {
                    continue;
                }
                if ( '' === trim($tagRecord['content']) ) {
                    continue;
                }
                ++$inlineIndex;
                // Device carriers own output visibility. Capture's selection
                // runtime must not project a frozen hide gate onto their shells.
                if (array_key_exists(CaptureEvidence::DEVICE_VISIBILITY, HtmlTagScanner::attributes($attributes))
                    && $excludeDeviceRuntime) continue;
                $file = $inline[$inlineIndex] ?? null;
                if ( is_array($file) ) {
                    $assets[] = array( 'path' => $file['path'], 'source_path' => $file['source_path'] ?? $file['path'], 'content' => $file['content'], 'source_hash' => (string) ($file['provenance']['hash'] ?? hash('sha256', $file['content']) ), 'media' => StyleTagScanner::authorMedia($attributes), 'type' => (string) ($file['type'] ?? '') );
                    $seenPaths[$file['path']] = true;
                } elseif ( '' !== ($content = trim(html_entity_decode($tagRecord['content'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ) {
                    // Generated inline-style files can be omitted at the artifact
                    // file limit. Their source HTML was accepted independently,
                    // so retain the authored stylesheet for source analysis.
                    $assets[] = array( 'path' => 'inline-style-' . $inlineIndex . '.css', 'source_path' => 'inline-style', 'content' => $content, 'source_hash' => hash('sha256', $content), 'media' => StyleTagScanner::authorMedia($attributes), 'type' => HtmlTagScanner::attribute($attributes, 'type') );
                }
                $assets[array_key_last($assets)]['capture_only'] = StyleTagScanner::isCaptureOnly($attributes);
                $assets[array_key_last($assets)]['capture_devices'] = StyleTagScanner::captureDevices($attributes);
                continue;
            }
            $tag = $tagRecord['tag'];
            if ( ! preg_match('/^<link\b/i', $tag) || ! StyleTagScanner::isStylesheetRel(HtmlTagScanner::attribute((string) $tag, 'rel')) || ! StyleTagScanner::isCssType(HtmlTagScanner::attribute((string) $tag, 'type')) ) {
                continue;
            }
            $sourcePathForLink = ArtifactPath::linkedFilePath(HtmlTagScanner::attribute((string) $tag, 'href'), $sourcePath, $files);
            $path = $sourcePathForLink;
            $file = $byPath[$path] ?? null;
            if ( is_array($file) ) {
                $assets[] = array( 'path' => $path, 'source_path' => $sourcePathForLink, 'content' => $file['content'], 'source_hash' => (string) ($file['provenance']['hash'] ?? hash('sha256', $file['content']) ), 'media' => StyleTagScanner::authorMedia((string) $tag), 'type' => HtmlTagScanner::attribute((string) $tag, 'type') );
                $assets[array_key_last($assets)]['stylesheet_activation'] = $activation[$tagRecord['offset']];
                $assets[array_key_last($assets)]['capture_devices'] = StyleTagScanner::captureDevices((string) $tag);
            }
        }
        return $this->stylesheetOccurrenceCache[$cacheKey] = $assets;
    }

    /**
     * Replay the pre-projection authored occurrence stream, excluding native
     * item subjects already carried by projection. Generated editor alternatives are
     * transport, not additional source navigation rules. File transport order
     * is not CSS order.
     *
     * @param array<int, array<string, mixed>> $files
     * @param array<int, array<string, mixed>> $authoredFiles
     * @return array<int, array<string, mixed>>
     */
    public function wordpressCompatAssetsForDocuments(array $files, array $authoredFiles, array &$diagnostics = array()): array
    {
        // Replay authored rules, not generated element/editor alternatives.
        // A source list-item subject replaced by a native item projection already
        // carries its geometry in the author sheet and must not be replayed.
        // Apply the same selection to route-owned deltas.
        $authoredByPath = array_column($authoredFiles, null, 'path');
        $transformer = new CssStylesheetTransformer();
        foreach ($files as &$file) {
            if ('css' !== ($file['kind'] ?? '') || !is_string($file['content'] ?? null)) continue;
            $source = $authoredByPath[$file['path']]['content'] ?? $authoredByPath[$file['metadata']['page_stylesheet_of'] ?? '']['content'] ?? $file['content'];
            $native = array_fill_keys($file['metadata']['native_selectors'] ?? array(), true);
            $file['content'] = $transformer->transformStyleRules($source, static function (string $prelude, string $body) use ($native): string {
                $remaining = array_filter(CssStylesheetTransformer::splitSelectorList($prelude) ?? array(), static function (string $selector) use ($native): bool {
                    $selector = preg_replace('#/\*.*?\*/#s', '', trim($selector)) ?? $selector;
                    return !isset($native[trim($selector)]);
                });
                return array() === $remaining ? '' : implode(',', $remaining) . '{' . $body . '}';
            });
        }
        unset($file);
        $assets = array();
        $scripts = $this->fileIndex->allScriptContents($files);
        foreach ($files as $document) {
            if ('html' !== ($document['kind'] ?? '') || !is_string($document['content'] ?? null)) continue;
            // An included component is replayed inside each document that includes it.
            if (!empty($document['metadata']['compilation']['included_component'])) continue;
            $sourcePath = (string) $document['path'];
            $ownership = FileOwnership::of($document);
            $documentFiles = $files;
            $parts = array();
            $stylesheets = $this->stylesheetAssetsForSource($document['content'], $sourcePath, $documentFiles);
            foreach ($stylesheets as $stylesheet) {
                $unit = array($this->stylesheetOccurrenceContent($stylesheet, $documentFiles));
                $deltas = array_filter($files, fn(array $file): bool =>
                    ($file['metadata']['page_stylesheet_of'] ?? null) === $stylesheet['path'] && FileOwnership::of($file) === $ownership
                );
                usort($deltas, static fn(array $left, array $right): int => strcmp($left['path'], $right['path']));
                foreach ($deltas as $delta) {
                    $unit[] = $this->compatibilityStylesheetContent($delta['content'], $delta['path'], $documentFiles);
                }
                $content = implode("\n", $unit);
                $media = trim((string) ($stylesheet['media'] ?? ''));
                $parts[] = '' === $media ? $content : '@media ' . $media . '{' . $content . '}';
            }
            $compatDiagnostics = array();
            $asset = $this->wordpressCompat->asset($documentFiles, $transformer->concatenateWithoutRedundantRules($parts), $scripts, $compatDiagnostics);
            foreach ($compatDiagnostics as $diagnostic) {
                $diagnostic['source_path'] = $sourcePath;
                $diagnostics[] = $diagnostic;
            }
            if (null === $asset) continue;
            // Content-identical replay can still have different route ownership.
            // Keep the existing page-asset contract instead of promoting a
            // partial set of consumers to an unconditionally shared cascade.
            $asset['compilation'] = $ownership;
            $asset['path'] = $asset['target_path'] = 'assets/css/wordpress-compat-'
                . substr(hash('sha256', json_encode($ownership) . "\0" . $asset['content']), 0, 16) . '.css';
            $assets[] = $asset;
        }
        array_push($diagnostics, ...$this->takeImportDiagnostics());
        return $assets;
    }

    /** @return list<array<string,mixed>> */
    public function takeImportDiagnostics(): array
    {
        $diagnostics = array();
        foreach (array_keys($this->limitedImports) as $path) {
            $diagnostics[] = ArtifactDiagnostics::make('stylesheet_import_limit', 'warning', 'Stopped expanding stylesheet imports after reaching a work limit.', array('source_path' => $path));
        }
        $this->limitedImports = array();
        return $diagnostics;
    }

    /**
     * An inline <style> sheet is stored at a content-addressed path, but its
     * @import references resolve against the owning document, like the
     * browser's base URL. Linked sheets carry their own path as source_path.
     *
     * @param array<string, mixed> $stylesheet
     * @param array<int, array<string, mixed>> $files
     */
    public function stylesheetOccurrenceContent(array $stylesheet, array $files): string
    {
        return $this->compatibilityStylesheetContent((string) $stylesheet['content'], (string) ($stylesheet['source_path'] ?? $stylesheet['path']), $files);
    }

    /**
     * Imported files are projection targets too, but their rules are analyzed
     * only in the importing occurrence's expanded cascade stream.
     *
     * @param array<int, array<string, mixed>> $stylesheets
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    public function authorStylesheetAssetsWithImports(array $stylesheets, array $files): array
    {
        $assets = array();
        $importsByPath = array();
        foreach ($stylesheets as $stylesheet) {
            $imports = array();
            $cascade = $this->compatibilityStylesheetContent($stylesheet['content'], $stylesheet['source_path'] ?? $stylesheet['path'], $files, array(), false, $imports, (string) ($stylesheet['media'] ?? ''));
            $assets[] = $stylesheet + array('cascade_content' => $cascade);
            foreach ($imports as $import) {
                foreach (array('capture_only', 'capture_devices', 'stylesheet_activation') as $key) {
                    if (isset($stylesheet[$key])) $import[$key] = $stylesheet[$key];
                }
                // One file is one projection target. Repeated imports (such as
                // one per viewport band) widen its media instead of repeating it.
                $path = $import['path'];
                if (!isset($importsByPath[$path])) {
                    $importsByPath[$path] = $import;
                    continue;
                }
                if ($importsByPath[$path]['content'] !== $import['content']) {
                    // Nested intersections may differ between occurrences of
                    // one target. Preserve their union as separately gated CSS.
                    $importsByPath[$path]['content'] = MediaCondition::wrap($importsByPath[$path]['content'], array($importsByPath[$path]['media']))
                        . MediaCondition::wrap($import['content'], array($import['media']));
                    $importsByPath[$path]['media'] = '';
                    continue;
                }
                $media = array($importsByPath[$path]['media'], $import['media']);
                $importsByPath[$path]['media'] = in_array('', $media, true) ? '' : implode(', ', array_unique($media));
            }
        }
        return array_merge($assets, array_values($importsByPath));
    }

    private function compatibilityStylesheetContent(string $css, string $path, array $files, array $ancestors = array(), bool $importedLayer = false, ?array &$imports = null, string $inheritedMedia = '', array $nestedMedia = array()): string
    {
        $budget = array('imports' => 1024, 'bytes' => 8 * 1024 * 1024, 'limited' => false);
        $byPath = array_column($files, null, 'path');
        $expanded = $this->expandStylesheetImports($css, $path, $byPath, $budget, $ancestors, $importedLayer, $imports, $inheritedMedia, $nestedMedia);
        if ($budget['limited']) $this->limitedImports[$path] = true;
        return $expanded;
    }

    private function expandStylesheetImports(string $css, string $path, array $byPath, array &$budget, array $ancestors, bool $importedLayer, ?array &$imports, string $inheritedMedia, array $nestedMedia): string
    {
        if (isset($ancestors[$path])) return '';
        $ancestors[$path] = true;
        if ($importedLayer) $this->layeredNavigationImports[$path] = true;
        $split = (new CssStylesheetTransformer())->splitLeadingAtRulePreamble($css);
        $preamble = array();
        foreach ($split['statements'] as $statement) {
            $clean = rtrim(trim(preg_replace('#^(?:\s|/\*.*?\*/)*#s', '', $statement) ?? $statement), ';');
            if (!preg_match('/^' . \Automattic\BlocksEngine\PhpTransformer\Css\CssImport::PREFIX . '(?:url\(\s*(?:"([^"]+)"|\'([^\']+)\'|([^\s)]+))\s*\)|"([^"]+)"|\'([^\']+)\')(.*)$/is', $clean, $match)) {
                $preamble[] = $statement;
                continue;
            }
            $reference = $match[1] ?: ($match[2] ?: ($match[3] ?: ($match[4] ?: $match[5])));
            // Root-relative imports name the captured site root, like root-relative <link> hrefs.
            if ($budget['limited']) continue;
            $importPath = isset($byPath[$reference]) ? $reference : ArtifactPath::resolveLinkedPath($reference, $path, $byPath);
            $file = $byPath[$importPath] ?? null;
            if (!is_array($file) || 'css' !== ($file['kind'] ?? '') || !is_string($file['content'] ?? null)) continue;
            // Charge every occurrence, even a cycle that still emits wrappers.
            $cyclic = isset($ancestors[$importPath]);
            $budget['bytes'] -= strlen($statement) + 32 + ($cyclic ? 0 : strlen($file['content']));
            if (--$budget['imports'] < 0 || $budget['bytes'] < 0 || (!$cyclic && count($ancestors) >= 24)) {
                $budget['limited'] = true;
                continue;
            }
            $conditions = CssValueSplitter::splitTopLevelWhitespace(trim($match[6]));
            $layer = '';
            $supports = '';
            if (isset($conditions[0]) && preg_match('/^layer(?:\((.*)\))?$/is', $conditions[0], $condition)) {
                $layer = '@layer' . (isset($condition[1]) ? ' ' . $condition[1] : '');
                array_shift($conditions);
            }
            if (isset($conditions[0]) && preg_match('/^supports\((.*)\)$/is', $conditions[0], $condition)) {
                $supports = '@supports ' . (preg_match('/^[\w-]+\s*:/', $condition[1]) ? '(' . $condition[1] . ')' : $condition[1]);
                array_shift($conditions);
            }
            $media = implode(' ', $conditions);
            $projectionMedia = null === $imports ? '' : MediaCondition::combine($inheritedMedia, $media);
            $projectionNestedMedia = $nestedMedia;
            if (null === $projectionMedia) {
                $projectionNestedMedia[] = $inheritedMedia;
                $projectionMedia = $media;
            }
            if (null !== $imports && !$cyclic) {
                $budget['bytes'] -= strlen($projectionMedia);
                foreach ($projectionNestedMedia as $query) $budget['bytes'] -= strlen($query) + 10;
                if ($budget['bytes'] < 0) {
                    $budget['limited'] = true;
                    continue;
                }
                $imports[] = array('path' => $importPath, 'source_path' => $importPath, 'content' => MediaCondition::wrap($file['content'], $projectionNestedMedia), 'source_hash' => (string) ($file['provenance']['hash'] ?? hash('sha256', $file['content'])), 'media' => $projectionMedia, 'cascade_content' => '');
            }
            $content = $this->expandStylesheetImports($file['content'], $importPath, $byPath, $budget, $ancestors, $importedLayer || '' !== $layer, $imports, $projectionMedia, $projectionNestedMedia);
            if (array() !== $conditions) $content = '@media ' . $media . '{' . $content . '}';
            if ('' !== $supports) $content = $supports . '{' . $content . '}';
            if ('' !== $layer) $content = $layer . '{' . $content . '}';
            $preamble[] = $content;
        }
        return implode("\n", $preamble) . $split['stylesheet'];
    }

    /** @param array<int, array<string, mixed>> $files */
    private function artifactRelativeStylesheetContent(string $content, string $stylesheetPath, array $files): string
    {
        $paths = $this->fileIndex->knownPaths($files);
        return CssUrlRewriter::rewrite($content, static function (string $reference) use ($stylesheetPath, $paths): string {
            if ('' === $reference || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|#|\?)~i', $reference)) return $reference;
            preg_match('/^([^?#]*)(.*)$/s', $reference, $parts);
            $path = str_starts_with($parts[1] ?? '', '/')
                ? ArtifactPath::resolveRelativePath(ltrim((string) ($parts[1] ?? ''), '/'))
                : ArtifactPath::resolveRelativePath((string) ($parts[1] ?? ''), $stylesheetPath);
            return '' !== $path && isset($paths[$path]) ? $path . ($parts[2] ?? '') : $reference;
        });
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<int, array<string, mixed>> $projections
     * @param array<int, array<string, mixed>> $primaryProjections
     * @param string $primaryOwner The page that produced the primary projections, '' when they are site-wide.
     * @param array<string, string> $pageMarkup Each route's own markup, without the shared parts.
     * @param string $sharedMarkup Template-part markup every route may render, held once.
     * @return array<int, array<string, mixed>>
     */
    public function applyAuthorStylesheetProjections(array $files, array $projections, array $primaryProjections = array(), string $primaryOwner = '', array $pageMarkup = array(), array &$projectionDiagnostics = array(), string $sharedMarkup = '', ?\Automattic\BlocksEngine\PhpTransformer\Support\StepTimer $timer = null): array
    {
        $timer?->start('compose.author_stylesheet_projections');
        $this->authorStylesheetProjectionCount = 0;
        // Asset identity is its path, not the number of partition occurrences.
        $files = array_values(array_column($files, null, 'path'));
        // Per-route bodies of one <style> element reconcile as one stylesheet.
        [$files, $projections, $primaryProjections] = InlineStylesheetFamilies::fold($files, $projections, $primaryProjections);
        $attributeStateMarkers = array();
        foreach ($projections as $projection) {
            $markers = $projection['attribute_state_markers'] ?? null;
            if (!is_array($markers)) continue;
            foreach ($markers as $selector => $marker) {
                if (is_string($selector) && is_string($marker) && '' !== $marker) $attributeStateMarkers[$selector][$marker] = true;
            }
        }
        $reconcileAttributeStateMarkers = static function (array $projection) use ($attributeStateMarkers): array {
            $markers = $projection['attribute_state_markers'] ?? null;
            if (!is_string($projection['content'] ?? null) || !is_array($markers)) return $projection;
            foreach ($markers as $selector => $marker) {
                $allMarkers = array_keys($attributeStateMarkers[$selector] ?? array());
                if (!is_string($marker) || '' === $marker || count($allMarkers) < 2) continue;
                $replacement = implode('', array_map(static fn(string $candidate): string => ':not(.' . $candidate . ')', $allMarkers));
                $projection['content'] = str_replace(':not(.' . $marker . ')', $replacement, $projection['content']);
            }
            return $projection;
        };
        $projections = array_map($reconcileAttributeStateMarkers, $projections);
        $primaryProjections = array_map($reconcileAttributeStateMarkers, $primaryProjections);
        // Before any copy joins another: it spares the boxes the others folded.
        $foldedBoxes = new FoldedBoxRuleReach($projections, array($sharedMarkup, ...array_values($pageMarkup)));
        $projections = array_map($foldedBoxes->reconciled(...), $projections);
        $primaryProjections = array_map(static fn (array $projection): array => $foldedBoxes->reconciled($projection + array('owner' => $primaryOwner)), $primaryProjections);
        $nativeByContent = array();
        foreach ($projections as $projection) {
            foreach ($projection['native_selectors'] ?? array() as $selector) {
                $nativeByContent[$projection['path']][$projection['content']][$selector] = true;
            }
        }
        $primaryByPath = array();
        foreach ( $primaryProjections as $projection ) {
            if ( is_string($projection['path'] ?? null) && is_string($projection['content'] ?? null) ) {
                $primaryByPath[$projection['path']][$projection['content']] = true;
            }
        }
        // Shared-part projections apply site-wide unless their inline landmark
        // carries member-only ancestor context; page projections have an owner.
        $sharedByPath = array();
        $memberShellsByPath = array();
        $pageByPath = array();
        $ownersByPath = array();
        foreach ( $projections as $projection ) {
            if (isset($projection['member_owners']) && is_string($projection['path'] ?? null) && is_string($projection['content'] ?? null)) {
                foreach ($projection['member_owners'] as $owner) $memberShellsByPath[$projection['path']][$owner][] = $projection['content'];
                continue;
            }
            if ( is_string($projection['path'] ?? null) && is_string($projection['content'] ?? null) && '' !== (string) ($projection['owner'] ?? '') ) {
                $ownersByPath[$projection['path']][$projection['content']][(string) $projection['owner']] = true;
            }
            if ( ! is_string($projection['path'] ?? null) || ! is_string($projection['content'] ?? null) || isset($primaryByPath[$projection['path']][$projection['content']]) ) {
                continue;
            }
            $owner = (string) ($projection['owner'] ?? '');
            if ( '' === $owner ) {
                $sharedByPath[$projection['path']][$projection['content']] = true;
            } else {
                $pageByPath[$projection['path']][$owner][] = $projection['content'];
            }
        }
        $transformer = new CssStylesheetTransformer();
        $rootTokens = null;
        $routeIdentities = array();
        $routeDocuments = array();
        $timer?->start('compose.author_stylesheet_projections.route_documents');
        foreach ($files as $document) {
            if ('html' !== ($document['kind'] ?? '')) continue;
            $source = (string) $document['path'];
            $owner = FileOwnership::of($document)['id'];
            $routeIdentities[$owner] = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan::identity('page', $source, $source);
            if (!isset($pageMarkup[$owner])) continue;
            // Parse the lowered markup once per route, never once per arm or
            // stylesheet. Retain source root/body context just as projection
            // does; block comments are inert to the HTML parser.
            $dom = HtmlSerialization::parseDocument('<html><body>' . $pageMarkup[$owner] . "\n" . $sharedMarkup . '</body></html>');
            $attributes = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext::metadataFromHtml((string) ($document['content'] ?? ''));
            foreach (array('html' => 'root_attributes', 'body' => 'body_attributes') as $tag => $key) {
                $element = $dom->getElementsByTagName($tag)->item(0);
                foreach ($attributes[$key] ?? array() as $name => $value) $element?->setAttribute($name, $value);
            }
            $routeDocuments[$owner] = $dom;
        }
        $routeMatchIndex = new \Automattic\BlocksEngine\PhpTransformer\Css\RouteSelectorMatchIndex($routeDocuments);
        $reserved = array_fill_keys(array_column($files, 'path'), true);
        $output = array();
        $projects = static function (array $file) use ($primaryByPath, $sharedByPath, $pageByPath): bool {
            $path = (string) ($file['path'] ?? '');
            return 'css' === ($file['kind'] ?? '') && (isset($primaryByPath[$path]) || isset($sharedByPath[$path]) || isset($pageByPath[$path]));
        };
        $projectionTotal = 0;
        if ($timer?->observesProgress()) {
            foreach ($files as $file) if ($projects($file)) ++$projectionTotal;
            if ($projectionTotal > 0) $timer->progress('compose.author_stylesheet_projections.stylesheets', 0, $projectionTotal);
        }
        foreach ( $files as $file ) {
            $path = (string) ($file['path'] ?? '');
            if (!$projects($file)) {
                $output[] = $file;
                continue;
            }
            ++$this->authorStylesheetProjectionCount;
            $pages = $pageByPath[$path] ?? array();
            $authoritativeContent = array_keys($primaryByPath[$path] ?? array());
            // The site-wide copy is the projection most pages produced, not
            // necessarily the entry page's: with per-element markers named
            // from source context, pages sharing a layout project a shared
            // stylesheet to the same text, and each page that differs gets
            // the slice it needs. A site-wide entry projection (a template
            // surface) stays authoritative.
            if ( 1 === count($authoritativeContent) && '' !== $primaryOwner && isset($ownersByPath[$path][$authoritativeContent[0]][$primaryOwner]) ) {
                $primary = $authoritativeContent[0];
                $best = $primary;
                foreach ( $ownersByPath[$path] as $content => $owners ) {
                    if ( count($owners) > count($ownersByPath[$path][$best]) ) {
                        $best = (string) $content;
                    }
                }
                if ( $best !== $primary ) {
                    $authoritativeContent = array( $best );
                    $rebased = array();
                    foreach ( array_keys($ownersByPath[$path][$primary]) as $owner ) {
                        $rebased[$owner][] = $primary;
                    }
                    foreach ( $pages as $owner => $contents ) {
                        foreach ( $contents as $content ) {
                            if ( $content !== $best ) {
                                $rebased[$owner][] = $content;
                            }
                        }
                    }
                    $pages = $rebased;
                }
            }
            if ( array() === $authoritativeContent ) {
                // Without an entry projection the last page's projection is
                // authoritative, as the site-wide copy every page loads.
                if ( array() !== $pages ) {
                    $lastOwner = array_key_last($pages);
                    $authoritativeContent[] = (string) array_pop($pages[$lastOwner]);
                    if ( array() === $pages[$lastOwner] ) {
                        unset($pages[$lastOwner]);
                    }
                } else {
                    $authoritativeContent[] = (string) ($file['content'] ?? '');
                }
            }
            $preambles = array();
            $stylesheets = array();
            foreach ( $authoritativeContent as $stylesheet ) {
                $split = $transformer->splitLeadingAtRulePreamble($stylesheet);
                $imports = '';
                foreach ($split['statements'] as $statement) {
                    if (preg_match('/^\s*(?:\/\*.*?\*\/\s*)*@import\b/is', $statement)) $imports .= $statement;
                    else $preambles[] = $statement;
                }
                if ( '' !== trim($imports . $split['stylesheet']) ) {
                    $stylesheets[] = $imports . $split['stylesheet'];
                }
            }
            $sharedStylesheets = array_merge(array_map('strval', array_keys($sharedByPath[$path] ?? array())), $stylesheets);
            // Shared-shell projections are part of every route's stylesheet.
            // Align the full route projection, never a trailing cascade delta.
            $native = array();
            foreach (array_merge(array_keys($sharedByPath[$path] ?? array()), $authoritativeContent) as $content) {
                $native += $nativeByContent[$path][$content] ?? array();
            }
            $originalPages = $pages;
            $pageProjections = array();
            foreach ($ownersByPath[$path] ?? array() as $content => $owners) {
                foreach ($owners as $owner => $_) $pageProjections[$owner][] = (string) $content;
            }
            foreach ($pageProjections as $owner => &$contents) {
                $contents = array($transformer->concatenateWithoutRedundantRules(array_merge(array_map('strval', array_keys($sharedByPath[$path] ?? array())), $memberShellsByPath[$path][$owner] ?? array(), $contents)));
            }
            unset($contents);
            $sharedStylesheets = array($transformer->concatenateWithoutRedundantRules($sharedStylesheets));
            $fallbackSharedStylesheets = $sharedStylesheets;
            foreach ($pages as $owner => $_) $pages[$owner] = $pageProjections[$owner] ?? $pages[$owner];
            $timer?->start('compose.author_stylesheet_projections.route_budget');
            // Measure the copy deltas once. Including every candidate gives an
            // upper bound until the reconciler identifies unsupported owners.
            $copyDeltas = array();
            $largestCopy = $totalCopyBytes = 0;
            foreach ($pageProjections as $owner => $projection) {
                $copyDeltas[$owner] = $transformer->rulesAbsentFrom($projection, $fallbackSharedStylesheets, true, $routeMatchIndex, (string) $owner);
                $copyBytes = strlen($copyDeltas[$owner]);
                $largestCopy = max($largestCopy, $copyBytes);
                $totalCopyBytes += $copyBytes;
            }
            $routeBudget = max(ArtifactCompiler::ROUTE_SCOPE_BYTES_FACTOR * $largestCopy, intdiv($totalCopyBytes, ArtifactCompiler::ROUTE_SCOPE_COPY_TOTAL_DIVISOR), ArtifactCompiler::ROUTE_SCOPE_BYTES_FLOOR);
            $timer?->start('compose.author_stylesheet_projections.route_variants');
            $routed = $transformer->scopeRouteVariants($sharedStylesheets, $pageProjections, $routeIdentities, preg_match('/@namespace\b/i', implode('', $preambles)) ? '@namespace' : null, $pageMarkup, $routeMatchIndex, $this->routeClasses, $sharedMarkup, function (array $classes): string {
                return \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext::routeSetClass($classes, $this->routeSets);
            }, $rootTokens ??= $this->documentRootTokens($files), $routeBudget);
            // Recompact only at serialization, merging compatible marker arms.
            $recompact = static function (string $css) use ($timer): string {
                // Native-block projection expands selectors even for a single
                // page. Factor those alternatives at every serialization boundary.
                $compact = static fn(): string => CssSelectorListCompactor::stylesheet($css, true);
                return null === $timer ? $compact() : $timer->measure('compose.compaction', $compact);
            };
            // Keep the original budget for mixed sheets: only owners that
            // could have used variants count toward their byte allowance.
            if (0 < $routed['route_bytes'] && $routed['reasons']) {
                $largestCopy = $totalCopyBytes = 0;
                foreach ($routed['scoped'] as $owner) {
                    $copyBytes = strlen($copyDeltas[$owner]);
                    $largestCopy = max($largestCopy, $copyBytes);
                    $totalCopyBytes += $copyBytes;
                }
                $routeBudget = max(ArtifactCompiler::ROUTE_SCOPE_BYTES_FACTOR * $largestCopy, intdiv($totalCopyBytes, ArtifactCompiler::ROUTE_SCOPE_COPY_TOTAL_DIVISOR), ArtifactCompiler::ROUTE_SCOPE_BYTES_FLOOR);
            }
            if (array() !== $routed['scoped'] && $routed['route_bytes'] > $routeBudget) {
                $projectionDiagnostics[] = ArtifactDiagnostics::make('author_stylesheet_route_scope_fallback', 'warning', sprintf('%s: route-scoped variants add %d cached-sheet bytes%s, over budget %d = max(%dx largest copy %d, total copies %d / %d, floor %d); emitting page copies', $path, $routed['route_bytes'], !empty($routed['stopped_early']) ? ' accumulated at early stop' : '', $routeBudget, ArtifactCompiler::ROUTE_SCOPE_BYTES_FACTOR, $largestCopy, $totalCopyBytes, ArtifactCompiler::ROUTE_SCOPE_COPY_TOTAL_DIVISOR, ArtifactCompiler::ROUTE_SCOPE_BYTES_FLOOR));
                foreach ($routed['scoped'] as $owner) $pages[$owner] ??= $pageProjections[$owner] ?? array();
                $routed['stylesheet'] = implode("\n", $fallbackSharedStylesheets);
            } else {
                foreach ($routed['scoped'] as $owner) unset($pages[$owner]);
            }
            foreach ($routed['reasons'] as $owner => $reason) {
                $projectionDiagnostics[] = ArtifactDiagnostics::make('author_stylesheet_route_scope_fallback', 'warning', $path . ' (' . $owner . '): ' . $reason);
            }
            $timer?->start('compose.serialization');
            $projectedFile = $this->projectedStylesheetFile($file, $path, implode("\n", array_merge($preambles, array( $recompact($transformer->concatenateWithoutRedundantRules(array($routed['stylesheet']))) ))));
            $projectedFile['metadata']['native_selectors'] = array_keys($native);
            $output[] = $projectedFile;
            foreach ( $pages as $owner => $pageStylesheets ) {
                $delta = $recompact($pageStylesheets === ($pageProjections[$owner] ?? null)
                    ? $copyDeltas[$owner]
                    : $transformer->rulesAbsentFrom($pageStylesheets, $fallbackSharedStylesheets, true, $routeMatchIndex, (string) $owner));
                if ( '' === trim($delta) ) {
                    continue;
                }
                $pageFile = $this->projectedStylesheetFile($file, $this->pageStylesheetPath($path, (string) $owner, $reserved), implode('', $preambles) . $delta);
                // A delta borrows the parent's bytes contract, not its other
                // routes' occurrences. Keep the shared file's inventory intact.
                foreach (array('inline_references', 'references', 'stylesheet_instances') as $key) {
                    if (isset($pageFile[$key])) {
                        $pageFile[$key] = array_values(array_filter($pageFile[$key], static fn(array $reference): bool => ($reference['source_path'] ?? null) === (string) $owner));
                    }
                }
                $pageFile['metadata']['compilation'] = array( 'scope' => 'page', 'id' => (string) $owner );
                $pageFile['metadata']['page_stylesheet_of'] = $path;
                $pageNative = $native;
                foreach ($originalPages[$owner] ?? array() as $content) {
                    $pageNative += $nativeByContent[$path][$content] ?? array();
                }
                $pageFile['metadata']['native_selectors'] = array_keys($pageNative);
                $output[] = $pageFile;
            }
            if ($projectionTotal > 0) $timer?->progress('compose.author_stylesheet_projections.stylesheets', $this->authorStylesheetProjectionCount, $projectionTotal);
        }
        $timer?->start('compose.artifact_assembly');
        return $output;
    }

    /**
     * Carry a projected stylesheet under a path. Projection rewrites the CSS
     * text, so any base64 twin from the source payload is stale and dropped.
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    private function projectedStylesheetFile(array $file, string $path, string $content): array
    {
        $file['provenance']['projected_from_bytes'] ??= (int) ($file['bytes'] ?? strlen((string) ($file['content'] ?? '')));
        $file['path'] = $path;
        $file = ArtifactNormalizer::withTextPayload($file, $content);
        $file['provenance']['projected_from_hash'] = $file['provenance']['hash'] ?? '';
        $file['provenance']['hash'] = hash('sha256', $content);
        return $file;
    }

    /** @param array<string, true> $reserved */
    private function pageStylesheetPath(string $path, string $owner, array &$reserved): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $base = '' === $extension ? $path : substr($path, 0, -strlen($extension) - 1);
        $candidate = $base . '.page-' . substr(hash('sha256', $owner), 0, 12) . ('' === $extension ? '' : '.' . $extension);
        for ( $suffix = 2; isset($reserved[$candidate]); ++$suffix ) {
            $candidate = $base . '.page-' . substr(hash('sha256', $owner), 0, 12) . '-' . $suffix . ('' === $extension ? '' : '.' . $extension);
        }
        $reserved[$candidate] = true;
        return $candidate;
    }

    /** @param null|\Closure(): UnreachableSelectorPruner $prepared */
    public function resetSiteSelectorPruner(?\Closure $prepared = null): void
    {
        $this->preparedSelectorPruner = $prepared;
        $this->siteSelectorPruner = null;
        $this->siteSelectorPrunerEvidence = null;
        $this->selectorEvidenceByPath = array();
    }

    /**
     * Build one kind of evidence per file, reusing a file's result while every
     * input it was built from is unchanged.
     *
     * @param array<int, array<string, mixed>> $files
     * @param 'evidence'|'stylesheets' $kind
     * @param \Closure(array<string, mixed>): list<string> $build
     * @return list<string>
     */
    private function selectorEvidencePerFile(array $files, string $kind, \Closure $build): array
    {
        $entries = $texts = array();
        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');
            $inputs = array_map(static fn (string $key): mixed => $file[$key] ?? null, self::SELECTOR_EVIDENCE_INPUTS);
            $entry = $this->selectorEvidenceByPath[$path] ?? null;
            if (null === $entry || $inputs !== $entry['inputs']) $entry = array('inputs' => $inputs);
            $entry[$kind] ??= $build($file);
            $entries[$path] = $entry;
            array_push($texts, ...$entry[$kind]);
        }
        $this->selectorEvidenceByPath = $entries;
        return $texts;
    }

    /**
     * One pruner per site evidence. Building it tokenizes every site file, so
     * documents share it rather than rebuilding it for each stylesheet.
     *
     * @param array<int, array<string, mixed>> $files
     */
    public function siteSelectorPruner(array $files): UnreachableSelectorPruner
    {
        if (null !== $this->preparedSelectorPruner) {
            return $this->siteSelectorPruner ??= ($this->preparedSelectorPruner)();
        }
        $evidence = $this->selectorEvidence($files);
        $stylesheets = $this->selectorEvidencePerFile($files, 'stylesheets', static fn (array $file): array => self::selectorStylesheets(array($file)));
        $cacheEvidence = array($evidence, $stylesheets);
        if (null === $this->siteSelectorPruner || $cacheEvidence !== $this->siteSelectorPrunerEvidence) {
            $this->siteSelectorPrunerEvidence = $cacheEvidence;
            $this->siteSelectorPruner = new UnreachableSelectorPruner($evidence, true, $stylesheets);
        }
        return $this->siteSelectorPruner;
    }

    /** @param array<int,array<string,mixed>> $files @return list<string> */
    public static function selectorStylesheets(array $files): array
    {
        $stylesheets = array();
        foreach ($files as $file) {
            $content = $file['content'] ?? null;
            if (!is_string($content)) continue;
            if ('css' === ($file['kind'] ?? '')) $stylesheets[] = $content;
            if ('html' === ($file['kind'] ?? '') && '' !== $content) {
                // DOM extraction avoids PCRE limits on large inline sheets.
                // Intake already decoded the document to UTF-8, so a stale
                // `<meta charset>` must not re-decode it.
                $document = HtmlSerialization::parseDocument($content);
                foreach ($document->getElementsByTagName('style') as $style) $stylesheets[] = $style->textContent;
            }
        }
        return $stylesheets;
    }

    /**
     * Every class and id a document root of the site can carry: the captured
     * roots' own, and any name a script could add at runtime, so route
     * scoping never forks an arm into a root alternative no root matches.
     * A capture report describes the source as measured (box trees, captured
     * component markup, geometry): it names every element's classes but adds
     * none to a root at runtime. Only the scroll-state report (replayed as
     * class toggles) and the receipt (its document scope classes) may name one.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, true>
     */
    private function documentRootTokens(array $files): array
    {
        $tokens = array();
        $collect = static function (string $text) use (&$tokens): void {
            if (preg_match_all('/[\w-]+/', $text, $matches)) foreach ($matches[0] as $token) $tokens[$token] = true;
        };
        $collectHtml = static function (string $text) use ($collect): void {
            $root = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext::metadataFromHtml($text)['root_attributes'];
            $collect((string) ($root['class'] ?? '') . ' ' . (string) ($root['id'] ?? ''));
            // Inline scripts and handlers can add root classes at runtime.
            $offset = 0;
            while (preg_match('/<script\b[^>]*>/i', $text, $open, PREG_OFFSET_CAPTURE, $offset)) {
                $start = $open[0][1] + strlen($open[0][0]);
                $close = preg_match('/<\/script\s*>/i', $text, $end, PREG_OFFSET_CAPTURE, $start) ? $end[0][1] : strlen($text);
                $collect(substr($text, $start, $close - $start));
                $offset = $close;
            }
            if (preg_match_all('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\')/i', $text, $handlers)) foreach ($handlers[1] as $handler) $collect($handler);
        };
        foreach ($files as $file) {
            if ('css' === ($file['kind'] ?? '')) continue;
            if (ArtifactNormalizer::CAPTURE_REPORT_ROLE === ($file['role'] ?? null) && !in_array($file['path'] ?? null, array('scroll-states.json', 'capture-receipt.json'), true)) continue;
            $metadata = $file['metadata'] ?? null;
            if (is_array($metadata) && array() !== $metadata) {
                // Resolved includes are markup inlined into the document: read
                // them as markup, so only their scripts and handlers count.
                $includes = $metadata['compilation']['html_include_sources'] ?? null;
                if (is_array($includes)) {
                    unset($metadata['compilation']['html_include_sources']);
                    foreach ($includes as $include) if (is_string($include)) $collectHtml($include);
                }
                $collect((string) json_encode($metadata));
            }
            $text = $file['content'] ?? (is_string($file['content_base64'] ?? null) ? base64_decode($file['content_base64'], true) : null);
            if (!is_string($text) || '' === $text) continue;
            if ('html' !== ($file['kind'] ?? '')) { $collect($text); continue; }
            $collectHtml($text);
        }
        return $tokens;
    }

    /** @param array<int, array<string, mixed>> $files @return list<string> */
    public function selectorEvidence(array $files): array
    {
        $texts = $this->selectorEvidencePerFile($files, 'evidence', self::fileSelectorEvidence(...));
        if ('' !== $this->pageSidecarEvidence) $texts[] = $this->pageSidecarEvidence;
        return $texts;
    }

    /**
     * What selector evidence can ask of one box-tree sidecar, small enough to
     * outlive the sidecar itself.
     */
    public static function sidecarSelectorEvidence(string $sidecar): string
    {
        return implode("\n", UnreachableSelectorPruner::condensedEvidence(self::fileSelectorEvidence(array('path' => 'box-tree/page.json', 'kind' => 'json', 'role' => ArtifactNormalizer::CAPTURE_REPORT_ROLE, 'content' => $sidecar))));
    }

    /**
     * A box tree's rule-match table lists every author rule, matched or not:
     * its selector text is the sheets' own inventory. Only selectors that
     * matched a captured element are subject evidence.
     */
    private static function withMatchedRulesOnly(string $text): string
    {
        $tree = json_decode($text, true);
        $rules = is_array($tree) ? BoxTree::ruleMatches($tree) : null;
        if (null === $rules) return $text;
        $matched = array();
        foreach ($rules as $rule) {
            foreach ($rule['selectors'] as $index => $selector) {
                foreach ($rule['matches'] as $ids) {
                    if (array() !== ($ids[$index] ?? array())) { $matched[] = $selector['text']; break; }
                }
            }
        }
        $tree['rule_matches'] = $matched;
        return (string) json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @param array<string, mixed> $file @return list<string> */
    private static function fileSelectorEvidence(array $file): array
    {
        $texts = array();
        if ('css' === ($file['kind'] ?? '')) return array();
        // The capture's custom-property inventory lists every property the
        // source defines, read or not: it is the stylesheets' own
        // definitions, not a consumer. Counting it keeps each one alive.
        if (is_string($file['path'] ?? null) && 'css-variables.json' === basename($file['path'])) return array();
        // Metadata carries captured interaction states.
        // A sidecar's only metadata is the page that owns it.
        if (is_array($file['metadata'] ?? null) && array() !== $file['metadata'] && !BoxTree::isSidecarPath((string) ($file['path'] ?? ''))) $texts[] = (string) json_encode($file['metadata']);
        $text = $file['content'] ?? (in_array($file['kind'] ?? '', array('html', 'js', 'json', 'svg', 'text'), true) && is_string($file['content_base64'] ?? null) ? base64_decode($file['content_base64'], true) : null);
        // A capture report describes the source as measured; it never
        // reads a custom property. Its variable inventory (every property
        // the source declared) would otherwise keep each unused token alive.
        // BEM-style names such as `card--active` stay intact.
        if (ArtifactNormalizer::CAPTURE_REPORT_ROLE === ($file['role'] ?? null) && is_string($text)) $text = (string) preg_replace('/(?<![\w-])--[\w-]+/', '', $text);
        if (BoxTree::isSidecarPath((string) ($file['path'] ?? '')) && is_string($text)) $text = self::withMatchedRulesOnly($text);
        // A complete document supplies subject evidence, not its style
        // inventory. Otherwise an inline framework sheet keeps every one
        // of its own unused selectors alive. Fragments remain conservative:
        // their author rules may target subjects outside the supplied tree.
        if ('html' === ($file['kind'] ?? '') && is_string($text) && preg_match('/<html\b/i', $text)) {
            // Search tag boundaries rather than matching the entire body:
            // captured sheets can exceed PCRE's backtracking limit. A null
            // replacement would erase the document's subject evidence too.
            $offset = 0;
            while (preg_match('/<style\b[^>]*>/i', $text, $open, PREG_OFFSET_CAPTURE, $offset)) {
                $start = $open[0][1];
                $bodyStart = $start + strlen($open[0][0]);
                if (!preg_match('/<\/style\s*>/i', $text, $close, PREG_OFFSET_CAPTURE, $bodyStart)) break;
                $end = $close[0][1] + strlen($close[0][0]);
                $text = substr_replace($text, '', $start, $end - $start);
                $offset = $start;
            }
        }
        if (is_string($text) && '' !== $text) $texts[] = $text;
        return $texts;
    }

    /** Drop unreachable arms from published projections, using whole-site evidence. */
    public function withoutUnreachableSelectors(array $files): array
    {
        if (!array_filter($files, static fn(array $file): bool => 'html' === ($file['kind'] ?? ''))) return $files;
        $pruner = new UnreachableSelectorPruner($this->selectorEvidence($files));
        foreach ($files as &$file) {
            // Only the projected sheets the pages load; other CSS is inventory.
            if ('css' !== ($file['kind'] ?? '') || !isset($file['provenance']['projected_from_hash']) || !is_string($file['content'] ?? null)) continue;
            $content = $pruner->prune($file['content']);
            if ($content !== $file['content']) $file = $this->projectedStylesheetFile($file, $file['path'], $content);
        }
        unset($file);
        return $files;
    }

    public function chunkProjectedStylesheets(array $files): array
    {
        $reserved = array_fill_keys(array_column($files, 'path'), true);
        $chunkPaths = array();
        $chunker = new CssStylesheetChunker();
        $output = array();
        foreach ($files as $file) {
            if ('css' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null)) {
                $output[] = $file;
                continue;
            }
            $chunks = $chunker->chunk($file['content'], $this->stylesheetSelectorBudget);
            if (count($chunks) < 2) {
                $output[] = $file;
                continue;
            }
            $paths = array();
            for ($index = 0; $index < count($chunks); ++$index) {
                $paths[] = $this->stylesheetChunkPath((string) $file['path'], $index + 1, $reserved);
            }
            $chunkPaths[(string) $file['path']] = $paths;
            $loader = ArtifactNormalizer::withTextPayload($file, implode('', array_map(static fn (string $path): string => '@import url("' . basename($path) . '");', $paths)));
            $loader['provenance']['hash'] = hash('sha256', $loader['content']);
            $output[] = $loader;
            $continuationPreamble = $chunker->continuationPreamble($file['content']);
            foreach ($chunks as $index => $content) {
                $chunk = $file;
                $chunk['path'] = $paths[$index];
                $chunk['content'] = 0 === $index ? $content : $continuationPreamble . $content;
                // Continuations inherit activation for inference, but are loaded
                // by the parent CSS import, not by the parent's document link.
                unset($chunk['content_base64'], $chunk['references']);
                $chunk['bytes'] = strlen($chunk['content']);
                $chunk['encoding'] = 'text';
                $chunk['binary'] = false;
                $chunk['provenance']['hash'] = hash('sha256', $chunk['content']);
                $output[] = $chunk;
            }
        }
        if (array() === $chunkPaths) {
            return $output;
        }
        return $output;
    }

    /** @param array<string, true> $reserved */
    private function stylesheetChunkPath(string $path, int $index, array &$reserved): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $base = '' === $extension ? $path : substr($path, 0, -strlen($extension) - 1);
        $candidate = $base . '.chunk-' . $index . ('' === $extension ? '' : '.' . $extension);
        $suffix = 2;
        while (isset($reserved[$candidate])) {
            $candidate = $base . '.chunk-' . $index . '-' . $suffix++ . ('' === $extension ? '' : '.' . $extension);
        }
        $reserved[$candidate] = true;
        return $candidate;
    }

    /**
     * Legacy `<body bgcolor>` hints, scoped to their route. They rank beneath
     * every author rule, so the zero-specificity route scope adds only the
     * `body` type selector and the asset loads before authored stylesheets.
     */
    public function documentPresentationalHintAsset(array $files): ?array
    {
        $rules = array();
        foreach ($files as $file) {
            if ('html' !== ($file['kind'] ?? '')) continue;
            $declarations = \Automattic\BlocksEngine\PhpTransformer\Support\BodyPresentationalHints::declarations((string) ($file['content'] ?? ''));
            if ('' === $declarations) continue;
            $source = (string) $file['path'];
            $class = $this->routeClasses[\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan::identity('page', $source, $source)];
            $rules[] = ':where(html.' . $class . ') body{' . $declarations . '}';
        }
        if (array() === $rules) return null;
        $content = implode("\n", $rules) . "\n";
        $hash = hash('sha256', $content);
        $path = 'assets/css/document-presentational-hints-' . substr($hash, 0, 16) . '.css';
        return array('source' => 'engine-support', 'path' => $path, 'target_path' => $path, 'kind' => 'css', 'role' => 'stylesheet', 'stylesheet_placement' => 'before-author', 'stylesheet_target' => 'frontend', 'mime_type' => 'text/css', 'media_type' => 'text/css', 'bytes' => strlen($content), 'encoding' => 'utf-8', 'binary' => false, 'content' => $content, 'hash' => $hash, 'source_hash' => $hash);
    }

    /** Front-end-only document mechanics; never part of the editor carrier. */
    public function documentInlineStyleAsset(array $files, array $authoredFiles): ?array
    {
        $documents = array();
        foreach ($files as $file) {
            if ('html' !== ($file['kind'] ?? '')) continue;
            foreach (array('html', 'body') as $tag) {
                $style = \Automattic\BlocksEngine\PhpTransformer\Support\InlineBodyStyle::declarations((string) ($file['content'] ?? ''), $tag);
                if ('' !== $style) $documents[(string) $file['path']][$tag] = $style;
            }
        }
        if (array() === $documents) return null;
        // One ID more than the heaviest author selector outranks every rule,
        // as inline style does. The matching class arm of :is() supplies the
        // ID weight without an authored ID, like InlineGeometry's carriers.
        $ids = 0;
        $transformer = new CssStylesheetTransformer();
        foreach (array_merge($files, $authoredFiles) as $file) {
            if ('css' !== ($file['kind'] ?? '')) continue;
            $transformer->visitStyleRules((string) ($file['content'] ?? ''), static function (string $prelude) use (&$ids): void {
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                    $weight = \Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::specificityCounts(\Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::parse($selector));
                    $ids = max($ids, $weight['ids']);
                }
            });
        }
        $rules = array();
        foreach ($documents as $source => $styles) {
            $class = $this->routeClasses[\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan::identity('page', $source, $source)];
            $root = 'html.' . $class . ':is(.' . $class . ',' . str_repeat('#' . $class, $ids + 1) . ')';
            foreach ($styles as $tag => $style) {
                $rules[] = $root . ('body' === $tag ? ' body' : '') . '{' . $style . '}';
            }
        }
        if (array() === $rules) return null;
        $content = implode("\n", $rules) . "\n";
        $hash = hash('sha256', $content);
        $path = 'assets/css/document-inline-' . substr($hash, 0, 16) . '.css';
        return array('source' => 'engine-support', 'path' => $path, 'target_path' => $path, 'kind' => 'css', 'role' => 'stylesheet', 'stylesheet_placement' => 'after-author', 'stylesheet_target' => 'frontend', 'mime_type' => 'text/css', 'media_type' => 'text/css', 'bytes' => strlen($content), 'encoding' => 'utf-8', 'binary' => false, 'content' => $content, 'hash' => $hash, 'source_hash' => $hash);
    }

    /**
     * Linked stylesheets are projected after HtmlTransformer has emitted its
     * per-document support assets, so scan their final runtime selectors here.
     *
     * @param array<int, array<string, mixed>> $files
     * @param list<string> $pageMarkup
     * @return array<string, mixed>|null
     */
    public function projectedViewportChromeAsset(array $files, array $pageMarkup): ?array
    {
        $css = array();
        $stylesheets = array();
        $accommodation = new AdminBarAccommodation();
        $stickyContainment = new TemplatePartStickyContainment();
        foreach ($files as $file) {
            if ('css' !== ($file['kind'] ?? '') || !is_string($file['content'] ?? null)) {
                continue;
            }
            $stylesheets[] = $file['content'];
            foreach (array($accommodation->supportCss($file['content']), $stickyContainment->supportCss($file['content'])) as $supportCss) {
                if ('' !== $supportCss) {
                    $css[] = $supportCss;
                }
            }
        }
        $css[] = $accommodation->splitUtilityCss($stylesheets, $pageMarkup);
        $content = trim(implode("\n", $css));
        if ('' === $content) {
            return null;
        }

        $content .= "\n";
        $hash = hash('sha256', $content);
        $path = 'assets/css/engine-support-after-author-' . substr($hash, 0, 16) . '.css';
        return array(
            'source' => 'engine-support',
            'path' => $path,
            'target_path' => $path,
            'kind' => 'css',
            'role' => 'stylesheet',
            'stylesheet_placement' => 'after-author',
            'stylesheet_target' => 'both',
            'mime_type' => 'text/css',
            'media_type' => 'text/css',
            'bytes' => strlen($content),
            'encoding' => 'utf-8',
            'binary' => false,
            'content' => $content,
            'hash' => $hash,
            'source_hash' => $hash,
        );
    }
}
