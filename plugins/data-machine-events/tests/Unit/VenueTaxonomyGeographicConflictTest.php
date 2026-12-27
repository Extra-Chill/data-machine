<?php
/**
 * Venue Geographic Conflict Tests
 *
 * Covers Venue_Taxonomy::has_geographic_conflict() semantics through the
 * public identity API and address_has_street_component() directly.
 *
 * Issue #798: a partial incoming address (city/zip/country only, no street)
 * must not contradict a stored full street address on an exact name match;
 * a different street must still conflict.
 *
 * @package DataMachineEvents\Tests\Unit
 * @since   0.61.2
 */

namespace DataMachineEvents\Tests\Unit;

use WP_UnitTestCase;
use DataMachineEvents\Core\Venue_Taxonomy;

class VenueTaxonomyGeographicConflictTest extends WP_UnitTestCase {
	/** @var int[] */
	private array $existing_venue_ids = array();

	public function setUp(): void {
		parent::setUp();
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		$existing_ids = get_terms(
			array(
				'taxonomy'   => 'venue',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		$this->assertNotWPError( $existing_ids );
		$this->existing_venue_ids = array_map( 'intval', $existing_ids );
	}

	public function tearDown(): void {
		global $wpdb;
		$current_ids = get_terms(
			array(
				'taxonomy'   => 'venue',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		$this->assertNotWPError( $current_ids );
		foreach ( array_diff( array_map( 'intval', $current_ids ), $this->existing_venue_ids ) as $term_id ) {
			wp_delete_term( $term_id, 'venue' );
		}
		$wpdb->query( 'SET autocommit = 0' );
		$wpdb->query( 'START TRANSACTION' );
		parent::tearDown();
	}

	/**
	 * Create a venue term with exactly the meta supplied.
	 *
	 * @param string               $name Venue name.
	 * @param array<string, string> $meta Field => value using data keys (address, city, ...).
	 * @return int
	 */
	private function create_venue_with_meta( string $name, array $meta ): int {
		$result = wp_insert_term( $name, 'venue' );
		$this->assertNotWPError( $result );
		$term_id = (int) $result['term_id'];

		foreach ( $meta as $field => $value ) {
			if ( isset( Venue_Taxonomy::$meta_fields[ $field ] ) ) {
				update_term_meta( $term_id, Venue_Taxonomy::$meta_fields[ $field ], $value );
			}
		}

		return $term_id;
	}

	/**
	 * @dataProvider proximity_candidates_provider
	 */
	public function test_proximity_checks_geography_only_within_radius( array $cities, ?int $expected_index ): void {
		$term_ids = array();
		foreach ( $cities as $index => $city ) {
			$term_ids[] = $this->create_venue_with_meta(
				'Proximity regression ' . $index,
				array(
					'coordinates' => 0 === $index ? '12,34.001' : '12,34.0001',
					'city'        => $city,
				)
			);
		}

		// Every conflict check reads stored address metadata, even without an
		// incoming street. Observe those reads without changing their values.
		$checked_ids = array();
		$observe     = static function ( $value, $term_id, $meta_key ) use ( &$checked_ids, $term_ids ) {
			if ( in_array( (int) $term_id, $term_ids, true ) && Venue_Taxonomy::$meta_fields['address'] === $meta_key ) {
				$checked_ids[] = (int) $term_id;
			}
			return $value;
		};
		add_filter( 'get_term_metadata', $observe, 10, 3 );
		try {
			$method = new \ReflectionMethod( Venue_Taxonomy::class, 'find_venue_by_proximity' );
			$match  = $method->invoke( null, array( 'coordinates' => '12,34', 'city' => 'Charleston' ) );
		} finally {
			remove_filter( 'get_term_metadata', $observe, 10 );
		}

		$this->assertNotContains( $term_ids[0], $checked_ids, 'The out-of-radius venue must never reach the conflict check.' );
		foreach ( array_slice( $term_ids, 1 ) as $term_id ) {
			$this->assertContains( $term_id, $checked_ids, 'Every in-radius venue must still be checked for conflicts.' );
		}
		if ( null === $expected_index ) {
			$this->assertNull( $match );
		} else {
			$this->assertInstanceOf( \WP_Term::class, $match );
			$this->assertSame( $term_ids[ $expected_index ], (int) $match->term_id );
		}
	}

	/** @dataProvider coordinate_boxes_provider */
	public function test_proximity_box_does_not_read_distant_venue_meta( string $incoming, string $nearby ): void {
		$near_id = $this->create_venue_with_meta( 'Box nearby', array( 'coordinates' => $nearby ) );
		$distant = array();
		for ( $i = 0; $i < 30; ++$i ) {
			$distant[] = $this->create_venue_with_meta( 'Box distant ' . $i, array( 'coordinates' => '40,-100' ) );
		}
		$reads   = array();
		$observe = static function ( $value, $term_id ) use ( &$reads ) {
			$reads[] = (int) $term_id;
			return $value;
		};
		add_filter( 'get_term_metadata', $observe, 10, 2 );
		try {
			$method = new \ReflectionMethod( Venue_Taxonomy::class, 'find_venue_by_proximity' );
			$match  = $method->invoke( null, array( 'coordinates' => $incoming ) );
		} finally {
			remove_filter( 'get_term_metadata', $observe, 10 );
		}
		$this->assertInstanceOf( \WP_Term::class, $match );
		$this->assertSame( $near_id, (int) $match->term_id );
		$this->assertSame( array(), array_values( array_intersect( $distant, $reads ) ) );

		// No request-local stale index: moving a venue must change the result.
		update_term_meta( $near_id, '_venue_coordinates', '40,-100' );
		$this->assertNull( $method->invoke( null, array( 'coordinates' => $incoming ) ) );
	}

	public static function coordinate_boxes_provider(): array {
		return array(
			'ordinary'       => array( '12,34', '12.0001,34' ),
			'east dateline'  => array( '0,179.99995', '0,-179.99995' ),
			'west dateline'  => array( '0,-179.99995', '0,179.99995' ),
			'north pole'     => array( '90,0', '89.9999,150' ),
			'south pole'     => array( '-90,0', '-89.9999,-150' ),
			'formatted meta' => array( '12,34', ' 1.20001e1, 3.4e1 ' ),
		);
	}

	public function test_address_without_street_does_not_query_venues(): void {
		$queries = 0;
		$observe = static function ( $args ) use ( &$queries ) {
			++$queries;
			return $args;
		};
		add_filter( 'get_terms_args', $observe );
		try {
			$this->assertNull( Venue_Taxonomy::find_venue_by_address( 'Charleston SC', 'Charleston' ) );
		} finally {
			remove_filter( 'get_terms_args', $observe );
		}
		$this->assertSame( 0, $queries );
	}

	public static function proximity_candidates_provider(): array {
		return array(
			'distant venue ignored'        => array( array( 'Charleston' ), null ),
			'unique nearby match'         => array( array( 'Charleston', 'Charleston' ), 1 ),
			'nearby conflict rejected'    => array( array( 'Charleston', 'Atlanta' ), null ),
			'conflict does not disqualify unique match' => array( array( 'Charleston', 'Atlanta', 'Charleston' ), 2 ),
			'ambiguous nearby matches'    => array( array( 'Charleston', 'Charleston', 'Charleston' ), null ),
		);
	}

	// ---------------------------------------------------------------------
	// Part A: has_geographic_conflict semantics via resolve_venue_identity
	// ---------------------------------------------------------------------

	/**
	 * @dataProvider city_label_evidence_provider
	 */
	public function test_city_label_requires_equal_street_and_postal_evidence( array $incoming, bool $matches ): void {
		$name = 'Postal Evidence Venue ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '2301 Noisette Blvd',
				'city'    => 'North Charleston',
				'state'   => 'SC',
				'country' => 'US',
				'zip'     => '29405',
			)
		);
		$incoming = array_merge( array( 'city' => 'Charleston', 'state' => 'SC', 'country' => 'US' ), $incoming );

		$conflict = new \ReflectionMethod( Venue_Taxonomy::class, 'has_geographic_conflict' );
		$this->assertSame( ! $matches, $conflict->invoke( null, $term_id, $incoming ) );

		$this->assertSame(
			$matches ? $term_id : null,
			Venue_Taxonomy::find_venue_by_address(
				$incoming['address'] ?? '', $incoming['city'], $incoming['state'], $incoming['country'], $incoming['zip'] ?? ''
			)
		);
		$identity = Venue_Taxonomy::resolve_venue_identity( $name, $incoming );
		$this->assertSame( $matches ? 'matched' : 'conflict', $identity['match_status'] );
		$this->assertSame( $matches ? 'address' : '', $identity['matched_via'] );
		$this->assertSame( $matches ? $term_id : null, $identity['term_id'] );

		$before = (int) wp_count_terms( array( 'taxonomy' => 'venue', 'hide_empty' => false ) );
		$result = Venue_Taxonomy::find_or_create_venue( $name, $incoming );
		$this->assertSame( ! $matches, $result['was_created'] );
		if ( $matches ) {
			$this->assertSame( $term_id, $result['term_id'] );
		} else {
			$this->assertNotSame( $term_id, $result['term_id'] );
			$this->assertNotNull( $result['term_id'] );
		}
		$this->assertSame( $before + ( $matches ? 0 : 1 ), (int) wp_count_terms( array( 'taxonomy' => 'venue', 'hide_empty' => false ) ) );
	}

	public static function city_label_evidence_provider(): array {
		return array(
			'same street and postal code' => array( array( 'address' => '2301 Noisette Blvd', 'zip' => '29405' ), true ),
			'normalized street identity' => array( array( 'address' => '2301 Noisette Boulevard', 'zip' => '29405' ), true ),
			'no street or postal evidence' => array( array(), false ),
			'different postal code' => array( array( 'address' => '2301 Noisette Blvd', 'zip' => '29406' ), false ),
			'missing postal code' => array( array( 'address' => '2301 Noisette Blvd' ), false ),
			'different street' => array( array( 'address' => '2400 Noisette Blvd', 'zip' => '29405' ), false ),
			'different state' => array( array( 'address' => '2301 Noisette Blvd', 'zip' => '29405', 'state' => 'GA' ), false ),
			'different country' => array( array( 'address' => '2301 Noisette Blvd', 'zip' => '29405', 'country' => 'CA' ), false ),
		);
	}

	public function test_partial_incoming_address_matches_exact_name(): void {
		$name   = 'Partial Address Venue ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '880 Island Park Dr',
				'city'    => 'Charleston',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => 'Charleston, SC 29492-2901, United States',
				'city'    => 'Charleston',
				'state'   => 'South Carolina',
				'country' => 'US',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $term_id, $result['term_id'] );
	}

	public function test_incoming_street_subset_of_stored_address_matches(): void {
		$name   = 'Subset Address Venue ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '880 Island Park Dr, Charleston, SC 29492',
				'city'    => 'Charleston',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '880 Island Park Dr',
				'city'    => 'Charleston',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $term_id, $result['term_id'] );
	}

	public function test_partial_suffix_incoming_address_matches(): void {
		$name   = 'Suffix Address Venue ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '880 Island Park Dr, Charleston, SC 29492',
				'city'    => 'Charleston',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => 'Charleston, SC 29492',
				'city'    => 'Charleston',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $term_id, $result['term_id'] );
	}

	public function test_different_street_address_same_city_is_conflict(): void {
		$name = 'Street Conflict Venue ' . uniqid();
		$this->create_venue_with_meta(
			$name,
			array(
				'address' => '880 Island Park Dr',
				'city'    => 'Charleston',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '100 King St',
				'city'    => 'Charleston',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		$this->assertNull( $result['term_id'] );
		$this->assertSame( 'conflict', $result['match_status'] );
		$this->assertNotEmpty( $result['conflicting_term_ids'] );
	}

	public function test_different_city_is_conflict(): void {
		$name = 'City Conflict Venue ' . uniqid();
		$this->create_venue_with_meta(
			$name,
			array(
				'address' => '880 Island Park Dr',
				'city'    => 'Charleston',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '880 Island Park Dr',
				'city'    => 'Atlanta',
				'state'   => 'GA',
				'country' => 'US',
			)
		);

		$this->assertNull( $result['term_id'] );
		$this->assertSame( 'conflict', $result['match_status'] );
		$this->assertNotEmpty( $result['conflicting_term_ids'] );
	}

	/**
	 * Same building, same non-US country, region filled at different levels (#931).
	 *
	 * Production: The Roxy, 3-5 Rathbone Place, London. Ticketmaster stored
	 * state "England"; DICE sent "London" and a second term was created.
	 */
	public function test_non_us_region_granularity_is_not_conflict(): void {
		$name    = 'Region Granularity Venue ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '3-5 Rathbone Place',
				'city'    => 'London',
				'state'   => 'England',
				'country' => 'United Kingdom',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '3-5 Rathbone Place',
				'city'    => 'London',
				'state'   => 'London',
				'country' => 'GB',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $term_id, $result['term_id'] );
	}

	public function test_us_state_difference_is_still_conflict(): void {
		$name = 'US State Conflict Venue ' . uniqid();
		$this->create_venue_with_meta(
			$name,
			array(
				'city'    => 'Portland',
				'state'   => 'ME',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'city'    => 'Portland',
				'state'   => 'Oregon',
				'country' => 'United States',
			)
		);

		$this->assertSame( 'conflict', $result['match_status'] );
	}

	public function test_region_difference_without_shared_country_is_conflict(): void {
		$name = 'Unknown Country Region Venue ' . uniqid();
		$this->create_venue_with_meta(
			$name,
			array(
				'city'    => 'London',
				'state'   => 'England',
				'country' => 'United Kingdom',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'city'  => 'London',
				'state' => 'Ontario',
			)
		);

		$this->assertSame( 'conflict', $result['match_status'] );
	}

	public function test_states_conflict_rules(): void {
		$this->assertFalse( Venue_Taxonomy::states_conflict( 'England', 'London', 'United Kingdom', 'GB' ) );
		$this->assertFalse( Venue_Taxonomy::states_conflict( 'Ile-de-France', 'Seine-Saint-Denis', 'France', 'FR' ) );
		$this->assertFalse( Venue_Taxonomy::states_conflict( 'North Holland', 'Noord-Holland', 'NL', 'Netherlands' ) );
		$this->assertFalse( Venue_Taxonomy::states_conflict( 'South Carolina', 'SC', 'US', 'US' ) );
		$this->assertTrue( Venue_Taxonomy::states_conflict( 'SC', 'GA', 'US', 'United States' ) );
		$this->assertTrue( Venue_Taxonomy::states_conflict( 'SC', 'GA', '', '' ) );
		$this->assertTrue( Venue_Taxonomy::states_conflict( 'England', 'Ontario', 'GB', 'CA' ) );
		$this->assertTrue( Venue_Taxonomy::states_conflict( 'England', 'Ontario', 'GB', '' ) );
	}

	public function test_country_aliases_normalize_to_iso(): void {
		foreach ( array( 'GB', 'gb', 'United Kingdom', 'UK', 'Royaume-Uni' ) as $alias ) {
			$this->assertSame( 'gb', Venue_Taxonomy::normalize_geographic_value( $alias, 'country' ), $alias );
		}
		foreach ( array( 'US', 'USA', 'United States', 'U.S.A.' ) as $alias ) {
			$this->assertSame( 'us', Venue_Taxonomy::normalize_geographic_value( $alias, 'country' ), $alias );
		}
		$this->assertSame( 'nl', Venue_Taxonomy::normalize_geographic_value( 'The Netherlands', 'country' ) );
		$this->assertSame( 'de', Venue_Taxonomy::normalize_geographic_value( 'Deutschland', 'country' ) );
	}

	// ---------------------------------------------------------------------
	// Part A2: #803 directional/unit/ordinal variants are not conflicts
	// ---------------------------------------------------------------------

	public function test_directional_variant_matches(): void {
		$name    = 'Far Out Lounge ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '8504 South Congress Avenue',
				'city'    => 'Austin',
				'state'   => 'TX',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '8504 S Congress Ave',
				'city'    => '',
				'state'   => '',
				'country' => '',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $term_id, $result['term_id'] );
	}

	public function test_hyphenated_unit_suffix_and_directional_match(): void {
		$name    = "Eddie's Attic " . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '515 North Mcdonough Street',
				'city'    => 'Decatur',
				'state'   => 'GA',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '515-B N. McDonough St.',
				'city'    => '',
				'state'   => '',
				'country' => '',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $term_id, $result['term_id'] );
	}

	public function test_directional_and_spelled_ordinal_match(): void {
		$name    = 'Moroccan Lounge ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '901 East 1st Street',
				'city'    => 'Los Angeles',
				'state'   => 'CA',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '901 E 1st Street',
				'city'    => '',
				'state'   => '',
				'country' => '',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $term_id, $result['term_id'] );
	}

	public function test_directional_present_on_one_side_only_matches(): void {
		$name    = 'T-Mobile Arena ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '3780 Las Vegas Blvd.',
				'city'    => 'Las Vegas',
				'state'   => 'NV',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '3780 S Las Vegas Blvd',
				'city'    => '',
				'state'   => '',
				'country' => '',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $term_id, $result['term_id'] );
	}

	public function test_spelled_ordinal_matches_numeric_ordinal(): void {
		$name    = 'First Ave Venue ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '100 1st Ave',
				'city'    => 'New York',
				'state'   => 'NY',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '100 First Ave',
				'city'    => '',
				'state'   => '',
				'country' => '',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $term_id, $result['term_id'] );
	}

	public function test_different_house_number_with_directional_variants_is_conflict(): void {
		$name = 'West Ave Conflict Venue ' . uniqid();
		$this->create_venue_with_meta(
			$name,
			array(
				'address' => '1101 N West Ave',
				'city'    => 'Jacksonville',
				'state'   => 'FL',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '1201 North West Avenue',
				'city'    => '',
				'state'   => '',
				'country' => '',
			)
		);

		$this->assertNull( $result['term_id'] );
		$this->assertSame( 'conflict', $result['match_status'] );
	}

	public function test_different_street_with_directional_prefix_is_conflict(): void {
		$name = 'Congress Lamar Conflict Venue ' . uniqid();
		$this->create_venue_with_meta(
			$name,
			array(
				'address' => '8504 S Lamar Blvd',
				'city'    => 'Austin',
				'state'   => 'TX',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '8504 S Congress Ave',
				'city'    => '',
				'state'   => '',
				'country' => '',
			)
		);

		$this->assertNull( $result['term_id'] );
		$this->assertSame( 'conflict', $result['match_status'] );
	}

	// ---------------------------------------------------------------------
	// Part B: address_has_street_component
	// ---------------------------------------------------------------------

	public function test_address_with_house_number_and_street_word_has_street_component(): void {
		$this->assertTrue( Venue_Taxonomy::address_has_street_component( '880 Island Park Dr' ) );
	}

	public function test_city_zip_country_only_address_has_no_street_component(): void {
		$this->assertFalse(
			Venue_Taxonomy::address_has_street_component( 'Charleston, SC 29492-2901, United States' )
		);
	}

	public function test_empty_address_has_no_street_component(): void {
		$this->assertFalse( Venue_Taxonomy::address_has_street_component( '' ) );
	}

	public function test_full_street_address_with_city_has_street_component(): void {
		$this->assertTrue( Venue_Taxonomy::address_has_street_component( '123 Main St, Austin, TX' ) );
	}

	public function test_bare_postal_code_has_no_street_component(): void {
		$this->assertFalse( Venue_Taxonomy::address_has_street_component( '29492' ) );
	}

	public function test_address_with_new_street_types_has_street_component(): void {
		// Real venue addresses use more street types than the core set (#806).
		$this->assertTrue( Venue_Taxonomy::address_has_street_component( '101 Founders Way' ) );
		$this->assertTrue( Venue_Taxonomy::address_has_street_component( '1 River Trail' ) );
		$this->assertTrue( Venue_Taxonomy::address_has_street_component( '9 Waterfront Square' ) );
		$this->assertTrue( Venue_Taxonomy::address_has_street_component( '500 Center' ) );
		$this->assertTrue( Venue_Taxonomy::address_has_street_component( '300 Turnpike' ) );
		$this->assertTrue( Venue_Taxonomy::address_has_street_component( '22 The Terrace' ) );
		$this->assertTrue( Venue_Taxonomy::address_has_street_component( '12 Crossing' ) );
	}

	// ---------------------------------------------------------------------
	// Part C: normalize_address_for_matching (#803)
	// ---------------------------------------------------------------------

	public function test_normalizer_canonicalizes_directional_after_house_number(): void {
		$this->assertSame(
			Venue_Taxonomy::normalize_address_for_matching( '8504 S Congress Ave' ),
			Venue_Taxonomy::normalize_address_for_matching( '8504 South Congress Avenue' )
		);
	}

	public function test_normalizer_strips_hyphenated_unit_suffix(): void {
		$this->assertSame( '515 n mcdonough st', Venue_Taxonomy::normalize_address_for_matching( '515-B N. McDonough St.' ) );
	}

	public function test_normalizer_canonicalizes_directional_and_street_words(): void {
		$this->assertSame( '901 e 1st st', Venue_Taxonomy::normalize_address_for_matching( '901 East 1st Street' ) );
	}

	public function test_normalizer_canonicalizes_full_directional_words(): void {
		// 'west' is immediately followed by the street-type word 'avenue', so
		// it is kept as a street-name token; only 'north' canonicalizes.
		$this->assertSame( '1201 n west ave', Venue_Taxonomy::normalize_address_for_matching( '1201 North West Avenue' ) );
	}

	public function test_normalizer_maps_spelled_ordinals(): void {
		$this->assertSame( '100 1st ave', Venue_Taxonomy::normalize_address_for_matching( '100 First Ave' ) );
	}

	public function test_normalizer_preserves_hyphenated_house_number_range(): void {
		$this->assertSame( '36-38 broad st', Venue_Taxonomy::normalize_address_for_matching( '36-38 Broad St' ) );
	}

	public function test_normalizer_leaves_street_named_directional_before_street_type_untouched(): void {
		// "West Street" — West is the street NAME; a directional immediately
		// followed by a street-type word must not canonicalize (#803 follow-up).
		$this->assertNotSame(
			Venue_Taxonomy::normalize_address_for_matching( '100 West Street' ),
			Venue_Taxonomy::normalize_address_for_matching( '100 W Street' )
		);
		$this->assertSame( '100 west st', Venue_Taxonomy::normalize_address_for_matching( '100 West Street' ) );
	}

	public function test_normalizer_collapses_spaced_digit_ranges(): void {
		$this->assertSame( '9-17 market st', Venue_Taxonomy::normalize_address_for_matching( '9 - 17 Market Street' ) );
		$this->assertSame(
			Venue_Taxonomy::normalize_address_for_matching( '9 - 17 Market St' ),
			Venue_Taxonomy::normalize_address_for_matching( '9-17 Market Street' )
		);
	}

	public function test_normalizer_maps_saint_after_house_number(): void {
		$this->assertSame(
			Venue_Taxonomy::normalize_address_for_matching( '111 St Claude Rd' ),
			Venue_Taxonomy::normalize_address_for_matching( '111 Saint Claude Road' )
		);
		$this->assertSame( '111 st claude rd', Venue_Taxonomy::normalize_address_for_matching( '111 Saint Claude Rd' ) );
	}

	public function test_normalizer_maps_saint_after_directional(): void {
		$this->assertSame(
			Venue_Taxonomy::normalize_address_for_matching( '12 N Saint Louis St' ),
			Venue_Taxonomy::normalize_address_for_matching( '12 North Saint Louis Street' )
		);
	}

	public function test_normalizer_keeps_leading_saint_untouched(): void {
		// "Saint" as the first token may be a proper place name — the
		// conservative rule only rewrites it after a house number/directional.
		$this->assertSame( 'saint claude rd', Venue_Taxonomy::normalize_address_for_matching( 'Saint Claude Road' ) );
		$this->assertNotSame(
			Venue_Taxonomy::normalize_address_for_matching( 'Saint Claude Road' ),
			Venue_Taxonomy::normalize_address_for_matching( 'St Claude Road' )
		);
	}

	public function test_normalizer_singularizes_plural_street_words(): void {
		$this->assertSame( '5 townes st', Venue_Taxonomy::normalize_address_for_matching( '5 Townes Streets' ) );
		$this->assertSame( '100 georgia ave', Venue_Taxonomy::normalize_address_for_matching( '100 Georgia Avenues' ) );
		$this->assertSame( '9 county rd', Venue_Taxonomy::normalize_address_for_matching( '9 County Roads' ) );
	}

	public function test_normalizer_maps_new_street_type_words(): void {
		$this->assertSame( '450 ter', Venue_Taxonomy::normalize_address_for_matching( '450 Terrace' ) );
		$this->assertSame( '1 river trl', Venue_Taxonomy::normalize_address_for_matching( '1 River Trail' ) );
		$this->assertSame( '9 waterfront sq', Venue_Taxonomy::normalize_address_for_matching( '9 Waterfront Square' ) );
		$this->assertSame( '500 ctr', Venue_Taxonomy::normalize_address_for_matching( '500 Center' ) );
		$this->assertSame( '500 ctr', Venue_Taxonomy::normalize_address_for_matching( '500 Centre' ) );
		$this->assertSame( '300 tpke', Venue_Taxonomy::normalize_address_for_matching( '300 Turnpike' ) );
		$this->assertSame( '12 xing', Venue_Taxonomy::normalize_address_for_matching( '12 Crossing' ) );
		$this->assertSame( '2 plz', Venue_Taxonomy::normalize_address_for_matching( '2 Plaza' ) );
		$this->assertSame( '101 founders way', Venue_Taxonomy::normalize_address_for_matching( '101 Founders Way' ) );
	}

	// ---------------------------------------------------------------------
	// Part D: geographic conflict creates a distinct venue (#806)
	// ---------------------------------------------------------------------

	public function test_conflict_city_with_street_creates_distinct_term(): void {
		$name        = 'The Foundry ' . uniqid();
		$original_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '250 W Washington St',
				'city'    => 'Athens',
				'state'   => 'GA',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::find_or_create_venue(
			$name,
			array(
				'address' => '4256 Pearl Rd',
				'city'    => 'Cleveland',
				'state'   => 'OH',
				'country' => 'US',
			)
		);

		$this->assertSame( 'created', $result['match_status'] );
		$this->assertTrue( $result['was_created'] );
		$this->assertNotNull( $result['term_id'] );
		$this->assertNotSame( $original_id, $result['term_id'] );

		$term = get_term( $result['term_id'], 'venue' );
		$this->assertInstanceOf( \WP_Term::class, $term );
		$this->assertSame( $name, $term->name );
		$this->assertSame( sanitize_title( $name ) . '-cleveland', $term->slug );
		$this->assertSame( '4256 Pearl Rd', get_term_meta( (int) $result['term_id'], '_venue_address', true ) );
		$this->assertSame( 'Cleveland', get_term_meta( (int) $result['term_id'], '_venue_city', true ) );

		// The conflicting stored term stays untouched.
		$this->assertSame( '250 W Washington St', get_term_meta( $original_id, '_venue_address', true ) );
		$this->assertSame( 'Athens', get_term_meta( $original_id, '_venue_city', true ) );
	}

	public function test_conflict_street_same_city_creates_distinct_term(): void {
		// Bucket C: a stored address that is wrong/stale still conflicts, and
		// creation is acceptable — the operator merges terms afterwards.
		$name        = 'Wind Creek Event Center ' . uniqid();
		$original_id = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '77 Sands Blvd',
				'city'    => 'Bethlehem',
				'state'   => 'PA',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::find_or_create_venue(
			$name,
			array(
				'address' => '101 Founders Way',
				'city'    => 'Bethlehem',
				'state'   => 'PA',
				'country' => 'US',
			)
		);

		$this->assertSame( 'created', $result['match_status'] );
		$this->assertNotNull( $result['term_id'] );
		$this->assertNotSame( $original_id, $result['term_id'] );

		$term = get_term( $result['term_id'], 'venue' );
		$this->assertInstanceOf( \WP_Term::class, $term );
		$this->assertSame( sanitize_title( $name ) . '-bethlehem', $term->slug );
		$this->assertSame( '101 Founders Way', get_term_meta( (int) $result['term_id'], '_venue_address', true ) );
	}

	public function test_conflict_without_distinguishing_geography_does_not_create(): void {
		$name = 'State Only Conflict Venue ' . uniqid();
		$this->create_venue_with_meta(
			$name,
			array(
				'city'    => 'Charleston',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		$before = (int) wp_count_terms( array( 'taxonomy' => 'venue', 'hide_empty' => false ) );

		// State-only conflict: no street, no city — nothing to distinguish a
		// new venue with, so no term is created (#806).
		$result = Venue_Taxonomy::find_or_create_venue(
			$name,
			array(
				'address' => '',
				'city'    => '',
				'state'   => 'GA',
				'country' => 'US',
			)
		);

		$this->assertNull( $result['term_id'] );
		$this->assertFalse( $result['was_created'] );
		$this->assertSame( 'conflict', $result['match_status'] );
		$this->assertSame( $before, (int) wp_count_terms( array( 'taxonomy' => 'venue', 'hide_empty' => false ) ) );
	}

	public function test_alt_name_conflict_falls_through_to_creation(): void {
		$suffix      = uniqid();
		$stored_name = 'Troubadour ' . $suffix;
		$original_id = $this->create_venue_with_meta(
			$stored_name,
			array(
				'address' => '9081 Sunset Blvd',
				'city'    => 'West Hollywood',
				'state'   => 'CA',
				'country' => 'US',
			)
		);

		// Same suffix so the alt-name tier ("The X" ↔ "X") actually collides.
		$incoming_name = 'The Troubadour ' . $suffix;
		$result        = Venue_Taxonomy::find_or_create_venue(
			$incoming_name,
			array(
				'address' => '265 Old Brompton Rd',
				'city'    => 'London',
				'state'   => '',
				'country' => 'UK',
			)
		);

		$this->assertSame( 'created', $result['match_status'] );
		$this->assertNotNull( $result['term_id'] );
		$this->assertNotSame( $original_id, $result['term_id'] );

		$term = get_term( $result['term_id'], 'venue' );
		$this->assertInstanceOf( \WP_Term::class, $term );
		$this->assertSame( $incoming_name, $term->name );
		$this->assertSame( sanitize_title( $incoming_name ) . '-london', $term->slug );
		$this->assertSame( 'West Hollywood', get_term_meta( $original_id, '_venue_city', true ) );
	}

	public function test_two_compatible_exact_name_candidates_still_ambiguous(): void {
		$name  = 'Ambiguous Twins Venue ' . uniqid();
		$first = wp_insert_term( $name, 'venue' );
		$this->assertNotWPError( $first );
		$second = wp_insert_term( $name, 'venue', array( 'slug' => sanitize_title( $name ) . '-2' ) );
		$this->assertNotWPError( $second );

		$result = Venue_Taxonomy::find_or_create_venue( $name, array() );

		$this->assertNull( $result['term_id'] );
		$this->assertSame( 'ambiguous', $result['match_status'] );
	}

	public function test_placeholder_stored_address_does_not_conflict_with_incoming_street(): void {
		// #958: a stored "address" that is only city/state ("Killington, VT")
		// is not a street, so a real street from another source must match.
		$name = 'Pickle Barrel ' . uniqid();
		$id   = $this->create_venue_with_meta(
			$name,
			array(
				'address' => 'Killington, VT',
				'city'    => 'Killington',
				'state'   => 'VT',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '1741 Killington Road',
				'city'    => 'Killington',
				'state'   => 'VT',
				'country' => 'US',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $id, $result['term_id'] );
	}

	public function test_placeholder_stored_address_still_conflicts_on_city(): void {
		$name = 'Placeholder City Venue ' . uniqid();
		$this->create_venue_with_meta(
			$name,
			array(
				'address' => 'Killington, VT',
				'city'    => 'Killington',
				'state'   => 'VT',
				'country' => 'US',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '100 Main Street',
				'city'    => 'Burlington',
				'state'   => 'VT',
				'country' => 'US',
			)
		);

		$this->assertSame( 'conflict', $result['match_status'] );
	}

	/**
	 * A street the AI step guessed must not split a venue the source named.
	 */
	public function test_unverified_incoming_street_does_not_conflict(): void {
		$name = 'Rough Trade Guess ' . uniqid();
		$id   = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '96-98 Pentonville Rd',
				'city'    => 'London',
				'country' => 'United Kingdom',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address'                             => '310 Uxbridge Rd',
				'city'                                => 'London',
				'country'                             => 'United Kingdom',
				Venue_Taxonomy::UNVERIFIED_FIELDS_KEY => array( 'address' ),
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $id, $result['term_id'] );
	}

	/**
	 * A source-supplied different street still conflicts (#806).
	 */
	public function test_verified_incoming_street_still_conflicts(): void {
		$name = 'Verified Street Venue ' . uniqid();
		$this->create_venue_with_meta(
			$name,
			array(
				'address' => '96-98 Pentonville Rd',
				'city'    => 'London',
				'country' => 'United Kingdom',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address'                             => '310 Uxbridge Rd',
				'city'                                => 'London',
				'country'                             => 'United Kingdom',
				Venue_Taxonomy::UNVERIFIED_FIELDS_KEY => array( 'city' ),
			)
		);

		$this->assertSame( 'conflict', $result['match_status'] );
	}

	/**
	 * A guessed street must not attach the event to whichever venue owns it.
	 */
	public function test_unverified_street_does_not_match_another_venue_by_address(): void {
		$suffix = uniqid();
		$owner  = $this->create_venue_with_meta(
			'Morocco Bound Guess ' . $suffix,
			array(
				'address' => '310 Uxbridge Rd',
				'city'    => 'London',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			'Colours Guess ' . $suffix,
			array(
				'address'                             => '310 Uxbridge Rd',
				'city'                                => 'London',
				Venue_Taxonomy::UNVERIFIED_FIELDS_KEY => array( 'address' ),
			)
		);

		$this->assertNotSame( $owner, $result['term_id'] );
		$this->assertNotSame( 'address', $result['matched_via'] );
	}

	public function test_find_or_create_never_stores_unverified_fields_key(): void {
		$result = Venue_Taxonomy::find_or_create_venue(
			'Unverified Key Venue ' . uniqid(),
			array(
				'address'                             => '1 Test Street',
				'city'                                => 'London',
				Venue_Taxonomy::UNVERIFIED_FIELDS_KEY => array( 'address' ),
			)
		);

		$this->assertNotEmpty( $result['term_id'] );
		$this->assertSame( '', get_term_meta( (int) $result['term_id'], Venue_Taxonomy::UNVERIFIED_FIELDS_KEY, true ) );
		$this->assertSame( '1 Test Street', get_term_meta( (int) $result['term_id'], '_venue_address', true ) );
	}

	public function test_saint_and_st_city_spellings_do_not_conflict(): void {
		$this->assertSame(
			Venue_Taxonomy::normalize_geographic_value( 'Saint Paul', 'city' ),
			Venue_Taxonomy::normalize_geographic_value( 'St. Paul', 'city' )
		);
		$this->assertSame(
			Venue_Taxonomy::normalize_geographic_value( 'New York City', 'city' ),
			Venue_Taxonomy::normalize_geographic_value( 'New York', 'city' )
		);
		$this->assertNotSame(
			Venue_Taxonomy::normalize_geographic_value( 'St. Paul', 'city' ),
			Venue_Taxonomy::normalize_geographic_value( 'St. Louis', 'city' )
		);
		$this->assertSame( 'stockton', Venue_Taxonomy::normalize_geographic_value( 'Stockton', 'city' ) );

		$name = 'Saint City Venue ' . uniqid();
		$id   = $this->create_venue_with_meta(
			$name,
			array(
				'address' => '400 Snelling Ave N',
				'city'    => 'Saint Paul',
				'state'   => 'MN',
			)
		);

		$result = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'city'  => 'St. Paul',
				'state' => 'MN',
			)
		);

		$this->assertSame( 'matched', $result['match_status'] );
		$this->assertSame( $id, $result['term_id'] );
	}
	// ---------------------------------------------------------------------
	// #4029: address lookup narrows candidates in SQL
	// ---------------------------------------------------------------------

	/**
	 * Run find_venue_by_address() and capture the venue terms it loaded.
	 *
	 * @return array{0: int|null, 1: int[]}
	 */
	private function find_by_address_capturing_candidates( string $address, string $city, string $state = '', string $country = '', string $zip = '' ): array {
		$loaded  = array();
		$capture = static function ( $terms, $taxonomies ) use ( &$loaded ) {
			if ( in_array( 'venue', (array) $taxonomies, true ) && is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					if ( $term instanceof \WP_Term ) {
						$loaded[] = (int) $term->term_id;
					}
				}
			}
			return $terms;
		};
		add_filter( 'get_terms', $capture, 10, 2 );
		try {
			$match = Venue_Taxonomy::find_venue_by_address( $address, $city, $state, $country, $zip );
		} finally {
			remove_filter( 'get_terms', $capture, 10 );
		}

		return array( $match, $loaded );
	}

	public function test_address_lookup_matches_same_city_case_and_whitespace_insensitively(): void {
		$term_id = $this->create_venue_with_meta(
			'Same City Address Venue ' . uniqid(),
			array(
				'address' => '32 Ann St',
				'city'    => ' Charleston ',
				'state'   => 'SC',
				'country' => 'US',
			)
		);

		list( $match, $loaded ) = $this->find_by_address_capturing_candidates( '32 Ann Street', 'CHARLESTON', 'SC', 'US' );

		$this->assertSame( $term_id, $match );
		$this->assertContains( $term_id, $loaded );
	}

	public function test_address_lookup_matches_differing_city_with_equal_street_and_postal(): void {
		$term_id = $this->create_venue_with_meta(
			'Postal Reconcile Venue ' . uniqid(),
			array(
				'address' => '2301 Noisette Blvd',
				'city'    => 'North Charleston',
				'state'   => 'SC',
				'country' => 'US',
				'zip'     => '29405',
			)
		);

		list( $match, $loaded ) = $this->find_by_address_capturing_candidates( '2301 Noisette Blvd', 'Charleston', 'SC', 'US', '29405' );

		$this->assertSame( $term_id, $match );
		$this->assertContains( $term_id, $loaded );
	}

	public function test_address_lookup_rejects_differing_city_without_postal_match(): void {
		$term_id = $this->create_venue_with_meta(
			'No Postal Venue ' . uniqid(),
			array(
				'address' => '2301 Noisette Blvd',
				'city'    => 'Savannah',
				'state'   => 'SC',
				'country' => 'US',
				'zip'     => '29405',
			)
		);

		list( $no_zip ) = $this->find_by_address_capturing_candidates( '2301 Noisette Blvd', 'Columbia', 'SC', 'US' );
		list( $other_zip, $loaded ) = $this->find_by_address_capturing_candidates( '2301 Noisette Blvd', 'Columbia', 'SC', 'US', '29201' );

		$this->assertNull( $no_zip );
		$this->assertNull( $other_zip );
		$this->assertNotContains( $term_id, $loaded );
	}

	public function test_address_lookup_does_not_load_unrelated_city_venues(): void {
		$same_city = $this->create_venue_with_meta(
			'Candidate Same City ' . uniqid(),
			array(
				'address' => '500 Fake Ave',
				'city'    => 'Austin',
				'state'   => 'TX',
			)
		);
		$same_zip  = $this->create_venue_with_meta(
			'Candidate Same Zip ' . uniqid(),
			array(
				'address' => '900 Other Rd',
				'city'    => 'Round Rock',
				'state'   => 'TX',
				'zip'     => '78701',
			)
		);
		$unrelated = array();
		foreach ( array( 'Denver', 'Portland', 'Boston' ) as $city ) {
			$unrelated[] = $this->create_venue_with_meta(
				'Candidate Unrelated ' . $city . ' ' . uniqid(),
				array(
					'address' => '500 Fake Ave',
					'city'    => $city,
					'zip'     => '80202',
				)
			);
		}

		list( $match, $loaded ) = $this->find_by_address_capturing_candidates( '500 Fake Ave', 'Austin', 'TX', '', '78701' );

		$this->assertSame( $same_city, $match );
		$this->assertContains( $same_city, $loaded );
		$this->assertContains( $same_zip, $loaded );
		foreach ( $unrelated as $term_id ) {
			$this->assertNotContains( $term_id, $loaded, 'Unrelated-city venues must not be loaded as address candidates.' );
		}

		$args = Venue_Taxonomy::address_candidate_query_args( ' Austin ', '' );
		$this->assertSame( 'Austin', $args['meta_query'][1][0]['value'] );
		$this->assertCount( 2, $args['meta_query'][1], 'No postal clause without a postal code.' );
	}

	public function test_address_normalizers_are_memoized_consistently(): void {
		$first  = Venue_Taxonomy::normalize_address_for_matching( '8504 South Congress Avenue' );
		$second = Venue_Taxonomy::normalize_address_for_matching( '8504 South Congress Avenue' );
		$this->assertSame( $first, $second );
		$this->assertSame(
			Venue_Taxonomy::street_identity_key( '8504 S Congress Ave' ),
			Venue_Taxonomy::street_identity_key( '8504 South Congress Avenue' )
		);
	}

	// ---------------------------------------------------------------------
	// #4421: city with embedded state, coordinate and address identity
	// ---------------------------------------------------------------------

	/**
	 * Existing PAUHAUS fixture mirroring production term 140499.
	 *
	 * @return array{0: string, 1: int}
	 */
	private function create_pauhaus(): array {
		$name    = 'PAUHAUS ' . uniqid();
		$term_id = $this->create_venue_with_meta(
			$name,
			array(
				'address'     => '5239 Melrose Avenue',
				'city'        => 'Los Angeles',
				'state'       => 'California',
				'zip'         => '90038',
				'coordinates' => '34.0835860,-118.3148541',
			)
		);

		return array( $name, $term_id );
	}

	public function test_city_with_state_suffix_is_not_a_geographic_conflict(): void {
		list( , $term_id ) = $this->create_pauhaus();
		$conflict          = new \ReflectionMethod( Venue_Taxonomy::class, 'has_geographic_conflict' );

		$this->assertFalse( $conflict->invoke( null, $term_id, array( 'city' => 'Los Angeles, CA' ) ) );
		$this->assertFalse( $conflict->invoke( null, $term_id, array( 'city' => 'Los Angeles, CA', 'state' => 'CA' ) ) );
		$this->assertFalse( $conflict->invoke( null, $term_id, array( 'city' => 'Los Angeles, California' ) ) );
		$this->assertTrue( $conflict->invoke( null, $term_id, array( 'city' => 'Los Angeles, NV' ) ), 'A different embedded state is still a conflict.' );
		$this->assertTrue( $conflict->invoke( null, $term_id, array( 'city' => 'San Diego, CA' ) ), 'A different city is still a conflict.' );
	}

	public function test_pauhaus_submission_with_state_suffix_resolves_to_existing_term(): void {
		list( $name, $term_id ) = $this->create_pauhaus();
		$submitted_name         = ucfirst( strtolower( $name ) );

		$before = (int) wp_count_terms( array( 'taxonomy' => 'venue', 'hide_empty' => false ) );
		$result = Venue_Taxonomy::find_or_create_venue( $submitted_name, array( 'city' => 'Los Angeles, CA' ) );

		$this->assertFalse( $result['was_created'] );
		$this->assertSame( $term_id, (int) $result['term_id'] );
		$this->assertSame( $before, (int) wp_count_terms( array( 'taxonomy' => 'venue', 'hide_empty' => false ) ) );
		$this->assertSame( 'Los Angeles', get_term_meta( $term_id, '_venue_city', true ) );
	}

	public function test_pauhaus_full_submission_resolves_to_existing_term(): void {
		list( $name, $term_id ) = $this->create_pauhaus();

		$result = Venue_Taxonomy::find_or_create_venue(
			strtolower( $name ),
			array(
				'address'     => '5239 Melrose Ave',
				'city'        => 'Los Angeles, CA',
				'state'       => 'CA',
				'zip'         => '90038',
				'coordinates' => '34.0835860,-118.3148541',
			)
		);

		$this->assertFalse( $result['was_created'] );
		$this->assertSame( $term_id, (int) $result['term_id'] );
	}

	public function test_identical_coordinates_override_differing_city_label(): void {
		list( $name, $term_id ) = $this->create_pauhaus();

		$identity = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'city'        => 'Hollywood',
				'coordinates' => '34.0835860,-118.3148541',
			)
		);
		$this->assertSame( 'matched', $identity['match_status'] );
		$this->assertSame( $term_id, $identity['term_id'] );

		$distant = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'city'        => 'Hollywood',
				'coordinates' => '34.1000,-118.3400',
			)
		);
		$this->assertSame( 'conflict', $distant['match_status'], 'Distant coordinates keep the city conflict.' );

		$other_state = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'city'        => 'Hollywood',
				'state'       => 'FL',
				'coordinates' => '34.0835860,-118.3148541',
			)
		);
		$this->assertSame( 'conflict', $other_state['match_status'], 'A contradicting state still wins over coordinates.' );
	}

	public function test_same_street_with_suffix_variant_and_zip_overrides_city_label(): void {
		list( $name, $term_id ) = $this->create_pauhaus();

		$this->assertSame(
			Venue_Taxonomy::street_identity_key( '5239 Melrose Avenue' ),
			Venue_Taxonomy::street_identity_key( '5239 Melrose Ave' )
		);

		$identity = Venue_Taxonomy::resolve_venue_identity(
			$name,
			array(
				'address' => '5239 Melrose Ave',
				'city'    => 'Hollywood',
				'zip'     => '90038',
			)
		);
		$this->assertSame( 'matched', $identity['match_status'] );
		$this->assertSame( $term_id, $identity['term_id'] );
	}

	public function test_new_venue_stores_split_city_and_state(): void {
		$result = Venue_Taxonomy::find_or_create_venue( 'Split City Venue ' . uniqid(), array( 'city' => 'Los Angeles, CA' ) );

		$this->assertTrue( $result['was_created'] );
		$this->assertSame( 'Los Angeles', get_term_meta( (int) $result['term_id'], '_venue_city', true ) );
		$this->assertSame( 'CA', get_term_meta( (int) $result['term_id'], '_venue_state', true ) );

		Venue_Taxonomy::update_venue_meta( (int) $result['term_id'], array( 'city' => 'Pasadena, California', 'state' => 'California' ) );
		$this->assertSame( 'Pasadena', get_term_meta( (int) $result['term_id'], '_venue_city', true ) );
	}

	public function test_split_city_state_only_splits_us_state_suffixes(): void {
		$this->assertSame( array( 'city' => 'Los Angeles', 'state' => 'CA' ), Venue_Taxonomy::split_city_state( 'Los Angeles, CA' ) );
		$this->assertSame( array( 'city' => 'Los Angeles', 'state' => 'California' ), Venue_Taxonomy::split_city_state( 'Los Angeles, CA', 'California' ) );
		$this->assertSame( array( 'city' => 'Los Angeles', 'state' => 'California' ), Venue_Taxonomy::split_city_state( 'Los Angeles, California' ) );
		$this->assertSame( array( 'city' => 'Los Angeles, CA', 'state' => 'NV' ), Venue_Taxonomy::split_city_state( 'Los Angeles, CA', 'NV' ) );
		$this->assertSame( array( 'city' => 'London, ON', 'state' => '' ), Venue_Taxonomy::split_city_state( 'London, ON' ) );
		$this->assertSame( array( 'city' => 'Paris, IN', 'state' => '' ), Venue_Taxonomy::split_city_state( 'Paris, IN', '', 'FR' ) );
		$this->assertSame( array( 'city' => 'Los Angeles', 'state' => '' ), Venue_Taxonomy::split_city_state( 'Los Angeles' ) );
	}

	public function test_split_city_state_drops_a_country_suffix(): void {
		$this->assertSame( array( 'city' => 'Athens', 'state' => '' ), Venue_Taxonomy::split_city_state( 'Athens, Greece' ) );
		$this->assertSame( array( 'city' => 'Athens', 'state' => 'Attica' ), Venue_Taxonomy::split_city_state( 'Athens, Greece', 'Attica', 'GR' ) );
		$this->assertSame( array( 'city' => 'Gliwice', 'state' => 'śląskie' ), Venue_Taxonomy::split_city_state( 'Gliwice, Poland', 'śląskie', 'Poland' ) );
		$this->assertSame( array( 'city' => 'Athens, Greece', 'state' => '' ), Venue_Taxonomy::split_city_state( 'Athens, Greece', '', 'US' ), 'A contradicting country is left alone.' );
		$this->assertSame( array( 'city' => 'Athens', 'state' => 'Georgia' ), Venue_Taxonomy::split_city_state( 'Athens, Georgia' ), 'A US state name stays a state.' );
	}

	public function test_new_venue_stores_city_without_its_country_suffix(): void {
		$result  = Venue_Taxonomy::find_or_create_venue( 'Country Suffix Venue ' . uniqid(), array( 'city' => 'Athens, Greece' ) );
		$term_id = (int) $result['term_id'];

		$this->assertTrue( $result['was_created'] );
		$this->assertSame( 'Athens', get_term_meta( $term_id, '_venue_city', true ) );
		$this->assertSame( 'Greece', get_term_meta( $term_id, '_venue_country', true ) );
	}
}
