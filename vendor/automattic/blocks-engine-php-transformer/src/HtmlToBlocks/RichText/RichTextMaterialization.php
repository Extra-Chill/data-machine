<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText;

use DOMElement;

interface RichTextMaterialization
{
    /**
     * @param array<int, string> $excludedTags
     * @param DOMElement|null $liftedTarget The {@see blockFragmentTarget()} whose id the block takes, left out of the content.
     */
    public function content(DOMElement $element, array $excludedTags = array(), bool $includeElement = false, ?DOMElement $liftedTarget = null): string;

    /**
     * The empty fragment target at the start of a heading or paragraph whose
     * id can become the block's own; null when the block already has one.
     */
    public function blockFragmentTarget(DOMElement $block): ?DOMElement;

    /** Inner markup for an element lowered to its own RichText value. */
    public function innerHtml(DOMElement $element, ?DOMElement $serialized = null): string;

    /** An inline element's own markup, a kept tag's rule colour restated as the text-colour format. */
    public function keptTagMarkup(DOMElement $element): string;

    public function requiresHtmlFallback(string $content): bool;

    public function hasStructuralHtml(string $content): bool;

    /** @return array<string, string> */
    public function inlineVisualDeclarations(DOMElement $element): array;

    /**
     * Drop the parent-relative declarations a format tag keeps once RichText
     * strips its class and style; its nested carrier inherits them already.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public function withoutKeptFormatTagDeclarations(DOMElement $element, array $declarations): array;

    public function contentWithoutDecorativeSvg(DOMElement $element): string;

    /**
     * @param (\Closure(DOMElement, string): string)|null $imageMarkup Adjusts each
     *        materialized image's markup, given its source svg.
     */
    public function contentWithMaterializedSvgImages(DOMElement $element, string $content, ?\Closure $imageMarkup = null): ?string;

    /**
     * When every `<button>` descendant of `$element` is inline-safe (see
     * {@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier::isInlineSafeButton()}),
     * lowers each into a RichText-legal `<mark>` carrier — the same mechanical
     * attribute carrier already used for a class-bearing span/font — instead of
     * leaving a `<button>` tag that neither RichText's format library nor the
     * engine's editability policy recognizes. Returns null when unchanged.
     */
    public function contentWithInlineSafeButtonsLowered(DOMElement $element, string $content): ?string;

    public function requiresHtmlFallbackWithoutNativeSvgImageObjects(string $content): bool;

    /** The fallback gate for content materialized from a source text element. */
    public function requiresHtmlFallbackForElement(DOMElement $element, string $content): bool;

    public function containsNativeSvgImageObject(string $content): bool;

    public function stripDecorativeSvg(string $content): string;

    /**
     * The element's markup (its own tag included when `$includeElement`) with
     * each text run an author rule paints owning that colour inline.
     */
    public function markupWithOwnedTextColors(DOMElement $element, bool $includeElement, bool $ownElementColor = false): string;

    /**
     * Restate each coloured span of a link label, in `$copy`, as the
     * text-colour format the editor saves, so its colour has a control.
     */
    public function carryLabelColors(DOMElement $label, DOMElement $copy): void;
}
