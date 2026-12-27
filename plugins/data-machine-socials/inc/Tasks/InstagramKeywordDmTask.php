<?php
/**
 * Instagram keyword-DM system task (webhook trigger path).
 *
 * Wire a flow with a `system_task` step using this task, then enable the
 * flow's webhook trigger with `--preset=meta`. Meta POSTs `comments`
 * and `messages` events to `/datamachine/v1/trigger/{flow_id}`. Core
 * verifies the signature before the engine snapshot is built. This task
 * reads comment changes and story replies from `webhook_trigger.payload`.
 *
 * @package DataMachineSocials\Tasks
 */

namespace DataMachineSocials\Tasks;

use DataMachine\Core\JobStatus;
use DataMachine\Core\Steps\Fetch\Handlers\WebhookPayload\WebhookPayload;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachineSocials\Abilities\Instagram\InstagramKeywordDmAbility;
use DataMachineSocials\KeywordDm\MetaCommentsWebhookPayload;
use DataMachineSocials\KeywordDm\MetaStoryRepliesWebhookPayload;

defined( 'ABSPATH' ) || exit;

/**
 * @phpstan-type PayloadSummary array{comments: int, story_replies: int, sent: int, skipped: int, errors: string[], results: array}
 */
class InstagramKeywordDmTask extends SystemTask {

	public const TASK_TYPE = 'instagram_keyword_dm';

	/**
	 * Process the webhook payload carried by the parent pipeline job.
	 *
	 * @param int   $jobId  Job ID.
	 * @param array $params Task params; `engine_data.webhook_trigger.payload` holds the Meta body.
	 */
	public function executeTask( int $jobId, array $params ): void {
		$payload = self::payloadFromParams( $params );
		$results = self::processPayload( $payload );

		$forward = ! empty( $params['forward_to_messaging'] ) && self::hasMessagingAttachment( $payload );
		if ( ! $forward && ! empty( $results['errors'] ) && 0 === $results['sent'] && 0 === $results['skipped'] ) {
			$this->failJob( $jobId, 'Instagram keyword DM failed: ' . implode( '; ', $results['errors'] ) );
			return;
		}

		// In a shared flow, only deliveries with an attachment should reach
		// the downstream messaging fetch and flyer import steps.
		if ( ! empty( $params['forward_to_messaging'] ) && ! $forward ) {
			$results['job_status'] = JobStatus::COMPLETED;
		}

		$this->completeJob( $jobId, $results );
	}

	/** Match the attachment path used by the documented messaging mapping. */
	private static function hasMessagingAttachment( array $payload ): bool {
		if ( 'instagram' !== ( $payload['object'] ?? '' ) ) {
			return false;
		}
		foreach ( WebhookPayload::getItems( $payload, 'entry.*.messaging.*' ) ?? array() as $event ) {
			$url = $event['message']['attachments'][0]['payload']['url'] ?? null;
			if ( is_string( $url ) && '' !== trim( $url ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Locate the webhook payload in task params.
	 *
	 * @param array $params Task params.
	 * @return array
	 */
	public static function payloadFromParams( array $params ): array {
		$candidates = array(
			$params['engine_data']['webhook_trigger']['payload'] ?? null,
			$params['webhook_trigger']['payload'] ?? null,
			$params['payload'] ?? null,
		);
		foreach ( $candidates as $candidate ) {
			if ( is_array( $candidate ) ) {
				return $candidate;
			}
		}

		return array();
	}

	/**
	 * Run comments and story replies through the shared keyword DM processor.
	 *
	 * @param array $payload Meta webhook body.
	 * @return PayloadSummary
	 */
	public static function processPayload( array $payload ): array {
		$ability = new InstagramKeywordDmAbility();
		$summary = array(
			'comments'      => 0,
			'story_replies' => 0,
			'sent'          => 0,
			'skipped'       => 0,
			'errors'        => array(),
			'results'       => array(),
		);

		foreach ( MetaCommentsWebhookPayload::extract( $payload ) as $comment ) {
			++$summary['comments'];
			$result = $ability->execute( $comment );
			if ( is_wp_error( $result ) ) {
				$summary['errors'][] = $comment['comment_id'] . ': ' . $result->get_error_message();
				continue;
			}
			self::recordResult( $summary, $result['data'] );
		}

		foreach ( MetaStoryRepliesWebhookPayload::extract( $payload ) as $reply ) {
			++$summary['story_replies'];
			$result = $ability->processStoryReply( $reply );
			if ( is_wp_error( $result ) ) {
				$summary['errors'][] = 'Story keyword DM could not be sent (' . $result->get_error_code() . ').';
				continue;
			}
			self::recordResult( $summary, $result['data'] );
		}

		return $summary;
	}

	/**
	 * @param PayloadSummary $summary Running webhook summary.
	 * @param array          $data    Result of processing one event.
	 * @param-out PayloadSummary $summary
	 */
	private static function recordResult( array &$summary, array $data ): void {
		$status = 'sent' === ( $data['status'] ?? '' ) ? 'sent' : 'skipped';
		++$summary[ $status ];
		$summary['results'][] = $data;
	}

	/** Engine data (including the webhook payload) is needed from the parent job. */
	public function needsPipelineContext(): bool {
		return true;
	}

	public function getTaskType(): string {
		return self::TASK_TYPE;
	}

	/**
	 * Task metadata for UI display.
	 *
	 * @return array
	 */
	public static function getTaskMeta(): array {
		return array(
			'label'           => __( 'Instagram Keyword DM', 'data-machine-socials' ),
			'description'     => __( 'Sends a link when an Instagram comment or story reply contains a configured keyword.', 'data-machine-socials' ),
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'Meta Instagram webhook',
			'trigger_type'    => 'event',
			'supports_run'    => false,
		);
	}
}
