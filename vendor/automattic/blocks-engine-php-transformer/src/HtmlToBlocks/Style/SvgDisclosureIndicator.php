<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgMaterializer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;

/**
 * A disclosure indicator drawn by SVG icons in the source toggle.
 *
 * The source may show one icon per state, or turn or repaint a single one.
 * Each SVG is read in the closed and in the open state, through the same
 * cascade; the ones whose rendering follows the state are the indicator, and
 * core's icon slot paints them. A toggle's only SVG, or the only one after its
 * label, takes the slot even when no rule changes it. An SVG that is no
 * indicator is a drawing the label keeps. Any other visible SVG is reported as
 * lost.
 */
final class SvgDisclosureIndicator
{
    /** The largest indicator, in pixels. Anything larger is a drawing. */
    private const INDICATOR_SIZE = 48.0;

    private const MOTION_PROPERTIES = array('transform', 'rotate', 'transform-origin', 'translate', 'scale', 'opacity', 'transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay');

    private readonly PaintedDisclosureIndicator $painted;

    public function __construct(private readonly StyleResolver $styles, private readonly SvgMaterializer $svg)
    {
        $this->painted = new PaintedDisclosureIndicator($styles);
    }

    /**
     * Slot presentation for the control's SVG indicator.
     *
     * `closed`/`open` style the slot. An icon whose artwork is the same in
     * both states also comes as `svg`, which the frontend renders into the
     * slot, with `vector_closed`/`vector_open`; `artwork` paints it where
     * nothing renders it. `image` marks an SVG slot,
     * `elements` are the source elements it paints, `lost` the visible SVGs it
     * does not, `drawings` those of them that belong to the label, and
     * `unpainted` marks an indicator that could not be painted.
     *
     * @return array<string, string|bool|list<DOMElement>>
     */
    public function presentation(DOMElement $control): array
    {
        $svgs = self::svgs($control);
        if ( array() === $svgs ) return array();
        $read = fn (DOMElement $control): array => array_map(fn (DOMElement $svg): array => $this->read($svg, $control), self::svgs($control));
        $closed = $this->inState($control, false, $read);
        $open = $this->inState($control, true, $read);
        $shown = static fn (array $state): array => array_keys(array_filter($state, static fn (array $icon): bool => $icon['visible'] && ( 1 === count($state) || ! $icon['faded'] )));
        $visible = array_unique(array_merge($shown($closed), $shown($open)));
        [$from, $to] = $this->indicator($svgs, $control, $closed, $open, $shown($closed), $shown($open));

        $painted = array_filter(array($from, $to), static fn (?int $index): bool => null !== $index);
        $unpainted = ( null !== $from && ! isset($closed[ $from ]['size'], $closed[ $from ]['markup']) )
            || ( null !== $to && ! isset($open[ $to ]['size'], $open[ $to ]['markup']) );
        $lost = array_values(array_filter(
            array_intersect_key($svgs, array_flip($unpainted ? $visible : array_diff($visible, $painted))),
            static fn (DOMElement $svg): bool => 0 < SourceDom::childElementCount($svg)
        ));
        $report = array() === $lost ? array() : array('lost' => $lost);
        $drawings = array_filter($svgs, fn (DOMElement $svg, int $index): bool => in_array($svg, $lost, true) && $closed[ $index ] === $open[ $index ]
            && ( ( array() !== $painted && ! $unpainted ) || $this->leadsAsDrawing($svg, $control) ), ARRAY_FILTER_USE_BOTH);
        if ( array() !== $drawings ) $report['drawings'] = array_values($drawings);
        if ( $unpainted ) return $report + ( array() === $lost ? array() : array('unpainted' => true) );
        if ( array() === $painted ) return $report;

        $elements = array();
        foreach ( $painted as $index ) {
            $branch = $this->branch($svgs[ $index ], $control);
            if ( ! in_array($branch, $elements, true) ) $elements[] = $branch;
        }
        $report += array('image' => true, 'elements' => $elements);
        if ( $from !== $to || $closed[ $from ]['markup'] !== $open[ $to ]['markup'] || $closed[ $from ]['size'] !== $open[ $to ]['size'] ) {
            $motion = $from === $to ? self::motionIndex($closed[ $from ], $open[ $to ]) : 0;

            return $report + array(
                'closed' => null === $from ? 'display:none' : $this->slotCss($closed[ $from ], $motion),
                'open' => null === $to ? 'display:none' : $this->slotCss($open[ $to ], $motion),
            );
        }
        // The background artwork is the editor's rendering; the frontend renders
        // the actual SVG into the slot, which carries the state transform itself.
        // Rasterizing the vector before transforming it measurably changes its
        // antialiased paint, so the live vector owns the observed motion.
        $motion = self::motionIndex($closed[ $from ], $open[ $to ]);

        return $report + array(
            'closed' => $this->slotCss($closed[ $from ], $motion, false),
            'artwork' => self::artworkCss($closed[ $from ]),
            'open' => $open[ $to ]['motion'][ $motion ],
            'vector_closed' => 'display:block;width:100%;height:100%;' . $closed[ $from ]['motion'][ $motion ],
            'vector_open' => $open[ $to ]['motion'][ $motion ],
            'svg' => $closed[ $from ]['markup'],
        );
    }

    /**
     * What paints, on a label that keeps its own icons, each icon the capture
     * saw replaced in the other state. The artwork is painted in the icon's own
     * box, so its place and size stay the source's and nothing is added to the label.
     *
     * @return list<array{index: int, path: string, states: array<string, string>, artwork?: bool}> `path` leads from the control to
     *     the icon; `states` holds the declarations of the `open` and `closed` states the icon itself does not show.
     */
    public function replacedIcons(DOMElement $control): array
    {
        $svgs = self::svgs($control);
        $icons = array_filter(array_map($this->svg->capturedDisclosureIcon(...), $svgs));
        $turns = $this->mayTurn($control);
        if ( array() === $icons && ! $turns ) return array();
        $read = fn (DOMElement $control): array => array_map(fn (DOMElement $svg): array => $this->read($svg, $control), self::svgs($control));
        $states = array('closed' => $this->inState($control, false, $read), 'open' => $this->inState($control, true, $read));
        $replaced = array();
        foreach ( $icons as $index => $icon ) {
            [$own, $other] = $icon['open'] ? array('closed', 'open') : array('open', 'closed');
            $shown = $states[ $own ][ $index ];
            $seen = $states[ $other ][ $index ];
            if ( ! isset($shown['markup'], $seen['markup']) || $seen['markup'] === $shown['markup'] ) continue;
            $color = self::rootColor($shown['markup']);
            // Artwork all in the text's colour is a mask in both states, so it keeps following that colour.
            $masks = self::paintsOnly($shown['markup'], $color) && self::paintsOnly($seen['markup'], $color);
            $css = array($other => self::statePaintCss($seen['markup'], $masks));
            if ( $masks ) $css[ $own ] = self::statePaintCss($shown['markup'], true);
            if ( ( $seen['size'] ?? '' ) !== ( $shown['size'] ?? '' ) ) $css[ $other ] .= ';' . ( $seen['size'] ?? '' );
            if ( $seen['motion'][0] !== $shown['motion'][0] ) $css[ $other ] .= ';' . $seen['motion'][0];
            $replaced[] = array('index' => $index, 'path' => 1 === count($svgs) ? '' : self::path($svgs[ $index ], $control), 'states' => array_map(static fn (string $declarations): string => trim($declarations, ';'), $css));
        }
        // The same artwork, turned or moved while the control is open.
        foreach ( $turns ? array_diff_key($svgs, $icons) : array() as $index => $svg ) {
            $motion = $states['open'][ $index ]['motion'][0] ?? '';
            if ( '' === $motion || $motion === ( $states['closed'][ $index ]['motion'][0] ?? '' ) ) continue;
            $replaced[] = array('index' => $index, 'artwork' => false, 'path' => 1 === count($svgs) ? '' : self::path($svg, $control), 'states' => array('open' => trim($motion, ';')));
        }

        return $replaced;
    }

    /**
     * Whether an icon could turn or move when the control opens: the capture
     * recorded what the control or a part of it gains then, or a rule moves
     * something in a state {@see SourceDisclosureState::read()} gives it.
     * Reading both states resolves every icon's styles twice; most toggles
     * have neither.
     */
    private function mayTurn(DOMElement $control): bool
    {
        if ( array() !== $this->svg->capturedDisclosureClasses($control)['open'] ) return true;
        if ( null !== SourceDisclosureState::details($control) && $this->styles->movesInState('[open') ) return true;
        if ( $control->hasAttribute('aria-expanded') && ( $this->styles->movesInState('[aria-expanded')
            || ( in_array('collapsed', SourceDom::classNames($control), true) && $this->styles->movesInState('.collapsed') ) ) ) return true;
        foreach ( $control->getElementsByTagName('*') as $element ) {
            foreach ( array(CaptureEvidence::DISCLOSURE_OPEN_PREFIX, CaptureEvidence::DISCLOSURE_CLOSED_PREFIX) as $prefix ) {
                if ( $element->hasAttribute($prefix . 'class') || $element->hasAttribute($prefix . 'style') ) return true;
            }
        }

        return false;
    }

    private static function statePaintCss(string $markup, bool $masks): string
    {
        $image = 'url("data:image/svg+xml,' . rawurlencode($markup) . '") center/contain no-repeat';

        return $masks
            ? 'background:currentColor;-webkit-mask:' . $image . ';mask:' . $image
            : 'background:' . $image;
    }

    private static function rootColor(string $markup): string
    {
        $svg = HtmlSerialization::parseFragment($markup)->getElementsByTagName('svg')->item(0);

        return null === $svg ? '' : strtolower(SourceDeclarations::inline($svg)['color'] ?? '');
    }

    /** Whether all the artwork's paint is its `color`, and that is the given one. */
    private static function paintsOnly(string $markup, string $color): bool
    {
        $svg = HtmlSerialization::parseFragment($markup)->getElementsByTagName('svg')->item(0);
        if ( null === $svg || self::rootColor($markup) !== $color ) return false;
        $paint = static function (DOMElement $element, string $property, string $initial) use ($svg): string {
            for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
                $value = strtolower(trim(CssValueInspector::withoutImportant(SourceDeclarations::inline($node)[ $property ] ?? $node->getAttribute($property))));
                if ( '' !== $value && 'inherit' !== $value ) return $value;
                if ( $node->isSameNode($svg) ) break;
            }

            return $initial;
        };
        foreach ( $svg->getElementsByTagName('*') as $element ) {
            $tag = strtolower($element->tagName);
            if ( in_array($tag, array('g', 'title', 'desc', 'defs'), true) ) continue;
            if ( ! in_array($tag, array('path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon'), true) ) return false;
            foreach ( array('fill' => 'black', 'stroke' => 'none') as $property => $initial ) {
                if ( ! in_array($paint($element, $property, $initial), array('none', 'transparent', 'currentcolor', '' === $color ? 'currentcolor' : $color), true) ) return false;
            }
        }

        return true;
    }

    private static function path(DOMElement $svg, DOMElement $control): string
    {
        $path = '';
        for ( $node = $svg; $node instanceof DOMElement && ! $node->isSameNode($control); $node = $node->parentNode ) {
            $position = 1;
            for ( $sibling = $node->previousElementSibling; null !== $sibling; $sibling = $sibling->previousElementSibling ) ++$position;
            $path = '>:nth-child(' . $position . ')' . $path;
        }

        return $path;
    }

    /**
     * The SVG that is the indicator in the closed and in the open state.
     *
     * @param list<DOMElement> $svgs
     * @param list<array<string, mixed>> $closed
     * @param list<array<string, mixed>> $open
     * @param list<int> $shownClosed
     * @param list<int> $shownOpen
     * @return array{int|null, int|null}
     */
    private function indicator(array $svgs, DOMElement $control, array $closed, array $open, array $shownClosed, array $shownOpen): array
    {
        $closedOnly = array_values(array_diff($shownClosed, $shownOpen));
        $openOnly = array_values(array_diff($shownOpen, $shownClosed));
        if ( array() !== $closedOnly || array() !== $openOnly ) {
            return 2 > count($closedOnly) && 2 > count($openOnly) ? array($closedOnly[0] ?? null, $openOnly[0] ?? null) : array(null, null);
        }
        $changed = array_values(array_filter($shownClosed, static fn (int $index): bool => $closed[ $index ] !== $open[ $index ]));
        $index = 1 === count($closed) ? 0 : ( 1 === count($changed) ? $changed[0] : null );
        if ( null === $index && array() === $changed ) {
            $trailing = array_values(array_filter($shownClosed, static fn (int $index): bool => ! self::leads($svgs[ $index ], $control)));
            $index = 1 === count($trailing) && isset($closed[ $trailing[0] ]['size'], $closed[ $trailing[0] ]['markup']) && $this->isIndicatorSized($svgs[ $trailing[0] ], $control) ? $trailing[0] : null;
        }
        if ( null !== $index && array() === $changed && ! isset($closed[ $index ]['size']) && $this->leadsAsDrawing($svgs[ $index ], $control) ) $index = null;

        return array($index, $index);
    }

    /** Whether a graphic before the label is no indicator: nothing gives it an indicator's size. */
    public function leadsAsDrawing(DOMElement $graphic, DOMElement $control): bool
    {
        return self::leads($graphic, $control) && ! $this->isIndicatorSized($graphic, $control);
    }

    private function isIndicatorSized(DOMElement $graphic, DOMElement $control): bool
    {
        for ( $node = $graphic; $node instanceof DOMElement && ! $node->isSameNode($control); $node = $node->parentNode ) {
            foreach ( $this->size($node) ?? array() as $length ) {
                $px = CssLength::toPx($length, $this->styles->typography()->documentRootFontSize($node) ?? 16.0);
                if ( null !== $px ) return $px <= self::INDICATOR_SIZE;
            }
        }

        return false;
    }

    /** Whether the label's text follows the graphic. */
    private static function leads(DOMElement $graphic, DOMElement $control): bool
    {
        $xpath = new \DOMXPath($graphic->ownerDocument ?? new \DOMDocument());
        $text = '[normalize-space() != "" and not(ancestor::svg)]';
        $within = static fn (\DOMNode $node): bool => SourceDom::elementContains($control, $node->parentNode instanceof DOMElement ? $node->parentNode : $control);

        return array() === array_filter(iterator_to_array($xpath->query('preceding::text()' . $text, $graphic) ?: array()), $within)
            && array() !== array_filter(iterator_to_array($xpath->query('following::text()' . $text, $graphic) ?: array()), $within);
    }

    /**
     * The icon as its current state renders it.
     *
     * @return array{visible: bool, faded: bool, size?: string, markup?: string, motion: list<string>}
     */
    private function read(DOMElement $svg, DOMElement $control): array
    {
        $icon = array('visible' => true, 'faded' => false, 'motion' => array());
        $branch = $this->branch($svg, $control);
        $margin = array();
        $inBranch = true;
        for ( $node = $svg; $node instanceof DOMElement && ! $node->isSameNode($control); $node = $node->parentNode ) {
            $declarations = $this->styles->resolvedSourceStateDeclarations($node);
            $icon['visible'] = $icon['visible'] && ! CssValueInspector::hidesBox($declarations);
            $opacity = CssValueInspector::declared($declarations, 'opacity');
            $icon['faded'] = $icon['faded'] || ( is_numeric($opacity) && 0.0 === (float) $opacity );
            if ( $inBranch ) {
                $icon['motion'][] = $this->css(array_merge(array('transform' => 'none', 'rotate' => 'none'), array_intersect_key($declarations, array_flip(self::MOTION_PROPERTIES))));
                $own = array_filter($declarations, static fn (string $property): bool => str_starts_with($property, 'margin'), ARRAY_FILTER_USE_KEY);
                $margin = array() === $own ? $margin : $own;
            }
            $inBranch = $inBranch && ! $node->isSameNode($branch);
        }
        $size = $this->size($svg);
        if ( null !== $size ) $icon['size'] = $this->css($size + $margin);
        $markup = SourceDom::svgHasDrawableContent($svg) ? $this->markup($svg, $size ?? array()) : '';
        if ( '' !== $markup ) $icon['markup'] = $markup;

        return $icon;
    }

    /** The first element, from the SVG outwards, whose motion the state changes; the SVG when none does. */
    private static function motionIndex(array $closed, array $open): int
    {
        return (int) array_key_first(array_diff_assoc($open['motion'], $closed['motion']));
    }

    /** @param array<string, mixed> $icon */
    private function slotCss(array $icon, int $motion, bool $painted = true): string
    {
        return $icon['size']
            . ';display:inline-block;flex-shrink:0;font-size:0;line-height:0;transform:none;rotate:none'
            . ';' . ( $painted ? self::artworkCss($icon) : '' )
            . $icon['motion'][ $motion ];
    }

    /** @param array<string, mixed> $icon */
    private static function artworkCss(array $icon): string
    {
        return 'background-image:url("data:image/svg+xml,' . rawurlencode($icon['markup']) . '");background-repeat:no-repeat;background-position:center;background-size:contain;';
    }

    /**
     * Standalone artwork in the state's own paint and resolved size, without
     * the transform the slot applies.
     *
     * @param array<string, string> $size
     */
    private function markup(DOMElement $svg, array $size): string
    {
        // The state cascade also reads classes only a recorded state has.
        $paint = array_intersect_key($this->styles->resolvedSourceStateDeclarations($svg), array_flip(array('color', 'fill', 'stroke')));
        for ( $node = $svg->parentNode; ! isset($paint['color']) && $node instanceof DOMElement; $node = $node->parentNode ) {
            $color = $this->styles->resolvedSourceStateDeclarations($node)['color'] ?? null;
            if ( null !== $color ) $paint['color'] = $color;
        }
        if ( ! isset($paint['color']) || 1 === preg_match('/^(?:inherit|unset|currentcolor)$|var\s*\(/i', trim(CssValueInspector::withoutImportant($paint['color']))) ) {
            $paint['color'] = $this->styles->resolvedInheritedSvgPaintValue($svg, 'color');
        }
        $inline = SourceDeclarations::inline($svg);
        unset($inline['transform'], $inline['rotate']);
        $inline = array_merge($inline, $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations(array_filter($paint, static fn (string $value): bool => '' !== $value && ! str_contains($value, 'var('))));
        $svg->setAttribute('style', $this->css(array_merge($inline, $size)));
        // Producer state annotations describe the capture, not the artwork.
        foreach ( iterator_to_array($svg->attributes) as $attribute ) {
            if ( str_starts_with($attribute->nodeName, CaptureEvidence::ATTRIBUTE_PREFIX) ) $svg->removeAttribute($attribute->nodeName);
        }

        $markup = SvgMaterializer::ensureSvgImageNamespace($this->svg->standaloneSvgMarkup($svg));

        // A class the state swaps has no rule left to match in the artwork.
        return preg_replace('/^(<svg\b[^>]*?)\sclass\s*=\s*(?:"[^"]*"|\'[^\']*\')/i', '$1', $markup) ?? $markup;
    }

    /**
     * The icon's definite box. A single definite side sets the other through
     * the viewBox, as it does for the source's inline SVG.
     *
     * @return array{width: string, height: string}|null
     */
    private function size(DOMElement $svg): ?array
    {
        $declarations = $this->styles->resolvedPresentationDeclarations($svg);
        $size = array();
        foreach ( array('width', 'height') as $property ) {
            $value = trim((string) ($declarations[ $property ] ?? $svg->getAttribute($property)));
            if ( is_numeric($value) ) $value .= 'px';
            $size[ $property ] = 1 === preg_match('/^\d+(?:\.\d+)?(?:px|rem)$/', $value) ? $value : $this->definiteLength($value, $svg);
        }
        $viewBox = preg_split('/[\s,]+/', trim($svg->getAttribute('viewBox') ?: $svg->getAttribute('viewbox'))) ?: array();
        $ratio = 4 === count($viewBox) && 0 < (float) $viewBox[2] && 0 < (float) $viewBox[3] ? (float) $viewBox[2] / (float) $viewBox[3] : null;
        foreach ( array('width' => 'height', 'height' => 'width') as $missing => $known ) {
            $given = strtolower(trim(CssValueInspector::withoutImportant((string) ($declarations[ $missing ] ?? $svg->getAttribute($missing)))));
            if ( null !== $size[ $missing ] || null === $size[ $known ] || null === $ratio || ! in_array($given, array('', 'auto'), true) ) continue;
            $px = CssLength::toPx($size[ $known ], $this->styles->typography()->documentRootFontSize($svg) ?? 16.0);
            if ( null !== $px ) $size[ $missing ] = CssLength::format(round('width' === $missing ? $px * $ratio : $px / $ratio, 3));
        }

        return isset($size['width'], $size['height']) ? $size : null;
    }

    /** A `calc()`, custom-property or font-relative length as positive pixels, or null. */
    private function definiteLength(string $value, DOMElement $svg): ?string
    {
        $resolved = trim($this->styles->customProperties->resolve(CssValueInspector::withoutImportant($value), $svg));
        if ( '' === $resolved || str_contains($resolved, 'var(') ) return null;
        $root = $this->styles->typography()->documentRootFontSize($svg);
        if ( null === $root && CssLength::rootRelative($resolved) ) return null;
        // The slot has no type size of its own, so `em` resolves here.
        $em = CssLength::toPx($this->styles->typography()->inheritedFontSize($svg), $root ?? 16.0);
        $px = CssLength::toPx($resolved, $root ?? 16.0, $em);

        return null !== $px && $px > 0 ? CssLength::format($px) : null;
    }

    /** The outermost element inside the control that holds nothing but icons. */
    private function branch(DOMElement $svg, DOMElement $control): DOMElement
    {
        $branch = $svg;
        for ( $node = $svg->parentNode; $node instanceof DOMElement && ! $node->isSameNode($control) && $this->holdsOnlyIcons($node); $node = $node->parentNode ) {
            $branch = $node;
        }

        return $branch;
    }

    private function holdsOnlyIcons(DOMElement $element): bool
    {
        if ( 'svg' === strtolower($element->tagName) ) return true;
        if ( in_array(strtolower($element->tagName), array('img', 'picture', 'video', 'canvas', 'iframe', 'input'), true) || $this->painted->paints($element) ) return false;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ? ! $this->holdsOnlyIcons($child) : XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent) ) return false;
        }

        return true;
    }

    /** @return list<DOMElement> The control's outermost SVGs. */
    public static function svgs(DOMElement $control): array
    {
        return array_values(array_filter(
            iterator_to_array($control->getElementsByTagName('svg')),
            static fn (DOMElement $svg): bool => ! SourceDom::hasAncestorTag($svg, array('svg'))
        ));
    }

    /**
     * What `$read` returns for the control in one state: its disclosure's own
     * attributes, any class or style a producer recorded for that state, and
     * the icon the capture saw in it.
     * The copy it reads stays connected, so rules addressing ancestors match.
     *
     * @param \Closure(DOMElement): list<array<string, mixed>> $read
     * @return list<array<string, mixed>>
     */
    private function inState(DOMElement $control, bool $open, \Closure $read): array
    {
        $icons = array_map($this->svg->capturedDisclosureIcon(...), self::svgs($control));
        $gained = $open ? $this->svg->capturedDisclosureClasses($control)['open'] : array();
        $recorded = static function (DOMElement $copy) use ($open, $read, $icons, $gained): array {
            if ( array() !== $gained ) $copy->setAttribute('class', SourceDom::mergeClassNames($copy->getAttribute('class'), ...$gained));
            $prefix = $open ? CaptureEvidence::DISCLOSURE_OPEN_PREFIX : CaptureEvidence::DISCLOSURE_CLOSED_PREFIX;
            foreach ( $copy->getElementsByTagName('*') as $element ) {
                foreach ( array('class', 'style') as $attribute ) {
                    if ( $element->hasAttribute($prefix . $attribute) ) $element->setAttribute($attribute, $element->getAttribute($prefix . $attribute));
                }
            }

            foreach ( self::svgs($copy) as $index => $svg ) {
                $icon = $icons[ $index ] ?? null;
                if ( null === $icon || $open !== $icon['open'] || null === $svg->ownerDocument ) continue;
                $svg->parentNode?->replaceChild($svg->ownerDocument->importNode($icon['svg'], true), $svg);
            }

            return $read($copy);
        };
        $result = SourceDisclosureState::read($control, $open, $recorded);
        $copy = $control->cloneNode(true);
        if ( null !== $result || ! $copy instanceof DOMElement || null === $control->parentNode ) return $result ?? array();
        $parent = $control->parentNode;
        $parent->replaceChild($copy, $control);
        try {
            return $recorded($copy);
        } finally {
            $parent->replaceChild($control, $copy);
        }
    }

    /** @param array<string, string> $declarations */
    private function css(array $declarations): string
    {
        return $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($declarations);
    }
}
