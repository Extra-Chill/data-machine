<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;

/**
 * Moves chrome the front page repeats from the article templates out of the
 * page's content and into a `front-page` template.
 *
 * A blog's sidebar shows beside every post and beside the front page's own
 * column. The article templates hold theirs, yet the front page keeps a copy
 * in its content, so no template part can own the sidebar and an owner edits
 * it once per copy. With the front page's frame in a template, that chrome
 * is shared like any other the templates repeat. The layout boxes the article
 * templates render around their content belong to that frame too.
 */
final class FrontPageChrome
{
    private const PLAIN_SLOT = '<!-- wp:post-content /-->';
    /** Renders no element of its own, so it adds no box deeper in the layout. */
    private const SLOT = '<!-- wp:post-content {"className":"' . WordPressSitePlan::FRAME_CONTENT_CLASS . '"} /-->';

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $templates
     * @param array<int,array<string,mixed>> $parts
     * @param array<string,true> $articleTemplates Slugs of the templates holding article chrome; gains the front page's.
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @return array{declarations:array<int,array<string,mixed>>,records:array<int,array<string,mixed>>}
     */
    public static function extract(array &$pages, array &$templates, array &$parts, array &$articleTemplates, array $declarations, array $records): array
    {
        $bindings = array('declarations' => $declarations, 'records' => $records);
        $entries = array_filter($pages, static fn(array $page): bool => !empty($page['entrypoint']) && empty($page['synthetic']) && 'page' === ($page['post_type'] ?? null) && !isset($page['route_template']));
        $bySlug = array_flip(array_column($templates, 'slug'));
        $base = isset($bySlug['front-page']) ? 'front-page' : 'page';
        if (1 !== count($entries) || !isset($bySlug[$base]) || isset($templates[$bySlug[$base]]['source_path'])) return $bindings;
        $frame = str_replace(self::PLAIN_SLOT, self::SLOT, $templates[$bySlug[$base]]['canonical_block_markup']);
        if (1 !== substr_count($frame, self::SLOT)) return $bindings;
        $entry = array_key_first($entries);
        $page = $pages[$entry];
        $markup = $page['canonical_block_markup'];
        $index = new BlockMarkupIndex($markup);
        $articles = self::articleBoxes($templates, $articleTemplates);
        $slot = self::ownContent($index, array_map(count(...), $articles['boxes']));
        if (null === $slot) return $bindings;
        $bound = PostChrome::postBoundBlockRanges($declarations, $records, $page);
        if (!self::holds($slot, $bound)) return $bindings;
        [$start, $end] = self::insideArticleFrames($index, $slot, $articles, $bound);
        $content = substr($markup, $start, $end - $start);
        if (array() !== $bound) {
            $source = $page['source_path'];
            $projection = BindingAnchors::reproject($declarations, $records, array($source => $markup), array($source => $content), static fn(string $path, int $offset): array => array($path, $offset - $start), resetProjectedAnchor: true);
            if (null === $projection) return $bindings;
            $bindings = $projection;
            $pages[$entry]['_projected_source_block_markup'] = $content;
        }
        $pages[$entry]['canonical_block_markup'] = $content;
        $pages[$entry]['content_hash'] = WordPressSitePlan::contentHash($content);
        $target = 'templates/front-page.html';
        $template = $templates[$bySlug[$base]];
        $template['canonical_block_markup'] = str_replace(self::SLOT, substr($markup, 0, $start) . self::SLOT . substr($markup, $end), $frame);
        $templates[$bySlug['front-page'] ?? count($templates)] = array(
            'slug' => 'front-page',
            'target_path' => $target,
            'reconciliation_identity' => WordPressSitePlan::identity('template', 'wordpress-site-plan/' . $target, $target),
            'content_hash' => WordPressSitePlan::contentHash($template['canonical_block_markup']),
        ) + $template;
        foreach ($parts as &$part) $part = TemplateSlugs::withDerivedTemplate($part, $base, 'front-page');
        unset($part);
        $articleTemplates['front-page'] = true;
        return $bindings;
    }

    /**
     * A block a runtime entity binds stays in the page that declares it.
     *
     * @param array{int,int} $slot
     * @param array<int,array{offset:int,length:int}> $bound
     */
    private static function holds(array $slot, array $bound): bool
    {
        foreach ($bound as $range) if ($range['offset'] < $slot[0] || $range['offset'] + $range['length'] > $slot[1]) return false;
        return true;
    }

    /**
     * Every box the article templates render, and every frame they render
     * around their content, each with the templates rendering it.
     *
     * @param array<int,array<string,mixed>> $templates
     * @param array<string,true> $articleTemplates
     * @return array{boxes:array<string,array<string,true>>,frames:array<string,array<string,true>>}
     */
    private static function articleBoxes(array $templates, array $articleTemplates): array
    {
        $articles = array('boxes' => array(), 'frames' => array());
        foreach ($templates as $template) {
            $slug = $template['slug'];
            if (!isset($articleTemplates[$slug])) continue;
            $index = new BlockMarkupIndex($template['canonical_block_markup']);
            $content = strpos($index->markup, '<!-- wp:post-content ');
            foreach ($index->ranges() as $range) {
                $articles['boxes'][substr($index->markup, $range['offset'], $range['length'])][$slug] = true;
                if (false === $content || $range['offset'] >= $content || $range['offset'] + $range['length'] <= $content) continue;
                $articles['frames'][self::frame($index, $range)][$slug] = true;
            }
        }
        return $articles;
    }

    /**
     * A box without the blocks it holds.
     *
     * @param array{offset:int,length:int} $range
     */
    private static function frame(BlockMarkupIndex $index, array $range): string
    {
        $children = $index->children($range);
        if (array() === $children) return substr($index->markup, $range['offset'], $range['length']);
        $last = $children[count($children) - 1];
        $end = $last['offset'] + $last['length'];
        return substr($index->markup, $range['offset'], $children[0]['offset'] - $range['offset']) . "\0" . substr($index->markup, $end, $range['offset'] + $range['length'] - $end);
    }

    /**
     * Continues into the page's one box while the article templates render
     * that box around their content too. What two of them also show is chrome
     * and stays with the box. Anything else is the page's: a title is its
     * entry's even where that entry's own template repeats it, and so is a
     * date, which two entries can share.
     *
     * @param array{int,int} $slot
     * @param array{boxes:array<string,array<string,true>>,frames:array<string,array<string,true>>} $articles
     * @param array<int,array{offset:int,length:int}> $bound
     * @return array{int,int} Start and end offsets.
     */
    private static function insideArticleFrames(BlockMarkupIndex $index, array $slot, array $articles, array $bound): array
    {
        $box = array('offset' => $slot[0], 'length' => $slot[1] - $slot[0]);
        // A run of several blocks is no box, so it has no children to look at.
        while (in_array($box, $index->ranges(), true) && array() !== $index->children($box)) {
            $owners = $articles['frames'][self::frame($index, $box)] ?? array();
            if (2 > count($owners)) break;
            $own = array_values(array_filter($index->children($box), static function (array $range) use ($index, $articles, $owners): bool {
                $markup = substr($index->markup, $range['offset'], $range['length']);
                return 2 > count(array_intersect_key($owners, $articles['boxes'][$markup] ?? array())) || null !== PublicationDate::visibleFormat(ListingExcerptProjection::text($markup));
            }));
            if (array() === $own) break;
            $last = $own[count($own) - 1];
            $inner = array($own[0]['offset'], $last['offset'] + $last['length']);
            if (!self::holds($inner, $bound)) break;
            $slot = $inner;
            $box = array('offset' => $slot[0], 'length' => $slot[1] - $slot[0]);
        }
        return $slot;
    }

    /**
     * The run of blocks that is the page's own, once the chrome it repeats
     * is set aside. The chrome sits beside that run in one layout box, and
     * every other block around the run is one the article templates render
     * too, so no content of the page leaves it. Null without such a layout.
     *
     * @param array<string,int> $boxes
     * @return array{int,int}|null Start and end offsets.
     */
    private static function ownContent(BlockMarkupIndex $index, array $boxes): ?array
    {
        $markup = $index->markup;
        $box = static fn(array $range): string => substr($markup, $range['offset'], $range['length']);
        // Chrome an owner edits, stored by more than one template.
        $shared = static fn(array $range): bool => 1 < ($boxes[$box($range)] ?? 0) && ThemeTemplates::worthSharing($box($range)) && !ShellCandidateDiscovery::hasEmptyContent($box($range)) && !ShellCandidateDiscovery::containsMainLandmark($box($range)) && 1 === substr_count($markup, $box($range));
        $level = $index->topLevel();
        while (array() !== $level) {
            $own = array_values(array_filter($level, static fn(array $range): bool => !isset($boxes[$box($range)])));
            if (array() === $own) return null;
            if (array() !== array_filter($level, $shared)) {
                $start = $own[0]['offset'];
                $last = $own[count($own) - 1];
                $end = $last['offset'] + $last['length'];
                // Chrome between two of the page's blocks holds its place there.
                foreach ($level as $range) if ($shared($range) && $range['offset'] > $start && $range['offset'] < $end) return null;
                return array($start, $end);
            }
            // The page's layout continues in its one box of its own.
            if (1 !== count($own)) return null;
            $level = $index->children($own[0]);
        }
        return null;
    }
}
