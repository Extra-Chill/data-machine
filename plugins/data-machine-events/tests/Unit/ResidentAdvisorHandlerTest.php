<?php
/**
 * Resident Advisor GraphQL handler tests (#3833).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Steps\EventImport\Handlers\DiceFm\DiceFm;
use DataMachineEvents\Steps\EventImport\Handlers\ResidentAdvisor\ResidentAdvisor;
use DataMachineEvents\Steps\EventImport\Handlers\ResidentAdvisor\ResidentAdvisorSettings;
use DataMachineEvents\Utilities\EventIdentifierGenerator;
use DataMachineEvents\Utilities\EventSourceIdentity;
use WP_UnitTestCase;

class ResidentAdvisorHandlerTest extends WP_UnitTestCase {

	/** @var array<int,array> Decoded GraphQL request bodies. */
	private array $requests = array();

	/** @var array<int,array> Captured log entries. */
	private array $logs = array();

	public function setUp(): void {
		parent::setUp();
		( new ProcessedItems() )->create_table();
		$this->requests = array();
		$this->logs     = array();
		add_action( 'datamachine_log', array( $this, 'captureLog' ), 10, 3 );
	}

	public function tearDown(): void {
		remove_action( 'datamachine_log', array( $this, 'captureLog' ), 10 );
		remove_all_filters( 'pre_http_request' );
		parent::tearDown();
	}

	public function captureLog( string $level, string $message, array $context = array() ): void {
		$this->logs[] = array(
			'level'   => $level,
			'message' => $message,
			'context' => $context,
		);
	}

	public function test_registers_without_credentials(): void {
		$this->assertFalse( ResidentAdvisorSettings::requires_authentication() );
		$this->assertSame( ResidentAdvisor::DEFAULT_MAX_ITEMS, ResidentAdvisorSettings::get_defaults()['max_items'] );
		$clean = ResidentAdvisorSettings::sanitize(
			array(
				'area'         => '13',
				'country'      => 'uk',
				'horizon_days' => '0',
			)
		);
		$this->assertSame( 'UK', $clean['country'] );
		$this->assertSame( ResidentAdvisor::DEFAULT_HORIZON_DAYS, $clean['horizon_days'] );
	}

	public function test_paginates_by_total_results_inside_date_window(): void {
		$this->mockListings( fn( int $page ) => $this->page( $page, 2, 3 ) );

		$handler = new ResidentAdvisorTestDouble();
		$packets = $this->fetch( $handler, array( 'horizon_days' => 30 ) );

		$this->assertCount( 6, $packets );
		$this->assertSame( array( 1, 2, 3 ), array_column( array_column( $this->requests, 'variables' ), 'page' ) );
		$vars = $this->requests[0]['variables'];
		$this->assertSame( ResidentAdvisor::PAGE_SIZE, $vars['pageSize'] );
		$this->assertSame( 13, $vars['filters']['areas']['eq'] );
		$this->assertSame( gmdate( 'Y-m-d' ) . 'T00:00:00.000Z', $vars['filters']['listingDate']['gte'] );
		$this->assertSame( gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ) . 'T23:59:59.999Z', $vars['filters']['listingDate']['lte'] );
		// Polite pacing: one pause between each pair of requests.
		$this->assertSame( array( 1, 1 ), $handler->pauses );
	}

	public function test_page_cap_stops_and_warns(): void {
		$this->mockListings( fn( int $page ) => $this->page( $page, 1, ResidentAdvisor::MAX_PAGES + 5 ) );

		$packets = $this->fetch( new ResidentAdvisorTestDouble(), array( 'max_items' => 0 ) );

		$this->assertCount( ResidentAdvisor::MAX_PAGES, $this->requests );
		$this->assertCount( ResidentAdvisor::MAX_PAGES, $packets );
		$this->assertCount( 1, $this->logsMatching( 'pagination cap' ) );
	}

	public function test_multi_day_listings_collapse_to_one_event(): void {
		// The same RA event is listed on page 1 and page 2 (two listing dates).
		$this->mockListings(
			function ( int $page ): array {
				$data = $this->page( $page, 2, 2 );
				if ( 2 === $page ) {
					$data['eventListings']['data'][1]['event'] = $this->page( 1, 2, 2 )['eventListings']['data'][0]['event'];
				}
				return $data;
			}
		);

		$packets = $this->fetch( new ResidentAdvisorTestDouble(), array( 'max_items' => 0 ) );

		$this->assertCount( 3, $packets );
		$ids = array_map( static fn( $p ) => $p->addTo( array() )[0]['metadata']['item_identifier'], $packets );
		$this->assertCount( 3, array_unique( $ids ) );
	}

	public function test_processed_items_are_not_refetched_on_rerun(): void {
		$this->mockListings( fn( int $page ) => $this->page( $page, 3, 1 ) );
		$step = 'ra-rerun-' . uniqid();

		$first = $this->fetch( new ResidentAdvisorTestDouble(), array( 'flow_step_id' => $step ), 8001 );
		$this->assertCount( 3, $first );
		// The first run's fetch claims expire with its job; only completion marks processed.
		( new ProcessedItems() )->release_claims_for_job( 8001 );

		$done = $first[0]->addTo( array() )[0]['metadata']['item_identifier'];
		( new ProcessedItems() )->add_processed_item( $step, ResidentAdvisor::SLUG, $done, 9001 );

		$second = $this->fetch( new ResidentAdvisorTestDouble(), array( 'flow_step_id' => $step ) );
		$this->assertCount( 2, $second );
		foreach ( $second as $packet ) {
			$this->assertNotSame( $done, $packet->addTo( array() )[0]['metadata']['item_identifier'] );
		}
	}

	public function test_updated_event_keeps_provider_identity(): void {
		$handler = new ResidentAdvisor();
		$context = ExecutionContext::fromFlow( 3833, 3833, 'ra-update-test', null, ResidentAdvisor::SLUG );
		$raw     = $this->fixtureEvents()[0];

		$first        = EventSourceIdentity::resolve( $handler->convertEvent( $raw ), $context );
		$raw['title'] = 'Bijou (Extended Set)';
		$raw['cost']  = '25';
		$updated      = $handler->convertEvent( $raw );
		$second       = EventSourceIdentity::resolve( $updated, $context );

		$this->assertSame( '2527846', $updated['source_item_id'] );
		$this->assertSame( $first['item_identifier'], $second['item_identifier'] );
		$this->assertNotSame( $first['event_identifier'], $second['event_identifier'] );
		$this->assertSame( '25', $updated['price'] );
	}

	public function test_maps_fixture_with_timezone_geography_and_source_url(): void {
		$handler = new ResidentAdvisor();
		$events  = $this->fixtureEvents();

		$bijou = $handler->convertEvent( $events[0] );
		$this->assertSame( 'Bijou', $bijou['title'] );
		$this->assertSame( '2026-12-04', $bijou['startDate'] );
		$this->assertSame( '22:00', $bijou['startTime'] );
		$this->assertSame( '2026-12-05', $bijou['endDate'] );
		$this->assertSame( '04:00', $bijou['endTime'] );
		$this->assertSame( 'America/New_York', $bijou['venueTimezone'] );
		$this->assertSame( 'SILO', $bijou['venue'] );
		$this->assertSame( 'New York City', $bijou['venueCity'] );
		$this->assertSame( 'United States', $bijou['venueCountry'] );
		$this->assertSame( 'https://ra.co/events/2527846', $bijou['source_url'] );
		$this->assertSame( 'https://ra.co/events/2527846', $bijou['ticketUrl'] );
		$this->assertSame( array( 'Sangarang', 'Soluna' ), $bijou['performers'] );
		// RA's rounded 41,-74 point is dropped rather than trusted.
		$this->assertSame( '', $bijou['venueCoordinates'] );

		$precise                      = $events[0];
		$precise['venue']['location'] = array(
			'latitude'  => 51.538797,
			'longitude' => -0.143128,
		);
		$this->assertSame( '51.538797,-0.143128', $handler->convertEvent( $precise )['venueCoordinates'] );
	}

	public function test_cancelled_title_prefix_maps_to_event_status(): void {
		$this->assertSame( array( 'Night Shift', 'EventCancelled' ), ResidentAdvisor::splitStatusPrefix( 'CANCELLED: Night Shift' ) );
		$this->assertSame( array( 'Night Shift', 'EventPostponed' ), ResidentAdvisor::splitStatusPrefix( '[POSTPONED] Night Shift' ) );
		$this->assertSame( array( 'Cancelled Plans Club', '' ), ResidentAdvisor::splitStatusPrefix( 'Cancelled Plans Club' ) );

		$handler      = new ResidentAdvisor();
		$raw          = $this->fixtureEvents()[0];
		$original     = $handler->convertEvent( $raw );
		$raw['title'] = 'CANCELLED - Bijou';
		$cancelled    = $handler->convertEvent( $raw );

		$this->assertSame( 'Bijou', $cancelled['title'] );
		$this->assertSame( 'EventCancelled', $cancelled['eventStatus'] );
		$this->assertSame(
			EventIdentifierGenerator::generate( $original['title'], $original['startDate'], $original['venue'], $original['startTime'], $original['venueTimezone'] ),
			EventIdentifierGenerator::generate( $cancelled['title'], $cancelled['startDate'], $cancelled['venue'], $cancelled['startTime'], $cancelled['venueTimezone'] )
		);
	}

	public function test_cross_source_duplicate_shares_content_identity_with_dice(): void {
		$ra      = ( new ResidentAdvisor() )->convertEvent( $this->fixtureEvents()[0] );
		$dice    = new DiceFm();
		$convert = new \ReflectionMethod( $dice, 'convert_dice_fm_event' );
		$dice_ev = $convert->invoke(
			$dice,
			array(
				'id'       => 'dice-bijou',
				'name'     => 'Bijou',
				'date'     => '2026-12-05T03:00:00Z',
				'timezone' => 'America/New_York',
				'venue'    => 'SILO',
			)
		);

		$this->assertSame( $ra['startTime'], $dice_ev['startTime'] );
		$this->assertSame(
			EventIdentifierGenerator::generate( $ra['title'], $ra['startDate'], $ra['venue'], $ra['startTime'], $ra['venueTimezone'] ),
			EventIdentifierGenerator::generate( $dice_ev['title'], $dice_ev['startDate'], $dice_ev['venue'], $dice_ev['startTime'], $dice_ev['venueTimezone'] )
		);
	}

	public function test_rate_limit_backs_off_with_retry_after_then_recovers(): void {
		$calls = 0;
		$this->mockListings(
			function ( int $page ) use ( &$calls ) {
				++$calls;
				return $calls <= 2 ? array( 429, array( 'retry-after' => '7' ) ) : $this->page( $page, 2, 1 );
			}
		);

		$handler = new ResidentAdvisorTestDouble();
		$packets = $this->fetch( $handler );

		$this->assertCount( 2, $packets );
		$this->assertCount( 3, $this->requests );
		$this->assertSame( array( 7, 1, 7, 1 ), $handler->pauses );
		$this->assertNull( $handler->getLastBlock() );
	}

	public function test_persistent_rate_limit_stops_and_reports_block(): void {
		$this->mockListings( static fn() => array( 429, array() ) );

		$handler = new ResidentAdvisorTestDouble();
		$result  = $this->fetch( $handler );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'resident_advisor_blocked', $result->get_error_code() );
		$this->assertStringContainsString( 'HTTP 429', $result->get_error_message() );
		$this->assertCount( 1 + ResidentAdvisor::RATE_LIMIT_MAX_RETRIES, $this->requests );
		$this->assertSame( 'rate_limited', $handler->getLastBlock()['reason'] );
	}

	public function test_datadome_403_stops_immediately(): void {
		$this->mockListings( static fn() => array( 403, array( 'x-datadome' => 'protected' ), "<html><script>var dd={'rt':'i'}</script></html>" ) );

		$handler = new ResidentAdvisorTestDouble();
		$result  = $this->fetch( $handler );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'HTTP 403', $result->get_error_message() );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'datadome_challenge', $handler->getLastBlock()['reason'] );
		$this->assertCount( 1, $this->logsMatching( 'blocked by source' ) );
	}

	public function test_block_on_later_page_keeps_earlier_pages(): void {
		$this->mockListings( fn( int $page ) => 2 === $page ? array( 403, array() ) : $this->page( $page, 2, 3 ) );

		$handler = new ResidentAdvisorTestDouble();
		$packets = $this->fetch( $handler, array( 'max_items' => 0 ) );

		$this->assertCount( 2, $packets );
		$this->assertCount( 2, $this->requests );
		$this->assertSame( 'http_403', $handler->getLastBlock()['reason'] );
	}

	public function test_area_name_resolves_through_area_search(): void {
		$this->mockListings(
			fn( int $page ) => $this->page( $page, 1, 1 ),
			array(
				array(
					'id'      => '605',
					'name'    => 'New York State',
					'urlName' => 'newyorkstate',
					'country' => array( 'urlCode' => 'US' ),
				),
				array(
					'id'      => '8',
					'name'    => 'New York City',
					'urlName' => 'newyorkcity',
					'country' => array( 'urlCode' => 'US' ),
				),
			)
		);

		delete_transient( 'dme_ra_area_' . md5( 'new york city|US' ) );

		$packets = $this->fetch(
			new ResidentAdvisorTestDouble(),
			array(
				'area'    => 'New York City',
				'country' => 'us',
			)
		);

		$this->assertCount( 1, $packets );
		$this->assertSame( 'New York City', $this->requests[0]['variables']['searchTerm'] );
		// Exact name match wins over the first search hit.
		$this->assertSame( 8, $this->requests[1]['variables']['filters']['areas']['eq'] );
		$this->assertSame( '8', get_transient( 'dme_ra_area_' . md5( 'new york city|US' ) ) );
	}

	/**
	 * Run the handler through the real FetchHandler pipeline.
	 */
	private function fetch( ResidentAdvisor $handler, array $overrides = array(), int $job_id = 0 ) {
		$step = $overrides['flow_step_id'] ?? 'ra-' . uniqid();
		return $handler->get_fetch_data(
			1,
			array_merge(
				array(
					'pipeline_id'  => 1,
					'flow_id'      => abs( crc32( $step ) ),
					'flow_step_id' => $step,
					'area'         => '13',
					'max_items'    => 0,
				),
				$overrides
			),
			(string) ( $job_id > 0 ? $job_id : wp_rand( 10000, 99999 ) )
		);
	}

	/**
	 * Build one synthetic listings page.
	 *
	 * @param int $page     Page number.
	 * @param int $per_page Events on this page.
	 * @param int $pages    Total pages reported through totalResults.
	 */
	private function page( int $page, int $per_page, int $pages ): array {
		$rows = array();
		for ( $i = 1; $i <= $per_page; $i++ ) {
			$day    = gmdate( 'Y-m-d', time() + ( ( $page * 10 + $i ) * DAY_IN_SECONDS ) );
			$id     = 1000000 + ( $page * 100 ) + $i;
			$rows[] = array(
				'id'          => '1' . $id,
				'listingDate' => $day . 'T00:00:00.000',
				'event'       => array(
					'id'         => (string) $id,
					'title'      => "RA Night p{$page}-{$i}",
					'date'       => $day . 'T00:00:00.000',
					'startTime'  => $day . 'T22:00:00.000',
					'endTime'    => '',
					'cost'       => '£10',
					'content'    => 'Techno all night.',
					'contentUrl' => "/events/{$id}",
					'artists'    => array( array( 'name' => 'DJ Test' ) ),
					'venue'      => array(
						'id'      => '1502',
						'name'    => 'Test Club',
						'address' => '1 Test St, London',
						'area'    => array(
							'id'           => '13',
							'name'         => 'London',
							'ianaTimeZone' => 'Europe/London',
							'country'      => array(
								'name'    => 'United Kingdom',
								'urlCode' => 'UK',
							),
						),
					),
				),
			);
		}

		return array(
			'eventListings' => array(
				'data'         => $rows,
				'totalResults' => $pages * ResidentAdvisor::PAGE_SIZE,
			),
		);
	}

	/**
	 * Mock ra.co/graphql. The responder returns a `data` array, or
	 * [status, headers, body] for an error response.
	 */
	private function mockListings( callable $responder, array $areas = array() ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $responder, $areas ) {
				if ( ResidentAdvisor::GRAPHQL_URL !== $url ) {
					return $pre;
				}
				$body             = json_decode( (string) $args['body'], true );
				$this->requests[] = $body;

				if ( str_contains( $body['query'], 'areas(' ) ) {
					$data = array( 'areas' => $areas );
				} else {
					$data = $responder( (int) ( $body['variables']['page'] ?? 1 ) );
				}

				if ( isset( $data[0] ) && is_int( $data[0] ) ) {
					return array(
						'headers'  => $data[1],
						'response' => array(
							'code'    => $data[0],
							'message' => 'Blocked',
						),
						'body'     => $data[2] ?? '',
					);
				}

				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'body'     => wp_json_encode( array( 'data' => $data ) ),
				);
			},
			10,
			3
		);
	}

	private function fixtureEvents(): array {
		$json = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/Fixtures/resident-advisor/listings-newyorkcity.json' ), true );
		return array_column( $json['data']['eventListings']['data'], 'event' );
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

/** Real HTTP flow; only the polite sleep is recorded instead of slept. */
class ResidentAdvisorTestDouble extends ResidentAdvisor {

	/** @var int[] */
	public array $pauses = array();

	protected function pause( int $seconds ): void {
		$this->pauses[] = $seconds;
	}
}
