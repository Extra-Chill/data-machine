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
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Steps\LineupReview\LineupReviewer;

require_once __DIR__ . '/EventUpsertTestCase.php';

class EventLineupGrowthTest extends EventUpsertTestCase {

	public function setUp(): void {
		parent::setUp();
		foreach ( array( 'artist', 'festival' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, Event_Post_Type::POST_TYPE );
			}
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

	public function test_only_updates_that_add_artists_are_recorded(): void {
		$id = $this->import( array( 'Cedar Foxes' ), 'source-a' )['data']['post_id'];
		$this->assertSame( array(), EventLineupGrowth::entries( $id ) );
		$this->import( array( 'Cedar Foxes' ), 'source-a', array( 'event_id' => $id ) );
		$this->assertSame( array(), EventLineupGrowth::entries( $id ) );

		$this->import_other_source( $id );

		$entries = EventLineupGrowth::entries( $id );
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
		$this->assertSame( array(), EventLineupGrowth::entries( $id ) );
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
		$this->assertSame( array(), EventLineupGrowth::entries( $id ) );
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
		$this->assertCount( 1, EventLineupGrowth::entries( $id ) );

		$totals = ( new EventLineupCheck() )->run( time() + HOUR_IN_SECONDS );
		$this->assertSame( 0, $totals['flagged'] );
		$this->assertSame( array(), LineupReviewer::pending( $id ) );
	}
}
