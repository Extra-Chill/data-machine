<?php
/**
 * Lineup billing order persists through core term_order (#3989).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\WordPress\TermAliases;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;

require_once __DIR__ . '/EventUpsertTestCase.php';

class EventArtistOrderTest extends EventUpsertTestCase {

	/** @var \WP_Taxonomy|null */
	private $previous_artist;

	public function setUp(): void {
		parent::setUp();
		global $wp_taxonomies;
		$this->previous_artist = $wp_taxonomies['artist'] ?? null;
		register_taxonomy( 'artist', 'data_machine_events', array( 'sort' => true ) );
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

	private function event( array $artists, int $event_id = 0 ): array {
		$event = array(
			'title'     => 'Lineup Order Show',
			'venue'     => 'Order Test Hall',
			'startDate' => self::future_year() . '-09-10',
			'startTime' => '19:00',
			'artist'    => $artists,
		);
		if ( $event_id > 0 ) {
			$event['event_id'] = $event_id;
		}
		return $event;
	}

	/** @return string[] */
	private function ordered_names( int $post_id ): array {
		return wp_get_object_terms(
			$post_id,
			'artist',
			array(
				'orderby' => 'term_order',
				'fields'  => 'names',
			)
		);
	}

	/** @return int[] */
	private function term_orders( int $post_id ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT tr.term_order FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = 'artist' ORDER BY tr.term_order",
					$post_id
				)
			)
		);
	}

	public function test_create_stores_lineup_billing_order(): void {
		$result = $this->invoke_upsert( $this->event( array( 'Order Alpha', 'Order Bravo', 'Order Charlie' ) ) );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$post_id = (int) $result['data']['post_id'];
		$this->assertSame( array( 'Order Alpha', 'Order Bravo', 'Order Charlie' ), $this->ordered_names( $post_id ) );
		$this->assertSame( array( 1, 2, 3 ), $this->term_orders( $post_id ) );
	}

	public function test_performers_array_tags_the_ordered_bill_without_splitting_names(): void {
		$event = $this->event( array() );
		unset( $event['artist'] );
		$event['performers'] = array( 'Top Billing, Inc.', 'Opening Act' );
		$event['performer']  = 'Schema Display Name';

		$result = $this->invoke_upsert( $event );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( $event['performers'], $this->ordered_names( (int) $result['data']['post_id'] ) );
	}

	public function test_whole_string_billing_alias_wins_before_splitting_and_keeps_display_billing(): void {
		$billing = 'Top Billing, With Friends';
		$target  = wp_insert_term( 'Top Billing', 'artist' );
		$this->assertNotWPError( $target );
		$this->assertNotWPError( wp_insert_term( $billing, 'artist' ) );
		$this->assertNotWPError( TermAliases::add( 'artist', (int) $target['term_id'], $billing ) );

		$event              = $this->event( array() );
		$event['artist']    = $billing;
		$event['performer'] = $billing;
		$event['lineup']    = array( 'Opening Act', 'Top Billing' );
		$result             = $this->invoke_upsert( $event );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$post_id = (int) $result['data']['post_id'];
		$this->assertSame( array( 'Top Billing', 'Opening Act' ), $this->ordered_names( $post_id ) );
		$this->assertNull( term_exists( 'With Friends', 'artist' ) );
		$blocks = parse_blocks( get_post( $post_id )->post_content );
		$blocks = array_column( $blocks, 'attrs', 'blockName' );
		$this->assertSame( $billing, $blocks['data-machine-events/event-details']['performer'] );
	}

	public function test_unaliased_ampersand_billing_is_not_split(): void {
		$this->assertSame( array( 'A & B' ), ( new EventTaxonomyAssigner() )->normalizePerformers( 'A & B' ) );
	}

	public function test_structured_performer_aliases_win_before_normalization(): void {
		$target = wp_insert_term( 'Top Billing', 'artist' );
		$this->assertNotWPError( $target );
		$this->assertNotWPError( TermAliases::add( 'artist', (int) $target['term_id'], 'Top Billing, With Friends' ) );
		$rename = static fn( $name ) => 'Top Billing, With Friends' === $name ? 'Wrong Normalized Name' : $name;
		add_filter( 'data_machine_events_normalize_performer_name', $rename );

		try {
			$event               = $this->event( array() );
			$event['performers'] = array( 'Top Billing, With Friends', 'A & B', 'Top Billing' );
			$result              = $this->invoke_upsert( $event );
		} finally {
			remove_filter( 'data_machine_events_normalize_performer_name', $rename );
		}

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$post_id = (int) $result['data']['post_id'];
		$this->assertSame( array( 'Top Billing', 'A & B' ), array_map( 'html_entity_decode', $this->ordered_names( $post_id ) ) );
		$this->assertNull( term_exists( 'Wrong Normalized Name', 'artist' ) );
		$this->assertSame( array( 1, 2 ), $this->term_orders( $post_id ) );
	}

	/** @dataProvider redundant_billing_cases */
	public function test_redundant_joined_billing_is_never_created( string $display, string $joined, array $acts ): void {
		$event              = $this->event( array() );
		$event['performer'] = $display;
		$event['lineup']    = $acts;
		if ( $joined !== $display ) {
			$event['artist'] = $joined;
		}

		$result = $this->invoke_upsert( $event );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$post_id = (int) $result['data']['post_id'];
		$this->assertSame( $acts, array_map( 'html_entity_decode', $this->ordered_names( $post_id ) ) );
		$this->assertNull( term_exists( $joined, 'artist' ) );
		$blocks = array_column( parse_blocks( get_post( $post_id )->post_content ), 'attrs', 'blockName' );
		$this->assertSame( $display, $blocks['data-machine-events/event-details']['performer'] );
	}

	public static function redundant_billing_cases(): array {
		return array(
			'Saxsquatch' => array( 'Saxsquatch with MOLLYWATER', 'Saxsquatch with MOLLYWATER', array( 'Saxsquatch', 'MOLLYWATER' ) ),
			'Divided Sky' => array( 'Divided Sky & SongsByWeen', 'Divided Sky; SongsByWeen', array( 'Divided Sky', 'SongsByWeen' ) ),
			'Pepper' => array( 'Pepper & Tunnel Vision', 'Pepper & Tunnel Vision', array( 'Pepper', 'Tunnel Vision' ) ),
			'Twiddle' => array( 'Twiddle and Sqwerv', 'Twiddle and Sqwerv', array( 'Twiddle', 'Sqwerv' ) ),
			'three acts with separators inside names' => array( 'Shared Bill', 'HALL &amp; OATES; AC/DC w/ O’Jay–Z', array( 'AC/DC', "O'Jay-Z", 'Hall and Oates' ) ),
		);
	}

	public function test_structured_bill_keeps_single_acts_without_separately_billed_parts(): void {
		foreach ( array( 'Earth', 'Wind', 'Fire', 'Gillian Welch', 'David Rawlings' ) as $unbilled ) {
			$this->assertNotWPError( wp_insert_term( $unbilled, 'artist' ) );
		}
		$acts                = array( 'Earth, Wind & Fire', 'Gillian Welch & David Rawlings', 'Earth' );
		$event               = $this->event( array() );
		$event['performers'] = array_merge( array( 'Earth, Wind & Fire / Earth' ), $acts );

		$result = $this->invoke_upsert( $event );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( $acts, array_map( 'html_entity_decode', $this->ordered_names( (int) $result['data']['post_id'] ) ) );
		$this->assertNull( term_exists( 'Earth, Wind & Fire / Earth', 'artist' ) );
	}

	public function test_existing_spelling_variant_does_not_keep_a_joined_name_on_the_bill(): void {
		$existing = wp_insert_term( 'Jay-Z & Opening Act', 'artist', array( 'slug' => 'legacy-double-bill' ) );
		$this->assertNotWPError( $existing );
		$event               = $this->event( array() );
		$event['performers'] = array( 'Jay–Z and Opening Act', 'Opening Act', 'Jay-Z' );

		$result = $this->invoke_upsert( $event );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( array( 'Opening Act', 'Jay-Z' ), $this->ordered_names( (int) $result['data']['post_id'] ) );
		$this->assertNotNull( term_exists( (int) $existing['term_id'], 'artist' ) );
	}

	public function test_bill_preserves_aliased_and_explicit_joined_performers(): void {
		$alias_target = wp_insert_term( 'Special Duo', 'artist' );
		$explicit     = wp_insert_term( 'Act One with Act Two', 'artist' );
		$this->assertNotWPError( $alias_target );
		$this->assertNotWPError( $explicit );
		$this->assertNotWPError( TermAliases::add( 'artist', (int) $alias_target['term_id'], 'Act One feat. Act Two' ) );
		$event = $this->event( array( 'Act One feat. Act Two', (int) $explicit['term_id'], 'Act One', 'Act Two' ) );

		$result = $this->invoke_upsert( $event );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( array( 'Special Duo', 'Act One with Act Two', 'Act One', 'Act Two' ), $this->ordered_names( (int) $result['data']['post_id'] ) );
	}

	public function test_update_keeps_existing_order_and_appends_new_artists(): void {
		$created = $this->invoke_upsert( $this->event( array( 'Order Alpha', 'Order Bravo', 'Order Charlie' ) ) );
		$this->assertTrue( $created['success'], wp_json_encode( $created ) );
		$post_id = (int) $created['data']['post_id'];

		$updated = $this->invoke_upsert( $this->event( array( 'Order Delta', 'Order Alpha' ), $post_id ) );

		$this->assertTrue( $updated['success'], wp_json_encode( $updated ) );
		$this->assertSame( array( 'Order Alpha', 'Order Bravo', 'Order Charlie', 'Order Delta' ), $this->ordered_names( $post_id ) );
		$this->assertNotContains( 0, $this->term_orders( $post_id ) );
	}

	public function test_preselected_artist_follows_the_lineup(): void {
		$this->assertNotWPError( wp_insert_term( 'Order Xray', 'artist' ) );

		$result = $this->invoke_upsert(
			$this->event( array( 'Order Alpha', 'Order Bravo', 'Order Charlie' ) ),
			array( 'taxonomy_artist_selection' => 'Order Xray' )
		);

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$post_id = (int) $result['data']['post_id'];
		$this->assertSame( array( 'Order Alpha', 'Order Bravo', 'Order Charlie', 'Order Xray' ), $this->ordered_names( $post_id ) );
		$this->assertNotContains( 0, $this->term_orders( $post_id ) );
	}

	public function test_legacy_unordered_lineup_is_led_by_incoming_billing(): void {
		$post_id = self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) );
		wp_set_object_terms( $post_id, array( 'Order Bravo' ), 'artist', true );
		wp_set_object_terms( $post_id, array( 'Order Charlie' ), 'artist', true );
		$this->assertSame( array( 0, 0 ), $this->term_orders( $post_id ) );

		$result = $this->invoke_upsert( $this->event( array( 'Order Alpha' ), $post_id ) );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$names = $this->ordered_names( $post_id );
		$this->assertSame( 'Order Alpha', $names[0] );
		$this->assertEqualsCanonicalizing( array( 'Order Alpha', 'Order Bravo', 'Order Charlie' ), $names );
		$this->assertNotContains( 0, $this->term_orders( $post_id ) );
	}
}
