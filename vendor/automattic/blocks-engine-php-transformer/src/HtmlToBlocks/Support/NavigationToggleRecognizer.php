<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use WeakMap;

/** Reads menu-toggle evidence without deciding whether a projection may drop the control. */
final class NavigationToggleRecognizer
{
    /** @var WeakMap<DOMElement, true> */
    private WeakMap $probing;

    /** @var Closure(DOMElement): bool */
    private readonly Closure $isNavigationTarget;
    /** @var Closure(DOMElement): bool */
    private readonly Closure $isNavigationVariant;
    /** @var Closure(DOMElement): bool */
    private readonly Closure $isHiddenAtDefaultViewport;

    /**
     * @param (Closure(DOMElement): bool)|null $isNavigationTarget
     * @param (Closure(DOMElement): bool)|null $isNavigationVariant
     * @param (Closure(DOMElement): bool)|null $isHiddenAtDefaultViewport
     */
    public function __construct(
        private readonly ?StyleResolver $styleResolver = null,
        ?Closure $isNavigationTarget = null,
        ?Closure $isNavigationVariant = null,
        ?Closure $isHiddenAtDefaultViewport = null
    ) {
        $this->probing = new WeakMap();
        $this->isNavigationTarget = $isNavigationTarget ?? self::isStructuralNavigationTarget(...);
        $this->isNavigationVariant = $isNavigationVariant ?? self::isStructuralNavigationTarget(...);
        $this->isHiddenAtDefaultViewport = $isHiddenAtDefaultViewport ?? static fn (DOMElement $element): bool => $element->hasAttribute('hidden');
    }

    public static function isStructuralNavigationTarget(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( 'nav' === $tagName || 'navigation' === strtolower(SourceDom::attr($element, 'role')) ) {
            return true;
        }

        return in_array($tagName, array( 'ul', 'ol' ), true) && SourceDom::hasSourceNavigationSignal($element);
    }

    /**
     * Local chrome may be consumed inside an already recognized menu. It is
     * weaker evidence than an opener that can be associated with another panel.
     * In particular, a labelled submenu checkbox is not necessarily a site opener.
     */
    public function recognize(DOMElement $element): ?NavigationToggleRecognition
    {
        $tagName = strtolower($element->tagName);
        if ( 'input' === $tagName || 'label' === $tagName ) {
            $id = trim(SourceDom::attr($element, 'for'));
            $input = 'input' === $tagName ? $element : ('' !== $id ? $element->ownerDocument?->getElementById($id) : null);
            $localChrome = $input instanceof DOMElement && $this->hasLabelledCheckboxEvidence($input);
            $opener = 'input' === $tagName
                ? $this->checkboxOpener($element)
                : ($this->isCheckboxBoundEmptyLabel($element) ? $element : null);
            if ( $localChrome || null !== $opener ) {
                return new NavigationToggleRecognition(NavigationToggleKind::CheckboxLabel, $localChrome, $opener);
            }
            return 'label' === $tagName && $this->isNestedHamburgerBarLabel($element)
                ? new NavigationToggleRecognition(NavigationToggleKind::Glyph, false, $element)
                : null;
        }

        if ( 'details' === $tagName || 'summary' === $tagName ) {
            $summary = 'summary' === $tagName ? $element : $element->getElementsByTagName('summary')->item(0);
            if ( ! $summary instanceof DOMElement || ! $summary->parentNode instanceof DOMElement
                || ('details' === $tagName ? ! $summary->parentNode->isSameNode($element) : 'details' !== strtolower($summary->parentNode->tagName)) ) {
                return null;
            }
            $accessibleName = trim(SourceDom::attr($summary, 'aria-label') . ' ' . SourceDom::attr($summary, 'title'));
            return $this->namesMenu($accessibleName) && '' === $this->visibleMenuToggleLabel($summary)
                ? new NavigationToggleRecognition(NavigationToggleKind::Disclosure, false, $summary)
                : null;
        }

        $isButton = 'button' === $tagName;
        $isAnchor = 'a' === $tagName;
        $isRoleButton = ($isAnchor && 'button' === strtolower(SourceDom::attr($element, 'role')))
            || AuthoredButtonBlockGenerator::isRoleButton($element);
        if ( ! $isButton && ! $isAnchor && ! $isRoleButton ) {
            return null;
        }

        $localChrome = $isButton && $this->hasLocalButtonEvidence($element);
        $placeholder = $isAnchor && $this->hasPlaceholderAnchorEvidence($element);
        $hashAnchor = $isAnchor && $this->hasHashAnchorEvidence($element);
        // A panel probe can re-enter navigation recognition on the same control.
        // Its local structural evidence is sufficient for that inner probe.
        $kind = null;
        if ( ! isset($this->probing[$element]) ) {
            $this->probing[$element] = true;
            try {
                // A plain link is an opener only through an explicit collapse binding.
                $kind = $isButton || $isRoleButton
                    ? $this->openerKind($element)
                    : ($this->controlsCollapsibleNavigation($element) ? NavigationToggleKind::Button : null);
            } finally {
                unset($this->probing[$element]);
            }
        }
        if ( null === $kind && ! $localChrome && ! $placeholder && ! $hashAnchor ) {
            return null;
        }

        return new NavigationToggleRecognition(
            $kind ?? NavigationToggleKind::Button,
            $localChrome || (null !== $kind && 'button' === $tagName),
            null !== $kind || $hashAnchor ? $element : null,
            $placeholder,
            $hashAnchor
        );
    }

    /** Describe an opener already established by a navigation relationship. */
    public function associatedOpener(DOMElement $opener, ?NavigationToggleRecognition $recognition): NavigationToggleRecognition
    {
        if ( $recognition?->opener === $opener ) {
            return $recognition;
        }

        // An authored collapse target, captured fold or jump select can
        // establish ownership without any of the ordinary chrome signals.
        return new NavigationToggleRecognition(
            $recognition?->kind ?? ('select' === strtolower($opener->tagName) ? NavigationToggleKind::JumpSelect : NavigationToggleKind::Button),
            $recognition?->localChrome ?? false,
            $opener,
            $recognition?->placeholderAnchor ?? false,
            $recognition?->hashAnchor ?? false
        );
    }

    private function openerKind(DOMElement $element): ?NavigationToggleKind
    {
        // A control inside a form belongs to that form's own fields (a country
        // code picker, a date popup): it opens the field's list, never the
        // site menu, however far up the page a menu dialog sits.
        if ( null !== SourceDom::ancestorElement($element, 'form') ) {
            return null;
        }

        // Explicit ownership outranks icon shape and nearby menus. A search
        // expander (or any other non-navigation disclosure) must not borrow a
        // sibling menu merely because its button has no visible text.
        foreach ( SourceDom::tokens(SourceDom::attr($element, 'aria-controls')) as $controlledId ) {
            $panel = '' === $controlledId ? null : self::elementWithId($element, $controlledId);
            if ( $panel instanceof DOMElement && ! $panel->isSameNode($element) && ! $this->panelHoldsNavigation($panel) ) {
                return null;
            }
        }

        // A control wired to a source navigation (or a collapse panel holding
        // one) is its toggle, whatever its visible text ("Menu", "Browse").
        if ( SourceDom::controlsSourceNavigation($element) || $this->controlsCollapsibleNavigation($element) ) {
            return NavigationToggleKind::Button;
        }

        if ( $this->isLabelledToggleInsideNavigation($element) ) {
            return NavigationToggleKind::Button;
        }

        if ( '' !== $this->visibleMenuToggleLabel($element) ) {
            return null;
        }

        // ARIA-toggle shape: a labelless control that opens a menu via ARIA
        // state (aria-controls/aria-expanded), regardless of its icon markup.
        // An accessible name that names another purpose ("Open search bar")
        // outranks that shape: only an unnamed toggle, or one named a menu,
        // is presumed to open the site navigation.
        if ( ( $element->hasAttribute('aria-controls') || $element->hasAttribute('aria-expanded') )
            && ( '' === trim(SourceDom::attr($element, 'aria-label') . SourceDom::attr($element, 'title')) || $this->accessibleNameNamesMenu($element) ) ) {
            return NavigationToggleKind::Button;
        }

        // Icon-bars shape: a labelless control whose only content is the stacked
        // empty <span> bars that draw a hamburger glyph, with no ARIA toggle
        // wiring. Many themes draw the bars with CSS on empty spans and bind the
        // open/close behavior in JS the importer cannot carry, so the control
        // arrives with no aria-* hooks at all — only its bar-stack shape betrays
        // it. Recognizing that shape (never a class string) lets these toggles be
        // dropped too, instead of surfacing as an empty, always-visible button.
        if ( $this->isHamburgerBarStackControl($element) ) {
            return NavigationToggleKind::Glyph;
        }

        // Icon-bars shape drawn as a character: the control's only visible
        // content is the hamburger glyph itself (☰, or its ≡ stand-in). Sites
        // without an icon font or SVG set type the three bars as text, so
        // the control reads as "labelled" although nothing on screen is a
        // word. It is the same icon the empty-span stack paints, with the
        // same JS-only behavior the importer cannot carry.
        if ( $this->isHamburgerGlyphControl($element) ) {
            return NavigationToggleKind::Glyph;
        }

        // Named-icon shape: a labelless control whose accessible name — its
        // aria-label/title, or the text it hides visually (an off-screen
        // "Menu" behind a CSS-drawn glyph) — names a menu.
        return $this->accessibleNameNamesMenu($element) ? NavigationToggleKind::Button : null;
    }

    /**
     * A worded "Menu" button among the links of the menu it opens. Its text
     * alone could label a real control, but a disclosure the wide layout hides,
     * named a menu and held by the navigation itself, opens that navigation.
     */
    private function isLabelledToggleInsideNavigation(DOMElement $element): bool
    {
        return $element->hasAttribute('aria-expanded')
            && $this->accessibleNameNamesMenu($element)
            && self::isStructuralNavigationTarget(self::menuToggleScope($element))
            && ($this->isHiddenAtDefaultViewport)($element);
    }

    /** @var \WeakMap<DOMDocument, array<string, list<DOMElement>>>|null Document labels by trimmed `for`, during read-only scans. */
    public ?\WeakMap $labelsByFor = null;

    /**
     * The document's labels whose trimmed `for` is `$id`, in document order.
     *
     * @return list<DOMElement>
     */
    private function labelsFor(DOMElement $element, string $id): array
    {
        $document = $element->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return array();
        }

        if ( null !== $this->labelsByFor ) {
            if ( ! isset($this->labelsByFor[$document]) ) {
                $index = array();
                foreach ( $document->getElementsByTagName('label') as $label ) {
                    if ( $label instanceof DOMElement ) {
                        $index[trim(SourceDom::attr($label, 'for'))][] = $label;
                    }
                }
                $this->labelsByFor[$document] = $index;
            }

            return $this->labelsByFor[$document][$id] ?? array();
        }
        // Outside that pass the DOM may change between lookups. A `for` that
        // trims to the id contains it, so XPath narrows the labels to those
        // without reading each one in PHP per checkbox.
        $labels = array();
        foreach ( (new \DOMXPath($document))->query('//*[contains(@for, ' . SourceDom::xpathLiteral($id) . ')]') ?: array() as $label ) {
            if ( $label instanceof DOMElement && 'label' === $label->tagName && $id === trim(SourceDom::attr($label, 'for')) ) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    private function hasLocalButtonEvidence(DOMElement $element): bool
    {
        if ( $element->hasAttribute('aria-controls') || $element->hasAttribute('aria-expanded') ) {
            return true;
        }

        $popup = strtolower(trim(SourceDom::attr($element, 'aria-haspopup')));
        if ( in_array($popup, array( 'true', 'menu' ), true) ) {
            return true;
        }

        foreach ( preg_split('/[^a-z0-9]+/', strtolower(SourceDom::attr($element, 'class') . ' ' . SourceDom::attr($element, 'aria-label'))) ?: array() as $token ) {
            if ( in_array($token, array( 'hamburger', 'menu', 'toggle' ), true) ) {
                return true;
            }
        }

        return false;
    }

    private function hasLabelledCheckboxEvidence(DOMElement $input): bool
    {
        $id = trim(SourceDom::attr($input, 'id'));
        if ( 'input' !== strtolower($input->tagName) || 'checkbox' !== strtolower(SourceDom::attr($input, 'type')) ) {
            return false;
        }
        // An enclosing label can bind a submenu checkbox without an id/for pair.
        // Only the input is runtime chrome; the label still owns its destinations.
        if ( $input->parentNode instanceof DOMElement && 'label' === strtolower($input->parentNode->tagName) ) {
            return true;
        }
        if ( '' === $id ) {
            return false;
        }
        foreach ( $this->labelsFor($input, $id) as $label ) {
            if ( $label instanceof DOMElement && $id === trim(SourceDom::attr($label, 'for')) ) {
                return true;
            }
        }

        return false;
    }

    private function hasPlaceholderAnchorEvidence(DOMElement $anchor): bool
    {
        $href = trim(SourceDom::attr($anchor, 'href'));
        $popup = strtolower(trim(SourceDom::attr($anchor, 'aria-haspopup')));
        return in_array($href, array( '', '#' ), true)
            && ( 'button' === strtolower(trim(SourceDom::attr($anchor, 'role')))
                || $anchor->hasAttribute('aria-expanded')
                || ! in_array($popup, array( '', 'false' ), true) );
    }

    public function panelHoldsNavigation(DOMElement $panel): bool
    {
        if ( ($this->isNavigationTarget)($panel) ) {
            return true;
        }
        foreach ( $panel->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && ($this->isNavigationTarget)($descendant) ) {
                return true;
            }
        }

        return false;
    }

    /** An explicit collapse binding is menu evidence even when its label is visible. */
    private function controlsCollapsibleNavigation(DOMElement $control): bool
    {
        if ( 'collapse' !== strtolower(trim(SourceDom::attr($control, 'data-toggle'))) ) {
            return false;
        }
        $selector = trim(SourceDom::attr($control, 'data-target'));
        if ( '' === $selector ) {
            return false;
        }
        $parsed = CssSelectorMatcher::parse($selector);
        if ( ! $parsed['supported'] ) {
            return false;
        }
        $found = false;
        foreach ( self::menuToggleScope($control)->getElementsByTagName('*') as $target ) {
            if ( ! (CssSelectorMatcher::matches($target, $parsed)['matches'] ?? false) ) {
                continue;
            }
            // Do not borrow a nearby menu for a search or other collapse panel.
            if ( $target->isSameNode($control) || ! $this->panelHoldsNavigation($target) ) {
                return false;
            }
            $found = true;
        }
        return $found;
    }

    private function accessibleNameNamesMenu(DOMElement $element): bool
    {
        return $this->namesMenu(implode(' ', array(
            SourceDom::attr($element, 'aria-label'),
            SourceDom::attr($element, 'title'),
            $element->textContent,
        )));
    }

    /**
     * Whether an accessible name calls its control a menu. The word is matched
     * whole, including its accented spellings (`Menú`, `Menü`).
     */
    private function namesMenu(string $accessibleName): bool
    {
        return 1 === preg_match('/(?:^|[^\p{L}\p{N}])(?:navigation|nav|men[uúùü]|hamburger)(?:[^\p{L}\p{N}]|$)/iu', $accessibleName);
    }

    private function isCheckboxBoundEmptyLabel(DOMElement $element): bool
    {
        $controlId = trim(SourceDom::attr($element, 'for'));
        // A label in a form is never the toggle; decide that before reading
        // its visible text through the cascade.
        if ( '' === $controlId || self::isInsideForm($element) || '' !== $this->visibleMenuToggleLabel($element) ) {
            return false;
        }

        $control = self::elementWithId($element, $controlId);
        if ( ! $control instanceof DOMElement
            || 'input' !== strtolower($control->tagName)
            || 'checkbox' !== strtolower(SourceDom::attr($control, 'type'))
            || ! $this->hasCheckboxNavigationToggleSignal($element, $control)
        ) {
            return false;
        }

        return ! self::isInsideForm($control);
    }

    private static function isInsideForm(DOMElement $element): bool
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'form' === strtolower($node->tagName) ) {
                return true;
            }
        }

        return false;
    }

    private function hasCheckboxNavigationToggleSignal(DOMElement $label, DOMElement $control): bool
    {
        $identity = array();
        foreach ( array( $label, $control ) as $element ) {
            foreach ( array( 'id', 'class', 'aria-label', 'aria-controls', 'title' ) as $attribute ) {
                $identity[] = SourceDom::attr($element, $attribute);
            }
        }

        return 1 === preg_match('/(?:^|[^a-z0-9])(?:navigation|nav|menu|hamburger|drawer|offcanvas)(?:[^a-z0-9]|$)/', strtolower(implode(' ', $identity)));
    }

    private function checkboxOpener(DOMElement $element): ?DOMElement
    {
        $controlId = trim(SourceDom::attr($element, 'id'));
        if ( '' === $controlId || 'checkbox' !== strtolower(SourceDom::attr($element, 'type')) ) {
            return null;
        }

        $fallback = null;
        foreach ( $this->labelsFor($element, $controlId) as $label ) {
            if ( $this->isCheckboxBoundEmptyLabel($label) ) {
                if ( 0 < $label->childElementCount ) {
                    return $label;
                }
                $fallback ??= $label;
            }
        }

        return $fallback;
    }

    private function isNestedHamburgerBarLabel(DOMElement $element): bool
    {
        if ( $element->hasAttribute('for')
            || 0 !== $element->getElementsByTagName('input')->length
            || 0 !== $element->getElementsByTagName('select')->length
            || 0 !== $element->getElementsByTagName('textarea')->length ) {
            return false;
        }

        foreach ( $element->getElementsByTagName('*') as $container ) {
            if ( ! $container instanceof DOMElement ) {
                continue;
            }

            $bars = 0;
            foreach ( $container->childNodes as $child ) {
                if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                    continue;
                }
                if ( ! $child instanceof DOMElement
                    || ! in_array(strtolower($child->tagName), array( 'div', 'span' ), true)
                    || '' !== trim($child->textContent ?? '')
                    || 0 !== $child->childNodes->length ) {
                    $bars = 0;
                    break;
                }
                ++$bars;
            }
            if ( $bars >= 2 ) {
                return true;
            }
        }

        return $this->isCssGeneratedHamburgerGlyphLabel($element);
    }

    /**
     * A labelless control whose only element child is a single empty span/div:
     * the host CSS paints as a 3-bar glyph via the child's own box plus
     * :before/:after. Two nested empty bars are already handled above; this
     * shape has one host and no nested bars in the DOM. Restricted to controls
     * the source hides at the default viewport beside a menu, so an empty
     * decorative label elsewhere is not treated as a hamburger.
     */
    private function isCssGeneratedHamburgerGlyphLabel(DOMElement $element): bool
    {
        if ( '' !== $this->visibleMenuToggleLabel($element) || ! ($this->isHiddenAtDefaultViewport)($element) ) {
            return false;
        }

        $hosts = array();
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }
            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return false;
                }
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return false;
            }
            $hosts[] = $child;
        }
        if ( 1 !== count($hosts) ) {
            return false;
        }

        $host = $hosts[0];
        if ( ! in_array(strtolower($host->tagName), array( 'span', 'div', 'i' ), true)
            || '' !== trim($host->textContent ?? '')
            || 0 !== $host->childNodes->length ) {
            return false;
        }

        return $this->sitsBesideNavigationCandidate($element);
    }

    private function sitsBesideNavigationCandidate(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }

        foreach ( $parent->childNodes as $sibling ) {
            if ( $sibling instanceof DOMElement
                && ! $sibling->isSameNode($element)
                && ($this->isNavigationVariant)($sibling) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the control's only content is a stack of two or more empty <span>
     * bars: the framework-agnostic shape of a CSS-drawn hamburger glyph. A real
     * button carries a text label, an image, or other meaningful content, so it
     * is never matched. Genuinely empty controls (no bars) are not matched
     * either; only the deliberate multi-bar stack qualifies.
     */
    private function isHamburgerBarStackControl(DOMElement $element): bool
    {
        $emptyBars = 0;
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }

            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return false;
                }
                continue;
            }

            if ( ! $child instanceof DOMElement ) {
                return false;
            }

            if ( 'svg' === strtolower($child->tagName) ) {
                $svgBars = $child->getElementsByTagName('line')->length + $child->getElementsByTagName('rect')->length;
                if ( $svgBars < 2 ) {
                    return false;
                }
                $emptyBars += $svgBars;
                continue;
            }

            if ( 'span' !== strtolower($child->tagName)
                || '' !== trim($child->textContent ?? '')
                || 0 !== $child->getElementsByTagName('img')->length
                || 0 !== $child->getElementsByTagName('svg')->length ) {
                return false;
            }

            ++$emptyBars;
        }

        return $emptyBars >= 2;
    }

    /**
     * Whether the control's only visible content is the hamburger glyph: the
     * three bars typed as a character instead of drawn with spans or SVG.
     * An image beside it, a word beside it, or a different symbol (a kebab
     * "more" control, an ellipsis, a plus) is never matched.
     */
    private function isHamburgerGlyphControl(DOMElement $element): bool
    {
        return 0 === $element->getElementsByTagName('img')->length
            && $this->isMenuGlyph($this->visibleMenuToggleTextContent($element));
    }

    /**
     * Whether a text run is nothing but one pictographic menu glyph:
     * U+2630 TRIGRAM FOR HEAVEN (☰), the hamburger as a character, or
     * U+2261 IDENTICAL TO (≡), the stand-in used where ☰ lacked font
     * coverage. An optional variation selector and surrounding whitespace
     * (including no-break spaces) are allowed. Other symbols are not menu
     * glyphs: ⋮ and … open "more"/overflow actions, and a repeated or
     * mixed run is a label, not an icon.
     */
    private function isMenuGlyph(string $text): bool
    {
        return 1 === preg_match('/^[\s\p{Z}]*[\x{2630}\x{2261}][\x{FE0E}\x{FE0F}]?[\s\p{Z}]*$/u', $text);
    }

    /**
     * Visible text label of a control with decorative chrome (icons, empty
     * hamburger bars, the hamburger glyph) and source-hidden descendants
     * stripped. Empty means the control shows no text label; accessible
     * names remain separate semantics.
     */
    public function visibleMenuToggleLabel(DOMElement $element): string
    {
        if ( $this->hidesTextVisually($element, false) ) {
            return '';
        }

        $label = $this->visibleMenuToggleTextContent($element);

        return $this->isMenuGlyph($label) ? '' : $label;
    }

    /** The control's visible text, before deciding whether it is a label or an icon. */
    private function visibleMenuToggleTextContent(DOMElement $element): string
    {
        $text = '';
        foreach ( $element->childNodes as $child ) {
            $text .= $this->visibleMenuToggleText($child);
        }

        return trim($text);
    }

    private function visibleMenuToggleText(DOMNode $node): string
    {
        if ( XML_TEXT_NODE === $node->nodeType ) {
            return $node->textContent ?? '';
        }

        if ( ! $node instanceof DOMElement
            || 'svg' === strtolower($node->tagName)
            || 'true' === strtolower(SourceDom::attr($node, 'aria-hidden'))
            || $this->hidesTextVisually($node, true) ) {
            return '';
        }

        $text = '';
        foreach ( $node->childNodes as $child ) {
            $text .= $this->visibleMenuToggleText($child);
        }

        return $text;
    }

    /**
     * Whether the source keeps the element's text out of sight at any viewport
     * it declares. A toggle label only has to be hidden where the toggle
     * shows, and that is usually behind a mobile media query. Text-hiding
     * declarations (off-screen text-indent, zero font-size) keep the box
     * painting, so they apply to the control itself; a label descendant is
     * also hidden by `display:none`, `visibility:hidden`, or a clipped box.
     */
    private function hidesTextVisually(DOMElement $element, bool $isLabelDescendant): bool
    {
        $resolved = SourceDeclarations::parse($this->styleResolver?->specificityResolvedPresentationStyle($element) ?? SourceDom::attr($element, 'style'));
        if ( $isLabelDescendant && 1 === preg_match('/^none(?:\s*!important)?$/i', trim((string) ($resolved['display'] ?? ''))) ) {
            return true;
        }

        $textProperties = $isLabelDescendant ? array( 'visibility', 'text-indent', 'font-size' ) : array( 'text-indent', 'font-size' );
        $declared = $this->styleResolver?->conditionalStyle()->authorDeclaredValuesAtAnyViewport(
            $element,
            array_merge($textProperties, $isLabelDescendant ? array( 'display', 'position', 'overflow', 'width', 'height', 'clip', 'clip-path' ) : array())
        ) ?? array();
        foreach ( $textProperties as $property ) {
            foreach ( $declared[$property] ?? array() as $value ) {
                if ( CssValueInspector::hidesText($property, $value) ) {
                    return true;
                }
            }
        }

        if ( ! $isLabelDescendant ) {
            return false;
        }

        foreach ( $declared['display'] ?? array() as $value ) {
            if ( 'none' === CssValueInspector::comparable($value) ) {
                return true;
            }
        }

        return CssValueInspector::isVisuallyClippedBox(array_map(
            static fn (array $values): string => (string) end($values),
            $declared
        ));
    }

    private function hasHashAnchorEvidence(DOMElement $element): bool
    {
        if ( 'a' !== strtolower($element->tagName) ) {
            return false;
        }

        $href = trim(SourceDom::attr($element, 'href'));
        if ( '' !== $href && ! str_starts_with($href, '#') && ! str_starts_with(strtolower($href), 'javascript:') ) {
            return false;
        }

        $accessibleName = strtolower(trim(implode(' ', array(
            SourceDom::attr($element, 'aria-label'),
            SourceDom::attr($element, 'title'),
        ))));

        // The visible label resolves the cascade of the anchor and every
        // descendant; read it only for an anchor the attributes already qualify.
        return $this->namesMenu($accessibleName) && '' === $this->visibleMenuToggleLabel($element);
    }

    /**
     * Nearest enclosing navigation/header landmark, or the document body, used
     * to bound the search for a sibling navigation menu.
     */
    public static function menuToggleScope(DOMElement $toggle): DOMElement
    {
        for ( $node = $toggle->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $tagName = strtolower($node->tagName);
            if ( 'body' === $tagName ) {
                return $node;
            }

            if ( in_array($tagName, array( 'header', 'nav' ), true) || in_array(strtolower(SourceDom::attr($node, 'role')), array( 'banner', 'navigation' ), true) ) {
                return $node;
            }
        }

        return $toggle;
    }

    public static function elementWithId(DOMElement $context, string $id): ?DOMElement
    {
        $document = $context->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return null;
        }

        foreach ( $document->getElementsByTagName('*') as $element ) {
            if ( $element instanceof DOMElement && $element->getAttribute('id') === $id ) {
                return $element;
            }
        }

        return null;
    }
}
