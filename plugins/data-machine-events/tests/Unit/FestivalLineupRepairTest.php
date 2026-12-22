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
}
