<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ListStructure;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperCoalescer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMElement;

/** Author-owned layout boundaries and their CSS attribute carriers. */
final class AuthorLayoutOwnership
{
    public const CSS_OWNED_FLOW_CLASS = 'blocks-engine-css-owned-flow';

    /** @var list<string> Inline grid declarations carried to the generated stylesheet for css-owned grids. */
    private const CSS_OWNED_GRID_CARRIER_PROPERTIES = array(
        'display', 'grid', 'grid-template', 'grid-template-areas', 'grid-template-columns',
        'grid-template-rows', 'grid-auto-flow', 'grid-auto-columns', 'grid-auto-rows',
        'gap', 'row-gap', 'column-gap', 'grid-row-gap', 'grid-column-gap',
        'align-content', 'align-items', 'justify-content', 'justify-items', 'place-content', 'place-items',
    );

    /** @var list<string> Inline flex declarations carried to the generated stylesheet for css-owned flex containers. */
    private const CSS_OWNED_FLEX_CARRIER_PROPERTIES = array(
        'display', 'flex-flow', 'flex-direction', 'flex-wrap', 'gap', 'row-gap', 'column-gap',
        'align-content', 'align-items', 'justify-content', 'place-content',
    );

    public const CSS_OWNED_LAYOUT_CLASS = 'blocks-engine-css-owned-layout';
    public const CSS_OWNED_GRID_CLASS = EngineMarker::CSS_OWNED_GRID_CLASS;

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly WrapperCoalescer $wrapperCoalescer,
        private readonly HtmlTransformerSession $session,
        private readonly Runtime $runtime,
        private readonly ListStructure $listStructure
    ) {}

    /** @return array<string, mixed> */
    public function cssOwnedGroupAttributes(DOMElement $element, bool $carryOwnTextAlignment = false, bool $topologyChanged = false): array
    {
        // A fixed inline height can become a clipping constraint when conversion
        // replaces a CSS-owned container's direct children with block wrappers.
        $excludedGeometryProperties = $topologyChanged ? array( 'height' ) : array();
        $attrs = $this->styleResolver->presentationAttributes(
            $element,
            $excludedGeometryProperties,
            $carryOwnTextAlignment ? array( 'text-align' ) : array()
        );
        $layout = $attrs['layout'] ?? null;
        if ( is_array($layout) && 'grid' === (string) ($layout['type'] ?? '')
            && ( '' !== (string) ($layout['minimumColumnWidth'] ?? '') || isset($layout['columnCount']) )
        ) {
            // The source track list is exactly expressible as native grid
            // layout (repeat(auto-fill, minmax(<width>,1fr)) as
            // minimumColumnWidth, or N equal 1fr tracks as columnCount), so
            // WordPress owns the track geometry. Group save markup does not
            // serialize blockGap, so source gap remains stylesheet owned by
            // the normalization in createBlock().
            $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
            $style = ArrayField::array($attrs, 'style');
            unset($style['spacing']['blockGap']);
            if ( empty($style['spacing']) ) {
                unset($style['spacing']);
            }
            $background = trim((string) ($declarations['background-color'] ?? $declarations['background'] ?? ''));
            if ( 1 === preg_match('/^(#[0-9a-f]{3,8}|[a-z][a-z-]*|(?:rgb|rgba|hsl|hsla|hwb|lab|lch|oklab|oklch|var)\([^()]*\))$/i', $background)
                && ! in_array(strtolower($background), array( 'none', 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ), true)
                && ! isset($style['color']['background'])
                && ! $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'background')
            ) {
                $style['color'] = array_merge(ArrayField::array($style, 'color'), array( 'background' => $background ));
            }
            if ( array() !== $style ) {
                $attrs['style'] = $style;
            }

            return $this->markUnsafeFixedHeightTopologyChange($attrs, $topologyChanged);
        }

        if ( $this->isCssOwnedGridElement($element) ) {
            return $this->markUnsafeFixedHeightTopologyChange(
                $this->cssOwnedGridAttributes($element, $excludedGeometryProperties),
                $topologyChanged
            );
        }

        if ( $this->isCssOwnedFlexElement($element) ) {
            $attrs = $this->cssOwnedFlexAttributes($element, $excludedGeometryProperties);
        }

        unset($attrs['layout']);
        $attrs['className'] = SourceDom::mergeClassNames(
            (string) ($attrs['className'] ?? ''),
            self::CSS_OWNED_LAYOUT_CLASS
        );
        if ( ! $this->authorOwnsChildFlowSpacing($element) && ! $this->isStructuralListContext($element) ) {
            return $this->markUnsafeFixedHeightTopologyChange($attrs, $topologyChanged);
        }
        return $this->markUnsafeFixedHeightTopologyChange(self::withCssOwnedFlow($attrs), $topologyChanged);
    }

    /**
     * The author's CSS owns child flow spacing: mark the flow class and zero any unset block gap.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public static function withCssOwnedFlow(array $attrs): array
    {
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::CSS_OWNED_FLOW_CLASS);
        $style = ArrayField::array($attrs, 'style');
        $spacing = ArrayField::array($style, 'spacing');
        if ( ! isset($spacing['blockGap']) ) {
            $spacing['blockGap'] = '0';
            $style['spacing'] = $spacing;
            $attrs['style'] = $style;
        }

        return $attrs;
    }

    /** Whether $markup carries a native flex group whose child flow the author's CSS owns. */
    public static function emitsCssOwnedFlex(string $markup): bool
    {
        return 1 === preg_match('/class="(?=[^"]*\bis-layout-flex\b)(?=[^"]*\b' . self::CSS_OWNED_FLOW_CLASS . '\b)[^"]*"/', $markup);
    }

    /**
     * Pass unsafe CSS-owned height exclusions to IntrinsicVisualMediaHeight::apply().
     * createBlock() strips this flag before serializing block markup.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function markUnsafeFixedHeightTopologyChange(array $attrs, bool $topologyChanged): array
    {
        if ( $topologyChanged ) {
            $attrs['unsafeFixedHeightTopologyChange'] = true;
        }

        return $attrs;
    }

    private function isStructuralListContext(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( in_array($tagName, array( 'ul', 'ol' ), true) && $this->listStructure->listContainsStructuralItemContent($element) ) {
            return true;
        }
        if ( 'li' === $tagName && $this->listStructure->isStructuralListItem($element) ) {
            return true;
        }

        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            $ancestorTag = strtolower($ancestor->tagName);
            if ( 'li' === $ancestorTag && $this->listStructure->isStructuralListItem($ancestor) ) {
                return true;
            }
            if ( in_array($ancestorTag, array( 'ul', 'ol' ), true) && $this->listStructure->listContainsStructuralItemContent($ancestor) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Author CSS owns a container's geometry when it establishes flex or grid.
     */
    public function isAuthorOwnedLayout(DOMElement $element): bool
    {
        if ( 0 === SourceDom::childElementCount($element) ) {
            return false;
        }
        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        $display = CssValueInspector::declared($declarations, 'display');
        if ( in_array($display, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) {
            return true;
        }

        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'conditional') as $rule ) {
            if ( in_array(CssValueInspector::comparable((string) ($rule['declarations']['display'] ?? '')), array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /** {@see StyleResolver::emitsCoreGridLayout()} */
    public function emitsCoreGridLayout(DOMElement $element): bool
    {
        return $this->styleResolver->emitsCoreGridLayout($element);
    }

    /** Phrasing controls must not be serialized as one RichText layout item. */
    public function hasIndependentControlItems(DOMElement $element): bool
    {
        $hasControls = false;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || ! in_array(strtolower($child->tagName), array( 'button', 'label', 'select' ), true) ) {
                continue;
            }
            if ( null !== $this->session->capturedButtonAction($child)
                || ( 'button' === strtolower($child->tagName) && ! FormControlClassifier::isInlineSafeButton($child, true) ) ) {
                return false;
            }
            $hasControls = true;
        }
        return $hasControls && $this->isAuthorOwnedLayout($element);
    }

    public function isDirectChildOfAuthorOwnedLayout(DOMElement $element): bool
    {
        return $element->parentNode instanceof DOMElement && $this->isAuthorOwnedLayout($element->parentNode);
    }

    public function isDirectChildOfAuthorFlexLayout(DOMElement $element): bool
    {
        return $element->parentNode instanceof DOMElement
            && in_array($this->authoredDisplay($element->parentNode), array( 'flex', 'inline-flex' ), true);
    }

    public function requiresStandaloneInlineLayoutLeaf(DOMElement $element): bool
    {
        if ($this->runtimeIslands->retainsRuntimeTextLeafInRichText($element)) return true;
        if ( $this->isAtomicDirectInlineLayoutItem($element) ) {
            return true;
        }

        if ( ! $this->sourceElementClassifier->isInlineContentElement(strtolower($element->tagName))
            || ! $this->runtime->hasVisibleText(SourceDom::innerHtml($element)) ) {
            return false;
        }

        // Images keep their inline carrier; SVG uses the standalone leaf path.
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && 'img' === strtolower($descendant->tagName) ) {
                return false;
            }
        }

        // Keep a formatting run's carrier boxless before a block.
        if ( ! SourceDom::ancestorElement($element, 'li') instanceof DOMElement
            && $this->isDirectFormattingRunBeforeBlock($element)
        ) {
            return true;
        }

        // A lone styled inline must not add a paragraph line box and spacing.
        if ( ! SourceDom::ancestorElement($element, 'li') instanceof DOMElement
            && $this->isLoneStyledInlineInFlowWrapper($element)
        ) {
            return true;
        }

        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        $display = CssValueInspector::comparable((string) ($declarations['display'] ?? 'inline'));
        if ( 'block' === $display ) {
            return true;
        }

        if ( ! $this->wrapperCoalescer->isDirectChildOfStructuralLayout($element) ) {
            return false;
        }

        if ( 0 < $element->getElementsByTagName('svg')->length ) {
            return true;
        }

        $typographyProperties = array( 'font', 'font-family', 'font-size', 'font-style', 'font-variant', 'font-weight', 'letter-spacing', 'line-height', 'text-align', 'text-decoration', 'text-indent', 'text-shadow', 'text-transform', 'text-wrap', 'text-wrap-mode', 'white-space', 'white-space-collapse', 'word-spacing' );
        // A universal reset (`*{margin:0;padding:0;border:0 solid;box-sizing:border-box}`)
        // reaches this phrasing element too, but adds no box to it. Without
        // ignoring it, the typography-only flex/grid item falls back to a
        // synthetic paragraph whose own strut line box is taller than the
        // blockified source item.
        $boxDeclarations = $this->withoutInertBoxResets($declarations);
        if ( array() !== $boxDeclarations && array() === array_diff(array_keys($boxDeclarations), $typographyProperties) ) {
            return true;
        }

        foreach ( array( 'grid-column', 'grid-row', 'order', 'align-self', 'justify-self', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left' ) as $property ) {
            if ( CssValueInspector::isNonZero((string) ($declarations[$property] ?? '')) ) {
                return true;
            }
        }

        if ( SourceDom::ancestorElement($element, 'li') instanceof DOMElement ) {
            return false;
        }

        // A paragraph carrier can host selector-addressed phrasing without a group.
        return (array() !== $this->session->authorSelectorProjectionState()->semanticMarkersForElement($element));
    }

    /**
     * Drop declarations that leave the element's box unchanged: zero margins
     * and padding, zero-width borders, and box-sizing with neither.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private function withoutInertBoxResets(array $declarations): array
    {
        $zeroWidthBorder = (new StyleAttributeMapper())->allBorderWidthsZero($declarations);
        foreach ( $declarations as $name => $value ) {
            $name = (string) $name;
            if ( 'box-sizing' === $name
                || ( preg_match('/^(?:margin|padding)(?:-(?:top|right|bottom|left|block|inline|block-start|block-end|inline-start|inline-end))?$/', $name)
                    && ! CssValueInspector::isNonZero((string) $value) )
                || ( $zeroWidthBorder && preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-(?:width|style|color))?$/', $name) ) ) {
                unset($declarations[ $name ]);
            }
        }
        return $declarations;
    }

    public function isDirectFormattingRunBeforeBlock(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! in_array(strtolower($element->tagName), array( 'abbr', 'b', 'cite', 'code', 'del', 'em', 'i', 'ins', 'kbd', 'mark', 's', 'samp', 'small', 'strong', 'sub', 'sup', 'time', 'u', 'var' ), true)
            || ! $parent instanceof DOMElement
            || $this->sourceElementClassifier->isInlineSourceElement(strtolower($parent->tagName))
        ) {
            return false;
        }

        for ( $sibling = $element->nextSibling; null !== $sibling; $sibling = $sibling->nextSibling ) {
            if ( XML_TEXT_NODE === $sibling->nodeType && '' === trim($sibling->textContent ?? '') ) {
                continue;
            }
            if ( XML_COMMENT_NODE === $sibling->nodeType ) {
                continue;
            }

            return $sibling instanceof DOMElement
                && ! $this->sourceElementClassifier->isInlineSourceElement(strtolower($sibling->tagName));
        }

        return false;
    }

    /**
     * Decided by {@see WrapperDecision::loneStyledInlineInFlowWrapper()} (#7471).
     */
    public function isLoneStyledInlineInFlowWrapper(DOMElement $element): bool
    {
        return WrapperDecision::loneStyledInlineInFlowWrapper(
            $element,
            fn (): bool => $this->isRichTextInlineContext($element),
            fn (DOMElement $parent): bool => $this->sourceElementClassifier->isInlineSourceElement(strtolower($parent->tagName)),
            fn (DOMElement $parent): bool => $this->hasBoxChromeWrapperStyling($parent),
            fn (): bool => array() !== $this->session->authorSelectorProjectionState()->semanticMarkersForElement($element) || '' !== $this->richTextMarker($element)
        )->isPreserve();
    }

    public function isAtomicDirectInlineLayoutItem(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( 'a' !== $tagName && ! $this->sourceElementClassifier->isInlineContentElement($tagName) ) {
            return false;
        }

        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement || ! $this->wrapperCoalescer->isStructuralLayoutElement($parent) ) {
            return false;
        }

        $itemCount = 0;
        $allowsAnchors = 'nav' === strtolower($parent->tagName);
        $hasNonAnchor = false;
        foreach ( $parent->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return false;
                }
                continue;
            }
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            if ( ! $child instanceof DOMElement
                || ( ( ! $allowsAnchors || 'a' !== strtolower($child->tagName) ) && ! $this->sourceElementClassifier->isInlineContentElement(strtolower($child->tagName)) )
                || ! $this->runtime->hasVisibleText(SourceDom::innerHtml($child))
            ) {
                return false;
            }
            $hasNonAnchor = $hasNonAnchor || 'a' !== strtolower($child->tagName);
            ++$itemCount;
        }

        // An all-anchor nav is represented by core/navigation. Only mixed-token
        // navigation (for example breadcrumbs) needs atomic inline carriers.
        return 2 <= $itemCount && ( ! $allowsAnchors || $hasNonAnchor );
    }

    public function isCssOwnedFlexElement(DOMElement $element): bool
    {
        $display = CssValueInspector::comparable((string) ($this->styleResolver->structuralPresentationDeclarations($element)['display'] ?? ''));

        return in_array($display, array( 'flex', 'inline-flex' ), true);
    }

    /**
     * Keep demoted flex geometry on CSS carriers so children do not stack.
     * Author-layout-conflicting inline display already rides a non-important
     * carrier; do not force it above authored !important rules.
     *
     * @return array<string, mixed>
     */
    public function cssOwnedFlexAttributes(DOMElement $element, array $excludedGeometryProperties = array()): array
    {
        $inlineDeclarations = SourceDeclarations::inline($element);
        // Only an author-layout CONFLICT can safely demote the carrier's priority.
        // A display differing from the tag default alone offers no such guarantee.
        if ( $this->styleResolver->inlineStyle()->inlineDisplayConflictsWithAuthorLayout($element, $inlineDeclarations) ) {
            return $this->styleResolver->presentationAttributes($element, $excludedGeometryProperties);
        }

        // Carry only the inline-present properties so the fallback to
        // mapper-synthesized declarations cannot invent a `gap` that
        // overrides explicit row-gap/column-gap values.
        $carriedProperties = array_values(array_intersect(self::CSS_OWNED_FLEX_CARRIER_PROPERTIES, array_keys($inlineDeclarations)));

        return $this->styleResolver->presentationAttributes($element, $excludedGeometryProperties, $carriedProperties);
    }

    public function isCssOwnedGridElement(DOMElement $element): bool
    {
        $display = CssValueInspector::comparable((string) ($this->styleResolver->structuralPresentationDeclarations($element)['display'] ?? ''));

        return in_array($display, array( 'grid', 'inline-grid' ), true);
    }

    /**
     * Keep grids WordPress cannot express (including grids on lists) CSS-owned.
     * Inline geometry rides a carrier; class geometry stays in author CSS.
     *
     * @return array<string, mixed>
     */
    public function cssOwnedGridAttributes(DOMElement $element, array $excludedGeometryProperties = array()): array
    {
        // Carry only the inline-present properties so the fallback to
        // mapper-synthesized declarations cannot invent a `gap` that
        // overrides explicit row-gap/column-gap values.
        $inlineDeclarations = SourceDeclarations::inline($element);
        $carriedProperties = array_values(array_intersect(self::CSS_OWNED_GRID_CARRIER_PROPERTIES, array_keys($inlineDeclarations)));
        $attrs = $this->styleResolver->presentationAttributes($element, $excludedGeometryProperties, $carriedProperties);
        unset($attrs['layout']);
        $attrs['className'] = SourceDom::mergeClassNames(
            (string) ($attrs['className'] ?? ''),
            self::CSS_OWNED_LAYOUT_CLASS,
            self::CSS_OWNED_GRID_CLASS
        );

        return $attrs;
    }

    public function authorOwnsChildFlowSpacing(DOMElement $element): bool
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        foreach ( array( 'gap', 'row-gap', 'column-gap' ) as $property ) {
            if ( '' !== trim((string) ($declarations[$property] ?? '')) ) {
                return true;
            }
        }

        return false;
    }

    public function authoredDisplay(DOMElement $element): string
    {
        $display = '';
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            if ( isset($rule['declarations']['display']) ) {
                $display = (string) $rule['declarations']['display'];
            }
        }

        $inline = SourceDeclarations::inline($element);
        return CssValueInspector::comparable((string) ($inline['display'] ?? $display));
    }

    /**
     * A positioned inline leaf cannot survive as RichText: its wrapper owns a
     * containing-block relationship and/or stacking context, rather than text
     * formatting. Preserve it as a native group carrier before RichText drops
     * the source class and geometry.
     */
    /** @var \SplObjectStorage<DOMElement,bool>|null */
    private ?\SplObjectStorage $positioningGeometry = null;

    public function ownsPositioningGeometry(DOMElement $element): bool
    {
        $cache = $this->positioningGeometry ??= new \SplObjectStorage();
        if (isset($cache[$element])) return $cache[$element];
        return $cache[$element] = $this->computePositioningGeometry($element);
    }

    private function computePositioningGeometry(DOMElement $element): bool
    {
        if ( ! $this->sourceElementClassifier->isInlineContentElement(strtolower($element->tagName)) || $this->isRichTextInlineContext($element) ) {
            return false;
        }

        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        $position = strtolower(trim((string) ($declarations['position'] ?? 'static')));
        if ( $this->hasPositionedInlineDescendant($element) ) {
            return true;
        }

        $zIndex = strtolower(trim((string) ($declarations['z-index'] ?? 'auto')));
        $hasZIndex = ! in_array($zIndex, array( '', 'auto', 'inherit', 'initial', 'unset' ), true);
        if ( in_array($position, array( 'absolute', 'fixed' ), true) ) {
            return true;
        }

        if ( 'sticky' === $position ) {
            return $this->sourceElementClassifier->hasResolvedInset($declarations) || $hasZIndex;
        }

        // Rich text keeps the class that paints a relative box with a z-index.
        if ( 'relative' === $position ) {
            return $this->sourceElementClassifier->hasResolvedInset($declarations);
        }

        return false;
    }

    private function hasPositionedInlineDescendant(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && $this->ownsPositioningGeometry($descendant) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A positioned inline carrier keeps its children as blocks when any
     * descendant positions itself, is not phrasing content, or is
     * interactive; otherwise its content stays one RichText run.
     */
    public function positionedCarrierHasStructuredContent(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($descendant->tagName);
            if ( $this->ownsPositioningGeometry($descendant)
                || ! $this->sourceElementClassifier->isInlineContentElement($tagName)
                || in_array($tagName, array( 'a', 'button', 'input', 'select', 'textarea' ), true)
            ) {
                return true;
            }
        }

        return false;
    }

    public function isRichTextInlineContext(DOMElement $element): bool
    {
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( in_array(strtolower($parent->tagName), array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li' ), true) ) {
                return true;
            }
            if ( '' !== trim($element->textContent ?? '') && in_array(strtolower($parent->tagName), array( 'a', 'button' ), true) && $this->session->authorSelectorProjectionState()->isControlPath($parent->getNodePath() ?? '') ) {
                return true;
            }
        }

        return false;
    }

    public function richTextMarker(DOMElement $element): string
    {
        $marker = trim(SourceDom::attr($element, 'data-blocks-engine-richtext-marker'));
        return '' !== $marker ? $marker : $this->session->authorSelectorProjectionState()->richTextMarker(SourceDom::sourceElementIdentity($element));
    }

    /**
     * Decided by {@see WrapperDecision::boxChromeWrapper()} (#7471).
     */
    public function hasBoxChromeWrapperStyling(DOMElement $element): bool
    {
        return null !== WrapperDecision::boxChromeWrapper($this->styleResolver->structuralPresentationDeclarations($element));
    }
}
