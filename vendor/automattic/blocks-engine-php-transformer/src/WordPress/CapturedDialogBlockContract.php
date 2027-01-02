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
     * source gave it open. Capture-only class tokens are dropped. `modal` is
     * kept when the capture observed a modal rather than a dropdown. A
     * malformed state yields no rows.
     *
     * @return array{closed?:array{class:?string, style:?string}, opened?:array{class:?string, style:?string}, modal?:true}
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
        if (true === ($state['modal'] ?? null)) $out['modal'] = true;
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
    // The text the trigger showed while its panel was open. The block root or
    // the authored control carries it. Only the observed closed text is
    // swapped, so a label edited since stays as written.
    function boundLabel( trigger ) {
        var root = control( trigger ), label;
        try { label = JSON.parse( trigger.getAttribute( '__DIALOG_TRIGGER_LABEL__' ) || root.getAttribute( '__DIALOG_TRIGGER_LABEL__' ) ); } catch ( error ) { return []; }
        if ( ! label || 'string' !== typeof label.closed || 'string' !== typeof label.opened ) return [];
        var walker = document.createTreeWalker( root, NodeFilter.SHOW_TEXT );
        while ( walker.nextNode() ) if ( walker.currentNode.nodeValue.replace( /\s+/g, ' ' ).trim() === label.closed ) return [ { text: walker.currentNode, closed: walker.currentNode.nodeValue, opened: label.opened } ];
        return [];
    }
    function applyBindings( dialog, bound ) {
        var applied = [];
        bound.forEach( function( entry ) {
            if ( entry.text ) { entry.text.nodeValue = entry.opened; return; }
            var node = entry.node, binding = entry.binding;
            replay( node, binding.closed, binding.opened );
            var added = tokens( binding.opened[ 'class' ] ).filter( function( token ) { return tokens( binding.closed[ 'class' ] ).indexOf( token ) < 0; } );
            applied.push( { node: node, binding: binding, lifted: added.length ? maskedDeclarations( node, added ) : {} } );
        } );
        function restore() {
            dialog.removeEventListener( 'close', restore );
            bound.forEach( function( entry ) { if ( entry.text ) entry.text.nodeValue = entry.closed; } );
            applied.forEach( function( entry ) {
                replay( entry.node, entry.binding.opened, entry.binding.closed );
                Object.keys( entry.lifted ).forEach( function( name ) { entry.node.style.setProperty( name, entry.lifted[ name ][ 0 ], entry.lifted[ name ][ 1 ] ); } );
            } );
        }
        dialog.addEventListener( 'close', restore );
        return restore;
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
    // The panel's own place was observed beside one card. Opened from another
    // card, it moves by the distance between the two controls.
    function placeRepeated( dialog, trigger, triggers ) {
        var from = control( triggers.find( shown ) || trigger ).getBoundingClientRect();
        var to = control( trigger ).getBoundingClientRect();
        dialog.style.translate = Math.round( to.left - from.left ) + 'px ' + Math.round( to.top - from.top ) + 'px';
    }
    // Source script placed the panel against its trigger. The inline position it
    // left holds only for the layout it was captured in, so the open panel moves
    // to the same offset from this trigger, kept inside the page's width.
    function placeAnchored( dialog, trigger, anchor ) {
        var box = [ dialog ].concat( Array.from( dialog.querySelectorAll( '*' ) ) ).find( function( node ) { return [ 'absolute', 'fixed' ].indexOf( window.getComputedStyle( node ).position ) > -1; } );
        if ( ! box ) return;
        box.style.translate = '';
        var at = box.getBoundingClientRect(), to = surface( trigger ).getBoundingClientRect();
        var left = Math.max( 0, Math.min( to.left + anchor[ 0 ], document.documentElement.clientWidth - at.width ) );
        box.style.translate = Math.round( left - at.left ) + 'px ' + Math.round( to.top + anchor[ 1 ] - at.top ) + 'px';
        // The source can hold its open panel outside a card that hides its
        // overflow. A fixed panel is not cut there; it follows the page's scroll.
        if ( 'fixed' === box.style.position || ! isCut( box ) ) return;
        box.style.width = at.width + 'px';
        box.style.position = 'fixed';
        placeAnchored( dialog, trigger, anchor );
    }
    function isCut( box ) {
        var at = box.getBoundingClientRect();
        for ( var node = box.parentElement; node && node !== document.body; node = node.parentElement ) {
            var edge = node.getBoundingClientRect();
            if ( 'visible' !== getComputedStyle( node ).overflowY && ( at.top < edge.top || at.bottom > edge.bottom || at.left < edge.left || at.right > edge.right ) ) return true;
        }
        return false;
    }
    // The control a person operates: the trigger itself or the native button
    // or link a block wrapper holds.
    function control( trigger ) {
        return trigger.matches( 'button,a,[role="button"]' ) ? trigger : trigger.querySelector( 'button,a,[role="button"]' ) || trigger;
    }
    // Where the trigger is on the page. A list item can hold a link that only
    // another device shows; what it shows here is then the item itself.
    function surface( trigger ) {
        var node = control( trigger );
        return ! node.getClientRects().length && trigger.offsetWidth && trigger.offsetHeight ? trigger : node;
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
    // A modal that names its source fragment opens for it: on arrival, when
    // the hash changes, and from a same-page link no trigger binds. It rests
    // hidden, so the browser has nothing to scroll to. If another rendered
    // element holds the id, the fragment is an ordinary jump to that element.
    var modals = [];
    function rendered( node ) {
        var style = getComputedStyle( node );
        if ( 'none' === style.display || 'hidden' === style.visibility ) return false;
        var rect = node.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0;
    }
    function openFragment( hash ) {
        var name = hash.slice( 1 );
        try { name = decodeURIComponent( name ); } catch ( error ) {}
        if ( ! name ) return false;
        var named = modals.filter( function( modal ) { return modal.name === name; } );
        if ( ! named.length || named.some( function( modal ) { return modal.dialog.hasAttribute( 'open' ); } ) ) return false;
        var target = document.getElementById( name );
        if ( target && rendered( target ) ) return false;
        // Device documents each hold a copy: open the one whose trigger shows.
        var modal = named.find( function( item ) { return item.triggers.some( shown ); } ) || named[ 0 ];
        modal.open( modal.triggers.find( shown ) || modal.triggers[ 0 ] );
        return true;
    }
    function shown( trigger ) { return rendered( control( trigger ) ); }
    // A plain activation of a link to a place in this page, outside the panel.
    // The panel would cover that place, so following the link dismisses it, as
    // core/navigation's overlay does. An empty or unmatched fragment is often a
    // script's control, and a link within the panel leaves the visitor in it.
    function leavesPanel( event, dialog ) {
        if ( event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) return false;
        var link = event.target.closest && event.target.closest( 'a[href]' );
        if ( ! link || ! link.hash || link.hasAttribute( 'download' ) || ( link.target && '_self' !== link.target ) ) return false;
        if ( link.origin !== location.origin || link.pathname !== location.pathname || link.search !== location.search ) return false;
        var fragment;
        try { fragment = decodeURIComponent( link.hash.slice( 1 ) ); } catch ( error ) { return false; }
        var name = CSS.escape( fragment );
        var places = Array.from( document.querySelectorAll( '[id="' + name + '"],a[name="' + name + '"],[__RESPONSIVE_FRAGMENT__="' + name + '"]' ) );
        return places.length ? ! places.some( function( place ) { return dialog.contains( place ); } ) : 'top' === fragment.toLowerCase();
    }
    function mount( dialog ) {
        if ( dialog.dataset.blocksEngineMounted ) return;
        var triggers = tokens( dialog.getAttribute( 'data-blocks-engine-triggers' ) ).map( function( id ) { return document.getElementById( id ); } ).filter( Boolean );
        // A post loop can drop or repeat ids even when another opener still
        // resolves by id. Core Button carries the target on its wrapper;
        // other captured controls retain the original binding marker.
        var extra = dialog.id ? Array.from( document.querySelectorAll( '[__DIALOG_TRIGGER__][aria-controls="' + CSS.escape( dialog.id ) + '"],.wp-block-button[aria-controls="' + CSS.escape( dialog.id ) + '"]' ) ).filter( function( trigger ) { return triggers.indexOf( trigger ) < 0; } ) : [];
        var repeated = extra.length > 0;
        triggers = triggers.concat( extra );
        if ( ! triggers.length ) return;
        dialog.dataset.blocksEngineMounted = 'true';
        var bindings = triggers.map( function( trigger ) { return boundAncestors( dialog, trigger ).concat( boundTrigger( trigger ), boundLabel( trigger ) ); } );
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
        // A captured modal opens by click only, even from a navigation item.
        function isOverflowTrigger( trigger ) { return panel && true !== resting.modal && trigger.matches( 'li' ) && ! trigger.contains( dialog ); }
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
            var settle = function() { dialog.toggleAttribute( 'data-blocks-engine-trigger-rendered', triggers.some( shown ) ); };
            settle();
            window.addEventListener( 'resize', settle );
            if ( window.ResizeObserver ) {
                var watcher = new ResizeObserver( settle );
                triggers.forEach( function( trigger ) { watcher.observe( control( trigger ) ); } );
            }
        }
        function replayPanels( from, to ) { panels.forEach( function( node ) { replay( node, from, to ); } ); }
        var selection = JSON.parse( dialog.getAttribute( 'data-blocks-engine-gallery-selection' ) || '[]' );
        // A modal's gallery thumbnails select a slide; every other control
        // that opens a panel says whether it is open.
        function expanded( value ) { triggers.forEach( function( trigger ) {
            var node = control( trigger );
            if ( dropdown || ( ! selection.length && node.matches( 'button,a[href],[role="button"]' ) ) ) node.setAttribute( 'aria-expanded', value && ( ! dropdown || trigger === opener ) ? 'true' : 'false' );
        } ); }
        function close() { expanded( false ); if ( dialog.close ) dialog.close(); else { dialog.removeAttribute( 'open' ); dialog.dispatchEvent( new Event( 'close' ) ); } }
        expanded( false );
        dialog.addEventListener( 'close', function() { expanded( false ); if ( added ) { added.remove(); added = null; } if ( panel ) replayPanels( resting.opened, resting.closed ); } );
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
            if ( dialog.hasAttribute( 'open' ) && opener && ! surface( opener ).getClientRects().length ) close();
        } );
        // A button by role alone, a link with no target included, gets no
        // click from the browser when a key activates it.
        function activateByKey( event, node ) {
            if ( event.defaultPrevented || event.target !== node || node.matches( 'button,a[href]' ) || [ 'Enter', ' ' ].indexOf( event.key ) < 0 ) return;
            event.preventDefault();
            node.click();
        }
        triggers.forEach( function( trigger ) { control( trigger ).addEventListener( 'keydown', function( event ) { activateByKey( event, control( trigger ) ); } ); } );
        dialog.addEventListener( 'keydown', function( event ) {
            var closer = event.target.matches( '[role="button"]' ) && closeControl( event.target, dialog );
            if ( closer ) activateByKey( event, closer );
        } );
        // A panel the source opened over the whole page covers its own trigger.
        // Where the source kept that trigger above the panel as the close
        // control, the panel holds none, so one is offered at the same spot.
        var added = null;
        function offerClose( trigger ) {
            if ( ! panel || true !== resting.modal || added ) return;
            if ( Array.from( dialog.querySelectorAll( 'button,a,[role="button"]' ) ).some( function( node ) { return node.getClientRects().length && closeControl( node, dialog ); } ) ) return;
            added = document.createElement( 'button' );
            added.type = 'button';
            added.setAttribute( 'data-blocks-engine-dialog-close', 'added' );
            added.setAttribute( 'aria-label', 'Close' );
            added.textContent = '\u00d7';
            dialog.appendChild( added );
            var at = control( trigger ).getBoundingClientRect();
            var box = added.getBoundingClientRect();
            if ( ! at.width || ! at.height || at.left < 0 || at.top < 0 || at.right > document.documentElement.clientWidth || at.bottom > window.innerHeight ) return;
            added.style.right = 'auto';
            added.style.left = ( at.left + at.width / 2 - box.width / 2 ) + 'px';
            added.style.top = ( at.top + at.height / 2 - box.height / 2 ) + 'px';
        }
        var restoreOpener;
        var place = null;
        if ( dropdown ) window.addEventListener( 'scroll', function() { if ( place ) place(); }, { passive: true } );
        function openDropdown( trigger ) {
            // Moving an open menu to another control must not queue a close
            // event that would reset the new opener and panel after the move.
            var alreadyOpen = dialog.hasAttribute( 'open' );
            if ( alreadyOpen && restoreOpener ) restoreOpener();
            opener = trigger;
            restoreOpener = applyBindings( dialog, bindings[ triggers.indexOf( trigger ) ] );
            if ( 'under-header' === dialog.getAttribute( 'data-blocks-engine-placement' ) ) placeDropdown( dialog, trigger );
            if ( panel ) replayPanels( resting.closed, resting.opened );
            var anchor = 'under-header' !== dialog.getAttribute( 'data-blocks-engine-placement' ) && /^(-?\d+) (-?\d+)$/.exec( dialog.getAttribute( 'data-blocks-engine-dialog-anchor' ) || '' );
            if ( repeated && ! anchor && 'under-header' !== dialog.getAttribute( 'data-blocks-engine-placement' ) ) placeRepeated( dialog, trigger, triggers );
            if ( ! alreadyOpen ) {
                if ( dialog.show ) dialog.show(); else dialog.setAttribute( 'open', '' );
            }
            place = function() { if ( anchor && dialog.hasAttribute( 'open' ) ) placeAnchored( dialog, trigger, [ Number( anchor[ 1 ] ), Number( anchor[ 2 ] ) ] ); };
            place();
            offerClose( trigger );
            expanded( true );
        }
        // A resting non-modal panel bound to a list item is an overflow menu. Keep
        // it open while the pointer or keyboard focus is in either surface.
        if ( dropdown && panel ) triggers.forEach( function( trigger ) {
            if ( ! isOverflowTrigger( trigger ) ) return;
            function reveal() { if ( ! returningFocus && ! dialog.hasAttribute( 'open' ) ) openDropdown( trigger ); }
            function dismiss() {
                if ( opener === trigger && dialog.hasAttribute( 'open' ) && ! trigger.matches( ':hover,:focus-within' ) && ! dialog.matches( ':hover,:focus-within' ) ) close();
            }
            // A tap opens it by its click. A panel that opens over the pointer
            // would take the click meant for the trigger, so it waits for one.
            trigger.addEventListener( 'pointerenter', function( event ) {
                if ( 'mouse' !== event.pointerType || dialog.hasAttribute( 'open' ) ) return;
                reveal();
                if ( dialog.contains( document.elementFromPoint( event.clientX, event.clientY ) ) ) close();
            } );
            trigger.addEventListener( 'focusin', reveal );
            [ trigger, dialog ].forEach( function( node ) {
                node.addEventListener( 'mouseleave', function() { setTimeout( dismiss, 0 ); } );
                node.addEventListener( 'focusout', function() { setTimeout( dismiss, 0 ); } );
            } );
        } );
        // The capture saw the control change its own look while its panel was
        // open (a menu icon that becomes a cross), and the panel holds no close
        // control. Where the source stacks that control above the panel, it is
        // the close control. The browser's modal layer would cover it, so the
        // panel opens in the page's own layers and everything but the two is
        // made inert, as it is behind a modal.
        var offered = null;
        var closesByTrigger = null;
        var inert = [];
        function isolate( node, kept ) {
            Array.from( node.children ).forEach( function( child ) {
                if ( kept.indexOf( child ) > -1 || child.inert ) return;
                if ( kept.some( function( item ) { return child.contains( item ); } ) ) { isolate( child, kept ); return; }
                child.inert = true;
                inert.push( child );
            } );
        }
        function staysAbove( trigger ) {
            var at = control( trigger ).getBoundingClientRect();
            var top = document.elementFromPoint( at.left + at.width / 2, at.top + at.height / 2 );
            return !! top && control( trigger ).contains( top );
        }
        function closeOnEscape( event ) {
            if ( 'Escape' !== event.key || event.defaultPrevented ) return;
            event.preventDefault();
            close();
        }
        function openBelowTrigger( trigger ) {
            if ( ! dialog.show || ! boundTrigger( trigger ).length ) return false;
            offered = dialog.querySelector( ':scope > [data-blocks-engine-dialog-close="added"]' );
            if ( ! offered ) return false;
            offered.style.setProperty( 'display', 'none', 'important' );
            dialog.show();
            if ( ! staysAbove( trigger ) ) {
                dialog.removeAttribute( 'open' );
                offered.style.removeProperty( 'display' );
                return false;
            }
            closesByTrigger = trigger;
            dialog.setAttribute( 'aria-modal', 'true' );
            isolate( document.body, [ dialog, control( trigger ) ] );
            document.addEventListener( 'keydown', closeOnEscape );
            return true;
        }
        dialog.addEventListener( 'close', function() {
            if ( ! closesByTrigger ) return;
            var trigger = closesByTrigger;
            closesByTrigger = null;
            document.removeEventListener( 'keydown', closeOnEscape );
            inert.splice( 0 ).forEach( function( node ) { node.inert = false; } );
            dialog.removeAttribute( 'aria-modal' );
            offered.style.removeProperty( 'display' );
            control( trigger ).focus( { preventScroll: true } );
        } );
        function openModal( trigger ) {
            if ( ! dialog.open ) applyBindings( dialog, bindings[ triggers.indexOf( trigger ) ] );
            if ( ! dialog.open && openBelowTrigger( trigger ) ) { expanded( true ); return; }
            if ( dialog.showModal ) dialog.showModal(); else dialog.setAttribute( 'open', '' );
            expanded( true );
        }
        var fragment = dialog.getAttribute( 'data-blocks-engine-dialog-fragment' );
        if ( fragment ) modals.push( { name: fragment, dialog: dialog, triggers: triggers, open: dropdown ? openDropdown : openModal } );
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
                if ( ! dialog.hasAttribute( 'open' ) || opener !== trigger ) openDropdown( trigger );
                else if ( ! isOverflowTrigger( trigger ) ) close();
                return;
            }
            if ( closesByTrigger ) { close(); return; }
            openModal( trigger );
            if ( binding ) {
                var carousel = dialog.querySelector( '.blocks-engine-authored-carousel' );
                if ( carousel ) carousel.dispatchEvent( new CustomEvent( 'blocks-engine-carousel-select', { detail: { index: index } } ) );
            }
        } ); } );
        // A source close control inside the panel still closes it. Outside
        // clicks are not given a meaning the capture did not observe.
        dialog.addEventListener( 'click', function( event ) { if ( ( ! dropdown && event.target === dialog ) || closeControl( event.target, dialog ) ) close(); } );
        // Closing before the link's default action lets the browser scroll and
        // move focus against the closed layout.
        dialog.addEventListener( 'click', function( event ) { if ( dialog.hasAttribute( 'open' ) && leavesPanel( event, dialog ) ) close(); } );
    }
    function mountAll() { document.querySelectorAll( 'dialog[data-blocks-engine-triggers],[data-blocks-engine-presentation="dropdown"][data-blocks-engine-triggers]' ).forEach( mount );
        if ( ! modals.length ) return;
        openFragment( location.hash );
        window.addEventListener( 'hashchange', function() { openFragment( location.hash ); } );
        document.addEventListener( 'click', function( event ) {
            var link = event.target.closest && event.target.closest( 'a[href*="#"]' );
            if ( ! link || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || ( link.target && '_self' !== link.target ) ) return;
            if ( link.origin === location.origin && link.pathname === location.pathname && link.search === location.search && openFragment( link.hash ) ) event.preventDefault();
        } );
    }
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
        // The close button added to such a panel sits above those layers and
        // out of flow, so it stays visible and moves none of the content.
        $style = 'dialog[data-blocks-engine-triggers]:not([open]){display:none!important}'
            . ':not(dialog)[data-blocks-engine-presentation="dropdown"][data-blocks-engine-triggers]:not([open]):not([data-blocks-engine-resting="authored"]){display:none!important}'
            . ':not(dialog)[data-blocks-engine-presentation="dropdown"][data-blocks-engine-triggers][data-blocks-engine-trigger-rendered]:not([open]){display:none!important}'
            . '[data-blocks-engine-resting]:not([open]) > .captured-dialog-open-content,[data-blocks-engine-resting][open] > .captured-dialog-closed-content,dialog[data-blocks-engine-triggers] > .captured-dialog-closed-content{display:none!important}'
            . ':is([data-blocks-engine-resting],dialog[data-blocks-engine-triggers]) > :is(.captured-dialog-open-content,.captured-dialog-closed-content){display:contents}'
            . ':where(dialog[data-blocks-engine-presentation="dropdown"][data-blocks-engine-placement="under-header"]){position:fixed;top:var(--blocks-engine-dropdown-top,0px);left:0;box-sizing:border-box;width:100%;max-width:none;max-height:calc(100vh - var(--blocks-engine-dropdown-top,0px));margin:0;overflow-y:auto;z-index:var(--blocks-engine-dropdown-layer,auto);background-color:var(--blocks-engine-dropdown-background,Canvas);-webkit-backdrop-filter:var(--blocks-engine-dropdown-backdrop,none);backdrop-filter:var(--blocks-engine-dropdown-backdrop,none);color:inherit}'
            . ':where(dialog[data-blocks-engine-presentation="dropdown"][data-blocks-engine-placement="in-place"]){position:static;inset:auto;width:auto;height:auto;max-width:none;max-height:none;margin:0;padding:0;border-width:0;background-color:transparent;color:inherit;overflow:visible}'
            . ':where(dialog:not([data-blocks-engine-presentation])[data-blocks-engine-placement="source"]){inset:auto;max-width:none;max-height:none;margin:0;padding:0;border-width:0}'
            . '[data-blocks-engine-dialog-close="added"]{min-width:44px;min-height:44px;margin:0;padding:0;border:0;background:transparent;color:inherit;font-size:32px;line-height:1;cursor:pointer}'
            . 'dialog[data-blocks-engine-placement="source"] > [data-blocks-engine-dialog-close="added"]{position:absolute;top:0;right:0;z-index:2147483647}'
            . ':not(dialog)[data-blocks-engine-resting-state] > [data-blocks-engine-dialog-close="added"]{position:fixed;top:0;right:0;z-index:2147483647}';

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
            'view_js' => str_replace(array('__ANCESTOR_ATTRIBUTE_PATTERN__', '__DIALOG_TRIGGER__', '__DIALOG_TRIGGER_STATE__', '__DIALOG_TRIGGER_LABEL__', '__DIALOG_CAPTURE_CLOSE__', '__RESPONSIVE_FRAGMENT__'), array(self::ANCESTOR_ATTRIBUTE_PATTERN, CaptureEvidence::DIALOG_TRIGGER, CaptureEvidence::DIALOG_TRIGGER_STATE, CaptureEvidence::DIALOG_TRIGGER_LABEL, CaptureEvidence::DIALOG_CLOSE, CaptureEvidence::RESPONSIVE_FRAGMENT), $view),
            'script_dependencies' => array('index.js' => array('wp-blocks', 'wp-block-editor', 'wp-element', 'wp-data')),
        );
    }
}
