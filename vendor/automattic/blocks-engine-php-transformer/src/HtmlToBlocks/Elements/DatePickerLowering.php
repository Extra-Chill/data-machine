<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Turns a scripted date picker in a form into a native date input.
 *
 * The source draws a button that opens a calendar, and a script writes the
 * chosen day into a read-only text input. Without that script the calendar is
 * a still picture of one month and the input cannot be filled. A date input
 * has a calendar of its own, so the button and the captured one are removed.
 */
final class DatePickerLowering
{
    /** What kept visitors from typing into the script's input. */
    private const SCRIPT_ONLY_ATTRIBUTES = array( 'readonly', 'aria-readonly', 'aria-hidden', 'tabindex', 'inputmode' );

    public static function lower(DOMElement $body): void
    {
        foreach ( iterator_to_array($body->getElementsByTagName('input')) as $input ) {
            $panel = $input->previousElementSibling;
            $trigger = $panel?->previousElementSibling;
            if ( ! $panel instanceof DOMElement || ! $trigger instanceof DOMElement || ! self::holdsPickedDate($input)
                || ! self::isTrigger($trigger) || ! FormControlClassifier::isCapturedPickerPanel($panel) || ! self::showsMonth($panel) ) {
                continue;
            }
            $trigger->remove();
            $panel->remove();
            foreach ( self::SCRIPT_ONLY_ATTRIBUTES as $attribute ) {
                $input->removeAttribute($attribute);
            }
            $input->setAttribute('type', 'date');
            // Captured state is only read when it names the control's own type.
            $state = json_decode($input->getAttribute(CaptureEvidence::NATIVE_CONTROL_STATE), true);
            if ( is_array($state) && isset($state['type']) ) {
                $state['type'] = 'date';
                $input->setAttribute(CaptureEvidence::NATIVE_CONTROL_STATE, (string) json_encode($state));
            }
        }
    }

    /** A read-only text input that is empty or holds a value a date input can keep. */
    private static function holdsPickedDate(DOMElement $input): bool
    {
        return $input->hasAttribute('readonly') && 'text' === FormControlClassifier::controlType($input)
            && 1 === preg_match('/^(?:\d{4}-\d{2}-\d{2})?$/D', trim($input->getAttribute('value')));
    }

    /** The button that opens a dialog, alone or in wrappers that hold nothing else. */
    private static function isTrigger(DOMElement $element): bool
    {
        while ( 'button' !== strtolower($element->tagName) ) {
            $child = $element->firstElementChild;
            if ( null === $child || 1 !== $element->childElementCount || trim($element->textContent) !== trim($child->textContent) ) {
                return false;
            }
            $element = $child;
        }

        return 'dialog' === strtolower(trim($element->getAttribute('aria-haspopup')));
    }

    /** A grid that picks one day: its cells are day numbers and cover a whole month. */
    private static function showsMonth(DOMElement $panel): bool
    {
        $days = array();
        foreach ( $panel->getElementsByTagName('*') as $element ) {
            if ( 'true' === strtolower(trim($element->getAttribute('aria-multiselectable'))) ) {
                return false;
            }
            $text = trim($element->textContent);
            if ( 'gridcell' !== SourceDom::role($element) || '' === $text ) {
                continue;
            }
            if ( 1 !== preg_match('/^(?:0?[1-9]|[12]\d|3[01])$/D', $text) ) {
                return false;
            }
            $days[(int) $text] = true;
        }

        return array() === array_diff(range(1, 28), array_keys($days));
    }
}
