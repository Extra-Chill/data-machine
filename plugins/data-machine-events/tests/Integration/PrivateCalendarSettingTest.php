<?php
/**
 * Per-site private calendar setting.
 *
 * @package DataMachineEvents\Tests\Integration
 */

namespace DataMachineEvents\Tests\Integration;

use DataMachineEvents\Abilities\EventUpsertAbilities;
use DataMachineEvents\Abilities\SettingsAbilities;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\PrivateCalendar;
use DataMachineEvents\Core\Promoter_Taxonomy;
use DataMachineEvents\Core\Venue_Taxonomy;
use WP_REST_Request;
use WP_UnitTestCase;

class PrivateCalendarSettingTest extends WP_UnitTestCase {
	private int $admin_id  = 0;
	private int $editor_id = 0;
	private string $date   = '';

	public function setUp(): void {
		parent::setUp();

		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		if ( ! taxonomy_exists( 'promoter' ) ) {
			Promoter_Taxonomy::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}

		$this->admin_id  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->date      = ( new \DateTimeImmutable( '+' . wp_rand( 900, 3000 ) . ' days', wp_timezone() ) )->format( 'Y-m-d' );
	}

	public function tearDown(): void {
		global $wp_rest_server;

		delete_option( PrivateCalendar::OPTION_KEY );
		$this->reregisterPostType();
		$wp_rest_server = null;
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_public_calendar_is_unchanged_by_default(): void {
		$this->assertFalse( PrivateCalendar::is_enabled() );
		$this->assertSame( 'publish', PrivateCalendar::default_create_status() );
		$this->assertSame( 'publish', get_post_status( $this->upsert( null ) ) );
		$this->assertTrue( is_post_type_viewable( Event_Post_Type::POST_TYPE ) );
		$this->assertSame( 200, $this->restStatus( '/datamachine/v1/events/calendar' ) );
		$public_render = $this->renderBlock();
		$this->assertNotSame( '', $public_render );
		$this->assertStringNotContainsString( 'data-rest-nonce', $public_render, 'Public calendars send no nonce.' );
	}

	public function test_private_calendar_defaults_creates_to_private_and_closes_public_surfaces(): void {
		update_option( 'rewrite_rules', array( 'stale' => 'rules' ) );
		wp_set_current_user( $this->admin_id );
		$result = ( new SettingsAbilities() )->executeUpdateSetting(
			array(
				'key'   => 'private_calendar',
				'value' => 'true',
			)
		);
		$this->assertIsArray( $result );
		$this->assertTrue( $result['new_value'] );
		$this->assertTrue( PrivateCalendar::is_enabled() );
		$this->assertFalse( get_option( 'rewrite_rules' ), 'Flipping the setting drops stale rewrite rules.' );
		$this->assertTrue( ( new SettingsAbilities() )->executeGetSettings( array( 'key' => 'private_calendar' ) )['value'] );

		// Agents and imports: omitted and published statuses are stored private.
		$this->assertSame( 'private', PrivateCalendar::default_create_status() );
		$private_id = $this->upsert( null );
		$this->assertSame( 'private', get_post_status( $private_id ) );
		$this->assertSame( 'private', get_post_status( $this->upsert( 'publish' ) ) );
		$this->assertSame( 'draft', get_post_status( $this->upsert( 'draft' ) ) );

		// Registration: the post type is no longer public.
		$this->reregisterPostType();
		$object = get_post_type_object( Event_Post_Type::POST_TYPE );
		$this->assertFalse( $object->public );
		$this->assertFalse( $object->publicly_queryable );
		$this->assertFalse( $object->has_archive );
		$this->assertTrue( $object->exclude_from_search );
		$this->assertTrue( $object->show_ui );
		$this->assertTrue( $object->show_in_rest );
		$this->assertFalse( is_post_type_viewable( Event_Post_Type::POST_TYPE ) );

		// Anonymous visitors get nothing.
		wp_set_current_user( 0 );
		$this->assertFalse( PrivateCalendar::current_user_can_view() );
		foreach ( array( '/datamachine/v1/events/calendar', '/datamachine/v1/events/filters', '/datamachine/v1/events/venues', "/datamachine/v1/events/{$private_id}/ics" ) as $route ) {
			$this->assertSame( 401, $this->restStatus( $route ), $route );
		}
		$this->assertSame( '', $this->renderBlock() );

		// Readers of private events keep the calendar.
		wp_set_current_user( $this->editor_id );
		$this->assertTrue( PrivateCalendar::current_user_can_view() );
		$this->assertSame( 200, $this->restStatus( '/datamachine/v1/events/calendar' ) );
		$this->assertSame( 200, $this->restStatus( "/datamachine/v1/events/{$private_id}/ics" ) );
		$reader_render = $this->renderBlock();
		$this->assertStringContainsString( 'data-rest-nonce="' . wp_create_nonce( 'wp_rest' ) . '"', $reader_render, 'Client-side navigation needs the reader nonce.' );

		// A logged-in user who cannot read private events is still a visitor.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->restStatus( '/datamachine/v1/events/calendar' ) );
		$this->assertSame( '', $this->renderBlock() );
	}

	/** Re-register with the current setting; unregistering drops taxonomy links, so restore them. */
	private function reregisterPostType(): void {
		$taxonomies = get_object_taxonomies( Event_Post_Type::POST_TYPE );
		unregister_post_type( Event_Post_Type::POST_TYPE );
		Event_Post_Type::register();
		foreach ( $taxonomies as $taxonomy ) {
			register_taxonomy_for_object_type( $taxonomy, Event_Post_Type::POST_TYPE );
		}
	}

	private function renderBlock(): string {
		return (string) render_block(
			array(
				'blockName'    => 'data-machine-events/calendar',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	private function restStatus( string $route ): int {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_header( 'Accept', 'application/json' );

		return rest_do_request( $request )->get_status();
	}

	private function upsert( ?string $status ): int {
		$current = get_current_user_id();
		wp_set_current_user( $this->admin_id );
		$suffix = uniqid();
		$input  = array(
			'source'    => 'private-calendar-setting-test',
			'source_id' => 'event-' . $suffix,
			'event'     => array(
				'title'        => 'Setting Event ' . $suffix,
				'description'  => '<p>Private calendar body.</p>',
				'startDate'    => $this->date,
				'startTime'    => '19:00',
				'venue'        => 'Setting Venue ' . $suffix,
				'venueAddress' => '1 Setting Street',
				'venueCity'    => 'Charleston',
				'venueState'   => 'SC',
				'venueCountry' => 'US',
				'ticketUrl'    => 'https://tickets.example/setting-' . $suffix,
			),
		);
		if ( null !== $status ) {
			$input['post_status'] = $status;
		}
		$result = ( new EventUpsertAbilities() )->executeUpsertEvent( $input );
		wp_set_current_user( $current );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertTrue( $result['success'] );

		return (int) $result['event_id'];
	}
}
