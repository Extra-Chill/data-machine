<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;

/**
 * The padding a button needs once the boxes around its label are gone.
 *
 * core/button and provider submits render the caption directly, so the margin
 * and padding of the source's inner label boxes have no element left to sit
 * on. Added to the control's own padding they keep the source size and label
 * position. This class only does the arithmetic: callers resolve the
 * declarations for one viewport or condition and decide who carries the sum.
 */
final class ButtonLabelInset
{
    /** Declarations {@see self::padding()} reads from the control and each label box. */
    public const PROPERTIES = array(
        'display', 'position', 'float', 'width', 'height', 'box-sizing',
        'background', 'background-color', 'background-image', 'box-shadow', 'outline',
        'border', 'border-width', 'border-style',
        ...self::SPACING_PROPERTIES,
    );
    public const SPACING_PROPERTIES = array(
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'margin-block', 'margin-inline', 'margin-block-start', 'margin-block-end', 'margin-inline-start', 'margin-inline-end',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'padding-block', 'padding-inline', 'padding-block-start', 'padding-block-end', 'padding-inline-start', 'padding-inline-end',
    );
    /** Declarations {@see self::alignment()} reads from each label box, besides its width. */
    public const ALIGNMENT_PROPERTIES = array(
        'display', 'position', 'text-align', 'vertical-align', 'justify-content', 'flex', 'flex-grow',
        'margin', 'margin-left', 'margin-right', 'margin-inline', 'margin-inline-start', 'margin-inline-end',
    );
    /** Declarations with which a flex or grid box places its items. */
    public const ITEM_PLACEMENT_PROPERTIES = array(
        'flex-direction', 'flex-flow', 'align-items', 'align-content', 'justify-items', 'justify-content', 'place-items', 'place-content',
    );
    /** The margin collapses out through a control that does not contain it. */
    private const LEAKS = 'leaks';
    private const SIDES = array( 'top', 'right', 'bottom', 'left' );
    /** Sizes that follow the label, so they shrink when its spacing goes. */
    private const CONTENT_SIZES = array( '', 'auto', 'max-content', 'min-content', 'fit-content' );
    private const ITEM_CONTAINERS = array( 'flex', 'inline-flex', 'grid', 'inline-grid' );
    /** Displays that contain the margins of their first and last block. */
    private const FORMATTING_ROOTS = array( 'inline-block', 'flow-root', ...self::ITEM_CONTAINERS );
    private const BLOCK_LEVEL = array( 'block', 'list-item', ...self::FORMATTING_ROOTS );
    private const BLOCK_TAGS = array( 'div', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'section', 'article', 'header', 'footer', 'main' );

    /**
     * Control padding plus the spacing of its label boxes, outermost first.
     * Null when the boxes' spacing cannot be stated as the control's padding:
     * a painted box, one taken out of flow, or a length with no fixed sum.
     *
     * @param array{tag: string, declarations: array<string, string>} $control
     * @param list<array{tag: string, declarations: array<string, string>}> $boxes
     * @return array{padding: array{0: string, 1: string, 2: string, 3: string}, adds: bool}|null
     */
    public static function padding(array $control, array $boxes): ?array
    {
        $outer = $control['declarations'];
        $native = 'button' === $control['tag'];
        $total = self::sides($outer, 'padding', $native ? array( '1px', '6px', '1px', '6px' ) : array( '0', '0', '0', '0' ));
        if ( null === $total ) return null;
        $display = self::keyword($outer, 'display');
        // Margins of the first and last block collapse through a plain block.
        $contains = $native || in_array($display, self::FORMATTING_ROOTS, true);
        $itemContainer = in_array($display, self::ITEM_CONTAINERS, true);
        // A fixed content box already holds the label's spacing.
        $contentBox = 'content-box' === self::keyword($outer, 'box-sizing', $native ? 'border-box' : 'content-box');
        $skip = array();
        if ( $contentBox && ! in_array(self::keyword($outer, 'height'), self::CONTENT_SIZES, true) ) $skip = array( 0, 2 );
        if ( $contentBox && ! in_array(self::keyword($outer, 'width'), self::CONTENT_SIZES, true) ) array_push($skip, 1, 3);

        $adds = false;
        // Per vertical side, the outer margin the next box's margin collapses
        // with; null when something separates the two.
        $openMargins = array();
        foreach ( array( 0, 2 ) as $side ) {
            $openMargins[$side] = $contains || ! CssValueInspector::isZeroLength($total[$side]) ? null : self::LEAKS;
        }
        foreach ( $boxes as $box ) {
            $declarations = $box['declarations'];
            $display = self::keyword($declarations, 'display');
            if ( 'contents' === $display ) continue;
            if ( 'none' === $display || self::paints($declarations)
                || ! in_array(self::keyword($declarations, 'position'), array( '', 'static', 'relative' ), true)
                || ( ! $itemContainer && ! in_array(self::keyword($declarations, 'float'), array( '', 'none' ), true) ) ) {
                return null;
            }
            $blockLevel = $itemContainer || in_array($display, self::BLOCK_LEVEL, true)
                || ( '' === $display && in_array($box['tag'], self::BLOCK_TAGS, true) );
            $margin = self::sides($declarations, 'margin', array( '0', '0', '0', '0' ));
            $padding = self::sides($declarations, 'padding', array( '0', '0', '0', '0' ));
            if ( null === $margin || null === $padding ) return null;
            // An inline-level box's own margins never collapse.
            if ( str_starts_with($display, 'inline-') ) $openMargins = array( 0 => null, 2 => null );
            foreach ( self::SIDES as $side => $unused ) {
                $vertical = 0 === $side % 2;
                // Inline boxes do not move their line vertically.
                if ( in_array($side, $skip, true) || ( $vertical && ! $blockLevel ) ) continue;
                $spacing = array( $margin[$side], $padding[$side] );
                if ( $vertical && null !== $openMargins[$side] ) {
                    if ( self::LEAKS === $openMargins[$side] || $margin[$side] === $openMargins[$side] ) {
                        $spacing[0] = '0';
                    } elseif ( ! CssValueInspector::isZeroLength($openMargins[$side]) && ! CssValueInspector::isZeroLength($margin[$side]) ) {
                        // The larger of two unequal lengths wins; leave that to the source.
                        return null;
                    }
                }
                foreach ( $spacing as $length ) {
                    if ( CssValueInspector::isZeroLength($length) ) continue;
                    $total[$side] = self::sum($total[$side], $length);
                    $adds = true;
                }
            }
            $isolates = $itemContainer || in_array($display, self::FORMATTING_ROOTS, true);
            $itemContainer = in_array($display, self::ITEM_CONTAINERS, true);
            foreach ( array( 0, 2 ) as $side ) {
                if ( $isolates || ! CssValueInspector::isZeroLength($padding[$side]) ) {
                    $openMargins[$side] = null;
                } elseif ( null === $openMargins[$side] || CssValueInspector::isZeroLength($openMargins[$side]) ) {
                    $openMargins[$side] = $margin[$side];
                }
            }
        }

        return array( 'padding' => $total, 'adds' => $adds );
    }

    /**
     * Link declarations that place the caption where its label boxes, outermost
     * first, aligned it; '' when they align nothing.
     *
     * @param array{tag: string, declarations: array<string, string>} $control
     * @param list<array{tag: string, declarations: array<string, string>}> $boxes
     * @param list<array{tag: string, declarations: array<string, string>}> $items Elements the saved label keeps inside the last box.
     */
    public static function alignment(array $control, array $boxes, array $items = array()): string
    {
        $outer = $control['declarations'];
        $table = array( 'table' => 'grid', 'inline-table' => 'inline-grid!important' )[self::keyword($outer, 'display')] ?? '';
        $text = '';
        $placement = '';
        $packing = isset($boxes[0]) ? self::autoMarginPacking($outer, $boxes[0]['declarations']) : '';
        foreach ( $boxes as $index => $box ) {
            $declarations = $box['declarations'];
            $display = self::keyword($declarations, 'display');
            $cell = 'table-cell' === $display;
            // Only a box as wide as the link moves its text within the link.
            $fills = $cell || ( in_array(self::keyword($declarations, 'width'), array( '', 'auto', '100%' ), true)
                && ( in_array($display, array( 'block', 'flex' ), true) || ( '' === $display && in_array($box['tag'], self::BLOCK_TAGS, true) ) ) );
            if ( ! $fills ) break;
            if ( 'flex' === $display ) {
                // The row packs the label, unless the box is itself an item of
                // the control's row and so only as wide as its label.
                $row = isset($boxes[$index + 1]) ? array( $boxes[$index + 1] ) : $items;
                $packed = ( 0 === $index && self::isRow($outer) ) || 1 < count($row) ? '' : self::rowPacking($declarations, $row[0]['declarations'] ?? array());
                if ( '' !== $packed ) $text = 'text-align:' . $packed . '!important';
                break;
            }
            $align = self::keyword($declarations, 'text-align');
            if ( in_array($align, array( 'left', 'center', 'right', 'start', 'end', 'justify' ), true) ) {
                $text = 'text-align:' . $align . '!important';
            }
            // A sized table stretches its cell, which places the text line in
            // it. The link has no cell left, so its own grid places the line.
            $vertical = array( 'middle' => 'center', 'bottom' => 'end' )[self::keyword($declarations, 'vertical-align')] ?? '';
            if ( 0 === $index && $cell && '' !== $table && '' !== $vertical
                && ! in_array(self::keyword($outer, 'width'), self::CONTENT_SIZES, true)
                && ! in_array(self::keyword($outer, 'height'), self::CONTENT_SIZES, true) ) {
                $placement = 'display:' . $table . ';align-content:' . $vertical;
            }
        }

        return implode(';', array_filter(array( $text, $placement, $packing )));
    }

    /**
     * Link declarations that place an icon, the whole label, where the first
     * flex or grid box around it did; '' when no such box spans the link.
     *
     * @param array{tag: string, declarations: array<string, string>} $control
     * @param list<array{tag: string, declarations: array<string, string>}> $boxes
     */
    public static function iconPlacement(array $control, array $boxes): string
    {
        $outer = self::keyword($control['declarations'], 'display', 'button' === $control['tag'] ? 'inline-block' : 'inline');
        // An inline link has no box to fill, and a flex or grid one places its label itself.
        if ( ! in_array($outer, array( 'block', 'inline-block', 'flow-root' ), true) ) return '';
        $tall = true;
        foreach ( $boxes as $box ) {
            $declarations = $box['declarations'];
            $display = self::keyword($declarations, 'display');
            if ( 'contents' === $display ) continue;
            $width = self::keyword($declarations, 'width');
            $blockLevel = in_array($display, array( 'block', 'flow-root', 'flex', 'grid' ), true)
                || ( '' === $display && in_array($box['tag'], self::BLOCK_TAGS, true) );
            if ( '100%' !== $width && ! ( $blockLevel && in_array($width, array( '', 'auto' ), true) ) ) return '';
            if ( ! in_array(self::keyword($declarations, 'position'), array( '', 'static', 'relative' ), true) ) return '';
            $tall = $tall && '100%' === self::keyword($declarations, 'height');
            if ( ! in_array($display, self::ITEM_CONTAINERS, true) ) continue;

            $placement = array_filter(
                array_map(static fn (string $value): string => CssValueInspector::withoutImportant($value), array_intersect_key($declarations, array_flip(self::ITEM_PLACEMENT_PROPERTIES))),
                static fn (string $value): bool => 1 === preg_match('/^[a-z][a-z -]*$/i', $value)
            );
            $grid = str_ends_with($display, 'grid');
            if ( ! $tall ) {
                // The box is only as tall as the icon, so it stays at the top of the link.
                $column = str_contains(( $placement['flex-direction'] ?? '' ) . ' ' . ( $placement['flex-flow'] ?? '' ), 'column');
                $start = $grid ? array( 'align-items' => 'start', 'align-content' => 'start' ) : array( ( $column ? 'justify-content' : 'align-items' ) => 'start' );
                // Last, so a `place-*` shorthand does not state the axis again.
                $placement = array_diff_key($placement, $start, array( 'align-content' => true )) + $start;
            }
            if ( array() === array_diff_key($placement, array( 'flex-direction' => true, 'flex-flow' => true )) ) return '';
            // An image stretches to the row's height where the icon's box did.
            if ( ! $grid && ! isset($placement['align-items']) && ! isset($placement['place-items']) ) $placement['align-items'] = 'start';
            $rule = 'display:' . ( 'inline-block' === $outer ? 'inline-' : '' ) . ( $grid ? 'grid' : 'flex' );
            foreach ( $placement as $property => $value ) $rule .= ';' . $property . ':' . $value;

            return $rule;
        }

        return '';
    }

    /**
     * The row packing that places the caption where automatic side margins put
     * its label box, or '' when the box takes up the free space itself.
     *
     * Only the item of a flex row moves by its automatic margins, and they win
     * over the row's own `justify-content`. The bare caption has no margins.
     *
     * @param array<string, string> $control
     * @param array<string, string> $label
     */
    private static function autoMarginPacking(array $control, array $label): string
    {
        $packing = self::isRow($control) && self::isContentSizedItem($label) ? self::autoMarginAlignment($label) : '';

        return '' === $packing ? '' : 'justify-content:' . $packing . '!important';
    }

    /**
     * Where a flex row's own packing puts its only item, or '' when the item
     * fills the row or the row states no packing.
     *
     * @param array<string, string> $row
     * @param array<string, string> $item
     */
    private static function rowPacking(array $row, array $item): string
    {
        if ( ! self::isRow($row) || ! self::isContentSizedItem($item)
            || str_contains(self::keyword($row, 'flex-direction') . ' ' . self::keyword($row, 'flex-flow'), 'reverse') ) {
            return '';
        }
        $margins = self::autoMarginAlignment($item);

        return '' !== $margins ? $margins : match ( self::keyword($row, 'justify-content') ) {
            'center', 'space-around', 'space-evenly' => 'center',
            'end', 'flex-end' => 'end',
            'right' => 'right',
            default => '',
        };
    }

    /** @param array<string, string> $box */
    private static function isRow(array $box): bool
    {
        return in_array(self::keyword($box, 'display'), array( 'flex', 'inline-flex' ), true)
            && ! str_contains(self::keyword($box, 'flex-direction') . ' ' . self::keyword($box, 'flex-flow'), 'column');
    }

    /** @param array<string, string> $item */
    private static function isContentSizedItem(array $item): bool
    {
        return 'contents' !== self::keyword($item, 'display')
            && in_array(self::keyword($item, 'position'), array( '', 'static', 'relative' ), true)
            && in_array(self::keyword($item, 'width'), self::CONTENT_SIZES, true)
            && in_array(strtok(self::keyword($item, 'flex', '0'), ' '), array( '0', 'none', 'initial' ), true)
            && 0.0 >= (float) self::keyword($item, 'flex-grow');
    }

    /**
     * Where automatic side margins put a box narrower than its line, or ''
     * when neither side is automatic.
     *
     * @param array<string, string> $box
     */
    public static function autoMarginAlignment(array $box): string
    {
        $margin = self::sides($box, 'margin', array( '0', '0', '0', '0' ), true);

        return match ( array( 'auto' === ( $margin[3] ?? '' ), 'auto' === ( $margin[1] ?? '' ) ) ) {
            array( true, true ) => 'center',
            array( true, false ) => 'right',
            array( false, true ) => 'left',
            default => '',
        };
    }

    /** @param array{0: string, 1: string, 2: string, 3: string} $sides */
    public static function shorthand(array $sides): string
    {
        [$top, $right, $bottom, $left] = $sides;
        if ( $left !== $right ) return implode(' ', $sides);
        if ( $bottom !== $top ) return "{$top} {$right} {$bottom}";
        return $right !== $top ? "{$top} {$right}" : $top;
    }

    /**
     * Physical sides of one box property family, in declaration order.
     *
     * @param array<string, string> $declarations
     * @param array{0: string, 1: string, 2: string, 3: string} $sides Values of the undeclared sides.
     * @param bool $keepAuto Report an automatic margin as `auto` instead of the zero it adds.
     * @return array{0: string, 1: string, 2: string, 3: string}|null
     */
    private static function sides(array $declarations, string $family, array $sides, bool $keepAuto = false): ?array
    {
        $targets = array(
            '' => array( 0, 1, 2, 3 ), '-top' => array( 0 ), '-right' => array( 1 ), '-bottom' => array( 2 ), '-left' => array( 3 ),
            '-block' => array( 0, 2 ), '-inline' => array( 3, 1 ),
            '-block-start' => array( 0 ), '-block-end' => array( 2 ), '-inline-start' => array( 3 ), '-inline-end' => array( 1 ),
        );
        foreach ( $declarations as $property => $value ) {
            if ( ! str_starts_with($property, $family) ) continue;
            $sidesOf = $targets[substr($property, strlen($family))] ?? null;
            if ( null === $sidesOf ) continue;
            $value = CssValueInspector::withoutImportant($value);
            if ( str_contains($value, 'var(') ) return null;
            $expanded = CssValueInspector::expandBoxShorthand($value);
            foreach ( $sidesOf as $index => $side ) {
                $length = strtolower($expanded[$index]);
                // Neither property inherits, and both start at zero.
                if ( in_array($length, array( 'initial', 'unset' ), true) ) $length = '0';
                if ( 'margin' === $family && 'auto' === $length ) {
                    $sides[$side] = $keepAuto ? 'auto' : '0';
                    continue;
                }
                if ( ! CssValueInspector::isZeroLength($length) && ! self::isLength($length) ) return null;
                $sides[$side] = $length;
            }
        }

        return $sides;
    }

    /** A length that adds to another without knowing the container: no percentages, no negative pull. */
    public static function isLength(string $value): bool
    {
        return 1 === preg_match('/^(?:\d+\.?\d*|\.\d+)[a-z]+$/', $value)
            || ( 1 === preg_match('/^(?:calc|min|max|clamp)\([^{}<>;]+\)$/', $value) && ! str_contains($value, '%') && ! preg_match('/(?:^|[\s(,*])-/', $value) );
    }

    /** Two lengths as one, through calc() when their units differ. */
    public static function sum(string $left, string $right): string
    {
        if ( CssValueInspector::isZeroLength($left) ) return $right;
        if ( preg_match('/^([\d.]+)([a-z]+)$/', $left, $a) && preg_match('/^([\d.]+)([a-z]+)$/', $right, $b) && $a[2] === $b[2] ) {
            return substr(CssLength::format((float) $a[1] + (float) $b[1]), 0, -2) . $a[2];
        }

        return 'calc(' . $left . ' + ' . $right . ')';
    }

    /** @param array<string, string> $declarations */
    private static function keyword(array $declarations, string $property, string $default = ''): string
    {
        $value = CssValueInspector::comparable($declarations[$property] ?? '');

        return '' === $value ? $default : $value;
    }

    /** @param array<string, string> $declarations */
    private static function paints(array $declarations): bool
    {
        $style = '';
        foreach ( $declarations as $property => $value ) $style .= $property . ':' . CssValueInspector::withoutImportant($value) . ';';

        return WrapperDecision::buttonLabelWrapper($style)->isPreserve();
    }
}
