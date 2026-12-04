<?php
/**
 * Smoke coverage for batched Action Scheduler retention cleanup (#2616).
 *
 * Run with: php tests/retention-action-scheduler-batching-smoke.php
 *
 * Pins the bloat fix: cleanup deletes in bounded batches via delete-by-id
 * subqueries (not a single unbounded DELETE), applies per-hook max-age
 * overrides and row-count ceilings, honours iteration / wall-clock safety
 * caps, and never rebuilds tables from a cleanup pass. Also proves the
 * count/dry-run path reads without deleting.
 *
 * The functional half drives RetentionCleanup against an in-memory fake
 * $wpdb so the batching loop and per-hook windows execute for real.
 *
 * @package DataMachine\Tests
 */

declare( strict_types=1 );

namespace {

	use DataMachine\Engine\AI\System\Tasks\Retention\RetentionCleanup;

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/../' );
	}
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}

	$root = dirname( __DIR__ );

	$failed = 0;
	$total  = 0;

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, $value ) {
			return $value;
		}
	}
	if ( ! function_exists( 'do_action' ) ) {
		function do_action( ...$args ) {}
	}

	function assert_batching( string $name, bool $condition, string $detail = '' ): void {
		global $failed, $total;
		++$total;
		if ( $condition ) {
			echo "  [PASS] {$name}\n";
			return;
		}

		++$failed;
		echo "  [FAIL] {$name}" . ( $detail ? " — {$detail}" : '' ) . "\n";
	}

	echo "=== retention-action-scheduler-batching-smoke ===\n";

	// -----------------------------------------------------------------------
	// 1. Source-string assertions (cheap structural guarantees).
	// -----------------------------------------------------------------------

	$cleanup = file_get_contents( $root . '/inc/Engine/AI/System/Tasks/Retention/RetentionCleanup.php' ) ?: '';
	$command = file_get_contents( $root . '/inc/Cli/Commands/RetentionCommand.php' ) ?: '';

	assert_batching(
		'cleanup no longer issues an unbounded multi-table DELETE',
		! str_contains( $cleanup, 'DELETE l FROM %i l' )
	);
	assert_batching(
		'cleanup selects bounded action ids before touching logs',
		str_contains( $cleanup, 'selectActionSchedulerActionIds' )
			&& str_contains( $cleanup, 'FORCE INDEX (status_last_attempt_gmt)' )
			&& ! str_contains( $cleanup, 'SELECT l.log_id FROM %i l INNER JOIN %i a' )
	);
	assert_batching(
		'cleanup deletes logs and actions only from the selected id set',
		str_contains( $cleanup, 'DELETE FROM %i WHERE action_id IN ({$placeholders}) LIMIT %d' )
			&& str_contains( $cleanup, 'DELETE FROM %i WHERE action_id IN ({$placeholders})' )
	);
	assert_batching(
		'default per-hook override targets high-volume fan-out hooks',
		(bool) preg_match( "/'datamachine_execute_step'\\s*=>\\s*1 \/ 24/", $cleanup )
			&& (bool) preg_match( "/'datamachine_pipeline_batch_chunk'\\s*=>\\s*1 \/ 24/", $cleanup )
	);
	assert_batching(
		'default row-count ceiling targets high-volume fan-out hooks',
		(bool) preg_match( "/'datamachine_execute_step'\\s*=>\\s*100000/", $cleanup )
			&& (bool) preg_match( "/'datamachine_pipeline_batch_chunk'\\s*=>\\s*100000/", $cleanup )
	);
	assert_batching(
		'ceiling probe bounds indexed status arms before OFFSET',
		str_contains( $cleanup, 'FORCE INDEX (hook_status_scheduled_date_gmt)' )
			&& str_contains( $cleanup, 'UNION ALL' )
			&& str_contains( $cleanup, '$probe_limit = $max_rows + 1' )
	);
	assert_batching(
		'apply-path table guardrail uses metadata estimates instead of full counts',
		str_contains( $cleanup, 'SELECT TABLE_ROWS FROM information_schema.TABLES' )
	);
	assert_batching(
		'ceiling enforcement is wired into the cleanup pass',
		str_contains( $cleanup, 'enforceActionSchedulerRowCeilings' )
	);
	assert_batching(
		'cleanup passes no longer rebuild tables; reclaim is the only OPTIMIZE path',
		! str_contains( $cleanup, 'maybeOptimizeTables' )
			&& 1 === substr_count( $cleanup, 'OPTIMIZE TABLE %i' )
	);
	assert_batching(
		'CLI reports per-table Action Scheduler eligible rows',
		str_contains( $command, 'countActionSchedulerBreakdown' )
			&& str_contains( $command, 'per-table eligible rows' )
	);

	// -----------------------------------------------------------------------
	// 2. Functional assertions (drive the real batching loop).
	// -----------------------------------------------------------------------

	require_once __DIR__ . '/fixtures/retention-batching-stubs.php';
	require_once __DIR__ . '/fixtures/scheduler-evidence-bootstrap.php';
	require_once $root . '/inc/Core/JobStatus.php';
	require_once $root . '/inc/Engine/AI/System/Tasks/Retention/RetentionCleanup.php';
	assert_batching( 'iteration cap is 200', 200 === RetentionCleanup::actionSchedulerMaxIterations() );
	assert_batching( 'runtime cap is 60 seconds', 60 === RetentionCleanup::actionSchedulerMaxRuntimeSeconds() );

	$fake_wpdb = new class() {
		public string $prefix = 'wp_';

		/** @var array<int, array{action_id:int, hook:string, status:string, last_attempt_gmt:string}> */
		public array $actions = array();

		/** @var array<int, array{log_id:int, action_id:int}> */
		public array $logs = array();

		public int $delete_queries = 0;
		public int $optimize_calls = 0;

		/** @var array<int, int> Batch sizes observed per DELETE (proves bounding). */
		public array $batch_sizes = array();

		public function prepare( string $query, ...$args ): array {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			return array(
				'sql'  => $query,
				'args' => $args,
			);
		}

		public function get_var( $prepared ) {
			$sql  = $prepared['sql'];
			$args = $prepared['args'];

			if ( str_contains( $sql, 'information_schema.TABLES' ) ) {
				$table = (string) end( $args );
				return str_contains( $table, '_logs' ) ? count( $this->logs ) : count( $this->actions );
			}

			// Row-count ceiling probe: return the scheduled date at OFFSET
			// $max_rows among the most-recent completed/terminal rows for the
			// hook (or null when fewer than $max_rows exist).
			if ( str_contains( $sql, 'UNION ALL' ) && str_contains( $sql, 'OFFSET' ) ) {
				$hook   = $this->extract_hook( $sql, $args );
				$offset = (int) end( $args );
				$rows   = array();
				foreach ( $this->actions as $row ) {
					if ( ! in_array( $row['status'], array( 'complete', 'failed', 'canceled' ), true ) ) {
						continue;
					}
					if ( null !== $hook && $row['hook'] !== $hook ) {
						continue;
					}
					$rows[] = $row['scheduled_date_gmt'] ?? $row['last_attempt_gmt'];
				}
				rsort( $rows );
				return $rows[ $offset ] ?? null;
			}

			$cutoff = $this->extract_cutoff( $args );
			$hook   = $this->extract_hook( $sql, $args );

			if ( str_contains( $sql, 'FROM %i l' ) || str_contains( $sql, 'log_id' ) ) {
				return count( $this->matching_logs( $cutoff, $hook ) );
			}

			return count( $this->matching_actions( $cutoff, $hook ) );
		}

		/**
		 * Failed step-action rows carry job args; this fixture seeds none, so the
		 * live-job protection path sees an empty result. Live-job behavior is
		 * covered by retention-live-job-evidence-smoke.php.
		 */
		public function get_results( $prepared, $output = null ): array {
			unset( $prepared, $output );
			return array();
		}

		public function get_col( $prepared ): array {
			$sql    = $prepared['sql'];
			$args   = $prepared['args'];
			$hook   = $this->extract_hook( $sql, $args );
			$status = $this->extract_status( $args );
			$cutoff = $this->extract_cutoff( $args );
			$limit  = (int) end( $args );
			$rows   = array();

			foreach ( $this->actions as $id => $row ) {
				if ( $row['status'] !== $status || ( null !== $hook && $row['hook'] !== $hook ) ) {
					continue;
				}
				$scheduled = $row['scheduled_date_gmt'] ?? $row['last_attempt_gmt'];
				if ( null === $hook ? $row['last_attempt_gmt'] >= $cutoff : $scheduled >= $cutoff ) {
					continue;
				}
				if ( str_contains( $sql, 'last_attempt_gmt < %s' ) && $row['last_attempt_gmt'] >= $cutoff ) {
					continue;
				}
				$rows[ $id ] = null === $hook ? $row['last_attempt_gmt'] : $scheduled;
			}

			asort( $rows );
			return array_slice( array_keys( $rows ), 0, $limit );
		}

		public function query( $prepared ): int {
			$sql  = $prepared['sql'];
			$args = $prepared['args'];

			if ( str_contains( $sql, 'OPTIMIZE TABLE' ) ) {
				++$this->optimize_calls;
				return 0;
			}

			++$this->delete_queries;
			$table = (string) array_shift( $args );

			if ( str_contains( $table, '_logs' ) ) {
				$limit               = (int) array_pop( $args );
				$this->batch_sizes[] = $limit;
				$action_ids          = array_map( 'intval', $args );
				$matching            = array();
				foreach ( $this->logs as $log_id => $row ) {
					if ( in_array( $row['action_id'], $action_ids, true ) ) {
						$matching[] = $log_id;
					}
				}
				$matching = array_slice( $matching, 0, $limit );
				foreach ( $matching as $log_id ) {
					unset( $this->logs[ $log_id ] );
				}
				return count( $matching );
			}

			$this->batch_sizes[] = count( $args );
			$deleted             = 0;
			foreach ( array_map( 'intval', $args ) as $action_id ) {
				if ( isset( $this->actions[ $action_id ] ) ) {
					unset( $this->actions[ $action_id ] );
					++$deleted;
				}
			}
			return $deleted;
		}

		private function extract_cutoff( array $args ): string {
			foreach ( $args as $arg ) {
				if ( is_string( $arg ) && preg_match( '/^\d{4}-\d{2}-\d{2} /', $arg ) ) {
					return $arg;
				}
			}
			return '';
		}

		private function extract_hook( string $sql, array $args ): ?string {
			if ( ! str_contains( $sql, 'hook = %s' ) ) {
				return null;
			}
			foreach ( $args as $arg ) {
				if ( is_string( $arg )
					&& ! in_array( $arg, array( 'complete', 'failed', 'canceled' ), true )
					&& ! preg_match( '/^\d{4}-\d{2}-\d{2} /', $arg )
					&& ! str_contains( $arg, 'actionscheduler' ) ) {
					return $arg;
				}
			}
			return null;
		}

		private function extract_status( array $args ): string {
			foreach ( $args as $arg ) {
				if ( is_string( $arg ) && in_array( $arg, array( 'complete', 'failed', 'canceled' ), true ) ) {
					return $arg;
				}
			}
			return '';
		}

		private function matching_actions( string $cutoff, ?string $hook ): array {
			$out = array();
			foreach ( $this->actions as $id => $row ) {
				if ( ! in_array( $row['status'], array( 'complete', 'failed', 'canceled' ), true ) ) {
					continue;
				}
				if ( $row['last_attempt_gmt'] >= $cutoff ) {
					continue;
				}
				if ( null !== $hook && $row['hook'] !== $hook ) {
					continue;
				}
				if ( null === $hook && in_array( $row['hook'], array( 'datamachine_execute_step', 'datamachine_resume_ai_step', 'datamachine_pipeline_batch_chunk' ), true ) ) {
					// Global window must exclude hooks with their own window.
					continue;
				}
				$out[ $id ] = $row;
			}
			return $out;
		}

		private function matching_logs( string $cutoff, ?string $hook ): array {
			$action_ids = array_keys( $this->matching_actions( $cutoff, $hook ) );
			$out        = array();
			foreach ( $this->logs as $id => $row ) {
				if ( in_array( $row['action_id'], $action_ids, true ) ) {
					$out[ $id ] = $row;
				}
			}
			return $out;
		}
	};

	// Seed 2500 old completed actions for each high-volume hook, 30 old
	// "other" hook actions, plus fresh and active actions that must survive.
	$now       = time();
	$seven_h   = gmdate( 'Y-m-d H:i:s', $now - ( 7 * 3600 ) );
	$eight_day = gmdate( 'Y-m-d H:i:s', $now - ( 8 * DAY_IN_SECONDS ) );
	$fresh     = gmdate( 'Y-m-d H:i:s', $now - 60 );
	$aid       = 1;
	$lid       = 1;

	for ( $i = 0; $i < 2500; $i++ ) {
		$fake_wpdb->actions[ $aid ] = array(
			'action_id'        => $aid,
			'hook'             => 'datamachine_execute_step',
			'status'           => 'complete',
			'last_attempt_gmt' => $seven_h,
		);
		$fake_wpdb->logs[ $lid ] = array(
			'log_id'    => $lid,
			'action_id' => $aid,
		);
		++$aid;
		++$lid;
	}
	for ( $i = 0; $i < 2500; $i++ ) {
		$fake_wpdb->actions[ $aid ] = array(
			'action_id'        => $aid,
			'hook'             => 'datamachine_pipeline_batch_chunk',
			'status'           => 'complete',
			'last_attempt_gmt' => $seven_h,
		);
		$fake_wpdb->logs[ $lid ] = array(
			'log_id'    => $lid,
			'action_id' => $aid,
		);
		++$aid;
		++$lid;
	}
	for ( $i = 0; $i < 30; $i++ ) {
		$fake_wpdb->actions[ $aid ] = array(
			'action_id'        => $aid,
			'hook'             => 'datamachine_run_flow_now',
			'status'           => 'complete',
			'last_attempt_gmt' => $eight_day,
		);
		++$aid;
	}
	for ( $i = 0; $i < 5; $i++ ) {
		$fake_wpdb->actions[ $aid ] = array(
			'action_id'        => $aid,
			'hook'             => 'datamachine_execute_step',
			'status'           => 'complete',
			'last_attempt_gmt' => $fresh,
		);
		++$aid;
	}
	for ( $i = 0; $i < 5; $i++ ) {
		$fake_wpdb->actions[ $aid ] = array(
			'action_id'        => $aid,
			'hook'             => 'datamachine_pipeline_batch_chunk',
			'status'           => 'complete',
			'last_attempt_gmt' => $fresh,
		);
		++$aid;
	}
	foreach ( array( 'pending', 'in-progress' ) as $status ) {
		$fake_wpdb->actions[ $aid ] = array(
			'action_id'        => $aid,
			'hook'             => 'datamachine_pipeline_batch_chunk',
			'status'           => $status,
			'last_attempt_gmt' => $eight_day,
		);
		++$aid;
	}
	$expired_recurring_action_id = $aid;
	$expired_recurring_log_id    = $lid;
	$fake_wpdb->actions[ $aid ]  = array(
		'action_id'        => $aid,
		'hook'             => 'datamachine_recurring_retention_as_actions',
		'status'           => 'canceled',
		'last_attempt_gmt' => $eight_day,
	);
	$fake_wpdb->logs[ $lid ] = array(
		'log_id'    => $lid,
		'action_id' => $aid,
	);
	++$aid;
	++$lid;

	$recent_recurring_action_id = $aid;
	$recent_recurring_log_id    = $lid;
	$fake_wpdb->actions[ $aid ] = array(
		'action_id'        => $aid,
		'hook'             => 'datamachine_recurring_retention_as_actions',
		'status'           => 'canceled',
		'last_attempt_gmt' => $fresh,
	);
	$fake_wpdb->logs[ $lid ] = array(
		'log_id'    => $lid,
		'action_id' => $aid,
	);
	++$aid;
	++$lid;

	$non_datamachine_log_id    = $lid;
	$fake_wpdb->actions[ $aid ] = array(
		'action_id'        => $aid,
		'hook'             => 'woocommerce_background_task',
		'status'           => 'pending',
		'last_attempt_gmt' => $eight_day,
	);
	$fake_wpdb->logs[ $lid ] = array(
		'log_id'    => $lid,
		'action_id' => $aid,
	);

	$GLOBALS['wpdb'] = $fake_wpdb;

	$actions_before = count( $fake_wpdb->actions );
	$logs_before    = count( $fake_wpdb->logs );

	// Dry-run path (count only) must not mutate state.
	$count_total = RetentionCleanup::countActionSchedulerActions();
	assert_batching(
		'count/dry-run does not delete rows',
		count( $fake_wpdb->actions ) === $actions_before
			&& count( $fake_wpdb->logs ) === $logs_before
			&& 0 === $fake_wpdb->delete_queries
	);
	assert_batching(
		'count includes expired high-volume hooks and canceled recurrences (5001 logs + 5031 actions)',
		10032 === $count_total,
		"got {$count_total}"
	);

	$effective_batch = RetentionCleanup::actionSchedulerBatchSize();
	assert_batching(
		'batch size is fixed at 25000 rows',
		25000 === $effective_batch,
		"got {$effective_batch}"
	);

	$result = RetentionCleanup::cleanupActionSchedulerActions();

	assert_batching(
		'cleanup issues DELETE queries per retention window',
		$fake_wpdb->delete_queries > 2,
		"delete_queries={$fake_wpdb->delete_queries}"
	);
	assert_batching(
		'every DELETE was bounded by the batch size (<=25000)',
		! empty( $fake_wpdb->batch_sizes ) && max( $fake_wpdb->batch_sizes ) <= 25000
	);

	$surviving_execute_step = array_filter(
		$fake_wpdb->actions,
		static fn( $r ) => 'datamachine_execute_step' === $r['hook']
	);
	$stale_execute_step = array_filter(
		$surviving_execute_step,
		static fn( $r ) => $r['last_attempt_gmt'] === $seven_h
	);

	assert_batching(
		'per-hook aggressive window purged 7h-old execute_step rows',
		0 === count( $stale_execute_step )
	);
	assert_batching(
		'fresh execute_step rows (within 1h) survived',
		5 === count( $surviving_execute_step )
	);
	$surviving_batch_chunks = array_filter(
		$fake_wpdb->actions,
		static fn( $r ) => 'datamachine_pipeline_batch_chunk' === $r['hook']
	);
	assert_batching(
		'pipeline batch retention purges stale terminal rows but preserves fresh and active work',
		7 === count( $surviving_batch_chunks )
			&& 5 === count( array_filter( $surviving_batch_chunks, static fn( $r ) => 'complete' === $r['status'] ) )
			&& 1 === count( array_filter( $surviving_batch_chunks, static fn( $r ) => 'pending' === $r['status'] ) )
			&& 1 === count( array_filter( $surviving_batch_chunks, static fn( $r ) => 'in-progress' === $r['status'] ) )
	);
	assert_batching(
		'global window purged 8-day-old other-hook rows',
		0 === count(
			array_filter(
				$fake_wpdb->actions,
				static fn( $r ) => 'datamachine_run_flow_now' === $r['hook']
			)
		)
	);
	assert_batching(
		'result reports per-table deletion counts + batch metadata',
		5031 === $result['actions_deleted']
			&& 5001 === $result['logs_deleted']
			&& 25000 === $result['batch_size']
			&& isset( $result['iterations'] )
			&& false === $result['hit_limit'],
		"actions={$result['actions_deleted']} logs={$result['logs_deleted']}"
	);
	assert_batching(
		'expired canceled Data Machine recurrence and its log are deleted',
		! isset( $fake_wpdb->actions[ $expired_recurring_action_id ] )
			&& ! isset( $fake_wpdb->logs[ $expired_recurring_log_id ] )
	);
	assert_batching(
		'recent canceled and non-Data-Machine logs are preserved',
		isset( $fake_wpdb->actions[ $recent_recurring_action_id ] )
			&& isset( $fake_wpdb->logs[ $recent_recurring_log_id ] )
			&& isset( $fake_wpdb->logs[ $non_datamachine_log_id ] )
	);

	assert_batching(
		'cleanup pass never runs OPTIMIZE TABLE',
		0 === $fake_wpdb->optimize_calls && ! isset( $result['optimized'] )
	);

	// -----------------------------------------------------------------------
	// 3. Functional row-count ceiling: rows within the age window but beyond
	//    the per-hook ceiling must still be deleted (oldest-first).
	// -----------------------------------------------------------------------

	$fake_wpdb->actions        = array();
	$fake_wpdb->logs           = array();
	$fake_wpdb->delete_queries = 0;
	$fake_wpdb->optimize_calls = 0;
	$fake_wpdb->batch_sizes    = array();

	// Seed pipeline chunk rows inside the 1h age window so ONLY the 100000-row
	// ceiling can delete: 100001 recent rows plus 25 older (still in-window)
	// rows. The deleters use strictly `< cutoff` and the cutoff is the
	// timestamp AT offset $max_rows, so the boundary row survives: all
	// 100001 recent rows are kept and the 25 older rows are deleted.
	$recent_ts = gmdate( 'Y-m-d H:i:s', $now - 60 );
	$older_ts  = gmdate( 'Y-m-d H:i:s', $now - 1800 );
	$caid      = 1;
	for ( $i = 0; $i < 25; $i++ ) {
		$fake_wpdb->actions[ $caid ] = array(
			'action_id'        => $caid,
			'hook'             => 'datamachine_pipeline_batch_chunk',
			'status'           => 'complete',
			'last_attempt_gmt' => $older_ts,
		);
		++$caid;
	}
	for ( $i = 0; $i < 100001; $i++ ) {
		$fake_wpdb->actions[ $caid ] = array(
			'action_id'        => $caid,
			'hook'             => 'datamachine_pipeline_batch_chunk',
			'status'           => 'complete',
			'last_attempt_gmt' => $recent_ts,
		);
		++$caid;
	}

	$ceiling_result = RetentionCleanup::cleanupActionSchedulerActions();

	$surviving = array_filter(
		$fake_wpdb->actions,
		static fn( $r ) => 'datamachine_pipeline_batch_chunk' === $r['hook']
	);

	assert_batching(
		'row-count ceiling deletes rows beyond the cap despite age window',
		100001 === count( $surviving )
			&& array() === array_filter( $surviving, static fn( $r ) => $r['last_attempt_gmt'] === $older_ts ),
		'surviving=' . count( $surviving )
	);
	assert_batching(
		'ceiling kept the most-recent rows (oldest deleted first, boundary kept)',
		25 === ( $ceiling_result['ceiling_actions_deleted'] ?? 0 ),
		'ceiling_deleted=' . ( $ceiling_result['ceiling_actions_deleted'] ?? 0 )
	);

	// -----------------------------------------------------------------------
	// 4. Bloat guardrail + catch-up reschedule (#2792).
	// -----------------------------------------------------------------------

	$task = file_get_contents( $root . '/inc/Engine/AI/System/Tasks/Retention/RetentionActionSchedulerTask.php' ) ?: '';

	assert_batching(
		'guardrail logs a warning when a table is over threshold',
		str_contains( $cleanup, "'warning'," )
			&& str_contains( $cleanup, 'Action Scheduler bloat guardrail' )
	);
	assert_batching(
		'cleanup attaches live table sizes to its result',
		(bool) preg_match( "/'table_sizes'\\s+=>\\s+\\\$table_sizes/", $cleanup )
			&& str_contains( $cleanup, 'checkActionSchedulerTableSizes()' )
	);
	assert_batching(
		'read-only table-size method exists for health surfaces',
		str_contains( $cleanup, 'public static function actionSchedulerTableSizes()' )
	);
	assert_batching(
		'AS retention task enqueues a catch-up pass when a run hits its limit',
		str_contains( $task, 'maybeScheduleCatchUp' )
			&& str_contains( $task, 'TaskScheduler::schedule( RetentionCleanup::TASK_AS_ACTIONS' )
	);
	assert_batching(
		'catch-up only fires when the pass made progress (guards hot loop)',
		str_contains( $task, '$hit_limit && $deleted > 0' )
	);

	// Functional: the fixed 1M-row threshold is always enforced.
	assert_batching(
		'guardrail threshold is fixed at 1,000,000 rows',
		1000000 === RetentionCleanup::actionSchedulerTableSizeThreshold()
	);
	$fake_wpdb->actions = array();
	$fake_wpdb->logs    = array();
	$sizes              = RetentionCleanup::checkActionSchedulerTableSizes();
	assert_batching(
		'guardrail is always enabled and not breached for small tables',
		true === $sizes['enabled'] && false === $sizes['breached'] && 1000000 === $sizes['threshold']
	);

	if ( $failed > 0 ) {
		echo "\nretention-action-scheduler-batching-smoke failed: {$failed}/{$total} assertions failed.\n";
		exit( 1 );
	}

	echo "\nretention-action-scheduler-batching-smoke passed: {$total} assertions.\n";
}
