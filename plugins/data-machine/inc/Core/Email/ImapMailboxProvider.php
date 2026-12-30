<?php
/** Built-in IMAP/SMTP mailbox operations. @package DataMachine\Core\Email */

namespace DataMachine\Core\Email;

defined( 'ABSPATH' ) || exit;

final class ImapMailboxProvider implements MailboxProvider {
	use ImapMailboxFetch;
	use ImapMailboxManagement;
	use ImapMailboxForward;
	use ImapMailboxDrafts;
	use ImapMailboxLabels;

	public function __construct( private array $credentials, private string $ref, private array $owner ) {}

	private static function numericUid( int|string $uid ): int {
		return is_int( $uid ) || ctype_digit( $uid ) ? (int) $uid : 0;
	}

	private function mailboxString( string $folder, bool $forward = false ): string {
		$encryption = $this->credentials['imap_encryption'] ?? 'ssl';
		$flags      = match ( $encryption ) {
			'ssl'   => '/imap/ssl/validate-cert',
			'tls'   => '/imap/tls/validate-cert',
			default => $forward ? '/imap/tls/validate-cert' : '/imap/notls',
		};
		return sprintf( '{%s:%d%s}%s', $this->credentials['imap_host'], (int) ( $this->credentials['imap_port'] ?? 993 ), $flags, $folder );
	}

	/** Open only after account authorization and endpoint checks. */
	private function connect( string $folder, string $operation = '' ) {
		if ( ! function_exists( 'imap_open' ) ) {
			return match ( $operation ) {
				'fetch'   => new \WP_Error( 'email_imap_unavailable', 'PHP IMAP extension is required but not installed. Install php-imap and restart your web server.', array( 'status' => 400 ) ),
				'forward' => new \WP_Error( 'email_imap_unavailable', 'PHP IMAP extension is required for forwarding.' ),
				default   => new \WP_Error( 'email_imap_unavailable', 'PHP IMAP extension is not installed', array( 'status' => 400 ) ),
			};
		}
		$credentials = $this->credentials;
		$endpoint    = MailboxEndpointPolicy::check( $credentials, 'imap' );
		if ( is_wp_error( $endpoint ) ) {
			return $endpoint;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Connection errors are returned below.
		$connection = @imap_open( $this->mailboxString( $folder, 'forward' === $operation ), $credentials['imap_user'], $credentials['imap_password'] );
		if ( false !== $connection ) {
			return $connection;
		}
		if ( 'forward' === $operation ) {
			return new \WP_Error( 'email_imap_connection_failed', 'Could not connect to the source mailbox.' );
		}
		$prefix = 'test' === $operation ? 'Connection failed: ' : 'IMAP connection failed: ';
		return new \WP_Error( 'email_imap_connection_failed', MailboxEndpointPolicy::connection_error( $credentials, $prefix, (string) imap_last_error() ), array( 'status' => 400 ) );
	}

	public function send( array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error {
		return $this->deliver( $to, $subject, $body, $attachments, $options, 'email_send_failed' );
	}

	public function reply( array $to, string $subject, string $body, array $options ): array|\WP_Error {
		$result = $this->deliver( $to, $subject, $body, array(), $options, 'email_reply_failed' );
		if ( ! is_wp_error( $result ) && $options['save_sent_copy'] ) {
			$this->saveToSentFolder( $to, $subject, $body, $options['headers'] );
		}
		return $result;
	}

	private function deliver( array $to, string $subject, string $body, array $attachments, array $options, string $error_code ): array|\WP_Error {
		if ( ! empty( $this->credentials['smtp_host'] ) ) {
			return MailboxTransport::send( $this->credentials, $to, $subject, $body, $attachments, $options );
		}
		if ( wp_mail( $to, $subject, $body, $options['headers'], $attachments ) ) {
			return array( 'success' => true );
		}
		global $phpmailer;
		$error = $phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer && ! empty( $phpmailer->ErrorInfo )
			? $phpmailer->ErrorInfo : 'wp_mail() returned false';
		return new \WP_Error( $error_code, $error, array( 'status' => 400 ) );
	}

	/** Append the legacy synthetic reply copy, best-effort. */
	private function saveToSentFolder( array $to, string $subject, string $body, array $headers ): void {
		// Preserve the legacy Sent folder order for existing inboxes.
		foreach ( array( '[Gmail]/Sent Mail', 'Sent', 'Sent Items', 'INBOX.Sent' ) as $folder ) {
			$connection = $this->connect( $folder );
			if ( ! is_wp_error( $connection ) ) {
				break;
			}
		}
		if ( is_wp_error( $connection ) ) {
			return;
		}

		$from   = $this->credentials['imap_user'];
		$to_str = implode( ', ', $to );
		$date   = gmdate( 'r' );

		// Build the RFC822 message.
		$message  = "From: {$from}\r\n";
		$message .= "To: {$to_str}\r\n";
		$message .= "Subject: {$subject}\r\n";
		$message .= "Date: {$date}\r\n";

		foreach ( $headers as $header ) {
			if ( 0 === stripos( $header, 'From:' ) ) {
				continue;
			}
			$message .= $header . "\r\n";
		}

		$message .= "MIME-Version: 1.0\r\n";
		$message .= "\r\n";
		$message .= $body;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Sending already succeeded.
		@imap_append( $connection, $this->mailboxString( $folder ), $message, '\\Seen' );
		imap_close( $connection );
	}
}
