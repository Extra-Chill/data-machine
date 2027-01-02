<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use DOMElement;

/** Materialization operations required by {@see SvgElementConverter} and {@see SearchBlockConverter}. */
interface SvgElementMaterializer
{
    /** @return array<string, mixed>|null */
    public function inlineSvgBlockFromElement(DOMElement $element): ?array;

    public function inlineSvgRichTextImageMarkup(DOMElement $element, bool $includeLink = true): ?string;

    public function svgNeedsPhrasingHost(DOMElement $element): bool;

    public function ensureInlineSvgBoxStyle(string $html, DOMElement $element): string;

    public function standaloneSvgMarkup(DOMElement $element): string;

    /** @return array<string, string> Condition stack => the one fill that paints the drawing. */
    public function flatFills(DOMElement $svg): array;

    public function restoreSvgCasing(string $html): string;

    public function isSafeDecorativeSvgElement(DOMElement $element): bool;
}
