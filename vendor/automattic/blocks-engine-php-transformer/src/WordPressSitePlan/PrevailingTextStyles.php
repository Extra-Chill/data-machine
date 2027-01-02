<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/**
 * Root text and link styles for text the source never wrote.
 *
 * A builder often sets a base on `body` (10px Arial) that no reader sees,
 * because every text element states its own family and size. Stated in
 * theme.json, that base styles exactly the text without captured styles: a
 * new page, search results, the 404, a plugin's pages. So when next to none
 * of the site's body text renders the source's root value, theme.json states
 * the value most of it does, and the link colour most text links have. A
 * source without a root family leaves the browser's, which is judged alike.
 *
 * Captured text may still measure from the source's base (an `em` line, a
 * strut). A stylesheet only captured documents load gives it back to them,
 * and one only the other routes load gives it to the captured chrome they
 * render. Both leave out the text blocks an owner adds beside captured ones,
 * which read the theme's text as on a new page. Each value yields once the
 * owner changes it in Global Styles.
 *
 * @internal
 */
final class PrevailingTextStyles
{
    /** The share of body text up to which the source's root value counts as unseen. */
    private const UNSEEN_SHARE = 0.1;

    /**
     * The browser's `h1` size. Text as large is display text, whatever its
     * element: a page can hold more of it than of the text it introduces.
     */
    private const DISPLAY_SIZE_PX = 32;

    /** The WCAG ratio body text needs. */
    private const READABLE_CONTRAST = 4.5;

    private const FIELDS = array('font_family' => 'fontFamily', 'font_size' => 'fontSize', 'line_height' => 'lineHeight');

    private const ASSET_PREFIX = 'engine-support-source-text-';

    /** Where Global Styles holds the value that replaces each declaration. */
    private const GLOBAL_STYLES = array(
        'font-family' => array('typography', 'fontFamily'),
        'font-size' => array('typography', 'fontSize'),
        'line-height' => array('typography', 'lineHeight'),
        'color' => array('elements', 'link', 'color', 'text'),
    );

    /**
     * Template parts of captured chrome; the generated title is a part too.
     * Only parts beside the content: one inside a captured block takes its
     * text from that block, as on the frontend, which renders it without its
     * wrapper. The editor keeps the wrapper and loads this rule on every page.
     */
    private const CHROME = '.wp-block-template-part:where(:where(.wp-site-blocks,.wp-site-blocks :has(main))>*):not(:has(>.wp-block-post-title))';

    /**
     * The outermost captured chrome of a shell frame: what stands beside the
     * template's main content. The frontend renders those parts without
     * their wrapper.
     */
    private const FRAME_CHROME = ':where(.wp-site-blocks :has(main))>:where(:not(main,:has(main),.wp-block-template-part))';

    /** The blocks that hold an owner's text, whose class WordPress renders. */
    private const TEXT_BLOCKS = array('paragraph', 'list', 'buttons', 'quote', 'table', 'details', 'image');

    /**
     * @param array<string,mixed> $theme theme.json with the prevailing values stated.
     * @param array<string,string> $source The source's root values the theme no longer states, by usage field.
     * @param bool $link Whether the theme states a link colour the source does not.
     */
    private function __construct(public readonly array $theme, private readonly array $source, private readonly bool $link)
    {
    }

    /**
     * Null when the source's own root text is what its pages show.
     *
     * @param array<string,mixed> $theme Projected theme.json.
     * @param array<string,array<string,mixed>> $usageBySource
     * @param array<int,array<string,mixed>> $documents
     * @param array<int,array<string,mixed>> $assets Source stylesheets.
     */
    public static function decide(array $theme, array $usageBySource, array $documents, array $assets, DesignSystem $system): ?self
    {
        $runs = $families = $sizes = $links = array();
        foreach ($usageBySource as $usage) {
            $rows = array_filter($usage['text'] ?? array(), static fn(array $row): bool => empty($row['conditional']) && ($row['weight'] ?? 0) > 0);
            $body = array_filter($rows, static fn(array $row): bool => 'body' === ($row['role'] ?? null));
            $mass = array_sum(array_column($body, 'weight'));
            // Every document has equal say.
            foreach ($body as $row) $runs[] = array('family' => DesignSystem::familyKey((string) $row['font_family']), 'size' => CssLength::format((float) $row['font_size_px']), 'share' => $row['weight'] / $mass) + $row;
            $rows = array_filter($rows, static fn(array $row): bool => 'link' === ($row['role'] ?? null) && null !== CssColor::hex((string) $row['color']));
            $mass = array_sum(array_column($rows, 'weight'));
            foreach ($rows as $row) $links[CssColor::hex($row['color'])] = ($links[CssColor::hex($row['color'])] ?? 0) + $row['weight'] / $mass;
        }
        if (array() === $runs) return null;
        $total = array_sum(array_column($runs, 'share'));
        $read = array_filter($runs, static fn(array $run): bool => $run['font_size_px'] < self::DISPLAY_SIZE_PX) ?: $runs;
        foreach ($read as $run) {
            $families[$run['family']] = ($families[$run['family']] ?? 0) + $run['share'];
            $sizes[$run['size']] = ($sizes[$run['size']] ?? 0) + $run['share'];
        }
        $loaded = HeadingElementStyles::loadedFamilies($documents, $assets);
        $stacks = array_column($system->fontFamilies, 'fontFamily', 'key');
        $families = array_filter($families, static fn(string $key): bool => isset($stacks[$key]) && HeadingElementStyles::painted($stacks[$key], $loaded), ARRAY_FILTER_USE_KEY);

        $typography = is_array($theme['styles']['typography'] ?? null) ? $theme['styles']['typography'] : array();
        $source = array();
        $family = self::literal($typography['fontFamily'] ?? null, array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug'));
        $key = DesignSystem::familyKey($family);
        if (('' !== $family || self::browserFamily($usageBySource)) && array() !== $families && self::unseen($runs, 'family', $key, $total)) {
            $key = self::first($families);
            $source['font_family'] = $typography['fontFamily'] ?? 'initial';
            $typography['fontFamily'] = 'var:preset|font-family|' . $system->fontFamilySlug($stacks[$key]);
        }
        $size = CssLength::toPx(self::literal($typography['fontSize'] ?? null, array_column($theme['settings']['typography']['fontSizes'] ?? array(), 'size', 'slug')), $system->rootPx);
        if (null !== $size && self::unseen($runs, 'size', CssLength::format($size), $total)) {
            // The size the prevailing family is read at, where it has one.
            $ofFamily = array();
            foreach ($read as $run) if ($run['family'] === $key) $ofFamily[$run['size']] = ($ofFamily[$run['size']] ?? 0) + $run['share'];
            $value = self::first(array() === $ofFamily ? $sizes : $ofFamily);
            $slug = $system->fontSizeSlug($value);
            $source['font_size'] = $typography['fontSize'];
            $typography['fontSize'] = null === $slug ? $value : 'var:preset|font-size|' . $slug;
            $size = CssLength::toPx($value);
        }
        if (array() === $source) return null;
        if (null !== $size && is_string($typography['lineHeight'] ?? null)) {
            $heights = array();
            foreach ($runs as $run) {
                if ($run['family'] !== $key || $run['size'] !== CssLength::format($size)) continue;
                $height = self::unitless((string) ($run['line_height'] ?? ''), $size);
                if (null !== $height) $heights[$height] = ($heights[$height] ?? 0) + $run['share'];
            }
            $height = array() === $heights ? null : self::first($heights);
            if (null !== $height && $height !== $typography['lineHeight']) {
                $source['line_height'] = $typography['lineHeight'];
                $typography['lineHeight'] = $height;
            }
        }
        $theme['styles']['typography'] = $typography;

        $color = array() === $links ? null : self::first($links);
        $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
        $background = self::literal($theme['styles']['color']['background'] ?? '#ffffff', $palette);
        $link = null !== $color && 2 * $links[$color] > array_sum($links) && !isset($theme['styles']['elements']['link']['color']['text'])
            && (CssColor::contrastRatio($color, $background) ?? 0) >= self::READABLE_CONTRAST && !self::statesPlainLink($assets);
        if ($link) {
            $slug = $system->colorSlug($color);
            $theme['styles']['elements']['link']['color']['text'] = null === $slug ? $color : 'var:preset|color|' . $slug;
        }
        return new self($theme, $source, $link);
    }

    /**
     * A theme with the root text and link colour captured documents render,
     * which is what their own declarations compare against.
     *
     * @param array<string,mixed> $theme
     * @return array<string,mixed>
     */
    public function captured(array $theme): array
    {
        foreach ($this->source as $field => $value) $theme['styles']['typography'][self::FIELDS[$field]] = $value;
        if ('initial' === ($this->source['font_family'] ?? null)) unset($theme['styles']['typography']['fontFamily']);
        if ($this->link) unset($theme['styles']['elements']['link']['color']);
        return $theme;
    }

    /**
     * The stylesheets that give captured documents and chrome the source's
     * base, each with the documents that load it, or null for the routes
     * without captured styles.
     *
     * The rules outrank Global Styles (`:root :where(body)`, 0,1,0; `a`,
     * 0,0,1) and no class rule of the source.
     *
     * @param list<string> $documents Captured documents.
     * @param array<string,string> $markups Every captured document's block markup.
     * @param list<string> $shared Block markup any document can render.
     * @param array<string,list<string>> $raised Documents whose own body declarations outrank Global Styles, by usage field.
     * @return list<array{asset:array<string,mixed>,sources:list<string>|null}>
     */
    public function stylesheets(array $documents, array $markups, array $shared, array $raised): array
    {
        $captured = array_map(self::textBlockSelectors(...), $markups);
        $chrome = self::textBlockSelectors(implode("\n", $shared));
        // Posts' bylines split around their date after these sheets are made.
        $covering = self::covering(array_merge_recursive($chrome, array('paragraph' => array(array('.' . PostBlocks::SPLIT_COPY_CLASS))), ...array_values($captured)));
        $sources = array();
        foreach ($documents as $document) {
            $values = array_filter($this->source, static fn(string $field): bool => !in_array($document, $raised[$field] ?? array(), true), ARRAY_FILTER_USE_KEY);
            $css = array() === $values ? '' : 'body:not(.be-c-0){' . self::declarations($values) . "}\n";
            if ($this->link) $css .= "a:where(:not(.wp-element-button)):not(be-t-0){color:revert}\n";
            if ('' !== $css) $css .= $this->addedText($covering, array_merge_recursive($chrome, $captured[$document] ?? array()), $values);
            if ('' !== $css) $sources[$css][] = $document;
        }
        $other = self::CHROME . '{' . self::declarations($this->source) . "}\n";
        // A layer yields to every size and family the chrome states itself.
        $other .= '@layer blocks-engine-source-text{' . self::FRAME_CHROME . '{' . self::declarations($this->source) . "}}\n";
        if ($this->link) $other .= ':where(' . self::CHROME . ',' . self::FRAME_CHROME . ") a:where(:not(.wp-element-button)):not(be-t-0){color:revert}\n";
        // The group that stands for a captured body restates its base, and
        // the generated templates wrap their content in it too.
        $other .= '[' . EngineMarker::DEVICE_SCOPE_ATTRIBUTE . ']:where(:not(.wp-block-template-part *)){' . self::declarations(array_fill_keys(array_keys($this->source), 'inherit')) . "}\n";
        // An owner's copy of a captured page renders here.
        $other .= $this->addedText($covering, array_merge_recursive($chrome, ...array_values($captured)), $this->source);
        $sheets = array(array('asset' => self::asset($other), 'sources' => null));
        foreach ($sources as $css => $loaders) $sheets[] = array('asset' => self::asset($css), 'sources' => $loaders);
        return $sheets;
    }

    /**
     * The theme's text for the blocks an owner adds: text blocks with none of
     * the classes captured ones carry. A captured block without a class is
     * known by the block that holds it. One whose holder has no class either
     * cannot be told apart, so its type keeps the source's base.
     *
     * Font values yield to every rule and Global Styles; the link colour ranks
     * with the revert it replaces.
     *
     * @param list<string> $covering
     * @param array<string,list<list<string>>> $captured Selector lists by block.
     * @param array<string,string> $values The source values the sheet states.
     */
    private function addedText(array $covering, array $captured, array $values): string
    {
        $blocks = array_filter(self::TEXT_BLOCKS, static fn(string $block): bool => !in_array(array(), $captured[$block] ?? array(), true));
        if (array() === $blocks) return '';
        $added = ':where(' . implode(',', array_map(static fn(string $block): string => '.wp-block-' . $block, $blocks)) . ')';
        if (array() !== $covering) $added .= ':where(:not(' . implode(',', $covering) . '))';
        $text = array();
        foreach (array_keys($values) as $field) {
            $value = $this->theme['styles']['typography'][self::FIELDS[$field]] ?? null;
            if (is_string($value) && '' !== $value) $text[$field] = $value;
        }
        $css = array() === $text ? '' : $added . '{' . self::declarations($text) . "}\n";
        $link = $this->link ? $this->theme['styles']['elements']['link']['color']['text'] ?? null : null;
        return is_string($link) ? $css . $added . ' a:where(:not(.wp-element-button)):not(be-t-0){' . self::declarations(array('color' => $link)) . "}\n" : $css;
    }

    /**
     * The selectors that match each text block in the markup, by block: its
     * own classes, or without any, its place inside the block that holds it.
     *
     * @return array<string,list<list<string>>>
     */
    private static function textBlockSelectors(string $markup): array
    {
        $selectors = $open = array();
        foreach ((new BlockMarkupIndex($markup))->tokens() as $token) {
            if ($token['closing']) {
                array_pop($open);
                continue;
            }
            $attributes = json_decode($token['attributes'], true);
            preg_match_all('/(?<!\S)-?[A-Za-z_][\w-]*(?!\S)/', is_array($attributes) && is_string($attributes['className'] ?? null) ? $attributes['className'] : '', $names);
            $own = array_map(static fn(string $class): string => '.' . $class, $names[0]);
            if (in_array($token['name'], self::TEXT_BLOCKS, true)) {
                $selectors[$token['name']][] = $own ?: array_map(static fn(string $holder): string => $holder . '>*', end($open) ?: array());
            }
            if (!$token['self_closing']) $open[] = $own;
        }
        return $selectors;
    }

    /**
     * A few selectors of which every list holds at least one.
     *
     * @param array<string,list<list<string>>> $blocks Selector lists by block.
     * @return list<string>
     */
    private static function covering(array $blocks): array
    {
        $covering = array();
        $lists = array_filter(array_merge(...array_values($blocks)));
        while (array() !== $lists) {
            $covering[] = $class = self::first(array_count_values(array_merge(...array_map(array_unique(...), array_values($lists)))));
            $lists = array_filter($lists, static fn(array $list): bool => !in_array($class, $list, true));
        }
        sort($covering, SORT_STRING);
        return $covering;
    }

    /**
     * Whether an asset is one of these sheets. They read the theme's presets
     * and differ from its defaults by design, so binding must leave them be:
     * it would take the reads for the source's own and drop the restated font.
     *
     * @param array<string,mixed> $asset
     */
    public static function owns(array $asset): bool
    {
        return 'engine-support' === ($asset['source'] ?? null) && str_contains((string) ($asset['target_path'] ?? ''), '/' . self::ASSET_PREFIX);
    }

    /**
     * Whether a stylesheet gives captured documents the source's base, rather
     * than the captured chrome of the other routes.
     *
     * @param array<string,mixed> $asset
     */
    public static function isCapturedBase(array $asset): bool
    {
        return self::owns($asset) && !str_contains((string) ($asset['content'] ?? ''), self::CHROME . '{');
    }

    /**
     * A page can be served in the context of a captured document it is not (a
     * store's cart in a product's), and a view of its own (a new post, a 404)
     * borrows one's stylesheets, for the design that document carries. Its own
     * content is still the site's, so it reads the theme's text and only the
     * chrome beside it the source's.
     *
     * @param array<string,mixed> $asset
     */
    public static function ownPageCondition(string $condition, array $asset): string
    {
        $borrowed = '-1 === $blocks_engine_page_id || ( is_page() && get_queried_object_id() !== $blocks_engine_page_id )';

        return self::isCapturedBase($asset) ? "! ( {$borrowed} ) && ( {$condition} )" : "( {$borrowed} ) || ( {$condition} )";
    }

    /**
     * Theme code that drops a source value from these stylesheets once the
     * owner's Global Styles state another one than the theme, so the text that
     * inherits it follows the owner. The sheet then prints inline, in its own
     * place, with the values the owner left alone; `inherit` already follows.
     *
     * Runs on the front end and for the editor canvas, after both enqueue.
     *
     * @param array<int,array<string,mixed>> $enqueues
     */
    public static function restyleRuntime(array $enqueues): string
    {
        $paths = array();
        foreach ($enqueues as $enqueue) {
            $path = (string) $enqueue['asset']['target_path'];
            if (!str_contains($path, '/' . self::ASSET_PREFIX)) continue;
            foreach (array('', 'blocks-engine-editor-') as $prefix) $paths[$prefix . $enqueue['handle']] = $path;
        }
        if (array() === $paths) return '';
        return strtr(<<<'PHP'
add_action( 'enqueue_block_assets', static function (): void {
    $theme = wp_get_global_styles( array(), array( 'origin' => 'base' ) ); $current = wp_get_global_styles(); $restyled = array();
    foreach ( __VALUES__ as $property => $path ) if ( _wp_array_get( $theme, $path ) !== _wp_array_get( $current, $path ) ) $restyled[] = $property;
    if ( array() === $restyled ) return;
    foreach ( __PATHS__ as $handle => $path ) {
        // The editor's two passes share their registered styles.
        if ( ! wp_style_is( $handle ) || false === wp_styles()->registered[ $handle ]->src ) continue;
        $css = file_get_contents( get_theme_file_path( $path ) ); if ( false === $css ) continue;
        wp_styles()->registered[ $handle ]->src = false;
        wp_add_inline_style( $handle, preg_replace( '/(?<=[{;])\s*(?:' . implode( '|', $restyled ) . ')\s*:(?!\s*inherit\b)[^;}]*;?/', '', $css ) );
    }
}, 20 );
PHP, array('__VALUES__' => BootstrapData::literal(self::GLOBAL_STYLES), '__PATHS__' => BootstrapData::literal($paths)));
    }

    /** @param array<string,string> $values */
    private static function declarations(array $values): string
    {
        $declarations = array();
        foreach ($values as $field => $value) $declarations[] = str_replace('_', '-', $field) . ':' . preg_replace('/^var:preset\|([\w-]+)\|([\w-]+)$/', 'var(--wp--preset--$1--$2)', $value);
        return implode(';', $declarations);
    }

    /** @return array<string,mixed> */
    private static function asset(string $css): array
    {
        $hash = hash('sha256', $css);
        $path = 'assets/css/' . self::ASSET_PREFIX . substr($hash, 0, 16) . '.css';
        return array('source' => 'engine-support', 'path' => $path, 'target_path' => $path, 'kind' => 'css', 'role' => 'stylesheet', 'stylesheet_placement' => 'after-author', 'stylesheet_target' => 'both', 'mime_type' => 'text/css', 'media_type' => 'text/css', 'bytes' => strlen($css), 'encoding' => 'utf-8', 'binary' => false, 'content' => $css, 'hash' => $hash, 'source_hash' => $hash);
    }

    /**
     * Whether no document gives its root a family, under any condition.
     *
     * @param array<string,array<string,mixed>> $usageBySource
     */
    private static function browserFamily(array $usageBySource): bool
    {
        foreach ($usageBySource as $usage) if ('' !== (string) ($usage['root']['font_family'] ?? '') || in_array('font-family', $usage['root']['conditional'] ?? array(), true)) return false;
        return true;
    }

    /** @param list<array<string,mixed>> $runs */
    private static function unseen(array $runs, string $field, string $value, float $total): bool
    {
        $share = 0;
        foreach ($runs as $run) if ($value === $run[$field]) $share += $run['share'];
        return $share <= self::UNSEEN_SHARE * $total;
    }

    /** @param array<string,int|float> $votes */
    private static function first(array $votes): string
    {
        ksort($votes, SORT_STRING);
        arsort($votes, SORT_NUMERIC);
        return (string) array_key_first($votes);
    }

    /** A line height as the multiple other sizes can follow, or null. */
    private static function unitless(string $value, float $size): ?string
    {
        if ('normal' === $value) return $value;
        if (1 !== preg_match('/^(\d*\.?\d+)(em|%|px)?$/', $value, $match)) return null;
        $number = (float) $match[1] / match ($match[2] ?? '') { '%' => 100, 'px' => $size, default => 1 };
        return $number > 0 ? (string) round($number, 3) : null;
    }

    /**
     * Whether a source rule colours links by tag alone. Restoring the
     * browser's link colour on captured documents would outrank it.
     *
     * @param array<int,array<string,mixed>> $assets
     */
    private static function statesPlainLink(array $assets): bool
    {
        $states = false;
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$states): void {
                if ($states || null === PresetValues::declared(PresetValues::declarationPairs($body), 'color')) return;
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                    $selector = (string) preg_replace('/:where\((?:[^()]++|\((?:[^()]++)*\))*\)/', '', $selector);
                    if (1 === preg_match('/(?:^|[\s>+~])(?:a|\*)\s*$/i', $selector) && 1 !== preg_match('/[.#\[:]/', $selector)) $states = true;
                }
            });
        }
        return $states;
    }

    /** @param array<string,string> $presets By slug. */
    private static function literal(mixed $value, array $presets): string
    {
        if (!is_string($value)) return '';
        return 1 === preg_match('/^var:preset\|[\w-]+\|([\w-]+)$/', $value, $match) ? (string) ($presets[$match[1]] ?? '') : $value;
    }
}
