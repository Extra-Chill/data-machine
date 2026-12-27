<?php
/**
 * Agent Review Job
 *
 * Starts one-step agent review jobs through datamachine/execute-workflow.
 * Shared by the merged-bill and lineup reviewers.
 *
 * @package DataMachineEvents\Steps\Review
 */

namespace DataMachineEvents\Steps\Review;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\JobStatus;

defined( 'ABSPATH' ) || exit;

class AgentReviewJob {

	/**
	 * Start one review job.
	 *
	 * Submitting the same operation key again returns the first job.
	 *
	 * @param string $operation_key Stable key for this review attempt.
	 * @param array  $step          The single AI step.
	 * @param array  $initial_data  Engine data: `agent_slug`, `job_source`, `job_label`, and the review context.
	 * @return array{job_id: int, error: string} Job ID, or 0 when no job was created.
	 */
	public static function start( string $operation_key, array $step, array $initial_data ): array {
		$ability = wp_get_ability( 'datamachine/execute-workflow' );
		$result  = $ability
			? $ability->execute(
				array(
					'workflow'      => array( 'steps' => array( $step ) ),
					'operation_key' => $operation_key,
					'initial_data'  => $initial_data,
				)
			)
			: new \WP_Error( 'ability_missing', 'datamachine/execute-workflow is not registered.' );

		if ( ! is_wp_error( $result ) ) {
			return array(
				'job_id' => (int) ( $result['job_id'] ?? 0 ),
				'error'  => '',
			);
		}

		// A job that exists but was not scheduled is recovered by Data Machine.
		$data = $result->get_error_data();
		return array(
			'job_id' => is_array( $data ) ? (int) ( $data['job_id'] ?? 0 ) : 0,
			'error'  => $result->get_error_message(),
		);
	}

	/**
	 * Build the AI step of a review.
	 *
	 * @param string   $label         Step label.
	 * @param string   $system_prompt Instructions.
	 * @param string   $prompt        The item to review.
	 * @param string   $added_at      Fixed time, so one operation key always sends the same request.
	 * @param string[] $tools         Tools the step may use.
	 * @param string   $required_tool Tool that must be called for the step to succeed.
	 */
	public static function step( string $label, string $system_prompt, string $prompt, string $added_at, array $tools, string $required_tool ): array {
		return array(
			'step_type'             => 'ai',
			'label'                 => $label,
			'agent_modes'           => array( 'pipeline' ),
			'enabled_tools'         => $tools,
			'system_prompt'         => $system_prompt,
			'prompt_queue'          => array(
				array(
					'prompt'   => $prompt,
					'added_at' => $added_at,
				),
			),
			'queue_mode'            => 'static',
			'completion_assertions' => array( 'required_tool_names' => array( $required_tool ) ),
		);
	}

	/**
	 * Whether a review job exists and has not finished.
	 *
	 * @param int $job_id Job ID.
	 */
	public static function is_in_progress( int $job_id ): bool {
		$job = $job_id > 0 ? ( new Jobs() )->get_job_metadata( $job_id ) : null;
		return is_array( $job ) && ! JobStatus::isStatusFinal( (string) $job['status'] );
	}
}
