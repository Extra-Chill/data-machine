<?php
/**
 * Performer payload shapes (#4509) and the configurable performer taxonomy (#4510).
 *
 * Without `data_machine_events_performer_taxonomy`, performers are assigned
 * to no taxonomy; with it set to `artist`, the music behavior is unchanged.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\EventPerformers;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;
use DataMachineEvents\Tests\Support\MusicPerformerFilters;

require_once __DIR__ . '/EventUpsertTestCase.php';

class EventPerformersTest extends EventUpsertTestCase {

	/** @var \WP_Taxonomy|null */
	private $previous_artist;

	public function setUp(): void {
		parent::setUp();
		global $wp_taxonomies;
		$this->previous_artist = $wp_taxonomies['artist'] ?? null;
		// EventUpsertTestCase installs the music filters; start from none.
		remove_all_filters( 'data_machine_events_performer_taxonomy' );
		remove_all_filters( 'data_machine_events_split_performers' );
		remove_all_filters( 'data_machine_events_normalize_performer_name' );
		register_taxonomy( 'artist', Event_Post_Type::POST_TYPE );
	}

	public function tearDown(): void {
		global $wp_taxonomies;
		if ( $this->previous_artist ) {
			$wp_taxonomies['artist'] = $this->previous_artist; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		} else {
			unregister_taxonomy( 'artist' );
		}
		parent::tearDown();
	}

	public function test_canonical_and_legacy_shapes_produce_the_same_names(): void {
		$expected = array( 'Top Billing', 'Support' );
		foreach ( array(
			array( 'performers' => $expected ),
			array( 'artist' => $expected ),
			array( 'lineup' => $expected ),
			array( 'artist' => 'Top Billing', 'lineup' => $expected ),
			array( 'headliner' => 'Top Billing', 'lineup' => array( 'Support' ) ),
		) as $payload ) {
			$this->assertSame( $expected, EventPerformers::fromPayload( $payload ) );
		}

		$this->assertSame( array( 'Top Billing' ), EventPerformers::fromPayload( array( 'artist' => 'Top Billing' ) ) );
		$this->assertSame( array( 'Top Billing' ), EventPerformers::fromPayload( array( 'headliner' => 'Top Billing' ) ) );
	}

	public function test_names_are_trimmed_deduplicated_and_not_split(): void {
		$this->assertSame(
			array( 'Band, Inc.', 'Support' ),
			EventPerformers::fromPayload(
				array(
					'performers' => array( ' Band, Inc. ', '', null, 42, 'band, inc.', 'Support' ),
					'artist'     => 'Legacy Name',
					'performer'  => 'Schema Name',
				)
			)
		);
	}

	public function test_empty_canonical_names_fall_back_to_legacy_but_not_schema_performer(): void {
		$this->assertSame( array( 'Legacy' ), EventPerformers::fromPayload( array( 'performers' => array( '' ), 'artist' => 'Legacy' ) ) );
		$this->assertSame( array(), EventPerformers::fromPayload( array( 'performer' => 'Schema Name' ) ) );
	}

	public function test_taxonomy_is_empty_without_filter(): void {
		$this->assertSame( '', EventPerformers::taxonomy() );
		$this->assertSame( '', EventPerformers::selectionKey() );
		$this->assertSame( 'skip', EventPerformers::selection( array( 'taxonomy_artist_selection' => '42' ) ) );
		$this->assertFalse( EventPerformers::isTaxonomy( 'artist' ) );
	}

	public function test_taxonomy_resolves_filtered_slug_and_legacy_selection_key(): void {
		MusicPerformerFilters::install();
		$this->assertSame( 'artist', EventPerformers::taxonomy() );
		$this->assertTrue( EventPerformers::isTaxonomy( 'artist' ) );
		$this->assertSame( 'taxonomy_artist_selection', EventPerformers::selectionKey() );
		$this->assertSame( '42', EventPerformers::selection( array( 'taxonomy_artist_selection' => '42' ) ) );
	}

	public function test_taxonomy_is_empty_when_unregistered_or_detached(): void {
		add_filter( 'data_machine_events_performer_taxonomy', static fn() => 'not_a_taxonomy_' . uniqid() );
		$this->assertSame( '', EventPerformers::taxonomy() );

		remove_all_filters( 'data_machine_events_performer_taxonomy' );
		register_taxonomy( 'detached_performer', 'post' );
		add_filter( 'data_machine_events_performer_taxonomy', static fn() => 'detached_performer' );
		$this->assertSame( '', EventPerformers::taxonomy() );
		unregister_taxonomy( 'detached_performer' );
	}

	public function test_default_split_uses_comma_and_pipe_only(): void {
		$this->assertSame( array( 'A', 'B', 'C' ), EventPerformers::split( 'A | B, C' ) );
		$this->assertSame( array( 'Headliner w/ Opener' ), EventPerformers::split( 'Headliner w/ Opener' ) );
		$this->assertSame( array( 'Headliner / Opener' ), EventPerformers::split( 'Headliner / Opener' ) );
		$this->assertSame( array( 'Vundabar', 'Rohna' ), EventPerformers::split( ' Vundabar ,, | vundabar | Rohna , ' ) );
		$this->assertSame( array(), EventPerformers::split( ' , | ' ) );
	}

	public function test_split_keeps_commas_inside_parentheses(): void {
		$this->assertSame(
			array( 'David Snow (guitar, vocals)', 'Gary Wicks (upright bass)', 'Opening Act' ),
			EventPerformers::split( 'David Snow (guitar, vocals), Gary Wicks (upright bass) | Opening Act' )
		);
	}

	public function test_split_filter_receives_defaults_and_raw(): void {
		$seen = array();
		add_filter(
			'data_machine_events_split_performers',
			static function ( array $names, string $raw ) use ( &$seen ) {
				$seen = array( $names, $raw );
				return array_merge( $names, array( ' ', 'Extra' ) );
			},
			10,
			2
		);
		$this->assertSame( array( 'A', 'B', 'Extra' ), EventPerformers::split( 'A, B' ) );
		$this->assertSame( array( array( 'A', 'B' ), 'A, B' ), $seen );
	}

	public function test_normalize_name_defaults_to_identity(): void {
		$name = 'Gavin Hamilton ' . uniqid();
		wp_insert_term( $name, 'artist' );
		$this->assertSame( $name . ' & Friends', EventPerformers::normalizeName( $name . ' & Friends', '' ) );
		$this->assertSame( array( $name . ' & Friends' ), ( new EventTaxonomyAssigner() )->normalizePerformers( array( $name . ' & Friends' ) ) );
	}

	public function test_assign_performers_is_noop_without_taxonomy(): void {
		$post_id = self::factory()->post->create( array( 'post_type' => Event_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$result  = ( new EventTaxonomyAssigner() )->assignPerformers( $post_id, array( 'Nobody ' . uniqid() ), 'skip', new \DataMachine\Core\WordPress\TaxonomyHandler() );
		$this->assertNull( $result );
		$this->assertSame( array(), wp_get_object_terms( $post_id, 'artist', array( 'fields' => 'ids' ) ) );
		$this->assertSame( array( 'ids' => array(), 'ordered' => false ), ( new EventTaxonomyAssigner() )->orderedPerformerIds( $post_id ) );
	}

	public function test_upsert_without_filter_assigns_no_performer_terms(): void {
		$name   = 'Unassigned Performer ' . uniqid();
		$result = $this->invoke_upsert(
			array(
				'title'     => 'No Performer Taxonomy ' . uniqid(),
				'venue'     => 'No Performer Venue ' . uniqid(),
				'startDate' => '2027-09-20',
				'startTime' => '19:00',
				'performer' => $name . ' | Second Act',
			)
		);
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( array(), wp_get_post_terms( (int) $result['data']['post_id'], 'artist', array( 'fields' => 'ids' ) ) );
		$this->assertEmpty( term_exists( $name, 'artist' ) );
	}

	public function test_upsert_creates_plain_terms_and_preserves_display_credits(): void {
		MusicPerformerFilters::install();
		$this->assertNotWPError( wp_insert_term( 'Bass', 'artist' ) );
		$billing = 'David Snow (guitar, vocals), Gary Wicks (bass)';
		$result  = $this->invoke_upsert(
			array(
				'title'     => 'Credited Performers ' . uniqid(),
				'venue'     => 'Performer Credits Venue ' . uniqid(),
				'startDate' => '2027-09-21',
				'startTime' => '19:00',
				'performer' => $billing,
			)
		);
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$post_id = (int) $result['data']['post_id'];
		$this->assertEqualsCanonicalizing( array( 'David Snow', 'Gary Wicks' ), wp_get_post_terms( $post_id, 'artist', array( 'fields' => 'names' ) ) );
		$blocks = array_column( parse_blocks( get_post( $post_id )->post_content ), 'attrs', 'blockName' );
		$this->assertSame( $billing, $blocks['data-machine-events/event-details']['performer'] );
	}

	public function test_upsert_with_filter_assigns_split_artists(): void {
		MusicPerformerFilters::install();
		$name   = 'Assigned Performer ' . uniqid();
		$result = $this->invoke_upsert(
			array(
				'title'     => 'Artist Performer Taxonomy ' . uniqid(),
				'venue'     => 'Artist Performer Venue ' . uniqid(),
				'startDate' => '2027-09-21',
				'startTime' => '19:00',
				'performer' => $name . ' w/ Second Act',
			)
		);
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertEqualsCanonicalizing(
			array( $name, 'Second Act' ),
			wp_get_post_terms( (int) $result['data']['post_id'], 'artist', array( 'fields' => 'names' ) )
		);
	}
}
