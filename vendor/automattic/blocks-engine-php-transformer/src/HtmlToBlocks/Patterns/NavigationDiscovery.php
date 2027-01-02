<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CapturedDialogConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleRecognizer;
use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use DOMElement;

/** Finds source landmarks, rows, menu chrome, and owned submenu shapes. @internal */
final class NavigationDiscovery
{
    private NavigationToggleRecognizer $toggleRecognizer;

    public static function withToggleRecognizer(NavigationToggleRecognizer $toggleRecognizer): self
    {
        $discovery = new self();
        $discovery->toggleRecognizer = $toggleRecognizer;
        return $discovery;
    }

    /**
     * Wrappers a menu item may place between its `li` and its one anchor.
     * They hold the link without changing its destination, so the item stays
     * one navigation link whether or not a builder adds them: a `<label>`
     * used as a dropdown toggle target reads the same as a `<span>` or `<div>`.
     */
    public const ANCHOR_CARRIER_TAGS = array( 'span', 'label', 'div', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' );

    /**
     * Element tags that, when they appear inside a repeated link item but
     * outside its single anchor, mark the item as a content card rather than
     * a menu item: meta timestamps, media artwork, and interactive embeds a
     * navigation-link label has nowhere to keep.
     */
    private const CARD_CONTENT_ELEMENT_TAGS = array(
        'svg', 'img', 'picture', 'time', 'video', 'audio', 'iframe', 'canvas',
        'table', 'form', 'button', 'input', 'select', 'textarea',
    );

    /**
     * Whether a menu toggle's controlled panel holds its list through
     * sole-child wrappers, so the panel itself becomes the navigation rather
     * than deferring to the wrapper (#6807).
     */
    public function ownsToggledPanelList(DOMElement $element, ?NavigationPatternContext $navigationContext): bool
    {
        return array() !== $this->toggledPanelListWrappers($element, $navigationContext);
    }

    public function claimsBeforeAuthorOwnedLayout(DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);
        $role = strtolower($element->hasAttribute('role') ? $element->getAttribute('role') : '');
        if ( 'nav' === $tag || 'navigation' === $role ) {
            return true;
        }

        return $this->isWrappedLandmarkLinkRun($element) || MenuVocabulary::isCurrentPageLinkRun($element) || MenuVocabulary::isHeaderLinkRun($element) || $this->hasHeaderLinkCluster($element) || $this->hasRepeatedLinkItems($element) || $this->hasButtonDropdownChild($element) || $this->holdsAriaMenu($element) || self::isCapturedMenuRow($element);
    }

    /**
     * The WAI-ARIA menu pattern: a list with `role="menu"` or `role="menubar"`
     * whose items link as `role="menuitem"`, as the element itself or as its
     * direct child. The author declared the list a menu, so it is navigation
     * even where a parent's CSS layout places it.
     */
    private function holdsAriaMenu(DOMElement $element): bool
    {
        foreach ( array_merge(array( $element ), iterator_to_array($element->childNodes)) as $list ) {
            if ( ! $list instanceof DOMElement || ! in_array(strtolower($list->tagName), array( 'ul', 'ol' ), true) || ! in_array(strtolower(SourceDom::attr($list, 'role')), array( 'menu', 'menubar' ), true) ) {
                continue;
            }
            foreach ( $list->getElementsByTagName('a') as $link ) {
                if ( 'menuitem' === strtolower(SourceDom::attr($link, 'role')) && '' !== trim(SourceDom::attr($link, 'href')) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A custom-element host whose only element child is a navigation landmark.
     *
     * Builders wrap an ordinary `<nav>` in a presentation-only custom element.
     * That host is not a menu itself; capturing it as a companion freezes the
     * landmark, including paragraph-wrapped item labels, as escaped HTML.
     * Callers offer the returned landmark to {@see NavigationPattern::recognize()} instead.
     */
    public function hostedNavigationLandmark(DOMElement $element): ?DOMElement
    {
        if ( ! str_contains(strtolower($element->tagName), '-') ) {
            return null;
        }

        $landmark = null;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || null !== $landmark || 'nav' !== strtolower($child->tagName) ) {
                return null;
            }
            $landmark = $child;
        }

        // A hidden support hint is not a menu item. Recognition would drop it;
        // leave that host on the path that keeps the hint hidden but present.
        if ( $landmark instanceof DOMElement && $this->landmarkHasHiddenSupportText($landmark) ) {
            return null;
        }

        return $landmark;
    }

    private function landmarkHasHiddenSupportText(DOMElement $landmark): bool
    {
        foreach ( $landmark->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement || '' === trim($descendant->textContent ?? '') ) {
                continue;
            }
            $style = strtolower(preg_replace('/\s+/', '', SourceDom::attr($descendant, 'style')) ?? '');
            $hidden = $descendant->hasAttribute('hidden')
                || str_contains($style, 'display:none')
                || str_contains($style, 'visibility:hidden');
            if ( ! $hidden || $this->hasAnchorAncestor($descendant, $landmark)
                || $this->isNavigationChromeElement($descendant)
                || $this->isHiddenNavigationOverflowControl($descendant)
                || $this->isWithinOwnedSubmenu($descendant, $landmark) ) {
                continue;
            }

            return true;
        }

        return false;
    }

    /** A hidden, destinationless overflow opener is superseded by native navigation. */
    public function isHiddenNavigationOverflowControl(DOMElement $element): bool
    {
        if ( 'true' !== strtolower(SourceDom::attr($element, 'aria-hidden')) || $this->holdsLink($element) ) {
            return false;
        }
        foreach ( $element->getElementsByTagName('*') as $control ) {
            if ( $control instanceof DOMElement && 'button' === strtolower(SourceDom::attr($control, 'role'))
                && in_array(strtolower(SourceDom::attr($control, 'aria-haspopup')), array( 'true', 'menu' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /** A link that declares itself a menu control, with no destination of its own. */
    /** Collapsed menu content is handled by the ordinary submenu recognizer. */
    private function isWithinOwnedSubmenu(DOMElement $element, DOMElement $landmark): bool
    {
        for ( $item = $element->parentNode; $item instanceof DOMElement && ! $item->isSameNode($landmark); $item = $item->parentNode ) {
            $anchor = $this->primaryNavigationAnchor($item);
            if ( ! $anchor instanceof DOMElement ) {
                continue;
            }
            foreach ( $this->submenuContainers($item, $anchor) as $container ) {
                if ( $container->isSameNode($element) || $this->containsNode($container, $element) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasAnchorAncestor(DOMElement $element, DOMElement $boundary): bool
    {
        for ( $node = $element; $node instanceof DOMElement && ! $node->isSameNode($boundary); $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null ) {
            if ( 'a' === strtolower($node->tagName) ) {
                return true;
            }
        }

        return false;
    }

    public function isNavigationSectionHeading(DOMElement $element): bool
    {
        if ( preg_match('/^h[1-6]$/i', $element->tagName) ) {
            return true;
        }
        if ( ! in_array(strtolower($element->tagName), array('div', 'p', 'span'), true) || '' === trim($element->textContent ?? '') ) {
            return false;
        }

        $name = strtolower(trim(SourceDom::attr($element, 'class') . ' ' . SourceDom::attr($element, 'id') . ' ' . SourceDom::attr($element, 'role') . ' ' . SourceDom::attr($element, 'aria-label')));
        return (bool) preg_match('/(?:^|[\s_-])(?:heading|label|title)(?:$|[\s_-])/', $name);
    }

    /**
     * The landmark's sole layout box, when the brand row sits one level down.
     *
     * Only a `div` that is the landmark's one significant child and itself
     * holds at least two element children qualifies: that is a row container,
     * not a menu list, link or chrome control.
     */
    public function carrierLayoutWrapper(DOMElement $nav): ?DOMElement
    {
        // Whether the row box is kept as the carrier's group is WrapperDecision's (#7471).
        return WrapperDecision::navigationCarrierLayoutWrapper($nav, fn (DOMElement $wrapper): bool => $this->isNavigationChromeElement($wrapper))['wrapper'];
    }

    /** A landmark's link run may end in one native CTA, not arbitrary content. */
    public function hasTrailingNavigationControl(DOMElement $row, NavigationPatternContext $navigationContext): bool
    {
        if ( 'nav' !== strtolower($row->tagName) ) {
            return false;
        }
        $children = array();
        foreach ( $row->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return false;
            }
            $children[] = $child;
        }
        $control = array_pop($children);
        if ( ! $control instanceof DOMElement || 2 > count($children)
            || $this->isNavigationChromeElement($control)
            || ( 'button' !== strtolower($control->tagName)
                && ! ( 'a' === strtolower($control->tagName)
                    && (new ButtonSignalClassifier())->hasTransformSignal($control, $navigationContext->resolvedStyle($control)) ) ) ) {
            return false;
        }
        foreach ( $children as $child ) {
            if ( 'a' !== strtolower($child->tagName) || '' === trim($child->getAttribute('href'))
                || (new ButtonSignalClassifier())->hasTransformSignal($child, $navigationContext->resolvedStyle($child)) ) {
                return false;
            }
        }
        return true;
    }

    public function containsNode(DOMElement $ancestor, DOMElement $descendant): bool
    {
        for ( $node = $descendant->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->isSameNode($ancestor) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Core repeats a navigation block's class list on generated descendants.
     * Wrappers and lists with separate ids, distinct authored display boxes,
     * and out-of-flow landmarks need their own host; otherwise list identity is
     * lost or the list's inline formatting or rail placement also acts
     * on the landmark that contains it.
     */
    public function shouldSplitLandmarkOwnership(DOMElement $element, ?DOMElement $listSource, NavigationPatternContext $navigationContext): bool
    {
        if ( ! $listSource instanceof DOMElement
            || $listSource->isSameNode($element)
        ) {
            return false;
        }

        // Two authored ids cannot share a single native anchor. Keep the
        // wrapper as a carrier and let core/navigation own the source list,
        // including its editor-anchor identity and source correspondence.
        if ( '' !== trim(SourceDom::attr($element, 'id'))
            && '' !== trim(SourceDom::attr($listSource, 'id'))
        ) {
            return true;
        }

        return 'nav' === strtolower($element->tagName)
            && ( $navigationContext->hasDistinctDisplayBoxes($element, $listSource)
                || $navigationContext->isOutOfFlow($element) );
    }

    /** A list's direct items keep the authored anchor cascade in the stylesheet. */
    public function hasDirectListItemCorrespondence(?DOMElement $list): bool
    {
        if ( ! $list instanceof DOMElement ) {
            return false;
        }
        foreach ( $list->getElementsByTagName('a') as $anchor ) {
            $item = $anchor->parentNode;
            if ( ! $item instanceof DOMElement || 'li' !== strtolower($item->tagName) || ! $item->parentNode?->isSameNode($list) ) {
                return false;
            }
        }
        return $list->getElementsByTagName('a')->length > 0;
    }

    /**
     * Whether a direct-child anchor reads as branding rather than as a menu item
     * that happens to sit outside the list. A lockup — an anchor built from
     * element children such as a name plus a location, or a heading — is the
     * structural signal; an explicit brand/logo cue is accepted as well so a
     * single-line wordmark still qualifies. Bare anchor text does not.
     */
    public function readsAsBrandAnchor(DOMElement $anchor): bool
    {
        foreach ( $anchor->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                return true;
            }
        }

        return $this->hasBrandAnchorSignal($anchor);
    }

    public function hasIndependentHeadingBrand(DOMElement $element): bool
    {
        if ( ! in_array('header', SourceDom::ancestorTags($element), true) ) {
            return false;
        }
        $lists = array();
        foreach ( array('ul', 'ol') as $tag ) {
            foreach ( $element->getElementsByTagName($tag) as $list ) {
                if ( $list instanceof DOMElement && 2 <= $list->getElementsByTagName('a')->length ) {
                    $lists[] = $list;
                }
            }
        }
        if ( array() === $lists ) {
            return false;
        }
        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            if ( ! $anchor instanceof DOMElement || ! SourceDom::onlyChildHeading($anchor) instanceof DOMElement ) {
                continue;
            }
            $href = SourceDom::safeNavigationUrl($anchor->getAttribute('href'));
            $home = in_array($href, array('/', '/index.html', 'index.html', './index.html', './'), true)
                || in_array('home', preg_split('/\s+/', strtolower(trim($anchor->getAttribute('rel')))) ?: array(), true);
            if ( ! $home && ! $this->hasBrandAnchorSignal($anchor) ) {
                continue;
            }
            $independent = true;
            for ( $parent = $anchor->parentNode; $parent instanceof DOMElement && ! $parent->isSameNode($element); $parent = $parent->parentNode ) {
                if ( in_array(strtolower($parent->tagName), array('li', 'ul', 'ol'), true) ) {
                    $independent = false;
                    break;
                }
            }
            if ( $independent ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Recognize an explicitly named non-link brand beside one unambiguous menu.
     *
     * @return array{brand: DOMElement, cluster: DOMElement, brand_leads: bool}|null
     */
    public function nonAnchorBrandNavigationShape(DOMElement $element): ?array
    {
        $children = array_values(array_filter(
            iterator_to_array($element->childNodes),
            static fn ($child): bool => $child instanceof DOMElement
        ));
        $brands = array_values(array_filter(
            $children,
            function (DOMElement $child): bool {
                $tagName = strtolower($child->tagName);
                return 'a' !== $tagName
                    && ! in_array($tagName, array( 'ul', 'ol' ), true)
                    && 0 === $child->getElementsByTagName('a')->length
                    && '' !== trim($child->textContent ?? '')
                    && $this->hasBrandAnchorSignal($child);
            }
        ));
        if ( 1 !== count($brands) ) {
            return null;
        }

        $brand = $brands[0];
        $menuChildren = array_values(array_filter($children, static fn (DOMElement $child): bool => ! $child->isSameNode($brand)));
        $directAnchors = array_values(array_filter($menuChildren, static fn (DOMElement $child): bool => 'a' === strtolower($child->tagName)));
        if ( count($directAnchors) === count($menuChildren) && 2 <= count($directAnchors) ) {
            $firstMenu = $directAnchors[0];
            return array(
                'brand'       => $brand,
                'cluster'     => $element,
                'brand_leads' => array_search($brand, $children, true) < array_search($firstMenu, $children, true),
            );
        }

        if ( 1 !== count($menuChildren) || 2 > $menuChildren[0]->getElementsByTagName('a')->length ) {
            return null;
        }

        return array(
            'brand'       => $brand,
            'cluster'     => $menuChildren[0],
            'brand_leads' => array_search($brand, $children, true) < array_search($menuChildren[0], $children, true),
        );
    }

    public function directSectionLabel(DOMElement $element): ?DOMElement
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->isSectionLabelElement($child) ) {
                return $child;
            }
        }

        return null;
    }

    public function isDirectSectionedListNavigation(DOMElement $element): bool
    {
        if ( 'nav' !== strtolower($element->tagName) ) {
            return false;
        }

        $expectsLabel = true;
        $sectionCount = 0;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return false;
            }

            if ( $expectsLabel ) {
                if ( ! $this->isSectionLabelElement($child) ) {
                    return false;
                }
                $expectsLabel = false;
                continue;
            }

            if ( ! in_array(strtolower($child->tagName), array( 'ul', 'ol' ), true) ) {
                return false;
            }
            ++$sectionCount;
            $expectsLabel = true;
        }

        return $expectsLabel && 2 <= $sectionCount;
    }

    /**
     * A brand cue is a TOKEN an author chose to name the element with — a class,
     * an id, a link relation. It is deliberately not read from `aria-label` or
     * `title`, whose values are human prose written for a screen reader or a
     * tooltip: "Brand new products" and "Download our logo" are sentences that
     * happen to contain the vocabulary, not claims that the anchor is branding.
     * Substring-searching prose for `brand` and `logo` classified both as
     * branding and hoisted a real menu item out of its menu.
     *
     * `rel` is read as a token attribute for consistency, but note that no
     * standard link relation matches this vocabulary: `rel="home"` does NOT
     * qualify, because the vocabulary carries `home-link` and `home-logo` rather
     * than a bare `home`. Only an authored `rel` such as `logo` or `home-link`
     * reaches it, so today the `rel` read is very nearly inert.
     */
    public function hasBrandAnchorSignal(DOMElement $anchor): bool
    {
        $haystack = strtolower(trim(SourceDom::attr($anchor, 'class') . ' ' . SourceDom::attr($anchor, 'id') . ' ' . SourceDom::attr($anchor, 'rel')));
        return (bool) preg_match('/(?:^|[^a-z0-9])(?:brand|branding|logo|site-title|site-name|home-link|home-logo)(?:[^a-z0-9]|$)/', $haystack);
    }

    public function isInertNavigationSupportWrapper(DOMElement $element): bool
    {
        // Whether the support wrapper is dropped is WrapperDecision's (#7471).
        return WrapperDecision::inertNavigationSupportWrapper($element, fn (): bool => $this->inertNavigationSupportDescendants($element, false))->isDrop();
    }

    private function inertNavigationSupportDescendants(DOMElement $element, bool $hidden): bool
    {
        $hidden = $hidden || SourceDom::isAriaHidden($element);
        if ( $element->hasAttribute('href') || $element->hasAttribute('src')
            || ( ! $hidden && (
                '' !== trim(SourceDom::attr($element, 'aria-label') . SourceDom::attr($element, 'title'))
                || $element->hasAttribute('aria-controls') || $element->hasAttribute('aria-expanded')
            ) )
        ) {
            return false;
        }
        foreach ( $element->attributes as $attribute ) {
            if ( str_starts_with(strtolower($attribute->name), 'on') ) {
                return false;
            }
        }

        $tabindex = trim(SourceDom::attr($element, 'tabindex'));
        if ( '' !== $tabindex && ( ! $hidden || ! is_numeric($tabindex) || -1 < (int) $tabindex ) ) {
            return false;
        }

        $tagName = strtolower($element->tagName);
        if ( in_array($tagName, array( 'a', 'button', 'input', 'select', 'textarea' ), true)
            && ( ! $hidden || 'button' !== $tagName || '-1' !== $tabindex )
        ) {
            return false;
        }

        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') && ! $hidden ) {
                return false;
            }
            if ( $child instanceof DOMElement && ! $this->inertNavigationSupportDescendants($child, $hidden) ) {
                return false;
            }
        }

        return true;
    }

    /** Whether the label is a link to a destination rather than a button. */
    public function leadsToPage(DOMElement $anchor): bool
    {
        $href = trim($anchor->getAttribute('href'));
        return 'a' === strtolower($anchor->tagName) && 'button' !== SourceDom::role($anchor)
            && '' !== $href && ! str_starts_with($href, '#') && ! str_starts_with(strtolower($href), 'javascript:');
    }

    /**
     * The element's one meaningful child — a single element surrounded only
     * by whitespace text nodes — or null when the element has no children,
     * more than one, or any non-whitespace text of its own.
     */
    public function soleMeaningfulChild(DOMElement $element): ?DOMElement
    {
        $only = null;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return null;
                }
                continue;
            }
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || null !== $only ) {
                return null;
            }
            $only = $child;
        }

        return $only;
    }

    public function isListNavigationSource(DOMElement $element): bool
    {
        return $this->navigationListSource($element) instanceof DOMElement;
    }

    public function navigationListSource(DOMElement $element): ?DOMElement
    {
        if ( in_array(strtolower($element->tagName), array( 'ul', 'ol' ), true) ) {
            return $this->toggleWrappedMenuList($element);
        }

        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'ul', 'ol' ), true) ) {
                return $this->toggleWrappedMenuList($child);
            }

            if ( $child instanceof DOMElement && $this->isNavigationWrapperElement($child) ) {
                $list = $this->navigationListSource($child);
                if ( $list instanceof DOMElement ) {
                    return $list;
                }
            }
        }

        return null;
    }

    /**
     * The list that holds the menu items. A list whose only item wraps a
     * menu toggle and one nested list ({@see toggleWrappedList()}) is the
     * toggle's container: its items lower from the nested list, so that list's
     * classes and author rules are the ones core's item container carries.
     */
    private function toggleWrappedMenuList(DOMElement $list): DOMElement
    {
        $items = array();
        foreach ( $list->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $items[] = $child;
            } elseif ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return $list;
            }
        }
        if ( 1 !== count($items) || 'li' !== strtolower($items[0]->tagName) ) {
            return $list;
        }

        $wrapped = $this->toggleWrappedList($items[0]);

        return $wrapped instanceof DOMElement ? $this->toggleWrappedMenuList($wrapped) : $list;
    }

    public function hasNestedListLayout(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( in_array(strtolower($child->tagName), array('a', 'ul', 'ol'), true) ) {
                return false;
            }
        }
        if (0 === $element->getElementsByTagName('ul')->length && 0 === $element->getElementsByTagName('ol')->length) {
            return false;
        }
        foreach ($element->getElementsByTagName('a') as $anchor) {
            if ($anchor instanceof DOMElement && ! $this->hasListAncestor($anchor, $element)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Captured menu panels must be recognized whole. Deferring their wrappers
     * can make toggle projection choose a convertible descendant submenu while
     * suppressing the panel, losing the parent items and their hierarchy.
     */
    public function isInsideDialog(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'dialog' === strtolower($node->tagName) || 'dialog' === SourceDom::role($node) ) {
                return true;
            }
        }

        return false;
    }

    public function isInsideCapturedDialogPanel(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->hasAttribute(CaptureEvidence::DIALOG_PANEL) ) {
                return true;
            }
            if ( SourceDom::isDocumentVariantRoot($node) ) {
                break;
            }
        }

        return false;
    }

    public function hasOnlyNestedListDestinations(DOMElement $element): bool
    {
        $anchors = $element->getElementsByTagName('a');
        foreach ( $anchors as $anchor ) {
            if ( $anchor instanceof DOMElement && ! $this->hasListAncestor($anchor, $element) ) {
                return false;
            }
        }
        return 0 < $anchors->length;
    }

    public function primaryNavigationAnchor(DOMElement $element): ?DOMElement
    {
        $anchors = array();
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }

            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }

            if ( ! $child instanceof DOMElement ) {
                return null;
            }

            if ( 'a' === strtolower($child->tagName) ) {
                $anchors[] = $child;
                continue;
            }

            // A destination link may have a separate submenu disclosure button.
            // The linked submenu path owns the control; it is not a second label.
            if ( 'button' === strtolower($child->tagName) && 1 === count($anchors)
                && in_array(strtolower(SourceDom::attr($anchors[0], 'aria-haspopup')), array( 'true', 'menu' ), true)
                && ! $this->holdsLink($child) && array() !== $this->submenuContainers($element, $anchors[0]) ) {
                continue;
            }

            // A cluster of child links that follows the item's own anchor is its
            // submenu, not a second anchor carrier. An anchor found inside a
            // sibling wrapper is a peer item's, so the next wrapper is a peer too.
            if ( array() !== $anchors && $this->ownsSubmenuCluster($element, $anchors[0], $child) ) {
                continue;
            }

            if ( in_array(strtolower($child->tagName), self::ANCHOR_CARRIER_TAGS, true) ) {
                $anchor = $this->primaryNavigationAnchor($child);
                if ( $anchor instanceof DOMElement ) {
                    $anchors[] = $anchor;
                    continue;
                }
                if ( 0 === $child->getElementsByTagName('a')->length ) {
                    continue;
                }
            }

            if ( $this->isInertNavigationSupportWrapper($child) ) {
                continue;
            }

            // A nested authored item may retain its menu toggle or submenu beside
            // the anchor carrier. Neither changes the item's destination.
            if ( $this->isNavigationChromeElement($child)
                || in_array(strtolower($child->tagName), array( 'nav', 'ul', 'ol' ), true)
                || $this->hasSubmenuSignal($child)
                || $this->isAnchorOnlyCluster($child)
                || ( $this->isNavigationWrapperElement($child)
                    && ( 0 < $child->getElementsByTagName('ul')->length || 0 < $child->getElementsByTagName('ol')->length ) ) ) {
                continue;
            }

            return null;
        }

        $anchors = $this->withoutSubmenuToggles($element, $anchors);

        return 1 === count($anchors) ? $anchors[0] : null;
    }

    /**
     * A menu item's links without the wordless one that opens its submenu
     * beside the page link (`<a href="/a/">A</a><a href="#"><i></i></a><ul>…`).
     * Like a disclosure button, that link is the submenu's arrow, not a second
     * destination.
     *
     * @param array<int, DOMElement> $anchors
     * @return array<int, DOMElement>
     */
    public function withoutSubmenuToggles(DOMElement $item, array $anchors): array
    {
        $links = array_values(array_filter($anchors, fn (DOMElement $anchor): bool => ! $this->isWordlessPlaceholderLink($anchor)));

        return 1 === count($links) && $this->leadsToPage($links[0]) && array() !== $this->submenuContainers($item, $links[0]) ? $links : $anchors;
    }

    /** Whether a link shows no words and leads to no page. */
    public function isWordlessPlaceholderLink(DOMElement $anchor): bool
    {
        return 'a' === strtolower($anchor->tagName) && ! $this->leadsToPage($anchor) && '' === trim($this->visibleText($anchor));
    }

    /**
     * A submenu panel opened by an href-less toggle and made of exactly two
     * lists: a title list whose single link names the section with the
     * toggle's own label, then the section's child links. Recognized by
     * structure alone, never by class names.
     *
     * @return array{title: DOMElement, list: DOMElement}|null
     */
    public function titledSubmenuPanel(DOMElement $panel, DOMElement $toggle): ?array
    {
        if ( 'a' !== strtolower($toggle->tagName) || '' !== trim($toggle->getAttribute('href')) ) {
            return null;
        }
        $lists = array();
        foreach ( $panel->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || ! in_array(strtolower($child->tagName), array( 'ul', 'ol' ), true) ) {
                return null;
            }
            $lists[] = $child;
        }
        if ( 2 !== count($lists) ) {
            return null;
        }

        $items = array();
        foreach ( $lists[0]->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || 'li' !== strtolower($child->tagName) ) {
                return null;
            }
            $items[] = $child;
        }
        // Panel chrome (back and close controls: no destination, no text)
        // travels with the source script; core's submenu supersedes it.
        $items = array_values(array_filter($items, fn (DOMElement $item): bool => ! $this->isControlOnlyItem($item)));
        if ( 1 !== count($items) || 1 !== $items[0]->getElementsByTagName('a')->length
            || 0 < $items[0]->getElementsByTagName('ul')->length || 0 < $items[0]->getElementsByTagName('ol')->length
        ) {
            return null;
        }
        $title = $items[0]->getElementsByTagName('a')->item(0);
        if ( ! $title instanceof DOMElement || ! $this->leadsToPage($title) ) {
            return null;
        }

        $normalize = fn (DOMElement $node): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $this->visibleText($node)) ?? ''));
        $label = $normalize($toggle);
        if ( '' === $label || $label !== $normalize($title) || $label !== $normalize($items[0]) ) {
            return null;
        }

        return array( 'title' => $title, 'list' => $lists[1] );
    }

    /** A list item holding only href-less controls and no visible text. */
    private function isControlOnlyItem(DOMElement $item): bool
    {
        if ( '' !== trim(preg_replace('/\s+/u', ' ', $this->visibleText($item)) ?? '')
            || 0 < $item->getElementsByTagName('ul')->length || 0 < $item->getElementsByTagName('ol')->length ) {
            return false;
        }
        foreach ( $item->getElementsByTagName('a') as $anchor ) {
            if ( $anchor instanceof DOMElement && '' !== trim($anchor->getAttribute('href')) ) {
                return false;
            }
        }

        return 0 < $item->getElementsByTagName('a')->length + $item->getElementsByTagName('button')->length;
    }

    /**
     * @return array<int, DOMElement>
     */
    public function submenuContainers(DOMElement $element, DOMElement $primaryAnchor): array
    {
        $containers = array();
        $this->collectSubmenuContainers($element, $primaryAnchor, $containers);

        return $containers;
    }

    /**
     * @param list<DOMElement> $containers
     */
    private function collectSubmenuContainers(DOMElement $element, DOMElement $primaryAnchor, array &$containers): void
    {
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || $child->isSameNode($primaryAnchor) ) {
                continue;
            }

            if ( $this->isNavigationChromeElement($child) ) {
                continue;
            }

            if ( $this->containsNode($child, $primaryAnchor) ) {
                $this->collectSubmenuContainers($child, $primaryAnchor, $containers);
                continue;
            }

            $tagName = strtolower($child->tagName);
            if ( in_array($tagName, array( 'nav', 'ul', 'ol' ), true)
                || $this->hasSubmenuSignal($child)
                || $this->ownsSubmenuCluster($element, $primaryAnchor, $child)
                || ( $this->isNavigationWrapperElement($child)
                    && ( 0 < $child->getElementsByTagName('ul')->length || 0 < $child->getElementsByTagName('ol')->length ) )
            ) {
                $containers[] = $child;
            }
        }
    }

    /**
     * An item made of a labelled button and the hidden dropdown panel that
     * button opens (`aria-haspopup="menu"`, bound by `data-blocks-engine-capture-dialog-trigger`
     * and `data-blocks-engine-capture-dialog-panel`). The panel may wrap its links in single
     * plain wrappers; the links themselves must be the whole content.
     *
     * @return array{label:string, cluster:DOMElement, button:DOMElement}|null
     */
    public static function buttonDropdownItemParts(DOMElement $element): ?array
    {
        $button = null;
        $panel = null;
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return null;
            }
            if ( 'button' === strtolower($child->tagName) && null === $button ) {
                $button = $child;
            } elseif ( null !== $button && null === $panel && $child->hasAttribute(CaptureEvidence::DIALOG_PANEL) ) {
                $panel = $child;
            } else {
                return null;
            }
        }
        if ( null === $button || null === $panel
            || 'menu' !== strtolower(trim($button->getAttribute('aria-haspopup')))
            || '' === $panel->getAttribute(CaptureEvidence::DIALOG_PANEL)
            || $button->getAttribute(CaptureEvidence::DIALOG_TRIGGER) !== $panel->getAttribute(CaptureEvidence::DIALOG_PANEL)
        ) {
            return null;
        }
        $label = trim(preg_replace('/\s+/', ' ', $button->textContent ?? '') ?? '');
        if ( '' === $label ) {
            return null;
        }

        $cluster = $panel;
        for ( $depth = 0; $depth < 4; ++$depth ) {
            $elements = array();
            foreach ( $cluster->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    $elements[] = $child;
                } elseif ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                    return null;
                }
            }
            if ( array() === $elements ) {
                return null;
            }
            if ( 'a' === strtolower($elements[0]->tagName) ) {
                foreach ( $elements as $link ) {
                    if ( 'a' !== strtolower($link->tagName) || '' === trim($link->textContent ?? '') || '' === trim($link->getAttribute('href')) ) {
                        return null;
                    }
                }
                return array( 'label' => $label, 'cluster' => $cluster, 'button' => $button );
            }
            if ( 1 !== count($elements) || ! in_array(strtolower($elements[0]->tagName), array( 'div', 'span' ), true) ) {
                return null;
            }
            $cluster = $elements[0];
        }

        return null;
    }

    /** Whether native submenu lowering owns this captured dialog trigger. */
    public static function ownsCapturedSubmenuTrigger(DOMElement $trigger): bool
    {
        return self::withToggleRecognizer(new NavigationToggleRecognizer())->capturedSubmenuTrigger($trigger);
    }

    private function capturedSubmenuTrigger(DOMElement $trigger): bool
    {
        // Lowering recognizes a label control inside the item, not a capture
        // binding on the item itself (such as an overflow li).
        if ('' === trim($trigger->getAttribute(CaptureEvidence::DIALOG_TRIGGER))
            || !in_array(strtolower($trigger->tagName), array('a', 'button'), true)) return false;
        for ($node = $trigger->parentNode, $depth = 0; $depth < 6 && $node instanceof DOMElement; $node = $node->parentNode, ++$depth) {
            // The list and its landmark are not items. In particular, an
            // overflow panel beside the list does not belong to its last item.
            if (in_array(strtolower($node->tagName), array('ul', 'ol', 'nav'), true)) break;
            $button = $this->buttonDropdownItem($node);
            if (null !== $button && $button['button']->isSameNode($trigger)) return true;
            $anchor = $this->primaryNavigationAnchor($node);
            if (!$anchor instanceof DOMElement || !$anchor->isSameNode($trigger)) continue;
            $key = trim($trigger->getAttribute(CaptureEvidence::DIALOG_TRIGGER));
            if ($key !== trim($trigger->getAttribute('aria-controls')) || !$this->navigationWillClaimItem($node)) continue;
            foreach ($this->submenuContainers($node, $anchor) as $container) {
                $panel = $this->dialogPanelIn($container, $key);
                // A panel declared as a modal dialog is an overlay the trigger
                // opens, not a submenu of the trigger's item: the dialog
                // projection keeps it working instead of a submenu that the
                // navigation recognizer never emits.
                if ($panel instanceof DOMElement && !$this->isModalDialogPanel($panel)) return true;
            }
        }
        return false;
    }

    private function dialogPanelIn(DOMElement $element, string $key): ?DOMElement
    {
        if ($element->getAttribute(CaptureEvidence::DIALOG_PANEL) === $key || $element->getAttribute('id') === $key) return $element;
        foreach ($element->getElementsByTagName('*') as $descendant) {
            if ($descendant instanceof DOMElement && ($descendant->getAttribute(CaptureEvidence::DIALOG_PANEL) === $key || $descendant->getAttribute('id') === $key)) return $descendant;
        }
        return null;
    }

    private function isModalDialogPanel(DOMElement $panel): bool
    {
        return 'true' === strtolower(trim($panel->getAttribute('aria-modal')))
            || in_array(SourceDom::role($panel), array('dialog', 'alertdialog'), true)
            || 'dialog' === strtolower($panel->tagName);
    }

    private function navigationWillClaimItem(DOMElement $item): bool
    {
        for ($node = $item; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null) {
            if ($this->claimsBeforeAuthorOwnedLayout($node) || $this->hasNavigationSignal($node)) return true;
        }
        return false;
    }

    /**
     * A jump menu: a `<select>` outside any form whose options, apart from a
     * placeholder that names it, are all same-site destinations. It is another
     * presentation of a submenu — its placeholder is the parent label and
     * each destination option a child link — so it belongs in the native
     * menu rather than holding the whole landmark out of it. The select may
     * sit alone in a wrapper beside a glyph-only indicator (`▼`), which then
     * replaces core's own submenu icon.
     *
     * @return array{select:DOMElement, label:string, options:list<array{label:string, url:string, element:DOMElement}>, indicator:?DOMElement}|null
     */
    public function jumpSelectItem(DOMElement $element): ?array
    {
        $select = 'select' === strtolower($element->tagName) ? $element : null;
        $indicator = null;
        if ( null === $select ) {
            foreach ( $element->childNodes as $child ) {
                if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                    continue;
                }
                if ( $child instanceof DOMElement && 'select' === strtolower($child->tagName) && null === $select ) {
                    $select = $child;
                    continue;
                }
                if ( ! $child instanceof DOMElement || null !== $indicator || 0 !== $child->childElementCount || 1 !== preg_match('/^[^\p{L}\p{N}\s]{1,2}$/u', trim($child->textContent ?? '')) ) {
                    return null;
                }
                $indicator = $child;
            }
        }
        if ( null === $select || $select->hasAttribute('multiple') || $select->hasAttribute('form') ) {
            return null;
        }
        for ( $parent = $select->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( 'form' === strtolower($parent->tagName) ) {
                return null;
            }
        }
        $label = trim(SourceDom::attr($select, 'aria-label'));
        $options = array();
        foreach ( $select->getElementsByTagName('option') as $option ) {
            $text = trim(preg_replace('/\s+/', ' ', $option->textContent ?? '') ?? '');
            $value = trim(SourceDom::attr($option, 'value'));
            if ( '' === $value ) {
                if ( array() !== $options || '' === $text ) {
                    return null;
                }
                $label = $text;
                continue;
            }
            $url = SourceDom::safeNavigationUrl($value);
            if ( '' === $text || '' === $url || ! ( str_starts_with($url, '/') && ! str_starts_with($url, '//') ) ) {
                return null;
            }
            $options[] = array( 'label' => $text, 'url' => $url, 'element' => $option );
        }

        return '' !== $label && count($options) >= 2 ? array( 'select' => $select, 'label' => $label, 'options' => $options, 'indicator' => $indicator ) : null;
    }

    public function hasButtonDropdownChild(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && null !== self::buttonDropdownItemParts($child) ) {
                return true;
            }
        }

        return false;
    }

    /** @return array{label:string, cluster:DOMElement, button:DOMElement}|null */
    public function buttonDropdownItem(DOMElement $element): ?array
    {
        return self::buttonDropdownItemParts($element) ?? $this->controlledDropdownItemParts($element);
    }

    /**
     * An item made of a labelled button and the sibling panel it names with
     * `aria-controls`, the panel holding nothing but links, each bare or in its
     * own wrapper: `<div><button aria-controls="p">About</button><div id="p">
     * <div><a>Mission</a></div><div><a>Team</a></div></div></div>`. The
     * button's own declaration ties the panel to it, so no class vocabulary is
     * needed to read the panel as the button's submenu. A panel may also wrap
     * one link list (`<div id="p" hidden><ul><li><a>Mission</a></li></ul></div>`);
     * the list is then the submenu, so the panel closed on load stays closed
     * behind its trigger instead of becoming a visible standalone menu.
     *
     * @return array{label:string, cluster:DOMElement, button:DOMElement}|null
     */
    private function controlledDropdownItemParts(DOMElement $element): ?array
    {
        $children = array();
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return null;
            }
            $children[] = $child;
        }
        if ( 2 !== count($children) || 'button' !== strtolower($children[0]->tagName) ) {
            return null;
        }
        [ $button, $panel ] = $children;
        $controls = trim($button->getAttribute('aria-controls'));
        $label = trim(preg_replace('/\s+/', ' ', $this->visibleText($button)) ?? '');
        if ( '' === $controls || $controls !== trim($panel->getAttribute('id')) || '' === $label ) {
            return null;
        }
        if ( $this->isWrappedLinkPanel($panel) ) {
            return array( 'label' => $label, 'cluster' => $panel, 'button' => $button );
        }
        $list = 'div' === strtolower($panel->tagName) ? $this->soleMeaningfulChild($panel) : null;
        if ( $list instanceof DOMElement && in_array(strtolower($list->tagName), array( 'ul', 'ol' ), true) && $this->isWrappedLinkPanel($list) ) {
            return array( 'label' => $label, 'cluster' => $list, 'button' => $button );
        }

        return null;
    }

    /**
     * Whether `$cluster` is the submenu of the item whose own link is
     * `$anchor`. The item must own that link: as its direct child, or as the
     * only content of a label wrapper
     * (`<div><span><a>Parent</a></span><div><a>Child</a></div></div>`). A
     * wrapped label only owns the cluster when the item holds nothing else,
     * the label is not a heading (a footer column's linked heading titles
     * its links, it does not open them), and the two do not share a tag or a
     * class: wrappers alike in either way are peer items of one list. The
     * cluster holds only links, bare or one per wrapper.
     */
    private function ownsSubmenuCluster(DOMElement $element, DOMElement $anchor, DOMElement $cluster): bool
    {
        $carrier = $anchor->parentNode;
        if ( ! $carrier instanceof DOMElement ) {
            return false;
        }
        if ( ! $element->isSameNode($carrier) ) {
            $parent = $carrier->parentNode;
            $sole = $this->soleMeaningfulChild($carrier);
            if ( ! $parent instanceof DOMElement || ! $element->isSameNode($parent)
                || ! $sole instanceof DOMElement || ! $anchor->isSameNode($sole)
                || 2 !== $element->childElementCount
                || 1 === preg_match('/^h[1-6]$/i', $carrier->tagName)
                || strtolower($carrier->tagName) === strtolower($cluster->tagName)
                || array() !== array_intersect(
                    SourceDom::boundedClassTokens($carrier->getAttribute('class')),
                    SourceDom::boundedClassTokens($cluster->getAttribute('class'))
                )
            ) {
                return false;
            }
        }

        // Links that all repeat the item's own destination are the rest of one
        // card (its title, its "Read more"), not a submenu the link opens.
        return ! $this->repeatsDestination($cluster, $anchor)
            && ( $this->isAnchorOnlyCluster($cluster) || $this->isWrappedLinkPanel($cluster) );
    }

    /** Whether the element holds links and every one leads where the anchor leads. */
    private function repeatsDestination(DOMElement $element, DOMElement $anchor): bool
    {
        $destination = trim(SourceDom::attr($anchor, 'href'));
        $links = SourceDom::navigatesToDestination($anchor) ? $element->getElementsByTagName('a') : array();
        $repeats = 0;
        foreach ( $links as $link ) {
            if ( $destination !== trim(SourceDom::attr($link, 'href')) ) {
                return false;
            }
            ++$repeats;
        }

        return 0 < $repeats;
    }

    /** Whether the content beside a link only links to that same destination, as in a card. */
    public function hasSiblingToSameDestination(DOMElement $anchor): bool
    {
        $repeats = false;
        foreach ( $anchor->parentNode?->childNodes ?? array() as $sibling ) {
            if ( ! $sibling instanceof DOMElement || $sibling->isSameNode($anchor) ) {
                continue;
            }
            if ( 'a' === strtolower($sibling->tagName)
                ? trim(SourceDom::attr($sibling, 'href')) !== trim(SourceDom::attr($anchor, 'href'))
                : ! $this->repeatsDestination($sibling, $anchor) ) {
                return false;
            }
            $repeats = true;
        }

        return $repeats;
    }

    /**
     * The text a control paints: screen-reader-only (`sr-only`,
     * `visually-hidden`, `screen-reader-text`) and `hidden` descendants are
     * left out, so a visible label does not repeat assistive text.
     */
    public function visibleText(DOMElement $element): string
    {
        $text = '';
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                $text .= $child->textContent;
            } elseif ( $child instanceof DOMElement && ! $child->hasAttribute('hidden')
                && 1 !== preg_match('/(?:^|[\s_-])(?:visually-hidden|sr-only|screen-reader-only|screen-reader-text)(?:$|[\s_-])/', strtolower($child->getAttribute('class')))
            ) {
                $text .= ' ' . $this->visibleText($child) . ' ';
            }
        }

        return $text;
    }

    /**
     * A panel whose entries are all destination links, each bare or the only
     * child of its own wrapper (`<div><div><a>One</a></div><div><a>Two</a></div></div>`).
     */
    private function isWrappedLinkPanel(DOMElement $panel): bool
    {
        if ( ! in_array(strtolower($panel->tagName), array( 'div', 'span', 'ul', 'ol' ), true) ) {
            return false;
        }
        $links = 0;
        foreach ( $panel->childNodes as $item ) {
            if ( XML_COMMENT_NODE === $item->nodeType || ( XML_TEXT_NODE === $item->nodeType && '' === trim($item->textContent ?? '') ) ) {
                continue;
            }
            $link = $item instanceof DOMElement && in_array(strtolower($item->tagName), array( 'div', 'span', 'li' ), true)
                ? $this->soleMeaningfulChild($item)
                : $item;
            if ( ! $link instanceof DOMElement || 'a' !== strtolower($link->tagName)
                || '' === trim($link->textContent ?? '') || '' === trim($link->getAttribute('href'))
                || $link->hasAttribute('aria-controls') || $link->hasAttribute('aria-expanded')
            ) {
                return false;
            }
            ++$links;
        }

        return 0 < $links;
    }

    /**
     * A plain wrapper that holds nothing but labelled destination anchors, set
     * beside an item's own anchor. Builders that render a nested menu without
     * list semantics or a `dropdown`-style name still express it this way:
     * `<div><a>Parent</a><div><a>Child</a><a>Child</a></div></div>`. Structure
     * alone carries the parent/child relationship, so no class vocabulary is
     * needed to read the wrapper as the item's submenu. Only an anchor that is
     * the wrapper's own direct child owns it: in `<div><div><a>One</a></div>
     * <div><a>Two</a></div></div>` the wrappers are peer items of one list.
     */
    private function isAnchorOnlyCluster(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'div', 'span' ), true) ) {
            return false;
        }

        $anchors = 0;
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement
                || 'a' !== strtolower($child->tagName)
                || '' === trim($child->textContent ?? '')
                || '' === trim(SourceDom::attr($child, 'href'))
                || $child->hasAttribute('aria-controls')
                || $child->hasAttribute('aria-expanded')
            ) {
                return false;
            }
            ++$anchors;
        }

        return 0 < $anchors;
    }

    public function hasSubmenuSignal(DOMElement $element): bool
    {
        if ( 'menu' === strtolower(SourceDom::attr($element, 'role')) ) {
            return true;
        }

        foreach ( array( 'class', 'id', 'role' ) as $attribute ) {
            $value = $element->hasAttribute($attribute) ? $element->getAttribute($attribute) : '';
            foreach ( preg_split('/[^a-z0-9]+/', strtolower($value)) ?: array() as $token ) {
                if ( in_array($token, array( 'dropdown', 'mega', 'megamenu', 'submenu', 'subnav', 'flyout' ), true) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A list item with no link of its own that only wraps menu-toggle chrome
     * and one nested list is the toggle's container, not a menu item: the
     * nested list is the menu.
     */
    public function toggleWrappedList(DOMElement $item): ?DOMElement
    {
        $list = null;
        $hasToggle = false;
        foreach ( $item->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return null;
            }
            if ( ($this->toggleRecognizer->recognize($child)?->localChrome ?? false) ) {
                $hasToggle = true;
                continue;
            }
            if ( null !== $list || ! in_array(strtolower($child->tagName), array( 'ul', 'ol' ), true) ) {
                return null;
            }
            $list = $child;
        }

        return $hasToggle ? $list : null;
    }

    /**
     * The nested lists an `li` holds as an unlabelled group: the item carries
     * no anchor, no toggle and no other content of its own, so the group has
     * no name a submenu could show. Site builders emit this shape for a menu
     * group without a parent link (`<li><ul><li><a href="/b">B</a></li></ul></li>`),
     * and the item lowering used to read it as an anchor-less item and reject
     * the whole menu, which stopped toggle navigation recognition for the
     * landmark.
     *
     * The group is flattened rather than lowered to a core/navigation-submenu:
     * a submenu needs an accessible label for its disclosure toggle and this
     * group has none, so its items join the parent level in source order with
     * their destinations kept — the same menu a flat list of them would make.
     * A group that also holds non-navigation content (a paragraph, a form) is
     * not matched here; the item then declines and the landmark stays on the
     * native list path that renders that content.
     *
     * @return list<DOMElement>|null The nested lists, or null when the item is
     *                               not an unlabelled group.
     */
    public function unlabelledGroupLists(DOMElement $item): ?array
    {
        $lists = array();
        foreach ( $item->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || ! in_array(strtolower($child->tagName), array( 'ul', 'ol' ), true) ) {
                return null;
            }
            $lists[] = $child;
        }

        return array() === $lists ? null : $lists;
    }

    public function containsDialogCloseTarget(DOMElement $element): bool
    {
        if ($element->hasAttribute(CaptureEvidence::DIALOG_CLOSE)) return true;
        foreach ($element->getElementsByTagName('*') as $node) {
            if ($node instanceof DOMElement && $node->hasAttribute(CaptureEvidence::DIALOG_CLOSE)) return true;
        }
        return false;
    }

    private function holdsLink(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('a') as $link ) {
            if ( '' !== trim(SourceDom::attr($link, 'href')) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A folder-history control: the "back" link a drill-down menu shows inside
     * each folder. It declares the action explicitly and is removed from the
     * tab order; a builder class or the link's text never qualifies it.
     */
    public static function isFolderHistoryControl(DOMElement $control): bool
    {
        return in_array(strtolower($control->tagName), array( 'a', 'button' ), true)
            && 'back' === strtolower(SourceDom::attr($control, 'data-action'))
            && '-1' === SourceDom::attr($control, 'tabindex');
    }

    public function isNavigationChromeElement(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        // Folder-history controls are replaced by native submenu close/back.
        // Require an explicit action and removal from the tab order, not a
        // builder class or the link's text/destination. A wrapper containing
        // only that control is chrome too, but never swallow its child links.
        $control = $element;
        if ( ! in_array($tagName, array( 'a', 'button' ), true) ) {
            $children = array();
            foreach ( $element->childNodes as $child ) {
                if ( XML_COMMENT_NODE === $child->nodeType
                    || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                    continue;
                }
                $children[] = $child;
            }
            if ( 1 === count($children) && $children[0] instanceof DOMElement ) {
                $control = $children[0];
            }
        }
        if ( self::isFolderHistoryControl($control) && SourceDom::hasAncestorTag($element, array( 'nav' )) ) {
            return true;
        }
        if ( ($this->toggleRecognizer->recognize($element)?->localChrome ?? false) ) {
            return true;
        }

        // `presentation` and `none` remove only the element's own semantics.
        // The WAI-ARIA menu pattern puts them on each menu item's `li`, which
        // still holds the item's link.
        $role = strtolower(SourceDom::attr($element, 'role'));
        if ( 'separator' === $role || ( in_array($role, array( 'presentation', 'none' ), true) && ! $this->holdsLink($element) ) ) {
            return true;
        }

        if ( in_array($tagName, array( 'hr', 'svg' ), true) ) {
            return true;
        }

        if ( 'a' === $tagName && ! $this->anchorCarriesAccessibleName($element) ) {
            return true;
        }

        $tokens = strtolower(SourceDom::attr($element, 'class') . ' ' . SourceDom::attr($element, 'id'));

        if ( $this->isInertOverlayNavigationChrome($element) ) {
            return true;
        }

        // A separator or a divider is decoration by authored intent, whatever it
        // happens to link to, so the destination escape below must not rescue
        // it. `isSourceNavigationChromeAnchor()` in the parity reporter reads
        // exactly these two tokens as chrome on the source side; rescuing them
        // here would leave the two sides counting different menus.
        if ( preg_match('/(?:^|[^a-z0-9])(?:separator|divider)(?:[^a-z0-9]|$)/', $tokens)
            && ! preg_match('/[\p{L}\p{N}]/u', (string) $element->textContent) ) {
            return true;
        }

        // An anchor that names itself AND points somewhere is content, whatever
        // its class happens to be called. The vocabulary below matches on the
        // bare word `toggle`, which an authored `lang-toggle` or `theme-toggle`
        // satisfies while being an ordinary link.
        if ( 'a' === $tagName && SourceDom::navigatesToDestination($element) ) {
            return false;
        }

        // A list item is a menu entry. A `mega-menu-toggle` class on an item
        // that holds its own link describes how its submenu opens; it does not
        // make the whole item, its link and its submenu, a control to drop.
        if ( 'li' === $tagName && $this->holdsLink($element) ) {
            return false;
        }

        // A toggle-like identity alone does not make an empty capture a
        // source-owned control. Do not let inert siblings claim the menu's
        // wrapper and prevent its desktop/mobile copies from being recognized.
        // A CSS-drawn hamburger keeps child bars (<span>s); only a fully
        // empty element (no text, no child elements) is inert.
        if ( '' === trim($element->textContent ?? '')
            && null === $element->firstElementChild
            && ! in_array($tagName, array( 'a', 'button' ), true)
            && ! AuthoredButtonBlockGenerator::isRoleButton($element) ) {
            return false;
        }

        return (bool) preg_match('/(?:^|[^a-z0-9])(?:toggle|hamburger|menu-button|menu-toggle)(?:[^a-z0-9]|$)/', $tokens);
    }

    public function isInertOverlayNavigationChrome(DOMElement $element): bool
    {
        $tokens = strtolower(SourceDom::attr($element, 'class') . ' ' . SourceDom::attr($element, 'id'));

        return (bool) preg_match('/overlay|fullscreen|drawer|offcanvas/', $tokens)
            && 0 === $element->getElementsByTagName('a')->length;
    }

    /**
     * Skip proven hidden scaffolding before flattening a navigation wrapper.
     * Other link clusters collapsed at the reference viewport are only skipped
     * if a visible sibling has the same destination-link signature.
     */
    public function shouldSkipNavigationChild(DOMElement $element, DOMElement $scope, ?NavigationPatternContext $navigationContext): bool
    {
        if ( $navigationContext?->isHiddenPresentationScaffolding($element) ?? false ) {
            return true;
        }
        if ( null === $navigationContext || ! $navigationContext->isHiddenAtReferenceViewport($element) ) {
            return false;
        }

        $signature = $this->destinationLinkSignature($element);
        if ( '' === $signature ) {
            return false;
        }

        foreach ( $scope->childNodes as $sibling ) {
            if ( ! $sibling instanceof DOMElement
                || $sibling->isSameNode($element)
                || $navigationContext->isHiddenAtReferenceViewport($sibling)
            ) {
                continue;
            }
            if ( $signature === $this->destinationLinkSignature($sibling) ) {
                return true;
            }
        }

        return false;
    }

    private function destinationLinkSignature(DOMElement $element): string
    {
        $links = array();
        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            if ( ! $anchor instanceof DOMElement || ! SourceDom::navigatesToDestination($anchor) ) {
                continue;
            }
            $label = strtolower(trim($anchor->textContent ?? ''));
            if ( '' === $label ) {
                continue;
            }
            // Measuring copies nested in a menu repeat its destinations but
            // do not make a hidden sibling popup a different menu. Keep the
            // first occurrence order and still require the same link labels.
            $links[$label . '|' . trim(SourceDom::attr($anchor, 'href'))] = true;
        }

        return 2 > count($links) ? '' : implode("\n", array_keys($links));
    }

    /**
     * Whether an anchor carries an accessible name: visible text, an explicit
     * `aria-label`/`title`, or an image whose `alt` names it.
     *
     * `anchorLabel()` already falls back to a descendant image's `alt`, so the
     * chrome test has to agree with it. While it did not, an image brand the
     * author had named — `<a class="mark"><img alt="Harbor"></a>` — was read as
     * decoration and dropped from the output entirely, and because such an
     * anchor contributes no text the source menu never counted it as an item,
     * so semantic parity reported `pass` with no findings while the brand
     * disappeared.
     */
    private function anchorCarriesAccessibleName(DOMElement $anchor): bool
    {
        if ( '' !== trim($anchor->textContent ?? '') ) {
            return true;
        }

        if ( '' !== trim(SourceDom::attr($anchor, 'aria-label') . SourceDom::attr($anchor, 'title')) ) {
            return true;
        }

        if ( 0 < $anchor->getElementsByTagName('svg')->length
            && null !== SocialLinksPattern::serviceForUrl(SourceDom::attr($anchor, 'href')) ) {
            return true;
        }

        foreach ( $anchor->getElementsByTagName('img') as $image ) {
            if ( '' !== trim(SourceDom::attr($image, 'alt')) ) {
                return true;
            }
        }

        return false;
    }

    public function isNavigationWrapperElement(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'div', 'span', 'section' ), true) ) {
            return false;
        }

        $hasNavigationChild = false;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($child->tagName);
            if ( $this->isSectionLabelElement($child) || $this->isDescriptiveNavigationChromeElement($child) ) {
                continue;
            }

            if ( 'a' !== $tagName && 0 === $child->getElementsByTagName('a')->length ) {
                continue;
            }

            if ( null !== $this->buttonDropdownItem($child) ) {
                $hasNavigationChild = true;
                continue;
            }

            // Loose list items make a wrapper a submenu column only inside a
            // menu item; elsewhere the wrapper owns its own panel layout.
            if ( in_array($tagName, array( 'a', 'ul', 'ol' ), true) || $this->hasNavigationSignal($child) || $this->isNavigationChromeElement($child)
                || ( 'li' === $tagName && SourceDom::hasAncestorTag($element, array( 'li' )) ) ) {
                $hasNavigationChild = true;
                continue;
            }

            if ( ! $this->isNavigationWrapperElement($child) ) {
                return false;
            }

            $hasNavigationChild = true;
        }

        return $hasNavigationChild;
    }

    private function isDescriptiveNavigationChromeElement(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array( 'p', 'small' ), true);
    }

    public function isSectionLabelElement(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( preg_match('/^h[1-6]$/', $tagName) ) {
            return true;
        }

        if ( ! in_array($tagName, array( 'span', 'p', 'strong', 'b' ), true) ) {
            return false;
        }

        $tokens = strtolower(SourceDom::attr($element, 'class') . ' ' . SourceDom::attr($element, 'id'));
        return (bool) preg_match('/(?:^|[^a-z0-9])(?:label|heading|title)(?:[^a-z0-9]|$)/', $tokens);
    }

    public function hasNavigationChrome(DOMElement $element): bool
    {
        $hasToggle = false;
        foreach ( $element->getElementsByTagName('button') as $button ) {
            if ( $button instanceof DOMElement && ($this->toggleRecognizer->recognize($button)?->localChrome ?? false) ) {
                $hasToggle = true;
                break;
            }
        }

        if ( ! $hasToggle ) {
            return false;
        }

        $hasList = false;
        foreach ( $element->getElementsByTagName('ul') as $list ) {
            if ( $list instanceof DOMElement && $this->hasNavigationSignal($list) ) {
                $hasList = true;
                break;
            }
        }

        if ( ! $hasList ) {
            return false;
        }

        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            if ( $anchor instanceof DOMElement && ! $this->hasListAncestor($anchor, $element) ) {
                return true;
            }
        }

        return false;
    }

    public function hasListAncestor(DOMElement $element, DOMElement $boundary): bool
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement && ! $node->isSameNode($boundary); $node = $node->parentNode ) {
            if ( in_array(strtolower($node->tagName), array( 'ul', 'ol' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, DOMElement> $anchors
     * @param array<int, DOMElement> $excluded
     */
    public function collectAnchorsExcluding(DOMElement $element, array &$anchors, array $excluded): void
    {
        foreach ( $excluded as $excludedElement ) {
            if ( $element->isSameNode($excludedElement) ) {
                return;
            }
        }

        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            if ( 'a' === strtolower($child->tagName) ) {
                $anchors[] = $child;
                continue;
            }

            if ( in_array(strtolower($child->tagName), self::ANCHOR_CARRIER_TAGS, true) || $this->hasSubmenuSignal($child) ) {
                $this->collectAnchorsExcluding($child, $anchors, $excluded);
            }
        }
    }

    /**
     * Whether the container's direct link children are button-styled call-to-
     * action anchors rather than navigation links. Requires every direct anchor
     * to carry a button signal so a genuine nav menu with one incidental
     * button-classed link is not misclassified.
     */
    public function hasButtonStyledLinkChildren(DOMElement $element, NavigationPatternContext $navigationContext): bool
    {
        $classifier = new ButtonSignalClassifier();
        $anchors = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'a' === strtolower($child->tagName) ) {
                $anchors[] = $child;
            }
        }
        if ( 2 > count($anchors) ) {
            return false;
        }

        foreach ( $anchors as $anchor ) {
            if ( ! $classifier->hasTransformSignal($anchor, $navigationContext->resolvedStyle($anchor)) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a link in the container lays out several text-bearing children
     * as its own grid or flex items (`<a style="display:grid"><span>Email</span>
     * <small>hello@…</small></a>`). A navigation link has one label, so
     * lowering such a list would fold the anchor's columns into one string;
     * the list keeps its source markup instead (#8231).
     *
     * A list inside a navigation landmark (`<nav>`, `role="navigation"`) is a
     * menu whatever its anchors' layout: it stays core/navigation, whose label
     * projection keeps the anchor's children as its own layout items.
     */
    public function hasStructuredLayoutAnchors(DOMElement $element, NavigationPatternContext $navigationContext): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( MenuVocabulary::isMenuLandmark($node) ) {
                return false;
            }
        }
        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            $display = strtolower(trim((string) ($navigationContext->resolvedDeclarations($anchor)['display'] ?? '')));
            $display = trim((string) preg_replace('/\s*!important$/', '', $display));
            if ( ! in_array($display, array( 'grid', 'inline-grid', 'flex', 'inline-flex' ), true) ) {
                continue;
            }
            $textChildren = 0;
            foreach ( $anchor->childNodes as $child ) {
                if ( $child instanceof DOMElement && '' !== trim($child->textContent ?? '') ) {
                    ++$textChildren;
                }
            }
            if ( 2 <= $textChildren ) {
                return true;
            }
        }

        return false;
    }

    public function hasNavigationSignal(DOMElement $element): bool
    {
        if ( MenuVocabulary::isMenuLandmark($element) ) {
            return true;
        }

        if ( $this->isWrappedLandmarkLinkRun($element) || MenuVocabulary::isCurrentPageLinkRun($element) || MenuVocabulary::isHeaderLinkRun($element) || $this->hasHeaderLinkCluster($element) || $this->hasRepeatedLinkItems($element) || $this->isMenuPanelContent($element) || $this->hasButtonDropdownChild($element) || self::isCapturedMenuRow($element) ) {
            return true;
        }

        $attributes = SourceDom::attr($element, 'class') . ' ' . SourceDom::attr($element, 'id');
        if ( MenuVocabulary::containsUnconditionalMenuToken($attributes) ) {
            return true;
        }
        // A `links` class names a group of links. One link is not a menu:
        // it stays the list or link the source wrote.
        if ( MenuVocabulary::containsLinksToken($attributes) && ! $this->isContactLinkCluster($element) && $this->hasSeveralLinks($element) ) {
            return true;
        }

        return false;
    }

    private function hasSeveralLinks(DOMElement $element): bool
    {
        $links = 0;
        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            if ( $anchor->hasAttribute('href') && ++$links > 1 ) return true;
        }
        return false;
    }

    /**
     * The sole content wrapper of a captured dialog panel that a control
     * declaring `aria-haspopup="menu"` opens. The control's own declaration
     * names the panel a menu, so no class vocabulary is needed. A panel
     * adopted in place is the dialog itself: its links are its own content.
     */
    public function isMenuPanelContent(DOMElement $element): bool
    {
        if ( CapturedDialogConverter::isAdoptedPanel($element) && 'true' === $element->getAttribute('data-blocks-engine-captured-menu') ) {
            return true;
        }
        $panel = $element->parentNode;
        if ( $panel instanceof DOMElement && 'dialog' === strtolower($panel->tagName) && 'true' === $panel->getAttribute('data-blocks-engine-captured-menu') ) {
            return true;
        }
        if ( ! $panel instanceof DOMElement || ! $panel->hasAttribute(CaptureEvidence::DIALOG_PANEL) ) {
            return false;
        }

        $key = $panel->getAttribute(CaptureEvidence::DIALOG_PANEL);
        foreach ( $element->ownerDocument?->getElementsByTagName('*') ?? array() as $button ) {
            if ( $button instanceof DOMElement
                && ('button' === strtolower($button->tagName) || AuthoredButtonBlockGenerator::isRoleButton($button))
                && $button->getAttribute(CaptureEvidence::DIALOG_TRIGGER) === $key
                && 'menu' === strtolower(trim($button->getAttribute('aria-haspopup')))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A plain row of links beside an icon-only toggle whose captured menu
     * panel holds the same links in the same order. The toggle declares the
     * panel a menu, so the row that repeats it is that menu's wide form.
     */
    public static function isCapturedMenuRow(DOMElement $element): bool
    {
        // Most elements hold no such row, so they skip the sibling scan.
        $first = $element->firstElementChild;
        if ( ! $first instanceof DOMElement || ( 'a' !== strtolower($first->tagName) && 1 !== $first->getElementsByTagName('a')->length ) ) {
            return false;
        }
        foreach ( $element->parentNode?->childNodes ?? array() as $sibling ) {
            if ( $sibling instanceof DOMElement && self::capturedMenuRowPanel($element, $sibling) instanceof DOMElement ) {
                return true;
            }
        }

        return false;
    }

    /** The captured panel the toggle opens when it repeats the row, see isCapturedMenuRow(). */
    public static function capturedMenuRowPanel(DOMElement $row, DOMElement $toggle): ?DOMElement
    {
        if ( 'menu' !== strtolower(trim($toggle->getAttribute('aria-haspopup')))
            || ! $toggle->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)
            || '' !== trim($toggle->textContent ?? '') ) {
            return null;
        }
        $panel = $row->ownerDocument?->getElementById(trim($toggle->getAttribute('aria-controls')));
        // A panel that is on the page while closed keeps its own resting state.
        if ( ! $panel instanceof DOMElement || $panel->isSameNode($row)
            || $panel->hasAttribute(CaptureEvidence::EXISTING_PANEL) || $panel->hasAttribute('data-blocks-engine-resting') ) {
            return null;
        }
        $links = self::menuRowLinks($row);

        return 1 < count($links)
            && self::holdsOnlyMenuLinks($panel) && $links === self::menuLinks($panel) ? $panel : null;
    }

    /** @return list<string> The links of a row whose every child holds one link and nothing else. */
    private static function menuRowLinks(DOMElement $row): array
    {
        foreach ( $row->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return array();
            }
            if ( $child instanceof DOMElement && 'a' !== strtolower($child->tagName) && 1 !== $child->getElementsByTagName('a')->length ) {
                return array();
            }
        }

        return self::holdsOnlyMenuLinks($row) ? self::menuLinks($row) : array();
    }

    /** @return list<string> */
    private static function menuLinks(DOMElement $element): array
    {
        $links = array();
        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            $links[] = strtolower(trim(preg_replace('/\s+/u', ' ', $anchor->textContent ?? '') ?? '')) . '|' . trim($anchor->getAttribute('href'));
        }

        return $links;
    }

    /** Whether everything in a captured menu panel is a labelled link or the panel's own chrome. */
    public static function holdsOnlyMenuLinks(DOMElement $panel): bool
    {
        foreach ( $panel->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return false;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( 'a' === strtolower($child->tagName) ) {
                if ( '' === trim($child->textContent ?? '') || ! SourceDom::navigatesToDestination($child) ) {
                    return false;
                }
                continue;
            }
            if ( ! self::isMenuPanelChrome($child)
                && ( 0 === $child->getElementsByTagName('a')->length || ! self::holdsOnlyMenuLinks($child) ) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The boxes a replaced menu panel draws from this element down to its
     * links, outer first, with the empty layers that paint each of them.
     *
     * @return list<array{box: DOMElement, layers: list<DOMElement>}>
     */
    public static function menuPanelBoxes(DOMElement $element): array
    {
        $boxes = array();
        for ( $box = $element; $box instanceof DOMElement; $box = $next ) {
            $next = null;
            $content = 0;
            $layers = array();
            foreach ( $box->childNodes as $child ) {
                if ( ! $child instanceof DOMElement ) {
                    continue;
                }
                if ( ! self::isMenuPanelChrome($child) ) {
                    ++$content;
                    $next = 'a' === strtolower($child->tagName) ? null : $child;
                } elseif ( 0 === $child->getElementsByTagName('button')->length ) {
                    $layers[] = $child;
                }
            }
            $boxes[] = array( 'box' => $box, 'layers' => $layers );
            if ( 1 !== $content ) {
                break;
            }
        }

        return $boxes;
    }

    /**
     * Whether a captured menu panel's child is the panel's own machinery: a
     * scrim, a focus guard, a layer that paints the sheet, or an icon-only
     * close button. Core's navigation overlay brings its own of each. Text,
     * media, fields, links and any other control are content, not chrome.
     */
    public static function isMenuPanelChrome(DOMElement $element): bool
    {
        if ( '' !== trim($element->textContent ?? '') ) {
            return false;
        }
        foreach ( SourceDom::subtreeElements($element) as $node ) {
            $tagName = strtolower($node->tagName);
            if ( $node->hasAttribute(CaptureEvidence::DIALOG_CLOSE) || $node->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)
                || array() !== SourceDom::eventMetadata($node) ) {
                return false;
            }
            if ( 'button' === $tagName ) {
                if ( $node->hasAttribute('aria-controls') || $node->hasAttribute('aria-haspopup')
                    || ! MenuVocabulary::namesCloseAction(SourceDom::attr($node, 'aria-label') . ' ' . SourceDom::attr($node, 'title')) ) {
                    return false;
                }
                continue;
            }
            if ( in_array($tagName, array( 'div', 'span' ), true) ) {
                // A labelled or image-painted box shows the visitor something.
                if ( '' !== trim(SourceDom::attr($node, 'aria-label')) || str_contains(strtolower(SourceDom::attr($node, 'style')), 'url(') ) {
                    return false;
                }
                continue;
            }
            // Artwork is chrome only as the close button's icon.
            if ( ! SourceDom::hasAncestorTag($node, array( 'button' )) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * A list in the page's own content, outside any menu landmark. Linked
     * headings in it are entries the author listed (downloads, articles), with
     * the list's markers, indent and heading boxes; their shape alone does not
     * make them a menu.
     */
    private function isContentList(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), array( 'ul', 'ol' ), true) || ! $this->isInContentRegion($element) ) {
            return false;
        }
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( MenuVocabulary::isMenuLandmark($node) ) {
                return false;
            }
        }

        return true;
    }

    private function hasRepeatedLinkItems(DOMElement $element): bool
    {
        if ( $this->isContentList($element) ) {
            return false;
        }
        $items = 0;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return false;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $anchors = array();
            $this->collectAnchorsExcluding($child, $anchors, array());
            if ( 1 !== count($anchors) || ! SourceDom::anchorIsHeadingWrapped($anchors[0], $child) ) {
                return false;
            }
            $href = trim($anchors[0]->hasAttribute('href') ? $anchors[0]->getAttribute('href') : '');
            $label = trim(preg_replace('/\s+/', ' ', $anchors[0]->textContent ?? '') ?? '');
            if ( '' === $href || '' === $label || str_starts_with($href, '#') ) {
                return false;
            }
            if ( $this->itemCarriesContentOutsideAnchor($child, $anchors[0]) ) {
                return false;
            }
            ++$items;
        }

        return 3 <= $items;
    }

    /**
     * A repeated item whose content extends past its single heading-wrapped
     * anchor is a content card, not a menu item.
     *
     * The heading-link clusters this signal was written for (#1817) keep every
     * item's visible text inside the anchor. A card stack — a speaking-history
     * list of talk cards, each an `<article>` holding a meta row beside its
     * linked title — carries venue labels, timestamps, and icon artwork OUTSIDE
     * the anchor. Claiming that stack as one menu collapsed every card to its
     * title link and destroyed the rest. Menu iconography belongs inside the
     * anchor (the label stripper already assumes it), so artwork outside the
     * anchor also marks a card. Declining leaves the stack to the generic
     * group/card lowering, which preserves every part natively.
     */
    private function itemCarriesContentOutsideAnchor(DOMElement $item, DOMElement $anchor): bool
    {
        $stack = array( $item );
        while ( null !== ( $node = array_pop($stack) ) ) {
            foreach ( $node->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    if ( $child->isSameNode($anchor) ) {
                        continue;
                    }
                    if ( in_array(strtolower($child->tagName), self::CARD_CONTENT_ELEMENT_TAGS, true) ) {
                        return true;
                    }
                    $stack[] = $child;
                    continue;
                }
                if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * When controls prevent a landmark from becoming one navigation block,
     * recursion still reaches its link run. Keep the landmark's structural proof
     * through plain wrappers rather than requiring menu vocabulary on the run.
     */
    private function isWrappedLandmarkLinkRun(DOMElement $element): bool
    {
        $anchors = 0;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return false;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( 'a' !== strtolower($child->tagName) || '' === trim(SourceDom::attr($child, 'href')) ) {
                return false;
            }
            ++$anchors;
        }
        if ( 2 > $anchors ) {
            return false;
        }
        for ( $parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( MenuVocabulary::isMenuLandmark($parent) ) {
                // Direct landmark children retain the existing brand/label
                // ambiguity rules; this proof belongs to wrapped link runs.
                return ! $parent->isSameNode($element->parentNode);
            }
            if ( ! in_array(strtolower($parent->tagName), array( 'div', 'span', 'section' ), true) ) {
                return false;
            }
        }
        return false;
    }

    private function hasHeaderLinkCluster(DOMElement $element): bool
    {
        if ( ! MenuVocabulary::isHeaderLandmark($element) ) {
            return false;
        }

        $anchors = array();
        $this->collectAnchorsExcluding($element, $anchors, array());
        $labels = array();
        foreach ( $anchors as $anchor ) {
            $href = trim($anchor->hasAttribute('href') ? $anchor->getAttribute('href') : '');
            $label = trim(preg_replace('/\s+/', ' ', $anchor->textContent ?? '') ?? '');
            if ( '' === $href || '' === $label || str_starts_with($href, '#') ) {
                continue;
            }
            $labels[$label] = true;
        }

        return 3 <= count($labels);
    }

    private function isContactLinkCluster(DOMElement $element): bool
    {
        $anchors = array();
        $this->collectAnchorsExcluding($element, $anchors, array());
        if ( array() === $anchors ) {
            return false;
        }

        foreach ( $anchors as $anchor ) {
            $href = strtolower(trim($anchor->hasAttribute('href') ? $anchor->getAttribute('href') : ''));
            if ( ! preg_match('/^(?:tel|mailto|sms):/', $href) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The sole-child wrappers between a menu toggle's controlled panel and its
     * navigation list, outer first. Folding the menu into such a wrapper would
     * leave Core's opener inside the hidden panel, so the panel itself becomes
     * the navigation and the wrappers' classes follow the list's onto it.
     *
     * @return list<DOMElement> Empty unless $element is that panel.
     */
    public function toggledPanelListWrappers(DOMElement $element, ?NavigationPatternContext $navigationContext): array
    {
        $id = trim(SourceDom::attr($element, 'id'));
        if ( '' === $id || null === $navigationContext ) {
            return array();
        }
        $wrappers = array();
        for ( $node = $this->soleElementChild($element); $node instanceof DOMElement && in_array(strtolower($node->tagName), array( 'div', 'span', 'section' ), true); $node = $this->soleElementChild($node) ) {
            $wrappers[] = $node;
        }
        if ( array() === $wrappers || ! $node instanceof DOMElement
            || ! in_array(strtolower($node->tagName), array( 'ul', 'ol' ), true) || ! $this->hasNavigationSignal($node) ) {
            return array();
        }
        $toggle = null === $navigationContext->toggleSuppressor() ? null : $navigationContext->session()->navigationProjectionState()->currentToggle($element)?->opener;
        if ( ! $toggle instanceof DOMElement ) {
            return array();
        }
        $targets = array_map(
            static fn (string $token): string => ltrim($token, '#'),
            SourceDom::tokens(SourceDom::attr($toggle, 'aria-controls') . ' ' . ( SourceDom::attr($toggle, 'data-bs-target') ?: SourceDom::attr($toggle, 'data-target') ))
        );

        return in_array($id, $targets, true) ? $wrappers : array();
    }

    private function soleElementChild(DOMElement $element): ?DOMElement
    {
        $sole = null;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return null;
            }
            if ( $child instanceof DOMElement ) {
                if ( $sole instanceof DOMElement ) {
                    return null;
                }
                $sole = $child;
            }
        }

        return $sole;
    }

    public function hasDirectListNavigationSignal(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'ul', 'ol' ), true) && $this->hasNavigationSignal($child) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every link prints a date and a separate title, as a list of
     * posts does. The date must be a text of its own: a menu label that only
     * mentions a date, or is one (a date archive), stays a menu item.
     */
    public function listsDatedEntries(DOMElement $element): bool
    {
        $links = $element->getElementsByTagName('a');
        if ( 0 === $links->length ) {
            return false;
        }
        foreach ( $links as $link ) {
            $dates = 0;
            $texts = 0;
            foreach ( $link->getElementsByTagName('*') as $part ) {
                if ( 0 !== $part->childElementCount || '' === trim($part->textContent) ) {
                    continue;
                }
                null === PublicationDate::fromVisibleText($part->textContent) ? ++$texts : ++$dates;
            }
            if ( 1 !== $dates || 0 === $texts ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the element is a document's own index (a table of contents)
     * rather than site navigation: it sits in the page's content region, not
     * its banner or footer, and every destination is a fragment of the same
     * document that addresses one of its headings. Core navigation would save
     * it as a shared menu entity per post (#8841); it is post content instead.
     * A jump menu to page sections (a one-page site's menu) is not an index.
     */
    public function isInContentFragmentIndex(DOMElement $element): bool
    {
        $fragments = array();
        foreach ( $element->getElementsByTagName('a') as $link ) {
            if ( ! $link instanceof DOMElement || ! $link->hasAttribute('href') ) {
                continue;
            }
            $href = trim(SourceDom::attr($link, 'href'));
            if ( ! str_starts_with($href, '#') ) {
                return false;
            }
            // A bare `#` is an in-place control (a collapse toggle), not a destination.
            // A browser matches the fragment as written, then percent-decoded:
            // an id may itself be authored percent-encoded (WordPress TOC
            // plugins write `id="%D9%84..."` for non-Latin headings).
            if ( '#' !== $href ) {
                $raw = substr($href, 1);
                $fragments[] = array_unique(array( SourceDom::anchorAttributeValue($raw), SourceDom::anchorAttributeValue(rawurldecode($raw)) ));
            }
        }
        if ( array() === $fragments || ! $this->isInContentRegion($element) ) {
            return false;
        }

        $root = $element->ownerDocument?->documentElement;
        if ( ! $root instanceof DOMElement ) {
            return false;
        }
        $targets = array();
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement || $this->containsNode($element, $candidate) ) {
                continue;
            }
            $id = SourceDom::anchorAttributeValue(SourceDom::attr($candidate, 'id'));
            $name = 'a' === strtolower($candidate->tagName) ? SourceDom::anchorAttributeValue(SourceDom::attr($candidate, 'name')) : '';
            if ( ( '' !== $id || '' !== $name ) && self::addressesHeading($candidate) ) {
                if ( '' !== $id ) $targets[$id] = true;
                if ( '' !== $name ) $targets[$name] = true;
            }
        }
        foreach ( $fragments as $candidates ) {
            $addressed = false;
            foreach ( $candidates as $fragment ) {
                if ( '' !== $fragment && isset($targets[$fragment]) ) {
                    $addressed = true;
                    break;
                }
            }
            if ( ! $addressed ) {
                return false;
            }
        }

        return true;
    }

    /**
     * A fragment target addresses a heading when it is the heading, sits
     * inside one, or is an empty marker placed directly before one.
     */
    private static function addressesHeading(DOMElement $target): bool
    {
        $isHeading = static fn (mixed $node): bool => $node instanceof DOMElement && 1 === preg_match('/^h[1-6]$/', strtolower($node->tagName));
        for ( $node = $target; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $isHeading($node) ) {
                return true;
            }
        }

        return '' === trim($target->textContent ?? '') && $isHeading($target->nextElementSibling);
    }

    /**
     * The nearest landmark decides: content (`main`, `article`) before any
     * banner or footer means the element belongs to the page's own content.
     */
    private function isInContentRegion(DOMElement $element): bool
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement && 'body' !== strtolower($node->tagName); $node = $node->parentNode ) {
            $tag = strtolower($node->tagName);
            $role = strtolower(trim(SourceDom::attr($node, 'role')));
            if ( in_array($tag, array( 'header', 'footer' ), true) || ( in_array($role, array( 'banner', 'contentinfo' ), true) && '' !== ShellLandmarkPolicy::elementLandmarkKind($node) ) ) {
                return false;
            }
            if ( in_array($tag, array( 'main', 'article' ), true) || in_array($role, array( 'main', 'article' ), true) ) {
                return true;
            }
        }

        return false;
    }
}
