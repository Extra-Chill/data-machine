<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/**
 * One comments area for a post whose device copies each hold its place.
 *
 * Core's comment form and comments print fixed ids, which reply links, labels
 * and a submitted comment's address name. So only the first copy renders the
 * area; the others render its empty place, and the area moves to the place
 * the visitor's device shows.
 */
final class CommentAreaRuntime
{
    // With no script the native form stays usable, not a dead launch button.
    private const LAUNCHER = '.' . RenderMetadataVocabulary::COMMENT_LAUNCHER_CLASS;
    public const CSS = self::LAUNCHER . ':not([data-comment-launcher="closed"]) > :not(.wp-block-comments),'
        . self::LAUNCHER . '[data-comment-launcher="closed"] > .wp-block-comments > .wp-block-post-comments-form{display:none!important}';

    /**
     * The editor runs no launcher script. Until the comments are selected it
     * shows what a visitor meets: the button, and comments there are. Core
     * prints a line of its own where there are none.
     */
    public const EDITOR_CSS = ':root .editor-styles-wrapper ' . self::LAUNCHER . '>:is(.wp-block-comments,.wp-block-template-part):not(.is-selected,.has-child-selected) :is(.wp-block-post-comments-form:not(.is-selected),p.wp-block-comment-template){display:none}';

    public static function bootstrap(): string
    {
        return strtr(<<<'PHP'
add_action( 'wp_enqueue_scripts', static function (): void {
    wp_register_style( 'blocks-engine-comment-area', false );
    wp_enqueue_style( 'blocks-engine-comment-area' );
    wp_add_inline_style( 'blocks-engine-comment-area', __STYLE__ );
} );
$blocks_engine_comment_areas = array();
add_filter( 'pre_render_block', static function ( $html, array $block ) use ( &$blocks_engine_comment_areas ) {
    if ( null !== $html || 'core/comments' !== ( $block['blockName'] ?? null ) || ! isset( $block['attrs']['metadata']['__AREA__'] ) ) return $html;
    $post_id = (int) get_the_ID();
    if ( ! isset( $blocks_engine_comment_areas[ $post_id ] ) ) return $html;
    return '' === $blocks_engine_comment_areas[ $post_id ] ? '' : '<div class="wp-block-comments" data-blocks-engine-comment-area="' . $post_id . '"></div>';
}, 10, 2 );
add_filter( 'render_block_core/comments', static function ( string $html, array $block ) use ( &$blocks_engine_comment_areas ): string {
    if ( ! isset( $block['attrs']['metadata']['__AREA__'] ) ) return $html;
    $post_id = (int) get_the_ID();
    $blocks_engine_comment_areas[ $post_id ] = trim( $html );
    $tag = new WP_HTML_Tag_Processor( $html );
    if ( ! $tag->next_tag() ) return $html;
    $tag->set_attribute( 'data-blocks-engine-comment-area', (string) $post_id );
    wp_register_script( 'blocks-engine-comment-area', false, array(), null, true );
    wp_enqueue_script( 'blocks-engine-comment-area' );
    if ( ! wp_scripts()->get_data( 'blocks-engine-comment-area', 'after' ) ) wp_add_inline_script( 'blocks-engine-comment-area', __SCRIPT__ );
    return $tag->get_updated_html();
}, 10, 2 );
PHP, array('__AREA__' => RenderMetadataVocabulary::COMMENT_AREA, '__SCRIPT__' => var_export(self::script(), true), '__STYLE__' => var_export(self::CSS, true)));
    }

    public static function script(): string
    {
        return str_replace('__LAUNCHER__', RenderMetadataVocabulary::COMMENT_LAUNCHER_CLASS, <<<'JS'
( function() {
    var name = 'data-blocks-engine-comment-area';
    var launcher = '.__LAUNCHER__';
    var state = 'data-comment-launcher';
    var opened = new Set();
    function refresh() {
        var hashTarget = location.hash && document.getElementById( location.hash.slice( 1 ) );
        var targetArea = hashTarget && hashTarget.closest( '[' + name + ']' );
        if ( targetArea && hashTarget.closest( '.wp-block-post-comments-form' ) ) opened.add( targetArea.getAttribute( name ) );
        document.querySelectorAll( launcher + ' > [' + name + ']' ).forEach( function( area ) {
            var post = area.getAttribute( name );
            var box = area.parentElement;
            var button = box.querySelector( 'button' );
            if ( ! button || area.contains( button ) ) return;
            var closed = ! opened.has( post ) && area.querySelector( '.wp-block-post-comments-form textarea' );
            box.setAttribute( state, closed ? 'closed' : 'open' );
        } );
    }
    document.addEventListener( 'click', function( event ) {
        if ( ! ( event.target instanceof Element ) ) return;
        var button = event.target.closest( 'button' );
        var box = button && button.closest( launcher );
        var area = box && box.querySelector( ':scope > [' + name + ']' );
        if ( area && ! area.contains( button ) && box.getAttribute( state ) === 'closed' ) {
            var field = area.querySelector( '.wp-block-post-comments-form textarea' );
            if ( ! field ) return;
            event.preventDefault();
            opened.add( area.getAttribute( name ) );
            refresh();
            field.focus();
        } else {
            var reply = event.target.closest( '.comment-reply-link' );
            var comments = reply && reply.closest( '[' + name + ']' );
            if ( comments ) {
                opened.add( comments.getAttribute( name ) );
                refresh();
            }
        }
    }, true );
    function place() {
        var places = Array.from( document.querySelectorAll( '[' + name + ']' ) );
        var target = location.hash && document.getElementById( location.hash.slice( 1 ) );
        var movedTarget = false;
        places.forEach( function( area ) {
            if ( ! area.firstElementChild || area.getClientRects().length ) return;
            var shown = places.find( function( other ) {
                return other !== area && other.getAttribute( name ) === area.getAttribute( name ) && other.getClientRects().length;
            } );
            if ( ! shown ) return;
            while ( area.firstChild ) shown.appendChild( area.firstChild );
            if ( target && shown.contains( target ) ) movedTarget = true;
        } );
        refresh();
        if ( movedTarget ) target.scrollIntoView();
    }
    place();
    window.addEventListener( 'load', place );
    window.addEventListener( 'resize', place );
    window.addEventListener( 'hashchange', refresh );
}() );
JS);
    }
}
