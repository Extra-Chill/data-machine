<?php
/**
 * Smoke test: local-search scopes post types and results to what the caller may read.
 *
 * Run with: php tests/local-search-visibility-smoke.php
 *
 * Non-operators may only search publicly viewable, searchable post types, and
 * every returned post passes PermissionHelper::can_read_post(). Operators keep
 * access to any registered post type.
 *
 * @package DataMachine\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Post {
		public $ID;
		public $post_type;
		public $post_status   = 'publish';
		public $post_password = '';
		public $post_author   = 0;
		public $post_title    = '';
		public $post_date     = '2026-01-01 00:00:00';

		public function __construct( array $data ) {
			foreach ( $data as $key => $value ) {
				$this->$key = $value;
			}
		}
	}

	class WP_Query {
		public static array $last_args = array();
		private array $posts;
		private int $index = -1;

		public function __construct( array $args ) {
			self::$last_args = $args;
			$types           = (array) $args['post_type'];
			$this->posts     = array_values( array_filter( $GLOBALS['lsv_posts'], static fn( $p ) => in_array( $p->post_type, $types, true ) ) );
		}

		public function have_posts(): bool {
			return $this->index + 1 < count( $this->posts );
		}

		public function the_post(): void {
			++$this->index;
			$GLOBALS['lsv_current'] = $this->posts[ $this->index ];
		}
	}

	$GLOBALS['lsv_user']  = 0;
	$GLOBALS['lsv_caps']  = array(
		1 => array( 'read', 'manage_options' ),
		2 => array( 'read' ),
	);
	$GLOBALS['lsv_types'] = array(
		'post'      => (object) array( 'name' => 'post', 'public' => true, 'exclude_from_search' => false ),
		'page'      => (object) array( 'name' => 'page', 'public' => true, 'exclude_from_search' => false ),
		'internal'  => (object) array( 'name' => 'internal', 'public' => false, 'exclude_from_search' => true ),
		'hidden'    => (object) array( 'name' => 'hidden', 'public' => true, 'exclude_from_search' => true ),
	);
	$GLOBALS['lsv_posts'] = array(
		new WP_Post( array( 'ID' => 11, 'post_type' => 'post', 'post_title' => 'Public' ) ),
		new WP_Post( array( 'ID' => 12, 'post_type' => 'post', 'post_title' => 'Locked', 'post_password' => 'pw' ) ),
		new WP_Post( array( 'ID' => 13, 'post_type' => 'internal', 'post_title' => 'Internal' ) ),
	);

	function __( $text ) {
		return $text;
	}
	function sanitize_text_field( $value ) {
		return trim( (string) $value );
	}
	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
	}
	function is_user_logged_in(): bool {
		return $GLOBALS['lsv_user'] > 0;
	}
	function get_current_user_id(): int {
		return $GLOBALS['lsv_user'];
	}
	function user_can( $user_id, $cap, ...$args ): bool {
		return in_array( $cap, $GLOBALS['lsv_caps'][ (int) $user_id ] ?? array(), true );
	}
	function current_user_can( $cap, ...$args ): bool {
		return user_can( $GLOBALS['lsv_user'], $cap, ...$args );
	}
	function map_meta_cap( $cap, $user_id, ...$args ): array {
		return array( 'edit_others_posts' );
	}
	function doing_action( $hook = null ): bool {
		return false;
	}
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
	function get_post_type_object( $name ) {
		return $GLOBALS['lsv_types'][ $name ] ?? null;
	}
	function is_post_type_viewable( $type ): bool {
		return ! empty( $type->public );
	}
	function is_post_publicly_viewable( $post ): bool {
		return 'publish' === $post->post_status && is_post_type_viewable( get_post_type_object( $post->post_type ) );
	}
	function is_wp_error( $value ): bool {
		return false;
	}
	function get_post() {
		return $GLOBALS['lsv_current'];
	}
	function get_the_excerpt( $id ) {
		return 'Excerpt ' . $id;
	}
	function get_the_title( $id = 0 ) {
		foreach ( $GLOBALS['lsv_posts'] as $post ) {
			if ( $post->ID === $id ) {
				return $post->post_title;
			}
		}
		return '';
	}
	function get_permalink( $id = 0 ) {
		return 'https://example.com/?p=' . $id;
	}
	function get_the_date( $format = '', $id = 0 ) {
		return '2026-01-01';
	}
	function get_post_type( $id = 0 ) {
		foreach ( $GLOBALS['lsv_posts'] as $post ) {
			if ( $post->ID === $id ) {
				return $post->post_type;
			}
		}
		return false;
	}
	function get_the_author_meta( $field = '', $user_id = 0 ) {
		return 'Author';
	}
	function wp_reset_postdata(): void {
	}

	require __DIR__ . '/smoke-bootstrap.php';

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		}
	};

	$search = ( new \ReflectionClass( \DataMachine\Abilities\LocalSearchAbilities::class ) )->newInstanceWithoutConstructor();
	$ids    = static fn( array $result ): array => array_map( static fn( $r ) => (int) $r['post_id'], $result['results'] ?? array() );

	$GLOBALS['lsv_user'] = 2; // Reader.
	$result = $search->executeLocalSearch( array( 'query' => 'x', 'post_types' => array( 'post', 'internal', 'hidden', 'missing' ) ) );
	$check( array( 'post' ) === array_values( (array) \WP_Query::$last_args['post_type'] ), 'reader query limited to viewable searchable types' );
	$check( array( 11 ) === $ids( $result ), 'reader sees only readable posts' );

	$result = $search->executeLocalSearch( array( 'query' => 'x', 'post_types' => array( 'internal' ) ) );
	$check( array() === $ids( $result ), 'reader requesting only non-public types gets no results' );

	$GLOBALS['lsv_user'] = 1; // Administrator.
	$result = $search->executeLocalSearch( array( 'query' => 'x', 'post_types' => array( 'post', 'internal' ) ) );
	$check( array( 11, 12, 13 ) === $ids( $result ), 'operator keeps access to registered types' );

	if ( $failures ) {
		exit( 1 );
	}
	echo "Local search visibility smoke passed.\n";
}
