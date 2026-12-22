<?php
/**
 * Event taxonomy link normalization and ability tests.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Tests\Support\MusicPerformerFilters;
use DataMachineEvents\Abilities\FilterAbilities;
use DataMachineEvents\Abilities\VenueAbilities;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\TermLinks;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/Support/MusicPerformerFilters.php';

class TermLinksTest extends WP_UnitTestCase {
	private int $term_id;

	public function set_up(): void {
		parent::set_up();
		MusicPerformerFilters::install();
		if ( ! taxonomy_exists( 'artist' ) ) {
			register_taxonomy( 'artist', Event_Post_Type::POST_TYPE );
		}
		register_taxonomy_for_object_type( 'artist', Event_Post_Type::POST_TYPE );
		$this->term_id = self::factory()->term->create( array( 'taxonomy' => 'artist' ) );
	}

	private function input( array $links ): array {
		return array( 'taxonomy' => 'artist', 'term_id' => $this->term_id, 'links' => $links );
	}

	public function test_normalizes_urls_for_default_platforms(): void {
		foreach ( array(
			'website'     => 'example.org/about',
			'spotify'     => 'WWW.OPEN.SPOTIFY.COM/artist/example',
			'apple_music' => 'music.apple.com/us/artist/example',
			'bandcamp'    => 'theband.bandcamp.com/album/example',
			'soundcloud'  => 'on.soundcloud.com/example',
			'youtube'     => 'youtu.be/example',
			'tiktok'      => 'www.tiktok.com/@example',
			'facebook'    => 'fb.com/example',
			'x'           => 'twitter.com/example',
		) as $platform => $url ) {
			$this->assertSame( 'https://' . $url, TermLinks::normalize( $platform, ' ' . $url . ' ' ) );
		}
		$this->assertSame( 'https://m.youtube.com/example', TermLinks::normalize( 'youtube', 'http://m.youtube.com/example' ) );
		$this->assertSame( 'http://example.org', TermLinks::normalize( 'website', 'http://example.org' ) );
		$this->assertSame( '', TermLinks::normalize( 'spotify', '' ) );
	}

	public function test_rejects_invalid_urls(): void {
		foreach ( array(
			array( 'spotify', 'https://open.spotify.com.example.org/artist/example' ),
			array( 'spotify', 'https://open.spotify.com%0A/artist/example' ),
			array( 'bandcamp', 'https://not-bandcamp.com' ),
			array( 'website', 'javascript:alert(1)' ),
			array( 'website', 'ftp://example.org' ),
			array( 'website', 'https://user:pass@example.org' ),
			array( 'website', 'http://localhost:8080' ),
			array( 'website', 'http://127.0.0.1' ),
			array( 'website', 'http://[::1]' ),
			array( 'website', 'http://192.168.1.1' ),
			array( 'spotify', array() ),
		) as list( $platform, $url ) ) {
			$result = TermLinks::normalize( $platform, $url );
			$this->assertWPError( $result );
			$this->assertSame( 400, $result->get_error_data()['status'] );
		}
	}

	public function test_filtered_platform_and_validated_reads(): void {
		$filter = static function ( array $platforms ): array {
			$platforms['custom'] = array( 'media.example.org' );
			return $platforms;
		};
		add_filter( 'datamachine_events_term_link_platforms', $filter );
		try {
			update_term_meta(
				$this->term_id,
				'links',
				array( 'custom' => 'media.example.org/id', 'spotify' => 'example.org', 'youtube' => '', 'unknown' => 'example.org' )
			);
			$this->assertSame( array( 'custom' => 'https://media.example.org/id' ), TermLinks::read( $this->term_id ) );
		} finally {
			remove_filter( 'datamachine_events_term_link_platforms', $filter );
		}
	}

	public function test_partial_update_clears_only_requested_keys_and_routes_instagram(): void {
		$ability = new VenueAbilities();
		$result  = $ability->executeSetTermLinks( $this->input( array( 'spotify' => 'open.spotify.com/artist/one', 'x' => 'x.com/example', 'instagram' => '@Example.Name' ) ) );
		$this->assertNotWPError( $result );
		$this->assertSame( 'example.name', get_term_meta( $this->term_id, 'instagram', true ) );
		$this->assertSame( 'example.name', $result['instagram'] );
		$this->assertSame( 'artist', $result['taxonomy'] );
		$this->assertSame( $this->term_id, $result['term_id'] );
		$this->assertSame( array( 'spotify' => 'https://open.spotify.com/artist/one', 'x' => 'https://x.com/example' ), get_term_meta( $this->term_id, 'links', true ) );

		$result = $ability->executeSetTermLinks( $this->input( array( 'spotify' => '' ) ) );
		$this->assertNotWPError( $result );
		$this->assertSame( array( 'x' => 'https://x.com/example' ), (array) $result['links'] );
		$this->assertSame( 'example.name', $result['instagram'] );

		$result = $ability->executeSetTermLinks( $this->input( array( 'x' => '', 'instagram' => '' ) ) );
		$this->assertNotWPError( $result );
		$this->assertSame( '', $result['instagram'] );
		$this->assertSame( '{}', wp_json_encode( $result['links'] ) );
		$this->assertFalse( metadata_exists( 'term', $this->term_id, 'links' ) );
	}

	public function test_invalid_patch_does_not_write_any_field(): void {
		$stored = array( 'spotify' => 'https://open.spotify.com/artist/one' );
		update_term_meta( $this->term_id, 'links', $stored );
		update_term_meta( $this->term_id, 'instagram', 'original' );
		$ability = new VenueAbilities();
		foreach ( array( array( 'unknown' => '' ), array( 'youtube' => 'https://example.org' ) ) as $invalid ) {
			$result = $ability->executeSetTermLinks( $this->input( array( 'instagram' => '@Changed', 'spotify' => '' ) + $invalid ) );
			$this->assertWPError( $result );
			$this->assertSame( 400, $result->get_error_data()['status'] );
			$this->assertSame( $stored, get_term_meta( $this->term_id, 'links', true ) );
			$this->assertSame( 'original', get_term_meta( $this->term_id, 'instagram', true ) );
		}
	}

	public function test_registered_ability_denies_subscriber_and_allows_editor(): void {
		$ability = wp_get_ability( 'data-machine-events/set-term-links' );
		$this->assertNotNull( $ability );
		$input            = $this->input( array( 'spotify' => 'open.spotify.com/artist/one' ) );
		$input['links']   = (object) $input['links'];
		$input['term_id'] = (string) $input['term_id'];
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $ability->check_permissions( $input ) );
		$this->assertWPError( $ability->execute( $input ) );
		$this->assertSame( array(), TermLinks::read( $this->term_id ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $ability->check_permissions( $input ) );
		$this->assertNotWPError( $ability->execute( $input ) );
		$this->assertSame( array( 'spotify' => 'https://open.spotify.com/artist/one' ), TermLinks::read( $this->term_id ) );
	}

	public function test_links_are_exposed_by_events_by_term_and_filter_options(): void {
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		register_taxonomy_for_object_type( 'artist', Event_Post_Type::POST_TYPE );
		$links = array( 'spotify' => 'https://open.spotify.com/artist/one' );
		update_term_meta( $this->term_id, 'links', $links );
		$post_id = self::factory()->post->create( array( 'post_type' => Event_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$day     = ( new \DateTimeImmutable( current_time( 'mysql' ) ) )->modify( '+1 day' )->format( 'Y-m-d' );
		$this->assertTrue( EventDatesTable::upsert( $post_id, $day . ' 20:00:00', $day . ' 22:00:00' ) );
		wp_set_object_terms( $post_id, array( $this->term_id ), 'artist' );

		$ability = wp_get_ability( 'data-machine-events/events-by-term' );
		$this->assertNotNull( $ability );
		$schema = $ability->get_output_schema();
		$this->assertSame( 'object', $schema['properties']['links']['type'] );
		$result = $ability->execute( array( 'taxonomy' => 'artist', 'term_id' => $this->term_id ) );
		$this->assertNotWPError( $result );
		$this->assertSame( $links, (array) $result['links'] );

		$filters = ( new FilterAbilities() )->executeGetFilterOptions( array( 'archive_taxonomy' => 'artist', 'archive_term_id' => $this->term_id ) );
		$terms   = array_column( FilterAbilities::flatten_hierarchy( $filters['taxonomies']['artist']['terms'] ?? array() ), null, 'term_id' );
		$this->assertArrayHasKey( $this->term_id, $terms );
		$this->assertSame( $links, (array) $terms[ $this->term_id ]['links'] );
	}
}
