<?php
/**
 * Feeds whose location is only a non-US street address (extrachill#3211).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

require_once __DIR__ . '/EventUpsertTestCase.php';

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\EngineData;
use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Abilities\VenueAbilities;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\VenueSourceAliases;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\IcsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\StructuredDataProcessor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper;

class VenueStreetNameTest extends EventUpsertTestCase {

	private const FEED_URL = 'https://example.com/feed/ical';
	private const VENTI    = 'Lepeniotou 20, Athina 105 54, Greece';
	private const BLONDE   = 'Persefonis 29, Athina 118 54, Greece';

	private string $flow_step_id;

	public function setUp(): void {
		parent::setUp();
		$this->flow_step_id = 'street-name-' . wp_generate_uuid4();
		( new ProcessedItems() )->create_table();
	}

	public function tearDown(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . ProcessedItems::TABLE_NAME, array( 'flow_step_id' => $this->flow_step_id ), array( '%s' ) );
		parent::tearDown();
	}

	private function venue( string $name, string $address, string $city = 'Athens, Greece', string $country = '' ): int {
		$term = wp_insert_term( $name, 'venue' );
		$this->assertNotWPError( $term );
		foreach ( array_filter( compact( 'address', 'city', 'country' ) ) as $field => $value ) {
			update_term_meta( $term['term_id'], Venue_Taxonomy::$meta_fields[ $field ], $value );
		}
		return (int) $term['term_id'];
	}

	private function venti(): int {
		return $this->venue( 'Venti Club', 'Lepeniotou 20, Psyrri, Athens' );
	}

	private function blonde(): int {
		return $this->venue( 'Dirty Blonde Loft', 'Persefonis 29, Gazi' );
	}

	/** Import one feed event through the extractor and the scraper's processor. */
	private function import( string $location, array $config = array(), string $title = 'International Party' ): array {
		$ics    = implode(
			"\r\n",
			array(
				'BEGIN:VCALENDAR',
				'VERSION:2.0',
				'PRODID:-//Test//Test//EN',
				'X-WR-TIMEZONE:Europe/Athens',
				'BEGIN:VEVENT',
				'UID:party-1@example.com',
				'SUMMARY:' . $title,
				'DTSTART;TZID=Europe/Athens:' . gmdate( 'Ymd', strtotime( '+14 days' ) ) . 'T230000',
				'LOCATION:' . str_replace( ',', '\\,', $location ),
				'END:VEVENT',
				'END:VCALENDAR',
				'',
			)
		);
		$events = ( new IcsExtractor() )->extract( $ics, self::FEED_URL );
		$this->assertCount( 1, $events );
		$result = ( new StructuredDataProcessor( new UniversalWebScraper() ) )->process(
			$events,
			'ics_feed',
			self::FEED_URL,
			$config,
			ExecutionContext::fromFlow( 251, 1377, $this->flow_step_id, null, 'universal_web_scraper' )
		);
		$this->assertNotNull( $result );
		return $result['items'];
	}

	private function imported_venue( array $items ): string {
		$this->assertCount( 1, $items );
		return (string) json_decode( $items[0]['content'], true )['event']['venue'];
	}

	private function upsert_item( array $item ): array {
		$event                    = array_merge( json_decode( $item['content'], true )['event'], $item['metadata']['_engine_data'] );
		$event['source_identity'] = EventIdentity::sourceIdentity(
			array(
				'source'    => 'universal_web_scraper',
				'source_id' => $item['metadata']['item_identifier'],
			),
			new EngineData( $event, 0 )
		);
		return $this->invoke_upsert( $event );
	}

	private function resolved( string $name, array $data ): ?int {
		return Venue_Taxonomy::resolve_venue_identity( $name, $data )['term_id'];
	}

	public function test_feed_locations_resolve_to_the_venues_at_those_addresses(): void {
		$venti  = $this->venti();
		$blonde = $this->blonde();

		$this->assertSame( 'Venti Club', $this->imported_venue( $this->import( self::VENTI ) ) );
		$this->assertSame( 'Dirty Blonde Loft', $this->imported_venue( $this->import( self::BLONDE ) ) );

		$result = Venue_Taxonomy::find_or_create_venue( 'Lepeniotou 20', array( 'address' => 'Athina 105 54, Greece' ) );
		$this->assertSame( $venti, $result['term_id'] );
		$this->assertFalse( $result['was_created'] );
		$this->assertSame( 'street_name', $result['matched_via'] );
		$this->assertSame( $blonde, $this->resolved( 'Persefonis 29', array( 'address' => 'Athina 118 54, Greece' ) ) );
		$this->assertSame( 'Lepeniotou 20, Psyrri, Athens', get_term_meta( $venti, '_venue_address', true ) );
	}

	public function test_configured_venue_accepts_its_own_street_address_only(): void {
		$config = array( 'venue' => (string) $this->venti() );
		$this->blonde();

		$this->assertSame( 'Venti Club', $this->imported_venue( $this->import( self::VENTI, $config ) ) );
		foreach ( array(
			self::BLONDE,
			'Lepeniotou 22, Athina 105 54, Greece',
			'Lepeniotou 20, Thessaloniki 546 24, Greece',
			'Lepeniotou, Athina 105 54, Greece',
			'Gagarin 205, Athina 104 46, Greece',
		) as $location ) {
			$this->assertSame( array(), $this->import( $location, $config ), $location );
		}
	}

	public function test_configured_venue_without_a_term_accepts_its_street_address(): void {
		$config = array(
			'venue_name'    => 'Venti Club',
			'venue_address' => 'Lepeniotou 20',
			'venue_city'    => 'Athens',
			'venue_country' => 'GR',
		);
		$this->assertSame( 'Venti Club', $this->imported_venue( $this->import( self::VENTI, $config ) ) );
		$this->assertSame( array(), $this->import( self::BLONDE, $config ) );
	}

	public function test_same_night_event_matches_the_existing_submission(): void {
		$venti   = $this->venti();
		$created = $this->invoke_upsert(
			array(
				'title'     => 'International Party',
				'startDate' => gmdate( 'Y-m-d', strtotime( '+14 days' ) ),
				'startTime' => '23:00',
				'venue'     => 'Venti Club',
			)
		);
		$this->assertTrue( $created['success'], wp_json_encode( $created ) );

		$imported = $this->upsert_item( $this->import( self::VENTI )[0] );

		$this->assertTrue( $imported['success'], wp_json_encode( $imported ) );
		$this->assertSame( $created['data']['post_id'], $imported['data']['post_id'] );
		$this->assertSame( 1, $this->countEventsWithTitle( 'International Party' ) );
		$this->assertSame( array( $venti ), wp_get_object_terms( $imported['data']['post_id'], 'venue', array( 'fields' => 'ids' ) ) );
		$this->assertFalse( get_term_by( 'name', 'Lepeniotou 20', 'venue' ) );
	}

	/** The first import used the street name; its trash and history must not block this one. */
	public function test_trashed_and_processed_street_name_import_does_not_block_reimport(): void {
		$before = $this->import( self::VENTI )[0];
		$old    = $this->upsert_item( $before );
		$this->assertTrue( $old['success'], wp_json_encode( $old ) );
		( new ProcessedItems() )->add_processed_item( $this->flow_step_id, 'universal_web_scraper', $before['metadata']['item_identifier'], 1 );
		$old_id = (int) $old['data']['post_id'];
		$street = get_term_by( 'name', 'Lepeniotou 20', 'venue' );
		$this->assertInstanceOf( \WP_Term::class, $street );
		wp_trash_post( $old_id );
		wp_delete_term( $street->term_id, 'venue' );
		$this->venti();

		$after = $this->import( self::VENTI )[0];
		$this->assertNotSame( $before['metadata']['item_identifier'], $after['metadata']['item_identifier'] );
		$new = $this->upsert_item( $after );
		$this->assertTrue( $new['success'], wp_json_encode( $new ) );
		$this->assertNotSame( $old_id, (int) $new['data']['post_id'] );
		$this->assertSame( 'trash', get_post_status( $old_id ) );
	}

	public function test_operator_alias_matches_the_feed_payload(): void {
		// The stored address gives no street, so only the alias can match.
		$term_id = $this->venue( 'Venti Club', 'Psyrri' );
		$alias   = VenueSourceAliases::add( $term_id, 'fingerprint:Lepeniotou 20|Athina 105 54, Greece' );

		$this->assertSame( 'fingerprint:lepeniotou 20|athina 105 54 greece', $alias );
		$this->assertSame( $alias, VenueSourceAliases::normalize( $alias ) );
		$this->assertSame( 'Venti Club', $this->imported_venue( $this->import( self::VENTI ) ) );
		$this->assertNull( $this->resolved( 'Lepeniotou 22', array( 'address' => 'Athina 105 54, Greece' ) ) );
	}

	/** @dataProvider unmatchable_aliases */
	public function test_alias_that_can_never_match_is_rejected( string $alias ): void {
		$term_id = $this->venti();
		$result  = ( new VenueAbilities() )->executeUpdateVenueSourceAliases(
			array(
				'venue' => (string) $term_id,
				'add'   => array( $alias ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'venue_alias_unmatchable', $result->get_error_code() );
		$this->assertSame( array(), VenueSourceAliases::get( $term_id ) );
	}

	public static function unmatchable_aliases(): array {
		return array(
			'bare name with a city'  => array( 'fingerprint:Venti Club|Athina 105 54, Greece' ),
			'street without number'  => array( 'fingerprint:Lepeniotou|Athina 105 54, Greece' ),
			'city only'              => array( 'fingerprint:Athina 105|Greece' ),
			'street without country' => array( 'fingerprint:Lepeniotou 20|Athina' ),
			'US city'                => array( 'fingerprint:Studio 54|New York, NY' ),
			'number is a postcode'   => array( 'fingerprint:Venti Club|10115 Berlin, Germany' ),
			'empty place'            => array( 'fingerprint:Lepeniotou 20| ' ),
		);
	}

	public function test_normalized_us_fingerprint_is_still_accepted(): void {
		foreach ( array( '8504 S Congress Ave', '100 West Street', '301 W. Bagdad Avenue' ) as $address ) {
			$fingerprint = VenueSourceAliases::fingerprint( 'Some Club', $address );
			$this->assertNotSame( '', $fingerprint );
			$this->assertSame( $fingerprint, VenueSourceAliases::normalize( $fingerprint ) );
		}
	}

	public function test_unmatchable_alias_saved_earlier_can_be_removed(): void {
		$term_id = $this->venti();
		$alias   = 'fingerprint:Venti Club|Athina';
		add_term_meta( $term_id, VenueSourceAliases::META_KEY, $alias );

		$result = ( new VenueAbilities() )->executeUpdateVenueSourceAliases(
			array(
				'venue'  => (string) $term_id,
				'remove' => array( $alias ),
			)
		);
		$this->assertIsArray( $result );
		$this->assertSame( array( $alias ), $result['removed'] );
		$this->assertSame( array(), $result['source_aliases'] );
	}

	public function test_automatic_match_needs_street_number_and_place(): void {
		$this->venti();
		$this->venue( 'Austin Club', '20 Congress Ave', 'Austin', 'US' );

		$greece = array( 'address' => 'Athina 105 54, Greece' );
		$this->assertNull( $this->resolved( 'Lepeniotou', $greece ), 'Street name alone.' );
		$this->assertNull( $this->resolved( 'Lepeniotou 2', $greece ), 'Other house number.' );
		$this->assertNull( $this->resolved( 'Lepeniotou 20', array() ), 'No place.' );
		$this->assertNull( $this->resolved( 'Lepeniotou 20', array( 'address' => 'Greece' ) ), 'No city.' );
		$this->assertNull( $this->resolved( 'Lepeniotou 20', array( 'address' => 'Thessaloniki 546 24, Greece' ) ), 'Other city.' );
		$this->assertNull( $this->resolved( 'Lepeniotou 20', array( 'address' => 'Athens, GA 30601' ) ), 'Athens, Georgia.' );
		$this->assertNull( $this->resolved( '20 Congress Ave', array( 'city' => 'Austin', 'state' => 'TX', 'country' => 'US' ) ), 'US matching is unchanged.' );
		$this->assertNull(
			$this->resolved(
				'Lepeniotou 20',
				$greece + array( 'city' => 'Athens', Venue_Taxonomy::UNVERIFIED_FIELDS_KEY => array( 'address', 'city' ) )
			),
			'Guessed location.'
		);
	}

	public function test_venue_stored_without_a_city_needs_the_same_country(): void {
		$term_id = $this->venue( 'Dirty Blonde Loft', 'Persefonis 29, Gazi', '', 'Greece' );
		$this->assertSame( $term_id, $this->resolved( 'Persefonis 29', array( 'address' => 'Athina 118 54, Greece' ) ) );

		delete_term_meta( $term_id, '_venue_country' );
		$this->assertNull( $this->resolved( 'Persefonis 29', array( 'address' => 'Athina 118 54, Greece' ) ) );
	}

	public function test_two_venues_at_the_address_are_ambiguous(): void {
		$this->venti();
		$this->venue( 'Upstairs Bar', 'Lepeniotou 20', 'Athens', 'Greece' );

		$this->assertNull( $this->resolved( 'Lepeniotou 20', array( 'address' => 'Athina 105 54, Greece' ) ) );
	}
}
