<?php
/**
 * Public network address policy for outbound connections.
 *
 * One place that decides whether a host or IP is publicly routable, resolves
 * hostnames, and pins the validated address for the HTTP request that
 * follows so the transport cannot resolve the name a second time to a
 * different address.
 *
 * Used by web-fetch (every hop), mailbox endpoint validation and any other
 * outbound connection whose target is influenced by a non-operator.
 *
 * @package DataMachine\Core\Http
 */

namespace DataMachine\Core\Http;

defined( 'ABSPATH' ) || exit;

final class PublicAddressGuard {

	/**
	 * Host resolver override for tests: callable( string $host ): string[].
	 *
	 * @var callable|null
	 */
	public static $resolver = null;

	/**
	 * IPv4 ranges that are never publicly routable.
	 *
	 * Loopback, RFC 1918, CGNAT, link-local, IETF protocol assignments,
	 * documentation, benchmarking (198.18.0.0/15), 6to4 relay anycast,
	 * multicast, reserved and broadcast.
	 */
	private const BLOCKED_V4 = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
	);

	/**
	 * IPv6 ranges that are never publicly routable.
	 *
	 * Ranges that embed an IPv4 address (NAT64, 6to4) are handled separately
	 * in is_public_ip() so the embedded address is checked instead.
	 */
	private const BLOCKED_V6 = array(
		'::/96',            // Unspecified, loopback and IPv4-compatible.
		'::ffff:0:0/96',    // IPv4-mapped.
		'::ffff:0:0:0/96',  // IPv4-translated (SIIT).
		'64:ff9b:1::/48',   // Local-use NAT64.
		'100::/64',         // Discard-only.
		'2001::/23',        // IETF protocol assignments (incl. Teredo, ORCHID, benchmarking).
		'2001:db8::/32',    // Documentation.
		'3fff::/20',        // Documentation.
		'5f00::/16',        // SRv6 SIDs.
		'fc00::/7',         // Unique local.
		'fe80::/10',        // Link-local.
		'fec0::/10',        // Site-local (deprecated).
		'ff00::/8',         // Multicast.
	);

	/**
	 * Whether an IP address is publicly routable.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 * @return bool
	 */
	public static function is_public_ip( string $ip ): bool {
		$ip = trim( $ip, " \t\n\r\0\x0B[]" );
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}

		if ( 4 === strlen( $packed ) ) {
			return self::is_public_v4( $packed );
		}

		// NAT64 well-known prefix 64:ff9b::/96 embeds the IPv4 target in the low 32 bits.
		if ( self::in_cidr( $packed, '64:ff9b::/96' ) ) {
			return self::is_public_v4( substr( $packed, 12, 4 ) );
		}

		// 6to4 2002::/16 embeds the IPv4 address in bits 16-47.
		if ( self::in_cidr( $packed, '2002::/16' ) ) {
			return self::is_public_v4( substr( $packed, 2, 4 ) );
		}

		foreach ( self::BLOCKED_V6 as $cidr ) {
			if ( self::in_cidr( $packed, $cidr ) ) {
				return false;
			}
		}

		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Whether a hostname is an obviously internal name.
	 *
	 * @param string $host Lowercase hostname.
	 * @return bool
	 */
	public static function is_internal_hostname( string $host ): bool {
		$host = rtrim( strtolower( $host ), '.' );
		if ( '' === $host || 'localhost' === $host ) {
			return true;
		}
		foreach ( array( '.localhost', '.local', '.internal', '.localdomain', '.home.arpa' ) as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return true;
			}
		}
		// Single-label names resolve through local search domains.
		return false === strpos( $host, '.' ) && false === filter_var( $host, FILTER_VALIDATE_IP );
	}

	/**
	 * Resolve a host to IPv4 and IPv6 addresses.
	 *
	 * @param string $host Hostname or IP literal.
	 * @return string[]
	 */
	public static function resolve_host( string $host ): array {
		$host = trim( strtolower( $host ), '[]' );
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}

		if ( is_callable( self::$resolver ) ) {
			return array_values( array_filter( array_map( 'strval', (array) call_user_func( self::$resolver, $host ) ) ) );
		}

		$ips = (array) gethostbynamel( $host );
		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS failures surface as an empty result.
			foreach ( (array) $records as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		return array_values( array_unique( array_filter( array_map( 'strval', $ips ) ) ) );
	}

	/**
	 * Resolve a host and require every address to be public.
	 *
	 * @param string $host Hostname or IP literal.
	 * @return string[]|\WP_Error Public addresses, or an error code of
	 *                            `host_internal`, `host_unresolvable` or `host_not_public`.
	 */
	public static function resolve_public_host( string $host ) {
		$host = trim( strtolower( $host ), '[]' );
		if ( false === filter_var( $host, FILTER_VALIDATE_IP ) && self::is_internal_hostname( $host ) ) {
			return new \WP_Error( 'host_internal', sprintf( '%s is an internal host.', $host ) );
		}

		$ips = self::resolve_host( $host );
		if ( empty( $ips ) ) {
			return new \WP_Error( 'host_unresolvable', sprintf( '%s could not be resolved.', $host ) );
		}

		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return new \WP_Error( 'host_not_public', sprintf( '%s resolves to a non-public address.', $host ) );
			}
		}

		return $ips;
	}

	/**
	 * Run an HTTP request with the host pinned to already-validated addresses.
	 *
	 * cURL gets CURLOPT_RESOLVE for the host and port. The fsockopen
	 * transport connects to the pinned IP for plain http, and for https
	 * refuses the connection if a fresh lookup no longer matches the
	 * validated addresses. Redirects must be disabled by the caller and
	 * followed hop by hop so each new host is validated and pinned.
	 *
	 * @param string   $url     Request URL.
	 * @param string[] $ips     Validated public addresses for the URL host.
	 * @param callable $request Callback that performs the request.
	 * @return mixed Return value of $request.
	 */
	public static function with_pinned_resolution( string $url, array $ips, callable $request ) {
		$parts = wp_parse_url( $url );
		$host  = strtolower( trim( (string) ( is_array( $parts ) ? ( $parts['host'] ?? '' ) : '' ), '[]' ) );
		$ips   = array_values( array_filter( $ips, array( self::class, 'is_public_ip' ) ) );

		if ( '' === $host || empty( $ips ) || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return $request();
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'http' ) );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		$pinned = $ips[0];

		$curl = static function ( $handle, $args = array(), $request_url = '' ) use ( $host, $port, $pinned ): void {
			unset( $args );
			$request_host = strtolower( trim( (string) wp_parse_url( (string) $request_url, PHP_URL_HOST ), '[]' ) );
			if ( '' !== $request_host && $request_host !== $host ) {
				return;
			}
			if ( defined( 'CURLOPT_RESOLVE' ) ) {
				$address = false !== strpos( $pinned, ':' ) ? '[' . $pinned . ']' : $pinned;
				curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . $address ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Pins the validated address on the WordPress HTTP cURL handle.
			}
		};

		$fsockopen = static function ( &$remote_socket ) use ( $host, $port, $pinned, $ips ): void {
			if ( ! is_string( $remote_socket ) || ! preg_match( '#^(tcp|ssl)://(.+):(\d+)$#i', $remote_socket, $m ) ) {
				return;
			}
			if ( strtolower( trim( $m[2], '[]' ) ) !== $host || (int) $m[3] !== $port ) {
				return;
			}
			if ( 'tcp' === strtolower( $m[1] ) ) {
				$address       = false !== strpos( $pinned, ':' ) ? '[' . $pinned . ']' : $pinned;
				$remote_socket = 'tcp://' . $address . ':' . $port;
				return;
			}
			// TLS peer verification needs the hostname; refuse if it now resolves elsewhere.
			$fresh = self::resolve_host( $host );
			if ( empty( $fresh ) || array_diff( $fresh, $ips ) ) {
				restore_error_handler();
				throw new \WpOrg\Requests\Exception( 'Host resolution changed during the request.', 'pinned_resolution_mismatch' );
			}
		};

		add_action( 'http_api_curl', $curl, 999, 3 );
		add_action( 'requests-fsockopen.remote_socket', $fsockopen, 999, 1 );
		try {
			return $request();
		} finally {
			remove_action( 'http_api_curl', $curl, 999 );
			remove_action( 'requests-fsockopen.remote_socket', $fsockopen, 999 );
		}
	}

	/**
	 * Whether a packed IPv4 address is public.
	 *
	 * @param string $packed 4-byte packed address.
	 * @return bool
	 */
	private static function is_public_v4( string $packed ): bool {
		foreach ( self::BLOCKED_V4 as $cidr ) {
			if ( self::in_cidr( $packed, $cidr ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a packed address falls inside a CIDR range of the same family.
	 *
	 * @param string $packed Packed address (4 or 16 bytes).
	 * @param string $cidr   Range in `address/prefix` form.
	 * @return bool
	 */
	private static function in_cidr( string $packed, string $cidr ): bool {
		[ $network, $bits ] = explode( '/', $cidr );
		$network            = inet_pton( $network );
		if ( false === $network || strlen( $network ) !== strlen( $packed ) ) {
			return false;
		}

		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( $bytes > 0 && substr( $packed, 0, $bytes ) !== substr( $network, 0, $bytes ) ) {
			return false;
		}

		$remainder = $bits % 8;
		if ( 0 === $remainder ) {
			return true;
		}

		$mask = ( 0xFF << ( 8 - $remainder ) ) & 0xFF;
		return ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask );
	}
}
