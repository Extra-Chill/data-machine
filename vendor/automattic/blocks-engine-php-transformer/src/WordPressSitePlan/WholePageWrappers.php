<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use DOMElement;

/**
 * Keeps the containing block of a page wrapper whose header and footer moved
 * into template parts.
 *
 * A source page can hold its header, content and footer in one positioned
 * wrapper, and place an element by that wrapper's edges: a "back to top"
 * link at `bottom: 0` sits at the end of the page. The import renders the
 * header and footer beside the page's content, so the wrapper that stays in
 * the content ends where the footer starts, and the element moves up by the
 * footer's height. The template root is as tall as the wrapper was, so it
 * takes over as the containing block and the wrapper stops being one.
 *
 * That holds only when nothing else read the wrapper's position: the wrapper
 * is `position: relative` at every width, is not moved, stacked, sized or
 * clipped, no element around it is either, everything beside it is out of
 * flow, and no element outside it is placed by the page. Anything the page's
 * stylesheets leave unreadable keeps the page as it is.
 */
final class WholePageWrappers
{
    public const MARKER = 'blocks-engine-whole-page-wrapper';

    /** The template root stands in for the wrapper on the front end; the editor canvas shows the content alone. */
    public const FRONTEND_CSS = 'body:not(.editor-styles-wrapper):not(.wp-admin) .wp-site-blocks:has(.' . self::MARKER . '){position:relative}body:not(.editor-styles-wrapper):not(.wp-admin) .wp-site-blocks .' . self::MARKER . '.' . self::MARKER . '{position:static!important}';

    /** Properties that place, size, clip, stack or contain. */
    private const PLACING = '/^(?:position|display|top|right|bottom|left|inset(?:-[a-z-]+)?|z-index|float|(?:max-)?(?:width|height)|margin(?:-[a-z-]+)?|padding(?:-[a-z-]+)?|border(?:-(?:top|right|bottom|left))?(?:-width)?|overflow(?:-[xy])?|clip|clip-path|transform|translate|rotate|scale|perspective|filter|backdrop-filter|contain|container(?:-type)?|will-change|content-visibility|opacity|mix-blend-mode|isolation|mask(?:-image)?|zoom)$/';

    /** @var array<string,mixed>|null */
    private ?array $styles = null;

    /** @var list<array<string,mixed>> The rules that position an element absolutely. */
    private array $absolute = array();

    /** @param array<int,array<string,mixed>> $assets */
    public function __construct(private readonly array $assets)
    {
    }

    /**
     * The opening tag of each such wrapper, by source path, read before the
     * shells leave the pages.
     *
     * @param array<int,array<string,mixed>> $pages
     * @return array<string,array{tags:list<string>,landmarks:int}>
     */
    public function find(array $pages): array
    {
        $found = array();
        foreach ($pages as $page) {
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            if ('page' !== ($page['post_type'] ?? 'page') || !str_contains($markup, '<header') || !str_contains($markup, '<footer')) continue;
            $styles = $this->styles();
            if (array() === $styles) return array();
            $document = MarkedRender::document(MarkedRender::marked($markup, 'p'), $page);
            $tags = array();
            foreach ($document->getElementsByTagName('footer') as $footer) {
                $wrapper = $footer->parentNode;
                if (!$wrapper instanceof DOMElement || 'div' !== $wrapper->tagName || !$this->holdsWholePage($wrapper, $footer, $styles) || !$this->placesByEdges($wrapper, $styles)) continue;
                $tag = self::openingTag($markup, $wrapper->getAttribute(MarkedRender::MARKER));
                if (null !== $tag) $tags[$tag] = ($tags[$tag] ?? 0) + 1;
            }
            // Device documents can repeat one tag; each copy must qualify.
            $tags = array_keys(array_filter($tags, static fn(int $count, string $tag): bool => $count === substr_count($markup, $tag), ARRAY_FILTER_USE_BOTH));
            if (array() !== $tags) $found[(string) $page['source_path']] = array('tags' => $tags, 'landmarks' => self::landmarks($markup));
        }
        return $found;
    }

    /**
     * Mark the wrappers that are still page content after their header,
     * footer or both left. A header that stayed is still inside the root.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,array{tags:list<string>,landmarks:int}> $wrappers From find().
     * @return array<int,array<string,mixed>>
     */
    public static function mark(array $pages, array $wrappers): array
    {
        foreach ($pages as &$page) {
            $wrapper = $wrappers[(string) ($page['source_path'] ?? '')] ?? null;
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            // With every landmark still inside, the wrapper keeps its own edges.
            if (null === $wrapper || self::landmarks($markup) >= $wrapper['landmarks']) continue;
            $edits = array();
            foreach ((new BlockMarkupIndex($markup))->tokens() as $token) {
                if ($token['closing'] || 'group' !== $token['name']) continue;
                $start = $token['offset'] + strlen($token['token']);
                foreach ($wrapper['tags'] as $tag) {
                    if ($tag !== substr($markup, $start, strlen($tag))) continue;
                    $attributes = json_decode($token['attributes'], true);
                    if (!is_array($attributes) || !is_string($attributes['className'] ?? null)) continue;
                    $attributes['className'] .= ' ' . self::MARKER;
                    $edits[] = array($token['offset'], strlen($token['token']) + strlen($tag), '<!-- wp:group ' . BlockAttributes::encode($attributes) . ' -->' . preg_replace('/ class="[^"]*/', '$0 ' . self::MARKER, $tag, 1));
                }
            }
            if (array() === $edits) continue;
            foreach (array_reverse($edits) as [$offset, $length, $replacement]) $markup = substr_replace($markup, $replacement, $offset, $length);
            $page['canonical_block_markup'] = $markup;
            if (isset($page['content_hash'])) $page['content_hash'] = WordPressSitePlan::contentHash($markup);
        }
        unset($page);
        return $pages;
    }

    private static function landmarks(string $markup): int
    {
        return (int) preg_match_all('/<(?:header|footer)(?=[\s>])/', $markup);
    }

    /** @param array<string,mixed> $styles */
    private function holdsWholePage(DOMElement $wrapper, DOMElement $footer, array $styles): bool
    {
        $header = null;
        $after = false;
        foreach ($wrapper->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                if (XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent)) return false;
                continue;
            }
            if (null === $header) {
                if ('header' === $child->tagName) $header = $child;
                elseif (!$this->outOfFlow($child, $styles)) return false;
            } elseif ($after && !$this->outOfFlow($child, $styles)) {
                return false;
            }
            if ($child->isSameNode($footer)) $after = true;
        }
        if (null === $header) return false;
        $declarations = $this->declarations($wrapper, $styles);
        if ('relative' !== self::settled($declarations, 'position') || !self::isPlain($declarations)) return false;
        // Without a box it places nothing.
        foreach ($declarations as $declaration) if ('display' === $declaration['name'] && 'contents' === $declaration['value']) return false;
        for ($inner = $wrapper; 'body' !== $inner->tagName; $inner = $outer) {
            $outer = $inner->parentNode;
            if (!$outer instanceof DOMElement) return false;
            foreach ($outer->childNodes as $sibling) {
                if (!$sibling instanceof DOMElement || $sibling->isSameNode($inner) || (self::isDeviceDocument($sibling) && self::isDeviceDocument($inner))) continue;
                if (!$this->outOfFlow($sibling, $styles) || $this->reachesPage($sibling, $styles)) return false;
            }
            if ('body' === $outer->tagName) return true;
            $declarations = $this->declarations($outer, $styles);
            if (!in_array(self::settled($declarations, 'position') ?? 'static', array('static'), true) || !self::isPlain($declarations)) return false;
            foreach ($declarations as $declaration) if ('position' === $declaration['name'] && 'static' !== $declaration['value']) return false;
        }
        return true;
    }

    /**
     * Whether an element that stays in the content is placed by the wrapper's
     * top or bottom edge under some condition, or once a script adds a class:
     * a fixed "back to top" control can dock to the end of the page.
     *
     * @param array<string,mixed> $styles
     */
    private function placesByEdges(DOMElement $wrapper, array $styles): bool
    {
        foreach ($wrapper->childNodes as $child) {
            if (!$child instanceof DOMElement || in_array($child->tagName, array('header', 'footer'), true)) continue;
            if ($this->reachesPage($child, $styles, true) || $this->docksByClass($child, $styles)) return true;
        }
        return false;
    }

    /**
     * Whether the element is positioned absolutely once it has every class
     * such a rule names; it must carry one already.
     *
     * @param array<string,mixed> $styles
     */
    private function docksByClass(DOMElement $element, array $styles): bool
    {
        $class = $element->getAttribute('class');
        $classes = preg_split('/\s+/', trim($class)) ?: array();
        foreach ($this->absolute as $rule) {
            preg_match_all('/\.([A-Za-z_][\w-]*)/', (string) $rule['selector'], $named);
            if (array() === array_intersect($named[1], $classes) || array() === array_diff($named[1], $classes)) continue;
            $element->setAttribute('class', $class . ' ' . implode(' ', $named[1]));
            $docks = MarkedRender::matches($element, $rule) && in_array('absolute', self::positions($this->declarations($element, $styles)), true);
            $element->setAttribute('class', $class);
            if ($docks) return true;
        }
        return false;
    }

    /**
     * Whether the element or one inside it is absolutely positioned against
     * a box outside the element.
     *
     * @param array<string,mixed> $styles
     */
    private function reachesPage(DOMElement $element, array $styles, bool $byEdge = false): bool
    {
        $declarations = $this->declarations($element, $styles);
        $positions = self::positions($declarations);
        if (in_array('absolute', $positions, true)) {
            if (!$byEdge) return true;
            foreach ($declarations as $declaration) if (in_array($declaration['name'], array('top', 'bottom'), true) && 'auto' !== $declaration['value']) return true;
        }
        if (array() !== array_diff($positions, array('static'))) return false;
        foreach ($element->childNodes as $child) if ($child instanceof DOMElement && $this->reachesPage($child, $styles, $byEdge)) return true;
        return false;
    }

    /** @param array<string,mixed> $styles */
    private function outOfFlow(DOMElement $element, array $styles): bool
    {
        if (in_array($element->tagName, array('script', 'style', 'template', 'link', 'meta'), true)) return true;
        $declarations = $this->declarations($element, $styles);
        if ('none' === self::settled($declarations, 'display')) return true;
        // Every position it can take leaves the flow.
        $positions = self::positions($declarations);
        return null !== self::settled($declarations, 'position') && array() === array_diff($positions, array('absolute', 'fixed'));
    }

    /**
     * Whether nothing but a relative position could tell the box from the
     * template root: no offset, size, space, clipping, stacking or containment.
     *
     * @param list<array<string,mixed>> $declarations
     */
    private static function isPlain(array $declarations): bool
    {
        foreach ($declarations as ['name' => $name, 'value' => $value]) {
            $plain = match (true) {
                'position' === $name => true,
                // A device document hides at the other device's widths, and has no box of its own as `contents`.
                'display' === $name => 1 === preg_match('/^(?:block|flex|grid|flow-root|none|contents)$/', $value),
                in_array($name, array('top', 'right', 'bottom', 'left', 'z-index'), true) => 'auto' === $value,
                str_starts_with($name, 'overflow') => 'visible' === $value,
                in_array($name, array('width', 'height'), true) => in_array($value, array('auto', '100%'), true),
                1 === preg_match('/^(?:margin|padding|border)/', $name) => 1 === preg_match('/^(?:0[a-z%]*(?:\s+0[a-z%]*)*|none|0[a-z]*\s+(?:none|solid).*)$/', $value),
                'opacity' === $name, 'zoom' === $name => '1' === $value,
                default => in_array($value, array('none', 'auto', 'normal', 'visible'), true),
            };
            if (!$plain) return false;
        }
        return true;
    }

    /**
     * The value that wins at every width, or null.
     *
     * @param list<array<string,mixed>> $declarations
     */
    private static function settled(array $declarations, string $property): ?string
    {
        $facts = array();
        foreach ($declarations as $declaration) if ($property === $declaration['name']) DeclarationCascade::apply($facts, $property, $declaration);
        return isset($facts[$property]) && null === $facts[$property]['condition'] ? $facts[$property]['value'] : null;
    }

    /**
     * The positions the box can take: the winning one, or every declared one
     * when a condition decides between them.
     *
     * @param list<array<string,mixed>> $declarations
     * @return list<string>
     */
    private static function positions(array $declarations): array
    {
        $settled = self::settled($declarations, 'position');
        return null !== $settled ? array($settled) : array_column(array_filter($declarations, static fn(array $declaration): bool => 'position' === $declaration['name']), 'value');
    }

    /**
     * Every placing declaration that can reach the element, its style
     * attribute included.
     *
     * @param array<string,mixed> $styles
     * @return list<array<string,mixed>>
     */
    private function declarations(DOMElement $element, array $styles): array
    {
        $found = array();
        $add = static function (array $declaration, array $origin) use (&$found): void {
            $name = strtolower($declaration['name']);
            if (1 !== preg_match(self::PLACING, $name)) return;
            $value = strtolower(trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $declaration['value'], 1, $important)));
            $names = 'inset' === $name ? array('top', 'right', 'bottom', 'left') : array($name);
            $values = 'inset' === $name ? (preg_split('/\s+(?![^()]*\))/', $value) ?: array($value)) : array($value);
            foreach ($names as $side => $longhand) $found[] = array('name' => $longhand, 'value' => $values[$side] ?? $values[$side - 2] ?? $values[0], 'important' => $important > 0) + $origin;
        };
        foreach (CssSubjectIndex::entries($element, $styles) as ['rule' => $rule]) {
            if (!$rule['element'] || !MarkedRender::matches($element, $rule)) continue;
            foreach ($rule['declarations'] as $declaration) $add($declaration, array('inline' => false, 'layer' => $rule['layer'], 'specificity' => $rule['specificity'], 'order' => $rule['order'], 'condition' => $rule['condition']));
        }
        foreach (CssRuleAnalyzer::declarationList($element->getAttribute('style')) as $declaration) $add($declaration, array('inline' => true, 'layer' => null, 'specificity' => 0, 'order' => PHP_INT_MAX, 'condition' => null));
        return $found;
    }

    /** @return array<string,mixed> The page rules that place a box, by subject; empty when one is unreadable or none positions absolutely. */
    private function styles(): array
    {
        if (null === $this->styles) {
            $rules = MarkedRender::rules($this->assets, self::PLACING) ?? array();
            $this->absolute = array_values(array_filter($rules, static function (array $rule): bool {
                if (!$rule['element']) return false;
                foreach ($rule['declarations'] as $declaration) if ('position' === strtolower($declaration['name']) && str_starts_with(strtolower(trim($declaration['value'])), 'absolute')) return true;
                return false;
            }));
            $this->styles = array() !== $this->absolute ? CssSubjectIndex::build($rules) : array();
        }
        return $this->styles;
    }

    private static function isDeviceDocument(DOMElement $element): bool
    {
        foreach (DeviceDocumentGroups::GATE_ATTRIBUTES as $attribute) if ($element->hasAttribute($attribute)) return true;
        foreach (preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array() as $class) if (null !== CaptureEvidence::deviceDocumentProfile($class)) return true;
        return false;
    }

    /** The source start tag a marker of this page's render names. */
    private static function openingTag(string $markup, string $marker): ?string
    {
        if (1 !== preg_match('/^p-(\d+)$/', $marker, $match)) return null;
        $count = 0;
        // The same start tags MarkedRender::marked() counts.
        preg_match_all('/<!--.*?-->|<([a-z][a-z0-9-]*)(?=[\s\/>])/is', $markup, $starts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($starts as $start) {
            if (!isset($start[1]) || $count++ !== (int) $match[1]) continue;
            return 1 === preg_match('/\G<div(?:\s+[a-z][\w:-]*(?:="[^"]*")?)*\s*>/i', $markup, $tag, 0, $start[0][1]) ? $tag[0] : null;
        }
        return null;
    }
}
