<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;
use DOMText;

/**
 * Reads the shape of a source list: its members, item wrappers, nested
 * lists, and whether its items carry structure core/list cannot hold.
 */
final class ListStructure
{
    /** @param (Closure(): HtmlTransformerSession)|null $session The transform session, read once a document is bound. */
    public function __construct(
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly ?Closure $session = null
    ) {
    }

    /**
     * The sole paragraph of a list item when it is the item's own text:
     * `<li><p>text</p></li>` (site-builder rich text) that core/list-item
     * holds as `<li>text</li>`. The paragraph carries no attribute, the
     * box tree proves it renders as the item's text at every captured
     * viewport ({@see BoxTreeWrapperEvidence::rendersAsParentText()}), no
     * author rule gives it a generated box, and removing it changes which
     * author rules reach the item and the paragraph's content. Without
     * evidence its margins are unproven and it stays structure.
     */
    public function neutralItemParagraph(DOMElement $item): ?DOMElement
    {
        if ( null === $this->session || 'li' !== strtolower($item->tagName) ) {
            return null;
        }
        $paragraph = null;
        foreach ( $item->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( null !== $paragraph || 'p' !== strtolower($child->tagName) ) {
                    return null;
                }
                $paragraph = $child;
            } elseif ( ! $child instanceof DOMText || '' !== trim($child->data) ) {
                return null;
            }
        }
        if ( null === $paragraph || $paragraph->hasAttributes() ) {
            return null;
        }
        $session = ($this->session)();
        if ( ! $session->boxTreeWrapperEvidence()->rendersAsParentText($paragraph) ) {
            return null;
        }

        $before = $session->sourceStyleResolutionState()->selectorMatchCache;
        // A generated box is not in the captured box of the paragraph.
        if ( $this->hasGeneratedBoxRule($session, $paragraph, $before) ) {
            return null;
        }
        $nodes = array_merge(array( $item ), SourceDom::descendantElements($paragraph));
        $matchedBefore = array_map(fn (DOMElement $node): array => array_keys($this->matchedRules($session, $node, $before)), $nodes);
        $next = $paragraph->nextSibling;
        $children = iterator_to_array($paragraph->childNodes);
        SourceDom::unwrapElement($paragraph);
        try {
            $after = new CssSelectorMatchCache();
            foreach ( $nodes as $index => $node ) {
                if ( array_keys($this->matchedRules($session, $node, $after)) !== $matchedBefore[$index] ) {
                    return null;
                }
            }
        } finally {
            $item->insertBefore($paragraph, $next);
            foreach ( $children as $child ) {
                $paragraph->appendChild($child);
            }
        }

        return $paragraph;
    }

    /** Whether an author rule gives `$element` a generated box (`p::before`), state aside. */
    private function hasGeneratedBoxRule(HtmlTransformerSession $session, DOMElement $element, CssSelectorMatchCache $cache): bool
    {
        foreach ( $session->authorStyleAnalysis()->styleRules() as $rule ) {
            foreach ( $rule['selectors'] as $selector ) {
                $text = trim((string) ($selector['selector'] ?? ''));
                if ( 1 !== preg_match('/^(.*?)::?(?:before|after|marker|first-line|first-letter)$/is', $text, $match) ) {
                    continue;
                }
                $base = trim((string) preg_replace('/::?(?:hover|focus|focus-within|focus-visible|active|visited|target)\b/i', '', $match[1]));
                if ( '' === $base || '*' === $base ) {
                    continue;
                }
                $parsed = CssSelectorMatcher::parse($base);
                if ( ! ($parsed['supported'] ?? false) || $cache->matches($element, $base, $parsed, true)['matches'] ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<string, array<string, mixed>> Author rules matching `$node`, keyed in cascade order. */
    private function matchedRules(HtmlTransformerSession $session, DOMElement $node, CssSelectorMatchCache $cache): array
    {
        $matched = array();
        foreach ( $session->authorStyleRuleCandidates($node, $cache) as $rule ) {
            if ( is_array($rule['parsed'] ?? null) && $cache->matches($node, (string) $rule['selector'], $rule['parsed'], true)['matches'] ) {
                $matched[(string) $rule['key']] = $rule;
            }
        }
        ksort($matched);
        return $matched;
    }

    /**
     * The element members of a list, with presentational item wrappers
     * flattened. Component libraries emit `ul > div > li` (one div per
     * carousel or ticker slot); browsers render those items as list items,
     * so each wrapped `li` is a member of the list like a direct child.
     *
     * @return list<DOMElement>
     */
    public function listMemberElements(DOMElement $list): array
    {
        $members = array();
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( ! $this->isListItemWrapper($child) ) {
                $members[] = $child;
                continue;
            }
            foreach ( $child->childNodes as $wrapped ) {
                if ( $wrapped instanceof DOMElement ) {
                    $members[] = $wrapped;
                }
            }
        }

        return $members;
    }

    /** Whether a list child is a `div` holding only list items and whitespace. */
    public function isListItemWrapper(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( 'div' !== strtolower($element->tagName)
            || ! $parent instanceof DOMElement
            || ! in_array(strtolower($parent->tagName), array( 'ul', 'ol', 'menu' ), true)
        ) {
            return false;
        }
        $hasItem = false;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'li' === strtolower($child->tagName) ) {
                $hasItem = true;
                continue;
            }
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            return false;
        }

        return $hasItem;
    }

    /** @return list<DOMElement> */
    public function nestedListRoots(DOMElement $item): array
    {
        $lists = array();
        foreach ( $item->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'ul', 'ol', 'menu' ), true) ) {
                $lists[] = $child;
            }
        }

        return $lists;
    }

    /**
     * Whether a non-item child of a list carries content a reader would see.
     * Scripts, templates and empty wrappers are not content.
     */
    public function listNonItemChildCarriesContent(DOMElement $child): bool
    {
        $tagName = strtolower($child->tagName);
        if ( in_array($tagName, array( 'script', 'style', 'template', 'link', 'meta' ), true) ) {
            return false;
        }

        if ( '' !== trim($child->textContent ?? '') ) {
            return true;
        }

        foreach ( array( 'img', 'svg', 'video', 'audio', 'iframe', 'canvas', 'picture', 'input', 'select', 'textarea', 'button' ) as $embedded ) {
            if ( 0 < $child->getElementsByTagName($embedded)->length ) {
                return true;
            }
        }

        return in_array($tagName, array( 'img', 'svg', 'video', 'audio', 'iframe', 'canvas', 'picture', 'input', 'select', 'textarea', 'button' ), true);
    }

    public function listContainsStructuralItemContent(DOMElement $list): bool
    {
        foreach ( $this->listMemberElements($list) as $child ) {
            if ( ! $child instanceof DOMElement || 'li' !== strtolower($child->tagName) ) {
                // A source that puts content directly in a list still renders
                // it. core/list only carries list items, so such a list has to
                // decompose or that content is dropped on the floor.
                if ( $child instanceof DOMElement && $this->listNonItemChildCarriesContent($child) ) {
                    return true;
                }
                continue;
            }

            // A paragraph the capture proves renders as its list item's own
            // text is the item's content, not structure inside it.
            $paragraph = $this->neutralItemParagraph($child);
            $content = (null !== $paragraph ? $paragraph : $child)->cloneNode(true);
            if ( ! $content instanceof DOMElement ) {
                continue;
            }

            foreach ( $this->nestedListRoots($content) as $nestedList ) {
                $content->removeChild($nestedList);
            }

            foreach ( $content->getElementsByTagName('*') as $descendant ) {
                if ( ! $descendant instanceof DOMElement ) {
                    continue;
                }

                $tagName = strtolower($descendant->tagName);
                if ( 'a' !== $tagName && 'br' !== $tagName && ! $this->sourceElementClassifier->isInlineContentElement($tagName) ) {
                    return true;
                }
            }
        }

        return false;
    }

    public function isStructuralListItem(DOMElement $item): bool
    {
        $list = $item->parentNode;
        if ( $list instanceof DOMElement && $this->isListItemWrapper($list) ) {
            $list = $list->parentNode;
        }
        return $list instanceof DOMElement
            && in_array(strtolower($list->tagName), array( 'ul', 'ol', 'menu' ), true)
            && $this->listContainsStructuralItemContent($list);
    }
}
