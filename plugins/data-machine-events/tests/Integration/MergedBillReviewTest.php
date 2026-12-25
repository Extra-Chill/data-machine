<?php
/**
 * Merged-bill review tests (issue #4539).
 *
 * Runs the daily scan against stored events, the real pending-action queue and
 * the real datamachine/execute-workflow ability. No model is called: verdicts
 * are submitted through the projected tools the way a review job submits them.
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
use DataMachineEvents\Abilities\MergedBillDecideAbilities;
use DataMachineEvents\Abilities\MergedBillDetectAbilities;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Steps\MergedBills\MergedBillResolverFlow;
use DataMachineEvents\Steps\MergedBills\MergedBillReviewer;
use WP_UnitTestCase;
use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;
use const DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY;

class MergedBillReviewTest extends WP_UnitTestCase {

	private const AGENT = 'bill-reviewer';

	/** @var array<int, array{level: string, message: string, context: array}> */
	private array $logs = array();

	private string $start;

	// Before each test's transaction, where WordPress would create it as a temporary table.
	public static function wpSetUpBeforeClass(): void {
		\AgentsAPI\AI\Approvals\agents_get_pending_action_store()->maybe_install_schema();
	}

	public function setUp(): void {
		parent::setUp();

		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		( new Agents() )->create_if_missing( self::AGENT, 'Bill Reviewer', $admin );

		update_option( MergedBillReviewer::AGENT_OPTION, self::AGENT );
		delete_option( MergedBillReviewer::STATE_OPTION );
		MergedBillReviewer::register();

		$this->start = gmdate( 'Y-m-d', time() + 10 * DAY_IN_SECONDS ) . ' 20:00:00';
		$this->logs  = array();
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

	private function event( string $title, string $body, int $venue, string $ticket = '' ): int {
		$id = wp_insert_post(
			array(
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => '<p>' . $body . '</p>',
			)
		);
		wp_set_object_terms( $id, array( $venue ), 'venue' );
		if ( '' !== $ticket ) {
			update_post_meta( $id, EVENT_TICKET_URL_META_KEY, $ticket );
		}
		EventDatesTable::upsert( $id, $this->start, null, 'publish' );

		return $id;
	}

	/**
	 * Two posts for one bill, each naming the other headliner.
	 *
	 * @return array{0: int, 1: int}
	 */
	private function pair( string $prefix = 'Cedar', string $ticket_a = '', string $ticket_b = '' ): array {
		$venue = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => $prefix . ' Hall',
			)
		);

		return array(
			$this->event( "$prefix Foxes", "$prefix Foxes with $prefix Owls", $venue, $ticket_a ),
			$this->event( "$prefix Owls", "$prefix Owls with $prefix Foxes", $venue, $ticket_b ),
		);
	}

	private function scan(): void {
		MergedBillResolverFlow::runDetector();
	}

	/** @return array<int, \AgentsAPI\AI\Approvals\WP_Agent_Pending_Action> Stored actions, newest first. */
	private function rows( string $status = '' ): array {
		$filters = array(
			'kind'  => MergedBillDetectAbilities::PENDING_ACTION_KIND,
			'limit' => 200,
		);
		if ( '' !== $status ) {
			$filters['status'] = $status;
		}
		return agents_get_pending_action_store()->list( $filters );
	}

	/** @return int[] Review job IDs. */
	private function jobs(): array {
		global $wpdb;
		$table = ( new Jobs() )->get_table_name();
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM %i WHERE source = %s ORDER BY job_id', $table, 'merged_bill_review' ) ) );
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
		$this->assertEqualsCanonicalizing( array( MergedBillReviewer::INSPECT_TOOL, MergedBillReviewer::DECIDE_TOOL ), array_keys( $tools ) );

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

	private function decide( int $job_id, string $verdict, int $winner = 0, array $extra = array() ): array {
		$arguments = array(
			'verdict' => $verdict,
			'reason'  => 'Test reason.',
		) + $extra;
		if ( $winner > 0 ) {
			$arguments['winner_post_id'] = $winner;
		}
		return $this->tool( $job_id, MergedBillReviewer::DECIDE_TOOL, $arguments );
	}

	private function assertBothPublished( array $pair ): void {
		$this->assertSame( 'publish', get_post_status( $pair[0] ) );
		$this->assertSame( 'publish', get_post_status( $pair[1] ) );
	}

	/** @return array<int, array<string, mixed>> Contexts logged with a message. */
	private function logged( string $message ): array {
		return array_column( array_filter( $this->logs, static fn( array $log ): bool => $message === $log['message'] ), 'context' );
	}

	public function test_queued_pair_starts_a_review_scoped_to_that_pair(): void {
		$this->pair();
		$this->scan();

		$rows = $this->rows( 'pending' );
		$jobs = $this->jobs();
		$this->assertCount( 1, $rows );
		$this->assertCount( 1, $jobs );

		$engine_data = EngineData::retrieve( $jobs[0] );
		$this->assertSame( $rows[0]->get_action_id(), $engine_data[ MergedBillDecideAbilities::JOB_CONTEXT_KEY ]['pair_id'] );
		$this->assertSame( self::AGENT, $engine_data['job']['agent_slug'] );
		$this->assertCount( 1, $engine_data['flow_config'] );

		$step = reset( $engine_data['flow_config'] );
		$this->assertSame( 'ai', $step['step_type'] );
		$this->assertSame( array( MergedBillReviewer::INSPECT_TOOL, MergedBillReviewer::DECIDE_TOOL ), $step['enabled_tools'] );

		$pipeline_step = reset( $engine_data['pipeline_config'] );
		$this->assertSame( array( MergedBillReviewer::DECIDE_TOOL ), $pipeline_step['completion_assertions']['required_tool_names'] );
		$this->assertStringContainsString( 'Review events', $step['prompt_queue'][0]['prompt'] );
		$this->assertStringContainsString( 'merged_bill_decide', $pipeline_step['system_prompt'] );

		$inspected = $this->tool( $jobs[0], MergedBillReviewer::INSPECT_TOOL );
		$this->assertTrue( $inspected['success'], wp_json_encode( $inspected ) );
	}

	public function test_review_tools_are_not_offered_to_other_jobs(): void {
		$tools = MergedBillReviewer::projectTools( array(), array( 'engine_data' => array( 'job' => array( 'job_id' => 5 ) ) ) );
		$this->assertSame( array(), $tools );
	}

	public function test_merge_verdict_trashes_the_loser(): void {
		list( $winner, $loser ) = $this->pair();
		$this->scan();

		$result = $this->decide( $this->jobs()[0], 'merge', $winner );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( 'publish', get_post_status( $winner ) );
		$this->assertSame( 'trash', get_post_status( $loser ) );
		$this->assertCount( 1, $this->rows( 'accepted' ) );
	}

	public function test_job_cannot_decide_another_pair(): void {
		$this->pair( 'Cedar' );
		$this->pair( 'Maple' );
		$this->scan();

		list( $job, $other_job ) = $this->jobs();
		$own_pair                = EngineData::retrieve( $job )[ MergedBillDecideAbilities::JOB_CONTEXT_KEY ]['pair_id'];
		$other_pair              = EngineData::retrieve( $other_job )[ MergedBillDecideAbilities::JOB_CONTEXT_KEY ]['pair_id'];

		$refused = ( new MergedBillDecideAbilities() )->executeDecide(
			array(
				'job_id'  => $job,
				'pair_id' => $other_pair,
				'verdict' => 'distinct',
			)
		);
		$this->assertWPError( $refused );
		$this->assertSame( 'pair_not_allowed', $refused->get_error_code() );

		// A model-supplied job_id must not replace the bound one.
		$this->decide( $job, 'distinct', 0, array( 'job_id' => $other_job ) );
		$this->assertSame( 'pending', agents_get_pending_action_store()->get( $other_pair, true )->get_status() );
		$this->assertSame( 'rejected', agents_get_pending_action_store()->get( $own_pair, true )->get_status() );
	}

	public function test_distinct_verdict_changes_no_post_and_is_final(): void {
		$pair = $this->pair();
		$this->scan();
		$this->decide( $this->jobs()[0], 'distinct' );
		$this->assertBothPublished( $pair );

		wp_update_post(
			array(
				'ID'         => $pair[0],
				'post_title' => 'Cedar Foxes Trio',
			)
		);
		$this->scan();
		$this->assertCount( 1, $this->rows() );
	}

	public function test_uncertain_pair_is_skipped_until_its_facts_change(): void {
		$pair = $this->pair();
		$this->scan();
		$this->decide( $this->jobs()[0], 'uncertain' );
		( new Jobs() )->complete_job( $this->jobs()[0], 'completed' );
		$this->assertBothPublished( $pair );

		$this->scan();
		$this->assertCount( 1, $this->rows() );
		$this->assertCount( 1, $this->jobs() );

		update_post_meta( $pair[0], EVENT_TICKET_URL_META_KEY, 'https://tickets.example.com/e/cedar-1' );
		$this->scan();
		$this->assertCount( 2, $this->rows() );
		$this->assertCount( 1, $this->rows( 'pending' ) );
		$this->assertCount( 2, $this->jobs() );
	}

	public function test_expired_pair_is_queued_again(): void {
		$this->pair();
		$this->scan();
		agents_get_pending_action_store()->expire( gmdate( 'c', time() + 30 * DAY_IN_SECONDS ) );
		$this->assertCount( 1, $this->rows( 'expired' ) );

		$this->scan();
		$this->assertCount( 1, $this->rows( 'pending' ) );
	}

	public function test_pair_closed_as_stale_is_queued_again_once_its_posts_are_back(): void {
		$pair = $this->pair();
		$this->scan();
		( new Jobs() )->complete_job( $this->jobs()[0], 'failed - test' );
		wp_update_post(
			array(
				'ID'          => $pair[0],
				'post_status' => 'draft',
			)
		);
		$this->scan();
		$this->assertCount( 0, $this->rows( 'pending' ) );

		wp_publish_post( $pair[0] );
		EventDatesTable::upsert( $pair[0], $this->start, null, 'publish' );
		$this->scan();
		$this->assertCount( 1, $this->rows( 'pending' ) );
	}

	public function test_merge_without_evidence_is_refused(): void {
		$pair = $this->pair();
		$this->scan();
		wp_update_post(
			array(
				'ID'           => $pair[1],
				'post_content' => '<p>Lineup to be announced</p>',
			)
		);

		$result = $this->decide( $this->jobs()[0], 'merge', $pair[0] );

		$this->assertFalse( $result['success'] );
		$this->assertBothPublished( $pair );
		$this->assertCount( 1, $this->rows( 'pending' ) );
	}

	public function test_separately_ticketed_shows_cannot_be_merged(): void {
		$pair = $this->pair( 'Cedar', 'https://tickets.example.com/e/early', 'https://tickets.example.com/e/late' );
		$this->scan();

		$this->assertFalse( $this->decide( $this->jobs()[0], 'merge', $pair[0] )['success'] );
		$this->assertBothPublished( $pair );
	}

	/** @dataProvider ticketEvidence */
	public function test_ticket_evidence( string $url_a, string $url_b, bool $same_show ): void {
		$venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		$a     = $this->event( 'First Band', 'Doors at seven', $venue, $url_a );
		$b     = $this->event( 'Second Band', 'All ages', $venue, $url_b );

		$this->assertSame( $same_show, ( new MergedBillDetectAbilities() )->mergeEvidence( $a, $b )['same_show'] );
	}

	public function ticketEvidence(): array {
		return array(
			'one event page'      => array( 'https://tickets.example.com/e/42', 'https://tickets.example.com/e/42', true ),
			'http and www forms'  => array( 'http://www.example.com/e/42', 'https://example.com/e/42', true ),
			'different pages'     => array( 'https://tickets.example.com/e/42', 'https://tickets.example.com/e/43', false ),
			'site address only'   => array( 'https://example.com/', 'https://example.com/', false ),
			'shared listing page' => array( 'https://example.com/events', 'https://example.com/events/', false ),
			'no tickets'          => array( '', '', false ),
		);
	}

	public function test_mutual_mention_matches_titles_with_apostrophes(): void {
		$venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		$a     = $this->event( "Nora's Kitchen", "Nora's Kitchen and Blue Lamp", $venue );
		$b     = $this->event( 'Blue Lamp', "Blue Lamp and Nora's Kitchen", $venue );

		$this->assertTrue( ( new MergedBillDetectAbilities() )->mergeEvidence( $a, $b )['same_show'] );
	}

	public function test_cap_limits_reviews_per_run(): void {
		add_filter( 'datamachine_events_merged_bill_review_cap', static fn(): int => 2 );
		foreach ( array( 'Cedar', 'Maple', 'Birch' ) as $prefix ) {
			$this->pair( $prefix );
		}

		$this->scan();
		$this->assertCount( 3, $this->rows( 'pending' ) );
		$this->assertCount( 2, $this->jobs() );

		// The pair left over is picked up by the next run.
		$this->scan();
		$this->assertCount( 3, $this->jobs() );
	}

	public function test_no_second_job_while_one_is_in_progress(): void {
		$this->pair();
		$this->scan();
		$this->scan();
		$this->assertCount( 1, $this->jobs() );

		// Overlapping scans that lost the review state still get the same job.
		delete_option( MergedBillReviewer::STATE_OPTION );
		$this->scan();
		$this->assertCount( 1, $this->jobs() );
	}

	public function test_failed_job_leaves_events_alone_and_is_retried(): void {
		$pair = $this->pair();
		$this->scan();
		( new Jobs() )->complete_job( $this->jobs()[0], 'failed - test' );

		$this->assertBothPublished( $pair );
		$this->assertCount( 1, $this->rows( 'pending' ) );

		$this->scan();
		$this->assertCount( 2, $this->jobs() );
		$this->assertSame( 1, $this->logged( 'Merged-bill review run totals.' )[0]['failed'] );
	}

	public function test_human_owned_event_is_never_trashed(): void {
		list( $import, $human ) = $this->pair();
		update_post_meta( $human, EventOwnership::OWNERSHIP_META_KEY, 'human' );
		$this->scan();

		// The review picks the import; the human-owned event is kept anyway.
		$result = $this->decide( $this->jobs()[0], 'merge', $import );
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( 'publish', get_post_status( $human ) );
		$this->assertSame( 'trash', get_post_status( $import ) );
	}

	public function test_two_human_owned_events_are_never_merged(): void {
		$pair = $this->pair();
		update_post_meta( $pair[0], EventOwnership::OWNERSHIP_META_KEY, 'human' );
		update_post_meta( $pair[1], EventOwnership::OWNERSHIP_META_KEY, 'human' );
		$this->scan();

		$this->assertFalse( $this->decide( $this->jobs()[0], 'merge', $pair[0] )['success'] );
		$this->assertBothPublished( $pair );

		$direct = wp_get_ability( 'data-machine-events/merge-event-posts' )->execute(
			array(
				'winner_post_id' => $pair[0],
				'loser_post_id'  => $pair[1],
			)
		);
		$this->assertWPError( $direct );
		$this->assertSame( 'human_owned_loser', $direct->get_error_code() );
	}

	public function test_without_an_agent_pairs_are_queued_and_the_gap_is_logged(): void {
		delete_option( MergedBillReviewer::AGENT_OPTION );
		$this->pair();
		$this->scan();

		$this->assertCount( 1, $this->rows( 'pending' ) );
		$this->assertCount( 0, $this->jobs() );
		$logged = $this->logged( 'Merged-bill review is not configured. Pairs stay queued until a review agent is set.' );
		$this->assertSame( 1, $logged[0]['queued'] );
	}

	public function test_run_totals_are_logged_once_reviews_finish(): void {
		$merged = $this->pair( 'Cedar' );
		$this->pair( 'Maple' );
		$this->pair( 'Birch' );
		$this->pair( 'Aspen' );
		$this->scan();

		MergedBillReviewer::report();
		$this->assertSame( array(), $this->logged( 'Merged-bill review run totals.' ) );

		foreach ( $this->jobs() as $job_id ) {
			$key = EngineData::retrieve( $job_id )[ MergedBillDecideAbilities::JOB_CONTEXT_KEY ]['pair_key'];
			if ( str_contains( $key, (string) $merged[0] ) ) {
				$this->decide( $job_id, 'merge', $merged[0] );
			} elseif ( ! isset( $distinct ) ) {
				$distinct = $this->decide( $job_id, 'distinct' );
			} elseif ( ! isset( $uncertain ) ) {
				$uncertain = $this->decide( $job_id, 'uncertain' );
			} else {
				( new Jobs() )->complete_job( $job_id, 'failed - test' );
			}
		}

		MergedBillReviewer::report();
		$totals = $this->logged( 'Merged-bill review run totals.' )[0];
		$this->assertSame(
			array( 4, 1, 1, 1, 1 ),
			array( $totals['queued'], $totals['merged'], $totals['distinct'], $totals['uncertain'], $totals['failed'] )
		);
	}
}
