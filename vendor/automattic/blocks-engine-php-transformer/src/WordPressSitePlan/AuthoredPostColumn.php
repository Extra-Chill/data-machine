<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/**
 * The text column of posts authored after the import.
 *
 * Captured post bodies bring their own column, beside full-width sections, so
 * the shared single template cannot constrain its content slot. A post written
 * in WordPress is bare blocks and would span the viewport. The slot records
 * the captured column in its metadata, and the theme applies it as the slot's
 * layout only while such a post renders: both keep one template.
 */
final class AuthoredPostColumn
{
    public const MARKER = 'blocksEngineAuthoredLayout';

    /** The bare slot, and the one whose element a layout frame leaves out. */
    private const SLOTS = array(
        '<!-- wp:post-content /-->' => array(),
        '<!-- wp:post-content {"className":"' . WordPressSitePlan::FRAME_CONTENT_CLASS . '"} /-->' => array('className' => WordPressSitePlan::FRAME_CONTENT_CLASS),
    );

    /**
     * The text width more than half of the captured posts state, with the
     * gutters most of those posts keep; null when no width has a majority.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $documents
     * @return array{width:float,gutters:array{float,float}}|null
     */
    public static function shared(array $pages, array $documents): ?array
    {
        $posts = array();
        foreach ($pages as $page) if ('post' === ($page['post_type'] ?? null) && isset($page['source_path'])) $posts[$page['source_path']] = true;
        $widths = array();
        foreach ($documents as $document) {
            $usage = ArrayField::array($document, 'design_usage');
            if (!isset($posts[$document['source_path'] ?? ''], $usage['prose_width_px'])) continue;
            $gutters = self::gutters($usage);
            $width = &$widths[(string) $usage['prose_width_px']];
            $width['posts'] = ($width['posts'] ?? 0) + 1;
            $width['gutters'][json_encode($gutters)] = 1 + ($width['gutters'][json_encode($gutters)] ?? 0);
            unset($width);
        }
        foreach ($widths as $value => $width) {
            if (2 * $width['posts'] <= count($posts)) continue;
            arsort($width['gutters']);
            return array('width' => (float) $value, 'gutters' => json_decode((string) array_key_first($width['gutters']), true));
        }
        return null;
    }

    /**
     * The declared insets, or the smaller ones text keeps at the narrowest
     * captured viewport: a wide column's inset may shrink on phones.
     *
     * @param array<string,mixed> $usage
     * @return array{float,float}
     */
    private static function gutters(array $usage): array
    {
        $gutters = array_map(floatval(...), $usage['prose_padding_px'] ?? array(0, 0));
        $boxes = array_filter(ArrayField::array($usage, 'prose_column_candidates'), static fn(array $box): bool => $box['viewport'] < $usage['prose_width_px']);
        if (array() === $boxes) return $gutters;
        $narrowest = min(array_column($boxes, 'viewport'));
        $boxes = array_filter($boxes, static fn(array $box): bool => $narrowest === $box['viewport']);
        $left = min(array_column($boxes, 'left'));
        $right = min(array_map(static fn(array $box): float => $narrowest - $box['left'] - $box['width'], $boxes));
        return array(min($gutters[0], max(0.0, (float) $left)), min($gutters[1], max(0.0, $right)));
    }

    /**
     * The width of a text column captured in the middle of the widest
     * viewport, which a constrained slot reproduces; null for any other.
     *
     * @param list<array{viewport:int,left:float|int,width:float|int}> $boxes One column's box per viewport.
     */
    public static function centeredWidth(array $boxes): ?float
    {
        if (array() === $boxes) return null;
        $box = $boxes[array_search(max(array_column($boxes, 'viewport')), array_column($boxes, 'viewport'), true)];
        return abs(2 * $box['left'] + $box['width'] - $box['viewport']) <= 4 ? (float) $box['width'] : null;
    }

    /**
     * Captured bodies can set a narrower column than the box their template
     * keeps around the slot, so a slot in such a box records the posts'
     * measured column. In a box already that wide it changes nothing.
     *
     * @param array<int,array<string,mixed>> $templates
     * @param array{width:float,gutters:array{float,float}}|null $column
     * @param array{width:float,columns:list<list<array<string,mixed>>>}|null $measured The width, and the columns of the posts that have it, one box per viewport.
     * @return array<int,array<string,mixed>>
     */
    public static function project(array $templates, ?array $column, ?array $measured = null, array &$declarations = array(), array &$records = array()): array
    {
        $edits = array();
        foreach ($templates as $index => $template) {
            if ('single' !== $template['slug']) continue;
            $markup = $template['canonical_block_markup'];
            if (null !== $measured) {
                $nested = self::nestedEdits($markup, $measured['width'], $measured['columns']);
                if (array() !== $nested) $edits[$index] = $nested;
            }
            if (null === $column) continue;
            // A slot inside a captured box is already in the column that box
            // sets: the bodies left it there when the template took it over.
            if (1 !== preg_match_all('/<!-- wp:post-content\s[^\n]*?\/-->/', $markup, $slots, PREG_OFFSET_CAPTURE)) continue;
            [$source, $offset] = $slots[0][0];
            if (!isset(self::SLOTS[$source]) || self::isNested($markup, $offset)) continue;
            $layout = array('layout' => array('type' => 'constrained', 'contentSize' => self::px($column['width'])));
            $padding = $column['gutters'];
            if ($padding[0] > 0 || $padding[1] > 0) $layout['style'] = array('spacing' => array('padding' => array('left' => self::px($padding[0]), 'right' => self::px($padding[1]))));
            $slot = '<!-- wp:post-content ' . BlockAttributes::encode(self::SLOTS[$source] + array('metadata' => array(self::MARKER => $layout))) . ' /-->';
            $edits[$index][$offset] = array($slot, strlen($source));
        }
        BindingAnchors::rewriteDocuments($templates, $edits, $declarations, $records);
        return $templates;
    }

    /**
     * The space the bodies keep between their text and the box around the
     * slot. That is their own, so a bare body lacks it. Only the least of it,
     * over every post and viewport, is safe: a wide box's inset would narrow
     * the text on a phone, and a box as wide as the column has none to give.
     *
     * @param list<list<array<string,mixed>>> $columns
     * @return array{float,float}
     */
    private static function insetInSlotBox(string $markup, int $offset, array $columns): array
    {
        $around = array();
        foreach ((new BlockMarkupIndex($markup))->ranges() as $range) {
            if ($range['offset'] >= $offset || $range['offset'] + $range['length'] <= $offset) continue;
            $attrs = PostBlocks::sourceAttributes(substr($markup, $range['offset'], $range['length']));
            $classes = array((string) ($attrs['className'] ?? ''));
            foreach (ArrayField::array($attrs, 'wrappers') as $wrapper) $classes[] = (string) ($wrapper['attributes']['class'] ?? '');
            foreach ($classes as $value) $around[] = array_fill_keys(preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
        }
        $left = $right = array();
        foreach ($columns as $boxes) foreach ($boxes as $box) {
            $slot = null;
            foreach (ArrayField::array($box, 'wrappers') as $wrapper) {
                $names = array_fill_keys(ArrayField::array($wrapper, 'classes'), true);
                if (array() !== $names && array() !== array_filter($around, static fn(array $classes): bool => array() === array_diff_key($names, $classes))) $slot = $wrapper;
            }
            if (null === $slot) return array(0.0, 0.0);
            $left[] = (float) $box['left'] - $slot['left'];
            $right[] = (float) $slot['left'] + $slot['width'] - $box['left'] - $box['width'];
        }
        return array() === $left ? array(0.0, 0.0) : array(max(0.0, min($left)), max(0.0, min($right)));
    }

    /**
     * @param list<list<array<string,mixed>>> $columns
     * @return array<int,array{string,int}> Slot edits by original byte offset.
     */
    private static function nestedEdits(string $markup, float $width, array $columns): array
    {
        $edits = array();
        preg_match_all('/<!-- wp:post-content(?:\s[^\n]*?)?\/-->/', $markup, $slots, PREG_OFFSET_CAPTURE);
        foreach ($slots[0] as [$source, $offset]) {
            $attrs = PostBlocks::sourceAttributes($source);
            if (isset($attrs['layout']) || !self::isNested($markup, $offset)) continue;
            $layout = array('layout' => array('type' => 'constrained', 'contentSize' => self::px($width)));
            [$left, $right] = self::insetInSlotBox($markup, $offset, $columns);
            if ($left > 0 || $right > 0) $layout['style'] = array('spacing' => array('padding' => array('left' => self::px($left), 'right' => self::px($right))));
            $attrs['metadata'][self::MARKER] = $layout;
            $edits[$offset] = array('<!-- wp:post-content ' . BlockAttributes::encode($attrs) . ' /-->', strlen($source));
        }
        return $edits;
    }

    /**
     * Theme source applying the recorded layout to posts the import did not
     * create, by captured identity or, where it was not kept, captured route.
     *
     * @param array<int,array<string,mixed>> $pages
     */
    public static function bootstrap(array $pages): string
    {
        $captured = array();
        foreach ($pages as $page) if ('post' === ($page['post_type'] ?? null) && isset($page['route']['path'])) $captured[trim((string) $page['route']['path'], '/')] = true;
        return strtr(<<<'PHP'
add_filter( 'render_block_data', static function ( array $block ): array {
    $layout = 'core/post-content' === ( $block['blockName'] ?? null ) ? ( $block['attrs']['metadata']['__MARKER__'] ?? null ) : null;
    if ( ! is_array( $layout ) || ! is_singular( 'post' ) ) return $block;
    $id = get_queried_object_id();
    if ( '' !== (string) get_post_meta( $id, '_blocks_engine_reconciliation_identity', true ) || isset( __CAPTURED__[ trim( (string) wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH ), '/' ) ] ) ) return $block;
    // The layout needs the slot's own element, which a layout frame leaves out.
    $classes = array_diff( preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ), array( '__FRAME__' ) );
    unset( $block['attrs']['className'] );
    if ( array() !== $classes ) $block['attrs']['className'] = implode( ' ', $classes );
    $block['attrs'] = array_merge( $block['attrs'], $layout );
    return $block;
} );
PHP, array('__MARKER__' => self::MARKER, '__FRAME__' => WordPressSitePlan::FRAME_CONTENT_CLASS, '__CAPTURED__' => BootstrapData::literal($captured)));
    }

    private static function isNested(string $markup, int $offset): bool
    {
        foreach ((new BlockMarkupIndex($markup))->ranges() as $range) {
            if ($range['offset'] < $offset && $range['offset'] + $range['length'] > $offset) return true;
        }
        return false;
    }

    private static function px(float|int $value): string
    {
        return round((float) $value, 3) . 'px';
    }
}
