<?php

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use DOMElement;

/**
 * Fallback HTML and label helpers that depend on the using class.
 *
 * Safe fallback HTML honors the overridable source-tag marker, and label
 * normalization uses the class's Runtime. Stateless DOM helpers are called
 * on {@see SourceDom} directly.
 */
trait DomHelpersTrait
{
    private function normalizedNavigationLabel(string $label): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode($this->runtime->stripAllTags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? $label);
    }

    private function safeFallbackHtml(DOMElement $element): string
    {
        $fallback = $this->sourceTagProjectedClone($element);
        if ( $fallback instanceof DOMElement ) {
            return SourceDom::safeFallbackHtmlString(trim($fallback->ownerDocument->saveHTML($fallback) ?: ''));
        }

        return SourceDom::safeFallbackHtmlString(SourceDom::outerHtml($element));
    }

    /** @param (\Closure(DOMElement, DOMElement): void)|null $projectClone */
    private function sourceTagProjectedClone(DOMElement $element, ?\Closure $projectClone = null): ?DOMElement
    {
        $clone = $element->cloneNode(true);
        if ( ! $clone instanceof DOMElement ) {
            return null;
        }
        if (null !== $projectClone) $projectClone($element, $clone);
        SourceDom::materializeMissingImageSources($clone);
        $this->materializeFallbackSourceTagMarker($clone);
        foreach ( $clone->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement ) {
                $this->materializeFallbackSourceTagMarker($descendant);
            }
        }
        return $clone;
    }

    private function materializeFallbackSourceTagMarker(DOMElement $element): void
    {
        $marker = $this->fallbackSourceTagMarker(strtolower($element->tagName));
        if ( '' !== $marker ) {
            $element->setAttribute('class', SourceDom::mergeClassNames(SourceDom::attr($element, 'class'), $marker));
        }
    }

    protected function fallbackSourceTagMarker(string $tagName): string
    {
        return '';
    }

    /**
     * Sanitize inline SVG markup for safe inline preservation.
     *
     */
    private function sanitizeInlineSvgMarkup(DOMElement $element): string
    {
        return SvgSanitizer::fromElement($this->sourceTagProjectedClone($element) ?? $element);
    }

}
