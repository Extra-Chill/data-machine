<?php
/**
 * See Tickets handler fixture tests (#3832).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Steps\EventImport\Handlers\SeeTickets\SeeTickets;
use DataMachineEvents\Steps\EventImport\Handlers\SeeTickets\SeeTicketsListingParser;
use DataMachineEvents\Steps\EventImport\Handlers\SeeTickets\SeeTicketsSettings;
use DataMachineEvents\Utilities\EventSourceIdentity;
use WP_UnitTestCase;

class SeeTicketsHandlerTest extends WP_UnitTestCase {

	private const VENUE_URL = 'https://www.seetickets.com/venue/the-test-room/9001';
	private const NL_URL    = 'https://www.seetickets.com/nl/venue/kleine-zaal/9002';

	/** @var string[] Requested URLs, in order. */
	private array $requests = array();

	/** @var array<int, array> Captured log entries. */
	private array $logs = array();

	public function setUp(): void {
		parent::setUp();
		( new ProcessedItems() )->create_table();
		$this->requests = array();
		$this->logs     = array();
		delete_option( SeeTickets::BACKOFF_OPTION );
		add_filter( 'data_machine_events_see_tickets_request_delay', '__return_zero' );
		add_action( 'datamachine_log', array( $this, 'captureLog' ), 10, 3 );
	}

	public function tearDown(): void {
		remove_action( 'datamachine_log', array( $this, 'captureLog' ), 10 );
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'data_machine_events_see_tickets_request_delay' );
		delete_option( SeeTickets::BACKOFF_OPTION );
		parent::tearDown();
	}

	public function captureLog( string $level, string $message, array $context = array() ): void {
		$this->logs[] = array(
			'level'   => $level,
			'message' => $message,
			'context' => $context,
		);
	}

	public function test_parser_reads_itemlist_json_ld_rows(): void {
		$rows = SeeTicketsListingParser::parse( $this->fixture( 'venue-listing-page-1.html' ) );

		$this->assertCount( 3, $rows );
		$this->assertSame( array( '3100001', '3100002', '3100003' ), array_column( $rows, 'id' ) );
		$this->assertSame( 'https://www.seetickets.com/event/night-swimmers/the-test-room/3100001', $rows[0]['url'] );
		$this->assertSame( array( 'Night Swimmers', 'Paper Lanterns' ), $rows[0]['performers'] );
		$this->assertSame( 'EventCancelled', $rows[1]['status'] );
		$this->assertSame( 'SoldOut', $rows[1]['availability'] );
		$this->assertSame( 'Folk & Friends Club Night', $rows[2]['title'] );
		$this->assertTrue( SeeTicketsListingParser::hasNextPage( $this->fixture( 'venue-listing-page-1.html' ), 2 ) );
		$this->assertFalse( SeeTicketsListingParser::hasNextPage( $this->fixture( 'venue-listing-page-2.html' ), 3 ) );
	}

	public function test_parser_reads_entity_encoded_json_ld_with_relative_urls(): void {
		// Live seetickets.com search pages emit type="application/ld&#x2B;json".
		$html = '<html><body><script type="application/ld&#x2B;json">'
			. '[{"@context":"http://schema.org","@type":"MusicEvent","name":"Encoded Gig",'
			. '"startDate":"2027-01-28T19:30","url":"/event/encoded-gig/the-room/3748109",'
			. '"location":{"@type":"place","name":"The Room","address":"London"}}]'
			. '</script></body></html>';

		$rows = SeeTicketsListingParser::parse( $html );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'https://www.seetickets.com/event/encoded-gig/the-room/3748109', $rows[0]['url'] );
		$this->assertSame( '3748109', $rows[0]['id'] );
	}

	public function test_parser_detects_real_block_interstitial(): void {
		$html = $this->fixture( 'blocked-interstitial.html' );
		$this->assertTrue( SeeTicketsListingParser::isBlockPage( $html ) );
		$this->assertSame( array(), SeeTicketsListingParser::parse( $html ) );
		$this->assertFalse( SeeTicketsListingParser::isBlockPage( $this->fixture( 'venue-listing-page-1.html' ) ) );
	}

	public function test_paginates_listing_and_normalizes_uk_events(): void {
		$this->mockSeeTickets();

		$events = $this->eventsByTitle( $this->fetch( array( 'listing_urls' => self::VENUE_URL ) ) );

		$this->assertSame( array( self::VENUE_URL, self::VENUE_URL . '?page=2' ), $this->requests );
		$this->assertCount( 4, $events );

		$headline = $events['Night Swimmers + Support'];
		$this->assertSame( array( 'Night Swimmers', 'Paper Lanterns' ), $headline['performers'] );
		$this->assertSame( '2031-06-12', $headline['startDate'] );
		$this->assertSame( '19:30', $headline['startTime'] );
		$this->assertSame( '23:00', $headline['endTime'] );
		$this->assertSame( 'The Test Room', $headline['venue'] );
		$this->assertSame( 'United Kingdom', $headline['venueCountry'] );
		$this->assertSame( 'Europe/London', $headline['venueTimezone'] );
		$this->assertSame( 'https://www.seetickets.com/event/night-swimmers/the-test-room/3100001', $headline['ticketUrl'] );
		$this->assertStringContainsString( '12.5', $headline['price'] );
		$this->assertStringContainsString( '15', $headline['price'] );
		$this->assertArrayNotHasKey( 'eventStatus', $headline );

		$this->assertSame( 'EventCancelled', $events['Cancelled Comet']['eventStatus'] );
		$this->assertSame( 'EventPostponed', $events['Late Autumn Revue']['eventStatus'] );
		$this->assertSame( '19:00', $events['Folk & Friends Club Night']['startTime'] );
	}

	public function test_eu_listing_uses_market_country_and_timezone(): void {
		$this->mockSeeTickets();

		$events = $this->eventsByTitle( $this->fetch( array( 'listing_urls' => self::NL_URL ) ) );

		$this->assertCount( 1, $events );
		$event = $events['De Testband'];
		$this->assertSame( 'Netherlands', $event['venueCountry'] );
		$this->assertSame( 'Europe/Amsterdam', $event['venueTimezone'] );
		$this->assertSame( '2031-07-04', $event['startDate'] );
		$this->assertSame( '21:00', $event['startTime'] );
		$this->assertSame( 'https://www.seetickets.com/nl/event/de-testband/kleine-zaal/3200001', $event['ticketUrl'] );
	}

	public function test_country_filter_and_url_dedupe_across_listings(): void {
		$this->mockSeeTickets();

		$packets = $this->fetch(
			array(
				'listing_urls' => self::VENUE_URL . "\n" . self::NL_URL . "\n" . self::VENUE_URL,
				'country'      => 'GB',
			)
		);

		$this->assertCount( 4, $packets );
		$this->assertCount( 3, $this->requests );
	}

	public function test_horizon_stops_pagination_before_window(): void {
		$this->mockSeeTickets();
		$days = (int) floor( ( strtotime( '2031-06-01' ) - time() ) / DAY_IN_SECONDS );

		$packets = $this->fetch(
			array(
				'listing_urls' => self::VENUE_URL,
				'horizon_days' => $days,
			)
		);

		$this->assertCount( 0, $packets );
		$this->assertSame( array( self::VENUE_URL ), $this->requests );
		$this->assertNotEmpty( $this->logsMatching( 'configured horizon' ) );
	}

	public function test_max_items_selects_nearest_dates_first(): void {
		$this->mockSeeTickets();

		$packets = $this->fetch(
			array(
				'listing_urls' => self::VENUE_URL,
				'max_items'    => 2,
			)
		);

		$titles = array_map(
			static fn( $packet ): string => $packet->addTo( array() )[0]['metadata']['original_title'],
			$packets
		);
		$this->assertSame( array( 'Night Swimmers + Support', 'Cancelled Comet' ), $titles );
	}

	public function test_block_stops_run_and_cooldown_skips_next_run(): void {
		$this->mockSeeTickets( 403 );

		$this->assertCount( 0, $this->fetch( array( 'listing_urls' => self::VENUE_URL . "\n" . self::NL_URL ) ) );
		$this->assertCount( 1, $this->requests, 'A block must stop the run, not try the next listing.' );
		$this->assertGreaterThan( HOUR_IN_SECONDS - 5, SeeTickets::cooldownRemaining() );
		$this->assertNotEmpty( $this->logsMatching( 'Blocked by See Tickets' ) );

		$this->requests = array();
		$this->assertCount( 0, $this->fetch( array( 'listing_urls' => self::VENUE_URL ) ) );
		$this->assertSame( array(), $this->requests, 'Cool-down must suppress requests.' );
		$this->assertNotEmpty( $this->logsMatching( 'cool-down is active' ) );
	}

	public function test_interstitial_with_200_counts_as_block(): void {
		$this->mockSeeTickets( 200, true );

		$this->assertCount( 0, $this->fetch( array( 'listing_urls' => self::VENUE_URL ) ) );
		$this->assertGreaterThan( 0, SeeTickets::cooldownRemaining() );
	}

	public function test_backoff_escalates_caps_and_clears(): void {
		$this->assertSame( HOUR_IN_SECONDS, SeeTickets::recordBlock() );
		$this->assertSame( 2 * HOUR_IN_SECONDS, SeeTickets::recordBlock() );
		$this->assertSame( 4 * HOUR_IN_SECONDS, SeeTickets::recordBlock( 60 ) );
		for ( $i = 0; $i < 6; $i++ ) {
			SeeTickets::recordBlock();
		}
		$this->assertSame( DAY_IN_SECONDS, SeeTickets::recordBlock() );

		SeeTickets::clearBackoff();
		$this->assertSame( 0, SeeTickets::cooldownRemaining() );
		$this->assertSame( 3 * HOUR_IN_SECONDS, SeeTickets::recordBlock( 3 * HOUR_IN_SECONDS ) );
	}

	public function test_clean_run_clears_previous_strikes(): void {
		update_option(
			SeeTickets::BACKOFF_OPTION,
			array(
				'strikes' => 3,
				'until'   => time() - 1,
			)
		);
		$this->mockSeeTickets();

		$this->assertCount( 1, $this->fetch( array( 'listing_urls' => self::NL_URL ) ) );
		$this->assertFalse( get_option( SeeTickets::BACKOFF_OPTION, false ) );
	}

	public function test_listing_urls_are_restricted_to_seetickets(): void {
		$urls = SeeTickets::parseListingUrls(
			"https://www.seetickets.com/venue/a/1\nhttp://www.seetickets.com/venue/b/2\nhttps://evil.example.com/venue/c/3, https://seetickets.com/search?q=london\nhttps://www.seetickets.com/venue/a/1"
		);
		$this->assertSame( array( 'https://www.seetickets.com/venue/a/1', 'https://seetickets.com/search?q=london' ), $urls );

		$settings = SeeTicketsSettings::sanitize(
			array(
				'listing_urls' => 'https://www.seetickets.com/venue/a/1 https://example.com/x',
				'max_items'    => '25',
			)
		);
		$this->assertSame( 'https://www.seetickets.com/venue/a/1', $settings['listing_urls'] );
		$this->assertSame( 25, $settings['max_items'] );
		$this->assertSame( SeeTickets::DEFAULT_MAX_ITEMS, SeeTicketsSettings::get_defaults()['max_items'] );
		$this->assertFalse( SeeTicketsSettings::requires_authentication() );

		$this->assertCount( 0, $this->fetch( array( 'listing_urls' => 'https://example.com/venue/1' ) ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_provider_id_is_stable_identity(): void {
		$handler = new SeeTickets();
		$context = ExecutionContext::fromFlow( 3832, 3832, 'see-tickets-stable', null, SeeTickets::HANDLER_SLUG );
		$rows    = SeeTicketsListingParser::parse( $this->fixture( 'venue-listing-page-1.html' ) );

		$event = $handler->convertRow( $rows[0] );
		$this->assertSame( '3100001', $event['source_item_id'] );
		$first = EventSourceIdentity::resolve( $event, $context );

		$rows[0]['title'] = 'Night Swimmers (rescheduled)';
		$rows[0]['start'] = '2031-06-13T19:30:00+01:00';
		$edited           = EventSourceIdentity::resolve( $handler->convertRow( $rows[0] ), $context );

		$this->assertSame( $first['item_identifier'], $edited['item_identifier'] );
		$this->assertNotSame( $first['event_identifier'], $edited['event_identifier'] );
	}

	public function test_timezone_resolution(): void {
		$this->assertSame( 'Europe/London', SeeTickets::resolveTimezone( 'GB' ) );
		$this->assertSame( 'Europe/Madrid', SeeTickets::resolveTimezone( 'ES' ) );
		$this->assertSame( 'Europe/Dublin', SeeTickets::resolveTimezone( 'GB', 'Europe/Dublin' ) );
		$this->assertSame( 'Europe/London', SeeTickets::resolveTimezone( 'GB', 'Not/AZone' ) );
		$this->assertSame( 'FR', SeeTickets::marketFromUrl( 'https://www.seetickets.com/fr/venue/x/1' ) );
		$this->assertSame( 'GB', SeeTickets::marketFromUrl( 'https://www.seetickets.com/venue/x/1' ) );
	}

	private function fetch( array $overrides ): array {
		$step   = 'see-tickets-' . uniqid();
		$result = ( new SeeTickets() )->get_fetch_data(
			1,
			array_merge(
				array(
					'pipeline_id'  => 1,
					'flow_id'      => abs( crc32( $step ) ),
					'flow_step_id' => $step,
					'max_items'    => 0,
				),
				$overrides
			),
			(string) wp_rand( 10000, 99999 )
		);
		$this->assertIsArray( $result );
		return $result;
	}

	/**
	 * @return array<string, array> Engine data keyed by event title.
	 */
	private function eventsByTitle( array $packets ): array {
		$events = array();
		foreach ( $packets as $packet ) {
			$entry = $packet->addTo( array() )[0];
			$body  = json_decode( $entry['data']['body'], true );
			$event = array_merge( $entry['metadata']['_engine_data'], $body['event'] );

			$events[ $event['title'] ] = $event;
		}
		return $events;
	}

	/**
	 * Serve fixture pages for See Tickets URLs.
	 *
	 * @param int  $status       HTTP status for every response.
	 * @param bool $interstitial Serve the block interstitial body.
	 */
	private function mockSeeTickets( int $status = 200, bool $interstitial = false ): void {
		$routes = array(
			self::VENUE_URL             => 'venue-listing-page-1.html',
			self::VENUE_URL . '?page=2' => 'venue-listing-page-2.html',
			self::NL_URL                => 'eu-listing-nl.html',
		);

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $routes, $status, $interstitial ) {
				if ( false === strpos( (string) $url, 'seetickets.com' ) ) {
					return $pre;
				}
				$this->requests[] = (string) $url;

				if ( $interstitial || 200 !== $status ) {
					$body = $this->fixture( 'blocked-interstitial.html' );
				} elseif ( isset( $routes[ $url ] ) ) {
					$body = $this->fixture( $routes[ $url ] );
				} else {
					$body = '<html><body>No events</body></html>';
				}

				return array(
					'headers'  => array( 'content-type' => 'text/html' ),
					'response' => array(
						'code'    => $status,
						'message' => 200 === $status ? 'OK' : 'Forbidden',
					),
					'body'     => $body,
				);
			},
			10,
			3
		);
	}

	private function fixture( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__ ) . '/Fixtures/see-tickets/' . $name );
	}

	private function logsMatching( string $needle ): array {
		return array_values(
			array_filter(
				$this->logs,
				static fn( array $log ): bool => false !== stripos( $log['message'], $needle )
			)
		);
	}
}
