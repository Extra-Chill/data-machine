( function( blocks, blockEditor, element ) {
    var createElement = element.createElement;
    var RichText = blockEditor.RichText;
    function duration( value ) { value = Number( value ); return Math.min( 600, Math.max( 1, Number.isFinite( value ) ? value : 40 ) ); }
    function items( attributes ) { return Array.isArray( attributes.items ) && attributes.items.length ? attributes.items : [ { content: attributes.content || '', className: '', marker: '' } ]; }
    function safeTokenList( value ) { return ( value || '' ).trim().split( /\s+/ ).filter( function( token ) { return /^[A-Za-z0-9_-]+$/.test( token ); } ).join( ' ' ); }
    function itemTag( item ) { return /^(h[1-6]|p|span)$/.test( item.tagName || '' ) ? item.tagName : 'span'; }
    function itemProps( item, key ) { var props = { key: key, tagName: itemTag( item ), className: item.className || undefined, value: item.content || '' }; if ( item.marker ) { props[ 'data-blocks-engine-richtext-marker' ] = item.marker; } return props; }
    function edit( props ) {
        var authoredItems = items( props.attributes );
        return createElement( 'div', blockEditor.useBlockProps(), authoredItems.map( function( item, index ) {
            return createElement( RichText, { key: index, tagName: item.tagName ? itemTag( item ) : 'p', className: item.className || undefined, value: item.content || '', onChange: function( content ) { var next = authoredItems.slice(); next[ index ] = Object.assign( {}, item, { content: content } ); props.setAttributes( { items: next, content: '' } ); }, allowedFormats: [], placeholder: 'Animated text' } );
        } ) );
    }
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: { content: { type: 'string', default: '' }, items: { type: 'array', default: [] }, sourceClassName: { type: 'string', default: '' }, direction: { type: 'string', default: 'left' }, duration: { type: 'number', default: 40 }, decorative: { type: 'boolean', default: false } },
        supports: { html: false },
        edit: edit,
        save: function( props ) {
            var attributes = props.attributes;
            var direction = 'right' === attributes.direction ? 'right' : 'left';
            var authoredItems = items( attributes );
            var sourceClassName = safeTokenList( attributes.sourceClassName );
            var sequence = function( hidden ) { return createElement( authoredItems.some( function( item ) { return !!item.tagName; } ) ? 'div' : 'span', { className: 'blocks-engine-authored-marquee__content' + ( attributes.items && attributes.items.length ? ' blocks-engine-authored-marquee__content--items' : '' ), 'aria-hidden': hidden ? true : undefined, inert: hidden ? '' : undefined }, authoredItems.map( function( item, index ) { return createElement( RichText.Content, itemProps( item, index ) ); } ) ); };
            return createElement( 'div', { className: 'blocks-engine-authored-marquee' + ( sourceClassName ? ' ' + sourceClassName : '' ), style: { '--blocks-engine-marquee-duration': duration( attributes.duration ) + 's' }, 'data-direction': direction, 'aria-hidden': attributes.decorative ? true : undefined }, createElement( 'div', { className: 'blocks-engine-authored-marquee__viewport' }, createElement( 'div', { className: 'blocks-engine-authored-marquee__track' }, sequence( false ), sequence( true ) ) ) );
        }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.element );
