<?php
/**
 * Date-only event signal tests (#4315).
 *
 * Date-only events (start date known, start time unknown) are stored in the
 * event dates table as `YYYY-MM-DD 00:00:00`. The canonical
 * `_datamachine_event_date_only` flag keeps every render path from printing
 * that placeholder as a real "12:00 AM" start, while explicit "00:00" starts
 * remain real midnight shows.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

require_once __DIR__ . '/EventUpsertTestCase.php';
require_once dirname( __DIR__ ) . '/Support/CommittedFixtureCleanup.php';

use DataMachineEvents\Abilities\EventUpdateAbilities;
use DataMachineEvents\Blocks\Calendar\Data\EventHydrator;
use DataMachineEvents\Blocks\Calendar\Display\DisplayVars;
use DataMachineEvents\Core\EventDateOnly;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventSchemaProvider;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\EventActions\CalendarUrlBuilder;
use DataMachineEvents\EventActions\IcsBuilder;

class EventDateOnlyTest extends EventUpsertTestCase {

	use \DataMachineEvents\Tests\Support\CommittedFixtureCleanup;

	public function setUp(): void {
		parent::setUp();
		$this->trackCommittedFixtures();
	}

	public function tearDown(): void {
		$this->deleteCommittedFixtures();
		parent::tearDown();
	}

	private function date(): string {
		return self::future_year() . '-04-17';
	}

	private function upsert_event( string $title, array $extra = array() ): int {
		$result = $this->invoke_upsert(
			array_merge(
				array(
					'title'     => $title,
					'venue'     => 'SeaWorld Orlando',
					'startDate' => $this->date(),
				),
				$extra
			)
		);
		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );

		return (int) $result['data']['post_id'];
	}

	private function make_event_post( string $attrs_json ): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Date Only Fixture ' . uniqid(),
				'post_content' => '<!-- wp:data-machine-events/event-details ' . $attrs_json . ' --><div></div><!-- /wp:data-machine-events/event-details -->',
			)
		);
	}

	public function test_upsert_without_time_sets_flag_and_renders_no_midnight(): void {
		$post_id = $this->upsert_event( 'Nicky Jam at SeaWorld Orlando' );

		$this->assertTrue( EventDateOnly::is_date_only( $post_id ) );
		$this->assertSame( $this->date() . ' 00:00:00', EventDatesTable::get( $post_id )->start_datetime );

		$event_data = EventHydrator::parse_event_data( get_post( $post_id ) );
		$this->assertArrayNotHasKey( 'startTime', $event_data );
		$this->assertTrue( $event_data['dateOnly'] );

		$vars = DisplayVars::build( $event_data, array(), $post_id );
		$this->assertSame( '', $vars['formatted_time_display'] );

		// Even a caller that hydrated the 00:00:00 placeholder itself gets no time.
		$vars = DisplayVars::build(
			array(
				'startDate' => $this->date(),
				'startTime' => '00:00:00',
			),
			array(),
			$post_id
		);
		$this->assertSame( '', $vars['formatted_time_display'] );

		$schema = EventSchemaProvider::generateSchemaOrg( $event_data, array(), array(), $post_id );
		$this->assertSame( $this->date(), $schema['startDate'] );

		// Table-fallback path (no block startDate) also stays date-only.
		$schema = EventSchemaProvider::generateSchemaOrg( array(), array(), array(), $post_id );
		$this->assertSame( $this->date(), $schema['startDate'] );
		$this->assertArrayNotHasKey( 'endDate', $schema );
	}

	public function test_upsert_with_explicit_midnight_is_not_date_only(): void {
		$post_id = $this->upsert_event( 'Midnight Madness at SeaWorld', array( 'startTime' => '00:00' ) );

		$this->assertFalse( EventDateOnly::is_date_only( $post_id ) );

		$event_data = EventHydrator::parse_event_data( get_post( $post_id ) );
		$vars       = DisplayVars::build( $event_data, array(), $post_id );
		$this->assertSame( '12:00 AM', $vars['formatted_time_display'] );

		$schema = EventSchemaProvider::generateSchemaOrg( $event_data, array(), array(), $post_id );
		$this->assertStringStartsWith( $this->date() . 'T00:00:00', $schema['startDate'] );
	}

	public function test_update_event_with_time_clears_flag(): void {
		$post_id = $this->upsert_event( 'Pitbull at SeaWorld Orlando' );
		$this->assertTrue( EventDateOnly::is_date_only( $post_id ) );

		$result = ( new EventUpdateAbilities() )->executeUpdateEvent(
			array(
				'event'     => $post_id,
				'startTime' => '19:30',
			)
		);
		$this->assertSame( 'updated', $result['results'][0]['status'], wp_json_encode( $result ) );

		$this->assertFalse( EventDateOnly::is_date_only( $post_id ) );
		$event_data = EventHydrator::parse_event_data( get_post( $post_id ) );
		$vars       = DisplayVars::build( $event_data, array(), $post_id );
		$this->assertSame( '7:30 PM', $vars['formatted_time_display'] );
	}

	public function test_reupsert_with_time_clears_flag(): void {
		$post_id = $this->upsert_event( 'Daddy Yankee at SeaWorld Orlando' );
		$this->assertTrue( EventDateOnly::is_date_only( $post_id ) );

		$again = $this->upsert_event( 'Daddy Yankee at SeaWorld Orlando', array( 'startTime' => '20:00' ) );
		$this->assertSame( $post_id, $again );
		$this->assertFalse( EventDateOnly::is_date_only( $post_id ) );
	}

	public function test_backfill_flags_block_without_time_but_not_explicit_midnight(): void {
		$date_only = $this->make_event_post( '{"startDate":"' . $this->date() . '"}' );
		$midnight  = $this->make_event_post( '{"startDate":"' . $this->date() . '","startTime":"00:00"}' );
		$timed     = $this->make_event_post( '{"startDate":"' . $this->date() . '","startTime":"19:00"}' );

		// Simulate pre-existing events that predate the flag.
		delete_post_meta( $date_only, EventDateOnly::META_KEY );
		update_post_meta( $timed, EventDateOnly::META_KEY, '1' );

		$dry = EventDateOnly::backfill( true );
		$this->assertGreaterThanOrEqual( 1, $dry['flagged'] );
		$this->assertFalse( EventDateOnly::is_date_only( $date_only ), 'Dry run must not write.' );

		EventDateOnly::backfill();

		$this->assertTrue( EventDateOnly::is_date_only( $date_only ) );
		$this->assertFalse( EventDateOnly::is_date_only( $midnight ) );
		$this->assertFalse( EventDateOnly::is_date_only( $timed ) );
	}

	public function test_calendar_exports_are_all_day(): void {
		$post_id = $this->make_event_post( '{"startDate":"' . $this->date() . '"}' );
		$this->assertTrue( EventDateOnly::is_date_only( $post_id ) );

		$ymd  = str_replace( '-', '', $this->date() );
		$next = gmdate( 'Ymd', strtotime( $this->date() . ' +1 day' ) );

		$ics = IcsBuilder::build( $post_id );
		$this->assertStringContainsString( 'DTSTART;VALUE=DATE:' . $ymd, $ics );
		$this->assertStringContainsString( 'DTEND;VALUE=DATE:' . $next, $ics );
		$this->assertStringNotContainsString( 'T000000', $ics );

		$event            = EventHydrator::parse_event_data( get_post( $post_id ) );
		$event['post_id'] = $post_id;
		$this->assertStringContainsString( 'dates=' . $ymd . '%2F' . $next, CalendarUrlBuilder::google( $event ) );
		$this->assertStringContainsString( 'allday=true', CalendarUrlBuilder::outlook( $event ) );
	}

	public function test_event_details_render_shows_time_tba_not_midnight(): void {
		$post_id = $this->make_event_post( '{"startDate":"' . $this->date() . '"}' );

		global $post;
		$post = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Mirrors the block renderer's current-post context.
		setup_postdata( $post );

		$attributes = array( 'startDate' => $this->date() );
		$content    = '';
		$block      = null;

		ob_start();
		require DATA_MACHINE_EVENTS_PLUGIN_DIR . 'inc/Blocks/EventDetails/render.php';
		$html = ob_get_clean();
		wp_reset_postdata();

		$this->assertStringContainsString( 'Time TBA', $html );
		$this->assertStringNotContainsString( '12:00', $html );
		$this->assertStringContainsString( '"startDate": "' . $this->date() . '"', $html );
	}
}
