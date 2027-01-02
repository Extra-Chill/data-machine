<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;

/**
 * Spells a relative `<iframe src>` that names a captured page as the absolute
 * address a browser resolves it to.
 *
 * Conversion keeps absolute frames only, since a relative address on its own
 * does not say which document it shows. The absolute form lowers to a frame
 * embed and the site plan resolves it to the page's route. Every other frame
 * address stays as authored.
 */
final class CapturedFrameSources
{
    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    public static function project(array $files, string $sourceUrl): array
    {
        if ('' === $sourceUrl) return $files;
        $links = $receiptRoutes = null;
        foreach ($files as $index => $file) {
            $html = $file['content'] ?? null;
            if ('html' !== ($file['kind'] ?? null) || !is_string($html) || false === stripos($html, '<iframe') || ArtifactInput::isBlockMarkup($html)) continue;
            $base = null;
            foreach (array_reverse(HtmlTagScanner::scan($html, 'iframe')) as $tag) {
                $attributes = HtmlTagScanner::attributes($tag['tag']);
                $source = trim($attributes['src'] ?? '');
                // An inline document replaces the address, and a fragment names the framing page itself.
                if (isset($attributes[CaptureEvidence::EMBEDDED_DOCUMENT]) || isset($attributes['srcdoc']) || !self::isRelative($source)) continue;
                $links ??= RewrittenHrefSelectors::links($files, $sourceUrl);
                if (null === $links) return $files;
                $path = (string) $file['path'];
                $receiptRoutes ??= CaptureReceiptRoutes::forFiles($files, CaptureReceiptReport::read($files) ?? array());
                $base ??= self::baseUrl($html, $receiptRoutes->sourceUrl($path) ?: (string) $links->documentUrl($path));
                $absolute = self::resolve($source, $base);
                if (null === $absolute || null === $links->reference($absolute, $path)) continue;
                $html = substr_replace($html, self::withSource($tag['tag'], $absolute), $tag['offset'], strlen($tag['tag']));
            }
            $files[$index]['content'] = $html;
        }
        return $files;
    }

    private static function isRelative(string $url): bool
    {
        return '' !== $url && '#' !== $url[0] && !preg_match('~^[a-z][a-z0-9+.-]*:|[\x00-\x1f\x7f\\\\]~i', $url);
    }

    /** The address relative URLs in the document resolve against: its own, unless a `<base href>` moves it. */
    private static function baseUrl(string $html, string $documentUrl): string
    {
        foreach (HtmlTagScanner::scan($html, 'base') as $tag) {
            $href = HtmlTagScanner::attributes($tag['tag'])['href'] ?? null;
            if (null === $href) continue;
            $href = trim($href);
            return self::isRelative($href) ? (string) self::resolve($href, $documentUrl) : ('' === $href || '#' === $href[0] ? $documentUrl : $href);
        }
        return $documentUrl;
    }

    /** Resolve a relative reference as a browser does, or null without an absolute http(s) base. */
    private static function resolve(string $reference, string $base): ?string
    {
        if ('' === RouteLinks::origin($base) || !preg_match('~^([a-z][a-z0-9+.-]*:)(//[^/?#]*)([^?#]*)~i', $base, $parts)) return null;
        if (str_starts_with($reference, '//')) return $parts[1] . $reference;
        $length = strcspn($reference, '?#');
        $path = substr($reference, 0, $length);
        $suffix = substr($reference, $length);
        $basePath = '' === $parts[3] ? '/' : $parts[3];
        if ('' === $path) return $parts[1] . $parts[2] . $basePath . $suffix;
        if ('/' !== $path[0]) $path = substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $path;
        $segments = array();
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ('..' === $segment) array_pop($segments);
            elseif ('.' !== $segment) $segments[] = $segment;
        }
        // A trailing dot segment names a directory.
        if (preg_match('~/\.{1,2}$~', $path)) $segments[] = '';
        return $parts[1] . $parts[2] . '/' . implode('/', $segments) . $suffix;
    }

    private static function withSource(string $tag, string $url): string
    {
        // Quoted values are consumed first, so `src=` inside one is skipped.
        $done = false;
        return (string) preg_replace_callback('/(\ssrc\s*=\s*)(?:"[^"]*"|\'[^\']*\'|[^\s>"\']+)|"[^"]*"|\'[^\']*\'/i', static function (array $match) use ($url, &$done): string {
            if ($done || !isset($match[1])) return $match[0];
            $done = true;
            return $match[1] . '"' . htmlspecialchars($url, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
        }, $tag);
    }
}
