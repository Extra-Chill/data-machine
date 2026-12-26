( function( blocks, blockEditor, components, element ) {
    var createElement = element.createElement;
    var RichText = blockEditor.RichText;
    var InspectorControls = blockEditor.InspectorControls;
    var MediaUpload = blockEditor.MediaUpload;
    var useBlockProps = blockEditor.useBlockProps;
    var PanelBody = components.PanelBody;
    var TextControl = components.TextControl;
    var TextareaControl = components.TextareaControl;
    var ToggleControl = components.ToggleControl;
    var Button = components.Button;
    var attributes = __BLOCK_ATTRIBUTES__;
    var labelTags = { span: true, strong: true, em: true, b: true, i: true, small: true, mark: true };
/* __ESCAPE_ATTRIBUTE__ */
    function safeHref( value ) { value = String( value || '' ).trim(); if ( ! value || /[\u0000-\u0020\u007f]/.test( value ) ) return ''; var match = /^([a-z][a-z0-9+.-]*):/i.exec( value ); if ( match && [ 'http', 'https', 'mailto', 'tel' ].indexOf( match[ 1 ].toLowerCase() ) < 0 && value.charAt( 0 ) !== '/' && value.charAt( 0 ) !== '#' && value.charAt( 0 ) !== '?' ) return ''; return value; }
    function labelTag( attrs ) { return labelTags[ attrs.labelTag ] ? attrs.labelTag : 'span'; }
    function dataAttributes( bag ) { if ( ! bag ) return ''; return Object.keys( bag ).sort().map( function( name ) { return ' ' + name + '="' + escapeAttribute( bag[ name ] ) + '"'; } ).join( '' ); }
/* __STYLE_OBJECT__ */
    function imageMarkup( attrs ) {
        var output = '<img alt="' + escapeAttribute( attrs.alt || '' ) + '"';
        [ [ 'imageClassName', 'class' ], [ 'decoding', 'decoding' ], [ 'height', 'height' ], [ 'imageId', 'id' ], [ 'loading', 'loading' ], [ 'sizes', 'sizes' ], [ 'src', 'src' ], [ 'srcset', 'srcset' ], [ 'imageTitle', 'title' ], [ 'width', 'width' ], [ 'imageLabelledBy', 'aria-labelledby' ], [ 'imageDescribedBy', 'aria-describedby' ] ].forEach( function( item ) { if ( attrs[ item[ 0 ] ] ) output += ' ' + item[ 1 ] + '="' + escapeAttribute( attrs[ item[ 0 ] ] ) + '"'; } );
        output += dataAttributes( attrs.imageData );
        if ( attrs.imageStyle ) output += ' style="' + escapeAttribute( attrs.imageStyle ) + '"';
        return output + '>';
    }
    function labelMarkup( attrs ) {
        var tag = labelTag( attrs );
        var output = '<' + tag;
        [ [ 'labelClassName', 'class' ], [ 'labelId', 'id' ], [ 'labelTitle', 'title' ], [ 'labelLabelledBy', 'aria-labelledby' ], [ 'labelDescribedBy', 'aria-describedby' ] ].forEach( function( item ) { if ( attrs[ item[ 0 ] ] ) output += ' ' + item[ 1 ] + '="' + escapeAttribute( attrs[ item[ 0 ] ] ) + '"'; } );
        output += dataAttributes( attrs.labelData );
        if ( attrs.labelStyle ) output += ' style="' + escapeAttribute( attrs.labelStyle ) + '"';
        return output + '>' + ( attrs.label || '' ) + '</' + tag + '>';
    }
    function markup( attrs ) {
        var output = '<a';
        [ [ 'className', 'class' ], [ 'href', 'href' ], [ 'anchorId', 'id' ], [ 'linkTarget', 'target' ], [ 'rel', 'rel' ], [ 'ariaLabel', 'aria-label' ], [ 'ariaLabelledBy', 'aria-labelledby' ], [ 'ariaDescribedBy', 'aria-describedby' ], [ 'anchorTitle', 'title' ] ].forEach( function( item ) { if ( attrs[ item[ 0 ] ] ) output += ' ' + item[ 1 ] + '="' + escapeAttribute( attrs[ item[ 0 ] ] ) + '"'; } );
        output += dataAttributes( attrs.anchorData );
        if ( attrs.anchorStyle ) output += ' style="' + escapeAttribute( attrs.anchorStyle ) + '"';
        output += '>';
        var image = imageMarkup( attrs );
        var label = labelMarkup( attrs );
        return output + ( attrs.contentOrder === 'label-first' ? label + image : image + label ) + '</a>';
    }
    function selectMedia( props, media ) {
        var next = { src: media && media.url ? media.url : '', srcset: '', mediaId: media && media.id ? media.id : 0 };
        var classes = String( props.attributes.imageClassName || '' ).split( /\s+/ ).filter( function( name ) { return name && ! /^wp-image-\d+$/.test( name ); } );
        if ( next.mediaId ) classes.push( 'wp-image-' + next.mediaId );
        next.imageClassName = classes.join( ' ' );
        if ( media && typeof media.alt === 'string' && media.alt !== '' ) next.alt = media.alt;
        if ( ! props.attributes.width && media && media.width ) next.width = String( media.width );
        if ( ! props.attributes.height && media && media.height ) next.height = String( media.height );
        props.setAttributes( next );
    }
    function inspector( props ) {
        var attrs = props.attributes;
        return createElement( InspectorControls, null,
            createElement( PanelBody, { title: 'Link' },
                createElement( TextControl, { label: 'URL', value: attrs.href || '', onChange: function( value ) { props.setAttributes( { href: safeHref( value ) } ); } } ),
                createElement( ToggleControl, { label: 'Open in new tab', checked: attrs.linkTarget === '_blank', onChange: function( checked ) { props.setAttributes( { linkTarget: checked ? '_blank' : '' } ); } } ),
                createElement( TextControl, { label: 'Link rel', value: attrs.rel || '', onChange: function( value ) { props.setAttributes( { rel: value } ); } } )
            ),
            createElement( PanelBody, { title: 'Image' },
                createElement( MediaUpload, { onSelect: function( media ) { selectMedia( props, media ); }, allowedTypes: [ 'image' ], value: attrs.mediaId || undefined, render: function( obj ) { return createElement( Button, { variant: 'secondary', onClick: obj.open }, attrs.src ? 'Replace image' : 'Select image' ); } } ),
                createElement( TextControl, { label: 'Alternative text', value: attrs.alt || '', onChange: function( value ) { props.setAttributes( { alt: value } ); } } ),
                createElement( TextControl, { label: 'Width', value: attrs.width || '', onChange: function( value ) { props.setAttributes( { width: value } ); } } ),
                createElement( TextControl, { label: 'Height', value: attrs.height || '', onChange: function( value ) { props.setAttributes( { height: value } ); } } ),
                createElement( TextareaControl, { label: 'Density sources', help: 'srcset candidates, for example mark.png 1x, mark-2x.png 2x', value: attrs.srcset || '', onChange: function( value ) { props.setAttributes( { srcset: value } ); } } ),
                createElement( TextControl, { label: 'Sizes', value: attrs.sizes || '', onChange: function( value ) { props.setAttributes( { sizes: value } ); } } )
            )
        );
    }
    function edit( props ) {
        var attrs = props.attributes;
        var image = createElement( MediaUpload, { onSelect: function( media ) { selectMedia( props, media ); }, allowedTypes: [ 'image' ], value: attrs.mediaId || undefined, render: function( obj ) { return createElement( 'img', { alt: attrs.alt || '', className: attrs.imageClassName || undefined, height: attrs.height || undefined, src: attrs.src || undefined, srcSet: attrs.srcset || undefined, style: styleObject( attrs.imageStyle ), width: attrs.width || undefined, onClick: obj.open } ); } } );
        var label = createElement( RichText, { tagName: labelTag( attrs ), className: attrs.labelClassName || undefined, style: styleObject( attrs.labelStyle ), value: attrs.label || '', allowedFormats: [ 'core/bold', 'core/italic' ], placeholder: 'Label', onChange: function( value ) { props.setAttributes( { label: value } ); } } );
        var children = attrs.contentOrder === 'label-first' ? [ label, image ] : [ image, label ];
        return createElement( element.Fragment, null, inspector( props ), createElement( 'a', useBlockProps( { className: attrs.className || undefined, href: attrs.href || undefined, id: attrs.anchorId || undefined, style: styleObject( attrs.anchorStyle ), target: attrs.linkTarget || undefined, rel: attrs.rel || undefined, 'aria-label': attrs.ariaLabel || undefined, onClick: function( event ) { event.preventDefault(); } } ), children[ 0 ], children[ 1 ] ) );
    }
    function save( props ) { return createElement( element.RawHTML, null, markup( props.attributes ) ); }
    blocks.registerBlockType( '__BLOCK_NAME__', { attributes: attributes, supports: { html: false, customClassName: false }, edit: edit, save: save } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element );
