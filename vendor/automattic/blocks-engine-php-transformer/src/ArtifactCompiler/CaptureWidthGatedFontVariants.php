<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

/**
 * Completes a capture's width-gated font variant on every document that
 * links the stylesheet it belongs to.
 *
 * A font service can answer one stylesheet URL with different faces per
 * device. The capture keeps the device response as a sibling stylesheet whose
 * font URLs carry {@see CaptureEvidence::WIDTH_GATED_FONT_SOURCE}, and gates it
 * in with a `<style>` placed right after the document's `<link>` to the
 * default response: `@import url(variant) (max-width:…)` plus the device's
 * root font declarations. Which faces render is a property of that stylesheet
 * URL, not of the route, so every document linking the default response
 * renders the device faces at that width. A document the capture left without
 * the gate would otherwise render the default faces at the device width while
 * its device reference shows the gated ones.
 *
 * Only an unambiguous gate is completed: every document that gates the link
 * gates it with the same element, and its import target is a stylesheet of
 * the artifact that carries the capture's width-gated font marker.
 */
final class CaptureWidthGatedFontVariants
{
    /**
     * @param array<int,array<string,mixed>> $files
     * @param callable(array<string,mixed>,string):string $content Reads a file's text payload.
     * @return array<int,array<string,mixed>>
     */
    public static function complete(array $files, callable $content): array
    {
        $paths = array();
        $texts = array();
        foreach ($files as $index => $file) {
            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            if ('' === $path) continue;
            $paths[$path] = $index;
            if (preg_match('/\.(?:html?|css)$/i', $path)) $texts[$index] = $content($file, $path);
        }

        /** @var array<string,array<string,true>> $gates Gate elements by linked stylesheet path. */
        $gates = array();
        /** @var array<int,array<string,int>> $ungated Link end offsets by document index and linked stylesheet path. */
        $ungated = array();
        foreach ($texts as $index => $html) {
            $documentPath = ArtifactPath::safeRelativePath((string) $files[$index]['path']);
            if (!preg_match('/\.html?$/i', $documentPath) || false === stripos($html, '<link')) continue;
            $styles = array();
            foreach (StyleTagScanner::scan($html) as $style) $styles[$style['offset']] = $style;
            foreach (StyleTagScanner::scanLinks($html) as $link) {
                if (!StyleTagScanner::isStylesheetRel(HtmlTagScanner::attribute($link['tag'], 'rel'))) continue;
                $linked = ArtifactPath::linkedFilePath(HtmlTagScanner::attribute($link['tag'], 'href'), $documentPath, $files);
                if (!isset($paths[$linked])) continue;
                $end = $link['offset'] + strlen($link['tag']);
                $next = $end + strspn($html, " \t\r\n", $end);
                $style = $styles[$next] ?? null;
                $gate = null === $style ? null : self::gate($html, $style, $documentPath, $files, $paths, $texts);
                if (null === $gate) {
                    $ungated[$index][$linked] ??= $end;
                    continue;
                }
                $gates[$linked][$gate] = true;
            }
        }

        foreach ($ungated as $index => $links) {
            $insertions = array();
            foreach ($links as $linked => $end) {
                if (1 !== count($gates[$linked] ?? array())) continue;
                $insertions[$end] = (string) array_key_first($gates[$linked]);
            }
            if (array() === $insertions) continue;
            krsort($insertions);
            $html = $texts[$index];
            foreach ($insertions as $end => $gate) $html = substr($html, 0, $end) . $gate . substr($html, $end);
            $files[$index] = ArtifactNormalizer::withTextPayload($files[$index], $html);
        }

        return $files;
    }

    /**
     * The `<style>` element when it gates in a width-gated font variant.
     *
     * @param array{attributes:string,content:string,offset:int,end_offset:int} $style
     * @param array<int,array<string,mixed>> $files
     * @param array<string,int> $paths
     * @param array<int,string> $texts
     */
    private static function gate(string $html, array $style, string $documentPath, array $files, array $paths, array $texts): ?string
    {
        if (!preg_match('/^\s*@import\s+url\(\s*(["\']?)([^"\'()\s]+)\1\s*\)\s*\([^;{}]+\)\s*;/i', $style['content'], $import)) return null;
        $variant = ArtifactPath::linkedFilePath($import[2], $documentPath, $files);
        $variantText = $texts[$paths[$variant] ?? -1] ?? '';
        if (!str_contains($variantText, CaptureEvidence::WIDTH_GATED_FONT_SOURCE)) return null;
        return substr($html, $style['offset'], $style['end_offset'] - $style['offset']);
    }
}
