<?php
/** SMTP delivery using one authorized inbox, independent of site-wide mail hooks. */

namespace DataMachine\Core\Email;

defined( 'ABSPATH' ) || exit;

final class MailboxTransport {
	/** Attachments may be local paths or in-memory MIME parts from the source message. */
	public static function send( array $credentials, array $to, string $subject, string $body, array $attachments = array(), array $options = array() ): array|\WP_Error {
		if ( empty( $credentials['smtp_host'] ) || empty( $credentials['smtp_user'] ) || empty( $credentials['smtp_password'] ) ) {
			return new \WP_Error( 'email_smtp_required', 'Configure SMTP on this mailbox to send from its authenticated identity.' );
		}
		if ( ! in_array( $credentials['smtp_encryption'] ?? 'tls', array( 'ssl', 'tls' ), true ) ) {
			return new \WP_Error( 'email_tls_required', 'SMTP delivery requires TLS or SSL.' );
		}
		$endpoint = MailboxEndpointPolicy::check( $credentials, 'smtp' );
		if ( is_wp_error( $endpoint ) ) {
			return $endpoint;
		}
		foreach ( $attachments as $index => $attachment ) {
			if ( is_string( $attachment ) ) {
				$resolved = AttachmentPathPolicy::resolve( $attachment );
				if ( is_wp_error( $resolved ) ) {
					return $resolved;
				}
				$attachments[ $index ] = $resolved;
			}
		}
		$mailer = self::mailer();
		try {
			$mailer->isSMTP();
			$mailer->Host       = $credentials['smtp_host'];
			$mailer->Port       = (int) ( $credentials['smtp_port'] ?? 587 );
			$mailer->SMTPSecure = $credentials['smtp_encryption'] ?? 'tls';
			$mailer->SMTPAuth   = true;
			$mailer->Username   = $credentials['smtp_user'];
			$mailer->Password   = $credentials['smtp_password'];
			$mailer->Timeout    = 30;
			self::compose( $mailer, $credentials, $to, $subject, $body, $attachments, $options );
			if ( ! $mailer->send() ) {
				return new \WP_Error( 'email_smtp_failed', 'SMTP delivery failed. Check the destination before retrying.' );
			}
			return array(
				'success'     => true,
				'message_id'  => $mailer->getLastMessageID(),
				'raw_message' => $mailer->getSentMIMEMessage(),
			);
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'email_smtp_failed', 'SMTP delivery failed. Check the mailbox credentials and destination before retrying.' );
		} finally {
			$mailer->smtpClose();
		}
	}

	/** Serialize locally. Do not invoke WordPress mail hooks or any delivery transport. */
	public static function draftMime( array $credentials, array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error {
		try {
			$mailer = self::mailer();
			// SMTP mode gives canonical CRLF and a complete MIME message; preSend does not connect.
			$mailer->isSMTP();
			$mailer->AllowEmpty = true;
			if ( ! empty( $options['bcc'] ) ) {
				// SMTP serialization normally omits Bcc. A private draft must retain it.
				$mailer->addCustomHeader( 'Bcc', $options['bcc'] );
				unset( $options['bcc'] );
			}
			self::compose( $mailer, $credentials, $to, $subject, $body, $attachments, $options );
			if ( $mailer->preSend() ) {
				return array(
					'message_id'  => $mailer->getLastMessageID(),
					'raw_message' => $mailer->getSentMIMEMessage(),
				);
			}
		} catch ( \Throwable $error ) {
			unset( $error ); // Do not expose local paths or message contents.
		}
		return new \WP_Error( 'email_draft_mime_failed', 'Could not compose the draft and its attachments.' );
	}

	private static function mailer(): \PHPMailer\PHPMailer\PHPMailer {
		if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ) {
			foreach ( array( 'Exception', 'PHPMailer', 'SMTP' ) as $class ) {
				// @phpstan-ignore constant.notFound (WordPress defines WPINC during bootstrap.)
				require_once ABSPATH . WPINC . '/PHPMailer/' . $class . '.php';
			}
		}
		return new \PHPMailer\PHPMailer\PHPMailer( true );
	}

	private static function compose( \PHPMailer\PHPMailer\PHPMailer $mailer, array $credentials, array $to, string $subject, string $body, array $attachments, array $options ): void {
		$mailer->CharSet = 'UTF-8';
		$mailer->setFrom( $credentials['imap_user'], $credentials['display_name'] ?? '' );
		$mailer->addReplyTo( $credentials['imap_user'] );
		foreach ( $to as $address ) {
			$mailer->addAddress( $address );
		}
		foreach ( array(
			'cc'  => 'addCC',
			'bcc' => 'addBCC',
		) as $key => $method ) {
			foreach ( array_filter( array_map( 'trim', explode( ',', $options[ $key ] ?? '' ) ) ) as $address ) {
				$mailer->$method( $address );
			}
		}
		$mailer->Subject = $subject;
		$mailer->isHTML( 'text/html' === ( $options['content_type'] ?? 'text/plain' ) );
		$mailer->Body    = $body;
		$mailer->AltBody = $options['alt_body'] ?? '';
		foreach ( $attachments as $attachment ) {
			if ( is_string( $attachment ) ) {
				$mailer->addAttachment( $attachment );
			} elseif ( ! empty( $attachment['content_id'] ) ) {
				$mailer->addStringEmbeddedImage( $attachment['data'], $attachment['content_id'], $attachment['filename'], 'base64', $attachment['mime_type'] );
			} else {
				$mailer->addStringAttachment( $attachment['data'], $attachment['filename'], 'base64', $attachment['mime_type'] );
			}
		}
		foreach ( array( 'In-Reply-To', 'References', 'Auto-Submitted' ) as $header ) {
			if ( ! empty( $options[ $header ] ) ) {
				$mailer->addCustomHeader( $header, $options[ $header ] );
			}
		}
	}
}
