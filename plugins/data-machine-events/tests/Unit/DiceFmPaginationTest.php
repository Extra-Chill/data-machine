<?php
/**
 * Dice.fm pagination tests (#4107).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Steps\EventImport\Handlers\DiceFm\DiceFm;
use DataMachineEvents\Steps\EventImport\Handlers\DiceFm\DiceFmSettings;
use WP_UnitTestCase;

class DiceFmPaginationTest extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		( new ProcessedItems() )->create_table();
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
	}

	public function test_follows_next_links_filters_country_across_pages_and_selects_nearest_first(): void {
		$day    = DAY_IN_SECONDS;
		$pages  = array(
			1 => array( $this->diceEvent( 'a', 3 * $day ), $this->diceEvent( 'b', 1 * $day, 'United Kingdom' ) ),
			2 => array( $this->diceEvent( 'c', 2 * $day ), $this->diceEvent( 'd', 4 * $day ) ),
			3 => array( $this->diceEvent( 'e', 5 * $day, 'United Kingdom' ), $this->diceEvent( 'f', 6 * $day ) ),
		);
		$queries = array();
		$http    = $this->diceHttp( $pages, $queries );
		add_filter( 'pre_http_request', $http, 10, 3 );
		try {
			$all     = ( new DiceFmHttpTestDouble() )->get_fetch_data( 1, $this->config( 'dice-multi-page', 0 ), '4107' );
			$bounded = ( new DiceFmHttpTestDouble() )->get_fetch_data( 1, $this->config( 'dice-multi-page-bounded', 2 ), '4108' );
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
		}

		$this->assertSame( array( '1', '2', '3', '1', '2', '3' ), array_column( $queries, 'page[number]' ) );
		$this->assertSame( '100', $queries[0]['page[size]'] );
		$this->assertSame( array( 'c', 'a', 'd', 'f' ), $this->ids( $all ) );
		$this->assertSame( array( 'c', 'a' ), $this->ids( $bounded ) );
	}

	public function test_stops_at_page_cap_and_logs(): void {
		$queries  = array();
		$warnings = array();
		$http     = function ( $pre, $args, $url ) use ( &$queries ): array {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$queries[] = $query;
			$page      = (int) $query['page']['number'];
			return $this->diceResponse( array( $this->diceEvent( 'cap-' . $page, DAY_IN_SECONDS + $page ) ), true );
		};
		$logger   = static function ( string $level, string $message, array $context ) use ( &$warnings ): void {
			if ( 'warning' === $level && false !== strpos( $message, 'pagination cap' ) ) {
				$warnings[] = $context;
			}
		};
		add_filter( 'pre_http_request', $http, 10, 3 );
		add_action( 'datamachine_log', $logger, 10, 3 );
		try {
			$config                 = $this->config( 'dice-cap', 0 );
			$config['horizon_days'] = 0;
			$packets                = ( new DiceFmHttpTestDouble() )->get_fetch_data( 1, $config, '4109' );
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
			remove_action( 'datamachine_log', $logger, 10 );
		}

		$this->assertCount( DiceFm::MAX_PAGES, $queries );
		$this->assertCount( DiceFm::MAX_PAGES, $packets );
		$this->assertCount( 1, $warnings );
		$this->assertSame( DiceFm::MAX_PAGES, $warnings[0]['max_pages'] );
	}

	public function test_stops_at_horizon(): void {
		$day     = DAY_IN_SECONDS;
		$pages   = array(
			1 => array( $this->diceEvent( 'near', 2 * $day ), $this->diceEvent( 'mid', 20 * $day ) ),
			2 => array( $this->diceEvent( 'edge', 29 * $day ), $this->diceEvent( 'far', 45 * $day ) ),
			3 => array( $this->diceEvent( 'farther', 90 * $day ) ),
		);
		$queries = array();
		$http    = $this->diceHttp( $pages, $queries );
		add_filter( 'pre_http_request', $http, 10, 3 );
		try {
			$config                 = $this->config( 'dice-horizon', 0 );
			$config['horizon_days'] = 30;
			$packets                = ( new DiceFmHttpTestDouble() )->get_fetch_data( 1, $config, '4110' );
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
		}

		$this->assertSame( array( '1', '2' ), array_column( $queries, 'page[number]' ) );
		$this->assertSame( array( 'near', 'mid', 'edge' ), $this->ids( $packets ) );
	}

	public function test_default_max_items_bounds_fanout_and_settings_keep_it(): void {
		$method = new \ReflectionMethod( DiceFm::class, 'getDefaultMaxItems' );
		$method->setAccessible( true );
		$this->assertSame( DiceFm::DEFAULT_MAX_ITEMS, $method->invoke( new DiceFm() ) );
		$sanitized = DiceFmSettings::sanitize(
			array(
				'city'         => 'London',
				'max_items'    => '25',
				'horizon_days' => '60',
			)
		);
		$this->assertSame( 25, $sanitized['max_items'] );
		$this->assertSame( 60, $sanitized['horizon_days'] );
		$defaults = DiceFmSettings::sanitize( array( 'city' => 'London' ) );
		$this->assertSame( DiceFm::DEFAULT_MAX_ITEMS, $defaults['max_items'] );
		$this->assertSame( DiceFm::DEFAULT_HORIZON_DAYS, $defaults['horizon_days'] );
	}

	private function diceHttp( array $pages, array &$queries ): \Closure {
		$last = max( array_keys( $pages ) );
		return function ( $pre, $args, $url ) use ( $pages, $last, &$queries ): array {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$page      = (int) $query['page']['number'];
			$queries[] = array(
				'page[number]' => (string) $query['page']['number'],
				'page[size]'   => (string) $query['page']['size'],
			);
			return $this->diceResponse( $pages[ $page ] ?? array(), $page < $last );
		};
	}

	private function diceResponse( array $events, bool $has_next ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => wp_json_encode(
				array(
					'data'  => $events,
					'links' => array( 'next' => $has_next ? 'https://partners-endpoint.dice.fm/api/v2/events?page[number]=next' : null ),
				)
			),
		);
	}

	private function diceEvent( string $id, int $offset, string $country = 'United States' ): array {
		return array(
			'id'       => 'dice-' . $id,
			'name'     => 'Dice Show ' . $id,
			'date'     => gmdate( 'Y-m-d\TH:i:s\Z', time() + $offset ),
			'timezone' => 'UTC',
			'venue'    => 'Dice Venue ' . $id,
			'url'      => 'https://dice.fm/event/' . $id,
			'location' => array(
				'city'    => 'Testville',
				'country' => $country,
			),
		);
	}

	private function ids( array $packets ): array {
		return array_map(
			static fn( $packet ): string => substr( (string) $packet->addTo( array() )[0]['metadata']['original_title'], strlen( 'Dice Show ' ) ),
			$packets
		);
	}

	private function config( string $flow_step_id, int $max_items ): array {
		return array(
			'pipeline_id'  => 1,
			'flow_id'      => abs( crc32( $flow_step_id ) ),
			'flow_step_id' => $flow_step_id,
			'city'         => 'Testville',
			'country'      => 'United States',
			'max_items'    => $max_items,
		);
	}
}

/** Use real HTTP pagination with only credentials stubbed. */
class DiceFmHttpTestDouble extends DiceFm {

	protected function getAuthProvider( string $provider_key ): ?object {
		return new class() {
			public function get_account(): array {
				return array( 'api_key' => 'test-key' );
			}
		};
	}
}
