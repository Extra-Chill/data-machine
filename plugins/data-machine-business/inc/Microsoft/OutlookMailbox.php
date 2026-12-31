<?php
/** Microsoft Graph implementation of the core mailbox contract. @package DataMachineBusiness */

namespace DataMachineBusiness\Microsoft;

use DataMachine\Abilities\Fetch\Traits\HasApplyKeywordExclusion;
use DataMachine\Abilities\Fetch\Traits\HasApplyKeywordSearch;
use DataMachine\Core\Email\AttachmentPathPolicy;
use DataMachine\Core\Email\MailboxProvider;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FilesystemHelper;

defined( 'ABSPATH' ) || exit;

final class OutlookMailbox implements MailboxProvider {

	use HasApplyKeywordSearch;
	use HasApplyKeywordExclusion;

	private const FIELDS           = 'id,subject,from,toRecipients,replyTo,receivedDateTime,internetMessageId,isRead,flag,hasAttachments';
	private const ATTACHMENT_LIMIT = 3 * 1024 * 1024;

	public function __construct( private GraphClient $graph, private array $mailbox ) {}

	private function message_path( string $uid ): string {
		return '/me/messages/' . rawurlencode( $uid );
	}

	private function folder_id( string $folder ): string {
		return match ( strtolower( $folder ) ) {
			'inbox', 'archive', 'drafts', 'outbox' => strtolower( $folder ),
			'sent', 'sent items' => 'sentitems',
			'trash', 'deleted items' => 'deleteditems',
			'spam', 'junk', 'junk email' => 'junkemail',
			default => $folder,
		};
	}

	private function messages_path( string $folder ): string {
		return '*' === $folder ? '/me/messages' : '/me/mailFolders/' . rawurlencode( $this->folder_id( $folder ) ) . '/messages';
	}

	public function fetch( array $input ): array|\WP_Error {
		$uid    = (string) $input['uid'];
		$offset = max( 0, (int) $input['offset'] );
		$limit  = max( 1, min( 100, (int) $input['max_messages'] ) );
		if ( '' !== $uid && '0' !== $uid ) {
			$one = $this->graph->request( 'GET', $this->message_path( $uid ), array(
				'$select' => self::FIELDS . ',internetMessageHeaders' . ( $input['headers_only'] ? '' : ',body' ),
			) );
			if ( is_wp_error( $one ) ) {
				return $one;
			}
			$selected = array( $one );
			$total    = 1;
			$offset   = 0;
		} else {
			$matching = $this->select_messages( $input, $offset, $limit + 1 );
			if ( is_wp_error( $matching ) ) {
				return $matching;
			}
			$selected = array_slice( $matching['rows'], 0, $limit );
			$total    = $matching['total'];
		}
		$items = array();
		foreach ( $selected as $message ) {
			$item = $this->item( $message, $input );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$items[] = $item;
		}
		return array(
			'success' => true,
			'logs'    => array(),
			'data'    => array(
				'items'         => $items,
				'count'         => count( $items ),
				'total_matches' => $total,
				'offset'        => $offset,
				'has_more'      => $total > $offset + count( $items ),
			),
		);
	}

	private function select_messages( array $input, int $offset, int $limit ): array|\WP_Error {
		$criteria = $input['search_criteria'] ?? 'ALL';
		$include  = $input['search'] ?? '';
		$search   = MailSearch::compile( $criteria, $include );
		if ( is_wp_error( $search ) ) {
			return $search;
		}
		$predicate  = $search['matches'];
		$exclude    = $input['exclude_keywords'] ?? '';
		$needs_body = empty( $input['headers_only'] ) || $include || $exclude || preg_match( '/\b(?:BODY|TEXT)\b/i', implode( ' ', (array) $criteria ) );
		$query      = array(
			'$select' => self::FIELDS . ',internetMessageHeaders' . ( $needs_body ? ',body' : '' ),
			'$top'    => 50,
		) + $search['query'];
		$rows       = array();
		$total      = 0;
		$result     = $this->graph->walk( $this->messages_path( $input['folder'] ?? 'INBOX' ), $query,
			function ( array $row ) use ( $predicate, $include, $exclude, &$total, &$rows, $offset, $limit ): bool {
				$row = self::normalize_body( $row );
				if ( $predicate( $row ) ) {
					$text = ( $row['subject'] ?? '' ) . ' ' . ( $row['body']['content'] ?? '' );
					if ( $this->applyKeywordSearch( $text, $include ) && ! $this->applyKeywordExclusion( $text, $exclude ) ) {
						if ( $total >= $offset ) {
							$rows[] = $row;
						}
						++$total;
					}
				}
				return count( $rows ) < $limit;
			}
		);
		return is_wp_error( $result ) ? $result : array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	private static function normalize_body( array $row ): array {
		if ( 'html' === strtolower( $row['body']['contentType'] ?? '' ) ) {
			$row['body']['content']     = html_entity_decode( wp_strip_all_tags( $row['body']['content'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$row['body']['contentType'] = 'text';
		}
		return $row;
	}

	private function item( array $row, array $input ): array|\WP_Error {
		$row = self::normalize_body( $row );
		$uid = $row['id'] ?? '';
		if ( ! is_string( $uid ) || '' === $uid ) {
			return new \WP_Error( 'microsoft_message_id', 'Microsoft Graph did not return a message ID.' );
		}
		$headers  = $this->headers( $row );
		$id       = $row['internetMessageId'] ?? '';
		$date     = $row['receivedDateTime'] ?? '';
		$metadata = array(
			'uid'               => $uid,
			'message_id'        => $id,
			'item_identifier'   => '' === $id ? $uid : $id,
			'from'              => $row['from']['emailAddress']['address'] ?? '',
			'from_name'         => $row['from']['emailAddress']['name'] ?? '',
			'to'                => $row['toRecipients'][0]['emailAddress']['address'] ?? '',
			'reply_to'          => $row['replyTo'][0]['emailAddress']['address'] ?? '',
			'date'              => $date,
			'original_date_gmt' => $date,
			'seen'              => (bool) ( $row['isRead'] ?? false ),
			'flagged'           => 'flagged' === ( $row['flag']['flagStatus'] ?? '' ),
			'has_attachments'   => (bool) ( $row['hasAttachments'] ?? false ),
			'in_reply_to'       => $headers['in-reply-to'] ?? '',
			'references'        => $headers['references'] ?? '',
		);
		$files    = array();
		if ( ! empty( $input['download_attachments'] ) ) {
			$files = $this->download( $uid );
			if ( is_wp_error( $files ) ) {
				return $files;
			}
			$metadata['attachment_count'] = count( $files );
			$metadata['has_attachments']  = ! empty( $files );
			$metadata['files']            = $files;
		}
		if ( ! empty( $input['mark_as_read'] ) ) {
			$result = $this->graph->request( 'PATCH', $this->message_path( $uid ), array(), array( 'isRead' => true ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$metadata['seen'] = true;
		}
		return array(
			'title'    => $row['subject'] ?? '',
			'content'  => ! empty( $input['headers_only'] ) ? '' : ( $row['body']['content'] ?? '' ),
			'metadata' => $metadata,
		) + ( $files ? array( 'file_info' => $files[0] ) : array() );
	}

	private function download( string $uid ): array|\WP_Error {
		$path        = $this->message_path( $uid ) . '/attachments';
		$attachments = array();
		$result      = $this->graph->walk( $path, array( '$select' => 'id,name,size,contentType' ), static function ( array $row ) use ( &$attachments ): bool {
			$attachments[] = $row;
			return count( $attachments ) <= 30;
		} );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( count( $attachments ) > 30 || array_sum( array_column( $attachments, 'size' ) ) > 20 * 1024 * 1024 ) {
			return new \WP_Error( 'microsoft_attachment_limit', 'Outlook download is limited to 30 attachments and 20 MiB per message.' );
		}
		$files       = array();
		$total_bytes = 0;
		foreach ( $attachments as $attachment ) {
			if ( '#microsoft.graph.referenceAttachment' === ( $attachment['@odata.type'] ?? '' ) ) {
				return new \WP_Error( 'microsoft_reference_attachment', 'Outlook cloud references cannot be downloaded as file attachments.' );
			}
			$bytes = $this->graph->request( 'GET', $path . '/' . rawurlencode( $attachment['id'] ) . '/$value', array(), null, true );
			if ( is_wp_error( $bytes ) ) {
				return $bytes;
			}
			$total_bytes += strlen( $bytes );
			if ( $total_bytes > 20 * 1024 * 1024 ) {
				return new \WP_Error( 'microsoft_attachment_limit', 'Outlook download is limited to 20 MiB per message.' );
			}
			$directory = ( new DirectoryManager() )->get_email_attachments_directory();
			$name      = sanitize_file_name( $attachment['name'] ?? '' );
			$file      = $directory . '/' . wp_unique_filename( $directory, '' !== $name ? $name : 'attachment.bin' );
			if ( ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) || ! FilesystemHelper::put_private_contents( $file, $bytes ) ) {
				return new \WP_Error( 'microsoft_attachment_save', 'Could not write an Outlook attachment to private storage.' );
			}
			$files[] = array(
				'file_path' => $file,
				'filename'  => basename( $file ),
				'file_size' => strlen( $bytes ),
				'mime_type' => $attachment['contentType'] ?? 'application/octet-stream',
			);
		}
		return $files;
	}

	public function send( array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error {
		$message = $this->compose( $to, $subject, $body, $options );
		$files   = $this->attachment_payloads( $attachments );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		if ( $files ) {
			$message['attachments'] = $files;
		}
		foreach ( $options['headers'] ?? array() as $header ) {
			if ( str_starts_with( $header, 'Reply-To: ' ) ) {
				$message['replyTo'] = self::recipients( substr( $header, 10 ) );
			}
		}
		return $this->delivery( $this->graph->request( 'POST', '/me/sendMail', array(), array( 'message' => $message ) ) );
	}

	private function attachment_payloads( array $attachments ): array|\WP_Error {
		$files       = array();
		$bytes_total = 0;
		foreach ( $attachments as $attachment ) {
			$path = AttachmentPathPolicy::resolve( $attachment );
			if ( is_wp_error( $path ) ) {
				return $path;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Authorized local attachment, with a bounded read.
			$bytes = file_get_contents( $path, false, null, 0, self::ATTACHMENT_LIMIT );
			if ( false === $bytes || $bytes_total + strlen( $bytes ) >= self::ATTACHMENT_LIMIT ) {
				return new \WP_Error( 'microsoft_attachment_too_large', 'Outlook supports less than 3 MiB of attachments per message here.' );
			}
			$bytes_total += strlen( $bytes );
			$files[]      = self::file_attachment( basename( $path ), 'application/octet-stream', $bytes );
		}
		return $files;
	}

	public function reply( array $to, string $subject, string $body, array $options ): array|\WP_Error {
		$original = (string) ( $options['In-Reply-To'] ?? '' );
		if ( '' === $original || ! empty( $options['Auto-Submitted'] ) ) {
			return new \WP_Error( 'microsoft_reply_unsupported', 'Outlook replies need the original Message-ID and cannot set the Auto-Submitted header.' );
		}
		$uid = $this->original_uid( $original );
		return is_wp_error( $uid ) ? $uid : $this->delivery( $this->graph->request( 'POST', $this->message_path( $uid ) . '/reply', array(), array(
			'message' => $this->compose( $to, $subject, $body, $options ),
		) ) );
	}

	private function original_uid( string $original ): string|\WP_Error {
		$uid    = '';
		$result = $this->graph->walk( '/me/messages', array(
			'$filter' => "internetMessageId eq '" . str_replace( "'", "''", $original ) . "'",
			'$select' => 'id',
			'$top'    => 1,
		), static function ( array $row ) use ( &$uid ): bool {
			$uid = $row['id'] ?? '';
			return false;
		} );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( '' === $uid ) {
			return new \WP_Error( 'microsoft_reply_not_found', 'The original Message-ID was not found in this Outlook mailbox.', array( 'status' => 404 ) );
		}
		return $uid;
	}

	public function saveDraft( array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error {
		$files = $this->attachment_payloads( $attachments );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$message  = $this->compose( $to, $subject, $body, $options );
		$original = $options['In-Reply-To'] ?? '';
		if ( '' === $original ) {
			$saved = $this->graph->request( 'POST', '/me/messages', array(), $message );
		} else {
			$uid = $this->original_uid( $original );
			if ( is_wp_error( $uid ) ) {
				return $uid;
			}
			$saved = $this->graph->request( 'POST', $this->message_path( $uid ) . '/createReply' );
		}
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$uid = $saved['id'] ?? '';
		if ( ! is_string( $uid ) || '' === $uid ) {
			return new \WP_Error( 'microsoft_draft_id', 'Outlook did not return the draft ID. Check Drafts before retrying.' );
		}
		$path    = $this->message_path( $uid );
		$partial = new \WP_Error( 'microsoft_draft_incomplete', 'Outlook created a draft but could not finish saving its content or attachments. Check Drafts before retrying.', array(
			'uid'    => $uid,
			'folder' => 'drafts',
		) );
		if ( '' !== $original && is_wp_error( $this->graph->request( 'PATCH', $path, array(), $message ) ) ) {
			return $partial;
		}
		foreach ( $files as $file ) {
			if ( is_wp_error( $this->graph->request( 'POST', $path . '/attachments', array(), $file ) ) ) {
				return $partial;
			}
		}
		return array(
			'success' => true,
			'uid'     => $uid,
			'folder'  => 'drafts',
		);
	}

	public function listLabels( array $input ): array|\WP_Error {
		$labels = array();
		$result = $this->graph->walk( '/me/outlook/masterCategories', array(), static function ( array $row ) use ( &$labels ): bool {
			if ( is_string( $row['displayName'] ?? null ) ) {
				$labels[] = $row['displayName'];
			}
			return true;
		} );
		return is_wp_error( $result ) ? $result : array(
			'success' => true,
			'labels'  => $labels,
		);
	}

	public function createLabel( array $input ): array|\WP_Error {
		$result = $this->graph->request( 'POST', '/me/outlook/masterCategories', array(), array(
			'displayName' => $input['label'],
			'color'       => 'none',
		) );
		return is_wp_error( $result ) ? $result : array(
			'success' => true,
			'label'   => $result['displayName'] ?? $input['label'],
		);
	}

	public function label( array $input, bool $batch ): array|\WP_Error {
		$name = $input['label'];
		$add  = 'add' === $input['action'];
		return $this->mutate( $input, $batch, 'labeled', function ( string $uid ) use ( $name, $add ): array|\WP_Error {
			$path    = $this->message_path( $uid );
			$message = $this->graph->request( 'GET', $path, array( '$select' => 'categories' ) );
			if ( is_wp_error( $message ) ) {
				return $message;
			}
			$categories = $message['categories'] ?? null;
			if ( ! is_array( $categories ) ) {
				return new \WP_Error( 'microsoft_categories_missing', 'Outlook did not return the message categories.' );
			}
			$other = array_values( array_diff( $categories, array( $name ) ) );
			if ( $add ? $other !== $categories : $other === $categories ) {
				return array();
			}
			if ( $add ) {
				$other[] = $name;
			}
			return $this->graph->request( 'PATCH', $path, array(), array( 'categories' => $other ) );
		} );
	}

	public function forward( array $input, array $to ): array|\WP_Error {
		$path     = $this->message_path( (string) $input['uid'] );
		$original = $this->graph->request( 'GET', $path . '/$value', array(), null, true );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		if ( '' === $original || strlen( $original ) >= self::ATTACHMENT_LIMIT ) {
			return new \WP_Error( 'microsoft_forward_size', 'Outlook needs a complete original under 3 MiB to attach original.eml.' );
		}
		$sorted = array_map( 'strtolower', $to );
		sort( $sorted );
		$identity = wp_json_encode( array( $this->mailbox['owner'], $this->mailbox['ref'], $sorted, hash( 'sha256', $original ) ) );
		if ( false === $identity ) {
			return new \WP_Error( 'microsoft_forward_identity', 'Could not identify this forward for duplicate protection.' );
		}
		$key = 'datamachine_ms_forward_' . hash( 'sha256', $identity );
		if ( 'sent' === get_option( $key ) ) {
			return array(
				'success'           => true,
				'already_forwarded' => true,
				'auth_ref'          => $this->mailbox['ref'],
			);
		}
		if ( ! add_option( $key, 'sending', '', false ) ) {
			return new \WP_Error( 'microsoft_forward_unknown', 'This message is already being forwarded or a previous delivery needs verification.' );
		}
		$draft = $this->graph->request( 'POST', $path . '/createForward', array(), array(
			'comment' => (string) ( $input['body'] ?? '' ),
			'message' => array( 'toRecipients' => self::recipients( $to ) ),
		) );
		if ( is_wp_error( $draft ) || empty( $draft['id'] ) ) {
			delete_option( $key );
			return is_wp_error( $draft ) ? $draft : new \WP_Error( 'microsoft_forward_draft', 'Graph did not return the forward draft ID.' );
		}
		$draft_path = $this->message_path( $draft['id'] );
		$attached   = $this->graph->request( 'POST', $draft_path . '/attachments', array(), self::file_attachment( 'original.eml', 'message/rfc822', $original ) );
		if ( is_wp_error( $attached ) ) {
			delete_option( $key );
			return $attached;
		}
		$sent = $this->delivery( $this->graph->request( 'POST', $draft_path . '/send' ) );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		update_option( $key, 'sent', false );
		return $sent + array( 'auth_ref' => $this->mailbox['ref'] );
	}

	private static function file_attachment( string $name, string $type, string $bytes ): array {
		return array(
			'@odata.type'  => '#microsoft.graph.fileAttachment',
			'name'         => $name,
			'contentType'  => $type,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Graph fileAttachment wire format.
			'contentBytes' => base64_encode( $bytes ),
		);
	}

	private function compose( array $to, string $subject, string $body, array $options ): array {
		$message = array(
			'subject'      => $subject,
			'body'         => array(
				'contentType' => 'text/plain' === ( $options['content_type'] ?? '' ) ? 'Text' : 'HTML',
				'content'     => $body,
			),
			'toRecipients' => self::recipients( $to ),
		);
		foreach ( array( 'cc', 'bcc' ) as $kind ) {
			if ( ! empty( $options[ $kind ] ) ) {
				$message[ $kind . 'Recipients' ] = self::recipients( $options[ $kind ] );
			}
		}
		return $message;
	}

	private static function recipients( array|string $addresses ): array {
		$list = is_array( $addresses ) ? $addresses : explode( ',', $addresses );
		return array_values( array_map( static fn( string $address ): array => array( 'emailAddress' => array( 'address' => $address ) ), array_filter( array_map( 'trim', $list ), static fn( string $address ): bool => false !== is_email( $address ) ) ) );
	}

	private function delivery( array|\WP_Error $result ): array|\WP_Error {
		return is_wp_error( $result ) ? $result : array(
			'success'         => true,
			'delivery'        => 'accepted_by_graph',
			'sent_copy_saved' => true,
			'message_id'      => '',
		);
	}

	public function move( array $input, bool $batch ): array|\WP_Error {
		$folder = $this->folder_id( $input['destination'] );
		return $this->mutate( $input, $batch, 'moved', fn( string $uid ) => $this->graph->request( 'POST', $this->message_path( $uid ) . '/move', array(), array( 'destinationId' => $folder ) ) );
	}

	public function flag( array $input, bool $batch ): array|\WP_Error {
		$set  = 'clear' !== ( $input['action'] ?? 'set' );
		$body = match ( strtolower( ltrim( $input['flag'], '\\' ) ) ) {
			'seen' => array( 'isRead' => $set ),
			'flagged' => array( 'flag' => array( 'flagStatus' => $set ? 'flagged' : 'notFlagged' ) ),
			default => null,
		};
		if ( null === $body ) {
			return new \WP_Error( 'microsoft_flag_unsupported', 'Outlook supports Seen and Flagged here. Use delete to remove a message.' );
		}
		return $this->mutate( $input, $batch, 'flagged', fn( string $uid ) => $this->graph->request( 'PATCH', $this->message_path( $uid ), array(), $body ) );
	}

	public function delete( array $input, bool $batch ): array|\WP_Error {
		return $this->mutate( $input, $batch, 'deleted', fn( string $uid ) => $this->graph->request( 'DELETE', $this->message_path( $uid ) ) );
	}

	private function mutate( array $input, bool $batch, string $operation, callable $apply ): array|\WP_Error {
		if ( $batch ) {
			$selected = $this->select_messages( array(
				'folder'          => $input['folder'] ?? 'INBOX',
				'headers_only'    => true,
				'search_criteria' => $input['search'],
			), 0, max( 1, min( 100, (int) ( $input['max'] ?? 100 ) ) ) );
			if ( is_wp_error( $selected ) ) {
				return $selected;
			}
			$uids = array_column( $selected['rows'], 'id' );
		} else {
			$uids = array( $input['uid'] );
		}
		foreach ( $uids as $uid ) {
			$result = $apply( (string) $uid );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return array(
			'success'             => true,
			'message'             => 'Outlook operation completed.',
			$operation . '_count' => count( $uids ),
			'logs'                => array(),
		);
	}

	public function unsubscribe( array $input, bool $batch ): array|\WP_Error {
		if ( $batch ) {
			$selected = $this->select_messages( array(
				'folder'          => $input['folder'] ?? 'INBOX',
				'headers_only'    => true,
				'search_criteria' => $input['search'],
			), 0, max( 1, min( 100, (int) ( $input['max'] ?? 20 ) ) ) );
			if ( is_wp_error( $selected ) ) {
				return $selected;
			}
			$rows = $selected['rows'];
		} else {
			$row = $this->graph->request( 'GET', $this->message_path( (string) $input['uid'] ), array( '$select' => 'internetMessageHeaders' ) );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			$rows = array( $row );
		}
		$sent        = array();
		$unsupported = 0;
		foreach ( $rows as $row ) {
			$header = $this->headers( $row )['list-unsubscribe'] ?? '';
			if ( ! preg_match( '/<mailto:([^>?]+)(?:\?([^>]*))?>/i', $header, $match ) || ! is_email( rawurldecode( $match[1] ) ) ) {
				++$unsupported;
				continue;
			}
			$address = rawurldecode( $match[1] );
			if ( isset( $sent[ strtolower( $address ) ] ) ) {
				continue;
			}
			parse_str( $match[2] ?? '', $args );
			$subject = is_string( $args['subject'] ?? null ) ? sanitize_text_field( $args['subject'] ) : 'Unsubscribe';
			$body    = is_string( $args['body'] ?? null ) ? $args['body'] : 'Unsubscribe';
			$result  = $this->send( array( $address ), $subject, $body, array(), array( 'content_type' => 'text/plain' ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$sent[ strtolower( $address ) ] = true;
		}
		if ( $unsupported && ! $sent ) {
			return new \WP_Error( 'microsoft_unsubscribe_unsupported', 'No mailto unsubscribe address was available. Graph cannot follow external unsubscribe URLs; use Outlook instead.', array( 'status' => 400 ) );
		}
		return array(
			'success'      => true,
			'method'       => 'mailto',
			'message'      => 'Outlook unsubscribe requests submitted.',
			'unsubscribed' => count( $sent ),
			'failed'       => 0,
			'no_header'    => $unsupported,
		);
	}

	public function testConnection(): array|\WP_Error {
		$folders  = array();
		$messages = 0;
		$result   = $this->graph->walk( '/me/mailFolders', array( '$select' => 'id,displayName,totalItemCount' ), static function ( array $folder ) use ( &$folders, &$messages ): bool {
			$folders[ $folder['id'] ] = $folder['displayName'];
			$messages                += (int) ( $folder['totalItemCount'] ?? 0 );
			return true;
		} );
		return is_wp_error( $result ) ? $result : array(
			'success' => true,
			'data'    => array(
				'mailbox'    => $this->mailbox['ref'],
				'connected'  => true,
				'messages'   => $messages,
				'folders'    => array_values( $folders ),
				'folder_ids' => $folders,
			),
			'logs'    => array(),
		);
	}

	private function headers( array $row ): array {
		$headers = array();
		foreach ( $row['internetMessageHeaders'] ?? array() as $header ) {
			$headers[ strtolower( $header['name'] ) ] = $header['value'];
		}
		return $headers;
	}
}
