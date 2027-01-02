<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/**
 * Keeps a closed off-canvas drawer out of the editor canvas.
 *
 * A drawer is a `position:fixed` panel its author parks beside the viewport
 * (`left:100%`, `right:0;transform:translateX(100%)`) until a control slides
 * it in. The editor canvas puts fixed boxes back in flow, so a parked drawer
 * would take space in the header and cover the blocks next to it, although a
 * visitor never sees it at rest. Its blocks stay in List View, and the drawer
 * shows while it or a block inside it is selected, as a closed dialog does.
 */
final class OffCanvasDrawers
{
    private const PLACEMENT = array( 'position', 'display', 'inset', 'left', 'right', 'width', 'transform', 'translate' );

    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly AuthorViewportDeclarations $viewports
    ) {
    }

    /** @return list<string> */
    public function editorRestRules(): array
    {
        $authorStyles = $this->session->authorStyleAnalysis();
        if ( 1 !== preg_match('/position\s*:\s*fixed/i', $authorStyles->combinedCss()) ) {
            return array();
        }
        $elements = array();
        $drawers = array();
        foreach ( $authorStyles->sourceBody()->getElementsByTagName('*') as $element ) {
            $elements[] = $element;
            if ( $this->isParkedAtEveryWidth($element) ) {
                $drawers[] = $element;
            }
        }
        $rules = array();
        foreach ( $drawers as $drawer ) {
            $selector = $this->selector($drawer, $elements, $drawers);
            if ( '' !== $selector ) {
                $rules[$selector] = ':root .editor-styles-wrapper ' . $selector . ':not(.is-selected,:has(.is-selected)){display:none!important}';
            }
        }
        ksort($rules, SORT_STRING);

        return array_values($rules);
    }

    /**
     * Parked wherever it has a box, and it has one somewhere. A drawer that
     * returns to the page at some width (a sidebar on desktop) is content the
     * visitor sees there, so it stays in the canvas.
     */
    private function isParkedAtEveryWidth(DOMElement $element): bool
    {
        $reference = array( StyleResolver::MOBILE_REFERENCE_WIDTH, StyleResolver::DESKTOP_REFERENCE_WIDTH );
        $fixed = false;
        foreach ( $reference as $width ) {
            $fixed = $fixed || 'fixed' === $this->value($this->viewports->atViewport($element, array( 'position' ), $width), 'position');
        }
        if ( ! $fixed ) {
            return false;
        }
        $widths = $reference;
        foreach ( $this->viewports->widthBreakpoints() as $breakpoint ) {
            array_push($widths, $breakpoint, $breakpoint + 1);
        }
        $parked = false;
        foreach ( array_unique($widths) as $width ) {
            $placement = $this->viewports->atViewport($element, self::PLACEMENT, (float) $width);
            if ( 'none' === $this->value($placement, 'display') ) {
                continue;
            }
            if ( ! $this->isParked($placement) ) {
                return false;
            }
            $parked = true;
        }

        return $parked;
    }

    /** @param array<string, string> $placement */
    private function isParked(array $placement): bool
    {
        if ( 'fixed' !== $this->value($placement, 'position') ) {
            return false;
        }
        $inset = CssValueSplitter::splitTopLevelWhitespace($this->value($placement, 'inset'));
        $right = $this->value($placement, 'right');
        $right = '' === $right ? ( $inset[1] ?? $inset[0] ?? 'auto' ) : $right;
        $left = $this->value($placement, 'left');
        $left = '' === $left ? ( $inset[3] ?? $inset[1] ?? $inset[0] ?? 'auto' ) : $left;
        $width = $this->value($placement, 'width');
        // `left` wins over `right` when both are set on a box with a width.
        $edge = 'auto' === $left ? $right : $left;
        $shift = $this->horizontalShift($placement);
        if ( 0.0 === $shift && ( $this->isFullOffset($edge) || $this->isOwnWidthOutside($edge, $width) ) ) {
            return true;
        }

        // Shifted by its own width past the edge it is anchored to.
        $full = in_array($width, array( '100%', '100vw' ), true) || ( $this->isZero($left) && $this->isZero($right) );

        return null !== $shift && (
            ( $shift <= -100.0 && $this->isZero($left) )
            || ( $shift >= 100.0 && ( ( 'auto' === $left && $this->isZero($right) ) || ( $full && $this->isZero($left) ) ) )
        );
    }

    /** `100%`/`100vw` or more puts the box past the far edge. */
    private function isFullOffset(string $offset): bool
    {
        return 1 === preg_match('/^(\d+(?:\.\d+)?)(?:%|vw)$/D', $offset, $match) && (float) $match[1] >= 100.0;
    }

    /** A negative offset of at least the box's own width, in the same unit. */
    private function isOwnWidthOutside(string $offset, string $width): bool
    {
        return 1 === preg_match('/^-(\d+(?:\.\d+)?)(px|r?em|%|vw)$/D', $offset, $out)
            && 1 === preg_match('/^(\d+(?:\.\d+)?)(px|r?em|%|vw)$/D', $width, $own)
            && $out[2] === $own[2] && (float) $out[1] >= (float) $own[1];
    }

    private function isZero(string $offset): bool
    {
        return CssValueInspector::isZeroLength($offset);
    }

    /**
     * The horizontal shift in percent of the box's own width: 0 without one,
     * null when it is not a plain percentage.
     *
     * @param array<string, string> $placement
     */
    private function horizontalShift(array $placement): ?float
    {
        $transform = $this->value($placement, 'transform');
        $translate = $this->value($placement, 'translate');
        $transform = 'none' === $transform ? '' : $transform;
        $translate = 'none' === $translate ? '' : $translate;
        if ( '' === $transform && '' === $translate ) {
            return 0.0;
        }
        $shift = '' === $translate ? $transform : ( '' === $transform ? 'translate(' . strtok($translate, ' ') . ')' : '' );

        return 1 === preg_match('/^translate(?:x|3d)?\(\s*(-?\d+(?:\.\d+)?)%\s*(?:,[^()]*)?\)$/D', $shift, $match) ? (float) $match[1] : null;
    }

    /** @param array<string, string> $declarations */
    private function value(array $declarations, string $property): string
    {
        return CssValueInspector::comparable(CssValueInspector::withoutImportant((string) ($declarations[$property] ?? '')));
    }

    /**
     * The drawer's own class compound where only drawers match it, else its
     * editor anchor; neither leaves the drawer as it is.
     *
     * @param list<DOMElement> $elements
     * @param list<DOMElement> $drawers
     */
    private function selector(DOMElement $drawer, array $elements, array $drawers): string
    {
        $classes = SourceDom::boundedClassTokens(SourceDom::attr($drawer, 'class'));
        $selector = array() === $classes ? '' : CssIdent::compoundClassSelector($classes);
        if ( '' !== $selector && ( new CoreSelectorScoping() )->selectorIsScoped($selector) ) {
            $shared = false;
            foreach ( $elements as $element ) {
                if ( ! in_array($element, $drawers, true) && array() === array_diff($classes, SourceDom::tokens(SourceDom::attr($element, 'class'))) ) {
                    $shared = true;
                    break;
                }
            }
            if ( ! $shared ) {
                return $selector;
            }
        }
        $id = SourceDom::safeAnchor(SourceDom::attr($drawer, 'id'));

        return '' === $id ? '' : '.' . CssIdent::escape(EngineMarker::editorAnchorClass($id));
    }
}
