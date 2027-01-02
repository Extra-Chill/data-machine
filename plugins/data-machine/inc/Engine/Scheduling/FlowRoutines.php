<?php
/**
 * Flow and system-task scheduling adapter on Agents API Routines.
 *
 * Replaces the bespoke RecurringScheduler stack: every scheduled flow is a
 * routine (`flow-<id>`) whose wake target is the `datamachine/run-flow`
 * ability, and every built-in recurring system schedule is a routine
 * (`system-<schedule_id>`) targeting `datamachine/dispatch-system-task`.
 * One-time flow runs stay as plain Action Scheduler single actions under
 * `datamachine_run_flow_once` — routines are recurring by definition.
 *
 * Identity contract: recurring wakes use hook `wp_agent_routine_run_scheduled`,
 * args `['routine_id' => 'flow-N']`, group `agents-api`.
 *
 * `boot()` runs on every request that loads the full runtime: the routine
 * registry is in-memory by design, so persisted flows and schedules are
 * re-declared each boot for scheduled wakes and the hourly repair. Agents API
 * v0.17.0 compares the declaration to a persisted schedule record before
 * touching Action Scheduler. Missing or changed records take the per-routine
 * scheduling lock; hourly repair checks live coverage independently.
 *
 * First-run anchors: a system schedule may declare `first_run_callback` /
 * `first_run_arg` (e.g. `strtotime` / `'next thursday 15:00 UTC'`). The
 * resolved timestamp is passed as the routine's `first_run`; the backend
 * applies it only when it starts a new chain, so a relative anchor that
 * drifts with the clock never counts as a schedule change.
 *
 * @package DataMachine\Engine\Scheduling
 * @since   1.0.0
 */

namespace DataMachine\Engine\Scheduling;

use AgentsAPI\AI\Routines\WP_Agent_Routine;
use AgentsAPI\AI\Routines\WP_Agent_Routine_Cron;
use AgentsAPI\AI\Routines\WP_Agent_Routine_Registry;
use DataMachine\Core\ActionScheduler\GroupRegistrar;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Flows\WebhookCredentials;
use DataMachine\Engine\Tasks\RecurringScheduleRegistry;

defined( 'ABSPATH' ) || exit;

final class FlowRoutines {

	/**
	 * Action Scheduler hook for one-time (timestamp) flow runs.
	 */
	public const ONE_TIME_HOOK = 'datamachine_run_flow_once';

	/**
	 * Action Scheduler group for one-time flow runs (Data Machine's own group).
	 */
	public const ONE_TIME_GROUP = GroupRegistrar::GROUP;

	/**
	 * Wake target for flow routines.
	 */
	private const FLOW_ABILITY = 'datamachine/run-flow';

	/**
	 * Wake target for system-schedule routines.
	 */
	private const SYSTEM_DISPATCH_ABILITY = 'datamachine/dispatch-system-task';

	/**
	 * Cached availability of the Agents API routines substrate.
	 */
	private static ?bool $available = null;

	/**
	 * Whether the ability-permission filter has been installed.
	 */
	private static bool $permission_installed = false;

	/**
	 * Whether the unavailable-substrate warning has fired this request.
	 */
	private static bool $unavailable_logged = false;

	/**
	 * Whether the routines substrate (Agents API v0.11.0+) is loadable.
	 */
	public static function available(): bool {
		if ( null === self::$available ) {
			self::$available = class_exists( WP_Agent_Routine_Registry::class )
				&& interface_exists( '\AgentsAPI\AI\Routines\WP_Agent_Routine_Backend' );
		}

		return self::$available;
	}

	/**
	 * Log once per request when the substrate is missing, then skip.
	 */
	private static function log_unavailable(): void {
		if ( self::$unavailable_logged ) {
			return;
		}

		self::$unavailable_logged = true;
		do_action(
			'datamachine_log',
			'error',
			'Agents API routines substrate unavailable; flow scheduling skipped',
			array( 'error_code' => 'routines_substrate_missing' )
		);
	}

	/**
	 * The routine id for a flow.
	 *
	 * @param int $flow_id Flow ID.
	 */
	public static function routine_id( int $flow_id ): string {
		return 'flow-' . $flow_id;
	}

	/**
	 * The routine id for a built-in system schedule.
	 *
	 * @param string $schedule_id Schedule id from RecurringScheduleRegistry.
	 */
	public static function system_routine_id( string $schedule_id ): string {
		$id = 'system-' . $schedule_id;
		// Routine ids pass through sanitize_title() in the substrate; mirror
		// that here so lookups match registered ids.
		return function_exists( 'sanitize_title' ) ? sanitize_title( $id ) : $id;
	}

	/**
	 * Resolve an interval alias to seconds via the scheduler-intervals table.
	 *
	 * @param string|null $alias Interval key or alias; `manual`, `one_time`,
	 *                          `cron`, and unknown keys resolve to null.
	 */
	public static function interval_seconds( ?string $alias ): ?int {
		if ( null === $alias || '' === $alias ) {
			return null;
		}

		if ( in_array( $alias, array( 'manual', 'one_time', 'cron' ), true ) ) {
			return null;
		}

		if ( self::looks_like_cron_expression( $alias ) ) {
			return null;
		}

		$resolved  = function_exists( 'datamachine_resolve_interval_alias' )
			? datamachine_resolve_interval_alias( $alias )
			: $alias;
		$intervals = apply_filters( 'datamachine_scheduler_intervals', array() );
		$seconds   = (int) ( is_array( $intervals[ $resolved ] ?? null ) ? ( $intervals[ $resolved ]['seconds'] ?? 0 ) : 0 );

		return $seconds > 0 ? $seconds : null;
	}

	/**
	 * Strip scheduler-owned derived keys, leaving the portable desired config.
	 *
	 * Pure function; used by export surfaces.
	 *
	 * @param array<string, mixed> $config Scheduling configuration.
	 * @return array<string, mixed>
	 */
	public static function portable_desired_config( array $config ): array {
		foreach ( array( 'interval_seconds', 'first_run', 'scheduled_time', 'action_id', 'schedule_reconciliation', 'datamachine_last_suppressed_run' ) as $runtime_key ) {
			unset( $config[ $runtime_key ] );
		}

		return $config;
	}

	/**
	 * Express a schedule as the one string a portable flow document carries.
	 *
	 * Cron schedules travel as their expression, which sync() accepts as an
	 * interval. Every other schedule travels as its interval key.
	 *
	 * @param array<string, mixed> $config Scheduling configuration.
	 */
	public static function portable_schedule( array $config ): string {
		$interval   = (string) ( $config['interval'] ?? 'manual' );
		$expression = (string) ( $config['cron_expression'] ?? '' );

		return 'cron' === $interval && '' !== $expression ? $expression : $interval;
	}

	/**
	 * The single scheduling entry point for flows.
	 *
	 * Persists the desired scheduling config on the flow row, then applies it:
	 * unregisters the routine for manual/disabled flows, registers an interval
	 * or cron-expression routine otherwise, and schedules a one-shot action
	 * for `one_time` runs. Idempotent: an unchanged desired config with live
	 * coverage is a no-op so unrelated flow updates never reset timers.
	 *
	 * @param int                  $flow_id           Flow ID.
	 * @param array<string, mixed> $scheduling_config Desired scheduling config.
	 * @param bool                 $force             Skip the unchanged guard.
	 * @return true|\WP_Error True on success.
	 */
	public static function sync( int $flow_id, array $scheduling_config, bool $force = false ): bool|\WP_Error {
		$flows_db = new Flows();

		$flow = $flows_db->get_flow( $flow_id );
		if ( ! $flow ) {
			return new \WP_Error( 'flow_not_found', "Flow {$flow_id} not found", array( 'status' => 404 ) );
		}

		$current = $flow['scheduling_config'] ?? array();
		if ( is_string( $current ) ) {
			$current = json_decode( $current, true ) ?? array();
		}
		if ( ! is_array( $current ) ) {
			$current = array();
		}

		$scheduling_config = WebhookCredentials::restore_for_update( $scheduling_config, $current );
		$interval          = isset( $scheduling_config['interval'] ) && is_string( $scheduling_config['interval'] )
			? ( function_exists( 'datamachine_resolve_interval_alias' )
				? datamachine_resolve_interval_alias( $scheduling_config['interval'] )
				: $scheduling_config['interval'] )
			: null;

		// A bare cron expression normalizes to interval=cron + cron_expression,
		// matching the stored desired-state shape the old scheduler wrote.
		if ( null !== $interval
			&& ! in_array( $interval, array( 'manual', 'one_time', 'cron' ), true )
			&& self::looks_like_cron_expression( $interval )
		) {
			$scheduling_config['cron_expression'] = is_string( $scheduling_config['cron_expression'] ?? null )
				? (string) $scheduling_config['cron_expression']
				: $interval;
			$interval                             = 'cron';
		}

		$enabled = false !== ( $scheduling_config['enabled'] ?? true );

		if ( ! $force && self::scheduling_unchanged( $current, $scheduling_config, $interval, $enabled, $flow_id ) ) {
			return true;
		}

		$desired             = self::portable_desired_config( $scheduling_config );
		$desired['interval'] = $interval ?? 'manual';
		if ( ! $enabled ) {
			$desired['enabled'] = false;
		}

		if ( ! $flows_db->update_flow_scheduling( $flow_id, $desired ) ) {
			return new \WP_Error(
				'schedule_persist_failed',
				"Desired schedule for flow {$flow_id} could not be persisted.",
				array(
					'status'         => 503,
					'retryable'      => true,
					'retry_after_ms' => 250,
				)
			);
		}

		if ( ! self::available() ) {
			if ( $enabled && ! in_array( $desired['interval'], array( 'manual' ), true ) ) {
				self::log_unavailable();
				return new \WP_Error(
					'routines_unavailable',
					'Agents API routines substrate is unavailable; the schedule was persisted but not registered.',
					array(
						'status'    => 503,
						'retryable' => true,
					)
				);
			}

			return true;
		}

		$routine_id = self::routine_id( $flow_id );
		$flow_name  = is_string( $flow['flow_name'] ?? null ) ? (string) $flow['flow_name'] : '';
		$result     = true;

		if ( ! $enabled || 'manual' === $desired['interval'] ) {
			self::unregister_routine( $routine_id );
			self::cancel_one_time( $flow_id );
		} elseif ( 'one_time' === $desired['interval'] ) {
			self::unregister_routine( $routine_id );
			$result = self::schedule_one_time( $flow_id, $scheduling_config );
		} else {
			self::cancel_one_time( $flow_id );
			$args = self::flow_routine_args( $flow_id, $desired, $flow_name );
			if ( null === $args ) {
				$result = new \WP_Error(
					'invalid_schedule',
					sprintf( "Flow %d has an invalid recurring interval '%s'.", $flow_id, (string) $desired['interval'] ),
					array( 'status' => 400 )
				);
			} else {
				$result = WP_Agent_Routine_Registry::register( $routine_id, $args );
				// An explicit sync can repair missing coverage immediately, even
				// if registration trusted a matching persisted schedule record.
				$backend = WP_Agent_Routine_Registry::backend();
				if ( ! is_wp_error( $result ) && null !== $backend && ! self::routine_pending( $flow_id ) && ! $backend->repair( $result ) ) {
					$result = new \WP_Error( 'schedule_failed', 'The recurring flow schedule could not be repaired.', array( 'status' => 503 ) );
				}
			}
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( 'cron' === $desired['interval'] && $enabled ) {
			do_action(
				'datamachine_log',
				'info',
				'Flow scheduled with cron expression',
				array(
					'flow_id'         => $flow_id,
					'cron_expression' => (string) ( $desired['cron_expression'] ?? '' ),
					'next_run'        => self::next_run( $flow_id ),
					'routine_id'      => $routine_id,
				)
			);
		}

		return true;
	}

	/**
	 * Cancel every schedule this adapter owns for a flow.
	 *
	 * @param int $flow_id Flow ID.
	 */
	public static function unschedule( int $flow_id ): void {
		if ( ! self::available() ) {
			return;
		}

		self::unregister_routine( self::routine_id( $flow_id ) );
		self::cancel_one_time( $flow_id );
	}

	/** Restore the request's routine registration after a schedule transaction rolls back. */
	public static function restore_runtime( int $flow_id ): void {
		if ( ! self::available() ) {
			return;
		}
		$flow = ( new Flows() )->get_flow( $flow_id );
		$args = $flow ? self::flow_routine_args( $flow_id, $flow['scheduling_config'], $flow['flow_name'] ) : null;
		if ( null === $args ) {
			self::unregister_routine( self::routine_id( $flow_id ) );
		} else {
			WP_Agent_Routine_Registry::register( self::routine_id( $flow_id ), $args );
		}
	}

	/**
	 * Pause a flow's routine without losing the persisted schedule definition.
	 *
	 * @param int $flow_id Flow ID.
	 * @return true|\WP_Error
	 */
	public static function pause( int $flow_id ): bool|\WP_Error {
		$flows_db   = new Flows();
		$scheduling = $flows_db->get_flow_scheduling( $flow_id );
		if ( null === $scheduling ) {
			return new \WP_Error( 'flow_not_found', "Flow {$flow_id} not found", array( 'status' => 404 ) );
		}

		$scheduling['enabled'] = false;

		return self::sync( $flow_id, $scheduling, true );
	}

	/**
	 * Resume a paused flow by re-registering its persisted schedule.
	 *
	 * @param int $flow_id Flow ID.
	 * @return true|\WP_Error
	 */
	public static function resume( int $flow_id ): bool|\WP_Error {
		$flows_db   = new Flows();
		$scheduling = $flows_db->get_flow_scheduling( $flow_id );
		if ( null === $scheduling ) {
			return new \WP_Error( 'flow_not_found', "Flow {$flow_id} not found", array( 'status' => 404 ) );
		}

		unset( $scheduling['enabled'], $scheduling['paused_reason'] );

		return self::sync( $flow_id, $scheduling, true );
	}

	/**
	 * Next scheduled run for one flow, as a UTC datetime string.
	 *
	 * @param int $flow_id Flow ID.
	 */
	public static function next_run( int $flow_id ): ?string {
		return $flow_id > 0 ? self::next_runs( array( $flow_id ) )[ $flow_id ] : null;
	}

	/**
	 * Bulk next-run resolution for list views: one query for the whole set.
	 *
	 * @param array<int, int> $flow_ids Flow IDs.
	 * @return array<int, string|null> Flow ID → UTC datetime, or null.
	 */
	public static function next_runs( array $flow_ids ): array {
		$result = array_fill_keys( array_map( 'intval', $flow_ids ), null );
		if ( array() === $result ) {
			return $result;
		}

		$routine_runs = self::routine_next_runs( array_keys( $result ) );
		foreach ( array_keys( $result ) as $flow_id ) {
			$timestamp = $routine_runs[ $flow_id ] ?? self::one_time_next_run( $flow_id );
			if ( null !== $timestamp ) {
				$result[ $flow_id ] = gmdate( 'Y-m-d H:i:s', $timestamp );
			}
		}

		return $result;
	}

	/**
	 * Next pending routine wake per flow, read through the routine backend.
	 *
	 * @param array<int, int> $flow_ids Flow IDs.
	 * @return array<int, int|null> Flow ID → Unix timestamp, or null.
	 */
	private static function routine_next_runs( array $flow_ids ): array {
		$backend = WP_Agent_Routine_Registry::backend();
		$out     = array_fill_keys( $flow_ids, null );
		if ( null === $backend || array() === $flow_ids ) {
			return $out;
		}

		$routine_ids = array_combine( array_map( array( self::class, 'routine_id' ), $flow_ids ), $flow_ids );
		foreach ( $backend->next_runs( array_keys( $routine_ids ) ) as $routine_id => $timestamp ) {
			if ( isset( $routine_ids[ $routine_id ] ) ) {
				$out[ $routine_ids[ $routine_id ] ] = $timestamp;
			}
		}
		return $out;
	}

	/**
	 * Next pending one-time run for a flow (Data Machine's own action).
	 *
	 * @param int $flow_id Flow ID.
	 */
	private static function one_time_next_run( int $flow_id ): ?int {
		if ( ! self::as_ready() ) {
			return null;
		}

		$timestamp = as_next_scheduled_action( self::ONE_TIME_HOOK, array( 'flow_id' => $flow_id ), self::ONE_TIME_GROUP );
		return is_int( $timestamp ) && $timestamp > 0 ? $timestamp : null;
	}

	/**
	 * Register every persisted flow and system schedule as a routine.
	 *
	 * Runs on `init` of every full-runtime request. Reads desired schedules
	 * from the flow table; matching schedule records bypass Action Scheduler.
	 *
	 * Per-routine registration is isolated with its own try/catch (see
	 * {@see register_routine_logged()}) so one bad routine does not stop the
	 * rest of the set from registering.
	 */
	public static function boot(): void {
		if ( ! self::available() ) {
			self::log_unavailable();
			return;
		}

		self::install_permission_filter();

		$flows_db = new Flows();
		foreach ( $flows_db->get_flow_schedules() as $row ) {
			$flow_id    = (int) ( $row['flow_id'] ?? 0 );
			$scheduling = $row['scheduling_config'] ?? array();
			if ( ! is_array( $scheduling ) ) {
				$scheduling = json_decode( (string) $scheduling, true ) ?? array();
			}

			if ( $flow_id <= 0 ) {
				continue;
			}

			$flow_name = is_string( $row['flow_name'] ?? null ) ? (string) $row['flow_name'] : '';
			$args      = self::flow_routine_args( $flow_id, $scheduling, $flow_name );
			if ( null === $args ) {
				continue;
			}

			self::register_routine_logged(
				self::routine_id( $flow_id ),
				$args,
				array( 'flow_id' => $flow_id )
			);
		}

		foreach ( RecurringScheduleRegistry::all() as $schedule ) {
			$schedule_id = (string) ( $schedule['schedule_id'] ?? '' );
			if ( '' === $schedule_id ) {
				continue;
			}

			$routine_id = self::system_routine_id( $schedule_id );
			if ( ! self::system_schedule_active( $schedule ) ) {
				// Clear a previously minted schedule on disable, even if the
				// registry is empty in this request. Without a generation, leave
				// any stray action for the hourly pass instead of querying AS.
				if ( is_wp_error( WP_Agent_Routine_Registry::unregister( $routine_id ) ) && null !== self::current_generation( $routine_id ) ) {
					WP_Agent_Routine_Registry::backend()?->unregister( $routine_id );
				}
				continue;
			}

			$args = self::system_routine_args( $schedule );
			if ( null === $args ) {
				continue;
			}

			self::register_routine_logged(
				$routine_id,
				$args,
				array( 'schedule_id' => $schedule_id )
			);
		}
	}

	/**
	 * Resolve a system schedule's declared first-run anchor to a timestamp.
	 *
	 * Honors the `first_run_callback` / `first_run_arg` contract documented
	 * on {@see RecurringScheduleRegistry}. A string `first_run_arg` without a
	 * callback is parsed with `strtotime()`. Returns null when no anchor is
	 * declared, the callback is not callable, or the result is not a future
	 * timestamp.
	 *
	 * @param array<string, mixed> $schedule Normalized schedule definition.
	 * @param int|null             $now      Reference "now" (tests); defaults to time().
	 * @return int|null Unix timestamp of the first run, or null.
	 */
	public static function system_first_run_anchor( array $schedule, ?int $now = null ): ?int {
		$callback = $schedule['first_run_callback'] ?? null;
		$arg      = $schedule['first_run_arg'] ?? null;

		if ( null === $callback && ( ! is_string( $arg ) || '' === trim( $arg ) ) ) {
			return null;
		}

		if ( null === $callback ) {
			$callback = 'strtotime';
		}

		if ( ! is_callable( $callback ) ) {
			return null;
		}

		try {
			$timestamp = null === $arg ? call_user_func( $callback ) : call_user_func( $callback, $arg );
		} catch ( \Throwable $error ) {
			unset( $error );
			return null;
		}

		$now = $now ?? time();
		if ( ! is_numeric( $timestamp ) || (int) $timestamp <= $now ) {
			return null;
		}

		return (int) $timestamp;
	}

	/**
	 * The routine's current schedule generation, or null when unknown.
	 *
	 * @param string $routine_id Routine id.
	 */
	private static function current_generation( string $routine_id ): ?string {
		$backend = WP_Agent_Routine_Registry::backend();
		return null === $backend ? null : $backend->current_generation( $routine_id );
	}

	/**
	 * Register one routine and log any registration error or thrown exception.
	 *
	 * Never lets a thrown exception escape: one routine's registration
	 * failure must not abort the rest of the boot loop.
	 *
	 * @param string               $routine_id  Routine id.
	 * @param array<string, mixed> $args        Registry args.
	 * @param array<string, mixed> $log_context Extra identifiers for the error log.
	 * @return bool True when the routine registered.
	 */
	private static function register_routine_logged( string $routine_id, array $args, array $log_context ): bool {
		try {
			$registered = WP_Agent_Routine_Registry::register( $routine_id, $args );
		} catch ( \Throwable $error ) {
			do_action(
				'datamachine_log',
				'error',
				'Routine registration threw',
				array_merge(
					$log_context,
					array(
						'routine_id' => $routine_id,
						'error'      => $error->getMessage(),
					)
				)
			);
			return false;
		}

		if ( ! is_wp_error( $registered ) ) {
			return true;
		}

		do_action(
			'datamachine_log',
			'error',
			'Routine registration failed',
			array_merge(
				$log_context,
				array(
					'routine_id' => $routine_id,
					'error'      => $registered->get_error_message(),
				)
			)
		);

		return false;
	}

	/**
	 * Reconcile the routine registry against the scheduling backend.
	 *
	 * Repairs missing routine coverage and cancels orphaned routine actions.
	 * Declare the current schedules before handing off to Agents API so the
	 * backend does not mistake valid chains for orphans. The substrate
	 * serializes apply-mode reconciliation; dry runs do not take its lock.
	 *
	 * @param bool $apply Repair missing coverage when true; dry-run otherwise.
	 * @return array<string, mixed> Reconciliation report. A caller that lost
	 *                              the lock race gets back `skipped => true`
	 *                              with `success => true` — lock contention is
	 *                              not a failure, it means another reconcile is
	 *                              already in flight.
	 */
	public static function reconcile( bool $apply = false ): array {
		if ( ! self::available() ) {
			self::log_unavailable();
			return array(
				'success' => false,
				'applied' => $apply,
				'covered' => 0,
				'missing' => 0,
				'removed' => 0,
				'errors'  => array( '_substrate' => 'Agents API routines substrate is unavailable.' ),
			);
		}

		self::boot();
		$report = WP_Agent_Routine_Registry::reconcile( array( 'dry_run' => ! $apply ) );

		// Keep the ability/CLI report contract without acquiring a second lock.
		if ( isset( $report['errors']['_lock'] ) ) {
			return array(
				'success' => true,
				'applied' => $apply,
				'skipped' => true,
				'reason'  => 'locked',
				'covered' => 0,
				'missing' => 0,
				'removed' => 0,
				'errors'  => array(),
			);
		}

		$enqueued = $report['enqueued'];
		$removed  = $report['removed'];
		$covered  = $report['unchanged'];
		$errors   = $report['errors'];

		return array(
			'success'     => array() === $errors,
			'applied'     => $apply,
			'covered'     => count( $covered ),
			'missing'     => count( $enqueued ),
			'removed'     => count( $removed ),
			'routine_ids' => array(
				'missing' => $enqueued,
				'removed' => $removed,
			),
			'errors'      => $errors,
		);
	}

	/**
	 * Detect whether a value looks like a cron expression.
	 *
	 * Cron expressions have 5-6 space-separated parts (minute hour day month
	 * weekday [year]) or start with @ (e.g. @daily).
	 *
	 * @param string $value Value to check.
	 */
	public static function looks_like_cron_expression( string $value ): bool {
		if ( str_starts_with( $value, '@' ) ) {
			return true;
		}

		$parts = preg_split( '/\s+/', trim( $value ) );
		if ( ! is_array( $parts ) || count( $parts ) < 5 || count( $parts ) > 6 ) {
			return false;
		}

		foreach ( $parts as $part ) {
			if ( ! preg_match( '/^[\d\*\/\-\,\?LW#A-Za-z]+$/', $part ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Next run of a cron expression, on the clock its routine runs on.
	 *
	 * @param string $expression Cron expression.
	 * @param int    $after      Unix timestamp.
	 * @param string $timezone   Timezone the expression is read in; the site's when empty.
	 * @return int|null Unix timestamp, or null when the expression or timezone can't be read or never matches.
	 */
	public static function next_cron_run( string $expression, int $after, string $timezone = '' ): ?int {
		return WP_Agent_Routine_Cron::is_valid( $expression )
			? WP_Agent_Routine_Cron::next( $expression, '' !== $timezone ? $timezone : wp_timezone_string(), $after )
			: null;
	}

	/**
	 * Whether a cron expression can be read and has a next run.
	 *
	 * @param string $expression Cron expression.
	 * @param string $timezone   Timezone the expression is read in; the site's when empty.
	 */
	public static function is_valid_cron_expression( string $expression, string $timezone = '' ): bool {
		return null !== self::next_cron_run( $expression, time(), $timezone );
	}

	/**
	 * Human-readable description of a cron expression.
	 *
	 * @param string $expression Cron expression.
	 * @param string $timezone   Timezone the expression is read in; the site's when empty.
	 */
	public static function describe_cron_expression( string $expression, string $timezone = '' ): string {
		$shortcuts = array(
			'@yearly'   => 'Once a year (Jan 1, midnight)',
			'@annually' => 'Once a year (Jan 1, midnight)',
			'@monthly'  => 'Once a month (1st, midnight)',
			'@weekly'   => 'Once a week (Sunday, midnight)',
			'@daily'    => 'Once a day (midnight)',
			'@hourly'   => 'Once an hour',
		);

		if ( isset( $shortcuts[ $expression ] ) ) {
			return $shortcuts[ $expression ];
		}

		$next_run = self::next_cron_run( $expression, time(), $timezone );
		return null === $next_run ? $expression : sprintf( 'Next: %s', wp_date( 'Y-m-d H:i:s T', $next_run ) );
	}

	/**
	 * Extract the flow id from a flow routine id, or 0.
	 *
	 * @param string $routine_id Routine id.
	 */
	public static function flow_id_from_routine_id( string $routine_id ): int {
		if ( ! preg_match( '/^flow-(\d+)$/', $routine_id, $matches ) ) {
			return 0;
		}

		return (int) $matches[1];
	}

	/**
	 * Build registry args for a flow routine, or null when not schedulable.
	 *
	 * @param int                  $flow_id    Flow ID.
	 * @param array<string, mixed> $scheduling Scheduling config.
	 * @param string               $flow_name  Flow display name.
	 * @return array<string, mixed>|null
	 */
	private static function flow_routine_args( int $flow_id, array $scheduling, string $flow_name ): ?array {
		if ( false === ( $scheduling['enabled'] ?? true ) ) {
			return null;
		}

		$interval = (string) ( $scheduling['interval'] ?? 'manual' );
		if ( in_array( $interval, array( 'manual', 'one_time' ), true ) ) {
			return null;
		}

		$args = array(
			'ability' => self::FLOW_ABILITY,
			'input'   => array(
				'flow_id'        => $flow_id,
				'respect_paused' => true,
			),
			'label'   => '' !== $flow_name ? $flow_name : self::routine_id( $flow_id ),
		);

		if ( 'cron' === $interval || self::looks_like_cron_expression( $interval ) ) {
			$expression = 'cron' === $interval ? (string) ( $scheduling['cron_expression'] ?? '' ) : $interval;
			$timezone   = (string) ( $scheduling['timezone'] ?? '' );
			if ( '' === $expression || ! self::is_valid_cron_expression( $expression, $timezone ) ) {
				return null;
			}

			$args['expression'] = $expression;
			if ( '' !== $timezone ) {
				$args['timezone'] = $timezone;
			}
			$args['stagger'] = false;
			return $args;
		}

		$seconds = self::interval_seconds( $interval );
		if ( null === $seconds ) {
			return null;
		}

		$args['interval'] = $seconds;
		$args['stagger']  = true;
		return $args;
	}

	/**
	 * Whether a system schedule is active on the current site.
	 *
	 * @param array<string, mixed> $schedule Normalized schedule definition.
	 */
	private static function system_schedule_active( array $schedule ): bool {
		return RecurringScheduleRegistry::isOwnedByCurrentSite( $schedule )
			&& RecurringScheduleRegistry::isEnabled( $schedule );
	}

	/**
	 * Build registry args for a system-schedule routine, or null.
	 *
	 * @param array<string, mixed> $schedule Normalized schedule definition.
	 * @return array<string, mixed>|null
	 */
	private static function system_routine_args( array $schedule ): ?array {
		$schedule_id = (string) ( $schedule['schedule_id'] ?? '' );
		if ( '' === $schedule_id ) {
			return null;
		}

		$args = array(
			'ability' => self::SYSTEM_DISPATCH_ABILITY,
			'input'   => array( 'schedule_id' => $schedule_id ),
			'label'   => (string) ( $schedule['label'] ?? $schedule_id ),
			'stagger' => true,
		);

		$interval = (string) ( $schedule['interval'] ?? 'daily' );
		if ( 'cron' === $interval || self::looks_like_cron_expression( $interval ) ) {
			$expression = 'cron' === $interval ? (string) ( $schedule['cron_expression'] ?? '' ) : $interval;
			if ( '' === $expression || ! self::is_valid_cron_expression( $expression ) ) {
				return null;
			}

			$args['expression'] = $expression;
			$args['stagger']    = false;
			return $args;
		}

		$seconds = self::interval_seconds( $interval );
		if ( null === $seconds ) {
			return null;
		}

		$args['interval'] = $seconds;
		$first_run        = self::system_first_run_anchor( $schedule );
		if ( null !== $first_run ) {
			$args['first_run'] = $first_run;
		}
		return $args;
	}

	/**
	 * Unregister a flow routine, clearing its backend record even if it is
	 * not declared in the current request.
	 *
	 * @param string $routine_id Routine id.
	 */
	private static function unregister_routine( string $routine_id ): void {
		if ( ! self::available() ) {
			return;
		}

		if ( is_wp_error( WP_Agent_Routine_Registry::unregister( $routine_id ) ) ) {
			WP_Agent_Routine_Registry::backend()?->unregister( $routine_id );
		}
	}

	/**
	 * Cancel a pending one-time action for a flow, if any.
	 *
	 * @param int $flow_id Flow ID.
	 */
	private static function cancel_one_time( int $flow_id ): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions( self::ONE_TIME_HOOK, array( 'flow_id' => $flow_id ), self::ONE_TIME_GROUP );
	}

	/**
	 * Schedule the one-time execution action for a flow.
	 *
	 * @param int                  $flow_id   Flow ID.
	 * @param array<string, mixed> $scheduling Desired scheduling config.
	 * @return true|\WP_Error
	 */
	private static function schedule_one_time( int $flow_id, array $scheduling ): bool|\WP_Error {
		$timestamp = $scheduling['timestamp'] ?? null;

		if ( ! is_numeric( $timestamp ) || (int) $timestamp <= 0 ) {
			return new \WP_Error(
				'invalid_schedule',
				'A one-time schedule requires a numeric timestamp.',
				array( 'status' => 400 )
			);
		}

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return new \WP_Error(
				'routines_unavailable',
				'Action Scheduler is unavailable; the one-time run was not scheduled.',
				array(
					'status'    => 503,
					'retryable' => true,
				)
			);
		}

		self::cancel_one_time( $flow_id );
		$result = self::enqueue_one_time( $flow_id, (int) $timestamp );

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Enqueue an additional run without changing desired state or existing actions.
	 *
	 * @return int|\WP_Error Newly created Action Scheduler action ID.
	 */
	public static function enqueue_one_time( int $flow_id, int $timestamp ): int|\WP_Error {
		if ( $timestamp <= 0 ) {
			return new \WP_Error( 'invalid_schedule', 'A one-time schedule requires a positive timestamp.', array( 'status' => 400 ) );
		}
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return new \WP_Error( 'routines_unavailable', 'Action Scheduler is unavailable.', array(
				'status'    => 503,
				'retryable' => true,
			) );
		}

		$action_id = as_schedule_single_action(
			$timestamp,
			self::ONE_TIME_HOOK,
			array( 'flow_id' => $flow_id ),
			self::ONE_TIME_GROUP
		);
		if ( ! $action_id ) {
			return new \WP_Error( 'schedule_failed', 'The one-time run could not be scheduled.', array(
				'status'    => 503,
				'retryable' => true,
			) );
		}

		return (int) $action_id;
	}

	/**
	 * The flow-scheduling unchanged guard.
	 *
	 * Compares the portable desired state and verifies live coverage so an
	 * unchanged flow update never resets timers, while a lost schedule is
	 * repaired on the next explicit sync.
	 *
	 * @param array<string, mixed> $current   Persisted scheduling config.
	 * @param array<string, mixed> $incoming  Incoming scheduling config.
	 * @param string|null          $interval  Resolved incoming interval.
	 * @param bool                 $enabled   Incoming enabled state.
	 * @param int                  $flow_id   Flow ID.
	 */
	private static function scheduling_unchanged( array $current, array $incoming, ?string $interval, bool $enabled, int $flow_id ): bool {
		$current_desired  = self::portable_desired_config( $current );
		$incoming_desired = self::portable_desired_config( $incoming );

		$incoming_desired['interval'] = $interval ?? 'manual';
		if ( ! $enabled ) {
			$incoming_desired['enabled'] = false;
		}

		if ( self::canonical_config_json( $current_desired ) !== self::canonical_config_json( $incoming_desired ) ) {
			return false;
		}

		// Manual desired state is converged only when no stale schedule remains.
		if ( 'manual' === $incoming_desired['interval'] || false === ( $incoming_desired['enabled'] ?? true ) ) {
			return ! self::has_live_coverage( $flow_id );
		}

		if ( 'one_time' === $incoming_desired['interval'] ) {
			return self::has_live_coverage( $flow_id );
		}

		return self::routine_pending( $flow_id );
	}

	/**
	 * Order-insensitive canonical JSON of a config for equality comparison.
	 *
	 * @param array<string, mixed> $config Config to canonicalize.
	 */
	private static function canonical_config_json( array $config ): string {
		self::ksort_recursive( $config );
		$encoded = wp_json_encode( $config );
		return is_string( $encoded ) ? $encoded : '';
	}

	/**
	 * @param array<string, mixed> $config Config sorted in place.
	 */
	private static function ksort_recursive( array &$config ): void {
		ksort( $config );
		foreach ( $config as &$value ) {
			if ( is_array( $value ) ) {
				self::ksort_recursive( $value );
			}
		}
		unset( $value );
	}

	/**
	 * Whether the flow's routine (or one-time action) has a pending wake.
	 *
	 * @param int $flow_id Flow ID.
	 */
	private static function has_live_coverage( int $flow_id ): bool {
		return self::routine_pending( $flow_id ) || null !== self::one_time_next_run( $flow_id );
	}

	/**
	 * Whether the flow's routine wake is currently pending.
	 *
	 * @param int $flow_id Flow ID.
	 */
	private static function routine_pending( int $flow_id ): bool {
		return null !== self::routine_next_runs( array( $flow_id ) )[ $flow_id ];
	}

	/**
	 * Whether Action Scheduler's datastore is ready for reads.
	 */
	private static function as_ready(): bool {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return false;
		}

		if ( function_exists( 'did_action' ) && class_exists( '\ActionScheduler' ) ) {
			return \ActionScheduler::is_initialized();
		}

		return true;
	}

	/**
	 * Install the routine ability-permission allow-list.
	 *
	 * Default deny at the substrate; this filter allows only routines this
	 * adapter actually registered this request, targeting DM-owned abilities.
	 */
	private static function install_permission_filter(): void {
		if ( self::$permission_installed ) {
			return;
		}

		self::$permission_installed = true;
		add_filter( 'wp_agent_routine_ability_permission', array( self::class, 'filter_ability_permission' ), 10, 3 );
	}

	/**
	 * Allow-list callback for scheduled routine ability execution.
	 *
	 * @param bool             $allowed Default decision (false).
	 * @param WP_Agent_Routine $routine The waking routine.
	 * @param mixed            $ability The resolved target ability.
	 */
	public static function filter_ability_permission( bool $allowed, WP_Agent_Routine $routine, $ability ): bool {
		unset( $allowed, $ability );

		$routine_id = $routine->get_id();
		$target     = $routine->get_ability();

		if ( preg_match( '/^flow-\d+$/', $routine_id ) === 1 && self::FLOW_ABILITY === $target ) {
			return null !== WP_Agent_Routine_Registry::find( $routine_id );
		}

		if ( preg_match( '/^system-[a-z0-9_-]+$/', $routine_id ) === 1 && self::SYSTEM_DISPATCH_ABILITY === $target ) {
			return null !== WP_Agent_Routine_Registry::find( $routine_id );
		}

		return false;
	}
}
