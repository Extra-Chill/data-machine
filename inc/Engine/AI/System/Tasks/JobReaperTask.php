<?php
/**
 * Job reaper system task.
 *
 * Recurring (every 15 minutes, per site) caller of the recover-stuck-jobs
 * ability over pending + processing scope, plus replay of incomplete terminal
 * accounting. The stuck-job sweep previews by default; terminal accounting
 * replays in either enabled mode. See the `job_reaper_mode` setting.
 *
 * @package DataMachine\Engine\AI\System\Tasks
 * @since 0.180.0
 */

namespace DataMachine\Engine\AI\System\Tasks;

defined( 'ABSPATH' ) || exit;

use DataMachine\Abilities\Job\ReconcileTerminalAccountingAbility;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Jobs\JobReaper;

class JobReaperTask extends SystemTask {

	public const TASK_TYPE = 'job_reaper';

	public function getTaskType(): string {
		return self::TASK_TYPE;
	}

	/**
	 * Pure internal maintenance: no agent or user identity is needed.
	 */
	public function requiresAgentContext(): bool {
		return false;
	}

	public static function getTaskMeta(): array {
		return array(
			'label'            => 'Job reaper',
			'description'      => 'Replays incomplete terminal accounting and checks stuck pending and processing jobs. The stuck-job sweep previews unless job_reaper_mode is apply. Set it to off to disable both.',
			'setting_key'      => null,
			'default_enabled'  => true,
			'supports_run'     => true,
			'mutates'          => true,
			'supports_dry_run' => false,
		);
	}

	public function executeTask( int $jobId, array $params ): void {
		try {
			$run     = JobReaper::run();
			$summary = $this->summary( $run );
			if ( JobReaper::MODE_OFF !== $run['mode'] ) {
				// Accounting repairs an already committed outcome. It does not require
				// the opt-in that lets the stuck-job sweep change live job statuses.
				$summary['terminal_accounting'] = $this->reconcileTerminalAccounting();
			}
			$this->completeJob( $jobId, array( 'job_reaper' => $summary ) );
		} catch ( \Throwable $e ) {
			$this->failJob( $jobId, $e->getMessage() );
		}
	}

	/** Run the bounded accounting pass as the system, and retain only its summary. */
	private function reconcileTerminalAccounting(): array {
		$ability = wp_get_ability( ReconcileTerminalAccountingAbility::NAME );
		if ( ! $ability ) {
			return array(
				'success' => false,
				'error'   => 'The reconcile-terminal-accounting ability is not registered.',
			);
		}

		$result = PermissionHelper::run_as_system( static fn() => $ability->execute( array( 'limit' => JobReaper::RUN_TOUCH_LIMIT ) ) );

		if ( is_wp_error( $result ) ) {
			return array(
				'success' => false,
				'error'   => $result->get_error_message(),
			) + ( $result->get_error_data()['summary'] ?? array() );
		}

		return array( 'success' => true ) + ( $result['summary'] ?? array() );
	}

	/**
	 * Compact per-run outcome stored on the task's own job row.
	 *
	 * @param array<string,mixed> $run Recorded run from JobReaper::run().
	 * @return array<string,mixed>
	 */
	private function summary( array $run ): array {
		if ( JobReaper::MODE_OFF === ( $run['mode'] ?? '' ) ) {
			return array(
				'mode' => JobReaper::MODE_OFF,
				'ran'  => false,
			);
		}

		return array(
			'mode'      => (string) ( $run['mode'] ?? '' ),
			'ran'       => true,
			'success'   => ! empty( $run['success'] ),
			'error'     => (string) ( $run['error'] ?? '' ),
			'would_act' => (int) ( $run['would_act'] ?? 0 ),
			'acted'     => (int) ( $run['acted'] ?? 0 ),
			'guarded'   => (int) ( $run['guarded'] ?? 0 ),
			'verdicts'  => is_array( $run['verdicts'] ?? null ) ? $run['verdicts'] : array(),
		);
	}
}
