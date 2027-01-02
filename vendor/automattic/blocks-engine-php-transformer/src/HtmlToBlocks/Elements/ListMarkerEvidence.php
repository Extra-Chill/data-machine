<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * What a list item's bullet or number has to state to look the same when the
 * item takes the text styles of the one paragraph in it.
 *
 * The marker is drawn in the item's own colour and font, not its paragraph's.
 * It stands on the first line of text whichever line height either has.
 */
final class ListMarkerEvidence
{
    /** What `::marker` can state itself, each with the shorthand that sets it too. */
    private const STATABLE = array('color' => '', 'font-family' => 'font', 'font-size' => 'font', 'font-weight' => 'font', 'font-style' => 'font');

    /** What a number is written with but `::marker` cannot state. */
    private const UNSTATABLE = array('letter-spacing', 'text-transform');

    /** A value that reads something else: a variable, the parent, a size around it. */
    private const RELATIVE = '/var\(|calc\(|currentcolor|\d(?:em|rem|ex|ch|lh|%|[sld]?v\w+|cq\w+)\b|\b(?:inherit|unset|initial|revert|revert-layer|smaller|larger|bolder|lighter)\b/i';

    /** Markers that are drawn, not written. */
    private const DRAWN = array('disc', 'circle', 'square');

    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver
    ) {
    }

    /** @return array<string, string>|null The declarations of the item's `::marker`; null when it cannot be proven to look the same. */
    public function markerStyles(DOMElement $item, DOMElement $paragraph): ?array
    {
        $evidence = $this->session->boxTreeWrapperEvidence();
        // Inside the item, a marker has a line of its own above the paragraph.
        foreach (array($item, $item->parentNode) as $element) {
            if (! $element instanceof DOMElement) return null;
            foreach ($this->declared($element, array('list-style', 'list-style-position')) as $values) {
                if (array() !== preg_grep('/\binside\b/i', $values)) return null;
            }
        }
        // A marker the author styles states what this would override.
        if (str_contains($this->session->authorStyleAnalysis()->combinedCss(), '::marker')) return null;
        $markers = $evidence->usedValues($item, 'list-style-type') ?? array();
        $written = array() === $markers || array() !== array_diff($markers, self::DRAWN);
        foreach ($written ? self::UNSTATABLE : array() as $property) {
            if (! $this->looksAlike($item, $paragraph, $property)) return null;
        }
        $styles = array();
        foreach (array_keys(self::STATABLE) as $property) {
            if ($this->looksAlike($item, $paragraph, $property)) continue;
            $used = array_values(array_unique($evidence->usedValues($item, $property) ?? array()));
            if (1 !== count($used) || ! $this->isConstant($item, $property, (string) $used[0])) return null;
            $styles[$property] = $used[0];
        }
        return $styles;
    }

    /**
     * Whether the item draws its marker with the paragraph's value: at the
     * captured widths, and between them and on every device because the item
     * inherits what the paragraph states from an ancestor that states the same.
     */
    private function looksAlike(DOMElement $item, DOMElement $paragraph, string $property): bool
    {
        $evidence = $this->session->boxTreeWrapperEvidence();
        $used = $evidence->usedValues($item, $property);
        if (null === $used || $used !== $evidence->usedValues($paragraph, $property)) return false;
        $names = array_filter(array($property, self::STATABLE[$property] ?? ''));
        $own = $this->stated($paragraph, $names);
        if (array() === $own) return true;
        for ($ancestor = $item; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            $stated = $this->stated($ancestor, $names);
            if (array() !== $stated) return $own === $stated;
        }
        return false;
    }

    /**
     * Whether the item's value is the same on every device and at every
     * width: the nearest element that states it does so in one inline value
     * for all devices, which no important rule beats, or in one plain rule
     * value. Where nothing states it, it is the initial one.
     */
    private function isConstant(DOMElement $item, string $property, string $used): bool
    {
        $shorthand = self::STATABLE[$property];
        $names = array_filter(array($property, $shorthand));
        for ($element = $item; $element instanceof DOMElement; $element = $element->parentNode) {
            if (array() === $this->stated($element, $names)) continue;
            $rules = $this->declared($element, $names);
            $values = array_merge($rules[$property] ?? array(), '' === $shorthand ? array() : ($rules[$shorthand] ?? array()));
            $inline = array();
            foreach ($this->inlineStyles($element) as $style) {
                if ('' !== $shorthand && isset($style[$shorthand])) return false;
                $inline[] = $style[$property] ?? null;
            }
            if (array(null) !== array_values(array_unique($inline))) {
                return 1 === count(array_unique($inline)) && 1 !== preg_match(self::RELATIVE, (string) $inline[0]) && array() === preg_grep('/!\s*important/i', $values);
            }
            if (array() !== $values) {
                return isset($rules[$property]) && ! isset($rules[$shorthand]) && 1 === count(array_unique($values)) && 1 !== preg_match(self::RELATIVE, (string) reset($values));
            }
        }
        return in_array(array($property, $used), array(array('font-weight', '400'), array('font-style', 'normal')), true);
    }

    /**
     * Every value the rules and the inline style each device has state for the
     * properties; none where all of them only pass on the parent's. A property
     * every device states inline is no rule's, unless one is important.
     *
     * @param array<int, string> $properties
     * @return list<string>
     */
    private function stated(DOMElement $element, array $properties): array
    {
        $values = array();
        $styles = $this->inlineStyles($element);
        foreach ($this->declared($element, $properties) as $property => $declared) {
            foreach (array_unique($declared) as $value) $values[] = $property . ' ' . $value;
        }
        sort($values);
        $own = array_filter($styles, static fn (array $style): bool => isset($style[(string) reset($properties)]));
        if (count($own) === count($styles) && array() === preg_grep('/!\s*important/i', $values)) $values = array();
        foreach ($styles as $device => $style) {
            foreach ($properties as $property) if (isset($style[$property])) $values[] = $device . ':' . $property . ' ' . $style[$property];
        }
        return array() === preg_grep('/ (?:inherit|unset)$/i', $values, PREG_GREP_INVERT) ? array() : $values;
    }

    /** @return array<string, array<string, string>> The inline declarations of each device, the page's own first. */
    private function inlineStyles(DOMElement $element): array
    {
        $devices = $element->hasAttribute(CaptureEvidence::DEVICE_INLINE) ? json_decode($element->getAttribute(CaptureEvidence::DEVICE_INLINE), true) : array();
        return array_map(static fn (mixed $style): array => SourceDeclarations::parse(is_string($style) ? $style : ''), array('' => SourceDom::attr($element, 'style')) + (is_array($devices) ? $devices : array()));
    }

    /**
     * @param array<int, string> $properties
     * @return array<string, list<string>>
     */
    private function declared(DOMElement $element, array $properties): array
    {
        return $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array_values($properties));
    }
}
