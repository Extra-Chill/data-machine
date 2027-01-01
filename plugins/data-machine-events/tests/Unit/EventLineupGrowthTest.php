<?php
/**
 * Imports record which artists they add to an existing event (#4541).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventLineupCheck;
use DataMachineEvents\Core\EventLineupGrowth;
use DataMachineEvents\Core\EventLineupRepair;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Steps\LineupReview\LineupReviewer;

require_once __DIR__ . '/EventUpsertTestCase.php';

class EventLineupGrowthTest extends EventUpsertTestCase {

	public function setUp(): void {
		parent::setUp();
		if ( ! taxonomy_exists( 'artist' ) ) {
			register_taxonomy( 'artist', Event_Post_Type::POST_TYPE );
		}
		delete_option( EventLineupCheck::STATE_OPTION );
	}

	private function import( array $performers, string $source, array $extra = array() ): array {
		return $this->invoke_upsert(
			$extra + array(
				'title'       => 'Cedar Foxes Live',
				'startDate'   => self::future_year() . '-06-12',
				'startTime'   => '20:00',
				'venue'       => 'Growth Test Hall',
				'performer'   => $performers[0],
				'performers'  => $performers,
				'description' => 'An evening show.',
				'source'      => $source,
				'source_id'   => 'show-1',
			),
			array( 'taxonomy_artist_selection' => 'ai_decides' )
		);
	}

	/** Import another source that duplicate detection matched to the event. */
	private function import_other_source( int $id ): array {
		EventOwnership::linkSourceIdentity( $id, hash( 'sha256', "source-b\0show-1" ) );
		return $this->import( array( 'Maple Owls' ), 'source-b', array( 'event_id' => $id ) );
	}

	private function artists( int $event_id ): array {
		return wp_get_post_terms( $event_id, 'artist', array( 'fields' => 'names' ) );
	}

	/** Create an event, let another source add an artist, then import the first source again. */
	private function event_with_stray(): int {
		$id = $this->import( array( 'Cedar Foxes' ), 'source-a' )['data']['post_id'];
		$this->import_other_source( $id );
		$this->import( array( 'Cedar Foxes' ), 'source-a', array( 'event_id' => $id ) );
		return $id;
	}

	public function test_initial_artists_are_not_considered_late_growth(): void {
		$id = $this->import( array( 'Cedar Foxes' ), 'source-a' )['data']['post_id'];
		$this->assertTrue( EventLineupGrowth::entries( $id )[0]['initial'] );
		$this->assertSame( array(), EventLineupGrowth::by_artist( $id ) );
		$this->import( array( 'Cedar Foxes' ), 'source-a', array( 'event_id' => $id ) );
		$this->assertSame( array(), EventLineupGrowth::by_artist( $id ) );

		$this->import_other_source( $id );

		$entries = array_values( EventLineupGrowth::by_artist( $id ) );
		$this->assertCount( 1, $entries );
		$this->assertSame( array( (int) get_term_by( 'name', 'Maple Owls', 'artist' )->term_id ), $entries[0]['artists'] );
		$this->assertSame( 'source-b', $entries[0]['source'] );
		$this->assertSame( '', $entries[0]['lineup'] );
		$this->assertNotFalse( strtotime( $entries[0]['added_at'] ) );
		$this->assertArrayHasKey( 'flow_id', $entries[0] );
		$this->assertArrayHasKey( 'job_id', $entries[0] );
	}

	public function test_added_terms_of_any_multi_valued_taxonomy_mark_the_event_changed(): void {
		register_taxonomy( 'example_series', 'data_machine_events' );
		$config = array( 'explicit_terms' => array( 'example_series' => array( 'Example Nights' ) ) );
		$id     = $this->import( array( 'Cedar Foxes' ), 'source-a' )['data']['post_id'];
		$event  = array(
			'title'     => 'Cedar Foxes Live',
			'startDate' => self::future_year() . '-06-12',
			'startTime' => '20:00',
			'venue'     => 'Growth Test Hall',
			'performer' => 'Cedar Foxes',
			'source'    => 'source-a',
			'source_id' => 'show-1',
			'event_id'  => $id,
		);
		$this->invoke_upsert( $event, $config );
		$this->assertSame( '', get_post_meta( $id, EventLineupGrowth::CHANGED_META_KEY, true ), 'Not a multi-valued taxonomy yet.' );

		add_filter( 'data_machine_events_multi_valued_taxonomies', static fn( array $taxonomies ): array => array_merge( $taxonomies, array( 'example_series' ) ) );
		$config['explicit_terms']['example_series'][] = 'Second Nights';
		$this->invoke_upsert( $event, $config );
		unregister_taxonomy( 'example_series' );
		$this->assertNotSame( '', get_post_meta( $id, EventLineupGrowth::CHANGED_META_KEY, true ) );
		$this->assertSame( array(), EventLineupGrowth::by_artist( $id ) );
	}

	public function test_record_is_bounded(): void {
		$id = self::factory()->post->create( array( 'post_type' => Event_Post_Type::POST_TYPE ) );
		for ( $i = 1; $i <= EventLineupGrowth::MAX_ENTRIES + 5; $i++ ) {
			EventLineupGrowth::record( $id, array( $i ), array( 'lineup' => str_repeat( 'x', 5000 ) ) );
		}
		$entries = EventLineupGrowth::entries( $id );
		$this->assertCount( EventLineupGrowth::MAX_ENTRIES, $entries );
		$this->assertSame( array( EventLineupGrowth::MAX_ENTRIES + 5 ), end( $entries )['artists'] );
		$this->assertLessThan( 2000, strlen( $entries[0]['lineup'] ) );
	}

	public function test_failed_recording_does_not_change_the_import(): void {
		$id     = $this->import( array( 'Cedar Foxes' ), 'source-a' )['data']['post_id'];
		$broken = static function ( $check, $object_id, $key ) {
			if ( EventLineupGrowth::META_KEY === $key ) {
				throw new \RuntimeException( 'Storage failed.' );
			}
			return $check;
		};
		add_filter( 'update_post_metadata', $broken, 10, 3 );
		$result = $this->import_other_source( $id );
		remove_filter( 'update_post_metadata', $broken, 10 );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'updated', $result['data']['action'] );
		$this->assertEqualsCanonicalizing( array( 'Cedar Foxes', 'Maple Owls' ), $this->artists( $id ) );
		$this->assertSame( array(), EventLineupGrowth::by_artist( $id ) );
	}

	public function test_same_source_withdraws_only_its_proven_artists_and_can_be_undone(): void {
		$id = $this->import( array( 'Cedar Foxes', 'Birch Wrens', 'Quartz Elk' ), 'source-a' )['data']['post_id'];
		$this->import_other_source( $id );
		// A secondary feed independently confirms Quartz Elk.
		$this->import( array( 'Quartz Elk' ), 'source-b', array( 'event_id' => $id ) );
		wp_set_object_terms( $id, array( 'Copper Hare', 'Garnet Lynx' ), 'artist', true );
		$legacy = (int) get_term_by( 'name', 'Copper Hare', 'artist' )->term_id;
		EventLineupGrowth::record( $id, array( $legacy ), array( 'source' => 'source-a' ) );

		$result = $this->import( array( 'Cedar Foxes' ), 'source-a', array( 'event_id' => $id ) );
		$this->assertTrue( $result['success'] );
		$this->assertEqualsCanonicalizing( array( 'Cedar Foxes', 'Copper Hare', 'Garnet Lynx', 'Maple Owls', 'Quartz Elk' ), $this->artists( $id ) );
		$repair = new EventLineupRepair();
		$this->assertSame( array( $id => 'restored' ), $repair->restore( array( $id ) ) );
		$this->import( array( 'Cedar Foxes' ), 'source-a', array( 'event_id' => $id ) );
		$this->assertContains( 'Birch Wrens', $this->artists( $id ) );
	}

	public function test_incomplete_assignment_and_human_ownership_prevent_withdrawals(): void {
		$id = $this->import( array( 'Cedar Foxes', 'Birch Wrens' ), 'source-a' )['data']['post_id'];
		$filter = static fn( $terms, $taxonomy ) => 'artist' === $taxonomy ? array() : $terms;
		add_filter( 'datamachine_taxonomy_assign_value', $filter, 10, 2 );
		$this->import( array( 'Cedar Foxes' ), 'source-a', array( 'event_id' => $id ) );
		remove_filter( 'datamachine_taxonomy_assign_value', $filter, 10 );
		$this->assertContains( 'Birch Wrens', $this->artists( $id ) );

		EventOwnership::markHumanOwned( $id, get_current_user_id() );
		$this->import( array( 'Cedar Foxes' ), 'source-a', array( 'event_id' => $id ) );
		$this->assertContains( 'Birch Wrens', $this->artists( $id ) );
	}

	public function test_missing_billing_and_manually_reattached_terms_are_not_withdrawals(): void {
		$id = $this->import( array( 'Cedar Foxes', 'Birch Wrens' ), 'source-a' )['data']['post_id'];
		$this->import( array( '' ), 'source-a', array( 'event_id' => $id ) );
		$this->assertContains( 'Birch Wrens', $this->artists( $id ) );

		$term = (int) get_term_by( 'name', 'Birch Wrens', 'artist' )->term_id;
		$this->assertTrue( wp_remove_object_terms( $id, $term, 'artist' ) );
		$this->assertNotWPError( wp_set_object_terms( $id, array( $term ), 'artist', true ) );
		$this->import( array( 'Cedar Foxes' ), 'source-a', array( 'event_id' => $id ) );
		$this->assertContains( 'Birch Wrens', $this->artists( $id ) );
	}

	public function test_growth_with_unnamed_artists_is_flagged(): void {
		$id     = $this->event_with_stray();
		$totals = ( new EventLineupCheck() )->run( time() + HOUR_IN_SECONDS );

		$this->assertSame( 1, $totals['flagged'] );
		$this->assertSame( 1, $totals['review_queued'] );
		$this->assertNotEmpty( LineupReviewer::pending( $id ) );
		$this->assertEqualsCanonicalizing( array( 'Cedar Foxes', 'Maple Owls' ), $this->artists( $id ), 'An unclear artist stays.' );
	}

	public function test_normal_lineup_update_is_not_flagged(): void {
		$id = $this->import( array( 'Cedar Foxes' ), 'source-a' )['data']['post_id'];
		$this->import( array( 'Cedar Foxes', 'Birch Wrens' ), 'source-a', array( 'event_id' => $id ) );
		$this->assertCount( 1, EventLineupGrowth::by_artist( $id ) );

		$totals = ( new EventLineupCheck() )->run( time() + HOUR_IN_SECONDS );
		$this->assertSame( 0, $totals['flagged'] );
		$this->assertSame( array(), LineupReviewer::pending( $id ) );
	}
}
