<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use DOMElement;

/**
 * Whether the author stylesheet lays two siblings over one another at some
 * viewport: one of them out of flow (`position: absolute`/`fixed`), or both
 * placed in intersecting areas of their parent grid. Such a pair is a layered
 * composition, never two panes beside each other.
 */
final class SiblingOverlay
{
    private const PLACEMENT = array(
        'grid-area' => array( 'row-start', 'column-start', 'row-end', 'column-end' ),
        'grid-row' => array( 'row-start', 'row-end' ),
        'grid-column' => array( 'column-start', 'column-end' ),
        'grid-row-start' => array( 'row-start' ),
        'grid-row-end' => array( 'row-end' ),
        'grid-column-start' => array( 'column-start' ),
        'grid-column-end' => array( 'column-end' ),
    );

    public function __construct(private readonly StyleResolver $styleResolver)
    {
    }

    public function existsAtAnyViewport(DOMElement $parent, DOMElement $first, DOMElement $second): bool
    {
        $properties = array( 'display', 'position', ...array_keys(self::PLACEMENT) );
        // Most siblings state no position or placement at any viewport.
        $stated = array_keys($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($first, $properties)
            + $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($second, $properties));
        if ( array() === array_diff($stated, array( 'display' )) ) {
            return false;
        }

        $viewports = array( StyleResolver::MOBILE_REFERENCE_WIDTH, StyleResolver::DESKTOP_REFERENCE_WIDTH );
        foreach ( $this->styleResolver->authorViewport->widthBreakpoints() as $breakpoint ) {
            array_push($viewports, max(1.0, $breakpoint - 1.0), $breakpoint, $breakpoint + 1.0);
        }
        foreach ( $this->styleResolver->authorViewport->distinctWidths($viewports) as $viewport ) {
            $items = array(
                $this->styleResolver->authorViewport->atViewport($first, $properties, $viewport),
                $this->styleResolver->authorViewport->atViewport($second, $properties, $viewport),
            );
            $displays = array_map(static fn (array $item): string => CssValueInspector::declared($item, 'display'), $items);
            if ( in_array('none', $displays, true) ) {
                continue;
            }
            foreach ( $items as $item ) {
                if ( in_array(CssValueInspector::declared($item, 'position'), array( 'absolute', 'fixed' ), true) ) {
                    return true;
                }
            }
            if ( $this->shareGridAreaAt($parent, $first, $second, $viewport) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether the author places both siblings in intersecting areas of their parent grid at one viewport. */
    public function shareGridAreaAt(DOMElement $parent, DOMElement $first, DOMElement $second, float $viewport): bool
    {
        if ( ! $this->isGridAt($parent, $viewport) ) {
            return false;
        }
        $style = $this->styleResolver->authorViewport;
        $placement = array_keys(self::PLACEMENT);
        $one = $this->gridLines($first, $style->atViewport($first, $placement, $viewport), $viewport);
        $two = $this->gridLines($second, $style->atViewport($second, $placement, $viewport), $viewport);

        return self::intersects($one, $two, 'row') && self::intersects($one, $two, 'column');
    }

    public function isGridAt(DOMElement $element, float $viewport): bool
    {
        return in_array(CssValueInspector::declared($this->styleResolver->authorViewport->atViewport($element, array( 'display' ), $viewport), 'display'), array( 'grid', 'inline-grid' ), true);
    }

    /**
     * The four grid lines the declarations name, `auto` where they name none.
     *
     * @param array<string, string> $declarations In cascade order, the winning declaration last.
     * @return array<string, string>
     */
    private function gridLines(DOMElement $element, array $declarations, float $viewport): array
    {
        $lines = array_fill_keys(self::PLACEMENT['grid-area'], 'auto');
        foreach ( array_keys($declarations) as $property ) {
            $sides = self::PLACEMENT[ $property ] ?? null;
            if ( null === $sides ) {
                continue;
            }
            $value = $this->styleResolver->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($declarations[ $property ]), $element, $viewport);
            $parts = array_map('trim', CssValueSplitter::splitTopLevel($value, array( '/' )));
            foreach ( $sides as $index => $side ) {
                // An omitted line repeats the custom identifier of the line it
                // pairs with (an omitted column start, the row start's).
                $pair = $parts[ max(0, $index - 2) ] ?? $parts[0] ?? '';
                $lines[ $side ] = $parts[ $index ] ?? ( self::isAreaName($pair) ? $pair : 'auto' );
            }
        }

        return $lines;
    }

    private static function isAreaName(string $line): bool
    {
        return 1 === preg_match('/^-?[a-z_][\w-]*$/i', $line)
            && ! in_array(strtolower($line), array( 'auto', 'span', 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ), true);
    }

    /**
     * Whether two items are both placed on one axis and share a track there.
     * An auto-placed item takes a free cell, so it intersects nothing.
     *
     * @param array<string, string> $one
     * @param array<string, string> $two
     */
    private static function intersects(array $one, array $two, string $axis): bool
    {
        $start = $axis . '-start';
        $end = $axis . '-end';
        if ( self::isAreaName($one[ $start ]) ) {
            return $one[ $start ] === $two[ $start ] && $one[ $end ] === $two[ $end ];
        }
        $first = self::trackRange($one[ $start ], $one[ $end ]);
        $second = self::trackRange($two[ $start ], $two[ $end ]);

        return null !== $first && null !== $second && $first[0] < $second[1] && $second[0] < $first[1];
    }

    /** @return array{int, int}|null First line and the line after the last track, or null when not numbered from the start. */
    private static function trackRange(string $start, string $end): ?array
    {
        if ( 1 !== preg_match('/^[1-9]\d*$/', $start) ) {
            return null;
        }
        $from = (int) $start;
        if ( 1 === preg_match('/^[1-9]\d*$/', $end) && (int) $end !== $from ) {
            return array( min($from, (int) $end), max($from, (int) $end) );
        }
        if ( 1 === preg_match('/^span\s+([1-9]\d*)$/', $end, $span) ) {
            return array( $from, $from + (int) $span[1] );
        }

        // `-1` is the last line of the explicit grid.
        return array( $from, '-1' === $end ? PHP_INT_MAX : $from + 1 );
    }
}
