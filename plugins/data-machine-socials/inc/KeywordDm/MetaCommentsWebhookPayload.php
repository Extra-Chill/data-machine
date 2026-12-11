<?php
/**
 * Extract comments from a Meta `comments` webhook payload.
 *
 * Shape (Instagram Graph webhooks, object `instagram`, field `comments`):
 *
 *     {
 *       "object": "instagram",
 *       "entry": [ {
 *         "id": "<ig-user-id>", "time": 1700000000,
 *         "changes": [ {
 *           "field": "comments",
 *           "value": {
 *             "id": "<comment-id>", "text": "<comment text>",
 *             "from": { "id": "<igsid>", "username": "someone" },
 *             "media": { "id": "<media-id>", "media_product_type": "FEED" }
 *           }
 *         } ]
 *       } ]
 *     }
 *
 * The 7-day private-reply window is measured from the COMMENT, never from
 * the media. Each extracted comment carries the comment's own time: the
 * change value's `timestamp`/`created_time` when Meta includes one, else the
 * entry `time` (when the comment event happened). Media timestamps are not
 * part of this payload and are never used.
 *
 * @package    DataMachineSocials
 * @subpackage KeywordDm
 */

namespace DataMachineSocials\KeywordDm;

defined( 'ABSPATH' ) || exit;

final class MetaCommentsWebhookPayload {

	/**
	 * Normalize every `comments` change into keyword-DM process input.
	 *
	 * @param mixed $payload Decoded webhook body.
	 * @return array<int, array{entry_id: string, comment_id: string, media_id: string, text: string, from_id: string, from_username: string, timestamp: int|string|null}>
	 */
	public static function extract( $payload ): array {
		if ( ! is_array( $payload ) || ! is_array( $payload['entry'] ?? null ) ) {
			return array();
		}
		if ( isset( $payload['object'] ) && 'instagram' !== $payload['object'] ) {
			return array();
		}

		$comments = array();
		foreach ( $payload['entry'] as $entry ) {
			if ( ! is_array( $entry ) || ! is_array( $entry['changes'] ?? null ) ) {
				continue;
			}
			$time = isset( $entry['time'] ) && is_numeric( $entry['time'] ) ? (int) $entry['time'] : null;

			foreach ( $entry['changes'] as $change ) {
				if ( ! is_array( $change ) || 'comments' !== ( $change['field'] ?? '' ) || ! is_array( $change['value'] ?? null ) ) {
					continue;
				}
				$value      = $change['value'];
				$comment_id = (string) ( $value['id'] ?? '' );
				$media_id   = (string) ( $value['media']['id'] ?? '' );
				if ( '' === $comment_id || '' === $media_id ) {
					continue;
				}

				$comment_time = $value['timestamp'] ?? ( $value['created_time'] ?? null );

				$comments[] = array(
					'entry_id'      => (string) ( $entry['id'] ?? '' ),
					'comment_id'    => $comment_id,
					'media_id'      => $media_id,
					'text'          => (string) ( $value['text'] ?? '' ),
					'from_id'       => (string) ( $value['from']['id'] ?? '' ),
					'from_username' => (string) ( $value['from']['username'] ?? '' ),
					'timestamp'     => null !== $comment_time && '' !== $comment_time ? $comment_time : $time,
				);
			}
		}

		return $comments;
	}
}
