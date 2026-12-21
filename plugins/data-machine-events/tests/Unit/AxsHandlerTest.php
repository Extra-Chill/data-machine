<?php
/**
 * AXS handler tests: mapping, pagination, backoff, duplicates and updates.
 *
 * The fixture is a trimmed recording of real api.axs.com/v1/events
 * responses (Bluebird Theater, Mission Ballroom, Eventim Apollo, Wilson
 * Center). Dates are shifted into the future at test time.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\Database\TrackedItems\TrackedItems;
use DataMachine\Core\EngineData;
use DataMachineEvents\Core\SourceHealth;
use DataMachineEvents\Steps\EventImport\EventImportStep;
use DataMachineEvents\Steps\EventImport\Handlers\Axs\Axs;
use DataMachineEvents\Steps\EventImport\Handlers\Axs\AxsSettings;
use WP_UnitTestCase;

class AxsHandlerTest extends WP_UnitTestCase {

	/** @var array<int, array> Query args for each mocked API request. */
	private array $queries = array();

	/** @var array<int, array> Captured log entries. */
	private array $logs = array();

	private string $flow_step_id = '';

	public function setUp(): void {
		parent::setUp();
		( new ProcessedItems() )->create_table();
		( new TrackedItems() )->create_table();
		$this->queries      = array();
		$this->logs         = array();
		$this->flow_step_id = 'axs-step-' . uniqid();
		delete_transient( Axs::TOKEN_TRANSIENT );
		add_filter( 'data_machine_events_axs_request_delay_ms', '__return_zero' );
		add_action( 'datamachine_log', array( $this, 'captureLog' ), 10, 3 );
	}

	public function tearDown(): void {
		remove_action( 'datamachine_log', array( $this, 'captureLog' ), 10 );
		remove_all_filters( 'pre_http_request', 11 );
		remove_filter( 'data_machine_events_axs_request_delay_ms', '__return_zero' );
		delete_transient( Axs::TOKEN_TRANSIENT );
		parent::tearDown();
	}

	public function captureLog( string $level, string $message, array $context = array() ): void {
		$this->logs[] = array(
			'level'   => $level,
			'message' => $message,
			'context' => $context,
		);
	}

	public function test_maps_recorded_fixture_to_normalized_events(): void {
		$this->mockPages( array( $this->fixtureEvents() ) );

		$packets = $this->fetch( array( 'venue_ids' => '100811' ) );
		$bodies  = array();
		foreach ( $packets as $packet ) {
			$entry = $packet->addTo( array() )[0];
			$body  = json_decode( $entry['data']['body'], true );

			$bodies[ $entry['metadata']['axs_event_id'] ] = array(
				'event'    => $body['event'],
				'venue'    => $body['venue_metadata'],
				'metadata' => $entry['metadata'],
			);
		}

		// Kevin Bridges is Arts & Family; music-only by default.
		$this->assertArrayNotHasKey( '1234678', $bodies );
		// Wilson Center has a primary date plus three additional occurrences.
		$this->assertCount( 3 + 4, $bodies );

		$bad_plus = $bodies['1511118'];
		$this->assertSame( 'The Bad Plus Farewell Tour', $bad_plus['event']['title'] );
		$this->assertSame( '20:00', $bad_plus['event']['startTime'] );
		$this->assertSame( 'https://www.axs.com/events/1511118/the-bad-plus-farewell-tour-tickets', $bad_plus['event']['ticketUrl'] );
		$this->assertSame( 'KGNU Presents', $bad_plus['event']['organizer'] );
		$this->assertSame( '', $bad_plus['event']['price'], 'AXS $0 placeholders are unknown prices, not free.' );
		$this->assertSame( 'Bluebird Theater', $bad_plus['metadata']['_engine_data']['venue'] );
		$this->assertSame( 'America/Denver', $bad_plus['metadata']['_engine_data']['venueTimezone'] );
		$this->assertSame( 'Denver', $bad_plus['metadata']['_engine_data']['venueCity'] );
		$this->assertSame( 'US', $bad_plus['metadata']['_engine_data']['venueCountry'] );
		$this->assertSame( '1511118', $bad_plus['metadata']['item_identifier'] );
		$this->assertSame( 'axs', $bad_plus['metadata']['source_type'] );

		$chrissy = $bodies['1511128'];
		$this->assertSame( array( 'Chrissy Chlapecka', 'Slajer' ), $chrissy['metadata']['_engine_data']['performers'] );

		$cancelled = $bodies['1455615'];
		$this->assertSame( 'EventCancelled', $cancelled['metadata']['_engine_data']['eventStatus'] );

		$occurrence_ids = array_values( array_filter( array_map( 'strval', array_keys( $bodies ) ), static fn( string $id ): bool => str_starts_with( $id, '1418827' ) ) );
		$this->assertCount( 4, $occurrence_ids );
		$this->assertContains( '1418827', $occurrence_ids );

		$query = $this->queries[0];
		$this->assertSame( '1', $query['siteId'] );
		$this->assertSame( '100811', $query['venueId'] );
		$this->assertSame( (string) Axs::PAGE_SIZE, $query['rows'] );
		$this->assertSame( Axs::PUBLIC_ACCESS_TOKEN, $query['access_token'] );
	}

	public function test_include_non_music_keeps_theatre_and_comedy(): void {
		$this->mockPages( array( $this->fixtureEvents() ) );

		$packets = $this->fetch(
			array(
				'venue_ids'         => '100811',
				'include_non_music' => true,
				'max_items'         => 0,
			)
		);

		$ids = array_map( static fn( $packet ): string => (string) $packet->addTo( array() )[0]['metadata']['axs_event_id'], $packets );
		$this->assertContains( '1234678', $ids );
	}

	public function test_pages_until_meta_total(): void {
		$this->mockPages( $this->generatedPages( 250 ), 250 );

		$packets = $this->fetch(
			array(
				'location'  => '40.7128,-74.0060',
				'max_items' => 0,
			)
		);

		$this->assertCount( 250, $packets );
		$this->assertSame( array( '1', '2', '3' ), array_column( $this->queries, 'page' ) );
		$this->assertSame( '40.7128', $this->queries[0]['lat'] );
		$this->assertSame( '-74.006', $this->queries[0]['long'] );
		$this->assertSame( (string) Axs::DEFAULT_RADIUS, $this->queries[0]['radius'] );
		$this->assertEmpty( $this->logsMatching( 'pagination cap' ) );
	}

	public function test_page_cap_stops_and_warns(): void {
		$total = ( Axs::MAX_PAGES + 5 ) * Axs::PAGE_SIZE;
		$this->mockPages( $this->generatedPages( $total ), $total );

		$this->fetch(
			array(
				'venue_ids' => '100811',
				'max_items' => 5,
			)
		);

		$this->assertCount( Axs::MAX_PAGES, $this->queries );
		$this->assertCount( 1, $this->logsMatching( 'pagination cap' ) );
	}

	public function test_max_items_bounds_fanout_nearest_first(): void {
		$events = array_reverse( $this->generatedPages( 6 )[0] );
		$this->mockPages( array( $events ) );

		$packets = $this->fetch(
			array(
				'venue_ids' => '100811',
				'max_items' => 2,
			)
		);

		$titles = array_map( static fn( $packet ): string => $packet->addTo( array() )[0]['metadata']['original_title'], $packets );
		$this->assertSame( array( 'AXS Show 1', 'AXS Show 2' ), $titles );
	}

	public function test_same_event_from_two_venue_shards_is_one_item(): void {
		$this->mockPages( array( $this->fixtureEvents() ) );

		$packets = $this->fetch(
			array(
				'venue_ids' => '100811, https://www.axs.com/venues/101385/webster-hall-new-york-tickets',
				'max_items' => 0,
			)
		);

		$this->assertCount( 2, $this->queries );
		$this->assertSame( array( '100811', '101385' ), array_column( $this->queries, 'venueId' ) );
		$ids = array_map( static fn( $packet ): string => (string) $packet->addTo( array() )[0]['metadata']['item_identifier'], $packets );
		$this->assertSame( array_values( array_unique( $ids ) ), $ids );
		$this->assertCount( 7, $packets );
	}

	public function test_unchanged_events_are_skipped_and_changed_events_reemit(): void {
		$events = array_slice( $this->fixtureEvents(), 0, 2 );
		$this->mockPages( array( $events ) );
		$config = array( 'venue_ids' => '100811' );

		$first = $this->fetch( $config );
		$this->assertCount( 2, $first );
		$this->markProcessed( $first );

		// Re-run with identical content: nothing new.
		$this->assertCount( 0, $this->fetch( $config ) );

		// AXS moves the Bad Plus show an hour later: only that event re-emits,
		// under the same stable identity so the upsert updates the same post.
		remove_all_filters( 'pre_http_request', 11 );
		$events[0]['eventDateTime'] = substr( $events[0]['eventDateTime'], 0, 11 ) . '21:00:00';
		$this->mockPages( array( $events ) );

		$second = $this->fetch( $config );
		$this->assertCount( 1, $second );
		$entry = $second[0]->addTo( array() )[0];
		$this->assertSame( '1511118', $entry['metadata']['item_identifier'] );
		$this->assertSame( '21:00', $entry['metadata']['_engine_data']['startTime'] );

		// Once processed, the new revision is quiet again.
		$this->markProcessed( $second );
		$this->assertCount( 0, $this->fetch( $config ) );
	}

	public function test_cancellation_after_import_reemits_with_status(): void {
		$events = array_slice( $this->fixtureEvents(), 0, 1 );
		$this->mockPages( array( $events ) );
		$config = array( 'venue_ids' => '100811' );

		$this->markProcessed( $this->fetch( $config ) );

		remove_all_filters( 'pre_http_request', 11 );
		$events[0]['ticketing']['statusId'] = 2;
		$events[0]['ticketing']['status']   = 'Cancelled';
		$this->mockPages( array( $events ) );

		$packets = $this->fetch( $config );
		$this->assertCount( 1, $packets );
		$this->assertSame( 'EventCancelled', $packets[0]->addTo( array() )[0]['metadata']['_engine_data']['eventStatus'] );
	}

	public function test_rate_limit_backs_off_and_records_block(): void {
		$this->mockPages( $this->generatedPages( 300 ), 300, array( 2 => 429 ) );

		$packets = $this->fetch(
			array(
				'venue_ids' => '100811, 101385',
				'max_items' => 0,
			)
		);

		// Page 1 kept, page 2 rate-limited, no further requests (second venue skipped).
		$this->assertCount( 100, $packets );
		$this->assertCount( 2, $this->queries );
		$this->assertCount( 1, $this->logsMatching( 'backing off' ) );
	}

	public function test_forbidden_after_first_page_keeps_items_and_pauses_next_fetch(): void {
		$this->mockPages( $this->generatedPages( 101 ), 101, array( 2 => 403 ) );
		$overrides = array( 'venue_ids' => '100811, 101385' );
		$config    = $this->handlerConfig( $overrides );
		$key       = 'dme_axs_forbidden_' . md5( $config['flow_id'] . ':' . $this->flow_step_id );

		try {
			$this->assertCount( 100, $this->fetch( $overrides ) );
			$this->assertCount( 2, $this->queries );
			$result = ( new Axs() )->get_fetch_data( 1, $config );
			$this->assertWPError( $result );
			$this->assertSame( Axs::DEFERRED_ERROR, $result->get_error_code() );
			$this->assertCount( 2, $this->queries );
		} finally {
			delete_transient( $key );
		}
	}

	public function test_forbidden_flow_finishes_without_failure_and_skips_fetches_until_retry(): void {
		$this->mockPages( array( array() ), 0, array( 1 => 403 ) );
		$config = $this->handlerConfig( array() );
		$key    = 'dme_axs_forbidden_' . md5( $config['flow_id'] . ':' . $this->flow_step_id );
		$engine = array(
			'flow_config' => array(
				$this->flow_step_id => array_merge(
					$config,
					array(
						'handler_slugs'   => array( 'axs' ),
						'handler_configs' => array( 'axs' => array( 'venue_ids' => '100811, 101385' ) ),
					)
				),
			),
		);

		$jobs = new Jobs();
		$jobs->create_table();
		try {
			for ( $run = 0; $run < 2; ++$run ) {
				$job_id = $jobs->create_job( array( 'pipeline_id' => 1, 'flow_id' => $config['flow_id'] ) );
				$this->assertIsInt( $job_id );
				$result = ( new EventImportStep() )->execute(
					array(
						'job_id'       => $job_id,
						'flow_step_id' => $this->flow_step_id,
						'engine'       => new EngineData( $engine, $job_id ),
					)
				);
				$this->assertSame( 'completed_no_items', $result['status'] );
				$this->assertSame( Axs::DEFERRED_ERROR, $result['reason'] );
				$this->assertSame( array(), $result['packets'] );
				$job_engine = datamachine_get_engine_data( $job_id );
				$block      = $job_engine['step_results'][ $this->flow_step_id ]['source_block'] ?? array();
				$this->assertSame( 403, $block['status_code'] ?? null );
				$this->assertSame( 'cloudflare_managed_challenge', $block['challenge'] );
				$this->assertGreaterThan( time(), $block['retry_at'] );
				$health = SourceHealth::classify( array( 'latest_status' => $result['status'] ), $job_engine );
				$this->assertSame( 'blocked', $health['status'] );
				$this->assertTrue( $health['needs_attention'] );
			}
			$this->assertCount( 1, $this->queries );
			$this->assertCount( 1, $this->logsMatching( 'pausing requests for 24 hours' ) );
			$this->assertEmpty( $this->logsMatching( 'Event import handler failed' ) );

			// Simulate time passing without sleeping or waiting for WP to evict the transient.
			$block['retry_at'] = time() - 1;
			set_transient( $key, $block, DAY_IN_SECONDS );
			remove_all_filters( 'pre_http_request', 11 );
			$this->mockPages( array( $this->fixtureEvents() ) );
			$this->assertNotEmpty( $this->fetch( array( 'venue_ids' => '100811' ) ) );
			$this->assertCount( 2, $this->queries );
		} finally {
			delete_transient( $key );
		}
	}

	public function test_rejected_token_is_refreshed_from_axs_homepage(): void {
		$fresh = 'abcdef0123456789abcdef0123456789';
		$this->mockPages( array( $this->fixtureEvents() ), 0, array(), Axs::PUBLIC_ACCESS_TOKEN, $fresh );

		$packets = $this->fetch( array( 'venue_ids' => '100811' ) );

		$this->assertNotEmpty( $packets );
		$this->assertSame( array( Axs::PUBLIC_ACCESS_TOKEN, $fresh ), array_column( $this->queries, 'access_token' ) );
		$this->assertSame( $fresh, get_transient( Axs::TOKEN_TRANSIENT ) );
	}

	public function test_settings_and_helpers(): void {
		$this->assertSame( array( '100811', '101385' ), AxsSettings::parseVenueIds( '100811, https://www.axs.com/venues/101385/webster-hall, nope, 100811' ) );
		$this->assertSame( Axs::DEFAULT_MAX_ITEMS, AxsSettings::get_defaults()['max_items'] );
		$this->assertFalse( AxsSettings::requires_authentication() );
		$this->assertSame( 'https://www.axs.com/events/1/x', Axs::canonicalEventUrl( 'http://axs.com/events/1/x?skin=aeg#tickets', '1' ) );
		$this->assertSame( 'https://www.axs.com/events/42', Axs::canonicalEventUrl( '', '42' ) );
		$this->assertSame( 'EventPostponed', Axs::eventStatus( array( 'statusId' => 5, 'status' => 'Postponed' ) ) );
		$this->assertSame( '', Axs::eventStatus( array( 'statusId' => 7, 'status' => 'Sold Out' ) ) );
		$this->assertSame(
			Axs::PUBLIC_ACCESS_TOKEN,
			Axs::extractAccessToken( "fetch('https://api.axs.com/proxy/v2/users/country?access_token=" . Axs::PUBLIC_ACCESS_TOKEN . "', {" )
		);

		$handler = new Axs();
		$priced  = $this->fixtureEvents()[0];

		$priced['ticketPriceLow']  = '$25.00';
		$priced['ticketPriceHigh'] = '$40.00';
		$this->assertNotSame( '', $handler->convertEvent( $priced )[0]['price'] );
	}

	/**
	 * Mark fetched packets processed, as a completed pipeline would.
	 *
	 * @param array $packets Data packets.
	 */
	private function markProcessed( array $packets ): void {
		$repository = new ProcessedItems();
		foreach ( $packets as $packet ) {
			$identifier = (string) $packet->addTo( array() )[0]['metadata']['item_identifier'];
			$repository->add_processed_item( $this->flow_step_id, 'axs', $identifier, 1 );
		}
	}

	private function fetch( array $overrides ): array {
		$result = ( new Axs() )->get_fetch_data( 1, $this->handlerConfig( $overrides ), (string) wp_rand( 10000, 99999 ) );
		$this->assertIsArray( $result );
		return $result;
	}

	private function handlerConfig( array $overrides ): array {
		return array_merge(
			array(
				'pipeline_id'  => 1,
				'flow_id'      => abs( crc32( $this->flow_step_id ) ),
				'flow_step_id' => $this->flow_step_id,
			),
			$overrides
		);
	}

	/**
	 * Recorded fixture events with dates shifted into the future.
	 *
	 * @return array<int,array>
	 */
	private function fixtureEvents(): array {
		$data   = json_decode( (string) file_get_contents( __DIR__ . '/../Fixtures/axs/events-page.json' ), true );
		$events = $data['events'];
		$dates  = array();
		foreach ( $events as $event ) {
			$dates[] = substr( $event['eventDateTime'], 0, 10 );
			foreach ( $event['additionalDates'] as $extra ) {
				$dates[] = substr( $extra['eventDateTime'], 0, 10 );
			}
		}
		$anchor = new \DateTimeImmutable( min( $dates ) );
		$target = new \DateTimeImmutable( gmdate( 'Y-m-d', time() + ( 10 * DAY_IN_SECONDS ) ) );
		$shift  = (int) $anchor->diff( $target )->format( '%r%a' );

		$move = static function ( string $local ) use ( $shift ): string {
			return ( new \DateTimeImmutable( $local ) )->modify( sprintf( '%+d days', $shift ) )->format( 'Y-m-d\TH:i:s' );
		};

		foreach ( $events as &$event ) {
			$event['eventDateTime'] = $move( $event['eventDateTime'] );
			foreach ( $event['additionalDates'] as &$extra ) {
				$extra['eventDateTime'] = $move( $extra['eventDateTime'] );
			}
			unset( $extra );
		}
		unset( $event );

		return $events;
	}

	/**
	 * Generated music events split into API pages, one day apart.
	 *
	 * @param int $count Total events.
	 * @return array<int,array<int,array>> Pages.
	 */
	private function generatedPages( int $count ): array {
		$template = $this->fixtureEvents()[0];
		$events   = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$event                              = $template;
			$event['eventId']                   = (string) ( 9000000 + $i );
			$event['title']['eventTitleText']   = "AXS Show {$i}";
			$event['eventDateTime']             = gmdate( 'Y-m-d', time() + ( $i * DAY_IN_SECONDS ) ) . 'T20:00:00';
			$event['eventDateTimeUTC']          = gmdate( 'Y-m-d', time() + ( $i * DAY_IN_SECONDS ) ) . 'T03:00:00';
			$event['ticketing']['url']          = "https://www.axs.com/events/{$event['eventId']}/show-{$i}-tickets";
			$events[]                           = $event;
		}
		return array_chunk( $events, Axs::PAGE_SIZE );
	}

	/**
	 * Mock api.axs.com/v1/events (and the axs.com homepage for token refresh).
	 *
	 * @param array<int,array> $pages        Events per page (1-based by position).
	 * @param int              $total        meta.total (0 = count of all events).
	 * @param array<int,int>   $fail_pages   Page => HTTP status to return.
	 * @param string           $stale_token  Token the API rejects with 401 ('' = none).
	 * @param string           $fresh_token  Token embedded in the homepage.
	 */
	private function mockPages( array $pages, int $total = 0, array $fail_pages = array(), string $stale_token = '', string $fresh_token = '' ): void {
		$total = $total > 0 ? $total : array_sum( array_map( 'count', $pages ) );

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $pages, $total, $fail_pages, $stale_token, $fresh_token ) {
				$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );

				if ( 'www.axs.com' === $host ) {
					return $this->response( 403, "<script>window._cf_chl_opt={};fetch('https://api.axs.com/proxy/v2/users/country?access_token={$fresh_token}')</script>" );
				}
				if ( 'api.axs.com' !== $host ) {
					return $pre;
				}

				$this->assertFalse( $pre, 'The AI Web Fetch guard must not block the structured AXS request.' );
				$this->assertSame( '/v1/events', wp_parse_url( $url, PHP_URL_PATH ) );
				$this->assertSame( 'GET', $args['method'] );
				$this->assertSame( 'https://www.axs.com', $args['headers']['Origin'] );
				$this->assertSame( 'https://www.axs.com/', $args['headers']['Referer'] );
				$this->assertSame( 'application/json, text/plain, */*', $args['headers']['Accept'] );
				$this->assertSame( 'en-US,en;q=0.9', $args['headers']['Accept-Language'] );
				$this->assertSame( Axs::BROWSER_USER_AGENT, $args['headers']['User-Agent'] );
				$this->assertArrayNotHasKey( 'Sec-Fetch-Mode', $args['headers'] );

				$query = array();
				parse_str( (string) wp_parse_url( (string) $url, PHP_URL_QUERY ), $query );
				$this->queries[] = $query;

				if ( '' !== $stale_token && $stale_token === ( $query['access_token'] ?? '' ) ) {
					return $this->response( 401, '{"error":"invalid_grant","error_description":"The access token provided is invalid."}' );
				}

				$page = (int) ( $query['page'] ?? 1 );
				if ( isset( $fail_pages[ $page ] ) ) {
					return $this->response( $fail_pages[ $page ], '<html><script>window._cf_chl_opt={cType:"managed"}</script></html>', array( 'retry-after' => '120' ) );
				}

				return $this->response(
					200,
					(string) wp_json_encode(
						array(
							'meta'   => array(
								'total' => $total,
								'page'  => $page,
								'rows'  => (int) ( $query['rows'] ?? 10 ),
							),
							'events' => $pages[ $page - 1 ] ?? array(),
						)
					)
				);
			},
			11,
			3
		);
	}

	private function response( int $code, string $body, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'body'     => $body,
			'cookies'  => array(),
		);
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
