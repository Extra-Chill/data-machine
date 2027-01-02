<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Path\RouteSlug;

/**
 * Which WordPress template slug serves a page or archive, and which per-route
 * override templates a site plan's shared parts reach.
 *
 * One slug names a route for placement, exclusions, template registration and
 * assignment: `front-page`, `page-<slug>`, `single-<post type>-<slug>`, or a
 * declared `route_template`. Archives use `category-`, `tag-` or `author-`.
 */
final class TemplateSlugs
{
    /** One key for placement, exclusions, template registration and assignment. */
    public static function forPage(array $page): string
    {
        if (isset($page['route_template'])) return $page['route_template'];
        if (!empty($page['entrypoint'])) return 'front-page';
        $slug = RouteSlug::identitySegment($page['slug']);
        return 'page' === ($page['post_type'] ?? null) ? 'page-' . $slug : 'single-' . $page['post_type'] . '-' . $slug;
    }

    /** The generic hierarchy template used without a route override. */
    public static function genericForPage(array $page, array $templateSlugs): string
    {
        if ('page' === $page['post_type']) return 'page';
        $typed = 'single-' . $page['post_type'];
        return in_array($typed, $templateSlugs, true) ? $typed : 'single';
    }

    /** @param array<string,mixed> $part */
    public static function partBindsTemplate(array $part, string $slug): bool
    {
        return in_array($slug, $part['placement']['template_slugs'] ?? array(), true) || self::partAppliesToOverride($part, $slug);
    }

    /**
     * A template cut from another template keeps its base's shell placement.
     * Make the binding explicit so the new route slug cannot change it.
     *
     * @param array<string,mixed> $part
     * @return array<string,mixed>
     */
    public static function withDerivedTemplate(array $part, string $base, string $derived): array
    {
        if ($base === $derived) return $part;
        $shell = in_array($part['placement']['kind'] ?? null, array('entry_shell', 'shared_shell'), true);
        $bindingField = self::partBindsTemplate($part, $base) ? 'template_slugs' : 'excluded_template_slugs';
        foreach (array('template_slugs', 'excluded_template_slugs') as $field) {
            $slugs = $part['placement'][$field] ?? array();
            if ($shell ? $bindingField === $field : in_array($base, $slugs, true)) {
                if (!in_array($derived, $slugs, true)) $part['placement'][$field][] = $derived;
            } elseif ($shell && in_array($derived, $slugs, true)) {
                $part['placement'][$field] = array_values(array_diff($slugs, array($derived)));
            }
        }
        if (isset($part['placement']['template_wrappers'][$base])) $part['placement']['template_wrappers'][$derived] = $part['placement']['template_wrappers'][$base];
        return $part;
    }

    /**
     * Keep each listed override's shell binding as it was in `$before` when a
     * change to its generic template's placement would alter the binding the
     * override inherits.
     *
     * @param array<string,mixed> $part @param array<string,mixed> $before @param list<string> $slugs
     * @return array<string,mixed>
     */
    public static function withInheritedBindings(array $part, array $before, array $slugs): array
    {
        foreach ($slugs as $slug) {
            $bound = self::partBindsTemplate($before, $slug);
            if ($bound !== self::partBindsTemplate($part, $slug)) $part['placement'][$bound ? 'template_slugs' : 'excluded_template_slugs'][] = $slug;
        }
        return $part;
    }

    /**
     * A route override is cut from its generic template (`page`, `single` or
     * `single-<type>`), so it inherits only the shell that template binds. A
     * route variant bound to other routes' templates does not reach it.
     *
     * @param array<string,mixed> $part
     */
    private static function partAppliesToOverride(array $part, string $slug): bool
    {
        if (!preg_match('/^(?:page|single)-[a-z0-9_-]+$/', $slug) || in_array($slug, $part['placement']['excluded_template_slugs'] ?? array(), true)) return false;
        $bound = $part['placement']['template_slugs'] ?? array();
        $types = $part['placement']['post_types'] ?? (isset($part['placement']['post_type']) ? array($part['placement']['post_type']) : null);
        if (null === $types) return in_array(str_starts_with($slug, 'page-') ? 'page' : 'single', $bound, true);
        foreach ($types as $type) {
            if ('page' === $type ? str_starts_with($slug, 'page-') && in_array('page', $bound, true) : str_starts_with($slug, 'single-' . $type . '-') && array() !== array_intersect(array('single', 'single-' . $type), $bound)) return true;
        }
        return false;
    }

    /**
     * Per-route override templates: slugs a part is excluded from, wrapper
     * templates, and frame templates. Excluded slugs are kept as given; the
     * other sources count only page-* and single-* slugs.
     *
     * @param array<int,array<string,mixed>> $parts @param array<int,mixed> $frameSlugs @return array<string,bool>
     */
    public static function overrides(array $parts, array $frameSlugs): array
    {
        $slugs = array();
        foreach ($parts as $part) {
            foreach ($part['placement']['excluded_template_slugs'] ?? array() as $slug) if (is_string($slug)) $slugs[$slug] = true;
            foreach (array_keys($part['placement']['template_wrappers'] ?? array()) as $slug) if (preg_match('/^(?:page|single)-[a-z0-9_-]+$/', $slug)) $slugs[$slug] = true;
        }
        foreach ($frameSlugs as $slug) if (is_string($slug) && preg_match('/^(?:page|single)-[a-z0-9_-]+$/', $slug)) $slugs[$slug] = true;
        return $slugs;
    }

    /** Source-owned native templates share the taxonomy presentation path. */
    public static function forArchive(array $entity): string
    {
        if ('date' === $entity['kind']) return DateArchives::templateSlug($entity['archive']);
        return ('author' === $entity['kind'] ? 'author-' : ('post_tag' === ($entity['taxonomy'] ?? null) ? 'tag-' : 'category-')) . $entity['slug'];
    }

    /**
     * Pages whose terminal slugs collide get a readable route-qualified
     * template (`page-north-about`), as an editor would name it; a short
     * route hash disambiguates only when the readable key is itself taken.
     * The front page is never qualified, and neither is a parent page that only
     * gives its children an address: it has no layout of its own, so it renders
     * through the generic page template.
     *
     * @param array<int,array<string,mixed>> $pages
     * @return array<int,array<string,mixed>>
     */
    public static function qualifyColliding(array $pages): array
    {
        $templateOwners = array();
        foreach ($pages as $page) if (empty($page['entrypoint'])) $templateOwners[self::forPage($page)][] = $page['source_path'];
        $claimedTemplates = $templateOwners;
        foreach ($pages as &$page) {
            $key = self::forPage($page);
            if (empty($page['entrypoint']) && empty($page['synthetic']) && 1 < count($templateOwners[$key] ?? array())) {
                $prefix = 'page' === ($page['post_type'] ?? null) ? 'page-' : 'single-' . $page['post_type'] . '-';
                $routeSlug = trim((string) preg_replace('/[^a-z0-9]+/', '-', RouteSlug::identityPath((string) $page['route']['path'])), '-');
                $template = $prefix . ('' === $routeSlug ? RouteSlug::identitySegment($page['slug']) : $routeSlug);
                if ($template === $key || isset($claimedTemplates[$template])) $template .= '-' . substr(hash('sha256', (string) $page['route']['path']), 0, 8);
                $claimedTemplates[$template] = true;
                $page['route_template'] = $template;
                $page['metadata']['post_meta']['_wp_page_template'] = $template;
            }
        }
        unset($page);
        return $pages;
    }

    /**
     * WordPress cannot find an ASCII override by a Unicode post slug alone.
     * Assign only overrides that survived generic-template deduplication.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $templates
     * @return array<int,array<string,mixed>>
     */
    public static function assignUnicodeOverrides(array $pages, array $templates): array
    {
        $available = array_fill_keys(array_column($templates, 'slug'), true);
        foreach ($pages as &$page) {
            if (!empty($page['entrypoint']) || isset($page['route_template']) || !str_contains($page['slug'], '%')) continue;
            $slug = self::forPage($page);
            if (!isset($available[$slug])) continue;
            $page['route_template'] = $slug;
            $page['metadata']['post_meta']['_wp_page_template'] = $slug;
        }
        unset($page);
        return $pages;
    }
}
