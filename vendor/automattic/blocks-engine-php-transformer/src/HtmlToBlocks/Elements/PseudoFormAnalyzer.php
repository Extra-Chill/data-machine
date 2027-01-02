<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/** Identifies bounded non-form containers that behave as forms. */
final class PseudoFormAnalyzer
{
    public function __construct(
        private readonly FormControlMetadataBuilder $formControlMetadataBuilder
    ) {
    }

    public function isPseudoForm(DOMElement $element): bool
    {
        if ( 'form' === strtolower($element->tagName) ) {
            return false;
        }

        // A real form owns its entire subtree and must emit the finding once.
        if ( FormControlClassifier::hasFormAncestor($element) || 0 < $element->getElementsByTagName('form')->length ) {
            return false;
        }

        if ( $this->containsChoiceOnlyControls($element) ) {
            return false;
        }

        if ( $this->containsUnrelatedLandmark($element) || ! $this->pairsDataEntryWithSubmit($element) ) {
            return false;
        }

        // Select the tightest coherent container rather than a surrounding shell.
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement
                && ! FormControlClassifier::isControlElement($descendant)
                && $this->pairsDataEntryWithSubmit($descendant) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * A pseudo-form a form provider could host. A group with no submission
     * target whose fields are all unnamed carries nothing a submission could
     * send: a script reads the fields directly, as an amount box beside an
     * "Add" button does. Without a messaging field (email, phone or a message)
     * nothing marks it as a form either, so its readable blocks stand alone.
     */
    public function isProviderPseudoForm(DOMElement $element): bool
    {
        if ( ! $this->isPseudoForm($element) ) {
            return false;
        }
        foreach ( array( 'action', 'method', 'data-action' ) as $attribute ) {
            if ( '' !== trim(SourceDom::attr($element, $attribute)) ) {
                return true;
            }
        }
        foreach ( FormControlClassifier::controlElements($element) as $control ) {
            if ( FormControlClassifier::isPseudoFormDataEntryControl($control)
                && ( '' !== trim(SourceDom::attr($control, 'name'))
                    || 'textarea' === strtolower($control->tagName)
                    || in_array(FormControlClassifier::controlType($control), array( 'email', 'tel' ), true) ) ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function boundaryMetadata(DOMElement $element): array
    {
        $rejectedAncestors = array();
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement && count($rejectedAncestors) < 4; $ancestor = $ancestor->parentNode ) {
            if ( ! $this->containsUnrelatedLandmark($ancestor) && ! $this->pairsDataEntryWithSubmit($ancestor) ) {
                continue;
            }
            $rejectedAncestors[] = array(
                'selector' => SourceDom::elementSelector($ancestor),
                'reason'   => $this->containsUnrelatedLandmark($ancestor) ? 'contains_unrelated_landmark' : 'contains_nested_coherent_form',
            );
        }

        return array(
            'schema'             => 'generic/form-boundary/v1',
            'selector'           => SourceDom::elementSelector($element),
            'selection_basis'    => array( 'local_controls', 'associated_label', 'submit_semantics' ),
            'rejected_ancestors' => $rejectedAncestors,
        );
    }

    public function hasStandaloneSearchSignal(DOMElement $element, DOMElement $input): bool
    {
        if ( 'search' === FormControlClassifier::controlType($input) || 'search' === SourceDom::role($element) ) {
            return true;
        }

        $haystack = strtolower(implode(' ', array(
            SourceDom::attr($element, 'aria-label'),
            SourceDom::attr($element, 'id'),
            SourceDom::attr($element, 'class'),
            SourceDom::attr($input, 'aria-label'),
            SourceDom::attr($input, 'id'),
            SourceDom::attr($input, 'class'),
            SourceDom::attr($input, 'name'),
            SourceDom::attr($input, 'placeholder'),
        )));

        return str_contains($haystack, 'search');
    }

    /**
     * The one closing button that submits a script-submitted contact group
     * whose caption carries no submit word, or null when the group has an
     * explicit submit control or is not a pseudo-form.
     */
    public function implicitSubmitControl(DOMElement $element): ?DOMElement
    {
        return $this->isPseudoForm($element) ? $this->scanDataEntry($element)[1] : null;
    }

    private function pairsDataEntryWithSubmit(DOMElement $element): bool
    {
        return $this->scanDataEntry($element)[0];
    }

    /** @return array{0: bool, 1: ?DOMElement} Whether entry pairs with a submit, and the implicit submit. */
    private function scanDataEntry(DOMElement $element): array
    {
        $hasDataEntry = false;
        $hasFieldLabel = false;
        $hasSubmit = false;
        $hasActionControl = false;
        $actionControls = 0;
        $actionControl = null;
        $labelledFields = 0;
        $hasMessagingField = false;
        $fieldFollowsAction = false;
        $hasContainerAction = '' !== trim(SourceDom::attr($element, 'action')) || '' !== trim(SourceDom::attr($element, 'method')) || '' !== trim(SourceDom::attr($element, 'data-action'));

        foreach ( FormControlClassifier::controlElements($element) as $control ) {
            // A `form=` control submits with the real form it names, which
            // owns the binding; it never makes its wrapper a second form (#7204).
            if ( self::submitsWithNamedForm($control) ) {
                continue;
            }
            // A dropdown button chooses a value; it never closes the group.
            if ( 'combobox' === SourceDom::role($control) && FormControlClassifier::isNativeButton($control) ) {
                $fieldFollowsAction = $fieldFollowsAction || 0 < $actionControls;
                continue;
            }
            if ( FormControlClassifier::isPseudoFormDataEntryControl($control) && ! $this->hasStandaloneSearchSignal($element, $control) ) {
                $hasDataEntry = true;
                $fieldFollowsAction = $fieldFollowsAction || 0 < $actionControls;
                $labelled = '' !== trim($this->formControlMetadataBuilder->label($control)) || '' !== trim(SourceDom::attr($control, 'aria-label')) || '' !== trim(SourceDom::attr($control, 'name'));
                $hasFieldLabel = $hasFieldLabel || $labelled;
                $labelledFields += $labelled ? 1 : 0;
                $hasMessagingField = $hasMessagingField || 'textarea' === strtolower($control->tagName) || in_array(FormControlClassifier::controlType($control), array( 'email', 'tel' ), true);
            } elseif ( 'button' === strtolower($control->tagName) || ( 'input' === strtolower($control->tagName) && ! in_array(FormControlClassifier::controlType($control), array( 'reset', 'button' ), true) ) ) {
                $hasActionControl = true;
                ++$actionControls;
                $actionControl = $control;
                $hasSubmit = $hasSubmit || FormControlClassifier::isPseudoFormSubmitControl($control);
            }

            if ( $hasDataEntry && $hasFieldLabel && ( $hasSubmit || ( $hasContainerAction && $hasActionControl ) ) ) {
                return array( true, null );
            }
        }

        // A script-submitted contact group: several labelled fields, one of
        // them a messaging field (message, email or phone), then one closing
        // action button whose caption carries no submit word ("Contact", a
        // brand name). Its only action is the submission, whatever it is called.
        $implicit = $hasMessagingField && 2 <= $labelledFields && 1 === $actionControls && ! $fieldFollowsAction;

        return $implicit ? array( true, $actionControl ) : array( false, null );
    }

    private static function submitsWithNamedForm(DOMElement $control): bool
    {
        $id = trim(SourceDom::attr($control, 'form'));
        $form = '' !== $id ? $control->ownerDocument?->getElementById($id) : null;

        return $form instanceof DOMElement && 'form' === strtolower($form->tagName);
    }

    /**
     * A group of only choice controls (radio, checkbox, select) and `type=button`
     * actions has no free-text entry and no submission target: it is a client-side
     * list control such as a sort or filter panel, not a form a provider can host.
     */
    private function containsChoiceOnlyControls(DOMElement $element): bool
    {
        $hasControl = false;
        foreach ( FormControlClassifier::controlElements($element) as $control ) {
            $hasControl = true;
            $tag = strtolower($control->tagName);
            $type = FormControlClassifier::controlType($control);
            $isChoice = 'select' === $tag || ( 'input' === $tag && in_array($type, array( 'radio', 'checkbox', 'button' ), true) );
            $isButtonAction = 'button' === $tag && 'button' === strtolower(trim(SourceDom::attr($control, 'type')));
            if ( ! $isChoice && ! $isButtonAction ) {
                return false;
            }
        }

        return $hasControl;
    }

    private function containsUnrelatedLandmark(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($descendant->tagName);
            $role = strtolower(SourceDom::attr($descendant, 'role'));
            if ( in_array($tagName, array( 'article', 'nav', 'header', 'footer', 'main' ), true)
                || in_array($role, array( 'article', 'navigation', 'banner', 'contentinfo', 'main' ), true) ) {
                return true;
            }
        }

        return false;
    }
}
