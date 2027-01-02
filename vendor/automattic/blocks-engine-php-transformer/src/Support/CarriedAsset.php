<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use DOMElement;

/**
 * Write policy for artifact files carried into a theme or companion plugin.
 *
 * Any file type is carried except what a web server or WordPress could execute
 * or reinterpret: server-executable extensions (anywhere in a multi-extension
 * name), dot-files such as .htaccess, reserved device and server config names,
 * and path tricks. Mime/extension coherence is only enforced where a mismatch
 * would change how the file is rendered inline: SVG (whose content must also be
 * passive, see passiveSvg()) and raster images.
 */
final class CarriedAsset
{
    private const EXECUTABLE = '/\.(?:php[a-z\d]*|phtml|pht|phps|phar|cgi|fcgi|pl|asp|aspx|asa|ashx|asmx|jsp|jspx|shtml|shtm|stm)(?:\.|$)/i';

    private const RESERVED = '/^(?:(?:con|prn|aux|nul|com[1-9¹²³]|lpt[1-9¹²³])(?:\.|$)|web\.config$)/iu';

    /** Raster images: inline rendering trusts the declared type, so it must match the name. */
    private const IMAGES = array(
        'png' => array('image/png', 'image/apng'), 'apng' => array('image/apng', 'image/png'),
        'jpg' => array('image/jpeg', 'image/pjpeg'), 'jpeg' => array('image/jpeg', 'image/pjpeg'),
        'jpe' => array('image/jpeg', 'image/pjpeg'), 'jfif' => array('image/jpeg', 'image/pjpeg'),
        'gif' => array('image/gif'), 'webp' => array('image/webp'), 'avif' => array('image/avif'),
        'bmp' => array('image/bmp', 'image/x-ms-bmp'), 'ico' => array('image/x-icon', 'image/vnd.microsoft.icon'),
        'cur' => array('image/x-icon', 'image/vnd.microsoft.icon'),
        'tif' => array('image/tiff'), 'tiff' => array('image/tiff'),
        'heic' => array('image/heic'), 'heif' => array('image/heif'),
    );

    public static function allows(string $path, mixed $mime, bool $allowVariantDirectory = false): bool
    {
        $segments = explode('/', str_replace('\\', '/', $path));
        foreach ($segments as $index => $segment) {
            // Captured responsive documents store their assets under .variants/.
            $variantDirectory = $allowVariantDirectory && '.variants' === $segment && $index < count($segments) - 1;
            if ('' === $segment || (str_starts_with($segment, '.') && !$variantDirectory) || preg_match('/[\x00-\x1f:<>"|?*]|[. ]$/', $segment)) {
                return false;
            }
            if (preg_match(self::RESERVED, $segment)) {
                return false;
            }
        }
        $name = (string) end($segments);
        if (preg_match(self::EXECUTABLE, $name)) {
            return false;
        }
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = self::mime($mime);
        if (self::isSvg($path, $mime)) {
            return 'svg' === $extension && 'image/svg+xml' === $type;
        }
        if (isset(self::IMAGES[$extension]) && null !== $type && !in_array($type, array('application/octet-stream', 'binary/octet-stream'), true)) {
            return in_array($type, self::IMAGES[$extension], true);
        }
        if (null !== $type && str_starts_with($type, 'image/')) {
            return in_array($type, self::IMAGES[$extension] ?? array(), true);
        }
        return true;
    }

    /** Whether the name or declared type makes this an SVG, whose content must be passive. */
    public static function isSvg(string $path, mixed $mime): bool
    {
        return 'image/svg+xml' === self::mime($mime) || (bool) preg_match('/\.svgz?$/i', $path);
    }

    private static function mime(mixed $mime): ?string
    {
        if (!is_string($mime)) {
            return null;
        }
        $type = strtolower(trim(explode(';', $mime, 2)[0]));
        return '' === $type ? null : $type;
    }

    /**
     * The href a standalone SVG may keep: a local fragment reference, or an
     * embedded raster image. Nothing that loads a document, script or another
     * SVG (`data:image/svg+xml`, `javascript:`, external or relative URLs).
     */
    public static function passiveSvgHref(string $value, string $tag): bool
    {
        return str_starts_with(trim($value), '#') || self::embeddedSvgRaster($value, $tag);
    }

    /** A raster base64 `data:` image on an SVG element that only paints it as an image. */
    public static function embeddedSvgRaster(string $value, string $tag): bool
    {
        return in_array($tag, array('image', 'feImage'), true)
            && (bool) preg_match('~^data:image/(?:png|jpeg|gif|webp|avif);base64,[a-z0-9+/=\s]+$~iD', trim($value));
    }

    /** An animation that can only move the element it sits in, as SvgSanitizer allows. */
    private static function animatesOwnTransform(DOMElement $node): bool
    {
        return 'animateTransform' === $node->localName && 'transform' === $node->getAttribute('attributeName')
            && !$node->hasAttribute('href') && !$node->hasAttributeNS('http://www.w3.org/1999/xlink', 'href');
    }

    /** Check standalone SVG in its own XML context, not as an HTML fragment. */
    public static function passiveSvg(string $content): bool
    {
        $document = str_contains($content, "\0") ? null : SvgDocument::parse($content);
        $root = $document?->documentElement;
        if (!$root instanceof DOMElement || 'svg' !== $root->localName) {
            return false;
        }
        $nodes = array($document);
        while (array() !== $nodes) {
            $node = array_pop($nodes);
            if (XML_PI_NODE === $node->nodeType) {
                return false;
            }
            if ($node instanceof DOMElement) {
                if (!in_array($node->namespaceURI, array(null, 'http://www.w3.org/2000/svg'), true)
                    || (preg_match('/^(?:script|foreignObject|animate.*|set|discard|handler|listener)$/i', $node->localName) && !self::animatesOwnTransform($node))) {
                    return false;
                }
                foreach ($node->attributes as $attribute) {
                    $name = strtolower($attribute->localName);
                    if (str_starts_with($name, 'on') || ('href' === $name && !self::passiveSvgHref($attribute->value, $node->localName))) {
                        return false;
                    }
                }
            }
            foreach ($node->childNodes as $child) {
                $nodes[] = $child;
            }
        }
        return true;
    }
}
