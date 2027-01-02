<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use DOMElement;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgMaterializer;

/**
 * Presentation for disclosure controls core saves without a box of its own.
 *
 * core/details renders `<summary>` with no attributes and core/accordion-heading
 * saves its own `<button>` with a fixed class, so in both cases the source
 * control's classes are dropped and every author rule addressing them is left
 * with nothing to match. The control's resolved box therefore has to be restated
 * as CSS keyed on a marker the block carries — adding attributes to the trigger
 * would diverge from core's save shape and invalidate the block.
 *
 * This lived in HtmlCompilation, which is where presentation resolution ends up
 * by default rather than by design. It depends on nothing from the compilation
 * itself: a style resolver to read the source with, the generated support
 * stylesheet to register the result on, and the SVG materializer that
 * serializes a disclosure icon.
 */
final class DisclosureControlPresentation
{
    /** Starts the class a core/details carries for the CSS of the control its summary replaces. */
    public const SUMMARY_MARKER_PREFIX = 'blocks-engine-disclosure-summary-';
    /** A core/details made from another control: the author's `details` and `summary` rules are not for it. */
    public const MADE_DETAILS_CLASS = 'blocks-engine-made-details';

    public const SUMMARY_CONTENT_CARRIER_CLASS = 'blocks-engine-summary-content-carrier';

    /** Text that is only whitespace or a disclosure glyph is not label text. */
    private const GLYPH_PATTERN = '/^[\s+−–—×✕⌄⌃›‹❯❮]*$/u';

    public function __construct(
        private readonly StyleResolver $styles,
        private readonly GeneratedSupportStylesheetState $support,
        private readonly SvgMaterializer $svg
    ) {
    }

    /**
     * Marker for an accordion trigger whose box core/accordion cannot save.
     *
     * core/accordion-heading saves its own `<button>` with a fixed class and no
     * others, so the source trigger's classes are dropped and every author rule
     * addressing them is left with nothing to match. A trigger that stated its
     * own vertical padding collapses onto the destination theme's defaults and
     * every row in the accordion loses that height.
     *
     * Delivered as CSS keyed on a marker the heading carries, not as markup:
     * adding attributes to the toggle would diverge from core's save shape and
     * invalidate the block.
     *
     * A source-proved vector icon is returned alongside the marker. The heading
     * carries it as block metadata so the theme renders the actual SVG into
     * core's icon slot; its saved markup stays core's exact shape.
     *
     * `$row` is the source header row that holds the label and, at its inline
     * end, the source icon when the control itself does not contain one — an
     * item-level control whose title is a bare heading beside its icon. The
     * icon is carried from it, and the row's gap travels with the icon so the
     * label wraps where it did in the source.
     *
     * `iconPosition` is `left` when the source renders its toggle icon before
     * the label, and empty otherwise (core's default, the inline end).
     *
     * `iconElements` are the control's elements that core's icon slot now
     * paints; the label must not hold them as well.
     *
     * `lostIcons` are the label's SVGs that nothing in the block shows.
     *
     * `drawings` are the label's graphics that are no indicator, such as a
     * product picture. The label keeps them.
     *
     * `drawsOwnIcon` is set when the toggle needs no icon slot of core's: its
     * label draws the indicator, or its own `::before`/`::after` do.
     *
     * @return array{className: string, iconSvg: string, iconPosition: string, iconElements: list<DOMElement>, lostIcons: list<DOMElement>, drawings: list<DOMElement>, drawsOwnIcon: bool}
     */
    public function accordionToggle(DOMElement $control, ?DOMElement $row = null): array
    {
        $toggle = $this->disclosureControlPresentation($control, 'blocks-engine-accordion-toggle-', $row);
        $toggle['iconPosition'] = $this->accordionIconPosition($control, $row, $toggle['iconElements'][0] ?? null, $toggle['drawings']);
        $drawsOwnIcon = $toggle['generatedIcon'] || ( array() === $toggle['iconElements'] && '' === $toggle['iconSvg'] && $this->labelDrawsIcon($control) );
        unset($toggle['generatedIcon']);

        return $toggle + array('drawsOwnIcon' => $drawsOwnIcon);
    }

    /**
     * The icons of a summary that its open state replaces, as images: the
     * editor keeps an image when the title is edited, and drops inline SVG.
     *
     * @return list<array{element: DOMElement, markup: string}>
     */
    public function replacedIconImages(DOMElement $control): array
    {
        $svgs = SvgDisclosureIndicator::svgs($control);
        $images = array();
        foreach ( ( new SvgDisclosureIndicator($this->styles, $this->svg) )->replacedIcons($control) as $icon ) {
            $markup = (string) $this->drawingMarkup($svgs[ $icon['index'] ]);
            if ( '' !== $markup ) {
                $images[] = array('element' => $svgs[ $icon['index'] ], 'markup' => $markup);
            }
        }

        return $images;
    }

    /** A drawing as the image the label's rich text can hold, or null when it cannot. */
    public function drawingMarkup(DOMElement $svg): ?string
    {
        $markup = $this->svg->inlineSvgRichTextImageMarkup($svg, false);

        return '' === $markup ? null : $markup;
    }

    /**
     * Whether an empty element of the label draws a generated box, such as an
     * icon font glyph. It stays in the label, so core's own icon would be a
     * second one. A source that swaps two icons only below a breakpoint is
     * the usual case: core's one slot cannot show either at every width.
     */
    private function labelDrawsIcon(DOMElement $control): bool
    {
        foreach ( $control->getElementsByTagName('*') as $element ) {
            if ( '' === trim($element->textContent) && null === $element->firstElementChild && $this->styles->generatesPseudoElementBox($element) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which side of the label the source toggle renders its icon on.
     *
     * The icon is the element core's slot paints, else the first rendered SVG,
     * `aria-hidden` element or `icon` classed element in the control (or else
     * its header row) that holds no label text. Its visual order against the label is resolved where the
     * two branch apart: a flex row orders them by `order` and DOM position,
     * reversed by `row-reverse`; inline content orders them by DOM position.
     * Returns `left` only when the icon is proven to precede the label.
     *
     * @param list<DOMElement> $drawings Graphics of the label that are no icon.
     */
    private function accordionIconPosition(DOMElement $control, ?DOMElement $row, ?DOMElement $painted, array $drawings): string
    {
        $glyph = self::GLYPH_PATTERN;
        foreach ( array( $control, $row ) as $scope ) {
            if ( ! $scope instanceof DOMElement ) {
                continue;
            }
            $label = null;
            $xpath = new \DOMXPath($scope->ownerDocument ?? new \DOMDocument());
            foreach ( $xpath->query('.//text()', $scope) ?: array() as $text ) {
                if ( 1 === preg_match($glyph, (string) $text->textContent) ) {
                    continue;
                }
                $hidden = false;
                for ( $node = $text->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
                    $hidden = $hidden || 'true' === $node->getAttribute('aria-hidden') || in_array(strtolower($node->tagName), array( 'svg', 'script', 'style', 'template' ), true);
                    if ( $node->isSameNode($scope) ) {
                        break;
                    }
                }
                if ( ! $hidden ) {
                    $label = $text;
                    break;
                }
            }
            if ( null === $label ) {
                return '';
            }
            $icon = null !== $painted && self::nodeContains($scope, $painted) ? $painted : null;
            foreach ( null === $icon ? $scope->getElementsByTagName('*') : array() as $candidate ) {
                if ( ! $candidate instanceof DOMElement
                    || self::nodeContains($candidate, $label)
                    || array() !== array_filter($drawings, static fn (DOMElement $drawing): bool => $candidate->isSameNode($drawing) || self::nodeContains($candidate, $drawing))
                    || 1 !== preg_match($glyph, $candidate->textContent)
                    || CssValueInspector::hidesBox($this->styles->resolvedPresentationDeclarations($candidate))
                ) {
                    continue;
                }
                if ( 'svg' === strtolower($candidate->tagName)
                    || 'true' === $candidate->getAttribute('aria-hidden')
                    || 1 === preg_match('/(?:^|[\s_-])icon(?:$|[\s_-])/i', $candidate->getAttribute('class'))
                ) {
                    $icon = $candidate;
                    break;
                }
            }
            if ( null === $icon ) {
                continue;
            }
            $iconBranch = $icon;
            while ( $iconBranch->parentNode instanceof DOMElement && ! self::nodeContains($iconBranch->parentNode, $label) ) {
                $iconBranch = $iconBranch->parentNode;
            }
            $branchRoot = $iconBranch->parentNode;
            if ( ! $branchRoot instanceof DOMElement ) {
                return '';
            }
            $labelBranch = $label;
            while ( $labelBranch->parentNode instanceof DOMElement && ! $labelBranch->parentNode->isSameNode($branchRoot) ) {
                $labelBranch = $labelBranch->parentNode;
            }
            $iconFirstInDom = false;
            for ( $node = $iconBranch->nextSibling; null !== $node; $node = $node->nextSibling ) {
                $iconFirstInDom = $iconFirstInDom || $node->isSameNode($labelBranch);
            }
            $declarations = $this->styles->resolvedPresentationDeclarations($branchRoot);
            $display = CssValueInspector::declared($declarations, 'display');
            if ( in_array($display, array( 'flex', 'inline-flex' ), true) ) {
                $direction = CssValueInspector::declared($declarations, 'flex-direction');
                if ( ! in_array($direction, array( '', 'row', 'row-reverse' ), true) ) {
                    return '';
                }
                $order = fn (\DOMNode $node): int => $node instanceof DOMElement
                    ? (int) CssValueInspector::declared($this->styles->resolvedPresentationDeclarations($node), 'order')
                    : 0;
                $iconOrder = $order($iconBranch);
                $labelOrder = $order($labelBranch);
                $iconFirst = $iconOrder === $labelOrder ? $iconFirstInDom : $iconOrder < $labelOrder;

                return $iconFirst !== ( 'row-reverse' === $direction ) ? 'left' : '';
            }
            // Outside a flex row, only inline-level siblings sit side by side.
            foreach ( array( $iconBranch, $labelBranch ) as $branch ) {
                if ( ! $branch instanceof DOMElement ) {
                    continue;
                }
                $branchDisplay = CssValueInspector::declared($this->styles->resolvedPresentationDeclarations($branch), 'display');
                $inline = '' === $branchDisplay
                    ? in_array(strtolower($branch->tagName), array( 'span', 'svg', 'i', 'img', 'b', 'strong', 'em', 'small', 'a' ), true)
                    : in_array($branchDisplay, array( 'inline', 'inline-block', 'inline-flex', 'inline-grid' ), true);
                if ( ! $inline ) {
                    return '';
                }
            }

            return $iconFirstInDom ? 'left' : '';
        }

        return '';
    }

    private static function nodeContains(\DOMNode $ancestor, \DOMNode $node): bool
    {
        for ( $current = $node->parentNode; null !== $current; $current = $current->parentNode ) {
            if ( $current->isSameNode($ancestor) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The source item's own box — padding and border — as core/accordion-item
     * style attributes.
     *
     * The item's source classes still travel, but the rules that box it often
     * address it through the list structure core/accordion replaces, so the
     * resolved, unconditional box is stated on the block itself. A family the
     * source conditions per viewport is left to the source cascade: an inline
     * reference-viewport value would outrank the author's responsive rule. So
     * is a family the open state changes, which must follow each click.
     *
     * @return array<string, string>
     */
    public function accordionItemBox(DOMElement $item): array
    {
        $declarations = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations($this->styles->resolvedPresentationDeclarations($item));
        $stateful = $this->statefulBoxFamilies($item, $declarations);
        $box = array();
        foreach ( $declarations as $property => $value ) {
            if ( ! preg_match('/^(padding|border)(?:-(?:top|right|bottom|left))?(?:-(?:width|style|color))?$/', $property, $family) || in_array($family[1], $stateful, true) ) {
                continue;
            }
            if ( array() !== $this->styles->conditionalStyle()->declaredPresentation($item, $property)->conditional() ) {
                continue;
            }
            $box[$property] = $this->styles->customProperties->resolve($value, $item);
        }

        return $box + $this->dividerBorders($item, $box);
    }

    /**
     * Hairlines the source draws as an empty painted element at an item's edge,
     * as the item's borders: the item block saves only a heading and a panel.
     * An item with a border or padding of its own on that edge is left alone,
     * because its border would not lie where the line does.
     *
     * @param array<string, string> $box The item's own box.
     * @return array<string, string>
     */
    private function dividerBorders(DOMElement $item, array $box): array
    {
        if ( preg_grep('/^border/', array_keys($box)) ) {
            return array();
        }
        $borders = array();
        foreach ( array('top' => $item->firstElementChild, 'bottom' => $item->lastElementChild) as $side => $line ) {
            if ( null === $line || CssValueInspector::isNonZero($box[ 'padding-' . $side ] ?? $box['padding'] ?? '')
                || '' !== trim($line->textContent) || null !== $line->firstElementChild || ! in_array(strtolower($line->tagName), array('div', 'span', 'hr'), true)
                || $this->styles->generatesPseudoElementBox($line) ) {
                continue;
            }
            $drawn = array_map(
                fn (string $value): string => CssValueInspector::carriableDeclarationValue($this->styles->customProperties->resolve($value, $line)),
                $this->styles->authorViewport->atViewport($line, array('display', 'visibility', 'position', 'width', 'height', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'border', 'border-width', 'opacity', 'background', 'background-color', 'background-image'), StyleResolver::DESKTOP_REFERENCE_WIDTH)
            );
            $color = $drawn['background-color'] ?? $drawn['background'] ?? '';
            if ( CssValueInspector::hidesBox($drawn) || ( 'div' !== strtolower($line->tagName) && 'block' !== ( $drawn['display'] ?? '' ) )
                || ! in_array($drawn['position'] ?? 'static', array('static', 'relative'), true)
                || ! in_array($drawn['width'] ?? 'auto', array('auto', '100%'), true)
                || 1 !== preg_match('/^[1-4](?:\.\d+)?px$/', $drawn['height'] ?? '')
                || 1.0 !== (float) ( $drawn['opacity'] ?? '1' )
                || preg_match('/url\(|gradient\(|\s(?![^(]*\))/', $color) || ! CssValueInspector::backgroundPaints($color) || isset($drawn['background-image'])
                || array_filter(array_intersect_key($drawn, array_flip(array('margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'border', 'border-width'))), CssValueInspector::isNonZero(...)) ) {
                continue;
            }
            $borders += array('border-' . $side . '-width' => $drawn['height'], 'border-' . $side . '-style' => 'solid', 'border-' . $side . '-color' => $color);
        }

        return $borders;
    }

    /**
     * The families of a `<details>` box that differ between its two states.
     *
     * @param array<string, string> $captured The captured state's declarations.
     * @return list<string>
     */
    private function statefulBoxFamilies(DOMElement $item, array $captured): array
    {
        if ( 'details' !== strtolower($item->tagName) || ! $this->styles->readsOpenAttribute() ) {
            return array();
        }
        $other = SourceDisclosureState::read($item, ! $item->hasAttribute('open'), fn (DOMElement $toggled): array => $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations($this->styles->resolvedPresentationDeclarations($toggled))) ?? $captured;

        return array_values(array_filter(array('padding', 'border'), static function (string $family) use ($captured, $other): bool {
            $sides = static fn (array $declarations): array => array_filter($declarations, static fn (string $property): bool => str_starts_with($property, $family), ARRAY_FILTER_USE_KEY);

            return $sides($captured) != $sides($other);
        }));
    }

    /**
     * Marker for a disclosure toggle whose box core/details cannot save.
     *
     * core/details renders `<summary>` with no attributes, so a source toggle's
     * own classes are dropped and every author rule addressing them is left with
     * nothing to match — an overlay menu button loses its paint, its radius and
     * its label typography, and drops to the destination theme's defaults.
     *
     * Delivered as CSS keyed on a marker the details block carries, not as
     * markup: adding attributes to `<summary>` would diverge from core's save
     * shape and invalidate the block.
     *
     * @param DOMElement|null $header     The source element the summary replaces, when it wraps the control.
     * @param bool            $panelFirst Whether the source shows the panel before the control.
     */
    public function disclosureSummaryMarker(DOMElement $summary, ?DOMElement $header = null, bool $panelFirst = false): string
    {
        $className = $this->disclosureControlPresentation($summary, self::SUMMARY_MARKER_PREFIX, $header, $panelFirst)['className'];

        return 'summary' !== strtolower($summary->tagName) && ($this->styles->authorNamesType('details') || $this->styles->authorNamesType('summary'))
            ? trim($className . ' ' . self::MADE_DETAILS_CLASS)
            : $className;
    }

    /**
     * Register a core-owned control's presentation and return its marker.
     *
     * The unconditional box is resolved once. `display` is additionally stated
     * per viewport whenever the source conditions it, because a control hidden
     * by a responsive utility states its visibility only inside a media
     * condition — flattening that to the reference viewport's value would show
     * a small-screen control on every screen.
     *
     * @return array{className: string, iconSvg: string, iconElements: list<DOMElement>, lostIcons: list<DOMElement>, drawings: list<DOMElement>, generatedIcon: bool}
     */
    private function disclosureControlPresentation(DOMElement $control, string $prefix, ?DOMElement $row = null, bool $panelFirst = false): array
    {
        $conditionalDisplay = $this->styles->conditionalStyle()->conditionalDisplayRules($control);
        $isSummary = str_starts_with($prefix, self::SUMMARY_MARKER_PREFIX);
        $isAccordionToggle = str_starts_with($prefix, 'blocks-engine-accordion-toggle-');
        $hasContentCarrier = $isSummary && $this->summaryHasContentCarrier($control);
        $css = $this->disclosureControlCarriedCss(
            $control,
            array() !== $conditionalDisplay,
            $isSummary,
            $isSummary && ! $hasContentCarrier
        );
        // A synthesized summary replaces a button-like control, not a native
        // disclosure marker. Native summary sources retain their own chrome.
        $suppressMarker = $isSummary && 'summary' !== strtolower($control->tagName);
        if ( $suppressMarker ) {
            $css = '' !== $css ? $css . ';list-style:none' : 'list-style:none';
        }
        $icon = array();
        $generated = null;
        $iconSource = null;
        $iconElements = array();
        $lostIcons = array();
        $drawings = array();
        $unpainted = false;
        $summaryHasMarker = null;
        $summaryDeclarations = null;
        $openCss = '';
        // A summary keeps the source's own icon, which shows one state only.
        $replacedIcons = $isSummary ? ( new SvgDisclosureIndicator($this->styles, $this->svg) )->replacedIcons($control) : array();
        $focusCss = $hasContentCarrier ? $this->focusedCarrierCss($control) : '';
        if ( $isAccordionToggle ) {
            $icon = $this->accordionIcon($control);
            if ( array() === $icon && $row instanceof DOMElement && ! $row->isSameNode($control) ) {
                $icon = $this->accordionIcon($row);
            }
            $iconElements = $icon['elements'] ?? array();
            $iconSource = isset($icon['image']) ? $iconElements[0] : null;
            $lostIcons = $icon['lost'] ?? array();
            $drawings = $icon['drawings'] ?? array();
            $indicator = new SvgDisclosureIndicator($this->styles, $this->svg);
            foreach ( $control->getElementsByTagName('img') as $image ) {
                if ( array() === array_filter($iconElements, static fn (DOMElement $element): bool => SourceDom::elementContains($element, $image)) && $indicator->leadsAsDrawing($image, $control) ) {
                    $drawings[] = $image;
                }
            }
            $unpainted = isset($icon['unpainted']);
            unset($icon['elements'], $icon['image'], $icon['lost'], $icon['drawings'], $icon['unpainted']);
            if ( array() === $icon && ! $unpainted && ! self::isCoreToggle($control) && ! $this->labelDrawsIcon($control) ) {
                $generated = ( new PaintedDisclosureIndicator($this->styles) )->generatedByControl($control, $row ?? $control);
            }
            $summaryDeclarations = 'summary' === strtolower($control->tagName) ? $this->styles->resolvedPresentationDeclarations($control) : null;
            if ( null !== $summaryDeclarations ) {
                $display = CssValueInspector::declared($summaryDeclarations, 'display');
                // The presentation allow-list omits list styles and box sizing.
                $authorBox = $this->styles->authorViewport->reference($control, array('list-style', 'list-style-type', 'box-sizing'));
                $authorBox = $this->styles->resolvedPresentationDeclarations($control, $authorBox);
                $summaryHasMarker = self::isSummaryListItem($display) && self::summaryHasListMarker($authorBox);
                $summaryDeclarations += $authorBox;
            }
            $css = $this->accordionToggleBoxCss($control, $row, $iconSource, $css, $summaryDeclarations);
            if ( null !== $summaryDeclarations && null !== SourceDisclosureState::details($control) && $this->styles->readsOpenAttribute() ) {
                $box = fn (DOMElement $summary): string => $this->accordionToggleBoxCss(
                    $summary, null, $iconSource,
                    $this->disclosureControlCarriedCss($summary, array() !== $conditionalDisplay),
                    $this->styles->resolvedPresentationDeclarations($summary) + $authorBox
                );
                $css = SourceDisclosureState::read($control, false, $box) ?? $css;
                $openCss = $this->openToggleCss($css, SourceDisclosureState::read($control, true, $box) ?? $css);
            }
        }
        // The carrier is label content, not a second disclosure box. In
        // particular, copying summary's UA list-item display creates a second
        // line below the native marker.
        $carrierDeclarations = $hasContentCarrier
            ? SourceDeclarations::parse($this->disclosureControlCarriedCss($control, true, true))
            : array();
        $carrierCss = $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(array_filter(
            $carrierDeclarations,
            static fn (string $property): bool => (bool) preg_match('/^(?:color|font(?:-[a-z-]+)?|letter-spacing|line-height|text-align|text-transform)$/', $property),
            ARRAY_FILTER_USE_KEY
        ));
        // Flex/button-like disclosures use the carrier as their authored
        // interactive layout. Native list-item summaries must not do so.
        $nativeSummaryDisplay = $this->styles->resolvedPresentationDeclarations($control)['display'] ?? 'list-item';
        $carrierHoldsBox = $hasContentCarrier && ! in_array($nativeSummaryDisplay, array('list-item', ''), true);
        if ( $carrierHoldsBox ) {
            $carrierCss = $this->disclosureControlCarriedCss($control, array() !== $conditionalDisplay, true, true);
            if ( $this->shrinksToContent($control) ) {
                // The carrier is a span: as a block it would fill the summary.
                $carrierCss .= ';width:fit-content';
            } elseif ( 'space-between' === CssValueInspector::declared($this->styles->resolvedPresentationDeclarations($control), 'justify-content') ) {
                // The carrier is the summary's flex item. Unless it takes the
                // free space, an indicator it generates stays beside the label.
                // Other alignments keep the label's size: an indicator that the
                // summary itself generates has to stay next to it.
                $carrierCss = 'flex-grow:1;min-width:0;' . $carrierCss;
            }
            // The carrier's parent is core's summary, a list item. The source
            // control inherited its display from the box it sat in.
            $inherited = $this->displayedAs($control->parentNode);
            $conditionalDisplay = array_map(static fn (string $display): string => 'inherit' === CssValueInspector::comparable($display) ? $inherited : $display, $conditionalDisplay);
        }
        // A native summary lowered to an accordion toggle carries its resting
        // gap (accordionToggleBoxCss); its conditioned gap travels the same way
        // its conditioned padding does, or the label wraps at the wrong width.
        $conditionalPresentation = $this->conditionalPresentation($control, $isSummary || null !== $summaryDeclarations, $carrierHoldsBox);
        $titleCss = str_starts_with($prefix, 'blocks-engine-accordion-toggle-')
            ? $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($this->disclosureSummaryLabelTypography($control)) : '';
        $controlDisplay = CssValueInspector::declared($this->styles->resolvedPresentationDeclarations($control), 'display');
        // A label the source wraps in one element beside its icon is a flex item too.
        $labelElements = array_filter(iterator_to_array($control->childNodes), static fn (\DOMNode $node): bool => ( $node instanceof DOMElement || '' !== trim($node->textContent ?? '') ) && ! in_array($node, $iconElements, true) && ! array_filter($iconElements, static fn (DOMElement $painted): bool => self::nodeContains($node, $painted)));
        $wrapsLabel = $isAccordionToggle && isset($icon['closed']) && 1 === count($labelElements) && reset($labelElements) instanceof DOMElement;
        if ( ( '' !== $titleCss || $wrapsLabel || ( null !== $summaryDeclarations && null !== $iconSource ) ) && in_array($controlDisplay, array('flex', 'inline-flex'), true) ) {
            // The retained source label was a flex item. Core's extra title
            // span must not turn it into inline text and change its wrapping,
            // nor grow and push the icon away from the label.
            $titleCss = ( '' !== $titleCss ? $titleCss . ';' : '' ) . 'display:contents';
        }
        if ( $isAccordionToggle && in_array($controlDisplay, array('grid', 'inline-grid'), true) ) {
            // A grid control places each label part and its icon in its own
            // track. Core's title span would gather the label parts into one
            // grid item, so it yields its children to the restated tracks.
            $titleCss = ( '' !== $titleCss ? $titleCss . ';' : '' ) . 'display:contents';
            $css = $this->accordionToggleGridTracksCss($control, $css);
        }
        if ( null !== $generated ) {
            $icon = array_diff_key($generated['states'], array('toggle' => true));
            [$css, $titleCss] = $this->generatedIndicatorLayout($control, $generated['owner'], $css, $titleCss, true === $summaryHasMarker, str_contains($icon['after_closed'] ?? '', 'float:right'), array() !== $conditionalDisplay);
            $css .= isset($generated['states']['toggle']) ? ';' . $generated['states']['toggle'] : '';
        }
        $wrapperBoxCss = array();
        if ( $row instanceof DOMElement ) {
            $wrapperBoxCss = $isAccordionToggle ? $this->accordionHeadingBoxCss($control, $row) : $this->summaryWrapperBoxCss($control, $row, $carrierHoldsBox);
            if ( $carrierHoldsBox && array() !== $wrapperBoxCss && 'button' === strtolower($control->tagName) ) {
                // The summary now takes the carrier's height. Browsers size a
                // button by its border box, but the carrier is a span.
                $carrierCss .= ( '' !== $carrierCss ? ';' : '' ) . 'box-sizing:border-box';
            }
        }
        if ( '' === $css && '' === $carrierCss && array() === $conditionalDisplay && array() === $conditionalPresentation && array() === $icon && array() === $wrapperBoxCss && array() === $replacedIcons && '' === $focusCss && ! $panelFirst ) {
            return array('className' => '', 'iconSvg' => '', 'iconElements' => array(), 'lostIcons' => $lostIcons, 'drawings' => $drawings, 'generatedIcon' => false);
        }

        // Core's own `+` stands in for a source indicator that cannot be painted.
        $showsSlot = ( array() !== $icon && null === $generated ) || ( $unpainted && true !== $summaryHasMarker );
        $summaryKey = null === $summaryHasMarker ? '' : ( $summaryHasMarker ? '|summary-with-marker' : '|summary-without-marker' ) . ( $showsSlot && array() === $icon ? '|core-icon' : '' );
        $marker = $prefix . substr(hash('sha256', $css . '|' . $carrierCss . '|' . serialize($conditionalDisplay) . '|' . serialize($conditionalPresentation) . '|' . $titleCss . '|' . serialize($icon) . $summaryKey . ( array() === $wrapperBoxCss ? '' : serialize($wrapperBoxCss) ) . ( '' === $openCss ? '' : '|open:' . $openCss ) . ( array() === $replacedIcons ? '' : '|icons:' . serialize($replacedIcons) ) . ( '' === $focusCss ? '' : '|focus:' . $focusCss ) . ( $panelFirst ? '|panel-first' : '' )), 0, 12);
        if ( '' !== $css ) {
            if ( str_starts_with($prefix, 'blocks-engine-accordion-toggle-') ) {
                $this->support->registerAccordionTogglePresentation($marker, $css);
            } else {
                $this->support->registerDisclosureSummaryPresentation($marker, $css, $suppressMarker);
            }
        }
        if ( '' !== $openCss ) {
            $this->support->registerAccordionToggleOpenPresentation($marker, $openCss);
        }
        if ( $panelFirst ) {
            $this->support->registerDisclosurePanelFirst($marker);
        }
        if ( '' !== $focusCss ) {
            $this->support->registerDisclosureSummaryFocus($marker, $focusCss);
        }
        if ( array() !== $replacedIcons ) {
            $this->support->registerDisclosureSummaryIcons($marker, $replacedIcons, $hasContentCarrier);
        }
        if ( '' !== $carrierCss ) {
            $this->support->registerDisclosureSummaryContentCarrierPresentation($marker, $carrierCss);
        }
        if ( array() !== $conditionalDisplay ) {
            $this->support->registerDisclosureControlConditionalDisplay($marker, $conditionalDisplay);
        }
        if ( array() !== $conditionalPresentation ) {
            $this->support->registerDisclosureControlConditionalPresentation($marker, $conditionalPresentation);
        }
        if ( array() !== $wrapperBoxCss ) {
            $this->support->registerDisclosureWrapperBox($marker, $wrapperBoxCss);
        }
        if ( '' !== $titleCss ) {
            // Core inserts a title span around the source label. Its own line
            // box otherwise inherits the larger trigger font and makes rows
            // taller even when the nested source label remains styled correctly.
            $this->support->registerAccordionTitlePresentation($marker, $titleCss);
        }
        if ( array() !== $icon ) {
            $this->support->registerAccordionIconPresentation($marker, array_diff_key($icon, array('svg' => true)));
        }
        if ( null !== $summaryHasMarker ) {
            $this->support->registerAccordionSummaryPresentation($marker, $summaryHasMarker, $showsSlot);
        }

        return array('className' => $marker, 'iconSvg' => $icon['svg'] ?? '', 'iconElements' => $iconElements, 'lostIcons' => $lostIcons, 'drawings' => $drawings, 'generatedIcon' => null !== $generated);
    }

    /**
     * How the control fades while it holds the focus, stated by classes script
     * gives it then. The summary takes the focus in its place.
     */
    private function focusedCarrierCss(DOMElement $control): string
    {
        $classes = $this->svg->capturedDisclosureClasses($control)['focus'];
        if ( array() === $classes ) return '';
        $at = fn (array $stateClasses): array => $this->styles->authorViewport->atViewport($control, array( 'opacity' ), StyleResolver::DESKTOP_REFERENCE_WIDTH, stateClasses: $stateClasses);
        $focused = $at($classes);

        return $focused === $at(array()) ? '' : $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($focused);
    }

    /**
     * The box core/accordion-heading must hold around a toggle with a padding
     * of its own: the margins and paddings of the source header row, and of
     * every element between that row and the control, per viewport width.
     *
     * The heading replaces those elements without their classes. Left alone it
     * would drop their boxes and take the author's bare heading rules instead.
     * Nothing is stated unless every side is a known length at every width.
     *
     * @return array<int, string> Declarations by the width they start at; none when the box is unknown.
     */
    private function accordionHeadingBoxCss(DOMElement $control, DOMElement $row): array
    {
        $controlBox = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations($this->styles->resolvedPresentationDeclarations($control));
        if ( $row->isSameNode($control) || array() === preg_grep('/^padding(?:-|$)/', array_keys($controlBox)) ) {
            return array();
        }

        return $this->wrapperBoxCss($control, $row, $this->accordionHeadingBoxAtWidth(...));
    }

    /**
     * The box of the elements between a disclosure's control and its header,
     * which core/details replaces with a bare summary, per viewport width.
     *
     * A carrier span that holds the control's own box leaves the summary to
     * stand for the wrappers: a padded block sized by its content. Otherwise
     * the summary is the control, and the wrappers' box goes around it.
     *
     * @return array<int, string> Declarations by the width they start at; none when the wrappers add no known box.
     */
    private function summaryWrapperBoxCss(DOMElement $control, DOMElement $header, bool $carrierHoldsBox): array
    {
        if ( $header->isSameNode($control) ) {
            return array();
        }
        $css = $this->wrapperBoxCss($control, $header, function (DOMElement $control, array $elements, float $width) use ($carrierHoldsBox): string {
            $boxes = $this->wrapperBoxesAtWidth($elements, $width);
            if ( null === $boxes ) {
                return '';
            }
            if ( $carrierHoldsBox ) {
                return 'margin:' . self::boxShorthand($boxes['margin']) . ';padding:' . self::boxShorthand($boxes['padding'])
                    . '!important;display:block!important;width:auto!important;height:auto!important;max-width:none!important;max-height:none!important';
            }
            $fills = '100%' === CssValueInspector::declared($this->styles->conditionalStyle()->resolvedDeclarationsAtWidth($control, $width), 'width');

            return 'margin:' . self::boxShorthand(array_map(array_merge(...), $boxes['margin'], $boxes['padding'])) . ( $fills ? ';width:auto' : '' );
        });

        return array() === preg_grep('/^margin:[^;]*[1-9]|;padding:[^;]*[1-9]/', $css) ? array() : $css;
    }

    /**
     * @param callable(DOMElement, list<DOMElement>, float): string $atWidth The declarations at one width, or '' when unknown.
     * @return array<int, string>
     */
    private function wrapperBoxCss(DOMElement $control, DOMElement $row, callable $atWidth): array
    {
        $elements = array();
        for ( $element = $control->parentNode; $element instanceof DOMElement; $element = $element->parentNode ) {
            $elements[] = $element;
            if ( $element->isSameNode($row) ) {
                break;
            }
        }
        $widths = $this->boxViewportWidths($elements);
        $css = array();
        $previous = null;
        foreach ( $widths as $index => $width ) {
            $box = $atWidth($control, $elements, $width);
            if ( '' === $box ) {
                return array();
            }
            if ( $box !== $previous ) {
                $css[0 === $index ? 0 : (int) ceil($width)] = $box;
                $previous = $box;
            }
        }

        return $css;
    }

    /**
     * The widths, narrowest first, at which a box or line height of these
     * elements can change; none when a condition other than a viewport width
     * changes one.
     *
     * @param list<DOMElement> $elements
     * @return list<float>
     */
    private function boxViewportWidths(array $elements): array
    {
        $properties = array('font-size', 'line-height');
        foreach ( array('margin', 'padding') as $family ) {
            array_push($properties, $family, $family . '-top', $family . '-right', $family . '-bottom', $family . '-left');
        }
        $length = '\(\s*(?:min|max)-width\s*:\s*[\d.]+(?:px|r?em)\s*\)';
        $widths = array();
        foreach ( $elements as $element ) {
            foreach ( $properties as $property ) {
                foreach ( $this->styles->conditionalStyle()->declaredPresentation($element, $property)->conditional() as $queries => $_ ) {
                    foreach ( explode('{', (string) $queries) as $query ) {
                        if ( 1 !== preg_match('/^@media\s*(?:(?:only\s+)?(?:screen|all)\s+and\s+)?' . $length . '(?:\s*and\s*' . $length . ')*$/i', $query) ) {
                            return array();
                        }
                    }
                }
            }
            array_push($widths, ...$this->styles->conditionalStyle()->propertyViewportWidths($element, $properties));
        }
        $widths = array_values(array_unique($widths, SORT_REGULAR));
        sort($widths, SORT_NUMERIC);

        return $widths;
    }

    /** @param list<DOMElement> $elements From the control's parent out to the row. */
    private function accordionHeadingBoxAtWidth(DOMElement $control, array $elements, float $width): string
    {
        $boxes = $this->wrapperBoxesAtWidth($elements, $width);
        if ( null === $boxes ) {
            return '';
        }
        $css = array_map(self::boxShorthand(...), $boxes);
        // An inline control sits on a line of the element around it, which can
        // be taller than the control.
        $line = $this->surroundingLineHeight($control, $width);
        if ( '' !== $line ) {
            $css += array(
                'box-sizing'    => 'border-box',
                'display'       => 'grid',
                'align-content' => 'center',
                'min-height'    => 'calc(' . implode(' + ', array_merge($boxes['padding'][0], array($line), $boxes['padding'][2])) . ')',
            );
        }

        return $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($css);
    }

    /**
     * The lengths each side of the row's own margin holds, and those that pad
     * the control inside the row; null when a side is no known length.
     *
     * @param list<DOMElement> $elements From the control's parent out to the row.
     * @return array{margin: list<list<string>>, padding: list<list<string>>}|null
     */
    private function wrapperBoxesAtWidth(array $elements, float $width): ?array
    {
        $boxes = array('margin' => array(array(), array(), array(), array()), 'padding' => array(array(), array(), array(), array()));
        $row = count($elements) - 1;
        foreach ( $elements as $index => $element ) {
            foreach ( array('margin', 'padding') as $family ) {
                foreach ( $this->boxSidesAtWidth($element, $family, $width) as $side => $length ) {
                    $isNegative = str_starts_with($length, '-');
                    if ( 1 !== preg_match('/^(?:0|-?[\d.]+(?:px|rem))$/', $length) || ( $isNegative && ! ( $index === $row && 'margin' === $family ) ) ) {
                        return null;
                    }
                    if ( (float) $length !== 0.0 ) {
                        $boxes[$index === $row ? $family : 'padding'][$side][] = $length;
                    }
                }
            }
        }

        return $boxes;
    }

    /** @param list<list<string>> $sides Lengths to add up on the top, right, bottom and left. */
    private static function boxShorthand(array $sides): string
    {
        return implode(' ', array_map(static fn (array $lengths): string => match ( count($lengths) ) {
            0 => '0',
            1 => $lengths[0],
            default => 'calc(' . implode(' + ', $lengths) . ')',
        }, $sides));
    }

    private function surroundingLineHeight(DOMElement $control, float $width): string
    {
        $parent = $control->parentNode;
        $display = CssValueInspector::declared($this->styles->resolvedPresentationDeclarations($control), 'display');
        if ( ! $parent instanceof DOMElement
            || ! in_array($display, 'button' === strtolower($control->tagName) ? array('', 'inline-block', 'inline-flex') : array('inline-block', 'inline-flex'), true)
            || in_array(CssValueInspector::declared($this->styles->resolvedPresentationDeclarations($parent), 'display'), array('flex', 'inline-flex', 'grid', 'inline-grid'), true)
        ) {
            return '';
        }
        $size = $this->textValueAtWidth($parent, 'font-size', $width);
        $line = $this->textValueAtWidth($parent, 'line-height', $width);
        $length = '/^\d*\.?\d+(?:px|rem)$/D';
        if ( 1 === preg_match($length, $line) ) {
            return $line;
        }

        return 1 === preg_match('/^\d*\.?\d+$/D', $line) && 1 === preg_match($length, $size) ? $line . ' * ' . $size : '';
    }

    private function textValueAtWidth(DOMElement $element, string $property, float $width): string
    {
        $conditional = $this->styles->conditionalStyle();
        if ( array() === $conditional->declaredPresentation($element, $property)->conditional() ) {
            return trim($this->styles->typography()->resolvedInheritedTypographyValue($element, $property));
        }
        $value = $conditional->resolvedDeclarationsAtWidth($element, $width)[$property] ?? '';

        return trim(CssValueInspector::withoutImportant($this->styles->customProperties->resolve($value, $element)));
    }

    /**
     * The element's margin or padding at a viewport width as top, right,
     * bottom and left; a side that cannot be placed is an empty string.
     *
     * @return list<string>
     */
    private function boxSidesAtWidth(DOMElement $element, string $family, float $width): array
    {
        // An undeclared margin above or below a heading is the browser's, not zero.
        $sides = 'margin' === $family && 1 === preg_match('/^h[1-6]$/i', $element->tagName) ? array('', '0', '', '0') : array('0', '0', '0', '0');
        $names = array('top', 'right', 'bottom', 'left');
        foreach ( $this->styles->conditionalStyle()->resolvedDeclarationsAtWidth($element, $width) as $property => $value ) {
            $value = trim(CssValueInspector::withoutImportant($this->styles->customProperties->resolve($value, $element)));
            if ( $family === $property ) {
                $sides = CssValueInspector::expandBoxShorthand($value);
            } elseif ( str_starts_with($property, $family . '-') ) {
                $side = array_search(substr($property, strlen($family) + 1), $names, true);
                if ( false === $side ) {
                    return array('', '', '', '');
                }
                $sides[$side] = $value;
            }
        }

        return array_map(static fn (string $side): string => (string) preg_replace('/^(-?)\./', '${1}0.', $side), $sides);
    }

    /**
     * Whether the source control is a button that sizes itself to its content.
     *
     * A button without a width of its own does so even when displayed as a
     * block; only the item of a flex or grid container is sized by that
     * container instead.
     */
    private function shrinksToContent(DOMElement $control): bool
    {
        return 'button' === strtolower($control->tagName)
            && in_array(CssValueInspector::declared($this->styles->resolvedPresentationDeclarations($control), 'width'), array('', 'auto'), true)
            && ! in_array($this->displayedAs($control->parentNode), array('flex', 'inline-flex', 'grid', 'inline-grid'), true);
    }

    private function displayedAs(?\DOMNode $element): string
    {
        if ( ! $element instanceof DOMElement ) {
            return 'block';
        }
        $display = CssValueInspector::declared($this->styles->resolvedPresentationDeclarations($element), 'display');

        return '' !== $display && 'inherit' !== $display ? $display : $this->styles->defaultTagDisplay($element);
    }

    /**
     * The toggle box core/accordion-heading's button must hold.
     *
     * Core lays the toggle out as a flex row (title, then icon) and pads it
     * through the destination theme's `spacing-20` preset. The source header's
     * own padding is therefore always stated — `0` on every side the source
     * leaves out — so row height never depends on the destination spacing
     * scale. A summary keeps its authored layout; only a list-item summary
     * needs block flow on the button (with any visible marker recovered on the
     * title separately).
     * Other controls keep core's flex row and the carried icon's gap/alignment.
     *
     * @param array<string, string>|null $summaryDeclarations
     */
    private function accordionToggleBoxCss(DOMElement $control, ?DOMElement $row, ?DOMElement $iconSource, string $css, ?array $summaryDeclarations): string
    {
        $carried = SourceDeclarations::parse($css);
        if ( null !== $summaryDeclarations ) {
            unset($carried['list-style'], $carried['list-style-position'], $carried['list-style-type'], $carried['list-style-image']);
            if ( self::isSummaryListItem(CssValueInspector::declared($summaryDeclarations, 'display')) ) {
                $carried['display'] = 'block';
            }
            $carried['text-align'] = $carried['text-align'] ?? 'start';
            $carried += array_intersect_key($summaryDeclarations, array_flip(array('box-sizing', 'gap', 'row-gap', 'column-gap')));
        } else {
            unset($carried['display']);
        }
        $isPadding = static fn (string $property): bool => 1 === preg_match('/^padding(?:-[a-z-]+)?$/', $property);
        $hasPadding = array() !== array_filter(array_keys($carried), $isPadding);
        if ( ! $hasPadding && $row instanceof DOMElement && ! $row->isSameNode($control) ) {
            foreach ( $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations($this->styles->resolvedPresentationDeclarations($row)) as $property => $value ) {
                if ( $isPadding($property) ) {
                    $carried[$property] = $value;
                }
            }
        }
        // Core's own saved toggle (re-reading engine or editor output) already
        // has core's padding as its source padding; zeroing it would change it.
        $box = isset($carried['padding']) || self::isCoreToggle($control) ? array() : array('padding' => '0');
        if ( $iconSource instanceof DOMElement ) {
            $iconLayout = $this->accordionIconRowLayout($iconSource);
            if ( null !== $summaryDeclarations && isset($carried['gap']) ) {
                unset($iconLayout['column-gap']);
            }
            $box = array_merge($box, $iconLayout);
        }

        return $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(array_merge($box, $carried));
    }

    /** Whether the control is the toggle core itself saves. */
    private static function isCoreToggle(DOMElement $control): bool
    {
        return in_array('wp-block-accordion-heading__toggle', preg_split('/\s+/', $control->getAttribute('class')) ?: array(), true);
    }

    /**
     * The toggle and title presentation that lets the toggle's own generated
     * box fall where the source element's did.
     *
     * Core's toggle is a flex row whose title grows. The source label and its
     * generated box were laid out by the element that drew the box, so its
     * layout is restated and the title stops growing.
     *
     * @return array{string, string} The toggle's and the title's declarations.
     */
    private function generatedIndicatorLayout(DOMElement $control, DOMElement $owner, string $css, string $titleCss, bool $hasMarker, bool $floatsRight, bool $displayIsConditional): array
    {
        $own = $owner->isSameNode($control);
        $source = $this->styles->resolvedPresentationDeclarations($owner);
        $display = CssValueInspector::declared($source, 'display');
        $layout = array('overflow' => 'visible');
        $title = array();
        if ( in_array($display, array('flex', 'inline-flex', 'grid', 'inline-grid'), true) ) {
            $layout['display'] = str_ends_with($display, 'grid') ? 'grid' : 'flex';
            $layout['align-items'] = 'normal';
            foreach ( array_intersect_key($source, array_flip(array('align-items', 'justify-content', 'gap', 'row-gap', 'column-gap', 'flex-direction', 'flex-wrap'))) as $property => $value ) {
                $value = CssValueInspector::carriableDeclarationValue($this->styles->customProperties->resolve($value, $owner));
                if ( '' !== $value ) {
                    $layout[ $property ] = $value;
                }
            }
            // The control's label parts were themselves the flex items. A
            // wrapper instead held the whole control as one item.
            $controlBox = $this->styles->resolvedPresentationDeclarations($control);
            $fills = '100%' === CssValueInspector::declared($controlBox, 'width') || CssValueInspector::isNonZero(CssValueInspector::declared($controlBox, 'flex-grow'))
                || 1 === preg_match('/^(?:auto|[1-9])/', CssValueInspector::declared($controlBox, 'flex'));
            $title = $own ? array('display' => 'contents') : ( $fills ? array() : array('flex' => '0 1 auto') );
        } elseif ( $hasMarker ) {
            // The title holds the list marker as a block of its own; the row
            // keeps the generated box on the title's line, after the label or,
            // where it floated, at the far end.
            $layout += array('display' => 'flex', 'align-items' => 'baseline');
            $title = $floatsRight ? array() : array('flex' => '0 1 auto');
        } else {
            $layout['display'] = 'block';
        }
        if ( $displayIsConditional ) {
            unset($layout['display']);
        }
        if ( $own && $this->shrinksToContent($control)
            && in_array(strtolower($this->styles->typography()->authoredInheritedPropertyWinner($control->parentNode instanceof DOMElement ? $control->parentNode : $control, 'text-align')), array('', 'left', 'start'), true)
        ) {
            $layout['width'] = 'fit-content';
        }
        $analyzer = $this->styles->stylesheetRuleAnalyzer();

        return array(
            $analyzer->cssDeclarationString(array_merge(SourceDeclarations::parse($css), $layout)),
            $analyzer->cssDeclarationString(array_merge(SourceDeclarations::parse($titleCss), $title)),
        );
    }

    /** What an open row's toggle declares differently; a property only the closed one states is unset. */
    private function openToggleCss(string $closed, string $open): string
    {
        $closed = SourceDeclarations::parse($closed);
        $open = SourceDeclarations::parse($open);

        return $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(
            array_fill_keys(array_keys(array_diff_key($closed, $open)), 'unset') + array_diff_assoc($open, $closed)
        );
    }

    /** The source control's grid tracks, restated with its carried box. */
    private function accordionToggleGridTracksCss(DOMElement $control, string $css): string
    {
        $properties = array('grid-template-columns', 'grid-template-rows', 'grid-template-areas', 'grid-auto-columns', 'grid-auto-rows', 'grid-auto-flow', 'justify-items');
        $tracks = $this->styles->resolvedPresentationDeclarations($control, $this->styles->authorViewport->reference($control, $properties));
        $tracks = array_filter(
            array_intersect_key($tracks, array_flip($properties)),
            static fn (string $value): bool => '' !== trim($value)
        );
        if ( array() === $tracks ) {
            return $css;
        }

        return $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(array_merge(SourceDeclarations::parse($css), $tracks));
    }

    private static function isSummaryListItem(string $display): bool
    {
        return '' === $display || in_array('list-item', SourceDom::tokens($display), true);
    }

    /** @param array<string, string> $declarations Resolved author cascade, weakest first. */
    private static function summaryHasListMarker(array $declarations): bool
    {
        $type = '';
        foreach ( $declarations as $property => $value ) {
            if ( 'list-style-type' === $property ) {
                $type = CssValueInspector::declared($declarations, $property);
            } elseif ( 'list-style' === $property ) {
                // A shorthand resets the type even if it only sets the position
                // or image. A lone `none` sets both type and image to none.
                $type = '';
                $none = false;
                foreach ( CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::withoutImportant($value)) as $part ) {
                    $part = strtolower($part);
                    if ( 'none' === $part ) {
                        $none = true;
                    } elseif ( ! in_array($part, array('inside', 'outside'), true) && ! str_starts_with($part, 'url(') && ! str_contains($part, 'gradient(') ) {
                        $type = $part;
                    }
                }
                if ( '' === $type && $none ) {
                    $type = 'none';
                }
            }
        }

        return 'none' !== $type;
    }

    /**
     * The flex row that holds the source label and its end icon.
     *
     * @param DOMElement $iconSource The outermost source element that holds only the icon.
     * @return array<string, string>
     */
    private function accordionIconRowLayout(DOMElement $iconSource): array
    {
        $layout = array('column-gap' => '0');
        for ( $node = $iconSource->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $declarations = $this->styles->resolvedPresentationDeclarations($node);
            $display = strtolower(trim((string) ($declarations['display'] ?? '')));
            $direction = CssValueInspector::declared($declarations, 'flex-direction') ?: 'row';
            if ( in_array($display, array('flex', 'inline-flex'), true) && in_array($direction, array('row', 'row-reverse', ''), true) ) {
                $gap = trim((string) ($declarations['column-gap'] ?? ''));
                if ( '' === $gap ) {
                    $parts = SourceDom::tokens((string) ($declarations['gap'] ?? ''));
                    $gap = (string) end($parts);
                }
                if ( '' !== $gap && 'normal' !== strtolower($gap) ) {
                    $layout['column-gap'] = $this->styles->customProperties->resolve($gap, $node);
                }
                $alignItems = trim((string) ($declarations['align-items'] ?? ''));
                if ( '' !== $alignItems ) {
                    $layout['align-items'] = $alignItems;
                }
                break;
            }
            if ( '' !== trim($node->textContent) ) {
                break;
            }
        }

        return $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations($layout);
    }

    /**
     * Core owns the icon span; carry matching text-icon geometry, a painted
     * indicator or passive SVG artwork.
     *
     * @return array<string, string|bool|list<DOMElement>>
     */
    private function accordionIcon(DOMElement $control): array
    {
        $icon = ( new SvgDisclosureIndicator($this->styles, $this->svg) )->presentation($control);
        if ( isset($icon['closed']) || isset($icon['unpainted']) ) return $icon;
        if ( ! self::isCoreToggle($control) ) {
            // Core's text icon has a fixed 1.2em box. A source using the same
            // glyph with an intrinsic box must not acquire that minimum height.
            // Core saves the same `+` glyph in its icon slot, whichever
            // element (a span, an `<i>`) the source drew it with.
            foreach ( $control->getElementsByTagName('*') as $span ) {
                if ( 'true' !== $span->getAttribute('aria-hidden') || '+' !== trim($span->textContent) ) continue;
                $declarations = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations($this->styles->resolvedPresentationDeclarations($span));
                $box = array_intersect_key($declarations, array_flip(array('width', 'height', 'min-width', 'min-height', 'font-size', 'line-height', 'color', 'font-family')));
                $css = $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(array_merge(array('width' => 'auto', 'height' => 'auto'), $box));
                return $icon + array('closed' => $css, 'open' => $css);
            }
            // An empty element the source paints with its own box and
            // generated boxes is the indicator; core's slot restates it.
            return $icon + ( new PaintedDisclosureIndicator($this->styles) )->presentation($control);
        }

        return $icon;
    }

    /**
     * The resolved box a core-owned disclosure control cannot carry as markup.
     *
     * Both core/details and core/accordion-heading save a bare trigger element,
     * so the source control's own presentation has to be restated as CSS.
     */
    private function disclosureControlCarriedCss(DOMElement $control, bool $displayIsConditional = false, bool $carrySummaryLayout = false, bool $preserveReferenceDisplay = false): string
    {
        $summary = $control;
        $declarations = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations(
            $this->styles->resolvedPresentationDeclarations($summary)
        );
        // core renders `<summary>` with no box of its own, so the toggle's own
        // box is carried here alongside its paint and type. Position and margin
        // stay out: the details block core lays out already holds the slot.
        $carried = array_filter(
            $declarations,
            static fn (string $property): bool => (bool) preg_match(
                '/^(?:align-items|background|border|border-radius|box-shadow|box-sizing|color|display|font|height|justify-content|letter-spacing|line-height|max-height|max-width|min-height|min-width|padding|text-align|text-decoration|text-transform|width)(?:-[a-z-]+)?$/',
                $property
            ),
            ARRAY_FILTER_USE_KEY
        );
        if ( $carrySummaryLayout ) {
            $carried = array_merge($carried, array_intersect_key($declarations, array_flip(array('gap', 'row-gap', 'column-gap', 'flex-direction', 'flex-wrap'))));
        }
        // The label the source painted keeps its classes but loses the toggle
        // ancestor those rules were written against. Its type is inheritable, so
        // restating it on the summary reaches the label again, and any rule the
        // label still owns keeps winning over it.
        $isNativeSummary = 'summary' === strtolower($control->tagName);
        // A native summary's marker is its list-item marker. Its list-style
        // belongs on the summary box: on the carried label it styles nothing.
        if ( $isNativeSummary ) {
            $resolved = $this->styles->resolvedPresentationDeclarations($summary);
            $carried = array_merge($carried, array_filter(
                $resolved,
                static fn (string $property): bool => (bool) preg_match('/^list-style(?:-(?:type|position|image))?$/', $property),
                ARRAY_FILTER_USE_KEY
            ));
        }
        if ( ! $isNativeSummary ) {
            $carried = array_merge($this->disclosureSummaryLabelTypography($summary), $carried);
        }
        $uaLineHeight = $this->styles->typography()->buttonUserAgentLineHeight($control, $declarations);
        if ( ! $carrySummaryLayout && null !== $uaLineHeight ) {
            $carried['line-height'] = $uaLineHeight;
        }
        // The generated h3 introduces theme heading type between the control
        // and its source ancestors. Carry explicitly inherited winners across it.
        // Native summaries have no intervening heading: inherited type must
        // remain live through details, including on the summary content carrier.
        foreach ( $isNativeSummary ? array() : array('font-family', 'line-height') as $property ) {
            if ( ! isset($carried[$property]) || in_array(strtolower(trim($carried[$property])), array('inherit', 'unset'), true) ) {
                $value = $this->styles->typography()->authoredInheritedPropertyWinner($control, $property);
                if ( '' !== $value ) {
                    $carried[$property] = $this->styles->customProperties->resolve($value, $control);
                }
            }
        }
        // A `display` the source states per viewport is carried with its
        // conditions instead. Restating the reference viewport's value here
        // unconditionally would outrank the author's own responsive rule, which
        // is layered, and show a small-screen control on every screen.
        if ( 'summary' === strtolower($control->tagName) && 'list-item' === ($carried['display'] ?? '') ) {
            unset($carried['display']);
        }
        if ( $displayIsConditional ) {
            if ( ! $preserveReferenceDisplay ) {
                unset($carried['display']);
            }
        }

        return $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($carried);
    }

    private function summaryHasContentCarrier(DOMElement $summary): bool
    {
        foreach ( SourceDom::htmlAttributes($summary) as $name => $_value ) {
            $name = strtolower($name);
            if ( in_array($name, array('class', 'style', 'title'), true) || str_starts_with($name, 'data-') ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private function conditionalPresentation(DOMElement $control, bool $carrySummaryLayout = false, bool $carrierHoldsBox = false): array
    {
        $rules = array();
        $order = array();
        // These are the same visual families the bare core trigger cannot
        // retain. Preserve viewport conditions instead of baking a scalar box.
        $properties = array('padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'font-family', 'font-size', 'font-weight', 'line-height', 'min-height', 'min-width', 'height', 'width', 'color', 'background-color', 'border-radius', 'align-items', 'justify-content', 'text-align');
        if ( $carrySummaryLayout ) {
            $properties = array_merge($properties, array('gap', 'row-gap', 'column-gap', 'flex-direction', 'flex-wrap'));
        }
        // The summary's own border, background and shadow are reset under a
        // box-holding carrier, so author rules aimed at the summary no longer
        // paint them; the conditioned values travel with the carrier's box.
        if ( $carrierHoldsBox ) {
            $properties = array_merge($properties, array(
                'border', 'border-width', 'border-style', 'border-color',
                'border-top', 'border-right', 'border-bottom', 'border-left',
                'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
                'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
                'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
                'background', 'box-shadow',
            ));
        }
        foreach ( $properties as $property ) {
            $values = $this->styles->conditionalStyle()->restatableConditionalValues($control, $property, $properties);
            foreach ( $values as $condition => $value ) {
                $declarations = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations(array($property => $this->styles->customProperties->resolve($value, $control)));
                $rules[$condition] = array_merge($rules[$condition] ?? array(), $declarations);
            }
            // Each property lists its conditions in cascade order, and only
            // some of them. One the earlier properties did not name goes
            // before the condition that follows it here, which has to win.
            $next = count($order);
            foreach ( array_reverse(array_map(strval(...), array_keys($values))) as $condition ) {
                $at = array_search($condition, $order, true);
                if ( false === $at ) {
                    array_splice($order, $at = $next, 0, array($condition));
                }
                $next = min($next, $at);
            }
        }
        return array_map($this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(...), array_replace(array_flip($order), $rules));
    }

    /**
     * Inheritable type the disclosure label showed, read from the source.
     *
     * @return array<string, string>
     */
    private function disclosureSummaryLabelTypography(DOMElement $summary): array
    {
        // A control that holds the label text itself is the label: a nested
        // element beside that text (an index prefix, a badge) is not, and its
        // type must not be restated over the whole title.
        foreach ( $summary->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && 1 !== preg_match(self::GLYPH_PATTERN, (string) $child->textContent) ) {
                return array();
            }
        }
        $label = null;
        foreach ( $summary->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement ) {
                continue;
            }
            foreach ( $descendant->childNodes as $child ) {
                if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                    $label = $descendant;
                    break 2;
                }
            }
        }
        if ( ! $label instanceof DOMElement ) {
            return array();
        }

        $declarations = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations(
            $this->styles->resolvedPresentationDeclarations($label)
        );

        return array_filter(
            $declarations,
            static fn (string $property): bool => (bool) preg_match(
                '/^(?:color|font|font-family|font-size|font-style|font-weight|letter-spacing|line-height|text-transform|text-decoration)$/',
                $property
            ),
            ARRAY_FILTER_USE_KEY
        );
    }
}
