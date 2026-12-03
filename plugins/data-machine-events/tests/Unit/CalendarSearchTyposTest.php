<?php
/**
 * Calendar search typo fallback tests.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Abilities\CalendarAbilities;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventSearchTerms;
use WP_UnitTestCase;

/** Exercise typo fallback with real calendar queries and taxonomy fixtures. */
class CalendarSearchTyposTest extends WP_UnitTestCase {

	/** Register test taxonomies and prepare the event dates table. */
	public function setUp(): void {
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		parent::setUp();
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		register_taxonomy( 'test_search_venue', Event_Post_Type::POST_TYPE, array( 'public' => true ) );
		register_taxonomy( 'test_search_artist', Event_Post_Type::POST_TYPE, array( 'public' => true ) );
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

	/** Strict matches win until the active archive excludes them. */
	public function test_calendar_uses_typos_only_when_strict_search_is_empty_in_scope(): void {
		$date   = current_datetime()->modify( '+1 day' )->format( 'Y-m-d' );
		$exact  = $this->seed_event( 'Starlite Celebration', $date );
		$show   = $this->seed_event( 'Evening Concert', $date );
		$venue  = wp_insert_term( 'The Starlight Motor Inn', 'test_search_venue' );
		$artist = wp_insert_term( 'Burgundy Lounge', 'test_search_artist' );
		$this->assertNotWPError( $venue );
		$this->assertNotWPError( $artist );
		wp_set_object_terms( $show, array( (int) $venue['term_id'] ), 'test_search_venue' );
		wp_set_object_terms( $show, array( (int) $artist['term_id'] ), 'test_search_artist' );

		$calendar = new CalendarAbilities();
		$base     = array(
			'date_start'   => $date,
			'date_end'     => $date,
			'include_html' => false,
		);
		$strict   = $calendar->executeGetCalendarPage( $base + array( 'event_search' => 'Starlite' ) );
		$this->assertFalse( $strict['fallback'] );
		$this->assertSame( array( $exact ), array_column( $strict['paged_date_groups'][0]['events'], 'post_id' ) );

		$base['archive_taxonomy'] = 'test_search_venue';
		$base['archive_term_id']  = (int) $venue['term_id'];
		$searches                = array(
			'Starlite'        => true,
			'burgandy'        => true,
			'motro'           => true,
			'starlig'         => false,
			'Burgundy Lounge' => false,
		);
		foreach ( $searches as $search => $fallback ) {
			$result = $calendar->executeGetCalendarPage( $base + array( 'event_search' => $search ) );
			$this->assertSame( $fallback, $result['fallback'], $search );
			$this->assertSame( 1, $result['total_event_count'], $search );
			$this->assertSame( array( $show ), array_column( $result['paged_date_groups'][0]['events'], 'post_id' ), $search );
		}

		$short = $calendar->executeGetCalendarPage( $base + array( 'event_search' => 'str' ) );
		$this->assertFalse( $short['fallback'] );
		$this->assertSame( 0, $short['total_event_count'] );
	}

	/**
	 * Insert used terms without creating posts or relationships for each one.
	 *
	 * @param string $taxonomy Fixture taxonomy.
	 * @param int    $total    Number of filler terms.
	 */
	private function seed_used_terms( string $taxonomy, int $total ): void {
		global $wpdb;

		for ( $i = 0; $i < $total; ++$i ) {
			$name = 'Filler ' . $taxonomy . ' ' . $i;
			$wpdb->insert( $wpdb->terms, array( 'name' => $name, 'slug' => sanitize_title( $name ) ) );
			$wpdb->insert(
				$wpdb->term_taxonomy,
				array(
					'term_id'  => $wpdb->insert_id,
					'taxonomy' => $taxonomy,
					'count'    => 1,
				)
			);
		}
	}

	/** A popular recent term beats older terms when the pool is full. */
	public function test_typo_pool_prefers_popular_recent_terms(): void {
		global $wpdb;

		$taxonomies = static fn() => array( 'test_search_venue' );
		$this->seed_used_terms( 'test_search_venue', EventSearchTerms::MAX_CANDIDATES );
		$venue     = wp_insert_term( 'Burgundy Lounge', 'test_search_venue' );
		$unpopular = wp_insert_term( 'Starlight Inn', 'test_search_venue' );
		$this->assertNotWPError( $venue );
		$this->assertNotWPError( $unpopular );
		$wpdb->update( $wpdb->term_taxonomy, array( 'count' => 195 ), array( 'term_taxonomy_id' => $venue['term_taxonomy_id'] ) );
		$wpdb->update( $wpdb->term_taxonomy, array( 'count' => 1 ), array( 'term_taxonomy_id' => $unpopular['term_taxonomy_id'] ) );

		add_filter( 'data_machine_events_search_taxonomies', $taxonomies );
		try {
			$this->assertSame( array( (int) $venue['term_taxonomy_id'] ), EventSearchTerms::fuzzyTermTaxonomyIds( 'burgandy' ) );
			$this->assertSame( array(), EventSearchTerms::fuzzyTermTaxonomyIds( 'starlite' ), 'A later term tied on usage stays outside the cap.' );
		} finally {
			remove_filter( 'data_machine_events_search_taxonomies', $taxonomies );
		}
	}

	/** A small taxonomy can lend its unused slots even to an earlier taxonomy. */
	public function test_typo_pool_redistributes_unused_taxonomy_share(): void {
		global $wpdb;

		$taxonomies = static fn() => array( 'test_search_artist', 'test_search_venue' );
		$this->seed_used_terms( 'test_search_artist', intdiv( EventSearchTerms::MAX_CANDIDATES, 2 ) );
		$artist = wp_insert_term( 'Burgundy Ensemble', 'test_search_artist' );
		$venue  = wp_insert_term( 'Burgundy Lounge', 'test_search_venue' );
		$this->assertNotWPError( $artist );
		$this->assertNotWPError( $venue );
		foreach ( array( $artist, $venue ) as $term ) {
			$wpdb->update( $wpdb->term_taxonomy, array( 'count' => 1 ), array( 'term_taxonomy_id' => $term['term_taxonomy_id'] ) );
		}

		add_filter( 'data_machine_events_search_taxonomies', $taxonomies );
		try {
			$this->assertSame(
				array( (int) $artist['term_taxonomy_id'], (int) $venue['term_taxonomy_id'] ),
				EventSearchTerms::fuzzyTermTaxonomyIds( 'burgandy' )
			);
		} finally {
			remove_filter( 'data_machine_events_search_taxonomies', $taxonomies );
		}
	}

	/** Keep the pool and result bounds, reuse the pool, and invalidate on term edits. */
	public function test_typo_pool_and_matches_are_capped_and_cached(): void {
		global $wpdb;

		$event    = $this->seed_event( 'Pool fixture', current_datetime()->modify( '+1 day' )->format( 'Y-m-d' ) );
		$term_ids = array();
		for ( $i = 0; $i <= EventSearchTerms::MAX_MATCHES; ++$i ) {
			$term = wp_insert_term( 'Burgundy ' . $i, 'test_search_venue' );
			$this->assertNotWPError( $term );
			$term_ids[] = (int) $term['term_id'];
		}
		wp_set_object_terms( $event, $term_ids, 'test_search_venue' );

		$limits   = array();
		$observer = static function ( string $sql ) use ( $wpdb, &$limits ): string {
			if ( str_contains( $sql, "FROM {$wpdb->term_taxonomy}" ) && preg_match( '/ORDER BY count DESC, term_taxonomy_id ASC LIMIT (\d+)/', $sql, $match ) ) {
				$limits[] = (int) $match[1];
			}
			return $sql;
		};
		add_filter( 'query', $observer );
		try {
			$matches = EventSearchTerms::fuzzyTermTaxonomyIds( 'burgandy' );
			$this->assertCount( EventSearchTerms::MAX_MATCHES, $matches );
			$expected_limits = array( count( $term_ids ) );
			$this->assertSame( $expected_limits, $limits );
			$limits = array();
			$this->assertSame( $matches, EventSearchTerms::fuzzyTermTaxonomyIds( 'burgndy' ) );
			$this->assertSame( array(), $limits, 'A different typo reuses the pool.' );

			wp_update_term( $term_ids[0], 'test_search_venue', array( 'name' => 'Unrelated Name' ) );
			$this->assertNotSame( $matches, EventSearchTerms::fuzzyTermTaxonomyIds( 'burgandy' ) );
			$this->assertSame( $expected_limits, $limits, 'Renaming a term refreshes the pool.' );
		} finally {
			remove_filter( 'query', $observer );
		}
	}
}
