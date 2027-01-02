<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InertScaffoldingSuppressor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ConditionalStyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Recognizes one link of a `<nav>`, bare or inside wrapper boxes, as a device
 * copy of another, and says which element of the kept copy stands in for which
 * element of the dropped one. Only the link's own content has to match: the
 * wrappers around it may differ, as long as the boxes a navigation item renders
 * can carry both. {@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\AuthorDeviceCopyLowering}
 * decides visibility and restates the dropped copy's presentation.
 *
 * @internal
 */
final class NavigationLinkDeviceCopies
{
    public function __construct(private readonly ConditionalStyleResolver $conditional)
    {
    }

    /** Destination and visible label of an element that is one navigation link, else null. */
    public function signature(DOMElement $element): ?string
    {
        if (!SourceDom::hasAncestorTag($element, array('nav'))) return null;
        $link = self::link($element);
        if (null === $link) return null;
        $anchor = $link['anchor'];
        $text = '';
        $parts = array();
        $named = false;
        foreach ($this->labelNodes($anchor) as $node) {
            if (!$node instanceof DOMElement) {
                $text .= $node->textContent;
                continue;
            }
            $tag = strtolower($node->tagName);
            $parts[] = $tag;
            if ('img' === $tag) array_push($parts, $node->getAttribute('src'), $node->getAttribute('alt'));
            // Two glyphs can share a structure and differ only in their paths.
            if ('svg' === $tag) $parts[] = SourceDom::outerHtml($node);
            $named = $named || 'img' === $tag;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ('' === $text) $text = trim($anchor->getAttribute('aria-label') ?: $anchor->getAttribute('title'));
        if ('' === $text && !$named) return null;

        return implode("\0", array('navigation-link', trim($anchor->getAttribute('href')), $anchor->getAttribute('target'), $text, ...$parts));
    }

    /**
     * Each element of the kept copy with the dropped copy's counterpart. An
     * element without one takes the given display where the dropped copy shows.
     * A label element is rendered only when author styles address it. Null when
     * the kept copy's boxes cannot carry the dropped copy.
     *
     * @return list<array{0: DOMElement, 1: ?DOMElement, 2: string, 3: bool}>|null
     */
    public function pairs(DOMElement $kept, DOMElement $copy): ?array
    {
        $keptLink = self::link($kept);
        $copyLink = self::link($copy);
        if (null === $keptLink || null === $copyLink) return null;
        // A bare link is the navigation item itself; a wrapped one sits inside it.
        if ($kept->isSameNode($keptLink['anchor']) !== $copy->isSameNode($copyLink['anchor'])) return null;

        $boxes = $keptLink['boxes'];
        $copyBoxes = $copyLink['boxes'];
        if (count($copyBoxes) > count($boxes)) $copyBoxes = array_values(array_filter($copyBoxes, $this->isStyled(...)));
        if (count($copyBoxes) > count($boxes)) return null;
        foreach (array_merge($copyLink['empty'], self::nestedEmpty($kept, $keptLink['empty'])) as $empty) {
            if (!$this->takesNoRoom($empty)) return null;
        }

        $pairs = array(array($kept, $copy, '', false));
        // Counterparts line up from the link outwards.
        $extra = count($boxes) - count($copyBoxes);
        foreach ($boxes as $index => $box) $pairs[] = array($box, $copyBoxes[ $index - $extra ] ?? null, 'contents', false);
        foreach ($keptLink['empty'] as $empty) if ($empty->parentNode?->isSameNode($kept)) $pairs[] = array($empty, null, 'none', false);
        if (!$kept->isSameNode($keptLink['anchor'])) $pairs[] = array($keptLink['anchor'], $copyLink['anchor'], '', false);
        $labels = array();
        foreach (array($keptLink['anchor'], $copyLink['anchor']) as $anchor) {
            $labels[] = array_values(array_filter(iterator_to_array($this->labelNodes($anchor), false), static fn (\DOMNode $node): bool => $node instanceof DOMElement));
        }
        foreach ($labels[0] as $index => $element) $pairs[] = array($element, $labels[1][$index], '', true);

        return $pairs;
    }

    /**
     * Drop the kept copy's empty boxes that {@see self::pairs()} proved to take
     * no room. A navigation item renders its wrapper boxes only where each
     * holds nothing but the next one.
     */
    public function dropNestedEmptyBoxes(DOMElement $kept): void
    {
        foreach (self::nestedEmpty($kept, self::link($kept)['empty'] ?? array()) as $empty) $empty->parentNode?->removeChild($empty);
    }

    /**
     * @param list<DOMElement> $empty
     * @return list<DOMElement>
     */
    private static function nestedEmpty(DOMElement $element, array $empty): array
    {
        return array_values(array_filter($empty, static fn (DOMElement $box): bool => !$box->parentNode?->isSameNode($element)));
    }

    /** Whether author styles address the element at any width. */
    public function isStyled(DOMElement $element): bool
    {
        return array() !== $this->conditional->authorDeclaredValuesAtAnyViewport($element, null)
            || array() !== $this->conditional->stateAndPseudoElementDeclarations($element);
    }

    /**
     * The link, the wrapper boxes between it and the element, outermost first,
     * and the empty boxes beside them. Null for any other content: menus,
     * controls and text beside a link are not copies of one link.
     *
     * @return array{anchor: DOMElement, boxes: list<DOMElement>, empty: list<DOMElement>}|null
     */
    private static function link(DOMElement $element): ?array
    {
        $isLink = static fn (DOMElement $node): bool => 'a' === strtolower($node->tagName) && $node->hasAttribute('href');
        if ($isLink($element)) return array('anchor' => $element, 'boxes' => array(), 'empty' => array());
        $boxes = $empty = array();
        for ($box = $element; !$isLink($box); $box = $next) {
            if (!in_array(strtolower($box->tagName), array('div', 'span'), true)) return null;
            if ($box !== $element) $boxes[] = $box;
            $next = null;
            foreach ($box->childNodes as $child) {
                if (XML_COMMENT_NODE === $child->nodeType) continue;
                if (!$child instanceof DOMElement) {
                    if ('' !== trim((string) $child->textContent)) return null;
                } elseif (0 === $child->childElementCount && '' === trim($child->textContent) && in_array(strtolower($child->tagName), array('div', 'span'), true)) {
                    $empty[] = $child;
                } elseif (null !== $next) {
                    return null;
                } else {
                    $next = $child;
                }
            }
            if (null === $next) return null;
        }

        return array('anchor' => $box, 'boxes' => $boxes, 'empty' => $empty);
    }

    /**
     * The link's content in document order, without the copies that only
     * measure its text, which no label keeps.
     *
     * @return iterable<\DOMNode>
     */
    private function labelNodes(\DOMNode $parent): iterable
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if (InertScaffoldingSuppressor::isMeasurementCopy($child, $this->conditional->isDisplayNoneAtEveryViewport(...))) continue;
                yield $child;
                yield from $this->labelNodes($child);
            } elseif (XML_COMMENT_NODE !== $child->nodeType) {
                yield $child;
            }
        }
    }

    /** Whether an empty box can go without moving or unpainting anything beside it. */
    private function takesNoRoom(DOMElement $empty): bool
    {
        $parent = $empty->parentNode;
        if (!$parent instanceof DOMElement || array() !== $this->conditional->stateAndPseudoElementDeclarations($empty)) return false;
        // A grid cell, a gap and spread-out items each give an empty child a place.
        foreach ($this->conditional->authorDeclaredValuesAtAnyViewport($parent, null) as $property => $values) {
            foreach (array_map(CssValueInspector::comparable(...), $values) as $value) {
                if (('display' === $property && str_contains($value, 'grid'))
                    || (in_array($property, array('justify-content', 'align-content', 'place-content'), true) && str_contains($value, 'space-'))
                    || (in_array($property, array('gap', 'row-gap', 'column-gap'), true) && !self::isZero($value))) return false;
            }
        }
        foreach ($this->conditional->authorDeclaredValuesAtAnyViewport($empty, null) as $property => $values) {
            if (1 !== preg_match('/^(?:(?:min-)?(?:width|height|inline-size|block-size)|padding|margin|border|outline|background|flex$|flex-(?:grow|basis)|aspect-ratio|box-shadow)/', $property)
                || 1 === preg_match('/^(?:border|outline).*-(?:color|style|radius)$/', $property)) continue;
            foreach (array_map(CssValueInspector::comparable(...), $values) as $value) {
                if (!self::isZero($value)) return false;
            }
        }

        return true;
    }

    private static function isZero(string $value): bool
    {
        return 1 === preg_match('/^(?:(?:0(?:\.0+)?(?:[a-z]+|%)?)(?:\s+(?:0(?:[a-z]+|%)?|solid|none|currentcolor|#[0-9a-f]+))*|none|normal|auto|transparent)$/', $value);
    }
}
