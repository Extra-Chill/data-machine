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

use DataMachineEvents\Abilities\CalendarAbilities;
use DataMachineEvents\Abilities\EventUpdateAbilities;
use DataMachineEvents\Blocks\Calendar\Data\EventHydrator;
use DataMachineEvents\Blocks\Calendar\Display\DisplayVars;
use DataMachineEvents\Blocks\Calendar\Grid\MonthGridBuilder;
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

	public function test_january_22_keeps_its_calendar_date_in_new_york(): void {
		update_option( 'timezone_string', 'America/New_York' );
		$date    = '2027-01-22';
		$post_id = $this->upsert_event( 'Friday show with time TBA', array( 'startDate' => $date ) );
		$this->assertSame( $date . ' 00:00:00', EventDatesTable::get( $post_id )->start_datetime );

		// An explicit midnight on the same date still belongs to Thursday night.
		$midnight_id = $this->upsert_event( 'Thursday midnight concert', array( 'startDate' => $date, 'startTime' => '00:00' ) );
		$calendar    = new CalendarAbilities();
		foreach ( array( array( 'date_start' => $date, 'date_end' => $date ), array( 'month' => '2027-01' ) ) as $window ) {
			$result = $calendar->executeGetCalendarPage( $window + array( 'include_html' => false ) );
			$groups = array_column( $result['paged_date_groups'], 'events', 'date' );
			$this->assertSame( isset( $window['month'] ) ? 2 : 1, $result['total_event_count'] );
			$this->assertArrayHasKey( $date, $groups );
			$this->assertContains( $post_id, array_column( $groups[ $date ], 'post_id' ) );
			$this->assertNotContains( $midnight_id, array_column( $groups[ $date ], 'post_id' ) );
		}
		$this->assertContains( $midnight_id, array_column( $groups['2027-01-21'], 'post_id' ) );
		$this->assertNotContains( $post_id, array_column( $groups['2027-01-21'], 'post_id' ) );

		$grid  = MonthGridBuilder::build( '2027-01', $result['raw_date_groups'], '2027-01-01' );
		$cells = array_column( array_merge( ...array_column( $grid['rows'], 'cells' ) ), 'single_day_events', 'date' );
		$this->assertSame( array( $post_id ), array_column( $cells[ $date ], 'post_id' ) );

		// Exercise automatic page bounds with only the date-only event in scope:
		// the lower bound must not drop the placeholder at 00:00:00.
		$list = $calendar->executeGetCalendarPage(
			array(
				'event_search' => 'Friday show with time TBA',
				'include_html' => false,
				'past'         => current_time( 'mysql' ) > $date . ' 00:00:00',
			)
		);
		$this->assertSame( 1, $list['total_event_count'] );
		$this->assertSame( $date, $list['date_boundaries']['start_date'] );
		$list_groups = array_column( $list['paged_date_groups'], 'events', 'date' );
		$this->assertSame( array( $post_id ), array_column( $list_groups[ $date ], 'post_id' ) );

		// The unsearched venue archive can use the indexed row-query fast path.
		$venue_ids = wp_get_post_terms( $post_id, 'venue', array( 'fields' => 'ids' ) );
		$this->assertNotWPError( $venue_ids );
		$this->assertNotEmpty( $venue_ids );
		$archive = $calendar->executeGetCalendarPage(
			array(
				'archive_taxonomy' => 'venue',
				'archive_term_id'  => $venue_ids[0],
				'include_html'     => false,
				'past'             => current_time( 'mysql' ) > $date . ' 00:00:00',
			)
		);
		$archive_groups = array_column( $archive['paged_date_groups'], 'events', 'date' );
		$this->assertSame( array( $post_id ), array_column( $archive_groups[ $date ], 'post_id' ) );

		$event = EventHydrator::parse_event_data( get_post( $post_id ) );
		$this->assertSame( $date, DisplayVars::build( $event, array(), $post_id )['iso_start_date'] );
		$this->assertSame( $date, EventSchemaProvider::generateSchemaOrg( $event, array(), array(), $post_id )['startDate'] );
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

	public function test_indexed_row_mirrors_date_only_flag(): void {
		$post_id = $this->upsert_event( 'Index mirror show' );
		$this->assertSame( 1, $this->indexed_date_only( $post_id ) );

		$this->upsert_event( 'Index mirror show', array( 'startTime' => '20:00' ) );
		$this->assertSame( 0, $this->indexed_date_only( $post_id ) );

		EventDateOnly::mark( $post_id );
		$this->assertSame( 1, $this->indexed_date_only( $post_id ) );
		EventDateOnly::clear( $post_id );
		$this->assertSame( 0, $this->indexed_date_only( $post_id ) );
	}

	private function indexed_date_only( int $post_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT date_only FROM %i WHERE post_id = %d', EventDatesTable::table_name(), $post_id ) );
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
		update_option( 'timezone_string', 'America/New_York' );
		update_option( 'date_format', 'F j, Y' );
		$post_id = $this->make_event_post( '{"startDate":"2027-01-22"}' );

		global $post;
		$post = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Mirrors the block renderer's current-post context.
		setup_postdata( $post );

		$attributes = array( 'startDate' => '2027-01-22' );
		$content    = '';
		$block      = null;

		ob_start();
		require DATA_MACHINE_EVENTS_PLUGIN_DIR . 'inc/Blocks/EventDetails/render.php';
		$html = ob_get_clean();
		wp_reset_postdata();

		$this->assertStringContainsString( 'January 22, 2027', $html );
		$this->assertStringContainsString( 'Time TBA', $html );
		$this->assertStringNotContainsString( '12:00', $html );
		$this->assertStringContainsString( '"startDate": "2027-01-22"', $html );
	}
}
