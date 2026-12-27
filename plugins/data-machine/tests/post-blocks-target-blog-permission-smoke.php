<?php
/**
 * Smoke test: post-block permissions are evaluated on the target blog.
 *
 * Run with: php tests/post-blocks-target-blog-permission-smoke.php
 *
 * On multisite, a management capability held on the caller's own site must not
 * authorize reading or writing posts on another site addressed via blog_id.
 * PostBlocksPermission enters the target blog before any capability check.
 *
 * @package DataMachine\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Post {
		public $ID;
		public function __construct( int $id ) {
			$this->ID = $id;
		}
	}

	class WP_Error {
		public $code;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code = $code;
		}
	}

	$GLOBALS['ptb_blog']  = 2;
	$GLOBALS['ptb_stack'] = array();
	$GLOBALS['ptb_user']  = 7;
	// Per-blog capabilities: user 7 administers blog 2 only; user 8 edits on blog 1.
	$GLOBALS['ptb_caps']  = array(
		1 => array(
			8 => array( 'read', 'edit_posts', 'edit_post' ),
		),
		2 => array(
			7 => array( 'read', 'manage_options', 'edit_post' ),
		),
	);
	$GLOBALS['ptb_posts'] = array(
		1 => array( 4 ),
		2 => array( 9 ),
	);

	function __( $text ) {
		return $text;
	}
	function absint( $value ) {
		return abs( (int) $value );
	}
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
	function is_multisite(): bool {
		return true;
	}
	function get_current_blog_id(): int {
		return $GLOBALS['ptb_blog'];
	}
	function get_site( $blog_id ) {
		return isset( $GLOBALS['ptb_posts'][ $blog_id ] ) ? (object) array( 'archived' => 0, 'deleted' => 0, 'spam' => 0 ) : null;
	}
	function switch_to_blog( $blog_id ): void {
		$GLOBALS['ptb_stack'][] = $GLOBALS['ptb_blog'];
		$GLOBALS['ptb_blog']    = (int) $blog_id;
	}
	function restore_current_blog(): void {
		$GLOBALS['ptb_blog'] = array_pop( $GLOBALS['ptb_stack'] );
	}
	function get_post( $id ) {
		return in_array( (int) $id, $GLOBALS['ptb_posts'][ $GLOBALS['ptb_blog'] ] ?? array(), true ) ? new WP_Post( (int) $id ) : null;
	}
	function is_user_logged_in(): bool {
		return $GLOBALS['ptb_user'] > 0;
	}
	function get_current_user_id(): int {
		return $GLOBALS['ptb_user'];
	}
	function user_can( $user_id, $cap, ...$args ): bool {
		return in_array( $cap, $GLOBALS['ptb_caps'][ $GLOBALS['ptb_blog'] ][ (int) $user_id ] ?? array(), true );
	}
	function current_user_can( $cap, ...$args ): bool {
		return user_can( $GLOBALS['ptb_user'], $cap, ...$args );
	}
	function map_meta_cap( $cap, $user_id, ...$args ): array {
		return array( 'edit_posts' );
	}
	function doing_action( $hook = null ): bool {
		return false;
	}
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}

	require __DIR__ . '/smoke-bootstrap.php';

	use DataMachine\Abilities\Content\PostBlocksPermission;

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		}
	};

	// Blog 2 administrator.
	$GLOBALS['ptb_user'] = 7;
	$check( PostBlocksPermission::check( array( 'post_id' => 9 ) ), 'site admin can use own-site posts' );
	$check( ! PostBlocksPermission::check( array( 'post_id' => 4, 'blog_id' => 1 ) ), 'site admin cannot address another site post' );
	$check( 2 === get_current_blog_id(), 'blog context restored after check' );
	$check( is_wp_error( PostBlocksPermission::authorize_apply( array( 'post_id' => 4, 'blog_id' => 1 ) ) ), 'deferred apply re-check uses the target blog' );
	$check( true === PostBlocksPermission::authorize_apply( array( 'post_id' => 9 ) ), 'deferred apply on own site allowed' );
	$check( 2 === get_current_blog_id(), 'blog context restored after apply re-check' );

	// Editor on blog 1 calling from blog 2.
	$GLOBALS['ptb_user'] = 8;
	$check( PostBlocksPermission::check( array( 'post_id' => 4, 'blog_id' => 1 ) ), 'target-site editor keeps access' );
	$check( true === PostBlocksPermission::authorize_apply( array( 'post_id' => 4, 'blog_id' => 1 ) ), 'target-site editor apply allowed' );

	$insert_source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Abilities/Content/InsertContentAbility.php' );
	$check( false !== strpos( $insert_source, "PermissionHelper::can_wp_capability( 'edit_post', \$post_id )" ), 'insert-content checks edit_post through the scoped helper' );

	if ( $failures ) {
		exit( 1 );
	}
	echo "Post blocks target blog permission smoke passed.\n";
}
