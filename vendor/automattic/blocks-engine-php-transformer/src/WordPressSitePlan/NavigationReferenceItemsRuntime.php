<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * A shared navigation entity holds one copy of each item. A reference whose
 * items present differently records their classes, anchor presentation,
 * typography and label markup ({@see NavigationEntityProjection::ITEMS_KEY});
 * while that reference renders, its items take them.
 *
 * Each entity item names its place in that record
 * ({@see NavigationEntityProjection::ITEM_KEY}), so an edited menu keeps the
 * design of the items it still has. An item without a place was added by the
 * owner and takes the resting design of its nearest sibling. An entity without
 * any places is matched in order while its item count is unchanged; once
 * edited, by recorded label, else by the closest resting design.
 *
 * Recorded label markup wraps the entity's own text, and recorded typography
 * applies only where the entity item states none, so an item edited in the
 * entity keeps its edit.
 */
final class NavigationReferenceItemsRuntime
{
    public static function source(): string
    {
        return str_replace(array('__ITEMS_KEY__', '__ITEM_KEY__', '__DOCUMENT_ID__'), array(NavigationEntityProjection::ITEMS_KEY, NavigationEntityProjection::ITEM_KEY, ThemeBootstrap::DOCUMENT_ID_EXPRESSION), <<<'PHP'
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
    if ( null !== $presentation && ( ! is_array( $presentation ) || ! array_is_list( $presentation ) ) ) return $inner_blocks;
    foreach ( $presentation ?? array() as $own ) {
        if ( ! is_array( $own ) ) return $inner_blocks;
        foreach ( array( 'className', 'label', 'omitUrl' ) as $key ) {
            if ( array_key_exists( $key, $own ) && ! is_string( $own[ $key ] ) ) return $inner_blocks;
        }
        foreach ( array( 'omit', 'current', 'entity', 'section' ) as $key ) {
            if ( array_key_exists( $key, $own ) && ! is_bool( $own[ $key ] ) ) return $inner_blocks;
        }
        if ( array_key_exists( 'typography', $own ) && ( ! is_array( $own['typography'] ) || $own['typography'] !== array_filter( $own['typography'], 'is_string' ) ) ) return $inner_blocks;
        if ( array_key_exists( 'submenu', $own ) && ( ! is_array( $own['submenu'] ) || ! is_string( $own['submenu']['className'] ?? '' ) ) ) return $inner_blocks;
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
    $collect = static function ( $blocks, int $depth = 0, int $parent = -1 ) use ( &$collect, &$items ): void {
        foreach ( $blocks as $block ) {
            $is_item = in_array( $block->name, array( 'core/navigation-link', 'core/navigation-submenu' ), true );
            $index = $is_item ? count( $items ) : $parent;
            if ( $is_item ) $items[] = array( 'block' => $block, 'attrs' => $block->parsed_block['attrs'] ?? array(), 'depth' => $depth, 'parent' => $parent );
            $collect( $block->inner_blocks, $depth + (int) $is_item, $index );
        }
    };
    $collect( $inner_blocks );
    $placed = false;
    foreach ( $items as $item ) {
        if ( ! array_key_exists( 'metadata', $item['attrs'] ) ) continue;
        $metadata = $item['attrs']['metadata'];
        if ( ! is_array( $metadata ) || ( array() !== $metadata && array_is_list( $metadata ) ) ) return $inner_blocks;
        if ( is_array( $metadata['__ITEM_KEY__'] ?? null ) ) $placed = true;
    }
    // A reference that records nothing presents the entity's own items.
    if ( null === $presentation && ! $placed ) return $inner_blocks;
    $text = static function ( string $label ): ?string {
        $normalized = preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        return null === $normalized ? null : trim( $normalized );
    };
    // Importers rewrite entity URLs to permalinks: a trailing slash or the
    // site's absolute origin still names the recorded destination.
    $destination = static function ( string $url ): string {
        $url = trim( $url );
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) || isset( $parts['fragment'] ) ) return $url;
        $host = strtolower( (string) ( $parts['host'] ?? '' ) );
        if ( '' !== $host && $host !== strtolower( (string) parse_url( home_url( '/' ), PHP_URL_HOST ) ) ) return '//' . $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . '/' . trim( (string) ( $parts['path'] ?? '' ), '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
        if ( '' === $host && ( isset( $parts['scheme'] ) || '/' !== ( $url[0] ?? '' ) ) ) return $url;
        return '/' . trim( (string) ( $parts['path'] ?? '' ), '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
    };
    $omits = static fn ( array $own, array $attrs ): bool => ! empty( $own['omit'] ) && isset( $own['label'], $own['omitUrl'] )
        && is_string( $attrs['label'] ?? null ) && $text( $attrs['label'] ) === $own['label']
        && $destination( is_string( $attrs['url'] ?? null ) ? $attrs['url'] : '' ) === $destination( $own['omitUrl'] );
    // Item index => recorded position. A design that is only similar, not the
    // item's own, is marked: it does not bring its fixed width.
    $match = array();
    $similar = array();
    if ( $placed ) {
        foreach ( $items as $index => $item ) {
            $place = $item['attrs']['metadata']['__ITEM_KEY__'] ?? null;
            $position = is_array( $place ) && is_int( $place['position'] ?? null ) && $item['depth'] === ( $place['depth'] ?? null ) ? $place['position'] : null;
            // A duplicated item carries its original's place: the copy is an added item.
            if ( null === $position || in_array( $position, $match, true ) || ( null !== $presentation && ! isset( $presentation[ $position ] ) ) ) continue;
            $match[ $index ] = $position;
        }
        if ( null === $presentation && count( $match ) === count( $items ) ) return $inner_blocks;
    } elseif ( count( $items ) === count( $presentation ) ) {
        $match = array_keys( $items );
    } else {
        $classes = static fn ( array $source ): array => preg_split( '/\s+/', is_string( $source['className'] ?? null ) ? $source['className'] : '', -1, PREG_SPLIT_NO_EMPTY ) ?: array();
        foreach ( $items as $index => $item ) {
            $closest = null;
            foreach ( $presentation as $position => $own ) {
                $named = ! empty( $own['omit'] ) ? $omits( $own, $item['attrs'] ) : isset( $own['label'] ) && is_string( $item['attrs']['label'] ?? null ) && $text( $own['label'] ) === $text( $item['attrs']['label'] );
                if ( ! $named && ( ! empty( $own['omit'] ) || ! empty( $own['current'] ) ) ) continue;
                $shared = count( array_intersect( $classes( $own ), $classes( $item['attrs'] ) ) );
                if ( ! $named && 0 === $shared ) continue;
                // By name, then by shared classes, a design that names no other item, and place.
                $rank = array( ! $named, -$shared, isset( $own['label'] ), abs( $position - $index ) );
                if ( null !== $closest && $rank >= $closest ) continue;
                $closest = $rank;
                $match[ $index ] = $position;
                $similar[ $index ] = ! $named;
            }
        }
    }
    // Remove recorded top-level extras, with their descendants.
    // WP_Block_List preserves stored WP_Block instances (and their context).
    $omitted = array();
    foreach ( $items as $index => $item ) {
        if ( isset( $omitted[ $item['parent'] ] ) || ( -1 === $item['parent'] && isset( $match[ $index ] ) && $omits( $presentation[ $match[ $index ] ] ?? array(), $item['attrs'] ) ) ) $omitted[ $index ] = $item['block'];
    }
    if ( array() !== $omitted ) {
        $kept = array();
        foreach ( $inner_blocks as $block ) if ( ! in_array( $block, $omitted, true ) ) $kept[] = $block;
        $inner_blocks = new WP_Block_List( $kept );
    }
    $without_width = static function ( array $anchor ): array {
        if ( isset( $anchor['itemStyle'] ) ) $anchor['itemStyle'] = preg_replace( '/(^|;)\s*width\s*:[^;]*/i', '$1width:auto !important', $anchor['itemStyle'] ) ?? $anchor['itemStyle'];
        return $anchor;
    };
    // The entity's text, in the markup recorded around a label.
    $wrap = static function ( string $markup, string $label ): string {
        $parts = preg_split( '/(<[^>]*>)/', $markup, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array();
        $runs = array_keys( array_filter( $parts, static fn ( string $part ): bool => '' !== trim( $part ) && '<' !== $part[0] ) );
        if ( 1 !== count( $runs ) ) return $label;
        $parts[ $runs[0] ] = preg_replace( '/<\/?span\b[^>]*>/i', '', $label ) ?? $label;
        return implode( '', $parts );
    };
    $document = __DOCUMENT_ID__;
    $served = apply_filters( 'blocks_engine_served_route', is_front_page() ? '/' : ( 0 !== $document && 'page' === get_post_type( $document ) ? '/' . trim( (string) get_page_uri( $document ), '/' ) : null ), $document );
    foreach ( $items as $index => $item ) {
        if ( isset( $omitted[ $index ] ) ) continue;
        $block = $item['block'];
        $attrs = $item['attrs'];
        $own = isset( $match[ $index ] ) ? ( $presentation[ $match[ $index ] ] ?? null ) : null;
        if ( isset( $match[ $index ] ) && ( null === $own || ( ! empty( $own['omit'] ) && ! $placed ) ) ) continue; // Owner edits fail open, with entity presentation.
        $added = null === $own || ! empty( $own['omit'] );
        if ( $added ) {
            // An added item takes the resting design of its nearest sibling,
            // without what names that sibling: its ids, artwork and width.
            $nearest = null;
            foreach ( $match as $other => $position ) {
                $recorded = $presentation[ $position ] ?? array();
                if ( $items[ $other ]['depth'] !== $item['depth'] || ! empty( $recorded['omit'] ) || ! empty( $recorded['current'] ) ) continue;
                $rank = array( $items[ $other ]['parent'] !== $item['parent'], $items[ $other ]['block']->name !== $block->name, abs( $other - $index ), $other );
                if ( null === $nearest || $rank < $nearest ) $nearest = $rank;
            }
            if ( null === $nearest ) continue;
            $sibling = $items[ $nearest[3] ]['attrs'];
            $own = null === $presentation ? array( 'entity' => true ) + array_filter( array( 'className' => $sibling['className'] ?? null, 'label' => $sibling['label'] ?? null ), 'is_string' ) + array_filter( array( 'blocksEngineNavigationAnchor' => $sibling['metadata']['blocksEngineNavigationAnchor'] ?? null ), 'is_array' ) : $presentation[ $match[ $nearest[3] ] ];
            $unnamed = static fn ( $anchor ): array => $without_width( array_diff_key( is_array( $anchor ) ? $anchor : array(), array( 'id' => true, 'svg' => true, 'labelVisible' => true ) ) );
            // Classes on a moved or copied item are its old place's design.
            $authored = isset( $attrs['metadata']['__ITEM_KEY__'] ) || ! is_string( $attrs['className'] ?? null ) ? '' : ' ' . $attrs['className'];
            $own['className'] = trim( ( $own['className'] ?? '' ) . $authored );
            $own['blocksEngineNavigationAnchor'] = $unnamed( $own['blocksEngineNavigationAnchor'] ?? null );
            if ( isset( $own['label'] ) ) $own['label'] = preg_replace( '/(<[^>]*?)\sid\s*=\s*(?:"[^"]*"|\'[^\']*\')/i', '$1', $own['label'] ) ?? $own['label'];
            $attrs['className'] = trim( ( is_string( $sibling['className'] ?? null ) ? $sibling['className'] : '' ) . $authored );
            $attrs['metadata']['blocksEngineNavigationAnchor'] = $unnamed( $sibling['metadata']['blocksEngineNavigationAnchor'] ?? null );
            // A copy is current where its own link is, not where its original was.
            if ( in_array( $attrs['metadata']['__ITEM_KEY__']['position'] ?? null, $match, true ) ) unset( $attrs['metadata']['blocksEngineCurrentSources'] );
            if ( is_array( $attrs['style'] ?? array() ) && is_array( $attrs['style']['typography'] ?? array() ) && is_array( $sibling['style']['typography'] ?? null ) ) $own['typography'] = ( $own['typography'] ?? array() ) + $sibling['style']['typography'];
        }
        // This menu's own answer to whether the parent of the served page is current.
        if ( isset( $own['section'] ) && ! $added ) {
            if ( $own['section'] ) $attrs['metadata']['blocksEngineCurrentSection'] = true;
            else unset( $attrs['metadata']['blocksEngineCurrentSection'] );
            $block->parsed_block['attrs'] = $attrs;
            unset( $block->attributes );
        }
        // Typography rests in either state, as the entity's own would.
        if ( isset( $own['typography'] ) && is_array( $attrs['style'] ?? array() ) && is_array( $attrs['style']['typography'] ?? array() ) ) {
            $attrs['style']['typography'] = ( $attrs['style']['typography'] ?? array() ) + array_diff_key( $own['typography'], array_intersect_key( $attrs, array( 'fontSize' => true, 'fontFamily' => true ) ) );
            $block->parsed_block['attrs'] = $attrs;
            unset( $block->attributes );
        }
        $label = is_string( $own['label'] ?? null ) ? $text( $own['label'] ) : null;
        $replace_label = null !== $label && is_string( $attrs['label'] ?? null );
        if ( $replace_label && $label !== $text( $attrs['label'] ) ) {
            $own['label'] = $wrap( $own['label'], $attrs['label'] );
            $similar[ $index ] = true;
        }
        if ( ! empty( $similar[ $index ] ) && isset( $own['blocksEngineNavigationAnchor'] ) ) $own['blocksEngineNavigationAnchor'] = $without_width( $own['blocksEngineNavigationAnchor'] );
        // The recorded presentation holds the state the item was captured in.
        // Served in the other state, the item keeps the entity's presentation,
        // which the navigation's current and resting rules complete.
        $url = is_string( $attrs['url'] ?? null ) ? trim( $attrs['url'] ) : '';
        $current = ( is_string( $attrs['className'] ?? null ) && str_contains( $attrs['className'], 'blocks-engine-current-navigation-item' ) )
            // Core marks a link to a post by its ID.
            || ( 0 !== $document && 'post-type' === ( $attrs['kind'] ?? null ) && $document === ( $attrs['id'] ?? null ) )
            || ( null !== $served && '' !== $url && '/' === $url[0] && ( 1 === strlen( $url ) || '/' !== $url[1] ) && ! str_contains( $url, '#' ) && '/' . trim( (string) parse_url( $url, PHP_URL_PATH ), '/' ) === $served );
        // An item recorded as its reference's own pre-fold entity presentation, or
        // as current by the one page holding its reference, renders in either state.
        if ( $current !== ! empty( $own['current'] ) && empty( $own['entity'] ) ) {
            // The display of a wrapper this reference flattened is no item
            // state: its items stay hidden and shown with it in either state.
            if ( preg_match_all( '/(?<!\S)blocks-engine-navigation-wrapper-display-[a-f0-9]{12}(?!\S)/', is_string( $own['className'] ?? null ) ? $own['className'] : '', $displays ) ) {
                $attrs['className'] = implode( ' ', array_unique( array_merge( preg_split( '/\s+/', is_string( $attrs['className'] ?? null ) ? $attrs['className'] : '', -1, PREG_SPLIT_NO_EMPTY ), $displays[0] ) ) );
                $block->parsed_block['attrs'] = $attrs;
                unset( $block->attributes );
            }
            // Nor is the way it opens its submenu.
            if ( is_string( $own['submenu']['className'] ?? null ) ) {
                $attrs['className'] = implode( ' ', array_unique( preg_split( '/\s+/', ( is_string( $attrs['className'] ?? null ) ? $attrs['className'] : '' ) . ' ' . $own['submenu']['className'], -1, PREG_SPLIT_NO_EMPTY ) ) );
                $block->parsed_block['attrs'] = $attrs;
                unset( $block->attributes );
            }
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
