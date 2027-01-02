<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * Selects a shared header or footer when its content is clicked while a page
 * or a template is edited.
 *
 * The transport's box lets clicks through to the page and relies on the blocks
 * inside it to take them
 * ({@see ThemeBootstrap::EDITOR_SHELL_TRANSPORT_INTERACTION_CSS}). Until the
 * part is selected, Core makes those blocks `inert`, so a click misses them too
 * and selects whatever lies beneath. This takes `inert` off the part's
 * outermost blocks, and the tabindex that would keep the focus on them, so the
 * click moves the focus to the part, which selects it. The content further
 * inside takes no clicks until then, as under Core's `inert`. Where Core marks
 * nothing inert, nothing changes.
 */
final class EditorShellTransportRuntime
{
    /** Keeps the first click off the content of a block that gave up `inert`. */
    public const CSS = ':root .blocks-engine-shell-transport:not(.is-selected,.has-child-selected)>[data-blocks-engine-part-surface] *{pointer-events:none!important}';

    public static function source(): string
    {
        return "add_action( 'enqueue_block_editor_assets', static function (): void { wp_add_inline_script( 'wp-block-editor', " . var_export(self::script(), true) . ", 'after' ); } );";
    }

    public static function script(): string
    {
        return <<<'JS'
( function( hooks, element, compose ) {
    if ( ! hooks || ! element || ! compose ) return;
    function blockElement( clientId ) {
        var id = 'block-' + clientId;
        var found = document.getElementById( id );
        document.querySelectorAll( 'iframe[name="editor-canvas"]' ).forEach( function( frame ) {
            if ( ! found && frame.contentDocument ) found = frame.contentDocument.getElementById( id );
        } );
        return found;
    }
    hooks.addFilter( 'editor.BlockListBlock', 'blocks-engine/editor-shell-transport', compose.createHigherOrderComponent( function( BlockListBlock ) {
        return function( props ) {
            element.useEffect( function() {
                var part = 'core/template-part' === props.name ? blockElement( props.clientId ) : null;
                if ( ! part || ! part.classList.contains( 'blocks-engine-shell-transport' ) ) return;
                var apply = function() {
                    part.querySelectorAll( ':scope>[data-block][inert]' ).forEach( function( block ) {
                        block.setAttribute( 'data-blocks-engine-part-surface', '' );
                        block.removeAttribute( 'inert' );
                        block.removeAttribute( 'tabindex' );
                    } );
                };
                apply();
                // The part's blocks load after it, and Core marks them again
                // when the part is no longer selected.
                var observer = new part.ownerDocument.defaultView.MutationObserver( apply );
                observer.observe( part, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'inert' ] } );
                return function() { observer.disconnect(); };
            } );
            return element.createElement( BlockListBlock, props );
        };
    }, 'withBlocksEngineShellTransport' ) );
} )( window.wp && window.wp.hooks, window.wp && window.wp.element, window.wp && window.wp.compose );
JS;
    }
}
