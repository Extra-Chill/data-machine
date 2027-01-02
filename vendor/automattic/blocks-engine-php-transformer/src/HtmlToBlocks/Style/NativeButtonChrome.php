<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/**
 * The browser's own chrome on a source button or button-type input.
 *
 * A native button paints the user-agent control for each chrome family its
 * author never states: a `buttonface` fill, the user-agent border and square
 * corners. Lowered to core/button, the same element would take the theme's
 * button fill and pill radius instead, and any author radius (even the square
 * `0px` default) switches the browser off its native frame. Callers revert
 * those families to the user-agent stylesheet rather than restating a
 * computed value, so the editor keeps ownership through inline block styles.
 */
final class NativeButtonChrome
{
    /** Group save wrapper that publishes as a native button. */
    public const KEPT_BUTTON_CLASS = EngineMarker::KEPT_BUTTON_CLASS;

    /** Static disabled subject whose block does not publish a native control. */
    public const LOWERED_DISABLED_CLASS = 'blocks-engine-lowered-disabled';

    /** Declarations that replace one family of the user-agent chrome. */
    private const FAMILY_PROPERTY = array(
        'background' => '/^background(?:-.+)?$/',
        'border'     => '/^border(?!-collapse$|-spacing$|(?:-[a-z]+)*-radius$)(?:-.+)?$/',
        'radius'     => '/^border(?:-[a-z]+)*-radius$/',
    );

    /**
     * The user-agent button paint (`2px outset buttonborder`, square corners,
     * `buttontext`) as values that hold on any element a provider saves.
     */
    private const USER_AGENT_PAINT = array(
        'border-style'  => 'outset',
        'border-width'  => '2px',
        'border-color'  => 'buttonborder',
        'border-radius' => '0px',
        'color'         => 'buttontext',
    );

    /**
     * Markers for the inherited text values a user agent sets on a button and
     * its author never states, with the declaration each stands for. An
     * editor div standing for the button would inherit the page's instead.
     */
    public const USER_AGENT_TEXT = array(
        'blocks-engine-user-agent-button-color' => 'color:buttontext',
        'blocks-engine-user-agent-button-font'  => 'font-family:Arial',
    );

    /** The {@see self::USER_AGENT_TEXT} markers a native button needs. */
    public static function userAgentTextClasses(DOMElement $element, StyleResolver $resolver): string
    {
        $declared = $resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'all', 'color', 'font', 'font-family' ));
        $classes = array_keys(self::USER_AGENT_TEXT);
        if ( isset($declared['all']) || isset($declared['color']) ) {
            unset($classes[0]);
        }
        if ( isset($declared['all']) || isset($declared['font']) || isset($declared['font-family']) ) {
            unset($classes[1]);
        }

        return implode(' ', $classes);
    }

    /**
     * The `font` longhands a native control of any kind leaves to the
     * user-agent stylesheet, at every viewport.
     *
     * @return list<string>
     */
    public static function userAgentFontProperties(DOMElement $element, StyleResolver $resolver): array
    {
        $declared = $resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'all', 'font', ...StyleResolver::FONT_SHORTHAND_LONGHANDS ));

        return isset($declared['all']) || isset($declared['font'])
            ? array()
            : array_values(array_diff(StyleResolver::FONT_SHORTHAND_LONGHANDS, array_keys($declared)));
    }

    /** Whether an explicit square radius would interfere with the UA-painted face. */
    public static function userAgentFaceAndRadius(DOMElement $element, StyleResolver $resolver): bool
    {
        $families = self::userAgentFamilies($element, $resolver);
        return in_array('background', $families, true) && in_array('radius', $families, true);
    }

    /** Whether the button shows the user-agent `buttonface` fill. */
    public static function userAgentBackground(DOMElement $element, StyleResolver $resolver): bool
    {
        return in_array('background', self::userAgentFamilies($element, $resolver), true);
    }

    /**
     * The chrome families (`background`, `border`, `radius`) a native button
     * leaves to the user-agent stylesheet, at any viewport.
     *
     * @return list<string>
     */
    public static function userAgentFamilies(DOMElement $element, StyleResolver $resolver): array
    {
        if ( ! FormControlClassifier::isNativeButton($element) ) {
            return array();
        }
        $families = self::FAMILY_PROPERTY;
        foreach ( $resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, null) as $property => $values ) {
            if ( 'all' === $property ) {
                return array();
            }
            // Normalize.css's appearance: button keeps the native rendering.
            if ( 'appearance' === $property || '-webkit-appearance' === $property ) {
                foreach ( $values as $value ) {
                    if ( 'none' === CssValueInspector::comparable($value) ) {
                        return array();
                    }
                }
                continue;
            }
            foreach ( $families as $family => $pattern ) {
                if ( 1 === preg_match($pattern, (string) $property) ) {
                    unset($families[$family]);
                }
            }
        }

        return array_keys($families);
    }

    /**
     * The standalone guard's UA paint families as base form presentation.
     * Every family is a paint value, never a revert: `revert` resolves to the
     * saved element's own UA rule, and a provider can save the control as a
     * `<button>` on the front end but as a RichText `<div>` in the editor,
     * where a reverted border would be none and a reverted color inherited.
     * An authored fill leaves only the text colour to the user agent; without
     * it the label would take the theme's button colour, made for its own fill.
     *
     * @return array<string, string>
     */
    public static function formControlStyles(DOMElement $element, StyleResolver $resolver): array
    {
        $families = self::userAgentFamilies($element, $resolver);
        if ( ! in_array('background', $families, true) ) {
            return FormControlClassifier::isNativeButton($element) && array() === $resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'all', 'color' ))
                ? array( 'color' => self::USER_AGENT_PAINT['color'] )
                : array();
        }
        if ( array() !== $resolver->sourceBackgroundInteractionStates($element) ) {
            return array();
        }
        $styles = array( 'background_color' => 'buttonface' );
        foreach ( self::sharedRevertProperties($element, $resolver, $families) as $properties ) {
            foreach ( $properties as $property ) {
                $styles[str_replace('-', '_', $property)] = self::USER_AGENT_PAINT[$property];
            }
        }
        return $styles;
    }

    /**
     * UA chrome reverts shared by controls, unlike the per-control fill guard.
     *
     * @param list<string> $families
     * @return array<string, list<string>>
     */
    public static function sharedRevertProperties(DOMElement $element, StyleResolver $resolver, array $families): array
    {
        $properties = array();
        if ( in_array('border', $families, true) ) {
            $properties['border'] = array( 'border-style', 'border-width', 'border-color' );
        }
        if ( in_array('radius', $families, true) ) {
            $properties['radius'] = array( 'border-radius' );
        }
        if ( in_array('background', $families, true) && array() === $resolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'color' )) ) {
            $properties['color'] = array( 'color' );
        }
        return $properties;
    }
}
