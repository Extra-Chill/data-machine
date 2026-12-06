<?php
/**
 * Tests for per-action worker time budgets (#4301).
 *
 * @package DataMachine\Tests\Unit\Core\ActionScheduler
 */

namespace DataMachine\Tests\Unit\Core\ActionScheduler;

use DataMachine\Cli\Commands\DrainCommand;
use DataMachine\Cli\Commands\WorkerCommand;
use DataMachine\Cli\WorkerProcessDeadline;
use DataMachine\Core\ActionScheduler\ActionTimeBudget;
use WP_UnitTestCase;

/**
 * Claim-time budget checks for default and declared task budgets.
 */
class ActionTimeBudgetTest extends WP_UnitTestCase {

	private const NOW = 10000;

	/**
	 * Fixed clock for claim predicates.
	 *
	 * @var \Closure
	 */
	private \Closure $clock;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( '\WP_CLI_Command' ) ) {
			require_once dirname( __DIR__, 3 ) . '/Doubles/AccessActionsCliCommand.php';
		}
		$this->clock = static fn (): int => self::NOW;
		add_filter( 'datamachine_task_time_budgets', array( $this, 'declare_slow_task_budget' ) );
	}

	public function tear_down(): void {
		remove_filter( 'datamachine_task_time_budgets', array( $this, 'declare_slow_task_budget' ) );
		WorkerProcessDeadline::reset();
		parent::tear_down();
	}

	/**
	 * Declare a generic slow task needing 600 seconds.
	 *
	 * @param array<string,int> $budgets Budgets.
	 * @return array<string,int>
	 */
	public function declare_slow_task_budget( array $budgets ): array {
		$budgets['slow_test_task'] = 600;
		return $budgets;
	}

	public function test_claim_skips_any_action_when_remaining_is_below_default_budget(): void {
		$deferred = 0;
		$filter   = ActionTimeBudget::claimFilter( self::NOW + ActionTimeBudget::DEFAULT_SECONDS - 1, 30, $this->clock, $deferred );

		$this->assertInstanceOf( \Closure::class, $filter );
		$this->assertFalse( $filter( $this->action( 'datamachine_execute_step', array( 'job_id' => 0 ) ) ) );
		$this->assertSame( 1, $deferred );
	}

	public function test_claim_skips_declared_budget_task_but_starts_default_action(): void {
		$deferred = 0;
		$filter   = ActionTimeBudget::claimFilter( self::NOW + 120, 30, $this->clock, $deferred );

		$this->assertInstanceOf( \Closure::class, $filter );
		$this->assertFalse( $filter( $this->action( 'datamachine_task_test', array( 'task_type' => 'slow_test_task' ) ) ) );
		$this->assertTrue( $filter( $this->action( 'datamachine_task_test', array( 'task_type' => 'quick_test_task' ) ) ) );
		$this->assertSame( 1, $deferred );
	}

	public function test_claim_starts_declared_budget_task_when_enough_time_remains(): void {
		$deferred = 0;
		$filter   = ActionTimeBudget::claimFilter( self::NOW + 600, 0, $this->clock, $deferred );

		$this->assertInstanceOf( \Closure::class, $filter );
		$this->assertTrue( $filter( $this->action( 'datamachine_task_test', array( 'task_type' => 'slow_test_task' ) ) ) );
		$this->assertSame( 0, $deferred );
	}

	public function test_no_filter_when_budget_is_ample_for_the_whole_window(): void {
		$this->assertNull( ActionTimeBudget::claimFilter( self::NOW + 3600, 60, $this->clock ) );
	}

	public function test_required_seconds_uses_declared_budget_or_default(): void {
		$this->assertSame( 600, ActionTimeBudget::requiredSeconds( 'any_hook', array( array( 'task_type' => 'slow_test_task' ) ) ) );
		$this->assertSame( ActionTimeBudget::DEFAULT_SECONDS, ActionTimeBudget::requiredSeconds( 'any_hook', array( 'task_type' => 'unknown' ) ) );
		$this->assertSame( ActionTimeBudget::DEFAULT_SECONDS, ActionTimeBudget::requiredSeconds( 'any_hook', array() ) );
	}

	public function test_default_budget_is_filterable(): void {
		$lower = static fn (): int => 5;
		add_filter( 'datamachine_worker_action_default_budget', $lower );

		$this->assertTrue( ActionTimeBudget::canStart( 5, ActionTimeBudget::requiredSeconds( 'any_hook', array() ) ) );

		remove_filter( 'datamachine_worker_action_default_budget', $lower );
	}

	public function test_action_budget_deadline_respects_stop_before_timeout(): void {
		$this->assertSame( 0, DrainCommand::actionBudgetDeadline( self::NOW, 0, 30 ) );
		$this->assertSame( self::NOW + 270, DrainCommand::actionBudgetDeadline( self::NOW, 300, 30 ) );
	}

	public function test_worker_budget_deadline_is_capped_by_process_deadline(): void {
		WorkerProcessDeadline::useClock( static fn (): int => self::NOW );
		WorkerProcessDeadline::armClockOnly( 200 );

		$this->assertSame( self::NOW + 170, WorkerCommand::actionBudgetDeadline( self::NOW, 300, 30 ) );
	}

	/**
	 * Build an unsaved Action Scheduler action.
	 *
	 * @param string              $hook Hook.
	 * @param array<string,mixed> $args Args payload.
	 */
	private function action( string $hook, array $args ): \ActionScheduler_Action {
		return new \ActionScheduler_Action( $hook, array( $args ) );
	}
}
