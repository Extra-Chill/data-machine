<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleSuppressor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Keeps a dropped menu toggle's place among its flex siblings.
 *
 * Core's open button renders inside the navigation, so in a collapsed header
 * laid out as `toggle | brand | panel` it would take the panel's place, after
 * the brand. The blocks keep the panel's place in the document, which is where
 * the menu belongs above the boundary; below it, `order` puts the box that
 * takes part in the row back into the toggle's place.
 */
final class NavigationToggleRowOrder
{
    private const GROUP = '.wp-block-group';
    private const MAX_WRAPPERS = 4;
    private const UNRENDERED_TAGS = array('script', 'style', 'template', 'noscript', 'link', 'meta');

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly NavigationToggleSuppressor $navigationToggleSuppressor
    ) {
    }

    /**
     * How to order the row, or null when the open button already lands in the
     * toggle's place or that place cannot be expressed.
     *
     * `shared` lists, inner to outer, whether each wrapper between the
     * navigation and the row holds other elements, and `closed` whether it is
     * the closed panel. `shift` names the side of the row that moves along with
     * the button, and how many siblings separate the two source places, when
     * siblings stand on both sides of the toggle. `follows` is whether focus
     * follows the visual order, as it does in a source row without `order`.
     *
     * @return array{shared: list<bool>, closed: list<bool>, order: int, shift: array{side: 'before'|'after', between: int}|null, follows: bool}|null
     */
    public function resolve(DOMElement $toggle, DOMElement $navigation): ?array
    {
        $row = $toggle->parentNode;
        while ( $row instanceof DOMElement && ! SourceDom::elementContains($row, $navigation) ) {
            $row = $row->parentNode;
        }
        if ( ! $row instanceof DOMElement || $row->isSameNode($navigation)
            || ! in_array($this->value($row, 'display'), array('flex', 'inline-flex'), true) ) {
            return null;
        }

        // The toggle's wrapper stands for it only while it shows nothing else.
        $toggleItem = $toggle;
        while ( $this->isInFlow($toggleItem) && ! $row->isSameNode($toggleItem->parentNode) ) {
            $wrapper = $toggleItem->parentNode;
            if ( ! $wrapper instanceof DOMElement || $this->hasOtherInFlowContent($wrapper, $toggleItem) ) {
                return null;
            }
            $toggleItem = $wrapper;
        }
        if ( ! $this->isInFlow($toggleItem) ) {
            return null;
        }

        $shared = array();
        $closed = array();
        $panelOrders = array($this->authoredOrder($toggleItem) ?? $this->authoredOrder($navigation) ?? 0);
        $showsOther = false;
        $panelItem = $navigation;
        while ( ! $row->isSameNode($panelItem->parentNode) ) {
            $wrapper = $panelItem->parentNode;
            if ( ! $wrapper instanceof DOMElement || self::MAX_WRAPPERS === count($shared) ) {
                return null;
            }
            $shared[] = $this->hasOtherElement($wrapper, $panelItem);
            $outOfFlow = in_array($this->value($wrapper, 'position'), array('absolute', 'fixed'), true);
            $showsOther = $showsOther || $this->hasOtherInFlowContent($wrapper, $panelItem);
            if ( $this->isClosed($wrapper, $outOfFlow) ) {
                // Content beside the menu is hidden along with a closed panel.
                $showsOther = false;
                $closed[] = true;
            } else {
                $closed[] = $outOfFlow;
                if ( ! $outOfFlow ) {
                    $panelOrders[] = $this->authoredOrder($wrapper) ?? 0;
                }
            }
            $panelItem = $wrapper;
        }
        // Ordering a wrapper that shows more than the menu would move that too.
        if ( $showsOther ) {
            return null;
        }

        $place = $this->place($row, $toggleItem, $panelItem, $panelOrders);

        return null === $place ? null : array('shared' => $shared, 'closed' => $closed) + $place;
    }

    /**
     * @param array{shared: list<bool>, closed: list<bool>, order: int, shift: array{side: 'before'|'after', between: int}|null, follows: bool} $placement
     */
    public static function css(string $host, array $placement): string
    {
        // A wrapper may survive as a group or be absorbed into the navigation,
        // and a surviving one may be `display:contents`. Order every box from
        // the host up to the row's child: only the one that takes part in the
        // row responds. The row itself never matches, because its child on
        // this path has siblings and is therefore not an only child.
        $wrappers = array();
        $chains = array(array($host));
        foreach ( $placement['shared'] as $level => $shared ) {
            $next = $shared ? array() : $chains;
            foreach ( $chains as $chain ) {
                $chain[0] .= $shared ? '' : ':only-child';
                $wrappers[$level][] = self::GROUP . ':has(> ' . implode(' > ', $chain) . ')';
                $next[] = array(self::GROUP, ...$chain);
            }
            $chains = $next;
        }
        $boxes = array_values(array_unique(array_merge(array($host), ...$wrappers)));
        $paths = array_values(array_unique(array_map(static fn (array $chain): string => implode(' > ', $chain), $chains)));

        $css = implode(',', $boxes) . '{order:' . $placement['order'] . '!important}';
        // The closed panel is out of the row, or hides what it holds, and the
        // open button with it. Core's overlay replaces the panel, so its box
        // goes and what stood beside the menu in it stays hidden.
        $outermost = array_search(true, array_reverse($placement['closed'], true), true);
        foreach ( false === $outermost ? array() : array_slice($wrappers, 0, $outermost + 1) as $level => $selectors ) {
            $selectors = array_values(array_unique($selectors));
            if ( $placement['closed'][$level] ) {
                $css .= implode(',', $selectors) . '{display:contents!important}';
            }
            if ( $placement['shared'][$level] ) {
                $css .= implode(',', array_map(static fn (string $selector): string => $selector . '>:not(' . $host . '):not(:has(' . $host . '))', $selectors)) . '{display:none!important}';
            }
        }

        $shift = $placement['shift'];
        if ( null !== $shift ) {
            $gap = str_repeat('* + ', $shift['between']);
            $moved = 'before' === $shift['side']
                ? array_map(static fn (string $path): string => ':has(~ ' . $gap . $path . ')', $paths)
                : array_map(static fn (string $box): string => $box . str_repeat(' + *', $shift['between']) . ' ~ *', $boxes);
            // Buttons and lone links sit in `display:contents` carriers, which
            // leave the row to the control inside.
            $carried = array_map(static fn (string $sibling): string => $sibling . ':where(.' . SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTONS_CLASS . ',p) *', $moved);
            $css .= implode(',', array_merge($moved, $carried)) . '{order:' . $placement['order'] . '!important}';
        }
        if ( $placement['follows'] ) {
            // Keyboard and reading order follow the restored order where supported.
            $css .= implode(',', array_map(static fn (string $path): string => self::GROUP . ':has(> ' . $path . ')', $paths)) . '{reading-flow:flex-visual}';
        }

        return $css;
    }

    /**
     * @param list<int> $panelOrders Orders the navigation's box may have already.
     * @return array{order: int, shift: array{side: 'before'|'after', between: int}|null, follows: bool}|null
     */
    private function place(DOMElement $row, DOMElement $toggleItem, DOMElement $panelItem, array $panelOrders): ?array
    {
        $orders = array();
        $toggleAt = $panelAt = -1;
        $position = 0;
        $skipped = array();
        foreach ( $row->childNodes as $child ) {
            if ( $child->isSameNode($toggleItem) ) {
                $toggleAt = $position;
                $orders[$position] = $this->authoredOrder($toggleItem) ?? 0;
            } elseif ( $child->isSameNode($panelItem) ) {
                $panelAt = $position;
            } elseif ( $this->isInFlow($child) ) {
                $orders[$position] = $child instanceof DOMElement ? $this->authoredOrder($child) ?? 0 : 0;
            } elseif ( $this->isRenderableElement($child) ) {
                $skipped[] = $position;
            } else {
                continue;
            }
            ++$position;
        }
        $wanted = self::sequence($orders);
        $lands = static function (int $panelOrder, array $siblings) use ($toggleAt, $panelAt, $wanted): bool {
            unset($siblings[$toggleAt]);
            $siblings[$panelAt] = $panelOrder;
            return $wanted === array_map(static fn (int $at): int => $at === $panelAt ? $toggleAt : $at, self::sequence($siblings));
        };
        if ( array() === array_filter($panelOrders, static fn (int $order): bool => ! $lands($order, $orders)) ) {
            return null;
        }

        $follows = 1 === count(array_unique($orders));
        $order = $orders[$toggleAt];
        foreach ( array($order, $order - 1, $order + 1) as $candidate ) {
            if ( $lands($candidate, $orders) ) {
                return array('order' => $candidate, 'shift' => null, 'follows' => $follows);
            }
        }

        // Siblings with the toggle's own order stand on both sides of it, so
        // the ones beyond it, seen from the panel, move out with the button.
        $before = $toggleAt < $panelAt;
        $candidate = $order + ( $before ? -1 : 1 );
        $shifted = $orders;
        foreach ( array_keys($orders) as $at ) {
            if ( $before ? $at < $toggleAt : $at > $toggleAt ) {
                $shifted[$at] = $candidate;
            }
        }
        // The selector counts the siblings in between, so each has to be a
        // rendered one that certainly keeps a block of its own.
        foreach ( $skipped as $at ) {
            if ( $at > min($toggleAt, $panelAt) && $at < max($toggleAt, $panelAt) ) {
                return null;
            }
        }

        return $lands($candidate, $shifted)
            ? array('order' => $candidate, 'shift' => array('side' => $before ? 'before' : 'after', 'between' => abs($toggleAt - $panelAt) - 1), 'follows' => $follows)
            : null;
    }

    /**
     * Item positions in the order a flex container lays them out.
     *
     * @param array<int, int> $orders Authored order by document position.
     * @return list<int>
     */
    private static function sequence(array $orders): array
    {
        $positions = array_keys($orders);
        usort($positions, static fn (int $a, int $b): int => array($orders[$a], $a) <=> array($orders[$b], $b));

        return $positions;
    }

    private function hasOtherElement(DOMElement $wrapper, DOMElement $child): bool
    {
        foreach ( $wrapper->childNodes as $node ) {
            if ( ! $node->isSameNode($child) && $this->isRenderableElement($node) ) {
                return true;
            }
        }
        return false;
    }

    private function hasOtherInFlowContent(DOMElement $wrapper, DOMElement $child): bool
    {
        foreach ( $wrapper->childNodes as $node ) {
            if ( ! $node->isSameNode($child) && $this->isInFlow($node) ) {
                return true;
            }
        }
        return false;
    }

    private function isRenderableElement(DOMNode $node): bool
    {
        return $node instanceof DOMElement && ! in_array(strtolower($node->tagName), self::UNRENDERED_TAGS, true);
    }

    /** Whether the node takes up a place in its parent's layout at the collapsed viewport. */
    private function isInFlow(DOMNode $node): bool
    {
        if ( $node instanceof DOMText ) {
            return '' !== trim($node->data);
        }
        if ( ! $node instanceof DOMElement || ! $this->isRenderableElement($node) ) {
            return false;
        }
        $display = $this->value($node, 'display');

        return 'none' !== $display && ! ( '' === $display && $node->hasAttribute('hidden') )
            && ! in_array($this->value($node, 'position'), array('absolute', 'fixed'), true);
    }

    /** Whether the wrapper hides what it holds, in place or by standing outside the viewport. */
    private function isClosed(DOMElement $wrapper, bool $outOfFlow): bool
    {
        if ( $this->navigationToggleSuppressor->hiddenAtCollapsedViewport($wrapper) ) {
            return true;
        }
        if ( ! $outOfFlow ) {
            return false;
        }
        foreach ( array('max-height', 'height') as $property ) {
            if ( in_array($this->value($wrapper, $property), array('0', '0px'), true) ) {
                return true;
            }
        }
        foreach ( array('transform', 'translate', 'left', 'right', 'top', 'bottom') as $property ) {
            if ( 1 === preg_match('/(?:^|[\s(,])(?:-\d|100(?:%|vw|vh|dvh))/', $this->value($wrapper, $property)) ) {
                return true;
            }
        }
        return false;
    }

    private function authoredOrder(DOMElement $element): ?int
    {
        $order = $this->value($element, 'order');

        return 1 === preg_match('/^[+-]?\d+$/', $order) ? (int) $order : null;
    }

    private function value(DOMElement $element, string $property): string
    {
        $value = $this->styleResolver->authorViewport->collapsed($element, array($property))[$property] ?? '';

        return CssValueInspector::comparable($this->styleResolver->customProperties->resolveAtViewport($value, $element, StyleResolver::MOBILE_REFERENCE_WIDTH));
    }
}
