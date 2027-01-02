<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * The phone panel a menu button drops down from its header: a box around the
 * menu, not around the button, that the source places absolutely below the
 * header or opens in the header's own flow. It is as tall as its links and
 * leaves the header and the page in view.
 */
final class DropdownNavigationPanel
{
    private const OFFSETS = array( 'top', 'right', 'bottom', 'left' );

    /** What a header changes to become a sheet. */
    private const PLACE = array( 'position', 'inset', 'top', 'right', 'bottom', 'left', 'width', 'height', 'min-height', 'max-height' );

    private const BOX = array(
        'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height', 'box-sizing',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-width', 'border-style', 'border-color',
        'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius',
        'box-shadow', 'clip-path', 'transform', 'translate', 'overflow', 'overflow-x', 'overflow-y',
    );

    private const FLOW = array( 'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'order', 'align-self', 'grid-column', 'grid-row', 'grid-area' );

    /**
     * @param array<string, string> $box
     * @param array{0: DOMElement, 1: list<string>}|null $state
     */
    private function __construct(
        public readonly DOMElement $element,
        /** Whether the panel takes part in its header's layout, instead of lying over the page. */
        public readonly bool $inFlow,
        /** The element script opens the panel with, the panel itself or a box around it, and the classes it gains, when known. */
        public readonly ?array $state,
        private readonly array $box,
        private readonly int $level
    ) {
    }

    /** @param callable(DOMElement): list<string> $stateClasses Classes script adds to an open panel, when the source names them. */
    public static function resolve(StyleResolver $styles, DOMElement $toggle, DOMElement $navigation, callable $stateClasses): ?self
    {
        for ( $panel = OffsetNavigationPanel::innermost($navigation, $toggle); $panel instanceof DOMElement; $panel = $panel->parentNode ) {
            if ( 'body' === strtolower($panel->tagName) || SourceDom::elementContains($panel, $toggle) ) {
                return null;
            }
            $classes = $stateClasses($panel) ?: $styles->authorViewport->openingClasses($panel);
            $state = array() === $classes ? $styles->authorViewport->openingState($panel) : array( $panel, $classes );
            // Opening can turn the header itself into a sheet over the page.
            if ( null !== $state && ! $state[0]->isSameNode($panel) && OffsetNavigationPanel::box($styles, $state[0], $state[1], self::PLACE) !== OffsetNavigationPanel::box($styles, $state[0], array(), self::PLACE) ) {
                return null;
            }
            $box = OffsetNavigationPanel::box($styles, $panel, $state[1] ?? array(), array_merge(array( 'display', 'position', 'inset', 'z-index' ), self::OFFSETS, self::BOX, self::FLOW), $state[0] ?? null);
            $position = strtolower($box['position'] ?? 'static');
            // In the header's flow the menu has to be the button's sibling:
            // the block stands in for both, so both keep their own place.
            $inFlow = in_array($position, array( 'static', 'relative' ), true) && $panel->isSameNode($navigation)
                && true === $panel->parentNode?->isSameNode($toggle->parentNode) && null !== $state;
            if ( $inFlow || ! in_array($position, array( 'static', 'relative' ), true) ) {
                break;
            }
        }
        // Script-measured padding already follows the live header.
        if ( ! $panel instanceof DOMElement || $panel->hasAttribute(CaptureEvidence::fluidIgnorePaddingAttribute()) || ( ! $inFlow && ( 'absolute' !== $position || ! self::dropsDown($box) ) ) ) {
            return null;
        }
        if ( null === $state && ! self::keepsBoxWhenOpen($box) ) {
            return null;
        }
        // Core stacks links the source may set in a row, so a limited height
        // must not cut them off unless the panel scrolls.
        $overflow = strtolower(( $box['overflow'] ?? '' ) . ' ' . ( $box['overflow-y'] ?? '' ));
        if ( ! str_contains($overflow, 'auto') && ! str_contains($overflow, 'scroll') ) {
            // Core shows every submenu in an open menu. Under a header that
            // stays on screen the page can't scroll to what doesn't fit.
            if ( self::hasSubmenu($styles, $navigation, $panel) && self::staysOnScreen($styles, $panel) ) {
                return null;
            }
            if ( isset($box['height']) && 'auto' !== strtolower($box['height']) ) {
                $box['min-height'] = $box['height'];
            }
            unset($box['height'], $box['max-height']);
        }
        $level = $box['z-index'] ?? '';

        return new self(
            $panel,
            $inFlow,
            $state,
            array_diff_key($box, array( 'display' => true, 'position' => true, 'z-index' => true ), array_flip($inFlow && 'relative' !== $position ? self::OFFSETS : array()), $inFlow ? array() : array_flip(self::FLOW)),
            1 === preg_match('/^[1-9]\d{0,8}$/D', $level) ? (int) $level : OffsetNavigationPanel::CORE_OVERLAY_LEVEL
        );
    }

    /** The open panel, on Core's overlay content box. */
    public function css(string $content, string $paint): string
    {
        $box = $this->box + array( 'box-sizing' => 'content-box' );
        if ( ! $this->inFlow ) {
            $box += array( 'top' => 'auto', 'right' => 'auto', 'bottom' => 'auto', 'left' => 'auto' );
        }
        $declarations = '';
        foreach ( $box as $property => $value ) {
            $declarations .= $property . ':' . $value . '!important;';
        }

        return $content . '{position:' . ( $this->inFlow ? 'relative' : 'absolute' ) . '!important;width:auto!important;height:auto!important;min-height:0!important;max-height:none!important;margin:0!important;padding:0!important;'
            . $declarations . 'background:' . $paint . '!important;z-index:' . $this->level . '!important}'
            . $content . '>.wp-block-navigation__container{margin:0!important;align-self:stretch!important;flex:0 0 auto!important;flex-wrap:nowrap!important}';
    }

    /** The level that keeps the close button above the panel. */
    public function closeLevel(): int
    {
        return $this->level + 1;
    }

    /** Whether some links sit in a list inside another item, or in a box that is closed on phones though the panel opens. */
    private static function hasSubmenu(StyleResolver $styles, DOMElement $navigation, DOMElement $panel): bool
    {
        foreach ( $navigation->getElementsByTagName('a') as $link ) {
            $items = 0;
            for ( $box = $link->parentNode; $box instanceof DOMElement && ! $box->isSameNode($navigation) && ! $box->isSameNode($panel); $box = $box->parentNode ) {
                $items += 'li' === strtolower($box->tagName) ? 1 : 0;
                if ( 1 < $items || ( 'li' !== strtolower($box->tagName) && 'none' === self::phoneValue($styles, $box, 'display') ) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether the panel hangs from a box that doesn't scroll away with the page. */
    private static function staysOnScreen(StyleResolver $styles, DOMElement $panel): bool
    {
        for ( $box = $panel->parentNode; $box instanceof DOMElement; $box = $box->parentNode ) {
            if ( in_array(self::phoneValue($styles, $box, 'position'), array( 'fixed', 'sticky', '-webkit-sticky' ), true) ) {
                return true;
            }
        }

        return false;
    }

    private static function phoneValue(StyleResolver $styles, DOMElement $element, string $property): string
    {
        return strtolower(trim(CssValueInspector::withoutImportant((string) ( $styles->authorViewport->collapsed($element, array( $property ))[$property] ?? '' ))));
    }

    /**
     * Whether a panel whose open state is unknown can be taken to open in its
     * closed box: only `display:none` hides it, and nothing else in the box
     * could be there to hide it too.
     *
     * @param array<string, string> $box
     */
    private static function keepsBoxWhenOpen(array $box): bool
    {
        $centred = '50%' === ( $box['left'] ?? '' ) && in_array(preg_replace('/\s+/', '', strtolower($box['transform'] ?? '')), array( 'translatex(-50%)', 'translate(-50%)', 'translate(-50%,0)' ), true);
        foreach ( array( 'transform', 'translate', 'clip-path' ) as $property ) {
            if ( 'none' !== strtolower($box[$property] ?? 'none') && ! ( 'transform' === $property && $centred ) ) {
                return false;
            }
        }

        $sizes = array_intersect_key($box, array_flip(array( 'width', 'max-width', 'height', 'max-height' )));

        return 'none' === strtolower($box['display'] ?? '') && array() === array_filter($sizes, CssValueInspector::isZeroLength(...));
    }

    /**
     * Whether an absolute box starts below the top of its header, inside the
     * screen. One that starts at the top is a sheet or a drawer over it.
     *
     * @param array<string, string> $box
     */
    private static function dropsDown(array $box): bool
    {
        $top = $box['top'] ?? 'auto';
        if ( ! ( 0.0 < (float) CssLength::toPx($top) || 1 === preg_match('/^(?:0*[1-9]\d*(?:\.\d+)?%$|calc\()/iD', $top) ) ) {
            return false;
        }
        $sides = array_filter(array( $box['left'] ?? 'auto', $box['right'] ?? 'auto' ), static fn (string $side): bool => 'auto' !== strtolower($side));
        if ( array() !== array_filter($sides, static fn (string $side): bool => 1 === preg_match('/^\d{3,}(?:\.\d+)?(?:%|vw)$/iD', $side)) ) {
            return false; // Past the far edge.
        }
        $moved = array_filter($sides, static fn (string $side): bool => str_starts_with($side, '-'));

        // Pinned to one edge from outside it, the box waits off screen. Pinned
        // to both, it only reaches past its container's padding.
        return array() !== $sides && ( array() === $moved || ( 2 === count($moved) && 'auto' === strtolower($box['width'] ?? 'auto') ) );
    }
}
