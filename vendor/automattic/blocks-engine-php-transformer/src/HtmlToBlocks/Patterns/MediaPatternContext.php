<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ImageDimensionResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SiblingOverlay;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ImageUrlResolver;
use DOMElement;

final class MediaPatternContext
{
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly ImageUrlResolver $imageUrls,
        private readonly ImageDimensionResolver $imageDimensions,
        private readonly HtmlTransformerSession $session
    ) {
    }

    public function coverStyle(DOMElement $element): string { return $this->styleResolver->coverPresentationStyle($element); }
    /** Pattern gates need class-owned facts too, not only declarations materialized inline. */
    public function fullSourceStyle(DOMElement $element): string
    {
        $style = '';
        foreach ($this->styleResolver->resolvedPresentationDeclarations($element) as $property => $value) {
            $style .= $property . ':' . $value . ';';
        }
        return $style;
    }
    public function resolveImageUrl(string $url): string { return $this->imageUrls->resolvedAssetUrl($url); }
    /** @param array<int, string> $excludedGeometryProperties
     * @return array<string, mixed>
     */
    public function mediaTextAttributes(DOMElement $element, array $excludedGeometryProperties = array()): array
    {
        return array_merge(
            $this->styleResolver->mediaTextPresentation()->mediaTextPresentationAttributes($element, $excludedGeometryProperties),
            array( 'mediaTextImageMarker' => '' === $this->session->authorStyleAnalysis()->combinedCss()
                ? ''
                : $this->session->authorSelectorProjectionState()->ensureMediaTextImageMarker($element->getNodePath() ?? '') )
        );
    }
    /** Media-text cannot retain authored grid gutters or conditional tracks. */
    public function hasSourceOwnedGridGeometry(DOMElement $element): bool
    {
        $values = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array('display', 'grid-template-columns', 'gap', 'column-gap', 'row-gap'));
        $isGrid = isset($values['grid-template-columns'])
            || array() !== array_intersect(array('grid', 'inline-grid'), $values['display'] ?? array());
        if (! $isGrid) {
            return false;
        }
        // Leave breakpoint ownership with the source stylesheet rather than
        // substituting core/media-text's fixed 600px stacking rule.
        if (array() === $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($element, array('grid-template-columns' => 'none'))) {
            return true;
        }
        foreach (array('gap', 'column-gap', 'row-gap') as $property) {
            foreach ($values[$property] ?? array() as $value) {
                if (! in_array(strtolower(trim($value)), array('0', '0px', 'normal'), true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a rule that pads the element finds it by its parent, its siblings
     * or nothing but its place, so it misses the element inside another box.
     */
    public function paddingDependsOnParent(DOMElement $element): bool
    {
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule) {
            $pads = false;
            foreach ($rule['declarations'] ?? array() as $property => $value) {
                $pads = $pads || (str_starts_with((string) $property, 'padding') && CssValueInspector::isNonZero(CssValueInspector::withoutImportant((string) $value)));
            }
            if (! $pads) {
                continue;
            }
            $selector = CssSelectorMatcher::parse((string) ($rule['selector'] ?? ''));
            if (! CssSelectorMatcher::dependsOnlyOnAncestors($selector)
                || '>' === ($selector['combinators'][count($selector['combinators']) - 1] ?? '')
                || array() === CssSelectorMatcher::requiredTokens($selector['compounds'][count($selector['compounds']) - 1])) {
                return true;
            }
        }
        return false;
    }

    /** Whether the source lays one child over the other at some viewport (a caption on a picture). */
    public function overlaysSiblings(DOMElement $parent, DOMElement $first, DOMElement $second): bool
    {
        return (new SiblingOverlay($this->styleResolver))->existsAtAnyViewport($parent, $first, $second);
    }
    public function mediaTextStyle(DOMElement $element): string { return $this->styleResolver->mediaTextPresentation()->mediaTextPresentationStyle($element); }
    /**
     * Whether a media/container-conditional rule varies the element's
     * `$property`: min-height, or height for a cover sized by a fixed height.
     */
    public function hasConditionalMinHeight(DOMElement $element, string $property = 'min-height'): bool { return array() === $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($element, array( $property => '0' )); }
    /** Whether the source declares no `min-height` for the box at any viewport, however else it is sized. */
    public function isSizedWithoutMinHeight(DOMElement $element): bool { return ! isset($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'min-height' ))['min-height']); }
    /** @return array<string, string> */
    public function presentationDeclarations(DOMElement $element): array { return $this->styleResolver->resolvedPresentationDeclarations($element); }
    /**
     * Presentation declarations plus the paint the block-support stream leaves
     * out (`opacity`, filters, blend modes), custom properties resolved.
     *
     * @return array<string, string>
     */
    public function paintDeclarations(DOMElement $element): array { return $this->styleResolver->resolvedSourceStateDeclarations($element); }
    public function documentRootFontSize(DOMElement $element): ?float { return $this->styleResolver->typography()->documentRootFontSize($element); }
    /** @return array{width: ?float, height: ?float} */
    public function imageFixedPixelSize(DOMElement $image): array { return $this->imageDimensions->fixedPixelSize($image); }
}
