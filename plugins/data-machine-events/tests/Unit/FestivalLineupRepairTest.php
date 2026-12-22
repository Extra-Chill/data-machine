<?php
/**
 * Tests for removing artists added by a false festival match (#4536).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\FestivalLineupRepair;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;

require_once __DIR__ . '/EventUpsertTestCase.php';

class FestivalLineupRepairTest extends EventUpsertTestCase {

	private const DATE = '2027-12-10';

	/** @var array<string, \WP_Taxonomy|null> */
	private array $previous_taxonomies = array();

	public function setUp(): void {
		parent::setUp();
		global $wp_taxonomies;
		foreach ( array( 'artist' => array( 'sort' => true ), 'festival' => array() ) as $taxonomy => $args ) {
			$this->previous_taxonomies[ $taxonomy ] = $wp_taxonomies[ $taxonomy ] ?? null;
			register_taxonomy( $taxonomy, Event_Post_Type::POST_TYPE, $args );
		}
	}

	public function tearDown(): void {
		global $wp_taxonomies;
		foreach ( $this->previous_taxonomies as $taxonomy => $previous ) {
			if ( $previous ) {
				$wp_taxonomies[ $taxonomy ] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			} else {
				unregister_taxonomy( $taxonomy );
			}
		}
		parent::tearDown();
	}

	/** Create a published event with ordered artists. */
	private function make_event( string $title, string $venue, array $artists, string $content = '', string $date = self::DATE ): int {
		$id = self::factory()->post->create( array(
			'post_type'    => Event_Post_Type::POST_TYPE,
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => $content,
		) );
		wp_set_object_terms( $id, $venue, 'venue' );
		wp_set_object_terms( $id, $artists, 'artist' );
		EventDatesTable::upsert( $id, $date . ' 19:00:00' );
		return $id;
	}

	/** @return string[] Artist names in billing order. */
	private function artists( int $id ): array {
		return array_map(
			static fn( int $term_id ): string => get_term( $term_id, 'artist' )->name,
			( new EventTaxonomyAssigner() )->orderedPerformerIds( $id )['ids']
		);
	}

	/** @return array<string, string> Action by artist name. */
	private function actions( int $id ): array {
		return array_column( ( new FestivalLineupRepair() )->find( array( $id ) ), 'action', 'artist' );
	}

	/** Everything about an event except its artists and the repair record. */
	private function snapshot( int $id ): array {
		$meta = get_post_meta( $id );
		unset( $meta[ FestivalLineupRepair::RECORD_META_KEY ] );
		$terms = array();
		foreach ( array_diff( get_object_taxonomies( Event_Post_Type::POST_TYPE ), array( 'artist' ) ) as $taxonomy ) {
			$terms[ $taxonomy ] = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids' ) );
		}
		clean_post_cache( $id );
		EventDatesTable::flush_cache( $id );
		return array( get_post( $id )->to_array(), $meta, $terms, (array) EventDatesTable::get( $id ) );
	}

	public function test_removes_leaked_artists_and_restores_the_exact_order(): void {
		$this->make_event( 'Chris Botti', 'Blue Note', array( 'Chris Botti' ) );
		$this->make_event( 'Holiday Swing', 'Birdland', array( 'Birdland Big Band' ), '<p>With the <b>Birdland Big Band</b>.</p>' );
		$content = '<!-- wp:data-machine-events/event-details {"startDate":"2027-12-10","ticketUrl":"https://tickets.example/dizzys","performer":"Ruben Fox"} --><p>An evening of trio music.</p><!-- /wp:data-machine-events/event-details -->';
		// Assign so billing order differs from term ID order.
		$event = $this->make_event( 'Dan Nimmer Trio', "Dizzy's Club", array( 'Unnamed Sideman', 'Chris Botti', 'Dan Nimmer', 'Birdland Big Band', 'Ruben Fox' ), $content );
		update_post_meta( $event, '_datamachine_event_source_identity', 'source-1' );
		update_post_meta( $event, '_datamachine_ticket_url', 'https://tickets.example/dizzys' );
		$order  = $this->artists( $event );
		$before = $this->snapshot( $event );
		$this->assertSame( 'Unnamed Sideman', $order[0] );

		$this->assertSame(
			array(
				'Unnamed Sideman'   => 'unclear',
				'Chris Botti'       => 'remove',
				'Dan Nimmer'        => 'keep',
				'Birdland Big Band' => 'remove',
				'Ruben Fox'         => 'keep',
			),
			$this->actions( $event )
		);
		$this->assertSame( $order, $this->artists( $event ), 'A dry run must not write.' );

		$repair = new FestivalLineupRepair();
		$this->assertSame( 2, $repair->apply( array( $event ) )['removed'] );
		$this->assertSame( array( 'Unnamed Sideman', 'Dan Nimmer', 'Ruben Fox' ), $this->artists( $event ) );
		$this->assertSame( $before, $this->snapshot( $event ) );

		$record = get_post_meta( $event, FestivalLineupRepair::RECORD_META_KEY, true );
		$second = $repair->apply( array( $event ) );
		$this->assertSame( array( 0, array() ), array( $second['removed'], $second['failed'] ) );
		$this->assertSame( $record, get_post_meta( $event, FestivalLineupRepair::RECORD_META_KEY, true ) );

		$this->assertSame( array( $event => 'restored' ), $repair->restore( array( $event ) ) );
		$this->assertSame( $order, $this->artists( $event ) );
		$this->assertSame( $before, $this->snapshot( $event ) );
		$this->assertSame( array( $event => 'no_record' ), $repair->restore( array( $event ) ) );
	}

	public function test_restore_leaves_later_changes_alone_unless_forced(): void {
		$this->make_event( 'Chris Botti', 'Blue Note', array( 'Chris Botti' ) );
		$event  = $this->make_event( 'Dan Nimmer Trio', "Dizzy's Club", array( 'Dan Nimmer Trio', 'Chris Botti' ) );
		$repair = new FestivalLineupRepair();
		$repair->apply( array( $event ) );
		wp_set_object_terms( $event, 'New Guest', 'artist', true );

		$this->assertSame( array( $event => 'changed_since' ), $repair->restore( array( $event ) ) );
		$this->assertContains( 'New Guest', $this->artists( $event ) );
		$this->assertSame( array( $event => 'restored' ), $repair->restore( array( $event ), true ) );
		$this->assertSame( array( 'Dan Nimmer Trio', 'Chris Botti' ), $this->artists( $event ) );
	}

	public function test_keeps_an_artist_who_plays_both_venues(): void {
		$early = $this->make_event( 'Chris Botti Early Set', 'Blue Note', array( 'Chris Botti' ) );
		$late  = $this->make_event( 'Late Night Jam', 'Birdland', array( 'House Band', 'Chris Botti' ), '<p>Chris Botti joins the band.</p>' );
		$this->assertSame( array( 'Chris Botti' => 'keep' ), $this->actions( $early ) );
		$this->assertSame( 'keep', $this->actions( $late )['Chris Botti'] );
	}

	public function test_weak_evidence_is_unclear(): void {
		$street = array();
		foreach ( array( 'Rose Theater', 'Appel Room' ) as $venue ) {
			$street[ $venue ] = (int) wp_insert_term( $venue, 'venue' )['term_id'];
			update_term_meta( $street[ $venue ], '_venue_address', '10 Columbus Circle' );
		}
		$this->make_event( 'Next Day Artist', 'Blue Note', array( 'Next Day Artist' ), '', '2027-12-11' );
		$this->make_event( 'Same Venue Artist', 'Rose Theater', array( 'Same Venue Artist' ) );
		$this->make_event( 'Same Building Artist', 'Appel Room', array( 'Same Building Artist' ) );
		$this->make_event( 'Mystery Night', 'Blue Note', array( 'Unnamed There' ) );
		$this->make_event( 'Open Mic', 'Birdland', array( 'Ink' ), '<p>Bring ink and paper.</p>' );
		$draft = $this->make_event( 'Draft Artist', 'Smalls', array( 'Draft Artist' ) );
		wp_update_post( array( 'ID' => $draft, 'post_status' => 'draft' ) );
		EventDatesTable::upsert( $draft, self::DATE . ' 19:00:00' );

		$artists = array( 'Next Day Artist', 'Same Venue Artist', 'Same Building Artist', 'Unnamed There', 'Ink', 'Draft Artist' );
		$event   = $this->make_event( 'Winter Gala', 'Rose Theater', $artists );
		$this->assertSame( array_fill_keys( $artists, 'unclear' ), $this->actions( $event ) );
		$this->assertSame( 0, ( new FestivalLineupRepair() )->apply( array( $event ) )['removed'] );
		$this->assertSame( '', get_post_meta( $event, FestivalLineupRepair::RECORD_META_KEY, true ) );
	}

	public function test_multi_day_event_overlaps_only_on_its_listed_days(): void {
		$this->make_event( 'Chris Botti', 'Blue Note', array( 'Chris Botti' ) );
		$block = '<!-- wp:data-machine-events/event-details {"occurrenceDates":%s} --><!-- /wp:data-machine-events/event-details -->';
		foreach ( array( '["2027-12-09","2027-12-10"]' => 'remove', '["2027-12-09","2027-12-11"]' => 'unclear' ) as $days => $action ) {
			$event = $this->make_event( 'Winter Residency', 'Smoke', array( 'Resident', 'Chris Botti' ), sprintf( $block, $days ) );
			EventDatesTable::upsert( $event, '2027-12-09 19:00:00', '2027-12-11 22:00:00' );
			$this->assertSame( $action, $this->actions( $event )['Chris Botti'], $days );
		}
	}

	public function test_keeps_at_least_one_artist(): void {
		$this->make_event( 'Chris Botti', 'Blue Note', array( 'Chris Botti' ) );
		$this->make_event( 'Harlem Gospel Choir', 'Sony Hall', array( 'Harlem Gospel Choir' ) );
		$event  = $this->make_event( 'Ugly Holiday Sweater Party', "Dizzy's Club", array( 'Harlem Gospel Choir', 'Chris Botti' ) );
		$repair = new FestivalLineupRepair();
		$this->assertSame( 1, $repair->apply( array( $event ) )['removed'] );
		$this->assertSame( array( 'Harlem Gospel Choir' ), $this->artists( $event ) );
		$this->assertSame( 0, $repair->apply( array( $event ) )['removed'] );
	}

	public function test_stored_source_lineup_keeps_an_artist(): void {
		$this->make_event( 'Chris Botti', 'Blue Note', array( 'Chris Botti' ) );
		$event = $this->make_event( 'Winter Gala', "Dizzy's Club", array( 'House Trio', 'Chris Botti' ) );
		$this->assertSame( 'remove', $this->actions( $event )['Chris Botti'] );

		$jobs   = new Jobs();
		$job_id = (int) $jobs->create_job( array( 'pipeline_id' => 1, 'flow_id' => 1 ) );
		$jobs->store_engine_data( $job_id, array( 'event_id' => $event, 'performers' => array( 'House Trio', 'Chris Botti' ) ) );
		$this->assertSame( 'keep', $this->actions( $event )['Chris Botti'] );
	}

	public function test_skips_human_owned_and_festival_events(): void {
		$this->make_event( 'Chris Botti', 'Blue Note', array( 'Chris Botti' ) );
		$lineup = array( 'House Trio', 'Chris Botti' );
		$human  = $this->make_event( 'Winter Gala', "Dizzy's Club", $lineup );
		$tagged = $this->make_event( 'Opening Night', 'Smoke', $lineup );
		$titled = $this->make_event( 'Winter Jazz Festival', 'Smalls', $lineup );
		$false  = $this->make_event( 'Celebrating Nancy Wilson', 'Jazz At Lincoln Center', $lineup );
		EventOwnership::markHumanOwned( $human, 1 );
		wp_set_object_terms( $tagged, 'Big Ears', 'festival' );
		wp_set_object_terms( $false, 'Jazz', 'festival' );

		$result  = ( new FestivalLineupRepair() )->apply( array( $human, $tagged, $titled, $false ) );
		$reasons = array_column( $result['rows'], 'reason', 'event_id' );
		$this->assertSame( array( 'human_owned', 'festival', 'festival' ), array( $reasons[ $human ], $reasons[ $tagged ], $reasons[ $titled ] ) );
		foreach ( array( $human, $tagged, $titled ) as $id ) {
			$this->assertSame( $lineup, $this->artists( $id ) );
		}
		$this->assertSame( array( 'House Trio' ), $this->artists( $false ), 'A term taken from the venue name is not a festival.' );
	}

	/** Create a published event imported by a flow. */
	private function make_flow_event( string $title, string $venue, array $artists, string $content = '', int $flow_id = 175, string $date = self::DATE ): int {
		$id = $this->make_event( $title, $venue, $artists, $content, $date );
		update_post_meta( $id, '_datamachine_post_flow_id', $flow_id );
		return $id;
	}

	/** Create unrelated events, each on its own date and venue, that list the artist without naming it. */
	private function make_stray_events( string $artist, int $count, int $flow_id = 175 ): array {
		$ids = array();
		foreach ( array_slice( array( 'Alpha Quartet', 'Bravo Singers', 'Charlie Trio', 'Delta Choir' ), 0, $count ) as $i => $headliner ) {
			$ids[] = $this->make_flow_event( $headliner, $headliner . ' Hall', array( $headliner, $artist ), '', $flow_id, '2027-11-0' . ( $i + 1 ) );
		}
		return $ids;
	}

	/** @return array{string, string} Action and reason of one artist. */
	private function verdict( int $id, string $artist, bool $shared_strays = true ): array {
		foreach ( ( new FestivalLineupRepair() )->find( array( $id ), $shared_strays ) as $row ) {
			if ( $artist === $row['artist'] ) {
				return array( $row['action'], $row['reason'] );
			}
		}
		return array( '', '' );
	}

	public function test_same_show_under_another_venue_name_is_not_evidence(): void {
		$this->make_event( 'Meshuggah with Testament and Blood Incantation at Fox Theater', 'Telegraph Room', array( 'Meshuggah', 'Testament', 'Blood Incantation' ) );
		$meshuggah = $this->make_event( 'Meshuggah', 'Fox Theater - Oakland', array( 'Meshuggah', 'Testament', 'Blood Incantation' ) );
		$this->make_event( 'Saxsquatch w/ MOLLYWATER', 'The Basement', array( 'Saxsquatch', 'MOLLYWATER' ) );
		$saxsquatch = $this->make_event( 'Saxsquatch', 'The Basement East', array( 'Saxsquatch', 'MOLLYWATER' ) );

		foreach ( array( false, true ) as $shared_strays ) {
			$this->assertSame( array( 'unclear', 'same_show' ), $this->verdict( $meshuggah, 'Testament', $shared_strays ) );
			$this->assertSame( array( 'unclear', 'same_show' ), $this->verdict( $meshuggah, 'Blood Incantation', $shared_strays ) );
			$this->assertSame( array( 'unclear', 'same_show' ), $this->verdict( $saxsquatch, 'MOLLYWATER', $shared_strays ) );
		}
		$this->assertSame( 0, ( new FestivalLineupRepair() )->apply( array( $meshuggah, $saxsquatch ), true )['removed'] );

		// A show of the artist's own is still evidence.
		$this->make_event( 'MOLLYWATER', 'Exit/In', array( 'MOLLYWATER' ) );
		$this->assertSame( array( 'remove', 'named_at_other_event' ), $this->verdict( $saxsquatch, 'MOLLYWATER', false ) );
	}

	public function test_same_show_guard_uses_the_headliner_not_the_first_listed_artist(): void {
		$this->make_event( 'Meshuggah with Testament', 'Telegraph Room', array( 'Meshuggah', 'Testament' ) );
		$event = $this->make_event( 'Meshuggah', 'Fox Theater - Oakland', array( 'Unnamed Sideman', 'Testament', 'Meshuggah' ) );
		$this->assertSame( array( 'unclear', 'same_show' ), $this->verdict( $event, 'Testament', false ) );
	}

	public function test_shared_stray_is_opt_in_and_can_be_undone(): void {
		$others = $this->make_stray_events( 'Fall Out Boy', FestivalLineupRepair::SHARED_STRAY_MIN_EVENTS );
		$event  = $this->make_flow_event( 'Valley w/ Moody Joody', 'Fine Line', array( 'Valley', 'Fall Out Boy', 'Moody Joody' ) );
		$order  = $this->artists( $event );
		$before = $this->snapshot( $event );
		$repair = new FestivalLineupRepair();

		$this->assertSame( array( 'unclear', 'no_other_event' ), $this->verdict( $event, 'Fall Out Boy', false ) );
		$this->assertSame( 0, $repair->apply( array( $event ) )['removed'] );

		$rows = array_column( $repair->find( array( $event ), true ), null, 'artist' );
		$this->assertSame( array( 'remove', 'shared_stray' ), array( $rows['Fall Out Boy']['action'], $rows['Fall Out Boy']['reason'] ) );
		$this->assertContains( $rows['Fall Out Boy']['evidence_event'], $others );
		$this->assertSame( array( 'keep', 'keep' ), array( $rows['Valley']['action'], $rows['Moody Joody']['action'] ) );
		$this->assertSame( $order, $this->artists( $event ), 'A dry run must not write.' );

		$this->assertSame( 1, $repair->apply( array( $event ), true )['removed'] );
		$this->assertSame( array( 'Valley', 'Moody Joody' ), $this->artists( $event ) );
		$this->assertSame( $before, $this->snapshot( $event ) );
		$this->assertSame( array( $event => 'restored' ), $repair->restore( array( $event ) ) );
		$this->assertSame( $order, $this->artists( $event ) );
		$this->assertSame( $before, $this->snapshot( $event ) );
	}

	public function test_shared_stray_needs_the_minimum_number_of_events(): void {
		$this->make_stray_events( 'Fall Out Boy', FestivalLineupRepair::SHARED_STRAY_MIN_EVENTS - 1 );
		$event = $this->make_flow_event( 'Valley', 'Fine Line', array( 'Valley', 'Fall Out Boy' ) );
		$kept  = array( 'unclear', 'no_other_event' );
		$this->assertSame( $kept, $this->verdict( $event, 'Fall Out Boy' ) );

		// None of these is one more unrelated event.
		$this->make_flow_event( 'Echo Band', 'Echo Hall', array( 'Echo Band', 'Fall Out Boy' ), '', 176, '2027-11-11' );
		$this->make_flow_event( 'Alpha Quartet', 'Foxtrot Hall', array( 'Alpha Quartet', 'Fall Out Boy' ), '', 175, '2027-11-12' );
		$this->make_flow_event( 'Valley', 'Golf Hall', array( 'Valley', 'Fall Out Boy' ), '', 175, '2027-11-13' );
		$this->make_flow_event( 'Hotel Band', 'Hotel Hall', array( 'Hotel Band', 'Fall Out Boy' ), '<p>With Fall Out Boy.</p>', 175, '2027-11-14' );
		$this->make_flow_event( 'India Band', 'Fine Line', array( 'India Band', 'Fall Out Boy' ), '', 175, '2027-11-15' );
		$this->make_flow_event( 'Club Night', 'Juliet Hall', array( 'Kilo Band', 'Fall Out Boy' ), '', 175, '2027-11-16' );
		$this->make_flow_event( 'Lima Festival', 'Lima Hall', array( 'Lima', 'Fall Out Boy' ), '', 175, '2027-11-17' );
		$this->assertSame( $kept, $this->verdict( $event, 'Fall Out Boy' ) );

		$this->make_flow_event( 'Mike Band', 'Mike Hall', array( 'Mike Band', 'Fall Out Boy' ), '', 175, '2027-11-18' );
		$this->assertSame( array( 'remove', 'shared_stray' ), $this->verdict( $event, 'Fall Out Boy' ) );
	}

	public function test_shared_stray_keeps_an_artist_named_at_the_same_venue_and_date(): void {
		$this->make_stray_events( 'Fall Out Boy', 4 );
		$event   = $this->make_flow_event( 'Valley', 'Fine Line', array( 'Valley', 'Fall Out Boy' ) );
		$sibling = $this->make_flow_event( 'VIP Upgrade', 'Fine Line', array(), '<p>Meet Fall Out Boy.</p>' );
		$this->assertSame( array( 'unclear', 'no_other_event' ), $this->verdict( $event, 'Fall Out Boy' ) );

		EventDatesTable::upsert( $sibling, '2027-12-11 19:00:00' );
		$this->assertSame( 'remove', $this->verdict( $event, 'Fall Out Boy' )[0] );
		EventDatesTable::upsert( $sibling, self::DATE . ' 21:00:00' );
		$this->assertSame( 'unclear', $this->verdict( $event, 'Fall Out Boy' )[0] );
		wp_set_object_terms( $sibling, 'First Avenue', 'venue' );
		$this->assertSame( 'remove', $this->verdict( $event, 'Fall Out Boy' )[0] );
	}

	public function test_shared_stray_keeps_support_billed_with_the_headliner_elsewhere(): void {
		$this->make_stray_events( 'Fall Out Boy', 4 );
		$event = $this->make_flow_event( 'Valley', 'Fine Line', array( 'Valley', 'Fall Out Boy' ) );
		$this->assertSame( 'remove', $this->verdict( $event, 'Fall Out Boy' )[0] );
		$this->make_event( 'Valley with Fall Out Boy', 'Metro', array( 'Valley', 'Fall Out Boy' ), '', '2027-12-14' );
		$this->assertSame( array( 'unclear', 'no_other_event' ), $this->verdict( $event, 'Fall Out Boy' ) );
	}

	public function test_shared_stray_leaves_real_bills_and_club_nights_unchanged(): void {
		$this->make_stray_events( 'Resident One', 4 );
		$club = $this->make_flow_event( 'Audiowhore', 'Spybar', array( 'DJ Guest', 'Resident One' ) );
		$bill = $this->make_flow_event( 'Valley', 'Fine Line', array( 'Valley', 'Moody Joody', 'Local Opener' ), '<p>With Moody Joody.</p>' );

		// A house act that repeats at one venue under different headliners.
		$house = $this->make_flow_event( 'November Band', 'Village Club', array( 'November Band', 'House Trio' ) );
		foreach ( array( 'Oscar Band', 'Papa Band', 'Quebec Band', 'Romeo Band' ) as $i => $headliner ) {
			$this->make_flow_event( $headliner, 'Village Club', array( $headliner, 'House Trio' ), '', 175, '2027-10-0' . ( $i + 1 ) );
		}

		foreach ( array( $club, $bill, $house ) as $id ) {
			$order = $this->artists( $id );
			$this->assertSame( 0, ( new FestivalLineupRepair() )->apply( array( $id ), true )['removed'] );
			$this->assertSame( $order, $this->artists( $id ) );
		}
	}
}
