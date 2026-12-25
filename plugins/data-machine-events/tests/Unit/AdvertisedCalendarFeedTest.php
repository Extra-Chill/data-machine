<?php
/**
 * Advertised iCal feed discovery for the universal scraper.
 *
 * Regression coverage for City Winery listing pages, which render events
 * client-side but advertise <link rel="alternate" type="text/calendar">.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixtures.

use DataMachine\Core\DataPacket;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\AdvertisedCalendarFeed;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper;
use WP_UnitTestCase;

class AdvertisedCalendarFeedTest extends WP_UnitTestCase {

	private const PAGE_URL = 'https://citywinery.com/pages/events/pittsburgh';
	private const FEED_URL = 'https://awsapi.citywinery.com/feeds/Pittsburgh/events.ics';

	/**
	 * Run after any other pre_http_request filter in the suite so the canned
	 * response always has the final say.
	 */
	private const MOCK_PRIORITY = PHP_INT_MAX;

	/** @var string[] */
	private array $requests = array();

	/** @var callable|null */
	private $http_mock = null;

	public function setUp(): void {
		parent::setUp();
		// TieredFetcher keeps per-host backoff/tier/failure/throttle state in
		// transients; other suite tests must not leak it into these hosts.
		foreach ( array( 'citywinery.com', 'awsapi.citywinery.com' ) as $host ) {
			foreach ( array( 'backoff', 'tier', 'failures', 'last' ) as $kind ) {
				delete_transient( 'dme_fetch_' . $kind . '_' . md5( $host ) );
			}
		}
	}

	public function tearDown(): void {
		if ( null !== $this->http_mock ) {
			remove_filter( 'pre_http_request', $this->http_mock, self::MOCK_PRIORITY );
			$this->http_mock = null;
		}
		parent::tearDown();
	}

	public function test_advertised_feed_is_followed_and_events_returned(): void {
		$this->mockHttp(
			array(
				self::PAGE_URL => $this->fixture( 'city-winery-listing.html' ),
				self::FEED_URL => $this->icsFixture(),
			)
		);

		$result = $this->fetch( self::PAGE_URL );

		$this->assertContains( self::FEED_URL, $this->requests, 'Advertised feed was not requested. Requests seen: ' . $this->describeRequests() );
		$this->assertArrayHasKey( 'items', $result, 'No items returned. Requests seen: ' . $this->describeRequests() );
		$this->assertCount( 2, $result['items'], 'Requests seen: ' . $this->describeRequests() );
		$titles = array_column( $result['items'], 'title' );
		$this->assertSame( array( 'Fixture Songwriter Night', 'Fixture Jazz Trio' ), $titles );
		foreach ( $result['items'] as $item ) {
			$this->assertSame( 'ics_feed', $item['metadata']['extraction_method'] );
			$this->assertStringNotContainsString( 'raw_html', $item['content'] );
		}
	}

	public function test_page_without_alternate_link_behaves_as_before(): void {
		$html = str_replace(
			'<link rel="alternate" type="text/calendar" href="https://awsapi.citywinery.com/feeds/Pittsburgh/events.ics" title="City Winery Pittsburgh Events (iCal)">',
			'',
			$this->fixture( 'city-winery-listing.html' )
		);
		$this->assertStringNotContainsString( 'text/calendar', $html );
		$this->mockHttp( array( self::PAGE_URL => $html ) );

		$result = $this->fetch( self::PAGE_URL );

		$this->assertSame( array(), preg_grep( '/\.ics/i', $this->requests ), 'No feed may be requested.' );
		foreach ( $result['items'] ?? array() as $item ) {
			$this->assertNotSame( 'ics_feed', $item['metadata']['extraction_method'] ?? '' );
		}
	}

	public function test_href_with_raw_spaces_is_fetched_percent_encoded(): void {
		$page_url    = 'https://citywinery.com/pages/events/new-york-city';
		$encoded_url = 'https://awsapi.citywinery.com/feeds/New%20York%20City/events.ics';
		$html        = str_replace(
			self::FEED_URL,
			'https://awsapi.citywinery.com/feeds/New York City/events.ics',
			$this->fixture( 'city-winery-listing.html' )
		);
		$this->mockHttp(
			array(
				$page_url    => $html,
				$encoded_url => $this->icsFixture(),
			)
		);

		$result = $this->fetch( $page_url );

		$this->assertContains( $encoded_url, $this->requests, 'Requests seen: ' . $this->describeRequests() );
		$this->assertSame( array(), preg_grep( '/New York City/', $this->requests ), 'Raw-space URL must never be requested.' );
		$this->assertCount( 2, $result['items'] ?? array(), 'Requests seen: ' . $this->describeRequests() );
		$this->assertSame( 'ics_feed', $result['items'][0]['metadata']['extraction_method'] );
	}

	public function test_matching_platform_extractor_keeps_precedence(): void {
		$start  = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '+3 days' ) );
		$jsonld = '<script type="application/ld+json">' . wp_json_encode(
			array(
				'@context'  => 'https://schema.org',
				'@type'     => 'MusicEvent',
				'name'      => 'Fixture JSON-LD Show',
				'startDate' => $start,
				'location'  => array(
					'@type' => 'Place',
					'name'  => 'City Winery Pittsburgh',
				),
			)
		) . '</script>';
		$html = str_replace( '</head>', $jsonld . '</head>', $this->fixture( 'city-winery-listing.html' ) );
		$this->mockHttp(
			array(
				self::PAGE_URL => $html,
				self::FEED_URL => $this->icsFixture(),
			)
		);

		$result = $this->fetch( self::PAGE_URL );

		$this->assertNotContains( self::FEED_URL, $this->requests, 'Requests seen: ' . $this->describeRequests() );
		$this->assertNotEmpty( $result['items'] ?? array(), 'JSON-LD path returned no items. Requests seen: ' . $this->describeRequests() );
		$this->assertSame( 'jsonld', $result['items'][0]['metadata']['extraction_method'] );
	}

	public function test_discover_resolves_relative_href_and_ignores_other_alternates(): void {
		$html = '<head>'
			. '<link rel="alternate" type="application/rss+xml" href="/feed.xml">'
			. '<link rel="stylesheet" type="text/calendar" href="/not-a-feed.ics">'
			. '<link REL="Alternate" TYPE="text/calendar; charset=utf-8" href="../feeds/My Room/events.ics">'
			. '</head>';

		$this->assertSame(
			'https://venue.example/feeds/My%20Room/events.ics',
			AdvertisedCalendarFeed::discover( $html, 'https://venue.example/pages/events' )
		);
		$this->assertNull( AdvertisedCalendarFeed::discover( '<head><title>None</title></head>', 'https://venue.example/' ) );
		$this->assertSame(
			'https://venue.example/feeds/a%20b.ics',
			AdvertisedCalendarFeed::resolve( 'https://venue.example/feeds/a%20b.ics', 'https://venue.example/' ),
			'Existing percent escapes must not be double-encoded.'
		);
	}

	/**
	 * Serve canned bodies by URL; anything else is a 404.
	 *
	 * @param array<string, string> $routes URL => body.
	 */
	private function mockHttp( array $routes ): void {
		$this->requests  = array();
		$this->http_mock = function ( $preempt, $args, $url ) use ( $routes ) {
			$this->requests[] = $url;
			if ( isset( $routes[ $url ] ) ) {
				return array(
					'headers'  => array(),
					'body'     => $routes[ $url ],
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			}
			return array(
				'headers'  => array(),
				'body'     => 'Not Found',
				'response' => array(
					'code'    => 404,
					'message' => 'Not Found',
				),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $this->http_mock, self::MOCK_PRIORITY, 3 );
	}

	/**
	 * Run the public fetch entry point and flatten its DataPackets.
	 *
	 * get_fetch_data() returns DataPacket objects and caps the batch at the
	 * handler's default max_items (1), so request unlimited items and
	 * normalize each packet back to { title, content, metadata }.
	 *
	 * @param string $url Listing page URL.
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

		$this->assertNotWPError( $packets, 'Fetch failed. Requests seen: ' . $this->describeRequests() );
		$this->assertIsArray( $packets );
		$this->assertContains( $url, $this->requests, 'Listing page was never requested through the mock. Requests seen: ' . $this->describeRequests() );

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
		return empty( $this->requests ) ? '(none)' : implode( ', ', $this->requests );
	}

	private function fixture( string $name ): string {
		$path     = __DIR__ . '/../Fixtures/advertised-ics/' . $name;
		$contents = is_readable( $path ) ? (string) file_get_contents( $path ) : '';
		$this->assertNotSame( '', $contents, 'Fixture missing or empty: ' . $path );
		return $contents;
	}

	/**
	 * ICS fixture with dates shifted into the near future so date filters keep them.
	 */
	private function icsFixture(): string {
		$ics = $this->fixture( 'city-winery-events.ics' );
		foreach ( array( '20990501', '20990502', '20990503' ) as $i => $date ) {
			$ics = str_replace( $date, gmdate( 'Ymd', strtotime( '+' . ( $i + 2 ) . ' days' ) ), $ics );
		}
		return $ics;
	}
}
