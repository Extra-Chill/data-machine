<?php
/**
 * Instagram keyword-DM system task (webhook trigger path).
 *
 * Wire a flow with a `system_task` step using this task, then enable the
 * flow's webhook trigger with `--preset=meta`. Meta POSTs `comments` webhook
 * events to `/datamachine/v1/trigger/{flow_id}`; core verifies the
 * `X-Hub-Signature-256` HMAC and stores the body as the job's
 * `webhook_trigger.payload`. This task extracts every comment change and
 * runs it through datamachine/instagram-keyword-dm-process.
 *
 * @package DataMachineSocials\Tasks
 */

namespace DataMachineSocials\Tasks;

use DataMachine\Core\JobStatus;
use DataMachine\Core\Steps\Fetch\Handlers\WebhookPayload\WebhookPayload;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachineSocials\Abilities\Instagram\InstagramKeywordDmAbility;
use DataMachineSocials\KeywordDm\MetaCommentsWebhookPayload;

defined( 'ABSPATH' ) || exit;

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

		if ( ! empty( $results['errors'] ) && 0 === $results['sent'] && 0 === $results['skipped'] ) {
			$this->failJob( $jobId, 'Instagram keyword DM failed: ' . implode( '; ', $results['errors'] ) );
			return;
		}

		// In a shared flow, only deliveries with an attachment should reach
		// the downstream messaging fetch and flyer import steps.
		if ( ! empty( $params['forward_to_messaging'] ) && ! self::hasMessagingAttachment( $payload ) ) {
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
	 * Run every comment in a Meta webhook payload through the process ability.
	 *
	 * @param array $payload Meta webhook body.
	 * @return array{comments: int, sent: int, skipped: int, errors: string[], results: array}
	 */
	public static function processPayload( array $payload ): array {
		$ability = new InstagramKeywordDmAbility();
		$summary = array(
			'comments' => 0,
			'sent'     => 0,
			'skipped'  => 0,
			'errors'   => array(),
			'results'  => array(),
		);

		foreach ( MetaCommentsWebhookPayload::extract( $payload ) as $comment ) {
			++$summary['comments'];
			$result = $ability->execute( $comment );
			if ( is_wp_error( $result ) ) {
				$summary['errors'][] = $comment['comment_id'] . ': ' . $result->get_error_message();
				continue;
			}
			if ( 'sent' === ( $result['data']['status'] ?? '' ) ) {
				++$summary['sent'];
			} else {
				++$summary['skipped'];
			}
			$summary['results'][] = $result['data'];
		}

		return $summary;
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
			'label'           => __( 'Instagram Comment Keyword DM', 'data-machine-socials' ),
			'description'     => __( 'Sends a private reply with the post link when a Meta comments webhook carries a configured keyword.', 'data-machine-socials' ),
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'Meta comments webhook',
			'trigger_type'    => 'event',
			'supports_run'    => false,
		);
	}
}
