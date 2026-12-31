<?php
/** Request/object-cache transition regression without a WordPress install. */
namespace DataMachineEvents\Blocks\Calendar\Cache {
	class CalendarGenerationFence {
		public static function currentState(): array { return array( 'generation' => $GLOBALS['generation'] ); }
	}
}
namespace DataMachineEvents\Core {
	class Event_Post_Type {
		const POST_TYPE = 'data_machine_events';
	}
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	$GLOBALS['generation'] = 'one';
	$GLOBALS['now'] = '2099-01-01 12:00:00';
	$GLOBALS['site'] = 1;
	$GLOBALS['cache'] = array();
	$GLOBALS['private_reader'] = false;
	function get_post_type_object( $post_type ) { return (object) array( 'cap' => (object) array( 'read_private_posts' => 'read_private_posts' ) ); }
	function current_user_can( $capability ) { return $GLOBALS['private_reader'] && 'read_private_posts' === $capability; }
	function get_current_blog_id() { return $GLOBALS['site']; }
	function wp_timezone() { return new DateTimeZone( 'UTC' ); }
	function current_datetime() { return new DateTimeImmutable( $GLOBALS['now'], wp_timezone() ); }
	function current_time( $format ) { return current_datetime()->format( 'mysql' === $format ? 'Y-m-d H:i:s' : $format ); }
	function wp_cache_get( $key, $group ) { return $GLOBALS['cache'][ "$group:$key" ] ?? false; }
	function wp_cache_set( $key, $value, $group, $ttl ) { $GLOBALS['cache'][ "$group:$key" ] = $value; }
	class TransitionWpdb {
		public string $prefix = 'wp_';
		public string $last_error = '';
		public int $queries = 0;
		public ?string $value = '2099-01-01 12:00:05';
		public function prepare( $sql, ...$args ) { return $sql; }
		public string $last_sql = '';
		public function get_var( $sql ) {
			if ( ! str_contains( $sql, 'MIN(effective_end)' ) || str_contains( $sql, 'UNION' ) ) {
				throw new RuntimeException( 'Transition must be a covering MIN query' );
			}
			$this->last_sql = $sql;
			++$this->queries;
			return $this->value;
		}
	}
	require dirname( __DIR__ ) . '/inc/Core/EventDatesTable.php';
	require dirname( __DIR__ ) . '/inc/Core/EventVisibility.php';
	require dirname( __DIR__ ) . '/inc/Blocks/Calendar/Cache/CalendarCache.php';
	require dirname( __DIR__ ) . '/inc/Blocks/Calendar/Cache/PageExpiry.php';
	use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
	use DataMachineEvents\Blocks\Calendar\Cache\PageExpiry;
	$wpdb = new TransitionWpdb();
	function check_queries( int $expected ): void {
		if ( $GLOBALS['wpdb']->queries !== $expected ) { throw new RuntimeException( 'Unexpected query count' ); }
	}
	CalendarCache::next_upcoming_transition();
	CalendarCache::ttl_for_upcoming_transition( 1800 );
	PageExpiry::max_age();
	check_queries( 1 );
	CalendarCache::reset_transitions();
	CalendarCache::next_upcoming_transition();
	check_queries( 1 );
	$GLOBALS['now'] = '2099-01-01 12:00:05';
	CalendarCache::next_upcoming_transition();
	check_queries( 1 );
	$GLOBALS['now'] = '2099-01-01 12:00:06';
	$wpdb->value = null;
	CalendarCache::next_upcoming_transition();
	check_queries( 2 );
	CalendarCache::next_upcoming_transition();
	check_queries( 2 );
	$GLOBALS['generation'] = 'two';
	CalendarCache::next_upcoming_transition();
	check_queries( 3 );
	$GLOBALS['site'] = 2;
	CalendarCache::next_upcoming_transition();
	check_queries( 4 );
	$GLOBALS['now'] = '2099-01-01 14:00:00';
	CalendarCache::next_upcoming_transition();
	check_queries( 5 );
	if ( ! str_contains( $wpdb->last_sql, "post_status = 'publish'" ) ) { throw new RuntimeException( 'Anonymous transition must read published events only' ); }
	// A private reader gets its own transition entry, built from its readable statuses.
	$GLOBALS['private_reader'] = true;
	CalendarCache::next_upcoming_transition();
	check_queries( 6 );
	if ( ! str_contains( $wpdb->last_sql, "post_status IN ('publish', 'private')" ) ) { throw new RuntimeException( 'Private reader transition must include private events' ); }
	$GLOBALS['private_reader'] = false;
	CalendarCache::next_upcoming_transition();
	check_queries( 6 );
	echo "PASS: transition memoization, object cache, inclusive boundary, expiry, empty results, generation, site and visibility isolation.\n";
}
