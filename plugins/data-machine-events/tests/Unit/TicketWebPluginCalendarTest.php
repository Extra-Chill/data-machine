<?php
/**
 * TicketWeb plugin calendar view (admin-ajax get_events_for_calendar) tests.
 *
 * Fixtures are trimmed captures (2026-12-09) of The Basement Nashville's
 * calendar page and the JSON its inline script receives from admin-ajax.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixtures.

use DataMachine\Core\DataPacket;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\TicketWebPluginCalendar;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper;
use WP_UnitTestCase;

class TicketWebPluginCalendarTest extends WP_UnitTestCase {

	private const PAGE_URL = 'https://www.thebasementnashville.com/calendar/';
	private const AJAX_URL = 'https://www.thebasementnashville.com/wp-admin/admin-ajax.php';

	/**
	 * Run after any other pre_http_request filter so the canned response wins.
	 */
	private const MOCK_PRIORITY = PHP_INT_MAX;

	/** @var array<int, array{url: string, method: string, body: mixed}> */
	private array $requests = array();

	/** @var callable|null */
	private $http_mock = null;

	public function setUp(): void {
		parent::setUp();
		foreach ( array( 'backoff', 'tier', 'failures', 'last' ) as $kind ) {
			delete_transient( 'dme_fetch_' . $kind . '_' . md5( 'www.thebasementnashville.com' ) );
		}
	}

	public function tearDown(): void {
		if ( null !== $this->http_mock ) {
			remove_filter( 'pre_http_request', $this->http_mock, self::MOCK_PRIORITY );
			$this->http_mock = null;
		}
		parent::tearDown();
	}

	public function test_discover_parses_inline_config(): void {
		$config = TicketWebPluginCalendar::discover( $this->fixture( 'basement-calendar.html' ), self::PAGE_URL );

		$this->assertNotNull( $config );
		$this->assertSame( self::AJAX_URL, $config['ajax_url'] );
		$this->assertSame( '3a0d134b58', $config['nonce'] );
		$this->assertStringStartsWith( '{"id":null,"type":"calendar2"', $config['params'] );
		$this->assertStringEndsWith( '"page":0}', $config['params'] );
		$this->assertStringContainsString( 'America\/Chicago', $config['params'], 'params must be sent verbatim.' );
	}

	public function test_discover_handles_minimal_config_and_rejects_others(): void {
		$html = "<script>jQuery.ajax({ type: 'POST', dataType: 'json', url: 'https://crybaby.live/wp-admin/admin-ajax.php', data: { action: 'get_events_for_calendar', nonce: '22d43364f0', start: start_date, end: end_date, params: '{\"id\":\"5ec432767b094\",\"type\":\"calendar2\",\"name\":\"It\\'s\"}' } });</script>";
		$config = TicketWebPluginCalendar::discover( $html, 'https://crybaby.live/calendar/' );

		$this->assertSame( 'https://crybaby.live/wp-admin/admin-ajax.php', $config['ajax_url'] ?? null );
		$this->assertSame( '22d43364f0', $config['nonce'] ?? null );
		$this->assertSame( '{"id":"5ec432767b094","type":"calendar2","name":"It\\\'s"}', $config['params'] ?? null );

		$this->assertNull( TicketWebPluginCalendar::discover( '<div class="tw-plugin-calendar"></div>', self::PAGE_URL ) );
		$this->assertNull( TicketWebPluginCalendar::discover( str_replace( "nonce: '22d43364f0',", '', $html ), self::PAGE_URL ) );
	}

	public function test_request_body_uses_forward_window(): void {
		$config = array(
			'ajax_url' => self::AJAX_URL,
			'nonce'    => 'abc123',
			'params'   => '{"id":null}',
		);
		$body   = TicketWebPluginCalendar::requestBody( $config, new \DateTimeImmutable( '2026-12-09' ) );

		$this->assertSame(
			array(
				'action'   => 'get_events_for_calendar',
				'nonce'    => 'abc123',
				'start'    => '2026-12-09',
				'end'      => '2027-03-09',
				'params'   => '{"id":null}',
				'calcount' => '1',
			),
			$body
		);
	}

	public function test_decode_response_rejects_errors_and_empty_payloads(): void {
		$this->assertNull( TicketWebPluginCalendar::decodeResponse( '0' ) );
		$this->assertNull( TicketWebPluginCalendar::decodeResponse( '{"error":true,"err_message":"Invalid nonce"}' ) );
		$this->assertNull( TicketWebPluginCalendar::decodeResponse( '{"events":[],"mobile_events":[]}' ) );
		$this->assertCount( 3, TicketWebPluginCalendar::decodeResponse( $this->fixture( 'basement-calendar-response.json' ) )['events'] );
	}

	public function test_scraper_follows_calendar_ajax_and_returns_structured_events(): void {
		$this->mockHttp(
			array(
				self::PAGE_URL => $this->fixture( 'basement-calendar.html' ),
				self::AJAX_URL => $this->futureResponse(),
			)
		);

		$result = $this->fetch( self::PAGE_URL );

		$posts = array_values( array_filter( $this->requests, static fn( array $r ): bool => self::AJAX_URL === $r['url'] ) );
		$this->assertCount( 1, $posts, 'Calendar admin-ajax must be requested once. Requests: ' . $this->describeRequests() );
		$this->assertSame( 'POST', $posts[0]['method'] );
		$this->assertSame( 'get_events_for_calendar', $posts[0]['body']['action'] ?? null );
		$this->assertSame( '3a0d134b58', $posts[0]['body']['nonce'] ?? null );

		$this->assertCount( 3, $result['items'] ?? array(), 'Requests: ' . $this->describeRequests() );
		foreach ( $result['items'] as $item ) {
			$this->assertSame( 'ticketweb_plugin', $item['metadata']['extraction_method'] );
		}
		$titles = array_column( $result['items'], 'title' );
		$this->assertContains( 'Katie Pruitt - Fools for the Fleeting Tour w/ Anthony da Costa and BAERD', $titles );
	}

	public function test_page_without_calendar_config_makes_no_ajax_request(): void {
		$html = str_replace( 'get_events_for_calendar', 'some_other_action', $this->fixture( 'basement-calendar.html' ) );
		$this->mockHttp( array( self::PAGE_URL => $html ) );

		$result = $this->fetch( self::PAGE_URL );

		$this->assertSame( array(), array_filter( $this->requests, static fn( array $r ): bool => self::AJAX_URL === $r['url'] ) );
		foreach ( $result['items'] ?? array() as $item ) {
			$this->assertNotSame( 'ticketweb_plugin', $item['metadata']['extraction_method'] ?? '' );
		}
	}

	/**
	 * Recorded response with event dates shifted into the near future so the
	 * processor's past-event filter keeps them.
	 */
	private function futureResponse(): string {
		$json = $this->fixture( 'basement-calendar-response.json' );
		foreach ( array( '2026-12-01', '2026-12-02', '2026-12-09' ) as $i => $date ) {
			$json = str_replace( $date, gmdate( 'Y-m-d', strtotime( '+' . ( $i + 3 ) . ' days' ) ), $json );
		}
		return $json;
	}

	/**
	 * Serve canned bodies by URL; anything else is a 404.
	 *
	 * @param array<string, string> $routes URL => body.
	 */
	private function mockHttp( array $routes ): void {
		$this->requests  = array();
		$this->http_mock = function ( $preempt, $args, $url ) use ( $routes ) {
			$this->requests[] = array(
				'url'    => $url,
				'method' => strtoupper( (string) ( $args['method'] ?? 'GET' ) ),
				'body'   => $args['body'] ?? null,
			);
			$found = isset( $routes[ $url ] );
			return array(
				'headers'  => array(),
				'body'     => $found ? $routes[ $url ] : 'Not Found',
				'response' => array(
					'code'    => $found ? 200 : 404,
					'message' => $found ? 'OK' : 'Not Found',
				),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $this->http_mock, self::MOCK_PRIORITY, 3 );
	}

	/**
	 * Run the public fetch entry point and flatten its DataPackets.
	 *
	 * @param string $url Calendar page URL.
	 * @return array{items?: array<int, array{title: string, content: string, metadata: array}>}
	 */
	private function fetch( string $url ): array {
		$packets = ( new UniversalWebScraper() )->get_fetch_data(
			'direct',
			array(
				'source_url' => $url,
				'max_items'  => 0,
			)
		);

		$this->assertNotWPError( $packets, 'Fetch failed. Requests: ' . $this->describeRequests() );
		$this->assertIsArray( $packets );

		if ( empty( $packets ) ) {
			return array();
		}
		if ( isset( $packets['items'] ) ) {
			return $packets;
		}

		$items = array();
		foreach ( $packets as $packet ) {
			$this->assertInstanceOf( DataPacket::class, $packet );
			$entry   = $packet->addTo( array() )[0];
			$items[] = array(
				'title'    => (string) ( $entry['data']['title'] ?? '' ),
				'content'  => (string) ( $entry['data']['body'] ?? '' ),
				'metadata' => (array) ( $entry['metadata'] ?? array() ),
			);
		}

		return array( 'items' => $items );
	}

	private function describeRequests(): string {
		return empty( $this->requests ) ? '(none)' : implode( ', ', array_map( static fn( array $r ): string => $r['method'] . ' ' . $r['url'], $this->requests ) );
	}

	private function fixture( string $name ): string {
		$path     = __DIR__ . '/../Fixtures/ticketweb-plugin/' . $name;
		$contents = is_readable( $path ) ? (string) file_get_contents( $path ) : '';
		$this->assertNotSame( '', $contents, 'Fixture missing or empty: ' . $path );
		return $contents;
	}
}
