    function styleObject( value ) {
        if ( ! value ) {
            return undefined;
        }
        return String( value ).split( ';' ).reduce( function( output, declaration ) {
            var separator = declaration.indexOf( ':' );
            if ( separator < 1 ) {
                return output;
            }
            var name = declaration.slice( 0, separator ).trim();
            var property = name.indexOf( '--' ) === 0 ? name : name.replace( /-([a-z])/g, function( _, letter ) {
                return letter.toUpperCase();
            } );
            output[ property ] = declaration.slice( separator + 1 ).trim();
            return output;
        }, {} );
    }
