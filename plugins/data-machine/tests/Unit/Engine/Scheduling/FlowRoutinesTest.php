<?php
/**
 * FlowRoutines adapter tests: interval resolution, sync idempotence,
 * manual teardown, and substrate permission allow-list.
 *
 * @package DataMachine\Tests\Unit\Engine\Scheduling
 */

namespace DataMachine\Tests\Unit\Engine\Scheduling;

use AgentsAPI\AI\Routines\WP_Agent_Routine;
use AgentsAPI\AI\Routines\WP_Agent_Routine_Action_Scheduler_Bridge;
use AgentsAPI\AI\Routines\WP_Agent_Routine_Registry;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Engine\Scheduling\FlowRoutines;
use WP_UnitTestCase;

class FlowRoutinesTest extends WP_UnitTestCase {

	private int $pipeline_id;
	/** @var int[] */
	private array $flow_ids = array();

	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pipeline          = wp_get_ability( 'datamachine/create-pipeline' )->execute( array( 'pipeline_name' => 'Routines adapter' ) );
		$this->pipeline_id = (int) $pipeline['pipeline_id'];
	}

	public function tear_down(): void {
		$flows = new Flows();
		foreach ( $this->flow_ids as $flow_id ) {
			FlowRoutines::unschedule( $flow_id );
			$flows->delete_flow( $flow_id );
		}
		$this->flow_ids = array();
		( new Pipelines() )->delete_pipeline( $this->pipeline_id );

		foreach ( WP_Agent_Routine_Registry::all() as $routine ) {
			if ( str_starts_with( $routine->get_id(), 'flow-' ) ) {
				WP_Agent_Routine_Registry::unregister( $routine->get_id() );
			}
		}
		WP_Agent_Routine_Registry::reset();

		parent::tear_down();
	}

	public function test_interval_seconds_resolves_aliases_and_special_keys(): void {
		$this->assertSame( DAY_IN_SECONDS, FlowRoutines::interval_seconds( 'daily' ) );
		$this->assertSame( HOUR_IN_SECONDS * 6, FlowRoutines::interval_seconds( 'every_6_hours' ), 'Aliases must resolve through the canonical table.' );
		$this->assertSame( HOUR_IN_SECONDS * 6, FlowRoutines::interval_seconds( 'qtrdaily' ) );
		$this->assertNull( FlowRoutines::interval_seconds( 'manual' ) );
		$this->assertNull( FlowRoutines::interval_seconds( 'one_time' ) );
		$this->assertNull( FlowRoutines::interval_seconds( 'cron' ) );
		$this->assertNull( FlowRoutines::interval_seconds( null ) );
		$this->assertNull( FlowRoutines::interval_seconds( 'not_an_interval' ) );
	}

	public function test_sync_is_idempotent_and_does_not_reset_timers(): void {
		$flow_id = $this->create_flow( 'Idempotent flow' );

		$this->assertTrue( FlowRoutines::sync( $flow_id, array( 'interval' => 'hourly' ) ) );

		$first = $this->pending_routine_action_id( $flow_id );
		$this->assertGreaterThan( 0, $first, 'First sync must schedule a pending routine action.' );

		$this->assertTrue( FlowRoutines::sync( $flow_id, array( 'interval' => 'hourly' ) ), 'Second identical sync must be a no-op success.' );

		$this->assertSame( $first, $this->pending_routine_action_id( $flow_id ), 'Idempotent sync must not reschedule the chain.' );
	}

	public function test_sync_manual_unregisters_the_routine_and_cancels_coverage(): void {
		$flow_id = $this->create_flow( 'Manual teardown flow' );

		$this->assertTrue( FlowRoutines::sync( $flow_id, array( 'interval' => 'daily' ) ) );
		$this->assertGreaterThan( 0, $this->pending_routine_action_id( $flow_id ) );

		$this->assertTrue( FlowRoutines::sync( $flow_id, array( 'interval' => 'manual' ), true ) );

		$this->assertSame( 0, $this->pending_routine_action_id( $flow_id ), 'Manual flow must have no pending routine action.' );
		$this->assertNull( FlowRoutines::next_run( $flow_id ) );

		$stored = ( new Flows() )->get_flow_scheduling( $flow_id );
		$this->assertSame( 'manual', (string) ( $stored['interval'] ?? '' ) );
	}

	public function test_cron_flow_runs_and_reports_its_next_run_on_the_sites_clock(): void {
		update_option( 'timezone_string', 'America/New_York' );
		$flow_id = $this->create_flow( 'Morning flow' );
		$this->assertTrue( FlowRoutines::sync( $flow_id, array( 'interval' => 'cron', 'cron_expression' => '0 9 * * *' ) ) );

		$next = (int) $this->next_wake( FlowRoutines::routine_id( $flow_id ) );
		$this->assertSame( '09:00', wp_date( 'H:i', $next ) );
		$this->assertSame( 'Next: ' . wp_date( 'Y-m-d H:i:s T', $next ), FlowRoutines::describe_cron_expression( '0 9 * * *' ) );
	}

	public function test_cron_flow_with_a_timezone_runs_on_its_own_clock(): void {
		update_option( 'timezone_string', 'America/New_York' );
		$flow_id  = $this->create_flow( 'Paris flow' );
		$schedule = static fn( string $timezone ) => wp_get_ability( 'datamachine/update-flow' )->execute(
			array(
				'flow_id'           => $flow_id,
				'scheduling_config' => array(
					'interval'        => 'cron',
					'cron_expression' => '0 9 * * *',
					'timezone'        => $timezone,
				),
			)
		);

		$this->assertWPError( $schedule( 'Europe/Nowhere' ) );
		$this->assertNotWPError( $schedule( 'Europe/Paris' ) );

		$next = (int) $this->next_wake( FlowRoutines::routine_id( $flow_id ) );
		$this->assertSame( '09:00', wp_date( 'H:i', $next, new \DateTimeZone( 'Europe/Paris' ) ) );
	}

	public function test_permission_filter_allows_owned_flow_routines_and_denies_others(): void {
		$flow_id = $this->create_flow( 'Permission flow' );
		$this->assertTrue( FlowRoutines::sync( $flow_id, array( 'interval' => 'hourly' ) ) );

		$owned = new WP_Agent_Routine(
			FlowRoutines::routine_id( $flow_id ),
			array(
				'ability'  => 'datamachine/run-flow',
				'input'    => array( 'flow_id' => $flow_id ),
				'interval' => HOUR_IN_SECONDS,
			)
		);
		$this->assertTrue( FlowRoutines::filter_ability_permission( false, $owned, null ) );

		$foreign = new WP_Agent_Routine(
			'flow-999999999',
			array(
				'ability'  => 'datamachine/run-flow',
				'input'    => array( 'flow_id' => 999999999 ),
				'interval' => HOUR_IN_SECONDS,
			)
		);
		$this->assertFalse( FlowRoutines::filter_ability_permission( false, $foreign, null ), 'Unregistered routine ids must stay denied.' );

		$cross_target = new WP_Agent_Routine(
			FlowRoutines::routine_id( $flow_id ),
			array(
				'ability'  => 'datamachine/delete-flow',
				'input'    => array( 'flow_id' => $flow_id ),
				'interval' => HOUR_IN_SECONDS,
			)
		);
		$this->assertFalse( FlowRoutines::filter_ability_permission( false, $cross_target, null ), 'Routine ids may not execute abilities outside the allow-list.' );
	}

	public function test_paused_system_routine_stays_paused_until_resumed(): void {
		$routine_id = FlowRoutines::system_routine_id( 'job_reaper' );
		$this->boot_new_request();
		$this->assertNotNull( $this->next_wake( $routine_id ), 'The built-in routine starts out scheduled.' );

		$this->assertTrue( wp_pause_routine( $routine_id ) );
		$this->boot_new_request();
		$this->assertTrue( WP_Agent_Routine_Registry::backend()->is_paused( $routine_id ) );
		$this->assertNull( $this->next_wake( $routine_id ), 'Boot must not schedule a paused routine.' );

		$this->assertTrue( wp_resume_routine( $routine_id ), 'A paused routine must stay known to the registry.' );
		$this->boot_new_request();
		$this->assertFalse( WP_Agent_Routine_Registry::backend()->is_paused( $routine_id ) );
		$this->assertNotNull( $this->next_wake( $routine_id ) );
	}

	/** Drop per-request routine state, then boot as the next request would. */
	private function boot_new_request(): void {
		WP_Agent_Routine_Registry::reset();
		WP_Agent_Routine_Registry::reset_backend();
		WP_Agent_Routine_Action_Scheduler_Bridge::instance()->reset_pending_cache_for_tests();
		FlowRoutines::boot();
	}

	private function next_wake( string $routine_id ): ?int {
		return WP_Agent_Routine_Registry::backend()->next_runs( array( $routine_id ) )[ $routine_id ];
	}

	private function create_flow( string $name ): int {
		$result           = wp_get_ability( 'datamachine/create-flow' )->execute(
			array(
				'pipeline_id'       => $this->pipeline_id,
				'flow_name'         => $name,
				'scheduling_config' => array( 'interval' => 'manual' ),
			)
		);
		$flow_id          = (int) $result['flow_id'];
		$this->flow_ids[] = $flow_id;

		return $flow_id;
	}

	private function pending_routine_action_id( int $flow_id ): int {
		$timestamp = as_next_scheduled_action(
			\AgentsAPI\AI\Routines\WP_Agent_Routine_Action_Scheduler_Bridge::SCHEDULED_HOOK,
			array( 'routine_id' => FlowRoutines::routine_id( $flow_id ) ),
			\AgentsAPI\AI\Routines\WP_Agent_Routine_Action_Scheduler_Bridge::GROUP
		);

		return is_int( $timestamp ) && $timestamp > 0 ? $timestamp : 0;
	}
}
