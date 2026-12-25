<?php
/**
 * Merging duplicate events keeps the losing event's artists (#4547).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachineEvents\Abilities\MergeEventPostsAbilities;
use DataMachineEvents\Cli\Check\CleanDuplicatesCommand;
use DataMachineEvents\Core\DuplicateDetection\EventMergeHelper;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;

require_once __DIR__ . '/EventUpsertTestCase.php';

class EventMergeArtistsTest extends EventUpsertTestCase {

	private ?\WP_Taxonomy $previous_taxonomy = null;

	public function setUp(): void {
		parent::setUp();
		$this->previous_taxonomy = $GLOBALS['wp_taxonomies']['artist'] ?? null;
		register_taxonomy( 'artist', Event_Post_Type::POST_TYPE, array( 'sort' => true ) );
	}

	public function tearDown(): void {
		if ( $this->previous_taxonomy ) {
			$GLOBALS['wp_taxonomies']['artist'] = $this->previous_taxonomy;
		} else {
			unregister_taxonomy( 'artist' );
		}
		parent::tearDown();
	}

	private function makeEvent( string $title, array $artists, string $content = '' ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
		wp_set_object_terms( $id, $artists, 'artist' );
		return $id;
	}

	/** @return string[] Artist names in billing order. */
	private function artists( int $id ): array {
		return $this->names( ( new EventTaxonomyAssigner() )->orderedPerformerIds( $id )['ids'] );
	}

	/** @return string[] */
	private function names( array $ids ): array {
		return array_map( static fn( int $id ): string => get_term( $id, 'artist' )->name, $ids );
	}

	/** Everything about an event except its artists, URL history, and source links. */
	private function snapshot( int $id ): array {
		clean_post_cache( $id );
		$meta = get_post_meta( $id );
		unset( $meta['_wp_old_slug'] );
		$terms = array();
		foreach ( array_diff( get_object_taxonomies( Event_Post_Type::POST_TYPE ), array( 'artist' ) ) as $taxonomy ) {
			$terms[ $taxonomy ] = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids' ) );
		}
		return array( get_post( $id )->to_array(), $meta, $terms );
	}

	public function test_appends_named_artists_in_order_without_duplicates_or_strays(): void {
		// Lower term IDs than the winner's artists, so only stored order puts them last.
		$loser  = $this->makeEvent(
			'Second Headliner',
			array( 'Second Headliner', 'Stray Orchestra', 'Shared Opener', 'Billed Guest', 'Winner Named', 'Body Act' ),
			'<!-- wp:data-machine-events/event-details {"performer":"Billed Guest"} --><p>With Body Act.</p><!-- /wp:data-machine-events/event-details -->'
		);
		$winner = $this->makeEvent( 'First Headliner with Winner Named', array( 'First Headliner', 'Unnamed Regular', 'Shared Opener' ) );
		$before = $this->snapshot( $winner );

		$result = EventMergeHelper::merge( $winner, $loser );

		$added = array( 'Second Headliner', 'Billed Guest', 'Winner Named', 'Body Act' );
		$this->assertTrue( $result['success'] );
		$this->assertSame( $added, $this->names( $result['added_artist_ids'] ) );
		$this->assertSame( array_merge( array( 'First Headliner', 'Unnamed Regular', 'Shared Opener' ), $added ), $this->artists( $winner ) );
		$this->assertSame( $before, $this->snapshot( $winner ) );
	}

	public function test_stored_source_lineup_of_either_event_supports_an_artist(): void {
		$loser  = $this->makeEvent( 'Winter Gala', array( 'Loser Sourced', 'Winner Sourced', 'Stray Orchestra' ) );
		$winner = $this->makeEvent( 'Winter Gala', array( 'House Trio' ) );
		$jobs   = new Jobs();
		foreach ( array( $loser => 'Loser Sourced', $winner => 'Winner Sourced' ) as $event_id => $name ) {
			$job_id = (int) $jobs->create_job( array( 'pipeline_id' => 1, 'flow_id' => 1 ) );
			$jobs->store_engine_data( $job_id, array( 'event_id' => $event_id, 'performers' => array( $name ) ) );
		}

		$this->assertTrue( EventMergeHelper::merge( $winner, $loser )['success'] );
		$this->assertSame( array( 'House Trio', 'Loser Sourced', 'Winner Sourced' ), $this->artists( $winner ) );
	}

	public function test_human_owned_winner_keeps_its_lineup(): void {
		$loser  = $this->makeEvent( 'Second Headliner', array( 'Second Headliner' ) );
		$winner = $this->makeEvent( 'First Headliner', array( 'First Headliner' ) );
		EventOwnership::markHumanOwned( $winner, 1 );

		$result = EventMergeHelper::merge( $winner, $loser );

		$this->assertTrue( $result['success'] );
		$this->assertSame( array(), $result['added_artist_ids'] );
		$this->assertSame( array( 'First Headliner' ), $this->artists( $winner ) );
	}

	public function test_failed_trash_restores_the_exact_artist_list(): void {
		$loser  = $this->makeEvent( 'Second Headliner', array( 'Second Headliner', 'Opener' ) );
		$winner = $this->makeEvent( 'First Headliner', array( 'First Headliner', 'Opener' ) );
		$during = array();
		$block  = function ( $trash, $post ) use ( $loser, $winner, &$during ) {
			if ( $loser !== $post->ID ) {
				return $trash;
			}
			$during = $this->artists( $winner );
			return false;
		};
		add_filter( 'pre_trash_post', $block, 10, 2 );
		try {
			$result = EventMergeHelper::merge( $winner, $loser );
		} finally {
			remove_filter( 'pre_trash_post', $block, 10 );
		}

		$this->assertFalse( $result['success'] );
		$this->assertSame( array(), $result['added_artist_ids'] );
		$this->assertSame( array( 'First Headliner', 'Opener', 'Second Headliner' ), $during );
		$this->assertSame( array( 'First Headliner', 'Opener' ), $this->artists( $winner ) );
		$this->assertSame( array( 'Second Headliner', 'Opener' ), $this->artists( $loser ) );
	}

	public function test_failed_artist_write_fails_the_merge_and_undoes_it(): void {
		$loser  = $this->makeEvent( 'Second Headliner', array( 'Second Headliner' ) );
		$winner = $this->makeEvent( 'First Headliner', array( 'First Headliner' ) );
		// Drop the new artist right after it is written.
		$drop = static function ( $object_id, $terms, $tt_ids, $taxonomy ) use ( $winner ): void {
			if ( $winner === (int) $object_id && 'artist' === $taxonomy ) {
				wp_remove_object_terms( $winner, 'Second Headliner', 'artist' );
			}
		};
		add_action( 'set_object_terms', $drop, 10, 4 );
		try {
			$result = EventMergeHelper::merge( $winner, $loser );
		} finally {
			remove_action( 'set_object_terms', $drop, 10 );
		}

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'publish', get_post_status( $loser ) );
		$this->assertSame( array( 'First Headliner' ), $this->artists( $winner ) );
		$this->assertSame( array(), get_post_meta( $winner, '_wp_old_slug', false ) );
	}

	public function test_unordered_lineup_gets_no_invented_order(): void {
		$loser  = $this->makeEvent( 'Second Headliner', array( 'Second Headliner' ) );
		$winner = $this->makeEvent( 'First Headliner', array() );
		wp_set_object_terms( $winner, array( 'First Headliner', 'Opener' ), 'artist', true );

		$this->assertTrue( EventMergeHelper::merge( $winner, $loser )['success'] );
		$this->assertEqualsCanonicalizing( array( 'First Headliner', 'Opener', 'Second Headliner' ), $this->artists( $winner ) );
		$this->assertFalse( ( new EventTaxonomyAssigner() )->orderedPerformerIds( $winner )['ordered'] );
	}

	public function test_ability_result_and_log_report_added_artists(): void {
		$loser  = $this->makeEvent( 'Second Headliner', array( 'Second Headliner', 'Stray Orchestra' ) );
		$winner = $this->makeEvent( 'First Headliner', array( 'First Headliner' ) );
		$logged = array();
		$listen = static function ( $level, $message, $context = array() ) use ( &$logged ): void {
			if ( 'Merged event posts.' === $message ) {
				$logged[] = $context;
			}
		};
		add_action( 'datamachine_log', $listen, 10, 3 );
		$result = ( new MergeEventPostsAbilities() )->execute(
			array(
				'winner_post_id' => $winner,
				'loser_post_id'  => $loser,
			)
		);
		remove_action( 'datamachine_log', $listen, 10 );

		$expected = array( (int) get_term_by( 'name', 'Second Headliner', 'artist' )->term_id );
		$this->assertSame( $expected, $result['added_artist_ids'] );
		$this->assertCount( 1, $logged );
		$this->assertSame( $expected, $logged[0]['added_artist_ids'] );
	}

	public function test_clean_duplicates_review_covers_added_artists(): void {
		$loser  = $this->makeEvent( 'Double Bill: First, Second', array( 'Second', 'Stray Orchestra' ) );
		$winner = $this->makeEvent( 'Double Bill: First, Second', array( 'First' ) );
		$group  = array(
			'identity' => 'double-bill',
			'start'    => '2027-12-10 19:00',
			'event_a'  => array( 'id' => $winner, 'title' => 'Double Bill', 'venue' => 'Room' ),
			'event_b'  => array( 'id' => $loser, 'title' => 'Double Bill', 'venue' => 'Room' ),
		);
		$command = new CleanDuplicatesCommand();
		$build   = new \ReflectionMethod( $command, 'build_actions' );
		$apply   = new \ReflectionMethod( $command, 'apply_actions' );

		$actions = $build->invoke( $command, array( $group ) );
		$this->assertSame( 'Second', $actions[0]['add_artists'] );
		$this->assertSame( array( 'First' ), $this->artists( $winner ), 'A dry run must not write.' );

		EventOwnership::markHumanOwned( $winner, 1 );
		$changed = $build->invoke( $command, array( $group ) );
		$this->assertSame( '', $changed[0]['add_artists'] );
		$this->assertNotSame( $actions[0]['candidate_id'], $changed[0]['candidate_id'] );
		EventOwnership::setOwnership( $winner, 'auto' );

		$this->assertSame( 1, $apply->invoke( $command, $actions )['trashed'] );
		$this->assertSame( array( 'First', 'Second' ), $this->artists( $winner ) );
	}
}
