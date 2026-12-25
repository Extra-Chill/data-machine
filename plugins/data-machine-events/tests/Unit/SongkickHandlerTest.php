<?php
/**
 * Songkick listing handler tests (#3831).
 *
 * Fixtures under tests/Fixtures/songkick mirror the markup of Songkick's
 * public metro-area listing (one MusicEvent JSON-LD block per row plus
 * will_paginate navigation). Dates are tokens ({{D+3}}) so the fixtures
 * never age into the past.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

require_once __DIR__ . '/EventUpsertTestCase.php';
require_once __DIR__ . '/SongkickTestDouble.php';

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\EngineData;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Steps\EventImport\Handlers\Songkick\Songkick;
use DataMachineEvents\Steps\EventImport\Handlers\Songkick\SongkickListingParser;
use DataMachineEvents\Steps\EventImport\Handlers\Songkick\SongkickSettings;
use DataMachineEvents\Utilities\EventIdentifierGenerator;

class SongkickHandlerTest extends EventUpsertTestCase {

	private const LISTING = 'https://www.songkick.com/metro-areas/24426-uk-london';

	/** @var array<int, array{url: string, headers: array}> */
	private array $requests = array();

	/** @var array<int, string|int|array> Page responses keyed by page number. */
	private array $pages = array();

	private string $flow_step_id;

	public function setUp(): void {
		parent::setUp();
		( new ProcessedItems() )->create_table();
		$this->requests              = array();
		$this->pages                 = array();
		$this->flow_step_id          = 'songkick-' . wp_generate_uuid4();
		SongkickTestDouble::$pauses  = array();
		SongkickTestDouble::$metrics = array();
		delete_transient( Songkick::BACKOFF_TRANSIENT . 'host' );
		delete_transient( Songkick::BACKOFF_TRANSIENT . md5( self::LISTING ) );
		add_filter( 'pre_http_request', array( $this, 'mockSongkick' ), 10, 3 );
	}

	public function tearDown(): void {
		global $wpdb;
		remove_filter( 'pre_http_request', array( $this, 'mockSongkick' ), 10 );
		delete_transient( Songkick::BACKOFF_TRANSIENT . 'host' );
		delete_transient( Songkick::BACKOFF_TRANSIENT . md5( self::LISTING ) );
		$wpdb->delete( $wpdb->prefix . ProcessedItems::TABLE_NAME, array( 'flow_step_id' => $this->flow_step_id ), array( '%s' ) );
		parent::tearDown();
	}

	public function test_normalizes_listing_urls(): void {
		$this->assertSame( self::LISTING, SongkickListingParser::normalizeListingUrl( 'https://www.songkick.com/en/metro-areas/24426-uk-london?page=3#metro-area-calendar' )['url'] );
		$artist = SongkickListingParser::normalizeListingUrl( 'songkick.com/artists/3822376-phoebe-bridgers' );
		$this->assertSame( 'https://www.songkick.com/artists/3822376-phoebe-bridgers/calendar', $artist['url'] );
		$this->assertSame( 'artist', $artist['kind'] );
		$this->assertSame( 'venue', SongkickListingParser::normalizeListingUrl( 'https://www.songkick.com/venues/17522-o2/calendar' )['kind'] );
		$this->assertNull( SongkickListingParser::normalizeListingUrl( 'https://www.songkick.com/concerts/43258196-x' ) );
		$this->assertNull( SongkickListingParser::normalizeListingUrl( 'https://evil.example/metro-areas/1-x' ) );
		$this->assertSame( self::LISTING, SongkickListingParser::pageUrl( self::LISTING, 1 ) );
		$this->assertSame( self::LISTING . '?page=2', SongkickListingParser::pageUrl( self::LISTING, 2 ) );
	}

	public function test_maps_canonical_url_lineup_venue_and_timezone(): void {
		$parsed = SongkickListingParser::parsePage( $this->fixture( 1 ) );
		$this->assertSame( 3, $parsed['raw_count'] );
		$this->assertTrue( $parsed['has_next'] );

		$event = $parsed['events'][0];
		$this->assertSame( '43258196', $event['source_item_id'] );
		$this->assertSame( 'Phoebe Bridgers', $event['title'] );
		$this->assertSame( 'https://www.songkick.com/concerts/43258196-phoebe-bridgers-at-o2', $event['source_url'] );
		$this->assertSame( array( 'Phoebe Bridgers', 'Isaac Wood', 'anaiis' ), $event['performers'] );
		$this->assertSame( 'The O2', $event['venue'] );
		$this->assertSame( 'Peninsula Sq', $event['venueAddress'] );
		$this->assertSame( 'GB', $event['venueCountry'] );
		$this->assertSame( '51.50155,0.00477', $event['venueCoordinates'] );
		$this->assertSame( 'Europe/London', $event['venueTimezone'] );
		$this->assertSame( $this->date( 3 ), $event['startDate'] );
		$this->assertSame( '18:00', $event['startTime'] );
		$this->assertSame( '', $event['endDate'] );
		$this->assertSame( 'http://www.theO2.co.uk', $event['venueWebsite'] );
		$this->assertArrayNotHasKey( 'eventStatus', $event );

		$festival = $parsed['events'][2];
		$this->assertSame( '43511458', $festival['source_item_id'] );
		$this->assertSame( 'Jungle Special | Insomnia London', $festival['title'] );
		$this->assertSame( $this->date( 20 ), $festival['endDate'] );
	}

	public function test_paginates_politely_with_browser_headers(): void {
		$this->pages = array(
			1 => $this->fixture( 1 ),
			2 => $this->fixture( 2 ),
		);

		$packets = $this->fetch( array( 'max_items' => 0 ) );

		$this->assertSame( array( self::LISTING, self::LISTING . '?page=2' ), array_column( $this->requests, 'url' ) );
		$this->assertStringContainsString( 'Mozilla/5.0', $this->requests[0]['headers']['User-Agent'] );
		$this->assertSame( 'https://www.songkick.com/', $this->requests[0]['headers']['Referer'] );
		$this->assertSame( self::LISTING, $this->requests[1]['headers']['Referer'] );
		$this->assertSame( array( Songkick::DEFAULT_DELAY_MS ), SongkickTestDouble::$pauses );

		// Phoebe, Hermanos, Jungle (ongoing), LCD (cancelled), Shacklewell (bad geo).
		$this->assertSame(
			array( $this->date( -5 ), $this->date( 3 ), $this->date( 4 ), $this->date( 6 ), $this->date( 7 ) ),
			array_map( fn( $p ) => $this->item( $p )['metadata']['_engine_data']['startDate'], $packets )
		);

		$metrics = SongkickTestDouble::$metrics[0];
		$this->assertSame( 2, $metrics['pages_fetched'] );
		$this->assertSame( 'last_page', $metrics['stop_reason'] );
		$this->assertSame( 1, $metrics['duplicate_events'] );
		$this->assertSame( 1, $metrics['unmappable_events'] );
		$this->assertSame( 1, $metrics['past_events'] );
		$this->assertFalse( $metrics['blocked'] );
	}

	public function test_page_cap_and_horizon_stop_pagination(): void {
		$this->pages = array(
			1 => $this->fixture( 1 ),
			2 => $this->fixture( 2 ),
		);
		$this->fetch( array( 'max_pages' => 1 ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'page_cap', SongkickTestDouble::$metrics[0]['stop_reason'] );

		$this->requests              = array();
		SongkickTestDouble::$metrics = array();
		$this->pages[1]              = $this->fixture( 2 );
		$packets                     = $this->fetch( array( 'horizon_days' => 2 ) );
		$this->assertSame( array(), $packets );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'horizon', SongkickTestDouble::$metrics[0]['stop_reason'] );
	}

	public function test_cancellation_and_malformed_geography(): void {
		$events = array_column( SongkickListingParser::parsePage( $this->fixture( 2 ) )['events'], null, 'source_item_id' );

		$this->assertSame( 'EventCancelled', $events['43442733']['eventStatus'] );
		$this->assertSame( 'America/New_York', $events['43442733']['venueTimezone'] );
		$this->assertSame( 'NY', $events['43442733']['venueState'] );

		$bad_geo = $events['43519054'];
		$this->assertSame( 'The Shacklewell Arms', $bad_geo['venue'] );
		$this->assertSame( '', $bad_geo['venueCoordinates'] );
		$this->assertSame( '', $bad_geo['venueCity'] );
		$this->assertSame( '', $bad_geo['venueWebsite'] );
		$this->assertSame( 'Europe/London', $bad_geo['venueTimezone'] );
		$this->assertArrayNotHasKey( '43600001', $events, 'Events without a venue are unmappable.' );

		$this->pages = array( 1 => $this->fixture( 2 ) );
		$cancelled   = null;
		foreach ( $this->fetch( array() ) as $packet ) {
			$item = $this->item( $packet );
			if ( 'LCD Soundsystem' === $item['metadata']['original_title'] ) {
				$cancelled = $item;
			}
		}
		$this->assertNotNull( $cancelled );
		$this->assertSame( 'EventCancelled', $cancelled['metadata']['_engine_data']['eventStatus'] );
	}

	public function test_processed_items_are_not_refetched(): void {
		$this->pages = array( 1 => $this->fixture( 1 ) );
		$first       = $this->fetch( array( 'max_items' => 0 ) );
		$this->assertCount( 3, $first );

		$ids = array_map( fn( $p ) => $this->item( $p )['metadata']['item_identifier'], $first );
		$this->assertSame( array( '43511458', '43258196', '43254301' ), $ids );

		// Fetch claims block a parallel run until released or completed.
		$this->assertSame( array(), $this->fetch( array( 'max_items' => 0 ) ) );
		$this->releaseClaims( $ids );
		$this->assertCount( 3, $this->fetch( array( 'max_items' => 0 ) ) );
		$this->releaseClaims( $ids );

		foreach ( $ids as $index => $id ) {
			( new ProcessedItems() )->add_processed_item( $this->flow_step_id, Songkick::HANDLER, $id, 9100 + $index );
		}

		$this->assertSame( array(), $this->fetch( array( 'max_items' => 0 ) ) );
	}

	public function test_update_keeps_item_identity_and_updates_same_post(): void {
		$this->pages = array( 1 => $this->fixture( 1 ) );
		$first       = $this->itemFor( '43254301' );
		$created     = $this->upsertItem( $first );
		$this->assertTrue( $created['success'], wp_json_encode( $created ) );
		$this->releaseClaims( array( '43511458', '43258196', '43254301' ) );

		// Songkick moves the show later and renames it; the provider ID holds.
		$this->pages    = array(
			1 => str_replace(
				array( 'Hermanos Gutierrez @ Eventim Apollo', '{{D+4}}T19:00:00' ),
				array( 'Hermanos Gutierrez: Sonido Cósmico Tour @ Eventim Apollo', '{{D+4}}T20:30:00' ),
				$this->fixture( 1, false )
			),
		);
		$this->pages[1] = $this->tokens( $this->pages[1] );
		$edited         = $this->itemFor( '43254301' );

		$this->assertSame( $first['metadata']['item_identifier'], $edited['metadata']['item_identifier'] );
		$this->assertNotSame( $first['metadata']['event_identifier'], $edited['metadata']['event_identifier'] );
		$this->assertSame( '20:30', $edited['metadata']['_engine_data']['startTime'] );

		$updated = $this->upsertItem( $edited );
		$this->assertTrue( $updated['success'], wp_json_encode( $updated ) );
		$this->assertSame( $created['data']['post_id'], $updated['data']['post_id'] );
	}

	public function test_title_cleanup_matches_cross_source_identity(): void {
		$event = SongkickListingParser::parsePage( $this->fixture( 1 ) )['events'][1];

		// The same show as another source (Ticketmaster/Dice) would title it.
		$other = EventIdentifierGenerator::generate( 'Hermanos Gutierrez', $this->date( 4 ), 'Eventim Apollo', '19:00', 'Europe/London' );
		$this->assertNotSame(
			$other,
			EventIdentifierGenerator::generate( 'Hermanos Gutierrez @ Eventim Apollo', $event['startDate'], $event['venue'], $event['startTime'], $event['venueTimezone'] ),
			'Raw Songkick titles would never match other sources.'
		);
		$this->assertSame(
			$other,
			EventIdentifierGenerator::generate( $event['title'], $event['startDate'], $event['venue'], $event['startTime'], $event['venueTimezone'] )
		);
	}

	public function test_block_records_reason_backs_off_and_keeps_earlier_pages(): void {
		$this->pages = array(
			1 => $this->fixture( 1 ),
			2 => 406,
		);
		$packets     = $this->fetch( array( 'max_items' => 0 ) );

		$this->assertCount( 3, $packets, 'Page 1 events survive a block on page 2.' );
		$metrics = SongkickTestDouble::$metrics[0];
		$this->assertTrue( $metrics['blocked'] );
		$this->assertSame( 406, $metrics['block_status'] );
		$this->assertStringStartsWith( 'cdn_bot_filter_406', $metrics['block_reason'] );

		// The refused listing is not retried until the backoff expires.
		$this->requests              = array();
		SongkickTestDouble::$metrics = array();
		$result                      = $this->fetch( array() );
		$this->assertWPError( $result );
		$this->assertSame( 'songkick_backoff', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
		$this->assertStringStartsWith( 'backoff_active', SongkickTestDouble::$metrics[0]['block_reason'] );
	}

	public function test_rate_limit_honours_retry_after_host_wide(): void {
		$this->pages = array( 1 => 429 );
		$result      = $this->fetch( array() );

		$this->assertWPError( $result );
		$this->assertSame( 'songkick_blocked', $result->get_error_code() );
		$this->assertSame( 429, SongkickTestDouble::$metrics[0]['block_status'] );

		$backoff = get_transient( Songkick::BACKOFF_TRANSIENT . 'host' );
		$this->assertIsArray( $backoff );
		$this->assertEqualsWithDelta( time() + 120, $backoff['until'], 5 );
	}

	public function test_settings_clamp_rate_limits(): void {
		$clean = SongkickSettings::sanitize(
			array(
				'source_url'       => 'https://www.songkick.com/en/metro-areas/7644-us-new-york-nyc?page=2',
				'max_pages'        => 500,
				'request_delay_ms' => 10,
			)
		);
		$this->assertSame( 'https://www.songkick.com/metro-areas/7644-us-new-york-nyc', $clean['source_url'] );
		$this->assertSame( Songkick::MAX_PAGES, $clean['max_pages'] );
		$this->assertSame( Songkick::MIN_DELAY_MS, $clean['request_delay_ms'] );
		$this->assertSame( Songkick::DEFAULT_MAX_ITEMS, SongkickSettings::get_defaults()['max_items'] );
		$this->assertFalse( SongkickSettings::requires_authentication() );
	}

	/**
	 * Serve fixture pages for songkick.com requests.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request args.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	public function mockSongkick( $pre, $args, $url ) {
		if ( false === strpos( (string) $url, 'songkick.com' ) ) {
			return $pre;
		}
		$this->requests[] = array(
			'url'     => (string) $url,
			'headers' => (array) ( $args['headers'] ?? array() ),
		);

		$query = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$page = max( 1, (int) ( $query['page'] ?? 1 ) );
		$body = $this->pages[ $page ] ?? 404;

		if ( is_int( $body ) ) {
			return array(
				'headers'  => 429 === $body ? array( 'retry-after' => '120' ) : array( 'x-served-by' => 'cache-iad-test' ),
				'response' => array(
					'code'    => $body,
					'message' => 'Blocked',
				),
				'body'     => '',
			);
		}

		return array(
			'headers'  => array( 'content-type' => 'text/html; charset=utf-8' ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => $body,
		);
	}

	private function fetch( array $overrides ): array|\WP_Error {
		return ( new SongkickTestDouble() )->get_fetch_data(
			1,
			array_merge(
				array(
					'pipeline_id'  => 1,
					'flow_id'      => 1,
					'flow_step_id' => $this->flow_step_id,
					'source_url'   => self::LISTING,
				),
				$overrides
			),
			(string) wp_rand( 10000, 99999 )
		);
	}

	private function releaseClaims( array $ids ): void {
		global $wpdb;
		foreach ( $ids as $id ) {
			$wpdb->delete(
				$wpdb->prefix . ProcessedItems::TABLE_NAME,
				array(
					'flow_step_id'    => $this->flow_step_id,
					'source_type'     => Songkick::HANDLER,
					'item_identifier' => $id,
					'status'          => ProcessedItems::STATUS_CLAIMED,
				),
				array( '%s', '%s', '%s', '%s' )
			);
		}
	}

	private function itemFor( string $source_id ): array {
		foreach ( $this->fetch( array( 'max_items' => 0 ) ) as $packet ) {
			$item = $this->item( $packet );
			if ( $source_id === $item['metadata']['item_identifier'] ) {
				return $item;
			}
		}
		$this->fail( 'Songkick item ' . $source_id . ' not fetched.' );
	}

	private function item( $packet ): array {
		$entry = $packet->addTo( array() )[0];
		return array(
			'content'  => $entry['data']['body'],
			'metadata' => $entry['metadata'],
		);
	}

	private function upsertItem( array $item ): array {
		$payload                  = json_decode( $item['content'], true );
		$event                    = array_merge( $payload['event'], $item['metadata']['_engine_data'] );
		$event['source_identity'] = EventIdentity::sourceIdentity(
			array(
				'source'    => Songkick::HANDLER,
				'source_id' => $item['metadata']['item_identifier'],
			),
			new EngineData( $event, 0 )
		);
		return $this->invoke_upsert( $event );
	}

	private function fixture( int $page, bool $resolve = true ): string {
		$html = (string) file_get_contents( dirname( __DIR__ ) . '/Fixtures/songkick/metro-page-' . $page . '.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local HTML fixture.
		return $resolve ? $this->tokens( $html ) : $html;
	}

	private function tokens( string $html ): string {
		return (string) preg_replace_callback(
			'/\{\{D([+-]\d+)\}\}/',
			fn( array $m ): string => $this->date( (int) $m[1] ),
			$html
		);
	}

	private function date( int $offset_days ): string {
		return ( new \DateTimeImmutable( 'today', new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d days', $offset_days ) )->format( 'Y-m-d' );
	}
}
