<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormBuildScope;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NativeControlState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMDocument;
use DOMElement;
use WeakMap;

final class FormControlClassifier
{
    /**
     * Native elements that participate in form control semantics.
     *
     * @var array<int, string>
     */
    public const CONTROL_TAGS = array( 'button', 'input', 'select', 'textarea' );

    /**
     * Controls that collect user-entered values rather than only submitting or
     * carrying hidden/runtime state.
     *
     * @var array<int, string>
     */
    public const DATA_ENTRY_TAGS = array( 'input', 'select', 'textarea' );

    /** @var WeakMap<DOMDocument, true>|null */
    private static ?WeakMap $wholeDocuments = null;

    private static int $controlScanVisits = 0;

    /**
     * Elements {@see self::controlElements()} has visited since process
     * start; observable for tests. Form conversion must keep this linear in
     * the form's size, not grow with controls times descendants (#6707).
     */
    public static function controlScanVisits(): int
    {
        return self::$controlScanVisits;
    }

    /**
     * The external label host emitted independently from its control: a label
     * that names a control by `for`, or a group by its id in `aria-labelledby`.
     * An empty label whose `for` names no element of its whole document
     * associates nothing and carries no copy, so it is no host either.
     */
    public static function isExternalAssociatedLabel(DOMElement $element): bool
    {
        return 'label' === strtolower($element->tagName)
            && ('' !== $element->getAttribute('for') || self::namesLabelledElement($element))
            && array() === self::controlElements($element)
            && !(self::isDangling($element) && !self::hasContent($element));
    }

    /**
     * A label whose `for` names no element of its whole document, beside the
     * content it captions in its box (a field pairing the caption with a
     * static value): it associates nothing, so it is that content's caption
     * text, not an association host. A dangling label standing alone in its
     * box stays authored copy a form provider keeps, and a fragment keeps
     * every `for`, since its control may live outside the fragment.
     */
    public static function isDanglingCaptionLabel(DOMElement $element): bool
    {
        if ( !self::isExternalAssociatedLabel($element) || !self::isDangling($element) ) {
            return false;
        }
        $parent = $element->parentNode;
        foreach ( null !== $parent ? $parent->childNodes : array() as $sibling ) {
            if ( $sibling !== $element
                && ( $sibling instanceof DOMElement || ( XML_TEXT_NODE === $sibling->nodeType && '' !== trim((string) $sibling->textContent) ) ) ) {
                return true;
            }
        }

        return false;
    }

    /** Record that a parsed source holds a whole document, not a fragment of one. */
    public static function registerWholeDocument(DOMDocument $document): void
    {
        self::$wholeDocuments ??= new WeakMap();
        self::$wholeDocuments[$document] = true;
    }

    /** Whether the label's only association is a `for` that names no element of its whole document. */
    private static function isDangling(DOMElement $element): bool
    {
        $for = $element->getAttribute('for');
        $document = $element->ownerDocument;
        if ( '' === $for || null === $document || !isset(self::$wholeDocuments[$document]) || self::namesLabelledElement($element) ) {
            return false;
        }
        if ( self::indexedIdIsConnected($document, $for) || $document->getElementById($for) instanceof DOMElement ) {
            return false;
        }
        // Documents assembled node by node register no ids, so look the id
        // up with one XPath predicate rather than reading every id-bearing
        // element in PHP for each label (#6752).
        return true !== (new \DOMXPath($document))->evaluate('boolean(//*[@id = ' . SourceDom::xpathLiteral($for) . '])');
    }

    /** @var WeakMap<DOMDocument, array<string, string>>|null Node path of the first element per id, indexed once per document. */
    private static ?WeakMap $idIndexes = null;

    private static int $idIndexBuilds = 0;

    /**
     * Document id indexes {@see self::isDangling()} has built since process
     * start; observable for tests. A document is indexed once, not searched
     * once per label (#6752).
     */
    public static function idIndexBuilds(): int
    {
        return self::$idIndexBuilds;
    }

    /**
     * Whether the element at the path the document's id index recorded for
     * `$id` still carries it. The index is built once per document and may
     * go stale as conversion edits the DOM, so only a confirmed hit counts;
     * anything else falls through to the document lookups, which answer as
     * before. Paths, not elements, are kept so the index holds no node of
     * the document it is keyed by.
     */
    private static function indexedIdIsConnected(DOMDocument $document, string $id): bool
    {
        self::$idIndexes ??= new WeakMap();
        $xpath = new \DOMXPath($document);
        if ( ! isset(self::$idIndexes[$document]) ) {
            ++self::$idIndexBuilds;
            $index = array();
            foreach ( $xpath->query('//*[@id]') ?: array() as $candidate ) {
                if ( $candidate instanceof DOMElement ) {
                    $index[$candidate->getAttribute('id')] ??= (string) $candidate->getNodePath();
                }
            }
            self::$idIndexes[$document] = $index;
        }
        $path = self::$idIndexes[$document][$id] ?? '';
        $candidate = '' === $path ? null : ($xpath->query($path) ?: null)?->item(0);

        return $candidate instanceof DOMElement && $id === $candidate->getAttribute('id');
    }

    private static function hasContent(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement || ( XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent) ) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether another element in the document lists this element's id in `aria-labelledby`. */
    private static function namesLabelledElement(DOMElement $element): bool
    {
        $id = trim($element->getAttribute('id'));
        if ( '' === $id || null === $element->ownerDocument ) {
            return false;
        }
        $xpath = new \DOMXPath($element->ownerDocument);
        foreach ( $xpath->query('//*[@aria-labelledby]') ?: array() as $labelled ) {
            if ( $labelled instanceof DOMElement && $labelled !== $element
                && in_array($id, SourceDom::tokens($labelled->getAttribute('aria-labelledby')), true) ) {
                return true;
            }
        }

        return false;
    }

    public static function isControlElement(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), self::CONTROL_TAGS, true) || self::isSubmitLink($element) || self::isQuantityStepLink($element);
    }

    /**
     * Whether a link is the only way to send its form: it has no destination,
     * reads as a submit, and its form collects data but has no button. The
     * source submits it from script, which an import does not run.
     */
    public static function isSubmitLink(DOMElement $element): bool
    {
        if ( ! self::readsAsSubmitLink($element) ) {
            return false;
        }
        $form = self::owningForm($element);
        if ( null === $form ) {
            return false;
        }
        $collectsData = false;
        foreach ( self::CONTROL_TAGS as $tag ) {
            foreach ( $form->getElementsByTagName($tag) as $control ) {
                if ( self::isNativeButton($control) || 'image' === self::controlType($control) ) {
                    return false;
                }
                $collectsData = $collectsData || self::isDataEntryControl($control);
            }
        }
        if ( ! $collectsData ) {
            return false;
        }
        foreach ( $form->getElementsByTagName('a') as $link ) {
            if ( ! $link->isSameNode($element) && self::readsAsSubmitLink($link) ) {
                return false;
            }
        }

        return true;
    }

    private static function readsAsSubmitLink(DOMElement $element): bool
    {
        return 'a' === strtolower($element->tagName)
            && 1 === preg_match('/^(?:#|javascript:.*)?$/is', trim($element->getAttribute('href')))
            && ! self::isWidgetTrigger($element)
            && self::hasSubmitSemantics($element);
    }

    /**
     * Whether a link steps a quantity field: it has no destination, shows only
     * an icon or a sign, and stands directly beside the field with its
     * counterpart on the other side. The source changes the number from script.
     */
    public static function isQuantityStepLink(DOMElement $element): bool
    {
        if ( ! self::readsAsStepLink($element) || null === self::owningForm($element) ) {
            return false;
        }
        foreach ( array( array( $element->nextElementSibling, true ), array( $element->previousElementSibling, false ) ) as list($field, $forward) ) {
            if ( ! $field instanceof DOMElement || 'input' !== strtolower($field->tagName)
                || ! in_array(self::controlType($field), array( 'text', 'number', 'tel' ), true)
                || ! in_array(strtolower(trim($field->getAttribute('name'))), array( 'quantity', 'qty' ), true) ) {
                continue;
            }
            $counterpart = $forward ? $field->nextElementSibling : $field->previousElementSibling;
            if ( $counterpart instanceof DOMElement && self::readsAsStepLink($counterpart) ) {
                return true;
            }
        }

        return false;
    }

    private static function readsAsStepLink(DOMElement $element): bool
    {
        if ( 'a' !== strtolower($element->tagName)
            || 1 !== preg_match('/^(?:#|javascript:.*)?$/is', trim($element->getAttribute('href')))
            || self::isWidgetTrigger($element) ) {
            return false;
        }
        $text = trim($element->textContent);

        return '' === $text ? null !== $element->firstElementChild : 1 === preg_match('/^[+\x{FF0B}\x{2212}\x{2013}-]$/u', $text);
    }

    public static function controlType(DOMElement $control): string
    {
        $tagName = strtolower($control->tagName);
        if ( 'input' === $tagName ) {
            $type = strtolower(trim($control->hasAttribute('type') ? $control->getAttribute('type') : ''));
            return '' !== $type ? $type : 'text';
        }
        if ( 'button' === $tagName ) {
            $type = strtolower(trim($control->hasAttribute('type') ? $control->getAttribute('type') : ''));
            return '' !== $type ? $type : 'submit';
        }
        if (in_array($tagName, array('div', 'span'), true) && 'button' === SourceDom::role($control)) return 'button';
        if ( 'a' === $tagName && self::isSubmitLink($control) ) {
            return 'submit';
        }
        if ( 'a' === $tagName && self::isQuantityStepLink($control) ) {
            return 'button';
        }
        if ( 'select' === $tagName && $control->hasAttribute('multiple') ) {
            return 'select-multiple';
        }

        return $tagName;
    }

    public static function isNativeButton(DOMElement $control): bool
    {
        $tag = strtolower($control->tagName);
        return 'button' === $tag || ('input' === $tag && in_array(self::controlType($control), array( 'button', 'reset', 'submit' ), true));
    }

    public static function isDataEntryControl(DOMElement $control): bool
    {
        $tagName = strtolower($control->tagName);
        if ( in_array($tagName, array( 'select', 'textarea' ), true) ) {
            return true;
        }

        if ( 'input' !== $tagName ) {
            return false;
        }

        return ! self::isNativeButton($control) && ! in_array(self::controlType($control), array( 'image', 'hidden', 'file' ), true);
    }

    /**
     * @param list<DOMElement> $additionalControls Explicitly recognized non-native controls.
     * @return array<int, DOMElement>
     */
    public static function controlElements(DOMElement $form, array $additionalControls = array()): array
    {
        return FormBuildScope::remember($form, 'control_elements', $additionalControls, static fn (): array => self::scanControlElements($form, $additionalControls));
    }

    /**
     * @param list<DOMElement> $additionalControls
     * @return array<int, DOMElement>
     */
    private static function scanControlElements(DOMElement $form, array $additionalControls): array
    {
        $controls = array();
        $renderedForms = new \SplObjectStorage();
        foreach ( $form->getElementsByTagName('*') as $control ) {
            ++self::$controlScanVisits;
            if ( $control instanceof DOMElement && (self::isControlElement($control) || in_array($control, $additionalControls, true)) && ! self::isNonAuthoredControl($control, $renderedForms) ) {
                $controls[] = $control;
            }
        }

        return $controls;
    }

    /**
     * The shared control enumeration, with each control replaced by the element
     * that paints it. Layout and presentation describe these boxes; control
     * semantics stay on `controlElements()`, index for index.
     *
     * @param list<DOMElement> $additionalControls
     * @return array<int, DOMElement>
     */
    public static function presentedControlElements(DOMElement $form, array $additionalControls = array()): array
    {
        return array_map(self::presentingElement(...), self::controlElements($form, $additionalControls));
    }

    /**
     * The element that paints a native submit control.
     *
     * A site builder may move its native submit off-screen with inline styles
     * and paint an adjacent sibling carrying the same caption in its place (a
     * styled link with no destination). That sibling is the submit a visitor
     * sees and the box a provider button reproduces. Any other control, or an
     * ambiguous match, paints itself.
     */
    public static function presentingElement(DOMElement $control): DOMElement
    {
        $parent = $control->parentNode;
        if ( ! $parent instanceof DOMElement || ! in_array(self::controlType($control), array( 'submit', 'image' ), true) ) {
            return $control;
        }
        $declarations = array_column(CssRuleAnalyzer::declarations($control->getAttribute('style'), array( 'position', 'left', 'top' )), 'value', 'name');
        if ( ! CssValueInspector::isMovedOffscreenBox($declarations) ) {
            return $control;
        }
        $caption = self::normalizedCaption('input' === strtolower($control->tagName) ? ( '' !== trim($control->getAttribute('value')) ? $control->getAttribute('value') : $control->getAttribute('aria-label') ) : (string) $control->textContent);
        if ( '' === $caption ) {
            return $control;
        }
        $presenter = null;
        foreach ( $parent->childNodes as $sibling ) {
            if ( ! $sibling instanceof DOMElement || $sibling === $control || $sibling->hasAttribute('href') || self::isControlElement($sibling) || self::normalizedCaption((string) $sibling->textContent) !== $caption ) {
                continue;
            }
            foreach ( self::CONTROL_TAGS as $tag ) {
                if ( 0 < $sibling->getElementsByTagName($tag)->length ) {
                    continue 2;
                }
            }
            if ( null !== $presenter ) {
                return $control;
            }
            $presenter = $sibling;
        }

        return $presenter ?? $control;
    }

    private static function normalizedCaption(string $text): string
    {
        return strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
    }

    /**
     * Hidden honeypots, template scaffolding, and accessibility-hidden traps
     * are not authored fields. aria-hidden outside a native form is closed
     * overlay render state, not non-authorship.
     *
     * @param \SplObjectStorage<DOMElement, bool>|null $renderedForms Whether each form
     *   has a rendered field, shared by the checks of one enumeration.
     */
    public static function isNonAuthoredControl(DOMElement $control, ?\SplObjectStorage $renderedForms = null): bool
    {
        if ( false === ( NativeControlState::payload($control)['rendered'] ?? null )
            && self::hasRenderedFormPeer($control, $renderedForms ?? new \SplObjectStorage())
            && ! self::isConditionallyRevealedField($control) ) {
            return true;
        }
        if ( 'hidden' === self::controlType($control) ) {
            return true;
        }
        if ( 'none' === (SourceDeclarations::inline($control)['display'] ?? '') ) {
            return true;
        }
        if ( 'new-password' === strtolower(trim($control->getAttribute('autocomplete'))) ) {
            return true;
        }
        if ( self::isHoneypotControl($control) ) {
            return true;
        }
        if ( SourceDom::hasNonAuthoredAncestor($control) ) {
            return true;
        }
        $insideNativeForm = false;
        for ( $parent = $control->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( self::isTriggerOwnedCapturedPanel($parent) || self::isCapturedPickerPanel($parent) ) {
                return true;
            }
            if ( 'form' === strtolower($parent->tagName) ) {
                $insideNativeForm = true;
            }
            if ( ! $insideNativeForm && SourceDom::isAriaHidden($parent) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Non-rendering distinguishes decoys only beside another rendered field.
     * Submit buttons carry no captured native state and do not establish that
     * a form's fields rendered. Outside a form, keep the original exclusion.
     * The control is itself unrendered, so every such control of a form has
     * the same answer.
     *
     * @param \SplObjectStorage<DOMElement, bool> $renderedForms
     */
    private static function hasRenderedFormPeer(DOMElement $control, \SplObjectStorage $renderedForms): bool
    {
        for ( $form = $control->parentNode; $form instanceof DOMElement; $form = $form->parentNode ) {
            if ( 'form' !== strtolower($form->tagName) ) {
                continue;
            }
            if ( ! isset($renderedForms[$form]) ) {
                $renderedForms[$form] = self::hasRenderedField($form);
            }

            return $renderedForms[$form];
        }

        return true;
    }

    private static function hasRenderedField(DOMElement $form): bool
    {
        foreach ( $form->getElementsByTagName('*') as $field ) {
            ++self::$controlScanVisits;
            if ( $field instanceof DOMElement
                && in_array(strtolower($field->tagName), self::DATA_ENTRY_TAGS, true)
                && false !== ( NativeControlState::payload($field)['rendered'] ?? null ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A captioned field under a wrapper the HTML `hidden` attribute marks as
     * not yet relevant is a conditional reveal (an "Other" amount shown by a
     * choice): capture saw it unrendered because of that authored state, not
     * because it is a decoy. An uncaptioned input under the same wrapper keeps
     * the decoy reading.
     */
    private static function isConditionallyRevealedField(DOMElement $control): bool
    {
        $hidden = false;
        for ( $parent = $control->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( 'form' === strtolower($parent->tagName) ) {
                break;
            }
            $hidden = $hidden || $parent->hasAttribute('hidden');
        }
        if ( ! $hidden || ! $parent instanceof DOMElement ) {
            return false;
        }
        foreach ( SourceDom::associatedLabels($control) as $label ) {
            if ( '' !== trim($label->textContent ?? '') ) {
                return true;
            }
        }

        return false;
    }

    /**
     * An untabbable free-text field is a trap when aria-hidden on itself or on
     * an ancestor inside its form, or invisible and non-interactive on itself
     * or its immediate field container.
     * Choice and select value carriers share those attributes beside their
     * visible widget, so only free-text entry qualifies. The read-only input
     * right after a captured picker panel carries that picker's value.
     */
    private static function isUnreachableTextTrap(DOMElement $control): bool
    {
        if ( ! is_numeric(trim($control->getAttribute('tabindex')))
            || 0 <= (int) trim($control->getAttribute('tabindex')) ) {
            return false;
        }
        $tag = strtolower($control->tagName);

        if ( 'textarea' !== $tag && ( 'input' !== $tag
            || ! in_array(self::controlType($control), array( 'text', 'email', 'url', 'tel', 'search', 'number' ), true) ) ) {
            return false;
        }
        $panel = $control->hasAttribute('readonly') ? $control->previousElementSibling : null;
        if ( $panel instanceof DOMElement && self::isCapturedPickerPanel($panel) ) {
            return false;
        }
        if ( SourceDom::isAriaHidden($control)
            || null !== self::ariaHiddenFormAncestor($control) ) {
            return true;
        }
        foreach ( array( $control, $control->parentNode ) as $element ) {
            if ( ! $element instanceof DOMElement
                || in_array(strtolower($element->tagName), array( 'form', 'fieldset', 'body', 'html' ), true) ) {
                continue;
            }
            $declarations = array_column(
                CssRuleAnalyzer::declarations($element->getAttribute('style'), array( 'opacity', 'pointer-events' )),
                'value',
                'name'
            );
            if ( '0' === CssValueInspector::comparable((string) ( $declarations['opacity'] ?? '' ))
                && 'none' === CssValueInspector::comparable((string) ( $declarations['pointer-events'] ?? '' )) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The outermost `aria-hidden="true"` ancestor between a control and its
     * native form, or null when the control sits outside a form or no
     * ancestor below the form is hidden from assistive technology.
     */
    private static function ariaHiddenFormAncestor(DOMElement $control): ?DOMElement
    {
        $hidden = null;
        for ( $parent = $control->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( 'form' === strtolower($parent->tagName) ) {
                return $hidden;
            }
            if ( SourceDom::isAriaHidden($parent) ) {
                $hidden = $parent;
            }
        }

        return null;
    }

    /**
     * A decoy field bots fill and no reader sees: `aria-hidden="true"`, out of
     * the tab order, and hidden or moved off-screen by inline style — all
     * three together on the control itself, or all three together on the label
     * that wraps it. A field carrying only some of the signals stays authored
     * except for an untabbable free-text trap that is aria-hidden or carries
     * invisible, non-interactive inline styling (see `isUnreachableTextTrap()`).
     * Form providers bring their own spam protection, so a honeypot is left out of form extraction entirely:
     * no field, and no unrepresented label text.
     */
    public static function isHoneypotControl(DOMElement $control): bool
    {
        return self::isUnreachableTextTrap($control) || self::hasHoneypotSignals($control) || null !== self::honeypotSignalLabel($control);
    }

    /**
     * A trap owns its associated/wrapping label and its immediate field
     * container's copy. A trap hidden by an aria-hidden ancestor inside its
     * form also owns every container up to and including that ancestor.
     * Never claim a form/group or a container shared with a real control,
     * and count raw controls here (authored enumeration has already dropped
     * the traps).
     *
     * @return array<int, DOMElement>
     */
    public static function honeypotCopyElements(DOMElement $form): array
    {
        $elements = array();
        foreach ( $form->getElementsByTagName('*') as $control ) {
            if ( ! $control instanceof DOMElement || ! self::isControlElement($control) || ! self::isHoneypotControl($control) ) {
                continue;
            }
            $label = FormControlLabel::element($control);
            if ( null !== $label ) {
                $elements[] = $label;
            }
            $hiddenAncestor = self::isUnreachableTextTrap($control) ? self::ariaHiddenFormAncestor($control) : null;
            for ( $container = $control->parentNode; $container instanceof DOMElement; $container = $container->parentNode ) {
                if ( in_array(strtolower($container->tagName), array( 'form', 'fieldset', 'body', 'html' ), true)
                    || self::holdsAuthoredControl($container) ) {
                    break;
                }
                if ( ! in_array($container, $elements, true) ) {
                    $elements[] = $container;
                }
                if ( null === $hiddenAncestor || $container === $hiddenAncestor ) {
                    break;
                }
            }
        }

        return $elements;
    }

    /** Whether a container holds a raw control that is not a honeypot. */
    private static function holdsAuthoredControl(DOMElement $container): bool
    {
        foreach ( $container->getElementsByTagName('*') as $element ) {
            if ( $element instanceof DOMElement && self::isControlElement($element) && ! self::isHoneypotControl($element) ) {
                return true;
            }
        }

        return false;
    }

    /** The control's wrapping label when that label, not the control, carries the honeypot signals. */
    private static function honeypotSignalLabel(DOMElement $control): ?DOMElement
    {
        for ( $parent = $control->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( 'label' === strtolower($parent->tagName) ) {
                return self::hasHoneypotSignals($parent) ? $parent : null;
            }
            if ( in_array(strtolower($parent->tagName), array( 'form', 'fieldset' ), true) ) {
                return null;
            }
        }

        return null;
    }

    /**
     * The three honeypot signals on one element: hidden from assistive
     * technology, removed from the tab order, and hidden or moved off-screen
     * by its inline style (`display:none`, `visibility:hidden`, or an
     * absolute box shifted 999px or further out by `left`/`top`).
     */
    private static function hasHoneypotSignals(DOMElement $element): bool
    {
        if ( ! SourceDom::isAriaHidden($element)
            || '-1' !== trim($element->getAttribute('tabindex')) ) {
            return false;
        }
        $declarations = array_column(
            CssRuleAnalyzer::declarations($element->getAttribute('style'), array( 'display', 'visibility', 'position', 'left', 'top' )),
            'value',
            'name'
        );

        return 'none' === CssValueInspector::comparable((string) ( $declarations['display'] ?? '' ))
            || 'hidden' === CssValueInspector::comparable((string) ( $declarations['visibility'] ?? '' ))
            || CssValueInspector::isMovedOffscreenBox($declarations);
    }

    /**
     * A capture-only popup is a hidden keyed listbox panel owned by its linked
     * visible trigger. Its descendants (a search box, option rows) are popup
     * chrome, so they leave provider control topology whether or not a hidden
     * native value carrier follows; the panel remains in the page replay.
     */
    public static function isTriggerOwnedCapturedPanel(DOMElement $panel): bool
    {
        $key = trim($panel->getAttribute(CaptureEvidence::LISTBOX_PANEL));
        if ( '' === $key || ! $panel->hasAttribute('hidden') ) {
            return false;
        }
        $trigger = $panel->previousElementSibling;

        return $trigger instanceof DOMElement && 'button' === strtolower($trigger->tagName)
            && $key === trim($trigger->getAttribute(CaptureEvidence::LISTBOX_TRIGGER))
            && ( 'combobox' === SourceDom::role($trigger)
                || 'listbox' === strtolower(trim($trigger->getAttribute('aria-haspopup')))
                || self::holdsListbox($panel) );
    }

    /** A trigger may state no popup role; the panel's own listbox states it. */
    private static function holdsListbox(DOMElement $panel): bool
    {
        foreach ( $panel->getElementsByTagName('*') as $element ) {
            if ( 'listbox' === SourceDom::role($element) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A hidden captured dialog inside a form that neither collects a value nor
     * submits, such as a date picker's calendar: its buttons operate the popup.
     * Its trigger is not consulted, because an unverified capture binding is
     * dropped from the trigger before conversion.
     */
    public static function isCapturedPickerPanel(DOMElement $panel): bool
    {
        if ( '' === trim($panel->getAttribute(CaptureEvidence::DIALOG_PANEL)) || ! $panel->hasAttribute('hidden')
            || null === self::owningForm($panel) ) {
            return false;
        }
        foreach ( $panel->getElementsByTagName('*') as $control ) {
            if ( self::isControlElement($control)
                && ( ! self::isNativeButton($control) || 'submit' === self::controlType($control) || self::hasSubmitSemantics($control) ) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The hidden native value carrier immediately following a trigger-owned
     * captured popup, when the source paired one with it.
     */
    public static function sourceSelectAfterCapturedPanel(DOMElement $panel): ?DOMElement
    {
        if ( ! self::isTriggerOwnedCapturedPanel($panel) ) {
            return null;
        }
        $select = $panel->nextElementSibling;
        if ( ! $select instanceof DOMElement || 'select' !== strtolower($select->tagName)
            || ( ! $select->hasAttribute('hidden')
                && ! ( SourceDom::isAriaHidden($select)
                    && '-1' === trim($select->getAttribute('tabindex')) ) )
            || 0 === $select->getElementsByTagName('option')->length ) {
            return null;
        }

        return $select;
    }

    public static function hasDataEntryControls(DOMElement $form): bool
    {
        foreach ( self::controlElements($form) as $control ) {
            if ( self::isDataEntryControl($control) ) {
                return true;
            }
        }

        return false;
    }

    public static function hasCapturedChoiceGroups(DOMElement $form): bool
    {
        foreach ( $form->getElementsByTagName('*') as $element ) {
            if ( $element instanceof DOMElement && 'true' === strtolower($element->getAttribute('data-blocks-engine-choice-group')) ) {
                return true;
            }
        }

        return false;
    }

    public static function hasFormAncestor(DOMElement $element): bool
    {
        return null !== SourceDom::ancestorElement($element, 'form');
    }

    /** Whether an element is a hidden input that no form contains or names as its owner. */
    public static function isFormlessHiddenInput(DOMElement $element): bool
    {
        return 'input' === strtolower($element->tagName) && 'hidden' === self::controlType($element)
            && ! $element->hasAttribute('form') && ! self::hasFormAncestor($element);
    }

    /**
     * Whether a degraded page can summarize the control as prose. Other
     * readable controls stay native inputs in the readable tree only.
     */
    public static function hasProseSummary(DOMElement $control): bool
    {
        $tagName = strtolower($control->tagName);
        if ( in_array($tagName, array( 'select', 'textarea' ), true) || self::isNativeButton($control) ) {
            return true;
        }

        return 'input' === $tagName && in_array(self::controlType($control), array( 'checkbox', 'email', 'number', 'password', 'radio', 'range', 'search', 'tel', 'text', 'url' ), true);
    }

    /** Whether every control in the form has a prose summary. */
    public static function controlsHaveProseSummaries(DOMElement $form): bool
    {
        foreach ( self::controlElements($form) as $control ) {
            if ( ! self::hasProseSummary($control) ) {
                return false;
            }
        }

        return true;
    }

    public static function isReadableControl(DOMElement $control): bool
    {
        // Formless controls lower straight onto the page, so they need a prose
        // summary. Form controls are gated by the form dispatcher instead.
        if ( ! self::hasFormAncestor($control) && ! self::hasProseSummary($control) ) {
            return false;
        }

        // Inside a form every control belongs to the readable tree, so a
        // provider can account for it by index; page lowering stays gated by
        // hasProseSummary().
        if ( self::hasFormAncestor($control) ) {
            return true;
        }

        $tagName = strtolower($control->tagName);
        if ( in_array($tagName, array( 'select', 'textarea' ), true) ) {
            return true;
        }

        return self::isNativeButton($control) || self::isDataEntryControl($control);
    }

    /**
     * @param (Closure(DOMElement): bool)|null $hasSoleActionControl Whole-form
     *        fact resolver from {@see self::soleActionControlMemo()}, so a
     *        caller classifying every control of one form asks it once.
     */
    public static function isSubmitLikeControl(DOMElement $control, ?Closure $hasSoleActionControl = null): bool
    {
        $tagName = strtolower($control->tagName);
        if ( 'button' !== $tagName && 'input' !== $tagName ) {
            return self::isSubmitLink($control);
        }

        $type = self::controlType($control);
        if ( in_array($type, array( 'submit', 'image' ), true) ) {
            return true;
        }
        if ( 'reset' === $type ) {
            return false;
        }

        // Data-entry inputs never become submit controls through labels alone.
        if ( 'input' === $tagName && 'button' !== $type ) {
            return false;
        }

        if ( self::hasSubmitSemantics($control) ) {
            return true;
        }

        // A popup or disclosure trigger (a country picker, a menu button)
        // operates a widget, so being the form's only button is no evidence
        // that it submits.
        if ( self::isWidgetTrigger($control) ) {
            return false;
        }
        $form = self::owningForm($control);

        return null !== $form && ( $hasSoleActionControl ?? self::hasSoleActionControl(...) )($form);
    }

    /**
     * A resolver for {@see self::hasSoleActionControl()} that computes the
     * fact once per form for as long as the caller holds it. Hold it only
     * across reads that do not change the form.
     *
     * @return Closure(DOMElement): bool
     */
    public static function soleActionControlMemo(): Closure
    {
        /** @var WeakMap<DOMElement, bool> $facts */
        $facts = new WeakMap();

        return static function (DOMElement $form) use ($facts): bool {
            return $facts[$form] ??= self::hasSoleActionControl($form);
        };
    }

    private static function isWidgetTrigger(DOMElement $control): bool
    {
        $popup = strtolower(trim($control->getAttribute('aria-haspopup')));

        return ( '' !== $popup && 'false' !== $popup )
            || $control->hasAttribute('aria-expanded')
            || $control->hasAttribute('aria-controls');
    }

    public static function hasSubmitSemantics(DOMElement $control): bool
    {
        // A control with an ARIA choice role selects state; a caption such as
        // "Subscribe & Save" on a purchase option is not submit intent.
        if ( self::hasAriaChoiceRole($control) ) {
            return false;
        }

        $values = array( $control->textContent ?? '' );
        foreach ( array( 'value', 'class', 'id', 'name', 'aria-label', 'data-hook', 'data-field-type', 'data-testid' ) as $attribute ) {
            $values[] = $control->hasAttribute($attribute) ? $control->getAttribute($attribute) : '';
        }
        $haystack = strtolower(implode(' ', $values));

        foreach ( array( 'submit', 'subscribe', 'sign up', 'sign-up', 'signup', 'send' ) as $needle ) {
            if ( str_contains($haystack, $needle) ) {
                return true;
            }
        }

        return false;
    }

    public static function isPseudoFormSubmitControl(DOMElement $control): bool
    {
        $type = self::controlType($control);
        if ( 'image' === $type ) {
            return true;
        }
        if ( 'submit' === $type ) {
            // HTML defaults a typeless button to submit. Outside a real form that
            // default is not form-submit evidence — add-to-cart and quantity
            // steppers must not become contact-form islands.
            if ( 'button' === strtolower($control->tagName) && ! $control->hasAttribute('type') && ! self::hasFormAncestor($control) ) {
                return self::hasSubmitSemantics($control);
            }

            return true;
        }

        return self::hasSubmitSemantics($control);
    }

    private static function hasAriaChoiceRole(DOMElement $control): bool
    {
        return in_array(SourceDom::role($control), array( 'radio', 'checkbox', 'switch', 'option', 'tab', 'menuitemradio', 'menuitemcheckbox' ), true);
    }

    public static function isPseudoFormDataEntryControl(DOMElement $control): bool
    {
        return self::isDataEntryControl($control) && 'search' !== self::controlType($control);
    }

    /**
     * A `<button>` a paragraph's RichText can carry inline instead of forcing
     * the whole paragraph to a `core/html` fallback: no real or pseudo form to
     * submit, no wired runtime behavior, and no nested interactive or media
     * content that would make an inline run unsafe or invalid.
     */
    public static function isInlineSafeButton(DOMElement $button, bool $allowDisabled = false): bool
    {
        if ( 'button' !== strtolower($button->tagName) ) {
            return false;
        }

        if ( self::hasFormAncestor($button) || self::isPseudoFormSubmitControl($button)
            || ( ! $allowDisabled && $button->hasAttribute('disabled') ) || self::hasNativeButtonActionAttribute($button) ) {
            return false;
        }

        if ( self::hasUnportedButtonBehavior($button) ) {
            return false;
        }

        foreach ( $button->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && in_array(strtolower($descendant->tagName), self::UNSAFE_INLINE_BUTTON_DESCENDANTS, true) ) {
                return false;
            }
        }

        return true;
    }

    /** Whether folding a wrapped button into its link would discard a native action. */
    public static function hasWrappedButtonAction(DOMElement $button): bool
    {
        $type = strtolower(trim($button->getAttribute('type')));
        if ( ! in_array($type, array( '', 'button' ), true) || ( '' === $type && self::hasFormAncestor($button) ) ) {
            return true;
        }

        // Disabled state and capture diagnostics are not actions. A button
        // that only supplies presentation can fold into its outer link, which
        // already owns navigation.
        return self::hasNativeButtonActionAttribute($button);
    }

    private static function hasNativeButtonActionAttribute(DOMElement $button): bool
    {
        foreach ( array( 'form', 'formaction', 'formenctype', 'formmethod', 'formnovalidate', 'formtarget', 'popovertarget', 'popovertargetaction', 'command', 'commandfor' ) as $attribute ) {
            if ( $button->hasAttribute($attribute) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether button behavior still needs preservation after capture. */
    public static function hasUnportedButtonBehavior(DOMElement $button): bool
    {
        if ( 'true' === $button->getAttribute(CaptureEvidence::INERT_CONTROL) ) {
            return false;
        }

        foreach ( array( 'aria-controls', 'aria-expanded', 'data-action', 'jsaction', 'onclick', 'onchange', 'onsubmit' ) as $attribute ) {
            if ( $button->hasAttribute($attribute) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a button only frames a picture and answers nobody: it has no
     * name, the keyboard skips it, and neither its markup nor the capture says
     * what a press does. A page's script may have used it for some pictures,
     * but nothing of that is left to press.
     */
    public static function isUnansweredPictureButton(DOMElement $button): bool
    {
        if ( 'button' !== strtolower($button->tagName) || '-1' !== trim($button->getAttribute('tabindex')) || $button->hasAttribute('role')
            || self::hasWrappedButtonAction($button) || self::hasUnportedButtonBehavior($button) || self::hasFormAncestor($button) ) {
            return false;
        }
        foreach ( array_merge(array( $button ), iterator_to_array($button->getElementsByTagName('*'), false)) as $node ) {
            if ( ! $node instanceof DOMElement ) {
                continue;
            }
            foreach ( array( 'aria-label', 'aria-labelledby', 'title', 'alt' ) as $name ) {
                if ( '' !== trim($node->getAttribute($name)) ) {
                    return false;
                }
            }
            if ( ! $node->isSameNode($button) && ( $node->hasAttribute('tabindex') || in_array(strtolower($node->tagName), array( 'a', 'button', 'input', 'select', 'textarea', 'video', 'audio', 'iframe', 'object', 'embed' ), true) ) ) {
                return false;
            }
            foreach ( $node->attributes as $attribute ) {
                if ( str_starts_with(strtolower($attribute->nodeName), 'on') ) {
                    return false;
                }
            }
        }
        for ( $node = $button; $node instanceof DOMElement; $node = $node->parentNode ) {
            foreach ( array( CaptureEvidence::DIALOG_TRIGGER, CaptureEvidence::DIALOG_CLOSE, CaptureEvidence::LISTBOX_TRIGGER, CaptureEvidence::COMPONENT_DISCLOSURE, CaptureEvidence::GALLERY, CaptureEvidence::GALLERY_DIRECTION, CaptureEvidence::GALLERY_INDEX, CaptureEvidence::SCROLL_DIRECTION, CaptureEvidence::COLLECTION_CATEGORY_CONTROL, CaptureEvidence::CHOICE_GROUP, CaptureEvidence::TRANSFORM_TOGGLE_TRIGGER, CaptureEvidence::FIELD_REVEAL_TRIGGER, CaptureEvidence::TABS, CaptureEvidence::ACTION ) as $evidence ) {
                if ( $node->hasAttribute($evidence) ) {
                    return false;
                }
            }
        }

        return '' === trim($button->textContent);
    }

    /**
     * Interactive or media descendants that cannot live inside inline RichText,
     * or that would nest interactive content invalidly inside a button.
     *
     * @var array<int, string>
     */
    private const UNSAFE_INLINE_BUTTON_DESCENDANTS = array(
        'a',
        'button',
        // Inline SVG is materialized as a RichText image by the caller;
        // unsupported SVG still fails that materialization's fallback gate.
        'canvas',
        'img',
        'picture',
        'video',
        'audio',
        'iframe',
        'object',
        'embed',
        'input',
        'select',
        'textarea',
        'form',
    );

    /** The nearest `<form>` ancestor that owns a control's submission. */
    private static function owningForm(DOMElement $control): ?DOMElement
    {
        for ( $parent = $control->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( 'form' === strtolower($parent->tagName) ) {
                return $parent;
            }
        }

        return null;
    }

    /** Whether the form's authored controls hold exactly one action control. */
    public static function hasSoleActionControl(DOMElement $form): bool
    {
        return self::hasSoleActionControlAmong(self::controlElements($form));
    }

    /** @param list<DOMElement> $controls A form's authored controls ({@see self::controlElements()}). */
    public static function hasSoleActionControlAmong(array $controls): bool
    {
        $actions = 0;
        foreach ( $controls as $candidate ) {
            $tagName = strtolower($candidate->tagName);
            $type = self::controlType($candidate);
            if ( 'reset' === $type || self::isQuantityStepLink($candidate) ) {
                continue;
            }
            if ( 'button' === $tagName || 'a' === $tagName || ( 'input' === $tagName && in_array($type, array( 'submit', 'image', 'button' ), true) ) ) {
                ++$actions;
                if ( 1 < $actions ) {
                    return false;
                }
            }
        }

        return 1 === $actions;
    }
}
