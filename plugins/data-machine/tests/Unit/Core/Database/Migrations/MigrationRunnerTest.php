<?php
/**
 * Operator-only migration runner and its Action Scheduler driver.
 *
 * @package DataMachine\Tests\Unit\Core\Database\Migrations
 */

namespace DataMachine\Tests\Unit\Core\Database\Migrations;

use DataMachine\Core\Database\Migrations\Migration;
use DataMachine\Core\Database\Migrations\MigrationRunner;
use WP_UnitTestCase;

class MigrationRunnerTest extends WP_UnitTestCase {

	/** @var list<Migration> */
	private array $migrations = array();

	/** @var callable */
	private $filter;

	private bool $was_installing = false;

	public function set_up(): void {
		parent::set_up();
		delete_option( MigrationRunner::LEASE_OPTION );
		delete_option( MigrationRunner::COMPLETED_OPTION );
		$this->unschedule();

		// Earlier suites can leave the global installing flag set; request-time scheduling skips while installing.
		$this->was_installing = wp_installing( false );

		$this->filter = fn() => $this->migrations;
		add_filter( 'datamachine_migrations', $this->filter );
	}

	public function tear_down(): void {
		wp_installing( $this->was_installing );
		remove_filter( 'datamachine_migrations', $this->filter );
		$this->unschedule();
		delete_option( MigrationRunner::LEASE_OPTION );
		delete_option( MigrationRunner::COMPLETED_OPTION );
		parent::tear_down();
	}

	public function test_default_registry_holds_the_builtin_migrations(): void {
		remove_filter( 'datamachine_migrations', $this->filter );
		$ids = array_map( static fn( Migration $migration ): string => $migration->id(), MigrationRunner::registered() );
		add_filter( 'datamachine_migrations', $this->filter );

		$this->assertSame( array( 'webhooks.protect-credentials', 'auth.legacy-envelopes', 'files.private-conflict-dedupe', 'files.private-backend-drain', 'files.private-root', 'files.private-group-writable', 'flows.dispatch-message-connector', 'agents.imported-owner-access', 'approvals.agents-api-store' ), $ids, 'dedupe runs before the drain' );
	}

	public function test_web_context_refuses_apply(): void {
		$migration          = $this->counting( 'test.counting', 10 );
		$this->migrations[] = $migration;

		$run  = MigrationRunner::run( 'test.counting', 10, false );
		$next = MigrationRunner::runNext( 10, false );

		$this->assertFalse( $run['success'] );
		$this->assertSame( 'web_context', $run['code'] );
		$this->assertFalse( $next['success'] );
		$this->assertSame( 'web_context', $next['code'] );
		$this->assertSame( 0, $migration->applied );
	}

	public function test_unknown_id_is_refused(): void {
		$result = MigrationRunner::run( 'does.not.exist', 10, true );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'unknown_migration', $result['code'] );
	}

	public function test_overlapping_run_is_locked(): void {
		$migration          = $this->counting( 'test.counting', 10 );
		$this->migrations[] = $migration;
		$this->hold_lease();

		$result = MigrationRunner::run( 'test.counting', 10, true );
		$next   = MigrationRunner::runNext( 10, true );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'locked', $result['code'] );
		$this->assertSame( 'locked', $next['code'] );
		$this->assertSame( 0, $migration->applied );
	}

	public function test_invocation_overlapping_a_running_batch_is_locked(): void {
		$nested                  = array();
		$migration               = $this->counting( 'test.counting', 10 );
		$migration->during_apply = static function () use ( &$nested ): void {
			$nested = MigrationRunner::runNext( 10, true );
		};
		$this->migrations[]      = $migration;

		$result = MigrationRunner::runNext( 4, true );

		$this->assertSame( 'in_progress', $result['code'] );
		$this->assertSame( 'locked', $nested['code'] ?? null );
		$this->assertSame( 1, $migration->applied, 'the overlapping invocation applied nothing' );
		$this->assertFalse( get_option( MigrationRunner::LEASE_OPTION ), 'the lease is released after the batch' );
	}

	public function test_run_next_is_bounded_and_records_completion(): void {
		$first            = $this->counting( 'test.first', 5 );
		$second           = $this->counting( 'test.second', 3 );
		$this->migrations = array( $first, $second );

		$this->assertTrue( MigrationRunner::hasPendingWork() );

		$result = MigrationRunner::runNext( 2, true );
		$this->assertSame( 'test.first', $result['id'] );
		$this->assertSame( 2, $first->done );
		$this->assertSame( 0, $second->done );

		MigrationRunner::runNext( 2, true );
		$result = MigrationRunner::runNext( 2, true );
		$this->assertSame( 'complete', $result['code'] );
		$this->assertTrue( MigrationRunner::isRecordedComplete( $first ) );

		$result = MigrationRunner::runNext( 5, true );
		$this->assertSame( 'test.second', $result['id'] );
		$this->assertFalse( MigrationRunner::hasPendingWork() );

		$this->assertSame( 'all_complete', MigrationRunner::runNext( 5, true )['code'] );
	}

	public function test_a_changed_marker_reopens_a_recorded_migration(): void {
		$migration          = $this->counting( 'test.counting', 0 );
		$this->migrations[] = $migration;

		MigrationRunner::runNext( 5, true );
		$this->assertFalse( MigrationRunner::hasPendingWork() );

		update_option( MigrationRunner::COMPLETED_OPTION, array( 'test.counting' => 'stale-marker' ) );
		$this->assertTrue( MigrationRunner::hasPendingWork() );
	}

	public function test_request_time_scheduling_enqueues_once_and_never_applies(): void {
		$migration          = $this->counting( 'test.counting', 10 );
		$this->migrations[] = $migration;

		$this->assertTrue( MigrationRunner::maybeSchedule() );
		$this->assertFalse( MigrationRunner::maybeSchedule(), 'a pending action suppresses another' );
		$this->assertSame( 0, $migration->applied );
		$this->assertTrue( as_has_scheduled_action( MigrationRunner::ACTION_HOOK, null, MigrationRunner::ACTION_GROUP ) );
	}

	public function test_request_time_scheduling_is_a_noop_when_everything_is_recorded(): void {
		$migration          = $this->counting( 'test.counting', 0 );
		$this->migrations[] = $migration;
		MigrationRunner::recordComplete( $migration );

		$this->assertFalse( MigrationRunner::maybeSchedule() );
		$this->assertFalse( as_has_scheduled_action( MigrationRunner::ACTION_HOOK, null, MigrationRunner::ACTION_GROUP ) );
	}

	public function test_action_scheduler_driver_runs_one_batch_and_reschedules_until_complete(): void {
		$migration          = $this->counting( 'test.counting', MigrationRunner::SCHEDULED_BATCH + 10 );
		$this->migrations[] = $migration;

		$result = $this->run_action();
		$this->assertSame( 'in_progress', $result['code'] );
		$this->assertSame( MigrationRunner::SCHEDULED_BATCH, $migration->done, 'one bounded batch per action' );
		$this->assertTrue( as_has_scheduled_action( MigrationRunner::ACTION_HOOK, null, MigrationRunner::ACTION_GROUP ), 'the driver reschedules itself while work remains' );

		$this->unschedule();
		$result = $this->run_action();
		$this->assertSame( 'complete', $result['code'] );
		$this->assertTrue( $migration->isComplete() );
		$this->assertFalse( as_has_scheduled_action( MigrationRunner::ACTION_HOOK, null, MigrationRunner::ACTION_GROUP ), 'the driver stops once everything is complete' );
	}

	public function test_action_scheduler_driver_backs_off_when_locked(): void {
		$migration          = $this->counting( 'test.counting', 10 );
		$this->migrations[] = $migration;
		$this->hold_lease();

		$result = $this->run_action();

		$this->assertSame( 'locked', $result['code'] );
		$this->assertSame( 0, $migration->applied );
		$next = as_next_scheduled_action( MigrationRunner::ACTION_HOOK, null, MigrationRunner::ACTION_GROUP );
		$this->assertIsInt( $next );
		$this->assertGreaterThanOrEqual( time() + MigrationRunner::LOCKED_RETRY_DELAY - 5, $next );
	}

	public function test_background_action_counts_as_operator_context(): void {
		$seen = null;
		$spy  = static function () use ( &$seen ): void {
			$seen = MigrationRunner::isOperatorContext();
		};
		add_action( MigrationRunner::ACTION_HOOK, $spy );
		do_action( MigrationRunner::ACTION_HOOK );
		remove_action( MigrationRunner::ACTION_HOOK, $spy );

		$this->assertTrue( $seen );
	}

	/**
	 * Run the driver the way Action Scheduler does: inside the action hook.
	 *
	 * @return array<string,mixed>
	 */
	private function run_action(): array {
		$result     = array();
		$registered = array( MigrationRunner::class, 'runScheduled' );
		$runner     = static function () use ( &$result ): void {
			$result = MigrationRunner::runScheduled();
		};
		$had_plugin_callback = false !== has_action( MigrationRunner::ACTION_HOOK, $registered );
		remove_action( MigrationRunner::ACTION_HOOK, $registered );
		add_action( MigrationRunner::ACTION_HOOK, $runner );
		try {
			do_action( MigrationRunner::ACTION_HOOK );
		} finally {
			remove_action( MigrationRunner::ACTION_HOOK, $runner );
			if ( $had_plugin_callback ) {
				add_action( MigrationRunner::ACTION_HOOK, $registered );
			}
		}

		return $result;
	}

	/**
	 * Counting migration: `$total` units of work, apply() consumes up to $limit.
	 *
	 * @param string $id    Migration id.
	 * @param int    $total Units of work.
	 */
	private function counting( string $id, int $total ): Migration {
		return new class( $id, $total ) extends Migration {

			public int $done    = 0;
			public int $applied = 0;

			/** @var callable|null */
			public $during_apply = null;

			public function __construct( private string $migration_id, private int $total ) {}

			public function id(): string {
				return $this->migration_id;
			}

			public function description(): string {
				return 'Counting test migration.';
			}

			public function inspect(): array {
				return array(
					'status'    => $this->isComplete() ? 'complete' : 'migration_required',
					'remaining' => $this->total - $this->done,
				);
			}

			public function apply( int $limit ): array {
				++$this->applied;
				if ( null !== $this->during_apply ) {
					( $this->during_apply )();
				}
				$step        = min( $limit, $this->total - $this->done );
				$this->done += $step;

				return array(
					'success'  => true,
					'complete' => $this->isComplete(),
					'progress' => $step,
				);
			}

			public function isComplete(): bool {
				return $this->done >= $this->total;
			}
		};
	}

	private function hold_lease(): void {
		update_option(
			MigrationRunner::LEASE_OPTION,
			array(
				'token'      => 'held-token',
				'owner'      => 'test.counting',
				'started_at' => time(),
				'expires_at' => time() + 120,
				'ttl'        => 120,
			),
			false
		);
	}

	private function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( MigrationRunner::ACTION_HOOK );
		}
	}
}
