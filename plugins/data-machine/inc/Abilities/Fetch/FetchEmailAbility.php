<?php
/**
 * Fetch Email Ability
 *
 * Abilities API primitive for retrieving emails from an IMAP inbox.
 * Pure data retrieval — no dedup, no pipeline context.
 *
 * Supports three modes:
 * - List mode (headers_only=true): fast header-only fetch for browsing
 * - Detail mode (uid=N): fetch a single message with full body
 * - Full mode (default): fetch messages with bodies (pipeline use)
 *
 * Works with any IMAP provider (Gmail, Outlook, Fastmail, self-hosted, etc.)
 * and needs no PHP IMAP extension.
 *
 * @package DataMachine\Abilities\Fetch
 */

namespace DataMachine\Abilities\Fetch;

use DataMachine\Abilities\Email\EmailMailboxPermission;
use DataMachine\Core\Email\ImapMailbox;
use DataMachine\Core\Email\SourceReplyContext;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FilesystemHelper;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;
use DataMachine\Abilities\Fetch\Traits\HasApplyKeywordSearch;
use DataMachine\Abilities\Fetch\Traits\HasApplyKeywordExclusion;

defined( 'ABSPATH' ) || exit;

class FetchEmailAbility {
	use HasApplyKeywordSearch;
	use HasApplyKeywordExclusion;
	use EmailMailboxPermission;

	private const KEYWORD_SCAN_LIMIT = 500;

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbilities();
		self::$registered = true;
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/fetch-email',
				array(
					'label'               => __( 'Fetch Emails', 'data-machine' ),
					'description'         => __( 'Retrieve emails from an IMAP inbox', 'data-machine' ),
					'category'            => 'datamachine-fetch',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array(),
						'properties' => array(
							'auth_ref'             => array(
								'type'        => 'string',
								'default'     => 'email_imap:default',
								'description' => __( 'Non-secret mailbox auth ref', 'data-machine' ),
							),
							'folder'               => array(
								'type'        => 'string',
								'default'     => 'INBOX',
								'description' => __( 'Mail folder to fetch from', 'data-machine' ),
							),
							'search_criteria'      => array(
								'anyOf'       => array(
									array( 'type' => 'string' ),
									array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
								),
								'default'     => 'UNSEEN',
								'description' => __( 'IMAP search string (UNSEEN, ALL, FROM "x", SINCE "1-Mar-2026"), or a list of strings whose results are merged (OR)', 'data-machine' ),
							),
							'max_messages'         => array(
								'type'        => 'integer',
								'default'     => 10,
								'description' => __( 'Maximum number of messages to retrieve', 'data-machine' ),
							),
							'offset'               => array(
								'type'        => 'integer',
								'default'     => 0,
								'description' => __( 'Number of messages to skip (for pagination)', 'data-machine' ),
							),
							'search'               => array(
								'type'        => 'string',
								'default'     => '',
								'description' => __( 'Comma-separated keywords; a message matches if its subject or body contains any of them', 'data-machine' ),
							),
							'exclude_keywords'     => array(
								'type'        => 'string',
								'default'     => '',
								'description' => __( 'Comma-separated keywords; a message is skipped if its subject or body contains any of them', 'data-machine' ),
							),
							'uid'                  => array(
								'type'        => 'integer',
								'default'     => 0,
								'description' => __( 'Fetch a single message by UID (detail mode)', 'data-machine' ),
							),
							'headers_only'         => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => __( 'Fetch headers only (fast list mode — no body parsing)', 'data-machine' ),
							),
							'mark_as_read'         => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => __( 'Mark fetched messages as read', 'data-machine' ),
							),
							'download_attachments' => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => __( 'Download email attachments to local storage', 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'data'    => array(
								'type'       => 'object',
								'properties' => array(
									'items'         => array( 'type' => 'array' ),
									'count'         => array( 'type' => 'integer' ),
									'total_matches' => array( 'type' => 'integer' ),
									'offset'        => array( 'type' => 'integer' ),
									'has_more'      => array( 'type' => 'boolean' ),
								),
							),
							'error'   => array( 'type' => 'string' ),
							'logs'    => array( 'type' => 'array' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Permission callback.
	 *
	 * @param mixed $input Normalized ability input.
	 * @return bool True if user has permission.
	 */
	public function checkPermission( $input = null ): bool {
		$normalized = is_array( $input ) ? $input : array();
		return $this->authorizeMailboxRef( $input, $this->mailboxOperations( $this->normalizeConfig( $normalized ) ) );
	}

	private function mailboxOperations( array $config ): array {
		$operations = array( 'read' );
		if ( empty( $config['uid'] ) && ! empty( $config['search_criteria'] ) ) {
			$operations[] = 'search';
		}
		if ( $config['mark_as_read'] ) {
			$operations[] = 'organize';
		}
		return $operations;
	}

	/**
	 * Execute email fetch.
	 *
	 * Three modes:
	 * - uid > 0: fetch single message (detail view)
	 * - headers_only: fast header scan (list view)
	 * - default: fetch with bodies (pipeline mode)
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error Result with items or an error.
	 */
	public function execute( array $input ): array|\WP_Error {
		return $this->executeWithContext( $input, array() );
	}

	public function executeWithContext( array $input, array $context ): array|\WP_Error {
		$config     = $this->normalizeConfig( $input );
		$operations = $this->mailboxOperations( $config );
		$auth       = $this->getAuthProvider();
		if ( ! $auth ) {
			return new \WP_Error( 'email_imap_not_configured', 'Email IMAP provider is not registered.', array( 'status' => 400 ) );
		}
		$resolved = empty( $context )
			? $auth->resolve_mailbox( $config['auth_ref'], $operations )
			: $auth->resolve_mailbox_for_principal( $config['auth_ref'], $operations, $context );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$config                              = array_merge( $config, $resolved['credentials'] );
		$config['capture_publication_reply'] = ! empty( $context );

		return ImapMailbox::with(
			$resolved['credentials'],
			(string) $config['folder'],
			fn( ImapMailbox $mailbox ): array|\WP_Error => $this->fetchFrom( $mailbox, $config )
		);
	}

	/**
	 * Fetch the requested messages from an open mailbox.
	 *
	 * @param ImapMailbox $mailbox Open mailbox.
	 * @param array       $config  Normalized config with credentials.
	 * @return array|\WP_Error
	 */
	private function fetchFrom( ImapMailbox $mailbox, array $config ): array|\WP_Error {
		$logs = array();

		// Single message fetch by UID (detail mode).
		if ( ! empty( $config['uid'] ) ) {
			$uid  = (int) $config['uid'];
			$item = $this->fetchMessage( $mailbox, $uid, $config );
			if ( null === $item ) {
				return new \WP_Error( 'email_message_not_found', 'Message UID ' . $uid . ' not found', array( 'status' => 400 ) );
			}
			if ( $config['mark_as_read'] ) {
				$mailbox->flag( array( $uid ), '\\Seen' );
			}

			return array(
				'success' => true,
				'data'    => array(
					'items'         => array( $item ),
					'count'         => 1,
					'total_matches' => 1,
					'offset'        => 0,
					'has_more'      => false,
				),
				'logs'    => $logs,
			);
		}

		$offset    = max( 0, (int) $config['offset'] );
		$max       = (int) $config['max_messages'];
		$uids      = $this->searchUids( $mailbox, $config['search_criteria'] );
		$selection = $this->selectUids( $mailbox, $uids, $config, $offset, $max, $logs );

		$items = array();
		foreach ( $selection['uids'] as $uid ) {
			$item = $config['headers_only']
				? $this->fetchHeaders( $mailbox, $uid )
				: $this->fetchMessage( $mailbox, $uid, $config );
			if ( null !== $item ) {
				$items[] = $item;
			}
		}

		// Mark as read if requested.
		if ( $config['mark_as_read'] && ! empty( $items ) ) {
			$mailbox->flag( $selection['uids'], '\\Seen' );
			$logs[] = array(
				'level'   => 'info',
				'message' => sprintf( 'Email Fetch: Marked %d messages as read', count( $items ) ),
			);
		}

		if ( ! empty( $uids ) ) {
			$logs[] = array(
				'level'   => 'info',
				'message' => sprintf(
					'Email Fetch: Retrieved %d of %d messages (offset %d)',
					count( $items ),
					$selection['total_matches'],
					$offset
				),
			);
		}

		return array(
			'success' => true,
			'data'    => array(
				'items'         => $items,
				'count'         => count( $items ),
				'total_matches' => $selection['total_matches'],
				'offset'        => empty( $uids ) ? 0 : $offset,
				'has_more'      => $selection['has_more'],
			),
			'logs'    => $logs,
		);
	}

	/**
	 * Run one search per criteria string and merge the UIDs newest first.
	 *
	 * @param ImapMailbox     $mailbox  Open mailbox.
	 * @param string|string[] $criteria One criteria string or a list of OR'd alternatives.
	 * @return int[] Unique UIDs, newest first.
	 */
	private function searchUids( ImapMailbox $mailbox, string|array $criteria ): array {
		$uids = array();
		foreach ( (array) $criteria as $single ) {
			$uids = array_merge( $uids, $mailbox->search( (string) $single ) );
		}

		$uids = array_values( array_unique( $uids ) );
		// UIDs increase with arrival order within a folder.
		rsort( $uids, SORT_NUMERIC );

		return $uids;
	}

	/**
	 * Pick the page of UIDs to fetch, applying keyword filters before the cap.
	 *
	 * Without keywords this is plain pagination and fetches nothing extra.
	 * With keywords it walks UIDs newest first, decides on the subject when it
	 * can, reads the body text (peek, no attachments) only when it must, and
	 * stops once the requested page is filled or the scan limit is reached.
	 *
	 * @param ImapMailbox $mailbox Open mailbox.
	 * @param int[]    $uids       Candidate UIDs, newest first.
	 * @param array    $config     Normalized config.
	 * @param int      $offset     Page offset.
	 * @param int      $max        Page size.
	 * @param array    $logs       Log entries, appended by reference.
	 * @return array{uids: int[], total_matches: int, has_more: bool}
	 */
	private function selectUids( ImapMailbox $mailbox, array $uids, array $config, int $offset, int $max, array &$logs ): array {
		$include = trim( (string) ( $config['search'] ?? '' ) );
		$exclude = trim( (string) ( $config['exclude_keywords'] ?? '' ) );

		if ( '' === $include && '' === $exclude ) {
			$total = count( $uids );
			return array(
				'uids'          => array_slice( $uids, $offset, max( 0, $max ) ),
				'total_matches' => $total,
				'has_more'      => ( $offset + $max ) < $total,
			);
		}

		$needed  = $offset + max( 1, $max );
		$limit   = (int) self::KEYWORD_SCAN_LIMIT;
		$scanned = 0;
		$matched = array();

		foreach ( $uids as $uid ) {
			if ( $scanned >= $limit || count( $matched ) >= $needed ) {
				break;
			}
			++$scanned;

			if ( $this->messageMatchesKeywords( $mailbox, $uid, $include, $exclude ) ) {
				$matched[] = $uid;
			}
		}

		$unscanned = $scanned < count( $uids );
		if ( $unscanned && $scanned >= $limit && count( $matched ) < $needed ) {
			$logs[] = array(
				'level'   => 'warning',
				'message' => sprintf( 'Email Fetch: keyword scan stopped at the %d-message limit; narrow the search criteria or timeframe to reach older matches', $limit ),
			);
		}

		return array(
			'uids'          => array_slice( $matched, $offset, max( 0, $max ) ),
			// Lower bound when the scan stopped early.
			'total_matches' => count( $matched ),
			'has_more'      => $unscanned || count( $matched ) > $offset + $max,
		);
	}

	/**
	 * Decide whether one message passes the include/exclude keyword filters.
	 *
	 * Subject first; the body text is only read when the subject cannot decide.
	 *
	 * @param ImapMailbox $mailbox Open mailbox.
	 * @param int      $uid        Message UID.
	 * @param string   $include_keywords Comma-separated include keywords (OR).
	 * @param string   $exclude    Comma-separated exclude keywords.
	 * @return bool
	 */
	private function messageMatchesKeywords( ImapMailbox $mailbox, int $uid, string $include_keywords, string $exclude ): bool {
		$headers = $this->fetchHeaders( $mailbox, $uid );
		if ( null === $headers ) {
			return false;
		}

		$subject = (string) ( $headers['title'] ?? '' );
		if ( $this->applyKeywordExclusion( $subject, $exclude ) ) {
			return false;
		}

		// Subject already includes a keyword and there is no body exclusion to check.
		if ( '' === $exclude && '' !== $include_keywords && $this->applyKeywordSearch( $subject, $include_keywords ) ) {
			return true;
		}

		$text = $subject . ' ' . $this->fetchBody( $mailbox, $uid, $mailbox->parts( $uid ) );

		return $this->applyKeywordSearch( $text, $include_keywords ) && ! $this->applyKeywordExclusion( $text, $exclude );
	}

	/**
	 * Fetch headers only for a message (fast list mode).
	 *
	 * No body, structure or attachments.
	 *
	 * @param ImapMailbox $mailbox Open mailbox.
	 * @param int         $uid     Message UID.
	 * @return array|null Header data or null when the message is gone.
	 */
	private function fetchHeaders( ImapMailbox $mailbox, int $uid ): ?array {
		$summary = $mailbox->summary( $uid );
		if ( null === $summary ) {
			return null;
		}

		return array(
			'title'    => $summary['subject'],
			'content'  => '',
			'metadata' => $this->messageMetadata( $uid, $summary ) + array( 'size' => $summary['size'] ),
		);
	}

	/**
	 * Metadata shared by the list and detail views.
	 *
	 * @param int   $uid     Message UID.
	 * @param array $summary Result of ImapMailbox::summary().
	 * @return array
	 */
	private function messageMetadata( int $uid, array $summary ): array {
		return array(
			'uid'               => $uid,
			'message_id'        => $summary['message_id'],
			'item_identifier'   => $summary['message_id'],
			'from'              => $summary['from'],
			'from_name'         => $summary['from_name'],
			// Bulk mailers commonly send From a shared mailer address while
			// Reply-To names the real person, so replies should prefer it.
			'reply_to'          => is_email( $summary['reply_to'] ) ? $summary['reply_to'] : '',
			'to'                => $summary['to'],
			'date'              => $summary['date'],
			'original_date_gmt' => $summary['date'],
			'seen'              => $summary['seen'],
			'flagged'           => $summary['flagged'],
			'in_reply_to'       => $summary['in_reply_to'],
		);
	}

	/**
	 * Fetch a single message with full body by UID.
	 *
	 * @param ImapMailbox $mailbox Open mailbox.
	 * @param int         $uid     Message UID.
	 * @param array       $config  Fetch configuration.
	 * @return array|null Message data or null when the message is gone.
	 */
	private function fetchMessage( ImapMailbox $mailbox, int $uid, array $config ): ?array {
		$summary = $mailbox->summary( $uid );
		if ( null === $summary ) {
			return null;
		}

		$parts            = $mailbox->parts( $uid );
		$attachments      = $this->findAttachments( $parts );
		$downloaded_files = array();
		$skipped_count    = 0;

		if ( $config['download_attachments'] ) {
			foreach ( $attachments as $attachment ) {
				$file_info = $this->downloadAttachment( $mailbox, $uid, $attachment );
				if ( null === $file_info ) {
					++$skipped_count;
					do_action(
						'datamachine_log',
						'warning',
						'Email attachment download failed',
						array(
							'uid'         => $uid,
							'filename'    => $attachment->getName(),
							'part_number' => $attachment->getMimeId(),
						)
					);
					continue;
				}
				$downloaded_files[] = $file_info;
			}
		}

		$metadata = $this->messageMetadata( $uid, $summary ) + array(
			'has_attachments'  => ! empty( $attachments ),
			'attachment_count' => count( $attachments ),
			'references'       => $summary['references'],
		);

		// Only retain the loop-prevention decision, not the raw headers.
		if ( ! empty( $config['capture_publication_reply'] ) && is_email( $summary['from'] ) ) {
			$metadata['publication_reply_skip'] = SourceReplyContext::skipReason(
				$summary['from'],
				$config['imap_user'],
				$mailbox->raw_headers( $uid ),
				$metadata['reply_to']
			);
		}

		// Expose every downloaded attachment under metadata.files so callers
		// that need access to attachments beyond the first can read them.
		// file_info stays as the first attachment for backward compatibility
		// with the FetchHandler pipeline contract (one file_info per item).
		if ( ! empty( $downloaded_files ) ) {
			$metadata['files'] = $downloaded_files;
		}
		if ( $skipped_count > 0 ) {
			$metadata['attachments_skipped'] = $skipped_count;
		}

		$item = array(
			'title'    => $summary['subject'],
			'content'  => $this->fetchBody( $mailbox, $uid, $parts ),
			'metadata' => $metadata,
		);

		if ( ! empty( $downloaded_files ) ) {
			$item['file_info'] = $downloaded_files[0];
		}

		return $item;
	}

	/**
	 * Fetch message body in UTF-8, preferring plain text.
	 *
	 * @param ImapMailbox        $mailbox Open mailbox.
	 * @param int                $uid     Message UID.
	 * @param \Horde_Mime_Part[] $parts   Parts of the message.
	 * @return string Message body text.
	 */
	private function fetchBody( ImapMailbox $mailbox, int $uid, array $parts ): string {
		foreach ( array( 'text/plain', 'text/html' ) as $type ) {
			foreach ( $parts as $part ) {
				if ( $type !== $part->getType() || 'attachment' === $part->getDisposition() ) {
					continue;
				}
				$text = $mailbox->download( $uid, $part );
				$text = ImapMailbox::utf8( $text, $part->getCharset() ) ?? mb_scrub( $text, 'UTF-8' );
				if ( '' !== trim( $text ) ) {
					// Keep words apart where the HTML only separated them with a new block.
					return 'text/html' === $type
						? wp_strip_all_tags( (string) preg_replace( '#<(?:br|/p|/div|/h[1-6]|/li|/tr|/td)\b[^>]*>#i', "$0\n", $text ) )
						: $text;
				}
			}
		}

		return '';
	}

	/**
	 * Named attachments at the top level of a message.
	 *
	 * Files nested deeper are mostly images shown inside the HTML body.
	 *
	 * @param \Horde_Mime_Part[] $parts Parts of the message.
	 * @return \Horde_Mime_Part[]
	 */
	private function findAttachments( array $parts ): array {
		return array_values( array_filter(
			$parts,
			static fn( \Horde_Mime_Part $part ): bool => ! empty( $part->getName() ) && ! str_contains( (string) $part->getMimeId(), '.' )
		) );
	}

	/**
	 * Download an attachment to temp storage.
	 */
	private function downloadAttachment( ImapMailbox $mailbox, int $uid, \Horde_Mime_Part $attachment ): ?array {
		$contents = $mailbox->download( $uid, $attachment );
		if ( '' === $contents ) {
			return null;
		}

		$target_dir = ( new DirectoryManager() )->get_email_attachments_directory();

		if ( ! file_exists( $target_dir ) ) {
			wp_mkdir_p( $target_dir );
		}

		$safe_filename = sanitize_file_name( (string) $attachment->getName() );
		$file_path     = $target_dir . '/' . wp_unique_filename( $target_dir, $safe_filename );

		if ( ! FilesystemHelper::put_private_contents( $file_path, $contents ) ) {
			return null;
		}

		return array(
			'file_path' => $file_path,
			'filename'  => basename( $file_path ),
			'mime_type' => $attachment->getType(),
			'file_size' => strlen( $contents ),
		);
	}

	/**
	 * Normalize input configuration with defaults.
	 */
	private function normalizeConfig( array $input ): array {
		$defaults = array(
			'auth_ref'             => 'email_imap:default',
			'folder'               => 'INBOX',
			'search_criteria'      => 'UNSEEN',
			'max_messages'         => 10,
			'offset'               => 0,
			'uid'                  => 0,
			'headers_only'         => false,
			'mark_as_read'         => false,
			'download_attachments' => false,
			'search'               => '',
			'exclude_keywords'     => '',
		);

		return array_merge( $defaults, $input );
	}

	private function getAuthProvider(): ?EmailAuth {
		$providers = apply_filters( 'datamachine_auth_providers', array() );
		$auth      = $providers['email_imap'] ?? null;
		return $auth instanceof EmailAuth ? $auth : null;
	}
}
