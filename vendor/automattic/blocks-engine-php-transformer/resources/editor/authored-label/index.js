( function( blocks, blockEditor, element ) {
    var createElement = element.createElement;
    var RichText = blockEditor.RichText;
    var hostAttributes = __HOST_ATTRIBUTES__;
    var staticPolicy = __STATIC_POLICY__;
    var staticPattern = new RegExp( staticPolicy.pattern );
    var booleanAttributes = __BOOLEAN_ATTRIBUTES__;
    function sourceAttributes( attrs ) {
        var safe = {};
        Object.keys( attrs.sourceAttributes || {} ).sort().forEach( function( name ) {
            var value = attrs.sourceAttributes[ name ];
            if ( typeof value !== 'string' || Object.values( hostAttributes ).indexOf( name ) !== -1 || staticPolicy.excludedNames.indexOf( name ) !== -1 || name.indexOf( staticPolicy.excludedPrefix ) === 0 ) return;
            if ( staticPolicy.names.indexOf( name ) !== -1 || staticPattern.test( name ) ) safe[ name ] = value;
        } );
        return safe;
    }
/* __ESCAPE_ATTRIBUTE__ */
    function markup( attrs ) {
        var output = '<label';
        Object.keys( hostAttributes ).forEach( function( key ) {
            if ( attrs[ key ] ) output += ' ' + hostAttributes[ key ] + '="' + escapeAttribute( attrs[ key ] ) + '"';
        } );
        var source = sourceAttributes( attrs );
        Object.keys( source ).forEach( function( name ) { output += ' ' + name + '="' + escapeAttribute( source[ name ] ) + '"'; } );
        return output + '>' + ( attrs.content || '' ) + '</label>';
    }
    function edit( props ) {
        var attrs = props.attributes;
        var style = {};
        // Use the browser's declaration parser for custom properties and quoted values.
        var probe = document.createElement( 'label' );
        probe.setAttribute( 'style', attrs.style || '' );
        Array.from( probe.style ).forEach( function( name ) {
            var key = name.indexOf( '--' ) === 0 ? name : name.replace( /-([a-z])/g, function( _, letter ) { return letter.toUpperCase(); } );
            style[ key ] = probe.style.getPropertyValue( name );
        } );
        var source = sourceAttributes( attrs );
        if ( source.tabindex !== undefined ) { source.tabIndex = source.tabindex; delete source.tabindex; }
        Object.keys( source ).forEach( function( name ) { if ( booleanAttributes.indexOf( name ) !== -1 ) source[ name ] = true; } );
        return createElement( RichText, Object.assign( blockEditor.useBlockProps( Object.assign( source, { htmlFor: attrs.htmlFor || undefined, id: attrs.id || undefined, className: attrs.className || undefined, style: style } ) ), {
            tagName: 'label', value: attrs.content || '',
            onChange: function( content ) { props.setAttributes( { content: content } ); }
        } ) );
    }
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: __BLOCK_ATTRIBUTES__, supports: { html: false }, edit: edit,
        save: function( props ) { return createElement( element.RawHTML, null, markup( props.attributes ) ); }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.element );
