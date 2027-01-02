<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/**
 * A gallery script can place every card at its own coordinates in a box of
 * one fixed height. A query loop repeats one card for any number of posts,
 * so those coordinates become the grid they draw: the same columns and gaps,
 * cards as wide as their column, and a container as tall as its posts.
 */
final class ListingCardFlow
{
    /**
     * Marks the source boxes whose captured height only fitted the captured
     * cards, and inside a card the boxes its column now sizes. The author's
     * own class rules can place those too (`.gallery .item{position:absolute}`).
     */
    public const CONTAINER_CLASS = 'blocks-engine-listing-flow';
    public const HEIGHT_CLASS = 'blocks-engine-listing-flow-height';

    private const GEOMETRY_CLASS = '/(?<![\w-])be-inline-geometry-[0-9a-f]{16}(?:-[0-9a-f]{16})?(?![\w-])/';

    /**
     * Declarations of every captured-geometry class.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,array<string,string>>
     */
    public static function geometry(array $assets): array
    {
        $geometry = array();
        foreach ($assets as $asset) {
            $css = $asset['content'] ?? null;
            if ('css' !== ($asset['kind'] ?? null) || !is_string($css) || !str_contains($css, 'be-inline-geometry-')) continue;
            foreach ((new CssRuleTree($css))->rules() as ['start' => $start, 'boundary' => $boundary, 'end' => $end]) {
                if ('{' !== $css[$boundary] || !preg_match_all(self::GEOMETRY_CLASS, substr($css, $start, $boundary - $start), $classes)) continue;
                $body = substr($css, $boundary + 1, $end - $boundary - 1);
                if (str_contains($body, '{')) continue;
                foreach (array_unique($classes[0]) as $class) $geometry[$class] = self::declarations($body) + ($geometry[$class] ?? array());
            }
        }
        return $geometry;
    }

    /**
     * The grid the cards' coordinates draw, or null when the cards are not
     * placed by coordinates or the capture does not say how wide they are.
     *
     * @param array<int,array{offset:int,length:int}> $cards
     * @param array<string,array<string,string>> $geometry
     * @return array{columns:int,gap:string,rowGap:string,width:float}|null
     */
    public static function grid(BlockMarkupIndex $index, array $cards, array $geometry): ?array
    {
        $boxes = array();
        foreach ($cards as $card) {
            $states = null;
            $ranges = array_values(array_filter($index->ranges(), static fn(array $range): bool => $range['offset'] === $card['offset'] && $range['length'] === $card['length']));
            for ($range = $ranges[0] ?? null; null !== $range; $range = 1 === count($children = $index->children($range)) ? $children[0] : null) {
                $candidate = array_filter(self::states(self::slice($index, $range), $geometry), static fn(array $state): bool => 'absolute' === ($state['position'] ?? ''));
                if (array() === $candidate) continue;
                $states = $candidate;
                break;
            }
            if (null === $states) return null;
            $boxes[] = $states;
        }
        foreach (array_keys($boxes[0] ?? array()) as $state) {
            $placed = array();
            foreach ($boxes as $states) {
                $box = $states[$state] ?? array();
                [$top, $left] = self::origin($box);
                $width = self::pixels($box['width'] ?? null);
                if (null === $top || null === $left || null === $width || 0.0 >= $width) continue 2;
                $placed[] = array('top' => $top, 'left' => $left, 'width' => $width, 'height' => self::pixels($box['height'] ?? null));
            }
            $available = null;
            for ($parent = $index->parent($cards[0]); null !== $parent && null === $available; $parent = $index->parent($parent)) {
                $available = self::pixels(self::states(self::slice($index, $parent), $geometry)[$state]['width'] ?? null);
            }
            $available ??= max(array_map(static fn(array $box): float => $box['left'] + $box['width'], $placed));
            $width = min(array_column($placed, 'width'));
            $lefts = array_unique(array_column($placed, 'left'));
            sort($lefts);
            $columns = max(count($lefts), (int) floor(($available + 1) / $width));
            $gap = $columns > 1 ? ($available - $columns * $width) / ($columns - 1) : 0.0;
            if (count($lefts) > 1) {
                $gap = max(0.0, $lefts[1] - $lefts[0] - $width);
                $columns = max(count($lefts), (int) floor(($available + $gap + 1) / ($width + $gap)));
            }
            $rowGap = null;
            foreach ($placed as $upper) foreach ($placed as $lower) {
                if ($upper['left'] !== $lower['left'] || $lower['top'] <= $upper['top'] || null === $upper['height']) continue;
                $space = max(0.0, $lower['top'] - $upper['top'] - $upper['height']);
                $rowGap = null === $rowGap ? $space : min($rowGap, $space);
            }
            $px = static fn(float $value): string => (string) round($value) . 'px';
            return array('columns' => $columns, 'gap' => $px($gap), 'rowGap' => $px($rowGap ?? $gap), 'width' => $width);
        }
        return null;
    }

    /**
     * Whether a captured coordinate places the box.
     *
     * @param array{offset:int,length:int} $range
     * @param array<string,array<string,string>> $geometry
     */
    public static function isPlaced(BlockMarkupIndex $index, array $range, array $geometry): bool
    {
        foreach (self::states(self::slice($index, $range), $geometry) as $state) {
            if ('absolute' === ($state['position'] ?? '') && null !== self::origin($state)[1]) return true;
        }
        return false;
    }

    /**
     * The card without the coordinates and sizes of the one it was taken
     * from: its boxes fill their column, and its picture keeps the shape of
     * the box the source reserved.
     *
     * @param array{columns:int,gap:string,rowGap:string,width:float} $grid
     * @param array<string,array<string,string>> $geometry
     */
    public static function card(string $template, array $grid, array $geometry): string
    {
        $index = new BlockMarkupIndex($template);
        $edits = array();
        foreach ($index->ranges() as $range) {
            $slice = self::slice($index, $range);
            $name = PostBlocks::sourceBlockName($slice);
            if ('post-featured-image' === $name) {
                $ratio = null;
                $own = PostBlocks::sourceAttributes($slice);
                $sizes = array(array('width' => (string) ($own['width'] ?? ''), 'height' => (string) ($own['height'] ?? '')));
                for ($parent = $index->parent($range); null !== $parent; $parent = $index->parent($parent)) array_push($sizes, ...array_values(self::states(self::slice($index, $parent), $geometry)));
                foreach ($sizes as $size) {
                    $height = self::pixels($size['height'] ?? null);
                    $width = self::pixels($size['width'] ?? null);
                    // A picture beside the card's text is narrower than the card and keeps its own shape;
                    // a box wider than the card is cropped by the one around it.
                    if (null === $height || 0.0 >= $height || null === $width || 0.0 >= $width || $width > $grid['width'] + 2.0) continue;
                    $ratio = $width . '/' . $height;
                    break;
                }
                if (null === $ratio) continue;
                $attrs = array_diff_key($own, array('width' => true, 'height' => true));
                $attrs['aspectRatio'] = $ratio;
                $attrs['scale'] ??= 'cover';
                $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . self::CONTAINER_CLASS);
                $edits[] = array($range['offset'], $range['length'], '<!-- wp:post-featured-image ' . BlockAttributes::encode($attrs) . ' /-->');
                continue;
            }
            if (array() === $index->children($range)) continue;
            $attrs = PostBlocks::sourceAttributes($slice);
            $drop = array();
            preg_match_all(self::GEOMETRY_CLASS, (string) ($attrs['className'] ?? ''), $classes);
            foreach ($classes[0] as $class) if (self::placesOrFills($geometry[$class] ?? array(), $grid['width'])) $drop[$class] = true;
            $devices = self::deviceStates($attrs);
            $fixed = array() !== array_filter($devices, static fn(array $state): bool => self::placesOrFills($state, $grid['width']));
            // An image in a box out of the flow would leave that box, and the card, without height.
            $holdsPicture = 'group' === $name && self::holdsPicture($index, $range);
            $copiedHeight = 'group' === $name && !$holdsPicture && self::copiesCardHeight($index, $range, $geometry);
            if (array() === $drop && !$fixed && !$holdsPicture && !$copiedHeight) continue;
            if ($fixed) {
                unset($attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::DEVICE_INLINE]);
                if (array() === $attrs['metadata']['blocksEngineRuntimeAttributes']) unset($attrs['metadata']['blocksEngineRuntimeAttributes']);
                if (array() === $attrs['metadata']) unset($attrs['metadata']);
            }
            $length = self::openingLength($slice);
            $tag = substr($slice, (int) strpos($slice, '-->') + 3, $length - (int) strpos($slice, '-->') - 3);
            if ('group' === $name) {
                [$attrs, $tag] = self::flowing($attrs, $tag, $copiedHeight && array() === $drop && !$fixed ? self::HEIGHT_CLASS : self::CONTAINER_CLASS);
            }
            $edits[] = array($range['offset'], $length, UnreferencedEngineClasses::without('<!-- wp:' . $name . ' ' . BlockAttributes::encode($attrs) . ' -->' . $tag, $drop));
        }
        foreach (array_reverse($edits) as [$offset, $length, $markup]) $template = substr_replace($template, $markup, $offset, $length);
        return $template;
    }

    /**
     * Edits that let the boxes holding nothing but the list grow with it.
     *
     * @param array{offset:int,length:int} $card
     * @return list<array{offset:int,length:int,markup:string}>
     */
    public static function containers(BlockMarkupIndex $index, array $card): array
    {
        $edits = array();
        $list = true;
        for ($range = $index->parent($card); null !== $range; $range = $index->parent($range)) {
            // The nearest box holds the cards; each box around it holds one box.
            if (!$list && 1 !== count($index->children($range))) break;
            $list = false;
            $slice = self::slice($index, $range);
            $attrs = PostBlocks::sourceAttributes($slice);
            if ('group' !== PostBlocks::sourceBlockName($slice) || isset($attrs['wrappers'])) break;
            $length = self::openingLength($slice);
            $tag = substr($slice, (int) strpos($slice, '-->') + 3, $length - (int) strpos($slice, '-->') - 3);
            [$attrs, $tag] = self::flowing($attrs, $tag);
            $edits[] = array('offset' => $range['offset'], 'length' => $length, 'markup' => '<!-- wp:group ' . BlockAttributes::encode($attrs) . ' -->' . $tag);
        }
        return $edits;
    }

    /**
     * Whether the box holds a picture the default device shows. One that only
     * another device has in this box leaves the size it has here alone: the
     * text column beside the picture can hold the phone's copy of it.
     *
     * @param array{offset:int,length:int} $box
     */
    private static function holdsPicture(BlockMarkupIndex $index, array $box): bool
    {
        foreach ($index->ranges() as $range) {
            if ($range['offset'] < $box['offset'] || $range['offset'] + $range['length'] > $box['offset'] + $box['length']
                || 'post-featured-image' !== PostBlocks::sourceBlockName(self::slice($index, $range))) continue;
            for ($node = $range; null !== $node && $node['offset'] !== $box['offset']; $node = $index->parent($node)) {
                $attrs = PostBlocks::sourceAttributes(self::slice($index, $node));
                if (str_contains((string) ($attrs['className'] ?? ''), EngineMarker::DEVICE_ONLY_CLASS_PREFIX)
                    || false === ($attrs['metadata']['blockVisibility']['viewport']['desktop'] ?? null)) continue 2;
            }
            return true;
        }
        return false;
    }

    /** A side float copied the positioned card's height, including its borders. */
    private static function copiesCardHeight(BlockMarkupIndex $index, array $range, array $geometry): bool
    {
        $parent = $index->parent($range);
        if (null === $parent) return false;
        $card = self::slice($index, $parent);
        if (!str_contains($card, '<!-- wp:post-featured-image ')) return false;
        $cardStates = self::states($card, $geometry);
        foreach (self::states(self::slice($index, $range), $geometry) as $device => $state) {
            if (!in_array($state['float'] ?? '', array('left', 'right'), true)) continue;
            $box = $cardStates[$device] ?? array();
            if ('absolute' !== ($box['position'] ?? '') || null === self::origin($box)[1]) continue;
            $height = self::pixels($state['height'] ?? null);
            if (null !== $height && $height > 0.0 && $height === self::pixels($box['height'] ?? null)) return true;
        }
        return false;
    }

    /** @return array{0:array<string,mixed>,1:string} */
    private static function flowing(array $attrs, string $tag, string $class = self::CONTAINER_CLASS): array
    {
        $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . $class);
        return array($attrs, (string) preg_replace('/(\sclass="[^"]*)"/', '$1 ' . $class . '"', $tag, 1));
    }

    private static function slice(BlockMarkupIndex $index, array $range): string
    {
        return substr($index->markup, $range['offset'], $range['length']);
    }

    /** Length of a block's comment and the opening tag of its saved element. */
    private static function openingLength(string $slice): int
    {
        return (int) strpos($slice, '>', (int) strpos($slice, '-->') + 3) + 1;
    }

    /**
     * A block's captured geometry, by the state it was captured in: '' for
     * its classes, or the device whose values it carries.
     *
     * @param array<string,array<string,string>> $geometry
     * @return array<string,array<string,string>>
     */
    private static function states(string $slice, array $geometry): array
    {
        $attrs = PostBlocks::sourceAttributes($slice);
        $own = array();
        preg_match_all(self::GEOMETRY_CLASS, (string) ($attrs['className'] ?? ''), $classes);
        foreach ($classes[0] as $class) $own += $geometry[$class] ?? array();
        return array('' => $own) + self::deviceStates($attrs);
    }

    /** @return array<string,array<string,string>> */
    private static function deviceStates(array $attrs): array
    {
        $devices = json_decode((string) ($attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::DEVICE_INLINE] ?? ''), true);
        return array_map(self::declarations(...), array_filter(is_array($devices) ? $devices : array(), is_string(...)));
    }

    /** @return array<string,string> */
    private static function declarations(string $body): array
    {
        $values = array();
        foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) $values[$name] = trim((string) preg_replace('/\s*!important\s*$/i', '', $value));
        return $values;
    }

    /** @return array{0:?float,1:?float} */
    private static function origin(array $box): array
    {
        $inset = preg_split('/\s+/', trim((string) ($box['inset'] ?? ''))) ?: array('');
        return array(self::pixels($box['top'] ?? $inset[0]), self::pixels($box['left'] ?? $inset[3] ?? $inset[1] ?? $inset[0]));
    }

    private static function pixels(?string $value): ?float
    {
        return null !== $value && preg_match('/^(-?\d*\.?\d+)px$|^0$/', trim($value), $match) ? (float) ($match[1] ?? 0) : null;
    }

    private static function placesOrFills(array $state, float $width): bool
    {
        return ('absolute' === ($state['position'] ?? '') && null !== self::origin($state)[1]) || self::fillsCard($state, $width);
    }

    /** Whether a box is as wide as the card, give or take the pixel a gallery rounds between columns. */
    private static function fillsCard(array $state, float $width): bool
    {
        $own = self::pixels($state['width'] ?? null);
        return null !== $own && abs($own - $width) <= 2.0;
    }
}
