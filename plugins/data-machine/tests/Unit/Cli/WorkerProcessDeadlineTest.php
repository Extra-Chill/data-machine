<?php
/**
 * Tests for the worker process deadline settle-then-exit path (#4301).
 *
 * @package DataMachine\Tests\Unit\Cli
 */

namespace DataMachine\Tests\Unit\Cli;

use DataMachine\Cli\WorkerProcessDeadline;
use WP_UnitTestCase;

/**
 * Worker deadline settle/exit behavior with injected clock, exit and settler.
 */
class WorkerProcessDeadlineTest extends WP_UnitTestCase {

	/**
	 * Exit statuses handed to the injected exit handler.
	 *
	 * @var int[]
	 */
	private array $exits = array();

	/**
	 * Settle calls handed to the injected settler.
	 *
	 * @var array<int,array{action_id:int,job_id:int,message:string}>
	 */
	private array $settled = array();

	/**
	 * Injected clock reading.
	 *
	 * @var int
	 */
	private int $now = 1000;

	public function set_up(): void {
		parent::set_up();

		WorkerProcessDeadline::reset();
		WorkerProcessDeadline::useClock( fn (): int => $this->now );
		WorkerProcessDeadline::useExitHandler(
			function ( int $code ): void {
				$this->exits[] = $code;
			}
		);
		WorkerProcessDeadline::useSettler(
			function ( int $action_id, int $job_id, string $message ): void {
				$this->settled[] = array(
					'action_id' => $action_id,
					'job_id'    => $job_id,
					'message'   => $message,
				);
			}
		);
	}

	public function tear_down(): void {
		WorkerProcessDeadline::reset();
		parent::tear_down();
	}

	public function test_deadline_settles_in_flight_action_and_job_before_exit(): void {
		$this->assertTrue( WorkerProcessDeadline::armClockOnly( 30 ) );
		WorkerProcessDeadline::beginAction( 77, 12 );

		$this->now = 1030;
		WorkerProcessDeadline::check();

		$this->assertCount( 1, $this->settled );
		$this->assertSame( 77, $this->settled[0]['action_id'] );
		$this->assertSame( 12, $this->settled[0]['job_id'] );
		$this->assertStringContainsString( 'worker deadline exceeded', $this->settled[0]['message'] );
		$this->assertSame( array( WorkerProcessDeadline::TIMEOUT_EXIT_CODE ), $this->exits );
		$this->assertSame(
			array(
				'action_id' => 0,
				'job_id'    => 0,
			),
			WorkerProcessDeadline::inFlight()
		);
	}

	public function test_deadline_without_in_flight_action_exits_cleanly(): void {
		WorkerProcessDeadline::armClockOnly( 30 );
		WorkerProcessDeadline::beginAction( 77, 12 );
		WorkerProcessDeadline::endAction( 77 );

		WorkerProcessDeadline::check();

		$this->assertSame( array(), $this->settled );
		$this->assertSame( array( WorkerProcessDeadline::TIMEOUT_EXIT_CODE ), $this->exits );
	}

	public function test_second_fire_escalates_without_settling_again(): void {
		WorkerProcessDeadline::armClockOnly( 30 );
		WorkerProcessDeadline::beginAction( 5, 0 );

		WorkerProcessDeadline::check();
		WorkerProcessDeadline::check();

		$this->assertCount( 1, $this->settled );
		$this->assertSame(
			array( WorkerProcessDeadline::TIMEOUT_EXIT_CODE, WorkerProcessDeadline::TIMEOUT_EXIT_CODE + 1 ),
			$this->exits
		);
	}

	public function test_settler_failure_still_exits(): void {
		WorkerProcessDeadline::useSettler(
			static function (): void {
				throw new \RuntimeException( 'store unavailable' );
			}
		);
		WorkerProcessDeadline::armClockOnly( 30 );
		WorkerProcessDeadline::beginAction( 9, 3 );

		WorkerProcessDeadline::check();

		$this->assertSame( array( WorkerProcessDeadline::TIMEOUT_EXIT_CODE ), $this->exits );
	}

	public function test_end_action_ignores_a_different_action(): void {
		WorkerProcessDeadline::beginAction( 10, 4 );
		WorkerProcessDeadline::endAction( 11 );

		$this->assertSame(
			array(
				'action_id' => 10,
				'job_id'    => 4,
			),
			WorkerProcessDeadline::inFlight()
		);
	}

	public function test_remaining_seconds_follow_the_injected_clock(): void {
		$this->assertNull( WorkerProcessDeadline::remainingSeconds() );
		$this->assertNull( WorkerProcessDeadline::deadlineAt() );

		WorkerProcessDeadline::armClockOnly( 300 );
		$this->assertSame( 1300, WorkerProcessDeadline::deadlineAt() );
		$this->assertSame( 300, WorkerProcessDeadline::remainingSeconds() );

		$this->now = 1250;
		$this->assertSame( 50, WorkerProcessDeadline::remainingSeconds() );

		$this->now = 1400;
		$this->assertSame( 0, WorkerProcessDeadline::remainingSeconds() );
	}

	public function test_unarmed_check_does_nothing(): void {
		WorkerProcessDeadline::check();

		$this->assertSame( array(), $this->exits );
		$this->assertSame( array(), $this->settled );
	}
}
