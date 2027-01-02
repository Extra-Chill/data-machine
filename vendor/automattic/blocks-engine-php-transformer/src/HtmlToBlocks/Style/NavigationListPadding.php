<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use DOMElement;

/**
 * The padding a menu's list has in its open phone menu: the list's own, as the
 * whole author cascade resolves it there, inside any padding of the panel box
 * the list stands in for. @internal
 */
final class NavigationListPadding
{
    private const SIDES = array( 'top', 'right', 'bottom', 'left' );

    /** The axis shorthands survive parsing only while a variable may hold both sides. */
    private const PROPERTIES = array(
        'padding' => self::SIDES,
        'padding-block' => array( 'top', 'bottom' ),
        'padding-inline' => array( 'left', 'right' ),
        'padding-top' => array( 'top' ),
        'padding-right' => array( 'right' ),
        'padding-bottom' => array( 'bottom' ),
        'padding-left' => array( 'left' ),
    );

    /**
     * @param list<string> $panelPadding The panel's padding declarations.
     * @param bool $everyWidth Whether the menu also opens at desktop widths, where phone padding may not hold.
     * @return list<string> The panel's declarations unchanged when the list adds no padding this can state.
     */
    public static function within(array $panelPadding, HtmlTransformerSession $session, StyleResolver $styles, DOMElement $list, bool $rightToLeft, bool $everyWidth): array
    {
        // Script writes this padding for the captured header, not the author.
        if ( $list->hasAttribute(CaptureEvidence::fluidIgnorePaddingAttribute()) ) {
            return $panelPadding;
        }
        // `padding-inline` is resolved as in left-to-right text, which would pad
        // the wrong side here.
        if ( $rightToLeft && self::isFlowRelative($session, $list) ) {
            return $panelPadding;
        }
        $own = self::at($styles, $list, StyleResolver::MOBILE_REFERENCE_WIDTH);
        if ( null === $own || array() === array_filter($own, CssValueInspector::isNonZero(...))
            || ( $everyWidth && $own !== self::at($styles, $list, StyleResolver::DESKTOP_REFERENCE_WIDTH) ) ) {
            return $panelPadding;
        }
        $panel = self::sides(SourceDeclarations::parse(implode(';', $panelPadding)));
        if ( null === $panel ) {
            return $panelPadding;
        }
        $padding = array();
        foreach ( self::SIDES as $side ) {
            $padding[] = self::sum($panel[$side], $own[$side]);
        }

        return array( 'padding:' . implode(' ', $padding) . '!important' );
    }

    private static function isFlowRelative(HtmlTransformerSession $session, DOMElement $list): bool
    {
        return str_contains(strtolower($list->getAttribute('style')), 'padding-inline')
            || array() !== array_filter($session->authorStyleAnalysis()->subjectRuleCandidates($list), static fn (array $rule): bool => isset($rule['flow_relative_padding']));
    }

    /** @return array<string, string>|null */
    private static function at(StyleResolver $styles, DOMElement $list, float $width): ?array
    {
        $declarations = $styles->authorViewport->atViewport($list, array_keys(self::PROPERTIES), $width);
        foreach ( $declarations as $property => $value ) {
            $declarations[$property] = $styles->customProperties->resolveAtViewport($value, $list, $width);
        }

        return self::sides($declarations);
    }

    /**
     * @param array<string, string> $declarations In cascade order, the winner last.
     * @return array<string, string>|null Null when a value is not a plain length.
     */
    private static function sides(array $declarations): ?array
    {
        $sides = array_fill_keys(self::SIDES, '0');
        foreach ( $declarations as $property => $value ) {
            $values = CssValueSplitter::splitTopLevelWhitespace(trim(CssValueInspector::withoutImportant($value)));
            $targets = self::PROPERTIES[$property];
            if ( array() === $values || count($values) > count($targets) || array() !== array_filter($values, static fn (string $length): bool => ! self::isLength($length)) ) {
                return null;
            }
            foreach ( $targets as $index => $side ) {
                // As in CSS, a missing side repeats the one opposite it, or else the first.
                $sides[$side] = $values[$index] ?? $values[$index - 2] ?? $values[0];
            }
        }

        return $sides;
    }

    private static function isLength(string $value): bool
    {
        return 1 === preg_match('/^(?:0|\+?(?:\d+\.?\d*|\.\d+)(?:[a-z]+|%))$/iD', $value)
            || ( 1 === preg_match('/^(?:calc|min|max|clamp)\(.*\)$/iD', $value) && 1 !== preg_match('/[{}<>;]|var\(|env\(/i', $value) );
    }

    private static function sum(string $panel, string $own): string
    {
        if ( ! CssValueInspector::isNonZero($panel) || ! CssValueInspector::isNonZero($own) ) {
            return CssValueInspector::isNonZero($panel) ? $panel : ( CssValueInspector::isNonZero($own) ? $own : '0' );
        }
        $panelPixels = str_ends_with(strtolower($panel), 'px') ? CssLength::toPx($panel) : null;
        $ownPixels = str_ends_with(strtolower($own), 'px') ? CssLength::toPx($own) : null;

        return null !== $panelPixels && null !== $ownPixels ? CssLength::format($panelPixels + $ownPixels) : 'calc(' . $panel . ' + ' . $own . ')';
    }
}
