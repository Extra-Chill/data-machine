<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use DOMDocument;
use DOMElement;

/** Parse SVG without loading external DTDs or preserving document type nodes. */
final class SvgDocument
{
    public static function parse(string $bytes): ?DOMDocument
    {
        $document = HtmlSerialization::parseXml($bytes, true);
        if ( ! $document?->documentElement instanceof DOMElement || 'svg' !== strtolower($document->documentElement->localName) ) {
            return null;
        }
        $doctype = $document->doctype;
        if ( null !== $doctype ) {
            if ( 'svg' !== $doctype->name || '' !== (string) $doctype->internalSubset
                || 0 !== $doctype->entities->length || 0 !== $doctype->notations->length
            ) {
                return null;
            }
            $document->removeChild($doctype);
        }
        return $document;
    }

}
