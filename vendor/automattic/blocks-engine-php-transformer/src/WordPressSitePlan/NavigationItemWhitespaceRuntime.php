<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Restore source whitespace between navigation items that Core concatenates. */
final class NavigationItemWhitespaceRuntime
{
    public static function source(): string
    {
        return <<<'PHP'
$blocks_engine_navigation_item_space = static function ( string $content, array $block ): string {
    if ( '' === $content || ! in_array( 'blocks-engine-navigation-space-after', preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ) ) ?: array(), true ) ) return $content;
    return $content . ' ';
};
add_filter( 'render_block_core/navigation-link', $blocks_engine_navigation_item_space, 20, 2 );
add_filter( 'render_block_core/navigation-submenu', $blocks_engine_navigation_item_space, 20, 2 );
unset( $blocks_engine_navigation_item_space );
PHP;
    }
}
