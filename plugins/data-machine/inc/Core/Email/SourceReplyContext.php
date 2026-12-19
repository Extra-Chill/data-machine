<?php
/**
 * Trusted per-message context for publication replies.
 *
 * @package DataMachine\Core\Email
 */

namespace DataMachine\Core\Email;

defined( 'ABSPATH' ) || exit;

final class SourceReplyContext {

	public const ENGINE_KEY = 'email_source_reply';

	/** Determine whether an original message is unsafe to auto-reply to. */
	public static function skipReason( string $sender, string $mailbox, string|false $headers ): string {
		if ( 0 === strcasecmp( $sender, $mailbox ) ) {
			return 'source_mailbox_sender';
		}

		$local = strtolower( (string) strstr( $sender, '@', true ) );
		if ( preg_match( '/(?:no[._-]*reply|do[._-]*not[._-]*reply|mailer[._-]*daemon)/', $local ) ) {
			return 'no_reply_sender';
		}
		if ( false === $headers || '' === trim( $headers ) ) {
			return 'missing_headers';
		}

		$headers = preg_replace( '/\r?\n[ \t]+/', ' ', $headers );
		if ( preg_match_all( '/^Auto-Submitted:([^\r\n]*)/im', $headers, $values ) &&
			array_filter( $values[1], static fn ( string $value ): bool => 0 !== strcasecmp( trim( explode( ';', $value, 2 )[0] ), 'no' ) ) ) {
			return 'auto_submitted';
		}
		if ( preg_match( '/(?:^|[._+-])(?:list|bounce[s]?|notifications?|automated|bulk|newsletter|postmaster)(?:$|[._+\d-])/', $local ) &&
			preg_match( '/^(?:List-[\w-]+:|Precedence:[ \t]*(?:list|bulk|junk)\b)/im', $headers ) ) {
			return 'automated_list_sender';
		}
		return '';
	}

	/** Build a signed seed from actual email-fetch output, not AI tool arguments. */
	public static function fromFetch( array $item, string $auth_ref, array $principal ): array {
		$sender     = $item['metadata']['from'] ?? '';
		$message_id = trim( $item['metadata']['message_id'] ?? '' );
		if ( ! is_email( $sender ) || ! preg_match( '/\A<[^<>\s\x00-\x1f\x7f@]+@[^<>\s\x00-\x1f\x7f@]+>\z/', $message_id ) ) {
			return array();
		}

		return self::seal(
			array(
				'auth_ref'   => strtolower( trim( $auth_ref ) ),
				'message_id' => $message_id,
				'from'       => $sender,
				'subject'    => sanitize_text_field( $item['title'] ?? '' ),
				'skip'       => $item['metadata']['publication_reply_skip'] ?? 'missing_headers',
				'principal'  => $principal,
			),
			'fetch'
		);
	}

	/** Authenticate an intent written by Data Machine rather than a post/packet editor. */
	public static function open( mixed $envelope, string $scope ): array {
		if ( ! is_array( $envelope ) || ! is_array( $envelope['context'] ?? null ) || ! is_string( $envelope['signature'] ?? null ) ) {
			return array();
		}

		return hash_equals( self::signature( $envelope['context'], $scope ), $envelope['signature'] ) ? $envelope['context'] : array();
	}

	public static function seal( array $context, string $scope ): array {
		return array(
			'context'   => $context,
			'signature' => self::signature( $context, $scope ),
		);
	}

	private static function signature( array $context, string $scope ): string {
		return hash_hmac( 'sha256', 'datamachine-source-reply:' . get_current_blog_id() . ':' . $scope . ':' . wp_json_encode( $context, JSON_INVALID_UTF8_SUBSTITUTE ), wp_salt( 'auth' ) );
	}
}
