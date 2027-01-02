<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextStylingHookNormalizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use DOMNode;

final class StandaloneBreakLowering
{
    /** A spacer standing for the empty lines of a `<br>` run. */
    public const LINE_SPACER_CLASS = 'blocks-engine-line-spacer';

    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly StyleResolver $styleResolver,
        private readonly RichTextStylingHookNormalizer $richText
    ) {
    }

    public function blocksFromBreak(DOMElement $break): ?array
    {
        $parent = $break->parentNode;
        if ( ! $parent instanceof DOMElement ) return null;
        $display = strtolower($this->styleResolver->resolvedPresentationDeclarations($parent)['display'] ?? 'block');
        if ( in_array($display, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) return null;

        $first = $break;
        $count = 0;
        $bounds = array();
        foreach ( array( 'previousSibling', 'nextSibling' ) as $direction ) {
            $node = $break->$direction;
            while ( null !== $node ) {
                if ( XML_COMMENT_NODE === $node->nodeType || (XML_TEXT_NODE === $node->nodeType && '' === trim($node->textContent ?? '')) || $this->isEmptySpan($node) ) {
                    $node = $node->$direction;
                    continue;
                }
                if ( $this->isBreak($node) ) {
                    if ( 'previousSibling' === $direction ) $first = $node;
                    else ++$count;
                    $node = $node->$direction;
                    continue;
                }
                break;
            }
            $bounds[] = $node;
        }
        if ( null === $bounds[0] && null === $bounds[1] ) return null;
        $atomic = $bounds[0] instanceof DOMElement && $this->isAtomicInline($bounds[0]);
        if ( null !== $bounds[0] && ! $atomic && ! $this->isBlock($bounds[0]) ) return null;
        // After a block, each break of the run ends an empty line, also when
        // text or another inline node continues on the line after it.
        if ( null !== $bounds[1] && ( null === $bounds[0] || $atomic )
            && ! ( $bounds[1] instanceof DOMElement && $this->isAtomicInline($bounds[1]) ) && ! $this->isBlock($bounds[1]) ) return null;
        if ( $first !== $break ) return array();
        ++$count;
        // An atomic inline sibling already occupies the line the first break
        // terminates. Only subsequent breaks create empty line boxes.
        if ( $atomic ) --$count;
        if ( 0 === $count ) return array();

        if ( 1 === $count && $this->hasOwnFont($break, $parent) ) {
            // The line holds two fonts, the parent's and the span's. Their
            // baselines can make it taller than its line height, by an amount
            // only the fonts' metrics tell, so it stays a line of text.
            return array($this->lineParagraph($this->richText->inlineContent($break, true)));
        }

        $leading = $this->inheritedTypography($parent, 'line-height');
        $font = $this->inheritedTypography($parent, 'font-size');
        $root = $this->styleResolver->typography()->documentRootFontSize($parent) ?? 16.0;
        $fontPx = '' === $font ? 16.0 : CssLength::toPx($font, $root);
        $height = CssLength::toPx($leading, $root, $fontPx);
        if ( null !== $fontPx && is_numeric($leading) ) $height = (float) $leading * $fontPx;
        if ( null !== $fontPx && 1 === preg_match('/^([\d.]+)%$/', $leading, $match) ) $height = (float) $match[1] * $fontPx / 100;
        if ( null !== $height && $height >= 0 ) {
            return array($this->blocks->createBlock('core/spacer', array('height' => CssLength::format($height * $count), 'className' => self::LINE_SPACER_CLASS)));
        }
        $blocks = array();
        // These paragraphs stand for line boxes, not source paragraph boxes.
        for ( $i = 0; $i < $count; ++$i ) $blocks[] = $this->lineParagraph('<br>');
        return $blocks;
    }

    /**
     * A paragraph for one line box, with every font its content sets kept inline.
     *
     * @return array<string, mixed>
     */
    private function lineParagraph(string $content): array
    {
        return $this->blocks->createBlock('core/paragraph', array(
            'content' => $content,
            'style' => array('spacing' => array('margin' => array('top' => '0', 'bottom' => '0'))),
            'preserveInlineLayoutLeaf' => true,
        ));
    }

    /** Whether the spans around a `<br>` set another font than the line it is on. */
    private function hasOwnFont(DOMElement $break, DOMElement $line): bool
    {
        $inner = 'br' === strtolower($break->tagName) ? null : $break->getElementsByTagName('br')->item(0)?->parentNode;
        if ( ! $inner instanceof DOMElement ) return false;
        foreach ( array( 'font-size', 'font-family' ) as $property ) {
            if ( CssValueInspector::comparable($this->inheritedTypography($inner, $property)) !== CssValueInspector::comparable($this->inheritedTypography($line, $property)) ) return true;
        }
        return false;
    }

    /**
     * A `<br>`, or one that is all an anonymous inline span holds: the span
     * then ends the same line the bare break would.
     */
    public function isBreak(DOMNode $node): bool
    {
        while ( $node instanceof DOMElement && 'span' === strtolower($node->tagName) ) {
            foreach ( $node->attributes as $attribute ) {
                if ( 'style' !== $attribute->name ) return false;
            }
            $only = null;
            foreach ( $node->childNodes as $child ) {
                if ( XML_COMMENT_NODE === $child->nodeType || (XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '')) ) continue;
                if ( null !== $only ) return false;
                $only = $child;
            }
            $display = strtolower($this->styleResolver->resolvedPresentationDeclarations($node)['display'] ?? 'inline');
            if ( null === $only || 'inline' !== $display ) return false;
            $node = $only;
        }
        return $node instanceof DOMElement && 'br' === strtolower($node->tagName);
    }

    public function isBlock(DOMNode $node): bool
    {
        if ( ! $node instanceof DOMElement ) return false;
        $display = strtolower($this->styleResolver->resolvedPresentationDeclarations($node)['display'] ?? '');
        return '' === $display
            ? in_array(strtolower($node->tagName), array( 'address', 'article', 'aside', 'blockquote', 'center', 'div', 'dl', 'fieldset', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul' ), true)
            : in_array($display, array( 'block', 'flow-root', 'flex', 'grid', 'table', 'list-item' ), true);
    }

    private function isAtomicInline(DOMElement $element): bool
    {
        $display = strtolower($this->styleResolver->resolvedPresentationDeclarations($element)['display'] ?? '');
        return in_array($display, array( 'inline-block', 'inline-flex', 'inline-grid', 'inline-table' ), true);
    }

    /** An empty inline span, which puts nothing on a line. */
    private function isEmptySpan(DOMNode $node): bool
    {
        if ( ! $node instanceof DOMElement || 'span' !== strtolower($node->tagName) || ! SourceDom::isEmptyInlineBox($node) || $this->styleResolver->generatesPseudoElementBox($node) ) return false;
        $declarations = $this->styleResolver->resolvedPresentationDeclarations($node);
        if ( ! in_array(strtolower($declarations['display'] ?? 'inline'), array( '', 'inline' ), true) ) return false;
        foreach ( $declarations as $property => $value ) {
            if ( 1 === preg_match('/^(?:padding|margin|border)/', $property) && 1 !== preg_match('/^(?:none|0[a-z%]*(?: 0[a-z%]*)*)$/i', trim($value)) ) return false;
        }
        return true;
    }

    /**
     * The text run a flex or grid parent wraps in one anonymous item: a `<br>`
     * does not end the item, it breaks a line inside it. Null when the run
     * starting at `$first` holds no break or no text.
     *
     * @return array{texts: list<string>, last: DOMNode}|null
     */
    public function itemRun(DOMNode $first): ?array
    {
        $parent = $first->parentNode;
        if ( ! $parent instanceof DOMElement || ! $this->styleResolver->breakContinuesItem($parent) ) {
            return null;
        }
        $lines = array('');
        $last = $first;
        for ( $node = $first; null !== $node; $node = $node->nextSibling ) {
            if ( XML_TEXT_NODE === $node->nodeType ) {
                $lines[count($lines) - 1] .= $node->textContent ?? '';
            } elseif ( $node instanceof DOMElement && 'br' === strtolower($node->tagName) ) {
                $lines[] = '';
            } elseif ( XML_COMMENT_NODE !== $node->nodeType ) {
                break;
            }
            $last = $node;
        }
        $lines = array_map(trim(...), $lines);
        return 1 === count($lines) || '' === implode('', $lines) ? null : array( 'texts' => $lines, 'last' => $last );
    }

    /**
     * Inherited typography from the static cascade, or else from the cascade
     * active at the reference viewport (stylesheets linked or imported under
     * media conditions are absent from the static view).
     */
    private function inheritedTypography(DOMElement $element, string $property): string
    {
        $value = $this->styleResolver->typography()->authoredInheritedPropertyWinner($element, $property);
        if ( '' !== $value ) return $value;
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $declarations = $this->styleResolver->authorViewport->reference($node, array($property, 'font'));
            $value = CssValueInspector::withoutImportant($declarations[$property] ?? '');
            if ( '' === trim($value) && isset($declarations['font']) ) {
                $value = CssFontShorthand::expand($this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant($declarations['font']), $node))[$property] ?? '';
            }
            $value = trim($this->styleResolver->customProperties->resolve(trim($value), $node));
            $keyword = strtolower($value);
            if ( in_array($keyword, array('', 'inherit', 'unset'), true) ) continue;
            return in_array($keyword, array('initial', 'revert', 'revert-layer'), true) ? '' : $value;
        }
        return '';
    }

    /**
     * The index of the last block when it is a synthetic paragraph standing
     * for inline source content: it renders inline, so a `<br>` after the
     * source run it stands for has to end the line inside it.
     *
     * @param array<int, array<string, mixed>> $blocks
     */
    public static function inlineParagraphIndex(array $blocks): ?int
    {
        $index = array_key_last($blocks);
        $block = null === $index ? null : $blocks[$index];
        if ( ! is_array($block) || 'core/paragraph' !== ($block['blockName'] ?? null) || ! str_ends_with((string) ($block['innerHTML'] ?? ''), '</p>') || array() !== ($block['innerBlocks'] ?? array()) ) {
            return null;
        }
        $classes = preg_split('/\s+/', (string) ($block['attrs']['className'] ?? '')) ?: array();
        return in_array(SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS, $classes, true) && ! in_array(SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS, $classes, true)
            ? $index
            : null;
    }

    /**
     * @param array<string, mixed> $paragraph
     * @return array<string, mixed>
     */
    public static function endLine(array $paragraph): array
    {
        $html = substr((string) $paragraph['innerHTML'], 0, -4) . '<br></p>';
        $paragraph['innerHTML'] = $html;
        $paragraph['innerContent'] = array( $html );
        if ( isset($paragraph['attrs']['content']) ) {
            $paragraph['attrs']['content'] .= '<br>';
        }
        return $paragraph;
    }
}
