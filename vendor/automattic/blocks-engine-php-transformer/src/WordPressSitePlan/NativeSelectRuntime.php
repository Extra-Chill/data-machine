<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Front-end native semantics for editable core option lists. */
final class NativeSelectRuntime
{
    /** @param list<array<string,mixed>> $documents */
    public static function source(array $documents): string
    {
        $filter = <<<'PHP'
$blocks_engine_select_records = __CONTROL_RECORDS__;
add_filter( 'render_block_core/list', static function ( string $content, array $block ) use ( $blocks_engine_select_records, $blocks_engine_attribute ): string {
    $attrs = $block['attrs']['metadata']['blocksEngineSelect'] ?? null;
    if ( ! is_array( $attrs ) ) return $content;
    $recorded_options = array();
    foreach ( $block['innerBlocks'] ?? array() as $item ) {
        if ( 'core/list-item' !== ( $item['blockName'] ?? '' ) ) continue;
        $option = $item['attrs']['metadata']['blocksEngineSelectOption'] ?? array();
        if ( ! is_array( $option ) ) return $content;
        $recorded_options[] = $option;
    }
    if ( ! in_array( array( $attrs, $recorded_options ), $blocks_engine_select_records, true ) ) return $content;
    $html = '<select';
    foreach ( array( 'id', 'name', 'form', 'size', 'ariaLabel', 'placeholder', 'className', 'style' ) as $key ) {
        if ( is_string( $attrs[$key] ?? null ) && '' !== $attrs[$key] ) $html .= ' ' . ( array( 'className' => 'class', 'ariaLabel' => 'aria-label' )[$key] ?? $key ) . '="' . esc_attr( $attrs[$key] ) . '"';
    }
    foreach ( array( 'required', 'disabled', 'multiple' ) as $key ) if ( true === ( $attrs[$key] ?? null ) ) $html .= ' ' . $key;
__DATA_ATTRIBUTES__
    $options = ''; $state = array(); $has_state = false; $group = 0;
    foreach ( $block['innerBlocks'] ?? array() as $item ) {
        if ( 'core/list-item' !== ( $item['blockName'] ?? '' ) ) continue;
        $option = $item['attrs']['metadata']['blocksEngineSelectOption'] ?? array();
        // Read the saved core label, so editor changes are the native label too.
        $label = html_entity_decode( wp_strip_all_tags( $item['innerHTML'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $optgroup = is_array( $option['group'] ?? null ) ? $option['group'] : array();
        $next = is_int( $optgroup['index'] ?? null ) ? $optgroup['index'] : 0;
        if ( $next !== $group ) {
            if ( $group ) $options .= '</optgroup>';
            if ( $next ) $options .= '<optgroup label="' . esc_attr( is_string( $optgroup['label'] ?? null ) ? $optgroup['label'] : '' ) . '"' . ( true === ( $optgroup['disabled'] ?? null ) ? ' disabled' : '' ) . '>';
            $group = $next;
        }
        $value = is_string( $option['value'] ?? null ) ? $option['value'] : $label;
        $selected = true === ( $option['selected'] ?? null );
        $options .= '<option' . ( false === ( $option['valueDeclared'] ?? null ) ? '' : ' value="' . esc_attr( $value ) . '"' ) . ( $selected ? ' selected' : '' ) . ( true === ( $option['disabled'] ?? null ) ? ' disabled' : '' ) . '>' . esc_html( $label ) . '</option>';
        $initial = $option['initialSelected'] ?? null;
        $has_state = $has_state || is_bool( $initial );
        $state[] = array( 'selected' => is_bool( $initial ) ? $initial : $selected, 'defaultSelected' => $selected );
    }
    if ( $group ) $options .= '</optgroup>';
    if ( $has_state ) {
        $html .= ' data-blocks-engine-control-state="' . esc_attr( wp_json_encode( array( 'version' => 1, 'kind' => 'select', 'options' => $state ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '"';
        wp_enqueue_script( 'blocks-engine-select-state' );
    }
    $html .= '>' . $options . '</select>';
__LABEL__
    return $html;
}, 10, 2 );
PHP;
        return NativeControlRecords::source($documents, 'core/list', 'blocksEngineSelect', strtr($filter, array('__DATA_ATTRIBUTES__' => NativeControlRuntime::dataAttributesSource(), '__LABEL__' => NativeControlRuntime::labelSource())));
    }
}
