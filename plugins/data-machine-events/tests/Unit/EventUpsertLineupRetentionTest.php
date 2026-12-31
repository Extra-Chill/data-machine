<?php
/**
 * Regression coverage for cumulative event lineups on re-import.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;

require_once __DIR__ . '/EventUpsertTestCase.php';

/** Tests that re-imports retain accumulated event terms. */
class EventUpsertLineupRetentionTest extends EventUpsertTestCase {

	/** Register the lineup taxonomies used by these tests. */
	public function setUp(): void {
		parent::setUp();
		foreach ( array( 'artist', 'example_series' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, Event_Post_Type::POST_TYPE );
			}
		}
		add_filter( 'data_machine_events_multi_valued_taxonomies', static fn( array $taxonomies ): array => array_merge( $taxonomies, array( 'example_series' ) ) );
	}

	/** Leave no example taxonomy behind. */
	public function tearDown(): void {
		unregister_taxonomy( 'example_series' );
		parent::tearDown();
	}

	/**
	 * Build a canonical import.
	 *
	 * @return array Event parameters.
	 */
	private function event_parameters(): array {
		return array(
			'title'          => 'Lineup Retention Show',
			'startDate'      => '2027-10-31',
			'startTime'      => '13:00',
			'venue'          => 'Lineup Retention Venue',
			'performer'      => 'Original Artist',
			'example_series' => 'Original Series',
			'description'    => 'Show description',
		);
	}

	/**
	 * Use extracted terms rather than fixed pipeline selections.
	 *
	 * @return array Handler configuration.
	 */
	private function taxonomy_config(): array {
		return array(
			'taxonomy_artist_selection'         => 'ai_decides',
			'taxonomy_example_series_selection' => 'ai_decides',
		);
	}

	/** Smaller incoming lineups must not replace accumulated terms. */
	public function test_existing_event_keeps_lineup_and_adds_incoming_terms(): void {
		$parameters = $this->event_parameters();
		$created    = $this->invoke_upsert( $parameters, $this->taxonomy_config() );
		$post_id    = $created['data']['post_id'];
		wp_set_object_terms( $post_id, 'Manual Artist', 'artist', true );

		$parameters['event_id']       = $post_id;
		$parameters['performer']      = 'New Artist';
		$parameters['example_series'] = 'New Series';
		$parameters['description']    = 'Updated description';
		$result                       = $this->invoke_upsert( $parameters, $this->taxonomy_config() );

		$this->assertSame( $post_id, $result['data']['post_id'] );
		$this->assertSame( 'updated', $result['data']['action'] );
		$this->assertEqualsCanonicalizing( array( 'Original Artist', 'Manual Artist', 'New Artist' ), wp_get_post_terms( $post_id, 'artist', array( 'fields' => 'names' ) ) );
		$this->assertEqualsCanonicalizing( array( 'Original Series', 'New Series' ), wp_get_post_terms( $post_id, 'example_series', array( 'fields' => 'names' ) ) );
	}

	/** Unchanged content still reconciles taxonomy without losing manual terms. */
	public function test_no_change_reimport_keeps_manually_added_lineup(): void {
		$parameters = $this->event_parameters();
		$created    = $this->invoke_upsert( $parameters, $this->taxonomy_config() );
		$post_id    = $created['data']['post_id'];
		wp_set_object_terms( $post_id, 'Manual Artist', 'artist', true );
		wp_set_object_terms( $post_id, 'Manual Series', 'example_series', true );

		$parameters['event_id'] = $post_id;
		$result                 = $this->invoke_upsert( $parameters, $this->taxonomy_config() );

		$this->assertSame( 'no_change', $result['data']['action'] );
		$this->assertEqualsCanonicalizing( array( 'Original Artist', 'Manual Artist' ), wp_get_post_terms( $post_id, 'artist', array( 'fields' => 'names' ) ) );
		$this->assertEqualsCanonicalizing( array( 'Original Series', 'Manual Series' ), wp_get_post_terms( $post_id, 'example_series', array( 'fields' => 'names' ) ) );
	}

	/** Fresh creates must not inherit unrelated artist terms. */
	public function test_new_event_gets_exactly_incoming_terms(): void {
		wp_insert_term( 'Unrelated Artist', 'artist' );
		$result  = $this->invoke_upsert( $this->event_parameters(), $this->taxonomy_config() );
		$post_id = $result['data']['post_id'];

		$this->assertSame( 'created', $result['data']['action'] );
		$this->assertSame( array( 'Original Artist' ), wp_get_post_terms( $post_id, 'artist', array( 'fields' => 'names' ) ) );
		$this->assertSame( array( 'Original Series' ), wp_get_post_terms( $post_id, 'example_series', array( 'fields' => 'names' ) ) );
	}

	/** A long bill tags every artist even without an artist selection (#3934). */
	public function test_lineup_string_tags_every_artist_without_selection(): void {
		$parameters              = $this->event_parameters();
		$parameters['performer'] = "Fitz and the Tantrums | Plain White T's | Vundabar, Beach Weather | Hotel Fiction | Dani Rucker | Rohna";
		$result                  = $this->invoke_upsert( $parameters, array() );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertEqualsCanonicalizing(
			array( 'Fitz and the Tantrums', "Plain White T's", 'Vundabar', 'Beach Weather', 'Hotel Fiction', 'Dani Rucker', 'Rohna' ),
			array_map( 'html_entity_decode', wp_get_post_terms( $result['data']['post_id'], 'artist', array( 'fields' => 'names' ) ) )
		);
	}

	/** An explicit skip selection still tags the payload lineup (#3934). */
	public function test_skip_selection_still_tags_lineup(): void {
		$parameters              = $this->event_parameters();
		$parameters['performer'] = 'Deerhoof, Sol, Iron Lung, J.R.C.G.';
		$result                  = $this->invoke_upsert( $parameters, array( 'taxonomy_artist_selection' => 'skip' ) );

		$this->assertEqualsCanonicalizing( array( 'Deerhoof', 'Sol', 'Iron Lung', 'J.R.C.G.' ), wp_get_post_terms( $result['data']['post_id'], 'artist', array( 'fields' => 'names' ) ) );
	}

	/** A pre-selected artist is merged with the payload lineup, not replacing it. */
	public function test_explicit_selection_is_merged_with_lineup(): void {
		$selected                = wp_insert_term( 'Pipeline Artist', 'artist' );
		$parameters              = $this->event_parameters();
		$parameters['performer'] = 'Lineup One | Lineup Two';
		$result                  = $this->invoke_upsert( $parameters, array( 'taxonomy_artist_selection' => (string) $selected['term_id'] ) );

		$this->assertEqualsCanonicalizing( array( 'Pipeline Artist', 'Lineup One', 'Lineup Two' ), wp_get_post_terms( $result['data']['post_id'], 'artist', array( 'fields' => 'names' ) ) );
	}

	/** Updates without an artist selection keep previously retained artists. */
	public function test_update_without_selection_keeps_retained_artists(): void {
		$parameters = $this->event_parameters();
		$created    = $this->invoke_upsert( $parameters, array() );
		$post_id    = $created['data']['post_id'];
		wp_set_object_terms( $post_id, 'Manual Artist', 'artist', true );

		$parameters['event_id']    = $post_id;
		$parameters['performer']   = 'New Artist | Second New Artist';
		$parameters['description'] = 'Updated description';
		$result                    = $this->invoke_upsert( $parameters, array() );

		$this->assertSame( 'updated', $result['data']['action'] );
		$this->assertEqualsCanonicalizing( array( 'Original Artist', 'Manual Artist', 'New Artist', 'Second New Artist' ), wp_get_post_terms( $post_id, 'artist', array( 'fields' => 'names' ) ) );
	}

	/** @return string[] Decoded artist names of an event. */
	private function artist_names( int $post_id ): array {
		return array_map( 'html_entity_decode', wp_get_post_terms( $post_id, 'artist', array( 'fields' => 'names' ) ) );
	}

	/** An import reuses an artist spelled with another connector, apostrophe or dash (#4690). */
	public function test_import_reuses_artists_with_another_spelling(): void {
		$existing = array( 'Max Goldschmid & the Century Room house band', "Guns N' Roses", 'Jay-Z' );
		foreach ( $existing as $index => $name ) {
			// An unrelated slug, so only the name can match.
			$this->assertNotWPError( wp_insert_term( $name, 'artist', array( 'slug' => 'spelling-act-' . $index ) ) );
		}
		$billing    = 'Max Goldschmid and the Century Room house band | Guns N’ Roses | Jay–Z';
		$normalized = ( new EventTaxonomyAssigner() )->normalizePerformers( $billing );
		$this->assertContainsOnly( 'int', $normalized, true, 'The identity path resolves the existing terms.' );

		$parameters              = $this->event_parameters();
		$parameters['performer'] = $billing;
		$result                  = $this->invoke_upsert( $parameters, array() );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertEqualsCanonicalizing( $existing, $this->artist_names( $result['data']['post_id'] ) );
		$this->assertEqualsCanonicalizing( $normalized, wp_get_post_terms( $result['data']['post_id'], 'artist', array( 'fields' => 'ids' ) ) );
	}

	/** Two spellings of a new name on one bill make one artist (#4690). */
	public function test_two_spellings_on_one_bill_make_one_artist(): void {
		$parameters              = $this->event_parameters();
		$parameters['performer'] = 'Salt & Stone | Salt and Stone';
		$result                  = $this->invoke_upsert( $parameters, array() );

		$this->assertSame( array( 'Salt & Stone' ), $this->artist_names( $result['data']['post_id'] ) );
	}

	/** "The", initials and dots still tell artists apart (#4690). */
	public function test_import_keeps_other_name_differences_apart(): void {
		foreach ( array( 'The Haunt', 'moe.', 'SiM' ) as $name ) {
			$this->assertNotWPError( wp_insert_term( $name, 'artist' ) );
		}
		$parameters              = $this->event_parameters();
		$parameters['performer'] = 'Haunt | M.O.E | S.I.M';
		$result                  = $this->invoke_upsert( $parameters, array() );

		$this->assertEqualsCanonicalizing( array( 'Haunt', 'M.O.E', 'S.I.M' ), $this->artist_names( $result['data']['post_id'] ) );
	}
}
