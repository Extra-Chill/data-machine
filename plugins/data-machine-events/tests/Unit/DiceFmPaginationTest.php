<?php
/**
 * Dice.fm pagination tests (#4107).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachineEvents\Steps\EventImport\Handlers\DiceFm\DiceFm;
use DataMachineEvents\Steps\EventImport\Handlers\DiceFm\DiceFmSettings;
use WP_UnitTestCase;

class DiceFmPaginationTest extends WP_UnitTestCase {

	/** @var array<int, array> Query args for each mocked request. */
	private array $queries = array();

	/** @var array<int, array> Logged warnings/info messages. */
	private array $logs = array();

	public function setUp(): void {
		parent::setUp();
		( new ProcessedItems() )->create_table();
		$this->queries = array();
		$this->logs    = array();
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

	public function test_follows_links_next_across_all_pages(): void {
		$this->mockDice( 3, 2 );

		$packets = $this->fetch( array( 'max_items' => 0 ) );

		$this->assertCount( 6, $packets );
		$this->assertSame( array( '1', '2', '3' ), array_column( $this->queries, 'page[number]' ) );
		foreach ( $this->queries as $query ) {
			$this->assertSame( (string) DiceFm::PAGE_SIZE, $query['page[size]'] );
			$this->assertSame( 'London', $query['filter']['cities'][0] ?? '' );
		}
		$this->assertEmpty( $this->logsMatching( 'pagination cap' ) );
	}

	public function test_page_cap_stops_and_logs_fetch_stage_warning(): void {
		$this->mockDice( DiceFm::MAX_PAGES + 5, 1 );

		$packets = $this->fetch( array( 'max_items' => 0 ) );

		$this->assertCount( DiceFm::MAX_PAGES, $this->queries );
		$this->assertCount( DiceFm::MAX_PAGES, $packets );
		$warnings = $this->logsMatching( 'pagination cap' );
		$this->assertCount( 1, $warnings );
		$this->assertSame( 'warning', $warnings[0]['level'] );
		$this->assertSame( DiceFm::MAX_PAGES, $warnings[0]['context']['max_pages'] );
	}

	public function test_horizon_stops_paging_once_results_pass_it(): void {
		// 10 pages, one event per page, each a week further out.
		$this->mockDice( 10, 1, 7 );

		$packets = $this->fetch(
			array(
				'max_items'    => 0,
				'horizon_days' => 20,
			)
		);

		// Events at +1d, +8d, +15d are inside; +22d stops pagination on page 4.
		$this->assertCount( 3, $packets );
		$this->assertCount( 4, $this->queries );
		$this->assertCount( 1, $this->logsMatching( 'configured horizon' ) );
		$this->assertEmpty( $this->logsMatching( 'pagination cap' ) );
	}

	public function test_country_filter_applies_across_pages(): void {
		$this->mockDice(
			3,
			2,
			1,
			static fn( int $page, int $index ): string => 1 === $index ? 'United States' : 'United Kingdom'
		);

		$packets = $this->fetch( array( 'max_items' => 0 ) );

		$this->assertCount( 3, $packets );
		$this->assertCount( 3, $this->queries );
		foreach ( $packets as $packet ) {
			$body = json_decode( $packet->addTo( array() )[0]['data']['body'], true );
			$this->assertSame( 'United Kingdom', $body['venue_metadata']['venueCountry'] );
		}
	}

	public function test_max_items_selects_nearest_dates_first(): void {
		// Pages return far-out events first to prove the handler sorts itself.
		$this->mockDice( 3, 2, -1 );

		$packets = $this->fetch( array( 'max_items' => 2 ) );

		$this->assertCount( 2, $packets );
		$this->assertCount( 3, $this->queries );
		$titles = array_map(
			static fn( $packet ): string => $packet->addTo( array() )[0]['metadata']['original_title'],
			$packets
		);
		$this->assertSame( array( 'Dice Show p3-2', 'Dice Show p3-1' ), $titles );
	}

	public function test_default_max_items_bounds_first_backfill(): void {
		$this->assertSame( DiceFm::DEFAULT_MAX_ITEMS, DiceFmSettings::get_defaults()['max_items'] );
		$this->assertSame( 25, DiceFmSettings::sanitize( array( 'max_items' => '25' ) )['max_items'] );
		$this->assertSame( 30, DiceFmSettings::sanitize( array( 'horizon_days' => '30' ) )['horizon_days'] );

		$this->mockDice( 2, DiceFm::PAGE_SIZE );
		$this->assertCount( DiceFm::DEFAULT_MAX_ITEMS, $this->fetch( array() ) );
	}

	public function test_failed_later_page_keeps_earlier_pages(): void {
		$this->mockDice( 3, 2, 1, null, 2 );

		$packets = $this->fetch( array( 'max_items' => 0 ) );

		$this->assertCount( 2, $packets );
		$this->assertCount( 2, $this->queries );
	}

	private function fetch( array $overrides ): array {
		$step = 'dice-pages-' . uniqid();
		return ( new DiceFmHttpTestDouble() )->get_fetch_data(
			1,
			array_merge(
				array(
					'pipeline_id'  => 1,
					'flow_id'      => abs( crc32( $step ) ),
					'flow_step_id' => $step,
					'city'         => 'London',
					'country'      => 'United Kingdom',
				),
				$overrides
			),
			(string) wp_rand( 10000, 99999 )
		);
	}

	/**
	 * Mock the Dice partner API.
	 *
	 * @param int           $pages     Total pages the API reports.
	 * @param int           $per_page  Events per page.
	 * @param int           $step_days Days between consecutive events (negative = descending).
	 * @param callable|null $country   Country resolver (page, index) => string.
	 * @param int           $fail_page Page that returns HTTP 500 (0 = none).
	 */
	private function mockDice( int $pages, int $per_page, int $step_days = 1, ?callable $country = null, int $fail_page = 0 ): void {
		$run = uniqid();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $pages, $per_page, $step_days, $country, $fail_page, $run ) {
				if ( false === strpos( (string) $url, 'partners-endpoint.dice.fm' ) ) {
					return $pre;
				}
				$query = array();
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$flat                    = array();
				$flat['page[size]']      = (string) ( $query['page']['size'] ?? '' );
				$flat['page[number]']    = (string) ( $query['page']['number'] ?? '' );
				$flat['filter']          = $query['filter'] ?? array();
				$this->queries[]         = $flat;
				$page                    = (int) $flat['page[number]'];

				if ( $page === $fail_page ) {
					return array(
						'headers'  => array(),
						'response' => array(
							'code'    => 500,
							'message' => 'Server Error',
						),
						'body'     => '{}',
					);
				}

				$events = array();
				for ( $i = 1; $i <= $per_page && $page <= $pages; $i++ ) {
					$ordinal  = ( ( $page - 1 ) * $per_page ) + $i;
					$offset   = $step_days >= 0 ? 1 + ( ( $ordinal - 1 ) * $step_days ) : 1 + ( ( $pages * $per_page ) - $ordinal );
					$events[] = array(
						'id'       => "dice-{$run}-{$page}-{$i}",
						'name'     => "Dice Show p{$page}-{$i}",
						'date'     => gmdate( 'Y-m-d\TH:i:s\Z', time() + ( $offset * DAY_IN_SECONDS ) ),
						'timezone' => 'Europe/London',
						'venue'    => 'Dice Test Venue',
						'url'      => "https://dice.fm/event/{$run}-{$page}-{$i}",
						'location' => array(
							'city'    => 'London',
							'country' => $country ? $country( $page, $i ) : 'United Kingdom',
						),
					);
				}

				$links = array( 'self' => $url );
				if ( $page < $pages ) {
					$links['next'] = add_query_arg( 'page[number]', $page + 1, 'https://partners-endpoint.dice.fm/api/v2/events' );
				}

				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'body'     => wp_json_encode(
						array(
							'data'  => $events,
							'links' => $links,
						)
					),
				);
			},
			10,
			3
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

/** Real HTTP pagination with only credentials stubbed. */
class DiceFmHttpTestDouble extends DiceFm {

	protected function getAuthProvider( string $provider_key ): ?object {
		return new class() {
			public function get_account(): array {
				return array( 'api_key' => 'test-key' );
			}
		};
	}
}
