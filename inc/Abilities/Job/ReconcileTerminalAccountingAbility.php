<?php
/**
 * Replay incomplete post-commit job accounting.
 *
 * @package DataMachine\Abilities\Job
 */

namespace DataMachine\Abilities\Job;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Jobs\Jobs;

defined( 'ABSPATH' ) || exit;

final class ReconcileTerminalAccountingAbility {

	public const NAME          = 'datamachine/reconcile-terminal-accounting';
	public const DEFAULT_LIMIT = 100;
	public const MAX_LIMIT     = 5000;

	public function __construct() {
		AbilityRegistration::on_abilities_api_init(
			function (): void {
				wp_register_ability(
					self::NAME,
					array(
						'label'               => __( 'Reconcile Terminal Accounting', 'data-machine' ),
						'description'         => __( 'Replay incomplete post-commit accounting for terminal jobs.', 'data-machine' ),
						'category'            => 'datamachine-jobs',
						'input_schema'        => array(
							'type'       => 'object',
							'properties' => array(
								'limit'   => array(
									'type'    => 'integer',
									'default' => self::DEFAULT_LIMIT,
								),
								'dry_run' => array(
									'type'    => 'boolean',
									'default' => false,
								),
							),
						),
						'output_schema'       => array(
							'type'       => 'object',
							'properties' => array(
								'success'        => array( 'type' => 'boolean' ),
								'dry_run'        => array( 'type' => 'boolean' ),
								'complete_state' => array( 'type' => 'integer' ),
								'summary'        => array( 'type' => 'object' ),
								'jobs'           => array(
									'type'  => 'array',
									'items' => array( 'type' => 'object' ),
								),
							),
						),
						'execute_callback'    => array( $this, 'execute' ),
						'permission_callback' => static fn(): bool => PermissionHelper::can( 'manage_settings' ),
						'meta'                => array( 'datamachine_internal' => true ),
					)
				);
			}
		);
	}

	/**
	 * Inspect a bounded set of receipts and optionally replay their accounting.
	 *
	 * The candidate snapshot does not grant ownership. Jobs claims and advances
	 * each stage using terminal_accounting_owner, including on retries.
	 *
	 * @param array $input Optional limit and dry_run.
	 * @return array|\WP_Error The summary and per-job outcomes, or a reconciliation error.
	 */
	public function execute( array $input ): array|\WP_Error {
		$dry_run = ! empty( $input['dry_run'] );
		$limit   = max( 1, min( self::MAX_LIMIT, (int) ( $input['limit'] ?? self::DEFAULT_LIMIT ) ) );
		$jobs_db = new Jobs();
		$rows    = $jobs_db->get_incomplete_terminal_accounting( $limit );
		$items   = array();
		$summary = array(
			'incomplete'  => $jobs_db->count_incomplete_terminal_accounting(),
			'inspected'   => count( $rows ),
			'reconciled'  => 0,
			'in_progress' => 0,
			'failed'      => 0,
		);

		foreach ( $rows as $row ) {
			$before = (int) $row['terminal_accounting_state'];
			$result = array();
			$action = 'would_reconcile';
			if ( ! $dry_run ) {
				try {
					$result = $jobs_db->reconcile_terminal_accounting( (int) $row['job_id'] );
				} catch ( \Throwable $exception ) {
					$result = array(
						'stage'  => 'reconcile',
						'errors' => array(
							array(
								'stage'   => 'reconcile',
								'code'    => 'reconciliation_exception',
								'message' => $exception->getMessage(),
							),
						),
					);
				}

				$action = ! empty( $result['complete'] ) ? 'reconciled' : ( ! empty( $result['in_progress'] ) ? 'in_progress' : 'failed' );
				++$summary[ $action ];
			}
			$errors = $result['errors'] ?? array();

			$items[] = array(
				'job_id'       => (int) $row['job_id'],
				'status'       => (string) $row['status'],
				'before_state' => $before,
				'after_state'  => (int) ( $result['state'] ?? $before ),
				'stage'        => (string) ( $result['stage'] ?? '' ),
				'action'       => $action,
				'error_codes'  => implode( ',', array_filter( array_column( $errors, 'code' ), 'is_string' ) ),
				'errors'       => $errors,
			);
		}

		$report = array(
			'dry_run'        => $dry_run,
			'complete_state' => Jobs::TERMINAL_ACCOUNTING_COMPLETE,
			'summary'        => $summary,
			'jobs'           => $items,
		);
		if ( $summary['failed'] > 0 ) {
			return new \WP_Error( 'terminal_accounting_reconciliation_failed', 'One or more terminal jobs could not be reconciled.', array( 'status' => 500 ) + $report );
		}

		return array( 'success' => true ) + $report;
	}
}
