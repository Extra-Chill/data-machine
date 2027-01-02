    function safeEditorUrl( value, formAction ) {
        function stripControls( url ) {
            return url.replace( /[\u0000-\u001f\u007f]/g, '' ).replace( /^ +| +$/g, '' );
        }
        function allowsScheme( url ) {
            var scheme = /^([a-z][a-z0-9+.-]*):/i.exec( url.replace( / /g, '' ) );
            var allowed = formAction ? /^(?:http|https)$/i : /^(?:http|https|mailto|tel)$/i;
            return ! scheme || ( url.toLowerCase().startsWith( scheme[0].toLowerCase() ) && allowed.test( scheme[1] ) );
        }
        var original = stripControls( String( value || '' ) );
        value = original;
        var previous;
        do {
            previous = value;
            value = value.replace( /&#(?:([0-9]+)|x([a-f0-9]+));/gi, function( entity, decimal, hex ) {
                var code = hex ? parseInt( hex, 16 ) : Number( decimal );
                return code < 32 || code === 127 ? '' : entity;
            } );
            if ( typeof document !== 'undefined' && value.includes( '&' ) ) {
                var decoder = document.createElement( 'textarea' );
                value = value.replace( /&(?:[a-z][a-z0-9]*|#[0-9]+|#x[a-f0-9]+);/gi, function( entity ) {
                    decoder.innerHTML = entity;
                    return decoder.value;
                } );
            }
            value = stripControls( value );
        } while ( value !== previous );
        return allowsScheme( original ) && allowsScheme( value ) ? original : '';
    }
