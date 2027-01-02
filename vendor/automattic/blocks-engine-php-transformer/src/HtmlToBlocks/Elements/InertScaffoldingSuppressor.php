<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;
use DOMText;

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
        'align-self', 'animation', 'animation-name', 'aspect-ratio', 'backdrop-filter', 'background', 'background-color', 'background-image', 'content',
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
     * @param Closure(DOMElement): bool $isUnaddressedBox
     */
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly Closure $soleElementChild,
        private readonly Closure $shouldPreserveEmptyVisualElement,
        private readonly Closure $isUnaddressedBox,
        private readonly HtmlTransformerSession $session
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
     * A wrapper that existed only to hold a menu panel core/navigation
     * replaces, such as the layer a source keeps its closed phone menu in.
     * With the panel gone it is an empty box nobody can see, often laid over
     * the whole page, that a click in the editor can still select. It goes
     * with the panel unless it draws something, takes room, is addressed, or
     * holds anything else.
     */
    public function isReplacedMenuHolder(DOMElement $element): bool
    {
        return $this->holdsOnlyReplacedMenus($element)
            && $this->isUnneededWithoutContent($element, false)
            && ! $this->occupiesAuthorLayoutSlot($element)
            && $this->session->authorStyleAnalysis()->isUnreadByOtherElements($element);
    }

    /** Whether every branch of the element ends in a menu panel, or its control, that core/navigation replaces. */
    private function holdsOnlyReplacedMenus(DOMElement $element): bool
    {
        $holds = false;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( ! $this->session->navigationProjectionState()->isSuppressed($child)
                    && ! ( 'div' === strtolower($child->tagName) && $this->holdsOnlyReplacedMenus($child) ) ) {
                    return false;
                }
                $holds = true;
            } elseif ( $child instanceof DOMText && '' !== trim($child->data) ) {
                return false;
            }
        }

        return $holds;
    }

    /** Whether nothing draws, needs room for or addresses the element's box, or the boxes in it that stay without the menu. */
    private function isUnneededWithoutContent(DOMElement $element, bool $outOfFlow): bool
    {
        $conditional = $this->styleResolver->conditionalStyle();
        $fixed = $conditional->hasPropertyValueAtEveryViewport($element, 'position', 'fixed');
        $outOfFlow = $outOfFlow || $fixed || $conditional->hasPropertyValueAtEveryViewport($element, 'position', 'absolute');
        // Out of flow, a box as large as its container takes no room.
        $neutralSizes = $fixed ? array( '100%', '100vw', '100vh', '100dvh' ) : ( $outOfFlow ? array( '100%' ) : array() );
        if ( ! ( $this->isUnaddressedBox )($element)
            || $this->styleResolver->mayGeneratePseudoElementBox($element)
            || $this->statesRenderedEmptyBox($element, $neutralSizes) ) {
            return false;
        }
        // In flow, an empty flex, grid or clipping box still parts the
        // margins around it, and an inline one opens a line.
        foreach ( $outOfFlow ? array() : $conditional->authorDeclaredValuesAtAnyViewport($element, array( 'clear', 'contain', 'display', 'overflow', 'overflow-x', 'overflow-y' )) as $values ) {
            if ( array() !== array_diff(array_map(CssValueInspector::comparable(...), $values), array( 'block', 'none', 'visible' )) ) {
                return false;
            }
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement
                && ! $this->session->navigationProjectionState()->isSuppressed($child)
                && ! $this->isUnneededWithoutContent($child, $outOfFlow) ) {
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

    /**
     * Does the author stylesheet ever give this empty box something to render?
     *
     * @param list<string> $neutralSizes Widths and heights that take no room where the box lies.
     */
    private function statesRenderedEmptyBox(DOMElement $element, array $neutralSizes = array()): bool
    {
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, self::RENDERED_EMPTY_BOX_PROPERTIES);
        $zeroBorder = $this->borderWidthRemainsZero($declared);
        foreach ( $declared as $property => $values ) {
            if ( $zeroBorder && str_starts_with($property, 'border') ) {
                continue;
            }
            foreach ( $values as $value ) {
                $value = $this->styleResolver->customProperties->resolve($value, $element);
                if ( in_array($property, array( 'width', 'height', 'min-width', 'min-height' ), true) && in_array(CssValueInspector::comparable($value), $neutralSizes, true) ) {
                    continue;
                }
                if ( ! $this->isNeutralDeclarationValue($value) ) {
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

    /** Properties that could bring a box parked off the canvas back into view. @var array<int, string> */
    private const REVEALING_PROPERTIES = array(
        'all', 'direction', 'display', 'inset', 'inset-inline', 'inset-inline-end', 'inset-inline-start', 'left', 'margin', 'margin-inline',
        'margin-inline-start', 'margin-left', 'position', 'right', 'transform', 'translate', 'visibility', 'width', 'min-width',
    );

    /** Elements that hold nothing beyond text and links. @var array<int, string> */
    private const TEXT_COPY_TAGS = array(
        'a', 'b', 'br', 'div', 'em', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'i', 'li', 'ol', 'p', 'small', 'span', 'strong', 'ul',
    );

    /**
     * A copy a script parks off the canvas to measure, such as a menu row
     * whose items decide when the menu collapses. Its descendants may state
     * `visibility: visible`, so {@see self::isHiddenPresentationScaffolding()}
     * cannot prove it hidden; its captured position does. It is dropped only
     * when all of this holds:
     *
     * - it is `aria-hidden` and `inert`: no one can read, focus or click it;
     * - it is out of flow and lies, with everything in it, left of the canvas
     *   at every captured viewport, in a left-to-right document;
     * - no script addresses it, and no author rule for another state of it (a
     *   class a script adds, `:hover`, a media query) could bring it back;
     * - no author rule reads its siblings' positions or neighbours;
     * - each of its links, with its label, and all of its text also exist
     *   outside every such inert copy, so no content or destination is lost.
     */
    public function isOffCanvasMeasuringCopy(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'div', 'span', 'ul', 'ol' ), true)
            || ! SourceDom::isAriaHidden($element)
            || ! $element->hasAttribute('inert')
            || '' === self::comparableText($element->textContent)
            || ! $this->session->boxTreeWrapperEvidence()->subtreeIsLeftOfCanvas($element)
            || $this->anotherStateCouldReveal($element)
            || $this->session->authorStyleAnalysis()->omissionMayBeObserved($element) ) {
            return false;
        }

        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( $this->runtimeIslands->isRuntimeDomTarget($ancestor)
                || 'rtl' === strtolower(trim(SourceDom::attr($ancestor, 'dir')))
                || in_array(strtolower($ancestor->tagName), array( 'dialog', 'details' ), true) ) {
                return false;
            }
            foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($ancestor, array( 'direction' ))['direction'] ?? array() as $direction ) {
                if ( 'rtl' === CssValueInspector::comparable($direction) ) {
                    return false;
                }
            }
        }

        foreach ( SourceDom::subtreeElements($element) as $candidate ) {
            $id = SourceDom::namedFragmentTargetId($candidate);
            if ( ! in_array(strtolower($candidate->tagName), self::TEXT_COPY_TAGS, true)
                || $this->runtimeIslands->isRuntimeDomTarget($candidate)
                || array() !== SourceDom::eventMetadata($candidate)
                || $this->sourceElementClassifier->hasMotionStructureToken($candidate)
                || ( '' !== $id && SourceDom::documentReferencesFragmentId($candidate, $id) ) ) {
                return false;
            }
        }

        return $this->contentExistsOutsideInertCopies($element);
    }

    /**
     * Whether an author rule that does not style the element now, but could in
     * another state, moves or shows it: its subject names one of the element's
     * classes or its id, or names neither while the rest of the selector names
     * a class or id of an ancestor (`.menu.open > div`). The author CSS is
     * read as written, since the installed rules leave out selectors nothing
     * matches yet. A selector that cannot be evaluated (`:hover`) counts as one
     * that could match, unless its subject plainly names other classes only.
     */
    private function anotherStateCouldReveal(DOMElement $element): bool
    {
        $own = self::selectorNames($element);
        $ancestors = array();
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            $ancestors += self::selectorNames($ancestor);
        }
        $reveals = false;
        $otherFrames = $this->session->authorStyleAnalysis()->otherFrameScopes($element);
        ( new CssStylesheetTransformer() )->visitStyleRules(
            $this->session->authorStyleAnalysis()->combinedCss(),
            static function ( string $prelude, string $body, array $conditions = array() ) use ( $element, $own, $ancestors, $otherFrames, &$reveals ): void {
                if ( $reveals || array() === CssRuleAnalyzer::declarations($body, self::REVEALING_PROPERTIES) ) {
                    return;
                }
                foreach ( CssValueSplitter::splitTopLevel($prelude, array( ',' )) as $selector ) {
                    // A pseudo-element rule styles a generated box, and an
                    // inlined frame's rule that frame's content: never the element.
                    if ( 1 === preg_match('/::|:(?:before|after|first-line|first-letter)\s*$/i', $selector)
                        || AuthorStyleAnalysis::isScopedTo($selector, $otherFrames) ) {
                        continue;
                    }
                    $parsed = CssSelectorMatcher::parse(trim($selector), false);
                    $compounds = $parsed['compounds'];
                    $subject = array_pop($compounds);
                    $names = null === $subject ? array() : self::compoundNames($subject);
                    if ( null === $subject ) {
                        $related = self::subjectCouldBe($selector, $element->tagName, $own);
                    } elseif ( array() !== $names ) {
                        $related = array() !== array_intersect_key($names, $own);
                    } else {
                        $type = strtolower((string) ( $subject['type'] ?? '' ));
                        $related = in_array($type, array( '', '*', strtolower($element->tagName) ), true)
                            && array() !== array_intersect_key(array_merge(array(), ...array_map(self::compoundNames(...), $compounds)), $ancestors);
                    }
                    if ( $related && ( array() !== $conditions || ! $parsed['supported'] || ! CssSelectorMatcher::matches($element, $parsed)['matches'] ) ) {
                        $reveals = true;
                        return;
                    }
                }
            }
        );

        return $reveals;
    }

    /**
     * Whether the last compound of a selector that cannot be evaluated could
     * still be the element, read from its text: another type rules it out, and
     * so do classes and ids of which the element has none. One it has beside
     * one it lacks (`.menu.open`) is a state a script could add. An escape
     * makes the reading uncertain and counts as a match.
     *
     * @param array<string, true> $own
     */
    private static function subjectCouldBe(string $selector, string $tagName, array $own): bool
    {
        if ( str_contains($selector, '\\') ) {
            return true;
        }
        do {
            $selector = (string) preg_replace('/\([^()]*\)|\[[^\[\]]*\]/', '', $selector, -1, $removed);
        } while ( 0 < $removed );
        $compounds = preg_split('/[\s>+~]+/', trim($selector)) ?: array();
        $subject = (string) end($compounds);
        preg_match_all('/[.#][\w-]+/', $subject, $matches);
        if ( 1 === preg_match('/^[a-z][\w-]*/i', $subject, $type) && strtolower($type[0]) !== strtolower($tagName) ) {
            return false;
        }

        return array() === $matches[0] || array() !== array_intersect($matches[0], array_keys($own));
    }

    /** @return array<string, true> The element's classes and id as selectors name them. */
    private static function selectorNames(DOMElement $element): array
    {
        $names = array();
        foreach ( SourceDom::classNames($element) as $class ) {
            $names[ '.' . $class ] = true;
        }
        $id = trim(SourceDom::attr($element, 'id'));
        if ( '' !== $id ) {
            $names[ '#' . $id ] = true;
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $compound
     * @return array<string, true>
     */
    private static function compoundNames(array $compound): array
    {
        $names = array();
        foreach ( $compound['classes'] ?? array() as $class ) {
            $names[ '.' . $class ] = true;
        }
        foreach ( $compound['ids'] ?? array() as $id ) {
            $names[ '#' . $id ] = true;
        }

        return $names;
    }

    private function contentExistsOutsideInertCopies(DOMElement $element): bool
    {
        $root = $element->ownerDocument?->documentElement;
        if ( ! $root instanceof DOMElement ) {
            return false;
        }

        $links = array();
        $text = '';
        $visit = static function ( DOMElement $parent ) use ( &$visit, &$links, &$text ): void {
            foreach ( $parent->childNodes as $child ) {
                if ( $child instanceof DOMText ) {
                    $text .= $child->data;
                }
                if ( ! $child instanceof DOMElement
                    || in_array(strtolower($child->tagName), array( 'head', 'script', 'style', 'template', 'noscript' ), true)
                    || ( $child->hasAttribute('inert') && SourceDom::isAriaHidden($child) ) ) {
                    continue;
                }
                if ( 'a' === strtolower($child->tagName) ) {
                    $links[ self::linkIdentity($child) ] = true;
                }
                $text .= ' ';
                $visit($child);
                $text .= ' ';
            }
        };
        $visit($root);
        $text = ' ' . self::comparableText($text) . ' ';

        foreach ( SourceDom::subtreeElements($element) as $candidate ) {
            if ( 'a' === strtolower($candidate->tagName) && ! isset($links[ self::linkIdentity($candidate) ]) ) {
                return false;
            }
            foreach ( $candidate->childNodes as $child ) {
                $own = $child instanceof DOMText ? self::comparableText($child->data) : '';
                if ( '' !== $own && ! str_contains($text, ' ' . $own . ' ') ) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function linkIdentity(DOMElement $link): string
    {
        return trim(SourceDom::attr($link, 'href')) . '|' . self::comparableText($link->textContent);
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
