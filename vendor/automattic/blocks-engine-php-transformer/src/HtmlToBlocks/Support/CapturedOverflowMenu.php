<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use DOMElement;

/**
 * A menu row that ran out of room: its script hides the last items, shows a
 * destinationless "More" control as the row's last item, and lists the hidden
 * items in a panel beside the row. That panel is the control's submenu, but
 * its position says otherwise, so the menu cannot be read as native
 * navigation. Nest the panel in the item that opens it and drop the hidden
 * copies before classification, on the source body.
 */
final class CapturedOverflowMenu
{
    /** What the script wrote on an item to take it out of the row. */
    private const HIDDEN_COPY_ATTRIBUTES = array( 'style', 'aria-hidden', 'hidden', 'data-blocks-engine-route-state' );

    /**
     * @param callable(DOMElement): bool $isHidden Whether the source paints nothing for the element at rest.
     * @return bool Whether the body changed.
     */
    public static function nest(DOMElement $body, callable $isHidden): bool
    {
        $changed = false;
        foreach ( iterator_to_array($body->getElementsByTagName('*')) as $control ) {
            if ( ! $control instanceof DOMElement || ! self::isOverflowControl($control) ) {
                continue;
            }
            $item = $control->parentNode;
            $list = $item?->parentNode;
            if ( ! $item instanceof DOMElement || 'li' !== strtolower($item->tagName) || 1 !== count(self::children($item) ?? array())
                || ! $list instanceof DOMElement || ! in_array(strtolower($list->tagName), array( 'ul', 'ol' ), true)
                || ! SourceDom::hasAncestorTag($list, array( 'nav' )) ) {
                continue;
            }
            $panel = self::panelBeside($list, $control);
            if ( null === $panel ) {
                continue;
            }
            $copies = self::hiddenItems($list, $item, $isHidden);
            $destinations = self::itemDestinations($panel['list']);
            // Only a panel that holds every hidden item stands in for them.
            // One the script has not filled yet takes the items themselves.
            if ( null === $copies || array() === $copies || null === $destinations
                || ( array() !== $destinations && array() !== array_diff_key($copies, $destinations) ) ) {
                continue;
            }
            foreach ( $copies as $copy ) {
                if ( array() !== $destinations ) {
                    $list->removeChild($copy);
                    continue;
                }
                foreach ( self::HIDDEN_COPY_ATTRIBUTES as $attribute ) {
                    $copy->removeAttribute($attribute);
                }
                $panel['list']->appendChild($copy);
            }
            self::releaseCapture($panel['element']);
            $item->appendChild($panel['element']);
            self::asSubmenuLabel($control);
            $changed = true;
        }

        return $changed;
    }

    /** A labelled control that opens a menu and leads nowhere itself. */
    private static function isOverflowControl(DOMElement $control): bool
    {
        return in_array(strtolower(trim($control->getAttribute('aria-haspopup'))), array( 'true', 'menu' ), true)
            && ( 'button' === strtolower($control->tagName) || 'button' === SourceDom::role($control) )
            && ! SourceDom::navigatesToDestination($control)
            && 0 === $control->getElementsByTagName('a')->length
            && '' !== trim($control->textContent ?? '');
    }

    /**
     * The list's only sibling, holding one link list and nothing else: the
     * panel the control names, or, when the capture bound no panel to the
     * control, the empty one the script would fill.
     *
     * @return array{element: DOMElement, list: DOMElement}|null
     */
    private static function panelBeside(DOMElement $list, DOMElement $control): ?array
    {
        $siblings = $list->parentNode instanceof DOMElement ? self::children($list->parentNode) : null;
        if ( null === $siblings || 2 !== count($siblings) || ! $siblings[0]->isSameNode($list) ) {
            return null;
        }
        $element = $siblings[1];
        $menu = $element;
        while ( ! in_array(strtolower($menu->tagName), array( 'ul', 'ol' ), true) ) {
            $children = self::children($menu);
            if ( 'div' !== strtolower($menu->tagName) || null === $children || 1 !== count($children) ) {
                return null;
            }
            $menu = $children[0];
        }
        $key = trim($control->getAttribute(CaptureEvidence::DIALOG_TRIGGER));
        $named = '' === $key ? trim($control->getAttribute('aria-controls')) : $key;
        $bound = '' !== $named && in_array($named, array( $element->getAttribute('id'), $element->getAttribute(CaptureEvidence::DIALOG_PANEL) ), true);

        return $bound || ( '' === $named && array() === self::children($menu) ) ? array( 'element' => $element, 'list' => $menu ) : null;
    }

    /**
     * The row's hidden items by destination; null when one is not a plain link.
     *
     * @param callable(DOMElement): bool $isHidden
     * @return array<string, DOMElement>|null
     */
    private static function hiddenItems(DOMElement $list, DOMElement $overflow, callable $isHidden): ?array
    {
        $hidden = array();
        foreach ( self::children($list) ?? array() as $item ) {
            if ( $item->isSameNode($overflow) || ! $isHidden($item) ) {
                continue;
            }
            $destination = self::itemDestination($item);
            if ( null === $destination || isset($hidden[$destination]) ) {
                return null;
            }
            $hidden[$destination] = $item;
        }

        return $hidden;
    }

    /** @return array<string, true>|null Null when the list holds anything but link items. */
    private static function itemDestinations(DOMElement $list): ?array
    {
        $items = self::children($list);
        if ( null === $items ) {
            return null;
        }
        $destinations = array();
        foreach ( $items as $item ) {
            $destination = self::itemDestination($item);
            if ( null === $destination ) {
                return null;
            }
            $destinations[$destination] = true;
        }

        return $destinations;
    }

    /** Where a list item leads when one labelled link is all it holds. */
    private static function itemDestination(DOMElement $item): ?string
    {
        $children = self::children($item);
        $link = 'li' === strtolower($item->tagName) && null !== $children && 1 === count($children) ? $children[0] : null;

        return null !== $link && 'a' === strtolower($link->tagName) && SourceDom::navigatesToDestination($link) && '' !== trim($link->textContent ?? '')
            ? 'a:' . trim($link->getAttribute('href')) : null;
    }

    /** Native navigation opens the submenu; the captured dialog no longer does. */
    private static function releaseCapture(DOMElement $element): void
    {
        foreach ( iterator_to_array($element->attributes) as $attribute ) {
            if ( str_starts_with($attribute->nodeName, 'data-blocks-engine-') ) {
                $element->removeAttribute($attribute->nodeName);
            }
        }
    }

    /**
     * Item lowering reads a submenu's label from a link. A linkless one keeps
     * the boxes and text styles the row's other items keep.
     */
    private static function asSubmenuLabel(DOMElement $control): void
    {
        self::releaseCapture($control);
        $control->removeAttribute('aria-controls');
        $control->removeAttribute('aria-expanded');
        if ( str_starts_with($control->getAttribute('id'), 'blocks-engine-dialog-trigger-') ) {
            $control->removeAttribute('id');
        }
        if ( 'a' === strtolower($control->tagName) || null === $control->ownerDocument ) {
            return;
        }
        $label = $control->ownerDocument->createElement('a');
        foreach ( iterator_to_array($control->attributes) as $attribute ) {
            $label->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
        }
        while ( null !== $control->firstChild ) {
            $label->appendChild($control->firstChild);
        }
        $control->parentNode?->replaceChild($label, $control);
    }

    /** @return list<DOMElement>|null The element children, or null beside loose text. */
    private static function children(DOMElement $element): ?array
    {
        $children = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $children[] = $child;
            } elseif ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return null;
            }
        }

        return $children;
    }
}
