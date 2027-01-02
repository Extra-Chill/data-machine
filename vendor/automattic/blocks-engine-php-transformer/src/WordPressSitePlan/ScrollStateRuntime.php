<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\WordPress\ScrollStateScript;

/** Captured scroll behavior belongs to the source shell, not a custom block. */
final class ScrollStateRuntime
{
    public static function bootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block_core/group', static function ( string $content, array $block ) use ( $blocks_engine_group_tag ): string {
    $shell = $block['attrs']['metadata']['blocksEngineScrollState'] ?? null;
    if ( ! is_array( $shell ) || ! $blocks_engine_group_tag( $shell['tagName'] ?? null ) ) return $content;
    if ( ! preg_match( '~^<(div|header|footer|main|section|article|aside|nav)((?:\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*)?)>(.*)</\1>$~s', trim( $content ), $match ) ) return $content;
    // Keep every attribute Core rendered on the Group (its wp-block-group,
    // layout, block-support classes and inline style): the editor's colour,
    // typography and spacing controls live there. Only the tag and the
    // scroll-state hooks change.
    $attributes = preg_replace( '~\sdata-blocks-engine-scroll-state(?:-config)?(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>"\']+))?~i', '', $match[2] );
    $opening = '<' . $shell['tagName'] . rtrim( (string) $attributes );
    $config = is_string( $shell['config'] ?? null ) ? $shell['config'] : '{}';
    $opening .= ' data-blocks-engine-scroll-state="true" data-blocks-engine-scroll-state-config="' . esc_attr( $config ) . '">';
    return $opening . $match[3] . '</' . $shell['tagName'] . '>';
}, 20, 2 );
PHP
            . "\nadd_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-scroll-state', false, array(), null, true ); wp_enqueue_script( 'blocks-engine-scroll-state' ); wp_add_inline_script( 'blocks-engine-scroll-state', " . var_export(ScrollStateScript::viewScript(), true) . " ); } );";
    }
}
