<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Front-end native semantics for editable core preformatted blocks that hold a captured textarea's default value. */
final class NativeTextareaRuntime
{
    /** @param list<array<string,mixed>> $documents */
    public static function source(array $documents): string
    {
        $filter = <<<'PHP'
$blocks_engine_textarea_records = __CONTROL_RECORDS__;
add_filter( 'render_block_core/preformatted', static function ( string $content, array $block ) use ( $blocks_engine_textarea_records, $blocks_engine_attribute ): string {
    $attrs = $block['attrs']['metadata']['blocksEngineTextarea'] ?? null;
    if ( ! is_array( $attrs ) || ! in_array( array( $attrs ), $blocks_engine_textarea_records, true ) ) return $content;
    // Read the saved core text, so editor changes are the native default value too.
    $inner = preg_replace( '#^\s*<pre\b[^>]*>|</pre>\s*$#i', '', $block['innerHTML'] ?? '' );
    if ( null === $inner ) return $content;
    $text = preg_replace( '#<br\s*/?>#i', "\n", $inner );
    if ( null === $text ) return $content;
    $value = html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $html = '<textarea';
    foreach ( array( 'id', 'name', 'form', 'placeholder', 'ariaLabel', 'className', 'style', 'rows', 'cols', 'maxLength', 'minLength' ) as $key ) {
        if ( is_string( $attrs[$key] ?? null ) && '' !== $attrs[$key] ) $html .= ' ' . ( array( 'className' => 'class', 'ariaLabel' => 'aria-label', 'maxLength' => 'maxlength', 'minLength' => 'minlength' )[$key] ?? $key ) . '="' . esc_attr( $attrs[$key] ) . '"';
    }
    foreach ( array( 'required', 'disabled', 'readOnly' ) as $key ) if ( true === ( $attrs[$key] ?? null ) ) $html .= ' ' . ( 'readOnly' === $key ? 'readonly' : $key );
__DATA_ATTRIBUTES__
    if ( is_string( $attrs['initialValue'] ?? null ) ) {
        $html .= ' data-blocks-engine-control-state="' . esc_attr( wp_json_encode( array( 'version' => 1, 'kind' => 'textarea', 'value' => $attrs['initialValue'], 'defaultValue' => $value ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '"';
        wp_enqueue_script( 'blocks-engine-select-state' );
    }
    $html .= '>' . ( str_starts_with( $value, "\n" ) ? "\n" : '' ) . htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</textarea>';
__LABEL__
    return $html;
}, 10, 2 );
PHP;
        return NativeControlRecords::source($documents, 'core/preformatted', 'blocksEngineTextarea', strtr($filter, array('__DATA_ATTRIBUTES__' => NativeControlRuntime::dataAttributesSource(true), '__LABEL__' => NativeControlRuntime::labelSource())));
    }
}
