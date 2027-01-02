<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use DOMElement;

/**
 * A menu whose toggle sits among its links collapses link by link: the source
 * hides some of them and may leave others, such as a call to action, in the
 * bar. Core hides the whole list instead. Below the boundary this keeps the
 * remaining links beside Core's open button, and shows the hidden ones in the
 * open overlay, where the source rule that hides them would still reach them.
 */
final class NavigationRestingItems
{
    public const ITEM_CLASS = 'blocks-engine-navigation-resting-item';

    public function __construct(private readonly StyleResolver $styleResolver)
    {
    }

    /**
     * Which links stay in the bar while the menu is closed, or null when the
     * source does not hide links of this row one by one.
     *
     * @param list<DOMElement> $anchors
     * @return list<bool>|null
     */
    public function resolve(DOMElement $navigation, DOMElement $toggle, array $anchors): ?array
    {
        if ( ! $navigation->isSameNode($toggle->parentNode) ) {
            return null;
        }
        $resting = array_map(fn (DOMElement $anchor): bool => 'none' !== $this->collapsedDisplay($anchor), $anchors);

        return in_array(false, $resting, true) && 'none' !== $this->collapsedDisplay($navigation) ? $resting : null;
    }

    /** @param string $below The widest collapsed viewport, as a CSS length. */
    public static function css(string $marker, string $below, bool $hasResting): string
    {
        $host = '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . str_repeat($marker . '.', 2) . $marker;
        $container = $host . ' .wp-block-navigation__responsive-container';
        $hidden = ' .wp-block-navigation-item:not(.' . self::ITEM_CLASS . ')';
        $css = $container . '.is-menu-open .wp-block-navigation__container>' . ltrim($hidden) . '{display:list-item!important}'
            . $container . '.is-menu-open .wp-block-navigation__container>' . ltrim($hidden) . '>.wp-block-navigation-item__content{display:block!important}';
        if ( $hasResting ) {
            $closed = $container . ':not(.is-menu-open)';
            $css .= $closed . ',' . $closed . ' :is(.wp-block-navigation__responsive-close,.wp-block-navigation__responsive-dialog,.wp-block-navigation__responsive-container-content){display:contents!important}'
                . $closed . ' .wp-block-navigation__responsive-container-close,' . $closed . $hidden . '{display:none!important}'
                // Core prints its open button before the list.
                . $host . '>.wp-block-navigation__responsive-container-open{order:1!important}';
        }

        return '@media(max-width:' . $below . '){' . $css . '}';
    }

    private function collapsedDisplay(DOMElement $element): string
    {
        $value = $this->styleResolver->authorViewport->collapsed($element, array( 'display' ))['display'] ?? '';

        return CssValueInspector::comparable($this->styleResolver->customProperties->resolveAtViewport($value, $element, StyleResolver::MOBILE_REFERENCE_WIDTH));
    }
}
