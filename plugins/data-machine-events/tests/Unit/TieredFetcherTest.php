<?php
/**
 * Tiered fetcher escalation, politeness, and metrics tests.
 *
 * The HTTP layer is mocked with `pre_http_request`, the proxy is detected via
 * HttpClient's `http_api_curl` proxy hook, and the headless browser is a fake
 * HeadlessRenderer — no real network, proxy, or Chromium is used.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\Fetch\ChallengeDetector;
use DataMachineEvents\Core\Fetch\ChromiumRenderer;
use DataMachineEvents\Core\Fetch\HeadlessRenderer;
use DataMachineEvents\Core\Fetch\ProbeLimits;
use DataMachineEvents\Core\Fetch\TieredFetcher;
use WP_UnitTestCase;

class TieredFetcherTest extends WP_UnitTestCase {

	/** @var array<int, array{agent: string, proxied: bool}> */
	private array $requests = array();

	private const CF_CHALLENGE = '<html><head><title>Just a moment...</title></head><body><script>window._cf_chl_opt={}</script></body></html>';

	public function set_up(): void {
		parent::set_up();
		delete_option( TieredFetcher::METRICS_OPTION );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'data_machine_events_headless_renderer' );
		parent::tear_down();
	}

	/**
	 * @param callable(bool $browser, bool $proxied): array|\WP_Error $responder
	 */
	private function fake_http( callable $responder ): void {
		$this->requests = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( $responder ) {
				$agent            = (string) ( $args['headers']['User-Agent'] ?? '' );
				$proxied          = (bool) has_action( 'http_api_curl' );
				$this->requests[] = array(
					'agent'   => $agent,
					'proxied' => $proxied,
				);
				return $responder( false !== strpos( $agent, 'Mozilla/' ), $proxied );
			},
			10,
			2
		);
	}

	private static function response( string $body, int $code = 200 ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Forbidden',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Fake headless renderer that records calls.
	 *
	 * @param callable $responder Receives (url, options), returns a render result.
	 */
	private function renderer( callable $responder ): HeadlessRenderer {
		return new class( $responder ) implements HeadlessRenderer {

			/** @var array<int, array{url: string, options: array}> */
			public array $calls = array();

			/** @var callable */
			private $responder;

			public function __construct( callable $responder ) {
				$this->responder = $responder;
			}

			public function isAvailable(): bool {
				return true;
			}

			public function render( string $url, array $options = array() ): array {
				$this->calls[] = array(
					'url'     => $url,
					'options' => $options,
				);
				return ( $this->responder )( $url, $options );
			}
		};
	}

	private function fetcher( array $settings = array(), ?HeadlessRenderer $renderer = null, ?callable $sleeper = null, ?callable $clock = null ): TieredFetcher {
		return new TieredFetcher(
			array_merge(
				array(
					'host_min_interval' => 0,
					'headless_enabled'  => true,
				),
				$settings
			),
			$renderer,
			$sleeper ?? static function (): void {},
			$clock
		);
	}

	public function test_plain_success_uses_single_request(): void {
		$this->fake_http( fn () => self::response( '<p>Shows</p>' ) );

		$result = $this->fetcher()->fetch( 'https://plain.example/events/' );

		$this->assertTrue( $result['success'] );
		$this->assertSame( TieredFetcher::TIER_PLAIN, $result['tier'] );
		$this->assertCount( 1, $this->requests );
		$this->assertStringNotContainsString( 'Mozilla/', $this->requests[0]['agent'] );
	}

	public function test_js_challenge_escalates_to_headless_render(): void {
		$this->fake_http( fn () => self::response( self::CF_CHALLENGE, 403 ) );
		$renderer = $this->renderer(
			fn () => array(
				'success' => true,
				'data'    => '<html><body><div class="event">Hotel Vegas show</div></body></html>',
			)
		);

		$result = $this->fetcher( array(), $renderer )->fetch( 'https://texashotelvegas.example/calendar/' );

		$this->assertTrue( $result['success'] );
		$this->assertSame( TieredFetcher::TIER_HEADLESS, $result['tier'] );
		$this->assertStringContainsString( 'Hotel Vegas show', $result['data'] );
		$this->assertSame(
			array( 'plain', 'browser_headers', 'headless' ),
			array_column( $result['attempts'], 'tier' )
		);
		$this->assertSame( 'challenge', $result['attempts'][0]['outcome'] );
		$this->assertCount( 1, $renderer->calls );
		$this->assertSame( 'texashotelvegas.example', $renderer->calls[0]['options']['profile_key'] );

		$metrics = TieredFetcher::metrics();
		$this->assertSame( 1, $metrics['counts']['headless'] );
	}

	public function test_proxy_tier_runs_before_headless_and_uses_configured_proxy(): void {
		$this->fake_http(
			fn ( bool $browser, bool $proxied ) => $proxied
				? self::response( '<p>Through proxy</p>' )
				: self::response( '<html><body><script src="/.well-known/sgcaptcha/"></script></body></html>', 202 )
		);
		$renderer = $this->renderer( fn () => array( 'success' => false ) );

		$result = $this->fetcher( array( 'proxy_url' => 'http://user:secret@proxy.example:8000' ), $renderer )
			->fetch( 'https://thehighlow.example/events' );

		$this->assertTrue( $result['success'] );
		$this->assertSame( TieredFetcher::TIER_PROXY, $result['tier'] );
		$this->assertSame( 'siteground', $result['challenge'] );
		$this->assertSame( array( false, false, true ), array_column( $this->requests, 'proxied' ) );
		$this->assertCount( 0, $renderer->calls );
	}

	public function test_headless_receives_proxy_setting(): void {
		$this->fake_http( fn () => self::response( self::CF_CHALLENGE, 403 ) );
		$renderer = $this->renderer(
			fn () => array(
				'success' => true,
				'data'    => '<p>ok</p>',
			)
		);

		$this->fetcher( array( 'proxy_url' => 'http://proxy.example:8000' ), $renderer )->fetch( 'https://venue.example/' );

		$this->assertSame( 'http://proxy.example:8000', $renderer->calls[0]['options']['proxy_url'] );
	}

	public function test_remembered_tier_skips_known_challenged_tiers(): void {
		$this->fake_http( fn () => self::response( self::CF_CHALLENGE, 403 ) );
		$renderer = $this->renderer(
			fn () => array(
				'success' => true,
				'data'    => '<p>rendered</p>',
			)
		);
		$fetcher  = $this->fetcher( array(), $renderer );

		$fetcher->fetch( 'https://remember.example/events/' );
		$this->requests = array();

		$second = $fetcher->fetch( 'https://remember.example/events/page/2/' );

		$this->assertSame( TieredFetcher::TIER_HEADLESS, $second['tier'] );
		$this->assertCount( 0, $this->requests, 'Remembered headless tier must not re-hit challenged HTTP tiers.' );
	}

	public function test_ordinary_404_does_not_escalate_to_headless(): void {
		$this->fake_http( fn () => self::response( 'Not found', 404 ) );
		$renderer = $this->renderer( fn () => array( 'success' => true ) );

		$result = $this->fetcher( array(), $renderer )->fetch( 'https://missing.example/events/' );

		$this->assertFalse( $result['success'] );
		$this->assertFalse( $result['blocked'] );
		$this->assertCount( 2, $this->requests );
		$this->assertCount( 0, $renderer->calls );
	}

	public function test_headless_challenge_is_not_success(): void {
		$this->fake_http( fn () => self::response( self::CF_CHALLENGE, 403 ) );
		$renderer = $this->renderer(
			fn () => array(
				'success' => true,
				'data'    => self::CF_CHALLENGE,
			)
		);

		$result = $this->fetcher( array(), $renderer )->fetch( 'https://hard.example/' );

		$this->assertFalse( $result['success'] );
		$this->assertTrue( $result['blocked'] );
		$this->assertSame( 'cloudflare', $result['challenge'] );
		$this->assertSame( 1, TieredFetcher::metrics()['counts']['blocked'] );
	}

	public function test_repeated_blocks_trigger_backoff(): void {
		$this->fake_http( fn () => self::response( self::CF_CHALLENGE, 403 ) );
		$renderer = $this->renderer( fn () => array( 'success' => false ) );
		$fetcher  = $this->fetcher( array( 'backoff_threshold' => 2 ), $renderer );

		$fetcher->fetch( 'https://backoff.example/' );
		$fetcher->fetch( 'https://backoff.example/' );
		$this->requests = array();

		$result = $fetcher->fetch( 'https://backoff.example/' );

		$this->assertFalse( $result['success'] );
		$this->assertTrue( $result['blocked'] );
		$this->assertArrayHasKey( 'backoff_until', $result );
		$this->assertCount( 0, $this->requests );
		$this->assertSame( 1, TieredFetcher::metrics()['counts']['backoff'] );
	}

	public function test_blocklisted_ticketing_host_never_escalates(): void {
		$renderer = $this->renderer( fn () => array( 'success' => true ) );
		$tiers    = $this->fetcher( array( 'proxy_url' => 'http://proxy.example:8000' ), $renderer )
			->tierOrder( 'https://www.ticketmaster.com/event/1', 'www.ticketmaster.com' );

		$this->assertSame( array( 'plain', 'browser_headers' ), $tiers );
	}

	public function test_headless_disabled_by_default_settings(): void {
		$renderer = $this->renderer( fn () => array( 'success' => true ) );
		$fetcher  = new TieredFetcher( array(), $renderer );

		$this->assertSame( array( 'plain', 'browser_headers' ), $fetcher->tierOrder( 'https://venue.example/', 'venue.example' ) );
	}

	public function test_per_host_rate_limit_waits_between_requests(): void {
		$this->fake_http( fn () => self::response( '<p>ok</p>' ) );
		$slept   = array();
		$fetcher = $this->fetcher(
			array( 'host_min_interval' => 2 ),
			null,
			function ( float $seconds ) use ( &$slept ): void {
				$slept[] = $seconds;
			},
			static fn (): float => 1000.0
		);

		$fetcher->fetch( 'https://polite.example/a' );
		$fetcher->fetch( 'https://polite.example/b' );

		$this->assertCount( 1, $slept );
		$this->assertEqualsWithDelta( 2.0, $slept[0], 0.001 );
	}

	public function test_passed_probe_deadline_skips_pacing_sleep(): void {
		$this->fake_http( fn () => self::response( '<p>ok</p>' ) );
		$slept   = array();
		$fetcher = $this->fetcher(
			array( 'host_min_interval' => 2 ),
			null,
			function ( float $seconds ) use ( &$slept ): void {
				$slept[] = $seconds;
			},
			static fn (): float => 1000.0
		);

		ProbeLimits::run(
			array( 'deadline' => 999.0 ),
			static function () use ( $fetcher ): void {
				$fetcher->fetch( 'https://probe-polite.example/a' );
				$fetcher->fetch( 'https://probe-polite.example/b' );
			}
		);

		$this->assertSame( array(), $slept, 'No pacing sleep once the probe deadline has passed.' );
	}

	public function test_probe_deadline_clamps_pacing_sleep(): void {
		$this->fake_http( fn () => self::response( '<p>ok</p>' ) );
		$slept   = array();
		$fetcher = $this->fetcher(
			array( 'host_min_interval' => 2 ),
			null,
			function ( float $seconds ) use ( &$slept ): void {
				$slept[] = $seconds;
			},
			static fn (): float => 2000.0
		);

		ProbeLimits::run(
			array( 'deadline' => 2000.5 ),
			static function () use ( $fetcher ): void {
				$fetcher->fetch( 'https://probe-clamp.example/a' );
				$fetcher->fetch( 'https://probe-clamp.example/b' );
			}
		);

		$this->assertCount( 1, $slept );
		$this->assertEqualsWithDelta( 0.5, $slept[0], 0.001 );
	}

	public function test_passed_probe_deadline_stops_tier_escalation(): void {
		$this->fake_http( fn () => self::response( 'Forbidden', 403 ) );
		$fetcher = $this->fetcher( array( 'headless_enabled' => false ), null, null, static fn (): float => 3000.0 );

		$result = ProbeLimits::run(
			array( 'deadline' => 2999.0 ),
			static fn () => $fetcher->fetch( 'https://probe-escalate.example/' )
		);

		$this->assertFalse( $result['success'] );
		$this->assertCount( 1, $this->requests, 'Only the first tier runs after the deadline.' );

		// Outside a probe scope the header tiers still retry each other.
		$fetcher->fetch( 'https://probe-escalate-default.example/' );
		$this->assertCount( 3, $this->requests );
	}

	public function test_challenge_detector_ignores_normal_cloudflare_pages(): void {
		$this->assertNull( ChallengeDetector::vendor( '<script src="/cdn-cgi/challenge-platform/scripts/jsd/main.js"></script><p>Shows</p>' ) );
		$this->assertSame( 'datadome', ChallengeDetector::vendor( '<script src="https://geo.captcha-delivery.com/captcha/"></script>' ) );
		$this->assertSame( 'siteground', ChallengeDetector::vendor( '<meta http-equiv="refresh" content="0;/.well-known/sgcaptcha/?r=%2F">' ) );
	}

	public function test_chromium_proxy_server_strips_credentialed_proxies(): void {
		$this->assertSame( 'socks5://proxy.example:1080', ChromiumRenderer::chromiumProxyServer( 'socks5://proxy.example:1080' ) );
		$this->assertNull( ChromiumRenderer::chromiumProxyServer( 'http://user:pass@proxy.example:8000' ) );
		$this->assertNull( ChromiumRenderer::chromiumProxyServer( '' ) );
	}

	public function test_chromium_command_renders_with_dom_dump_and_profile(): void {
		$renderer = new ChromiumRenderer(
			array(
				'chromium_path'    => '',
				'profile_dir'      => get_temp_dir() . 'dme-test-profiles',
				'render_budget_ms' => 12000,
			)
		);
		$command  = $renderer->buildCommand(
			'https://venue.example/',
			array(
				'profile_key' => 'venue.example',
				'proxy_url'   => 'http://proxy.example:8000',
			)
		);

		$this->assertContains( '--dump-dom', $command );
		$this->assertContains( '--virtual-time-budget=12000', $command );
		$this->assertContains( '--proxy-server=http://proxy.example:8000', $command );
		$this->assertSame( 'https://venue.example/', end( $command ) );
		$this->assertNotEmpty( preg_grep( '/^--user-data-dir=.*' . md5( 'venue.example' ) . '$/', $command ) );
	}

	public function test_unwrap_plain_text_restores_json_bodies(): void {
		$dom = '<html><head><meta name="color-scheme" content="light dark"></head><body><pre style="word-wrap: break-word;">{"events":[{"title":"A &amp; B"}]}</pre></body></html>';

		$this->assertSame( '{"events":[{"title":"A & B"}]}', ChromiumRenderer::unwrapPlainText( $dom ) );
		$this->assertSame( '<html><body><p>x</p></body></html>', ChromiumRenderer::unwrapPlainText( '<html><body><p>x</p></body></html>' ) );
	}
}
