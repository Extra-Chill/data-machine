<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

/** Replaces author CSS in the two places a normalized artifact holds it: stylesheet files and style elements. */
final class AuthorStylesheetFiles
{
    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public static function withContent(array $file, string $css): array
    {
        $file['content'] = $css;
        // An inline sheet is addressed by its bytes, as normalization addresses it.
        if (str_starts_with((string) ($file['path'] ?? ''), 'inline/')) {
            $file['path'] = 'inline/' . hash('sha256', ($file['intent'] ?? '') . "\0" . ($file['type'] ?? '') . "\0" . $css) . '.' . ($file['kind'] ?? 'css');
        }
        return $file;
    }

    /**
     * `$html` with each non-empty CSS style element's text replaced, every other byte kept.
     *
     * @param callable(string, int): string $rewrite Receives the CSS and the element's 1-based stylesheet index.
     */
    public static function withStyleElements(string $html, callable $rewrite): string
    {
        $position = 0;
        $splices = array();
        foreach (StyleTagScanner::scan($html) as $style) {
            if ('' === trim($style['content']) || !StyleTagScanner::isCssType(StyleTagScanner::attribute($style['attributes'], 'type'))) continue;
            $css = $rewrite($style['content'], ++$position);
            if ($css === $style['content']) continue;
            // The raw text ends where the closing tag opens.
            $start = $style['offset'] + (int) strrpos(substr($html, $style['offset'], $style['end_offset'] - $style['offset']), '</') - strlen($style['content']);
            $splices[] = array($start, strlen($style['content']), $css);
        }
        foreach (array_reverse($splices) as [$start, $length, $css]) $html = substr_replace($html, $css, $start, $length);
        return $html;
    }
}
