<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\WordPress\CopyToClipboardScript;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/**
 * A copy control is an editable core/button whose metadata names the copied
 * text. The theme publishes the copy contract on the native control: the
 * payload and feedback as data attributes, a stable accessible name and the
 * live region that announces the copy, and the view script that runs it.
 */
final class CopyToClipboardRuntime
{
    public static function bootstrap(): string
    {
        return str_replace('__COPY_TO_CLIPBOARD__', RenderMetadataVocabulary::COPY_TO_CLIPBOARD, <<<'PHP'
add_filter( 'render_block_core/button', static function ( string $content, array $block ): string {
    $copy = $block['attrs']['metadata']['__COPY_TO_CLIPBOARD__'] ?? null;
    if ( ! is_array( $copy ) || ! is_string( $copy['text'] ?? null ) ) return $content;
    $announcement = is_string( $copy['announcement'] ?? null ) && '' !== $copy['announcement'] ? $copy['announcement'] : 'Copied';
    // Core saves the control inside its wrapper. Without an authored name the
    // label is the control's live RichText, so author edits name it too.
    if ( ! preg_match( '/^(.*?<(button|a)\b[^>]*\bwp-block-button__link\b[^>]*?)(\s*\/?>)(.*)(<\/\2>\s*<\/div>\s*)$/s', $content, $parts ) ) return $content;
    // Escape exactly as the saved block did: esc_attr() would keep an entity
    // already in the payload, so `&amp;` would copy as `&`.
    $attr = static fn ( string $value ): string => htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
    $label = trim( html_entity_decode( strip_tags( $parts[4] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
    $opening = $parts[1] . ' data-blocks-engine-copy="true" data-blocks-engine-copy-text="' . $attr( $copy['text'] ) . '" data-blocks-engine-copy-announcement="' . $attr( $announcement ) . '"';
    $named = is_string( $copy['label'] ?? null ) && '' !== trim( $copy['label'] ) ? trim( $copy['label'] ) : ( '' !== $label ? $label : 'Copy' );
    if ( ! preg_match( '/\saria-label\s*=/i', $parts[1] ) ) $opening .= ' aria-label="' . $attr( $named ) . '"';
    return $opening . '>' . $parts[4] . '<span class="blocks-engine-copy-to-clipboard__status" aria-live="polite"></span>' . $parts[5];
}, 10, 2 );
PHP) . "\n" . self::assets();
    }

    /** Shared by core copy buttons and native media overlay controls. */
    public static function assets(): string
    {
        return "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-copy-to-clipboard', false, array(), null, true ); wp_enqueue_script( 'blocks-engine-copy-to-clipboard' ); wp_add_inline_script( 'blocks-engine-copy-to-clipboard', " . var_export(CopyToClipboardScript::viewScript(), true) . " ); wp_register_style( 'blocks-engine-copy-to-clipboard', false, array(), null ); wp_enqueue_style( 'blocks-engine-copy-to-clipboard' ); wp_add_inline_style( 'blocks-engine-copy-to-clipboard', " . var_export(CopyToClipboardScript::STATUS_CSS, true) . " ); } );";
    }
}
