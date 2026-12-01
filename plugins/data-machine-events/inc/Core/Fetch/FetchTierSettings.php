<?php
/**
 * Settings for the tiered fetcher.
 *
 * All operator-tunable values — including proxy endpoints and credentials —
 * live in the `data_machine_events_fetch_tiers` option (and can be adjusted
 * with the `data_machine_events_fetch_tier_settings` filter). Nothing
 * environment-specific is hard-coded.
 *
 * Example (WP-CLI):
 *   wp option update data_machine_events_fetch_tiers \
 *     '{"headless_enabled":true,"proxy_url":"http://user:pass@proxy.example:8000"}' --format=json
 *
 * @package DataMachineEvents\Core\Fetch
 */

namespace DataMachineEvents\Core\Fetch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FetchTierSettings {

	public const OPTION = 'data_machine_events_fetch_tiers';

	/**
	 * Default settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			// Headless render tier is opt-in per install.
			'headless_enabled'      => false,
			// Explicit Chromium binary path; empty = auto-detect Playwright cache / PATH.
			'chromium_path'         => '',
			// Directory for persistent per-host browser profiles (challenge cookies).
			// Empty = WordPress temp dir. Must not be web-accessible.
			'profile_dir'           => '',
			// Wall-clock limit for one headless render, seconds.
			'render_timeout'        => 60,
			// Virtual time budget Chromium gives page JS (challenge scripts), ms.
			'render_budget_ms'      => 15000,
			// Optional proxy URL (http/https/socks5). Empty = direct.
			'proxy_url'             => '',
			// Minimum seconds between requests to the same host.
			'host_min_interval'     => 1,
			// Consecutive fully-failed fetches before a host enters backoff.
			'backoff_threshold'     => 3,
			// First backoff window in seconds; doubles per further failure.
			'backoff_base'          => 900,
			// Upper bound for the backoff window in seconds.
			'backoff_max'           => DAY_IN_SECONDS,
			// How long to remember the tier that last worked for a host, seconds.
			'tier_memory_ttl'       => 7 * DAY_IN_SECONDS,
		);
	}

	/**
	 * Resolved settings (defaults ← option ← filter).
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored   = get_option( self::OPTION, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$settings = array_merge( self::defaults(), array_intersect_key( $stored, self::defaults() ) );

		/**
		 * Filter the tiered fetcher settings.
		 *
		 * @param array<string, mixed> $settings Resolved settings.
		 */
		$settings = apply_filters( 'data_machine_events_fetch_tier_settings', $settings );

		return array_merge( self::defaults(), is_array( $settings ) ? $settings : array() );
	}
}
