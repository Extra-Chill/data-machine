<?php
/**
 * Where principal-owned mailboxes may connect.
 *
 * Named mailboxes are configured by individual users or agents, so their
 * IMAP and SMTP endpoints are held to public mail servers on standard mail
 * ports, and connection failures are reported generically. The site default
 * mailbox is configured by administrators and is not restricted.
 *
 * {@see \DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth::resolve_mailbox()}
 * marks credentials of named mailboxes with {@see self::RESTRICTED}; every
 * connection site calls {@see self::check()} before connecting.
 *
 * @package DataMachine\Core\Email
 */

namespace DataMachine\Core\Email;

use DataMachine\Core\Http\PublicAddressGuard;

defined( 'ABSPATH' ) || exit;

final class MailboxEndpointPolicy {

	/**
	 * Credential key marking a principal-owned (restricted) mailbox.
	 */
	public const RESTRICTED = '_datamachine_endpoint_restricted';

	/**
	 * Generic connection failure message for restricted mailboxes.
	 */
	public const CONNECTION_FAILED = 'Could not connect to the mailbox server. Check the host, port, and credentials.';

	/**
	 * Standard ports per protocol.
	 */
	private const DEFAULT_PORTS = array(
		'imap' => array( 143, 993 ),
		'smtp' => array( 25, 465, 587 ),
	);

	/**
	 * Allowed ports for a protocol.
	 *
	 * @param string $protocol `imap` or `smtp`.
	 * @return int[]
	 */
	public static function allowed_ports( string $protocol ): array {
		/**
		 * Filter the ports principal-owned mailboxes may connect to.
		 *
		 * @param int[]  $ports    Allowed ports.
		 * @param string $protocol `imap` or `smtp`.
		 */
		$ports = (array) apply_filters( 'datamachine_mailbox_allowed_ports', self::DEFAULT_PORTS[ $protocol ] ?? array(), $protocol );
		return array_values( array_map( 'intval', $ports ) );
	}

	/**
	 * Validate the endpoints of a mailbox configuration.
	 *
	 * Checks the IMAP endpoint and, when configured, the SMTP endpoint.
	 *
	 * @param array    $config    Mailbox credentials.
	 * @param string[] $protocols Protocols to check.
	 * @return true|\WP_Error
	 */
	public static function validate( array $config, array $protocols = array( 'imap', 'smtp' ) ) {
		foreach ( $protocols as $protocol ) {
			$host = $config[ $protocol . '_host' ] ?? '';
			if ( 'smtp' === $protocol && empty( $host ) ) {
				continue;
			}
			$port = (int) ( $config[ $protocol . '_port' ] ?? ( 'imap' === $protocol ? 993 : 587 ) );
			if ( ! in_array( $port, self::allowed_ports( $protocol ), true ) ) {
				return new \WP_Error(
					'email_port_not_allowed',
					sprintf( 'Use a standard %s port (%s).', strtoupper( $protocol ), implode( ', ', self::allowed_ports( $protocol ) ) ),
					array( 'status' => 400 )
				);
			}

			$host = is_string( $host ) ? strtolower( trim( $host ) ) : '';
			if ( '' === $host ) {
				return new \WP_Error( 'email_host_invalid', 'Provide a mailbox server hostname.', array( 'status' => 400 ) );
			}

			/**
			 * Allow a principal-owned mailbox to use a non-public server.
			 *
			 * @param bool   $allowed  Whether the host is allowed. Default false.
			 * @param string $host     Mailbox server host.
			 * @param string $protocol `imap` or `smtp`.
			 */
			if ( apply_filters( 'datamachine_mailbox_allow_private_host', false, $host, $protocol ) ) {
				continue;
			}

			$resolved = PublicAddressGuard::resolve_public_host( $host );
			if ( is_wp_error( $resolved ) ) {
				return new \WP_Error( 'email_host_not_allowed', sprintf( 'The %s server must be a public mail server.', strtoupper( $protocol ) ), array( 'status' => 400 ) );
			}
		}

		return true;
	}

	/**
	 * Whether credentials belong to a restricted (principal-owned) mailbox.
	 *
	 * @param array $credentials Mailbox credentials.
	 * @return bool
	 */
	public static function is_restricted( array $credentials ): bool {
		return ! empty( $credentials[ self::RESTRICTED ] );
	}

	/**
	 * Check one endpoint right before connecting.
	 *
	 * @param array  $credentials Mailbox credentials.
	 * @param string $protocol    `imap` or `smtp`.
	 * @return true|\WP_Error
	 */
	public static function check( array $credentials, string $protocol ) {
		return self::is_restricted( $credentials ) ? self::validate( $credentials, array( $protocol ) ) : true;
	}

	/**
	 * Connection failure message: detailed for the site mailbox, generic for
	 * principal-owned mailboxes.
	 *
	 * @param array  $credentials Mailbox credentials.
	 * @param string $prefix      Message prefix for the detailed form.
	 * @param string $detail      Underlying error detail.
	 * @return string
	 */
	public static function connection_error( array $credentials, string $prefix, string $detail ): string {
		return self::is_restricted( $credentials ) ? self::CONNECTION_FAILED : $prefix . $detail;
	}
}
