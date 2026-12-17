<?php
/**
 * Smoke test: PublicAddressGuard classifies addresses and pins the
 * validated address on the HTTP transport.
 *
 * Run with: php tests/public-address-guard-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace WpOrg\Requests {
	class Exception extends \Exception {
		public function __construct( $message = '', $type = '' ) {
			parent::__construct( (string) $message );
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {
		private $code;
		private $message;
		public function __construct( $code = '', $message = '' ) {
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
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- stub.
	}

	$GLOBALS['pag_actions'] = array();
	function add_action( $hook, $callback ) {
		$GLOBALS['pag_actions'][ $hook ][] = $callback;
		return true;
	}
	function remove_action( $hook, $callback ) {
		$GLOBALS['pag_actions'][ $hook ] = array_values( array_filter( $GLOBALS['pag_actions'][ $hook ] ?? array(), static fn( $cb ) => $cb !== $callback ) );
		return true;
	}

	require dirname( __DIR__ ) . '/inc/Core/Http/PublicAddressGuard.php';

	use DataMachine\Core\Http\PublicAddressGuard as G;

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		} else {
			echo "ok - {$msg}\n";
		}
	};

	/* Classification. */
	foreach ( array( '127.0.0.1', '10.1.1.1', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '198.18.0.1', '224.0.0.1', '240.0.0.1', '0.0.0.0', '::1', '::', '::7f00:1', '::ffff:127.0.0.1', '64:ff9b::a9fe:a9fe', '64:ff9b:1::1', '2002:a9fe:a9fe::', '2001::1', 'fc00::1', 'fd12::1', 'fe80::1', 'fec0::1', 'ff02::1', '2001:db8::1' ) as $ip ) {
		$check( ! G::is_public_ip( $ip ), "{$ip} is not public" );
	}
	foreach ( array( '8.8.8.8', '93.184.216.34', '2606:4700::1111', '64:ff9b::808:808', '2002:808:808::' ) as $ip ) {
		$check( G::is_public_ip( $ip ), "{$ip} is public" );
	}

	/* Host resolution. */
	$dns        = array(
		'public.example' => array( '93.184.216.34' ),
		'mixed.example'  => array( '93.184.216.34', '10.0.0.1' ),
	);
	G::$resolver = static function ( $host ) use ( &$dns ) {
		return $dns[ $host ] ?? array();
	};
	$check( array( '93.184.216.34' ) === G::resolve_public_host( 'public.example' ), 'public host resolves' );
	$check( 'host_not_public' === G::resolve_public_host( 'mixed.example' )->get_error_code(), 'any non-public answer refuses the host' );
	$check( 'host_internal' === G::resolve_public_host( 'mail.internal' )->get_error_code(), 'internal suffix refused' );
	$check( 'host_internal' === G::resolve_public_host( 'intranet' )->get_error_code(), 'single-label host refused' );
	$check( 'host_unresolvable' === G::resolve_public_host( 'nowhere.example' )->get_error_code(), 'unresolvable host reported' );
	$check( 'host_not_public' === G::resolve_public_host( '127.0.0.1' )->get_error_code(), 'loopback literal refused' );

	/* Pinning: hooks are installed only for the request, and rewrite plain http sockets. */
	$seen = null;
	G::with_pinned_resolution(
		'http://public.example/path',
		array( '93.184.216.34' ),
		static function () use ( &$seen ) {
			$socket = 'tcp://public.example:80';
			foreach ( $GLOBALS['pag_actions']['requests-fsockopen.remote_socket'] ?? array() as $cb ) {
				$cb( $socket );
			}
			$seen = $socket;
			return true;
		}
	);
	$check( 'tcp://93.184.216.34:80' === $seen, 'plain http socket connects to the pinned address' );
	$check( empty( $GLOBALS['pag_actions']['http_api_curl'] ) && empty( $GLOBALS['pag_actions']['requests-fsockopen.remote_socket'] ), 'pin hooks removed after the request' );

	$other = 'tcp://elsewhere.example:80';
	G::with_pinned_resolution(
		'http://public.example/',
		array( '93.184.216.34' ),
		static function () use ( &$other ) {
			foreach ( $GLOBALS['pag_actions']['requests-fsockopen.remote_socket'] ?? array() as $cb ) {
				$cb( $other );
			}
		}
	);
	$check( 'tcp://elsewhere.example:80' === $other, 'other hosts are left alone' );

	/* TLS over fsockopen: a changed answer refuses the connection. */
	$dns['public.example'] = array( '169.254.169.254' );
	$refused               = false;
	set_error_handler( static fn() => true );
	try {
		G::with_pinned_resolution(
			'https://public.example/',
			array( '93.184.216.34' ),
			static function () {
				$socket = 'ssl://public.example:443';
				foreach ( $GLOBALS['pag_actions']['requests-fsockopen.remote_socket'] ?? array() as $cb ) {
					$cb( $socket );
				}
			}
		);
	} catch ( \WpOrg\Requests\Exception $e ) {
		$refused = true;
	}
	restore_error_handler();
	$check( $refused, 'TLS connection refused when the host re-resolves elsewhere' );

	/* cURL: CURLOPT_RESOLVE is applied to the handle for the pinned host. */
	if ( function_exists( 'curl_init' ) ) {
		$applied = false;
		G::with_pinned_resolution(
			'https://public.example/',
			array( '93.184.216.34' ),
			static function () use ( &$applied ) {
				$handle = curl_init();
				foreach ( $GLOBALS['pag_actions']['http_api_curl'] ?? array() as $cb ) {
					$cb( $handle, array(), 'https://public.example/' );
					$applied = true;
				}
			}
		);
		$check( $applied, 'cURL pin hook runs on the request handle' );
	}

	if ( $failures ) {
		fwrite( STDERR, "{$failures} failure(s).\n" );
		exit( 1 );
	}
	echo "Public address guard smoke passed.\n";
}
