<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * The one answer to "which source element labels this control". Form metadata
 * and the form presentation graph both read it, so the label whose text a
 * provider field carries is the same label whose styles it carries.
 */
final class FormControlLabel
{
    /** How far a control's own field wrapper may sit above it. */
    private const FIELD_WRAPPER_DEPTH = 4;

    public static function element(DOMElement $control): ?DOMElement
    {
        $labels = SourceDom::associatedLabels($control);
        if ( in_array(FormControlClassifier::controlType($control), array( 'checkbox', 'radio' ), true) ) {
            foreach ( $labels as $label ) {
                if ( SourceDom::elementContains($label, $control) ) {
                    return $label;
                }
            }
            // Without a wrapper, the trailing associated caption is the choice
            // text; an earlier label commonly supplies the field title.
            if ( 1 < count($labels) ) {
                return $labels[count($labels) - 1];
            }
        }
        $label = $labels[0] ?? null;
        if ( $label instanceof DOMElement ) {
            return self::fieldTitleBeforeWrappingLabel($control, $labels) ?? $label;
        }
        return self::capturedChoiceFieldLabel($control) ?? self::fieldWrapperLabel($control);
    }

    /**
     * The visible caption of a radio or checkbox that has no label element and
     * names itself by `aria-label`: the element beside it, within the wrappers
     * it owns alone, whose text is exactly that name. It labels no control in
     * the source; it is the text a provider's option replaces.
     */
    public static function unlabelledChoiceCaption(DOMElement $control): ?DOMElement
    {
        $name = self::collapsedText(SourceDom::attr($control, 'aria-label'));
        if ( '' === $name || ! in_array(FormControlClassifier::controlType($control), array( 'checkbox', 'radio' ), true) || null !== self::element($control) ) {
            return null;
        }
        $held = $control;
        for ( $depth = 0; $depth < self::FIELD_WRAPPER_DEPTH; ++$depth ) {
            $wrapper = $held->parentNode;
            if ( ! $wrapper instanceof DOMElement || in_array(strtolower($wrapper->tagName), array( 'form', 'fieldset', 'body', 'html' ), true)
                || 1 !== count(FormControlClassifier::controlElements($wrapper)) ) {
                return null;
            }
            foreach ( $wrapper->childNodes as $child ) {
                if ( $child instanceof DOMElement && ! $child->isSameNode($held) && $name === self::collapsedText($child->textContent) ) {
                    return $child;
                }
            }
            $held = $wrapper;
        }
        return null;
    }

    private static function collapsedText(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * A field whose only label wraps the control as its click target (a file
     * drop zone's "Add a file") is named by an unassociated title label that
     * precedes it in a wrapper the control owns alone.
     *
     * @param list<DOMElement> $labels Labels associated with the control.
     */
    private static function fieldTitleBeforeWrappingLabel(DOMElement $control, array $labels): ?DOMElement
    {
        if ( 1 !== count($labels) || ! SourceDom::elementContains($labels[0], $control) ) {
            return null;
        }
        $wrapping = $labels[0];
        $depth = 0;
        for ( $wrapper = $wrapping->parentNode; $wrapper instanceof DOMElement && $depth < self::FIELD_WRAPPER_DEPTH; $wrapper = $wrapper->parentNode, ++$depth ) {
            if ( in_array(strtolower($wrapper->tagName), array( 'form', 'fieldset', 'body', 'html' ), true) ) {
                return null;
            }
            $controls = FormControlClassifier::controlElements($wrapper);
            if ( 1 !== count($controls) || ! $controls[0]->isSameNode($control) ) {
                return null;
            }
            // Labels arrive in document order, so only titles before the wrapping label qualify.
            foreach ( $wrapper->getElementsByTagName('label') as $title ) {
                if ( ! $title instanceof DOMElement || $title->isSameNode($wrapping) ) {
                    break;
                }
                $targetId = SourceDom::attr($title, 'for');
                if ( ('' === $targetId || null === $title->ownerDocument->getElementById($targetId)) && '' !== trim($title->textContent) ) {
                    return $title;
                }
            }
        }

        return null;
    }

    /** The captured choice field's four direct siblings supply one bounded positional label. */
    private static function capturedChoiceFieldLabel(DOMElement $control): ?DOMElement
    {
        $field = $control->parentNode;
        $label = $control->previousElementSibling;
        $panel = $control->nextElementSibling;
        if ( 'button' !== strtolower($control->tagName)
            || ! $field instanceof DOMElement || 'div' !== strtolower($field->tagName)
            || 4 !== $field->childElementCount || ! $label instanceof DOMElement
            || 'label' !== strtolower($label->tagName) || $field->firstElementChild !== $label
            || '' !== SourceDom::attr($label, 'for')
            || ! $panel instanceof DOMElement
            || ! $panel->nextElementSibling instanceof DOMElement
            || $field->lastElementChild !== $panel->nextElementSibling
            || null === FormControlClassifier::sourceSelectAfterCapturedPanel($panel) ) {
            return null;
        }

        // An explicit aria reference to a different element wins over position.
        $labelledBy = trim(SourceDom::attr($control, 'aria-labelledby'));
        if ( '' !== $labelledBy && $labelledBy !== SourceDom::attr($label, 'id') ) {
            return null;
        }

        return $label;
    }

    /**
     * The elements an uncaptioned fieldset names itself by through
     * `aria-labelledby`, when that name belongs to one question: every control
     * it holds is a checkbox, or a radio of one name. A fieldset around mixed
     * controls is a section, so its heading stays copy of its own.
     *
     * @return list<DOMElement>
     */
    public static function choiceFieldsetCaptions(DOMElement $fieldset): array
    {
        if ( ! self::isPlainFieldset($fieldset) || null === self::choiceType($fieldset) ) {
            return array();
        }
        return self::labelledByElements($fieldset);
    }

    /** The legend that captions a control as the only field of its fieldset; buttons beside it (a stepper's) are no fields. */
    public static function soleFieldLegend(DOMElement $control): ?DOMElement
    {
        $fieldset = SourceDom::ancestorElement($control, 'fieldset');
        if ( null === $fieldset ) {
            return null;
        }
        foreach ( FormControlClassifier::controlElements($fieldset) as $field ) {
            if ( ! $field->isSameNode($control) && 'button' !== strtolower($field->tagName) ) {
                return null;
            }
        }
        foreach ( $fieldset->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'legend' === strtolower($child->tagName) ) {
                return array() === FormControlClassifier::controlElements($child) ? $child : null;
            }
        }
        return null;
    }

    /** The legend of a fieldset that holds only the choices of one question. */
    public static function choiceLegend(DOMElement $fieldset): ?DOMElement
    {
        if ( 'fieldset' !== strtolower($fieldset->tagName) || null === self::choiceType($fieldset) ) {
            return null;
        }
        foreach ( $fieldset->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'legend' === strtolower($child->tagName) ) {
                return '' !== trim($child->textContent) && array() === FormControlClassifier::controlElements($child) ? $child : null;
            }
        }
        return null;
    }

    /** A fieldset without a legend, a role of its own or attributes that change its controls. */
    public static function isPlainFieldset(DOMElement $element): bool
    {
        if ( 'fieldset' !== strtolower($element->tagName) || '' !== SourceDom::role($element) || $element->hasAttribute('disabled')
            || '' !== SourceDom::attr($element, 'name') || '' !== SourceDom::attr($element, 'form') ) {
            return false;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'legend' === strtolower($child->tagName) ) {
                return false;
            }
        }
        return true;
    }

    /** `radio` or `checkbox` when a group holds only the choices of one question. */
    public static function choiceType(DOMElement $group): ?string
    {
        $controls = FormControlClassifier::controlElements($group);
        if ( count($controls) < 2 ) {
            return null;
        }
        $type = FormControlClassifier::controlType($controls[0]);
        $name = SourceDom::attr($controls[0], 'name');
        if ( ! in_array($type, array( 'radio', 'checkbox' ), true) ) {
            return null;
        }
        foreach ( $controls as $control ) {
            // Radios exclude each other by name; checkboxes are independent, so
            // each choice may submit under a name of its own.
            if ( 'input' !== strtolower($control->tagName) || $type !== FormControlClassifier::controlType($control)
                || ( 'radio' === $type && ( '' === $name || $name !== SourceDom::attr($control, 'name') ) ) ) {
                return null;
            }
        }
        return $type;
    }

    /**
     * The elements an `aria-labelledby` resolves to, in reference order. A page
     * can hold several copies of one form with the same ids, so the copy in the
     * element's own form is the one it names.
     *
     * @return list<DOMElement>
     */
    public static function labelledByElements(DOMElement $element): array
    {
        $ids = array_filter(SourceDom::tokens(SourceDom::attr($element, 'aria-labelledby')), static fn (string $id): bool => '' !== $id);
        if ( array() === $ids ) {
            return array();
        }
        $owned = array();
        foreach ( SourceDom::ancestorElement($element, 'form')?->getElementsByTagName('*') ?? array() as $candidate ) {
            if ( $candidate instanceof DOMElement && $candidate->hasAttribute('id') ) {
                $owned[$candidate->getAttribute('id')] ??= $candidate;
            }
        }
        $targets = array();
        foreach ( $ids as $id ) {
            $target = $owned[$id] ?? $element->ownerDocument?->getElementById($id);
            if ( $target instanceof DOMElement ) {
                $targets[] = $target;
            }
        }
        return $targets;
    }

    /** An unassociated caption immediately preceding one same-name radio or checkbox group. */
    public static function choiceGroupLabel(DOMElement $group): ?DOMElement
    {
        $label = $group->previousElementSibling;
        if ( ! $label instanceof DOMElement || 'label' !== strtolower($label->tagName)
            || '' !== SourceDom::attr($label, 'for') || array() !== FormControlClassifier::controlElements($label) ) {
            return null;
        }
        $controls = FormControlClassifier::controlElements($group);
        if ( count($controls) < 2 ) return null;
        $name = SourceDom::attr($controls[0], 'name');
        $type = FormControlClassifier::controlType($controls[0]);
        if ( '' === $name || ! in_array($type, array( 'radio', 'checkbox' ), true) ) return null;
        foreach ( $controls as $control ) {
            if ( 'input' !== strtolower($control->tagName) || $type !== FormControlClassifier::controlType($control)
                || $name !== SourceDom::attr($control, 'name') ) return null;
        }
        return $label;
    }

    /**
     * Markup rendered by a client framework routinely states the association
     * by position alone: one label and one control inside the same field
     * wrapper, with no `for`, or with a `for` that names no element (matching
     * is case-sensitive), or targets a non-authored control. That is the only
     * authored association the source makes, so read it instead of reporting
     * the control as unlabelled. A `for` resolving to an authored element wins.
     */
    private static function fieldWrapperLabel(DOMElement $control): ?DOMElement
    {
        $depth = 0;
        for ( $wrapper = $control->parentNode; $wrapper instanceof DOMElement && $depth < self::FIELD_WRAPPER_DEPTH; $wrapper = $wrapper->parentNode, ++$depth ) {
            if ( in_array(strtolower($wrapper->tagName), array( 'form', 'fieldset', 'body', 'html' ), true) ) {
                return null;
            }

            $controls = FormControlClassifier::controlElements($wrapper);
            // Preserve positional labels on captured button-backed fields. Only
            // a native fillable target can ignore sibling action triggers.
            if ( in_array(strtolower($control->tagName), array('input', 'select', 'textarea'), true)
                && ! in_array(FormControlClassifier::controlType($control), array('button', 'submit', 'reset', 'image', 'hidden'), true) ) {
                $controls = array_values(array_filter($controls, static fn (DOMElement $candidate): bool =>
                (in_array(strtolower($candidate->tagName), array('input', 'select', 'textarea'), true)
                    && ! in_array(FormControlClassifier::controlType($candidate), array('button', 'submit', 'reset', 'image', 'hidden'), true))
                    || 'combobox' === SourceDom::role($candidate)
                ));
            }
            // A wrapper shared with another control cannot say which one a label belongs to.
            if ( 1 !== count($controls) || ! $controls[0]->isSameNode($control) ) {
                return null;
            }

            $labels = array();
            foreach ( $wrapper->getElementsByTagName('label') as $label ) {
                if ( $label instanceof DOMElement ) {
                    $targetId = SourceDom::attr($label, 'for');
                    $target = '' !== $targetId ? $label->ownerDocument->getElementById($targetId) : null;
                    if ( null === $target || (FormControlClassifier::isControlElement($target) && FormControlClassifier::isNonAuthoredControl($target)) ) {
                        $labels[] = $label;
                    }
                }
            }
            if ( 1 === count($labels) ) {
                return $labels[0];
            }
        }

        return null;
    }
}
