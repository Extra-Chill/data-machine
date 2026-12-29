<?php
/**
 * Extension points another plugin uses to match events and contribute terms.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\EngineData;
use DataMachineEvents\Abilities\UpcomingCountAbilities;
use DataMachineEvents\Core\DuplicateDetection\EventDuplicateStrategy;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\DuplicateDetection\PreAIEventDedupGate;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventTermContributions;
use DataMachineEvents\Core\Event_Post_Type;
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

	/** Make the example series a multi-valued taxonomy, as its owner would. */
	private function register_series(): void {
		add_filter( 'data_machine_events_multi_valued_taxonomies', static fn( array $taxonomies ): array => array_merge( $taxonomies, array( 'example_series' ) ) );
	}

	/** Read "Series: Venue" names as a venue plus a series term. */
	private function register_series_parser(): void {
		add_filter(
			'data_machine_events_parse_venue_name',
			static function ( array $parsed, string $name ): array {
				if ( str_starts_with( $name, 'Example Series: ' ) ) {
					$parsed['venue']                     = substr( $name, 16 );
					$parsed['terms']['example_series'][] = 'Example Series';
				}
				return $parsed;
			},
			10,
			2
		);
	}

	/**
	 * Record the context an outside strategy at priority 1 receives. It never matches.
	 *
	 * @return \ArrayObject<int, array> Contexts in call order.
	 */
	private function record_contexts(): \ArrayObject {
		$contexts = new \ArrayObject();
		add_filter(
			'datamachine_duplicate_strategies',
			static function ( array $strategies ) use ( $contexts ): array {
				$strategies[] = array(
					'id'        => 'example_recorder',
					'post_type' => Event_Post_Type::POST_TYPE,
					'priority'  => 1,
					'callback'  => static function ( array $input ) use ( $contexts ): ?array {
						$contexts[] = $input['context'];
						return null;
					},
				);
				return $strategies;
			}
		);
		return $contexts;
	}

	/** Run the pre-AI duplicate check on an item with this engine data. */
	private function pre_ai_check( array $data ): void {
		$data['flow_config'] = array( 'upsert' => array( 'handler_slugs' => array( 'upsert_event' ) ) );
		$this->assertNull( PreAIEventDedupGate::check( null, new EngineData( $data, null ), array(), 1 ) );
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

	/** Terms added to a matched event reuse artists spelled another way (#4690). */
	public function test_appended_performers_reuse_other_spellings(): void {
		$series = $this->make_series();
		wp_set_object_terms( $series, array( 'Salt & Stone' ), 'artist' );
		$this->register_strategy(
			array(
				'merge_mode'   => EventIdentity::MERGE_APPEND_TERMS,
				'append_terms' => array( 'artist' => array( 'Salt and Stone', 'Oak + Ash', 'Oak and Ash' ) ),
			)
		);
		$result = $this->import_series_night();

		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$this->assertSame( array( 'Salt & Stone', 'New Performer', 'Oak + Ash' ), array_map( 'html_entity_decode', $this->names( $series, 'artist', array( 'orderby' => 'term_order' ) ) ) );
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

	/** With nothing registered, "Festival at Venue" is an ordinary event. */
	public function test_festival_import_is_an_ordinary_event_by_default(): void {
		register_taxonomy( 'festival', Event_Post_Type::POST_TYPE );
		$listing = self::factory()->post->create(
			array(
				'post_type'   => Event_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Example Lakeside Festival',
			)
		);
		wp_set_object_terms( $listing, array( $this->venue ), 'venue' );
		wp_set_object_terms( $listing, 'Example Lakeside Festival', 'festival' );
		EventDatesTable::upsert( $listing, self::future_year() . '-06-12 12:00:00' );

		$name     = 'Example Lakeside Festival at Example Hall';
		$config   = array( 'taxonomy_festival_selection' => 'ai_decides' );
		$at_name  = $this->invoke_upsert( $this->import( 'First Performer at Example Lakeside Festival', $name, array( 'performer' => 'First Performer' ) ), $config );
		$at_venue = $this->invoke_upsert( $this->import( 'Second Performer at Example Lakeside Festival', 'Example Hall', array( 'performer' => 'Second Performer' ) ), $config );
		$terms    = array_map( fn( array $result ): array => $this->names( $result['data']['post_id'], 'festival' ), array( $at_name, $at_venue ) );
		$merged   = $this->names( $listing, 'artist' );
		unregister_taxonomy( 'festival' );

		$this->assertSame( array( 'created', 'created' ), array( $at_name['data']['action'], $at_venue['data']['action'] ) );
		$this->assertSame( array( $name ), $this->names( $at_name['data']['post_id'], 'venue' ), 'The venue name is not split.' );
		$this->assertSame( array( array(), array() ), $terms );
		$this->assertSame( array(), $merged, 'No performer joins the festival listing.' );
		$this->assertSame( array( 'artist' ), EventTermContributions::multiValuedTaxonomies() );
		$this->assertSame( array( 'venue', 'location', 'artist' ), UpcomingCountAbilities::countableTaxonomies() );
	}

	/** An outside strategy gets the terms persistence will assign, under the taxonomy name. */
	public function test_outside_strategy_receives_terms_from_the_upsert(): void {
		$this->register_series();
		$this->register_series_parser();
		$contexts = $this->record_contexts();

		$this->invoke_upsert( $this->import( 'Imported Concert', 'Example Hall', array( 'example_series' => 'Imported Series' ) ) );
		$this->invoke_upsert( $this->import( 'Several Concert', 'Example Hall', array( 'example_series' => array( 'First Series', 'Second Series' ) ) ) );
		$this->invoke_upsert( $this->import( 'Parsed Concert', 'Example Series: Example Hall' ) );
		$this->invoke_upsert(
			$this->import( 'Configured Concert', 'Example Series: Example Hall' ),
			array( 'explicit_terms' => array( 'example_series' => array( 'Configured Series' ) ) )
		);
		$this->invoke_upsert( $this->import( 'Plain Concert', 'Example Hall' ) );

		$this->assertSame(
			array( 'Imported Series', array( 'First Series', 'Second Series' ), 'Example Series', 'Configured Series', '' ),
			array_column( $contexts->getArrayCopy(), 'example_series' )
		);
		$this->assertSame( $this->venue, $contexts[0]['venue_term_id'] );
		$this->assertArrayNotHasKey( 'artist', $contexts[0], 'The bill has its own context keys.' );
	}

	/** The check before the AI step passes the same terms. */
	public function test_outside_strategy_receives_terms_from_the_pre_ai_check(): void {
		$this->register_series();
		$contexts = $this->record_contexts();
		$item     = $this->import( 'Example Concert', 'Example Hall' );

		$this->pre_ai_check( $item + array( 'example_series' => 'Example Series' ) );
		$this->pre_ai_check( $item + array( 'example_series' => array( 'First Series', 'Second Series' ) ) );
		$this->pre_ai_check( $item );

		$this->assertSame(
			array( 'Example Series', array( 'First Series', 'Second Series' ), '' ),
			array_column( $contexts->getArrayCopy(), 'example_series' )
		);
	}

	/** Terms of a taxonomy nobody registered stay out of the context. */
	public function test_context_has_no_terms_of_other_taxonomies(): void {
		$contexts = $this->record_contexts();
		$item     = $this->import( 'Example Concert', 'Example Hall', array( 'example_series' => 'Example Series' ) );
		$this->pre_ai_check( $item );
		$this->invoke_upsert( $item );

		$this->assertCount( 2, $contexts );
		foreach ( $contexts as $context ) {
			$this->assertArrayNotHasKey( 'example_series', $context );
		}
	}

	/** A context term never replaces a core field of the same name. */
	public function test_context_terms_do_not_replace_core_fields(): void {
		add_filter( 'data_machine_events_multi_valued_taxonomies', static fn(): array => array( 'source' ) );
		$contexts = $this->record_contexts();
		EventIdentity::resolve(
			array(
				'title'     => 'Example Concert',
				'startDate' => self::future_year() . '-06-12',
				'source'    => 'example-feed',
			),
			new EngineData( array( 'source' => 'Example Term' ), null )
		);
		$this->assertSame( array( 'example-feed' ), array_column( $contexts->getArrayCopy(), 'source' ) );
	}

	/** Another plugin's callback cleans the name, adds a term and may resolve venues. */
	public function test_custom_venue_name_callback_cleans_and_terminates(): void {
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

	/** A configured term wins over one read from the venue name. */
	public function test_explicit_term_wins_over_a_parsed_one(): void {
		$this->register_series_parser();
		$result = $this->invoke_upsert(
			$this->import( 'Example Concert', 'Example Series: Example Hall' ),
			array(
				'explicit_terms'                    => array( 'example_series' => array( 'Configured Series' ) ),
				'taxonomy_example_series_selection' => 'ai_decides',
			)
		);
		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$this->assertSame( array( 'Configured Series' ), $this->names( $result['data']['post_id'], 'example_series' ) );
	}

	/** Explicit terms are assigned on create and appended on update; other rules keep their taxonomies. */
	public function test_explicit_terms_are_assigned(): void {
		$event  = $this->import( 'Example Concert', 'Example Hall' );
		$result = $this->invoke_upsert(
			$event,
			array(
				'explicit_terms' => array(
					'example_series' => array( 'First Series', 'Second Series' ),
					'artist'         => array( 'Not Billed' ),
					'unregistered'   => array( 'Nothing' ),
				),
			)
		);
		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$id = $result['data']['post_id'];
		$this->assertEqualsCanonicalizing( array( 'First Series', 'Second Series' ), $this->names( $id, 'example_series' ) );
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
			array( 'venue' => 'Changed', 'terms' => 'example_series' ),
			array( 'venue' => 'Changed', 'terms' => array( 'Example Series' ) ),
			array( 'venue' => 'Changed', 'terms' => array( 'example_series' => array( 5 ) ) ),
		);
		foreach ( $malformed as $value ) {
			$callback = static fn() => $value;
			add_filter( 'data_machine_events_parse_venue_name', $callback, 20 );
			$this->assertSame( $unfiltered, EventTermContributions::parseVenueName( 'Example Hall' ), (string) wp_json_encode( $value ) );
			remove_filter( 'data_machine_events_parse_venue_name', $callback, 20 );
		}
		foreach ( array( null, 'example_series', array( 'example_series', 5 ), array( '' ) ) as $value ) {
			$callback = static fn() => $value;
			add_filter( 'data_machine_events_multi_valued_taxonomies', $callback, 20 );
			$this->assertSame( array( 'artist' ), EventTermContributions::multiValuedTaxonomies(), (string) wp_json_encode( $value ) );
			remove_filter( 'data_machine_events_multi_valued_taxonomies', $callback, 20 );
		}
	}

	/** Terms of an added multi-valued taxonomy survive a re-import. */
	public function test_added_multi_valued_taxonomy_accumulates(): void {
		$this->register_series();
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
