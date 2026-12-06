<?php
/**
 * Calendar empty-state fallbacks: scope ladder, consumer filter, analytics fields (#4307).
 *
 * @package DataMachineEvents\Tests\Integration
 */

namespace DataMachineEvents\Tests\Integration;

use DataMachineEvents\Abilities\CalendarAbilities;
use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
use DataMachineEvents\Blocks\Calendar\Query\EmptyStateFallback;
use DataMachineEvents\Blocks\Calendar\Query\ScopeResolver;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;
use WP_REST_Request;
use WP_UnitTestCase;

class CalendarEmptyFallbackTest extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		CalendarCache::invalidate();
	}

	public function tearDown(): void {
		remove_all_filters( 'data_machine_events_calendar_empty_fallback' );
		parent::tearDown();
	}

	/**
	 * Fake ability runner keyed by scope, recording every call.
	 *
	 * @param array<string,int> $counts Scope => total_event_count.
	 * @param array             $calls  Receives each call's args.
	 */
	private function runner( array $counts, array &$calls ): callable {
		return static function ( array $args ) use ( $counts, &$calls ): array {
			$calls[] = $args;
			return array(
				'total_event_count' => $counts[ $args['scope'] ] ?? 0,
				'html'              => array( 'events' => '<div class="data-machine-date-group">' . $args['scope'] . '</div>' ),
			);
		};
	}

	private function requested_args( array $overrides = array() ): array {
		return array_merge(
			array(
				'paged'            => 3,
				'past'             => false,
				'event_search'     => 'jam',
				'date_start'       => '',
				'date_end'         => '',
				'scope'            => 'tonight',
				'tax_filter'       => array( 'venue' => array( 42 ) ),
				'archive_taxonomy' => 'location',
				'archive_term_id'  => 12,
				'geo_lat'          => '32.78',
				'geo_lng'          => '-79.93',
				'geo_radius'       => 25,
				'geo_radius_unit'  => 'mi',
				'month'            => '',
				'scope_token'      => 'signed-token',
				'progressive'      => true,
			),
			$overrides
		);
	}

	public function test_ladder_skips_empty_windows_and_holds_other_constraints(): void {
		$calls    = array();
		$fallback = EmptyStateFallback::resolve(
			$this->requested_args(),
			0,
			$this->runner( array( 'next-30-days' => 5 ), $calls )
		);

		$this->assertTrue( $fallback['shown'] );
		$this->assertSame( 5, $fallback['count'] );
		$this->assertSame( 'tonight', $fallback['requested_scope'] );
		$this->assertSame( 'next-30-days', $fallback['scope'] );
		$this->assertSame( array( 'this-weekend', 'next-30-days' ), array_column( $calls, 'scope' ) );
		foreach ( $calls as $args ) {
			$this->assertSame( 1, $args['paged'] );
			$this->assertFalse( $args['progressive'] );
			$this->assertSame( 'jam', $args['event_search'] );
			$this->assertSame( array( 'venue' => array( 42 ) ), $args['tax_filter'] );
			$this->assertSame( 'location', $args['archive_taxonomy'] );
			$this->assertSame( 12, $args['archive_term_id'] );
			$this->assertSame( '32.78', $args['geo_lat'] );
			$this->assertSame( 'signed-token', $args['scope_token'] );
		}
	}

	public function test_ladder_stops_at_the_first_non_empty_window(): void {
		$calls    = array();
		$fallback = EmptyStateFallback::resolve(
			$this->requested_args( array( 'scope' => 'today' ) ),
			0,
			$this->runner(
				array(
					'this-weekend' => 2,
					'next-30-days' => 9,
				),
				$calls
			)
		);

		$this->assertSame( 'this-weekend', $fallback['scope'] );
		$this->assertSame( 2, $fallback['count'] );
		$this->assertCount( 1, $calls );
	}

	public function test_non_empty_requests_and_user_chosen_windows_never_widen(): void {
		$calls  = array();
		$runner = $this->runner( array( 'next-30-days' => 5 ), $calls );

		$this->assertFalse( EmptyStateFallback::resolve( $this->requested_args(), 3, $runner )['shown'] );
		$this->assertFalse( EmptyStateFallback::resolve( $this->requested_args( array( 'date_start' => '2030-01-01' ) ), 0, $runner )['shown'] );
		$this->assertFalse( EmptyStateFallback::resolve( $this->requested_args( array( 'month' => '2030-01' ) ), 0, $runner )['shown'] );
		$this->assertFalse( EmptyStateFallback::resolve( $this->requested_args( array( 'past' => true ) ), 0, $runner )['shown'] );
		$this->assertFalse( EmptyStateFallback::resolve( $this->requested_args( array( 'scope' => '' ) ), 0, $runner )['shown'] );
		$this->assertSame( array(), $calls );
	}

	public function test_consumer_filter_runs_after_an_empty_ladder_and_is_sanitized(): void {
		$seen = null;
		add_filter(
			'data_machine_events_calendar_empty_fallback',
			static function ( $fallback, $context ) use ( &$seen ) {
				$seen = $context;
				return array(
					'html'  => '<p class="nearby">Try nearby</p><script>alert(1)</script>',
					'count' => 4,
				);
			},
			10,
			2
		);

		$calls    = array();
		$archive  = array(
			'taxonomy'  => 'location',
			'term_id'   => 12,
			'term_name' => 'Charleston',
		);
		$fallback = EmptyStateFallback::resolve( $this->requested_args(), 0, $this->runner( array(), $calls ), $archive );

		$this->assertCount( 2, $calls, 'The filter runs only after every ladder rung is empty.' );
		$this->assertTrue( $fallback['shown'] );
		$this->assertSame( 4, $fallback['count'] );
		$this->assertSame( '', $fallback['scope'] );
		$this->assertStringContainsString( 'Try nearby', $fallback['html'] );
		$this->assertStringNotContainsString( '<script', $fallback['html'] );
		$this->assertSame( $archive, $seen['archive_context'] );
		$this->assertSame( 'tonight', $seen['scope'] );
		$this->assertSame( 'jam', $seen['query_args']['event_search'] );

		$html = EmptyStateFallback::render_html( $fallback );
		$this->assertMatchesRegularExpression( '/class="data-machine-events-no-events[^"]*".*class="data-machine-events-empty-fallback"><p class="nearby">Try nearby<\/p>/s', $html );
	}

	public function test_empty_filter_output_is_not_a_fallback(): void {
		add_filter(
			'data_machine_events_calendar_empty_fallback',
			static function () {
				return array(
					'html'  => '   ',
					'count' => 3,
				);
			}
		);
		$calls    = array();
		$fallback = EmptyStateFallback::resolve( $this->requested_args( array( 'scope' => '' ) ), 0, $this->runner( array(), $calls ) );

		$this->assertFalse( $fallback['shown'] );
		$this->assertSame( 0, $fallback['count'] );
	}

	public function test_non_array_filter_output_is_ignored(): void {
		add_filter(
			'data_machine_events_calendar_empty_fallback',
			static function () {
				return '<p>Not an array</p>';
			}
		);
		$calls    = array();
		$fallback = EmptyStateFallback::resolve( $this->requested_args( array( 'scope' => '' ) ), 0, $this->runner( array(), $calls ) );

		$this->assertFalse( $fallback['shown'] );
		$this->assertSame( '', $fallback['html'] );
	}

	public function test_ladder_render_has_header_widen_action_and_wider_events(): void {
		$calls    = array();
		$fallback = EmptyStateFallback::resolve( $this->requested_args(), 0, $this->runner( array( 'this-weekend' => 3 ), $calls ) );
		$html     = EmptyStateFallback::render_html( $fallback );

		$this->assertStringContainsString( 'Nothing tonight. Here&#039;s this weekend (3 events).', $html );
		$this->assertStringContainsString( 'class="data-machine-events-fallback-widen" data-scope="this-weekend"', $html );
		$this->assertStringContainsString( 'Show this weekend', $html );
		$this->assertMatchesRegularExpression( '/data-machine-events-fallback-results">\s*<div class="data-machine-date-group">this-weekend/', $html );
		$this->assertStringNotContainsString( 'data-machine-events-no-events-today-link', $html );
	}

	public function test_next_30_days_resolves_but_is_not_a_preset_chip(): void {
		$now = strtotime( '2026-07-08 12:00:00 UTC' );
		$this->assertSame(
			array(
				'date_start' => '2026-07-08',
				'date_end'   => '2026-08-07',
			),
			ScopeResolver::resolve( 'next-30-days', $now )
		);
		$this->assertTrue( ScopeResolver::is_valid( 'next-30-days' ) );
		$this->assertNotContains( 'next-30-days', ScopeResolver::preset_scopes() );
	}

	public function test_real_ability_ladder_and_rest_envelope_keep_requested_count_zero(): void {
		$event_id = $this->event( '+20 days', 'Far Out Show' );

		$abilities = new CalendarAbilities();
		$args      = array(
			'scope'        => 'today',
			'include_html' => false,
		);
		$requested = $abilities->executeGetCalendarPage( $args );
		$this->assertSame( 0, (int) $requested['total_event_count'] );

		$fallback = EmptyStateFallback::resolve(
			$args,
			0,
			static function ( array $wider ) use ( $abilities ): array {
				return $abilities->executeGetCalendarPage( $wider );
			}
		);
		$this->assertSame( 'next-30-days', $fallback['scope'] );
		$this->assertSame( 1, $fallback['count'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$rest = $this->calendar_rest( array( 'scope' => 'today' ) );

		$this->assertSame( 0, $rest['pagination']['total_items'] );
		$this->assertSame( 0, $rest['counter']['total_count'] );
		$this->assertSame( array(), $rest['events'] );
		$this->assertTrue( $rest['empty_fallback']['shown'] );
		$this->assertSame( 1, $rest['empty_fallback']['count'] );
		$this->assertSame( 'next-30-days', $rest['empty_fallback']['ladder']['scope'] );
		$this->assertSame( 'today', $rest['empty_fallback']['ladder']['requested_scope'] );
		$this->assertSame( array( $event_id ), array_column( $rest['empty_fallback']['ladder']['events'], 'id' ) );
		$this->assertCount( 1, $rest['empty_fallback']['ladder']['grouping']['ordered_dates'] );
	}

	public function test_rest_applies_consumer_filter_for_empty_archives(): void {
		$venue = wp_insert_term( 'Quiet Room ' . uniqid(), 'venue' );
		$this->assertNotWPError( $venue );
		$seen = null;
		add_filter(
			'data_machine_events_calendar_empty_fallback',
			static function ( $fallback, $context ) use ( &$seen ) {
				$seen = $context;
				return array(
					'html'  => '<p>Nearby venues</p>',
					'count' => 2,
				);
			},
			10,
			2
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$rest = $this->calendar_rest(
			array(
				'archive_taxonomy' => 'venue',
				'archive_term_id'  => (int) $venue['term_id'],
			)
		);

		$this->assertSame( 0, $rest['counter']['total_count'] );
		$this->assertTrue( $rest['empty_fallback']['shown'] );
		$this->assertSame( 2, $rest['empty_fallback']['count'] );
		$this->assertSame( '<p>Nearby venues</p>', $rest['empty_fallback']['html'] );
		$this->assertNull( $rest['empty_fallback']['ladder'] );
		$this->assertSame( (int) $venue['term_id'], $seen['archive_context']['term_id'] );
		$this->assertStringStartsWith( 'Quiet Room', $seen['archive_context']['term_name'] );
	}

	public function test_block_render_shows_ladder_and_reports_fallback_fields(): void {
		$this->event( '+20 days', 'Far Out Show' );
		$original_get = $_GET;
		$_GET         = array( 'scope' => 'today' );
		try {
			$html = $this->render_calendar( array( 'displayMode' => 'date-groups' ) );
		} finally {
			$_GET = $original_get;
		}

		$snapshot = $this->initial_query( $html );
		$this->assertSame( 0, $snapshot['result_count'] );
		$this->assertTrue( $snapshot['fallback_shown'] );
		$this->assertSame( 1, $snapshot['fallback_count'] );
		$this->assertStringContainsString( 'data-fallback-scope="next-30-days"', $html );
		$this->assertStringContainsString( 'class="data-machine-events-fallback-widen" data-scope="next-30-days"', $html );
		$this->assertStringContainsString( 'Far Out Show', $html );
	}

	public function test_block_render_shows_consumer_filter_and_reports_fallback_fields(): void {
		add_filter(
			'data_machine_events_calendar_empty_fallback',
			static function () {
				return array(
					'html'  => '<p class="consumer-fallback">Try nearby</p>',
					'count' => 6,
				);
			}
		);
		$original_get = $_GET;
		$_GET         = array( 'event_search' => 'zzqx-nothing-matches' );
		try {
			$html = $this->render_calendar( array( 'displayMode' => 'date-groups' ) );
		} finally {
			$_GET = $original_get;
		}

		$snapshot = $this->initial_query( $html );
		$this->assertSame( 0, $snapshot['result_count'] );
		$this->assertTrue( $snapshot['fallback_shown'] );
		$this->assertSame( 6, $snapshot['fallback_count'] );
		$this->assertStringContainsString( '<div class="data-machine-events-empty-fallback"><p class="consumer-fallback">Try nearby</p></div>', $html );
	}

	private function render_calendar( array $attributes ): string {
		$block = \WP_Block_Type_Registry::get_instance()->get_registered( 'data-machine-events/calendar' );
		$this->assertNotNull( $block );
		return (string) call_user_func( $block->render_callback, $attributes, '', $block );
	}

	private function initial_query( string $html ): array {
		$this->assertSame( 1, preg_match( '/data-initial-query="([^"]*)"/', $html, $match ) );
		$snapshot = json_decode( html_entity_decode( $match[1], ENT_QUOTES ), true );
		$this->assertIsArray( $snapshot );
		return $snapshot;
	}

	private function event( string $offset, string $title ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => Event_Post_Type::POST_TYPE,
				'post_title'  => $title,
				'post_status' => 'publish',
			)
		);
		$start   = current_datetime()->modify( $offset )->setTime( 19, 0 )->format( 'Y-m-d H:i:s' );
		$this->assertTrue( EventDatesTable::upsert( $post_id, $start ) );
		return $post_id;
	}

	private function calendar_rest( array $args ): array {
		$request = new WP_REST_Request( 'GET', '/datamachine/v1/events/calendar' );
		$request->set_header( 'Accept', 'application/json' );
		$request->set_query_params( $args );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return $response->get_data();
	}
}
