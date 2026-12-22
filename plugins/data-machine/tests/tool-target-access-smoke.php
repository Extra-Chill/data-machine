<?php
/**
 * Pure-PHP smoke test: content tools honour the acting principal's access.
 *
 * Covers staged insertion, image targets, the post reader and capability-gated
 * memory files.
 *
 * Run with: php tests/tool-target-access-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static bool $allowed = true;
		public static function can_wp_capability( string $capability, ...$args ): bool {
			unset( $capability, $args );
			return self::$allowed;
		}
		public static function can_read_post( $post ): bool {
			unset( $post );
			return true;
		}
	}
}

namespace DataMachine\Abilities\Content {
	class BlogContext {
		public static function enter( array $input ): array {
			unset( $input );
			return array();
		}
		public static function leave( $ctx ): void {}
		public static function run_on_origin( $ctx, callable $callback ) {
			unset( $ctx );
			return $callback();
		}
		public static function with_blog_id( array $input, int $blog_id ): array {
			unset( $blog_id );
			return $input;
		}
	}
	class CanonicalDiffPreview {
		public static function build( array $diff ): array {
			return $diff;
		}
	}
	class ContentActionHandlers {
		public static function consume_receipt( string $kind, array $input, array $payload, array $receipt ) {
			unset( $kind, $input, $payload );
			return $receipt ? true : new \WP_Error( 'receipt_required', 'Receipt required.' );
		}
	}
}

namespace DataMachine\Engine\AI\Actions {
	class PendingActionStore {
		public static function generate_id(): string {
			return 'act_1';
		}
	}
	class PendingActionHelper {
		public static function stage( array $args ): array {
			return array( 'staged' => true, 'action_id' => $args['action_id'] );
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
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
	class WP_Post {
		public int $ID               = 5;
		public string $post_title    = 'Title';
		public string $post_content  = 'Body';
		public string $post_excerpt  = '';
		public string $post_status   = 'publish';
		public string $post_password = '';
		public int $post_author      = 1;
	}
	class WP_Agent_Memory_Registry {
		public static function register( ...$args ): void {}
		public static function get_all( ...$args ): array {
			return array();
		}
	}
	class WP_Agent_Context_Injection_Policy {
		public const NEVER  = 'never';
		public const ALWAYS = 'always';
		public static function normalize( string $policy ): string {
			return $policy;
		}
	}

	$GLOBALS['tta_post']    = new WP_Post();
	$GLOBALS['tta_writes']  = 0;
	$GLOBALS['tta_filters'] = array();

	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
	function user_can( $user_id, string $capability ): bool {
		unset( $capability );
		return 1 === $user_id;
	}
	function get_current_user_id(): int {
		return 0;
	}
	function do_action( ...$args ): void {}
	function sanitize_file_name( $name ): string {
		return (string) $name;
	}
	function sanitize_key( $key ): string {
		return strtolower( (string) $key );
	}
	function absint( $value ): int {
		return abs( (int) $value );
	}
	function __( $text ) {
		return $text;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		unset( $args );
		return $GLOBALS['tta_filters'][ $hook ] ?? $value;
	}
	function sanitize_text_field( $value ): string {
		return trim( (string) $value );
	}
	function get_site_option( $name, $fallback = false ) {
		unset( $name );
		return $fallback;
	}
	function get_post( $id ) {
		unset( $id );
		return $GLOBALS['tta_post'];
	}
	function wp_update_post( array $post, bool $wp_error = false ): int {
		unset( $wp_error );
		++$GLOBALS['tta_writes'];
		return $post['ID'];
	}
	function parse_blocks( string $content ): array {
		return array( $content );
	}
	function wp_kses_post( $content ): string {
		return (string) $content;
	}
	function wp_strip_all_tags( $content ): string {
		return strip_tags( (string) $content );
	}
	function is_post_publicly_viewable( $post ): bool {
		return 'publish' === $post->post_status;
	}
	function get_permalink( $id ): string {
		return 'https://example.test/?p=' . $id;
	}
	function get_post_type( $id ): string {
		unset( $id );
		return 'post';
	}
	function get_the_date( ...$args ): string {
		return '2026-01-01 00:00:00';
	}
	function get_the_author_meta( ...$args ): string {
		return 'Author';
	}
	function get_bloginfo( $key ): string {
		unset( $key );
		return 'Site';
	}
	function get_post_thumbnail_id( $id ): int {
		unset( $id );
		return 0;
	}
	function get_post_meta( $id ): array {
		unset( $id );
		return array( 'internal_note' => array( 'value' ) );
	}

	$root = dirname( __DIR__ );
	require_once $root . '/vendor/wordpress/agents-api/src/Context/class-wp-agent-memory-layer.php';
	require_once $root . '/inc/Abilities/Content/InsertContentAbility.php';
	require_once $root . '/inc/Abilities/Media/ImageGenerationAbilities.php';
	require_once $root . '/inc/Abilities/Fetch/GetWordPressPostAbility.php';
	require_once $root . '/inc/Engine/AI/MemoryFileRegistry.php';

	use DataMachine\Abilities\Content\InsertContentAbility;
	use DataMachine\Abilities\Fetch\GetWordPressPostAbility;
	use DataMachine\Abilities\Media\ImageGenerationAbilities;
	use DataMachine\Abilities\PermissionHelper;
	use DataMachine\Engine\AI\MemoryFileRegistry;

	$failures = 0;
	$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
		echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		$failures += $condition ? 0 : 1;
	};

	// insert_content always stages; only an approved action writes.
	$insert = array(
		'post_id'  => 5,
		'content'  => 'New',
		'position' => 'end',
	);
	$result = InsertContentAbility::execute( array( 'preview' => false ) + $insert );
	$assert( ! empty( $result['is_preview'] ) && 0 === $GLOBALS['tta_writes'], 'insert_content stages whatever the input says' );
	$assert( is_wp_error( InsertContentAbility::apply_pending_action( $insert, array(), array() ) ) && 0 === $GLOBALS['tta_writes'], 'applying without a receipt is refused' );
	$result = InsertContentAbility::apply_pending_action( $insert, array(), array( 'id' => 1 ) );
	$assert( ! empty( $result['success'] ) && 1 === $GLOBALS['tta_writes'], 'an approved insertion is written' );

	// Image generation needs edit access to its target post. Without provider
	// configuration an allowed request stops at the next check.
	$code = static fn( array $input ): string => ImageGenerationAbilities::generateImage( array( 'prompt' => 'A tree' ) + $input )->get_error_code();
	PermissionHelper::$allowed = false;
	$assert( 'image_post_forbidden' === $code( array( 'post_id' => 5 ) ), 'image for a post the principal cannot edit is refused' );
	$assert( 'image_generation_not_configured' === $code( array( 'pipeline_job_id' => 9 ) ), 'image without a target post needs no edit check' );
	PermissionHelper::$allowed = true;
	$assert( 'image_generation_not_configured' === $code( array( 'post_id' => 5 ) ), 'image for an editable post passes the check' );

	// Post reader: public content only unless the site opts in.
	$reader = ( new ReflectionClass( GetWordPressPostAbility::class ) )->newInstanceWithoutConstructor();
	$read   = static fn( bool $public_only ) => $reader->execute( array( 'post_id' => 5, 'include_meta' => true, 'public_only' => $public_only ) );
	$assert( ! is_wp_error( $read( true ) ) && ! isset( $read( true )['data']['meta_fields'] ), 'a public post is read without custom fields' );
	$assert( isset( $read( false )['data']['meta_fields'] ), 'other callers still get custom fields' );
	$GLOBALS['tta_filters'] = array( 'datamachine_post_reader_allow_meta' => true );
	$assert( isset( $read( true )['data']['meta_fields'] ), 'a site can allow custom fields' );
	foreach ( array( 'post_status' => 'draft', 'post_password' => 'pw' ) as $field => $value ) {
		$GLOBALS['tta_filters']           = array();
		$GLOBALS['tta_post']              = new WP_Post();
		$GLOBALS['tta_post']->{$field}    = $value;
		$assert( is_wp_error( $read( true ) ), "a non-public post is refused ({$field})" );
		$assert( ! is_wp_error( $read( false ) ), "other callers are unaffected ({$field})" );
		$GLOBALS['tta_filters'] = array( 'datamachine_post_reader_allow_non_public' => true );
		$assert( ! is_wp_error( $read( true ) ), "a site can allow non-public posts ({$field})" );
	}

	// Capability-gated memory files follow the acting principal's ceiling.
	MemoryFileRegistry::register( 'gated.md', 10, array( 'layer' => 'shared', 'editable' => 'manage_options' ) );
	MemoryFileRegistry::register( 'open.md', 10, array( 'layer' => 'agent' ) );
	$assert( MemoryFileRegistry::is_editable( 'gated.md', 1 ), 'an administrator edits a gated file' );
	$assert( ! MemoryFileRegistry::is_editable( 'gated.md', 2 ), 'a user without the capability does not' );
	PermissionHelper::$allowed = false;
	$assert( ! MemoryFileRegistry::is_editable( 'gated.md', 1 ), 'a token without the capability does not edit a gated file for an administrator' );
	$assert( MemoryFileRegistry::is_editable( 'open.md', 1 ), 'ungated files are unaffected' );
	PermissionHelper::$allowed = true;
	define( 'WP_CLI', true );
	$assert( MemoryFileRegistry::is_editable( 'gated.md' ), 'WP-CLI without a user still edits a gated file' );

	exit( $failures ? 1 : 0 );
}
