<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * Open a submenu that sits inside its menu on the pages of its own section.
 *
 * Its panel shows by core's own state, so the item starts with core's toggle
 * pressed and the same toggle closes it. Core also closes a submenu once focus
 * leaves its item; inside the menu that would move the entry about to be
 * pressed, so an in-flow submenu closes by its toggle alone, as the source's.
 * Core writes an item's state when it renders the navigation around it, so the
 * item is only marked here and its state set once the navigation is rendered.
 */
final class NavigationInFlowSubmenuRuntime
{
    public static function source(): string
    {
        return <<<'PHP'
add_filter( 'render_block_core/navigation-submenu', static function ( string $content ): string {
    $processor = new WP_HTML_Tag_Processor( $content );
    if ( ! $processor->next_tag( 'LI' ) || ! $processor->has_class( 'current-menu-item' ) ) return $content;
    $below = $processor->has_class( 'blocks-engine-navigation-in-flow-section-below' );
    if ( ! $below && ! $processor->has_class( 'blocks-engine-navigation-in-flow-section' ) ) return $content;
    if ( $below && ! preg_match( '/<ul\b.*\baria-current="page"/s', $content ) ) return $content;
    $processor->add_class( 'blocks-engine-navigation-in-flow-open' );
    return $processor->get_updated_html();
}, 11 );
add_filter( 'render_block_core/navigation', static function ( string $content ): string {
    if ( ! str_contains( $content, 'blocks-engine-navigation-in-flow-submenu' ) ) return $content;
    static $printed = false;
    if ( ! $printed ) {
        $printed = true;
        add_action( 'wp_footer', static function (): void {
            wp_print_inline_script_tag( "document.addEventListener( 'focusout', ( event ) => {
    if ( event.target.closest?.( '.blocks-engine-navigation-in-flow-submenu:not(.is-menu-open *)' ) ) event.stopPropagation();
}, true );" );
        } );
    }
    $processor = new WP_HTML_Tag_Processor( $content );
    while ( $processor->next_tag( array( 'tag_name' => 'LI', 'class_name' => 'blocks-engine-navigation-in-flow-open' ) ) ) {
        $context = $processor->get_attribute( 'data-wp-context' );
        $context = is_string( $context ) ? json_decode( $context, true ) : null;
        if ( ! is_array( $context ) || ! isset( $context['submenuOpenedBy'] ) ) continue;
        $context['submenuOpenedBy']['click'] = true;
        $json = wp_json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP );
        if ( is_string( $json ) ) $processor->set_attribute( 'data-wp-context', $json );
    }
    return $processor->get_updated_html();
} );
PHP;
    }
}
