<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontFamily;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;

/**
 * Heading element styles that state what the captured pages render.
 *
 * A source's bare `h1` rule is often a default no page shows, because a
 * class on every visible heading overrides it. Projected to theme.json it
 * would style exactly the headings the source never had: the title of a new
 * page, the 404, a heading added in the editor. So each level states the
 * family, size, weight, line height and colour that most pages render for it
 * (every page has equal say, a strict majority decides). WordPress prints no
 * `@mobile` or `@tablet` state of a heading element, so the phone size is part
 * of the value: a `clamp()` between it and the resting size.
 *
 * A captured heading that did follow the bare rule keeps its look: its own
 * values move onto its block, where the editor shows them. When one of them
 * cannot be stated on a block, the level keeps the source's value.
 *
 * Where the source's root text is a base no page shows (PrevailingTextStyles),
 * the browser's heading sizes, multiples of that base, mean nothing. Every
 * level then states the middle size its pages render.
 *
 * A family is never stated when no page can paint it: the source names a
 * font it neither loads nor gives a fallback for.
 *
 * @internal
 */
final class HeadingElementStyles
{
    private const FIELDS = array(
        'font_family' => array('typography', 'fontFamily', 'font-family'),
        'font_size' => array('typography', 'fontSize', 'font-size'),
        'font_weight' => array('typography', 'fontWeight', 'font-weight'),
        'line_height' => array('typography', 'lineHeight', 'line-height'),
        'color' => array('color', 'text', 'color'),
    );

    /** Families a browser paints without a font file, beside the CSS generic ones. */
    private const SYSTEM_FAMILIES = array(
        'serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', 'ui-serif', 'ui-sans-serif', 'ui-monospace', 'ui-rounded', '-apple-system', 'blinkmacsystemfont',
        'arial', 'arial black', 'courier', 'courier new', 'georgia', 'helvetica', 'helvetica neue', 'impact', 'segoe ui', 'tahoma', 'times', 'times new roman', 'trebuchet ms', 'verdana',
    );

    /** The WCAG ratio large text needs. */
    private const READABLE_CONTRAST = 3.0;

    /** Heading attributes that style it, rather than place or name one heading. */
    private const LOOK_ATTRIBUTES = array('className' => true, 'textColor' => true, 'fontSize' => true, 'fontFamily' => true, 'textAlign' => true);

    /**
     * @param array<string,mixed> $theme theme.json with the heading elements stated.
     * @param array<string,array<string,array<string,array<string,string>>>> $pins Values a document's headings keep, by source path, heading key, viewport (`` or a theme.json state) and field.
     * @param array<string,true> $unreadable Heading keys whose colour does not read on the theme background.
     */
    private function __construct(public readonly array $theme, private readonly array $pins, private readonly array $unreadable)
    {
    }

    /**
     * @param array<string,mixed> $theme Projected theme.json.
     * @param array<string,array<string,mixed>> $usageBySource
     * @param array<string,string> $markups Block markup by source path.
     * @param array<int,array<string,mixed>> $documents
     * @param array<int,array<string,mixed>> $assets Source stylesheets, before theme.json took their font faces.
     * @param bool $rootReplaced Whether the theme states other root text than the source's.
     */
    public static function decide(array $theme, array $usageBySource, array $markups, array $documents, array $assets, DesignSystem $system, bool $rootReplaced = false): self
    {
        $viewports = self::viewports($theme);
        $loaded = self::loadedFamilies($documents, $assets);
        $switched = self::switched($assets);
        $headings = array();
        foreach ($usageBySource as $source => $usage) foreach ($usage['heading_typography'] ?? array() as $row) {
            if (!is_array($row['presentation'] ?? null)) continue;
            $level = (int) $row['level'];
            $headings[$level][(string) $source][] = array('key' => self::key($level, (string) ($row['classes'] ?? '')), 'presentation' => $row['presentation'], 'chrome' => !empty($row['chrome']));
        }
        $background = self::literal((string) ($theme['styles']['color']['background'] ?? '#ffffff'), $theme);
        $unreadable = array();
        foreach ($headings[1] ?? array() as $rows) foreach ($rows as $row) foreach ($row['presentation']['color'] as [, $color]) {
            if (null !== $color && (CssColor::contrastRatio($color, $background) ?? 21) < self::READABLE_CONTRAST) $unreadable[$row['key']] = true;
        }
        $pins = array();
        foreach ($headings as $level => $sources) {
            $element = 'h' . $level;
            foreach (self::FIELDS as $field => [$group, $name, $property]) {
                if (isset($switched[$level][$property])) continue;
                $stated = $rootReplaced && 'font_size' === $field ? self::middle($sources, $viewports) : self::majority($sources, $field, $viewports);
                $before = $theme['styles']['elements'][$element][$group][$name] ?? $theme['styles']['elements']['heading'][$group][$name] ?? null;
                if ('font_family' === $field) {
                    $unpainted = is_string($before) && !self::painted(self::literal($before, $theme), $loaded);
                    $stated = array_filter($stated, static fn(string $family): bool => self::painted($family, $loaded));
                    if ($unpainted && !isset($stated[''])) $stated = array('' => self::literal((string) ($theme['styles']['typography']['fontFamily'] ?? ''), $theme));
                }
                if ('color' === $field) $stated = self::readable($stated, $theme);
                if (!isset($stated['']) || '' === $stated['']) continue;
                // Core headings are bold already.
                if ('font_weight' === $field && null === $before && array('' => '700') === $stated) continue;
                $fluid = 'font_size' === $field ? self::fluid($stated, $viewports) : null;
                $value = $fluid ?? self::reference($field, $stated[''], $system);
                if ($before === $value) continue;
                // A heading that follows a fluid size would drift between its bounds.
                $kept = self::kept($sources, $field, null === $fluid ? $stated[''] : null, $viewports, $markups, $level);
                if (null === $kept) continue;
                $pins = array_replace_recursive($pins, $kept);
                $theme['styles']['elements'][$element][$group][$name] = $value;
            }
        }
        return new self($theme, $pins, $unreadable);
    }

    /**
     * A document's markup with the values its headings took from the
     * source's bare heading rules stated on their blocks.
     */
    public function pin(string $markup, string $source): string
    {
        $pins = $this->pins[$source] ?? array();
        if (array() === $pins) return $markup;
        return (string) preg_replace_callback(self::HEADING_BLOCK, static function (array $match) use ($pins): string {
            $attributes = '' === $match[1] ? array() : json_decode($match[1], true);
            if (!is_array($attributes)) return $match[0];
            $values = $pins[self::key((int) $match[4], (string) ($attributes['className'] ?? ''))] ?? array();
            if (array() === $values) return $match[0];
            $tag = $match[3] . '>';
            $declarations = PresetValues::declarationPairs((string) PresetMarkup::attribute($tag, 'style'));
            foreach ($values as $state => $fields) foreach ($fields as $field => $value) {
                [$group, $name, $property] = self::FIELDS[$field];
                if (null !== PresetValues::declared($declarations, $property) && '' === $state) continue;
                if (isset($attributes[array('font_family' => 'fontFamily', 'font_size' => 'fontSize', 'color' => 'textColor')[$field] ?? ''])) continue;
                if ('' !== $state) {
                    $attributes['style'][$state][$group][$name] ??= $value;
                    continue;
                }
                $attributes['style'][$group][$name] = $value;
                $declarations[] = array($property, $value);
                if ('color' === $field) $tag = PresetMarkup::withAttribute($tag, 'class', trim(PresetMarkup::attribute($tag, 'class') . ' has-text-color'));
            }
            if (array() !== $declarations) $tag = PresetMarkup::withAttribute($tag, 'style', PresetValues::declarationText($declarations));
            return '<!-- wp:heading ' . BlockAttributes::encode($attributes) . ' -->' . $match['gap'] . $tag;
        }, $markup);
    }

    /**
     * The look of the page title most captured pages share: the attributes
     * and class of their first `h1` block. The title of a page the source
     * never had takes it, so it looks like its siblings'. Null when no two
     * pages agree, or when the title only reads on the band it sits on.
     *
     * @param array<int,array<string,mixed>> $pages
     * @return array{attributes:array<string,mixed>,tag:string}|null
     */
    public function pageTitle(array $pages): ?array
    {
        $looks = $counts = array();
        foreach ($pages as $page) {
            if ('page' !== ($page['post_type'] ?? 'page') || !empty($page['synthetic'])) continue;
            preg_match_all(self::HEADING_BLOCK, (string) ($page['canonical_block_markup'] ?? ''), $blocks, PREG_SET_ORDER);
            foreach ($blocks as $block) {
                if ('1' !== $block[4]) continue;
                $attributes = json_decode($block[1], true);
                $attributes = is_array($attributes) ? $attributes : array();
                $look = array('level' => 1) + array_intersect_key($attributes, self::LOOK_ATTRIBUTES);
                $style = $attributes['style'] ?? array();
                if (is_array($style) && array() !== $style) $look['style'] = $style;
                $tag = (string) preg_replace('/\s(?!class=|style=)[\w:-]+="[^"]*"/', '', $block[3]) . '>';
                $identity = json_encode(array($look, $tag));
                $looks[$identity] = array('attributes' => $look, 'tag' => $tag);
                $counts[$identity] = ($counts[$identity] ?? 0) + 1;
                break;
            }
        }
        if (array() === $counts) return null;
        arsort($counts, SORT_NUMERIC);
        $look = $looks[array_key_first($counts)];
        if (reset($counts) < 2 || reset($counts) === next($counts)) return null;
        return isset($this->unreadable[self::key(1, (string) ($look['attributes']['className'] ?? ''))]) ? null : $look;
    }

    private const HEADING_BLOCK = '/<!-- wp:heading (?:(\{(?:(?!-->).)*\}) )?-->(?<gap>\s*)(<h([1-6])\b[^>]*)>/s';

    /** What identifies a heading in both the usage and its block. */
    private static function key(int $level, string $classes): string
    {
        return $level . ' ' . PresetCascade::authoredClassKey($classes);
    }

    /**
     * The viewport ranges the theme can state, by theme.json state.
     *
     * @param array<string,mixed> $theme
     * @return array<string,array{0:float,1:float,2:float}> Lower bound, upper bound and the width that represents the range.
     */
    private static function viewports(array $theme): array
    {
        $mobile = CssLength::toPx((string) ($theme['settings']['viewport']['mobile'] ?? '480px')) ?? 480.0;
        $tablet = CssLength::toPx((string) ($theme['settings']['viewport']['tablet'] ?? '782px')) ?? 782.0;
        if ($tablet <= $mobile) return array('' => array($mobile, INF, 1440.0), '@mobile' => array(0.0, $mobile, min(390.0, $mobile)));
        return array('' => array($tablet, INF, 1440.0), '@tablet' => array($mobile, $tablet, $tablet), '@mobile' => array(0.0, $mobile, min(390.0, $mobile)));
    }

    /**
     * @param array<string,list<array{key:string,presentation:array<string,list<array{0:float,1:string|null,2:bool}>>,chrome:bool}>> $sources
     * @param array<string,array{0:float,1:float,2:float}> $viewports
     * @return array<string,string> The value most pages render, by state; a state that repeats the resting value is left out.
     */
    private static function majority(array $sources, string $field, array $viewports): array
    {
        $stated = array();
        foreach ($viewports as $state => [, , $width]) {
            $votes = array();
            foreach ($sources as $rows) foreach ($rows as $row) {
                $value = self::at($row['presentation'][$field], $width)[1];
                if (null === $value) continue;
                $votes[$value] = ($votes[$value] ?? 0) + 1 / count($rows);
            }
            if (array() === $votes) continue;
            arsort($votes, SORT_NUMERIC);
            $value = (string) array_key_first($votes);
            if ($votes[$value] * 2 <= count($sources) + 0.0001) continue;
            if ('' === $state || $value !== ($stated[''] ?? null)) $stated[$state] = $value;
        }
        return $stated;
    }

    /**
     * The size in the middle of those a level's headings render, every page
     * having equal say, by state. A site title in the shared header says
     * nothing about page titles, so chrome counts only when nothing else does.
     *
     * @param array<string,list<array{key:string,presentation:array<string,list<array{0:float,1:string|null,2:bool}>>,chrome:bool}>> $sources
     * @param array<string,array{0:float,1:float,2:float}> $viewports
     * @return array<string,string>
     */
    private static function middle(array $sources, array $viewports): array
    {
        $stated = array();
        $content = array_filter(array_map(static fn(array $rows): array => array_filter($rows, static fn(array $row): bool => empty($row['chrome'])), $sources));
        foreach ($viewports as $state => [, , $width]) {
            $votes = array();
            foreach ($content ?: $sources as $rows) foreach ($rows as $row) {
                $px = CssLength::toPx((string) self::at($row['presentation']['font_size'], $width)[1]);
                if (null !== $px) $votes[CssLength::format($px)] = ($votes[CssLength::format($px)] ?? 0) + 1 / count($rows);
            }
            uksort($votes, static fn(string $a, string $b): int => (float) $a <=> (float) $b);
            $left = array_sum($votes) / 2;
            foreach ($votes as $size => $weight) {
                $left -= $weight;
                if ($left > 0.0001) continue;
                if ('' === $state || $size !== ($stated[''] ?? null)) $stated[$state] = $size;
                break;
            }
        }
        return $stated;
    }

    /**
     * A size that holds the phone value up to the phone bound and reaches the
     * resting value at the next one; null when phones render no smaller size.
     *
     * @param array<string,string> $stated
     * @param array<string,array{0:float,1:float,2:float}> $viewports
     */
    private static function fluid(array $stated, array $viewports): ?string
    {
        $phone = CssLength::toPx($stated['@mobile'] ?? '');
        $resting = CssLength::toPx($stated['']);
        if (null === $phone || null === $resting || $phone >= $resting) return null;
        $from = $viewports['@mobile'][1];
        $to = isset($viewports['@tablet']) ? $viewports['@tablet'][1] : $viewports[''][2];
        if ($to <= $from) return null;
        $slope = ($resting - $phone) / ($to - $from);
        return 'clamp(' . $stated['@mobile'] . ', calc(' . round($phone - $slope * $from, 4) . 'px + ' . round(100 * $slope, 4) . 'vw), ' . $stated[''] . ')';
    }

    /**
     * The values headings that follow the theme must keep, or null when one
     * cannot: it varies inside a viewport range, or its tag is not a heading
     * block's.
     *
     * @param array<string,list<array{key:string,presentation:array<string,list<array{0:float,1:string|null,2:bool}>>,chrome:bool}>> $sources
     * @param string|null $stated The one value the element paints at every width, if it does.
     * @param array<string,array{0:float,1:float,2:float}> $viewports
     * @param array<string,string> $markups
     * @return array<string,array<string,array<string,array<string,string>>>>|null
     */
    private static function kept(array $sources, string $field, ?string $stated, array $viewports, array $markups, int $level): ?array
    {
        $pins = array();
        foreach ($sources as $source => $rows) {
            $looks = array();
            $changed = false;
            foreach ($rows as $row) {
                $values = array();
                $follows = false;
                foreach ($viewports as $state => [$from, $to]) {
                    $range = array_merge(array(self::at($row['presentation'][$field], $from + 0.1)), array_values(array_filter($row['presentation'][$field], static fn(array $step): bool => $step[0] > $from && $step[0] <= $to)));
                    foreach ($range as $step) {
                        $values[$state][$step[1] ?? ''] = true;
                        $follows = $follows || ($step[2] && $step[1] !== $stated);
                    }
                }
                $looks[$row['key']][json_encode($values)] = $values;
                if (!$follows) continue;
                $changed = true;
                $pinned = array();
                foreach ($values as $state => $range) {
                    if (1 !== count($range) || isset($range[''])) return null;
                    $value = (string) array_key_first($range);
                    if ('' === $state || $value !== $pinned['']) $pinned[$state] = $value;
                }
                foreach ($pinned as $state => $value) $pins[$source][$row['key']][$state][$field] = $value;
            }
            if (!$changed) continue;
            foreach ($pins[$source] as $key => $unused) if (1 !== count($looks[$key])) return null;
            $markup = $markups[$source] ?? '';
            // Only a heading block can hold the values.
            if (preg_match_all('/<h' . $level . '\b/i', $markup) !== self::blocks($markup, $level)) return null;
            foreach (array_keys($pins[$source]) as $key) if (!in_array($key, self::keys($markup), true)) return null;
        }
        return $pins;
    }

    private static function blocks(string $markup, int $level): int
    {
        return count(array_filter(self::keys($markup), static fn(string $key): bool => str_starts_with($key, $level . ' ')));
    }

    /** @return list<string> */
    private static function keys(string $markup): array
    {
        preg_match_all(self::HEADING_BLOCK, $markup, $blocks, PREG_SET_ORDER);
        return array_map(static function (array $block): string {
            $attributes = json_decode($block[1], true);
            return self::key((int) $block[4], is_array($attributes) ? (string) ($attributes['className'] ?? '') : '');
        }, $blocks);
    }

    /**
     * @param list<array{0:float,1:string|null,2:bool}> $steps
     * @return array{0:float,1:string|null,2:bool}
     */
    private static function at(array $steps, float $width): array
    {
        $current = $steps[0];
        foreach ($steps as $step) if ($step[0] <= $width) $current = $step;
        return $current;
    }

    /**
     * Without colours new content could not read on the theme background, and
     * without the root text colour, which headings inherit.
     *
     * @param array<string,string> $stated
     * @param array<string,mixed> $theme
     * @return array<string,string>
     */
    private static function readable(array $stated, array $theme): array
    {
        $background = self::literal((string) ($theme['styles']['color']['background'] ?? '#ffffff'), $theme);
        $text = CssColor::hex(self::literal((string) ($theme['styles']['color']['text'] ?? '#000000'), $theme));
        if (null === CssColor::hex($background) || ($stated[''] ?? null) === $text) return array();
        foreach ($stated as $color) if ((CssColor::contrastRatio($color, $background) ?? 0) < self::READABLE_CONTRAST) return array();
        return $stated;
    }

    /** @param array<string,true> $loaded */
    public static function painted(string $stack, array $loaded): bool
    {
        foreach (CssFontFamily::names($stack) as $name) {
            $name = strtolower($name);
            if (isset($loaded['*']) || isset($loaded[$name]) || in_array($name, self::SYSTEM_FAMILIES, true) || str_contains($name, 'var(') || 'inherit' === $name) return true;
        }
        return false;
    }

    /**
     * Families the source loads; `*` when a stylesheet it links or imports
     * was not captured, so any family may load.
     *
     * @param array<int,array<string,mixed>> $documents
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,true>
     */
    public static function loadedFamilies(array $documents, array $assets): array
    {
        $loaded = array();
        foreach ($documents as $document) foreach ($document['document_metadata']['links'] ?? array() as $link) {
            if (str_contains(strtolower((string) ($link['rel'] ?? $link['attributes']['rel'] ?? '')), 'stylesheet') && 1 === preg_match('/^(?:https?:)?\/\//i', (string) ($link['href'] ?? $link['attributes']['href'] ?? ''))) $loaded['*'] = true;
        }
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            if (1 === preg_match('/@import\s+(?:url\(\s*)?["\']?(?:https?:)?\/\//i', $asset['content'])) $loaded['*'] = true;
            preg_match_all('/@font-face\s*\{([^{}]*)\}/i', $asset['content'], $faces);
            foreach ($faces[1] as $face) {
                $family = PresetValues::declared(PresetValues::declarationPairs($face), 'font-family');
                if (null !== $family) $loaded[strtolower(CssFontFamily::name($family))] = true;
            }
        }
        return $loaded;
    }

    /**
     * Heading properties a stylesheet the visitor can switch declares. An
     * element style would outrank whichever set is on.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<int,array<string,true>> By level and CSS property.
     */
    private static function switched(array $assets): array
    {
        $switched = array();
        $visitor = new CssStylesheetTransformer();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            if (StylesheetActivation::active($asset) && '' === ($asset['stylesheet_activation']['title'] ?? '')) continue;
            $visitor->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$switched): void {
                if (0 === preg_match_all('/(?<![\w.#-])h([1-6])\b/i', $prelude, $levels)) return;
                foreach (PresetValues::declarationPairs($body) as [$name]) foreach ($levels[1] as $level) {
                    foreach ('font' === $name ? array('font-family', 'font-size', 'font-weight', 'line-height') : array($name) as $property) $switched[(int) $level][$property] = true;
                }
            });
        }
        return $switched;
    }

    /** @param array<string,mixed> $theme */
    private static function literal(string $value, array $theme): string
    {
        if (1 !== preg_match('/^var:preset\|(color|font-family)\|([\w-]+)$/', $value, $match)) return $value;
        [$presets, $key] = 'color' === $match[1] ? array($theme['settings']['color']['palette'] ?? array(), 'color') : array($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily');
        return (string) (array_column($presets, $key, 'slug')[$match[2]] ?? '');
    }

    private static function reference(string $field, string $value, DesignSystem $system): string
    {
        [$kind, $slug] = match ($field) {
            'font_family' => array('font-family', $system->fontFamilySlug($value)),
            'font_size' => array('font-size', $system->fontSizeSlug($value)),
            'color' => array('color', $system->colorSlug($value)),
            default => array('', null),
        };
        return null === $slug ? $value : 'var:preset|' . $kind . '|' . $slug;
    }
}
