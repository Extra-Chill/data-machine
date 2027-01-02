<?php
/**
 * Read-only job and scheduler diagnostics for site operators.
 *
 * @package DataMachine\Abilities\Job
 */

namespace DataMachine\Abilities\Job;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Jobs\JobLiveness;
use DataMachine\Core\Jobs\JobReaper;
use DataMachine\Core\Jobs\SchedulerEvidence;

defined( 'ABSPATH' ) || exit;

class JobDiagnosticsAbility {

	public function __construct() {
		AbilityRegistration::on_abilities_api_init(
			function () {
				wp_register_ability(
					'datamachine/job-diagnostics',
					array(
						'label'               => __( 'Job Diagnostics', 'data-machine' ),
						'description'         => __( 'Inspect active job liveness, the latest scheduler action for a job, or recent reaper runs.', 'data-machine' ),
						'category'            => 'datamachine-jobs',
						'input_schema'        => array(
							'type'       => 'object',
							'properties' => array(
								'mode'            => array(
									'type' => 'string',
									'enum' => array( 'liveness', 'scheduler', 'reaper' ),
								),
								'flow_id'         => array( 'type' => 'integer' ),
								'job_id'          => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'limit'           => array( 'type' => 'integer' ),
								'overdue_minutes' => array( 'type' => 'integer' ),
							),
						),
						'output_schema'       => array( 'type' => 'object' ),
						'execute_callback'    => array( $this, 'execute' ),
						'permission_callback' => array( $this, 'checkPermission' ),
						'meta'                => array(
							'show_in_rest'         => true,
							'datamachine_internal' => true,
							'annotations'          => array( 'readonly' => true ),
						),
					)
				);
			}
		);
	}

	/** Reports contain site-wide scheduler state. */
	public function checkPermission(): bool {
		// The bootstrap can define WP_CLI as false outside the CLI runtime.
		// @phpstan-ignore-next-line
		$is_cli = defined( 'WP_CLI' ) && (bool) constant( 'WP_CLI' );
		return ! PermissionHelper::in_agent_context()
			&& PermissionHelper::can( 'manage_flows' )
			&& ( $is_cli || current_user_can( 'manage_options' ) );
	}

	/** @return array|\WP_Error Diagnostic result or a query failure. */
	public function execute( array $input ): array|\WP_Error {
		return match ( $input['mode'] ?? 'liveness' ) {
			'reaper'    => array(
				'success' => true,
				'report'  => JobReaper::statusReport( max( 1, min( 96, (int) ( $input['limit'] ?? 10 ) ) ) ),
			),
			'scheduler' => $this->schedulerStatus( (int) ( $input['job_id'] ?? 0 ) ),
			default     => $this->liveness( $input ),
		};
	}

	private function liveness( array $input ): array|\WP_Error {
		global $wpdb;

		$flow_id         = (int) ( $input['flow_id'] ?? 0 );
		$limit           = max( 1, min( 500, (int) ( $input['limit'] ?? 50 ) ) );
		$overdue_minutes = max( 1, (int) ( $input['overdue_minutes'] ?? 120 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Operational diagnostics require fresh rows.
		$jobs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT job_id, flow_id, pipeline_id, agent_id, status, created_at, completed_at, engine_data
				FROM %i
				WHERE status IN ('processing', 'pending')
				AND ( %d = 0 OR flow_id = %d )
				ORDER BY created_at ASC
				LIMIT %d",
				$wpdb->prefix . 'datamachine_jobs',
				$flow_id,
				$flow_id,
				$limit
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'job_query_failed', __( 'Unable to query active jobs.', 'data-machine' ), array( 'status' => 500 ) );
		}

		$items                                = array();
		$summary                              = array_fill_keys(
			array(
				JobLiveness::ACTIVE_PROCESSING,
				JobLiveness::QUEUED_NEXT_STEP,
				JobLiveness::WAITING_CHILDREN,
				JobLiveness::SCHEDULER_STARVED,
				JobLiveness::STALE_IN_PROGRESS,
				JobLiveness::NO_SCHEDULER_PATH,
				JobLiveness::EVIDENCE_PRUNED,
				JobLiveness::AI_CONCURRENCY_DEFERRED,
				JobLiveness::EVIDENCE_INCOMPLETE,
			),
			0
		);
		$summary                              = array( 'total' => count( $jobs ) ) + $summary;
		$summary['scheduler_retention_hours'] = (int) round( JobLiveness::schedulerRetentionSeconds() / HOUR_IN_SECONDS );

		// One batch scheduler query serves every job in this pass.
		if ( $jobs ) {
			$evidence = SchedulerEvidence::load();
			$now      = time();
			foreach ( $jobs as $job ) {
				$engine_data        = json_decode( (string) ( $job['engine_data'] ?? '' ), true );
				$job['engine_data'] = is_array( $engine_data ) ? \DataMachine\Core\Flows\WebhookCredentials::strip_from_job( $engine_data ) : array();
				$child_counts       = ! empty( $job['engine_data']['batch'] ) ? JobLiveness::childCounts( (int) $job['job_id'], $overdue_minutes, $evidence ) : array();
				$diagnostic         = JobLiveness::diagnoseWithEvidence( $job, $evidence, $child_counts, $overdue_minutes, $now );
				++$summary[ $diagnostic['classification'] ];
				$items[] = $diagnostic;
			}
		}

		return array(
			'success'         => true,
			'overdue_minutes' => $overdue_minutes,
			'scope'           => array(
				'statuses'            => array( 'processing', 'pending' ),
				'pending_requirement' => 'none',
				'note'                => 'Pending rows are classified like processing rows; recover-stuck terminalizes pending orphans older than the grace window with no live scheduler action.',
			),
			'summary'         => $summary,
			'jobs'            => $items,
		);
	}

	private function schedulerStatus( int $job_id ): array|\WP_Error {
		global $wpdb;
		if ( $job_id <= 0 ) {
			return new \WP_Error( 'invalid_job_id', __( 'Job ID must be a positive integer.', 'data-machine' ), array( 'status' => 400 ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Operational diagnostics require fresh rows.
		$action = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT action_id, status, scheduled_date_gmt, last_attempt_gmt
				FROM %i
				WHERE hook = 'datamachine_execute_step'
				AND ( COALESCE(extended_args, args) LIKE %s OR COALESCE(extended_args, args) LIKE %s )
				ORDER BY action_id DESC
				LIMIT 1",
				$wpdb->prefix . 'actionscheduler_actions',
				'%"job_id":' . $job_id . ',%',
				'%"job_id":' . $job_id . '}%'
			),
			ARRAY_A
		);

		$log = null;
		if ( $action ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Operational diagnostics require fresh rows.
			$log = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT message, log_date_gmt FROM %i WHERE action_id = %d ORDER BY log_id DESC LIMIT 1',
					$wpdb->prefix . 'actionscheduler_logs',
					(int) $action['action_id']
				),
				ARRAY_A
			);
		}
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'scheduler_query_failed', __( 'Unable to query scheduler history.', 'data-machine' ), array( 'status' => 500 ) );
		}

		return array(
			'success' => true,
			'action'  => $action,
			'log'     => $log,
		);
	}
}
