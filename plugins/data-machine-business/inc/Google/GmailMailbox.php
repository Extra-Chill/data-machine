<?php
/** Gmail implementation of the existing mailbox contract. @package DataMachineBusiness */

namespace DataMachineBusiness\Google;

use DataMachine\Abilities\Fetch\Traits\HasApplyKeywordExclusion;
use DataMachine\Abilities\Fetch\Traits\HasApplyKeywordSearch;
use DataMachine\Core\Email\AttachmentPathPolicy;
use DataMachine\Core\Email\MailboxProvider;
use DataMachine\Core\Email\MailboxTransport;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FilesystemHelper;

defined( 'ABSPATH' ) || exit;

final class GmailMailbox implements MailboxProvider {

	use HasApplyKeywordSearch;
	use HasApplyKeywordExclusion;

	private const ROOT       = GoogleClient::MAIL;
	private const FILE_LIMIT = 20 * 1024 * 1024;

	public function __construct( private GoogleClient $client, private array $mailbox ) {}

	private function path( string $uid ): string {
		return self::ROOT . '/messages/' . rawurlencode( $uid );
	}

	private function get( string $uid, string $format = 'full', array $headers = array() ): array|\WP_Error {
		$query = array( 'format' => $format );
		if ( $headers ) {
			$query['metadataHeaders'] = $headers;
		}
		return $this->client->request( 'GET', $this->path( $uid ), $query );
	}

	public function fetch( array $input ): array|\WP_Error {
		$uid    = (string) $input['uid'];
		$offset = max( 0, (int) $input['offset'] );
		$limit  = max( 1, min( 100, (int) $input['max_messages'] ) );
		if ( '' !== $uid && '0' !== $uid ) {
			$row = $this->get( $uid );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			$rows   = array( $row );
			$offset = 0;
			$total  = 1;
		} else {
			$selected = $this->select( $input, $offset, $limit + 1 );
			if ( is_wp_error( $selected ) ) {
				return $selected;
			}
			$rows  = array_slice( $selected['rows'], 0, $limit );
			$total = $selected['total'];
		}
		$items = array();
		foreach ( $rows as $row ) {
			$item = $this->item( $row, $input );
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

	private function select( array $input, int $offset, int $limit, bool $expand = true ): array|\WP_Error {
		$q = MailSearch::query( $input['search_criteria'] ?? 'ALL' );
		if ( is_wp_error( $q ) ) {
			return $q;
		}
		$query = array( 'maxResults' => min( 100, $limit + $offset ) );
		if ( '' !== $q ) {
			$query['q'] = $q;
		}
		$folder = $input['folder'] ?? 'INBOX';
		if ( '*' !== $folder ) {
			$label = $this->label_id( $folder );
			if ( is_wp_error( $label ) ) {
				return $label;
			}
			$query['labelIds'] = $label;
			if ( in_array( $label, array( 'SPAM', 'TRASH' ), true ) ) {
				$query['includeSpamTrash'] = 'true';
			}
		}
		$rows    = array();
		$total   = 0;
		$include = $input['search'] ?? '';
		$exclude = $input['exclude_keywords'] ?? '';
		$result  = $this->client->walk( self::ROOT . '/messages', $query, 'messages', function ( array $row ) use ( $offset, $limit, $expand, $include, $exclude, &$total, &$rows ): bool|\WP_Error {
			if ( ! is_string( $row['id'] ?? null ) || '' === $row['id'] ) {
				return GoogleClient::response_error();
			}
			if ( $include || $exclude || ( $expand && $total >= $offset ) ) {
				$row = $this->get( $row['id'] );
				if ( is_wp_error( $row ) ) {
					return $row;
				}
				if ( $include || $exclude ) {
					$text = ( self::headers( $row )['subject'] ?? '' ) . ' ' . self::content( $row );
					if ( ! $this->applyKeywordSearch( $text, $include ) || $this->applyKeywordExclusion( $text, $exclude ) ) {
						return true;
					}
				}
			}
			if ( $total++ >= $offset ) {
				$rows[] = $row;
			}
			return count( $rows ) < $limit;
		} );
		return is_wp_error( $result ) ? $result : array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	private static function headers( array $row ): array {
		$headers = array();
		foreach ( $row['payload']['headers'] ?? array() as $header ) {
			$headers[ strtolower( $header['name'] ) ] = $header['value'];
		}
		return $headers;
	}

	private static function parts( array $part ): \Generator {
		yield $part;
		// An attached message is a file, not part of its parent's text body.
		if ( empty( $part['filename'] ) ) {
			foreach ( $part['parts'] ?? array() as $child ) {
				yield from self::parts( $child );
			}
		}
	}

	private static function decode( string $data ): string|false {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Gmail base64url wire format.
		return base64_decode( strtr( $data, '-_', '+/' ), true );
	}

	private static function content( array $row ): string {
		$plain = array();
		$html  = array();
		foreach ( self::parts( $row['payload'] ?? array() ) as $part ) {
			$type = $part['mimeType'] ?? '';
			if ( ! empty( $part['filename'] ) || ! isset( $part['body']['data'] ) ) {
				continue;
			}
			if ( 'text/plain' === $type ) {
				$plain[] = self::decode( $part['body']['data'] );
			} elseif ( 'text/html' === $type ) {
				$html[] = html_entity_decode( wp_strip_all_tags( (string) self::decode( $part['body']['data'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return implode( "\n", $plain ? $plain : $html );
	}

	private static function address( string $value ): string {
		return preg_match( '/<([^<>]+)>/', $value, $match ) ? $match[1] : trim( $value );
	}

	private function item( array $row, array $input ): array|\WP_Error {
		$uid = $row['id'] ?? '';
		if ( ! is_string( $uid ) || '' === $uid ) {
			return GoogleClient::response_error();
		}
		$headers   = self::headers( $row );
		$id        = $headers['message-id'] ?? '';
		$date      = isset( $row['internalDate'] ) ? gmdate( DATE_ATOM, intdiv( (int) $row['internalDate'], 1000 ) ) : '';
		$labels    = $row['labelIds'] ?? array();
		$files     = array();
		$has_files = false;
		foreach ( self::parts( $row['payload'] ?? array() ) as $part ) {
			$has_files = $has_files || ! empty( $part['filename'] );
		}
		if ( $has_files && ! empty( $input['download_attachments'] ) ) {
			$files = $this->download( $uid, $row['payload'] );
			if ( is_wp_error( $files ) ) {
				return $files;
			}
		}
		if ( ! empty( $input['mark_as_read'] ) && in_array( 'UNREAD', $labels, true ) ) {
			$result = $this->modify( $uid, array(), array( 'UNREAD' ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$labels = array_diff( $labels, array( 'UNREAD' ) );
		}
		$metadata = array(
			'uid'               => $uid,
			'message_id'        => $id,
			'item_identifier'   => '' === $id ? $uid : $id,
			'thread_id'         => $row['threadId'] ?? '',
			'from'              => self::address( $headers['from'] ?? '' ),
			'to'                => self::address( $headers['to'] ?? '' ),
			'reply_to'          => self::address( $headers['reply-to'] ?? '' ),
			'date'              => $date,
			'original_date_gmt' => $date,
			'seen'              => ! in_array( 'UNREAD', $labels, true ),
			'flagged'           => in_array( 'STARRED', $labels, true ),
			'has_attachments'   => $has_files,
			'in_reply_to'       => $headers['in-reply-to'] ?? '',
			'references'        => $headers['references'] ?? '',
		);
		if ( ! empty( $input['download_attachments'] ) ) {
			$metadata['attachment_count'] = count( $files );
			$metadata['files']            = $files;
		}
		return array(
			'title'    => $headers['subject'] ?? '',
			'content'  => empty( $input['headers_only'] ) ? self::content( $row ) : '',
			'metadata' => $metadata,
		) + ( $files ? array( 'file_info' => $files[0] ) : array() );
	}

	private function download( string $uid, array $payload ): array|\WP_Error {
		$parts = array();
		foreach ( self::parts( $payload ) as $part ) {
			if ( ! empty( $part['filename'] ) ) {
				$parts[] = $part;
			}
		}
		$size = array_sum( array_map( static fn( array $part ): int => (int) ( $part['body']['size'] ?? 0 ), $parts ) );
		if ( count( $parts ) > 30 || $size > self::FILE_LIMIT ) {
			return $this->attachment_limit();
		}
		$directory = ( new DirectoryManager() )->get_email_attachments_directory();
		$files     = array();
		$total     = 0;
		foreach ( $parts as $part ) {
			$body = $part['body'] ?? array();
			if ( ! empty( $body['attachmentId'] ) ) {
				$body = $this->client->request( 'GET', $this->path( $uid ) . '/attachments/' . rawurlencode( $body['attachmentId'] ) );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
			}
			$bytes = isset( $body['data'] ) ? self::decode( $body['data'] ) : ( 0 === ( $body['size'] ?? null ) ? '' : false );
			if ( false === $bytes ) {
				return GoogleClient::response_error();
			}
			$total += strlen( $bytes );
			if ( $total > self::FILE_LIMIT ) {
				return $this->attachment_limit();
			}
			$name = sanitize_file_name( $part['filename'] );
			$file = $directory . '/' . wp_unique_filename( $directory, '' !== $name ? $name : 'attachment.bin' );
			if ( ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) || ! FilesystemHelper::put_private_contents( $file, $bytes ) ) {
				return new \WP_Error( 'google_attachment_save', 'Could not save a Gmail attachment to private storage.' );
			}
			$files[] = array(
				'file_path' => $file,
				'filename'  => basename( $file ),
				'file_size' => strlen( $bytes ),
				'mime_type' => $part['mimeType'] ?? 'application/octet-stream',
			);
		}
		return $files;
	}

	private function attachment_limit(): \WP_Error {
		return new \WP_Error( 'google_attachment_limit', 'Gmail attachments are limited to 30 files and 20 MiB per message here.' );
	}

	private function compose( array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error {
		$thread = '';
		if ( ! empty( $options['In-Reply-To'] ) ) {
			$id = $options['In-Reply-To'];
			if ( ! preg_match( '/\A<([^<>\s"{}()\\\\]+@[^<>\s"{}()\\\\]+)>\z/', $id, $match ) ) {
				return new \WP_Error( 'google_reply_message_id', 'Use the original RFC Message-ID for a Gmail reply.' );
			}
			$found = $this->client->request( 'GET', self::ROOT . '/messages', array(
				'q'                => 'rfc822msgid:' . $match[1],
				'includeSpamTrash' => 'true',
				'maxResults'       => 2,
			) );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			$matches = $found['messages'] ?? array();
			if ( ! is_array( $matches ) || 1 !== count( $matches ) || ! is_string( $matches[0]['id'] ?? null ) || ! empty( $found['nextPageToken'] ) ) {
				return new \WP_Error( 'google_reply_not_found', 'The original Message-ID did not uniquely identify a Gmail message.' );
			}
			$original = $this->get( $matches[0]['id'], 'metadata', array( 'Message-ID', 'Subject', 'References', 'In-Reply-To' ) );
			if ( is_wp_error( $original ) ) {
				return $original;
			}
			$headers = self::headers( $original );
			$thread  = $original['threadId'] ?? '';
			if ( ! is_string( $thread ) || '' === $thread || ( $headers['message-id'] ?? '' ) !== $id ) {
				return GoogleClient::response_error();
			}
			// Gmail requires the Subject to match when adding to an existing thread.
			$subject = $headers['subject'] ?? '';
			$refs    = trim( $options['References'] ?? '' );
			if ( '' === $refs || $id === $refs ) {
				$refs = trim( ( $headers['references'] ?? $headers['in-reply-to'] ?? '' ) . ' ' . $id );
			}
			$options['References'] = preg_replace( '/\s+/', ' ', $refs );
		}
		$total = 0;
		foreach ( $attachments as &$attachment ) {
			if ( is_string( $attachment ) ) {
				$path = AttachmentPathPolicy::resolve( $attachment );
				if ( is_wp_error( $path ) ) {
					return $path;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded read of an authorized local attachment.
				$data = file_get_contents( $path, false, null, 0, self::FILE_LIMIT + 1 );
				if ( false === $data ) {
					return new \WP_Error( 'google_attachment_read', 'Could not read a Gmail attachment.' );
				}
				$attachment = array(
					'data'      => $data,
					'filename'  => basename( $path ),
					'mime_type' => 'application/octet-stream',
				);
			}
			$total += strlen( $attachment['data'] );
			if ( $total > self::FILE_LIMIT ) {
				return $this->attachment_limit();
			}
		}
		unset( $attachment );
		if ( count( $attachments ) > 30 ) {
			return $this->attachment_limit();
		}
		$mime = MailboxTransport::draftMime( array( 'imap_user' => $this->mailbox['credentials']['email'] ), $to, $subject, $body, $attachments, $options );
		if ( is_wp_error( $mime ) ) {
			return $mime;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Gmail base64url wire format.
		$raw = rtrim( strtr( base64_encode( $mime['raw_message'] ), '+/', '-_' ), '=' );
		return array( 'raw' => $raw ) + ( '' === $thread ? array() : array( 'threadId' => $thread ) );
	}

	public function send( array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error {
		$message = $this->compose( $to, $subject, $body, $attachments, $options );
		if ( is_wp_error( $message ) ) {
			return $message;
		}
		$sent = $this->client->request( 'POST', self::ROOT . '/messages/send', array(), $message );
		return is_wp_error( $sent ) ? $sent : array(
			'success'         => true,
			'delivery'        => 'accepted_by_gmail',
			'sent_copy_saved' => true,
			'message_id'      => '',
		);
	}

	public function reply( array $to, string $subject, string $body, array $options ): array|\WP_Error {
		return $this->send( $to, $subject, $body, array(), $options );
	}

	public function saveDraft( array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error {
		$message = $this->compose( $to, $subject, $body, $attachments, $options );
		if ( is_wp_error( $message ) ) {
			return $message;
		}
		$draft = $this->client->request( 'POST', self::ROOT . '/drafts', array(), array( 'message' => $message ) );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		if ( ! is_string( $draft['id'] ?? null ) || '' === $draft['id'] ) {
			return new \WP_Error( 'google_draft_id', 'Gmail did not return the draft ID. Check Drafts before retrying.' );
		}
		return array(
			'success' => true,
			'uid'     => $draft['id'],
			'folder'  => 'DRAFT',
		);
	}

	private function labels(): array|\WP_Error {
		$data = $this->client->request( 'GET', self::ROOT . '/labels' );
		return is_wp_error( $data ) ? $data : array_column( $data['labels'] ?? array(), 'name', 'id' );
	}

	private function label_id( string $name ): string|\WP_Error {
		$system = match ( strtoupper( $name ) ) {
			'DRAFTS' => 'DRAFT',
			'SENT ITEMS' => 'SENT',
			'JUNK' => 'SPAM',
			default => strtoupper( $name ),
		};
		if ( in_array( $system, array( 'INBOX', 'DRAFT', 'SENT', 'SPAM', 'TRASH', 'UNREAD', 'STARRED', 'IMPORTANT' ), true ) ) {
			return $system;
		}
		$labels = $this->labels();
		if ( is_wp_error( $labels ) ) {
			return $labels;
		}
		$id = array_key_exists( $name, $labels ) ? $name : array_search( $name, $labels, true );
		return false === $id ? new \WP_Error( 'google_label_not_found', 'The Gmail label could not be found.', array( 'status' => 404 ) ) : (string) $id;
	}

	public function listLabels( array $input ): array|\WP_Error {
		$labels = $this->labels();
		return is_wp_error( $labels ) ? $labels : array(
			'success' => true,
			'labels'  => array_values( $labels ),
		);
	}

	public function createLabel( array $input ): array|\WP_Error {
		$label = $this->client->request( 'POST', self::ROOT . '/labels', array(), array( 'name' => $input['label'] ) );
		return is_wp_error( $label ) ? $label : array(
			'success' => true,
			'label'   => $label['name'] ?? $input['label'],
		);
	}

	private function modify( string $uid, array $add, array $remove ): array|\WP_Error {
		return $this->client->request( 'POST', $this->path( $uid ) . '/modify', array(), array(
			'addLabelIds'    => $add,
			'removeLabelIds' => $remove,
		) );
	}

	public function label( array $input, bool $batch ): array|\WP_Error {
		$id = $this->label_id( $input['label'] );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$add = 'add' === $input['action'];
		return $this->mutate( $input, $batch, 'labeled', fn( string $uid ) => $this->modify( $uid, $add ? array( $id ) : array(), $add ? array() : array( $id ) ) );
	}

	public function flag( array $input, bool $batch ): array|\WP_Error {
		$flag = strtolower( ltrim( $input['flag'], '\\' ) );
		if ( ! in_array( $flag, array( 'seen', 'flagged' ), true ) ) {
			return new \WP_Error( 'google_flag_unsupported', 'Gmail supports Seen and Flagged here.' );
		}
		$id  = 'seen' === $flag ? 'UNREAD' : 'STARRED';
		$add = ( 'clear' !== ( $input['action'] ?? 'set' ) ) === ( 'flagged' === $flag );
		return $this->mutate( $input, $batch, 'flagged', fn( string $uid ) => $this->modify( $uid, $add ? array( $id ) : array(), $add ? array() : array( $id ) ) );
	}

	public function move( array $input, bool $batch ): array|\WP_Error {
		$archive     = 'archive' === strtolower( $input['destination'] );
		$destination = $archive ? '' : $this->label_id( $input['destination'] );
		$source      = $this->label_id( $input['folder'] ?? 'INBOX' );
		if ( is_wp_error( $destination ) || is_wp_error( $source ) ) {
			return is_wp_error( $destination ) ? $destination : $source;
		}
		return $this->mutate( $input, $batch, 'moved', function ( string $uid ) use ( $source, $destination ): array|\WP_Error {
			if ( $source === $destination ) {
				return array();
			}
			if ( 'TRASH' === $destination ) {
				return $this->client->request( 'POST', $this->path( $uid ) . '/trash' );
			}
			if ( 'TRASH' === $source ) {
				$restored = $this->client->request( 'POST', $this->path( $uid ) . '/untrash' );
				if ( is_wp_error( $restored ) ) {
					return $restored;
				}
			}
			// Untrashing restores the message; TRASH is not a writable label here.
			$remove = 'TRASH' === $source ? array() : array( $source );
			return '' === $destination && ! $remove ? array() : $this->modify( $uid, '' === $destination ? array() : array( $destination ), $remove );
		} );
	}

	public function delete( array $input, bool $batch ): array|\WP_Error {
		// Do not request full mailbox access for permanent deletion.
		return $this->mutate( $input, $batch, 'deleted', fn( string $uid ) => $this->client->request( 'POST', $this->path( $uid ) . '/trash' ) );
	}

	private function mutate( array $input, bool $batch, string $operation, callable $apply ): array|\WP_Error {
		$uids = $this->uids( $input, $batch );
		if ( is_wp_error( $uids ) ) {
			return $uids;
		}
		foreach ( $uids as $uid ) {
			$result = $apply( (string) $uid );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return array(
			'success'             => true,
			'message'             => 'Gmail operation completed.',
			$operation . '_count' => count( $uids ),
			'logs'                => array(),
		);
	}

	private function uids( array $input, bool $batch ): array|\WP_Error {
		if ( ! $batch ) {
			return array( (string) $input['uid'] );
		}
		$selected = $this->select( array(
			'folder'          => $input['folder'] ?? 'INBOX',
			'search_criteria' => $input['search'],
		), 0, max( 1, min( 100, (int) ( $input['max'] ?? 100 ) ) ), false );
		return is_wp_error( $selected ) ? $selected : array_column( $selected['rows'], 'id' );
	}

	public function forward( array $input, array $to ): array|\WP_Error {
		$uid      = (string) $input['uid'];
		$original = $this->get( $uid, 'raw' );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		$bytes = self::decode( $original['raw'] ?? '' );
		if ( false === $bytes || '' === $bytes ) {
			return GoogleClient::response_error();
		}
		$row = $this->get( $uid, 'metadata', array( 'Subject' ) );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$sorted = array_map( 'strtolower', $to );
		sort( $sorted );
		$key = 'datamachine_gmail_forward_' . hash( 'sha256', (string) wp_json_encode( array( $this->mailbox['owner'], $this->mailbox['ref'], $this->mailbox['credentials']['binding'], $uid, $sorted ) ) );
		if ( 'sent' === get_option( $key ) ) {
			return array(
				'success'           => true,
				'already_forwarded' => true,
				'auth_ref'          => $this->mailbox['ref'],
			);
		}
		$message = $this->compose( $to, 'Fwd: ' . ( self::headers( $row )['subject'] ?? '' ), (string) ( $input['body'] ?? '' ), array(
			array(
				'data'      => $bytes,
				'filename'  => 'original.eml',
				'mime_type' => 'message/rfc822',
			),
		), array() );
		if ( is_wp_error( $message ) ) {
			return $message;
		}
		if ( ! add_option( $key, 'sending', '', false ) ) {
			return new \WP_Error( 'google_forward_unknown', 'This message is already being forwarded or a previous delivery needs verification.' );
		}
		$result = $this->client->request( 'POST', self::ROOT . '/messages/send', array(), $message );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		update_option( $key, 'sent', false );
		return array(
			'success'          => true,
			'auth_ref'         => $this->mailbox['ref'],
			'attachment_count' => 1,
		);
	}

	public function unsubscribe( array $input, bool $batch ): array|\WP_Error {
		$uids = $this->uids( $input, $batch );
		if ( is_wp_error( $uids ) ) {
			return $uids;
		}
		$sent        = array();
		$unsupported = 0;
		foreach ( $uids as $uid ) {
			$row = $this->get( $uid, 'metadata', array( 'List-Unsubscribe' ) );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			$header = self::headers( $row )['list-unsubscribe'] ?? '';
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
			$result  = $this->send( array( $address ), $subject, $body, array(), array() );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$sent[ strtolower( $address ) ] = true;
		}
		if ( $unsupported && ! $sent ) {
			return new \WP_Error( 'google_unsubscribe_unsupported', 'No mailto unsubscribe address was available. Use Gmail for external unsubscribe links.', array( 'status' => 400 ) );
		}
		return array(
			'success'      => true,
			'method'       => 'mailto',
			'message'      => 'Gmail unsubscribe requests submitted.',
			'unsubscribed' => count( $sent ),
			'failed'       => 0,
			'no_header'    => $unsupported,
		);
	}

	public function testConnection(): array|\WP_Error {
		$profile = $this->client->request( 'GET', self::ROOT . '/profile' );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$labels = $this->labels();
		return is_wp_error( $labels ) ? $labels : array(
			'success' => true,
			'data'    => array(
				'mailbox'    => $this->mailbox['ref'],
				'connected'  => true,
				'messages'   => (int) ( $profile['messagesTotal'] ?? 0 ),
				'folders'    => array_values( $labels ),
				'folder_ids' => $labels,
			),
			'logs'    => array(),
		);
	}
}
