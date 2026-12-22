<?php
/**
 * Daily lineup check and lineup review tests (#4541).
 *
 * Uses stored events and the real datamachine/execute-workflow ability. No
 * model is called: verdicts are submitted through the projected tools the way
 * a review job submits them.
 *
 * @package DataMachineEvents\Tests\Integration
 */

namespace DataMachineEvents\Tests\Integration;

use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\EngineData;
use DataMachine\Core\Steps\AI\ToolPolicy\PipelineToolPolicyArgs;
use DataMachine\Engine\AI\Tools\ToolExecutor;
use DataMachine\Engine\AI\Tools\ToolPolicyResolver;
use DataMachineEvents\Abilities\EventQualityAuditAbilities;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventLineupCheck;
use DataMachineEvents\Core\EventLineupGrowth;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\FestivalLineupRepair;
use DataMachineEvents\Core\FestivalTermRepair;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Steps\LineupReview\LineupReviewer;
use DataMachineEvents\Tasks\EventLineupCheckTask;
use DataMachineEvents\Tests\Support\MusicPerformerFilters;
use WP_UnitTestCase;
use const DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY;

require_once dirname( __DIR__ ) . '/Support/MusicPerformerFilters.php';

class EventLineupCheckTest extends WP_UnitTestCase {

	private const AGENT = 'lineup-reviewer';

	/** @var array<int, array{level: string, message: string, context: array}> */
	private array $logs = array();

	private string $year;

	/** Seconds the next change lies after the last one. */
	private int $clock = 0;

	public function setUp(): void {
		parent::setUp();
		MusicPerformerFilters::install();

		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		foreach ( array( 'artist', 'festival' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, Event_Post_Type::POST_TYPE );
			}
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		( new Agents() )->create_if_missing( self::AGENT, 'Lineup Reviewer', $admin );

		update_option( LineupReviewer::AGENT_OPTION, self::AGENT );
		delete_option( LineupReviewer::STATE_OPTION );
		delete_option( EventLineupCheck::STATE_OPTION );
		LineupReviewer::register();

		$this->year = (string) ( (int) gmdate( 'Y' ) + 1 );
		$this->logs = array();
		add_action(
			'datamachine_log',
			function ( $level, $message, $context = array() ): void {
				$this->logs[] = array(
					'level'   => $level,
					'message' => $message,
					'context' => (array) $context,
				);
			},
			10,
			3
		);
	}

	/**
	 * Create an event. `added` artists are recorded as added later.
	 *
	 * @param array{date?:string, artists?:string[], added?:string[], flow?:int, festival?:string, lineup?:string} $args Details.
	 */
	private function event( string $title, string $venue, array $args = array() ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => '<p>Doors at seven.</p>',
			)
		);
		wp_set_object_terms( $id, $venue, 'venue' );
		wp_set_object_terms( $id, $args['artists'] ?? array( $title ), 'artist' );
		if ( isset( $args['festival'] ) ) {
			wp_set_object_terms( $id, $args['festival'], 'festival' );
		}
		if ( isset( $args['flow'] ) ) {
			update_post_meta( $id, '_datamachine_post_flow_id', $args['flow'] );
		}
		update_post_meta( $id, EVENT_TICKET_URL_META_KEY, 'https://tickets.example.com/e/' . $id );
		EventDatesTable::upsert( $id, ( $args['date'] ?? $this->year . '-06-12' ) . ' 20:00:00', null, 'publish' );
		if ( isset( $args['added'] ) ) {
			$this->add_artists( $id, $args['added'], $args['flow'] ?? 0, $args['lineup'] ?? '' );
		}
		return $id;
	}

	private function add_artists( int $id, array $names, int $flow = 0, string $lineup = '' ): void {
		$ids = array_map( 'intval', wp_set_object_terms( $id, $names, 'artist', true ) );
		EventLineupGrowth::record(
			$id,
			array_map( fn( string $name ): int => $this->artist( $name ), $names ),
			array(
				'source'  => 'source-b',
				'flow_id' => $flow,
				'lineup'  => $lineup,
			)
		);
		$this->assertNotEmpty( $ids );
	}

	private function artist( string $name ): int {
		return (int) get_term_by( 'name', $name, 'artist' )->term_id;
	}

	private function artists( int $id ): array {
		return wp_get_post_terms( $id, 'artist', array( 'fields' => 'names' ) );
	}

	/** Mark an event as changed after everything checked so far. */
	private function touch_event( int $id ): void {
		$this->clock += 10;
		update_post_meta( $id, EventLineupGrowth::CHANGED_META_KEY, gmdate( 'Y-m-d H:i:s', time() + $this->clock ) );
	}

	/** Edit an event the way an import does; an edit by a signed-in person makes it human-owned. */
	private function import_edit( int $id, array $fields ): void {
		$user  = get_current_user_id();
		$start = EventDatesTable::get( $id )->start_datetime;
		wp_set_current_user( 0 );
		wp_update_post( array( 'ID' => $id ) + $fields );
		wp_set_current_user( $user );
		// Saving syncs dates from the event block, which these posts do not have.
		EventDatesTable::upsert( $id, $start, null, 'publish' );
		$this->assertFalse( EventOwnership::isHumanOwned( $id ) );
	}

	private function check(): array {
		return ( new EventLineupCheck() )->run( time() + HOUR_IN_SECONDS );
	}

	/** Everything a fix must not change. */
	private function snapshot( int $id ): array {
		$post = get_post( $id );
		return array(
			$post->post_title,
			$post->post_content,
			$post->post_status,
			$post->post_modified_gmt,
			(array) EventDatesTable::get( $id ),
			wp_get_post_terms( $id, 'venue', array( 'fields' => 'ids' ) ),
			get_post_meta( $id, EVENT_TICKET_URL_META_KEY, true ),
		);
	}

	/** @return int[] Review job IDs. */
	private function jobs(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM %i WHERE source = %s ORDER BY job_id', ( new Jobs() )->get_table_name(), 'lineup_review' ) ) );
	}

	/** Call a review tool as the AI step of a job would. */
	private function tool( int $job_id, string $name, array $arguments = array() ): array {
		$engine_data = EngineData::retrieve( $job_id );
		$step        = reset( $engine_data['flow_config'] );
		$tools       = ( new ToolPolicyResolver() )->resolve(
			array_merge(
				array(
					'modes'       => array( 'pipeline' ),
					'agent_id'    => (int) $engine_data['job']['agent_id'],
					'agent_slug'  => $engine_data['job']['agent_slug'],
					'engine_data' => $engine_data,
				),
				PipelineToolPolicyArgs::fromConfigs( $step, array() )
			)
		);
		$this->assertEqualsCanonicalizing( array( LineupReviewer::INSPECT_TOOL, LineupReviewer::DECIDE_TOOL ), array_keys( $tools ) );

		return ToolExecutor::executeTool(
			$name,
			$arguments,
			$tools,
			array(
				'job_id'      => $job_id,
				'engine_data' => $engine_data,
			),
			'pipeline'
		);
	}

	private function decide( int $job_id, string $verdict, array $artist_ids = array() ): array {
		$arguments = array(
			'verdict' => $verdict,
			'reason'  => 'Test reason.',
		);
		if ( $artist_ids ) {
			$arguments['artist_ids'] = $artist_ids;
		}
		return $this->tool( $job_id, LineupReviewer::DECIDE_TOOL, $arguments );
	}

	/** An event with one unclear added artist, checked and in review. */
	private function event_in_review(): int {
		$id = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		$this->check();
		LineupReviewer::run();
		$this->assertCount( 1, $this->jobs() );
		return $id;
	}

	/** @return array<int, array<string, mixed>> Contexts logged with a message. */
	private function logged( string $message ): array {
		return array_column( array_filter( $this->logs, static fn( array $log ): bool => $message === $log['message'] ), 'context' );
	}

	public function test_certain_addition_is_removed_and_can_be_restored(): void {
		$id     = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		$real   = $this->event( 'Maple Owls', 'Maple Hall' );
		$before = $this->snapshot( $id );

		$totals = $this->check();

		$this->assertSame( array( 'Cedar Foxes' ), $this->artists( $id ) );
		$this->assertSame( array( 'Maple Owls' ), $this->artists( $real ) );
		$this->assertSame( 1, $totals['artists_removed'] );
		$this->assertSame( 0, $totals['review_queued'] );
		$this->assertSame( $before, $this->snapshot( $id ) );

		$this->assertSame( array( $id => 'restored' ), ( new FestivalLineupRepair() )->restore( array( $id ) ) );
		$this->touch_event( $id );
		$this->assertSame( 1, $this->check()['checked'] );
		$this->assertEqualsCanonicalizing( array( 'Cedar Foxes', 'Maple Owls' ), $this->artists( $id ), 'A restored artist stays.' );
	}

	public function test_artists_from_creation_are_never_touched(): void {
		$id = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'artists' => array( 'Cedar Foxes', 'Maple Owls' ) ) );
		$this->event( 'Maple Owls', 'Maple Hall' );

		$this->assertSame( 0, $this->check()['flagged'] );
		$this->assertCount( 2, $this->artists( $id ) );
	}

	public function test_later_listing_of_the_real_show_fixes_an_unchanged_event(): void {
		$id = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		$this->check();
		$this->assertCount( 2, $this->artists( $id ) );

		$this->touch_event( $this->event( 'Maple Owls', 'Maple Hall' ) );
		$this->assertSame( 1, $this->check()['artists_removed'] );
		$this->assertSame( array( 'Cedar Foxes' ), $this->artists( $id ) );
	}

	public function test_artist_added_to_unrelated_events_of_one_flow(): void {
		$ids = array();
		foreach ( array( 'Cedar', 'Birch', 'Aspen', 'Willow' ) as $i => $name ) {
			$ids[] = $this->event(
				"$name Foxes",
				"$name Hall",
				array(
					'date'  => $this->year . '-06-1' . $i,
					'flow'  => 77,
					'added' => array( 'Maple Owls' ),
				)
			);
		}
		$billed = $this->event(
			'Spruce Foxes',
			'Spruce Hall',
			array(
				'date'   => $this->year . '-06-20',
				'flow'   => 77,
				'added'  => array( 'Maple Owls' ),
				'lineup' => 'Spruce Foxes | Maple Owls',
			)
		);

		$this->check();

		$this->assertSame( array( 'Cedar Foxes' ), $this->artists( $ids[0] ) );
		// The event's own source billed the artist, so this one is not certain.
		$this->assertContains( 'Maple Owls', $this->artists( $billed ) );
	}

	public function test_human_owned_event_is_never_changed(): void {
		$id = $this->event(
			'Cedar Foxes',
			'Jazz at Cedar Hall',
			array(
				'added'    => array( 'Maple Owls' ),
				'festival' => 'Jazz',
			)
		);
		$this->event( 'Maple Owls', 'Maple Hall' );
		EventOwnership::markHumanOwned( $id, 1 );

		$this->assertSame( 0, $this->check()['flagged'] );
		$this->assertCount( 2, $this->artists( $id ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
	}

	public function test_derived_festival_is_removed_and_can_be_restored(): void {
		$id     = $this->event( 'Cedar Foxes', 'Jazz at Cedar Hall', array( 'festival' => 'Jazz' ) );
		$before = $this->snapshot( $id );

		$this->assertSame( 1, $this->check()['festivals_removed'] );
		$this->assertFalse( has_term( 'Jazz', 'festival', $id ) );
		$this->assertSame( $before, $this->snapshot( $id ) );

		$this->assertSame( array( $id => 'restored' ), FestivalTermRepair::restore( array( $id ) ) );
		$this->touch_event( $id );
		$totals = $this->check();
		$this->assertSame( array( 1, 0 ), array( $totals['checked'], $totals['festivals_removed'] ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
	}

	/** @dataProvider festivals */
	public function test_festival_flags( string $festival, array $shows, int $flagged ): void {
		foreach ( $shows as $i => $show ) {
			$this->event(
				"Headliner $i",
				$show[1],
				array(
					'date'     => $this->year . '-' . $show[0],
					'festival' => $festival,
				)
			);
		}
		$totals = $this->check();
		$this->assertSame( $flagged, $totals['festivals_flagged'] );
		$this->assertSame( 0, $totals['festivals_removed'], 'An unclear festival is only reported.' );
	}

	public function festivals(): array {
		$tour   = array();
		$series = array();
		foreach ( array( '03-01', '04-05', '05-10', '06-14', '07-19', '08-23' ) as $i => $date ) {
			$tour[]   = array( $date, "City $i Arena" );
			$series[] = array( $date, 'Corner Room' );
		}
		return array(
			'tour with a long date spread' => array( 'Open Road Tour', $tour, 0 ),
			'series at one venue'          => array( 'Corner Sessions Fest', $series, 6 ),
			'two long weekends'            => array(
				'Lake Days Fest',
				array_map( static fn( string $day ): array => array( "10-$day", 'Lake Park' ), array( '01', '02', '03', '08', '09', '10' ) ),
				0,
			),
			'named like the venue'         => array( 'Grand Festival Hall', array( array( '05-01', 'Grand Festival Hall, South Bank' ) ), 1 ),
			'venue named after festival'   => array( 'Big Lake Fest', array( array( '05-01', 'Big Lake Fest at Lake Park' ) ), 0 ),
		);
	}

	public function test_series_is_measured_per_year(): void {
		foreach ( array( 0, 1, 2, 3, 4, 5 ) as $years ) {
			$this->event(
				"Headliner $years",
				'Lake Park',
				array(
					'date'     => ( (int) $this->year + $years ) . '-07-01',
					'festival' => 'Lake Days Fest',
				)
			);
		}
		$this->assertSame( 0, $this->check()['festivals_flagged'] );
	}

	public function test_run_is_incremental_and_resumes_at_its_limit(): void {
		add_filter( 'datamachine_events_lineup_check_limit', static fn(): int => 2 );
		foreach ( array( 'Cedar', 'Birch', 'Aspen' ) as $name ) {
			$this->event( "$name Foxes", "$name Hall" );
		}

		$first = $this->check();
		$this->assertSame( array( 2, false ), array( $first['checked'], $first['caught_up'] ) );
		$second = $this->check();
		$this->assertSame( array( 1, true ), array( $second['checked'], $second['caught_up'] ) );
		$this->assertSame( 0, $this->check()['checked'] );
	}

	public function test_first_run_skips_the_archive(): void {
		global $wpdb;
		$old = $this->event( 'Cedar Foxes', 'Cedar Hall' );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ), array( 'ID' => $old ) );
		$this->event( 'Birch Foxes', 'Birch Hall' );

		$this->assertSame( 1, $this->check()['checked'] );
	}

	public function test_artist_billed_inside_another_name_is_reviewed(): void {
		$id = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Birch Wrens feat Maple Owls', 'Maple Owls' ) ) );
		$this->event( 'Maple Owls', 'Maple Hall' );

		$totals = $this->check();
		$this->assertSame( array( 0, 1 ), array( $totals['artists_removed'], $totals['review_queued'] ) );
		$this->assertContains( 'Maple Owls', $this->artists( $id ) );
	}

	public function test_interrupted_run_continues_with_its_counts(): void {
		$id = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		$this->event( 'Maple Owls', 'Maple Hall' );
		$this->touch_event( $this->event( 'Birch Foxes', 'Birch Hall' ) );

		// Die right after the first flagged event is stored.
		$die = static function ( $value ) {
			if ( ! empty( $value['run']['totals']['flagged'] ) ) {
				throw new \RuntimeException( 'Killed.' );
			}
		};
		add_action( 'update_option_' . EventLineupCheck::STATE_OPTION, static fn( $old, $value ) => $die( $value ), 10, 2 );
		add_action( 'add_option_' . EventLineupCheck::STATE_OPTION, static fn( $option, $value ) => $die( $value ), 10, 2 );
		try {
			$this->check();
			$this->fail( 'The run should have died.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Killed.', $e->getMessage() );
		}
		remove_all_actions( 'update_option_' . EventLineupCheck::STATE_OPTION );
		remove_all_actions( 'add_option_' . EventLineupCheck::STATE_OPTION );

		$totals = $this->check();
		$this->assertSame( array( 3, 1, 1 ), array( $totals['checked'], $totals['flagged'], $totals['artists_removed'] ) );
		$this->assertSame( array( 'Cedar Foxes' ), $this->artists( $id ) );
	}

	public function test_flow_jump_is_compared_with_its_own_recent_runs(): void {
		$message = 'Sudden jump in flagged events from one flow. This may be a new import bug.';
		$ids     = array();
		for ( $i = 0; $i < EventLineupCheck::JUMP_MIN_EVENTS; $i++ ) {
			$ids[] = $this->event( "Headliner Number$i", "Venue $i", array( 'flow' => 88 ) );
		}
		$flag_all = function ( string $artist ) use ( $ids ): array {
			foreach ( $ids as $i => $id ) {
				$this->add_artists( $id, array( "$artist Act$i" ), 88 );
				$this->touch_event( $id );
			}
			return $this->check();
		};

		$first = $flag_all( 'First' );
		$this->assertSame( EventLineupCheck::JUMP_MIN_EVENTS, $first['flagged'] );
		$this->assertSame( array(), $this->logged( $message ), 'A first run has nothing to compare with.' );

		delete_option( EventLineupCheck::STATE_OPTION );
		foreach ( $ids as $id ) {
			EventLineupGrowth::forget( $id, array_keys( EventLineupGrowth::by_artist( $id ) ) );
		}
		for ( $run = 0; $run < EventLineupCheck::JUMP_MIN_RUNS; $run++ ) {
			$this->touch_event( $ids[0] );
			$quiet = $this->check();
			$this->assertSame( array( 0, false ), array( $quiet['flagged'], 0 === $quiet['checked'] ) );
		}
		$this->assertSame( array( 88 ), $flag_all( 'Second' )['flow_jumps'] );
		$this->assertSame( 88, $this->logged( $message )[0]['flow_id'] );
	}

	public function test_review_sees_the_listing_and_the_other_shows(): void {
		$id    = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		$other = $this->event( 'Maple Owls', 'Maple Hall', array( 'date' => $this->year . '-07-01' ) );
		$this->check();
		LineupReviewer::run();

		$result = $this->tool( $this->jobs()[0], LineupReviewer::INSPECT_TOOL );
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$json = (string) wp_json_encode( $result );
		$this->assertStringContainsString( 'Doors at seven.', $json );
		$this->assertStringContainsString( '"artist_id":' . $this->artist( 'Maple Owls' ), $json );
		$this->assertStringContainsString( '"id":' . $other, $json );
		$this->assertStringContainsString( '"id":' . $id, $json );
	}

	public function test_review_tools_are_not_offered_to_other_jobs(): void {
		$this->assertSame( array(), LineupReviewer::projectTools( array(), array( 'engine_data' => array( 'job' => array( 'job_id' => 5 ) ) ) ) );
	}

	public function test_unsure_changes_nothing_and_is_not_repeated(): void {
		$id     = $this->event_in_review();
		$before = $this->snapshot( $id );

		$result = $this->decide( $this->jobs()[0], 'unsure' );
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		( new Jobs() )->complete_job( $this->jobs()[0], 'completed' );
		$this->assertSame( $before, $this->snapshot( $id ) );
		$this->assertCount( 2, $this->artists( $id ) );

		// Seen again without a change to its facts.
		$this->touch_event( $id );
		$totals = $this->check();
		LineupReviewer::run();
		$this->assertSame( array( 0, 1 ), array( $totals['flagged'], $totals['already_reviewed'] ) );
		$this->assertCount( 1, $this->jobs() );

		// Changed facts are reviewed again.
		$this->import_edit( $id, array( 'post_content' => '<p>Doors at eight.</p>' ) );
		$this->touch_event( $id );
		$this->check();
		LineupReviewer::run();
		$this->assertCount( 2, $this->jobs() );
	}

	public function test_remove_verdict_is_undoable_and_reused_when_the_artist_returns(): void {
		$id     = $this->event_in_review();
		$before = $this->snapshot( $id );

		$result = $this->decide( $this->jobs()[0], 'remove', array( $this->artist( 'Maple Owls' ) ) );
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( array( 'Cedar Foxes' ), $this->artists( $id ) );
		$this->assertSame( $before, $this->snapshot( $id ) );
		$this->assertNotEmpty( get_post_meta( $id, FestivalLineupRepair::RECORD_META_KEY, true ) );

		$this->add_artists( $id, array( 'Maple Owls' ) );
		$this->touch_event( $id );
		$this->assertSame( 1, $this->check()['artists_removed'] );
		$this->assertSame( array( 'Cedar Foxes' ), $this->artists( $id ) );
		$this->assertCount( 1, $this->jobs() );

		$this->assertSame( array( $id => 'restored' ), ( new FestivalLineupRepair() )->restore( array( $id ) ) );
		$this->assertCount( 2, $this->artists( $id ) );
	}

	public function test_remove_is_refused_for_artists_not_under_review(): void {
		$id = $this->event_in_review();
		$this->assertFalse( $this->decide( $this->jobs()[0], 'remove', array( $this->artist( 'Cedar Foxes' ) ) )['success'] );
		$this->assertFalse( $this->decide( $this->jobs()[0], 'remove' )['success'] );
		$this->assertCount( 2, $this->artists( $id ) );
	}

	public function test_verdict_is_refused_when_the_event_changed_or_is_human_owned(): void {
		$id     = $this->event_in_review();
		$artist = array( $this->artist( 'Maple Owls' ) );
		$this->import_edit( $id, array( 'post_title' => 'Cedar Foxes and Guests' ) );
		$this->assertFalse( $this->decide( $this->jobs()[0], 'remove', $artist )['success'] );

		$this->import_edit( $id, array( 'post_title' => 'Cedar Foxes' ) );
		EventOwnership::markHumanOwned( $id, 1 );
		$this->assertFalse( $this->decide( $this->jobs()[0], 'remove', $artist )['success'] );
		$this->assertCount( 2, $this->artists( $id ) );
	}

	public function test_an_event_keeps_at_least_one_artist(): void {
		$id = $this->event(
			'An Evening of Song',
			'Cedar Hall',
			array(
				'artists' => array(),
				'added'   => array( 'Maple Owls' ),
			)
		);
		$this->event( 'Maple Owls', 'Maple Hall' );
		$this->check();
		LineupReviewer::run();
		$this->assertFalse( $this->decide( $this->jobs()[0], 'remove', array( $this->artist( 'Maple Owls' ) ) )['success'] );
		$this->assertSame( array( 'Maple Owls' ), $this->artists( $id ) );
	}

	public function test_cap_limits_reviews_and_failures_are_retried_a_few_times(): void {
		add_filter( 'datamachine_events_lineup_review_cap', static fn(): int => 1 );
		$this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		$this->event( 'Birch Foxes', 'Birch Hall', array( 'added' => array( 'Willow Wrens' ) ) );
		$this->check();

		$this->assertSame( array( 'pending' => 2, 'started' => 1 ), LineupReviewer::run() );
		$this->assertSame( array( 'pending' => 1, 'started' => 1 ), LineupReviewer::run() );
		$this->assertSame( 0, LineupReviewer::run()['started'], 'Running reviews are not started twice.' );

		add_filter( 'datamachine_events_lineup_review_cap', static fn(): int => 5, 20 );
		for ( $attempt = 0; $attempt <= LineupReviewer::MAX_ATTEMPTS; $attempt++ ) {
			foreach ( $this->jobs() as $job_id ) {
				( new Jobs() )->complete_job( $job_id, 'failed - test' );
			}
			LineupReviewer::run();
		}
		$this->assertCount( 2 * LineupReviewer::MAX_ATTEMPTS, $this->jobs() );
		$this->assertSame( 0, LineupReviewer::pendingCount() );
	}

	public function test_without_an_agent_events_stay_queued(): void {
		delete_option( LineupReviewer::AGENT_OPTION );
		$this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		$this->check();

		$this->assertSame( array( 'pending' => 1, 'started' => 0 ), LineupReviewer::run() );
		$this->assertCount( 0, $this->jobs() );
		$this->assertSame( 1, $this->logged( 'Lineup review is not configured. Events stay queued until a review agent is set.' )[0]['pending'] );
	}

	public function test_task_stores_totals_in_its_job_and_check_quality(): void {
		$tasks = EventLineupCheckTask::registerTask( array() );
		$this->assertSame( EventLineupCheckTask::class, $tasks[ EventLineupCheckTask::TASK_TYPE ] );
		$this->assertSame( 'daily', EventLineupCheckTask::registerSchedule( array() )[ EventLineupCheckTask::TASK_TYPE ]['interval'] );

		$this->event( 'Cedar Foxes', 'Jazz at Cedar Hall', array( 'festival' => 'Jazz' ) );
		$this->event( 'Birch Foxes', 'Birch Hall', array( 'added' => array( 'Maple Owls' ) ) );
		// The task itself reads up to the present, minus the settle time.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ), array( 'post_type' => Event_Post_Type::POST_TYPE ) );
		$wpdb->update( $wpdb->postmeta, array( 'meta_value' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ), array( 'meta_key' => EventLineupGrowth::CHANGED_META_KEY ) );

		$job_id = (int) ( new Jobs() )->create_job(
			array(
				'pipeline_id' => 'direct',
				'flow_id'     => 'direct',
				'source'      => 'system',
				'label'       => 'Lineup check test',
			)
		);
		$this->assertGreaterThan( 0, $job_id );
		( new EventLineupCheckTask() )->executeTask( $job_id, array() );

		$totals = EngineData::retrieve( $job_id )['lineup_check'];
		$this->assertSame( array( 2, 2, 1, 1 ), array( $totals['checked'], $totals['flagged'], $totals['festivals_removed'], $totals['review_queued'] ) );
		$this->assertSame( 1, $totals['reviews']['started'] );
		$this->assertCount( 1, $this->logged( 'Event lineup check totals.' ) );

		$this->decide( $this->jobs()[0], 'keep' );
		LineupReviewer::report();
		$this->assertSame( 1, $this->logged( 'Lineup review run totals.' )[0]['keep'] );

		$audit = ( new EventQualityAuditAbilities() )->executeAudit( array() )['lineup_check'];
		$this->assertSame( 2, $audit['last_run']['flagged'] );
		$this->assertSame( 1, $audit['last_reviews']['keep'] );
		$this->assertSame( 0, $audit['reviews_pending'] );
	}
}
