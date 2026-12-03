<?php
/**
 * Fake authenticated upstream proxy used by ProxyEgressTest.
 *
 * Speaks just enough HTTP-proxy (absolute-form GET and CONNECT) and SOCKS5
 * (RFC 1928 + RFC 1929 username/password) to prove that credentials reached
 * the upstream. Expected credentials arrive via the FAKE_PROXY_USER /
 * FAKE_PROXY_PASS environment variables. The listening port is printed on the
 * first stdout line. The process exits when its stdin closes.
 *
 * Every answer body starts with `upstream:<protocol>:auth=<ok|bad>` and echoes
 * the request line the origin would have received.
 *
 * @package DataMachineEvents\Tests
 */

// phpcs:disable -- Standalone test fixture process, not WordPress code.

$expected_user = (string) getenv( 'FAKE_PROXY_USER' );
$expected_pass = (string) getenv( 'FAKE_PROXY_PASS' );

$server = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
if ( ! $server ) {
	fwrite( STDERR, "listen failed: $errstr\n" );
	exit( 1 );
}

$name = (string) stream_socket_get_name( $server, false );
echo substr( $name, strrpos( $name, ':' ) + 1 ), "\n";
flush();

stream_set_blocking( STDIN, false );

function read_exact( $socket, int $length ): string {
	$data = '';
	while ( strlen( $data ) < $length ) {
		$chunk = fread( $socket, $length - strlen( $data ) );
		if ( false === $chunk || ( '' === $chunk && feof( $socket ) ) ) {
			break;
		}
		$data .= $chunk;
	}
	return $data;
}

function read_head( $socket, string $prefix = '' ): string {
	$head = $prefix;
	while ( false === strpos( $head, "\r\n\r\n" ) ) {
		$chunk = fread( $socket, 1 );
		if ( false === $chunk || '' === $chunk ) {
			break;
		}
		$head .= $chunk;
	}
	return $head;
}

function respond( $socket, int $code, string $body ): void {
	$reason = 200 === $code ? 'OK' : ( 407 === $code ? 'Proxy Authentication Required' : 'Error' );
	fwrite( $socket, "HTTP/1.1 $code $reason\r\nContent-Type: text/plain\r\nContent-Length: " . strlen( $body ) . "\r\nConnection: close\r\n\r\n" . $body );
}

function first_line( string $head ): string {
	return (string) strtok( $head, "\r\n" );
}

while ( true ) {
	$read   = array( $server, STDIN );
	$write  = null;
	$except = null;
	if ( false === stream_select( $read, $write, $except, 1 ) ) {
		break;
	}
	if ( in_array( STDIN, $read, true ) ) {
		fread( STDIN, 1024 );
		if ( feof( STDIN ) ) {
			break;
		}
	}
	if ( ! in_array( $server, $read, true ) ) {
		continue;
	}

	$conn = stream_socket_accept( $server, 5 );
	if ( ! $conn ) {
		continue;
	}
	stream_set_timeout( $conn, 5 );

	$first = read_exact( $conn, 1 );
	if ( "\x05" === $first ) {
		// SOCKS5.
		$count   = ord( read_exact( $conn, 1 ) );
		$methods = read_exact( $conn, $count );
		if ( false === strpos( $methods, "\x02" ) ) {
			fwrite( $conn, "\x05\xFF" );
			fclose( $conn );
			continue;
		}
		fwrite( $conn, "\x05\x02" );
		read_exact( $conn, 1 );
		$user    = read_exact( $conn, ord( read_exact( $conn, 1 ) ) );
		$pass    = read_exact( $conn, ord( read_exact( $conn, 1 ) ) );
		$auth_ok = $user === $expected_user && $pass === $expected_pass;
		fwrite( $conn, $auth_ok ? "\x01\x00" : "\x01\x01" );
		if ( ! $auth_ok ) {
			fclose( $conn );
			continue;
		}
		$request = read_exact( $conn, 4 );
		$target  = '';
		if ( "\x03" === $request[3] ) {
			$target = read_exact( $conn, ord( read_exact( $conn, 1 ) ) );
		} elseif ( "\x01" === $request[3] ) {
			$target = inet_ntop( read_exact( $conn, 4 ) );
		}
		$port = unpack( 'n', read_exact( $conn, 2 ) )[1];
		fwrite( $conn, "\x05\x00\x00\x01\x00\x00\x00\x00\x00\x00" );
		$head = read_head( $conn );
		respond( $conn, 200, "upstream:socks5:auth=ok target=$target:$port " . first_line( $head ) );
		fclose( $conn );
		continue;
	}

	// HTTP proxy.
	$head     = read_head( $conn, $first );
	$expected = 'Basic ' . base64_encode( $expected_user . ':' . $expected_pass );
	$auth_ok  = (bool) preg_match( '/^Proxy-Authorization: ' . preg_quote( $expected, '/' ) . '\r?$/mi', $head );
	if ( ! $auth_ok ) {
		respond( $conn, 407, 'upstream:http:auth=bad' );
		fclose( $conn );
		continue;
	}
	if ( 0 === strpos( $head, 'CONNECT ' ) ) {
		fwrite( $conn, "HTTP/1.1 200 Connection established\r\n\r\n" );
		$inner = read_head( $conn );
		respond( $conn, 200, 'upstream:connect:auth=ok ' . first_line( $head ) . ' inner=' . first_line( $inner ) );
	} else {
		$close = preg_match( '/^Connection: close\r?$/mi', $head ) ? 'close' : 'keep';
		respond( $conn, 200, 'upstream:http:auth=ok conn=' . $close . ' ' . first_line( $head ) );
	}
	fclose( $conn );
}
