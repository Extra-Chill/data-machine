<?php
/**
 * Delete Jobs Ability
 *
 * Handles job deletion with optional processed items cleanup.
 *
 * @package DataMachine\Abilities\Job
 * @since 0.17.0
 */

namespace DataMachine\Abilities\Job;

use DataMachine\Abilities\PermissionHelper;

defined( 'ABSPATH' ) || exit;

class DeleteJobsAbility {

	use JobHelpers;

	public function __construct() {
		$this->initDatabases();

		$this->registerAbility();
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/delete-jobs',
				array(
					'label'               => __( 'Delete Jobs', 'data-machine' ),
					'description'         => __( 'Delete jobs by type or age. Optionally clean up processed items tracking for bulk deletion.', 'data-machine' ),
					'category'            => 'datamachine-jobs',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'type' ),
						'properties' => array(
							'type'              => array(
								'type'        => 'string',
								'enum'        => array( 'all', 'failed', 'old' ),
								'description' => __( 'Which jobs to delete: all, failed, or older than the supplied age.', 'data-machine' ),
							),
							'older_than_days'   => array( 'type' => 'integer' ),
							'status'            => array( 'type' => 'string' ),
							'dry_run'           => array( 'type' => 'boolean' ),
							'cleanup_processed' => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => __( 'Also clear processed items tracking for deleted jobs', 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'                 => array( 'type' => 'boolean' ),
							'deleted_count'           => array( 'type' => 'integer' ),
							'matched_count'           => array( 'type' => 'integer' ),
							'processed_items_cleaned' => array( 'type' => 'integer' ),
							'message'                 => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Permission callback.
	 *
	 * Bulk deletion spans every owner's jobs, so it requires privileged
	 * operational access rather than a single management capability.
	 *
	 * @return bool
	 */
	public function checkPermission(): bool {
		return PermissionHelper::has_privileged_resource_access( 'manage_flows' );
	}

	/**
	 * Execute delete-jobs ability.
	 *
	 * @param array $input Input parameters with type and cleanup_processed.
	 * @return array|\WP_Error Result with deleted count or deletion failure.
	 */
	public function execute( array $input ): array|\WP_Error {
		$type              = $input['type'] ?? null;
		$cleanup_processed = (bool) ( $input['cleanup_processed'] ?? false );

		if ( 'old' === $type ) {
			$days   = (int) ( $input['older_than_days'] ?? -1 );
			$status = (string) ( $input['status'] ?? 'failed' );
			if ( $days < 0 || '' === $status ) {
				return new \WP_Error( 'invalid_cleanup_filter', __( 'Invalid age or status for job cleanup.', 'data-machine' ), array( 'status' => 400 ) );
			}
			if ( ! empty( $input['dry_run'] ) ) {
				return array(
					'success'       => true,
					'matched_count' => $this->db_jobs->count_old_jobs( $status, $days ),
				);
			}
			$deleted = $this->db_jobs->delete_old_jobs( $status, $days );
			return false === $deleted
				? new \WP_Error( 'delete_failed', __( 'Failed to delete jobs.', 'data-machine' ), array( 'status' => 500 ) )
				: array(
					'success'       => true,
					'deleted_count' => $deleted,
				);
		}

		if ( ! in_array( $type, array( 'all', 'failed' ), true ) ) {
			return new \WP_Error( 'delete_failed', 'type is required and must be "all", "failed", or "old"', array( 'status' => 500 ) );
		}

		$criteria = array();
		if ( 'failed' === $type ) {
			$criteria['failed'] = true;
		} else {
			$criteria['all'] = true;
		}

		$result = $this->deleteJobs( $criteria, $cleanup_processed );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$message_parts = array();
		/* translators: %d: number of jobs deleted */
		$message_parts[] = sprintf( __( 'Deleted %d jobs', 'data-machine' ), $result['jobs_deleted'] );

		if ( $cleanup_processed && $result['processed_items_cleaned'] > 0 ) {
			$message_parts[] = __( 'and their associated processed items', 'data-machine' );
		}

		$message = implode( ' ', $message_parts ) . '.';

		do_action(
			'datamachine_log',
			'info',
			'Jobs deleted via ability',
			array(
				'type'                    => $type,
				'jobs_deleted'            => $result['jobs_deleted'],
				'processed_items_cleaned' => $result['processed_items_cleaned'],
			)
		);

		return array(
			'success'                 => true,
			'deleted_count'           => $result['jobs_deleted'],
			'processed_items_cleaned' => $result['processed_items_cleaned'],
			'message'                 => $message,
		);
	}
}
