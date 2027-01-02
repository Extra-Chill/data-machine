<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ImageLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceElementVisibility;
use DOMElement;

use Closure;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DisclosureControlPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutParticipation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ScrollStripPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDisclosureState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\TabTriggerPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;

final class PatternContext
{
    /**
     * @param PatternTreeConverter|null $recursiveConverter
     * @param NavigationPatternContext|null $navigationContext
     * @param MediaPatternContext|null $mediaContext
     * @param ColumnsPatternContext|null $columnsContext
     * @param MarkupPatternContext|null $markupContext
     * @param ButtonPatternContext|null $buttonContext
     * @param QuotePatternContext|null $quoteContext
     * @param CodeWindowPatternContext|null $codeWindowContext
     * @param LogoPatternContext|null $logoContext
     * @param ImageLowering|null $images
     * @param Closure(DOMElement): string|null $richTextContent
     * @param TabTriggerPresentation|null $tabTriggers
     */
    public function __construct(
        private readonly ElementPresentationResolver $presentation,
        private readonly ?PatternTreeConverter $recursiveConverter = null,
        private readonly ?NavigationPatternContext $navigationContext = null,
        private readonly ?MediaPatternContext $mediaContext = null,
        private readonly ?ColumnsPatternContext $columnsContext = null,
        private readonly ?MarkupPatternContext $markupContext = null,
        private readonly ?ButtonPatternContext $buttonContext = null,
        private readonly ?QuotePatternContext $quoteContext = null,
        private readonly ?CodeWindowPatternContext $codeWindowContext = null,
        private readonly ?LogoPatternContext $logoContext = null,
        private readonly ?ImageLowering $images = null,
        private readonly ?SourceElementVisibility $visibility = null,
        private readonly ?DisclosureControlPresentation $disclosure = null,
        private readonly ?StyleResolver $styles = null,
        private readonly ?HtmlTransformerSession $session = null,
        private readonly ?Closure $richTextContent = null,
        private readonly ?TabTriggerPresentation $tabTriggers = null
    ) {
    }

    /**
     * The core/tab-list `$attributes` with the source tab triggers' look, which
     * its bare buttons lose, and the wrapping of their `$row`. `$activeIndex`
     * is the trigger selected at rest.
     *
     * @param array<string, mixed> $attributes
     * @param list<DOMElement> $triggers
     * @return array<string, mixed>
     */
    public function withTabTriggerLook(array $attributes, array $triggers, int $activeIndex, DOMElement $row): array
    {
        return $this->tabTriggers?->withTabListLook($attributes, $triggers, $activeIndex, $row) ?? $attributes;
    }

    /** Whether author CSS makes the element a flex or grid container at some width. */
    public function mayLayOutChildren(DOMElement $element): bool
    {
        $display = $this->styles?->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'display' ))['display'] ?? array();

        return array() !== preg_grep('/\b(?:flex|grid)\b/i', $display);
    }

    /** Class giving a tab panel its source hides at rest the display of the panel it shows. */
    public function tabPanelShownClass(DOMElement $panel, DOMElement $shown): string
    {
        return $this->tabTriggers?->shownPanelClass($panel, $shown) ?? '';
    }

    /**
     * Marker for an accordion trigger whose presentation core cannot save.
     *
     * core/accordion-heading saves a bare `<button>`, so a source trigger's box —
     * most visibly the vertical padding that sets every row's height — has
     * nowhere to live on the block. The owning transformer registers the
     * resolved presentation and returns an opaque marker class for the heading
     * to carry, plus any source-proved SVG icon the theme renders into core's
     * icon slot, and `left` as iconPosition when the source renders that icon
     * before the label.
     *
     * @return array{className: string, iconSvg: string, iconPosition: string, iconElements: list<DOMElement>, lostIcons: list<DOMElement>, drawings: list<DOMElement>, drawsOwnIcon: bool}
     */
    public function accordionToggle(DOMElement $control, ?DOMElement $row = null): array
    {
        return $this->disclosure?->accordionToggle($control, $row) ?? array('className' => '', 'iconSvg' => '', 'iconPosition' => '', 'iconElements' => array(), 'lostIcons' => array(), 'drawings' => array(), 'drawsOwnIcon' => false);
    }

    /** @return list<array{element: DOMElement, markup: string}> {@see DisclosureControlPresentation::replacedIconImages()} */
    public function replacedIconImages(DOMElement $control): array
    {
        return $this->disclosure?->replacedIconImages($control) ?? array();
    }

    /** An SVG of an accordion's label as the image that label can hold, or null when it cannot. */
    public function labelDrawingMarkup(DOMElement $svg): ?string
    {
        return $this->disclosure?->drawingMarkup($svg);
    }

    /**
     * The source item's resolved padding and border declarations, which
     * core/accordion-item carries as its own style attributes.
     *
     * @return array<string, string>
     */
    public function accordionItemBox(DOMElement $item): array
    {
        return $this->disclosure?->accordionItemBox($item) ?? array();
    }

    /**
     * Preserve source control typography when core renders it as a heading.
     *
     * @return array<string, mixed>
     */
    public function accordionHeadingTypography(DOMElement $control): array
    {
        if ( null === $this->styles ) {
            return array();
        }
        $styles = $this->styles;
        $read = static function (DOMElement $control) use ($styles): array {
            $declarations = array();
            foreach ( array('font-family', 'font-size', 'font-weight', 'line-height', 'font-style', 'letter-spacing', 'text-transform') as $property ) {
                $value = $styles->typography()->authoredInheritedPropertyWinner($control, $property);
                if ( '' !== $value ) {
                    $declarations[$property] = $value;
                }
            }

            return $declarations;
        };
        // The heading keeps one type for both states, so it takes the closed
        // one; the toggle restates what the open state changes.
        $declarations = ( null !== SourceDisclosureState::details($control) && $styles->readsOpenAttribute() ? SourceDisclosureState::read($control, false, $read) : null ) ?? $read($control);
        $mapped = $this->styles->styleAttributeMapper()->map($declarations);

        return $mapped['style'] ?? array();
    }

    /**
     * Marker for a disclosure toggle whose presentation core cannot save.
     *
     * core/details renders its own bare `<summary>`, so a source toggle's box —
     * its paint, radius, and typography — has nowhere to live on the block. The
     * owning transformer registers the resolved presentation and returns an
     * opaque marker class for the details block to carry.
     *
     * @param DOMElement|null $header The source element the summary replaces, when it wraps the toggle.
     */
    public function disclosureSummaryMarker(DOMElement $summary, ?DOMElement $header = null, bool $panelFirst = false): string
    {
        return $this->disclosure?->disclosureSummaryMarker($summary, $header, $panelFirst) ?? '';
    }

    /**
     * @param array<int, string> $excludedGeometryProperties
     * @return array<string, mixed>
     */
    public function presentationAttributes(DOMElement $element, array $excludedGeometryProperties = array()): array
    {
        return $this->presentation->presentationAttributes($element, $excludedGeometryProperties);
    }

    public function richTextContent(DOMElement $element): string
    {
        return null === $this->richTextContent ? SourceDom::innerHtml($element) : ($this->richTextContent)($element);
    }

    public function recursiveConverter(): ?PatternTreeConverter { return $this->recursiveConverter; }
    public function navigationContext(): ?NavigationPatternContext { return $this->navigationContext; }
    public function mediaContext(): ?MediaPatternContext { return $this->mediaContext; }
    public function columnsContext(): ?ColumnsPatternContext { return $this->columnsContext; }
    public function markupContext(): ?MarkupPatternContext { return $this->markupContext; }
    public function buttonContext(): ?ButtonPatternContext { return $this->buttonContext; }
    public function quoteContext(): ?QuotePatternContext { return $this->quoteContext; }
    public function codeWindowContext(): ?CodeWindowPatternContext { return $this->codeWindowContext; }
    public function logoContext(): ?LogoPatternContext { return $this->logoContext; }
    public function images(): ?ImageLowering { return $this->images; }

    /**
     * Presentation of a slideshow whose source is a horizontally scrolling row.
     *
     * @param list<DOMElement> $images
     * @param list<array<string, mixed>> $converted
     * @return array{gallery: array<string, mixed>, images: list<array<string, mixed>>}|null
     */
    public function scrollStrip(DOMElement $root, array $images, array $converted): ?array
    {
        return null === $this->styles || null === $this->session ? null
            : (new ScrollStripPresentation($this->styles, $this->session->layoutGeometryState()))->resolve($root, $images, $converted);
    }

    /** @return (callable(DOMElement, DOMElement): bool)|null */
    public function scrollTest(): ?callable
    {
        return null === $this->styles ? null : ScrollStripPresentation::scrollTest($this->styles);
    }

    public function sourceElementStartsHidden(DOMElement $element): bool
    {
        if ( null !== $this->visibility ) {
            return $element->hasAttribute('hidden')
                || SourceDom::isAriaHidden($element)
                || $this->visibility->startsHidden($element);
        }

        return $element->hasAttribute('hidden')
            || SourceDom::isAriaHidden($element)
            || CssValueInspector::hidesBox(SourceDeclarations::inline($element));
    }

    /**
     * Whether the capture painted the panel at every viewport where it painted
     * the panel's control. False without box evidence, and false when any box
     * between the panel and their shared root has no area, because a collapsed
     * wrapper clips a panel that keeps its own height.
     */
    public function renderedWithControl(DOMElement $panel, DOMElement $control, DOMElement $root): bool
    {
        $evidence = $this->session?->boxTreeWrapperEvidence();
        if ( null === $evidence || $this->sourceElementStartsHidden($panel) ) {
            return false;
        }
        $viewports = array_column($evidence->renderedBoxes($control) ?? array(), 'viewport');
        if ( array() === $viewports ) {
            return false;
        }
        for ( $box = $panel; $box instanceof DOMElement && ! $box->isSameNode($root); $box = $box->parentNode ) {
            if ( array() !== array_diff($viewports, array_column($evidence->renderedBoxes($box) ?? array(), 'viewport')) ) {
                return false;
            }
        }

        return true;
    }

    /** The source box is clipped to nothing, as a screen-reader-only label is. */
    public function sourceElementVisuallyClipped(DOMElement $element): bool
    {
        return $this->styles?->hiddenState()->isVisuallyClippedBox($element) ?? false;
    }

    /** @return array<string, mixed> Resolved anchor paint mapped to native color supports. */
    public function socialAnchorColors(DOMElement $element): array
    {
        if ( null === $this->styles ) {
            return array();
        }
        $declarations = $this->styles->resolvedPresentationDeclarations($element);
        if ( '' === trim($declarations['color'] ?? '') ) {
            $declarations['color'] = $this->styles->typography()->authoredInheritedPropertyWinner($element, 'color');
        }
        $declarations['color'] = trim((string) preg_replace('/\s*!important\s*$/i', '', $declarations['color']));
        $mapped = (new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleAttributeMapper())->map(
            array_intersect_key($declarations, array_flip(array('color', 'background', 'background-color'))),
            fn (string $value): string => $this->styles->customProperties->resolve($value, $element)
        );
        return array_merge($mapped['attrs'] ?? array(), array('style' => $mapped['style'] ?? array()));
    }

    /** How the source element takes part in its parent's formatting context. */
    public function layoutParticipation(DOMElement $element): ?LayoutParticipation
    {
        return null === $this->styles ? null : LayoutParticipation::resolve($element, $this->styles);
    }

    /** @return array<string, string> Resolved source CSS for social row layout and sizing. */
    public function socialPresentationDeclarations(DOMElement $element): array
    {
        return $this->styles?->resolvedPresentationDeclarations($element) ?? array();
    }

    /** Whether a media query changes the element's width or height, itself or through a custom property. */
    public function hasConditionalSize(DOMElement $element): bool
    {
        $properties = array('width', 'height', 'max-width', 'max-height');
        $conditional = $this->styles?->conditionalStyle();
        return null !== $conditional && (array() !== $conditional->conditionalAuthorDeclaredPropertyValues($element, $properties)
            || $conditional->readsConditionalCustomProperty($element, $properties));
    }

    public function spacerHeightDeclaration(DOMElement $element): string
    {
        return $this->presentation->structuralPresentationDeclarations($element)['height']
            ?? SourceDeclarations::inline($element)['height']
            ?? '';
    }

    /** @return array<string, list<string>> */
    public function spacerAuthoredValues(DOMElement $element): array
    {
        return $this->styles?->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, null)
            ?? array_map(static fn (string $value): array => array( $value ), SourceDeclarations::inline($element));
    }

    public function spacerHasGeneratedContentOrState(DOMElement $element): bool
    {
        if ( null === $this->session ) {
            return false;
        }
        $sourceStyles = $this->session->sourceStyleResolutionState();
        if ( array() !== $sourceStyles->matchingRevealStateRules($element) ) {
            return true;
        }
        foreach ( $sourceStyles->pseudoElementRules() as $rule ) {
            if ( $sourceStyles->matches($element, $rule['selector']) ) {
                return true;
            }
        }
        foreach ( $this->session->authorStyleRuleCandidates($element) as $rule ) {
            $parsed = $rule['parsed'];
            if ( isset($parsed['pseudo_state_suffix_span'])
                && $sourceStyles->selectorMatchCache->matches($element, $rule['selector'], $parsed, true)['matches']
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the author styles paint an icon on the element or inside it: an
     * image file, or an icon font's private-use glyph in generated content.
     */
    public function paintsCssIcon(DOMElement $element): bool
    {
        if ( null === $this->styles ) {
            return false;
        }
        foreach ( array( $element, ...$element->getElementsByTagName('*') ) as $box ) {
            $layers = array( $this->styles->resolvedPresentationDeclarations($box) );
            foreach ( array( 'before', 'after' ) as $pseudo ) {
                $layers[] = $this->styles->pseudoElementDeclarations($box, $pseudo);
            }
            foreach ( $layers as $declarations ) {
                foreach ( array( 'background', 'background-image', 'mask', 'mask-image', '-webkit-mask', '-webkit-mask-image', 'content' ) as $property ) {
                    $value = $this->styles->customProperties->resolve($declarations[$property] ?? '', $box);
                    if ( 1 === preg_match('/url\(/i', $value)
                        || ('content' === $property && 1 === preg_match('/[\x{E000}-\x{F8FF}]|\\\\0{0,2}(?:e[0-9a-f]|f[0-8])[0-9a-f]{2}(?![0-9a-f])/iu', $value)) ) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    public function authoredIconColor(DOMElement $element): string
    {
        return $this->styles?->typography()->authoredInheritedPropertyWinner($element, 'color') ?? '';
    }

    /** An SVG paint or colour the source styles resolve to, inheritance included; empty when unset. */
    public function svgPaint(DOMElement $element, string $property): string
    {
        return $this->styles?->resolvedInheritedSvgPaintValue($element, $property) ?? '';
    }

    /** @return array<string, mixed> Materialized metadata for an asset URL (mime_type, path, glyph_color, ...). */
    public function assetMetadata(string $url): array
    {
        return $this->session?->assetMaterializationState()->metadataForUrl($url) ?? array();
    }

    /**
     * Report that an icon glyph's colour was lost because the host image
     * decoder cannot read its format (for example AVIF without libavif).
     */
    public function glyphColorUndecodable(string $mimeType, string $src): void
    {
        if ( null !== $this->session ) {
            $this->session->transformationEvidenceState()->recordGlyphColorUndecodable($mimeType, $src, $this->session->sourcePath());
        }
    }

    /**
     * Rendered colour capture recorded on a glyph element as
     * `data-blocks-engine-capture-glyph-color` (lowercase `#rrggbb`), or empty when there is none.
     */
    public function capturedGlyphColor(DOMElement $glyph): string
    {
        return $this->session?->capturedGlyphColor($glyph) ?? '';
    }
}
