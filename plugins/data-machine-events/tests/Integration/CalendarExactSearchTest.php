<?php
/**
 * Exact term ranking and pagination on the calendar's data paths.
 *
 * @package DataMachineEvents\Tests\Integration
 */

namespace DataMachineEvents\Tests\Integration;

use DataMachineEvents\Tests\Support\MusicPerformerFilters;
use DataMachineEvents\Abilities\CalendarAbilities;
use DataMachineEvents\Blocks\Calendar\Pagination\PageBoundary;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;
use WP_REST_Request;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/Support/MusicPerformerFilters.php';

class CalendarExactSearchTest extends WP_UnitTestCase {
	public function setUp(): void {
		parent::setUp();
		MusicPerformerFilters::install();
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		Venue_Taxonomy::register();
		register_taxonomy( 'artist', Event_Post_Type::POST_TYPE, array( 'public' => true ) );
	}

	public function test_exact_artist_ranks_above_earlier_text_and_partial_term_hits(): void {
		$lotus        = $this->term( 'Lotus' );
		$flying_lotus = $this->term( 'Flying Lotus' );
		$first        = $this->event( '+1 day', 'White Lotus World Tour' );
		$second       = $this->event( '+2 days', 'Office Drama', 'Description mentions Lotus.' );
		$third        = $this->event( '+3 days', 'DJ Set' );
		$exact_late   = $this->event( '+6 days', 'New Year Show' );
		$exact_early  = $this->event( '+5 days', 'Benefit Concert' );
		wp_set_object_terms( $third, (int) $flying_lotus['term_id'], 'artist' );
		wp_set_object_terms( $exact_late, (int) $lotus['term_id'], 'artist' );
		wp_set_object_terms( $exact_early, (int) $lotus['term_id'], 'artist' );

		$ability    = new CalendarAbilities();
		$result     = $ability->executeGetCalendarPage( array(
			'event_search' => '  lOtUs  ',
			'include_html' => false,
		) );
		$ranked_ids = array_column( $result['ranked_events'], 'post_id' );
		$this->assertSame( array( $exact_early, $exact_late, $first, $second, $third ), $ranked_ids );
		$this->assertSame(
			array(
				array(
					'taxonomy' => 'artist',
					'term_id'  => (int) $lotus['term_id'],
					'name'     => 'Lotus',
					'slug'     => 'lotus',
				),
			),
			$result['matched_terms']
		);

		$rest = $this->calendar_rest( array( 'event_search' => 'Lotus' ) );
		$this->assertSame( $ranked_ids, array_column( $rest['events'], 'id' ) );
		$this->assertSame( $result['matched_terms'], $rest['matched_terms'] );

		$chronological = $this->calendar_rest( array(
			'event_search'      => 'Lotus',
			'rank_exact_search' => 'false',
		) );
		$this->assertSame( array( $first, $second, $third, $exact_early, $exact_late ), array_column( $chronological['events'], 'id' ) );
		$this->assertSame( $result['matched_terms'], $chronological['matched_terms'] );

		$partial = $this->calendar_rest( array( 'event_search' => 'Lotu' ) );
		$this->assertSame( array_column( $chronological['events'], 'id' ), array_column( $partial['events'], 'id' ) );
		$this->assertSame( array(), $partial['matched_terms'] );
	}

	public function test_pagination_keeps_both_taxonomies_first_and_breaks_date_ties_by_id(): void {
		$artist = $this->term( 'Lotus' );
		$venue  = $this->term( 'Lotus', 'venue' );
		$first  = $this->event( '+1 day', 'White Lotus Tour' );
		$second = $this->event( '+2 days', 'Lotus Tribute' );
		$exact  = array();
		for ( $i = 0; $i <= PageBoundary::MIN_EVENTS_FOR_PAGINATION; ++$i ) {
			$id      = $this->event( '+7 days', 'Live Show ' . $i );
			$exact[] = $id;
			if ( 0 === $i % 2 ) {
				wp_set_object_terms( $id, (int) $artist['term_id'], 'artist' );
			}
			if ( 0 === $i || 1 === $i % 2 ) {
				wp_set_object_terms( $id, (int) $venue['term_id'], 'venue' );
			}
		}

		$page_one = $this->calendar_rest( array( 'event_search' => 'Lotus' ) );
		$page_two = $this->calendar_rest( array(
			'event_search' => 'Lotus',
			'paged'        => 2,
		) );
		$this->assertSame( 2, $page_one['pagination']['total_pages'] );
		$this->assertSame( count( $exact ) + 2, $page_one['pagination']['total_items'] );
		$this->assertSame( 2, $page_two['pagination']['current_page'] );
		$this->assertSame( array( 'artist', 'venue' ), array_column( $page_one['matched_terms'], 'taxonomy' ) );
		$this->assertSame( array_slice( $exact, 0, PageBoundary::MIN_EVENTS_FOR_PAGINATION ), array_column( $page_one['events'], 'id' ) );
		$this->assertSame( array( end( $exact ), $first, $second ), array_column( $page_two['events'], 'id' ) );
	}

	public function test_short_exact_venue_name_is_included_without_a_text_hit(): void {
		$venue  = $this->term( 'TV', 'venue' );
		$first  = $this->event( '+1 day', 'TV Trivia' );
		$tagged = $this->event( '+2 days', 'Open Mic' );
		wp_set_object_terms( $tagged, (int) $venue['term_id'], 'venue' );

		$result = $this->calendar_rest( array( 'event_search' => 'tv' ) );
		$this->assertSame( array( $tagged, $first ), array_column( $result['events'], 'id' ) );
		$this->assertSame( (int) $venue['term_id'], $result['matched_terms'][0]['term_id'] );
		$this->assertFalse( $result['search']['fallback'] );
	}

	private function term( string $name, string $taxonomy = 'artist' ): array {
		$term = wp_insert_term( $name, $taxonomy );
		$this->assertNotWPError( $term );
		return $term;
	}

	private function event( string $offset, string $title, string $content = '' ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
		$start   = current_datetime()->modify( $offset )->setTime( 19, 0 )->format( 'Y-m-d H:i:s' );
		$this->assertTrue( EventDatesTable::upsert( $post_id, $start ) );
		return $post_id;
	}

	private function calendar_rest( array $args ): array {
		$request = new WP_REST_Request( 'GET', '/datamachine/v1/events/calendar' );
		$request->set_header( 'Accept', 'application/json' );
		$request->set_query_params( $args );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return $response->get_data();
	}
}
