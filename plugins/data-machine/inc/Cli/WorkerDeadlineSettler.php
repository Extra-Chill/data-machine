<?php
/**
 * Settle in-flight worker work when the process deadline fires.
 *
 * @package DataMachine\Cli
 */

namespace DataMachine\Cli;

use DataMachine\Core\Jobs\SchedulerEvidence;

defined( 'ABSPATH' ) || exit;

/**
 * Track the executing Action Scheduler action and settle it on forced exit.
 *
 * Tracking hooks Action Scheduler's own execution lifecycle, so every action
 * the worker's drain runs in-process is registered with
 * {@see WorkerProcessDeadline} without changing the drain loop.
 *
 * Settling marks the action failed (with a "worker deadline exceeded" log
 * entry) rather than returning it to pending: the action may already have
 * produced side effects, so silently re-running it is not idempotency-safe.
 * The owning job is failed through the shared `datamachine_fail_job` path, so
 * retry policy, engine-data error context, queue restoration and terminal
 * reconciliation all behave exactly as for any other job failure.
 */
class WorkerDeadlineSettler {

	/**
	 * Whether the Action Scheduler tracking hooks are registered.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Register Action Scheduler execution hooks that track the in-flight action.
	 */
	public static function register(): void {
		if ( self::$registered || ! function_exists( 'add_action' ) ) {
			return;
		}

		self::$registered = true;
		add_action( 'action_scheduler_before_execute', array( self::class, 'onBeforeExecute' ), 0, 1 );
		add_action( 'action_scheduler_begin_execute', array( self::class, 'onBeginExecute' ), 0, 1 );
		add_action( 'action_scheduler_after_execute', array( self::class, 'onEndExecute' ), PHP_INT_MAX, 1 );
		add_action( 'action_scheduler_failed_execute', array( self::class, 'onEndExecute' ), PHP_INT_MAX, 1 );
	}

	/**
	 * Clear stale tracking before Action Scheduler validates the next action.
	 *
	 * @param int|string $action_id Action ID.
	 */
	public static function onBeforeExecute( $action_id ): void {
		unset( $action_id );
		WorkerProcessDeadline::endAction();
	}

	/**
	 * Record the action (and its job, when the args carry one) as in-flight.
	 *
	 * @param int|string $action_id Action ID.
	 */
	public static function onBeginExecute( $action_id ): void {
		$action_id = (int) $action_id;
		WorkerProcessDeadline::beginAction( $action_id, self::jobIdForAction( $action_id ) );
	}

	/**
	 * Clear the in-flight action after it completed or failed normally.
	 *
	 * @param int|string $action_id Action ID.
	 */
	public static function onEndExecute( $action_id ): void {
		WorkerProcessDeadline::endAction( (int) $action_id );
	}

	/**
	 * Fail the in-flight action and its job. Best effort: each half is isolated.
	 *
	 * @param int    $action_id Action Scheduler action ID (0 when unknown).
	 * @param int    $job_id    Data Machine job ID (0 when unknown).
	 * @param string $message   Operator-facing failure message.
	 */
	public static function settle( int $action_id, int $job_id, string $message ): void {
		if ( $action_id > 0 && class_exists( '\ActionScheduler' ) ) {
			try {
				\ActionScheduler::logger()->log( (string) $action_id, $message );
				\ActionScheduler::store()->mark_failure( (string) $action_id );
			} catch ( \Throwable $throwable ) {
				unset( $throwable );
			}
		}

		if ( $job_id > 0 && function_exists( 'do_action' ) ) {
			try {
				do_action(
					'datamachine_fail_job',
					$job_id,
					WorkerProcessDeadline::STATUS_REASON,
					array(
						'reason'        => WorkerProcessDeadline::STATUS_REASON,
						'error_message' => $message,
						'action_id'     => $action_id,
						'context'       => 'worker_deadline',
					)
				);
			} catch ( \Throwable $throwable ) {
				unset( $throwable );
			}
		}
	}

	/**
	 * Resolve the Data Machine job paired with an Action Scheduler action.
	 *
	 * @param int $action_id Action ID.
	 * @return int Job ID, or 0 when the action has no paired job.
	 */
	private static function jobIdForAction( int $action_id ): int {
		if ( $action_id <= 0 || ! class_exists( '\ActionScheduler' ) ) {
			return 0;
		}

		try {
			$action = \ActionScheduler::store()->fetch_action( (string) $action_id );
			$args   = wp_json_encode( $action->get_args() );

			return SchedulerEvidence::extractJobId( false === $args ? '' : $args, (string) $action->get_hook() );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			return 0;
		}
	}
}
