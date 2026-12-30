<?php
/** Internal IMAP mailbox operations. @package DataMachine\Core\Email */

namespace DataMachine\Core\Email;

defined( 'ABSPATH' ) || exit;

/** @internal */
trait ImapMailboxManagement {
	/**
	 * Delete an email from the IMAP server.
	 */
	public function delete( array $input, bool $batch ): array|\WP_Error {
		if ( $batch ) {
			return $this->batchDelete( $input );
		}

		$connection = $this->connect( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$uid = self::numericUid( $input['uid'] );
		if ( $uid <= 0 ) {
			imap_close( $connection );
			return new \WP_Error( 'email_message_invalid', 'Provide a positive numeric IMAP UID.', array( 'status' => 400 ) );
		}
		imap_delete( $connection, (string) $uid, FT_UID );
		imap_expunge( $connection );
		imap_close( $connection );

		return array(
			'success' => true,
			'message' => sprintf( 'Message UID %d deleted', $uid ),
		);
	}

	/**
	 * Move an email to a different folder.
	 */
	public function move( array $input, bool $batch ): array|\WP_Error {
		if ( $batch ) {
			return $this->batchMove( $input );
		}

		$connection = $this->connect( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$uid = self::numericUid( $input['uid'] );
		if ( $uid <= 0 ) {
			imap_close( $connection );
			return new \WP_Error( 'email_message_invalid', 'Provide a positive numeric IMAP UID.', array( 'status' => 400 ) );
		}
		$destination = $input['destination'];

		$moved = imap_mail_move( $connection, (string) $uid, $destination, CP_UID );
		if ( ! $moved ) {
			$error = (string) imap_last_error();
			imap_close( $connection );
			$message = MailboxEndpointPolicy::is_restricted( $this->credentials ) ? 'Move failed. Check the destination folder.' : 'Move failed: ' . $error;
			return new \WP_Error( 'email_move_failed', $message, array( 'status' => 400 ) );
		}

		imap_expunge( $connection );
		imap_close( $connection );

		return array(
			'success' => true,
			'message' => sprintf( 'Message UID %d moved to %s', $uid, $destination ),
		);
	}

	/**
	 * Set or clear a flag on an email.
	 */
	public function flag( array $input, bool $batch ): array|\WP_Error {
		if ( $batch ) {
			return $this->batchFlag( $input );
		}

		$connection = $this->connect( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$uid = self::numericUid( $input['uid'] );
		if ( $uid <= 0 ) {
			imap_close( $connection );
			return new \WP_Error( 'email_message_invalid', 'Provide a positive numeric IMAP UID.', array( 'status' => 400 ) );
		}
		$flag = '\\' . ucfirst( strtolower( $input['flag'] ) );

		$valid_flags = array( '\\Seen', '\\Flagged', '\\Answered', '\\Deleted', '\\Draft' );
		if ( ! in_array( $flag, $valid_flags, true ) ) {
			imap_close( $connection );
			return new \WP_Error( 'invalid_email_flag', 'Invalid flag. Valid flags: Seen, Flagged, Answered, Deleted, Draft', array( 'status' => 400 ) );
		}

		$action = $input['action'] ?? 'set';
		if ( 'clear' === $action ) {
			$result = imap_clearflag_full( $connection, (string) $uid, $flag, ST_UID );
		} else {
			$result = imap_setflag_full( $connection, (string) $uid, $flag, ST_UID );
		}

		imap_close( $connection );

		// @phpstan-ignore booleanNot.alwaysFalse (Older IMAP runtimes can return false.)
		if ( ! $result ) {
			return new \WP_Error( 'email_flag_failed', 'Failed to ' . $action . ' flag ' . $flag, array( 'status' => 400 ) );
		}

		return array(
			'success' => true,
			'message' => sprintf( 'Flag %s %s on UID %d', $flag, 'clear' === $action ? 'cleared' : 'set', $uid ),
		);
	}

	/**
	 * Test the IMAP connection with stored credentials.
	 */
	public function testConnection(): array|\WP_Error {
		$connection = $this->connect( 'INBOX', 'test' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$prefix = $this->mailboxString( '' );
		$check  = imap_check( $connection );
		$info   = array(
			'mailbox'   => $this->ref,
			'messages'  => $check->Nmsgs ?? 0,
			'recent'    => $check->Recent ?? 0,
			'connected' => true,
		);

		// List available folders.
		$folders     = imap_list( $connection, $prefix, '*' );
		$folder_list = array();
		if ( is_array( $folders ) ) {
			foreach ( $folders as $folder ) {
				$decoded_folder = imap_utf7_decode( $folder );
				$folder_list[]  = str_replace( $prefix, '', false === $decoded_folder ? $folder : $decoded_folder );
			}
		}
		$info['folders'] = $folder_list;

		imap_close( $connection );

		return array(
			'success'      => true,
			'message'      => sprintf( 'Connected to %s — %d messages in INBOX', $this->ref, $info['messages'] ),
			'mailbox_info' => $info,
		);
	}

	/**
	 * Unsubscribe from a mailing list using List-Unsubscribe headers.
	 *
	 * Priority order:
	 * 1. List-Unsubscribe-Post + URL → HTTP POST (RFC 8058 one-click)
	 * 2. URL without Post header → HTTP POST attempt, fall back to GET
	 * 3. mailto: → send email via wp_mail()
	 */
	public function unsubscribe( array $input, bool $batch ): array|\WP_Error {
		if ( $batch ) {
			return $this->batchUnsubscribe( $input );
		}

		$connection = $this->connect( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$uid = self::numericUid( $input['uid'] );
		if ( $uid <= 0 ) {
			imap_close( $connection );
			return new \WP_Error( 'email_message_invalid', 'Provide a positive numeric IMAP UID.', array( 'status' => 400 ) );
		}

		// Fetch raw headers.
		$raw_headers = imap_fetchheader( $connection, $uid, FT_UID );
		if ( empty( $raw_headers ) ) {
			imap_close( $connection );
			return new \WP_Error( 'email_headers_fetch_failed', 'Could not fetch message headers', array( 'status' => 400 ) );
		}

		$parsed = $this->parseUnsubscribeHeaders( $raw_headers );
		imap_close( $connection );

		if ( empty( $parsed['urls'] ) && empty( $parsed['mailto'] ) ) {
			return new \WP_Error( 'email_unsubscribe_header_not_found', 'No List-Unsubscribe header found in this message', array( 'status' => 400 ) );
		}

		// Try One-Click POST first (RFC 8058).
		$result = null;
		if ( $parsed['has_one_click'] && ! empty( $parsed['urls'] ) ) {
			$url    = $parsed['urls'][0];
			$result = $this->executeOneClickUnsubscribe( $url );
			if ( ! is_wp_error( $result ) ) {
				return $result;
			}
			// Fall through to other methods if POST failed.
		}

		// Try URL GET/POST.
		if ( ! empty( $parsed['urls'] ) ) {
			foreach ( $parsed['urls'] as $url ) {
				$result = $this->executeUrlUnsubscribe( $url );
				if ( ! is_wp_error( $result ) ) {
					return $result;
				}
			}
		}

		// Try mailto.
		if ( ! empty( $parsed['mailto'] ) ) {
			$result = $this->executeMailtoUnsubscribe( $parsed['mailto'] );
			if ( ! is_wp_error( $result ) ) {
				return $result;
			}
		}

		return $result ?? new \WP_Error( 'email_unsubscribe_no_method', 'No usable unsubscribe method was found', array( 'status' => 400 ) );
	}

	/**
	 * Batch unsubscribe: search → unsubscribe from unique senders.
	 *
	 * Deduplicates by sender — if you have 100 emails from linkedin.com,
	 * it only unsubscribes once using the most recent message's headers.
	 */
	private function batchUnsubscribe( array $input ): array|\WP_Error {
		$connection = $this->connect( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$search = $input['search'];
		$max    = (int) ( $input['max'] ?? 20 );

		$uids = imap_search( $connection, $search, SE_UID );
		if ( false === $uids || empty( $uids ) ) {
			imap_close( $connection );
			return array(
				'success'      => true,
				'message'      => 'No messages matching search criteria',
				'results'      => array(),
				'unsubscribed' => 0,
				'failed'       => 0,
				'no_header'    => 0,
			);
		}

		// Most recent first — we want the newest unsubscribe link per sender.
		$uids = array_reverse( $uids );

		// Deduplicate by sender — one unsubscribe per unique From address.
		$seen_senders = array();
		$to_process   = array();

		foreach ( $uids as $uid ) {
			if ( count( $to_process ) >= $max ) {
				break;
			}

			$msgno = imap_msgno( $connection, $uid );
			if ( 0 === $msgno ) {
				continue;
			}

			$header = imap_headerinfo( $connection, $msgno );
			if ( false === $header || empty( $header->from ) ) {
				continue;
			}

			$from   = $header->from[0];
			$sender = $from->mailbox . '@' . $from->host;

			if ( isset( $seen_senders[ $sender ] ) ) {
				continue;
			}

			$seen_senders[ $sender ] = true;

			// Fetch unsubscribe headers.
			$raw    = imap_fetchheader( $connection, $uid, FT_UID );
			$parsed = $this->parseUnsubscribeHeaders( false === $raw ? '' : $raw );

			$to_process[] = array(
				'uid'    => $uid,
				'sender' => $sender,
				'parsed' => $parsed,
			);
		}

		imap_close( $connection );

		// Now execute unsubscribes (connection closed — these are HTTP/mailto).
		$results      = array();
		$unsubscribed = 0;
		$failed       = 0;
		$no_header    = 0;

		foreach ( $to_process as $item ) {
			$parsed = $item['parsed'];

			// Per-sender outcomes remain part of the batch success payload.
			$has_method = ! empty( $parsed['urls'] ) || ! empty( $parsed['mailto'] );
			if ( ! $has_method ) {
				$results[] = array(
					'sender'  => $item['sender'],
					'success' => $has_method,
					'reason'  => 'no List-Unsubscribe header',
				);
				++$no_header;
				continue;
			}

			$result = null;

			// Try One-Click POST first.
			if ( $parsed['has_one_click'] && ! empty( $parsed['urls'] ) ) {
				$result = $this->executeOneClickUnsubscribe( $parsed['urls'][0] );
			}

			// Fall back to URL.
			if ( ( ! $result || is_wp_error( $result ) ) && ! empty( $parsed['urls'] ) ) {
				$result = $this->executeUrlUnsubscribe( $parsed['urls'][0] );
			}

			// Fall back to mailto.
			if ( ( ! $result || is_wp_error( $result ) ) && ! empty( $parsed['mailto'] ) ) {
				$result = $this->executeMailtoUnsubscribe( $parsed['mailto'] );
			}

			if ( $result && ! is_wp_error( $result ) ) {
				$results[] = array(
					'sender'  => $item['sender'],
					'success' => true,
					'method'  => $result['method'] ?? 'unknown',
				);
				++$unsubscribed;
			} else {
				$results[] = array(
					'sender'  => $item['sender'],
					'success' => null !== $result && ! is_wp_error( $result ),
					'reason'  => is_wp_error( $result ) ? $result->get_error_message() : 'all methods failed',
				);
				++$failed;
			}
		}

		return array(
			'success'      => true,
			'message'      => sprintf(
				'Processed %d senders: %d unsubscribed, %d failed, %d had no header',
				count( $to_process ),
				$unsubscribed,
				$failed,
				$no_header
			),
			'results'      => $results,
			'unsubscribed' => $unsubscribed,
			'failed'       => $failed,
			'no_header'    => $no_header,
		);
	}

	/**
	 * Parse List-Unsubscribe and List-Unsubscribe-Post headers.
	 *
	 * @param string $raw_headers Raw email headers.
	 * @return array Parsed data with urls, mailto, has_one_click.
	 */
	private function parseUnsubscribeHeaders( string $raw_headers ): array {
		$unsub_header = '';
		$post_header  = '';
		$collecting   = '';

		foreach ( explode( "\n", $raw_headers ) as $line ) {
			// Continuation line.
			if ( $collecting && preg_match( '/^\s/', $line ) ) {
				if ( 'unsub' === $collecting ) {
					$unsub_header .= ' ' . trim( $line );
				}
				if ( 'post' === $collecting ) {
					$post_header .= ' ' . trim( $line );
				}
				continue;
			}
			$collecting = '';

			if ( stripos( $line, 'List-Unsubscribe:' ) === 0 ) {
				$unsub_header = trim( substr( $line, 17 ) );
				$collecting   = 'unsub';
			}
			if ( stripos( $line, 'List-Unsubscribe-Post:' ) === 0 ) {
				$post_header = trim( substr( $line, 22 ) );
				$collecting  = 'post';
			}
		}

		// Decode MIME-encoded headers.
		if ( ! empty( $unsub_header ) ) {
			$unsub_header = imap_utf8( $unsub_header );
		}

		// Extract URLs and mailto from angle brackets.
		$urls   = array();
		$mailto = '';

		if ( preg_match_all( '/<([^>]+)>/', $unsub_header, $matches ) ) {
			foreach ( $matches[1] as $value ) {
				if ( strpos( $value, 'mailto:' ) === 0 ) {
					$mailto = $value;
				} elseif ( filter_var( $value, FILTER_VALIDATE_URL ) ) {
					$urls[] = $value;
				}
			}
		}

		$has_one_click = false !== stripos( $post_header, 'List-Unsubscribe=One-Click' );

		return array(
			'urls'          => $urls,
			'mailto'        => $mailto,
			'has_one_click' => $has_one_click,
			'raw'           => $unsub_header,
		);
	}

	/**
	 * RFC 8058 One-Click unsubscribe via HTTP POST.
	 */
	private function executeOneClickUnsubscribe( string $url ): array|\WP_Error {
		$response = wp_remote_post( $url, array(
			'body'    => 'List-Unsubscribe=One-Click',
			'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'email_unsubscribe_post_failed', 'POST failed: ' . $response->get_error_message(), array( 'status' => 502 ) );
		}

		$code = wp_remote_retrieve_response_code( $response );

		// 2xx = success. Some return 200, others 204.
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'success' => true,
				'message' => 'Unsubscribed via One-Click POST (HTTP ' . $code . ')',
				'method'  => 'one-click-post',
			);
		}

		return new \WP_Error( 'email_unsubscribe_post_http_error', 'One-Click POST returned HTTP ' . $code, array( 'status' => 502 ) );
	}

	/**
	 * Unsubscribe via URL (GET request).
	 */
	private function executeUrlUnsubscribe( string $url ): array|\WP_Error {
		$response = wp_remote_get( $url, array(
			'timeout'   => 15,
			'sslverify' => true,
		) );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'email_unsubscribe_get_failed', 'GET failed: ' . $response->get_error_message(), array( 'status' => 502 ) );
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( $code >= 200 && $code < 400 ) {
			return array(
				'success' => true,
				'message' => 'Unsubscribe request sent (HTTP ' . $code . ')',
				'method'  => 'url-get',
			);
		}

		return new \WP_Error( 'email_unsubscribe_get_http_error', 'URL request returned HTTP ' . $code, array( 'status' => 502 ) );
	}

	/**
	 * Unsubscribe via mailto: — send an email.
	 */
	private function executeMailtoUnsubscribe( string $mailto_uri ): array|\WP_Error {
		// Parse mailto:address?subject=...
		$parts   = wp_parse_url( $mailto_uri );
		$address = str_replace( 'mailto:', '', $parts['path'] ?? '' );

		if ( empty( $address ) || ! is_email( $address ) ) {
			return new \WP_Error( 'email_unsubscribe_invalid_mailto', 'Invalid mailto address: ' . $mailto_uri, array( 'status' => 400 ) );
		}

		$subject = '';
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			$subject = $query['subject'] ?? 'unsubscribe';
		}
		if ( ! is_string( $subject ) || '' === $subject ) {
			$subject = 'unsubscribe';
		}

		$headers     = array();
		$credentials = $this->credentials;
		$identity    = (string) ( $credentials['imap_user'] ?? '' );
		if ( is_email( $identity ) ) {
			$headers[] = 'From: ' . $identity;
			$headers[] = 'Reply-To: ' . $identity;
		}
		$sent = wp_mail( $address, $subject, 'unsubscribe', $headers );

		if ( $sent ) {
			return array(
				'success' => true,
				'message' => 'Unsubscribe email sent to ' . $address,
				'method'  => 'mailto',
			);
		}

		return new \WP_Error( 'email_unsubscribe_mail_failed', 'Failed to send unsubscribe email', array( 'status' => 500 ) );
	}

	/**
	 * Batch move: search → move all matches to destination.
	 */
	private function batchMove( array $input ): array|\WP_Error {
		$connection = $this->connect( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$search      = $input['search'];
		$destination = $input['destination'];
		$max         = (int) ( $input['max'] ?? 500 );

		$uids = imap_search( $connection, $search, SE_UID );
		if ( false === $uids || empty( $uids ) ) {
			imap_close( $connection );
			return array(
				'success'       => true,
				'message'       => 'No messages matching search criteria',
				'moved_count'   => 0,
				'total_matches' => 0,
			);
		}

		$total   = count( $uids );
		$to_move = array_slice( $uids, 0, $max );
		$moved   = 0;

		// Use comma-separated UID range for batch operation (much faster than per-message).
		$uid_set = implode( ',', $to_move );
		$result  = imap_mail_move( $connection, $uid_set, $destination, CP_UID );

		if ( $result ) {
			$moved = count( $to_move );
			imap_expunge( $connection );
		}

		imap_close( $connection );

		$message = sprintf( 'Moved %d messages to %s', $moved, $destination );
		if ( $total > $max ) {
			$message .= sprintf( ' (%d more remain — run again to continue)', $total - $max );
		}

		return array(
			'success'       => true,
			'message'       => $message,
			'moved_count'   => $moved,
			'total_matches' => $total,
		);
	}

	/**
	 * Batch flag: search → set/clear flag on all matches.
	 */
	private function batchFlag( array $input ): array|\WP_Error {
		$connection = $this->connect( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$search = $input['search'];
		$flag   = '\\' . ucfirst( strtolower( $input['flag'] ) );
		$action = $input['action'] ?? 'set';
		$max    = (int) ( $input['max'] ?? 500 );

		$valid_flags = array( '\\Seen', '\\Flagged', '\\Answered', '\\Deleted', '\\Draft' );
		if ( ! in_array( $flag, $valid_flags, true ) ) {
			imap_close( $connection );
			return new \WP_Error( 'invalid_email_flag', 'Invalid flag. Valid: Seen, Flagged, Answered, Deleted, Draft', array( 'status' => 400 ) );
		}

		$uids = imap_search( $connection, $search, SE_UID );
		if ( false === $uids || empty( $uids ) ) {
			imap_close( $connection );
			return array(
				'success'       => true,
				'message'       => 'No messages matching search criteria',
				'flagged_count' => 0,
				'total_matches' => 0,
			);
		}

		$total   = count( $uids );
		$to_flag = array_slice( $uids, 0, $max );
		$uid_set = implode( ',', $to_flag );

		if ( 'clear' === $action ) {
			imap_clearflag_full( $connection, $uid_set, $flag, ST_UID );
		} else {
			imap_setflag_full( $connection, $uid_set, $flag, ST_UID );
		}

		imap_close( $connection );

		$verb    = 'clear' === $action ? 'cleared' : 'set';
		$message = sprintf( '%s %s on %d messages', ucfirst( $verb ), $flag, count( $to_flag ) );
		if ( $total > $max ) {
			$message .= sprintf( ' (%d more remain)', $total - $max );
		}

		return array(
			'success'       => true,
			'message'       => $message,
			'flagged_count' => count( $to_flag ),
			'total_matches' => $total,
		);
	}

	/**
	 * Batch delete: search → delete all matches.
	 */
	private function batchDelete( array $input ): array|\WP_Error {
		$connection = $this->connect( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$search = $input['search'];
		$max    = (int) ( $input['max'] ?? 100 );

		$uids = imap_search( $connection, $search, SE_UID );
		if ( false === $uids || empty( $uids ) ) {
			imap_close( $connection );
			return array(
				'success'       => true,
				'message'       => 'No messages matching search criteria',
				'deleted_count' => 0,
				'total_matches' => 0,
			);
		}

		$total     = count( $uids );
		$to_delete = array_slice( $uids, 0, $max );
		$uid_set   = implode( ',', $to_delete );

		imap_delete( $connection, $uid_set, FT_UID );
		imap_expunge( $connection );
		imap_close( $connection );

		$message = sprintf( 'Deleted %d messages', count( $to_delete ) );
		if ( $total > $max ) {
			$message .= sprintf( ' (%d more remain — run again to continue)', $total - $max );
		}

		return array(
			'success'       => true,
			'message'       => $message,
			'deleted_count' => count( $to_delete ),
			'total_matches' => $total,
		);
	}
}
