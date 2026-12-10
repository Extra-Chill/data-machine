<?php
/**
 * Forced re-geocode must not destroy existing location data (#903).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use WP_UnitTestCase;
use DataMachineEvents\Abilities\GeocodingAbilities;
use DataMachineEvents\Core\Venue_Taxonomy;

class GeocodeVenuesForceTest extends WP_UnitTestCase {

	private int $term_id = 0;
	private string $pin = '';
	private string $city = '';

	/** @var callable|null */
	private $http_filter = null;

	public function setUp(): void {
		parent::setUp();
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}

		$created = wp_insert_term( 'Force Geocode Venue ' . uniqid(), 'venue' );
		$this->assertNotWPError( $created );
		$this->term_id = (int) $created['term_id'];
		update_term_meta( $this->term_id, '_venue_address', '14th & Curtis Streets ' . uniqid() );
		$this->city = 'Denver ' . uniqid();
		$this->pin  = '35.2425' . $this->term_id . ',-80.8274';
		update_term_meta( $this->term_id, '_venue_city', $this->city );
		update_term_meta( $this->term_id, '_venue_state', 'CO' );
		update_term_meta( $this->term_id, '_venue_country', 'US' );
		update_term_meta( $this->term_id, '_venue_coordinates', $this->pin );
		update_term_meta( $this->term_id, '_venue_timezone', 'America/Denver' );
	}

	public function tearDown(): void {
		global $wpdb;
		if ( $this->http_filter ) {
			remove_filter( 'pre_http_request', $this->http_filter, 10 );
		}
		wp_delete_term( $this->term_id, 'venue' );
		$wpdb->query( 'SET autocommit = 0' );
		$wpdb->query( 'START TRANSACTION' );
		parent::tearDown();
	}

	public function test_failed_forced_regeocode_keeps_existing_location(): void {
		$this->respond( array(), 'US-CO' );

		$result = ( new GeocodingAbilities() )->executeGeocodeVenues(
			array(
				'venue_id' => $this->term_id,
				'force'    => true,
				'limit'    => 1,
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( $this->pin, get_term_meta( $this->term_id, '_venue_coordinates', true ) );
		$this->assertSame( 'America/Denver', get_term_meta( $this->term_id, '_venue_timezone', true ) );
	}

	public function test_successful_forced_regeocode_replaces_coordinates_and_rederives_timezone(): void {
		$this->respond(
			array(
				array(
					'lat'          => '39.7578278',
					'lon'          => '-104.9794522',
					'display_name' => 'Denver',
					'address'      => array(
						'country_code'   => 'us',
						'ISO3166-2-lvl4' => 'US-CO',
					),
				),
			)
		);

		( new GeocodingAbilities() )->executeGeocodeVenues(
			array(
				'venue_id' => $this->term_id,
				'force'    => true,
				'limit'    => 1,
			)
		);

		$this->assertSame( '39.7578278,-104.9794522', get_term_meta( $this->term_id, '_venue_coordinates', true ) );
		$this->assertSame( 'America/Denver', get_term_meta( $this->term_id, '_venue_timezone', true ) );
	}

	public function test_wrong_state_pin_falls_back_to_city_centroid_and_rederives_timezone(): void {
		update_term_meta( $this->term_id, '_venue_timezone', 'America/New_York' );
		$this->respond( array(), 'US-NC', 'US-CO' );

		$this->assertTrue( Venue_Taxonomy::maybe_geocode_venue( $this->term_id, true ) );
		$this->assertSame( '39.7392,-104.9847', get_term_meta( $this->term_id, '_venue_coordinates', true ) );
		$this->assertSame( 'America/Denver', get_term_meta( $this->term_id, '_venue_timezone', true ) );
	}

	public function test_wrong_state_pin_rejects_out_of_state_centroid(): void {
		$this->respond( array(), 'US-NC', 'US-TX' );

		$this->assertFalse( Venue_Taxonomy::maybe_geocode_venue( $this->term_id, true ) );
		$this->assertSame( $this->pin, get_term_meta( $this->term_id, '_venue_coordinates', true ) );
		$this->assertSame( 'America/Denver', get_term_meta( $this->term_id, '_venue_timezone', true ) );
	}

	private function respond( array $body, string $pin_state = '', string $centroid_state = '' ): void {
		$centroid_query    = $this->city . ', CO';
		$this->http_filter = static function ( $preempt, $args, $url ) use ( $body, $pin_state, $centroid_state, $centroid_query ) {
			if ( ! str_contains( (string) $url, 'openstreetmap.org' ) && ! str_contains( (string) $url, 'geonames.org' ) ) {
				return $preempt;
			}
			if ( str_contains( (string) $url, 'geonames.org' ) ) {
				return new \WP_Error( 'blocked', 'No GeoNames in tests.' );
			}
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $params );
			if ( '/reverse' === wp_parse_url( $url, PHP_URL_PATH ) ) {
				$body = array( 'address' => array( 'ISO3166-2-lvl4' => $pin_state, 'country_code' => 'us' ) );
			} elseif ( $centroid_query === ( $params['q'] ?? '' ) && '' !== $centroid_state ) {
				$body = array(
					array(
						'lat'     => '39.7392',
						'lon'     => '-104.9847',
						'address' => array( 'ISO3166-2-lvl4' => $centroid_state, 'country_code' => 'us' ),
					),
				);
			}

			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( $body ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $this->http_filter, 10, 3 );
	}
}
