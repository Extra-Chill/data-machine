<?php
/**
 * Absent/stale worker heartbeat signal derived from WorkerHealth evidence (#4271).
 *
 * @package DataMachine\Tests\Unit\Core\ActionScheduler
 */

namespace DataMachine\Tests\Unit\Core\ActionScheduler;

use DataMachine\Abilities\SystemAbilities;
use DataMachine\Cli\WorkerHealth;
use DataMachine\Core\ActionScheduler\WorkerDispatchHealth;
use WP_UnitTestCase;

final class WorkerDispatchHealthTest extends WP_UnitTestCase {

	/**
	 * Build a snapshot-shaped array classified through the real WorkerHealth.
	 *
	 * @param array<string,mixed> $overrides Evidence overrides.
	 * @return array<string,mixed>
	 */
	private function snapshot( array $overrides = array() ): array {
		$evidence = array_merge(
			array(
				'scope'                         => 'global',
				'due_count'                     => 72,
				'stale_due_sample_age_seconds'  => 120,
				'concurrency_deferred_actions'  => 0,
				'worker_heartbeat_state'        => 'absent',
				'queue_trigger_state'           => 'due',
				'queue_trigger_overdue_seconds' => 500,
			),
			$overrides
		);

		return array(
			'dispatch_evidence' => $evidence,
			'health'            => WorkerHealth::classify( $evidence, WorkerDispatchHealth::STALE_THRESHOLD_SECONDS ),
		);
	}

	public function test_signal_present_when_heartbeat_absent_and_due_work_unclaimed(): void {
		$snapshot = $this->snapshot();
		$this->assertSame( 'due_work_unclaimed', $snapshot['health']['condition'] );

		$signal = WorkerDispatchHealth::heartbeatSignal( $snapshot['dispatch_evidence'], $snapshot['health'] );

		$this->assertIsArray( $signal );
		$this->assertSame( 72, $signal['due_count'] );
		$this->assertSame( 500, $signal['overdue_seconds'] );
		$this->assertSame( 'Data Machine worker heartbeat absent: 72 due action(s) unclaimed, queue overdue 500s', $signal['message'] );
		$this->assertSame( 'wp datamachine worker run --once', $signal['recommendation']['command'] );
	}

	public function test_signal_present_when_heartbeat_stale(): void {
		$snapshot = $this->snapshot( array( 'worker_heartbeat_state' => 'stale' ) );
		$signal   = WorkerDispatchHealth::heartbeatSignal( $snapshot['dispatch_evidence'], $snapshot['health'] );

		$this->assertIsArray( $signal );
		$this->assertSame( 'stale', $signal['worker_heartbeat_state'] );
	}

	public function test_no_signal_when_heartbeat_fresh(): void {
		$snapshot = $this->snapshot( array( 'worker_heartbeat_state' => 'fresh' ) );

		$this->assertNull( WorkerDispatchHealth::heartbeatSignal( $snapshot['dispatch_evidence'], $snapshot['health'] ) );
	}

	public function test_recent_once_run_is_not_a_live_claim_or_dispatcher_outage(): void {
		$report = WorkerDispatchHealth::healthReport(
			$this->snapshot(
				array(
					'due_count'                    => 8,
					'queue_trigger_state'          => 'overdue',
					'stale_due_sample_age_seconds' => 1800,
					'worker_heartbeat_state'       => 'recent_run',
				)
			)
		);

		$this->assertSame( 'worker_ran_recently', $report['condition'] );
		$this->assertSame( 'ok', $report['status'] );
		$this->assertNull( $report['worker_heartbeat'] );
	}

	public function test_no_signal_when_idle(): void {
		$snapshot = $this->snapshot( array( 'due_count' => 0 ) );
		$this->assertSame( 'no_due_work', $snapshot['health']['condition'] );

		$this->assertNull( WorkerDispatchHealth::heartbeatSignal( $snapshot['dispatch_evidence'], $snapshot['health'] ) );
	}

	public function test_health_report_warns_with_existing_recommendation(): void {
		$report = WorkerDispatchHealth::healthReport( $this->snapshot() );

		$this->assertSame( 'warning', $report['status'] );
		$this->assertSame( 'due_work_unclaimed', $report['condition'] );
		$this->assertStringContainsString( 'heartbeat absent', $report['message'] );
		$this->assertStringContainsString( 'wp datamachine worker run --once', $report['recommendation'] );
		$this->assertIsArray( $report['worker_heartbeat'] );
	}

	public function test_health_report_ok_when_fresh_or_idle(): void {
		foreach ( array( array( 'worker_heartbeat_state' => 'fresh' ), array( 'due_count' => 0 ) ) as $overrides ) {
			$report = WorkerDispatchHealth::healthReport( $this->snapshot( $overrides ) );

			$this->assertSame( 'ok', $report['status'] );
			$this->assertNull( $report['worker_heartbeat'] );
			$this->assertArrayNotHasKey( 'message', $report );
			$this->assertArrayNotHasKey( 'recommendation', $report );
		}
	}

	public function test_system_health_registers_worker_check(): void {
		$result = ( new SystemAbilities() )->executeHealthCheck( array( 'types' => array( 'worker' ) ) );

		$this->assertArrayHasKey( 'worker', $result['results'] );
		$this->assertContains( $result['results']['worker']['result']['status'] ?? null, array( 'ok', 'warning' ) );
	}
}
