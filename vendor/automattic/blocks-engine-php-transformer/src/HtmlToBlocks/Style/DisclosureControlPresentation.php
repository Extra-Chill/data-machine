<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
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
     * @return array{className: string, iconSvg: string, iconPosition: string}
     */
    public function accordionToggle(DOMElement $control, ?DOMElement $row = null): array
    {
        $toggle = $this->disclosureControlPresentation($control, 'blocks-engine-accordion-toggle-', $row);
        $toggle['iconPosition'] = $this->accordionIconPosition($control, $row);

        return $toggle;
    }

    /**
     * Which side of the label the source toggle renders its icon on.
     *
     * The icon is the first rendered SVG, `aria-hidden` element or `icon`
     * classed element in the control (or else its header row) that holds no
     * label text. Its visual order against the label is resolved where the
     * two branch apart: a flex row orders them by `order` and DOM position,
     * reversed by `row-reverse`; inline content orders them by DOM position.
     * Returns `left` only when the icon is proven to precede the label.
     */
    private function accordionIconPosition(DOMElement $control, ?DOMElement $row): string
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
            $icon = null;
            foreach ( $scope->getElementsByTagName('*') as $candidate ) {
                if ( ! $candidate instanceof DOMElement
                    || self::nodeContains($candidate, $label)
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

    private static function nodeContains(DOMElement $ancestor, \DOMNode $node): bool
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
     * reference-viewport value would outrank the author's responsive rule.
     *
     * @return array<string, string>
     */
    public function accordionItemBox(DOMElement $item): array
    {
        $declarations = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations($this->styles->resolvedPresentationDeclarations($item));
        $box = array();
        foreach ( $declarations as $property => $value ) {
            if ( ! preg_match('/^(?:padding|border)(?:-(?:top|right|bottom|left))?(?:-(?:width|style|color))?$/', $property) ) {
                continue;
            }
            if ( array() !== $this->styles->conditionalStyle()->declaredPresentation($item, $property)->conditional() ) {
                continue;
            }
            $box[$property] = $this->styles->customProperties->resolve($value, $item);
        }

        return $box;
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
     */
    public function disclosureSummaryMarker(DOMElement $summary): string
    {
        return $this->disclosureControlPresentation($summary, 'blocks-engine-disclosure-summary-')['className'];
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
     * @return array{className: string, iconSvg: string}
     */
    private function disclosureControlPresentation(DOMElement $control, string $prefix, ?DOMElement $row = null): array
    {
        $conditionalDisplay = $this->styles->conditionalStyle()->conditionalDisplayRules($control);
        $isSummary = str_starts_with($prefix, 'blocks-engine-disclosure-summary-');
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
        $iconSource = null;
        $summaryHasMarker = null;
        if ( $isAccordionToggle ) {
            $icon = $this->accordionIcon($control);
            $iconSource = isset($icon['svg']) ? $control : null;
            if ( array() === $icon && $row instanceof DOMElement && ! $row->isSameNode($control) ) {
                $icon = $this->accordionIcon($row);
                $iconSource = isset($icon['svg']) ? $row : null;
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
        if ( $hasContentCarrier && ! in_array($nativeSummaryDisplay, array('list-item', ''), true) ) {
            $carrierCss = $this->disclosureControlCarriedCss($control, array() !== $conditionalDisplay, true, true);
        }
        // A native summary lowered to an accordion toggle carries its resting
        // gap (accordionToggleBoxCss); its conditioned gap travels the same way
        // its conditioned padding does, or the label wraps at the wrong width.
        $conditionalPresentation = $this->conditionalPresentation($control, $isSummary || null !== $summaryDeclarations);
        $titleCss = str_starts_with($prefix, 'blocks-engine-accordion-toggle-')
            ? $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($this->disclosureSummaryLabelTypography($control)) : '';
        $controlDisplay = CssValueInspector::declared($this->styles->resolvedPresentationDeclarations($control), 'display');
        if ( '' !== $titleCss && in_array($controlDisplay, array('flex', 'inline-flex'), true) ) {
            // The retained source label was a flex item. Core's extra title
            // span must not turn it into inline text and change its wrapping.
            $titleCss .= ';display:contents';
        }
        if ( $isAccordionToggle && in_array($controlDisplay, array('grid', 'inline-grid'), true) ) {
            // A grid control places each label part and its icon in its own
            // track. Core's title span would gather the label parts into one
            // grid item, so it yields its children to the restated tracks.
            $titleCss = ( '' !== $titleCss ? $titleCss . ';' : '' ) . 'display:contents';
            $css = $this->accordionToggleGridTracksCss($control, $css);
        }
        if ( '' === $css && '' === $carrierCss && array() === $conditionalDisplay && array() === $conditionalPresentation && array() === $icon ) {
            return array('className' => '', 'iconSvg' => '');
        }

        $summaryKey = null === $summaryHasMarker ? '' : ( $summaryHasMarker ? '|summary-with-marker' : '|summary-without-marker' );
        $marker = $prefix . substr(hash('sha256', $css . '|' . $carrierCss . '|' . serialize($conditionalDisplay) . '|' . serialize($conditionalPresentation) . '|' . $titleCss . '|' . serialize($icon) . $summaryKey), 0, 12);
        if ( '' !== $css ) {
            if ( str_starts_with($prefix, 'blocks-engine-accordion-toggle-') ) {
                $this->support->registerAccordionTogglePresentation($marker, $css);
            } else {
                $this->support->registerDisclosureSummaryPresentation($marker, $css, $suppressMarker);
            }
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
            $this->support->registerAccordionSummaryPresentation($marker, $summaryHasMarker, array() !== $icon);
        }

        return array('className' => $marker, 'iconSvg' => $icon['svg'] ?? '');
    }

    /**
     * The toggle box core/accordion-heading's button must hold.
     *
     * Core lays the toggle out as a flex row (title, then icon) and pads it
     * through the destination theme's `spacing-20` preset. The source header's
     * own padding is therefore always stated — `0` when the source has none —
     * so row height never depends on the destination spacing scale. A summary
     * keeps its authored layout; only a list-item summary needs block flow on
     * the button (with any visible marker recovered on the title separately).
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
                    $hasPadding = true;
                }
            }
        }
        // Core's own saved toggle (re-reading engine or editor output) already
        // has core's padding as its source padding; zeroing it would change it.
        $isCoreToggle = in_array('wp-block-accordion-heading__toggle', preg_split('/\s+/', $control->getAttribute('class')) ?: array(), true);
        $box = $hasPadding || $isCoreToggle ? array() : array('padding' => '0');
        if ( $iconSource instanceof DOMElement ) {
            $iconLayout = $this->accordionIconRowLayout($iconSource);
            if ( null !== $summaryDeclarations && isset($carried['gap']) ) {
                unset($iconLayout['column-gap']);
            }
            $box = array_merge($box, $iconLayout);
        }

        return $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(array_merge($box, $carried));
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
     * @return array<string, string>
     */
    private function accordionIconRowLayout(DOMElement $iconSource): array
    {
        $svg = $iconSource->getElementsByTagName('svg')->item(0);
        $layout = array('column-gap' => '0');
        for ( $node = $svg?->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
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
            if ( $node->isSameNode($iconSource) ) {
                break;
            }
        }

        return $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations($layout);
    }

    /** Core owns the icon span; carry matching text-icon geometry or passive SVG artwork.
     * Expanded class/style attributes come from a verified producer drive.
     * No icon shape or vendor class name defines an expanded-state rotation.
     * @return array<string, string>
     */
    private function accordionIcon(DOMElement $control): array
    {
        $icons = $control->getElementsByTagName('svg');
        if ( 0 === $icons->length && ! in_array('wp-block-accordion-heading__toggle', preg_split('/\s+/', $control->getAttribute('class')) ?: array(), true) ) {
            // Core's text icon has a fixed 1.2em box. A source using the same
            // glyph with an intrinsic box must not acquire that minimum height.
            // Core saves the same `+` glyph in its icon slot, whichever
            // element (a span, an `<i>`) the source drew it with.
            foreach ( $control->getElementsByTagName('*') as $span ) {
                if ( 'true' !== $span->getAttribute('aria-hidden') || '+' !== trim($span->textContent) ) continue;
                $declarations = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations($this->styles->resolvedPresentationDeclarations($span));
                $box = array_intersect_key($declarations, array_flip(array('width', 'height', 'min-width', 'min-height', 'font-size', 'line-height', 'color', 'font-family')));
                $css = $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(array_merge(array('width' => 'auto', 'height' => 'auto'), $box));
                return array('closed' => $css, 'open' => $css);
            }
            // An empty element the source paints with its own box and
            // generated boxes is the indicator; core's slot restates it.
            return ( new PaintedDisclosureIndicator($this->styles) )->presentation($control);
        }
        if ( 1 !== $icons->length ) return array();
        $svg = $icons->item(0);
        if ( ! $svg instanceof DOMElement || ! SourceDom::svgHasDrawableContent($svg) ) return array();
        foreach (array('class', 'style') as $attribute) {
            if ($svg->hasAttribute(CaptureEvidence::DISCLOSURE_CLOSED_PREFIX . $attribute)
                && $svg->getAttribute($attribute) !== $svg->getAttribute(CaptureEvidence::DISCLOSURE_CLOSED_PREFIX . $attribute)) return array();
        }
        $declarations = $this->styles->resolvedPresentationDeclarations($svg);
        $dimensions = array();
        foreach ( array('width', 'height') as $property ) {
            $value = trim((string) ($declarations[$property] ?? $svg->getAttribute($property)));
            if ( is_numeric($value) ) $value .= 'px';
            if ( ! preg_match('/^\d+(?:\.\d+)?(?:px|em|rem)$/', $value) ) return array();
            $dimensions[$property] = $value;
        }
        $clone = $svg->cloneNode(true);
        if ( ! $clone instanceof DOMElement ) return array();
        $inline = SourceDeclarations::parse($clone->getAttribute('style'));
        unset($inline['transform'], $inline['rotate']);
        $color = (string) ($declarations['color'] ?? $this->styles->typography()->authoredInheritedPropertyWinner($svg, 'color'));
        if ( '' !== $color ) {
            $color = $this->styles->customProperties->resolve($color, $svg);
            $paint = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations(array('color' => $color));
            $inline = array_merge($inline, $paint);
        }
        $clone->setAttribute('style', $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($inline));
        // Producer state annotations describe the capture, not the artwork.
        foreach ( iterator_to_array($clone->attributes) as $attribute ) {
            if ( str_starts_with($attribute->nodeName, CaptureEvidence::ATTRIBUTE_PREFIX) ) $clone->removeAttribute($attribute->nodeName);
        }
        $markup = SvgMaterializer::ensureSvgImageNamespace($this->svg->inlineSvgMarkup($clone));
        if ( ! SourceDom::isSafeSvgContent($markup) ) return array();
        $base = $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($dimensions)
            . ';display:inline-block;flex-shrink:0;font-size:0;line-height:0;transform:none;rotate:none'
            . ';background-image:url("data:image/svg+xml,' . rawurlencode($markup) . '");background-repeat:no-repeat;background-position:center;background-size:contain';
        $stateCss = fn (array $values): string => $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(array_merge(
            array('transform' => 'none', 'rotate' => 'none'),
            array_intersect_key($values, array_flip(array('transform', 'rotate', 'transform-origin', 'translate', 'scale', 'opacity', 'transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay')))
        ));
        $closed = $this->styles->resolvedSourceStateDeclarations($svg);
        $expanded = $svg->cloneNode(true);
        if ( ! $expanded instanceof DOMElement ) return array();
        foreach ( array('class', 'style') as $attribute ) {
            if ( $svg->hasAttribute(CaptureEvidence::DISCLOSURE_OPEN_PREFIX . $attribute) ) {
                $expanded->setAttribute($attribute, $svg->getAttribute(CaptureEvidence::DISCLOSURE_OPEN_PREFIX . $attribute));
            }
        }
        // A detached state clone loses the source ancestors that author rules
        // address. The native-identity selector cache already distinguishes
        // replacement nodes; reuse it with the clone connected in that slot.
        $parent = $svg->parentNode;
        if (null === $parent) return array();
        $parent->replaceChild($expanded, $svg);
        try {
            $open = $this->styles->resolvedSourceStateDeclarations($expanded);
        } finally {
            $parent->replaceChild($svg, $expanded);
        }
        // The background artwork is the editor's rendering; the frontend renders
        // the actual SVG into the slot, which carries the state transform itself.
        // Rasterizing the vector before transforming it measurably changes its
        // antialiased paint, so the live vector owns the observed motion.
        return array(
            'closed' => $base . ';' . $stateCss($closed),
            'open' => $stateCss($open),
            'vector_closed' => 'display:block;width:100%;height:100%;' . $stateCss($closed),
            'vector_open' => $stateCss($open),
            'svg' => $markup,
        );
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
    private function conditionalPresentation(DOMElement $control, bool $carrySummaryLayout = false): array
    {
        $rules = array();
        // These are the same visual families the bare core trigger cannot
        // retain. Preserve viewport conditions instead of baking a scalar box.
        $properties = array('padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'font-family', 'font-size', 'font-weight', 'line-height', 'min-height', 'min-width', 'height', 'width', 'color', 'background-color', 'border-radius', 'align-items', 'justify-content');
        if ( $carrySummaryLayout ) {
            $properties = array_merge($properties, array('gap', 'row-gap', 'column-gap', 'flex-direction', 'flex-wrap'));
        }
        foreach ( $properties as $property ) {
            foreach ( $this->styles->conditionalStyle()->declaredPresentation($control, $property)->conditional() as $condition => $value ) {
                $declarations = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations(array($property => $this->styles->customProperties->resolve($value, $control)));
                $rules[$condition] = array_merge($rules[$condition] ?? array(), $declarations);
            }
        }
        return array_map($this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(...), $rules);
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
