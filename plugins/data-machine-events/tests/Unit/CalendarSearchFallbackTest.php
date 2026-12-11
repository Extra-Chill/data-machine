<?php
/**
 * Calendar search fallback tests.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Abilities\CalendarAbilities;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use WP_UnitTestCase;

/** Exercise the host fallback filter with real calendar queries. */
class CalendarSearchFallbackTest extends WP_UnitTestCase {

	/** Register a test taxonomy and prepare the event dates table. */
	public function setUp(): void {
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		parent::setUp();
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		register_taxonomy( 'test_search_venue', Event_Post_Type::POST_TYPE, array( 'public' => true ) );
	}

	/**
	 * Create a published event with a calendar date.
	 *
	 * @param string $title Event title.
	 * @param string $date  Local date in Y-m-d format.
	 * @return int Event ID.
	 */
	private function seed_event( string $title, string $date ): int {
		$id = self::factory()->post->create(
			array(
				'post_title'  => $title,
				'post_type'   => Event_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		EventDatesTable::upsert( $id, $date . ' 20:00:00', $date . ' 22:00:00', 'publish' );

		return $id;
	}

	/** Normalized term lookup still works, but a typo is not corrected by default. */
	public function test_calendar_does_not_correct_typos_by_default(): void {
		$date  = current_datetime()->modify( '+1 day' )->format( 'Y-m-d' );
		$show  = $this->seed_event( 'Evening Concert', $date );
		$venue = wp_insert_term( 'The Starlight Motor Inn', 'test_search_venue' );
		$this->assertNotWPError( $venue );
		wp_set_object_terms( $show, array( (int) $venue['term_id'] ), 'test_search_venue' );

		$calendar = new CalendarAbilities();
		$base     = array(
			'date_start'   => $date,
			'date_end'     => $date,
			'include_html' => false,
		);
		$normal   = $calendar->executeGetCalendarPage( $base + array( 'event_search' => 'starlig' ) );
		$this->assertFalse( $normal['fallback'] );
		$this->assertSame( 1, $normal['total_event_count'] );
		$this->assertSame( array( $show ), array_column( $normal['paged_date_groups'][0]['events'], 'post_id' ) );

		$miss = $calendar->executeGetCalendarPage( $base + array( 'event_search' => 'Starlite' ) );
		$this->assertFalse( $miss['fallback'] );
		$this->assertSame( 0, $miss['total_event_count'] );
	}

	/** A host can provide fallback IDs only after a miss in the active scope. */
	public function test_calendar_uses_host_fallback_terms_after_a_scoped_miss(): void {
		$date  = current_datetime()->modify( '+1 day' )->format( 'Y-m-d' );
		$exact = $this->seed_event( 'Starlite Celebration', $date );
		$show  = $this->seed_event( 'Evening Concert', $date );
		$later = $this->seed_event( 'Another Concert', current_datetime()->modify( '+2 days' )->format( 'Y-m-d' ) );
		$venue = wp_insert_term( 'The Starlight Motor Inn', 'test_search_venue' );
		$this->assertNotWPError( $venue );
		$term_id = (int) $venue['term_id'];
		$tt_id   = (int) $venue['term_taxonomy_id'];
		wp_set_object_terms( $show, array( $term_id ), 'test_search_venue' );
		wp_set_object_terms( $later, array( $term_id ), 'test_search_venue' );

		$calls  = 0;
		$supply = function ( array $ids, string $search, array $context ) use ( &$calls, $date, $term_id, $tt_id ): array {
			++$calls;
			$this->assertSame( array(), $ids );
			$this->assertSame( 'Starlite', $search );
			$this->assertSame( $date, $context['date_end'] );
			$this->assertSame( 'test_search_venue', $context['archive_taxonomy'] );
			$this->assertSame( $term_id, $context['archive_term_id'] );

			return array( $tt_id );
		};

		$calendar = new CalendarAbilities();
		$base     = array(
			'date_start'   => $date,
			'date_end'     => $date,
			'include_html' => false,
			'event_search' => 'Starlite',
		);
		add_filter( 'data_machine_events_search_fallback_term_ids', $supply, 10, 3 );
		try {
			$strict = $calendar->executeGetCalendarPage( $base );
			$this->assertSame( 0, $calls );
			$this->assertFalse( $strict['fallback'] );
			$this->assertSame( array( $exact ), array_column( $strict['paged_date_groups'][0]['events'], 'post_id' ) );

			$result = $calendar->executeGetCalendarPage(
				$base + array(
					'archive_taxonomy' => 'test_search_venue',
					'archive_term_id'  => $term_id,
				)
			);
			$this->assertSame( 1, $calls );
			$this->assertTrue( $result['fallback'] );
			$this->assertSame( 1, $result['total_event_count'] );
			$this->assertSame( array( $show ), array_column( $result['paged_date_groups'][0]['events'], 'post_id' ) );
		} finally {
			remove_filter( 'data_machine_events_search_fallback_term_ids', $supply );
		}
	}
}
