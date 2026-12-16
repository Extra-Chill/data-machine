<?php
/**
 * Pure-PHP smoke test: upsert-post updates keep stored fields unless supplied.
 *
 * The wp_insert_post() double mirrors core's update behaviour: with an ID it
 * does not merge omitted fields with the stored row, so any field the ability
 * fails to carry forward falls back to core's defaults.
 *
 * Run with: php tests/upsert-post-update-preservation-smoke.php
 *
 * Refs BET-202.
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Abilities {
	class PermissionHelper {
		/** @var array<string,bool> */
		public static array $caps = array();
		public static int $user   = 3;

		public static function can_wp_capability( string $capability, ...$args ): bool {
			unset( $args );
			return self::$caps[ $capability ] ?? false;
		}
		public static function acting_user_id(): int {
			return self::$user;
		}
		public static function can( string $action ): bool {
			return 'use_tools' === $action;
		}
		public static function can_manage(): bool {
			return false;
		}
	}
}

namespace DataMachine\Core\Content {
	class ContentFormat {
		public static function sourceToStored( string $content, string $source_format, string $post_type ) {
			unset( $source_format, $post_type );
			return $content;
		}
	}
}

namespace DataMachine\Core {
	class SourceDate {
		public static function normalizeGmt( $value ): ?string {
			unset( $value );
			return null;
		}
	}
}

namespace DataMachine\Core\WordPress {
	class ResolvePostByPath {
		public static function build_path( $post ): string {
			unset( $post );
			return '';
		}
	}
	class PostTracking {
		public const SOURCE_URL_META_KEY = '_datamachine_source_url';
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
		public int $ID               = 0;
		public string $post_type     = 'post';
		public string $post_title    = '';
		public string $post_content  = '';
		public string $post_status   = 'draft';
		public string $post_name     = '';
		public string $post_password = '';
		public string $post_excerpt  = '';
		public int $post_author      = 0;
		public int $post_parent      = 0;
		public int $menu_order       = 0;
		public string $comment_status = 'closed';
		public string $ping_status    = 'closed';
		public string $post_date      = '2026-01-01 00:00:00';
		public string $post_date_gmt  = '2026-01-01 00:00:00';
	}
	class WP_Post_Type {
		public object $cap;
		public function __construct() {
			$this->cap = (object) array(
				'create_posts'      => 'edit_posts',
				'publish_posts'     => 'publish_posts',
				'edit_others_posts' => 'edit_others_posts',
			);
		}
	}

	$GLOBALS['upsert_smoke_posts'] = array();

	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
	function sanitize_key( $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	function sanitize_title( $title ): string {
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $title ) ), '-' );
	}
	function esc_url_raw( $url ): string {
		return (string) $url;
	}
	function absint( $value ): int {
		return abs( (int) $value );
	}
	function wp_slash( $value ) {
		return is_string( $value ) ? addslashes( $value ) : $value;
	}
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
	function get_post_type_object( string $post_type ) {
		return in_array( $post_type, array( 'post', 'page' ), true ) ? new WP_Post_Type() : null;
	}
	function get_post( $post_id ) {
		$post = $GLOBALS['upsert_smoke_posts'][ (int) $post_id ] ?? null;
		return $post ? clone $post : null;
	}
	function get_post_status( $post_id ) {
		return $GLOBALS['upsert_smoke_posts'][ (int) $post_id ]->post_status ?? false;
	}
	function get_post_meta( $post_id, $key = '', $single = false ) {
		unset( $post_id, $key );
		return $single ? '' : array();
	}
	function get_permalink( $post_id ): string {
		return 'https://example.test/?p=' . (int) $post_id;
	}
	function get_current_user_id(): int {
		return \DataMachine\Abilities\PermissionHelper::$user;
	}
	function is_protected_meta( $key, $type = '' ): bool {
		unset( $type );
		return str_starts_with( (string) $key, '_' );
	}
	function get_taxonomy( $taxonomy ) {
		unset( $taxonomy );
		return false;
	}
	function do_action( ...$args ): void {}

	/**
	 * Core-like insert: an update replaces the row with defaults + supplied fields.
	 */
	function wp_insert_post( array $postarr, bool $wp_error = false ) {
		unset( $wp_error );
		$post                 = new WP_Post();
		$post->ID             = (int) ( $postarr['ID'] ?? ( count( $GLOBALS['upsert_smoke_posts'] ) + 100 ) );
		$post->post_author    = (int) ( $postarr['post_author'] ?? get_current_user_id() );
		$post->post_type      = (string) ( $postarr['post_type'] ?? 'post' );
		$post->post_title     = wp_unslash( (string) ( $postarr['post_title'] ?? '' ) );
		$post->post_content   = wp_unslash( (string) ( $postarr['post_content'] ?? '' ) );
		$post->post_status    = (string) ( $postarr['post_status'] ?? 'draft' );
		$post->post_name      = (string) ( $postarr['post_name'] ?? sanitize_title( $post->post_title ) );
		$post->post_password  = wp_unslash( (string) ( $postarr['post_password'] ?? '' ) );
		$post->post_excerpt   = wp_unslash( (string) ( $postarr['post_excerpt'] ?? '' ) );
		$post->post_parent    = (int) ( $postarr['post_parent'] ?? 0 );
		$post->menu_order     = (int) ( $postarr['menu_order'] ?? 0 );
		$post->comment_status = (string) ( $postarr['comment_status'] ?? 'closed' );
		$post->ping_status    = (string) ( $postarr['ping_status'] ?? 'closed' );

		$GLOBALS['upsert_smoke_posts'][ $post->ID ] = $post;
		return $post->ID;
	}

	function upsert_smoke_seed( int $id, array $fields ): void {
		$post     = new WP_Post();
		$post->ID = $id;
		foreach ( $fields as $key => $value ) {
			$post->{$key} = $value;
		}
		$GLOBALS['upsert_smoke_posts'][ $id ] = $post;
	}

	require_once __DIR__ . '/../inc/Abilities/Content/UpsertPostAbility.php';

	use DataMachine\Abilities\Content\UpsertPostAbility;
	use DataMachine\Abilities\PermissionHelper;

	$failures = array();
	$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
		if ( $condition ) {
			echo "PASS {$label}\n";
			return;
		}
		$failures[] = $label;
		echo "FAIL {$label}\n";
	};

	$stored = array(
		'post_type'      => 'post',
		'post_title'     => 'Original',
		'post_content'   => 'orig',
		'post_name'      => 'original-slug',
		'post_author'    => 4,
		'post_password'  => 'secret',
		'post_parent'    => 9,
		'post_excerpt'   => 'Kept excerpt',
		'menu_order'     => 3,
		'comment_status' => 'open',
		'ping_status'    => 'open',
	);

	// Editor-like principal: may edit this post, may publish.
	PermissionHelper::$user = 2;
	PermissionHelper::$caps = array(
		'edit_posts'        => true,
		'edit_post'         => true,
		'publish_posts'     => true,
		'edit_others_posts' => true,
	);

	foreach ( array( 'draft', 'pending', 'private', 'future' ) as $index => $status ) {
		$id = 10 + $index;
		upsert_smoke_seed( $id, $stored + array( 'post_status' => $status ) );
		$result = UpsertPostAbility::execute(
			array(
				'post_type' => 'post',
				'post_id'   => $id,
				'title'     => 'Fixed typo',
				'content'   => 'updated',
			)
		);
		$post = get_post( $id );
		$assert( is_array( $result ) && 'updated' === ( $result['action'] ?? '' ), "{$status}: update succeeds" );
		$assert( $status === $post->post_status, "{$status}: status is kept when not supplied" );
		$assert( 'updated' === $post->post_content && 'Fixed typo' === $post->post_title, "{$status}: supplied fields are written" );
		$assert( 'secret' === $post->post_password, "{$status}: password is kept" );
		$assert( 4 === $post->post_author, "{$status}: author is kept" );
		$assert( 9 === $post->post_parent, "{$status}: parent is kept" );
		$assert( 'open' === $post->comment_status && 'open' === $post->ping_status, "{$status}: comment and ping status are kept" );
		$assert( 'Kept excerpt' === $post->post_excerpt && 3 === $post->menu_order, "{$status}: excerpt and menu order are kept" );
		$assert( 'original-slug' === $post->post_name, "{$status}: slug is kept" );
	}

	// Supplied fields still win.
	upsert_smoke_seed( 20, $stored + array( 'post_status' => 'draft' ) );
	UpsertPostAbility::execute(
		array(
			'post_type'    => 'post',
			'post_id'      => 20,
			'title'        => 'Now public',
			'content'      => 'c',
			'post_status'  => 'publish',
			'parent_id'    => 5,
			'post_excerpt' => 'New excerpt',
		)
	);
	$post = get_post( 20 );
	$assert( 'publish' === $post->post_status, 'explicit publish is applied for a principal with publish capability' );
	$assert( 5 === $post->post_parent && 'New excerpt' === $post->post_excerpt, 'explicit parent and excerpt are applied' );
	$assert( 'secret' === $post->post_password && 4 === $post->post_author, 'unsupplied password and author are kept alongside supplied fields' );

	// Without publish capability: drafts stay editable, publishing is refused.
	PermissionHelper::$caps['publish_posts'] = false;
	upsert_smoke_seed( 30, $stored + array( 'post_status' => 'draft' ) );
	$result = UpsertPostAbility::execute(
		array(
			'post_type' => 'post',
			'post_id'   => 30,
			'title'     => 'Draft edit',
			'content'   => 'c',
		)
	);
	$assert( is_array( $result ) && 'draft' === get_post( 30 )->post_status, 'draft update without publish capability keeps the draft' );
	$result = UpsertPostAbility::execute(
		array(
			'post_type'   => 'post',
			'post_id'     => 30,
			'title'       => 'Draft edit',
			'content'     => 'c',
			'post_status' => 'publish',
		)
	);
	$assert( is_wp_error( $result ) && 'draft' === get_post( 30 )->post_status, 'explicit publish without publish capability is refused' );
	$assert( true !== UpsertPostAbility::check_permission( array( 'post_type' => 'post', 'post_id' => 30, 'title' => 't', 'post_status' => 'publish' ) ), 'permission callback refuses explicit publish without capability' );
	$assert( true === UpsertPostAbility::check_permission( array( 'post_type' => 'post', 'post_id' => 30, 'title' => 't' ) ), 'permission callback allows a status-preserving draft update' );

	// Creates still default to publish.
	PermissionHelper::$caps['publish_posts'] = true;
	$result = UpsertPostAbility::execute(
		array(
			'post_type' => 'post',
			'title'     => 'Brand new',
			'content'   => 'c',
		)
	);
	$assert( is_array( $result ) && 'created' === $result['action'] && 'publish' === get_post( (int) $result['post_id'] )->post_status, 'create without status still defaults to publish' );

	if ( $failures ) {
		echo count( $failures ) . " failure(s).\n";
		exit( 1 );
	}

	echo "Upsert post update preservation smoke passed.\n";
}
