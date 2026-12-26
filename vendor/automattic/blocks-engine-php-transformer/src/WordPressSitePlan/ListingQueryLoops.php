<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/**
 * Turns a listing page's repeated post cards into a core query loop.
 *
 * A listing page that renders one card per post (title, date, excerpt,
 * featured image, read-more link) becomes a `wp:query` whose post template is
 * the first card with each per-post value bound to its core post block. The
 * cards' own excerpts, featured images and literal fields move to the posts as
 * metadata, so the loop renders what the source showed.
 *
 * One instance serves one site plan run; it records the projected markup
 * around every listing or related-section loop for the stylesheet that
 * presents them.
 */
final class ListingQueryLoops
{
    /** @var list<string> */
    private array $queryContainers = array();

    /** @var array<string,string> Authored card excerpts by post source path. */
    private array $authoredExcerpts = array();
    /** @var array<string,list<array{href:string,text:string}>> Listing anchors by markup hash. */
    private array $anchorsByMarkup = array();

    /**
     * @param string $sourceOrigin The source site's origin, so absolute links to it count as routes.
     * @param \Closure(string):string $chromeIdentity The site plan's shared chrome identity of a block.
     */
    public function __construct(private readonly string $sourceOrigin, private readonly \Closure $chromeIdentity, private readonly ?\Closure $recordFinding = null)
    {
    }

    /**
     * Projected markup around each query loop materialized so far: the
     * query and the source container it replaced the cards in.
     *
     * @return list<string>
     */
    public function queryContainers(): array
    {
        return $this->queryContainers;
    }

    /** Register projected markup containing a query and its source container. */
    public function registerQueryContainer(string $markup): void
    {
        $this->queryContainers[] = $markup;
    }

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,list<string>> $foldedListingRoutes Captured numbered routes by owning source.
     * @param array<string,list<string>> $foldedListingMarkup Captured numbered pages' markup by owning source.
     * @param bool $postChromeSettled Whether shared shells and article chrome
     *        have been factored out, so post content is final.
     * @return array<int,array<string,mixed>>
     */
    public function materialize(array $pages, array $runtimeDeclarations = array(), array $taxonomyEntities = array(), bool $postChromeSettled = false, array $foldedListingRoutes = array(), array $foldedListingMarkup = array()): array
    {
        $postsByParent = array();
        $postsByArchive = array();
        $excerpts = array();
        $featuredImages = array();
        $postMeta = array();
        $bindingsBySource = array();
        foreach ($runtimeDeclarations as $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) {
            $source = $binding['source_path'] ?? null;
            $search = $binding['search_block_markup'] ?? null;
            if (is_string($source) && is_string($search) && '' !== $search) $bindingsBySource[$source][] = $search;
        }
        foreach ($pages as $page) {
            if ('post' !== ($page['post_type'] ?? null) || !empty($page['synthetic']) || !is_string($page['route']['path'] ?? null)) {
                continue;
            }
            $postsByParent[PageRoute::parent($page['route']['path'])][] = $page;
        }
        $pagesBySource = array_column($pages, null, 'source_path');
        $sections = TaxonomyProjection::sections($pages, $taxonomyEntities, $this->sourceOrigin);
        // Native archives inherit their own query or stay as captured; they
        // are never a section's fixed listing.
        $archiveSources = array();
        foreach ($taxonomyEntities as $entity) {
            $source = $entity['archive']['source_path'] ?? null;
            if (null === $source) continue;
            $archiveSources[$source] = true;
            if ('date' === $entity['kind']) {
                $postsByArchive[$source] = array_values(array_filter($pages, static fn(array $page): bool => 'post' === ($page['post_type'] ?? null) && DateArchives::includesPost($entity['archive']['query'], $page)));
            } else {
                foreach ($entity['membership_source_paths'] as $sourcePath) if (isset($pagesBySource[$sourcePath])) $postsByArchive[$source][] = $pagesBySource[$sourcePath];
            }
        }
        $candidates = array();
        foreach ($pages as $index => $page) {
            if (isset($archiveSources[$page['source_path']]) || count($postsByParent) < 2) $candidates[] = array($index, null);
            else foreach ($sections as $route => $entity) $candidates[] = array($index, $route);
        }
        foreach ($candidates as [$index, $sectionRoute]) {
            $page = &$pages[$index];
            if ('page' !== ($page['post_type'] ?? null) || !empty($page['synthetic']) || !is_string($page['route']['path'] ?? null)) {
                continue;
            }
            $posts = $postsByArchive[$page['source_path']] ?? ($postsByParent[$sectionRoute ?? $page['route']['path']] ?? array());
            // A listing can page through posts that live in another folder
            // (`/journal/` listing `/notes/...`). It lists every post when it
            // and its numbered captures show each post exactly once.
            if (array() === $posts && null === $sectionRoute && is_string($page['canonical_block_markup'] ?? null) && array() !== ($foldedListingMarkup[$page['source_path']] ?? array())) {
                $posts = $this->pagedPostsListing($page['canonical_block_markup'], $foldedListingMarkup[$page['source_path']], array_merge(...array_values($postsByParent)));
            }
            $isArchive = isset($postsByArchive[$page['source_path']]);
            $minimumCards = $isArchive ? 1 : 2;
            if (count($posts) < $minimumCards || !is_string($page['canonical_block_markup'] ?? null) || (null === $sectionRoute && str_contains($page['canonical_block_markup'], '<!-- wp:query'))) {
                continue;
            }
            $sourceListingMarkup = $page['canonical_block_markup'];
            $fields = array();
            $listingIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($sourceListingMarkup);
            $matchedCards = $this->cardRanges($listingIndex, $posts, $minimumCards);
            $decline = function (string $reason) use ($page, $isArchive, $matchedCards, $postChromeSettled): void {
                if (!$postChromeSettled || (!$isArchive && null === $matchedCards) || null === $this->recordFinding) return;
                ($this->recordFinding)(array('code' => 'wordpress_site_plan_listing_query_declined', 'source_path' => $page['source_path'], 'reason_code' => $reason, 'message' => 'Listing query declined: ' . $reason . '.'));
            };
            if (null !== $sectionRoute) {
                $cards = $matchedCards;
                if (null === $cards || count($cards) !== count($posts)) { $decline('incomplete_section_cards'); continue; }
                $previous = null;
                foreach ($cards as $cardIndex => $card) {
                    if ($cardIndex > 0) {
                        $last = $cards[$cardIndex - 1];
                        $gap = substr($sourceListingMarkup, $last['offset'] + $last['length'], $card['offset'] - $last['offset'] - $last['length']);
                        // Do not consume an interleaved curated card or other live content.
                        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($gap))->topLevel() as $range) if (!in_array(PostBlocks::sourceBlockName(substr($gap, $range['offset'], $range['length'])), array('separator', 'spacer'), true)) { $decline('interleaved_content'); continue 3; }
                    }
                    $date = $card['post']['publication_timestamp'] ?? null;
                    if (!is_string($date) || (null !== $previous && $date > $previous)) { $decline('unproven_date_order'); continue 2; }
                    $previous = $date;
                }
            }
            $consumedMenus = array();
            $failure = null;
            $replaced = $this->replaceMarkup($sourceListingMarkup, $posts, $fields, $isArchive, null !== $sectionRoute ? $sections[$sectionRoute]['slug'] : null, $foldedListingRoutes[$page['source_path']] ?? array(), $consumedMenus, failure: $failure);
            // A page can list the same posts again (a "most recent" scroller
            // beside the main list); each further list becomes its own loop.
            for ($next = $replaced; null !== $next && null === $sectionRoute;) {
                $next = $this->replaceMarkup($next, $posts, $fields, $isArchive, null, $foldedListingRoutes[$page['source_path']] ?? array(), $consumedMenus, true);
                if (null !== $next && $next !== $replaced) $replaced = $next; else break;
            }
            if (null === $replaced || $replaced === $sourceListingMarkup) {
                $decline('unsafe_card_template:' . ($failure ?? 'card_ranges'));
                continue;
            }
            // Replacing an archive widget is not evidence that the cards
            // converted. Keep the widget improvement but report the decline.
            if ($isArchive && !str_contains($replaced, '<!-- wp:query ')) {
                $decline('unsafe_card_template:' . ($failure ?? 'card_ranges'));
            }
            // A card that renders post content repeats whatever chrome the posts
            // still own. When a post still carries a block the listing page
            // already renders around its cards (a banner, sidebar or comment
            // form that could not move to the single template), every listing
            // item would repeat it, so the listing stays as captured.
            if ($postChromeSettled && substr_count($replaced, '<!-- wp:post-content') > substr_count($sourceListingMarkup, '<!-- wp:post-content')
                && $this->postsRepeatChrome($listingIndex, $posts, $matchedCards ?? array())
            ) {
                $decline('repeated_post_chrome');
                continue;
            }
            // A template cannot replace a source region that owns a live entity.
            foreach ($bindingsBySource[$page['source_path']] ?? array() as $anchor) {
                if (substr_count($replaced, $anchor) !== substr_count($page['canonical_block_markup'], $anchor)) { $decline('live_entity_binding'); continue 2; }
            }
            // The query loop repeats the first card. A card menu the loop does
            // not render would be lost, so the listing stays as captured.
            if (array() !== array_diff_key(NavigationEntityProjection::renderedMenus($page['canonical_block_markup']), NavigationEntityProjection::renderedMenus($replaced), $consumedMenus)) { $decline('card_menu_loss'); continue; }
            $page['canonical_block_markup'] = $replaced;
            $page['content_hash'] = WordPressSitePlan::contentHash($replaced);
            $cards = $matchedCards ?? array();
            $this->registerQueryContainer($replaced);
            foreach ($fields as $source => $values) $postMeta[$source] = ($postMeta[$source] ?? array()) + $values;
            foreach ($cards as $card) {
                $cardMarkup = substr($sourceListingMarkup, $card['offset'], $card['length']);
                $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($cardMarkup);
                if (str_contains($replaced, 'blocks-engine-listing-background')) {
                    foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($card['post']['canonical_block_markup']))->ranges() as $leadRange) {
                        $lead = substr($card['post']['canonical_block_markup'], $leadRange['offset'], $leadRange['length']);
                        if ('image' !== PostBlocks::sourceBlockName($lead)) continue;
                        $image = PostBlocks::leadImage($lead);
                        if (null !== $image) $featuredImages[$card['post']['source_path']] = $image;
                        break;
                    }
                }
                if (str_contains($replaced, '<!-- wp:post-featured-image')) {
                    $image = $this->cardFeaturedImage($cardMarkup, $card['post'], $card['route']);
                    if (null !== $image) $featuredImages[$card['post']['source_path']] = $image;
                }
                $description = ListingExcerptProjection::description($card['post']);
                if (null === $description) continue;
                foreach ($cardIndex->ranges() as $leaf) {
                    $slice = substr($cardMarkup, $leaf['offset'], $leaf['length']);
                    if ('paragraph' === PostBlocks::sourceBlockName($slice) && ListingExcerptProjection::matches($slice, $card['post'])) { $excerpts[$card['post']['source_path']] = $description; break; }
                }
            }
        }
        unset($page);
        $excerpts += $this->authoredExcerpts;
        foreach ($pages as &$page) if (isset($excerpts[$page['source_path']])) $page['metadata']['excerpt'] = $excerpts[$page['source_path']];
        unset($page);
        foreach ($pages as &$page) if (isset($featuredImages[$page['source_path']]) && !isset($page['metadata']['featured_image'])) $page['metadata']['featured_image'] = $featuredImages[$page['source_path']];
        unset($page);
        foreach ($pages as &$page) if (isset($postMeta[$page['source_path']])) $page['metadata']['post_meta'] = ($page['metadata']['post_meta'] ?? array()) + $postMeta[$page['source_path']];
        unset($page);
        return $pages;
    }

    /**
     * All posts when a listing and its numbered captures, a full page each but
     * the last, show every post exactly once; else none.
     *
     * @param list<string> $captures
     * @param array<int,array<string,mixed>> $posts
     * @return array<int,array<string,mixed>>
     */
    private function pagedPostsListing(string $markup, array $captures, array $posts): array
    {
        $listed = array();
        foreach (array_merge(array($markup), $captures) as $pageMarkup) {
            $cards = $this->cardRanges(new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($pageMarkup), $posts, 1);
            if (null === $cards) return array();
            $listed[] = array_column($cards, 'route');
        }
        $perPage = count($listed[0]);
        $routes = array_merge(...$listed);
        $sizes = array_map('count', $listed);
        sort($sizes);
        if ($perPage < 2 || count($routes) !== count($posts) || count(array_unique($routes)) !== count($posts) || $sizes[0] !== count($posts) - $perPage * (count($listed) - 1) || max($sizes) !== $perPage) return array();
        return $posts;
    }

    /**
     * Extract the authored image for a card projected as core/post-featured-image.
     *
     * @param array<string,mixed> $post
     * @return array<string,mixed>|null
     */
    public function cardFeaturedImage(string $markup, array $post, string $route): ?array
    {
        $slice = $this->cardFeaturedImageSlice($markup, $post, $route);
        return null === $slice ? null : PostBlocks::leadImage($slice);
    }

    /**
     * The card block projected as core/post-featured-image.
     *
     * @param array<string,mixed> $post
     */
    private function cardFeaturedImageSlice(string $markup, array $post, string $route): ?string
    {
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
        $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($post['canonical_block_markup']);
        foreach ($index->ranges() as $leaf) {
            $slice = substr($markup, $leaf['offset'], $leaf['length']);
            if (array() === $index->children($leaf) && null !== $this->cardImageSlot($index, $leaf, $route)) return $slice;
            if ('featured-image' !== $this->classifyCardBlock($slice, $post, $route, $postIndex) && !('image' === PostBlocks::sourceBlockName($slice) && str_contains($markup, '"wrappers"'))) continue;
            return $slice;
        }
        return null;
    }

    /**
     * A captured single image, optionally inside a one-child presentation box.
     * A responsive image or an image linked to this post can supply the
     * slot; other media and mixed-content boxes are not optional.
     *
     * @param array{offset:int,length:int} $range
     */
    private function cardImageSlot(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $range, string $route): ?string
    {
        $slice = substr($index->markup, $range['offset'], $range['length']);
        $children = $index->children($range);
        if (array() === $children) {
            $responsive = 1 === preg_match('~^<!-- wp:[a-z0-9-]+/responsive-media\b~', $slice);
            $links = $this->anchors($slice);
            if (!$responsive && ('image' !== PostBlocks::sourceBlockName($slice) || (array() === $links && !isset(PostBlocks::sourceAttributes($slice)['metadata']['blocksEngineImageSelection'])))) return null;
            if (!$this->linksOnlyToRoute($slice, $route)) return null;
            if (null === PostBlocks::leadImage($slice)) return null;
            return PostBlocks::featuredImage($slice, array() !== $links);
        }
        if (1 !== count($children) || 'group' !== PostBlocks::sourceBlockName($slice)) return null;
        $child = $children[0];
        $relative = $child['offset'] - $range['offset'];
        $box = substr_replace($slice, '', $relative, $child['length']);
        if ('' !== ListingExcerptProjection::text($box) || preg_match('/<(?:a|img|svg|video|audio|iframe|button|input)\b/i', $box)) return null;
        $image = $this->cardImageSlot($index, $child, $route);
        return null === $image ? null : substr_replace($slice, $image, $relative, $child['length']);
    }

    /**
     * Every post renders its own image in the card box the source reserved.
     * When every card image states the same box ratio, the template's
     * featured image keeps that box and covers it; otherwise it is unchanged.
     *
     * @param array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     */
    private function withCardImageRatio(string $template, string $markup, array $cards): string
    {
        if (!str_contains($template, '<!-- wp:post-featured-image')) return $template;
        $ratio = null;
        foreach ($cards as $card) {
            $slice = $this->cardFeaturedImageSlice(substr($markup, $card['offset'], $card['length']), $card['post'], $card['route']);
            $cardRatio = null === $slice ? null : PostBlocks::intrinsicRatio($slice);
            if (null === $cardRatio || (null !== $ratio && $ratio !== $cardRatio)) return $template;
            $ratio = $cardRatio;
        }
        if (null === $ratio) return $template;
        return (string) preg_replace_callback('/<!-- wp:post-featured-image (\{.*?\}) \/-->/s', static function (array $match) use ($ratio): string {
            $attrs = BlockAttributes::decodeComment('wp:post-featured-image ' . $match[1]);
            if (!is_array($attrs) || isset($attrs['aspectRatio']) || isset($attrs['height'])) return $match[0];
            $attrs['aspectRatio'] = $ratio;
            $attrs['scale'] = 'cover';
            return '<!-- wp:post-featured-image ' . BlockAttributes::encode($attrs) . ' /-->';
        }, $template);
    }

    /**
     * Whether any post still owns a container block that the listing page
     * renders outside its cards.
     *
     * @param array<int,array<string,mixed>> $posts
     * @param array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     */
    private function postsRepeatChrome(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $markupIndex, array $posts, array $cards): bool
    {
        $markup = $markupIndex->markup;
        $chrome = array();
        foreach ($markupIndex->ranges() as $range) {
            $end = $range['offset'] + $range['length'];
            foreach ($cards as $card) {
                if ($range['offset'] < $card['offset'] + $card['length'] && $card['offset'] < $end) continue 2;
            }
            if (array() === $markupIndex->children($range)) continue;
            $identity = ($this->chromeIdentity)(substr($markup, $range['offset'], $range['length']));
            if ('' !== $identity) $chrome[$identity] = true;
        }
        if (array() === $chrome) return false;
        foreach ($posts as $post) {
            $postMarkup = (string) ($post['canonical_block_markup'] ?? '');
            $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($postMarkup);
            foreach ($postIndex->ranges() as $range) {
                if (array() === $postIndex->children($range)) continue;
                if (isset($chrome[($this->chromeIdentity)(substr($postMarkup, $range['offset'], $range['length']))])) return true;
            }
        }
        return false;
    }

    /** @param array<int,array<string,mixed>> $posts */
    private function replaceMarkup(string $markup, array $posts, array &$fields = array(), bool $inheritQuery = false, ?string $sectionSlug = null, array $foldedRoutes = array(), array &$consumedMenus = array(), bool $furtherList = false, ?string &$failure = null): ?string
    {
        $documentIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
        // A further list repeats several of the listed posts; one remaining
        // post link (a sidebar archive entry) is not a list.
        $cards = $this->cardRanges($documentIndex, $posts, $inheritQuery && !$furtherList ? 1 : 2);
        if (null === $cards) {
            return $this->replaceArchives($markup, $posts);
        }
        $template = $this->cardTemplate($documentIndex, $cards, $fields, failure: $failure);
        if (null === $template) {
            return $this->replaceArchives($markup, $posts);
        }
        $start = $cards[0]['offset'];
        $end = $cards[count($cards) - 1]['offset'] + $cards[count($cards) - 1]['length'];
        $pager = $this->sourcePagination($documentIndex, $foldedRoutes, $start, $end);
        foreach ($pager['replacements'] as $replacement) $consumedMenus += NavigationEntityProjection::renderedMenus(substr($markup, $replacement['offset'], $replacement['length']));
        $query = PostBlocks::query(count($cards), $template, $inheritQuery, $sectionSlug, $pager['markup']);
        $parent = $documentIndex->parent($cards[0]);
        if (is_array($parent) && 'columns' === PostBlocks::sourceBlockName(substr($markup, $parent['offset'], $parent['length']))) {
            $query = '<!-- wp:column --><div class="wp-block-column">' . $query . '</div><!-- /wp:column -->';
        }
        $replacements = $pager['replacements'];
        $replacements[] = array('offset' => $start, 'length' => $end - $start, 'markup' => $query);
        usort($replacements, static fn(array $a, array $b): int => $b['offset'] <=> $a['offset']);
        $replaced = $markup;
        foreach ($replacements as $replacement) $replaced = substr_replace($replaced, $replacement['markup'], $replacement['offset'], $replacement['length']);
        return $this->replaceArchives($replaced, $posts);
    }

    /**
     * Consume only pager-only regions, and only alongside a native replacement.
     *
     * @param list<string> $foldedRoutes
     * @return array{markup:string,replacements:list<array{offset:int,length:int,markup:string}>}
     */
    private function sourcePagination(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $foldedRoutes, int $start, int $end): array
    {
        $replacements = array();
        $parts = array();
        $labels = array();
        $presentation = array('paginationArrow' => 'arrow', 'layout' => array('type' => 'flex'));
        foreach ($index->ranges() as $range) {
            if (array() === $foldedRoutes || ($range['offset'] < $end && $range['offset'] + $range['length'] > $start)) continue;
            foreach ($replacements as $existing) if ($range['offset'] >= $existing['offset'] && $range['offset'] < $existing['offset'] + $existing['length']) continue 2;
            $slice = substr($index->markup, $range['offset'], $range['length']);
            $source = PostBlocks::sourceAttributes($slice);
            $name = PostBlocks::sourceBlockName($slice);
            // Do not consume an arbitrary surrounding group with unrelated copy.
            if (!in_array($name, array('list', 'navigation', 'paragraph'), true) && 'nav' !== ($source['tagName'] ?? null)) continue;
            $anchors = $this->anchors($slice);
            $folded = false;
            foreach ($anchors as $anchor) {
                $matches = array_intersect(self::routeKeys($anchor['href']), $foldedRoutes);
                $parent = PageRoute::paginationParent($foldedRoutes[0]);
                if (array() === $matches && !in_array($parent, self::routeKeys($anchor['href']), true)) continue 2;
                $folded = $folded || array() !== $matches;
            }
            if (!$folded) continue;
            $text = implode(' ', array_column($anchors, 'text')) . ' ' . html_entity_decode(strip_tags($slice), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('/\b(?:previous|prev)\b|[«‹←]/iu', $text)) $parts['previous'] = true;
            if (preg_match('/\b[0-9]+\b/u', $text)) $parts['numbers'] = true;
            if (preg_match('/\bnext\b|[»›→]/iu', $text)) $parts['next'] = true;
            foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
                $rel = $node['attributes']['rel'] ?? '';
                if ('prev' === $rel) $parts['previous'] = true;
                if ('next' === $rel) $parts['next'] = true;
            }
            // The native control keeps the source's own previous/next wording.
            foreach ($anchors as $anchor) {
                $label = trim(preg_replace('/\s+/u', ' ', (string) $anchor['text']) ?? '');
                if ('' === $label || preg_match('/^[0-9]+$/', $label)) continue;
                if (preg_match('/\bnext\b|[»›→]/iu', $label)) $labels['next'] ??= $label;
                elseif (preg_match('/\b(?:previous|prev)\b|[«‹←]/iu', $label)) $labels['previous'] ??= $label;
            }
            foreach (array('className', 'style', 'layout', 'metadata') as $key) if (isset($source[$key])) $presentation[$key] = $source[$key];
            $replacements[] = array('offset' => $range['offset'], 'length' => $range['length'], 'markup' => '');
        }
        if (array() === $parts) return array('markup' => '', 'replacements' => array());
        $markup = '<!-- wp:query-pagination ' . BlockAttributes::encode($presentation) . ' -->';
        foreach (array('previous', 'numbers', 'next') as $part) if (isset($parts[$part])) $markup .= '<!-- wp:query-pagination-' . $part . (isset($labels[$part]) ? ' ' . BlockAttributes::encode(array('label' => $labels[$part])) : '') . ' /-->';
        return array('markup' => $markup . '<!-- /wp:query-pagination -->', 'replacements' => $replacements);
    }

    /**
     * @param array<int,array<string,mixed>> $posts
     * @return array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}>|null
     */
    public function cardRanges(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $documentIndex, array $posts, int $minimumCards = 2): ?array
    {
        $markup = $documentIndex->markup;
        $routes = array();
        foreach ($posts as $post) {
            if (is_string($post['route']['path'] ?? null)) {
                $routes[$post['route']['path']] = $post;
            }
        }
        $ranges = $documentIndex->ranges();
        $queryRanges = array_filter($ranges, static fn(array $range): bool => str_starts_with(substr($markup, $range['offset'], 15), '<!-- wp:query '));
        // A range's anchors do not depend on the route being matched.
        $rangeAnchors = array();
        foreach (array() === $routes ? array() : $ranges as $index => $range) {
            $slice = substr($markup, $range['offset'], $range['length']);
            // A single reciprocal card must not swallow the archive heading.
            if (1 === count($routes) && preg_match('/<h1\b/i', $slice)) continue;
            // A card is one post's teaser inside the page's content. A range
            // that also holds the main landmark or a search form is the page
            // (or a captured device copy of it) around the card. With a single
            // listed post nothing else bounds the card, so a range holding a
            // menu (the archive's own category menu) is not the card either.
            if (preg_match('/<main\b|<!-- wp:search\b/i', $slice) || (1 === count($routes) && str_contains($slice, '<!-- wp:navigation'))) continue;
            $anchors = $this->anchors($slice);
            // Nor is a range that links to the site's home page: a status
            // bar's "show all posts", a pager's home link or a breadcrumb sits
            // beside the card. A page without <main> has no other bound, and
            // that range would carry the sidebar beside it too.
            if (1 === count($routes) && array() !== array_filter($anchors, fn(array $anchor): bool => $this->linksHome($anchor['href']))) continue;
            // A materialized query loop, and everything in it, is not a card
            // of a further listing.
            if (str_contains($slice, '<!-- wp:query ') || array_filter($queryRanges, static fn(array $query): bool => $range['offset'] >= $query['offset'] && $range['offset'] < $query['offset'] + $query['length'])) continue;
            $rangeAnchors[$index] = $anchors;
        }
        // A range is a card for a route when every anchor that addresses any
        // listed route addresses that route. Resolve each anchor to the routes
        // it addresses once, so a listing of N posts costs one pass over its
        // ranges instead of N passes that each rescan every route.
        $candidates = array();
        foreach ($rangeAnchors as $index => $anchors) {
            $shared = null;
            foreach ($anchors as $anchor) {
                $addressed = array_intersect_key(array_flip(self::routeKeys($anchor['href'])), $routes);
                if (array() === $addressed) continue;
                $shared = null === $shared ? $addressed : array_intersect_key($shared, $addressed);
            }
            foreach (null === $shared ? array() : array_keys($shared) as $route) $candidates[$route][] = $ranges[$index];
        }
        // A card is the outermost such range. A page can render the same
        // posts in several lists (a "most recent" scroller beside the main
        // list, or a mobile copy); the fullest list sharing one parent is the
        // listing, and a later pass takes the next.
        $lists = array();
        foreach ($candidates as $route => $list) {
            foreach ($list as $range) {
                foreach ($list as $outer) if ($outer['length'] > $range['length'] && $outer['offset'] <= $range['offset'] && $outer['offset'] + $outer['length'] >= $range['offset'] + $range['length']) continue 2;
                $parent = $documentIndex->parent($range);
                $key = null === $parent ? '' : $parent['offset'] . ':' . $parent['length'];
                if (!isset($lists[$key][$route]) || $range['length'] > $lists[$key][$route]['length']) $lists[$key][$route] = array('offset' => $range['offset'], 'length' => $range['length'], 'route' => $route, 'post' => $routes[$route]);
            }
        }
        $size = static fn(array $list): array => array(count($list), array_sum(array_column($list, 'length')));
        uasort($lists, static fn(array $a, array $b): int => $size($b) <=> $size($a));
        $cards = array_values(array() === $lists ? array() : reset($lists));
        if (count($cards) < $minimumCards) {
            return null;
        }
        usort($cards, static fn(array $left, array $right): int => $left['offset'] <=> $right['offset']);
        $parent = $documentIndex->parent($cards[0]);
        for ($index = 0; $index < count($cards); ++$index) {
            if ($index > 0 && $cards[$index]['offset'] < $cards[$index - 1]['offset'] + $cards[$index - 1]['length']) {
                return null;
            }
            $cardParent = $documentIndex->parent($cards[$index]);
            if ((null === $parent) !== (null === $cardParent) || (is_array($parent) && is_array($cardParent) && ($parent['offset'] !== $cardParent['offset'] || $parent['length'] !== $cardParent['length']))) {
                return null;
            }
        }
        return $cards;
    }

    /**
     * @param array<int,array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     */
    public function cardTemplate(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $documentIndex, array $cards, array &$fields, array $boundGroups = array(), ?string &$failure = null): ?string
    {
        $markup = $documentIndex->markup;
        // A hidden empty binding may have been dropped during lowering. Use
        // the fullest card as the template so its optional slot still exists.
        $blocks = static fn(array $card): int => count(array_filter($documentIndex->ranges(), static fn(array $range): bool => $range['offset'] >= $card['offset'] && $range['offset'] + $range['length'] <= $card['offset'] + $card['length']));
        $templateCards = $cards;
        usort($templateCards, static fn(array $a, array $b): int => $blocks($b) <=> $blocks($a));
        $first = $templateCards[0];
        // Backgrounds are per-post only with evidence from every card, not
        // merely because the template card happens to use its lead image.
        foreach ($cards as $card) {
            $cardMarkup = substr($markup, $card['offset'], $card['length']);
            foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($cardMarkup))->ranges() as $range) {
                foreach (PostBlocks::sourceAttributes(substr($cardMarkup, $range['offset'], $range['length']))['wrappers'] ?? array() as $wrapper) {
                    $image = self::backgroundImage($wrapper);
                    if (null !== $image && !self::postHasLeadImage($card['post'], $image)) {
                        $failure = 'background_image';
                        return null;
                    }
                }
            }
        }
        $groups = $this->linkedMetadataGroups($documentIndex, $first);
        foreach ($groups as $index => $group) {
            $key = 'blocks_engine_listing_labels_' . substr(hash('sha256', $group['markup']), 0, 12);
            $content = ListingFieldProjection::content($group['paragraphs']);
            $paragraph = ListingFieldProjection::paragraph($group['paragraphs'][0], PostBlocks::sourceAttributes($group['paragraphs'][0]), $key, $content);
            $bound = $group['markup'];
            foreach (array_reverse($group['ranges'], true) as $childIndex => $child) {
                $relative = $child['offset'] - $group['offset'];
                $bound = substr($bound, 0, $relative) . (0 === $childIndex ? $paragraph : '') . substr($bound, $relative + $child['length']);
            }
            $boundGroups[$group['offset']] = $bound;
            foreach ($cards as $card) {
                $row = $this->linkedMetadataGroups($documentIndex, $card)[$index] ?? null;
                $fields[$card['post']['source_path']][$key] = null === $row ? '' : ListingFieldProjection::content($row['paragraphs']);
            }
        }
        $bodySlots = array();
        foreach ($templateCards as $card) {
            $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex(substr($markup, $card['offset'], $card['length']));
            $bodySlots[$card['offset']] = $this->postBodyRanges($cardIndex, $card['post'], $card['route']);
        }
        $literalFields = $this->literalFields($markup, $templateCards, $fields, $bodySlots);
        if (null === $literalFields) {
            $failure = 'card_structure';
            return $this->fullArticleTemplate($documentIndex, $cards);
        }
        $boundGroups += $literalFields;
        $sharedText = null;
        foreach ($cards as $card) {
            $texts = array();
            $cardMarkup = substr($markup, $card['offset'], $card['length']);
            $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($cardMarkup);
            // A card's rendering of its own post body is never chrome shared
            // by the cards, even when one card is all the evidence there is.
            $bodies = $bodySlots[$card['offset']];
            $bodyEnd = -1;
            foreach ($cardIndex->ranges() as $leaf) {
                if (isset($bodies[$leaf['offset']])) $bodyEnd = max($bodyEnd, $leaf['offset'] + $leaf['length']);
                if (array() !== $cardIndex->children($leaf)) continue;
                $slice = substr($cardMarkup, $leaf['offset'], $leaf['length']);
                if ($leaf['offset'] < $bodyEnd && '' !== ListingExcerptProjection::text($slice)) continue;
                $texts[self::leafIdentity($slice)] = true;
            }
            $sharedText = null === $sharedText ? $texts : array_intersect_key($sharedText, $texts);
        }
        $authored = $this->authoredExcerpts($markup, $cards, $sharedText ?? array());
        if (null !== $authored) {
            $withExcerpt = static function (array $card) use ($authored): array {
                $card['post']['metadata']['excerpt'] = $authored[$card['post']['source_path']];
                return $card;
            };
            $cards = array_map($withExcerpt, $cards);
            $templateCards = array_map($withExcerpt, $templateCards);
            $first = $templateCards[0];
            $this->authoredExcerpts += $authored;
        }
        $compact = !array_filter($cards, fn(array $card): bool => !$this->isExcerptCard($markup, $card, $sharedText ?? array()));
        $bodyOffsets = array();
        foreach ($bodySlots[$first['offset']] as $offset => $slot) $bodyOffsets[$first['offset'] + $offset] = $slot;
        $transformed = $this->transformRange($documentIndex, new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($first['post']['canonical_block_markup']), $first, $first['post'], $first['route'], $compact ? ListingExcerptProjection::length($cards) : 0, $boundGroups, false, $sharedText ?? array(), $bodyOffsets, $failure);
        if (null === $transformed || !$transformed['title'] || '' === $transformed['markup']) {
            $failure ??= 'title';
            return $this->fullArticleTemplate($documentIndex, $cards);
        }
        $template = UnreferencedEngineClasses::without($transformed['markup'], self::perCardPlacement($markup, $cards));
        // An id that some card lacks names the template card's own instance
        // (a per-card menu button); the loop repeats the template per post.
        $cardIds = array_map(static fn(array $card): array => self::instanceIds(substr($markup, $card['offset'], $card['length'])), $cards);
        $firstIds = self::instanceIds(substr($markup, $first['offset'], $first['length']));
        $template = self::withoutInstanceIds($template, 1 === count($cards) ? $firstIds : array_diff($firstIds, array_intersect(...$cardIds)));
        $gaps = array();
        for ($index = 1; $index < count($cards); ++$index) {
            $gaps[] = substr($markup, $cards[$index - 1]['offset'] + $cards[$index - 1]['length'], $cards[$index]['offset'] - ($cards[$index - 1]['offset'] + $cards[$index - 1]['length']));
        }
        $uniqueGaps = array_unique($gaps);
        if (1 === count($uniqueGaps) && '' !== trim($uniqueGaps[0]) && !str_contains($uniqueGaps[0], '<!-- wp:')) {
            $template .= $uniqueGaps[0];
        } elseif (1 === count($uniqueGaps) && 1 === preg_match('/^<!-- wp:(?:separator|spacer)\b/', trim($uniqueGaps[0]))) {
            $template .= $uniqueGaps[0];
        }
        return $this->withCardImageRatio($template, $markup, $cards);
    }

    /**
     * When Blogger's dated article rows differ in footer or widget shape,
     * fall back to the proven article slots rather than repeat one post's
     * labels, admin controls, or ad placeholders.
     *
     * @param list<array{offset:int,length:int,route:string,post:array<string,mixed>}> $cards
     */
    private function fullArticleTemplate(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $cards): ?string
    {
        $template = null;
        foreach ($cards as $card) {
            $markup = substr($index->markup, $card['offset'], $card['length']);
            $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
            $classes = self::blockClasses($markup);
            if (!in_array('date-outer', $classes, true)) return null;
            if (!str_contains($markup, 'date-posts')) return null;
            $body = self::articleBody($cardIndex);
            if (null === $body || !isset($this->postBodyRanges($cardIndex, $card['post'], $card['route'])[$body['offset']])) return null;
            $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($card['post']['canonical_block_markup']);
            $title = null;
            $date = null;
            foreach ($cardIndex->ranges() as $range) {
                if ($range['offset'] >= $body['offset']) break;
                if (array() !== $cardIndex->children($range)) continue;
                $slice = substr($markup, $range['offset'], $range['length']);
                $classes = self::blockClasses($slice);
                if (in_array('entry-title', $classes, true) && 'title' === $this->classifyCardBlock($slice, $card['post'], $card['route'], $postIndex)) $title = PostBlocks::title($slice);
                if (in_array('date-header', $classes, true) && 'date' === $this->classifyCardBlock($slice, $card['post'], $card['route'], $postIndex)) $date = PostBlocks::date($slice, listingCard: true);
            }
            if (null === $title || null === $date) return null;
            $template ??= $date . $title . '<!-- wp:post-content /-->';
        }
        return $template;
    }

    /** @return list<string> */
    private static function blockClasses(string $slice): array
    {
        return preg_split('/\s+/', trim((string) (PostBlocks::sourceAttributes($slice)['className'] ?? ''))) ?: array();
    }

    /**
     * Bind short, plain paragraph literals only at corresponding structural slots.
     * Empty labels are values too; they must not freeze the first card's label.
     *
     * @param list<array<string,mixed>> $cards
     * @param array<string,array<string,string>> $fields
     * @param array<int,array<int,true>> $bodySlots Body offsets by card offset.
     * @return array<int,string>|null Null when rows cannot be safely aligned.
     */
    private function literalFields(string $markup, array $cards, array &$fields, array $bodySlots): ?array
    {
        $rows = array();
        $trees = array();
        $slotted = array();
        foreach ($cards as $card) {
            $row = array();
            $slice = substr($markup, $card['offset'], $card['length']);
            $sliceIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($slice);
            $postBodies = $bodySlots[$card['offset']];
            $slotted[] = array() !== $postBodies;
            $singleImage = 1 === count(array_filter($sliceIndex->ranges(), static function (array $range) use ($sliceIndex): bool {
                if (array() !== $sliceIndex->children($range)) return false;
                $leaf = substr($sliceIndex->markup, $range['offset'], $range['length']);
                return 'image' === PostBlocks::sourceBlockName($leaf) || str_contains($leaf, '/responsive-media ');
            }));
            foreach ($sliceIndex->ranges() as $range) {
                // The card's rendering of its own post body is one opaque
                // post-content slot: bodies of different posts never share a
                // shape, and only the chrome around them must correspond.
                if (isset($postBodies[$range['offset']])) {
                    $row[$range['offset']] = array('markup' => '<!-- wp:post-content /-->', 'offset' => $card['offset'] + $range['offset'], 'children' => array(), 'name' => 'post-content', 'short' => false);
                    continue;
                }
                $leaf = substr($slice, $range['offset'], $range['length']);
                $children = $sliceIndex->children($range);
                // HTML lowering represents an empty source div as a group,
                // but its text-bearing counterpart as a synthetic paragraph.
                $attrs = PostBlocks::sourceAttributes($leaf);
                if (array() === $children && 'group' === PostBlocks::sourceBlockName($leaf) && str_contains((string) ($attrs['className'] ?? ''), 'blocks-engine-empty-visual-group') && '' === ListingExcerptProjection::text($leaf)) {
                    $attrs['className'] = trim(str_replace('blocks-engine-empty-visual-group', 'blocks-engine-synthetic-paragraph blocks-engine-source-box-paragraph', $attrs['className']));
                    $leaf = '<!-- wp:paragraph ' . BlockAttributes::encode($attrs) . ' --><p class="' . htmlspecialchars($attrs['className'], ENT_QUOTES, 'UTF-8') . '"></p><!-- /wp:paragraph -->';
                }
                // Name and skippable-label test are per node, not per alignment visit.
                $name = PostBlocks::sourceBlockName($leaf);
                $short = array() === $children && 'paragraph' === $name && preg_match('~<p\\b[^>]*>[^<]*</p>~s', $leaf) && mb_strlen(ListingExcerptProjection::text($leaf)) <= 160;
                if (self::isShareControl($leaf)) {
                    $row[$range['offset']] = array('markup' => $leaf, 'offset' => $card['offset'] + $range['offset'], 'children' => array(), 'name' => 'share-control', 'short' => false);
                    continue;
                }
                $image = $singleImage ? $this->cardImageSlot($sliceIndex, $range, $card['route']) : null;
                $row[$range['offset']] = array('markup' => $leaf, 'offset' => $card['offset'] + $range['offset'], 'children' => null === $image ? array_column($children, 'offset') : array(), 'name' => null === $image ? $name : 'featured-image', 'short' => $short, 'image' => $image);
            }
            $trees[] = $row;
        }
        // Align siblings, never a flat leaf sequence: an omitted label must
        // occupy the same position under the same corresponding parent.
        // Both offset lists are always suffixes of one children list (or the
        // root), so first offset plus count identifies each. Memoized per
        // tree: skipping short labels otherwise branches exponentially.
        $memo = array();
        $align = function (array $expected, array $actual, array $template, array $tree) use (&$align, &$memo): ?array {
            if (array() === $expected) return array() === $actual ? array() : null;
            $key = $expected[0] . ':' . count($expected) . '|' . ($actual[0] ?? '') . ':' . count($actual);
            if (array_key_exists($key, $memo)) return $memo[$key];
            $node = $template[$expected[0]];
            $matches = array();
            if (array() !== $actual) {
                $other = $tree[$actual[0]];
                if ($node['name'] === $other['name'] && (array() === $node['children']) === (array() === $other['children'])) {
                    $children = $align($node['children'], $other['children'], $template, $tree);
                    $rest = $align(array_slice($expected, 1), array_slice($actual, 1), $template, $tree);
                    if (null !== $children && null !== $rest) {
                        $matches[] = array_merge(array() === $node['children'] ? array($other) : $children, $rest);
                    }
                }
            }
            if ($node['short'] || 'featured-image' === $node['name']) {
                $rest = $align(array_slice($expected, 1), $actual, $template, $tree);
                if (null !== $rest) $matches[] = array_merge(array(null), $rest);
            }
            // Ambiguous omissions are not evidence of a corresponding slot.
            return $memo[$key] = 1 === count($matches) ? $matches[0] : null;
        };
        foreach ($trees as $tree) {
            $memo = array();
            $row = $align(array(array_key_first($trees[0])), array(array_key_first($tree)), $trees[0], $tree);
            if (null === $row) return null;
            $rows[] = $row;
        }
        $bound = array();
        $bodyTexts = array();
        foreach ($rows[0] as $index => $first) {
            $optional = in_array(null, array_column($rows, $index), true);
            if ('featured-image' === $first['name']) {
                $bound[$first['offset']] = $first['image'];
                continue;
            }
            $values = array();
            $signature = null;
            foreach ($rows as $cardIndex => $row) {
                if (null === $row[$index]) {
                    $values[] = '';
                    continue;
                }
                $leaf = $row[$index]['markup'];
                $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) ($cards[$cardIndex]['post']['canonical_block_markup'] ?? ''));
                // A metadata line ("May 2 · 3 min read") keeps its inline
                // markup when each of its parts repeats a line of the post.
                if ('paragraph' !== PostBlocks::sourceBlockName($leaf) || !preg_match('~<p\\b([^>]*)>(.*)</p>~s', $leaf, $match)) {
                    if ($optional) return null;
                    continue 2;
                }
                $metadataLine = str_contains($match[2], '<');
                if ($metadataLine && !ListingFieldProjection::isPostMetadataLine($leaf, self::leafTexts($postIndex))) {
                    if ($optional) return null;
                    continue 2;
                }
                $text = ListingExcerptProjection::text($leaf);
                if (mb_strlen($text) > 160 || ListingExcerptProjection::matches($leaf, $cards[$cardIndex]['post'])
                    || ListingExcerptProjection::isFlattenedBodyPrefix($text, $bodyTexts[$cardIndex] ??= self::bodyTexts($postIndex, $cards[$cardIndex]['post']))) {
                    if ($optional) return null;
                    continue 2;
                }
                $kind = $this->classifyCardBlock($leaf, $cards[$cardIndex]['post'], $cards[$cardIndex]['route'], $postIndex);
                if (!in_array($kind, array('unbound', 'chrome', 'body'), true)) {
                    if ($optional) return null;
                    continue 2;
                }
                // Do not turn an actual article paragraph into listing metadata.
                // When the article is already slotted, matching text outside
                // it can be chrome, even if the post document repeats that line.
                foreach ($slotted[$cardIndex] ? array() : $postIndex->ranges() as $bodyRange) {
                    // A metadata line may repeat the post's metadata row as a whole.
                    if ($metadataLine && array() !== $postIndex->children($bodyRange)) continue;
                    $body = substr($postIndex->markup, $bodyRange['offset'], $bodyRange['length']);
                    if ('' !== $text && $text === ListingExcerptProjection::text($body)) {
                        if ($optional) return null;
                        continue 3;
                    }
                }
                $shape = array(PostBlocks::sourceAttributes($leaf), $match[1]);
                if (null !== $signature && $signature !== $shape) {
                    if ($optional) return null;
                    continue 2;
                }
                $signature = $shape;
                $values[] = $match[2];
            }
            if (count(array_unique($values)) < 2) continue;
            $key = 'blocks_engine_listing_labels_' . substr(hash('sha256', $first['markup'] . ':' . $index), 0, 12);
            $bound[$first['offset']] = ListingFieldProjection::paragraph($first['markup'], PostBlocks::sourceAttributes($first['markup']), $key, $values[0]);
            foreach ($cards as $cardIndex => $card) $fields[$card['post']['source_path']][$key] = $values[$cardIndex];
        }
        return $bound;
    }

    /**
     * The outermost card containers that render only the card's own post body:
     * their article payload matches the post's own, or every leaf is proven
     * to be an article leaf by classifyCardBlock() and at least one has text.
     * transformRange() renders such a container as core/post-content.
     *
     * @param array<string,mixed> $post
     * @return array<int,true> Container offsets within the card.
     */
    private function postBodyRanges(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $cardIndex, array $post, string $route): array
    {
        $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) ($post['canonical_block_markup'] ?? ''));
        // A matching article boundary owns the entire payload, including
        // prose that resembles card metadata and empty layout blocks.
        $cardBody = self::articleBody($cardIndex);
        $postBody = self::articleBody($postIndex);
        if (null !== $cardBody && 0 !== $cardBody['offset']) {
            $payload = self::articlePayload($cardIndex, $cardBody);
            if (array() !== $payload && $payload === self::articlePayload($postIndex, $postBody)) return array($cardBody['offset'] => true);
        }
        $articleLeaves = array();
        foreach ($postIndex->ranges() as $range) {
            if (null !== $postBody && ($range['offset'] <= $postBody['offset'] || $range['offset'] >= $postBody['offset'] + $postBody['length'])) continue;
            if (array() !== $postIndex->children($range)) continue;
            $articleLeaves[self::leafIdentity(substr($postIndex->markup, $range['offset'], $range['length']))] = true;
        }
        if (array() === $articleLeaves) return array();
        $ranges = $cardIndex->ranges();
        // Each leaf of the card: whether it is an article leaf, and whether it
        // proves so by visible text.
        $leaves = array();
        foreach ($ranges as $range) {
            if (array() !== $cardIndex->children($range)) continue;
            $leaf = substr($cardIndex->markup, $range['offset'], $range['length']);
            $identity = self::leafIdentity($leaf);
            $leaves[] = array('offset' => $range['offset'], 'body' => !$this->isInlineMedia($leaf) && isset($articleLeaves[$identity]) && array() === $this->anchors($leaf) && 'body' === $this->classifyCardBlock($leaf, $post, $route, $postIndex), 'text' => '' !== ListingExcerptProjection::text($leaf));
        }
        $bodies = array();
        $end = -1;
        // The card root carries the title; only a container inside it can be the body.
        foreach (array_slice($ranges, 1) as $range) {
            if ($range['offset'] < $end || array() === $cardIndex->children($range)) continue;
            $text = false;
            foreach ($leaves as $leaf) {
                if ($leaf['offset'] < $range['offset'] || $leaf['offset'] >= $range['offset'] + $range['length']) continue;
                if (!$leaf['body']) continue 2;
                $text = $text || $leaf['text'];
            }
            if (!$text) continue;
            $bodies[$range['offset']] = true;
            $end = $range['offset'] + $range['length'];
        }
        return $bodies;
    }

    /** @param array<string,mixed> $card @return list<array{offset:int,markup:string,paragraphs:list<string>}> */
    private function linkedMetadataGroups(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $card): array
    {
        $markup = $index->markup;
        $linked = array();
        foreach ($index->ranges() as $range) {
            if ($range['offset'] <= $card['offset'] || $range['offset'] + $range['length'] >= $card['offset'] + $card['length']) continue;
            $paragraph = substr($markup, $range['offset'], $range['length']);
            $anchors = $this->anchors($paragraph);
            if ('paragraph' === PostBlocks::sourceBlockName($paragraph) && ListingFieldProjection::isLinkedMetadata($paragraph) && array() !== $anchors && !ListingExcerptProjection::matches($paragraph, $card['post']) && !array_filter($anchors, static fn(array $anchor): bool => self::hrefMatchesRoute($anchor['href'], $card['route']))) $linked[$range['offset']] = $range;
        }
        $groups = array();
        $grouped = array();
        foreach ($index->ranges() as $range) {
            if ($range['offset'] <= $card['offset'] || $range['offset'] + $range['length'] >= $card['offset'] + $card['length']) continue;
            $slice = substr($markup, $range['offset'], $range['length']);
            if ('group' !== PostBlocks::sourceBlockName($slice)) continue;
            $children = $index->children($range);
            if (array() === $children || array_filter($children, static fn(array $child): bool => !isset($linked[$child['offset']]))) continue;
            $groups[$range['offset']] = array('offset' => $range['offset'], 'markup' => $slice, 'paragraphs' => array_map(static fn(array $child): string => substr($markup, $child['offset'], $child['length']), $children), 'ranges' => $children);
            foreach ($children as $child) $grouped[$child['offset']] = true;
        }
        // A linked label row beside other card fields (a category list next
        // to the date) binds on its own.
        foreach (array_diff_key($linked, $grouped) as $offset => $range) {
            $groups[$offset] = array('offset' => $offset, 'markup' => substr($markup, $offset, $range['length']), 'paragraphs' => array(substr($markup, $offset, $range['length'])), 'ranges' => array($range));
        }
        ksort($groups);
        return array_values($groups);
    }

    /**
     * A card's prose that links only to its own post is that post's excerpt as
     * the source authored it, often a truncation of the body or a summary the
     * body does not contain. It binds only when every card carries one: the
     * excerpt block would generate text for a post whose excerpt is empty.
     *
     * @param list<array<string,mixed>> $cards
     * @param array<string,bool> $sharedText
     * @return array<string,string>|null Excerpt text by post source path.
     */
    private function authoredExcerpts(string $markup, array $cards, array $sharedText): ?array
    {
        // Own-link prose by card and by the wrapper it sits in; the title is
        // own-link prose too, so the excerpt is the slot no card titles.
        $slots = array();
        $titled = array();
        foreach ($cards as $cardIndex => $card) {
            $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($card['post']['canonical_block_markup']);
            $paragraphs = self::bodyTexts($postIndex, $card['post']);
            $slice = substr($markup, $card['offset'], $card['length']);
            $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($slice);
            foreach ($index->ranges() as $range) {
                if (array() !== $index->children($range)) continue;
                $leaf = substr($slice, $range['offset'], $range['length']);
                $text = ListingExcerptProjection::text($leaf);
                $anchors = $this->anchors($leaf);
                if ('paragraph' !== PostBlocks::sourceBlockName($leaf)) continue;
                // A slot can mix declared descriptions and clipped body text.
                // Prove each card independently rather than rejecting the slot
                // when one card already carries its post's description.
                $cut = ListingExcerptProjection::matches($leaf, $card['post']) || (array() === $anchors && (ListingExcerptProjection::isFlattenedBodyPrefix($text, $paragraphs)
                    || ListingExcerptProjection::isCutSummary($text, $card['post'], $paragraphs)));
                // The prose is the link itself, not text under a linked wrapper.
                if (!$cut && ('' === $text || 1 !== preg_match('/<p\b[^>]*>\s*<a\b[^>]*>.*<\/a>\s*<\/p>/s', $leaf) || array_filter($anchors, static fn(array $anchor): bool => !self::hrefMatchesRoute($anchor['href'], $card['route'])))) continue;
                $parent = $index->parent($range);
                $slot = null === $parent ? '' : (string) (PostBlocks::sourceAttributes(substr($slice, $parent['offset'], $parent['length']))['className'] ?? '');
                $slot = trim(preg_replace('/(?:^|\s)blocks-engine-editor-anchor-\S+/', '', $slot) ?? $slot);
                $kind = $this->classifyCardBlock($leaf, $card['post'], $card['route'], $postIndex, $sharedText);
                if ('title' === $kind) $titled[$slot] = true;
                // An excerpt may repeat a whole body paragraph verbatim.
                if ($cut || in_array($kind, array('unbound', 'body'), true)) $slots[$slot][$cardIndex][] = $text;
            }
        }
        $slots = array_filter(array_diff_key($slots, $titled), static fn(array $texts): bool => count($texts) === count($cards) && !array_filter($texts, static fn(array $found): bool => 1 !== count($found)));
        if (1 !== count($slots)) return null;
        $excerpts = array();
        foreach (reset($slots) as $cardIndex => $found) {
            $source = $cards[$cardIndex]['post']['source_path'];
            // A post shows one excerpt wherever it is listed.
            if ($found[0] !== ($this->authoredExcerpts[$source] ?? $found[0])) return null;
            $excerpts[$source] = $found[0];
        }
        return $excerpts;
    }

    /** @param array<string,mixed> $card */
    private function isExcerptCard(string $markup, array $card, array $sharedText = array()): bool
    {
        $description = false;
        $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($card['post']['canonical_block_markup']);
        $slice = substr($markup, $card['offset'], $card['length']);
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($slice))->ranges() as $range) {
            $paragraph = substr($slice, $range['offset'], $range['length']);
            if ('paragraph' !== PostBlocks::sourceBlockName($paragraph)) continue;
            if (ListingExcerptProjection::matches($paragraph, $card['post'])) { $description = true; continue; }
            if ('' !== ListingExcerptProjection::text($paragraph) && !$this->isInlineMedia($paragraph) && 'body' === $this->classifyCardBlock($paragraph, $card['post'], $card['route'], $postIndex, $sharedText) && !ListingFieldProjection::isLinkedMetadata($paragraph)) return false;
        }
        return $description;
    }

    /**
     * @param array{offset:int,length:int} $range
     * @param array<string,mixed> $post
     * @param array<string,true> $sharedText
     * @param array<int,true> $bodyOffsets Proven body offsets in the document index.
     * @return array{markup:string,title:bool,content:bool}|null
     */
    private function transformRange(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $postIndex, array $range, array $post, string $route, int $excerptLength = 0, array $boundGroups = array(), bool $linkedContainer = false, array $sharedText = array(), array $bodyOffsets = array(), ?string &$failure = null): ?array
    {
        if (isset($bodyOffsets[$range['offset']])) return array('markup' => '<!-- wp:post-content /-->', 'title' => false, 'content' => true);
        $markup = $index->markup;
        $slice = substr($markup, $range['offset'], $range['length']);
        if (isset($boundGroups[$range['offset']])) return array('markup' => $boundGroups[$range['offset']], 'title' => false, 'content' => false);
        $className = (string) (PostBlocks::sourceAttributes($slice)['className'] ?? '');
        if (self::isShareControl($slice) || preg_match('/\b(?:social|share-button|twitter-share)\b/', $className)) {
            return array('markup' => '', 'title' => false, 'content' => false);
        }
        if (preg_match('/\bseparator\b/', $className)) {
            return array('markup' => $slice, 'title' => false, 'content' => false);
        }
        $children = $index->children($range);
        if (isset(PostBlocks::sourceAttributes($slice)['wrappers'])) {
            foreach (PostBlocks::sourceAttributes($slice)['wrappers'] ?? array() as $wrapper) {
                if ('a' === ($wrapper['tagName'] ?? '') && self::hrefMatchesRoute((string) ($wrapper['attributes']['href'] ?? ''), $route)) $linkedContainer = true;
            }
        }
        if (array() === $children) {
            if ('paragraph' === PostBlocks::sourceBlockName($slice) && '' === ListingExcerptProjection::text($slice)) {
                foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
                    $identity = $node['attributes'] ?? array();
                    if ('a' === ($node['name'] ?? '') && self::hrefMatchesRoute((string) ($identity['href'] ?? ''), $route) && 'true' === ($identity['aria-hidden'] ?? '') && '-1' === ($identity['tabindex'] ?? '')) {
                        $attrs = array('className' => trim((string) ($identity['class'] ?? '') . ' blocks-engine-listing-overlay'), 'content' => '<span aria-hidden="true"></span>');
                        return array('markup' => '<!-- wp:read-more ' . BlockAttributes::encode($attrs) . ' /-->', 'title' => false, 'content' => false);
                    }
                }
            }
            if ($excerptLength > 0 && 'paragraph' === PostBlocks::sourceBlockName($slice) && ListingExcerptProjection::matches($slice, $post)) {
                $attrs = PostBlocks::sourceAttributes($slice);
                $blockVisibility = $attrs['metadata']['blockVisibility'] ?? null;
                unset($attrs['metadata']);
                if (null !== $blockVisibility) $attrs['metadata']['blockVisibility'] = $blockVisibility;
                $attrs['excerptLength'] = $excerptLength;
                $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' blocks-engine-authored-excerpt');
                return array('markup' => '<!-- wp:post-excerpt ' . BlockAttributes::encode($attrs) . ' /-->', 'title' => false, 'content' => false);
            }
            $kind = $this->classifyCardBlock($slice, $post, $route, $postIndex, $sharedText);
            // An unbound media leaf cannot be replaced by post-content: the
            // card may own media which the article body does not render.
            if ('body' === $kind && $this->isInlineMedia($slice)) $kind = 'chrome';
            // Identical textless media across every card is decorative chrome.
            if ('body' === $kind && '' === ListingExcerptProjection::text($slice) && isset($sharedText[self::leafIdentity($slice)])) $kind = 'chrome';
            if ($linkedContainer && 'heading' === PostBlocks::sourceBlockName($slice)) {
                $kind = 'title';
            } elseif ($linkedContainer && 'image' === PostBlocks::sourceBlockName($slice) && null !== PostBlocks::leadImage($slice)) {
                $kind = 'featured-image';
            }
            if ('title' === $kind) {
                return array('markup' => PostBlocks::title($slice), 'title' => true, 'content' => false);
            }
            if ('date' === $kind) {
                return array('markup' => PostBlocks::date($slice, listingCard: true, linkToPost: array() !== $this->anchors($slice) && $this->linksOnlyToRoute($slice, $route)), 'title' => false, 'content' => false);
            }
            if ('featured-image' === $kind) {
                return array('markup' => PostBlocks::featuredImage($slice), 'title' => false, 'content' => false);
            }
            if ('unbound' === $kind) {
                // Repeating an unbound per-post literal is no more truthful than
                // rendering the full article in its place. Decline the listing.
                if (!isset($sharedText[self::leafIdentity($slice)])) {
                    $failure = PostBlocks::sourceBlockName($slice) . '_text';
                    return null;
                }
                $kind = 'chrome';
            }
            // Media and other textless leaves carry no visible text to compare,
            // so they are shared only when every card renders the same markup.
            if ('chrome' === $kind && !isset($sharedText[self::leafIdentity($slice)])) {
                $failure = PostBlocks::sourceBlockName($slice) . '_markup';
                return null;
            }
            if ('permalink' === $kind) {
                $permalink = PostBlocks::permalink($slice);
                if (null !== $permalink) return array('markup' => $permalink, 'title' => false, 'content' => false);
                $kind = 'chrome';
            }
            if ('comments' === $kind || 'chrome' === $kind) {
                return array('markup' => $slice, 'title' => false, 'content' => false);
            }
            if ('skip' === $kind) {
                return array('markup' => '', 'title' => false, 'content' => false);
            }
            return array('markup' => '<!-- wp:post-content /-->', 'title' => false, 'content' => true);
        }
        $foundTitle = false;
        $emittedContent = false;
        $replacements = array();
        foreach ($children as $child) {
            $transformed = $this->transformRange($index, $postIndex, $child, $post, $route, $excerptLength, $boundGroups, $linkedContainer, $sharedText, $bodyOffsets, $failure);
            if (null === $transformed) return null;
            $foundTitle = $foundTitle || $transformed['title'];
            if ($transformed['content'] && $emittedContent) {
                $replacements[] = array('offset' => $child['offset'], 'length' => $child['length'], 'markup' => '');
                continue;
            }
            if ($transformed['content']) {
                $emittedContent = true;
            }
            $replacements[] = array('offset' => $child['offset'], 'length' => $child['length'], 'markup' => $transformed['markup']);
        }
        usort($replacements, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
        foreach ($replacements as $replacement) {
            $relative = $replacement['offset'] - $range['offset'];
            $slice = substr($slice, 0, $relative) . $replacement['markup'] . substr($slice, $relative + $replacement['length']);
        }
        // Native query slots own their per-post links. A retained source card
        // shell must not wrap them in the first post's static destination.
        $attrs = PostBlocks::sourceAttributes($slice);
        if (isset($attrs['wrappers'])) {
            $changed = false;
            $linkedWrappers = array();
            foreach ($attrs['wrappers'] as $index => &$wrapper) {
                if ('a' === ($wrapper['tagName'] ?? '') && self::hrefMatchesRoute((string) ($wrapper['attributes']['href'] ?? ''), $route)) {
                    $linkedWrappers[$index] = true;
                    $wrapper['tagName'] = 'div';
                    unset($wrapper['attributes']['href'], $wrapper['attributes']['target'], $wrapper['attributes']['rel']);
                    $changed = true;
                }
            }
            unset($wrapper);
            if ($changed) {
                // Rebuild from the declared wrappers and transformed children.
                // Replacing the first <a> with wrapper[0] duplicates outer boxes.
                $sliceIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($slice);
                $ranges = $sliceIndex->ranges();
                $inner = '';
                foreach ($sliceIndex->children($ranges[0]) as $child) $inner .= substr($slice, $child['offset'], $child['length']);
                preg_match('/^<!-- wp:([^ ]+)/', $slice, $name);
                foreach (array_reverse($attrs['wrappers'], true) as $index => $wrapper) {
                    $image = self::backgroundImage($wrapper);
                    if (null !== $image && self::postHasLeadImage($post, $image)) {
                        // Keep the authored box/styles on a shell. Core Cover's
                        // flex layout and minimum height would change this box.
                        // A native featured-image slot is positioned as its background.
                        $wrapper['attributes']['style'] = trim(preg_replace('/background-image\\s*:\\s*url\\(.*?\\)\\s*;?/i', '', $wrapper['attributes']['style']) ?? '');
                        $inner = '<!-- wp:post-featured-image {"className":"blocks-engine-listing-background"} /-->' . $inner;
                    }
                    if (isset($linkedWrappers[$index])) $wrapper['attributes']['class'] = trim((string) ($wrapper['attributes']['class'] ?? '') . ' blocks-engine-listing-card');
                    if (isset($linkedWrappers[$index])) $inner .= '<!-- wp:read-more {"className":"blocks-engine-listing-overlay","content":"<span aria-hidden=\\"true\\"></span>"} /-->';
                    $tag = $wrapper['tagName'];
                    $inner = '<!-- wp:' . $name[1] . ' ' . BlockAttributes::encode(array('wrappers' => array($wrapper))) . ' --><' . $tag . self::wrapperAttributes(array('wrappers' => array($wrapper))) . '>' . $inner . '</' . $tag . '><!-- /wp:' . $name[1] . ' -->';
                }
                $slice = $inner;
            }
        }
        return array('markup' => $slice, 'title' => $foundTitle, 'content' => $emittedContent && !$foundTitle);
    }

    private static function isShareControl(string $slice): bool
    {
        // A captured popup and its trigger carry per-instance state, not
        // post body content. Do not repeat either in a query template.
        return in_array('post-share-buttons', self::blockClasses($slice), true)
            && str_contains($slice, 'share-buttons-container') && str_contains($slice, 'sharing-button');
    }

    private function isInlineMedia(string $slice): bool
    {
        return !in_array(PostBlocks::sourceBlockName($slice), array('image', 'gallery', 'video', 'audio', 'embed', 'media-text', 'cover'), true)
            && 1 === preg_match('/<(?:img|video|picture|audio)\b/i', $slice . (string) (PostBlocks::sourceAttributes($slice)['content'] ?? ''));
    }

    /** @param array<string,mixed> $wrapper */
    private static function backgroundImage(array $wrapper): ?string
    {
        $style = (string) ($wrapper['attributes']['style'] ?? '');
        if (!preg_match('/background-image\\s*:\\s*url\\(\\s*["\' ]?([^"\')]+)["\' ]?\\s*\\)/i', $style, $match)) return null;
        return trim($match[1]);
    }

    /** @param array<string,mixed> $post */
    private static function postHasLeadImage(array $post, string $image): bool
    {
        $featured = $post['metadata']['featured_image']['asset_token'] ?? null;
        if (is_string($featured) && WordPressSitePlan::TOKEN_PREFIX . $featured . '}}' === $image) return true;
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) ($post['canonical_block_markup'] ?? '')))->ranges() as $range) {
            $slice = substr($post['canonical_block_markup'], $range['offset'], $range['length']);
            if ('image' !== PostBlocks::sourceBlockName($slice)) continue;
            $lead = PostBlocks::leadImage($slice);
            return null !== $lead && WordPressSitePlan::TOKEN_PREFIX . $lead['asset_token'] . '}}' === $image;
        }
        return false;
    }

    /**
     * Capture geometry on the card roots that differs between cards places
     * each card among its siblings (a runtime masonry or absolute layout).
     * One post template repeats one card for every post, so no card's
     * placement applies to all of them: the loop's cards flow instead.
     *
     * @param array<int,array{offset:int,length:int}> $cards @return array<string,true>
     */
    private static function perCardPlacement(string $markup, array $cards): array
    {
        $placements = array();
        foreach ($cards as $card) {
            $className = (string) (PostBlocks::sourceAttributes(substr($markup, $card['offset'], $card['length']))['className'] ?? '');
            preg_match_all('/(?<![\w-])be-inline-geometry-[0-9a-f]{16}(?:-[0-9a-f]{16})?(?![\w-])/', $className, $matches);
            $geometry = $matches[0];
            sort($geometry);
            $placements[implode(' ', $geometry)] = $geometry;
        }
        if (2 > count($placements)) return array();
        return array_fill_keys(array_merge(...array_values($placements)), true);
    }

    /**
     * Visible texts of the post's leaf blocks.
     *
     * @return array<string,true>
     */
    private static function leafTexts(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $postIndex): array
    {
        $texts = array();
        foreach ($postIndex->ranges() as $range) {
            if (array() === $postIndex->children($range)) $texts[ListingExcerptProjection::text(substr($postIndex->markup, $range['offset'], $range['length']))] = true;
        }
        unset($texts['']);
        return $texts;
    }

    /**
     * @param array<string,mixed> $post
     * @return list<string> Visible body leaves in order.
     */
    private static function bodyTexts(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $post): array
    {
        $body = self::articleBody($index);
        $texts = array();
        // A disclosure summary is visible inline markup in its parent block,
        // not a leaf block. Keep it in the same reading order as the leaves.
        $summaries = array();
        preg_match_all('~<summary\b[^>]*>(.*?)</summary>~is', $index->markup, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[1] as [$summary, $offset]) {
            if (null !== $body && ($offset <= $body['offset'] || $offset >= $body['offset'] + $body['length'])) continue;
            $summaries[$offset] = ListingExcerptProjection::text($summary);
        }
        foreach ($index->ranges() as $range) {
            if (null !== $body && ($range['offset'] <= $body['offset'] || $range['offset'] >= $body['offset'] + $body['length'])) continue;
            if (array() !== $index->children($range)) continue;
            $slice = substr($index->markup, $range['offset'], $range['length']);
            $text = ListingExcerptProjection::text($slice);
            if (null === $body && 'heading' === PostBlocks::sourceBlockName($slice) && $text === ($post['title'] ?? null)) {
                $texts = array();
                continue;
            }
            // A lowered embed can expose a fallback URL that wasn't prose in
            // the source summary. It does not contribute a body text leaf.
            if ('embed' === PostBlocks::sourceBlockName($slice) && $text === (PostBlocks::sourceAttributes($slice)['url'] ?? null)) continue;
            $texts[$range['offset']] = $text;
        }
        if (array() !== $texts) $texts += array_filter($summaries, static fn(int $offset): bool => $offset >= array_key_first($texts), ARRAY_FILTER_USE_KEY);
        ksort($texts);
        return array_values($texts);
    }

    /** Visible text identifies a card leaf; a textless leaf is identified by its markup. */
    private static function leafIdentity(string $leaf): string
    {
        $text = ListingExcerptProjection::text($leaf);
        // Capture geometry is positional state, and an element id names one
        // instance (each card's own menu button); neither is card identity.
        if ('' === $text) {
            $leaf = preg_replace('/\s*be-inline-geometry-[0-9a-f]+/', '', $leaf) ?? $leaf;
            $leaf = self::withoutInstanceIds($leaf, self::instanceIds($leaf));
        }
        return '' !== $text ? $text : "\0" . $leaf;
    }

    /**
     * Element ids a block declares: HTML `id` attributes, its block `id` or
     * `anchor` attribute, and the authored id a capture keeps as a responsive
     * fragment beside a variant-specific id.
     *
     * @return list<string>
     */
    private static function instanceIds(string $markup): array
    {
        $fragment = preg_quote(\Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence::RESPONSIVE_FRAGMENT, '/');
        preg_match_all('/\s(?:id|' . $fragment . ')=(?:"|\\\\u0022)([^"\\\\]+)(?:"|\\\\u0022)|"name":"' . $fragment . '","value":"([^"\\\\]+)"/', $markup, $html);
        preg_match_all('/"(?:id|anchor)":("(?:[^"\\\\]|\\\\.)+")/', $markup, $block);
        return array_values(array_unique(array_merge(array_filter(array_merge($html[1], $html[2])), array_filter(array_map(static fn(string $json): mixed => json_decode($json), $block[1]), 'is_string'))));
    }

    /**
     * Drop the given ids and every attribute that refers to one of them (a
     * capture fragment, `aria-controls`), in block attributes and in HTML.
     *
     * @param array<string> $ids
     */
    private static function withoutInstanceIds(string $markup, array $ids): string
    {
        if (array() === $ids) return $markup;
        $quoted = implode('|', array_map(static fn(string $id): string => preg_quote($id, '/'), $ids));
        $withoutAnchorClass = static fn(string $value): string => preg_replace('/(?<![\w-])blocks-engine-editor-anchor-(?:' . $quoted . ')(?![\w-]) */', '', $value) ?? $value;
        $html = static function (string $value) use ($quoted, $withoutAnchorClass): string {
            $value = preg_replace('/\s[A-Za-z][\w:.-]*="(?:' . $quoted . ')"/', '', $value) ?? $value;
            return preg_replace_callback('/\sclass="[^"]*"/', static fn(array $match): string => $withoutAnchorClass($match[0]), $value) ?? $value;
        };
        $walk = static function (array $attrs) use (&$walk, $html, $ids, $withoutAnchorClass): array {
            $list = array_is_list($attrs);
            foreach ($attrs as $key => $value) {
                if (is_string($value) && in_array($value, $ids, true)) unset($attrs[$key]);
                elseif (is_array($value) && in_array($value['value'] ?? null, $ids, true)) unset($attrs[$key]);
                elseif (is_array($value)) $attrs[$key] = $walk($value);
                elseif (is_string($value)) $attrs[$key] = in_array($key, array('class', 'className'), true) ? $withoutAnchorClass($value) : $html($value);
            }
            return $list ? array_values($attrs) : $attrs;
        };
        $markup = preg_replace_callback('/<!--\s*wp:(\S+)\s+(\{.*?\})\s*(\/?)-->/s', static function (array $match) use ($walk): string {
            $attrs = json_decode($match[2], true);
            return is_array($attrs) ? '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($walk($attrs)) . ' ' . $match[3] . '-->' : $match[0];
        }, $markup) ?? $markup;
        return implode('', array_map(static fn(string $piece): string => str_starts_with($piece, '<!--') ? $piece : $html($piece), preg_split('/(<!--.*?-->)/s', $markup, -1, PREG_SPLIT_DELIM_CAPTURE) ?: array($markup)));
    }

    /** @param array<string,mixed> $attrs */
    private static function wrapperAttributes(array $attrs): string
    {
        $html = '';
        foreach ($attrs['wrappers'][0]['attributes'] ?? array() as $name => $value) {
            $html .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        return $html;
    }

    /** @param array<string,mixed> $post */
    public function classifyCardBlock(string $slice, array $post, string $route, \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $postIndex, array $sharedText = array()): string
    {
        $anchors = $this->anchors($slice);
        foreach ($anchors as $anchor) {
            if (str_contains(strtolower($anchor['href']), '#comment') || preg_match('/\bcomments?\b/i', $anchor['text'])) {
                return 'comments';
            }
        }
        $hasRouteLink = false;
        foreach ($anchors as $anchor) {
            if (self::hrefMatchesRoute($anchor['href'], $route)) {
                $hasRouteLink = true;
                break;
            }
        }
        $name = PostBlocks::sourceBlockName($slice);
        if ($hasRouteLink && (in_array($name, array('heading', 'post-title'), true) || (in_array($name, array('paragraph', 'list-item'), true) && ListingExcerptProjection::text($slice) === ($post['title'] ?? null)))) {
            return 'title';
        }
        $timestamp = is_string($post['publication_timestamp'] ?? null) ? $post['publication_timestamp'] : null;
        // The entire visible leaf matching this post's timestamp is sufficient
        // evidence, even when the date class lives on a surrounding group.
        if (null !== $timestamp && PublicationDate::fromVisibleText(ListingExcerptProjection::text($slice)) === $timestamp) {
            return 'date';
        }
        // A day-only date (no time of day in its format) names the post's
        // publication day as the source rendered it, in the source's offset.
        $visible = ListingExcerptProjection::text($slice);
        $format = PublicationDate::visibleFormat($visible);
        $published = is_string($post['publication_local_time'] ?? null) ? $post['publication_local_time'] : $timestamp;
        if (null !== $published && null !== $format && !preg_match('/[aABgGhHisuv]/', $format) && false !== ($day = date_create_immutable($published)) && $day->format($format) === $visible) {
            return 'date';
        }
        foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
            if ('tag' !== ($node['kind'] ?? null) || !is_int($node['inner_offset'] ?? null)) {
                continue;
            }
            $attributes = ArrayField::array($node, 'attributes');
            $datedTime = null !== $timestamp && 'time' === ($node['name'] ?? '') && is_string($attributes['datetime'] ?? null);
            // A machine-readable datetime proves the slot even when the visible
            // text only carries the day of a timestamp that has a time of day.
            // The text must still be a date: post-date renders a date, so a
            // time of day stamped with the post's day (an event's start time)
            // stays authored content.
            if ($datedTime && PublicationDate::normalize((string) $attributes['datetime']) === $timestamp
                && null !== PublicationDate::fromVisibleText(HtmlMarkupParser::innerText($slice, 'time', $node['inner_offset']))) {
                return 'date';
            }
            if (!PublicationDate::isVisibleElement((string) ($node['name'] ?? ''), $attributes) && !$datedTime) {
                continue;
            }
            $parsed = PublicationDate::fromVisibleText(HtmlMarkupParser::innerText($slice, (string) $node['name'], $node['inner_offset']));
            if (null !== $parsed && (null === $timestamp || $parsed === $timestamp)) {
                return 'date';
            }
        }
        if (preg_match('/<(?:iframe|fb:like)\b/i', $slice) || preg_match('/\b(?:blog-social|share-button|twitter-share)\b/', $slice)) {
            return 'skip';
        }
        if ('image' === $name && $hasRouteLink && null !== PostBlocks::leadImage($slice)) {
            return 'featured-image';
        }
        if (in_array($name, array('image', 'gallery', 'video', 'audio', 'embed', 'media-text', 'cover'), true) || preg_match('/<(?:img|video|picture|audio)\b/i', $slice . (string) (PostBlocks::sourceAttributes($slice)['content'] ?? ''))) {
            return 'body';
        }
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($slice), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '', " \t\n\r\0\x0B\xC2\xA0");
        // A wordless, mediumless link to the card's own post renders nothing;
        // the title already carries the permalink.
        if ('' === $text && array() !== $anchors && !array_filter($anchors, static fn(array $anchor): bool => !self::hrefMatchesRoute($anchor['href'], $route))) {
            return 'skip';
        }
        // An empty named target (a `<a name>` bookmark carrying the post's
        // own id) renders nothing, and its id belongs to one post only.
        if ('' === $text && self::isBookmarkTarget($slice)) return 'skip';
        // A separator class marks a divider only while it renders no words;
        // Blogger also names authored text wrappers "separator".
        if ('' === $text || in_array($name, array('separator', 'spacer'), true) || (preg_match('/\bseparator\b/', (string) (PostBlocks::sourceAttributes($slice)['className'] ?? '')) && !preg_match('/[\p{L}\p{N}]/u', $text))) {
            return 'chrome';
        }
        // Identical card text is chrome, even when the post repeats it. When
        // it links only to the card's own post (a "Read more" button), its
        // link is the post's permalink, not the first card's literal URL.
        if (isset($sharedText[self::leafIdentity($slice)])) {
            return array() !== $anchors && !array_filter($anchors, static fn(array $anchor): bool => !self::hrefMatchesRoute($anchor['href'], $route)) ? 'permalink' : 'chrome';
        }
        // Recognize actual article leaves before considering unbound card text.
        $postMarkup = $postIndex->markup;
        foreach ($postIndex->ranges() as $range) {
            if (array() !== $postIndex->children($range)) continue;
            if (ListingExcerptProjection::text(substr($postMarkup, $range['offset'], $range['length'])) === ListingExcerptProjection::text($slice)) return 'body';
        }
        // Keep the legacy content-listing contract for paragraphs without an
        // authored summary. Summary cards must never infer body ownership from
        // an otherwise unrecognized text leaf.
        return ListingExcerptProjection::matches($slice, $post) || ('paragraph' === $name && null === ListingExcerptProjection::description($post)) ? 'body' : 'unbound';
    }

    /** @return array{offset:int,length:int}|null A unique microformat article body. */
    public static function articleBody(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index): ?array
    {
        $body = null;
        foreach ($index->ranges() as $range) {
            if (array() === $index->children($range)) continue;
            $slice = substr($index->markup, $range['offset'], $range['length']);
            if (!in_array('entry-content', self::blockClasses($slice), true)) continue;
            // A generic entry-content wrapper alone is not an article boundary.
            for ($parent = $index->parent($range); null !== $parent; $parent = $index->parent($parent)) {
                if (in_array('hentry', self::blockClasses(substr($index->markup, $parent['offset'], $parent['length'])), true)) break;
            }
            if (null === $parent) continue;
            if (null !== $body) return null;
            $body = $range;
        }
        return $body;
    }

    /** @param array{offset:int,length:int}|null $range @return list<string> */
    private static function articlePayload(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, ?array $range): array
    {
        $leaves = array();
        $hasText = false;
        foreach ($index->ranges() as $leaf) {
            if (null !== $range && ($leaf['offset'] <= $range['offset'] || $leaf['offset'] >= $range['offset'] + $range['length'])) continue;
            if (array() !== $index->children($leaf)) continue;
            $body = substr($index->markup, $leaf['offset'], $leaf['length']);
            $text = ListingExcerptProjection::text($body);
            $name = PostBlocks::sourceBlockName($body);
            if ('' === $text && in_array($name, array('spacer', 'separator'), true)) continue;
            $links = array();
            foreach (HtmlMarkupParser::htmlMarkupNodes($body) as $node) {
                if ('tag' !== ($node['kind'] ?? null)) continue;
                $tag = $node['name'] ?? '';
                $attrs = $node['attributes'] ?? array();
                if ('a' === $tag && isset($attrs['href'])) $links[] = array('a', $attrs['href']);
                if (in_array($tag, array('img', 'picture', 'video', 'audio', 'source', 'iframe'), true)) {
                    $links[] = array($tag, $attrs['src'] ?? '', $attrs['srcset'] ?? '', $attrs['poster'] ?? '');
                }
            }
            // The same HTML can lower into one paragraph or several (for
            // example, when whitespace styles split a run of line breaks).
            // Compare prose and ordered media/link targets, not capture CSS.
            if ('' === $text && array() === $links && in_array($name, array('group', 'paragraph'), true)
                && !preg_match('~<(?!/?(?:div|p|span|mark|em|strong|b|i|br)\b|!--)[a-z/]~i', $body)) continue;
            $hasText = $hasText || '' !== $text;
            if ('' !== $text) $leaves['text'][] = $text;
            foreach ($links as $link) $leaves['links'][] = $link;
            if ('' === $text && array() === $links) $leaves['other'][] = self::leafIdentity($body);
        }
        return $hasText ? array(implode(' ', $leaves['text']), serialize($leaves['links'] ?? array()), serialize($leaves['other'] ?? array())) : array();
    }

    /** An empty block that only names a fragment target: no box, no content. */
    private static function isBookmarkTarget(string $slice): bool
    {
        $attrs = PostBlocks::sourceAttributes($slice);
        if (!is_string($attrs['anchor'] ?? null) || '' === $attrs['anchor']) return false;
        $classes = preg_split('/\s+/', trim((string) ($attrs['className'] ?? ''))) ?: array();
        if (array_diff(array_filter($classes), array('blocks-engine-empty-visual-group')) || array_diff(array_keys($attrs), array('anchor', 'className', 'metadata'))) return false;
        return 1 === preg_match('~^<!-- wp:group \{.*?\} --><div\b[^>]*></div><!-- /wp:group -->$~s', trim($slice));
    }

    /** @param array<int,array<string,mixed>> $posts */
    public function replaceArchives(string $markup, array $posts): string
    {
        $months = $this->postMonths($posts);
        if (array() === $months) {
            return $markup;
        }
        $best = null;
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup))->ranges() as $range) {
            $slice = substr($markup, $range['offset'], $range['length']);
            if (str_contains($slice, '<!-- wp:query') || str_contains($slice, '<!-- wp:post-template') || str_contains($slice, '<!-- wp:archives')) {
                continue;
            }
            $labels = array();
            $other = false;
            foreach ($this->anchors($slice) as $anchor) {
                if (1 === preg_match('/^[A-Z][a-z]+ \d{4}$/', $anchor['text'])) {
                    $labels[$anchor['text']] = true;
                    continue;
                }
                $other = true;
            }
            ksort($labels);
            if ($other || $labels !== $months) {
                continue;
            }
            if (null === $best || $range['length'] < $best['length']) {
                $best = $range;
            }
        }
        if (null === $best) {
            return $markup;
        }
        return substr($markup, 0, $best['offset']) . '<!-- wp:archives /-->' . substr($markup, $best['offset'] + $best['length']);
    }

    /** @param array<int,array<string,mixed>> $posts @return array<string,true> */
    private function postMonths(array $posts): array
    {
        $months = array();
        foreach ($posts as $post) {
            if (!is_string($post['publication_timestamp'] ?? null)) {
                continue;
            }
            try {
                $date = new \DateTimeImmutable($post['publication_timestamp']);
            } catch (\Exception) {
                continue;
            }
            $months[$date->setTimezone(new \DateTimeZone('UTC'))->format('F Y')] = true;
        }
        ksort($months);
        return $months;
    }

    /** @return array<int,array{href:string,text:string}> */
    private function anchors(string $html): array
    {
        // Card matching asks for every block range's anchors once per post
        // route, and listing passes revisit the same slices.
        return $this->anchorsByMarkup[hash('xxh128', $html)] ??= self::parseAnchors($html);
    }

    /** @return list<array{href:string,text:string}> */
    private static function parseAnchors(string $html): array
    {
        $anchors = array();
        foreach (HtmlMarkupParser::htmlMarkupNodes($html) as $node) {
            if ('comment' === ($node['kind'] ?? null) && str_starts_with(trim((string) ($node['content'] ?? '')), 'wp:navigation-link ')) {
                $attrs = BlockAttributes::decodeComment((string) $node['content']);
                if (is_string($attrs['url'] ?? null)) $anchors[] = array('href' => $attrs['url'], 'text' => (string) ($attrs['label'] ?? ''));
            }
            if ('tag' !== ($node['kind'] ?? null) || 'a' !== ($node['name'] ?? null) || !is_string($node['attributes']['href'] ?? null)) {
                continue;
            }
            $href = html_entity_decode($node['attributes']['href'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = is_int($node['inner_offset'] ?? null) ? HtmlMarkupParser::innerText($html, 'a', $node['inner_offset']) : '';
            $anchors[] = array('href' => $href, 'text' => $text);
        }
        return $anchors;
    }

    /**
     * The term each post's related listing is scoped to, or null when no term
     * explains every post's cards (the listing then stays latest posts).
     *
     * A post's cards are explained by a term it belongs to when they are
     * distinct other members of it, and their count is min(perPage,
     * members - 1) for the largest card count perPage. Sources may shuffle
     * related cards on each load, so membership is the proof, not order: a
     * term's listings keep date order only when every card list is its
     * newest other members, newest first, with no tied timestamps among them.
     * Otherwise they are random, as the source showed. When several terms
     * explain a post, the smallest one is the closest description.
     *
     * @param array<string,list<?string>> $cardsByPost Card source paths each post lists, in order (null for an unmatched card).
     * @param array<int,array<string,mixed>> $posts Every site post, for publication timestamps.
     * @param array<int,array<string,mixed>> $terms The plan's taxonomy entities.
     * @param bool $uniform Whether every post renders one template, so they all need the same scope.
     * @return array<string,array{taxonomy:string,slug:string,order_by:string,per_page:int}>|null
     */
    public static function relatedTermScopes(array $cardsByPost, array $posts, array $terms, bool $uniform): ?array
    {
        if (array() === $cardsByPost) return null;
        $timestamps = array();
        foreach ($posts as $post) if (is_string($post['source_path'] ?? null) && is_string($post['publication_timestamp'] ?? null)) $timestamps[$post['source_path']] = $post['publication_timestamp'];
        $perPage = max(array_map('count', $cardsByPost));
        $choices = array();
        foreach ($cardsByPost as $source => $cards) {
            if (array() === $cards || in_array(null, $cards, true) || in_array($source, $cards, true) || count(array_unique($cards)) !== count($cards)) return null;
            $best = null;
            foreach ($terms as $term) {
                if ('taxonomy_term' !== ($term['kind'] ?? null) || !is_string($term['taxonomy'] ?? null) || !is_string($term['slug'] ?? null)) continue;
                $members = $term['membership_source_paths'] ?? array();
                if (!in_array($source, $members, true)) continue;
                $others = array_values(array_diff($members, array($source)));
                if (array() !== array_diff($cards, $others) || count($cards) !== min($perPage, count($others))) continue;
                if (null === $best || count($others) < count($best['others'])) $best = array('taxonomy' => $term['taxonomy'], 'slug' => $term['slug'], 'others' => $others);
            }
            if (null === $best) return null;
            $choices[$source] = $best;
        }
        $newestFirst = array();
        foreach ($choices as $source => $choice) {
            $key = $choice['taxonomy'] . ':' . $choice['slug'];
            $stamps = array_map(static fn(string $member): ?string => $timestamps[$member] ?? null, $choice['others']);
            $ordered = !in_array(null, $stamps, true) && count(array_unique($stamps)) === count($stamps);
            if ($ordered) {
                $newest = array_combine($choice['others'], $stamps);
                arsort($newest, SORT_STRING);
                $ordered = array_slice(array_keys($newest), 0, count($cardsByPost[$source])) === $cardsByPost[$source];
            }
            $newestFirst[$key] = ($newestFirst[$key] ?? true) && $ordered;
        }
        if ($uniform && count($newestFirst) > 1) return null;
        $scopes = array();
        foreach ($choices as $source => $choice) {
            $scopes[$source] = array('taxonomy' => $choice['taxonomy'], 'slug' => $choice['slug'], 'order_by' => $newestFirst[$choice['taxonomy'] . ':' . $choice['slug']] ? 'date' : 'rand', 'per_page' => $perPage);
        }
        return $scopes;
    }

    /** A stable set of linked routes, independent of slider state and geometry. */
    public function cardRouteIdentity(string $markup): string
    {
        $routes = array();
        foreach ($this->anchors($markup) as $anchor) {
            if ('' === $anchor['href'] || str_starts_with($anchor['href'], '#')) continue;
            foreach (self::routeKeys($anchor['href']) as $route) $routes[$route] = true;
        }
        $keys = array_keys($routes);
        sort($keys);
        return array() === $keys ? $markup : json_encode($keys);
    }

    /** @param array<int,string> $routes */
    /** Whether every link in a block addresses the given post route. */
    public function linksOnlyToRoute(string $slice, string $route): bool
    {
        foreach ($this->anchors($slice) as $anchor) if (!self::hrefMatchesRoute($anchor['href'], $route)) return false;
        return true;
    }

    private static function hrefMatchesRoute(string $href, string $route): bool
    {
        return in_array($route, self::routeKeys($href), true);
    }

    /** Whether a link addresses this site's home page. */
    private function linksHome(string $href): bool
    {
        $href = trim($href);
        if ('' === $href || str_starts_with($href, '#')) return false;
        $parts = parse_url($href);
        if (!is_array($parts)) return false;
        if (isset($parts['host']) || isset($parts['scheme'])) {
            $origin = parse_url($this->sourceOrigin);
            if (!isset($parts['host'], $origin['host']) || strtolower($parts['host']) !== strtolower($origin['host'])) return false;
        }
        $path = '/' . trim((string) ($parts['path'] ?? ''), '/');
        return '/' === $path || '/index.html' === $path;
    }

    /** @return list<string> The listing route paths an href addresses. */
    private static function routeKeys(string $href): array
    {
        $path = parse_url($href, PHP_URL_PATH);
        if (!is_string($path) || '' === $path) {
            $path = $href;
        }
        $path = '/' . trim($path, '/');
        return str_ends_with($path, '/index.html') ? array($path, substr($path, 0, -11)) : array($path);
    }
}
