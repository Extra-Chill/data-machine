<?php
/**
 * Listing venue name variants and same-address rooms (#4292).
 *
 * The regional listings flow kept creating duplicate venue terms for
 * places that already existed: separator and generic-suffix variants, an
 * existing name carrying its own city, a stored city field that disagrees
 * with the stored address, an exact name whose address is formatted
 * differently, and several terms sharing one street address. Each case
 * below is one of those misses, plus the negatives that must stay apart.
 *
 * Fixture names mirror the shapes of the real misses; the source itself is
 * generic and holds no venue names.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use WP_UnitTestCase;
use DataMachineEvents\Core\Venue_Taxonomy;

class VenueTaxonomyNameVariantRulesTest extends WP_UnitTestCase {

	/** @var int[] */
	private array $existing = array();

	public function setUp(): void {
		parent::setUp();
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		$this->existing = $this->termIds();
	}

	public function tearDown(): void {
		foreach ( array_diff( $this->termIds(), $this->existing ) as $term_id ) {
			wp_delete_term( $term_id, 'venue' );
		}
		parent::tearDown();
	}

	// Issue table rows.

	public function test_existing_name_carrying_its_own_city_matches_address_less_listing(): void {
		$boston    = $this->venue( 'Off The Rails Boston', 'Boston', 'MA', '25 School Street' );
		$worcester = $this->venue( 'Off the Rails', 'Worcester', 'MA', '90 Commercial St., Worcester, MA' );

		$identity = Venue_Taxonomy::resolve_venue_identity( 'Off the Rails', array( 'city' => 'Boston', 'state' => 'MA' ) );

		$this->assertSame( 'matched', $identity['match_status'], wp_json_encode( $identity ) );
		$this->assertSame( $boston, (int) $identity['term_id'] );
		$this->assertNotSame( $worcester, (int) $identity['term_id'] );
	}

	public function test_generic_suffix_at_same_address_matches_the_venue_not_its_room(): void {
		$main     = $this->venue( 'Off the Rails', 'Worcester', 'MA', '90 Commercial St., Worcester, MA' );
		$outdoors = $this->venue( 'Off The Rails Outdoors', 'Worcester', 'MA', '90 Commercial Street' );

		$result = Venue_Taxonomy::find_or_create_venue(
			'Off The Rails Music Venue',
			array( 'address' => '90 Commercial St', 'city' => 'Worcester', 'state' => 'MA' )
		);

		$this->assertSame( $main, (int) $result['term_id'], wp_json_encode( $result ) );
		$this->assertNotSame( $outdoors, (int) $result['term_id'] );
		$this->assertFalse( $result['was_created'] );
		$this->assertSame( 'address', $result['matched_via'] );
		$this->assertSame( '', $result['room'], 'A generic suffix is not a room.' );
	}

	public function test_ampersand_and_slash_separators_match(): void {
		$corner = $this->venue( 'Middle East - Corner/Bakery', 'Cambridge', 'MA', '480 Massachusetts Avenue' );
		$this->venue( 'Middle East - Upstairs', 'Cambridge', 'MA', '472 Massachusetts Ave' );
		$this->venue( 'Middle East Restaurant and Club', 'Cambridge', 'MA', '472 Massachusetts Avenue' );

		$identity = Venue_Taxonomy::resolve_venue_identity( 'Middle East - Corner & Bakery', array( 'city' => 'Cambridge', 'state' => 'MA' ) );

		$this->assertSame( 'matched', $identity['match_status'], wp_json_encode( $identity ) );
		$this->assertSame( $corner, (int) $identity['term_id'] );
	}

	public function test_stored_wrong_city_is_reconciled_by_its_own_address(): void {
		$downstairs = $this->venue( 'Middle East - Downstairs', 'Boston', 'MA', '472 Massachusetts Ave, Cambridge, MA 02139' );

		$identity = Venue_Taxonomy::resolve_venue_identity( 'Middle East - Downstairs', array( 'city' => 'Cambridge', 'state' => 'MA' ) );

		$this->assertSame( 'matched', $identity['match_status'], wp_json_encode( $identity ) );
		$this->assertSame( $downstairs, (int) $identity['term_id'] );
	}

	/**
	 * A bare street address names no city, so the stored city field stays
	 * authoritative and the venue is not reconciled.
	 */
	public function test_stored_wrong_city_without_address_city_stays_apart(): void {
		$downstairs = $this->venue( 'Middle East - Downstairs', 'Boston', 'MA', '472 Massachusetts Ave' );

		$identity = Venue_Taxonomy::resolve_venue_identity( 'Middle East - Downstairs', array( 'city' => 'Cambridge', 'state' => 'MA' ) );

		$this->assertNotSame( $downstairs, (int) $identity['term_id'] );
	}

	public function test_leading_article_and_restaurant_and_club_suffix_match(): void {
		$main = $this->venue( 'Middle East Restaurant and Club', 'Cambridge', 'MA', '472 Massachusetts Avenue' );
		$this->venue( 'Middle East - Upstairs', 'Cambridge', 'MA', '472 Massachusetts Ave' );
		$this->venue( 'Middle East - Downstairs', 'Cambridge', 'MA', '472 Massachusetts Ave' );

		$identity = Venue_Taxonomy::resolve_venue_identity( 'The Middle East', array( 'city' => 'Cambridge', 'state' => 'MA' ) );

		$this->assertSame( 'matched', $identity['match_status'], wp_json_encode( $identity ) );
		$this->assertSame( $main, (int) $identity['term_id'] );
	}

	public function test_comma_and_at_room_separators_match(): void {
		$room = $this->venue( 'Crystal Ballroom at Somerville Theatre', 'Somerville', 'MA', '55 Davis Square' );
		$this->venue( 'Crystal Ballroom', 'Portland', 'OR', '1332 West Burnside Street' );

		$identity = Venue_Taxonomy::resolve_venue_identity( 'Crystal Ballroom, Somerville Theatre', array( 'city' => 'Somerville', 'state' => 'MA' ) );

		$this->assertSame( 'matched', $identity['match_status'], wp_json_encode( $identity ) );
		$this->assertSame( $room, (int) $identity['term_id'] );
	}

	public function test_exact_name_with_differently_formatted_address_matches(): void {
		$term_id = $this->venue( 'Palladium Times Square', 'New York City', 'NY', '1515 Broadway, 44th & Broadway' );

		$identity = Venue_Taxonomy::resolve_venue_identity(
			'Palladium Times Square',
			array( 'address' => '44th and Broadway', 'city' => 'New York', 'state' => 'NY' )
		);

		$this->assertSame( 'matched', $identity['match_status'], wp_json_encode( $identity ) );
		$this->assertSame( $term_id, (int) $identity['term_id'] );
	}

	public function test_exact_name_with_intersection_address_does_not_conflict_with_street_address(): void {
		$term_id = $this->venue( 'Fixture Times Hall', 'New York', 'NY', '1515 Broadway Ave' );

		$result = Venue_Taxonomy::find_or_create_venue(
			'Fixture Times Hall',
			array( 'address' => '44th St & Broadway', 'city' => 'New York', 'state' => 'NY' )
		);

		$this->assertSame( $term_id, (int) $result['term_id'], wp_json_encode( $result ) );
		$this->assertFalse( $result['was_created'] );
	}

	public function test_exact_name_with_same_number_on_another_street_stays_separate(): void {
		$term_id = $this->venue( 'Fixture Times Hall', 'New York', 'NY', '1515 Broadway Ave' );

		$result = Venue_Taxonomy::find_or_create_venue(
			'Fixture Times Hall',
			array( 'address' => '1515 Times Sq Plaza', 'city' => 'New York', 'state' => 'NY' )
		);

		$this->assertNotSame( $term_id, (int) $result['term_id'], wp_json_encode( $result ) );
	}

	// Same address + qualifier = event room (correction comment).

	public function test_same_address_qualifier_links_and_reports_room(): void {
		$main = $this->venue( 'Off the Rails', 'Worcester', 'MA', '90 Commercial St., Worcester, MA' );

		$result = Venue_Taxonomy::find_or_create_venue(
			'Off The Rails Outdoors',
			array( 'address' => '90 Commercial Street', 'city' => 'Worcester', 'state' => 'MA' )
		);

		$this->assertSame( $main, (int) $result['term_id'], wp_json_encode( $result ) );
		$this->assertFalse( $result['was_created'] );
		$this->assertSame( 'Outdoors', $result['room'] );
		$this->assertFalse( get_term_by( 'name', 'Off The Rails Outdoors', 'venue' ) );
	}

	public function test_leading_room_qualifier_at_same_address_is_the_room(): void {
		$main = $this->venue( 'Palladium', 'Worcester', 'MA', '261 Main Street' );

		$result = Venue_Taxonomy::find_or_create_venue(
			'Upstairs at the Palladium',
			array( 'address' => '261 Main St', 'city' => 'Worcester', 'state' => 'MA' )
		);

		$this->assertSame( $main, (int) $result['term_id'], wp_json_encode( $result ) );
		$this->assertSame( 'Upstairs', $result['room'] );
	}

	public function test_derive_room_qualifier_rules(): void {
		$this->assertSame( 'Outdoors', Venue_Taxonomy::derive_room_qualifier( 'Off The Rails Outdoors', 'Off the Rails' ) );
		$this->assertSame( 'Upstairs', Venue_Taxonomy::derive_room_qualifier( 'Upstairs at the Palladium', 'Palladium' ) );
		$this->assertSame( '', Venue_Taxonomy::derive_room_qualifier( 'Off The Rails Music Venue', 'Off the Rails' ) );
		$this->assertSame( '', Venue_Taxonomy::derive_room_qualifier( 'Off The Rails Worcester', 'Off the Rails', 'MA', 'Worcester' ) );
		$this->assertSame( '', Venue_Taxonomy::derive_room_qualifier( 'Off the Rails', 'Off the Rails' ) );
		$this->assertSame( '', Venue_Taxonomy::derive_room_qualifier( 'Completely Different Name', 'Off the Rails' ) );
		$this->assertSame( '', Venue_Taxonomy::derive_room_qualifier( 'A Long Evening Of Songs With Palladium', 'Palladium' ) );
	}

	// Negatives.

	public function test_same_name_in_another_city_stays_separate(): void {
		$baltimore = $this->venue( 'Metro', 'Baltimore', 'MD', '1700 N Charles St' );

		$result = Venue_Taxonomy::find_or_create_venue( 'The Metro', array( 'city' => 'Boston', 'state' => 'MA' ) );

		$this->assertNotSame( $baltimore, (int) $result['term_id'], wp_json_encode( $result ) );
	}

	public function test_different_house_number_in_same_city_stays_separate(): void {
		$term_id = $this->venue( 'Fixture Hall', 'Springfield', 'MA', '100 Main St' );

		$result = Venue_Taxonomy::find_or_create_venue(
			'Fixture Hall',
			array( 'address' => '200 Main St', 'city' => 'Springfield', 'state' => 'MA' )
		);

		$this->assertNotSame( $term_id, (int) $result['term_id'], wp_json_encode( $result ) );
		$this->assertTrue( $result['was_created'] );
	}

	public function test_two_exact_variant_key_candidates_do_not_guess(): void {
		$venue_a = $this->venue( 'Fixture Lounge Music Venue', 'Springfield', 'MA' );
		$venue_b = $this->venue( 'Fixture Lounge Bar', 'Springfield', 'MA' );

		$result = Venue_Taxonomy::find_or_create_venue( 'The Fixture Lounge', array( 'city' => 'Springfield', 'state' => 'MA' ) );

		$this->assertNotSame( 'ambiguous', $result['match_status'] );
		$this->assertNotContains( (int) $result['term_id'], array( $venue_a, $venue_b ), wp_json_encode( $result ) );
	}

	public function test_two_exact_variant_key_candidates_at_one_address_do_not_guess(): void {
		$venue_a = $this->venue( 'Fixture Lounge Music Venue', 'Springfield', 'MA', '10 Elm St' );
		$venue_b = $this->venue( 'Fixture Lounge Bar', 'Springfield', 'MA', '10 Elm Street' );

		$identity = Venue_Taxonomy::resolve_venue_identity(
			'The Fixture Lounge',
			array( 'address' => '10 Elm St', 'city' => 'Springfield', 'state' => 'MA' )
		);

		$this->assertNotContains( (int) $identity['term_id'], array( $venue_a, $venue_b ), wp_json_encode( $identity ) );
	}

	public function test_variant_key_normalization(): void {
		$this->assertSame( Venue_Taxonomy::venue_variant_key( 'Off The Rails Boston', 'MA', 'Boston' ), Venue_Taxonomy::venue_variant_key( 'Off the Rails', 'MA', 'Boston' ) );
		$this->assertSame( Venue_Taxonomy::venue_variant_key( 'Middle East - Corner/Bakery' ), Venue_Taxonomy::venue_variant_key( 'Middle East - Corner & Bakery' ) );
		$this->assertSame( Venue_Taxonomy::venue_variant_key( 'Middle East Restaurant and Club' ), Venue_Taxonomy::venue_variant_key( 'The Middle East' ) );
		$this->assertSame( Venue_Taxonomy::venue_variant_key( 'Off The Rails Music Venue' ), Venue_Taxonomy::venue_variant_key( 'Off the Rails' ) );
		// A generic word is kept when the rest would not stay distinctive.
		$this->assertSame( 'joes bar', Venue_Taxonomy::venue_variant_key( "Joe's Bar" ) );
		$this->assertSame( 'museum bar', Venue_Taxonomy::venue_variant_key( 'Museum Bar' ) );
	}

	/** @return int[] */
	private function termIds(): array {
		return array_map(
			'intval',
			(array) get_terms(
				array(
					'taxonomy'   => 'venue',
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			)
		);
	}

	private function venue( string $name, string $city, string $state, string $address = '' ): int {
		$result = wp_insert_term( $name, 'venue' );
		$this->assertNotWPError( $result );
		$term_id = (int) $result['term_id'];
		update_term_meta( $term_id, Venue_Taxonomy::$meta_fields['city'], $city );
		update_term_meta( $term_id, Venue_Taxonomy::$meta_fields['state'], $state );
		if ( '' !== $address ) {
			update_term_meta( $term_id, Venue_Taxonomy::$meta_fields['address'], $address );
		}

		return $term_id;
	}
}
