<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\RenderEquivalentMarkup;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/** Consolidate the most common proven tag design without flattening archive variants. */
final class SharedTagTemplate
{
    /**
     * @param list<array<string,mixed>> $templates
     * @param list<array<string,mixed>> $entities
     * @param list<array<string,mixed>> $pages
     * @param list<array<string,mixed>> $declarations
     * @param list<array<string,mixed>> $records
     * @return list<array<string,mixed>>
     */
    public static function fold(array $templates, array $entities, array $pages, array &$declarations, array &$records): array
    {
        if (in_array('tag', array_column($templates, 'slug'), true)) return $templates;
        $archiveSources = array();
        foreach ($templates as $template) {
            if ('post_tag' === ($template['taxonomy_archive']['taxonomy'] ?? null)) $archiveSources[$template['source_path']] = true;
        }
        if (count($archiveSources) < 2) return $templates;
        $bindings = array();
        foreach ($declarations as $di => $declaration) {
            $payload = $declaration['payload'] ?? array();
            $entitiesInDeclaration = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null) ? RuntimeEntityManifest::resolve($payload, $records) : ($payload['entities'] ?? array());
            foreach ($entitiesInDeclaration as $ei => $entity) foreach ($entity['bindings'] ?? array() as $bi => $binding) {
                if (!isset($archiveSources[$binding['source_path']])) continue;
                $bindings[$binding['source_path']][] = array('declaration' => $di, 'entity' => $ei, 'binding' => $bi, 'anchor' => $binding, 'key' => EntityEquivalence::key($entity, $declaration['type'] ?? ''));
            }
        }
        $terms = array();
        foreach ($entities as $entity) if ('post_tag' === ($entity['taxonomy'] ?? null)) $terms[$entity['slug']] = $entity;
        $posts = array_column($pages, null, 'source_path');
        $groups = array();
        foreach ($templates as $index => $template) {
            $archive = $template['taxonomy_archive'] ?? null;
            if ('post_tag' !== ($archive['taxonomy'] ?? null)) continue;
            $markup = $template['canonical_block_markup'];
            $size = ArchivePageSizes::capturedSize($markup);
            if (0 === $size) continue;
            $term = $terms[$archive['slug']] ?? null;
            if (null === $term) continue;
            $routes = array();
            foreach ($term['membership_source_paths'] as $source) {
                if (isset($posts[$source]['route']['path'])) $routes[] = $posts[$source]['route']['path'];
            }
            $design = self::design($markup, $term['name'], $archive['source_route'], $routes);
            if (null === $design) continue;
            $claims = self::claims($bindings[$template['source_path']] ?? array(), $markup, $design);
            if (null === $claims) continue;
            // Identical markup is not enough: the same provider entities must
            // own the same occurrences on every captured member.
            $signature = hash('sha256', serialize(array_map(static fn(array $claim): array => array($claim['declaration'], $claim['key'], $claim['anchor']['position']['length'], $claim['anchor']['leaf'] ?? null), $claims)));
            $groups[$design][$signature][$index] = array('archive' => array('slug' => $archive['slug'], 'source_path' => $template['source_path'], 'page_size' => $size), 'claims' => $claims, 'routes' => $routes, 'name' => $term['name']);
        }
        $design = '';
        $members = array();
        foreach ($groups as $candidate => $variants) foreach ($variants as $group) {
            if (count($group) > count($members) || (count($group) === count($members) && strcmp($candidate, $design) < 0)) {
                $design = $candidate;
                $members = $group;
            }
        }
        // Captures of one design can differ in the per-document seeds of engine
        // markers, and in the header and footer around the archive. Each
        // capture's stylesheets name its own markers, so one represents the
        // design and the others keep their templates.
        if (count($members) < 2) {
            $markups = array_column($templates, 'canonical_block_markup');
            [$design, $members] = self::representative($groups, $markups);
            if (array() === $members) [$design, $members] = self::representative($groups, $markups, true);
        }
        if (array() === $members) return $templates;
        $first = array_key_first($members);
        $shared = $templates[$first];
        // A single representative does not have to discard any of its card's
        // attributes to serve new tags. Keep them, including the fallback
        // excerpt length if a newly authored post has no captured excerpt.
        if (1 === count($members)) {
            $member = $members[$first];
            $presentation = self::design($shared['canonical_block_markup'], $member['name'], $shared['taxonomy_archive']['source_route'], $member['routes'], normalizeCard: false);
            if (null === $presentation) return $templates;
            $claims = self::claims($bindings[$shared['source_path']] ?? array(), $shared['canonical_block_markup'], $presentation);
            if (null === $claims) return $templates;
            $design = $presentation;
            $members[$first]['claims'] = $claims;
        }
        unset($shared['taxonomy_archive']);
        $shared['slug'] = 'tag';
        $shared['target_path'] = 'templates/tag.html';
        $shared['reconciliation_identity'] = WordPressSitePlan::identity('template', $shared['source_path'], $shared['target_path']);
        $shared['canonical_block_markup'] = $design;
        $shared['content_hash'] = WordPressSitePlan::contentHash($design);
        $shared['shared_tag_archives'] = array_column($members, 'archive');
        if (array() !== $members[$first]['claims']) {
            $projection = RuntimeEntityManifest::project($declarations, $records, static fn(array $inline): array => self::shareClaims($inline, array_column($members, 'claims'), $shared['source_path']));
            $declarations = $projection['declarations'];
            $records = $projection['records'];
        }
        return array_values(array_diff_key(array_replace($templates, array($first => $shared)), array_diff_key($members, array($first => true))));
    }

    /**
     * One capture of the design most archives share apart from marker seeds and
     * the site header and footer, or none when no two archives share one. A new
     * tag gets the header and footer most of them have, or else the template
     * parts most of the site's templates render.
     *
     * @param array<string,array<string,array<int,array<string,mixed>>>> $groups
     * @param list<string> $markups Every template of the site.
     * @param bool $ignoreObservations Only after the stricter comparison finds no donor.
     * @return array{string,array<int,array<string,mixed>>} Its design, and the capture by template index.
     */
    private static function representative(array $groups, array $markups, bool $ignoreObservations = false): array
    {
        $families = array();
        foreach ($groups as $design => $variants) {
            $design = (string) $design;
            [$body, $chrome, $parts] = self::withoutSiteChrome($design);
            $pagers = 0;
            if ($ignoreObservations) $body = self::withoutOwnPager($body, $pagers);
            if ($ignoreObservations) $body = self::withoutSelectedImageSource(self::withoutCardObservations($body));
            $family = hash('sha256', EngineMarker::withoutDocumentSeeds($body));
            $chrome = hash('sha256', EngineMarker::withoutDocumentSeeds($chrome));
            $siteUses = 0;
            foreach ($parts as $part) $siteUses += count(array_filter($markups, static fn(string $markup): bool => str_contains($markup, $part)));
            foreach ($variants as $group) foreach ($group as $index => $member) $families[$family][$index] = array('design' => $design, 'member' => $member, 'chrome' => $chrome, 'site_uses' => $siteUses, 'pagers' => $pagers);
        }
        $largest = array();
        foreach ($families as $family) if (count($family) > max(1, count($largest))) $largest = $family;
        if (array() === $largest) return array('', array());
        $uses = array_count_values(array_column($largest, 'chrome'));
        $order = array_keys($largest);
        usort($order, static fn(int $a, int $b): int => array(-$largest[$b]['pagers'], $uses[$largest[$b]['chrome']], $largest[$b]['site_uses'], $a) <=> array(-$largest[$a]['pagers'], $uses[$largest[$a]['chrome']], $largest[$a]['site_uses'], $b));
        return array($largest[$order[0]]['design'], array($order[0] => $largest[$order[0]]['member']));
    }

    /**
     * Split the site header and footer from an archive design, which keeps only
     * the place of each. One inside the main content or another section belongs
     * to that section, not to the site.
     *
     * @return array{string,string,list<string>} The archive, its site chrome, and that chrome's template part blocks.
     */
    private static function withoutSiteChrome(string $design): array
    {
        $body = $chrome = '';
        $end = $sections = 0;
        $parts = array();
        foreach ((new BlockMarkupIndex($design))->ranges() as $range) {
            $offset = $range['offset'];
            if ($offset < max($end, $sections) || !preg_match('~\G<!-- wp:(group|template-part|query) \{[^\n]*? /?-->~', $design, $opening, 0, $offset)) continue;
            $attrs = PostBlocks::sourceAttributes($opening[0]);
            $part = 'template-part' === $opening[1];
            $region = $attrs[$part ? 'area' : 'tagName'] ?? null;
            if (in_array($region, array('header', 'footer'), true)) {
                // An archive without this region is another design. Line breaks
                // around a template part are not.
                $body .= trim(substr($design, $end, $offset - $end)) . '<' . $region . '>';
                $chrome .= substr($design, $offset, $range['length']);
                $end = $offset + $range['length'];
                if ($part) $parts[] = $opening[0];
            } elseif ('query' === $opening[1] || in_array($attrs['tagName'] ?? null, array('main', 'article', 'aside', 'nav', 'section'), true)) {
                $sections = $offset + $range['length'];
            }
        }
        return array($body . trim(substr($design, $end)), $chrome, $parts);
    }

    /**
     * A pager beside the list links back to its own archive when the source
     * had no further page to show, and is empty or missing on other archives.
     * The loop pages itself, so the archives are one design either way.
     */
    private static function withoutOwnPager(string $body, int &$pagers): string
    {
        $index = new BlockMarkupIndex($body);
        $start = (int) strrpos($body, '<!-- /wp:query -->');
        $pagers = 0;
        $end = 0;
        $compared = '';
        foreach ($index->ranges() as $range) {
            if ($range['offset'] < max($start, $end)) continue;
            $slice = substr($body, $range['offset'], $range['length']);
            if ('group' !== PostBlocks::sourceBlockName($slice) || preg_match('/<(?:img|svg|video|audio|iframe|button|input)\b/i', $slice)) continue;
            $links = preg_match_all('/<a\b/i', $slice);
            if ($links !== substr_count($slice, 'href="#blocks-engine-archive-term"') || ('' !== ListingExcerptProjection::text(preg_replace('~<a\b.*?</a>~s', '', $slice) ?? ''))) continue;
            $compared .= substr($body, $end, $range['offset'] - $end);
            $pagers += $links;
            $end = $range['offset'] + $range['length'];
        }
        return $compared . substr($body, $end);
    }

    /**
     * Compare the reusable card design, not its sampled device attributes or
     * generated geometry carriers. This is used only to choose a donor; the
     * emitted markup and stylesheet context still come from the same capture.
     */
    private static function withoutCardObservations(string $body): string
    {
        $classes = static function (string $value): array {
            return preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        };
        $geometry = static fn(string $class): bool => 1 === preg_match('/^be-inline-geometry-[a-f0-9]{16}(?:-[a-f0-9]{16})?$/D', $class);
        return preg_replace_callback('~<!-- wp:post-template(?: \{[^\n]*?\})? -->.*?<!-- /wp:post-template -->~s', static function (array $card) use ($classes, $geometry): string {
            return preg_replace_callback('~<!--.*?-->|<([a-zA-Z][^\s/>]*)(?:[^<>"\']++|"[^"]*"|\'[^\']*\')*>~s', static function (array $piece) use ($classes, $geometry): string {
                if (isset($piece[1])) {
                    $attrs = HtmlTagScanner::attributes($piece[0]);
                    unset($attrs[CaptureEvidence::DEVICE_INLINE], $attrs[CaptureEvidence::DEVICE_CLASS]);
                    $kept = array();
                    $font = null;
                    foreach ($classes($attrs['class'] ?? '') as $class) {
                        if ($geometry($class)) continue;
                        if (preg_match('/^has-([a-z0-9-]+)-font-family$/D', $class, $preset)) $font = $preset[1];
                        else $kept[] = $class;
                    }
                    if (null !== $font && array() === CssRuleAnalyzer::declarations($attrs['style'] ?? '', array('font', 'font-family'))) {
                        $attrs['style'] = 'font-family:var(--wp--preset--font-family--' . $font . ');' . ($attrs['style'] ?? '');
                    }
                    if (array() === $kept) unset($attrs['class']); else $attrs['class'] = implode(' ', $kept);
                    if (isset($attrs['style'])) $attrs['style'] = RenderEquivalentMarkup::canonicalStyle($attrs['style']);
                    ksort($attrs, SORT_STRING);
                    return '<' . $piece[1] . HtmlSerialization::attributes($attrs, array_keys($attrs)) . (str_ends_with($piece[0], '/>') ? ' />' : '>');
                }
                if (!preg_match('~^<!-- wp:([^ ]+) \{.*\} /?-->$~sD', $piece[0], $block)) return $piece[0];
                $attrs = PostBlocks::sourceAttributes($piece[0]);
                if (is_string($attrs['className'] ?? null)) {
                    $className = implode(' ', array_filter($classes($attrs['className']), static fn(string $class): bool => !$geometry($class)));
                    if ('' === $className) unset($attrs['className']); else $attrs['className'] = $className;
                }
                if (is_array($attrs['metadata']['blocksEngineRuntimeAttributes'] ?? null)) {
                    unset($attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::DEVICE_INLINE], $attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::DEVICE_CLASS], $attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::RUNTIME_STATE_CLASSES]);
                    if (array() === $attrs['metadata']['blocksEngineRuntimeAttributes']) unset($attrs['metadata']['blocksEngineRuntimeAttributes']);
                }
                unset($attrs['metadata'][RenderMetadataVocabulary::DEVICE_DEPENDENT_PROPERTIES]);
                if (array() === ($attrs['metadata'] ?? null)) unset($attrs['metadata']);
                $family = $attrs['fontFamily'] ?? null;
                if (is_string($family) && !isset($attrs['style']['typography']['fontFamily'])) {
                    $attrs['style']['typography']['fontFamily'] = 'var:preset|font-family|' . $family;
                    unset($attrs['fontFamily']);
                }
                ChromeIdentity::ksortRecursive($attrs);
                return '<!-- wp:' . $block[1] . ($attrs ? ' ' . BlockAttributes::encode($attrs) : '') . (str_ends_with($piece[0], '/-->') ? ' /-->' : ' -->');
            }, $card[0]) ?? $card[0];
        }, $body) ?? $body;
    }

    /** Compare an image's candidate set, not which member a capture used as its src. */
    private static function withoutSelectedImageSource(string $markup): string
    {
        return preg_replace_callback('~(<!-- wp:image \{[^\n]*?\} -->)(.*?)(<!-- /wp:image -->)~s', static function (array $image): string {
            $attrs = PostBlocks::sourceAttributes($image[1]);
            $selection = $attrs['metadata']['blocksEngineImageSelection'] ?? array();
            // A picture can select a different image rather than another
            // rendition of this one. Require the plain img's own candidate set.
            $src = $selection['src'] ?? null;
            $srcset = $selection['srcset'] ?? null;
            if (!is_string($src) || !is_string($srcset) || isset($selection['picture']) || isset($selection['sources'])) return $image[0];
            $candidates = SrcsetParser::parse($srcset);
            if (!in_array($src, array_column($candidates, 'url'), true)) return $image[0];
            // With density descriptors, src can supply an implicit 1x. It is
            // redundant only if the set already supplies it (or uses widths).
            $descriptors = array_column($candidates, 'descriptor');
            $widths = array() === array_filter($descriptors, static fn(string $d): bool => !preg_match('/^[1-9]\d*w$/D', $d));
            $densities = array() === array_filter($descriptors, static fn(string $d): bool => '' !== $d && !preg_match('/^\d*\.?\d+x$/D', $d));
            if (!$widths && !($densities && (in_array('', $descriptors, true) || in_array('1x', $descriptors, true)))) return $image[0];
            $tags = HtmlTagScanner::scan($image[2], 'img');
            if (1 !== count($tags)) return $image[0];
            $saved = HtmlTagScanner::attributes($tags[0]['tag']);
            if (($saved['src'] ?? null) !== $src) return $image[0];
            unset($saved['src']);
            $tag = '<img' . HtmlSerialization::attributes($saved, array_keys($saved)) . ' />';
            unset($attrs['metadata']['blocksEngineImageSelection']['src']);
            $body = substr_replace($image[2], $tag, $tags[0]['offset'], strlen($tags[0]['tag']));
            return '<!-- wp:image ' . BlockAttributes::encode($attrs) . ' -->' . $body . $image[3];
        }, $markup) ?? $markup;
    }

    /** Index complete, disjoint claims by their byte offsets in the shared design. */
    private static function claims(array $bindings, string $markup, string $design): ?array
    {
        if (array() === $bindings) return array();
        $claims = array();
        $index = new BlockMarkupIndex($design);
        foreach ($bindings as $ref) {
            // A multi-placement entity or a script supersession proof cannot be
            // collapsed as a whole. Leave the archive's override in place.
            if (null === $ref['key']) return null;
            $anchor = $ref['anchor'];
            if (1 !== $anchor['occurrence'] || 1 !== substr_count($markup, $anchor['search_block_markup'])) return null;
            $search = $anchor['search_block_markup'];
            if (1 !== substr_count($design, $search)) return null;
            $binding = BindingAnchors::atOffset($anchor, $index, (int) strpos($design, $search));
            if (null === $binding) return null;
            $offset = $binding['position']['offset'];
            if (isset($claims[$offset])) return null;
            $claims[$offset] = array_replace($ref, array('anchor' => $binding));
        }
        ksort($claims, SORT_NUMERIC);
        $end = 0;
        foreach ($claims as $offset => $claim) {
            if ($offset < $end) return null;
            $end = $offset + $claim['anchor']['position']['length'];
        }
        return $claims;
    }

    /** Keep the representative's entity for each occurrence, with all fallback identities it replaces. */
    private static function shareClaims(array $declarations, array $members, string $source): array
    {
        $touched = array();
        foreach ($members[0] as $offset => $ref) {
            $di = $ref['declaration'];
            $kept = &$declarations[$di]['payload']['entities'][$ref['entity']];
            $anchor = $ref['anchor'];
            $anchor['source_path'] = $source;
            $kept['bindings'][$ref['binding']] = $anchor;
            $identities = array();
            foreach ($members as $index => $claims) {
                $ei = $claims[$offset]['entity'];
                $entity = $declarations[$di]['payload']['entities'][$ei];
                foreach (array_merge(array($entity['fallback_identity'] ?? null), $entity['replaced_fallback_identities'] ?? array()) as $identity) {
                    if (is_string($identity) && '' !== $identity) $identities[$identity] = true;
                }
                if (0 !== $index) {
                    unset($declarations[$di]['payload']['entities'][$ei]);
                    $touched[$di] = true;
                }
            }
            if (count($identities) > 1) {
                $replaced = array_keys($identities);
                sort($replaced, SORT_STRING);
                $kept['replaced_fallback_identities'] = $replaced;
            }
            unset($kept);
        }
        foreach (array_keys($touched) as $di) $declarations[$di]['payload']['entities'] = array_values($declarations[$di]['payload']['entities']);
        return $declarations;
    }

    /** @return array<string,array<string,mixed>> Reporting views for each represented capture, not binding targets. */
    public static function reportingSources(array $templates): array
    {
        $sources = array();
        foreach ($templates as $template) {
            // A generated template's binding path does not represent another capture.
            $generated = 'generated_native_lifecycle' === ($template['source_relation'] ?? null) && ($template['source_path'] ?? null) === 'wordpress-site-plan/' . ($template['target_path'] ?? '');
            if (is_string($template['source_path'] ?? null) && !$generated) $sources[$template['source_path']] = $template;
            $members = $template['shared_tag_archives'] ?? null;
            if (!is_array($members)) continue;
            foreach ($members as $member) {
                if (is_string($member['source_path'] ?? null)) $sources[$member['source_path']] = array_replace($template, array('source_path' => $member['source_path']));
            }
        }
        return $sources;
    }

    /** @param list<string> $postRoutes */
    private static function design(string $markup, string $name, string $route, array $postRoutes, bool $normalizeCard = true): ?string
    {
        if ('' === $name || strlen($markup) > ArchiveEntities::PRESENTATION_MAX_BYTES) return null;
        // The title is outside the listing. Never replace a matching card title
        // or the term's name in a menu, sidebar or footer.
        $index = new BlockMarkupIndex($markup);
        $ranges = array_column($index->ranges(), null, 'offset');
        $listings = array();
        foreach ($index->tokens() as $token) {
            if ($token['closing'] || 'query' !== $token['name']) continue;
            $attrs = PostBlocks::sourceAttributes($token['token']);
            if (true !== ($attrs['query']['inherit'] ?? null) || !in_array(WordPressSitePlan::LISTING_QUERY_CLASS, explode(' ', $attrs['className'] ?? ''), true)) continue;
            $offset = $token['offset'];
            $range = $ranges[$offset] ?? null;
            if (null === $range) return null;
            $cardEnd = null;
            foreach ($index->children($range) as $child) {
                $block = substr($markup, $child['offset'], $child['length']);
                if ('post-template' !== PostBlocks::sourceBlockName($block)) continue;
                $closing = '<!-- /wp:post-template -->';
                if (null !== $cardEnd || !str_ends_with($block, $closing)) return null;
                $cardEnd = $child['offset'] + $child['length'] - strlen($closing);
            }
            if (null === $cardEnd) return null;
            $listings[] = array($offset, $offset + strlen($token['token']), $cardEnd, $offset + $range['length'], $attrs);
        }
        if (array() === $listings) return null;
        $before = self::title(substr($markup, 0, $listings[0][0]), $name);
        if (null === $before) return null;
        // Responsive archives can repeat the inherited query in distinct
        // device layouts. Retain every copy with its own card and wrappers.
        $body = '';
        $cursor = $listings[0][0];
        $queryEnd = $cursor;
        foreach ($listings as [$offset, $start, $end, $nextQueryEnd, $attrs]) {
            if ($offset < $queryEnd) return null;
            $queryEnd = $nextQueryEnd;
            $attrs['query']['perPage'] = 10; // Main-query sizes live on the captured members, not this editor preview.
            $body .= substr($markup, $cursor, $offset - $cursor) . '<!-- wp:query ' . BlockAttributes::encode($attrs) . ' -->';
            $body .= self::cardDesign(substr($markup, $start, $end - $start), $postRoutes, $normalizeCard);
            $cursor = $end;
        }
        // Match only a button, or a paragraph outside a list, that points back
        // to this archive, not tag links in navigation or the sidebar's term list.
        $body = preg_replace_callback('~<!-- wp:(button|paragraph)(?: \{.*?\})? -->.*?<!-- /wp:\1 -->~s', static function (array $button) use ($route): string {
            return str_replace('href="' . $route . '"', 'href="#blocks-engine-archive-term"', $button[0]);
        }, $body . substr($markup, $cursor));
        return $before . $body;
    }

    private static function cardDesign(string $card, array $postRoutes, bool $normalizeCard): string
    {
        if ($normalizeCard) $card = preg_replace_callback('/<!-- wp:([a-z-]+) \{.*?\} (\/)?-->/s', static function (array $match): string {
            $attrs = PostBlocks::sourceAttributes($match[0]);
            if (isset($attrs['metadata']['name'])) {
                unset($attrs['metadata']['name']); // The sample card's editor label is not presentation.
                if (array() === $attrs['metadata']) unset($attrs['metadata']);
            }
            if ('post-excerpt' === $match[1] && true === ($attrs['metadata']['blocksEngineListingExcerpt'] ?? null)) {
                // Captured excerpt text comes from post meta, not this fallback length.
                unset($attrs['excerptLength']);
            }
            return '<!-- wp:' . $match[1] . ($attrs ? ' ' . BlockAttributes::encode($attrs) : '') . ' ' . ($match[2] ?? '') . '-->';
        }, $card) ?? $card;
        $postPaths = array_fill_keys(array_map(static fn(string $path): string => rtrim($path, '/'), $postRoutes), true);
        return preg_replace_callback('~(<a\b[^<>]*?\bhref=")(/[^"?#]+)#comments(")~', static function (array $link) use ($postPaths): string {
            return isset($postPaths[rtrim($link[2], '/')]) ? $link[1] . '#blocks-engine-archive-post-comments' . $link[3] : $link[0];
        }, $card) ?? $card;
    }

    /**
     * A plain heading, or a paragraph whose inline carrier isolates the label.
     * An archive that prints no such label has nothing to resolve: two terms'
     * archives then agree only if neither names its term. Several candidates
     * are ambiguous.
     */
    private static function title(string $before, string $name): ?string
    {
        $matches = 0;
        $result = preg_replace_callback('~<!-- wp:(heading|paragraph)(?: \{.*?\})? --><(h[1-6]|p)([^>]*)>(.*?)</\2><!-- /wp:\1 -->~s', static function (array $match) use ($name, &$matches): string {
            $attrs = PostBlocks::sourceAttributes($match[0]);
            $attrs['type'] = 'archive';
            $attrs['showPrefix'] = false;
            $attrs['level'] = 'p' === $match[2] ? 0 : (int) substr($match[2], 1);
            if (!str_contains($match[4], '<') && $name === ListingExcerptProjection::text($match[4])) {
                ++$matches;
                return '<!-- wp:query-title ' . BlockAttributes::encode($attrs) . ' /-->';
            }
            if ('paragraph' !== $match[1] || !preg_match('~^([^<]*)(<(mark|span|strong|em)\b[^>]*>)([^<]+)(</\3>)([^<]*)$~s', $match[4], $inline) || $name !== ListingExcerptProjection::text($inline[4])) return $match[0];
            ++$matches;
            // Keep the captured markup and styling of the inline label and its
            // surrounding sentence. Core supplies only the queried term text.
            $attrs['metadata']['blocksEngineArchiveTitleCarrier'] = array('<p' . $match[3] . '>' . $inline[1] . $inline[2], $inline[5] . $inline[6] . '</p>');
            return '<!-- wp:query-title ' . BlockAttributes::encode($attrs) . ' /-->';
        }, $before);
        return 1 >= $matches ? $result : null;
    }

    public static function linksBootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block', static function ( string $html ): string {
    if ( ! str_contains( $html, 'href="#blocks-engine-archive-' ) ) return $html;
    $tag = new WP_HTML_Tag_Processor( $html );
    while ( $tag->next_tag( 'A' ) ) {
        $href = $tag->get_attribute( 'href' );
        if ( '#blocks-engine-archive-post-comments' === $href ) {
            $url = get_permalink();
            if ( $url ) $tag->set_attribute( 'href', $url . '#comments' );
            $comments = max( (int) get_comments_number(), (int) get_post_meta( get_the_ID(), 'blocks_engine_listing_comments', true ) );
            while ( $tag->next_token() && 'A' !== $tag->get_tag() ) {
                if ( '#text' === $tag->get_token_name() && preg_match( '/^\s*\d+\s*$/', $tag->get_modifiable_text() ) ) $tag->set_modifiable_text( ' ' . $comments . ' ' );
            }
        } elseif ( '#blocks-engine-archive-term' === $href && is_tag() ) {
            $url = get_term_link( get_queried_object() );
            if ( is_string( $url ) ) $tag->set_attribute( 'href', $url );
        }
    }
    return $tag->get_updated_html();
} );
PHP;
    }

    public static function titleBootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block_core/query-title', static function ( string $html, array $block ): string {
    $carrier = $block['attrs']['metadata']['blocksEngineArchiveTitleCarrier'] ?? null;
    if ( ! is_array( $carrier ) || ! is_string( $carrier[0] ?? null ) || ! is_string( $carrier[1] ?? null ) || ! is_tag() ) return $html;
    if ( ! preg_match( '~^<p\\b[^>]*>(.*)</p>$~s', $html, $title ) ) return $html;
    return wp_kses_post( $carrier[0] . $title[1] . $carrier[1] );
}, 10, 2 );
PHP;
    }
}
