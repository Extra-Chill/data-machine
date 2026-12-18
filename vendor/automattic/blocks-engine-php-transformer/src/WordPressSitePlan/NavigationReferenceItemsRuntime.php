<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * A shared navigation entity holds one copy of each item. A reference whose
 * items present differently records their classes, anchor presentation and
 * label markup ({@see NavigationEntityProjection::ITEMS_KEY}); while that
 * reference renders, its items take them, in the order the entity's items
 * render. A recorded label applies only while the entity label still reads
 * the same text, so a label edited in the entity keeps its edit.
 */
final class NavigationReferenceItemsRuntime
{
    public static function source(): string
    {
        return str_replace(array('__ITEMS_KEY__', '__DOCUMENT_ID__'), array(NavigationEntityProjection::ITEMS_KEY, ThemeBootstrap::DOCUMENT_ID_EXPRESSION), <<<'PHP'
$blocks_engine_navigation_items = array();
add_filter( 'render_block_data', static function ( array $block ) use ( &$blocks_engine_navigation_items ): array {
    if ( 'core/navigation' === ( $block['blockName'] ?? null ) ) $blocks_engine_navigation_items[] = $block['attrs']['metadata']['__ITEMS_KEY__'] ?? null;
    return $block;
}, 10, 1 );
add_filter( 'render_block_core/navigation', static function ( string $content ) use ( &$blocks_engine_navigation_items ): string {
    array_pop( $blocks_engine_navigation_items );
    return $content;
}, 10, 1 );
add_filter( 'block_core_navigation_render_inner_blocks', static function ( $inner_blocks ) use ( &$blocks_engine_navigation_items ) {
    $presentation = end( $blocks_engine_navigation_items );
    if ( ! is_array( $presentation ) || ! array_is_list( $presentation ) ) return $inner_blocks;
    foreach ( $presentation as $own ) {
        if ( ! is_array( $own ) ) return $inner_blocks;
        foreach ( array( 'className', 'label', 'omitUrl' ) as $key ) {
            if ( array_key_exists( $key, $own ) && ! is_string( $own[ $key ] ) ) return $inner_blocks;
        }
        foreach ( array( 'omit', 'current', 'entity' ) as $key ) {
            if ( array_key_exists( $key, $own ) && ! is_bool( $own[ $key ] ) ) return $inner_blocks;
        }
        if ( ! array_key_exists( 'blocksEngineNavigationAnchor', $own ) ) continue;
        $anchor = $own['blocksEngineNavigationAnchor'];
        if ( ! is_array( $anchor ) ) return $inner_blocks;
        foreach ( array( 'id', 'className', 'style', 'currentStyle', 'itemStyle', 'svg' ) as $key ) {
            if ( array_key_exists( $key, $anchor ) && ! is_string( $anchor[ $key ] ) ) return $inner_blocks;
        }
        if ( array_key_exists( 'labelVisible', $anchor ) && ! is_bool( $anchor['labelVisible'] ) ) return $inner_blocks;
        foreach ( array( 'boxes', 'siblings' ) as $key ) {
            if ( ! array_key_exists( $key, $anchor ) ) continue;
            if ( ! is_array( $anchor[ $key ] ) || ! array_is_list( $anchor[ $key ] ) ) return $inner_blocks;
            foreach ( $anchor[ $key ] as $box ) {
                if ( ! is_array( $box ) || ! in_array( $box['tag'] ?? null, array( 'div', 'span' ), true ) ) return $inner_blocks;
                if ( 'boxes' === $key && ! is_string( $box['marker'] ?? null ) ) return $inner_blocks;
                foreach ( array( 'className', 'style' ) as $field ) {
                    if ( array_key_exists( $field, $box ) && ! is_string( $box[ $field ] ) ) return $inner_blocks;
                }
                if ( array_key_exists( 'after', $box ) && ! is_bool( $box['after'] ) ) return $inner_blocks;
            }
        }
    }
    $items = array();
    $collect = static function ( $blocks ) use ( &$collect, &$items ): void {
        foreach ( $blocks as $block ) {
            if ( in_array( $block->name, array( 'core/navigation-link', 'core/navigation-submenu' ), true ) ) $items[] = $block;
            $collect( $block->inner_blocks );
        }
    };
    $collect( $inner_blocks );
    $text = static function ( string $label ): ?string {
        $normalized = preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        return null === $normalized ? null : trim( $normalized );
    };
    // An edited menu no longer has the recorded items; it keeps its own.
    if ( count( $items ) !== count( $presentation ) ) return $inner_blocks;
    foreach ( $items as $block ) {
        $attrs = $block->parsed_block['attrs'] ?? array();
        if ( ! array_key_exists( 'metadata', $attrs ) ) continue;
        $metadata = $attrs['metadata'];
        if ( ! is_array( $metadata ) || ( array() !== $metadata && array_is_list( $metadata ) ) ) return $inner_blocks;
    }
    // Remove recorded top-level extras before replaying positional presentation.
    // WP_Block_List preserves stored WP_Block instances (and their context).
    if ( array_filter( $presentation, static fn ( array $own ): bool => ! empty( $own['omit'] ) ) ) {
    // Importers rewrite entity URLs to permalinks: a trailing slash or the
    // site's absolute origin still names the recorded destination.
    $site_host = strtolower( (string) parse_url( home_url( '/' ), PHP_URL_HOST ) );
    $destination = static function ( string $url ) use ( $site_host ): string {
        $url = trim( $url );
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) || isset( $parts['fragment'] ) ) return $url;
        $host = strtolower( (string) ( $parts['host'] ?? '' ) );
        if ( '' !== $host && $host !== $site_host ) return '//' . $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . '/' . trim( (string) ( $parts['path'] ?? '' ), '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
        if ( '' === $host && ( isset( $parts['scheme'] ) || '/' !== ( $url[0] ?? '' ) ) ) return $url;
        return '/' . trim( (string) ( $parts['path'] ?? '' ), '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
    };
    $kept = array();
    $kept_presentation = array();
    $position = 0;
    foreach ( $inner_blocks as $block ) {
        $descendants = array();
        $visit = static function ( $node ) use ( &$visit, &$descendants ): void {
            if ( in_array( $node->name, array( 'core/navigation-link', 'core/navigation-submenu' ), true ) ) $descendants[] = $node;
            foreach ( $node->inner_blocks as $child ) $visit( $child );
        };
        $visit( $block );
        $length = count( $descendants );
        $own = $presentation[ $position ] ?? array();
        $attrs = $block->parsed_block['attrs'] ?? array();
        $omit = ! empty( $own['omit'] ) && isset( $own['label'], $own['omitUrl'] )
            && is_string( $attrs['label'] ?? null ) && $text( $attrs['label'] ) === $own['label']
            && $destination( is_string( $attrs['url'] ?? null ) ? $attrs['url'] : '' ) === $destination( $own['omitUrl'] );
        if ( ! $omit ) {
            $kept[] = $block;
            array_push( $kept_presentation, ...array_slice( $presentation, $position, $length ) );
        }
        $position += $length;
    }
    $inner_blocks = new WP_Block_List( $kept );
    $presentation = $kept_presentation;
    $items = array();
    $collect( $inner_blocks );
    }
    $document = __DOCUMENT_ID__;
    $served = apply_filters( 'blocks_engine_served_route', is_front_page() ? '/' : ( 0 !== $document && 'page' === get_post_type( $document ) ? '/' . trim( (string) get_page_uri( $document ), '/' ) : null ), $document );
    foreach ( $items as $position => $block ) {
        $own = $presentation[ $position ];
        if ( ! empty( $own['omit'] ) ) continue; // Owner edits fail open, with entity presentation.
        $attrs = $block->parsed_block['attrs'] ?? array();
        $label = is_string( $own['label'] ?? null ) ? $text( $own['label'] ) : null;
        $replace_label = null !== $label && is_string( $attrs['label'] ?? null ) && $label === $text( $attrs['label'] );
        // The recorded presentation holds the state the item was captured in.
        // Served in the other state, the item keeps the entity's presentation,
        // which the navigation's current and resting rules complete.
        $url = is_string( $attrs['url'] ?? null ) ? trim( $attrs['url'] ) : '';
        $current = ( is_string( $attrs['className'] ?? null ) && str_contains( $attrs['className'], 'blocks-engine-current-navigation-item' ) )
            || ( null !== $served && '' !== $url && '/' === $url[0] && ( 1 === strlen( $url ) || '/' !== $url[1] ) && ! str_contains( $url, '#' ) && '/' . trim( (string) parse_url( $url, PHP_URL_PATH ), '/' ) === $served );
        // An item recorded as its reference's own pre-fold entity presentation renders in either state.
        if ( $current !== ! empty( $own['current'] ) && empty( $own['entity'] ) ) {
            // Captured resting and served current, the item still renders its
            // reference's design: anchor boxes, siblings and label markup are
            // styled only by that design's stylesheet, while the entity's
            // classes carry the state its current rules complete. The two
            // agree when the entity's copy is this reference's design.
            if ( ! $current || ! empty( $own['current'] ) ) continue;
            if ( is_array( $own['blocksEngineNavigationAnchor'] ?? null ) ) {
                $entity_anchor = is_array( $attrs['metadata']['blocksEngineNavigationAnchor'] ?? null ) ? $attrs['metadata']['blocksEngineNavigationAnchor'] : array();
                $attrs['metadata']['blocksEngineNavigationAnchor'] = array_diff_key( $own['blocksEngineNavigationAnchor'], array( 'className' => true, 'style' => true ) ) + array_intersect_key( $entity_anchor, array( 'className' => true, 'style' => true ) );
            }
            if ( $replace_label ) $attrs['label'] = $own['label'];
            $block->parsed_block['attrs'] = $attrs;
            unset( $block->attributes );
            continue;
        }
        unset( $attrs['className'], $attrs['metadata']['blocksEngineNavigationAnchor'] );
        if ( is_string( $own['className'] ?? null ) ) $attrs['className'] = $own['className'];
        if ( is_array( $own['blocksEngineNavigationAnchor'] ?? null ) ) $attrs['metadata']['blocksEngineNavigationAnchor'] = $own['blocksEngineNavigationAnchor'];
        if ( $replace_label ) $attrs['label'] = $own['label'];
        $block->parsed_block['attrs'] = $attrs;
        unset( $block->attributes );
    }
    return $inner_blocks;
}, 10, 1 );
unset( $blocks_engine_navigation_items );
PHP);
    }
}
