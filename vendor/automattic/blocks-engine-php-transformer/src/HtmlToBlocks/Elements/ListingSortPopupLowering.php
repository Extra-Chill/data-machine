<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ListingControlsRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DeviceDocumentCopies;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;
use DOMXPath;

/**
 * Turns the popup that orders a product listing into a native select.
 *
 * A source storefront often draws its sort control as a button that opens a
 * menu, listbox or radio panel, and a script applies the choice. The captured
 * popup can open but its options order nothing. As a select, the control is a
 * listing control a shop provider can wire to its catalog ordering, and the
 * browser places the options.
 *
 * The button's own box stays, so the control keeps its place and paint. The
 * select takes the place of the current choice where the button shows it;
 * otherwise it lies unseen over the button's fixed caption.
 *
 * Two devices can each have a button of their own for the same choice. They
 * share one select, so its options are stored once: each device sees the
 * button it had around it, and names the select by the caption it shows.
 */
final class ListingSortPopupLowering
{
    /** Internal note between `record()` and `lower()`; never leaves the compiler. */
    private const POPUP_ATTRIBUTE = 'data-blocks-engine-listing-sort-popup';

    /** Marks the box of a lowered button until its select is placed. */
    private const BOX_ATTRIBUTE = 'data-blocks-engine-listing-sort-box';

    private const TRIGGER_ONLY_ATTRIBUTES = array( 'type', 'role', 'tabindex', 'disabled', 'command', 'commandfor', 'popovertarget', 'popovertargetaction', 'onclick' );

    /** @param Closure(DOMElement, list<string>): bool $authorDeclares */
    public function __construct(
        private readonly CommerceStructureRecognizer $commerce,
        private readonly Closure $authorDeclares
    ) {
    }

    /**
     * Note on each button that opens a popup of orderings what it offers. The
     * capture projections run before a listing is known and may release or
     * rebuild the popup, so the relation is read ahead of them. Nothing else
     * changes: a button no listing claims keeps the popup it had.
     */
    public static function record(DOMElement $root): bool
    {
        $controls = new ListingControlsRecognizer();
        $recorded = false;
        foreach ( $root->getElementsByTagName('*') as $element ) {
            $popup = $element->hasAttribute(self::POPUP_ATTRIBUTE) ? null : $controls->sortPopup($element);
            if ( null !== $popup ) {
                $note = array('panel' => SourceDom::attr($popup['panel'], 'id'), 'options' => $popup['options'], 'selected' => $popup['selected']);
                $element->setAttribute(self::POPUP_ATTRIBUTE, (string) json_encode($note, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                $recorded = true;
            }
        }

        return $recorded;
    }

    /** @param Closure(): bool $sells Whether the source sells anything; a listing is bound only then. */
    public function lower(DOMElement $body, Closure $sells): void
    {
        self::record($body);
        $triggers = array();
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( $element->hasAttribute(self::POPUP_ATTRIBUTE) ) {
                $triggers[] = array($element, json_decode($element->getAttribute(self::POPUP_ATTRIBUTE), true));
            }
        }
        foreach ( $triggers as [$trigger] ) {
            $trigger->removeAttribute(self::POPUP_ATTRIBUTE);
        }
        if ( array() === $triggers || ! $sells() ) {
            return;
        }
        $controls = new ListingControlsRecognizer();
        $listings = $this->listings($body);
        $panels = array();
        $lowered = array();
        foreach ( $triggers as [$trigger, $popup] ) {
            if ( ! is_array($popup) || ! is_array($popup['options'] ?? null) || ! isset($popup['options'][$popup['selected'] ?? -1]) ) {
                continue;
            }
            foreach ( $listings as $listing ) {
                if ( $controls->controlBelongsToListing($listing, $trigger) ) {
                    // A projection may have given the popup another id.
                    $panels[(string) $popup['panel']] = true;
                    $panels[ListingControlsRecognizer::controlledId($trigger)] = true;
                    $select = $this->lowerTrigger($trigger, $popup['options'], $popup['selected']);
                    if ( null !== $select ) {
                        $lowered[] = array('select' => $select, 'choice' => array($popup['options'], $popup['selected']), 'listing' => $listing);
                    }
                    break;
                }
            }
        }
        unset($panels['']);
        foreach ( array_keys($panels) as $id ) {
            $this->removePanel($body, (string) $id);
        }
        foreach ( $lowered as $own ) {
            foreach ( $lowered as $other ) {
                if ( $own !== $other && $own['choice'] === $other['choice'] && $own['listing'] === $other['listing'] ) {
                    $this->shareSelect($own['select'], $other['select'], array_column($own['choice'][0], 'label'));
                }
            }
        }
        foreach ( $lowered as $own ) {
            for ( $node = $own['select']; $node instanceof DOMElement; $node = $node->parentNode ) {
                $node->removeAttribute(self::BOX_ATTRIBUTE);
            }
        }
    }

    /**
     * Give one device's button the select of the button the others have beside
     * it. The device sees the shared elements with the classes and styles of
     * its own button, and no box around them that only the others have.
     *
     * Only a select that lies over its button's caption can move: one inside
     * the caption stands in wrappers of its own.
     *
     * @param list<string> $labels
     */
    private function shareSelect(DOMElement $select, DOMElement $other, array $labels): void
    {
        $theirs = $other->parentNode;
        $region = $this->deviceRegion($other, CaptureEvidence::DEVICE_ONLY);
        $device = null === $region ? '' : trim($region->getAttribute(CaptureEvidence::DEVICE_ONLY));
        $shared = $this->deviceRegion($select, CaptureEvidence::DEVICE_HIDE);
        if ( ! $theirs instanceof DOMElement || null === $region || null === $shared || 1 !== preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $device)
            || 1 !== preg_match('/^position:absolute;/', $other->getAttribute('style')) || ($theirs !== $region && $theirs->parentNode !== $region)
            || ! in_array($device, SourceDom::tokens($shared->getAttribute(CaptureEvidence::DEVICE_HIDE)), true)
            || ! $this->follows($shared, $region) || ! $this->holdsOnly($region, $theirs, $labels) ) {
            return;
        }
        $box = $select;
        while ( $box !== $shared && $box->parentNode instanceof DOMElement && ! $box->hasAttribute(self::BOX_ATTRIBUTE) ) {
            $box = $box->parentNode;
        }
        // The button may be the region itself on one side only.
        if ( ($box === $shared) !== ($theirs === $region) ) {
            return;
        }

        $this->nameByCaptions($select, $box, $other, $theirs);
        $hidden = array_values(array_diff(SourceDom::tokens($shared->getAttribute(CaptureEvidence::DEVICE_HIDE)), array($device)));
        if ( array() === $hidden ) {
            $shared->removeAttribute(CaptureEvidence::DEVICE_HIDE);
        } else {
            $shared->setAttribute(CaptureEvidence::DEVICE_HIDE, implode(' ', $hidden));
        }
        $this->present($select, $device, $other->getAttribute('class'), $other->getAttribute('style'));
        for ( $node = $select; $node !== $shared && $node->parentNode instanceof DOMElement; $node = $parent ) {
            $parent = $node->parentNode;
            foreach ( iterator_to_array($parent->childNodes) as $sibling ) {
                $sibling = $sibling === $node ? null : $this->element($sibling);
                $sibling?->setAttribute(CaptureEvidence::DEVICE_HIDE, implode(' ', array_unique(array( ...SourceDom::tokens($sibling->getAttribute(CaptureEvidence::DEVICE_HIDE)), $device ))));
            }
            if ( $parent === $box ) {
                $this->present($parent, $device, $theirs->getAttribute('class'), $theirs->getAttribute('style'));
            } elseif ( $parent === $shared ) {
                $this->present($parent, $device, $region->getAttribute('class'), $region->getAttribute('style'));
            } else {
                // The one around the select stays a box, as large as the button.
                $this->present($parent, $device, '', $node === $select ? DeviceDocumentCopies::COVERING_BOX : 'display:contents');
            }
        }
        foreach ( iterator_to_array($theirs->childNodes) as $child ) {
            $child = $child === $other ? null : $this->element($child);
            if ( null !== $child ) {
                $child->setAttribute(CaptureEvidence::DEVICE_ONLY, $device);
                $box->appendChild($child);
            }
        }
        $region->parentNode?->removeChild($region);
    }

    /**
     * Devices that show different captions each call the select by their own.
     * The box holds both captions once the select is shared, and a caption a
     * device hides is no part of a name read from the box. Rewording a caption
     * in the editor renames the control with it. A name that is not the text
     * of its button cannot be read from the page, so the select keeps one.
     */
    private function nameByCaptions(DOMElement $select, DOMElement $box, DOMElement $other, DOMElement $theirs): void
    {
        $name = self::label($select->getAttribute('aria-label'));
        $theirName = self::label($other->getAttribute('aria-label'));
        $document = $select->ownerDocument;
        if ( null === $document || $name === $theirName || $name !== $this->caption($box, $select) || $theirName !== $this->caption($theirs, $other) ) {
            return;
        }
        $id = $box->getAttribute('id');
        if ( '' === $id ) {
            $xpath = new DOMXPath($document);
            for ( $number = 1; '' === $id; ++$number ) {
                $free = 'sort-control' . (1 === $number ? '' : '-' . $number);
                $taken = $xpath->query('//*[@id="' . $free . '"]');
                $id = false !== $taken && 0 === $taken->length ? $free : '';
            }
            $box->setAttribute('id', $id);
        }
        $select->removeAttribute('aria-label');
        $select->setAttribute('aria-labelledby', $id);
    }

    /** What a lowered button says beside its select. */
    private function caption(DOMElement $box, DOMElement $select): string
    {
        $text = '';
        foreach ( $box->childNodes as $child ) {
            if ( $child !== $select ) {
                $text .= ' ' . ($child instanceof DOMElement ? $this->caption($child, $select) : (string) $child->textContent);
            }
        }

        return self::label($text);
    }

    /** A caption without the colon that leads to the choice beside it. */
    private static function label(string $text): string
    {
        return (string) preg_replace(array('/\s+/u', '/^[\s\x{a0}:：]+|[\s\x{a0}:：]+$/u'), array(' ', ''), $text);
    }

    /** The nearest element around a control that carries a device marker. */
    private function deviceRegion(DOMElement $element, string $marker): ?DOMElement
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->hasAttribute(CaptureEvidence::DEVICE_ONLY) || $node->hasAttribute(CaptureEvidence::DEVICE_HIDE) ) {
                return $node->hasAttribute($marker) ? $node : null;
            }
        }
        return null;
    }

    /** Whether one element directly follows the other, so that either can stand for both. */
    private function follows(DOMElement $first, DOMElement $second): bool
    {
        foreach ( array(array($first, $second), array($second, $first)) as [$node, $next] ) {
            do {
                $node = $node->nextSibling;
            } while ( null !== $node && ! $node instanceof DOMElement && '' === trim((string) $node->textContent) );
            if ( $node === $next ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a region holds a button and nothing else to keep. The panel the
     * source had at rest, out of reach, offers the same choices again.
     *
     * @param list<string> $labels
     */
    private function holdsOnly(DOMElement $region, DOMElement $button, array $labels): bool
    {
        foreach ( $button === $region ? array() : iterator_to_array($region->childNodes) as $child ) {
            if ( $child === $button || ( ! $child instanceof DOMElement && '' === trim((string) $child->textContent) ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || ! $child->hasAttribute('inert') || 'dialog' !== strtolower(SourceDom::attr($child, 'role'))
                || array() !== array_filter($labels, fn (string $label): bool => ! str_contains($this->text($child), $label)) ) {
                return false;
            }
        }
        return true;
    }

    /** A node as an element that can carry a device marker; null for blank text and comments. */
    private function element(\DOMNode $node): ?DOMElement
    {
        if ( $node instanceof DOMElement ) {
            return $node;
        }
        if ( ! $node instanceof \DOMText || '' === trim($node->data) || null === $node->ownerDocument ) {
            return null;
        }
        $span = $node->ownerDocument->createElement('span');
        $node->parentNode?->replaceChild($span, $node);
        $span->appendChild($node);
        return $span;
    }

    /** Record the classes and the inline style an element has on one device. */
    private function present(DOMElement $element, string $device, string $class, string $style): void
    {
        $classes = json_decode($element->getAttribute(CaptureEvidence::DEVICE_CLASS), true);
        $classes = is_array($classes) ? $classes : array('desktop' => $element->getAttribute('class'));
        if ( $class !== $element->getAttribute('class') ) {
            $element->setAttribute(CaptureEvidence::DEVICE_CLASS, (string) json_encode(array($device => $class) + $classes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        if ( $style !== $element->getAttribute('style') ) {
            $styles = json_decode($element->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
            $element->setAttribute(CaptureEvidence::DEVICE_INLINE, (string) json_encode(array($device => $style) + (is_array($styles) ? $styles : array()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    /** @return list<DOMElement> */
    private function listings(DOMElement $body): array
    {
        $listings = array();
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( SourceDom::hasNonAuthoredAncestor($element) || ! $this->commerce->isProductGridContainer($element) ) {
                continue;
            }
            foreach ( $element->childNodes as $card ) {
                if ( $card instanceof DOMElement && null !== $this->commerce->productCardData($card) ) {
                    $listings[] = $element;
                    break;
                }
            }
        }

        return $listings;
    }

    /** @param list<array{value: string, label: string}> $options */
    private function lowerTrigger(DOMElement $trigger, array $options, int $selected): ?DOMElement
    {
        $document = $trigger->ownerDocument;
        if ( null === $document || null === $trigger->parentNode ) {
            return null;
        }
        $box = $document->createElement('div');
        $box->setAttribute(self::BOX_ATTRIBUTE, '');
        foreach ( iterator_to_array($trigger->attributes) as $attribute ) {
            $name = strtolower($attribute->nodeName);
            if ( ! in_array($name, self::TRIGGER_ONLY_ATTRIBUTES, true) && ! str_starts_with($name, 'aria-') && ! str_starts_with($name, CaptureEvidence::DIALOG_CLASS) && ! str_starts_with($name, CaptureEvidence::DISCLOSURE_CLASS) ) {
                $box->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
            }
        }
        // A button shrinks to its caption whatever its display is; a box does not.
        $style = ($this->authorDeclares)($trigger, array( 'width' )) ? '' : 'width:fit-content;';
        $style .= ($this->authorDeclares)($trigger, array( 'display' )) ? '' : 'display:inline-block;';
        // A button counts its border and padding in a size the author gives it.
        $style .= ($this->authorDeclares)($trigger, array( 'width', 'height', 'min-width', 'min-height' )) && ! ($this->authorDeclares)($trigger, array( 'box-sizing' )) ? 'box-sizing:border-box;' : '';

        $caption = $this->text($trigger);
        $name = trim(SourceDom::attr($trigger, 'aria-label')) ?: $caption;
        $value = $this->choiceElement($trigger, $options[$selected]['label']);
        while ( null !== $trigger->firstChild ) {
            $box->appendChild($trigger->firstChild);
        }

        $select = $document->createElement('select');
        $select->setAttribute('name', 'sort');
        foreach ( $options as $index => $option ) {
            $item = $document->createElement('option');
            $item->setAttribute('value', $option['value']);
            $item->appendChild($document->createTextNode($option['label']));
            if ( $index === $selected ) {
                $item->setAttribute('selected', '');
            }
            $select->appendChild($item);
        }
        if ( null !== $value ) {
            $value->textContent = '';
            $prefix = self::label($this->text($box));
            $select->setAttribute('aria-label', '' !== $prefix ? $prefix : $name);
            $icon = $this->iconWidth($box);
            $select->setAttribute('style', 'appearance:none;field-sizing:content;box-sizing:border-box;max-width:none;height:auto;margin:0 -' . $icon . 'px 0 0;padding:0 ' . $icon . 'px 0 0;border:0;background:transparent;color:inherit;font:inherit;letter-spacing:inherit;cursor:pointer');
            $value->appendChild($select);
            $this->boxInlineAncestors($select, $box);
        } else {
            $style .= ($this->authorDeclares)($trigger, array( 'position' )) ? '' : 'position:relative;';
            $select->setAttribute('aria-label', $name);
            $select->setAttribute('style', 'position:absolute;top:0;left:0;width:100%;height:100%;margin:0;opacity:0;font-size:16px;cursor:pointer');
            $box->appendChild($select);
        }
        $authored = trim($box->getAttribute('style'));
        $box->setAttribute('style', $style . $authored);
        $trigger->parentNode->replaceChild($box, $trigger);

        return $select;
    }

    /** The innermost element of the button that shows only the current choice. */
    private function choiceElement(DOMElement $trigger, string $label): ?DOMElement
    {
        $match = null;
        foreach ( $trigger->getElementsByTagName('*') as $element ) {
            if ( $label === $this->text($element) ) {
                $match = $element;
            }
        }
        return $match;
    }

    /** An inline element's content is text, which has no room for a control: a box takes its place. */
    private function boxInlineAncestors(DOMElement $select, DOMElement $box): void
    {
        for ( $node = $select->parentNode; $node instanceof DOMElement && $node !== $box; $node = $parent ) {
            $parent = $node->parentNode;
            if ( 'span' !== strtolower($node->tagName) || null === $parent || null === $node->ownerDocument ) {
                continue;
            }
            $div = $node->ownerDocument->createElement('div');
            foreach ( iterator_to_array($node->attributes) as $attribute ) {
                $div->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
            }
            if ( ! ($this->authorDeclares)($node, array( 'display' )) ) {
                $div->setAttribute('style', 'display:inline-block;' . $node->getAttribute('style'));
            }
            while ( null !== $node->firstChild ) {
                $div->appendChild($node->firstChild);
            }
            $parent->replaceChild($div, $node);
        }
    }

    /** Width of the button's icon, which the select reaches under so it opens the options too. */
    private function iconWidth(DOMElement $box): int
    {
        $icons = $box->getElementsByTagName('svg');
        $icon = $icons->item($icons->length - 1);
        if ( ! $icon instanceof DOMElement ) {
            return 0;
        }
        $icon->setAttribute('style', trim('pointer-events:none;' . $icon->getAttribute('style')));
        $width = SourceDom::attr($icon, 'width');

        return is_numeric($width) ? max(0, min(64, (int) $width)) : 0;
    }

    /** Drop a panel no other control opens, with the close control the capture put beside it. */
    private function removePanel(DOMElement $body, string $id): void
    {
        $panels = array();
        $closers = array();
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( $id === $element->getAttribute('id') ) {
                $panels[] = $element;
            } elseif ( $id === SourceDom::attr($element, CaptureEvidence::DIALOG_CLOSE) ) {
                $closers[] = $element;
            } elseif ( ListingControlsRecognizer::controlledId($element) === $id ) {
                return;
            }
        }
        foreach ( array_merge($panels, $closers) as $element ) {
            $element->parentNode?->removeChild($element);
        }
    }

    private function text(DOMElement $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $element->textContent));
    }
}
