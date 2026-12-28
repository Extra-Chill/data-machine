<?php
/** Forward original message content and every attachment from an authorized inbox. */

namespace DataMachine\Abilities\Email;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;
use DataMachine\Core\Email\ImapMailbox;
use DataMachine\Core\Email\MailboxTransport;

defined( 'ABSPATH' ) || exit;

final class ForwardEmailAbility {

	use EmailMailboxPermission;

	private const MAX_BYTES = 20971520;

	public function __construct() {
		AbilityRegistration::on_abilities_api_init( function (): void {
			wp_register_ability( 'datamachine/email-forward', array(
				'label'               => __( 'Forward Email', 'data-machine' ),
				'description'         => __( 'Forward one original email and all its attachments using the source mailbox SMTP identity. Preserve an original.eml copy and avoid duplicate delivery.', 'data-machine' ),
				'category'            => 'datamachine-email',
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'auth_ref', 'uid', 'to' ),
					'properties'           => array(
						'auth_ref' => array( 'type' => 'string' ),
						'uid'      => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'folder'   => array(
							'type'    => 'string',
							'default' => 'INBOX',
						),
						'to'       => array( 'type' => 'string' ),
						'body'     => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array( 'show_in_rest' => true ),
			) );
		} );
	}

	public function checkPermission( $input = null ): bool {
		return $this->authorizeMailboxRef( $input, array( 'read', 'send' ), new EmailAuth() );
	}

	public function execute( array $input ): array|\WP_Error {
		if ( ! $this->checkPermission() ) {
			return new \WP_Error( 'email_forward_forbidden', 'Email forwarding is not authorized.', array( 'status' => 403 ) );
		}
		$to = array_map( 'trim', explode( ',', $input['to'] ?? '' ) );
		if ( count( $to ) > 10 || count( array_filter( $to, static fn( string $email ): bool => false !== is_email( $email ) ) ) !== count( $to ) || (int) ( $input['uid'] ?? 0 ) <= 0 ) {
			return new \WP_Error( 'email_forward_invalid', 'Provide a message UID and valid recipients.' );
		}
		$mailbox = ( new EmailAuth() )->resolve_mailbox( $input['auth_ref'] ?? '', array( 'read', 'send' ) );
		if ( is_wp_error( $mailbox ) ) {
			return $mailbox;
		}
		$config = $mailbox['credentials'];
		if ( empty( $config['smtp_host'] ) || empty( $config['smtp_user'] ) || empty( $config['smtp_password'] ) ) {
			return new \WP_Error( 'email_smtp_required', 'Configure SMTP for the source mailbox before forwarding.' );
		}
		$folder = $input['folder'] ?? 'INBOX';
		if ( ! is_string( $folder ) || preg_match( '/[\r\n\x00{}]/', $folder ) || ! preg_match( '/^[a-z0-9.-]+$/i', $config['imap_host'] ) ) {
			return new \WP_Error( 'email_folder_invalid', 'Invalid mailbox folder or host.' );
		}
		// Forwarding never uses an unencrypted connection.
		$config['imap_encryption'] = 'ssl' === ( $config['imap_encryption'] ?? 'ssl' ) ? 'ssl' : 'tls';

		return ImapMailbox::with(
			$config,
			$folder,
			fn( ImapMailbox $inbox ): array|\WP_Error => $this->forward( $inbox, array( 'credentials' => $config ) + $mailbox, $input, $to )
		);
	}

	/**
	 * Read the whole message once, send it on and save a copy in the Sent folder.
	 *
	 * @param ImapMailbox $inbox   Open folder holding the message.
	 * @param array       $mailbox Resolved mailbox.
	 * @param array       $input   Ability input.
	 * @param string[]    $to      Recipients.
	 */
	private function forward( ImapMailbox $inbox, array $mailbox, array $input, array $to ): array|\WP_Error {
		$config  = $mailbox['credentials'];
		$uid     = (int) $input['uid'];
		$message = $inbox->summary( $uid );
		if ( null === $message || $message['size'] > self::MAX_BYTES ) {
			return new \WP_Error( 'email_message_invalid', 'Message not found or exceeds the 20 MiB forwarding limit.' );
		}
		$original = $inbox->raw_message( $uid );
		if ( '' === $original || strlen( $original ) > self::MAX_BYTES ) {
			return new \WP_Error( 'email_message_read_failed', 'The complete original email could not be read.' );
		}
		$parts = $this->collectParts( $original );
		if ( is_wp_error( $parts ) ) {
			return $parts;
		}
		$original_id = $message['message_id'];
		sort( $to );
		$identity = wp_json_encode( array( $mailbox['owner'], $mailbox['ref'], $to, $original_id, hash( 'sha256', $original ) ) );
		if ( false === $identity ) {
			return new \WP_Error( 'email_forward_identity_invalid', 'Original message identity could not be encoded.' );
		}
		$key      = 'datamachine_email_forward_' . hash( 'sha256', $identity );
		$previous = get_option( $key );
		if ( is_array( $previous ) && 'sent' === ( $previous['status'] ?? '' ) ) {
			return array(
				'success'           => true,
				'already_forwarded' => true,
				'message_id'        => $previous['message_id'],
				'auth_ref'          => $mailbox['ref'],
			);
		}
		if ( ! add_option( $key, array(
			'status'     => 'sending',
			'started_at' => gmdate( 'c' ),
		), '', false ) ) {
			return new \WP_Error( 'email_forward_outcome_unknown', 'This email is already being forwarded or a previous delivery outcome needs verification.' );
		}
		$sender  = '' !== $message['from_name'] ? sprintf( '%s <%s>', $message['from_name'], $message['from'] ) : $message['from'];
		$date    = \Horde_Mime_Headers::parseHeaders( $original )->toArray()['Date'] ?? '';
		$date    = is_string( $date ) ? $date : '';
		$intro   = (string) ( $input['body'] ?? '' );
		$summary = sprintf( "\n\n---------- Forwarded message ----------\nFrom: %s\nDate: %s\nSubject: %s\n\n", $sender, $date, $message['subject'] );
		$html    = '' !== $parts['html'];
		$body    = $html ? '<pre>' . esc_html( $intro . $summary ) . '</pre>' . $parts['html'] : $intro . $summary . $parts['plain'];
		$result  = MailboxTransport::send( $config, $to, 'Fwd: ' . $message['subject'], $body, $parts['attachments'], array(
			'content_type' => $html ? 'text/html' : 'text/plain',
			'alt_body'     => $intro . $summary . $parts['plain'],
		) );
		if ( is_wp_error( $result ) ) {
			update_option( $key, array(
				'status'     => 'unknown',
				'started_at' => gmdate( 'c' ),
			), false );
			return $result;
		}
		update_option( $key, array(
			'status'     => 'sent',
			'message_id' => $result['message_id'],
		), false );
		return array(
			'success'           => true,
			'auth_ref'          => $mailbox['ref'],
			'source_message_id' => $original_id,
			'message_id'        => $result['message_id'],
			'attachment_count'  => count( $parts['attachments'] ),
			// Reported separately: the message was delivered either way.
			'sent_copy_saved'   => $inbox->append( array( $config['sent_folder'] ?? 'Sent' ), $result['raw_message'] ),
			'delivery'          => 'accepted_by_smtp',
		);
	}

	/**
	 * Text, HTML and every file of a message, including inline images, plus the original itself.
	 *
	 * @param string $original Raw message.
	 * @return array{plain:string,html:string,attachments:array}|\WP_Error
	 */
	private function collectParts( string $original ): array|\WP_Error {
		$text        = array(
			'plain' => '',
			'html'  => '',
		);
		$attachments = array();
		foreach ( ImapMailbox::leaves( \Horde_Mime_Part::parseMessage( $original ) ) as $part ) {
			$data          = (string) $part->getContents();
			$name          = (string) $part->getName();
			$filename      = '' !== $name ? sanitize_file_name( $name ) : '';
			$subtype       = $part->getSubType();
			$is_attachment = '' !== $filename || 'attachment' === $part->getDisposition();
			if ( ! $is_attachment && in_array( $part->getType(), array( 'text/plain', 'text/html' ), true ) ) {
				$decoded = ImapMailbox::utf8( $data, $part->getCharset() );
				if ( null === $decoded ) {
					return new \WP_Error( 'email_charset_invalid', 'Original message character encoding could not be preserved.' );
				}
				$text[ 'html' === $subtype ? 'html' : 'plain' ] .= $decoded;
				continue;
			}
			$attachments[] = array(
				'filename'   => '' !== $filename ? $filename : 'attachment-' . $part->getMimeId() . '.' . ( 'message/rfc822' === $part->getType() ? 'eml' : $subtype ),
				'mime_type'  => $part->getType(),
				'data'       => $data,
				'content_id' => 'inline' === $part->getDisposition() ? trim( (string) $part->getContentId(), '<>' ) : '',
			);
		}
		$attachments[] = array(
			'filename'  => 'original.eml',
			'mime_type' => 'message/rfc822',
			'data'      => $original,
		);
		return array(
			'plain'       => $text['plain'],
			'html'        => $text['html'],
			'attachments' => $attachments,
		);
	}
}
