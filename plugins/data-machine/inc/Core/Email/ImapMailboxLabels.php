<?php
/** Folder-scoped IMAP keyword labels. @package DataMachine\Core\Email */

namespace DataMachine\Core\Email;

defined( 'ABSPATH' ) || exit;

/** @internal */
trait ImapMailboxLabels {

	/** IMAP servers do not reliably report their keywords, so a list here would be incomplete. */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- MailboxProvider signature.
	public function listLabels( array $input ): \WP_Error {
		return self::noCatalog();
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- MailboxProvider signature.
	public function createLabel( array $input ): \WP_Error {
		return self::noCatalog();
	}

	public function label( array $input, bool $batch ): array|\WP_Error {
		$name = $input['label'];
		if ( ! self::validKeyword( $name ) ) {
			return self::invalidKeyword();
		}
		$connection = $this->connectLabelFolder( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}
		try {
			return $this->storeKeyword( $connection, $input, $batch );
		} finally {
			imap_close( $connection );
		}
	}

	private function connectLabelFolder( string $folder ) {
		if ( '' === $folder || preg_match( '/[\x00\r\n{}]/', $folder ) ) {
			return new \WP_Error( 'email_label_folder_invalid', 'Provide a valid IMAP folder name.', array( 'status' => 400 ) );
		}
		return $this->connect( $folder );
	}

	/** Distinguish no matches from an IMAP error (both return false). */
	private function keywordSearch( $connection, string $criteria ): array|\WP_Error {
		imap_errors();
		$matches = imap_search( $connection, $criteria, SE_UID );
		if ( false !== $matches ) {
			return $matches;
		}
		return imap_errors() ? new \WP_Error( 'email_label_search_failed', 'IMAP could not search the selected folder for labels.' ) : array();
	}

	private function storeKeyword( $connection, array $input, bool $batch ): array|\WP_Error {
		if ( $batch ) {
			$matches = $this->keywordSearch( $connection, $input['search'] );
			if ( is_wp_error( $matches ) ) {
				return $matches;
			}
			$uids = array_slice( array_reverse( $matches ), 0, max( 1, min( 100, (int) ( $input['max'] ?? 100 ) ) ) );
		} else {
			$uid = self::numericUid( $input['uid'] );
			if ( $uid <= 0 || ! imap_msgno( $connection, $uid ) ) {
				return new \WP_Error( 'email_message_invalid', 'Provide an existing positive numeric UID in this folder.', array( 'status' => 400 ) );
			}
			$uids = array( $uid );
		}
		if ( $uids ) {
			$name = $input['label'];
			$add  = 'add' === $input['action'];
			$list = implode( ',', $uids );
			imap_errors();
			// ext-imap reports true even when the server rejects STORE; check errors and state.
			if ( $add ) {
				imap_setflag_full( $connection, $list, $name, ST_UID );
			} else {
				imap_clearflag_full( $connection, $list, $name, ST_UID );
			}
			$errors = imap_errors();
			$tagged = $this->keywordSearch( $connection, 'KEYWORD ' . $name );
			if ( $errors || is_wp_error( $tagged ) || ( $add ? array_diff( $uids, $tagged ) : array_intersect( $uids, $tagged ) ) ) {
				return new \WP_Error( 'email_label_store_failed', 'The server did not confirm the keyword change. Check that the folder supports writable IMAP keywords.' );
			}
		}
		return array(
			'success'       => true,
			'labeled_count' => count( $uids ),
		);
	}

	private static function noCatalog(): \WP_Error {
		return new \WP_Error( 'email_label_list_unsupported', 'IMAP mailboxes have no label list. Labels need no setup: add one to a message by name.', array( 'status' => 400 ) );
	}

	private static function validKeyword( string $name ): bool {
		return 1 === preg_match( '/\A[a-z0-9][a-z0-9_.-]{0,62}\z/i', $name );
	}

	private static function invalidKeyword(): \WP_Error {
		return new \WP_Error( 'email_label_invalid', 'IMAP label names must be 1–63 letters, digits, dots, underscores, or hyphens and start with a letter or digit.', array( 'status' => 400 ) );
	}
}
