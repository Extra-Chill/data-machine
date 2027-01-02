<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * The fixed phone panel a menu button opens below its header: the box around
 * the menu, not around the button, that spans the screen from an authored
 * `top`. Its closed state (zero width, hidden, moved aside) is not carried,
 * and its open state is read from the class that shows it.
 */
final class OffsetNavigationPanel
{
    /** Core's own overlay level, for a panel that states none. */
    public const CORE_OVERLAY_LEVEL = 100000;

    private const PROPERTIES = array( 'position', 'inset', 'top', 'right', 'bottom', 'left', 'width', 'max-width', 'height', 'z-index', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' );

    /** @param array<string, string> $padding */
    private function __construct(
        public readonly DOMElement $element,
        private readonly string $top,
        private readonly string $left,
        private readonly string $right,
        private readonly string $bottom,
        private readonly array $padding,
        private readonly int $level,
        private readonly bool $fixedHeader
    ) {
    }

    /** @param callable(DOMElement): list<string> $stateClasses Classes script adds to an open panel, when the source names them; the author's own open rule tells otherwise. */
    public static function resolve(StyleResolver $styles, DOMElement $toggle, DOMElement $navigation, callable $stateClasses): ?self
    {
        for ( $panel = self::innermost($navigation, $toggle); $panel instanceof DOMElement; $panel = $panel->parentNode ) {
            if ( 'body' === strtolower($panel->tagName) || SourceDom::elementContains($panel, $toggle) ) {
                return null;
            }
            $box = self::box($styles, $panel, $stateClasses($panel) ?: $styles->authorViewport->openingClasses($panel));
            if ( 'fixed' === strtolower($box['position'] ?? '') ) {
                break;
            }
        }
        // Script-measured padding already follows the live header.
        if ( ! $panel instanceof DOMElement || $panel->hasAttribute(CaptureEvidence::fluidIgnorePaddingAttribute()) ) {
            return null;
        }
        $top = CssLength::toPx($box['top'] ?? '');
        if ( null === $top || 0.0 >= $top || ! self::spansViewport($box) ) {
            return null;
        }
        // A closed panel is often zero wide and pinned to one edge only.
        $spansByEdges = 'auto' === strtolower($box['width'] ?? 'auto');
        $bottom = $box['bottom'] ?? 'auto';
        if ( 'auto' === strtolower($bottom) && in_array(strtolower($box['height'] ?? ''), array( '100%', '100vh', '100dvh', '100svh', '100lvh' ), true) ) {
            $bottom = '0';
        }
        $level = $box['z-index'] ?? '';

        return new self(
            $panel,
            $box['top'],
            $spansByEdges ? $box['left'] : '0',
            $spansByEdges ? $box['right'] : '0',
            // The part below the viewport's edge could not be scrolled to.
            'auto' === strtolower($bottom) ? 'auto' : ( 0.0 < (float) CssLength::toPx($bottom) ? $bottom : '0' ),
            array_intersect_key($box, array_flip(array( 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' ))),
            1 === preg_match('/^[1-9]\d{0,8}$/D', $level) ? (int) $level : self::CORE_OVERLAY_LEVEL,
            self::hasFixedHeader($styles, $toggle)
        );
    }

    /** The innermost box that can be a menu's panel: the list inside its landmark, alone or beside the button, or the landmark. */
    public static function innermost(DOMElement $navigation, DOMElement $toggle): DOMElement
    {
        $boxes = array();
        foreach ( $navigation->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! SourceDom::elementContains($child, $toggle) ) {
                $boxes[] = $child;
            }
        }

        return 1 === count($boxes) && in_array(strtolower($boxes[0]->tagName), array( 'ul', 'ol' ), true) ? $boxes[0] : $navigation;
    }

    /** The open panel, on Core's overlay content box. */
    public function css(string $content, string $paint): string
    {
        $padding = '';
        foreach ( $this->padding as $property => $value ) {
            $padding .= $property . ':' . $value . '!important;';
        }
        $top = '--blocks-engine-navigation-panel-top';
        $adminTop = 'body.admin-bar ' . $content . '{' . $top . ':calc(' . $this->top . ' + var(--wp-admin--admin-bar--height,32px))}';
        // Core's admin bar scrolls away here, so it no longer moves a fixed header.
        if ( $this->fixedHeader ) {
            $adminTop .= '@media screen and (max-width:600px){body.admin-bar ' . $content . '{' . $top . ':' . $this->top . '}}';
        }

        return $content . '{' . $top . ':' . $this->top . ';position:fixed!important;top:var(' . $top . ')!important;right:' . $this->right . '!important;bottom:' . $this->bottom . '!important;left:' . $this->left . '!important;'
            . 'box-sizing:border-box!important;width:auto!important;height:auto!important;min-height:0!important;max-height:calc(100dvh - var(' . $top . '))!important;margin:0!important;padding:0!important;' . $padding
            . 'overflow-x:hidden!important;overflow-y:auto!important;background:' . $paint . '!important;z-index:' . $this->level . '!important}'
            . $adminTop
            . $content . '>.wp-block-navigation__container{align-self:stretch!important;flex:0 0 auto!important;flex-wrap:nowrap!important}';
    }

    /** The level that keeps the close button above the panel. */
    public function closeLevel(): int
    {
        return $this->level + 1;
    }

    /**
     * An element's declarations at the collapsed viewport, in the given state,
     * with `inset` written out as its sides. The state's classes sit on the
     * element, or on `$stateElement` around it.
     *
     * @param list<string> $stateClasses
     * @param list<string> $properties
     * @return array<string, string>
     */
    public static function box(StyleResolver $styles, DOMElement $element, array $stateClasses, array $properties = self::PROPERTIES, ?DOMElement $stateElement = null): array
    {
        $box = array();
        foreach ( $styles->authorViewport->atViewport($element, $properties, StyleResolver::MOBILE_REFERENCE_WIDTH, stateClasses: $stateClasses, stateElement: $stateElement) as $property => $value ) {
            $value = trim($styles->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $element, StyleResolver::MOBILE_REFERENCE_WIDTH));
            if ( '' === $value || preg_match('/[{}<>;]|var\(|url\(/i', $value) ) {
                continue;
            }
            if ( 'inset' === $property ) {
                $sides = CssValueSplitter::splitTopLevelWhitespace($value);
                $box['top'] = $sides[0];
                $box['right'] = $sides[1] ?? $sides[0];
                $box['bottom'] = $sides[2] ?? $sides[0];
                $box['left'] = $sides[3] ?? $box['right'];
                continue;
            }
            $box[$property] = $value;
        }

        return $box;
    }

    /** @param array<string, string> $box */
    private static function spansViewport(array $box): bool
    {
        if ( ! in_array(strtolower($box['max-width'] ?? 'none'), array( 'none', '100%', '100vw' ), true) ) {
            return false;
        }
        $width = strtolower($box['width'] ?? 'auto');
        if ( 'auto' === $width ) {
            $left = CssLength::toPx($box['left'] ?? '');
            $right = CssLength::toPx($box['right'] ?? '');

            return null !== $left && null !== $right && 0.0 <= $left && 0.0 <= $right;
        }

        return in_array($width, array( '100%', '100vw' ), true) || 0.0 === CssLength::toPx($width);
    }

    /** Whether the button sits in a bar the source fixes to the viewport. */
    private static function hasFixedHeader(StyleResolver $styles, DOMElement $toggle): bool
    {
        for ( $node = $toggle->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $values = $styles->authorViewport->collapsed($node, array( 'position' ));
            if ( 'fixed' === strtolower(CssValueInspector::withoutImportant($values['position'] ?? '')) ) {
                return true;
            }
        }

        return false;
    }
}
