<?php
/**
 * In-process record of the job step currently executing.
 *
 * @package DataMachine\Core\Jobs
 */

namespace DataMachine\Core\Jobs;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\TransactionScope;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks the `datamachine_execute_step` job running in this process.
 *
 * When the worker process deadline fires mid-step, the process exits before
 * the step can record anything. Without this record the job stays
 * `processing` until the timeout pass fails it hours later with no cause.
 * The step bridge marks the job here; the deadline handler reads it and
 * fails the job (and its processing system-task children) with
 * `worker_deadline_exceeded` before the process exits.
 */
final class InFlightStep {

	/**
	 * Executing steps, innermost last.
	 *
	 * @var array<int,array{job_id:int,flow_step_id:string,started_at:int,action_id:int}>
	 */
	private static array $stack = array();

	/**
	 * Action Scheduler action currently executing in this process.
	 *
	 * @var int
	 */
	private static int $current_action_id = 0;

	/**
	 * Whether deadline attribution already ran in this process.
	 *
	 * @var bool
	 */
	private static bool $deadline_recorded = false;

	/**
	 * Register Action Scheduler hooks that expose the executing action ID.
	 */
	public static function register(): void {
		add_action( 'action_scheduler_begin_execute', array( self::class, 'beginAction' ), 1, 1 );
		add_action( 'action_scheduler_after_execute', array( self::class, 'endAction' ), 1, 0 );
		add_action( 'action_scheduler_failed_execution', array( self::class, 'endAction' ), 1, 0 );
	}

	/**
	 * Remember the Action Scheduler action being executed.
	 *
	 * @param mixed $action_id Action ID.
	 */
	public static function beginAction( $action_id ): void {
		self::$current_action_id = is_numeric( $action_id ) ? (int) $action_id : 0;
	}

	/** Forget the Action Scheduler action once it stops executing. */
	public static function endAction(): void {
		self::$current_action_id = 0;
	}

	/**
	 * Mark one job step as executing in this process.
	 *
	 * @param int    $job_id       Job ID.
	 * @param string $flow_step_id Flow step ID.
	 */
	public static function begin( int $job_id, string $flow_step_id ): void {
		if ( $job_id <= 0 ) {
			return;
		}
		self::$stack[] = array(
			'job_id'       => $job_id,
			'flow_step_id' => $flow_step_id,
			'started_at'   => time(),
			'action_id'    => self::$current_action_id,
		);
	}

	/**
	 * Clear the innermost executing step for a job.
	 *
	 * @param int $job_id Job ID.
	 */
	public static function end( int $job_id ): void {
		for ( $index = count( self::$stack ) - 1; $index >= 0; --$index ) {
			if ( self::$stack[ $index ]['job_id'] === $job_id ) {
				array_splice( self::$stack, $index, 1 );
				return;
			}
		}
	}

	/**
	 * Return the innermost executing step, if any.
	 *
	 * @return array{job_id:int,flow_step_id:string,started_at:int,action_id:int}|null
	 */
	public static function current(): ?array {
		if ( empty( self::$stack ) ) {
			return null;
		}
		return self::$stack[ count( self::$stack ) - 1 ];
	}

	/** Reset tracker state (tests and process reuse). */
	public static function reset(): void {
		self::$stack             = array();
		self::$current_action_id = 0;
		self::$deadline_recorded = false;
	}

	/**
	 * Fail every executing job because the worker process deadline fired.
	 *
	 * Runs from the SIGALRM handler. It does a bounded amount of work: one
	 * job row per executing step plus its processing system-task children.
	 * The deadline guard's SIGKILL follow-up still bounds the process if a
	 * write hangs.
	 *
	 * @param int $deadline_seconds Armed deadline in seconds.
	 * @return array<int,array<string,mixed>> Per-job attribution outcomes.
	 */
	public static function recordDeadlineFailure( int $deadline_seconds ): array {
		if ( self::$deadline_recorded || empty( self::$stack ) ) {
			return array();
		}
		self::$deadline_recorded = true;

		// The interrupted step may hold an open transaction. The exit would
		// roll it back anyway; roll it back now so the failure record commits.
		TransactionScope::abandon_open_scopes( $GLOBALS['wpdb'] ?? null );

		$jobs     = new Jobs();
		$now      = time();
		$outcomes = array();
		$steps    = array_reverse( self::$stack );
		$seen     = array();
		foreach ( $steps as $step ) {
			$job_id = (int) $step['job_id'];
			if ( isset( $seen[ $job_id ] ) ) {
				continue;
			}
			$seen[ $job_id ] = true;

			$message = sprintf(
				'Data Machine worker exceeded its %d second time limit while executing step %s of job %d; the process was terminated.',
				$deadline_seconds,
				'' === $step['flow_step_id'] ? '(unknown)' : $step['flow_step_id'],
				$job_id
			);
			$detail  = array(
				'failure_source'       => 'worker_process_deadline',
				'deadline_seconds'     => $deadline_seconds,
				'flow_step_id'         => $step['flow_step_id'],
				'step_started_at'      => gmdate( 'c', $step['started_at'] ),
				'step_elapsed_seconds' => max( 0, $now - $step['started_at'] ),
				'scheduler_action_id'  => $step['action_id'] > 0 ? $step['action_id'] : null,
				'scheduler_hook'       => 'datamachine_execute_step',
				'process_id'           => getmypid(),
			);
			$detail  = array_filter( $detail, static fn( $value ) => null !== $value );

			$outcome             = JobFailureRecord::failWithSystemTaskChildren( $jobs, $job_id, JobFailureRecord::REASON_WORKER_DEADLINE, $message, $detail );
			$outcomes[ $job_id ] = array( 'job_id' => $job_id ) + $outcome;
		}

		return array_values( $outcomes );
	}
}
