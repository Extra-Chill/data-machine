<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFluidLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/**
 * Resolve only normal block flow, stretched single-column flex flow and
 * explicit fractional grids (`<n>fr` or `minmax(0, <n>fr)` tracks, items
 * auto-placed or placed by their start line); unknown layouts fail closed.
 */
final class DeclarativeProseColumns
{
    /**
     * The widest body paragraph's column per viewport (`columns`, empty when
     * normal flow centers it), and every body paragraph's column
     * (`candidates`), which tell which columns the page carries at all.
     *
     * @return array{columns:list<array{viewport:int,left:float,width:float}>,candidates:list<array{viewport:int,left:float,width:float}>}
     */
    public static function collect(DOMElement $body, StyleResolver $resolver): array
    {
        $columns = array();
        $candidates = array();
        // A paragraph authored later carries no source class: only the rules a
        // bare paragraph matches style it.
        $bare = $body->ownerDocument?->createElement('p') ?: null;
        $rem = $resolver->typography()->documentRootFontSize($body);
        foreach (array(390, 1440) as $viewport) {
            $best = null;
            $visit = function (DOMElement $element, float $left, float $available, bool $inGrid = false, bool $flexItem = false, bool $gridItem = false) use (&$visit, &$best, &$candidates, $resolver, $viewport, $bare, $rem): void {
                $properties = array('display', 'position', 'visibility', 'width', 'max-width', 'padding', 'padding-left', 'padding-right', 'margin', 'margin-left', 'margin-right', 'margin-inline', 'grid-template-columns', 'gap', 'column-gap', 'flex-direction', 'flex-flow', 'align-items', 'align-self', 'justify-self', 'grid-column-start', 'grid-column', 'grid-area');
                $s = $resolver->authorViewport->atViewport($element, $properties, $viewport);
                $tag = strtolower($element->tagName);
                if (in_array($tag, array('header', 'footer', 'nav', 'aside', 'form'), true) || $element->hasAttribute('hidden') || in_array($s['display'] ?? '', array('none', 'inline-flex'), true) || in_array($s['position'] ?? '', array('absolute', 'fixed'), true) || 'hidden' === ($s['visibility'] ?? '')) return;
                // A column flex container stretches each item across its inline
                // size, as block flow does; any other flex layout is unknown.
                $flex = 'flex' === ($s['display'] ?? '');
                if ($flex && !self::stretchedColumn($s)) return;
                if ($flexItem && !in_array(strtolower(trim($s['align-self'] ?? '')), array('', 'auto', 'normal', 'stretch'), true)) return;
                // A grid item starts at its track's start edge unless aligned
                // elsewhere in it.
                if ($gridItem && !in_array(strtolower(trim($s['justify-self'] ?? '')), array('', 'auto', 'normal', 'stretch', 'start', 'self-start', 'flex-start', 'left'), true)) return;
                // A contents box generates no box: its children lay out in
                // the containing block it was given.
                if ('contents' === ($s['display'] ?? '')) {
                    foreach ($element->childNodes as $child) if ($child instanceof DOMElement) $visit($child, $left, $available, $inGrid, $flexItem, $gridItem);
                    return;
                }
                $length = static fn(string $value): ?float => CssFluidLength::evaluate($value, $viewport, 900, $available, null, $rem);
                $margin = preg_split('/\s+/', trim($s['margin'] ?? '0'));
                $inline = preg_split('/\s+/', trim($s['margin-inline'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
                $ml = $s['margin-left'] ?? $inline[0] ?? ($margin[3] ?? $margin[1] ?? $margin[0]);
                $mr = $s['margin-right'] ?? $inline[1] ?? $inline[0] ?? ($margin[1] ?? $margin[0]);
                // An auto-width box fills its containing block less its own
                // non-auto horizontal margins.
                $width = isset($s['width']) ? $length($s['width']) : $available - ('auto' === $ml ? 0 : ($length($ml) ?? 0)) - ('auto' === $mr ? 0 : ($length($mr) ?? 0));
                if (null === $width) return;
                // A cap that also styles bare paragraphs will apply to native
                // paragraphs in the authored page. Infer the containing column
                // without it. Any other cap must be measurable to use this box
                // or infer the available width of its children.
                $cap = CssValueInspector::declared($s, 'max-width');
                if (!in_array($cap, array('', 'none', 'initial', 'unset'), true)
                    && ('p' !== $tag || null === $bare || $cap !== CssValueInspector::declared($resolver->authorViewport->atViewport($bare, array('max-width'), $viewport), 'max-width'))
                ) {
                    $max = $length($cap);
                    if (null === $max) return;
                    $width = min($width, $max);
                }
                $left += 'auto' === $ml ? max(0, ($available - $width) / 2) : ($length($ml) ?? 0);
                $padding = preg_split('/\s+/', trim($s['padding'] ?? '0'));
                $pl = $length($s['padding-left'] ?? ($padding[3] ?? $padding[1] ?? $padding[0])) ?? 0;
                $pr = $length($s['padding-right'] ?? ($padding[1] ?? $padding[0])) ?? 0;
                $left += $pl;
                $width -= $pl + $pr;
                if (in_array($tag, DesignUsageCollector::BODY_TEXT_TAGS, true) && '' !== trim($element->textContent) && $width > 0 && $left >= 0 && $left + $width <= $viewport + 1) {
                    $candidates[] = array('viewport' => $viewport, 'left' => $left, 'width' => $width);
                    if ($width > ($best['width'] ?? 0)) $best = array('viewport' => $viewport, 'left' => $left, 'width' => $width, 'grid' => $inGrid);
                }
                $tracks = null;
                if ('grid' === ($s['display'] ?? '')) {
                    $tracks = array();
                    foreach (CssValueSplitter::splitTopLevelWhitespace(trim($s['grid-template-columns'] ?? '')) as $track) {
                        if (null === ($fraction = self::fraction($track))) return;
                        $tracks[] = $fraction;
                    }
                    if (array() === $tracks) return;
                }
                $children = array_values(iterator_to_array($element->childNodes));
                $children = array_values(array_filter($children, static fn($child): bool => $child instanceof DOMElement));
                $gap = $length($s['column-gap'] ?? $s['gap'] ?? '0') ?? 0;
                $total = null === $tracks ? 0 : array_sum($tracks);
                $auto = 0;
                foreach ($children as $child) {
                    if (null === $tracks) { $visit($child, $left, $width, $inGrid, $flex); continue; }
                    // Auto-placed items fill the tracks in order, row by row;
                    // an item may name its start line.
                    $column = self::startLine($resolver->authorViewport->atViewport($child, array('grid-column-start', 'grid-column', 'grid-area'), $viewport));
                    $column ??= $auto++ % count($tracks);
                    if ($column < count($tracks) && $total > 0) {
                        $space = $width - $gap * (count($tracks) - 1);
                        $offset = array_sum(array_slice($tracks, 0, $column)) / $total * $space + $column * $gap;
                        $visit($child, $left + $offset, $space * $tracks[$column] / $total, true, false, true);
                    }
                }
            };
            $visit($body, 0, $viewport);
            if (null !== $best) $columns[] = $best;
        }
        // A wider centered normal-flow prose column already has native
        // constrained layout support. Do not replace it with a narrower grid
        // panel. Constrained layout centers its column, so an off-center one
        // keeps its margins, at every viewport the column is resolved at.
        $positioned = array_filter($columns, static fn(array $column): bool => $column['grid'] || abs($column['left'] - ($column['viewport'] - $column['left'] - $column['width'])) > 1);
        if (array() === $positioned) return array('columns' => array(), 'candidates' => $candidates);
        return array('columns' => array_map(static function (array $column): array { unset($column['grid']); return $column; }, $columns), 'candidates' => $candidates);
    }

    /**
     * A flexible track's fraction: `<n>fr`, or `minmax(<min>, <n>fr)` with a
     * zero or automatic minimum, which shares free space the same way.
     */
    private static function fraction(string $track): ?float
    {
        $track = strtolower(trim($track));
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

    /** @param array<string,string> $s */
    private static function stretchedColumn(array $s): bool
    {
        $direction = preg_split('/\s+/', strtolower(trim(($s['flex-direction'] ?? '') . ' ' . ($s['flex-flow'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        if (array() === array_intersect($direction, array('column', 'column-reverse')) || array() !== array_intersect($direction, array('row', 'row-reverse'))) return false;
        return in_array(strtolower(trim($s['align-items'] ?? '')), array('', 'normal', 'stretch'), true);
    }
}
