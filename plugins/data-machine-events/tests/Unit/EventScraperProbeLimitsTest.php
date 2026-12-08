<?php
/**
 * Bounded probe mode for test-event-scraper (issue #4345).
 *
 * The fixture site is generated per test: listing pages are paginated with
 * a `rel="next"` link (far more pages than a probe needs) and every page
 * links to many off-site detail pages that carry Event JSON-LD, so the
 * LinkedEventPages follow stage would fetch them. HTTP is mocked with
 * `pre_http_request` and every request is recorded per kind.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Abilities\EventScraperTest;
use DataMachineEvents\Core\Fetch\FetchTierSettings;
use DataMachineEvents\Core\Fetch\ProbeLimits;
use DataMachineEvents\Core\Fetch\SiteDiscoveryCache;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\WordPressGenericExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\LinkedEventPages;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper;
use WP_UnitTestCase;

class EventScraperProbeLimitsTest extends WP_UnitTestCase {

	private const LISTING_HOST = 'probe-venue.example';
	private const DETAIL_HOST  = 'probe-tickets.example';
	private const PAGES        = 30;
	private const LINKS        = 30;

	/** @var array<int, string> Every requested URL, in order. */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		// No real pacing in the fixture runs unless a test opts in.
		update_option( FetchTierSettings::OPTION, array( 'host_min_interval' => 0 ) );
		SiteDiscoveryCache::reset();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		delete_option( FetchTierSettings::OPTION );
		SiteDiscoveryCache::setClock( null );
		SiteDiscoveryCache::reset();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_schema_advertises_probe_limits(): void {
		$ability = wp_get_ability( 'data-machine-events/test-event-scraper' );
		$this->assertNotNull( $ability );

		$properties = $ability->get_input_schema()['properties'];
		$this->assertSame( 'integer', $properties['max_pages']['type'] );
		$this->assertSame( 1, $properties['max_pages']['minimum'] );
		$this->assertSame( 'integer', $properties['max_detail_follows']['type'] );
		$this->assertSame( 0, $properties['max_detail_follows']['minimum'] );
		$this->assertSame( 'number', $properties['deadline']['type'] );
	}

	public function test_probe_limits_make_one_listing_fetch_and_no_detail_fetches(): void {
		$this->mockSite();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		wp_get_ability( 'data-machine-events/test-event-scraper' )->execute(
			array(
				'target_url'         => $this->listingUrl( 1 ),
				'max_pages'          => 1,
				'max_detail_follows' => 0,
			)
		);

		$this->assertSame( array( $this->listingUrl( 1 ) ), $this->requestsOf( self::LISTING_HOST ) );
		$this->assertSame( array(), $this->requestsOf( self::DETAIL_HOST ) );
	}

	public function test_max_detail_follows_caps_linked_event_pages(): void {
		$this->mockSite();

		$result = ( new EventScraperTest() )->test( $this->listingUrl( 1 ), null, array( 'max_detail_follows' => 3 ) );

		$this->assertIsArray( $result, (string) wp_json_encode( $result ) );
		$this->assertCount( 3, $this->requestsOf( self::DETAIL_HOST ) );
		$this->assertSame( 3, $result['event_data']['event_count'] );
	}

	public function test_past_deadline_stops_without_further_fetches_or_sleeps(): void {
		$this->mockSite();
		// Pace hard and mark the host as just fetched: without the deadline
		// the first request alone would sleep for 30 seconds.
		update_option( FetchTierSettings::OPTION, array( 'host_min_interval' => 30 ) );
		set_transient( 'dme_fetch_last_' . md5( self::LISTING_HOST ), (string) microtime( true ), 60 );

		$started = microtime( true );
		( new EventScraperTest() )->test( $this->listingUrl( 1 ), null, array( 'deadline' => microtime( true ) - 10 ) );
		$elapsed = microtime( true ) - $started;

		$this->assertSame( array( $this->listingUrl( 1 ) ), $this->requestsOf( self::LISTING_HOST ), 'Only the initial listing page is fetched.' );
		$this->assertSame( array(), $this->requestsOf( self::DETAIL_HOST ) );
		$this->assertLessThan( 10.0, $elapsed, 'Pacing sleeps must not run past the deadline.' );
	}

	public function test_defaults_are_unchanged_without_probe_inputs(): void {
		$this->mockSite();

		$result = ( new EventScraperTest() )->test( $this->listingUrl( 1 ) );

		$this->assertIsArray( $result, (string) wp_json_encode( $result ) );
		// Production budget: LinkedEventPages follows MAX_FETCHES links, then
		// pagination continues until a page adds no structured events.
		$this->assertCount( LinkedEventPages::MAX_FETCHES, $this->requestsOf( self::DETAIL_HOST ) );
		$this->assertSame( array( $this->listingUrl( 1 ), $this->listingUrl( 2 ) ), $this->requestsOf( self::LISTING_HOST ) );
		$this->assertSame( LinkedEventPages::MAX_FETCHES, $result['event_data']['event_count'] );
	}

	public function test_structured_pagination_honours_max_pages_and_defaults(): void {
		$this->mockStructuredSite( true );
		$this->assertCount( 1, $this->scrape( array( 'max_pages' => 1 ) )['items'] ?? array() );
		$this->assertSame( array( $this->listingUrl( 1 ) ), $this->requests );

		$this->requests = array();
		$this->assertCount( UniversalWebScraper::MAX_PAGES, $this->scrape()['items'] ?? array() );
		$this->assertCount( UniversalWebScraper::MAX_PAGES, $this->requests, 'Default pagination still walks up to MAX_PAGES.' );
	}

	public function test_pagination_ends_when_a_page_adds_no_new_events(): void {
		$this->mockStructuredSite( false );

		$result = $this->scrape();

		$this->assertCount( 1, $result['items'] ?? array() );
		$this->assertSame( array( $this->listingUrl( 1 ), $this->listingUrl( 2 ) ), $this->requests );
	}

	public function test_probe_scope_is_cleared_after_the_run(): void {
		$this->mockSite();
		( new EventScraperTest() )->test( $this->listingUrl( 1 ), null, array( 'max_pages' => 1 ) );

		$this->assertTrue( ProbeLimits::isEmpty( ProbeLimits::current() ) );
	}

	public function test_wordpress_generic_rest_responses_are_memoized_per_fetch_cycle(): void {
		$base = 'https://probe-wp.example';
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $base ) {
				$this->requests[] = $url;
				if ( $base . '/wp-json/wp/v2/types' === $url ) {
					$body = wp_json_encode(
						array(
							'events' => array(
								'name'      => 'Events',
								'slug'      => 'events',
								'rest_base' => 'events',
							),
						)
					);
				} elseif ( str_starts_with( $url, $base . '/wp-json/wp/v2/events' ) ) {
					$body = wp_json_encode( array() );
				} else {
					$body = '';
				}
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array( 'code' => 200 ),
				);
			},
			10,
			3
		);

		$extractor = new WordPressGenericExtractor();
		$html      = '<html><head><link rel="https://api.w.org/" href="' . $base . '/wp-json/"></head><body><img src="' . $base . '/wp-content/uploads/a.jpg"></body></html>';
		foreach ( array( 1, 2, 3 ) as $page ) {
			$extractor->extract( $html, $base . '/shows/?page=' . $page );
		}
		$rest_requests = array_values( array_filter( $this->requests, static fn( string $url ): bool => str_contains( $url, '/wp-json/' ) ) );
		$this->assertSame( array( $base . '/wp-json/wp/v2/types', $base . '/wp-json/wp/v2/events?per_page=50&_embed' ), $rest_requests );

		// A new fetch cycle reuses the site-level cache (issue #4351) until the TTL passes.
		$now = 1000000.0;
		SiteDiscoveryCache::setClock( static function () use ( &$now ): float {
			return $now;
		} );
		SiteDiscoveryCache::reset();
		$extractor->resetRunCache();
		$extractor->extract( $html, $base . '/shows/' );
		$extractor->resetRunCache();
		$extractor->extract( $html, $base . '/shows/' );
		$this->assertCount( 4, array_filter( $this->requests, static fn( string $url ): bool => str_contains( $url, '/wp-json/' ) ) );

		$now += SiteDiscoveryCache::TTL + 1;
		$extractor->resetRunCache();
		$extractor->extract( $html, $base . '/shows/' );
		$this->assertCount( 6, array_filter( $this->requests, static fn( string $url ): bool => str_contains( $url, '/wp-json/' ) ) );
	}

	private function listingUrl( int $page ): string {
		return 'https://' . self::LISTING_HOST . '/shows/?page=' . $page;
	}

	/** @return string[] */
	private function requestsOf( string $host ): array {
		return array_values(
			array_filter(
				$this->requests,
				static fn( string $url ): bool => wp_parse_url( $url, PHP_URL_HOST ) === $host
			)
		);
	}

	/**
	 * Listing pages without structured data, each linking to many detail
	 * pages carrying Event JSON-LD, paginated far beyond MAX_PAGES.
	 */
	private function mockSite(): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requests[] = $url;
				$host             = wp_parse_url( $url, PHP_URL_HOST );
				$body             = '';
				if ( self::LISTING_HOST === $host ) {
					parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
					$body = $this->listingPage( max( 1, (int) ( $query['page'] ?? 1 ) ) );
				} elseif ( self::DETAIL_HOST === $host ) {
					$body = $this->detailPage( (string) wp_parse_url( $url, PHP_URL_PATH ) );
				}
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array( 'code' => 200 ),
				);
			},
			10,
			3
		);
	}

	private function listingPage( int $page ): string {
		$html = '<!doctype html><html><body><h1>Shows</h1>';
		for ( $i = 1; $i <= self::LINKS; ++$i ) {
			$html .= sprintf( '<a href="https://%s/show-%d-%d">Show %d</a>', self::DETAIL_HOST, $page, $i, $i );
		}
		if ( $page < self::PAGES ) {
			$html .= '<nav class="pagination"><a rel="next" href="' . esc_url( $this->listingUrl( $page + 1 ) ) . '">Next</a></nav>';
		}
		return $html . '</body></html>';
	}

	private function detailPage( string $path ): string {
		$slug  = trim( $path, '/' );
		$event = array(
			'@context'  => 'https://schema.org',
			'@type'     => 'MusicEvent',
			'name'      => 'Probe ' . $slug,
			'startDate' => '2035-10-' . sprintf( '%02d', ( crc32( $slug ) % 28 ) + 1 ) . 'T20:00:00-05:00',
			'location'  => array(
				'@type' => 'Place',
				'name'  => 'Probe Hall',
			),
		);
		return '<!doctype html><html><body><script type="application/ld+json">' . wp_json_encode( $event ) . '</script></body></html>';
	}

	/**
	 * Listing pages carrying one JSON-LD event each, paginated far beyond
	 * MAX_PAGES. With $unique_per_page false every page repeats one event.
	 */
	private function mockStructuredSite( bool $unique_per_page ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $unique_per_page ) {
				$this->requests[] = $url;
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$page  = max( 1, (int) ( $query['page'] ?? 1 ) );
				$label = $unique_per_page ? $page : 1;
				$event = array(
					'@context'  => 'https://schema.org',
					'@type'     => 'MusicEvent',
					'name'      => 'Structured Probe ' . $label,
					'startDate' => sprintf( '2035-%02d-%02dT20:00:00-05:00', ( ( $label - 1 ) % 12 ) + 1, ( ( $label - 1 ) % 28 ) + 1 ),
				);
				$body  = '<!doctype html><html><body><script type="application/ld+json">' . wp_json_encode( $event ) . '</script>';
				if ( $page < self::PAGES ) {
					$body .= '<nav class="pagination"><a rel="next" href="' . esc_url( $this->listingUrl( $page + 1 ) ) . '">Next</a></nav>';
				}
				return array(
					'headers'  => array(),
					'body'     => $body . '</body></html>',
					'response' => array( 'code' => 200 ),
				);
			},
			10,
			3
		);
	}

	private function scrape( array $probe = array() ): array {
		$method = new \ReflectionMethod( UniversalWebScraper::class, 'executeFetch' );
		$run    = static fn() => $method->invoke(
			new UniversalWebScraper(),
			array( 'source_url' => 'https://' . self::LISTING_HOST . '/shows/?page=1' ),
			ExecutionContext::direct( 'universal_web_scraper' )
		);
		return ProbeLimits::run( $probe, $run );
	}
}
