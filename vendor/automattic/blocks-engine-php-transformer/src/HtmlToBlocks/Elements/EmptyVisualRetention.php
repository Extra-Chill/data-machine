<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use DOMElement;

/** Decides whether an element with no rendered content still paints a box worth keeping. */
interface EmptyVisualRetention
{
    public function shouldPreserveEmptyVisualElement(DOMElement $element): bool;

    /** Whether, and why, an element with no rendered content keeps a block. */
    public function emptyVisualDisposition(DOMElement $element): WrapperDisposition;

    /** Whether an element is an out-of-flow tree of empty boxes nobody can see, which is not saved. */
    public function isUnseenDecorationTree(DOMElement $element): bool;

    /** Whether an element is unseen blank space after the page's footer, which is not saved. */
    public function isBlankAfterPageFooter(DOMElement $element): bool;
}
