<?php
/**
 * Host-corrected calendar search query tests.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Abilities\CalendarAbilities;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use WP_UnitTestCase;

/** Exercise data_machine_events_search_corrected_query with real calendar queries. */
class CalendarSearchCorrectedQueryTest extends WP_UnitTestCase {

	private const FILTER = 'data_machine_events_search_corrected_query';

	/** Prepare the event dates table and post type. */
	public function setUp(): void {
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		parent::setUp();
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		register_taxonomy( 'test_corrected_artist', Event_Post_Type::POST_TYPE, array( 'public' => true ) );
	}

	/** Remove host filters added by a test. */
	public function tearDown(): void {
		remove_all_filters( self::FILTER );
		remove_all_filters( 'data_machine_events_search_fallback_term_ids' );
		parent::tearDown();
	}

	/**
	 * Create a published event with a calendar date.
	 *
	 * @param string $title   Event title.
	 * @param string $content Event content.
	 * @param string $date    Local date in Y-m-d format.
	 * @return int Event ID.
	 */
	private function seed_event( string $title, string $content, string $date ): int {
		$id = self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
			)
		);
		EventDatesTable::upsert( $id, $date . ' 20:00:00', $date . ' 22:00:00', 'publish' );

		return $id;
	}

	/**
	 * Post IDs across all date groups.
	 *
	 * @param array $result Calendar result.
	 * @return int[]
	 */
	private function result_post_ids( array $result ): array {
		$ids = array();
		foreach ( $result['paged_date_groups'] as $group ) {
			$ids = array_merge( $ids, array_column( $group['events'], 'post_id' ) );
		}

		return $ids;
	}

	/**
	 * Seed a corrected name present in a title, a body and a term.
	 *
	 * @return array{name: string, typo: string, date: string, ids: int[], unrelated: int}
	 */
	private function seed_fixture(): array {
		$suffix = strtolower( wp_generate_password( 6, false ) );
		$name   = 'Zorbulon Moyo ' . $suffix;
		$typo   = 'Zorbulon Moya ' . $suffix;
		$date   = current_datetime()->modify( '+3 days' )->format( 'Y-m-d' );

		$title   = $this->seed_event( $name . ' live', '', $date );
		$content = $this->seed_event( 'Psych night', 'Featuring ' . $name . ' and friends.', $date );
		$tagged  = $this->seed_event( 'Late show', '', $date );
		$term    = wp_insert_term( $name, 'test_corrected_artist' );
		$this->assertNotWPError( $term );
		wp_set_object_terms( $tagged, array( (int) $term['term_id'] ), 'test_corrected_artist' );
		$unrelated = $this->seed_event( 'Unrelated concert', 'Nothing to see.', $date );

		return array(
			'name'      => $name,
			'typo'      => $typo,
			'date'      => $date,
			'ids'       => array( $title, $content, $tagged ),
			'unrelated' => $unrelated,
		);
	}

	/** The corrected query drives a full search over titles, content and terms. */
	public function test_corrected_query_reruns_full_search(): void {
		$fixture = $this->seed_fixture();
		$seen    = array();
		add_filter(
			self::FILTER,
			static function ( $corrected, $search, $context ) use ( $fixture, &$seen ) {
				$seen[] = array( $corrected, $search, $context['date_start'] ?? null );
				return $search === $fixture['typo'] ? $fixture['name'] : $corrected;
			},
			10,
			3
		);
		$term_fallback_calls = 0;
		add_filter(
			'data_machine_events_search_fallback_term_ids',
			static function ( $tt_ids ) use ( &$term_fallback_calls ) {
				++$term_fallback_calls;
				return $tt_ids;
			}
		);

		$result = ( new CalendarAbilities() )->executeGetCalendarPage(
			array(
				'event_search' => $fixture['typo'],
				'date_start'   => $fixture['date'],
				'date_end'     => $fixture['date'],
				'include_html' => true,
			)
		);

		$this->assertSame( array( array( '', $fixture['typo'], $fixture['date'] ) ), $seen, 'The filter runs once with the typed search.' );
		$this->assertTrue( $result['fallback'] );
		$this->assertSame( $fixture['name'], $result['corrected_query'] );
		$this->assertSame( 'No exact matches, showing close results.', $result['search_notice'] );
		$this->assertSame( 3, $result['total_event_count'] );
		$this->assertEqualsCanonicalizing( $fixture['ids'], $this->result_post_ids( $result ) );
		$this->assertNotContains( $fixture['unrelated'], $this->result_post_ids( $result ) );
		$this->assertSame( 0, $term_fallback_calls, 'A successful correction skips the term-ID fallback.' );
		$this->assertStringContainsString( 'data-machine-events-search-notice', $result['html']['events'] );
	}

	/** The correction is attempted at most once, even when it also finds nothing. */
	public function test_corrected_query_is_retried_at_most_once(): void {
		$fixture = $this->seed_fixture();
		$calls   = 0;
		add_filter(
			self::FILTER,
			static function () use ( &$calls ) {
				++$calls;
				return 'Still Absent ' . $calls;
			}
		);
		$term_fallback_searches = array();
		add_filter(
			'data_machine_events_search_fallback_term_ids',
			static function ( $tt_ids, $search ) use ( &$term_fallback_searches ) {
				$term_fallback_searches[] = $search;
				return array();
			},
			10,
			2
		);

		$result = ( new CalendarAbilities() )->executeGetCalendarPage(
			array(
				'event_search' => $fixture['typo'],
				'include_html' => false,
			)
		);

		$this->assertSame( 1, $calls );
		$this->assertSame( array( $fixture['typo'] ), $term_fallback_searches, 'The term-ID fallback still runs for the typed search.' );
		$this->assertFalse( $result['fallback'] );
		$this->assertSame( '', $result['corrected_query'] );
		$this->assertSame( '', $result['search_notice'] );
		$this->assertSame( 0, $result['total_event_count'] );
	}

	/** Empty or unchanged returns keep the current behavior, including the term-ID fallback. */
	public function test_empty_or_unchanged_correction_keeps_current_behavior(): void {
		$fixture  = $this->seed_fixture();
		$calendar = new CalendarAbilities();
		$tagged   = $fixture['ids'][2];
		$term     = get_term_by( 'name', $fixture['name'], 'test_corrected_artist' );
		$this->assertInstanceOf( \WP_Term::class, $term );

		foreach ( array( '', '   ', 'same' ) as $return ) {
			add_filter(
				self::FILTER,
				static function ( $corrected, $search ) use ( $return ) {
					return 'same' === $return ? $search : $return;
				},
				10,
				2
			);

			add_filter( 'data_machine_events_search_fallback_term_ids', '__return_empty_array' );
			$empty = $calendar->executeGetCalendarPage(
				array(
					'event_search' => $fixture['typo'],
					'include_html' => false,
				)
			);
			$this->assertFalse( $empty['fallback'], $return );
			$this->assertSame( '', $empty['corrected_query'], $return );
			$this->assertSame( 0, $empty['total_event_count'], $return );

			remove_all_filters( 'data_machine_events_search_fallback_term_ids' );
			add_filter(
				'data_machine_events_search_fallback_term_ids',
				static fn() => array( (int) $term->term_taxonomy_id )
			);
			$term_only = $calendar->executeGetCalendarPage(
				array(
					'event_search' => $fixture['typo'],
					'include_html' => false,
				)
			);
			$this->assertTrue( $term_only['fallback'], $return );
			$this->assertSame( '', $term_only['corrected_query'], $return );
			$this->assertSame( array( $tagged ), $this->result_post_ids( $term_only ), 'Term-ID fallback only filters by the term.' );

			remove_all_filters( self::FILTER );
			remove_all_filters( 'data_machine_events_search_fallback_term_ids' );
		}
	}

	/** Searches with results never consult the correction filter. */
	public function test_correction_filter_is_skipped_when_search_has_results(): void {
		$fixture = $this->seed_fixture();
		$calls   = 0;
		add_filter(
			self::FILTER,
			static function () use ( &$calls ) {
				++$calls;
				return 'Unrelated concert';
			}
		);

		$result = ( new CalendarAbilities() )->executeGetCalendarPage(
			array(
				'event_search' => $fixture['name'],
				'include_html' => false,
			)
		);

		$this->assertSame( 0, $calls );
		$this->assertFalse( $result['fallback'] );
		$this->assertSame( 3, $result['total_event_count'] );
	}
}
