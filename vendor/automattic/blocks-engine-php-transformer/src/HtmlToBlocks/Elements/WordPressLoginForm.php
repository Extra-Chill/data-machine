<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlLabel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NativeButtonChrome;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use DOMElement;

/**
 * Binds the parts of a source login form to the markup wp_login_form() prints
 * for them, so the author's own rules style WordPress's form.
 */
final class WordPressLoginForm
{
    /**
     * Source part => the paragraph WordPress prints around its counterpart.
     * No emitted markup carries these classes, so a class selector naming one
     * would be dropped from the stylesheets as dead. The tag tells a state
     * rule's subject from the page's other blocks, which keep their presets.
     */
    private const PARAGRAPHS = array( 'identity' => 'p[class~=login-username]', 'password' => 'p[class~=login-password]', 'remember' => 'p[class~=login-remember]', 'submit' => 'p[class~=login-submit]' );

    /** Theme button properties a source submit may leave to the browser. */
    private const BUTTON_TEXT = array( 'letter-spacing', 'text-transform', 'text-decoration', 'box-shadow' );

    /**
     * @param array{identity: DOMElement, password: DOMElement, submit: DOMElement, remember?: DOMElement} $parts
     * @return string The class that scopes the projected rules to this form.
     */
    public static function bind(DOMElement $form, array $parts, HtmlTransformerSession $session, StyleResolver $resolver): string
    {
        $marker = 'blocks-engine-login-form-' . substr(hash('sha256', $form->ownerDocument?->saveHTML($form) ?: ''), 0, 12);
        $projections = $session->authorSelectorProjectionState();
        $projections->guardRenderedLoginForm();
        // Two classes outrank the theme's button styles and Core's block styles
        // and keep the author's rules in their own order among themselves.
        $host = '.' . $marker . '.' . $marker;
        $bind = static function (DOMElement $element, string $target) use ($form, $host, $projections): void {
            $path = $element->getNodePath() ?? '';
            if ( $element->parentNode?->isSameNode($form) ) {
                $projections->installInnerHostChild($element, $host, ':where(' . $target . ')');
            } else {
                $projections->installInnerSubject($path, $host . ' :where(' . $target . ')');
            }
        };

        $fields = self::fieldContainer($form, $parts);
        $boxless = array( '.wp-block-loginout.has-login-form' );
        if ( $fields->isSameNode($form) ) {
            $boxless[] = 'form';
        } else {
            $bind($fields, 'form');
        }
        // The lowest specificity that beats a bare type rule.
        $scope = '.' . $marker . ' ';
        $css = '';
        foreach ( self::PARAGRAPHS as $name => $paragraph ) {
            $control = $parts[$name] ?? null;
            if ( null === $control ) {
                $css .= $scope . $paragraph . '{margin:0}';
                continue;
            }
            $bind($control, $paragraph . '>' . match ( $name ) { 'remember' => 'label>input', 'submit' => 'input[type=submit]', default => 'input' });
            $label = 'submit' === $name ? null : FormControlLabel::element($control);
            $wrapper = self::ownWrapper($control, $fields, $label);
            if ( null !== $wrapper ) {
                $bind($wrapper, $paragraph);
            }
            if ( null !== $label && $label !== $wrapper ) {
                $bind($label, $paragraph . '>label');
            }
            // Without a source box of its own, the paragraph has none either:
            // its label and control stay items of the form's layout.
            $css .= match ( true ) {
                null === $wrapper => $scope . $paragraph . '{display:contents}',
                $wrapper === $label => $scope . $paragraph . '{display:inline;margin:0}',
                'p' === strtolower($wrapper->tagName) => '',
                default => $scope . $paragraph . '{margin:0}',
            };
        }
        $css .= $scope . ':where(' . implode(',', $boxless) . '){display:contents}';
        $css .= self::browserSubmitRules($parts['submit'], $scope . ':where(' . self::PARAGRAPHS['submit'] . '>input[type=submit])', $resolver);
        $session->generatedSupportStylesheetState()->registerNativeButton($marker, $css);

        return $marker;
    }

    /** The innermost element that holds every part of the form. */
    private static function fieldContainer(DOMElement $form, array $parts): DOMElement
    {
        for ( $container = $parts['submit']->parentNode; $container instanceof DOMElement && ! $container->isSameNode($form); $container = $container->parentNode ) {
            if ( SourceDom::elementContains($container, $parts['identity']) && SourceDom::elementContains($container, $parts['password']) ) {
                return $container;
            }
        }

        return $form;
    }

    /** The outermost element that holds this control, its label, and no other control. */
    private static function ownWrapper(DOMElement $control, DOMElement $container, ?DOMElement $label): ?DOMElement
    {
        $wrapper = null;
        for ( $element = $control->parentNode; $element instanceof DOMElement && ! $element->isSameNode($container); $element = $element->parentNode ) {
            foreach ( $element->getElementsByTagName('*') as $other ) {
                if ( ! $other->isSameNode($control) && FormControlClassifier::isControlElement($other) && 'hidden' !== FormControlClassifier::controlType($other) ) {
                    break 2;
                }
            }
            if ( null === $label || SourceDom::elementContains($element, $label) || $element === $label ) {
                $wrapper = $element;
            }
        }
        // WordPress nests the remember checkbox in its label, inside the paragraph.
        return 'checkbox' === FormControlClassifier::controlType($control) && null !== $label && $wrapper === $label ? null : $wrapper;
    }

    /** What the source submit leaves to the browser, not to the theme's buttons. */
    private static function browserSubmitRules(DOMElement $submit, string $selector, StyleResolver $resolver): string
    {
        $families = array( 'background' => 'background', 'border' => 'border', 'radius' => 'border-radius' );
        $properties = array_values(array_intersect_key($families, array_flip(NativeButtonChrome::userAgentFamilies($submit, $resolver))));
        array_push($properties, ...NativeButtonChrome::userAgentFontProperties($submit, $resolver));
        $declared = $resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($submit, null);
        if ( ! isset($declared['all']) ) {
            foreach ( array( 'color', 'padding', ...self::BUTTON_TEXT ) as $property ) {
                if ( array() === preg_grep('/^' . $property . '(?:-|$)/', array_keys($declared)) ) {
                    $properties[] = $property;
                }
            }
        }

        return array() === $properties ? '' : $selector . '{' . implode(';', array_map(static fn (string $property): string => $property . ':revert', $properties)) . '}';
    }
}
