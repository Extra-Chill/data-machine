<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use DOMElement;

/**
 * An empty disclosure indicator drawn entirely by CSS.
 *
 * A source toggle often marks its state with an empty element whose own box
 * (a bordered circle, a filled square) and `::before`/`::after` boxes (the
 * bars of a plus or a chevron) are the whole artwork. The element has no text
 * and no SVG, so it is not label content and it carries nothing core's
 * accordion heading can save: core saves its own icon slot instead. The
 * indicator's resolved box and pseudo-element boxes, closed and open, are
 * restated on that slot so the row keeps its indicator and its height.
 *
 * The bars may instead be two empty elements laid over each other in an empty
 * wrapper. The wrapper is then the indicator, and the slot's two generated
 * boxes draw its bars.
 *
 * The control, or an element that wraps only the control, may also draw the
 * indicator with its own `::before`/`::after`. There is no element for the slot
 * to stand in for then: core's toggle generates the same boxes again.
 *
 * The open state is resolved by the source's own disclosure state: the nearest
 * `<details>` with `open`, or the control with `aria-expanded="true"`.
 */
final class PaintedDisclosureIndicator
{
    /** The indicator's own box. */
    private const BOX_PROPERTIES = array(
        'box-sizing', 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-block', 'margin-inline',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'border', 'border-width', 'border-style', 'border-color',
        'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-left-radius', 'border-bottom-right-radius',
        'background', 'background-color', 'background-image', 'background-position', 'background-size', 'background-repeat', 'background-clip', 'background-origin',
        'box-shadow', 'outline', 'color', 'opacity', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'align-self', 'order',
        'transform', 'rotate', 'scale', 'translate', 'transform-origin',
        'transition', 'transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay',
    );

    /** A generated box's paint and placement. */
    private const PSEUDO_PROPERTIES = array(
        'content', 'display', 'position', 'inset', 'top', 'right', 'bottom', 'left',
        'box-sizing', 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'border', 'border-width', 'border-style', 'border-color',
        'border-top', 'border-right', 'border-bottom', 'border-left', 'border-radius',
        'background', 'background-color', 'background-image', 'background-position', 'background-size', 'background-repeat',
        'box-shadow', 'color', 'opacity', 'font', 'font-family', 'font-size', 'font-weight', 'line-height',
        'transform', 'rotate', 'scale', 'translate', 'transform-origin',
        'transition', 'transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay',
    );

    /** How a control's own generated box takes part in the control's layout. */
    private const GENERATED_PROPERTIES = array(
        'visibility', 'float', 'clear', 'vertical-align', 'z-index', 'pointer-events', 'aspect-ratio', 'overflow',
        'inset-block', 'inset-inline', 'inset-inline-start', 'inset-inline-end', 'inset-block-start', 'inset-block-end',
        'inline-size', 'block-size', 'margin-block', 'margin-inline', 'margin-block-start', 'margin-block-end', 'margin-inline-start', 'margin-inline-end',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'padding-block', 'padding-inline',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'align-self', 'justify-self', 'place-self', 'order',
        'grid-area', 'grid-column', 'grid-row', 'align-items', 'justify-content', 'text-align',
        'font-style', 'font-variant', 'font-feature-settings', 'font-variation-settings', 'letter-spacing', 'text-transform', 'white-space',
        'mask', 'mask-image', 'mask-size', 'mask-position', 'mask-repeat',
        '-webkit-mask', '-webkit-mask-image', '-webkit-mask-size', '-webkit-mask-position', '-webkit-mask-repeat',
        'clip-path', 'filter', 'background-clip', 'background-origin',
    );

    /** Plus, cross, chevron, arrow and triangle glyphs, which mark a toggle in any state. */
    private const INDICATOR_GLYPHS = '/^[+×‹›⁺−↑↓←→↕↖-↙⇧⇩⇨⌃⌄⌵▲-◅✕✖✚➔-➾❮❯❰❱➕⟨⟩⬅-⬇⮞⮟＋]$/u';

    /** The largest side, in pixels, of a box that still reads as an indicator. */
    private const INDICATOR_SIZE = 48.0;

    /** Properties whose open value the indicator restates when its state changes them. */
    private const STATEFUL_PROPERTIES = array(
        'background', 'background-color', 'background-image', 'border-color', 'color', 'opacity',
        'transform', 'rotate', 'scale', 'translate', 'content', 'display',
    );

    public function __construct(private readonly StyleResolver $styles)
    {
    }

    /**
     * Slot presentation for the control's painted indicator, or an empty array
     * when the control holds no single empty element that paints.
     *
     * A source may swap two elements with the state (a chevron pointing down,
     * another pointing up): the slot shows the one each state shows.
     *
     * @return array<string, string|list<DOMElement>> `closed`/`open` for the
     *   slot, `before_closed`/`before_open`/`after_closed`/`after_open` for its
     *   generated boxes, and the source `elements` the slot now paints.
     */
    public function presentation(DOMElement $control): array
    {
        $indicator = $this->indicator($control);
        if ( null === $indicator ) return array();
        $closed = $this->resolve($indicator);
        $elements = array($indicator);
        $open = $this->resolveOpen($control, $elements) ?? $closed;
        if ( array() === $closed['box'] && array() === $closed['before'] && array() === $closed['after'] ) return array();

        // Core fills its slot with a `+` glyph and sizes it in `em`; the glyph
        // is hidden and the source box replaces core's. Generated boxes keep
        // the indicator's own type size so their `em` lengths still resolve.
        $fontSize = $this->styles->typography()->authoredInheritedPropertyWinner($indicator, 'font-size');
        $fontSize = CssValueInspector::carriableDeclarationValue($this->styles->customProperties->resolve($fontSize, $indicator));
        $slot = array_merge(
            array('display' => 'block', 'position' => 'relative', 'box-sizing' => 'content-box', 'width' => 'auto', 'height' => 'auto', 'transform' => 'none', 'rotate' => 'none'),
            $closed['box'],
            array('font-size' => '0', 'line-height' => '0')
        );
        $states = array(
            'elements' => $elements,
            'closed' => $this->css($slot),
            // Core turns its slot on open; the source state decides instead.
            'open' => $this->css(array_merge(
                array('transform' => $slot['transform'], 'rotate' => $slot['rotate']),
                $this->changed($closed['box'], $open['box'])
            )),
        );
        foreach ( array('before', 'after') as $pseudo ) {
            if ( array() === $closed[ $pseudo ] && array() === $open[ $pseudo ] ) continue;
            $base = '' !== $fontSize && ! isset($closed[ $pseudo ]['font-size']) && ! isset($closed[ $pseudo ]['font']) ? array('font-size' => $fontSize) : array();
            // A glyph is drawn in the indicator's own type, usually an icon
            // font its class names; the slot would draw it in the label's.
            if ( ! isset($closed[ $pseudo ]['font']) && 1 !== preg_match('/^(["\'])\s*\1$/', trim($closed[ $pseudo ]['content'] ?? '""')) ) $base += $this->glyphType($indicator);
            $states[ $pseudo . '_closed' ] = $this->css(array_merge($base, $closed[ $pseudo ]));
            $states[ $pseudo . '_open' ] = $this->css($this->changed($closed[ $pseudo ], $open[ $pseudo ]));
        }

        return $states;
    }

    /**
     * The indicator the control, or an element that wraps only the control,
     * draws with its own generated boxes, closed and open; null when none of
     * them looks like a toggle indicator.
     *
     * `states` holds `before_closed`/`before_open`/`after_closed`/`after_open`
     * for core's toggle. `toggle` or `heading` is what core's element needs to
     * place them,
     * and `before_heading`/`after_heading` undo them on the heading itself.
     *
     * @param DOMElement $header The outermost element around the control inside its row.
     * @return array{owner: DOMElement, states: array<string, string>}|null
     */
    public function generatedByControl(DOMElement $control, DOMElement $header): ?array
    {
        $label = trim($control->textContent);
        for ( $owner = $control; $owner instanceof DOMElement && $label === trim($owner->textContent); $owner = $owner->parentNode ) {
            $boxes = $this->styles->mayGeneratePseudoElementBox($owner) ? $this->generatedIndicator($control, $owner, $header) : array();
            if ( array() !== $boxes ) return array('owner' => $owner, 'states' => $this->generatedStates($control, $owner, $header, $boxes));
            if ( $owner->isSameNode($header) ) break;
        }

        return null;
    }

    /**
     * The owner's generated boxes that draw the indicator, in both states.
     *
     * @return array<string, array{array<string, string>, array<string, string>}> Closed and open by pseudo-element.
     */
    private function generatedIndicator(DOMElement $control, DOMElement $owner, DOMElement $header): array
    {
        $depth = 0;
        for ( $node = $control; ! $node->isSameNode($owner) && $node->parentNode instanceof DOMElement; $node = $node->parentNode ) ++$depth;
        $row = $header->parentNode instanceof DOMElement && 'body' !== strtolower($header->parentNode->tagName) ? $header->parentNode : $header;
        $read = function (DOMElement $copy) use ($depth): array {
            for ( $element = $copy; 0 < $depth && $element->parentNode instanceof DOMElement; --$depth ) $element = $element->parentNode;

            return $this->generatedBoxes($element, array_merge(self::PSEUDO_PROPERTIES, self::GENERATED_PROPERTIES));
        };
        $closed = SourceDisclosureState::read($control, false, $read, $row);
        $open = SourceDisclosureState::read($control, true, $read, $row);
        if ( null === $closed || null === $open ) return array();

        $boxes = array();
        foreach ( array('before', 'after') as $pseudo ) {
            if ( $this->shows($closed[ $pseudo ]) || $this->shows($open[ $pseudo ]) ) $boxes[ $pseudo ] = array($closed[ $pseudo ], $open[ $pseudo ]);
        }
        $root = $this->styles->typography()->documentRootFontSize($owner) ?? 16.0;
        $em = CssLength::toPx($this->styles->typography()->inheritedFontSize($owner), $root) ?? $root;
        if ( isset($boxes['before'], $boxes['after']) && $this->crosses($boxes['before'][0], $boxes['after'][0], $root, $em) ) return $boxes;

        return array_filter($boxes, fn (array $states, string $pseudo): bool => $this->marksToggle($states[0], $states[1], 'after' === $pseudo, $root, $em), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param array<string, array{array<string, string>, array<string, string>}> $boxes
     * @return array<string, string>
     */
    private function generatedStates(DOMElement $control, DOMElement $owner, DOMElement $header, array $boxes): array
    {
        $states = array();
        $positioned = null;
        for ( $node = $owner; null === $positioned && $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( ! in_array($this->declared($node, array('position'))['position'] ?? 'static', array('static', 'initial', 'unset', 'revert'), true) ) $positioned = $node;
            if ( $node->isSameNode($header) ) break;
        }
        $absolute = in_array('absolute', array_column(array_merge(...array_values($boxes)), 'position'), true);
        if ( $absolute && null !== $positioned ) {
            // The offsets are measured from the control, or from around it.
            $states[ $positioned->isSameNode($control) ? 'toggle' : 'heading' ] = 'position:relative';
        }
        $wraps = ! $owner->isSameNode($control);
        foreach ( $boxes as $pseudo => [$closed, $open] ) {
            $base = array();
            if ( $wraps && ! isset($closed['font']) ) {
                // The box inherited the wrapper's type, not the control's.
                $base = $this->glyphType($owner);
                $size = $this->styles->typography()->inheritedFontSize($owner);
                $own = $closed['font-size'] ?? '';
                if ( 1 === preg_match('/^([\d.]+)(em|%)$/', $own, $relative) && '' !== $size ) {
                    $closed['font-size'] = 'calc(' . $size . ' * ' . ( (float) $relative[1] / ( '%' === $relative[2] ? 100 : 1 ) ) . ')';
                    if ( ( $open['font-size'] ?? '' ) === $own ) $open['font-size'] = $closed['font-size'];
                } elseif ( '' === $own && '' !== $size ) {
                    $base['font-size'] = $size;
                }
                $color = $this->styles->typography()->authoredInheritedPropertyWinner($owner, 'color');
                $color = CssValueInspector::carriableDeclarationValue($this->styles->customProperties->resolve($color, $owner));
                if ( '' !== $color ) $base['color'] = $color;
            }
            $states[ $pseudo . '_closed' ] = $this->css(array_merge($base, $closed));
            $states[ $pseudo . '_open' ] = $this->css($this->changed($closed, $open));
            if ( $wraps ) $states[ $pseudo . '_heading' ] = 'content:none';
        }

        return $states;
    }

    /** @param array<string, string> $box A generated box in one state. */
    private function shows(array $box): bool
    {
        if ( array() === $box || CssValueInspector::hidesBox($box) || ( is_numeric($box['opacity'] ?? '') && 0.0 === (float) $box['opacity'] ) ) return false;

        return '' !== self::contentText($box) || self::hasImage($box) || $this->fills($box) || array() !== self::paintedSides($box);
    }

    /**
     * Whether a generated box looks like a toggle indicator: a known glyph, a
     * chevron, a triangle or an image, or small artwork the state turns or
     * swaps. A rule, a bullet or a number does not.
     *
     * @param array<string, string> $closed
     * @param array<string, string> $open
     */
    private function marksToggle(array $closed, array $open, bool $after, float $root, float $em): bool
    {
        $changes = $this->shows($closed) && $this->shows($open) && self::artwork($closed) !== self::artwork($open);
        $box = $this->shows($closed) ? $closed : $open;
        $text = self::contentText($box);
        if ( '' !== $text ) {
            // Icon fonts draw their glyphs in the private use area.
            return $changes || 1 === preg_match(self::INDICATOR_GLYPHS, $text) || ( $after && 1 === preg_match('/^[\x{E000}-\x{F8FF}]$/u', $text) );
        }
        if ( str_contains(strtolower($box['content'] ?? ''), 'url(') ) return $after || $changes;
        foreach ( array($closed, $open) as $state ) {
            if ( $this->shows($state) && null === $this->size($state, $root, $em) ) return false;
        }
        if ( $changes ) return true;
        if ( self::hasImage($box) ) return $after;
        $sides = self::paintedSides($box);
        if ( $this->fills($box) || ! in_array(count($sides), array(1, 2), true) ) return false;
        // Two adjacent borders on a turned box, or a lone border of an empty one.
        $size = $this->size($box, $root, $em);
        if ( array(0.0, 0.0) === $size ) {
            return 1 === count($sides) && array() !== array_filter(CssValueInspector::borderSides($box), static fn (array $side): bool => 'none' !== $side['style'] && CssValueInspector::isTransparentColor($side['color']));
        }

        return 2 === count($sides) && 1 === array_sum($sides) % 2
            && 1 === preg_match('/(?:rotate|matrix)/', ( $box['transform'] ?? '' ) . ( isset($box['rotate']) && 'none' !== $box['rotate'] ? 'rotate' : '' ));
    }

    /**
     * Whether two thin boxes are the bars of a plus or a chevron.
     *
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    private function crosses(array $before, array $after, float $root, float $em): bool
    {
        $lying = array();
        foreach ( array($before, $after) as $bar ) {
            $size = '' === self::contentText($bar) && $this->shows($bar) ? $this->size($bar, $root, $em) : null;
            if ( null === $size || min($size) <= 0.0 || max($size) < 2 * min($size) ) return false;
            $lying[] = $size[0] > $size[1];
        }
        $turn = static fn (array $bar): array => array(1 === preg_match('/(?:rotate|matrix)[^)]*\)/', $bar['transform'] ?? '', $match) ? $match[0] : '', $bar['rotate'] ?? 'none');

        return $lying[0] !== $lying[1] || $turn($before) !== $turn($after);
    }

    /**
     * What a generated box draws and how it is turned. Colour is left out: a
     * change of colour alone also marks a decoration of the open row.
     *
     * @param array<string, string> $box
     * @return array<string, mixed>
     */
    private static function artwork(array $box): array
    {
        $images = array_flip(array('background', 'background-image', 'background-position', 'mask', 'mask-image', '-webkit-mask', '-webkit-mask-image', 'clip-path'));

        return array('content' => $box['content'] ?? '', 'transform' => $box['transform'] ?? 'none', 'rotate' => $box['rotate'] ?? 'none', 'scale' => $box['scale'] ?? 'none',
            'sides' => self::paintedSides($box), 'image' => self::hasImage($box) ? array_intersect_key($box, $images) : array());
    }

    /**
     * The box's width and height in pixels, borders included, or null when it
     * is larger than an indicator or follows the control's own size.
     *
     * @param array<string, string> $box
     * @return array{float, float}|null
     */
    private function size(array $box, float $root, float $em): ?array
    {
        $em = CssLength::toPx($box['font-size'] ?? '', $root, $em) ?? $em;
        $border = CssValueInspector::borderSides($box);
        $size = array();
        foreach ( array('width' => array('left', 'right', 'inline-size'), 'height' => array('top', 'bottom', 'block-size')) as $property => [$start, $end, $logical] ) {
            $value = $box[ $property ] ?? $box[ $logical ] ?? 'auto';
            if ( 'auto' === $value ) {
                if ( isset($box['inset']) || ( 'auto' !== ( $box[ $start ] ?? 'auto' ) && 'auto' !== ( $box[ $end ] ?? 'auto' ) ) ) return null;
                // An empty box in flow spans the line as a block and is empty otherwise.
                if ( 'width' === $property && 'block' === ( $box['display'] ?? '' ) && ! in_array($box['position'] ?? '', array('absolute', 'fixed'), true) && ! isset($box['float']) ) return null;
                $length = 0.0;
            } else {
                $length = CssLength::toPx($value, $root, $em);
            }
            if ( null === $length || $length > self::INDICATOR_SIZE ) return null;
            $size[] = $length;
        }
        // The borders alone draw an empty box; they must not make it a rule.
        foreach ( $border as $side ) {
            if ( ( CssLength::toPx($side['width'], $root, $em) ?? 0.0 ) > self::INDICATOR_SIZE ) return null;
        }

        return $size;
    }

    /** @param array<string, string> $box */
    private function fills(array $box): bool
    {
        foreach ( array('background', 'background-color') as $property ) {
            if ( isset($box[ $property ]) && CssValueInspector::backgroundPaints($box[ $property ]) ) return true;
        }

        return false;
    }

    /** @param array<string, string> $box */
    private static function hasImage(array $box): bool
    {
        $image = implode(' ', array_intersect_key($box, array_flip(array('content', 'background', 'background-image', 'mask', 'mask-image', '-webkit-mask', '-webkit-mask-image'))));

        return 1 === preg_match('/\burl\(|gradient\(/i', $image) || ( isset($box['clip-path']) && 'none' !== $box['clip-path'] );
    }

    /**
     * The sides, counted from the top, whose border paints.
     *
     * @param array<string, string> $box
     * @return list<int>
     */
    private static function paintedSides(array $box): array
    {
        $painted = array_filter(CssValueInspector::borderSides($box), static fn (array $side): bool => ! in_array($side['style'], array('', 'none', 'hidden'), true)
            && CssValueInspector::isNonZero($side['width']) && ! CssValueInspector::isTransparentColor($side['color']));

        return array_keys($painted);
    }

    /**
     * The text a generated box draws, without surrounding space.
     *
     * @param array<string, string> $box
     */
    private static function contentText(array $box): string
    {
        if ( 1 !== preg_match('/^(["\'])((?:\\\\.|(?!\1).)*)\1/su', trim($box['content'] ?? ''), $match) ) {
            return 1 === preg_match('/^(?:counters?|attr)\(/i', trim($box['content'] ?? '')) ? trim($box['content']) : '';
        }

        // The text presentation selector only keeps a glyph from being an emoji.
        return trim(str_replace(array("\u{FE0E}", "\u{FE0F}"), '', CssIdent::unescape($match[2])));
    }

    /**
     * The type the element passes on to a glyph its generated box draws.
     *
     * @return array<string, string>
     */
    private function glyphType(DOMElement $element): array
    {
        $type = array();
        foreach ( array('font-family' => '', 'font-weight' => '', 'font-style' => '', 'line-height' => 'normal') as $property => $default ) {
            $value = $this->styles->typography()->authoredInheritedPropertyWinner($element, $property);
            $value = CssValueInspector::carriableDeclarationValue($this->styles->customProperties->resolve($value, $element));
            if ( '' !== ( $value = '' !== $value ? $value : $default ) ) $type[ $property ] = $value;
        }

        return $type;
    }

    /** The control's one empty, visible element that paints a box or generated boxes. */
    private function indicator(DOMElement $control): ?DOMElement
    {
        $found = array();
        foreach ( $control->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || '' !== trim($element->textContent) ) continue;
            if ( in_array(strtolower($element->tagName), array('svg', 'img', 'picture', 'video', 'canvas', 'iframe', 'input', 'br', 'wbr', 'template', 'script', 'style'), true) ) continue;
            if ( null !== $element->firstElementChild ) continue;
            if ( CssValueInspector::hidesBox($this->styles->resolvedPresentationDeclarations($element)) ) continue;
            if ( ! $this->paints($element) ) continue;
            $found[] = $element;
        }
        if ( 2 !== count($found) ) return $found[0] ?? null;
        $wrapper = $found[0]->parentNode;

        return $wrapper instanceof DOMElement && ! $wrapper->isSameNode($control) && $found === $this->bars($wrapper) ? $wrapper : null;
    }

    /**
     * The two bars an empty wrapper lays over each other, or an empty array.
     *
     * A generated box of the slot stands in for a bar only when the bar is out
     * of flow, has no generated box of its own, and is placed by the wrapper:
     * the slot is positioned, so an offset that the source measures from an
     * outer box would move.
     *
     * @return list<DOMElement>
     */
    private function bars(DOMElement $wrapper): array
    {
        if ( '' !== trim($wrapper->textContent) || $this->styles->generatesPseudoElementBox($wrapper) ) return array();
        $positioned = ! in_array($this->declared($wrapper, array('position'))['position'] ?? 'static', array('static', 'initial', 'unset', 'revert'), true);
        $bars = array();
        foreach ( $wrapper->childNodes as $bar ) {
            if ( ! $bar instanceof DOMElement ) continue;
            if ( null !== $bar->firstElementChild || $this->styles->generatesPseudoElementBox($bar) ) return array();
            $placement = $this->declared($bar, array('position', 'inset', 'top', 'right', 'bottom', 'left'));
            if ( 'absolute' !== ( $placement['position'] ?? '' ) ) return array();
            unset($placement['position']);
            if ( ! $positioned && array() !== array_diff($placement, array('auto')) ) return array();
            $bars[] = $bar;
        }

        return 2 === count($bars) ? $bars : array();
    }

    /** Whether the element draws a box or generated boxes of its own. */
    public function paints(DOMElement $element): bool
    {
        if ( $this->styles->generatesPseudoElementBox($element) ) return true;
        $box = $this->declared($element, self::BOX_PROPERTIES);
        if ( ! CssValueInspector::isNonZero($box['width'] ?? '') || ! CssValueInspector::isNonZero($box['height'] ?? '') ) return false;
        foreach ( $box as $property => $value ) {
            if ( str_starts_with($property, 'background') && CssValueInspector::backgroundPaints($value) ) return true;
            if ( preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-width)?$/', $property) && CssValueInspector::isNonZero($value) && ! str_contains($value, 'none') ) return true;
        }

        return false;
    }

    /** @return array{box: array<string, string>, before: array<string, string>, after: array<string, string>} */
    private function resolve(DOMElement $indicator): array
    {
        $resolved = array('box' => $this->filledBox($indicator, $this->declared($indicator, self::BOX_PROPERTIES)), 'before' => array(), 'after' => array());
        if ( null !== $indicator->firstElementChild ) {
            // A bar without an offset sits where the wrapper aligns it.
            $layout = $this->declared($indicator, array('display', 'align-items', 'justify-content'));
            if ( in_array($layout['display'] ?? '', array('flex', 'inline-flex'), true) ) $resolved['box'] += $layout;
            foreach ( $this->bars($indicator) as $index => $bar ) {
                $resolved[ 0 === $index ? 'before' : 'after' ] = array('content' => '""') + $this->declared($bar, self::PSEUDO_PROPERTIES);
            }

            return $resolved;
        }

        return array_merge($resolved, $this->generatedBoxes($indicator, self::PSEUDO_PROPERTIES));
    }

    /**
     * The element's `::before` and `::after`; empty when it generates none.
     *
     * @param list<string> $properties
     * @return array{before: array<string, string>, after: array<string, string>}
     */
    private function generatedBoxes(DOMElement $element, array $properties): array
    {
        $resolved = array('before' => array(), 'after' => array());
        foreach ( array('before', 'after') as $pseudo ) {
            $declarations = $this->declared($element, $properties, $pseudo);
            $content = strtolower($declarations['content'] ?? '');
            if ( in_array($content, array('', 'none', 'normal'), true) ) continue;
            $resolved[ $pseudo ] = $declarations;
        }

        return $resolved;
    }

    /**
     * The indicator's box, sized by the elements it alone fills.
     *
     * A percentage size reads from a wrapper that core's slot does not have:
     * on the slot, `width:100%` would take the whole toggle.
     *
     * @param array<string, string> $box
     * @return array<string, string>
     */
    private function filledBox(DOMElement $indicator, array $box): array
    {
        for ( $parent = $indicator->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            $sized = array_intersect(array('width' => $box['width'] ?? '', 'height' => $box['height'] ?? ''), array('100%'));
            if ( array() === $sized || '' !== trim($parent->textContent) || 1 !== $parent->childElementCount ) break;
            $outer = $this->declared($parent, array('width', 'height', 'color'));
            $box = array_merge($box, array_intersect_key($outer, $sized)) + array_intersect_key($outer, array('color' => true));
        }

        return $box;
    }

    /**
     * The indicator resolved in its source's open state.
     *
     * @param list<DOMElement> $elements The closed indicator; the element the
     *   open state shows instead is added.
     * @return array{box: array<string, string>, before: array<string, string>, after: array<string, string>}|null
     */
    private function resolveOpen(DOMElement $control, array &$elements): ?array
    {
        $open = SourceDisclosureState::read($control, true, function (DOMElement $opened) use ($control, &$elements): ?array {
            // The open state may hide one bar; both still belong to the wrapper.
            $indicator = ( null === $elements[0]->firstElementChild ? $this->indicator($opened) : null )
                ?? SourceDisclosureState::counterpart($control, $opened, $elements[0]);
            if ( null === $indicator ) return null;
            $source = SourceDisclosureState::counterpart($opened, $control, $indicator);
            if ( null !== $source && ! $source->isSameNode($elements[0]) ) $elements[] = $source;

            return $this->resolve($indicator);
        });

        return $open;
    }

    /**
     * Author declarations at the reference viewport, weakest first, with
     * custom properties resolved and anything a rule cannot carry dropped.
     *
     * @param list<string> $properties
     * @return array<string, string>
     */
    private function declared(DOMElement $element, array $properties, string $pseudo = ''): array
    {
        $declarations = array();
        $resolved = $this->styles->authorViewport->atViewport($element, $properties, StyleResolver::DESKTOP_REFERENCE_WIDTH, pseudoElement: $pseudo);
        foreach ( $resolved as $property => $value ) {
            $value = CssValueInspector::carriableDeclarationValue($this->styles->customProperties->resolve($value, $element));
            if ( '' !== $value ) $declarations[ $property ] = $value;
        }

        return $declarations;
    }

    /**
     * The open declarations that differ from the closed ones. A stateful
     * property the open state drops returns to its initial value.
     *
     * @param array<string, string> $closed
     * @param array<string, string> $open
     * @return array<string, string>
     */
    private function changed(array $closed, array $open): array
    {
        $changed = array();
        foreach ( $open as $property => $value ) {
            if ( ( $closed[ $property ] ?? null ) !== $value ) $changed[ $property ] = $value;
        }
        foreach ( array_diff_key($closed, $open) as $property => $value ) {
            if ( in_array($property, self::STATEFUL_PROPERTIES, true) ) $changed[ $property ] = 'initial';
        }

        return $changed;
    }

    /** @param array<string, string> $declarations */
    private function css(array $declarations): string
    {
        return $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($declarations);
    }
}
