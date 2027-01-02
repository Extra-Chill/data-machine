<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssElementCandidateIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade;
use DOMElement;
use DOMXPath;

/**
 * Whether the body-level blocks beside a page's site view render the same
 * from inside the view's content gap.
 *
 * A one-page app can hold its site view (header, sections, footer) in one
 * body-level wrapper, with hidden app views, closed dialogs and fixed
 * widgets as body-level siblings. The view is the template frame; the
 * siblings must stay page content. Moving them from beside the view into the
 * start (leading) or end (trailing) of the view's content gap changes their
 * tree position, so it is allowed only when, by the page's own stylesheets:
 *
 * - every moved element is out of flow in both places: its `display:none`
 *   or `position:fixed` wins over every other declaration that could reach
 *   it, under any media condition, so it never takes up space in the view
 *   (a `display:contents` element is out of flow when its children are);
 * - no selector that reads siblings, children or descendants (`+`, `~`,
 *   `:nth-*`, `:has()`) selects anything differently after the move;
 * - a fixed element that renders sees no other change: its new ancestors
 *   declare nothing it inherits and nothing that contains or stacks it
 *   (transform, filter, opacity, z-index...), its own subtree matches the same
 *   rules, an inset on each axis pins it to the viewport, and its positive
 *   z-index ties with none on the chrome it now passes in tree order.
 *
 * Interaction states (`:hover`, `:focus`...) do not match in the rendered
 * page and are not read. Anything the proof cannot read refuses the move.
 */
final class OutOfFlowSiblings
{
    /** Declarations that make an ancestor the containing block or stacking context of a fixed descendant, or hide it. */
    private const CONTAINING = '/^(?:transform(?:-[a-z]+)?|translate|rotate|scale|perspective(?:-origin)?|filter|backdrop-filter|-webkit-backdrop-filter|contain(?:-[a-z-]+)?|container(?:-[a-z]+)?|will-change|content-visibility|opacity|mix-blend-mode|isolation|z-index|clip-path|mask(?:-[a-z-]+)?|zoom|visibility|animation(?:-name)?|offset(?:-[a-z]+)?)$/';
    /** Declarations a new ancestor may carry without reaching a fixed descendant: they neither inherit nor contain. */
    private const ANCESTOR_SAFE = '/^(?:display|flex(?:-[a-z]+)?|order|(?:align|justify|place)-[a-z]+|(?:row-|column-)?gap|grid(?:-[a-z-]+)?|(?:min-|max-)?(?:width|height)|(?:margin|padding)(?:-[a-z-]+)?|box-sizing|background(?:-[a-z-]+)?|border(?:-[a-z-]+)?|outline(?:-[a-z-]+)?|box-shadow|overflow(?:-[xy])?|top|right|bottom|left|inset|scroll-behavior|transition(?:-[a-z-]+)?|animation-(?:duration|delay|iteration-count|timing-function|direction|fill-mode|play-state))$/';

    /** Properties that place, size, contain or stack a box, or what it holds. */
    public const BOX_PROPERTIES = '/^(?:display|position|top|right|bottom|left|inset|float|columns?(?:-[a-z]+)?|(?:min-|max-)?width|(?:max-)?height|overflow(?:-[xy])?|margin(?:-[a-z-]+)?|padding(?:-[a-z-]+)?|border(?:-(?:top|right|bottom|left))?(?:-width)?|transform|translate|rotate|scale|perspective|filter|(?:-webkit-)?backdrop-filter|contain|container(?:-type)?|content-visibility|will-change|zoom|z-index|opacity|isolation|mix-blend-mode|clip-path|mask(?:-image)?|visibility)$/';
    /** Values of the other properties that leave a box as it was. */
    private const NO_BOX_EFFECT = '/^(?:(?:0(?:px|r?em|%)?|auto|none|normal|visible)(?:\s+|$))+$/';

    /**
     * Whether a layer keeps its box when it moves into the wrappers beside it,
     * to where the header is. A wrapper with a width, a margin, a padding or a
     * place out of flow moves or resizes a layer in flow, and a fixed one with
     * no inset on an axis, whose place comes from its parent. A fixed layer pinned on both
     * axes answers only to a wrapper that contains or stacks it.
     *
     * @param list<DOMElement> $wrappers @param array<string,mixed> $index
     */
    public static function keepsBox(DOMElement $layer, array $wrappers, array $index): bool
    {
        if ('none' === self::winner($layer, $index, 'display')) return true;
        $absolute = array() !== array_filter(self::declarations($layer, $index), static fn(array $declaration): bool => 'position' === $declaration['name'] && 'absolute' === $declaration['value']);
        $pinned = 'fixed' === self::winner($layer, $index, 'position') && self::isPinned($layer, $index);
        foreach ($wrappers as $wrapper) foreach (self::declarations($wrapper, $index) as ['name' => $name, 'value' => $value]) {
            if (1 !== preg_match(self::BOX_PROPERTIES, $name)) continue;
            $neutral = match ($name) {
                'display' => in_array($value, array('block', 'flow-root', 'contents'), true),
                'position' => 'static' === $value || ('relative' === $value && !$absolute && !$pinned),
                'width', 'min-width', 'max-width' => in_array($value, array('auto', 'none', '0', '0px', '100%'), true),
                'z-index' => 'auto' === $value,
                'opacity' => 1.0 === (float) $value,
                default => 1 === preg_match(self::NO_BOX_EFFECT, $value),
            };
            if ($neutral) continue;
            if (!$pinned || 'position' === $name || 1 === preg_match(self::CONTAINING, $name)) return false;
        }
        return true;
    }

    /** Whether an inset on each axis places the element. @param array<string,mixed> $index */
    private static function isPinned(DOMElement $element, array $index): bool
    {
        $inset = static fn(string $side): bool => !in_array(self::winner($element, $index, $side), array(null, 'auto'), true);
        return ($inset('top') || $inset('bottom')) && ($inset('left') || $inset('right'));
    }

    /**
     * @param array{leading:string,opening:string,content:string,closing:string,trailing:string} $segments Page markup split around the view frame.
     * @param array<string,string> $parts Template part markup by slug, for the references in the frame.
     * @param array<int,array<string,mixed>> $assets
     * @param array<string,mixed> $page
     */
    public static function movable(array $segments, array $parts, array $assets, array $page): bool
    {
        if ('' === trim($segments['leading'] . $segments['trailing'])) return false;
        $marked = array();
        foreach (array('leading' => 'l', 'opening' => 'o', 'content' => 'g', 'closing' => 'c', 'trailing' => 't') as $key => $prefix) {
            $marked[$prefix] = MarkedRender::marked(MarkedRender::withParts($segments[$key], $parts), $prefix);
        }
        $before = MarkedRender::document($marked['l'] . $marked['o'] . $marked['g'] . $marked['c'] . $marked['t'], $page);
        $after = MarkedRender::document($marked['o'] . $marked['l'] . $marked['g'] . $marked['t'] . $marked['c'], $page);
        $rules = MarkedRender::rules($assets);
        if (null === $rules) return false;
        $index = CssSubjectIndex::build($rules);
        $body = $before->getElementsByTagName('body')->item(0);
        if (!$body instanceof DOMElement) return false;
        $moved = array();
        foreach ($body->childNodes as $node) {
            if ($node instanceof DOMElement && 1 === preg_match('/^[lt]-/', $node->getAttribute(MarkedRender::MARKER))) $moved[] = $node->getAttribute(MarkedRender::MARKER);
            elseif (XML_TEXT_NODE === $node->nodeType && '' !== trim((string) $node->textContent)) return false;
        }
        if (array() === $moved) return false;
        $beforeElements = MarkedRender::elements($before);
        $afterElements = MarkedRender::elements($after);
        // Selectors that read siblings or descendants select the same elements.
        $beforeCandidates = $afterCandidates = null;
        foreach ($rules as $rule) {
            if (CssSelectorMatcher::dependsOnlyOnAncestors($rule['parsed_selector'])) continue;
            $beforeCandidates ??= new CssElementCandidateIndex($beforeElements);
            $afterCandidates ??= new CssElementCandidateIndex($afterElements);
            if (MarkedRender::matching($beforeCandidates, $rule) !== MarkedRender::matching($afterCandidates, $rule)) return false;
        }
        foreach ($moved as $marker) {
            $fixed = self::outOfFlow($marker, $beforeElements, $afterElements, $index);
            if (null === $fixed) return false;
            foreach ($fixed as $box) if (!self::rendersAlike($box, $marker, $beforeElements, $afterElements, $index, $rules)) return false;
        }
        return true;
    }

    /**
     * The fixed boxes a moved element renders when it takes no space in flow
     * in either place: it is hidden, fixed, or generates no box of its own
     * (`display:contents`) around children that take none. Null when it may
     * take space.
     *
     * @param array<string,DOMElement> $before @param array<string,DOMElement> $after @param array<string,mixed> $index
     * @return list<string>|null
     */
    private static function outOfFlow(string $marker, array $before, array $after, array $index): ?array
    {
        $old = $before[$marker] ?? null;
        $new = $after[$marker] ?? null;
        if (null === $old || null === $new) return null;
        $display = self::winner($old, $index, 'display');
        if ($display !== self::winner($new, $index, 'display')) return null;
        if ('none' === $display) return array();
        if ('fixed' === self::winner($old, $index, 'position') && 'fixed' === self::winner($new, $index, 'position')) return array($marker);
        if ('contents' !== $display) return null;
        $fixed = array();
        foreach ($old->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $found = self::outOfFlow($child->getAttribute(MarkedRender::MARKER), $before, $after, $index);
                if (null === $found) return null;
                array_push($fixed, ...$found);
            } elseif (XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent)) {
                return null;
            }
        }
        return $fixed;
    }

    /**
     * A rendered fixed element keeps its containing block, stacking, inherited
     * values and paint order inside the view. Only the ancestors above the
     * moved element are new; the moved element's own subtree must match the
     * same rules in both places.
     *
     * @param array<string,DOMElement> $before @param array<string,DOMElement> $after
     * @param array<string,mixed> $index @param list<array<string,mixed>> $rules
     */
    private static function rendersAlike(string $marker, string $moved, array $before, array $after, array $index, array $rules): bool
    {
        $element = $after[$marker];
        $ownRules = array();
        foreach (self::declarations($element, $index) as $declaration) if (!$declaration['inline']) $ownRules[$declaration['order'] . "\0" . $declaration['name']] = true;
        for ($ancestor = $after[$moved]->parentNode; $ancestor instanceof DOMElement && 'body' !== $ancestor->tagName; $ancestor = $ancestor->parentNode) {
            foreach (self::declarations($ancestor, $index) as $declaration) if (!self::reachesNothing($declaration, $ownRules)) return false;
        }
        // Everything the moved element holds matches the same rules.
        $own = array_merge(array($moved), array_map(static fn(DOMElement $node): string => $node->getAttribute(MarkedRender::MARKER), iterator_to_array((new DOMXPath($after[$moved]->ownerDocument))->query('.//*[@' . MarkedRender::MARKER . ']', $after[$moved]) ?: array())));
        foreach ($own as $id) {
            if (!isset($before[$id], $after[$id])) return false;
            foreach ($rules as $rule) if (MarkedRender::matches($before[$id], $rule) !== MarkedRender::matches($after[$id], $rule)) return false;
        }
        if (!self::isPinned($element, $index)) return false;
        $z = self::winner($element, $index, 'z-index');
        if (null === $z || 1 !== preg_match('/^\d+$/', $z) || (int) $z < 1) return false;
        // Tree order breaks z-index ties only: the chrome the element now
        // precedes (trailing) or follows (leading) must not share its z-index.
        $passed = 't' === substr($moved, 0, 1) ? 'c-' : 'o-';
        foreach ($after as $id => $node) {
            if (!str_starts_with($id, $passed)) continue;
            foreach (self::declarations($node, $index) as $declaration) {
                if ('z-index' !== $declaration['name'] || 'auto' === $declaration['value']) continue;
                if (1 !== preg_match('/^-?\d+$/', $declaration['value']) || (int) $declaration['value'] === (int) $z) return false;
            }
        }
        return true;
    }

    /**
     * Whether a declaration on a new ancestor leaves a fixed descendant as it
     * was: it neither contains nor stacks it, and either does not inherit or
     * is declared on the descendant itself by the same rule, so the
     * descendant never takes the ancestor's value.
     *
     * @param array<string,mixed> $declaration @param array<string,true> $ownRules
     */
    private static function reachesNothing(array $declaration, array $ownRules): bool
    {
        ['name' => $name, 'value' => $value] = $declaration;
        if ('display' === $name) return 'none' !== $value;
        if ('position' === $name) return in_array($value, array('static', 'relative', 'absolute'), true);
        if (1 === preg_match(self::ANCESTOR_SAFE, $name)) return true;
        if (1 === preg_match(self::CONTAINING, $name)) return false;
        return !$declaration['inline'] && isset($ownRules[$declaration['order'] . "\0" . $name]) && 1 !== preg_match('/^(?:inherit|unset|revert|revert-layer)$/', $value);
    }

    /**
     * Every declaration that reaches the element itself under some condition,
     * its style attribute included.
     *
     * @param array<string,mixed> $index
     * @return list<array{name:string,value:string,important:bool,inline:bool,layer:?int,specificity:mixed,order:int,condition:mixed}>
     */
    private static function declarations(DOMElement $element, array $index): array
    {
        $found = array();
        foreach (CssSubjectIndex::entries($element, $index) as ['rule' => $rule]) {
            if (!$rule['element'] || !MarkedRender::matches($element, $rule)) continue;
            foreach ($rule['declarations'] as $declaration) array_push($found, ...self::longhands($declaration['name'], $declaration['value'], array('inline' => false, 'layer' => $rule['layer'], 'specificity' => $rule['specificity'], 'order' => $rule['order'], 'condition' => $rule['condition'])));
        }
        foreach (CssRuleAnalyzer::declarationList($element->getAttribute('style')) as $declaration) {
            array_push($found, ...self::longhands($declaration['name'], $declaration['value'], array('inline' => true, 'layer' => null, 'specificity' => 0, 'order' => PHP_INT_MAX, 'condition' => null)));
        }
        return $found;
    }

    /** @param array<string,mixed> $origin @return list<array<string,mixed>> */
    private static function longhands(string $name, string $value, array $origin): array
    {
        $important = 1 === preg_match('/\s*!\s*important\s*$/i', $value);
        $value = strtolower(trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value)));
        $names = array($name => $value);
        if ('inset' === $name) {
            $values = preg_split('/\s+(?![^()]*\))/', $value) ?: array($value);
            $names = array_combine(array('top', 'right', 'bottom', 'left'), match (count($values)) { 1 => array_fill(0, 4, $values[0]), 2 => array($values[0], $values[1], $values[0], $values[1]), 3 => array($values[0], $values[1], $values[2], $values[1]), default => array_slice($values, 0, 4) });
        }
        $found = array();
        foreach ($names as $longhand => $longhandValue) $found[] = array('name' => $longhand, 'value' => $longhandValue, 'important' => $important) + $origin;
        return $found;
    }

    /**
     * The value of a property that wins under every combination of media
     * conditions: the cascade winner among all declarations that can reach
     * the element, when it applies unconditionally. Null otherwise, or when
     * nothing declares it (a `hidden` attribute then gives `display:none`).
     *
     * @param array<string,mixed> $index
     */
    private static function winner(DOMElement $element, array $index, string $property): ?string
    {
        $facts = array();
        foreach (self::declarations($element, $index) as $declaration) if ($property === $declaration['name']) DeclarationCascade::apply($facts, $property, $declaration);
        if (!isset($facts[$property])) return 'display' === $property && $element->hasAttribute('hidden') ? 'none' : null;
        return null === $facts[$property]['condition'] ? $facts[$property]['value'] : null;
    }
}
