<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\DocumentVariantIds;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/**
 * Moves the chrome that every post repeats out of post content and into the
 * single-post template.
 *
 * Captured posts each carry the same byline, share bar, related-posts section
 * or comment form around their body. Rendering that chrome once from the
 * template, with core post blocks bound to each post, keeps post content to
 * the article itself and lets WordPress render the rest per post.
 *
 * One instance serves one site plan run.
 */
final class PostChrome
{
    /** URL attributes in HTML; serialized block JSON additionally uses "url". */
    private const URL_ATTRIBUTES = 'src|href|srcset|poster|action|formaction|cite|data|xlink:href';
    /**
     * Related-section card projections by shared heading, for the post group
     * being factored. A projection reads every post in the group, so it is
     * built once per group rather than once per post.
     *
     * @var array<string,array{template:string,fields:array<string,array<string,mixed>>,featured_images:array<string,array<string,mixed>>}|null>
     */
    private array $relatedSectionProjections = array();

    /**
     * Each post's related sections, keyed by shared section identities,
     * then by post markup. Indexed once per group rather than once per
     * post and shared heading.
     *
     * @var array<string,array<string,array{index:\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex,sections:list<array{owner:array{offset:int,length:int},section:array{heading:string,items:list<array{offset:int,length:int}>}}>}>>
     */
    private array $peerSections = array();

    /**
     * Related-section term scopes by shared heading, then by post source
     * path. Decided once over a whole template's posts, before layout groups
     * split it, so each term's scoped query gives its posts their own group.
     *
     * @var array<string,array<string,array{taxonomy:string,slug:string,order_by:string,per_page:int}>|null>
     */
    private array $relatedTermScopes = array();

    /** @var array<string,array<string,array<int,string>>> Author blocks by leaf offset, per post source and markup. */
    private array $authorBylines = array();

    /** @var array<string,bool> Whether each related section leaves out the post it is shown on. */
    private array $omitsCurrentPost = array();

    /**
     * The term scope each post's latest document pass gave its related
     * queries, by source path then heading (null for latest posts).
     *
     * @var array<string,array<string,array<string,mixed>|null>>
     */
    private array $renderedRelatedScopes = array();

    /**
     * Shared chrome identities by evidence posts (keys, titles and markup).
     *
     * @var array<string,array<string,true>>
     */
    private array $sharedIdentities = array();

    /** @var array<int,array<string,mixed>> The plan's taxonomy entities. */
    private array $taxonomyEntities = array();
    private ?AuthorProfileLinks $authorProfiles = null;

    public function useAuthorProfiles(AuthorProfileLinks $profiles): void
    {
        $this->authorProfiles = $profiles;
    }

    private PostBylineDates $bylineDates;
    private PostLabelRows $labelRows;

    /** Whether every post renders one single template, with no layout groups. */
    private bool $uniformTemplate = false;
    /** Whether post content is the inner children of a hoisted template frame. */
    private bool $framedContent = false;
    /** Whether layouts compare without rule-match classes: some of the template's posts carry them and others none. */
    private bool $ruleMatchBlind = false;
    /** The post type whose articles are being factored: posts, or pages that share an article layout. */
    private string $articleType = 'post';

    /** @var list<array<string,mixed>> Original site posts, across layout groups. */
    private array $allPosts = array();

    /** @var array<string,array<string,mixed>> Fields committed by successful projections. */
    private array $projectedFields = array();

    /** @var array<string,array<string,mixed>> Related-card images from successfully factored groups. */
    private array $projectedFeaturedImages = array();

    /** @var array<string,array<string,mixed>> Findings from the latest document pass only. */
    private array $orderRetained = array();

    /**
     * @param \Closure(string):string $chromeIdentity The site plan's shared chrome identity of a block.
     * @param \Closure(array<string,mixed>):void $recordFinding Records a unit the plan kept or rewrote instead of failing.
     */
    public function __construct(private readonly ListingQueryLoops $listings, private readonly \Closure $chromeIdentity, private readonly \Closure $recordFinding)
    {
    }

    /**
     * @param array<int,array<string,mixed>> $pages
     * @return array<int,array<string,mixed>>
     */
    public function extractCommentForms(array $pages): array
    {
        // Only factor a shared post primitive when every captured post has it
        // and nothing renderable follows any occurrence in its original context.
        $pattern = '~<!-- wp:comments -->\\s*<div class="wp-block-comments">\\s*<!-- wp:post-comments-form (?:(\{.*?\}) )?/-->\\s*</div>\\s*<!-- /wp:comments -->~';
        $posts = array_filter($pages, static fn(array $page): bool => 'post' === ($page['post_type'] ?? null) && empty($page['synthetic']));
        if (array() === $posts) return $pages;
        $closingOnly = '~\A(?:\s|<!--\s*/wp:[a-zA-Z0-9_/-]+\s*-->|</[a-zA-Z][a-zA-Z0-9:-]*\s*>)*\z~';
        $attributes = array();
        foreach ($posts as $post) {
            $markup = $post['canonical_block_markup'];
            if (!preg_match_all($pattern, $markup, $matches, PREG_OFFSET_CAPTURE)) return $pages;
            foreach ($matches[0] as [$form, $offset]) {
                if (1 !== preg_match($closingOnly, substr($markup, $offset + strlen($form)))) return $pages;
            }
            foreach ($matches[1] as $match) $attributes[$match[0]] = true;
        }
        // One template form shows one title: forms that word it differently stay.
        if (1 !== count($attributes)) return $pages;
        $title = json_decode((string) array_key_first($attributes), true)['metadata'][RenderMetadataVocabulary::COMMENT_REPLY_TITLE] ?? null;
        foreach ($posts as $index => $post) {
            $pages[$index]['canonical_block_markup'] = preg_replace($pattern, '', $post['canonical_block_markup']);
            $pages[$index]['metadata']['native_comment_form'] = true;
            if (null !== $title) $pages[$index]['metadata']['comment_reply_title'] = $title;
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($pages[$index]['canonical_block_markup']);
        }
        return $pages;
    }

    /**
     * The captured composer's box and what stands in for it: every range is a
     * comments area with the native box that holds only it.
     *
     * @return list<array{offset:int,length:int,default:bool}>
     */
    private static function commentAreas(string $markup): array
    {
        if (!str_contains($markup, RenderMetadataVocabulary::COMMENT_AREA)) return array();
        $areas = array();
        $index = new BlockMarkupIndex($markup);
        foreach ($index->ranges() as $range) {
            if (0 !== substr_compare($markup, '<!-- wp:comments ', $range['offset'], strlen('<!-- wp:comments '))) continue;
            $default = PostBlocks::sourceAttributes(substr($markup, $range['offset'], $range['length']))['metadata'][RenderMetadataVocabulary::COMMENT_AREA] ?? null;
            if (!is_bool($default)) continue;
            $box = $index->parent($range);
            if (null === $box || (1 !== count($index->children($box)) && !in_array(
                RenderMetadataVocabulary::COMMENT_LAUNCHER_CLASS,
                preg_split('/\s+/', (string) (PostBlocks::sourceAttributes(substr($markup, $box['offset'], $box['length']))['className'] ?? '')) ?: array(),
                true
            ))) $box = $range;
            $areas[] = array('offset' => $box['offset'], 'length' => $box['length'], 'default' => $default);
        }
        return $areas;
    }

    /**
     * Take the areas out of the given pages. A post keeps its areas while its
     * chrome is factored, so they reach the single template in the place each
     * device copy gives them; what is left in a post's content is not chrome.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     */
    public static function withoutCommentAreas(array &$pages, array &$declarations, array &$records, bool $posts): void
    {
        $edits = array();
        foreach ($pages as $key => $page) {
            if (!$posts && 'post' === ($page['post_type'] ?? null)) continue;
            foreach (self::commentAreas((string) ($page['canonical_block_markup'] ?? '')) as $area) $edits[$key][$area['offset']] = array('', $area['length']);
        }
        BindingAnchors::rewriteDocuments($pages, $edits, $declarations, $records);
    }

    /**
     * The area a single template takes when factoring left none in it: the
     * default device's, without the gate of that copy.
     *
     * @param array<int,array<string,mixed>> $pages
     * @return array{markup:string,source_path:string}|null
     */
    public static function sharedCommentArea(array $pages): ?array
    {
        $shared = null;
        foreach ($pages as $page) {
            if ('post' !== ($page['post_type'] ?? null)) continue;
            foreach (self::commentAreas((string) $page['canonical_block_markup']) as $area) {
                if (null !== $shared && !$area['default']) continue;
                $box = substr($page['canonical_block_markup'], $area['offset'], $area['length']);
                $end = (int) strpos($box, '-->') + 3;
                $attrs = PostBlocks::sourceAttributes($box);
                unset($attrs['metadata']['blockVisibility']['viewport']);
                if (empty($attrs['metadata']['blockVisibility'])) unset($attrs['metadata']['blockVisibility']);
                if (empty($attrs['metadata'])) unset($attrs['metadata']);
                $name = PostBlocks::sourceBlockName($box);
                $box = '<!-- wp:' . $name . (array() === $attrs ? '' : ' ' . BlockAttributes::encode($attrs)) . ' -->' . substr($box, $end);
                $deviceClasses = array_filter(preg_split('/\s+/', (string) ($attrs['className'] ?? '')) ?: array(), static fn (string $class): bool => CaptureEvidence::isDeviceIslandClass($class)
                    || str_starts_with($class, EngineMarker::DEVICE_ONLY_CLASS_PREFIX) || str_starts_with($class, EngineMarker::DEVICE_HIDE_CLASS_PREFIX));
                $shared = array('markup' => UnreferencedEngineClasses::without($box, array_fill_keys($deviceClasses, true)), 'source_path' => $page['source_path']);
                if ($area['default']) return $shared;
            }
        }
        return $shared;
    }

    /**
     * A captured WordPress entry-content boundary is stronger evidence than
     * cross-post similarity: everything outside it belongs to the template.
     * WordPress post primitives belong to the shared single lifecycle. Responsive
     * document copies keep their visibility wrappers around article bodies only.
     */
    public function extractBlockThemeChrome(array $pages, array $declarations, array $records): array
    {
        $this->collectBylineDates($pages);
        $templates = array();
        $shells = array();
        $capturedComments = null;
        $microformats = array();
        $frozenFrames = self::needsFrozenArticleFrames($pages);
        $entryPages = EntryContentTemplates::entryPages($pages);
        foreach ($pages as $page) {
            if ('post' !== ($page['post_type'] ?? null)) continue;
            $source = $page['canonical_block_markup'];
            foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($source))->ranges() as $range) {
                $slice = substr($source, $range['offset'], $range['length']);
                if (str_starts_with($slice, '<!-- wp:comments') && str_contains($slice, '<!-- wp:comment-template')) {
                    $capturedComments = $slice;
                    break 2;
                }
            }
        }
        // Prefer a unified document with both navigation directions as the
        // chrome owner, not an endpoint whose absent neighbor rendered empty.
        $ordered = $pages;
        uasort($ordered, static fn(array $a, array $b): int => (substr_count($a['canonical_block_markup'], 'wp-block-post-content') <=> substr_count($b['canonical_block_markup'], 'wp-block-post-content')) ?: (substr_count($b['canonical_block_markup'], '<!-- wp:post-navigation-link ') <=> substr_count($a['canonical_block_markup'], '<!-- wp:post-navigation-link ')));
        foreach ($ordered as $index => $post) {
            if ('post' !== ($post['post_type'] ?? null) && !isset($entryPages[$index])) continue;
            $markup = $post['canonical_block_markup'];
            $markupIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
            $contents = array();
            foreach ($markupIndex->ranges() as $range) {
                $slice = substr($markup, $range['offset'], $range['length']);
                $attrs = PostBlocks::sourceAttributes($slice);
                if (in_array('wp-block-post-content', preg_split('/\s+/', (string) ($attrs['className'] ?? '')) ?: array(), true)) $contents[] = $range;
            }
            if (array() === $contents) {
                // A microformat article can carry a whole document around its
                // entry-content. Keep that frame on the single route, not in
                // post-content where an archive query would repeat it. Without
                // such an archive, leave the frame for article factoring: its
                // peers can still prove which parts are related cards or dates.
                if (!$frozenFrames) continue;
                $content = ListingQueryLoops::articleBody($markupIndex);
                if (null === $content || $this->factoringStrandsBindings($post, array($content), $declarations, $records)) continue;
                $slice = substr($markup, $content['offset'], $content['length']);
                $slug = TemplateSlugs::forPage($post);
                $templates[$slug] = substr_replace($markup, '<!-- wp:post-content /-->', $content['offset'], $content['length']);
                $microformats[$slug] = true;
                $pages[$index]['route_template'] = $slug;
                $pages[$index]['metadata']['post_meta']['_wp_page_template'] = $slug;
                $pages[$index]['canonical_block_markup'] = $slice;
                $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($slice);
                preg_match_all('/<!-- wp:template-part (\{.*?\}) \/-->/', $templates[$slug], $matches);
                $shells[$slug] = array_map(static fn(string $json): string => (string) (json_decode($json, true)['slug'] ?? ''), $matches[1]);
                continue;
            }
            if (count($contents) > 1) {
                // A shared template renders post-content once. Retain each
                // captured document's visibility owner, but only its article
                // children, so desktop/mobile never duplicate the site shell.
                if (!isset($templates['single'])) continue;
                $bodies = array();
                $articles = array();
                $retained = array();
                foreach ($contents as $content) {
                    $children = $markupIndex->children($content);
                    if (array() === $children) continue;
                    $start = $children[0]['offset'];
                    $last = $children[count($children) - 1];
                    $length = $last['offset'] + $last['length'] - $start;
                    $owner = null;
                    foreach ($markupIndex->ranges() as $candidate) {
                        if ($candidate['offset'] >= $content['offset'] || $candidate['offset'] + $candidate['length'] <= $content['offset']) continue;
                        $slice = substr($markup, $candidate['offset'], $candidate['length']);
                        // The generated-block namespace is consumer-owned.
                        if (1 === preg_match('~^<!-- wp:[a-z0-9-]+/layout-shell ~', $slice) && array_key_exists(CaptureEvidence::DOCUMENT_SCOPE, PostBlocks::sourceAttributes($slice)['wrappers'][0]['attributes'] ?? array())) {
                            $owner = $candidate;
                            break;
                        }
                    }
                    if (null === $owner) continue;
                    $siblings = $markupIndex->children($owner);
                    if (array() === $siblings) continue;
                    $first = $siblings[0]['offset'];
                    $lastSibling = $siblings[count($siblings) - 1];
                    $end = $lastSibling['offset'] + $lastSibling['length'];
                    $articles[] = substr($markup, $start, $length);
                    $bodies[] = substr($markup, $owner['offset'], $first - $owner['offset']) . $articles[count($articles) - 1] . substr($markup, $end, $owner['offset'] + $owner['length'] - $end);
                    $retained[] = array('offset' => $start, 'length' => $length);
                }
                if (count($bodies) !== count($contents) || $this->factoringStrandsBindings($post, $retained, $declarations, $records)) continue;
                $pages[$index]['route_template'] = 'single';
                // Compare the same non-semantic per-document capture identity
                // as shell extraction, but retain the desktop payload verbatim
                // so its authored blocks and generated geometry keep their CSS.
                $identities = array_map(ChromeIdentity::document(...), $articles);
                $pages[$index]['canonical_block_markup'] = 1 === count(array_unique($identities)) ? $articles[0] : implode("\n", $bodies);
                $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($pages[$index]['canonical_block_markup']);
                continue;
            }
            $content = $contents[0];
            $children = $markupIndex->children($content);
            if (array() === $children) continue;
            $start = $children[0]['offset'];
            $last = $children[count($children) - 1];
            $length = $last['offset'] + $last['length'] - $start;
            $retained = array(array('offset' => $start, 'length' => $length));
            if ($this->factoringStrandsBindings($post, $retained, $declarations, $records)) continue;
            $attrs = PostBlocks::sourceAttributes(substr($markup, $content['offset'], $content['length']));
            $classes = preg_split('/\s+/', trim((string) ($attrs['className'] ?? ''))) ?: array();
            $attrs['className'] = implode(' ', array_diff($classes, array('wp-block-post-content')));
            if (array_intersect($classes, array('has-global-padding', 'is-layout-constrained'))) $attrs['layout'] = array('type' => 'constrained');
            unset($attrs['tagName']);
            $template = substr_replace($markup, '<!-- wp:post-content ' . BlockAttributes::encode($attrs) . ' /-->', $content['offset'], $content['length']);
            // Reuse the normal title/date conversion, but never infer article
            // body from arbitrary chrome siblings once WordPress named it.
            $replacements = array();
            $templateIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($template);
            foreach ($templateIndex->ranges() as $range) {
                $slice = substr($template, $range['offset'], $range['length']);
                if (array() !== $templateIndex->children($range)) continue;
                $kind = $this->classifyBlock($slice, $post, (string) ($post['route']['path'] ?? ''), $markupIndex);
                if (preg_match('/<time\b[^>]*datetime=/i', $slice)) $kind = 'date';
                if ('title' === $kind || 'date' === $kind) $replacements[] = $range + array('markup' => 'title' === $kind ? PostBlocks::title($slice) : $this->bylineDate($slice, $post));
            }
            usort($replacements, static fn(array $a, array $b): int => $b['offset'] <=> $a['offset']);
            foreach ($replacements as $replacement) $template = substr_replace($template, $replacement['markup'], $replacement['offset'], $replacement['length']);
            $slug = 'single';
            $pages[$index]['route_template'] = $slug;
            $pages[$index]['canonical_block_markup'] = substr($markup, $start, $length);
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($pages[$index]['canonical_block_markup']);
            // The first complete block-theme document supplies the shared
            // lifecycle, rather than freezing each post's captured date,
            // navigation availability and responsive header variant in a
            // route-specific template.
            if (isset($templates[$slug])) continue;
            $templates[$slug] = $template;
            preg_match_all('/<!-- wp:template-part (\{.*?\}) \/-->/', $template, $matches);
            $shells[$slug] = array_map(static fn(string $json): string => (string) (json_decode($json, true)['slug'] ?? ''), $matches[1]);
        }
        if (null !== $capturedComments && isset($templates['single'])) {
            $template = $templates['single'];
            $replacements = array();
            foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($template))->ranges() as $range) {
                $slice = substr($template, $range['offset'], $range['length']);
                if (preg_match('/^<!-- wp:comments(?:\s|-->)/', $slice)) $replacements[] = $range;
            }
            if (array() === $replacements) $template .= $capturedComments;
            else foreach (array_reverse($replacements) as $range) $template = substr_replace($template, $capturedComments, $range['offset'], $range['length']);
            $templates['single'] = $template;
        }
        return array('pages' => $pages, 'templates' => $templates, 'shells' => $shells, 'microformats' => $microformats);
    }

    /**
     * Whether microformat posts keep their own captured frame: an archive
     * prints whole articles, or a lone one has no peer article to compare with.
     *
     * @param array<int,array<string,mixed>> $pages
     */
    private static function needsFrozenArticleFrames(array $pages): bool
    {
        $articles = 0;
        foreach ($pages as $page) {
            if (array() === ListingQueryLoops::articleBodies(new BlockMarkupIndex((string) ($page['canonical_block_markup'] ?? '')))) continue;
            if ('post' !== ($page['post_type'] ?? null)) return true;
            ++$articles;
        }
        return $articles < 2;
    }

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $runtimeDeclarations
     * @param array<int,array<string,mixed>> $runtimeEntityRecords
     * @param array<string,string> $sourceHtml Captured HTML by source path.
     * @return array{pages:array<int,array<string,mixed>>,single:?string}
     */
    public function extractArticleChrome(array $pages, array $parts, array $runtimeDeclarations = array(), array $runtimeEntityRecords = array(), ?array $templates = null, array $taxonomyEntities = array(), array $intrinsicImages = array(), array $sourceHtml = array()): array
    {
        $this->allPosts = array_values(array_filter($pages, static fn(array $page): bool => 'post' === ($page['post_type'] ?? null) && empty($page['synthetic'])));
        $this->projectedFields = array();
        $this->projectedFeaturedImages = array();
        $this->orderRetained = array();
        $this->taxonomyEntities = $taxonomyEntities;
        $this->authorBylines = array();
        $this->labelRows = new PostLabelRows($taxonomyEntities, $this->allPosts, $sourceHtml);
        $this->collectBylineDates($pages);
        $this->relatedTermScopes = array();
        $this->uniformTemplate = null === $templates;
        $this->framedContent = false;
        $this->ruleMatchBlind = false;
        $this->articleType = 'post';
        if (null === $templates) {
            $result = $this->factorArticleChrome($pages, $parts, $runtimeDeclarations, $runtimeEntityRecords);
            foreach ($this->orderRetained as $finding) ($this->recordFinding)($finding);
            return $result;
        }
        $bySlug = array_column($templates, null, 'slug');
        // A page is an article like a post when a byline names its author, or
        // when an article element titles its body.
        $bylined = array();
        foreach ($this->taxonomyEntities as $entity) {
            if ('author' === ($entity['kind'] ?? null)) $bylined += array_fill_keys($entity['membership_source_paths'] ?? array(), true);
        }
        // A document renders through its route template, else through the
        // per-slug override ThemeTemplates::build gave it, else the generic
        // hierarchy template.
        $implicit = array();
        $effective = static function (array $page) use ($bySlug, &$implicit): string {
            if (isset($page['route_template'])) return $page['route_template'];
            if (empty($page['entrypoint']) && isset($page['slug']) && isset($bySlug[$override = TemplateSlugs::forPage($page)])) {
                $implicit[$override] = true;
                return $override;
            }
            return 'post' === $page['post_type'] ? 'single' : 'page';
        };
        $bound = array();
        $users = array();
        foreach ($pages as $index => $page) {
            if (in_array($page['post_type'] ?? null, array('post', 'page'), true)) {
                $used = $effective($page);
                $users[$used] = ($users[$used] ?? 0) + 1;
            }
            if (!('post' === ($page['post_type'] ?? null) || ('page' === ($page['post_type'] ?? null) && (isset($bylined[$page['source_path'] ?? '']) || self::isTitledArticle($page)))) || !empty($page['synthetic']) || !empty($page['entrypoint'])) continue;
            $slug = $effective($page);
            if (!isset($bySlug[$slug]) || isset($bySlug[$slug]['source_path']) || str_contains($bySlug[$slug]['canonical_block_markup'], '<!-- wp:post-title')) continue;
            $bound[$slug][$index] = $page;
        }
        // Per article type, the largest factored design owns the hierarchy
        // slot, so a post or page authored in WordPress renders like it.
        $canonical = array();
        $canonicalSize = array();
        // Device layouts may differ before the article is reached. Establish
        // body boundaries with peers across those template layouts.
        $deviceEvidence = array();
        $deviceRoots = array();
        foreach ($bound as $group) foreach ($group as $i => $post) {
            $markup = $post['canonical_block_markup'];
            if ('post' !== $post['post_type'] || (!str_contains($markup, CaptureEvidence::DEVICE_DOCUMENT) && !str_contains($markup, CaptureEvidence::DOCUMENT_SCOPE))) continue;
            $roots = PostDeviceDocuments::roots(new BlockMarkupIndex($markup));
            if (array() === $roots) continue;
            $deviceEvidence[$i] = $post;
            $deviceRoots[$i] = $roots;
        }
        $normalized = $this->normalizeSelfExcludingChrome($bound, $runtimeDeclarations, $runtimeEntityRecords);
        $pages = array_replace($pages, $normalized);
        foreach ($deviceEvidence as $i => $post) {
            if (!isset($normalized[$i])) continue;
            $deviceEvidence[$i] = $normalized[$i];
            $deviceRoots[$i] = PostDeviceDocuments::roots(new BlockMarkupIndex($normalized[$i]['canonical_block_markup']));
        }
        $deviceShared = count($deviceEvidence) > 1 ? $this->sharedIdentities($deviceEvidence) : array();
        $deviceCommon = self::commonChromeValues($deviceEvidence);
        $authoredArticles = array();
        $deviceFallbacks = array();
        foreach ($bound as $slug => &$posts) {
            $owners = 0;
            $authored = null;
            foreach (array_intersect_key($posts, $deviceEvidence) as $i => $post) {
                $base = $bySlug[$slug];
                if (count($deviceEvidence) < 2 || 1 !== substr_count($base['canonical_block_markup'], '<!-- wp:post-content')) {
                    $deviceFallbacks[$i] = self::deviceFallback($post, 'missing_device_template_evidence', 'No peer capture or usable template slot was available.');
                    continue;
                }
                [$prefix, $slot, $suffix] = self::deviceTemplateFrame($base);
                $device = $this->factorDeviceDocuments($post, $deviceRoots[$i], $deviceShared, $deviceCommon, $slot);
                if (null === $device) {
                    $deviceFallbacks[$i] = self::deviceFallback($post, 'unproven_device_body', 'The article boundaries could not be established in every device document.');
                    continue;
                }
                unset($posts[$i]);
                ++$owners;
                $templateSource = null;
                if (null === $device['body']) {
                    $deviceFallbacks[$i] = self::deviceFallback($post, 'distinct_device_bodies', 'The device documents have distinct article bodies.');
                } else {
                    $templateSource = $this->installRouteArticle($pages, $i, $device['body'], $prefix . $device['template'] . $suffix, $device['edits'], strlen($prefix), $base, $bySlug, $parts, $runtimeDeclarations, $runtimeEntityRecords);
                    if (false === $templateSource) $deviceFallbacks[$i] = self::deviceFallback($post, 'device_binding_reprojection_failed', 'Factoring could not preserve the runtime bindings.');
                    elseif (null !== $device['featured']) $pages[$i]['metadata']['featured_image'] = $device['featured'];
                }
                $authored = self::preferAuthoredRepresentative($authored, $device, $i, $post['source_path'], strlen($prefix), $templateSource ?: null);
            }
            if (null !== $authored && $owners > ($authoredArticles['post']['owners'] ?? 0)) {
                $authoredArticles['post'] = $authored + array('base' => $slug, 'owners' => $owners);
            }
        }
        unset($posts);
        $factoredArticles = array();
        foreach ($bound as $slug => $posts) {
            if (array() === $posts) continue;
            // One template's articles share a post type: posts, or pages.
            if (1 !== count(array_unique(array_column($posts, 'post_type')))) continue;
            $this->articleType = (string) reset($posts)['post_type'];
            $baseTemplate = $bySlug[$slug];
            $this->framedContent = str_contains($baseTemplate['canonical_block_markup'], WordPressSitePlan::FRAME_CONTENT_CLASS);
            // A post captured without box-tree rule matches keeps the authored
            // selectors its peers compiled to classes, so the same chrome
            // differs only by those classes. Compare it without them.
            $this->ruleMatchBlind = 1 < count(array_unique(array_map(static fn(array $post): bool => str_contains($post['canonical_block_markup'], BoxTree::RULE_MATCH_CLASS_PREFIX), $posts)));
            // Peers establish article boundaries even when optional chrome
            // later divides this template's posts into singleton layouts.
            if (count($posts) < 2) continue;
            $shared = $this->sharedIdentities($posts);
            $this->relatedSectionProjections = array();
            $this->peerSections = array();
            $this->relatedTermScopes = array();
            $groups = array();
            $finalFindings = $this->orderRetained;
            $hasUntitled = array() !== array_filter($posts, fn(array $post): bool => $this->hasDeclaredEmptyTitle($post));
            $labelBoxes = $this->labelRows->sharedBoxes($posts);
            $labelled = $unlabelled = array();
            foreach ($posts as $index => $post) {
                $transformed = $this->transformDocument($post['canonical_block_markup'], $post, $post['route']['path'] ?? '', $shared, null, $posts);
                // A tag row renders nothing for a post without tags, so its
                // absence there is not a different layout.
                if (array() !== $labelBoxes) {
                    $present = array_filter($labelBoxes, static fn(string $box): bool => str_contains($transformed['template'], $box));
                    if ($present === $labelBoxes) $labelled[$index] = true;
                    elseif (!$this->labelRows->rendersNothing($post, array_diff($labelBoxes, $present))) $unlabelled[$index] = true;
                    if (!isset($unlabelled[$index])) $transformed['template'] = str_replace($labelBoxes, '', $transformed['template']);
                }
                // Editor labels describe the source article, not its layout.
                $identityMarkup = preg_replace_callback('/<!-- wp:([a-z0-9\/-]+) (\{.*?\})(\s*\/?)-->/s', static function (array $match): string {
                    $attrs = json_decode($match[2], true);
                    if (!is_array($attrs)) return $match[0];
                    unset($attrs['metadata']);
                    return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . ($match[3] ?? '') . '-->';
                }, $transformed['template']) ?? $transformed['template'];
                // Share actions may embed the current post URL; that is slot
                // data, not a different article structure.
                $identityMarkup = preg_replace_callback('/<!-- wp:social-link (\{.*?\}) \/-->/s', static function (array $match): string {
                    $attrs = json_decode($match[1], true);
                    if (!is_array($attrs)) return $match[0];
                    unset($attrs['url']);
                    return '<!-- wp:social-link ' . BlockAttributes::encode($attrs) . ' /-->';
                }, $identityMarkup) ?? $identityMarkup;
                // URL values are per-post data, not layout. Normalize both
                // rendered attributes and their serialized block counterparts;
                // keep element names, classes and tree shape significant.
                $identityMarkup = preg_replace('/(\s(?:' . self::URL_ATTRIBUTES . ')\s*=\s*)(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '$1""', $identityMarkup) ?? $identityMarkup;
                $identityMarkup = preg_replace('/("(?:url|' . self::URL_ATTRIBUTES . ')"\s*:\s*)"(?:\\\\.|[^"\\\\])*"/i', '$1""', $identityMarkup) ?? $identityMarkup;
                // An absent title on an explicitly untitled post is not a
                // different layout. The titled peer supplies the title slot.
                if ($hasUntitled) $identityMarkup = preg_replace('/<!-- wp:post-title(?:\s+\{.*?\})?\s*\/-->/', '', $identityMarkup) ?? $identityMarkup;
                $identity = ChromeIdentity::markup($this->ruleMatchNeutral($identityMarkup));
                $groups[$identity][$index] = $post;
            }
            // A post that would show a row, or its box, that its source does
            // not print keeps a layout of its own.
            foreach ($groups as $identity => $group) {
                $apart = array_intersect_key($group, $unlabelled);
                if (array() === $apart || array() === array_intersect_key($group, $labelled)) continue;
                $groups[$identity] = array_diff_key($group, $apart);
                $groups[$identity . '<!-- wp:post-terms /-->'] = $apart;
            }
            // Grouping is speculative; only the final factoring pass owns findings.
            $this->orderRetained = $finalFindings;
            $collected = array();
            // Each pair of singleton layouts is compared from both sides.
            $withoutSections = array();
            foreach ($groups as $identity => $group) {
                // Peer evidence is only valid for a missing whole section, not
                // for a replacement menu, widget or header. A singleton keeps
                // its own template, but one layout must equal the other with
                // complete blocks removed and every remaining byte unchanged.
                // Either layout may be richer: a singleton can supply the
                // optional-section evidence for the smaller peer group.
                // Otherwise it only joins a merged section design.
                $mergeOnly = false;
                if (1 === count($group)) {
                    $mergeOnly = true;
                    foreach ($groups as $peerIdentity => $peerGroup) {
                        if ($peerIdentity !== $identity && (($withoutSections[$identity][$peerIdentity] ??= self::identityWithoutSections($identity, $peerIdentity)) || ($withoutSections[$peerIdentity][$identity] ??= self::identityWithoutSections($peerIdentity, $identity)))) {
                            $mergeOnly = false;
                            break;
                        }
                    }
                }
                $factored = $this->factorArticleChrome($group, $parts, $runtimeDeclarations, $runtimeEntityRecords, $posts);
                $layouts = array(array('members' => $group, 'factored' => $factored, 'scope' => '', 'identity' => $identity, 'merge_only' => $mergeOnly));
                if (isset($factored['split'])) {
                    // One layout whose posts render different related term
                    // scopes needs one template per scope. The whole layout
                    // group stays the evidence for its shared chrome.
                    $layouts = array();
                    foreach ($factored['split'] as $scope => $members) {
                        $members = array_intersect_key($group, array_flip($members));
                        $layouts[] = array('members' => $members, 'factored' => $this->factorArticleChrome($members, $parts, $runtimeDeclarations, $runtimeEntityRecords, $posts, $group), 'scope' => (string) $scope, 'identity' => $identity, 'merge_only' => false);
                    }
                }
                foreach ($layouts as $layout) {
                    if (null !== $layout['factored']['single'] && !isset($layout['factored']['split'])) $collected[] = $layout;
                }
            }
            // Layouts whose every post renders the shared tag row, or nothing for it.
            foreach ($collected as &$layout) $layout['label_boxes'] = array() === array_intersect_key($layout['members'], $unlabelled) ? $labelBoxes : array();
            unset($layout);
            foreach (self::mergeSectionDesigns($collected, $intrinsicImages) as $layout) {
                $identity = $layout['identity'];
                $factored = $layout['factored'];
                // A partial group cannot change the template used by the other
                // layouts (or by posts whose complete article must be retained).
                // Documents outside the factored layouts keep the template.
                $target = '' === $layout['scope'] && count($layout['members']) === ($users[$slug] ?? 0) ? $slug : ('post' === $this->articleType ? 'single-post-article-' : 'page-article-') . substr(hash('sha256', $slug . "\0" . $identity . ('' === $layout['scope'] ? '' : "\0" . $layout['scope'])), 0, 12);
                $template = $baseTemplate;
                $template['slug'] = $target;
                $template['target_path'] = 'templates/' . $target . '.html';
                $template['reconciliation_identity'] = WordPressSitePlan::identity('template', 'wordpress-site-plan/' . $template['target_path'], $template['target_path']);
                // The slot keeps its own attributes: a frame template's
                // slot is marked so it adds no box inside that frame.
                $template['canonical_block_markup'] = preg_replace_callback('/<!-- wp:post-content(?:\s+\{.*?\})?\s*\/-->/', static fn(array $match): string => str_replace('<!-- wp:post-content /-->', $match[0], $factored['single']), $template['canonical_block_markup'], 1);
                $template['content_hash'] = WordPressSitePlan::contentHash($template['canonical_block_markup']);
                $bySlug[$target] = $template;
                // The largest factored post design owns the hierarchy slot.
                // Stable traversal breaks ties without depending on post IDs.
                if (count($layout['members']) > ($canonicalSize[$this->articleType] ?? 0)) {
                    $canonical[$this->articleType] = $target;
                    $canonicalSize[$this->articleType] = count($layout['members']);
                }
                foreach ($factored['pages'] as $index => $page) {
                    $pages[$index] = $page;
                    $factoredArticles[$index] = true;
                    if ($target === $slug) continue;
                    $pages[$index]['route_template'] = $target;
                    $pages[$index]['metadata']['post_meta']['_wp_page_template'] = $target;
                }
                if ($target === $slug) continue;
                foreach ($parts as &$part) $part = TemplateSlugs::withDerivedTemplate($part, $slug, $target);
                unset($part);
            }
        }
        // A single-document entry that no shared layout absorbed still has a
        // proven article: cut it in place, as each device copy is, so its
        // own template owns the title, date and chrome around the body slot.
        $singleEvidence = array();
        foreach ($bound as $posts) foreach ($posts as $i => $post) {
            if (!isset($deviceEvidence[$i]) && !isset($factoredArticles[$i])) $singleEvidence[$i] = $post;
        }
        $singleShared = count($singleEvidence) > 1 ? $this->sharedIdentities($singleEvidence) : array();
        $singleCommon = self::commonChromeValues($singleEvidence);
        $postNumbers = self::postNumbers($singleEvidence);
        foreach ($bound as $slug => $posts) {
            $owners = 0;
            $authored = null;
            foreach (array_intersect_key($posts, $singleEvidence) as $i => $post) {
                $base = $bySlug[$slug];
                [$prefix, $slot, $suffix] = self::deviceTemplateFrame($base);
                $cut = count($singleEvidence) < 2 ? 'missing_peer_evidence' : (1 !== substr_count($base['canonical_block_markup'], '<!-- wp:post-content') || str_contains($post['canonical_block_markup'], '<!-- wp:post-content') ? 'missing_template_slot' : $this->cutArticle($post['canonical_block_markup'], $post, $singleShared, $singleCommon, $slot,
                    // A runtime binding anchors on exact bytes; leave its post's template as captured.
                    array() === self::postBoundBlockRanges($runtimeDeclarations, $runtimeEntityRecords, $post) ? $postNumbers[$i] ?? array() : null));
                if (is_string($cut)) {
                    ($this->recordFinding)(self::retainedFinding('wordpress_site_plan_post_chrome_retained', $post, $cut, self::ARTICLE_DECLINES[$cut]));
                    continue;
                }
                $templateSource = $this->installRouteArticle($pages, $i, $cut['body'], $prefix . $cut['template'] . $suffix, $cut['edits'], strlen($prefix), $base, $bySlug, $parts, $runtimeDeclarations, $runtimeEntityRecords);
                if (false === $templateSource) {
                    ($this->recordFinding)(self::retainedFinding('wordpress_site_plan_post_chrome_retained', $post, 'binding_reprojection_failed', self::ARTICLE_DECLINES['binding_reprojection_failed']));
                    continue;
                }
                if (null !== $cut['featured']) $pages[$i]['metadata']['featured_image'] = $cut['featured'];
                // The route template now owns the outside variation that kept
                // the article whole.
                unset($this->orderRetained[$post['source_path']]);
                $authored = self::preferAuthoredRepresentative($authored, $cut, $i, $post['source_path'], strlen($prefix), $templateSource);
                ++$owners;
            }
            $type = (string) reset($posts)['post_type'];
            if (null !== $authored && $owners > ($authoredArticles[$type]['owners'] ?? 0)) {
                $authoredArticles[$type] = $authored + array('base' => $slug, 'owners' => $owners);
            }
        }
        foreach ($authoredArticles as $type => $authoredArticle) {
            if ($authoredArticle['owners'] < ($canonicalSize[$type] ?? 0)) continue;
            $hierarchy = 'post' === $type ? 'single' : 'page';
            $base = $bySlug[$authoredArticle['base']];
            [$prefix, , $suffix] = self::deviceTemplateFrame($base);
            $authored = $prefix . $authoredArticle['markup'] . $suffix;
            // The representative's own template already is the authored design
            // when nothing in it names that post: move it, bindings included,
            // to the hierarchy slot instead of keeping a second copy.
            $hierarchySource = 'wordpress-site-plan/templates/' . $hierarchy . '.html';
            $own = $pages[$authoredArticle['representative']]['route_template'] ?? '';
            $ownSource = ($bySlug[$own]['canonical_block_markup'] ?? null) === $authored ? $bySlug[$own]['source_path'] ?? null : null;
            $projection = null === $ownSource ? null : BindingAnchors::reproject($runtimeDeclarations, $runtimeEntityRecords, array($ownSource => $authored), array($hierarchySource => $authored), static fn(string $path, int $offset, int $length): array => array($hierarchySource, $offset), resetProjectedAnchor: true);
            if (null !== $projection) {
                $canonical[$type] = $own;
            } else {
                $canonical[$type] = $this->deviceTemplate($base, $authored, $bySlug, $parts, type: $type);
                $projection = self::bindAuthoredForms($runtimeDeclarations, $runtimeEntityRecords, $authoredArticle, $authored, $hierarchySource);
            }
            if (null !== $projection) {
                $bySlug[$canonical[$type]]['source_path'] = $hierarchySource;
                $runtimeDeclarations = $projection['declarations'];
                $runtimeEntityRecords = $projection['records'];
            }
            // The hierarchy template uses this capture's chrome even when no
            // imported post is routed to it.
            $pages[$authoredArticle['representative']]['authored_stylesheet_template'] = $hierarchy;
        }
        foreach ($canonical as $type => $design) {
            $hierarchy = 'post' === $type ? 'single' : 'page';
            $remap = array($design => $hierarchy);
            if ($hierarchy !== $design) {
                // Unfactored articles still need their original frame; do not
                // put the canonical chrome around their retained full article.
                $fallback = ('post' === $type ? 'single-post-article-' : 'page-article-') . substr(hash('sha256', $bySlug[$hierarchy]['canonical_block_markup']), 0, 12);
                $remap[$hierarchy] = $fallback;
                $original = $bySlug[$hierarchy];
                $bySlug[$hierarchy] = $bySlug[$design];
                unset($bySlug[$design]);
                if (array_filter($pages, static fn(array $page): bool => $type === ($page['post_type'] ?? null) && $hierarchy === $effective($page))) $bySlug[$fallback] = $original;
                foreach (array($hierarchy, $fallback) as $target) {
                    if (!isset($bySlug[$target])) continue;
                    $bySlug[$target]['slug'] = $target;
                    $bySlug[$target]['target_path'] = 'templates/' . $target . '.html';
                    $bySlug[$target]['reconciliation_identity'] = WordPressSitePlan::identity('template', 'wordpress-site-plan/' . $bySlug[$target]['target_path'], $bySlug[$target]['target_path']);
                }
                foreach ($parts as &$part) {
                    $before = $part;
                    if (isset($bySlug[$fallback])) $part = TemplateSlugs::withDerivedTemplate($part, $hierarchy, $fallback);
                    foreach (array('template_slugs', 'excluded_template_slugs') as $field) {
                        if (isset($part['placement'][$field])) $part['placement'][$field] = array_values(array_unique(array_map(static fn(string $value): string => $remap[$value] ?? $value, $part['placement'][$field])));
                    }
                    if (in_array($part['placement']['kind'] ?? '', array('entry_shell', 'shared_shell'), true)) {
                        $field = str_contains($bySlug[$hierarchy]['canonical_block_markup'], '"slug":"' . $part['slug'] . '"') ? 'template_slugs' : 'excluded_template_slugs';
                        $other = 'template_slugs' === $field ? 'excluded_template_slugs' : 'template_slugs';
                        if (!in_array($hierarchy, $part['placement'][$field] ?? array(), true)) $part['placement'][$field][] = $hierarchy;
                        $part['placement'][$other] = array_values(array_diff($part['placement'][$other] ?? array(), array($hierarchy)));
                        // Other overrides were cut from the generic template
                        // before this design took its slot.
                        $part = TemplateSlugs::withInheritedBindings($part, $before, array_values(array_diff(array_map(strval(...), array_keys($bySlug)), array($hierarchy, $fallback))));
                    }
                    $wrappers = $part['placement']['template_wrappers'] ?? array();
                    if ($wrappers) {
                        $part['placement']['template_wrappers'] = array();
                        foreach ($wrappers as $key => $value) $part['placement']['template_wrappers'][$remap[$key] ?? $key] = $value;
                    }
                }
                unset($part);
            }
            foreach ($pages as &$page) {
                if ($type !== ($page['post_type'] ?? null)) continue;
                // A document on its per-slug override keeps that override.
                $current = $effective($page);
                if (isset($implicit[$current]) && !isset($page['route_template'])) continue;
                $target = $remap[$current] ?? $current;
                $page['route_template'] = $target;
                if ($hierarchy === $target) unset($page['metadata']['post_meta']['_wp_page_template']);
                else $page['metadata']['post_meta']['_wp_page_template'] = $target;
            }
            unset($page);
        }
        // An article routed out of its override, its own or one it shares with
        // other articles, can leave that override to no document; the derived
        // template already took its shell placement, so retire the override
        // instead of binding it unrouted. Hierarchy templates stay: WordPress
        // renders new entries through them.
        $live = array_fill_keys(array_map(TemplateSlugs::forPage(...), array_filter($pages, static fn(array $page): bool => isset($page['route_template']) || !empty($page['entrypoint']) || isset($page['slug']))), true);
        foreach (preg_grep('/^(?:page|single-post)-/', array_keys(array_diff_key($users, $live))) as $retired) {
            unset($bySlug[$retired]);
            foreach ($parts as &$part) {
                foreach (array('template_slugs', 'excluded_template_slugs') as $field) {
                    if (isset($part['placement'][$field])) $part['placement'][$field] = array_values(array_diff($part['placement'][$field], array($retired)));
                }
                unset($part['placement']['template_wrappers'][$retired]);
            }
            unset($part);
        }
        foreach ($pages as $index => $page) {
            $source = $page['source_path'] ?? '';
            if (!isset($page['metadata']['featured_image']) && isset($this->projectedFeaturedImages[$source])) $pages[$index]['metadata']['featured_image'] = $this->projectedFeaturedImages[$source];
            if (isset($this->projectedFields[$source])) $pages[$index]['metadata']['post_meta'] = ($page['metadata']['post_meta'] ?? array()) + $this->projectedFields[$source];
        }
        foreach ($deviceFallbacks as $index => $finding) {
            // A decline in the device pass is not a fallback if the general
            // article pass was still able to extract the chrome.
            if ($pages[$index]['canonical_block_markup'] === $deviceEvidence[$index]['canonical_block_markup']) ($this->recordFinding)($finding);
        }
        foreach ($this->orderRetained as $finding) ($this->recordFinding)($finding);
        return array('pages' => $pages, 'parts' => $parts, 'templates' => array_values($bySlug), 'runtime_declarations' => $runtimeDeclarations, 'runtime_entity_records' => $runtimeEntityRecords);
    }

    /** Normalize only outside a proven body, before shared identities and template grouping. */
    private function normalizeSelfExcludingChrome(array &$bound, array &$declarations, array &$records): array
    {
        $peers = array();
        foreach ($bound as $posts) $peers += array_filter($posts, static fn(array $post): bool => 'post' === $post['post_type']);
        if (count($peers) < 2) return array();
        $postIdentities = array();
        foreach ($this->allPosts as $post) {
            $postIdentities[$post['route']['path']] = $post['reconciliation_identity'];
        }
        $edits = SelfExcludingChrome::edits($peers, fn(BlockMarkupIndex $index, array $post): ?array => $this->articleBodyRange($index, $post, $post['route']['path'], array()), $this->chromeIdentity, $postIdentities);
        if (array() === $edits) return array();
        $normalized = array();
        foreach ($edits as $index => $replacements) {
            $post = $peers[$index];
            $source = $post['source_path'];
            $before = $markup = $post['canonical_block_markup'];
            foreach (array_reverse($replacements) as $edit) $markup = substr_replace($markup, $edit['markup'], $edit['offset'], $edit['length']);
            // Refuse only the route whose runtime-owned markup cannot move.
            $projection = BindingAnchors::reproject($declarations, $records, array($source => $before), array($source => $markup), static fn(string $path, int $offset, int $length): ?array => self::deviceBindingLanding($replacements, $path, $path, $offset, $length, 0), resetProjectedAnchor: true);
            if (null === $projection) continue;
            $declarations = $projection['declarations'];
            $records = $projection['records'];
            $post['canonical_block_markup'] = $markup;
            $post['content_hash'] = WordPressSitePlan::contentHash($markup);
            $post['_projected_source_block_markup'] = $markup;
            $normalized[$index] = $post;
        }
        foreach ($bound as &$posts) $posts = array_replace($posts, array_intersect_key($normalized, $posts));
        unset($posts);
        return $normalized;
    }

    /**
     * Merge factored layouts of one URL section into one design. Posts in a
     * section share the source's design even when optional chrome around the
     * article (a hero variant, a sidebar column, a trailing banner) makes their
     * layouts differ. The merged template keeps the chrome every layout shares
     * before and after the content slot, cut at block boundaries; each post
     * keeps its own differing middle around its body. Sections whose merged
     * templates are identical share one layout.
     *
     * @param list<array{members:array,factored:array,scope:string,identity:string,merge_only:bool}> $layouts
     * @param array<string,array{width:int,height:int}> $intrinsicImages Asset token => file size.
     * @return list<array{members:array,factored:array,scope:string,identity:string,merge_only:bool}>
     */
    private static function mergeSectionDesigns(array $layouts, array $intrinsicImages): array
    {
        $sections = array();
        $result = array();
        foreach ($layouts as $layout) {
            // Related term scopes are deliberate template splits.
            if ('' !== $layout['scope']) {
                $result[] = $layout;
                continue;
            }
            $parents = array();
            foreach ($layout['members'] as $member) {
                $parent = ArtifactPath::directory('/' . trim((string) ($member['route']['path'] ?? ''), '/'));
                $parents[$parent] = ($parents[$parent] ?? 0) + 1;
            }
            arsort($parents);
            $sections[(string) array_key_first($parents)][] = $layout;
        }
        $merged = array();
        foreach ($sections as $section) {
            $section = self::withIntrinsicLeads($section, $intrinsicImages);
            usort($section, static fn(array $a, array $b): int => count($b['members']) <=> count($a['members']));
            // One layout merges too when its members' own templates differ
            // (a per-post hero image), so each post keeps its own values.
            $varies = static fn(array $layout): bool => count(array_unique(array_map(self::markerNeutral(...), $layout['factored']['post_templates'] ?? array()))) > 1;
            // A few members that render the same layout differently would move
            // post fields into every member's content. Split those layouts.
            $agreed = array();
            foreach ($section as $layout) array_push($agreed, ...($varies($layout) ? self::splitDissenters($layout) : array($layout)));
            $section = $agreed;
            usort($section, static fn(array $a, array $b): int => count($b['members']) <=> count($a['members']));
            $design = count($section) > 1 || $varies($section[0]) ? self::mergeDesign($section) : null;
            // A design with no chrome left shares nothing: one outlier layout
            // would strip every other post's template. Neither does one that
            // moves a post field (title, date, featured image) a layout of
            // several posts renders into each post's content. Merge the layouts that do share chrome with the
            // largest; the others stay their own.
            $fields = count($section[0]['members']) > 1 ? $section[0]['factored']['single'] : '';
            $stripped = static fn(array $layout): bool => self::isBareSlot($layout) || !self::keepsPostFields($layout['factored']['single'], $fields);
            if (null !== $design && count($section) > 1 && $stripped($design)) {
                $own = static fn(array $layout): array => ($varies($layout) ? self::mergeDesign(array($layout)) : null) ?? $layout;
                $kept = array($section[0]);
                $rest = array();
                $shared = $own($section[0]);
                foreach (array_slice($section, 1) as $layout) {
                    $trial = self::mergeDesign(array(...$kept, $layout));
                    if (null === $trial || $stripped($trial)) {
                        $rest[] = $own($layout);
                        continue;
                    }
                    $kept[] = $layout;
                    $shared = $trial;
                }
                if (!$stripped($shared)) {
                    $section = array($shared, ...$rest);
                    $design = null;
                }
            }
            foreach (null === $design ? $section : array($design) as $layout) {
                if ($layout['merge_only']) continue;
                $key = $layout['factored']['single'];
                if (isset($merged[$key])) {
                    $merged[$key]['members'] += $layout['members'];
                    $merged[$key]['factored']['pages'] += $layout['factored']['pages'];
                    continue;
                }
                $merged[$key] = $layout;
            }
        }
        return array_merge(array_values($merged), $result);
    }

    /**
     * Lead images shown at their files' own, differing widths are one design:
     * their slot states no size, and each post's image keeps its own. A post
     * whose lead image is not proven to do so keeps its slot's explicit size.
     *
     * @param array<int,array<string,mixed>> $section
     * @param array<string,array{width:int,height:int}> $intrinsicImages Asset token => file size.
     * @return array<int,array<string,mixed>>
     */
    private static function withIntrinsicLeads(array $section, array $intrinsicImages): array
    {
        $widths = $proven = $fixed = array();
        foreach ($section as $position => $layout) foreach ($layout['factored']['leads'] ?? array() as $index => $lead) {
            $image = $layout['factored']['pages'][$index]['metadata']['featured_image'] ?? array();
            $size = $intrinsicImages[$image['asset_token'] ?? ''] ?? PostBlocks::remoteFileSize((string) ($image['source_url'] ?? ''));
            if (null === $size || $size['width'] . 'px' !== ($lead['width'] ?? null) || isset($lead['aspectRatio']) || $size['height'] . 'px' !== ($lead['height'] ?? $size['height'] . 'px')) {
                $fixed[$position][$index] = true;
                continue;
            }
            $proven[$position][$index] = true;
            $widths[$size['width']] = true;
        }
        // Splitting the design pays only when most posts share the free slot.
        if (count($widths) < 2 || array_sum(array_map('count', $fixed)) >= array_sum(array_map('count', $proven))) return $section;
        foreach ($proven as $position => $indexes) {
            $factored = &$section[$position]['factored'];
            foreach (array_keys($indexes) as $index) $factored['post_templates'][$index] = PostBlocks::withIntrinsicLead($factored['post_templates'][$index]);
            if (!isset($fixed[$position])) $factored['single'] = PostBlocks::withIntrinsicLead($factored['single']);
            unset($factored);
        }
        return $section;
    }

    /**
     * The layout, or its members in groups that each merge without dropping a
     * post field from the template, largest first.
     *
     * @param array{members:array,factored:array,scope:string,identity:string,merge_only:bool} $layout
     * @return non-empty-list<array{members:array,factored:array,scope:string,identity:string,merge_only:bool}>
     */
    private static function splitDissenters(array $layout): array
    {
        $own = self::mergeDesign(array($layout));
        if (null !== $own && self::keepsPostFields($own['factored']['single'], $layout['factored']['single'])) return array($layout);
        $variants = array();
        foreach ($layout['factored']['post_templates'] as $index => $template) $variants[self::markerNeutral($template)][$index] = $template;
        // Templates that are mostly per-post leave no design to share.
        if (count($variants) * 2 > count($layout['factored']['post_templates']) + 1) return array($layout);
        usort($variants, static fn(array $a, array $b): int => count($b) <=> count($a));
        $part = static function (array $templates) use ($layout): array {
            $layout['members'] = array_intersect_key($layout['members'], $templates);
            $layout['factored']['pages'] = array_intersect_key($layout['factored']['pages'], $templates);
            $layout['factored']['post_templates'] = $templates;
            $layout['factored']['single'] = reset($templates);
            return $layout;
        };
        // Each variant joins the first group it merges with; one post stands
        // for each variant in the trials.
        $groups = array();
        foreach ($variants as $variant) {
            $sample = array_slice($variant, 0, 1, true);
            foreach ($groups as &$group) {
                $trial = self::mergeDesign(array($part($group['samples'] + $sample)));
                if (null === $trial || !self::keepsPostFields($trial['factored']['single'], reset($group['samples']))) continue;
                $group['samples'] += $sample;
                $group['templates'] += $variant;
                continue 2;
            }
            unset($group);
            $groups[] = array('samples' => $sample, 'templates' => $variant);
        }
        unset($group);
        $parts = array();
        foreach ($groups as $position => $group) {
            $parts[$position] = $part($group['templates']);
            // The identity names the template file: each part needs its own.
            if ($position > 0) $parts[$position]['identity'] .= "\0" . $parts[$position]['factored']['single'];
        }
        return $parts;
    }

    /** A captured dialog's generated id, its trigger's or its close control's: the hash is per document. */
    private const DIALOG_ID = '/(blocks-engine-dialog-(?:trigger-|close-)?)([a-f0-9]{16})\b/';

    /** Whether a template still renders every post field (title, date, featured image, tags) another one does. */
    private static function keepsPostFields(string $template, string $from): bool
    {
        $fields = static fn(string $markup): array => preg_match_all('/<!-- wp:post-(?:(?:title|date|featured-image)\b|terms \{"term":"post_tag")/', $markup, $match) ? array_count_values($match[0]) : array();
        $kept = $fields($template);
        foreach ($fields($from) as $field => $count) if (($kept[$field] ?? 0) < $count) return false;
        return true;
    }

    /** Whether a layout's template renders nothing but its content slot and wrappers. */
    private static function isBareSlot(array $layout): bool
    {
        $template = (string) $layout['factored']['single'];
        return 1 !== preg_match('~<!-- wp:(?!post-content[ /]|group[ /]|[a-z0-9-]+/layout-shell[ /])~', $template) && '' === trim(strip_tags($template));
    }

    /**
     * The same chrome in documents with different author CSS carries different
     * richtext and semantic markers in each. Compare it with the marker hashes
     * zeroed: the length is unchanged, so offsets still address the original.
     */
    private static function markerNeutral(string $template): string
    {
        return preg_replace_callback('/blocks-engine-(?:richtext|semantic)-\K[a-f0-9]+(?=-\d)/', static fn(array $match): string => str_repeat('0', strlen($match[0])), $template) ?? $template;
    }

    /**
     * A template with the capture evidence each document measures or numbers
     * for itself blanked: context marker hashes, generated dialog ids, and the
     * pixel lengths of an opened panel's snapshot (a menu overlay as tall as
     * its page). The same menu in two posts differs in nothing else. Block
     * comments keep their count and order, so a cut maps back by position.
     */
    private static function evidenceNeutral(string $template): string
    {
        $template = preg_replace(self::DIALOG_ID, '$1', self::markerNeutral($template)) ?? $template;
        return preg_replace_callback('/"data-blocks-engine-resting-state":"(?:\\\\.|[^"\\\\])*"/', static fn(array $match): string => preg_replace('/\d+(?:\.\d+)?px/', 'px', $match[0]) ?? $match[0], $template) ?? $template;
    }

    /** Offset in the template of a cut found in its evidence-neutral form. */
    private static function originalOffset(string $template, string $neutral, int $offset): int
    {
        $before = substr($neutral, 0, $offset);
        // A cut sits before a block comment or right after one.
        $opens = substr_count($before, '<!-- ');
        $after = str_ends_with($before, '-->');
        preg_match_all($after ? '/-->/' : '/<!-- /', $template, $comments, PREG_OFFSET_CAPTURE);
        return $after ? $comments[0][$opens - 1][1] + 3 : ($comments[0][$opens][1] ?? strlen($template));
    }

    /** Whether a dialog id occurs on both sides of a cut, so its trigger and panel would part. */
    private static function splitsDialog(string $chrome, string $body): bool
    {
        preg_match_all(self::DIALOG_ID, $chrome, $kept);
        preg_match_all(self::DIALOG_ID, $body, $moved);
        return array() !== array_intersect($kept[2], $moved[2]);
    }

    /**
     * One template for layouts that differ only between their shared leading
     * and trailing chrome; null when the slots or block boundaries disagree.
     *
     * @param non-empty-list<array{members:array,factored:array,scope:string,identity:string,merge_only:bool}> $layouts
     * @return ?array{members:array,factored:array,scope:string,identity:string,merge_only:bool}
     */
    private static function mergeDesign(array $layouts): ?array
    {
        return self::mergeAroundLabelBoxes($layouts) ?? self::mergeTemplates($layouts);
    }

    /**
     * Merge layouts of which only some carry the shared tag row's boxes. The
     * others render nothing there, so the boxes are not a difference: compare
     * the templates without them, then put them back in the merged one. Null
     * when every template carries them, or their place was not kept.
     *
     * @param non-empty-list<array{members:array,factored:array,scope:string,identity:string,merge_only:bool,label_boxes?:list<string>}> $layouts
     * @return ?array{members:array,factored:array,scope:string,identity:string,merge_only:bool}
     */
    private static function mergeAroundLabelBoxes(array $layouts): ?array
    {
        $boxes = $layouts[0]['label_boxes'] ?? array();
        if (array() === $boxes) return null;
        $donor = null;
        $lacking = false;
        foreach ($layouts as $position => $layout) {
            if ($boxes !== ($layout['label_boxes'] ?? array())) return null;
            foreach ($layout['factored']['post_templates'] ?? array() as $index => $template) {
                $found = count(array_filter($boxes, static fn(string $box): bool => 1 === substr_count($template, $box)));
                if ($found === count($boxes)) $donor ??= $template;
                else $lacking = true;
                $layouts[$position]['factored']['post_templates'][$index] = str_replace($boxes, '', $template);
            }
        }
        $merged = null === $donor || !$lacking ? null : self::mergeTemplates($layouts);
        if (null === $merged) return null;
        $offsets = array();
        foreach ($boxes as $box) $offsets[$box] = strpos($donor, $box);
        asort($offsets);
        $single = $merged['factored']['single'];
        $bare = str_replace($boxes, '', $donor);
        $removed = 0;
        $places = array();
        foreach ($offsets as $box => $offset) {
            $place = self::samePlace($bare, $offset - $removed, $single);
            if (null === $place) return null;
            $places[] = array($place, $box);
            $removed += strlen($box);
        }
        foreach (array_reverse($places) as [$place, $box]) $single = substr_replace($single, $box, $place, 0);
        $merged['factored']['single'] = $single;
        return $merged;
    }

    /** Where a template's block boundary lies in a merged one that kept everything between it and the template's edge. */
    private static function samePlace(string $template, int $offset, string $merged): ?int
    {
        preg_match('/<!-- wp:post-content(?:\s+\{.*?\})?\s*\/-->/', $template, $slot, PREG_OFFSET_CAPTURE);
        $before = self::evidenceNeutral(substr($template, 0, $offset));
        $after = self::evidenceNeutral(substr($template, $offset));
        $neutral = self::evidenceNeutral($merged);
        $leads = $offset <= $slot[0][1];
        if (!($leads ? str_starts_with($neutral, $before) : str_ends_with($neutral, $after))) return null;
        $place = $leads ? strlen($before) : strlen($neutral) - strlen($after);
        if (!str_ends_with(substr($neutral, 0, $place), '-->') && !str_starts_with(substr($neutral, $place), '<!-- ')) return null;
        return self::originalOffset($merged, $neutral, $place);
    }

    /**
     * @param non-empty-list<array{members:array,factored:array,scope:string,identity:string,merge_only:bool}> $layouts
     * @return ?array{members:array,factored:array,scope:string,identity:string,merge_only:bool}
     */
    private static function mergeTemplates(array $layouts): ?array
    {
        // Compare every member's own template: the layout template carries one
        // representative's literal values where its members' values differ.
        $templates = array();
        $bodies = array();
        foreach ($layouts as $layout) {
            foreach ($layout['factored']['pages'] as $index => $page) {
                if (!isset($layout['factored']['post_templates'][$index])) return null;
                $bodies[$index] = (string) $page['canonical_block_markup'];
                $templates[$index] = $layout['factored']['post_templates'][$index];
            }
        }
        $originals = $templates;
        $original = reset($originals);
        $templates = array_map(self::evidenceNeutral(...), $templates);
        $first = reset($templates);
        $slots = array();
        foreach ($templates as $index => $template) {
            if (1 !== preg_match_all('/<!-- wp:post-content(?:\s+\{.*?\})?\s*\/-->/', $template, $match, PREG_OFFSET_CAPTURE)) return null;
            $slots[$index] = array('markup' => $match[0][0][0], 'offset' => $match[0][0][1], 'end' => $match[0][0][1] + strlen($match[0][0][0]));
        }
        if (1 !== count(array_unique(array_column($slots, 'markup')))) return null;
        $slot = reset($slots)['markup'];
        $prefix = min(array_column($slots, 'offset'));
        $suffix = min(array_map(static fn(string $template, array $slot): int => strlen($template) - $slot['end'], $templates, $slots));
        foreach ($templates as $template) {
            $prefix = min($prefix, strspn($template ^ $first, "\0"));
            $suffix = min($suffix, strspn(strrev($template) ^ strrev($first), "\0"));
        }
        // A middle is a balanced sequence of sibling blocks: it starts at a
        // block opener and ends after a block closer in every template. Query
        // loops stay template-owned: their scope is the reason layouts split.
        $balanced = static function (string $middle): bool {
            if (1 !== preg_match('/^<!-- wp:/', $middle) || 1 !== preg_match('/-->$/', $middle) || str_contains($middle, '<!-- wp:query ')) return false;
            $depth = 0;
            preg_match_all('/<!-- (\/)?wp:[a-z0-9\/-]+(?:\s+\{.*?\})?\s*(\/)?-->/s', $middle, $comments, PREG_SET_ORDER);
            foreach ($comments as $comment) {
                if ('' !== ($comment[2] ?? '')) continue;
                $depth += '' !== ($comment[1] ?? '') ? -1 : 1;
                if ($depth < 0) return false;
            }
            return 0 === $depth;
        };
        // Prefer the most shared leading chrome, then the most trailing chrome.
        // An opener may start exactly at the shared prefix, as the slot does.
        preg_match_all('/<!-- wp:/', substr($first, 0, $prefix + strlen('<!-- wp:')), $openers, PREG_OFFSET_CAPTURE);
        preg_match_all('/-->/', substr($first, -max(1, $suffix) - 3), $closers, PREG_OFFSET_CAPTURE);
        $tail = strlen($first) - max(1, $suffix) - 3;
        $cuts = array_values(array_filter(array_map(static fn(array $closer): int => strlen($first) - ($tail + $closer[1] + 3), $closers[0]), static fn(int $cut): bool => $cut >= 0 && $cut <= $suffix));
        $cuts[] = 0;
        $cuts = array_unique($cuts);
        rsort($cuts);
        foreach (array_reverse(array_column($openers[0], 1)) as $prefix) {
            foreach ($cuts as $cut) {
                $middles = array();
                foreach ($templates as $index => $template) {
                    $middle = substr($template, $prefix, strlen($template) - $cut - $prefix);
                    if (!$balanced($middle)) continue 2;
                    $start = self::originalOffset($originals[$index], $template, $prefix);
                    $end = self::originalOffset($originals[$index], $template, strlen($template) - $cut);
                    $middles[$index] = substr($originals[$index], $start, $end - $start);
                    if ($originals[$index] !== $original && self::splitsDialog(substr($originals[$index], 0, $start) . substr($originals[$index], $end), $middles[$index] . $bodies[$index])) continue 2;
                }
                $start = self::originalOffset($original, $first, $prefix);
                $end = self::originalOffset($original, $first, strlen($first) - $cut);
                $merged = $layouts[0];
                $merged['merge_only'] = false;
                $merged['factored']['single'] = substr($original, 0, $start) . $slot . substr($original, $end);
                foreach ($layouts as $i => $layout) {
                    if (0 !== $i) $merged['members'] += $layout['members'];
                    foreach ($layout['factored']['pages'] as $index => $page) {
                        $body = str_replace($slot, (string) $page['canonical_block_markup'], $middles[$index]);
                        $page['canonical_block_markup'] = $body;
                        $page['content_hash'] = WordPressSitePlan::contentHash($body);
                        $merged['factored']['pages'][$index] = $page;
                    }
                }
                return $merged;
            }
        }
        return null;
    }

    /** Whether removing whole blocks from a layout yields this post's identity. */
    private static function identityWithoutSections(string $post, string $layout): bool
    {
        if ($post === $layout) return true;
        $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($post);
        $layoutIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($layout);
        // Compare the literal frame around children as well as their ordered
        // identities. Descending permits an absent section inside a wrapper,
        // but never permits different text or attributes in a retained block.
        $matches = static function (array $postChildren, array $layoutChildren, string $postFrame, string $layoutFrame) use ($postIndex, $layoutIndex): bool {
            foreach (array_reverse($postChildren) as $child) $postFrame = substr_replace($postFrame, '', $child['offset'], $child['length']);
            foreach (array_reverse($layoutChildren) as $child) $layoutFrame = substr_replace($layoutFrame, '', $child['offset'], $child['length']);
            if (trim($postFrame) !== trim($layoutFrame)) return false;
            $cursor = 0;
            foreach ($postChildren as $child) {
                $slice = substr($postIndex->markup, $child['offset'], $child['length']);
                $found = false;
                while (isset($layoutChildren[$cursor])) {
                    $candidate = $layoutChildren[$cursor++];
                    if (self::identityWithoutSections($slice, substr($layoutIndex->markup, $candidate['offset'], $candidate['length']))) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) return false;
            }
            return true;
        };
        $postRoots = $postIndex->topLevel();
        $layoutRoots = $layoutIndex->topLevel();
        // Unwrap one root to compare its children without recursing on itself.
        if (1 === count($postRoots) && 1 === count($layoutRoots) && 0 === $postRoots[0]['offset'] && strlen($post) === $postRoots[0]['length'] && 0 === $layoutRoots[0]['offset'] && strlen($layout) === $layoutRoots[0]['length']) {
            return $matches($postIndex->children($postRoots[0]), $layoutIndex->children($layoutRoots[0]), $post, $layout);
        }
        return $matches($postRoots, $layoutRoots, $post, $layout);
    }

    /** Markup without rule-match classes, when this template's layouts compare blind to them. */
    private function ruleMatchNeutral(string $markup): string
    {
        return $this->ruleMatchBlind ? ChromeIdentity::withoutRuleMatchClasses($markup) : $markup;
    }

    /** Why a single-document post's article was not cut from its capture. */
    private const ARTICLE_DECLINES = array(
        'missing_peer_evidence' => 'No peer post supplied shared chrome evidence.',
        'missing_template_slot' => 'Its template has no single post-content slot to place the article in.',
        'unproven_article_body' => 'The article body boundary could not be established.',
        'missing_title_before_body' => 'No heading naming the post precedes its article body.',
        'binding_reprojection_failed' => 'Factoring could not preserve the runtime bindings.',
    );

    /** @return array<string,string> */
    private static function deviceFallback(array $post, string $reason, string $message): array
    {
        return self::retainedFinding('wordpress_site_plan_post_device_chrome_retained', $post, $reason, $message);
    }

    /** @return array<string,string> */
    private static function retainedFinding(string $code, array $post, string $reason, string $message): array
    {
        return array(
            'code' => $code,
            'unit' => 'page',
            'source_path' => $post['source_path'],
            'reason_code' => $reason,
            'message' => 'Retained the captured post content. ' . $message,
        );
    }

    /**
     * Cut each proven body in place, retaining route-specific controls in its template.
     *
     * @param list<array{offset:int,length:int,device:string}> $roots
     * @param array<string,true> $common
     * @return array{template:string,authored:string,body:?string,edits:array,omissions:array,featured:?array{asset_token:string,alt:string}}|null
     */
    private function factorDeviceDocuments(array $post, array $roots, array $shared, array $common, string $slot): ?array
    {
        $markup = $post['canonical_block_markup'];
        if (str_contains($markup, '<!-- wp:post-content')) return null;
        $template = $authored = $markup;
        $edits = array();
        $omissions = array();
        $bodies = array();
        $featured = null;
        // Match the stored body's chosen copy, even when desktop is not first.
        $devices = array_column($roots, 'device');
        $default = in_array('desktop', $devices, true) ? 'desktop' : end($devices);
        foreach (array_reverse($roots) as $root) {
            $deviceSlot = $root['device'] === $default ? $slot : self::deviceVariantSlot($slot, $root['device']);
            $cut = $this->cutArticle(substr($markup, $root['offset'], $root['length']), $post, $shared, $common, $deviceSlot);
            if (is_string($cut)) return null;
            // One post has one featured image: a copy showing another keeps it.
            if (null !== $cut['featured']) $post['metadata']['featured_image'] = $featured = $cut['featured'];
            $bodies[$root['device']] = $cut['body'];
            $authored = substr_replace($authored, $cut['authored'], $root['offset'], $root['length']);
            $template = substr_replace($template, $cut['template'], $root['offset'], $root['length']);
            foreach ($cut['edits'] as $edit) {
                $edit['offset'] += $root['offset'];
                $edits[] = $edit;
            }
            foreach ($cut['omissions'] as $edit) {
                $edit['offset'] += $root['offset'];
                $omissions[] = $edit;
            }
        }
        // A native post has one editable body. Compare the device copies
        // without capture suffixes, but keep the desktop original verbatim.
        $body = $bodies['desktop'] ?? reset($bodies);
        foreach ($bodies as $device => $copy) {
            if ($copy === $body || (isset($bodies['desktop']) && PostDeviceDocuments::bodyIdentity($copy, $device) === $body)) continue;
            $body = null;
            break;
        }
        usort($edits, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);
        return array('template' => $template, 'authored' => $authored, 'body' => $body, 'edits' => $edits, 'omissions' => $omissions, 'featured' => $featured);
    }

    /**
     * Cut one captured document's proven article body in place: the body
     * becomes the slot, the title, date and byline become post blocks, and
     * route-specific chrome stays in the route template. A background image
     * ahead of the body that some peer lacks is this post's own: it becomes the
     * featured image. The authored copy also drops the leaves that name this
     * post (anchors, self-links). An article the document prints once per
     * device is cut in every copy.
     *
     * @param array<string,true> $common Values every peer's document carries, from commonChromeValues().
     * @param list<string>|null $numbers The post's own numbers, from postNumbers(). Null keeps every name as captured.
     * @return array{template:string,authored:string,body:string,edits:list<array{offset:int,length:int,markup:string,body?:bool}>,omissions:list<array{offset:int,length:int,markup:string}>,featured:?array{asset_token:string,alt:string}}|string The cut, or the reason it was declined.
     */
    private function cutArticle(string $copy, array $post, array $shared, array $common, string $slot, ?array $numbers = null): array|string
    {
        $route = (string) ($post['route']['path'] ?? '');
        $local = new BlockMarkupIndex($copy);
        $bodies = $this->articleBodies($local, $post, $route, $shared);
        if (array() === $bodies) return 'unproven_article_body';
        $default = $bodies[count($bodies) - 1];
        $stored = substr($copy, $default['start'], $default['end'] - $default['start']);
        $edits = $omissions = array();
        foreach ($bodies as $body) {
            $markup = substr($copy, $body['start'], $body['end'] - $body['start']);
            $edit = array('offset' => $body['start'], 'length' => strlen($markup), 'markup' => '' === $body['device'] ? $slot : self::deviceVariantSlot($slot, $body['device']));
            // A post stores one body. A device copy that says something else
            // stays in this post's template, but not in a new post's.
            if ($body === $default || PostDeviceDocuments::bodyIdentity($markup, $body['device']) === $stored) $edits[] = $edit + array('body' => true);
            else $omissions[] = $edit;
        }
        $titles = array();
        $dates = array();
        $itemEnd = 0;
        $featured = null;
        $ownImage = PostBlocks::imageIdentity($post['metadata']['featured_image'] ?? null);
        $labelSlots = $this->labelRows->slots($local, $post);
        $authors = $this->authorBylines($local, $post);
        foreach ($local->ranges() as $range) {
            $offset = $range['offset'];
            if ($offset < $itemEnd) continue;
            // Each device copy of the article has its own title and date.
            $owner = null;
            foreach ($bodies as $key => $body) {
                if ($offset >= $body['start'] && $offset < $body['end']) continue 2;
                if ($offset >= $body['offset'] && $offset < $body['offset'] + $body['length']) $owner = $key;
            }
            $beforeBody = $offset < $bodies[$owner ?? 0]['start'];
            $owner ??= -1;
            $slice = substr($copy, $offset, $range['length']);
            // A restored item names the current post on purpose. Neither its
            // link nor its literal date is a slot for this post's metadata.
            if (SelfExcludingChrome::isItem($slice)) $itemEnd = $offset + $range['length'];
            if ($offset < $itemEnd) continue;
            if (isset($labelSlots[$offset])) {
                $edits[] = $range + array('markup' => $labelSlots[$offset]);
                $itemEnd = $offset + $range['length'];
                continue;
            }
            $image = $beforeBody ? FeaturedBackground::assetToken($slice) : null;
            if (null !== $image && !isset($common[$image])) {
                $ownImage ??= $image;
                $own = $ownImage === $image;
                if ($own) $featured = array('asset_token' => $image, 'alt' => '');
                // Any other image is still this post's, not a new post's.
                $opening = array('offset' => $offset) + FeaturedBackground::opening($slice, $own);
                if ($own) $edits[] = $opening; else $omissions[] = $opening;
                continue;
            }
            if (array() !== $local->children($range)) continue;
            if ($beforeBody && $owner >= 0 && !isset($titles[$owner]) && self::headingMatchesPostTitle($slice, $post)) {
                $edits[] = $range + array('markup' => PostBlocks::title($slice));
                $titles[$owner] = true;
            } elseif (isset($authors[$offset])) {
                $edits[] = $range + array('markup' => $authors[$offset]);
                if (str_contains($authors[$offset], '<!-- wp:post-date ')) $dates[$owner] = true;
            } elseif (!isset($dates[$owner]) && 'date' === $this->classifyBlock($slice, $post, $route, $local)) {
                $edits[] = $range + array('markup' => $this->bylineDate($slice, $post, str_contains($slice, '<a ') && $this->listings->linksOnlyToRoute($slice, $route)));
                $dates[$owner] = true;
            } elseif (!isset($shared[($this->chromeIdentity)($slice)]) && !isset($common[self::anchoredLeafKey($slice)])
                && (isset(PostBlocks::sourceAttributes($slice)['anchor']) || (str_contains($slice, '<a ') && $this->listings->linksOnlyToRoute($slice, $route)))
                && !ListingQueryLoops::isShareTrigger($slice, $local, $range)
                && !str_starts_with((string) (PostBlocks::sourceAttributes($slice)['anchor'] ?? ''), 'blocks-engine-dialog-trigger-')) {
                // A share trigger is part of the authored footer's layout,
                // even if its source ID differs from post to post. So is the
                // button of a captured dialog, whose id is generated.
                $omissions[] = $range + array('markup' => '');
            }
        }
        if (count($titles) < count($bodies)) return 'missing_title_before_body';
        $authored = array_merge($edits, $omissions);
        if (null !== $numbers) {
            $names = self::ownNameEdits($copy, $post, $numbers);
            usort($names, static fn(array $a, array $b): int => $b['offset'] <=> $a['offset']);
            foreach (array(&$authored, &$edits) as &$replacements) {
                $replacements = array_merge($replacements, self::outsideEdits($names, $replacements), self::triggerNameEdits($copy, $local, $names, $replacements));
            }
            unset($replacements);
        }
        $apply = static function (array $replacements) use ($copy): string {
            usort($replacements, static fn(array $a, array $b): int => $b['offset'] <=> $a['offset']);
            $result = $copy;
            foreach ($replacements as $edit) $result = substr_replace($result, $edit['markup'], $edit['offset'], $edit['length']);
            return $result;
        };
        usort($edits, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);
        return array('template' => $apply($edits), 'authored' => $apply($authored), 'body' => $stored, 'edits' => $edits, 'omissions' => $omissions, 'featured' => $featured);
    }

    /**
     * Background images and anchored leaves that every document carries, so
     * neither names one post. A leaf is the same when its block, anchor, text
     * and URLs are: its compiled classes depend on each route's stylesheets.
     *
     * @param array<int,array<string,mixed>> $posts
     * @return array<string,true>
     */
    private static function commonChromeValues(array $posts): array
    {
        $common = null;
        foreach ($posts as $post) {
            $values = array();
            $index = new BlockMarkupIndex($post['canonical_block_markup']);
            foreach ($index->ranges() as $range) {
                $slice = substr($index->markup, $range['offset'], $range['length']);
                $image = FeaturedBackground::assetToken($slice);
                if (null !== $image) $values[$image] = true;
                if (array() === $index->children($range)) $values[self::anchoredLeafKey($slice)] = true;
            }
            $common = null === $common ? $values : array_intersect_key($common, $values);
        }
        unset($common['']);
        return $common ?? array();
    }

    /**
     * Numbers that name one post in ids its peers print with a number of their
     * own: `post-body-101` here and `post-body-102` there.
     *
     * @param array<int,array<string,mixed>> $posts
     * @return array<int,list<string>>
     */
    private static function postNumbers(array $posts): array
    {
        $owners = $patterns = array();
        foreach ($posts as $index => $post) {
            preg_match_all('/(?:\sid=|"id":)"([^"]+)"/', $post['canonical_block_markup'], $ids);
            foreach (array_unique($ids[1]) as $id) {
                preg_match_all('/(?<![A-Za-z0-9])\d+(?![A-Za-z0-9])/', $id, $numbers, PREG_OFFSET_CAPTURE);
                foreach ($numbers[0] as [$number, $offset]) {
                    $owners[$number][$index] = true;
                    $patterns[substr_replace($id, '*', $offset, strlen($number))][$index][$number] = true;
                }
            }
        }
        // Beside a number of its own, a document prints another's only where its
        // author pasted that post's markup. The post printing it alone owns it.
        foreach ($patterns as $members) {
            $sole = array();
            foreach ($members as $numbers) if (1 === count($numbers)) $sole[(string) array_key_first($numbers)] = true;
            foreach ($members as $index => $numbers) {
                if (count($numbers) > 1) foreach (array_intersect_key($sole, $numbers) as $number => $true) unset($owners[$number][$index]);
            }
        }
        $own = array();
        foreach ($patterns as $members) {
            // A repeated widget numbers its items in every post alike.
            if (count($members) < 2) continue;
            foreach ($members as $index => $numbers) {
                $number = (string) array_key_first($numbers);
                if (1 === count($numbers) && array($index => true) === $owners[$number]) $own[$index][$number] = $number;
            }
        }
        return array_map(array_values(...), $own);
    }

    /**
     * Edits that take one post's number and title label out of its template,
     * so posts of one design share it and a new post is not named after them.
     *
     * @param list<string> $numbers
     * @return list<array{offset:int,length:int,markup:string}>
     */
    private static function ownNameEdits(string $copy, array $post, array $numbers): array
    {
        $edits = array();
        $title = trim((string) ($post['title'] ?? ''));
        if ('' !== $title) {
            $label = ',"metadata":' . BlockAttributes::encode(array('name' => $title));
            for ($offset = 0; false !== ($offset = strpos($copy, $label, $offset)); $offset += strlen($label)) $edits[] = array('offset' => $offset, 'length' => strlen($label), 'markup' => '');
        }
        if (array() !== $numbers) {
            preg_match_all('/(?:\sid=|"id":)"([^"]+)"/', $copy, $match);
            $ids = array_fill_keys($match[1], true);
            preg_match_all('/(?<![\w-])[\w-]*(?<![A-Za-z0-9])(?:' . implode('|', $numbers) . ')(?![A-Za-z0-9])[\w-]*/', $copy, $names, PREG_OFFSET_CAPTURE);
            foreach ($names[0] as [$name, $offset]) {
                if (isset($ids[$name])) {
                    $kept = trim(preg_replace('/[-_]*(?<![A-Za-z0-9])(?:' . implode('|', $numbers) . ')(?![A-Za-z0-9])/', '', $name) ?? $name, '-_');
                    if ('' === $kept) $kept = 'post';
                    if (!isset($ids[$kept])) $edits[] = array('offset' => $offset, 'length' => strlen($name), 'markup' => $kept);
                } elseif (preg_match('/(?:\sclass="|"className":")[^"]* $/', substr($copy, max(0, $offset - 2000), min(2000, $offset)))) {
                    $edits[] = array('offset' => $offset - 1, 'length' => strlen($name) + 1, 'markup' => '');
                }
            }
        }
        return $edits;
    }

    /**
     * Edits that name each captured dialog's generated trigger ids after the
     * dialog as this template stores it. The captured hash covers the panel's
     * source ids, so it still differs per post once their number is gone. A
     * name used inside a taken edit is bound there and stays.
     *
     * @param list<array{offset:int,length:int,markup:string}> $names The template's ownNameEdits().
     * @param list<array{offset:int,length:int,markup:string}> $taken
     * @return list<array{offset:int,length:int,markup:string}>
     */
    private static function triggerNameEdits(string $copy, BlockMarkupIndex $index, array $names, array $taken): array
    {
        if (!preg_match_all('/\bblocks-engine-dialog-trigger-\K[0-9a-f]{16}(?=-\d+\b)/', $copy, $found, PREG_OFFSET_CAPTURE)) return array();
        $edits = $dialogs = $named = array();
        foreach ($found[0] as [$hash, $offset]) $edits[$hash][] = array('offset' => $offset, 'length' => strlen($hash), 'markup' => $hash);
        foreach ($index->ranges() as $range) {
            $opening = substr($copy, $range['offset'], (int) strpos($copy, '-->', $range['offset']) - $range['offset']);
            if (preg_match('/"data-blocks-engine-triggers":"[^"]*\bblocks-engine-dialog-trigger-([0-9a-f]{16})-/', $opening, $match)) $dialogs[$match[1]][] = $range;
        }
        $result = array();
        foreach ($edits as $hash => $uses) {
            $hash = (string) $hash;
            // The dialog and its buttons must both be here to be renamed together.
            if (1 !== count($dialogs[$hash] ?? array()) || !preg_match('/"(?:id|anchor)":"blocks-engine-dialog-trigger-' . $hash . '-/', $copy) || count($uses) !== count(self::outsideEdits($uses, $taken))) continue;
            // A dialog also names buttons outside it, so the names are the document's.
            ['offset' => $start, 'length' => $length] = $dialogs[$hash][0];
            $dialog = substr($copy, $start, $length);
            foreach ($names as $edit) if ($edit['offset'] >= $start && $edit['offset'] + $edit['length'] <= $start + $length) $dialog = substr_replace($dialog, $edit['markup'], $edit['offset'] - $start, $edit['length']);
            $dialog = str_replace($hash, '', $dialog);
            $name = substr(hash('sha256', $dialog . "\0" . ($named[$dialog] = ($named[$dialog] ?? 0) + 1)), 0, 16);
            foreach ($uses as $use) $result[] = array('markup' => $name) + $use;
        }
        return $result;
    }

    /**
     * @param list<array{offset:int,length:int,markup:string}> $edits
     * @param list<array{offset:int,length:int,markup:string}> $taken
     * @return list<array{offset:int,length:int,markup:string}> The edits no taken one overlaps.
     */
    private static function outsideEdits(array $edits, array $taken): array
    {
        return array_values(array_filter($edits, static fn(array $edit): bool => array() === array_filter(
            $taken,
            static fn(array $other): bool => $edit['offset'] < $other['offset'] + $other['length'] && $other['offset'] < $edit['offset'] + $edit['length'],
        )));
    }

    /** Empty when the leaf has no anchor. */
    private static function anchoredLeafKey(string $slice): string
    {
        $anchor = PostBlocks::sourceAttributes($slice)['anchor'] ?? null;
        return is_string($anchor) ? PostBlocks::sourceBlockName($slice) . '#' . $anchor . ' ' . self::chromeTextKey($slice) : '';
    }

    /**
     * Give one post its own route template around its cut article: rebase
     * runtime bindings onto the body or the template, then route the post.
     * Returns the new binding source (null if unbound), or false on failure
     * to preserve bindings. Nothing changes on failure.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param list<array{offset:int,length:int,markup:string,body?:bool}> $edits
     */
    private function installRouteArticle(array &$pages, int|string $index, string $body, string $markup, array $edits, int $shift, array $base, array &$bySlug, array &$parts, array &$runtimeDeclarations, array &$runtimeEntityRecords): string|null|false
    {
        $post = $pages[$index];
        $source = $post['source_path'];
        $bindingSource = array() === self::postBoundBlockRanges($runtimeDeclarations, $runtimeEntityRecords, $post) ? null : $source;
        $templateSource = null;
        if (null !== $bindingSource) {
            $templateSource = 'wordpress-site-plan/templates/' . self::deviceTemplateSlug($markup, $bindingSource, $post['post_type']) . '.html';
            $projection = BindingAnchors::reproject(
                $runtimeDeclarations,
                $runtimeEntityRecords,
                array($source => $post['canonical_block_markup']),
                array($source => $body, $templateSource => $markup),
                static fn(string $path, int $offset, int $length): ?array => self::deviceBindingLanding($edits, $path, $templateSource, $offset, $length, $shift),
                resetProjectedAnchor: true,
            );
            if (null === $projection) return false;
            $runtimeDeclarations = $projection['declarations'];
            $runtimeEntityRecords = $projection['records'];
            $pages[$index]['_projected_source_block_markup'] = $body;
        }
        $target = $this->deviceTemplate($base, $markup, $bySlug, $parts, $bindingSource, $post['post_type']);
        $pages[$index]['canonical_block_markup'] = $body;
        $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($body);
        $pages[$index]['route_template'] = $target;
        $pages[$index]['metadata']['post_meta']['_wp_page_template'] = $target;
        return $templateSource;
    }

    /** Prefer a proven full list over an arbitrary capture's partial list. */
    private static function preferAuthoredRepresentative(?array $current, array $cut, int|string $index, string $source, int $shift, ?string $templateSource): array
    {
        if (null !== $current && (str_contains($current['markup'], SelfExcludingChrome::MARKER) || !str_contains($cut['authored'], SelfExcludingChrome::MARKER))) return $current;
        return self::authoredRepresentative($cut, $index, $source, $shift, $templateSource);
    }

    /**
     * Once bindings move to a route template, only its authored omissions
     * still affect their positions. Otherwise use the original capture edits.
     *
     * @return array{representative:int|string,markup:string,source:string,edits:list<array<string,mixed>>,shift:int}
     */
    private static function authoredRepresentative(array $cut, int|string $index, string $source, int $shift, ?string $templateSource): array
    {
        $edits = $cut['edits'];
        if (null !== $templateSource) {
            $source = $templateSource;
            $edits = array();
            foreach ($cut['omissions'] as $edit) {
                $landing = self::deviceBindingLanding($cut['edits'], '', $templateSource, $edit['offset'], $edit['length'], $shift);
                if (null !== $landing) $edits[] = array_replace($edit, array('offset' => $landing[1]));
            }
            $shift = 0;
        } else {
            $edits = array_merge($edits, $cut['omissions']);
        }
        usort($edits, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);
        return array('representative' => $index, 'markup' => $cut['authored'], 'source' => $source, 'edits' => $edits, 'shift' => $shift);
    }

    /** @return array{string,int}|null */
    private static function deviceBindingLanding(array $edits, string $source, string $templateSource, int $offset, int $length, int $shift): ?array
    {
        foreach ($edits as $edit) {
            $end = $edit['offset'] + $edit['length'];
            if ($end <= $offset) {
                $shift += strlen($edit['markup']) - $edit['length'];
            } elseif ($edit['offset'] < $offset + $length) {
                return !empty($edit['body']) && $offset >= $edit['offset'] && $offset + $length <= $end
                    ? array($source, $offset - $edit['offset'])
                    : null;
            } else {
                break;
            }
        }
        return array($templateSource, $offset + $shift);
    }

    /**
     * The article's body: one per device copy when the document prints the
     * whole article once per device, the copy that stores the body last.
     * Without separating the copies, the title would come from one device's
     * copy and the body would be another device's whole article.
     *
     * @return list<array{offset:int,length:int,device:string,start:int,end:int}> The copy, and where its body starts and ends.
     */
    private function articleBodies(BlockMarkupIndex $index, array $post, string $route, array $shared): array
    {
        $whole = array(array('offset' => 0, 'length' => strlen($index->markup), 'device' => ''));
        $titled = static fn(string $slice): bool => self::headingMatchesPostTitle($slice, $post);
        foreach (array(PostDeviceDocuments::articleCopies($index, $titled), $whole) as $copies) {
            $bodies = array();
            foreach ($copies as $copy) {
                $part = $copies === $whole ? $index : new BlockMarkupIndex(substr($index->markup, $copy['offset'], $copy['length']));
                $body = $this->articleBodyRange($part, $post, $route, $shared);
                if (null === $body) continue 2;
                // A body of one paragraph is that paragraph.
                $children = $part->children($body) ?: array($body);
                $last = $children[count($children) - 1];
                $bodies[] = $copy + array('start' => $copy['offset'] + $children[0]['offset'], 'end' => $copy['offset'] + $last['offset'] + $last['length']);
            }
            if (array() !== $bodies) return $bodies;
        }
        return array();
    }

    /** @return array{offset:int,length:int}|null */
    private function articleBodyRange(BlockMarkupIndex $index, array $post, string $route, array $shared): ?array
    {
        // An entry-content boundary inside an article is stronger than the
        // number of varying leaves (which may include a sidebar or share UI).
        $bodies = self::markedBodies($index);
        return match (count($bodies)) {
            0 => $this->bodySelection($index, $post, $route, $shared, array(), keepOutsideVariation: true)['range'],
            1 => $bodies[0],
            default => null,
        };
    }

    /** Whether an article element holds this document's one body, under its title. */
    private static function isTitledArticle(array $page): bool
    {
        $index = new BlockMarkupIndex((string) ($page['canonical_block_markup'] ?? ''));
        $bodies = self::markedBodies($index);
        if (1 !== count($bodies)) return false;
        $inArticle = false;
        foreach ($index->ranges() as $range) {
            if ($range['offset'] >= $bodies[0]['offset']) break;
            $markup = substr($index->markup, $range['offset'], $range['length']);
            if (!$inArticle) $inArticle = $range['offset'] + $range['length'] > $bodies[0]['offset'] && 'article' === (PostBlocks::sourceAttributes($markup)['tagName'] ?? null);
            elseif (self::headingMatchesPostTitle($markup, $page)) return true;
        }
        return false;
    }

    /**
     * The outermost entry-content boundaries inside an article.
     *
     * @return list<array{offset:int,length:int}>
     */
    private static function markedBodies(BlockMarkupIndex $index): array
    {
        $bodies = array();
        foreach ($index->ranges() as $range) {
            $slice = substr($index->markup, $range['offset'], $range['length']);
            if (array() === $index->children($range) && '' === ListingExcerptProjection::text($slice)) continue;
            $attrs = PostBlocks::sourceAttributes($slice);
            if (!in_array('entry-content', explode(' ', (string) ($attrs['className'] ?? '')), true)) continue;
            for ($parent = $index->parent($range); null !== $parent; $parent = $index->parent($parent)) {
                $attrs = PostBlocks::sourceAttributes(substr($index->markup, $parent['offset'], $parent['length']));
                if ('article' !== ($attrs['tagName'] ?? null)) continue;
                $bodies[] = $range;
                break;
            }
        }
        // An author can paste another post, with its own entry-content wrapper,
        // into the body. The outer boundary is still this post's body.
        return array_values(array_filter($bodies, static fn(array $body): bool => array() === array_filter(
            $bodies,
            static fn(array $outer): bool => $outer['offset'] < $body['offset'] && $outer['offset'] + $outer['length'] >= $body['offset'] + $body['length'],
        )));
    }

    /** @return array{string,string,string} Template prefix, device body slot, and suffix. */
    private static function deviceTemplateFrame(array $base): array
    {
        $markup = $base['canonical_block_markup'];
        if (!preg_match('/<!-- wp:post-content(?:\s+\{.*?\})?\s*\/-->/', $markup, $match, PREG_OFFSET_CAPTURE)) return array('', '<!-- wp:post-content /-->', '');
        [$slot, $offset] = $match[0];
        // The device's original body container already supplies the box.
        $attrs = PostBlocks::sourceAttributes($slot);
        $attrs['className'] = trim(($attrs['className'] ?? '') . ' ' . WordPressSitePlan::FRAME_CONTENT_CLASS);
        return array(substr($markup, 0, $offset), '<!-- wp:post-content ' . BlockAttributes::encode($attrs) . ' /-->', substr($markup, $offset + strlen($slot)));
    }

    /** The block renders before its parent, so carry the device suffix on the slot itself. */
    private static function deviceVariantSlot(string $slot, string $device): string
    {
        $suffix = DocumentVariantIds::suffixForClass(CaptureEvidence::ATTRIBUTE_PREFIX . $device . '-document');
        if (null === $suffix || '' === $suffix) return $slot;
        $attrs = PostBlocks::sourceAttributes($slot);
        $attrs['metadata'][PostDeviceDocuments::SLOT_ID_SUFFIX] = $suffix;
        return '<!-- wp:post-content ' . BlockAttributes::encode($attrs) . ' /-->';
    }

    private static function deviceTemplateSlug(string $markup, ?string $bindingSource, string $type = 'post'): string
    {
        // Markers derived from one document's node ids do not make another
        // template, unless a runtime binding anchors on the exact bytes.
        return ('post' === $type ? 'single-post-article-' : 'page-article-') . substr(hash('sha256', $bindingSource . "\0" . (null === $bindingSource ? ChromeIdentity::markup($markup) : $markup)), 0, 12);
    }

    private function deviceTemplate(array $base, string $markup, array &$bySlug, array &$parts, ?string $bindingSource = null, string $type = 'post'): string
    {
        $slug = self::deviceTemplateSlug($markup, $bindingSource, $type);
        if (isset($bySlug[$slug])) return $slug;
        $path = 'templates/' . $slug . '.html';
        $bySlug[$slug] = array_replace($base, array(
            'slug' => $slug,
            'target_path' => $path,
            'canonical_block_markup' => $markup,
            'content_hash' => WordPressSitePlan::contentHash($markup),
            'reconciliation_identity' => WordPressSitePlan::identity('template', 'wordpress-site-plan/' . $path, $path),
        ));
        if (null !== $bindingSource) $bySlug[$slug]['source_path'] = 'wordpress-site-plan/' . $path;
        foreach ($parts as &$part) {
            $part = TemplateSlugs::withDerivedTemplate($part, $base['slug'], $slug);
            if ('inline_shared_shell' === ($part['placement']['kind'] ?? null) && str_contains($markup, '"slug":"' . $part['slug'] . '"')) $bySlug[$slug]['shell_frame'][] = $part['slug'];
        }
        unset($part);
        return $slug;
    }

    /**
     * The authored hierarchy template renders the representative's chrome,
     * so each form copy anchored there also binds in that template. The entity
     * keeps its representative binding; the template adds one exact placement.
     *
     * @param array{source:string,edits:list<array<string,mixed>>,shift:int} $representative
     * @return array{declarations:array,records:array}|null
     */
    private static function bindAuthoredForms(array $declarations, array $records, array $representative, string $authored, string $source): ?array
    {
        $index = new BlockMarkupIndex($authored);
        $bound = false;
        $projection = RuntimeEntityManifest::project($declarations, $records, static function (array $inline) use ($representative, $index, $source, &$bound): array {
            foreach ($inline as &$declaration) {
                if ('forms' !== ($declaration['type'] ?? null) || !is_array($declaration['payload']['entities'] ?? null)) continue;
                foreach ($declaration['payload']['entities'] as &$entity) {
                    foreach ($entity['bindings'] ?? array() as $binding) {
                        $position = $binding['position'] ?? null;
                        if ('form' !== ($binding['role'] ?? null) || $representative['source'] !== ($binding['source_path'] ?? null) || !is_int($position['offset'] ?? null)) continue;
                        $landing = self::deviceBindingLanding($representative['edits'], '', $source, $position['offset'], strlen($binding['search_block_markup']), $representative['shift']);
                        $copy = null === $landing || $source !== $landing[0] ? null : BindingAnchors::atOffset($binding, $index, $landing[1]);
                        if (null === $copy) continue;
                        $copy['source_path'] = $source;
                        $copy['projected_anchor'] = EntityBindings::projectedAnchor($copy);
                        $entity['bindings'][] = $copy;
                        $bound = true;
                    }
                }
                unset($entity);
            }
            unset($declaration);
            return $inline;
        });
        return $bound ? $projection : null;
    }

    private function hasDeclaredEmptyTitle(array $post): bool
    {
        return '' === ($post['metadata']['declared_content']['title'] ?? null);
    }

    /**
     * @param array<int,array<string,mixed>> $peers The template's posts, which prove article boundaries.
     * @param array<int,array<string,mixed>>|null $layout The layout group whose chrome these posts share, when they are one of its related term scopes.
     * @return array{pages:array<int,array<string,mixed>>,single:?string,split?:array<string,list<int>>}
     */
    private function factorArticleChrome(array $pages, array $parts, array $runtimeDeclarations, array $runtimeEntityRecords, array $peers = array(), ?array $layout = null): array
    {
        $posts = array();
        $indexes = array();
        foreach ($pages as $index => $page) {
            if ($this->articleType !== ($page['post_type'] ?? null) || !empty($page['synthetic']) || !is_string($page['canonical_block_markup'] ?? null) || '' === trim($page['canonical_block_markup'])) {
                continue;
            }
            $posts[] = $page;
            $indexes[] = $index;
        }
        if (count($posts) < 2 && count($peers) < 2) {
            return array('pages' => $pages, 'single' => null);
        }
        // Inline shell
        // references belong to the source documents, including their wrappers.
        // Keep the entire article in post-content rather than hoisting those
        // references (or splitting their authored ancestor context).
        foreach ($parts as $part) {
            if ('inline_shared_shell' !== ($part['placement']['kind'] ?? null)) continue;
            foreach ($posts as $post) {
                if (str_contains($post['canonical_block_markup'], '"slug":"' . $part['slug'] . '"')) {
                    return array('pages' => $pages, 'single' => null);
                }
            }
        }
        // A singleton layout may still have a proven article boundary among
        // its peers. Keep its own template rather than copying optional chrome
        // that cannot render empty for this post.
        $evidence = $layout ?? (count($posts) < 2 ? $peers : $posts);
        $shared = $this->sharedIdentities($evidence);
        $this->relatedSectionProjections = array();
        $this->peerSections = array();
        // Only promote a common lead-image slot when every post owns one
        // ahead of its body, and the asset actually varies between posts.
        $documents = array();
        $leadImages = array();
        foreach ($posts as $postIndex => $post) {
            $route = (string) ($post['route']['path'] ?? '');
            $documents[$postIndex] = $this->transformDocument($post['canonical_block_markup'], $post, $route, $shared, null, $evidence);
            $retained = $documents[$postIndex]['retained'];
            // The body the source marks outranks the leaves that vary: a slot
            // that starts earlier would stand inside other chrome (a share
            // menu) and hold the rest of the page. Such an article is cut
            // around its marked body instead.
            if (!$this->uniformTemplate && array() !== $retained && 1 === count($marked = self::markedBodies(new BlockMarkupIndex($post['canonical_block_markup']))) && $retained[0]['offset'] < $marked[0]['offset']) {
                return array('pages' => $pages, 'single' => null);
            }
            if (count($retained) < 2) continue;
            $lead = $retained[0];
            $image = PostBlocks::leadImage(substr($post['canonical_block_markup'], $lead['offset'], $lead['length']));
            if (null !== $image) $leadImages[$postIndex] = $image;
        }
        // Prefer the depth-bounded encoding regardless of source post order.
        // Equivalent native wrapper chains compare equal, but must not replace
        // a folded template required by a deeper member's content.
        // For mixed captures, break depth ties in favor of compiled classes.
        // The classed template also keeps the authored classes for uncovered posts.
        uasort($documents, function (array $a, array $b): int {
            $depth = preg_match_all('~<!-- wp:[a-z0-9-]+/layout-shell ~', $b['template']) <=> preg_match_all('~<!-- wp:[a-z0-9-]+/layout-shell ~', $a['template']);
            if (0 !== $depth || !$this->ruleMatchBlind) return $depth;
            return substr_count($b['template'], BoxTree::RULE_MATCH_CLASS_PREFIX) <=> substr_count($a['template'], BoxTree::RULE_MATCH_CLASS_PREFIX);
        });
        // A post's related term scope is part of its template: posts whose
        // queries differ cannot share one single template, whatever their
        // other markup. Name each scope's posts so each gets its own.
        $scopes = array();
        foreach ($posts as $postIndex => $post) {
            $rendered = $this->renderedRelatedScopes[$post['source_path'] ?? ''] ?? array();
            ksort($rendered);
            $scopes[array() === $rendered ? '' : json_encode($rendered)][] = $indexes[$postIndex];
        }
        if (count($scopes) > 1 && !$this->uniformTemplate) return array('pages' => $pages, 'single' => null, 'split' => $scopes);
        $promoteLead = count($leadImages) === count($posts) && count(array_unique(array_map(PostBlocks::imageIdentity(...), $leadImages))) > 1;
        $single = null;
        $postTemplates = array();
        $singleHasTitle = false;
        $singleHasTerms = false;
        $singleMenus = array();
        $bodies = array();
        $postMeta = array();
        $featuredImages = array();
        foreach ($documents as $postIndex => $transformed) {
            $post = $posts[$postIndex];
            $route = is_string($post['route']['path'] ?? null) ? $post['route']['path'] : '';
            if ($promoteLead) {
                $transformed = $this->transformDocument($post['canonical_block_markup'], $post, $route, $shared, $transformed['retained'][0]['offset'], $posts);
            }
            if ((!$transformed['title'] && !$this->hasDeclaredEmptyTitle($post)) || ('post' === $this->articleType && !$transformed['date'] && !$transformed['shared']) || '' === trim($transformed['body']) || 1 !== substr_count($transformed['template'], '<!-- wp:post-content')) {
                return array('pages' => $pages, 'single' => null);
            }
            // Factoring must not change the order the article reads in.
            if (!empty($transformed['reordered'])) return array('pages' => $pages, 'single' => null);
            // One slot cannot hold the bodies of several device copies: it
            // renders only where its own copy shows. Each copy is cut in place.
            if ($this->joinsDeviceCopies($post, $transformed['retained'])) return array('pages' => $pages, 'single' => null);
            // A runtime entity binding anchors one exact block of the document
            // its declaration still owns. Factoring keeps only post-content
            // there, so when an anchored region would move into the single
            // template the complete articles stay page-owned rather than
            // strand the binding on a source path that no longer renders it.
            if ($this->factoringStrandsBindings($post, $transformed['retained'], $runtimeDeclarations, $runtimeEntityRecords)) {
                return array('pages' => $pages, 'single' => null);
            }
            // Each post's own template keeps its literal values (a hero image),
            // which a merged section design moves back into its content.
            $postTemplates[$indexes[$postIndex]] = preg_replace_callback('/<!-- wp:([a-z0-9\/-]+) (\{.*?\})(\s*\/?)-->/s', static function (array $match) use ($posts): string {
                $attrs = json_decode($match[2], true);
                if (!is_array($attrs)) return $match[0];
                foreach ($posts as $peer) if (($attrs['metadata']['name'] ?? null) === ($peer['title'] ?? null)) unset($attrs['metadata']['name']);
                // A trail ending at the viewed post is recorded on that post and
                // rebuilt from it. One post's crumbs (its category) are not
                // the template's, and would split posts by category.
                $trail = $attrs['metadata']['blocksEngineBreadcrumbTrail'] ?? array();
                if ('breadcrumbs' === $match[1] && empty($attrs['metadata']['blocksEngineCommerceBreadcrumb']) && array() !== $trail && '' === ($trail[array_key_last($trail)]['label'] ?? null)) {
                    unset($attrs['metadata']['blocksEngineBreadcrumbTrail']);
                    if (array() === $attrs['metadata']) unset($attrs['metadata']);
                }
                return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . ($match[3] ?? '') . '-->';
            }, $this->listings->replaceArchives($transformed['template'], $posts)) ?? $transformed['template'];
            $hasTerms = str_contains($transformed['template'], '<!-- wp:post-terms ');
            if (null === $single || (!$singleHasTitle && $transformed['title']) || (!$singleHasTerms && $hasTerms && $singleHasTitle === $transformed['title'])) {
                $singleHasTitle = $transformed['title'];
                $singleHasTerms = $hasTerms;
                $single = $postTemplates[$indexes[$postIndex]];
                $singleMenus = NavigationEntityProjection::renderedMenus($single);
            }
            // After factoring, a post renders only the single template and its
            // body. Every menu the post rendered before must still be rendered
            // by one of them; otherwise it would be lost (and its entity left
            // with no reference), so the articles stay page-owned.
            $keptMenus = $singleMenus + NavigationEntityProjection::renderedMenus($transformed['body']);
            if (array() !== array_diff_key(NavigationEntityProjection::renderedMenus($post['canonical_block_markup']), $keptMenus)) {
                return array('pages' => $pages, 'single' => null);
            }
            $bodies[$indexes[$postIndex]] = $transformed['body'];
            if (null !== ($transformed['featured'] ?? null)) $featuredImages[$indexes[$postIndex]] = $transformed['featured'];
            foreach ($transformed['fields'] ?? array() as $source => $values) $postMeta[$source] = ($postMeta[$source] ?? array()) + $values;
        }
        // Commit fields only once the whole group can be factored. Related
        // cards can own fields on posts outside this layout group.
        foreach ($postMeta as $source => $values) $this->projectedFields[$source] = ($this->projectedFields[$source] ?? array()) + $values;
        foreach ($this->relatedSectionProjections as $projection) {
            foreach ($projection['featured_images'] ?? array() as $source => $image) $this->projectedFeaturedImages[$source] = $image;
        }
        foreach ($bodies as $index => $body) {
            $pages[$index]['canonical_block_markup'] = $body;
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($body);
            if (isset($postMeta[$pages[$index]['source_path']])) $pages[$index]['metadata']['post_meta'] = ($pages[$index]['metadata']['post_meta'] ?? array()) + $postMeta[$pages[$index]['source_path']];
            if ($promoteLead) $pages[$index]['metadata']['featured_image'] = $leadImages[array_search($index, $indexes, true)];
            elseif (isset($featuredImages[$index])) $pages[$index]['metadata']['featured_image'] = $featuredImages[$index];
        }
        // A post's own template differs where it renders its own literal
        // values (a hero image). Per-post evidence in block metadata and post
        // blocks (a title an untitled post lacks) render from the post itself,
        // so a post whose only differences are those renders the shared one.
        $rendered = fn(string $markup): string => $this->ruleMatchNeutral(preg_replace_callback('/<!-- wp:([a-z0-9\/-]+) (\{.*?\})(\s*\/?)-->/s', static function (array $match): string {
            $attrs = json_decode($match[2], true);
            if (!is_array($attrs)) return $match[0];
            unset($attrs['metadata']);
            return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . $match[3] . '-->';
        }, preg_replace('/<!-- wp:post-(?!content\b)[a-z-]+(?:\s+\{.*?\})?\s*\/-->/s', '', $this->labelRows->withoutBoxes($markup)) ?? $markup) ?? $markup);
        $leads = array_filter(array_map(static fn(string $template): ?array => PostBlocks::leadSlot($template)['attrs'] ?? null, $postTemplates), is_array(...));
        foreach ($postTemplates as $index => $template) {
            if ($rendered($template) === $rendered((string) $single)) $postTemplates[$index] = $single;
        }
        return array('pages' => $pages, 'single' => $single, 'post_templates' => $postTemplates, 'leads' => $leads);
    }

    /**
     * Whether a post's body was gathered from more than one device copy of its article.
     *
     * @param array<string,mixed> $post
     * @param array<int,array{offset:int,length:int}> $retained
     */
    private function joinsDeviceCopies(array $post, array $retained): bool
    {
        if (count($retained) < 2) return false;
        $copies = PostDeviceDocuments::articleCopies(new BlockMarkupIndex($post['canonical_block_markup']), static fn(string $slice): bool => self::headingMatchesPostTitle($slice, $post));
        $held = array_filter($copies, static fn(array $copy): bool => array() !== array_filter($retained, static fn(array $range): bool => $range['offset'] < $copy['offset'] + $copy['length'] && $copy['offset'] < $range['offset'] + $range['length']));
        return count($held) > 1;
    }

    /**
     * Whether factoring this post's article chrome would move a runtime entity
     * binding's anchored region out of the document its declaration owns. The
     * body keeps only the retained post-content ranges, so a bound region that
     * survives in none of them would strand.
     *
     * @param array<string,mixed> $post
     * @param array<int,array{offset:int,length:int}> $retained
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     */
    private function factoringStrandsBindings(array $post, array $retained, array $declarations, array $records): bool
    {
        $ranges = self::postBoundBlockRanges($declarations, $records, $post);
        if (array() === $ranges) return false;
        foreach ($ranges as $range) {
            foreach ($retained as $kept) {
                if ($kept['offset'] <= $range['offset'] && $range['offset'] + $range['length'] <= $kept['offset'] + $kept['length']) continue 2;
            }
            return true;
        }
        return false;
    }

    /**
     * Byte ranges of a post's blocks that runtime entity bindings anchor on.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @param array<string,mixed> $post
     * @return list<array{offset:int,length:int}>
     */
    public static function postBoundBlockRanges(array $declarations, array $records, array $post): array
    {
        $markup = (string) ($post['canonical_block_markup'] ?? '');
        if (array() === $declarations) return array();
        $documentIndex = new BlockMarkupIndex($markup);
        $ranges = array();
        foreach ($declarations as $declaration) {
            $payload = $declaration['payload'] ?? array();
            $entities = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null)
                ? RuntimeEntityManifest::resolve($payload, $records)
                : (ArrayField::array($payload, 'entities'));
            foreach ($entities as $entity) foreach (is_array($entity) ? ($entity['bindings'] ?? array()) : array() as $binding) {
                if (($binding['source_path'] ?? null) !== ($post['source_path'] ?? null)) continue;
                $search = $binding['search_block_markup'] ?? null;
                if (!is_string($search) || '' === $search) continue;
                $position = $binding['position'] ?? null;
                if (BindingAnchors::positionMatches($position, $documentIndex, $search)) { $ranges[] = array('offset' => $position['offset'], 'length' => $position['length']); continue; }
                // A manifest record keeps the position it was compiled with, which
                // page canonicalization can shift; protect every block it may name.
                for ($offset = strpos($markup, $search); false !== $offset; $offset = strpos($markup, $search, $offset + strlen($search))) $ranges[] = array('offset' => $offset, 'length' => strlen($search));
            }
        }
        return $ranges;
    }

    private function sharedIdentities(array $posts): array
    {
        // Every singleton layout proves its boundary against the same peers,
        // so the same evidence is asked for once per layout. The identities
        // depend only on each post's key, title and markup.
        $key = hash('xxh128', serialize(array_map(static fn(array $post): array => array((string) ($post['title'] ?? ''), hash('xxh128', $post['canonical_block_markup'])), $posts)));
        return $this->sharedIdentities[$key] ??= $this->collectSharedIdentities($posts);
    }

    /**
     * @param array<int,array<string,mixed>> $posts
     * @return array<string,true>
     */
    private function collectSharedIdentities(array $posts): array
    {
        // Identity normalization rewrites attributes and block comments, never
        // rendered text. A range whose text or URL values differ cannot be
        // shared chrome, so only ranges with common content are normalized:
        // that skips every container holding a post's own article.
        $indexes = array();
        $texts = null;
        foreach ($posts as $key => $post) {
            $indexes[$key] = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($post['canonical_block_markup']);
            $postTexts = array();
            foreach ($indexes[$key]->ranges() as $range) {
                $postTexts[self::chromeTextKey(substr($post['canonical_block_markup'], $range['offset'], $range['length']))] = true;
            }
            $texts = null === $texts ? $postTexts : array_intersect_key($texts, $postTexts);
        }
        $shared = null;
        $headings = array();
        foreach ($posts as $key => $post) {
            $identities = array();
            foreach ($indexes[$key]->ranges() as $range) {
                $slice = substr($post['canonical_block_markup'], $range['offset'], $range['length']);
                if ('heading' === PostBlocks::sourceBlockName($slice) && !self::headingMatchesPostTitle($slice, $post)) $headings[($this->chromeIdentity)($slice)][$key] = true;
                if (!isset($texts[self::chromeTextKey($slice)])) continue;
                $identity = ($this->chromeIdentity)($slice);
                if ('' !== $identity) {
                    $identities[$identity] = true;
                }
            }
            $shared = null === $shared ? $identities : array_intersect_key($shared, $identities);
        }
        // Optional sections can be absent on some posts; a repeated heading
        // still establishes their shared section identity.
        foreach ($headings as $identity => $owners) if (count($owners) >= 2) $shared[$identity] = true;
        return $shared ?? array();
    }

    /** URL-bearing subtrees are per-post unless their full identity is shared. */
    private function hasVaryingUrlAttributes(string $markup, array $shared): bool
    {
        return !isset($shared[($this->chromeIdentity)($markup)])
            && 1 === preg_match('/(?:\\s(?:' . self::URL_ATTRIBUTES . ')\\s*=|"(?:url|' . self::URL_ATTRIBUTES . ')"\\s*:)/i', $markup);
    }

    /** Rendered text and URL attributes, which must agree before chrome normalization. */
    private static function chromeTextKey(string $markup): string
    {
        $text = strip_tags(preg_replace('/<!--.*?-->/s', '', $markup) ?? $markup);
        preg_match_all('/\\s(?:' . self::URL_ATTRIBUTES . ')\\s*=\\s*(?:"[^"]*"|\'[^\']*\'|[^\\s>]+)|"(?:url|' . self::URL_ATTRIBUTES . ')"\\s*:\\s*"(?:\\\\.|[^"\\\\])*"/i', $markup, $urls);
        return hash('xxh128', trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? $text) . json_encode($urls[0]));
    }

    /**
     * Whether every varying leaf of a candidate body with text belongs to a
     * card for another post: its title, a short label or date beside it, and
     * no link but to that post.
     *
     * @param array{offset:int,length:int} $body
     * @param list<array{offset:int,length:int}> $varying
     * @param array<string,mixed> $post
     */
    private function holdsOnlyPeerCards(BlockMarkupIndex $index, array $body, array $varying, array $post): bool
    {
        $isCard = array();
        foreach ($varying as $leaf) {
            if ($leaf['offset'] < $body['offset'] || $leaf['offset'] + $leaf['length'] > $body['offset'] + $body['length']) continue;
            if ('' === ListingExcerptProjection::text(substr($index->markup, $leaf['offset'], $leaf['length']))) continue;
            for ($range = $leaf; null !== $range && $range['length'] <= $body['length']; $range = $index->parent($range)) {
                if ($isCard[$range['offset']] ??= $this->isPeerCard(substr($index->markup, $range['offset'], $range['length']), $post)) continue 2;
            }
            return false;
        }
        return true;
    }

    /** @param array<string,mixed> $post */
    private function isPeerCard(string $slice, array $post): bool
    {
        if (1 !== preg_match('/<a\b/i', $slice)) return false;
        // A site can print one title as "7pm" in one place and "7 PM" in another.
        $plain = static fn(string $text): string => mb_strtolower(preg_replace('/\s+/u', '', $text) ?? $text);
        $text = $plain(ListingExcerptProjection::text($slice));
        foreach ($this->allPosts as $peer) {
            $title = $plain((string) ($peer['title'] ?? ''));
            $route = (string) ($peer['route']['path'] ?? '');
            if ('' === $title || '' === $route || ($peer['source_path'] ?? null) === ($post['source_path'] ?? null)) continue;
            if (str_contains($text, $title) && strlen($text) <= strlen($title) + 60 && $this->listings->linksOnlyToRoute($slice, $route)) return true;
        }
        return false;
    }

    /**
     * Select the smallest post-title-following container owning the most varying
     * text. Only move the slot when every outside variation has a native home;
     * otherwise the original factoring retains all of the authored content.
     *
     * @return array{range:?array,slots:array<int,string>,fields:array}
     */
    private function bodySelection(BlockMarkupIndex $index, array $post, string $route, array $shared, array $posts, ?int $featuredOffset = null, bool $keepOutsideVariation = false, ?array $labelSlots = null): array
    {
        $fallback = array('range' => null, 'slots' => array(), 'fields' => array(), 'featured' => null);
        $titleEnd = $this->hasDeclaredEmptyTitle($post) ? 0 : null;
        $varying = array();
        $itemEnd = 0;
        $labelSlots ??= $this->labelRows->slots($index, $post);
        foreach ($index->ranges() as $range) {
            if ($range['offset'] < $itemEnd) continue;
            if (isset($labelSlots[$range['offset']])) {
                $itemEnd = $range['offset'] + $range['length'];
                continue;
            }
            $slice = substr($index->markup, $range['offset'], $range['length']);
            if (SelfExcludingChrome::isItem($slice)) $itemEnd = $range['offset'] + $range['length'];
            if ($range['offset'] < $itemEnd || array() !== $index->children($range)) continue;
            $kind = $this->classifyBlock($slice, $post, $route, $index);
            // Without a title, the publication date still anchors the article
            // start. Otherwise enclosing chrome can win by counting related
            // cards as body variation before their section is projected.
            // Listing self-links can also classify as titles; only the first
            // matching heading anchors a titled post's body.
            if ((null === $titleEnd && self::headingMatchesPostTitle($slice, $post)) || (0 === $titleEnd && 'date' === $kind && $this->hasDeclaredEmptyTitle($post))) $titleEnd = $range['offset'] + $range['length'];
            if ($range['offset'] === $featuredOffset) continue;
            if (isset($shared[($this->chromeIdentity)($slice)]) || (!$this->hasVaryingUrlAttributes($slice, $shared) && in_array($kind, array('title', 'date', 'comments', 'chrome', 'share', 'skip'), true))) continue;
            $varying[] = $range;
        }
        if (null === $titleEnd) return $fallback;
        $best = null;
        $bestCount = 0;
        foreach ($index->ranges() as $candidate) {
            if ($candidate['offset'] < $titleEnd || array() === $index->children($candidate)) continue;
            $count = 0;
            foreach ($varying as $leaf) {
                if ($leaf['offset'] < $candidate['offset'] || $leaf['offset'] + $leaf['length'] > $candidate['offset'] + $candidate['length']) continue;
                $slice = substr($index->markup, $leaf['offset'], $leaf['length']);
                // Unlinked media is article content; linked thumbnails belong
                // to cards/navigation and must not inflate the body count.
                if ('' !== ListingExcerptProjection::text($slice) || (in_array(PostBlocks::sourceBlockName($slice), array('image', 'gallery', 'video', 'audio', 'embed', 'media-text', 'cover'), true) && !preg_match('/<a\b[^>]*\bhref\s*=|"href"\s*:/i', $slice))) ++$count;
            }
            if ($count < 2 || $count < $bestCount) continue;
            if ($count > $bestCount || null === $best || $candidate['length'] < $best['length']) {
                $best = $candidate;
                $bestCount = $count;
            }
        }
        // Posts printing the same article vary only in the links to their
        // neighbours, which are chrome: the article then has no proven boundary.
        if (null === $best || $this->holdsOnlyPeerCards($index, $best, $varying, $post)) return $fallback;
        // Ties select the smallest wrapper. Keep authored empty siblings and
        // their enclosing body anchor with the body, not in shared chrome.
        while (true) {
            $parent = null;
            foreach ($index->ranges() as $candidate) {
                if ($candidate['offset'] < $titleEnd || $candidate['offset'] > $best['offset'] || $candidate['offset'] + $candidate['length'] < $best['offset'] + $best['length'] || $candidate['length'] <= $best['length']) continue;
                if (null === $parent || $candidate['length'] < $parent['length']) $parent = $candidate;
            }
            if (null === $parent) break;
            foreach ($index->ranges() as $sibling) {
                if ($sibling['offset'] < $parent['offset'] || $sibling['offset'] + $sibling['length'] > $parent['offset'] + $parent['length']) continue;
                // Inspect only blocks outside the chosen body, not ancestors.
                if ($sibling['offset'] < $best['offset'] + $best['length'] && $sibling['offset'] + $sibling['length'] > $best['offset']) continue;
                // An untagged post's empty tag row stands where a row does.
                if (isset($labelSlots[$sibling['offset']])) break 2;
                $slice = substr($index->markup, $sibling['offset'], $sibling['length']);
                if ('' !== ListingExcerptProjection::text($slice) || in_array(PostBlocks::sourceBlockName($slice), array('image', 'gallery', 'video', 'audio', 'embed', 'media-text', 'cover'), true) || preg_match('/<(?:img|video|iframe|picture|audio|svg|object|embed)\b/i', $slice)) break 2;
            }
            $best = $parent;
        }
        // A route template retains outside variation in place; it does not
        // need to bind each such leaf to share a layout with its peers.
        if ($keepOutsideVariation) return array('range' => $best, 'slots' => array(), 'fields' => array(), 'featured' => null);
        $slots = array();
        $fields = array();
        $featured = null;
        // Project corresponding related sections together, just like index cards.
        // This supplies the card classifier with variation across all posts.
        // A section is a container led by a shared heading.
        $sectionItems = function (\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $sectionIndex, array $owner, array $shared): ?array {
            $children = $sectionIndex->children($owner);
            if (count($children) < 2) return null;
            $heading = substr($sectionIndex->markup, $children[0]['offset'], $children[0]['length']);
            if ('heading' !== PostBlocks::sourceBlockName($heading) || !isset($shared[($this->chromeIdentity)($heading)])) return null;
            $items = array_slice($children, 1);
            $following = $items;
            // Follow wrapper chains, allowing textless carousel controls beside
            // the card list. Controls stay outside the replaced item range.
            // Stop at the list so a single li remains an item, not its contents.
            while (array() !== $following) {
                if (1 !== count($following)) {
                    $content = array_values(array_filter($following, static fn(array $child): bool => '' !== ListingExcerptProjection::text(substr($sectionIndex->markup, $child['offset'], $child['length']))));
                    if (1 !== count($content)) {
                        // Some native containers expose their cards directly,
                        // with the list wrapper carried in their saved HTML.
                        if (isset($slice) && 1 === preg_match('~^<!-- wp:[a-z0-9-]+/authored-carousel ~', ltrim($slice))) $items = $following;
                        break;
                    }
                    $following = $content;
                }
                $slice = substr($sectionIndex->markup, $following[0]['offset'], $following[0]['length']);
                $nested = $sectionIndex->children($following[0]);
                if ('list' === PostBlocks::sourceBlockName($slice) || in_array(PostBlocks::sourceAttributes($slice)['tagName'] ?? null, array('ul', 'ol'), true) || array() !== array_filter(PostBlocks::sourceAttributes($slice)['wrappers'] ?? array(), static fn(array $wrapper): bool => in_array($wrapper['tagName'] ?? null, array('ul', 'ol'), true))) {
                    if (array() !== $nested) $items = $nested;
                    break;
                }
                $following = $nested;
            }
            foreach ($items as $item) {
                if (str_contains(substr($sectionIndex->markup, $item['offset'], $item['length']), '"' . SelfExcludingChrome::MARKER . '":')) return null;
            }
            return array('heading' => ($this->chromeIdentity)($heading), 'items' => $items);
        };
        $sharedKey = hash('sha256', implode("\n", array_keys($shared)));
        $sections = array();
        foreach ($index->ranges() as $owner) {
            if ($owner['offset'] < $best['offset'] + $best['length']) continue;
            $section = $sectionItems($index, $owner, $shared);
            if (null !== $section) $sections[] = $section + array('owner' => $owner);
        }
        foreach ($sections as $section) {
            if (!array_key_exists($section['heading'], $this->relatedSectionProjections)) {
                $this->relatedSectionProjections[$section['heading']] = $this->relatedSectionProjection($section['heading'], $sectionItems, $posts, $shared, $sharedKey);
            }
            $projection = $this->relatedSectionProjections[$section['heading']];
            if (null === $projection) continue;
            $items = $section['items'];
            $start = $items[0]['offset'];
            $end = $items[count($items) - 1]['offset'] + $items[count($items) - 1]['length'];
            $slots[$section['owner']['offset']] = substr($index->markup, $section['owner']['offset'], $start - $section['owner']['offset']) . $this->relatedQuery($section['heading'], $post, count($items), $projection['template']) . substr($index->markup, $end, $section['owner']['offset'] + $section['owner']['length'] - $end);
            $this->listings->registerQueryContainer($slots[$section['owner']['offset']]);
            foreach ($projection['fields'] as $source => $values) $fields[$source] = ($fields[$source] ?? array()) + $values;
        }
        // A textless counterpart of a proven related section is its empty
        // loading state, not a second article body. Use the same query slot.
        // Each candidate's class is read once, not once per peer section.
        $emptyClasses = array();
        foreach ($posts as $peer) {
            $peerSections = $this->peerSections($peer['canonical_block_markup'], $shared, $sharedKey, $sectionItems);
            $peerIndex = $peerSections['index'];
            foreach ($peerSections['sections'] as ['owner' => $owner, 'section' => $section]) {
                if (!array_key_exists($section['heading'], $this->relatedSectionProjections)) $this->relatedSectionProjections[$section['heading']] = $this->relatedSectionProjection($section['heading'], $sectionItems, $posts, $shared, $sharedKey);
                $projection = $this->relatedSectionProjections[$section['heading']];
                if (null === $projection) continue;
                $slice = substr($peerIndex->markup, $owner['offset'], $owner['length']);
                $class = PostBlocks::sourceAttributes($slice)['className'] ?? '';
                $class = preg_replace('/\s*be-inline-geometry-[\w-]+/', '', $class);
                if ('' === $class) continue;
                foreach ($index->ranges() as $candidate) {
                    if ($candidate['offset'] < $best['offset'] + $best['length'] || isset($slots[$candidate['offset']])) continue;
                    $empty = substr($index->markup, $candidate['offset'], $candidate['length']);
                    $emptyClass = $emptyClasses[$candidate['offset']] ??= preg_replace('/\s*be-inline-geometry-[\w-]+/', '', PostBlocks::sourceAttributes($empty)['className'] ?? '');
                    if ($class !== $emptyClass || '' !== ListingExcerptProjection::text($empty)) continue;
                    $items = $section['items'];
                    $start = $items[0]['offset'] - $owner['offset'];
                    $last = $items[array_key_last($items)];
                    $end = $last['offset'] + $last['length'] - $owner['offset'];
                    $slots[$candidate['offset']] = substr($slice, 0, $start) . $this->relatedQuery($section['heading'], $post, count($items), $projection['template']) . substr($slice, $end);
                    $this->listings->registerQueryContainer($slots[$candidate['offset']]);
                }
            }
        }
        foreach ($varying as $leaf) {
            if ($leaf['offset'] >= $best['offset'] && $leaf['offset'] < $best['offset'] + $best['length']) continue;
            foreach ($slots as $offset => $unused) {
                // An enclosing related section already owns this leaf.
                foreach ($index->ranges() as $owner) if ($owner['offset'] === $offset && $leaf['offset'] >= $offset && $leaf['offset'] < $offset + $owner['length']) continue 3;
            }
            $slice = substr($index->markup, $leaf['offset'], $leaf['length']);
            // A breadcrumb can repeat the headline without being the article
            // title or body. Preserve its list item in the template instead of
            // abandoning the heading-anchored body selection for this variation.
            if ('list-item' === PostBlocks::sourceBlockName($slice) && !preg_match('/<a\b/i', $slice) && ListingExcerptProjection::text($slice) === ($post['title'] ?? null)) {
                for ($parent = $index->parent($leaf); null !== $parent; $parent = $index->parent($parent)) {
                    $owner = substr($index->markup, $parent['offset'], $parent['length']);
                    if ('nav' === (PostBlocks::sourceAttributes($owner)['tagName'] ?? null)) {
                        $attrs = PostBlocks::sourceAttributes($slice);
                        $attrs['metadata']['bindings']['content'] = array('source' => 'core/post-data', 'args' => array('field' => 'title'));
                        $bound = preg_replace_callback('/^(<!-- wp:list-item)(?:\s+\{.*?\})?\s*-->/', static fn (array $match): string => $match[1] . ' ' . BlockAttributes::encode($attrs) . ' -->', $slice) ?? $slice;
                        $slots[$leaf['offset']] = preg_replace('/(<li\b[^>]*>).*?(<\/li>)/s', '$1$2', $bound) ?? $bound;
                        continue 2;
                    }
                }
            }
            if (null !== ($author = $this->authorBylines($index, $post)[$leaf['offset']] ?? null)) {
                $slots[$leaf['offset']] = $author;
                continue;
            }
            // A date linked to its own post (Blogger's timestamp permalink)
            // varies only by that post's URL and date: post-date renders both.
            if ('date' === $this->classifyBlock($slice, $post, $route, $index) && $this->listings->linksOnlyToRoute($slice, $route)) {
                $slots[$leaf['offset']] = $this->bylineDate($slice, $post);
                continue;
            }
            if ('paragraph' === PostBlocks::sourceBlockName($slice)) {
                // Slot identity is structural, never a byte offset or source text.
                $path = array();
                $node = $leaf;
                do {
                    $parent = $index->parent($node);
                    $siblings = null === $parent ? $index->topLevel() : $index->children($parent);
                    $path[] = array_search($node, $siblings, true);
                    $node = $parent;
                } while (null !== $node);
                $key = 'blocks_engine_post_field_' . substr(hash('sha256', json_encode($path)), 0, 12);
                $fields[$post['source_path']][$key] = ListingFieldProjection::content(array($slice));
                $slots[$leaf['offset']] = ListingFieldProjection::paragraph($slice, PostBlocks::sourceAttributes($slice), $key, '');
                continue;
            }
            // A varying lead image ahead of the body is the post's featured image.
            if ($leaf['offset'] < $best['offset'] && null === $featured && 'image' === PostBlocks::sourceBlockName($slice) && null !== ($image = PostBlocks::leadImage($slice))) {
                $featured = $image;
                $slots[$leaf['offset']] = PostBlocks::featuredImage($slice, 1 === preg_match('/<a\b/i', $slice));
                continue;
            }
            $this->orderRetained[$post['source_path']] = array('code' => 'wordpress_site_plan_post_chrome_order_retained', 'source_path' => $post['source_path'], 'message' => 'Outside body variation has no native slot; retained original post-content placement to avoid dropping content.');
            return $fallback;
        }
        return array('range' => $best, 'slots' => $slots, 'fields' => $fields, 'featured' => $featured);
    }

    /**
     * A related section's query for one post: scoped to the post's term when
     * the group's cards prove one, else the latest posts it listed.
     *
     * A post that lists no cards (a hidden loading state filled from a
     * peer's section) is outside the membership proof. It renders the
     * smallest proven term it belongs to, so it keeps the same query, and so
     * the same layout, as its term peers. A post in no proven term keeps the
     * latest posts.
     */
    private function relatedQuery(string $heading, array $post, int $count, string $template): string
    {
        $scopes = $this->relatedTermScopes[$heading] ?? null;
        $source = $post['source_path'] ?? '';
        $scope = $scopes[$source] ?? null;
        if (null === $scope && null !== $scopes) {
            $size = null;
            foreach ($scopes as $candidate) {
                foreach ($this->taxonomyEntities as $term) {
                    if (($term['taxonomy'] ?? null) !== $candidate['taxonomy'] || ($term['slug'] ?? null) !== $candidate['slug']) continue;
                    $members = $term['membership_source_paths'] ?? array();
                    if (!in_array($source, $members, true) || (null !== $size && count($members) >= $size)) continue;
                    $scope = $candidate;
                    $size = count($members);
                }
            }
        }
        $this->renderedRelatedScopes[$source][$heading] = $scope;
        return null === $scope ? PostBlocks::query($count, $template, excludeCurrent: $this->omitsCurrentPost[$heading] ?? false) : PostBlocks::query($scope['per_page'], $template, relatedTerm: $scope);
    }

    /**
     * Project a related section across every post in the group: the items
     * each post lists under the shared heading become one listing whose
     * cards yield the section's query template and per-post fields.
     *
     * @param array<int,array<string,mixed>> $posts
     * @param array<string,true> $shared
     * @return array{template:string,fields:array<string,array<string,mixed>>,featured_images:array<string,array<string,mixed>>}|null
     */
    private function relatedSectionProjection(string $heading, callable $sectionItems, array $posts, array $shared, string $sharedKey): ?array
    {
        $cardMarkup = '';
        $seen = array();
        // Each post's card keys in order, and the card markup offset of each key.
        $keysByPost = array();
        $keyOffsets = array();
        foreach ($posts as $peer) {
            $peerSections = $this->peerSections($peer['canonical_block_markup'], $shared, $sharedKey, $sectionItems);
            $peerIndex = $peerSections['index'];
            foreach ($peerSections['sections'] as ['section' => $peerSection]) {
                if ($heading !== $peerSection['heading']) continue;
                foreach ($peerSection['items'] as $child) {
                    $slice = substr($peerIndex->markup, $child['offset'], $child['length']);
                    // Runtime slider classes and geometry vary by position;
                    // repeated linked routes are still the same card evidence.
                    $key = $this->listings->cardRouteIdentity($slice);
                    if (is_string($peer['source_path'] ?? null)) $keysByPost[$peer['source_path']][] = $key;
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                    $keyOffsets[strlen($cardMarkup)] = $key;
                    $cardMarkup .= $slice;
                }
                break;
            }
        }
        $cardIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($cardMarkup);
        $cards = $this->listings->cardRanges($cardIndex, $this->allPosts, 1);
        if (null === $cards) return null;
        // Never replace a whole section if some authored child has no card
        // projection. Let the normal fallback retain its source order.
        foreach ($cardIndex->topLevel() as $child) {
            foreach ($cards as $card) {
                if ($child['offset'] >= $card['offset'] && $child['offset'] + $child['length'] <= $card['offset'] + $card['length']) continue 2;
            }
            return null;
        }
        $cardFields = array();
        $bound = array();
        $cardDates = ListingQueryLoops::cardDates($cardIndex, $cards);
        foreach ($cards as $card) {
            $ordinal = 0;
            foreach ($cardIndex->ranges() as $range) {
                if ($range['offset'] < $card['offset'] || $range['offset'] + $range['length'] > $card['offset'] + $card['length']) continue;
                $slice = substr($cardMarkup, $range['offset'], $range['length']);
                if ('paragraph' !== PostBlocks::sourceBlockName($slice)) continue;
                $kind = $this->listings->classifyCardBlock($slice, $card['post'], $card['route'], $cardIndex);
                if ('title' === $kind || $this->listings->isLinkedCardTitle($cardMarkup, $card, $range['offset'])) continue;
                // Each related post's own date renders through post-date.
                if ('date' === $kind) {
                    $bound[$range['offset']] = PostBlocks::date($slice, format: $cardDates->format($slice), post: $card['post']);
                    continue;
                }
                $key = 'blocks_engine_post_field_' . substr(hash('sha256', $heading . ':' . $ordinal++), 0, 12);
                $cardFields[$card['post']['source_path']][$key] = ListingFieldProjection::content(array($slice));
                $bound[$range['offset']] = ListingFieldProjection::paragraph($slice, PostBlocks::sourceAttributes($slice), $key, '');
            }
        }
        $template = $this->listings->cardTemplate($cardIndex, $cards, $cardFields, $bound);
        if (null === $template) return null;
        if (!array_key_exists($heading, $this->relatedTermScopes)) {
            $sourceByKey = array();
            foreach ($cards as $card) {
                $owner = null;
                foreach ($keyOffsets as $offset => $key) if ($offset <= $card['offset']) $owner = $key;
                if (null !== $owner) $sourceByKey[$owner] = $card['post']['source_path'] ?? null;
            }
            $cardsByPost = array_map(static fn(array $keys): array => array_map(static fn(string $key): ?string => $sourceByKey[$key] ?? null, $keys), $keysByPost);
            // Listed by its peers but never by itself: the list omits its own post.
            $listed = array_intersect_key($cardsByPost, array_flip(array_filter(array_merge(...array_values($cardsByPost)))));
            $this->omitsCurrentPost[$heading] = array() !== $listed && !array_filter($listed, static fn(array $cards, string $source): bool => in_array($source, $cards, true), ARRAY_FILTER_USE_BOTH);
            $this->relatedTermScopes[$heading] = ListingQueryLoops::relatedTermScopes($cardsByPost, $this->allPosts, $this->taxonomyEntities, $this->uniformTemplate);
        }
        $featuredImages = array();
        if (str_contains($template, '<!-- wp:post-featured-image')) {
            foreach ($cards as $card) {
                $markup = substr($cardMarkup, $card['offset'], $card['length']);
                $image = $this->listings->cardFeaturedImage($markup, $card['post'], $card['route']);
                if (null !== $image) $featuredImages[$card['post']['source_path']] = $image;
            }
        }
        return array('template' => $template, 'fields' => $cardFields, 'featured_images' => $featuredImages);
    }

    /**
     * A post's related sections in document order, with the index they
     * address. Pure in the markup and shared identities, so cached per group.
     *
     * @param array<string,true> $shared
     * @return array{index:\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex,sections:list<array{owner:array{offset:int,length:int},section:array{heading:string,items:list<array{offset:int,length:int}>}}>}
     */
    private function peerSections(string $markup, array $shared, string $sharedKey, callable $sectionItems): array
    {
        // PHP caches the hash on the string itself, so reuse the raw markup key.
        if (!isset($this->peerSections[$sharedKey][$markup])) {
            $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
            $sections = array();
            foreach ($index->ranges() as $owner) {
                $section = $sectionItems($index, $owner, $shared);
                if (null !== $section) $sections[] = array('owner' => $owner, 'section' => $section);
            }
            $this->peerSections[$sharedKey][$markup] = array('index' => $index, 'sections' => $sections);
        }
        return $this->peerSections[$sharedKey][$markup];
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,true> $shared
     * @return array{template:string,body:string,title:bool,date:bool,shared:bool,content:bool,retained:array<int,array{offset:int,length:int}>}
     */
    private function transformDocument(string $markup, array $post, string $route, array $shared, ?int $featuredOffset = null, array $posts = array()): array
    {
        unset($this->orderRetained[$post['source_path']], $this->renderedRelatedScopes[$post['source_path'] ?? '']);
        $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
        $postIndex = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex((string) ($post['canonical_block_markup'] ?? ''));
        $top = $index->topLevel();
        if (array() === $top) {
            return array('template' => '', 'body' => '', 'title' => false, 'date' => false, 'shared' => false, 'content' => false, 'retained' => array());
        }
        // A content-only main landmark is stronger evidence than varying
        // media leaves. Materialized SVG attachment identities are route-local,
        // and must never turn header logos or metadata icons into body slots.
        $contentRange = null;
        foreach ($index->ranges() as $candidate) {
            $slice = substr($markup, $candidate['offset'], $candidate['length']);
            $attrs = PostBlocks::sourceAttributes($slice);
            // An explicitly untitled post cannot prove that this landmark
            // excludes article metadata and surrounding layout by title absence.
            if ($this->hasDeclaredEmptyTitle($post) || 'main' !== ($attrs['tagName'] ?? null) || array() === $index->children($candidate)) continue;
            $hasTitle = false;
            foreach ($index->ranges() as $descendant) {
                if ($descendant['offset'] < $candidate['offset'] || $descendant['offset'] + $descendant['length'] > $candidate['offset'] + $candidate['length']) continue;
                if (self::headingMatchesPostTitle(substr($markup, $descendant['offset'], $descendant['length']), $post)) { $hasTitle = true; break; }
            }
            if ($hasTitle) continue;
            if (null !== $contentRange) { $contentRange = null; break; }
            $contentRange = $candidate;
        }
        $labelSlots = $this->labelRows->slots($index, $post);
        $slots = array();
        $fields = array();
        $featured = null;
        if (null === $contentRange) {
            $selection = $this->bodySelection($index, $post, $route, $shared, $posts, $featuredOffset, labelSlots: $labelSlots);
            $contentRange = $selection['range'];
            $slots = $selection['slots'];
            $fields = $selection['fields'];
            $featured = $selection['featured'];
        }
        $slots = $labelSlots + $slots;
        $template = '';
        $body = '';
        $title = false;
        $date = false;
        $sharedChrome = false;
        $content = false;
        $reordered = false;
        $retained = array();
        $cursor = 0;
        $previousContent = false;
        foreach ($top as $range) {
            if ($range['offset'] > $cursor) {
                $template .= substr($markup, $cursor, $range['offset'] - $cursor);
            }
            $transformed = $this->transformRange($index, $postIndex, $range, $post, $route, $shared, false, $featuredOffset, $contentRange, $slots);
            // A post whose article became its template frame holds that
            // article's children: the frame is the body boundary. As inside
            // a container, content right after the placed slot joins it.
            if ($this->framedContent && $transformed['content'] && $previousContent) {
                $body .= substr($markup, $range['offset'], $range['length']);
                $retained[] = array('offset' => $range['offset'], 'length' => $range['length']);
                $cursor = $range['offset'] + $range['length'];
                continue;
            }
            $previousContent = $transformed['content'] && '<!-- wp:post-content /-->' === $transformed['template'];
            $template .= $transformed['template'];
            $body .= $transformed['body'];
            $title = $title || $transformed['title'];
            $date = $date || $transformed['date'];
            $sharedChrome = $sharedChrome || $transformed['shared'];
            $content = $content || $transformed['content'];
            $reordered = $reordered || !empty($transformed['reordered']);
            $retained = array_merge($retained, $transformed['retained']);
            $cursor = $range['offset'] + $range['length'];
        }
        if ($cursor < strlen($markup)) {
            $template .= substr($markup, $cursor);
        }
        return array('template' => $template, 'body' => $body, 'title' => $title, 'date' => $date, 'shared' => $sharedChrome, 'content' => $content, 'retained' => $retained, 'fields' => $fields, 'featured' => $featured, 'reordered' => $reordered);
    }

    /**
     * @param array{offset:int,length:int} $range
     * @param array<string,mixed> $post
     * @param array<string,true> $shared
     * @return array{template:string,body:string,title:bool,date:bool,shared:bool,content:bool,retained:array<int,array{offset:int,length:int}>}
     */
    private function transformRange(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $postIndex, array $range, array $post, string $route, array $shared, bool $dateContext = false, ?int $featuredOffset = null, ?array $contentRange = null, array $slots = array()): array
    {
        $markup = $index->markup;
        $slice = substr($markup, $range['offset'], $range['length']);
        $empty = array('template' => $slice, 'body' => '', 'title' => false, 'date' => false, 'shared' => false, 'content' => false, 'retained' => array());
        // A byline is shared by every post of one author, yet renders each
        // post's own author.
        if (null !== ($author = $this->authorBylines($index, $post)[$range['offset']] ?? null)) {
            return array_replace($empty, array('template' => $author, 'date' => str_contains($author, '<!-- wp:post-date ')));
        }
        if (isset($slots[$range['offset']])) {
            $empty['template'] = $slots[$range['offset']];
            return $empty;
        }
        if (null !== $contentRange && $range === $contentRange) {
            // An id names one post's element. A shared template would repeat
            // it on every post, so an anchored container moves with its body.
            if (isset(PostBlocks::sourceAttributes($slice)['anchor'])) {
                return array('template' => '<!-- wp:post-content /-->', 'body' => $slice, 'title' => false, 'date' => false, 'shared' => false, 'content' => true, 'retained' => array(array('offset' => $range['offset'], 'length' => $range['length'])));
            }
            $children = $index->children($range);
            $start = $children[0]['offset'];
            $last = $children[count($children) - 1];
            $length = $last['offset'] + $last['length'] - $start;
            return array('template' => substr_replace($slice, '<!-- wp:post-content /-->', $start - $range['offset'], $length), 'body' => substr($markup, $start, $length), 'title' => false, 'date' => false, 'shared' => false, 'content' => true, 'retained' => array(array('offset' => $start, 'length' => $length)));
        }
        if ($range['offset'] === $featuredOffset) {
            $empty['template'] = PostBlocks::featuredImage($slice, 1 === preg_match('/<a\b/i', $slice));
            return $empty;
        }
        $attrs = PostBlocks::sourceAttributes($slice);
        $className = (string) ($attrs['className'] ?? '');
        $anchor = (string) ($attrs['anchor'] ?? '');
        $varyingUrls = $this->hasVaryingUrlAttributes($slice, $shared);
        if (!$varyingUrls && (preg_match('/\b(?:social|share-button|twitter-share)\b/', $className) || preg_match('/\bcomments?\b/i', $className) || preg_match('/comment/i', $anchor))) {
            return $empty;
        }
        if (SelfExcludingChrome::isItem($slice)) return array_replace($empty, array('shared' => true));
        $identity = ($this->chromeIdentity)($slice);
        // Shared markup is not proof of chrome ownership for media alone,
        // including serialized responsive media inside a shared wrapper: each
        // post may render the same image. A shared section that also carries
        // its own text or controls is chrome, media included.
        $mediaOnly = preg_match('/<(?:img|video|picture|audio)\b/i', str_replace('\\u003c', '<', $slice)) && '' === ListingExcerptProjection::text($slice);
        // Shared chrome that holds a byline still renders each post's author.
        if ('' !== $identity && isset($shared[$identity]) && !$mediaOnly && !$this->holdsPostTermsSlot($range, $slots) && !$this->holdsAuthorByline($index, $range, $post)) {
            return array('template' => $slice, 'body' => '', 'title' => false, 'date' => false, 'shared' => true, 'content' => false, 'retained' => array());
        }
        // A closed dialog opens on demand, so it can neither host the post
        // title nor place post-content: both would stay hidden with it. When
        // it varies by post it travels with the body, unplaced.
        if (self::isClosedDialogBlock($slice)) {
            return array('template' => '', 'body' => $slice, 'title' => false, 'date' => false, 'shared' => false, 'content' => false, 'retained' => array(array('offset' => $range['offset'], 'length' => $range['length'])));
        }
        $children = $index->children($range);
        if (array() === $children) {
            $kind = $this->classifyBlock($slice, $post, $route, $postIndex);
            if ($dateContext && PublicationDate::isPublication(ListingExcerptProjection::text($slice), $post)) {
                $kind = 'date';
            }
            if ('title' === $kind) {
                return array('template' => PostBlocks::title($slice), 'body' => '', 'title' => true, 'date' => false, 'shared' => false, 'content' => false, 'retained' => array());
            }
            if ('date' === $kind) {
                return array('template' => $this->bylineDate($slice, $post), 'body' => '', 'title' => false, 'date' => true, 'shared' => false, 'content' => false, 'retained' => array());
            }
            if (!$varyingUrls && ('comments' === $kind || 'chrome' === $kind || 'share' === $kind || 'skip' === $kind)) {
                return $empty;
            }
            if (null !== $contentRange) return $empty;
            return array('template' => '<!-- wp:post-content /-->', 'body' => $slice, 'title' => false, 'date' => false, 'shared' => false, 'content' => true, 'retained' => array(array('offset' => $range['offset'], 'length' => $range['length'])));
        }
        $foundTitle = false;
        $foundDate = false;
        $foundShared = false;
        $emittedContent = false;
        $titleAfterContent = false;
        $slotChild = 0;
        $reordered = false;
        $body = '';
        $retained = array();
        $replacements = array();
        // A date identity may belong to a shell rather than its bare text
        // leaf. Carry it only through single-content wrappers, retaining the
        // shell in the template instead of replacing it with the date block.
        $childDateContext = 1 === count($children)
            && ListingExcerptProjection::text($slice) === ListingExcerptProjection::text(substr($markup, $children[0]['offset'], $children[0]['length']))
            && ($dateContext || 'date' === $this->classifyBlock($slice, $post, $route, $postIndex));
        foreach ($children as $child) {
            $transformed = $this->transformRange($index, $postIndex, $child, $post, $route, $shared, $childDateContext, $featuredOffset, $contentRange, $slots);
            // Content after the title cannot join a slot placed before it:
            // the template would render the title after the whole body. Nor
            // can it join a slot that only links placed (a post's term
            // links): that is not the article body, and the joined content
            // would render inside the links' wrappers. It places a slot of
            // its own, which the single template rejects.
            if ($transformed['content'] && $emittedContent && !$titleAfterContent && !self::isLinksOnly($body)) {
                // Text the template prints between the slot and this content
                // would render after it all.
                foreach (array_slice($replacements, $slotChild + 1) as $between) {
                    $reordered = $reordered || '' !== ListingExcerptProjection::text($between['markup']);
                }
                // The subtree leaves the template, and with it any title or
                // date it placed: neither is found. Shared blocks inside it
                // leave too, so the body keeps the complete subtree.
                $body .= substr($markup, $child['offset'], $child['length']);
                $retained[] = array('offset' => $child['offset'], 'length' => $child['length']);
                $replacements[] = array('offset' => $child['offset'], 'length' => $child['length'], 'markup' => '');
                continue;
            }
            $foundShared = $foundShared || $transformed['shared'];
            $body .= $transformed['body'];
            $retained = array_merge($retained, $transformed['retained']);
            $titleAfterContent = $titleAfterContent || ($emittedContent && $transformed['title']);
            $foundTitle = $foundTitle || $transformed['title'];
            $foundDate = $foundDate || $transformed['date'];
            $reordered = $reordered || !empty($transformed['reordered']);
            if ($transformed['content']) {
                if (!$emittedContent) $slotChild = count($replacements);
                $emittedContent = true;
            }
            $replacements[] = array('offset' => $child['offset'], 'length' => $child['length'], 'markup' => $transformed['template']);
        }
        usort($replacements, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
        foreach ($replacements as $replacement) {
            $relative = $replacement['offset'] - $range['offset'];
            $slice = substr($slice, 0, $relative) . $replacement['markup'] . substr($slice, $relative + $replacement['length']);
        }
        return array('template' => $slice, 'body' => $body, 'title' => $foundTitle, 'date' => $foundDate, 'shared' => $foundShared, 'content' => $emittedContent, 'retained' => $retained, 'reordered' => $reordered);
    }

    /** Whether the markup has words, and every one is link text. */
    private static function isLinksOnly(string $markup): bool
    {
        return '' !== ListingExcerptProjection::text($markup) && '' === ListingExcerptProjection::text(preg_replace('/<a\b[^>]*>.*?<\/a>/is', '', $markup) ?? $markup);
    }

    /** @param array{offset:int,length:int} $range @param array<int,string> $slots */
    private function holdsPostTermsSlot(array $range, array $slots): bool
    {
        foreach ($slots as $offset => $slot) if ($offset > $range['offset'] && $offset < $range['offset'] + $range['length'] && str_contains($slot, '<!-- wp:post-terms ')) return true;
        return false;
    }

    /** @param array<int,array<string,mixed>> $pages */
    private function collectBylineDates(array $pages): void
    {
        $this->bylineDates = new PostBylineDates();
        foreach ($pages as $post) {
            if (!in_array($post['post_type'] ?? null, array('post', 'page'), true) || !isset($post['publication_timestamp']) || !empty($post['synthetic'])) continue;
            $index = new BlockMarkupIndex($post['canonical_block_markup']);
            $route = (string) ($post['route']['path'] ?? '');
            foreach ($index->ranges() as $range) {
                if (array() !== $index->children($range)) continue;
                $slice = substr($index->markup, $range['offset'], $range['length']);
                if (preg_match('/(?<!\d)\d{4}(?!\d)/', ListingExcerptProjection::text($slice)) && 'date' === $this->classifyBlock($slice, $post, $route, $index)) $this->bylineDates->observe($slice);
            }
        }
    }

    /** @param array<string,mixed> $post */
    private function bylineDate(string $slice, array $post, bool $linkToPost = false): string
    {
        return PostBlocks::date($slice, linkToPost: $linkToPost, format: $this->bylineDates->format($slice), post: $post);
    }

    /** @param array<string,mixed> $post */
    private function classifyBlock(string $slice, array $post, string $route, \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $postIndex): string
    {
        if (self::headingMatchesPostTitle($slice, $post)) {
            return 'title';
        }
        if (self::isCommentFormChrome($slice)) {
            return 'comments';
        }
        $kind = $this->listings->classifyCardBlock($slice, $post, $route, $postIndex);
        return 'skip' === $kind ? 'share' : $kind;
    }

    /** @param array{offset:int,length:int} $range */
    private function holdsAuthorByline(\Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex $index, array $range, array $post): bool
    {
        foreach (array_keys($this->authorBylines($index, $post)) as $offset) if ($offset >= $range['offset'] && $offset < $range['offset'] + $range['length']) return true;
        return false;
    }

    /**
     * The document's leaves that name the post's proven author, as the blocks
     * that render each post's own.
     *
     * @return array<int,string> Block markup by leaf offset.
     */
    private function authorBylines(BlockMarkupIndex $index, array $post): array
    {
        $source = (string) ($post['source_path'] ?? '');
        if (isset($this->authorBylines[$source][$index->markup])) return $this->authorBylines[$source][$index->markup];
        $bylines = array();
        foreach ($this->taxonomyEntities as $entity) {
            if ('author' !== ($entity['kind'] ?? null) || !in_array($source, $entity['membership_source_paths'] ?? array(), true)) continue;
            $name = (string) $entity['name'];
            if (preg_match('/\brel="[^"]*\bauthor\b/i', $index->markup)) foreach ($index->ranges() as $range) {
                $slice = substr($index->markup, $range['offset'], $range['length']);
                if (array() !== $index->children($range) || !preg_match('/\brel="[^"]*\bauthor\b/i', $slice) || !str_contains(ListingExcerptProjection::text($slice), $name)) continue;
                $candidate = $this->authorProfiles?->dynamic($slice, $entity['slug']) ?? $slice;
                if ($candidate !== ($author = PostBlocks::author($candidate))) $bylines[$range['offset']] = $author;
            }
            if (null !== $this->authorProfiles && AuthorProfileLinks::hasSourceReference($index->markup)) foreach ($index->ranges() as $range) {
                if (isset($bylines[$range['offset']]) || array() !== $index->children($range)) continue;
                $slice = substr($index->markup, $range['offset'], $range['length']);
                if (AuthorProfileLinks::hasSourceReference($slice) && '' === ListingExcerptProjection::text($slice) && $slice !== ($linked = $this->authorProfiles->dynamic($slice, $entity['slug']))) $bylines[$range['offset']] = $linked;
            }
            $bylines += self::unlinkedBylines($index, $post, $name);
            break;
        }
        return $this->authorBylines[$source][$index->markup] = $bylines;
    }

    /**
     * The post's own byline is the first to follow its title with no other
     * heading between: a later one belongs to a card or another section.
     *
     * @param array<string,mixed> $post
     * @return array<int,string> Block markup by leaf offset.
     */
    public static function unlinkedBylines(BlockMarkupIndex $index, array $post, string $name): array
    {
        $bylines = array();
        $open = false;
        foreach ($index->ranges() as $range) {
            $slice = substr($index->markup, $range['offset'], $range['length']);
            if (in_array(PostBlocks::sourceBlockName($slice), array('heading', 'post-title'), true)) $open = self::headingMatchesPostTitle($slice, $post);
            if (!$open || array() !== $index->children($range) || null === ($author = PostBlocks::unlinkedAuthor($slice, $name, $post))) continue;
            $bylines[$range['offset']] = $author;
            $open = false;
        }
        return $bylines;
    }

    /** @param array<string,mixed> $post */
    public static function headingMatchesPostTitle(string $slice, array $post): bool
    {
        $title = trim((string) ($post['title'] ?? ''));
        if ('' === $title || !in_array(PostBlocks::sourceBlockName($slice), array('heading', 'post-title'), true)) {
            return false;
        }
        $normalize = static fn(string $value): string => trim(preg_replace('/\s+/', ' ', str_replace("\xc2\xa0", ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
        return $normalize(strip_tags($slice)) === $normalize($title);
    }

    /** Whether a block renders a dialog that is hidden until opened. */
    private static function isClosedDialogBlock(string $slice): bool
    {
        if (!preg_match('/^\s*(<!--\s*wp:.*?-->)\s*(<(?!!)[^>]*>)/s', $slice, $match)) {
            return false;
        }
        $attributes = HtmlTagScanner::attributes($match[2]);
        // A control box publishes its source attributes at render, so the saved
        // group's own tag does not show that it rests hidden.
        if (str_contains($match[1], '"blocksEngineControlBox"') && preg_match('/^<!--\s*wp:\S+\s+(\{.*\})\s*-->$/s', $match[1], $comment)) {
            $box = json_decode($comment[1], true)['metadata']['blocksEngineControlBox'] ?? null;
            if (is_array($box)) $attributes += array_filter($box, 'is_string');
        }
        return self::isClosedDialog(preg_match('/^<dialog\b/i', $match[2]) ? 'dialog' : '', $attributes);
    }

    /**
     * Whether an element is a dialog that is hidden until opened.
     *
     * @param array<string,string> $attributes Values by lowercase attribute name.
     */
    public static function isClosedDialog(string $tagName, array $attributes): bool
    {
        if ('dialog' === strtolower($tagName)) {
            return !array_key_exists('open', $attributes);
        }
        if (!array_key_exists('hidden', $attributes) && 'true' !== strtolower($attributes['aria-hidden'] ?? '')) {
            return false;
        }
        return 'dialog' === strtolower($attributes['role'] ?? '')
            || 'true' === strtolower($attributes['aria-modal'] ?? '')
            || array_key_exists(CaptureEvidence::DIALOG_PANEL, $attributes);
    }

    private static function isCommentFormChrome(string $slice): bool
    {
        return str_contains($slice, 'Leave a Reply') || 1 === preg_match('/<iframe\b[^>]*(?:comment|Comment)/', $slice);
    }
}
