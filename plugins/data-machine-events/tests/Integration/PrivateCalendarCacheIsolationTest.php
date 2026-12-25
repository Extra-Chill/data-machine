<?php
/**
 * Private events on the calendar's raw-SQL readers and shared caches.
 *
 * An owner who can read private events must see them on the calendar, and
 * nothing from that render may reach an anonymous visitor, including through
 * a cache entry the owner warmed.
 *
 * @package DataMachineEvents\Tests\Integration
 */

namespace DataMachineEvents\Tests\Integration;

use DataMachineEvents\Abilities\CalendarAbilities;
use DataMachineEvents\Api\Controllers\EventIcs;
use DataMachineEvents\Abilities\EventDateQueryAbilities;
use DataMachineEvents\Abilities\EventUpsertAbilities;
use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
use DataMachineEvents\Blocks\Calendar\Query\UpcomingFilter;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventVisibility;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Promoter_Taxonomy;
use DataMachineEvents\Core\Venue_Taxonomy;
use WP_REST_Request;
use WP_UnitTestCase;

class PrivateCalendarCacheIsolationTest extends WP_UnitTestCase {
	private int $admin_id  = 0;
	private int $editor_id = 0;
	private string $date   = '';
	private string $marker = '';
	private \Closure $lock_query_filter;

	public function setUp(): void {
		parent::setUp();

		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		if ( ! taxonomy_exists( 'promoter' ) ) {
			Promoter_Taxonomy::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		$this->lock_query_filter = static function ( string $query ): string {
			if ( str_contains( $query, 'GET_LOCK' ) || str_contains( $query, 'RELEASE_LOCK' ) ) {
				return 'SELECT 1';
			}

			return $query;
		};
		add_filter( 'query', $this->lock_query_filter );

		$this->admin_id  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		// An isolated future day keeps unrelated fixtures out of the window.
		$this->date   = ( new \DateTimeImmutable( '+' . wp_rand( 900, 3000 ) . ' days', wp_timezone() ) )->format( 'Y-m-d' );
		$this->marker = 'Zq' . wp_generate_password( 10, false );

		CalendarCache::invalidate();
	}

	public function tearDown(): void {
		global $wp_rest_server;

		remove_filter( 'query', $this->lock_query_filter );
		$wp_rest_server = null;
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_owner_render_never_leaks_private_events_to_anonymous_visitors(): void {
		$private_title = 'Private Appointment ' . $this->marker;
		$public_title  = 'Public Show ' . $this->marker;
		$private_id    = $this->upsert( 'private', $private_title, '19:00' );
		$public_id     = $this->upsert( 'publish', $public_title, '21:00' );

		// Owner renders first, so every shared cache entry is warmed by the
		// render that contains the private event.
		wp_set_current_user( $this->editor_id );
		$this->assertSame( array( 'publish', 'private' ), EventVisibility::readable_statuses() );
		$owner_window = $this->renderWindow();
		$this->assertStringContainsString( $private_title, $owner_window['html'] );
		$this->assertStringContainsString( $public_title, $owner_window['html'] );
		$this->assertSame( 2, $owner_window['event_count'] );
		$this->assertContains( $private_id, $this->restEventIds() );
		$owner_counts = $this->renderUpcoming()['event_counts'];
		$this->assertSame( $this->publishOnlyUpcomingCount() + 1, $owner_counts['future'] );
		$this->assertStringContainsString( "'private'", UpcomingFilter::upcoming_sql()['where'] );

		// Anonymous visitor: every cache hit must come from a publish-only render.
		wp_set_current_user( 0 );
		$this->assertSame( array( 'publish' ), EventVisibility::readable_statuses() );
		for ( $pass = 1; $pass <= 2; $pass++ ) {
			$anonymous_window = $this->renderWindow();
			$this->assertStringNotContainsString( $private_title, $anonymous_window['html'], "pass {$pass}" );
			$this->assertStringContainsString( $public_title, $anonymous_window['html'], "pass {$pass}" );
			$this->assertSame( 1, $anonymous_window['event_count'], "pass {$pass}" );

			$rest_ids = $this->restEventIds();
			$this->assertNotContains( $private_id, $rest_ids, "pass {$pass}" );
			$this->assertContains( $public_id, $rest_ids, "pass {$pass}" );

			$counts = $this->renderUpcoming()['event_counts'];
			$this->assertSame( $this->publishOnlyUpcomingCount(), $counts['future'], "pass {$pass}" );
		}
		$this->assertStringNotContainsString( 'private', UpcomingFilter::upcoming_sql()['where'] );

		// Owner again: the anonymous entries never shadow the owner's view.
		wp_set_current_user( $this->editor_id );
		$this->assertStringContainsString( $private_title, $this->renderWindow()['html'] );
		$this->assertContains( $private_id, $this->restEventIds() );
		$this->assertSame( $owner_counts['future'], $this->renderUpcoming()['event_counts']['future'] );
	}

	public function test_indexed_fast_paths_serve_private_events_only_when_requested(): void {
		$private_id = $this->upsert( 'private', 'Private Fast Path ' . $this->marker, '18:00' );
		$public_id  = $this->upsert( 'publish', 'Public Fast Path ' . $this->marker, '20:00' );
		$ability    = new EventDateQueryAbilities();
		$window     = array(
			'scope'      => 'all',
			'date_start' => $this->date,
			'date_end'   => $this->date,
			'fields'     => 'ids',
		);

		$this->assertSame( array( $public_id ), $ability->executeQueryEvents( $window )['posts'] );
		$this->assertSame(
			array( $private_id, $public_id ),
			$ability->executeQueryEvents( $window + array( 'status' => array( 'publish', 'private' ) ) )['posts']
		);
		$this->assertSame( 1, $ability->executeQueryEvents( array( 'fields' => 'count' ) + $window )['total'] );
		$this->assertSame( 2, $ability->executeQueryEvents( array( 'fields' => 'count', 'status' => array( 'publish', 'private' ) ) + $window )['total'] );

		$this->assertSame( 'private, no-store', EventIcs::cache_control( get_post( $private_id ) ) );
		$this->assertSame( 'public, max-age=300', EventIcs::cache_control( get_post( $public_id ) ) );

		$this->assertSame( array( 'publish', 'private' ), EventVisibility::indexed_statuses( array( 'private', 'publish' ) ) );
		$this->assertNull( EventVisibility::indexed_statuses( 'draft' ) );
		$this->assertNull( EventVisibility::indexed_statuses( array( 'publish', 'any' ) ) );
		$this->assertSame( "ed.post_status = 'publish'", EventVisibility::status_sql( 'ed.post_status', array( 'publish' ) ) );
		$this->assertSame( "ed.post_status = 'publish'", EventVisibility::status_sql( 'ed.post_status', array( 'draft' ) ) );
		$this->assertSame( "ed.post_status IN ('publish', 'private')", EventVisibility::status_sql( 'ed.post_status', array( 'private', 'publish' ) ) );
	}

	private function windowArgs(): array {
		return array(
			'date_start'   => $this->date,
			'date_end'     => $this->date,
			'include_html' => true,
		);
	}

	private function renderWindow(): array {
		$result         = ( new CalendarAbilities() )->executeGetCalendarPage( $this->windowArgs() );
		$result['html'] = implode( "\n", (array) $result['html'] );

		return $result;
	}

	private function renderUpcoming(): array {
		return ( new CalendarAbilities() )->executeGetCalendarPage( array( 'include_html' => false ) );
	}

	/** Upcoming published events, counted through an uncached query. */
	private function publishOnlyUpcomingCount(): int {
		return ( new EventDateQueryAbilities() )->executeQueryEvents(
			array(
				'scope'  => 'upcoming',
				'fields' => 'count',
				'status' => 'publish',
			)
		)['total'];
	}

	private function restEventIds(): array {
		$request = new WP_REST_Request( 'GET', '/datamachine/v1/events/calendar' );
		$request->set_header( 'Accept', 'application/json' );
		$request->set_query_params(
			array(
				'date_start' => $this->date,
				'date_end'   => $this->date,
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return array_map( 'intval', array_column( (array) ( $response->get_data()['events'] ?? array() ), 'id' ) );
	}

	private function upsert( string $status, string $title, string $time ): int {
		$current = get_current_user_id();
		wp_set_current_user( $this->admin_id );
		$suffix = uniqid();
		$result = ( new EventUpsertAbilities() )->executeUpsertEvent(
			array(
				'source'      => 'private-calendar-cache-test',
				'source_id'   => $status . '-' . $suffix,
				'post_status' => $status,
				'event'       => array(
					'title'        => $title,
					'description'  => '<p>Cache isolation body.</p>',
					'startDate'    => $this->date,
					'startTime'    => $time,
					'venue'        => 'Isolation Venue ' . $suffix,
					'venueAddress' => '1 Isolation Street',
					'venueCity'    => 'Charleston',
					'venueState'   => 'SC',
					'venueCountry' => 'US',
					'ticketUrl'    => 'https://tickets.example/isolation-' . $suffix,
				),
			)
		);
		wp_set_current_user( $current );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertTrue( $result['success'] );
		$this->assertSame( $status, get_post_status( (int) $result['event_id'] ) );

		return (int) $result['event_id'];
	}
}
