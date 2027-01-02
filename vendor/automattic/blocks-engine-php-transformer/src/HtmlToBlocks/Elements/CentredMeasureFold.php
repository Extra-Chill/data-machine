<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use DOMElement;

/**
 * A box whose only child is a centred measure holds that measure itself.
 *
 * A page section is often `<section class="band"><div class="wrap">`: the
 * section paints from edge to edge, the wrap caps and centres the content
 * (#8427). The wrap paints nothing, so all a reader sees of it is how far its
 * content sits from the section's edges. A cap of `K` leaves
 * `max(0px, 50% - K / 2)` on each side and a width of `100% - 2g` leaves `g`,
 * so inline padding on the section holds the same content box.
 *
 * Padding rather than core's constrained layout: that layout centres every
 * child with important margins, and would move children the source starts at
 * the wrap's left edge.
 *
 * The section keeps its element, name, paint and vertical padding. The wrap
 * must state nothing but its measure at any width, and every author rule must
 * reach the same elements without it.
 */
final class CentredMeasureFold
{
    /** The wrap's box, all of which the carrier restates. */
    private const MEASURE_PROPERTIES = array(
        'width', 'max-width', 'min-width', 'inline-size', 'max-inline-size', 'min-inline-size', 'box-sizing', 'display',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'margin-block', 'margin-block-start', 'margin-block-end', 'margin-inline', 'margin-inline-start', 'margin-inline-end',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'padding-block', 'padding-block-start', 'padding-block-end', 'padding-inline', 'padding-inline-start', 'padding-inline-end',
    );

    /** What the section's inner width and its content's place depend on. */
    private const SECTION_PROPERTIES = array(
        ...self::MEASURE_PROPERTIES,
        'float', 'position', 'border', 'border-width', 'border-style', 'border-inline', 'border-inline-width',
        'border-left', 'border-left-width', 'border-right', 'border-right-width', 'border-inline-start', 'border-inline-end',
        'columns', 'column-count', 'column-width', 'container', 'container-type',
        'background', 'background-origin', 'background-clip', '-webkit-background-clip',
    );

    private const SECTION_TAGS = array( 'section', 'div', 'article', 'aside' );

    private const MAX_CHECKS = 200000;

    private readonly ScreenAuthorRules $authorRules;
    private readonly RestatedWrapperIdentity $identity;

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly SourceBlockCreator $blocks,
        private readonly WrapperCoalescer $signals
    ) {
        $this->authorRules = new ScreenAuthorRules($session);
        $this->identity = new RestatedWrapperIdentity($session, $runtimeIslands);
    }

    /**
     * @param array<string, mixed> $childBlock The measure's group.
     * @return array<string, mixed>|null
     */
    public function fold(DOMElement $section, array $childBlock): ?array
    {
        if ( 'core/group' !== ($childBlock['blockName'] ?? null) || ! in_array(strtolower($section->tagName), self::SECTION_TAGS, true)
            || SourceDom::hasClass($section, 'wp-block-group') || $this->signals->isBindingAnchor($childBlock) ) return null;
        $measure = $this->signals->soleElementChildOf($section);
        if ( ! $measure instanceof DOMElement || ! $this->isPlainMeasure($measure) || ! $this->isOwnGroup($measure, $childBlock)
            || $this->signals->matchingSourceChild($section, $childBlock) !== $measure ) return null;
        foreach ( $section->childNodes as $node ) {
            if ( XML_TEXT_NODE === $node->nodeType && '' !== trim((string) $node->nodeValue) ) return null;
        }
        $css = $this->insets($section, $measure);
        if ( null === $css || ! $this->rulesAllow($section, $measure) || ! $this->rulesMatchAlikeWithout($section, $measure) ) return null;

        $carrier = $this->session->layoutGeometryState()->allocateCarrier('centred-measure' . "\n" . implode("\n", array_keys($css)) . "\n" . implode("\n", $css));
        $selector = '.' . $carrier . str_repeat(':not(#' . $carrier . ')', 1 + $this->paddingRuleIds($section));
        $rules = array();
        foreach ( $css as $media => $inset ) {
            $rule = $selector . '{padding-right:' . $inset . ';padding-left:' . $inset . '}';
            $rules[] = '' === $media ? $rule : '@media ' . $media . '{' . $rule . '}';
        }
        $this->session->layoutGeometryState()->registerRule($carrier, implode("\n", $rules));
        $attrs = $this->styleResolver->presentationAttributes($section);
        // The section's native padding is saved inline, where its zero sides
        // would win over the carrier's.
        if ( is_array($attrs['style']['spacing']['padding'] ?? null) ) unset($attrs['style']['spacing']['padding']['left'], $attrs['style']['spacing']['padding']['right']);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $carrier);

        return $this->blocks->createBlock('core/group', $attrs, ArrayField::array($childBlock, 'innerBlocks'), $section);
    }

    /** A `div` with nothing but classes: no id, script role or attribute anything reads. */
    private function isPlainMeasure(DOMElement $element): bool
    {
        if ( 'div' !== strtolower($element->tagName) || SourceDom::hasClass($element, 'wp-block-group') ) return false;
        foreach ( BoxTree::authoredAttributes($element) as $attribute ) {
            $name = strtolower($attribute->nodeName);
            if ( 'class' !== $name && ( ! str_starts_with($name, 'data-') || RestatedWrapperIdentity::DROP !== $this->identity->attributeUse($element, $name)[0] ) ) return false;
        }

        return ! $this->sourceElementClassifier->hasMotionStructureToken($element) && ! $this->runtimeIslands->isRuntimeDomTarget($element);
    }

    /**
     * Whether the group is the measure's own box, with nothing folded into it.
     *
     * @param array<string, mixed> $block
     */
    private function isOwnGroup(DOMElement $measure, array $block): bool
    {
        $attrs = ArrayField::array($block, 'attrs');
        if ( isset($attrs['tagName']) || isset($attrs['anchor']) || isset($attrs['layout']) ) return false;
        foreach ( array_diff(SourceDom::tokens((string) ($attrs['className'] ?? '')), SourceDom::classNames($measure)) as $class ) {
            if ( ! str_starts_with($class, 'blocks-engine-') && ! str_starts_with($class, 'be-') ) return false;
        }

        return true;
    }

    /**
     * The measure's distance from each side of the section, keyed by the
     * media query from which it applies. Null when some width does not reduce
     * to one inset, or when no width caps the content.
     *
     * @return array<string, string>|null
     */
    private function insets(DOMElement $section, DOMElement $measure): ?array
    {
        $css = array();
        $previous = null;
        $caps = false;
        foreach ( $this->authorRules->widthSamples($this->styleResolver->authorViewport->widthBreakpoints()) as [$media, $width] ) {
            if ( ! $this->sectionFillsItsParent($section, $width) ) return null;
            $inset = $this->insetOf($this->styleAt($measure, self::MEASURE_PROPERTIES, $width), $caps);
            if ( null === $inset ) return null;
            if ( $inset !== $previous ) $css[ $media ] = $previous = $inset;
        }

        return $caps ? $css : null;
    }

    /**
     * Whether the section is an ordinary block as wide as its containing
     * block, with no inline inset of its own. The percentages of its padding
     * then measure what the percentages of the measure did.
     */
    private function sectionFillsItsParent(DOMElement $section, float $width): bool
    {
        $parent = $section->parentNode;
        if ( ! $parent instanceof DOMElement || ! in_array($this->displayAt($parent, $width), array( 'block', 'flow-root', 'list-item' ), true)
            || ! in_array($this->displayAt($section, $width), array( 'block', 'flow-root' ), true) ) return false;
        $style = $this->styleAt($section, self::SECTION_PROPERTIES, $width);
        $margin = self::sides($style, 'margin');
        $padding = self::sides($style, 'padding');
        if ( null === $margin || null === $padding || array( '0', '0', '0', '0' ) !== array( $margin['left'], $margin['right'], $padding['left'], $padding['right'] ) ) return false;
        foreach ( $style as $property => $value ) {
            $plain = match ( true ) {
                in_array($property, array( 'width', 'inline-size', 'float', 'columns', 'column-count', 'column-width', 'container-type' ), true) => in_array($value, array( 'auto', 'none', 'normal' ), true),
                in_array($property, array( 'max-width', 'max-inline-size' ), true) => in_array($value, array( 'none', '100%' ), true),
                in_array($property, array( 'min-width', 'min-inline-size' ), true) => 'auto' === $value || CssValueInspector::isZeroLength($value),
                'position' === $property => in_array($value, array( 'static', 'relative', 'sticky' ), true),
                'container' === $property => ! str_contains($value, '/'),
                str_contains($property, 'background') => ! str_contains($value, 'content-box'),
                default => true,
            };
            if ( ! $plain ) return false;
        }

        return ! $this->hasInlineBorder($style);
    }

    /** @param array<string, string> $style */
    private function hasInlineBorder(array $style): bool
    {
        $widths = array( 'left' => '0', 'right' => '0' );
        foreach ( $style as $property => $value ) {
            if ( ! str_starts_with($property, 'border') || str_ends_with($property, '-style') ) continue;
            if ( 'border-width' === $property ) {
                $sides = CssValueInspector::expandBoxShorthand($value);
                $widths = array( 'left' => $sides[3], 'right' => $sides[1] );
                continue;
            }
            $value = preg_match('/(?:^|\s)(?:none|hidden|0(?:px)?)(?:\s|$)/', $value) ? '0' : $value;
            foreach ( str_contains($property, 'left') ? array( 'left' ) : (str_contains($property, 'right') ? array( 'right' ) : array( 'left', 'right' )) as $side ) $widths[ $side ] = $value;
        }

        return ! CssValueInspector::isZeroLength($widths['left']) || ! CssValueInspector::isZeroLength($widths['right']);
    }

    /**
     * @param array<string, string> $style
     * @param bool $caps Set when the style caps the content's width.
     */
    private function insetOf(array $style, bool &$caps): ?string
    {
        $margin = self::sides($style, 'margin');
        $padding = self::sides($style, 'padding');
        // A flow-root would keep its children's margins from collapsing out.
        if ( null === $margin || null === $padding || 'block' !== ($style['display'] ?? 'block')
            || array( 'auto', 'auto', '0', '0' ) !== array( $margin['left'], $margin['right'], $margin['top'], $margin['bottom'] )
            || array( '0', '0' ) !== array( $padding['top'], $padding['bottom'] )
            || $padding['left'] !== $padding['right'] || ! self::isAbsoluteLength($padding['left']) ) return null;
        foreach ( array( 'min-width', 'min-inline-size' ) as $property ) {
            if ( isset($style[ $property ]) && 'auto' !== $style[ $property ] && ! CssValueInspector::isZeroLength($style[ $property ]) ) return null;
        }
        $width = 'auto';
        $maximum = 'none';
        foreach ( $style as $property => $value ) {
            if ( 'width' === $property || 'inline-size' === $property ) $width = $value;
            if ( 'max-width' === $property || 'max-inline-size' === $property ) $maximum = $value;
        }
        $sides = array();
        $bounded = 'auto' === $width;
        foreach ( array( 'auto' === $width ? '' : $width, 'none' === $maximum ? '' : $maximum ) as $size ) {
            foreach ( '' === $size ? array() : self::terms($size) as $term ) {
                $side = self::sideOf($term);
                if ( null === $side ) return null;
                $bounded = $bounded || str_contains($term, '%');
                if ( '0' !== $side ) $sides[ $side ] = true;
            }
        }
        // A fixed width that may exceed its parent overflows to one side.
        if ( ! $bounded ) return null;
        $gutter = $padding['left'];
        if ( array() === $sides ) return '0' === $gutter ? '0px' : $gutter;
        $caps = true;
        $sides = array_keys($sides);
        if ( '0' === $gutter ) return self::largest(array( '0px', ...$sides ));
        if ( 'border-box' === ($style['box-sizing'] ?? 'content-box') ) return 'calc(' . $gutter . ' + ' . self::largest(array( '0px', ...$sides )) . ')';

        // The cap is the content's own width, so the gutter is part of the side.
        return 'auto' === $width ? self::largest(array( $gutter, ...$sides )) : null;
    }

    /** @param non-empty-list<string> $lengths */
    private static function largest(array $lengths): string
    {
        // Zero only matters where every other length can go below it.
        foreach ( $lengths as $length ) {
            if ( '0px' !== $length && ! str_contains($length, ' - ') ) {
                $lengths = array_values(array_diff($lengths, array( '0px' )));
                break;
            }
        }

        return 1 === count($lengths) ? $lengths[0] : 'max(' . implode(',', $lengths) . ')';
    }

    /** @return list<string> The widths whose smallest one is `$size`. */
    private static function terms(string $size): array
    {
        if ( ! preg_match('/^(min|calc)\((.*)\)$/s', $size, $match) ) return array( $size );
        $arguments = 'min' === $match[1] ? CssValueSplitter::splitTopLevel($match[2], array( ',' )) : array( $match[2] );

        return array_merge(...array_map(static fn (string $argument): array => self::terms(trim($argument)), $arguments));
    }

    /** What a centred box of this width leaves on each side; null when unread. */
    private static function sideOf(string $width): ?string
    {
        if ( preg_match('/^(\d+\.?\d*|\.\d+)(px|rem|vw)$/', $width, $match) ) return '50% - ' . self::half($match[1]) . $match[2];
        if ( ! preg_match('/^(\d+\.?\d*)%(?:\s+-\s+(\d+\.?\d*|\.\d+)(px|rem|vw))?$/', $width, $match) || (float) $match[1] > 100.0 ) return null;
        $share = self::half((string) (100.0 - (float) $match[1]));
        $length = isset($match[2]) ? self::half($match[2]) . $match[3] : '';
        if ( '0' === $share ) return '' === $length ? '0' : $length;

        return '' === $length ? $share . '%' : 'calc(' . $share . '% + ' . $length . ')';
    }

    private static function half(string $number): string
    {
        return rtrim(rtrim(number_format((float) $number / 2, 4, '.', ''), '0'), '.');
    }

    /** A length that is the same on the section as on its child. */
    private static function isAbsoluteLength(string $value): bool
    {
        return '0' === $value || 1 === preg_match('/^(?:\d+\.?\d*|\.\d+)(?:px|rem|vw)$/', $value)
            || ( 1 === preg_match('/^(?:min|max|clamp)\([^()]+\)$/', $value) && 1 !== preg_match('/%|-|\d(?!px|rem|vw)[a-z]/', $value) );
    }

    /**
     * Physical sides of one box property family, in cascade order.
     *
     * @param array<string, string> $style
     * @return array{top: string, right: string, bottom: string, left: string}|null
     */
    private static function sides(array $style, string $family): ?array
    {
        $targets = array(
            '' => array( 'top', 'right', 'bottom', 'left' ), '-top' => array( 'top' ), '-right' => array( 'right' ), '-bottom' => array( 'bottom' ), '-left' => array( 'left' ),
            '-block' => array( 'top', 'bottom' ), '-block-start' => array( 'top' ), '-block-end' => array( 'bottom' ),
            '-inline' => array( 'left', 'right' ), '-inline-start' => array( 'left' ), '-inline-end' => array( 'right' ),
        );
        $sides = array( 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0' );
        foreach ( $style as $property => $value ) {
            if ( ! str_starts_with($property, $family) || ! isset($targets[ substr($property, strlen($family)) ]) ) continue;
            if ( '' === $value ) return null;
            $suffix = substr($property, strlen($family));
            $lengths = array_combine(array( 'top', 'right', 'bottom', 'left' ), CssValueInspector::expandBoxShorthand($value));
            if ( '-block' === $suffix || '-inline' === $suffix ) {
                $lengths = array_combine($targets[ $suffix ], array( $lengths['top'], $lengths['right'] ));
            }
            foreach ( $targets[ $suffix ] as $side ) $sides[ $side ] = CssValueInspector::isZeroLength($lengths[ $side ]) ? '0' : $lengths[ $side ];
        }

        return $sides;
    }

    /**
     * @param list<string> $properties
     * @return array<string, string>
     */
    private function styleAt(DOMElement $element, array $properties, float $width): array
    {
        return array_map(
            fn (string $value): string => CssValueInspector::comparable(str_contains($value, 'var(') ? $this->styleResolver->customProperties->resolveAtViewport($value, $element, $width) : $value),
            $this->styleResolver->authorViewport->atViewport($element, $properties, $width)
        );
    }

    private function displayAt(DOMElement $element, float $width): string
    {
        return $this->styleAt($element, array( 'display' ), $width)['display'] ?? $this->styleResolver->defaultTagDisplay($element);
    }

    /**
     * Whether the measure's own rules state its box alone, at conditions a
     * media query on width can restate, and none of the section's rules pins
     * its inline padding or sizes it in a state.
     */
    private function rulesAllow(DOMElement $section, DOMElement $measure): bool
    {
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ( $this->authorRules->all() as $rule ) {
            if ( ! $rule['exact'] && ScreenAuthorRules::namesControlPartOrFocus($rule['authored']) ) continue;
            if ( ! $rule['parsed']['supported'] ) {
                foreach ( array_merge(SourceDom::classNames($section), SourceDom::classNames($measure)) as $class ) {
                    if ( str_contains($rule['selector'], $class) ) return false;
                }
                continue;
            }
            if ( '' === $rule['pseudo'] && $cache->matches($section, $rule['selector'], $rule['parsed'], true)['matches'] ) {
                $box = array_intersect_key($rule['declarations'], array_flip(self::SECTION_PROPERTIES));
                // Its colours may follow any condition; its box may not.
                unset($box['background'], $box['border'], $box['position'], $box['box-sizing']);
                if ( array() !== $box && ( ! $rule['exact'] || ! ScreenAuthorRules::dependOnlyOnWidth($rule['conditions']) ) ) return false;
                foreach ( $box as $property => $value ) {
                    if ( str_starts_with($property, 'padding') && CssValueInspector::isImportant($value) ) return false;
                }
            }
            if ( ! $cache->matches($measure, $rule['selector'], $rule['parsed'], true)['matches'] ) continue;
            $everywhere = '*' === $rule['selector'];
            foreach ( $rule['declarations'] as $property => $value ) {
                // What `*` states, every element inside states for itself.
                if ( $everywhere && ( '' !== $rule['pseudo'] ? 'content' !== $property : $this->isInheritedOrUnseen($property, $value) ) ) continue;
                if ( '' !== $rule['pseudo'] || ! $rule['exact'] ) return false;
                if ( in_array($property, self::MEASURE_PROPERTIES, true) ) {
                    if ( ! ScreenAuthorRules::dependOnlyOnWidth($rule['conditions']) ) return false;
                    continue;
                }
                if ( ! $this->isUnseen($property, $value) ) return false;
            }
        }

        return true;
    }

    private function isInheritedOrUnseen(string $property, string $value): bool
    {
        return str_starts_with($property, '--') || $this->isUnseen($property, $value)
            || 1 === preg_match('/^(?:color|font(?:-.+)?|line-height|letter-spacing|text-(?:align|rendering|size-adjust)|-webkit-(?:font-smoothing|tap-highlight-color|text-size-adjust)|-moz-osx-font-smoothing|scrollbar-.+)$/', $property);
    }

    /** A declaration that shows nothing on a box without borders, paint or animation. */
    private function isUnseen(string $property, string $value): bool
    {
        if ( preg_match('/^(?:border(?:-.+)?-color|border-radius|outline-color|(?:-webkit-|-moz-)?box-sizing|transition(?:-.+)?|animation-(?:duration|delay|iteration-count|timing-function)|scroll-behavior)$/', $property) ) return true;
        $value = trim((string) preg_replace('/\b(?:solid|none|currentcolor)\b/', '', CssValueInspector::comparable($value)));

        return 1 === preg_match('/^(?:border|outline)(?:-(?:top|right|bottom|left))?(?:-(?:width|style))?$/', $property)
            && ( '' === $value || CssValueInspector::isZeroLength($value) );
    }

    /**
     * Whether every author rule reaches the same elements once the measure's
     * children are the section's. Their order and neighbours do not change,
     * so only a rule that can read the lost level is tried.
     */
    private function rulesMatchAlikeWithout(DOMElement $section, DOMElement $measure): bool
    {
        $names = array_map(static fn (string $class): string => preg_quote($class, '/'), SourceDom::classNames($measure));
        $reads = '/[>*\[]|:has\(|:only-child|:empty|(?<![\w.#-])div(?![\w-])' . ( array() === $names ? '' : '|\.(?:' . implode('|', $names) . ')(?![\w-])' ) . '/i';
        $rules = array_values(array_filter(
            $this->authorRules->all(),
            static fn (array $rule): bool => $rule['parsed']['supported'] && 1 === preg_match('/[\s>+~]|:has\(/', $rule['selector']) && 1 === preg_match($reads, stripslashes($rule['selector']))
        ));
        if ( array() === $rules ) return true;
        $elements = SourceDom::descendantElements($measure);
        for ( $node = $section; $node instanceof DOMElement; $node = $node->parentNode ) $elements[] = $node;
        if ( count($rules) * count($elements) > self::MAX_CHECKS ) return false;

        $before = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $reached = array();
        foreach ( $rules as $index => $rule ) {
            foreach ( $elements as $position => $element ) $reached[ $index ][ $position ] = $before->matches($element, $rule['selector'], $rule['parsed'], true)['matches'];
        }
        $moved = iterator_to_array($measure->childNodes, false);
        foreach ( $moved as $node ) $section->insertBefore($node, $measure);
        $section->removeChild($measure);
        try {
            $after = new CssSelectorMatchCache();
            foreach ( $rules as $index => $rule ) {
                foreach ( $elements as $position => $element ) {
                    if ( $reached[ $index ][ $position ] !== $after->matches($element, $rule['selector'], $rule['parsed'], true)['matches'] ) return false;
                }
            }
        } finally {
            $section->insertBefore($measure, $moved[0] ?? null);
            foreach ( $moved as $node ) $measure->appendChild($node);
        }

        return true;
    }

    /** The most ids any author rule stating the section's padding carries. */
    private function paddingRuleIds(DOMElement $section): int
    {
        $ids = 0;
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ( $this->authorRules->all() as $rule ) {
            if ( '' !== $rule['pseudo'] || ! $rule['parsed']['supported'] || array() === preg_grep('/^padding/', array_keys($rule['declarations'])) ) continue;
            if ( $cache->matches($section, $rule['selector'], $rule['parsed'], true)['matches'] ) $ids = max($ids, CssSelectorMatcher::specificityCounts($rule['parsed'])['ids']);
        }

        return $ids;
    }
}
