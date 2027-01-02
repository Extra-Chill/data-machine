<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;

/** Front-end native shell for editable core Group and List dialog content. */
final class CapturedDialogRuntime
{
    public static function bootstrap(): string
    {
        $definition = (new CapturedDialogBlockContract())->definition('unused/captured-dialog');
        $script = var_export($definition['view_js'], true);
        $style = var_export($definition['assets']['style.css'], true);
        $filter = <<<'PHP'
$blocks_engine_dialog = static function ( string $content, array $block ) use ( $blocks_engine_attribute ): string {
    $shell = $block['attrs']['metadata']['blocksEngineDialog'] ?? null;
    if ( ! is_array( $shell ) || ! is_array( $shell['attributes'] ?? null ) ) return $content;
    $bindings = array( 'id', __ANCESTOR_UNVERIFIED__, 'data-blocks-engine-presentation', 'data-blocks-engine-placement', 'data-blocks-engine-triggers', 'data-blocks-engine-dialog-fragment', 'data-blocks-engine-dialog-anchor', 'data-blocks-engine-closers', 'data-blocks-engine-gallery-selection', 'data-blocks-engine-ancestor-state', 'data-blocks-engine-resting', 'data-blocks-engine-resting-state' );
    // The Group's own tag gives way to the published element. What the editor's
    // controls put on it, Core's block-support classes and inline style, moves
    // there; Core's own Group class and default layout classes do not.
    $layout = isset( $block['attrs']['layout'] ) ? '' : '|is-layout-.+|wp-block-group-is-layout-.+|wp-container-.+';
    $with_group_settings = static function ( string $attributes, string $group, bool $group_wins ) use ( $layout ): string {
        foreach ( array( 'class', 'style' ) as $name ) {
            $pattern = '~\s' . $name . '="([^"]*)"~i';
            $own = preg_match( $pattern, $group, $set ) ? trim( $set[1] ) : '';
            $held = preg_match( $pattern, $attributes, $set ) ? trim( $set[1] ) : '';
            if ( 'class' === $name ) {
                $held_classes = preg_split( '/\s+/', $held, -1, PREG_SPLIT_NO_EMPTY );
                $own = implode( ' ', array_diff( preg_grep( '~^(?:wp-block-group' . $layout . ')$~D', preg_split( '/\s+/', $own, -1, PREG_SPLIT_NO_EMPTY ), PREG_GREP_INVERT ), $held_classes ) );
            }
            if ( '' === $own ) continue;
            if ( '' === $held ) $value = $own;
            elseif ( 'class' === $name ) $value = $held . ' ' . $own;
            else $value = $group_wins ? rtrim( $held, '; ' ) . ';' . $own : rtrim( $own, '; ' ) . ';' . $held;
            // Both values are already escaped: they come from rendered tags.
            $value = ' ' . $name . '="' . $value . '"';
            $attributes = isset( $set[0] ) ? str_replace( $set[0], $value, $attributes ) : $attributes . $value;
        }
        return $attributes;
    };
    if ( true === ( $shell['adopt'] ?? null ) ) {
        // An adopted source panel is the dialog: its bindings join the panel's
        // own opening tag. The Group is that panel, or a shell around it that
        // renders no element.
        $match = array( 1 => '', 2 => $content );
        if ( true !== ( $shell['self'] ?? null ) && ! preg_match( '~^<div(?=[\s>])((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>(.*)</div>$~s', trim( $content ), $match ) ) return $content;
        $panel = preg_replace_callback( '~^(\s*)<([a-z][a-z0-9-]*)(?=[\s/>])((?:[^>"\']|"[^"]*"|\'[^\']*\')*?)(/?)>~i', static function ( array $tag ) use ( $shell, $bindings, $blocks_engine_attribute, $with_group_settings, $match ): string {
            $tag[3] = $with_group_settings( $tag[3], $match[1], false );
            $added = '';
            foreach ( $shell['attributes'] ?? array() as $name => $value ) {
                if ( ! $blocks_engine_attribute( $name, $bindings ) || ! is_string( $value ) || preg_match( '/\s' . $name . '\s*=/i', $tag[3] ) ) continue;
                $added .= ' ' . $name . '="' . esc_attr( $value ) . '"';
            }
            return $tag[1] . '<' . $tag[2] . $tag[3] . $added . $tag[4] . '>';
        }, $match[2], 1, $matched );
        return 1 === $matched && is_string( $panel ) ? $panel : $content;
    }
    if ( ! in_array( $shell['tagName'] ?? '', array( 'dialog', 'div' ), true ) ) return $content;
    $tag = $shell['tagName'];
    $attributes = '';
    foreach ( $shell['attributes'] ?? array() as $name => $value ) {
        if ( ! $blocks_engine_attribute( $name, array_merge( $bindings, array( 'class', 'style', 'aria-label', 'aria-labelledby', 'aria-describedby' ) ) ) || ! is_string( $value ) ) continue;
        $attributes .= ' ' . $name . '="' . esc_attr( 'style' === $name ? safecss_filter_attr( $value ) : $value ) . '"';
    }
    // Replace only the canonical Group's outer div; leave all child markup intact.
    if ( ! preg_match( '~^<div(?=[\s>])((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>(.*)</div>$~s', trim( $content ), $match ) ) return $content;
    $opening = '<' . $tag . $with_group_settings( $attributes, $match[1], true ) . '>';
    if ( ! empty( $shell['addCloseButton'] ) ) $opening .= '<button type="button" data-blocks-engine-dialog-close="added" aria-label="' . esc_attr( __( 'Close' ) ) . '">&times;</button>';
    return $opening . $match[2] . '</' . $tag . '>';
};
add_filter( 'render_block_core/group', $blocks_engine_dialog, 20, 2 );
// An adopted panel that is a list holds its own bindings.
add_filter( 'render_block_core/list', $blocks_engine_dialog, 20, 2 );
PHP;
        return str_replace('__ANCESTOR_UNVERIFIED__', var_export(CaptureEvidence::DIALOG_ANCESTOR_UNVERIFIED, true), $filter)
            . "\nadd_action( 'wp_enqueue_scripts', static function (): void {\n"
            . "wp_register_script( 'blocks-engine-dialog', false, array(), null, true );\nwp_enqueue_script( 'blocks-engine-dialog' );\nwp_add_inline_script( 'blocks-engine-dialog', {$script} );\n"
            . "wp_register_style( 'blocks-engine-dialog', false );\nwp_enqueue_style( 'blocks-engine-dialog' );\nwp_add_inline_style( 'blocks-engine-dialog', {$style} );\n} );";
    }
}
