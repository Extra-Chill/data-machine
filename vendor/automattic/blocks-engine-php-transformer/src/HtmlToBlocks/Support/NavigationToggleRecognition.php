<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use DOMElement;

final class NavigationToggleRecognition
{
    /**
     * @param bool $localChrome Safe to consume as chrome while lowering an existing menu.
     * @param DOMElement|null $opener Rendered control eligible for panel association;
     *        the associated panel and whether this control is redundant are separate decisions.
     * @param bool $placeholderAnchor Destinationless anchor with disclosure semantics.
     * @param bool $hashAnchor Named icon anchor eligible for projected opener treatment.
     */
    public function __construct(
        public readonly NavigationToggleKind $kind,
        public readonly bool $localChrome,
        public readonly ?DOMElement $opener,
        public readonly bool $placeholderAnchor = false,
        public readonly bool $hashAnchor = false
    ) {
    }
}
