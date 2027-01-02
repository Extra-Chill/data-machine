<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use DOMElement;

final class GallerySequence
{
    /** @return array{list<string>, DOMElement}|null Ordered slides and their offset-zero image slot. */
    public static function source(DOMElement $element): ?array
    {
        if (!$element->hasAttribute(CaptureEvidence::GALLERY_SEQUENCE)) return null;
        $sequence = json_decode($element->getAttribute(CaptureEvidence::GALLERY_SEQUENCE), true);
        if (!is_array($sequence) || !array_is_list($sequence) || count($sequence) < 2) return null;
        foreach ($sequence as $url) if (!is_string($url) || '' === trim($url)) return null;
        foreach ($element->getElementsByTagName('img') as $slot) {
            if ('0' === trim($slot->getAttribute(CaptureEvidence::GALLERY_SLOT))) return array($sequence, $slot);
        }
        return null;
    }
}
