<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;

/** Reads a source disclosure in a state other than the captured one. */
final class SourceDisclosureState
{
    /** Classes a script conventionally gives an open row, its header or its control. */
    public const OPEN_CLASSES = array('active', 'open', 'is-active', 'is-open', 'expanded');

    /**
     * What `$read` resolves from the control's counterpart in a connected copy
     * of its disclosure, so author rules addressing its ancestors match. The
     * disclosure is the nearest `<details>`, or a control with `aria-expanded`.
     * Null when the control stands in neither.
     *
     * Given the `$row` that holds the control, the copy is of the row, and it
     * and every element down to the control also carry the state as classes.
     *
     * @template T
     * @param \Closure(DOMElement): T $read
     * @return T|null
     */
    public static function read(DOMElement $control, bool $open, \Closure $read, ?DOMElement $row = null): mixed
    {
        $root = $row ?? self::details($control) ?? ( $control->hasAttribute('aria-expanded') ? $control : null );
        $parent = $root?->parentNode;
        if ( null === $root || null === $parent ) return null;
        $clone = $root->cloneNode(true);
        if ( ! $clone instanceof DOMElement ) return null;
        $clonedControl = $control->isSameNode($root) ? $clone : self::counterpart($root, $clone, $control);
        if ( null === $clonedControl ) return null;
        $details = self::details($clonedControl);
        if ( null !== $details ) {
            $open ? $details->setAttribute('open', '') : $details->removeAttribute('open');
        }
        for ( $node = $clonedControl; null !== $row && $node instanceof DOMElement; $node = $node->parentNode ) {
            self::markRowState($node, $open);
        }
        if ( $clonedControl->hasAttribute('aria-expanded') ) {
            $clonedControl->setAttribute('aria-expanded', $open ? 'true' : 'false');
            // Collapse scripts mark the closed control with this class and
            // remove it together with the attribute's `false`.
            $classes = preg_split('/\s+/', $clonedControl->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            if ( $open && in_array('collapsed', $classes, true) ) $clonedControl->setAttribute('class', implode(' ', array_diff($classes, array('collapsed'))));
        }

        $parent->replaceChild($clone, $root);
        try {
            return $read($clonedControl);
        } finally {
            $parent->replaceChild($root, $clone);
        }
    }

    private static function markRowState(DOMElement $element, bool $open): void
    {
        if ( $element->hasAttribute('aria-expanded') ) $element->setAttribute('aria-expanded', $open ? 'true' : 'false');
        $classes = preg_split('/\s+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        // The control of a row captured open lacks the class its closed state has.
        [$add, $remove] = $open ? array(self::OPEN_CLASSES, array('collapsed')) : array(array('collapsed'), self::OPEN_CLASSES);
        $element->setAttribute('class', implode(' ', array_unique(array_merge(array_diff($classes, $remove), $add))));
    }

    /** Whether CSS text tests the `open` attribute's presence. */
    public static function readsOpen(string $css): bool
    {
        return str_contains($css, '[') && 1 === preg_match('/\[\s*open\s*\]/i', $css);
    }

    /** Whether the element stands in a `<details>`, outside its summary. */
    public static function isPanelContent(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'summary' === strtolower($node->tagName) ) return false;
            if ( 'details' === strtolower($node->tagName) ) return ! $node->isSameNode($element);
        }

        return false;
    }

    /** The nearest `<details>` that holds the element, or is it. */
    public static function details(DOMElement $element): ?DOMElement
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'details' === strtolower($node->tagName) ) return $node;
        }

        return null;
    }

    /** The element at the same place in a copy of the tree. */
    public static function counterpart(DOMElement $from, DOMElement $to, DOMElement $element): ?DOMElement
    {
        foreach ( $from->getElementsByTagName('*') as $index => $candidate ) {
            if ( $candidate->isSameNode($element) ) return $to->getElementsByTagName('*')->item($index);
        }

        return null;
    }
}
