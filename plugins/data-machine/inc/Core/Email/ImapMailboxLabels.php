<?php
/** Folder-scoped IMAP keyword labels. @package DataMachine\Core\Email */

namespace DataMachine\Core\Email;

defined( 'ABSPATH' ) || exit;

/** @internal */
trait ImapMailboxLabels {

	public function listLabels( array $input ): array|\WP_Error {
		$folder     = $input['folder'] ?? 'INBOX';
		$connection = $this->connectLabelFolder( $folder );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}
		imap_close( $connection );
		return array(
			'success' => true,
			'labels'  => array_values( $this->knownKeywords( $folder ) ),
		);
	}

	public function createLabel( array $input ): array|\WP_Error {
		$name = $input['label'];
		if ( ! self::validKeyword( $name ) ) {
			return self::invalidKeyword();
		}
		$folder     = $input['folder'] ?? 'INBOX';
		$connection = $this->connectLabelFolder( $folder );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}
		imap_close( $connection );
		return $this->rememberKeyword( $folder, $name );
	}

	/** IMAP has no standalone CREATE keyword command, so keep unused names locally. */
	private function rememberKeyword( string $folder, string $name ): array|\WP_Error {
		$labels = $this->knownKeywords( $folder );
		foreach ( $labels as $existing ) {
			if ( 0 === strcasecmp( $existing, $name ) ) {
				return array(
					'success' => true,
					'label'   => $existing,
				);
			}
		}
		$labels[] = $name;
		$key      = $this->labelOption( $folder );
		if ( ! update_option( $key, $labels, false ) && get_option( $key ) !== $labels ) {
			return new \WP_Error( 'email_label_save_failed', 'Could not save the IMAP keyword name.' );
		}
		return array(
			'success' => true,
			'label'   => $name,
		);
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
		return false === $matches && imap_errors()
			? new \WP_Error( 'email_label_search_failed', 'IMAP could not search the selected folder for labels.' )
			: (array) $matches;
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
			if ( $add ) {
				$saved = $this->rememberKeyword( $input['folder'] ?? 'INBOX', $name );
				if ( is_wp_error( $saved ) ) {
					return new \WP_Error( 'email_label_catalog_failed', 'The keyword was applied, but its name could not be saved in the local label list.' );
				}
			}
		}
		return array(
			'success'       => true,
			'labeled_count' => count( $uids ),
		);
	}

	private function knownKeywords( string $folder ): array {
		return (array) get_option( $this->labelOption( $folder ), array() );
	}

	private function labelOption( string $folder ): string {
		$folder   = 0 === strcasecmp( $folder, 'INBOX' ) ? 'INBOX' : $folder;
		$identity = array( $this->owner, $this->ref, $this->credentials['imap_host'], $this->credentials['imap_port'] ?? 993, $this->credentials['imap_user'], $folder );
		return 'datamachine_imap_labels_' . hash( 'sha256', (string) wp_json_encode( $identity ) );
	}

	private static function validKeyword( string $name ): bool {
		return 1 === preg_match( '/\A[a-z0-9][a-z0-9_.-]{0,62}\z/i', $name );
	}

	private static function invalidKeyword(): \WP_Error {
		return new \WP_Error( 'email_label_invalid', 'IMAP label names must be 1–63 letters, digits, dots, underscores, or hyphens and start with a letter or digit.', array( 'status' => 400 ) );
	}
}
