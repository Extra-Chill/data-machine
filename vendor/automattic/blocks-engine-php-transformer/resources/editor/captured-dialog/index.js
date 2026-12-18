( function( blocks, blockEditor, element, data ) {
    var createElement = element.createElement;
    var InnerBlocks = blockEditor.InnerBlocks;
    var useBlockProps = blockEditor.useBlockProps;
    var useSelect = data.useSelect;
/* __STYLE_OBJECT__ */
    function dialogProps( attrs ) {
        return { id: attrs.dialogId || undefined, className: attrs.className || undefined, style: styleObject( attrs.sourceStyle ), '__DIALOG_ANCESTOR_UNVERIFIED__': attrs.ancestorUnverified || undefined, 'data-blocks-engine-presentation': attrs.presentation || undefined, 'data-blocks-engine-placement': attrs.placement || undefined, 'aria-label': attrs.ariaLabel || undefined, 'aria-labelledby': attrs.ariaLabelledby || undefined, 'aria-describedby': attrs.ariaDescribedby || undefined, 'data-blocks-engine-triggers': ( attrs.triggerIds || [] ).join( ' ' ) || undefined, 'data-blocks-engine-closers': ( attrs.closerIds || [] ).join( ' ' ) || undefined, 'data-blocks-engine-gallery-selection': attrs.gallerySelection && attrs.gallerySelection.length ? JSON.stringify( attrs.gallerySelection ) : undefined, 'data-blocks-engine-ancestor-state': attrs.ancestorState && attrs.ancestorState.length ? JSON.stringify( attrs.ancestorState ) : undefined, 'data-blocks-engine-resting': attrs.resting || undefined, 'data-blocks-engine-resting-state': attrs.restingState && attrs.restingState.closed ? JSON.stringify( attrs.restingState ) : undefined };
    }
    blocks.registerBlockType( '__BLOCK_NAME__', {
        attributes: __BLOCK_ATTRIBUTES__,
        supports: { html: false, customClassName: false },
        // List View and the toolbar name the dialog by its accessible label;
        // without one the editor falls back to the block title.
        __experimentalLabel: function( attributes ) { return attributes.ariaLabel || undefined; },
        // At rest the dialog takes no canvas space. Its inner blocks stay
        // mounted (so List View still lists them) and show while the dialog
        // or anything inside it is selected.
        edit: function( props ) {
            var clientId = props.clientId;
            var editing = useSelect( function( select ) { var store = select( 'core/block-editor' ); return store.isBlockSelected( clientId ) || store.hasSelectedInnerBlock( clientId, true ); }, [ clientId ] ) || !! props.isSelected;
            return createElement( 'div', useBlockProps( { className: 'blocks-engine-captured-dialog-editor' } ), createElement( 'div', editing ? null : { hidden: true, style: { display: 'none' } }, createElement( InnerBlocks ) ) );
        },
        save: function( props ) { return createElement( props.attributes.tagName === 'div' && props.attributes.presentation === 'dropdown' ? 'div' : 'dialog', dialogProps( props.attributes ), props.attributes.addCloseButton ? createElement( 'button', { type: 'button', 'data-blocks-engine-dialog-close': 'true', 'aria-label': 'Close' }, 'Close' ) : null, createElement( InnerBlocks.Content ) ); }
    } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.element, window.wp.data );
