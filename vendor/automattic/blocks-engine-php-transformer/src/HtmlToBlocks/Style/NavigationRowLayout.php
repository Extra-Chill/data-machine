<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use DOMElement;

/**
 * How the source lays out a menu's rows at the collapsed viewport. Core shrinks
 * every row of the open overlay to its text, so a row that fills its list in
 * the source has to be told apart from one the source sizes to its content.
 *
 * Layouts are the resting ones: an item reads the same on the routes where it
 * is current.
 */
final class NavigationRowLayout
{
    private const PARENT_PROPERTIES = array( 'display', 'flex-direction', 'flex-flow', 'align-items', 'justify-items', 'place-items', 'grid-template-columns' );

    private const STRETCHES = array( '', 'auto', 'normal', 'stretch' );

    /** @var \WeakMap<DOMElement, bool> */
    private \WeakMap $fullRows;

    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver
    ) {
        $this->fullRows = new \WeakMap();
    }

    /** Whether at least one item of a list fills it. */
    public function hasFullRows(DOMElement $list): bool
    {
        if ( ! isset($this->fullRows[$list]) ) {
            $this->fullRows[$list] = false;
            foreach ( $list->childNodes as $item ) {
                if ( $item instanceof DOMElement && 'li' === strtolower($item->tagName) && $this->fillsParent($item) ) {
                    $this->fullRows[$list] = true;
                    break;
                }
            }
        }

        return $this->fullRows[$list];
    }

    /**
     * Whether a link standing directly in an open panel fills one of its rows.
     *
     * @param array{0: DOMElement, 1: list<string>}|null $state The element that opens the panel, and the classes it gains.
     */
    public function hasFullLinks(DOMElement $panel, ?array $state): bool
    {
        $box = $this->values($panel, self::PARENT_PROPERTIES, $state[1] ?? array(), $state[0] ?? null);
        if ( 1 !== preg_match('/(?:flex|grid)$/D', $box['display'] ?? '') ) {
            return false;
        }
        foreach ( $panel->childNodes as $link ) {
            if ( $link instanceof DOMElement && 'a' === strtolower($link->tagName) && $this->fillsBox($link, $box) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether an item is sized to its content in a menu that has full rows. */
    public function isContentRow(DOMElement $item): bool
    {
        if ( 'li' !== strtolower($item->tagName) || $this->fillsParent($item) ) {
            return false;
        }
        for ( $node = $item->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( self::isList($node) && $this->hasFullRows($node) ) {
                return true;
            }
        }

        return false;
    }

    /** The list a navigation's items come from. */
    public function list(DOMElement $navigation): ?DOMElement
    {
        if ( self::isList($navigation) ) {
            return $navigation;
        }
        foreach ( $navigation->getElementsByTagName('*') as $element ) {
            if ( self::isList($element) ) {
                return $element;
            }
        }

        return null;
    }

    /**
     * Whether the list, and every box between it and its panel, fills its
     * parent. The panel is the out-of-flow box around the menu, or the
     * navigation itself.
     */
    public function listFillsPanel(DOMElement $list, DOMElement $navigation): bool
    {
        $panel = $navigation;
        for ( $node = $list; $node instanceof DOMElement && ! in_array(strtolower($node->tagName), array( 'header', 'body' ), true); $node = $node->parentNode ) {
            if ( in_array($this->values($node, array( 'position' ))['position'] ?? '', array( 'absolute', 'fixed' ), true) ) {
                $panel = $node;
                break;
            }
        }
        for ( $node = $list; $node instanceof DOMElement && ! $node->isSameNode($panel); $node = $node->parentNode ) {
            if ( ! $this->fillsParent($node) ) {
                return false;
            }
        }

        return true;
    }

    private function fillsParent(DOMElement $element): bool
    {
        $parent = $element->parentNode;

        return $parent instanceof DOMElement && $this->fillsBox($element, $this->values($parent, self::PARENT_PROPERTIES));
    }

    /** @param array<string, string> $box The layout of the element's parent. */
    private function fillsBox(DOMElement $element, array $box): bool
    {
        $own = $this->values($element, array( 'display', 'position', 'float', 'width', 'inline-size', 'max-width', 'align-self', 'justify-self', 'place-self' ));
        // A closed menu or submenu hides its list, not the row it opens as.
        if ( ! in_array($own['display'] ?? '', array( '', 'block', 'list-item', 'flow-root', 'flex', 'grid', 'none' ), true)
            || ! in_array($own['position'] ?? '', array( '', 'static', 'relative', 'sticky' ), true)
            || ! in_array($own['float'] ?? '', array( '', 'none' ), true)
            || ! in_array($own['max-width'] ?? '', array( '', 'none', '100%' ), true)
        ) {
            return false;
        }
        $width = $own['width'] ?? $own['inline-size'] ?? '';
        if ( '100%' === $width ) {
            return true;
        }
        if ( ! in_array($width, array( '', 'auto' ), true) ) {
            return false;
        }

        $display = $box['display'] ?? '';
        if ( str_ends_with($display, 'flex') ) {
            return str_contains(($box['flex-flow'] ?? '') . ' ' . ($box['flex-direction'] ?? ''), 'column')
                && $this->stretches($own['align-self'] ?? $own['place-self'] ?? '', $box['align-items'] ?? $box['place-items'] ?? '');
        }
        if ( str_ends_with($display, 'grid') ) {
            return in_array($box['grid-template-columns'] ?? '', array( '', 'none', 'auto', '1fr', '100%', 'minmax(0,1fr)', 'minmax(0, 1fr)' ), true)
                && $this->stretches($own['justify-self'] ?? $own['place-self'] ?? '', $box['justify-items'] ?? $box['place-items'] ?? '');
        }

        return true;
    }

    private function stretches(string $self, string $items): bool
    {
        return in_array($self, array( '', 'auto' ), true)
            ? in_array($items, self::STRETCHES, true)
            : in_array($self, self::STRETCHES, true);
    }

    /**
     * @param list<string> $properties
     * @param list<string> $stateClasses
     * @return array<string, string>
     */
    private function values(DOMElement $element, array $properties, array $stateClasses = array(), ?DOMElement $stateElement = null): array
    {
        $values = $this->styleResolver->authorViewport->atViewport(
            $element,
            $properties,
            StyleResolver::MOBILE_REFERENCE_WIDTH,
            stateClasses: $stateClasses,
            excludeSelector: $this->session->authorSelectorProjectionState()->selectsCurrentNavigationState(...),
            inline: ! self::carriesCurrentState($element),
            stateElement: $stateElement
        );

        return array_map(fn (string $value): string => strtolower(trim($this->styleResolver->customProperties->resolveAtViewport(
            CssValueInspector::withoutImportant($value),
            $element,
            StyleResolver::MOBILE_REFERENCE_WIDTH
        ))), $values);
    }

    /** Whether an element is marked current itself, so its inline style may be the current item's. */
    public static function carriesCurrentState(DOMElement $element): bool
    {
        return $element->hasAttribute('aria-current') || MenuVocabulary::containsCurrentStateToken($element->getAttribute('class'));
    }

    private static function isList(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array( 'ul', 'ol' ), true);
    }
}
