<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CaptureReplayScripts;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\MediaPlayerControls;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMDocument;
use DOMElement;

/**
 * Hands a captured video whose own player script is gone back to the browser's
 * controls.
 *
 * A script-driven player draws a layer of buttons and sliders over a bare
 * `<video>`. Without its script the layer does nothing, so the video cannot be
 * played. The layer is removed and the video gets native `controls` only when
 * the capture proves all of this:
 *
 * - the layer is a named group of playback controls and nothing else
 *   ({@see MediaPlayerControls});
 * - at every captured viewport it lies over the visible part of exactly one
 *   video, and over no other embed, so it operates that video;
 * - no remaining script or inline handler can operate the media.
 */
final class CapturedPlayerControlsProjector
{
    /** Boxes within this many CSS pixels are equal. */
    private const TOLERANCE = 1.0;

    /** A side cut deeper than this can hide a native control. */
    private const MAX_SIDE_CUT = 16.0;

    /** Script text that may operate a media element. */
    private const MEDIA_SCRIPT = '/\b(?:video|audio|HTMLMediaElement|currentTime|muted|play|pause)\b/i';

    /** @var array<string, array<string, mixed>> */
    private array $nodes = array();

    /** @var array<string, float> */
    private array $widths = array();

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array{files: array<int, array<string, mixed>>, diagnostics: array<int, array<string, mixed>>}
     */
    public function project(array $files, ?PayloadReader $sidecarReader = null): array
    {
        $diagnostics = array();
        $index = null;
        foreach ($files as $key => $file) {
            $path = ArrayField::string($file, 'path');
            $content = $file['content'] ?? null;
            if (! is_string($content) || 1 !== preg_match('/\.html?$/i', $path) || false === stripos($content, '<video') || 1 !== preg_match('/aria-label\s*=\s*["\'][^"\']*\bcontrols\b/i', $content)) {
                continue;
            }
            $index ??= new BoxTreeIndex($files, $sidecarReader);
            $tree = $index->forSource($files, $path);
            if (array() === $tree || ! is_array($tree['nodes'] ?? null) || ! is_array($tree['viewports'] ?? null)) {
                continue;
            }
            $this->nodes = $tree['nodes'];
            $this->widths = array();
            foreach ($tree['viewports'] as $name => $viewport) {
                $this->widths[(string) $name] = is_array($viewport) ? (float) ($viewport['width'] ?? 0) : 0.0;
            }
            unset($tree);
            $document = HtmlSerialization::parseFragment($content);
            $count = array() === $this->widths || $this->hasMediaScript($content, $path, $files) ? 0 : $this->projectPage($document);
            $output = 0 < $count ? HtmlSerialization::documentHtml($document) : null;
            if (is_string($output)) {
                $files[$key] = ArtifactNormalizer::withTextPayload($files[$key], $output);
                $diagnostics[] = array(
                    'code' => 'captured_player_controls_replaced',
                    'severity' => 'info',
                    'message' => 'A video whose player script was not captured uses the browser\'s own controls instead of the inert ones drawn over it.',
                    'source' => 'artifact_compiler',
                    'source_path' => $path,
                    'video_count' => $count,
                );
            }
        }
        $this->nodes = array();

        return array('files' => $files, 'diagnostics' => $diagnostics);
    }

    private function projectPage(DOMDocument $document): int
    {
        $groups = array();
        foreach ($document->getElementsByTagName('*') as $element) {
            if (MediaPlayerControls::isControlGroup($element)) {
                $groups[] = $element;
            }
        }
        $videos = array();
        $claims = array();
        foreach ($groups as $position => $group) {
            $video = MediaPlayerControls::onlyNativePlayback($group) ? $this->operatedVideo($group) : null;
            if (null !== $video) {
                $videos[$position] = $video;
                $claims[spl_object_id($video)] = ($claims[spl_object_id($video)] ?? 0) + 1;
            }
        }
        $count = 0;
        foreach ($videos as $position => $video) {
            // Two layers over one video: which of them operates it is unknown.
            if (1 !== $claims[spl_object_id($video)] || ! $this->fitVideoToFrame($video)) {
                continue;
            }
            $video->setAttribute('controls', '');
            $this->addStyle($video, 'pointer-events:auto!important');
            $this->adoptDeviceStill($video);
            $this->removeGroup($groups[$position]);
            ++$count;
        }

        return $count;
    }

    /** The one video whose visible box holds the group's box at every viewport. */
    private function operatedVideo(DOMElement $group): ?DOMElement
    {
        $found = null;
        foreach (array('video', 'iframe', 'embed', 'object', 'canvas', 'audio') as $tag) {
            foreach ($group->ownerDocument->getElementsByTagName($tag) as $media) {
                if (! $this->overlays($group, $media)) {
                    continue;
                }
                if ('video' !== $tag || null !== $found) {
                    return null;
                }
                $found = $media;
            }
        }
        if (null === $found || ('' === trim(SourceDom::attr($found, 'src')) && null === SourceDom::firstChildElement($found, 'source'))) {
            return null;
        }
        // An in-flow control bar takes space that removing it would close.
        for ($layer = $group; $layer instanceof DOMElement && ! $this->contains($layer, $found); $layer = $layer->parentNode) {
            if (array() === array_filter(array_keys($this->widths), fn (string $viewport): bool => 'absolute' !== $this->style($layer, $viewport, 'position'))) {
                return $found;
            }
        }

        return null;
    }

    private function overlays(DOMElement $group, DOMElement $media): bool
    {
        foreach ($this->widths as $viewport => $width) {
            $box = $this->box($group, $viewport);
            $visible = $this->visibleBox($media, $viewport, $width);
            if (null === $box || null === $visible || $box[2] <= $box[0] || $box[3] <= $box[1]
                || $box[0] < $visible[0] - self::TOLERANCE || $box[1] < $visible[1] - self::TOLERANCE
                || $box[2] > $visible[2] + self::TOLERANCE || $box[3] > $visible[3] + self::TOLERANCE) {
                return false;
            }
        }

        return true;
    }

    /**
     * The media's box less what its clipping ancestors and the viewport cut.
     *
     * @return array{float, float, float, float}|null Left, top, right, bottom.
     */
    private function visibleBox(DOMElement $media, string $viewport, float $width): ?array
    {
        $frame = $this->frame($media);
        $box = null === $frame ? null : $this->box($frame, $viewport);
        if (null === $box) {
            return null;
        }
        foreach ($this->clippingBoxes($frame, $viewport) as $bounds) {
            $box = array(max($box[0], $bounds[0]), max($box[1], $bounds[1]), min($box[2], $bounds[2]), min($box[3], $bounds[3]));
        }

        return array(max($box[0], 0.0), $box[1], min($box[2], $width), $box[3]);
    }

    /**
     * The media, or its parent when the capture did not observe the media on
     * every device: the parent then holds only one device's copy or the other.
     */
    private function frame(DOMElement $media): ?DOMElement
    {
        if (isset($this->nodes[BoxTree::pageNodeId($media->getAttribute(BoxTree::NODE_ATTRIBUTE))])) {
            return $media;
        }
        $parent = $media->parentNode;
        if (! $parent instanceof DOMElement) {
            return null;
        }
        foreach ($parent->childNodes as $sibling) {
            if ($sibling === $media || ($sibling instanceof \DOMText && '' === trim($sibling->data)) || $sibling instanceof \DOMComment) {
                continue;
            }
            if (! $sibling instanceof DOMElement || ! (SourceDom::hasClass($sibling, CaptureEvidence::MOBILE_ONLY_CLASS) || SourceDom::hasClass($sibling, CaptureEvidence::DESKTOP_ONLY_CLASS))) {
                return null;
            }
        }

        return $parent;
    }

    /**
     * Native controls sit on the video's bottom edge. When the player's frame
     * crops that edge, the crop is restated on the video itself: its wrappers
     * take the frame's height and `object-fit` cuts the same strip. False
     * when the crop cannot be restated.
     */
    private function fitVideoToFrame(DOMElement $video): bool
    {
        $frame = $this->frame($video);
        if (null === $frame) {
            return false;
        }
        $chain = array();
        $cropped = null;
        for ($element = $frame; $element->parentNode instanceof DOMElement; $element = $element->parentNode) {
            if (null === $cropped) {
                $chain[] = $element;
            }
            $parent = $element->parentNode;
            foreach (array_keys($this->widths) as $viewport) {
                $box = $this->box($frame, $viewport);
                $bounds = $this->clippingBoxes($frame, $viewport)[spl_object_id($parent)] ?? null;
                if (null === $box || null === $bounds) {
                    continue;
                }
                if ($bounds[0] - $box[0] > self::MAX_SIDE_CUT || $box[2] - $bounds[2] > self::MAX_SIDE_CUT || $bounds[1] - $box[1] > self::TOLERANCE) {
                    return false;
                }
                if ($box[3] - $bounds[3] > self::TOLERANCE) {
                    $cropped ??= $parent;
                    $inner = $this->box($cropped, $viewport);
                    if (null === $inner || $inner[3] - $bounds[3] > self::TOLERANCE) {
                        return false;
                    }
                }
            }
        }
        if (null === $cropped) {
            return true;
        }
        foreach (array_keys($this->widths) as $viewport) {
            $bounds = $this->box($cropped, $viewport);
            // A frame that grows with its content gives a percentage no height.
            if (null === $bounds || ! in_array($this->style($cropped, $viewport, 'max-height'), array('', 'none'), true)) {
                return false;
            }
            $size = $this->box($frame, $viewport);
            if (null === $size || $size[3] < $bounds[3] - self::TOLERANCE) {
                return false;
            }
            foreach ($chain as $element) {
                $box = $this->box($element, $viewport);
                // A positioned wrapper takes its height from another box.
                if (null === $box || ! in_array($this->style($element, $viewport, 'position'), array('static', 'relative'), true) || abs($box[1] - $bounds[1]) > self::TOLERANCE || abs($box[3] - $size[3]) > self::TOLERANCE) {
                    return false;
                }
            }
        }
        foreach ($chain as $element) {
            $this->addStyle($element, 'height:100%!important');
        }
        $this->addStyle($video, 'width:100%!important;height:100%!important;object-fit:cover!important;object-position:0 0!important');

        return true;
    }

    /**
     * A player that had not started on one device left its still there instead
     * of the video. The still is that video's poster: the control group over
     * both is shared by every device.
     */
    private function adoptDeviceStill(DOMElement $video): void
    {
        if (! SourceDom::hasClass($video, CaptureEvidence::DESKTOP_ONLY_CLASS) || ! $video->parentNode instanceof DOMElement) {
            return;
        }
        $still = null;
        foreach ($video->parentNode->childNodes as $sibling) {
            if ($sibling === $video || ($sibling instanceof \DOMText && '' === trim($sibling->data))) {
                continue;
            }
            if (null !== $still || ! $sibling instanceof DOMElement || ! SourceDom::hasClass($sibling, CaptureEvidence::MOBILE_ONLY_CLASS)) {
                return;
            }
            $still = $sibling;
        }
        if (null === $still || '' !== trim($still->textContent)) {
            return;
        }
        $image = 'img' === strtolower($still->tagName) ? $still : null;
        foreach (SourceDom::subtreeElements($still) as $element) {
            $tag = strtolower($element->tagName);
            if ('img' === $tag && null === $image) {
                $image = $element;
            } elseif (! in_array($tag, array('div', 'span'), true)) {
                return;
            }
        }
        // A described still, or a second picture, is content of its own.
        $source = null === $image ? '' : trim(SourceDom::attr($image, 'src'));
        $poster = trim(SourceDom::attr($video, 'poster'));
        if ('' === $source || '' !== trim(SourceDom::attr($image, 'alt')) || ('' !== $poster && $poster !== $source)) {
            return;
        }
        $video->setAttribute('poster', $source);
        $video->setAttribute('class', implode(' ', array_diff(SourceDom::classNames($video), array(CaptureEvidence::DESKTOP_ONLY_CLASS))));
        $video->parentNode->removeChild($still);
    }

    /** Removes the group, its tooltips and the wrappers that only positioned it. */
    private function removeGroup(DOMElement $group): void
    {
        $document = $group->ownerDocument;
        $ids = array();
        foreach (SourceDom::subtreeElements($group) as $element) {
            foreach (array('aria-describedby', 'aria-labelledby') as $name) {
                $ids = array_merge($ids, SourceDom::tokens(SourceDom::attr($element, $name)));
            }
        }
        $layer = $group;
        while ($layer->parentNode instanceof DOMElement && $this->onlyPositions($layer->parentNode, $layer)) {
            $layer = $layer->parentNode;
        }
        $layer->parentNode?->removeChild($layer);
        $xpath = new \DOMXPath($document);
        foreach (array_unique($ids) as $id) {
            $label = $xpath->query('//*[@id=' . SourceDom::xpathLiteral($id) . ']')->item(0);
            if (! $label instanceof DOMElement || ! ('tooltip' === SourceDom::role($label) || SourceDom::isAriaHidden($label)) || 0 < SourceDom::childElementCount($label)
                || SourceDom::documentReferencesFragmentId($label, $id)) {
                continue;
            }
            $label->parentNode?->removeChild($label);
        }
    }

    private function onlyPositions(DOMElement $wrapper, DOMElement $child): bool
    {
        if ('div' !== strtolower($wrapper->tagName) || '' !== SourceDom::attr($wrapper, 'id') || '' !== SourceDom::attr($wrapper, 'role')) {
            return false;
        }
        foreach ($wrapper->childNodes as $node) {
            if ($node !== $child && ! ($node instanceof \DOMText && '' === trim($node->data)) && ! $node instanceof \DOMComment) {
                return false;
            }
        }
        foreach (array_keys($this->widths) as $viewport) {
            if ('absolute' !== $this->style($wrapper, $viewport, 'position')
                || 'none' !== $this->style($wrapper, $viewport, 'background-image')
                || 'none' !== $this->style($wrapper, $viewport, 'box-shadow')
                || 1 !== preg_match('/^(?:transparent|rgba\(\d+, \d+, \d+, 0\))$/', $this->style($wrapper, $viewport, 'background-color'))
                || array() !== array_filter(array('top', 'right', 'bottom', 'left'), fn (string $side): bool => ! str_starts_with($this->style($wrapper, $viewport, 'border-' . $side), '0px'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a script that survives the capture may operate media. A script
     * whose text is not in the artifact may do anything.
     *
     * @param array<int, array<string, mixed>> $files
     */
    private function hasMediaScript(string $html, string $path, array $files): bool
    {
        $document = HtmlSerialization::parseFragment(CaptureReplayScripts::withoutReplayScripts($html));
        foreach ((new \DOMXPath($document))->query('//@*[starts-with(name(), "on")]') ?: array() as $handler) {
            if (1 === preg_match(self::MEDIA_SCRIPT, (string) $handler->nodeValue)) {
                return true;
            }
        }
        foreach ($document->getElementsByTagName('script') as $script) {
            $type = strtolower(trim(SourceDom::attr($script, 'type')));
            if (! in_array($type, array('', 'module'), true) && ! str_contains($type, 'javascript') && ! str_contains($type, 'ecmascript')) {
                continue;
            }
            $source = trim(SourceDom::attr($script, 'src'));
            $text = '' === $source ? $script->textContent : ((new ArtifactFileIndex())->findAssetByHtmlReference($source, $path, $files)['content'] ?? null);
            if (! is_string($text) || 1 === preg_match(self::MEDIA_SCRIPT, $text)) {
                return true;
            }
        }

        return false;
    }

    private function contains(DOMElement $ancestor, DOMElement $element): bool
    {
        for ($node = $element; null !== $node; $node = $node->parentNode) {
            if ($node === $ancestor) {
                return true;
            }
        }

        return false;
    }

    /**
     * Boxes of the ancestors that crop an element, by object id. A scroll
     * container ends the walk: scrolling brings its content into view, so
     * neither it nor a box around it crops the element for good.
     *
     * @return array<int, array{float, float, float, float}>
     */
    private function clippingBoxes(DOMElement $element, string $viewport): array
    {
        $boxes = array();
        for ($clip = $element->parentNode; $clip instanceof DOMElement; $clip = $clip->parentNode) {
            $overflow = array($this->style($clip, $viewport, 'overflow-x'), $this->style($clip, $viewport, 'overflow-y'));
            if (array() !== array_intersect($overflow, array('auto', 'scroll'))) {
                break;
            }
            $box = $this->box($clip, $viewport);
            if (null !== $box && array() === array_diff($overflow, array('hidden', 'clip'))) {
                $boxes[spl_object_id($clip)] = $box;
            }
        }

        return $boxes;
    }

    /** @return array{float, float, float, float}|null Left, top, right, bottom. */
    private function box(DOMElement $element, string $viewport): ?array
    {
        $box = $this->nodes[BoxTree::pageNodeId($element->getAttribute(BoxTree::NODE_ATTRIBUTE))]['viewports'][$viewport]['border_box'] ?? null;
        if (! is_array($box) || ! is_numeric($box['x'] ?? null) || ! is_numeric($box['y'] ?? null) || ! is_numeric($box['width'] ?? null) || ! is_numeric($box['height'] ?? null)) {
            return null;
        }

        return array((float) $box['x'], (float) $box['y'], (float) $box['x'] + (float) $box['width'], (float) $box['y'] + (float) $box['height']);
    }

    private function style(DOMElement $element, string $viewport, string $property): string
    {
        $value = $this->nodes[BoxTree::pageNodeId($element->getAttribute(BoxTree::NODE_ATTRIBUTE))]['viewports'][$viewport]['used_styles'][$property] ?? '';

        return is_string($value) ? strtolower(trim($value)) : '';
    }

    private function addStyle(DOMElement $element, string $declarations): void
    {
        $style = rtrim(trim(SourceDom::attr($element, 'style')), ';');
        $element->setAttribute('style', ('' === $style ? '' : $style . ';') . $declarations);
    }
}
