<?php
/**
 * One open folder in an IMAP mailbox.
 *
 * Every IMAP connection goes through {@see self::with()}, which checks the
 * endpoint, connects with a verified certificate, turns server failures into
 * a WP_Error and always closes the connection. Reads never mark mail as read.
 *
 * Uses a PHP library, so it needs no PHP extension beyond OpenSSL.
 *
 * @package DataMachine\Core\Email
 */

namespace DataMachine\Core\Email;

use Horde_Imap_Client;
use Horde_Imap_Client_Data_Fetch;
use Horde_Imap_Client_Fetch_Query;
use Horde_Imap_Client_Ids;
use Horde_Imap_Client_Mailbox;
use Horde_Imap_Client_Search_Query;
use Horde_Imap_Client_Socket;
use Horde_Mime_Part;

defined( 'ABSPATH' ) || exit;

final class ImapMailbox {

	/**
	 * Creates the IMAP client from its settings. Tests replace it with an in-memory mailbox.
	 *
	 * @var callable|null
	 */
	public static $client_factory = null;

	/** Search keys that take no value, as IMAP flag name and whether it is set. */
	private const FLAG_SEARCHES = array(
		'ANSWERED'   => array( 'ANSWERED', true ),
		'UNANSWERED' => array( 'ANSWERED', false ),
		'DELETED'    => array( 'DELETED', true ),
		'UNDELETED'  => array( 'DELETED', false ),
		'DRAFT'      => array( 'DRAFT', true ),
		'UNDRAFT'    => array( 'DRAFT', false ),
		'FLAGGED'    => array( 'FLAGGED', true ),
		'UNFLAGGED'  => array( 'FLAGGED', false ),
		'RECENT'     => array( 'RECENT', true ),
		'SEEN'       => array( 'SEEN', true ),
		'UNSEEN'     => array( 'SEEN', false ),
	);

	/**
	 * @param \Horde_Imap_Client_Socket $client IMAP client.
	 * @param Horde_Imap_Client_Mailbox $folder Open folder.
	 */
	private function __construct( private object $client, private Horde_Imap_Client_Mailbox $folder ) {}

	/**
	 * Open a folder, run work on it and close the connection.
	 *
	 * @param array    $credentials Mailbox credentials from EmailAuth.
	 * @param string   $folder      Folder name.
	 * @param callable $work        Receives the open mailbox; its return value is returned.
	 * @return mixed|\WP_Error The work's result, or why the mailbox could not be used.
	 */
	public static function with( array $credentials, string $folder, callable $work ): mixed {
		$endpoint = MailboxEndpointPolicy::check( $credentials, 'imap' );
		if ( is_wp_error( $endpoint ) ) {
			return $endpoint;
		}

		self::use_untranslated_messages();
		$client = null;
		try {
			$client  = self::client( $credentials );
			$mailbox = new self( $client, self::folder( $folder ) );
			$client->login();
			$client->openMailbox( $mailbox->folder, Horde_Imap_Client::OPEN_READWRITE );
		} catch ( \Horde_Exception $e ) {
			self::close( $client );
			return new \WP_Error( 'email_imap_connection_failed', MailboxEndpointPolicy::connection_error( $credentials, 'IMAP connection failed: ', self::reason( $e ) ), array( 'status' => 400 ) );
		}

		try {
			return $work( $mailbox );
		} catch ( InvalidEmailSearch $e ) {
			return new \WP_Error( 'email_search_invalid', $e->getMessage(), array( 'status' => 400 ) );
		} catch ( \Horde_Exception $e ) {
			$message = MailboxEndpointPolicy::is_restricted( $credentials )
				? 'The mail server could not complete the request.'
				: 'The mail server could not complete the request: ' . self::reason( $e );
			return new \WP_Error( 'email_imap_request_failed', $message, array( 'status' => 400 ) );
		} finally {
			self::close( $client );
		}
	}

	/**
	 * Keep the library's messages in English: translating them needs PHP's gettext extension, which some hosts lack.
	 */
	private static function use_untranslated_messages(): void {
		$messages = new class() implements \Horde_Translation_Handler {
			public function t( $message ) {
				return $message;
			}
			public function ngettext( $singular, $plural, $number ) {
				return 1 === (int) $number ? $singular : $plural;
			}
		};
		foreach ( array( 'Horde_Exception', 'Horde_Idna', 'Horde_Imap_Client', 'Horde_ListHeaders', 'Horde_Mail', 'Horde_Mime' ) as $library ) {
			\Horde_Translation::setHandler( $library, $messages );
		}
	}

	/**
	 * What went wrong, with the server's or TLS explanation when there is one.
	 *
	 * @param \Horde_Exception $error Error from the library.
	 */
	private static function reason( \Horde_Exception $error ): string {
		return trim( $error->getMessage() . ' ' . $error->details );
	}

	/**
	 * UIDs matching a search, oldest first.
	 *
	 * @param string $criteria IMAP search keys, such as `UNSEEN FROM "jo@example.com" SINCE "1-Dec-2026"`.
	 * @return int[]
	 */
	public function search( string $criteria ): array {
		$found = $this->client->search( $this->folder, self::query( $criteria ) );
		$uids  = array_map( 'intval', $found['match']->ids );
		sort( $uids, SORT_NUMERIC );
		return $uids;
	}

	/**
	 * Sender, subject, date, flags and size of one message.
	 *
	 * @param int $uid Message UID.
	 * @return array{subject:string,from:string,from_name:string,reply_to:string,to:string,date:string,message_id:string,in_reply_to:string,references:string,seen:bool,flagged:bool,size:int}|null Null when the message is gone.
	 */
	public function summary( int $uid ): ?array {
		$query = new Horde_Imap_Client_Fetch_Query();
		$query->envelope();
		$query->flags();
		$query->size();
		$query->headers( 'references', array( 'references' ), array( 'peek' => true ) );
		$message = $this->fetch( $uid, $query );
		if ( ! $message ) {
			return null;
		}

		$envelope = $message->getEnvelope();
		$flags    = $message->getFlags();
		$from     = $envelope->from->first();
		$sent     = isset( $envelope->date ) ? $envelope->date->getTimestamp() : 0;

		return array(
			'subject'     => (string) $envelope->subject,
			'from'        => self::address( $envelope->from ),
			'from_name'   => $from instanceof \Horde_Mail_Rfc822_Address ? (string) $from->personal : '',
			'reply_to'    => self::address( $envelope->reply_to ),
			'to'          => self::address( $envelope->to ),
			'date'        => $sent > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $sent ) : '',
			'message_id'  => (string) $envelope->message_id,
			'in_reply_to' => (string) $envelope->in_reply_to,
			'references'  => trim( (string) preg_replace( array( '/^References:/i', '/\s+/' ), array( '', ' ' ), $message->getHeaders( 'references' ) ) ),
			'seen'        => in_array( Horde_Imap_Client::FLAG_SEEN, $flags, true ),
			'flagged'     => in_array( Horde_Imap_Client::FLAG_FLAGGED, $flags, true ),
			'size'        => (int) $message->getSize(),
		);
	}

	/**
	 * Header block exactly as received, or an empty string when the message is gone.
	 *
	 * @param int $uid Message UID.
	 */
	public function raw_headers( int $uid ): string {
		$query = new Horde_Imap_Client_Fetch_Query();
		$query->headerText( array( 'peek' => true ) );
		return (string) $this->fetch( $uid, $query )?->getHeaderText();
	}

	/**
	 * Whole message exactly as received, or an empty string when the message is gone.
	 *
	 * @param int $uid Message UID.
	 */
	public function raw_message( int $uid ): string {
		$query = new Horde_Imap_Client_Fetch_Query();
		$query->fullText( array( 'peek' => true ) );
		return (string) $this->fetch( $uid, $query )?->getFullMsg();
	}

	/**
	 * Parts of a message, without their contents. {@see self::download()} fills one in.
	 *
	 * @param int $uid Message UID.
	 * @return Horde_Mime_Part[]
	 */
	public function parts( int $uid ): array {
		$query = new Horde_Imap_Client_Fetch_Query();
		$query->structure();
		$message = $this->fetch( $uid, $query );
		return $message ? self::leaves( $message->getStructure() ) : array();
	}

	/**
	 * Decoded contents of one part.
	 *
	 * @param int             $uid  Message UID.
	 * @param Horde_Mime_Part $part Part returned by {@see self::parts()}.
	 */
	public function download( int $uid, Horde_Mime_Part $part ): string {
		$id    = (string) $part->getMimeId();
		$query = new Horde_Imap_Client_Fetch_Query();
		$query->bodyPart( $id, array( 'peek' => true ) );
		$part->setContents( (string) $this->fetch( $uid, $query )?->getBodyPart( $id ) );
		return (string) $part->getContents();
	}

	/**
	 * Set or clear a flag.
	 *
	 * @param int[]  $uids Message UIDs.
	 * @param string $flag Flag, such as `\Seen`.
	 * @param bool   $set  False to clear it.
	 */
	public function flag( array $uids, string $flag, bool $set = true ): void {
		if ( ! $uids ) {
			return; // The library reads an empty list as every message.
		}
		$this->client->store( $this->folder, array(
			'ids'                   => new Horde_Imap_Client_Ids( $uids ),
			$set ? 'add' : 'remove' => array( $flag ),
		) );
	}

	/**
	 * Move messages to another folder.
	 *
	 * @param int[]  $uids        Message UIDs.
	 * @param string $destination Existing folder.
	 */
	public function move( array $uids, string $destination ): void {
		if ( ! $uids ) {
			return; // The library reads an empty list as every message.
		}
		$this->client->copy( $this->folder, self::folder( $destination ), array(
			'ids'  => new Horde_Imap_Client_Ids( $uids ),
			'move' => true,
		) );
	}

	/**
	 * Delete messages for good.
	 *
	 * @param int[] $uids Message UIDs.
	 */
	public function delete( array $uids ): void {
		if ( ! $uids ) {
			return; // The library reads an empty list as every message.
		}
		$this->client->expunge( $this->folder, array(
			'ids'    => new Horde_Imap_Client_Ids( $uids ),
			'delete' => true,
		) );
	}

	/**
	 * Save an already read message into the first of these folders that accepts it.
	 *
	 * @param string[] $folders Folder names, preferred first.
	 * @param string   $message Raw message.
	 * @return bool Whether it was saved.
	 */
	public function append( array $folders, string $message ): bool {
		foreach ( $folders as $folder ) {
			try {
				$this->client->append( self::folder( $folder ), array(
					array(
						'data'  => $message,
						'flags' => array( Horde_Imap_Client::FLAG_SEEN ),
					),
				) );
				return true;
			} catch ( \Horde_Exception ) {
				continue;
			}
		}
		return false;
	}

	/**
	 * Message counts of the open folder.
	 *
	 * @return array{messages:int,recent:int}
	 */
	public function counts(): array {
		$status = $this->client->status( $this->folder, Horde_Imap_Client::STATUS_MESSAGES | Horde_Imap_Client::STATUS_RECENT );
		return array(
			'messages' => (int) $status['messages'],
			'recent'   => (int) $status['recent'],
		);
	}

	/**
	 * Names of every folder in the mailbox.
	 *
	 * @return string[]
	 */
	public function folders(): array {
		return array_map( 'strval', array_values( $this->client->listMailboxes( '*', Horde_Imap_Client::MBOX_ALL, array( 'flat' => true ) ) ) );
	}

	/**
	 * Parts that carry content, in order. A message attached to a message stays one part.
	 *
	 * @param Horde_Mime_Part $part Message or part.
	 * @return Horde_Mime_Part[]
	 */
	public static function leaves( Horde_Mime_Part $part ): array {
		if ( 'multipart' !== $part->getPrimaryType() ) {
			return array( $part );
		}
		return array_merge( array(), ...array_map( array( self::class, 'leaves' ), array_values( $part->getParts() ) ) );
	}

	/**
	 * Text in UTF-8, or null when its character set cannot be converted.
	 *
	 * @param string      $text    Decoded text.
	 * @param string|null $charset Character set the message declares.
	 */
	public static function utf8( string $text, ?string $charset ): ?string {
		$charset = strtolower( trim( (string) $charset ) );
		if ( mb_check_encoding( $text, 'UTF-8' ) && in_array( $charset, array( '', 'utf-8', 'us-ascii' ), true ) ) {
			return $text;
		}
		// Undeclared or wrongly declared 8-bit text is nearly always Windows-1252.
		$from = in_array( $charset, array( '', 'utf-8', 'us-ascii' ), true ) ? 'windows-1252' : $charset;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unknown character sets return null.
		$converted = @iconv( $from, 'UTF-8', $text );
		return false === $converted ? null : $converted;
	}

	private function fetch( int $uid, Horde_Imap_Client_Fetch_Query $query ): ?Horde_Imap_Client_Data_Fetch {
		$messages = $this->client->fetch( $this->folder, $query, array(
			'ids'    => new Horde_Imap_Client_Ids( $uid ),
			'exists' => false,
		) );
		return $messages[ $uid ] ?? null;
	}

	/**
	 * @param array $credentials Mailbox credentials.
	 * @return \Horde_Imap_Client_Socket
	 */
	private static function client( array $credentials ): object {
		$host     = (string) ( $credentials['imap_host'] ?? '' );
		$settings = array(
			'hostspec' => $host,
			'port'     => (int) ( $credentials['imap_port'] ?? 993 ),
			'username' => (string) ( $credentials['imap_user'] ?? '' ),
			'password' => (string) ( $credentials['imap_password'] ?? '' ),
			'secure'   => match ( $credentials['imap_encryption'] ?? 'ssl' ) {
				'ssl'   => 'ssl',
				'tls'   => 'tls',
				default => false,
			},
			// The library accepts any certificate unless told otherwise.
			'context'  => array(
				'ssl' => array(
					'verify_peer'      => true,
					'verify_peer_name' => true,
					'peer_name'        => $host,
				) + self::certificate_authorities(),
			),
		);

		return self::$client_factory ? ( self::$client_factory )( $settings ) : new Horde_Imap_Client_Socket( $settings );
	}

	/**
	 * WordPress's certificate list, for servers whose PHP has none of its own.
	 *
	 * @return array{cafile?:string}
	 */
	private static function certificate_authorities(): array {
		$paths = openssl_get_cert_locations();
		foreach ( array( 'ini_cafile', 'ini_capath', 'default_cert_file', 'default_cert_dir' ) as $key ) {
			$path = (string) ( $paths[ $key ] ?? '' );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may hide the system's list.
			if ( '' !== $path && ( @is_file( $path ) || ( @is_dir( $path ) && count( (array) @scandir( $path ) ) > 2 ) ) ) {
				return array();
			}
		}
		return array( 'cafile' => ABSPATH . 'wp-includes/certificates/ca-bundle.crt' );
	}

	/**
	 * Folder from its name. Names saved in IMAP's own encoding (`Entw&APw-rfe`) keep working.
	 *
	 * @param string $name Folder name.
	 */
	private static function folder( string $name ): Horde_Imap_Client_Mailbox {
		$encoded = preg_match( '/&[A-Za-z0-9+,]*-/', $name );
		return Horde_Imap_Client_Mailbox::get( $name, (bool) $encoded );
	}

	private static function address( \Horde_Mail_Rfc822_List $addresses ): string {
		$address = $addresses->first();
		return $address instanceof \Horde_Mail_Rfc822_Address && '' !== (string) $address->mailbox && '' !== (string) $address->host ? (string) $address->bare_address_idn : '';
	}

	private static function query( string $criteria ): Horde_Imap_Client_Search_Query {
		$query = new Horde_Imap_Client_Search_Query();
		$query->charset( 'UTF-8', false );

		preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"|(\S+)/s', $criteria, $tokens, PREG_SET_ORDER );
		$value = static function () use ( &$tokens ): string {
			$token = array_shift( $tokens );
			if ( null === $token ) {
				throw new InvalidEmailSearch( 'The email search is missing a value.' );
			}
			return $token[2] ?? (string) preg_replace( '/\\\\(.)/s', '$1', $token[1] ?? '' );
		};
		$date  = static function () use ( $value ): \DateTime {
			$text = $value();
			$date = \DateTime::createFromFormat( '!j-M-Y', $text, new \DateTimeZone( 'UTC' ) );
			if ( ! $date ) {
				throw new InvalidEmailSearch( sprintf( 'Write email search dates like 1-Dec-2026, not "%s".', $text ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as a WP_Error.
			}
			return $date;
		};

		while ( $tokens ) {
			$key = strtoupper( $value() );
			if ( isset( self::FLAG_SEARCHES[ $key ] ) ) {
				$query->flag( ...self::FLAG_SEARCHES[ $key ] );
				continue;
			}
			match ( $key ) {
				'ALL'                                => null,
				'NEW'                                => $query->newMsgs( true ),
				'OLD'                                => $query->newMsgs( false ),
				'KEYWORD'                            => $query->flag( $value(), true ),
				'UNKEYWORD'                          => $query->flag( $value(), false ),
				'FROM', 'TO', 'CC', 'BCC', 'SUBJECT' => $query->headerText( $key, $value() ),
				'BODY'                               => $query->text( $value(), true ),
				'TEXT'                               => $query->text( $value(), false ),
				'SINCE'                              => $query->dateSearch( $date(), Horde_Imap_Client_Search_Query::DATE_SINCE, false ),
				'BEFORE'                             => $query->dateSearch( $date(), Horde_Imap_Client_Search_Query::DATE_BEFORE, false ),
				'ON'                                 => $query->dateSearch( $date(), Horde_Imap_Client_Search_Query::DATE_ON, false ),
				default                              => throw new InvalidEmailSearch( sprintf( '"%s" is not an email search key.', $key ) ), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as a WP_Error.
			};
		}
		return $query;
	}

	/**
	 * @param \Horde_Imap_Client_Socket|null $client IMAP client.
	 */
	private static function close( ?object $client ): void {
		try {
			$client?->logout();
		} catch ( \Horde_Exception ) {
			return;
		}
	}
}
