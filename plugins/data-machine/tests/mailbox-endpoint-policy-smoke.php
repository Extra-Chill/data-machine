<?php
/**
 * Smoke test: principal-owned mailboxes connect only to public servers on
 * standard ports, and report connection failures generically.
 *
 * Run with: php tests/mailbox-endpoint-policy-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {
		private $code;
		private $message;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
	}
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	$GLOBALS['mep_filters'] = array();
	function apply_filters( $hook, $value, ...$args ) {
		return isset( $GLOBALS['mep_filters'][ $hook ] ) ? $GLOBALS['mep_filters'][ $hook ]( $value, ...$args ) : $value;
	}

	require dirname( __DIR__ ) . '/inc/Core/Http/PublicAddressGuard.php';
	require dirname( __DIR__ ) . '/inc/Core/Email/MailboxEndpointPolicy.php';

	use DataMachine\Core\Email\MailboxEndpointPolicy as P;
	use DataMachine\Core\Http\PublicAddressGuard;

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		} else {
			echo "ok - {$msg}\n";
		}
	};

	$dns                        = array(
		'imap.mail.example' => array( '93.184.216.34' ),
		'smtp.mail.example' => array( '93.184.216.35' ),
		'intranet.example'  => array( '10.0.0.5' ),
		'rebind.example'    => array( '93.184.216.34', '127.0.0.1' ),
	);
	PublicAddressGuard::$resolver = static fn( $host ) => $dns[ $host ] ?? array();

	$base = array(
		'imap_host' => 'imap.mail.example',
		'imap_port' => 993,
		'smtp_host' => 'smtp.mail.example',
		'smtp_port' => 587,
	);

	$check( true === P::validate( $base ), 'public servers on standard ports are allowed' );
	$check( true === P::validate( array_merge( $base, array( 'imap_port' => 143, 'smtp_port' => 465 ) ) ), 'IMAP 143 and SMTP 465 are allowed' );
	$check( true === P::validate( array_merge( $base, array( 'smtp_host' => '' ) ) ), 'SMTP is optional' );

	$refused = array(
		'loopback IMAP'           => array( 'imap_host' => '127.0.0.1' ),
		'localhost IMAP'          => array( 'imap_host' => 'localhost' ),
		'metadata IMAP'           => array( 'imap_host' => '169.254.169.254' ),
		'private name IMAP'       => array( 'imap_host' => 'intranet.example' ),
		'mixed public/loopback'   => array( 'imap_host' => 'rebind.example' ),
		'unresolvable IMAP'       => array( 'imap_host' => 'nothing.example' ),
		'internal suffix SMTP'    => array( 'smtp_host' => 'mail.internal' ),
		'private SMTP'            => array( 'smtp_host' => '192.168.1.10' ),
		'non-mail IMAP port'      => array( 'imap_port' => 6379 ),
		'non-mail SMTP port'      => array( 'smtp_port' => 22 ),
	);
	foreach ( $refused as $label => $override ) {
		$check( is_wp_error( P::validate( array_merge( $base, $override ) ) ), "refused: {$label}" );
	}
	$error = P::validate( array_merge( $base, array( 'imap_host' => '10.1.2.3' ) ) );
	$check( false === strpos( $error->get_error_message(), '10.1.2.3' ), 'host errors do not echo resolution details' );

	/* Only restricted credentials are checked at connect time. */
	$check( true === P::check( array( 'imap_host' => '127.0.0.1', 'imap_port' => 9000 ), 'imap' ), 'site mailbox is not restricted' );
	$check( is_wp_error( P::check( array( P::RESTRICTED => true, 'imap_host' => '127.0.0.1', 'imap_port' => 993 ), 'imap' ) ), 'restricted mailbox is checked at connect time' );
	$check( true === P::check( array( P::RESTRICTED => true, 'imap_host' => '127.0.0.1', 'smtp_host' => 'smtp.mail.example', 'smtp_port' => 587 ), 'smtp' ), 'connect-time check covers only the protocol in use' );

	/* Connection errors. */
	$check( P::CONNECTION_FAILED === P::connection_error( array( P::RESTRICTED => true ), 'IMAP connection failed: ', 'Connection refused' ), 'restricted mailbox gets a generic connection error' );
	$check( 'IMAP connection failed: Connection refused' === P::connection_error( array(), 'IMAP connection failed: ', 'Connection refused' ), 'site mailbox keeps the detailed connection error' );

	/* Filters. */
	$GLOBALS['mep_filters']['datamachine_mailbox_allow_private_host'] = static fn( $allowed, $host ) => 'intranet.example' === $host;
	$check( true === P::validate( array_merge( $base, array( 'imap_host' => 'intranet.example' ) ) ), 'private hosts can be allowed through the filter' );
	$GLOBALS['mep_filters']['datamachine_mailbox_allowed_ports'] = static fn( $ports, $protocol ) => 'imap' === $protocol ? array_merge( $ports, array( 1143 ) ) : $ports;
	$check( true === P::validate( array_merge( $base, array( 'imap_port' => 1143 ) ) ), 'ports can be added through the filter' );
	$GLOBALS['mep_filters'] = array();

	/* Wiring: every connection site checks the endpoint and errors stay generic. */
	$root  = dirname( __DIR__ ) . '/inc/';
	$read  = static fn( $file ) => (string) file_get_contents( $root . $file );
	$check( false !== strpos( $read( 'Core/Steps/Fetch/Handlers/Email/EmailAuth.php' ), 'MailboxEndpointPolicy::RESTRICTED => true' ), 'named mailboxes are marked restricted on resolution' );
	$check( false !== strpos( $read( 'Abilities/Email/MailboxAbilities.php' ), 'MailboxEndpointPolicy::validate( $config )' ), 'mailbox connect validates endpoints' );
	$check( false !== strpos( $read( 'Core/Email/MailboxTransport.php' ), "MailboxEndpointPolicy::check( \$credentials, 'smtp' )" ), 'SMTP transport checks the endpoint' );

	/* Every IMAP connection goes through ImapMailbox, whose errors reach the caller. */
	require_once __DIR__ . '/fixtures/in-memory-imap.php';
	$server  = InMemoryImap::install();
	$open    = static fn( array $credentials ) => \DataMachine\Core\Email\ImapMailbox::with( $credentials, 'INBOX', static fn() => 'opened' );
	$private = array( P::RESTRICTED => true, 'imap_host' => '127.0.0.1', 'imap_port' => 993 );
	$check( is_wp_error( $open( $private ) ) && array() === $server->settings, 'a restricted mailbox on a private server is refused before connecting' );
	$check( 'opened' === $open( array( 'imap_host' => 'imap.mail.example' ) ), 'an allowed mailbox opens' );
	$check( 'ssl' === $server->settings['secure'] && true === $server->settings['context']['ssl']['verify_peer'] && true === $server->settings['context']['ssl']['verify_peer_name'], 'IMAP certificates are verified by default' );

	\DataMachine\Core\Email\ImapMailbox::$client_factory = static fn() => throw new Horde_Imap_Client_Exception( 'Connection refused by 10.0.0.5' );
	$check( P::CONNECTION_FAILED === $open( array( P::RESTRICTED => true, 'imap_host' => 'imap.mail.example', 'imap_port' => 993 ) )->get_error_message(), 'a restricted mailbox never sees the raw connection error' );
	$check( 'IMAP connection failed: Connection refused by 10.0.0.5' === $open( array( 'imap_host' => 'imap.mail.example' ) )->get_error_message(), 'a site mailbox sees why the connection failed' );

	if ( $failures ) {
		fwrite( STDERR, "{$failures} failure(s).\n" );
		exit( 1 );
	}
	echo "Mailbox endpoint policy smoke passed.\n";
}
