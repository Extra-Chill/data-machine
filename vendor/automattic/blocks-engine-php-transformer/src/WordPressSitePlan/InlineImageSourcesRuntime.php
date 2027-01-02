<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * Rich text cannot hold a `<picture>`. The transformer records the files each
 * device loads for an image inside a block's text in the block's metadata;
 * this filter puts the picture back around the image while it still shows the
 * source `src`. A replaced image is the same on every device.
 */
final class InlineImageSourcesRuntime
{
    public static function source(): string
    {
        return <<<'PHP'
add_filter( 'render_block', static function ( string $content, array $block ): string {
    $images = $block['attrs']['metadata']['blocksEngineInlineImageSources'] ?? null;
    if ( ! is_array( $images ) ) return $content;
    $pictures = array();
    foreach ( $images as $image ) {
        if ( ! is_array( $image ) || ! is_string( $image['src'] ?? null ) || ! is_array( $image['sources'] ?? null ) ) continue;
        $open = '<picture style="display:contents">';
        foreach ( $image['sources'] as $source ) {
            if ( ! is_array( $source ) || ! is_string( $source['srcset'] ?? null ) ) continue;
            $open .= '<source';
            foreach ( array( 'media', 'srcset', 'sizes' ) as $name ) {
                if ( is_string( $source[ $name ] ?? null ) ) $open .= ' ' . $name . '="' . esc_attr( $source[ $name ] ) . '"';
            }
            $open .= '>';
        }
        $pictures[ $image['src'] ] = $open;
    }
    // An image that already is in a picture keeps its own.
    return preg_replace_callback( '/<picture\b.*?<\/picture>|<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/is', static function ( array $match ) use ( $pictures ): string {
        if ( 1 !== preg_match( '/\ssrc=(?:"([^"]*)"|\'([^\']*)\')/i', $match[0], $src ) || 0 !== stripos( $match[0], '<img' ) ) return $match[0];
        $open = $pictures[ html_entity_decode( $src[1] . ( $src[2] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ] ?? null;
        return null === $open ? $match[0] : $open . $match[0] . '</picture>';
    }, $content ) ?? $content;
}, 10, 2 );
PHP;
    }
}
