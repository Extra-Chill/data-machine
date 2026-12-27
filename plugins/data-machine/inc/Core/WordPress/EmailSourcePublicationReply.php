<?php
/**
 * Send an opt-in threaded reply when an email-sourced post is published.
 *
 * @package DataMachine\Core\WordPress
 */

namespace DataMachine\Core\WordPress;

use DataMachine\Abilities\Email\EmailAbilities;
use DataMachine\Core\Email\SourceReplyContext;
use DataMachine\Core\EngineData;

defined( 'ABSPATH' ) || exit;

final class EmailSourcePublicationReply {

	/** Resolve the opt-in intent from the fetched packet and publish-step settings. */
	public static function prepare( EngineData $engine, array $settings ): array {
		if ( ! filter_var( $settings['reply_to_email_source'] ?? false, FILTER_VALIDATE_BOOLEAN ) || 'email' !== $engine->get( 'source_type' ) ) {
			return array();
		}

		$context = SourceReplyContext::open( $engine->get( SourceReplyContext::ENGINE_KEY ), 'fetch' );
		if ( ! $context || $engine->get( 'item_identifier' ) !== $context['message_id'] ) {
			self::log( 'info', 'Skipped email source publication reply', 0, 'missing_source_context' );
			return array();
		}

		$context['reply_auth_ref'] = strtolower( sanitize_text_field( $settings['email_source_reply_auth_ref'] ?? '' ) );
		$context['body_template']  = sanitize_textarea_field( $settings['email_source_reply_body'] ?? '' );
		return $context;
	}

	/** Persist post-bound provenance, then catch publication that occurred during insertion. */
	public static function store( int $post_id, array $context ): void {
		$envelope = SourceReplyContext::seal( $context, 'post:' . $post_id );
		if ( ! add_post_meta( $post_id, PostTracking::EMAIL_SOURCE_REPLY_META_KEY, wp_slash( $envelope ), true ) ) {
			self::log( 'warning', 'Could not store email source reply provenance', $post_id, 'meta_write_failed' );
			return;
		}

		// wp_insert_post() has already emitted transition_post_status for an
		// immediately published post. Pending/future posts use the hook below.
		$post = get_post( $post_id );
		if ( $post && 'publish' === $post->post_status ) {
			self::onTransition( 'publish', 'new', $post );
		}
	}

	public static function onTransition( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		$post_id  = $post->ID;
		$envelope = get_post_meta( $post_id, PostTracking::EMAIL_SOURCE_REPLY_META_KEY, true );
		if ( empty( $envelope ) || ! empty( $envelope['claimed'] ) || 'publish' !== get_post_status( $post_id ) ) {
			return;
		}
		$context = SourceReplyContext::open( $envelope, 'post:' . $post_id );
		if ( ! $context ) {
			self::log( 'warning', 'Skipped email source publication reply', $post_id, 'invalid_provenance' );
			return;
		}

		// Compare-and-swap the existing meta row (rather than racing to add a
		// unique post meta key, which has no unique database constraint).
		$claimed            = $envelope;
		$claimed['claimed'] = true;
		if ( ! update_post_meta( $post_id, PostTracking::EMAIL_SOURCE_REPLY_META_KEY, wp_slash( $claimed ), $envelope ) ) {
			return;
		}

		if ( '' !== $context['skip'] ) {
			self::log( 'info', 'Skipped email source publication reply', $post_id, $context['skip'] );
			return;
		}

		$url = get_permalink( $post_id );
		if ( ! $url ) {
			self::log( 'warning', 'Skipped email source publication reply', $post_id, 'missing_permalink' );
			return;
		}

		$template = $context['body_template'];
		if ( ! $template ) {
			$template = __( 'Thank you. Your submission was covered here: {post_url}', 'data-machine' );
		}
		if ( ! str_contains( $template, '{post_url}' ) ) {
			$template .= "\n\n{post_url}";
		}
		$body = strtr(
			$template,
			array(
				'{post_url}'   => $url,
				'{post_title}' => $post->post_title,
				'{site_name}'  => get_bloginfo( 'name' ),
			)
		);

		try {
			$result = ( new EmailAbilities() )->executePublicationReply(
				array(
					'auth_ref'     => $context['reply_auth_ref'] ? $context['reply_auth_ref'] : $context['auth_ref'],
					'to'           => SourceReplyContext::recipient( $context['from'], $context['reply_to'] ?? '' ),
					'subject'      => str_starts_with( strtolower( $context['subject'] ), 're:' ) ? $context['subject'] : 'Re: ' . $context['subject'],
					'body'         => $body,
					'content_type' => 'text/plain',
					'in_reply_to'  => $context['message_id'],
				),
				$context['principal']
			);
		} catch ( \Throwable $error ) {
			// Never retry automatically: the transport may have already sent.
			self::log( 'warning', 'Email source publication reply failed', $post_id, 'transport_exception' );
			return;
		}

		if ( is_wp_error( $result ) ) {
			$reason = (string) $result->get_error_code();
			if ( 'email_reply_mailbox_sender' === $reason ) {
				self::log( 'info', 'Skipped email source publication reply', $post_id, $reason );
				return;
			}
			self::log( 'warning', 'Email source publication reply failed', $post_id, $reason );
		}
	}

	private static function log( string $level, string $message, int $post_id, string $reason ): void {
		do_action(
			'datamachine_log',
			$level,
			$message,
			array(
				'post_id' => $post_id,
				'reason'  => $reason,
			)
		);
	}
}
