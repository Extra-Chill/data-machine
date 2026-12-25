<?php
/**
 * WordPress native private event visibility through the event abilities.
 *
 * @package DataMachineEvents\Tests\Integration
 */

namespace DataMachineEvents\Tests\Integration;

use DataMachineEvents\Abilities\EventDateQueryAbilities;
use DataMachineEvents\Abilities\EventUpsertAbilities;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventVisibility;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Promoter_Taxonomy;
use DataMachineEvents\Core\Venue_Taxonomy;
use WP_REST_Request;
use WP_UnitTestCase;

class PrivateEventVisibilityTest extends WP_UnitTestCase {
	private int $admin_id      = 0;
	private int $subscriber_id = 0;
	private string $date       = '';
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

		$this->admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		// An isolated future day keeps unrelated fixtures out of the range.
		$this->date = ( new \DateTimeImmutable( '+' . wp_rand( 900, 3000 ) . ' days', wp_timezone() ) )->format( 'Y-m-d' );
	}

	public function tearDown(): void {
		global $wp_rest_server;

		remove_filter( 'query', $this->lock_query_filter );
		$wp_rest_server = null;
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_private_event_is_readable_only_by_authorized_callers(): void {
		$private_id   = $this->upsert( 'private' );
		$published_id = $this->upsert( 'publish' );
		$this->assertSame( 'private', get_post_status( $private_id ) );
		$this->assertSame( 'publish', get_post_status( $published_id ) );

		// Administrator: query-events and get-event see the private event.
		wp_set_current_user( $this->admin_id );
		$this->assertSame( array( 'publish', 'private' ), EventVisibility::readable_statuses() );
		foreach ( array( 'private', 'any' ) as $status ) {
			$this->assertContains( $private_id, $this->queryIds( $status ), $status );
		}
		$this->assertNotContains( $published_id, $this->queryIds( 'private' ) );
		$this->assertContains( $published_id, $this->queryIds( 'any' ) );
		$this->assertNotContains( $private_id, $this->queryIds( 'publish' ) );
		$this->assertSame( 2, $this->queryTotal( 'any' ) );
		$this->assertContains( $private_id, $this->structuredIds( 'private' ) );
		$this->assertNotContains( $private_id, $this->publicIds() );

		$detail = $this->getEvent( $private_id );
		$this->assertIsArray( $detail );
		$this->assertSame( $private_id, $detail['id'] );

		// Logged-out and subscriber callers never see the private event.
		foreach ( array( 0, $this->subscriber_id ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertSame( array( 'publish' ), EventVisibility::readable_statuses() );

			$detail = $this->getEvent( $private_id );
			$this->assertWPError( $detail );
			$this->assertSame( 'event_not_found', $detail->get_error_code() );
			$this->assertSame( 404, $detail->get_error_data()['status'] );

			$this->assertSame( array(), $this->queryIds( 'private' ) );
			$this->assertSame( 0, $this->queryTotal( 'private' ) );
			$this->assertSame( array( $published_id ), $this->queryIds( 'any' ) );
			$this->assertSame( array( $published_id ), $this->structuredIds( 'any' ) );
			$this->assertSame( array( $published_id ), $this->publicIds() );

			$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/data_machine_events/' . $private_id ) );
			$this->assertContains( $response->get_status(), array( 401, 403, 404 ), (string) $user_id );

			$this->go_to( get_permalink( $private_id ) );
			$this->assertSame( 0, $GLOBALS['wp_query']->post_count, (string) $user_id );

			// Published event behavior is unchanged.
			$this->assertIsArray( $this->getEvent( $published_id ) );
			$this->assertSame( array( $published_id ), $this->queryIds( 'publish' ) );
			$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/data_machine_events/' . $published_id ) )->get_status() );
		}
	}

	private function upsert( string $status ): int {
		wp_set_current_user( $this->admin_id );
		$suffix = uniqid();
		$result = ( new EventUpsertAbilities() )->executeUpsertEvent(
			array(
				'source'      => 'private-visibility-test',
				'source_id'   => $status . '-' . $suffix,
				'post_status' => $status,
				'event'       => array(
					'title'        => ucfirst( $status ) . ' Visibility Event ' . $suffix,
					'description'  => '<p>Visibility body.</p>',
					'startDate'    => $this->date,
					'startTime'    => 'private' === $status ? '19:00' : '21:00',
					'venue'        => 'Visibility Venue ' . $suffix,
					'venueAddress' => '1 Visibility Street',
					'venueCity'    => 'Charleston',
					'venueState'   => 'SC',
					'venueCountry' => 'US',
					'ticketUrl'    => 'https://tickets.example/visibility-' . $suffix,
				),
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertTrue( $result['success'] );
		wp_set_current_user( 0 );

		return (int) $result['event_id'];
	}

	/** @return array|\WP_Error */
	private function getEvent( int $event_id ) {
		return wp_get_ability( 'data-machine-events/get-event' )->execute( array( 'event_id' => $event_id ) );
	}

	private function query( array $input ): array {
		$result = wp_get_ability( 'data-machine-events/query-events' )->execute(
			array_merge(
				array(
					'date_start' => $this->date,
					'date_end'   => $this->date,
				),
				$input
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/** @return int[] */
	private function queryIds( string $status ): array {
		$result = $this->query(
			array(
				'status' => $status,
				'fields' => 'ids',
			)
		);

		return array_map( 'intval', $result['posts'] );
	}

	private function queryTotal( string $status ): int {
		$result = $this->query(
			array(
				'status' => $status,
				'fields' => 'count',
			)
		);

		return (int) $result['total'];
	}

	/** @return int[] */
	private function structuredIds( string $status ): array {
		return array_column( $this->query( array( 'status' => $status ) )['posts'], 'event_id' );
	}

	/** @return int[] */
	private function publicIds(): array {
		$result = ( new EventDateQueryAbilities() )->executePublicQueryEvents(
			array(
				'date_start' => $this->date,
				'date_end'   => $this->date,
				'status'     => 'any',
			)
		);

		return array_column( $result['posts'], 'event_id' );
	}
}
