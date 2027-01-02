<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * Let each submenu of a marked navigation open and close inside the overlay.
 *
 * Core reports every submenu as open while its default overlay is open, unless
 * the navigation's interactivity context says the overlay is a custom one.
 * It also closes a submenu once focus leaves it; inside the overlay that would
 * move the next toggle away from under the tap that is about to open it.
 */
final class NavigationOverlaySubmenuRuntime
{
    public const MARKER = 'blocks-engine-navigation-overlay-submenu-toggles';

    public static function source(): string
    {
        return <<<'PHP'
add_filter( 'render_block_core/navigation', static function ( string $content ): string {
    $processor = new WP_HTML_Tag_Processor( $content );
    if ( ! $processor->next_tag( array( 'tag_name' => 'NAV', 'class_name' => 'blocks-engine-navigation-overlay-submenu-toggles' ) ) ) return $content;
    $context = $processor->get_attribute( 'data-wp-context' );
    $context = is_string( $context ) ? json_decode( $context, true ) : null;
    if ( ! is_array( $context ) || ! isset( $context['overlayOpenedBy'] ) ) return $content;
    $context['hasCustomOverlay'] = true;
    $json = wp_json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP );
    if ( ! is_string( $json ) ) return $content;
    $processor->set_attribute( 'data-wp-context', $json );
    static $printed = false;
    if ( ! $printed ) {
        $printed = true;
        add_action( 'wp_footer', static function (): void {
            wp_print_inline_script_tag( "document.addEventListener( 'focusout', ( event ) => {
    const overlay = event.target.closest?.( '.blocks-engine-navigation-overlay-submenu-toggles .is-menu-open' );
    if ( overlay && event.relatedTarget && overlay.contains( event.relatedTarget ) ) event.stopPropagation();
}, true );" );
        } );
    }
    return $processor->get_updated_html();
} );
PHP;
    }
}
