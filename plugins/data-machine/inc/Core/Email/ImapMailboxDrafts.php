<?php
/** Draft storage using the existing IMAP connection policy. @package DataMachine\Core\Email */

namespace DataMachine\Core\Email;

defined( 'ABSPATH' ) || exit;

/** @internal */
trait ImapMailboxDrafts {

	public function saveDraft( array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error {
		$mime = MailboxTransport::draftMime( $this->credentials, $to, $subject, $body, $attachments, $options );
		if ( is_wp_error( $mime ) ) {
			return $mime;
		}
		$folder = $this->credentials['drafts_folder'] ?? '';
		if ( '' === $folder ) {
			$inbox = $this->connect( 'INBOX' );
			if ( is_wp_error( $inbox ) ) {
				return $inbox;
			}
			$prefix  = $this->mailboxString( '' );
			$folders = imap_list( $inbox, $prefix, '*' );
			imap_close( $inbox );
			foreach ( array( 'Drafts', 'INBOX.Drafts', 'INBOX/Drafts' ) as $candidate ) {
				if ( in_array( $prefix . $candidate, (array) $folders, true ) ) {
					$folder = $candidate;
					break;
				}
			}
		}
		if ( '' === $folder || preg_match( '/[\x00\r\n{}]/', $folder ) ) {
			return new \WP_Error( 'email_drafts_folder_missing', 'Set drafts_folder to the Drafts folder used by your mail app.' );
		}
		$connection = $this->connect( $folder );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}
		try {
			return $this->appendDraft( $connection, $folder, $mime );
		} finally {
			imap_close( $connection );
		}
	}

	/** PHP exposes no APPENDUID. Identify the append by its unique Message-ID, never by sequence alone. */
	private function appendDraft( $connection, string $folder, array $mime ): array|\WP_Error {
		$mailbox = $this->mailboxString( $folder );
		$before  = imap_status( $connection, $mailbox, SA_UIDNEXT | SA_UIDVALIDITY );
		if ( empty( $before->uidnext ) || empty( $before->uidvalidity ) ) {
			return new \WP_Error( 'email_draft_uid_unsupported', 'The Drafts folder does not expose the UID status needed to identify the saved draft.' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Surface a generic error without server details.
		if ( ! @imap_append( $connection, $mailbox, $mime['raw_message'], '\\Draft' ) ) {
			return new \WP_Error( 'email_draft_append_failed', 'Could not save the draft. Check the Drafts folder before retrying.' );
		}
		// Synchronize the selected mailbox so the IMAP client sees newly appended messages.
		if ( imap_ping( $connection ) ) {
			$after = imap_status( $connection, $mailbox, SA_UIDNEXT | SA_UIDVALIDITY );
			$start = (int) $before->uidnext;
			$end   = (int) ( $after->uidnext ?? 0 ) - 1;
			if ( ( $after->uidvalidity ?? null ) === $before->uidvalidity && $end >= $start && $end - $start < 1000 ) {
				foreach ( (array) imap_fetch_overview( $connection, $start . ':' . $end, FT_UID ) as $row ) {
					if ( trim( $row->message_id ?? '' ) === $mime['message_id'] && ! empty( $row->uid ) ) {
						return array(
							'success' => true,
							'uid'     => (int) $row->uid,
							'folder'  => $folder,
						);
					}
				}
			}
		}
		return new \WP_Error( 'email_draft_uid_unknown', 'The draft was appended, but its UID could not be confirmed. Check Drafts before retrying.' );
	}
}
