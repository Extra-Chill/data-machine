<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;

/** Omits inert capture iframe, live-region, and empty-container scaffolding before content dispatch. */
final class InertScaffoldingSuppressor implements ElementConverter
{
    /**
     * Every declaration that can make an empty box render, take space, or move
     * its siblings. A value drawn from this list at any viewport keeps the
     * element: it is a spacer, a divider, or a decorative rule, not scaffolding.
     *
     * @var array<int, string>
     */
    private const RENDERED_EMPTY_BOX_PROPERTIES = array(
        'align-self', 'animation', 'animation-name', 'aspect-ratio', 'background', 'background-color', 'background-image', 'content',
        'border', 'border-bottom', 'border-color', 'border-left', 'border-right', 'border-style', 'border-top', 'border-width',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'box-shadow', 'flex', 'flex-basis', 'flex-grow', 'float', 'grid-area', 'grid-column', 'grid-row', 'height',
        'inset', 'justify-self', 'list-style', 'list-style-type', 'margin', 'margin-bottom', 'margin-left',
        'margin-right', 'margin-top', 'min-height', 'min-width', 'order', 'outline', 'outline-width', 'padding',
        'padding-bottom', 'padding-left', 'padding-right', 'padding-top', 'rotate', 'scale',
        'transform', 'transition', 'translate', 'width',
    );

    /** Values that declare a property without giving an empty box anything to render. @var array<int, string> */
    private const NEUTRAL_DECLARATION_TOKENS = array(
        '0', 'auto', 'baseline', 'flex-start', 'inherit', 'initial', 'none', 'normal', 'revert', 'revert-layer',
        'start', 'static', 'stretch', 'transparent', 'unset',
    );

    /**
     * @param Closure(DOMElement): ?DOMElement $soleElementChild
     * @param Closure(DOMElement): bool $shouldPreserveEmptyVisualElement
     */
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly Closure $soleElementChild,
        private readonly Closure $shouldPreserveEmptyVisualElement
    ) {
    }

    /**
     * Which scaffolding is dropped, and why, is {@see WrapperDecision::inertScaffolding()}'s
     * decision (#7471); this converter reads the disposition and supplies the signals.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        return WrapperDecision::inertScaffolding($this, $element, $tagName)?->isDrop()
            ? ConversionOutcome::handled(null)
            : ConversionOutcome::unhandled();
    }

    /** A measurement copy, read through the resolved cascade. */
    public function isCascadedMeasurementCopy(DOMElement $element): bool
    {
        return self::isMeasurementCopy($element, $this->styleResolver->conditionalStyle()->isDisplayNoneAtEveryViewport(...));
    }

    /**
     * Inaccessible copies hidden at every viewport have no label or block content.
     * Without cascade context, fall back to the inline declaration only.
     *
     * @param ?callable(DOMElement): bool $isDisplayNoneAtEveryViewport
     */
    public static function isMeasurementCopy(DOMElement $element, ?callable $isDisplayNoneAtEveryViewport = null): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'div', 'span' ), true)
            || ! SourceDom::isAriaHidden($element)
            || ! self::duplicatesVisibleSiblingText($element) ) {
            return false;
        }

        if ( null !== $isDisplayNoneAtEveryViewport ) {
            return $isDisplayNoneAtEveryViewport($element);
        }

        $display = '';
        foreach ( CssRuleAnalyzer::declarations(SourceDom::attr($element, 'style'), array( 'display' )) as $declaration ) {
            if ( ! CssValueInspector::isImportant($display) || CssValueInspector::isImportant($declaration['value']) ) {
                $display = $declaration['value'];
            }
        }

        return 'none' === CssValueInspector::comparable($display);
    }

    /**
     * A text-fitting copy repeats text its visible siblings already render.
     * Hidden panels a script reveals (menus, overlays, dialogs) carry their
     * own content or none, so they are never mistaken for copies.
     */
    private static function duplicatesVisibleSiblingText(DOMElement $element): bool
    {
        $text = self::comparableText($element->textContent);
        if ( '' === $text || ! $element->parentNode instanceof DOMElement ) {
            return false;
        }

        $visibleText = '';
        foreach ( $element->parentNode->childNodes as $sibling ) {
            if ( $sibling === $element
                || ( $sibling instanceof DOMElement && SourceDom::isAriaHidden($sibling) ) ) {
                continue;
            }
            $visibleText .= ' ' . $sibling->textContent;
        }

        return str_contains(self::comparableText($visibleText), $text);
    }

    private static function comparableText(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * A `div` carries no semantics of its own, so an empty one is only worth a
     * block when something in the capture renders it or addresses it. Nothing
     * does when it has no children and no text, no author declaration gives it
     * a box, paint, motion, or a layout slot at any viewport, no pseudo-element
     * rule draws into it, no hash/ARIA/label reference addresses it, and no
     * runtime script targets it. An unused `id` is a name without a reader.
     * Such an element is capture scaffolding: it only inflates List View.
     */
    public function isInertEmptyContainer(DOMElement $element): bool
    {
        if ( 0 !== SourceDom::childElementCount($element)
            || '' !== trim($element->textContent ?? '')
            || ( $this->shouldPreserveEmptyVisualElement )($element)
            || $this->sourceElementClassifier->hasMotionStructureToken($element)
            || $this->statesRenderedEmptyBox($element)
            || $this->occupiesAuthorLayoutSlot($element) ) {
            return false;
        }

        foreach ( array( 'aria-describedby', 'aria-label', 'aria-labelledby', 'aria-live', 'name', 'title' ) as $attribute ) {
            if ( '' !== trim(SourceDom::attr($element, $attribute)) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Empty custom elements can be browser-injected scaffolding. Drop only a
     * transparent, unaddressed host with no content, runtime target, semantics,
     * or authored box; meaningful or styled custom elements remain explicit.
     */
    public function isInertEmptyCustomElement(DOMElement $element): bool
    {
        if ( 0 !== SourceDom::childElementCount($element)
            || '' !== trim($element->textContent ?? '')
            || ! $this->runtimeIslands->isSafeTransparentCustomElement($element)
            || $this->sourceElementClassifier->hasMotionStructureToken($element)
            || $this->statesRenderedEmptyBox($element)
            || $this->occupiesAuthorLayoutSlot($element)
        ) {
            return false;
        }

        foreach ( $element->attributes as $attribute ) {
            if ( ! in_array(strtolower($attribute->name), array( 'class', 'id', 'style' ), true) ) {
                return false;
            }
        }

        $id = SourceDom::namedFragmentTargetId($element);
        if ( '' !== $id && SourceDom::documentReferencesFragmentId($element, $id) ) {
            return false;
        }

        return true;
    }

    /** Does the author stylesheet ever give this empty box something to render? */
    private function statesRenderedEmptyBox(DOMElement $element): bool
    {
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, self::RENDERED_EMPTY_BOX_PROPERTIES);
        $zeroBorder = $this->borderWidthRemainsZero($declared);
        foreach ( $declared as $property => $values ) {
            if ( $zeroBorder && str_starts_with($property, 'border') ) {
                continue;
            }
            foreach ( $values as $value ) {
                if ( ! $this->isNeutralDeclarationValue($this->styleResolver->customProperties->resolve($value, $element)) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A reset such as `border:0 solid` styles a border that has no width. */
    private function borderWidthRemainsZero(array $declared): bool
    {
        $sawZeroWidth = false;
        foreach ( $declared as $property => $values ) {
            if ( ! in_array($property, array(
                'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
                'border-width', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
            ), true) ) {
                continue;
            }
            foreach ( $values as $value ) {
                $tokens = CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::comparable($value));
                $widths = str_ends_with($property, '-width')
                    ? $tokens
                    : array_values(array_filter($tokens, static fn(string $token): bool => in_array($token, array('thin', 'medium', 'thick'), true) || 1 === preg_match('/^[+-]?(?:\d*\.)?\d+(?:[a-z%]+)?$/i', $token)));
                if ( array() === $widths || array() !== array_filter($widths, static fn(string $width): bool => !CssValueInspector::isZeroLength($width)) ) {
                    return false;
                }
                $sawZeroWidth = true;
            }
        }

        return $sawZeroWidth;
    }

    /**
     * A parent's authored layout can hand an empty box a slot of its own: every
     * grid item owns a track, a gap is inserted between every pair of flex or
     * grid items, and a distributing `justify-content` shares the container's
     * free space between them. Removing such a child moves its siblings.
     */
    private function occupiesAuthorLayoutSlot(DOMElement $element): bool
    {
        $positions = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'position' ))['position'] ?? array();
        $inlinePosition = SourceDeclarations::inline($element)['position'] ?? '';
        if ( '' !== $inlinePosition ) {
            $positions[] = $inlinePosition;
        }
        if ( array() !== $positions && array_reduce(
            $positions,
            static fn (bool $allOutOfFlow, string $position): bool => $allOutOfFlow && in_array(CssValueInspector::comparable($position), array( 'absolute', 'fixed' ), true),
            true
        ) ) {
            return false;
        }

        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }

        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($parent, array(
            'aspect-ratio', 'column-gap', 'display', 'flex-direction', 'gap', 'height', 'justify-content', 'min-height', 'row-gap',
        ));
        if ( $this->declaresAny($declared, 'display', array( 'grid', 'inline-grid' )) ) {
            return true;
        }
        if ( ! $this->declaresAny($declared, 'display', array( 'flex', 'inline-flex' )) ) {
            return false;
        }
        foreach ( array( 'column-gap', 'gap', 'row-gap' ) as $property ) {
            if ( $this->declaresNonNeutral($declared, $property) ) {
                return true;
            }
        }
        if ( ! $this->declaresAny($declared, 'justify-content', array( 'space-around', 'space-between', 'space-evenly' )) ) {
            return false;
        }

        // Free space only exists to distribute once the main axis is definite.
        // A row container inherits its parent's inline size; a column container
        // hugs its content unless the author states a block size.
        return ! $this->declaresAny($declared, 'flex-direction', array( 'column', 'column-reverse' ))
            || $this->declaresNonNeutral($declared, 'aspect-ratio')
            || $this->declaresNonNeutral($declared, 'height')
            || $this->declaresNonNeutral($declared, 'min-height');
    }

    /**
     * @param array<string, list<string>> $declared
     * @param array<int, string> $values
     */
    private function declaresAny(array $declared, string $property, array $values): bool
    {
        foreach ( $declared[ $property ] ?? array() as $declaredValue ) {
            if ( in_array(CssValueInspector::comparable($declaredValue), $values, true) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, list<string>> $declared */
    private function declaresNonNeutral(array $declared, string $property): bool
    {
        foreach ( $declared[ $property ] ?? array() as $declaredValue ) {
            if ( ! $this->isNeutralDeclarationValue($declaredValue) ) {
                return true;
            }
        }

        return false;
    }

    private function isNeutralDeclarationValue(string $value): bool
    {
        foreach ( preg_split('#[\s,/]+#', CssValueInspector::comparable($value)) ?: array() as $token ) {
            if ( '' === $token
                || in_array($token, self::NEUTRAL_DECLARATION_TOKENS, true)
                || 1 === preg_match('/^0(?:\.0+)?(?:%|ch|cm|em|ex|in|mm|pc|pt|px|rem|vh|vmax|vmin|vw)?$/', $token) ) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * A display:none presentation tree has neither a box nor readable content.
     * An inaccessible visibility:hidden tree is also inert when out of flow,
     * provided no descendant overrides the inherited hidden visibility.
     * Do not generalize this to arbitrary hidden content: controls, addressed
     * panels, captured state and conditional CSS can reveal meaningful content.
     */
    public function isHiddenPresentationScaffolding(DOMElement $element, bool $insideNavigation = false): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'div', 'span' ), true) ) {
            return false;
        }
        // Only an aria-hidden element can be hidden out of flow, so the
        // cascade is resolved for it alone.
        $hiddenOutOfFlow = false;
        if ( SourceDom::isAriaHidden($element) ) {
            $declarations = $this->styleResolver->authorStructuralDeclarations($element);
            $hiddenOutOfFlow = 'hidden' === CssValueInspector::comparable($declarations['visibility'] ?? '')
                && in_array(CssValueInspector::comparable($declarations['position'] ?? ''), array( 'absolute', 'fixed' ), true);
        }
        if ( ! $hiddenOutOfFlow ) {
            // Only navigation extraction needs to omit hidden copies detected by the cascade.
            $displayNone = $insideNavigation
                ? $this->styleResolver->conditionalStyle()->isDisplayNoneAtEveryViewport($element)
                : 'none' === CssValueInspector::comparable((string) (SourceDeclarations::inline($element)['display'] ?? ''));
            if ( ! $displayNone ) {
                return false;
            }
        }

        // Captured runtime owners can reveal anonymous descendants as well.
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( $this->runtimeIslands->isRuntimeDomTarget($ancestor)
                || in_array(strtolower($ancestor->tagName), array( 'dialog', 'details' ), true) ) {
                return false;
            }
            // An anonymous subtree may belong to a data-addressed runtime
            // owner. Keep it in ordinary conversion, but don't lift its
            // hidden links out of their wrapper into the visible menu.
            if ( ! $insideNavigation ) {
                foreach ( $ancestor->attributes as $attribute ) {
                    if ( str_starts_with(strtolower($attribute->name), 'data-') ) {
                        return false;
                    }
                }
            }
        }

        foreach ( SourceDom::subtreeElements($element) as $candidate ) {
            $tag = strtolower($candidate->tagName);
            // Navigation extraction must not lift links from a hidden measuring tree.
            $allowListContent = $insideNavigation && in_array($tag, array( 'ul', 'ol', 'li', 'a' ), true);
            if ( ( ! $allowListContent && ! in_array($tag, array( 'div', 'span', 'svg', 'g', 'circle', 'path', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'animatetransform' ), true) )
                || $this->runtimeIslands->isRuntimeDomTarget($candidate)
                || array() !== SourceDom::eventMetadata($candidate)
                || $this->sourceElementClassifier->hasMotionStructureToken($candidate)
                || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($candidate, 'layout')
                || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($candidate, 'visibility')
                || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($candidate, 'opacity') ) {
                return false;
            }
            if ( $hiddenOutOfFlow ) {
                $values = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($candidate, array( 'visibility', 'position' ));
                foreach ( $values['visibility'] ?? array() as $value ) {
                    if ( ! in_array(CssValueInspector::comparable($value), array( 'hidden', 'inherit', 'unset' ), true) ) {
                        return false;
                    }
                }
                if ( $candidate === $element ) {
                    foreach ( $values['position'] ?? array() as $value ) {
                        if ( ! in_array(CssValueInspector::comparable($value), array( 'absolute', 'fixed' ), true) ) {
                            return false;
                        }
                    }
                }
            }
            if ( 'svg' === $tag && ! SourceDom::isAriaHidden($candidate) ) {
                return false;
            }
            foreach ( $candidate->attributes as $attribute ) {
                $name = strtolower($attribute->name);
                if ( 'role' === $name && $hiddenOutOfFlow && in_array(strtolower(trim($attribute->value)), array( 'presentation', 'none' ), true) ) {
                    continue;
                }
                if ( 'href' === $name && 'a' === $tag && $allowListContent ) {
                    continue;
                }
                if ( in_array($name, array( 'id', 'role', 'title', 'tabindex', 'href', 'xlink:href', 'name' ), true)
                    || ( ! $hiddenOutOfFlow && str_starts_with($name, 'data-') )
                    || (str_starts_with($name, 'aria-') && 'aria-hidden' !== $name) ) {
                    return false;
                }
            }
        }

        return true;
    }

    public function isInertHiddenCaptureIframe(DOMElement $element): bool
    {
        if ( ! $this->sourceElementStartsHidden($element)
            || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'layout')
            || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'visibility')
            || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'opacity')
            || $this->runtimeIslands->isRuntimeDomTarget($element)
            || '' !== trim(SourceDom::attr($element, 'src'))
            || '' !== trim(SourceDom::attr($element, 'srcdoc'))
            || '' !== trim(SourceDom::attr($element, 'name'))
            || '' !== trim($element->textContent ?? '')
            || 0 !== SourceDom::childElementCount($element)
            || array() !== SourceDom::eventMetadata($element)
            || array() !== SourceDom::safeDataAttributes($element) ) {
            return false;
        }

        return true;
    }

    public function isInertLiveRegionScaffolding(DOMElement $element): bool
    {
        if ( ! str_contains(strtolower($element->tagName), '-')
            || '' !== trim($element->textContent ?? '')
            || ! $this->runtimeIslands->isSafeTransparentCustomElement($element)
            || 0 !== $element->attributes->length ) {
            return false;
        }

        $liveRegion = ($this->soleElementChild)($element);
        if ( ! $liveRegion instanceof DOMElement
            || 0 !== SourceDom::childElementCount($liveRegion)
            || ! in_array(strtolower($liveRegion->tagName), array( 'div', 'p', 'span' ), true)
            || ! in_array(SourceDom::role($liveRegion), array( 'alert', 'log', 'status' ), true)
            || ! in_array(strtolower(trim(SourceDom::attr($liveRegion, 'aria-live'))), array( 'assertive', 'polite' ), true)
            || ! $this->isVisuallyClippedLiveRegion($liveRegion)
            || array() !== SourceDom::safeDataAttributes($liveRegion) ) {
            return false;
        }

        $allowedAttributes = array( 'aria-atomic', 'aria-live', 'class', 'id', 'role', 'style' );
        foreach ( $liveRegion->attributes as $attribute ) {
            if ( ! in_array(strtolower($attribute->name), $allowedAttributes, true) ) {
                return false;
            }
        }

        return true;
    }

    private function isVisuallyClippedLiveRegion(DOMElement $element): bool
    {
        return CssValueInspector::isVisuallyClippedBox($this->styleResolver->structuralPresentationDeclarations($element));
    }

    private function sourceElementStartsHidden(DOMElement $element): bool
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        $display = CssValueInspector::declared($declarations, 'display');
        $visibility = CssValueInspector::declared($declarations, 'visibility');
        $opacity = CssValueInspector::declared($declarations, 'opacity');
        return 'none' === $display
            || in_array($visibility, array( 'hidden', 'collapse' ), true)
            || (is_numeric($opacity) && 0.0 === (float) $opacity);
    }
}
