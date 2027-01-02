<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStylesheetProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMElement;
use DOMNode;

/**
 * Lowers inline flow wrappers: a div of inline content split by line breaks
 * becomes one paragraph, and an inline token group becomes a group of
 * paragraphs.
 */
final class InlineFlowLowering
{
    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly PatternTreeConverter $tree,
        private readonly StyleResolver $styleResolver,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly RichTextMaterializer $richTextMaterializer,
        private readonly Runtime $runtime,
        private readonly StandaloneBreakLowering $standaloneBreaks,
        private readonly HtmlTransformerSession $session
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function textFlowBlockFromElement(DOMElement $element): ?array
    {
        if ( 'div' !== strtolower($element->tagName) || '' !== trim(SourceDom::attr($element, 'id')) || '' !== trim(SourceDom::attr($element, 'role')) ) {
            return null;
        }

        $hasLineBreak = false;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($child->tagName);
            if ( 'br' === $tagName ) {
                $hasLineBreak = true;
            }
            if ( 'br' !== $tagName && ! $this->sourceElementClassifier->isInlineContentElement($tagName) && 'a' !== $tagName ) {
                return null;
            }
        }

        if ( ! $hasLineBreak ) {
            return null;
        }

        $content = $this->richTextMaterializer->contentWithoutDecorativeSvg($element);
        if ( ! $this->runtime->hasVisibleText($content) ) {
            return null;
        }

        // The paragraph is the source div's own block box. A div has no UA
        // block margins, so mark it for the before-author reset that removes
        // the paragraph's 1em margins; authored margins still win.
        $attrs = $this->styleResolver->presentationAttributes($element);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), HtmlCompilation::LOWERED_PARAGRAPH_CLASS);
        $attrs['content'] = $content;

        return $this->blocks->createBlock('core/paragraph', $attrs, array(), $element);
    }

    public function inlineTokenGroupBlockFromElement(DOMElement $element, array &$fallbacks): ?array
    {
        if ( ! ShellLandmarkPolicy::isInlineTokenContainerTag($element->tagName) ) {
            return null;
        }

        if ( ! $this->sourceElementClassifier->hasInlineTokenGroupSignal($element) ) {
            return null;
        }

        $children = array();
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return null;
                }
                continue;
            }

            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            if ( ! $this->sourceElementClassifier->isInlineTokenItemElement($child) ) {
                return null;
            }

            $tagName = strtolower($child->tagName);
            if ( in_array($tagName, array( 'a', 'button' ), true) ) {
                $block = $this->tree->element($child, $fallbacks, true);
                if ( null === $block ) {
                    return null;
                }
                $children[] = $block;
                continue;
            }

            $content = $this->styleResolver->innerHtml($child);
            if ( ! $this->runtime->hasVisibleText($content) ) {
                return null;
            }
            $children[] = $this->blocks->createBlock('core/paragraph', array_merge($this->styleResolver->presentationAttributes($child), array( 'content' => $content )), array(), $child);
        }

        if ( count($children) < 2 ) {
            return null;
        }

        return $this->blocks->createBlock('core/group', $this->styleResolver->presentationAttributes($element), $children, $element);
    }

    /** Classes of a paragraph that only carries one inline source node. */
    private const RUN_PARAGRAPH_CLASSES = array(
        SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS,
        SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS,
        SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS,
        AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS,
    );

    /**
     * Text, inline formatting and `<br>` between two blocks of a flow
     * container are one run of lines, so they become one paragraph, not one
     * per node. The items of a flex or grid container stay apart.
     *
     * @param list<array{DOMNode, int}> $converted Each child with the index of its first block.
     * @param array<int, array<string, mixed>> $blocks
     * @return array<int, array<string, mixed>>
     */
    public function joinPhrasingRuns(DOMElement $parent, array $converted, array $blocks): array
    {
        if ( count($converted) < 2 || $this->styleResolver->breakContinuesItem($parent) ) {
            return $blocks;
        }

        $runs = array();
        $run = array();
        foreach ( $converted as $index => [ $node, $start ] ) {
            $own = array_slice($blocks, $start, ($converted[$index + 1][1] ?? count($blocks)) - $start);
            $content = $this->runContent($node, $own, array() === $run);
            if ( null !== $content ) {
                $run[] = array( 'node' => $node, 'start' => $start, 'count' => count($own), 'content' => $content, 'classes' => SourceDom::tokens((string) ($own[0]['attrs']['className'] ?? '')) );
                continue;
            }
            $runs[] = $run;
            $run = array();
        }
        $runs[] = $run;

        foreach ( array_reverse($runs) as $run ) {
            $paragraph = $this->runParagraph($parent, $run);
            if ( null !== $paragraph ) {
                array_splice($blocks, $run[0]['start'], array_sum(array_column($run, 'count')), array( $paragraph ));
            }
        }

        return $blocks;
    }

    /**
     * The RichText one source node adds to its run, or null when the node
     * became something other than plain inline text.
     *
     * @param array<int, array<string, mixed>> $own The blocks the node became.
     */
    private function runContent(DOMNode $node, array $own, bool $startsRun): ?string
    {
        if ( $node instanceof DOMElement && array() === $own ) {
            // Breaks that open the container are empty lines. After an inline
            // box, the first one only ends the line of that box.
            $breaks = 'br' === strtolower($node->tagName) ? 1 : $node->getElementsByTagName('br')->length;
            return 0 === $breaks || '' !== trim($node->textContent) || ! $this->isInlineBox($node) || ( $startsRun && null !== $this->lineSibling($node, 'previousSibling') )
                ? null
                : str_repeat('<br>', $breaks);
        }
        $attrs = $own[0]['attrs'] ?? array();
        $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));
        if ( 1 !== count($own) || 'core/paragraph' !== ($own[0]['blockName'] ?? null) || array() === $classes || array() !== array_diff($classes, self::RUN_PARAGRAPH_CLASSES) ) {
            return null;
        }
        if ( ! $node instanceof DOMElement ) {
            $text = $node->textContent ?? '';
            $parent = $node->parentNode;
            return $this->runtime->escapeHtml($parent instanceof DOMElement && $this->richTextMaterializer->preservesInlineSpaces($parent)
                ? $text
                : (string) preg_replace('/[ \t\r\n\f]+/', ' ', $text));
        }
        if ( ! $this->isInlineBox($node) ) {
            return null;
        }

        // Presentation the paragraph took over belongs to the inline element
        // again. A `<br>` behind the element is a node of the run itself.
        return array() === array_diff_key($attrs, array( 'className' => true, 'content' => true )) && 1 === preg_match('/^<p[^>]*>(.*?)(?:<br>)*<\/p>$/s', (string) ($own[0]['innerHTML'] ?? ''), $match)
            ? $match[1]
            : $this->richTextMaterializer->content($node, array(), true);
    }

    /**
     * @param list<array{node: DOMNode, start: int, count: int, content: string, classes: list<string>}> $run
     * @return array<string, mixed>|null
     */
    private function runParagraph(DOMElement $parent, array $run): ?array
    {
        // Elements alone, without text or a line break between them, are items.
        if ( count($run) < 2 || 0 === array_sum(array_column($run, 'count'))
            || array() === array_filter($run, static fn (array $part): bool => ! $part['node'] instanceof DOMElement || 'br' === strtolower($part['node']->tagName)) ) {
            return null;
        }

        $preservesSpaces = $this->richTextMaterializer->preservesInlineSpaces($parent);
        $content = '';
        foreach ( $run as $index => $part ) {
            // White space alone between two inline elements still separates words.
            $space = '';
            for ( $node = $part['node']->previousSibling; 0 < $index && null !== $node && $node !== $run[$index - 1]['node']; $node = $node->previousSibling ) {
                $space = ( XML_TEXT_NODE === $node->nodeType ? $node->textContent : '' ) . $space;
            }
            $content .= ( $preservesSpaces || '' === $space ? $space : ' ' ) . $part['content'];
        }
        if ( ! $preservesSpaces ) {
            $content = trim((string) preg_replace('/ *<br> */', '<br>', $content));
        }

        $classes = array( SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS );
        $links = array_filter($run, static fn (array $part): bool => 1 === preg_match('/<a\b/i', $part['content']));
        if ( array() !== $links && array() === array_filter($links, static fn (array $part): bool => ! in_array(SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS, $part['classes'], true)) ) {
            $classes[] = SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS;
        }
        // Between blocks the run has lines of its own. Beside another inline
        // box it shares that box's line, so the paragraph stays inline.
        $previous = $this->lineSibling($run[0]['node'], 'previousSibling');
        $next = $this->lineSibling($run[count($run) - 1]['node'], 'nextSibling');
        if ( ! $this->isInlineBox($parent)
            && ( null === $previous || $this->standaloneBreaks->isBlock($previous) || 'br' === strtolower($previous->nodeName) )
            && ( null === $next || $this->standaloneBreaks->isBlock($next) || str_ends_with($content, '<br>') ) ) {
            $classes[] = SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS;
        }
        $itemRules = $this->conditionalItemRules($parent, in_array(SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS, $classes, true) ? 'block' : 'inline');
        if ( '' !== $itemRules ) {
            $carrier = $this->session->layoutGeometryState()->allocateCarrier("phrasing-run-items\n" . $itemRules);
            $this->session->layoutGeometryState()->registerRule($carrier, str_replace('{carrier}', $carrier, $itemRules));
            $classes[] = $carrier;
        }

        return $this->blocks->createBlock('core/paragraph', array( 'className' => implode(' ', $classes), 'content' => $content ));
    }

    /**
     * The widths at which the parent lays the parts of the run out as items.
     *
     * At rest the run is one line of text. In a flex or grid container each of
     * its elements, and the text between them, is an item of its own, so the
     * paragraph around them has no box there.
     */
    private function conditionalItemRules(DOMElement $parent, string $restingDisplay): string
    {
        $rules = '';
        foreach ( $this->styleResolver->conditionalStyle()->conditionalDisplayRules($parent) as $conditions => $display ) {
            $isItem = in_array(strtolower(trim(CssValueInspector::withoutImportant($display))), array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true);
            if ( $isItem || '' !== $rules ) {
                $rules .= $conditions . '{p.{carrier}{display:' . ( $isItem ? 'contents' : $restingDisplay ) . '}}' . str_repeat('}', substr_count($conditions, '{'));
            }
        }

        return $rules;
    }

    /** Whether the element is part of its parent's text line, without a box a line cannot break. */
    private function isInlineBox(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        $display = $this->styleResolver->resolvedDeclaration($element, 'display');
        return ( 'inline' === $display || ( '' === $display && ( in_array($tagName, array( 'a', 'br' ), true) || $this->sourceElementClassifier->isInlineContentElement($tagName) ) ) )
            && ! $this->isOutOfLine($element);
    }

    /** Whether the element floats or is positioned away from the lines around it. */
    private function isOutOfLine(DOMElement $element): bool
    {
        return ! in_array($this->styleResolver->resolvedDeclaration($element, 'float'), array( '', 'none' ), true)
            || in_array($this->styleResolver->resolvedDeclaration($element, 'position'), array( 'absolute', 'fixed' ), true);
    }

    /** The nearest sibling on the lines before or after a node. */
    private function lineSibling(DOMNode $node, string $direction): ?DOMNode
    {
        do {
            $node = $node->$direction;
        } while ( null !== $node && ( XML_COMMENT_NODE === $node->nodeType
            || ( XML_TEXT_NODE === $node->nodeType && '' === trim($node->textContent ?? '') )
            || ( $node instanceof DOMElement && $this->isOutOfLine($node) ) ) );

        return $node;
    }
}
