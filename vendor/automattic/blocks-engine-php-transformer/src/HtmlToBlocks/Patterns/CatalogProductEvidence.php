<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Path\SourceBasePath;

/**
 * Product identities a caller declared in its `generic/products/v1` catalog,
 * read as evidence that a link names a product the source sells.
 *
 * A link names a declared product when its route equals a row's
 * `source_route` (or `url` path), compared case-insensitively without a
 * trailing `/`, `/index.html` or `.html`. A relative link, or a row without a
 * route, falls back to the row's slug: the link's last route segment. The
 * catalog is provider neutral; no platform path vocabulary is assumed.
 */
final class CatalogProductEvidence
{
    /** Rows read from a catalog; a catalog beyond this is matched on its first rows. */
    private const MAX_ROWS = 5000;

    /**
     * @param array<string, true> $routes Normalized declared routes.
     * @param array<string, true> $slugs  Slugs of rows without a route.
     * @param array<string, true> $routeSlugs Last segments of declared routes.
     */
    private function __construct(
        private readonly array $routes,
        private readonly array $slugs,
        private readonly array $routeSlugs
    ) {
    }

    /**
     * The transform option carrying the evidence: a list of `{slug, route}`, plus
     * `local_route` when the source's base path is not part of captured links.
     *
     * @param array<int, array<string, mixed>> $declarations Runtime declarations.
     * @param string $sourceUrl The captured site's URL, or an empty string.
     * @return list<array{slug?: string, route?: string, local_route?: string}>
     */
    public static function optionFromRuntimeDeclarations(array $declarations, string $sourceUrl = ''): array
    {
        $basePath = new SourceBasePath($sourceUrl);
        $rows = array();
        foreach ($declarations as $declaration) {
            if (!is_array($declaration) || 'entity_collection' !== ($declaration['kind'] ?? null) || 'products' !== ($declaration['type'] ?? null) || 'generic/products/v1' !== ($declaration['payload']['schema'] ?? null)) continue;
            foreach (is_array($declaration['payload']['entities'] ?? null) ? $declaration['payload']['entities'] : array() as $entity) {
                if (!is_array($entity) || count($rows) >= self::MAX_ROWS) continue;
                $route = $entity['source_route'] ?? $entity['url'] ?? null;
                $row = array_filter(array(
                    'slug' => is_string($entity['slug'] ?? null) ? $entity['slug'] : '',
                    'route' => is_string($route) ? $route : '',
                ), static fn (string $value): bool => '' !== trim($value));
                if (isset($row['route']) && $row['route'] !== ($local = $basePath->localUrl($row['route']))) $row['local_route'] = $local;
                if (array() !== $row) $rows[] = $row;
            }
        }
        return $rows;
    }

    public static function fromOption(mixed $option): ?self
    {
        if (!is_array($option)) return null;
        $routes = array();
        $slugs = array();
        $routeSlugs = array();
        foreach (array_slice($option, 0, self::MAX_ROWS) as $row) {
            if (!is_array($row)) continue;
            $route = is_string($row['route'] ?? null) ? self::route($row['route']) : null;
            if (null !== $route) {
                $routes[$route] = true;
                $local = is_string($row['local_route'] ?? null) ? self::route($row['local_route']) : null;
                if (null !== $local) $routes[$local] = true;
                $routeSlugs[basename($route)] = true;
                continue;
            }
            $slug = is_string($row['slug'] ?? null) ? strtolower(rawurldecode(trim($row['slug']))) : '';
            if ('' !== $slug && !str_contains($slug, '/')) $slugs[$slug] = true;
        }
        return array() === $routes && array() === $slugs ? null : new self($routes, $slugs, $routeSlugs);
    }

    /** Whether a link's href names a declared product. */
    public function namesProduct(string $href): bool
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $route = self::route($href);
        if (null === $route) return false;
        $last = basename($route);
        if (isset($this->slugs[$last])) return true;
        // A document-relative link cannot be compared by route; its last segment can.
        $relative = !str_starts_with((string) parse_url($href, PHP_URL_PATH), '/') && null === parse_url($href, PHP_URL_HOST);
        return $relative ? isset($this->routeSlugs[$last]) : isset($this->routes[$route]);
    }

    /** Lowercased, decoded path without dot segments, `index.html`, `.html` or end slashes. */
    private static function route(string $url): ?string
    {
        if ('' === $url || preg_match('/^(?:#|javascript:|mailto:|tel:|data:)/i', $url)) return null;
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path)) return null;
        $parts = array();
        foreach (explode('/', strtolower(rawurldecode($path))) as $part) {
            if ('' !== $part && '.' !== $part && '..' !== $part) $parts[] = $part;
        }
        $route = (string) preg_replace('~(?:^|/)index\.(?:html?|php)$~', '', implode('/', $parts));
        $route = (string) preg_replace('~\.(?:html?|php)$~', '', $route);
        return '' === $route ? null : $route;
    }
}
