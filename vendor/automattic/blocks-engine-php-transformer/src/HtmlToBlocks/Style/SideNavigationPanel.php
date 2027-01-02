<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationDiscovery;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use DOMElement;

/**
 * The full-height sheet a captured menu panel opens at one side of the screen,
 * over a scrim that dims the page.
 */
final class SideNavigationPanel
{
    private const FULL_HEIGHT = array( '100%', '100vh', '100dvh', '100svh', '100lvh' );

    /**
     * @param string $scrim The colour over the rest of the page, or ''.
     * @param array{align: string, css: callable(string): string}|null $close The close button in the sheet's flow, above the links.
     */
    private function __construct(
        private readonly string $side,
        private readonly string $scrim,
        private readonly string $width,
        private readonly string $maxWidth,
        private readonly string $padding,
        private readonly string $gap,
        private readonly string $itemPadding,
        private readonly ?array $close
    ) {
    }

    public static function resolve(HtmlTransformerSession $session, StyleResolver $styles, NavigationOpenerPresentation $presentation, DOMElement $panel): ?self
    {
        $boxes = NavigationDiscovery::menuPanelBoxes($panel);
        $sheet = null;
        $side = $scrim = '';
        foreach ( $boxes as $index => $drawn ) {
            $box = OffsetNavigationPanel::box($styles, $drawn['box'], array(), array( 'position', 'inset', 'inset-inline-start', 'inset-inline-end', 'top', 'right', 'bottom', 'left', 'width', 'height' ));
            $side = self::side($box, $styles->isRightToLeft($drawn['box']));
            if ( '' !== $side ) {
                $sheet = $index;
                break;
            }
            foreach ( array( $drawn['box'], ...$drawn['layers'] ) as $layer ) {
                $scrim = self::paint($styles, $layer) ?: $scrim;
            }
        }
        if ( null === $sheet ) {
            return null;
        }

        $width = $maxWidth = '';
        $padding = array( 'padding:0!important' );
        foreach ( array_slice($boxes, $sheet) as $drawn ) {
            $size = OffsetNavigationPanel::box($styles, $drawn['box'], array(), array( 'width', 'max-width' ));
            $width = '' === $width && ! in_array(strtolower($size['width'] ?? 'auto'), array( 'auto', '100%' ), true) ? $size['width'] : $width;
            $maxWidth = '' === $maxWidth && ! in_array(strtolower($size['max-width'] ?? 'none'), array( 'none', '100%' ), true) ? $size['max-width'] : $maxWidth;
            $padding = self::within($padding, $session, $styles, $drawn['box']);
        }
        $list = $boxes[count($boxes) - 1]['box'];
        $gaps = OffsetNavigationPanel::box($styles, $list, array(), array( 'gap', 'row-gap' ));
        $item = null;
        $close = null;
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( ! NavigationDiscovery::isMenuPanelChrome($child) ) {
                $item = $child;
                break;
            }
            $button = 'button' === strtolower($child->tagName) ? $child : $child->getElementsByTagName('button')->item(0);
            if ( $button instanceof DOMElement ) {
                $close = self::closeButton($styles, $presentation, $child, $button);
            }
        }

        return new self(
            $side,
            $scrim,
            '' === $width ? 'max-content' : $width,
            '' === $maxWidth ? '100%' : $maxWidth,
            $padding[0],
            $gaps['row-gap'] ?? ( preg_split('/\s+/', $gaps['gap'] ?? '') ?: array( '' ) )[0] ?: '0px',
            null === $item || 'a' === strtolower($item->tagName) ? '' : self::within(array( 'padding:0!important' ), $session, $styles, $item)[0],
            $close
        );
    }

    /** The open sheet, on Core's dialog inside its overlay. */
    public function css(string $open, string $paint): string
    {
        $dialog = $open . ' .wp-block-navigation__responsive-dialog';
        $close = $open . ' .wp-block-navigation__responsive-container-close';
        $list = $open . ' .wp-block-navigation__responsive-container-content .wp-block-navigation__container';

        return $open . '{background:' . ( $this->scrim ?: 'transparent' ) . '!important;padding:0!important}'
            . $dialog . '{box-sizing:border-box!important;position:fixed!important;inset:var(--wp-admin--admin-bar--height,0px) auto 0!important;' . $this->side . ':0!important;display:flex!important;flex-direction:column!important;gap:' . $this->gap . '!important;'
            . 'width:' . $this->width . '!important;max-width:' . $this->maxWidth . '!important;margin:0!important;' . $this->padding . ';overflow:auto!important;background:' . $paint . '!important}'
            . $open . ' .wp-block-navigation__responsive-container-content{padding:0!important;align-items:stretch!important}'
            . $list . '{display:flex!important;flex-direction:column!important;align-items:stretch!important;width:100%!important;gap:' . $this->gap . '!important;margin:0!important;padding:0!important}'
            . ( '' === $this->itemPadding ? '' : $list . '>.wp-block-navigation-item{' . $this->itemPadding . '}' )
            . ( null === $this->close ? '' : $close . '{position:static!important;flex:none!important;align-self:' . $this->close['align'] . '!important}' . ( $this->close['css'] )($close) );
    }

    /**
     * The one side a full-height box out of the page's flow is pinned to, or ''.
     *
     * @param array<string, string> $box
     */
    private static function side(array $box, bool $rightToLeft): string
    {
        $box += array( $rightToLeft ? 'right' : 'left' => $box['inset-inline-start'] ?? 'auto', $rightToLeft ? 'left' : 'right' => $box['inset-inline-end'] ?? 'auto' );
        $pinned = static fn (string $side): bool => in_array($box[$side] ?? 'auto', array( '0', '0px' ), true);
        if ( ! in_array(strtolower($box['position'] ?? ''), array( 'absolute', 'fixed' ), true) || ! $pinned('top') || $pinned('left') === $pinned('right')
            || ( ! $pinned('bottom') && ! in_array(strtolower($box['height'] ?? ''), self::FULL_HEIGHT, true) )
            || in_array(strtolower($box['width'] ?? ''), array( '100%', '100vw' ), true) ) {
            return '';
        }

        return $pinned('left') ? 'left' : 'right';
    }

    private static function paint(StyleResolver $styles, DOMElement $element): string
    {
        $box = OffsetNavigationPanel::box($styles, $element, array(), array( 'background', 'background-color' ));
        $value = $box['background-color'] ?? $box['background'] ?? '';

        return CssValueInspector::isTransparentColor($value) || null === CssColor::parse($value) ? '' : $value;
    }

    /**
     * @param list<string> $padding
     * @return list<string>
     */
    private static function within(array $padding, HtmlTransformerSession $session, StyleResolver $styles, DOMElement $box): array
    {
        return NavigationListPadding::within($padding, $session, $styles, $box, $styles->isRightToLeft($box), false);
    }

    /** @return array{align: string, css: callable(string): string}|null Null for a button placed over the sheet, or without its own artwork. */
    private static function closeButton(StyleResolver $styles, NavigationOpenerPresentation $presentation, DOMElement $row, DOMElement $button): ?array
    {
        $source = $presentation->source($button);
        $layout = OffsetNavigationPanel::box($styles, $row, array(), array( 'position', 'justify-content', 'text-align', 'align-self' ));
        if ( null === $source || in_array(strtolower($layout['position'] ?? ''), array( 'absolute', 'fixed' ), true) ) {
            return null;
        }
        $justify = strtolower($row->isSameNode($button) ? ( $layout['align-self'] ?? '' ) : ( $layout['justify-content'] ?? $layout['text-align'] ?? '' ));

        return array(
            'align' => match ( $justify ) {
                'flex-end', 'end', 'right' => 'flex-end',
                'center' => 'center',
                default => 'flex-start',
            },
            'css' => static fn (string $close): string => $close . '{border:0!important;background:transparent!important;padding:1px 6px!important}'
                . $presentation->css($close, $source['button'], $button)
                . $close . ' svg{width:' . $source['icon']['']['width'] . '!important;height:' . $source['icon']['']['height'] . '!important}',
        );
    }
}
