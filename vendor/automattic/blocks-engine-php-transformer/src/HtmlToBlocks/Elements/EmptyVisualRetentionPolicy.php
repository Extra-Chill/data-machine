<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EmptyElementFootprint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceElementVisibility;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\StyledSourceClassBoundary;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Closure;
use DOMElement;

/**
 * Decides whether an element with no rendered text keeps a block: the empty
 * box paints, holds space, carries runtime or fragment identity, or wraps
 * authored structure. The style footprint itself is EmptyElementFootprint's;
 * this policy feeds it the non-style evidence.
 */
final class EmptyVisualRetentionPolicy implements EmptyVisualRetention
{
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly SourceElementDescription $sourceElementDescription,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly EmptyElementFootprint $emptyElementFootprint,
        private readonly SourceElementVisibility $sourceVisibility,
        private readonly RenderNeutralElements $renderNeutral,
        private readonly StyledSourceClassBoundary $styledClassBoundaries,
        private readonly GeneratedComponentLowering $generatedComponents
    ) {
    }

    public function shouldPreserveEmptyVisualElement(DOMElement $element): bool
    {
        return $this->emptyVisualDisposition($element)->isPreserve();
    }

    /**
     * Whether, and why, an element with no rendered content keeps a block:
     * {@see WrapperDecision::emptyVisualRetention()} owns the step order (#7471).
     */
    public function emptyVisualDisposition(DOMElement $element): WrapperDisposition
    {
        return WrapperDecision::emptyVisualRetention($this, $this->emptyElementFootprint, $element);
    }

    public function isInlineContentElement(DOMElement $element): bool
    {
        return $this->sourceElementClassifier->isInlineContentElement(strtolower($element->tagName));
    }

    /** An empty inline element is addressed by a runtime script or declared presentational. */
    public function inlineEmptyVisualIdentity(DOMElement $element): bool
    {
        return $this->runtimeIslands->isRuntimeDomTarget($element)
            || in_array(strtolower(SourceDom::attr($element, 'role')), array( 'presentation', 'none' ), true)
            || 'true' === strtolower(SourceDom::attr($element, 'aria-hidden'));
    }

    /** An empty block element is a runtime or fragment target, carries events, or has structure signals. */
    public function blockEmptyVisualIdentity(DOMElement $element): bool
    {
        $id = SourceDom::namedFragmentTargetId($element);
        return $this->runtimeIslands->isRuntimeDomTarget($element)
            || ( '' !== $id && SourceDom::documentReferencesFragmentId($element, $id) )
            || array() !== SourceDom::eventMetadata($element)
            || array() !== $this->sourceElementDescription->structureSignals($element, array());
    }

    /**
     * Page builders lay click-capture layers over media: an empty, positioned,
     * fully transparent box their own script listens on. It takes no flex gap
     * or grid cell, paints nothing at rest or in any state, and nothing in
     * WordPress interacts with it, so it is not a box the author can see or edit.
     * An empty overlay the capture shows unseen and unhit inside a clipping
     * parent ({@see BoxTreeWrapperEvidence::isUnseenOverlay()}) is the same,
     * where it carries no name, role or reference either.
     */
    public function isInertOutOfFlowEmptyElement(DOMElement $element): bool
    {
        if ( 0 !== SourceDom::childElementCount($element)
            || $this->runtimeIslands->isRuntimeDomTarget($element)
            || array() !== $this->sourceElementDescription->interactiveAttributes($element)
            || $this->hasStaticPseudoElementRule($element)
        ) {
            return false;
        }
        $unseen = $this->isUnseenOverlay($element);
        foreach ( array( 'opacity', 'visibility', 'background', 'border', 'outline', 'box-shadow', 'filter', 'layout' ) as $family ) {
            if ( 'layout' === $family && $unseen ) {
                continue;
            }
            if ( $this->styleResolver->hasStateStyleFamily($element, $family)
                || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, $family)
            ) {
                return false;
            }
        }
        $declarations = array_merge(
            $this->styleResolver->structuralPresentationDeclarations($element),
            $this->styleResolver->cascade->declarations($element),
            SourceDeclarations::inline($element)
        );
        $position = CssValueInspector::declared($declarations, 'position');
        $opacity = CssValueInspector::comparable($this->styleResolver->customProperties->resolve((string) ($declarations['opacity'] ?? ''), $element));
        $authoredPaint = array() !== array_intersect_key($declarations, array_flip(array( 'background', 'background-color', 'background-image', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'box-shadow', 'outline', 'mask', 'mask-image' )));

        if ( $authoredPaint || ! in_array($position, array( 'absolute', 'fixed' ), true) ) {
            return false;
        }

        return ( is_numeric($opacity) && 0.0 === (float) $opacity ) || $unseen;
    }

    /**
     * The evidence proves the captured widths. Between them, no rule may take
     * the overlay's position or let it catch a pointer, nor take the parent's
     * position or clip: its size may follow the width, since nothing shows it.
     * Nor may a rule count it among its siblings (`:only-child`, `+`, `:has()`).
     */
    private function isUnseenOverlay(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement || ! $this->session->boxTreeWrapperEvidence()->isUnseenOverlay($element) ) {
            return false;
        }
        foreach ( array( 'role', 'title', 'aria-label', 'aria-labelledby', 'aria-describedby' ) as $attribute ) {
            if ( '' !== trim(SourceDom::attr($element, $attribute)) ) {
                return false;
            }
        }
        $id = SourceDom::namedFragmentTargetId($element);
        if ( '' !== $id && SourceDom::documentReferencesFragmentId($element, $id) ) {
            return false;
        }

        return ! $this->session->authorStyleAnalysis()->omissionMayBeObserved($element)
            && $this->declaresOnly($element, array( 'position' => array( 'absolute' ), 'pointer-events' => array( 'none' ) ))
            && $this->declaresOnly($parent, array(
                'position'   => array( 'relative', 'absolute', 'fixed', 'sticky' ),
                'overflow'   => array( 'hidden', 'clip' ),
                'overflow-x' => array( 'hidden', 'clip' ),
                'overflow-y' => array( 'hidden', 'clip' ),
            ));
    }

    /**
     * Whether every value author rules give the properties at any width is one of those allowed.
     *
     * @param array<string, list<string>> $allowed
     */
    private function declaresOnly(DOMElement $element, array $allowed): bool
    {
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array_keys($allowed));
        foreach ( $allowed as $property => $values ) {
            foreach ( $declared[$property] ?? array() as $value ) {
                if ( ! in_array(CssValueInspector::comparable(CssValueInspector::withoutImportant((string) $value)), $values, true) ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Themes stack empty boxes behind their content to paint borders, corners
     * and column backgrounds. Where the author's styles paint none of them, the
     * captured boxes prove the whole tree unseen, and either out of flow or
     * without any height in it, as an unused region is. Nothing may give it
     * paint, room or a role elsewhere: no conditional or state rule reaches
     * it, no script, fragment link or attribute addresses it, and no selector
     * counts it among its siblings.
     */
    public function isUnseenDecorationTree(DOMElement $element): bool
    {
        $evidence = $this->session->boxTreeWrapperEvidence();
        if ( $evidence->isOmitted($element) ) {
            return true;
        }
        if ( '' !== trim($element->textContent ?? '') ) {
            return false;
        }
        $flat = ! $evidence->isUnseenOutOfFlowTree($element);
        if ( $flat && ! ( $evidence->isUnseenFlatTree($element) && $this->clearsNothing($element) && $this->widensNothing($element) ) ) {
            return false;
        }
        // Without its inside, an empty box around it that is kept for what is in it would be dropped as a bare leaf.
        $around = $element->parentNode;
        if ( $flat && $around instanceof DOMElement && '' === trim($around->textContent ?? '') && ! $this->shouldPreserveEmptyVisualElement($around) ) {
            return false;
        }
        $rules = $this->session->sourceStyleResolutionState();
        foreach ( array( $element, ...SourceDom::descendantElements($element) ) as $node ) {
            $id = trim(SourceDom::attr($node, 'id'));
            if ( ! in_array(strtolower($node->tagName), array( 'div', 'section', 'article', 'aside', 'span', 'i', 'b' ), true)
                || $this->runtimeIslands->isRuntimeDomTarget($node)
                || ( '' !== $id && SourceDom::documentReferencesFragmentId($node, $id) )
                // A fill folded into its frame since the capture paints there inline.
                || $this->emptyElementFootprint->hasVisibleEmptyVisualPaint(SourceDeclarations::inline($node), $node)
                || array() !== $rules->matchingRules($node, 'conditional')
                || array() !== $rules->matchingRules($node, 'state-families')
                // In flow, a state that gives it any size moves what follows.
                || ( $flat && $this->hasStateRule($node) )
                || $this->styleResolver->conditionalStyle()->readsConditionalCustomProperty($node, array( 'background', 'background-color', 'background-image', 'border', 'box-shadow', 'outline' ))
                || $this->hasMeaningfulAttribute($node)
            ) {
                return false;
            }
        }

        if ( ! $this->session->authorStyleAnalysis()->isUnreadByOtherElements($element) ) {
            return false;
        }
        $evidence->omit($element);
        return true;
    }

    /**
     * The page's footer becomes a template part that renders after the post
     * content. Blank space the source has below that footer would then lie
     * above it and push it down. Nobody sees that space where the source has
     * it, so it is not saved. It stays when it, or anything around or after
     * it, is drawn, or when something addresses it.
     */
    public function isBlankAfterPageFooter(DOMElement $element): bool
    {
        if ( ! ShellLandmarkPolicy::followsPageFooter($element) || ! $this->isUnaddressedBlank($element) ) {
            return false;
        }
        for ( $node = $element; $node->parentNode instanceof DOMElement; $node = $node->parentNode ) {
            // Space before another box is a gap, not the end of the page.
            for ( $next = $node->nextElementSibling; null !== $next; $next = $next->nextElementSibling ) {
                if ( ! ShellLandmarkPolicy::isDocumentResource($next) && ! $this->isUnaddressedBlank($next) ) {
                    return false;
                }
            }
            $parent = $node->parentNode;
            // Items of a flex or grid container share its space, and may show in another order.
            if ( ! $this->declaresOnly($parent, array( 'display' => array( 'block', 'flow-root' ) )) ) {
                return false;
            }
            if ( 'body' === strtolower($parent->tagName) ) {
                break;
            }
            // The space shows the paint of a box it makes taller. The page's own backdrop fills the window without it.
            if ( $this->declaresPaint($parent) ) {
                return false;
            }
        }

        return $this->session->authorStyleAnalysis()->isUnreadByOtherElements($element);
    }

    /** Whether a tree of empty boxes draws nothing at any width or in any state, and no script, link or attribute addresses it. */
    private function isUnaddressedBlank(DOMElement $element): bool
    {
        if ( '' !== trim($element->textContent ?? '') || $this->emptyElementFootprint->subtreeIsDrawnByStyles($element) ) {
            return false;
        }
        foreach ( array( $element, ...SourceDom::descendantElements($element) ) as $node ) {
            if ( ! $this->isUnaddressedBox($node) ) {
                return false;
            }
        }

        return true;
    }

    /** Whether no script, link, attribute or state rule addresses the element's own box, whatever is in it. */
    public function isUnaddressedBox(DOMElement $element): bool
    {
        $id = trim(SourceDom::attr($element, 'id'));

        return in_array(strtolower($element->tagName), array( 'div', 'section', 'article', 'aside' ), true)
            && ! $this->runtimeIslands->isRuntimeDomTarget($element)
            && ( '' === $id || ! ( SourceDom::documentReferencesFragmentId($element, $id) || DataAttributeReferences::isIdScriptReferenced($this->session, $element, $id) ) )
            && ! $this->hasStateRule($element)
            && ! $this->styleResolver->conditionalStyle()->readsConditionalCustomProperty($element, array( 'background', 'background-color', 'background-image', 'border', 'box-shadow', 'outline' ))
            && ! $this->hasMeaningfulAttribute($element);
    }

    /** Whether an author rule paints the element's box at some width. */
    private function declaresPaint(DOMElement $element): bool
    {
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, null) as $property => $values ) {
            foreach ( $values as $value ) {
                if ( $this->emptyElementFootprint->hasVisibleEmptyVisualPaint(array( $property => $value ), $element) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether an empty box carries an attribute that is more than a style hook or a name nothing reads. */
    private function hasMeaningfulAttribute(DOMElement $element): bool
    {
        foreach ( BoxTree::authoredAttributes($element) as $attribute ) {
            $name = strtolower($attribute->name);
            // A data attribute that no stylesheet and no script names, as a test hook, addresses nothing.
            if ( ! in_array($name, array( 'class', 'id', 'name', 'style', 'aria-hidden' ), true)
                && ( ! str_starts_with($name, 'data-') || str_starts_with($name, CaptureEvidence::ATTRIBUTE_PREFIX) || DataAttributeReferences::isNamedAnywhere($this->session, $element, $name) ) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether any author rule for an interaction state could match the element, whatever it declares. */
    private function hasStateRule(DOMElement $element): bool
    {
        $authorStyles = $this->session->authorStyleAnalysis();
        foreach ( $authorStyles->subjectRuleCandidates($element) as $rule ) {
            foreach ( $rule['selectors'] as $selector ) {
                $resting = (string) preg_replace('/(?<!:):(?:hover|focus-visible|focus-within|focus|active|checked|target)(?![\w-])/i', ':not(:not(*))', (string) $selector['selector'], -1, $states);
                if ( 0 < $states && $authorStyles->selectorMatchCache()->matches($element, $resting, CssSelectorMatcher::parse($resting))['matches'] ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether the element declares no `clear`, or no float comes before it in its formatting context, at any width. */
    private function clearsNothing(DOMElement $element): bool
    {
        if ( ! $this->emptyElementFootprint->hasFlowClear($element) ) {
            return true;
        }
        $evidence = $this->session->boxTreeWrapperEvidence();
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node !== $element && $evidence->holdsItsFloats($node) ) {
                return true;
            }
            for ( $before = $node->previousElementSibling; null !== $before; $before = $before->previousElementSibling ) {
                if ( $this->mayFloat($before) ) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Whether no ancestor takes its width from its content, or nothing in the element has a width to give. */
    private function widensNothing(DOMElement $element): bool
    {
        if ( ! $this->session->boxTreeWrapperEvidence()->mayWidenAnAncestor($element) ) {
            return true;
        }
        $properties = array( 'width', 'min-width', 'padding', 'padding-left', 'padding-right', 'margin', 'margin-left', 'margin-right', 'border', 'border-left', 'border-right', 'border-width' );
        foreach ( array( $element, ...SourceDom::descendantElements($element) ) as $node ) {
            if ( array() !== array_filter($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($node, $properties)) ) {
                return false;
            }
        }

        return true;
    }

    private function mayFloat(DOMElement $element): bool
    {
        $observed = $this->session->boxTreeWrapperEvidence()->usedValues($element, 'float');
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'float' ))['float'] ?? array();
        if ( null === $observed || array() !== array_diff(array_map(CssValueInspector::comparable(...), array( ...$observed, ...$declared )), array( 'none' )) ) {
            return true;
        }
        if ( $this->session->boxTreeWrapperEvidence()->holdsItsFloats($element) ) {
            return false;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->mayFloat($child) ) {
                return true;
            }
        }

        return false;
    }

    public function isInertHiddenEmptyElement(DOMElement $element): bool
    {
        if ( 0 !== SourceDom::childElementCount($element)
            || '' !== trim($element->textContent ?? '')
            || ! $this->sourceVisibility->startsHidden($element)
            || $this->emptyElementFootprint->occupiesInFlowSpace($element)
            || $this->runtimeIslands->isRuntimeDomTarget($element)
            || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'layout')
            || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'visibility')
            || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'opacity')
        ) {
            return false;
        }

        foreach ( array( 'id', 'role', 'title', 'aria-label', 'aria-labelledby', 'aria-describedby' ) as $attribute ) {
            if ( '' !== trim(SourceDom::attr($element, $attribute)) ) {
                return false;
            }
        }

        return true;
    }

    public function hasSubstantiveSourceDescendant(DOMElement $element): bool
    {
        if ( '' !== SourceDom::renderedTextContent($element) ) {
            return true;
        }
        foreach ( array( 'audio', 'button', 'canvas', 'form', 'iframe', 'img', 'input', 'object', 'picture', 'select', 'svg', 'textarea', 'video' ) as $tagName ) {
            if ( 0 < $element->getElementsByTagName($tagName)->length ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The one element child that carries content, skipping whitespace,
     * comments, and empty elements that render nothing.
     */
    public function soleElementChild(DOMElement $element): ?DOMElement
    {
        $child = null;
        foreach ( $element->childNodes as $node ) {
            // {@see WrapperDecision::soleChildSkip()} names the nodes that
            // carry no rendered, selector, or runtime boundary.
            if ( null !== WrapperDecision::soleChildSkip($this, $node) ) {
                continue;
            }
            if ( ! $node instanceof DOMElement || $child instanceof DOMElement ) {
                return null;
            }
            $child = $node;
        }

        return $child;
    }

    public function isExplicitlyDisplayNoneEmptyElement(DOMElement $element): bool
    {
        return 0 === SourceDom::childElementCount($element)
            && '' === trim($element->textContent ?? '')
            && 'none' === CssValueInspector::comparable((string) (SourceDeclarations::inline($element)['display'] ?? ''))
            && '' === trim(SourceDom::attr($element, 'class'))
            && '' === trim(SourceDom::attr($element, 'id'))
            && '' === trim(SourceDom::attr($element, 'role'))
            && array() === $this->sourceElementDescription->interactiveAttributes($element)
            && array() === SourceDom::safeDataAttributes($element);
    }

    /**
     * An empty `div`/`section`/`article`/`aside` with no rendered content
     * that the empty-visual policy drops, holding nothing or only elements
     * dropped alike: it converts to no block, so it is no sibling of a
     * wrapper's other child in the saved tree.
     */
    public function isDroppedEmptyFlowElement(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'div', 'section', 'article', 'aside' ), true)
            || '' !== trim($element->textContent ?? '')
            || $this->runtimeIslands->isRuntimeDomTarget($element)
        ) {
            return false;
        }
        if ( $this->isUnseenDecorationTree($element) ) {
            return true;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! $this->isDroppedEmptyFlowElement($child) ) {
                return false;
            }
        }

        return ! $this->shouldPreserveEmptyVisualElement($element);
    }

    public function shouldPreserveWrapper(DOMElement $element, ?string $asTag = null): bool
    {
        return $this->wrapperDisposition($element, $asTag)->isPreserve();
    }

    /** Whether, and why, a flow wrapper keeps its own block: {@see WrapperDecision::wrapperRetention()} (#7471). */
    public function wrapperDisposition(DOMElement $element, ?string $asTag = null): WrapperDisposition
    {
        return WrapperDecision::wrapperRetention($this, $element, $asTag);
    }

    /**
     * Every guard that keeps a single-child flow wrapper, for the refusal
     * ledger: {@see WrapperDecision::wrapperRetentionRefusals()} (#8254).
     *
     * @param Closure(): bool $isAuthorOwnedLayoutChild
     * @return list<string>
     */
    public function wrapperRetentionRefusals(DOMElement $element, Closure $isAuthorOwnedLayoutChild): array
    {
        return WrapperDecision::wrapperRetentionRefusals($this, $element, $isAuthorOwnedLayoutChild);
    }

    /**
     * Elide only a neutral chain, not a media shell whose positioned child
     * requires an intrinsic-size carrier. Keep identity on its real box.
     */
    public function isNeutralGeneratedComponentChain(DOMElement $element, string $tag): bool
    {
        $child = 1 === SourceDom::childElementCount($element) ? $element->firstElementChild : null;
        return 'div' === strtolower($tag) && '' === trim(SourceDom::attr($element, 'id'))
            && $child instanceof DOMElement && 'div' === strtolower($child->tagName)
            && !$this->session->authorSelectorProjectionState()->hasSemanticMarker($element) && !$this->styledClassBoundaries->hasStyledSourceClassBoundary($element)
            && $this->renderNeutral->isRenderNeutralWrapper($element) && $this->renderNeutral->isRenderNeutralWrapper($child)
            && $this->containsGeneratedComponentCandidate($element);
    }

    public function isWrapperPreservingTag(DOMElement $element, string $tag): bool
    {
        return ShellLandmarkPolicy::isWrapperPreservingTag($tag) || RichTextInlineTags::isUnknownHtmlElement($element);
    }

    public function isRuntimeDomTarget(DOMElement $element): bool
    {
        return $this->runtimeIslands->isRuntimeDomTarget($element);
    }

    public function hasSemanticSelectorMarker(DOMElement $element): bool
    {
        return $this->session->authorSelectorProjectionState()->hasSemanticMarker($element);
    }

    /** Resolving presentation attributes registers style carriers, so its position in the guard order is output. */
    public function hasPresentationAttributes(DOMElement $element): bool
    {
        return array() !== $this->styleResolver->presentationAttributes($element);
    }

    public function hasStructureSignals(DOMElement $element): bool
    {
        return array() !== $this->sourceElementDescription->structureSignals($element, array());
    }

    public function hasStyledSourceClassBoundary(DOMElement $element): bool
    {
        return $this->styledClassBoundaries->hasStyledSourceClassBoundary($element);
    }

    /**
     * A wrapper styled only through a type or combinator selector
     * (`.card>div{aspect-ratio:16/9;overflow:hidden}`) has no class boundary
     * and no presentation attributes: the stylesheet projector rewrites that
     * rule onto the tag marker carried by whichever block represents this
     * element. Eliding the wrapper leaves the marker without a carrier, so
     * the rule's box (ratio, clip, padding, paint) silently disappears.
     * A group keeps a section, header or other semantic tag as its own
     * element, so `section{padding:var(--gap) 0}` needs no marker and reaches
     * nothing once that element is gone (#10532).
     * Zero lengths, `display:block` and a bare `position:relative` are
     * resets, not an owned box (a containing block is owned by the
     * positioned-descendant policies).
     */
    public function tagMarkerOwnsWrapperBox(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( '' === $this->session->authorSelectorProjectionState()->tagMarker($tagName)
            && ! ShellLandmarkPolicy::isSemanticGroupTag($tagName) ) {
            return false;
        }
        foreach ( $this->emptyVisualTopologyEvidence($element) as $evidence ) {
            foreach ( $evidence['declarations'] as $property => $value ) {
                $value = CssValueInspector::comparable($value);
                if ( preg_match('/^-?0(?:\.0+)?(?:[a-z%]+)?(?:\s+-?0(?:\.0+)?(?:[a-z%]+)?)*$/', $value)
                    || ('display' === $property && in_array($value, array( 'block', 'flow-root' ), true))
                    || ('position' === $property && 'relative' === $value) ) {
                    continue;
                }
                return true;
            }
        }
        return false;
    }

    /**
     * A box styled only by declarations that have media/container variants
     * stays stylesheet-owned, so presentationAttributes() is empty. The rule
     * still paints the source wrapper: keep it as its own editable group,
     * without freezing one breakpoint's value inline (#6346). A styled class
     * boundary already owns its wrapper through the class hook.
     */
    public function responsiveStylesheetOwnsWrapperBox(DOMElement $element): bool
    {
        return array() !== $this->styleResolver->conditionalStyle()->responsiveStylesheetOwnedBoxDeclarations($element)
            && ! $this->styledClassBoundaries->hasStyledSourceClassBoundary($element);
    }

    private function containsGeneratedComponentCandidate(DOMElement $element): bool
    {
        foreach (SourceDom::descendantElements($element) as $descendant) {
            if ($this->generatedComponents->isCandidate($descendant)) return true;
        }
        return false;
    }

    /**
     * Return resting stylesheet declarations which prove an otherwise empty group
     * is authored layout, paint, or control topology. Stateful selectors never
     * contribute: source capture has no interaction state to prove.
     *
     * @return list<array{selector: string, declarations: array<string, string>, specificity: int, order: int, source_path: string, source_hash: string}>
     */
    public function emptyVisualTopologyEvidence(DOMElement $element): array
    {
        // Many decisions ask about one element. The answer is a function of
        // the matches its selector cache holds, so it lasts as long as they do.
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        if ( $cache !== $this->topologyEvidenceCache || $cache->revision() !== $this->topologyEvidenceRevision ) {
            $this->topologyEvidenceCache = $cache;
            $this->topologyEvidenceRevision = $cache->revision();
            $this->topologyEvidence = array();
        }
        return $this->topologyEvidence[$cache->elementKey($element)] ??= $this->readEmptyVisualTopologyEvidence($element);
    }

    private ?CssSelectorMatchCache $topologyEvidenceCache = null;

    private int $topologyEvidenceRevision = 0;

    /** @var array<string, list<array{selector: string, declarations: array<string, string>, specificity: int, order: int, source_path: string, source_hash: string}>> Evidence by element key. */
    private array $topologyEvidence = array();

    /** @return list<array{selector: string, declarations: array<string, string>, specificity: int, order: int, source_path: string, source_hash: string}> */
    private function readEmptyVisualTopologyEvidence(DOMElement $element): array
    {
        $evidence = array();
        $matchedRules = array();
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ( $this->session->authorStyleMatchCandidates($element) as $candidate ) {
            $ruleOrder = (int) $candidate['rule_order'];
            if ( isset($matchedRules[$ruleOrder])
                || ! ($candidate['parsed']['supported'] ?? false)
                || null !== ($candidate['parsed']['pseudo_state_suffix_span'] ?? null)
                || ! $cache->matches($element, $candidate['selector'], $candidate['parsed'])['matches']
            ) {
                continue;
            }
            $matchedRules[$ruleOrder] = true;
            $declarations = array_filter(
                $candidate['declarations'],
                fn (string $value, string $property): bool => $this->sourceElementClassifier->isNonNeutralVisualTopologyDeclaration($property, $value),
                ARRAY_FILTER_USE_BOTH
            );
            if ( array() !== $declarations ) {
                $evidence[] = array(
                    'selector' => $candidate['selector'],
                    'declarations' => $declarations,
                    'specificity' => CssSelectorMatcher::specificity($candidate['parsed']),
                    'order' => $ruleOrder,
                    'source_path' => (string) ($candidate['source_path'] ?? ''),
                    'source_hash' => (string) ($candidate['source_hash'] ?? ''),
                );
            }
        }
        return $evidence;
    }

    public function hasStaticPseudoElementRule(DOMElement $element): bool
    {
        foreach ( $this->session->sourceStyleResolutionState()->pseudoElementRules() as $rule ) {
            if ( $this->session->sourceStyleResolutionState()->matches($element, $rule['selector']) ) {
                return true;
            }
        }
        return false;
    }

    public function retainsEmptyRichTextInline(DOMElement $sourceInline): bool
    {
        $link = SourceDom::ancestorElement($sourceInline, 'a');

        return ( null !== $link && SourceDom::isNamedIconLink($link) )
            || $this->runtimeIslands->isRuntimeDomTarget($sourceInline)
            || $this->shouldPreserveEmptyVisualElement($sourceInline)
            || $this->hasStaticPseudoElementRule($sourceInline);
    }

    /**
     * An empty inline element that paints nothing and that no script reads:
     * its id only gives a page link a destination. An id an author rule names
     * cannot move to the block, which that rule would then style.
     * A repeated id belongs to its first element, as in a browser. An `<a>`
     * that answers to two different names is not one target.
     */
    public function isEmptyInlineFragmentTarget(DOMElement $element, bool $movesToBlock = false): bool
    {
        $tagName = strtolower($element->tagName);
        $id = SourceDom::namedFragmentTargetId($element);

        return '' !== $id
            && ( 'a' === $tagName
                ? ! $element->hasAttribute('href') && in_array(SourceDom::attr($element, 'name'), array( '', $id ), true)
                : $this->sourceElementClassifier->isInlineContentElement($tagName) )
            && 0 === SourceDom::childElementCount($element)
            && '' === trim($element->textContent ?? '')
            && array() === SourceDom::eventMetadata($element)
            // Outside RichText an `<a>` is kept for its name alone, so read only
            // what else would keep it.
            && ! ( 'a' === $tagName
                ? $this->inlineEmptyVisualIdentity($element) || $this->hasStaticPseudoElementRule($element) || $this->emptyElementFootprint->subtreeIsDrawnByStyles($element)
                : $this->retainsEmptyRichTextInline($element) )
            && ! ( ( $movesToBlock || 'a' === $tagName ) && $this->session->authorStyleAnalysis()->selectsId($id) )
            && SourceDom::isFirstFragmentTarget($element, $id)
            && ! DataAttributeReferences::isIdScriptReferenced($this->session, $element, $id);
    }

    /**
     * Whether an author `::before` or `::after` draws this textless inline
     * element, and nothing needs it to stay empty: a script that fills it, an
     * event handler, or an `:empty` rule.
     */
    public function isPseudoPaintedRichTextInline(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( ( 'a' !== $tagName && ! $this->sourceElementClassifier->isInlineContentElement($tagName) )
            || null !== SourceDom::ancestorElement($element, 'svg')
            || ! $this->styleResolver->mayGeneratePseudoElementBox($element)
            || ! $this->emptyElementFootprint->subtreeIsDrawnByStyles($element)
            || $this->runtimeIslands->isRuntimeDomTarget($element)
            || array() !== SourceDom::eventMetadata($element) ) {
            return false;
        }
        foreach ( $this->session->sourceStyleResolutionState()->pseudoElementRules() as $rule ) {
            if ( str_contains($rule['selector'], ':empty') && $this->session->sourceStyleResolutionState()->matches($element, $rule['selector']) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a text block without visible text still shows or offers
     * something inline: a named icon link, or an inline child the author's
     * styles draw, such as an icon-font glyph or a background image.
     */
    public function hasMeaningfulTextlessInline(DOMElement $element): bool
    {
        if ( SourceDom::containsNamedIconLink($element) ) {
            return true;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement
                && ( 'a' === strtolower($child->tagName) || $this->isInlineContentElement($child) )
                && $this->emptyElementFootprint->subtreeIsDrawnByStyles($child) ) {
                return true;
            }
        }

        return false;
    }

    public function hasEmptyVisualInlineChild(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->sourceElementClassifier->isInlineContentElement(strtolower($child->tagName)) && $this->shouldPreserveEmptyVisualElement($child) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether shared chrome still has to pair a device variant holding a page landmark by its layout shell. */
    public function pairsLandmarkVariants(): bool
    {
        return ! $this->session->sharedChromeIsPaired();
    }

    public function preservesScriptStateWrapper(DOMElement $element): bool
    {
        return $this->scriptStateDisposition($element)->isPreserve();
    }

    /** Whether the only state the wrapper holds is on which devices it is shown, which a Core block carries. */
    public function onlyShowsPerDevice(DOMElement $element): bool
    {
        return SourceDom::isDeviceVisibilityCarrier($element) && ! $this->scriptStateDisposition($element, true)->isPreserve();
    }

    /** Whether a wrapper's script-observed state needs a layout shell rather than a Core block, which carries `hidden` itself. */
    public function scriptStateNeedsLayoutShell(DOMElement $element): bool
    {
        return WrapperDecision::scriptState($this, $element, true)->isPreserve();
    }

    /**
     * Whether, and why, a wrapper holds script-observed state: {@see WrapperDecision::scriptState()} (#7471).
     * With `$coreCarriesDevice`, a folded device variant's tag alone is not
     * such state, because the Core block built for the wrapper carries it.
     */
    public function scriptStateDisposition(DOMElement $element, bool $coreCarriesDevice = false): WrapperDisposition
    {
        return WrapperDecision::scriptState($this, $element, false, $coreCarriesDevice);
    }
}
