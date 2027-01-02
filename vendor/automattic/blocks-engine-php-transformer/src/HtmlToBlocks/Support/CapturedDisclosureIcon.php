<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;
use DOMXPath;
use SplObjectStorage;

/**
 * The icon a disclosure control was observed to show in the state the page does
 * not show, held on the control's own icon, and the classes the control has
 * while its panel is open or it holds the focus, held on the control.
 *
 * Like {@see CapturedGlyphColor} this is evidence, not content: it is read once
 * and removed from the source DOM before anything serializes the source.
 */
final class CapturedDisclosureIcon
{
    /** Followed by the observed state, `open` or `closed`. The value is that state's `<svg>`, base64-encoded. */
    private const ATTRIBUTE_PREFIX = 'data-blocks-engine-disclosure-icon-';

    private const STATES = array( 'open', 'closed' );

    /** Followed by the state, `open` or `focus`. The value is the classes the control has only in it. */
    private const CLASS_ATTRIBUTE_PREFIX = 'data-blocks-engine-disclosure-class-';

    /**
     * @param list<string> $open
     * @param list<string> $focus
     */
    public static function attachStateClasses(DOMElement $control, array $open, array $focus): void
    {
        foreach ( array( 'open' => $open, 'focus' => $focus ) as $state => $classes ) {
            if ( array() !== $classes ) $control->setAttribute(self::CLASS_ATTRIBUTE_PREFIX . $state, implode(' ', $classes));
        }
    }

    /**
     * Remove every control's state classes under the root and return them by control.
     *
     * @return SplObjectStorage<DOMElement, array{open: list<string>, focus: list<string>}>
     */
    public static function detachStateClasses(DOMElement $root): SplObjectStorage
    {
        /** @var SplObjectStorage<DOMElement, array{open: list<string>, focus: list<string>}> $controls */
        $controls = new SplObjectStorage();
        $document = $root->ownerDocument;
        if ( null === $document ) return $controls;
        // Few pages hold any: find them in one query, not by reading every element.
        $held = ( new DOMXPath($document) )->query('descendant::*[@' . self::CLASS_ATTRIBUTE_PREFIX . 'open or @' . self::CLASS_ATTRIBUTE_PREFIX . 'focus]', $root);
        foreach ( $held ?: array() as $element ) {
            if ( ! $element instanceof DOMElement ) continue;
            $classes = array(
                'open' => self::stateClasses($element, 'open'),
                'focus' => self::stateClasses($element, 'focus'),
            );
            self::removeStateClasses($element);
            if ( array() !== $classes['open'] || array() !== $classes['focus'] ) $controls[ $element ] = $classes;
        }

        return $controls;
    }

    /** @return list<string> */
    private static function stateClasses(DOMElement $element, string $state): array
    {
        $classes = trim($element->getAttribute(self::CLASS_ATTRIBUTE_PREFIX . $state));

        // An absent attribute is no class, where tokens('') is one empty class.
        return '' === $classes ? array() : array_values(SourceDom::tokens($classes));
    }

    private static function removeStateClasses(DOMElement $element): bool
    {
        $open = $element->removeAttribute(self::CLASS_ATTRIBUTE_PREFIX . 'open');

        return $element->removeAttribute(self::CLASS_ATTRIBUTE_PREFIX . 'focus') || $open;
    }

    public static function attach(DOMElement $svg, string $state, string $markup): void
    {
        $svg->setAttribute(self::ATTRIBUTE_PREFIX . $state, base64_encode($markup));
    }

    /** @return bool Whether the element held an icon or state classes. */
    public static function remove(DOMElement $element): bool
    {
        $held = self::removeStateClasses($element);
        foreach ( self::STATES as $state ) {
            $held = $element->removeAttribute(self::ATTRIBUTE_PREFIX . $state) || $held;
        }

        return $held;
    }

    /**
     * Remove every held icon under the root and return them by the icon the page shows.
     *
     * @return SplObjectStorage<DOMElement, array{open: bool, svg: DOMElement}>
     */
    public static function detach(DOMElement $root): SplObjectStorage
    {
        /** @var SplObjectStorage<DOMElement, array{open: bool, svg: DOMElement}> $icons */
        $icons = new SplObjectStorage();
        foreach ( $root->getElementsByTagName('svg') as $element ) {
            foreach ( self::STATES as $state ) {
                $markup = base64_decode($element->getAttribute(self::ATTRIBUTE_PREFIX . $state), true);
                $svg = is_string($markup) && '' !== $markup ? HtmlSerialization::parseFragment($markup)->getElementsByTagName('svg')->item(0) : null;
                if ( null !== $svg ) {
                    $icons[ $element ] = array( 'open' => 'open' === $state, 'svg' => $svg );
                }
            }
            self::remove($element);
        }

        return $icons;
    }
}
