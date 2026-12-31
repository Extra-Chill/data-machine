<?php
/**
 * EventUpdateAbilities tests.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Tests\Support\MusicPerformerFilters;

require_once dirname( __DIR__ ) . '/Support/CommittedFixtureCleanup.php';

use DataMachineEvents\Abilities\EventUpdateAbilities;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\EventSchemaProvider;
use DataMachineEvents\Core\Promoter_Taxonomy;
use DataMachineEvents\Core\Venue_Taxonomy;
use WP_Error;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/Support/MusicPerformerFilters.php';

class EventUpdateAbilitiesTest extends WP_UnitTestCase {

	use \DataMachineEvents\Tests\Support\CommittedFixtureCleanup;

	private EventUpdateAbilities $ability;

	public function setUp(): void {
		parent::setUp();
		MusicPerformerFilters::install();
		// A fresh install points the privacy policy at post ID 3; recycled test
		// IDs can land an event there, which core then refuses to let editors edit.
		update_option( 'wp_page_for_privacy_policy', 0 );
		$this->trackCommittedFixtures();

		$this->registerEventObjects();
		$this->ability = new EventUpdateAbilities();
	}

	public function tearDown(): void {
		$this->deleteCommittedFixtures();
		remove_all_filters( 'datamachine_events_update_source_event_permission' );
		remove_all_filters( 'datamachine_events_before_event_update_persistence' );
		remove_all_actions( 'datamachine_events_after_event_update_persistence' );
		remove_all_filters( 'wp_insert_post_empty_content' );
		$this->registerEventObjects();
		parent::tearDown();
	}

	public function test_listing_fields_update_past_event_and_batch(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		register_taxonomy( 'artist', Event_Post_Type::POST_TYPE );
		$artist = self::factory()->term->create( array( 'taxonomy' => 'artist' ) );
		$old_artist = self::factory()->term->create( array( 'taxonomy' => 'artist' ) );
		$image = $this->makeImage();
		$event = $this->makeEvent();
		wp_set_object_terms( $event, array( $old_artist ), 'artist' );
		$this->ability->executeUpdateEvent( array( 'event' => $event, 'startDate' => '2020-01-01', 'endDate' => '2020-01-01' ) );
		$changes = array( 'event' => $event, 'title' => "Wednesday's lineup", 'featuredImage' => $image, 'artists' => array( $artist ) );
		$result = $this->ability->executeUpdateEvent( $changes );
		$this->assertSame( 'updated', $result['results'][0]['status'] );
		$this->assertSame( "Wednesday's lineup", get_post( $event )->post_title );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $event ) );
		$this->assertSame( array( $artist ), wp_get_object_terms( $event, 'artist', array( 'fields' => 'ids' ) ) );
		$this->assertContains( 'title', $result['results'][0]['updated_fields'] );
		$this->assertContains( 'featuredImage', $result['results'][0]['updated_fields'] );
		$this->assertContains( 'artists', $result['results'][0]['updated_fields'] );

		$second = $this->makeEvent();
		$changes['event'] = $second;
		$result = $this->ability->executeUpdateEvent( array( 'events' => array( $changes ) ) );
		$this->assertSame( 'updated', $result['results'][0]['status'] );
		$this->assertSame( $changes['title'], get_post( $second )->post_title );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $second ) );
		$this->assertSame( array( $artist ), wp_get_object_terms( $second, 'artist', array( 'fields' => 'ids' ) ) );
		$this->ability->executeUpdateEvent( array( 'event' => $second, 'artists' => array() ) );
		$this->assertSame( array(), wp_get_object_terms( $second, 'artist', array( 'fields' => 'ids' ) ) );
	}

	public function test_listing_fields_work_individually_and_image_requires_read_access(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		register_taxonomy( 'artist', Event_Post_Type::POST_TYPE );
		$event = $this->makeEvent();
		$image = $this->makeImage();
		$artist = self::factory()->term->create( array( 'taxonomy' => 'artist' ) );
		foreach ( array( 'title' => 'New title', 'featuredImage' => $image, 'artists' => array( $artist ) ) as $field => $value ) {
			$result = $this->ability->executeUpdateEvent( array( 'event' => $event, $field => $value ) );
			$this->assertSame( 'updated', $result['results'][0]['status'] );
			$this->assertSame( array( $field ), $result['results'][0]['updated_fields'] );
		}
		$deny_image = static function ( $caps, $cap, $user_id, $args ) use ( $image ) {
			return 'read_post' === $cap && $image === ( $args[0] ?? null ) ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny_image, 10, 4 );
		try {
			$result = $this->ability->executeUpdateEvent( array( 'event' => $event, 'featuredImage' => $image ) );
			$this->assertSame( 'featured_image_forbidden', $result['results'][0]['error_code'] );
		} finally {
			remove_filter( 'map_meta_cap', $deny_image, 10 );
		}
	}

	public function test_invalid_listing_fields_do_not_change_title(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		register_taxonomy( 'artist', Event_Post_Type::POST_TYPE );
		$event = $this->makeEvent();
		$title = get_post( $event )->post_title;
		foreach ( array(
			array( 'featuredImage' => PHP_INT_MAX ),
			array( 'featuredImage' => $event ),
			array( 'artists' => array( PHP_INT_MAX ) ),
		) as $invalid ) {
			$result = $this->ability->executeUpdateEvent( array_merge( array( 'event' => $event, 'title' => 'Must not save' ), $invalid ) );
			$this->assertSame( 'failed', $result['results'][0]['status'] );
			$this->assertSame( $title, get_post( $event )->post_title );
		}
	}

	public function test_room_only_update_sanitizes_meta_without_saving_post_and_marks_human_ownership(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		$event   = $this->makeEvent();
		$content = get_post_field( 'post_content', $event, 'raw' );
		EventOwnership::setOwnership( $event, EventOwnership::OWNER_IMPORT );

		$saves    = 0;
		$on_save  = static function ( int $post_id ) use ( $event, &$saves ): void {
			if ( $event === $post_id ) {
				++$saves;
			}
		};
		add_action( 'save_post', $on_save );
		try {
			$result = $this->ability->executeUpdateEvent( array( 'event' => $event, 'room' => ' <b>Pool House</b> \\ Annex ' ) );
		} finally {
			remove_action( 'save_post', $on_save );
		}

		$this->assertSame( 'updated', $result['results'][0]['status'] );
		$this->assertSame( array( 'room' ), $result['results'][0]['updated_fields'] );
		$this->assertSame( 'Pool House \\ Annex', get_post_meta( $event, '_event_room', true ) );
		$this->assertSame( $content, get_post_field( 'post_content', $event, 'raw' ) );
		$this->assertSame( 0, $saves );
		$this->assertTrue( EventOwnership::isHumanOwned( $event ) );
		$this->assertSame( $user_id, (int) get_post_meta( $event, EventOwnership::OWNERSHIP_BY_META_KEY, true ) );
	}

	public function test_room_batch_sets_and_clears_and_leaves_omitted_or_unchanged_rooms_alone(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$set   = $this->makeEvent();
		$clear = $this->makeEvent();
		$omit  = $this->makeEvent();
		$same  = $this->makeEvent();
		foreach ( array( $clear, $omit, $same ) as $event ) {
			update_post_meta( $event, '_event_room', 'Original Room' );
		}

		$result = $this->ability->executeUpdateEvent(
			array(
				'events' => array(
					array( 'event' => $set, 'room' => 'Pool House' ),
					array( 'event' => $clear, 'room' => '' ),
					array( 'event' => $omit, 'title' => 'New title' ),
					array( 'event' => $same, 'room' => '<b>Original Room</b>' ),
				),
			)
		);

		$this->assertSame( array( 'updated', 'updated', 'updated', 'no_change' ), array_column( $result['results'], 'status' ) );
		$this->assertSame( array( 'room' ), $result['results'][0]['updated_fields'] );
		$this->assertSame( array( 'room' ), $result['results'][1]['updated_fields'] );
		$this->assertSame( array( 'title' ), $result['results'][2]['updated_fields'] );
		$this->assertSame( 'Pool House', get_post_meta( $set, '_event_room', true ) );
		$this->assertSame( '', get_post_meta( $clear, '_event_room', true ) );
		$this->assertSame( 'Original Room', get_post_meta( $omit, '_event_room', true ) );
		$this->assertSame( 'Original Room', get_post_meta( $same, '_event_room', true ) );
	}

	public function test_non_string_room_is_rejected_before_persistence(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event = $this->makeEvent();
		$title = get_post_field( 'post_title', $event, 'raw' );
		update_post_meta( $event, '_event_room', 'Original Room' );

		foreach ( array( null, 123, array() ) as $room ) {
			$update = array( 'event' => $event, 'title' => 'Must not save', 'room' => $room );
			$single = $this->ability->executeUpdateEvent( $update );
			$this->assertWPError( $single );
			$this->assertSame( 'invalid_event_room', $single->get_error_code() );
			$this->assertSame( 400, $single->get_error_data()['status'] );

			$batch = $this->ability->executeUpdateEvent( array( 'events' => array( $update ) ) );
			$this->assertSame( 'failed', $batch['results'][0]['status'] );
			$this->assertSame( 'invalid_event_room', $batch['results'][0]['error_code'] );
			$this->assertSame( 400, $batch['results'][0]['error_status'] );
		}

		$this->assertSame( $title, get_post_field( 'post_title', $event, 'raw' ) );
		$this->assertSame( 'Original Room', get_post_meta( $event, '_event_room', true ) );
	}

	public function test_room_update_requires_event_edit_permission(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$event = $this->makeEvent();
		update_post_meta( $event, '_event_room', 'Original Room' );

		$result = $this->ability->executeUpdateEvent( array( 'event' => $event, 'room' => '' ) );

		$this->assertSame( 'failed', $result['results'][0]['status'] );
		$this->assertSame( 'event_update_forbidden', $result['results'][0]['error_code'] );
		$this->assertSame( 403, $result['results'][0]['error_status'] );
		$this->assertSame( 'Original Room', get_post_meta( $event, '_event_room', true ) );
	}

	public function test_promoters_replace_by_id_and_slug_and_clear_in_batch(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$event   = $this->makeEvent();
		$first   = self::factory()->term->create( array( 'taxonomy' => 'promoter' ) );
		$second  = self::factory()->term->create( array( 'taxonomy' => 'promoter', 'slug' => 'second-promoter' ) );
		$ability = wp_get_ability( 'data-machine-events/update-event' );

		foreach ( array( $first => $first, 'second-promoter' => $second ) as $identifier => $term_id ) {
			$result = $ability->execute( array( 'event' => $event, 'promoters' => array( $identifier ) ) );
			$this->assertNotWPError( $result );
			$this->assertSame( array( 'promoters' ), $result['results'][0]['updated_fields'] );
			$this->assertSame( array( $term_id ), wp_get_object_terms( $event, 'promoter', array( 'fields' => 'ids' ) ) );
		}

		$result = $ability->execute( array( 'events' => array( array( 'event' => $event, 'promoters' => array() ) ) ) );
		$this->assertNotWPError( $result );
		$this->assertSame( array( 'promoters' ), $result['results'][0]['updated_fields'] );
		$this->assertSame( array(), wp_get_object_terms( $event, 'promoter', array( 'fields' => 'ids' ) ) );
	}

	public function test_unknown_promoter_prevents_event_writes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$event = $this->makeEvent();
		$title = get_post( $event )->post_title;
		$old   = self::factory()->term->create( array( 'taxonomy' => 'promoter' ) );
		$new   = self::factory()->term->create( array( 'taxonomy' => 'promoter' ) );
		wp_set_object_terms( $event, array( $old ), 'promoter' );

		$input  = array( 'event' => $event, 'title' => 'Must not save', 'promoters' => array( $new, 'missing-promoter' ) );
		$result = $this->ability->executeUpdateEvent( $input );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_promoters', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$batch = $this->ability->executeUpdateEvent( array( 'events' => array( $input ) ) );
		$this->assertSame( 'invalid_promoters', $batch['results'][0]['error_code'] );
		$this->assertSame( 400, $batch['results'][0]['error_status'] );
		$this->assertSame( $title, get_post( $event )->post_title );
		$this->assertSame( array( $old ), wp_get_object_terms( $event, 'promoter', array( 'fields' => 'ids' ) ) );
	}

	public function test_source_update_assigns_promoters(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event   = $this->makeSourceEvent();
		$term    = self::factory()->term->create( array( 'taxonomy' => 'promoter', 'slug' => 'source-promoter' ) );
		$ability = wp_get_ability( EventUpdateAbilities::SOURCE_ABILITY_NAME );
		$input   = $this->sourceInput( $event, array( 'promoters' => array( 'source-promoter' ) ) );
		$result  = $ability->execute( $input );

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'promoters' ), $result['updated_fields'] );
		$this->assertNotSame( $input['expected_fingerprint'], $result['fingerprint'] );
		$input['promoters'] = array();
		$stale = $ability->execute( $input );
		$this->assertWPError( $stale );
		$this->assertSame( 'source_event_fingerprint_conflict', $stale->get_error_code() );
		$this->assertSame( array( $term ), wp_get_object_terms( $event, 'promoter', array( 'fields' => 'ids' ) ) );
	}

	public function test_gallery_renders_two_column_core_gallery_and_replaces_on_reset(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event  = $this->makeEvent();
		$first  = $this->makeImage();
		$second = $this->makeImage();
		$third  = $this->makeImage();

		$result = $this->ability->executeUpdateEvent( array( 'event' => $event, 'description' => '<p>Doors at 7.</p>', 'gallery' => array( $first, $second ) ) );
		$this->assertSame( 'updated', $result['results'][0]['status'] );
		$this->assertSame( array( 'description', 'gallery' ), $result['results'][0]['updated_fields'] );

		$content = get_post( $event )->post_content;
		$inner   = parse_blocks( $content )[0]['innerBlocks'];
		$this->assertSame( array( 'core/paragraph', 'core/gallery' ), array_column( $inner, 'blockName' ) );
		$this->assertSame( array( 'columns' => 2, 'linkTo' => 'media' ), $inner[1]['attrs'] );
		$this->assertSame( array( $first, $second ), array_map( static fn( $b ) => $b['attrs']['id'], $inner[1]['innerBlocks'] ) );
		$this->assertSame( array( 'core/image', 'core/image' ), array_column( $inner[1]['innerBlocks'], 'blockName' ) );
		$this->assertStringContainsString( 'columns-2', $content );
		$this->assertStringContainsString( 'wp-image-' . $first, $content );
		$this->assertStringNotContainsString( 'width:', $content );

		// Re-setting replaces the gallery rather than appending a second one.
		$result = $this->ability->executeUpdateEvent( array( 'event' => $event, 'gallery' => array( $third ) ) );
		$this->assertSame( array( 'gallery' ), $result['results'][0]['updated_fields'] );
		$inner = parse_blocks( get_post( $event )->post_content )[0]['innerBlocks'];
		$this->assertSame( array( 'core/paragraph', 'core/gallery' ), array_column( $inner, 'blockName' ) );
		$this->assertSame( array( $third ), array_map( static fn( $b ) => $b['attrs']['id'], $inner[1]['innerBlocks'] ) );

		// Same gallery again is a no-op.
		$result = $this->ability->executeUpdateEvent( array( 'event' => $event, 'gallery' => array( $third ) ) );
		$this->assertSame( 'no_change', $result['results'][0]['status'] );

		// Updating only the description keeps the existing gallery.
		$this->ability->executeUpdateEvent( array( 'event' => $event, 'description' => '<p>Doors at 8.</p>' ) );
		$inner = parse_blocks( get_post( $event )->post_content )[0]['innerBlocks'];
		$this->assertSame( array( 'core/paragraph', 'core/gallery' ), array_column( $inner, 'blockName' ) );
		$this->assertStringContainsString( 'Doors at 8.', $inner[0]['innerHTML'] );

		// An empty array removes the gallery and keeps the description.
		$this->ability->executeUpdateEvent( array( 'event' => $event, 'gallery' => array() ) );
		$inner = parse_blocks( get_post( $event )->post_content )[0]['innerBlocks'];
		$this->assertSame( array( 'core/paragraph' ), array_column( $inner, 'blockName' ) );
	}

	public function test_gallery_rejects_non_images_without_writing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event   = $this->makeEvent();
		$before  = get_post( $event )->post_content;
		foreach ( array( array( $event ), array( PHP_INT_MAX ), 'nope' ) as $invalid ) {
			$result = $this->ability->executeUpdateEvent( array( 'event' => $event, 'gallery' => $invalid ) );
			$this->assertSame( 'failed', $result['results'][0]['status'] );
			$this->assertSame( $before, get_post( $event )->post_content );
		}
	}

	public function test_public_schema_exposes_every_updatable_field(): void {
		$ability = wp_get_ability( 'data-machine-events/update-event' );
		$this->assertNotNull( $ability );
		$properties = $ability->get_input_schema()['properties'];

		$updatable = ( new \ReflectionClassConstant( EventUpdateAbilities::class, 'UPDATABLE_FIELDS' ) )->getValue();
		foreach ( $updatable as $field ) {
			$this->assertArrayHasKey( $field, $properties, "update-event input schema is missing UPDATABLE_FIELDS entry {$field}" );
		}

		$this->assertSame( 'string', $properties['room']['type'] );
		$this->assertArrayNotHasKey( 'room', wp_get_ability( EventUpdateAbilities::SOURCE_ABILITY_NAME )->get_input_schema()['properties'] );
		$this->assertSame( EventSchemaProvider::OFFER_AVAILABILITY, $properties['offerAvailability']['enum'] );
		foreach ( array( 'InStock', 'SoldOut', 'PreOrder', 'LimitedAvailability' ) as $value ) {
			$this->assertContains( $value, $properties['offerAvailability']['enum'] );
		}
		$this->assertSame( EventSchemaProvider::ORGANIZER_TYPES, $properties['organizerType']['enum'] );
	}

	public function test_offer_availability_update_is_applied(): void {
		$event  = $this->makeEvent();
		$result = $this->ability->executeUpdateEvent(
			array(
				'event'             => $event,
				'offerAvailability' => 'SoldOut',
				'price'             => '$25',
			)
		);

		$this->assertSame( 'updated', $result['results'][0]['status'] );
		$this->assertContains( 'offerAvailability', $result['results'][0]['updated_fields'] );
		$this->assertSame( array(), $result['results'][0]['warnings'] );
		$attrs = parse_blocks( get_post_field( 'post_content', $event ) )[0]['attrs'];
		$this->assertSame( 'SoldOut', $attrs['offerAvailability'] );
		$this->assertSame( '$25', $attrs['price'] );
	}

	public function test_ignored_fields_produce_warnings_for_single_and_batch(): void {
		$event  = $this->makeEvent();
		$result = $this->ability->executeUpdateEvent(
			array(
				'event'             => $event,
				'price'             => '$30',
				'foo'               => 'bar',
				'offerAvailability' => 'Gone',
			)
		);

		$item = $result['results'][0];
		$this->assertSame( 'updated', $item['status'] );
		$this->assertSame( array( 'price' ), $item['updated_fields'] );
		$this->assertContains( 'Ignored unknown field "foo"', $item['warnings'] );
		$this->assertWarningMatches( '/^Ignored invalid offerAvailability value "Gone"/', $item['warnings'] );
		$this->assertArrayNotHasKey( 'offerAvailability', parse_blocks( get_post_field( 'post_content', $event ) )[0]['attrs'] );

		// Batch input: per-item unknown keys and invalid enums, plus top-level keys beside `events`.
		$second = $this->makeEvent();
		$result = $this->ability->executeUpdateEvent(
			array(
				'price'  => '$99',
				'events' => array(
					array(
						'event'         => $second,
						'eventStatus'   => 'EventMaybe',
						'performerType' => 'Robot',
						'bogus'         => 1,
					),
				),
			)
		);

		$item = $result['results'][0];
		$this->assertSame( 'no_change', $item['status'] );
		$this->assertContains( 'Ignored unknown field "bogus"', $item['warnings'] );
		$this->assertWarningMatches( '/^Ignored invalid eventStatus value "EventMaybe"/', $item['warnings'] );
		$this->assertWarningMatches( '/^Ignored invalid performerType value "Robot"/', $item['warnings'] );
		$this->assertWarningMatches( '/^Ignored top-level field "price"/', $item['warnings'] );
	}

	public function test_source_update_rejects_invalid_offer_availability(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();

		$result = $this->ability->executeUpdateSourceEvent( $this->sourceInput( $event_id, array( 'offerAvailability' => 'Gone' ) ) );
		$this->assertWPError( $result );
		$this->assertSame( 'source_event_update_input_invalid', $result->get_error_code() );

		$result = $this->ability->executeUpdateSourceEvent( $this->sourceInput( $event_id, array( 'offerAvailability' => 'SoldOut' ) ) );
		$this->assertIsArray( $result );
		$this->assertSame( array( 'offerAvailability' ), $result['updated_fields'] );
	}

	private function assertWarningMatches( string $pattern, array $warnings ): void {
		foreach ( $warnings as $warning ) {
			if ( preg_match( $pattern, (string) $warning ) ) {
				$this->addToAssertionCount( 1 );
				return;
			}
		}
		$this->fail( "No warning matched {$pattern}. Warnings: " . implode( ' | ', $warnings ) );
	}

	public function test_listing_fields_require_event_edit_permission(): void {
		$event = $this->makeEvent();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->ability->executeUpdateEvent( array( 'event' => $event, 'title' => 'Denied' ) );
		$this->assertSame( 'event_update_forbidden', $result['results'][0]['error_code'] );
	}

	public function test_source_update_requires_narrow_delegated_permission(): void {
		$event_id = $this->makeSourceEvent();
		$result   = $this->ability->executeUpdateSourceEvent( $this->sourceInput( $event_id, array( 'startTime' => '21:00' ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'source_event_update_forbidden', $result->get_error_code() );
		$this->assertSame( '20:00', parse_blocks( get_post( $event_id )->post_content )[0]['attrs']['startTime'] );
	}

	public function test_registered_ability_execution_cannot_bypass_scoped_permission(): void {
		$registered = wp_get_ability( EventUpdateAbilities::SOURCE_ABILITY_NAME );
		$this->assertNotNull( $registered );
		$result = $registered->execute( $this->sourceInput( $this->makeSourceEvent(), array( 'startTime' => '21:00' ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	public function test_source_update_rejects_wrong_identity_event_and_stale_fingerprint(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();

		$wrong_source           = $this->sourceInput( $event_id, array( 'startTime' => '21:00' ) );
		$wrong_source['source'] = 'other-source';
		$result                 = $this->ability->executeUpdateSourceEvent( $wrong_source );
		$this->assertWPError( $result );
		$this->assertSame( 'source_event_identity_mismatch', $result->get_error_code() );

		$wrong_source_id              = $this->sourceInput( $event_id, array( 'startTime' => '21:00' ) );
		$wrong_source_id['source_id'] = 'other-id';
		$result                       = $this->ability->executeUpdateSourceEvent( $wrong_source_id );
		$this->assertWPError( $result );
		$this->assertSame( 'source_event_identity_mismatch', $result->get_error_code() );

		$wrong_identity                    = $this->sourceInput( $event_id, array( 'startTime' => '21:00' ) );
		$wrong_identity['source_identity'] = str_repeat( 'b', 64 );
		$result                            = $this->ability->executeUpdateSourceEvent( $wrong_identity );
		$this->assertWPError( $result );
		$this->assertSame( 'source_event_identity_mismatch', $result->get_error_code() );

		$wrong_event          = $this->sourceInput( $event_id, array( 'startTime' => '21:00' ) );
		$wrong_event['event'] = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$result               = $this->ability->executeUpdateSourceEvent( $wrong_event );
		$this->assertWPError( $result );
		$this->assertSame( 'source_event_not_found', $result->get_error_code() );

		$stale                         = $this->sourceInput( $event_id, array( 'startTime' => '21:00' ) );
		$stale['expected_fingerprint'] = str_repeat( 'a', 64 );
		$result                        = $this->ability->executeUpdateSourceEvent( $stale );
		$this->assertWPError( $result );
		$this->assertSame( 'source_event_fingerprint_conflict', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertFalse( $result->get_error_data()['retryable'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $result->get_error_data()['fingerprint'] );

		$result = $this->ability->executeUpdateSourceEvent( $this->sourceInput( $event_id, array( 'venue' => PHP_INT_MAX ) ) );
		$this->assertWPError( $result );
		$this->assertSame( 'event_venue_assignment_failed', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
		$this->assertSame( array(), wp_get_object_terms( $event_id, 'venue', array( 'fields' => 'ids' ) ) );

		$result = $this->ability->executeUpdateSourceEvent( $this->sourceInput( $event_id, array( 'startDate' => '2027-99-99' ) ) );
		$this->assertWPError( $result );
		$this->assertSame( 'source_event_update_input_invalid', $result->get_error_code() );
		$this->assertSame( '2027-01-01', parse_blocks( get_post( $event_id )->post_content )[0]['attrs']['startDate'] );
	}

	public function test_source_update_atomically_changes_venue_and_time_through_lifecycle(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();
		$previous = $this->makeVenue( 'Source Previous Venue' );
		$next     = $this->makeVenue( 'Source Next Venue' );
		$observed = array();
		wp_set_post_terms( $event_id, array( $previous ), 'venue' );
		$fingerprint = EventUpdateAbilities::fingerprintForEvent( $event_id, 'booking', 'booking-123' );

		add_filter(
			'datamachine_events_before_event_update_persistence',
			static function ( $allowed, array $context ) use ( &$observed ) {
				$observed[] = array( 'before', $context['next_venue_id'], $context['event']['startTime'] );
				return $allowed;
			},
			10,
			2
		);
		add_action(
			'datamachine_events_after_event_update_persistence',
			static function ( array $context, array $result ) use ( &$observed ): void {
				$observed[] = array( 'after', $result['status'] );
			},
			10,
			2
		);

		$result = $this->ability->executeUpdateSourceEvent(
			array(
				'event'                => $event_id,
				'source'               => 'booking',
				'source_id'            => 'booking-123',
				'source_identity'      => hash( 'sha256', "booking\0booking-123" ),
				'expected_fingerprint' => $fingerprint,
				'venue'                => $next,
				'startTime'            => '21:30',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'updated', $result['action'] );
		$this->assertSame( array( 'startTime', 'venue' ), $result['updated_fields'] );
		$this->assertNotSame( $fingerprint, $result['fingerprint'] );
		$this->assertSame( array( $next ), wp_get_object_terms( $event_id, 'venue', array( 'fields' => 'ids' ) ) );
		$this->assertSame( '21:30', parse_blocks( get_post( $event_id )->post_content )[0]['attrs']['startTime'] );
		$this->assertSame( 'Manual title retained', get_post( $event_id )->post_title );
		$this->assertSame( array( array( 'before', $next, '21:30' ), array( 'after', 'updated' ) ), $observed );
	}

	public function test_source_update_rolls_back_venue_when_content_write_fails(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();
		$previous = $this->makeVenue( 'Rollback Previous Venue' );
		$next     = $this->makeVenue( 'Rollback Next Venue' );
		wp_set_post_terms( $event_id, array( $previous ), 'venue' );
		$input = $this->sourceInput( $event_id, array( 'venue' => $next, 'startTime' => '22:00' ) );
		add_filter( 'wp_insert_post_empty_content', '__return_true' );

		$result = $this->ability->executeUpdateSourceEvent( $input );

		$this->assertWPError( $result );
		$this->assertSame( 'empty_content', $result->get_error_code() );
		$this->assertSame( array( $previous ), wp_get_object_terms( $event_id, 'venue', array( 'fields' => 'ids' ) ) );
		$this->assertSame( '20:00', parse_blocks( get_post( $event_id )->post_content )[0]['attrs']['startTime'] );
		$this->assertSame( $input['expected_fingerprint'], EventUpdateAbilities::fingerprintForEvent( $event_id, 'booking', 'booking-123' ) );
	}

	public function test_source_update_rolls_back_when_derived_date_write_fails(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();
		$input    = $this->sourceInput( $event_id, array( 'startTime' => '22:30' ) );
		$fail_date_replace = static function ( string $query ): string {
			return str_contains( $query, 'REPLACE INTO' ) && str_contains( $query, 'datamachine_event_dates' )
				? 'INVALID EVENT DATE WRITE'
				: $query;
		};
		add_filter( 'query', $fail_date_replace );

		try {
			$result = $this->ability->executeUpdateSourceEvent( $input );
		} finally {
			remove_filter( 'query', $fail_date_replace );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'event_dates_write_failed', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['retryable'] );
		$this->assertSame( '20:00', parse_blocks( get_post( $event_id )->post_content )[0]['attrs']['startTime'] );
		$this->assertSame( $input['expected_fingerprint'], EventUpdateAbilities::fingerprintForEvent( $event_id, 'booking', 'booking-123' ) );
	}

	public function test_source_update_rolls_back_when_derived_date_delete_fails(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();
		$input    = $this->sourceInput( $event_id, array( 'startDate' => '' ) );
		$fail_date_delete = static function ( string $query ): string {
			return str_contains( $query, 'DELETE FROM' ) && str_contains( $query, 'datamachine_event_dates' )
				? 'INVALID EVENT DATE DELETE'
				: $query;
		};
		add_filter( 'query', $fail_date_delete );

		try {
			$result = $this->ability->executeUpdateSourceEvent( $input );
		} finally {
			remove_filter( 'query', $fail_date_delete );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'event_dates_delete_failed', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['retryable'] );
		$this->assertSame( '2027-01-01', parse_blocks( get_post( $event_id )->post_content )[0]['attrs']['startDate'] );
		$this->assertSame( $input['expected_fingerprint'], EventUpdateAbilities::fingerprintForEvent( $event_id, 'booking', 'booking-123' ) );
	}

	public function test_source_update_surfaces_commit_uncertainty_as_retryable(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();
		$ability  = new class() extends EventUpdateAbilities {
			protected function transactionQuery( string $sql ) {
				$result = parent::transactionQuery( $sql );
				return 'COMMIT' === $sql ? false : $result;
			}
		};

		$result = $ability->executeUpdateSourceEvent( $this->sourceInput( $event_id, array( 'startTime' => '23:00' ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'source_event_commit_uncertain', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['retryable'] );
		$this->assertTrue( $result->get_error_data()['connection_closed'] );
		$this->assertTrue( $result->get_error_data()['connection_recovered'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $result->get_error_data()['fingerprint'] );

		$retry = $this->sourceInput( $event_id, array( 'startTime' => '23:00' ) );
		$retry['expected_fingerprint'] = $result->get_error_data()['fingerprint'];
		$converged = $this->ability->executeUpdateSourceEvent( $retry );
		$this->assertIsArray( $converged );
		$this->assertSame( 'no_change', $converged['action'] );
		$this->assertSame( $retry['expected_fingerprint'], $converged['fingerprint'] );
	}

	public function test_source_update_returns_stable_no_change_result(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();
		$input    = $this->sourceInput( $event_id, array( 'startTime' => '20:00' ) );

		$result = $this->ability->executeUpdateSourceEvent( $input );

		$this->assertIsArray( $result );
		$this->assertSame( 'no_change', $result['action'] );
		$this->assertSame( array(), $result['updated_fields'] );
		$this->assertSame( $input['expected_fingerprint'], $result['fingerprint'] );
	}

	public function test_source_update_round_trips_schema_fields_with_cas_and_exact_retry(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();
		$input    = $this->sourceInput(
			$event_id,
			array(
				'validFrom' => '2026-12-01T09:00:00-05:00',
				'eventType' => 'MusicEvent',
			)
		);

		$updated = $this->ability->executeUpdateSourceEvent( $input );
		$this->assertIsArray( $updated );
		$this->assertSame( 'updated', $updated['action'] );
		$this->assertSame( array( 'validFrom', 'eventType' ), $updated['updated_fields'] );
		$this->assertNotSame( $input['expected_fingerprint'], $updated['fingerprint'] );
		$attrs = parse_blocks( get_post_field( 'post_content', $event_id ) )[0]['attrs'];
		$this->assertSame( '2026-12-01T09:00:00-05:00', $attrs['validFrom'] );
		$this->assertSame( 'MusicEvent', $attrs['eventType'] );

		$stale = $this->ability->executeUpdateSourceEvent( $input );
		$this->assertWPError( $stale );
		$this->assertSame( 'source_event_fingerprint_conflict', $stale->get_error_code() );

		$input['expected_fingerprint'] = $updated['fingerprint'];
		$retry                         = $this->ability->executeUpdateSourceEvent( $input );
		$this->assertIsArray( $retry );
		$this->assertSame( 'no_change', $retry['action'] );
		$this->assertSame( $updated['fingerprint'], $retry['fingerprint'] );
	}

	public function test_source_update_rejects_malformed_schema_fields_without_rewriting(): void {
		add_filter( 'datamachine_events_update_source_event_permission', '__return_true' );
		$event_id = $this->makeSourceEvent();
		$before   = get_post_field( 'post_content', $event_id );

		foreach ( array(
			array( 'validFrom' => '2026-02-30T09:00:00Z' ),
			array( 'validFrom' => 'tomorrow' ),
			array( 'validFrom' => '2026-12-01T09:00:00+24:00' ),
			array( 'validFrom' => array( '2026-12-01T09:00:00Z' ) ),
			array( 'eventType' => 'Concert' ),
			array( 'eventType' => array( 'MusicEvent' ) ),
		) as $changes ) {
			$result = $this->ability->executeUpdateSourceEvent( $this->sourceInput( $event_id, $changes ) );
			$this->assertWPError( $result );
			$this->assertSame( 'source_event_update_input_invalid', $result->get_error_code() );
			$this->assertSame( $before, get_post_field( 'post_content', $event_id ) );
		}
	}

	public function test_venue_update_assigns_term(): void {
		$event_id = $this->makeEvent();
		$venue    = $this->makeVenue( 'Success Venue' );

		$response = $this->ability->executeUpdateEvent(
			array(
				'event' => $event_id,
				'venue' => $venue,
			)
		);

		$this->assertSame( 'updated', $response['results'][0]['status'] );
		$this->assertSame( array( $venue ), wp_get_object_terms( $event_id, 'venue', array( 'fields' => 'ids' ) ) );
	}

	public function test_update_lifecycle_completes_once_on_success(): void {
		$completions = array();
		add_action(
			'datamachine_events_after_event_update_persistence',
			static function ( array $context, $result ) use ( &$completions ): void {
				$completions[] = array( $context, $result );
			},
			10,
			2
		);

		$response = $this->ability->executeUpdateEvent( array( 'event' => $this->makeEvent(), 'startTime' => '21:00' ) );

		$this->assertSame( 'updated', $response['results'][0]['status'] );
		$this->assertCount( 1, $completions );
		$this->assertSame( 'updated', $completions[0][1]['status'] );
	}

	public function test_update_lifecycle_completes_once_on_post_failure(): void {
		$completions = array();
		$event_id    = $this->makeEvent();
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		add_action(
			'datamachine_events_after_event_update_persistence',
			static function ( array $context, $result ) use ( &$completions ): void {
				$completions[] = array( $context, $result );
			},
			10,
			2
		);

		$response = $this->ability->executeUpdateEvent( array( 'event' => $event_id, 'startTime' => '22:00' ) );

		$this->assertSame( 'failed', $response['results'][0]['status'] );
		$this->assertCount( 1, $completions );
		$this->assertSame( 'failed', $completions[0][1]['status'] );
	}

	public function test_content_update_preflights_proposed_values_and_denial_persists_nothing(): void {
		$event_id = $this->makeEvent();
		$previous = $this->makeVenue( 'Combined Previous Venue' );
		$denial   = new WP_Error( 'canonical_event_booking_conflict', 'Combined update conflicts.', array( 'status' => 409, 'conflict' => array( 'id' => 44 ) ) );
		$before   = null;
		$after    = array();
		wp_set_post_terms( $event_id, array( $previous ), 'venue' );

		add_filter(
			'datamachine_events_before_event_update_persistence',
			static function ( $allowed, array $context ) use ( &$before, $denial ) {
				$before = $context;
				return $denial;
			},
			10,
			2
		);
		add_action(
			'datamachine_events_after_event_update_persistence',
			static function ( array $context, $result ) use ( &$after ): void {
				$after[] = array( $context, $result );
			},
			10,
			2
		);

		$response = $this->ability->executeUpdateEvent(
			array(
				'event'     => $event_id,
				'startDate' => '2027-01-02',
				'startTime' => '21:30',
			)
		);

		$item = $response['results'][0];
		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( 'canonical_event_booking_conflict', $item['error_code'] );
		$this->assertSame( 409, $item['error_status'] );
		$this->assertSame( array( 'id' => 44 ), $item['error_data']['conflict'] );
		$this->assertNotSame( '', $before['invocation_id'] );
		$this->assertSame( $event_id, $before['post_id'] );
		$this->assertSame( 'publish', $before['post_status'] );
		$this->assertSame( '2027-01-02', $before['event']['startDate'] );
		$this->assertSame( '21:30', $before['event']['startTime'] );
		$this->assertSame( $previous, $before['next_venue_id'] );
		$this->assertSame( array( $previous ), $before['previous_venue_ids'] );
		$this->assertSame( array( $previous ), wp_get_object_terms( $event_id, 'venue', array( 'fields' => 'ids' ) ) );
		$attrs = parse_blocks( get_post( $event_id )->post_content )[0]['attrs'];
		$this->assertSame( '2027-01-01', $attrs['startDate'] );
		$this->assertSame( '20:00', $attrs['startTime'] );
		$this->assertCount( 1, $after );
		$this->assertSame( $before, $after[0][0] );
		$this->assertSame( $item, $after[0][1] );
	}

	public function test_combined_venue_and_content_update_is_rejected_before_lifecycle(): void {
		$event_id       = $this->makeEvent();
		$previous       = $this->makeVenue( 'Mixed Previous Venue' );
		$next           = $this->makeVenue( 'Mixed Next Venue' );
		$before_content = get_post( $event_id )->post_content;
		$lifecycle      = 0;
		wp_set_post_terms( $event_id, array( $previous ), 'venue' );
		add_filter( 'datamachine_events_before_event_update_persistence', static function ( $allowed ) use ( &$lifecycle ) { ++$lifecycle; return $allowed; } );

		$response = $this->ability->executeUpdateEvent( array( 'event' => $event_id, 'venue' => $next, 'startTime' => '23:00' ) );

		$this->assertSame( 'failed', $response['results'][0]['status'] );
		$this->assertSame( 'event_update_mixed_venue_content_unsupported', $response['results'][0]['error_code'] );
		$this->assertSame( 409, $response['results'][0]['error_status'] );
		$this->assertSame( 0, $lifecycle );
		$this->assertSame( array( $previous ), wp_get_object_terms( $event_id, 'venue', array( 'fields' => 'ids' ) ) );
		$this->assertSame( $before_content, get_post( $event_id )->post_content );
	}

	public function test_venue_read_failure_aborts_before_lifecycle(): void {
		$event_id  = $this->makeEvent();
		$lifecycle = 0;
		unregister_taxonomy( 'venue' );
		add_filter( 'datamachine_events_before_event_update_persistence', static function ( $allowed ) use ( &$lifecycle ) { ++$lifecycle; return $allowed; } );

		try {
			$response = $this->ability->executeUpdateEvent( array( 'event' => $event_id, 'startTime' => '23:30' ) );
		} finally {
			$this->registerEventObjects();
		}

		$this->assertSame( 'failed', $response['results'][0]['status'] );
		$this->assertSame( 'event_venue_read_failed', $response['results'][0]['error_code'] );
		$this->assertSame( 503, $response['results'][0]['error_status'] );
		$this->assertSame( 'invalid_taxonomy', $response['results'][0]['error_data']['cause'] );
		$this->assertSame( 0, $lifecycle );
		$this->assertSame( '20:00', parse_blocks( get_post( $event_id )->post_content )[0]['attrs']['startTime'] );
	}

	private function makeEvent(): int {
		$event_id = self::factory()->post->create(
			array(
				'post_title'   => 'Venue Mutation Event ' . uniqid(),
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:data-machine-events/event-details {"startDate":"2027-01-01","startTime":"20:00"} --><div></div><!-- /wp:data-machine-events/event-details -->',
			)
		);
		if ( is_wp_error( $event_id ) ) {
			$this->fail( 'Event fixture creation failed: ' . $event_id->get_error_message() );
		}
		$this->assertIsInt( $event_id, 'Event fixture creation must return an integer post ID.' );
		$this->assertGreaterThan( 0, $event_id, 'Event fixture creation must return a positive post ID.' );

		return $event_id;
	}

	private function makeSourceEvent(): int {
		$event_id = $this->makeEvent();
		wp_update_post( array( 'ID' => $event_id, 'post_title' => 'Manual title retained' ) );
		update_post_meta( $event_id, '_datamachine_event_source', 'booking' );
		update_post_meta( $event_id, '_datamachine_event_source_id', 'booking-123' );
		update_post_meta( $event_id, '_datamachine_event_source_identity', hash( 'sha256', "booking\0booking-123" ) );
		return $event_id;
	}

	private function sourceInput( int $event_id, array $changes ): array {
		return array_merge(
			array(
				'event'                => $event_id,
				'source'               => 'booking',
				'source_id'            => 'booking-123',
				'source_identity'      => hash( 'sha256', "booking\0booking-123" ),
				'expected_fingerprint' => EventUpdateAbilities::fingerprintForEvent( $event_id, 'booking', 'booking-123' ),
			),
			$changes
		);
	}

	private function makeVenue( string $name ): int {
		$term = wp_insert_term( $name . ' ' . uniqid(), 'venue' );
		if ( is_wp_error( $term ) ) {
			$this->fail( 'Venue fixture creation failed: ' . $term->get_error_message() );
		}
		$this->assertArrayHasKey( 'term_id', $term, 'Venue fixture creation must return a term ID.' );
		$this->assertGreaterThan( 0, (int) $term['term_id'], 'Venue fixture creation must return a positive term ID.' );

		return (int) $term['term_id'];
	}

	private function registerEventObjects(): void {
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		if ( ! taxonomy_exists( 'promoter' ) ) {
			Promoter_Taxonomy::register();
		}
	}

	private function makeImage(): int {
		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'flyer.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Flyer',
			)
		);
		update_attached_file( $image, 'flyer.jpg' );
		return (int) $image;
	}
}
