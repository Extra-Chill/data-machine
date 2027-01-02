<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedChoiceGroupProjector;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedPanelClassProjector;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/**
 * A dynamic block (core/navigation) cannot save the source hooks a script
 * finds it by. The transformer records them in block metadata; this filter
 * renders them on the block's outer element, without replacing values the
 * block already rendered.
 */
final class RuntimeAttributesRuntime
{
    /**
     * The engine-prefix tests and the composed subject class this runtime
     * emits, and their form in a bootstrap whose classes ClassPublisher
     * published: a class is read back to its engine name before a prefix is
     * tested, and a composed engine class is written in its published name.
     */
    public const PUBLISHED_CLASS_MATCHERS = array(
        "str_starts_with( \$class, 'blocks-engine-' )" => "__PUBLISHED___has_engine_prefix( \$class, 'blocks-engine-' )",
        "str_starts_with( \$class, 'be-inline-geometry-' )" => "__PUBLISHED___has_engine_prefix( \$class, 'be-inline-geometry-' )",
        "'" . EngineMarker::SUBJECT_CLASS_PREFIX . "' . substr( hash( 'sha256', \$token ), 0, 12 )" => "__PUBLISHED___published_class( '" . EngineMarker::SUBJECT_CLASS_PREFIX . "' . substr( hash( 'sha256', \$token ), 0, 12 ) )",
    );

    public static function source(): string
    {
        return str_replace(array('__DEVICE_INLINE__', '__DEVICE_CLASS__', '__DEVICE_DOCUMENT__', '__DOCUMENT_SCOPE__', '__VIEWPORT_ENTRANCE__', '__RESPONSIVE_FRAGMENT__', '__TRANSFORM_TOGGLE__', '__TRANSFORM_TOGGLE_TRIGGER__', '__FIELD_REVEAL__', '__FIELD_REVEAL_TRIGGER__', '__CHOICE_SCROLLER__', '__PANEL_CLASS_TOGGLE__', '__DIALOG_TRIGGER_LABEL__', '__SUBJECT_BASE__', '__SUBJECT_CLASS_PREFIX__', '__LABEL_FOR__', '__TAB_ATTRIBUTES__'), array(CaptureEvidence::DEVICE_INLINE, CaptureEvidence::DEVICE_CLASS, CaptureEvidence::DEVICE_DOCUMENT, CaptureEvidence::DOCUMENT_SCOPE, CaptureEvidence::VIEWPORT_ENTRANCE, CaptureEvidence::RESPONSIVE_FRAGMENT, CaptureEvidence::TRANSFORM_TOGGLE, CaptureEvidence::TRANSFORM_TOGGLE_TRIGGER, CaptureEvidence::FIELD_REVEAL, CaptureEvidence::FIELD_REVEAL_TRIGGER, CapturedChoiceGroupProjector::SCROLLER_ATTRIBUTE, CapturedPanelClassProjector::ATTRIBUTE, CaptureEvidence::DIALOG_TRIGGER_LABEL, EngineMarker::SUBJECT_BASE_CLASS, EngineMarker::SUBJECT_CLASS_PREFIX, RenderMetadataVocabulary::LABEL_FOR, RenderMetadataVocabulary::TAB_ATTRIBUTES), <<<'PHP'
add_filter( 'render_block', static function ( string $content, array $block ) use ( $blocks_engine_attribute ): string {
    // RichText stays editable without introducing a published label box.
    $control_label = true === ( $block['attrs']['metadata']['blocksEngineControlLabel'] ?? null );
    if ( 'core/paragraph' === ( $block['blockName'] ?? '' ) && $control_label ) {
        return preg_replace( '/^<p\b[^>]*>(.*)<\/p>\s*$/s', '$1', trim( $content ) ) ?? $content;
    }
    // A core paragraph standing for a sibling `<label for>` publishes as that
    // label, keeping the control's accessible name and the source topology.
    $label_for = $block['attrs']['metadata']['__LABEL_FOR__'] ?? null;
    if ( 'core/paragraph' === ( $block['blockName'] ?? '' ) && is_string( $label_for ) && '' !== $label_for ) {
        $label = preg_replace_callback( '/^(\s*)<p\b/', static fn ( array $match ): string => $match[1] . '<label for="' . esc_attr( $label_for ) . '"', $content, 1, $opened );
        $label = 1 === $opened && null !== $label ? preg_replace( '/<\/p>(\s*)$/', '</label>$1', $label, 1, $closed ) : null;
        if ( null !== $label && 1 === $closed ) $content = $label;
    }
    // Core containers own CSS-drawn control boxes in the editor. On the
    // front end keep their authored box attributes, not group layout chrome.
    $original = $content;
    $box = $block['attrs']['metadata']['blocksEngineControlBox'] ?? null;
    if ( 'core/group' === ( $block['blockName'] ?? '' ) && is_array( $box ) ) {
        if ( isset( $box['class'] ) && ! is_string( $box['class'] ) ) return $original;
        $processor = new WP_HTML_Tag_Processor( $content );
        if ( $processor->next_tag() ) {
            $classes = preg_split( '/\s+/', (string) $processor->get_attribute( 'class' ) );
            if ( false === $classes ) return $original;
            $markers = array_filter( $classes, static fn ( string $class ): bool => str_starts_with( $class, 'blocks-engine-' ) || str_starts_with( $class, 'be-inline-geometry-' ) );
            $box['class'] = trim( ( is_string( $box['class'] ?? null ) ? $box['class'] : '' ) . ' ' . implode( ' ', $markers ) );
            $processor->remove_attribute( 'class' );
            $processor->remove_attribute( 'style' );
            foreach ( $box as $name => $value ) {
                if ( ! is_string( $value ) || ! $blocks_engine_attribute( $name, array( 'class', 'style', 'id', 'type', 'name', 'title', 'tabindex', 'disabled', 'hidden', 'inert', 'role' ), true, true, true ) ) continue;
                $processor->set_attribute( $name, 'style' === $name ? safecss_filter_attr( $value ) : $value );
            }
            $content = $processor->get_updated_html();
            if ( $control_label ) {
                // The nested Core button is an editor-only RichText surface, but
                // the settings an author gives it (color, typography, spacing)
                // style the published control: carry its block-support classes
                // and inline style onto the native box it collapses into.
                $label_classes = array();
                $label_style = '';
                $matched = preg_match( '/<div\b[^>]*>\s*<div\b[^>]*>\s*(<button\b[^>]*>)/', $content, $label_tag );
                if ( false === $matched ) return $original;
                if ( 1 === $matched ) {
                    $label = new WP_HTML_Tag_Processor( $label_tag[1] );
                    if ( $label->next_tag() ) {
                        $classes = preg_split( '/\s+/', (string) $label->get_attribute( 'class' ), -1, PREG_SPLIT_NO_EMPTY );
                        if ( false === $classes ) return $original;
                        $label_classes = array_values( array_filter( $classes, static fn ( string $class ): bool => str_starts_with( $class, 'has-' ) ) );
                        $label_style = trim( (string) $label->get_attribute( 'style' ) );
                    }
                }
                $content = preg_replace( '/(<div\b[^>]*>)\s*<div\b[^>]*>\s*<button\b[^>]*>([\s\S]*)<\/button>\s*<\/div>\s*(<\/div>\s*)$/', '$1$2$3', $content, 1 );
                if ( null === $content ) return $original;
                if ( array() !== $label_classes || '' !== $label_style ) {
                    $published = new WP_HTML_Tag_Processor( $content );
                    if ( $published->next_tag() ) {
                        $class = trim( (string) $published->get_attribute( 'class' ) . ' ' . implode( ' ', $label_classes ) );
                        if ( '' !== $class ) $published->set_attribute( 'class', $class );
                        $style = rtrim( trim( (string) $published->get_attribute( 'style' ) ), ';' );
                        if ( '' !== $label_style ) $published->set_attribute( 'style', '' === $style ? $label_style : $style . ';' . $label_style );
                        $content = $published->get_updated_html();
                    }
                }
            }
            $control_tag = $block['attrs']['metadata']['blocksEngineControlTagName'] ?? null;
            if ( in_array( $control_tag, array( 'button', 'a', 'span', 'i', 'b', 'em', 'strong', 'small' ), true ) ) {
                // Core's editor keeps a selectable group; the published control
                // must remain a native button, and an icon inside it the inline
                // element it was, without an extra containing box.
                $content = preg_replace( '/^<div\b/', '<' . $control_tag, $content, 1 );
                if ( null === $content ) return $original;
                return preg_replace( '/<\/div>\s*$/', '</' . $control_tag . '>', $content, 1 ) ?? $original;
            }
            return $content;
        }
    }
    // Core saves tab buttons bare; what a source tab carried lands on its button.
    $tab_attributes = $block['attrs']['metadata']['__TAB_ATTRIBUTES__'] ?? null;
    if ( 'core/tab-list' === ( $block['blockName'] ?? '' ) && is_array( $tab_attributes ) ) {
        $tabs = new WP_HTML_Tag_Processor( $content );
        foreach ( $tab_attributes as $tab ) {
            if ( ! $tabs->next_tag( 'button' ) ) break;
            $entrance = is_array( $tab ) ? $tab['__VIEWPORT_ENTRANCE__'] ?? null : null;
            if ( is_string( $entrance ) ) $tabs->set_attribute( '__VIEWPORT_ENTRANCE__', $entrance );
        }
        $content = $tabs->get_updated_html();
    }
    $attributes = $block['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? null;
    if ( ! is_array( $attributes ) || array() === $attributes || '' === $content ) return $content;
    // A button's accessible name and disabled state belong to its control, not
    // core's wrapper.
    if ( 'core/button' === ( $block['blockName'] ?? '' ) && ( is_string( $attributes['aria-label'] ?? null ) || isset( $attributes['disabled'] ) ) ) {
        $link = new WP_HTML_Tag_Processor( $content );
        if ( $link->next_tag( array( 'class_name' => 'wp-block-button__link' ) ) ) {
            if ( is_string( $attributes['aria-label'] ?? null ) && null === $link->get_attribute( 'aria-label' ) ) $link->set_attribute( 'aria-label', $attributes['aria-label'] );
            // A link an author gave the button in the editor makes it usable.
            if ( isset( $attributes['disabled'] ) && null === $link->get_attribute( 'href' ) ) $link->set_attribute( 'disabled', true );
            $content = $link->get_updated_html();
        }
        unset( $attributes['aria-label'], $attributes['disabled'] );
    }
    $processor = new WP_HTML_Tag_Processor( $content );
    if ( ! $processor->next_tag() ) return $content;
    $entrance = $attributes['__VIEWPORT_ENTRANCE__'] ?? null;
    $state = is_string( $entrance ) ? json_decode( $entrance, true ) : null;
    if ( is_array( $state ) && is_array( $state['attributes'] ?? null ) ) {
        $poses = $state['attributes'];
        $class = $poses['class'] ?? null;
        unset( $poses['class'] );
        // Button motion is projected onto the link, not core's layout wrapper.
        // Class poses stay on the wrapper, which saves the source className.
        if ( 'core/button' === ( $block['blockName'] ?? '' ) && array() !== $poses ) {
            $link = new WP_HTML_Tag_Processor( $content );
            if ( $link->next_tag( array( 'class_name' => 'wp-block-button__link' ) ) ) {
                $link->set_attribute( '__VIEWPORT_ENTRANCE__', wp_json_encode( array( 'attributes' => $poses ) + $state ) );
                $content = $link->get_updated_html();
                $processor = new WP_HTML_Tag_Processor( $content );
                $processor->next_tag();
                $state['attributes'] = is_array( $class ) ? array( 'class' => $class ) : array();
            }
        }
        // Projected rules address a carrier's source class tokens through
        // subject classes, so a replayed token brings its subject class along.
        if ( is_array( $class ) && is_array( $state['attributes']['class'] ?? null ) && $processor->has_class( '__SUBJECT_BASE__' ) ) {
            foreach ( array( 'before', 'after' ) as $pose ) {
                if ( ! is_string( $class[ $pose ] ?? null ) ) continue;
                $tokens = preg_split( '/\s+/', $class[ $pose ], -1, PREG_SPLIT_NO_EMPTY );
                if ( false === $tokens ) return $original;
                foreach ( $tokens as $token ) $tokens[] = '__SUBJECT_CLASS_PREFIX__' . substr( hash( 'sha256', $token ), 0, 12 );
                $state['attributes']['class'][ $pose ] = implode( ' ', $tokens );
            }
        }
        if ( array() === $state['attributes'] ) unset( $attributes['__VIEWPORT_ENTRANCE__'] );
        elseif ( $state !== json_decode( $entrance, true ) ) $attributes['__VIEWPORT_ENTRANCE__'] = wp_json_encode( $state );
    }
    foreach ( $attributes as $name => $value ) {
        if ( ! is_string( $value ) || ! $blocks_engine_attribute( $name, array( 'role', 'lang', 'dir', 'hidden', 'inert', 'tabindex', '__DEVICE_INLINE__', '__DEVICE_CLASS__', '__DEVICE_DOCUMENT__', '__DOCUMENT_SCOPE__', '__VIEWPORT_ENTRANCE__', '__RESPONSIVE_FRAGMENT__', '__TRANSFORM_TOGGLE__', '__TRANSFORM_TOGGLE_TRIGGER__', '__FIELD_REVEAL__', '__FIELD_REVEAL_TRIGGER__', '__CHOICE_SCROLLER__', '__PANEL_CLASS_TOGGLE__', '__DIALOG_TRIGGER_LABEL__' ), true, true ) ) continue;
        if ( null === $processor->get_attribute( $name ) ) $processor->set_attribute( $name, '' === $value ? true : $value );
    }
    return $processor->get_updated_html();
}, 10, 2 );
PHP);
    }
}
