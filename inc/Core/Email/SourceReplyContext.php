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

	/** Address a publication reply goes to: a valid Reply-To, else From. */
	public static function recipient( string $from, string $reply_to = '' ): string {
		$reply_to = trim( $reply_to );
		return '' !== $reply_to && is_email( $reply_to ) ? $reply_to : $from;
	}

	/**
	 * Determine whether an original message is unsafe to auto-reply to.
	 *
	 * Address checks run against the address actually being replied to
	 * (Reply-To when valid, else From). Header-based checks still consider
	 * From, since bulk mailers mark automation on the sending address.
	 */
	public static function skipReason( string $from, string $mailbox, string|false $headers, string $reply_to = '' ): string {
		$recipient = self::recipient( $from, $reply_to );
		if ( 0 === strcasecmp( $recipient, $mailbox ) ) {
			return 'source_mailbox_sender';
		}

		$local = self::localPart( $recipient );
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
		if ( preg_match( '/^(?:List-[\w-]+:|Precedence:[ \t]*(?:list|bulk|junk)\b)/im', $headers ) ) {
			foreach ( array_unique( array( self::localPart( $from ), $local ) ) as $candidate ) {
				if ( preg_match( '/(?:^|[._+-])(?:list|bounce[s]?|notifications?|automated|bulk|newsletter|postmaster)(?:$|[._+\d-])/', $candidate ) ) {
					return 'automated_list_sender';
				}
			}
		}
		return '';
	}

	private static function localPart( string $address ): string {
		return strtolower( (string) strstr( $address, '@', true ) );
	}

	/** Build a signed seed from actual email-fetch output, not AI tool arguments. */
	public static function fromFetch( array $item, string $auth_ref, array $principal ): array {
		$sender     = $item['metadata']['from'] ?? '';
		$reply_to   = self::recipient( $sender, $item['metadata']['reply_to'] ?? '' );
		$message_id = trim( $item['metadata']['message_id'] ?? '' );
		if ( ! is_email( $sender ) || ! preg_match( '/\A<[^<>\s\x00-\x1f\x7f@]+@[^<>\s\x00-\x1f\x7f@]+>\z/', $message_id ) ) {
			return array();
		}

		return self::seal(
			array(
				'auth_ref'   => strtolower( trim( $auth_ref ) ),
				'message_id' => $message_id,
				'from'       => $sender,
				'reply_to'   => $reply_to === $sender ? '' : $reply_to,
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
