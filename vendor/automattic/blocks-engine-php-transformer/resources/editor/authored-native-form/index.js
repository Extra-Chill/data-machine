( function( blocks, blockEditor, components, element ) {
    var createElement = element.createElement;
    var InnerBlocks = blockEditor.InnerBlocks;
    var InspectorControls = blockEditor.InspectorControls;
    var PanelBody = components.PanelBody;
    var TextControl = components.TextControl;
    var SelectControl = components.SelectControl;
    var ToggleControl = components.ToggleControl;
    var attributes = __BLOCK_ATTRIBUTES__;
    /* __SAFE_URL__ */
    function edit( props ) { var attrs = props.attributes; return createElement( element.Fragment, null, createElement( InspectorControls, null, createElement( PanelBody, { title: 'Form settings' }, createElement( TextControl, { label: 'Action', value: attrs.action || '', onChange: function( action ) { props.setAttributes( { action: action } ); } } ), createElement( SelectControl, { label: 'Method', value: attrs.method || 'get', options: [ { label: 'GET', value: 'get' }, { label: 'POST', value: 'post' } ], onChange: function( method ) { props.setAttributes( { method: method, methodDeclared: true } ); } } ), createElement( TextControl, { label: 'Form name', value: attrs.name || '', onChange: function( name ) { props.setAttributes( { name: name } ); } } ), createElement( ToggleControl, { label: 'Disable validation', checked: !!attrs.noValidate, onChange: function( noValidate ) { props.setAttributes( { noValidate: noValidate } ); } } ) ) ), createElement( 'form', blockEditor.useBlockProps( { action: safeEditorUrl( attrs.action, true ) || undefined, method: attrs.method || 'get', className: attrs.className || undefined, id: attrs.id || undefined, name: attrs.name || undefined, 'aria-label': attrs.ariaLabel || undefined, target: attrs.target || undefined, autoComplete: attrs.autocomplete || undefined, noValidate: attrs.noValidate } ), createElement( InnerBlocks, null ) ) ); }
    function save( props ) { var attrs = props.attributes; return createElement( 'form', { action: safeEditorUrl( attrs.action, true ) || undefined, method: attrs.methodDeclared ? ( attrs.method || 'get' ) : undefined, className: attrs.className || undefined, id: attrs.id || undefined, name: attrs.name || undefined, 'aria-label': attrs.ariaLabel || undefined, target: attrs.target || undefined, autoComplete: attrs.autocomplete || undefined, noValidate: attrs.noValidate || undefined }, createElement( InnerBlocks.Content, null ) ); }
    blocks.registerBlockType( '__BLOCK_NAME__', { attributes: attributes, supports: { html: false }, edit: edit, save: save } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
