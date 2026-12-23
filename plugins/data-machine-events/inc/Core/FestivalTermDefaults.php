<?php
/**
 * Default festival callbacks.
 *
 * Everything the plugin contributes about festivals to its own
 * EventTermContributions and EventTermChecks filters. Each callback can be removed with
 * `remove_filter()`, and the class can be deleted once another plugin
 * provides them.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

defined( 'ABSPATH' ) || exit;

final class FestivalTermDefaults {

	/**
	 * Register the default callbacks.
	 */
	public static function register(): void {
		add_filter( 'data_machine_events_parse_venue_name', array( self::class, 'parseVenueName' ), 10, 3 );
		add_filter( 'data_machine_events_multi_valued_taxonomies', array( self::class, 'multiValuedTaxonomies' ) );
		add_filter( 'data_machine_events_term_checks', array( self::class, 'termChecks' ) );
	}

	/**
	 * Read "Festival @ Venue" as a venue plus a festival term.
	 *
	 * @param mixed  $parsed     Parsed venue name.
	 * @param string $name       Original venue name.
	 * @param array  $venue_data Venue data.
	 * @return mixed Parsed venue name; a malformed value is passed through.
	 */
	public static function parseVenueName( $parsed, string $name, array $venue_data ) {
		if ( ! is_array( $parsed ) || ! is_string( $parsed['venue'] ?? null ) || ! is_array( $parsed['terms'] ?? null ) ) {
			return $parsed;
		}

		$festival = Venue_Taxonomy::parse_festival_venue( $parsed['venue'], $venue_data );
		if ( '' !== $festival['festival'] ) {
			$parsed['venue']             = $festival['venue'];
			$parsed['terms']['festival'] = array_merge( (array) ( $parsed['terms']['festival'] ?? array() ), array( $festival['festival'] ) );
		}

		return $parsed;
	}

	/**
	 * Festivals accumulate across imports.
	 *
	 * @param mixed $taxonomies Extra multi-valued taxonomies.
	 * @return mixed Taxonomies; a malformed value is passed through.
	 */
	public static function multiValuedTaxonomies( $taxonomies ) {
		if ( is_array( $taxonomies ) ) {
			$taxonomies[] = 'festival';
		}

		return $taxonomies;
	}

	/**
	 * Check festival terms in the daily lineup check and the lineup repair.
	 *
	 * @param mixed $checks Registered term checks.
	 * @return mixed Checks; a malformed value is passed through.
	 */
	public static function termChecks( $checks ) {
		if ( is_array( $checks ) ) {
			$checks[] = new FestivalTermCheck();
		}

		return $checks;
	}
}
