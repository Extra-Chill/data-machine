<?php
/**
 * Optional Action Scheduler bridge for `cron`-triggered workflows.
 *
 * agents-api does not require Action Scheduler. Consumers that want
 * scheduled workflow runs can either:
 *
 *   - Install Action Scheduler themselves (it ships with WooCommerce, can
 *     be installed standalone via composer) — this bridge will detect the
 *     `as_*` functions and use them.
 *   - Skip cron entirely and rely on `on_demand` / `wp_action` triggers.
 *   - Wire their own scheduler — the bridge fires
 *     `wp_agent_workflow_schedule_requested` so a custom scheduler can
 *     pick up the same trigger declaration.
 *
 * The bridge is a thin static helper, not a hard dependency. Calling
 * `is_available()` first is the polite check; `register()` no-ops cleanly
 * if AS isn't loaded.
 *
 * @package AgentsAPI
 * @since   0.103.0
 */

namespace AgentsAPI\AI\Workflows;

defined( 'ABSPATH' ) || exit;

final class WP_Agent_Workflow_Action_Scheduler_Bridge {

	/** @since 0.103.0 */
	public const SCHEDULED_HOOK = 'wp_agent_workflow_run_scheduled';

	/** @since 0.103.0 */
	public const GROUP = 'agents-api';

	/**
	 * Non-autoloaded option holding what the bridge last scheduled per
	 * workflow: `workflow_id => ['signature' => string, 'action_id' => int]`.
	 */
	private const SCHEDULES_OPTION = 'agents_workflow_schedules';

	public static function is_available(): bool {
		return function_exists( 'as_schedule_recurring_action' )
			&& function_exists( 'as_schedule_cron_action' )
			&& function_exists( 'as_unschedule_all_actions' );
	}

	/**
	 * Register every `cron` trigger on the spec with Action Scheduler.
	 *
	 * Idempotent: the bridge persists a signature of the declared cron
	 * triggers alongside the scheduled action id. When the stored signature
	 * matches and a pending action still exists, the call is a no-op, so the
	 * existing action (and its next run time) is left untouched — safe to
	 * call on every request. Only a changed signature or a missing action
	 * unschedules and reschedules; when an action already exists its next
	 * run time is kept as the new start. A spec with no cron triggers
	 * cancels a schedule this bridge previously recorded for it.
	 *
	 * Cron triggers may use either `interval` (seconds, recurring) or
	 * `expression` (cron string). Mixed usage in a single trigger entry
	 * was rejected by the validator.
	 *
	 * @since 0.103.0
	 *
	 * @param WP_Agent_Workflow_Spec $spec
	 * @return int Number of schedules registered (or kept in place).
	 */
	public static function register( WP_Agent_Workflow_Spec $spec ): int {
		$schedules = array();
		foreach ( $spec->get_triggers() as $trigger ) {
			if ( 'cron' !== ( $trigger['type'] ?? '' ) ) {
				continue;
			}

			/**
			 * Fires whenever the bridge would schedule a cron trigger,
			 * regardless of whether Action Scheduler is loaded. Custom
			 * schedulers can hook this to take over.
			 *
			 * @since 0.103.0
			 *
			 * @param WP_Agent_Workflow_Spec $spec
			 * @param array<mixed>                  $trigger
			 */
			do_action( 'wp_agent_workflow_schedule_requested', $spec, $trigger );

			if ( ! empty( $trigger['expression'] ) && is_scalar( $trigger['expression'] ) ) {
				$schedules[] = array( 'expression' => (string) $trigger['expression'] );
			} elseif ( ! empty( $trigger['interval'] ) && is_numeric( $trigger['interval'] ) ) {
				$schedules[] = array( 'interval' => (int) $trigger['interval'] );
			}
		}

		if ( ! self::is_available() ) {
			return 0;
		}

		$workflow_id = $spec->get_id();
		$args        = array( 'workflow_id' => $workflow_id );
		$record      = self::schedule_record( $workflow_id );

		if ( empty( $schedules ) ) {
			if ( null !== $record ) {
				self::unregister( $workflow_id );
			}
			return 0;
		}

		$parts = array();
		foreach ( $schedules as $schedule ) {
			$parts[] = isset( $schedule['expression'] ) ? 'cron:' . $schedule['expression'] : 'interval:' . $schedule['interval'];
		}
		$signature = implode( '|', $parts );
		$next      = function_exists( 'as_next_scheduled_action' )
			? as_next_scheduled_action( self::SCHEDULED_HOOK, $args, self::GROUP )
			: false;

		if ( null !== $record && $record['signature'] === $signature && false !== $next ) {
			return count( $schedules );
		}

		// Keep the existing next run time when an action is already queued.
		$start = is_int( $next ) ? max( $next, time() ) : time();

		as_unschedule_all_actions( self::SCHEDULED_HOOK, $args, self::GROUP );

		$count     = 0;
		$action_id = 0;
		foreach ( $schedules as $schedule ) {
			if ( isset( $schedule['expression'] ) ) {
				$scheduled = as_schedule_cron_action(
					$start,
					$schedule['expression'],
					self::SCHEDULED_HOOK,
					$args,
					self::GROUP
				);
			} else {
				$scheduled = as_schedule_recurring_action(
					$start,
					$schedule['interval'],
					self::SCHEDULED_HOOK,
					$args,
					self::GROUP
				);
			}

			if ( ! empty( $scheduled ) ) {
				++$count;
				if ( 0 === $action_id ) {
					$action_id = (int) $scheduled;
				}
			}
		}

		if ( $action_id > 0 ) {
			self::record_schedule( $workflow_id, $signature, $action_id );
		} else {
			self::forget_schedule( $workflow_id );
		}

		return $count;
	}

	/**
	 * Re-sync the AS schedule for a durable workflow spec.
	 *
	 * Unconditionally unschedules every existing AS action keyed on this
	 * workflow id, then registers the cron triggers declared on the new
	 * spec. Distinct from {@see register()} because it tears down stale
	 * schedules even when the new spec has no cron triggers — the case
	 * an update that switches from `cron` to `on_demand` would otherwise
	 * leak. This is the method durable-store lifecycle subscribers want.
	 *
	 * @since 0.108.0
	 *
	 * @return int Number of schedules registered (zero if the new spec
	 *             has no cron triggers; the unschedule step still ran).
	 */
	public static function sync( WP_Agent_Workflow_Spec $spec ): int {
		self::unregister( $spec->get_id() );
		return self::register( $spec );
	}

	/**
	 * Cancel every scheduled action this bridge owns for the given
	 * workflow id. Useful on workflow deletion or version bump.
	 *
	 * @since 0.103.0
	 */
	public static function unregister( string $workflow_id ): void {
		if ( ! self::is_available() ) {
			return;
		}
		as_unschedule_all_actions(
			self::SCHEDULED_HOOK,
			array( 'workflow_id' => $workflow_id ),
			self::GROUP
		);
		self::forget_schedule( $workflow_id );
	}

	/**
	 * The stored schedule record for a workflow, or null when none exists.
	 *
	 * @return array{signature:string, action_id:int}|null
	 */
	private static function schedule_record( string $workflow_id ): ?array {
		$record = self::schedules_map()[ $workflow_id ] ?? null;
		if ( ! is_array( $record ) ) {
			return null;
		}

		$signature = is_string( $record['signature'] ?? null ) ? $record['signature'] : '';
		$action_id = is_numeric( $record['action_id'] ?? null ) ? (int) $record['action_id'] : 0;
		if ( '' === $signature || $action_id <= 0 ) {
			return null;
		}

		return array(
			'signature' => $signature,
			'action_id' => $action_id,
		);
	}

	private static function record_schedule( string $workflow_id, string $signature, int $action_id ): void {
		if ( ! self::has_option_layer() ) {
			return;
		}
		$map                 = self::schedules_map();
		$map[ $workflow_id ] = array(
			'signature' => $signature,
			'action_id' => $action_id,
		);
		update_option( self::SCHEDULES_OPTION, $map, false );
	}

	private static function forget_schedule( string $workflow_id ): void {
		if ( ! self::has_option_layer() ) {
			return;
		}
		$map = self::schedules_map();
		if ( ! array_key_exists( $workflow_id, $map ) ) {
			return;
		}
		unset( $map[ $workflow_id ] );
		update_option( self::SCHEDULES_OPTION, $map, false );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function schedules_map(): array {
		if ( ! self::has_option_layer() ) {
			return array();
		}
		$value = get_option( self::SCHEDULES_OPTION, array() );
		/** @var array<string, mixed> $map Row shape is written by record_schedule(); anything else is treated as an empty map. */
		$map = is_array( $value ) ? $value : array();
		return $map;
	}

	private static function has_option_layer(): bool {
		return function_exists( 'get_option' ) && function_exists( 'update_option' );
	}
}
