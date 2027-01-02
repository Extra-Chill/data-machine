<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Document-context paint and web-font text for native, replaceable SVG images. */
final class InlineSvgImageRuntime
{
    /**
     * The engine-prefix test this runtime emits, and its form in a bootstrap
     * whose classes ClassPublisher published: the published class is read
     * back to its engine name before the prefix is tested.
     */
    public const PUBLISHED_CLASS_MATCHERS = array(
        "str_starts_with( \$class, 'be-inline-geometry-' )" => "__PUBLISHED___has_engine_prefix( \$class, 'be-inline-geometry-' )",
    );

    public static function source(): string
    {
        return <<<'PHP'
add_filter( 'render_block_core/image', static function ( string $content, array $block ): string {
    $source = $block['attrs']['metadata']['blocksEngineInlineSvg'] ?? null;
    if ( ! is_array( $source ) || ! is_string( $source['svg'] ?? null ) || ! is_string( $source['src'] ?? null ) ) return $content;
    $tag = new WP_HTML_Tag_Processor( $content );
    if ( ! $tag->next_tag( 'IMG' ) || $tag->get_attribute( 'src' ) !== $source['src'] ) return $content;
    // A caption, an alignment or another size belongs to Core's figure.
    if ( str_contains( $content, '<figcaption' ) || ! empty( $block['attrs']['align'] ) ) return $content;
    foreach ( array( 'width', 'height' ) as $size ) {
        if ( (string) ( $block['attrs'][ $size ] ?? '' ) !== (string) ( $source[ $size ] ?? '' ) ) return $content;
    }
    $alt = (string) $tag->get_attribute( 'alt' );
    $attributes = array_fill_keys( array( 'id', 'class', 'style', 'data-*', 'xmlns', 'xmlns:xlink', 'width', 'height', 'viewbox', 'preserveaspectratio', 'role', 'aria-hidden', 'aria-label', 'focusable', 'fill', 'fill-rule', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-opacity', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-miterlimit', 'opacity', 'clip-path', 'clip-rule', 'mask', 'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'points', 'transform', 'vector-effect', 'dx', 'dy', 'font-family', 'font-size', 'font-style', 'font-weight', 'letter-spacing', 'word-spacing', 'text-anchor', 'dominant-baseline', 'alignment-baseline', 'baseline-shift', 'textlength', 'lengthadjust', 'text-decoration' ), true );
    $svg = trim( wp_kses( $source['svg'], array_fill_keys( array( 'svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'text', 'tspan', 'title', 'desc' ), $attributes ) ) );
    if ( ! str_starts_with( $svg, '<svg' ) ) return $content;
    $figure = new WP_HTML_Tag_Processor( $content );
    $classes = $figure->next_tag() ? preg_split( '/\s+/', (string) $figure->get_attribute( 'class' ) ) : array();
    if ( false === $classes ) return $content;
    $carriers = array_filter( $classes, static fn ( string $class ): bool => str_starts_with( $class, 'be-inline-geometry-' ) );
    if ( array() !== $carriers ) {
        $root = new WP_HTML_Tag_Processor( $svg );
        if ( $root->next_tag() ) {
            foreach ( $carriers as $class ) $root->add_class( $class );
            $svg = $root->get_updated_html();
        }
    }
    $root = new WP_HTML_Tag_Processor( $svg );
    if ( $alt !== (string) ( $source['alt'] ?? '' ) && $root->next_tag() ) {
        if ( '' === $alt ) {
            $root->remove_attribute( 'aria-label' );
            $root->set_attribute( 'aria-hidden', 'true' );
        } else {
            $root->remove_attribute( 'aria-hidden' );
            $root->set_attribute( 'role', 'img' );
            $root->set_attribute( 'aria-label', $alt );
        }
        $svg = $root->get_updated_html();
    }
    return preg_match( '/<a\b[^>]*>/i', $content, $link ) ? $link[0] . $svg . '</a>' : $svg;
}, 10, 2 );
PHP;
    }
}
