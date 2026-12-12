( function( blocks, blockEditor, components, element ) {
    var el = element.createElement;
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: { config: { type: 'object', default: {} } },
        supports: { html: false },
        edit: function( props ) {
            var config = props.attributes.config || {};
            function set( key ) { return function( value ) { props.setAttributes( { config: Object.assign( {}, config, { [ key ]: value } ) } ); }; }
            var fields = [
                [ 'hourSelector', 'Hours selector' ], [ 'minuteSelector', 'Minutes selector' ],
                [ 'ampmSelector', 'AM/PM selector (optional)' ], [ 'timezoneSelector', 'Timezone selector' ],
                [ 'dateSelector', 'Date selector (optional)' ], [ 'triggerSelector', 'Click to replay selector (optional)' ],
                [ 'colonSelector', 'Colon selector (optional)' ], [ 'rippleSelector', 'Ripple canvas selector (optional)' ]
            ];
            return el( element.Fragment, {},
                el( blockEditor.InspectorControls, {},
                    el( components.PanelBody, { title: 'Live clock' },
                        fields.map( function( field ) { return el( components.TextControl, { key: field[0], label: field[1], value: config[ field[0] ] || '', onChange: set( field[0] ) } ); } ),
                        el( components.SelectControl, { label: 'Hour format', value: config.hourCycle || '12', options: [ { label: '12-hour', value: '12' }, { label: '24-hour', value: '24' } ], onChange: set( 'hourCycle' ) } ),
                        el( components.TextControl, { label: 'Date locale', value: config.locale || 'en-US', onChange: set( 'locale' ) } )
                    ),
                    el( components.PanelBody, { title: 'Startup and replay', initialOpen: false },
                        el( components.TextControl, { label: 'Initial frame (optional)', value: config.initialFrame || '', onChange: set( 'initialFrame' ) } ),
                        el( components.TextControl, { label: 'Transition frames (comma-separated)', value: config.stages || '', onChange: set( 'stages' ) } ),
                        [ ['startDelayMs','First run delay (ms)'], ['stageDurationMs','Frame interval (ms)'], ['pauseMs','Pause after frames (ms)'], ['dateDelayMs','Date reveal delay (ms)'], ['characterIntervalMs','Date character interval (ms)'] ].map( function( field ) {
                            return el( components.TextControl, { key: field[0], label: field[1], type: 'number', min: 0, max: 1000, value: config[ field[0] ] || '', onChange: set( field[0] ) } );
                        } )
                    )
                ),
                el( 'div', blockEditor.useBlockProps(), 'Live clock: ' + ( config.hourSelector || 'configure its target selectors' ) )
            );
        },
        save: function( props ) {
            return el( 'span', { hidden: true, 'data-blocks-engine-live-clock': JSON.stringify( props.attributes.config || {} ) } );
        }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
