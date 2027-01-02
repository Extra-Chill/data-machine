<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlLabel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;
use DOMText;

/** Replaces plain credential forms with destination-owned WordPress authentication. */
final class LoginBlockConverter
{
    private const REGISTRATION_LABEL = '/\b(?:register|registration|sign[\s_-]*up|create[\s_-]*(?:an?[\s_-]*)?account)\b/i';
    private const REGISTRATION_URL = '/wp-login.php?action=register';
    private const SIGN_IN_LABEL = '/^(?:log|sign)[\s_-]*in$/i';

    /**
     * @param \Closure(DOMElement): array<string, mixed>        $boxAttributes The form's own box, as group attributes.
     * @param \Closure(DOMElement): (array<string, mixed>|null) $convertButton
     */
    public function __construct(
        private readonly SourceBlockCreator $createBlock,
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver,
        private readonly \Closure $boxAttributes,
        private readonly \Closure $convertButton
    ) {
    }

    /** @return array<string, mixed>|null */
    public function loginBlockFromForm(DOMElement $form): ?array
    {
        if ( 'login' !== FormRuntimeRequirementAnalyzer::formIntent($form)
            || 0 < $form->getElementsByTagName('script')->length
            || array() !== SourceDom::eventMetadata($form) ) {
            return null;
        }

        $passwords = 0;
        $confirmations = 0;
        $identityOnly = true;
        $registrationText = '';
        $usernames = 0;
        $hiddenIdentities = 0;
        $registrationMode = false;
        $submitText = '';
        $checkboxes = 0;
        $terms = false;
        $submits = 0;
        $parts = array();

        // Count raw controls, including hidden-by-CSS and new-password fields.
        foreach ( $form->getElementsByTagName('*') as $control ) {
            if ( ! $control instanceof DOMElement || ! FormControlClassifier::isControlElement($control) ) {
                continue;
            }
            if ( array() !== SourceDom::eventMetadata($control) ) {
                return null;
            }
            $tag = strtolower($control->tagName);
            $type = FormControlClassifier::controlType($control);
            if ( 'input' === $tag ) {
                if ( 'hidden' === $type ) {
                    continue;
                }
                if ( 'password' === $type ) {
                    if ( preg_match('/confirm|repeat|retype/i', $this->controlSignal($control)) ) {
                        ++$confirmations;
                    } else {
                        ++$passwords;
                        $parts['password'] = $control;
                    }
                    continue;
                }
                if ( in_array($type, array( 'text', 'email' ), true) ) {
                    $identityOnly = $identityOnly && ('email' === $type || 1 === preg_match('/\b(?:name|first[ _-]*name|last[ _-]*name|full[ _-]*name|display[ _-]*name|user[ _-]*name|user[ _-]*login|email|e-mail|log|login)\b/i', $this->controlSignal($control)));
                    if ( $this->isHiddenAtRest($control, $form) ) {
                        ++$hiddenIdentities;
                    } else {
                        ++$usernames;
                        // Of a registration form's names, the account is the email.
                        if ( ! isset($parts['identity']) || ('email' === $type && 'email' !== FormControlClassifier::controlType($parts['identity'])) ) {
                            $parts['identity'] = $control;
                        }
                    }
                    continue;
                }
                if ( 'checkbox' === $type ) {
                    $signal = $this->controlSignal($control);
                    if ( ! preg_match('/\b(?:remember(?:[ _-]*me)?|keep[ _-]*me[ _-]*(?:signed|logged)[ _-]*in)\b/i', $signal) ) {
                        if ( preg_match('/\bterms\b/i', $signal) ) {
                            $terms = true;
                            continue;
                        }
                        return null;
                    }
                    ++$checkboxes;
                    $parts['remember'] = $control;
                    continue;
                }
            }
            if ( in_array($tag, array( 'input', 'button' ), true) && 'submit' === $type ) {
                $submitText = trim('input' === $tag ? SourceDom::attr($control, 'value') : ($control->textContent ?? ''));
                if ( preg_match(self::REGISTRATION_LABEL, $submitText) ) {
                    $registrationText = $submitText;
                }
                ++$submits;
                $parts['submit'] = $control;
                continue;
            }
            if ( 'button' === $tag && 'button' === $type ) {
                $registrationMode = $registrationMode || 1 === preg_match(self::REGISTRATION_LABEL, $control->textContent ?? '');
                continue;
            }
            return null;
        }

        $registration = '' !== $registrationText;
        if ( 1 !== $passwords || 1 > $usernames || 1 < $checkboxes || 1 !== $submits
            // A field hidden while signing in belongs to the form's sign-up mode.
            || (0 < $hiddenIdentities && (! $identityOnly || ! ($registration || $registrationMode)))
            || ($registration ? (! $identityOnly || 1 < $confirmations) : (1 !== $usernames || 0 !== $confirmations || $terms)) ) {
            return null;
        }

        // Source endpoints, field names, captured state and redirects are not
        // portable authentication contracts. WordPress supplies all of them.
        $marker = WordPressLoginForm::bind($form, $parts, $this->session, $this->styleResolver);
        $blocks = array( $this->createBlock->createBlock('core/loginout', array( 'displayLoginAsForm' => true )) );
        if ( $registration ) {
            // This control's rules reach WordPress's submit and its own block.
            $this->session->authorSelectorProjectionState()->keepLoweredInnerSubject($parts['submit']->getNodePath() ?? '');
            $blocks[] = $this->button($form, $parts['submit'], $registrationText, self::REGISTRATION_URL);
        }
        // Collect prose after the submit, flushing it before the matching
        // secondary control. Credential labels remain owned by loginout.
        $afterSubmit = false;
        $prose = '';
        foreach ( $this->signInContent($form) as $node ) {
            if ( $node instanceof DOMText ) {
                if ( $afterSubmit ) {
                    $prose .= $node->textContent;
                }
                continue;
            }
            if ( 'submit' === FormControlClassifier::controlType($node) ) {
                $afterSubmit = true;
                continue;
            }
            $text = trim(preg_replace('/\s+/', ' ', $node->textContent ?? '') ?? '');
            if ( '' === $text ) {
                return null;
            }
            // A mode switch for what WordPress's form or the registration
            // link above already does has nothing left to switch.
            if ( 0 === strcasecmp($text, $submitText) || ($registration && 1 === preg_match(self::SIGN_IN_LABEL, $text)) ) {
                continue;
            }
            $prose = trim(preg_replace('/\s+/', ' ', $prose) ?? '');
            if ( '' !== $prose ) {
                $blocks[] = $this->createBlock->createBlock('core/paragraph', array( 'content' => htmlspecialchars($prose, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ));
            }
            $prose = '';
            $blocks[] = $this->button($form, $node, $text, 1 === preg_match(self::REGISTRATION_LABEL, $text) ? self::REGISTRATION_URL : null);
        }
        $attributes = ($this->boxAttributes)($form);
        $attributes['className'] = SourceDom::mergeClassNames((string) ($attributes['className'] ?? ''), $marker);

        return $this->createBlock->createBlock('core/group', $attributes, $blocks, $form);
    }

    /** @return \Generator<int, DOMElement|DOMText> */
    private function signInContent(DOMElement $element): \Generator
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMText ) {
                yield $child;
                continue;
            }
            if ( ! $child instanceof DOMElement
                || in_array(strtolower($child->tagName), array( 'label', 'legend', 'script', 'style', 'template' ), true)
                || SourceDom::isAriaHidden($child)
                || $this->isHidden($child) ) {
                continue;
            }
            if ( FormControlClassifier::isControlElement($child) ) {
                if ( in_array(FormControlClassifier::controlType($child), array( 'submit', 'button' ), true) ) {
                    yield $child;
                }
                continue;
            }
            yield from $this->signInContent($child);
        }
    }

    private function isHiddenAtRest(DOMElement $control, DOMElement $form): bool
    {
        for ( $element = $control; $element instanceof DOMElement && ! $element->isSameNode($form); $element = $element->parentNode ) {
            if ( $this->isHidden($element) ) {
                return true;
            }
        }
        return false;
    }

    private function isHidden(DOMElement $element): bool
    {
        return $element->hasAttribute('hidden') || CssValueInspector::hidesBox(SourceDeclarations::inline($element));
    }

    /**
     * The source control as a WordPress button, with its own look.
     *
     * @return array<string, mixed>
     */
    private function button(DOMElement $form, DOMElement $control, string $text, ?string $url): array
    {
        $buttons = ($this->convertButton)($control);
        if ( 'core/buttons' !== ($buttons['blockName'] ?? '') || 1 !== count($buttons['innerBlocks'] ?? array()) ) {
            $button = $this->createBlock->createBlock('core/button', array_filter(array( 'text' => HtmlSerialization::text($text), 'url' => $url )));
            return $this->createBlock->createBlock('core/buttons', array(), array( $button ));
        }
        if ( null === $url ) {
            return $buttons;
        }
        $attributes = array( 'url' => $url ) + array_diff_key($buttons['innerBlocks'][0]['attrs'], array( 'tagName' => true, 'type' => true ));
        // An item of a flex or grid row that stayed behind keeps a box of its own.
        $className = (string) ($attributes['className'] ?? '');
        if ( ! $control->parentNode?->isSameNode($form)
            && str_contains($className, SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTON_CLASS)
            && ! str_contains($className, '-display') ) {
            $attributes['className'] = $className . ' ' . SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTON_CLASS . '-display-inline-block';
        }
        $button = $this->createBlock->createBlock('core/button', $attributes);
        return $this->createBlock->createBlock('core/buttons', $buttons['attrs'], array( $button ));
    }

    private function controlSignal(DOMElement $control): string
    {
        return implode(' ', array(
            SourceDom::attr($control, 'name'),
            SourceDom::attr($control, 'id'),
            SourceDom::attr($control, 'aria-label'),
            FormControlLabel::element($control)?->textContent ?? '',
        ));
    }
}
