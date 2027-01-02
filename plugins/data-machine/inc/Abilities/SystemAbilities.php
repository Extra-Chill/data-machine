<?php
/**
 * System Abilities
 *
 * WordPress 6.9 Abilities API primitives for system infrastructure operations.
 * Handles health checks, system task runs, and other system-level tasks.
 *
 * @package DataMachine\Abilities
 * @since   0.13.7
 */

namespace DataMachine\Abilities;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Agents\AgentIdentityResolver;

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\Bootstrap\DependencyChecker;
use DataMachine\Core\ActionScheduler\GroupRegistrar;
use DataMachine\Core\ActionScheduler\WorkerDispatchHealth;
use DataMachine\Engine\Scheduling\FlowRoutines;
use DataMachine\Engine\Tasks\RecurringRejectionTracker;
use DataMachine\Engine\Tasks\TaskScheduler;
use DataMachine\Engine\Tasks\TaskRegistry;
use DataMachine\Engine\AI\System\Tasks\Retention\RetentionCleanup;

defined( 'ABSPATH' ) || exit;

class SystemAbilities {


	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbilities();
		self::$registered = true;
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			$this->registerHealthCheckAbility();
			// registerGitHubIssueAbility moved to data-machine-code extension.
			$this->registerRunTaskAbility();
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	private function registerHealthCheckAbility(): void {
		wp_register_ability(
			'datamachine/system-health-check',
			array(
				'label'               => __( 'System Health Check', 'data-machine' ),
				'description'         => __( 'Unified health diagnostics for Data Machine and extensions', 'data-machine' ),
				'category'            => 'datamachine-system',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'types'   => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Check types to run. Use "all" for all default checks, or specific type IDs.',
						),
						'options' => array(
							'type'        => 'object',
							'description' => 'Type-specific options (scope, limit, url, etc.)',
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'   => array( 'type' => 'boolean' ),
						'results'   => array( 'type' => 'object' ),
						'summary'   => array( 'type' => 'string' ),
						'available' => array(
							'type'        => 'array',
							'description' => 'List of available check types',
						),
					),
				),
				'execute_callback'    => array( $this, 'executeHealthCheck' ),
				'permission_callback' => fn() => PermissionHelper::can_manage(),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
				),
			)
		);
	}

	/**
	 * Get registered health check providers.
	 *
	 * Extensions register via filter:
	 * add_filter( 'datamachine_system_health_checks', function( $checks ) {
	 *     $checks['events'] = array(
	 *         'label'    => 'Event Health',
	 *         'callback' => array( EventHealthAbilities::class, 'executeHealthCheck' ),
	 *         'default'  => true, // included in 'all'
	 *     );
	 *     return $checks;
	 * } );
	 *
	 * @return array Registered health checks
	 */
	private function getRegisteredChecks(): array {
		$checks = array(
			'system'    => array(
				'label'    => __( 'System Diagnostics', 'data-machine' ),
				'callback' => array( $this, 'runSystemDiagnostics' ),
				'default'  => true,
			),
			'scheduler' => array(
				'label'    => __( 'Scheduler Health', 'data-machine' ),
				'callback' => array( $this, 'runSchedulerDiagnostics' ),
				'default'  => true,
			),
			'worker'    => array(
				'label'    => __( 'Worker Heartbeat', 'data-machine' ),
				'callback' => array( WorkerDispatchHealth::class, 'healthCheck' ),
				'default'  => true,
			),
			'ownership' => array(
				'label'    => __( 'Agent Ownership', 'data-machine' ),
				'callback' => array( $this, 'runOwnershipDiagnostics' ),
				'default'  => true,
			),
			'retention' => array(
				'label'    => __( 'Retention Storage', 'data-machine' ),
				'callback' => array( RetentionCleanup::class, 'tableBloatHealth' ),
				'default'  => true,
			),
		);

		return apply_filters( 'datamachine_system_health_checks', $checks );
	}

	/**
	 * Execute unified health check.
	 *
	 * @param array $input Input with optional 'types' and 'options'
	 * @return array Health check results
	 */
	public function executeHealthCheck( array $input ): array {
		$requested_types = $input['types'] ?? array( 'all' );
		$options         = $input['options'] ?? array();
		$checks          = $this->getRegisteredChecks();
		$results         = array();

		if ( empty( $requested_types ) ) {
			$requested_types = array( 'all' );
		}

		$run_all = in_array( 'all', $requested_types, true );

		foreach ( $checks as $type_id => $check ) {
			$should_run = $run_all
				? ( $check['default'] ?? true )
				: in_array( $type_id, $requested_types, true );

			if ( ! $should_run ) {
				continue;
			}

			$check_options = $options[ $type_id ] ?? $options;

			try {
				$check_result = call_user_func( $check['callback'], $check_options );
			} catch ( \Throwable $throwable ) {
				$check_result = array(
					'success'     => false,
					'check_type'  => $type_id,
					'error'       => $throwable->getMessage(),
					'error_code'  => 'health_check_callback_exception',
					'status'      => 500,
					'diagnostics' => array(
						'exception' => get_class( $throwable ),
					),
				);
			}

			if ( is_wp_error( $check_result ) ) {
				$error_data   = $check_result->get_error_data();
				$check_result = array(
					'success'     => false,
					'check_type'  => $type_id,
					'error'       => $check_result->get_error_message(),
					'error_code'  => $check_result->get_error_code(),
					'status'      => is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 500,
					'diagnostics' => is_array( $error_data ) && isset( $error_data['diagnostics'] ) ? $error_data['diagnostics'] : array(),
					'error_data'  => $error_data,
				);
			}

			$results[ $type_id ] = array(
				'label'  => $check['label'],
				'result' => $check_result,
			);
		}

		return array(
			'success'   => true,
			'results'   => $results,
			'summary'   => $this->buildSummary( $results ),
			'available' => array_keys( $checks ),
		);
	}

	/**
	 * Run core system diagnostics.
	 *
	 * @param array $options Optional check options
	 * @return array System diagnostic results
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Shared diagnostic callback signature receives per-check options.
	private function runSystemDiagnostics( array $options = array() ): array {
		return array(
			'version'      => defined( 'DATAMACHINE_VERSION' ) ? DATAMACHINE_VERSION : 'unknown',
			'php_version'  => PHP_VERSION,
			'wp_version'   => get_bloginfo( 'version' ),
			'abilities'    => $this->listRegisteredAbilities(),
			'rest_status'  => $this->checkRestApi(),
			'capabilities' => DependencyChecker::report_all(),
		);
	}

	/**
	 * Run scheduler diagnostics for Data Machine's Action Scheduler work.
	 *
	 * Data Machine owns schedule definitions and job execution, but local/dev
	 * installs still need something outside WordPress to invoke WP-Cron or the
	 * Action Scheduler runner. This check makes that wake-up gap visible without
	 * trying to install host-level cron from inside the plugin.
	 *
	 * @param array $options Optional check options.
	 * @return array Scheduler diagnostic results.
	 */
	private function runSchedulerDiagnostics( array $options = array() ): array {
		$stale_threshold = max( 60, (int) ( $options['stale_threshold_seconds'] ?? 900 ) );
		$now             = time();
		$wp_cron_next    = wp_next_scheduled( 'action_scheduler_run_queue', array( 'WP Cron' ) );
		$wp_cron_overdue = is_int( $wp_cron_next ) ? max( 0, $now - $wp_cron_next ) : null;
		$pending         = $this->getActionSchedulerGroupStats( 'pending' );
		$complete        = $this->getActionSchedulerGroupStats( 'complete' );
		$due             = $this->getActionSchedulerGroupStats( 'pending', true );
		$routines        = $this->getActionSchedulerHookStats( \AgentsAPI\AI\Routines\WP_Agent_Routine_Action_Scheduler_Bridge::SCHEDULED_HOOK, \AgentsAPI\AI\Routines\WP_Agent_Routine_Action_Scheduler_Bridge::GROUP );
		// Coverage is diagnostic data, not a failure of the health check itself.
		$can_reconcile          = function_exists( 'as_get_scheduled_actions' ) && FlowRoutines::available();
		$flow_coverage          = $can_reconcile
			? FlowRoutines::reconcile()
			: array(
				'success' => $can_reconcile,
				'covered' => 0,
				'missing' => 0,
				'removed' => 0,
				'errors'  => array( '_scheduler' => 'Coverage audit not run.' ),
			);
		$missing_flow_schedules = (int) ( $flow_coverage['missing'] ?? 0 );
		$coverage_failed        = empty( $flow_coverage['success'] );
		$coverage_errors        = count( (array) ( $flow_coverage['errors'] ?? array() ) );

		// Recurring bindings rejected by TaskScheduler::schedule() on every
		// tick are a silent, permanent failure: the task never runs and the
		// only signal is N identical error rows. RecurringRejectionTracker
		// correlates those rejections per schedule_id; a degraded schedule
		// here is the worst scheduler state, so it outranks 'stale'.
		$rejected_schedules = RecurringRejectionTracker::degraded();

		$status = 'ok';
		if ( ! DependencyChecker::has( DependencyChecker::CHECK_ACTION_SCHEDULER ) ) {
			$status = 'unavailable';
		} elseif ( ! empty( $rejected_schedules ) ) {
			$status = 'failing';
		} elseif ( $coverage_failed ) {
			$status = 'failing';
		} elseif ( $missing_flow_schedules > 0 || $coverage_errors > 0 ) {
			$status = 'failing';
		} elseif ( $due['count'] > 0 || ( null !== $wp_cron_overdue && $wp_cron_overdue > $stale_threshold ) ) {
			$status = 'stale';
		}

		$failing_message = $coverage_failed ? __( 'flow routine coverage audit failed', 'data-machine' ) : ( $missing_flow_schedules > 0 ? sprintf(
			/* translators: %d: number of enabled recurring flows missing scheduler coverage. */
			_n(
				'%d enabled recurring flow is missing routine schedule coverage',
				'%d enabled recurring flows are missing routine schedule coverage',
				$missing_flow_schedules,
				'data-machine'
			),
			$missing_flow_schedules
		) : ( $coverage_errors > 0 ? sprintf(
			/* translators: %d: number of routine reconciliation errors. */
			_n(
				'%d recurring flow schedule reconciliation error',
				'%d recurring flow schedule reconciliation errors',
				$coverage_errors,
				'data-machine'
			),
			$coverage_errors
		) : sprintf(
			/* translators: %d: number of recurring schedules rejected on every tick. */
			_n(
				'%d recurring schedule rejected on every tick and never running',
				'%d recurring schedules rejected on every tick and never running',
				count( $rejected_schedules ),
				'data-machine'
			),
			count( $rejected_schedules )
		) ) );

		$messages = array(
			'unavailable' => __( 'Action Scheduler is unavailable', 'data-machine' ),
			'ok'          => __( 'scheduler current', 'data-machine' ),
			'failing'     => $failing_message,
			'stale'       => __( 'scheduler has overdue work; invoke WordPress cron, run wp datamachine drain, or run a specific task with wp datamachine system run <task_type> --wait', 'data-machine' ),
		);

		$message = $messages[ $status ];

		// Compact, render-friendly view of each persistently-rejected binding.
		$rejected_report = array();
		foreach ( $rejected_schedules as $schedule_id => $entry ) {
			$rejected_report[] = array(
				'schedule_id'        => $schedule_id,
				'task_type'          => $entry['task_type'] ?? '',
				'consecutive_count'  => (int) ( $entry['count'] ?? 0 ),
				'reason'             => $entry['reason'] ?? '',
				'first_rejected_gmt' => $entry['first_rejected_gmt'] ?? null,
				'last_rejected_gmt'  => $entry['last_rejected_gmt'] ?? null,
			);
		}

		return array(
			'status'                  => $status,
			'message'                 => $message,
			'stale_threshold_seconds' => $stale_threshold,
			'rejected_schedules'      => $rejected_report,
			'action_scheduler'        => array(
				'available'        => DependencyChecker::has( DependencyChecker::CHECK_ACTION_SCHEDULER ),
				'class_loaded'     => class_exists( '\\ActionScheduler' ),
				'is_initialized'   => class_exists( '\\ActionScheduler' ) ? \ActionScheduler::is_initialized() : null,
				'group'            => GroupRegistrar::GROUP,
				'pending_count'    => $pending['count'],
				'due_count'        => $due['count'],
				'oldest_due_gmt'   => $due['oldest_gmt'],
				'next_pending_gmt' => $pending['oldest_gmt'],
				'last_attempt_gmt' => $complete['last_attempt_gmt'],
				'table_sizes'      => function_exists( 'as_get_scheduled_actions' ) && class_exists( '\\ActionScheduler' )
					? \DataMachine\Engine\AI\System\Tasks\Retention\RetentionCleanup::actionSchedulerTableSizes()
					: null,
			),
			'wp_cron'                 => array(
				'action_scheduler_run_queue_next_gmt' => is_int( $wp_cron_next ) ? gmdate( 'Y-m-d H:i:s', $wp_cron_next ) : null,
				'action_scheduler_run_queue_overdue_seconds' => $wp_cron_overdue,
			),
			'routines'                => array(
				'next_pending_gmt' => $routines['pending']['oldest_gmt'],
				'last_attempt_gmt' => $routines['complete']['last_attempt_gmt'],
			),
			'flow_schedule_coverage'  => $flow_coverage,
			'recommendation'          => match ( $status ) {
				'failing' => $coverage_failed
					? __( 'Run wp datamachine flows reconcile-schedules --format=json to inspect the coverage query failure before applying repairs.', 'data-machine' )
					: ( $missing_flow_schedules > 0
					? __( 'Run wp datamachine flows reconcile-schedules to inspect missing coverage, then rerun with --apply.', 'data-machine' )
					: ( $coverage_errors > 0
						? __( 'Inspect reconciliation errors with wp datamachine flows reconcile-schedules --format=json and correct each flow schedule before applying repairs.', 'data-machine' )
						: __( 'One or more recurring schedules are rejected on every tick and never run. Inspect them with wp datamachine logs (filter error_code recurring_schedule_persistently_rejected) and fix the binding or its prerequisites (agent ownership, task registration, ability availability).', 'data-machine' ) ) ),
				'stale'   => __( 'For local or low-traffic installs, schedule an external wake-up such as wp cron event run --due-now. To remediate only daily memory for an affected agent, run wp datamachine system run daily_memory_generation --param=agent_slug=<slug> --wait; for all overdue work, run wp datamachine drain.', 'data-machine' ),
				default   => null,
			},
		);
	}

	/**
	 * Report pipelines and flows that have no owning agent assigned.
	 *
	 * @param array $options Optional check options.
	 * @return array Ownership diagnostic results.
	 */
	private function runOwnershipDiagnostics( array $options = array() ): array {
		unset( $options );

		$pipeline_count = ( new Pipelines() )->count_by_agent_id( null );
		$flow_count     = ( new Flows() )->count_by_agent_id( null );
		$status         = ( $pipeline_count > 0 || $flow_count > 0 ) ? 'warning' : 'ok';

		return array(
			'status'            => $status,
			'message'           => 'ok' === $status
				? __( 'all pipelines and flows have agent ownership', 'data-machine' )
				: __( 'unowned pipelines or flows can run outside the agent ownership envelope', 'data-machine' ),
			'unowned_pipelines' => $pipeline_count,
			'unowned_flows'     => $flow_count,
			'recommendation'    => 'warning' === $status
				? __( 'Inspect with wp datamachine pipelines orphans and wp datamachine flows orphans, then reassign with --where-null.', 'data-machine' )
				: null,
		);
	}

	/**
	 * Get Action Scheduler aggregate stats for Data Machine's group.
	 *
	 * @param string $status   Action Scheduler status.
	 * @param bool   $due_only Whether to count only actions due now.
	 * @return array{count:int,oldest_gmt:?string,newest_gmt:?string,last_attempt_gmt:?string}
	 */
	private function getActionSchedulerGroupStats( string $status, bool $due_only = false ): array {
		return $this->queryActionSchedulerStats(
			array(
				'group'    => GroupRegistrar::GROUP,
				'status'   => $status,
				'due_only' => $due_only,
			)
		);
	}

	/**
	 * Get pending and complete stats for an Action Scheduler hook.
	 *
	 * @param string $hook  Action Scheduler hook.
	 * @param string $group Action Scheduler group.
	 * @return array{pending:array,complete:array}
	 */
	private function getActionSchedulerHookStats( string $hook, string $group = GroupRegistrar::GROUP ): array {
		return array(
			'pending'  => $this->queryActionSchedulerStats(
				array(
					'group'  => $group,
					'hook'   => $hook,
					'status' => 'pending',
				)
			),
			'complete' => $this->queryActionSchedulerStats(
				array(
					'group'  => $group,
					'hook'   => $hook,
					'status' => 'complete',
				)
			),
		);
	}

	/**
	 * Query Action Scheduler tables for aggregate stats.
	 *
	 * @param array $args Query args.
	 * @return array{count:int,oldest_gmt:?string,newest_gmt:?string,last_attempt_gmt:?string}
	 */
	private function queryActionSchedulerStats( array $args ): array {
		global $wpdb;

		$default = array(
			'count'            => 0,
			'oldest_gmt'       => null,
			'newest_gmt'       => null,
			'last_attempt_gmt' => null,
		);

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$groups_table  = $wpdb->prefix . 'actionscheduler_groups';
		$status        = (string) ( $args['status'] ?? 'pending' );
		$group         = (string) ( $args['group'] ?? '' );
		$hook          = (string) ( $args['hook'] ?? '' );
		$due_date      = ! empty( $args['due_only'] ) ? gmdate( 'Y-m-d H:i:s' ) : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Scheduler diagnostics require current aggregate state.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS count, MIN(a.scheduled_date_gmt) AS oldest_gmt, MAX(a.scheduled_date_gmt) AS newest_gmt, MAX(a.last_attempt_gmt) AS last_attempt_gmt FROM %i a INNER JOIN %i g ON g.group_id = a.group_id WHERE a.status = %s AND ( %s = \'\' OR g.slug = %s ) AND ( %s = \'\' OR a.hook = %s ) AND ( %s = \'\' OR a.scheduled_date_gmt <= %s )',
				$actions_table,
				$groups_table,
				$status,
				$group,
				$group,
				$hook,
				$hook,
				$due_date,
				$due_date
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return $default;
		}

		return array(
			'count'            => (int) ( $row['count'] ?? 0 ),
			'oldest_gmt'       => $this->normalizeNullableDate( $row['oldest_gmt'] ?? null ),
			'newest_gmt'       => $this->normalizeNullableDate( $row['newest_gmt'] ?? null ),
			'last_attempt_gmt' => $this->normalizeNullableDate( $row['last_attempt_gmt'] ?? null ),
		);
	}

	/**
	 * Normalize empty Action Scheduler date values.
	 *
	 * @param mixed $value Date value from the DB.
	 * @return string|null Normalized date, or null when unset.
	 */
	private function normalizeNullableDate( mixed $value ): ?string {
		if ( ! is_string( $value ) || '' === $value || '0000-00-00 00:00:00' === $value ) {
			return null;
		}

		return $value;
	}

	/**
	 * List all datamachine abilities.
	 *
	 * @return array List of ability IDs
	 */
	private function listRegisteredAbilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}

		$all = wp_get_abilities();

		return array_values(
			array_filter(
				array_keys( $all ),
				fn( $id ) => str_starts_with( $id, 'datamachine' )
			)
		);
	}

	/**
	 * Check REST API status.
	 *
	 * @return array REST API status info
	 */
	private function checkRestApi(): array {
		$server     = rest_get_server();
		$namespaces = $server->get_namespaces();

		return array(
			'namespace_registered' => in_array( 'datamachine/v1', $namespaces, true ),
		);
	}

	/**
	 * Build summary message from results.
	 *
	 * @param array $results Health check results
	 * @return string Summary message
	 */
	private function buildSummary( array $results ): string {
		$parts = array();

		foreach ( $results as $type_id => $data ) {
			$result = $data['result'] ?? array();

			if ( isset( $result['error'] ) ) {
				$parts[] = $data['label'] . ': error';
				continue;
			}

			if ( isset( $result['message'] ) ) {
				$parts[] = $data['label'] . ': ' . $result['message'];
			} else {
				$parts[] = $data['label'] . ': completed';
			}
		}

		return implode( '; ', $parts );
	}

	// registerGitHubIssueAbility() moved to data-machine-code extension.

	/**
	 * Register the run-task ability.
	 *
	 * Generic ability for manually triggering any registered system task
	 * that supports manual execution (supports_run: true in task meta).
	 *
	 * @since 0.42.0
	 */
	private function registerRunTaskAbility(): void {
		wp_register_ability(
			'datamachine/run-task',
			array(
				'label'               => __( 'Run System Task', 'data-machine' ),
				'description'         => __( 'Manually trigger a registered system task for immediate execution.', 'data-machine' ),
				'category'            => 'datamachine-system',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'task_type'   => array(
							'type'        => 'string',
							'description' => 'Registered task type identifier (e.g. alt_text_generation, daily_memory_generation).',
						),
						'task_params' => array(
							'type'        => 'object',
							'description' => 'Structured task parameters passed through to the scheduled SystemTask.',
						),
					),
					'required'   => array( 'task_type' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'   => array( 'type' => 'boolean' ),
						'task_type' => array( 'type' => 'string' ),
						'job_id'    => array( 'anyOf' => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ) ),
						'message'   => array( 'type' => 'string' ),
						'error'     => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'runTask' ),
				'permission_callback' => fn() => PermissionHelper::can_manage(),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
				),
			)
		);
	}

	/**
	 * Execute the run-task ability.
	 *
	 * @param array $input { task_type: string, task_params?: array }
	 * @return array Result with success, job_id, message.
	 * @since 0.42.0
	 */
	public static function runTask( array $input ): array|\WP_Error {
		$task_type   = $input['task_type'] ?? '';
		$task_params = is_array( $input['task_params'] ?? null ) ? $input['task_params'] : array();

		if ( empty( $task_type ) ) {
			return new \WP_Error( 'task_type_required', 'task_type is required. Specify which task to run.', array( 'status' => 400 ) );
		}

		if ( ! TaskRegistry::isRegistered( $task_type ) ) {
			return new \WP_Error( 'task_type_not_found', "Unknown task type: {$task_type}", array( 'status' => 404 ) );
		}

		$registry = TaskRegistry::getRegistry();
		$meta     = $registry[ $task_type ] ?? array();

		if ( empty( $meta['supports_run'] ) ) {
			return new \WP_Error( 'task_manual_run_unsupported', "Task '{$task_type}' does not support manual execution.", array( 'status' => 422 ) );
		}

		// Checked on the raw params, before the agent keys move to the scheduler context.
		$identity_allowed = self::authorizeRunTaskIdentity( $task_params );
		if ( is_wp_error( $identity_allowed ) ) {
			return $identity_allowed;
		}

		$task_context = self::extractRunTaskContext( $task_params );

		$validation = self::validateRunTaskParams( $task_type, $meta, $task_params );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		$task_params = $validation['task_params'];

		$job_id = TaskScheduler::schedule(
			$task_type,
			array_merge(
				$task_params,
				array(
					'source'       => 'admin_run_now',
					'triggered_by' => get_current_user_id(),
				)
			),
			$task_context
		);

		if ( ! $job_id ) {
			$scheduler_error = TaskScheduler::getLastScheduleError();
			if ( is_array( $scheduler_error ) && ! empty( $scheduler_error['message'] ) ) {
				return new \WP_Error(
					'task_schedule_failed',
					$scheduler_error['error'],
					array(
						'status'  => 500,
						'message' => $scheduler_error['message'],
					)
				);
			}

			return new \WP_Error(
				'task_schedule_failed',
				'Failed to schedule task.',
				array(
					'status'  => 500,
					'message' => 'TaskScheduler returned false — check logs for details.',
				)
			);
		}

		$label = $meta['label'] ?? $task_type;

		return array(
			'success'   => true,
			'task_type' => $task_type,
			'job_id'    => $job_id,
			'message'   => "{$label} scheduled (Job #{$job_id}).",
		);
	}

	/**
	 * Verify the caller may run a task as the agents and users its params name.
	 *
	 * The scheduled job runs as the requested agent's owner, and task bodies read
	 * agent and user IDs from their params, including the nested `context`.
	 * Callers that administer agents, WP-CLI and queue runs may name anyone.
	 *
	 * @param array $params Raw task params.
	 * @return true|\WP_Error
	 */
	private static function authorizeRunTaskIdentity( array $params ): bool|\WP_Error {
		if ( PermissionHelper::can_administer_agents() ) {
			return true;
		}

		$denied    = new \WP_Error(
			'task_identity_forbidden',
			'You do not have permission to run tasks as the requested agent or user.',
			array( 'status' => 403 )
		);
		$sources   = array( $params, is_array( $params['context'] ?? null ) ? $params['context'] : array() );
		$allowed   = array( PermissionHelper::acting_user_id() );
		$is_unset  = static fn( $value ): bool => null === $value || '' === $value || 0 === $value || '0' === $value;
		$resolver  = new AgentIdentityResolver();
		$is_scalar = static fn( $value ): bool => is_int( $value ) || is_string( $value );

		foreach ( $sources as $source ) {
			foreach ( array( 'agent', 'agent_id', 'agent_slug' ) as $key ) {
				$value = $source[ $key ] ?? null;
				if ( $is_unset( $value ) ) {
					continue;
				}
				if ( ! $is_scalar( $value ) ) {
					return $denied;
				}

				$by_id = 'agent_id' === $key || ( 'agent' === $key && is_numeric( $value ) );
				try {
					$identity = $resolver->resolve_agent_identity( $by_id ? array( 'agent_id' => (int) $value ) : array( 'agent_slug' => (string) $value ) );
				} catch ( \InvalidArgumentException $e ) {
					return $denied;
				}

				if ( ! PermissionHelper::can_access_agent( $identity->agent_id, 'operator' ) ) {
					return $denied;
				}
				$allowed[] = $identity->owner_id;
			}
		}

		foreach ( $sources as $source ) {
			$user_id = $source['user_id'] ?? null;
			if ( $is_unset( $user_id ) ) {
				continue;
			}
			if ( ! $is_scalar( $user_id ) || ! in_array( (int) $user_id, $allowed, true ) ) {
				return $denied;
			}
		}

		return true;
	}

	/**
	 * Extract scheduler context from manual run params.
	 *
	 * @param array $params Task params passed by reference.
	 * @return array Scheduler context.
	 */
	private static function extractRunTaskContext( array &$params ): array {
		$context = array();
		if ( array_key_exists( 'agent', $params ) ) {
			$agent = $params['agent'];
			unset( $params['agent'] );

			if ( is_int( $agent ) || ( is_string( $agent ) && is_numeric( $agent ) ) ) {
				$context['agent_id'] = (int) $agent;
			} elseif ( null !== $agent && '' !== trim( (string) $agent ) ) {
				$context['agent_slug'] = (string) $agent;
			}
		}

		foreach ( array( 'agent_id', 'agent_slug' ) as $key ) {
			if ( array_key_exists( $key, $params ) ) {
				$context[ $key ] = $params[ $key ];
				unset( $params[ $key ] );
			}
		}

		return $context;
	}

	/**
	 * Validate manual run params against task-declared safety metadata.
	 *
	 * The schema is intentionally small: task authors may declare accepted,
	 * required, and scope param names without dragging JSON Schema into the
	 * SystemTask contract.
	 *
	 * @param string $task_type Task type identifier.
	 * @param array  $meta      Normalized task registry metadata.
	 * @param array  $params    Proposed task params.
	 * @return array{success:true,task_params:array}|\WP_Error
	 */
	private static function validateRunTaskParams( string $task_type, array $meta, array $params ): array|\WP_Error {
		$schema          = is_array( $meta['params_schema'] ?? null ) ? $meta['params_schema'] : array();
		$accepted_params = self::stringList( $schema['accepted'] ?? array() );
		$required_params = self::stringList( $schema['required'] ?? array() );
		$scope_params    = self::stringList( $schema['scope'] ?? array() );

		$core_params = array( 'dry_run', 'apply', 'mode' );
		if ( ! empty( $accepted_params ) ) {
			$allowed = array_unique( array_merge( $accepted_params, $required_params, $scope_params, $core_params ) );
			$unknown = array_diff( array_keys( $params ), $allowed );
			if ( ! empty( $unknown ) ) {
				return new \WP_Error(
					'task_params_unknown',
					sprintf( "Task '%s' does not accept param(s): %s", $task_type, implode( ', ', $unknown ) ),
					array(
						'status'  => 400,
						'message' => 'Remove unsupported task params or update the task params_schema.',
					)
				);
			}
		}

		$missing = array();
		foreach ( $required_params as $required_param ) {
			if ( ! self::hasNonEmptyParam( $params, $required_param ) ) {
				$missing[] = $required_param;
			}
		}
		if ( ! empty( $missing ) ) {
			return new \WP_Error(
				'task_params_missing',
				sprintf( "Task '%s' is missing required param(s): %s", $task_type, implode( ', ', $missing ) ),
				array(
					'status'  => 400,
					'message' => 'Provide the required task params and retry.',
				)
			);
		}

		if ( ! empty( $meta['requires_scope'] ) ) {
			$scope_candidates = ! empty( $scope_params ) ? $scope_params : $required_params;
			if ( empty( $scope_candidates ) ) {
				return new \WP_Error(
					'task_scope_schema_missing',
					sprintf( "Task '%s' declares requires_scope but no scope params_schema entries.", $task_type ),
					array(
						'status'  => 500,
						'message' => 'Declare params_schema.scope for tasks that require scope.',
					)
				);
			}

			$has_scope = false;
			foreach ( $scope_candidates as $scope_param ) {
				if ( self::hasNonEmptyParam( $params, $scope_param ) ) {
					$has_scope = true;
					break;
				}
			}
			if ( ! $has_scope ) {
				return new \WP_Error(
					'task_scope_required',
					sprintf( "Task '%s' requires an explicit scope param: %s", $task_type, implode( ', ', $scope_candidates ) ),
					array(
						'status'  => 400,
						'message' => 'Provide a scope param before scheduling this task.',
					)
				);
			}
		}

		if ( ! empty( $meta['mutates'] ) && ! empty( $meta['supports_dry_run'] ) && empty( $params['apply'] ) && ! array_key_exists( 'dry_run', $params ) ) {
			$params['dry_run'] = true;
		}

		return array(
			'success'     => true,
			'task_params' => $params,
		);
	}

	/**
	 * Normalize a list of string param names.
	 *
	 * @param mixed $value Raw value.
	 * @return array<int, string>
	 */
	private static function stringList( mixed $value ): array {
		if ( is_string( $value ) ) {
			$value = array( $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'strval', $value ), static fn( string $item ): bool => '' !== $item ) );
	}

	/**
	 * Whether a param exists with a non-empty value.
	 *
	 * @param array  $params Params array.
	 * @param string $key    Param key.
	 * @return bool
	 */
	private static function hasNonEmptyParam( array $params, string $key ): bool {
		return array_key_exists( $key, $params ) && null !== $params[ $key ] && '' !== $params[ $key ];
	}
}
