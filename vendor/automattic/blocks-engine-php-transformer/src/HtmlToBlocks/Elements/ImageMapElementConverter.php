<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * A `<map>` of areas renders nothing of its own. When an image's `usemap`
 * names it, the image carries the map (see ImageLowering), so the element
 * converts to nothing rather than being reported as unsupported. A map with
 * other content, or one no image uses, keeps its existing dispatch.
 */
final class ImageMapElementConverter implements ElementConverter
{
    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        if ( 'map' !== $tagName || null === $element->ownerDocument ) {
            return ConversionOutcome::unhandled();
        }
        foreach ( $element->childNodes as $child ) {
            if ( ($child instanceof DOMElement && 'area' !== strtolower($child->tagName)) || ($child instanceof \DOMText && '' !== trim($child->data)) ) {
                return ConversionOutcome::unhandled();
            }
        }
        foreach ( $element->ownerDocument->getElementsByTagName('img') as $image ) {
            if ( $element === SourceDom::imageMap($image) ) {
                return ConversionOutcome::handled(null);
            }
        }

        return ConversionOutcome::unhandled();
    }
}
