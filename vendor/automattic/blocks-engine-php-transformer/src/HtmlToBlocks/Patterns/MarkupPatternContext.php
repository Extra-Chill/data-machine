<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Closure;
use DOMElement;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgSanitizer;

final class MarkupPatternContext
{
    public function __construct(
        private readonly HtmlTransformerSession $session,
        /** @var Closure(string, DOMElement): string|null */
        private readonly ?Closure $svgDefinitions = null
    ) {
    }

    public function safeFallbackHtml(DOMElement $element): string { return SourceDom::safeFallbackHtml($element, $this->session->authorSelectorProjectionState()->tagMarkers()); }

    /**
     * Retained markup for a child of emitted artwork. An `<svg>` carries the
     * definitions it references, such as a page-level sprite `<symbol>`.
     */
    public function safeArtworkHtml(DOMElement $element): string
    {
        if ( 'svg' === strtolower($element->tagName) ) {
            return $this->safeSvgArtwork($element);
        }
        if ( 0 === $element->getElementsByTagName('svg')->length ) {
            return $this->safeFallbackHtml($element);
        }

        // Protect SVG nested in artwork wrappers without running fresh SVG
        // serialization through the HTML fallback's string rewrites.
        $clone = $element->cloneNode(true);
        $originals = iterator_to_array($element->getElementsByTagName('svg'), false);
        $replacements = array();
        foreach ( iterator_to_array($clone->getElementsByTagName('svg'), false) as $index => $svg ) {
            if ( ! SourceDom::elementContains($clone, $svg) ) {
                continue;
            }
            $token = 'svg-artwork-' . bin2hex(random_bytes(16));
            $svg->parentNode?->replaceChild($clone->ownerDocument->createComment($token), $svg);
            $replacements['<!--' . $token . '-->'] = $this->safeSvgArtwork($originals[$index]);
        }
        return strtr($this->safeFallbackHtml($clone), $replacements);
    }

    private function safeSvgArtwork(DOMElement $element): string
    {
        $html = SvgSanitizer::fromElement($element);
        return null !== $this->svgDefinitions ? ($this->svgDefinitions)($html, $element) : $html;
    }

}
