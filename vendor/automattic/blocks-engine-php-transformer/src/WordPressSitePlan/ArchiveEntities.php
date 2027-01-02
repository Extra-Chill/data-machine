<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\DeclaredContent;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Path\RouteSlug;
use InvalidArgumentException;

/**
 * The author and taxonomy-term entities a site plan declares.
 *
 * Each entity names its slug, its member posts, the evidence that proved it
 * and, for an archive-backed entity, the archive route, query and optional
 * captured presentation. A hierarchical category names a proven immediate
 * parent whose archive route is its own route's directory.
 */
final class ArchiveEntities
{
    public static function assertAuthors(array $entities, array $pagesBySource): void
    {
        if (!array_is_list($entities) || count($entities) > 256) throw new InvalidArgumentException('WordPress site plan author entity count or list is invalid.');
        $slugs = array();
        $claimed = array();
        foreach ($entities as $entity) {
            if (!is_array($entity) || 'author' !== ($entity['kind'] ?? null) || !is_string($entity['slug'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9-]{0,49}$/', $entity['slug']) || !is_string($entity['name'] ?? null) || '' === trim($entity['name'])) throw new InvalidArgumentException('WordPress site plan author entity is structurally invalid.');
            WordPressSitePlan::unique($slugs, $entity['slug'], 'author nicename');
            $archive = $entity['archive'] ?? null;
            // A byline-proven author has no captured archive to describe.
            if (array_key_exists('archive', $entity) && (!is_array($archive) || !WordPressSitePlan::safePath($archive['source_path'] ?? null) || ($archive['source_route'] ?? null) !== '/author/' . $entity['slug'] || ($archive['query'] ?? null) !== array('post_type' => 'post', 'author' => $entity['slug']) || !self::validPresentation($archive))) throw new InvalidArgumentException('WordPress site plan author archive is structurally invalid.');
            $members = $entity['membership_source_paths'] ?? null;
            if (!is_array($members) || !array_is_list($members) || array() === $members || count($members) > 10000) throw new InvalidArgumentException('WordPress site plan author membership list is invalid.');
            $sorted = $members;
            sort($sorted, SORT_STRING);
            if ($members !== $sorted) throw new InvalidArgumentException('WordPress site plan author membership must be sorted.');
            foreach ($members as $source) {
                // WordPress records an author on posts and pages alike.
                if (!is_string($source) || !in_array($pagesBySource[$source]['post_type'] ?? null, array('post', 'page'), true)) throw new InvalidArgumentException('WordPress site plan author membership must name a canonical post or page.');
                WordPressSitePlan::unique($claimed, $source, 'post author membership');
            }
            if (($entity['evidence'] ?? null) !== (array_key_exists('archive', $entity) ? array('membership' => true, 'name' => true, 'archive' => true) : array('membership' => true, 'name' => true))) throw new InvalidArgumentException('WordPress site plan author evidence is invalid.');
        }
    }

    /** Presentation may retain captured static blocks or an inherited archive query. */
    /** The largest archive presentation a plan carries; larger archives use the theme's default archive template. */
    public const PRESENTATION_MAX_BYTES = 1000000;

    public static function validPresentation(array $archive): bool
    {
        if (!array_key_exists('presentation_markup', $archive)) return true;
        $markup = $archive['presentation_markup'];
        return is_string($markup) && '' !== trim($markup) && strlen($markup) <= self::PRESENTATION_MAX_BYTES
            && (!str_contains($markup, '<!-- wp:query ') || (
                str_contains($markup, '"inherit":true')
                && str_contains($markup, '<!-- wp:query-pagination ')
                && str_contains($markup, '<!-- wp:query-no-results -->')
            ));
    }

    /** Taxonomy archives retain the narrower ASCII route spelling (no underscores). */
    public static function isTaxonomyArchiveRoute(string $route): bool
    {
        return '/' !== $route && PageRoute::isCanonical($route) && !str_contains($route, '_');
    }

    /** The most taxonomy terms a plan carries; `TaxonomyProjection::withinTermBound()` selects them. */
    public const MAX_TERMS = 10000;

    public static function assertTerms(array $entities, array $pagesBySource): void
    {
        $seen = array();
        $byTerm = array();
        foreach ($entities as $entity) if (is_array($entity) && is_string($entity['taxonomy'] ?? null) && is_string($entity['slug'] ?? null)) $byTerm[$entity['taxonomy'] . ':' . $entity['slug']] = $entity;
        if (count($entities) > self::MAX_TERMS) throw new InvalidArgumentException('WordPress site plan taxonomy entity count exceeds its bound.');
        foreach ($entities as $entity) {
            if (!is_array($entity) || 'taxonomy_term' !== ($entity['kind'] ?? null) || !in_array($entity['taxonomy'] ?? null, array('category', 'post_tag'), true) || !is_string($entity['slug'] ?? null) || !RouteSlug::isPublicTermSlug($entity['slug']) || !is_string($entity['name'] ?? null) || '' === trim($entity['name'])) throw new InvalidArgumentException('WordPress site plan taxonomy entity is structurally invalid.');
            WordPressSitePlan::unique($seen, $entity['taxonomy'] . ':' . $entity['slug'], 'taxonomy term');
            $archive = $entity['archive'] ?? null;
            if (array_key_exists('archive', $entity)) {
            if (!is_array($archive) || !WordPressSitePlan::safePath($archive['source_path'] ?? null) || !is_string($archive['source_route'] ?? null) || !self::isTaxonomyArchiveRoute($archive['source_route']) || !self::validPresentation($archive) || ($archive['query'] ?? null) !== array('post_type' => 'post', 'taxonomy' => $entity['taxonomy'], 'term' => $entity['slug'])) throw new InvalidArgumentException('WordPress site plan taxonomy archive is structurally invalid.');
            if (PageRoute::slug($archive['source_route']) !== $entity['slug']) throw new InvalidArgumentException('WordPress site plan taxonomy slug does not match its archive route.');
            if (array_key_exists('parent', $entity)) {
                $parent = $entity['parent'];
                if ('category' !== $entity['taxonomy'] || !is_string($parent) || !RouteSlug::isPublicTermSlug($parent) || $parent === $entity['slug']) throw new InvalidArgumentException('WordPress site plan taxonomy parent is structurally invalid.');
                $parentEntity = $byTerm[$entity['taxonomy'] . ':' . $parent] ?? null;
                if (!is_array($parentEntity) || ($parentEntity['archive']['source_route'] ?? null) !== ArtifactPath::directory($archive['source_route'])) throw new InvalidArgumentException('WordPress site plan taxonomy parent is not a proven immediate ancestor.');
            } elseif ('category' === $entity['taxonomy'] && preg_match('~(?:^|/)category/[^/]+/[^/]+~', $archive['source_route'])) {
                throw new InvalidArgumentException('WordPress site plan hierarchical category lacks its parent.');
            }
            } elseif (('category' !== $entity['taxonomy'] && !in_array($entity['provenance'] ?? null, array(DeclaredContent::PROVENANCE, TaxonomyProjection::LINK_PROVENANCE), true)) || isset($entity['parent'])) {
                throw new InvalidArgumentException('WordPress site plan section must be an unparented category.');
            }
            $members = $entity['membership_source_paths'] ?? null;
            if (!is_array($members) || !array_is_list($members) || count($members) > 10000) throw new InvalidArgumentException('WordPress site plan taxonomy membership list is structurally invalid.');
            $memberSet = array();
            foreach ($members as $sourcePath) {
                if (!is_string($sourcePath) || !isset($pagesBySource[$sourcePath]) || 'post' !== ($pagesBySource[$sourcePath]['post_type'] ?? null)) throw new InvalidArgumentException('WordPress site plan taxonomy membership does not name a canonical post.');
                WordPressSitePlan::unique($memberSet, $sourcePath, 'taxonomy membership');
            }
            $evidence = array('membership' => true, 'name' => true);
            if (array_key_exists('archive', $entity)) $evidence['archive'] = true;
            if (($entity['evidence'] ?? null) !== $evidence) throw new InvalidArgumentException('WordPress site plan taxonomy evidence is incomplete.');
        }
    }

    /**
     * Each archive-backed entity names a captured source that has no
     * materialized page of its own.
     *
     * @param array<int,array<string,mixed>> $entities @param array<string,mixed> $sourceCatalog @param array<string,array<string,mixed>> $pagesBySource
     */
    public static function assertArchiveSources(array $entities, array $sourceCatalog, array $pagesBySource): void
    {
        foreach ($entities as $entity) {
            if (!array_key_exists('archive', $entity)) continue;
            $source = $entity['archive']['source_path'] ?? '';
            if (!isset($sourceCatalog[$source]) || isset($pagesBySource[$source])) throw new InvalidArgumentException('WordPress site plan native archive must name a captured source without a materialized page.');
        }
    }

    /**
     * Captured presentation belongs to a source-owned template or a proven
     * shared tag template. An archive with no captured presentation owns none.
     *
     * @param array<int,array<string,mixed>> $entities @param array<int,array<string,mixed>> $templates
     * @param array<string,string> $publishedClasses ClassPublisher::MAP_KEY of a published plan.
     */
    public static function assertArchiveTemplates(array $entities, array $templates, array $publishedClasses = array()): void
    {
        $shared = array();
        foreach ($templates as $template) {
            if (!array_key_exists('shared_tag_archives', $template)) continue;
            $members = $template['shared_tag_archives'];
            if ('tag' !== $template['slug'] || 'templates/tag.html' !== $template['target_path'] || !is_array($members) || !array_is_list($members) || array() === $members || ($members[0]['source_path'] ?? null) !== ($template['source_path'] ?? null) || 0 === ArchivePageSizes::capturedSize($template['canonical_block_markup'], $publishedClasses[WordPressSitePlan::LISTING_QUERY_CLASS] ?? WordPressSitePlan::LISTING_QUERY_CLASS)) throw new InvalidArgumentException('WordPress site plan shared tag template is invalid.');
            foreach ($members as $member) {
                if (!is_array($member) || !is_string($member['slug'] ?? null) || !WordPressSitePlan::safePath($member['source_path'] ?? null) || !is_int($member['page_size'] ?? null) || $member['page_size'] < 1 || isset($shared[$member['slug']])) throw new InvalidArgumentException('WordPress site plan shared tag member is invalid.');
                $shared[$member['slug']] = $member['source_path'];
            }
        }
        foreach ($entities as $entity) {
            if (!isset($entity['archive'])) continue;
            $templateSlug = TemplateSlugs::forArchive($entity);
            $archiveTemplates = array_values(array_filter($templates, static fn(array $template): bool => $templateSlug === ($template['slug'] ?? null)));
            if (array_key_exists('shared_template', $entity['archive'])) {
                if ('post_tag' !== ($entity['taxonomy'] ?? null) || 'tag' !== $entity['archive']['shared_template'] || ($shared[$entity['slug']] ?? null) !== $entity['archive']['source_path'] || isset($entity['archive']['presentation_markup']) || array() !== $archiveTemplates) throw new InvalidArgumentException('WordPress site plan shared tag presentation is detached from its archive.');
                unset($shared[$entity['slug']]);
                continue;
            }
            if (!array_key_exists('presentation_markup', $entity['archive'])) {
                if (array() !== $archiveTemplates) throw new InvalidArgumentException('WordPress site plan fallback archive must not have a per-entity template.');
                continue;
            }
            if (1 !== count($archiveTemplates) || ($archiveTemplates[0]['source_path'] ?? null) !== $entity['archive']['source_path'] || ($archiveTemplates[0]['canonical_block_markup'] ?? null) !== $entity['archive']['presentation_markup']) throw new InvalidArgumentException('WordPress site plan native archive entity lacks its source-owned archive template.');
        }
        if ($shared) throw new InvalidArgumentException('WordPress site plan shared tag template names an unknown archive.');
    }
}
