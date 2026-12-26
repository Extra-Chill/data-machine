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
        if ( '' === trim($bytes) ) {
            return null;
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $loaded = $document->loadXML($bytes, LIBXML_NONET | LIBXML_COMPACT);
            foreach ( libxml_get_errors() as $error ) {
                if ( LIBXML_ERR_ERROR <= $error->level ) {
                    return null;
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ( ! $loaded || ! $document->documentElement instanceof DOMElement || 'svg' !== strtolower($document->documentElement->localName) ) {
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
