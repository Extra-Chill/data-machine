<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

/** Replays captured scroll-driven class and style differences. */
final class ScrollStateScript
{
    public static function viewScript(): string
    {
        return <<<'JS'
( function() {
    function parseConfig( element ) {
        try { return JSON.parse( element.getAttribute( 'data-blocks-engine-scroll-state-config' ) || '{}' ); } catch ( error ) { return null; }
    }
    function applyState( element, config, stuck ) {
        ( config.addClasses || [] ).forEach( function( name ) { element.classList.toggle( name, stuck ); } );
        ( config.removeClasses || [] ).forEach( function( name ) { element.classList.toggle( name, ! stuck ); } );
        ( config.styleTargets || [] ).forEach( function( target ) {
            var selector = target.selector || '';
            var node = ( ':scope' === selector || '' === selector ) ? element : element.querySelector( selector );
            if ( ! node ) return;
            Object.keys( target.properties || {} ).forEach( function( property ) {
                var value = target.properties[ property ];
                if ( value ) node.style.setProperty( property, stuck ? value.scrolled : value.rest );
            } );
        } );
    }
    function mount( element ) {
        if ( element.dataset.blocksEngineScrollStateMounted ) return;
        var config = parseConfig( element );
        if ( ! config ) return;
        element.dataset.blocksEngineScrollStateMounted = 'true';
        var threshold = Number( config.thresholdPx ) || 0;
        var ticking = false;
        // A control can leave again by itself some time after it appeared,
        // however the page scrolls meanwhile. The next scroll brings it back.
        var hideAfter = Number( config.hideAfterMs ) || 0;
        var hiding = 0;
        function rest() {
            window.clearTimeout( hiding );
            hiding = 0;
            applyState( element, config, false );
        }
        function update() {
            ticking = false;
            var stuck = window.scrollY > threshold;
            if ( ! stuck ) {
                rest();
                return;
            }
            applyState( element, config, stuck );
            if ( hideAfter > 0 && ! hiding ) hiding = window.setTimeout( rest, hideAfter );
        }
        window.addEventListener( 'scroll', function() {
            // Only restoration needs to bypass the rendering clock. Keep the
            // captured scrolled pose frame-scheduled as before; replaying it
            // earlier can override other scroll-driven presentation.
            if ( window.scrollY <= threshold ) {
                rest();
                return;
            }
            if ( ticking ) return;
            ticking = true;
            window.requestAnimationFrame( update );
        }, { passive: true } );
        if ( 'scroll-top' === config.activate ) element.addEventListener( 'click', function( event ) {
            event.preventDefault();
            window.scrollTo( { top: 0, behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' } );
        } );
        update();
    }
    function mountAll() {
        document.querySelectorAll( '[data-blocks-engine-scroll-state="true"]' ).forEach( mount );
    }
    if ( 'loading' === document.readyState ) document.addEventListener( 'DOMContentLoaded', mountAll ); else mountAll();
} )();
JS;
    }
}
