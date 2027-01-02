<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Keep link and submenu toggle presentation on Core's content, not its LI. */
final class NavigationAnchorRuntime
{
    /**
     * The engine marker test this runtime emits, and its form in a bootstrap
     * whose classes ClassPublisher published: the marker, published in the
     * block's attributes, is tested against every internal hook mapped to it.
     */
    public const PUBLISHED_CLASS_MATCHERS = array(
        "preg_match( '/^blocks-engine-navigation-box-[a-f0-9]{12}-\\d+\$/D', \$box['marker'] )" => "__PUBLISHED___matches_engine_class( '/^blocks-engine-navigation-box-[a-f0-9]{12}-\\d+\$/D', \$box['marker'] )",
    );

    /**
     * Retained native labels use the same served-route ownership as menu links,
     * as do the list items of a dialog's menu: each item's first link is its own.
     * A paragraph of menu links binds each link to itself.
     */
    public static function retainedLabelSource(): string
    {
        return <<<'PHP'
add_filter( 'render_block', static function ( string $content, array $block ) use ( $blocks_engine_route_attribute ): string {
    // A generated component or an HTML block keeps a whole menu as markup: each
    // bound item resolves against its own link rather than the block's first link.
    $component = is_string( $block['attrs']['content'] ?? null ) || 'core/html' === ( $block['blockName'] ?? null );
    $own = $component || 'core/paragraph' === ( $block['blockName'] ?? null );
    if ( ! $own && ! isset( $block['attrs']['labelMarkup'] ) && ! isset( $block['attrs']['label'] ) && 'core/list-item' !== ( $block['blockName'] ?? null ) ) return $content;
    if ( ! str_contains( $content, 'data-blocks-engine-route-state' ) ) return $content;
    // Pass one reads where each tag sits relative to the links.
    $links = new WP_HTML_Tag_Processor( $content ); $tags = array(); $first = null;
    while ( $links->next_tag() ) {
        $href = 'A' === $links->get_tag() ? (string) $links->get_attribute( 'href' ) : null;
        $tags[] = $href;
        if ( null === $first && null !== $href ) $first = $href;
    }
    $document = get_queried_object_id();
    $served = is_front_page() ? '/' : ( $document ? ( 'page' === get_post_type( $document ) ? '/' . trim( (string) get_page_uri( $document ), '/' ) : '/' . trim( (string) parse_url( (string) get_permalink( $document ), PHP_URL_PATH ), '/' ) ) : null );
    $is_current = static fn ( ?string $url ): bool => null !== $url && '' !== $url && '/' === $url[0] && ! str_starts_with( $url, '//' ) && ! str_contains( $url, '#' ) && null !== $served && '/' . trim( (string) parse_url( $url, PHP_URL_PATH ), '/' ) === $served;
    $processor = new WP_HTML_Tag_Processor( $content ); $position = -1;
    while ( $processor->next_tag() ) {
        ++$position;
        $binding = json_decode( (string) $processor->get_attribute( 'data-blocks-engine-route-state' ), true );
        if ( ! is_array( $binding ) ) continue;
        $url = $own ? ( $tags[ $position ] ?? null ) : $first;
        if ( $own && 'next' === ( $binding['link'] ?? null ) ) for ( $url = null, $next = $position + 1; $next < count( $tags ) && null === $url; ++$next ) $url = $tags[ $next ];
        if ( $own && 'previous' === ( $binding['link'] ?? null ) ) for ( $url = null, $previous = $position - 1; $previous >= 0 && null === $url; --$previous ) $url = $tags[ $previous ];
        $current = $is_current( $url );
        $state = $binding[ $current ? 'current' : 'rest' ] ?? array();
        $routes = $binding['routes'] ?? array();
        $route = is_array( $routes ) ? ( $routes[ $served ?? '' ] ?? array() ) : null;
        if ( is_array( $state ) && is_array( $route ) ) foreach ( array_replace( $state, $route ) as $name => $value ) {
            if ( ! $blocks_engine_route_attribute( $name ) ) continue;
            // Null represents an intentionally absent attribute in the capture.
            if ( null === $value ) $processor->remove_attribute( $name );
            elseif ( is_string( $value ) ) {
                if ( 'style' === $name && '' !== $value && '' === ( $value = safecss_filter_attr( $value ) ) ) continue;
                $processor->set_attribute( $name, $value );
            }
        }
        $processor->remove_attribute( 'data-blocks-engine-route-state' );
    }
    return $processor->get_updated_html();
}, 10, 2 );
PHP;
    }

    public static function source(bool $hasDecorations = false, bool $hasSubmenuArtwork = false): string
    {
        $source = <<<'PHP'
$blocks_engine_navigation_anchor = static function ( string $content, array $block ): string {
    $presentation = $block['attrs']['metadata']['blocksEngineNavigationAnchor'] ?? null;
    if ( ! is_array( $presentation ) ) return $content;
    $original = $content;
    $processor = new WP_HTML_Tag_Processor( $content );
    // Both linked submenus and URL-less label buttons carry Core's content class.
    // Stop at the parent's content, before any nested navigation item.
    if ( $processor->next_tag( array( 'class_name' => 'wp-block-navigation-item__content' ) ) ) {
        if ( is_string( $presentation['id'] ?? null ) && preg_match( '/^[A-Za-z][A-Za-z0-9_.:-]*$/D', $presentation['id'] ) ) $processor->set_attribute( 'id', $presentation['id'] );
        $classes = preg_split( '/\s+/', trim( is_string( $presentation['className'] ?? null ) ? $presentation['className'] : '' ) );
        if ( false === $classes ) return $original;
        foreach ( $classes as $class ) {
            if ( '' !== $class ) $processor->add_class( $class );
        }
        $existing = $processor->get_attribute( 'style' );
        // The current-item filter has marked the served route's link by now.
        $style = 'page' === $processor->get_attribute( 'aria-current' ) && is_string( $presentation['currentStyle'] ?? null ) ? $presentation['currentStyle'] : ( $presentation['style'] ?? null );
        if ( is_string( $style ) && '' !== $style ) $processor->set_attribute( 'style', ( is_string( $existing ) ? $existing . ';' : '' ) . safecss_filter_attr( $style ) );
    }
    $content = $processor->get_updated_html();
    if ( is_string( $presentation['svg'] ?? null ) && '' !== $presentation['svg'] ) {
        $attributes = array_fill_keys( array( 'xmlns', 'xmlns:xlink', 'href', 'xlink:href', 'width', 'height', 'viewbox', 'fill', 'fill-rule', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-opacity', 'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'points', 'transform', 'class', 'style' ), true );
        $svg = wp_kses( $presentation['svg'], array_fill_keys( array( 'svg', 'div', 'span', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'use' ), $attributes ) );
        if ( str_contains( $svg, '<svg' ) ) {
            $svg = preg_replace( '/<svg\b/', '<svg aria-hidden="true" focusable="false"', $svg, 1 );
            if ( null === $svg ) return $original;
            // An icon-only anchor's label is its hidden accessible name; an
            // icon beside visible text keeps that text painted after it.
            $visible = true === ( $presentation['labelVisible'] ?? null );
            $content = preg_replace_callback( '/(<span\b[^>]*\bclass="[^"]*\bwp-block-navigation-item__label\b[^"]*"[^>]*>)(.*?)(<\/span>)/s', static function ( array $match ) use ( $svg, $visible ): string {
                return $svg . ( $visible ? $match[1] : '<span class="wp-block-navigation-item__label" style="font-size:0;line-height:0">' ) . $match[2] . $match[3];
            }, $content, 1 );
            if ( null === $content ) return $original;
        }
    }
__NAVIGATION_LABEL_DECORATIONS____NAVIGATION_SUBMENU_ARTWORK__    if ( is_string( $presentation['itemStyle'] ?? null ) && '' !== $presentation['itemStyle'] ) {
        $item = new WP_HTML_Tag_Processor( $content );
        if ( $item->next_tag( array( 'tag_name' => 'LI', 'class_name' => 'wp-block-navigation-item' ) ) ) {
            $existing = $item->get_attribute( 'style' );
            $item->set_attribute( 'style', safecss_filter_attr( $presentation['itemStyle'] ) . ( is_string( $existing ) ? ';' . $existing : '' ) );
        }
        $content = $item->get_updated_html();
    }
    $open = ''; $close = '';
    foreach ( is_array( $presentation['boxes'] ?? null ) ? $presentation['boxes'] : array() as $box ) {
        if ( ! is_array( $box ) || ! in_array( $box['tag'] ?? null, array( 'div', 'span' ), true ) || ! is_string( $box['marker'] ?? null ) || ! preg_match( '/^blocks-engine-navigation-box-[a-f0-9]{12}-\d+$/D', $box['marker'] ) ) return $original;
        $style = is_string( $box['style'] ?? null ) ? safecss_filter_attr( $box['style'] ) : '';
        $classes = $box['marker'] . ( is_string( $box['className'] ?? null ) ? ' ' . $box['className'] : '' );
        $open .= '<' . $box['tag'] . ' class="' . esc_attr( $classes ) . '"' . ( '' === $style ? '' : ' style="' . esc_attr( $style ) . '"' ) . '>';
        $close = '</' . $box['tag'] . '>' . $close;
    }
    if ( '' === $open ) return $content;
    $before = ''; $after = '';
    foreach ( is_array( $presentation['siblings'] ?? null ) ? $presentation['siblings'] : array() as $sibling ) {
        if ( ! is_array( $sibling ) || ! in_array( $sibling['tag'] ?? null, array( 'div', 'span' ), true ) ) continue;
        $class = is_string( $sibling['className'] ?? null ) ? $sibling['className'] : '';
        $style = is_string( $sibling['style'] ?? null ) ? safecss_filter_attr( $sibling['style'] ) : '';
        $html = '<' . $sibling['tag'] . ' class="' . esc_attr( $class ) . '" style="' . esc_attr( $style ) . '"></' . $sibling['tag'] . '>';
        if ( true === ( $sibling['after'] ?? null ) ) $after .= $html; else $before .= $html;
    }
    $open = $before . $open;
    $close .= $after;
    return preg_replace_callback( '/(<(a|button)\b[^>]*\bclass="[^"]*\bwp-block-navigation-item__content\b[^"]*"[^>]*>.*?<\/\2>)/s', static fn ( array $match ): string => $open . $match[1] . $close, $content, 1 ) ?? $original;
};
add_filter( 'render_block_core/navigation-link', $blocks_engine_navigation_anchor, 10, 2 );
add_filter( 'render_block_core/navigation-submenu', $blocks_engine_navigation_anchor, 10, 2 );
unset( $blocks_engine_navigation_anchor );
PHP;

        return strtr($source, array(
            '__NAVIGATION_LABEL_DECORATIONS__' => $hasDecorations ? self::decorationSource() . "\n" : '',
            '__NAVIGATION_SUBMENU_ARTWORK__' => $hasSubmenuArtwork ? self::submenuArtworkSource() . "\n" : '',
        ));
    }

    private static function submenuArtworkSource(): string
    {
        return <<<'PHP'
    if ( 'core/navigation-submenu' === ( $block['blockName'] ?? null ) && is_string( $presentation['submenuIcon'] ?? null ) ) {
        $attributes = array_fill_keys( array( 'width', 'height', 'viewbox', 'fill', 'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'points', 'transform', 'class', 'aria-hidden' ), true );
        $artwork = wp_kses( $presentation['submenuIcon'], array_fill_keys( array( 'svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon' ), $attributes ) );
        // Replace only this parent's icon, not the first nested submenu's.
        $end = strpos( $content, '<ul' );
        $head = false === $end ? $content : substr( $content, 0, $end );
        if ( str_starts_with( $artwork, '<svg' ) ) {
            // Core renders a sibling span for a URL-less parent, or a
            // separate toggle button for a linked parent.
            $head = preg_replace_callback( '/(<(?:span|button)\b[^>]*\bclass="[^"]*\bwp-block-navigation__submenu-icon\b[^"]*"[^>]*>)\s*<svg\b[^>]*>.*?<\/svg>/s', static fn ( array $match ): string => $match[1] . $artwork, $head, 1 ) ?? $head;
            $content = $head . ( false === $end ? '' : substr( $content, $end ) );
        }
    }
PHP;
    }

    private static function decorationSource(): string
    {
        return <<<'PHP'
    if ( is_array( $presentation['decorations'] ?? null ) ) {
        $before = ''; $after = '';
        foreach ( $presentation['decorations'] as $decoration ) {
            if ( ! is_array( $decoration ) || ! in_array( $decoration['tag'] ?? null, array( 'div', 'span' ), true ) ) continue;
            $class = is_string( $decoration['className'] ?? null ) ? $decoration['className'] : '';
            $style = is_string( $decoration['style'] ?? null ) ? safecss_filter_attr( $decoration['style'] ) : '';
            $tag = $decoration['tag'];
            $html = '<' . $tag . ' aria-hidden="true" class="' . esc_attr( $class ) . '"' . ( '' === $style ? '' : ' style="' . esc_attr( $style ) . '"' ) . '></' . $tag . '>';
            if ( true === ( $decoration['after'] ?? null ) ) $after .= $html; else $before .= $html;
        }
        $content = preg_replace_callback( '/(<a\b[^>]*\bclass="[^"]*\bwp-block-navigation-item__content\b[^"]*"[^>]*>)(.*?)(<\/a>)/s', static fn ( array $match ): string => $match[1] . $before . $match[2] . $after . $match[3], $content, 1 ) ?? $content;
    }
PHP;
    }
}
