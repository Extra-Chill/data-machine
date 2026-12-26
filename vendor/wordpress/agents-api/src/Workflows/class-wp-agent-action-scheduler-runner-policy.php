<?php
/**
 * Composition logic for Agents API's Action Scheduler queue-runner policy.
 *
 * WHY THIS EXISTS. Action Scheduler exposes its queue-runner tuning (concurrent
 * batches, batch size, time limit) and its reaper windows (failure and timeout
 * periods) only as process-global filters. When Agents API and a consumer plugin
 * each hook those filters directly, whichever callback runs later
 * silently wins and the other's tuning is lost.
 *
 * Agents API therefore hooks them in exactly ONE place,
 * {@see register-action-scheduler-runner-policy.php}, which delegates every
 * callback to this class. Consumers supply their BASE policy through
 * `agents_api_action_scheduler_runner_policy` and Agents API composes its
 * workload-specific adjustments on top:
 *
 *   - concurrent_batches = base raised to the in-flight branch ceiling (capped at
 *     MAX_BRANCH_CONCURRENCY) plus additive continuation headroom (resume,
 *     reconcile, aggregate - each capped) while workflow work is in flight.
 *   - batch_size         = base, clamped to 1 while branch/aggregate work is in
 *     flight so each worker claims exactly one branch.
 *   - time_limit         = base.
 *   - failure_period /
 *     timeout_period     = max( base, branch reaper window ).
 *
 * The base policy is resolved lazily for the CURRENT blog on every call, so
 * `switch_to_blog()` on multisite yields that blog's policy. Defaults are Action
 * Scheduler's own values (seeded with the incoming filter value, so other
 * tuning still flows through), which makes the policy a no-op when no consumer
 * supplies one.
 *
 * The base policy also carries opt-in boolean runner FEATURES (all default
 * false), implemented by {@see WP_Agent_Action_Scheduler_Runner_Features}:
 *
 *   - async_dispatch_outside_admin     Dispatch Action Scheduler's async queue
 *                                      runner on `shutdown` of non-admin requests
 *                                      (system-cron sites rarely visit wp-admin).
 *   - retry_transient_claim_deadlocks  Wrap the `action_scheduler_run_queue`
 *                                      callback with a bounded retry for MySQL
 *                                      deadlock / lock-wait claim errors.
 *   - recover_dead_process_claims      Recover claims whose process has certainly
 *                                      died on the next queue run, instead of
 *                                      after the failure / timeout periods
 *                                      ({@see WP_Agent_Action_Scheduler_Claim_Recovery}).
 *
 * @package AgentsAPI
 * @since   0.6.0
 */

namespace AgentsAPI\AI\Workflows;

defined( 'ABSPATH' ) || exit;

/**
 * Composes the consumer base policy with Agents API workload adjustments.
 */
final class WP_Agent_Action_Scheduler_Runner_Policy {

	/** Consumer-facing base-policy filter. */
	public const POLICY_FILTER = 'agents_api_action_scheduler_runner_policy';

	/** Default branch reaper window, in seconds. */
	public const DEFAULT_BRANCH_REAPER_WINDOW = 3600;

	/**
	 * Action Scheduler's own defaults.
	 *
	 * @var array{concurrent_batches:int, batch_size:int, time_limit:int, failure_period:int, timeout_period:int}
	 */
	public const DEFAULTS = array(
		'concurrent_batches' => 1,
		'batch_size'         => 25,
		'time_limit'         => 30,
		'failure_period'     => 300,
		'timeout_period'     => 300,
	);

	/** Opt-in feature key: dispatch the async queue runner outside wp-admin. */
	public const FEATURE_ASYNC_DISPATCH_OUTSIDE_ADMIN = 'async_dispatch_outside_admin';

	/** Opt-in feature key: retry transient claim deadlocks in the queue runner. */
	public const FEATURE_RETRY_TRANSIENT_CLAIM_DEADLOCKS = 'retry_transient_claim_deadlocks';

	/** Opt-in feature key: recover claims whose process has died. */
	public const FEATURE_RECOVER_DEAD_PROCESS_CLAIMS = 'recover_dead_process_claims';

	/**
	 * Boolean feature defaults (all opt-in).
	 *
	 * @var array{async_dispatch_outside_admin:bool, retry_transient_claim_deadlocks:bool, recover_dead_process_claims:bool}
	 */
	public const FEATURE_DEFAULTS = array(
		self::FEATURE_ASYNC_DISPATCH_OUTSIDE_ADMIN    => false,
		self::FEATURE_RETRY_TRANSIENT_CLAIM_DEADLOCKS => false,
		self::FEATURE_RECOVER_DEAD_PROCESS_CLAIMS     => false,
	);

	/**
	 * Resolve the base policy for the current blog.
	 *
	 * @param array<string,mixed> $seed Optional per-key seeds (e.g. the incoming AS filter value).
	 * @return array{concurrent_batches:int, batch_size:int, time_limit:int, failure_period:int, timeout_period:int, async_dispatch_outside_admin:bool, retry_transient_claim_deadlocks:bool, recover_dead_process_claims:bool}
	 */
	public static function base_policy( array $seed = array() ): array {
		$defaults = self::DEFAULTS + self::FEATURE_DEFAULTS;
		foreach ( $seed as $key => $value ) {
			if ( array_key_exists( $key, $defaults ) ) {
				$defaults[ $key ] = is_bool( $defaults[ $key ] )
					? self::boolean( $value, $defaults[ $key ] )
					: self::positive_int( $value, $defaults[ $key ] );
			}
		}

		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;

		/**
		 * Base Action Scheduler queue-runner policy for the current blog.
		 *
		 * Resolved on every Action Scheduler filter call for the current blog, so
		 * a multisite `switch_to_blog()` yields that blog's policy. Agents API
		 * composes its workload adjustments (branch headroom, batch-size clamp,
		 * reaper window) on top of the returned values. Non-positive or
		 * non-numeric values fall back to the defaults.
		 *
		 * Return an array with any of the keys `concurrent_batches`, `batch_size`,
		 * `time_limit`, `failure_period` and `timeout_period` (positive ints), plus
		 * the opt-in boolean features `async_dispatch_outside_admin`,
		 * `retry_transient_claim_deadlocks` and `recover_dead_process_claims`
		 * (default false).
		 *
		 * @param mixed $policy  Default policy (Action Scheduler defaults).
		 * @param int   $blog_id Current blog id (0 when unavailable).
		 */
		$filtered = apply_filters( self::POLICY_FILTER, $defaults, $blog_id );
		$filtered = is_array( $filtered ) ? $filtered : array();

		$policy = array();
		foreach ( $defaults as $key => $default ) {
			$policy[ $key ] = is_bool( $default )
				? self::boolean( $filtered[ $key ] ?? null, $default )
				: self::positive_int( $filtered[ $key ] ?? null, $default );
		}

		/** @var array{concurrent_batches:int, batch_size:int, time_limit:int, failure_period:int, timeout_period:int, async_dispatch_outside_admin:bool, retry_transient_claim_deadlocks:bool, recover_dead_process_claims:bool} $policy */
		return $policy;
	}

	/**
	 * Whether an opt-in runner feature is enabled for the current blog.
	 *
	 * @param string $feature One of the FEATURE_* keys.
	 * @return bool
	 */
	public static function feature_enabled( string $feature ): bool {
		if ( ! array_key_exists( $feature, self::FEATURE_DEFAULTS ) ) {
			return false;
		}
		return (bool) self::base_policy()[ $feature ];
	}

	/**
	 * Whether async queue-runner dispatch outside wp-admin is enabled.
	 *
	 * @return bool
	 */
	public static function async_dispatch_outside_admin(): bool {
		return self::feature_enabled( self::FEATURE_ASYNC_DISPATCH_OUTSIDE_ADMIN );
	}

	/**
	 * Whether transient claim-deadlock retry is enabled.
	 *
	 * @return bool
	 */
	public static function retry_transient_claim_deadlocks(): bool {
		return self::feature_enabled( self::FEATURE_RETRY_TRANSIENT_CLAIM_DEADLOCKS );
	}

	/**
	 * Whether claims of dead processes are recovered early.
	 *
	 * @return bool
	 */
	public static function recover_dead_process_claims(): bool {
		return self::feature_enabled( self::FEATURE_RECOVER_DEAD_PROCESS_CLAIMS );
	}

	/**
	 * Effective concurrent-batch ceiling.
	 *
	 * Concurrent branch execution: Action Scheduler defaults to ONE concurrent
	 * batch, which drains a parallel fan-out serially. While this executor's
	 * branches are IN FLIGHT (pending + in-progress — a pending-only gate collapses
	 * as soon as claiming starts), the ceiling is raised to the in-flight branch
	 * count (capped at MAX_BRANCH_CONCURRENCY), never lowering the base. Resume,
	 * reconcile and aggregate continuations each add ADDITIVE, capped headroom on
	 * top, because AS compares the GLOBAL claim count against the ceiling: a lone
	 * due continuation with an unrelated claim outstanding would otherwise be
	 * starved until that claim is reaped. With nothing in flight the base passes
	 * through unchanged (bounded blast radius).
	 *
	 * @param mixed $batches Incoming concurrent-batch ceiling.
	 * @return int
	 */
	public static function concurrent_batches( $batches ): int {
		$base = self::base_policy( array( 'concurrent_batches' => $batches ) )['concurrent_batches'];

		$branches   = WP_Agent_Workflow_Action_Scheduler_Branch_Executor::branch_inflight_count();
		$resumes    = WP_Agent_Workflow_Action_Scheduler_Branch_Executor::resume_inflight_count();
		$reconciles = WP_Agent_Workflow_Action_Scheduler_Branch_Executor::reconcile_inflight_count();
		$aggregates = WP_Agent_Workflow_Action_Scheduler_Branch_Executor::aggregate_inflight_count();
		if ( $branches < 1 && $resumes < 1 && $reconciles < 1 && $aggregates < 1 ) {
			return $base;
		}

		$max = WP_Agent_Workflow_Action_Scheduler_Branch_Executor::MAX_BRANCH_CONCURRENCY;

		$branch_ceiling = max( $base, min( $branches, $max ) );

		return $branch_ceiling + min( $resumes, $max ) + min( $reconciles, $max ) + min( $aggregates, $max );
	}

	/**
	 * Effective batch size: base, clamped to 1 while branch or aggregate work is
	 * in flight so each worker claims exactly one branch and leaves the rest for
	 * its peers.
	 *
	 * @param mixed $batch_size Incoming batch size.
	 * @return int
	 */
	public static function batch_size( $batch_size ): int {
		if (
			WP_Agent_Workflow_Action_Scheduler_Branch_Executor::branch_inflight_count() > 0 ||
			WP_Agent_Workflow_Action_Scheduler_Branch_Executor::aggregate_inflight_count() > 0
		) {
			return 1;
		}
		return self::base_policy( array( 'batch_size' => $batch_size ) )['batch_size'];
	}

	/**
	 * Effective queue-runner time limit: base.
	 *
	 * @param mixed $time_limit Incoming time limit (seconds).
	 * @return int
	 */
	public static function time_limit( $time_limit ): int {
		return self::base_policy( array( 'time_limit' => $time_limit ) )['time_limit'];
	}

	/**
	 * Effective failure period: max( base, branch reaper window ).
	 *
	 * @param mixed $period Incoming failure period (seconds).
	 * @return int
	 */
	public static function failure_period( $period ): int {
		return max( self::base_policy( array( 'failure_period' => $period ) )['failure_period'], self::branch_reaper_window() );
	}

	/**
	 * Effective timeout period: max( base, branch reaper window ).
	 *
	 * @param mixed $period Incoming timeout period (seconds).
	 * @return int
	 */
	public static function timeout_period( $period ): int {
		return max( self::base_policy( array( 'timeout_period' => $period ) )['timeout_period'], self::branch_reaper_window() );
	}

	/**
	 * Seconds a workflow branch may run before Action Scheduler treats it as
	 * abandoned.
	 *
	 * A branch is EXPECTED to run long (multi-minute AI generation, code
	 * execution, remote calls), so AS's 300s default would reap healthy branches
	 * mid-flight. The reaper runs in a different process than the branch, so the
	 * window must be a persistent filter rather than set inside the branch.
	 *
	 * @return int
	 */
	public static function branch_reaper_window(): int {
		/**
		 * The seconds a workflow branch may run before Action Scheduler treats it
		 * as abandoned. Defaults to 3600 (1 hour).
		 *
		 * @param int $period Branch reaper window (seconds).
		 */
		return absint( apply_filters( 'agents_workflow_branch_failure_period', self::DEFAULT_BRANCH_REAPER_WINDOW ) );
	}

	/**
	 * Coerce a value to a positive int, falling back to the default.
	 *
	 * @param mixed $value    Candidate value.
	 * @param int   $fallback Fallback.
	 * @return int
	 */
	public static function positive_int( $value, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		$value = (int) $value;
		return $value > 0 ? $value : $fallback;
	}

	/**
	 * Coerce a value to a boolean, falling back to the default for values that
	 * are not recognizably boolean (true/false, 1/0, "yes"/"no", "on"/"off").
	 *
	 * @param mixed $value    Candidate value.
	 * @param bool  $fallback Fallback.
	 * @return bool
	 */
	public static function boolean( $value, bool $fallback ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_string( $value ) ) {
			$parsed = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
			if ( null !== $parsed && '' !== $value ) {
				return $parsed;
			}
		}
		return $fallback;
	}
}
