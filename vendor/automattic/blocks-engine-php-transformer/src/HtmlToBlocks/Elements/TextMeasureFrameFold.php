<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use DOMElement;

/**
 * Unpainted wrappers that only set a line of text's measure are that text
 * block's own box (#4397).
 *
 * A grid framework puts a section title in `<div class="container">` (a
 * capped, centred box) around `<div class="column">` (a gutter on each side)
 * around the title. Neither box paints, so all a reader sees of them is where
 * the title's content box sits. Each is a symmetric box, and symmetric boxes
 * nest into one: a cap of `K1` around a cap of `K2` with gutters `g` leaves
 * `min(available, K1, K2 + 2g) - 2g` for the text, centred. That is one box
 * with `max-width:min(K1, K2 + 2g)`, `padding-inline:g` and auto margins.
 *
 * The box is resolved from the author cascade on both sides of every
 * breakpoint and restated on the text block by one carrier, whose rule states
 * the whole box again wherever it changes. A vertical margin the wrappers
 * contained (a flex container, a table clearfix) becomes padding, so it still
 * cannot collapse with what follows. A chain folds only when that holds at
 * every width, and when no author rule matches differently once the wrappers
 * are gone, other than the text block's own box rules the carrier replaces.
 */
final class TextMeasureFrameFold
{
    /** The text's own box, all of which the carrier restates. */
    private const BOX_PROPERTIES = array(
        'width', 'max-width', 'min-width', 'box-sizing',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
    );

    /** What decides how a wrapper lays its box out. */
    private const FLOW_PROPERTIES = array( 'display', 'float', 'flex-direction', 'justify-content' );

    /** Properties that change nothing on a wrapper that paints nothing. */
    private const INERT_WRAPPER_PROPERTY = '/^(?:-webkit-box-(?:pack|align|orient|direction|sizing)|-moz-box(?:-.+)?|-ms-.+|-webkit-flex-wrap|flex-wrap|align-items|clear)$/';

    /** Properties of the text block that do not depend on its box. */
    private const TEXT_PROPERTY = '/^(?:--.+|font(?:-.+)?|color|line-height|letter-spacing|word-spacing|word-break|word-wrap|overflow-wrap|white-space|text-(?:align|transform|decoration(?:-.+)?|rendering|wrap|shadow)|-(?:webkit|moz)-(?:font-smoothing|osx-font-smoothing|box-sizing)|vertical-align|opacity)$/';

    private const TEXT_BLOCKS = array( 'core/paragraph', 'core/heading' );

    private const MAX_CHAIN = 6;

    private const MAX_CHECKED_ELEMENTS = 400;

    /** @var array<string, true> Carriers this fold allocated, replaced when a wider chain folds. */
    private array $carriers = array();

    private readonly ScreenAuthorRules $authorRules;

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly SourceBlockCreator $blocks,
        private readonly WrapperCoalescer $signals
    ) {
        $this->authorRules = new ScreenAuthorRules($session);
    }

    /**
     * The text block with its wrappers folded into it, or null when the
     * wrapper keeps its group.
     *
     * @param array<string, mixed> $childBlock
     * @return array<string, mixed>|null
     */
    public function fold(DOMElement $wrapper, array $childBlock): ?array
    {
        $textBlock = $childBlock;
        while ( 'core/group' === ($textBlock['blockName'] ?? null) && 1 === count(ArrayField::array($textBlock, 'innerBlocks')) ) {
            $textBlock = $textBlock['innerBlocks'][0];
        }
        if ( ! in_array($textBlock['blockName'] ?? null, self::TEXT_BLOCKS, true) || $this->signals->isBindingAnchor($textBlock)
            // A native spacing value on the block would outrank the carrier.
            || isset($textBlock['attrs']['style']['spacing']) || isset($textBlock['attrs']['style']['dimensions']) ) {
            return null;
        }
        $chain = array();
        $text = $wrapper;
        do {
            if ( count($chain) >= self::MAX_CHAIN || ! $this->isPlainWrapper($text) ) return null;
            $chain[] = $text;
            $text = $this->signals->soleElementChildOf($text);
            if ( ! $text instanceof DOMElement ) return null;
        } while ( $this->signals->matchingSourceChild($chain[ count($chain) - 1 ], $textBlock) !== $text );

        if ( 'block' !== $this->styleResolver->defaultTagDisplay($text) || ! $this->declaresOnly($text, self::TEXT_PROPERTY, array_merge(self::BOX_PROPERTIES, array( 'display' ))) ) {
            return null;
        }
        foreach ( $chain as $element ) {
            if ( ! $this->declaresOnly($element, self::INERT_WRAPPER_PROPERTY, array_merge(self::BOX_PROPERTIES, self::FLOW_PROPERTIES)) ) return null;
        }
        $css = $this->restatedBox($chain, $text);
        if ( null === $css || ! $this->rulesMatchAlikeWithout($chain, $text) ) {
            return null;
        }

        $carrier = $this->session->layoutGeometryState()->allocateCarrier('text-measure-frame' . "\n" . implode("\n", $css));
        $this->carriers[ $carrier ] = true;
        $selector = '.' . $carrier . str_repeat(':not(#' . $carrier . ')', 1 + $this->boxRuleIds($text));
        $this->session->layoutGeometryState()->registerRule($carrier, implode("\n", array_map(
            static fn (string $media, string $box): string => '' === $media ? $selector . '{' . $box . '}' : '@media ' . $media . '{' . $selector . '{' . $box . '}}',
            array_keys($css),
            $css
        )));
        $attrs = ArrayField::array($textBlock, 'attrs');
        $kept = array_filter(SourceDom::tokens((string) ($attrs['className'] ?? '')), fn (string $class): bool => ! isset($this->carriers[ $class ]));
        $attrs['className'] = SourceDom::mergeClassNames(implode(' ', $kept), $carrier);
        if ( 'core/paragraph' === $textBlock['blockName'] && ! array_key_exists('content', $attrs) && null !== ($content = BlockFactory::paragraphContent($textBlock)) ) {
            $attrs['content'] = $content;
        }

        return $this->blocks->createBlock((string) $textBlock['blockName'], $attrs, ArrayField::array($textBlock, 'innerBlocks'), $text);
    }

    /** A `div` that is nothing but a box: no id, attribute, text or script role. */
    private function isPlainWrapper(DOMElement $element): bool
    {
        if ( 'div' !== strtolower($element->tagName) || SourceDom::hasClass($element, 'wp-block-group') ) return false;
        foreach ( BoxTree::authoredAttributes($element) as $attribute ) {
            if ( ! in_array(strtolower($attribute->nodeName), array( 'class', 'style' ), true) ) return false;
        }
        foreach ( $element->childNodes as $node ) {
            if ( XML_TEXT_NODE === $node->nodeType && '' !== trim((string) $node->nodeValue) ) return false;
        }

        return ! $this->sourceElementClassifier->hasMotionStructureToken($element) && ! $this->runtimeIslands->isRuntimeDomTarget($element);
    }

    /**
     * Whether every declaration the author states on the element, at any
     * width, is one the fold accounts for. A border must have no width.
     *
     * @param list<string> $accounted
     */
    private function declaresOnly(DOMElement $element, string $inert, array $accounted): bool
    {
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, null) as $property => $values ) {
            foreach ( $values as $value ) {
                // An important box declaration would outrank the carrier.
                if ( in_array($property, $accounted, true) ) {
                    if ( CssValueInspector::isImportant($value) ) return false;
                    continue;
                }
                if ( preg_match($inert, $property) ) continue;
                $value = CssValueInspector::comparable($value);
                if ( preg_match('/^(?:border(?:-(?:top|right|bottom|left))?(?:-(?:width|style))?|outline(?:-(?:width|style))?)$/', $property)
                    && (in_array($value, array( 'none', 'hidden' ), true) || CssValueInspector::isZeroLength(trim((string) preg_replace('/\b(?:none|solid)\b/', '', $value)))) ) continue;
                if ( ('position' === $property && 'static' === $value) || ('overflow' === $property && 'visible' === $value) ) continue;

                return false;
            }
        }

        return true;
    }

    /**
     * The folded box at every width: declarations keyed by the media query
     * from which they apply, the first under no query. Null when some width
     * does not reduce to one symmetric box, or when no wrapper sets a measure.
     *
     * @param non-empty-list<DOMElement> $chain
     * @return array<string, string>|null
     */
    private function restatedBox(array $chain, DOMElement $text): ?array
    {
        $samples = $this->authorRules->widthSamples($this->styleResolver->authorViewport->widthBreakpoints());
        $css = array();
        $previous = null;
        $setsMeasure = false;
        foreach ( $samples as [$media, $width] ) {
            $box = $this->boxAt($chain, $text, $width, $setsMeasure);
            if ( null === $box ) return null;
            if ( $box === $previous ) continue;
            $css[ $media ] = $previous = $box;
        }

        return $setsMeasure ? $css : null;
    }

    /** @param non-empty-list<DOMElement> $chain */
    private function boxAt(array $chain, DOMElement $text, float $width, bool &$setsMeasure): ?string
    {
        $parent = $chain[0]->parentNode;
        if ( ! $parent instanceof DOMElement || ! in_array($this->displayAt($parent, $width), array( 'block', 'flow-root', 'list-item' ), true) ) return null;
        $cap = null;
        $inset = 0.0;
        $inFlex = false;
        $contained = array( 'top' => false, 'bottom' => false );
        $isolates = false;
        foreach ( array_merge($chain, array( $text )) as $element ) {
            $style = $this->styleResolver->authorViewport->atViewport($element, array_merge(self::BOX_PROPERTIES, self::FLOW_PROPERTIES), $width);
            $box = $this->symmetricBox($style);
            if ( null === $box ) return null;
            // A paragraph or heading with no stated margin takes the browser's.
            if ( 'div' !== strtolower($element->tagName) && ! $box['states_margins'] ) return null;
            // A flex item is blockified and never floats.
            if ( ! $inFlex && 'none' !== CssValueInspector::comparable($style['float'] ?? 'none') ) return null;
            $display = $this->displayAt($element, $width);
            if ( ! in_array($display, $element === $text ? array( 'block' ) : array( 'block', 'flow-root', 'flex' ), true)
                && ! ($inFlex && 'inline' === $display && $element !== $text) ) return null;
            // A full-width box fills its container only when nothing is added
            // outside that width, unless it is a flex item, which shrinks.
            if ( $inFlex ? ! $box['full'] : $box['full'] && ($box['margin'] > 0.0 || ($box['padding'] > 0.0 && ! $box['border_box'])) ) return null;
            $inset += $box['margin'];
            if ( null !== $box['cap'] ) {
                $outerCap = $box['cap'] + ($box['border_box'] ? 0.0 : 2 * $box['padding']) + 2 * $inset;
                if ( null === $cap || $outerCap < $cap ) {
                    // Only auto margins centre a box narrower than its container.
                    if ( ! $box['centred'] ) return null;
                    $cap = $outerCap;
                }
            }
            $inset += $box['padding'];
            if ( $element === $text ) break;
            if ( '0' !== $box['top'] || '0' !== $box['bottom'] || '0' !== $box['padding-top'] || '0' !== $box['padding-bottom'] ) return null;
            $setsMeasure = $setsMeasure || null !== $cap || $inset > 0.0;

            $inFlex = 'flex' === $display;
            if ( $inFlex && (! in_array(CssValueInspector::comparable($style['flex-direction'] ?? 'row'), array( 'row' ), true)
                || ! in_array(CssValueInspector::comparable($style['justify-content'] ?? 'normal'), array( 'normal', 'flex-start', 'start', 'left', 'center' ), true)) ) return null;
            $generated = $this->generatedTables($element, $width);
            if ( null === $generated ) return null;
            $isolates = $isolates || 'block' !== $display;
            foreach ( $contained as $side => $is ) $contained[ $side ] = $is || $isolates || $generated[ $side ];
        }
        // Lines beside a float shorten in an ordinary block, not in a box that
        // holds its own formatting context.
        if ( $isolates && $this->followsFloat($chain[0], $width) ) return null;

        $padding = array( 'top' => $box['padding-top'], 'bottom' => $box['padding-bottom'] );
        $margin = array( 'top' => $box['top'], 'bottom' => $box['bottom'] );
        foreach ( $contained as $side => $is ) {
            if ( ! $is || '0' === $margin[ $side ] ) continue;
            if ( str_starts_with($margin[ $side ], '-') ) return null;
            $padding[ $side ] = '0' === $padding[ $side ] ? $margin[ $side ] : 'calc(' . $margin[ $side ] . ' + ' . $padding[ $side ] . ')';
            $margin[ $side ] = '0';
        }
        $inline = 0.0 === $inset ? '0' : self::number($inset) . 'px';

        return 'box-sizing:border-box;width:auto;min-width:0;max-width:' . (null === $cap ? 'none' : self::number($cap) . 'px')
            . ';margin:' . $margin['top'] . ' auto ' . $margin['bottom'] . ';padding:' . $padding['top'] . ' ' . $inline . ' ' . $padding['bottom'];
    }

    private function displayAt(DOMElement $element, float $width): string
    {
        return CssValueInspector::comparable($this->styleResolver->authorViewport->atViewport($element, array( 'display' ), $width)['display'] ?? $this->styleResolver->defaultTagDisplay($element));
    }

    /**
     * The element's box when both sides are alike and stated in pixels, with
     * its vertical margin and padding as authored; null for any other box.
     *
     * @param array<string, string> $style
     * @return array{margin: float, centred: bool, padding: float, cap: ?float, full: bool, border_box: bool, states_margins: bool, top: string, bottom: string, padding-top: string, padding-bottom: string}|null
     */
    private function symmetricBox(array $style): ?array
    {
        $sides = array();
        foreach ( $style as $property => $value ) {
            if ( ! preg_match('/^(margin|padding)(?:-(top|right|bottom|left))?$/', $property, $match) ) continue;
            $value = CssValueInspector::comparable($value);
            foreach ( isset($match[2]) ? array( $match[2] => $value ) : array_combine(array( 'top', 'right', 'bottom', 'left' ), CssValueInspector::expandBoxShorthand($value)) as $side => $length ) {
                $sides[ $match[1] ][ $side ] = CssValueInspector::isZeroLength($length) ? '0' : $length;
            }
        }
        $margin = ($sides['margin'] ?? array()) + array( 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0' );
        $padding = ($sides['padding'] ?? array()) + array( 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0' );
        foreach ( array( $margin['top'], $margin['bottom'], $padding['top'], $padding['bottom'] ) as $length ) {
            if ( '0' !== $length && ! preg_match('/^-?(?:\d+\.?\d*|\.\d+)(?:px|r?em)$/', $length) ) return null;
        }
        $centred = 'auto' === $margin['left'] && 'auto' === $margin['right'];
        $gutter = $centred ? 0.0 : self::pixels($margin['left']);
        $inline = self::pixels($padding['left']);
        $width = CssValueInspector::comparable($style['width'] ?? 'auto');
        $maximum = CssValueInspector::comparable($style['max-width'] ?? 'none');
        $cap = in_array($maximum, array( 'none', '100%' ), true) ? null : self::pixels($maximum);
        if ( null === $gutter || null === $inline || $margin['left'] !== $margin['right'] || $padding['left'] !== $padding['right']
            || (null === $cap && ! in_array($maximum, array( 'none', '100%' ), true))
            || ! in_array($width, array( 'auto', '100%' ), true)
            || ! in_array(CssValueInspector::comparable($style['min-width'] ?? 'auto'), array( 'auto', '0', '0px' ), true) ) {
            return null;
        }

        return array(
            'margin' => $gutter, 'centred' => $centred, 'padding' => $inline, 'cap' => $cap, 'full' => '100%' === $width,
            'border_box' => 'border-box' === CssValueInspector::comparable($style['box-sizing'] ?? 'content-box'),
            'states_margins' => isset($sides['margin']['top'], $sides['margin']['bottom']),
            'top' => $margin['top'], 'bottom' => $margin['bottom'], 'padding-top' => $padding['top'], 'padding-bottom' => $padding['bottom'],
        );
    }

    /**
     * Which sides of the wrapper a generated box closes off, so the text's
     * margin cannot pass it: a `display:table` clearfix does, an empty block
     * does not. Null when the wrapper generates anything with a size.
     *
     * @return array{top: bool, bottom: bool}|null
     */
    private function generatedTables(DOMElement $element, float $width): ?array
    {
        $closes = array();
        foreach ( array( 'top' => 'before', 'bottom' => 'after' ) as $side => $pseudo ) {
            $style = $this->styleResolver->authorViewport->atViewport($element, array( 'content', 'display' ), $width, pseudoElement: $pseudo);
            $content = trim(CssValueInspector::withoutImportant($style['content'] ?? 'none'));
            $closes[ $side ] = false;
            if ( in_array(strtolower($content), array( 'none', 'normal' ), true) ) continue;
            if ( ! preg_match('/^(["\'])\s*\1$/', $content) ) return null;
            $display = CssValueInspector::comparable($style['display'] ?? 'inline');
            if ( ! in_array($display, array( 'table', 'block' ), true) ) return null;
            $closes[ $side ] = 'table' === $display;
        }

        return $closes;
    }

    private function followsFloat(DOMElement $element, float $width): bool
    {
        for ( $node = $element; $node instanceof DOMElement && 'body' !== strtolower($node->tagName); $node = $node->parentNode ) {
            for ( $sibling = $node->previousSibling; null !== $sibling; $sibling = $sibling->previousSibling ) {
                if ( $sibling instanceof DOMElement && 'none' !== CssValueInspector::comparable($this->styleResolver->authorViewport->atViewport($sibling, array( 'float' ), $width)['float'] ?? 'none') ) return true;
            }
        }

        return false;
    }

    /**
     * Whether every author rule reaches the same elements once the text takes
     * the wrappers' place. The text may only lose rules that state its box,
     * which the carrier restates. A rule about a wrapper itself must state
     * its resting box or its empty generated boxes, which leave with it.
     *
     * @param non-empty-list<DOMElement> $chain
     */
    private function rulesMatchAlikeWithout(array $chain, DOMElement $text): bool
    {
        $wrapper = $chain[0];
        $parent = $wrapper->parentNode;
        $inner = $text->parentNode;
        if ( ! $parent instanceof DOMElement || ! $inner instanceof DOMElement ) return false;
        $before = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $matches = static fn (array $rule, DOMElement $element, CssSelectorMatchCache $cache): bool => $cache->matches($element, $rule['selector'], $rule['parsed'], true)['matches'];

        $wrapperClasses = array_merge(...array_map(SourceDom::classNames(...), $chain));
        foreach ( $this->authorRules->all() as $rule ) {
            if ( ! $rule['parsed']['supported'] ) {
                // Unreadable even without its states: fold only if it cannot be about the wrappers.
                foreach ( $wrapperClasses as $class ) if ( str_contains($rule['selector'], $class) ) return false;
                continue;
            }
            $statesBox = array() !== array_intersect(array_keys($rule['declarations']), array_merge(self::BOX_PROPERTIES, self::FLOW_PROPERTIES, array( 'content' )));
            foreach ( array_merge($chain, array( $text )) as $element ) {
                if ( ! $matches($rule, $element, $before) ) continue;
                if ( ! $rule['exact'] && ($element !== $text || $statesBox) ) return false;
                if ( '' !== $rule['pseudo'] ) {
                    // The text keeps its own generated boxes, in the same content box.
                    if ( $element !== $text && ! $this->isEmptyGeneratedBox($rule['declarations']) ) return false;
                    if ( $element === $text ) continue;
                }
                if ( $statesBox && ! ScreenAuthorRules::dependOnlyOnWidth($rule['conditions']) ) return false;
            }
        }

        $textElements = array_merge(array( $text ), SourceDom::descendantElements($text));
        $around = array();
        for ( $node = $parent; $node instanceof DOMElement; $node = $node->parentNode ) $around[] = $node;
        foreach ( $parent->childNodes as $sibling ) {
            if ( $sibling instanceof DOMElement && $sibling !== $wrapper ) $around = array_merge($around, array( $sibling ), SourceDom::descendantElements($sibling));
        }
        if ( count($textElements) + count($around) > self::MAX_CHECKED_ELEMENTS ) return false;
        $reached = array();
        foreach ( $this->authorRules->all() as $index => $rule ) {
            if ( ! $rule['parsed']['supported'] ) continue;
            foreach ( $rule['relational'] ? array_merge($textElements, $around) : $textElements as $position => $element ) $reached[ $index ][ $position ] = $matches($rule, $element, $before);
        }

        $next = $text->nextSibling;
        $parent->insertBefore($text, $wrapper);
        $parent->removeChild($wrapper);
        try {
            $after = new CssSelectorMatchCache();
            foreach ( $this->authorRules->all() as $index => $rule ) {
                foreach ( $reached[ $index ] ?? array() as $position => $matched ) {
                    $element = $textElements[ $position ] ?? $around[ $position - count($textElements) ];
                    if ( $matched === $matches($rule, $element, $after) ) continue;
                    if ( $element === $text && $matched && $rule['exact'] && '' === $rule['pseudo'] && array() === array_diff(array_keys($rule['declarations']), self::BOX_PROPERTIES) ) continue;

                    return false;
                }
            }
        } finally {
            $parent->insertBefore($wrapper, $text);
            $inner->insertBefore($text, $next);
        }

        return true;
    }

    /** @param array<string, string> $declarations */
    private function isEmptyGeneratedBox(array $declarations): bool
    {
        foreach ( $declarations as $property => $value ) {
            if ( in_array($property, array( 'content', 'display', 'clear', 'box-sizing', '-webkit-box-sizing', '-moz-box-sizing', 'visibility' ), true) || str_starts_with($property, '--') ) continue;
            if ( ! preg_match('/^(?:width|height|line-height|font-size|margin|padding|border)$/', $property) || CssValueInspector::isNonZero(CssValueInspector::comparable($value)) ) return false;
        }

        return true;
    }

    /** The most ids any author rule stating the text's box carries. */
    private function boxRuleIds(DOMElement $text): int
    {
        $ids = 0;
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ( $this->authorRules->all() as $rule ) {
            if ( '' !== $rule['pseudo'] || ! $rule['parsed']['supported'] || array() === array_intersect(array_keys($rule['declarations']), self::BOX_PROPERTIES) ) continue;
            if ( $cache->matches($text, $rule['selector'], $rule['parsed'], true)['matches'] ) $ids = max($ids, CssSelectorMatcher::specificityCounts($rule['parsed'])['ids']);
        }

        return $ids;
    }

    private static function pixels(string $length): ?float
    {
        if ( CssValueInspector::isZeroLength($length) ) return 0.0;

        return preg_match('/^(\d+\.?\d*|\.\d+)px$/', $length, $match) ? (float) $match[1] : null;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
