<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;

/** Resolves the source presentation consumed by element converters. */
interface ElementPresentationResolver
{
    /** @return array<string, mixed> */
    public function presentationAttributes(DOMElement $element, array $excludedGeometryProperties = array(), array $forcedGeometryProperties = array()): array;

    /** The block `anchor` for an element's fragment identifier, distinct per document variant. */
    public function fragmentAnchor(DOMElement $element): string;

    /** @return array<string, string> */
    public function presentationDeclarations(DOMElement $element): array;

    /** @return array<string, string> */
    public function structuralPresentationDeclarations(DOMElement $element): array;

    /** @return array<string, string> */
    public function authorStructuralDeclarations(DOMElement $element): array;

    /** Text-block font sizes the source cascade decides. */
    public function typography(): TypographyPresentation;

    /** Source cascade queries across viewports and author conditions. */
    public function conditionalStyle(): ConditionalPresentation;

    /** Whether the element's text runs right to left, by CSS or a `dir` attribute. */
    public function isRightToLeft(DOMElement $element): bool;

    /** On an evidence route, the carrier class restating the observed box of source markup a block saves (or of that block itself); '' otherwise. */
}
