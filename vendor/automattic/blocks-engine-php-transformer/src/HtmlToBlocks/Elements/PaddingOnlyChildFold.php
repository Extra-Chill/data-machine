<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use DOMElement;

/**
 * A box whose only child states nothing but padding takes that padding.
 *
 * A page section is often `<section class="band"><div class="gutter">`: the
 * section paints, the gutter keeps its content off the page's edges. A block
 * child fills its parent, so when the outer box has no padding and no size
 * of its own the two border boxes coincide inside its border, and the inner
 * padding holds the same content at the same place as the outer box's own.
 *
 * Folds only where the capture shows the two boxes coincide. The outer box
 * keeps its element, paint and classes. The author's own
 * padding rules, conditional ones included, reach it through the inner
 * box's classes. It is the inverse of {@see WrapperCoalescer}'s padding
 * shell, whose wrapper is the box that states only padding.
 */
final class PaddingOnlyChildFold
{
    private const PADDING = '/^padding(?:-(?:top|right|bottom|left|inline|block)(?:-(?:start|end))?)?$/';

    /** What the outer box may state: none of it depends on where its padding is. */
    private const OUTER_PROPERTY = '/^(?:background-color|color|font(?:-.+)?|line-height|letter-spacing|text-(?:align|transform)|margin(?:-.+)?|border(?:-.+)?|box-shadow|opacity|z-index|(?:-webkit-|-moz-)?box-sizing)$/';

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly SourceBlockCreator $blocks,
        private readonly WrapperCoalescer $signals
    ) {
    }

    /**
     * @param array<string, mixed> $childBlock
     * @return array<string, mixed>|null
     */
    public function fold(DOMElement $box, array $childBlock): ?array
    {
        $tag = strtolower($box->tagName);
        if ( 'core/group' !== ($childBlock['blockName'] ?? null) || ! in_array($tag, array( 'div', 'section' ), true) || $this->signals->isBindingAnchor($childBlock) ) return null;
        $own = ArrayField::array($childBlock, 'attrs');
        if ( isset($own['tagName']) || isset($own['anchor']) || isset($own['layout']) ) return null;
        $child = $this->signals->soleElementChildOf($box);
        // The child's group is the child's own box, not one folded into it.
        if ( ! $child instanceof DOMElement || $this->signals->matchingSourceChild($box, $childBlock) !== $child ) return null;
        if ( ! $this->isPlain($box, $tag) || ! $this->isPlain($child, 'div') || $this->signals->isStructuralLayoutElement($box) ) return null;
        foreach ( $box->childNodes as $node ) {
            if ( XML_TEXT_NODE === $node->nodeType && '' !== trim((string) $node->nodeValue) ) return null;
        }
        if ( ! $this->boxesCoincide($box, $child) || ! $this->rulesAllow($box, $child) || ! $this->signals->selectorMatchingSurvivesWrapperCoalescing($box, $child, true, 'div' === $tag ? null : $tag) ) return null;

        $outer = $this->styleResolver->presentationAttributes($box);
        $attrs = array_replace_recursive($outer, $own);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($outer['className'] ?? ''), (string) ($own['className'] ?? ''), SourceDom::attr($box, 'class'));
        if ( 'div' !== $tag ) $attrs['tagName'] = $tag;

        return $this->blocks->createBlock('core/group', array_filter($attrs, static fn (mixed $value): bool => ! is_string($value) || '' !== trim($value)), ArrayField::array($childBlock, 'innerBlocks'), $child);
    }

    /** Whether the capture shows both boxes on the same border box at every viewport. */
    private function boxesCoincide(DOMElement $box, DOMElement $child): bool
    {
        $evidence = $this->session->boxTreeWrapperEvidence();
        $outer = $evidence->renderedBoxes($box) ?? array();
        $inner = $evidence->renderedBoxes($child) ?? array();
        $outerPlaces = $evidence->renderedPlacement($box) ?? array();
        $innerPlaces = $evidence->renderedPlacement($child) ?? array();
        if ( array() === $outer || array() === $outerPlaces || count($outer) !== count($inner) || array_keys($outerPlaces) !== array_keys($innerPlaces) ) return false;
        foreach ( $outer as $index => $bounds ) {
            foreach ( array( 'viewport', 'left', 'width' ) as $axis ) {
                if ( abs($bounds[ $axis ] - $inner[ $index ][ $axis ]) > 0.5 ) return false;
            }
        }
        foreach ( $outerPlaces as $viewport => $place ) {
            foreach ( array( 'top', 'bottom' ) as $edge ) {
                if ( abs($place[ $edge ] - $innerPlaces[ $viewport ][ $edge ]) > 0.5 ) return false;
            }
        }

        return true;
    }

    private function isPlain(DOMElement $element, string $tag): bool
    {
        if ( $tag !== strtolower($element->tagName) || SourceDom::hasClass($element, 'wp-block-group') ) return false;
        foreach ( BoxTree::authoredAttributes($element) as $attribute ) {
            if ( 'class' !== strtolower($attribute->nodeName) ) return false;
        }

        return ! $this->sourceElementClassifier->hasMotionStructureToken($element) && ! $this->runtimeIslands->isRuntimeDomTarget($element);
    }

    /**
     * Whether the child states padding and nothing else, and the box nothing
     * that padding of its own would change, under any condition or state. A
     * rule that reaches both (a reset) already gave way to the child's.
     */
    private function rulesAllow(DOMElement $box, DOMElement $child): bool
    {
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        $pads = false;
        foreach ( $this->session->authorStyleAnalysis()->styleRules() as $rule ) {
            $declarations = ArrayField::array($rule, 'declarations');
            foreach ( ArrayField::array($rule, 'selectors') as $entry ) {
                $selector = trim((string) ($entry['selector'] ?? ''));
                $exact = (CssSelectorMatcher::parse($selector)['supported'] ?? false) && ! StyleResolver::selectorCarriesPseudoState($selector);
                $host = $exact ? $selector : WrapperCoalescer::widenedSelector($selector);
                $parsed = CssSelectorMatcher::parse($host);
                if ( ! $parsed['supported'] ) {
                    foreach ( array_merge(SourceDom::classNames($box), SourceDom::classNames($child)) as $class ) {
                        if ( str_contains($selector, '.' . $class) ) return false;
                    }
                    continue;
                }
                $onBox = $cache->matches($box, $host, $parsed, true)['matches'];
                $onChild = $cache->matches($child, $host, $parsed, true)['matches'];
                if ( ! $onBox && ! $onChild ) continue;
                if ( $onBox && $onChild ) {
                    if ( ! $this->isReset($declarations) ) return false;
                    continue;
                }
                if ( ! $exact ) return false;
                foreach ( $declarations as $property => $value ) {
                    $value = CssValueInspector::comparable((string) $value);
                    if ( $onChild ) {
                        if ( ! preg_match(self::PADDING, $property) || CssValueInspector::isImportant((string) $rule['declarations'][ $property ]) ) return false;
                        $pads = true;
                    } elseif ( ! preg_match(self::OUTER_PROPERTY, $property) && ! ('display' === $property && 'block' === $value) && ! ('position' === $property && in_array($value, array( 'static', 'relative' ), true)) ) {
                        return false;
                    }
                }
            }
        }

        return $pads;
    }

    /**
     * A rule both boxes match, such as `*{box-sizing:border-box}`: it may
     * only state what applying once instead of twice leaves alike.
     *
     * @param array<string, string> $declarations
     */
    private function isReset(array $declarations): bool
    {
        foreach ( $declarations as $property => $value ) {
            if ( str_starts_with($property, '--') || preg_match('/^(?:(?:-webkit-|-moz-)?box-sizing|color|font-(?:family|weight|style)|line-height|-webkit-(?:font-smoothing|tap-highlight-color|text-size-adjust)|-moz-osx-font-smoothing|text-(?:align|rendering))$/', $property) ) continue;
            if ( 'display' === $property && 'block' === CssValueInspector::comparable($value) ) continue;
            if ( preg_match('/^(?:margin|padding|border|outline)(?:-.+)?$/', $property) && ! CssValueInspector::isNonZero(CssValueInspector::comparable($value)) ) continue;

            return false;
        }

        return true;
    }
}
