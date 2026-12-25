<?php
/**
 * Process-level, short-TTL cache for site-level WP REST discovery.
 *
 * Venue qualification calls `test-event-scraper` once per candidate URL on
 * the same site. Each call builds a fresh UniversalWebScraper, so per-run
 * memoization alone re-probes `/wp-json/wp/v2/types`, the events CPT
 * collection and the tribe / wp-v2 API discovery endpoints for every
 * candidate (issue #4351).
 *
 * Results are keyed by request URL (which always carries the site base URL)
 * and shared across scraper calls in one PHP process. Negative results
 * (null = failed / not found) are cached too. A short TTL keeps
 * long-running workers from serving stale data; the clock is injectable so
 * tests can expire entries without sleeping.
 *
 * @package DataMachineEvents\Core\Fetch
 */

namespace DataMachineEvents\Core\Fetch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SiteDiscoveryCache {

	/**
	 * Default time-to-live in seconds.
	 */
	public const TTL = 300;

	/**
	 * Maximum number of entries kept; oldest are evicted first.
	 */
	public const MAX_ENTRIES = 64;

	/**
	 * Cached entries keyed by cache key.
	 *
	 * @var array<string, array{expires: float, value: mixed}>
	 */
	private static array $entries = array();

	/**
	 * Optional clock override returning the current unix time.
	 *
	 * @var callable|null
	 */
	private static $clock = null;

	/**
	 * Return the cached value for $key, computing and storing it on a miss.
	 *
	 * @param string   $key     Cache key (e.g. the full REST URL).
	 * @param callable $compute Producer for the value; null results are cached.
	 * @param int      $ttl     Time-to-live in seconds.
	 * @return mixed
	 */
	public static function remember( string $key, callable $compute, int $ttl = self::TTL ) {
		$now = self::now();

		if ( isset( self::$entries[ $key ] ) && self::$entries[ $key ]['expires'] > $now ) {
			return self::$entries[ $key ]['value'];
		}

		$value = $compute();

		unset( self::$entries[ $key ] );
		self::$entries[ $key ] = array(
			'expires' => $now + max( 0, $ttl ),
			'value'   => $value,
		);

		self::prune( $now );

		return $value;
	}

	/**
	 * Drop every cached entry.
	 */
	public static function reset(): void {
		self::$entries = array();
	}

	/**
	 * Override the clock (tests). Pass null to restore microtime().
	 *
	 * @param callable|null $clock Returns the current unix time as float|int.
	 */
	public static function setClock( ?callable $clock ): void {
		self::$clock = $clock;
	}

	/**
	 * Current time according to the active clock.
	 */
	private static function now(): float {
		return null === self::$clock ? microtime( true ) : (float) call_user_func( self::$clock );
	}

	/**
	 * Remove expired entries and enforce MAX_ENTRIES.
	 *
	 * @param float $now Current time.
	 */
	private static function prune( float $now ): void {
		foreach ( self::$entries as $key => $entry ) {
			if ( $entry['expires'] <= $now ) {
				unset( self::$entries[ $key ] );
			}
		}

		$overflow = count( self::$entries ) - self::MAX_ENTRIES;
		if ( $overflow > 0 ) {
			self::$entries = array_slice( self::$entries, $overflow, null, true );
		}
	}
}
