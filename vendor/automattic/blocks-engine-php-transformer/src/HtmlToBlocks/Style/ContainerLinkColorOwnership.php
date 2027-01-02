<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use DOMElement;

/**
 * A container whose links are painted by one descendant rule through the
 * container itself (`.article-body a{color:var(--wine)}`) owns that colour as
 * its block's link colour control, `style.elements.link.color.text`.
 *
 * Core paints that control as `.wp-elements-* a:where(:not(.wp-element-button))`,
 * which reaches every plain link inside the block, so the container owns the
 * colour only when that rule is what paints every plain link in it, at rest
 * and at every screen width: same arm, same value, no inline or `!important`
 * colour, no viewport variant, no nearer container the arm also names. Links
 * that are lowered to controls (buttons), menu links or native social links are not
 * painted by the control and keep their own paint. The author declaration then yields to the control
 * ({@see AuthorStylesheetProjector}), so an editor's link colour wins.
 */
final class ContainerLinkColorOwnership
{
    /** Specificity of core's link colour selector, `.wp-elements-* a:where(...)`. */
    public const LINK_CONTROL_SPECIFICITY = array( 0, 1, 1 );

    public function __construct(
        private readonly StyleResolver $styles,
        private readonly AuthorSelectorProjectionState $projections
    ) {
    }

    /**
     * Records and returns the link colour `$container` owns, as a block colour
     * value (`#772f3b` or `var:preset|color|wine`); '' when it owns none.
     */
    public function claim(DOMElement $container): string
    {
        $arm = null;
        $value = null;
        $links = array();
        foreach ( $container->getElementsByTagName('a') as $anchor ) {
            if ( ! $anchor instanceof DOMElement ) {
                continue;
            }
            $path = $anchor->getNodePath() ?? '';
            // Core paints a native social link's anchor with its item's icon
            // colour above the link control, and has a menu link inherit its
            // item's, so none of these is painted by it.
            if ( '' === $path || $this->projections->isButtonPresentationPath($path) || '' !== $this->projections->socialAnchorMarker($path)
                || $this->isMenuLink($anchor) ) {
                continue;
            }
            if ( isset(SourceDeclarations::inline($anchor)['color']) ) {
                return '';
            }
            $rules = $this->styles->conditionalStyle()->declaringRules($anchor, 'color');
            if ( array() === $rules ) {
                return '';
            }
            foreach ( $rules as $rule ) {
                if ( array() !== $rule['queries'] ) {
                    return '';
                }
            }
            $winner = $rules[ count($rules) - 1 ];
            // An arm compiled to an engine class is read as its source selector.
            $winner['selector'] = $this->projections->sourceSelector($winner['selector']);
            if ( $winner['important'] || (null !== $arm && ($winner['selector'] !== $arm || $winner['value'] !== $value)) ) {
                return '';
            }
            if ( null === $arm ) {
                $containerCompound = self::containerCompound($winner['selector']);
                if ( null === $containerCompound || ! CssSelectorMatcher::matches($container, $containerCompound)['matches'] ) {
                    return '';
                }
                $arm = $winner['selector'];
                $value = $winner['value'];
            }
            $links[] = $anchor;
        }
        if ( null === $arm || null === $value ) {
            return '';
        }
        $containerCompound = self::containerCompound($arm);
        foreach ( $links as $anchor ) {
            for ( $ancestor = $anchor->parentNode; $ancestor instanceof DOMElement && ! $ancestor->isSameNode($container); $ancestor = $ancestor->parentNode ) {
                if ( null !== $containerCompound && CssSelectorMatcher::matches($ancestor, $containerCompound)['matches'] ) {
                    return '';
                }
            }
        }

        return $this->own($links, $value);
    }

    /**
     * Records and returns the link control of a paragraph made from `$anchor`,
     * as the value of `style.elements.link`; empty when it owns none.
     *
     * The link is the paragraph's only content, so whatever rule paints the
     * link (`.nav .logo{color:#fff}`) is the colour the paragraph's link
     * control stands for ({@see self::controllableRule()}), on hover too where
     * that rule outranks the hover rule (`a:hover`).
     *
     * @return array<string, mixed>
     */
    public function claimCarriedLink(DOMElement $anchor): array
    {
        $rule = $this->controllableRule($anchor);
        if ( null === $rule ) {
            return array();
        }
        $holdsHover = true === $this->hoverHeldByRest($anchor, $this->projections->sourceSelector($rule['selector']), true);

        return self::control($this->own(array( $anchor ), $rule['value']), $holdsHover);
    }

    /**
     * Records and returns the rest colour a list item whose only content is
     * one link owns as its link colour control; '' when it owns none.
     *
     * Like a paragraph made from a link, the item's text is the link, so a
     * rule that paints it through its own class (`.muted{color:#4b5563}`) is
     * what the control stands for ({@see self::controllableRule()}). A rule
     * for every link in a container around the list (`.footer a`) describes
     * that container, so the item leaves it alone.
     */
    public function claimItemLink(DOMElement $item): string
    {
        $link = null;
        foreach ( $item->childNodes as $child ) {
            if ( $child instanceof DOMElement && null === $link && 'a' === strtolower($child->tagName) ) {
                $link = $child;
            } elseif ( $child instanceof DOMElement || ( XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent) ) ) {
                return '';
            }
        }

        $rule = null === $link ? null : $this->controllableRule($link);
        if ( null === $rule ) {
            return '';
        }
        $compounds = CssSelectorMatcher::parse($this->projections->sourceSelector($rule['selector']))['compounds'] ?? array();
        if ( array() === $compounds || self::isBareLinkCompound($compounds[ count($compounds) - 1 ]) ) {
            return '';
        }

        return $this->own(array( $link ), $rule['value']);
    }

    /**
     * Records and returns the link control of a heading or paragraph for the
     * links in its text (`.card .title a{color:#333}`), as the value of
     * `style.elements.link`; empty when it owns none.
     *
     * Every link must take the same colour from a rule the control can stand
     * for, and that rule must select plain links inside this text. A rule for
     * all links, for a container around the text, or for a link's own class
     * describes the theme, that container or that link.
     *
     * @return array<string, mixed>
     */
    public function claimTextLinks(DOMElement $text): array
    {
        $links = array();
        $value = null;
        $holdsHover = false;
        foreach ( $text->getElementsByTagName('a') as $anchor ) {
            $rule = $this->controllableRule($anchor);
            if ( null === $rule || ( null !== $value && $rule['value'] !== $value ) ) {
                return array();
            }
            $selector = $this->projections->sourceSelector($rule['selector']);
            if ( ! $this->selectsWithinText($selector, $anchor, $text) ) {
                return array();
            }
            $hover = $this->hoverHeldByRest($anchor, $selector);
            if ( null === $hover ) {
                return array();
            }
            $holdsHover = $holdsHover || $hover;
            $value = $rule['value'];
            $links[] = $anchor;
        }

        return self::control(null === $value ? '' : $this->own($links, $value), $holdsHover);
    }

    /** @return array<string, mixed> The value of `style.elements.link` for a colour; empty without one. */
    private static function control(string $color, bool $holdsHover): array
    {
        if ( '' === $color ) {
            return array();
        }
        $control = array( 'color' => array( 'text' => $color ) );

        return $holdsHover ? $control + array( ':hover' => $control ) : $control;
    }

    /** Whether core/navigation renders the link, itself or as part of one of its items. */
    private function isMenuLink(DOMElement $anchor): bool
    {
        if ( $this->projections->isNavigationSourcePath($anchor->getNodePath() ?? '', AuthorSelectorProjectionState::NAVIGATION_ANCHOR) ) {
            return true;
        }
        for ( $node = $anchor->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $this->projections->isNavigationSourcePath($node->getNodePath() ?? '', AuthorSelectorProjectionState::NAVIGATION_ITEM) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether the arm selects a plain link through the text block or an element inside it. */
    private function selectsWithinText(string $selector, DOMElement $anchor, DOMElement $text): bool
    {
        $parsed = CssSelectorMatcher::parse($selector);
        $compounds = $parsed['compounds'] ?? array();
        $span = $parsed['rightmost_compound_span'] ?? null;
        if ( ! ( $parsed['supported'] ?? false ) || 2 > count($compounds) || ! is_array($span)
            || ! self::isBareLinkCompound($compounds[ count($compounds) - 1 ]) ) {
            return false;
        }
        $holder = CssSelectorMatcher::parse(rtrim(substr($selector, 0, (int) $span['start']), " \t\r\n\f>"));
        if ( ! ( $holder['supported'] ?? false ) ) {
            return false;
        }
        for ( $ancestor = $anchor->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( CssSelectorMatcher::matches($ancestor, $holder)['matches'] ) {
                return true;
            }
            if ( $ancestor->isSameNode($text) ) {
                break;
            }
        }

        return false;
    }

    /**
     * Whether the resting rule `$selector` also keeps its colour on hover over
     * a hover rule (`a:hover`) that could outrank the control: the control then
     * has to name the hover colour too. Null when the control cannot say what
     * the link's states show; with `$hoverOnly`, its other states do not count.
     */
    private function hoverHeldByRest(DOMElement $anchor, string $selector, bool $hoverOnly = false): ?bool
    {
        $rest = array_values(CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse($selector)));
        $held = false;
        $tied = false;
        $replaced = false;
        foreach ( $this->styles->conditionalStyle()->stateAndPseudoElementDeclarations($anchor) as $key => $declarations ) {
            $color = (string) ( $declarations['color'] ?? '' );
            $rule = (array) json_decode((string) $key, true);
            // Three parts name a generated box (`::before`), not a state.
            if ( '' === $color || CssValueInspector::isImportant($color) || 2 !== count($rule) ) {
                continue;
            }
            $state = $this->projections->sourceSelector((string) $rule[0]);
            $rank = array_values(CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse($state)));
            if ( $rank < self::LINK_CONTROL_SPECIFICITY ) {
                continue;
            }
            $isHover = str_ends_with($state, ':hover');
            if ( $hoverOnly && ! $isHover ) {
                continue;
            }
            if ( array() !== $rule[1] || ! $isHover ) {
                return null;
            }
            $replaced = $replaced || $rank > $rest;
            $tied = $tied || $rank === $rest;
            $held = $held || $rank < $rest;
        }
        // A stronger hover rule decides the hover colour and still outranks the resting control.
        if ( $replaced ) {
            return false;
        }

        return $tied ? null : $held;
    }

    /**
     * The rule whose colour a link control can stand for: the link's winning
     * colour at every screen width, with no inline or `!important` colour, and
     * with no other rule that paints the link and could outrank the control's
     * `.wp-elements-* a:where(...)` selector once the winner yields.
     *
     * @return array<string, mixed>|null
     */
    private function controllableRule(DOMElement $anchor): ?array
    {
        $path = $anchor->getNodePath() ?? '';
        if ( '' === $path || $this->projections->isButtonPresentationPath($path) || isset(SourceDeclarations::inline($anchor)['color']) ) {
            return null;
        }
        $rules = $this->styles->conditionalStyle()->declaringRules($anchor, 'color');
        if ( array() === $rules ) {
            return null;
        }
        $winner = array_pop($rules);
        if ( $winner['important'] || array() !== $winner['queries'] ) {
            return null;
        }
        foreach ( $rules as $rule ) {
            $parsed = CssSelectorMatcher::parse($this->projections->sourceSelector($rule['selector']));
            if ( array() !== $rule['queries'] || ! ($parsed['supported'] ?? false)
                || array_values(CssSelectorMatcher::specificityCounts($parsed)) >= self::LINK_CONTROL_SPECIFICITY ) {
                return null;
            }
        }

        return $winner;
    }

    /** @param non-empty-list<DOMElement> $links */
    private function own(array $links, string $value): string
    {
        $color = $this->blockColor($value, $links[0]);
        if ( '' !== $color ) {
            foreach ( $links as $anchor ) {
                $this->projections->recordContainerOwnedLinkColor($anchor->getNodePath() ?? '', $value);
            }
        }

        return $color;
    }

    /**
     * The parsed container compound of an arm shaped `<container> a`: one
     * descendant combinator, and a subject that is the bare `a` type.
     *
     * @return array<string, mixed>|null
     */
    private static function containerCompound(string $selector): ?array
    {
        $parsed = CssSelectorMatcher::parse($selector);
        $compounds = $parsed['compounds'] ?? array();
        if ( ! ($parsed['supported'] ?? false) || 2 !== count($compounds) || array( ' ' ) !== ($parsed['combinators'] ?? null)
            || null !== ($parsed['pseudo_state_suffix_span'] ?? null) || ! self::isBareLinkCompound($compounds[1]) ) {
            return null;
        }
        $span = $parsed['rightmost_compound_span'] ?? null;
        if ( ! is_array($span) ) {
            return null;
        }
        $container = CssSelectorMatcher::parse(trim(substr($selector, 0, (int) $span['start'])));

        return ($container['supported'] ?? false) && 1 === count($container['compounds'] ?? array()) ? $container : null;
    }

    /** @param array<string, mixed> $compound */
    private static function isBareLinkCompound(array $compound): bool
    {
        return 'a' === ($compound['type'] ?? null)
            && array() === ($compound['classes'] ?? array())
            && array() === ($compound['ids'] ?? array())
            && array() === ($compound['attributes'] ?? array())
            && array() === ($compound['not'] ?? array())
            && array() === ($compound['any'] ?? array())
            && null === ($compound['nth_child'] ?? null)
            && ! ($compound['first_child'] ?? false)
            && ! ($compound['last_child'] ?? false)
            && ! ($compound['root'] ?? false);
    }

    /** The declared colour as a block colour value, resolved at the link's scope. */
    private function blockColor(string $value, DOMElement $anchor): string
    {
        $mapped = $this->styles->styleAttributeMapper()->map(
            array( 'color' => $value ),
            fn (string $declared): string => $this->styles->customProperties->resolve($declared, $anchor)
        );
        $preset = (string) ($mapped['attrs']['textColor'] ?? '');
        if ( '' !== $preset ) {
            return 'var:preset|color|' . $preset;
        }

        // Core prints the control through safecss_filter_attr(), which drops
        // rgb(), hsl() and the other colour functions: the link would lose its
        // colour. Without an equal hex the author rule keeps painting it.
        $color = $this->styles->customProperties->resolve((string) ($mapped['style']['color']['text'] ?? ''), $anchor);

        return str_contains($color, '(') && ! str_starts_with(strtolower($color), 'var(') ? (CssColor::hex($color) ?? '') : $color;
    }
}
