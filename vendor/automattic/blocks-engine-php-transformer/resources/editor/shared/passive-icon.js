    var iconPolicy = __PASSIVE_ICON_POLICY__;
    function safeIcon( value ) {
        value = String( value || '' ).trim();
        if ( ! value || /<\?|<!/.test( value ) || typeof DOMParser === 'undefined' ) return '';
        var image = typeof allowImageIcon !== 'undefined' && allowImageIcon && /^<img\b/i.test( value );
        var xml = image ? value.replace( /([^/])>$/, '$1/>' ) : value;
        var document = new DOMParser().parseFromString( xml, 'application/xml' );
        var root = document.documentElement;
        if ( ! root || root.tagName.toLowerCase() !== ( image ? 'img' : 'svg' ) ) return '';
        var attributes = image ? iconPolicy.imageAttributes : iconPolicy.attributes;
        var elements = [ root ].concat( Array.from( root.getElementsByTagName( '*' ) ) );
        return elements.every( function( node ) {
            if ( image ? node.hasChildNodes() : ! iconPolicy.tags.includes( node.tagName.toLowerCase() ) ) return false;
            return Array.from( node.attributes ).every( function( attribute ) {
                if ( attribute.namespaceURI === 'http://www.w3.org/2000/xmlns/' ) return true;
                var name = attribute.name.toLowerCase();
                var text = attribute.value;
                if ( ! attributes.includes( name ) && ! /^(?:aria|data)-[a-z0-9_-]+$/.test( name ) ) return false;
                if ( name === 'src' && ( ! text || text !== safeEditorUrl( text ) ) ) return false;
                return ! iconPolicy.paint.includes( name ) || ! /[\\]|\/\*|url\s*\(/i.test( text ) || /^url\(#[a-z0-9_.:-]+\)$/i.test( text.trim() );
            } );
        } ) ? value : '';
    }
