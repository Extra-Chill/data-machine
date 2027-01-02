<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Support\CarriedAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\SvgDocument;
use DOMDocument;
use DOMElement;

/** Rebuild SVG from passive nodes; never copy markup across parser boundaries. */
final class SvgSanitizer
{
    private const SVG = 'http://www.w3.org/2000/svg';
    private const XLINK = 'http://www.w3.org/1999/xlink';
    private const XML = 'http://www.w3.org/XML/1998/namespace';

    private const ELEMENTS = 'svg a g defs symbol use image path circle ellipse rect line polyline polygon text tspan textPath title desc linearGradient radialGradient stop clipPath mask pattern marker filter feBlend feColorMatrix feComponentTransfer feComposite feConvolveMatrix feDiffuseLighting feDisplacementMap feDistantLight feDropShadow feFlood feFuncA feFuncB feFuncG feFuncR feGaussianBlur feImage feMerge feMergeNode feMorphology feOffset fePointLight feSpecularLighting feSpotLight feTile feTurbulence animateTransform';
    private const ATTRIBUTES = 'id class style role focusable tabindex title alt lang dir hidden width height x y x1 x2 y1 y2 cx cy r rx ry d points pathLength viewBox preserveAspectRatio version baseProfile zoomAndPan transform transform-origin color color-interpolation color-interpolation-filters color-rendering fill fill-rule fillrule cliprule fill-opacity opacity stroke stroke-width stroke-opacity stroke-linecap stroke-linejoin stroke-miterlimit stroke-dasharray stroke-dashoffset paint-order vector-effect clip-path clip-rule clipPathUnits mask mask-type maskUnits maskContentUnits patternUnits patternContentUnits patternTransform marker-start marker-mid marker-end markerUnits markerWidth markerHeight refX refY orient gradientUnits gradientTransform spreadMethod fx fy fr offset stop-color stop-opacity filter filterUnits primitiveUnits in in2 result mode type values operator k1 k2 k3 k4 stdDeviation dx dy flood-color flood-opacity numOctaves baseFrequency seed stitchTiles amplitude exponent slope intercept tableValues kernelMatrix kernelUnitLength targetX targetY order edgeMode divisor bias preserveAlpha surfaceScale diffuseConstant specularConstant specularExponent lighting-color azimuth elevation pointsAtX pointsAtY pointsAtZ limitingConeAngle xChannelSelector yChannelSelector scale radius enable-background text-anchor text-rendering lengthAdjust textLength startOffset rotate font-family font-weight font-size font-style letter-spacing dominant-baseline alignment-baseline baseline-shift whitespace white-space image-rendering shape-rendering overflow display visibility pointer-events href target rel download hreflang weight attributeName attributeType from to by dur repeatCount repeatDur calcMode keyTimes keySplines additive accumulate';

    public static function parse(string $bytes): ?DOMDocument
    {
        return SvgDocument::parse($bytes);
    }

    /** Validate a parsed SVG (e.g. to retain digest-addressed source bytes). */
    public static function accepts(DOMDocument $document, bool $standalone = true, bool $localReferencesOnly = false): bool
    {
        if ( null !== $document->doctype || ! $document->documentElement instanceof DOMElement ) {
            return false;
        }
        $changed = false;
        foreach ( $document->childNodes as $node ) {
            if ( XML_PI_NODE === $node->nodeType || ( ! $standalone && XML_COMMENT_NODE === $node->nodeType ) ) {
                return false;
            }
        }
        $root = $document->documentElement;
        if ( $standalone && (self::SVG !== $root->namespaceURI || 'svg' !== $root->tagName) ) {
            return false;
        }
        self::serialize($root, $changed, $standalone, false, true, $localReferencesOnly);
        return ! $changed;
    }

    public static function markup(string $markup, bool $standalone = false): string
    {
        $document = self::parse($markup);
        if ( null === $document ) {
            return '';
        }
        $changed = false;
        return self::withXlinkNamespace(self::serialize($document->documentElement, $changed, $standalone));
    }

    /** HTML source DOMs may not resolve SVG and xlink namespaces. */
    public static function fromElement(DOMElement $element): string
    {
        $changed = false;
        return self::withXlinkNamespace(self::serialize($element, $changed, false, true));
    }

    private static function withXlinkNamespace(string $markup): string
    {
        // The serializer emits only canonical xlink attributes. Declare the
        // prefix once on the output root, regardless of its source scope.
        return preg_match('/<[a-zA-Z][^>]* xlink:href="/', $markup)
            ? (preg_replace('/^<[a-z][a-zA-Z]*/', '$0 xmlns:xlink="' . self::XLINK . '"', $markup, 1) ?? $markup)
            : $markup;
    }

    private static function serialize(DOMElement $node, bool &$changed, bool $standalone, bool $htmlDom = false, bool $inspect = false, bool $localReferencesOnly = false): string
    {
        static $tags = null, $attributes = null;
        $tags ??= array_combine(explode(' ', strtolower(self::ELEMENTS)), explode(' ', self::ELEMENTS));
        $attributes ??= array_combine(explode(' ', strtolower(self::ATTRIBUTES)), explode(' ', self::ATTRIBUTES));
        $qualified = strtolower($node->tagName);
        $tag = $tags[strtolower($node->localName)] ?? '';
        $namespace = $node->namespaceURI;
        $foreign = ($inspect && $standalone && self::SVG !== $namespace) || ! in_array($namespace, array( null, '', self::SVG ), true) || ($node->hasAttribute('xmlns') && self::SVG !== $node->getAttribute('xmlns')) || ($htmlDom && null === $namespace && str_contains($qualified, ':'));
        $style = $standalone && 'style' === $qualified && ! $foreign && ! str_contains($node->textContent, '\\') && self::safeStylesheet($node->textContent);
        if ( $inspect && $standalone && ($foreign || 'metadata' === $qualified) ) {
            $changed = $changed || in_array($namespace, array( null, '', 'http://www.w3.org/1999/xhtml' ), true) || ! self::inertMetadata($node);
            return '';
        }
        if ( $foreign || ('' === $tag && ! $style) || ($inspect && ! $standalone && str_contains($qualified, ':')) ) {
            $changed = true;
            return '';
        }
        $tag = $style ? 'style' : $tag;
        $attrs = array();
        foreach ( $node->attributes as $attribute ) {
            $name = strtolower($attribute->nodeName);
            $value = $attribute->value;
            $ns = $attribute->namespaceURI;
            if ( 'xmlns' === $name || str_starts_with($name, 'xmlns:') ) {
                continue;
            }
            $output = $attributes[$name] ?? '';
            if ( self::XLINK === $ns || ($htmlDom && 'xlink:href' === $name && ! SvgMaterializer::isForeignSvgAttribute($node, $name, $value)) ) {
                $output = 'href' === $attribute->localName || 'xlink:href' === $name ? 'xlink:href' : '';
            } elseif ( self::XML === $ns || ($htmlDom && str_starts_with($name, 'xml:')) ) {
                $output = in_array($name, array( 'xml:space', 'xml:lang' ), true) ? $name : '';
            } elseif ( null !== $ns || str_contains($name, ':') ) {
                $output = '';
            } elseif ( preg_match('/^(?:aria-|data-(?!wp-))[a-z0-9_.-]+$/D', $name) && ! in_array($name, array( 'data-dom-store', 'data-be-node-id', 'data-be-current-src' ), true) ) {
                $output = $name;
            }
            if ( $inspect && ! $standalone && str_contains($name, ':') && $output !== $name ) {
                $changed = true;
                continue;
            }
            if ( 'animateTransform' === $tag && in_array($output, array( 'href', 'xlink:href' ), true) ) {
                $changed = true;
                return '';
            }
            if ( 'animateTransform' === $tag && ! in_array($output, array( 'attributeName', 'attributeType', 'type', 'from', 'to', 'by', 'values', 'dur', 'repeatCount', 'repeatDur', 'calcMode', 'keyTimes', 'keySplines', 'additive', 'accumulate', 'fill' ), true) ) {
                $output = '';
            }
            if ( $inspect && $standalone && null !== $ns && ! in_array($ns, array( self::SVG, self::XLINK, self::XML, 'http://www.w3.org/1999/xhtml' ), true) && self::inertMetadataAttribute($attribute->localName) ) {
                continue;
            }
            if ( '' === $output || isset($attrs[$output]) || (in_array($output, array('href', 'xlink:href'), true) && ! self::safeHref($value, $tag, $standalone || $localReferencesOnly)) || (in_array($output, array('style', 'fill', 'stroke', 'filter', 'clip-path', 'mask', 'marker-start', 'marker-mid', 'marker-end'), true) && ! self::safeCss($value)) ) {
                $changed = true;
                continue;
            }
            $attrs[$output] = $value;
        }
        if ( 'animateTransform' === $tag && ('transform' !== strtolower(trim($attrs['attributeName'] ?? '')) || 'CSS' === strtoupper(trim($attrs['attributeType'] ?? ''))) ) {
            $changed = true;
            return '';
        }
        $markup = $inspect ? '' : '<' . $tag;
        // DOMDocument does not expose XML namespace declarations in attributes.
        if ( ! $inspect && 'svg' === $tag && (self::SVG === $node->lookupNamespaceURI(null) || $standalone || $node->hasAttribute('xmlns')) ) {
            $markup .= ' xmlns="' . self::SVG . '"';
        }
        if ( ! $inspect ) {
            foreach ( $attrs as $name => $value ) {
                $markup .= ' ' . $name . '="' . self::escape($value) . '"';
            }
        }
        $body = '';
        foreach ( $node->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! in_array($tag, array( 'title', 'desc', 'style' ), true) ) {
                $body .= self::serialize($child, $changed, $standalone, $htmlDom, $inspect, $localReferencesOnly);
            } elseif ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
                // safeCss() already validated an accepted style's text, CDATA included.
                $changed = $changed || (XML_CDATA_SECTION_NODE === $child->nodeType && ! $style);
                if ( ! $inspect ) {
                    $body .= self::escape($child->nodeValue ?? '', false);
                }
            } elseif ( XML_COMMENT_NODE === $child->nodeType ) {
                $comment = $child->nodeValue ?? '';
                // Preserve plain artwork annotations. Integration points and
                // tag-like or block-delimiter content are not safe to copy.
                if ( $localReferencesOnly || in_array($tag, array( 'title', 'desc', 'style' ), true) || preg_match('/[<]|--|^\s*\/?wp:/i', $comment) ) {
                    $changed = true;
                } elseif ( ! $inspect ) {
                    $body .= '<!--' . $comment . '-->';
                }
            } else {
                $changed = true;
            }
        }
        return $inspect ? '' : $markup . '>' . $body . '</' . $tag . '>';
    }

    private static function escape(string $value, bool $attribute = true): string
    {
        return htmlspecialchars($value, ($attribute ? ENT_QUOTES : ENT_NOQUOTES) | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function safeHref(string $value, string $tag, bool $localReferencesOnly): bool
    {
        $value = trim($value);
        // One policy with carried SVG assets (CarriedAsset::passiveSvgHref()).
        if ( CarriedAsset::embeddedSvgRaster($value, $tag) ) {
            return SourceDom::safeFallbackUrl($value, 'src');
        }
        // General inline conversion can resolve references against the page.
        // Standalone assets and strict inline payloads only allow local references or embedded raster data.
        return SourceDom::safeFallbackUrl($value, 'href') && ('' === $value || CarriedAsset::passiveSvgHref($value, $tag) || (! $localReferencesOnly && in_array($tag, array( 'a', 'use', 'image', 'feImage' ), true)));
    }

    private static function inertMetadataAttribute(string $name): bool
    {
        $name = strtolower($name);
        return ! str_starts_with($name, 'on') && ! in_array($name, array( 'href', 'src', 'style' ), true);
    }

    private static function inertMetadata(DOMElement $node): bool
    {
        foreach ( $node->attributes as $attribute ) {
            if ( ! self::inertMetadataAttribute($attribute->localName) ) {
                return false;
            }
        }
        foreach ( $node->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( in_array($child->namespaceURI, array( null, '', self::SVG, 'http://www.w3.org/1999/xhtml' ), true) || ! self::inertMetadata($child) ) {
                    return false;
                }
            } elseif ( ! in_array($child->nodeType, array( XML_TEXT_NODE, XML_COMMENT_NODE ), true) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * A stylesheet may also hold comments, keyframes and conditional groups.
     * The text is checked with and without its comments, so neither a comment
     * nor a string that looks like one can hide a reference.
     */
    private static function safeStylesheet(string $css): bool
    {
        $plain = static fn (string $text): string => preg_replace('/@(?:(?:-(?:webkit|moz|o)-)?keyframes|media|supports)(?![-\w])/i', '', $text) ?? '@';
        $withoutComments = preg_replace('~/\*.*?\*/~s', '', $css) ?? '@';

        return self::safeCss($plain($withoutComments)) && self::safeCss($plain(str_replace(array( '/*', '*/' ), ' ', $css)));
    }

    private static function safeCss(string $value): bool
    {
        // CSS escapes can disguise function and at-rule names. Only allow local
        // paint references; reject alternative image-loading functions as well.
        if ( preg_match('/[<>@\x00-\x08\x0b\x0c\x0e-\x1f]|\/\*|(?:image(?:-set)?|src|expression)\s*\(|\b(?:behavior|-moz-binding)\s*:/i', $value) ) {
            return false;
        }
        if ( preg_match('/\\\\(?:[0-9a-f]{1,6}(?![0-9a-z])|[a-z_-])/i', $value) ) {
            return false;
        }
        return ! preg_match('/\burl\s*\((?!\s*(?:"#[-\w:.]+"|\'#[-\w:.]+\'|#[-\w:.]+)\s*\))/i', $value);
    }
}
