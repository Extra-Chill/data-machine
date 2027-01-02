<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * The front end applies some resting state that the block editor's own edit
 * components never render, so the editor canvas paints content the visitor
 * never sees:
 *  - a block whose source element is `hidden` keeps that attribute in
 *    `metadata.blocksEngineRuntimeAttributes`, applied by a render filter;
 *  - a captured dialog Group renders as a closed native `<dialog>`, or as a
 *    dropdown bound to its triggers that the dialog stylesheet hides until
 *    opened; a panel that rested by its own authored CSS is hidden only
 *    while one of its triggers renders (the view script marks it so);
 *  - core/image renders its link without the saved anchor class
 *    (`linkClass`), so author rules keyed on that class miss the image, and
 *    writes an inline `height:auto` the saved image does not carry, which
 *    overrides the author's image height;
 *  - a captured device document group keeps its document gate
 *    ({@see DeviceDocumentGroups}) in the same runtime metadata, and every
 *    rule scoped to that document names the gate;
 *  - a menu item that links to the served page renders `aria-current` on its
 *    link. Core's editor marks no item, but it knows the page being edited, so
 *    the item that links there gets the attribute. A template or a menu edited
 *    on its own has no page, and marks none;
 *  - a core/button disabled at rest renders `disabled` on its control, but
 *    the editor's control is a rich-text box `:disabled` never matches, so it
 *    carries DISABLED_ATTRIBUTE and the stylesheets match either.
 *
 * The editor module restates that resting state on the editor's block
 * elements. A hidden block shows again while it or a descendant is selected,
 * so its content stays editable from the List View.
 */
final class EditorRestingStateRuntime
{
    /** Markers in saved markup that make the module apply. */
    public const MARKERS = array('blocksEngineRuntimeAttributes', 'blocksEngineDialog', '<!-- wp:image');

    /** Markers of a menu item, which needs the module where a stylesheet paints the current one. */
    public const MENU_ITEM_MARKERS = array('<!-- wp:navigation-link', '<!-- wp:navigation-submenu');

    /** On the editor's rich-text control of a button that renders disabled. */
    private const DISABLED_ATTRIBUTE = 'data-blocks-engine-disabled';

    /**
     * `:disabled` arms also match the editor's stand-in for a disabled
     * button, at the same specificity, where the markup has such a button.
     *
     * @param list<array<string,mixed>> $assets
     * @return list<array<string,mixed>>
     */
    public static function withDisabledButtons(array $assets, string $markup): array
    {
        $editor = 1 === preg_match('/"blocksEngineRuntimeAttributes":\{[^{}]*"disabled":/', $markup);
        $lowered = str_contains($markup, 'blocks-engine-lowered-disabled-');
        if (!$editor && !$lowered) return $assets;
        // Reduced-mode controls can publish as links without a destination;
        // their runtime disabled attribute does not match the native pseudo.
        $standIns = ($editor ? ',[' . self::DISABLED_ATTRIBUTE . '],:where(a.wp-block-button__link)[disabled]' : '')
            . ($lowered ? ',[class*="blocks-engine-lowered-disabled-"]' : '');
        $transformer = new CssStylesheetTransformer();
        foreach ($assets as $index => $asset) {
            $css = $asset['content'] ?? null;
            if ('css' !== ($asset['kind'] ?? null) || !is_string($css) || isset($asset['payload_reference']) || false === stripos($css, ':disabled')) continue;
            $matched = $transformer->transformStyleRules($css, static fn(string $selector, string $body): string => (string) preg_replace('/(?<!\\\\):disabled(?![\w-])/i', ':is(:disabled' . $standIns . ')', $selector) . '{' . $body . '}');
            if ($matched !== $css) $assets[$index] = CompiledAssets::withRewrittenTextContent($asset, $matched);
        }
        return $assets;
    }

    public static function source(bool $fragmentEntries = false): string
    {
        return "add_action( 'enqueue_block_editor_assets', static function (): void { wp_add_inline_script( 'wp-block-editor', " . var_export(self::script($fragmentEntries), true) . ", 'after' ); } );";
    }

    public static function script(bool $fragmentEntries = false): string
    {
        return strtr(<<<'JS'
( function( hooks, element, data, compose ) {
    if ( ! hooks || ! element || ! data || ! compose ) return;
    var createElement = element.createElement;
    function hiddenAtRest( attributes ) {
        var metadata = attributes && attributes.metadata || {};
        var runtime = metadata.blocksEngineRuntimeAttributes;
        var dialog = metadata.blocksEngineDialog;
        if ( runtime && 'string' === typeof runtime.hidden ) return true;
        if ( ! dialog ) return false;
        var shell = dialog.attributes || {};
        if ( 'open' in shell ) return false;
        if ( 'dialog' === dialog.tagName && ! dialog.adopt ) return true;
        return 'dropdown' === shell[ 'data-blocks-engine-presentation' ] && !! shell[ 'data-blocks-engine-triggers' ] && 'authored' !== shell[ 'data-blocks-engine-resting' ];
    }
    // A closed dropdown at its authored rest names the triggers whose
    // rendering hides it, as the front end's view script does.
    function authoredTriggers( attributes ) {
        var dialog = attributes && attributes.metadata && attributes.metadata.blocksEngineDialog;
        var shell = dialog && dialog.attributes || {};
        if ( ! dialog || 'dialog' === dialog.tagName || 'open' in shell || 'dropdown' !== shell[ 'data-blocks-engine-presentation' ] || 'authored' !== shell[ 'data-blocks-engine-resting' ] ) return '';
        return String( shell[ 'data-blocks-engine-triggers' ] || '' ).split( /\s+/ ).filter( Boolean ).join( ' ' );
    }
    // The control a trigger block renders is measured, as on the front end.
    // In the editor a button block's wrapper lays out as `display: contents`
    // around its rich-text control, so a contents box is rendered when one
    // of its children is.
    function rendered( node ) {
        var style = node.ownerDocument.defaultView.getComputedStyle( node );
        if ( 'none' === style.display || 'hidden' === style.visibility ) return false;
        if ( 'contents' === style.display ) return Array.prototype.some.call( node.children, rendered );
        var rect = node.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0;
    }
    function triggerRendered( trigger ) {
        return rendered( trigger.matches( 'button,a,[role="button"]' ) ? trigger : trigger.querySelector( 'button,a,[role="button"]' ) || trigger );
    }
    function deviceGate( attributes ) {
        var runtime = attributes && attributes.metadata && attributes.metadata.blocksEngineRuntimeAttributes || {};
        var gate = {};
        __DEVICE_GATE__.forEach( function( name ) { if ( 'string' === typeof runtime[ name ] ) gate[ name ] = runtime[ name ]; } );
        return gate;
    }
    // A menu item names the page it links to by address, as the served page's
    // own current state does.
    function linksToPage( url, page ) {
        if ( ! url || ! page || -1 !== url.indexOf( '#' ) ) return false;
        try {
            var target = new URL( url, page );
            var own = new URL( page );
            var path = function( value ) { return decodeURIComponent( value.pathname ).replace( /\/+$/, '' ); };
            return target.origin === own.origin && ! target.search && ! own.search && path( target ) === path( own );
        } catch ( error ) {
            return false;
        }
    }
    function blockElement( clientId ) {
        var id = 'block-' + clientId;
        var found = document.getElementById( id );
        document.querySelectorAll( 'iframe[name="editor-canvas"]' ).forEach( function( frame ) {
            if ( ! found && frame.contentDocument ) found = frame.contentDocument.getElementById( id );
        } );
        return found;
    }
    hooks.addFilter( 'editor.BlockListBlock', 'blocks-engine/editor-resting-state', compose.createHigherOrderComponent( function( BlockListBlock ) {
        return function( props ) {
            var attributes = props.attributes || {};
            // The editor wrapper of a trigger block carries its client id,
            // not its saved anchor: find trigger blocks by anchor.
            var triggers = authoredTriggers( attributes );
            var triggerBlocks = data.useSelect( function( select ) {
                if ( ! triggers ) return '';
                var store = select( 'core/block-editor' );
                var ids = triggers.split( ' ' );
                return store.getClientIdsWithDescendants().filter( function( id ) { var saved = store.getBlockAttributes( id ); return !! saved && ids.indexOf( saved.anchor ) > -1; } ).join( ' ' );
            }, [ triggers ] );
            var triggerState = element.useState( false );
            element.useEffect( function() {
                if ( ! triggers ) return;
                var node = blockElement( props.clientId );
                var doc = node ? node.ownerDocument : document;
                var view = doc.defaultView;
                var controls = function() {
                    return ( triggerBlocks ? triggerBlocks.split( ' ' ).map( function( id ) { return doc.getElementById( 'block-' + id ); } ) : [] )
                        .concat( triggers.split( ' ' ).map( function( id ) { return doc.getElementById( id ); } ) )
                        .filter( Boolean );
                };
                var settle = function() { triggerState[ 1 ]( controls().some( triggerRendered ) ); };
                settle();
                view.addEventListener( 'resize', settle );
                var watcher = view.ResizeObserver ? new view.ResizeObserver( settle ) : null;
                if ( watcher ) controls().forEach( function( control ) { watcher.observe( control ); } );
                return function() { view.removeEventListener( 'resize', settle ); if ( watcher ) watcher.disconnect(); };
            }, [ triggers, triggerBlocks, props.clientId ] );
            var hidden = hiddenAtRest( attributes ) || ( !! triggers && triggerState[ 0 ] );
            var editing = data.useSelect( function( select ) {
                var store = select( 'core/block-editor' );
                return hidden && ( store.isBlockSelected( props.clientId ) || store.hasSelectedInnerBlock( props.clientId, true ) );
            }, [ hidden, props.clientId ] );
            var image = 'core/image' === props.name;
            var linkClasses = image && attributes.href ? String( attributes.linkClass || '' ).split( /\s+/ ).filter( Boolean ) : [];
            var autoHeight = image && ( undefined === attributes.height || null === attributes.height || '' === attributes.height );
            // A link given to the button makes it usable, as on the front end.
            var runtime = attributes.metadata && attributes.metadata.blocksEngineRuntimeAttributes || {};
            var disabled = 'core/button' === props.name && 'string' === typeof runtime.disabled && ! attributes.url;
            var menuUrl = 'core/navigation-link' === props.name || 'core/navigation-submenu' === props.name ? String( attributes.url || '' ) : '';
            var current = data.useSelect( function( select ) {
                var editor = menuUrl ? select( 'core/editor' ) : null;
                if ( ! editor || ! editor.getCurrentPostAttribute || 0 === String( editor.getCurrentPostType() || 'wp_' ).indexOf( 'wp_' ) ) return false;
                return linksToPage( menuUrl, editor.getCurrentPostAttribute( 'link' ) );
            }, [ menuUrl ] )__FRAGMENT_ENTRY__;
            element.useEffect( function() {
                if ( ! linkClasses.length && ! autoHeight && ! disabled && ! current ) return;
                var node = blockElement( props.clientId );
                if ( ! node ) return;
                var apply = function() {
                    var link = linkClasses.length ? node.querySelector( 'a[href]' ) : null;
                    if ( link ) linkClasses.forEach( function( name ) { if ( ! link.classList.contains( name ) ) link.classList.add( name ); } );
                    var item = current ? node.querySelector( ':scope>.wp-block-navigation-item__content' ) : null;
                    if ( item && ! item.hasAttribute( 'aria-current' ) ) item.setAttribute( 'aria-current', 'page' );
                    var img = autoHeight ? node.querySelector( 'img' ) : null;
                    if ( img && 'auto' === img.style.height ) img.style.removeProperty( 'height' );
                    var control = disabled ? node.querySelector( '.wp-block-button__link' ) : null;
                    if ( control && ! control.hasAttribute( '__DISABLED__' ) ) control.setAttribute( '__DISABLED__', '' );
                    // Its label stays editable under an authored `pointer-events: none`.
                    if ( control && 'auto' !== control.style.pointerEvents ) control.style.setProperty( 'pointer-events', 'auto', 'important' );
                };
                apply();
                var observer = new node.ownerDocument.defaultView.MutationObserver( apply );
                observer.observe( node, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'style' ] } );
                return function() {
                    observer.disconnect();
                    var item = current ? node.querySelector( ':scope>.wp-block-navigation-item__content[aria-current]' ) : null;
                    if ( item ) item.removeAttribute( 'aria-current' );
                    var control = disabled ? node.querySelector( '[__DISABLED__]' ) : null;
                    if ( ! control ) return;
                    control.removeAttribute( '__DISABLED__' );
                    control.style.removeProperty( 'pointer-events' );
                };
            } );
            var gate = deviceGate( attributes );
            var resting = hidden && ! editing;
            if ( ! resting && ! Object.keys( gate ).length ) return createElement( BlockListBlock, props );
            return createElement( BlockListBlock, Object.assign( {}, props, { wrapperProps: Object.assign( {}, props.wrapperProps, gate, resting ? { hidden: true } : {} ) } ) );
        };
    }, 'withBlocksEngineRestingState' ) );
} )( window.wp && window.wp.hooks, window.wp && window.wp.element, window.wp && window.wp.data, window.wp && window.wp.compose );
JS, array(
            '__DEVICE_GATE__' => (string) json_encode(DeviceDocumentGroups::GATE_ATTRIBUTES),
            '__DISABLED__' => self::DISABLED_ATTRIBUTE,
            '__FRAGMENT_ENTRY__' => $fragmentEntries ? ' || ( !! menuUrl && attributes.metadata && true === attributes.metadata.blocksEngineCurrentFragmentEntry )' : '',
        ));
    }
}
