( function( blocks, blockEditor, components, element ) {
    var createElement = element.createElement;
    var InspectorControls = blockEditor.InspectorControls;
    var PanelBody = components.PanelBody;
    var TextControl = components.TextControl;
    var SelectControl = components.SelectControl;
    var ToggleControl = components.ToggleControl;
    var attributes = __BLOCK_ATTRIBUTES__;
    var labelTags = __LABEL_TAGS__;
/* __ESCAPE_ATTRIBUTE__ */
/* __STYLE_OBJECT__ */
    function buttonType( value ) { return [ 'button', 'reset', 'submit' ].indexOf( value ) !== -1 ? value : 'submit'; }
    function pressed( value ) { return [ 'true', 'false', 'mixed' ].indexOf( String( value || '' ) ) !== -1 ? String( value ) : ''; }
    function checkable( attrs ) { return attrs.role === 'checkbox' && [ 'true', 'false' ].indexOf( attrs.ariaChecked ) !== -1; }
    function safeIcon( value ) {
        value = String( value || '' ).trim();
        if ( ! /^<svg[\s>]/i.test( value ) || /<[!?]|[\x00]|<\s*(?:script|style|foreignobject|iframe|object|embed|link|set|animate[a-z]*)\b|\son[a-z]+\s*=|\s(?:xlink:)?href\s*=|\sstyle\s*=|javascript\s*:|\burl\s*\(/i.test( value ) ) return '';
        // SVG title and desc are HTML integration points. Do not pass through
        // raw markup in their bodies, even when it looks inert to XML.
        if ( /<(title|desc)\b[^>]*>(?:(?!<\/\1\s*>)[^<])*<(?!\/\1\s*>)/i.test( value ) ) return '';
        return value;
    }
    // The link is the href attribute, which route resolution rewrites; the pairs carry every other source attribute.
    function sourceAttributes( attrs ) { return ( Array.isArray( attrs.sourceAttributes ) ? attrs.sourceAttributes : [] ).filter( function( item ) { return !!item && item.name !== 'href' && isSourceAttributeName( String( item.name || '' ) ); } ).sort( function( a, b ) { return String( a.name ).localeCompare( String( b.name ) ); } ); }
    function href( attrs ) { return rootTag( attrs ) === 'a' ? safeHref( attrs.href ) : ''; }
    function labelWrappers( attrs ) { return ( Array.isArray( attrs.labelWrappers ) ? attrs.labelWrappers : [] ).slice( 0, 16 ).filter( function( wrapper ) { return wrapper && labelTags.indexOf( String( wrapper.tagName || '' ).toLowerCase() ) !== -1; } ); }
    function labelProps( wrapper ) { var props = {}; Object.keys( wrapper.attributes || {} ).forEach( function( name ) { if ( /^(?:class|id|style|data-(?!wp-)[a-z0-9_.:-]+)$/.test( name ) ) props[ name ] = String( wrapper.attributes[ name ] ); } ); return props; }
    function isSourceAttributeName( name ) { return /^(?:href|role|tabindex|hidden|data-(?!wp-)[a-z0-9_.:-]+|aria-(?!label$)[a-z0-9-]+)$/.test( name ) && name !== 'data-action' && name !== 'jsaction'; }
    function safeHref( value ) { value = String( value || '' ); if ( /[\x00-\x20\x7f]/.test( value ) ) return ''; return value && ( !/^[a-z][a-z0-9+.-]*:/i.test( value ) || /^(?:https?:|mailto:|tel:)/i.test( value ) ) ? value : ''; }
    function rootTag( attrs ) { var tag = String( attrs.tagName || 'button' ).toLowerCase(); return [ 'div', 'span', 'a' ].indexOf( tag ) !== -1 && sourceAttributes( attrs ).some( function( item ) { return item.name === 'role' && String( item.value ).toLowerCase() === 'button'; } ) ? tag : 'button'; }
    function sourceAttributeMarkup( attrs ) { var output = ''; sourceAttributes( attrs ).forEach( function( item ) { output += ' ' + item.name + '="' + escapeAttribute( item.value ) + '"'; } ); return output; }
    function contentParts( attrs ) { return ( Array.isArray( attrs.contentParts ) ? attrs.contentParts : [] ).slice( 0, 32 ); }
    function labelMarkup( attrs ) { return labelWrappers( attrs ).reverse().reduce( function( content, wrapper ) { var tag = String( wrapper.tagName ).toLowerCase(); var props = labelProps( wrapper ); var opening = '<' + tag; Object.keys( props ).forEach( function( name ) { opening += ' ' + name + '="' + escapeAttribute( props[ name ] ) + '"'; } ); return opening + '>' + content + '</' + tag + '>'; }, escapeAttribute( attrs.text ) ); }
    function wrapPart( part, inner ) { var tag = String( part.tagName || '' ).toLowerCase(); if ( labelTags.indexOf( tag ) === -1 ) return inner; var props = labelProps( part ); var opening = '<' + tag; Object.keys( props ).forEach( function( name ) { opening += ' ' + name + '="' + escapeAttribute( props[ name ] ) + '"'; } ); return opening + '>' + inner + '</' + tag + '>'; }
    function partText( part, attrs ) { return escapeAttribute( typeof part.text === 'string' ? part.text : ( part.text ? attrs.text : '' ) ); }
    function renderParts( parts, attrs ) { return ( parts || [] ).map( function( part ) { if ( ! part ) return ''; if ( typeof part.html === 'string' ) return part.html; if ( Array.isArray( part.parts ) ) return wrapPart( part, renderParts( part.parts, attrs ) ); if ( typeof part.text === 'string' || part.text === true ) return wrapPart( part, partText( part, attrs ) ); return ''; } ).join( '' ); }
    function innerMarkup( attrs ) { return contentParts( attrs ).length ? renderParts( contentParts( attrs ), attrs ) : safeIcon( attrs.iconSvg ) + labelMarkup( attrs ); }
    function textFields( parts, path, fields ) { ( parts || [] ).forEach( function( part, index ) { if ( ! part ) return; var here = path.concat( index ); if ( typeof part.text === 'string' ) fields.push( { path: here, value: part.text } ); if ( Array.isArray( part.parts ) ) textFields( part.parts, here.concat( 'parts' ), fields ); } ); return fields; }
    function writeText( parts, path, value ) { var clone = JSON.parse( JSON.stringify( parts ) ); var node = clone; path.forEach( function( step, index ) { if ( index === path.length - 1 ) node[ step ].text = value; else node = node[ step ]; } ); return clone; }
    function labelElement( attrs ) { if ( contentParts( attrs ).length || safeIcon( attrs.iconSvg ) ) return createElement( element.RawHTML, null, innerMarkup( attrs ) ); return labelWrappers( attrs ).reverse().reduce( function( content, wrapper ) { var props = labelProps( wrapper ); if ( props.class !== undefined ) { props.className = props.class; delete props.class; } if ( props.style !== undefined ) props.style = styleObject( props.style ); return createElement( String( wrapper.tagName ).toLowerCase(), props, content ); }, attrs.text || '' ); }
    function buttonProps( attrs ) { var native = rootTag( attrs ) === 'button'; var props = { href: href( attrs ) || undefined, type: native ? buttonType( attrs.type ) : undefined, id: attrs.id || undefined, name: attrs.name || undefined, 'aria-label': attrs.ariaLabel || undefined, 'aria-pressed': pressed( attrs.ariaPressed ) || undefined, role: checkable( attrs ) ? 'checkbox' : undefined, 'aria-checked': checkable( attrs ) ? attrs.ariaChecked : undefined, title: attrs.title || undefined, tabIndex: attrs.tabIndex || undefined, className: attrs.className || undefined, style: styleObject( attrs.style ), disabled: native ? attrs.disabled : undefined }; sourceAttributes( attrs ).forEach( function( item ) { props[ item.name ] = String( item.value ); } ); return props; }
    function markup( attrs ) { var tag = rootTag( attrs ); var output = '<' + tag; if ( href( attrs ) ) output += ' href="' + escapeAttribute( href( attrs ) ) + '"'; [ 'type', 'id', 'name', 'ariaLabel' ].forEach( function( key ) { if ( key === 'type' && tag !== 'button' ) return; var value = 'type' === key ? buttonType( attrs.type ) : attrs[ key ]; if ( value ) output += ' ' + ( 'ariaLabel' === key ? 'aria-label' : key ) + '="' + escapeAttribute( value ) + '"'; } ); var state = pressed( attrs.ariaPressed ); if ( state ) output += ' aria-pressed="' + state + '"'; if ( checkable( attrs ) ) output += ' role="checkbox" aria-checked="' + attrs.ariaChecked + '" data-blocks-engine-checkable="true"'; [ 'title', 'tabIndex', 'className', 'style' ].forEach( function( key ) { if ( attrs[ key ] ) output += ' ' + ( 'className' === key ? 'class' : ( 'tabIndex' === key ? 'tabindex' : key ) ) + '="' + escapeAttribute( attrs[ key ] ) + '"'; } ); output += sourceAttributeMarkup( attrs ); if ( tag === 'button' && attrs.disabled ) output += ' disabled'; output += '>' + innerMarkup( attrs ) + '</' + tag + '>'; return output; }
    function edit( props ) {
        var attrs = props.attributes;
        var fields = textFields( contentParts( attrs ), [], [] );
        var labels = fields.length ? fields.map( function( field, index ) { return createElement( TextControl, { key: 'label-' + index, label: index ? 'Label ' + ( index + 1 ) : 'Label', value: field.value, onChange: function( value ) { props.setAttributes( { contentParts: writeText( contentParts( attrs ), field.path, value ) } ); } } ); } ) : [ createElement( TextControl, { label: 'Label', value: attrs.text || '', onChange: function( text ) { props.setAttributes( { text: text } ); } } ) ];
        var settings = labels.concat( [
            createElement( TextControl, { label: 'Accessible name', value: attrs.ariaLabel || attrs.title || '', onChange: function( ariaLabel ) { props.setAttributes( { ariaLabel: ariaLabel } ); } } ),
            checkable( attrs ) ? createElement( ToggleControl, { label: 'Checked', checked: attrs.ariaChecked === 'true', onChange: function( checked ) { props.setAttributes( { ariaChecked: checked ? 'true' : 'false' } ); } } ) : null,
            createElement( SelectControl, { label: 'Pressed', value: pressed( attrs.ariaPressed ), options: [ '', 'true', 'false', 'mixed' ].map( function( value ) { return { label: value || 'Unset', value: value }; } ), onChange: function( ariaPressed ) { props.setAttributes( { ariaPressed: ariaPressed } ); } } ),
            createElement( TextControl, { label: 'Name', value: attrs.name || '', onChange: function( name ) { props.setAttributes( { name: name } ); } } ),
            createElement( SelectControl, { label: 'Type', value: buttonType( attrs.type ), options: [ 'submit', 'button', 'reset' ].map( function( type ) { return { label: type, value: type }; } ), onChange: function( type ) { props.setAttributes( { type: type } ); } } ),
            createElement( ToggleControl, { label: 'Disabled', checked: !!attrs.disabled, onChange: function( disabled ) { props.setAttributes( { disabled: disabled } ); } } )
        ] );
        var panel = createElement.apply( null, [ PanelBody, { title: 'Button settings' } ].concat( settings ) );
        var controlProps = buttonProps( attrs );
        if ( checkable( attrs ) ) controlProps.onClick = function() { props.setAttributes( { ariaChecked: attrs.ariaChecked === 'true' ? 'false' : 'true' } ); };
        return createElement( element.Fragment, null, createElement( InspectorControls, null, panel ), createElement( rootTag( attrs ), blockEditor.useBlockProps( controlProps ), labelElement( attrs ) ) );
    }
    function save( props ) { return createElement( element.RawHTML, null, markup( props.attributes ) ); }
    blocks.registerBlockType( '__BLOCK_NAME__', { attributes: attributes, supports: { html: false }, edit: edit, save: save } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
