<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteTable;
use InvalidArgumentException;

/**
 * Keeps author `[href]` conditions on the elements they select in the source.
 *
 * The site plan rewrites links to their WordPress routes, so a condition read
 * against the rewritten value can gain or lose links. Each condition that a
 * rewritten link matches, before or after the rewrite, becomes one
 * content-addressed class of the same specificity, worn by every element whose
 * source `href` satisfies it. Conversion then carries that class like any
 * authored one. Every other condition stays as authored.
 */
final class RewrittenHrefSelectors
{
    /** An `[href]` condition with a value; comments, strings and escapes are consumed first, so text in them is skipped. */
    private const CONDITION = '~/\*.*?\*/|"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|\'[^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+\'|\\\\.|(?<condition>\[\s*href\s*[\~|^$*]?=\s*(?:"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|\'[^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+\'|[^\]"\']++)\s*[is]?\s*\])~is';

    /**
     * The conditions a rewritten link matches before or after its rewrite, by
     * the class that replaces each. This reads every page, so a staged compile
     * decides it once, in the shared plan.
     *
     * @param array<int, array<string, mixed>> $files
     * @return array<string, array{name: string, operator: string|null, value: string|null, flag: string|null}>
     */
    public static function conditions(array $files, string $sourceUrl): array
    {
        $conditions = array();
        $collect = static function (string $css) use (&$conditions): string {
            return self::replaceConditions($css, static function (string $condition, string $class, array $attribute) use (&$conditions): string {
                $conditions[$class] = $attribute;
                return $condition;
            });
        };
        foreach ($files as $file) {
            if (!is_string($file['content'] ?? null)) continue;
            if ('css' === ($file['kind'] ?? null)) $collect($file['content']);
            elseif ('html' === ($file['kind'] ?? null)) AuthorStylesheetFiles::withStyleElements($file['content'], $collect);
        }
        if (array() === $conditions || null === ($links = self::links($files, $sourceUrl))) return array();

        $rewritten = array();
        foreach ($files as $file) {
            if ('html' !== ($file['kind'] ?? null) || !is_string($file['content'] ?? null)) continue;
            foreach (self::linked($file['content']) as [$tag, $href]) {
                if (!preg_match('/^<(?:a|area)\b/i', $tag['tag'])) continue;
                $route = self::rewrittenHref($links, $href, (string) $file['path']);
                // A shared menu leads back to this page's section from every page (`/#menu`).
                if ($route === $href && str_starts_with($href, '#') && '#' !== $href) $route = '/' . $href;
                if ($route === $href) continue;
                foreach (array_diff_key($conditions, $rewritten) as $class => $attribute) {
                    if (CssSelectorMatcher::attributeValueMatches($attribute, $href) || CssSelectorMatcher::attributeValueMatches($attribute, $route)) $rewritten[$class] = $attribute;
                }
            }
        }
        ksort($rewritten);
        return $rewritten;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<string, array{name: string, operator: string|null, value: string|null, flag: string|null}> $conditions
     * @return array<int, array<string, mixed>>
     */
    public static function project(array $files, array $conditions): array
    {
        if (array() === $conditions) return $files;
        $restyle = static fn(string $css): string => self::replaceConditions($css, static fn(string $condition, string $class): string => isset($conditions[$class]) ? '.' . $class : $condition);
        foreach ($files as $index => $file) {
            if (!is_string($file['content'] ?? null)) continue;
            if ('css' === ($file['kind'] ?? null)) {
                $css = $restyle($file['content']);
                if ($css !== $file['content']) $files[$index] = AuthorStylesheetFiles::withContent($file, $css);
            } elseif ('html' === ($file['kind'] ?? null)) {
                $html = $file['content'];
                foreach (array_reverse(self::linked($html)) as [$tag, $href]) {
                    $classes = array_keys(array_filter($conditions, static fn(array $attribute): bool => CssSelectorMatcher::attributeValueMatches($attribute, $href)));
                    if (array() !== $classes) $html = substr_replace($html, self::withClasses($tag['tag'], $classes), $tag['offset'], strlen($tag['tag']));
                }
                $files[$index]['content'] = AuthorStylesheetFiles::withStyleElements($html, $restyle);
            }
        }
        return $files;
    }

    /**
     * Rendered elements with an `href`, in document order.
     *
     * @return list<array{array<string, mixed>, string}>
     */
    private static function linked(string $html): array
    {
        $linked = array();
        foreach (HtmlTagScanner::scan($html, '*') as $tag) {
            if (false === stripos($tag['tag'], 'href') || preg_match('/^<(?:link|base)\b/i', $tag['tag'])) continue;
            $href = HtmlTagScanner::attributes($tag['tag'])['href'] ?? null;
            if (null !== $href) $linked[] = array($tag, $href);
        }
        return $linked;
    }

    /** @param callable(string, string, array{name: string, operator: string|null, value: string|null, flag: string|null}): string $replace Receives the condition, its class and its parsed form. */
    private static function replaceConditions(string $css, callable $replace): string
    {
        if (false === stripos($css, 'href')) return $css;
        return preg_replace_callback(self::CONDITION, static function (array $match) use ($replace): string {
            if (!isset($match['condition'])) return $match[0];
            $parsed = CssSelectorMatcher::parse($match['condition']);
            $attribute = $parsed['compounds'][0]['attributes'][0] ?? null;
            if (!$parsed['supported'] || null === $attribute) return $match[0];
            return $replace($match[0], 'route-href-' . substr(hash('sha256', serialize($attribute)), 0, 12), $attribute);
        }, $css) ?? $css;
    }

    /**
     * The links the site plan will resolve, from the same route table.
     *
     * @param array<int, array<string, mixed>> $files
     */
    public static function links(array $files, string $sourceUrl): ?RouteLinks
    {
        $entrypoints = array_column(array_filter($files, static fn(array $file): bool => !empty($file['entrypoint'])), 'path');
        $entry = (string) (ArtifactInput::entryFile($files, $entrypoints)['path'] ?? '');
        $documents = array();
        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');
            if (!in_array($file['kind'] ?? null, array('html', 'markdown', 'mdx'), true) || HtmlFragmentIncludes::isComponentPath($path)) continue;
            $documents[] = array('source_path' => $path, 'entrypoint' => $path === $entry, 'metadata' => $file['metadata'] ?? array(), 'block_markup' => (string) ($file['content'] ?? ''));
        }
        try {
            $routes = (new RouteTable())->canonical($documents, array());
        } catch (InvalidArgumentException) {
            return null; // The site plan reports the same routes as invalid.
        }
        $sources = array_column($routes, 'target_path', 'source_path');
        return new RouteLinks($sourceUrl, RouteLinks::origin($sourceUrl), $sources, array_combine($sources, $sources), null, $documents, $routes);
    }

    private static function rewrittenHref(RouteLinks $links, string $href, string $origin): string
    {
        $tag = $links->markup('<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '">', $origin);
        return HtmlTagScanner::attribute($tag, 'href');
    }

    /** @param list<string> $classes */
    private static function withClasses(string $tag, array $classes): string
    {
        $added = implode(' ', $classes);
        if (!isset(HtmlTagScanner::attributes($tag)['class'])) return (string) preg_replace('/^<[^\s\/>]+/', '$0 class="' . $added . '"', $tag);
        // Quoted values are consumed first, so `class=` inside one is skipped.
        $done = false;
        return (string) preg_replace_callback('/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))|"[^"]*"|\'[^\']*\'/i', static function (array $match) use ($added, &$done): string {
            if ($done || !preg_match('/^\s/', $match[0])) return $match[0];
            $done = true;
            $quote = isset($match[2]) && '' !== $match[2] ? "'" : '"';
            return ' class=' . $quote . trim(($match[1] ?? '') . ($match[2] ?? '') . ($match[3] ?? '') . ' ' . $added) . $quote;
        }, $tag);
    }
}
