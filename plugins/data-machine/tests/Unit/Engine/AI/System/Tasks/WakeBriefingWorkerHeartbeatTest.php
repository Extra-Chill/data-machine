<?php
/**
 * WAKE briefing worker-heartbeat site signal (#4271).
 *
 * @package DataMachine\Tests\Unit\Engine\AI\System\Tasks
 */

namespace DataMachine\Tests\Unit\Engine\AI\System\Tasks;

use DataMachine\Cli\WorkerHealth;
use DataMachine\Core\ActionScheduler\WorkerDispatchHealth;
use DataMachine\Engine\AI\System\Tasks\WakeBriefingTask;
use WP_UnitTestCase;

final class WakeBriefingWorkerHeartbeatTest extends WP_UnitTestCase {

	/**
	 * Build a task whose heartbeat evidence comes from the given dispatch evidence.
	 *
	 * @param array<string,mixed> $evidence Dispatch evidence.
	 */
	private function taskFor( array $evidence ): WakeBriefingTask {
		$health = WorkerHealth::classify( $evidence, WorkerDispatchHealth::STALE_THRESHOLD_SECONDS );
		$signal = WorkerDispatchHealth::heartbeatSignal( $evidence, $health );

		return new class( $signal ) extends WakeBriefingTask {
			private ?array $fixture_signal;

			public function __construct( ?array $signal ) {
				$this->fixture_signal = $signal;
			}

			protected function readWorkerHeartbeatSignal(): ?array {
				return $this->fixture_signal;
			}
		};
	}

	private function signalLine( WakeBriefingTask $task ): string {
		$method = new \ReflectionMethod( WakeBriefingTask::class, 'getWorkerHeartbeatSignal' );
		$method->setAccessible( true );

		return (string) $method->invoke( $task );
	}

	/**
	 * @param array<string,mixed> $overrides Evidence overrides.
	 * @return array<string,mixed>
	 */
	private function evidence( array $overrides = array() ): array {
		return array_merge(
			array(
				'scope'                         => 'global',
				'due_count'                     => 72,
				'stale_due_sample_age_seconds'  => 120,
				'worker_heartbeat_state'        => 'absent',
				'queue_trigger_state'           => 'due',
				'queue_trigger_overdue_seconds' => 500,
			),
			$overrides
		);
	}

	public function test_emits_signal_when_heartbeat_absent_and_due_work_unclaimed(): void {
		$line = $this->signalLine( $this->taskFor( $this->evidence() ) );

		$this->assertStringStartsWith( '⚠ Data Machine worker heartbeat absent: 72 due action(s) unclaimed, queue overdue 500s', $line );
		$this->assertStringContainsString( 'wp datamachine worker run --once', $line );
	}

	public function test_no_signal_when_heartbeat_fresh(): void {
		$this->assertSame( '', $this->signalLine( $this->taskFor( $this->evidence( array( 'worker_heartbeat_state' => 'fresh' ) ) ) ) );
	}

	public function test_no_signal_when_idle(): void {
		$this->assertSame( '', $this->signalLine( $this->taskFor( $this->evidence( array( 'due_count' => 0 ) ) ) ) );
	}

	public function test_signal_reader_failure_is_soft(): void {
		$task = new class() extends WakeBriefingTask {
			public function __construct() {}

			protected function readWorkerHeartbeatSignal(): ?array {
				throw new \RuntimeException( 'scheduler tables unavailable' );
			}
		};

		$this->assertSame( '', $this->signalLine( $task ) );
	}
}
