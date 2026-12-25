<?php
/**
 * Calendar Cache Manager
 *
 * Centralizes all caching for calendar queries.
 * Handles cache key generation, TTLs, and get/set operations.
 *
 * Two cache layers:
 * 1. Bucket caches (dates, counts) — keyed by every boundary constraint.
 *    Stored as transients (which Redis object cache backs anyway on
 *    persistent-cache hosts).
 * 2. Full-response cache (this is the calendar REST envelope itself,
 *    pre-rendered HTML included). Keyed on the COMPLETE CalendarRequest
 *    envelope INCLUDING geo params. Stored in wp_cache (dedicated group
 *    `data-machine-calendar`) with transient fallback for non-persistent
 *    cache environments.
 *
 * The full-response cache is the DOS mitigation: bot crawlers hammering
 * `?past=1&lat=...&lng=...&archive_taxonomy=venue&archive_term_id=...`
 * variants now hit one expensive query per cache window instead of one
 * per request. See Extra-Chill/data-machine-events#246.
 *
 * Every stored entry is partitioned by EventVisibility::cache_scope(). A
 * viewer who can read private events gets a separate partition, so an
 * owner's render can never be served to an anonymous visitor. Publish-only
 * viewers get an empty scope, so public keys are unchanged.
 *
 * @package DataMachineEvents\Blocks\Calendar\Cache
 * @since   0.14.0
 */

namespace DataMachineEvents\Blocks\Calendar\Cache;

use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventVisibility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalendarCache {

	const PREFIX                 = 'data-machine_cal_';
	const PAST_PREFIX            = 'data-machine_cal_past_';
	const PAST_GENERATION_OPTION = 'data_machine_events_calendar_past_generation';
	const FULL_PREFIX            = 'data-machine_cal_full_';
	const GROUP                  = 'data-machine-calendar';
	const GENERATION_OPTION      = 'data_machine_events_calendar_cache_generation';
	const TTL_DATES              = 30 * MINUTE_IN_SECONDS;
	const TTL_COUNTS             = 30 * MINUTE_IN_SECONDS;
	const TTL_FULL_UPCOMING      = HOUR_IN_SECONDS;
	const TTL_FULL_PAST          = 24 * HOUR_IN_SECONDS;

	private const DATE_BUCKET_VERSION = 2; // Date-only rows no longer use the late-night cutoff.

	/** Request-local, site/generation-scoped transition entries. */
	private static array $transitions = array();

	/** Forget request-local state (also useful to long-running workers). */
	public static function reset_transitions(): void {
		self::$transitions = array();
	}

	/**
	 * Get a cached value (transient-backed bucket cache).
	 *
	 * @param string      $key        Full cache key.
	 * @param string|null $generation Optional pinned generation.
	 * @return mixed Cached value or false if not found.
	 */
	public static function get( string $key, ?string $generation = null ) {
		return get_transient( self::storage_key( $key, $generation ) );
	}

	/**
	 * Set a cached value (transient-backed bucket cache).
	 *
	 * @param string      $key        Full cache key.
	 * @param mixed       $value      Value to cache.
	 * @param int         $ttl        Time-to-live in seconds.
	 * @param string|null $generation Optional pinned generation.
	 * @return bool True on success.
	 */
	public static function set( string $key, $value, int $ttl, ?string $generation = null ): bool {
		return set_transient( self::storage_key( $key, $generation ), $value, $ttl );
	}

	/**
	 * Generate a cache key from query parameters (bucket caches).
	 *
	 * Includes every constraint that can alter the date/count slice.
	 *
	 * @param array  $params Query parameters.
	 * @param string $prefix Key prefix (e.g. 'dates', 'counts').
	 * @return string Full cache key.
	 */
	public static function generate_key( array $params, string $prefix ): string {
		$live_upcoming = empty( $params['show_past'] )
			&& empty( $params['user_date_range'] )
			&& empty( $params['date_start'] )
			&& empty( $params['date_end'] );
		$key_data      = array(
			'show_past'       => $params['show_past'] ?? false,
			'search_query'    => $params['search_query'] ?? '',
			'date_start'      => $params['date_start'] ?? '',
			'date_end'        => $params['date_end'] ?? '',
			'time_start'      => $params['time_start'] ?? '',
			'time_end'        => $params['time_end'] ?? '',
			'tax_filters'     => $params['tax_filters'] ?? array(),
			'archive_tax'     => $params['archive_taxonomy'] ?? '',
			'archive_term'    => $params['archive_term_id'] ?? 0,
			'geo_lat'         => $params['geo_lat'] ?? '',
			'geo_lng'         => $params['geo_lng'] ?? '',
			'geo_radius'      => $params['geo_radius'] ?? 25,
			'geo_radius_unit' => $params['geo_radius_unit'] ?? 'mi',
			'scope_identity'  => ! empty( $params['scope_token'] )
				? hash( 'sha256', (string) $params['scope_token'] )
				: '',
			// Bucketing depends on the cutoff hour; fold it into the key so
			// switching the filter at runtime invalidates stale buckets. The
			// same-night classification cutoff (#833) also shapes rendered
			// output, so it rides along too.
			'bucket_version'  => self::DATE_BUCKET_VERSION,
			'cutoff_hour'     => \DataMachineEvents\Blocks\Calendar\Grouping\LateNightCutoff::cutoff_hour(),
			'next_day_cutoff' => \DataMachineEvents\Admin\Settings_Page::get_next_day_cutoff(),
			'next_transition' => $live_upcoming ? self::next_upcoming_transition() : '',
		);

		// Zero-result search fallback slices match terms, not the search text.
		if ( ! empty( $params['search_term_taxonomy_ids'] ) ) {
			$key_data['search_term_taxonomy_ids'] = array_values( array_map( 'intval', (array) $params['search_term_taxonomy_ids'] ) );
		}

		if ( ! empty( $params['exact_search_term_taxonomy_ids'] ) ) {
			$key_data['exact_search_term_taxonomy_ids'] = $params['exact_search_term_taxonomy_ids'];
		}

		$cache_prefix = ! empty( $params['show_past'] ) ? self::PAST_PREFIX : self::PREFIX;
		if ( self::PAST_PREFIX === $cache_prefix ) {
			$key_data['past_bucket'] = self::past_time_bucket();
		}

		return $cache_prefix . $prefix . '_' . md5( (string) wp_json_encode( $key_data ) );
	}

	/**
	 * Generate a cache key for the full calendar REST response.
	 *
	 * Includes the COMPLETE CalendarRequest envelope so distinct geo
	 * searches, scopes, paged windows, and archive contexts all get
	 * isolated cache buckets. This is the key surface that issue #246
	 * was missing — bot variants over `lat`/`lng`/`radius`/`archive_term_id`
	 * collapsed onto one bucket and re-ran the query every time.
	 *
	 * @param array $envelope CalendarRequest::toAbilitiesArgs() output.
	 * @return string Full cache key.
	 */
	public static function generate_full_response_key( array $envelope ): string {
		$fixed_window  = ! empty( $envelope['date_start'] )
			|| ! empty( $envelope['date_end'] )
			|| ! empty( $envelope['month'] )
			|| ! empty( $envelope['scope'] );
		$live_upcoming = empty( $envelope['past'] ) && ! $fixed_window;
		$key_data      = array(
			'paged'             => (int) ( $envelope['paged'] ?? 1 ),
			'past'              => (bool) ( $envelope['past'] ?? false ),
			'event_search'      => (string) ( $envelope['event_search'] ?? '' ),
			'rank_exact_search' => (bool) ( $envelope['rank_exact_search'] ?? true ),
			'date_start'        => (string) ( $envelope['date_start'] ?? '' ),
			'date_end'          => (string) ( $envelope['date_end'] ?? '' ),
			'scope'             => (string) ( $envelope['scope'] ?? '' ),
			'tax_filter'        => $envelope['tax_filter'] ?? array(),
			'archive_taxonomy'  => (string) ( $envelope['archive_taxonomy'] ?? '' ),
			'archive_term_id'   => (int) ( $envelope['archive_term_id'] ?? 0 ),
			'geo_lat'           => (string) ( $envelope['geo_lat'] ?? '' ),
			'geo_lng'           => (string) ( $envelope['geo_lng'] ?? '' ),
			'geo_radius'        => (int) ( $envelope['geo_radius'] ?? 0 ),
			'geo_radius_unit'   => (string) ( $envelope['geo_radius_unit'] ?? '' ),
			'bucket_version'    => self::DATE_BUCKET_VERSION,
			'cutoff_hour'       => \DataMachineEvents\Blocks\Calendar\Grouping\LateNightCutoff::cutoff_hour(),
			// Same-night classification cutoff (#833) shapes rendered output.
			'next_day_cutoff'   => \DataMachineEvents\Admin\Settings_Page::get_next_day_cutoff(),
			// Isolate full responses across schema changes.
			'data_schema'       => (int) ( $envelope['data_schema_version'] ?? 0 ),
			// #318: month-grid mode scopes events to a specific YYYY-MM
			// window (regardless of past/upcoming). Fold the month into
			// the key so grid and list responses for the same archive
			// never share a cache bucket, and so distinct grid months
			// each get their own bucket.
			'month'             => (string) ( $envelope['month'] ?? '' ),
			// #160: an opaque consumer-minted scope token narrows the
			// result set server-side (e.g. owner scoping via the
			// query-args filter). Fold it into the key so a scoped
			// response can NEVER be served to a different viewer (or to
			// the public, unscoped, calendar) and vice-versa. Distinct
			// tokens each get their own bucket; the empty-token (public)
			// bucket stays isolated from every scoped bucket.
			'scope_token'       => (string) ( $envelope['scope_token'] ?? '' ),
			'next_transition'   => $live_upcoming ? self::next_upcoming_transition() : '',
		);

		$cache_prefix = ! empty( $envelope['past'] ) ? self::PAST_PREFIX . 'full_' : self::FULL_PREFIX;
		if ( str_starts_with( $cache_prefix, self::PAST_PREFIX ) ) {
			$key_data['past_bucket'] = self::past_time_bucket();
		}

		return $cache_prefix . md5( (string) wp_json_encode( $key_data ) );
	}

	/**
	 * Get a cached full calendar REST response.
	 *
	 * Tries the object cache first (Redis/Memcached on persistent-cache
	 * hosts), falls back to a transient. Returns false on miss so callers
	 * can use the standard `false === $cached` check.
	 *
	 * @param string $key Full cache key from generate_full_response_key().
	 * @return mixed Cached envelope array or false on miss.
	 */
	public static function get_full_response( string $key ) {
		$key    = self::storage_key( $key );
		$found  = false;
		$cached = wp_cache_get( $key, self::GROUP, false, $found );
		if ( $found && false !== $cached ) {
			return $cached;
		}

		// Transient fallback for non-persistent cache environments. On
		// Redis-backed hosts get_transient also routes through the object
		// cache, so this is functionally a no-op there but harmless.
		$transient = get_transient( $key );
		if ( false !== $transient ) {
			// Promote into the object cache so subsequent hits in this
			// process / cache window skip the transient SQL lookup.
			wp_cache_set( $key, $transient, self::GROUP, self::ttl_for_envelope_default() );
			return $transient;
		}

		return false;
	}

	/**
	 * Set a cached full calendar REST response.
	 *
	 * Writes to BOTH the object cache and the transient store. The
	 * transient store survives a `wp_cache_flush()` and acts as the
	 * source of truth for non-persistent cache hosts; the object cache
	 * is the fast path for persistent-cache hosts.
	 *
	 * @param string $key   Full cache key from generate_full_response_key().
	 * @param mixed  $value Response envelope to cache.
	 * @param int    $ttl   Time-to-live in seconds.
	 * @return bool True on success.
	 */
	public static function set_full_response( string $key, $value, int $ttl ): bool {
		$key = self::storage_key( $key );
		wp_cache_set( $key, $value, self::GROUP, $ttl );
		return set_transient( $key, $value, $ttl );
	}

	/**
	 * Rotate the upcoming generation and, by default, the past generation.
	 *
	 * @param bool $include_past Whether this mutation can affect past results.
	 */
	public static function invalidate( bool $include_past = true ): void {
		self::reset_transitions();
		if ( $include_past ) {
			self::invalidate_past();
		}
		$generation = wp_generate_uuid4();
		if ( false !== CalendarGenerationFence::invalidate( $generation ) ) {
			return;
		}

		if ( ! CalendarGenerationFence::isSupported() ) {
			// Unsupported databases never defer, so the legacy option remains canonical.
			update_option( self::GENERATION_OPTION, $generation, false );
			return;
		}

		do_action(
			'datamachine_log',
			'error',
			'Calendar generation fence could not complete immediate invalidation',
			array( 'site_id' => get_current_blog_id() )
		);
	}

	/** Hourly site-time bucket bounds newly-ended event staleness to one hour. */
	public static function past_time_bucket(): string {
		return (string) current_time( 'Y-m-d H' );
	}

	/** Rotate only the past-scope generation. */
	public static function invalidate_past(): void {
		update_option( self::PAST_GENERATION_OPTION, wp_generate_uuid4(), false );
	}

	/** Resolve the independent past-scope generation. */
	public static function get_past_generation(): string {
		$generation = get_option( self::PAST_GENERATION_OPTION );
		if ( false === $generation ) {
			add_option( self::PAST_GENERATION_OPTION, wp_generate_uuid4(), '', false );
			$generation = get_option( self::PAST_GENERATION_OPTION );
		}
		return (string) $generation;
	}

	/** Reserve one owner-scoped publication revision. */
	public static function reserve_revision( ?callable $query = null ): int|false {
		return CalendarGenerationFence::reserveRevision( $query );
	}

	/**
	 * Get the current owner-scoped cache generation.
	 */
	public static function get_generation(): string {
		$state = CalendarGenerationFence::currentState();
		if ( is_array( $state ) ) {
			return (string) $state['generation'];
		}

		$generation = get_option( self::GENERATION_OPTION );
		if ( false === $generation ) {
			$generation = wp_generate_uuid4();
			if ( ! add_option( self::GENERATION_OPTION, $generation, '', false ) ) {
				$generation = get_option( self::GENERATION_OPTION );
			}
		}

		return (string) $generation;
	}

	/**
	 * Resolve a logical calendar key to its current generation.
	 */
	private static function storage_key( string $key, ?string $generation = null ): string {
		$storage_key = $key . '_' . ( $generation ?? ( str_starts_with( $key, self::PAST_PREFIX ) ? self::get_past_generation() : self::get_generation() ) );
		$scope       = EventVisibility::cache_scope();

		return '' === $scope ? $storage_key : $storage_key . '_' . $scope;
	}

	/**
	 * Resolve the appropriate full-response TTL for a request envelope.
	 *
	 * Past entries can be retained for 24h, but hourly keys bound visibility
	 * of newly-ended events to about one hour. Upcoming events change as new ones
	 * are published, but `CacheInvalidator` busts the entire group on
	 * any event save / taxonomy edit, so a 1h ceiling is just a safety
	 * net for missed invalidation paths.
	 *
	 * @param array $envelope CalendarRequest::toAbilitiesArgs() output.
	 * @return int TTL seconds.
	 */
	public static function ttl_for_envelope( array $envelope ): int {
		if ( ! empty( $envelope['past'] ) ) {
			return self::TTL_FULL_PAST;
		}

		$fixed_window = ! empty( $envelope['date_start'] )
			|| ! empty( $envelope['date_end'] )
			|| ! empty( $envelope['month'] )
			|| ! empty( $envelope['scope'] );

		return $fixed_window
			? self::TTL_FULL_UPCOMING
			: self::ttl_for_upcoming_transition( self::TTL_FULL_UPCOMING );
	}

	/**
	 * Bound a live upcoming cache to the next event eligibility transition.
	 *
	 * Events with an end datetime remain upcoming through that value. Events
	 * without one remain upcoming through their start datetime. Expiring every
	 * upcoming cache at the earliest such transition keeps independently keyed
	 * filtered and unfiltered responses on the same canonical time predicate.
	 *
	 * @param int $ceiling Maximum cache lifetime in seconds.
	 * @return int Cache lifetime in seconds.
	 */
	public static function ttl_for_upcoming_transition( int $ceiling ): int {
		$ceiling    = max( 1, $ceiling );
		$transition = self::next_upcoming_transition();
		if ( '' === $transition ) {
			return $ceiling;
		}

		$transition_time = new \DateTimeImmutable( $transition, wp_timezone() );
		$seconds         = $transition_time->getTimestamp() - current_datetime()->getTimestamp();

		return min( $ceiling, max( 1, $seconds + 1 ) );
	}

	/**
	 * Return the next datetime at which any readable event leaves upcoming.
	 *
	 * @return string MySQL datetime, or an empty string when no transition exists.
	 */
	public static function next_upcoming_transition(): string {
		global $wpdb;

		$now   = current_time( 'mysql' );
		$scope = EventVisibility::cache_scope();
		$key   = 'transition_' . get_current_blog_id() . '_' . self::get_generation() . ( '' === $scope ? '' : '_' . $scope );
		$entry = self::$transitions[ $key ] ?? wp_cache_get( $key, self::GROUP );
		// Inclusive eligibility: a transition is still valid at its exact second.
		if ( is_array( $entry ) && ( '' === $entry['value'] ? $entry['expires'] >= $now : $entry['value'] >= $now ) ) {
			self::$transitions[ $key ] = $entry;
			return $entry['value'];
		}

		$status_sql = EventVisibility::readable_status_sql( 'post_status' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted status predicate; values use placeholders.
		$sql = $wpdb->prepare(
			"SELECT MIN(effective_end) FROM %i
			WHERE {$status_sql} AND effective_end >= %s",
			EventDatesTable::table_name(),
			$now
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Covered by (post_status, effective_end, post_id): no table-row reads.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$transition = $wpdb->get_var( $sql );
		$transition = is_string( $transition ) ? $transition : '';
		if ( '' !== $wpdb->last_error ) {
			return $transition;
		}

		$ttl = self::TTL_FULL_UPCOMING;
		if ( '' !== $transition ) {
			$boundary = new \DateTimeImmutable( $transition, wp_timezone() );
			$ttl      = max( 1, $boundary->getTimestamp() - current_datetime()->getTimestamp() + 1 );
		}
		$entry                     = array(
			'value'   => $transition,
			'expires' => current_datetime()->modify( '+' . $ttl . ' seconds' )->format( 'Y-m-d H:i:s' ),
		);
		self::$transitions[ $key ] = $entry;
		wp_cache_set( $key, $entry, self::GROUP, $ttl );
		return $transition;
	}

	/**
	 * Default TTL used when promoting a transient hit back into the
	 * object cache. We don't know if the entry was past or upcoming at
	 * promotion time, so we use the shorter (upcoming) TTL — better to
	 * recompute one extra time than to extend an already-stale window.
	 *
	 * @return int TTL seconds.
	 */
	private static function ttl_for_envelope_default(): int {
		return self::TTL_FULL_UPCOMING;
	}
}
