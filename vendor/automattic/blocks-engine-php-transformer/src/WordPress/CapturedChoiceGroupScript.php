<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

use Automattic\BlocksEngine\PhpTransformer\Contract\CapturedPresentationAttributes;

/** Captured selection behavior shared by core Groups and companion blocks. */
final class CapturedChoiceGroupScript
{
    public static function viewScript(): string
    {
        return str_replace('__ATTRIBUTE_PATTERN__', CapturedPresentationAttributes::CHOICE_PATTERN, <<<'JS'
( function() {
    var attribute = /__ATTRIBUTE_PATTERN__/;
    function config( element ) {
        try { return JSON.parse( element.getAttribute( 'data-blocks-engine-choice-config' ) || '{}' ); } catch ( error ) { return null; }
    }
    function choices( element ) {
        return Array.prototype.slice.call( element.querySelectorAll( 'button,[role="radio"],[role="option"],[role="tab"],input[type="radio"],input[type="checkbox"]' ) );
    }
    function applyBindings( element, state ) {
        ( state.bindings || [] ).forEach( function( binding ) {
            var choice = choices( element )[ binding.choiceIndex ];
            if ( ! choice ) return;
            ( binding.nodes || [] ).forEach( function( nodeBinding ) {
                var node = choice;
                ( nodeBinding.path || [] ).forEach( function( childIndex ) {
                    var children = Array.prototype.filter.call( node.children || [], function() { return true; } );
                    node = children[ childIndex ] || null;
                } );
                var attributes = nodeBinding.attributes;
                if ( ! node || ! attributes || typeof attributes !== 'object' || Array.isArray( attributes ) ) return;
                Object.keys( attributes ).forEach( function( name ) {
                    var value = attributes[ name ];
                    if ( ! attribute.test( name ) || ( value !== null && typeof value !== 'string' ) ) return;
                    if ( value === null ) node.removeAttribute( name );
                    else node.setAttribute( name, value );
                } );
            } );
        } );
    }
    function setSelection( element, state, data ) {
        var nodes = choices( element );
        nodes.forEach( function( node, index ) {
            node.setAttribute( 'data-blocks-engine-choice-index', String( index ) );
            if ( ! state ) return;
            node.setAttribute( 'data-blocks-engine-choice-active', index === state.selectedIndex ? 'true' : 'false' );
            if ( node.getAttribute( 'aria-pressed' ) !== null ) node.setAttribute( 'aria-pressed', index === state.selectedIndex ? 'true' : 'false' );
        } );
        if ( ! state ) {
            element.removeAttribute( 'data-blocks-engine-choice-selection' );
            element.removeAttribute( 'data-blocks-engine-choice-selected-index' );
            return;
        }
        element.setAttribute( 'data-blocks-engine-choice-selected-index', String( state.selectedIndex ) );
        var choice = ( data.choices || [] )[ state.selectedIndex ] || {};
        element.setAttribute( 'data-blocks-engine-choice-selection', JSON.stringify( { observed_choice_key: choice.observed_choice_key || ( 'choice-' + state.selectedIndex ), source_value: Object.prototype.hasOwnProperty.call( choice, 'source_value' ) ? choice.source_value : null, selected_index: state.selectedIndex } ) );
    }
    function mount( element ) {
        if ( element.dataset.blocksEngineChoiceMounted ) return;
        var data = config( element );
        if ( ! data || ! Array.isArray( data.states ) || ! data.states.length ) return;
        element.dataset.blocksEngineChoiceMounted = 'true';
        var states = {};
        data.states.forEach( function( state ) { states[ String( state.selectedIndex ) ] = state; } );
        var current = null;
        function apply( index, focus ) {
            var state = states[ String( index ) ];
            if ( ! state ) return;
            applyBindings( element, state );
            // Bindings set attributes (default state); the captured selection
            // owns each native checkable's current state.
            choices( element ).forEach( function( node, index ) {
                if ( node instanceof HTMLInputElement && ( node.type === 'checkbox' || node.type === 'radio' )
                    && Array.isArray( state.selected ) && typeof state.selected[ index ] === 'boolean' ) node.checked = state.selected[ index ];
            } );
            current = state;
            setSelection( element, state, data );
            if ( focus ) {
                var node = choices( element )[ index ];
                if ( node && node.focus ) node.focus();
            }
        }
        setSelection( element, current, data );
        element.addEventListener( 'click', function( event ) {
            var node = event.target && event.target.closest ? event.target.closest( '[data-blocks-engine-choice-index]' ) : null;
            if ( node && element.contains( node ) ) {
                var index = Number( node.getAttribute( 'data-blocks-engine-choice-index' ) );
                if ( Number.isInteger( index ) ) apply( index, false );
            }
        } );
        element.addEventListener( 'keydown', function( event ) {
            var node = event.target && event.target.closest ? event.target.closest( '[data-blocks-engine-choice-index]' ) : null;
            if ( ! node || ! element.contains( node ) ) return;
            var index = Number( node.getAttribute( 'data-blocks-engine-choice-index' ) );
            var count = choices( element ).length;
            if ( ! Number.isInteger( index ) || ! count ) return;
            var next = index;
            if ( event.key === 'ArrowRight' || event.key === 'ArrowDown' ) next = ( index + 1 ) % count;
            else if ( event.key === 'ArrowLeft' || event.key === 'ArrowUp' ) next = ( index - 1 + count ) % count;
            else if ( event.key === 'Home' ) next = 0;
            else if ( event.key === 'End' ) next = count - 1;
            else return;
            event.preventDefault();
            apply( next, true );
        } );
    }
    function mountAll() { document.querySelectorAll( '[data-blocks-engine-choice-group="true"]' ).forEach( mount ); }
    if ( 'loading' === document.readyState ) document.addEventListener( 'DOMContentLoaded', mountAll ); else mountAll();
} )();
JS);
    }
}
