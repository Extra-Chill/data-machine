<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DeviceImageSources;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ImageUrlResolver;
use DOMElement;

/**
 * Keeps a captured `fill` rendition at its source scale at every width.
 *
 * A background media host that declares a centered `fill` display of an
 * original of known size (`data-image-info` `imageData.width`/`height`) serves, at each width, a
 * fresh cover crop of that original sized to its box. The capture keeps only
 * the crop served at its own viewport: a centered cut of the original that
 * keeps the original's full width or full height. Covering a box of another
 * aspect with that crop crops it a second time and enlarges it, while the
 * source showed more of the original at a smaller scale.
 *
 * Restoring the original's frame around the rendition (`object-view-box` with
 * negative insets) makes `cover` size and center the original again, so the
 * rendition keeps its source scale and position and the image element keeps
 * its box. The insets depend on the rendition's aspect, which only the
 * rendered `width`/`height` attributes (WordPress writes the attachment's
 * natural size) state; where they are absent the declaration is invalid and
 * the image stays the plain cover crop. Where the box keeps the captured
 * aspect the result is that same crop.
 *
 * The declared size of the original is only a claim, and the capture may hold
 * the whole original instead of a crop. A crop has the shape of the box it was
 * cut for, so a file unlike every box the host was captured at is taken as it
 * is: a frame of another shape would letterbox it.
 */
final class FillRenditionViewBox
{
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver,
        private readonly ImageUrlResolver $imageUrls
    ) {
    }

    /**
     * The carrier class whose rule restores the original's frame around the
     * host's image, or null when the host does not describe a centered fill
     * rendition covering its box.
     */
    public function carrierClass(DOMElement $host, DOMElement $image): ?string
    {
        $original = self::centeredFillOriginal($host->getAttribute('data-image-info'));
        if (null === $original || ! $this->coversItsBox($image) || $this->fitsNoCapturedBox($host, $image)) {
            return null;
        }
        $ratio = self::number($original[0]) . ' / ' . self::number($original[1]);
        $state = $this->session->layoutGeometryState();
        $devices = $this->deviceViewBoxes($host, $image, $ratio);
        $carrier = $state->allocateCarrier('fill-rendition-view-box' . "\n" . $ratio . ( array() === $devices ? '' : "\n" . json_encode($devices) ));
        $rules = '.' . $carrier . ' img{object-view-box:' . self::viewBox($ratio) . '}';
        foreach ($devices as [$media, $viewBox]) {
            $rules .= '@media ' . $media . '{.' . $carrier . ' picture img{object-view-box:' . $viewBox . '}}';
        }
        $state->registerRule($carrier, $rules);
        return $carrier;
    }

    /**
     * The view box of each file a device loads through a source of its own.
     * The rendered `width`/`height` describe the default file, so the device's
     * frame is computed from the shape of its own. A file that is no crop, or
     * whose shape is unknown, gets none. The rule needs the `<picture>`, which
     * goes when the image is replaced.
     *
     * @return list<array{string, string}> Media condition and view box. The picture takes its first matching source, the cascade the last matching rule.
     */
    private function deviceViewBoxes(DOMElement $host, DOMElement $image, string $ratio): array
    {
        $boxes = $this->session->boxTreeWrapperEvidence()->borderBoxWidths($host);
        $devices = array();
        foreach (array_reverse(DeviceImageSources::selection($image, static fn (string $url): string => $url)['sources'] ?? array()) as $source) {
            $media = trim($source['media'] ?? '');
            if (1 === preg_match('/[{};<]/', $media)) {
                continue;
            }
            $file = SrcsetParser::urls($source['srcset'] ?? '')[0] ?? '';
            $shape = $this->imageUrls->intrinsicAspectRatio($file);
            $crop = null !== $shape && (null === $boxes || false !== $this->imageUrls->matchesAnyRenderedShape($file, $boxes));
            $devices[] = array('' === $media ? 'all' : $media, $crop ? self::viewBox($ratio, self::number($shape)) : 'none');
        }
        return $devices;
    }

    /**
     * The view box extending a centered crop of the rendered image back to an
     * original of aspect `$ratio`: a crop narrower than the original regains
     * its sides, a wider one its top and bottom, and an equal one nothing.
     * `$rendition` is the crop's own aspect.
     */
    public static function viewBox(string $ratio, string $rendition = 'attr(width type(<number>)) / attr(height type(<number>))'): string
    {
        return 'inset(calc(min(0, 1 - ' . $rendition . ' / (' . $ratio . ')) * 50%) calc(min(0, 1 - (' . $ratio . ') / (' . $rendition . ')) * 50%))';
    }

    /**
     * The original's size when the host's `data-image-info` declares a
     * centered `fill` of it.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function centeredFillOriginal(string $imageInfo): ?array
    {
        $info = json_decode(trim($imageInfo), true);
        if (! is_array($info) || ! is_array($info['imageData'] ?? null)) {
            return null;
        }
        $data = $info['imageData'];
        // Only background media states its display on the host itself: a
        // `fill` there covers a container whose height follows its content
        // and viewport, so the box leaves the captured aspect between widths.
        // An image component (`displayMode` only inside `imageData`) is sized
        // to its rendition's aspect; restoring the frame there only resamples
        // the same crop and moves its edges by sub-pixel amounts.
        $mode = $info['displayMode'] ?? null;
        $width = $data['width'] ?? null;
        $height = $data['height'] ?? null;
        if ('fill' !== $mode || ! is_numeric($width) || ! is_numeric($height) || (float) $width <= 0 || (float) $height <= 0) {
            return null;
        }
        if (isset($info['alignType']) && 'center' !== $info['alignType']) {
            return null;
        }
        // Crop instructions and off-center focal points cut another part of
        // the original than a centered cover does.
        if (isset($data['crop'])) {
            return null;
        }
        $focus = $data['focalPoint'] ?? null;
        if (null !== $focus && (! is_array($focus) || 50 != ($focus['x'] ?? null) || 50 != ($focus['y'] ?? null))) {
            return null;
        }
        return array((float) $width, (float) $height);
    }

    /**
     * Whether the image file is known to have another shape than the host's
     * box at every captured viewport, so it is no crop cut for that box.
     */
    private function fitsNoCapturedBox(DOMElement $host, DOMElement $image): bool
    {
        $boxes = $this->session->boxTreeWrapperEvidence()->borderBoxWidths($host);

        return null !== $boxes && false === $this->imageUrls->matchesAnyRenderedShape($this->imageUrls->sourceUrl($image), $boxes);
    }

    /** Whether the image is a centered cover crop sized to its whole box. */
    private function coversItsBox(DOMElement $image): bool
    {
        $shape = $this->styleResolver->imageBox()->imageShapeDeclarations($image);
        $value = static fn (string $property): string => strtolower(trim(CssValueInspector::withoutImportant((string) ($shape[$property]['value'] ?? ''))));
        return 'cover' === $value('object-fit') && '100%' === $value('width') && '100%' === $value('height')
            && in_array($value('object-position'), array('', 'center', 'center center', '50% 50%'), true);
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
