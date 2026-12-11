<?php
/**
 * Instagram Private Reply Ability
 *
 * Sends a direct message addressed to an Instagram comment (a "private
 * reply"). Unlike datamachine/instagram-message-send, no prior conversation
 * is needed: Meta allows exactly one private reply per comment, within 7 days
 * of the comment being made. The 7-day window is enforced locally so expired
 * comments are rejected with a clear error instead of a raw Graph failure.
 *
 * Graph call: POST /{page_id}/messages with `recipient: { comment_id }`,
 * authenticated with the Page access token stored on the account.
 *
 * @package    DataMachineSocials
 * @subpackage Abilities\Instagram
 */

namespace DataMachineSocials\Abilities\Instagram;

use DataMachine\Core\HttpClient;
use DataMachineSocials\Auth\AccountAccess;
use DataMachineSocials\Abilities\AbstractSocialAbility;
use DataMachineSocials\Handlers\Facebook\FacebookAuth;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\PublishAuthorization;

defined( 'ABSPATH' ) || exit;

class InstagramPrivateReplyAbility extends AbstractSocialAbility {

	const GRAPH_API_URL = 'https://graph.facebook.com/' . FacebookAuth::GRAPH_API_VERSION;

	const MAX_MESSAGE_LENGTH = 1000;

	/** Meta's private-reply window: 7 days after the comment. */
	const REPLY_WINDOW_SECONDS = 7 * DAY_IN_SECONDS;

	public function __construct() {
		$this->registerAbility( $this->registerCallback(), true );
	}

	private function registerCallback(): callable {
		return function () {
			wp_register_ability(
				'datamachine/instagram-private-reply',
				array(
					'label'               => __( 'Send Instagram Private Reply', 'data-machine-socials' ),
					'description'         => __( 'Send a direct message to the author of an Instagram comment (private reply). One per comment, within 7 days of the comment; no prior conversation required.', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'account'           => AccountAccess::SCHEMA,
							'comment_id'        => array(
								'type'        => 'string',
								'description' => __( 'Instagram comment ID the private reply is addressed to', 'data-machine-socials' ),
							),
							'message'           => array(
								'type'        => 'string',
								'maxLength'   => self::MAX_MESSAGE_LENGTH,
								'description' => __( 'Text of the direct message', 'data-machine-socials' ),
							),
							'comment_timestamp' => array(
								'type'        => array( 'string', 'integer' ),
								'description' => __( 'Comment creation time (ISO 8601 or Unix seconds). Fetched from Graph when omitted.', 'data-machine-socials' ),
							),
						),
						'required'   => array( 'comment_id', 'message' ),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'data'    => array( 'type' => 'object' ),
							'error'   => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};
	}

	public function checkPermission( ?array $input = null ): bool|\WP_Error {
		return AccountAccess::permission( $input, static fn() => PublishAuthorization::can_publish() );
	}

	/**
	 * Parse a comment timestamp (ISO 8601 string or Unix seconds).
	 *
	 * @param mixed $timestamp Raw timestamp.
	 * @return int|null Unix seconds, or null when unparseable.
	 */
	public static function parseTimestamp( $timestamp ): ?int {
		if ( is_int( $timestamp ) || ( is_string( $timestamp ) && ctype_digit( $timestamp ) ) ) {
			$value = (int) $timestamp;
			// Meta webhook `time` values are seconds; tolerate milliseconds.
			return $value > 9999999999 ? (int) floor( $value / 1000 ) : ( $value > 0 ? $value : null );
		}
		if ( is_string( $timestamp ) && '' !== trim( $timestamp ) ) {
			$parsed = strtotime( $timestamp );
			return false === $parsed ? null : $parsed;
		}

		return null;
	}

	/**
	 * Whether a comment made at $comment_time is still inside the private-reply window.
	 *
	 * @param int      $comment_time Unix seconds.
	 * @param int|null $now          Current time (for tests).
	 */
	public static function isWithinWindow( int $comment_time, ?int $now = null ): bool {
		$now = $now ?? time();

		return ( $now - $comment_time ) <= self::REPLY_WINDOW_SECONDS;
	}

	public function execute( array $input ): array|\WP_Error {
		$auth = $this->resolveProvider( 'instagram', 'Instagram', false, InstagramAuth::class, (string) ( $input['account'] ?? '' ) );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		return $this->executeWithProvider( $input, $auth );
	}

	/** Send through a provider already authorized by the caller. */
	public function executeWithProvider( array $input, InstagramAuth $auth ): array|\WP_Error {
		$comment_id = sanitize_text_field( (string) ( $input['comment_id'] ?? '' ) );
		$message    = trim( sanitize_textarea_field( (string) ( $input['message'] ?? '' ) ) );

		if ( '' === $comment_id ) {
			return new \WP_Error( 'missing_param', 'comment_id is required', array( 'status' => 400 ) );
		}
		if ( '' === $message ) {
			return new \WP_Error( 'missing_param', 'message is required', array( 'status' => 400 ) );
		}
		if ( mb_strlen( $message ) > self::MAX_MESSAGE_LENGTH ) {
			$message = mb_substr( $message, 0, self::MAX_MESSAGE_LENGTH );
		}

		$page = $auth->get_page_context();
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$comment_time = self::parseTimestamp( $input['comment_timestamp'] ?? null );
		if ( null === $comment_time ) {
			$comment_time = $this->fetchCommentTimestamp( $comment_id, (string) $auth->get_valid_access_token() );
			if ( is_wp_error( $comment_time ) ) {
				return $comment_time;
			}
		}

		if ( ! self::isWithinWindow( $comment_time ) ) {
			return new \WP_Error(
				'instagram_private_reply_window_closed',
				sprintf(
					/* translators: %s: comment date. */
					__( 'Instagram private reply window closed: comments can only receive a private reply within 7 days (comment made %s).', 'data-machine-socials' ),
					gmdate( 'Y-m-d H:i', $comment_time ) . ' UTC'
				),
				array( 'status' => 400 )
			);
		}

		return $this->sendPrivateReply( $page['id'], $page['access_token'], $comment_id, $message );
	}

	/**
	 * Look up a comment's creation time from Graph.
	 *
	 * @return int|\WP_Error Unix seconds.
	 */
	private function fetchCommentTimestamp( string $comment_id, string $access_token ): int|\WP_Error {
		if ( '' === $access_token ) {
			return new \WP_Error( 'missing_auth', 'Instagram access token is unavailable; pass comment_timestamp explicitly.', array( 'status' => 401 ) );
		}

		$url    = self::GRAPH_API_URL . '/' . rawurlencode( $comment_id ) . '?' . http_build_query(
			array(
				'fields'       => 'id,timestamp',
				'access_token' => $access_token,
			)
		);
		$result = HttpClient::get(
			$url,
			array(
				'context' => 'Instagram Private Reply Comment Lookup',
				'timeout' => 30,
			)
		);
		$body   = isset( $result['data'] ) && is_string( $result['data'] ) ? json_decode( $result['data'], true ) : null;

		if ( empty( $result['success'] ) || ! is_array( $body ) || isset( $body['error'] ) ) {
			return new \WP_Error( 'api_error', ( is_array( $body ) ? ( $body['error']['message'] ?? null ) : null ) ?? ( $result['error'] ?? 'Failed to look up Instagram comment timestamp' ), array( 'status' => 500 ) );
		}

		$time = self::parseTimestamp( $body['timestamp'] ?? null );
		if ( null === $time ) {
			return new \WP_Error( 'api_error', 'Instagram comment timestamp is unavailable; pass comment_timestamp explicitly.', array( 'status' => 500 ) );
		}

		return $time;
	}

	private function sendPrivateReply( string $page_id, string $page_token, string $comment_id, string $message ): array|\WP_Error {
		$url = self::GRAPH_API_URL . '/' . rawurlencode( $page_id ) . '/messages';

		$result = HttpClient::post(
			$url,
			array(
				'context' => 'Instagram Private Reply',
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'recipient'    => array( 'comment_id' => $comment_id ),
						'message'      => array( 'text' => $message ),
						'access_token' => $page_token,
					)
				),
			)
		);

		$body = isset( $result['data'] ) && is_string( $result['data'] ) ? json_decode( $result['data'], true ) : null;

		if ( empty( $result['success'] ) || isset( $body['error'] ) ) {
			$graph_error = is_array( $body ) ? ( $body['error'] ?? null ) : null;

			return new \WP_Error(
				'api_error',
				( is_array( $graph_error ) ? ( $graph_error['message'] ?? null ) : null ) ?? ( $result['error'] ?? 'Failed to send Instagram private reply' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'success' => true,
			'data'    => array(
				'comment_id'   => $comment_id,
				'recipient_id' => (string) ( $body['recipient_id'] ?? '' ),
				'message_id'   => (string) ( $body['message_id'] ?? '' ),
				'text'         => $message,
			),
		);
	}
}
