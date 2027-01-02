( function( blocks, blockEditor, components, element ) {
    var createElement = element.createElement;
    var InspectorControls = blockEditor.InspectorControls;
    var PanelBody = components.PanelBody;
    var TextControl = components.TextControl;
    var TextareaControl = components.TextareaControl;
    var attributes = __BLOCK_ATTRIBUTES__;
/* __ESCAPE_ATTRIBUTE__ */
/* __STYLE_OBJECT__ */
    var allowImageIcon = true;
    /* __SAFE_URL__ */
    /* __PASSIVE_ICON__ */
    function accessibleName( attrs ) { return attrs.ariaLabel || attrs.label || ( 'print' === attrs.buttonAction ? 'Print' : 'play-media' === attrs.buttonAction ? 'Play' : 'Copy' ); }
    function markup( attrs ) {
        var output = '<button type="button"';
        [ 'id', 'ariaLabel', 'className', 'style' ].forEach( function( key ) {
            var value = 'ariaLabel' === key ? accessibleName( attrs ) : attrs[ key ];
            if ( value ) output += ' ' + ( 'className' === key ? 'class' : ( 'ariaLabel' === key ? 'aria-label' : key ) ) + '="' + escapeAttribute( value ) + '"';
        } );
        var icon = safeIcon( attrs.iconHtml );
        var label = escapeAttribute( attrs.label );
        if ( 'copy-page-address' === attrs.buttonAction || 'print' === attrs.buttonAction ) {
            output += ' data-blocks-engine-button-action="' + attrs.buttonAction + '"';
            if ( icon && ! label ) output += ' data-blocks-engine-action-icon-only="true"';
        }
        if ( 'play-media' === attrs.buttonAction ) {
            output += ' data-blocks-engine-button-action="play-media" data-blocks-engine-action-media="' + escapeAttribute( attrs.mediaToken ) + '"';
        } else if ( 'print' !== attrs.buttonAction ) {
            output += ' data-blocks-engine-copy="true"';
            if ( 'copy-page-address' !== attrs.buttonAction ) output += ' data-blocks-engine-copy-text="' + escapeAttribute( attrs.copyText ) + '"';
            output += ' data-blocks-engine-copy-announcement="' + escapeAttribute( attrs.copiedAnnouncement || 'Copied' ) + '"';
        }
        output += '>' + icon + ( icon && label ? ' ' : '' ) + label;
        if ( 'print' !== attrs.buttonAction && 'play-media' !== attrs.buttonAction ) output += '<span class="blocks-engine-copy-to-clipboard__status" aria-live="polite"></span>';
        return output + '</button>';
    }
    function edit( props ) { var attrs = props.attributes; var icon = safeIcon( attrs.iconHtml ); var children = []; if ( icon ) children.push( createElement( element.RawHTML, { key: 'icon' }, icon ) ); if ( icon && attrs.label ) children.push( ' ' ); children.push( attrs.label || '' ); var button = createElement( 'button', blockEditor.useBlockProps( { type: 'button', id: attrs.id || undefined, 'aria-label': accessibleName( attrs ), className: attrs.className || undefined, style: styleObject( attrs.style ) } ), children ); return createElement( element.Fragment, null, createElement( InspectorControls, null, createElement( PanelBody, { title: 'Button settings' }, createElement( TextControl, { label: 'Label', value: attrs.label || '', onChange: function( label ) { props.setAttributes( { label: label } ); } } ), ! attrs.buttonAction && createElement( TextareaControl, { label: 'Copied text', value: attrs.copyText || '', onChange: function( copyText ) { props.setAttributes( { copyText: copyText } ); } } ), createElement( TextControl, { label: 'Accessible name', value: attrs.ariaLabel || '', onChange: function( ariaLabel ) { props.setAttributes( { ariaLabel: ariaLabel } ); } } ) ) ), button ); }
    function save( props ) { return createElement( element.RawHTML, null, markup( props.attributes ) ); }
    blocks.registerBlockType( '__BLOCK_NAME__', { attributes: attributes, supports: { html: false }, edit: edit, save: save } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
