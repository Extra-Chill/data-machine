<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificity;
use DOMElement;

/**
 * Menu link rules that depend on the position or state of an item around the
 * link (`.nav li:last-child a`, `.dropdown:hover>a`). A menu's plain link rules
 * address Core's links by their place, with a weight above Core's defaults;
 * these follow them there, so that source weight and order still decide, and
 * keep the position or state live.
 */
final class NavigationLinkItemRules
{
    private const POSITION = '/:(?:(?:first|last|only)-(?:child|of-type)|nth-(?:last-)?(?:child|of-type)\([^()]*\))/i';

    /** Hop limit for a rule whose names fit the menu in many ways. */
    private const PLACEMENTS = 16;

    /**
     * @param list<DOMElement> $links The links the rule matches at rest.
     * @return list<string> Empty when a link or a name of the rule has no such place.
     */
    public static function arms(string $selector, array $links, AuthorStylesheetProjectionContext $context, string $sourceWeight): array
    {
        $tokens = CssSelectorTokenizer::tokenize($selector);
        $last = count($tokens['compounds']) - 1;
        if ( ! $tokens['supported'] || $last < 1 || array() === $links || 1 === preg_match(self::POSITION, $tokens['compounds'][$last]) ) return array();
        $shim = $context->authorStyles->classSpecificityShim();
        $states = self::states($tokens['compounds'][$last]);
        $paths = array_fill_keys(array_map(static fn (DOMElement $link): string => $context->pathOf($link), $links), true);
        $arms = array();
        foreach ( $links as $link ) {
            if ( ! self::isMenuLink($link, $context) ) return array();
            $target = $context->selectorProjections->navigationSubject($context->authorStyles->sourcePath($link));
            // A dropdown's own link has no address; its plain rules reach it
            // from the menu's root, one class above their source weight.
            $weight = '' === $target ? array( 0, 1, 0 ) : CssSpecificity::of(':root ' . $target);
            $target = '' === $target ? self::neighbourTarget($link, $context) : $target;
            if ( null === $weight || '' === $shim || 1 !== preg_match('/\.wp-block-navigation\.blocks-engine-navigation-instance-[a-f0-9]+-\d+/', $target, $menu) ) return array();
            foreach ( self::placements($link, $last - 1, $tokens, $context) as $conditions ) {
                if ( null === $conditions ) return array();
                if ( array() === $conditions ) continue;
                $address = '';
                for ( $item = $link->parentNode; $item instanceof DOMElement; $item = $item->parentNode ) {
                    if ( ! self::isItem($item, $context) ) continue;
                    $condition = $conditions[$context->pathOf($item)] ?? '';
                    $place = 1 === preg_match(self::POSITION, $condition) || ( '' === $address && self::reachesEverySibling($item, $link, $paths, $context) ) ? '' : self::position($item, $context);
                    $address = '>.wp-block-navigation-item' . $place . $condition . ( '' === $address ? '' : '>.wp-block-navigation__submenu-container' ) . $address;
                }
                $arms[':where(' . $menu[0] . ' .wp-block-navigation__container' . $address . '>.wp-block-navigation-item__content)'
                    . str_repeat(':not(.' . $shim . ')', $weight[1]) . $sourceWeight . $states] = true;
            }
        }

        return array_keys($arms);
    }

    /** A link Core renders as the content of its own menu item. */
    public static function isMenuLink(DOMElement $element, AuthorStylesheetProjectionContext $context): bool
    {
        return 'a' === strtolower($element->tagName)
            && ( '' !== $context->selectorProjections->navigationSubject($context->authorStyles->sourcePath($element)) || ( $element->parentNode instanceof DOMElement && self::isItem($element->parentNode, $context) ) );
    }

    /** The address of another link of the same menu, or ''. */
    private static function neighbourTarget(DOMElement $link, AuthorStylesheetProjectionContext $context): string
    {
        $level = null;
        for ( $item = $link->parentNode; $item instanceof DOMElement; $item = $item->parentNode ) if ( self::isItem($item, $context) ) $level = $item->parentNode;
        if ( ! $level instanceof DOMElement ) return '';
        foreach ( $level->getElementsByTagName('a') as $neighbour ) {
            $target = $context->selectorProjections->navigationSubject($context->authorStyles->sourcePath($neighbour));
            if ( '' !== $target ) return $target;
        }

        return '';
    }

    /**
     * Every way the rule's names fit the boxes around the link, as the
     * condition each puts on an item. Null for one the address cannot carry.
     *
     * @param array{compounds: list<string>, combinators: list<string>} $tokens
     * @return list<array<string, string>|null>
     */
    private static function placements(DOMElement $element, int $index, array $tokens, AuthorStylesheetProjectionContext $context): array
    {
        if ( $index < 0 ) return array( array() );
        $compound = $tokens['compounds'][$index];
        $resting = preg_replace(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, '', $compound) ?? $compound;
        $sibling = in_array($tokens['combinators'][$index], array( '+', '~' ), true);
        $found = array();
        do {
            $element = $sibling ? $element->previousElementSibling : $element->parentNode;
            if ( ! $element instanceof DOMElement ) break;
            if ( ! $context->sourceStyles->matches($element, '' === $resting ? '*' : $resting) ) continue;
            $states = self::states($compound);
            preg_match_all(self::POSITION, $compound, $positions);
            $condition = implode('', $positions[0]) . $states;
            $isItem = ! $sibling && self::isItem($element, $context);
            foreach ( self::placements($element, $index - 1, $tokens, $context) as $rest ) {
                // A state outside the item has no place in the address, and a
                // position there holds for the menu as it is.
                if ( null === $rest || ( '' !== $states && ! $isItem ) ) $found[] = null;
                else $found[] = '' === $condition || ! $isItem ? $rest : $rest + array( $context->pathOf($element) => $condition );
            }
        } while ( in_array($tokens['combinators'][$index], array( ' ', '~' ), true) && count($found) < self::PLACEMENTS );

        return $found;
    }

    private static function states(string $compound): string
    {
        preg_match_all(AuthorSelectorProjector::STATE_PSEUDO_CLASS_PATTERN, $compound, $states);

        return implode('', $states[0]);
    }

    private static function isItem(DOMElement $element, AuthorStylesheetProjectionContext $context): bool
    {
        return $context->selectorProjections->isNavigationSourcePath($context->pathOf($element), AuthorSelectorProjectionState::NAVIGATION_ITEM);
    }

    private static function position(DOMElement $item, AuthorStylesheetProjectionContext $context): string
    {
        $position = 1;
        for ( $before = $item->previousElementSibling; $before instanceof DOMElement; $before = $before->previousElementSibling ) if ( self::isItem($before, $context) ) ++$position;

        return ':nth-child(' . $position . ')';
    }

    /** @param array<string, true> $paths */
    private static function reachesEverySibling(DOMElement $item, DOMElement $link, array $paths, AuthorStylesheetProjectionContext $context): bool
    {
        $suffix = substr($context->pathOf($link), strlen($context->pathOf($item)));
        for ( $sibling = $item->parentNode?->firstChild; null !== $sibling; $sibling = $sibling->nextSibling ) {
            if ( ! $sibling instanceof DOMElement || ! self::isItem($sibling, $context) ) continue;
            if ( ! isset($paths[$context->pathOf($sibling) . $suffix]) ) return false;
        }

        return true;
    }
}
