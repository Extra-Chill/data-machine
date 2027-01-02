<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFluidLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ButtonStyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LandmarkNavigationIdentity;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use DOMElement;

/** Projects unsupported block styles into deterministic generated CSS. */
final class GeneratedBlockStyleProjector
{
    /** Stands an imported alignment down once the owner aligns the button's text. */
    private const OWNER_TEXT_ALIGNMENT_GUARD = ':not([class*="has-text-align-"])';

    /** Prefix of the class shared by every saved `<button>` keeping one user-agent chrome family. */
    private const USER_AGENT_CHROME_CLASS = 'blocks-engine-native-button-user-agent-';

    public function __construct(
        private readonly Runtime $runtime,
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session
    ) {}

    private ?ContextTextPaint $contextTextPaint = null;

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function applyDeclaredBlockSupport(
        string $name,
        array $attrs,
        DOMElement $sourceElement,
        GeneratedSupportStylesheetState $generatedStyles,
        bool $preserveGeneratedStyle
    ): array {
        // Adding has-background opts these blocks into core's padded box. Source
        // CSS has no such opt-in: carry every side, including initial zeroes.
        // Resolve before mapping so shorthand/longhand and selector precedence
        // use the same primitives as other source presentation.
        if ( in_array($name, array( 'core/paragraph', 'core/heading', 'core/list', 'core/columns' ), true)
            && (isset($attrs['style']['color']['background']) || isset($attrs['style']['color']['gradient'])) ) {
            $declarations = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($sourceElement));
            $mapped = $this->styleResolver->styleAttributeMapper()->map(
                $declarations,
                fn (string $value): string => $this->styleResolver->customProperties->resolve($value, $sourceElement)
            );
            $padding = $mapped['style']['spacing']['padding'] ?? array();
            foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
                // Lists have a UA indentation even without authored padding.
                $initial = 'left' === $side && in_array(strtolower($sourceElement->tagName), array( 'ul', 'ol' ), true) ? '40px' : '0';
                $property = 'padding-' . $side;
                $candidate = $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($sourceElement, array($property => $padding[$side] ?? $initial));
                if ( isset($candidate[$property]) ) {
                    $attrs['style']['spacing']['padding'][$side] = $candidate[$property];
                }
            }
        }
        // Carry static contextual text paint into block support before
        // site-plan preset binding. Leave variants in the stylesheet.
        $attrs = ($this->contextTextPaint ??= new ContextTextPaint($this->styleResolver))->apply($name, $attrs, $sourceElement);
        $normalized = $this->runtime->normalizeBlockSupportAttributes($name, $attrs);
        $fallback = $normalized['fallbackStyle'];
        $attrs = $normalized['attrs'];
        $submenuBackground = 'core/navigation-submenu' === $name ? trim((string) ($fallback['color']['background'] ?? '')) : '';
        if ( '' !== $submenuBackground && array() !== SourceDeclarations::parse('background-color:' . $submenuBackground) ) {
            $className = 'blocks-engine-navigation-submenu-background-' . hash('sha256', $submenuBackground);
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $className);
            $generatedStyles->registerNavigationSubmenuBackground($className, $submenuBackground);
        }
        $classes = preg_split('/\s+/', trim((string) ($attrs['className'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        if ( 'core/navigation' === $name && is_array($fallback['spacing']['padding'] ?? null) ) {
            foreach ( $classes as $class ) {
                if ( 'blocks-engine-list-navigation' !== $class && ! str_starts_with($class, 'blocks-engine-') ) {
                    $generatedStyles->registerListNavigationPadding($class, $fallback['spacing']['padding']);
                }
            }
        }
        if ( 'core/navigation' === $name
            && ! in_array('blocks-engine-list-navigation', $classes, true)
            && is_array($fallback['spacing'] ?? null) ) {
            $declarations = $this->styleResolver->styleAttributeMapper()->serialize(array( 'spacing' => $fallback['spacing'] ))['style'];
            if ( '' !== $declarations ) {
                // A utility such as flex may also belong to a different menu.
                // Keep this source box on an instance, never on an author class.
                $scope = '';
                foreach ( $classes as $class ) {
                    if ( str_starts_with($class, 'blocks-engine-navigation-instance-') ) {
                        $scope = $class;
                        break;
                    }
                }
                if ( '' === $scope ) {
                    // Use the same list address as item projection when the
                    // native nav stands in for both a landmark and its list.
                    $instanceSource = $this->session->navigationProjectionState()->model($sourceElement)?->listSource ?? $sourceElement;
                    $scope = $this->session->authorStyleAnalysis()->allocateStableMarker(
                        'navigation-instance',
                        LandmarkNavigationIdentity::forSource($instanceSource, $this->session->authorSelectorProjectionState())
                            ?? ($sourceElement->getNodePath() ?? '') . $sourceElement->ownerDocument->saveHTML($sourceElement) . $declarations
                    );
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $scope);
                }
                $generatedStyles->registerNavigationSpacing($scope, $declarations);
            }
        }
        if ( 'core/buttons' === $name && is_array($fallback['spacing'] ?? null) ) {
            $declarations = $this->styleResolver->styleAttributeMapper()->serialize(array( 'spacing' => $fallback['spacing'] ))['style'];
            foreach ( $classes as $class ) {
                if ( '' !== $declarations && str_starts_with($class, 'blocks-engine-control-') ) {
                    $generatedStyles->registerButtonWrapperSpacing($class, $declarations);
                    break;
                }
            }
        }
        if ( in_array($name, array( 'core/navigation-link', 'core/navigation-submenu' ), true) && '' !== trim((string) ($fallback['color']['text'] ?? '')) ) {
            foreach ( $classes as $class ) {
                if ( (str_starts_with($class, 'blocks-engine-navigation-link-color-')
                        && ! str_starts_with($class, 'blocks-engine-navigation-link-color-states-'))
                    || str_starts_with($class, 'blocks-engine-navigation-current-color-')
                ) {
                    $generatedStyles->registerNavigationLinkColor($class, (string) $fallback['color']['text']);
                }
            }
        }
        if ( array() === $fallback ) {
            return $attrs;
        }

        $fallbackStyle = $this->styleResolver->styleAttributeMapper()->serialize($fallback)['style'];
        $fallbackDeclarations = SourceDeclarations::parse($fallbackStyle);
        $inlineDeclarations = SourceDeclarations::parse($sourceElement->getAttribute('style'));
        $inlineMapped = $this->styleResolver->styleAttributeMapper()->map($inlineDeclarations);
        $inlineFallbackDeclarations = SourceDeclarations::parse($this->styleResolver->styleAttributeMapper()->serialize($inlineMapped['style'] ?? array())['style']);
        foreach ( array_keys($fallbackDeclarations) as $property ) {
            if ( 'core/button' === $name
                && 'border-radius' === $property
                && '0' === (string) ($fallback['border']['radius'] ?? '')
            ) {
                continue;
            }
            if ( ! $preserveGeneratedStyle && ! isset($inlineDeclarations[$property]) && ! isset($inlineFallbackDeclarations[$property]) ) {
                unset($fallbackDeclarations[$property]);
            }
        }
        if ( preg_match('/(?:^|\s)be-inline-geometry-[^\s]+/', (string) ($attrs['className'] ?? '')) ) {
            // The source geometry carrier preserves declaration priority and
            // custom-property case. Do not add a lossy mapped duplicate.
            foreach ( $this->styleResolver->inlineStyle()->inlineGeometryProperties() as $property ) {
                unset($fallbackDeclarations[$property]);
            }
            // `box-shadow` stays: the geometry carrier deliberately excludes it
            // whenever a resolved shadow claimed the block's shadow support
            // (core/button skips shadow serialization, which is exactly when
            // this fallback holds the value), so the fallback declaration is
            // the only candidate left carrying it — never a duplicate.
        }
        if ( array() === $fallbackDeclarations ) {
            return $attrs;
        }
        // The figure around a bare image is the engine's own. It can be wider
        // than the image, or generate no box: the paint is the image's.
        $carrier = $this->styleResolver->inlineStyle()->inlineGeometryClassName(
            $sourceElement,
            array_diff($this->styleResolver->inlineStyle()->inlineGeometryProperties(), array_keys($fallbackDeclarations)),
            array_keys($fallbackDeclarations),
            $fallbackDeclarations,
            false,
            'core/button' === $name,
            'core/image' === $name && 'img' === strtolower($sourceElement->tagName)
        );
        if ( '' !== $carrier ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $carrier);
        }
        return $attrs;
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array{attrs: array<string, mixed>, text_alignment: string, color_changed: bool}
     */
    public function projectNativeButtonInheritedStyle(DOMElement $anchor, array $attrs, bool $useInitialTextAlignment): array
    {
        $existingTextColor = (string) ($attrs['style']['color']['text'] ?? '');
        $anchorDeclarations = $this->styleResolver->presentationDeclarations($anchor);
        // The user-agent chrome paints `buttontext`, not the parent's colour.
        $anchorColorInherits = ( ! isset($anchorDeclarations['color']) && ! $this->savesUserAgentChrome($anchor, $attrs) )
            || self::isInheritedCssWideValue((string) ($anchorDeclarations['color'] ?? ''));
        $anchorTextAlignmentInherits = ! isset($anchorDeclarations['text-align']) || self::isInheritedCssWideValue((string) $anchorDeclarations['text-align']);
        $liveColor = $this->styleResolver->authorViewport->overlayChanges($anchor, 'color');
        $liveAlignment = $this->styleResolver->authorViewport->overlayChanges($anchor, 'text-align');
        $inheritedColor = '';
        $inheritedTextAlignment = '';

        for ( $ancestor = $anchor->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            // `presentationDeclarations()` skips matched stylesheet rules for
            // ancestors the high-value style boundary does not recognize (a
            // bare `<body>`/`<html>` with no class tokens, most of all), so an
            // inherited foreground authored there — `body{color:...}` is the
            // idiomatic place a design system states it — was invisible here
            // even though it is exactly the value the source renders with.
            // `structuralPresentationDeclarations()` resolves every matching
            // rule unconditionally (the same primitive `inheritedTextAlignment()`
            // already walks ancestors with), so the walk sees it too.
            $declarations = $this->styleResolver->structuralPresentationDeclarations($ancestor);
            if ( ! $liveColor && '' === $inheritedColor && $anchorColorInherits && isset($declarations['color']) ) {
                $inheritedColor = $this->styleResolver->customProperties->resolve((string) $declarations['color'], $ancestor);
            }
            if ( ! $liveAlignment && '' === $inheritedTextAlignment && $anchorTextAlignmentInherits && isset($declarations['text-align']) ) {
                $inheritedTextAlignment = CssValueInspector::declared($declarations, 'text-align');
            }
            if ( ($liveColor || '' !== $inheritedColor) && ($liveAlignment || '' !== $inheritedTextAlignment) ) {
                break;
            }
        }

        if ( '' !== $inheritedColor && ( '' === trim((string) ($attrs['style']['color']['text'] ?? '')) || self::isInheritedCssWideValue((string) $attrs['style']['color']['text']) ) ) {
            $mappedColor = $this->styleResolver->styleAttributeMapper()->map(array( 'color' => $inheritedColor ))['style']['color']['text'] ?? '';
            if ( '' !== trim((string) $mappedColor) ) {
                $attrs['style']['color']['text'] = $mappedColor;
            }
        }

        $textAlignment = $anchorTextAlignmentInherits
            ? $inheritedTextAlignment
            : CssValueInspector::declared($anchorDeclarations, 'text-align');
        if ( '' === $textAlignment || 'initial' === $textAlignment ) {
            $textAlignment = $useInitialTextAlignment ? 'start' : '';
        } elseif ( ! in_array($textAlignment, array( 'start', 'end', 'left', 'center', 'right' ), true) ) {
            $textAlignment = '';
        }

        return array(
            'attrs' => $attrs,
            'text_alignment' => $liveAlignment ? '' : $textAlignment,
            'color_changed' => $existingTextColor !== (string) ($attrs['style']['color']['text'] ?? ''),
        );
    }

    /**
     * The text alignment of a control whose alignment depends on a condition:
     * the resting value first, then each conditional one in cascade order. The
     * nearest element with a resting value decides; conditional rules on the
     * elements below it still re-align the text. Empty when nothing on that
     * path is conditional.
     *
     * @return list<array{string, string}> Condition stack joined by `{`, and alignment.
     */
    private function textAlignmentByCondition(DOMElement $control): array
    {
        $resting = 'start';
        $conditional = array();
        for ( $element = $control; $element instanceof DOMElement; $element = $element->parentNode ) {
            $own = array();
            foreach ( $this->styleResolver->conditionalStyle()->authoredControlPresentation($element, array( 'text-align' )) as $conditions => $declarations ) {
                $value = CssValueInspector::comparable($this->styleResolver->customProperties->resolve($declarations['text-align'] ?? '', $element));
                if ( in_array($value, array( 'start', 'end', 'left', 'center', 'right', 'justify' ), true) ) {
                    $own[(string) $conditions] = $value;
                }
            }
            $base = $own[''] ?? '';
            unset($own['']);
            $conditional = array_merge(array_map(null, array_keys($own), array_values($own)), $conditional);
            if ( '' !== $base ) {
                $resting = $base;
                break;
            }
        }

        return array() === $conditional ? array() : array( array( '', $resting ), ...$conditional );
    }

    private static function conditionalRule(string $conditions, string $rule): string
    {
        return '' === $conditions ? $rule : $conditions . '{' . $rule . str_repeat('}', substr_count($conditions, '{') + 1);
    }

    /** @param array<string, mixed> $attrs */
    public function registerNativeButtonStyleRule(
        string $marker,
        array $attrs,
        GeneratedSupportStylesheetState $generatedStyles,
        string $inheritedTextAlignment = '',
        ?DOMElement $sourceControl = null
    ): void {
        $style = ArrayField::array($attrs, 'style');
        $declarations = array();
        $guardedDeclarations = array();
        $wrapperDeclarations = array();
        $outerWrapperDeclarations = array();
        $intrinsicWrapperDeclarations = array();
        $conditionalLinkRules = array();
        $logicalCorners = array( 'border-start-start-radius', 'border-start-end-radius', 'border-end-start-radius', 'border-end-end-radius' );
        $hasLogicalCorners = $sourceControl instanceof DOMElement && (
            array() !== $this->styleResolver->authorDeclaredPropertyValues($sourceControl, $logicalCorners)
            || array() !== array_intersect_key(SourceDeclarations::parse($sourceControl->getAttribute('style')), array_flip($logicalCorners))
        );
        // Core serializes the button's own color, border, typography and spacing
        // attributes inline on the link, where they already outrank every
        // non-important rule. They are not restated here: an !important class
        // copy froze the imported paint and silently defeated the owner's own
        // button controls in the editor and on the frontend.
        if ( $sourceControl instanceof DOMElement ) {
            $participation = LayoutParticipation::resolve($sourceControl, $this->styleResolver);
            $sourceDeclarations = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($sourceControl));
            // The presentation allow-list omits `float`, but a floated control
            // is block-level and shrink-to-fit, which decides how its wrapper
            // is sized below.
            $sourceDeclarations += $this->styleResolver->authorViewport->reference($sourceControl, array( 'float' ));
            // Core makes native buttons inherit page typography. Revert only
            // unauthored font longhands to the button's UA values; inline
            // editor typography and authored font resets remain in control.
            if ( FormControlClassifier::isNativeButton($sourceControl) && ! isset($sourceDeclarations['font']) ) {
                // The fallback outranks author rules, so a weight stated only
                // under a media query leaves it out.
                $statesWeight = array() !== $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($sourceControl, array( 'font', 'font-weight' ));
                foreach ( array( 'font-family', 'font-size', 'font-weight' ) as $property ) {
                    if ( ! isset($sourceDeclarations[$property]) && ! ( 'font-weight' === $property && $statesWeight ) ) {
                        $guardedDeclarations[':not([style*="' . $property . '"]):not([style*="font:"])'][] = $property . ':revert';
                    }
                }
            }
            $sourceStructuralDeclarations = $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations(
                $sourceControl,
                $this->styleResolver->structuralPresentationDeclarations($sourceControl)
            );
            // The square-corner fallback is also a radius declaration. It must
            // not recreate a base value when authored conditions own that family.
            $ownsRadius = isset($this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($sourceControl, array('border-radius' => '0'))['border-radius']);
            // Native button attributes preserve only uniform border values. Keep
            // authored side shorthands on the generated link rule so `var()`
            // values retain their width, style, and color after conversion.
            foreach ( array( 'border-top', 'border-right', 'border-bottom', 'border-left' ) as $property ) {
                $value = trim((string) ($sourceDeclarations[$property] ?? ''));
                if ( '' !== $value && ! preg_match('/[{}<>;]/', $value) ) {
                    $declarations[] = $property . ':' . $value . '!important';
                }
            }
            $inlineDeclarations = SourceDeclarations::parse($sourceControl->getAttribute('style'));
            $hasAuthoredWidth = isset($inlineDeclarations['width'])
                || array() !== $this->styleResolver->authorDeclaredPropertyValues($sourceControl, array( 'width' ))
                || array() !== $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($sourceControl, array( 'inline-size' ));
            $definiteAncestorWidth = $hasAuthoredWidth ? '' : $this->definiteAncestorWidth($sourceControl, $sourceDeclarations);
            $stretchingFlex = $this->sourceControlStretchesFlex($sourceDeclarations);
            $height = CssValueInspector::declared($sourceDeclarations, 'height');
            $resolvedBox = $this->styleResolver->resolvedSourceStateDeclarations($sourceControl);
            // Width-fill rules size the source control, not a synthetic carrier.
            // Keep its box model, including the content-box default for links.
            $sourceBoxSizing = $this->sourceBoxSizing($sourceControl, $resolvedBox);
            // An automatic width fills the line with the outer box, so padding must
            // not add to `width:100%`. An authored height keeps its own box model
            // where vertical padding or borders would change it.
            $keepsHeightBox = ( new ButtonStyleResolver() )->heightNeedsControlBox(array( 'box-sizing' => 'content-box' ) + $resolvedBox, 0.0)
                && array() !== $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($sourceControl, array( 'height', 'min-height', 'max-height' ));
            $lineBoxSizing = $keepsHeightBox ? $sourceBoxSizing : 'border-box';
            // The outer wrapper carries the control's margins. An automatic
            // width fills the line inside them; a stated one adds them to it.
            $fillsInsideMargins = $this->hasSideMargins($sourceControl);
            if ( '' !== $definiteAncestorWidth ) {
                if ( ! $fillsInsideMargins ) {
                    $outerWrapperDeclarations[] = 'width:' . $definiteAncestorWidth;
                    $outerWrapperDeclarations[] = 'max-width:100%';
                }
                // core/buttons is a flex row, so the button inside shrinks to
                // its label unless it fills the row too.
                $wrapperDeclarations[] = 'width:100%';
                $declarations[] = 'box-sizing:' . $lineBoxSizing;
                $declarations[] = 'width:100%';
            } elseif ( $stretchingFlex ) {
                // With no source width, a flex share is an outer box size.
                // Only an authored width sizes the source content box.
                $declarations[] = 'box-sizing:' . ($hasAuthoredWidth ? $sourceBoxSizing : 'border-box');
                $declarations[] = 'width:100%';
                $declarations[] = 'max-width:100%';
                $absoluteFill = 'absolute' === CssValueInspector::declared($sourceDeclarations, 'position')
                    && '100%' === CssValueInspector::declared($sourceDeclarations, 'min-width');
                if ( '100%' === $height && ! $absoluteFill ) {
                    $wrapperDeclarations[] = 'height:100%';
                    $declarations[] = 'height:100%!important';
                }
            // An inline-level control sizes to its content, so the wrapper
            // standing in its place has to do the same. A block-level wrapper
            // stretches to its container instead, which both moves the control
            // and steals the width its siblings were sharing. When the control
            // is centered only through inherited text-align, the synthesized
            // core/buttons wrapper restates that centering as flex
            // justification — which needs a wrapper that fills its parent to
            // have room to act, mirroring the full-width block the source
            // centered the control inside of.
            } elseif ( ! $hasAuthoredWidth && ! in_array(CssValueInspector::declared($sourceDeclarations, 'float'), array( '', 'none' ), true) ) {
                // The outer carrier participates in the source float context.
                // Size that float to the decorated link rather than the space
                // left alongside earlier floats (possibly a zero-width slot).
                $outerWrapperDeclarations[] = 'width:fit-content';
                $outerWrapperDeclarations[] = 'max-width:100%';
            } elseif ( ! $hasAuthoredWidth && $this->sourceControlFillsFlowLine($sourceControl, $sourceDeclarations) ) {
                // A block-level control in normal flow spans its container's
                // line. core/buttons is a flex row, which would shrink it to its
                // label instead, so every wrapper layer fills the line.
                if ( ! $fillsInsideMargins ) {
                    $outerWrapperDeclarations[] = 'width:100%';
                    $outerWrapperDeclarations[] = 'max-width:100%';
                }
                $wrapperDeclarations[] = 'width:100%';
                $declarations[] = 'box-sizing:' . $lineBoxSizing;
                $declarations[] = 'width:100%';
            } elseif ( ! $hasAuthoredWidth && $this->sourceControlFillsGridCell($sourceControl, $sourceDeclarations) ) {
                // A block-level control in a grid cell stretches to the cell by
                // default. The wrapper is already a block there, so it needs no
                // width; an intrinsic one would shrink it to its label.
            } elseif ( ! $hasAuthoredWidth && $participation->neutralizeButtonWrapper() && array() !== ($columnStretch = $this->columnFlexStretchByCondition($sourceControl)) ) {
                // The flattened link is the flex item. Where the parent is a
                // stretching column it keeps an auto width and fills the
                // column; elsewhere it shrinks to fit, in source cascade order.
                foreach ( $columnStretch as $conditions => $stretches ) {
                    $width = 'width:' . ($stretches ? 'auto' : 'fit-content');
                    if ( '' === $conditions ) {
                        $declarations[] = $width;
                    } else {
                        $conditionalLinkRules[$conditions] = $width;
                    }
                }
            } elseif ( ! $hasAuthoredWidth && $this->sourceInlineControlFillsGridCell($sourceControl, $sourceDeclarations) ) {
                // A grid item is block-level whatever its display says, so an
                // inline-level control stretches to its cell as well. The
                // wrapper keeps an automatic width and the link fills it.
                // The label now has free space to sit in: Core's unlayered
                // `inline-block` beats a layered author display, so restate a
                // resting flex or grid display that aligns the label.
                $declarations[] = 'box-sizing:border-box';
                $declarations[] = 'width:100%';
                $display = CssValueInspector::declared($sourceDeclarations, 'display');
                $displays = $this->styleResolver->conditionalStyle()->authoredControlPresentation($sourceControl, array( 'display' ));
                if ( in_array($display, array( 'inline-flex', 'inline-grid' ), true) && array( '' ) === array_keys($displays) ) {
                    $declarations[] = 'display:' . $display;
                }
            } elseif ( ! $hasAuthoredWidth && in_array(CssValueInspector::declared($sourceDeclarations, 'display'), array( 'flex', 'inline-flex', 'inline-block', 'inline-grid', 'inline-table' ), true) ) {
                // fit-content already wraps a label within its container; the
                // cap only binds a label that cannot wrap, which the uncapped
                // source control lets overflow.
                $unwrappable = in_array(CssValueInspector::declared($sourceDeclarations, 'white-space'), array( 'nowrap', 'pre' ), true)
                    && '' === CssValueInspector::declared($sourceDeclarations, 'max-width')
                    && array() === $this->styleResolver->authorDeclaredPropertyValues($sourceControl, array( 'max-width' ));
                $fitCap = $unwrappable ? array() : array( 'max-width:100%' );
                if ( in_array($inheritedTextAlignment, array( 'center', 'right' ), true) ) {
                    // A flex or grid item shrinks to its content unless told to
                    // fill. In block flow the wrapper already spans its line,
                    // inside the margins the control's rules may give it; a
                    // 100% width would push it past them and off center. A
                    // right justification needs the same room to act.
                    if ( ! $this->sourceParentIsBlockContainer($sourceControl) ) {
                        $outerWrapperDeclarations[] = 'width:100%';
                        $outerWrapperDeclarations[] = 'max-width:100%';
                    }
                } else {
                    // Shrink to fit without making the whole label the minimum
                    // width of a content-sized parent (for example a grid track).
                    $outerWrapperDeclarations[] = 'width:fit-content';
                    $outerWrapperDeclarations = array_merge($outerWrapperDeclarations, $fitCap);
                }
                $intrinsicWrapperDeclarations[] = 'width:fit-content';
                $intrinsicWrapperDeclarations = array_merge($intrinsicWrapperDeclarations, $fitCap);
                $declarations[] = 'box-sizing:' . $sourceBoxSizing;
                $declarations[] = 'width:fit-content';
                $declarations = array_merge($declarations, $fitCap);
            }
            // User-agent chrome keeps its native frame through the default guard.
            if ( ! in_array('border', $this->savedUserAgentChromeFamilies($sourceControl, $attrs), true)
                && ! $this->sourceControlHasVisibleBorder($sourceControl, $sourceDeclarations) ) {
                if ( '' === trim((string) ($style['border']['style'] ?? '')) ) {
                    $guardedDeclarations[':not([style*="border-style"]):not([style*="border-top-style"])'][] = 'border-style:none!important';
                }
                if ( '' === trim((string) ($style['border']['width'] ?? '')) ) {
                    $guardedDeclarations[':not([style*="border-width"]):not([style*="border-top-width"])'][] = 'border-width:0!important';
                }
            }
            $rootFontSize = $this->styleResolver->typography()->documentRootFontSize($sourceControl) ?? 16.0;
            $controlOwnsHeight = (new ButtonStyleResolver())->heightNeedsControlBox($resolvedBox, CssLength::toPx($height, $rootFontSize) ?? INF, $rootFontSize);
            if (ButtonStyleResolver::sharesAnchorContainer($sourceControl, $this->styleResolver)) {
                // The shared bar cannot provide an individual percentage height.
                $declarations[] = 'box-sizing:' . $sourceBoxSizing;
            } elseif ( $controlOwnsHeight ) {
                // The positioned or padded control owns this size, not its carriers.
                $declarations[] = 'box-sizing:' . $sourceBoxSizing;
            } elseif ( $participation->neutralizeButtonWrapper() ) {
                // The inner save wrapper is flattened. The link keeps its
                // authored height rather than filling a carrier.
            } elseif ( preg_match('/^(?:\d+(?:\.\d+)?|\.\d+)(?:px|em|rem|vh|vw)$/', $height) ) {
                $wrapperDeclarations[] = 'height:100%';
                $declarations[] = 'height:100%!important';
            } elseif (
                '100%' === $height
                && 'absolute' === CssValueInspector::declared($sourceDeclarations, 'position')
                && '100%' === CssValueInspector::declared($sourceDeclarations, 'min-width')
            ) {
                $outerWrapperDeclarations[] = 'height:100%';
                $wrapperDeclarations[] = 'height:100%';
                $declarations[] = 'height:100%!important';
            } elseif ( self::sourceControlPinsToItsWrapper($sourceDeclarations) ) {
                // Pinning fills the wrapper only with an auto width. An explicit
                // width wins over the opposing inset and must keep sizing the link.
                $outerWrapperDeclarations[] = 'height:100%';
                $wrapperDeclarations[] = 'height:100%';
                if ( in_array(CssValueInspector::declared($sourceDeclarations, 'width'), array( '', 'auto' ), true) ) {
                    $declarations[] = 'width:100%!important';
                }
                $declarations[] = 'height:100%!important';
            }
            foreach ( array( 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius' ) as $property ) {
                $value = CssValueInspector::declared($sourceStructuralDeclarations, $property);
                if ( '' !== $value && ! preg_match('/[{}<>;]/', $value) ) {
                    $declarations[] = $property . ':' . $value . '!important';
                }
            }
            if ( $ownsRadius && ( 'a' === strtolower($sourceControl->tagName) || '0' === CssValueInspector::declared($sourceDeclarations, 'border-width') ) && '' === trim((string) ($style['border']['radius'] ?? '')) ) {
                $hasCornerRadius = $hasLogicalCorners;
                foreach ( array( 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius', 'border-start-start-radius', 'border-start-end-radius', 'border-end-start-radius', 'border-end-end-radius' ) as $property ) {
                    if ( '' !== trim((string) ($sourceStructuralDeclarations[$property] ?? '')) ) {
                        $hasCornerRadius = true;
                        break;
                    }
                }
                $sourceRadius = trim((string) ($sourceStructuralDeclarations['border-radius'] ?? ''));
                if ( $hasCornerRadius ) {
                    $sourceRadius = '';
                }
                if ( '' !== $sourceRadius && ! preg_match('/[{}<>;]/', $sourceRadius) ) {
                    // A source shorthand radius is the control's own corner geometry,
                    // so it replaces the theme default rather than being squared off.
                    $declarations[] = 'border-radius:' . $sourceRadius . '!important';
                } elseif ( ! $hasCornerRadius ) {
                    // Anchors have square corners by default; core/button applies
                    // the active theme's radius unless it is neutralized.
                    $declarations[] = 'border-radius:0!important';
                }
            }

            // Native supports consume paint, and author CSS projects class-owned
            // layout. Inline control layout has no stylesheet rule to project;
            // keep it on the saved link, not its synthetic formatting wrappers.
            $inlineProperties = array( 'display', 'flex-direction', 'flex-wrap', 'align-items', 'justify-content', 'gap', 'column-gap', 'row-gap', 'width', 'min-width', 'max-width', 'min-height' );
            if ( $participation->needsAlignedButtonLineBox() ) {
                // These declarations affect the line through the link's margin box.
                array_push($inlineProperties, 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left');
            }
            $inlineLayout = array_intersect_key(SourceDeclarations::inline($sourceControl), array_flip($inlineProperties));
            if ( array() !== $inlineLayout ) {
                $inlineLayout = array_intersect_key(
                    $this->styleResolver->conditionalStyle()->authoredControlPresentation($sourceControl, array_keys($inlineLayout))[''] ?? array(),
                    $inlineLayout
                );
                $inlineLayout = array_map(fn (string $value): string => $this->styleResolver->customProperties->resolve($value, $sourceControl), $inlineLayout);
                $inlineLayout = $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations($inlineLayout);
            }
            foreach ( $inlineLayout as $property => $value ) {
                $declarations[] = $property . ':' . CssValueInspector::withoutImportant($value) . '!important';
            }
            if ( isset($inlineLayout['width']) ) {
                // A source anchor is content-box unless authored otherwise.
                // The width-fill primitive supplies border-box for synthetic
                // carriers; it must not change the padded source control's box.
                $declarations[] = 'box-sizing:' . CssValueInspector::withoutImportant($sourceBoxSizing) . '!important';
            }
        }
        $alignmentRules = array();
        if ( '' !== $inheritedTextAlignment ) {
            $alignmentRules = $sourceControl instanceof DOMElement ? $this->textAlignmentByCondition($sourceControl) : array();
            // The owner's own text alignment outranks the imported one.
            $guardedDeclarations[self::OWNER_TEXT_ALIGNMENT_GUARD][] = 'text-align:' . ( $alignmentRules[0][1] ?? $inheritedTextAlignment ) . '!important';
        }
        $wrapperDisplayRules = '';
        if ( $sourceControl instanceof DOMElement ) {
            $displayRules = $this->styleResolver->conditionalStyle()->authoredControlPresentation($sourceControl, array('display'));
            foreach ( $displayRules as $conditions => $properties ) {
                // A display read from a custom property hides the control as
                // surely as a literal none, so compare the value it resolves to.
                if ( isset($properties['display']) ) {
                    $displayRules[$conditions]['display'] = $this->styleResolver->customProperties->resolve($properties['display'], $sourceControl);
                }
            }
            $hasHiddenState = false;
            foreach ( $displayRules as $properties ) {
                if ( 'none' === CssValueInspector::comparable($properties['display'] ?? '') ) $hasHiddenState = true;
            }
            if ( $hasHiddenState ) {
                // Only the generated wrapper standing in for this single control
                // leaves the parent's layout. A shared buttons row stays visible.
                // While the control shows, a neutralized wrapper stays boxless:
                // the link is the source item and owns its flex and grid sizing.
                $shown = $participation->neutralizeButtonsWrapper() ? 'contents' : 'block';
                // Classes another device lacks can be what hides the control here.
                $live = $this->styleResolver->authorViewport->overlayChanges($sourceControl, 'display')
                    ? array_values(array_intersect(AuthorStyleAnalysis::swappedClasses($sourceControl) ?? array(), SourceDom::classNames($sourceControl)))
                    : array();
                $selector = '.' . $marker . '.' . $marker . '.wp-block-buttons:has(>.' . $marker . '.wp-block-button' . CssIdent::compoundClassSelector($live) . ':only-child)';
                foreach ( $displayRules as $conditions => $properties ) {
                    if ( ! isset($properties['display']) ) continue;
                    $hidden = 'none' === CssValueInspector::comparable($properties['display']);
                    $rule = $selector . '{display:' . ($hidden ? 'none' : $shown) . '!important}';
                    $wrapperDisplayRules .= self::conditionalRule($conditions, $rule);
                }
            }
        }
        if ( array() === $declarations && array() === $guardedDeclarations && '' === $wrapperDisplayRules ) {
            return;
        }

        $outerWrapperRule = array() === $outerWrapperDeclarations
            ? ''
            : '.' . $marker . '.' . $marker . '.wp-block-buttons{' . implode(';', $outerWrapperDeclarations) . '}';
        $wrapperRule = array() === $wrapperDeclarations
            ? ''
            : '.' . $marker . '.' . $marker . '.wp-block-button{' . implode(';', $wrapperDeclarations) . '}';
        $intrinsicWrapperRule = array() === $intrinsicWrapperDeclarations
            ? ''
            : '.' . $marker . '.' . $marker . '.wp-block-button{' . implode(';', $intrinsicWrapperDeclarations) . '}';
        $linkSelector = '.' . $marker . '.' . $marker . '>.wp-block-button__link';
        $linkRules = array() === $declarations ? '' : $linkSelector . '{' . implode(';', $declarations) . '}';
        foreach ( $guardedDeclarations as $guard => $guarded ) {
            $linkRules .= $linkSelector . $guard . '{' . implode(';', $guarded) . '}';
        }
        foreach ( $conditionalLinkRules as $conditions => $declaration ) {
            $linkRules .= self::conditionalRule($conditions, $linkSelector . '{' . $declaration . '}');
        }
        foreach ( array_slice($alignmentRules, 1) as [$conditions, $alignment] ) {
            $linkRules .= self::conditionalRule($conditions, $linkSelector . self::OWNER_TEXT_ALIGNMENT_GUARD . '{text-align:' . $alignment . '!important}');
        }
        $generatedStyles->registerNativeButton($marker, $outerWrapperRule . $wrapperRule . $intrinsicWrapperRule . $linkRules . $wrapperDisplayRules);
    }

    /**
     * A label chain flattened into the button's plain RichText leaves no
     * element for its author rules to reach. Its white-space family is
     * inherited text layout, so it moves to the link that now holds the text.
     */
    public function registerFlattenedButtonLabelTextLayout(string $marker, DOMElement $sourceControl, GeneratedSupportStylesheetState $generatedStyles): void
    {
        $label = trim($sourceControl->textContent ?? '');
        if ( '' === $label ) return;
        $family = array( 'white-space', 'white-space-collapse', 'text-wrap', 'text-wrap-mode', 'text-wrap-style' );
        $resets = array( 'white-space' => array( 'white-space-collapse', 'text-wrap', 'text-wrap-mode', 'text-wrap-style' ), 'text-wrap' => array( 'text-wrap-mode', 'text-wrap-style' ) );
        $resolved = array();
        foreach ( $sourceControl->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || trim($element->textContent ?? '') !== $label ) continue;
            $declarations = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($element));
            foreach ( $declarations as $property => $value ) {
                if ( ! in_array($property, $family, true) ) continue;
                $value = trim(preg_replace('/\s*!important\s*$/i', '', (string) $value) ?? '');
                // Custom properties resolve on the source element; one that does not
                // resolve there is invalid at computed-value time and would only reset
                // the family on the link, so it is not presentation.
                if ( str_contains($value, 'var(') ) $value = trim($this->styleResolver->customProperties->resolve($value, $element));
                if ( str_contains($value, 'var(') ) continue;
                if ( '' === $value || preg_match('/[{}<>;]/', $value) || in_array(strtolower($value), array( 'inherit', 'unset', 'revert', 'revert-layer' ), true) ) continue;
                foreach ( $resets[$property] ?? array() as $longhand ) unset($resolved[$longhand]);
                unset($resolved[$property]);
                $resolved[$property] = $value;
            }
        }
        if ( array() === $resolved ) return;
        $rule = array();
        foreach ( $resolved as $property => $value ) $rule[] = $property . ':' . $value . '!important';
        $generatedStyles->appendNativeButton($marker, '.' . $marker . '.' . $marker . '>.wp-block-button__link{' . implode(';', $rule) . '}');
    }

    /**
     * Restate a source control's own styles on the saved link, where core's
     * button element style would hide them. The weight, one
     * class and one type, beats core's `:root :where(.wp-element-button)` in
     * either print order. It prints before the author stylesheet, so an
     * authored class rule or state such as `a:link` still wins.
     *
     * @param array<string, list<string>> $presentation Declarations per condition stack; the empty key is unconditional.
     */
    public function registerButtonLinkPresentation(string $marker, array $presentation, GeneratedSupportStylesheetState $generatedStyles): void
    {
        $rules = '';
        foreach ( $presentation as $conditions => $declarations ) {
            $rule = ':where(.' . $marker . ')>.wp-block-button__link:not(html){' . implode(';', $declarations) . '}';
            if ( '' !== $conditions ) {
                $rule = $conditions . '{' . $rule . str_repeat('}', substr_count($conditions, '{') + 1);
            }
            $rules .= $rule;
        }
        $generatedStyles->registerButtonLinkPresentation($marker, $rules);
    }

    /**
     * Register the user-agent chrome and default background guards of a
     * core/button and return the classes its wrapper must carry for them:
     * the marker when a rule was registered for it, and the shared class of
     * each chrome family whose revert reads nothing of this button.
     *
     * @param array<string, mixed> $attrs core/button attributes; chrome applies only to a saved `<button>`.
     * @return list<string>
     */
    public function registerNativeButtonChromeGuards(string $marker, DOMElement $sourceControl, GeneratedSupportStylesheetState $generatedStyles, bool $blockHasInlineBackground = false, array $attrs = array()): array
    {
        $families = $this->savedUserAgentChromeFamilies($sourceControl, $attrs);
        [$markerRule, $classes] = array() !== $families
            ? $this->registerNativeButtonUserAgentChrome($marker, $sourceControl, $generatedStyles, $blockHasInlineBackground, $families)
            : array(false, array());
        $chrome = $markerRule ? array_merge(array($marker), $classes) : $classes;
        if ( in_array('background', $families, true) || $blockHasInlineBackground ) return $chrome;
        $sourceDeclarations = SourceDeclarations::parse(
            $this->styleResolver->specificityResolvedPresentationStyle($sourceControl)
        );
        if ( ! $this->sourceControlNeedsDefaultButtonBackgroundGuard($sourceControl, $sourceDeclarations) ) {
            return $chrome;
        }
        $media = $this->sourceBackgroundGuardMedia($sourceControl);
        if ( null === $media ) return $chrome;
        // A preset background (`has-background`) is the block's own fill too.
        $selector = '.' . $marker . '.' . $marker . '>.wp-block-button__link:not([style*="background"]):not(.has-background)';
        foreach ( $this->styleResolver->sourceBackgroundInteractionStates($sourceControl) as $state ) {
            $selector .= ':not(:' . $state . ')';
        }
        $rule = $selector . '{background-color:transparent!important}';
        if ( '' !== $media ) $rule = '@media ' . $media . '{' . $rule . '}';
        $generatedStyles->appendNativeButton($marker, $rule);
        return array_merge(array($marker), $classes);
    }

    /**
     * Whether the core/button saves a `<button>` for a source button painting
     * the user-agent `buttonface` fill. Reverting on a saved anchor would
     * restore the link colours instead of the control chrome.
     *
     * @param array<string, mixed> $attrs
     */
    public function savesUserAgentChrome(DOMElement $sourceControl, array $attrs): bool
    {
        return in_array('background', $this->savedUserAgentChromeFamilies($sourceControl, $attrs), true);
    }

    /**
     * Whether the core/button saves a `<button>` that keeps any family of the
     * user-agent chrome, such as the native border under an authored fill.
     *
     * @param array<string, mixed> $attrs
     */
    public function savesAnyUserAgentChrome(DOMElement $sourceControl, array $attrs): bool
    {
        return array() !== $this->savedUserAgentChromeFamilies($sourceControl, $attrs);
    }

    /**
     * The user-agent chrome families a native source button keeps when the
     * core/button saves a `<button>`; a saved anchor keeps none.
     *
     * @param array<string, mixed> $attrs
     * @return list<string>
     */
    private function savedUserAgentChromeFamilies(DOMElement $sourceControl, array $attrs): array
    {
        return 'button' === strtolower((string) ($attrs['tagName'] ?? ''))
            ? NativeButtonChrome::userAgentFamilies($sourceControl, $this->styleResolver)
            : array();
    }

    /**
     * Revert the theme's button paint to the user-agent chrome the source
     * button rendered with, for each family its author left unstated.
     * Each family yields to an inline block style, so the owner's own button
     * controls still win in the editor. Only the fill reads the button (its
     * authored interaction states), so it alone is keyed to the marker; the
     * border, radius and text reverts are one rule per family, shared by
     * every button carrying that family's class.
     *
     * @param list<string> $families
     * @return array{bool, list<string>} Whether a marker rule was registered, and the shared family classes.
     */
    private function registerNativeButtonUserAgentChrome(string $marker, DOMElement $sourceControl, GeneratedSupportStylesheetState $generatedStyles, bool $blockHasInlineBackground, array $families): array
    {
        $fill = in_array('background', $families, true);
        $markerRule = false;
        if ( $fill && ! $blockHasInlineBackground ) {
            $background = '.' . $marker . '.' . $marker . '>.wp-block-button__link:not([style*="background"]):not(.has-background)';
            // Authored interaction fills stay with their projected selectors.
            foreach ( $this->styleResolver->sourceBackgroundInteractionStates($sourceControl) as $state ) {
                $background .= ':not(:' . $state . ')';
            }
            $generatedStyles->appendNativeButton($marker, $background . '{background-color:revert!important}');
            $markerRule = true;
        }
        $exclusions = array(
            'border-style' => ':not([style*="border-style"]):not([style*="border-top-style"])',
            'border-width' => ':not([style*="border-width"]):not([style*="border-top-width"])',
            'border-color' => ':not([style*="border-color"]):not([style*="border-top-color"]):not(.has-border-color)',
            'border-radius' => ':not([style*="radius"])',
            'color' => ':not(.has-text-color)',
        );
        $classes = array();
        foreach ( NativeButtonChrome::sharedRevertProperties($sourceControl, $this->styleResolver, $families) as $family => $properties ) {
            $class = self::USER_AGENT_CHROME_CLASS . $family;
            $link = '.' . $class . '.' . $class . '>.wp-block-button__link';
            $rule = '';
            foreach ( $properties as $property ) {
                $rule .= $link . $exclusions[$property] . '{' . $property . ':revert!important}';
            }
            $generatedStyles->registerNativeButton($class, $rule);
            $classes[] = $class;
        }
        return array($markerRule, $classes);
    }

    /** @param array<string, string> $sourceDeclarations */
    private function sourceControlNeedsDefaultButtonBackgroundGuard(DOMElement $sourceControl, array $sourceDeclarations): bool
    {
        $background = CssValueInspector::declared($sourceDeclarations, 'background');
        $backgroundColor = CssValueInspector::declared($sourceDeclarations, 'background-color');
        $sourceHasNoFill = '' === $background && '' === $backgroundColor;
        $sourceHasTransparentFill = self::isTransparentBackgroundValue($background)
            || self::isTransparentBackgroundValue($backgroundColor);
        return ( $sourceHasNoFill || $sourceHasTransparentFill ) && ! $this->sourceControlSurfaceIsFilled($sourceControl);
    }

    private function sourceBackgroundGuardMedia(DOMElement $sourceControl): ?string
    {
        $minWidth = null;
        $maxWidth = null;
        $forcedColors = false;
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($sourceControl, 'conditional') as $rule ) {
            $hasPaint = false;
            foreach ( array('background', 'background-color') as $property ) {
                $value = CssValueInspector::comparable((string) ($rule['declarations'][$property] ?? ''));
                if ( '' !== $value && ! self::isTransparentBackgroundValue($value) ) {
                    $hasPaint = true;
                    break;
                }
            }
            if ( ! $hasPaint ) continue;
            // A fill for high-contrast mode says nothing about any other colors.
            if ( array() !== preg_grep('/^@media\s*\(\s*forced-colors\s*:\s*active\s*\)$/i', array_map('trim', array_filter($rule['conditions'] ?? array(), 'is_string'))) ) {
                $forcedColors = true;
                continue;
            }
            foreach ( $rule['conditions'] ?? array() as $condition ) {
                if ( ! is_string($condition) || ! preg_match('/^@media\s*\(\s*(max|min)-width\s*:\s*(\d+(?:\.\d+)?)px\s*\)$/i', trim($condition), $matches) ) return null;
                $value = (float) $matches[2];
                if ( 'max' === strtolower($matches[1]) ) $minWidth = max($minWidth ?? 0, (int) floor($value) + 1);
                else $maxWidth = min($maxWidth ?? PHP_INT_MAX, (int) ceil($value) - 1);
            }
        }
        if ( null !== $minWidth && null !== $maxWidth && $minWidth > $maxWidth ) return null;
        return implode(' and ', array_filter(array(
            null !== $minWidth ? '(min-width:' . $minWidth . 'px)' : '',
            null !== $maxWidth ? '(max-width:' . $maxWidth . 'px)' : '',
            $forcedColors ? '(forced-colors:none)' : '',
        )));
    }


    /**
     * Whether the control renders a fill at the desktop reference viewport.
     *
     * A builder can serialise a control's fill behind a width query, which the
     * static view does not see. The generated link paints over the wrapper that
     * carries that fill, so neutralizing it would hide what the document renders
     * with. This is a classification signal, never a projected value.
     */
    private function sourceControlSurfaceIsFilled(DOMElement $sourceControl): bool
    {
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($sourceControl, 'static') as $rule ) {
            foreach ( array('background', 'background-color') as $property ) {
                $value = CssValueInspector::comparable((string) ($rule['declarations'][$property] ?? ''));
                if ( '' !== $value && ! self::isTransparentBackgroundValue($value) ) return true;
            }
        }
        $declarations = SourceDeclarations::parse(
            $this->styleResolver->conditionalStyle()->controlSurfaceResolvedStyle($sourceControl)
        );
        foreach ( array( 'background', 'background-color' ) as $property ) {
            $value = CssValueInspector::declared($declarations, $property);
            if ( '' === $value || preg_match('/^(?:0(?:px)?(?:\s+0(?:px)?)*|none|transparent|initial|inherit|unset|revert)(?:\s+none)?$/', $value)
                || self::isTransparentBackgroundValue($value)
            ) {
                continue;
            }

            return true;
        }

        return false;
    }

    private static function isTransparentBackgroundValue(string $value): bool
    {
        return (bool) preg_match('/^(?:0(?:px)?(?:\s+0(?:px)?)*|none|transparent)(?:\s+none)?$/', $value)
            || (bool) preg_match('/^(?:rgba|hsla)\(\s*[^,]+,\s*[^,]+,\s*[^,]+,\s*0(?:\.0+)?%?\s*\)$/i', $value)
            || (bool) preg_match('/^(?:rgb|hsl)\(\s*[^\/]+\/\s*0(?:\.0+)?%?\s*\)$/i', $value);
    }

    /**
     * Whether the control is pinned to every edge of its containing block.
     *
     * @param array<string, string> $sourceDeclarations
     */
    private static function sourceControlPinsToItsWrapper(array $sourceDeclarations): bool
    {
        if ( 'absolute' !== CssValueInspector::declared($sourceDeclarations, 'position') ) {
            return false;
        }
        $inset = CssValueInspector::declared($sourceDeclarations, 'inset');
        if ( 1 === preg_match('/^0(?:px)?(?:\s+0(?:px)?){0,3}$/', $inset) ) {
            return true;
        }
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $edge ) {
            if ( 1 !== preg_match('/^0(?:px)?$/', CssValueInspector::declared($sourceDeclarations, $edge)) ) {
                return false;
            }
        }

        return true;
    }

    public function registerDirectFlexButton(string $marker, DOMElement $control, GeneratedSupportStylesheetState $generatedStyles): void
    {
        $parent = $control->parentNode;
        $parentStyle = $this->parentControlSurfaceStyle($control);
        $isColumn = str_starts_with(CssValueInspector::declared($parentStyle, 'flex-direction'), 'column');
        $stretchesCrossAxis = $isColumn && $this->columnFlexChildStretches($parentStyle, $control);
        $wrapper = ':where(.' . $marker . '.wp-block-buttons)';
        $button = ':where(.' . $marker . '.wp-block-buttons)>:where(.' . $marker . '.wp-block-button)';
        $link = $button . '>:where(.wp-block-button__link)';
        if ( LayoutParticipation::resolve($control, $this->styleResolver)->intrinsicRatioItem ) {
            // The link must remain the column flex item: its multiline content
            // height feeds the preferred aspect ratio before the percentage
            // minimum is applied. A block carrier breaks that sizing cycle.
            // Core's fixed minimum height also disables the flex item's
            // content-based automatic minimum; restore it along with auto height.
            $intrinsicWidth = CssValueInspector::comparable((string) ($this->styleResolver->resolvedSourceStateDeclarations($control)['width'] ?? 'min-content'));
            $generatedStyles->registerDirectFlexButton(
                $marker,
                $wrapper . '{display:contents!important}'
                    . $button . '{display:contents!important}'
                    . $link . '{box-sizing:border-box;width:' . $intrinsicWidth . '!important;height:auto!important;min-height:auto!important;word-break:normal!important;overflow-wrap:inherit!important}'
            );
            return;
        }
        // The outer box participates in the authored parent, including its live
        // responsive cross-axis stretching. Intrinsic widths resolved at the
        // reference viewport must not pin it when that parent becomes a column.
        $hasWidth = array() !== ($this->styleResolver->authorDeclaredPropertyValues($control, array('width'))['width'] ?? array());
        // The flex-row fills below size the link's border box to its carrier.
        // A content-box source anchor without an authored size renders the
        // same border box, but the native link rule restates that content
        // box, which would add the padding a second time on both axes.
        $sizeAxes = array('width', 'height', 'min-height', 'max-height');
        $authoredSizes = array_merge(
            array_merge(...array_values($this->styleResolver->authorDeclaredPropertyValues($control, $sizeAxes)) ?: array(array())),
            array_map(CssValueInspector::comparable(...), array_values(array_intersect_key(SourceDeclarations::parse($control->getAttribute('style')), array_flip($sizeAxes))))
        );
        $fillsBorderBox = ! $hasWidth
            && array() === array_diff($authoredSizes, array('auto', 'none', '0', 'initial', 'unset'));
        $parentDisplays = array((string) ($parentStyle['display'] ?? ''));
        if ( $parent instanceof DOMElement ) {
            $parentDisplays = array_merge($parentDisplays, array_values($this->styleResolver->conditionalStyle()->conditionalDisplayRules($parent)));
        }
        $isFlex = (bool) array_intersect(array_map(CssValueInspector::comparable(...), $parentDisplays), array('flex', 'inline-flex'));
        $isGrid = in_array(CssValueInspector::declared($parentStyle, 'display'), array('grid', 'inline-grid'), true);
        $controlStyle = SourceDeclarations::parse($this->styleResolver->conditionalStyle()->controlSurfaceResolvedStyle($control));
        $alignment = CssValueInspector::comparable((string) ($controlStyle['align-self'] ?? 'auto'));
        if ( 'auto' === $alignment ) $alignment = CssValueInspector::comparable((string) ($parentStyle['align-items'] ?? 'normal'));
        $stretchesHeight = $isGrid
            && in_array($alignment, array('normal', 'stretch'), true)
            && in_array(CssValueInspector::comparable((string) ($controlStyle['height'] ?? 'auto')), array('', 'auto'), true);
        // A grid item's stretched track height reaches the link through flex
        // carriers, since a percentage height cannot resolve against the
        // auto-height block wrapper. Flex rows keep the height:100% path.
        $stretchRule = $stretchesHeight
            ? $wrapper . '{display:flex!important;align-items:stretch!important}'
                . $button . '{display:flex!important;flex-direction:row;align-items:stretch!important;width:100%;flex:1}'
                . $link . '{height:auto!important}'
            : '';
        // A flex or grid item is block-level, so the source control sat on no
        // line. A block carrier would put the inline-block link on one, whose
        // strut adds the parent's line height below the link's baseline.
        // Where the parent lays out as a block, the link does sit on a line.
        $carrier = static fn (string $display): string => 1 === preg_match('/^(?:inline-)?(?:flex|grid)$/', $display)
            ? 'display:flex!important;flex-direction:column'
            : 'display:block!important';
        $parentRules = $parent instanceof DOMElement ? $this->styleResolver->conditionalStyle()->authoredControlPresentation($parent, array( 'display', 'flex-direction', 'flex-flow' )) : array();
        $displays = array();
        foreach ( $parentRules as $conditions => $declarations ) {
            $displays[$conditions] = CssValueInspector::comparable($this->styleResolver->customProperties->resolve($declarations['display'] ?? '', $parent));
        }
        $conditionalDisplays = array_diff(array_diff_key($displays, array( '' => true )), array( '', 'none' ));
        $carrierDisplay = $carrier(array() === $conditionalDisplays ? 'flex' : ($displays[''] ?? ''));
        $conditionalCarriers = '';
        foreach ( $stretchesHeight ? array() : $conditionalDisplays as $conditions => $display ) {
            $conditionalCarriers .= $conditions . '{' . $button . '{' . $carrier($display) . '}' . str_repeat('}', substr_count($conditions, '{') + 1);
        }
        // The wrapper stands in for the source control as its parent's flex or
        // grid item. When the source kept CSS's automatic minimum size, the
        // wrapper must keep it too: zeroing it lets the row shrink below its
        // nowrap labels, which lowers an ancestor grid item's min-content
        // contribution and shifts `fr` tracks away from the source resolution.
        $wrapperFloor = self::sourceControlKeepsAutomaticMinimum(
            $controlStyle,
            $this->styleResolver->authorStructuralDeclarations($control)
        ) ? '' : ';min-width:0';
        // Core's link `word-break:break-word` (`overflow-wrap:anywhere` in
        // newer releases) turns every character into a soft wrap opportunity,
        // so the wrapper's min-content contribution collapses to one glyph and
        // a squeezed row stacks the label letter by letter. Restore the
        // source's line breaking at Core's weight; this sheet follows Core's,
        // and an authored value projected onto the link still outranks it.
        $generatedStyles->registerDirectFlexButton(
            $marker,
            $wrapper . '{display:block!important;gap:0!important' . $wrapperFloor . '}'
                . $button . '{' . $carrierDisplay . ';margin:0!important;min-width:0' . ($stretchesCrossAxis ? ';width:100%!important' : '') . '}'
                . $link . '{box-sizing:border-box' . ($stretchesCrossAxis ? ';width:100%!important' : '') . '}'
                . $button . '>.wp-block-button__link{word-break:normal;overflow-wrap:inherit}'
                . ($hasWidth || ! $isFlex ? '' : $wrapper . '{width:auto!important}')
                . ($isGrid ? $button . '{width:100%}' : '')
                . ($isFlex ? $button . '{' . (! $isColumn || $stretchesCrossAxis ? 'width:100%!important;' : '') . 'height:100%}' . $link . '{' . ($fillsBorderBox ? 'box-sizing:border-box!important;' : '') . (! $hasWidth && (! $isColumn || $stretchesCrossAxis) ? 'width:100%!important;' : '') . 'height:100%}' : '')
                . $conditionalCarriers
                . $stretchRule
                . ($isFlex && ($hasWidth || isset(SourceDeclarations::inline($control)['width'])) ? $this->growingLinkRules($control, $parentRules, $button, $link) : '')
                . $this->shrinkWeightRules($control, $wrapper, $button)
        );
    }

    /**
     * A flex item shrinks in proportion to its content box: the source
     * control's padding and border never shrink. In the import they sit on the
     * link while the unpadded wrapper is the flex item, so the wrapper gives
     * up more of the row than the control did. Pad the wrapper by the same
     * amount, inside its authored or automatic outer size, and let the button
     * box reach back over that padding. The two cancel, so only the shrink weight changes: a button that does not shrink
     * keeps its box, whatever the parent's direction or wrapping.
     */
    private function shrinkWeightRules(DOMElement $control, string $wrapper, string $button): string
    {
        if ( ! $this->shrinksInFlexRow($control) ) {
            return '';
        }
        $sides = array( 'padding', 'padding-right', 'padding-left' );
        foreach ( array( 'border', 'border-right', 'border-left' ) as $border ) {
            array_push($sides, $border, $border . '-width', $border . '-style');
        }
        $resting = $this->styleResolver->resolvedSourceStateDeclarations($control);
        $rules = '';
        $restingEdges = '0px';
        foreach ( array_merge(array( '' => array() ), $this->styleResolver->conditionalStyle()->authoredControlPresentation($control, $sides)) as $conditions => $declarations ) {
            $edges = $this->inlineEdges($control, '' === $conditions ? $resting : array_merge($resting, $declarations));
            if ( null === $edges ) {
                return '';
            }
            if ( '' === $conditions ) {
                $restingEdges = $edges;
            }
            if ( $edges === $restingEdges && ('' !== $conditions ? ! str_contains($rules, '@') : '0px' === $edges) ) {
                continue;
            }
            $rules .= self::conditionalRule($conditions, $wrapper . '{box-sizing:border-box;padding-right:' . $edges . '}'
                . $button . '{width:auto!important;max-width:none!important;margin-right:calc(-1*' . $edges . ')!important}');
        }

        return $rules;
    }

    /**
     * Whether some author condition makes the control an item, beside other
     * content, of a flex row that shrinks its items.
     */
    private function shrinksInFlexRow(DOMElement $control): bool
    {
        $parent = $control->parentNode;
        if ( ! $parent instanceof DOMElement || trim($parent->textContent) === trim($control->textContent) ) {
            return false;
        }
        $authored = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($control, array( 'flex', 'flex-shrink', 'white-space' ));
        // A label that never wraps, or a zero shrink factor, holds its width.
        foreach ( array( 'white-space' => array( 'nowrap', 'pre' ), 'flex-shrink' => array( '0' ), 'flex' => array( 'none' ) ) as $property => $rigid ) {
            $values = array_map(CssValueInspector::comparable(...), $authored[$property] ?? array());
            if ( array() !== $values && array() === array_diff($values, $rigid) ) {
                return false;
            }
        }
        $groups = $this->styleResolver->conditionalStyle()->authoredControlPresentation($parent, array( 'display', 'flex-direction', 'flex-wrap', 'flex-flow' ));
        foreach ( $groups as $declarations ) {
            $flow = array_merge($groups[''] ?? array(), $declarations);
            $direction = CssValueInspector::declared($flow, 'flex-direction') . ' ' . CssValueInspector::declared($flow, 'flex-flow');
            $wrap = CssValueInspector::declared($flow, 'flex-wrap') . ' ' . CssValueInspector::declared($flow, 'flex-flow');
            if ( in_array(CssValueInspector::comparable($this->styleResolver->customProperties->resolve($flow['display'] ?? '', $parent)), array( 'flex', 'inline-flex' ), true)
                && ! str_contains($direction, 'column')
                && 1 !== preg_match('/(?:^|\s)wrap/', $wrap) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The control's inline padding and border as one length that computes the
     * same on every box around the link, or null when it cannot.
     *
     * @param array<string, string> $style
     */
    private function inlineEdges(DOMElement $control, array $style): ?string
    {
        $style = array_map(fn (string $value): string => $this->styleResolver->customProperties->resolve($value, $control), $style);
        $lengths = ButtonDeclarationRouting::paddingAndBorderLengths($style, array( 1, 3 ));
        if ( null === $lengths ) {
            return null;
        }
        $root = $this->styleResolver->typography()->documentRootFontSize($control) ?? 16.0;
        $fontSize = CssLength::toPx($this->styleResolver->typography()->inheritedFontSize($control), $root);
        $px = 0.0;
        $fluid = array();
        foreach ( $lengths as $length ) {
            // A length that is the same at two viewport sizes is a fixed one.
            $size = CssFluidLength::evaluate($length, 1000.0, 1000.0, null, $fontSize, $root);
            if ( null !== $size && $size === CssFluidLength::evaluate($length, 500.0, 700.0, null, $fontSize, $root) ) {
                $px += $size;
            } elseif ( 1 === preg_match('/%|[0-9](?:em|ex|ch|lh|cap|ic)\b|var\(/i', $length) ) {
                // Relative to the link's own font or to a different containing block.
                return null;
            } else {
                $fluid[] = $length;
            }
        }
        if ( array() === $fluid || 0.0 !== $px ) {
            array_unshift($fluid, CssLength::format($px));
        }

        return 1 === count($fluid) ? $fluid[0] : 'calc(' . implode(' + ', $fluid) . ')';
    }

    /**
     * A growing flex item is wider than its own width, but only its wrapper is
     * the flex item: the link inside keeps the authored width. The inner
     * carrier takes the parent's main axis and the link the control's growth,
     * each under its own author conditions, so the link fills the wrapper
     * exactly where the source control grew.
     *
     * @param array<string, array<string, string>> $parentRules
     */
    private function growingLinkRules(DOMElement $control, array $parentRules, string $button, string $link): string
    {
        $growth = array();
        foreach ( $this->styleResolver->conditionalStyle()->authoredControlPresentation($control, array( 'flex', 'flex-grow' )) as $conditions => $declarations ) {
            // Declarations are in cascade order, and the shorthand resets the longhand.
            $value = end($declarations);
            if ( false !== $value ) {
                $growth[$conditions] = CssValueInspector::growsAsFlexItem($this->styleResolver->customProperties->resolve($value, $control));
            }
        }
        if ( ! in_array(true, $growth, true) ) {
            return '';
        }
        $rules = '';
        $resting = array();
        foreach ( $parentRules as $conditions => $declarations ) {
            $display = CssValueInspector::comparable($this->styleResolver->customProperties->resolve($declarations['display'] ?? $resting['display'] ?? '', $control));
            unset($declarations['display']);
            $direction = CssValueInspector::comparable((string) (end($declarations) ?: $resting['direction'] ?? ''));
            if ( '' === $conditions ) {
                $resting = array( 'display' => $display, 'direction' => $direction );
            }
            // A row stretches the link to its height; Core's `height:100%`
            // would add a content-box link's padding to it.
            $isRow = in_array($display, array( 'flex', 'inline-flex' ), true) && ! str_contains($direction, 'column');
            $rules .= self::conditionalRule($conditions, $button . '{flex-direction:' . ($isRow ? 'row' : 'column') . '}' . $button . '>.wp-block-button__link{height:' . ($isRow ? 'auto' : '100%') . '}');
        }
        foreach ( $growth as $conditions => $grows ) {
            $rules .= self::conditionalRule($conditions, $link . '{flex-grow:' . ($grows ? '1' : '0') . '}');
        }

        return $rules;
    }

    /**
     * Whether the control is an item of a flex column that stretches it
     * across the column's cross axis ({@see self::columnFlexChildStretches()}),
     * so the box standing in for it must fill the column rather than hug its
     * label. Shared by the direct-flex repair (outer wrapper participates)
     * and the flattened-wrapper source-box modifiers (link participates).
     */
    public function stretchesAcrossColumnFlex(DOMElement $control): bool
    {
        if ( LayoutParticipation::FLEX_ITEM !== LayoutParticipation::resolve($control, $this->styleResolver)->context ) {
            return false;
        }
        $parentStyle = $this->parentControlSurfaceStyle($control);

        return in_array(CssValueInspector::declared($parentStyle, 'display'), array( 'flex', 'inline-flex' ), true)
            && str_starts_with(CssValueInspector::declared($parentStyle, 'flex-direction'), 'column')
            && $this->columnFlexChildStretches($parentStyle, $control);
    }

    /**
     * Whether the control's parent is a flex column or a grid that stretches
     * it, per author condition stack of the parent ('' is the resting rule). A
     * `flex-col sm:flex-row` row stretches its items on phones only, which the
     * reference-viewport answer of {@see self::stretchesAcrossColumnFlex()}
     * cannot see; a column that becomes a grid at a breakpoint keeps filling
     * its track there. Empty unless some condition stretches the control.
     *
     * @return array<string, bool> Keys are condition stacks joined by `{`.
     */
    public function columnFlexStretchByCondition(DOMElement $control): array
    {
        $parent = $control->parentNode;
        if ( ! $parent instanceof DOMElement || LayoutParticipation::FLEX_ITEM !== LayoutParticipation::resolve($control, $this->styleResolver)->context ) {
            return array();
        }
        $groups = $this->styleResolver->conditionalStyle()->authoredControlPresentation($parent, array( 'display', 'flex-direction', 'align-items', 'justify-items' ));
        $stretches = array();
        foreach ( $groups as $conditions => $declarations ) {
            $style = array_merge($groups[''] ?? array(), $declarations);
            $display = CssValueInspector::declared($style, 'display');
            $stretches[$conditions] = in_array($display, array( 'grid', 'inline-grid' ), true)
                ? $this->gridChildStretches($style, $control)
                : in_array($display, array( 'flex', 'inline-flex' ), true)
                    && str_starts_with(CssValueInspector::declared($style, 'flex-direction'), 'column')
                    && $this->columnFlexChildStretches($style, $control);
        }

        return in_array(true, $stretches, true) ? $stretches : array();
    }

    /**
     * Which axis the parent lays out on is a classification question, and it
     * has to be answered at the reference viewport the rest of the geometry
     * is resolved for. The resting view sees only the mobile-first value, so
     * a `flex-col md:flex-row` container reads as a column, its children read
     * as cross-axis stretched, and a content-sized control gets pinned to
     * `width:100%` for a column it is not in at the width being rendered.
     *
     * @return array<string, string>
     */
    private function parentControlSurfaceStyle(DOMElement $control): array
    {
        $parent = $control->parentNode;

        return $parent instanceof DOMElement
            ? SourceDeclarations::parse($this->styleResolver->conditionalStyle()->controlSurfaceResolvedStyle($parent))
            : array();
    }

    /**
     * Whether a flex column's cross axis (its children's inline size) resolves
     * to `stretch` -- the CSS default, since `align-items: normal` computes to
     * `stretch` for flex items -- so a content-sized native button should be
     * widened to fill the row the way its source anchor was. The parent's
     * `align-items` governs this unless the control itself opts out with a
     * non-stretch `align-self`; either one naming a keyword alignment
     * (`center`, `flex-start`, `flex-end`, `baseline`, ...) means the source
     * anchor sized to its own content instead of the row, and the button must
     * keep hugging its label rather than stretching to the container width.
     * Stretch also requires an automatic cross size: an authored non-auto
     * width keeps its own sizing regardless of the alignment keywords.
     *
     * @param array<string, string> $parentStyle
     */
    private function columnFlexChildStretches(array $parentStyle, DOMElement $control): bool
    {
        $width = CssValueInspector::declared($this->styleResolver->resolvedSourceStateDeclarations($control), 'width');
        if ( ! in_array($width, array( '', 'auto' ), true) ) {
            return false;
        }

        $alignSelf = CssValueInspector::comparable(
            (string) ($this->styleResolver->structuralPresentationDeclarations($control)['align-self'] ?? '')
        );
        if ( '' !== $alignSelf && ! in_array($alignSelf, array( 'stretch', 'auto', 'normal' ), true) ) {
            return false;
        }

        $alignItems = CssValueInspector::declared($parentStyle, 'align-items');

        return '' === $alignItems || in_array($alignItems, array( 'stretch', 'normal' ), true);
    }

    /**
     * Whether a grid item fills its track's inline size: `justify-self` and
     * the parent's `justify-items` both resolve to the stretching default,
     * and the control has an automatic width.
     *
     * @param array<string, string> $parentStyle
     */
    private function gridChildStretches(array $parentStyle, DOMElement $control): bool
    {
        $width = CssValueInspector::declared($this->styleResolver->resolvedSourceStateDeclarations($control), 'width');
        $justifySelf = CssValueInspector::comparable(
            (string) ($this->styleResolver->structuralPresentationDeclarations($control)['justify-self'] ?? '')
        );
        if ( ! in_array($width, array( '', 'auto' ), true) || ! in_array($justifySelf, array( '', 'auto', 'normal', 'stretch' ), true) ) {
            return false;
        }

        return in_array(CssValueInspector::declared($parentStyle, 'justify-items'), array( '', 'normal', 'stretch', 'legacy' ), true);
    }

    /**
     * Whether the source control keeps CSS's automatic minimum size in its
     * parent's flex/grid track sizing: a `min-width` of `auto` (or none at
     * all) with visible overflow resolves the item's minimum to its own
     * min-content size. The participating wrapper inherits that floor by
     * simply staying at `min-width:auto` — the same default the source anchor
     * had — so an ancestor track keeps resolving to the source minimum.
     *
     * When the source itself suppressed the automatic minimum — an explicit
     * zero `min-width`, or an inline-axis `overflow` other than `visible` —
     * the wrapper must restate `min-width:0`, because the authored zero rides
     * the projected link rule and a fresh wrapper box would otherwise floor at
     * its content. A nonzero explicit `min-width` also rides the link, where
     * it raises the chain floor above min-content, so the wrapper needs no
     * declaration of its own. A `var()` value cannot be proven zero
     * statically and keeps the source default, mirroring
     * {@see self::sourceControlHasVisibleBorder()}.
     *
     * `min-width` is read from the resting reference-viewport cascade.
     * `overflow` never reaches that cascade (it is outside the
     * classification allow-list), so it is read from the raw author
     * declaration stream, where any viewport stating a clipping inline-axis
     * overflow suppresses the automatic minimum.
     *
     * @param array<string, string> $restingDeclarations
     * @param array<string, string> $authorDeclarations
     */
    private static function sourceControlKeepsAutomaticMinimum(array $restingDeclarations, array $authorDeclarations): bool
    {
        $minWidth = CssValueInspector::declared($restingDeclarations, 'min-width');
        if ( '' !== $minWidth && 'auto' !== $minWidth && ! str_contains($minWidth, 'var(') ) {
            return CssValueInspector::isNonZero($minWidth);
        }
        foreach ( array( 'overflow', 'overflow-x' ) as $property ) {
            $overflow = strtolower(trim((string) ($restingDeclarations[$property] ?? $authorDeclarations[$property] ?? '')));
            if ( '' === $overflow || str_contains($overflow, 'var(') ) {
                continue;
            }
            // The shorthand's first token is the inline axis that governs
            // min-width; any other value there than `visible` (or a keyword
            // that computes to it) zeroes the automatic minimum.
            $inlineAxis = preg_split('/\s+/', $overflow) ?: array( '' );
            if ( '' !== $inlineAxis[0] && ! in_array($inlineAxis[0], array( 'visible', 'unset', 'initial', 'inherit', 'revert' ), true) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Neutralized wrappers are `display:contents`, so the link is the box that
     * participates in the source layout and carries the width itself. Restating
     * `display:block` on those wrappers would reinstate boxes the source never
     * had and stop the link from stretching across its grid or flex line.
     * A layout item's carrier display is {@see self::registerDirectFlexButton()}'s.
     * The carrier of an inline-level control stays inline-level: vertical
     * margins collapse between blocks, never around a box on a line.
     */
    public function registerButtonWidth(string $marker, int $width, GeneratedSupportStylesheetState $generatedStyles, ?LayoutParticipation $participation): void
    {
        $wrapper = ':where(.' . $marker . '.wp-block-buttons)';
        $button = ':where(.' . $marker . '.wp-block-buttons)>:where(.' . $marker . '.wp-block-button)';
        $link = $button . '>:where(.wp-block-button__link)';
        $rule = true === $participation?->neutralizeButtonWrapper()
            ? $link . '{box-sizing:border-box;width:' . (string) $width . '%!important}'
            : ( 100 !== $width
            ? $button . '{width:' . (string) $width . '%!important}' . $link . '{box-sizing:border-box;width:100%!important}'
            : $wrapper . '{display:' . (true === $participation?->blockCarriesInlineLevelBox ? 'inline-block' : 'block') . '!important;gap:0!important;width:100%!important}'
                . $button . '{' . (true === $participation?->needsDirectFlexRepair() ? '' : 'display:block!important;') . 'margin:0!important;width:100%!important}'
                . $link . '{box-sizing:border-box;width:100%!important}' );
        $generatedStyles->registerButtonWidth($marker, $rule);
    }

    /**
     * Decide whether the source contributes any visible border, including
     * conditional author rules and physical or logical border longhands. The
     * neutralizer must only fire when none of them do — a stale `border: 0`
     * reset must not force-kill a real border declared later in the cascade
     * through longhands, which is exactly what happens with `var()`-driven
     * custom-property borders. A longhand whose value references `var(...)`
     * cannot be proven zero statically, so it is treated as visible.
     *
     * @param array<string, string> $sourceDeclarations
     */
    private function sourceControlHasVisibleBorder(DOMElement $sourceControl, array $sourceDeclarations): bool
    {
        $sides = array( 'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-inline', 'border-inline-start', 'border-inline-end', 'border-block', 'border-block-start', 'border-block-end' );
        $properties = $sides;
        foreach ( $sides as $side ) {
            $properties[] = $side . '-width';
            $properties[] = $side . '-style';
        }
        // This is only a reset guard, not presentation projection: a border at
        // any condition must stay under author ownership, even off-reference.
        $conditional = $this->styleResolver->conditionalStyle()->conditionalAuthorDeclaredPropertyValues($sourceControl, $properties);
        // Logical properties are not all in the classification cascade's allow-list.
        $logicalProperties = array_values(array_filter($properties, static fn (string $property): bool => str_starts_with($property, 'border-inline') || str_starts_with($property, 'border-block')));
        $declared = array_merge($conditional, $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($sourceControl, $logicalProperties));
        foreach ( $declared as $property => $values ) {
            foreach ( $values as $value ) {
                if ( self::borderDeclarationsHaveVisibleBorder(array($property => $value)) ) {
                    return true;
                }
            }
        }

        return self::borderDeclarationsHaveVisibleBorder($sourceDeclarations);
    }

    /** @param array<string, mixed> $sourceDeclarations */
    private static function borderDeclarationsHaveVisibleBorder(array $sourceDeclarations): bool
    {
        $sides = array( 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-inline', 'border-inline-start', 'border-inline-end', 'border-block', 'border-block-start', 'border-block-end' );
        $widths = array_merge(array('border-width'), array_map(static fn (string $side): string => $side . '-width', $sides));
        $styles = array_merge(array('border-style'), array_map(static fn (string $side): string => $side . '-style', $sides));
        // A reset can pair border-style:solid with zero width. Style alone
        // cannot paint a border; only later nonzero side widths can override it.
        $width = CssValueInspector::declared($sourceDeclarations, 'border-width');
        if ( '' !== $width && 1 === preg_match('/^0(?:px)?(?:\s+0(?:px)?){0,3}$/', $width) ) {
            $nonzeroSide = false;
            foreach ( array_diff($widths, array('border-width')) as $property ) {
                $value = CssValueInspector::declared($sourceDeclarations, $property);
                $nonzeroSide = $nonzeroSide || ('' !== $value && CssValueInspector::isNonZero($value));
            }
            foreach ( array_merge(array('border'), $sides) as $property ) {
                $value = CssValueInspector::declared($sourceDeclarations, $property);
                $nonzeroSide = $nonzeroSide || ('' !== $value && self::borderSideShorthandIsVisible($value));
            }
            if ( ! $nonzeroSide ) {
                return false;
            }
        }
        $shorthand = CssValueInspector::declared($sourceDeclarations, 'border');
        if ( '' !== $shorthand && ! preg_match('/^(?:0(?:px)?|none)$/', $shorthand) ) {
            return true;
        }

        foreach ( $sides as $property ) {
            $value = CssValueInspector::declared($sourceDeclarations, $property);
            if ( '' !== $value && self::borderSideShorthandIsVisible($value) ) {
                return true;
            }
        }

        foreach ( $widths as $property ) {
            $value = CssValueInspector::declared($sourceDeclarations, $property);
            if ( '' !== $value && ( str_contains($value, 'var(') || str_contains($value, 'calc(') || CssValueInspector::isNonZero($value) ) ) {
                return true;
            }
        }

        foreach ( $styles as $property ) {
            $value = CssValueInspector::declared($sourceDeclarations, $property);
            if ( '' === $value ) {
                continue;
            }
            if ( str_contains($value, 'var(') ) {
                return true;
            }
            foreach ( preg_split('/\s+/', $value) ?: array() as $token ) {
                if ( '' !== $token && ! in_array($token, array( 'none', 'hidden' ), true) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A `border-top|right|bottom|left` shorthand value is visible unless it resolves to no width or a `none`/`hidden` style. */
    private static function borderSideShorthandIsVisible(string $value): bool
    {
        if ( str_contains($value, 'var(') || str_contains($value, 'calc(') ) {
            return true;
        }
        if ( preg_match('/^(?:0(?:px)?|none)$/', $value) ) {
            return false;
        }
        $styleKeywords = array( 'none', 'hidden', 'dotted', 'dashed', 'solid', 'double', 'groove', 'ridge', 'inset', 'outset' );
        $styleToken = null;
        foreach ( CssValueSplitter::splitTopLevelWhitespace($value) as $token ) {
            $token = strtolower($token);
            if ( in_array($token, $styleKeywords, true) ) {
                $styleToken = $token;
                break;
            }
        }
        // No explicit style component means the shorthand resets border-*-style to its
        // initial value of `none`, so the side has no visible border.
        return null !== $styleToken && ! in_array($styleToken, array( 'none', 'hidden' ), true);
    }

    /**
     * A display:block control whose parent lays it out in normal block flow.
     *
     * @param array<string, string> $sourceDeclarations
     */
    private function sourceControlFillsFlowLine(DOMElement $sourceControl, array $sourceDeclarations): bool
    {
        // `display:flex` and friends are block-level too: they span the line
        // exactly like a block. Only the `inline-*` forms size to content.
        // The automatic width of a native button is fit-content whatever its
        // display says, so only other controls span the line.
        if ( FormControlClassifier::isNativeButton($sourceControl)
            || ! in_array(CssValueInspector::declared($sourceDeclarations, 'display'), array( 'block', 'flex', 'grid', 'table' ), true) ) {
            return false;
        }
        $float = CssValueInspector::declared($sourceDeclarations, 'float');
        $position = CssValueInspector::declared($sourceDeclarations, 'position');
        if ( in_array($float, array( 'left', 'right' ), true) || in_array($position, array( 'absolute', 'fixed' ), true) ) {
            return false;
        }
        $parent = $sourceControl->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }
        $parentDisplay = CssValueInspector::comparable((string) (SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($parent))['display'] ?? 'block'));
        return in_array($parentDisplay, array( '', 'block', 'flow-root', 'list-item' ), true);
    }

    /** Whether the control has a left or right margin other than zero or `auto` at any viewport. */
    private function hasSideMargins(DOMElement $sourceControl): bool
    {
        $margins = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport(
            $sourceControl,
            array( 'margin', 'margin-left', 'margin-right', 'margin-inline', 'margin-inline-start', 'margin-inline-end' )
        );
        foreach ( $margins as $property => $values ) {
            foreach ( $values as $value ) {
                $value = CssValueInspector::comparable($this->styleResolver->customProperties->resolve($value, $sourceControl));
                $sides = CssValueInspector::expandBoxShorthand($value);
                foreach ( 'margin' === $property ? array( $sides[1], $sides[3] ) : array_unique($sides) as $side ) {
                    if ( ! in_array($side, array( '', 'auto', 'initial', 'unset', 'revert' ), true) && ! CssValueInspector::isZeroLength($side) ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function sourceParentIsBlockContainer(DOMElement $sourceControl): bool
    {
        $parent = $sourceControl->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }
        $display = CssValueInspector::comparable((string) (SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($parent))['display'] ?? ''));

        return in_array($display, array( '', 'block', 'flow-root', 'list-item', 'inline-block', 'table-cell' ), true);
    }

    private function sourceControlFillsGridCell(DOMElement $sourceControl, array $sourceDeclarations): bool
    {
        if ( ! in_array(CssValueInspector::declared($sourceDeclarations, 'display'), array( 'flex', 'grid', 'table' ), true) ) {
            return false;
        }
        if ( in_array(CssValueInspector::declared($sourceDeclarations, 'position'), array( 'absolute', 'fixed' ), true) ) {
            return false;
        }
        if ( ! in_array(CssValueInspector::declared($sourceDeclarations, 'justify-self'), array( '', 'auto', 'normal', 'stretch' ), true) ) {
            return false;
        }
        $parent = $sourceControl->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }
        $parentDisplay = CssValueInspector::comparable((string) (SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($parent))['display'] ?? ''));

        return 'grid' === $parentDisplay;
    }

    /**
     * An inline-level control whose parent is a grid that stretches it at
     * every authored condition. The resolved style does not record
     * `justify-items`, so alignment is read from the author rules.
     *
     * @param array<string, string> $sourceDeclarations
     */
    private function sourceInlineControlFillsGridCell(DOMElement $sourceControl, array $sourceDeclarations): bool
    {
        $parent = $sourceControl->parentNode;
        if ( ! $parent instanceof DOMElement
            || ! in_array(CssValueInspector::declared($sourceDeclarations, 'display'), array( 'inline-flex', 'inline-block', 'inline-grid', 'inline-table' ), true)
            || in_array(CssValueInspector::declared($sourceDeclarations, 'position'), array( 'absolute', 'fixed' ), true)
            || ! in_array(CssValueInspector::declared($this->parentControlSurfaceStyle($sourceControl), 'display'), array( 'grid', 'inline-grid' ), true) ) {
            return false;
        }
        $stretching = array( 'auto', 'normal', 'stretch', 'legacy' );
        $presentation = $this->styleResolver->conditionalStyle();
        foreach ( $presentation->authoredControlPresentation($parent, array( 'display', 'justify-items', 'place-items' )) as $declarations ) {
            foreach ( $declarations as $property => $value ) {
                $tokens = CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::comparable($value));
                if ( ! in_array(end($tokens), 'display' === $property ? array( 'grid', 'inline-grid' ) : $stretching, true) ) {
                    return false;
                }
            }
        }
        foreach ( $presentation->authoredControlPresentation($sourceControl, array( 'justify-self', 'place-self', 'width', 'margin', 'margin-left', 'margin-right', 'margin-inline', 'margin-inline-start', 'margin-inline-end' )) as $declarations ) {
            foreach ( $declarations as $property => $value ) {
                $tokens = CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::comparable($value));
                // An automatic margin takes the free space a stretch would.
                if ( str_starts_with($property, 'margin') ? in_array('auto', $tokens, true) : ! in_array(end($tokens), $stretching, true) ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function sourceControlStretchesFlex(array $sourceDeclarations): bool
    {
        $display = CssValueInspector::declared($sourceDeclarations, 'display');
        if ( ! in_array($display, array( 'flex', 'inline-flex' ), true) ) {
            return false;
        }
        $height = CssValueInspector::declared($sourceDeclarations, 'height');
        $width = CssValueInspector::declared($sourceDeclarations, 'width');
        $flexGrow = CssValueInspector::declared($sourceDeclarations, 'flex-grow');
        $flex = CssValueInspector::declared($sourceDeclarations, 'flex');

        return '100%' === $height
            || '100%' === $width
            || 1 === preg_match('/^[1-9]/', $flexGrow)
            || 1 === preg_match('/^[1-9]/', $flex);
    }

    /**
     * The control's box model. `inherit` is read from the source's own
     * ancestors: the generated button wrapper between the link and that
     * context has the default box model, so the keyword would resolve to it.
     *
     * @param array<string, string> $resolved The control's resolved declarations.
     */
    private function sourceBoxSizing(DOMElement $control, array $resolved): string
    {
        $value = $resolved['box-sizing'] ?? null;
        if ( null === $value ) {
            return 'a' === strtolower($control->tagName) ? 'content-box' : 'border-box';
        }
        $important = CssValueInspector::withoutImportant($value) === $value ? '' : '!important';
        $keyword = CssValueInspector::comparable($value);
        if ( 'inherit' !== $keyword ) {
            return $value;
        }
        for ( $ancestor = $control->parentNode; $ancestor instanceof DOMElement && 'inherit' === $keyword; $ancestor = $ancestor->parentNode ) {
            $keyword = CssValueInspector::comparable($this->styleResolver->resolvedSourceStateDeclarations($ancestor)['box-sizing'] ?? '');
        }
        return ( 'border-box' === $keyword ? 'border-box' : 'content-box' ) . $important;
    }

    /**
     * The px width of the nearest sized ancestor, when the control actually
     * fills it. Only a block-level control spans its container, and only
     * through ancestors in block flow: an inline-level control, or any
     * shrink-to-fit, flex, floated or out-of-flow box on the way up, sizes the
     * control to its content instead of the sized ancestor. A width that a
     * media query changes is not one width, so it is left to the source rules.
     *
     * @param array<string, string> $sourceDeclarations
     */
    private function definiteAncestorWidth(DOMElement $sourceControl, array $sourceDeclarations): string
    {
        if ( ! $this->sourceControlFillsFlowLine($sourceControl, $sourceDeclarations) ) {
            return '';
        }
        for ( $ancestor = $sourceControl->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            // The presentation allow-list omits `float`.
            $declarations = $this->styleResolver->structuralPresentationDeclarations($ancestor)
                + $this->styleResolver->authorViewport->reference($ancestor, array( 'float' ));
            $width = CssValueInspector::declared($declarations, 'width');
            if ( preg_match('/^(?:\d+(?:\.\d+)?)px$/', $width) ) {
                return $this->styleResolver->conditionalStyle()->hasConditionalDeclarationForProperties($ancestor, array( 'width', 'inline-size' )) ? '' : $width;
            }
            if ( ! in_array(CssValueInspector::declared($declarations, 'display'), array( '', 'block', 'flow-root', 'list-item' ), true)
                || in_array(CssValueInspector::declared($declarations, 'float'), array( 'left', 'right' ), true)
                || in_array(CssValueInspector::declared($declarations, 'position'), array( 'absolute', 'fixed' ), true) ) {
                return '';
            }
        }

        return '';
    }

    private static function isInheritedCssWideValue(string $value): bool
    {
        return in_array(CssValueInspector::comparable($value), array( 'inherit', 'unset' ), true);
    }
}
