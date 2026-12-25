<?php
/**
 * Dice event list widget (inline config + partner API) tests.
 *
 * Fixtures are trimmed captures (2026-12-24) of venue pages and the partner
 * API responses their widgets load. API keys and partner IDs are fake.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixtures.

use DataMachine\Core\DataPacket;
use DataMachineEvents\Core\Fetch\ProbeLimits;
use DataMachineEvents\Steps\EventImport\Handlers\DiceFm\DicePartnerApi;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\DiceEventListWidget;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper;
use WP_UnitTestCase;

class DiceEventListWidgetTest extends WP_UnitTestCase {

	private const PAGE_URL = 'https://dice-widget.example.com/shows/';
	private const API_KEY  = 'fixture-dice-key-0123456789';

	/** Run after any other pre_http_request filter so the canned response wins. */
	private const MOCK_PRIORITY = PHP_INT_MAX;

	/** @var array<int, array{url: string, headers: array, user_agent: string}> */
	private array $api_requests = array();

	/** @var array<int, array{level: string, message: string, context: array}> */
	private array $logs = array();

	/** @var callable|null */
	private $http_mock = null;

	/** @var callable */
	private $log_spy;

	public function setUp(): void {
		parent::setUp();
		foreach ( array( 'dice-widget.example.com', 'partners-endpoint.dice.fm' ) as $host ) {
			foreach ( array( 'backoff', 'tier', 'failures', 'last' ) as $kind ) {
				delete_transient( 'dme_fetch_' . $kind . '_' . md5( $host ) );
			}
		}
		$this->log_spy = function ( $level, $message, $context = array() ) {
			$this->logs[] = array(
				'level'   => (string) $level,
				'message' => (string) $message,
				'context' => (array) $context,
			);
		};
		add_action( 'datamachine_log', $this->log_spy, 10, 3 );
	}

	public function tearDown(): void {
		remove_action( 'datamachine_log', $this->log_spy, 10 );
		if ( null !== $this->http_mock ) {
			remove_filter( 'pre_http_request', $this->http_mock, self::MOCK_PRIORITY );
			$this->http_mock = null;
		}
		parent::tearDown();
	}

	public function test_discover_reads_plain_venue_config(): void {
		$this->assertSame(
			array(
				array(
					'api_key' => self::API_KEY,
					'filters' => array( 'venues' => array( 'El Club Detroit' ) ),
				),
			),
			DiceEventListWidget::discover( $this->fixture( 'el-club-plain.html' ) )
		);
	}

	public function test_discover_reads_escaped_config_and_deduplicates_repeats(): void {
		$expected = array(
			array(
				'api_key' => self::API_KEY,
				'filters' => array( 'promoters' => array( '158 Ludlow Rest LLC dba Pianos' ) ),
			),
		);

		$this->assertSame( $expected, DiceEventListWidget::discover( $this->fixture( 'pianos-escaped.html' ) ) );
		$this->assertSame( $expected, DiceEventListWidget::discover( $this->fixture( 'pianos-escaped-and-plain.html' ) ) );
	}

	public function test_discover_handles_escaped_quotes_braces_and_unicode_in_values(): void {
		$config = '{"apiKey":"k1","venues":["The \"Big\" {Room}); Caf\u00e9"],"tags":[]}';
		foreach ( array( $config, substr( (string) wp_json_encode( $config ), 1, -1 ) ) as $text ) {
			$found = DiceEventListWidget::discover( '<script>DiceEventListWidget.create(' . $text . ');</script>' );
			$this->assertSame( array( 'venues' => array( 'The "Big" {Room}); Café' ) ), $found[0]['filters'] ?? null );
		}

		$this->assertSame( array(), DiceEventListWidget::discover( '<script>DiceEventListWidget.create(options);</script>' ) );
	}

	public function test_scraper_imports_venue_widget_events(): void {
		$this->mockHttp( 'el-club-plain.html', array( $this->response( 'el-club-response.json' ) ) );

		$items = $this->fetch();

		$this->assertCount( 1, $this->api_requests );
		$query = $this->query( 0 );
		$this->assertSame( array( 'venues' => array( 'El Club Detroit' ) ), $query['filter'] );
		$this->assertSame( 'linkout,event', $query['types'] );
		$this->assertSame( self::API_KEY, $this->api_requests[0]['headers']['x-api-key'] ?? null );
		$this->assertStringStartsWith( 'DataMachine/', $this->api_requests[0]['user_agent'] );

		$this->assertCount( 3, $items );
		foreach ( $items as $item ) {
			$this->assertSame( 'dice_widget', $item['metadata']['extraction_method'] );
		}
		$this->assertStringNotContainsString( self::API_KEY, (string) wp_json_encode( $items ) );
		$this->assertStringNotContainsString( self::API_KEY, (string) wp_json_encode( $this->logs ) );
	}

	public function test_scraper_sends_promoter_filters(): void {
		$this->mockHttp( 'saint-vitus-promoters.html', array( $this->response( 'saint-vitus-response.json' ) ) );

		$this->assertCount( 2, $this->fetch() );
		$this->assertSame(
			array( 'promoters' => array( 'Saint Vitus LLC (dba Saint Vitus Bar)', 'SV Cathedral LLC' ) ),
			$this->query( 0 )['filter']
		);
	}

	public function test_paging_follows_next_and_ignores_number_of_events(): void {
		$this->mockHttp(
			str_replace( '"numberOfEvents":"50"', '"numberOfEvents":"1"', $this->fixture( 'el-club-plain.html' ) ),
			array( $this->generatedPage( 1, true ), $this->generatedPage( 2, true ), $this->generatedPage( 3, false ) )
		);

		$this->assertCount( 6, $this->fetch() );
		$this->assertSame( array( '1', '2', '3' ), array( $this->query( 0 )['page']['number'], $this->query( 1 )['page']['number'], $this->query( 2 )['page']['number'] ) );
	}

	public function test_paging_is_bounded(): void {
		$pages = array_map( fn( int $page ): string => $this->generatedPage( $page, true ), range( 1, DiceEventListWidget::MAX_PAGES + 2 ) );
		$this->mockHttp( 'el-club-plain.html', $pages );

		$this->fetchWidgets();

		$this->assertCount( DiceEventListWidget::MAX_PAGES, $this->api_requests );
		$this->assertNotEmpty( $this->warnings( 'pagination cap' ) );
	}

	public function test_probe_limits_bound_requests(): void {
		$this->mockHttp( 'el-club-plain.html', array( $this->generatedPage( 1, true ), $this->generatedPage( 2, true ), $this->generatedPage( 3, false ) ) );

		$events = ProbeLimits::run( array( 'max_pages' => 2 ), fn(): array => $this->fetchWidgets() );
		$this->assertCount( 2, $this->api_requests );
		$this->assertCount( 4, $events );

		$this->api_requests = array();
		$this->assertSame( array(), ProbeLimits::run( array( 'deadline' => time() - 1 ), fn(): array => $this->fetchWidgets() ) );
		$this->assertCount( 0, $this->api_requests );
	}

	/**
	 * @dataProvider unusable_configs
	 */
	public function test_config_without_key_or_filter_is_skipped_and_logged( string $config, string $reason ): void {
		$this->mockHttp( '<html><body><script>DiceEventListWidget.create(' . $config . ');</script></body></html>', array( $this->response( 'el-club-response.json' ) ) );

		$this->assertSame( array(), $this->fetchWidgets() );

		$this->assertCount( 0, $this->api_requests );
		$this->assertSame( $reason, $this->warnings( 'Skipping Dice widget' )[0]['context']['reason'] ?? null );
	}

	public function unusable_configs(): array {
		return array(
			'no filter'     => array( '{"apiKey":"k1","numberOfEvents":"5"}', 'missing_filter' ),
			'empty filters' => array( '{"apiKey":"k1","venues":[],"promoters":["", " "]}', 'missing_filter' ),
			'no key'        => array( '{"apiKey":"","venues":["El Club Detroit"]}', 'missing_api_key' ),
		);
	}

	/**
	 * @dataProvider failed_responses
	 */
	public function test_failed_api_request_warns_and_continues_with_fallbacks( int $status, string $body ): void {
		$ics  = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//x//x//EN\r\nBEGIN:VEVENT\r\nUID:fallback-1\r\nSUMMARY:Fallback Feed Show\r\nDTSTART:" . gmdate( 'Ymd', strtotime( '+10 days' ) ) . "T200000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$html = str_replace( '</head>', '<link rel="alternate" type="text/calendar" href="https://dice-widget.example.com/feed.ics"></head>', $this->fixture( 'el-club-plain.html' ) );
		$this->mockHttp( $html, array( $body ), $status, array( 'https://dice-widget.example.com/feed.ics' => $ics ) );

		$items = $this->fetch();

		$this->assertNotEmpty( $this->api_requests );
		$this->assertNotEmpty( $this->warnings( 'Dice widget: ' ) );
		$this->assertSame( array( 'Fallback Feed Show' ), array_column( $items, 'title' ) );
		$this->assertStringNotContainsString( self::API_KEY, (string) wp_json_encode( $this->logs ) );
	}

	public function failed_responses(): array {
		return array(
			'forbidden'      => array( 403, '{"message":"bad key ' . self::API_KEY . '"}' ),
			'malformed JSON' => array( 200, '<html>challenge</html>' ),
			'no data list'   => array( 200, '{"errors":[]}' ),
		);
	}

	public function test_transport_failure_does_not_log_the_key(): void {
		$this->mockHttp( 'el-club-plain.html', array( new \WP_Error( 'http_request_failed', 'Connection reset' ) ) );

		$this->assertSame( array(), $this->fetchWidgets() );
		$this->assertNotEmpty( $this->warnings( 'API request failed' ) );
		$this->assertStringNotContainsString( self::API_KEY, (string) wp_json_encode( $this->logs ) );
	}

	public function test_times_use_the_event_timezone(): void {
		$raw   = json_decode( $this->fixture( 'el-club-response.json' ), true )['data'][0];
		$event = DicePartnerApi::convertEvent( $raw );

		$this->assertSame( '2027-01-03T02:00:00Z', $raw['date'] );
		$this->assertSame( '2027-01-02', $event['startDate'] );
		$this->assertSame( '21:00', $event['startTime'] );
		$this->assertSame( 'America/Detroit', $event['venueTimezone'] );
	}

	public function test_cancelled_and_linkout_events_are_normalized(): void {
		$this->mockHttp( 'el-club-plain.html', array( $this->response( 'el-club-response.json' ) ) );
		$this->assertSame( 'EventCancelled', $this->fetchWidgets()[1]['eventStatus'] ?? null );

		remove_filter( 'pre_http_request', $this->http_mock, self::MOCK_PRIORITY );
		$this->mockHttp( 'el-club-plain.html', array( $this->response( 'sultan-room-response.json' ) ) );
		$this->assertStringStartsWith( 'https://ci.ovationtix.com/', $this->fetchWidgets()[0]['ticketUrl'] );
	}

	public function test_pinned_venue_imports_its_rooms(): void {
		$this->mockHttp( 'pianos-escaped.html', array( $this->response( 'pianos-response.json' ) ) );
		$this->assertCount( 2, $this->fetch( $this->pin( 'Pianos', 'New York', 'NY' ) ) );
	}

	/**
	 * @dataProvider room_names
	 */
	public function test_room_name_matching( string $dice_venue, string $pinned, bool $imports ): void {
		$body         = json_decode( $this->response( 'pianos-response.json' ), true );
		$body['data'] = array( array_merge( $body['data'][0], array( 'venue' => $dice_venue ) ) );
		$this->mockHttp( 'pianos-escaped.html', array( (string) wp_json_encode( $body ) ) );

		$this->assertCount( $imports ? 1 : 0, $this->fetch( $this->pin( $pinned, 'New York', 'NY' ) ) );
	}

	public function room_names(): array {
		return array(
			'dash room'           => array( 'Underground Music Venue - Cafe', 'Underground Music Venue', true ),
			'suffix room'         => array( 'The Sultan Room Rooftop', 'The Sultan Room', true ),
			'same name'           => array( 'Union Pool', 'Union Pool', true ),
			'unrelated'           => array( 'Knockdown Center', 'Pianos', false ),
			'unrelated with room' => array( 'Elsewhere: Zone One', 'Pianos', false ),
			'shared first word'   => array( 'Pianos Warehouse', 'Pianos', false ),
		);
	}

	public function test_room_label_in_another_state_is_skipped(): void {
		$this->mockHttp( 'pianos-escaped.html', array( $this->response( 'pianos-response.json' ) ) );
		$this->assertCount( 0, $this->fetch( $this->pin( 'Pianos', 'Austin', 'TX' ) ) );
	}

	public function test_promoter_show_at_unrelated_venue_is_skipped_for_pinned_venue(): void {
		$this->mockHttp( 'saint-vitus-promoters.html', array( $this->response( 'saint-vitus-response.json' ) ) );

		$items = $this->fetch( $this->pin( 'Saint Vitus Bar', 'Brooklyn', 'NY' ) );

		$expected = json_decode( $this->fixture( 'saint-vitus-response.json' ), true )['data'][0]['name'];
		$this->assertSame( array( $expected ), array_column( $items, 'title' ) );
	}

	/** Handler config pinning a venue. */
	private function pin( string $name, string $city, string $state ): array {
		$term = wp_insert_term( $name, 'venue' );
		$this->assertNotWPError( $term );
		update_term_meta( $term['term_id'], '_venue_city', $city );
		update_term_meta( $term['term_id'], '_venue_state', $state );
		update_term_meta( $term['term_id'], '_venue_country', 'US' );

		return array( 'venue' => (string) $term['term_id'] );
	}

	/** Recorded response with event dates moved into the near future. */
	private function response( string $name ): string {
		$body = json_decode( $this->fixture( $name ), true );
		foreach ( $body['data'] as $i => &$event ) {
			$event['date']     = gmdate( 'Y-m-d', strtotime( '+' . ( $i + 5 ) . ' days' ) ) . 'T02:00:00Z';
			$event['date_end'] = gmdate( 'Y-m-d', strtotime( '+' . ( $i + 5 ) . ' days' ) ) . 'T05:00:00Z';
		}
		return (string) wp_json_encode( $body );
	}

	/** Two synthetic events on one API page. */
	private function generatedPage( int $page, bool $has_next ): string {
		$body = json_decode( $this->response( 'el-club-response.json' ), true );
		unset( $body['data'][1] );
		$body['data'] = array_values( $body['data'] );
		foreach ( $body['data'] as $i => &$event ) {
			$event['id']   = "p{$page}-{$i}";
			$event['name'] = "Paged Show {$page}-{$i}";
		}
		unset( $event );
		$body['links']['next'] = $has_next ? 'https://events-api.dice.fm/api/v2/events?page[number]=' . ( $page + 1 ) : null;
		return (string) wp_json_encode( $body );
	}

	/**
	 * Serve the page, the API pages by `page[number]`, and extra routes; else 404.
	 *
	 * @param string                       $page   Fixture name or page HTML.
	 * @param array<int, string|\WP_Error> $bodies API responses in page order.
	 * @param int                          $status API status code.
	 * @param array<string, string>        $routes Extra URL => body.
	 */
	private function mockHttp( string $page, array $bodies, int $status = 200, array $routes = array() ): void {
		$routes[ self::PAGE_URL ] = str_ends_with( $page, '.html' ) ? $this->fixture( $page ) : $page;
		$this->http_mock          = function ( $preempt, $args, $url ) use ( $routes, $bodies, $status ) {
			$body = $routes[ $url ] ?? null;
			$code = null === $body ? 404 : 200;
			if ( str_starts_with( $url, DicePartnerApi::ENDPOINT ) ) {
				$this->api_requests[] = array(
					'url'        => $url,
					'headers'    => (array) ( $args['headers'] ?? array() ),
					'user_agent' => (string) ( $args['headers']['User-Agent'] ?? $args['user-agent'] ?? '' ),
				);
				$query = array();
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$body = $bodies[ (int) $query['page']['number'] - 1 ] ?? '{"data":[]}';
				$code = $status;
				if ( is_wp_error( $body ) ) {
					return $body;
				}
			}
			return array(
				'headers'  => array(),
				'body'     => $body ?? 'Not Found',
				'response' => array(
					'code'    => $code,
					'message' => '',
				),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $this->http_mock, self::MOCK_PRIORITY, 3 );
	}

	/** Discover and fetch without the surrounding scraper. */
	private function fetchWidgets(): array {
		$html = wp_remote_retrieve_body( wp_remote_get( self::PAGE_URL ) );
		return DiceEventListWidget::fetch(
			DiceEventListWidget::discover( $html ),
			self::PAGE_URL,
			$this->log_spy
		);
	}

	/**
	 * Run the public fetch entry point and flatten its DataPackets.
	 *
	 * @param array $config Extra handler config.
	 * @return array<int, array{title: string, content: string, metadata: array}>
	 */
	private function fetch( array $config = array() ): array {
		$packets = ( new UniversalWebScraper() )->get_fetch_data(
			'direct',
			$config + array(
				'source_url' => self::PAGE_URL,
				'max_items'  => 0,
			)
		);
		$this->assertNotWPError( $packets );

		return array_map(
			static function ( DataPacket $packet ): array {
				$entry = $packet->addTo( array() )[0];
				return array(
					'title'    => (string) ( $entry['data']['title'] ?? '' ),
					'content'  => (string) ( $entry['data']['body'] ?? '' ),
					'metadata' => (array) ( $entry['metadata'] ?? array() ),
				);
			},
			array_values( $packets['items'] ?? $packets )
		);
	}

	private function query( int $request ): array {
		$query = array();
		parse_str( (string) wp_parse_url( $this->api_requests[ $request ]['url'], PHP_URL_QUERY ), $query );
		return $query;
	}

	private function warnings( string $needle ): array {
		return array_values(
			array_filter(
				$this->logs,
				static fn( array $log ): bool => 'warning' === $log['level'] && str_contains( $log['message'], $needle )
			)
		);
	}

	private function fixture( string $name ): string {
		$path     = __DIR__ . '/../Fixtures/dice-widget/' . $name;
		$contents = is_readable( $path ) ? (string) file_get_contents( $path ) : '';
		$this->assertNotSame( '', $contents, 'Fixture missing or empty: ' . $path );
		return $contents;
	}
}
