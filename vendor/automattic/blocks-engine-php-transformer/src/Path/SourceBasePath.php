<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Path;

/**
 * The path a source site is deployed under (`https://host.example/shop/`).
 *
 * Captured pages are stored, and routed, without it. Product data still spells
 * the source's own URLs, so those have to lose it before they are compared
 * with a page route.
 */
final class SourceBasePath
{
    /** Lowercase host without `www.`, plus any explicit port. */
    private readonly string $host;
    /** @var list<string> Decoded base path segments; empty for a site at its domain root. */
    private readonly array $segments;
    /** @var array<string,true> Captured documents as decoded routes. */
    private readonly array $pages;

    /** @param list<string> $pagePaths Captured document paths relative to the entrypoint directory. */
    public function __construct(string $sourceUrl = '', array $pagePaths = array())
    {
        $this->host = self::host($sourceUrl);
        $this->segments = '' === $this->host ? array() : array_map(rawurldecode(...), self::split((string) parse_url($sourceUrl, PHP_URL_PATH)));
        $this->pages = array() === $this->segments ? array() : array_fill_keys(array_map(self::pageKey(...), $pagePaths), true);
    }

    /**
     * The URL as the captured site routes it: `https://host.example/shop/a` and
     * `/shop/a` are `/a`. An absolute URL of another site, or of this host
     * outside the base path, keeps its host as the first segment, so it equals
     * no page route. Other links, already local or document-relative, and every
     * URL of a site without a base path are returned unchanged.
     */
    public function localUrl(string $url): string
    {
        if (array() === $this->segments) return $url;
        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? $path : '';
        $absolute = null !== parse_url($url, PHP_URL_HOST);
        if (!$absolute && !str_starts_with($path, '/')) return $url;
        $elsewhere = '/' . self::host($url) . '/' . ltrim($path, '/');
        if ($absolute && self::host($url) !== $this->host) return $elsewhere;
        $segments = self::split($path);
        $count = count($this->segments);
        if (array_map(rawurldecode(...), array_slice($segments, 0, $count)) === $this->segments) {
            // A capture that includes the domain root keeps the full path.
            return isset($this->pages[self::pageKey($path)]) ? $path : '/' . implode('/', array_slice($segments, $count));
        }
        return $absolute && !isset($this->pages[implode('/', $this->segments)]) ? $elsewhere : $url;
    }

    private static function host(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) return '';
        return (string) preg_replace('/^www\./', '', strtolower($parts['host'])) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /** @return list<string> */
    private static function split(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $segment): bool => '' !== $segment));
    }

    private static function pageKey(string $path): string
    {
        $path = implode('/', array_map(rawurldecode(...), self::split($path)));
        return (string) preg_replace('~(?:(?:^|/)index)?\.html?$~i', '', $path);
    }
}
