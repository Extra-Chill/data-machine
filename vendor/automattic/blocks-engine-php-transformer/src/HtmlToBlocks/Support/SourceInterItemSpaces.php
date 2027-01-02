<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationProvenanceState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use DOMElement;
use DOMText;

final class SourceInterItemSpaces
{
    /** The characters CSS collapses into one space. */
    private const COLLAPSIBLE = " \t\n\r\f";

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly SourceElementClassifier $sourceElementClassifier
    ) {
    }

    /**
     * Inline-level items that the source separated by collapsible whitespace
     * share their line with one space of the parent's font between each pair.
     * A container block's inner blocks serialize back to back, so the items
     * lost that space. Keep one between their placeholders, where WordPress
     * renders it as the source did. Only adjacent inline-level pairs get one:
     * a block-level sibling (a heading above a row of icon links) breaks the
     * line, and the whitespace beside it collapses in the source as well.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    public function apply(array $block, ?DOMElement $sourceElement, TransformationProvenanceState $provenance): array
    {
        $innerContent = $block['innerContent'] ?? null;
        if ( ! $sourceElement instanceof DOMElement || ! is_array($innerContent) ) {
            return $block;
        }
        $gaps = $this->spacedSourceGaps($sourceElement, $block['innerBlocks'] ?? array(), $provenance);
        if ( array() === $gaps ) {
            return $block;
        }
        $spaced = array();
        $previousWasBlock = false;
        $blockIndex = -1;
        foreach ( $innerContent as $part ) {
            if ( null === $part && $previousWasBlock && isset($gaps[$blockIndex]) ) {
                $spaced[] = ' ';
            }
            $spaced[] = $part;
            $previousWasBlock = null === $part;
            if ( null === $part ) {
                ++$blockIndex;
            }
        }
        $block['innerContent'] = $spaced;
        $block['innerHTML'] = implode('', array_filter($spaced, 'is_string'));

        return $block;
    }

    /**
     * Indexes `i` of emitted blocks whose gap to block `i + 1` holds a space
     * the source drew between their adjacent, in-flow inline source elements.
     *
     * @param array<int, array<string, mixed>> $innerBlocks
     * @return array<int, true>
     */
    private function spacedSourceGaps(DOMElement $parent, array $innerBlocks, TransformationProvenanceState $provenance): array
    {
        if ( count($innerBlocks) < 2 ) {
            return array();
        }
        // The source markup first: the elements and loose text, and whether
        // collapsible whitespace separates each from the one before it.
        // `</a><a>` has no space to give back.
        $items = array();
        $whitespace = array();
        $space = false;
        foreach ( $parent->childNodes as $node ) {
            if ( XML_COMMENT_NODE === $node->nodeType ) {
                continue;
            }
            if ( ! $node instanceof DOMElement && ! $node instanceof DOMText ) {
                return array();
            }
            $text = $node instanceof DOMText ? $node->data : '';
            if ( $node instanceof DOMText && '' === trim($text, self::COLLAPSIBLE) ) {
                $space = $space || '' !== $text;
                continue;
            }
            if ( array() !== $items ) {
                $whitespace[] = $space || ltrim($text, self::COLLAPSIBLE) !== $text;
            }
            $items[] = $node;
            $space = rtrim($text, self::COLLAPSIBLE) !== $text;
        }
        if ( 1 === preg_match('/flex|grid|box|contents|none|table/', $this->styleResolver->resolvedDeclaration($parent, 'display'))
            || ! in_array($this->styleResolver->resolvedDeclaration($parent, 'white-space'), array( '', 'normal', 'nowrap' ), true) ) {
            return array();
        }
        // An omitted source child (e.g. an empty prefix) must not shift every
        // subsequent gap. Use provenance when a positional pairing won't work;
        // only transfer gaps between verified adjacent source siblings.
        $firsts = $lasts = array_keys($items);
        if ( count($items) !== count($innerBlocks) ) {
            $sourceIndexes = array();
            foreach ( $items as $index => $item ) {
                $sourceIndexes[spl_object_id($item)] = $index;
            }
            $firsts = array();
            foreach ( $innerBlocks as $block ) {
                $source = $provenance->sourceElement((int) ($block['_source_provenance_id'] ?? 0));
                $firsts[] = $source instanceof DOMElement ? ($sourceIndexes[spl_object_id($source)] ?? null) : null;
            }
            $lasts = $firsts;
            // A run of loose text has no source element of its own. Its
            // paragraph spans the items between its neighbours.
            foreach ( $innerBlocks as $index => $block ) {
                if ( null === $firsts[$index] && 'core/paragraph' === ($block['blockName'] ?? null) ) {
                    $previous = 0 === $index ? -1 : $lasts[$index - 1];
                    $next = $index + 1 === count($innerBlocks) ? count($items) : $firsts[$index + 1];
                    $firsts[$index] = null === $previous ? null : $previous + 1;
                    $lasts[$index] = null === $next ? null : $next - 1;
                }
            }
        }

        $gaps = array();
        foreach ( $lasts as $index => $last ) {
            if ( null !== $last && ($whitespace[$last] ?? false)
                && $last + 1 === ($firsts[$index + 1] ?? null)
                && $this->sharesSpace($items[$last], $items[$last + 1]) ) {
                $gaps[$index] = true;
            }
        }

        return $gaps;
    }

    private function sharesSpace(DOMElement|DOMText $before, DOMElement|DOMText $after): bool
    {
        foreach ( array( array( $before, $after ), array( $after, $before ) ) as list( $item, $other ) ) {
            if ( ! $item instanceof DOMElement ) {
                continue;
            }
            // An image's own figure restores the space between it and loose text.
            $image = 'img' === strtolower($item->tagName) || 0 < $item->getElementsByTagName('img')->length;
            if ( ! $this->isInFlowInline($item) || ( $image && $other instanceof DOMText ) ) {
                return false;
            }
        }

        return true;
    }

    private function isInFlowInline(DOMElement $item): bool
    {
        $display = $this->styleResolver->resolvedDeclaration($item, 'display');
        $inline = '' === $display
            ? $this->sourceElementClassifier->isInlineSourceElement(strtolower($item->tagName)) || in_array(strtolower($item->tagName), array( 'button', 'img', 'input', 'select', 'textarea' ), true)
            : 1 === preg_match('/^inline(?:-[a-z-]+)?$/', $display);

        return $inline
            && in_array($this->styleResolver->resolvedDeclaration($item, 'float'), array( '', 'none' ), true)
            && ! in_array($this->styleResolver->resolvedDeclaration($item, 'position'), array( 'absolute', 'fixed' ), true);
    }
}
