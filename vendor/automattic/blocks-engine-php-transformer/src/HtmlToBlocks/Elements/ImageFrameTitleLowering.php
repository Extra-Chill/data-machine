<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * The `title` of a frame around a picture is the picture's title.
 *
 * Site builders write `<div class="frame" title="Boat"><img></div>`. A group
 * does not save a title, an image block does. Where the picture fills the
 * frame, the same area shows the same tip, so the title moves to it. A frame
 * with text, a role or behaviour, a picture without an `alt` (its name would
 * change), and a page whose rules read titles keep it where it is.
 */
final class ImageFrameTitleLowering
{
    private const FRAMES = array('div', 'span');

    /** What may stand between the frame and its picture. */
    private const CONTAINERS = array('div', 'span', 'a', 'picture', 'source', 'figure');

    public function __construct(
        private readonly BoxTreeWrapperEvidence $evidence,
        private readonly AuthorStyleAnalysis $authorStyles,
        private readonly RuntimeIslandAnalyzer $runtimeIslands
    ) {
    }

    /** Move every proven title; returns how many frames gave theirs up. */
    public function lower(DOMElement $root): int
    {
        if (! $this->evidence->hasEvidence()) return 0;
        $moves = array();
        foreach ($root->getElementsByTagName('*') as $frame) {
            if (! $frame instanceof DOMElement || ! $frame->hasAttribute('title') || ! in_array(strtolower($frame->tagName), self::FRAMES, true)) continue;
            $images = $this->images($frame);
            if (array() !== $images) $moves[] = array($frame, $images);
        }
        if (array() === $moves || 1 === preg_match('/\[\s*title\b/i', $this->authorStyles->combinedCss())) return 0;
        foreach ($moves as [$frame, $images]) {
            foreach ($images as $image) $image->setAttribute('title', $frame->getAttribute('title'));
            $frame->removeAttribute('title');
        }
        return count($moves);
    }

    /** @return list<DOMElement> The pictures that take the frame's title, or none when it stays. */
    private function images(DOMElement $frame): array
    {
        if ('' === trim($frame->getAttribute('title')) || '' !== trim((string) $frame->textContent)) return array();
        foreach ($frame->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if ('role' === $name || 'tabindex' === $name || str_starts_with($name, 'aria-') || str_starts_with($name, 'on')) return array();
        }
        $images = array();
        $shown = array();
        foreach (SourceDom::descendantElements($frame) as $part) {
            $tag = strtolower($part->tagName);
            if ('img' === $tag) {
                if ($part->hasAttribute('title') || '' === trim($part->getAttribute('alt'))) return array();
                $images[] = $part;
                // A copy for another device was captured on that device's page.
                if (! $part->hasAttribute(CaptureEvidence::DEVICE_ONLY)) $shown[] = $part;
                continue;
            }
            // An element name HTML does not define means nothing by itself.
            if ($part->hasAttribute('title') || (! in_array($tag, self::CONTAINERS, true) && ! str_contains($tag, '-'))) return array();
        }
        return 1 === count($shown) && ! $this->runtimeIslands->isRuntimeDomTarget($frame) && $this->evidence->pictureFills($frame, $shown[0]) ? $images : array();
    }
}
