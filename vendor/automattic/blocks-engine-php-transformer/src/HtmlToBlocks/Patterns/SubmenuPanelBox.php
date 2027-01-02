<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use DOMElement;

/**
 * The box of a dropdown panel as the source shows it open. Core renders one
 * list for the source's panel, the boxes in it and its list, with a box of its
 * own: 200px wide, unpadded, framed, at the left edge of the item.
 */
final class SubmenuPanelBox
{
    /** The width the wide menu's panel is read at. */
    public const WIDTH = 1440.0;

    private const LENGTH = '/^(?:auto|0|-?(?:\d+|\d*\.\d+)(?:px|%|r?em|v[wh])|(?:calc|min|max|clamp|var)\([^;{}]*\))$/D';

    public function __construct(
        private readonly StyleResolver $styles,
        private readonly SourceStyleResolutionState $sourceStyles,
        private readonly DOMElement $item
    ) {
    }

    /** Declarations for Core's open panel, or an empty string when the source lays the panel out in flow. */
    public function declarations(DOMElement $submenu, bool $placedAboveItem): string
    {
        $panel = $this->positionedPanel($submenu);
        if ( null === $panel || 'absolute' !== $this->values($panel, array( 'position' ))['position'] ) return '';
        $boxes = array();
        for ( $box = $panel; $box instanceof DOMElement; $box = 1 === $box->childElementCount ? $box->firstElementChild : null ) {
            $boxes[] = $box;
            if ( in_array(strtolower($box->tagName), array( 'ul', 'ol' ), true) ) break;
        }

        $css = $placedAboveItem ? '' : $this->offsets($panel);
        $css .= self::reset('margin', $this->lengths($panel, self::sides('margin')));
        $padded = $this->firstWith($boxes, 'padding');
        $list = $boxes[count($boxes) - 1];
        $holdsList = in_array(strtolower($list->tagName), array( 'ul', 'ol' ), true);
        $nested = $holdsList ? $this->nestedPadding($boxes) : '';
        if ( '' !== $nested ) $padded = count($boxes) - 1;
        $css .= self::reset('padding', '' !== $nested ? $nested : ( null === $padded ? '' : $this->lengths($boxes[$padded], self::sides('padding')) ));
        $framed = $this->firstWith($boxes, 'border');
        $border = '';
        foreach ( null === $framed ? array() : $this->values($boxes[$framed], array_merge(self::sides('border'), array( 'border-width', 'border-style', 'border-color' ))) as $property => $value ) $border .= self::declaration($property, $value);
        $css .= self::reset('border', $border);

        $sized = null;
        foreach ( $boxes as $index => $box ) {
            $width = $this->values($box, array( 'width' ))['width'] ?? 'auto';
            if ( 'auto' === $width || 1 !== preg_match(self::LENGTH, $width) || ( 0 < $index && '100%' === $width ) ) continue;
            $sized = $index;
            $inner = max($padded ?? -1, $framed ?? -1);
            $css .= 'width:' . $width . ';box-sizing:' . ( $inner > $index ? 'border-box' : ( $inner === $index ? ( $this->values($box, array( 'box-sizing' ))['box-sizing'] ?? 'content-box' ) : 'content-box' ) ) . ';';
            break;
        }
        $limits = array();
        foreach ( $boxes as $box ) $limits += $this->values($box, array( 'min-width', 'max-width' ));
        if ( null === $sized && isset($limits['min-width']) ) $css .= 'box-sizing:' . ( $this->values($panel, array( 'box-sizing' ))['box-sizing'] ?? 'content-box' ) . ';';
        $css .= 'min-width:' . ( 1 === preg_match(self::LENGTH, $limits['min-width'] ?? '') ? $limits['min-width'] : '0' ) . '!important;';
        if ( 1 === preg_match(self::LENGTH, $limits['max-width'] ?? '') ) $css .= 'max-width:' . $limits['max-width'] . ';';

        foreach ( array( 'border-radius', 'box-shadow' ) as $property ) {
            foreach ( $boxes as $box ) {
                $value = $this->values($box, array( $property ))[$property] ?? '';
                if ( ! CssValueInspector::isNonZero($value) ) continue;
                $css .= self::declaration($property, $value);
                break;
            }
        }
        $transform = $this->values($panel, array( 'transform' ))['transform'] ?? '';
        if ( '' !== $transform && ( $this->opensOnItemState($panel) || 'none' === ( $this->values($panel, array( 'display' ), false)['display'] ?? '' ) ) ) $css .= self::declaration('transform', $transform);

        return $css . ( $holdsList ? $this->columns($list) : '' );
    }

    /**
     * The padding of several boxes nested around the list, added up; empty when
     * fewer than two have any, one is not in px, or one of them states a width
     * that the padding of another lies outside of.
     *
     * @param list<DOMElement> $boxes
     */
    private function nestedPadding(array $boxes): string
    {
        $sum = array( 0.0, 0.0, 0.0, 0.0 );
        $padded = 0;
        foreach ( $boxes as $index => $box ) {
            $values = $this->values($box, array_merge(self::sides('padding'), array( 'width', 'box-sizing' )));
            $sides = isset($values['padding']) ? CssValueInspector::expandBoxShorthand($values['padding']) : array( '0', '0', '0', '0' );
            foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side => $name ) $sides[$side] = $values['padding-' . $name] ?? $sides[$side];
            $lengths = array();
            foreach ( $sides as $value ) {
                if ( 1 !== preg_match('/^(?:(\d+|\d*\.\d+)px|0)$/D', trim((string) $value), $match) ) return '';
                $lengths[] = (float) ( $match[1] ?? 0 );
            }
            $own = array() !== array_filter($lengths);
            $width = $values['width'] ?? 'auto';
            if ( 'auto' !== $width && ( 0 < $index ? '100%' !== $width : $own && 'border-box' !== ( $values['box-sizing'] ?? '' ) ) ) return '';
            if ( $own ) ++$padded;
            foreach ( $lengths as $side => $length ) $sum[$side] += $length;
        }

        return $padded < 2 ? '' : 'padding:' . implode(' ', array_map(static fn (float $length): string => 0.0 === $length ? '0' : round($length, 4) . 'px', $sum)) . ';';
    }

    /** The columns the source list flows its entries in (`column-count:3`). Core's flex column would ignore them. */
    private function columns(DOMElement $list): string
    {
        $css = '';
        foreach ( $this->values($list, array( 'columns', 'column-count', 'column-width', 'column-gap', 'gap' )) as $property => $value ) {
            $value = trim($this->styles->customProperties->resolveAtViewport($value, $list, self::WIDTH));
            if ( 1 === preg_match('/^[a-z0-9.%+*\/() -]+$/iD', $value) && ! str_contains($value, 'var(') ) $css .= $property . ':' . $value . ';';
        }

        return 1 === preg_match('/(?:^|;)(?:columns|column-count|column-width):(?!auto;)/', $css) ? 'display:block!important;' . $css : '';
    }

    /** The box from the list outwards that the source takes out of flow. */
    private function positionedPanel(DOMElement $submenu): ?DOMElement
    {
        for ( $box = $submenu; $box instanceof DOMElement && ! $box->isSameNode($this->item); $box = $box->parentNode ) {
            if ( ! in_array($this->values($box, array( 'position' ))['position'] ?? 'static', array( 'static', 'initial', 'unset' ), true) ) return $box;
        }

        return null;
    }

    /** A side the source leaves out keeps the panel where it would flow: at the item's start, under its label. */
    private function offsets(DOMElement $panel): string
    {
        $offsets = array_filter($this->values($panel, array( 'top', 'right', 'bottom', 'left' )), static fn (string $value): bool => 'auto' !== $value && 1 === preg_match(self::LENGTH, $value));
        if ( ! isset($offsets['left']) && ! isset($offsets['right']) ) $offsets['left'] = '0';
        if ( ! isset($offsets['top']) && ! isset($offsets['bottom']) ) $offsets['top'] = '100%';
        $css = '';
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) $css .= $side . ':' . ( $offsets[$side] ?? 'auto' ) . ';';

        return $css;
    }

    /** @param list<DOMElement> $boxes */
    private function firstWith(array $boxes, string $space): ?int
    {
        foreach ( $boxes as $index => $box ) {
            foreach ( $this->values($box, array_merge(self::sides($space), 'border' === $space ? array( 'border-width' ) : array())) as $value ) {
                if ( 'border' === $space ? 1 !== preg_match('/^(?:0(?:px)?|none|medium)\b/', $value) : CssValueInspector::isNonZero($value) ) return $index;
            }
        }

        return null;
    }

    /** @param list<string> $properties */
    private function lengths(DOMElement $box, array $properties): string
    {
        $css = '';
        foreach ( $this->values($box, $properties) as $property => $value ) {
            if ( array() === array_filter(preg_split('/\s+(?![^(]*\))/', $value) ?: array(), static fn (string $length): bool => 1 !== preg_match(self::LENGTH, $length)) ) $css .= $property . ':' . $value . ';';
        }

        return $css;
    }

    /** Core's own space goes unless the source's shorthand, first in cascade order, already replaces it. */
    private static function reset(string $space, string $css): string
    {
        return ( str_starts_with($css, $space . ':') ? '' : $space . ':0;' ) . $css;
    }

    private static function declaration(string $property, string $value): string
    {
        return 1 === preg_match('/[;{}]|url\(/', $value) ? '' : $property . ':' . $value . ';';
    }

    /** @return list<string> */
    private static function sides(string $space): array
    {
        return array( $space, $space . '-top', $space . '-right', $space . '-bottom', $space . '-left' );
    }

    /**
     * The box's values at the wide viewport, in cascade order, with those its
     * item's hover or focus gives it.
     *
     * @param list<string> $properties
     * @return array<string, string>
     */
    private function values(DOMElement $box, array $properties, bool $open = true): array
    {
        $values = $this->styles->authorViewport->atViewport($box, $properties, self::WIDTH);
        foreach ( $open ? $this->openRules($box) : array() as $declarations ) {
            foreach ( array_intersect_key($declarations, array_flip($properties)) as $property => $value ) {
                unset($values[$property]);
                $values[$property] = (string) $value;
            }
        }

        return array_map(static fn (string $value): string => trim(CssValueInspector::withoutImportant($value)), $values);
    }

    private function opensOnItemState(DOMElement $panel): bool
    {
        return array() !== $this->openRules($panel);
    }

    /** @return list<array<string, mixed>> */
    private function openRules(DOMElement $box): array
    {
        $rules = array();
        foreach ( $this->sourceStyles->matchingRevealStateRules($box) as $rule ) {
            if ( in_array((string) ( $rule['state'] ?? '' ), array( 'hover', 'focus', 'focus-within' ), true)
                && $this->sourceStyles->matches($this->item, (string) ( $rule['state_subject_selector'] ?? '' )) ) $rules[] = (array) ( $rule['declarations'] ?? array() );
        }

        return $rules;
    }
}
