<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EmptyElementFootprint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMElement;

/** Lowers a figure no media, gallery, code or quote converter claimed. */
final class GenericFigureLowering
{
    public function __construct(
        private readonly PatternTreeConverter $tree,
        private readonly SourceBlockCreator $blocks,
        private readonly StyleResolver $styleResolver,
        private readonly Runtime $runtime,
        private readonly EmptyVisualRetentionPolicy $emptyVisualRetention,
        private readonly EmptyVisualSpacerLowering $emptyVisualSpacers,
        private readonly EmptyElementFootprint $emptyElementFootprint,
        private readonly HtmlTransformerSession $session
    ) {
    }

    /**
     * Convert a figure that wraps non-media content (table, code, multiple
     * elements, or text) into the closest faithful native block(s).
     *
     * Children keep their source order. Each figcaption is consumed as a caption
     * paragraph so it is never emitted as a separate orphan fallback. A figure
     * with a single child, no caption, no presentation and no margins unwraps to
     * that child; otherwise the children plus captions are preserved inside a
     * core/group that carries the figure's presentation and margins.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    public function block(DOMElement $figure, array &$fallbacks): ?array
    {
        $children = array();

        foreach ( $figure->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                $text = trim($child->textContent ?? '');
                if ( '' !== $text ) {
                    array_push($children, ...$this->tree->text($text));
                }
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( 'figcaption' !== strtolower($child->tagName) ) {
                $block = $this->tree->element($child, $fallbacks, true);
                if ( null !== $block ) {
                    $children[] = $block;
                }
                continue;
            }
            if ( self::captionStacksLines($child) ) {
                $children[] = $this->blocks->createBlock('core/group', $this->styleResolver->presentationAttributes($child), $this->tree->children($child, $fallbacks, true), $child);
                continue;
            }
            $captionHtml = $this->styleResolver->innerHtml($child);
            $disposition = WrapperDecision::figureCaption(
                $this->runtime->hasVisibleText($captionHtml),
                fn (): WrapperDisposition => $this->emptyVisualRetention->emptyVisualDisposition($child)
            );
            if ( 'caption_text' === $disposition->reason ) {
                // <figcaption> has no user-agent block margins; the emitted <p>
                // would gain the paragraph's 1em on any side the author left unset.
                $attrs = $this->styleResolver->presentationAttributes($child);
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), HtmlCompilation::LOWERED_PARAGRAPH_CLASS);
                $children[] = $this->blocks->createBlock('core/paragraph', array_merge($attrs, array( 'content' => $captionHtml )), array(), $child);
            } elseif ( $disposition->isPreserve() ) {
                // An empty caption can still hold space (padding, border,
                // height) that the content after its figure depends on.
                $children[] = $this->emptyVisualSpacers->emptyVisualSpacerBlock($child);
            }
        }

        if ( array() === $children ) {
            if ( $this->emptyElementFootprint->shouldPreserveEmptyVisualFigure($figure, SourceDom::renderedTextContent($figure), $this->session->sourceStyleResolutionState()->pseudoElementRules()) ) {
                return $this->blocks->createBlock('core/group', UserAgentMarginBox::withClass($this->styleResolver->presentationAttributes($figure), $figure), array(), $figure);
            }

            return null;
        }

        if ( 1 === count($children) && array() === $this->styleResolver->presentationAttributes($figure) && ! $this->keepsMargins($figure) ) {
            return FoldedWrapperLanguage::carry($figure, $children[0]);
        }

        return $this->blocks->createBlock('core/group', UserAgentMarginBox::withClass($this->styleResolver->presentationAttributes($figure), $figure), $children, $figure);
    }

    /**
     * Whether a caption sets several lines with block tags (a heading over a
     * paragraph). A block's caption is one run of inline text, so its lines
     * would join into one.
     */
    public static function captionStacksLines(DOMElement $caption): bool
    {
        $filled = array_values(array_filter(
            iterator_to_array($caption->childNodes, false),
            static fn (\DOMNode $node): bool => ( $node instanceof DOMElement || $node instanceof \DOMText ) && '' !== trim($node->textContent)
        ));
        foreach ( $filled as $node ) {
            $tag = $node instanceof DOMElement ? strtolower($node->tagName) : '';
            if ( in_array($tag, array( 'dl', 'ol', 'table', 'ul' ), true) ) {
                return true;
            }
            if ( 1 === preg_match('/^(?:address|article|blockquote|div|footer|h[1-6]|header|p|pre|section)$/', $tag) ) {
                return count($filled) > 1 || self::captionStacksLines($node);
            }
        }

        return false;
    }

    /**
     * Whether any side of the figure keeps a margin, its own or the browser's.
     * A figure a block saved is written again by the child it folds into.
     */
    private function keepsMargins(DOMElement $figure): bool
    {
        if ( 1 === preg_match('/(?:^|\s)wp-block-/', SourceDom::attr($figure, 'class')) ) {
            return false;
        }
        $declarations = $this->styleResolver->resolvedPresentationDeclarations($figure);
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
            $margin = (string) ($declarations['margin-' . $side] ?? $declarations['margin'] ?? '');
            if ( ! in_array(CssValueInspector::comparable($margin), array( '0', '0px' ), true) ) {
                return true;
            }
        }

        return false;
    }
}
