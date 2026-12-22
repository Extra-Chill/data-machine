<?php
/**
 * Tests for the derived festival term repair (#4527).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\FestivalTermRepair;

require_once __DIR__ . '/EventUpsertTestCase.php';

class FestivalTermRepairTest extends EventUpsertTestCase {

	public function setUp(): void {
		parent::setUp();
		foreach ( array( 'artist', 'festival' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, Event_Post_Type::POST_TYPE );
			}
		}
	}

	private function make_event( string $title, string $venue, string $festival ): int {
		$id = self::factory()->post->create( array(
			'post_type'   => Event_Post_Type::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => $title,
		) );
		wp_set_object_terms( $id, $venue, 'venue' );
		wp_set_object_terms( $id, $festival, 'festival' );
		return $id;
	}

	public function test_lists_derived_terms_and_removes_only_venue_prefix_rows(): void {
		$derived = $this->make_event( 'Celebrating Nancy Wilson', 'Jazz At Lincoln Center', 'Jazz' );
		$human   = $this->make_event( 'Hand Edited Show', 'Jazz At Lincoln Center', 'Jazz' );
		$split   = $this->make_event( 'Spring Gala', 'Lincoln Center', 'Jazz' );
		$venue   = $this->make_event( 'Mimi Jones Quartet', 'Blue Note Jazz Club', 'Jazz' );
		$title   = $this->make_event( 'Late Jazz Jam', 'The Royal American', 'Jazz' );
		$acronym = $this->make_event( 'Showcase', 'SXSW at Mohawk', 'SXSW' );
		$plain   = $this->make_event( 'Opening Night', 'The Royal American', 'Jazz' );
		$named   = $this->make_event( 'Set', 'Big Ears at The Bijou', 'Big Ears' );
		EventOwnership::markHumanOwned( $human, 1 );
		wp_set_object_terms( $derived, 'Richie Vitale Trio', 'artist' );

		$rows = array_column( FestivalTermRepair::find(), null, 'event_id' );

		$this->assertSame( 'Richie Vitale Trio', $rows[ $derived ]['artists'] );
		$expected = array(
			$derived => array( FestivalTermRepair::REASON_VENUE_PREFIX, true ),
			$human   => array( FestivalTermRepair::REASON_VENUE_PREFIX, false ),
			$split   => array( FestivalTermRepair::REASON_SPLIT_VENUE, false ),
			$venue   => array( FestivalTermRepair::REASON_VENUE_WORD, false ),
			$title   => array( FestivalTermRepair::REASON_TITLE_WORD, false ),
			$acronym => array( FestivalTermRepair::REASON_VENUE_PREFIX, false ),
		);
		foreach ( $expected as $id => $row ) {
			$this->assertSame( $row, array( $rows[ $id ]['reason'] ?? '', $rows[ $id ]['removable'] ?? null ), get_the_title( $id ) );
		}
		$this->assertArrayNotHasKey( $plain, $rows );
		$this->assertArrayNotHasKey( $named, $rows );
		$this->assertTrue( has_term( 'Jazz', 'festival', $derived ), 'Listing must not write.' );

		$this->assertSame( array( 'removed' => 1, 'failed' => array() ), FestivalTermRepair::apply( $rows ) );
		$this->assertFalse( has_term( 'Jazz', 'festival', $derived ) );
		foreach ( array( $human, $split, $venue, $title, $plain ) as $id ) {
			$this->assertTrue( has_term( 'Jazz', 'festival', $id ) );
		}
		$this->assertTrue( has_term( 'SXSW', 'festival', $acronym ) );
	}

	public function test_filters_limit_the_scan(): void {
		$first  = $this->make_event( 'One', 'Jazz At Lincoln Center', 'Jazz' );
		$second = $this->make_event( 'Two', 'Jazz At Lincoln Center', 'Jazz' );
		$blues  = $this->make_event( 'Three', 'Blues at The Hall', 'Blues' );
		$term   = get_term_by( 'name', 'Blues', 'festival' );

		$this->assertSame( array( $second ), array_column( FestivalTermRepair::find( 0, array( $second ) ), 'event_id' ) );
		$this->assertSame( array( $blues ), array_column( FestivalTermRepair::find( (int) $term->term_id ), 'event_id' ) );
		$this->assertNotSame( $first, $second );
	}
}
