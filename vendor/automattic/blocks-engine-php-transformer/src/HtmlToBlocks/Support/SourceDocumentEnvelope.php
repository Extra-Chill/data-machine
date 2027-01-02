<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Reads the source document envelope: the <body> fragment to convert, its
 * classes and the root color theme, with explicit plaintext normalized first.
 */
final class SourceDocumentEnvelope
{
    private const HEADING_PARAGRAPH_MARKER = 'data-blocks-engine-heading-paragraph';

    public function __construct(
        private readonly StyleResolver $styleResolver
    ) {
    }

    public function normalizeExplicitPlaintextElements(string $html): string
    {
        $html = preg_replace_callback(
            '/<plaintext\b([^>]*)>(.*?)<\/plaintext\s*>/is',
            static fn (array $matches): string => '<pre' . $matches[1] . '>' . str_replace('<', '&lt;', $matches[2]) . '</pre>',
            $html
        ) ?? $html;

        // A real (unclosed) plaintext element consumes everything to EOF,
        // including entities and apparent closing body/html tags. Normalize it
        // before serializing and reparsing the document body: libxml's saved
        // </plaintext> would otherwise become extra visible text on that pass.
        return preg_replace_callback(
            '/<plaintext\b([^>]*)>(.*)\z/is',
            static fn (array $matches): string => '<pre' . $matches[1] . '>' . htmlspecialchars($matches[2], ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>',
            $html
        ) ?? $html;
    }

    /**
     * Browsers keep a `<p>` inside an open heading (`<h2><p>Title</p></h2>`,
     * as rich-text editors write headings), but libxml's HTML 4 parser closes
     * the heading at the `<p>` start tag and leaves an empty heading beside a
     * paragraph. Carry such paragraphs through the parser as marked `<div>`s;
     * restoreHeadingParagraphs() turns them back into `<p>` in the parsed tree.
     */
    public function protectHeadingParagraphs(string $html): string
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
    public static function restoreHeadingParagraphs(DOMDocument $document): void
    {
        $xpath = new DOMXPath($document);
        $marked = $xpath->query('//div[@' . self::HEADING_PARAGRAPH_MARKER . ']');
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

    /** Whether the source is a whole document rather than a fragment of one. */
    public static function isDocument(string $html): bool
    {
        return 1 === preg_match('/<(?:!doctype|html|head|body)\b/i', $html);
    }

    public function documentBodyHtml(string $html, bool $preserveEvidence = false): string
    {
        if ( ! self::isDocument($html) ) {
            return $html;
        }

        $document = HtmlSerialization::parseDocument($html);

        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return $html;
        }

        // Box-tree evidence binds to capture node identity, so a route read
        // against it keeps the identity attributes. Even without a usable
        // sidecar, a numbered control is evidence of capture provenance.
        // bindSourceDocument() consumes the numbering before conversion.
        return $this->styleResolver->innerHtml($body, $preserveEvidence || str_contains($html, BoxTree::NODE_ATTRIBUTE));
    }

    public function documentRootTheme(string $html): string
    {
        if ( ! preg_match('/<html\b[^>]*\bclass\s*=\s*(["\'])(.*?)\1/is', $html, $match) ) {
            return '';
        }
        $classes = SourceDom::tokens(html_entity_decode($match[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        if ( in_array('dark', $classes, true) ) {
            return 'dark';
        }
        return in_array('light', $classes, true) ? 'light' : '';
    }

    /** @return list<string> */
    public function documentBodyClassNames(string $html): array
    {
        if ( ! preg_match('/<body\b/i', $html) ) {
            return array();
        }

        $document = HtmlSerialization::parseDocument($html);
        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return array();
        }

        return array_values(array_filter(array_unique(SourceDom::tokens(SourceDom::attr($body, 'class')))));
    }
}
