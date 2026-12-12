<?php
/**
 * Durable failure cause for jobs terminalized outside their own step.
 *
 * @package DataMachine\Core\Jobs
 */

namespace DataMachine\Core\Jobs;

use DataMachine\Core\EngineData;

defined( 'ABSPATH' ) || exit;

/**
 * Records why a job failed when recovery ends it.
 *
 * Recovery paths end jobs that can no longer record
 * their own failure. They must still leave a cause: a reasoned status
 * (`failed - <reason>`) and an engine_data error (`error`, `error_reason`,
 * `error_message`, `error_detail`). The run result envelope reads those fields,
 * so `jobs show` reports the cause in `status_reason` and `run_result.error`.
 */
final class JobFailureRecord {

	/** Engine data key holding structured failure detail. */
	public const DETAIL_KEY = 'error_detail';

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
}
