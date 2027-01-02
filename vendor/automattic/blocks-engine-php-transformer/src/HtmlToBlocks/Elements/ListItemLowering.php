<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\DetailsPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorLayoutOwnership;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStylesheetProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DisclosureControlPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/**
 * Lowers the members of a source list into core/list-item blocks, with
 * nested lists as inner blocks.
 */
final class ListItemLowering
{
    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly PatternTreeConverter $tree,
        private readonly Runtime $runtime,
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver,
        private readonly ListStructure $listStructure,
        private readonly RichTextMaterializer $richTextMaterializer,
        private readonly WrapperCoalescer $wrapperCoalescer,
        private readonly AuthorLayoutOwnership $authorLayoutOwnership,
        private readonly RenderNeutralElements $renderNeutralElements,
        private readonly EmptyVisualRetentionPolicy $emptyVisualRetention
    ) {
    }

    /** @param array<int, array<string, mixed>> $fallbacks @return array<string, mixed> */
    public function decomposeStructuralList(DOMElement $list, array &$fallbacks): array
    {
        $items = array();
        $contents = new \SplObjectStorage();
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( 'li' === strtolower($child->tagName) ) {
                $contents[$child] = $this->itemContentBlocks($child, $fallbacks);
            }
        }
        $native = $this->boxlessTextList($list, $contents) ?? $this->paragraphTextList($list, $contents);
        if ( null !== $native ) {
            return $native;
        }
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( isset($contents[$child]) ) {
                array_push($items, ...$this->structuralItemBlocks($child, $contents[$child]));
                continue;
            }
            if ( ! $this->listStructure->isListItemWrapper($child) ) {
                array_push($items, ...$this->structuralMemberBlocks($child, $fallbacks));
                continue;
            }
            $wrapped = array();
            foreach ( $child->childNodes as $item ) {
                if ( $item instanceof DOMElement ) {
                    array_push($wrapped, ...$this->structuralMemberBlocks($item, $fallbacks));
                }
            }
            // A wrapper the author sizes, spaces or lays out is the box the
            // list places, and its items fit inside it. Any other adds nothing.
            if ( array() !== $wrapped && ! $this->renderNeutralElements->isInitialBlockBoxWrapper($child) ) {
                $wrapped = array( $this->blocks->createBlock('core/group', $this->authorLayoutOwnership->cssOwnedGroupAttributes($child), $wrapped, $child) );
            }
            array_push($items, ...$wrapped);
        }

        return $this->blocks->createBlock(
            'core/group',
            // This list is already materializing as a Group, so carrying its own
            // alignment cannot introduce the extra topology avoided by the
            // generic presentation resolver's text-align gate.
            array_merge($this->authorLayoutOwnership->cssOwnedGroupAttributes($list, true), array( 'tagName' => strtolower($list->tagName) )),
            $items,
            $list
        );
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return list<array<string, mixed>>
     */
    private function structuralMemberBlocks(DOMElement $child, array &$fallbacks): array
    {
        if ( 'li' !== strtolower($child->tagName) ) {
            $block = $this->listStructure->listNonItemChildCarriesContent($child) ? $this->tree->element($child, $fallbacks, true) : null;
            return null === $block ? array() : array( $block );
        }

        return $this->structuralItemBlocks($child, $this->itemContentBlocks($child, $fallbacks));
    }

    /**
     * The blocks an item's own content lowers to. A toggle and the panel it
     * opens are one core/details, which only the item holding both can show.
     * An item that lays out its own children keeps them, as a flow container
     * with an author layout does.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return list<array<string, mixed>>
     */
    private function itemContentBlocks(DOMElement $item, array &$fallbacks): array
    {
        $block = $this->listStructure->laysOutChildren($item) ? null : $this->tree->patterns($item, $fallbacks, array( DetailsPattern::class ));
        if ( null === $block ) {
            $children = $this->tree->children($item, $fallbacks, true);
            foreach ($children as &$child) {
                if ( 'core/spacer' === $child['blockName'] || ( 'core/group' === $child['blockName']
                    && in_array(EngineMarker::EMPTY_VISUAL_GROUP_CLASS, SourceDom::tokens((string) ($child['attrs']['className'] ?? '')), true) ) ) {
                    $child['attrs']['metadata'][EngineMarker::LIST_VISUAL_BOX_METADATA] = true;
                }
            }
            unset($child);
            return $children;
        }
        $this->session->rememberNativeDisclosure($item);
        // The recognizer writes the item's identity and box on the block it
        // returns. The item's own Group carries them, so they are taken off here.
        if ( 'core/details' !== $block['blockName'] ) {
            return $block['innerBlocks'];
        }
        $attrs = array_intersect_key($block['attrs'], array( 'summary' => true, 'showContent' => true ));
        $markers = array_filter(
            SourceDom::tokens((string) ($block['attrs']['className'] ?? '')),
            static fn (string $class): bool => str_starts_with($class, DisclosureControlPresentation::SUMMARY_MARKER_PREFIX) || DisclosureControlPresentation::MADE_DETAILS_CLASS === $class
        );
        if ( array() !== $markers ) {
            $attrs['className'] = implode(' ', $markers);
        }

        return array( $this->blocks->createBlock('core/details', $attrs, $block['innerBlocks']) );
    }

    /**
     * The list as core/list when every item lowered to one paragraph that is
     * only an inline layout carrier. That paragraph renders no box, so a list
     * item holding its text renders the same, and the list saves one block per
     * item in place of two. A link in it keeps the carrier, which lays the link
     * out, and an item that lays out its own children keeps them as blocks.
     *
     * @param \SplObjectStorage<DOMElement, list<array<string, mixed>>> $contents The blocks each item lowered to.
     * @return array<string, mixed>|null
     */
    private function boxlessTextList(DOMElement $list, \SplObjectStorage $contents): ?array
    {
        $texts = array();
        foreach ( $this->listStructure->listMemberElements($list) as $member ) {
            $blocks = $contents[$member] ?? array();
            $attrs = $blocks[0]['attrs'] ?? array();
            $content = $attrs['content'] ?? null;
            if ( 1 !== count($blocks) || 'core/paragraph' !== $blocks[0]['blockName'] || ! is_string($content)
                || array( 'className' => AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS ) !== array_diff_key($attrs, array( 'content' => true ))
                || 1 === preg_match('/<a\b/i', $content) || ! $this->runtime->hasVisibleText($content)
                || $this->listStructure->laysOutChildren($member) ) {
                return null;
            }
            $texts[] = array( $member, $content );
        }
        if ( array() === $texts ) {
            return null;
        }
        $items = array();
        foreach ( $texts as [$item, $content] ) {
            $items[] = $this->blocks->createBlock('core/list-item', array_merge($this->styleResolver->presentationAttributes($item), array( 'content' => $content )), array(), $item);
        }

        return $this->blocks->createBlock(
            'core/list',
            array_merge($this->styleResolver->presentationAttributes($list, array(), array( 'text-align' )), 'ol' === strtolower($list->tagName) ? array( 'ordered' => true ) : array()),
            $items,
            $list
        );
    }

    /** What a list item saves of the paragraph it takes the place of. */
    private const PARAGRAPH_ATTRIBUTES = array('content' => true, 'className' => true, 'anchor' => true, 'style' => true, 'textColor' => true, 'fontSize' => true, 'fontFamily' => true, 'metadata' => true);

    /**
     * The list as core/list when every item holds one paragraph whose box is
     * the item's and the capture and the rules prove the item can take its
     * classes ({@see WrapperCoalescer::textItems()}).
     *
     * @param \SplObjectStorage<DOMElement, list<array<string, mixed>>> $contents The blocks each item lowered to.
     * @return array<string, mixed>|null
     */
    private function paragraphTextList(DOMElement $list, \SplObjectStorage $contents): ?array
    {
        $members = array();
        foreach ( $this->listStructure->listMemberElements($list) as $member ) {
            $blocks = $contents[$member] ?? array();
            $attrs = $blocks[0]['attrs'] ?? array();
            if ( 'li' !== strtolower($member->tagName) || 1 !== count($blocks) || 'core/paragraph' !== $blocks[0]['blockName'] || ! is_string($attrs['content'] ?? null)
                || array() !== array_diff_key($attrs, self::PARAGRAPH_ATTRIBUTES) || ! $this->runtime->hasVisibleText($attrs['content']) || $this->listStructure->laysOutChildren($member) ) {
                return null;
            }
            $members[] = array( $member, $blocks[0] );
        }
        $texts = array() === $members ? null : $this->wrapperCoalescer->textItems($members);
        if ( null === $texts ) {
            return null;
        }
        $items = array();
        foreach ( $texts['items'] as $index => $text ) {
            $items[] = $this->blocks->createBlock('core/list-item', $text['attrs'], array(), $members[$index][0]);
        }

        $attrs = array_merge($this->styleResolver->presentationAttributes($list, array(), array( 'text-align' )), 'ol' === strtolower($list->tagName) ? array( 'ordered' => true ) : array());
        if ( array() !== $texts['marker'] ) {
            $rule = implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($texts['marker']), $texts['marker']));
            $carrier = $this->session->layoutGeometryState()->allocateCarrier('list-marker' . "\n" . $rule);
            $this->session->layoutGeometryState()->registerRule($carrier, '.' . $carrier . '>li::marker{' . $rule . '}');
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $carrier);
        }

        return $this->blocks->createBlock('core/list', $attrs, $items, $list);
    }

    /**
     * @param list<array<string, mixed>> $children The blocks the item lowered to.
     * @return list<array<string, mixed>>
     */
    private function structuralItemBlocks(DOMElement $child, array $children): array
    {
        if ( array() === $children ) {
            // An item holding only line breaks still takes its line.
            $content = $this->listItemContentWithoutNestedLists($child);
            if ( 0 === $child->getElementsByTagName('br')->length || ! $this->runtime->hasVisibleText($content) ) {
                return array();
            }
            $children = array( $this->blocks->createBlock('core/paragraph', array(
                'content' => $content,
                'className' => 'blocks-engine-synthetic-paragraph',
            )) );
        }
        if ( null === WrapperDecision::singleChildCandidate($children) ) {
            $coalesced = $this->wrapperCoalescer->coalescedSingleGroupWrapper($child, $children[0]);
            if ( null !== $coalesced ) {
                return array( $coalesced );
            }
        }

        return array( $this->blocks->createBlock(
            'core/group',
            array_merge($this->authorLayoutOwnership->cssOwnedGroupAttributes($child), array( 'tagName' => 'li' )),
            $children,
            $child
        ) );
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<int, array<string, mixed>>
     */
    public function listItems(DOMElement $list, array &$fallbacks): array
    {
        $items = array();
        foreach ( $this->listStructure->listMemberElements($list) as $child ) {
            if ( 'li' !== strtolower($child->tagName) ) {
                if ( ! $this->listStructure->listNonItemChildCarriesContent($child) ) {
                    continue;
                }

                // Keep the source element itself (not just its text) inside
                // the synthetic item, so bare anchors retain their links and
                // styling. Do not mutate the source DOM used by CSS matching.
                $wrapper = $child->ownerDocument->createElement('li');
                $wrapper->appendChild($child->cloneNode(true));
                $items[] = $this->blocks->createBlock('core/list-item', array(
                    'content' => $this->listItemContentWithoutNestedLists($wrapper),
                ));
                continue;
            }

            $nested = array();
            foreach ( $this->listStructure->nestedListRoots($child) as $nestedList ) {
                $nestedBlock = $this->tree->element($nestedList, $fallbacks, true);
                if ( null !== $nestedBlock ) {
                    $nested[] = $nestedBlock;
                }
            }

            $content = $this->listItemContentWithoutNestedLists($child);
            if ( ! $this->runtime->hasVisibleText($content) && array() === $nested && ! $this->emptyVisualRetention->hasMeaningfulTextlessInline($child) ) {
                if ( $this->emptyVisualRetention->shouldPreserveEmptyVisualElement($child) ) {
                    $this->session->transformationEvidenceState()->recordConversionDiagnostic(array(
                        'code'     => 'html_empty_list_item_dropped',
                        'severity' => 'warning',
                        'selector' => SourceDom::elementSelector($child),
                        'message'  => 'Dropped a list item without content whose own box the source styles draw or size.',
                    ));
                }
                continue;
            }

            $items[] = $this->blocks->createBlock('core/list-item', array_merge($this->styleResolver->presentationAttributes($child), array( 'content' => $content )), $nested, $child);
        }

        return $items;
    }

    private function listItemContentWithoutNestedLists(DOMElement $item): string
    {
        $content = $item->cloneNode(true);
        if ( ! $content instanceof DOMElement ) {
            return SourceDom::innerHtmlWithoutTags($item, array( 'ul', 'ol', 'menu' ));
        }

        // The elements the source authored: the colour carriers added next are
        // generated, and a source-tag marker would give them the author's
        // rules for a tag the source never used.
        $authored = new \SplObjectStorage();
        // The copy has no ancestors, so a rule such as `.status i` no longer
        // matches in it: the source element decides whether an empty one paints.
        $painted = new \SplObjectStorage();
        $sources = $item->getElementsByTagName('*');
        foreach ( $content->getElementsByTagName('*') as $index => $descendant ) {
            $authored[$descendant] = true;
            $source = $sources->item($index);
            if ( $source instanceof DOMElement && ! $source->hasChildNodes() && $this->emptyVisualRetention->retainsEmptyRichTextInline($source) ) {
                $painted[$descendant] = true;
            }
        }
        $this->richTextMaterializer->carryFormatRunColors($item, $content);
        $directLists = array();
        foreach ( $content->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'ul', 'ol', 'menu' ), true) ) {
                $directLists[] = $child;
            }
        }
        // A menu item kept as rich text is saved at rest; the served route
        // restores its current link.
        $this->session->reusableComponentState()->withRestingNavigationEvidence($item, $content);
        foreach ( $directLists as $directList ) {
            $content->removeChild($directList);
        }
        RouteStateProjector::withRestingNavigation($content);
        // A render-neutral sole paragraph is the item's own text.
        if ( null !== $this->listStructure->neutralItemParagraph($item) ) {
            foreach ( $content->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    SourceDom::unwrapElement($child);
                    break;
                }
            }
        }
        // Wrapped rich HTML remains inside core/list-item content so its authored
        // topology survives. Materialize every source-tag marker that author CSS
        // rewrites, not just nested list leaves.
        foreach ( $content->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement || ! isset($authored[$descendant]) ) {
                continue;
            }
            $marker = $this->session->authorSelectorProjectionState()->tagMarker($descendant->tagName);
            if ( '' !== $marker ) {
                $descendant->setAttribute('class', SourceDom::mergeClassNames(SourceDom::attr($descendant, 'class'), $marker));
            }
        }

        return $this->richTextMaterializer->content($content, paintedInlines: $painted);
    }
}
