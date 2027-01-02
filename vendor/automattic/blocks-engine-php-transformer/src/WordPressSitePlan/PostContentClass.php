<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

/**
 * WordPress puts `entry-content` on the Post Content element, so source rules
 * for the class can reach a whole page whose source has no such element. A
 * guard on the class predicate, at no specificity, keeps those rules to the
 * elements the source gave the class.
 *
 * The front end guards by route: the page's root class says whether its
 * source had the class. The editor also guards by slot
 * ({@see EditorCanvasStylesheets::withContentCopies()}).
 */
final class PostContentClass
{
    /** Groupless alternatives are tokens where the class is not a selector. */
    private const PREDICATE = '~/\*.*?\*/|"(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\'|\burl\((?:[^)\\\\]++|\\\\.)*+\)|\blayer\([^)]*\)|@layer\b[^;{]*|\\\\.'
        . '|((?-i:\.entry-content)(?![\w\\\\\x80-\xff-])|\[\s*class\s*\~=\s*(?:"entry-content"|\'entry-content\'|entry-content)\s*(?:[is]\s*)?\])~is';

    /** The stylesheet whose `entry-content` predicates skip elements matching $excluded. */
    public static function guarded(string $css, string $excluded): string
    {
        if (false === stripos($css, 'entry-content')) return $css;
        return preg_replace_callback(self::PREDICATE, static fn(array $match): string => $match[0] . (isset($match[1]) ? ':where(:not(' . $excluded . '))' : ''), $css) ?? $css;
    }

    /**
     * Guards, in place, each sheet with such rules that a page loads whose
     * template keeps the Post Content element and whose source has no element
     * with the class. The guard names those pages by their route class, or by
     * one route-set class when there are several. No other sheet or page
     * changes.
     *
     * @param list<array<string,mixed>> $assets
     * @param list<array<string,mixed>> $writes Theme asset writes of $assets.
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $templates
     * @param array<int,array<string,mixed>> $rootDocuments
     * @param array<string,string> $sources Source HTML by source path.
     * @return array{assets:list<array<string,mixed>>,writes:list<array<string,mixed>>,pages:array<int,array<string,mixed>>}
     */
    public static function withoutUnsourcedMatches(array $assets, array $writes, array $pages, array $templates, array $rootDocuments, array $sources): array
    {
        $unchanged = array('assets' => $assets, 'writes' => $writes, 'pages' => $pages);
        $stylesheets = array_column(array_filter($assets, static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null)), 'kind', 'target_path');
        $written = $positions = array();
        foreach ($writes as $index => $write) {
            if (!isset($stylesheets[$write['target_path']]) || 'utf8' !== ($write['payload']['encoding'] ?? null)) continue;
            $written[$write['target_path']] = $write['payload']['data'];
            $positions[$write['target_path']] = $index;
        }
        $matching = array_keys(array_filter($written, static fn(string $css): bool => self::guarded($css, '*') !== $css));
        if (array() === $matching) return $unchanged;
        $markups = array_column($templates, 'canonical_block_markup', 'slug');
        $routes = array();
        foreach ($pages as $page) {
            $template = RouteStylesheetDeliveries::documentTemplate($page, $markups);
            $route = DocumentRootContext::stampedRouteClass($page);
            if (null !== $template && null !== $route && ThemeTemplates::keepsContentElement($markups[$template] . $page['canonical_block_markup'])) $routes[$page['source_path']] = $route;
        }
        $routes = array_filter($routes, static fn(string $source): bool => isset($sources[$source]) && !self::inSource($sources[$source]), ARRAY_FILTER_USE_KEY);
        if (array() === $routes) return $unchanged;
        $loaded = array_filter(ThemeBootstrap::stylesheetDocuments($assets, $pages, $rootDocuments, $written, $matching, array_keys($routes)));
        if (array() === $loaded) return $unchanged;
        $classes = array_values(array_intersect_key($routes, array_replace(...array_values($loaded))));
        $sets = array();
        $class = 1 === count($classes) ? $classes[0] : DocumentRootContext::routeSetClass($classes, $sets);
        foreach ($assets as $index => $asset) {
            $target = $asset['target_path'] ?? '';
            if (!isset($loaded[$target])) continue;
            $css = self::guarded($written[$target], '.' . $class . ' *');
            $assets[$index] = CompiledAssets::withRewrittenTextContent($asset, $css);
            $writes[$positions[$target]] = PlanWrites::inline('theme_asset', $target, $css, $asset['source_path'], 'utf8');
        }
        foreach ($pages as $index => $page) $pages[$index]['document_metadata'] = DocumentRootContext::withRouteSets($page['document_metadata'], $sets);
        return array('assets' => $assets, 'writes' => $writes, 'pages' => $pages);
    }

    private static function inSource(string $html): bool
    {
        if (!str_contains($html, 'entry-content')) return false;
        $elements = (new \DOMXPath(HtmlSerialization::parseDocument($html)))->query('//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]');
        return false === $elements || 0 < $elements->length;
    }
}
