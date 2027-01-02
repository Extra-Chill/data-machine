<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;

/**
 * Restore the source trail's labels on core/breadcrumbs. Core labels crumbs
 * with page titles; the recognizer records the source labels by resolved
 * route, and the theme filters Core's items to use them.
 */
final class BreadcrumbLabelRuntime
{
    /**
     * Source crumb labels keyed by resolved route, for crumbs whose label
     * differs from the title of the page at that route.
     *
     * @param list<array<string, mixed>> $documents Documents carrying breadcrumb blocks.
     * @param list<array<string, mixed>> $pages     Pages with `route.path` and `title`.
     * @return array<string, string>
     */
    public static function labels(array $documents, array $pages): array
    {
        $titles = array();
        foreach ($pages as $page) {
            $titles[self::route((string) ($page['route']['path'] ?? ''))] = (string) ($page['title'] ?? '');
        }
        $labels = array();
        foreach ($documents as $document) {
            foreach (array_merge(...self::trails($document, false)) as $crumb) {
                $route = ArrayField::string($crumb, 'route');
                $label = ArrayField::string($crumb, 'label');
                if ('' !== $route && '' !== $label && isset($titles[$route]) && $label !== $titles[$route] && ! isset($labels[$route])) {
                    $labels[$route] = $label;
                }
            }
        }

        return $labels;
    }

    /**
     * Source trails keyed by post reconciliation identity (stable under any permalink structure). Core builds a post's trail from its
     * category and full title, so a post replaces the whole trail: each crumb
     * keeps the source label and links to its route, except the current item.
     * A current item recorded without a label is the document's own title,
     * which Core renders. Core knows only a page's hierarchy, so a page with
     * such a trail keeps its source crumbs too.
     *
     * Each post's own source trail is read from `metadata.breadcrumb_trail`,
     * recorded before shared chrome moves the breadcrumb into a template.
     *
     * @param list<array<string, mixed>> $pages Pages with `post_type`, `reconciliation_identity` and a recorded trail.
     * @return array<string, list<array{label: string|null, route: string|null, icon?: string}>>
     */
    public static function postTrails(array $pages): array
    {
        $trails = array();
        foreach ($pages as $page) {
            $trail = (array) ($page['metadata']['breadcrumb_trail'] ?? array());
            $ownTitle = array() !== $trail && '' === ($trail[array_key_last($trail)]['label'] ?? null);
            if ('post' !== ($page['post_type'] ?? null) && ! $ownTitle) {
                continue;
            }
            $trail = array_values(array_filter($trail, static fn ($crumb): bool => is_string($crumb['label'] ?? null) && '' !== $crumb['label']));
            if (array() === $trail) {
                continue;
            }
            if ($ownTitle) {
                $trail[] = array('label' => null, 'route' => null);
            }
            $last = count($trail) - 1;
            $identity = (string) ($page['reconciliation_identity'] ?? '');
            if ('' === $identity) {
                continue;
            }
            // The last crumb is the current item whether or not the source links it to itself.
            $trails[$identity] = array_map(static fn (array $crumb, int $index): array => array('label' => $crumb['label'], 'route' => $index === $last || ! is_string($crumb['route'] ?? null) ? null : $crumb['route']) + (is_string($crumb['icon'] ?? null) ? array('icon' => $crumb['icon']) : array()), $trail, array_keys($trail));
        }

        return $trails;
    }

    /** @return array<string, list<array{label: string, route: string|null, icon?: string}>> */
    public static function commerceTrails(array $pages): array
    {
        $trails = array();
        foreach ($pages as $page) {
            $trail = $page['metadata']['commerce_breadcrumb_trail'] ?? array();
            if (!$trail) continue;
            $route = $page['route']['path'] ?? '';
            $identity = $page['reconciliation_identity'] ?? '';
            if ('' !== $identity) $trails[$identity] = $trail;
            if ('' !== $route) $trails[self::route($route)] = $trail;
        }
        return $trails;
    }

    /**
     * The source trail of a document. One that draws its trail again for
     * another viewport holds several breadcrumb blocks and still one trail.
     *
     * @return list<array<string, mixed>>
     */
    public static function trail(array $document, bool $commerce = false): array
    {
        return self::trails($document, $commerce)[0] ?? array();
    }

    /** @return list<non-empty-list<array<string, mixed>>> The trail recorded on each of a document's breadcrumb blocks. */
    private static function trails(array $document, bool $commerce): array
    {
        $markup = (string) ($document['canonical_block_markup'] ?? $document['block_markup'] ?? '');
        if (! str_contains($markup, 'blocksEngineBreadcrumbTrail')) {
            return array();
        }
        $trails = array();
        preg_match_all('/<!-- wp:breadcrumbs (\{.*?\}) \/-->/s', $markup, $matches);
        foreach ($matches[1] as $json) {
            $attributes = json_decode($json, true);
            if (($attributes['metadata']['blocksEngineCommerceBreadcrumb'] ?? false) !== $commerce) continue;
            $trail = array_values(array_filter((array) ($attributes['metadata']['blocksEngineBreadcrumbTrail'] ?? array()), 'is_array'));
            if (array() !== $trail) {
                $trails[] = $trail;
            }
        }

        return $trails;
    }

    /**
     * @param array<string, string>                                              $labels
     * @param array<string, list<array{label: string|null, route: string|null}>> $trails
     */
    public static function source(array $labels, array $trails = array(), array $commerceTrails = array()): string
    {
        $declarations = '$blocks_engine_breadcrumb_labels = ' . var_export($labels, true) . ';' . "\n"
            . '$blocks_engine_breadcrumb_post_trails = ' . var_export($trails, true) . ';' . "\n";
        $declarations .= <<<'PHP'
$blocks_engine_breadcrumb_item = static function ( array $crumb ): array {
    $item = array( 'label' => $crumb['label'] );
    if ( isset( $crumb['icon'] ) ) $item = array( 'label' => '<i class="' . esc_attr( $crumb['icon'] ) . '" aria-hidden="true"></i><span class="screen-reader-text">' . esc_html( $crumb['label'] ) . '</span>', 'allow_html' => true );
    if ( null !== $crumb['route'] ) $item['url'] = home_url( $crumb['route'] );
    return $item;
};
PHP . "\n";
        $captures = '$blocks_engine_breadcrumb_labels, $blocks_engine_breadcrumb_post_trails, $blocks_engine_breadcrumb_item';
        $body = <<<'PHP'
    if ( is_singular() && array() !== $blocks_engine_breadcrumb_post_trails ) {
        $post_route = (string) get_post_meta( get_queried_object_id(), '_blocks_engine_reconciliation_identity', true );
        if ( isset( $blocks_engine_breadcrumb_post_trails[ $post_route ] ) ) {
            return array_map( static function ( array $crumb ) use ( $items, $blocks_engine_breadcrumb_item ): array {
                if ( null === $crumb['label'] ) return (array) end( $items );
                return $blocks_engine_breadcrumb_item( $crumb );
            }, $blocks_engine_breadcrumb_post_trails[ $post_route ] );
        }
    }
PHP;
        if ($commerceTrails) {
            $declarations .= '$blocks_engine_commerce_breadcrumb_trails = ' . var_export($commerceTrails, true) . ';' . "\n";
            $captures .= ', $blocks_engine_commerce_breadcrumb_trails';
            $body = <<<'PHP'
    global $wp;
    $identity = is_singular() ? (string) get_post_meta( get_queried_object_id(), '_blocks_engine_reconciliation_identity', true ) : '';
    $path = trim( (string) ( $wp->request ?? '' ), '/' );
    $trail = $blocks_engine_commerce_breadcrumb_trails[ $identity ] ?? $blocks_engine_commerce_breadcrumb_trails[ '' === $path ? '/' : '/' . $path . '/' ] ?? null;
    if ( null !== $trail ) {
        return array_map( $blocks_engine_breadcrumb_item, $trail );
    }
PHP . "\n" . $body;
        }
        return $declarations . "add_filter( 'block_core_breadcrumbs_items', static function ( array \$items ) use ( {$captures} ): array {\n" . $body . "\n" . <<<'PHP'
    $home = (string) parse_url( home_url( '/' ), PHP_URL_PATH );
    foreach ( $items as $index => $item ) {
        $path = ! empty( $item['url'] ) ? (string) parse_url( (string) $item['url'], PHP_URL_PATH ) : '';
        if ( '' === $path && $index === count( $items ) - 1 && get_queried_object_id() ) $path = '/' . get_page_uri( get_queried_object_id() );
        if ( '' !== $home && '/' !== $home && str_starts_with( $path, $home ) ) $path = substr( $path, strlen( rtrim( $home, '/' ) ) );
        $route = '' === trim( $path, '/' ) ? '/' : '/' . trim( $path, '/' ) . '/';
        if ( isset( $blocks_engine_breadcrumb_labels[ $route ] ) ) $items[ $index ]['label'] = $blocks_engine_breadcrumb_labels[ $route ];
    }
    return $items;
} );
PHP;
    }

    private static function route(string $path): string
    {
        return '' === trim($path, '/') ? '/' : '/' . trim($path, '/') . '/';
    }
}
