<?php
/**
 * Site-level WP REST discovery is cached across scraper calls (issue #4351).
 *
 * Venue qualification calls test-event-scraper once per candidate URL on
 * the same site. The WordPressGenericExtractor types probe + CPT collection
 * and the API discovery fallback must hit the network once per site within
 * the TTL, not once per candidate.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Abilities\EventScraperTest;
use DataMachineEvents\Core\Fetch\FetchTierSettings;
use DataMachineEvents\Core\Fetch\SiteDiscoveryCache;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper;
use WP_UnitTestCase;

class SiteDiscoveryCacheTest extends WP_UnitTestCase {

	private const HOST = 'wp-cache-venue.example';

	/** @var array<int, string> Every requested URL, in order. */
	private array $requests = array();

	private float $now = 1000000.0;

	public function set_up(): void {
		parent::set_up();
		update_option( FetchTierSettings::OPTION, array( 'host_min_interval' => 0 ) );
		SiteDiscoveryCache::reset();
		SiteDiscoveryCache::setClock( fn(): float => $this->now );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		delete_option( FetchTierSettings::OPTION );
		SiteDiscoveryCache::setClock( null );
		SiteDiscoveryCache::reset();
		parent::tear_down();
	}

	public function test_candidates_on_one_site_share_types_and_collection_fetches(): void {
		$this->mockWordPressSite();
		$candidates = array( '/', '/events/', '/shows/', '/calendar/' );

		$results = array();
		foreach ( $candidates as $path ) {
			$result = ( new EventScraperTest() )->test( $this->url( $path ), null, array( 'max_pages' => 1, 'max_detail_follows' => 0 ) );
			$this->assertIsArray( $result, (string) wp_json_encode( $result ) );
			$results[] = $result;
		}

		$this->assertCount( 1, $this->requestsMatching( '/wp-json/wp/v2/types' ), 'One types probe per site.' );
		$this->assertCount( 1, $this->requestsMatching( '/wp-json/wp/v2/event?' ), 'One collection fetch per site.' );

		$titles = array_map( fn( array $r ): array => $this->eventTitles( $r ), $results );
		$this->assertSame( array( 'Cache Headliner', 'Cache Opener' ), $titles[0] );
		foreach ( $results as $i => $result ) {
			$this->assertSame( 2, $result['event_data']['event_count'], 'Candidate ' . $candidates[ $i ] );
			$this->assertSame( $titles[0], $titles[ $i ], 'Later calls return the same structured events.' );
		}
	}

	public function test_cache_expires_after_ttl(): void {
		$this->mockWordPressSite();

		( new EventScraperTest() )->test( $this->url( '/events/' ), null, array( 'max_pages' => 1, 'max_detail_follows' => 0 ) );
		$this->now += SiteDiscoveryCache::TTL - 1;
		( new EventScraperTest() )->test( $this->url( '/shows/' ), null, array( 'max_pages' => 1, 'max_detail_follows' => 0 ) );
		$this->assertCount( 1, $this->requestsMatching( '/wp-json/wp/v2/types' ) );

		$this->now += 2;
		$result = ( new EventScraperTest() )->test( $this->url( '/calendar/' ), null, array( 'max_pages' => 1, 'max_detail_follows' => 0 ) );
		$this->assertCount( 2, $this->requestsMatching( '/wp-json/wp/v2/types' ), 'Expired entries are refetched.' );
		$this->assertCount( 2, $this->requestsMatching( '/wp-json/wp/v2/event?' ) );
		$this->assertSame( 2, $result['event_data']['event_count'] );
	}

	public function test_negative_api_discovery_is_cached_per_site(): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requests[] = $url;
				return array(
					'headers'  => array(),
					'body'     => false !== strpos( $url, '/wp-json/' ) ? '{"code":"rest_no_route"}' : '<html><title>Just a moment...</title></html>',
					'response' => array( 'code' => false !== strpos( $url, '/wp-json/' ) ? 404 : 403 ),
				);
			},
			10,
			3
		);

		foreach ( array( '/events/', '/shows/', '/calendar/' ) as $path ) {
			try {
				( new UniversalWebScraper() )->get_fetch_data( 'direct', array( 'source_url' => $this->url( $path ) ) );
			} catch ( \RuntimeException $e ) {
				// Blocked listing page: expected.
				unset( $e );
			}
		}

		$this->assertCount( 1, $this->requestsMatching( '/wp-json/tribe/events/v1/events' ), 'Tribe discovery probed once per site.' );
		$this->assertCount( 1, $this->requestsMatching( '/wp-json/wp/v2/events?' ), 'wp/v2 discovery probed once per site.' );
	}

	private function url( string $path ): string {
		return 'https://' . self::HOST . $path;
	}

	/** @return string[] */
	private function requestsMatching( string $needle ): array {
		return array_values( array_filter( $this->requests, static fn( string $url ): bool => false !== strpos( $url, $needle ) ) );
	}

	/** @return string[] */
	private function eventTitles( array $result ): array {
		$titles = array_map( static fn( $item ): string => (string) ( $item['title'] ?? '' ), (array) ( $result['event_data']['items'] ?? array() ) );
		sort( $titles );
		return $titles;
	}

	/**
	 * Non-Tribe WordPress site: HTML pages carry WP markers only, the
	 * types endpoint advertises an `event` CPT and its collection holds two
	 * future events.
	 */
	private function mockWordPressSite(): void {
		$base = 'https://' . self::HOST;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $base ) {
				$this->requests[] = $url;
				$json             = array( 'content-type' => 'application/json' );
				if ( $base . '/wp-json/wp/v2/types' === $url ) {
					$headers = $json;
					$body    = wp_json_encode(
						array(
							'post'  => array(
								'slug'      => 'post',
								'rest_base' => 'posts',
							),
							'event' => array(
								'slug'      => 'event',
								'rest_base' => 'event',
							),
						)
					);
				} elseif ( str_starts_with( $url, $base . '/wp-json/wp/v2/event?' ) ) {
					$headers = $json;
					$body    = wp_json_encode(
						array(
							$this->restItem( 1, 'Cache Headliner', '2035-06-01 20:00:00' ),
							$this->restItem( 2, 'Cache Opener', '2035-06-02 19:00:00' ),
						)
					);
				} elseif ( wp_parse_url( $url, PHP_URL_HOST ) === self::HOST && false === strpos( $url, '/wp-json/' ) ) {
					$headers = array( 'content-type' => 'text/html' );
					$body    = '<!doctype html><html><head><title>Cache Venue</title>'
						. '<link rel="https://api.w.org/" href="' . $base . '/wp-json/" />'
						. '<link rel="stylesheet" href="' . $base . '/wp-content/themes/venue/style.css" />'
						. '</head><body><h1>Cache Venue</h1><p>Welcome.</p></body></html>';
				} else {
					return array(
						'headers'  => array(),
						'body'     => '',
						'response' => array( 'code' => 404 ),
					);
				}
				return array(
					'headers'  => $headers,
					'body'     => $body,
					'response' => array( 'code' => 200 ),
				);
			},
			10,
			3
		);
	}

	private function restItem( int $id, string $title, string $date ): array {
		return array(
			'id'      => $id,
			'link'    => 'https://' . self::HOST . '/event/' . sanitize_title( $title ) . '/',
			'title'   => array( 'rendered' => $title ),
			'excerpt' => array( 'rendered' => '<p>' . $title . ' live.</p>' ),
			'acf'     => array( 'event_date' => $date ),
		);
	}
}
