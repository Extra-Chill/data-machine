<?php
/**
 * Preview or undo recorded system-task effects.
 *
 * @package DataMachine\Abilities\Job
 */

namespace DataMachine\Abilities\Job;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachine\Engine\Tasks\TaskRegistry;

defined( 'ABSPATH' ) || exit;

class UndoJobsAbility {

	public function __construct() {
		AbilityRegistration::on_abilities_api_init(
			function () {
				wp_register_ability(
					'datamachine/undo-jobs',
					array(
						'label'               => __( 'Undo Jobs', 'data-machine' ),
						'description'         => __( 'Preview or undo recorded effects for one job or completed jobs of a system task type.', 'data-machine' ),
						'category'            => 'datamachine-jobs',
						'input_schema'        => array(
							'type'       => 'object',
							'properties' => array(
								'job_id'    => array( 'type' => 'integer' ),
								'task_type' => array( 'type' => 'string' ),
								'dry_run'   => array( 'type' => 'boolean' ),
								'force'     => array( 'type' => 'boolean' ),
							),
						),
						'output_schema'       => array( 'type' => 'object' ),
						'execute_callback'    => array( $this, 'execute' ),
						'permission_callback' => array( $this, 'checkPermission' ),
						'meta'                => array(
							'show_in_rest'         => true,
							'datamachine_internal' => true,
						),
					)
				);
			}
		);
	}

	/** Undo can modify posts and metadata across job owners. */
	public function checkPermission(): bool {
		// The bootstrap can define WP_CLI as false outside the CLI runtime.
		// @phpstan-ignore-next-line
		$is_cli = defined( 'WP_CLI' ) && (bool) constant( 'WP_CLI' );
		return ! PermissionHelper::in_agent_context()
			&& PermissionHelper::can( 'manage_flows' )
			&& ( $is_cli || current_user_can( 'manage_options' ) );
	}

	/** @return array|\WP_Error Per-job outcomes and effect totals, or a query failure. */
	public function execute( array $input ): array|\WP_Error {
		$job_id    = (int) ( $input['job_id'] ?? 0 );
		$task_type = (string) ( $input['task_type'] ?? '' );
		$dry_run   = (bool) ( $input['dry_run'] ?? false );
		$force     = (bool) ( $input['force'] ?? false );
		$jobs_db   = new Jobs();

		if ( $job_id > 0 ) {
			$job = $jobs_db->get_job( $job_id );
			if ( ! $job ) {
				return new \WP_Error( 'job_not_found', sprintf( 'Job #%d not found.', $job_id ), array( 'status' => 404 ) );
			}
			$jobs = array( $job );
		} elseif ( '' !== $task_type ) {
			$jobs = $this->findJobsByTaskType( $jobs_db, $task_type );
			if ( is_wp_error( $jobs ) ) {
				return $jobs;
			}
		} else {
			return new \WP_Error( 'missing_job_selector', 'Provide a job ID or task type to undo.', array( 'status' => 400 ) );
		}

		$handlers = TaskRegistry::getHandlers();
		$items    = array();
		$summary  = array(
			'would_undo' => 0,
			'reverted'   => 0,
			'skipped'    => 0,
			'failed'     => 0,
		);
		foreach ( $jobs as $job ) {
			$jid         = (int) $job['job_id'];
			$engine_data = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
			$jtype       = (string) ( $engine_data['task_type'] ?? '' );
			$item        = array(
				'job_id'    => $jid,
				'task_type' => $jtype,
			);

			if ( ! $force && ! empty( $engine_data['undo'] ) ) {
				$item['status'] = 'already_undone';
			} elseif ( ! isset( $handlers[ $jtype ] ) ) {
				$item['status'] = 'unknown_task';
			} else {
				$task = new $handlers[ $jtype ]();
				if ( ! $task instanceof SystemTask ) {
					$item['status'] = 'invalid_task';
				} elseif ( ! $task->supportsUndo() ) {
					$item['status'] = 'unsupported';
				} elseif ( $dry_run ) {
					$effects = is_array( $engine_data['effects'] ?? null ) ? $engine_data['effects'] : array();
					if ( empty( $effects ) ) {
						foreach ( $jobs_db->get_children( $jid ) as $child ) {
							$child_effects = $child['engine_data']['effects'] ?? null;
							if ( is_array( $child_effects ) ) {
								$effects = array_merge( $effects, $child_effects );
							}
						}
					}
					$item['status'] = $effects ? 'preview' : 'no_effects';
					if ( $effects ) {
						$item['effects'] = $effects;
						++$summary['would_undo'];
					}
				} else {
					$result = $task->undo( $jid, $engine_data );
					if ( empty( $result['reverted'] ) && empty( $result['skipped'] ) && empty( $result['failed'] ) ) {
						$item['status'] = 'no_effects';
					} else {
						$item['status']      = 'applied';
						$engine_data['undo'] = array( 'undone_at' => current_time( 'mysql' ) );
						foreach ( array( 'reverted', 'skipped', 'failed' ) as $outcome ) {
							$item[ $outcome ]                             = $result[ $outcome ];
							$count                                        = count( $result[ $outcome ] );
							$summary[ $outcome ]                         += $count;
							$engine_data['undo'][ 'effects_' . $outcome ] = $count;
						}
						$jobs_db->store_engine_data( $jid, $engine_data );
					}
				}
			}
			if ( in_array( $item['status'], array( 'already_undone', 'unknown_task', 'invalid_task', 'unsupported', 'no_effects' ), true ) ) {
				++$summary['skipped'];
			}
			$items[] = $item;
		}

		return array(
			'success' => true,
			'jobs'    => $items,
			'summary' => $summary,
		);
	}

	private function findJobsByTaskType( Jobs $jobs_db, string $task_type ): array|\WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Undo must select from fresh job records.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT job_id FROM %i WHERE status LIKE %s AND engine_data LIKE %s ORDER BY job_id DESC',
				$wpdb->prefix . 'datamachine_jobs',
				'completed%',
				'%"task_type":"' . $wpdb->esc_like( $task_type ) . '"%'
			)
		);
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'job_query_failed', __( 'Unable to query completed jobs.', 'data-machine' ), array( 'status' => 500 ) );
		}

		$jobs = array();
		foreach ( $ids as $id ) {
			$job = $jobs_db->get_job( (int) $id );
			if ( $job && ( $job['engine_data']['task_type'] ?? null ) === $task_type ) {
				$jobs[] = $job;
			}
		}
		return $jobs;
	}
}
