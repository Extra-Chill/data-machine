<?php
/**
 * Recurring Schedule Registry — the schedule-to-task binding.
 *
 * A "schedule" binds a recurring cadence to a task type (handler). Schedules
 * are a first-class concept, registered via the `datamachine_recurring_schedules`
 * filter independently of task handlers. A task is a handler (what runs); a
 * schedule is a binding (when it runs). One task can have zero or many
 * schedules.
 *
 * Registration shape:
 *
 *     add_filter( 'datamachine_recurring_schedules', function ( $schedules ) {
 *         $schedules['daily_memory_generation'] = array(
 *             'task_type'          => 'daily_memory_generation',
 *             'interval'           => 'daily',
 *             'enabled_setting'    => 'daily_memory_enabled',
 *             'default_enabled'    => false,
 *             'task_params'        => array( 'date' => gmdate( 'Y-m-d' ) ),
 *             'first_run_callback' => 'strtotime',
 *             'first_run_arg'      => 'tomorrow midnight',
 *             'label'              => 'Daily at midnight UTC',
 *             'per_agent'          => true, // Fan out one job per active agent.
 *             'network_only'       => false, // Main site owns one network-wide recurrence.
 *         );
 *         return $schedules;
 *     } );
 *
 * `first_run_callback` / `first_run_arg` (optional): anchor the first run of
 * an interval schedule. The callback is called with the arg and must return
 * a future Unix timestamp; a string arg without a callback is parsed with
 * `strtotime()`. Later runs repeat at `interval` from that anchor. The
 * anchor applies whenever the routine's chain is freshly scheduled (first
 * registration, re-enable, interval change); an unchanged schedule is never
 * re-anchored. Cron-expression schedules ignore it.
 *
 * `per_agent` (default false): When true, the recurring hook iterates
 * every registered agent and fires one TaskScheduler::schedule() call per
 * agent with that agent's identity in $context. Site-scoped schedules leave
 * it false and fire once per tick only when the task explicitly allows
 * system-scoped execution.
 *
 * @package DataMachine\Engine\Tasks
 * @since   0.71.0
 */

namespace DataMachine\Engine\Tasks;

defined( 'ABSPATH' ) || exit;

use DataMachine\Core\PluginSettings;

class RecurringScheduleRegistry {

	/**
	 * Cached schedule definitions.
	 *
	 * @var array<string, array>|null
	 */
	private static ?array $schedules = null;

	/**
	 * Load and cache schedules from the filter.
	 *
	 * @return void
	 */
	public static function load(): void {
		if ( null !== self::$schedules ) {
			return;
		}

		$registered = apply_filters( 'datamachine_recurring_schedules', array() );

		// Normalize each entry so downstream code can rely on the shape.
		self::$schedules = array();
		foreach ( $registered as $schedule_id => $def ) {
			if ( empty( $def['task_type'] ) ) {
				continue;
			}
			self::$schedules[ $schedule_id ] = array_merge(
				array(
					'schedule_id'        => $schedule_id,
					'task_type'          => $def['task_type'],
					'interval'           => 'daily',
					'cron_expression'    => null,
					'enabled_setting'    => null,
					'default_enabled'    => true,
					'task_params'        => array(),
					'first_run_callback' => null,
					'first_run_arg'      => null,
					'label'              => null,
					'per_agent'          => false,
					'network_only'       => false,
				),
				$def
			);
		}
	}

	/**
	 * Get all registered schedules.
	 *
	 * @return array<string, array>
	 */
	public static function all(): array {
		self::load();
		return self::$schedules;
	}

	/**
	 * Get a schedule by id.
	 *
	 * @param string $schedule_id Schedule id.
	 * @return array|null
	 */
	public static function get( string $schedule_id ): ?array {
		self::load();
		return self::$schedules[ $schedule_id ] ?? null;
	}

	/**
	 * Whether the current site owns a recurring schedule.
	 *
	 * A `network_only` schedule is owned by the network's main site only, so
	 * network-table maintenance runs once per network. Reconciliation treats
	 * an unowned schedule as inactive (subsite chains are unscheduled) and
	 * dispatch rejects stale subsite ticks. Single source for both
	 * (Extra-Chill/data-machine#3569).
	 *
	 * @param array<string, mixed> $schedule Normalized schedule definition.
	 */
	public static function isOwnedByCurrentSite( array $schedule ): bool {
		if ( empty( $schedule['network_only'] ) || ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return true;
		}

		return function_exists( 'is_main_site' ) && is_main_site();
	}

	/**
	 * Resolve the current enabled state for a schedule.
	 *
	 * @param array $schedule Normalized schedule definition.
	 * @return bool
	 */
	public static function isEnabled( array $schedule ): bool {
		if ( empty( $schedule['enabled_setting'] ) ) {
			return (bool) $schedule['default_enabled'];
		}
		return (bool) PluginSettings::get(
			$schedule['enabled_setting'],
			$schedule['default_enabled']
		);
	}

	/**
	 * Setting keys that switch registered schedules on or off.
	 *
	 * @return list<string>
	 */
	public static function enabledSettingKeys(): array {
		$keys = array_filter(
			array_column( self::all(), 'enabled_setting' ),
			static fn( $key ): bool => is_string( $key ) && '' !== $key
		);

		return array_values( array_unique( $keys ) );
	}

	/**
	 * The Action Scheduler hook that fires for this schedule.
	 *
	 * Hooks are schedule-scoped, not task-scoped. A task can have multiple
	 * recurring schedules with different params/cadences, so the hook must
	 * identify the schedule binding that fired.
	 *
	 * @param array $schedule Normalized schedule definition.
	 * @return string
	 */
	public static function hookFor( array $schedule ): string {
		$schedule_id = $schedule['schedule_id'] ?? '';
		return 'datamachine_recurring_' . self::sanitizeHookSuffix( (string) $schedule_id );
	}

	/**
	 * Normalize a schedule/task id for an Action Scheduler hook suffix.
	 *
	 * @param string $value Raw schedule or task identifier.
	 * @return string Hook-safe suffix.
	 */
	private static function sanitizeHookSuffix( string $value ): string {
		$value = strtolower( $value );
		$value = preg_replace( '/[^a-z0-9_\-]/', '_', $value );
		return trim( (string) $value, '_' );
	}

	/**
	 * Reset the cached registry (for testing).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$schedules = null;
	}
}
