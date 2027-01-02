<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMProcessingInstruction;
use DOMXPath;

/**
 * Owns every parse of markup into a DOMDocument, and the UTF-8 HTML round trip.
 *
 * DOMDocument::loadHTML() reads UTF-8 only behind an `<?xml encoding="UTF-8">`
 * hint. The hint is parser input, never page content: libxml2 2.9 keeps it as
 * an `xml` processing instruction and libxml2 2.14+ as a bogus comment
 * (`<!--?xml encoding="UTF-8"-->`). Parsing removes those nodes at once, so
 * every caller gets a clean tree and saveHTML() never writes the hint back.
 *
 * Browsers keep a `<p>` inside an open heading (`<h2><p>Title</p></h2>`, as
 * rich-text editors write headings), but libxml's HTML 4 parser closes the
 * heading at the `<p>` start tag. Every parse here keeps the browser's tree,
 * so a stage that parses and reserializes a page cannot split its headings.
 */
final class HtmlSerialization
{
    private const HEADING_PARAGRAPH_MARKER = 'data-blocks-engine-heading-paragraph';

    /** Escape decoded text for use as HTML, including literal entity-shaped text. */
    public static function text(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A UTF-8 document parsed from HTML, with the implied html, body and doctype libxml adds. */
    public static function parseDocument(string $html): DOMDocument
    {
        return self::parse($html, 0);
    }

    /** A UTF-8 document whose top-level nodes are the markup's own: no implied html, body or doctype. */
    public static function parseFragment(string $html): DOMDocument
    {
        return self::parse($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    }

    /**
     * loadHTML() never fails behind the hint, so the document is always
     * returned; parse warnings are discarded and the caller's libxml error
     * mode is left as it was.
     */
    private static function parse(string $html, int $options): DOMDocument
    {
        $html = self::declareUtf8($html);
        $protected = self::protectHeadingParagraphs($html);
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $protected, $options | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        self::removeEncodingHints($document);
        if ( $protected !== $html ) {
            self::restoreHeadingParagraphs($document);
        }

        return $document;
    }

    /**
     * Markup reaches the parser as UTF-8, but older libxml2 (seen with 2.9.13)
     * obeys a legacy `<meta charset>` behind the hint and decodes the text a second
     * time (`caf\u{e9}` becomes `caf\u{c3}\u{a9}`), so the label states what the text is.
     */
    private static function declareUtf8(string $html): string
    {
        if ( false === stripos($html, 'charset') ) {
            return $html;
        }

        return preg_replace('/(<meta\b[^>]*?\bcharset\s*=\s*["\']?\s*)(?!utf-?8\b)[a-z0-9._:-]+/i', '${1}utf-8', $html) ?? $html;
    }

    /**
     * A document parsed from XML such as an SVG, or null when it is empty or
     * malformed. `$strict` also refuses markup libxml can recover from, such
     * as an undeclared namespace prefix.
     */
    public static function parseXml(string $xml, bool $strict = false): ?DOMDocument
    {
        if ( '' === trim($xml) ) {
            return null;
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        $errors = array_filter(libxml_get_errors(), static fn(\LibXMLError $error): bool => LIBXML_ERR_ERROR <= $error->level);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded && ( ! $strict || array() === $errors ) ? $document : null;
    }

    /**
     * Carry each paragraph inside an open heading through libxml as a marked
     * `<div>`, which libxml keeps inside the heading.
     */
    private static function protectHeadingParagraphs(string $html): string
    {
        if ( ! preg_match('/<h[1-6][\s>]/i', $html) || ! preg_match('/<p[\s>]/i', $html) ) {
            return $html;
        }
        $heading = null;
        $paragraphOpen = false;

        return preg_replace_callback(
            '/<!--.*?-->|<(script|style|textarea|title|xmp)\b[^>]*>.*?<\/\1\s*>|<(\/?)(h[1-6]|p)\b([^>]*)>/is',
            static function (array $match) use (&$heading, &$paragraphOpen): string {
                if ( ! isset($match[3]) || '' === $match[3] ) {
                    return $match[0];
                }
                $closing = '/' === $match[2];
                $tag = strtolower($match[3]);
                if ( 'p' !== $tag ) {
                    // Any heading tag ends the paragraph in the open heading;
                    // a new heading also ends that heading, as in HTML.
                    $prefix = $paragraphOpen ? '</div>' . ( $closing ? '' : '</' . $heading . '>' ) : '';
                    $heading = $closing ? null : $tag;
                    $paragraphOpen = false;
                    return $prefix . $match[0];
                }
                if ( null === $heading ) {
                    return $match[0];
                }
                if ( $closing ) {
                    $wasOpen = $paragraphOpen;
                    $paragraphOpen = false;
                    return $wasOpen ? '</div>' : $match[0];
                }
                // A new paragraph start closes the open one, as in HTML.
                $prefix = $paragraphOpen ? '</div>' : '';
                $paragraphOpen = true;
                return $prefix . '<div ' . self::HEADING_PARAGRAPH_MARKER . $match[4] . '>';
            },
            $html
        ) ?? $html;
    }

    /** Turn the marked `<div>`s from protectHeadingParagraphs() back into `<p>` elements. */
    private static function restoreHeadingParagraphs(DOMDocument $document): void
    {
        $marked = (new DOMXPath($document))->query('//div[@' . self::HEADING_PARAGRAPH_MARKER . ']');
        foreach ( false === $marked ? array() : iterator_to_array($marked) as $div ) {
            if ( ! $div instanceof DOMElement || null === $div->parentNode ) {
                continue;
            }
            $paragraph = $document->createElement('p');
            foreach ( iterator_to_array($div->attributes) as $attribute ) {
                if ( self::HEADING_PARAGRAPH_MARKER !== $attribute->name ) {
                    $paragraph->setAttribute($attribute->name, $attribute->value);
                }
            }
            while ( null !== $div->firstChild ) {
                $paragraph->appendChild($div->firstChild);
            }
            $div->parentNode->replaceChild($paragraph, $div);
        }
    }

    /**
     * Attributes as escaped ` name="value"` pairs. Empty values are omitted
     * unless their name is in `$includeEmpty`.
     *
     * @param array<string, string> $attributes
     * @param array<int, string> $includeEmpty
     */
    public static function attributes(array $attributes, array $includeEmpty = array()): string
    {
        $html = '';
        foreach ( $attributes as $name => $value ) {
            if ( '' === $value && ! in_array($name, $includeEmpty, true) ) {
                continue;
            }
            $html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        return $html;
    }

    /**
     * One attribute's entity-decoded value read from a raw start tag or its
     * attribute text, quoted or not; '' when the tag does not carry it.
     */
    public static function tagAttribute(string $tag, string $name): string
    {
        if ( preg_match('/(?:^|\s)' . preg_quote($name, '/') . '\s*=\s*(["\'])(.*?)\1/is', $tag, $match) ) {
            return html_entity_decode((string) $match[2], ENT_QUOTES | ENT_HTML5);
        }

        if ( preg_match('/(?:^|\s)' . preg_quote($name, '/') . '\s*=\s*([^\s"\'>]+)/is', $tag, $match) ) {
            return html_entity_decode((string) $match[1], ENT_QUOTES | ENT_HTML5);
        }

        return '';
    }

    public static function documentHtml(DOMDocument $document): ?string
    {
        $html = $document->saveHTML();

        return is_string($html) ? $html : null;
    }

    private static function removeEncodingHints(DOMDocument $document): void
    {
        foreach ( iterator_to_array($document->childNodes) as $node ) {
            if ( self::isEncodingHint($node) ) {
                $document->removeChild($node);
            }
        }
    }

    private static function isEncodingHint(\DOMNode $node): bool
    {
        if ( $node instanceof DOMProcessingInstruction ) {
            return 'xml' === strtolower($node->target);
        }

        return $node instanceof DOMComment && 1 === preg_match('/^[?\/]xml\s+encoding=/i', $node->data);
    }
}
