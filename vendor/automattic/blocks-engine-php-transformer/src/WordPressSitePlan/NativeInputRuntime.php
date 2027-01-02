<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/** Front-end native semantics for text-entry fields edited as core search blocks. */
final class NativeInputRuntime
{
    /** @param list<array<string,mixed>> $documents */
    public static function source(array $documents): string
    {
        $filter = <<<'PHP'
$blocks_engine_input_records = __CONTROL_RECORDS__;
add_filter( 'render_block_core/search', static function ( string $content, array $block ) use ( $blocks_engine_input_records, $blocks_engine_attribute ): string {
    $attrs = $block['attrs']['metadata']['blocksEngineInput'] ?? null;
    if ( ! is_array( $attrs ) || ! in_array( array( $attrs ), $blocks_engine_input_records, true ) ) return $content;
    if ( ! in_array( $attrs['type'] ?? null, __INPUT_TYPES__, true ) ) return $content;
    // Read the saved core placeholder and label, so editor changes reach the native field.
    $attrs['placeholder'] = (string) ( $block['attrs']['placeholder'] ?? '' );
    $label = ! empty( $block['attrs']['showLabel'] ) ? (string) ( $block['attrs']['label'] ?? '' ) : '';
    $names = array( 'className' => 'class', 'ariaLabel' => 'aria-label', 'minLength' => 'minlength', 'maxLength' => 'maxlength', 'inputMode' => 'inputmode' );
    $html = '<input';
    foreach ( array( 'type', 'id', 'name', 'form', 'value', 'placeholder', 'ariaLabel', 'className', 'style', 'min', 'max', 'step', 'size', 'minLength', 'maxLength', 'pattern', 'autocomplete', 'inputMode' ) as $key ) {
        $value = (string) ( $attrs[ $key ] ?? '' );
        if ( '' !== $value || ( 'value' === $key && ! empty( $attrs['valueDeclared'] ) ) ) $html .= ' ' . ( $names[ $key ] ?? $key ) . '="' . esc_attr( $value ) . '"';
    }
    $data = is_array( $attrs['dataAttributes'] ?? null ) ? $attrs['dataAttributes'] : array();
    ksort( $data );
    foreach ( $data as $name => $value ) {
        if ( is_string( $value ) && $blocks_engine_attribute( $name, array(), true ) ) $html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
    }
    foreach ( array( 'required' => 'required', 'disabled' => 'disabled', 'readOnly' => 'readonly' ) as $key => $name ) if ( ! empty( $attrs[ $key ] ) ) $html .= ' ' . $name;
    $html .= '>';
    if ( '' === $label ) return $html;
    $label = wp_kses_post( $label );
    return '<label' . ( ! empty( $attrs['labelId'] ) ? ' id="' . esc_attr( $attrs['labelId'] ) . '"' : '' ) . ( ! empty( $attrs['labelClassName'] ) ? ' class="' . esc_attr( $attrs['labelClassName'] ) . '"' : '' ) . ( ! empty( $attrs['labelStyle'] ) ? ' style="' . esc_attr( $attrs['labelStyle'] ) . '"' : '' ) . '>' . ( ! empty( $attrs['labelAfterControl'] ) ? $html . $label : $label . $html ) . '</label>';
}, 10, 2 );
PHP;
        return NativeControlRecords::source($documents, 'core/search', 'blocksEngineInput', str_replace('__INPUT_TYPES__', var_export(RenderMetadataVocabulary::NATIVE_TEXT_INPUT_TYPES, true), $filter));
    }
}
