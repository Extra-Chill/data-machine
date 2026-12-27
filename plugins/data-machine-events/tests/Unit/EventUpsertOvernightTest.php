<?php
/**
 * Overnight normalization at the shared event upsert boundary.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\EventDatesTable;

require_once __DIR__ . '/EventUpsertTestCase.php';

class EventUpsertOvernightTest extends EventUpsertTestCase {

	/** @dataProvider overnight_shows */
	public function test_overnight_show_reaches_persistence_with_next_day_end( string $title, string $venue, string $start_time, string $end_time, bool $same_day_end ): void {
		$start_date = self::future_year() . '-12-31';
		$end_date   = ( (int) self::future_year() + 1 ) . '-01-01';
		$event      = array(
			'title'     => $title,
			'venue'     => $venue,
			'startDate' => $start_date,
			'startTime' => $start_time,
			'endTime'   => $end_time,
		);
		if ( $same_day_end ) {
			$event['endDate'] = $start_date;
		}

		add_filter(
			'datamachine_events_before_event_upsert_persistence',
			static function ( $allowed, array $context ) use ( $end_date, $end_time ) {
				self::assertSame( $end_date, $context['event']['endDate'] ?? '' );
				self::assertSame( $end_time, $context['event']['endTime'] ?? '' );
				return $allowed;
			},
			10,
			2
		);

		$result = $this->invoke_upsert( $event );
		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$post_id = (int) $result['data']['post_id'];
		$blocks  = parse_blocks( get_post_field( 'post_content', $post_id ) );
		$this->assertSame( $end_date, $blocks[0]['attrs']['endDate'] );
		$this->assertSame( $end_date . ' ' . $end_time . ( 5 === strlen( $end_time ) ? ':00' : '' ), EventDatesTable::get( $post_id )->end_datetime );
	}

	public static function overnight_shows(): array {
		// Synthetic dates and times based on the reported titles, not live source data.
		return array(
			array( 'Bob Schneider with Billy Harvey at The 8x10', 'The 8x10', '20:00', '01:00', false ),
			array( 'Meshell Ndegeocello with Noah Pierre Band at The 8x10', 'The 8x10', '21:00', '01:00', true ),
			array( 'feeble little horse at Brooklyn Steel (16+)', 'Brooklyn Steel', '19:30', '00:00', false ),
			array( 'The Emo Night Tour at Canal Club', 'Canal Club', '21:00:30', '02:00:30', true ),
			array( 'Cristian Castro at Bellco Theatre', 'Bellco Theatre', '20:00', '00:30', true ),
			array( 'Newen Afrobeat at Jazz Cafe', 'Jazz Cafe', '18:00', '02:00', false ),
		);
	}

	public function test_reimport_interprets_an_undated_end_against_the_current_start(): void {
		$date  = self::future_year() . '-07-10';
		$event = array(
			'title'           => 'Concert with revised end time',
			'venue'           => 'Concert Hall',
			'startDate'       => $date,
			'startTime'       => '20:00',
			'endDate'         => self::future_year() . '-07-11',
			'endTime'         => '01:00',
			'source_identity' => 'overnight-end-revision',
		);
		$created = $this->invoke_upsert( $event );
		$this->assertTrue( $created['success'] ?? false, wp_json_encode( $created ) );
		$post_id = (int) $created['data']['post_id'];
		$this->assertSame( $event['endDate'] . ' 01:00:00', EventDatesTable::get( $post_id )->end_datetime );

		unset( $event['endDate'] );
		$event['endTime'] = '23:00';
		$updated          = $this->invoke_upsert( $event );
		$this->assertTrue( $updated['success'] ?? false, wp_json_encode( $updated ) );
		$this->assertSame( $post_id, (int) $updated['data']['post_id'] );
		$this->assertSame( $date . ' 23:00:00', EventDatesTable::get( $post_id )->end_datetime );
	}

	public function test_truly_inverted_ranges_are_rejected_without_creating_posts(): void {
		$year  = self::future_year();
		$event = array(
			'title'     => 'Inverted Concert',
			'venue'     => 'Concert Hall',
			'startDate' => $year . '-07-10',
			'startTime' => '18:00',
			'endTime'   => '02:00:01',
		);
		foreach ( array( '', $year . '-07-10', $year . '-07-09' ) as $end_date ) {
			$result = $this->invoke_upsert( array_merge( $event, array( 'endDate' => $end_date ) ) );
			$this->assertFalse( $result['success'] );
			$this->assertSame( 'event_upsert_invalid_range', $result['error_code'] );
		}
		$this->assertSame( 0, $this->countEventsWithTitle( $event['title'] ) );
	}
}
