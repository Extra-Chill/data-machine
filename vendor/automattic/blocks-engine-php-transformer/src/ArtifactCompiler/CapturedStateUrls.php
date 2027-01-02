<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;

/** Browser state fragments use live URLs; artifact documents use capture paths. */
final class CapturedStateUrls
{
    /**
     * The paths of the pages a capture holds, or null when no receipt lists its
     * pages. A document the receipt leaves out is still a page a link can name.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, true>|null
     */
    public static function capturedPages(array $files): ?array
    {
        $receipt = CaptureReceiptReport::read($files) ?? array();
        $pages = $listed = array();
        foreach (ArrayField::array($receipt, 'routes') as $route) {
            if (!is_array($route) || !is_string($route['url'] ?? null)) continue;
            $pages[self::path($route['url'])] = true;
            if (is_string($route['path'] ?? null)) $listed[$route['path']] = true;
        }
        if (array() === $pages) return null;
        $root = (is_string($receipt['websiteRoot'] ?? null) ? $receipt['websiteRoot'] : 'website') . '/';
        foreach ($files as $file) {
            $path = $file['path'] ?? null;
            if (!is_string($path) || !preg_match('/\.html?$/i', $path) || isset($listed[$path]) || isset($listed[$root . $path])) continue;
            $path = str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
            $pages[$path] = $pages[preg_replace('~(?:(?:^|/)index)?\.html?$~i', '', $path)] = true;
        }
        return $pages;
    }

    /** Rebase only HTML evidence, never selectors, identities, or the source URL. */
    public static function rebase(array $evidence, string $sourceUrl): array
    {
        foreach ($evidence as $key => $value) {
            if (is_array($value)) {
                $evidence[$key] = self::rebase($value, $sourceUrl);
            } elseif (is_string($key) && is_string($value) && str_ends_with(strtolower($key), 'html')) {
                $html = self::html($value, $sourceUrl);
                // Preserve byte-length validation: only adjust a corroborated size.
                if (($evidence[$key . 'Bytes'] ?? null) === strlen($value)) {
                    $evidence[$key . 'Bytes'] = strlen($html);
                }
                $evidence[$key] = $html;
            }
        }
        return $evidence;
    }

    /**
     * A link to a page the capture left out keeps its live URL, as it does in
     * page markup: as a local path it would name nothing on the imported site.
     * A link to a file is no page link and is rebased like any other asset.
     *
     * @param array<string, true>|null $capturedPages {@see self::capturedPages()}
     */
    public static function html(string $html, string $sourceUrl, ?array $capturedPages = null): string
    {
        $source = parse_url($sourceUrl);
        if (!is_array($source) || !isset($source['scheme'], $source['host'])) return $html;
        // Match complete tags so text and other attribute values are not URLs.
        return preg_replace_callback('/<[a-z][^>"\']*(?:(?:"[^"]*"|\'[^\']*\')[^>"\']*)*>/i', static function (array $tag) use ($source, $capturedPages): string {
            $link = null !== $capturedPages && 1 === preg_match('/^<a(?:rea)?\s/i', $tag[0]);
            return preg_replace_callback('/(\s(?:href|action|src)\s*=\s*)(["\'])(.*?)\2|"[^"]*"|\'[^\']*\'/is', static function (array $attribute) use ($source, $capturedPages, $link): string {
                if (!isset($attribute[3])) return $attribute[0];
                $url = html_entity_decode($attribute[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $target = parse_url($url);
                if (!is_array($target) || !isset($target['scheme'], $target['host'])
                    || strtolower($source['scheme']) !== strtolower($target['scheme'])
                    || strtolower($source['host']) !== strtolower($target['host'])
                    || self::port($source) !== self::port($target)
                    || isset($target['user']) || isset($target['pass'])) return $attribute[0];
                if ($link && !isset($capturedPages[self::path($url)]) && !preg_match('/\.(?!html?$)[a-z0-9]+$/i', self::path($url))) return $attribute[0];
                // Remove only the authority, retaining authored path/query/fragment bytes.
                $path = preg_replace('~^[a-z][a-z0-9+.-]*://[^/?#]*~i', '', $attribute[3]) ?? $attribute[3];
                if ('' === $path || '/' !== $path[0]) $path = '/' . $path;
                return $attribute[1] . $attribute[2] . $path . $attribute[2];
            }, $tag[0]) ?? $tag[0];
        }, $html) ?? $html;
    }

    private static function path(string $url): string
    {
        return trim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/');
    }

    private static function port(array $url): ?int
    {
        return $url['port'] ?? match (strtolower($url['scheme'])) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }
}
