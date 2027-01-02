<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedChoiceGroupProjector;
use Automattic\BlocksEngine\PhpTransformer\WordPress\AuthoredControlStateScript;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedChoiceGroupScript;

/** Front-end source shell and captured selection behavior for core Groups. */
final class CapturedChoiceGroupRuntime
{
    /** The script is registered for every request and enqueued by the group that needs it. */
    public static function bootstrap(): string
    {
        $script = AuthoredControlStateScript::viewScript() . "\n" . CapturedChoiceGroupScript::viewScript();
        return <<<'PHP'
add_filter( 'render_block_core/group', static function ( string $content, array $block ) use ( $blocks_engine_group_tag, $blocks_engine_attribute ): string {
    $shell = $block['attrs']['metadata']['blocksEngineChoiceGroup'] ?? null;
    if ( ! is_array( $shell ) || ! $blocks_engine_group_tag( $shell['tagName'] ?? null ) || ! is_array( $shell['attributes'] ?? null ) ) return $content;
    if ( ! preg_match( '~^<div(?=[\s>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>(.*)</div>$~s', trim( $content ), $match ) ) return $content;
    $opening = '<' . $shell['tagName'];
    foreach ( $shell['attributes'] ?? array() as $name => $value ) {
        if ( ! $blocks_engine_attribute( $name, array( 'id', 'class', 'aria-label', 'data-blocks-engine-choice-group', 'data-blocks-engine-choice-config' ) ) || ! is_string( $value ) ) continue;
        $opening .= ' ' . $name . '="' . esc_attr( $value ) . '"';
    }
    wp_enqueue_script( 'blocks-engine-choice-groups' );
    return $opening . '>' . $match[1] . '</' . $shell['tagName'] . '>';
}, 20, 2 );
PHP
            . "\nadd_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-choice-groups', false, array(), null, true ); wp_add_inline_script( 'blocks-engine-choice-groups', " . var_export($script, true) . " ); } );";
    }

    /** Publishes the native resting state of what a choice reveals, whichever block or control renders it. */
    public static function restingHidden(): string
    {
        return str_replace('__CLASS__', CapturedChoiceGroupProjector::RESTS_HIDDEN_CLASS, <<<'PHP'
add_filter( 'render_block', static function ( string $content ): string {
    if ( ! str_contains( $content, '__CLASS__' ) ) return $content;
    $processor = new WP_HTML_Tag_Processor( $content );
    while ( $processor->next_tag( array( 'class_name' => '__CLASS__' ) ) ) {
        $processor->set_attribute( 'hidden', true );
        $processor->remove_class( '__CLASS__' );
    }
    return $processor->get_updated_html();
}, 30 );
PHP);
    }
}
