<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\ChromeJournal\SubtreeIdentity;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use DOMElement;

/**
 * The boxes the pages of one site share around their own content.
 *
 * Starting at `body`, the frame follows the one child whose structure differs
 * between the pages, as long as at least two pages hold that child with the
 * same tag and attributes. It ends where a page holds several differing
 * children: from there on, the markup is that page's own content.
 *
 * Pages compile one at a time, so the artifact compiler names the frame once
 * for all of them ({@see self::keys()}) and each page's conversion finds its
 * own copy of those boxes ({@see self::elements()}).
 *
 * @phpstan-type Outline array{id: string, shape: string, main: bool, chrome: bool, children: array<string, array{shape: string, box: ?array<string, mixed>}>}
 */
final class SharedPageFrame
{
    /** Elements that render no box and vary per capture. */
    private const UNRENDERED_TAGS = array('script', 'style', 'link', 'meta', 'title', 'base', 'template', 'noscript');

    /**
     * What {@see self::keys()} compares of one page. Equal subtrees are held
     * once in $known, so chrome every page repeats costs one copy.
     *
     * @param array<string, Outline> $known
     * @return Outline
     */
    public static function outline(DOMElement $element, array &$known): array
    {
        $children = array();
        $shapes = '';
        $kind = ShellLandmarkPolicy::elementLandmarkKind($element);
        $main = 'main' === $kind;
        foreach (self::children($element) as [$opening, $child]) {
            $outline = self::outline($child, $known);
            $shapes .= $outline['shape'];
            $main = $main || $outline['main'];
            $children[$opening] = array(
                'shape' => ($children[$opening]['shape'] ?? '') . $outline['shape'],
                // A start tag its siblings repeat does not name one box.
                'box' => isset($children[$opening]) || !ShellLandmarkPolicy::isFlowContainerTag($child->tagName) ? null : $outline,
            );
        }
        $identity = '';
        foreach ($children as $opening => $child) $identity .= $opening . $child['shape'] . ($child['box']['id'] ?? '');
        $chrome = 'aside' === $element->tagName || ShellLandmarkPolicy::isGlobalShellLandmarkTag($kind);
        $id = hash('xxh128', $element->tagName . (int) $main . (int) $chrome . $identity);

        return $known[$id] ??= array(
            'id' => $id,
            // Tags alone: text, state classes and links differ between pages
            // in chrome they share.
            'shape' => hash('xxh128', $element->tagName . '(' . $shapes . ')'),
            'main' => $main,
            'chrome' => $chrome,
            'children' => $children,
        );
    }

    /**
     * @param list<Outline> $pages The outline of every page's `body`.
     * @return list<string>
     */
    public static function keys(array $pages): array
    {
        $keys = array();
        self::collectKeys($pages, '', $keys);
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * @param list<string> $keys
     * @return \SplObjectStorage<DOMElement, null>
     */
    public static function elements(DOMElement $body, array $keys): \SplObjectStorage
    {
        $elements = new \SplObjectStorage();
        if (array() !== $keys) self::collectElements($body, '', array_fill_keys($keys, true), $elements);

        return $elements;
    }

    /**
     * @param list<Outline> $pages Every page's copy of one shared box.
     * @param list<string> $keys
     */
    private static function collectKeys(array $pages, string $parent, array &$keys): void
    {
        if (count($pages) < 2) return;
        $shapes = array();
        $holders = array();
        foreach ($pages as $page) {
            foreach ($page['children'] as $opening => $child) {
                $shapes[$opening][$child['shape']] = true;
                $holders[$opening] = ($holders[$opening] ?? 0) + 1;
            }
        }
        $frame = array();
        foreach ($pages as $page) {
            $own = array_filter($page['children'], static fn (string $opening): bool => 1 === $holders[$opening] || 1 < count($shapes[$opening]), ARRAY_FILTER_USE_KEY);
            // Chrome can differ between pages too (a related-posts sidebar, a
            // submenu open on one page). The content is then what is no
            // landmark, or what holds the main one.
            if (1 < count($own)) $own = array_filter($own, static fn (array $child): bool => !($child['box']['chrome'] ?? false));
            if (1 < count($own)) $own = array_filter($own, static fn (array $child): bool => $child['box']['main'] ?? false);
            if (1 === count($own) && null !== current($own)['box']) $frame[(string) key($own)] = true;
        }
        foreach (array_keys($frame) as $opening) {
            $boxes = array_values(array_filter(array_map(static fn (array $page): ?array => $page['children'][$opening]['box'] ?? null, $pages)));
            if (count($boxes) < 2) continue;
            $key = self::key($parent, (string) $opening);
            $keys[] = $key;
            self::collectKeys($boxes, $key, $keys);
        }
    }

    /**
     * @param array<string, true> $keys
     * @param \SplObjectStorage<DOMElement, null> $elements
     */
    private static function collectElements(DOMElement $element, string $parent, array $keys, \SplObjectStorage $elements): void
    {
        $children = self::children($element);
        $holders = array_count_values(array_column($children, 0));
        foreach ($children as [$opening, $child]) {
            $key = self::key($parent, $opening);
            if (1 !== $holders[$opening] || !isset($keys[$key])) continue;
            $elements->offsetSet($child);
            self::collectElements($child, $key, $keys, $elements);
        }
    }

    /**
     * Child elements with their start tag, less the numbering a capture adds:
     * the conversion removes it before it looks for its boxes.
     *
     * @return list<array{string, DOMElement}>
     */
    private static function children(DOMElement $element): array
    {
        $children = array();
        foreach ($element->childNodes as $child) {
            if (!$child instanceof DOMElement || in_array($child->tagName, self::UNRENDERED_TAGS, true)) continue;
            $opening = '<' . $child->tagName;
            foreach ($child->attributes as $attribute) if (BoxTree::NODE_ATTRIBUTE !== $attribute->name) $opening .= ' ' . $attribute->name . '="' . htmlspecialchars($attribute->value, ENT_QUOTES) . '"';
            $children[] = array(ShellLandmarkPolicy::withoutResponsiveCorrespondenceMarkup(SubtreeIdentity::normalize($opening . '>')), $child);
        }

        return $children;
    }

    private static function key(string $parent, string $opening): string
    {
        return hash('xxh128', $parent . $opening);
    }
}
