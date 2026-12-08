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
 *             "id": "<comment-id>", "text": "LINK",
 *             "from": { "id": "<igsid>", "username": "someone" },
 *             "media": { "id": "<media-id>", "media_product_type": "FEED" }
 *           }
 *         } ]
 *       } ]
 *     }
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
	 * @return array<int, array{comment_id: string, media_id: string, text: string, from_id: string, from_username: string, timestamp: int|null}>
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

				$comments[] = array(
					'comment_id'    => $comment_id,
					'media_id'      => $media_id,
					'text'          => (string) ( $value['text'] ?? '' ),
					'from_id'       => (string) ( $value['from']['id'] ?? '' ),
					'from_username' => (string) ( $value['from']['username'] ?? '' ),
					'timestamp'     => $time,
				);
			}
		}

		return $comments;
	}
}
