( function( blocks, blockEditor, components, element ) {
    var el = element.createElement;
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: { steps: { type: 'array', default: [] } },
        supports: { html: false },
        edit: function( props ) {
            var steps = props.attributes.steps || [];
            function update( index, key, value ) {
                props.setAttributes( { steps: steps.map( function( step, position ) {
                    return position === index ? Object.assign( {}, step, { [ key ]: value } ) : step;
                } ) } );
            }
            return el( element.Fragment, {},
                el( blockEditor.InspectorControls, {}, el( components.PanelBody, { title: 'Text motion' },
                    steps.map( function( step, index ) {
                        return el( components.PanelBody, { title: 'Step ' + ( index + 1 ), key: index, initialOpen: false },
                            el( components.TextControl, { label: 'Text selector', value: step.selector || '', onChange: function( value ) { update( index, 'selector', value ); } } ),
                            el( components.TextControl, { label: 'Delay after previous step (ms)', type: 'number', min: 0, max: 5000, value: step.delayMs || '0', onChange: function( value ) { update( index, 'delayMs', value ); } } ),
                            el( components.TextControl, { label: 'Character interval (ms)', type: 'number', min: 10, max: 500, value: step.intervalMs || '50', onChange: function( value ) { update( index, 'intervalMs', value ); } } ),
                            el( components.TextControl, { label: 'Pending message before text', value: step.pendingText || '', onChange: function( value ) { update( index, 'pendingText', value ); } } ),
                            el( components.ToggleControl, { label: 'Animate trailing dots', checked: !! step.pendingDots, onChange: function( value ) { update( index, 'pendingDots', value ); } } ),
                            el( components.TextControl, { label: 'Dot interval (ms)', type: 'number', min: 100, max: 2000, value: step.pendingIntervalMs || '500', onChange: function( value ) { update( index, 'pendingIntervalMs', value ); } } ),
                            el( components.TextControl, { label: 'Replay delay (ms)', type: 'number', min: 0, max: 5000, value: step.replayDelayMs || '0', onChange: function( value ) { update( index, 'replayDelayMs', value ); } } ),
                            el( components.TextControl, { label: 'Click to replay (selector)', value: step.clickSelector || '', onChange: function( value ) { update( index, 'clickSelector', value ); } } ),
                            el( components.TextControl, { label: 'Hidden until typing starts (selector:display or selector:visibility, comma-separated)', value: ( step.revealSelectors || [] ).map( function( item ) { return item.selector + ':' + ( item.hideWith === 'display' ? 'display' : 'visibility' ); } ).join( ', ' ), onChange: function( value ) {
                                update( index, 'revealSelectors', value.split( ',' ).map( function( part ) {
                                    var match = /^(.+?)(?::(display|visibility))?$/.exec( part.trim() );
                                    return match && match[1] ? { selector: match[1].trim(), hideWith: match[2] || 'visibility' } : null;
                                } ).filter( Boolean ).slice( 0, 8 ) );
                            } } ),
                            el( components.TextControl, { label: 'Ripple canvas (selector)', value: step.rippleSelector || '', onChange: function( value ) { update( index, 'rippleSelector', value ); } } ),
                            el( components.Button, { isDestructive: true, onClick: function() { props.setAttributes( { steps: steps.filter( function( _, position ) { return position !== index; } ) } ); } }, 'Remove step' )
                        );
                    } ),
                    el( components.Button, { variant: 'secondary', disabled: steps.length >= 8, onClick: function() { props.setAttributes( { steps: steps.concat( [ { selector: '', delayMs: '500', intervalMs: '50' } ] ) } ); } }, 'Add step' )
                ) ),
                el( 'div', blockEditor.useBlockProps(), 'Text motion: ' + steps.length + ' step' + ( steps.length === 1 ? '' : 's' ) )
            );
        },
        save: function( props ) {
            return el( 'span', { hidden: true, 'data-blocks-engine-motion-steps': JSON.stringify( props.attributes.steps || [] ) } );
        }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
