<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFluidLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;

/**
 * Resolve only normal block flow, stretched single-column flex flow, one-line
 * flex rows that share their whole width and explicit fractional grids (`<n>fr`
 * or `minmax(0, <n>fr)` tracks, items auto-placed or placed by their start
 * line); unknown layouts fail closed.
 * Tracks and boxes start at the containing block's inline start edge, the
 * right one in right-to-left text; every `left` is a physical offset.
 */
final class DeclarativeProseColumns
{
    private const CHROME_TAGS = array('header', 'footer', 'nav', 'aside', 'form');

    /**
     * The widest body paragraph's column per viewport (`columns`, empty when
     * normal flow centers it or the widest viewport has none), and every body paragraph's column
     * (`candidates`), which tell which columns the page carries at all. A
     * column also names the content box of each named element around it,
     * outermost first (`wrappers`): a template framed by one of them already
     * insets its content by that much. A candidate names them too, with the
     * body's own content box (`page`). A cell of a multi-column row is the
     * page's column only when it holds most of the page's body text (an article
     * beside its image or sidebar); text in any other one (`cell`: cards,
     * panels) only shows how wide that cell is. `centered` is the width of a column that
     * normal flow centers through a fixed `width`, which no `max-width` states.
     * `text` is a digest of all the text a column holds. `measure` is a
     * fallback for a character-capped paragraph whose font determines its
     * width; it preserves the cap and its inline start in CSS rather than
     * guessing glyph metrics, even if other paragraphs resolve to pixel boxes.
     *
     * @return array{centered:float|null,measure:list<array{viewport:int,left:float,right:float,cap:string,font_size:string,rtl:bool}>,columns:list<array{viewport:int,left:float,width:float,text:string,wrappers?:list<array{tag:string,id:string,classes:list<string>,left:float,width:float}>}>,candidates:list<array{viewport:int,left:float,width:float,page?:array{left:float,width:float}|null,wrappers?:list<array{tag:string,id:string,classes:list<string>,left:float,width:float}>}>}
     */
    public static function collect(DOMElement $body, StyleResolver $resolver): array
    {
        $columns = array();
        $candidates = $measures = array();
        // A paragraph authored later carries no source class: only the rules a
        // bare paragraph matches style it.
        $bare = $body->ownerDocument?->createElement('p') ?: null;
        $rem = $resolver->typography()->documentRootFontSize($body);
        $titles = new \SplObjectStorage();
        foreach (array(390, 1440) as $viewport) {
            $best = $page = null;
            $first = count($candidates);
            $total = null;
            $visit = function (DOMElement $element, float $left, float $available, bool $inGrid = false, bool $flexItem = false, bool $gridItem = false, array $wrappers = array(), bool $rtl = false, bool $fixed = false, bool $cell = false) use (&$visit, &$page, &$total, &$candidates, &$measures, $body, $resolver, $viewport, $bare, $rem, $titles): void {
                $properties = array('display', 'position', 'visibility', 'width', 'max-width', 'left', 'right', 'padding', 'padding-left', 'padding-right', 'margin', 'margin-left', 'margin-right', 'margin-inline', 'grid-template-columns', 'gap', 'column-gap', 'flex-direction', 'flex-flow', 'align-items', 'align-self', 'justify-self', 'grid-column-start', 'grid-column', 'grid-area', 'direction');
                $s = $resolver->authorViewport->atViewport($element, $properties, $viewport);
                // A length a custom property supplies (a site's max content
                // width token) computes at this viewport; an unresolvable one
                // stays unknown and fails closed below.
                foreach ($s as $property => $value) if (str_contains($value, 'var(') && '' !== ($resolved = $resolver->customProperties->resolveAtViewport($value, $element, $viewport))) $s[$property] = $resolved;
                $tag = strtolower($element->tagName);
                if (in_array($tag, self::CHROME_TAGS, true) || $element->hasAttribute('hidden') || in_array($s['display'] ?? '', array('none', 'inline-flex'), true) || in_array($s['position'] ?? '', array('absolute', 'fixed'), true) || 'hidden' === ($s['visibility'] ?? '')) return;
                // `$rtl` is the containing block's direction, which places this
                // box; its own direction places its children.
                $ownRtl = self::rightToLeft($element, $s, $rtl);
                // A column flex container stretches each item across its inline
                // size, as block flow does; any other flex layout is unknown.
                $flex = 'flex' === ($s['display'] ?? '');
                $shares = $flex && !self::stretchedColumn($s) ? self::rowShares($element, $s, $resolver, $viewport) : null;
                if ($flex && null === $shares && !self::stretchedColumn($s)) return;
                if ($flexItem && !in_array(strtolower(trim($s['align-self'] ?? '')), array('', 'auto', 'normal', 'stretch'), true)) return;
                // A grid item starts at its track's start edge unless aligned
                // elsewhere in it.
                if ($gridItem && !in_array(strtolower(trim($s['justify-self'] ?? '')), array('', 'auto', 'normal', 'stretch', 'start', 'self-start', 'flex-start', $rtl ? 'right' : 'left'), true)) return;
                // A contents box generates no box: its children lay out in
                // the containing block it was given.
                if ('contents' === ($s['display'] ?? '')) {
                    foreach ($element->childNodes as $child) if ($child instanceof DOMElement) $visit($child, $left, $available, $inGrid, $flexItem, $gridItem, $wrappers, $ownRtl, $fixed, $cell);
                    return;
                }
                $length = static fn(string $value): ?float => CssFluidLength::evaluate($value, $viewport, 900, $available, null, $rem);
                $margin = CssValueSplitter::splitTopLevelWhitespace(trim($s['margin'] ?? '0')) ?: array('0');
                $inline = CssValueSplitter::splitTopLevelWhitespace(trim($s['margin-inline'] ?? ''));
                $ml = $s['margin-left'] ?? $inline[0] ?? ($margin[3] ?? $margin[1] ?? $margin[0]);
                $mr = $s['margin-right'] ?? $inline[1] ?? $inline[0] ?? ($margin[1] ?? $margin[0]);
                // An auto-width box fills its containing block less its own
                // non-auto horizontal margins.
                $authored = 'auto' === strtolower(trim($s['width'] ?? 'auto')) ? null : $s['width'];
                $width = null !== $authored ? $length($authored) : $available - ('auto' === $ml ? 0 : ($length($ml) ?? 0)) - ('auto' === $mr ? 0 : ($length($mr) ?? 0));
                if (null === $width) return;
                // The same width in a wider window is the box's own.
                $fixed = $fixed || (null !== $authored && $width < $available && $width === CssFluidLength::evaluate($authored, $viewport + 100, 900, $available + 100, null, $rem));
                // A cap that also styles bare paragraphs will apply to native
                // paragraphs in the authored page. Infer the containing column
                // without it. Any other cap must be measurable to use this box
                // or infer the available width of its children.
                $cap = CssValueInspector::declared($s, 'max-width');
                if (!in_array($cap, array('', 'none', 'initial', 'unset'), true)
                    && ('p' !== $tag || null === $bare || $cap !== CssValueInspector::declared($resolver->authorViewport->atViewport($bare, array('max-width'), $viewport), 'max-width'))
                ) {
                    $max = $length($cap);
                    if (null === $max) {
                        if ('p' === $tag && !$inGrid && !$flexItem && !$fixed && null === $authored && 'auto' !== $ml && 'auto' !== $mr && !isset($measures[$viewport])) {
                            $start = $left + ($length($ml) ?? 0);
                            $measure = self::characterMeasure($element, $body, $resolver, $viewport, $start, $width, $cap, $s, $rtl, $titles);
                            if (null !== $measure) $measures[$viewport] = $measure + array('element' => $element);
                        }
                        return;
                    }
                    $width = min($width, $max);
                }
                // The end margin gives way when a box does not fill its
                // containing block: the left one in right-to-left text.
                if ($rtl && 'auto' !== $mr) $left += $available - $width - ($length($mr) ?? 0);
                else $left += 'auto' === $ml ? max(0, ($available - $width) / 2) : ($length($ml) ?? 0);
                // A relative offset moves the box and what it holds.
                if ('relative' === ($s['position'] ?? '')) {
                    $offset = $length($s['left'] ?? 'auto');
                    $opposite = $length($s['right'] ?? 'auto');
                    $left += null !== $offset && !($rtl && null !== $opposite) ? $offset : -($opposite ?? 0);
                }
                $padding = CssValueSplitter::splitTopLevelWhitespace(trim($s['padding'] ?? '0')) ?: array('0');
                $pl = $length($s['padding-left'] ?? ($padding[3] ?? $padding[1] ?? $padding[0])) ?? 0;
                $pr = $length($s['padding-right'] ?? ($padding[1] ?? $padding[0])) ?? 0;
                $left += $pl;
                $width -= $pl + $pr;
                if ($element->isSameNode($body)) $page = array('left' => $left, 'width' => $width);
                if (in_array($tag, DesignUsageCollector::BODY_TEXT_TAGS, true) && '' !== trim($element->textContent) && $width > 0 && $left >= 0 && $left + $width <= $viewport + 1) {
                    $candidates[] = array('viewport' => $viewport, 'left' => $left, 'width' => $width, 'page' => $page, 'wrappers' => $wrappers, 'listed' => self::isListed($element, $titles), 'cell' => $cell, 'grid' => $inGrid, 'fixed' => $fixed, 'text' => trim($element->textContent));
                }
                if (null !== ($wrapper = self::wrapper($element, $left, $width))) $wrappers[] = $wrapper;
                $tracks = $shares;
                if ('grid' === ($s['display'] ?? '')) {
                    $tracks = array();
                    foreach (CssValueSplitter::splitTopLevelWhitespace(trim($s['grid-template-columns'] ?? '')) as $track) {
                        if (null === ($fraction = self::fraction($track))) return;
                        $tracks[] = $fraction;
                    }
                    if (array() === $tracks || (count($tracks) > 1 && str_contains($s['grid-template-columns'], '100%'))) return;
                }
                $flex = $flex && null === $shares;
                $children = array_values(iterator_to_array($element->childNodes));
                $children = array_values(array_filter($children, static fn($child): bool => $child instanceof DOMElement));
                $gap = $length($s['column-gap'] ?? $s['gap'] ?? '0') ?? 0;
                $fractions = null === $tracks ? 0 : array_sum($tracks);
                $auto = 0;
                foreach ($children as $child) {
                    if (null === $tracks) { $visit($child, $left, $width, $inGrid, $flex, false, $wrappers, $ownRtl, $fixed, $cell); continue; }
                    // Auto-placed items fill the tracks in order, row by row;
                    // an item may name its start line.
                    $column = null !== $shares ? null : self::startLine($resolver->authorViewport->atViewport($child, array('grid-column-start', 'grid-column', 'grid-area'), $viewport));
                    $column ??= $auto++ % count($tracks);
                    if ($column < count($tracks) && $fractions > 0) {
                        $space = $width - $gap * (count($tracks) - 1);
                        $offset = array_sum(array_slice($tracks, 0, $column)) / $fractions * $space + $column * $gap;
                        $track = $space * $tracks[$column] / $fractions;
                        if ($ownRtl) $offset = $width - $offset - $track;
                        $total ??= self::textLength($body, $resolver, $viewport);
                        $visit($child, $left + $offset, $track, true, false, null === $shares, $wrappers, $ownRtl, $fixed, $cell || (count($tracks) > 1 && 2 * self::textLength($child, $resolver, $viewport) <= $total));
                    }
                }
            };
            $root = $body->parentNode;
            $visit($body, 0, $viewport, rtl: $root instanceof DOMElement && self::rightToLeft($root, $resolver->authorViewport->atViewport($root, array('direction'), $viewport), false));
            foreach (array_slice($candidates, $first) as $candidate) {
                if (!$candidate['listed'] && !$candidate['cell'] && $candidate['width'] > ($best['width'] ?? 0)) $best = $candidate;
            }
            if (null !== $best) {
                // What the column says tells a page's own text from a sidebar
                // every page repeats.
                $texts = array();
                foreach (array_slice($candidates, $first) as $candidate) if (abs($candidate['left'] - $best['left']) <= 1 && abs($candidate['width'] - $best['width']) <= 1) $texts[] = $candidate['text'];
                $best['text'] = hash('sha256', implode("\n", $texts));
            }
            if (null !== $best) $columns[] = array_diff_key($best, array('page' => true, 'listed' => true, 'cell' => true) + (array() === $best['wrappers'] ? array('wrappers' => true) : array()));
        }
        foreach ($candidates as &$candidate) unset($candidate['text']);
        unset($candidate);
        // Where stacked cells are the only text a phone resolves, that column
        // says nothing about wider windows.
        if (1440 !== (end($columns)['viewport'] ?? null)) $columns = array();
        // A wider centered normal-flow prose column already has native
        // constrained layout support. Do not replace it with a narrower grid
        // panel. Constrained layout centers its column, so an off-center one
        // keeps its margins, at every viewport the column is resolved at. A
        // fixed width stays centered at every viewport, in a grid too.
        $positioned = array_filter($columns, static fn(array $column): bool => ($column['grid'] && !$column['fixed']) || abs($column['left'] - ($column['viewport'] - $column['left'] - $column['width'])) > 1);
        $measure = array();
        if (isset($measures[390], $measures[1440]) && $measures[390]['element']->isSameNode($measures[1440]['element'])
            && $measures[390]['cap'] === $measures[1440]['cap'] && $measures[390]['font_size'] === $measures[1440]['font_size']
            && $measures[390]['rtl'] === $measures[1440]['rtl']) {
            foreach ($measures as $box) $measure[] = array_diff_key($box, array('element' => true));
        }
        if (array() === $positioned) {
            $widest = end($columns);
            return array('columns' => array(), 'candidates' => $candidates, 'measure' => $measure, 'centered' => false !== $widest && $widest['fixed'] ? $widest['width'] : null);
        }
        return array('columns' => array_map(static fn(array $column): array => array_diff_key($column, array('grid' => true, 'fixed' => true)), $columns), 'candidates' => $candidates, 'measure' => $measure, 'centered' => null);
    }

    /**
     * Carry a simple `ch` cap only for a block paragraph at the start edge
     * using the surrounding font. The content width stays a browser decision.
     *
     * @param array<string,string> $styles
     * @param \SplObjectStorage<DOMElement, ?string> $titles
     * @return array{viewport:int,left:float,right:float,cap:string,font_size:string,rtl:bool}|null
     */
    private static function characterMeasure(DOMElement $element, DOMElement $body, StyleResolver $resolver, int $viewport, float $left, float $available, string $cap, array $styles, bool $rtl, \SplObjectStorage $titles): ?array
    {
        if (!preg_match('/^(?:\d+|\d*\.\d+)ch$/D', $cap) || (float) $cap <= 0 || $available <= 0 || $left < 0
            || !in_array($styles['display'] ?? '', array('', 'block'), true) || 'relative' === ($styles['position'] ?? '')
            || '' === trim($element->textContent) || self::isListed($element, $titles)) return null;
        $right = $viewport - $left - $available;
        if ($right < -0.001) return null;
        $type = $resolver->authorViewport->atViewport($element, array('font-size', 'float'), $viewport);
        $fontSize = $type['font-size'] ?? '';
        if (!in_array($type['float'] ?? '', array('', 'none'), true) || !preg_match('/^(?:\d+|\d*\.\d+)(?:px|rem)$/D', $fontSize) || (float) $fontSize <= 0) return null;
        foreach (array('font-family', 'font-weight', 'font-style', 'font-stretch') as $property) {
            if ($resolver->typography()->resolvedInheritedTypographyValue($element, $property) !== $resolver->typography()->resolvedInheritedTypographyValue($body, $property)) return null;
        }
        return array('viewport' => $viewport, 'left' => round($left, 3), 'right' => round(max(0, $right), 3), 'cap' => $cap, 'font_size' => $fontSize, 'rtl' => $rtl);
    }

    /** The length of the body text an element shows at a viewport, outside page chrome. */
    private static function textLength(DOMElement $element, StyleResolver $resolver, int $viewport): int
    {
        $tag = strtolower($element->tagName);
        if (in_array($tag, self::CHROME_TAGS, true) || $element->hasAttribute('hidden')) return 0;
        $s = $resolver->authorViewport->atViewport($element, array('display', 'visibility'), $viewport);
        if ('none' === ($s['display'] ?? '') || 'hidden' === ($s['visibility'] ?? '')) return 0;
        if (in_array($tag, DesignUsageCollector::BODY_TEXT_TAGS, true)) return mb_strlen(trim($element->textContent), 'UTF-8');
        $length = 0;
        foreach (SourceDom::elementElementChildren($element) as $child) $length += self::textLength($child, $resolver, $viewport);
        return $length;
    }

    /**
     * Whether an element sits in an entry of a list (a blog index's post
     * cards), whose entries each link their own title to a page of its own:
     * its box is the card's, not the page's column.
     */
    public static function isListed(DOMElement $element, ?\SplObjectStorage $titles = null): bool
    {
        $titles ??= new \SplObjectStorage();
        for ($entry = $element; $entry->parentNode instanceof DOMElement; $entry = $entry->parentNode) {
            if (null === self::rememberedTitleTarget($entry, $titles)) continue;
            // An explicitly marked post card is still a list entry when a
            // filtered listing returns only one result.
            if ('post-list-item' === SourceDom::attr($entry, 'data-hook')) return true;
            $tag = strtolower($entry->tagName);
            $entries = array_filter(SourceDom::elementElementChildren($entry->parentNode), static fn(DOMElement $sibling): bool => !in_array(strtolower($sibling->tagName), array('script', 'style', 'template'), true));
            // Articles may stand beside their list's heading and pagination;
            // elements that say less about themselves are entries together.
            if ('article' === $tag) $entries = array_filter($entries, static fn(DOMElement $sibling): bool => 'article' === strtolower($sibling->tagName));
            if (count($entries) < 2) continue;
            $targets = array();
            foreach ($entries as $sibling) {
                if ($tag !== strtolower($sibling->tagName) || null === ($target = self::rememberedTitleTarget($sibling, $titles))) continue 2;
                $targets[$target] = true;
            }
            if (count($targets) > 1) return true;
        }
        return false;
    }

    /** @param \SplObjectStorage<DOMElement, ?string> $titles Shared by text runs over a fixed DOM. */
    private static function rememberedTitleTarget(DOMElement $element, \SplObjectStorage $titles): ?string
    {
        if (!$titles->offsetExists($element)) $titles[$element] = self::titleTarget($element);
        return $titles[$element];
    }

    /** The one target an element's title links lead to: links that hold a block of text, or that a heading holds. */
    private static function titleTarget(DOMElement $element): ?string
    {
        $target = null;
        foreach ($element->getElementsByTagName('a') as $link) {
            $href = trim($link->getAttribute('href'));
            if ('' === $href || '#' === $href[0] || '' === trim($link->textContent)) continue;
            $title = 1 === preg_match('/^h[1-6]$/i', $link->parentNode->nodeName);
            foreach (SourceDom::elementElementChildren($link) as $child) $title = $title || 1 === preg_match('/^(?:h[1-6]|div|p)$/i', $child->tagName);
            if (!$title || $target === $href) continue;
            if (null !== $target) return null;
            $target = $href;
        }
        return $target;
    }

    /**
     * An element around a column with its content box, named as a template's
     * frame names the group it became. Null when nothing names it.
     *
     * @return array{tag:string,id:string,classes:list<string>,left:float,width:float}|null
     */
    public static function wrapper(DOMElement $element, float $left, float $width): ?array
    {
        $tag = strtolower($element->tagName);
        $id = trim($element->getAttribute('id'));
        $classes = preg_split('/\s+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        if ('body' === $tag || ('main' !== $tag && '' === $id && array() === $classes)) return null;
        return array('tag' => $tag, 'id' => $id, 'classes' => $classes, 'left' => $left, 'width' => $width);
    }

    /**
     * Whether an element's text runs right to left: its CSS `direction`, else
     * its `dir` attribute, else its parent's direction.
     *
     * @param array<string,string> $s
     */
    private static function rightToLeft(DOMElement $element, array $s, bool $inherited): bool
    {
        foreach (array($s['direction'] ?? '', $element->getAttribute('dir')) as $direction) {
            $direction = strtolower(trim($direction));
            if (in_array($direction, array('ltr', 'rtl'), true)) return 'rtl' === $direction;
        }
        return $inherited;
    }

    /**
     * A flexible track's fraction: `<n>fr`, or `minmax(<min>, <n>fr)` with a
     * zero or automatic minimum, which shares free space the same way. A track
     * as wide as the grid (`100%`) is a lone one's whole share.
     */
    private static function fraction(string $track): ?float
    {
        $track = strtolower(trim($track));
        if ('100%' === $track) return 1.0;
        if (1 === preg_match('/^(\d*\.?\d+)fr$/', $track, $match)) return (float) $match[1];
        if (1 === preg_match('/^minmax\(\s*(?:0|0px|auto)\s*,\s*(\d*\.?\d+)fr\s*\)$/', $track, $match)) return (float) $match[1];
        return null;
    }

    /**
     * The zero-based column track a grid item names as its start line, or
     * null when it is auto-placed.
     *
     * @param array<string,string> $s
     */
    private static function startLine(array $s): ?int
    {
        $start = $s['grid-column-start'] ?? null;
        if (null === $start && isset($s['grid-column'])) $start = explode('/', $s['grid-column'])[0];
        if (null === $start && isset($s['grid-area'])) $start = explode('/', $s['grid-area'])[1] ?? null;
        return null !== $start && 1 === preg_match('/^\s*([1-9]\d*)\s*$/', $start, $match) ? (int) $match[1] - 1 : null;
    }

    /**
     * The share each item of a one-line flex row takes of its width: its grow
     * factor, when every item starts from a zero basis. Null for any other row.
     *
     * @param array<string,string> $s
     * @return list<float>|null
     */
    private static function rowShares(DOMElement $row, array $s, StyleResolver $resolver, int $viewport): ?array
    {
        $flow = strtolower(($s['flex-direction'] ?? '') . ' ' . ($s['flex-flow'] ?? '') . ' ' . ($resolver->authorViewport->atViewport($row, array('flex-wrap'), $viewport)['flex-wrap'] ?? ''));
        if (1 === preg_match('/column|reverse|(?<!no)wrap/', $flow)) return null;
        $shares = array();
        foreach (SourceDom::elementElementChildren($row) as $item) {
            $styles = $resolver->authorViewport->atViewport($item, array('flex', 'max-width'), $viewport);
            // A capped item leaves space the others or the row's alignment take.
            if (!in_array(CssValueInspector::declared($styles, 'max-width'), array('', 'none', 'initial', 'unset'), true)) return null;
            $flex = $styles['flex'] ?? '';
            if (str_contains($flex, 'var(')) $flex = $resolver->customProperties->resolveAtViewport($flex, $item, $viewport);
            if (1 !== preg_match('/^\s*(\d*\.?\d+)(?:\s+\d*\.?\d+)?(?:\s+0(?:px|%)?)?\s*$/', $flex, $match) || 0.0 === (float) $match[1]) return null;
            $shares[] = (float) $match[1];
        }
        return array() === $shares ? null : $shares;
    }

    /** @param array<string,string> $s */
    private static function stretchedColumn(array $s): bool
    {
        $direction = preg_split('/\s+/', strtolower(trim(($s['flex-direction'] ?? '') . ' ' . ($s['flex-flow'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        if (array() === array_intersect($direction, array('column', 'column-reverse')) || array() !== array_intersect($direction, array('row', 'row-reverse'))) return false;
        return in_array(strtolower(trim($s['align-items'] ?? '')), array('', 'normal', 'stretch'), true);
    }
}
