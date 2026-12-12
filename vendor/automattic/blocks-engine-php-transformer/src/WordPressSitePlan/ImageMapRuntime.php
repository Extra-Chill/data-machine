<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * core/image saves no `usemap` and has no place for a `<map>`. The transformer
 * records the source image map in block metadata; this filter restores the
 * reference and the map's areas beside the image while it still shows the
 * source `src`. A replaced image drops the map, whose coordinates described
 * the source picture.
 */
final class ImageMapRuntime
{
    public static function source(): string
    {
        return <<<'PHP'
add_filter( 'render_block_core/image', static function ( string $content, array $block ): string {
    $map = $block['attrs']['metadata']['blocksEngineImageMap'] ?? null;
    if ( ! is_array( $map ) || ! is_string( $map['name'] ?? null ) || '' === $map['name'] || ! is_string( $map['src'] ?? null ) || ! is_array( $map['areas'] ?? null ) ) return $content;
    $tag = new WP_HTML_Tag_Processor( $content );
    if ( ! $tag->next_tag( 'IMG' ) || $tag->get_attribute( 'src' ) !== $map['src'] ) return $content;
    $tag->set_attribute( 'usemap', '#' . $map['name'] );
    $areas = '';
    foreach ( $map['areas'] as $area ) {
        if ( ! is_array( $area ) ) continue;
        $areas .= '<area';
        foreach ( array( 'shape', 'coords', 'href', 'alt', 'title', 'target', 'rel' ) as $name ) {
            if ( is_string( $area[ $name ] ?? null ) ) $areas .= ' ' . $name . '="' . ( 'href' === $name ? esc_url( $area[ $name ] ) : esc_attr( $area[ $name ] ) ) . '"';
        }
        $areas .= '>';
    }
    $html = '<map name="' . esc_attr( $map['name'] ) . '">' . $areas . '</map>';
    return preg_replace_callback( '/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', static fn ( array $match ): string => $match[0] . $html, $tag->get_updated_html(), 1 ) ?? $content;
}, 10, 2 );
PHP;
    }
}
