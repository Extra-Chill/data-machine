<?php
/**
 * Pure-PHP smoke test for WordPress publish content-format handling.
 *
 * Run with: php tests/wordpress-publish-content-format-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Core {
    class PluginSettings {

        public static function get( string $key, array $default_value = array() ): array {
            unset( $key );
            return $default_value;
        }
    }
}

namespace {
    if ( ! function_exists( 'wp_register_ability' ) ) {
        function wp_register_ability( string $name, array $args ): void {
            $GLOBALS['__publish_format_abilities'][ $name ] = $args;
        }
    }

    if ( ! defined( 'ABSPATH' ) ) {
        define( 'ABSPATH', __DIR__ . '/' );
    }

    $failed = 0;
    $total  = 0;

    function assert_publish_format( string $name, bool $condition ): void {
        global $failed, $total;
        ++$total;
        if ( $condition ) {
            echo "  PASS: {$name}\n";
            return;
        }
        echo "  FAIL: {$name}\n";
        ++$failed;
    }

    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {

            private string $code;
            private string $message;
            private $data;

            public function __construct( string $code = '', string $message = '', $data = null ) {
                $this->code    = $code;
                $this->message = $message;
                $this->data    = $data;
            }

            public function get_error_code(): string {
                return $this->code;
            }

            public function get_error_message(): string {
                return $this->message;
            }

            public function get_error_data() {
                return $this->data;
            }
        }
    }

    $GLOBALS['__publish_format_filters']     = array();
    $GLOBALS['__publish_format_posts']       = array();
    $GLOBALS['__publish_format_meta']        = array();
    $GLOBALS['__publish_format_next_id']     = 100;
    $GLOBALS['__publish_format_conversions'] = array();
    $GLOBALS['__publish_format_taxonomy_failure'] = '';
    $GLOBALS['__publish_format_terms']            = array();

    if ( ! function_exists( 'doing_action' ) ) {
        function doing_action( string $hook ): bool {
            unset( $hook );
            return false;
        }
    }

    if ( ! function_exists( 'did_action' ) ) {
        function did_action( string $hook ): int {
            unset( $hook );
            return 1;
        }
    }

    if ( ! function_exists( 'add_filter' ) ) {
        function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
            $GLOBALS['__publish_format_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
        }
    }

    if ( ! function_exists( 'apply_filters' ) ) {
        function apply_filters( string $hook, $value, ...$args ) {
            if ( empty( $GLOBALS['__publish_format_filters'][ $hook ] ) ) {
                return $value;
            }

            ksort( $GLOBALS['__publish_format_filters'][ $hook ] );
            foreach ( $GLOBALS['__publish_format_filters'][ $hook ] as $callbacks ) {
                foreach ( $callbacks as $registered_callback ) {
                    list( $callback, $accepted_args ) = $registered_callback;
                    $value                            = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
                }
            }
            return $value;
        }
    }

    if ( ! function_exists( 'sanitize_key' ) ) {
        function sanitize_key( $key ): string {
            return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) );
        }
    }

    if ( ! function_exists( 'sanitize_text_field' ) ) {
        function sanitize_text_field( $value ): string {
            return trim( (string) $value );
        }
    }

    if ( ! function_exists( 'wp_unslash' ) ) {
        function wp_unslash( $value ) {
            return $value;
        }
    }

    if ( ! function_exists( 'wp_strip_all_tags' ) ) {
        function wp_strip_all_tags( $value ): string {
            return strip_tags( (string) $value );
        }
    }

    if ( ! function_exists( 'wp_filter_post_kses' ) ) {
        function wp_filter_post_kses( $content ): string {
            return (string) $content;
        }
    }

    if ( ! function_exists( 'esc_url' ) ) {
        function esc_url( $url ): string {
            $sanitized = filter_var( (string) $url, FILTER_SANITIZE_URL );
            return is_string( $sanitized ) ? $sanitized : '';
        }
    }

    if ( ! function_exists( 'esc_url_raw' ) ) {
        function esc_url_raw( $url ): string {
            return esc_url( $url );
        }
    }

    if ( ! function_exists( 'esc_html' ) ) {
        function esc_html( $text ): string {
            return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
        }
    }

    if ( ! function_exists( '__' ) ) {
        function __( $text, $domain = 'default' ) {
            unset( $domain );
            return $text;
        }
    }

    if ( ! function_exists( 'is_wp_error' ) ) {
        function is_wp_error( $thing ): bool {
            return $thing instanceof WP_Error;
        }
    }

    if ( ! function_exists( 'get_current_user_id' ) ) {
        function get_current_user_id(): int {
            return 0;
        }
    }

    if ( ! function_exists( 'get_users' ) ) {
        function get_users( array $args = array() ): array {
            unset( $args );
            return array( 1 );
        }
    }

    if ( ! function_exists( 'wp_insert_post' ) ) {
        function wp_insert_post( array $post_data, bool $wp_error = false ) {
            unset( $wp_error );
            $id = $GLOBALS['__publish_format_next_id']++;

            $post_data['ID']                          = $id;
            $GLOBALS['__publish_format_posts'][ $id ] = (object) $post_data;

            return $id;
        }
    }

    if ( ! function_exists( 'get_permalink' ) ) {
        function get_permalink( int $post_id ): string {
            return "https://example.test/?p={$post_id}";
        }
    }

    if ( ! class_exists( 'WP_Term' ) ) {
        class WP_Term {

            public int $term_id     = 0;
            public string $name     = '';
            public string $slug     = '';
            public string $taxonomy = '';
        }
    }

    if ( ! function_exists( 'do_action' ) ) {
        function do_action( string $hook, ...$args ): void {
            unset( $hook, $args );
        }
    }

    if ( ! function_exists( 'taxonomy_exists' ) ) {
        function taxonomy_exists( string $taxonomy ): bool {
            return in_array( $taxonomy, array( 'category', 'region' ), true );
        }
    }

    if ( ! function_exists( 'absint' ) ) {
        function absint( $value ): int {
            return abs( (int) $value );
        }
    }

    if ( ! function_exists( 'sanitize_title' ) ) {
        function sanitize_title( $title ): string {
            return trim( (string) preg_replace( '/[^a-z0-9_]+/', '-', strtolower( (string) $title ) ), '-' );
        }
    }

    if ( ! function_exists( 'get_term' ) ) {
        function get_term( int $term_id, string $taxonomy = '' ) {
            unset( $taxonomy );
            return $GLOBALS['__publish_format_terms'][ $term_id ] ?? null;
        }
    }

	if ( ! function_exists( 'get_terms' ) ) {
		function get_terms( array $args ): array {
			unset( $args );
			return array();
		}
	}

    if ( ! function_exists( 'get_term_by' ) ) {
        function get_term_by( string $field, $value, string $taxonomy ) {
            unset( $field, $value, $taxonomy );
            return false;
        }
    }

    if ( ! function_exists( 'wp_insert_term' ) ) {
        function wp_insert_term( $term, string $taxonomy, array $args = array() ) {
            unset( $args );
            if ( 'insert' === $GLOBALS['__publish_format_taxonomy_failure'] ) {
                return new WP_Error( 'term_insert_failed', 'Term creation failed.' );
            }
            $created           = new WP_Term();
            $created->term_id  = crc32( (string) $term );
            $created->name     = (string) $term;
            $created->slug     = sanitize_title( $term );
            $created->taxonomy = $taxonomy;

            $GLOBALS['__publish_format_terms'][ $created->term_id ] = $created;
            return array( 'term_id' => $created->term_id );
        }
    }

    if ( ! function_exists( 'wp_set_object_terms' ) ) {
        function wp_set_object_terms( int $post_id, array $term_ids, string $taxonomy ) {
            unset( $post_id, $taxonomy );
            if ( 'assign' === $GLOBALS['__publish_format_taxonomy_failure'] ) {
                return new WP_Error( 'term_assignment_failed', 'Term assignment failed.' );
            }
            return $term_ids;
        }
    }

    if ( ! function_exists( 'update_post_meta' ) ) {
        function update_post_meta( int $post_id, string $key, $value ): void {
            $GLOBALS['__publish_format_meta'][ $post_id ][ $key ] = $value;
        }
    }

    function blocks_engine_php_transformer_convert_format( string $content, string $from, string $to, array $options = array() ): array {
        unset( $options );
        $GLOBALS['__publish_format_conversions'][] = array( $from, $to, $content );

        if ( 'blocks' === $from && str_contains( $content, '<!-- wp:' ) && ! str_contains( $content, '<!-- /wp:' ) ) {
            return array(
                'schema'      => 'blocks-engine/php-transformer/result/v1',
                'status'      => 'failed',
                'diagnostics' => array(
                    array(
                        'code'    => 'blocks_unclosed_comment',
                        'message' => 'Serialized block markup contains an unclosed block comment.',
                    ),
                ),
            );
        }

        if ( $from === $to && 'blocks' === $to ) {
            return array(
                'schema'            => 'blocks-engine/php-transformer/result/v1',
                'status'            => 'success',
                'serialized_blocks' => str_replace( array( "\r\n", "\r" ), "\n", $content ),
                'documents'         => array(),
            );
        }

        if ( 'html' === $from && 'blocks' === $to ) {
            return array(
                'schema'            => 'blocks-engine/php-transformer/result/v1',
                'status'            => 'success',
                'serialized_blocks' => "<!-- wp:paragraph -->\n{$content}\n<!-- /wp:paragraph -->",
                'documents'         => array(),
            );
        }

        if ( 'markdown' === $from && 'blocks' === $to ) {
            $html = preg_replace( '/^# (.+)$/m', '<h1>$1</h1>', $content );
            $html = preg_replace( '/\*\*([^*]+)\*\* \[([^\]]+)\]\(([^)]+)\)/', '<strong>$1</strong> <a href="$3">$2</a>', $html );
            return array(
                'schema'            => 'blocks-engine/php-transformer/result/v1',
                'status'            => 'success',
                'serialized_blocks' => "<!-- wp:paragraph -->\n{$html}\n<!-- /wp:paragraph -->",
                'documents'         => array(),
            );
        }

        return array(
            'schema'      => 'blocks-engine/php-transformer/result/v1',
            'status'      => 'failed',
            'diagnostics' => array(
                array(
                    'code'    => 'unsupported',
                    'message' => "Unsupported {$from} to {$to}.",
                ),
            ),
        );
    }

    function published_post_content( array $result ): string {
        $post_id = isset( $result['post_id'] ) ? (int) $result['post_id'] : 0;
        $post    = $GLOBALS['__publish_format_posts'][ $post_id ] ?? null;

        if ( ! $post && function_exists( 'get_post' ) ) {
            $post = get_post( $post_id );
        }

        return is_object( $post ) && isset( $post->post_content ) ? (string) $post->post_content : '';
    }

    add_filter(
        'datamachine_post_content_format',
        static function ( string $format, string $post_type ): string {
            return 'wiki' === $post_type ? 'markdown' : $format;
        },
        10,
        2
    );

    require_once dirname( __DIR__ ) . '/inc/Core/Content/ContentFormat.php';
    require_once dirname( __DIR__ ) . '/inc/Core/SourceDate.php';
    require_once dirname( __DIR__ ) . '/inc/Core/WordPress/PostTracking.php';
    require_once dirname( __DIR__ ) . '/inc/Core/WordPress/WordPressSettingsResolver.php';
    require_once dirname( __DIR__ ) . '/inc/Core/WordPress/WordPressPublishHelper.php';
    require_once dirname( __DIR__ ) . '/inc/Core/Selection/SelectionMode.php';
    require_once dirname( __DIR__ ) . '/inc/Core/WordPress/TaxonomyHandler.php';
	require_once dirname( __DIR__ ) . '/inc/Core/WordPress/TermAliases.php';
    require_once dirname( __DIR__ ) . '/inc/Abilities/AbilityRegistration.php';
    require_once dirname( __DIR__ ) . '/inc/Abilities/Taxonomy/ResolveTermAbility.php';
    require_once dirname( __DIR__ ) . '/inc/Abilities/Publish/PublishWordPressAbility.php';

    $ability = new \DataMachine\Abilities\Publish\PublishWordPressAbility();

    $invalid_result = $ability->execute( array( 'title' => '', 'content' => '', 'post_type' => 'post' ) );
    assert_publish_format( 'invalid-publish-returns-native-error', is_wp_error( $invalid_result ) );
    assert_publish_format( 'invalid-publish-error-has-stable-code', 'publish_parameters_required' === $invalid_result->get_error_code() );
    assert_publish_format( 'invalid-publish-error-has-http-status', 400 === ( $invalid_result->get_error_data()['status'] ?? 0 ) );

    $html_result = $ability->execute(
        array(
            'title'      => 'HTML post',
            'content'    => '<p>Hello HTML.</p>',
            'post_type'  => 'post',
            'source_url' => 'https://example.test/source',
        )
    );
    $html_content = published_post_content( $html_result );
    assert_publish_format( 'default-html-publish-succeeds', true === ( $html_result['success'] ?? false ) );
    assert_publish_format( 'default-html-converts-to-block-storage', false !== strpos( $html_content, '<!-- wp:paragraph -->' ) );
    assert_publish_format( 'default-html-attribution-converted-with-content', false !== strpos( $html_content, '<strong>Source:</strong>' ) );

    $explicit_html_result = $ability->execute(
        array(
            'title'          => 'Explicit HTML post',
            'content'        => '<p>Explicit HTML.</p>',
            'content_format' => 'html',
            'post_type'      => 'post',
        )
    );
    $explicit_html_content = published_post_content( $explicit_html_result );
    assert_publish_format( 'explicit-html-publish-succeeds', true === ( $explicit_html_result['success'] ?? false ) );
    assert_publish_format( 'explicit-html-converts-to-block-storage', false !== strpos( $explicit_html_content, '<!-- wp:paragraph -->' ) );

    $markdown_result = $ability->execute(
        array(
            'title'          => 'Markdown post',
            'content'        => "# Markdown\n\nBody.",
            'content_format' => 'markdown',
            'post_type'      => 'post',
            'source_url'     => 'https://example.test/markdown',
        )
    );
    $markdown_content = published_post_content( $markdown_result );
    assert_publish_format( 'markdown-source-publish-succeeds', true === ( $markdown_result['success'] ?? false ) );
    assert_publish_format( 'markdown-source-converts-to-block-storage', false !== strpos( $markdown_content, '<!-- wp:paragraph -->' ) );
    assert_publish_format( 'markdown-source-attribution-starts-as-markdown', false !== strpos( $markdown_content, '<strong>Source:</strong>' ) );

    $blocks_result = $ability->execute(
        array(
            'title'          => 'Blocks post',
            'content'        => "<!-- wp:paragraph -->\n<p>Block content.</p>\n<!-- /wp:paragraph -->",
            'content_format' => 'blocks',
            'post_type'      => 'post',
            'source_url'     => 'https://example.test/blocks',
        )
    );
    $blocks_content = published_post_content( $blocks_result );
    assert_publish_format( 'blocks-source-publish-succeeds', true === ( $blocks_result['success'] ?? false ) );
    assert_publish_format( 'blocks-source-stays-block-storage', false !== strpos( $blocks_content, '<!-- wp:paragraph -->' ) );
    assert_publish_format( 'blocks-source-attribution-stays-blocks', false !== strpos( $blocks_content, 'https://example.test/blocks' ) );

    $wiki_result = $ability->execute(
        array(
            'title'          => 'Markdown wiki',
            'content'        => "# Wiki\n\nStored as markdown.",
            'content_format' => 'markdown',
            'post_type'      => 'wiki',
            'source_url'     => 'https://example.test/wiki',
        )
    );
    $wiki_content = published_post_content( $wiki_result );
    assert_publish_format( 'markdown-backed-post-type-publish-succeeds', true === ( $wiki_result['success'] ?? false ) );
    assert_publish_format( 'markdown-backed-post-type-stores-markdown', false === strpos( $wiki_content, '<!-- wp:' ) );
    assert_publish_format( 'markdown-backed-attribution-stays-markdown', false !== strpos( $wiki_content, '**Source:** [https://example.test/wiki](https://example.test/wiki)' ) );

    $posts_before_taxonomy_failure = count( $GLOBALS['__publish_format_posts'] );
    $GLOBALS['__publish_format_taxonomy_failure'] = 'insert';
    $partial_taxonomy_result = $ability->execute(
        array(
            'title'      => 'Partial taxonomy post',
            'content'    => '<p>Persist this post.</p>',
            'post_type'  => 'post',
            'taxonomies' => array( 'category' => array( 'Broken term' ) ),
        )
    );
    $GLOBALS['__publish_format_taxonomy_failure'] = '';
    assert_publish_format( 'taxonomy-failure-does-not-report-total-publish-failure', true === ( $partial_taxonomy_result['success'] ?? false ) );
    assert_publish_format( 'taxonomy-failure-leaves-created-post-observable', $posts_before_taxonomy_failure + 1 === count( $GLOBALS['__publish_format_posts'] ) );
    assert_publish_format( 'taxonomy-failure-is-returned-in-structured-diagnostics', 'term_insert_failed' === ( $partial_taxonomy_result['taxonomy_results']['category']['errors'][0]['code'] ?? '' ) );
    assert_publish_format( 'taxonomy-failure-is-logged-as-warning', in_array( 'warning', array_column( $partial_taxonomy_result['logs'], 'level' ), true ) );

    $GLOBALS['__publish_format_taxonomy_failure'] = 'assign';
    $failed_assignment_result = $ability->execute(
        array(
            'title'      => 'Failed assignment post',
            'content'    => '<p>Persist this post.</p>',
            'post_type'  => 'post',
            'taxonomies' => array( 'region' => 'North' ),
        )
    );
    $GLOBALS['__publish_format_taxonomy_failure'] = '';
    $failed_assignment = $failed_assignment_result['taxonomy_results']['region'] ?? array();
    assert_publish_format( 'assignment-failure-keeps-result-shape', array( 'success', 'term_ids', 'errors' ) === array_keys( $failed_assignment ) );
    assert_publish_format( 'assignment-failure-reports-code-and-term-ids', 'term_assignment_failed' === ( $failed_assignment['errors'][0]['code'] ?? '' ) && array( crc32( 'North' ) ) === ( $failed_assignment['errors'][0]['term_ids'] ?? null ) );

    $GLOBALS['__publish_format_terms'] = array();
    $reserved_result = $ability->execute(
        array(
            'title'      => 'Reserved mode post',
            'content'    => '<p>Reserved modes are not terms.</p>',
            'post_type'  => 'post',
            'taxonomies' => array(
                'region'   => 'ai_decides',
                'category' => array( 'skip', 'News' ),
            ),
        )
    );
    assert_publish_format( 'reserved-mode-post-still-publishes', true === ( $reserved_result['success'] ?? false ) );
    assert_publish_format( 'reserved-mode-is-never-a-term', array( 'News' ) === array_column( $GLOBALS['__publish_format_terms'], 'name' ) );
    assert_publish_format(
        'reserved-mode-result-has-no-term-ids',
        array(
            'success'  => true,
            'term_ids' => array(),
        ) === ( $reserved_result['taxonomy_results']['region'] ?? null )
    );

    $ability_source = file_get_contents( dirname( __DIR__ ) . '/inc/Abilities/Publish/PublishWordPressAbility.php' );
    $handler_source = file_get_contents( dirname( __DIR__ ) . '/inc/Core/Steps/Publish/Handlers/WordPress/WordPress.php' );
    assert_publish_format( 'ability-schema-exposes-content-format', false !== strpos( $ability_source, "'content_format'" ) );
    assert_publish_format( 'handler-tool-schema-exposes-content-format', false !== strpos( $handler_source, "'content_format'" ) );
    assert_publish_format( 'handler-tool-no-longer-demands-html-only', false === strpos( $handler_source, 'content in HTML format' ) );

    echo "\nWordPress publish content-format smoke: {$total} assertions, {$failed} failures.\n";

    exit( min( 1, $failed ) );
}
