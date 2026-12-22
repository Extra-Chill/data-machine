<?php
/**
 * One source item that lists several events (#4522).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\EngineData;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Steps\Upsert\Events\EventUpsert;
use DataMachineEvents\Steps\Upsert\Events\EventUpsertFilters;

require_once __DIR__ . '/EventUpsertTestCase.php';

/** Tests that events from one container item stay distinct and replay safely. */
class EventUpsertMultiEventItemTest extends EventUpsertTestCase {

	/** Engine data of a job processing one message, as a generic fetch seeds it. */
	private const MESSAGE = array(
		'source_type'     => 'email',
		'item_identifier' => '<tour-announcement@example.com>',
	);

	/** Register the lineup taxonomy used by these tests. */
	public function setUp(): void {
		parent::setUp();
		if ( ! taxonomy_exists( 'artist' ) ) {
			register_taxonomy( 'artist', Event_Post_Type::POST_TYPE );
		}
	}

	/**
	 * Three shows announced in one message; two share title and venue.
	 *
	 * @return array[] Tool parameters per call.
	 */
	private function shows(): array {
		$year = (int) self::future_year();
		return array(
			array(
				'title'      => 'Lettuce Crush Vol. 2 Wine Tasting & Vinyl DJ Set',
				'startDate'  => $year . '-12-30',
				'startTime'  => '20:00',
				'venue'      => 'Sidewalk Bottle Shop',
				'performers' => array( 'Lettuce DJs' ),
			),
			array(
				'title'      => 'Lettuce',
				'startDate'  => $year . '-12-31',
				'startTime'  => '21:30',
				'venue'      => 'Miami Beach Bandshell',
				'performers' => array( 'Lettuce', 'New Year Guest' ),
			),
			array(
				'title'      => 'Lettuce',
				'startDate'  => ( $year + 1 ) . '-01-01',
				'startTime'  => '20:15',
				'venue'      => 'Miami Beach Bandshell',
				'performers' => array( 'Lettuce', 'Second Night Guest' ),
			),
		);
	}

	/**
	 * Run one handler call with engine data kept separate from AI parameters.
	 *
	 * @param array $parameters Tool parameters.
	 * @param array $engine     Job engine data.
	 * @return array Upsert result.
	 */
	private function call( array $parameters, array $engine = self::MESSAGE ): array {
		$parameters['engine'] = new EngineData( $engine, 0 );
		$parameters['job_id'] = 0;
		$method               = new \ReflectionMethod( $this->handler, 'executeUpsert' );
		$result               = $method->invoke(
			$this->handler,
			$parameters,
			array(
				'post_author'               => get_current_user_id(),
				'post_status'               => 'publish',
				'taxonomy_artist_selection' => 'ai_decides',
			)
		);
		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		return $result['data'];
	}

	/**
	 * Upsert all shows, carrying post values forward as a live job does.
	 *
	 * @return array[] Result data per show.
	 */
	private function call_all(): array {
		$engine  = self::MESSAGE;
		$results = array();
		foreach ( $this->shows() as $show ) {
			$data      = $this->call( $show, $engine );
			$results[] = $data;
			$engine    = array_merge(
				$engine,
				array(
					'event_id'  => $data['post_id'],
					'event_url' => $data['post_url'],
					'post_id'   => $data['post_id'],
				)
			);
		}
		return $results;
	}

	/** Count all event posts. */
	private function event_count(): int {
		return count(
			get_posts(
				array(
					'post_type'   => Event_Post_Type::POST_TYPE,
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			)
		);
	}

	/** Assert that a post holds exactly one show's facts. */
	private function assert_show( array $show, int $post_id ): void {
		$this->assertSame( $show['startDate'] . ' ' . $show['startTime'] . ':00', EventDatesTable::get( $post_id )->start_datetime );
		$this->assertSame( array( $show['venue'] ), wp_get_post_terms( $post_id, 'venue', array( 'fields' => 'names' ) ) );
		$this->assertEqualsCanonicalizing( $show['performers'], wp_get_post_terms( $post_id, 'artist', array( 'fields' => 'names' ) ) );
	}

	/** Each show becomes its own post with its own date, venue and artists. */
	public function test_three_shows_from_one_item_create_three_posts(): void {
		$before  = $this->event_count();
		$results = $this->call_all();

		$this->assertSame( array( 'created', 'created', 'created' ), array_column( $results, 'action' ) );
		$this->assertCount( 3, array_unique( array_column( $results, 'post_id' ) ) );
		$this->assertSame( $before + 3, $this->event_count() );
		foreach ( $this->shows() as $index => $show ) {
			$this->assert_show( $show, $results[ $index ]['post_id'] );
		}
	}

	/** A show another source already imported is matched; the rest are created. */
	public function test_existing_show_from_another_source_is_matched(): void {
		$show     = $this->shows()[2];
		$existing = $this->call(
			$show,
			array(
				'source_type'     => 'ticketmaster',
				'item_identifier' => 'tm-lettuce-night-two',
				'startDate'       => $show['startDate'],
			)
		);
		$claim    = get_post_meta( $existing['post_id'], EventUpsert::SOURCE_IDENTITY_META_KEY, true );
		$before   = $this->event_count();
		$results  = $this->call_all();

		$this->assertSame( $existing['post_id'], $results[2]['post_id'] );
		$this->assertSame( array( 'created', 'created' ), array_column( array_slice( $results, 0, 2 ), 'action' ) );
		$this->assertNotSame( 'created', $results[2]['action'] );
		$this->assertSame( $before + 2, $this->event_count() );
		$this->assertSame( $claim, get_post_meta( $existing['post_id'], EventUpsert::SOURCE_IDENTITY_META_KEY, true ), 'The first source keeps its primary claim.' );
	}

	/** Replaying the item, or repeating a call, resolves to the same posts. */
	public function test_replay_creates_no_new_posts(): void {
		$first  = $this->call_all();
		$count  = $this->event_count();
		$replay = $this->call_all();
		$repeat = $this->call( $this->shows()[1] );

		$this->assertSame( array_column( $first, 'post_id' ), array_column( $replay, 'post_id' ) );
		$this->assertSame( $first[1]['post_id'], $repeat['post_id'] );
		$this->assertSame( $count, $this->event_count() );
	}

	/** A post ID left by an earlier call must not lend its times to a new event. */
	public function test_earlier_post_id_does_not_leak_times(): void {
		$shows = $this->shows();
		$first = $this->call( $shows[1] );
		$next  = $shows[0];
		unset( $next['startTime'] );
		$next['startDate'] = $shows[1]['startDate'];

		$second = $this->call( $next, self::MESSAGE + array( 'post_id' => $first['post_id'] ) );

		$this->assertNotSame( $first['post_id'], $second['post_id'] );
		$this->assertStringNotContainsString( '21:30', get_post( $second['post_id'] )->post_content );
	}

	/** Importer items without structured dates keep following corrections. */
	public function test_event_import_item_follows_corrected_date_and_title(): void {
		$engine = array(
			'source_type'     => 'universal_web_scraper',
			'item_identifier' => 'html-section-1',
		);
		$shows  = $this->shows();
		$first  = $this->call( $shows[0], $engine );
		$second = $this->call( $shows[1], $engine );

		$this->assertSame( $first['post_id'], $second['post_id'] );
		$this->assertSame( 'updated', $second['action'] );
	}

	/** An explicit source_id is the identity, whatever the job's item is. */
	public function test_explicit_source_id_is_used_verbatim(): void {
		$explicit = array(
			'source'    => 'partner_feed',
			'source_id' => 'show-42',
		);
		$first    = $this->call( $this->shows()[0] + $explicit );
		$second   = $this->call( $this->shows()[1] + $explicit );

		$this->assertSame( $first['post_id'], $second['post_id'] );
		$this->assertSame( hash( 'sha256', "partner_feed\0show-42" ), get_post_meta( $first['post_id'], EventUpsert::SOURCE_IDENTITY_META_KEY, true ) );
	}

	/** The single-event rule reads the item, and an explicit declaration wins. */
	public function test_item_is_single_event_rule(): void {
		$cases = array(
			array( false, self::MESSAGE ),
			array( true, self::MESSAGE + array( 'startDate' => '2030-01-01' ) ),
			array( true, self::MESSAGE + array( 'submission' => array( 'user_id' => 1 ) ) ),
			array( true, self::MESSAGE + array( EventIdentity::ITEM_IS_EVENT_KEY => true ) ),
			array( true, array( 'source_type' => 'universal_web_scraper' ) ),
			array( false, array( 'source_type' => 'universal_web_scraper', EventIdentity::ITEM_IS_EVENT_KEY => false ) ),
		);
		foreach ( $cases as list( $expected, $engine ) ) {
			$this->assertSame( $expected, EventIdentity::itemIsSingleEvent( new EngineData( $engine, 0 ) ), wp_json_encode( $engine ) );
		}
	}

	/**
	 * Import the Bandshell show from a ticketing source that owns its event.
	 *
	 * @param array $overrides Event fields to change.
	 * @return array Upsert result data.
	 */
	private function import_primary( array $overrides = array() ): array {
		$event = array_merge(
			$this->shows()[1],
			array(
				'title'       => 'Lettuce at Miami Beach Bandshell',
				'performers'  => array( 'Lettuce' ),
				'description' => '<p>Official listing copy.</p>',
				'ticketUrl'   => 'https://tickets.example.test/lettuce-nye',
			),
			$overrides
		);
		return $this->call(
			$event,
			array(
				'source_type'     => 'ticketmaster',
				'item_identifier' => 'tm-lettuce-' . ( $overrides['item'] ?? 'nye' ),
				'startDate'       => $event['startDate'],
				'startTime'       => $event['startTime'],
			)
		);
	}

	/** Stored state an import must not replace. */
	private function snapshot( int $post_id ): array {
		$post = get_post( $post_id );
		return array( $post->post_title, $post->post_content, EventDatesTable::get( $post_id )->start_datetime, EventDatesTable::get( $post_id )->end_datetime );
	}

	/** A mention of a primary source's event adds an artist and replaces nothing. */
	public function test_item_show_only_fills_an_event_from_a_primary_source(): void {
		$primary = $this->import_primary();
		$before  = $this->snapshot( $primary['post_id'] );
		$result  = $this->call(
			$this->shows()[1] + array(
				'description' => '<p>Newsletter copy.</p>',
				'ticketUrl'   => 'https://band.example.test/tour',
			)
		);

		$this->assertSame( $primary['post_id'], $result['post_id'] );
		$this->assertTrue( $result['fill_only'] );
		$this->assertSame( $before, $this->snapshot( $primary['post_id'] ) );
		$this->assertStringContainsString( 'tickets.example.test', $before[1] );
		$this->assertEqualsCanonicalizing( array( 'Lettuce', 'New Year Guest' ), wp_get_post_terms( $primary['post_id'], 'artist', array( 'fields' => 'names' ) ) );
	}

	/** Fields the existing event lacks are filled from the item. */
	public function test_item_show_fills_missing_ticket_link_and_description(): void {
		$primary = $this->import_primary( array( 'description' => '', 'ticketUrl' => '' ) );
		$this->call(
			$this->shows()[1] + array(
				'description' => '<p>Newsletter copy.</p>',
				'ticketUrl'   => 'https://band.example.test/tour',
			)
		);

		$content = get_post( $primary['post_id'] )->post_content;
		$this->assertStringContainsString( 'Newsletter copy.', $content );
		$this->assertStringContainsString( 'band.example.test', $content );
	}

	/** The model words a title differently on a replay; the event keeps its own. */
	public function test_replay_with_reworded_title_changes_nothing(): void {
		$show   = $this->shows()[0] + array( 'description' => '<p>First wording.</p>' );
		$first  = $this->call( $show );
		$before = $this->snapshot( $first['post_id'] );
		$count  = $this->event_count();

		$replay = $this->call( array_merge( $show, array( 'title' => 'Lettuce', 'description' => '<p>Second wording.</p>' ) ) );

		$this->assertSame( $first['post_id'], $replay['post_id'] );
		$this->assertSame( 'no_change', $replay['action'] );
		$this->assertSame( $before, $this->snapshot( $first['post_id'] ) );
		$this->assertSame( $count, $this->event_count() );
	}

	/** One show listed at 19:00 by its source and 21:30 by the item is one event. */
	public function test_same_headliner_matches_across_start_times(): void {
		$primary = $this->import_primary( array( 'startTime' => '19:00' ) );
		$before  = $this->snapshot( $primary['post_id'] );
		$count   = $this->event_count();
		$show    = $this->shows()[1] + array( 'endTime' => '23:30' );

		$first    = $this->call( $show );
		$reworded = $this->call( array_merge( $show, array( 'title' => 'New Year\'s Eve with Lettuce' ) ) );

		$this->assertSame( $primary['post_id'], $first['post_id'] );
		$this->assertSame( $primary['post_id'], $reworded['post_id'] );
		$this->assertSame( $count, $this->event_count() );
		$this->assertSame( $before, $this->snapshot( $primary['post_id'] ), 'The item end time does not belong to the stored start.' );
	}

	/** Another act at the same venue and date is a different event. */
	public function test_other_headliner_at_same_venue_and_date_is_created(): void {
		$primary = $this->import_primary( array( 'startTime' => '19:00' ) );
		$other   = $this->call( array_merge( $this->shows()[1], array( 'title' => 'Cymande', 'performers' => array( 'Cymande' ) ) ) );

		$this->assertSame( 'created', $other['action'] );
		$this->assertNotSame( $primary['post_id'], $other['post_id'] );
	}

	/** @return array[] Early start, late start, late set first, primary event exists. */
	public static function two_set_cases(): array {
		return array(
			'far apart'                       => array( '19:00', '21:30', false, false ),
			'within the two-hour window'      => array( '19:00', '20:30', false, false ),
			'early set already imported'      => array( '19:00', '21:30', false, true ),
			'late set first, early imported'  => array( '19:00', '21:30', true, true ),
			'close sets, late first, primary' => array( '19:00', '20:30', true, true ),
		);
	}

	/**
	 * Two sets one item lists stay two events, on replay too.
	 *
	 * @dataProvider two_set_cases
	 */
	public function test_two_sets_in_one_item_stay_two_events( string $early, string $late, bool $late_first, bool $has_primary ): void {
		$before  = $this->event_count();
		$primary = $has_primary ? $this->import_primary( array( 'startTime' => $early ) ) : null;
		$sets    = array(
			$early => array( 'startTime' => $early, 'otherShowTimes' => array( $late ) ),
			$late  => array( 'startTime' => $late, 'otherShowTimes' => array( $early ) ),
		);
		if ( $late_first ) {
			$sets = array_reverse( $sets, true );
		}
		$ids = array();
		foreach ( array( 'Lettuce', 'Lettuce', 'Lettuce Live' ) as $run => $title ) {
			foreach ( $sets as $time => $set ) {
				$ids[ $run ][ $time ] = $this->call( array_merge( $this->shows()[1], $set, array( 'title' => $title ) ) )['post_id'];
			}
		}

		$this->assertNotSame( $ids[0][ $early ], $ids[0][ $late ] );
		$this->assertSame( $ids[0], $ids[1] );
		$this->assertSame( $ids[0], $ids[2] );
		$this->assertSame( $before + 2, $this->event_count() );
		foreach ( $ids[0] as $time => $post_id ) {
			$this->assertStringEndsWith( ' ' . $time . ':00', EventDatesTable::get( $post_id )->start_datetime );
		}
		if ( $primary ) {
			$this->assertSame( $primary['post_id'], $ids[0][ $early ] );
		}
	}

	/** Without a declaration, a far set the item already resolved stays apart. */
	public function test_undeclared_far_sets_stay_two_events(): void {
		$early = $this->call( array_merge( $this->shows()[1], array( 'startTime' => '19:00' ) ) );
		$late  = $this->call( $this->shows()[1] );

		$this->assertNotSame( $early['post_id'], $late['post_id'] );
	}

	/** A primary importer still rewrites its own event, even after a mention. */
	public function test_primary_importer_keeps_full_updates(): void {
		$primary = $this->import_primary();
		$this->call( $this->shows()[1] );
		$update = $this->import_primary(
			array(
				'title'       => 'Lettuce: New Year\'s Eve',
				'startTime'   => '22:00',
				'description' => '<p>Revised listing copy.</p>',
				'ticketUrl'   => 'https://tickets.example.test/lettuce-nye-2',
			)
		);

		$this->assertSame( $primary['post_id'], $update['post_id'] );
		$this->assertSame( 'updated', $update['action'] );
		$this->assertArrayNotHasKey( 'fill_only', $update );
		$post = get_post( $primary['post_id'] );
		$this->assertSame( 'Lettuce: New Year\'s Eve', $post->post_title );
		$this->assertStringContainsString( 'Revised listing copy.', $post->post_content );
		$this->assertStringContainsString( 'lettuce-nye-2', $post->post_content );
		$this->assertStringEndsWith( ' 22:00:00', EventDatesTable::get( $post->ID )->start_datetime );
	}

	/** Two sets from one primary importer are still two events. */
	public function test_primary_importer_shows_at_other_times_stay_separate(): void {
		$early = $this->import_primary( array( 'startTime' => '19:00' ) );
		$late  = $this->import_primary( array( 'item' => 'late' ) );

		$this->assertNotSame( $early['post_id'], $late['post_id'] );
	}

	/** Only items that can list several events are asked about other shows. */
	public function test_other_show_times_parameter_is_offered_for_container_items(): void {
		$container = EventUpsertFilters::registerAITools( array(), 'upsert_event', array(), self::MESSAGE );
		$single    = EventUpsertFilters::registerAITools( array(), 'upsert_event', array(), self::MESSAGE + array( 'startDate' => '2030-01-01' ) );

		$this->assertArrayHasKey( EventIdentity::OTHER_SHOW_TIMES_KEY, $container['upsert_event']['parameters']['properties'] );
		$this->assertArrayNotHasKey( EventIdentity::OTHER_SHOW_TIMES_KEY, $single['upsert_event']['parameters']['properties'] );
	}
}
