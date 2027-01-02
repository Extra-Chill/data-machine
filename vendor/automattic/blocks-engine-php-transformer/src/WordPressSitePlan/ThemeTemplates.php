<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use InvalidArgumentException;

/**
 * The block templates a site plan registers: one per route and archive, with
 * the shared parts each one places and the source content it carries. Override
 * templates that render the same markup collapse onto one shared template.
 */
final class ThemeTemplates
{
    /**
     * The template WordPress renders a page authored after the import with,
     * while captured pages share page.html and keep their content-owned layout.
     */
    public const AUTHORED_PAGE = 'authored-page';

    /**
     * Give a single template without a comments area one after each device
     * copy of its content slot, behind the heading and divider that follow it.
     * Run after article factoring so it cannot become post content.
     *
     * @param array<int,array<string,mixed>> $templates
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     */
    public static function insertCommentArea(array &$templates, array $parts, string $area, array &$declarations, array &$records): void
    {
        $partMarkup = array_column($parts, 'canonical_block_markup', 'slug');
        $holdsForm = static function (string $markup, array $seen = array()) use (&$holdsForm, $partMarkup): bool {
            if (str_contains($markup, '<!-- wp:post-comments-form')) return true;
            preg_match_all('/<!-- wp:template-part \{[^\n]*?"slug":"([^"]+)"/', $markup, $slugs);
            foreach ($slugs[1] as $slug) {
                if (!isset($seen[$slug]) && isset($partMarkup[$slug]) && $holdsForm($partMarkup[$slug], $seen + array($slug => true))) return true;
            }
            return false;
        };
        $edits = array();
        foreach ($templates as $key => $template) {
            $slug = $template['slug'];
            $markup = $template['canonical_block_markup'];
            if ('single' !== $slug && !str_starts_with($slug, 'single-')) continue;
            $index = new BlockMarkupIndex($markup);
            $places = array_filter($index->ranges(), static fn (array $range): bool => array() === $index->children($range) && $holdsForm(substr($markup, $range['offset'], $range['length'])));
            foreach ($index->ranges() as $range) {
                if (0 !== substr_compare($markup, '<!-- wp:post-content ', $range['offset'], strlen('<!-- wp:post-content '))) continue;
                foreach ($places as $place) if (self::shownBeside($index, $place, $range)) continue 2;
                $after = $range;
                $parent = $index->parent($after);
                foreach (null === $parent ? $index->topLevel() : $index->children($parent) as $sibling) {
                    if ($sibling['offset'] <= $after['offset']) continue;
                    if (1 !== preg_match('~\G<!-- wp:(?:heading|separator)(?:\s|-->)~', $markup, $match, 0, $sibling['offset'])) break;
                    $after = $sibling;
                }
                $edits[$key][$after['offset'] + $after['length']] = array("\n" . $area, 0);
            }
        }
        BindingAnchors::rewriteDocuments($templates, $edits, $declarations, $records);
    }

    /**
     * Whether a block shows wherever another does: no box around it, up to the
     * one that holds both, belongs to a device copy.
     *
     * @param array{offset:int,length:int} $block
     * @param array{offset:int,length:int} $other
     */
    private static function shownBeside(BlockMarkupIndex $index, array $block, array $other): bool
    {
        for ($box = $block; null !== $box; $box = $index->parent($box)) {
            if ($box['offset'] <= $other['offset'] && $box['offset'] + $box['length'] >= $other['offset'] + $other['length']) return true;
            $attrs = PostBlocks::sourceAttributes(substr($index->markup, $box['offset'], $box['length']));
            $wrappers = array_column($attrs['wrappers'] ?? array(), 'attributes');
            $runtime = $attrs['metadata']['blocksEngineRuntimeAttributes'] ?? array();
            foreach ($wrappers as $wrapper) $runtime += $wrapper;
            $visibility = PostDeviceDocuments::deviceVisibility($attrs);
            if (isset($runtime[CaptureEvidence::DEVICE_DOCUMENT]) || null !== $visibility['only'] || array() !== $visibility['hide']) return false;
            $classes = preg_split('/\s+/', ($attrs['className'] ?? '') . ' ' . implode(' ', array_column($wrappers, 'class'))) ?: array();
            foreach ($classes as $class) if (CaptureEvidence::isDeviceDocumentClass($class) || CaptureEvidence::isDeviceIslandClass($class) || str_starts_with($class, 'site-document-variant-')) return false;
        }
        return true;
    }

    /** The main captured pages share, around nothing but the content slot. */
    private const CAPTURED_MAIN = '~<!-- wp:group [^\n]*"tagName":"main"[^\n]* -->\s*<main[^\n]*>\s*<!-- wp:post-content \{"className":"' . WordPressSitePlan::FRAME_CONTENT_CLASS . '"\} /-->\s*</main>\s*<!-- /wp:group -->~';

    /** The native title of a generated page. */
    private const PAGE_TITLE = '/<!-- wp:post-title \{"level":1[,}].*?\/-->/s';

    /** The space beside a new entry's text on a phone, where captured pages share none. */
    private const PLAIN_GUTTER = 20.0;

    /** The width of a new entry's text where neither a captured column nor theme.json states one. */
    private const PLAIN_CONTENT_SIZE = '720px';

    private const LISTING_TEMPLATES = array('index', 'archive', 'search');

    /**
     * Whether a template holds a content slot inside a layout frame, which
     * the front end renders without the Post Content element.
     *
     * @param array<int,array<string,mixed>> $templates
     */
    public static function frameContent(array $templates): bool
    {
        foreach ($templates as $template) if (str_contains((string) ($template['canonical_block_markup'] ?? ''), WordPressSitePlan::FRAME_CONTENT_CLASS)) return true;
        return false;
    }

    /** Whether WordPress renders a Post Content element of its own in this markup. */
    public static function keepsContentElement(string $markup): bool
    {
        preg_match_all('/<!-- wp:post-content(?:\s+\{.*?\})?\s*\/-->/', $markup, $slots);
        return array() !== array_filter($slots[0], static fn(string $slot): bool => !str_contains($slot, WordPressSitePlan::FRAME_CONTENT_CLASS));
    }

    /**
     * Whether posts authored after the import render through the new-page
     * template: it shows the post title over the post content, and either no
     * single template is shipped or the captured posts gave it no layout of
     * their own, which leaves it as bare as the page.html they share a shell
     * with, apart from a main captured pages share. ThemeBootstrap then selects it for those posts as well as pages.
     *
     * @param array<int,array<string,mixed>> $templates
     */
    public static function authoredPageServesPosts(array $templates): bool
    {
        $markup = array_column($templates, 'canonical_block_markup', 'slug');
        $page = isset($markup['page']) ? preg_replace(self::CAPTURED_MAIN, '<!-- wp:post-content /-->', $markup['page']) : null;
        return self::authoredPageShowsTitle($templates) && (!isset($markup['single']) || $markup['single'] === $page);
    }

    /**
     * Whether most of the given captured pages render an article template,
     * which shows the entry's title around its body.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $templates
     * @param list<string> $sources
     */
    public static function mostlyArticles(array $pages, array $templates, array $sources): bool
    {
        $markup = array_column($templates, 'canonical_block_markup', 'slug');
        $articles = array_filter($pages, static fn(array $page): bool => in_array($page['source_path'] ?? null, $sources, true)
            && str_contains((string) ($markup[TemplateSlugs::forPage($page)] ?? ''), '<!-- wp:post-title'));
        return 2 * count($articles) > count($sources);
    }

    /** @param array<int,array<string,mixed>> $templates */
    private static function authoredPageShowsTitle(array $templates): bool
    {
        $markup = array_column($templates, 'canonical_block_markup', 'slug');
        return isset($markup[self::AUTHORED_PAGE]) && 1 === preg_match(self::PAGE_TITLE, (string) $markup[self::AUTHORED_PAGE]);
    }

    /**
     * The generated templates without those that repeat the template
     * WordPress falls back to.
     *
     * Without archive.html or search.html WordPress renders those lifecycles
     * through index.html; the entry route is the static front page
     * (show_on_front=page), so without front-page.html it renders through
     * page.html. A byte-identical copy only repeats its fallback. A page
     * template the entry route selects itself would outrank page.html, so
     * front-page.html stays then.
     *
     * @param array<int,array<string,mixed>> $templates
     * @param array<int,array<string,mixed>> $pages
     * @return array<int,array<string,mixed>>
     */
    public static function withoutRedundant(array $templates, array $pages): array
    {
        $fallbacks = array('archive' => 'index', 'search' => 'index');
        $entry = array_values(array_filter($pages, static fn(array $page): bool => !empty($page['entrypoint'])))[0] ?? null;
        if (null !== $entry && 'page' === ($entry['post_type'] ?? 'page') && !isset($entry['route_template']) && in_array($entry['metadata']['post_meta']['_wp_page_template'] ?? 'default', array('', 'default'), true)) $fallbacks['front-page'] = 'page';
        $markup = array_column($templates, 'canonical_block_markup', 'slug');
        return array_values(array_filter($templates, static fn(array $template): bool => !isset($fallbacks[$template['slug']], $markup[$fallbacks[$template['slug']]]) || $markup[$template['slug']] !== $markup[$fallbacks[$template['slug']]]));
    }

    /**
     * The markup WordPress renders for each lifecycle a plan's templates
     * serve, keyed by template slug and resolved through the template
     * hierarchy. The entry route is the static front page, so front-page
     * falls back to page. Frame chrome a template references from a shared
     * part renders in place without its transport element, so it is inlined.
     *
     * @param array<string,mixed> $plan
     * @return array<string,string>
     */
    public static function rendered(array $plan): array
    {
        $templates = array_column(ArrayField::array($plan, 'templates'), 'canonical_block_markup', 'slug');
        $inlined = self::unwrappedParts($plan);
        if (array() !== $inlined) $templates = array_map(static fn($markup): string => strtr((string) $markup, $inlined), $templates);
        $archives = array('author', 'category', 'date', 'tag', 'taxonomy');
        $rendered = array();
        foreach (array_unique(array_merge(WordPressSitePlan::NATIVE_TEMPLATE_SLUGS, $archives, array('home'), array_map('strval', array_keys($templates)))) as $slug) {
            $base = explode('-', $slug)[0];
            $chain = array($slug, $base);
            if ('front' === $base || 'page' === $base) $chain[] = 'page';
            elseif ('single' === $base) $chain[] = 'single';
            elseif (in_array($base, $archives, true)) $chain[] = 'archive';
            $chain[] = 'index';
            foreach ($chain as $candidate) if (isset($templates[$candidate])) { $rendered[$slug] = (string) $templates[$candidate]; break; }
        }
        return $rendered;
    }

    /**
     * References to parts the frontend renders without their wrapper, each
     * mapped to the part's markup.
     *
     * @param array<string,mixed> $plan
     * @return array<string,string>
     */
    private static function unwrappedParts(array $plan): array
    {
        $inlined = array();
        // Publishing renames the reference's own class with every other.
        $transport = $plan[ClassPublisher::MAP_KEY]['blocks-engine-shell-transport'] ?? 'blocks-engine-shell-transport';
        foreach (ArrayField::array($plan, 'template_parts') as $part) {
            if (!is_array($part) || empty($part['placement']['unwrap_frontend']) || !is_string($part['slug'] ?? null) || !is_string($part['canonical_block_markup'] ?? null)) continue;
            $inlined['<!-- wp:template-part {"slug":"' . $part['slug'] . '","tagName":"div","className":"' . $transport . '"} /-->'] = $part['canonical_block_markup'];
        }
        return $inlined;
    }

    /**
     * Templates whose block-theme chrome was extracted render inside that
     * chrome's shell frame; when any was extracted, the single template
     * takes the first.
     *
     * @param array<int,array<string,mixed>> $templates
     * @param array<string,mixed> $blockThemeChrome
     * @return array<int,array<string,mixed>>
     */
    public static function withBlockThemeShellFrames(array $templates, array $blockThemeChrome): array
    {
        foreach ($templates as &$template) {
            $chrome = $blockThemeChrome['templates'][$template['slug']] ?? null;
            if (!is_string($chrome)) continue;
            $template['shell_frame'] = array_values(array_unique(array_merge($template['shell_frame'] ?? array(), $blockThemeChrome['shells'][$template['slug']] ?? array())));
        }
        unset($template);
        return $templates;
    }

    /**
     * Registers each page's route template as a theme.json custom template,
     * once per template, titled by its shared override when it has one.
     *
     * @param array<string,mixed> $themeProjection
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,string> $sharedTemplateTitles
     * @return array<string,mixed>
     */
    public static function withCustomTemplates(array $themeProjection, array $pages, array $sharedTemplateTitles, array $templates = array()): array
    {
        // Authors can also assign the new-page template explicitly.
        if (in_array(self::AUTHORED_PAGE, array_column($templates, 'slug'), true)) $themeProjection['theme']['customTemplates'][] = array('name' => self::AUTHORED_PAGE, 'title' => 'New page', 'postTypes' => self::authoredPageServesPosts($templates) ? array('page', 'post') : array('page'));
        $registeredTemplates = array(self::AUTHORED_PAGE => true);
        foreach ($pages as $page) if (isset($page['route_template']) && !isset($registeredTemplates[$page['route_template']])) {
            $registeredTemplates[$page['route_template']] = true;
            $themeProjection['theme']['customTemplates'][] = array('name' => $page['route_template'], 'title' => $sharedTemplateTitles[$page['route_template']] ?? $page['title'], 'postTypes' => array($page['post_type']));
        }
        return $themeProjection;
    }

    /**
     * Share generated route overrides only after their final markup is known.
     * Keep placement keys aligned with TemplateSlugs::forPage() for binding validation.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $templates
     * @param array<string,true>|null $only Limit the pass to these overrides, or null for all.
     * @param array<string,array<string,mixed>> $frames Captured frames by template slug; a shared template keeps its members' frame.
     * @return array<string,string> Shared template titles.
     */
    public static function shareOverrides(array &$pages, array &$parts, array &$templates, ?array $only = null, array &$frames = array()): array
    {
        $bySlug = array_column($templates, null, 'slug');
        $groups = array(); $renames = array(); $redundant = array();
        foreach ($pages as $index => $page) {
            $key = TemplateSlugs::forPage($page);
            if (null !== $only && !isset($only[$key])) continue;
            $template = $bySlug[$key] ?? null;
            if ('single' === $key || !empty($page['entrypoint']) || !is_array($template) || isset($template['source_path'])) continue;
            $generic = TemplateSlugs::genericForPage($page, array_keys($bySlug));
            if ($key !== $generic && isset($bySlug[$generic]) && $template['canonical_block_markup'] === $bySlug[$generic]['canonical_block_markup']) {
                $renames[$key] = $generic;
                $redundant[$key] = true;
                unset($pages[$index]['route_template'], $pages[$index]['metadata']['post_meta']['_wp_page_template']);
                continue;
            }
            if ($key === $generic) continue;
            if ('page' === $page['post_type'] && $key !== self::AUTHORED_PAGE && isset($bySlug[self::AUTHORED_PAGE]) && $template['canonical_block_markup'] === $bySlug[self::AUTHORED_PAGE]['canonical_block_markup']) {
                $renames[$key] = self::AUTHORED_PAGE;
                $redundant[$key] = true;
                $pages[$index]['route_template'] = $pages[$index]['metadata']['post_meta']['_wp_page_template'] = self::AUTHORED_PAGE;
                continue;
            }
            $groups[$page['post_type'] . "\0" . $template['canonical_block_markup']][] = $index;
        }
        // A route captured without a box tree has the same template without
        // rule-match classes; the compiled copy serves its group too.
        foreach (array_keys($groups) as $plain) {
            [$postType, $markup] = explode("\0", $plain, 2);
            if (UncompiledRouteCopy::isCompiled($markup)) continue;
            $compiled = array_values(array_filter(array_keys($groups), static fn(string $key): bool => str_starts_with($key, $postType . "\0") && null !== UncompiledRouteCopy::serving($markup, substr($key, strlen($postType) + 1))));
            // Two compiled copies that differ leave no single one to take.
            if (1 !== count($compiled)) continue;
            $groups[$compiled[0]] = array_merge($groups[$compiled[0]], $groups[$plain]);
            unset($groups[$plain]);
        }
        $titles = array(); $shared = array(); $layouts = array(); $sharedMarkup = array();
        foreach ($groups as $indexes) {
            if (count($indexes) < 2) continue;
            $page = $pages[$indexes[0]];
            $key = TemplateSlugs::forPage($page);
            $prefix = 'page' === $page['post_type'] ? 'page-' : 'single-' . $page['post_type'] . '-';
            $slug = $prefix . 'shared-' . substr(hash('sha256', $page['post_type'] . "\0" . $bySlug[$key]['canonical_block_markup']), 0, 12);
            while (isset($bySlug[$slug]) || isset($titles[$slug])) $slug .= '-shared';
            $sharedMarkup[$slug] = $bySlug[$key]['canonical_block_markup'];
            if (isset($frames[$key])) $frames[$slug] = $frames[$key];
            foreach ($indexes as $index) {
                $renames[TemplateSlugs::forPage($pages[$index])] = $slug;
                $pages[$index]['route_template'] = $slug;
                $pages[$index]['metadata']['post_meta']['_wp_page_template'] = $slug;
            }
            // Name the group, not its members: the Site Editor lists this title.
            $ordinal = $layouts[$page['post_type']] = ($layouts[$page['post_type']] ?? 0) + 1;
            $titles[$slug] = ucfirst(str_replace('_', ' ', $page['post_type'])) . ' (shared layout' . (1 < $ordinal ? ' ' . $ordinal : '') . ')';
        }
        $templates = array_values(array_filter($templates, static fn(array $template): bool => !isset($redundant[$template['slug']])));
        foreach ($templates as &$template) {
            $slug = $renames[$template['slug']] ?? null;
            if (null === $slug || isset($shared[$slug])) continue;
            $shared[$slug] = true;
            if (isset($sharedMarkup[$slug]) && $sharedMarkup[$slug] !== $template['canonical_block_markup']) {
                $template['canonical_block_markup'] = $sharedMarkup[$slug];
                $template['content_hash'] = WordPressSitePlan::contentHash($sharedMarkup[$slug]);
            }
            $template['slug'] = $slug;
            $template['target_path'] = 'templates/' . $slug . '.html';
            $template['reconciliation_identity'] = WordPressSitePlan::identity('template', 'wordpress-site-plan/' . $template['target_path'], $template['target_path']);
        }
        unset($template);
        $templates = array_values(array_filter($templates, static fn(array $template): bool => !isset($renames[$template['slug']])));
        foreach ($parts as &$part) {
            foreach (array('template_slugs', 'excluded_template_slugs') as $field) if (isset($part['placement'][$field])) {
                $part['placement'][$field] = array_values(array_unique(array_map(static fn(string $slug): string => $renames[$slug] ?? $slug, $part['placement'][$field])));
            }
            if (isset($part['placement']['template_wrappers'])) {
                $wrappers = array();
                foreach ($part['placement']['template_wrappers'] as $slug => $wrapper) $wrappers[$renames[$slug] ?? $slug] = $wrapper;
                $part['placement']['template_wrappers'] = $wrappers;
            }
        }
        unset($part);
        return $titles;
    }

    /**
     * Whether a page authored later renders its native post title: the
     * captured entry page (else the first captured page) shows its own title
     * as a heading, or at least half of the other captured pages, the siblings
     * a new page joins, each show theirs. A lone column donor can establish
     * that a new page should show its title, but its lack of a title is not
     * enough to override the broader pattern.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param list<string> $joined Source paths of the pages that share the column.
     */
    private static function authoredShowsTitle(array $pages, array $joined): bool
    {
        $captured = array_values(array_filter($pages, static fn(array $page): bool => 'page' === ($page['post_type'] ?? 'page')));
        if (array() === $captured) return false;
        $entry = array_key_first(array_filter($captured, static fn(array $page): bool => !empty($page['entrypoint']))) ?? 0;
        if (self::showsOwnTitle($captured[$entry])) return true;
        $siblings = array_diff_key($captured, array($entry => true));
        $donors = array_filter($siblings, static fn(array $page): bool => in_array($page['source_path'] ?? null, $joined, true));
        if (count($joined) > 1) $siblings = $donors;
        elseif (array() !== array_filter($donors, self::showsOwnTitle(...))) return true;
        return array() !== $siblings && 2 * count(array_filter($siblings, self::showsOwnTitle(...))) >= count($siblings);
    }

    /** @param array<string,mixed> $page */
    private static function showsOwnTitle(array $page): bool
    {
        // A document title and its heading may differ in case or punctuation.
        $words = static fn(string $text): string => mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text)), 'UTF-8');
        $title = $words(html_entity_decode((string) ($page['title'] ?? ''), ENT_QUOTES | ENT_HTML5));
        if ('' === $title) return false;
        $dom = HtmlSerialization::parseDocument('<html><body>' . ($page['canonical_block_markup'] ?? '') . '</body></html>');
        foreach (array('h1', 'h2') as $tag) foreach ($dom->getElementsByTagName($tag) as $heading) {
            if ($title === $words($heading->textContent)) return true;
        }
        return false;
    }

    /**
     * The content box, per viewport, of the innermost group a frame leaves
     * open around its content. A group is matched to the elements around the
     * column by landmark, ID or source classes, which its block keeps. The
     * outermost match is the frame's: the page's own content can repeat a
     * class inside it. Null when no group is found around both columns.
     *
     * @param array<string,mixed> $first
     * @param array<string,mixed> $last
     * @return array<int,array{left:float,width:float}>|null
     */
    private static function frameContentBoxes(string $opening, array $first, array $last): ?array
    {
        $open = array();
        preg_match_all('~<!--\s+(/?)wp:([a-z][a-z0-9/-]*)\s+(\{.*?\}\s+)?(/?)-->~s', $opening, $blocks, PREG_SET_ORDER);
        foreach ($blocks as $block) {
            if ('/' === $block[1]) array_pop($open);
            elseif ('/' !== $block[4]) $open[] = '' === trim($block[3]) ? array() : (json_decode($block[3], true) ?? array());
        }
        foreach (array_reverse($open) as $group) {
            $classes = preg_split('/\s+/', (string) ($group['className'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            $boxes = array();
            foreach (array($first, $last) as $column) {
                foreach ($column['wrappers'] ?? array() as $wrapper) {
                    $same = 'main' === ($group['tagName'] ?? 'div') || 'main' === $wrapper['tag']
                        ? ($group['tagName'] ?? 'div') === $wrapper['tag']
                        : ('' !== $wrapper['id'] && $wrapper['id'] === ($group['anchor'] ?? '')) || (array() !== $wrapper['classes'] && array() === array_diff($wrapper['classes'], $classes));
                    if (!$same) continue;
                    $boxes[$column['viewport']] = array('left' => $wrapper['left'], 'width' => $wrapper['width']);
                    continue 2;
                }
            }
            if (isset($boxes[$first['viewport']], $boxes[$last['viewport']])) return $boxes;
        }
        return null;
    }

    private static function px(float $value): string
    {
        return round($value, 3) . 'px';
    }

    /**
     * The shared part whose source paths cover the most listing source
     * documents (date, taxonomy and author archives, and pages served by a
     * listing template), or null on a tie or when none covers any.
     *
     * @param list<array<string,mixed>> $candidates
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $archiveEntities Taxonomy, author and date archive entities.
     * @return array<string,mixed>|null
     */
    private static function listingShell(array $candidates, array $pages, array $archiveEntities): ?array
    {
        $sources = array();
        foreach ($archiveEntities as $entity) if (is_string($entity['archive']['source_path'] ?? null)) $sources[$entity['archive']['source_path']] = true;
        $listingRoutes = array_merge(self::LISTING_TEMPLATES, array('date'));
        foreach ($pages as $page) if (is_string($page['source_path'] ?? null) && in_array($page['route_template'] ?? null, $listingRoutes, true)) $sources[$page['source_path']] = true;
        $best = null; $bestCount = 0; $tied = false;
        foreach ($candidates as $candidate) {
            $count = count(array_intersect_key($sources, array_flip(array_filter($candidate['placement']['source_paths'] ?? array(), 'is_string'))));
            if ($count > $bestCount) { $best = $candidate; $bestCount = $count; $tied = false; }
            elseif ($count === $bestCount && $count > 0) $tied = true;
        }
        return $tied ? null : $best;
    }

    /**
     * A page keeps the part's area while its content carries that landmark,
     * unless the part was extracted from this page: its shell then moved into
     * the part, and a landmark it still carries (a hero `<header>` between
     * its sections) is page content, not a second copy of the chrome.
     *
     * @param array<string,mixed> $page @param array<string,mixed> $part
     */
    private static function pageRetainsChrome(array $page, array $part): bool
    {
        if (isset($part['provenance']['sources'][$page['source_path'] ?? ''])) return false;
        return self::contentCarriesChrome((string) $page['canonical_block_markup'], (string) $part['area']);
    }

    /** Captured landmarks remain content-owned until shell extraction removes them. */
    public static function contentCarriesChrome(string $markup, string $area): bool
    {
        if (!in_array($area, array('header', 'footer'), true)) return false;
        if (1 === preg_match('~"area"\\s*:\\s*"' . $area . '"~i', $markup)) return true;
        $dom = HtmlSerialization::parseDocument('<html><body>' . $markup . '</body></html>');
        $xpath = new \DOMXPath($dom);
        return $xpath->query('//' . $area . '[not(ancestor::article) and not(ancestor::main) and not(ancestor::section)]')->length > 0;
    }

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $surfaces
     * @param array<int,array<string,mixed>> $tokens
     * @param array<int,array<string,mixed>> $taxonomyEntities Archive entities, including date archives before they split into the plan's date_archives field.
     * @param array<string,array<string,mixed>> $frames
     * @param array<string,string> $documentChrome Shared document chrome by template slug.
     * @param array{prose_width?:float|int|null,prose_padding?:list<float|int>|null,prose_columns?:list<array<string,mixed>>,prose_measure?:list<array{viewport:int,left:float,right:float,cap:string,font_size:string,rtl?:bool}>,separate?:bool,joined?:list<string>} $authoredPage
     *        The captured entry document's prose column, which pages authored
     *        after the import render in. `separate` when captured pages other
     *        than a lone entry page render through page.html.
     * @param array<string,array{page:float,main:float}> $headerClearances Space the content of a generated template needs below an out-of-flow header, by header part slug.
     * @param list<array<string,mixed>> $phoneTexts Where captured pages set their text on a phone ({@see PageGutter}).
     * @param array{attributes:array<string,mixed>,tag:string}|null $pageTitle The look captured page titles share ({@see HeadingElementStyles::pageTitle()}).
     * @param bool $themeSizesContent Whether theme.json states a content width, which an entry without a measured column takes.
     * @return array<int,array<string,mixed>>
     */
    public static function build(RouteLinks $links, array $pages, array $parts, array $surfaces = array(), array $tokens = array(), ?AssetReferenceCanonicalizer $references = null, ?string $singleContent = null, array $taxonomyEntities = array(), array $frames = array(), array $documentChrome = array(), array $postTemplates = array(), array $authoredPage = array(), bool $preserveParagraphMargin = false, array $headerClearances = array(), array $phoneTexts = array(), ?array $pageTitle = null, bool $themeSizesContent = true, bool $authorProfiles = false): array
     {
         $fallbackProseWidth = isset($authoredPage['prose_width']) ? (float) $authoredPage['prose_width'] : null;
         $fallbackProsePadding = array_map('floatval', $authoredPage['prose_padding'] ?? array(0, 0));
         $fallbackProseColumns = $authoredPage['prose_columns'] ?? array();
         $fallbackProseMeasure = $authoredPage['prose_measure'] ?? array();
         $separateAuthoredPage = !empty($authoredPage['separate']);
         $authoredTitle = self::authoredShowsTitle($pages, $authoredPage['joined'] ?? array());
         // Titles the source never had look like the titles its pages share.
         $nativeTitle = '<!-- wp:post-title ' . BlockAttributes::encode($pageTitle['attributes'] ?? array('level' => 1)) . ' /-->';
         $notFoundTitle = '<!-- wp:heading ' . BlockAttributes::encode($pageTitle['attributes'] ?? array('level' => 1)) . ' -->' . ($pageTitle['tag'] ?? '<h1 class="wp-block-heading">') . 'Page not found</h1><!-- /wp:heading -->';
         $bound = array_values(array_filter($parts, static fn(array $part): bool => in_array($part['placement']['kind'] ?? '', array('entry_shell', 'shared_shell'), true)));
         usort($bound, static function (array $left, array $right): int {
             $priority = array('header' => 0, 'footer' => 2);
             return (($priority[$left['area']] ?? 1) <=> ($priority[$right['area']] ?? 1)) ?: strcmp($left['slug'], $right['slug']);
         });
         $hasCapturedPosts = (bool) array_filter($pages, static fn(array $page): bool => 'post' === ($page['post_type'] ?? null));
         $hasCommentForm = (bool) array_filter($pages, static fn(array $page): bool => !empty($page['metadata']['native_comment_form']));
         $replyTitle = array_column(array_column($pages, 'metadata'), 'comment_reply_title')[0] ?? null;
         $commentForm = '<!-- wp:post-comments-form ' . (null === $replyTitle ? '' : BlockAttributes::encode(array('metadata' => array(RenderMetadataVocabulary::COMMENT_REPLY_TITLE => $replyTitle))) . ' ') . '/-->';
         // Only an explicit binding to a generic listing template reserves
         // its area; unrelated single/page bindings don't affect the fallback.
         $listingAreas = array();
         foreach ($bound as $part) foreach (self::LISTING_TEMPLATES as $slug) {
             if (TemplateSlugs::partBindsTemplate($part, $slug)) $listingAreas[$part['area']] = true;
         }
         $fallbackShells = array();
         $unambiguousShells = array();
         foreach (array('header', 'footer') as $area) {
             $candidates = array_values(array_filter($parts, static fn(array $part): bool => $area === $part['area'] && 'inline_shared_shell' === ($part['placement']['kind'] ?? null)));
             if (1 === count($candidates) && 'route_variant' !== ($candidates[0]['provenance']['reason'] ?? null)) $unambiguousShells[] = $candidates[0];
             if (isset($listingAreas[$area]) || array() === $candidates) continue;
             $fallback = 1 === count($candidates) ? $candidates[0] : self::listingShell($candidates, $pages, $taxonomyEntities);
             if (null !== $fallback) $fallbackShells[] = $fallback;
         }
         // A shell can be reusable even when its authored placement cannot
         // leave a captured page. Uncaptured lifecycles can place the same
         // part directly, without changing the captured layout or its chrome.
         $uncaptured = array('404' => true);
         if (!array_filter($pages, static fn(array $page): bool => 'page' !== ($page['post_type'] ?? null))) $uncaptured['single'] = true;
         if (!array_filter($pages, static fn(array $page): bool => empty($page['entrypoint']) && empty($page['synthetic']) && 'page' === ($page['post_type'] ?? null))) $uncaptured['page'] = true;
         $fallbackBindings = array();
         $authorQuery = $authorProfiles ? AuthorProfileLinks::archiveQuery($pages) : null;
         $markup = static function (string $templateSlug, bool $authored = false, bool $author = false) use ($authorQuery, $bound, $fallbackShells, $unambiguousShells, $uncaptured, &$fallbackBindings, $singleContent, $hasCapturedPosts, $frames, $hasCommentForm, $commentForm, $postTemplates, $pages, $fallbackProseWidth, $fallbackProsePadding, $fallbackProseColumns, $fallbackProseMeasure, $authoredTitle, $preserveParagraphMargin, $headerClearances, $phoneTexts, $links, $nativeTitle, $notFoundTitle, $themeSizesContent, $documentChrome): string {
            // A captured main holds sections that bring their own space. An
            // entry written later has none, so it keeps the page's own column.
            $pageMain = $frames[$templateSlug]['main'] ?? null;
            $mainMoved = null !== $pageMain;
            if ($mainMoved && !$authored) {
                $frames[$templateSlug]['opening'] .= $pageMain['opening'];
                $frames[$templateSlug]['closing'] = $pageMain['closing'] . $frames[$templateSlug]['closing'];
            }
             $before = ''; $after = '';
             $container = null;
             $clearance = null;
             $fallbackParts = in_array($templateSlug, self::LISTING_TEMPLATES, true) ? $fallbackShells : array();
             if (isset($uncaptured[$templateSlug]) && !isset($postTemplates[$templateSlug])) {
                 $boundAreas = array_column(array_filter($bound, static fn(array $part): bool => TemplateSlugs::partBindsTemplate($part, $templateSlug)), 'area');
                 $fallbackParts = array_values(array_filter($unambiguousShells, static fn(array $part): bool => !in_array($part['area'], $boundAreas, true)));
             }
             foreach (array_merge($bound, $fallbackParts) as $part) if (TemplateSlugs::partBindsTemplate($part, $templateSlug) || in_array($part, $fallbackParts, true)
                 || ('archive' === $templateSlug && 'header' === $part['area'] && in_array('index', $part['placement']['template_slugs'] ?? array(), true) && !in_array($part['slug'], $frames['archive']['shells'] ?? array(), true))) {
                 // A lifecycle may bind chrome only after its captured content
                 // relinquishes that area, including responsive document copies.
                 $retainsChrome = false;
                 foreach ($pages as $page) if (TemplateSlugs::forPage($page) === $templateSlug && self::pageRetainsChrome($page, $part)) $retainsChrome = true;
                 if ($retainsChrome) continue;
                 // The lifecycle's shared frame may already render this area.
                 if (isset($frames[$templateSlug]) && array() !== $frames[$templateSlug]['shells']) {
                     $frame = $frames[$templateSlug];
                     if (self::contentCarriesChrome($frame['opening'] . $frame['closing'], (string) $part['area']) || in_array($part['slug'], $frame['shells'], true)) continue;
                 }
                 if (in_array($part, $fallbackParts, true)) $fallbackBindings[$templateSlug][] = $part['slug'];
                 if (is_array($part['placement']['container'] ?? null)) $container = $part['placement']['container'];
                 $reference = '<!-- wp:template-part {"slug":"' . $part['slug'] . '","area":"' . $part['area'] . '","tagName":"' . $part['tag_name'] . '","className":"blocks-engine-shell-transport"} /-->' . "\n";
                 $wrapper = $part['placement']['template_wrappers'][$templateSlug] ?? null;
                 if (is_array($wrapper) && is_string($wrapper['opening'] ?? null) && is_string($wrapper['closing'] ?? null)) $reference = $wrapper['opening'] . "\n" . $reference . $wrapper['closing'] . "\n";
                 if ('footer' === $part['area']) $after .= $reference; else $before .= $reference;
                 $clearance ??= $headerClearances[$part['slug']] ?? null;
             }
             $framed = ($mainMoved && !$authored) || !empty($frames[$templateSlug]['shells']);
             // The boxes left open around the content already inset it.
             $around = ($container['opening'] ?? '') . ($framed ? $frames[$templateSlug]['opening'] : '');
             $gutter = PageGutter::shared($phoneTexts, static fn(array $text): ?array => self::frameContentBoxes($around, $text, $text)[$text['viewport']] ?? null);
             $layout = array('tagName' => 'main') + ($gutter > 0 ? array('style' => array('spacing' => array('padding' => array('left' => self::px($gutter), 'right' => self::px($gutter))))) : array()) + array('layout' => array('type' => 'constrained'));
             $main = '<!-- wp:group ' . BlockAttributes::encode($layout) . ' -->';
             $mainElement = '<main class="wp-block-group"' . ($gutter > 0 ? ' style="padding-right:' . self::px($gutter) . ';padding-left:' . self::px($gutter) . '"' : '') . '>';
              if (in_array($templateSlug, self::LISTING_TEMPLATES, true)) {
                  // Each title renders only in its own context, so one listing
                  // serves the home, archive and search lifecycles alike.
                  $query = '<!-- wp:query-title {"type":"archive"} /-->' . "\n" . '<!-- wp:query-title {"type":"search"} /-->' . "\n"
                      . (($author ? ($authorQuery['markup'] ?? null) : null) ?? PostBlocks::defaultQueryLoop(true, $preserveParagraphMargin));
                  $content = $main . "\n" . $mainElement . "\n" . $query . "\n" . '</main>' . "\n" . '<!-- /wp:group -->';
              } elseif ('404' === $templateSlug) {
                  $content = $main . "\n" . $mainElement . "\n" . $notFoundTitle . "\n" . '<!-- wp:search {"label":"Search","showLabel":false,"buttonText":"Search"} /-->' . "\n" . '</main>' . "\n" . '<!-- /wp:group -->';
             } else {
                 $content = $postTemplates[$templateSlug] ?? (('single' === $templateSlug && is_string($singleContent) && '' !== $singleContent) ? $singleContent : '<!-- wp:post-content /-->');
                 // Nothing measured says how the site lays out an entry: a new
                 // one shows its title over its content in the theme's column.
                 // A captured frame or chrome around the content is a layout.
                 $plain = $authored && !$framed && null === $container && !isset($documentChrome[$templateSlug]) && '<!-- wp:post-content /-->' === $content && null === $fallbackProseWidth && array() === $fallbackProseColumns && array() === $fallbackProseMeasure;
                 if (('single' === $templateSlug && !$hasCapturedPosts) || $plain) {
                     $inset = self::px($gutter > 0 ? $gutter : self::PLAIN_GUTTER);
                     $entry = array('tagName' => 'main', 'style' => array('spacing' => array('padding' => array('left' => $inset, 'right' => $inset))), 'layout' => array('type' => 'constrained') + ($themeSizesContent ? array() : array('contentSize' => self::PLAIN_CONTENT_SIZE)));
                     $content = '<!-- wp:group ' . BlockAttributes::encode($entry) . ' --><main class="wp-block-group" style="padding-right:' . $inset . ';padding-left:' . $inset . '">' . $nativeTitle . '<!-- wp:post-content /--></main><!-- /wp:group -->';
                 }
             }
            // Captured pages own their bespoke layout, title included, in
            // content. New pages use the entry's prose column, not its
            // full-width app shell, and show their own title where the entry,
            // or most captured pages they join, show theirs as a heading.
            $title = $authored && $authoredTitle ? $nativeTitle : '';
            if ($authored && null !== $fallbackProseWidth && '<!-- wp:post-content /-->' === $content) {
                $layout = array('layout' => array('type' => 'constrained', 'contentSize' => self::px($fallbackProseWidth)));
                // The slot constrains its blocks itself. Without the size they
                // take the theme's content width, not the title's column.
                $slot = BlockAttributes::encode($layout);
                $style = '';
                // A column that states no inset can still keep one on phones,
                // from a box around it; a stated one can shrink there.
                if ($gutter > 0) $fallbackProsePadding = array_map(static fn(float $side): float => $side > 0 ? min($side, $gutter) : $gutter, $fallbackProsePadding);
                if ($fallbackProsePadding[0] > 0 || $fallbackProsePadding[1] > 0) {
                    $layout = array('style' => array('spacing' => array('padding' => array('left' => self::px($fallbackProsePadding[0]), 'right' => self::px($fallbackProsePadding[1]))))) + $layout;
                    $style = ' style="padding-right:' . self::px($fallbackProsePadding[1]) . ';padding-left:' . self::px($fallbackProsePadding[0]) . '"';
                }
                $content = '<!-- wp:group ' . BlockAttributes::encode($layout) . ' --><div class="wp-block-group"' . $style . '>' . $title . '<!-- wp:post-content ' . $slot . ' /--></div><!-- /wp:group -->';
            }
            if ($authored && array() !== $fallbackProseColumns && !isset($postTemplates['page'])) {
                usort($fallbackProseColumns, static fn(array $a, array $b): int => $a['viewport'] <=> $b['viewport']);
                $first = $fallbackProseColumns[0];
                $last = $fallbackProseColumns[count($fallbackProseColumns) - 1];
                $margin = static function (float $start, float $end) use ($first, $last): string {
                    if ($first['viewport'] === $last['viewport'] || abs($end - $start) < 0.01) return $end . 'px';
                    $slope = ($end - $start) / ($last['viewport'] - $first['viewport']);
                    $offset = $start - $slope * $first['viewport'];
                    return 'clamp(' . min($start, $end) . 'px,calc(' . round(100 * $slope, 6) . 'vw + ' . round($offset, 6) . 'px),' . max($start, $end) . 'px)';
                };
                // Columns are measured from the viewport. The frame's innermost
                // group already insets its content, so the margins count from
                // that group's content box.
                $frame = $framed ? self::frameContentBoxes($frames[$templateSlug]['opening'], $first, $last) : null;
                $start = static fn(array $column): float => null === $frame ? $column['left'] : $column['left'] - $frame[$column['viewport']]['left'];
                $end = static fn(array $column): float => (null === $frame ? $column['viewport'] : $frame[$column['viewport']]['left'] + $frame[$column['viewport']]['width']) - $column['left'] - $column['width'];
                // A column resolved at one viewport keeps its left edge and
                // width there. In a narrower box its right margin yields first,
                // then its left one, down to the gutter captured pages keep, or
                // a plain one where they share none: text never meets the edge.
                $one = $first['viewport'] === $last['viewport'];
                $least = static fn(float $side): string => max(0.0, min($side, $gutter > 0 ? $gutter : self::PLAIN_GUTTER)) . 'px';
                $left = $one && $least($start($last)) !== $start($last) . 'px' && $start($last) > 0
                    ? 'clamp(' . $least($start($last)) . ',calc(100% - ' . round($last['width'], 3) . 'px),' . $start($last) . 'px)'
                    : $margin($start($first), $start($last));
                $right = $one
                    ? 'max(' . $least($end($last)) . ',calc(100% - ' . round($start($last) + $last['width'], 3) . 'px))'
                    : $margin($end($first), $end($last));
                $attrs = json_encode(array('layout' => array('type' => 'default'), 'style' => array('spacing' => array('margin' => array('left' => $left, 'right' => $right)))), JSON_UNESCAPED_SLASHES);
                $content = '<!-- wp:group ' . $attrs . ' --><div class="wp-block-group" style="margin-right:' . $right . ';margin-left:' . $left . '">' . $title . '<!-- wp:post-content {"layout":{"type":"default"}} /--></div><!-- /wp:group -->';
            }
            if ($authored && array() !== $fallbackProseMeasure && !$framed && null === $container && !isset($postTemplates['page'])) {
                $first = reset($fallbackProseMeasure);
                $last = end($fallbackProseMeasure);
                $measureInset = static function (string $side) use ($first, $last): string {
                    $start = $first[$side];
                    $end = $last[$side];
                    if ($first['viewport'] === $last['viewport'] || abs($end - $start) < 0.01) return self::px($end);
                    $slope = ($end - $start) / ($last['viewport'] - $first['viewport']);
                    return 'clamp(' . self::px(min($start, $end)) . ',calc(' . round(100 * $slope, 6) . 'vw + ' . self::px($start - $slope * $first['viewport']) . '),' . self::px(max($start, $end)) . ')';
                };
                $left = $measureInset('left');
                $right = $measureInset('right');
                if (!empty($last['rtl'])) $left = 'max(' . $left . ',calc(100% - ' . $right . ' - ' . $last['cap'] . '))';
                else $right = 'max(' . $right . ',calc(100% - ' . $left . ' - ' . $last['cap'] . '))';
                $fontSize = $last['font_size'];
                $attrs = BlockAttributes::encode(array('layout' => array('type' => 'default'), 'style' => array('spacing' => array('margin' => array('left' => $left, 'right' => $right)), 'typography' => array('fontSize' => $fontSize))));
                $content = '<!-- wp:group ' . $attrs . ' --><div class="wp-block-group" style="margin-right:' . $right . ';margin-left:' . $left . ';font-size:' . $fontSize . '">' . $title . '<!-- wp:post-content {"layout":{"type":"default"}} /--></div><!-- /wp:group -->';
            }
            if ($hasCommentForm && !str_contains($content, '<!-- wp:post-comments-form') && ('single' === $templateSlug || str_starts_with($templateSlug, 'single-'))) {
                $content .= "\n" . '<!-- wp:comments --><div class="wp-block-comments">' . $commentForm . '</div><!-- /wp:comments -->';
            }
            if ($framed) foreach ($frames[$templateSlug]['shells'] as $shell) $clearance ??= $headerClearances[$shell] ?? null;
            // Captured content already starts below the header.
            $generated = 'single' === $templateSlug ? !$hasCapturedPosts : !isset($postTemplates[$templateSlug]);
            // A gutter equal to a spacing preset follows it, as captured content does.
            if ($generated && $gutter > 0) $content = $links->bound($content);
            // Keep each lifecycle's native content inside the shared app frame.
            if ($framed) {
                if ('<!-- wp:post-content /-->' === $content) $content = ($mainMoved && $authored ? $title : '') . '<!-- wp:post-content {"className":"' . WordPressSitePlan::FRAME_CONTENT_CLASS . '"} /-->';
                // A frame that is the page's main landmark already holds the
                // lifecycle content; a document has one main.
                if (str_contains($frames[$templateSlug]['opening'], '"tagName":"main"')) $content = str_replace(array('<!-- wp:group {"tagName":"main",', '<main class="wp-block-group"', '</main>'), array('<!-- wp:group {', '<div class="wp-block-group"', '</div>'), $content);
                // The captured main landmark insets its content by its own padding.
                if ($generated && null !== $clearance) $content = HeaderClearance::pad($content, str_contains($frames[$templateSlug]['opening'], '"tagName":"main"') ? $clearance['main'] : $clearance['page']);
                $content = $frames[$templateSlug]['opening'] . $content . $frames[$templateSlug]['closing'];
            } elseif ($generated && null !== $clearance) {
                $content = HeaderClearance::pad($content, $clearance['page']);
            }
            if (is_array($container) && is_string($container['opening'] ?? null) && is_string($container['closing'] ?? null)) return $container['opening'] . $before . $content . "\n" . $container['closing'] . $after;
            return $before . $content . "\n" . $after;
        };
         $make = static function (string $slug, string $target, string $content): array { return array('slug' => $slug, 'target_path' => $target, 'canonical_block_markup' => $content, 'source_relation' => 'generated_native_lifecycle', 'reconciliation_identity' => WordPressSitePlan::identity('template', 'wordpress-site-plan/' . $target, $target), 'content_hash' => WordPressSitePlan::contentHash($content)); };
         $templates = array($make('index', 'templates/index.html', $markup('index')));
         $templates[] = $make('search', 'templates/search.html', $markup('search'));
         $templates[] = $make('single', 'templates/single.html', $markup('single'));
         $templates[] = $make('archive', 'templates/archive.html', $markup('archive'));
         $templates[] = $make('404', 'templates/404.html', $markup('404'));
        if ( array() !== $pages ) $templates[] = $make('page', 'templates/page.html', $markup('page', !$separateAuthoredPage));
        // Captured pages share page.html, so pages authored after the import
        // render through their own template (ThemeBootstrap selects it).
        if ( array() !== $pages && $separateAuthoredPage && ($authoredMarkup = $markup('page', true)) !== $markup('page') ) $templates[] = $make(self::AUTHORED_PAGE, 'templates/' . self::AUTHORED_PAGE . '.html', $authoredMarkup);
        // Without captured entries, single.html only renders content authored
        // after the import: its title over its content, as the new-page
        // template already does. Keep a framed single lifecycle: its shell
        // and content layout need not be the same as the authored page's.
        if (self::authoredPageShowsTitle($templates) && array() === array_filter($pages, static fn(array $page): bool => 'page' !== ($page['post_type'] ?? 'page')) && !$hasCommentForm && !isset($documentChrome['single']) && empty($frames['single']['shells'])) {
            $templates = array_values(array_filter($templates, static fn(array $template): bool => 'single' !== $template['slug']));
        }
        foreach ( $pages as $page ) if ( ! empty($page['entrypoint']) ) { $templates[] = $make('front-page', 'templates/front-page.html', $markup('front-page')); break; }
        $overrides = array_filter(TemplateSlugs::overrides($bound, array_keys($frames)), static fn(int|string $slug): bool => 1 === preg_match('/^(?:page|single)-[a-z0-9_-]+$/', (string) $slug), ARRAY_FILTER_USE_KEY);
        foreach ($pages as $page) if (isset($page['route_template']) && 'single' !== $page['route_template']) $overrides[$page['route_template']] = true;
        $liveOverrides = array_fill_keys(array_map(TemplateSlugs::forPage(...), $pages), true);
        $overrides = array_intersect_key($overrides, $liveOverrides);
        foreach (array_keys($overrides) as $slug) $templates[] = $make($slug, 'templates/' . $slug . '.html', $markup($slug));
        // Every captured post gave up the shared document chrome, so a post's
        // own route template renders it as the generic one does.
        $postRoutes = array();
        foreach ($pages as $page) if ('post' === ($page['post_type'] ?? null)) $postRoutes[TemplateSlugs::forPage($page)] = true;
        foreach ($templates as &$template) {
            $lifecycle = self::AUTHORED_PAGE === $template['slug'] ? 'page' : (isset($postRoutes[$template['slug']]) ? 'single' : $template['slug']);
            if (!isset($documentChrome[$lifecycle])) continue;
            $template['canonical_block_markup'] = self::withDocumentChrome($template['canonical_block_markup'], $documentChrome[$lifecycle]);
            $template['content_hash'] = WordPressSitePlan::contentHash($template['canonical_block_markup']);
        }
        unset($template);
        $templates = self::withoutRedundant($templates, $pages);
        foreach ($templates as &$template) {
            $lifecycle = self::AUTHORED_PAGE === $template['slug'] ? 'page' : $template['slug'];
            if (isset($frames[$lifecycle]) || isset($fallbackBindings[$lifecycle])) $template['shell_frame'] = array_merge($frames[$lifecycle]['shells'] ?? array(), $fallbackBindings[$lifecycle] ?? array());
        }
        unset($template);
         $explicitSlugs = array_fill_keys(array_map(static fn(array $surface): string => $surface['template_surface']['slug'], $surfaces), true);
         $templates = array_values(array_filter($templates, static fn(array $template): bool => !isset($explicitSlugs[$template['slug']])));
         foreach ($surfaces as $surface) {
            $declaration = $surface['template_surface']; $slug = $declaration['slug']; $target = 'templates/' . $slug . '.html';
            if (array_filter($templates, static fn(array $template): bool => $template['slug'] === $slug)) throw new InvalidArgumentException('A declared template surface collides with a generated template.');
            $content = is_null($references) ? (string) $surface['block_markup'] : $links->markup($references->content((string) $surface['block_markup'], (string) $surface['source_path']), (string) $surface['source_path']);
             $templates[] = array('slug' => $slug, 'target_path' => $target, 'canonical_block_markup' => $content, 'source_path' => $surface['source_path'], 'template_surface' => $declaration, 'provenance' => $surface['provenance'] ?? array(), 'reconciliation_identity' => WordPressSitePlan::identity('template', $surface['source_path'], $target), 'content_hash' => WordPressSitePlan::contentHash($content));
         }
         foreach ($taxonomyEntities as $entity) {
             if (!isset($entity['archive']['presentation_markup']) || ('date' === $entity['kind'] && isset($explicitSlugs['date']))) continue;
             $slug = TemplateSlugs::forArchive($entity);
             $target = 'templates/' . $slug . '.html';
             if (array_filter($templates, static fn(array $template): bool => $template['slug'] === $slug)) throw new InvalidArgumentException('A native archive template collides with a declared template.');
             $content = (string) $entity['archive']['presentation_markup'];
             $before = ''; $after = '';
              $nestedShellMarkup = '';
              foreach ($bound as $part) {
                  if (!self::archiveOwnsBoundShell($entity['archive']['source_path'], $part) || str_contains($content, '"slug":"' . $part['slug'] . '"') || self::contentCarriesChrome($content, $part['area'])) continue;
                 $reference = '<!-- wp:template-part {"slug":"' . $part['slug'] . '","area":"' . $part['area'] . '","tagName":"' . $part['tag_name'] . '","className":"blocks-engine-shell-transport"} /-->' . "\n";
                 $wrapper = $part['placement']['template_wrappers']['archive'] ?? null;
                 $nestedShellMarkup .= $part['canonical_block_markup'];
                 if (is_array($wrapper) && is_string($wrapper['opening'] ?? null) && is_string($wrapper['closing'] ?? null)) $reference = $wrapper['opening'] . "\n" . $reference . $wrapper['closing'] . "\n";
                  if ('footer' === $part['area']) $after .= $reference; else $before .= $reference;
              }
              foreach ($parts as $part) {
                  if ('inline_shared_shell' !== ($part['placement']['kind'] ?? null) || !in_array($entity['archive']['source_path'], $part['placement']['source_paths'] ?? array(), true) || str_contains($content . $nestedShellMarkup, '"slug":"' . $part['slug'] . '"') || self::contentCarriesChrome($content, $part['area'])) continue;
                  $reference = '<!-- wp:template-part {"slug":"' . $part['slug'] . '","area":"' . $part['area'] . '","tagName":"' . $part['tag_name'] . '","className":"blocks-engine-shell-transport"} /-->' . "\n";
                  if ('footer' === $part['area']) $after .= $reference; else $before .= $reference;
              }
             $content = $before . $content . "\n" . $after;
             $template = $make($slug, $target, $content);
             $template['source_path'] = $entity['archive']['source_path'];
             if ('author' === $entity['kind']) $template['author_archive'] = array('slug' => $entity['slug'], 'source_route' => $entity['archive']['source_route']);
             elseif ('taxonomy_term' === $entity['kind']) $template['taxonomy_archive'] = array('taxonomy' => $entity['taxonomy'], 'slug' => $entity['slug'], 'source_route' => $entity['archive']['source_route']);
             elseif ('date' === $entity['kind']) $template['date_archive'] = array_intersect_key($entity['archive'], array('source_route' => true, 'query' => true));
             $template['reconciliation_identity'] = WordPressSitePlan::identity('template', $template['source_path'], $target);
             $template['content_hash'] = WordPressSitePlan::contentHash($content);
             $templates[] = $template;
         }
         // The first proven author supplies the native author fallback as well
         // as its source-specific template. Other authors retain their own
         // captured presentations through WordPress's author-nicename hierarchy.
         if (!array_filter($templates, static fn(array $template): bool => 'author' === $template['slug'])) {
             foreach ($templates as $template) if (isset($template['author_archive'])) {
                 $template['slug'] = 'author';
                 $template['target_path'] = 'templates/author.html';
                 $template['reconciliation_identity'] = WordPressSitePlan::identity('template', $template['source_path'], $template['target_path']);
                 $templates[] = $template;
                 break;
             }
         }
         if ($authorProfiles && !in_array('author', array_column($templates, 'slug'), true)) {
             // Use the archive frame and its shell bindings, with a listing query
             // that inherits WordPress's author constraint.
             $template = $make('author', 'templates/author.html', $markup('archive', author: true));
             $template['presentation_source_path'] = $authorQuery['source_path'] ?? null;
             $template['shell_frame'] = array_merge($frames['archive']['shells'] ?? array(), $fallbackBindings['archive'] ?? array());
             $templates[] = $template;
         }
         return $templates;
    }

    /**
     * Document chrome frames the post content (leading and trailing side
     * regions around the slot). A template whose frame already is the captured
     * document takes the regions inside it, where the source has them: a second
     * document box would repeat its scrolling and background. Any other
     * template's slot is replaced by the chrome, which keeps that slot's
     * attributes. A template without a slot keeps the chrome after its markup.
     */
    private static function withDocumentChrome(string $template, string $chrome): string
    {
        $slot = '<!-- wp:post-content /-->';
        $nodes = ShellCandidateDiscovery::blockNodes(new BlockMarkupIndex($chrome));
        $roots = ShellCandidateDiscovery::topLevelNodeIds($nodes);
        $children = 1 === count($roots) ? $nodes[$roots[0]]['children'] : array();
        if (array() !== $children) {
            $start = $nodes[$children[0]]['offset'];
            $end = $nodes[$children[count($children) - 1]]['end'];
            $opening = substr($chrome, 0, $start);
            $closing = substr($chrome, $end);
            $frame = trim($template);
            if (str_starts_with($frame, $opening) && str_ends_with($frame, $closing) && 1 === count((new BlockMarkupIndex($frame))->topLevel())) {
                $content = substr($frame, strlen($opening), strlen($frame) - strlen($opening) - strlen($closing));
                [$leading, $trailing] = explode($slot, substr($chrome, $start, $end - $start), 2);
                return $opening . $leading . $content . $trailing . $closing;
            }
        }
        $framed = preg_replace_callback('/<!-- wp:post-content(?:\s+\{.*?\})?\s*\/-->/', static fn(array $match): string => str_replace($slot, $match[0], $chrome), $template, 1, $count);
        return 1 === $count ? (string) $framed : $template . "\n" . $chrome;
    }

    /**
     * Store chrome that captured frames repeat byte for byte once, without
     * consolidating the surrounding templates: a decorative box, a scroll
     * marker or a skip control the frame places around the shell is stored
     * in a template part and each template references it in place. The
     * largest repeated subtree wins, so a run nested in shared chrome is not
     * stored twice. A subtree holding the content slot stays in the template,
     * which keeps every template's content landmark where it is. A frame
     * layer that wraps a shell part reference (a pinned layer around the
     * header) is chrome like any other: the shared part keeps the reference,
     * which WordPress renders where the template referenced the layer. Any
     * other template part reference stays in the template. A copy in post
     * content stays there; frame ownership is checked per template, so that
     * copy does not prevent the templates from sharing theirs.
     *
     * @param list<array<string,mixed>> $templates
     * @param list<array<string,mixed>> $parts
     * @param array<string,array{opening:string,closing:string,shells:list<string>}> $frames
     * @param array<string,mixed> $theme
     * @param array<string,true> $droppedClasses
     */
    public static function shareFrameChrome(array &$templates, array &$parts, array $frames, array &$theme, array $droppedClasses): void
    {
        $shells = array();
        foreach ($parts as $part) if (in_array($part['placement']['kind'] ?? null, array('entry_shell', 'shared_shell', 'inline_shared_shell'), true)) $shells[(string) $part['slug']] = true;
        $occurrences = array();
        foreach ($templates as $index => $template) {
            $frameMarkup = self::capturedFrameMarkup($template, $frames, $droppedClasses);
            if (null === $frameMarkup) continue;
            $markup = $template['canonical_block_markup'];
            foreach (ShellCandidateDiscovery::blockNodes(new BlockMarkupIndex($markup)) as $node) {
                $box = substr($markup, $node['offset'], $node['end'] - $node['offset']);
                // An image URL resolves the same in a part as in a template;
                // any other token stands for the template's own route.
                if (str_contains(str_replace(WordPressSitePlan::TOKEN_PREFIX, '', $box), '{{') || ShellCandidateDiscovery::containsMainLandmark($box)) continue;
                // A layer may carry shell part references, never another part,
                // and a bare reference stays the template's own.
                preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $box, $references);
                if (str_starts_with($box, '<!-- wp:template-part') || array() !== array_diff($references[1], array_keys($shells)) || substr_count($box, 'wp:template-part') !== count($references[1])) continue;
                // Header, footer and navigation landmarks belong to shell
                // extraction, and an inert holder (no content, no paint) is
                // owned by its page; neither is chrome to share here. A
                // landmark around a shell part reference is the wrapper shell
                // extraction left in the frame (its classes are route-owned):
                // frames that repeat it byte for byte share it like any layer.
                if (array() === $references[1] && 1 === preg_match('~"tagName":"(?:header|footer|nav)"|<(?:header|footer|nav)[\s>]|<!-- wp:navigation[\s/]~', $box)) continue;
                if (array() === $references[1] && ShellCandidateDiscovery::hasEmptyContent($box) && !str_contains($box, 'blocks-engine-empty-visual-group')) continue;
                if (!str_contains($frameMarkup, $box)) continue;
                $occurrences[$box][$index][] = array($node['offset'], $node['end']);
            }
        }
        uksort($occurrences, static fn(string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
        $used = array_fill_keys(array_column($parts, 'slug'), true);
        $claimed = array();
        $edits = array();
        foreach ($occurrences as $markup => $owners) {
            // A frame may repeat chrome (for example in device variants).
            // Keep each occurrence unless a larger shared part already holds it.
            foreach ($owners as $index => $ranges) {
                $owners[$index] = array_filter($ranges, static function (array $range) use ($claimed, $index): bool {
                    foreach ($claimed[$index] ?? array() as [$start, $end]) if ($range[0] >= $start && $range[1] <= $end) return false;
                    return true;
                });
            }
            $owners = array_filter($owners);
            if (count($owners) < 2) continue;
            $decoration = 1 === preg_match('~^<!-- wp:group \{[^>]*blocks-engine-empty-visual-group[^>]*--><div\b[^<>]*></div><!-- /wp:group -->$~D', $markup);
            $base = $decoration ? 'frame-decoration' : 'frame-chrome';
            $title = self::partTitle($markup, $decoration ? 'Frame decoration' : 'Frame chrome', array_column($parts, 'title'));
            $slug = $base;
            for ($suffix = 2; isset($used[$slug]); ++$suffix) $slug = $base . '-' . $suffix;
            $reference = '<!-- wp:template-part {"slug":"' . $slug . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
            if (strlen($reference) >= strlen($markup)) continue;
            $used[$slug] = true;
            $ownerSlugs = array();
            foreach ($owners as $index => $ranges) {
                $ownerSlugs[] = $templates[$index]['slug'];
                foreach ($ranges as $range) {
                    $claimed[$index][] = $range;
                    $edits[$index][$range[0]] = array($reference, $range[1] - $range[0]);
                }
            }
            $parts[] = self::sharedContentPart($slug, $title, $markup, $ownerSlugs, true);
            $theme['templateParts'][] = array('name' => $slug, 'title' => $title, 'area' => 'uncategorized');
        }
        foreach ($edits as $index => $replacements) {
            krsort($replacements);
            $markup = $templates[$index]['canonical_block_markup'];
            foreach ($replacements as $offset => [$reference, $length]) $markup = substr_replace($markup, $reference, $offset, $length);
            $templates[$index]['canonical_block_markup'] = $markup;
            $templates[$index]['content_hash'] = WordPressSitePlan::contentHash($markup);
        }
    }

    /**
     * Return the captured frame, not layout added by the lifecycle template.
     *
     * @param array<string,mixed> $template
     * @param array<string,array{opening:string,closing:string,shells:list<string>}> $frames
     * @param array<string,true> $droppedClasses
     */
    private static function capturedFrameMarkup(array $template, array $frames, array $droppedClasses): ?string
    {
        if ('generated_native_lifecycle' !== ($template['source_relation'] ?? null) || isset($template['source_path']) || empty($template['shell_frame'])) return null;
        $slug = $template['slug'];
        $frame = $frames[self::AUTHORED_PAGE === $slug ? 'page' : $slug] ?? null;
        return null === $frame ? null : UnreferencedEngineClasses::without($frame['opening'] . '<!-- wp:post-content /-->' . $frame['closing'], $droppedClasses);
    }

    /**
     * Store chrome that article templates repeat byte for byte once. Posts
     * whose captured chrome differs somewhere (a header control only some of
     * them have) keep their own templates, yet most of that chrome is the
     * same: a footer, a menu dialog, a logo. Each repeated subtree moves to a
     * template part that every owner references in place, largest first.
     * A captured archive template repeats the same chrome around its listing
     * and shares it with the articles and with other archives.
     *
     * Unlike a generic frame, these templates are wholly captured chrome, so
     * their landmarks and navigation are shared too, with any shell part they
     * reference. A generated page frame can share those same subtrees when
     * they belong to its capture, rather than to the generated layout.
     * The content slot, an archive's queries and a runtime-bound
     * block stay in the template, though the cards a query repeats are shared;
     * bindings are re-anchored on the shortened markup. A page may hold the
     * same box in its own content (a route whose header was not extracted):
     * that copy is the page's and stays there, and the templates still store
     * theirs once.
     *
     * @param list<array<string,mixed>> $templates
     * @param list<array<string,mixed>> $parts
     * @param array<string,true> $articleTemplates Slugs of the templates holding article chrome.
     * @param array<string,mixed> $theme
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @param array<string,array{opening:string,closing:string,shells:list<string>}> $frames
     * @param array<string,true> $droppedClasses
     * @return array{declarations:array<int,array<string,mixed>>,records:array<int,array<string,mixed>>}
     */
    public static function shareArticleChrome(array &$templates, array &$parts, array $articleTemplates, array &$theme, array $declarations, array $records, array $frames = array(), array $droppedClasses = array()): array
    {
        $bindings = array('declarations' => $declarations, 'records' => $records);
        $shells = array();
        foreach ($parts as $part) if (in_array($part['placement']['kind'] ?? null, array('entry_shell', 'shared_shell', 'inline_shared_shell'), true)) $shells[(string) $part['slug']] = true;
        $occurrences = array();
        $frameOnly = array();
        $sourceUses = array_count_values(array_filter(array_column($templates, 'source_path'), is_string(...)));
        foreach ($templates as $index => $template) {
            $archive = self::isCapturedArchive($template);
            $frame = null;
            if (!$archive && !isset($articleTemplates[$template['slug']])) {
                $frame = self::capturedFrameMarkup($template, $frames, $droppedClasses);
                if (null === $frame) continue;
                $frameOnly[$index] = true;
            }
            $markup = $template['canonical_block_markup'];
            $bound = isset($template['source_path']) ? PostChrome::postBoundBlockRanges($declarations, $records, $template) : array();
            // A binding names its document by source path, so it cannot follow
            // two templates of one source (the native author fallback).
            if (array() !== $bound && $sourceUses[$template['source_path']] > 1) continue;
            $nodes = ShellCandidateDiscovery::blockNodes(new BlockMarkupIndex($markup));
            // The listing is the archive's own: its captured page size is read
            // from the query in the template, and a part renders without the
            // query its pagination needs. A card needs only its post, which
            // the post template sets up around it, so archives share cards.
            $listings = $archive ? array_values(array_filter($nodes, static fn(array $node): bool => 1 === preg_match('~^(?:core/)?query$~D', $node['name']))) : array();
            foreach ($nodes as $node) {
                // Only a layout container accepts a template part: a button
                // row, list or menu takes its own item blocks.
                if (null !== $node['parent'] && 1 !== preg_match('~^(?:core/)?(?:group|column|cover|post-template)$|/layout-shell$~D', $nodes[$node['parent']]['name'])) continue;
                $box = substr($markup, $node['offset'], $node['end'] - $node['offset']);
                if (null !== $frame && (!str_contains($frame, $box) || str_contains(str_replace(WordPressSitePlan::TOKEN_PREFIX, '', $box), '{{'))) continue;
                if (str_starts_with($box, '<!-- wp:template-part') || ShellCandidateDiscovery::containsMainLandmark($box) || preg_match('~<!-- wp:(?:core/)?post-content[\s/]~', $box)) continue;
                if (!self::showsContent($box)) continue;
                // Featured backgrounds depend on the viewed post, but are
                // marked in block metadata rather than the binding records.
                if (str_contains($box, '"' . FeaturedBackground::MARKER . '":true')) continue;
                preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $box, $references);
                if (array() !== array_diff($references[1], array_keys($shells)) || substr_count($box, 'wp:template-part') !== count($references[1])) continue;
                foreach ($bound as $range) if ($range['offset'] < $node['end'] && $node['offset'] < $range['offset'] + $range['length']) continue 2;
                foreach ($listings as $listing) if ($listing['offset'] < $node['end'] && $node['offset'] < $listing['end'] && !self::inListingCard($nodes, $node, $listing)) continue 2;
                $occurrences[$box][$index][] = array($node['offset'], $node['end']);
            }
        }
        uksort($occurrences, static fn(string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
        $used = array_fill_keys(array_column($parts, 'slug'), true);
        $claimed = array();
        $edits = array();
        $shared = array();
        foreach ($occurrences as $markup => $owners) {
            // A template that repeats the box (a menu its header and its opened
            // overlay both show) references the part at each place.
            foreach ($owners as $index => $ranges) {
                $owners[$index] = array_filter($ranges, static function (array $range) use ($claimed, $index): bool {
                    foreach ($claimed[$index] ?? array() as [$start, $end]) if ($range[0] >= $start && $range[1] <= $end) return false;
                    return true;
                });
            }
            $owners = array_filter($owners);
            if (count($owners) < 2) continue;
            // Frame-only duplicates still belong to the frame pass. Do not
            // claim them here when a larger part already covered the article.
            if (array() === array_diff_key($owners, $frameOnly)) continue;
            $slug = 'article-chrome';
            for ($suffix = 2; isset($used[$slug]); ++$suffix) $slug = 'article-chrome-' . $suffix;
            $copies = array_sum(array_map(count(...), $owners));
            if (!self::worthSharing($markup, $slug, $copies)) continue;
            $reference = self::partReference($slug);
            $used[$slug] = true;
            foreach ($owners as $index => $ranges) foreach ($ranges as $range) {
                $claimed[$index][] = $range;
                $edits[$index][$range[0]] = array($reference, $range[1] - $range[0]);
            }
            $shared[] = self::sharedContentPart($slug, self::partTitle($markup, 'Article chrome', array_column(array_merge($parts, $shared), 'title')), $markup, array_map(static fn(int $index): string => $templates[$index]['slug'], array_keys($owners)), true);
        }
        if (array() === $shared || !BindingAnchors::rewriteDocuments($templates, $edits, $declarations, $records)) return $bindings;
        foreach ($shared as $part) {
            $parts[] = $part;
            $theme['templateParts'][] = array('name' => $part['slug'], 'title' => $part['title'], 'area' => $part['area']);
        }
        return array('declarations' => $declarations, 'records' => $records);
    }

    /**
     * Whether a block lies inside the card a listing query repeats per post.
     *
     * @param array<int,array<string,mixed>> $nodes
     * @param array<string,mixed> $node @param array<string,mixed> $listing
     */
    private static function inListingCard(array $nodes, array $node, array $listing): bool
    {
        for ($parent = $node['parent']; null !== $parent && $nodes[$parent]['offset'] > $listing['offset']; $parent = $nodes[$parent]['parent']) {
            if (1 === preg_match('~^(?:core/)?post-template$~D', $nodes[$parent]['name'])) return true;
        }
        return false;
    }

    /** Whether a template renders a captured archive route's own document. @param array<string,mixed> $template */
    private static function isCapturedArchive(array $template): bool
    {
        return isset($template['source_path']) && (isset($template['taxonomy_archive']) || isset($template['shared_tag_archives']) || isset($template['author_archive']) || isset($template['date_archive']));
    }

    /**
     * Whether a box shows text, media, a control, an image or a block the
     * server renders. One that does not (an empty layer, a zero-width
     * character) gives an owner nothing to edit in one place, so its copies
     * stay in the templates.
     */
    private static function showsContent(string $box): bool
    {
        if (str_contains($box, '/-->')) return true;
        $html = preg_replace('/<!--.*?-->/s', '', $box) ?? $box;
        if (1 === preg_match('/<(?:img|svg|picture|video|audio|canvas|iframe|embed|object|input|select|textarea|button|hr)\b|url\(/i', $html)) return true;
        $text = html_entity_decode(preg_replace('/<[^>]*>/', '', $html) ?? $html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return 1 === preg_match('/[^\s\p{Z}\p{Cf}]/u', $text);
    }

    /** Share only when the savings justify another file in the Site Editor. */
    public static function worthSharing(string $markup, string $slug = 'article-chrome', int $copies = 2): bool
    {
        $referenceBytes = strlen(self::partReference($slug));
        // Store one copy plus a reference at every original location.
        return ($copies - 1) * strlen($markup) > $copies * $referenceBytes;
    }

    private static function partReference(string $slug): string
    {
        return '<!-- wp:template-part {"slug":"' . $slug . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
    }

    /** Share the generated native title without replacing either lifecycle's layout. */
    public static function shareAuthoredTitle(array &$templates, array &$parts, array $pages): void
    {
        if (array_filter($pages, static fn(array $page): bool => 'post' === ($page['post_type'] ?? null))) return;
        $indexes = array_flip(array_column($templates, 'slug'));
        if (!isset($indexes['single'], $indexes[self::AUTHORED_PAGE])) return;
        $owners = array('single', self::AUTHORED_PAGE);
        if (1 !== preg_match(self::PAGE_TITLE, $templates[$indexes[self::AUTHORED_PAGE]]['canonical_block_markup'], $title)) return;
        $markup = $title[0];
        foreach ($owners as $owner) {
            $template = $templates[$indexes[$owner]];
            if ('generated_native_lifecycle' !== ($template['source_relation'] ?? null) || 1 !== substr_count($template['canonical_block_markup'], $markup)) return;
        }
        $reserved = array_fill_keys(array_column($parts, 'slug'), true);
        $slug = 'authored-title';
        for ($i = 2; isset($reserved[$slug]); ++$i) $slug = 'authored-title-' . $i;
        $reference = '<!-- wp:template-part {"slug":"' . $slug . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
        foreach ($owners as $owner) {
            $template =& $templates[$indexes[$owner]];
            $template['canonical_block_markup'] = str_replace($markup, $reference, $template['canonical_block_markup']);
            $template['content_hash'] = WordPressSitePlan::contentHash($template['canonical_block_markup']);
        }
        unset($template);
        $parts[] = self::sharedContentPart($slug, 'Content Title', $markup, $owners);
    }

    /** @param list<string> $owners @return array<string,mixed> */
    /**
     * Name a shared part after the words it shows, or the image it holds, so
     * an owner can tell the parts apart in the site editor.
     *
     * @param list<string> $taken
     */
    private static function partTitle(string $markup, string $fallback, array $taken): string
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $markup);
        $words = self::plainWords((string) preg_replace('/<[^>]*>/', ' ', $html));
        if ('' === $words && 1 === preg_match('/<img\b[^>]*\salt="([^"]+)"/', $html, $alt)) $words = self::plainWords($alt[1]);
        if (1 === preg_match('/^.{40}/u', $words)) $words = (string) preg_replace('/^(.{1,39})(?:\s.*|(?<=.{39}).*)$/u', '$1…', $words);
        $base = '' === $words ? $fallback : $words;
        $title = $base;
        for ($suffix = 2; in_array($title, $taken, true); ++$suffix) $title = $base . ' ' . $suffix;
        return $title;
    }

    private static function plainWords(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private static function sharedContentPart(string $slug, string $title, string $markup, array $owners, bool $unwrapped = false): array
    {
        $source = 'wordpress-site-plan/parts/' . $slug . '.html';
        return array(
            'source_path' => $source,
            'slug' => $slug,
            'title' => $title,
            'post_type' => 'wp_template_part',
            'parent_source_path' => '',
            'entrypoint' => false,
            'area' => 'uncategorized',
            'tag_name' => 'div',
            'placement' => array('kind' => 'shared_template_content', 'template_slugs' => $owners) + ($unwrapped ? array('unwrap_frontend' => true) : array()),
            'canonical_block_markup' => $markup,
            'metadata' => array(),
            'document_metadata' => array('source_context' => array('source_path' => $source, 'kind' => 'template_part'), 'title' => $title, 'title_declaration' => array('order' => 0, 'placement' => 'head'), 'meta' => array(), 'links' => array(), 'scripts' => array()),
            'provenance' => array(),
            'reconciliation_identity' => WordPressSitePlan::identity('template-part', $source, 'parts/' . $slug . '.html'),
            'content_hash' => WordPressSitePlan::contentHash($markup),
        );
    }

    /**
     * A captured archive restores extracted chrome, not the generic archive's
     * fallback. The part of a route population, or of one route's device
     * copies, binds its routes' override templates; a route that projects onto
     * an archive renders through its archive template instead, which restores
     * that part.
     */
    private static function archiveOwnsBoundShell(string $sourcePath, array $part): bool
    {
        return (in_array('archive', $part['placement']['template_slugs'] ?? array(), true) || in_array($part['provenance']['reason'] ?? null, array('route_population', 'route_device_bundle'), true))
            && 'native_template_fallback' !== ($part['provenance']['reason'] ?? null)
            && isset($part['provenance']['sources'][$sourcePath]);
    }

    /**
     * Report mismatches between references and placement. Every template
     * a part binds (its placement's template slugs, the
     * route overrides it applies to, the archives it covers, and for an inline
     * shell the templates whose frame or archive carries it) references it at
     * least once and at most once per captured document copy (shared template
     * content as often as the template repeats it), unless the content already
     * carries that chrome. Any other template must not
     * reference it.
     *
     * @param array<string,mixed> $part @param array<string,mixed> $plan @param array<string,bool> $overrideTemplateSlugs
     * @return list<array{template_slug:string,part_slug:string,area:string,reference_count:int,allowed_reference_count:int,expected:bool}>
     */
    public static function partBindingMismatches(array $part, array $plan, array $overrideTemplateSlugs): array
    {
        // A shell reference held by shared frame chrome renders where the
        // template references that chrome, so it binds the template there.
        $inlined = empty($part['placement']['unwrap_frontend']) ? self::unwrappedParts($plan) : array();
        $boundTemplates = 'shared_template_content' === ($part['placement']['kind'] ?? null) ? $part['placement']['template_slugs'] : array();
        if (in_array($part['placement']['kind'] ?? null, array('entry_shell', 'shared_shell'), true)) {
            $boundTemplates = $part['placement']['template_slugs'] ?? array();
            foreach (array_keys($overrideTemplateSlugs) as $slug) {
                if (TemplateSlugs::partBindsTemplate($part, $slug)) $boundTemplates[] = $slug;
            }
        }
        $archives = array_merge($plan['taxonomy_entities'], $plan['author_entities']);
        $dateTemplates = array_column(array_filter($plan['templates'], static fn(array $template): bool => isset($template['date_archive']) || ('date' === $template['slug'] && !isset($template['template_surface']))), 'slug', 'source_path');
        foreach ($plan['date_archives'] ?? array() as $entity) {
            if (isset($dateTemplates[$entity['archive']['source_path']])) $archives[] = $entity + array('kind' => 'date');
        }
        foreach ($archives as $entity) {
            if (!isset($entity['archive']) || !self::archiveOwnsBoundShell($entity['archive']['source_path'], $part)) continue;
            $boundTemplates[] = $entity['archive']['shared_template'] ?? $dateTemplates[$entity['archive']['source_path']] ?? TemplateSlugs::forArchive($entity);
            if ('author' === $entity['kind']) foreach ($plan['templates'] as $template) {
                if ('author' === $template['slug'] && ($template['source_path'] ?? null) === $entity['archive']['source_path']) $boundTemplates[] = 'author';
            }
        }
        if ('inline_shared_shell' === ($part['placement']['kind'] ?? null)) foreach ($plan['templates'] as $template) if (in_array($part['slug'], $template['shell_frame'] ?? array(), true)) $boundTemplates[] = $template['slug'];
        if ('inline_shared_shell' === ($part['placement']['kind'] ?? null)) foreach ($archives as $entity) if (isset($entity['archive']) && in_array($entity['archive']['source_path'], $part['placement']['source_paths'] ?? array(), true)) foreach ($plan['templates'] as $template) if (($template['source_path'] ?? null) === $entity['archive']['source_path'] && (($entity['archive']['shared_template'] ?? $dateTemplates[$entity['archive']['source_path']] ?? TemplateSlugs::forArchive($entity)) === ($template['slug'] ?? null) || ('author' === $entity['kind'] && 'author' === ($template['slug'] ?? null))) && str_contains(strtr($template['canonical_block_markup'], $inlined), '"slug":"' . $part['slug'] . '"')) $boundTemplates[] = $template['slug'];
        // The new-page template renders the page lifecycle's shell. Shared
        // content already lists every template it was taken from.
        if ('shared_template_content' !== ($part['placement']['kind'] ?? null) && in_array('page', $boundTemplates, true)) $boundTemplates[] = self::AUTHORED_PAGE;
        $mismatches = array();
        foreach ( $plan['templates'] as $template ) {
            $markup = strtr($template['canonical_block_markup'], $inlined);
            $references = substr_count($markup, '"slug":"' . $part['slug'] . '"');
            $bindingSlug = 'author' === $template['slug'] && array_key_exists('presentation_source_path', $template) ? 'archive' : $template['slug'];
            // An inline shell is bound where it sits, so a template that
            // keeps every captured document copy binds it once per copy.
            // Shared footer content is also referenced once per footer its
            // source document authors, as extraction recorded.
            // Shared template content replaces every place the template holds it.
            $allowed = match ($part['placement']['kind'] ?? null) {
                'inline_shared_shell' => max(self::documentCopyCount($template['canonical_block_markup']), (int) ($part['placement']['references_per_source'][$template['source_path'] ?? ''] ?? 0)),
                'shared_template_content' => PHP_INT_MAX,
                default => 1,
            };
            $contentOwnsChrome = self::contentCarriesChrome($markup, $part['area']);
            foreach ($plan['pages'] as $page) if (TemplateSlugs::forPage($page) === $template['slug'] && self::pageRetainsChrome($page, $part)) $contentOwnsChrome = true;
            if (0 === $references && $contentOwnsChrome) continue;
            $boundHere = in_array($template['slug'], $boundTemplates, true) || in_array($bindingSlug, $boundTemplates, true);
            $allowed = $boundHere ? $allowed : 0;
            if (($boundHere && 0 === $references) || $references > $allowed) {
                $mismatches[] = array(
                    'template_slug' => $template['slug'],
                    'part_slug' => $part['slug'],
                    'area' => $part['area'],
                    'reference_count' => $references,
                    'allowed_reference_count' => $allowed,
                    'expected' => $boundHere,
                );
            }
        }
        return $mismatches;
    }

    /** Rendered elements rooting a captured document copy; at least one. */
    private static function documentCopyCount(string $markup): int
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $markup);
        $copies = 0;
        if (preg_match_all('/<[a-z][a-z0-9-]*\\s[^>]*?\\bclass="([^"]*)"/i', $html, $matches)) {
            foreach ($matches[1] as $classes) {
                if (array_filter(preg_split('/\\s+/', $classes) ?: array(), ShellCandidateDiscovery::isResponsiveVariantClass(...))) ++$copies;
            }
        }

        return max(1, $copies);
    }
}
