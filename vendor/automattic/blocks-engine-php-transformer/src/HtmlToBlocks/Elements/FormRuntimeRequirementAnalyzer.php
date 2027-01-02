<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ListingControlsRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LinkUrlSanitizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Closure;
use DOMDocument;
use DOMElement;
use WeakMap;

/** Determines whether a form depends on behavior that native blocks cannot retain. */
final class FormRuntimeRequirementAnalyzer
{
    /** @var WeakMap<DOMDocument, array<string, true>>|null */
    private static ?WeakMap $sourceBehaviorForms = null;

    /** @var WeakMap<DOMDocument, array<string, bool>>|null */
    private static ?WeakMap $sourceToolForms = null;

    /** Retain behavior evidence removed by script extraction or URL sanitization. */
    public static function indexSourceBehavior(DOMDocument $document, string $sourceHtml): void
    {
        $forms = $document->getElementsByTagName('form');
        if ( 0 === $forms->length || '' === $sourceHtml ) {
            return;
        }
        $source = HtmlSerialization::parseDocument($sourceHtml);
        $sourceForms = $source->getElementsByTagName('form');
        $behavior = array();
        $tools = array();
        foreach ( $sourceForms as $index => $form ) {
            if ( self::isClientSideTool($form) ) {
                $tools[$index] = true;
            }
            if ( self::hasSourceBehavior($form) ) {
                $behavior[$index] = true;
            }
        }
        $paths = array();
        $toolPaths = array();
        foreach ( $forms as $index => $form ) {
            if ( $forms->length === $sourceForms->length ) {
                $toolPaths[(string) $form->getNodePath()] = isset($tools[$index]);
            }
            // If normalization changed the form count, do not guess which
            // remaining form owned the removed behavior.
            if ( isset($behavior[$index]) || (array() !== $behavior && $forms->length !== $sourceForms->length) ) {
                $paths[(string) $form->getNodePath()] = true;
            }
        }
        self::$sourceBehaviorForms ??= new WeakMap();
        self::$sourceBehaviorForms[$document] = $paths;
        self::$sourceToolForms ??= new WeakMap();
        self::$sourceToolForms[$document] = $toolPaths;
    }

    public static function releaseSourceBehavior(DOMDocument $document): void
    {
        if ( null !== self::$sourceBehaviorForms ) {
            unset(self::$sourceBehaviorForms[$document]);
        }
        if ( null !== self::$sourceToolForms ) {
            unset(self::$sourceToolForms[$document]);
        }
    }

    /**
     */
    public function __construct(
        private readonly RuntimeDomTargets $runtimeDomTargets
    ) {
    }

    public function requiresPreservation(DOMElement $form): bool
    {
        return 'client_side_tool' === self::formIntent($form)
            || 0 < $form->getElementsByTagName('script')->length
            || array() !== SourceDom::eventMetadata($form)
            || $this->hasSubmissionMetadata($form)
            || self::hasCommerceSubmissionSignal($form)
            || $this->hasRuntimeDomTargets($form);
    }

    private function hasSubmissionMetadata(DOMElement $form): bool
    {
        $action = trim(SourceDom::attr($form, 'action'));
        if ( '' !== $action && '#' !== $action ) {
            return true;
        }

        if ( '' === $action && '' !== trim(SourceDom::attr($form, 'method')) ) {
            return true;
        }

        foreach ( array( 'enctype', 'target' ) as $attribute ) {
            if ( '' !== trim(SourceDom::attr($form, $attribute)) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Forms made only of bounded choices keep their real controls as editable
     * blocks, whether or not they submit, because there is nothing to collect
     * that a contact provider could stand in for.
     */
    public static function collectsOnlyChoices(DOMElement $form): bool
    {
        return self::isChoiceOnlyIntent(self::formIntent($form));
    }

    /** Whether a {@see self::formIntent()} result names a form made only of bounded choices. */
    public static function isChoiceOnlyIntent(string $intent): bool
    {
        return in_array($intent, array( 'preference', 'choice_submission' ), true);
    }

    /**
     * An add-to-cart form whose visitor input is only bounded variant choices
     * (radios, checkboxes, selects) beside its submit. The choices belong to
     * the purchase, so the form stays native for a commerce runtime binding
     * instead of being frozen as raw HTML (#6442).
     */
    public static function collectsOnlyPurchaseChoices(DOMElement $form): bool
    {
        $soleActionControl = FormControlClassifier::soleActionControlMemo();

        return self::collectsOnlyPurchaseChoicesWithIntent($form, self::formIntent($form, $soleActionControl), $soleActionControl);
    }

    /**
     * {@see self::collectsOnlyPurchaseChoices()} for a form whose intent the
     * caller already classified.
     *
     * @param Closure(DOMElement): bool $soleActionControl From {@see FormControlClassifier::soleActionControlMemo()}.
     */
    public static function collectsOnlyPurchaseChoicesWithIntent(DOMElement $form, string $intent, Closure $soleActionControl): bool
    {
        if ( 'commerce_add_to_cart' !== $intent ) {
            return false;
        }
        $hasChoice = false;
        foreach ( self::intentControls($form) as $control ) {
            $tag = strtolower($control->tagName);
            $type = FormControlClassifier::controlType($control);
            if ( 'select' === $tag || ('input' === $tag && in_array($type, array( 'radio', 'checkbox' ), true)) ) {
                $hasChoice = true;
                continue;
            }
            if ( '' === trim(SourceDom::attr($control, 'role')) && FormControlClassifier::isSubmitLikeControl($control, $soleActionControl) ) {
                continue;
            }
            return false;
        }

        return $hasChoice;
    }

    /**
     * A script-driven form (no `action`) holding a quantity control (a
     * `quantity`/`qty` field, a number input or an ARIA spinbutton) and an
     * action named "add to cart" by its text or accessible name, in any
     * language of the commerce vocabulary and whatever its button type. Only
     * meaningful where the page declares the product it sells: such a purchase
     * form has no submit target to classify (#8035). A form that posts
     * somewhere keeps the intent of its declared target. An out-of-stock
     * product's purchase action is the same action, disabled and
     * named "out of stock" or "sold out" (#8056).
     */
    public static function holdsQuantityAndAddToCartAction(DOMElement $form): bool
    {
        if ( '' !== trim(SourceDom::attr($form, 'action')) ) return false;
        $quantity = false;
        $addToCart = false;
        foreach ( $form->getElementsByTagName('*') as $element ) {
            if ( SourceDom::hasNonAuthoredAncestor($element) ) continue;
            $disabled = $element->hasAttribute('disabled') || 'true' === strtolower(trim(SourceDom::attr($element, 'aria-disabled')));
            $tag = strtolower($element->tagName);
            $role = SourceDom::role($element);
            $type = FormControlClassifier::isControlElement($element) ? FormControlClassifier::controlType($element) : '';
            if ( ! $disabled && ('spinbutton' === $role
                || ('input' === $tag && ('number' === $type || in_array(strtolower(SourceDom::attr($element, 'name')), array( 'quantity', 'qty' ), true)))) ) {
                $quantity = true;
            }
            if ( ('button' === $tag && 'reset' !== $type) || ('input' === $tag && in_array($type, array( 'submit', 'button', 'image' ), true)) || 'button' === $role ) {
                $name = strtolower(implode(' ', array(
                    $element->textContent ?? '',
                    SourceDom::attr($element, 'value'),
                    SourceDom::attr($element, 'alt'),
                    SourceDom::attr($element, 'aria-label'),
                    SourceDom::attr($element, 'title'),
                )));
                $addToCart = $addToCart || ($disabled
                    ? 1 === preg_match('/(?:^|[^a-z0-9])(?:out[ _-]*of[ _-]*stock|sold[ _-]*out)(?:[^a-z0-9]|$)/', $name)
                    : CommerceStructureRecognizer::namesAddToCart($name));
            }
        }

        return $quantity && $addToCart;
    }

    /**
     * A region holding an enabled quantity control (as above) and a stated
     * sold-out state: an element whose whole text is "out of stock" or "sold
     * out". This is the purchase panel of an out-of-stock product that shows
     * its stock state in place of the add-to-cart action rather than as that
     * action disabled. Only meaningful where the page's single Product
     * declaration itself states the product is out of stock.
     */
    public static function holdsQuantityAndSoldOutState(DOMElement $region): bool
    {
        $quantity = false;
        $soldOut = false;
        foreach ( $region->getElementsByTagName('*') as $element ) {
            if ( SourceDom::hasNonAuthoredAncestor($element) ) continue;
            $tag = strtolower($element->tagName);
            if ( in_array($tag, array( 'script', 'style', 'template' ), true) ) continue;
            if ( ! $quantity && ! $element->hasAttribute('disabled') && 'true' !== strtolower(trim(SourceDom::attr($element, 'aria-disabled')))
                && ('spinbutton' === SourceDom::role($element)
                    || ('input' === $tag && ('number' === (FormControlClassifier::isControlElement($element) ? FormControlClassifier::controlType($element) : '')
                        || in_array(strtolower(SourceDom::attr($element, 'name')), array( 'quantity', 'qty' ), true)))) ) {
                $quantity = true;
            }
            if ( ! $soldOut ) {
                $text = strtolower(trim((string) preg_replace('/\s+/u', ' ', $element->textContent)));
                $soldOut = 1 === preg_match('/^(?:out[ _-]*of[ _-]*stock|sold[ _-]*out)[.!]?$/', $text);
            }
            if ( $quantity && $soldOut ) return true;
        }

        return false;
    }

    /**
     * A script-driven form (no `action`) whose single enabled action buys one
     * of its radio choices, each labelled only by a price ("$5.00"), with no
     * quantity: a variable product whose variations are the priced amounts,
     * such as a donation product's fixed amounts. Only meaningful where the
     * page declares the product it sells (#8056).
     */
    public static function holdsPricedChoicesAndSoleAction(DOMElement $form): bool
    {
        if ( '' !== trim(SourceDom::attr($form, 'action')) || count(self::pricedChoices($form)['choices']) < 2 ) return false;
        $actions = 0;
        foreach ( $form->getElementsByTagName('*') as $element ) {
            if ( SourceDom::hasNonAuthoredAncestor($element) ) continue;
            $tag = strtolower($element->tagName);
            $type = FormControlClassifier::isControlElement($element) ? FormControlClassifier::controlType($element) : '';
            if ( ('button' === $tag && 'reset' !== $type) || ('input' === $tag && in_array($type, array( 'submit', 'button', 'image' ), true)) || 'button' === SourceDom::role($element) ) {
                if ( $element->hasAttribute('disabled') || 'true' === strtolower(trim(SourceDom::attr($element, 'aria-disabled'))) ) return false;
                ++$actions;
            }
        }

        return 1 === $actions;
    }

    /**
     * The form's radio choices labelled only by a price, in document order,
     * and the radios whose label holds an entry control instead (a
     * visitor-entered custom amount). A label is the choice's associated
     * label or, when it names no control, the label right after the radio.
     *
     * @return array{choices: list<array{label: string, legend: string}>, custom: list<DOMElement>}
     */
    public static function pricedChoices(DOMElement $form): array
    {
        $priced = array( 'choices' => array(), 'custom' => array() );
        foreach ( $form->getElementsByTagName('input') as $radio ) {
            if ( 'radio' !== FormControlClassifier::controlType($radio) || SourceDom::hasNonAuthoredAncestor($radio) ) continue;
            $label = SourceDom::associatedLabels($radio)[0] ?? null;
            $next = $radio->nextSibling;
            while ( null === $label && null !== $next && ! $next instanceof DOMElement && '' === trim($next->textContent) ) $next = $next->nextSibling;
            if ( null === $label && $next instanceof DOMElement && 'label' === strtolower($next->tagName) && '' === SourceDom::attr($next, 'for') ) $label = $next;
            if ( ! $label instanceof DOMElement ) continue;
            if ( array() !== array_filter(FormControlClassifier::controlElements($label), static fn (DOMElement $control): bool => ! $control->isSameNode($radio)) ) {
                $priced['custom'][] = $radio;
                continue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $label->textContent) ?? '');
            if ( 1 !== preg_match('/^(?:\p{Sc}\s?\d[\d,]*(?:\.\d{1,2})?|\d[\d.,]*\s?\p{Sc})$/u', $text) ) continue;
            $legend = '';
            for ( $group = $radio->parentNode; $group instanceof DOMElement && $group !== $form; $group = $group->parentNode ) {
                if ( 'fieldset' !== strtolower($group->tagName) ) continue;
                foreach ( $group->childNodes as $child ) {
                    if ( $child instanceof DOMElement && 'legend' === strtolower($child->tagName) ) $legend = trim($child->textContent);
                }
                break;
            }
            $priced['choices'][] = array( 'label' => $text, 'legend' => $legend );
        }

        return $priced;
    }

    /**
     * Classifies source semantics only; classes and vendor attributes are not intent.
     *
     * @param (Closure(DOMElement): bool)|null $soleActionControl Shares the
     *        form's sole-action fact with a caller that already holds it.
     */
    public static function formIntent(DOMElement $form, ?Closure $soleActionControl = null): string
    {
        // Every control's submit classification asks the same whole-form
        // question; answer it once per form, not once per control.
        $soleActionControl ??= FormControlClassifier::soleActionControlMemo();
        $path = strtolower((string) parse_url(SourceDom::attr($form, 'action'), PHP_URL_PATH));
        $controls = self::intentControls($form);
        // Hidden submission data is deliberately absent from the authored-control
        // inventory; inspect it separately without exposing it as an editable field.
        $hiddenItem = false;
        foreach ( $form->getElementsByTagName('input') as $input ) {
            if ( ! $input->hasAttribute('disabled') && 'hidden' === strtolower(SourceDom::attr($input, 'type'))
                && in_array(strtolower(SourceDom::attr($input, 'name')), array( 'id', 'item_id', 'product_id', 'variant_id' ), true)
                && '' !== trim(SourceDom::attr($input, 'value')) ) {
                $hiddenItem = true;
            }
        }
        $quantity = false;
        $email = false;
        $message = false;
        $search = 'search' === strtolower(SourceDom::attr($form, 'role'));
        $select = false;
        $password = false;
        $subscribe = false;
        $donate = 1 === preg_match('~(?:^|/)(?:donat(?:e|ion|ions)|give|giving)(?:[/.]|$)~', $path);
        $freeText = false;
        $nonEmailEntry = false;
        $hasChoice = false;
        $onlyChoices = true;
        $hasSubmit = false;
        $hasSubmitLike = false;
        $hasVisitorControl = false;
        $choiceGroupSizes = array();
        // Submission controls count even when they are not rendered/authored
        // fields in the provider inventory (for example a hidden submit button).
        foreach ( $controls as $control ) {
            $tag = strtolower($control->tagName);
            $controlType = FormControlClassifier::controlType($control);
            if ( in_array($tag, array( 'button', 'input' ), true)
                && in_array($controlType, array( 'submit', 'image' ), true) ) {
                $hasSubmit = true;
            }
            if ( FormControlClassifier::isSubmitLikeControl($control, $soleActionControl) ) {
                $hasSubmitLike = true;
                $donate = $donate || self::hasDonationSubmitSemantics($control);
            } else {
                $hasVisitorControl = true;
            }
        }
        foreach ( $controls as $control ) {
            $type = strtolower(SourceDom::attr($control, 'type'));
            $sourceName = SourceDom::attr($control, 'name');
            $name = strtolower($sourceName);
            $tag = strtolower($control->tagName);
            $controlType = FormControlClassifier::controlType($control);
            if ( 'select' === $tag || ('input' === $tag && in_array($controlType, array( 'radio', 'checkbox' ), true)) ) {
                $hasChoice = true;
                if ( 'select' !== $tag && '' !== $name ) {
                    $group = $controlType . ':' . $sourceName;
                    $choiceGroupSizes[$group] = ($choiceGroupSizes[$group] ?? 0) + 1;
                }
            } elseif ( ('button' === $tag && in_array(strtolower(SourceDom::attr($control, 'role')), array( 'radio', 'checkbox', 'switch' ), true))
                || ('button' !== $tag && ! in_array($controlType, array( 'submit', 'reset', 'button', 'image' ), true)) ) {
                // Custom stateful widgets are not plain button/reset controls;
                // retain their existing provider composition and presentation.
                $onlyChoices = false;
            }
            $quantity = $quantity || in_array($name, array( 'quantity', 'qty' ), true);
            $isEmail = 'email' === $type || 'email' === $name;
            $email = $email || $isEmail;
            $nonEmailEntry = $nonEmailEntry || 'textarea' === $tag
                || ('input' === $tag && ! $isEmail && ! in_array($controlType, array( 'radio', 'checkbox', 'submit', 'reset', 'button', 'image' ), true));
            $message = $message || 'textarea' === $tag;
            $search = $search || 'search' === $type || in_array($name, array( 'q', 's', 'search', 'query' ), true);
            $select = $select || 'select' === $tag;
            $password = $password || 'password' === $type;
            // Filters choose among values (select, checkbox, radio, range, number,
            // date); a form that asks for free text such as a name or phone
            // collects a message, never a catalog filter.
            $freeText = $freeText || 'textarea' === $tag || ('input' === $tag && in_array($type, array( '', 'text', 'tel', 'email', 'url' ), true) && ! in_array($name, array( 'q', 's', 'search', 'query' ), true));
            if ( FormControlClassifier::isSubmitLikeControl($control, $soleActionControl) ) {
                $subscribe = $subscribe || 1 === preg_match('/\b(?:subscribe|newsletter)\b/i', ($control->textContent ?? '') . ' ' . SourceDom::attr($control, 'value'));
            }
        }
        // A submit label alone ("Add to Cart or Get a Quote") does not make a
        // form that asks for the visitor's email a cart form: a purchase form
        // carries the item, never the buyer's contact details.
        // Submission metadata alone is not a purchase surface: hidden-only
        // forms can carry content without offering any visitor interaction.
        if ( ($hasSubmitLike || $hasVisitorControl)
            && (preg_match('~(?:^|/)cart/add(?:[/.]|$)~', $path) || ($hiddenItem && $quantity) || (! $email && self::hasCommerceSubmissionSignal($form, true, $soleActionControl))) ) {
            return 'commerce_add_to_cart';
        }
        if ( $password ) return 'login';
        // A form meeting the native search contract with an explicit submit is
        // search whatever its method or self-posting action path: core/search
        // replaces the source handler. A contribution submit is real donation
        // evidence; amount choices already break the contract. A local result
        // workflow stays a client-side tool.
        $searchControls = SearchBlockConversionContext::searchControls($form);
        if ( null !== $searchControls && $searchControls['submit'] instanceof DOMElement
            && ! self::hasDonationSubmitSemantics($searchControls['submit']) && ! self::isClientSideTool($form) ) {
            return 'search';
        }
        // A contribution submit (donate / give / contribute) or donation action
        // path outranks the GET filter rule: amount and frequency choices are
        // what the visitor gives, not a catalog filter.
        if ( $donate ) return 'donation';
        // Messaging intents first: a contact form may offer a subject <select>
        // and omit `method`, but a search or filter form never collects an email.
        if ( $email && ($subscribe || preg_match('~(?:^|/)(?:newsletter|subscribe)(?:/|$)~', $path)) ) return 'newsletter';
        if ( $email && $message ) return 'contact';
        // A form whose only free-entry control is an email address is a
        // signup, whatever its submit label's language or sibling status.
        if ( $email && ! $nonEmailEntry ) return 'newsletter';
        // An email address is collected for the site owner: a form that asks
        // for one submits it (a signup or lead form, whatever its submit label's
        // language), so its status region announces that submission rather than
        // a result computed in the page.
        if ( ! $email && self::isClientSideTool($form) ) return 'client_side_tool';
        $method = strtolower(trim(SourceDom::attr($form, 'method')));
        if ( '' === $method || 'get' === $method ) {
            if ( $search || preg_match('~(?:^|/)search(?:/|$)~', $path) ) return 'search';
            if ( $select && ! $freeText ) return 'filter_sort';
            // The bound recognizer validates every free-entry control itself,
            // including text fields with explicit paired numeric evidence.
            if ( (new ListingControlsRecognizer())->hasNumericBoundsForForm($form) ) return 'filter_sort';
        }

        // Keep existing GET search/filter intents, but recognize bounded choice
        // state without a submit control independently of method or destination.
        if ( $hasChoice && $onlyChoices && ! $hasSubmit && ! $email ) return 'preference';
        // One question answered by picking among named options, such as a poll,
        // needs a handler the source site owned. A lone consent checkbox or a
        // select with a submit may belong to a larger flow, and so may anything
        // that buys, registers, or searches, so those stay unknown. An array
        // name (`products[]`) declares a group however many members render.
        if ( $onlyChoices && $hasSubmit && ! $select && ! $email && ! $search && ! $hiddenItem
            && ! self::hasCommerceSubmissionSignal($form, false, $soleActionControl)
            && ! self::hasSourceBehavior($form)
            && array() !== array_filter($choiceGroupSizes, static fn (int $size, string $group): bool => $size > 1 || str_ends_with($group, '[]'), ARRAY_FILTER_USE_BOTH) ) {
            return 'choice_submission';
        }

        return 'unknown';
    }

    /**
     * Intent spans the whole workflow, not just the currently rendered step.
     * Keep this separate from the authored inventory used by block topology and
     * presentation: captured non-rendering state is not evidence of intent.
     *
     * @return list<DOMElement>
     */
    public static function intentControls(DOMElement $form): array
    {
        $controls = array();
        foreach ( $form->getElementsByTagName('*') as $control ) {
            if ( ! FormControlClassifier::isControlElement($control)
                || $control->hasAttribute('disabled')
                || 'hidden' === FormControlClassifier::controlType($control)
                || FormControlClassifier::isHoneypotControl($control)
                || SourceDom::hasNonAuthoredAncestor($control) ) {
                continue;
            }
            $controls[] = $control;
        }

        return $controls;
    }

    /**
     * Scripts, embedded documents, event handlers and non-web link schemes
     * anywhere in the form keep it on the source fallback, which already owns
     * that markup.
     */
    private static function hasSourceBehavior(DOMElement $form): bool
    {
        if ( null !== $form->ownerDocument && isset(self::$sourceBehaviorForms[$form->ownerDocument][(string) $form->getNodePath()]) ) {
            return true;
        }
        $elements = array( $form, ...iterator_to_array($form->getElementsByTagName('*'), false) );
        foreach ( $elements as $element ) {
            if ( in_array(strtolower($element->tagName), array( 'script', 'iframe', 'frame', 'object', 'embed' ), true)
                || array() !== SourceDom::eventMetadata($element) ) {
                return true;
            }
            foreach ( array( 'action', 'formaction', 'href', 'src', 'xlink:href' ) as $attribute ) {
                $url = trim(SourceDom::attr($element, $attribute));
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                if ( '' !== $url && ('' === LinkUrlSanitizer::sanitize($url) || ! in_array($scheme, array( '', 'http', 'https' ), true)) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Local result workflows need the source runtime, not a form provider. */
    private static function isClientSideTool(DOMElement $form): bool
    {
        if ( null !== $form->ownerDocument && isset(self::$sourceToolForms[$form->ownerDocument][(string) $form->getNodePath()]) ) {
            return self::$sourceToolForms[$form->ownerDocument][(string) $form->getNodePath()];
        }
        if ( ! in_array(trim(SourceDom::attr($form, 'action')), array( '', '#' ), true) ) {
            return false;
        }
        foreach ( $form->getElementsByTagName('*') as $control ) {
            if ( ! in_array(trim(SourceDom::attr($control, 'formaction')), array( '', '#' ), true) ) {
                return false;
            }
            // A select that changes location is navigation, even beside a status.
            foreach ( $control->attributes as $attribute ) {
                if ( 1 === preg_match('/\\b(?:location|open)\\b/i', str_starts_with(strtolower($attribute->nodeName), 'on') ? ($attribute->nodeValue ?? '') : '') ) {
                    return false;
                }
            }
        }
        $document = $form->ownerDocument;
        if ( null === $document || (0 === $document->getElementsByTagName('script')->length && ! self::hasSourceBehavior($form)) ) {
            return false;
        }
        // Results commonly sit just after the form rather than inside it.
        $scope = $form->parentNode;
        if ( ! $scope instanceof DOMElement ) {
            return false;
        }
        foreach ( $scope->getElementsByTagName('*') as $result ) {
            // A live form announces its own submission state, not a tool result.
            if ( $result->isSameNode($form) ) {
                continue;
            }
            if ( 'output' === strtolower($result->tagName)
                || 'status' === strtolower(SourceDom::attr($result, 'role'))
                || in_array(strtolower(SourceDom::attr($result, 'aria-live')), array( 'polite', 'assertive' ), true) ) {
                if ( ! self::isFieldFeedback($result, $scope) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A field's accessible feedback is not the result of the whole workflow. */
    private static function isFieldFeedback(DOMElement $result, DOMElement $scope): bool
    {
        $identity = SourceDom::authorIdentityAttribute($result, 'id') . ' ' . SourceDom::authorIdentityAttribute($result, 'class');
        $tokens = preg_split('/[^a-z0-9]+/', strtolower($identity)) ?: array();
        if ( array() !== array_intersect($tokens, array( 'error', 'invalid', 'validation', 'hint', 'help', 'feedback' )) ) {
            return true;
        }

        $id = SourceDom::attr($result, 'id');
        if ( '' !== $id && null !== $result->ownerDocument ) {
            foreach ( $result->ownerDocument->getElementsByTagName('*') as $control ) {
                if ( ! in_array(strtolower($control->tagName), array( 'input', 'select', 'textarea' ), true) ) {
                    continue;
                }
                $references = SourceDom::tokens(SourceDom::attr($control, 'aria-describedby') . ' ' . SourceDom::attr($control, 'aria-errormessage'));
                if ( in_array($id, $references, true) ) {
                    return true;
                }
            }
        }

        // Only wrappers below the form/scope can identify a field. Counting the
        // form itself would discard genuine single-input tools with local results.
        for ( $ancestor = $result->parentNode; $ancestor instanceof DOMElement && $ancestor !== $scope && 'form' !== strtolower($ancestor->tagName); $ancestor = $ancestor->parentNode ) {
            $controls = array();
            foreach ( $ancestor->getElementsByTagName('*') as $control ) {
                if ( in_array(strtolower($control->tagName), array( 'input', 'select', 'textarea' ), true)
                    && ! in_array(FormControlClassifier::controlType($control), array( 'hidden', 'submit', 'button', 'reset', 'image' ), true) ) {
                    $controls[] = $control;
                }
            }
            if ( array() === $controls ) {
                continue;
            }
            if ( 1 === count($controls) ) {
                return true;
            }
            $type = FormControlClassifier::controlType($controls[0]);
            $name = SourceDom::attr($controls[0], 'name');
            if ( '' === $name || ! in_array($type, array( 'radio', 'checkbox' ), true) ) {
                return false;
            }
            foreach ( $controls as $control ) {
                if ( $type !== FormControlClassifier::controlType($control) || $name !== SourceDom::attr($control, 'name') ) {
                    return false;
                }
            }
            return true;
        }

        return false;
    }

    private static function hasDonationSubmitSemantics(DOMElement $control): bool
    {
        // Join text nodes with spaces so sibling spans ("Donate" + a loading
        // copy of "Donate") do not fuse into one word.
        $text = array();
        foreach ( (new \DOMXPath($control->ownerDocument ?? new \DOMDocument()))->query('.//text()', $control) ?: array() as $node ) {
            $text[] = $node->textContent;
        }
        $haystack = implode(' ', array_merge($text, array(
            SourceDom::attr($control, 'value'),
            SourceDom::attr($control, 'alt'),
            SourceDom::attr($control, 'aria-label'),
            SourceDom::attr($control, 'title'),
        )));

        return 1 === preg_match('/\b(?:donat(?:e|ion)|give|contribut(?:e|ion))\b/i', $haystack);
    }

    /** @param (Closure(DOMElement): bool)|null $soleActionControl */
    private static function hasCommerceSubmissionSignal(DOMElement $form, bool $addToCartOnly = false, ?Closure $soleActionControl = null): bool
    {
        $soleActionControl ??= FormControlClassifier::soleActionControlMemo();
        // A form that asks for a password registers an account, not a paid
        // seat or ticket, so its "Register" submit is not a purchase.
        $registration = '|register|registration';
        foreach ( FormControlClassifier::controlElements($form) as $control ) {
            if ( 'password' === FormControlClassifier::controlType($control) ) {
                $registration = '';
                break;
            }
        }
        foreach ( $form->getElementsByTagName('*') as $control ) {
            if ( $control->hasAttribute('disabled') || ! FormControlClassifier::isSubmitLikeControl($control, $soleActionControl) ) {
                continue;
            }

            $action = $control->hasAttribute('formaction') ? SourceDom::attr($control, 'formaction') : SourceDom::attr($form, 'action');
            $host = rtrim(strtolower((string) parse_url(trim($action), PHP_URL_HOST)), '.');
            if ( ! $addToCartOnly && 1 === preg_match('/(?:^|\.)paypal\.com$/', $host) ) {
                return true;
            }

            $haystack = strtolower(implode(' ', array(
                $control->textContent ?? '',
                SourceDom::attr($control, 'value'),
                SourceDom::attr($control, 'alt'),
                $addToCartOnly ? '' : SourceDom::attr($control, 'class'),
                $addToCartOnly ? '' : SourceDom::attr($control, 'id'),
                SourceDom::attr($control, 'name'),
                SourceDom::attr($control, 'aria-label'),
                SourceDom::attr($control, 'title'),
            )));

            $semantics = $addToCartOnly ? 'add[ _-]*(?:to[ _-]*)?cart' : 'add to cart|cart|checkout|pay|payment|paypal|purchase|buy|order|ticket' . $registration;
            if ( preg_match('/(?:^|[^a-z0-9])(?:' . $semantics . ')(?:[^a-z0-9]|$)/', $haystack) ) {
                return true;
            }
        }

        return false;
    }

    private function hasRuntimeDomTargets(DOMElement $form): bool
    {
        if ( $this->runtimeDomTargets->isRuntimeDomTarget($form) || $this->hasRuntimeClassSignal($form) ) {
            return true;
        }

        foreach ( FormControlClassifier::controlElements($form) as $control ) {
            if ( $this->runtimeDomTargets->isRuntimeDomTarget($control) || $this->hasRuntimeClassSignal($control) ) {
                return true;
            }
        }

        return false;
    }

    private function hasRuntimeClassSignal(DOMElement $element): bool
    {
        foreach ( SourceDom::tokens(SourceDom::attr($element, 'class')) as $class ) {
            if ( preg_match('/^js-[A-Za-z0-9_-]+$/', $class) ) {
                return true;
            }
        }

        return false;
    }
}
