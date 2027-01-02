<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use DOMElement;

final class ImageUrlResolver
{
    /** Asset metadata key: the base64 `data:` URI of a raster an SVG `<image>` paints. */
    public const SVG_RASTER_DATA_URI = 'svg_raster_data_uri';

    public function __construct(private readonly HtmlTransformerSession $session)
    {
    }

    public function sourceUrl(DOMElement $image): string
    {
        $rendered = SourceDom::capturedPictureRendition($image);
        if ( '' !== $rendered ) {
            return $rendered;
        }
        $src = $this->safeUrl(SourceDom::attr($image, 'src'));
        if ( '' !== $src && ! str_starts_with(strtolower($src), 'data:') ) {
            return $src;
        }

        if ( '' === $src ) {
            $largest = '';
            $largestWidth = -1;
            foreach ( SrcsetParser::parse(SourceDom::attr($image, 'srcset')) as $candidate ) {
                if ( 1 !== preg_match('/^(\d+)w$/', $candidate['descriptor'], $matches) || (int) $matches[1] <= $largestWidth ) {
                    continue;
                }
                $url = $this->safeUrl($candidate['url']);
                if ( '' !== $url ) {
                    $largest = $url;
                    $largestWidth = (int) $matches[1];
                }
            }
            if ( '' !== $largest ) {
                return $largest;
            }
        }

        foreach ( array( 'data-src', 'data-lazy-src', 'data-original', 'data-image-src' ) as $attribute ) {
            $candidate = $this->safeUrl(SourceDom::attr($image, $attribute));
            if ( '' !== $candidate && SourceDom::safeFallbackUrl($candidate, 'src', 'img') ) {
                return $candidate;
            }
        }

        $fromHost = $this->safeUrl(SourceDom::imageUrlFromHostMetadata($image));
        if ( '' !== $fromHost ) {
            return $fromHost;
        }

        return $src;
    }

    /**
     * Pick the attachment for a width family whose used width will be replayed
     * separately. A width descriptor proves resolution, not the crop's shape.
     *
     * @param list<array{viewport: float, width: float, height: float}> $boxes
     * @return string Candidate URL, or '' when the source family must be kept.
     */
    public function observedWidthFamilySource(DOMElement $image, array $boxes): string
    {
        $src = trim(SourceDom::attr($image, 'src'));
        $rendered = SourceDom::capturedImageRendition($image);
        $srcRatio = $this->intrinsicAspectRatio($src);
        $srcInFamily = false;
        $largest = $matching = '';
        $largestWidth = $matchingWidth = 0;
        $commonRatio = null;
        $allRatiosKnown = true;
        $differentRatios = false;
        $srcConflicts = false;
        foreach ( SrcsetParser::parse(SourceDom::attr($image, 'srcset')) as $candidate ) {
            $url = $candidate['url'];
            if ( ! SourceDom::safeFallbackUrl($url, 'srcset', 'img') || '' === $this->safeUrl($url) ) continue;
            if ( '' !== $rendered && ($rendered === $url || $this->resolvedAssetUrl($rendered) === $this->resolvedAssetUrl($url)) ) return $url;
            $srcInFamily = $srcInFamily || $src === $url;
            $width = (int) $candidate['descriptor'];
            $ratio = $this->intrinsicAspectRatio($url);
            $commonRatio ??= $ratio;
            $allRatiosKnown = $allRatiosKnown && null !== $ratio;
            $differentRatios = $differentRatios || (null !== $ratio && ! self::ratiosMatch($ratio, $commonRatio));
            $srcConflicts = $srcConflicts || (null !== $srcRatio && null !== $ratio && ! self::ratiosMatch($srcRatio, $ratio));
            if ( $width > $largestWidth ) {
                $largest = $url;
                $largestWidth = $width;
            }
            if ( null !== $ratio && $width > $matchingWidth && self::matchesRenderedShape($ratio, $boxes) ) {
                $matching = $url;
                $matchingWidth = $width;
            }
        }

        if ( $srcInFamily && ! $srcConflicts && ! $differentRatios ) return $src;
        // A uniform family has no aspect-ratio switch, even when CSS forces
        // its content into a box that does not match its intrinsic ratio.
        return $allRatiosKnown && ! $differentRatios ? $largest : $matching;
    }

    /** Width candidates for one captured file can differ by query to keep browser selection. */
    public function hasSharedFileWidthFamily(DOMElement $image): bool
    {
        $srcset = SourceDom::attr($image, 'srcset');
        if ( ! str_contains($srcset, '?') ) return false;

        $src = trim(SourceDom::attr($image, 'src'));
        if ( '' === $src || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|[?#])~i', $src) ) return false;
        $path = $this->assetMetadata($src)['path'] ?? null;
        if ( ! is_string($path) || '' === $path ) return false;

        $queries = array();
        foreach ( SrcsetParser::parse($srcset) as $candidate ) {
            $url = $candidate['url'];
            if ( 1 !== preg_match('/^[1-9]\d*w$/i', $candidate['descriptor'])
                || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|[?#])~i', $url)
                || $path !== ($this->assetMetadata($url)['path'] ?? null) ) return false;
            $queries[(string) parse_url($url, PHP_URL_QUERY)] = true;
        }
        return count($queries) > 1;
    }

    public function intrinsicAspectRatio(string $url): ?float
    {
        $size = $this->assetMetadata($url)['image_dimensions'] ?? null;
        if ( ! is_array($size) || ! is_int($size['width'] ?? null) || ! is_int($size['height'] ?? null)
            || $size['width'] <= 0 || $size['height'] <= 0 ) return null;
        return $size['width'] / $size['height'];
    }

    private static function ratiosMatch(float $a, float $b): bool
    {
        return abs($a - $b) <= 0.01 * max($a, $b);
    }

    /** @param list<array{viewport: float, width: float, height: float}> $boxes */
    private static function matchesRenderedShape(float $ratio, array $boxes): bool
    {
        foreach ( $boxes as $box ) {
            if ( $box['height'] <= 0 || ! self::ratiosMatch($ratio, $box['width'] / $box['height']) ) return false;
        }
        return array() !== $boxes;
    }

    /**
     * Whether the image file has the shape of one of these boxes, or null when
     * its size is unknown.
     *
     * @param list<array{viewport: float, width: float, height: float}> $boxes
     */
    public function matchesAnyRenderedShape(string $url, array $boxes): ?bool
    {
        $ratio = $this->intrinsicAspectRatio($url);
        if ( null === $ratio ) return null;
        foreach ( $boxes as $box ) {
            if ( self::matchesRenderedShape($ratio, array( $box )) ) return true;
        }
        return false;
    }

    /**
     * Rewrite every source image's `src` to its resolved source URL.
     *
     * Uses a static node set: indexed iteration of a live DOMNodeList can
     * repeatedly scan the document as the number of gallery images grows.
     */
    public function resolveSourceImages(DOMElement $root): void
    {
        foreach ( (new \DOMXPath($root->ownerDocument))->query('.//img', $root) as $image ) {
            $source = $this->sourceUrl($image);
            if ( '' !== $source && $source !== SourceDom::attr($image, 'src') ) {
                $image->setAttribute('src', $source);
            }
            // A resolved source makes lazy-load attributes runtime metadata.
            // Keep them on unresolved data placeholders so RichText still
            // rejects those images rather than carrying the placeholder.
            if ( '' !== $source && ! str_starts_with(strtolower($source), 'data:') && SourceDom::safeFallbackUrl($source, 'src', 'img') ) {
                foreach ( array( 'data-src', 'data-lazy-src', 'data-original', 'data-image-src', 'data-srcset', 'data-lazy-srcset' ) as $attribute ) {
                    $image->removeAttribute($attribute);
                }
            }
        }
    }

    /**
     * Embed each SVG raster the artifact supplied bytes for (#8023).
     *
     * An SVG lowered to a native image renders as its own image document,
     * which never fetches an `<image href>`; a base64 raster is part of that
     * document, so the artwork stays self-contained wherever it is uploaded.
     */
    public function embedSvgRasterImages(DOMElement $root): void
    {
        $query = './/*[translate(local-name(), "IMAGEF", "imagef")="image" or translate(local-name(), "IMAGEF", "imagef")="feimage"][ancestor::*[local-name()="svg"]]';
        foreach ( (new \DOMXPath($root->ownerDocument))->query($query, $root) as $image ) {
            if ( ! $image instanceof DOMElement ) {
                continue;
            }
            foreach ( array( 'href', 'xlink:href' ) as $attribute ) {
                $href = trim(SourceDom::attr($image, $attribute));
                if ( '' === $href || str_starts_with($href, '#') || str_starts_with(strtolower($href), 'data:') ) {
                    continue;
                }
                $dataUri = $this->assetMetadata($href)[self::SVG_RASTER_DATA_URI] ?? null;
                if ( is_string($dataUri) && \Automattic\BlocksEngine\PhpTransformer\Support\CarriedAsset::embeddedSvgRaster($dataUri, 'image') ) {
                    $image->setAttribute($attribute, $dataUri);
                }
            }
        }
    }

    /**
     * The original behind a media service's box fill rendition, or ''.
     *
     * Image services (Wix media, and hosts built on it) serve
     * `<original>/v1/fill/w_W,h_H,al_c,.../<name>`: the original scaled to cover
     * a W x H box and cropped about its centre. Builders regenerate that URL for
     * the box the image has at each viewport, so the captured URL is only the
     * capture viewport's crop. Any other operation (a crop step, a focal point,
     * an off-centre alignment, a blur) changes the picture and keeps the URL.
     */
    public static function boxFillOriginal(string $url): string
    {
        if ( 1 !== preg_match('~^(https?://[^?#]+?\.(?:jpe?g|png|webp|avif|gif))/v1/fill/([^/?#]+)/[^/?#]+$~i', trim($url), $matches) ) {
            return '';
        }
        $size = array();
        foreach ( explode(',', $matches[2]) as $parameter ) {
            if ( 1 === preg_match('/^([wh])_[1-9]\d*$/', $parameter, $axis) ) {
                $size[$axis[1]] = true;
            } elseif ( 1 !== preg_match('/^(?:al_c|q_\d+|usm_[\d._]+|enc_[a-z0-9]+|quality_auto|lg_\d+)$/i', $parameter) ) {
                return '';
            }
        }

        return 2 === count($size) ? $matches[1] : '';
    }

    /** The declared original, or null when the capture did not supply one. */
    public function capturedOriginal(DOMElement $image): ?string
    {
        if (!$image->hasAttribute(CaptureEvidence::ORIGINAL_SRC)) return null;
        $url = trim($image->getAttribute(CaptureEvidence::ORIGINAL_SRC));
        return SourceDom::safeFallbackUrl($url, 'src') ? $url : '';
    }

    /**
     * The original a referenced image was box-filled from, or ''. A capture
     * that localized the media keeps the rendition's source URL only in its
     * receipt, so the artifact asset carries the original's artifact path; an
     * unlocalized reference is read from its own URL. A localized srcset
     * candidate names its file percent-encoded (a rendition's `w_W%2Ch_H`), so
     * the decoded path is looked up too.
     */
    public function boxFillOriginalReference(string $url): string
    {
        foreach ( array_unique(array( $url, rawurldecode($url) )) as $reference ) {
            $original = $this->assetMetadata($reference)['box_fill_original'] ?? null;
            if ( is_string($original) && '' !== $original ) {
                return $original;
            }
        }

        return self::boxFillOriginal($url);
    }

    public function safeUrl(string $url): string
    {
        if ( ! preg_match('#^data:image/svg\+xml(?:[;,][^,]*)?,#i', $url) ) {
            return $url;
        }

        $parts = explode(',', $url, 2);
        if ( 2 !== count($parts) ) {
            return '';
        }

        $metadata = strtolower($parts[0]);
        $svg = str_contains($metadata, ';base64') ? base64_decode($parts[1], true) : rawurldecode($parts[1]);
        if ( false === $svg || ! SourceDom::isSafeSvgContent($svg) ) {
            return '';
        }

        return $url;
    }

    public function resolvedAssetUrl(string $url): string
    {
        if ( '' === $url ) {
            return '';
        }

        $asset = $this->assetMetadata($url);
        if ( ! is_array($asset) || ! isset($asset['url']) || ! is_string($asset['url']) ) {
            return $url;
        }

        $resolvedUrl = $this->safeResolvedAssetImageUrl(trim($asset['url']));
        if ( '' === $resolvedUrl ) {
            return $url;
        }

        preg_match('/^[^?#]*(.*)$/s', $url, $parts);
        $resolvedUrl = $this->safeResolvedAssetImageUrl($resolvedUrl . ($parts[1] ?? ''));
        return '' !== $resolvedUrl ? $resolvedUrl : $url;
    }

    /** @return array<string, mixed>|null */ public function assetMetadata(string $url): ?array {
        return $this->session->assetMaterializationState()->metadataForUrl($url);
    }

    private function safeResolvedAssetImageUrl(string $url): string
    {
        if ( '' === $url || preg_match('/[\x00-\x1f\x7f]|javascript\s*:/i', $url) ) {
            return '';
        }

        return $this->safeUrl($url);
    }
}
