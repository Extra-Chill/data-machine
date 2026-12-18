<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use DOMDocument;
use DOMElement;

/** @internal Shared policy for editable SVG icon slots and clipboard image icons. */
final class PassiveIcon
{
    private const TAGS = 'svg g path circle ellipse rect line polyline polygon text tspan title desc defs lineargradient radialgradient stop clippath mask pattern marker filter feblend fecolormatrix fecomposite fegaussianblur femerge femergenode feoffset feflood feturbulence';
    private const ATTRIBUTES = 'id class role tabindex focusable width height viewbox preserveaspectratio version x y x1 x2 y1 y2 cx cy r rx ry fx fy fr d points pathlength transform fill fill-rule fill-opacity stroke stroke-width stroke-linecap stroke-linejoin stroke-miterlimit stroke-dasharray stroke-dashoffset stroke-opacity opacity color display visibility overflow vector-effect shape-rendering text-rendering paint-order font-family font-size font-style font-weight letter-spacing text-anchor dominant-baseline alignment-baseline dx dy rotate textlength lengthadjust clip-rule clip-path mask filter marker-start marker-mid marker-end gradientunits gradienttransform spreadmethod offset stop-color stop-opacity clippathunits maskunits maskcontentunits patternunits patterncontentunits patterntransform markerunits markerwidth markerheight refx refy orient filterunits primitiveunits in in2 result mode type values operator k1 k2 k3 k4 stddeviation flood-color flood-opacity basefrequency numoctaves seed stitchtiles xml:lang xml:space';
    private const PAINT = 'fill stroke clip-path mask filter marker-start marker-mid marker-end';
    private const IMAGE_ATTRIBUTES = 'src alt width height id class title role loading decoding draggable';

    public static function editorPolicy(): string
    {
        return json_encode(array_map(static fn (string $list): array => explode(' ', $list), array(
            'tags' => self::TAGS,
            'attributes' => self::ATTRIBUTES,
            'paint' => self::PAINT,
            'imageAttributes' => self::IMAGE_ATTRIBUTES,
        )), JSON_THROW_ON_ERROR);
    }

    public static function sanitize(string $markup, bool $allowImage = false): string
    {
        $markup = trim($markup);
        if ( '' === $markup || str_contains($markup, '<?') || str_contains($markup, '<!') ) {
            return '';
        }
        $image = $allowImage && 1 === preg_match('/^<img\b/i', $markup);
        $xml = $image ? (preg_replace('~(?<!/)>$~D', '/>', $markup) ?? '') : $markup;
        $document = new DOMDocument();
        if ( ! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT) ) {
            return '';
        }
        $root = $document->documentElement;
        if ( ! $root instanceof DOMElement || ($image ? 'img' : 'svg') !== strtolower($root->tagName) ) {
            return '';
        }

        $tags = explode(' ', self::TAGS);
        $attrs = explode(' ', $image ? self::IMAGE_ATTRIBUTES : self::ATTRIBUTES);
        $paint = explode(' ', self::PAINT);
        $nodes = array( $root );
        while ( array() !== $nodes ) {
            $element = array_pop($nodes);
            if ( $image ? $element->hasChildNodes() : ! in_array(strtolower($element->tagName), $tags, true) ) {
                return '';
            }
            foreach ( $element->attributes as $attribute ) {
                $name = strtolower($attribute->nodeName);
                if ( ! in_array($name, $attrs, true) && ! preg_match('/^(?:aria|data)-[a-z0-9_-]+$/D', $name) ) {
                    return '';
                }
                if ( 'src' === $name && ('' === $attribute->value || $attribute->value !== UrlSafety::sanitize($attribute->value)) ) {
                    return '';
                }
                if ( in_array($name, $paint, true) && preg_match('~[\\\\]|/\*|url\s*\(~i', $attribute->value)
                    && ! preg_match('/^url\(#[a-z0-9_.:-]+\)$/iD', trim($attribute->value)) ) {
                    return '';
                }
            }
            foreach ( $element->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    $nodes[] = $child;
                }
            }
        }
        return $markup;
    }
}
