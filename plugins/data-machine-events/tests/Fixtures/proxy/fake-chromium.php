<?php
/**
 * Fake Chromium binary used by ProxyEgressTest.
 *
 * Accepts Chromium-style arguments, fetches the target URL (last argument)
 * through `--proxy-server` with a plain absolute-form HTTP request — exactly
 * what Chromium does for http:// URLs behind an HTTP proxy — and prints the
 * response body as the "dumped DOM", followed by an HTML comment with its own
 * argv so the test can assert no credentials reached the command line.
 *
 * The test copies this file next to a `#!<php>` shebang and makes it executable.
 *
 * @package DataMachineEvents\Tests
 */

// phpcs:disable -- Standalone test fixture process, not WordPress code.

$args  = array_slice( $argv, 1 );
$url   = (string) end( $args );
$proxy = '';
foreach ( $args as $arg ) {
	if ( 0 === strpos( $arg, '--proxy-server=' ) ) {
		$proxy = substr( $arg, strlen( '--proxy-server=' ) );
	}
}

$parts = parse_url( $proxy );
if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
	fwrite( STDERR, "no proxy\n" );
	exit( 2 );
}

$socket = stream_socket_client( 'tcp://' . $parts['host'] . ':' . (int) $parts['port'], $errno, $errstr, 10 );
if ( ! $socket ) {
	fwrite( STDERR, "connect failed: $errstr\n" );
	exit( 3 );
}
stream_set_timeout( $socket, 10 );

$host = (string) parse_url( $url, PHP_URL_HOST );
fwrite( $socket, "GET $url HTTP/1.1\r\nHost: $host\r\nProxy-Connection: keep-alive\r\nUser-Agent: FakeChromium\r\n\r\n" );

$response = '';
while ( ! feof( $socket ) ) {
	$chunk = fread( $socket, 8192 );
	if ( false === $chunk || ( '' === $chunk && stream_get_meta_data( $socket )['timed_out'] ) ) {
		break;
	}
	$response .= $chunk;
}

$body = (string) substr( $response, (int) strpos( $response, "\r\n\r\n" ) + 4 );
echo '<html><body>', $body, '</body></html>', "\n<!-- argv: ", json_encode( $args ), " -->\n";
