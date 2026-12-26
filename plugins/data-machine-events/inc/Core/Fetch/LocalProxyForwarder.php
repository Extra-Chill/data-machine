<?php
/**
 * In-process local forwarding proxy for authenticated upstream proxies.
 *
 * Chromium's `--proxy-server` flag cannot carry credentials, and putting
 * them on a command line would expose them in `ps`. Instead the renderer
 * starts this forwarder on 127.0.0.1 (random port), points Chromium at it
 * with a credential-free `--proxy-server=http://127.0.0.1:PORT`, and the
 * forwarder relays each connection to the real upstream proxy:
 *
 *   - http/https upstream: the request head (CONNECT or absolute-form) is
 *     passed through with a `Proxy-Authorization: Basic …` header injected.
 *   - socks5/socks5h upstream: the forwarder performs the SOCKS5 handshake
 *     (RFC 1928) with username/password auth (RFC 1929), then answers
 *     CONNECT with `200 Connection established` or rewrites plain-HTTP
 *     requests to origin-form.
 *
 * It runs inside the PHP process that drives Chromium: the renderer calls
 * pump() from its wait loop, so no extra process (and no credential on any
 * process command line or environment) is involved. Credentials live only in
 * this object's memory.
 *
 * @package DataMachineEvents\Core\Fetch
 */

namespace DataMachineEvents\Core\Fetch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions -- Raw socket I/O; WP_Filesystem does not apply to sockets.

class LocalProxyForwarder {

	private const MAX_HEAD_BYTES = 65536;

	private const CHUNK = 65536;

	private string $scheme;

	private string $host;

	private int $port;

	private string $user;

	private string $pass;

	private bool $has_credentials;

	private int $connect_timeout;

	/** @var resource|null */
	private $server = null;

	/**
	 * Open connections.
	 *
	 * @var array<int, array<string, mixed>> Keys: client, remote, state, head, to_client, to_remote, client_eof, remote_eof.
	 */
	private array $conns = array();

	private int $next_id = 0;

	/**
	 * @param string $proxy_url       Upstream proxy URL (`http://user:pass@host:port`, `socks5://user:pass@host:port`).
	 * @param int    $connect_timeout Upstream connect/handshake timeout, seconds.
	 * @throws \InvalidArgumentException When the proxy URL is unusable.
	 */
	public function __construct( string $proxy_url, int $connect_timeout = 15 ) {
		$parts = wp_parse_url( $proxy_url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			throw new \InvalidArgumentException( 'Invalid proxy URL' );
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'http' ) );
		if ( ! self::supportsScheme( $scheme ) ) {
			throw new \InvalidArgumentException( esc_html( sprintf( 'Unsupported proxy scheme for headless forwarding: %s', $scheme ) ) );
		}

		$this->scheme          = $scheme;
		$this->host            = trim( (string) $parts['host'], '[]' );
		$this->port            = isset( $parts['port'] ) ? (int) $parts['port'] : ProxyRouter::defaultPort( $scheme );
		$this->user            = rawurldecode( (string) ( $parts['user'] ?? '' ) );
		$this->pass            = rawurldecode( (string) ( $parts['pass'] ?? '' ) );
		$this->has_credentials = isset( $parts['user'] ) || isset( $parts['pass'] );
		$this->connect_timeout = max( 1, $connect_timeout );
	}

	/**
	 * Whether the forwarder can relay to an upstream proxy of this scheme.
	 *
	 * @param string $scheme Lowercase scheme.
	 */
	public static function supportsScheme( string $scheme ): bool {
		return in_array( $scheme, array( 'http', 'https', 'socks5', 'socks5h' ), true );
	}

	/**
	 * Whether a proxy URL needs the forwarder for Chromium (credentials, or a
	 * scheme Chromium can't use directly).
	 *
	 * @param string $proxy_url Proxy URL.
	 */
	public static function needed( string $proxy_url ): bool {
		$parts = '' === $proxy_url ? false : wp_parse_url( $proxy_url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}

		return isset( $parts['user'] ) || isset( $parts['pass'] ) || 'socks5h' === strtolower( (string) ( $parts['scheme'] ?? '' ) );
	}

	/**
	 * Start listening on a random loopback port.
	 *
	 * @return string|null Credential-free proxy address for Chromium (`http://127.0.0.1:PORT`), or null on failure.
	 */
	public function start(): ?string {
		$errno  = 0;
		$errstr = '';
		$server = @stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported via the null return.
		if ( ! is_resource( $server ) ) {
			return null;
		}

		stream_set_blocking( $server, false );
		$this->server = $server;

		return 'http://' . (string) stream_socket_get_name( $server, false );
	}

	/**
	 * Run one select round: accept, read, relay, write.
	 *
	 * @param float $seconds Maximum time to wait for activity.
	 */
	public function pump( float $seconds = 0.1 ): void {
		if ( ! is_resource( $this->server ) ) {
			if ( $seconds > 0 ) {
				usleep( (int) ( $seconds * 1000000 ) );
			}
			return;
		}

		$read  = array( 'server' => $this->server );
		$write = array();
		foreach ( $this->conns as $id => $conn ) {
			if ( ! $conn['client_eof'] ) {
				$read[ 'c' . $id ] = $conn['client'];
			}
			if ( is_resource( $conn['remote'] ) && ! $conn['remote_eof'] ) {
				$read[ 'r' . $id ] = $conn['remote'];
			}
			if ( '' !== $conn['to_client'] ) {
				$write[ 'c' . $id ] = $conn['client'];
			}
			if ( '' !== $conn['to_remote'] && is_resource( $conn['remote'] ) ) {
				$write[ 'r' . $id ] = $conn['remote'];
			}
		}

		$except = null;
		$sec    = (int) floor( $seconds );
		$usec   = (int) ( ( $seconds - $sec ) * 1000000 );
		$ready  = @stream_select( $read, $write, $except, $sec, $usec ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- EINTR is harmless here.
		if ( false === $ready || 0 === $ready ) {
			return;
		}

		foreach ( array_keys( $read ) as $key ) {
			if ( 'server' === $key ) {
				$this->accept();
				continue;
			}
			$id = (int) substr( (string) $key, 1 );
			if ( ! isset( $this->conns[ $id ] ) ) {
				continue;
			}
			if ( 'c' === $key[0] ) {
				$this->readClient( $id );
			} else {
				$this->readRemote( $id );
			}
		}

		foreach ( array_keys( $write ) as $key ) {
			$id = (int) substr( (string) $key, 1 );
			if ( ! isset( $this->conns[ $id ] ) ) {
				continue;
			}
			$this->flush( $id, 'c' === $key[0] ? 'client' : 'remote' );
		}

		$this->reap();
	}

	/**
	 * Close the listener and every open connection.
	 */
	public function close(): void {
		foreach ( array_keys( $this->conns ) as $id ) {
			$this->closeConn( $id );
		}
		if ( is_resource( $this->server ) ) {
			fclose( $this->server );
		}
		$this->server = null;
	}

	/**
	 * Number of open relayed connections.
	 */
	public function connectionCount(): int {
		return count( $this->conns );
	}

	/**
	 * Accept a pending client connection.
	 */
	private function accept(): void {
		$client = @stream_socket_accept( $this->server, 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Spurious wakeups return false.
		if ( ! is_resource( $client ) ) {
			return;
		}

		stream_set_blocking( $client, false );
		$this->conns[ $this->next_id++ ] = array(
			'client'     => $client,
			'remote'     => null,
			'state'      => 'head',
			'head'       => '',
			'to_client'  => '',
			'to_remote'  => '',
			'client_eof' => false,
			'remote_eof' => false,
		);
	}

	/**
	 * Read from a client: collect the request head, then relay.
	 *
	 * @param int $id Connection id.
	 */
	private function readClient( int $id ): void {
		$data = (string) fread( $this->conns[ $id ]['client'], self::CHUNK );
		if ( '' === $data ) {
			if ( feof( $this->conns[ $id ]['client'] ) ) {
				$this->conns[ $id ]['client_eof'] = true;
			}
			return;
		}

		if ( 'relay' === $this->conns[ $id ]['state'] ) {
			$this->conns[ $id ]['to_remote'] .= $data;
			return;
		}

		if ( 'head' !== $this->conns[ $id ]['state'] ) {
			return;
		}

		$this->conns[ $id ]['head'] .= $data;
		$end                         = strpos( $this->conns[ $id ]['head'], "\r\n\r\n" );
		if ( false === $end ) {
			if ( strlen( $this->conns[ $id ]['head'] ) > self::MAX_HEAD_BYTES ) {
				$this->fail( $id, '431 Request Header Fields Too Large' );
			}
			return;
		}

		$head = substr( $this->conns[ $id ]['head'], 0, $end + 4 );
		$rest = (string) substr( $this->conns[ $id ]['head'], $end + 4 );

		$this->conns[ $id ]['head'] = '';
		$this->openUpstream( $id, $head, $rest );
	}

	/**
	 * Read from the upstream side and queue it for the client.
	 *
	 * @param int $id Connection id.
	 */
	private function readRemote( int $id ): void {
		$data = (string) fread( $this->conns[ $id ]['remote'], self::CHUNK );
		if ( '' === $data ) {
			if ( feof( $this->conns[ $id ]['remote'] ) ) {
				$this->conns[ $id ]['remote_eof'] = true;
			}
			return;
		}

		$this->conns[ $id ]['to_client'] .= $data;
	}

	/**
	 * Write as much of a pending buffer as the socket accepts.
	 *
	 * @param int    $id   Connection id.
	 * @param string $side `client` or `remote`.
	 */
	private function flush( int $id, string $side ): void {
		$buffer_key = 'client' === $side ? 'to_client' : 'to_remote';
		$socket     = $this->conns[ $id ][ $side ];
		if ( ! is_resource( $socket ) || '' === $this->conns[ $id ][ $buffer_key ] ) {
			return;
		}

		$written = @fwrite( $socket, $this->conns[ $id ][ $buffer_key ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Broken pipes are handled below.
		if ( false === $written ) {
			$eof_key                           = 'client' === $side ? 'client_eof' : 'remote_eof';
			$this->conns[ $id ][ $eof_key ]    = true;
			$this->conns[ $id ][ $buffer_key ] = '';
			return;
		}

		$this->conns[ $id ][ $buffer_key ] = (string) substr( $this->conns[ $id ][ $buffer_key ], $written );
	}

	/**
	 * Close finished connections.
	 */
	private function reap(): void {
		foreach ( $this->conns as $id => $conn ) {
			$client_done = $conn['client_eof'] && '' === $conn['to_remote'];
			$remote_done = ( $conn['remote_eof'] || 'closed' === $conn['state'] ) && '' === $conn['to_client'];
			if ( $client_done || $remote_done ) {
				$this->closeConn( $id );
			}
		}
	}

	/**
	 * Close both sides of a connection.
	 *
	 * @param int $id Connection id.
	 */
	private function closeConn( int $id ): void {
		if ( ! isset( $this->conns[ $id ] ) ) {
			return;
		}
		foreach ( array( 'client', 'remote' ) as $side ) {
			if ( is_resource( $this->conns[ $id ][ $side ] ) ) {
				fclose( $this->conns[ $id ][ $side ] );
			}
		}
		unset( $this->conns[ $id ] );
	}

	/**
	 * Answer the client with an error status and close after flushing.
	 *
	 * @param int    $id     Connection id.
	 * @param string $status Status line suffix, e.g. `502 Bad Gateway`.
	 */
	private function fail( int $id, string $status ): void {
		$this->conns[ $id ]['to_client'] .= 'HTTP/1.1 ' . $status . "\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
		$this->conns[ $id ]['state']      = 'closed';
	}

	/**
	 * Connect to the upstream proxy for a parsed client request.
	 *
	 * @param int    $id   Connection id.
	 * @param string $head Client request head (ends with CRLFCRLF).
	 * @param string $rest Bytes received after the head.
	 */
	private function openUpstream( int $id, string $head, string $rest ): void {
		$request = self::parseRequestLine( $head );
		if ( null === $request ) {
			$this->fail( $id, '400 Bad Request' );
			return;
		}

		$is_connect = 'CONNECT' === $request['method'];
		$remote     = $this->connect( str_starts_with( $this->scheme, 'socks' ) ? 'tcp' : ( 'https' === $this->scheme ? 'tls' : 'tcp' ) );
		if ( null === $remote ) {
			$this->fail( $id, '502 Bad Gateway' );
			return;
		}

		if ( str_starts_with( $this->scheme, 'socks' ) ) {
			$target = self::requestTarget( $request );
			if ( null === $target || ! $this->socks5Handshake( $remote, $target['host'], $target['port'] ) ) {
				fclose( $remote );
				$this->fail( $id, '502 Bad Gateway' );
				return;
			}
			if ( $is_connect ) {
				$this->conns[ $id ]['to_client'] .= "HTTP/1.1 200 Connection established\r\n\r\n";
				$outbound                         = $rest;
			} else {
				$outbound = self::toOriginForm( $head ) . $rest;
			}
		} else {
			$outbound = self::rewriteHead( $head, $this->proxyAuthorization(), ! $is_connect ) . $rest;
		}

		stream_set_blocking( $remote, false );
		$this->conns[ $id ]['remote']     = $remote;
		$this->conns[ $id ]['state']      = 'relay';
		$this->conns[ $id ]['to_remote'] .= $outbound;
	}

	/**
	 * Open a blocking connection to the upstream proxy.
	 *
	 * @param string $transport `tcp` or `tls`.
	 * @return resource|null
	 */
	private function connect( string $transport ) {
		$errno   = 0;
		$errstr  = '';
		$host    = false !== strpos( $this->host, ':' ) ? '[' . $this->host . ']' : $this->host;
		$context = stream_context_create(
			array(
				'ssl' => array(
					'peer_name'        => $this->host,
					'verify_peer'      => true,
					'verify_peer_name' => true,
				),
			)
		);
		$remote  = @stream_socket_client( $transport . '://' . $host . ':' . $this->port, $errno, $errstr, $this->connect_timeout, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure answered with 502.
		if ( ! is_resource( $remote ) ) {
			return null;
		}

		stream_set_timeout( $remote, $this->connect_timeout );

		return $remote;
	}

	/**
	 * `Proxy-Authorization` header value, or null without credentials.
	 */
	private function proxyAuthorization(): ?string {
		if ( ! $this->has_credentials ) {
			return null;
		}

		return 'Basic ' . base64_encode( $this->user . ':' . $this->pass ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 7617 Basic proxy auth.
	}

	/**
	 * Run a SOCKS5 CONNECT handshake on a blocking socket.
	 *
	 * @param resource $remote Socket to the SOCKS5 server.
	 * @param string   $host   Target host (sent as a domain name, socks5h-style).
	 * @param int      $port   Target port.
	 */
	private function socks5Handshake( $remote, string $host, int $port ): bool {
		fwrite( $remote, self::socks5Greeting( $this->has_credentials ) );
		$choice = self::readExactly( $remote, 2 );
		if ( null === $choice || "\x05" !== $choice[0] ) {
			return false;
		}

		if ( "\x02" === $choice[1] ) {
			if ( ! $this->has_credentials ) {
				return false;
			}
			fwrite( $remote, self::socks5AuthRequest( $this->user, $this->pass ) );
			$status = self::readExactly( $remote, 2 );
			if ( null === $status || "\x00" !== $status[1] ) {
				return false;
			}
		} elseif ( "\x00" !== $choice[1] ) {
			return false;
		}

		fwrite( $remote, self::socks5ConnectRequest( $host, $port ) );
		$reply = self::readExactly( $remote, 4 );
		if ( null === $reply || "\x05" !== $reply[0] || "\x00" !== $reply[1] ) {
			return false;
		}

		$atyp = ord( $reply[3] );
		if ( 1 === $atyp ) {
			$skip = 4;
		} elseif ( 4 === $atyp ) {
			$skip = 16;
		} elseif ( 3 === $atyp ) {
			$len  = self::readExactly( $remote, 1 );
			$skip = null === $len ? -1 : ord( $len );
		} else {
			return false;
		}

		return $skip >= 0 && null !== self::readExactly( $remote, $skip + 2 );
	}

	/**
	 * Read exactly N bytes from a blocking socket.
	 *
	 * @param resource $socket Socket.
	 * @param int      $length Bytes.
	 */
	private static function readExactly( $socket, int $length ): ?string {
		$data = '';
		$have = 0;
		while ( $have < $length ) {
			$chunk = fread( $socket, max( 1, $length - $have ) );
			if ( false === $chunk || '' === $chunk ) {
				return null;
			}
			$data .= $chunk;
			$have += strlen( $chunk );
		}

		return $data;
	}

	/**
	 * SOCKS5 method-selection greeting.
	 *
	 * @param bool $with_auth Offer username/password auth.
	 */
	public static function socks5Greeting( bool $with_auth ): string {
		return $with_auth ? "\x05\x02\x00\x02" : "\x05\x01\x00";
	}

	/**
	 * SOCKS5 username/password sub-negotiation (RFC 1929).
	 *
	 * @param string $user Username (max 255 bytes).
	 * @param string $pass Password (max 255 bytes).
	 */
	public static function socks5AuthRequest( string $user, string $pass ): string {
		$user = substr( $user, 0, 255 );
		$pass = substr( $pass, 0, 255 );

		return "\x01" . pack( 'C', strlen( $user ) ) . $user . pack( 'C', strlen( $pass ) ) . $pass;
	}

	/**
	 * SOCKS5 CONNECT request with a domain-name (or IP literal) target.
	 *
	 * @param string $host Target host.
	 * @param int    $port Target port.
	 */
	public static function socks5ConnectRequest( string $host, int $port ): string {
		$host = trim( $host, '[]' );
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$address = "\x01" . inet_pton( $host );
		} elseif ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$address = "\x04" . inet_pton( $host );
		} else {
			$host    = substr( $host, 0, 255 );
			$address = "\x03" . pack( 'C', strlen( $host ) ) . $host;
		}

		return "\x05\x01\x00" . $address . pack( 'n', $port );
	}

	/**
	 * Parse the request line of an HTTP request head.
	 *
	 * @param string $head Request head.
	 * @return array{method: string, target: string, version: string}|null
	 */
	public static function parseRequestLine( string $head ): ?array {
		$line = strtok( $head, "\r\n" );
		if ( false === $line || ! preg_match( '#^([A-Z]+) (\S+) (HTTP/1\.[01])$#', $line, $m ) ) {
			return null;
		}

		return array(
			'method'  => $m[1],
			'target'  => $m[2],
			'version' => $m[3],
		);
	}

	/**
	 * Destination host/port of a proxy request (CONNECT authority or absolute URL).
	 *
	 * @param array{method: string, target: string, version: string} $request Parsed request line.
	 * @return array{host: string, port: int}|null
	 */
	public static function requestTarget( array $request ): ?array {
		if ( 'CONNECT' === $request['method'] ) {
			if ( ! preg_match( '#^\[?([^\]]+?)\]?:(\d+)$#', $request['target'], $m ) ) {
				return null;
			}
			return array(
				'host' => $m[1],
				'port' => (int) $m[2],
			);
		}

		$parts = wp_parse_url( $request['target'] );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}

		return array(
			'host' => trim( (string) $parts['host'], '[]' ),
			'port' => isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) ? 443 : 80 ),
		);
	}

	/**
	 * Inject `Proxy-Authorization` into a request head for an HTTP upstream proxy.
	 *
	 * Any client-supplied Proxy-Authorization is replaced. For non-CONNECT
	 * requests the connection is forced to close so every request opens a
	 * fresh, authenticated upstream connection.
	 *
	 * @param string      $head          Request head ending in CRLFCRLF.
	 * @param string|null $authorization Header value, or null for none.
	 * @param bool        $force_close   Force `Connection: close`.
	 */
	public static function rewriteHead( string $head, ?string $authorization, bool $force_close ): string {
		$lines   = explode( "\r\n", rtrim( $head, "\r\n" ) );
		$request = array_shift( $lines );
		$drop    = array( 'proxy-authorization' );
		if ( $force_close ) {
			$drop = array_merge( $drop, array( 'connection', 'proxy-connection', 'keep-alive' ) );
		}

		$out = array( $request );
		if ( null !== $authorization ) {
			$out[] = 'Proxy-Authorization: ' . $authorization;
		}
		foreach ( $lines as $line ) {
			$name = strtolower( trim( (string) strstr( $line, ':', true ) ) );
			if ( in_array( $name, $drop, true ) ) {
				continue;
			}
			$out[] = $line;
		}
		if ( $force_close ) {
			$out[] = 'Connection: close';
		}

		return implode( "\r\n", $out ) . "\r\n\r\n";
	}

	/**
	 * Rewrite an absolute-form proxy request to origin-form for a direct
	 * (SOCKS-tunnelled) connection to the origin server.
	 *
	 * @param string $head Request head ending in CRLFCRLF.
	 */
	public static function toOriginForm( string $head ): string {
		$lines   = explode( "\r\n", rtrim( $head, "\r\n" ) );
		$request = self::parseRequestLine( (string) array_shift( $lines ) . "\r\n" );
		if ( null === $request ) {
			return $head;
		}

		$parts = wp_parse_url( $request['target'] );
		$path  = is_array( $parts ) ? ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ) : $request['target'];
		$out   = array( $request['method'] . ' ' . ( '' === $path ? '/' : $path ) . ' ' . $request['version'] );

		$has_host = false;
		foreach ( $lines as $line ) {
			$name = strtolower( trim( (string) strstr( $line, ':', true ) ) );
			if ( in_array( $name, array( 'proxy-authorization', 'proxy-connection', 'connection', 'keep-alive' ), true ) ) {
				continue;
			}
			$has_host = $has_host || 'host' === $name;
			$out[]    = $line;
		}
		if ( ! $has_host && is_array( $parts ) && ! empty( $parts['host'] ) ) {
			$out[] = 'Host: ' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		}
		$out[] = 'Connection: close';

		return implode( "\r\n", $out ) . "\r\n\r\n";
	}
}
