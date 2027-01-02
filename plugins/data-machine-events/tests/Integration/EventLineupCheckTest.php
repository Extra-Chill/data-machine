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
use DataMachineEvents\Core\EventTermCheck;
use DataMachineEvents\Core\EventTermContributions;
use DataMachineEvents\Core\EventLineupRepair;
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
		foreach ( array( 'artist', 'example_series' ) as $taxonomy ) {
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

	public function tearDown(): void {
		foreach ( array( 'example_series', 'example_tour' ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}
		parent::tearDown();
	}

	/**
	 * Create an event. `added` artists are recorded as added later.
	 *
	 * @param array{date?:string, artists?:string[], added?:string[], flow?:int, series?:string|string[], lineup?:string} $args Details.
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
		if ( isset( $args['series'] ) ) {
			wp_set_object_terms( $id, $args['series'], 'example_series' );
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

	public function test_runtime_cache_drops_earlier_changed_events(): void {
		if ( wp_using_ext_object_cache() || ! wp_cache_supports( 'flush_runtime' ) ) {
			$this->markTestSkipped( 'Requires the default runtime-only object cache.' );
		}
		$ids = self::factory()->post->create_many( 51, array(
			'post_type'   => Event_Post_Type::POST_TYPE,
			'post_status' => 'publish',
		) );
		$last    = end( $ids );
		$changed = get_post_field( 'post_modified_gmt', $last );
		wp_cache_flush_runtime();

		$run = $this->check();
		$this->assertSame( 51, $run['checked'] );
		$this->assertSame( 0, $run['flagged'] );
		$this->assertSame( 0, $run['failed'] );
		$this->assertTrue( $run['caught_up'] );
		$this->assertSame( array( 'changed_at' => $changed, 'id' => $last ), get_option( EventLineupCheck::STATE_OPTION )['cursor'] );
		$this->assertFalse( wp_cache_get( $ids[0], 'posts' ) );
		$this->assertNotFalse( wp_cache_get( $last, 'posts' ) );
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

		$this->assertSame( array( $id => 'restored' ), ( new EventLineupRepair() )->restore( array( $id ) ) );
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

	public function test_related_event_is_checked_once_per_run_and_again_when_it_changed(): void {
		$related = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		$shows   = array();
		foreach ( array( '07-01', '07-02', '07-03' ) as $date ) {
			$shows[] = $this->event( 'Maple Owls', "Hall $date", array( 'date' => $this->year . '-' . $date ) );
		}
		$this->check();

		$calls = 0;
		$check = $this->createStub( EventTermCheck::class );
		$check->method( 'taxonomy' )->willReturn( 'example_series' );
		$check->method( 'removable' )->willReturn( array() );
		$check->method( 'suspicious' )->willReturn( array() );
		$check->method( 'protects_lineup' )->willReturnCallback(
			static function ( int $event_id ) use ( $related, &$calls ): bool {
				$calls += $event_id === $related ? 1 : 0;
				return false;
			}
		);
		register_taxonomy( 'example_series', Event_Post_Type::POST_TYPE );
		add_filter( 'data_machine_events_term_checks', static fn( array $checks ): array => array_merge( $checks, array( $check ) ) );

		$this->touch_event( $shows[0] );
		$this->assertSame( 1, $this->check()['checked'] );
		$once  = $calls;
		$calls = 0;
		$this->assertGreaterThan( 0, $once );

		array_map( array( $this, 'touch_event' ), $shows );
		$this->assertSame( 3, $this->check()['checked'] );
		$this->assertSame( $once, $calls );

		// Checked as related first, then for itself: only its own check asks for a review.
		delete_post_meta( $related, LineupReviewer::PENDING_META_KEY );
		$this->touch_event( $shows[0] );
		$this->touch_event( $related );
		$totals = $this->check();
		$this->assertSame( array( 2, 1 ), array( $totals['checked'], $totals['review_queued'] ) );
	}

	public function test_unknown_source_lineup_is_reviewed_instead_of_removed(): void {
		$id = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		$this->event( 'Maple Owls', 'Maple Hall' );
		foreach ( array( 1, 2 ) as $flow_id ) {
			( new Jobs() )->create_job( array( 'pipeline_id' => 1, 'flow_id' => $flow_id ) );
		}
		add_filter( 'datamachine_events_creating_job_scan_limit', static fn(): int => 1 );

		$totals = $this->check();
		$this->assertSame( array( 0, 1 ), array( $totals['artists_removed'], $totals['review_queued'] ) );
		$this->assertCount( 2, $this->artists( $id ) );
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
		$this->add_term_check();
		$id = $this->event(
			'Cedar Foxes',
			'Cedar Hall',
			array(
				'added'  => array( 'Maple Owls' ),
				'series' => 'Wrong Series',
			)
		);
		$this->event( 'Maple Owls', 'Maple Hall' );
		EventOwnership::markHumanOwned( $id, 1 );

		$this->assertSame( 0, $this->check()['flagged'] );
		$this->assertCount( 2, $this->artists( $id ) );
		$this->assertTrue( has_term( 'Wrong Series', 'example_series', $id ) );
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
		add_filter( 'data_machine_events_multi_valued_taxonomies', static fn( array $taxonomies ): array => array_merge( $taxonomies, array( 'example_series' ) ) );
		$this->assertSame( array( 'example_series' ), EventTermContributions::multiValuedTermTaxonomies() );
		$id = $this->event( 'Cedar Foxes', 'Cedar Hall', array( 'added' => array( 'Maple Owls' ) ) );
		wp_set_object_terms( $id, 'Example Nights', 'example_series' );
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
		$this->assertStringContainsString( '"terms":{"example_series":["Example Nights"]}', $json );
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
		$this->assertNotEmpty( get_post_meta( $id, EventLineupRepair::RECORD_META_KEY, true ) );

		$this->add_artists( $id, array( 'Maple Owls' ) );
		$this->touch_event( $id );
		$this->assertSame( 1, $this->check()['artists_removed'] );
		$this->assertSame( array( 'Cedar Foxes' ), $this->artists( $id ) );
		$this->assertCount( 1, $this->jobs() );

		$this->assertSame( array( $id => 'restored' ), ( new EventLineupRepair() )->restore( array( $id ) ) );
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

		$this->add_term_check();
		$this->event( 'Cedar Foxes', 'Cedar Hall', array( 'series' => 'Wrong Series' ) );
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
		$this->assertSame( array( 2, 2, 1, 1 ), array( $totals['checked'], $totals['flagged'], $totals['terms_removed']['example_series'], $totals['review_queued'] ) );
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

	/** Register a check for a synthetic taxonomy that can throw in one method for one event. */
	private function add_term_check( string $throws = '', int $throws_for = 0, string $taxonomy = 'example_series' ): void {
		register_taxonomy( $taxonomy, Event_Post_Type::POST_TYPE );
		$check = new class( $throws, $throws_for, $taxonomy ) implements EventTermCheck {
			public function __construct( private string $throws, private int $throws_for, private string $taxonomy ) {}

			private function fail_in( string $method, array $event_ids ): void {
				if ( $method === $this->throws && in_array( $this->throws_for, $event_ids, true ) ) {
					throw new \RuntimeException( 'Broken check.' );
				}
			}

			public function taxonomy(): string {
				return $this->taxonomy;
			}

			public function removable( array $event_ids ): array {
				$this->fail_in( 'removable', $event_ids );
				$rows = array();
				foreach ( $event_ids as $event_id ) {
					if ( has_term( 'Wrong Series', $this->taxonomy, $event_id ) ) {
						$rows[ $event_id ][] = array( 'event_id' => $event_id );
					}
				}
				return $rows;
			}

			public function apply( array $rows ): array {
				$this->fail_in( 'apply', array_column( $rows, 'event_id' ) );
				foreach ( $rows as $row ) {
					wp_remove_object_terms( $row['event_id'], 'Wrong Series', $this->taxonomy );
				}
				return array(
					'removed' => count( $rows ),
					'failed'  => array(),
				);
			}

			public function suspicious( int $event_id, array $removable ): array {
				$this->fail_in( 'suspicious', array( $event_id ) );
				$term = get_term_by( 'name', 'Odd Series', $this->taxonomy );
				return $term && has_term( $term->term_id, $this->taxonomy, $event_id ) ? array( $term->term_id => 'odd' ) : array();
			}

			public function protects_lineup( int $event_id ): bool {
				$this->fail_in( 'protects_lineup', array( $event_id ) );
				return has_term( array( 'Odd Series', 'Real Series' ), $this->taxonomy, $event_id );
			}
		};
		add_filter( 'data_machine_events_term_checks', static fn( array $checks ): array => array_merge( $checks, array( $check, new \stdClass(), 'not a check' ) ) );
	}

	/** Create an event with a series and one unclear added artist. */
	private function series_event( string $name, string $series ): int {
		$id = $this->event( "$name Foxes", "$name Hall", array( 'added' => array( "$name Owls" ) ) );
		wp_set_object_terms( $id, $series, 'example_series' );
		return $id;
	}

	public function test_outside_check_removes_flags_and_protects(): void {
		$this->add_term_check();
		$wrong = $this->series_event( 'Cedar', 'Wrong Series' );
		$odd   = $this->series_event( 'Birch', 'Odd Series' );
		$real  = $this->series_event( 'Maple', 'Real Series' );

		$totals = $this->check();

		$this->assertFalse( has_term( 'Wrong Series', 'example_series', $wrong ) );
		$this->assertTrue( has_term( 'Odd Series', 'example_series', $odd ) );
		$this->assertSame(
			array( 'example_series' => 1 ),
			$totals['terms_removed']
		);
		$this->assertSame( 1, $totals['terms_flagged']['example_series'] );
		$this->assertSame( 0, $totals['failed'] );
		$this->assertSame( 2, $totals['review_queued'], 'Only a real series protects the lineup.' );
		$this->assertSame( array(), LineupReviewer::pending( $real ) );
		$this->assertSame( 'example_series', ( new EventLineupRepair() )->skip_reason( $real ) );
		$this->assertSame( 1, EventLineupCheck::summary()['last_run']['terms_removed']['example_series'] );
	}

	/** An event edited and imported at different times is listed once for each change. */
	public function test_event_listed_twice_counts_its_removed_terms_once(): void {
		$this->add_term_check();
		$id = $this->series_event( 'Cedar', 'Wrong Series' );
		$this->touch_event( $id );

		$totals = $this->check();

		$this->assertFalse( has_term( 'Wrong Series', 'example_series', $id ) );
		$this->assertSame( array( 1, 1 ), array( $totals['checked'], $totals['terms_removed']['example_series'] ) );
	}

	public function test_without_a_registered_check_terms_mean_nothing(): void {
		$wrong = $this->series_event( 'Cedar', 'Wrong Series' );
		$real  = $this->series_event( 'Maple', 'Real Series' );

		$totals = $this->check();

		$this->assertTrue( has_term( 'Wrong Series', 'example_series', $wrong ) );
		$this->assertSame( array( array(), array() ), array( $totals['terms_removed'], $totals['terms_flagged'] ) );
		$this->assertSame( '', ( new EventLineupRepair() )->skip_reason( $real ) );
		$this->assertSame( 2, $totals['review_queued'] );
	}

	/**
	 * @testWith ["removable"]
	 *           ["suspicious"]
	 *           ["protects_lineup"]
	 *           ["apply"]
	 */
	public function test_a_check_that_throws_leaves_the_event_alone( string $method ): void {
		$broken = $this->series_event( 'Cedar', 'Wrong Series' );
		$fine   = $this->series_event( 'Birch', 'Wrong Series' );
		if ( 'apply' !== $method ) {
			$this->add_term_check( '', 0, 'example_tour' );
			wp_set_object_terms( $broken, 'Wrong Series', 'example_tour' );
		}
		$this->add_term_check( $method, $broken );

		$totals = $this->check();

		$this->assertTrue( has_term( 'Wrong Series', 'example_series', $broken ) );
		if ( 'apply' !== $method ) {
			$this->assertTrue( has_term( 'Wrong Series', 'example_tour', $broken ), 'A working check changes nothing either.' );
		}
		$this->assertCount( 2, $this->artists( $broken ) );
		$this->assertSame( array(), LineupReviewer::pending( $broken ) );

		$this->assertFalse( has_term( 'Wrong Series', 'example_series', $fine ) );
		$this->assertNotSame( array(), LineupReviewer::pending( $fine ) );
		$this->assertSame( array( 2, 1, 1 ), array( $totals['checked'], $totals['failed'], $totals['terms_removed']['example_series'] ) );
		$this->assertNotEmpty( $this->logged( 'An event term check failed. The events were left unchanged.' ) );
	}

	/** Stored verdicts hold only while the fingerprint is built from the same bytes. */
	public function test_fingerprint_is_unchanged(): void {
		add_filter( 'data_machine_events_multi_valued_taxonomies', static fn( array $taxonomies ): array => array_merge( $taxonomies, array( 'example_series' ) ) );
		$id      = $this->event(
			'Cedar Foxes',
			'Cedar Hall',
			array(
				'artists' => array( 'Maple Owls', 'Cedar Foxes' ),
				'series'  => array( 'Second Nights', 'Example Nights' ),
			)
		);
		$plain   = $this->event( 'Birch Foxes', 'Birch Hall' );
		$artists = array( $this->artist( 'Maple Owls' ), $this->artist( 'Cedar Foxes' ) );
		foreach ( array( $id, $plain ) as $event_id ) {
			$post  = get_post( $event_id );
			$dates = (array) EventDatesTable::get( $event_id );
			$facts = array( $post->post_title, md5( $post->post_content ), (string) $dates['start_datetime'], (string) ( $dates['end_datetime'] ?? '' ) );
			foreach ( array( 'venue', 'example_series', 'artist' ) as $taxonomy ) {
				$ids = array_map( 'intval', wp_get_post_terms( $event_id, $taxonomy, array( 'fields' => 'ids' ) ) );
				sort( $ids );
				$facts[] = $ids;
			}
			$sorted = $artists;
			sort( $sorted );
			$facts[] = $sorted;
			$this->assertSame( hash( 'sha256', wp_json_encode( $facts ) ), LineupReviewer::fingerprint( $event_id, $artists ) );
		}
	}
}
