( function( blocks, blockEditor, components, element ) {
    var el = element.createElement;
    var attributes = __BLOCK_ATTRIBUTES__;
    function canvasProps( attrs ) {
        var props = {};
        if ( attrs.canvasId ) props.id = attrs.canvasId;
        if ( attrs.className ) props.className = attrs.className;
        if ( attrs.width ) props.width = attrs.width;
        if ( attrs.height ) props.height = attrs.height;
        if ( attrs.label ) props[ 'aria-label' ] = attrs.label;
        if ( attrs.ariaHidden ) props[ 'aria-hidden' ] = attrs.ariaHidden;
        if ( attrs.effect === 'particle-ripple' ) {
            var spacing = Number( attrs.particleSpacing );
            var size = Number( attrs.particleSize );
            props[ 'data-blocks-engine-canvas-effect' ] = attrs.effect;
            props[ 'data-blocks-engine-canvas-spacing' ] = Number.isFinite( spacing ) && spacing >= 10 && spacing <= 300 ? attrs.particleSpacing : '90';
            props[ 'data-blocks-engine-canvas-size' ] = Number.isFinite( size ) && size >= 0.5 && size <= 10 ? attrs.particleSize : '1.2';
            props[ 'data-blocks-engine-canvas-color' ] = /^#[0-9a-f]{6}$/i.test( attrs.particleColor || '' ) ? attrs.particleColor : '#000000';
        }
        return props;
    }
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: attributes, supports: { html: false },
        edit: function( props ) {
            var set = function( name ) { return function( value ) { props.setAttributes( { [ name ]: value } ); }; };
            return el( element.Fragment, {},
                el( blockEditor.InspectorControls, {}, el( components.PanelBody, { title: 'Drawing Surface' },
                    el( components.TextControl, { label: 'Element ID', value: props.attributes.canvasId || '', onChange: set( 'canvasId' ) } ),
                    el( components.TextControl, { label: 'Width', value: props.attributes.width || '', onChange: set( 'width' ) } ),
                    el( components.TextControl, { label: 'Height', value: props.attributes.height || '', onChange: set( 'height' ) } ),
                    el( components.TextControl, { label: 'Accessible label', value: props.attributes.label || '', onChange: set( 'label' ) } ),
                    el( components.TextControl, { label: 'Fallback text', value: props.attributes.fallbackText || '', onChange: set( 'fallbackText' ) } ),
                    el( components.SelectControl, { label: 'Animation', value: props.attributes.effect || '', options: [ { label: 'None', value: '' }, { label: 'Particle ripple', value: 'particle-ripple' } ], onChange: set( 'effect' ) } ),
                    props.attributes.effect === 'particle-ripple' && el( components.TextControl, { label: 'Particle spacing (px)', type: 'number', min: 10, max: 300, value: props.attributes.particleSpacing || '90', onChange: set( 'particleSpacing' ) } ),
                    props.attributes.effect === 'particle-ripple' && el( components.TextControl, { label: 'Particle size (px)', type: 'number', min: 0.5, max: 10, step: 0.1, value: props.attributes.particleSize || '1.2', onChange: set( 'particleSize' ) } ),
                    props.attributes.effect === 'particle-ripple' && el( components.TextControl, { label: 'Particle color', type: 'color', value: props.attributes.particleColor || '#000000', onChange: set( 'particleColor' ) } )
                ) ),
                el( 'div', blockEditor.useBlockProps(), el( 'canvas', canvasProps( props.attributes ), props.attributes.fallbackText || '' ) )
            );
        },
        save: function( props ) { return el( 'canvas', canvasProps( props.attributes ), props.attributes.fallbackText || '' ); }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
