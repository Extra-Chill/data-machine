<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;
use DOMNode;

/**
 * The vertical space around each member of a stacked control row, read from the
 * margins of the member and of the wrappers between it and its controls.
 *
 * A provider prints its own markup, so margins cannot collapse there as they do
 * in the source. The reported margins are therefore already collapsed: adding
 * one member's bottom margin to the next member's top margin gives the source gap.
 */
final class StackedControlSpacing
{
    /** Matched properties a caller has to supply beyond the shared vocabulary. */
    public const BOX_PROPERTIES = array('float', 'overflow');
    private const MAX_SAMPLES = 96;
    private const UNRENDERED_TAGS = array('link', 'meta', 'noscript', 'script', 'style', 'template');
    /** Text-level elements that draw nothing while they are empty. */
    private const TEXT_TAGS = array('a', 'b', 'em', 'i', 'label', 'small', 'span', 'strong');
    private const FLEX_DISPLAYS = array('flex', 'inline-flex', 'grid', 'inline-grid');
    private const ATOMIC_INLINE_DISPLAYS = array('inline-block', 'inline-flex', 'inline-grid', 'inline-table');
    /** The property suffixes that can set one vertical side of a margin or padding. */
    private const SIDE_SUFFIXES = array(
        'top' => array('', '-block', '-top', '-block-start'),
        'bottom' => array('', '-block', '-bottom', '-block-end'),
    );

    /** @var array<int, array<string, array<string, mixed>>> Facts by element at the width being read. */
    private array $facts = array();
    private ?float $width = null;

    /**
     * @param Closure(DOMElement): array{base: array<string, mixed>, conditional: array<string, array<string, mixed>>} $matched
     * @param Closure(string, DOMElement): ?float $pixels Resolves one length to pixels, or null.
     * @param Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>> $cascade Drops longhands a shorthand resets.
     */
    public function __construct(private readonly Closure $matched, private readonly Closure $pixels, private readonly Closure $cascade)
    {
    }

    /**
     * Margins by member index. A side without space, or whose space cannot be
     * stated exactly in the source's own media conditions, is left out.
     *
     * @param array<int, DOMElement> $members Row children by control index.
     * @param array<int, DOMElement> $controls Controls by index.
     * @return array<int, array{base: array<string, array{value: float, facts: list<array<string, mixed>>}>, variants: list<array{condition: string, sides: array<string, array{value: float, facts: list<array<string, mixed>>}>}>}>
     */
    public function measure(array $members, array $controls): array
    {
        $items = array();
        foreach ($members as $index => $item) {
            $path = $item->getNodePath();
            $items[$path]['element'] = $item;
            $items[$path]['controls'][$index] = $controls[$index];
        }
        $items = array_values($items);
        $conditions = $this->conditions($items);
        $samples = self::sampleWidths($conditions);
        $rest = $this->spaces($items, null);
        $atWidth = array();
        foreach ($samples as $width) $atWidth[] = $this->spaces($items, $width);
        $result = array();
        foreach ($items as $position => $item) {
            $measured = array('base' => array(), 'variants' => array());
            foreach (array('margin-top', 'margin-bottom') as $side) {
                $states = array_map(static fn (array $spaces): ?array => $spaces[$position][$side], $atWidth);
                $variants = $this->variants($rest[$position][$side], $states, $samples, $conditions);
                if (null === $variants) continue;
                if (0.0 !== $rest[$position][$side]['value']) $measured['base'][$side] = $rest[$position][$side];
                foreach ($variants as $condition => $space) $measured['variants'][] = array('condition' => $condition, 'sides' => array($side => $space));
            }
            foreach (array_keys($item['controls']) as $index) $result[$index] = $measured;
        }
        return $result;
    }

    /**
     * The space per source condition, wider conditions first, or null when that
     * list would not reproduce the source at every sampled width.
     *
     * @param array{value: float, facts: list<array<string, mixed>>}|null $base
     * @param list<array{value: float, facts: list<array<string, mixed>>}|null> $states
     * @param list<float> $samples
     * @param array<string, string> $conditions Media query by encoded condition.
     * @return array<string, array{value: float, facts: list<array<string, mixed>>}>|null
     */
    private function variants(?array $base, array $states, array $samples, array $conditions): ?array
    {
        if (null === $base || in_array(null, $states, true)) return null;
        $covered = array();
        $depth = array_fill(0, count($samples), 0);
        foreach ($conditions as $encoded => $query) {
            foreach ($samples as $sample => $width) {
                if (!CssCascade::mediaConditionApplies($query, $width)) continue;
                $covered[$encoded][] = $sample;
                ++$depth[$sample];
            }
        }
        uasort($covered, static fn (array $a, array $b): int => count($b) <=> count($a));
        $reported = array_fill(0, count($samples), $base['value']);
        $variants = array();
        foreach ($covered as $encoded => $indexes) {
            // Where the fewest other conditions apply, the space is this condition's own.
            $own = $indexes[0];
            foreach ($indexes as $sample) if ($depth[$sample] < $depth[$own]) $own = $sample;
            $value = $states[$own]['value'];
            if (array() === array_filter($indexes, static fn (int $sample): bool => $reported[$sample] !== $value)) continue;
            $variants[$encoded] = $states[$own];
            foreach ($indexes as $sample) $reported[$sample] = $value;
        }
        foreach ($states as $sample => $state) if ($state['value'] !== $reported[$sample]) return null;
        return $variants;
    }

    /**
     * Media conditions on the members, their wrappers and controls.
     *
     * @param list<array{element: DOMElement, controls: array<int, DOMElement>}> $items
     * @return array<string, string>
     */
    private function conditions(array $items): array
    {
        $conditions = array();
        foreach ($items as $item) {
            foreach ($item['controls'] as $control) {
                for ($node = $control; $node instanceof DOMElement; $node = $node->parentNode) {
                    foreach (array_keys(($this->matched)($node)['conditional']) as $encoded) {
                        $condition = json_decode((string) $encoded, true);
                        if ('media' === ($condition['kind'] ?? null)) $conditions[(string) $encoded] = (string) $condition['query'];
                    }
                    if ($node->isSameNode($item['element'])) break;
                }
            }
        }
        return $conditions;
    }

    /** @param array<string, string> $conditions @return list<float> Widths on both sides of every breakpoint. */
    private static function sampleWidths(array $conditions): array
    {
        $widths = array();
        foreach ($conditions as $query) {
            preg_match_all('/(\d+(?:\.\d+)?|\.\d+)(px|r?em)\b/i', $query, $lengths, PREG_SET_ORDER);
            foreach ($lengths as $length) {
                $edge = (float) $length[1] * ('px' === strtolower($length[2]) ? 1 : 16);
                array_push($widths, $edge - 1, $edge, $edge + 1);
            }
        }
        $widths = array_values(array_unique(array_filter($widths, static fn (float $width): bool => $width > 0)));
        sort($widths);
        return array_slice($widths, 0, self::MAX_SAMPLES);
    }

    /**
     * @param list<array{element: DOMElement, controls: array<int, DOMElement>}> $items
     * @return list<array{margin-top: array{value: float, facts: list<array<string, mixed>>}|null, margin-bottom: array{value: float, facts: list<array<string, mixed>>}|null}>
     */
    private function spaces(array $items, ?float $width): array
    {
        $this->facts = array();
        $this->width = $width;
        $edges = array();
        foreach ($items as $item) {
            $edges[] = array(
                'top' => $this->edge($item['element'], $item['controls'], 'top'),
                'bottom' => $this->edge($item['element'], $item['controls'], 'bottom'),
            );
        }
        // Neighbouring block margins collapse; the space is reported once, below the first.
        for ($position = 1; $position < count($items); ++$position) {
            $above = $items[$position - 1]['element'];
            $below = $items[$position]['element'];
            if (null === $edges[$position - 1]['bottom'] || null === $edges[$position]['top'] || !$this->isBlockLevel($above) || !$this->isBlockLevel($below) || !$this->areAdjacent($above, $below)) continue;
            $edges[$position - 1]['bottom']['collapsing'] = array_merge($edges[$position - 1]['bottom']['collapsing'], $edges[$position]['top']['collapsing']);
            $edges[$position]['top']['collapsing'] = array();
        }
        return array_map(static fn (array $edge): array => array('margin-top' => self::space($edge['top']), 'margin-bottom' => self::space($edge['bottom'])), $edges);
    }

    /**
     * @param array{collapsing: list<float>, inner: float, facts: list<array<string, mixed>>}|null $edge
     * @return array{value: float, facts: list<array<string, mixed>>}|null
     */
    private static function space(?array $edge): ?array
    {
        return null === $edge ? null : array('value' => round(self::collapsed($edge['collapsing']) + $edge['inner'], 3), 'facts' => $edge['facts']);
    }

    /** @param list<float> $margins */
    private static function collapsed(array $margins): float
    {
        return max(array(0.0, ...$margins)) + min(array(0.0, ...$margins));
    }

    /**
     * One vertical edge of a box: the margins that meet at its border edge, and
     * the space its content adds inside. Null when either is not known.
     *
     * @param array<int, DOMElement> $controls
     * @return array{collapsing: list<float>, inner: float, facts: list<array<string, mixed>>}|null
     */
    private function edge(DOMElement $element, array $controls, string $side): ?array
    {
        $display = $this->display($element);
        $margin = 'inline' === $display ? array('value' => 0.0, 'facts' => array()) : $this->length($element, 'margin', $side);
        if (null === $margin || in_array($display, array('none', 'contents'), true) || $this->leavesFlow($element)) return null;
        $edge = array('collapsing' => array($margin['value']), 'inner' => 0.0, 'facts' => $margin['facts']);
        $child = $this->childHolding($element, $controls);
        $isFlex = in_array($display, self::FLEX_DISPLAYS, true);
        if (null === $child || (!$isFlex && !in_array($display, array('block', 'flow-root', 'inline-block', 'list-item'), true))) return $edge;
        // Content beside or beyond the control owns that edge of the wrapper.
        if (($isFlex || 'top' === $side) && $this->hasContentBeside($child, 'previousSibling')) return $edge;
        if (($isFlex || 'bottom' === $side) && $this->hasContentBeside($child, 'nextSibling')) return $edge;
        if (!$isFlex && !in_array($this->value($child, 'float', 'none'), array('none', 'initial', 'unset'), true)) return null;
        $inner = $this->edge($child, $controls, $side);
        if (null === $inner) return null;
        $edge['facts'] = array_merge($edge['facts'], $inner['facts']);
        if (in_array($display, array('block', 'list-item'), true) && $this->isBlockLevel($child) && $this->isOpen($element, $side)) {
            $edge['collapsing'] = array_merge($edge['collapsing'], $inner['collapsing']);
            $edge['inner'] = $inner['inner'];
        } else {
            $edge['inner'] = self::collapsed($inner['collapsing']) + $inner['inner'];
        }
        return $edge;
    }

    /** @param array<int, DOMElement> $controls */
    private function childHolding(DOMElement $element, array $controls): ?DOMElement
    {
        foreach ($element->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            $path = $child->getNodePath();
            foreach ($controls as $control) {
                if ($control->isSameNode($element)) return null;
                if (!str_starts_with($control->getNodePath() . '/', $path . '/')) continue 2;
            }
            return $child;
        }
        return null;
    }

    /** Whether nothing separates a block's edge from its content, so their margins meet. */
    private function isOpen(DOMElement $element, string $side): bool
    {
        if ('visible' !== $this->value($element, 'overflow', 'visible')) return false;
        if ('bottom' === $side && ('auto' !== $this->value($element, 'height', 'auto') || CssValueInspector::isNonZero($this->value($element, 'min-height', '0')))) return false;
        $padding = $this->length($element, 'padding', $side);
        if (null === $padding || 0.0 !== $padding['value']) return false;
        $facts = $this->facts($element);
        $width = $facts['border-' . $side . '-width'] ?? $facts['border-width'] ?? null;
        if (null !== $width) return !CssValueInspector::isNonZero((string) $width['value']);
        return !isset($facts['border']) || 1 === preg_match('/(?:^|\s)(?:none|0(?:\.0+)?[a-z]*)(?:\s|$)/i', (string) $facts['border']['value']);
    }

    private function areAdjacent(DOMElement $above, DOMElement $below): bool
    {
        for ($node = $above->nextSibling; $node instanceof DOMNode; $node = $node->nextSibling) {
            if ($node->isSameNode($below)) return true;
            if ($this->isContent($node)) return false;
        }
        return false;
    }

    /** @param 'previousSibling'|'nextSibling' $direction */
    private function hasContentBeside(DOMElement $element, string $direction): bool
    {
        for ($node = $element->{$direction}; $node instanceof DOMNode; $node = $node->{$direction}) {
            if ($this->isContent($node)) return true;
        }
        return false;
    }

    private function isContent(DOMNode $node): bool
    {
        if (!$node instanceof DOMElement) return XML_TEXT_NODE === $node->nodeType && '' !== trim((string) $node->nodeValue);
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::UNRENDERED_TAGS, true) || $node->hasAttribute('hidden') || ('input' === $tag && 'hidden' === strtolower(SourceDom::attr($node, 'type')))) return false;
        if ('none' === $this->display($node) || in_array($this->value($node, 'position', ''), array('absolute', 'fixed'), true)) return false;
        return !(in_array($tag, self::TEXT_TAGS, true) && 'inline' === $this->display($node) && '' === trim((string) $node->textContent) && 0 === $node->getElementsByTagName('*')->length);
    }

    private function leavesFlow(DOMElement $element): bool
    {
        return in_array($this->value($element, 'position', ''), array('absolute', 'fixed'), true);
    }

    private function isBlockLevel(DOMElement $element): bool
    {
        $display = $this->display($element);
        return 'inline' !== $display && !in_array($display, self::ATOMIC_INLINE_DISPLAYS, true);
    }

    private function display(DOMElement $element): string
    {
        $tag = strtolower($element->tagName);
        $default = in_array($tag, FormPresentationGraphBuilder::BLOCK_FLOW_TAGS, true) ? 'block' : (in_array($tag, array('button', 'input', 'select', 'textarea'), true) ? 'inline-block' : 'inline');
        return $this->value($element, 'display', $default);
    }

    /**
     * One vertical side of an element's margin or padding in pixels.
     *
     * @param 'margin'|'padding' $box
     * @return array{value: float, facts: list<array<string, mixed>>}|null
     */
    private function length(DOMElement $element, string $box, string $side): ?array
    {
        $facts = $this->facts($element);
        $winner = null;
        $source = '';
        foreach (self::SIDE_SUFFIXES[$side] as $suffix) {
            $property = $box . $suffix;
            // Listed from shorthand to longhand, so a tie goes to the longhand the cascade kept.
            if (!isset($facts[$property]) || (null !== $winner && CssCascade::wins($winner, $facts[$property]) && !CssCascade::wins($facts[$property], $winner))) continue;
            $winner = $facts[$property];
            $source = $suffix;
        }
        if (null === $winner) return array('value' => 0.0, 'facts' => array());
        $parts = preg_split('/\s+/', trim((string) $winner['value'])) ?: array();
        $value = match ($source) {
            '' => 'top' === $side ? $parts[0] : ($parts[2] ?? $parts[0]),
            '-block' => 'top' === $side ? $parts[0] : ($parts[1] ?? $parts[0]),
            default => (string) $winner['value'],
        };
        // An automatic block margin is zero in block flow.
        $pixels = in_array(strtolower($value), array('auto', 'initial', 'unset'), true) ? 0.0 : ($this->pixels)($value, $element);
        return null === $pixels ? null : array('value' => $pixels, 'facts' => 0.0 === $pixels ? array() : array($winner));
    }

    private function value(DOMElement $element, string $property, string $default): string
    {
        return strtolower(trim((string) ($this->facts($element)[$property]['value'] ?? $default)));
    }

    /** @return array<string, array<string, mixed>> The declarations that win on one element at the current width. */
    private function facts(DOMElement $element): array
    {
        $id = spl_object_id($element);
        if (isset($this->facts[$id])) return $this->facts[$id];
        $matched = ($this->matched)($element);
        $facts = $matched['base'];
        foreach (null === $this->width ? array() : $matched['conditional'] as $encoded => $patch) {
            $condition = json_decode((string) $encoded, true);
            if ('media' !== ($condition['kind'] ?? null) || !CssCascade::mediaConditionApplies((string) $condition['query'], $this->width)) continue;
            foreach ($patch as $property => $fact) CssCascade::apply($facts, $property, $fact);
        }
        return $this->facts[$id] = ($this->cascade)($facts);
    }
}
