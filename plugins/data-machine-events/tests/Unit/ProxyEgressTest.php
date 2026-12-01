<?php
/**
 * Residential proxy egress tests: per-host routing, authenticated HTTP/cURL
 * proxying, the loopback forwarder for headless Chromium, and via_proxy metrics.
 *
 * HTTP is mocked with `pre_http_request` where only the routing decision
 * matters. Where credentials must actually reach a proxy, a fake upstream
 * proxy process (tests/Fixtures/proxy/fake-upstream-proxy.php) listens on
 * 127.0.0.1 and Chromium is replaced by a fake binary
 * (tests/Fixtures/proxy/fake-chromium.php). No external network is used.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\Fetch\ChromiumRenderer;
use DataMachineEvents\Core\Fetch\FetchTierSettings;
use DataMachineEvents\Core\Fetch\LocalProxyForwarder;
use DataMachineEvents\Core\Fetch\ProxyRouter;
use DataMachineEvents\Core\Fetch\TieredFetcher;
use WP_UnitTestCase;

class ProxyEgressTest extends WP_UnitTestCase {

	private const USER = 'resi-user';

	private const PASS = 's3cr3t:p@ss';

	/** @var resource|null */
	private $upstream_process = null;

	/** @var array<int, resource> */
	private array $upstream_pipes = array();

	/** @var string[] */
	private array $temp_files = array();

	/** @var array<int, array{url: string, via_proxy: bool}> */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		delete_option( TieredFetcher::METRICS_OPTION );
		delete_option( FetchTierSettings::OPTION );
		ProxyRouter::register();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		delete_option( FetchTierSettings::OPTION );
		$this->stopUpstream();
		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		parent::tear_down();
	}

	private static function proxyUrl( int $port = 8000, string $scheme = 'http', string $host = 'proxy.example' ): string {
		return $scheme . '://' . rawurlencode( self::USER ) . ':' . rawurlencode( self::PASS ) . '@' . $host . ':' . $port;
	}

	private function fakeHttp(): void {
		$this->requests = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requests[] = array(
					'url'       => $url,
					'via_proxy' => ! empty( $args[ ProxyRouter::ARG ] ),
				);
				return array(
					'headers'  => array(),
					'body'     => '{"events":[]}',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
	}

	// ---------------------------------------------------------------------
	// Settings.
	// ---------------------------------------------------------------------

	public function test_proxy_hosts_are_normalised_and_match_subdomains(): void {
		$settings = array(
			'proxy_url'   => self::proxyUrl(),
			'proxy_hosts' => array( 'API.AXS.com', 'https://www.seetickets.com/tour', '*.songkick.com', '' ),
		);

		$this->assertSame( array( 'api.axs.com', 'www.seetickets.com', 'songkick.com' ), FetchTierSettings::proxyHosts( $settings ) );
		$this->assertSame( array( 'a.example', 'b.example' ), FetchTierSettings::proxyHosts( array( 'proxy_hosts' => 'a.example, b.example' ) ) );

		$this->assertTrue( FetchTierSettings::routesViaProxy( 'https://api.axs.com/v1/events?page=2', $settings ) );
		$this->assertTrue( FetchTierSettings::routesViaProxy( 'https://www.songkick.com/metro-areas/1', $settings ) );
		$this->assertFalse( FetchTierSettings::routesViaProxy( 'https://axs.com/', $settings ) );
		$this->assertFalse( FetchTierSettings::routesViaProxy( 'https://notapi.axs.com.evil.example/', $settings ) );
		$this->assertFalse( FetchTierSettings::routesViaProxy( 'https://venue.example/', $settings ) );

		$settings['proxy_url'] = '';
		$this->assertFalse( FetchTierSettings::routesViaProxy( 'https://api.axs.com/v1/events', $settings ), 'No proxy configured means direct egress.' );
	}

	// ---------------------------------------------------------------------
	// Shared HTTP path routing (handlers need no proxy code).
	// ---------------------------------------------------------------------

	public function test_listed_hosts_route_via_proxy_in_shared_http_path_and_others_stay_direct(): void {
		update_option(
			FetchTierSettings::OPTION,
			array(
				'proxy_url'   => self::proxyUrl(),
				'proxy_hosts' => array( 'api.axs.com', 'www.seetickets.com' ),
			)
		);
		$this->fakeHttp();
		$routed = array();
		add_action(
			'data_machine_events_proxy_routed',
			function ( string $host ) use ( &$routed ): void {
				$routed[] = $host;
			}
		);

		// Same helper the dedicated handlers (axs, songkick, see_tickets, resident_advisor) use.
		$handler = new class() {
			use \DataMachine\Core\Steps\Handlers\HttpRequestHelpers;

			protected string $handler_type = 'axs';

			public function get( string $url ): array {
				return $this->httpGet( $url );
			}

			public function post( string $url ): array {
				return $this->httpPost( $url, array( 'body' => '{}' ) );
			}
		};

		$this->assertTrue( $handler->get( 'https://api.axs.com/v1/events?venueId=1' )['success'] );
		$handler->post( 'https://www.seetickets.com/graphql' );
		\DataMachine\Core\HttpClient::get( 'https://venue.example/calendar' );
		wp_remote_get( 'https://ra.co/graphql' );

		$this->assertSame(
			array( true, true, false, false ),
			array_column( $this->requests, 'via_proxy' )
		);
		$this->assertNotFalse( has_action( 'http_api_curl', array( ProxyRouter::class, 'applyToCurl' ) ) );
		$this->assertSame( array( 'api.axs.com', 'www.seetickets.com' ), $routed );

		$metrics = TieredFetcher::metrics();
		$this->assertSame(
			array(
				'api.axs.com'        => 1,
				'www.seetickets.com' => 1,
			),
			$metrics['via_proxy_hosts']
		);
	}

	public function test_no_curl_hook_without_proxy_hosts(): void {
		update_option( FetchTierSettings::OPTION, array( 'proxy_url' => self::proxyUrl() ) );
		$this->fakeHttp();

		wp_remote_get( 'https://api.axs.com/v1/events' );

		$this->assertFalse( $this->requests[0]['via_proxy'] );
		$this->assertFalse( has_action( 'http_api_curl', array( ProxyRouter::class, 'applyToCurl' ) ) );
	}

	public function test_curl_options_keep_credentials_out_of_proxy_url(): void {
		$options = ProxyRouter::curlOptions( self::proxyUrl( 8000 ) );

		$this->assertSame( 'http://proxy.example:8000', $options[ CURLOPT_PROXY ] );
		$this->assertSame( self::USER, $options[ CURLOPT_PROXYUSERNAME ] );
		$this->assertSame( self::PASS, $options[ CURLOPT_PROXYPASSWORD ] );
		$this->assertSame( CURLPROXY_HTTP, $options[ CURLOPT_PROXYTYPE ] );

		$socks = ProxyRouter::curlOptions( self::proxyUrl( 1080, 'socks5h' ) );
		$this->assertSame( 'socks5h://proxy.example:1080', $socks[ CURLOPT_PROXY ] );
		$this->assertSame( CURLPROXY_SOCKS5_HOSTNAME, $socks[ CURLOPT_PROXYTYPE ] );
		$this->assertSame( self::PASS, $socks[ CURLOPT_PROXYPASSWORD ] );

		$plain = ProxyRouter::curlOptions( 'http://proxy.example:3128' );
		$this->assertArrayNotHasKey( CURLOPT_PROXYUSERNAME, $plain );
		$this->assertSame( array(), ProxyRouter::curlOptions( '' ) );
	}

	public function test_authenticated_proxy_credentials_reach_upstream_over_curl(): void {
		if ( ! function_exists( 'curl_init' ) ) {
			$this->markTestSkipped( 'cURL unavailable.' );
		}
		$port = $this->startUpstream();
		update_option( FetchTierSettings::OPTION, array( 'proxy_url' => self::proxyUrl( $port, 'http', '127.0.0.1' ) ) );

		$handle = curl_init( 'http://origin.example/events' );
		curl_setopt( $handle, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $handle, CURLOPT_TIMEOUT, 10 );
		ProxyRouter::applyToCurl( $handle, array( ProxyRouter::ARG => true ), 'http://origin.example/events' );
		$body = (string) curl_exec( $handle );

		$this->assertStringStartsWith( 'upstream:http:auth=ok', $body );
		$this->assertStringContainsString( 'GET http://origin.example/events', $body );
	}

	public function test_authenticated_socks5_credentials_reach_upstream_over_curl(): void {
		if ( ! function_exists( 'curl_init' ) || ! defined( 'CURLPROXY_SOCKS5_HOSTNAME' ) ) {
			$this->markTestSkipped( 'cURL SOCKS unavailable.' );
		}
		$port = $this->startUpstream();
		update_option( FetchTierSettings::OPTION, array( 'proxy_url' => self::proxyUrl( $port, 'socks5h', '127.0.0.1' ) ) );

		$handle = curl_init( 'http://origin.example/events' );
		curl_setopt( $handle, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $handle, CURLOPT_TIMEOUT, 10 );
		ProxyRouter::applyToCurl( $handle, array( ProxyRouter::ARG => true ), 'http://origin.example/events' );
		$body = (string) curl_exec( $handle );

		$this->assertStringStartsWith( 'upstream:socks5:auth=ok target=origin.example:80', $body );
	}

	// ---------------------------------------------------------------------
	// Tiered fetcher.
	// ---------------------------------------------------------------------

	public function test_tiered_fetch_routes_listed_host_via_proxy_and_records_via_proxy(): void {
		$proxied = array();
		add_filter(
			'pre_http_request',
			function () use ( &$proxied ) {
				$proxied[] = (bool) has_action( 'http_api_curl' );
				return array(
					'headers'  => array(),
					'body'     => '<p>Shows</p>',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			}
		);

		$fetcher = new TieredFetcher(
			array(
				'host_min_interval' => 0,
				'proxy_url'         => self::proxyUrl(),
				'proxy_hosts'       => array( 'www.seetickets.com' ),
			),
			null,
			static function (): void {}
		);

		$this->assertSame( array( 'plain', 'browser_headers' ), $fetcher->tierOrder( 'https://www.seetickets.com/tour/x', 'www.seetickets.com' ), 'Proxy tier is redundant for proxy-routed hosts.' );
		$this->assertSame( array( 'plain', 'browser_headers', 'proxy' ), $fetcher->tierOrder( 'https://venue.example/', 'venue.example' ) );

		$routed = $fetcher->fetch( 'https://www.seetickets.com/tour/x' );
		$this->assertTrue( $routed['success'] );
		$this->assertSame( 'plain', $routed['tier'] );
		$this->assertTrue( $routed['via_proxy'] );
		$this->assertTrue( $routed['attempts'][0]['via_proxy'] );

		$direct = $fetcher->fetch( 'https://venue.example/' );
		$this->assertTrue( $direct['success'] );
		$this->assertFalse( $direct['via_proxy'] );

		$this->assertSame( array( true, false ), $proxied );

		$metrics = TieredFetcher::metrics();
		$this->assertSame( 2, $metrics['counts']['plain'] );
		$this->assertSame( 1, $metrics['via_proxy']['plain'] );
	}

	public function test_backoff_still_applies_to_proxy_routed_hosts(): void {
		add_filter(
			'pre_http_request',
			static fn () => array(
				'headers'  => array(),
				'body'     => 'Forbidden',
				'response' => array(
					'code'    => 403,
					'message' => 'Forbidden',
				),
				'cookies'  => array(),
			)
		);
		$fetcher = new TieredFetcher(
			array(
				'host_min_interval' => 0,
				'backoff_threshold' => 1,
				'proxy_url'         => self::proxyUrl(),
				'proxy_hosts'       => array( 'api.axs.com' ),
			),
			null,
			static function (): void {}
		);

		$first = $fetcher->fetch( 'https://api.axs.com/v1/events' );
		$this->assertTrue( $first['blocked'] );
		$this->assertTrue( $first['via_proxy'] );

		$second = $fetcher->fetch( 'https://api.axs.com/v1/events' );
		$this->assertArrayHasKey( 'backoff_until', $second );
		$this->assertSame( array(), $second['attempts'] );
	}

	// ---------------------------------------------------------------------
	// Loopback forwarder (headless tier).
	// ---------------------------------------------------------------------

	public function test_forwarder_needed_only_for_credentialed_or_socks5h_proxies(): void {
		$this->assertTrue( LocalProxyForwarder::needed( self::proxyUrl() ) );
		$this->assertTrue( LocalProxyForwarder::needed( 'socks5h://proxy.example:1080' ) );
		$this->assertFalse( LocalProxyForwarder::needed( 'http://proxy.example:3128' ) );
		$this->assertFalse( LocalProxyForwarder::needed( '' ) );
	}

	public function test_rewrite_head_injects_proxy_authorization(): void {
		$head = "GET http://origin.example/ HTTP/1.1\r\nHost: origin.example\r\nProxy-Authorization: Basic stale\r\nProxy-Connection: keep-alive\r\n\r\n";
		$out  = LocalProxyForwarder::rewriteHead( $head, 'Basic abc', true );

		$this->assertSame(
			"GET http://origin.example/ HTTP/1.1\r\nProxy-Authorization: Basic abc\r\nHost: origin.example\r\nConnection: close\r\n\r\n",
			$out
		);

		$connect = LocalProxyForwarder::rewriteHead( "CONNECT api.axs.com:443 HTTP/1.1\r\nHost: api.axs.com:443\r\n\r\n", 'Basic abc', false );
		$this->assertSame( "CONNECT api.axs.com:443 HTTP/1.1\r\nProxy-Authorization: Basic abc\r\nHost: api.axs.com:443\r\n\r\n", $connect );
	}

	public function test_origin_form_and_socks5_frames(): void {
		$this->assertSame(
			"GET /events?page=2 HTTP/1.1\r\nHost: origin.example\r\nConnection: close\r\n\r\n",
			LocalProxyForwarder::toOriginForm( "GET http://origin.example/events?page=2 HTTP/1.1\r\nHost: origin.example\r\nProxy-Connection: keep-alive\r\n\r\n" )
		);

		$this->assertSame( "\x05\x02\x00\x02", LocalProxyForwarder::socks5Greeting( true ) );
		$this->assertSame( "\x01\x01u\x02pw", LocalProxyForwarder::socks5AuthRequest( 'u', 'pw' ) );
		$this->assertSame( "\x05\x01\x00\x03\x0bapi.axs.com\x01\xbb", LocalProxyForwarder::socks5ConnectRequest( 'api.axs.com', 443 ) );
		$this->assertSame( "\x05\x01\x00\x01\x7f\x00\x00\x01\x00\x50", LocalProxyForwarder::socks5ConnectRequest( '127.0.0.1', 80 ) );

		$this->assertSame(
			array(
				'host' => 'api.axs.com',
				'port' => 443,
			),
			LocalProxyForwarder::requestTarget( LocalProxyForwarder::parseRequestLine( "CONNECT api.axs.com:443 HTTP/1.1\r\n" ) )
		);
	}

	public function test_forwarder_relays_connect_with_credentials_to_http_upstream(): void {
		$port = $this->startUpstream();
		$body = $this->throughForwarder( self::proxyUrl( $port, 'http', '127.0.0.1' ), "CONNECT api.axs.com:443 HTTP/1.1\r\nHost: api.axs.com:443\r\n\r\nGET /v1/events HTTP/1.1\r\nHost: api.axs.com\r\n\r\n" );

		$this->assertStringContainsString( '200 Connection established', $body );
		$this->assertStringContainsString( 'upstream:connect:auth=ok CONNECT api.axs.com:443 HTTP/1.1 inner=GET /v1/events HTTP/1.1', $body );
	}

	public function test_forwarder_relays_through_authenticated_socks5_upstream(): void {
		$port = $this->startUpstream();
		$body = $this->throughForwarder( self::proxyUrl( $port, 'socks5', '127.0.0.1' ), "GET http://origin.example/events HTTP/1.1\r\nHost: origin.example\r\n\r\n" );

		$this->assertStringContainsString( 'upstream:socks5:auth=ok target=origin.example:80 GET /events HTTP/1.1', $body );
	}

	public function test_forwarder_rejects_wrong_credentials_upstream(): void {
		$port = $this->startUpstream();
		$body = $this->throughForwarder( 'http://resi-user:wrong@127.0.0.1:' . $port, "GET http://origin.example/ HTTP/1.1\r\nHost: origin.example\r\n\r\n" );

		$this->assertStringContainsString( '407', $body );
	}

	public function test_headless_render_uses_authenticated_proxy_without_credentials_on_command_line(): void {
		$port   = $this->startUpstream();
		$chrome = $this->fakeChromium();

		$renderer = new ChromiumRenderer(
			array(
				'chromium_path' => $chrome,
				'profile_dir'   => get_temp_dir() . 'dme-proxy-test-profiles',
			)
		);
		$this->assertTrue( $renderer->isAvailable() );

		$result = $renderer->render(
			'http://origin.example/calendar',
			array(
				'proxy_url'   => self::proxyUrl( $port, 'http', '127.0.0.1' ),
				'profile_key' => 'origin.example',
				'timeout'     => 20,
			)
		);

		$this->assertTrue( $result['success'], (string) ( $result['error'] ?? '' ) );
		$this->assertStringContainsString( 'upstream:http:auth=ok conn=close GET http://origin.example/calendar HTTP/1.1', $result['data'] );

		$this->assertMatchesRegularExpression( '/<!-- argv: (.*) -->/', $result['data'] );
		preg_match( '/<!-- argv: (.*) -->/', $result['data'], $m );
		$argv = json_decode( $m[1], true );
		$this->assertIsArray( $argv );
		$this->assertNotEmpty( preg_grep( '#^--proxy-server=http://127\.0\.0\.1:\d+$#', $argv ) );
		$joined = implode( ' ', $argv );
		$this->assertStringNotContainsString( self::USER, $joined );
		$this->assertStringNotContainsString( rawurlencode( self::PASS ), $joined );
		$this->assertStringNotContainsString( 's3cr3t', $joined );
	}

	public function test_headless_render_uses_authenticated_socks5_proxy(): void {
		$port     = $this->startUpstream();
		$renderer = new ChromiumRenderer( array( 'chromium_path' => $this->fakeChromium() ) );

		$result = $renderer->render(
			'http://origin.example/calendar',
			array(
				'proxy_url' => self::proxyUrl( $port, 'socks5', '127.0.0.1' ),
				'timeout'   => 20,
			)
		);

		$this->assertTrue( $result['success'], (string) ( $result['error'] ?? '' ) );
		$this->assertStringContainsString( 'upstream:socks5:auth=ok target=origin.example:80 GET /calendar HTTP/1.1', $result['data'] );
	}

	public function test_headless_render_fails_closed_for_unsupported_credentialed_proxy(): void {
		$renderer = new ChromiumRenderer( array( 'chromium_path' => $this->fakeChromium() ) );

		$result = $renderer->render( 'http://origin.example/', array( 'proxy_url' => 'socks4://u:p@127.0.0.1:1' ) );

		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'proxy', $result['error'] );
	}

	// ---------------------------------------------------------------------
	// Helpers.
	// ---------------------------------------------------------------------

	/**
	 * Send raw bytes through a forwarder and collect the reply.
	 *
	 * @param string $proxy_url Upstream proxy URL.
	 * @param string $request   Raw client bytes.
	 */
	private function throughForwarder( string $proxy_url, string $request ): string {
		$forwarder = new LocalProxyForwarder( $proxy_url, 5 );
		$address   = $forwarder->start();
		$this->assertNotNull( $address );

		$client = stream_socket_client( 'tcp://' . substr( (string) $address, strlen( 'http://' ) ), $errno, $errstr, 5 );
		$this->assertIsResource( $client, $errstr );
		fwrite( $client, $request );
		stream_set_blocking( $client, false );

		$reply    = '';
		$deadline = microtime( true ) + 10;
		while ( microtime( true ) < $deadline ) {
			$forwarder->pump( 0.05 );
			$reply .= (string) fread( $client, 65536 );
			if ( feof( $client ) ) {
				break;
			}
		}

		fclose( $client );
		$forwarder->close();

		return $reply;
	}

	/**
	 * Start the fake upstream proxy process; returns its port.
	 */
	private function startUpstream(): int {
		if ( ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'proc_open unavailable.' );
		}

		$env = array(
			'FAKE_PROXY_USER' => self::USER,
			'FAKE_PROXY_PASS' => self::PASS,
			'PATH'            => (string) getenv( 'PATH' ),
		);

		$this->upstream_process = proc_open(
			array( PHP_BINARY, dirname( __DIR__ ) . '/Fixtures/proxy/fake-upstream-proxy.php' ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$this->upstream_pipes,
			null,
			$env
		);
		if ( ! is_resource( $this->upstream_process ) ) {
			$this->markTestSkipped( 'Could not start fake upstream proxy.' );
		}

		$read   = array( $this->upstream_pipes[1] );
		$write  = null;
		$except = null;
		if ( ! stream_select( $read, $write, $except, 10 ) ) {
			$this->markTestSkipped( 'Fake upstream proxy did not start: ' . stream_get_contents( $this->upstream_pipes[2] ) );
		}

		$port = (int) trim( (string) fgets( $this->upstream_pipes[1] ) );
		if ( $port <= 0 ) {
			$this->markTestSkipped( 'Fake upstream proxy reported no port.' );
		}

		return $port;
	}

	private function stopUpstream(): void {
		if ( ! is_resource( $this->upstream_process ) ) {
			return;
		}
		foreach ( $this->upstream_pipes as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe );
			}
		}
		proc_terminate( $this->upstream_process );
		proc_close( $this->upstream_process );
		$this->upstream_process = null;
		$this->upstream_pipes   = array();
	}

	/**
	 * Write an executable fake Chromium binary; returns its path.
	 */
	private function fakeChromium(): string {
		$path = wp_tempnam( 'dme-fake-chromium' );
		file_put_contents( $path, '#!' . PHP_BINARY . "\n" . file_get_contents( dirname( __DIR__ ) . '/Fixtures/proxy/fake-chromium.php' ) );
		chmod( $path, 0755 );
		$this->temp_files[] = $path;

		// Without --proxy-server the fake exits 2; 126/127 means the temp dir is noexec.
		$pipes = array();
		$probe = proc_open( array( $path ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$code  = is_resource( $probe ) ? proc_close( $probe ) : -1;
		if ( 2 !== $code ) {
			$this->markTestSkipped( 'Fake Chromium binary is not executable here (exit ' . $code . ').' );
		}

		return $path;
	}
}
