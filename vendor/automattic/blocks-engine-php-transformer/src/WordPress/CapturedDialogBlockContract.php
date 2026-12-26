<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPress;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\CapturedPresentationAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;

/** Defines the editable companion block used for captured dialogs. */
class CapturedDialogBlockContract
{
    public const LOCAL_NAME = 'captured-dialog';

    /**
     * Ancestor attributes a captured-dialog binding may change: the attribute
     * set the capture records and its disclosure runtime replays (`class`,
     * `style`, `hidden`, `aria-*`, `data-*`). Event handlers and URL-bearing
     * attributes are never recorded, so they are never replayed. Blocks
     * Engine's own `data-blocks-engine-*` namespace is excluded: it carries the
     * native dialog's own state and capture evidence, never a source binding.
     * Shared by the projector, the converter and the view script.
     */
    public const ANCESTOR_ATTRIBUTE_PATTERN = CapturedPresentationAttributes::PATTERN;
    private const MAX_ANCESTOR_ROWS = 8;
    private const MAX_ANCESTOR_ATTRIBUTES = 32;
    private const MAX_ANCESTOR_VALUE_BYTES = 2048;

    /**
     * The replayable rows of a captured ancestor binding. A row keeps its tag
     * and its closed/opened values for the same allowed attributes. A row with
     * any other attribute is dropped; a malformed binding yields no rows.
     *
     * @return array<int, array{tag:string, closed:array<string, string|null>, opened:array<string, string|null>}>
     */
    public static function ancestorState(mixed $bindings): array
    {
        if (! is_array($bindings) || ! array_is_list($bindings) || count($bindings) > self::MAX_ANCESTOR_ROWS) return array();
        $state = array();
        foreach ($bindings as $binding) {
            $tag = is_array($binding) ? strtolower((string) ($binding['tag'] ?? '')) : '';
            if (1 !== preg_match('/^[a-z][a-z0-9-]{0,31}$/', $tag) || ! is_array($binding['closed'] ?? null) || ! is_array($binding['opened'] ?? null)) return array();
            $sides = array();
            foreach (array('closed', 'opened') as $side) {
                if (count($binding[$side]) > self::MAX_ANCESTOR_ATTRIBUTES) continue 2;
                foreach ($binding[$side] as $name => $value) {
                    if (! is_string($name) || 1 !== preg_match('/' . self::ANCESTOR_ATTRIBUTE_PATTERN . '/D', $name) || (null !== $value && ! is_string($value)) || strlen((string) $value) > self::MAX_ANCESTOR_VALUE_BYTES) continue 3;
                    $sides[$side][$name] = $value;
                }
            }
            if (array_keys($sides['closed'] ?? array()) !== array_keys($sides['opened'] ?? array()) || array() === ($sides['closed'] ?? array())) return array();
            $state[] = array('tag' => $tag, 'closed' => $sides['closed'], 'opened' => $sides['opened']);
        }
        return $state;
    }

    /**
     * The closed/opened presentation of a dropdown adopted in place from an
     * existing source panel: the `class` and `style` the panel rests with
     * (authored CSS decides whether it shows while closed) and the ones the
     * source gave it open. Capture-only class tokens are dropped. A malformed
     * state yields no rows.
     *
     * @return array{closed?:array{class:?string, style:?string}, opened?:array{class:?string, style:?string}}
     */
    public static function restingState(mixed $state): array
    {
        if (! is_array($state) || ! is_array($state['closed'] ?? null) || ! is_array($state['opened'] ?? null)) return array();
        $out = array();
        foreach (array('closed', 'opened') as $side) {
            foreach (array('class', 'style') as $name) {
                $value = $state[$side][$name] ?? null;
                if (null !== $value && ! is_string($value)) return array();
                $value = trim((string) $value);
                if (strlen($value) > self::MAX_ANCESTOR_VALUE_BYTES) return array();
                if ('class' === $name) {
                    $value = implode(' ', array_diff(preg_split('/\s+/', $value) ?: array(), array(CaptureEvidence::DROPDOWN_CLASS, CaptureEvidence::DIALOG_CLASS, '')));
                }
                $out[$side][$name] = '' === $value ? null : $value;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function definition(string $blockName): array
    {
        $attributes = array(
            'tagName' => array('type' => 'string', 'default' => 'dialog'),
            'sourceStyle' => array('type' => 'string', 'default' => ''),
            'ancestorUnverified' => array('type' => 'string', 'default' => ''),
            'dialogId' => array('type' => 'string', 'default' => ''),
            'triggerIds' => array('type' => 'array', 'default' => array(), 'items' => array('type' => 'string')),
            'closerIds' => array('type' => 'array', 'default' => array(), 'items' => array('type' => 'string')),
            'ariaLabel' => array('type' => 'string', 'default' => ''),
            'ariaLabelledby' => array('type' => 'string', 'default' => ''),
            'ariaDescribedby' => array('type' => 'string', 'default' => ''),
            'className' => array('type' => 'string', 'default' => ''),
            'presentation' => array('type' => 'string', 'default' => ''),
            'placement' => array('type' => 'string', 'default' => ''),
            'addCloseButton' => array('type' => 'boolean', 'default' => false),
            'gallerySelection' => array('type' => 'array', 'default' => array()),
            'ancestorState' => array('type' => 'array', 'default' => array()),
            'resting' => array('type' => 'string', 'default' => ''),
            'restingState' => array('type' => 'object', 'default' => array()),
        );
        $editor = EditorAsset::load('captured-dialog/index.js');
        $view = <<<'JS'
( function() {
    // Replay the source-proven ancestor changes recorded for this control (for
    // example a header that paints itself only while its menu is open), as the
    // capture's disclosure runtime does.
    var ATTRIBUTE = new RegExp( '__ANCESTOR_ATTRIBUTE_PATTERN__' );
    function tokens( value ) { return ( value || '' ).split( /\s+/ ).filter( Boolean ); }
    // Attributes other than class and style are set to the recorded value, or
    // removed when the recorded value is null.
    function attributeNames( values ) { return Object.keys( values ).filter( function( name ) { return 'class' !== name && 'style' !== name && ATTRIBUTE.test( name ); } ); }
    function replayAttributes( node, to ) { attributeNames( to ).forEach( function( name ) { if ( null === to[ name ] ) node.removeAttribute( name ); else node.setAttribute( name, to[ name ] ); } ); }
    function declarations( value ) {
        var out = {};
        ( value || '' ).split( ';' ).forEach( function( part ) { var at = part.indexOf( ':' ); if ( at > 0 ) out[ part.slice( 0, at ).trim().toLowerCase() ] = part.slice( at + 1 ).trim(); } );
        return out;
    }
    // The ancestor is the nearest one with the recorded tag and closed class
    // tokens, preferring one whose other recorded attributes hold their closed
    // values (block markup can drop an attribute the capture recorded).
    function ancestorFor( trigger, binding ) {
        var wanted = tokens( binding.closed[ 'class' ] ), names = attributeNames( binding.closed ), fallback = null;
        for ( var node = trigger.parentElement; node; node = node.parentElement ) {
            if ( node.tagName.toLowerCase() !== binding.tag || ! wanted.every( function( token ) { return node.classList.contains( token ); } ) ) continue;
            if ( names.every( function( name ) { return node.getAttribute( name ) === binding.closed[ name ]; } ) ) return node;
            fallback = fallback || node;
        }
        return fallback;
    }
    function replay( node, from, to ) {
        if ( 'class' in to ) {
            tokens( from[ 'class' ] ).forEach( function( token ) { if ( tokens( to[ 'class' ] ).indexOf( token ) < 0 ) node.classList.remove( token ); } );
            tokens( to[ 'class' ] ).forEach( function( token ) { node.classList.add( token ); } );
            if ( null === to[ 'class' ] && ! node.classList.length ) node.removeAttribute( 'class' );
        }
        if ( 'style' in to ) {
            var before = declarations( from.style ), after = declarations( to.style );
            Object.keys( before ).forEach( function( name ) { if ( ! ( name in after ) ) node.style.removeProperty( name ); } );
            Object.keys( after ).forEach( function( name ) { var value = after[ name ].replace( /\s*!important$/i, '' ); node.style.setProperty( name, value, value === after[ name ] ? '' : 'important' ); } );
            if ( null === to.style && ! node.style.length ) node.removeAttribute( 'style' );
        }
        replayAttributes( node, to );
    }
    // Block styles can freeze the closed paint inline on the ancestor. Lift
    // only the inline declarations that a rule for a replayed open class sets,
    // so the recorded open state paints, and put them back on close.
    function maskedDeclarations( node, added ) {
        var names = {};
        function walk( rules ) {
            for ( var i = 0; i < rules.length; i++ ) {
                var rule = rules[ i ];
                if ( rule.media && ! window.matchMedia( rule.media.mediaText ).matches ) continue;
                if ( rule.cssRules && ! rule.selectorText ) { walk( rule.cssRules ); continue; }
                if ( ! rule.selectorText || ! rule.style || ! added.some( function( token ) { return rule.selectorText.indexOf( CSS.escape( token ) ) > -1; } ) ) continue;
                try { if ( ! node.matches( rule.selectorText ) ) continue; } catch ( error ) { continue; }
                // Longhands and the serialized shorthands both count: an inline
                // shorthand holding var() keeps its longhands unresolved.
                for ( var j = 0; j < rule.style.length; j++ ) names[ rule.style[ j ] ] = true;
                Object.keys( declarations( rule.style.cssText ) ).forEach( function( name ) { names[ name ] = true; } );
            }
        }
        Array.prototype.forEach.call( document.styleSheets, function( sheet ) { try { walk( sheet.cssRules ); } catch ( error ) {} } );
        var lifted = {};
        Object.keys( names ).forEach( function( name ) {
            if ( '' === node.style.getPropertyValue( name ) ) return;
            lifted[ name ] = [ node.style.getPropertyValue( name ), node.style.getPropertyPriority( name ) ];
            node.style.removeProperty( name );
        } );
        return lifted;
    }
    // Each trigger's ancestors, resolved once. Like the capture runtime on
    // load, every bound ancestor starts with its recorded closed attributes.
    function boundAncestors( dialog, trigger ) {
        var rows;
        try { rows = JSON.parse( dialog.getAttribute( 'data-blocks-engine-ancestor-state' ) || '[]' ); } catch ( error ) { return []; }
        if ( ! Array.isArray( rows ) ) return [];
        function safeSide( side ) {
            return side && typeof side === 'object' && ! Array.isArray( side ) && Object.keys( side ).every( function( name ) {
                return ATTRIBUTE.test( name ) && ! /\s/.test( name ) && ( null === side[ name ] || 'string' === typeof side[ name ] );
            } );
        }
        var bound = rows.filter( function( binding ) {
            return binding && typeof binding.tag === 'string' && safeSide( binding.closed ) && safeSide( binding.opened );
        } ).map( function( binding ) { return { binding: binding, node: ancestorFor( trigger, binding ) }; } ).filter( function( entry ) { return entry.node; } );
        bound.forEach( function( entry ) { replayAttributes( entry.node, entry.binding.closed ); } );
        return bound;
    }
    // Trigger selectors are relative to the authored control, not its block
    // wrapper. Only class deltas belong to this producer contract.
    function boundTrigger( trigger ) {
        var root = control( trigger ), rows;
        try { rows = JSON.parse( root.getAttribute( '__DIALOG_TRIGGER_STATE__' ) || '[]' ); } catch ( error ) { return []; }
        if ( ! Array.isArray( rows ) ) return [];
        return rows.map( function( row ) {
            if ( ! row || ! row.closed || ! row.opened || true !== row.classTokensOnly ) return null;
            var node;
            try { node = row.selector ? root.querySelector( row.selector ) : root; } catch ( error ) { return null; }
            return node ? { node: node, binding: { closed: { 'class': row.closed[ 'class' ] || '' }, opened: { 'class': row.opened[ 'class' ] || '' } } } : null;
        } ).filter( Boolean );
    }
    function applyBindings( dialog, bound ) {
        var applied = [];
        bound.forEach( function( entry ) {
            var node = entry.node, binding = entry.binding;
            replay( node, binding.closed, binding.opened );
            var added = tokens( binding.opened[ 'class' ] ).filter( function( token ) { return tokens( binding.closed[ 'class' ] ).indexOf( token ) < 0; } );
            applied.push( { node: node, binding: binding, lifted: added.length ? maskedDeclarations( node, added ) : {} } );
        } );
        dialog.addEventListener( 'close', function restore() {
            dialog.removeEventListener( 'close', restore );
            applied.forEach( function( entry ) {
                replay( entry.node, entry.binding.opened, entry.binding.closed );
                Object.keys( entry.lifted ).forEach( function( name ) { entry.node.style.setProperty( name, entry.lifted[ name ][ 0 ], entry.lifted[ name ][ 1 ] ); } );
            } );
        } );
    }
    // Read a property's settled value: a replayed class change may still be
    // transitioning, and the panel should take the paint it transitions to.
    function settled( node, property, cssProperty ) {
        var transition = node.getAnimations ? node.getAnimations().find( function( animation ) { return animation.transitionProperty === cssProperty; } ) : null;
        var frames = transition && transition.effect ? transition.effect.getKeyframes() : [];
        var last = frames.length ? frames[ frames.length - 1 ][ property ] : '';
        return last || window.getComputedStyle( node )[ property ];
    }
    // A dropdown with no observed source place drops under the trigger's
    // header. Its paint usually lives on that header, and it joins the
    // trigger's stacking context so the page's own layers stay beneath it.
    function placeDropdown( dialog, trigger ) {
        var host = trigger.closest( 'header,[role="banner"]' ) || trigger;
        var node = trigger;
        var background = '';
        var backdrop = 'none';
        var layer = 'auto';
        while ( node && node.nodeType === 1 ) {
            var paint = settled( node, 'backgroundColor', 'background-color' );
            if ( ! background && paint && 'transparent' !== paint && ! /rgba\(.*,\s*0\)$/.test( paint ) ) { background = paint; backdrop = settled( node, 'backdropFilter', 'backdrop-filter' ) || 'none'; }
            if ( 'auto' === layer && 'auto' !== window.getComputedStyle( node ).zIndex ) layer = window.getComputedStyle( node ).zIndex;
            node = node.parentElement;
        }
        dialog.style.setProperty( '--blocks-engine-dropdown-background', background || window.getComputedStyle( document.body ).backgroundColor );
        dialog.style.setProperty( '--blocks-engine-dropdown-backdrop', backdrop );
        dialog.style.setProperty( '--blocks-engine-dropdown-layer', layer );
        dialog.style.setProperty( '--blocks-engine-dropdown-top', Math.max( 0, Math.round( host.getBoundingClientRect().bottom ) ) + 'px' );
    }
    // The control a person operates: the trigger itself or the native button
    // or link a block wrapper holds.
    function control( trigger ) {
        return trigger.matches( 'button,a,[role="button"]' ) ? trigger : trigger.querySelector( 'button,a,[role="button"]' ) || trigger;
    }
    // A source close control is a native button once converted, so it is
    // recognized by its accessible name as well as the explicit marker. A
    // control the capture bound as its panel's close keeps that binding.
    // The source's own declared close controls (for example a popover's
    // `popovertargetaction="hide"` button) are bound by id, whatever their label.
    function closeControl( target, dialog ) {
        var declared = ( dialog.getAttribute( 'data-blocks-engine-closers' ) || '' ).split( /\s+/ ).map( function( id ) { return id && document.getElementById( id ); } ).filter( Boolean );
        for ( var i = 0; i < declared.length; i++ ) if ( declared[ i ].contains( target ) ) return declared[ i ];
        var control = target.closest && target.closest( '[data-blocks-engine-dialog-close],[__DIALOG_CAPTURE_CLOSE__],button,a,[role="button"]' );
        if ( ! control ) return null;
        if ( control.hasAttribute( 'data-blocks-engine-dialog-close' ) || control.hasAttribute( '__DIALOG_CAPTURE_CLOSE__' ) ) return control;
        var label = ( ( control.getAttribute( 'aria-label' ) || '' ) + ' ' + ( control.getAttribute( 'title' ) || '' ) ).toLowerCase();
        var text = ( control.textContent || '' ).trim().toLowerCase();
        return label.indexOf( 'close' ) > -1 || [ 'close', 'x', '\u00d7' ].indexOf( text ) > -1 ? control : null;
    }
    function mount( dialog ) {
        if ( dialog.dataset.blocksEngineMounted ) return;
        var triggers = ( dialog.getAttribute( 'data-blocks-engine-triggers' ) || '' ).split( /\s+/ ).map( function( id ) { return document.getElementById( id ); } ).filter( Boolean );
        if ( ! triggers.length ) return;
        dialog.dataset.blocksEngineMounted = 'true';
        var bindings = triggers.map( function( trigger ) { return boundAncestors( dialog, trigger ).concat( boundTrigger( trigger ) ); } );
        // The capture observed a dropdown: it opens without making the page
        // inert, its source trigger toggles it, and Escape returns focus to
        // that trigger. Anything else keeps the modal contract.
        var dropdown = 'dropdown' === dialog.getAttribute( 'data-blocks-engine-presentation' );
        var opener = null;
        var returningFocus = false;
        // A dropdown adopted in place from an existing source panel is that
        // panel. Closed, it keeps its resting class and style, so authored
        // CSS decides whether it shows; open, it takes the class and style
        // the source gave it open, as the capture runtime did.
        var resting = JSON.parse( dialog.getAttribute( 'data-blocks-engine-resting-state' ) || 'null' );
        var panel = resting && resting.closed && resting.opened ? dialog : null;
        function isOverflowTrigger( trigger ) { return panel && trigger.matches( 'li' ) && ! trigger.contains( dialog ); }
        // Core navigation repeats the source wrapper classes and anchor on its
        // inner list. Each copy is subject to the same authored closed rule.
        var panels = panel ? [ panel ] : [];
        if ( panel ) {
            var sourceClasses = tokens( resting.closed[ 'class' ] );
            Array.from( panel.querySelectorAll( '*' ) ).forEach( function( node ) {
                var sameAnchor = panel.id && node.id === panel.id;
                if ( sameAnchor || ( sourceClasses.length && sourceClasses.every( function( token ) { return node.classList.contains( token ); } ) ) ) panels.push( node );
                // Keep the source anchor on the outermost rendered element.
                if ( sameAnchor ) node.removeAttribute( 'id' );
            } );
        }
        // The capture runtime left a closed panel to authored CSS only while
        // its trigger was concealed (a desktop nav whose phone toggle is
        // hidden). A rendered trigger kept it hidden until opened, whatever
        // its resting class says: the source may close it on a descendant
        // that was captured open. Trigger visibility follows breakpoints and
        // revealed drawers, so it is observed rather than read once.
        if ( panel ) {
            var rendered = function( trigger ) {
                var node = control( trigger );
                var style = getComputedStyle( node );
                if ( 'none' === style.display || 'hidden' === style.visibility ) return false;
                var rect = node.getBoundingClientRect();
                return rect.width > 0 && rect.height > 0;
            };
            var settle = function() { dialog.toggleAttribute( 'data-blocks-engine-trigger-rendered', triggers.some( rendered ) ); };
            settle();
            window.addEventListener( 'resize', settle );
            if ( window.ResizeObserver ) {
                var watcher = new ResizeObserver( settle );
                triggers.forEach( function( trigger ) { watcher.observe( control( trigger ) ); } );
            }
        }
        function replayPanels( from, to ) { panels.forEach( function( node ) { replay( node, from, to ); } ); }
        function expanded( value ) { if ( dropdown ) triggers.forEach( function( trigger ) { control( trigger ).setAttribute( 'aria-expanded', value ? 'true' : 'false' ); } ); }
        function close() { expanded( false ); if ( dialog.close ) dialog.close(); else { dialog.removeAttribute( 'open' ); dialog.dispatchEvent( new Event( 'close' ) ); } }
        expanded( false );
        dialog.addEventListener( 'close', function() { expanded( false ); if ( panel ) replayPanels( resting.opened, resting.closed ); } );
        if ( dropdown ) document.addEventListener( 'keydown', function( event ) {
            if ( 'Escape' !== event.key || ! dialog.hasAttribute( 'open' ) ) return;
            event.preventDefault();
            close();
            if ( opener ) {
                returningFocus = true;
                control( opener ).focus();
                returningFocus = false;
            }
        } );
        if ( dropdown ) window.addEventListener( 'resize', function() {
            if ( dialog.hasAttribute( 'open' ) && opener && ! control( opener ).getClientRects().length ) close();
        } );
        triggers.forEach( function( trigger ) { control( trigger ).addEventListener( 'keydown', function( event ) {
            if ( event.target !== control( trigger ) || control( trigger ).matches( 'button,a' ) || [ 'Enter', ' ' ].indexOf( event.key ) < 0 ) return;
            event.preventDefault();
            control( trigger ).click();
        } ); } );
        function openDropdown( trigger ) {
            opener = trigger;
            applyBindings( dialog, bindings[ triggers.indexOf( trigger ) ] );
            if ( 'under-header' === dialog.getAttribute( 'data-blocks-engine-placement' ) ) placeDropdown( dialog, trigger );
            if ( panel ) replayPanels( resting.closed, resting.opened );
            if ( dialog.show ) dialog.show(); else dialog.setAttribute( 'open', '' );
            expanded( true );
        }
        // A resting dropdown bound to a list item is an overflow menu. Keep
        // it open while the pointer or keyboard focus is in either surface.
        if ( dropdown && panel ) triggers.forEach( function( trigger ) {
            if ( ! isOverflowTrigger( trigger ) ) return;
            function reveal() { if ( ! returningFocus && ! dialog.hasAttribute( 'open' ) ) openDropdown( trigger ); }
            function dismiss() {
                if ( opener === trigger && dialog.hasAttribute( 'open' ) && ! trigger.matches( ':hover,:focus-within' ) && ! dialog.matches( ':hover,:focus-within' ) ) close();
            }
            trigger.addEventListener( 'mouseenter', reveal );
            trigger.addEventListener( 'focusin', reveal );
            [ trigger, dialog ].forEach( function( node ) {
                node.addEventListener( 'mouseleave', function() { setTimeout( dismiss, 0 ); } );
                node.addEventListener( 'focusout', function() { setTimeout( dismiss, 0 ); } );
            } );
        } );
        var selection = JSON.parse( dialog.getAttribute( 'data-blocks-engine-gallery-selection' ) || '[]' );
        triggers.forEach( function( trigger ) { trigger.addEventListener( 'click', function( event ) {
            var binding = selection.find( function( item ) { return item.triggerId === trigger.id; } );
            var index;
            if ( binding ) {
                if ( ! event.target.closest( 'img' ) ) return;
                var root = trigger.closest( '.blocks-engine-authored-carousel' );
                var track = root && root.querySelector( '.blocks-engine-authored-carousel__track' );
                if ( ! track ) return;
                var source = Array.from( track.children ).findIndex( function( slide ) { return slide.contains( event.target ); } );
                index = binding.indices[ source ];
                if ( ! Number.isInteger( index ) ) return;
            }
            event.preventDefault();
            if ( dropdown ) {
                if ( ! dialog.hasAttribute( 'open' ) ) openDropdown( trigger );
                else if ( ! isOverflowTrigger( trigger ) ) close();
                return;
            }
            if ( ! dialog.open ) applyBindings( dialog, bindings[ triggers.indexOf( trigger ) ] );
            if ( dialog.showModal ) dialog.showModal(); else dialog.setAttribute( 'open', '' );
            if ( binding ) {
                var carousel = dialog.querySelector( '.blocks-engine-authored-carousel' );
                if ( carousel ) carousel.dispatchEvent( new CustomEvent( 'blocks-engine-carousel-select', { detail: { index: index } } ) );
            }
        } ); } );
        // A source close control inside the panel still closes it. Outside
        // clicks are not given a meaning the capture did not observe.
        dialog.addEventListener( 'click', function( event ) { if ( ( ! dropdown && event.target === dialog ) || closeControl( event.target, dialog ) ) close(); } );
    }
    function mountAll() { document.querySelectorAll( 'dialog[data-blocks-engine-triggers],[data-blocks-engine-presentation="dropdown"][data-blocks-engine-triggers]' ).forEach( mount ); }
    if ( 'loading' === document.readyState ) document.addEventListener( 'DOMContentLoaded', mountAll ); else mountAll();
} )();
JS;

        // A closed native dialog is out of layout. Author display utilities
        // (`.grid`, `.flex`) on the dialog would otherwise override the user
        // agent's `dialog:not([open]){display:none}` and render it permanently.
        // A captured menu panel carries the source's own classes, but not the
        // wrapper that painted it. Replace the user agent's white, centred,
        // black-on-white box with a full-width panel under the header. The
        // rules have no specificity, so the source classes still win.
        // A dropdown kept at its observed source place flows there like the
        // source panel did: only the user agent's dialog box is reset.
        // A dropdown adopted in place from an existing source panel is that
        // panel. One that rested without `hidden` stays out of the
        // closed rule: the panel's own resting class and authored CSS decide
        // where it shows while closed (a desktop nav whose phone toggle
        // opens it, or a class-hidden menu that shows only once opened).
        // That holds only while its triggers are concealed: the view script
        // marks the panel while one renders, and a marked panel rests hidden.
        // A modal whose source panel positions itself keeps the source's own
        // placement: the user agent's box geometry (padding, border, auto
        // margins, insets and size caps) is reset under its rules. Canvas
        // paint stays as the backdrop for panel layers that paint over it.
        $style = 'dialog[data-blocks-engine-triggers]:not([open]){display:none!important}'
            . ':not(dialog)[data-blocks-engine-presentation="dropdown"][data-blocks-engine-triggers]:not([open]):not([data-blocks-engine-resting="authored"]){display:none!important}'
            . ':not(dialog)[data-blocks-engine-presentation="dropdown"][data-blocks-engine-triggers][data-blocks-engine-trigger-rendered]:not([open]){display:none!important}'
            . '[data-blocks-engine-resting]:not([open]) > .captured-dialog-open-content,[data-blocks-engine-resting][open] > .captured-dialog-closed-content{display:none!important}'
            . '[data-blocks-engine-resting] > :is(.captured-dialog-open-content,.captured-dialog-closed-content){display:contents}'
            . ':where(dialog[data-blocks-engine-presentation="dropdown"][data-blocks-engine-placement="under-header"]){position:fixed;top:var(--blocks-engine-dropdown-top,0px);left:0;box-sizing:border-box;width:100%;max-width:none;max-height:calc(100vh - var(--blocks-engine-dropdown-top,0px));margin:0;overflow-y:auto;z-index:var(--blocks-engine-dropdown-layer,auto);background-color:var(--blocks-engine-dropdown-background,Canvas);-webkit-backdrop-filter:var(--blocks-engine-dropdown-backdrop,none);backdrop-filter:var(--blocks-engine-dropdown-backdrop,none);color:inherit}'
            . ':where(dialog[data-blocks-engine-presentation="dropdown"][data-blocks-engine-placement="in-place"]){position:static;inset:auto;width:auto;height:auto;max-width:none;max-height:none;margin:0;padding:0;border-width:0;background-color:transparent;color:inherit;overflow:visible}'
            . ':where(dialog:not([data-blocks-engine-presentation])[data-blocks-engine-placement="source"]){inset:auto;max-width:none;max-height:none;margin:0;padding:0;border-width:0}';

        return array(
            'name' => self::LOCAL_NAME,
            'block_json' => array(
                'apiVersion' => 3,
                'name' => $blockName,
                'title' => 'Dialog',
                'category' => 'widgets',
                'description' => 'Editable dialog content opened by a page control.',
                'editorScript' => 'file:./index.js',
                'viewScript' => 'file:./view.js',
                'style' => 'file:./style.css',
                'attributes' => $attributes,
                'supports' => array('html' => false, 'customClassName' => false),
            ),
            'assets' => array(
                'style.css' => $style,
                'index.js' => EditorScript::bind($editor, $blockName, $attributes, array(
                    '__DIALOG_ANCESTOR_UNVERIFIED__' => CaptureEvidence::DIALOG_ANCESTOR_UNVERIFIED,
                )),
            ),
            'view_js' => str_replace(array('__ANCESTOR_ATTRIBUTE_PATTERN__', '__DIALOG_TRIGGER_STATE__', '__DIALOG_CAPTURE_CLOSE__'), array(self::ANCESTOR_ATTRIBUTE_PATTERN, CaptureEvidence::DIALOG_TRIGGER_STATE, CaptureEvidence::DIALOG_CLOSE), $view),
            'script_dependencies' => array('index.js' => array('wp-blocks', 'wp-block-editor', 'wp-element', 'wp-data')),
        );
    }
}
