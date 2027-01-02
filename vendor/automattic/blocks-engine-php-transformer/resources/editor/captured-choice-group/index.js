( function( blocks, blockEditor, element ) {
    var createElement = element.createElement;
    var InnerBlocks = blockEditor.InnerBlocks;
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: __BLOCK_ATTRIBUTES__,
        supports: { html: false, customClassName: false, anchor: true },
        edit: function( props ) {
            var attrs = props.attributes;
            return createElement( attrs.tagName || 'div', blockEditor.useBlockProps( { id: attrs.anchor || undefined, className: attrs.className || undefined, 'aria-label': attrs.ariaLabel || undefined } ), createElement( InnerBlocks ) );
        },
        save: function( props ) {
            var attrs = props.attributes;
            return createElement( attrs.tagName || 'div', { id: attrs.anchor || undefined, className: attrs.className || undefined, 'aria-label': attrs.ariaLabel || undefined, 'data-blocks-engine-choice-group': 'true', 'data-blocks-engine-choice-config': attrs.config || '{}' }, createElement( InnerBlocks.Content ) );
        }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.element );
