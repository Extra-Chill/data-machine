( function( blocks, blockEditor, components, element ) {
    var createElement = element.createElement;
    function edit( props ) {
        var inspector = props.isSelected ? createElement( blockEditor.InspectorControls, {},
            createElement( components.PanelBody, { title: 'Captured media HTML' },
                createElement( components.TextareaControl, {
                    label: 'HTML',
                    value: props.attributes.content || '',
                    onChange: function( content ) { props.setAttributes( { content: content } ); }
                } )
            )
        ) : null;
        return createElement( element.Fragment, {}, inspector,
            rawHtmlRoot( props.attributes.content || '', blockEditor.useBlockProps() )
        );
    }
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: { content: { type: 'string', default: '', role: 'content' }, kind: { type: 'string', default: 'media' } },
        supports: { html: false },
        edit: edit,
        save: function() { return null; }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
