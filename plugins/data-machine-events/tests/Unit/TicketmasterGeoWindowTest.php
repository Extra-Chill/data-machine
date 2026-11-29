<?php
/**
 * Ticketmaster geo-mode date windowing tests (#4108).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\BatchItems\BatchItems;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\Database\TrackedItems\TrackedItems;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster\Ticketmaster;
use WP_UnitTestCase;

class TicketmasterGeoWindowTest extends WP_UnitTestCase {

	private \Closure $tracked_completion_filter;

	/** @var array<int, array> Query args for each mocked request. */
	private array $queries = array();

	/** @var array<int, array> Captured logs. */
	private array $logs = array();

	/** @var array<int, array{ts:int, event:array}> Mock inventory, date ascending. */
	private array $inventory = array();

	public function setUp(): void {
		parent::setUp();
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		Agents::create_table();
		BatchItems::create_table();
		Flows::create_table();
		Jobs::create_table();
		Pipelines::create_table();
		( new ProcessedItems() )->create_table();
		( new TrackedItems() )->create_table();
		$this->tracked_completion_filter = static fn( array $handlers ): array => TrackedItems::registerClaimCompletionHandler( $handlers );
		add_filter( 'datamachine_item_claim_completion_handlers', $this->tracked_completion_filter );
		set_transient( 'data_machine_events_ticketmaster_classifications', array( 'music' => 'Music' ) );
		add_filter( 'pre_http_request', array( $this, 'mockDiscovery' ), 10, 3 );
		add_action( 'datamachine_log', array( $this, 'captureLog' ), 10, 3 );
		$this->queries   = array();
		$this->logs      = array();
		$this->inventory = array();
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'mockDiscovery' ), 10 );
		remove_action( 'datamachine_log', array( $this, 'captureLog' ), 10 );
		remove_filter( 'datamachine_item_claim_completion_handlers', $this->tracked_completion_filter );
		delete_transient( 'data_machine_events_ticketmaster_classifications' );
		parent::tearDown();
	}

	public function test_under_cap_geo_query_is_unchanged(): void {
		$this->seedInventory( 60, 30 );

		$packets = $this->fetch( 'geo-under-cap' );

		$this->assertCount( 60, $packets );
		$this->assertCount( 2, $this->queries );
		foreach ( $this->queries as $query ) {
			$this->assertSame( '50', $query['size'] );
			$this->assertArrayNotHasKey( 'endDateTime', $query );
			$this->assertArrayHasKey( 'geoPoint', $query );
		}
		$this->assertEmpty( $this->logsMatching( 'date windows' ) );
	}

	public function test_over_cap_geo_query_is_split_into_date_windows_and_reaches_every_event(): void {
		// 1,200 events, 30 per day: more than the 1,000 deep-paging reach.
		$this->seedInventory( 1200, 30 );

		$packets = $this->fetch( 'geo-over-cap' );

		$this->assertCount( Ticketmaster::DEFAULT_MAX_ITEMS, $packets );
		$this->assertCount( 1, $this->logsMatching( 'splitting into date windows', 'info' ) );
		$this->assertEmpty( $this->logsMatching( 'pagination cap', 'warning' ) );

		$summary = $this->logsMatching( 'fan-out summary' );
		$this->assertCount( 1, $summary );
		$this->assertSame( 1200, $summary[0]['context']['eligible_before_bound'] );
		$this->assertSame( 0, $summary[0]['context']['repeated_source_ids'] );

		// Nearest dates are selected first.
		$this->assertSame( $this->inventory[0]['event']['id'], $packets[0]->addTo( array() )[0]['metadata']['source_item_id'] );

		$page_queries = array_values( array_filter( $this->queries, static fn( array $q ): bool => '50' === $q['size'] ) );
		$windowed     = array_values( array_filter( $page_queries, static fn( array $q ): bool => isset( $q['endDateTime'] ) ) );
		$this->assertNotEmpty( $windowed );
		foreach ( $this->queries as $query ) {
			$this->assertArrayHasKey( 'geoPoint', $query );
			$this->assertSame( 'date,asc', $query['sort'] );
		}
	}

	public function test_window_still_over_cap_at_one_day_logs_truncation(): void {
		// Every event lands on the same instant, so no window can split it.
		$this->seedInventory( 1010, 1010, 3 );

		$packets = $this->fetch( 'geo-dense-day' );

		$this->assertCount( Ticketmaster::DEFAULT_MAX_ITEMS, $packets );
		$warnings = $this->logsMatching( 'pagination cap', 'warning' );
		$this->assertCount( 1, $warnings );
		$this->assertNotSame( '', $warnings[0]['context']['end_date_time'] );
		$this->assertSame( 1010, $warnings[0]['context']['total_elements'] );
		$summary = $this->logsMatching( 'fan-out summary' );
		$this->assertSame( 1000, $summary[0]['context']['eligible_before_bound'] );
	}

	public function captureLog( string $level, string $message, array $context = array() ): void {
		$this->logs[] = array(
			'level'   => $level,
			'message' => $message,
			'context' => $context,
		);
	}

	public function mockDiscovery( $pre, $args, $url ) {
		if ( false === strpos( (string) $url, 'events.json' ) ) {
			return $pre;
		}
		$query = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->queries[] = $query;

		$start   = isset( $query['startDateTime'] ) ? strtotime( $query['startDateTime'] ) : 0;
		$end     = isset( $query['endDateTime'] ) ? strtotime( $query['endDateTime'] ) : PHP_INT_MAX;
		$matches = array_values(
			array_filter(
				$this->inventory,
				static fn( array $row ): bool => $row['ts'] >= $start && $row['ts'] <= $end
			)
		);
		$size    = max( 1, (int) $query['size'] );
		$page    = (int) $query['page'];
		$events  = array_column( array_slice( $matches, $page * $size, $size ), 'event' );

		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => wp_json_encode(
				array(
					'_embedded' => array( 'events' => $events ),
					'page'      => array(
						'number'        => $page,
						'size'          => $size,
						'totalPages'    => (int) ceil( count( $matches ) / $size ),
						'totalElements' => count( $matches ),
					),
				)
			),
		);
	}

	private function fetch( string $step ): array {
		return ( new TicketmasterWindowHttpTestDouble() )->get_fetch_data(
			1,
			array(
				'pipeline_id'         => 1,
				'flow_id'             => abs( crc32( $step ) ),
				'flow_step_id'        => $step . '-' . uniqid(),
				'classification_type' => 'music',
				'location'            => '51.5074,-0.1278',
				'radius'              => '15',
				'max_items'           => Ticketmaster::DEFAULT_MAX_ITEMS,
			),
			(string) wp_rand( 10000, 99999 )
		);
	}

	/**
	 * Seed the mock Discovery inventory.
	 *
	 * @param int $count      Number of events.
	 * @param int $per_day    Events per calendar day.
	 * @param int $first_day  Day offset of the first event.
	 */
	private function seedInventory( int $count, int $per_day, int $first_day = 0 ): void {
		$prefix = uniqid();
		$base   = time() + ( 2 * HOUR_IN_SECONDS ) + ( $first_day * DAY_IN_SECONDS );
		for ( $i = 0; $i < $count; $i++ ) {
			$ts                = $base + ( intdiv( $i, $per_day ) * DAY_IN_SECONDS );
			$this->inventory[] = array(
				'ts'    => $ts,
				'event' => array(
					'id'        => "TMW-{$prefix}-{$i}",
					'name'      => "Window Concert {$i}",
					'url'       => "https://www.ticketmaster.com/event/TMW-{$prefix}-{$i}",
					'dates'     => array(
						'status' => array( 'code' => 'onsale' ),
						'start'  => array(
							'localDate' => gmdate( 'Y-m-d', $ts ),
							'localTime' => gmdate( 'H:i:s', $ts ),
							'dateTime'  => gmdate( 'Y-m-d\TH:i:s\Z', $ts ),
						),
					),
					'_embedded' => array(
						'venues' => array(
							array(
								'name'     => 'Window Hall',
								'timezone' => 'UTC',
								'address'  => array( 'line1' => '1 Window Way' ),
								'city'     => array( 'name' => 'London' ),
								'country'  => array( 'countryCode' => 'GB' ),
							),
						),
					),
				),
			);
		}
	}

	private function logsMatching( string $needle, string $level = '' ): array {
		return array_values(
			array_filter(
				$this->logs,
				static fn( array $log ): bool => false !== stripos( $log['message'], $needle ) && ( '' === $level || $level === $log['level'] )
			)
		);
	}
}

/** Real HTTP pagination with only credentials stubbed. */
class TicketmasterWindowHttpTestDouble extends Ticketmaster {

	protected function getAuthProvider( string $provider_key ): ?object {
		return new class() {
			public function get_account(): array {
				return array( 'api_key' => 'test-key' );
			}
		};
	}
}
