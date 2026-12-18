<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Shared source fragments for native controls rendered from editable Core content. @internal */
final class NativeControlRuntime
{
    public static function dataAttributesSource(bool $sort = false): string
    {
        return str_replace('__SORT__', $sort ? "\n    ksort( \$data );" : '', <<<'PHP'
    $data = is_array( $attrs['dataAttributes'] ?? null ) ? $attrs['dataAttributes'] : array();__SORT__
    foreach ( $data as $name => $data_value ) {
        if ( is_string( $data_value ) && $blocks_engine_attribute( $name, array(), true ) ) $html .= ' ' . $name . '="' . esc_attr( $data_value ) . '"';
    }
PHP);
    }

    public static function labelSource(): string
    {
        return <<<'PHP'
    if ( is_string( $attrs['label'] ?? null ) && ! empty( $attrs['label'] ) ) {
        $label = is_string( $attrs['labelMarkup'] ?? null ) && ! empty( $attrs['labelMarkup'] ) ? $attrs['labelMarkup'] : esc_html( $attrs['label'] );
        $class = is_string( $attrs['labelClassName'] ?? null ) && ! empty( $attrs['labelClassName'] ) ? ' class="' . esc_attr( $attrs['labelClassName'] ) . '"' : '';
        $style = is_string( $attrs['labelStyle'] ?? null ) && ! empty( $attrs['labelStyle'] ) ? ' style="' . esc_attr( $attrs['labelStyle'] ) . '"' : '';
        $html = '<label' . $class . $style . '>' . wp_kses_post( $label ) . $html . '</label>';
    }
PHP;
    }
}
