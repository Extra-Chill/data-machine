<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\PageLayoutBlockquote;
use DOMElement;

/**
 * A blockquote that only indents page layout (layout tables, forms, the whole
 * page) is not a quotation. Lower it the way a generic container lowers so its
 * sections stay editable blocks and shared page chrome inside it stays visible
 * to shell extraction, instead of the page becoming one core/quote.
 */
final class PageLayoutBlockquoteConverter implements ElementConverter
{
    public function __construct(private readonly FlowContainerElementConverter $flowContainers)
    {
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        if ( 'blockquote' !== $tagName || ! PageLayoutBlockquote::wrapsPageLayout($element) ) {
            return ConversionOutcome::unhandled();
        }

        return ConversionOutcome::handled($this->flowContainers->convertGenericContainer($element, $fallbacks)->block);
    }
}
