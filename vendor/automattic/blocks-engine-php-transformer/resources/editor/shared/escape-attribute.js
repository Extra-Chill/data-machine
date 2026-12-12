    function escapeAttribute( value ) {
        return String( value == null ? '' : value )
            .replace( /&/g, '&amp;' )
            .replace( /"/g, '&quot;' )
            .replace( /'/g, '&#039;' )
            .replace( /</g, '&lt;' )
            .replace( />/g, '&gt;' );
    }
