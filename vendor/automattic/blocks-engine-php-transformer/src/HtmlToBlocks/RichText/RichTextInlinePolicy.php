<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText;

use DOMElement;

interface RichTextInlinePolicy
{
    public function richTextMarker(DOMElement $element): string;

    public function retainsEmptyRichTextInline(DOMElement $element): bool;

    public function scriptHookInlineSlot(DOMElement $element): ?int;

    /**
     * Whether an empty inline element has no other job than to be a fragment
     * target, and with `$movesToBlock` whether its id can move to its block.
     */
    public function isEmptyInlineFragmentTarget(DOMElement $element, bool $movesToBlock = false): bool;
}
