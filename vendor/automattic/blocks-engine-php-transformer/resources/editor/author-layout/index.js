( function( blocks, blockEditor, element ) {
    var createElement = element.createElement;
    var InnerBlocks = blockEditor.InnerBlocks;
    var RichText = blockEditor.RichText;
    var useBlockProps = blockEditor.useBlockProps;
    var attributes = __BLOCK_ATTRIBUTES__;
    function wrapperProps( attributes ) {
        var props = Object.assign( {}, attributes.sourceAttributes || {} );
        if ( attributes.anchor ) { props.id = attributes.anchor; }
        if ( attributes.className ) { props.className = attributes.className; }
        if ( attributes.url && attributes.tagName === 'a' ) { props.href = attributes.url; }
        return props;
    }
    function tagName( attributes ) { return attributes.tagName || 'div'; }
    function isLeaf( attributes ) { return attributes.contentMode === 'rich-text'; }
    function edit( props ) {
        if ( isLeaf( props.attributes ) ) {
            return createElement( RichText, Object.assign( { tagName: tagName( props.attributes ), value: props.attributes.content || '', onChange: function( content ) { props.setAttributes( { content: content } ); } }, useBlockProps( wrapperProps( props.attributes ) ) ) );
        }
        return createElement( tagName( props.attributes ), useBlockProps( wrapperProps( props.attributes ) ), createElement( InnerBlocks ) );
    }
    function save( props ) {
        if ( isLeaf( props.attributes ) ) {
            return createElement( RichText.Content, Object.assign( { tagName: tagName( props.attributes ), value: props.attributes.content || '' }, useBlockProps.save( wrapperProps( props.attributes ) ) ) );
        }
        return createElement( tagName( props.attributes ), useBlockProps.save( wrapperProps( props.attributes ) ), createElement( InnerBlocks.Content ) );
    }
    blocks.registerBlockType( '__BLOCK_NAME__', { attributes: attributes, supports: { html: false, layout: false, spacing: { blockGap: false } }, edit: edit, save: save } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.element );
