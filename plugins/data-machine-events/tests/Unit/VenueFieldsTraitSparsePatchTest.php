<?php
/**
 * VenueFieldsTrait settings save tests.
 *
 * Sparse patches must not wipe stored venue meta (#769), and a settings
 * payload for a different venue must not overwrite a pinned term (#4468).
 *
 * @package DataMachineEvents\Tests\Unit
 * @since 0.57.1
 */

namespace DataMachineEvents\Tests\Unit;

use WP_UnitTestCase;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Steps\EventImport\Handlers\SingleRecurring\SingleRecurringSettings;

class VenueFieldsTraitSparsePatchTest extends WP_UnitTestCase {
	/** @var int[] */
	private array $existing_venue_ids = array();

	public function setUp(): void {
		parent::setUp();
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		// Ensure venue taxonomy is registered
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
		add_filter( 'pre_http_request', array( $this, 'block_http' ) );
	}

	public function tearDown(): void {
		global $wpdb;
		remove_filter( 'pre_http_request', array( $this, 'block_http' ) );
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
	 * Create a fully populated venue term with unique identity so
	 * find_or_create_venue() cannot match a leftover term from another test.
	 */
	private function create_populated_venue(): int {
		$uniq   = uniqid( 'sparse' );
		$result = Venue_Taxonomy::find_or_create_venue(
			'Sparse Patch Venue ' . $uniq,
			array(
				'address'       => $uniq . ' Main St',
				'city'          => 'Charleston',
				'state'         => 'SC',
				'zip'           => '29403',
				'country'       => 'US',
				'phone'         => '843-555-1234',
				'website'       => 'https://example.com/venue',
				'ticketing_url' => 'https://tickets.example.com/venue',
				'capacity'      => 500,
			)
		);

		$this->assertIsInt( $result['term_id'] ?? null );

		return (int) $result['term_id'];
	}

	/**
	 * Snapshot the address-related venue meta fields for a term.
	 *
	 * @return array<string,mixed>
	 */
	private function get_venue_meta( int $term_id ): array {
		$meta = array();
		foreach ( array( 'address', 'city', 'state', 'zip', 'country', 'phone', 'website', 'ticketing_url', 'capacity' ) as $field ) {
			$meta[ $field ] = get_term_meta( $term_id, '_venue_' . $field, true );
		}

		return $meta;
	}

	public function test_sparse_venue_patch_leaves_existing_venue_meta_untouched() {
		$term_id = $this->create_populated_venue();
		$before  = $this->get_venue_meta( $term_id );

		$sanitized = SingleRecurringSettings::sanitize(
			array(
				'event_title' => 'Test Event',
				'venue'       => (string) $term_id,
			)
		);

		$this->assertSame( $before, $this->get_venue_meta( $term_id ) );
		$this->assertEquals( (string) $term_id, $sanitized['venue'] ?? '' );
	}

	public function test_sparse_patch_with_single_venue_field_updates_only_that_field() {
		$term_id = $this->create_populated_venue();
		$before  = $this->get_venue_meta( $term_id );

		$sanitized = SingleRecurringSettings::sanitize(
			array(
				'venue'       => (string) $term_id,
				'venue_phone' => '843-555-9999',
			)
		);

		$after = $this->get_venue_meta( $term_id );
		$this->assertSame( '843-555-9999', $after['phone'] );
		$this->assertSame( $before['address'], $after['address'] );
		$this->assertSame( $before['city'], $after['city'] );
		$this->assertSame( $before['state'], $after['state'] );
		$this->assertSame( $before['zip'], $after['zip'] );
		$this->assertSame( $before['country'], $after['country'] );
		$this->assertSame( $before['website'], $after['website'] );
		$this->assertSame( $before['ticketing_url'], $after['ticketing_url'] );
		$this->assertSame( $before['capacity'], $after['capacity'] );
		$this->assertEquals( (string) $term_id, $sanitized['venue'] ?? '' );
	}

	public function test_full_object_with_changed_address_still_updates_address() {
		$term_id = $this->create_populated_venue();
		$before  = $this->get_venue_meta( $term_id );

		$full_settings = array(
			'venue'               => (string) $term_id,
			'venue_name'          => '',
			'venue_address'       => 'Changed Address 456 Ave',
			'venue_city'          => $before['city'],
			'venue_state'         => $before['state'],
			'venue_zip'           => $before['zip'],
			'venue_country'       => $before['country'],
			'venue_phone'         => $before['phone'],
			'venue_website'       => $before['website'],
			'venue_ticketing_url' => $before['ticketing_url'],
			'venue_capacity'      => '500',
		);

		SingleRecurringSettings::sanitize( $full_settings );

		$after = $this->get_venue_meta( $term_id );
		$this->assertSame( 'Changed Address 456 Ave', $after['address'] );
		$this->assertSame( $before['city'], $after['city'] );
		$this->assertSame( $before['phone'], $after['phone'] );
	}

	public function block_http(): \WP_Error {
		return new \WP_Error( 'http_blocked', 'No network in venue settings tests.' );
	}

	/**
	 * @dataProvider conflicting_venue_settings
	 */
	public function test_conflicting_settings_do_not_overwrite_pinned_venue( array $settings, string $reason ): void {
		$term_id = $this->create_national();
		$before  = $this->get_venue_meta( $term_id );
		$logs    = array();
		$spy     = static function ( $level, $message, $context = array() ) use ( &$logs ) {
			if ( 'warning' === $level && isset( $context['conflict'] ) ) {
				$logs[] = $context;
			}
		};
		add_action( 'datamachine_log', $spy, 10, 3 );
		try {
			$sanitized = SingleRecurringSettings::sanitize( $settings + array( 'venue' => (string) $term_id ) );
		} finally {
			remove_action( 'datamachine_log', $spy, 10 );
		}

		$this->assertSame( (string) $term_id, $sanitized['venue'] );
		$this->assertSame( $before, $this->get_venue_meta( $term_id ) );
		$this->assertSame( array( array( 'venue_term_id' => (string) $term_id, 'conflict' => $reason ) ), $logs );
	}

	public static function conflicting_venue_settings(): array {
		return array(
			'flow 1246 pinned to Richmond' => array(
				array(
					'venue_name'    => 'The Venue at International Club',
					'venue_address' => '1560 International Club Boulevard',
					'venue_city'    => 'Murrells Inlet',
					'venue_state'   => 'SC',
					'venue_zip'     => '29576',
					'venue_website' => 'https://internationalclubgolf.com/the-venue/',
				),
				'state',
			),
			'same name but different state' => array(
				array( 'venue_name' => 'The National', 'venue_state' => 'SC' ),
				'state',
			),
			'state in city suffix' => array(
				array( 'venue_name' => 'The National', 'venue_city' => 'Murrells Inlet, SC' ),
				'state',
			),
			'different country alone' => array(
				array( 'venue_country' => 'CA' ),
				'country',
			),
			'different city and street in same state' => array(
				array( 'venue_city' => 'Norfolk', 'venue_address' => '317 Monticello Avenue', 'venue_state' => 'VA' ),
				'city_and_street',
			),
			'different name without geographic conflict' => array(
				array( 'venue_name' => 'The Venue at International Club', 'venue_website' => 'https://internationalclubgolf.com/the-venue/' ),
				'name',
			),
		);
	}

	public function test_same_venue_corrections_update_pinned_venue(): void {
		$term_id = $this->create_national();

		$sanitized = SingleRecurringSettings::sanitize(
			array(
				'venue'         => (string) $term_id,
				'venue_name'    => 'The National - Richmond',
				'venue_address' => '708 E Broad St',
				'venue_city'    => 'Richmond',
				'venue_state'   => 'Virginia',
				'venue_zip'     => '23219',
				'venue_country' => 'United States',
				'venue_phone'   => '804-612-1900',
			)
		);

		$after = $this->get_venue_meta( $term_id );
		$this->assertSame( (string) $term_id, $sanitized['venue'] );
		$this->assertSame( '708 E Broad St', $after['address'] );
		$this->assertSame( '23219', $after['zip'] );
		$this->assertSame( '804-612-1900', $after['phone'] );
		$this->assertSame( 'https://thenationalva.com', $after['website'] );
	}

	public function test_city_correction_at_the_same_street_is_allowed(): void {
		$term_id = $this->create_national();
		update_term_meta( $term_id, '_venue_city', 'Richmod' );

		SingleRecurringSettings::sanitize(
			array(
				'venue'         => (string) $term_id,
				'venue_address' => '708 E Broad St',
				'venue_city'    => 'Richmond',
			)
		);

		$this->assertSame( 'Richmond', get_term_meta( $term_id, '_venue_city', true ) );
	}

	public function test_settings_fill_pinned_venue_without_geography(): void {
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'venue', 'name' => 'The Venue at International Club' ) );

		$sanitized = SingleRecurringSettings::sanitize(
			array(
				'venue'         => (string) $term_id,
				'venue_name'    => 'The Venue at International Club',
				'venue_address' => '1560 International Club Boulevard',
				'venue_city'    => 'Murrells Inlet',
				'venue_state'   => 'SC',
				'venue_website' => 'https://internationalclubgolf.com/the-venue/',
			)
		);

		$after = $this->get_venue_meta( $term_id );
		$this->assertSame( (string) $term_id, $sanitized['venue'] );
		$this->assertSame( '1560 International Club Boulevard', $after['address'] );
		$this->assertSame( 'Murrells Inlet', $after['city'] );
		$this->assertSame( 'SC', $after['state'] );
		$this->assertSame( 'https://internationalclubgolf.com/the-venue/', $after['website'] );
	}

	private function create_national(): int {
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'venue', 'name' => 'The National' ) );
		foreach ( array(
			'address' => '708 East Broad Street',
			'city'    => 'Richmond',
			'state'   => 'VA',
			'zip'     => '23218',
			'country' => 'US',
			'website' => 'https://thenationalva.com',
		) as $field => $value ) {
			update_term_meta( $term_id, '_venue_' . $field, $value );
		}

		return $term_id;
	}

	public function test_empty_input_sanitizes_to_no_venue_keys() {
		$sanitized = SingleRecurringSettings::sanitize( array() );

		$this->assertArrayNotHasKey( 'venue', $sanitized );
		$this->assertArrayNotHasKey( 'venue_address', $sanitized );
		$this->assertArrayNotHasKey( 'venue_phone', $sanitized );
		$this->assertArrayNotHasKey( 'venue_capacity', $sanitized );
	}
}
