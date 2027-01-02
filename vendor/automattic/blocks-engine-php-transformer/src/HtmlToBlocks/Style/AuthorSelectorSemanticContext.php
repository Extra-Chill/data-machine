<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ParagraphImageUnwrapping;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperCoalescer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ListStructure;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\TableClassificationPolicy;
use Closure;
use DOMElement;

/** Conversion-policy decisions required while projecting author selector identities. */
final class AuthorSelectorSemanticContext
{
    /**
     * @param Closure(DOMElement): bool $preservesEmptyVisualElement
     */
    public function __construct(
        public readonly AuthorLayoutOwnership $authorLayoutOwnership,
        private readonly ListStructure $listStructure,
        private readonly StyleResolver $styleResolver,
        private readonly WrapperCoalescer $wrapperCoalescer,
        private readonly Closure $preservesEmptyVisualElement,
        private readonly HtmlTransformerSession $session,
        private readonly TableClassificationPolicy $tableClassificationPolicy,
        private readonly ParagraphImageUnwrapping $paragraphImages,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly EmptyElementFootprint $footprint
    ) {}

    public function isStructuralListItem(DOMElement $element): bool
    {
        return $this->listStructure->isStructuralListItem($element);
    }

    /**
     * An empty painted inline element outside RichText (`<i></i>` drawn as a
     * dot) lowers to a spacer or group of its own, never to a RichText run.
     * Author selectors that name its tag must address that block, so it needs
     * a semantic marker rather than a rich-text marker no block carries.
     */
    public function lowersToEmptyBlock(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'span', 'i', 'b', 'em', 'strong', 'small', 'mark', 's', 'u' ), true)
            || 0 !== SourceDom::childElementCount($element)
            || '' !== trim($element->textContent ?? '')
            // An icon font's letter is text: it stays a run in a paragraph.
            || $this->styleResolver->typography()->hasBeforeFontGlyph($element) ) {
            return false;
        }
        // A list item kept as a group holds blocks, not one RichText value.
        $item = SourceDom::ancestorElement($element, 'li');
        $host = $item instanceof DOMElement && $this->isStructuralListItem($item) ? $item : $element;
        for ( $parent = $element->parentNode; $parent instanceof DOMElement && ! $parent->isSameNode($host); $parent = $parent->parentNode ) {
            if ( in_array(strtolower($parent->tagName), array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li' ), true) ) {
                return false;
            }
        }

        return ($this->preservesEmptyVisualElement)($element);
    }

    public function requiresIndependentSemanticWrapper(DOMElement $element): bool
    {
        if ( 'span' !== strtolower($element->tagName) || $this->authorLayoutOwnership->isRichTextInlineContext($element) ) {
            return false;
        }

        if ( $this->authorLayoutOwnership->ownsPositioningGeometry($element) ) {
            return true;
        }

        if ( $this->lowersToEmptyBlock($element) ) {
            return true;
        }

        $parent = $element->parentNode instanceof DOMElement ? $element->parentNode : null;
        if ( ! $parent instanceof DOMElement || ! $this->wrapperCoalescer->isStructuralLayoutElement($parent) ) {
            return false;
        }

        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        // A grid placement belongs to this inline node. Keep phrasing-only grid
        // siblings in one RichText container rather than replacing their direct
        // grid items with Group/Paragraph wrappers.
        if ( 'grid' === CssValueInspector::comparable((string) ($this->styleResolver->presentationDeclarations($parent)['display'] ?? '')) && ( '' !== trim((string) ($declarations['grid-column'] ?? '')) || '' !== trim((string) ($declarations['grid-row'] ?? '')) ) ) {
            return false;
        }
        $display = CssValueInspector::comparable((string) ($declarations['display'] ?? 'inline'));
        if ( 'block' === $display ) {
            return true;
        }

        foreach ( array( 'font-size', 'line-height', 'letter-spacing', 'text-transform', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border', 'border-width', 'border-color', 'border-radius', 'margin', 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height' ) as $property ) {
            if ( '' !== trim((string) ($declarations[$property] ?? '')) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an element is an in-flow inline box in block flow at every
     * viewport.
     *
     * Its line belongs to the parent, whose font and line height set the
     * line's minimum height (the strut), and neighbouring inline content
     * shares it. A block of its own would size the line from its own font.
     * False beside loose text, whose spaces the text's own paragraph drops,
     * and for link text and icons, which have their own lowering.
     */
    public function staysOnParentLine(DOMElement $element): bool
    {
        if ( ( $element->parentNode instanceof DOMElement && SourceDom::hasDirectText($element->parentNode) )
            || SourceDom::ancestorElement($element, 'a') instanceof DOMElement
            || 0 < $element->getElementsByTagName('svg')->length ) {
            return false;
        }
        $participation = LayoutParticipation::resolve($element, $this->styleResolver);
        if ( ! $participation->isInline() || 'inline' !== $participation->sourceDisplay ) {
            return false;
        }
        $inFlow   = array( 'display' => array( '', 'inline' ), 'position' => array( '', 'static', 'relative' ), 'float' => array( '', 'none' ) );
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array_keys($inFlow));
        $resting  = $this->styleResolver->structuralPresentationDeclarations($element);
        foreach ( $inFlow as $property => $allowed ) {
            foreach ( array_merge($declared[$property] ?? array(), array( (string) ($resting[$property] ?? '') )) as $value ) {
                if ( ! in_array(CssValueInspector::comparable($this->styleResolver->customProperties->resolve($value, $element)), $allowed, true) ) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param array<string, mixed> $parsed */
    public function tableSelectorNeedsStructuralProjection(array $parsed, DOMElement $element): bool
    {
        return TableSelectorProjectionPolicy::needsStructuralProjection($parsed, $element);
    }

    /** Whether the part of the table is saved as a group or columns, so no table element is left for a selector to match. */
    public function lowersTablePart(DOMElement $part, DOMElement $table): bool
    {
        return $this->tableClassificationPolicy->hasRows($table)
            ? $this->tableClassificationPolicy->lowersTablePart($part)
            : ! $this->runtimeIslands->shouldPreserveRowlessTable($table);
    }

    public function isRepresentableTable(DOMElement $table): bool
    {
        return $this->session->authorSelectorProjectionState()->tableRepresentable(
            spl_object_id($table),
            fn (): bool => (bool) $this->tableClassificationPolicy->classify($table)['representable']
        );
    }

    /**
     * Whether conversion emits this source element as a block of another
     * element type (a paragraph that only wraps an image becomes a figure),
     * which changes the type-sibling positions structural selectors see.
     */
    public function convertsToOtherElementType(DOMElement $element): bool
    {
        return $this->lowersCanvas($element)
            || ('p' === strtolower($element->tagName) && $this->paragraphImages->paragraphImageChild($element) instanceof DOMElement);
    }

    /**
     * Whether the element is an empty marker box conversion leaves out, so an
     * author rule reaching later siblings through it (`.at-start ~ div .item`)
     * finds nothing in the block tree.
     */
    public function dropsEmptySibling(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array( 'div', 'span' ), true)
            && ! $element->firstElementChild instanceof DOMElement
            && '' === trim($element->textContent ?? '')
            && '' !== trim($element->getAttribute('class'))
            && ! $this->runtimeIslands->isRuntimeDomTarget($element)
            && ! ($this->preservesEmptyVisualElement)($element);
    }

    /** Whether the element is a canvas saved as a group or not at all; one within a line of text stays in that text's markup. */
    private function lowersCanvas(DOMElement $element): bool
    {
        return $this->runtimeIslands->isInertCanvas($element) && ! $this->authorLayoutOwnership->isRichTextInlineContext($element);
    }

    /** Whether the element is a canvas whose empty box is saved as a group that author rules must still reach. */
    public function lowersCanvasToGroup(DOMElement $element): bool
    {
        return $this->lowersCanvas($element) && $this->footprint->unpaintedReplacedBoxIsVisible($element);
    }
}
