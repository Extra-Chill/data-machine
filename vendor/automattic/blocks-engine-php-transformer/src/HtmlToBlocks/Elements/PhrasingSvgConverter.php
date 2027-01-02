<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgMaterializer;
use DOMElement;

/** Hosts a phrasing-boundary SVG in a synthetic paragraph before generic preservation. */
final class PhrasingSvgConverter implements ElementConverter
{
    public function __construct(
        private readonly SvgMaterializer $svgMaterializer,
        private readonly SourceBlockCreator $createBlock,
        /** Inert hidden storage belongs to the SVG converter, which drops it. */
        private readonly InertElements $inertElements,
        private readonly StyleResolver $styleResolver
    ) {
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        if ( 'svg' !== $tagName
            || $this->inertElements->isInertHiddenSvgStorage($element)
            || ! $this->svgMaterializer->svgNeedsPhrasingHost($element) ) {
            return ConversionOutcome::unhandled();
        }

        $imageMarkup = $this->svgMaterializer->inlineSvgRichTextImageMarkup($element);
        if ( null === $imageMarkup || '' === $imageMarkup ) {
            return ConversionOutcome::unhandled();
        }

        return ConversionOutcome::handled($this->createBlock->createBlock('core/paragraph', array(
            'content' => $imageMarkup,
            'className' => SourceBlockAttributeProjector::SYNTHETIC_SVG_PARAGRAPH_CLASS
                . ($this->styleResolver->conditionalStyle()->isPlacedLayoutItem($element) ? ' ' . SourceBlockAttributeProjector::SYNTHETIC_OUT_OF_FLOW_ITEM_CLASS : ''),
        ), array(), $element));
    }
}
