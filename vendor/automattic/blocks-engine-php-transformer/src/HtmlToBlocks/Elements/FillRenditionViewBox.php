<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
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
 */
final class FillRenditionViewBox
{
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver
    ) {
    }

    /**
     * The carrier class whose rule restores the original's frame around the
     * host's image, or null when the host does not describe a centered fill
     * rendition covering its box.
     */
    public function carrierClass(DOMElement $host, DOMElement $image): ?string
    {
        $original = self::centeredFillOriginal($host);
        if (null === $original || ! $this->coversItsBox($image)) {
            return null;
        }
        $ratio = self::number($original[0]) . ' / ' . self::number($original[1]);
        $state = $this->session->layoutGeometryState();
        $carrier = $state->allocateCarrier('fill-rendition-view-box' . "\n" . $ratio);
        $state->registerRule($carrier, '.' . $carrier . ' img{object-view-box:' . self::viewBox($ratio) . '}');
        return $carrier;
    }

    /**
     * The view box extending a centered crop of the rendered image back to an
     * original of aspect `$ratio`: a crop narrower than the original regains
     * its sides, a wider one its top and bottom, and an equal one nothing.
     */
    public static function viewBox(string $ratio): string
    {
        $rendition = 'attr(width type(<number>)) / attr(height type(<number>))';
        return 'inset(calc(min(0, 1 - ' . $rendition . ' / (' . $ratio . ')) * 50%) calc(min(0, 1 - (' . $ratio . ') / (' . $rendition . ')) * 50%))';
    }

    /**
     * The original's size when the host declares a centered `fill` of it.
     *
     * @return array{0: float, 1: float}|null
     */
    private static function centeredFillOriginal(DOMElement $host): ?array
    {
        $info = json_decode(trim($host->getAttribute('data-image-info')), true);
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
