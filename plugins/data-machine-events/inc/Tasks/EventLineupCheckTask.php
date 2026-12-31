<?php
/**
 * Daily lineup and event term check task (#4541).
 *
 * @package DataMachineEvents\Tasks
 */

namespace DataMachineEvents\Tasks;

use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachineEvents\Core\EventLineupCheck;
use DataMachineEvents\Core\EventPerformerMaintenance;
use DataMachineEvents\Steps\LineupReview\LineupReviewer;

defined( 'ABSPATH' ) || exit;

class EventLineupCheckTask extends SystemTask {

	public const TASK_TYPE = 'data_machine_events_lineup_check';

	private static bool $initialized = false;

	/** Register the task, its daily schedule, and the review tools. */
	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		add_filter( 'datamachine_tasks', array( __CLASS__, 'registerTask' ) );
		add_filter( 'datamachine_recurring_schedules', array( __CLASS__, 'registerSchedule' ) );
		add_action( 'added_term_relationship', array( EventPerformerMaintenance::class, 'resetUnusedAge' ), 10, 3 );
		LineupReviewer::register();
	}

	/** @param array<string,string> $tasks Registered task handlers. */
	public static function registerTask( array $tasks ): array {
		$tasks[ self::TASK_TYPE ] = self::class;
		return $tasks;
	}

	/** @param array<string,array<string,mixed>> $schedules Registered schedules. */
	public static function registerSchedule( array $schedules ): array {
		$schedules[ self::TASK_TYPE ] = array(
			'task_type'       => self::TASK_TYPE,
			'interval'        => 'daily',
			/**
			 * Filters whether the daily lineup check is scheduled on this site.
			 *
			 * @param bool $enabled Default true.
			 */
			'default_enabled' => (bool) apply_filters( 'datamachine_events_lineup_check_enabled', true ),
			'label'           => 'Daily: checks changed events for wrong artists and event terms',
		);
		return $schedules;
	}

	/** Runs by fixed rules; agent reviews are separate jobs with their own agent. */
	public function requiresAgentContext(): bool {
		return false;
	}

	public function getTaskType(): string {
		return self::TASK_TYPE;
	}

	/** @return array<string,mixed> */
	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Check Event Lineups',
			'description'     => 'Check changed events for wrong artists and event terms, fix certain cases, and queue unclear artists for agent review.',
			'setting_key'     => null,
			'default_enabled' => true,
			'supports_run'    => true,
			'mutates'         => true,
		);
	}

	/**
	 * Run the check, start reviews, and store the totals in the job.
	 *
	 * @param int   $jobId  Job ID.
	 * @param array $params Task parameters (unused).
	 */
	public function executeTask( int $jobId, array $params ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Task contract.
		$totals            = ( new EventLineupCheck() )->run();
		$totals['reviews'] = LineupReviewer::run();
		do_action( 'datamachine_log', 'info', 'Event lineup check totals.', $totals );
		$this->completeJob( $jobId, array( 'lineup_check' => $totals ) );
	}
}
