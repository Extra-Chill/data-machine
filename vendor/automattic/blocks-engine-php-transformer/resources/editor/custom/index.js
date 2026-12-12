( function( blocks, blockEditor, components, element ) {
    var createElement = element.createElement;
    function edit( props ) {
        var content = props.attributes.content || '';
        return createElement(
            element.Fragment, null,
            rawHtmlRoot( content, blockEditor.useBlockProps() ),
            createElement( blockEditor.InspectorControls, null,
                createElement( components.PanelBody, { title: 'HTML' },
                    createElement( components.TextareaControl, {
                        label: 'HTML',
                        value: content,
                        onChange: function( value ) { props.setAttributes( { content: value } ); }
                    } )
                )
            )
        );
    }
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: { content: { type: 'string', default: '' } },
        supports: { html: false },
        edit: edit,
        save: function() { return null; }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
