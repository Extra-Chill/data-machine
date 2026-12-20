<?php
/**
 * Refresh Mediavine page revenue snapshots in the revenue ledger.
 *
 * @package DataMachineBusiness\Engine\AI\System\Tasks
 */

namespace DataMachineBusiness\Engine\AI\System\Tasks;

use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachineBusiness\Abilities\Analytics\MediavineReportsAbilities;

defined( 'ABSPATH' ) || exit;

class MediavineRevenueRefreshTask extends SystemTask {

	public const TASK_TYPE               = 'mediavine_revenue_refresh';
	public const PREVIOUS_MONTH_SCHEDULE = 'mediavine_revenue_refresh_previous_month';

	private static bool $registered = false;

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		add_filter( 'datamachine_tasks', array( self::class, 'registerTask' ) );
		add_filter( 'datamachine_recurring_schedules', array( self::class, 'registerSchedules' ) );
		self::$registered = true;
	}

	public static function registerTask( array $tasks ): array {
		$tasks[ self::TASK_TYPE ] = self::class;
		return $tasks;
	}

	public static function registerSchedules( array $schedules ): array {
		$base = array(
			'task_type'       => self::TASK_TYPE,
			'interval'        => 'cron',
			'default_enabled' => self::isConfigured(),
			'network_only'    => true,
		);

		$schedules[ self::TASK_TYPE ] = $base + array(
			'cron_expression' => '0 6 * * *',
			'label'           => 'Daily — refresh Mediavine month-to-date page revenue',
			'task_params'     => array( 'window' => 'current' ),
		);

		$schedules[ self::PREVIOUS_MONTH_SCHEDULE ] = $base + array(
			'cron_expression' => '0 6 3 * *',
			'label'           => 'On the 3rd — refresh the closed Mediavine month',
			'task_params'     => array( 'window' => 'previous' ),
		);

		return $schedules;
	}

	private static function isConfigured(): bool {
		$config = MediavineReportsAbilities::get_config();

		return ! empty( $config['email'] ) && ! empty( $config['password'] ) && ! empty( $config['site_id'] );
	}

	/**
	 * UTC reporting periods. Exclude today, whose report is still in progress.
	 * On the first UTC day there is no complete day in the current month yet.
	 *
	 * @return array<string, array{period: string, start_date: string, end_date: string}>
	 */
	public static function refreshPeriods( ?int $now = null ): array {
		$today   = new \DateTimeImmutable( '@' . ( $now ?? time() ) );
		$start   = $today->modify( 'first day of this month' );
		$prior   = $start->modify( '-1 month' );
		$periods = array(
			'previous' => array(
				'period'     => $prior->format( 'Y-m' ),
				'start_date' => $prior->format( 'Y-m-d' ),
				'end_date'   => $start->modify( '-1 day' )->format( 'Y-m-d' ),
			),
		);

		if ( '01' !== $today->format( 'd' ) ) {
			$periods['current'] = array(
				'period'     => $start->format( 'Y-m' ),
				'start_date' => $start->format( 'Y-m-d' ),
				'end_date'   => $today->modify( '-1 day' )->format( 'Y-m-d' ),
			);
		}

		return $periods;
	}

	public function getTaskType(): string {
		return self::TASK_TYPE;
	}

	public function requiresAgentContext(): bool {
		return false;
	}

	public static function getTaskMeta(): array {
		return array(
			'label'            => 'Mediavine Revenue Refresh',
			'description'      => 'Refresh Mediavine per-URL page revenue in the ledger. Runs month-to-date daily and re-fetches the previous month on the 3rd; manual runs refresh both.',
			'setting_key'      => '',
			'default_enabled'  => self::isConfigured(),
			'supports_run'     => true,
			'mutates'          => true,
			'supports_dry_run' => true,
		);
	}

	protected function now(): int {
		return time();
	}

	public function executeTask( int $jobId, array $params ): void {
		if ( ( is_multisite() && ! is_main_site() ) || ! self::isConfigured() ) {
			$this->completeJob( $jobId, array(
				'skipped' => true,
				'reason'  => 'Mediavine refresh requires email, password and site_id on the network main site.',
			) );
			return;
		}

		$periods = self::refreshPeriods( $this->now() );
		$window  = $params['window'] ?? 'both';
		if ( ! in_array( $window, array( 'both', 'current', 'previous' ), true ) ) {
			$this->failJob( $jobId, 'Invalid Mediavine refresh window.' );
			return;
		}

		if ( 'both' !== $window ) {
			$periods = isset( $periods[ $window ] ) ? array( $periods[ $window ] ) : array();
		}

		if ( empty( $periods ) ) {
			$this->completeJob( $jobId, array(
				'skipped' => true,
				'reason'  => 'No complete reporting days in the requested Mediavine window.',
			) );
			return;
		}

		$dry_run = ! empty( $params['dry_run'] );
		$result  = MediavineReportsAbilities::fetch( array(
			'action'  => 'backfill',
			'periods' => array_values( $periods ),
			'store'   => true,
			'dry_run' => $dry_run,
		) );
		if ( is_wp_error( $result ) ) {
			$this->failJob( $jobId, 'Mediavine revenue refresh failed [' . $result->get_error_code() . '].' );
			return;
		}

		$ledger = array();
		$stored = array();
		foreach ( $result['ledger']['periods'] as $entry ) {
			if ( ! empty( $entry['success'] ) ) {
				$stored[ $entry['window']['start_date'] ] = $entry;
			}
		}
		// A backfill can succeed at the top level despite a per-period error.
		foreach ( $result['periods'] as $period ) {
			$entry = $stored[ $period['start_date'] ] ?? null;
			if ( isset( $period['error'] ) || empty( $entry['success'] ) ) {
				// Avoid copying upstream error text into job history.
				$stage = isset( $period['error'] ) ? 'report fetch' : 'ledger write';
				$this->failJob( $jobId, sprintf( 'Mediavine %s failed for %s.', $stage, $period['period'] ) );
				return;
			}

			$ledger[ $period['period'] ] = array(
				'replaced' => $entry['replaced'],
				'inserted' => $entry['inserted'],
			);
		}

		$this->completeJob( $jobId, array(
			'periods' => array_values( $periods ),
			'dry_run' => $dry_run,
			'ledger'  => $ledger,
		) );
	}
}
