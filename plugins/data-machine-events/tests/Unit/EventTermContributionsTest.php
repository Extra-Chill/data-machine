<?php
/**
 * Extension points another plugin uses to match events and contribute terms.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Abilities\UpcomingCountAbilities;
use DataMachineEvents\Core\DuplicateDetection\EventDuplicateStrategy;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventTermContributions;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\FestivalTermDefaults;
use DataMachineEvents\Core\Venue_Taxonomy;
use const DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY;

require_once __DIR__ . '/EventUpsertTestCase.php';

/** Tests the contracts described in docs/event-upsert-system.md. */
class EventTermContributionsTest extends EventUpsertTestCase {

	private const LOCATION = array(
		'city'  => 'Example City',
		'state' => 'SC',
	);

	private int $venue;

	/** Register the taxonomies and the venue used by these tests. */
	public function setUp(): void {
		parent::setUp();
		// `sort` makes core store the billing order these tests assert.
		register_taxonomy( 'artist', Event_Post_Type::POST_TYPE, array( 'sort' => true ) );
		register_taxonomy( 'festival', Event_Post_Type::POST_TYPE );
		register_taxonomy( 'example_series', Event_Post_Type::POST_TYPE );
		$this->venue = $this->make_venue( 'Example Hall' );
	}

	/** Leave the shared taxonomies as other tests expect them. */
	public function tearDown(): void {
		unregister_taxonomy( 'example_series' );
		register_taxonomy( 'artist', Event_Post_Type::POST_TYPE );
		parent::tearDown();
	}

	/** Create a venue in the example city. */
	private function make_venue( string $name, string $city = 'Example City' ): int {
		$id = (int) wp_insert_term( $name, 'venue', array( 'slug' => sanitize_title( $name . ' ' . $city ) ) )['term_id'];
		update_term_meta( $id, '_venue_city', $city );
		update_term_meta( $id, '_venue_state', 'SC' );
		return $id;
	}

	/** Term names of an event in one taxonomy. */
	private function names( int $post_id, string $taxonomy, array $args = array() ): array {
		return wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'names' ) + $args );
	}

	/** Event parameters for an import at a venue. */
	private function import( string $title, string $venue, array $extra = array() ): array {
		return array_merge(
			array(
				'title'      => $title,
				'startDate'  => self::future_year() . '-06-12',
				'startTime'  => '20:00',
				'venue'      => $venue,
				'venueCity'  => 'Example City',
				'venueState' => 'SC',
				'performer'  => 'Example Performer',
			),
			$extra
		);
	}

	/** Remove the plugin's own festival callbacks. */
	private function remove_festival_defaults(): void {
		$this->assertTrue( remove_filter( 'data_machine_events_parse_venue_name', array( FestivalTermDefaults::class, 'parseVenueName' ) ) );
		$this->assertTrue( remove_filter( 'data_machine_events_multi_valued_taxonomies', array( FestivalTermDefaults::class, 'multiValuedTaxonomies' ) ) );
	}

	/** Create the event an outside strategy matches. */
	private function make_series(): int {
		$id = self::factory()->post->create(
			array(
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Example Series Opening',
				'post_content' => 'Canonical description',
			)
		);
		wp_set_object_terms( $id, array( $this->venue ), 'venue' );
		wp_set_object_terms( $id, array( 'Second Billed', 'First Billed' ), 'artist' );
		EventDatesTable::upsert( $id, self::future_year() . '-06-12 12:00:00', self::future_year() . '-06-12 23:00:00' );
		update_post_meta( $id, EVENT_TICKET_URL_META_KEY, 'https://tickets.example.com/series' );
		update_post_meta( $id, '_datamachine_event_source_identity', 'original-identity' );
		return $id;
	}

	/**
	 * Register an outside strategy that uses only supported entry points.
	 *
	 * @param array $merge Extra `match` keys.
	 */
	private function register_strategy( array $merge ): void {
		add_filter(
			'datamachine_duplicate_strategies',
			static function ( array $strategies ) use ( $merge ): array {
				$strategies[] = array(
					'id'        => 'example_series',
					'post_type' => Event_Post_Type::POST_TYPE,
					'priority'  => 1,
					'callback'  => static function ( array $input ) use ( $merge ): ?array {
						$venue = EventDuplicateStrategy::venueContext( $input['context'] );
						if ( ! $venue['term'] || ! str_contains( $input['title'], 'Example Series' ) ) {
							return null;
						}
						$date = substr( $input['context']['startDate'], 0, 10 );
						foreach ( EventDuplicateStrategy::candidatePagesByDate( $date, $venue['term']->term_id ) as $candidates ) {
							foreach ( $candidates as $candidate ) {
								$result          = EventDuplicateStrategy::duplicateResult( $candidate->ID, 'example_series' );
								$result['match'] = array_merge( $result['match'], $merge );
								return $result;
							}
						}
						return null;
					},
				);
				return $strategies;
			}
		);
	}

	/** Import one night of the series, sharing its ticket link. */
	private function import_series_night(): array {
		return $this->invoke_upsert(
			$this->import(
				'Example Series: Late Night',
				'Example Hall',
				array(
					'startTime'       => '22:30',
					'performer'       => 'New Performer',
					'description'     => 'Incoming description',
					'ticketUrl'       => 'https://tickets.example.com/other',
					'source_identity' => 'incoming-identity',
				)
			)
		);
	}

	/** An outside strategy adds terms and performers and changes nothing else. */
	public function test_outside_strategy_appends_terms_only(): void {
		$series = $this->make_series();
		$this->register_strategy(
			array(
				'merge_mode'   => EventIdentity::MERGE_APPEND_TERMS,
				'append_terms' => array(
					'example_series' => array( 'Example Series' ),
					'not_registered' => array( 'Ignored' ),
					'venue'          => array( 'Other Hall' ),
				),
			)
		);
		$post  = get_post( $series )->to_array();
		$meta  = get_post_meta( $series );
		$dates = EventDatesTable::get( $series );

		$result = $this->import_series_night();

		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$this->assertSame( $series, $result['data']['post_id'] );
		$this->assertSame( array( 'Example Series' ), $this->names( $series, 'example_series' ) );
		$this->assertSame( array( 'Second Billed', 'First Billed', 'New Performer' ), $this->names( $series, 'artist', array( 'orderby' => 'term_order' ) ) );
		$this->assertSame( $post, get_post( $series )->to_array() );
		$this->assertEquals( $dates, EventDatesTable::get( $series ) );
		$this->assertSame( array( 'Example Hall' ), $this->names( $series, 'venue' ) );
		$this->assertSame( 'https://tickets.example.com/series', get_post_meta( $series, EVENT_TICKET_URL_META_KEY, true ) );
		$this->assertSame( 'original-identity', get_post_meta( $series, '_datamachine_event_source_identity', true ) );
		$this->assertSame( array_keys( $meta ), array_keys( get_post_meta( $series ) ) );
		$this->assertFalse( taxonomy_exists( 'not_registered' ) );
	}

	/** A malformed term map adds nothing and still writes no event fields. */
	public function test_malformed_append_terms_are_ignored(): void {
		$series = $this->make_series();
		$this->register_strategy(
			array(
				'merge_mode'   => EventIdentity::MERGE_APPEND_TERMS,
				'append_terms' => array( 'example_series' => 'Not A List' ),
			)
		);
		$result = $this->import_series_night();
		$this->assertSame( $series, $result['data']['post_id'] ?? 0, wp_json_encode( $result ) );
		$this->assertSame( array(), $this->names( $series, 'example_series' ) );
		$this->assertSame( 'Example Series Opening', get_the_title( $series ) );
	}

	/** Without a merge mode, a supported result is an ordinary match. */
	public function test_outside_strategy_can_match_for_an_ordinary_update(): void {
		$series = $this->make_series();
		$this->register_strategy( array() );
		$match = EventIdentity::findDuplicate(
			array(
				'title'         => 'Example Series: Matinee',
				'venue_term_id' => $this->venue,
				'startDate'     => self::future_year() . '-06-12',
			)
		);
		$this->assertSame( $series, $match['post_id'] );
		$this->assertSame( 'example_series', $match['strategy'] );
	}

	/** The default callbacks still split a festival out of a venue name. */
	public function test_default_callbacks_contribute_the_festival(): void {
		$name = 'Example Festival at Example Hall';
		$this->assertSame(
			array(
				'venue' => 'Example Hall',
				'terms' => array( 'festival' => array( 'Example Festival' ) ),
			),
			EventTermContributions::parseVenueName( $name, self::LOCATION )
		);
		$this->assertSame( $this->venue, Venue_Taxonomy::resolve_venue_identity( $name, self::LOCATION )['term_id'] );
		$this->assertSame( array( 'artist', 'festival' ), EventTermContributions::multiValuedTaxonomies() );
		$this->assertSame( array( 'venue', 'location', 'artist', 'festival' ), UpcomingCountAbilities::countableTaxonomies() );
	}

	/** Without the default callbacks the plugin knows nothing about festivals in names. */
	public function test_removed_default_callbacks_leave_an_ordinary_venue_name(): void {
		$this->remove_festival_defaults();
		$name   = 'Example Festival at Example Hall';
		$result = $this->invoke_upsert( $this->import( 'Example Concert', $name ), array( 'taxonomy_festival_selection' => 'ai_decides' ) );

		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$this->assertSame( array( $name ), $this->names( $result['data']['post_id'], 'venue' ) );
		$this->assertSame( array(), $this->names( $result['data']['post_id'], 'festival' ) );
		$this->assertSame( array( 'artist' ), EventTermContributions::multiValuedTaxonomies() );
		$this->assertSame( array( 'venue', 'location', 'artist' ), UpcomingCountAbilities::countableTaxonomies() );
	}

	/** Another plugin's callback cleans the name, adds a term and may resolve venues. */
	public function test_custom_venue_name_callback_cleans_and_terminates(): void {
		$this->remove_festival_defaults();
		$calls = 0;
		add_filter(
			'data_machine_events_parse_venue_name',
			static function ( array $parsed, string $name, array $venue_data ) use ( &$calls ): array {
				if ( ++$calls > 50 ) {
					throw new \RuntimeException( 'Venue name parsing does not terminate.' );
				}
				// Resolving the same name, or a longer one, must not recurse.
				Venue_Taxonomy::resolve_venue_identity( $name, $venue_data );
				Venue_Taxonomy::resolve_venue_identity( $name . ' Annex', $venue_data );
				if ( str_starts_with( $name, 'Example Series: ' ) ) {
					$parsed['venue']                     = substr( $name, 16 );
					$parsed['terms']['example_series'][] = 'Example Series';
				}
				return $parsed;
			},
			10,
			3
		);

		$result = $this->invoke_upsert(
			$this->import( 'Example Concert', 'Example Series: Example Hall' ),
			array( 'taxonomy_example_series_selection' => 'ai_decides' )
		);

		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$this->assertSame( array( 'Example Hall' ), $this->names( $result['data']['post_id'], 'venue' ) );
		$this->assertSame( array( 'Example Series' ), $this->names( $result['data']['post_id'], 'example_series' ) );
		$this->assertGreaterThan( 0, $calls );
	}

	/** The configured festival wins over one read from the venue name. */
	public function test_explicit_festival_wins_over_a_parsed_one(): void {
		$result = $this->invoke_upsert(
			$this->import( 'Example Concert', 'Example Festival at Example Hall' ),
			array(
				'explicit_festival'           => 'Configured Festival',
				'taxonomy_festival_selection' => 'ai_decides',
			)
		);
		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$this->assertSame( array( 'Configured Festival' ), $this->names( $result['data']['post_id'], 'festival' ) );
	}

	/** Explicit terms are assigned on create and appended on update; other rules keep their taxonomies. */
	public function test_explicit_terms_are_assigned(): void {
		$event  = $this->import( 'Example Concert', 'Example Hall' );
		$result = $this->invoke_upsert(
			$event,
			array(
				'explicit_festival' => 'Old Setting',
				'explicit_terms'    => array(
					'example_series' => array( 'First Series', 'Second Series' ),
					'festival'       => array( 'Configured Festival' ),
					'artist'         => array( 'Not Billed' ),
					'unregistered'   => array( 'Nothing' ),
				),
			)
		);
		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$id = $result['data']['post_id'];
		$this->assertEqualsCanonicalizing( array( 'First Series', 'Second Series' ), $this->names( $id, 'example_series' ) );
		$this->assertSame( array( 'Configured Festival' ), $this->names( $id, 'festival' ) );
		$this->assertNotContains( 'Not Billed', $this->names( $id, 'artist' ) );

		$event['event_id'] = $id;
		$this->invoke_upsert( $event, array( 'explicit_terms' => array( 'example_series' => array( 'Third Series' ) ) ) );
		$this->assertContains( 'Third Series', $this->names( $id, 'example_series' ) );

		$result = $this->invoke_upsert( $event, array( 'explicit_terms' => 'malformed' ) );
		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
	}

	/** A malformed filter return falls back to the unfiltered value. */
	public function test_malformed_filter_returns_are_ignored(): void {
		$unfiltered = array(
			'venue' => 'Example Hall',
			'terms' => array(),
		);
		$malformed  = array(
			null,
			'Example Hall',
			array( 'venue' => 'Changed' ),
			array( 'venue' => ' ', 'terms' => array() ),
			array( 'venue' => array( 'Changed' ), 'terms' => array() ),
			array( 'venue' => 'Changed', 'terms' => 'festival' ),
			array( 'venue' => 'Changed', 'terms' => array( 'Example Series' ) ),
			array( 'venue' => 'Changed', 'terms' => array( 'example_series' => array( 5 ) ) ),
		);
		foreach ( $malformed as $value ) {
			$callback = static fn() => $value;
			add_filter( 'data_machine_events_parse_venue_name', $callback, 20 );
			$this->assertSame( $unfiltered, EventTermContributions::parseVenueName( 'Example Hall' ), (string) wp_json_encode( $value ) );
			remove_filter( 'data_machine_events_parse_venue_name', $callback, 20 );
		}
		foreach ( array( null, 'festival', array( 'example_series', 5 ), array( '' ) ) as $value ) {
			$callback = static fn() => $value;
			add_filter( 'data_machine_events_multi_valued_taxonomies', $callback, 20 );
			$this->assertSame( array( 'artist' ), EventTermContributions::multiValuedTaxonomies(), (string) wp_json_encode( $value ) );
			remove_filter( 'data_machine_events_multi_valued_taxonomies', $callback, 20 );
		}
	}

	/** Terms of an added multi-valued taxonomy survive a re-import. */
	public function test_added_multi_valued_taxonomy_accumulates(): void {
		add_filter( 'data_machine_events_multi_valued_taxonomies', static fn( array $taxonomies ): array => array_merge( $taxonomies, array( 'example_series' ) ) );
		$config = array( 'taxonomy_example_series_selection' => 'ai_decides' );
		$event  = $this->import( 'Example Concert', 'Example Hall', array( 'example_series' => 'First Series' ) );
		$id     = $this->invoke_upsert( $event, $config )['data']['post_id'];

		$event['event_id']       = $id;
		$event['example_series'] = 'Second Series';
		$event['description']    = 'Changed description';
		$this->invoke_upsert( $event, $config );

		$this->assertEqualsCanonicalizing( array( 'First Series', 'Second Series' ), $this->names( $id, 'example_series' ) );
		$this->assertContains( 'example_series', UpcomingCountAbilities::countableTaxonomies() );
	}

	/** The venue context prefers the given term and reports unsettled venues. */
	public function test_venue_context_reports_term_and_status(): void {
		$context = EventDuplicateStrategy::venueContext( array( 'venue_term_id' => $this->venue, 'venue' => 'Unrelated Name' ) );
		$this->assertSame( $this->venue, $context['term']->term_id );
		$this->assertSame( 'matched', $context['match_status'] );
		$this->assertTrue( $context['authoritative'] );

		$context = EventDuplicateStrategy::venueContext( array( 'venue' => 'Example Hall' ) + self::LOCATION );
		$this->assertSame( $this->venue, $context['term']->term_id );
		$this->assertFalse( $context['authoritative'] );

		$context = EventDuplicateStrategy::venueContext( array( 'venue' => 'Example Hall', 'city' => 'Distant City', 'state' => 'WA' ) );
		$this->assertNull( $context['term'] );
		$this->assertSame( 'conflict', $context['match_status'] );

		$this->make_venue( 'Example Hall', 'Other City' );
		$context = EventDuplicateStrategy::venueContext( array( 'venue' => 'Example Hall' ) );
		$this->assertNull( $context['term'] );
		$this->assertSame( 'ambiguous', $context['match_status'] );
	}
}
