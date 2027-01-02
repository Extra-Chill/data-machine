<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Path;

final class ArtifactPath
{
    /** The directory component using only `/` as a separator, like PHP on POSIX. */
    public static function directory(string $path): string
    {
        if ( '' === $path ) {
            return '';
        }
        $trimmed = rtrim($path, '/');
        $separator = strrpos($trimmed, '/');
        if ( false === $separator ) {
            return str_starts_with($path, '/') ? '/' : '.';
        }

        $directory = rtrim(substr($trimmed, 0, $separator), '/');
        return '' === $directory ? '/' : $directory;
    }

    /** The final component (including any extension), using only `/` as a separator. */
    public static function filename(string $path): string
    {
        $path = rtrim($path, '/');
        $separator = strrpos($path, '/');
        return false === $separator ? $path : substr($path, $separator + 1);
    }

    /**
     * Whether an href names $document, the page being compiled. Client
     * routers (a React Router NavLink, for one) often mark the current item
     * only through utility classes, with no aria-current or active/current
     * token; the link targeting its own page is then the only current signal.
     *
     * Site-rooted hrefs (`/about/index.html`) resolve against the artifact's
     * entry root, the single leading segment of the source path.
     *
     * A link with a fragment names a section, not the page: shared chrome
     * linking to `/index.html#services` must compile the same on the route
     * holding that section as on every other route.
     */
    public static function targetsDocument(string $href, string $document): bool
    {
        $href = trim($href);
        if ( self::namesSection($href) ) {
            return false;
        }
        $href = self::stripQueryAndFragment($href);
        if ( '' === $href || ! str_contains($document, '.') || 1 === preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $href) ) {
            return false;
        }
        $rooted = str_starts_with($href, '/');
        $path = self::resolveRelativePath($rooted ? ltrim($href, '/') : $href, $rooted ? '' : $document);
        if ( '' === $path && ! ($rooted || str_ends_with($href, '/')) ) {
            return false;
        }
        $candidates = '' === $path || str_ends_with($href, '/')
            ? array( ltrim($path . '/index.html', '/') )
            : array( $path, $path . '/index.html', $path . '.html' );
        $slash = strpos($document, '/');
        $withinEntryRoot = false === $slash ? '' : substr($document, $slash + 1);
        foreach ( $candidates as $candidate ) {
            if ( $document === $candidate || ($rooted && $withinEntryRoot === $candidate && ! str_contains(substr($document, 0, (int) $slash), '/')) ) {
                return true;
            }
        }

        return false;
    }

    public static function safeRelativePath(string $path): string
    {
        $path = self::cleanInput($path);
        if ( '' === $path || 1 !== preg_match('//u', $path) || str_starts_with($path, '/') || (bool) preg_match('#^[A-Za-z]:/#', $path) ) {
            return '';
        }

        $parts = array();
        foreach ( explode('/', $path) as $part ) {
            if ( '' === $part || '.' === $part ) {
                continue;
            }
            if ( '..' === $part ) {
                return '';
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    public static function resolveRelativePath(string $reference, string $sourcePath = '', bool $sanitizeSegments = false): string
    {
        $reference = self::stripQueryAndFragment($reference);
        $reference = self::cleanInput($reference);
        if ( '' === $reference || self::isAbsoluteReference($reference) ) {
            return '';
        }

        $base = '' === $sourcePath || ! str_contains($sourcePath, '/') ? '' : self::directory($sourcePath) . '/';
        $parts = array();
        foreach ( explode('/', $base . $reference) as $part ) {
            $part = self::decodePathSegment($part);
            if ( str_contains($part, '/') || str_contains($part, '\\') || (bool) preg_match('/%(?:2f|5c)/i', $part) ) {
                return '';
            }
            if ( '' === $part || '.' === $part ) {
                continue;
            }
            if ( '..' === $part ) {
                if ( array() === $parts ) {
                    return '';
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $sanitizeSegments ? (preg_replace('/[^A-Za-z0-9._-]/', '-', $part) ?? '') : $part;
        }

        return self::safeRelativePath(implode('/', $parts));
    }

    /**
     * The site route an href points at: its path with a trailing index file and
     * extension dropped and no trailing slash. The bare root stays `/`, and an
     * href without a path yields ''.
     */
    public static function routePath(string $href): string
    {
        $path = (string) (parse_url($href, PHP_URL_PATH) ?: '');
        if ( '' === $path ) {
            return '';
        }
        $path = '/' . ltrim($path, '/');
        $path = preg_replace('#/index\.[A-Za-z0-9]+$#', '/', $path) ?? $path;
        $path = preg_replace('/\.[A-Za-z0-9]+$/', '', $path) ?? $path;
        if ( '/' !== $path ) {
            $path = rtrim($path, '/');
        }

        return '' === $path ? '/' : $path;
    }

    /**
     * A link with a fragment names a section, not the page: shared chrome
     * linking to `/index.html#services` is not the served page's current item,
     * on the route holding that section or on any other.
     */
    public static function namesSection(string $href): bool
    {
        $href = trim($href);
        $hash = strpos($href, '#');
        return false !== $hash && '' !== trim(substr($href, $hash + 1));
    }

    public static function stripQueryAndFragment(string $reference): string
    {
        return strtok($reference, '?#') ?: '';
    }

    /**
     * A root-relative reference resolved against the artifact: an exact path,
     * else the path ending in it that shares the most leading directories
     * with the referring document (a capture rooted under `website/`).
     *
     * @param array<string, true> $paths
     */
    public static function artifactRootRelativePath(string $reference, string $sourcePath, array $paths): string
    {
        // Root-relative URLs need the same segment decoding and traversal checks
        // as document-relative references, before exact or suffix lookup.
        $relative = self::resolveRelativePath(ltrim($reference, '/'));
        if ( '' === $relative || isset($paths[$relative]) ) {
            return $relative;
        }

        $sourceSegments = explode('/', self::directory($sourcePath));
        $matches = array();
        foreach ( array_keys($paths) as $path ) {
            if ( ! str_ends_with($path, '/' . $relative) ) {
                continue;
            }
            $candidateSegments = explode('/', self::directory($path));
            $common = 0;
            while ( isset($sourceSegments[$common], $candidateSegments[$common]) && $sourceSegments[$common] === $candidateSegments[$common] ) {
                ++$common;
            }
            $matches[] = array( 'path' => $path, 'common' => $common );
        }
        usort($matches, static fn (array $left, array $right): int => $right['common'] <=> $left['common'] ?: strcmp($left['path'], $right['path']));

        return isset($matches[0]) && $matches[0]['common'] > 0 ? (string) $matches[0]['path'] : $relative;
    }

    /**
     * The artifact path a document's link (stylesheet, import) names, with
     * query and fragment removed.
     *
     * @param array<string, true> $paths
     */
    public static function resolveLinkedPath(string $href, string $sourcePath, array $paths): string
    {
        $href = (string) preg_replace('/[?#].*$/', '', $href);
        if ( ! str_starts_with($href, '/') ) {
            return self::resolveRelativePath($href, $sourcePath);
        }

        return self::artifactRootRelativePath($href, $sourcePath, $paths);
    }

    private static function cleanInput(string $path): string
    {
        return str_replace('\\', '/', trim($path));
    }

    private static function decodePathSegment(string $segment): string
    {
        $decoded = rawurldecode($segment);
        if ( 1 === preg_match('//u', $decoded) ) {
            return $decoded;
        }

        // Retain malformed byte escapes as ASCII provenance rather than creating
        // an invalid UTF-8 path that cannot be canonically serialized.
        return preg_replace_callback('/%([0-9a-f]{2})/i', static fn (array $match): string => '%' . strtoupper($match[1]), $segment) ?? $segment;
    }

    public static function isAbsoluteReference(string $path): bool
    {
        return str_starts_with($path, '/') || (bool) preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $path);
    }

    /** A lowercase artifact key: each run of characters outside `a-z0-9_-` becomes one dash. */
    public static function sanitizeKey(string $key): string
    {
        return preg_replace('/[^a-z0-9_-]+/', '-', strtolower(trim($key))) ?? '';
    }

    /** The post slug a source document's path names; the entry document's index is `home`. */
    public static function slug(string $path, string $entryPath = ''): string
    {
        $base = preg_replace('/\.[A-Za-z0-9]+$/', '', self::filename($path));
        $base = '' === $base || null === $base ? 'document' : $base;
        // Underscores stay: WordPress keeps them in post slugs, so a source URL
        // with one must not move onto a dashed spelling after the import.
        $slug = self::sanitizeKey(str_replace('.', '-', $base));
        if ( 'index' === $slug && '' !== $entryPath && $path === $entryPath ) {
            return 'home';
        }

        return $slug;
    }

    /** The title a source path names: an `index.html`/`home.html` is titled by its directory, any other file by its slug. */
    public static function title(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $base = self::filename($normalized);
        if ( preg_match('/^index\.html?$/i', $base) || 0 === strcasecmp($base, 'home.html') ) {
            $parent = self::filename(self::directory($normalized));
            if ( '' !== $parent && '.' !== $parent ) {
                return ucwords(str_replace(array( '-', '_' ), ' ', $parent));
            }
        }

        return ucwords(str_replace(array( '-', '_' ), ' ', self::slug($path)));
    }

    /**
     * The artifact file an href points at from a source document, resolved
     * against the artifact's file paths.
     *
     * @param array<int, array<string, mixed>> $files
     */
    public static function linkedFilePath(string $href, string $sourcePath, array $files = array()): string
    {
        return self::resolveLinkedPath($href, $sourcePath, array_fill_keys(array_column($files, 'path'), true));
    }
}
