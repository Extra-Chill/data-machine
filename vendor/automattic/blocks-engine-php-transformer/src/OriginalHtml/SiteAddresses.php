<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\CssUrlRewriter;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;

/**
 * Where every source file ends up, and the rewriting of addresses to match.
 *
 * An address is only changed when it names a file of the site. Everything else,
 * including addresses of missing files, stays as the source wrote it.
 */
final class SiteAddresses
{
    /** Tags with quoted values; possessive so large inline images cannot exhaust the matcher. */
    private const TAG = '~<[a-zA-Z](?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~';
    private const ADDRESS_ATTRIBUTE = '~(\s(?:href|src|poster|action|formaction|data-[\w-]+|content|xlink:href)=)(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'>=<`]++))~i';

    /** @var array<string,true> */
    private array $assetIndex;
    /** Folders with files of the site. @var array<string,true> */
    private array $folders;
    private int $longestFolder;

    /**
     * @param array<string,string> $pages     Page file => its address, such as `/about/`.
     * @param list<string>         $assets    Every other file.
     * @param string               $assetBase Address of the folder the assets are written to, with a trailing slash.
     */
    public function __construct(private readonly array $pages, private readonly array $assets, public readonly string $assetBase)
    {
        $this->assetIndex = array_fill_keys($assets, true);
        $this->folders = array_diff_key(array_fill_keys(array_map(self::directory(...), $assets), true), array('' => true));
        $this->longestFolder = max(array(0, ...array_map(static fn(string|int $folder): int => strlen((string) $folder), array_keys($this->folders))));
    }

    /**
     * @param string $address As written.
     * @param string $from    The file it is written in.
     * @param bool   $isLink  Whether the value is an address for certain. A `data-` value may be any word, so
     *                        there only the full name of a file counts.
     */
    public function resolve(string $address, string $from, bool $isLink = true): string
    {
        $trimmed = Whitespace::trim($address);
        if ('' === $trimmed || preg_match('~^(?:#|[a-z][a-z0-9+.-]*:|//)~i', $trimmed)) return $address;
        $cut = strcspn($trimmed, '?#');
        $path = substr($trimmed, 0, $cut);
        $rest = substr($trimmed, $cut);
        $decoded = rawurldecode($path);
        if (!mb_check_encoding($decoded, 'UTF-8')) return $address;
        $file = self::normalize((str_starts_with($decoded, '/') ? '' : self::directory($from)) . '/' . $decoded);
        if (null === $file) return $address;
        if (!$isLink) {
            if ('' === $path || '' === $file) return $address;
            if (isset($this->pages[$file])) return $this->pages[$file] . $rest;

            return isset($this->assetIndex[$file]) ? $this->asset($file) . $rest : $address;
        }
        if ('' === $path) $file = $from;
        foreach ('' === $file ? array('index.html', 'index.htm') : array($file, $file . '/index.html', $file . '.html', $file . '/index.htm', $file . '.htm') as $candidate) {
            if (isset($this->pages[$candidate])) return $this->pages[$candidate] . $rest;
        }

        return isset($this->assetIndex[$file]) ? $this->asset($file) . $rest : $address;
    }

    /** Whether an attribute of this name always holds an address. */
    public static function isLink(string $attribute): bool
    {
        return !str_starts_with($attribute, 'data-') && 'content' !== $attribute;
    }

    public function asset(string $file): string
    {
        return $this->assetBase . str_replace('%2F', '/', rawurlencode($file));
    }

    /** The file an address made by asset() stands for, or null for any other address. */
    public function assetFile(string $address): ?string
    {
        if (!str_starts_with($address, $this->assetBase)) return null;
        $file = rawurldecode(substr($address, strlen($this->assetBase), strcspn($address, '?#') - strlen($this->assetBase)));

        return isset($this->assetIndex[$file]) ? $file : null;
    }

    public function srcset(string $value, string $from): string
    {
        return SrcsetParser::rewrite($value, fn(string $url): string => $this->resolve($url, $from));
    }

    /** `url()` values of a style attribute or of a style element. */
    public function css(string $css, string $from): string
    {
        return CssUrlRewriter::rewrite($css, fn(string $address): string => $this->resolve($address, $from));
    }

    /**
     * A stylesheet file keeps its place among the assets, so only addresses from
     * the site's root need changing.
     */
    public function stylesheetFile(string $css, string $from): string
    {
        $css = CssUrlRewriter::rewrite($css, fn(string $address): string => preg_match('~^/(?!/)~', $address) ? $this->resolve($address, $from) : $address);

        return (string) (preg_replace_callback('~(@import\s+)([\'"])(/(?!/)[^\'"]+)\2~', fn(array $match): string => $match[1] . $match[2] . $this->resolve($match[3], $from) . $match[2], $css) ?? $css);
    }

    /** Every address inside the tags of a piece of markup; the text between them is left alone. */
    public function markup(string $html, string $from): string
    {
        return (string) (preg_replace_callback(self::TAG, function (array $match) use ($from): string {
            $tag = (string) preg_replace_callback(self::ADDRESS_ATTRIBUTE, function (array $attribute) use ($from): string {
                $isLink = self::isLink(strtolower(substr(Whitespace::trim($attribute[1]), 0, -1)));
                if (isset($attribute[4])) {
                    $resolved = $this->resolve($attribute[4], $from, $isLink);

                    return $attribute[1] . ($resolved === $attribute[4] ? $resolved : '"' . $resolved . '"');
                }
                $quote = isset($attribute[3]) ? "'" : '"';

                return $attribute[1] . $quote . $this->resolve($attribute[3] ?? $attribute[2], $from, $isLink) . $quote;
            }, $match[0], -1, $count, PREG_UNMATCHED_AS_NULL);
            $tag = (string) preg_replace_callback('~(\s(?:srcset|imagesrcset)=)(?:"([^"]*+)"|\'([^\']*+)\')~i', function (array $attribute) use ($from): string {
                $quote = isset($attribute[3]) ? "'" : '"';

                return $attribute[1] . $quote . $this->srcset($attribute[3] ?? $attribute[2], $from) . $quote;
            }, $tag, -1, $count, PREG_UNMATCHED_AS_NULL);

            return false !== stripos($tag, 'url(') ? $this->css($tag, $from) : $tag;
        }, $html) ?? $html);
    }

    /**
     * Addresses a script writes as whole strings, such as `"images/a.webp"` or `'about.html#map'`, or in a `url()`.
     *
     * @param string $folder The folder of the page the script runs on, from where a browser reads them. What is not
     *                       there is looked for from the site's root.
     */
    public function script(string $script, string $folder = ''): string
    {
        return preg_replace_callback('~(["\'`]|\burl\(\s*+)((?:[^"\'`?#uU]++|(?!\burl\()[uU])++)~i', fn(array $match): string => $match[1] . ($this->written($match[2], $folder) ?? $this->written($match[2], '') ?? $match[2]), $script) ?? $script;
    }

    /** The address of what a script's string starts with, a page, a file or a folder with files, or null for any other words. */
    private function written(string $words, string $folder): ?string
    {
        if (str_starts_with($words, '/')) list($words, $folder) = array(substr($words, 1), '');
        for (; preg_match('~^\.{1,2}/~', $words, $up); $words = substr($words, strlen($up[0]))) if ('../' === $up[0]) $folder = self::directory($folder);
        $from = '' === $folder ? '' : $folder . '/';
        if (isset($this->pages[$from . $words])) return $this->pages[$from . $words];
        // A folder may hold pages as well, which are not files of the theme.
        if (preg_match('/\.html?$/i', $words)) return null;
        // A script file next to the pages could be a sibling module, which stays relative.
        if (isset($this->assetIndex[$from . $words]) && !str_contains($words, '/')) return preg_match('/\.m?js$/i', $words) ? null : $this->asset($from . $words);
        // A photo written out in a script has very many slashes, so only as much is looked at as a folder's name can be.
        $start = substr($words, 0, $this->longestFolder + 1);
        for ($at = 0; false !== $at = strpos($start, '/', $at); ++$at) if (isset($this->folders[$from . substr($start, 0, $at)])) return $this->assetBase . $from . $words;

        return null;
    }

    public static function directory(string $file): string
    {
        $slash = strrpos($file, '/');

        return false === $slash ? '' : substr($file, 0, $slash);
    }

    /** The path inside the site, or null when it leaves the site. */
    private static function normalize(string $path): ?string
    {
        $segments = array();
        foreach (explode('/', $path) as $segment) {
            if ('' === $segment || '.' === $segment) continue;
            if ('..' === $segment) {
                // A browser does not go above the root either.
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return str_contains($path, "\0") ? null : implode('/', $segments);
    }
}
