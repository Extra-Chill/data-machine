<?php
/**
 * Extract text replies to Instagram stories from Meta messaging webhooks.
 *
 * @package DataMachineSocials\KeywordDm
 */

namespace DataMachineSocials\KeywordDm;

defined( 'ABSPATH' ) || exit;

final class MetaStoryRepliesWebhookPayload {

	/** Normalize story replies only; ordinary DMs and echoes are not keyword inputs. */
	public static function extract( array $payload ): array {
		if ( 'instagram' !== ( $payload['object'] ?? '' ) || ! is_array( $payload['entry'] ?? null ) ) {
			return array();
		}

		$replies = array();
		foreach ( $payload['entry'] as $entry ) {
			foreach ( (array) ( $entry['messaging'] ?? array() ) as $event ) {
				if ( ! self::isTextReply( $event ) ) {
					continue;
				}
				$replies[] = array(
					'message_id' => $event['message']['mid'],
					'media_id'   => self::storyMediaId( $event ),
					'text'       => $event['message']['text'],
					'from_id'    => $event['sender']['id'],
				);
			}
		}

		return $replies;
	}

	/** Check the fields needed to process a reply. */
	public static function isTextReply( $event ): bool {
		$message = $event['message'] ?? null;

		return is_array( $message ) && empty( $message['is_echo'] )
			&& is_string( $message['mid'] ?? null ) && '' !== $message['mid']
			&& is_string( $message['text'] ?? null ) && '' !== trim( $message['text'] )
			&& is_string( $event['sender']['id'] ?? null ) && '' !== trim( $event['sender']['id'] )
			&& '' !== self::storyMediaId( $event );
	}

	/** Isolate the assumption that reply_to.story.id is the Graph media ID. */
	public static function storyMediaId( array $event ): string {
		$id = $event['message']['reply_to']['story']['id'] ?? null;

		return is_string( $id ) ? MediaKeywordDmConfig::normalize_media_id( $id ) : '';
	}
}
