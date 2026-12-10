<?php
/**
 * Tests for the dry-run-by-default venue pin audit.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Cli\Check\CheckVenuePinsCommand;
use DataMachineEvents\Core\Venue_Taxonomy;
use WP_UnitTestCase;

class CheckVenuePinsCommandTest extends WP_UnitTestCase {

	private int $term_id = 0;

	public function setUp(): void {
		parent::setUp();
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}

		$term = wp_insert_term( 'Venue pin audit ' . uniqid(), 'venue' );
		$this->assertNotWPError( $term );
		$this->term_id = (int) $term['term_id'];
	}

	public function tearDown(): void {
		global $wpdb;
		wp_delete_term( $this->term_id, 'venue' );
		$wpdb->query( 'SET autocommit = 0' );
		$wpdb->query( 'START TRANSACTION' );
		parent::tearDown();
	}

	public function test_audit_reports_mismatch_and_only_repairs_on_apply(): void {
		$term_id = $this->term_id;
		$old_pin = '35.2425' . wp_rand( 10000, 99999 ) . ',-80.8274';
		update_term_meta( $term_id, '_venue_coordinates', $old_pin );
		update_term_meta( $term_id, '_venue_city', 'Glenside ' . uniqid() );
		update_term_meta( $term_id, '_venue_state', 'PA' );
		update_term_meta( $term_id, '_venue_country', 'US' );

		$reverse_calls = 0;
		$search_calls  = 0;
		$mock          = static function ( $preempt, $args, $url ) use ( &$reverse_calls, &$search_calls ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( 'api.geonames.org' === $host || 'secure.geonames.org' === $host ) {
				return new \WP_Error( 'blocked', 'No GeoNames in tests.' );
			}
			if ( 'nominatim.openstreetmap.org' !== $host ) {
				return $preempt;
			}

			if ( '/reverse' === wp_parse_url( $url, PHP_URL_PATH ) ) {
				++$reverse_calls;
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $params );
				$state = '40.1064' === ( $params['lat'] ?? '' ) ? 'Pennsylvania' : 'North Carolina';
				$body  = array( 'address' => array( 'country_code' => 'us', 'state' => $state ) );
			} else {
				++$search_calls;
				$body = array(
					array(
						'lat'     => '40.1064',
						'lon'     => '-75.1468',
						'address' => array( 'country_code' => 'us', 'ISO3166-2-lvl4' => 'US-PA' ),
					),
				);
			}

			return array(
				'body'     => wp_json_encode( $body ),
				'response' => array( 'code' => 200 ),
			);
		};
		add_filter( 'pre_http_request', $mock, 10, 3 );

		try {
			$rows = $this->run_command( $term_id );
			$this->assertCount( 1, $rows );
			$this->assertSame( 'mismatch', $rows[0]['status'] );
			$this->assertSame( 'would_repair', $rows[0]['action'] );
			$this->assertSame( $old_pin, get_term_meta( $term_id, '_venue_coordinates', true ) );
			$this->assertSame( 0, $search_calls );

			$rows = $this->run_command( $term_id, array( 'apply' => true ) );
			$this->assertSame( 'repaired', $rows[0]['action'] );
			$this->assertSame( '40.1064,-75.1468', get_term_meta( $term_id, '_venue_coordinates', true ) );
			$this->assertSame( 1, $reverse_calls, 'Apply should reuse the cached reverse lookup.' );
			$this->assertSame( 1, $search_calls );
			$this->assertSame( array(), $this->run_command( $term_id, array( 'apply' => true ) ) );
			$this->assertSame( 1, $search_calls, 'An in-region pin must not be re-geocoded.' );
		} finally {
			remove_filter( 'pre_http_request', $mock, 10 );
		}
	}

	private function run_command( int $term_id, array $options = array() ): array {
		ob_start();
		try {
			( new CheckVenuePinsCommand() )( array(), $options + array( 'venue-id' => $term_id, 'format' => 'json' ) );
			return json_decode( ob_get_contents(), true, 512, JSON_THROW_ON_ERROR );
		} finally {
			ob_end_clean();
		}
	}
}
