<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

/**
 * Front-end copy contract shared by the generated copy-to-clipboard block and
 * a core button whose metadata names a copy payload: a control marked
 * `data-blocks-engine-copy="true"` copies `data-blocks-engine-copy-text` and
 * announces `data-blocks-engine-copy-announcement` in its live region.
 * Generated action buttons can also copy the current address, print, or play media.
 */
final class CopyToClipboardScript
{
    /** Keep clipboard status out of layout and dormant audio controls off the page. */
    public const STATUS_CSS = '.blocks-engine-copy-to-clipboard__status{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}'
        . ':where(button[data-blocks-engine-action-icon-only]){display:inline-flex;align-items:center;justify-content:center}'
        . '.be-captured-media-audio-no-controls:not(.be-captured-media-playing) > audio{display:none!important}';

    public static function viewScript(): string
    {
        return <<<'JS'
( function() {
    function announce( button, message ) {
        var status = button.querySelector( '.blocks-engine-copy-to-clipboard__status' );
        if ( status ) {
            status.textContent = message;
        }
    }
    function copyText( text ) {
        if ( navigator.clipboard && navigator.clipboard.writeText ) {
            return navigator.clipboard.writeText( text );
        }
        return new Promise( function( resolve, reject ) {
            var input = document.createElement( 'textarea' );
            input.value = text;
            input.setAttribute( 'readonly', '' );
            input.style.position = 'fixed';
            input.style.left = '-9999px';
            document.body.appendChild( input );
            input.select();
            try {
                document.execCommand( 'copy' ) ? resolve() : reject( new Error( 'copy failed' ) );
            } catch ( error ) {
                reject( error );
            }
            document.body.removeChild( input );
        } );
    }
    function isShown( node ) {
        return node.getClientRects().length && window.getComputedStyle( node ).visibility === 'visible';
    }
    function hideOverlay( node ) {
        node.style.setProperty( 'display', 'none', 'important' );
    }
    function playMedia( button ) {
        var token = button.getAttribute( 'data-blocks-engine-action-media' );
        if ( ! token || ! /^[0-9a-f]+$/.test( token ) || ! isShown( button ) ) {
            return;
        }
        var targets = 'be-captured-media-target-' + token;
        var covers = 'be-captured-media-cover-' + token;
        var media, carrier, player;
        // Start in the button's own player. A hidden device copy must never
        // win just because it occurs first in the document. Check the block
        // wrapper because a control-less audio element has no box of its own.
        for ( var scope = button.parentElement; scope && ! media; scope = scope.parentElement ) {
            Array.from( scope.getElementsByClassName( targets ) ).filter( isShown ).some( function( target ) {
                var candidate = target.matches( 'video,audio' ) ? target : target.querySelector( 'video,audio' );
                if ( ! candidate || ( ! target.classList.contains( 'be-captured-media-audio-no-controls' ) && ! isShown( candidate ) ) ) {
                    return false;
                }
                media = candidate;
                carrier = target;
                player = scope;
                return true;
            } );
        }
        if ( ! media ) {
            return;
        }
        var overlays = Array.from( player.getElementsByClassName( covers ) ).filter( function( cover ) {
            return ! cover.contains( media ) && ( cover.contains( button ) || isShown( cover ) );
        } );
        media.muted = false;
        if ( media.volume === 0 ) {
            media.volume = 1;
        }
        if ( media.localName === 'video' ) {
            media.playsInline = true;
        }
        // Call play synchronously in the click's user activation. Leave the
        // overlay available for retry if the browser cannot start the media.
        Promise.resolve( media.play() ).then( function() {
            overlays.forEach( hideOverlay );
            hideOverlay( button );
            if ( carrier.classList.contains( 'be-captured-media-audio-no-controls' ) ) {
                carrier.classList.add( 'be-captured-media-playing' );
            }
            media.controls = true;
            if ( ! media.hasAttribute( 'tabindex' ) ) {
                media.tabIndex = 0;
            }
            media.focus();
        }, function() {} );
    }
    function mount( button ) {
        if ( button.dataset.blocksEngineCopyMounted ) {
            return;
        }
        button.dataset.blocksEngineCopyMounted = 'true';
        button.addEventListener( 'click', function( event ) {
            event.preventDefault();
            var action = button.getAttribute( 'data-blocks-engine-button-action' );
            if ( 'print' === action ) {
                window.print();
                return;
            }
            if ( 'play-media' === action ) {
                playMedia( button );
                return;
            }
            var text = 'copy-page-address' === action ? window.location.href : ( button.getAttribute( 'data-blocks-engine-copy-text' ) || '' );
            var announcement = button.getAttribute( 'data-blocks-engine-copy-announcement' ) || 'Copied';
            copyText( text ).then( function() {
                announce( button, announcement );
                window.setTimeout( function() { announce( button, '' ); }, 2000 );
            } );
        } );
    }
    function mountAll() {
        document.querySelectorAll( '[data-blocks-engine-copy="true"],button[data-blocks-engine-button-action="print"],button[data-blocks-engine-button-action="play-media"]' ).forEach( mount );
    }
    if ( 'loading' === document.readyState ) {
        document.addEventListener( 'DOMContentLoaded', mountAll );
    } else {
        mountAll();
    }
} )();
JS;
    }
}
