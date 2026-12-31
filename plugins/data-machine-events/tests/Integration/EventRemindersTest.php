<?php
/**
 * Event reminders as scheduled message flows (#4322).
 *
 * @package DataMachineEvents\Tests\Integration
 */

namespace DataMachineEvents\Tests\Integration;

use DataMachine\Abilities\Engine\DrainJobAbility;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\PluginSettings;
use DataMachine\Engine\Scheduling\FlowRoutines;
use DataMachineEvents\Abilities\EventReminderAbilities;
use DataMachineEvents\Abilities\EventUpsertAbilities;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventReminders;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Promoter_Taxonomy;
use DataMachineEvents\Core\Venue_Taxonomy;
use WP_UnitTestCase;

class EventRemindersTest extends WP_UnitTestCase {
	private int $admin_id = 0;
	private string $suffix = '';

	private const REMINDER = array(
		'offset_minutes' => 60,
		'connector'      => 'test-connector',
		'recipient'      => 'thread-123',
	);

	public function setUp(): void {
		parent::setUp();

		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		if ( ! taxonomy_exists( 'promoter' ) ) {
			Promoter_Taxonomy::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}

		update_option( 'timezone_string', 'America/New_York' );
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->suffix   = uniqid();
		( new Agents() )->create_if_missing( 'event-reminder-owner-' . $this->admin_id, 'Event Reminder Owner', $this->admin_id );
		PluginSettings::update( array( 'system_agent_slug' => 'event-reminder-owner-' . $this->admin_id ) );
	}

	public function tearDown(): void {
		PluginSettings::update( array( 'system_agent_slug' => '' ) );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_create_schedules_one_dispatch_flow_at_the_local_start_minus_offset_across_dst(): void {
		// 10:30 New York is 14:30 UTC in July (EDT) and 15:30 UTC in November (EST).
		$summer = $this->upsert( 'summer', '2031-07-03', '10:30', array( self::REMINDER ) );
		$winter = $this->upsert( 'winter', '2031-11-04', '10:30', array( self::REMINDER ) );

		$this->assertSame( array( '2031-07-03T13:30:00+00:00' ), array_column( $summer['reminders'], 'fire_at' ) );
		$this->assertSame( array( '2031-11-04T14:30:00+00:00' ), array_column( $winter['reminders'], 'fire_at' ) );

		$entry = $summer['reminders'][0];
		$this->assertSame( gmmktime( 13, 30, 0, 7, 3, 2031 ), $this->pendingRun( $entry['flow_id'] ), 'Exactly one one-time run is queued at the reminder time.' );

		$flow = ( new Flows() )->get_flow( $entry['flow_id'] );
		$this->assertNotNull( $flow );
		$this->assertSame( 'one_time', $flow['scheduling_config']['interval'] ?? null );
		$step = array_values( $flow['flow_config'] )[0];
		$this->assertSame( 'message', $step['step_type'] );
		$settings = $step['flow_step_settings'] ?? $step['handler_config'] ?? array();
		$this->assertSame( 'test-connector', $settings['connector'] ?? null );
		$this->assertSame( 'thread-123', $settings['recipient'] ?? null );
		$this->assertStringContainsString( 'Reminder Event summer ' . $this->suffix, $settings['message'] ?? '' );
		$this->assertStringContainsString( 'Thu, Jul 3 at 10:30 AM EDT', $settings['message'] ?? '' );
	}

	public function test_rerunning_the_same_upsert_keeps_the_same_flow(): void {
		$first  = $this->upsert( 'repeat', '2031-07-10', '19:00', array( self::REMINDER ) );
		$second = $this->upsert( 'repeat', '2031-07-10', '19:00', array( self::REMINDER ) );
		$third  = $this->upsert( 'repeat', '2031-07-10', '19:00', null );

		$this->assertSame( $first['event_id'], $second['event_id'] );
		$this->assertSame( array_column( $first['reminders'], 'flow_id' ), array_column( $second['reminders'], 'flow_id' ) );
		$this->assertArrayNotHasKey( 'reminders', $third, 'Omitting reminders leaves them alone.' );
		$this->assertCount( 1, EventReminders::upcoming( $first['event_id'] ) );
		$this->assertSame( $first['reminders'][0]['flow_id'], EventReminders::upcoming( $first['event_id'] )[0]['flow_id'] );
		$this->assertSame( 1, $this->pendingRunCount( $first['reminders'][0]['flow_id'] ) );
	}

	public function test_moving_the_event_reschedules_and_deleting_cancels(): void {
		$created = $this->upsert( 'moving', '2031-07-17', '19:00', array( self::REMINDER ) );
		$old     = $created['reminders'][0]['flow_id'];

		$moved = $this->upsert( 'moving', '2031-07-17', '21:00', null );
		$this->assertSame( $created['event_id'], $moved['event_id'] );
		$this->assertNull( ( new Flows() )->get_flow( $old ), 'The old reminder flow is gone.' );
		$this->assertSame( 0, $this->pendingRunCount( $old ) );

		$now = EventReminders::upcoming( $created['event_id'] );
		$this->assertCount( 1, $now );
		$this->assertSame( '2031-07-18T00:00:00+00:00', $now[0]['fire_at'], '21:00 EDT minus an hour.' );
		$new = $now[0]['flow_id'];
		$this->assertSame( gmmktime( 0, 0, 0, 7, 18, 2031 ), $this->pendingRun( $new ) );

		wp_trash_post( $created['event_id'] );
		$this->assertSame( array(), EventReminders::upcoming( $created['event_id'] ), 'Trashing (cancelling) the event cancels its reminders.' );
		$this->assertNull( ( new Flows() )->get_flow( $new ) );
		$this->assertSame( 0, $this->pendingRunCount( $new ) );

		$deleted = $this->upsert( 'deleted', '2031-07-24', '19:00', array( self::REMINDER ) );
		$flow_id = $deleted['reminders'][0]['flow_id'];
		wp_delete_post( $deleted['event_id'], true );
		$this->assertNull( ( new Flows() )->get_flow( $flow_id ), 'Permanent deletion cancels too.' );
		$this->assertSame( 0, $this->pendingRunCount( $flow_id ) );
	}

	public function test_set_ability_replaces_reminders_and_list_ability_orders_them(): void {
		$created  = $this->upsert( 'ability', '2031-08-07', '19:00', null );
		$event_id = $created['event_id'];
		$ability  = new EventReminderAbilities();

		$invalid = $ability->executeSet(
			array(
				'event_id'  => $event_id,
				'reminders' => array( array( 'offset_minutes' => 30 ) ),
			)
		);
		$this->assertWPError( $invalid );
		$this->assertSame( array(), EventReminders::upcoming( $event_id ) );

		$set = $ability->executeSet(
			array(
				'event_id'  => $event_id,
				'reminders' => array(
					array(
						'offset_minutes' => 15,
						'connector'      => 'test-connector',
						'recipient'      => 'thread-123',
					),
					self::REMINDER,
					self::REMINDER,
				),
			)
		);
		$this->assertIsArray( $set );
		$this->assertCount( 2, $set['reminders'], 'Duplicate reminders collapse.' );
		$this->assertSame( array( 60, 15 ), array_column( $set['scheduled'], 'offset_minutes' ), 'Soonest first.' );

		$listed = $ability->executeList( array( 'event_id' => $event_id ) );
		$this->assertSame( array_column( $set['scheduled'], 'flow_id' ), array_column( $listed['reminders'], 'flow_id' ) );
		$this->assertContains( $event_id, array_column( $ability->executeList( array() )['reminders'], 'event_id' ) );

		$flow_ids = array_column( $set['scheduled'], 'flow_id' );
		$cleared  = $ability->executeSet(
			array(
				'event_id'  => $event_id,
				'reminders' => array(),
			)
		);
		$this->assertSame( array(), $cleared['scheduled'] );
		foreach ( $flow_ids as $flow_id ) {
			$this->assertNull( ( new Flows() )->get_flow( $flow_id ) );
		}
	}

	public function test_an_editor_can_remove_reminders_but_not_send_messages_through_them(): void {
		$created  = $this->upsert( 'editor', '2031-08-28', '19:00', array( self::REMINDER ) );
		$event_id = $created['event_id'];
		$ability  = new EventReminderAbilities();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( current_user_can( 'edit_others_posts' ) );
		$other = array_merge( self::REMINDER, array( 'recipient' => 'thread-456' ) );

		$set = $ability->executeSet(
			array(
				'event_id'  => $event_id,
				'reminders' => array( $other ),
			)
		);
		$this->assertWPError( $set );
		$this->assertSame( 'reminder_forbidden', $set->get_error_code() );

		$before = (int) wp_count_posts( Event_Post_Type::POST_TYPE )->publish;
		$upsert = ( new EventUpsertAbilities() )->executeUpsertEvent(
			array(
				'source'    => 'event-reminders-test',
				'source_id' => 'editor-new-' . $this->suffix,
				'event'     => array(
					'title'     => 'Editor Event ' . $this->suffix,
					'startDate' => '2031-08-29',
				),
				'reminders' => array( $other ),
			)
		);
		$this->assertWPError( $upsert );
		$this->assertSame( 'reminder_forbidden', $upsert->get_error_code() );
		$this->assertSame( $before, (int) wp_count_posts( Event_Post_Type::POST_TYPE )->publish, 'Nothing is written.' );
		$this->assertSame( array( 'thread-123' ), array_column( EventReminders::upcoming( $event_id ), 'recipient' ) );

		$cleared = $ability->executeSet(
			array(
				'event_id'  => $event_id,
				'reminders' => array(),
			)
		);
		$this->assertIsArray( $cleared );
		$this->assertSame( array(), EventReminders::upcoming( $event_id ) );
		$this->assertNull( ( new Flows() )->get_flow( $created['reminders'][0]['flow_id'] ) );
	}

	public function test_a_finished_reminder_run_deletes_its_flow(): void {
		$created = $this->upsert( 'finished', '2031-08-14', '19:00', array( self::REMINDER ) );
		$flow_id = $created['reminders'][0]['flow_id'];
		$flow    = ( new Flows() )->get_flow( $flow_id );
		$jobs    = new Jobs();

		$parent_job = (int) $jobs->create_job(
			array(
				'pipeline_id' => (int) $flow['pipeline_id'],
				'flow_id'     => $flow_id,
				'source'      => 'pipeline',
				'label'       => 'Reminder run',
			)
		);
		$child_job  = (int) $jobs->create_job(
			array(
				'pipeline_id'   => (int) $flow['pipeline_id'],
				'flow_id'       => $flow_id,
				'source'        => 'pipeline',
				'label'         => 'Dispatch message',
				'parent_job_id' => $parent_job,
			)
		);

		do_action( 'datamachine_job_complete', $child_job, 'completed' );
		$this->assertNotNull( ( new Flows() )->get_flow( $flow_id ), 'A child job finishing first leaves the flow for its parent.' );

		do_action( 'datamachine_job_complete', $parent_job, 'completed' );
		$this->assertNull( ( new Flows() )->get_flow( $flow_id ) );
		$this->assertSame( array(), EventReminders::scheduled( $created['event_id'] ) );
		$this->assertSame( array(), get_post_meta( $created['event_id'], EventReminders::FLOW_META ) );
	}

	public function test_a_reminder_run_dispatches_the_message_as_the_agent_owner_and_cleans_up(): void {
		$created = $this->upsert( 'delivered', '2031-08-21', '19:00', array( self::REMINDER ) );
		$flow_id = $created['reminders'][0]['flow_id'];
		$sent    = array();
		$handler = static function () use ( &$sent ) {
			return static function ( array $input ) use ( &$sent ) {
				$sent[] = $input;
				return array(
					'sent'       => true,
					'connector'  => $input['connector'],
					'recipient'  => $input['recipient'],
					'message_id' => 'msg-1',
				);
			};
		};
		add_filter( 'wp_agent_dispatch_message_handler', $handler, 1 );

		// Run the reminder's own scheduled action the way Action Scheduler
		// does: inside its queue runner, with no logged-in user.
		$action_ids = as_get_scheduled_actions(
			array(
				'hook'   => FlowRoutines::ONE_TIME_HOOK,
				'args'   => array( 'flow_id' => $flow_id ),
				'group'  => FlowRoutines::ONE_TIME_GROUP,
				'status' => 'pending',
			),
			'ids'
		);
		$this->assertCount( 1, $action_ids );
		$drained = null;
		$runner  = static function () use ( $action_ids, $flow_id, &$drained ) {
			\ActionScheduler::runner()->process_action( (int) reset( $action_ids ), 'event-reminders-test' );
			$jobs = ( new Jobs() )->get_jobs_for_flow( $flow_id );
			$job  = is_array( $jobs ) && ! empty( $jobs ) ? reset( $jobs ) : null;
			if ( is_array( $job ) ) {
				$drained = ( new DrainJobAbility() )->execute(
					array(
						'job_id'         => (int) $job['job_id'],
						'step_budget'    => 10,
						'time_budget_ms' => 20000,
					)
				);
			}
		};
		wp_set_current_user( 0 );
		add_action( 'action_scheduler_run_queue', $runner );
		do_action( 'action_scheduler_run_queue', 'event-reminders-test' );
		remove_action( 'action_scheduler_run_queue', $runner );
		remove_filter( 'wp_agent_dispatch_message_handler', $handler, 1 );

		$this->assertIsArray( $drained, 'The scheduled action started a job for the reminder flow.' );
		$this->assertTrue( $drained['success'] ?? false, wp_json_encode( $drained ) );
		$this->assertCount( 1, $sent, 'Exactly one message goes out. ' . wp_json_encode( $drained ) );
		$this->assertSame( 'test-connector', $sent[0]['connector'] );
		$this->assertSame( 'thread-123', $sent[0]['recipient'] );
		$this->assertStringContainsString( 'Reminder Event delivered ' . $this->suffix, $sent[0]['message'] );
		$this->assertNull( ( new Flows() )->get_flow( $flow_id ), 'The one-shot flow deletes itself after the run.' );
		$this->assertSame( array(), EventReminders::scheduled( $created['event_id'] ) );
	}

	private function upsert( string $name, string $date, string $time, ?array $reminders ): array {
		wp_set_current_user( $this->admin_id );
		$input = array(
			'source'    => 'event-reminders-test',
			'source_id' => $name . '-' . $this->suffix,
			'event'     => array(
				'title'        => 'Reminder Event ' . $name . ' ' . $this->suffix,
				'description'  => '<p>Reminder body.</p>',
				'startDate'    => $date,
				'startTime'    => $time,
				'venue'        => 'Reminder Venue ' . $name . ' ' . $this->suffix,
				'venueAddress' => '1 Reminder Street',
				'venueCity'    => 'Charleston',
				'venueState'   => 'SC',
				'venueCountry' => 'US',
				'ticketUrl'    => 'https://tickets.example/reminder-' . $name . '-' . $this->suffix,
			),
		);
		if ( null !== $reminders ) {
			$input['reminders'] = $reminders;
		}

		$result = ( new EventUpsertAbilities() )->executeUpsertEvent( $input );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertTrue( $result['success'] );

		return $result;
	}

	private function pendingRun( int $flow_id ): int {
		$this->assertSame( 1, $this->pendingRunCount( $flow_id ) );
		return (int) as_next_scheduled_action( FlowRoutines::ONE_TIME_HOOK, array( 'flow_id' => $flow_id ), FlowRoutines::ONE_TIME_GROUP );
	}

	private function pendingRunCount( int $flow_id ): int {
		return count(
			as_get_scheduled_actions(
				array(
					'hook'     => FlowRoutines::ONE_TIME_HOOK,
					'args'     => array( 'flow_id' => $flow_id ),
					'group'    => FlowRoutines::ONE_TIME_GROUP,
					'status'   => 'pending',
					'per_page' => 10,
				),
				'ids'
			)
		);
	}
}
