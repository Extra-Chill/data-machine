<?php
/**
 * Durable failure cause for jobs terminalized outside their own step.
 *
 * @package DataMachine\Core\Jobs
 */

namespace DataMachine\Core\Jobs;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\DirectOperationRecoveryPolicy;
use DataMachine\Core\EngineData;
use DataMachine\Core\JobStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Records why a job failed when recovery or a process deadline ends it.
 *
 * Recovery paths and the worker deadline end jobs that can no longer record
 * their own failure. They must still leave a cause: a reasoned status
 * (`failed - <reason>`) and an engine_data error (`error`, `error_reason`,
 * `error_message`, `error_detail`). The run result envelope reads those fields,
 * so `jobs show` reports the cause in `status_reason` and `run_result.error`.
 */
final class JobFailureRecord {

	/** Engine data key holding structured failure detail. */
	public const DETAIL_KEY = 'error_detail';

	/** Status reason for jobs failed by the processing timeout pass. */
	public const REASON_PROCESSING_TIMEOUT = 'processing_timeout';

	/** Status reason for jobs failed because the worker process deadline fired. */
	public const REASON_WORKER_DEADLINE = 'worker_deadline_exceeded';

	/**
	 * Build the engine_data patch that records one failure cause.
	 *
	 * @param string              $reason  Machine-readable reason, also used as the status reason.
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $detail  Structured failure evidence.
	 * @return array<string,mixed> Engine data patch.
	 */
	public static function patch( string $reason, string $message, array $detail = array() ): array {
		$reason  = '' === trim( $reason ) ? 'unknown_failure' : $reason;
		$message = '' === trim( $message ) ? $reason : $message;

		return array(
			'error'          => $message,
			'error_reason'   => $reason,
			'error_message'  => $message,
			self::DETAIL_KEY => array_merge(
				$detail,
				array(
					'reason'      => $reason,
					'message'     => $message,
					'recorded_at' => gmdate( 'c' ),
				)
			),
		);
	}

	/**
	 * Persist one failure cause into a job's engine_data.
	 *
	 * Call this before the terminal transition: the transition builds the
	 * stored run result envelope from the engine_data it finds.
	 *
	 * @param int                 $job_id  Job ID.
	 * @param string              $reason  Machine-readable reason.
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $detail  Structured failure evidence.
	 * @return bool Whether the patch was stored.
	 */
	public static function record( int $job_id, string $reason, string $message, array $detail = array() ): bool {
		if ( $job_id <= 0 ) {
			return false;
		}

		$patch  = self::patch( $reason, $message, $detail );
		$result = EngineData::mutate(
			$job_id,
			static fn( array $engine ): array => array_merge( $engine, $patch ),
			'job_failure_recorded'
		);

		return ! empty( $result['success'] );
	}

	/**
	 * Record a cause and fail one job plus its processing system-task children.
	 *
	 * The job is only touched while it is still non-final, so a step that
	 * finished on its own keeps its own outcome.
	 *
	 * @param Jobs                $jobs    Jobs repository.
	 * @param int                 $job_id  Job ID.
	 * @param string              $reason  Machine-readable reason.
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $detail  Structured failure evidence.
	 * @return array{failed:bool,children:array<int,int>,children_failed:int}
	 */
	public static function failWithSystemTaskChildren( Jobs $jobs, int $job_id, string $reason, string $message, array $detail = array() ): array {
		$outcome = array(
			'failed'          => false,
			'children'        => array(),
			'children_failed' => 0,
		);

		$job = $jobs->get_job( $job_id );
		if ( ! is_array( $job ) || JobStatus::isStatusFinal( (string) ( $job['status'] ?? '' ) ) ) {
			return $outcome;
		}

		$status = JobStatus::failed( $reason )->toString();
		self::record( $job_id, $reason, $message, $detail );
		$outcome['failed'] = $jobs->transition_job_status( $job_id, $status, true );

		$outcome['children']        = DirectOperationRecoveryPolicy::getProcessingSystemTaskChildren( $job_id );
		$outcome['children_failed'] = self::failChildren( $jobs, $outcome['children'], $job_id, $reason, $message, $detail );

		return $outcome;
	}

	/**
	 * Record a cause on each child and fail it with the parent's reason.
	 *
	 * @param Jobs                $jobs          Jobs repository.
	 * @param array<int,int>      $child_ids     Child job IDs.
	 * @param int                 $parent_job_id Parent job ID.
	 * @param string              $reason        Machine-readable reason.
	 * @param string              $message       Human-readable message.
	 * @param array<string,mixed> $detail        Structured failure evidence.
	 * @return int Children failed.
	 */
	public static function failChildren( Jobs $jobs, array $child_ids, int $parent_job_id, string $reason, string $message, array $detail = array() ): int {
		$status = JobStatus::failed( $reason )->toString();
		$failed = 0;
		foreach ( $child_ids as $child_id ) {
			$child_id = (int) $child_id;
			self::record(
				$child_id,
				$reason,
				$message,
				array_merge(
					$detail,
					array(
						'parent_job_id'  => $parent_job_id,
						'failure_origin' => 'parent_terminalized',
					)
				)
			);
			if ( $jobs->complete_job( $child_id, $status ) ) {
				++$failed;
			}
		}

		return $failed;
	}
}
