( function( blocks, editor, components, element ) {
    var el = element.createElement;
    var role = __ROLE__;
    var store = __STORE__;

    function common( attrs ) {
        return {
            className: attrs.className || undefined,
            id: attrs.anchor || undefined,
            style: Object.keys( attrs.sourceStyle || {} ).length ? attrs.sourceStyle : undefined,
        };
    }

    function context( attrs ) {
        return role === 'collection-filter'
            ? { query: '', category: attrs.initialCategory || 0, items: attrs.items || [], matchCount: ( attrs.items || [] ).length, mode: attrs.mode || 'category-and-query', order: attrs.order || [], categoryOrders: attrs.categoryOrders || [] }
            : { choiceIndex: attrs.index, active: attrs.active, inactive: attrs.inactive };
    }

    // An imported colour reads the author's rules first; the literal inside names it here.
    function literalColor( color ) {
        return [ '__STATE_COLOR__', '__RESTING_COLOR__' ].reduce( function( value, property ) {
            var start = 'var(' + property + ', ';
            return value.indexOf( start ) === 0 ? value.slice( start.length, -1 ) : value;
        }, color );
    }

    function choiceColor( props, name, label ) {
        var state = props.attributes[ name ] || {};
        var color = ( state.style || {} ).color;
        return {
            label: label,
            value: color ? literalColor( color ) : undefined,
            onChange: function( value ) {
                var style = Object.assign( {}, state.style );
                delete style.color;
                // The author's hover and focus colours keep painting over the picked one.
                if ( value ) style.color = 'var(__STATE_COLOR__, ' + value + ')';
                var next = {};
                next[ name ] = Object.assign( {}, state, { style: style } );
                props.setAttributes( next );
            },
        };
    }

    function saveProps( attrs ) {
        var props = common( attrs );
        if ( role === 'collection-filter' ) {
            props.className = ( ( props.className || '' ) + ' blocks-engine-collection-scope' ).trim();
            props[ 'data-wp-interactive' ] = store;
            props[ 'data-wp-context' ] = JSON.stringify( context( attrs ) );
            props[ 'data-wp-init' ] = 'callbacks.init';
            props[ 'data-wp-watch' ] = 'callbacks.refresh';
        }
        if ( role === 'collection-filter-field' ) {
            props.type = attrs.inputType || 'search';
            props.placeholder = attrs.placeholder || undefined;
            props[ 'aria-label' ] = attrs.ariaLabel || undefined;
            props.value = attrs.value || '';
            props[ 'data-wp-on--input' ] = store + '::actions.query';
        }
        if ( role === 'collection-filter-choice' ) {
            var state = attrs.initial ? attrs.active : attrs.inactive;
            if ( ( attrs.tagName || 'button' ) === 'button' ) props.type = 'button';
            props.className = ( state && state.className ) || undefined;
            props.style = ( state && state.style ) || undefined;
            props[ 'aria-label' ] = attrs.ariaLabel || undefined;
            if ( attrs.role ) props.role = attrs.role;
            if ( Number.isInteger( attrs.tabIndex ) ) props.tabIndex = attrs.tabIndex;
            if ( attrs.ariaControls ) props[ 'aria-controls' ] = attrs.ariaControls;
            var aria = state && state.expansion ? 'aria-expanded' : 'aria-pressed';
            props[ aria ] = String( !! attrs.initial );
            props[ 'aria-selected' ] = state && state.selected || undefined;
            props[ 'data-state' ] = state && state.dataState || undefined;
            props[ 'data-wp-context' ] = JSON.stringify( context( attrs ) );
            props[ 'data-wp-on--click' ] = store + '::actions.choose';
            if ( ( attrs.tagName || 'button' ) !== 'button' ) props[ 'data-wp-on--keydown' ] = store + '::actions.chooseKey';
            if ( Number.isInteger( attrs.active && attrs.active.tabIndex ) || Number.isInteger( attrs.inactive && attrs.inactive.tabIndex ) ) props[ 'data-wp-bind--tabindex' ] = store + '::state.choiceTabIndex';
            props[ 'data-wp-bind--class' ] = store + '::state.choiceClass';
            props[ 'data-wp-bind--style' ] = store + '::state.choiceStyle';
            props[ 'data-wp-bind--' + aria ] = store + '::state.choicePressed';
            props[ 'data-wp-bind--aria-selected' ] = store + '::state.choiceSelected';
            props[ 'data-wp-bind--data-state' ] = store + '::state.choiceDataState';
        }
        if ( role === 'collection-filter-choices' ) {
            if ( attrs.ariaLabel ) {
                props.role = 'group';
                props[ 'aria-label' ] = attrs.ariaLabel;
            }
            props[ 'data-wp-bind--hidden' ] = store + '::state.choicesHidden';
        }
        if ( role === 'collection-filter-empty' ) {
            props.hidden = true;
            props[ 'data-wp-bind--hidden' ] = store + '::state.hasMatches';
        }
        if ( role === 'collection-filter-status' ) {
            if ( attrs.visibility !== 'empty' ) {
                props.hidden = true;
                props[ 'data-blocks-engine-status-hide-zero' ] = 'true';
                props[ 'data-wp-bind--hidden' ] = store + '::state.statusHidden';
            } else {
                props[ 'data-blocks-engine-status-bound' ] = 'empty';
            }
            if ( attrs.role ) props.role = attrs.role;
            if ( attrs.ariaLive ) props[ 'aria-live' ] = attrs.ariaLive;
            if ( attrs.ariaAtomic ) props[ 'aria-atomic' ] = attrs.ariaAtomic;
        }
        return props;
    }

    function escapeStatus( value ) {
        return String( value ).replace( /[&<>"]/g, function( ch ) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ ch ];
        } );
    }

    function statusElement( attrs, edit ) {
        var shell = attrs.shell || {};
        var template = attrs.template || '';
        function node( spec, root ) {
            var props = {};
            if ( spec.className ) props.className = spec.className;
            if ( spec.id ) props.id = spec.id;
            if ( spec.role ) props.role = spec.role;
            if ( spec.ariaLive ) props[ 'aria-live' ] = spec.ariaLive;
            if ( spec.ariaAtomic ) props[ 'aria-atomic' ] = spec.ariaAtomic;
            if ( spec.ariaHidden === 'true' || spec.ariaHidden === 'false' ) props[ 'aria-hidden' ] = spec.ariaHidden;
            if ( spec.hook ) props[ 'data-hook' ] = spec.hook;
            if ( spec.style && Object.keys( spec.style ).length ) props.style = spec.style;
            if ( root ) Object.assign( props, saveProps( attrs ) );
            if ( spec.bind ) props[ '__STATUS_TEMPLATE__' ] = template;
            var shown = attrs.visibility === 'empty' ? template.split( '{count}' ).join( '0' ) : template;
            var children = spec.bind ? [ shown ] : ( spec.text ? [ spec.text ] : [] ).concat( ( spec.children || [] ).map( function( child ) { return node( child, false ); } ) );
            return el.apply( null, [ spec.tag || 'div', props ].concat( children ) );
        }
        return node( shell, true );
    }

    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: __BLOCK_ATTRIBUTES__,
        supports: { html: false, customClassName: false, interactivity: true },
        edit: function( props ) {
            var attrs = props.attributes;
            var inspector;
            if ( role === 'collection-filter-field' ) {
                inspector = el( editor.InspectorControls, null,
                    el( components.PanelBody, { title: 'Collection search' },
                        el( components.TextControl, {
                            label: 'Placeholder', value: attrs.placeholder,
                            onChange: function( value ) { props.setAttributes( { placeholder: value } ); },
                        } ),
                        el( components.TextControl, {
                            label: 'Accessible label', value: attrs.ariaLabel,
                            onChange: function( value ) { props.setAttributes( { ariaLabel: value } ); },
                        } )
                    )
                );
                return el( element.Fragment, null, inspector,
                    el( 'input', Object.assign( {}, editor.useBlockProps( common( attrs ) ), {
                        type: attrs.inputType || 'search', placeholder: attrs.placeholder,
                        'aria-label': attrs.ariaLabel, value: attrs.value,
                        onChange: function( event ) { props.setAttributes( { value: event.target.value } ); },
                    } ) )
                );
            }
            if ( role === 'collection-filter-choice' ) {
                var shown = saveProps( attrs );
                var canvas = { className: shown.className, id: attrs.anchor || undefined, style: shown.style };
                [ 'aria-pressed', 'aria-expanded', 'aria-selected', 'data-state' ].forEach( function( name ) { canvas[ name ] = shown[ name ]; } );
                var expands = attrs.active && attrs.active.expansion;
                inspector = el( editor.InspectorControls, null,
                    el( editor.PanelColorSettings, { title: 'Color', colorSettings: [
                        choiceColor( props, 'inactive', 'Text' ),
                        choiceColor( props, 'active', expands ? 'Expanded text' : 'Selected text' ),
                    ] } )
                );
                return el( element.Fragment, null, inspector, el( editor.RichText, Object.assign( {}, editor.useBlockProps( canvas ), {
                    tagName: attrs.tagName || 'button', type: ( attrs.tagName || 'button' ) === 'button' ? 'button' : undefined, role: attrs.role || undefined, tabIndex: Number.isInteger( attrs.tabIndex ) ? attrs.tabIndex : undefined, value: attrs.label, allowedFormats: [],
                    onChange: function( value ) { props.setAttributes( { label: value } ); },
                } ) ) );
            }
            if ( role === 'collection-filter-status' ) {
                inspector = el( editor.InspectorControls, null,
                    el( components.PanelBody, { title: 'Collection status' },
                        el( components.TextControl, {
                            label: 'Template', value: attrs.template || '',
                            onChange: function( value ) { props.setAttributes( { template: value } ); },
                        } )
                    )
                );
                return el( element.Fragment, null, inspector, statusElement( attrs, true ) );
            }
            if ( role === 'collection-filter' ) {
                inspector = el( editor.InspectorControls, null,
                    el( components.PanelBody, { title: 'Collection membership' },
                        el( components.TextareaControl, {
                            label: 'Item membership (JSON)', value: JSON.stringify( attrs.items, null, 2 ),
                            onChange: function( value ) {
                                try {
                                    var items = JSON.parse( value );
                                    if ( Array.isArray( items ) && items.every( function( item ) {
                                        return /^blocks-engine-collection-item-[a-z0-9-]+$/.test( item.marker )
                                            && Array.isArray( item.categories ) && item.categories.every( Number.isInteger );
                                    } ) ) props.setAttributes( { items: items } );
                                } catch ( error ) {}
                            },
                        } )
                    )
                );
            }
            var tag = role === 'collection-filter' || role === 'collection-filter-choices' ? attrs.tagName || 'div' : 'div';
            return el( element.Fragment, null, inspector,
                el( tag, editor.useInnerBlocksProps( editor.useBlockProps( common( attrs ) ) ) )
            );
        },
        save: function( props ) {
            var attrs = props.attributes;
            if ( role === 'collection-filter-field' ) return el( 'input', saveProps( attrs ) );
            if ( role === 'collection-filter-choice' ) {
                var icon = attrs.iconSvg || '';
                var label = attrs.iconFirst ? icon + attrs.label : attrs.label + icon;
                return el( editor.RichText.Content, Object.assign( saveProps( attrs ), { tagName: attrs.tagName || 'button', value: label } ) );
            }
            if ( role === 'collection-filter-status' ) return statusElement( attrs, false );
            var tag = role === 'collection-filter' || role === 'collection-filter-choices' ? attrs.tagName || 'div' : 'div';
            return el( tag, editor.useInnerBlocksProps.save( saveProps( attrs ) ) );
        },
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
