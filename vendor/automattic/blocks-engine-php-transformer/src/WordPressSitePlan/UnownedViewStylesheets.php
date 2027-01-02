<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * Picks, per request, between a shared sheet and its lighter copy for views no
 * captured document owns ({@see RouteStylesheetDeliveries::withUnownedViewCopies()}).
 *
 * WordPress renders a block template before it prints the head, so the markup
 * of the view is known when its styles are enqueued. The copy loads only when
 * none of the classes its missing rules require is in that markup; a view
 * without a block template loads the whole sheet. A view that borrows a
 * document's identity picks the same way between that document's sheets and
 * their copies.
 */
final class UnownedViewStylesheets
{
    private const RUNTIME = <<<'PHP'
$blocks_engine_rendered_blocks = new ArrayObject();
add_filter( 'render_block', static function ( $content ) use ( $blocks_engine_rendered_blocks ) {
    if ( is_string( $content ) && ! did_action( 'wp_head' ) ) $blocks_engine_rendered_blocks[] = $content;
    return $content;
}, PHP_INT_MAX );
$blocks_engine_renders_none_of = static function ( string $classes ) use ( $blocks_engine_rendered_blocks ): bool {
    static $rendered = null;
    if ( null === $rendered ) {
        $rendered = array();
        foreach ( $blocks_engine_rendered_blocks as $content ) {
            preg_match_all( '/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $content, $matches );
            foreach ( array_merge( $matches[1], $matches[2] ) as $list ) $rendered += array_flip( preg_split( '/\s+/', html_entity_decode( $list, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), -1, PREG_SPLIT_NO_EMPTY ) );
        }
    }
    return array() !== $rendered && array() === array_intersect_key( array_flip( explode( ' ', $classes ) ), $rendered );
};
PHP;

    /** @param list<array<string,mixed>> $enqueues */
    public static function runtime(array $enqueues): ?string
    {
        foreach ($enqueues as $enqueue) if (null !== self::copy($enqueue) || isset($enqueue['borrowed'])) return self::RUNTIME;
        return null;
    }

    /**
     * The PHP expression for the theme file a fallback enqueue loads.
     *
     * @param array<string,mixed> $enqueue
     * @param callable(string):string $encode
     */
    public static function file(array $enqueue, callable $encode): string
    {
        $asset = $enqueue['asset'];
        $shared = var_export($encode($asset['target_path']), true);
        $copy = self::copy($enqueue);
        if (null === $copy) return $shared;
        return '$blocks_engine_renders_none_of( ' . var_export(implode(' ', $asset[RouteStylesheetDeliveries::UNOWNED_VIEW_CLASSES]), true) . ' ) ? ' . var_export($encode($copy), true) . ' : ' . $shared;
    }

    /** @param array<string,mixed> $enqueue */
    private static function copy(array $enqueue): ?string
    {
        return empty($enqueue['fallback']) ? null : $enqueue['asset'][RouteStylesheetDeliveries::FIELD][RouteStylesheetDeliveries::UNOWNED_VIEW] ?? null;
    }
}
