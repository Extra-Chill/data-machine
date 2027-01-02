<?php
/**
 * Per-action time budgets for bounded worker drains.
 *
 * @package DataMachine\Core\ActionScheduler
 */

namespace DataMachine\Core\ActionScheduler;

use DataMachine\Engine\Tasks\TaskRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Decide whether a bounded drain may still start an action.
 *
 * A time-bounded worker must not start an action it cannot finish before its
 * process deadline (#4301). Every action needs at least the default budget;
 * a system task can declare a larger need through its `getTaskMeta()` entry
 * `time_budget` (seconds), and extensions can adjust the per-task map with the
 * `datamachine_task_time_budgets` filter. Actions whose need exceeds the
 * remaining budget are left pending for a run that has enough time.
 */
final class ActionTimeBudget {

	/** Default seconds an action needs before a bounded drain may start it. */
	public const DEFAULT_SECONDS = 60;

	/**
	 * Default seconds every action needs.
	 */
	public static function defaultSeconds(): int {
		/**
		 * Filter the minimum remaining worker budget required to start any action.
		 *
		 * @param int $seconds Default action budget in seconds.
		 */
		return max( 0, (int) apply_filters( 'datamachine_worker_action_default_budget', self::DEFAULT_SECONDS ) );
	}

	/**
	 * Declared budgets keyed by system task type.
	 *
	 * @return array<string,int> Task type => seconds.
	 */
	public static function taskBudgets(): array {
		$budgets = array();
		foreach ( TaskRegistry::getHandlers() as $task_type => $handler_class ) {
			if ( ! method_exists( $handler_class, 'getTaskMeta' ) ) {
				continue;
			}

			$meta = $handler_class::getTaskMeta();
			if ( is_array( $meta ) && isset( $meta['time_budget'] ) && is_numeric( $meta['time_budget'] ) ) {
				$budgets[ $task_type ] = max( 0, (int) $meta['time_budget'] );
			}
		}

		/**
		 * Filter declared worker time budgets per system task type.
		 *
		 * @param array<string,int> $budgets Task type => seconds.
		 */
		$filtered = apply_filters( 'datamachine_task_time_budgets', $budgets );

		$normalized = array();
		foreach ( $filtered as $task_type => $seconds ) {
			$normalized[ (string) $task_type ] = max( 0, (int) $seconds );
		}

		return $normalized;
	}

	/**
	 * Largest budget any action can require.
	 */
	public static function maxSeconds(): int {
		$budgets = self::taskBudgets();
		return max( self::defaultSeconds(), empty( $budgets ) ? 0 : max( $budgets ) );
	}

	/**
	 * Seconds an action requires before a bounded drain may start it.
	 *
	 * @param string             $hook Action hook.
	 * @param array<mixed,mixed> $args Action args.
	 */
	public static function requiredSeconds( string $hook, array $args ): int {
		$default   = self::defaultSeconds();
		$task_type = self::taskTypeForAction( $hook, $args );
		if ( '' === $task_type ) {
			return $default;
		}

		return max( $default, self::taskBudgets()[ $task_type ] ?? 0 );
	}

	/**
	 * Whether an action needing $required seconds may start with $remaining left.
	 *
	 * @param int $remaining Remaining budget in seconds.
	 * @param int $required  Required budget in seconds.
	 */
	public static function canStart( int $remaining, int $required ): bool {
		return $remaining >= $required;
	}

	/**
	 * Build an Action Scheduler claim predicate for a budget deadline.
	 *
	 * Returns null when no action could be refused within the drain window, so
	 * unbudgeted drains keep their cheap unfiltered claim path.
	 *
	 * @param int           $deadline_at    Unix time by which started actions must finish.
	 * @param int           $window_seconds Longest the drain may keep starting actions; 0 = unbounded.
	 * @param \Closure|null $clock          Optional clock returning Unix seconds.
	 * @param int           $deferred       Counter incremented for each refused action.
	 * @return \Closure|null Predicate accepting (\ActionScheduler_Action $action): bool.
	 */
	public static function claimFilter( int $deadline_at, int $window_seconds, ?\Closure $clock = null, int &$deferred = 0 ): ?\Closure {
		$clock    = $clock ?? static fn (): int => time();
		$max      = self::maxSeconds();
		$default  = self::defaultSeconds();
		$deferred = 0;

		$remaining_at_end = $deadline_at - (int) $clock() - $window_seconds;
		if ( $window_seconds > 0 && $remaining_at_end >= $max ) {
			return null;
		}

		return static function ( $action ) use ( $deadline_at, $clock, $max, $default, &$deferred ): bool {
			$remaining = $deadline_at - (int) $clock();
			if ( self::canStart( $remaining, $max ) ) {
				return true;
			}

			$required = $default;
			if ( self::canStart( $remaining, $default ) && is_object( $action ) && method_exists( $action, 'get_hook' ) && method_exists( $action, 'get_args' ) ) {
				$args     = $action->get_args();
				$required = self::requiredSeconds( (string) $action->get_hook(), is_array( $args ) ? $args : array() );
			}

			if ( self::canStart( $remaining, $required ) ) {
				return true;
			}

			++$deferred;
			return false;
		};
	}

	/**
	 * Resolve the system task type an action executes, '' when not a task.
	 *
	 * @param string             $hook Action hook.
	 * @param array<mixed,mixed> $args Action args.
	 */
	public static function taskTypeForAction( string $hook, array $args ): string {
		$payload = isset( $args[0] ) && is_array( $args[0] ) && 1 === count( $args ) ? $args[0] : $args;

		if ( isset( $payload['task_type'] ) && is_string( $payload['task_type'] ) ) {
			return $payload['task_type'];
		}

		if ( ScopedDrainService::HOOK_EXECUTE_STEP !== $hook || ! function_exists( 'datamachine_get_engine_data' ) ) {
			return '';
		}

		$job_id = absint( $payload['job_id'] ?? 0 );
		if ( $job_id <= 0 ) {
			return '';
		}

		$engine_data = datamachine_get_engine_data( $job_id );
		$task_type   = $engine_data['task_type'] ?? '';

		return is_string( $task_type ) ? $task_type : '';
	}
}
