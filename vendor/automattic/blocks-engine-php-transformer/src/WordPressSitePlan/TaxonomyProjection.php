<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\DeclaredContent;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Path\RouteSlug;

/** Recognizes captured category and tag collections from reciprocal links or WordPress body identity. */
final class TaxonomyProjection
{
    /** Provenance of a term proven by a post's own `rel="tag"` link. */
    public const LINK_PROVENANCE = 'link:rel-tag';
    private const TERM_ROUTE = '~(?:^|/)(category|categories|tag|tags)/([^/]+(?:/[^/]+)*)$~';

    /**
     * Is this route a category or tag archive? Its listed entries' dates are
     * not its own publication, so it is never a post itself.
     */
    public static function isTermRoute(string $route): bool
    {
        if (!preg_match(self::TERM_ROUTE, $route, $match) || preg_match('~/page/[1-9][0-9]{0,5}$~', $route)) return false;

        return in_array($match[1], array('category', 'categories'), true) || !str_contains($match[2], '/');
    }

    /**
     * Entities in `declared_entities` carry no archive; the caller adds them
     * once the final post set is known.
     *
     * @param array<int,array<string,mixed>> $documents @param array<int,array<string,mixed>> $routes @return array{entities:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>,pagination_source_paths_by_archive:array<string,array<int,string>>,declared_entities:array<int,array<string,mixed>>}
     */
    public static function project(array $documents, array $routes, string $sourceOrigin = ''): array
    {
        $routeBySource = array_column($routes, 'target_path', 'source_path');
        $routeByLinkPath = ReciprocalArchiveProof::routeLinkAliases($routes);
        $documentsByRoute = array();
        foreach ($documents as $document) {
            $source = $document['source_path'] ?? null;
            $route = is_string($source) ? ($routeBySource[$source] ?? null) : null;
            if (is_string($route)) $documentsByRoute[$route] = $document;
        }
        $linksBySource = array();
        foreach ($documents as $document) {
            $source = $document['source_path'] ?? null;
            if (is_string($source)) $linksBySource[$source] = ReciprocalArchiveProof::slottedLinks((string) ($document['html'] ?? ''), $sourceOrigin);
        }
        $postAt = static function (string $href) use ($routeByLinkPath, $documentsByRoute): ?array {
            $document = $documentsByRoute[$routeByLinkPath[$href] ?? $href] ?? null;
            return is_array($document) && 'post' === ($document['metadata']['post_type'] ?? null) ? $document : null;
        };
        // Slots that list posts on single posts are chrome (menus, sidebars,
        // recent and related posts), never an archive's own listing.
        $chromeSlots = array();
        foreach ($documents as $document) {
            if ('post' !== ($document['metadata']['post_type'] ?? null) || !is_string($document['source_path'] ?? null)) continue;
            foreach ($linksBySource[$document['source_path']] ?? array() as $link) if (null !== $postAt($link['href'])) $chromeSlots[$link['slot']] = true;
        }
        // A term menu says which archives exist, not which of them hold the post.
        $termMenus = self::termMenus($documents, $linksBySource, $routeByLinkPath);
        $claimsBySource = array();
        foreach ($linksBySource as $linkSource => $links) $claimsBySource[$linkSource] = array_filter($links, static fn(array $link): bool => !isset($termMenus['slots'][$link['slot']]));
        $declared = self::declaredTerms($documents, $routeBySource, self::linkedTags($documents, $routeBySource, $linksBySource, $chromeSlots, $postAt));

        $siteName = self::sharedTitleSuffix($documents);
        $entities = $declared['entities'];
        $diagnostics = $declared['diagnostics'];
        $corroboratedBySlug = array();
        foreach ($documents as $archive) {
            $source = $archive['source_path'] ?? null;
            $route = is_string($source) ? ($routeBySource[$source] ?? null) : null;
            if (!is_string($source) || !is_string($route) || isset($declared['archive_sources'][$source]) || !self::isTermRoute($route)) continue;
            preg_match(self::TERM_ROUTE, $route, $termMatch);
            $taxonomy = in_array($termMatch[1], array('tag', 'tags'), true) ? 'post_tag' : 'category';
            $slug = PageRoute::slug($route);
            if (!self::supportedTermSpelling($route, $slug)) {
                $diagnostics[] = array('code' => 'wordpress_site_plan_taxonomy_archive_unsupported_spelling', 'severity' => 'info', 'message' => 'A captured taxonomy route or slug spelling is outside the canonical term vocabulary, so the collection stays explicitly unproven.', 'source_path' => $source, 'source_route' => $route);
                continue;
            }
            $bodyIdentity = self::hasTermBodyIdentity($archive, $termMatch[1], $slug);
            $heading = ReciprocalArchiveProof::heading((string) ($archive['html'] ?? ''));
            $listed = array();
            foreach ($linksBySource[$source] ?? array() as $link) {
                $listedRoute = $routeByLinkPath[$link['href']] ?? $link['href'];
                $listedDocument = $documentsByRoute[$listedRoute] ?? null;
                if (!is_array($listedDocument)) continue;
                if ('post' === ($listedDocument['metadata']['post_type'] ?? null)) $listed[$listedRoute] = $listedDocument;
            }
            // Keep exact-heading proof, but allow a descriptive heading when
            // CollectionPage names corroborate one consistent reciprocal label.
            $name = $heading;
            $labels = $termMenus['labels'][$route] ?? array();
            foreach ($listed as $article) foreach ($linksBySource[$article['source_path']] ?? array() as $link) {
                if ($route === ($routeByLinkPath[$link['href']] ?? $link['href'])) $labels[$link['label']] = true;
            }
            // An archive without a heading of its own (its headings title the
            // listed entries) is named by the label when its document title
            // leads with it, as CMS term archives title themselves.
            if (1 === count($labels)) {
                $label = (string) array_key_first($labels);
                if (in_array($label, self::collectionNames($archive), true) || ('' === $heading && self::titleLeadsWith(self::documentTitle($archive), $label))) $name = $label;
            }
            $members = array();
            $paginationSources = array();
            $archiveDocuments = array($route => $archive);
            foreach ($documentsByRoute as $archiveRoute => $sibling) {
                if (!preg_match('~^' . preg_quote($route, '~') . '/page/[1-9][0-9]{0,5}$~', $archiveRoute)) continue;
                $archiveDocuments[$archiveRoute] = $sibling;
            }
            if ('' !== $name && '' !== $slug) {
                foreach ($listed as $articleRoute => $article) {
                    $articleSource = (string) $article['source_path'];
                    foreach ($claimsBySource[$articleSource] ?? array() as $link) {
                        $linkedRoute = $routeByLinkPath[$link['href']] ?? $link['href'];
                        if ($route === $linkedRoute && $name === $link['label']) {
                            $members[] = $articleSource;
                            break;
                        }
                    }
                }
                foreach ($archiveDocuments as $archiveRoute => $sibling) {
                    if ($archiveRoute === $route) continue;
                    if (ReciprocalArchiveProof::heading((string) ($sibling['html'] ?? '')) !== $heading) continue;
                    $siblingSource = (string) ($sibling['source_path'] ?? '');
                    foreach (ReciprocalArchiveProof::links((string) ($sibling['html'] ?? ''), $sourceOrigin) as $link) {
                        $listedRoute = $routeByLinkPath[$link['href']] ?? $link['href'];
                        $listedDocument = $documentsByRoute[$listedRoute] ?? null;
                        if (!is_array($listedDocument) || 'post' !== ($listedDocument['metadata']['post_type'] ?? null)) continue;
                        $articleSource = (string) ($listedDocument['source_path'] ?? '');
                        foreach ($claimsBySource[$articleSource] ?? array() as $backlink) {
                            $backlinkRoute = $routeByLinkPath[$backlink['href']] ?? $backlink['href'];
                            if ($route === $backlinkRoute && $name === $backlink['label']) {
                                $members[] = $articleSource;
                                $paginationSources[$siblingSource] = true;
                                break;
                            }
                        }
                    }
                }
            }
            $members = array_values(array_unique($members));
            if ($bodyIdentity) {
                $name = $heading;
                if ('' === $name) {
                    $name = self::documentTitle($archive);
                    if ('' !== $siteName) $name = preg_replace('~ (?:–|\\||-) ' . preg_quote($siteName, '~') . '$~u', '', $name) ?? $name;
                }
                if ('' !== $name) {
                    $listing = self::listingMembers($archiveDocuments, $termMatch[1], $slug, $linksBySource, $chromeSlots, $postAt);
                    $members = array_values(array_unique(array_merge($members, $listing['members'])));
                    $unreachable = self::unreachablePages($archiveDocuments, $route, $listing['entries_by_view'], count($members));
                    if (array() !== $unreachable) $diagnostics[] = array('code' => 'wordpress_site_plan_taxonomy_archive_pagination_shortfall', 'severity' => 'warning', 'message' => 'The archive proves ' . count($members) . ' members, too few to fill its captured numbered pages ' . implode(', ', $unreachable) . ' at the captured page size, so WordPress will not serve those pages.', 'source_path' => $source, 'source_route' => $route);
                }
            }
            // A menu that names the archive proves a term, even one no post is filed under.
            if (array() === $members && ('' === $name || (!$bodyIdentity && !isset($termMenus['labels'][$route][$name])))) {
                $diagnostics[] = array('code' => 'wordpress_site_plan_taxonomy_archive_unproven', 'severity' => 'info', 'message' => 'A captured taxonomy collection lacked matching article return links, source labels, or post members.', 'source_path' => $source, 'source_route' => $route);
                continue;
            }
            // Identity alone proves the archive and its numbered captures, never
            // their members; members come from reciprocal links or from the
            // listing those identity-proven views enumerate.
            if ($bodyIdentity) foreach ($archiveDocuments as $archiveRoute => $sibling) {
                if ($archiveRoute !== $route) $paginationSources[(string) $sibling['source_path']] = true;
            }
            $corroboratedBySlug[$taxonomy . ':' . $slug][] = array('source' => $source, 'route' => $route, 'taxonomy' => $taxonomy, 'slug' => $slug, 'heading' => $name, 'members' => $members, 'archive' => $archive, 'pagination_sources' => array_keys($paginationSources), 'parent_route' => 'category' === $taxonomy && str_contains($termMatch[2], '/') ? ArtifactPath::directory($route) : null);
        }
        $paginationSourcesByArchive = $declared['pagination_source_paths_by_archive'];
        $candidatesByRoute = array();
        foreach ($corroboratedBySlug as $key => $group) {
            // A declared term owns its slug; reciprocal-link proof cannot claim it again.
            if (isset($declared['keys'][$key])) continue;
            if (1 < count($group)) {
                foreach ($group as $candidate) $diagnostics[] = array('code' => 'wordpress_site_plan_taxonomy_archive_ambiguous_term', 'severity' => 'info', 'message' => 'More than one captured taxonomy archive claims the same term slug, so none of them can prove ownership of that term.', 'source_path' => $candidate['source'], 'source_route' => $candidate['route']);
                continue;
            }
            $candidatesByRoute[$group[0]['route']] = $group[0];
        }
        // Parents precede descendants regardless of source-document order.
        uksort($candidatesByRoute, static fn(string $a, string $b): int => substr_count($a, '/') <=> substr_count($b, '/') ?: strcmp($a, $b));
        $provenRoutes = array();
        foreach ($candidatesByRoute as $candidate) {
            $parentRoute = $candidate['parent_route'];
            if (null !== $parentRoute && !isset($provenRoutes[$parentRoute])) {
                $diagnostics[] = self::missingParentDiagnostic($candidate['source'], $candidate['route'], $parentRoute);
                continue;
            }
            $provenRoutes[$candidate['route']] = true;
            sort($candidate['members'], SORT_STRING);
            if (array() !== $candidate['pagination_sources']) $paginationSourcesByArchive[$candidate['source']] = $candidate['pagination_sources'];
            $archive = array(
                'source_path' => $candidate['source'],
                'source_route' => $candidate['route'],
                'presentation_markup' => (string) ($candidate['archive']['block_markup'] ?? ''),
                'query' => array('post_type' => 'post', 'taxonomy' => $candidate['taxonomy'], 'term' => $candidate['slug']),
            );
            $entity = array(
                'kind' => 'taxonomy_term', 'taxonomy' => $candidate['taxonomy'], 'slug' => $candidate['slug'], 'name' => $candidate['heading'],
                'membership_source_paths' => $candidate['members'],
                'archive' => $archive,
                'evidence' => array('membership' => true, 'name' => true, 'archive' => true),
            );
            if (null !== $parentRoute) $entity['parent'] = PageRoute::slug($parentRoute);
            $entities[] = $entity;
        }
        return array('entities' => $entities, 'diagnostics' => $diagnostics, 'pagination_source_paths_by_archive' => $paginationSourcesByArchive, 'declared_entities' => $declared['unarchived']);
    }

    /**
     * Tags and categories declared by content records (`metadata.declared_content`):
     * posts name their terms, and a declared term archive names the term it lists.
     * The declaration is the proof, so no reciprocal links are required.
     * Tags proven by links join them unless a declaration names the same term.
     *
     * @param array<int,array<string,mixed>> $documents @param array<string,mixed> $routeBySource @param array<string,array<string,list<string>>> $linkedTags
     * @return array{entities:array<int,array<string,mixed>>,unarchived:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>,archive_sources:array<string,bool>,keys:array<string,bool>,pagination_source_paths_by_archive:array<string,list<string>>}
     */
    private static function declaredTerms(array $documents, array $routeBySource, array $linkedTags): array
    {
        $members = $archives = array('post_tag' => array(), 'category' => array());
        foreach ($documents as $document) {
            $source = $document['source_path'] ?? null;
            $declared = DeclaredContent::sanitize($document['metadata']['declared_content'] ?? null);
            if (!is_string($source) || null === $declared) continue;
            if (isset($declared['term_archive'])) {
                $route = $routeBySource[$source] ?? null;
                if (is_string($route)) $archives[$declared['term_archive']['taxonomy'] ?? 'post_tag'][$declared['term_archive']['name']][] = array('source' => $source, 'route' => $route, 'archive' => $document, 'generated' => isset($declared['term_archive']['generated']));
                continue;
            }
            if ('post' !== ($document['metadata']['post_type'] ?? null)) continue;
            foreach (array('post_tag' => 'terms', 'category' => 'categories') as $taxonomy => $key) foreach ($declared[$key] ?? array() as $name) $members[$taxonomy][$name][] = $source;
        }
        $result = array('entities' => array(), 'unarchived' => array(), 'diagnostics' => array(), 'archive_sources' => array(), 'keys' => array(), 'pagination_source_paths_by_archive' => array());
        foreach ($members as $taxonomy => $membersByName) {
            $bySlug = array();
            foreach (array_unique(array_merge(array_map('strval', array_keys($membersByName)), array_map('strval', array_keys($archives[$taxonomy])))) as $name) {
                $archive = null;
                $candidates = $archives[$taxonomy][$name] ?? array();
                foreach ($candidates as $candidate) $result['archive_sources'][$candidate['source']] = true;
                if (1 < count($candidates)) {
                    foreach ($candidates as $candidate) $result['diagnostics'][] = array('code' => 'wordpress_site_plan_taxonomy_archive_ambiguous_term', 'severity' => 'info', 'message' => 'More than one captured taxonomy archive claims the same term slug, so none of them can prove ownership of that term.', 'source_path' => $candidate['source'], 'source_route' => $candidate['route']);
                } elseif (1 === count($candidates)) {
                    if (self::supportedTermSpelling($candidates[0]['route'], PageRoute::slug($candidates[0]['route']))) $archive = $candidates[0];
                    else $result['diagnostics'][] = array('code' => 'wordpress_site_plan_taxonomy_archive_unsupported_spelling', 'severity' => 'info', 'message' => 'A captured taxonomy route or slug spelling is outside the canonical term vocabulary, so the collection stays explicitly unproven.', 'source_path' => $candidates[0]['source'], 'source_route' => $candidates[0]['route']);
                }
                $termMembers = array_values(array_unique($membersByName[$name] ?? array()));
                sort($termMembers, SORT_STRING);
                $slug = null !== $archive ? PageRoute::slug($archive['route']) : self::termSlug($name);
                $bySlug[$slug][] = array('name' => $name, 'slug' => $slug, 'archive' => $archive, 'members' => $termMembers);
            }
            if ('post_tag' === $taxonomy) foreach ($linkedTags as $slug => $names) {
                if (isset($bySlug[$slug]) || array_intersect_key($names, $membersByName + $archives[$taxonomy])) continue;
                foreach ($names as $name => $sources) $bySlug[$slug][] = array('name' => (string) $name, 'slug' => $slug, 'archive' => null, 'members' => $sources, 'provenance' => self::LINK_PROVENANCE);
            }
            foreach ($bySlug as $slug => $group) {
                if (1 < count($group)) {
                    $result['diagnostics'][] = array('code' => 'wordpress_site_plan_taxonomy_declared_term_ambiguous', 'severity' => 'info', 'message' => 'More than one declared term name resolves to the same term slug, so none of them is projected.', 'source_route' => (string) $slug);
                    continue;
                }
                $term = $group[0];
                $result['keys'][$taxonomy . ':' . $slug] = true;
                $entity = array('kind' => 'taxonomy_term', 'taxonomy' => $taxonomy, 'slug' => (string) $slug, 'name' => $term['name'], 'membership_source_paths' => $term['members']);
                if (null === $term['archive']) {
                    if (array() === $term['members']) continue;
                    $result['unarchived'][] = $entity + array('evidence' => array('membership' => true, 'name' => true), 'provenance' => $term['provenance'] ?? DeclaredContent::PROVENANCE);
                    continue;
                }
                $entity['archive'] = array(
                    'source_path' => $term['archive']['source'],
                    'source_route' => $term['archive']['route'],
                    'presentation_markup' => (string) ($term['archive']['archive']['block_markup'] ?? ''),
                    'query' => array('post_type' => 'post', 'taxonomy' => $taxonomy, 'term' => (string) $slug),
                );
                // The declaration proves the archive, so its numbered captures are its pages.
                $numbered = array_keys(array_filter($routeBySource, static fn(mixed $route): bool => is_string($route) && $term['archive']['route'] === PageRoute::paginationParent($route)));
                if (array() !== $numbered) $result['pagination_source_paths_by_archive'][$term['archive']['source']] = array_map('strval', $numbered);
                // A generated archive proves the term and its route but carries no
                // source presentation: the template hierarchy serves it.
                if ($term['archive']['generated']) {
                    unset($entity['archive']['presentation_markup']);
                    $entity['_generated_archive'] = true;
                }
                $result['entities'][] = $entity + array('evidence' => array('membership' => true, 'name' => true, 'archive' => true), 'provenance' => DeclaredContent::PROVENANCE);
            }
        }
        return $result;
    }

    /**
     * Tags that posts' own `rel="tag"` links name, by slug then name, with
     * their posts. A captured tag archive keeps its own proof.
     *
     * @param array<int,array<string,mixed>> $documents @param array<string,mixed> $routeBySource @param array<string,array<int,array<string,mixed>>> $linksBySource @param array<string,bool> $chromeSlots
     * @return array<string,array<string,list<string>>>
     */
    private static function linkedTags(array $documents, array $routeBySource, array $linksBySource, array $chromeSlots, \Closure $postAt): array
    {
        $captured = array();
        foreach ($routeBySource as $route) if (null !== ($segment = self::tagSegment((string) $route))) $captured[$segment] = true;
        $posts = array();
        $repeats = array();
        foreach ($documents as $document) {
            $source = $document['source_path'] ?? null;
            if (!is_string($source) || 'post' !== ($document['metadata']['post_type'] ?? null)) continue;
            $posts[$source] = array_filter($linksBySource[$source], static fn(array $link): bool => isset($link['tag']));
            foreach ($posts[$source] as $link) $repeats[$link['slot']][$link['href']][$source] = true;
        }
        $tags = array();
        foreach ($posts as $source => $links) foreach ($links as $link) {
            $segment = self::tagSegment((string) preg_replace('~/index\.html$~', '', $link['href']));
            if (null === $segment || mb_strlen($link['label'], 'UTF-8') > 200) continue;
            // Outside an article element, a slot that lists posts or a link
            // every post repeats is chrome.
            $inArticle = $link['tag']['article'];
            if (!$inArticle && (isset($chromeSlots[$link['slot']]) || (count($posts) > 1 && count($repeats[$link['slot']][$link['href']]) === count($posts)))) continue;
            // The nearest linked posts: exactly one titles a related card.
            foreach ($link['tag']['beside'] as $hrefs) {
                $others = array();
                foreach ($hrefs as $href) if (null !== ($other = $postAt($href)) && $source !== $other['source_path']) $others[$other['source_path']] = true;
                if (array() === $others) continue;
                if (!$inArticle || 1 === count($others)) continue 2;
                break;
            }
            $slug = PageRoute::utf8LinkPath($segment);
            if (!RouteSlug::isPublicTermSlug($slug)) $slug = RouteSlug::publicSegment($segment);
            if (isset($captured[$slug]) || !RouteSlug::isPublicTermSlug($slug)) continue;
            $tags[$slug][$link['label']][$source] = true;
        }
        foreach ($tags as &$names) foreach ($names as &$sources) {
            $sources = array_map('strval', array_keys($sources));
            sort($sources, SORT_STRING);
        }
        unset($names, $sources);
        return $tags;
    }

    /**
     * Link slots that hold a menu of term archives on posts, and the labels
     * those menus give each archive. A menu prints the same two or more
     * archives on every post that has it, while posts print their own terms
     * elsewhere, in a slot that varies from post to post. Without such a slot
     * the repeated links may be the posts' own terms, so they stay proof.
     *
     * @param array<int,array<string,mixed>> $documents @param array<string,array<int,array{href:string,label:string,slot:string}>> $linksBySource @param array<string,string> $routeByLinkPath
     * @return array{slots:array<string,true>,labels:array<string,array<string,true>>}
     */
    private static function termMenus(array $documents, array $linksBySource, array $routeByLinkPath): array
    {
        $labels = array();
        $termsBySlot = array();
        foreach ($documents as $document) {
            $source = $document['source_path'] ?? null;
            if (!is_string($source) || 'post' !== ($document['metadata']['post_type'] ?? null)) continue;
            foreach ($linksBySource[$source] as $link) {
                $route = $routeByLinkPath[$link['href']] ?? (string) preg_replace('~/index\.html$~', '', $link['href']);
                if (!self::isTermRoute($route)) continue;
                $taxonomy = null === self::tagSegment($route) ? 'category' : 'post_tag';
                $termsBySlot[$taxonomy][$link['slot']][$source][$route] = true;
                $labels[$link['slot']][$route][$link['label']] = true;
            }
        }
        $menus = array('slots' => array(), 'labels' => array());
        foreach ($termsBySlot as $slots) {
            $repeated = array();
            $ownTerms = array();
            foreach ($slots as $slot => $termsByPost) {
                $terms = reset($termsByPost);
                $same = array() === array_filter($termsByPost, static fn(array $other): bool => array() !== array_diff_key($terms, $other) || array() !== array_diff_key($other, $terms));
                if (!$same) $ownTerms += $termsByPost;
                elseif (count($termsByPost) > 1) $repeated[$slot] = $termsByPost;
            }
            // A lone link is a menu's too when a menu names its archive: an
            // overflow list or another device's copy. Longest slots go first.
            uasort($repeated, static fn(array $a, array $b): int => count(reset($b)) <=> count(reset($a)));
            foreach ($repeated as $slot => $termsByPost) {
                if (count(array_intersect_key($termsByPost, $ownTerms)) < 2 || (1 === count($labels[$slot]) && !isset($menus['labels'][array_key_first($labels[$slot])]))) continue;
                $menus['slots'][$slot] = true;
                foreach ($labels[$slot] as $route => $names) $menus['labels'][$route] = ($menus['labels'][$route] ?? array()) + $names;
            }
        }
        return $menus;
    }

    /** The term segment of a tag archive route, or null for any other route. */
    private static function tagSegment(string $route): ?string
    {
        return self::isTermRoute($route) && preg_match(self::TERM_ROUTE, $route, $match) && in_array($match[1], array('tag', 'tags'), true) ? $match[2] : null;
    }

    /**
     * WordPress names a term archive in its body classes: `archive`, the
     * taxonomy, and `<taxonomy>-<class>`, where the class is the slug through
     * `sanitize_html_class()` (percent-encoded octets and other characters
     * removed), or the term id when nothing of the slug survives, as for a
     * slug written wholly in a non-Latin script.
     */
    private static function hasTermBodyIdentity(array $document, string $taxonomyClass, string $slug): bool
    {
        $classes = DocumentRootContext::bodyClasses($document);
        if (!in_array('archive', $classes, true) || !in_array($taxonomyClass, $classes, true)) return false;
        $class = (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) preg_replace('/%[a-fA-F0-9]{2}/', '', $slug));
        if ('' !== trim($class, '-') && !is_numeric($class)) return in_array($taxonomyClass . '-' . $class, $classes, true);
        return array() !== preg_grep('/^' . preg_quote($taxonomyClass, '/') . '-[1-9][0-9]*$/', $classes);
    }

    /**
     * Posts an identity-proven archive enumerates in its own listing, across
     * the archive and its numbered captures that carry the same identity.
     * WordPress single posts often print only their primary term, so these
     * members have no reciprocal link. A listing link counts only in a slot
     * that lists no posts on any single post (shared chrome), and, across two
     * or more views, only when its slot does not repeat it on every view: a
     * paginated listing enumerates an entry once, a widget repeats it.
     *
     * @param array<string,array<string,mixed>> $views @param array<string,array<int,array{href:string,label:string,slot:string}>> $linksBySource @param array<string,bool> $chromeSlots
     * @return array{members:list<string>,entries_by_view:array<string,int>}
     */
    private static function listingMembers(array $views, string $taxonomyClass, string $slug, array $linksBySource, array $chromeSlots, \Closure $postAt): array
    {
        $views = array_filter($views, static fn(array $view): bool => self::hasTermBodyIdentity($view, $taxonomyClass, $slug));
        $viewsByEntry = array();
        foreach ($views as $view) {
            $viewSource = (string) ($view['source_path'] ?? '');
            foreach ($linksBySource[$viewSource] ?? array() as $link) {
                if (isset($chromeSlots[$link['slot']])) continue;
                $post = $postAt($link['href']);
                if (null !== $post) $viewsByEntry[(string) $post['source_path']][$link['slot']][$viewSource] = true;
            }
        }
        $members = array();
        $entriesByView = array();
        foreach ($viewsByEntry as $postSource => $slots) {
            $listedOn = array();
            foreach ($slots as $slotViews) if (count($views) < 2 || count($slotViews) < count($views)) $listedOn += $slotViews;
            if (array() === $listedOn) continue;
            $members[] = (string) $postSource;
            foreach (array_keys($listedOn) as $viewSource) $entriesByView[(string) $viewSource] = ($entriesByView[(string) $viewSource] ?? 0) + 1;
        }
        return array('members' => $members, 'entries_by_view' => $entriesByView);
    }

    /**
     * Numbered captures the proven membership cannot fill. WordPress fills
     * every page before the last, so the first page's proven entries are a
     * lower bound on the page size, and page N is served only when more than
     * (N - 1) pages' worth of members exist. The bound under-reports rather
     * than flagging a page WordPress would serve.
     *
     * @param array<string,array<string,mixed>> $views @param array<string,int> $entriesByView
     * @return list<string>
     */
    private static function unreachablePages(array $views, string $route, array $entriesByView, int $memberCount): array
    {
        $pageSize = $entriesByView[(string) ($views[$route]['source_path'] ?? '')] ?? 0;
        if (0 === $pageSize) return array();
        $unreachable = array();
        foreach ($views as $viewRoute => $view) {
            if (!preg_match('~^' . preg_quote($route, '~') . '/page/([1-9][0-9]{0,5})$~', (string) $viewRoute, $page)) continue;
            if ($memberCount <= ((int) $page[1] - 1) * $pageSize) $unreachable[(int) $page[1]] = (string) $viewRoute;
        }
        ksort($unreachable);
        return array_values($unreachable);
    }

    /** A canonical term slug for a declared name without a captured archive route. */
    private static function termSlug(string $name): string
    {
        // Keep the existing ASCII name separators and punctuation-only fallback.
        $segment = preg_match('/[\x80-\xff]/', $name)
            ? str_replace('_', '-', $name)
            : trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-');
        if ('' === $segment) return 'term-' . substr(hash('sha256', $name), 0, 12);
        return rtrim(substr(RouteSlug::publicSegment($segment), 0, 200), '-');
    }

    /** Parent-route sections share the archive term contract, without claiming an archive. */
    public static function sections(array $pages, array $entities, string $sourceOrigin = ''): array
    {
        $sections = array();
        foreach ($pages as $page) {
            if ('post' !== ($page['post_type'] ?? null) || !empty($page['synthetic'])) continue;
            // An entry nested below its listing sits in a folder of its own
            // (an id), which groups nothing.
            if (in_array(ContentDecisions::LISTING_ANCESTOR, array_column($page['content_decision']['evidence'] ?? array(), 'source'), true)) continue;
            $parent = ArtifactPath::directory($page['route']['path']);
            // Calendar permalink parents are core date archives, not categories.
            if (preg_match('~^/[0-9]{4}(?:/(?:0[1-9]|1[0-2])(?:/(?:0[1-9]|[12][0-9]|3[01]))?)?$~', $parent)) continue;
            $sections[$parent][] = $page['source_path'];
        }
        if (count($sections) < 2) return array();
        $result = array();
        foreach ($sections as $route => $members) {
            sort($members, SORT_STRING);
            foreach ($entities as $entity) {
                if ('category' !== ($entity['taxonomy'] ?? null)) continue;
                $existing = $entity['membership_source_paths'];
                sort($existing, SORT_STRING);
                if ($existing === $members) {
                    $result[$route] = $entity;
                    continue 2;
                }
            }
            $slug = PageRoute::slug($route);
            if (!RouteSlug::isPublicTermSlug($slug)) continue;
            // Never give a different membership the identity of an existing term.
            foreach (array_merge($entities, array_values($result)) as $entity) if ('category' === ($entity['taxonomy'] ?? null) && $slug === $entity['slug']) continue 2;
            $name = '';
            foreach ($pages as $page) if ($route === ($page['route']['path'] ?? null)) $name = ReciprocalArchiveProof::heading((string) ($page['canonical_block_markup'] ?? ''));
            if ('' === $name) foreach ($pages as $page) foreach (ReciprocalArchiveProof::links((string) ($page['canonical_block_markup'] ?? ''), $sourceOrigin) as $link) if (rtrim($link['href'], '/') === $route && '' !== $link['label']) { $name = $link['label']; break 2; }
            if ('' === $name) $name = ucwords(str_replace('-', ' ', rawurldecode($slug)));
            $result[$route] = array('kind' => 'taxonomy_term', 'taxonomy' => 'category', 'slug' => $slug, 'name' => $name, 'membership_source_paths' => $members, 'evidence' => array('membership' => true, 'name' => true));
        }
        return $result;
    }

    /** The retained head title is authoritative; source HTML also supports direct projection. */
    private static function documentTitle(array $document): string
    {
        $title = $document['document_metadata']['title'] ?? null;
        if (!is_string($title)) {
            preg_match('~<title\\b[^>]*>(.*?)</title>~is', (string) ($document['html'] ?? ''), $match);
            $title = html_entity_decode(strip_tags($match[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return trim(preg_replace('/\\s+/u', ' ', $title) ?? '');
    }

    private static function titleLeadsWith(string $title, string $label): bool
    {
        return '' !== trim($label) && 1 === preg_match('~^' . preg_quote($label, '~') . '(?:$|\s+[—–|:·•-]\s)~u', $title);
    }

    /** Strip only a site-name suffix corroborated by titles on other documents. */
    private static function sharedTitleSuffix(array $documents): string
    {
        $counts = array();
        foreach ($documents as $document) {
            if (preg_match('~^.+ (?:–|\\||-) ([^|]+)$~u', self::documentTitle($document), $match)) $counts[$match[1]] = ($counts[$match[1]] ?? 0) + 1;
        }
        $shared = array_keys(array_filter($counts, static fn(int $count): bool => $count > 1));
        return 1 === count($shared) ? (string) $shared[0] : '';
    }

    /** Only explicit CollectionPage names can corroborate a descriptive heading. @param array<string,mixed> $archive */
    private static function collectionNames(array $archive): array
    {
        $names = array();
        $collect = static function (mixed $value) use (&$collect, &$names): void {
            if (!is_array($value)) return;
            $types = array_map(static fn($type): string => is_string($type) ? (string) preg_replace('~^https?://schema\\.org/~', '', $type) : '', (array) ($value['@type'] ?? array()));
            if (in_array('CollectionPage', $types, true) && is_string($value['name'] ?? null)) $names[] = trim(preg_replace('/\s+/u', ' ', $value['name']) ?? '');
            foreach ($value as $child) if (is_array($child)) $collect($child);
        };
        foreach (JsonLd::records($archive) as $record) $collect($record);
        return array_values(array_unique($names));
    }

    /**
     * Each pagination capture of an archive, keyed by source path, with the
     * archive source that owns it.
     *
     * @param array{entities:array<int,array<string,mixed>>,pagination_source_paths_by_archive:array<string,array<int,string>>} $projection
     * @return array<string,string>
     */
    public static function paginationOwners(array $projection): array
    {
        $owners = array();
        foreach ($projection['entities'] as $taxonomyEntity) {
            $archiveSource = $taxonomyEntity['archive']['source_path'] ?? null;
            if (null === $archiveSource) continue;
            foreach ($projection['pagination_source_paths_by_archive'][$archiveSource] ?? array() as $paginationSource) $owners[$paginationSource] = $archiveSource;
        }
        return $owners;
    }

    /**
     * Probes presentation with the final plan's canonical listing projection.
     * An archive whose probed listing renders no query loop declines its
     * presentation. Entity ownership is already proven independently and
     * survives a declined presentation, including ownership of numbered
     * captures.
     *
     * @param array<string,mixed> $projection
     * @param array<int,array<string,mixed>> $preflightPages
     * @return array<string,mixed>
     */
    public static function withPreflightPresentation(array $projection, array $preflightPages): array
    {
        $preflightBySource = array_column($preflightPages, null, 'source_path');
        $projectedTaxonomyEntities = array();
        foreach ($projection['entities'] as $taxonomyEntity) {
            $archiveSource = $taxonomyEntity['archive']['source_path'] ?? null;
            if (null !== $archiveSource && !str_contains((string) ($preflightBySource[$archiveSource]['canonical_block_markup'] ?? ''), '<!-- wp:query ')) {
                unset($taxonomyEntity['archive']['presentation_markup']);
            }
            $projectedTaxonomyEntities[] = $taxonomyEntity;
        }
        $projection['entities'] = self::retainProvenParents($projectedTaxonomyEntities, $projection['diagnostics']);
        return $projection;
    }

    /**
     * Settles each archive's presentation on its final page. An archive with
     * no page is dropped. One that renders no query loop keeps its captured
     * presentation and static cards, with a warning.
     *
     * @param array<string,mixed> $projection
     * @param array<int,array<string,mixed>> $pages
     * @return array<string,mixed>
     */
    public static function withSettledPresentation(array $projection, array $pages): array
    {
        $projectedTaxonomyEntities = array();
        foreach ($projection['entities'] as $taxonomyEntity) {
            // An entity proven without an archive has no presentation to settle.
            if (!isset($taxonomyEntity['archive'])) {
                $projectedTaxonomyEntities[] = $taxonomyEntity;
                continue;
            }
            foreach ($pages as $page) if (($page['source_path'] ?? null) === $taxonomyEntity['archive']['source_path']) {
                if (isset($taxonomyEntity['_generated_archive'])) {
                    unset($taxonomyEntity['_generated_archive']);
                    $projectedTaxonomyEntities[] = $taxonomyEntity;
                    continue 2;
                }
                if (!str_contains((string) ($page['canonical_block_markup'] ?? ''), '<!-- wp:query ')) {
                    $message = 'The archive renders its captured presentation and static cards rather than a live query because the listing could not be converted to an inherited native query loop.';
                    $projection['diagnostics'][] = array('code' => 'wordpress_site_plan_' . self::archiveDiagnosticKind($taxonomyEntity) . '_archive_presentation_static', 'severity' => 'warning', 'message' => $message, 'source_path' => $taxonomyEntity['archive']['source_path'], 'source_route' => $taxonomyEntity['archive']['source_route']);
                }
                if (strlen((string) $page['canonical_block_markup']) > ArchiveEntities::PRESENTATION_MAX_BYTES) {
                    $projection['diagnostics'][] = self::oversizedPresentationDiagnostic($taxonomyEntity);
                    unset($taxonomyEntity['archive']['presentation_markup']);
                } elseif ('' !== trim($page['canonical_block_markup'])) $taxonomyEntity['archive']['presentation_markup'] = $page['canonical_block_markup'];
                else unset($taxonomyEntity['archive']['presentation_markup']);
                $projectedTaxonomyEntities[] = $taxonomyEntity;
                continue 2;
            }
        }
        $projection['entities'] = self::retainProvenParents($projectedTaxonomyEntities, $projection['diagnostics']);
        return $projection;
    }

    /**
     * Keeps the terms a plan can carry: archive-backed terms first, then the
     * terms with the most posts, with ties in taxonomy and slug order. A
     * hierarchical category is kept only together with its ancestors. Kept
     * entities stay in projection order; a warning counts the omitted terms.
     *
     * @param array<string,mixed> $projection
     * @return array<string,mixed>
     */
    public static function withinTermBound(array $projection): array
    {
        $terms = array_filter($projection['entities'], static fn(array $entity): bool => 'taxonomy_term' === $entity['kind']);
        if (count($terms) <= ArchiveEntities::MAX_TERMS) return $projection;
        $indexByTerm = array();
        foreach ($terms as $index => $term) $indexByTerm[$term['taxonomy'] . ':' . $term['slug']] = $index;
        $ranked = $terms;
        uasort($ranked, static fn(array $a, array $b): int => isset($b['archive']) <=> isset($a['archive'])
            ?: count($b['membership_source_paths']) <=> count($a['membership_source_paths'])
            ?: strcmp($a['taxonomy'] . ':' . $a['slug'], $b['taxonomy'] . ':' . $b['slug']));
        $kept = array();
        foreach (array_keys($ranked) as $index) {
            $lineage = array();
            while (null !== $index && !isset($kept[$index]) && !isset($lineage[$index])) {
                $lineage[$index] = true;
                $index = isset($terms[$index]['parent']) ? $indexByTerm[$terms[$index]['taxonomy'] . ':' . $terms[$index]['parent']] ?? null : null;
            }
            if (count($kept) + count($lineage) <= ArchiveEntities::MAX_TERMS) $kept += $lineage;
        }
        $projection['entities'] = array_values(array_diff_key($projection['entities'], array_diff_key($terms, $kept)));
        $projection['diagnostics'][] = array('code' => 'wordpress_site_plan_taxonomy_terms_exceed_bound', 'severity' => 'warning', 'message' => (count($terms) - count($kept)) . ' of ' . count($terms) . ' taxonomy terms exceed the plan\'s ' . ArchiveEntities::MAX_TERMS . '-term bound and are not imported. Terms with a captured archive are kept first, then the terms with the most posts.');
        return $projection;
    }

    private static function archiveDiagnosticKind(array $entity): string
    {
        return 'taxonomy_term' === $entity['kind'] ? 'taxonomy' : $entity['kind'];
    }

    /** An archive whose captured presentation exceeds the plan bound renders through the theme's default archive template. */
    private static function oversizedPresentationDiagnostic(array $entity): array
    {
        return array('code' => 'wordpress_site_plan_' . self::archiveDiagnosticKind($entity) . '_archive_presentation_oversized', 'severity' => 'warning', 'message' => 'The captured archive presentation exceeds ' . ArchiveEntities::PRESENTATION_MAX_BYTES . ' bytes, so the archive renders through the default archive template.', 'source_path' => $entity['archive']['source_path'] ?? null, 'source_route' => $entity['archive']['source_route'] ?? null);
    }

    /**
     * Gives each archive the markup of the theme template that renders it.
     *
     * @param array<string,mixed> $projection
     * @param array<int,array<string,mixed>> $templates
     * @return array<string,mixed>
     */
    public static function withArchivePresentation(array $projection, array $templates): array
    {
        foreach ($projection['entities'] as &$taxonomyEntity) foreach ($templates as $template) if (isset($taxonomyEntity['archive']) && $taxonomyEntity['archive']['source_path'] === ($template['source_path'] ?? null) && TemplateSlugs::forArchive($taxonomyEntity) === ($template['slug'] ?? null)) {
            if (strlen((string) $template['canonical_block_markup']) > ArchiveEntities::PRESENTATION_MAX_BYTES) {
                $projection['diagnostics'][] = self::oversizedPresentationDiagnostic($taxonomyEntity);
                unset($taxonomyEntity['archive']['presentation_markup']);
            } else $taxonomyEntity['archive']['presentation_markup'] = $template['canonical_block_markup'];
            continue 2;
        }
        unset($taxonomyEntity);
        return $projection;
    }

    /** Shared captures reference the template instead of repeating its markup. */
    public static function withSharedTagPresentation(array $projection, array $templates): array
    {
        $shared = array_column($templates, null, 'slug')['tag']['shared_tag_archives'] ?? array();
        $members = array_fill_keys(array_column($shared, 'source_path'), true);
        foreach ($projection['entities'] as &$entity) {
            if (!isset($members[$entity['archive']['source_path'] ?? ''])) continue;
            unset($entity['archive']['presentation_markup']);
            $entity['archive']['shared_template'] = 'tag';
        }
        unset($entity);
        return $projection;
    }

    /** An archive's recorded presentation is its template's, once shared chrome has left that template. */
    public static function withFinalPresentation(array $projection, array $templates): array
    {
        $markups = array_column($templates, 'canonical_block_markup', 'slug');
        foreach ($projection['entities'] as &$entity) {
            if (!isset($entity['archive']['presentation_markup'])) continue;
            $entity['archive']['presentation_markup'] = $markups[TemplateSlugs::forArchive($entity)] ?? $entity['archive']['presentation_markup'];
        }
        unset($entity);
        return $projection;
    }

    /** Remove descendants if a parent's native query presentation was subsequently declined. */
    public static function retainProvenParents(array $entities, array &$diagnostics): array
    {
        $byTerm = array();
        // Authors and dates share presentation but have no term hierarchy.
        foreach ($entities as $entity) $byTerm[($entity['taxonomy'] ?? $entity['kind']) . ':' . ($entity['slug'] ?? $entity['archive']['source_route'])] = $entity;
        do {
            $changed = false;
            foreach ($byTerm as $key => $entity) {
                if (!isset($entity['parent']) || isset($byTerm[($entity['taxonomy'] ?? $entity['kind']) . ':' . $entity['parent']])) continue;
                $diagnostics[] = self::missingParentDiagnostic($entity['archive']['source_path'], $entity['archive']['source_route'], ArtifactPath::directory($entity['archive']['source_route']));
                unset($byTerm[$key]);
                $changed = true;
            }
        } while ($changed);
        return array_values($byTerm);
    }

    private static function missingParentDiagnostic(string $source, string $route, string $parentRoute): array
    {
        return array('code' => 'wordpress_site_plan_taxonomy_archive_unproven_parent', 'severity' => 'info', 'message' => 'The category archive stays unproven because its parent archive ' . $parentRoute . ' is not proven.', 'source_path' => $source, 'source_route' => $route);
    }

    /** A candidate must already spell the route and slug the canonical plan accepts, or the evidence stays unproven instead of failing the whole plan. */
    private static function supportedTermSpelling(string $route, string $slug): bool
    {
        return ArchiveEntities::isTaxonomyArchiveRoute($route) && RouteSlug::isPublicTermSlug($slug);
    }
}
