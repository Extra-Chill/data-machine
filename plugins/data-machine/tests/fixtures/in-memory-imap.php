<?php
/**
 * In-memory IMAP server for ImapMailbox: raw messages in, the mail library's own parsed objects out.
 *
 * Loads only the mail library, so tests without WordPress can use it.
 *
 * @package DataMachine\Tests
 */

use DataMachine\Core\Email\ImapMailbox;

( static function (): void {
	if ( class_exists( 'Horde_Imap_Client_Ids' ) ) {
		return; // The plugin is loaded, so everything autoloads.
	}
	$composer = dirname( __DIR__, 2 ) . '/vendor/composer/';
	if ( ! class_exists( 'Composer\Autoload\ClassLoader' ) ) {
		require $composer . 'ClassLoader.php';
	}
	$loader = new Composer\Autoload\ClassLoader();
	foreach ( require $composer . 'autoload_namespaces.php' as $prefix => $paths ) {
		$loader->set( $prefix, $paths );
	}
	foreach ( require $composer . 'autoload_psr4.php' as $prefix => $paths ) {
		if ( str_starts_with( $prefix, 'Horde' ) ) {
			$loader->setPsr4( $prefix, $paths );
		}
	}
	$loader->register();
	foreach ( array( 'Core/Http/PublicAddressGuard', 'Core/Email/MailboxEndpointPolicy', 'Core/Email/InvalidEmailSearch', 'Core/Email/ImapMailbox' ) as $file ) {
		require_once dirname( __DIR__, 2 ) . "/inc/{$file}.php";
	}
} )();

final class InMemoryImap {

	/** @var array<int,string> Raw messages by UID. */
	public array $messages = array();
	/** @var array<string,int[]> UIDs by built search; every message when a search is not listed. */
	public array $searches = array();
	/** @var array<int,array{string,mixed}> What was asked of the server. */
	public array $log = array();
	/** Settings of the last connection. */
	public array $settings = array();

	/** Answer every connection made through ImapMailbox. */
	public static function install(): self {
		$server                      = new self();
		ImapMailbox::$client_factory = static function ( array $settings ) use ( $server ): self {
			$server->settings = $settings;
			return $server;
		};
		return $server;
	}

	public function count( string $operation ): int {
		return count( array_filter( $this->log, static fn( array $entry ): bool => $operation === $entry[0] ) );
	}

	public function login(): void {}

	public function openMailbox(): void {}

	public function logout(): void {
		$this->log[] = array( 'closed', null );
	}

	public function search( $folder, Horde_Imap_Client_Search_Query $query ): array {
		$criteria    = (string) $query;
		$this->log[] = array( 'search', $criteria );
		return array( 'match' => new Horde_Imap_Client_Ids( $this->searches[ $criteria ] ?? array_keys( $this->messages ) ) );
	}

	public function append( $folder, array $messages ): void {
		$this->log[] = array( 'append', array( (string) $folder, $messages[0]['data'] ) );
	}

	public function store( $folder, array $options ): void {
		$this->log[] = array( 'store', array( $options['ids']->ids, $options['add'] ?? array() ) );
	}

	public function fetch( $folder, Horde_Imap_Client_Fetch_Query $query, array $options ): array {
		$uid = $options['ids']->ids[0];
		$raw = $this->messages[ $uid ] ?? null;
		if ( null === $raw ) {
			return array();
		}
		$headers = Horde_Mime_Headers::parseHeaders( $raw );
		$message = Horde_Mime_Part::parseMessage( $raw );
		$result  = new Horde_Imap_Client_Data_Fetch();
		foreach ( $query as $type => $wanted ) {
			switch ( $type ) {
				case Horde_Imap_Client::FETCH_ENVELOPE:
					$this->log[] = array( 'headers', $uid );
					$envelope    = array();
					foreach ( array( 'Subject', 'From', 'To', 'Reply-To', 'Date', 'Message-ID', 'In-Reply-To' ) as $name ) {
						$header = $headers->getHeader( $name );
						if ( $header ) {
							$envelope[ strtolower( str_replace( '-', '_', $name ) ) ] = $header->value;
						}
					}
					$result->setEnvelope( new Horde_Imap_Client_Data_Envelope( $envelope ) );
					break;
				case Horde_Imap_Client::FETCH_SIZE:
					$result->setSize( strlen( $raw ) );
					break;
				case Horde_Imap_Client::FETCH_STRUCTURE:
					$result->setStructure( $message );
					break;
				case Horde_Imap_Client::FETCH_HEADERTEXT:
					$result->setHeaderText( 0, explode( "\r\n\r\n", $raw, 2 )[0] . "\r\n\r\n" );
					break;
				case Horde_Imap_Client::FETCH_FULLMSG:
					$this->must_peek( $wanted );
					$result->setFullMsg( $raw );
					break;
				case Horde_Imap_Client::FETCH_BODYPART:
					$id          = (string) array_key_first( $wanted );
					$this->log[] = array( 'body', $uid );
					$this->must_peek( $wanted[ $id ] );
					$part = $message->getPart( $id );
					$result->setBodyPart( $id, $part->toString( array( 'encode' => Horde_Mime_Part::ENCODE_8BIT ) ) );
					break;
			}
		}
		return array( $uid => $result );
	}

	private function must_peek( array $options ): void {
		if ( empty( $options['peek'] ) ) {
			throw new LogicException( 'Reading a message must not mark it as read.' );
		}
	}
}
