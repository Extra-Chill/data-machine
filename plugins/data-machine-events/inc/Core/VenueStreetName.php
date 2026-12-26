<?php
/**
 * Venue names that are really a street address.
 *
 * An iCal LOCATION of "Lepeniotou 20, Athina 105 54, Greece" names no venue:
 * importers read "Lepeniotou 20" as the venue name and the rest as its
 * address. Venue_Taxonomy's street matching expects a leading house number and
 * an English street type, so it sees no street in either part. This class
 * recognizes the "street name + house number" form used outside the US and
 * compares it with the street in a venue's stored address.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

defined( 'ABSPATH' ) || exit;

class VenueStreetName {

	/**
	 * Local city names that differ from the English name, by country.
	 *
	 * Feeds send the local name while venues are stored under the English one.
	 */
	private const LOCAL_CITY_NAMES = array(
		'be' => array(
			'bruxelles' => 'brussels',
			'brussel'   => 'brussels',
		),
		'cz' => array( 'praha' => 'prague' ),
		'de' => array(
			'munchen' => 'munich',
			'koln'    => 'cologne',
		),
		'dk' => array( 'kobenhavn' => 'copenhagen' ),
		'gr' => array(
			'athina'  => 'athens',
			'athinai' => 'athens',
		),
		'it' => array(
			'roma'   => 'rome',
			'milano' => 'milan',
		),
		'pt' => array( 'lisboa' => 'lisbon' ),
	);

	/**
	 * Comparable key of a street with a house number.
	 *
	 * Reads "Lepeniotou 20" as well as the "12 Baker Street" form
	 * Venue_Taxonomy already recognizes. Idempotent, so a key can be stored in
	 * an alias and normalized again.
	 *
	 * @param string $text Possible street, without city.
	 * @return string "lepeniotou 20", or '' when the text is not a street.
	 */
	private static function key( string $text ): string {
		if ( Venue_Taxonomy::address_has_street_component( $text ) ) {
			return Venue_Taxonomy::normalize_address_for_matching( $text );
		}

		$text = strtolower( remove_accents( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		$text = (string) preg_replace( "/[.']/", '', $text );
		$text = (string) preg_replace( '/stras+e\b/', 'str', $text );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );

		return 1 === preg_match( '/^(?=.*[a-z]{3})[a-z0-9][a-z0-9 -]* \d{1,4}[a-z]?(?:-\d{1,4}[a-z]?)?$/', $text ) ? $text : '';
	}

	/**
	 * Fingerprint body for a source whose venue name is a non-US street.
	 *
	 * The address must name a city and a recognized non-US country, so a bare
	 * name, a city alone, or a US "city, state" never yields a fingerprint.
	 *
	 * @param string $venue_name Source venue name.
	 * @param string $address    Source address (the city part of the location).
	 * @return string "<street>|<place>", or ''.
	 */
	public static function fingerprint( string $venue_name, string $address ): string {
		$street = self::key( $venue_name );
		if ( '' === $street ) {
			return '';
		}

		$place = self::locality( array( 'address' => $address ), $street );
		if ( '' === $place['city'] || in_array( $place['country'], array( '', 'us' ), true ) ) {
			return '';
		}

		return $street . '|' . Venue_Taxonomy::normalize_geographic_value( $address, '' );
	}

	/**
	 * Whether a source venue name is the street address of a known venue.
	 *
	 * For a venue the operator already chose, so missing geography is not a
	 * problem, but a different city, state or country is.
	 *
	 * @param string $venue_name Source venue name.
	 * @param array  $incoming   Source address, city, state, country.
	 * @param array  $venue      Known venue's address, city, state, country.
	 * @return bool
	 */
	public static function is_address_of( string $venue_name, array $incoming, array $venue ): bool {
		$street = self::key( $venue_name );
		if ( ! self::address_has_street( (string) ( $venue['address'] ?? '' ), $street ) ) {
			return false;
		}

		$source = self::locality( $incoming, $street );
		$stored = self::locality( $venue, $street, false );

		return ! self::differ( $source['country'], $stored['country'] )
			&& ! self::differ( $source['city'], $stored['city'] )
			&& ! Venue_Taxonomy::states_conflict( $source['state'], $stored['state'], $source['country'], $stored['country'] );
	}

	/**
	 * Find the one venue at a non-US street sent as the venue name.
	 *
	 * Requires the same street and house number, plus the same city and a known
	 * non-US country on at least one side. A venue stored without a city needs
	 * the same country instead. Several venues at the address are ambiguous
	 * and match nothing.
	 *
	 * @param string $venue_name Incoming venue name.
	 * @param array  $venue_data Incoming venue data.
	 * @return \WP_Term|null
	 */
	public static function find_venue( string $venue_name, array $venue_data ): ?\WP_Term {
		$street = self::key( $venue_name );
		if ( '' === $street ) {
			return null;
		}

		// A value the AI step guessed is not evidence of a location.
		foreach ( (array) ( $venue_data[ Venue_Taxonomy::UNVERIFIED_FIELDS_KEY ] ?? array() ) as $field ) {
			$venue_data[ $field ] = '';
		}

		$source = self::locality( $venue_data, $street );
		if ( '' === $source['city'] || 'us' === $source['country'] ) {
			return null;
		}

		// Narrow by house number only: the stored street may be spelled with
		// accents or punctuation that the key drops.
		$venues = get_terms(
			array(
				'taxonomy'   => 'venue',
				'hide_empty' => false,
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only runs for street-shaped names.
					array(
						'key'     => Venue_Taxonomy::$meta_fields['address'],
						'value'   => self::house_number( $street ),
						'compare' => 'LIKE',
					),
				),
			)
		);
		if ( ! is_array( $venues ) ) {
			return null;
		}

		$matches = array();
		foreach ( $venues as $venue ) {
			$stored = array();
			foreach ( array( 'address', 'city', 'state', 'country' ) as $field ) {
				$stored[ $field ] = (string) get_term_meta( $venue->term_id, Venue_Taxonomy::$meta_fields[ $field ], true );
			}
			if ( ! self::address_has_street( $stored['address'], $street ) ) {
				continue;
			}

			$place = self::locality( $stored, $street, false );
			if ( 'us' === $place['country'] || self::differ( $source['country'], $place['country'] ) ) {
				continue;
			}
			// Without a stored city, both sides must name the same country.
			$same_place = '' === $place['city']
				? '' !== $source['country'] && $source['country'] === $place['country']
				: $source['city'] === $place['city'] && '' !== $source['country'] . $place['country'];
			if ( $same_place ) {
				$matches[] = $venue;
			}
		}

		return 1 === count( $matches ) ? $matches[0] : null;
	}

	/**
	 * Whether one comma-separated part of an address is exactly this street.
	 */
	private static function address_has_street( string $address, string $street ): bool {
		return '' !== $street && in_array( $street, array_map( array( self::class, 'key' ), self::segments( $address ) ), true );
	}

	/** House number of a street key, whichever end it is on. */
	private static function house_number( string $street ): string {
		preg_match( preg_match( '/^\d/', $street ) ? '/^\d+/' : '/(\d+)\S*$/', $street, $match );

		return (string) ( $match[1] ?? $match[0] ?? '' );
	}

	private static function differ( string $a, string $b ): bool {
		return '' !== $a && '' !== $b && $a !== $b;
	}

	/**
	 * Normalized city, state and country of venue data.
	 *
	 * @param array  $data              Venue address, city, state, country.
	 * @param string $street            Street key to skip at the start of the address.
	 * @param bool   $city_from_address Whether an empty city may be read from the
	 *                                  address. A stored address can end in a
	 *                                  neighborhood ("Persefonis 29, Gazi").
	 * @return array{city: string, state: string, country: string}
	 */
	private static function locality( array $data, string $street, bool $city_from_address = true ): array {
		$address         = self::segments( (string) ( $data['address'] ?? '' ) );
		$address_country = self::pop_country( $address );
		$place           = self::segments( (string) ( $data['city'] ?? '' ) );
		$place_country   = self::pop_country( $place );
		$country         = Venue_Taxonomy::normalize_geographic_value( (string) ( $data['country'] ?? '' ), 'country' );
		foreach ( array( $place_country, $address_country ) as $candidate ) {
			$country = '' !== $country ? $country : $candidate;
		}

		if ( empty( $place ) && $city_from_address ) {
			$place = $address;
			if ( ! empty( $place ) && self::key( $place[0] ) === $street ) {
				array_shift( $place );
			}
		}

		$city  = '';
		$state = (string) ( $data['state'] ?? '' );
		if ( in_array( $country, array( '', 'us' ), true ) ) {
			// extract_address_from_name() expects a leading name segment.
			$us = Venue_Taxonomy::extract_address_from_name( 'venue, ' . implode( ', ', $place ) );
			if ( ! empty( $us['city'] ) ) {
				$city  = $us['city'];
				$state = '' !== trim( $state ) ? $state : $us['state'];
			}
		}
		while ( '' === $city && ! empty( $place ) ) {
			// "Athina 105 54" and "10115 Berlin" carry a postal code.
			$city = trim( (string) preg_replace( '/\S*\d\S*/', '', (string) array_pop( $place ) ) );
			if ( strlen( $city ) < 3 && ! empty( $place ) ) {
				$city = ''; // "Toronto, ON M5V 2T6": a region code, not the city.
			}
		}

		if ( '' === $country && count( Venue_Taxonomy::state_aliases_for_matching( $state ) ) > 1 ) {
			$country = 'us';
		}

		$city = Venue_Taxonomy::normalize_geographic_value( $city, 'city' );

		return array(
			'city'    => self::LOCAL_CITY_NAMES[ $country ][ $city ] ?? $city,
			'state'   => Venue_Taxonomy::normalize_geographic_value( $state, 'state' ),
			'country' => $country,
		);
	}

	/** @return string[] Non-empty comma-separated parts. */
	private static function segments( string $text ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $text ) ), static fn( $part ) => '' !== $part ) );
	}

	/**
	 * Remove a country name from the end of the last segment.
	 *
	 * Two-letter codes are ignored: "GA" and "ON" are states and provinces far
	 * more often than Gabon. A US state name wins over a country it ends with
	 * ("New Mexico").
	 *
	 * @param string[] $segments Address segments, modified in place.
	 * @return string Normalized country, or ''.
	 */
	private static function pop_country( array &$segments ): string {
		if ( empty( $segments ) ) {
			return '';
		}

		$words = explode( ' ', Venue_Taxonomy::normalize_geographic_value( (string) end( $segments ), '' ) );
		for ( $length = min( 4, count( $words ) ); $length > 0; --$length ) {
			$name = implode( ' ', array_slice( $words, -$length ) );
			if ( strlen( $name ) < 3 && 'uk' !== $name ) {
				continue;
			}
			if ( count( Venue_Taxonomy::state_aliases_for_matching( $name ) ) > 1 ) {
				return '';
			}
			if ( '' !== VenueTimezoneResolver::normalizeCountry( $name ) ) {
				array_pop( $segments );
				$rest = implode( ' ', array_slice( $words, 0, -$length ) );
				if ( '' !== $rest ) {
					$segments[] = $rest;
				}
				return Venue_Taxonomy::normalize_geographic_value( $name, 'country' );
			}
		}

		return '';
	}
}
