<?php
/**
 * Minimize Instagram messaging data before a keyword-DM job is stored.
 *
 * @package DataMachineSocials\KeywordDm
 */

namespace DataMachineSocials\KeywordDm;

use DataMachineSocials\Tasks\InstagramKeywordDmTask;

defined( 'ABSPATH' ) || exit;

final class InstagramWebhookSnapshot {

	/** Scope the allowlist to flows that opt into the keyword DM task. */
	public static function reduce( array $snapshot ): array {
		$payload = $snapshot['webhook_trigger']['payload'] ?? null;
		if ( 'instagram' !== ( $payload['object'] ?? '' ) || ! is_array( $payload['entry'] ?? null ) ) {
			return $snapshot;
		}

		$keyword_dm = false;
		$forward    = false;
		foreach ( $snapshot['flow_config'] ?? array() as $step ) {
			$settings = $step['flow_step_settings'] ?? array();
			if ( 'system_task' === ( $step['step_type'] ?? '' ) && InstagramKeywordDmTask::TASK_TYPE === ( $settings['task_type'] ?? '' ) ) {
				$keyword_dm = true;
				$forward    = $forward || ! empty( $settings['params']['forward_to_messaging'] );
			}
		}
		if ( ! $keyword_dm ) {
			return $snapshot;
		}

		foreach ( $payload['entry'] as $index => $entry ) {
			if ( ! is_array( $entry ) || ! array_key_exists( 'messaging', $entry ) ) {
				continue;
			}
			$events = array();
			foreach ( (array) $entry['messaging'] as $event ) {
				$reduced = self::reduceEvent( $event, $forward );
				if ( $reduced ) {
					$events[] = $reduced;
				}
			}
			$payload['entry'][ $index ]['messaging'] = $events;
		}
		$snapshot['webhook_trigger']['payload'] = $payload;

		return $snapshot;
	}

	private static function reduceEvent( $event, bool $forward ): array {
		$message = $event['message'] ?? null;
		if ( ! is_array( $message ) || ! empty( $message['is_echo'] ) ) {
			return array();
		}

		$kept = array();
		if ( MetaStoryRepliesWebhookPayload::isTextReply( $event ) ) {
			$id     = MetaStoryRepliesWebhookPayload::storyMediaId( $event );
			$config = MediaKeywordDmConfig::get( $id );
			if ( ! empty( $config['is_story'] ) && ! empty( $config['enabled'] ) ) {
				$kept['text']     = $message['text'];
				$kept['reply_to'] = array( 'story' => array( 'id' => $id ) );
			}
		}

		// Preserve the exact paths used by the documented shared flyer mapping.
		$attachment = $message['attachments'][0] ?? null;
		$url        = $attachment['payload']['url'] ?? null;
		if ( $forward && is_string( $url ) && '' !== trim( $url ) ) {
			$kept['attachments'] = array(
				array_intersect_key( $attachment, array( 'type' => true ) ) + array(
					'payload' => array_intersect_key( $attachment['payload'], array(
						'url'   => true,
						'title' => true,
					) ),
				),
			);
		}
		if ( ! $kept ) {
			return array();
		}

		return array(
			'sender'  => array_intersect_key( (array) ( $event['sender'] ?? array() ), array( 'id' => true ) ),
			'message' => $kept + array_intersect_key( $message, array( 'mid' => true ) ),
		);
	}
}
