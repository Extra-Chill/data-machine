( function( blocks, blockEditor, element, components ) {
    var createElement = element.createElement;
    var InnerBlocks = blockEditor.InnerBlocks;
    var InspectorControls = blockEditor.InspectorControls;
    function normalizedItems( value ) { value = Math.round( Number( value ) || 4 ); return Math.min( 6, Math.max( 1, value ) ); }
    function normalizedCount( value ) { return Math.max( 0, Math.round( Number( value ) || 0 ) ); }
    function normalizedThumbnails( value ) { return Array.isArray( value ) ? value.filter( function( thumbnail ) { return thumbnail && thumbnail.url; } ) : []; }
    function normalizedPosition( value ) { return -1 !== [ 'left', 'right', 'top', 'bottom' ].indexOf( value ) ? value : 'right'; }
    function normalizedPlacement( value ) { return -1 !== [ 'top-left', 'top-right', 'bottom-left', 'bottom-right' ].indexOf( value ) ? value : 'bottom-left'; }
    function normalizedTransition( value ) { return 'slide' === value ? 'slide' : 'fade'; }
    function normalizedAspect( value ) { return 'string' === typeof value && /^[0-9]+(?:\.[0-9]+)?\/[0-9]+(?:\.[0-9]+)?$/.test( value ) ? value : ''; }
    function inlineStyle( source ) { var style = {}; ( source || '' ).split( ';' ).forEach( function( declaration ) { var separator = declaration.indexOf( ':' ); if ( separator < 1 ) return; var name = declaration.slice( 0, separator ).trim(); var value = declaration.slice( separator + 1 ).trim(); var key = name.startsWith( '--' ) ? name : name.replace( /-([a-z])/g, function( _, letter ) { return letter.toUpperCase(); } ); if ( name && value ) style[ key ] = value; } ); return style; }
    function controlStyle( source ) { var style = {}; Object.keys( source || {} ).forEach( function( name ) { var key = name.replace( /-([a-z])/g, function( _, letter ) { return letter.toUpperCase(); } ); if ( -1 !== [ 'width', 'height', 'padding', 'border', 'borderRadius', 'background', 'backgroundColor', 'color', 'font' ].indexOf( key ) ) { style[ key ] = source[ name ]; } } ); return style; }
    function normalizedRotation( value ) { return ( ( Math.round( Number( value ) || 0 ) % 360 ) + 360 ) % 360; }
    function orientationClasses( orientation ) { if ( ! orientation || ! Object.keys( orientation ).length ) return ''; return ' blocks-engine-authored-carousel__control--oriented' + ( orientation.flipHorizontal ? ' is-flip-horizontal' : '' ) + ( orientation.flipVertical ? ' is-flip-vertical' : '' ); }
    function orientedControlStyle( presentation, orientation ) { var style = controlStyle( presentation ); var rotation = normalizedRotation( orientation && orientation.rotation ); if ( orientationClasses( orientation ) ) style.transform = 'none!important'; if ( orientationClasses( orientation ) && rotation ) { style.rotate = rotation + 'deg'; } return style; }
    function arrowOrientationControls( label, name, props ) {
        var orientation = props.attributes[ name ] || {};
        var set = function( key ) { return function( value ) { var update = {}; update[ name ] = Object.assign( { flipHorizontal: false, flipVertical: false, rotation: 0 }, orientation ); update[ name ][ key ] = value; props.setAttributes( update ); }; };
        return createElement( element.Fragment, { key: name },
            createElement( components.ToggleControl, { label: label + ': flip horizontal', checked: !! orientation.flipHorizontal, onChange: set( 'flipHorizontal' ), __nextHasNoMarginBottom: true } ),
            createElement( components.ToggleControl, { label: label + ': flip vertical', checked: !! orientation.flipVertical, onChange: set( 'flipVertical' ), __nextHasNoMarginBottom: true } ),
            createElement( components.RangeControl, { label: label + ': rotation', value: normalizedRotation( orientation.rotation ), min: 0, max: 359, step: 1, onChange: set( 'rotation' ), __nextHasNoMarginBottom: true } )
        );
    }
    // HTML whitespace is not authored artwork or a visible label. The button's
    // aria-label supplies its name even when its source artwork is CSS-only.
    function controlVisual( value ) { return 'string' === typeof value && ! /^[\t\n\f\r ]*$/.test( value ) ? value : ''; }
    var rootGeometryProperties = __ROOT_GEOMETRY_PROPERTIES__;
    var slideshowControlsStyle = __SLIDESHOW_CONTROLS_STYLE__;
    var geometryValuePattern = new RegExp( __GEOMETRY_VALUE_PATTERN__ );
    function rootProps( attributes ) {
        var items = normalizedItems( attributes.itemsPerView );
        var thumbnails = normalizedThumbnails( attributes.thumbnails );
        var thumbnailModifier = thumbnails.length > 1 ? ' blocks-engine-authored-carousel--thumbnails blocks-engine-authored-carousel--thumbnails-' + normalizedPosition( attributes.thumbnailPosition ) : '';
        var presentation = -1 !== [ 'slideshow', 'src-swap' ].indexOf( attributes.presentation ) ? attributes.presentation : 'track';
        var initial = Math.min( Math.max( 0, Math.round( Number( attributes.initialSlide ) || 0 ) ), Math.max( 0, normalizedCount( attributes.slideCount ) - 1 ) );
        var aspect = attributes.viewportHeight > 0 ? '' : normalizedAspect( attributes.stageAspectRatio );
        var style = { position: 'relative' };
        if ( attributes.viewportHeight > 0 ) { if ( true !== attributes.stageFillsRoot ) style[ '--blocks-engine-carousel-height' ] = Math.round( attributes.viewportHeight ) + 'px'; style[ '--blocks-engine-carousel-transition' ] = Math.max( 0, Math.round( Number( attributes.transitionDuration ) || 0 ) ) + 'ms'; }
        if ( aspect ) {
            style = { position: 'relative', '--blocks-engine-carousel-stage-aspect': aspect, '--blocks-engine-carousel-transition': Math.max( 0, Math.round( Number( attributes.transitionDuration ) || 0 ) ) + 'ms' };
            var stageWidth = Math.max( 0, Math.round( Number( attributes.stageMaxWidth ) || 0 ) );
            if ( stageWidth > 0 ) { style[ '--blocks-engine-carousel-stage-width' ] = stageWidth + 'px'; }
        }
        [ [ 'thumbnailWidth', 'thumbnail-size' ], [ 'thumbnailGap', 'thumbnail-gap' ], [ 'stageGap', 'gap' ] ].forEach( function( pair ) { var value = attributes[ pair[ 0 ] ]; if ( 'string' === typeof value && /^[0-9]+(?:\.[0-9]+)?(?:px|rem|em|%)$/.test( value ) ) style[ '--blocks-engine-carousel-' + pair[ 1 ] ] = value; } );
        if ( attributes.stageMinHeight ) { style = style || {}; style[ '--blocks-engine-carousel-stage-min-height' ] = attributes.stageMinHeight; }
        var carouselClasses = 'blocks-engine-authored-carousel blocks-engine-authored-carousel--items-' + items + ' blocks-engine-authored-carousel--' + presentation + ( attributes.fullBleed ? ' blocks-engine-authored-carousel--full-bleed' : '' ) + thumbnailModifier + ( aspect ? ' blocks-engine-authored-carousel--stage-aspect' : '' ) + ' blocks-engine-authored-carousel--transition-' + normalizedTransition( attributes.transitionStyle );
        if ( 'src-swap' === presentation ) carouselClasses = 'blocks-engine-authored-carousel--src-swap';
        var props = { className: carouselClasses + ( attributes.sourcePresentationClasses ? ' ' + attributes.sourcePresentationClasses : '' ), style: style, role: 'region', 'aria-label': attributes.ariaLabel || 'Carousel', 'aria-roledescription': 'carousel', 'data-wrap': false === attributes.wrap ? 'false' : 'true', 'data-wp-interactive': 'blocks-engine/carousel', 'data-wp-context': JSON.stringify( { index: initial, wrap: false !== attributes.wrap, count: normalizedCount( attributes.slideCount ), visible: items, presentation: presentation, autoplayInterval: Math.max( 0, Math.round( Number( attributes.autoplayInterval ) || 0 ) ), paused: false, playing: Math.max( 0, Math.round( Number( attributes.autoplayInterval ) || 0 ) ) > 0 } ), 'data-wp-init': 'callbacks.init', 'data-wp-on--mouseenter': 'actions.pause', 'data-wp-on--mouseleave': 'actions.resume', 'data-wp-on--focusin': 'actions.pause', 'data-wp-on--focusout': 'actions.resume' };
        if ( attributes.thumbnailsHiddenBelow > 0 ) props[ 'data-carousel-thumbnails-hidden-below' ] = String( Math.round( attributes.thumbnailsHiddenBelow ) );
        if ( false === attributes.showArrows ) props[ 'data-carousel-arrows' ] = 'false';
        if ( false === attributes.keyboard ) props[ 'data-carousel-keyboard' ] = 'false';
        if ( attributes.swipe ) props[ 'data-carousel-swipe' ] = 'true';
        if ( attributes.capturedViews && attributes.capturedViews.length ) props[ 'data-carousel-views' ] = JSON.stringify( attributes.capturedViews );
        if ( attributes.statusFormat ) { var context = JSON.parse( props[ 'data-wp-context' ] ); context.statusFormat = attributes.statusFormat; props[ 'data-wp-context' ] = JSON.stringify( context ); }
        Object.keys( attributes.sourceIdentityAttributes || {} ).forEach( function( name ) { props[ name ] = attributes.sourceIdentityAttributes[ name ]; } );
        if ( attributes.sourceControlArtwork ) { props.className += ' blocks-engine-authored-carousel--source-control-artwork'; }
        if ( attributes.showStatus ) { props.className += ' blocks-engine-authored-carousel--show-status'; }
        if ( attributes.sourceControlTopology ) { props.className += ' blocks-engine-authored-carousel--source-control-topology'; }
        Object.keys( attributes.controlPresentation || {} ).forEach( function( key ) { props.style = props.style || {}; props.style[ '--blocks-engine-carousel-control-' + key ] = attributes.controlPresentation[ key ]; } );
        Object.keys( attributes.sourceCustomProperties || {} ).forEach( function( name ) { props.style = props.style || {}; props.style[ name ] = attributes.sourceCustomProperties[ name ]; } );
        Object.keys( attributes.sourceRootGeometry || {} ).forEach( function( name ) { var value = attributes.sourceRootGeometry[ name ]; if ( -1 === rootGeometryProperties.indexOf( name ) || 'string' !== typeof value || ! geometryValuePattern.test( value.trim() ) ) return; var key = name.replace( /-([a-z])/g, function( _, letter ) { return letter.toUpperCase(); } ); props.style[ key ] = value.trim(); } );
        return props;
    }
    // The saved root carries the source presentation classes; the editor
    // host must sit under them too or source descendant rules miss its slides.
    function editorSourceScope( attributes, child ) {
        var classes = 'string' === typeof attributes.sourcePresentationClasses ? attributes.sourcePresentationClasses.trim() : '';
        if ( ! classes ) return child;
        return createElement( 'div', { className: 'blocks-engine-authored-carousel-editor__source-scope ' + classes, style: { display: 'contents' } }, child );
    }
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: __BLOCK_ATTRIBUTES__,
        supports: { html: false, customClassName: false },
        edit: function( props ) {
            var set = function( key ) { return function( value ) { var update = {}; update[ key ] = value; props.setAttributes( update ); }; };
            return createElement( element.Fragment, null,
                createElement( InspectorControls, null,
                    createElement( components.PanelBody, { title: 'Playback' },
                        createElement( components.SelectControl, {
                            label: 'Transition',
                            value: normalizedTransition( props.attributes.transitionStyle ),
                            options: [ { label: 'Fade', value: 'fade' }, { label: 'Slide', value: 'slide' } ],
                            onChange: set( 'transitionStyle' ),
                            __nextHasNoMarginBottom: true
                        } ),
                        createElement( components.RangeControl, {
                            label: 'Transition duration (ms)',
                            value: normalizedCount( props.attributes.transitionDuration ),
                            min: 0, max: 2000, step: 50,
                            onChange: set( 'transitionDuration' ),
                            __nextHasNoMarginBottom: true
                        } ),
                        createElement( components.RangeControl, {
                            label: 'Autoplay interval (ms, 0 to hold)',
                            value: normalizedCount( props.attributes.autoplayInterval ),
                            min: 0, max: 20000, step: 500,
                            onChange: set( 'autoplayInterval' ),
                            __nextHasNoMarginBottom: true
                        } ),
                        createElement( components.SelectControl, {
                            label: 'Play control position',
                            value: normalizedPlacement( props.attributes.playControlPosition ),
                            options: [
                                { label: 'Top left', value: 'top-left' },
                                { label: 'Top right', value: 'top-right' },
                                { label: 'Bottom left', value: 'bottom-left' },
                                { label: 'Bottom right', value: 'bottom-right' }
                            ],
                            onChange: set( 'playControlPosition' ),
                            __nextHasNoMarginBottom: true
                        } ),
                        createElement( components.ToggleControl, {
                            label: 'Show play control',
                            checked: !! props.attributes.showPlayControl,
                            onChange: set( 'showPlayControl' ),
                            __nextHasNoMarginBottom: true
                        } )
                    ),
                    'slideshow' === props.attributes.presentation && ! props.attributes.sourceControlTopology
                        ? createElement( components.PanelBody, { title: 'Arrows', initialOpen: false },
                            arrowOrientationControls( 'Previous arrow', 'previousControlOrientation', props ),
                            arrowOrientationControls( 'Next arrow', 'nextControlOrientation', props )
                        )
                        : null
                ),
                editorSourceScope( props.attributes, createElement( 'div', blockEditor.useBlockProps( { className: 'blocks-engine-authored-carousel-editor' + ( 'slideshow' === props.attributes.presentation ? ' blocks-engine-authored-carousel-editor--slideshow' : '' ), style: 'slideshow' === props.attributes.presentation && props.attributes.viewportHeight > 0 ? { '--blocks-engine-carousel-height': Math.round( props.attributes.viewportHeight ) + 'px' } : undefined } ), createElement( 'strong', null, props.attributes.ariaLabel || 'Carousel' ), createElement( InnerBlocks, { allowedBlocks: [ 'core/image', 'core/group' ], renderAppender: InnerBlocks.ButtonBlockAppender } ) ) )
            );
        },
        save: function( props ) {
            var dotCount = props.attributes.showDots ? normalizedCount( props.attributes.slideCount ) : 0;
            var thumbnails = normalizedThumbnails( props.attributes.thumbnails );
            var dots = Array.from( { length: dotCount }, function( _, index ) { return createElement( 'button', { key: index, type: 'button', className: 'blocks-engine-authored-carousel__dot', 'aria-label': 'Show slide ' + ( index + 1 ), 'data-carousel-index': String( index ), 'data-wp-on--click': 'actions.goTo' } ); } );
            var previous = createElement( 'button', { type: 'button', className: 'blocks-engine-authored-carousel__previous ' + ( props.attributes.previousControlClasses || '' ) + orientationClasses( props.attributes.previousControlOrientation ), style: orientedControlStyle( props.attributes.previousControlPresentation, props.attributes.previousControlOrientation ), 'data-carousel-previous': 'true', 'data-wp-on--click': 'actions.previous', 'data-wp-bind--disabled': 'state.atStart', 'aria-label': 'Previous slide', dangerouslySetInnerHTML: { __html: controlVisual( props.attributes.previousControlVisual ) } } );
            var next = createElement( 'button', { type: 'button', className: 'blocks-engine-authored-carousel__next ' + ( props.attributes.nextControlClasses || '' ) + orientationClasses( props.attributes.nextControlOrientation ), style: orientedControlStyle( props.attributes.nextControlPresentation, props.attributes.nextControlOrientation ), 'data-carousel-next': 'true', 'data-wp-on--click': 'actions.next', 'data-wp-bind--disabled': 'state.atEnd', 'aria-label': 'Next slide', dangerouslySetInnerHTML: { __html: controlVisual( props.attributes.nextControlVisual ) } } );
            var controlIdentityProps = {};
            Object.keys( props.attributes.sourceControlAttributes || {} ).forEach( function( name ) { controlIdentityProps[ name ] = props.attributes.sourceControlAttributes[ name ]; } );
            var controlsProps = Object.assign( { className: 'blocks-engine-authored-carousel__controls ' + ( props.attributes.sourceControlClasses || '' ), style: 'slideshow' === props.attributes.presentation ? Object.assign( {}, slideshowControlsStyle ) : undefined }, controlIdentityProps );
            var controls = props.attributes.sourceControlTopology
                ? createElement( 'div', Object.assign( { dangerouslySetInnerHTML: { __html: props.attributes.sourceControlTopology } }, controlsProps ) )
                : createElement( 'div', controlsProps, previous, next );
            var stageContent = createElement( 'div', { className: 'blocks-engine-authored-carousel__viewport', tabIndex: 0, 'data-wp-on--keydown': 'actions.keydown' }, createElement( 'div', { className: 'blocks-engine-authored-carousel__track ' + ( props.attributes.stageTrackClassName || '' ) }, createElement( InnerBlocks.Content ) ) );
            var stage = ( props.attributes.stageWrappers || [] ).reduceRight( function( child, wrapper, index ) {
                var wrapperProps = { key: index, className: wrapper.className || undefined, style: inlineStyle( wrapper.style ) };
                Object.keys( wrapper.attributes || {} ).forEach( function( name ) { wrapperProps[ 'tabindex' === name ? 'tabIndex' : name ] = wrapper.attributes[ name ]; } );
                return createElement( 'div', wrapperProps, child );
            }, stageContent );
            stage = createElement( 'div', { className: 'blocks-engine-authored-carousel__source-stage' }, stage );
            if ( 'src-swap' === props.attributes.presentation && props.attributes.srcSwapMarkup ) {
                var sourceMarkup = props.attributes.srcSwapMarkup;
                var marker = '<!-- blocks-engine-src-swap-sequence -->';
                var sourceParts = sourceMarkup.split( marker );
                var sourceNodes = function( html ) {
                    var holder = document.createElement( 'div' );
                    holder.innerHTML = html;
                    var render = function( node, key ) {
                        if ( 8 === node.nodeType ) return null;
                        if ( 3 === node.nodeType ) return node.nodeValue;
                        if ( 1 !== node.nodeType ) return null;
                        var props = { key: key };
                        Array.from( node.attributes ).forEach( function( attribute ) {
                            var name = 'class' === attribute.name ? 'className' : 'viewbox' === attribute.name ? 'viewBox' : 'tabindex' === attribute.name ? 'tabIndex' : attribute.name;
                            if ( 'style' === name ) props.style = inlineStyle( attribute.value );
                            else props[ name ] = attribute.value;
                        } );
                        return createElement.apply( null, [ node.tagName.toLowerCase(), props ].concat( Array.from( node.childNodes ).map( render ) ) );
                    };
                    return Array.from( holder.childNodes ).map( render );
                };
                var authoredChildren = sourceNodes( sourceParts[ 0 ] || '' );
                authoredChildren.push( createElement( 'div', { key: 'sequence', className: 'blocks-engine-authored-carousel__sequence' }, createElement( InnerBlocks.Content ) ) );
                if ( sourceParts.length > 1 && sourceParts[ 1 ] ) authoredChildren = authoredChildren.concat( sourceNodes( sourceParts[ 1 ] ) );
                authoredChildren.push( createElement( 'span', { key: 'status', className: 'blocks-engine-authored-carousel__status', 'aria-live': 'polite', 'aria-atomic': 'true', 'data-wp-text': 'state.statusText' } ) );
                return createElement.apply( null, [ 'div', rootProps( props.attributes ) ].concat( authoredChildren ) );
            }
            return createElement( 'div', rootProps( props.attributes ),
                controls,
                stage,
                dotCount > 0 ? ( props.attributes.sourceDotsMarkup ? createElement( 'div', { dangerouslySetInnerHTML: { __html: props.attributes.sourceDotsMarkup } } ) : createElement( 'div', { className: 'blocks-engine-authored-carousel__dots', role: 'group', 'aria-label': 'Choose slide' }, dots ) ) : null,
                props.attributes.showPlayControl ? createElement( 'button', { type: 'button', className: 'blocks-engine-authored-carousel__playback blocks-engine-authored-carousel__playback--' + normalizedPlacement( props.attributes.playControlPosition ), style: { '--blocks-engine-carousel-control-inset': Math.max( 0, Math.min( 64, Math.round( Number( props.attributes.playControlInset ) || 0 ) ) ) + 'px' }, 'data-wp-on--click': 'actions.toggleAutoplay', 'data-wp-bind--aria-pressed': 'state.playing', 'data-wp-text': 'state.playbackLabel' }, 'Play' ) : null,
                thumbnails.length > 1 ? createElement( 'div', { className: 'blocks-engine-authored-carousel__thumbnails', role: 'group', 'aria-label': 'Choose slide' }, thumbnails.map( function( thumbnail, index ) {
                    return createElement( 'button', { key: index, type: 'button', className: 'blocks-engine-authored-carousel__thumbnail', 'aria-label': 'Show slide ' + ( index + 1 ), 'data-carousel-index': String( index ), 'data-wp-on--click': 'actions.goTo' }, createElement( 'img', { src: thumbnail.url, alt: thumbnail.alt || '', loading: 'lazy', decoding: 'async' } ) );
                } ) ) : null,
                createElement( 'span', { className: 'blocks-engine-authored-carousel__status', 'aria-live': 'polite', 'aria-atomic': 'true', 'data-wp-text': 'state.statusText' } )
            );
        }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.element, window.wp.components );
