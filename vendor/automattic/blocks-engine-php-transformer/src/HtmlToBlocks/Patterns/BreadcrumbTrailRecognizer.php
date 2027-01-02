<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use DOMElement;

/**
 * Recognizes a source breadcrumb trail: an ordered list of links, named as a
 * breadcrumb by itself or by the landmark around it. Core renders that trail
 * from the page hierarchy, so the source maps onto the breadcrumbs block's
 * own attributes instead of becoming a menu entity per document.
 */
final class BreadcrumbTrailRecognizer
{
    /** The source draws the trail's separators itself, so Core's character is off. */
    public const SOURCE_SEPARATOR_CLASS = 'blocks-engine-breadcrumb-source-separator';

    /**
     * The source generates its separator on the same `li::after` as Core, so
     * its own rules style Core's character once Core's defaults are cancelled.
     */
    public const AFTER_SEPARATOR_CLASS = 'blocks-engine-breadcrumb-after-separator';

    /** @var \WeakMap<DOMElement, bool> */
    private \WeakMap $commerceContexts;

    /**
     * A recognized breadcrumb trail: a breadcrumb-labeled ordered list of
     * links whose items walk one ancestor chain and end at the current
     * document. Core renders that trail from the page hierarchy, so the
     * source trail maps onto the block's own attributes instead of becoming
     * a menu entity per document. The trail's list is the recognized
     * element, whether it reaches this recognizer directly or wrapped in
     * layout its landmark owns.
     *
     * @param callable $createBlock
     */
    public function breadcrumbTrail(DOMElement $element, callable $createBlock, ?NavigationPatternContext $navigationContext): ?PatternRecognitionResult
    {
        if ( null === $navigationContext || ($navigationContext->runtimeIslands()?->isRuntimeDomTarget($element) ?? false) ) {
            return null;
        }
        $list = $this->breadcrumbTrailList($element);
        $commerce = $this->commerceTrail($element, $list, $createBlock, $navigationContext);
        if (null !== $commerce) return $commerce;
        $links = null === $list ? null : $this->qualifiedTrailLinks($list, $navigationContext);
        if ( null === $links ) {
            return null;
        }

        return new PatternRecognitionResult($this->breadcrumbTrailBlock($list, $element, $links, $createBlock, $navigationContext));
    }

    /** Commerce trails can cross taxonomy routes and end in an unlinked label. */
    private function commerceTrail(DOMElement $element, ?DOMElement $list, callable $createBlock, NavigationPatternContext $context): ?PatternRecognitionResult
    {
        if (!$list && !$this->hasBreadcrumbSignal($element) && !$this->endsAtPageHeading($element)) {
            if (!MenuVocabulary::isMenuLandmark($element)) return null;
            $signaled = false;
            foreach ($element->getElementsByTagName('a') as $link) {
                if ($this->hasBreadcrumbSignal($link)) $signaled = true;
            }
            if (!$signaled) return null;
        }
        $host = $list ?? $element;
        $document = $context->session()->sourcePath();
        $crumbs = $items = $separators = array();
        $separator = '';
        foreach ($host->childNodes as $node) {
            if (!$node instanceof DOMElement && !$node instanceof \DOMText) continue;
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
            $icon = null;
            if ('' === $text) {
                $link = $list && $node instanceof DOMElement ? SourceDom::onlyChildElement($node, 'a') : null;
                $icon = $link ? self::iconLabel($link) : null;
                // A crumb Core cannot label leaves the authored list in place.
                if (null === $icon && $link?->childElementCount) return null;
                if (null === $icon) continue;
            }
            if (!$list && $node instanceof \DOMText && preg_match('~^([>›»/→])\s*(.+)$~uD', $text, $parts)) {
                if ('' !== $separator && $separator !== $parts[1]) return null;
                $separator = $parts[1];
                $text = $parts[2];
            }
            if (in_array($text, array('>', '›', '»', '/', '→'), true)) {
                if ('' !== $separator && $separator !== $text) return null;
                $separator = $text;
                if ($node instanceof DOMElement) $separators[] = $node;
                continue;
            }
            if ($node instanceof DOMElement && !in_array(strtolower($node->tagName), $list ? array('li') : array('a', 'span', 'strong', 'b'), true)) return null;
            $anchor = $node instanceof DOMElement ? ('a' === strtolower($node->tagName) ? $node : $node->getElementsByTagName('a')->item(0)) : null;
            if ($node instanceof DOMElement && $node->getElementsByTagName('a')->length > 1) return null;
            // An anchor without a destination is the current page's plain label.
            if (!$list && $anchor && !$anchor->hasAttribute('href')) $anchor = null;
            $href = $anchor?->getAttribute('href') ?? '';
            $route = self::trailRoute($href, $document);
            if ($anchor && null === $route) return null;
            if ($anchor && $context->targetsCurrentDocument($href)) $route = null;
            $label = $icon ? $icon['name'] : ($anchor ? trim(preg_replace('/\s+/u', ' ', $anchor->textContent) ?? '') : $text);
            if ('' === $label) return null;
            $crumb = array('label' => $label, 'route' => $route);
            // A crumb can name a section of its page (`/#shop`); the plan
            // resolves the route and puts the section back on it.
            $fragment = null === $route ? '' : (string) parse_url($href, PHP_URL_FRAGMENT);
            if ('' !== $fragment) $crumb['fragment'] = $fragment;
            if ($icon) $crumb['icon'] = $icon['classes'];
            $crumbs[] = $crumb;
            if ($node instanceof DOMElement) $items[count($crumbs) - 1] = $node;
        }
        if (count($crumbs) < 2 || in_array(null, array_column(array_slice($crumbs, 0, -1), 'route'), true)) return null;
        $last = array_key_last($crumbs);
        if (null !== $crumbs[$last]['route']) return null;
        if (!$list && '' === $separator) return null;
        $root = $element->ownerDocument?->getElementsByTagName('body')->item(0);
        if (!$root instanceof DOMElement) return null;
        $this->commerceContexts ??= new \WeakMap();
        if (!($this->commerceContexts[$root] ??= (new CommerceStructureRecognizer())->hasProductBreadcrumbContext($root))) return null;

        $attributes = array(
            'showOnHomePage' => true,
            'showHomeItem' => '/' === $crumbs[0]['route'],
            'metadata' => array('blocksEngineBreadcrumbTrail' => $crumbs, 'blocksEngineCommerceBreadcrumb' => true),
        );
        if ('' === $separator) {
            list($separator, $marker) = $this->trailSeparator(array_values($items), $context);
        } else {
            $marker = $this->separatorMarker($separators ? $context->resolvedDeclarations($separators[0]) : array(), $context, !$list && $separators ? $this->separatorSpaces($separators[0], $context) : array());
        }
        if ('' !== $separator) $attributes['separator'] = $separator;
        $class = $list ? $this->installTrailSubjects($list, $element, array_values($items), $separator, $context) : SourceDom::attr($element, 'class');
        if (!$list) $this->installRunSubjects($items, $separators, $last, $context);
        $class = SourceDom::mergeClassNames($class, $marker);
        if ('' !== $class) $attributes['className'] = $class;
        // A list trail's box is painted by its rules on Core's <ol>.
        $style = $list ? array() : $context->resolvedStyleAttributes($host);
        if ($style) $attributes['style'] = $style;
        return new PatternRecognitionResult($createBlock('core/breadcrumbs', $attributes, array(), $element));
    }

    /**
     * Whether a run of links closes on an unlinked label that repeats the
     * page's own heading. Hosted stores print a product's trail this way, with
     * no list and no breadcrumb wording for a class or label to match.
     */
    private function endsAtPageHeading(DOMElement $element): bool
    {
        $last = $element->lastElementChild;
        if ( null === $last || $last === $element->firstElementChild || ! in_array(strtolower($last->tagName), array( 'a', 'span', 'strong', 'b' ), true)
            || $last->hasAttribute('href') || 0 !== $last->getElementsByTagName('a')->length ) {
            return false;
        }
        $text = static fn (DOMElement $node): string => trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
        $label = $text($last);
        foreach ( $element->ownerDocument?->getElementsByTagName('h1') ?? array() as $heading ) {
            if ( '' !== $label && $label === $text($heading) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Core paints the separator as generated content with its own margin and
     * fade, so a separator the source draws elsewhere has its opacity and
     * margins restated there. A side without a margin of its own keeps Core's:
     * the source spaces it with its items, its padding or white space.
     *
     * @param array<string, string> $declared The source separator's declarations.
     * @param array<string, bool>   $spaces   Sides on which the source's own text spaces it.
     */
    private function separatorMarker(array $declared, NavigationPatternContext $context, array $spaces = array()): string
    {
        $value = static function (string $property) use ($declared): string {
            $value = trim($declared[$property] ?? '');
            return 1 === preg_match('/[{}<>;]/', $value) ? '' : $value;
        };
        $restated = array();
        foreach (array('left', 'right') as $side) {
            $margin = $value('margin-' . $side);
            if ('' !== $margin) $restated[] = 'margin-' . $side . ':' . $margin;
        }
        $restated[] = 'opacity:' . ('' === $value('opacity') ? '1' : $value('opacity'));
        if (in_array(true, $spaces, true)) {
            $content = ($spaces['left'] ? '" " ' : '') . 'var(--separator,"/")' . ($spaces['right'] ? ' " "' : '');
            array_push($restated, 'content:' . $content, 'content:' . $content . '/""', 'white-space:pre');
            foreach (array_keys(array_filter($spaces)) as $side) {
                if ('' === $value('margin-' . $side)) $restated[] = 'margin-' . $side . ':0';
            }
        }
        $declarations = implode(';', $restated);
        $marker = 'blocks-engine-breadcrumb-separator-' . substr(hash('sha256', $declarations), 0, 12);
        $context->session()->generatedSupportStylesheetState()->registerBreadcrumbSeparator(
            $marker,
            '.wp-block-breadcrumbs.' . $marker . ' li:not(:last-child)::after{' . $declarations . '}'
        );
        return $marker;
    }

    /**
     * The sides on which the source draws a space beside an inline separator,
     * in its own text or between it and the next crumb. Items of a flex or
     * grid holder collapse theirs.
     *
     * @return array<string, bool>
     */
    private function separatorSpaces(DOMElement $separator, NavigationPatternContext $context): array
    {
        $holder = $separator->parentNode;
        if ( $holder instanceof DOMElement && 1 === preg_match('/flex|grid/', $context->resolvedDeclarations($holder)['display'] ?? '') ) {
            return array();
        }

        return array(
            'left' => 1 === preg_match('/^\s/', $separator->textContent) || 1 === preg_match('/\s$/', $separator->previousSibling->textContent ?? ''),
            'right' => 1 === preg_match('/\s$/', $separator->textContent) || 1 === preg_match('/^\s/', $separator->nextSibling->textContent ?? ''),
        );
    }

    /**
     * The trail list an element stands for: the ordered list itself, or the
     * one ordered list a trail landmark of its own holds directly. The breadcrumb
     * signal may name the list, the landmark, or a landmark around the list
     * — layout wrappers between a breadcrumb landmark and its list keep the
     * list's own naming empty, and stay ordinary groups.
     */
    private function breadcrumbTrailList(DOMElement $element): ?DOMElement
    {
        $tag = strtolower($element->tagName);
        if ( 'ol' === $tag ) {
            $list = $element;
        } else {
            // Only a trail's own landmark absorbs its list in place: a holder
            // the breadcrumb signal names, or a nav landmark. An unsignaled
            // layout wrapper keeps its own box for recursion to reach the list.
            if ( ! $this->hasBreadcrumbSignal($element) && ! MenuVocabulary::isMenuLandmark($element) ) {
                return null;
            }
            $lists = array();
            foreach ( $element->childNodes as $child ) {
                if ( $child instanceof DOMElement && 'ol' === strtolower($child->tagName) ) {
                    $lists[] = $child;
                }
            }
            // The landmark must hold the trail and nothing else: anything
            // beside it has no home in the single core block.
            $list = 1 === count($lists) && $this->soleElementChild($element, $lists[0]) ? $lists[0] : null;
        }
        if ( null === $list ) {
            return null;
        }
        if ( ! $this->hasBreadcrumbSignal($element) && ! $this->hasBreadcrumbSignal($list) && ! $this->enclosingBreadcrumbSignal($list) ) {
            return null;
        }

        return $list;
    }

    /** Whether a landmark around the list carries the breadcrumb signal. */
    private function enclosingBreadcrumbSignal(DOMElement $list): bool
    {
        for ( $ancestor = $list->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode instanceof DOMElement ? $ancestor->parentNode : null ) {
            if ( $this->hasBreadcrumbSignal($ancestor) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A qualified trail list the element wraps deeper in its subtree, beneath
     * layout between the landmark and the list. The list keeps the
     * recognition; the element only steps aside for it, so a list that only
     * resembles a trail never gives up its landmark's menu conversion.
     */
    public function wrappedBreadcrumbTrailList(DOMElement $element, NavigationPatternContext $navigationContext): ?DOMElement
    {
        if ( 'ol' === strtolower($element->tagName) ) {
            return null;
        }
        $signaled = $this->hasBreadcrumbSignal($element);
        foreach ( $element->getElementsByTagName('ol') as $list ) {
            if ( ! $list instanceof DOMElement
                || ( ! $signaled && ! $this->hasBreadcrumbSignal($list) && ! $this->enclosingBreadcrumbSignal($list) ) ) {
                continue;
            }
            if ( null !== $this->qualifiedTrailLinks($list, $navigationContext) ) {
                return $list;
            }
        }

        return null;
    }

    /**
     * The trail's links when its items walk one ancestor chain that ends at
     * the current document; null when the list is not a qualified trail.
     *
     * @return list<array{item: DOMElement, anchor: DOMElement, href: string}>|null
     */
    private function qualifiedTrailLinks(DOMElement $list, NavigationPatternContext $navigationContext): ?array
    {
        $items = array();
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( 'li' !== strtolower($child->tagName) ) {
                return null;
            }
            $items[] = $child;
        }
        if ( count($items) < 2 ) {
            return null;
        }

        // One link per item: separators live in generated content, not in
        // source nodes, and a label cannot nest another link.
        $links = array();
        $current = $this->currentTitleItem($items);
        foreach ( $items as $item ) {
            if ( null !== $current && $item === end($items) ) {
                break;
            }
            $children = array();
            foreach ( $item->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    $children[] = $child;
                }
            }
            if ( 1 !== count($children) || 'a' !== strtolower($children[0]->tagName) ) {
                return null;
            }
            $anchor = $children[0];
            $href = trim(SourceDom::attr($anchor, 'href'));
            // Only a trail the runtime rebuilds from its source crumbs can
            // carry an icon; Core's own items hold plain labels.
            $named = '' !== trim($anchor->textContent ?? '') || ( null !== $current && null !== self::iconLabel($anchor) );
            if ( '' === $href || ! $named || 0 !== $anchor->getElementsByTagName('a')->length ) {
                return null;
            }
            $links[] = array( 'item' => $item, 'anchor' => $anchor, 'href' => $href );
        }

        // The trail is recognized only when its items walk one ancestor
        // chain that ends at the current document; anything else stays on
        // the ordinary menu path.
        $document = $navigationContext->session()->sourcePath();
        $routes = array();
        foreach ( $links as $link ) {
            $route = self::trailRoute((string) $link['href'], $document);
            if ( null === $route ) {
                return null;
            }
            $routes[] = $route;
        }
        if ( null !== $current ) {
            $links[] = $current;
            return $links;
        }
        for ( $depth = 1; $depth < count($routes); $depth++ ) {
            if ( ! str_starts_with($routes[$depth], $routes[$depth - 1]) || strlen($routes[$depth]) <= strlen($routes[$depth - 1]) ) {
                return null;
            }
        }
        if ( ! $navigationContext->targetsCurrentDocument((string) $links[count($links) - 1]['href']) ) {
            return null;
        }

        return $links;
    }

    /**
     * The unlinked last item that names the post being viewed: its whole text
     * is the heading of the document's article. WordPress themes print this
     * trail with ancestors (a posts page, a category) that a post's URL does
     * not nest under. Core renders the item from the viewed post, so it
     * carries no href. An archive's heading heads no article, and its trail
     * stays authored.
     *
     * @param list<DOMElement> $items
     * @return array{item: DOMElement, anchor: DOMElement, href: string}|null
     */
    private function currentTitleItem(array $items): ?array
    {
        $item = $items[count($items) - 1];
        $document = $item->ownerDocument;
        if ( null === $document || 0 !== $item->getElementsByTagName('a')->length || 1 < $item->childElementCount ) {
            return null;
        }
        $text = static fn (DOMElement $element): string => trim(preg_replace('/\s+/u', ' ', $element->textContent) ?? '');
        foreach ( $document->getElementsByTagName('h1') as $heading ) {
            if ( '' === $text($item) || $text($heading) !== $text($item) ) {
                continue;
            }
            for ( $owner = $heading->parentNode; $owner instanceof DOMElement; $owner = $owner->parentNode ) {
                if ( 'article' !== strtolower($owner->tagName) && ! in_array('single-post', SourceDom::tokens(SourceDom::attr($owner, 'class')), true) ) {
                    continue;
                }
                return array( 'item' => $item, 'anchor' => $item->firstElementChild ?? $item, 'href' => '' );
            }
        }

        return null;
    }

    /**
     * The trail block: the source separator, link color and surface mapped
     * onto the block's own attributes, with no route-named attribute
     * that would make each document need its own menu entity.
     *
     * The separator's own color (the source often paints the glyph, e.g.
     * `#888`) has no home: core/breadcrumbs styles the separator character
     * only, so that color stays on the projected author styles.
     *
     * @param list<array<string, mixed>> $links
     * @param callable $createBlock
     */
    private function breadcrumbTrailBlock(DOMElement $list, DOMElement $element, array $links, callable $createBlock, NavigationPatternContext $navigationContext): array
    {
        $attributes = array();
        $items = array_column($links, 'item');
        list($separator, $marker) = $this->trailSeparator($items, $navigationContext);
        $className = SourceDom::mergeClassNames($this->installTrailSubjects($list, $element, $items, $separator, $navigationContext), $marker);
        if ( '' !== $className ) {
            $attributes['className'] = $className;
        }
        if ( '' !== $separator && '/' !== $separator ) {
            $attributes['separator'] = $separator;
        }
        $document = $navigationContext->session()->sourcePath();
        if ( '/' !== self::trailRoute((string) $links[0]['href'], $document) ) {
            $attributes['showHomeItem'] = false;
        }
        $style = $this->trailStyleAttributes($list, $links[0]['anchor'], $navigationContext);
        if ( array() !== $style ) {
            $attributes['style'] = $style;
        }

        // Core labels crumbs with page titles; the source's own labels travel
        // by resolved route so the theme runtime can restore them.
        $trail = array();
        foreach ( $links as $link ) {
            $crumb = array(
                'route' => self::trailRoute((string) $link['href'], $document),
                // The viewed post's own title is Core's to render.
                'label' => '' === $link['href'] ? '' : trim(preg_replace('/\s+/', ' ', $link['anchor']->textContent ?? '') ?? ''),
            );
            $icon = '' === $link['href'] || '' !== $crumb['label'] ? null : self::iconLabel($link['anchor']);
            if ( null !== $icon ) {
                $crumb['label'] = $icon['name'];
                $crumb['icon'] = $icon['classes'];
            }
            $trail[] = $crumb;
        }
        $attributes['metadata']['blocksEngineBreadcrumbTrail'] = $trail;

        return $createBlock('core/breadcrumbs', $attributes, array(), $element);
    }

    /**
     * Core renders a bare `<ol><li><a>` inside its wrapper, so the rules
     * written for the source list, its items and their links address those
     * parts. The list's own classes stay off the wrapper: with them its box
     * would paint twice, once around the `<ol>` and once on it.
     *
     * An item part is named by its place in the trail, not its index, so a
     * shared template keeps its presentation on a trail of another depth.
     *
     * @param list<DOMElement> $items
     * @return string The block's class name.
     */
    private function installTrailSubjects(DOMElement $list, DOMElement $element, array $items, string $separator, NavigationPatternContext $navigationContext): string
    {
        $projections = $navigationContext->session()->authorSelectorProjectionState();
        $projections->installInnerText($list->getNodePath() ?? '', '.wp-block-breadcrumbs ol');
        // Core's separator attribute already draws a separator character.
        $ownsSeparator = '' === $separator && $this->itemsHoldOnlyLabels($items);
        $last = count($items) - 1;
        foreach ( $items as $index => $item ) {
            $target = self::itemSelector($index, $last);
            $projections->installInnerText($item->getNodePath() ?? '', $target);
            $label = $item->getElementsByTagName('a')->item(0) ?? ( $index === $last ? $item->firstElementChild : null );
            if ( $label instanceof DOMElement ) {
                // Core never links the current item.
                if ( $index === $last ) {
                    $projections->installInnerText($label->getNodePath() ?? '', $target . '>span');
                } else {
                    $projections->installInnerTextLink($label->getNodePath() ?? '', $target . '>a');
                }
            }
        }

        return SourceDom::mergeClassNames(
            $element === $list ? '' : SourceDom::attr($element, 'class'),
            $ownsSeparator ? self::SOURCE_SEPARATOR_CLASS : ''
        );
    }

    /**
     * {@see installTrailSubjects()} for a trail written without a list, whose
     * links, current label and separators stand directly in their holder.
     *
     * @param array<int, DOMElement> $items Crumb elements by their place in the trail.
     * @param list<DOMElement> $separators
     */
    private function installRunSubjects(array $items, array $separators, int $last, NavigationPatternContext $navigationContext): void
    {
        $projections = $navigationContext->session()->authorSelectorProjectionState();
        foreach ( $items as $index => $item ) {
            // Another product's trail can be deeper; its links look like this one's.
            $target = 1 === $last && 0 === $index ? '.wp-block-breadcrumbs li:not(:last-child)' : self::itemSelector($index, $last);
            $link = 'a' === strtolower($item->tagName) ? $item : $item->getElementsByTagName('a')->item(0);
            if ( $index === $last ) {
                $projections->installInnerText($item->getNodePath() ?? '', $target . '>span');
                continue;
            }
            if ( $link instanceof DOMElement ) {
                $projections->installInnerTextLink($link->getNodePath() ?? '', $target . '>a');
            }
            if ( $link !== $item ) {
                $projections->installInnerText($item->getNodePath() ?? '', $target);
            }
        }
        foreach ( $separators as $separator ) {
            $projections->installInnerSubject($separator->getNodePath() ?? '', '.wp-block-breadcrumbs li:not(:last-child)', '::after');
        }
    }

    /** Core's item at a place in the trail, whatever the trail's depth. */
    private static function itemSelector(int $index, int $last): string
    {
        return '.wp-block-breadcrumbs li' . match ( $index ) {
            0 => ':first-child',
            $last => ':last-child',
            default => ':not(:first-child):not(:last-child)',
        };
    }

    /**
     * Whether no item holds an element beside its label, such as an icon that
     * separates it from the next one and that Core's character stands in for.
     *
     * @param list<DOMElement> $items
     */
    private function itemsHoldOnlyLabels(array $items): bool
    {
        foreach ( $items as $item ) {
            if ( 1 < $item->childElementCount || ( 1 === $item->childElementCount && $item !== end($items) && 'a' !== strtolower($item->firstElementChild->tagName ?? '') ) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * An icon-font crumb: a link whose only content is one empty classed
     * element, named for readers by its title or ARIA label.
     *
     * @return array{name: string, classes: string}|null
     */
    private static function iconLabel(DOMElement $anchor): ?array
    {
        $icon = $anchor->firstElementChild;
        if ( '' !== trim($anchor->textContent ?? '') || 1 !== $anchor->childElementCount || 0 !== $icon->childElementCount || ! in_array(strtolower($icon->tagName), array( 'i', 'span' ), true) ) {
            return null;
        }
        $classes = implode(' ', SourceDom::tokens(SourceDom::attr($icon, 'class')));
        $name = trim(SourceDom::attr($anchor, 'aria-label')) ?: trim(SourceDom::attr($anchor, 'title'));

        return '' === $classes || '' === $name ? null : array( 'name' => $name, 'classes' => $classes );
    }

    /** Whether the trail list is the element's only element child. */
    private function soleElementChild(DOMElement $element, DOMElement $child): bool
    {
        foreach ( $element->childNodes as $sibling ) {
            if ( $sibling instanceof DOMElement && $sibling !== $child ) {
                return false;
            }
        }

        return true;
    }

    private function hasBreadcrumbSignal(DOMElement $element): bool
    {
        if ( 1 === preg_match('/breadcrumb/i', SourceDom::attr($element, 'aria-label')) ) {
            return true;
        }
        foreach ( SourceDom::tokens(SourceDom::attr($element, 'class')) as $token ) {
            if ( 1 === preg_match('/breadcrumb/i', $token) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The separator source rules paint between the trail's items, and the
     * block class that gives Core's character the source's margin and opacity.
     *
     * @param list<DOMElement> $items
     * @return array{string, string}
     */
    private function trailSeparator(array $items, NavigationPatternContext $navigationContext): array
    {
        for ( $depth = 1; $depth < count($items); $depth++ ) {
            $separator = $navigationContext->generatedPseudoContent($items[$depth], 'before');
            if ( '' !== $separator ) {
                // A `*::before{margin:0}` reset does not space the separator.
                $declared = array_filter(
                    $navigationContext->pseudoSpacingAndOpacity($items[$depth], 'before'),
                    static fn (string $value, string $property): bool => 'opacity' === $property || 0.0 !== CssLength::toPx($value),
                    ARRAY_FILTER_USE_BOTH
                );
                return array( $separator, $this->separatorMarker($declared, $navigationContext) );
            }
        }
        for ( $depth = 0; $depth < count($items) - 1; $depth++ ) {
            $separator = $navigationContext->generatedPseudoContent($items[$depth], 'after');
            if ( '' !== $separator ) {
                return array( $separator, self::AFTER_SEPARATOR_CLASS );
            }
        }

        return array( '', '' );
    }

    /**
     * The trail's own presentation that the block's style attributes keep:
     * the list's surface, and the links' color as the block's link color. The
     * list's padding stays on its rules, which address Core's `<ol>`.
     *
     * @param array<int, array<string, mixed>> $links
     * @return array<string, mixed>
     */
    private function trailStyleAttributes(DOMElement $list, DOMElement $anchor, NavigationPatternContext $navigationContext): array
    {
        $style = array();
        $trail = $navigationContext->resolvedStyleAttributes($list);
        if ( isset($trail['color']['background']) ) {
            $style['color']['background'] = $trail['color']['background'];
        }
        $linkColor = trim((string) ( $navigationContext->resolvedDeclarations($anchor)['color'] ?? '' ));
        if ( '' !== $linkColor ) {
            $style['color']['link'] = $linkColor;
        }

        return $style;
    }

    /** The site-rooted route an href names, in `/segment/` form; null when unresolvable. */
    private static function trailRoute(string $href, string $document): ?string
    {
        $href = ArtifactPath::stripQueryAndFragment($href);
        if ( '' === $href || 1 === preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $href) ) {
            return null;
        }
        $rooted = str_starts_with($href, '/');
        $path = ArtifactPath::resolveRelativePath($rooted ? ltrim($href, '/') : $href, $rooted ? '' : $document);
        if ( '' === $path ) {
            return $rooted ? '/' : null;
        }
        // Directory-index normalization: the index names its directory, so
        // `/about/index.html` and `/about/` address one route, and the site
        // root's own `index.html` addresses the root route itself.
        if ( str_ends_with($path, '/index.html') ) {
            $path = substr($path, 0, -strlen('/index.html'));
        } elseif ( 'index.html' === $path ) {
            $path = '';
        } elseif ( str_ends_with($path, '.html') ) {
            $path = substr($path, 0, -strlen('.html'));
        } else {
            $path = rtrim($path, '/');
        }
        if ( '' === $path ) {
            return '/';
        }
        if ( str_contains($path, '.') ) {
            return null;
        }

        return '/' . $path . '/';
    }
}
