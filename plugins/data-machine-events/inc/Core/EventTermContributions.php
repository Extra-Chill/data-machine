<?php
/**
 * Event term contributions.
 *
 * Lets a site or another plugin attach event terms that Data Machine Events
 * knows nothing about: terms read out of a venue name, taxonomies whose terms
 * accumulate across imports, and terms a duplicate strategy adds to a matched
 * event. This class is the single accessor and validates every contribution.
 *
 * Filters:
 *
 *  - `data_machine_events_parse_venue_name` ( array $parsed, string $name, array $venue_data )
 *    — clean an incoming venue name and read terms out of it. `$parsed` is
 *    `array{venue: string, terms: array<string, string[]>}`, by default the
 *    unchanged name and no terms.
 *  - `data_machine_events_multi_valued_taxonomies` ( string[] $taxonomies = array() )
 *    — extra taxonomies whose terms accumulate on an event instead of being
 *    replaced, and that upcoming counts accept. Duplicate strategies get the
 *    incoming terms in their context under the taxonomy name, and the upsert
 *    ability accepts an input with that name. The performer taxonomy is
 *    always included and does not need to be listed.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\WordPress\TaxonomyHandler;

defined( 'ABSPATH' ) || exit;

final class EventTermContributions {

	/**
	 * Lengths of the venue names being parsed, outermost first.
	 *
	 * @var int[]
	 */
	private static array $parsing = array();

	/**
	 * Parse an incoming venue name into a clean name and event terms.
	 *
	 * A callback may resolve a venue itself, which parses again. A nested name
	 * is only filtered while it is shorter than the one being parsed, as a
	 * suffix is; any other nested name is returned unchanged. Parsing therefore
	 * always terminates, whatever a callback resolves.
	 *
	 * @param string $name       Incoming venue name.
	 * @param array  $venue_data Venue data (address, city, state, country, …).
	 * @return array{venue: string, terms: array<string, string[]>}
	 */
	public static function parseVenueName( string $name, array $venue_data = array() ): array {
		$unfiltered = array(
			'venue' => $name,
			'terms' => array(),
		);
		$length     = strlen( $name );
		if ( '' === trim( $name ) || ( array() !== self::$parsing && $length >= end( self::$parsing ) ) ) {
			return $unfiltered;
		}

		self::$parsing[] = $length;
		try {
			$parsed = apply_filters( 'data_machine_events_parse_venue_name', $unfiltered, $name, $venue_data );
		} finally {
			array_pop( self::$parsing );
		}

		$venue = is_array( $parsed ) ? ( $parsed['venue'] ?? null ) : null;
		$terms = is_array( $parsed ) ? self::terms( $parsed['terms'] ?? null ) : null;
		if ( ! is_string( $venue ) || '' === trim( $venue ) || null === $terms ) {
			return $unfiltered;
		}

		return array(
			'venue' => $venue,
			'terms' => $terms,
		);
	}

	/**
	 * Taxonomies whose terms accumulate on an event across imports.
	 *
	 * Slugs may be unregistered; callers check that before reading terms.
	 *
	 * @return string[] Taxonomy slugs, the performer taxonomy first.
	 */
	public static function multiValuedTaxonomies(): array {
		$extra = apply_filters( 'data_machine_events_multi_valued_taxonomies', array() );
		$extra = is_array( $extra ) ? $extra : array();
		foreach ( $extra as $taxonomy ) {
			if ( ! is_string( $taxonomy ) || '' === $taxonomy ) {
				$extra = array();
				break;
			}
		}

		return array_values( array_unique( array_filter( array_merge( array( EventPerformers::taxonomy() ), $extra ) ) ) );
	}

	/**
	 * Names of every multi-valued taxonomy but the performer taxonomy.
	 *
	 * Carries the incoming terms to duplicate strategies. Values are passed on
	 * as the import holds them; an empty string means the import names no term.
	 *
	 * @param callable $value `fn( string $parameter ): mixed` reads an event field by parameter name.
	 * @return array<string, mixed> Term name or names by taxonomy slug.
	 */
	public static function incomingTerms( callable $value ): array {
		$terms = array();
		foreach ( self::multiValuedTaxonomies() as $taxonomy ) {
			// Duplicate checks already carry the bill in `performer` and `performers`.
			if ( ! EventPerformers::isTaxonomy( $taxonomy ) ) {
				$terms[ $taxonomy ] = $value( TaxonomyHandler::getParameterName( $taxonomy ) ) ?? '';
			}
		}
		return $terms;
	}

	/**
	 * Registered multi-valued taxonomies other than the performer taxonomy.
	 *
	 * @return string[] Taxonomy slugs.
	 */
	public static function multiValuedTermTaxonomies(): array {
		return array_values(
			array_filter(
				self::multiValuedTaxonomies(),
				static fn( string $taxonomy ): bool => ! EventPerformers::isTaxonomy( $taxonomy ) && taxonomy_exists( $taxonomy )
			)
		);
	}

	/**
	 * Validate a map of taxonomy slug => term names.
	 *
	 * Names are trimmed and de-duplicated; empty names and lists are dropped.
	 *
	 * @param mixed $terms Contributed terms.
	 * @return array<string, string[]>|null Clean map, or null when malformed.
	 */
	public static function terms( $terms ): ?array {
		if ( ! is_array( $terms ) ) {
			return null;
		}

		$clean = array();
		foreach ( $terms as $taxonomy => $names ) {
			if ( ! is_string( $taxonomy ) || '' === $taxonomy || ! is_array( $names ) ) {
				return null;
			}
			foreach ( $names as $name ) {
				if ( ! is_string( $name ) ) {
					return null;
				}
				$name = trim( $name );
				if ( '' !== $name && ! in_array( $name, $clean[ $taxonomy ] ?? array(), true ) ) {
					$clean[ $taxonomy ][] = $name;
				}
			}
		}

		return $clean;
	}
}
