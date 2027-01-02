<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/**
 * Core's comment form prints the source form's title. Core keeps the id its
 * reply script looks for, the cancel link and the title of a threaded reply.
 */
final class CommentReplyTitleRuntime
{
    public static function source(): string
    {
        return str_replace('__COMMENT_REPLY_TITLE__', RenderMetadataVocabulary::COMMENT_REPLY_TITLE, <<<'PHP'
$blocks_engine_comment_reply_title = null;
add_filter( 'render_block_data', static function ( array $block ) use ( &$blocks_engine_comment_reply_title ): array {
    if ( 'core/post-comments-form' === ( $block['blockName'] ?? null ) ) $blocks_engine_comment_reply_title = $block['attrs']['metadata']['__COMMENT_REPLY_TITLE__'] ?? null;
    return $block;
}, 10, 1 );
add_filter( 'comment_form_defaults', static function ( array $defaults ) use ( &$blocks_engine_comment_reply_title ): array {
    $title = $blocks_engine_comment_reply_title;
    if ( ! is_array( $title ) || ! is_string( $title['text'] ?? null ) ) return $defaults;
    $tag = in_array( $title['tag'] ?? null, array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p' ), true ) ? $title['tag'] : 'div';
    $style = is_string( $title['style'] ?? null ) ? safecss_filter_attr( $title['style'] ) : '';
    $defaults['title_reply'] = esc_html( $title['text'] );
    $defaults['title_reply_before'] = '<' . $tag . ' id="reply-title" class="comment-reply-title"' . ( '' === $style ? '' : ' style="' . esc_attr( $style ) . '"' ) . '>';
    $defaults['title_reply_after'] = '</' . $tag . '>';
    return $defaults;
}, 10, 1 );
PHP);
    }
}
