<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use DOMElement;

/**
 * Lift a footer reference out of the end of a wrapper that also holds the
 * page's own content.
 *
 * A page can render its header, then its hero, then one wrapper holding the
 * article and, as that wrapper's last child, the shared footer. The frame
 * around the page's content then ends where that wrapper starts, so the
 * article stays in the template: every post gets its own template, and the
 * generic templates repeat one page's copy.
 *
 * When the footer reference is the last descendant of the wrapper chain, the
 * reference moves to right after the outermost wrapper, which then closes the
 * page's content. Document order is unchanged. The move is allowed only when
 * it renders the same by the page's own stylesheets:
 *
 * - each wrapper it leaves is a plain block box: a group with no style, color
 *   or layout attributes, no style attribute, and no rule (pseudo-elements
 *   included) that declares more on it than a neutral reset such as
 *   `box-sizing`, so it neither paints around the footer nor passes anything
 *   down to it;
 * - every rule selects the same elements before and after the move, so no
 *   descendant, child or sibling selector reads the new position differently.
 *
 * Anything the proof cannot read keeps the page as it is.
 */
final class NestedFooterLift
{
    /** Block attributes that leave a group a plain box; its metadata may only name it. */
    private const PLAIN_ATTRIBUTES = array('className', 'anchor', 'metadata', 'tagName');

    /** @var array<string,mixed>|false|null The page rules by subject; false when a rule is unreadable. */
    private array|false|null $styles = null;

    /**
     * @param array<int,array<string,mixed>> $assets
     * @param array<string,string> $parts Template part markup by slug, for the references in the page.
     */
    public function __construct(private readonly array $assets, private readonly array $parts)
    {
    }

    /**
     * The page markup with its footer reference after the wrapper chain that
     * ends with it, and the wrapper's original range; null when the page has
     * no such wrapper or the move could render differently.
     *
     * @param int $closing Where the frame found around the page's content closes.
     * @param array<string,string> $areas Inline shell part slug to its area.
     * @param array<string,mixed> $page
     * @return array{markup:string,wrapper:array{offset:int,length:int}}|null
     */
    public function lift(string $markup, int $closing, array $areas, array $page): ?array
    {
        $nodes = ShellCandidateDiscovery::blockNodes(new BlockMarkupIndex($markup));
        $footers = array();
        foreach ($nodes as $id => $node) {
            if ('template-part' === $node['name'] && preg_match('/"slug":"([^"]+)"/', $node['attributes'], $match) && 'footer' === ($areas[$match[1]] ?? null)) $footers[] = $id;
        }
        if (1 !== count($footers) || $nodes[$footers[0]]['offset'] < $closing) return null;
        // The wrappers around the footer that open after the content: the
        // outermost one holds the frame closing.
        $wrappers = array();
        for ($up = $nodes[$footers[0]]['parent']; null !== $up && $nodes[$up]['offset'] >= $closing; $up = $nodes[$up]['parent']) $wrappers[] = $up;
        if (array() === $wrappers) return null;
        $holdsContent = false;
        $child = $footers[0];
        foreach ($wrappers as $wrapper) {
            $children = $nodes[$wrapper]['children'];
            if ('group' !== $nodes[$wrapper]['name'] || end($children) !== $child || !self::isPlainGroup($nodes[$wrapper]['attributes'])) return null;
            $holdsContent = $holdsContent || count($children) > 1;
            $child = $wrapper;
        }
        if (!$holdsContent) return null;
        $footer = $nodes[$footers[0]];
        $outer = $nodes[end($wrappers)];
        $segments = array(
            'a' => substr($markup, 0, $footer['offset']),
            'f' => substr($markup, $footer['offset'], $footer['end'] - $footer['offset']),
            'b' => substr($markup, $footer['end'], $outer['end'] - $footer['end']),
            'c' => substr($markup, $outer['end']),
        );
        if (!$this->rendersAlike($segments, count($wrappers), $page)) return null;
        return array('markup' => $segments['a'] . $segments['b'] . $segments['f'] . $segments['c'], 'wrapper' => array('offset' => $outer['offset'], 'length' => $outer['end'] - $outer['offset']));
    }

    private static function isPlainGroup(string $attributes): bool
    {
        if ('' === trim($attributes)) return true;
        $attrs = json_decode($attributes, true);
        if (!is_array($attrs) || array() !== array_diff(array_keys($attrs), self::PLAIN_ATTRIBUTES)) return false;
        return in_array($attrs['tagName'] ?? 'div', array('div', 'section'), true) && array() === array_diff(array_keys((array) ($attrs['metadata'] ?? array())), array('name'));
    }

    /**
     * @param array{a:string,f:string,b:string,c:string} $segments
     * @param array<string,mixed> $page
     */
    private function rendersAlike(array $segments, int $wrapperCount, array $page): bool
    {
        $styles = $this->styles();
        if (false === $styles) return false;
        $marked = array();
        foreach ($segments as $prefix => $segment) $marked[$prefix] = MarkedRender::marked(MarkedRender::withParts($segment, $this->parts), $prefix);
        $before = MarkedRender::elements(MarkedRender::document($marked['a'] . $marked['f'] . $marked['b'] . $marked['c'], $page));
        $after = MarkedRender::elements(MarkedRender::document($marked['a'] . $marked['b'] . $marked['f'] . $marked['c'], $page));
        $footer = $before['f-0'] ?? null;
        if (!$footer instanceof DOMElement) return false;
        // The wrappers the footer leaves are plain boxes.
        $wrapper = $footer;
        for ($level = 0; $level < $wrapperCount; ++$level) {
            $wrapper = $wrapper->parentNode;
            if (!$wrapper instanceof DOMElement || !str_starts_with($wrapper->getAttribute(MarkedRender::MARKER), 'a-') || '' !== trim($wrapper->getAttribute('style'))) return false;
            foreach (CssSubjectIndex::entries($wrapper, $styles) as ['rule' => $rule]) {
                if (!MarkedRender::matches($wrapper, $rule)) continue;
                foreach ($rule['declarations'] as $declaration) if (!self::isNeutral($declaration)) return false;
            }
        }
        // Every element matches the same rules in both places.
        foreach ($before as $marker => $element) {
            $moved = $after[$marker] ?? null;
            if (!$moved instanceof DOMElement) return false;
            foreach (CssSubjectIndex::entries($element, $styles) as ['rule' => $rule]) {
                if (MarkedRender::matches($element, $rule) !== MarkedRender::matches($moved, $rule)) return false;
            }
        }
        return true;
    }

    /**
     * A declaration that leaves a plain wrapper's last child where it is,
     * such as a site-wide `box-sizing` reset; on a pseudo-element without
     * content it generates no box either.
     *
     * @param array{name:string,value:string} $declaration
     */
    private static function isNeutral(array $declaration): bool
    {
        $value = strtolower(trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $declaration['value'])));
        return match (strtolower($declaration['name'])) {
            'box-sizing' => true,
            'display' => 'block' === $value,
            default => false,
        };
    }

    /** @return array<string,mixed>|false */
    private function styles(): array|false
    {
        if (null === $this->styles) {
            $rules = MarkedRender::rules($this->assets);
            $this->styles = null === $rules ? false : CssSubjectIndex::build($rules);
        }
        return $this->styles;
    }
}
