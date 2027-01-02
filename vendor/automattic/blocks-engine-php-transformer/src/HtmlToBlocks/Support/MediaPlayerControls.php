<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use DOMElement;

/** Recognizes a script-drawn set of playback controls by what it declares, never by class name. */
final class MediaPlayerControls
{
    /** Playback actions the browser's own media controls also offer. */
    private const NATIVE_ACTION = '/^(?:(?:toggle )?(?:play|pause|mute|unmute|sound|volume|full ?screen)|(?:play|pause) ?\/ ?(?:play|pause)|replay|(?:enter|exit) full ?screen)(?: (?:video|audio))?$/';

    /** Slider names whose function the browser's own media controls also offer. */
    private const NATIVE_SLIDER = '/^(?:(?:seek|progress|volume|time|playback)(?: (?:bar|slider|position|control|level))?|timeline|scrubber)$/';

    /** Elements a controls overlay may draw itself with. */
    private const DRAWING_TAGS = array('div', 'span', 'p', 'time', 'output', 'br', 'button', 'input', 'label', 'svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polygon', 'polyline', 'title', 'defs', 'clippath', 'use');

    /** A named group ("Video controls") holding a slider and a play, pause or mute button. */
    public static function isControlGroup(DOMElement $element): bool
    {
        if ('group' !== SourceDom::role($element)
            || 1 !== preg_match('/\b(?:video|audio|media|player) controls\b/', self::label($element))) {
            return false;
        }
        $hasRange = false;
        foreach ($element->getElementsByTagName('input') as $input) {
            $hasRange = $hasRange || 'range' === strtolower(trim(SourceDom::attr($input, 'type')));
        }
        if (! $hasRange) {
            return false;
        }
        foreach ($element->getElementsByTagName('button') as $button) {
            if (1 === preg_match('/\b(?:play|pause|mute|unmute)\b/i', SourceDom::attr($button, 'aria-label') . ' ' . $button->textContent)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether everything in a control group is playback the browser's own
     * controls replace: known actions, known sliders, a time readout and the
     * artwork that draws them. A link, a picture, wording, a caption or
     * quality menu, or a declared handler is a function or content that
     * dropping the group would lose.
     */
    public static function onlyNativePlayback(DOMElement $group): bool
    {
        foreach (array_merge(array($group), SourceDom::subtreeElements($group)) as $element) {
            $tag = strtolower($element->tagName);
            if (! in_array($tag, self::DRAWING_TAGS, true)) {
                return false;
            }
            foreach ($element->attributes as $attribute) {
                if (1 === preg_match('/^(?:on|data-wp-|data-action$|command|popovertarget|form)/i', $attribute->name)) {
                    return false;
                }
            }
            if ('button' === $tag && 1 !== preg_match(self::NATIVE_ACTION, self::label($element))) {
                return false;
            }
            if ('input' === $tag && ('range' !== strtolower(trim(SourceDom::attr($element, 'type'))) || 1 !== preg_match(self::NATIVE_SLIDER, self::label($element)))) {
                return false;
            }
            if ($element !== $group && 'button' !== $tag && in_array(SourceDom::role($element), array('button', 'link', 'menu', 'menuitem', 'checkbox', 'switch', 'combobox', 'listbox', 'tab'), true)) {
                return false;
            }
        }
        $xpath = new \DOMXPath($group->ownerDocument);
        foreach ($xpath->query('.//text()[normalize-space() != "" and not(ancestor::button)]', $group) ?: array() as $text) {
            if (1 !== preg_match('/^[-\d:.,s\/\s]+$/', (string) $text->nodeValue)) {
                return false;
            }
        }

        return true;
    }

    private static function label(DOMElement $element): string
    {
        $label = trim(SourceDom::attr($element, 'aria-label'));
        return strtolower(trim((string) preg_replace('/\s+/', ' ', '' !== $label ? $label : $element->textContent)));
    }
}
