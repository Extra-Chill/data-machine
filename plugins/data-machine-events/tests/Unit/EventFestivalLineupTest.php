<?php
namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\DuplicateDetection\EventDuplicateStrategy;

require_once __DIR__ . '/EventUpsertTestCase.php';

class EventFestivalLineupTest extends EventUpsertTestCase {
	private int $venue;
	private int $festival;

	public function setUp(): void {
		parent::setUp();
		foreach ( array( 'artist', 'festival' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, Event_Post_Type::POST_TYPE );
			}
		}
		$this->venue = (int) wp_insert_term( 'The Royal American', 'venue' )['term_id'];
		update_term_meta( $this->venue, '_venue_city', 'Charleston' );
		update_term_meta( $this->venue, '_venue_state', 'SC' );
		$this->festival = self::factory()->post->create( array(
			'post_type' => Event_Post_Type::POST_TYPE,
			'post_status' => 'publish',
			'post_title' => '6th Annual Boogieman Halloween Festival',
			'post_content' => 'Canonical festival description',
		) );
		wp_set_object_terms( $this->festival, array( $this->venue ), 'venue' );
		EventDatesTable::upsert( $this->festival, '2027-10-31 13:00:00', '2027-10-31 18:00:00' );
	}

	public function test_festival_venue_variants_resolve_without_creating_junk(): void {
		foreach ( array( ' @ ', ' at ', ' - ', ' — ' ) as $separator ) {
			$name = 'Boogieman Halloween Festival' . $separator . 'The Royal American';
			$parsed = Venue_Taxonomy::parse_festival_venue( $name, array( 'city' => 'Charleston', 'state' => 'SC' ) );
			$this->assertSame( 'The Royal American', $parsed['venue'] );
			$this->assertSame( 'Boogieman Halloween Festival', $parsed['festival'] );
			$result = Venue_Taxonomy::find_or_create_venue( $name, array( 'city' => 'Charleston', 'state' => 'SC' ) );
			$this->assertSame( $this->venue, (int) $result['term_id'] );
			$this->assertEmpty( term_exists( $name, 'venue' ) );
		}
		$this->assertSame( '', Venue_Taxonomy::parse_festival_venue( 'Festival @ Unknown Venue' )['festival'] );
	}

	public function test_venue_names_containing_separators_keep_their_full_name(): void {
		$venue = (int) wp_insert_term( 'Spa Beach Park at St. Pete Pier', 'venue' )['term_id'];
		update_term_meta( $venue, '_venue_city', 'Saint Petersburg' );
		update_term_meta( $venue, '_venue_state', 'FL' );
		$location = array( 'city' => 'Saint Petersburg', 'state' => 'FL' );
		foreach ( array( ' @ ', ' at ' ) as $separator ) {
			$parsed = Venue_Taxonomy::parse_festival_venue( 'Florida Fin Fest' . $separator . 'Spa Beach Park at St. Pete Pier', $location );
			$this->assertSame( 'Spa Beach Park at St. Pete Pier', $parsed['venue'] );
			$this->assertSame( 'Florida Fin Fest', $parsed['festival'] );
		}
	}

	public function test_explicit_festival_is_assigned_on_create(): void {
		$result = $this->invoke_upsert(
			array(
				'title'      => 'Fin Fest Day One',
				'startDate'  => '2027-11-13',
				'startTime'  => '12:00',
				'venue'      => 'The Royal American',
				'venueCity'  => 'Charleston',
				'venueState' => 'SC',
				'performer'  => 'Dani Rucker',
			),
			array( 'explicit_festival' => 'Florida Fin Fest' )
		);
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( array( 'Florida Fin Fest' ), wp_get_post_terms( $result['data']['post_id'], 'festival', array( 'fields' => 'names' ) ) );
	}

	public function test_artist_set_merges_lineup_without_rewriting_festival(): void {
		wp_set_object_terms( $this->festival, 'Original Artist', 'artist' );
		$before = get_post( $this->festival )->to_array();
		$dates = EventDatesTable::get( $this->festival );
		$result = $this->invoke_upsert( array(
			'title' => 'The Saint Cecilia at Boogieman Halloween Festival — The Royal American, Charleston',
			'startDate' => '2027-10-31',
			'startTime' => '19:00',
			'venue' => 'Boogieman Halloween Festival @ The Royal American',
			'venueCity' => 'Charleston',
			'venueState' => 'SC',
			'performer' => 'The Saint Cecilia',
			'description' => 'Artist set description',
			'ticketUrl' => 'https://link.seated.com/example',
		) );
		$this->assertSame( $this->festival, $result['data']['post_id'] ?? 0, wp_json_encode( $result ) );
		$this->assertSame( $before, get_post( $this->festival )->to_array() );
		$this->assertEquals( $dates, EventDatesTable::get( $this->festival ) );
		$this->assertSame( array( $this->venue ), wp_get_post_terms( $this->festival, 'venue', array( 'fields' => 'ids' ) ) );
		$this->assertEqualsCanonicalizing( array( 'Original Artist', 'The Saint Cecilia' ), wp_get_post_terms( $this->festival, 'artist', array( 'fields' => 'names' ) ) );
		$this->assertSame( array( 'Boogieman Halloween Festival' ), wp_get_post_terms( $this->festival, 'festival', array( 'fields' => 'names' ) ) );
	}

	public function test_venue_string_alone_supplies_festival_context(): void {
		$result = EventDuplicateStrategy::check( array(
			'title' => 'The Saint Cecilia',
			'context' => array( 'venue' => 'Boogieman Halloween Festival @ The Royal American', 'startDate' => '2027-10-31 19:00:00' ),
		) );
		$this->assertSame( $this->festival, $result['match']['post_id'] );
		$this->assertSame( 'append_terms', $result['match']['merge_mode'] );
	}

	public function test_taxonomy_only_festival_context_matches(): void {
		wp_update_post( array( 'ID' => $this->festival, 'post_title' => 'Halloween Celebration' ) );
		wp_set_object_terms( $this->festival, 'Boogieman Halloween Festival', 'festival' );
		EventDatesTable::upsert( $this->festival, '2027-10-31 13:00:00', '2027-10-31 18:00:00' );
		$result = EventDuplicateStrategy::check( array(
			'title' => 'The Saint Cecilia',
			'context' => array( 'festival' => 'Boogieman Halloween Festival', 'venue_term_id' => $this->venue, 'startDate' => '2027-10-31 19:00:00' ),
		) );
		$this->assertSame( $this->festival, $result['match']['post_id'] );
		$this->assertSame( 'append_terms', $result['match']['merge_mode'] );
	}

	public function test_same_location_venue_matches_festival(): void {
		$alias = (int) wp_insert_term( 'Royal American Outdoor Stage', 'venue' )['term_id'];
		foreach ( array( $alias, $this->venue ) as $term_id ) {
			update_term_meta( $term_id, '_venue_address', '970 Morrison Drive' );
			update_term_meta( $term_id, '_venue_city', 'Charleston' );
			update_term_meta( $term_id, '_venue_state', 'SC' );
		}
		$result = EventDuplicateStrategy::check( array(
			'title' => 'The Saint Cecilia at Boogieman Halloween Festival',
			'context' => array( 'venue_term_id' => $alias, 'startDate' => '2027-10-31 19:00:00' ),
		) );
		$this->assertSame( $this->festival, $result['match']['post_id'] );
		$this->assertSame( 'append_terms', $result['match']['merge_mode'] );
	}

	public function test_festival_context_does_not_match_another_date_or_venue(): void {
		$other_venue = (int) wp_insert_term( 'Another Venue', 'venue' )['term_id'];
		foreach ( array( array( $this->venue, '2027-11-01' ), array( $other_venue, '2027-10-31' ) ) as $case ) {
			$this->assertNull( EventDuplicateStrategy::check( array(
				'title' => 'The Saint Cecilia at Boogieman Halloween Festival',
				'context' => array( 'venue_term_id' => $case[0], 'startDate' => $case[1] . ' 19:00:00' ),
			) ) );
		}
	}

	public function test_unrelated_show_at_same_venue_and_date_is_not_festival_match(): void {
		$show = self::factory()->post->create( array(
			'post_type' => Event_Post_Type::POST_TYPE,
			'post_status' => 'publish',
			'post_title' => 'Early Jazz Quartet',
		) );
		wp_set_object_terms( $show, array( $this->venue ), 'venue' );
		EventDatesTable::upsert( $show, '2027-10-31 17:00:00' );
		$this->assertNull( EventDuplicateStrategy::check( array(
			'title' => 'An Unrelated Band',
			'context' => array( 'venue_term_id' => $this->venue, 'venue' => 'The Royal American', 'startDate' => '2027-10-31 19:00:00' ),
		) ) );
	}

	public function test_festival_listing_matches_despite_year_ordinal_and_time_difference(): void {
		wp_set_object_terms( $this->festival, 'Boogieman Halloween Festival', 'festival' );
		$this->assertEmpty( get_post_meta( $this->festival, '_datamachine_event_source_identity', true ) );
		foreach ( array( 'Boogieman Halloween Festival 2027', 'BOOGIEMAN Halloween Festival 2027' ) as $title ) {
			$result = EventDuplicateStrategy::check( array(
				'title' => $title,
				'context' => array( 'venue_term_id' => $this->venue, 'startDate' => '2027-10-31 19:00:00' ),
			) );
			$this->assertSame( $this->festival, $result['match']['post_id'] ?? 0 );
			$this->assertArrayNotHasKey( 'merge_mode', $result['match'] );
		}
		$result = $this->invoke_upsert( array(
			'title' => 'Boogieman Halloween Festival 2027',
			'startDate' => '2027-10-31',
			'startTime' => '19:00',
			'venue' => 'The Royal American',
			'venueCity' => 'Charleston',
			'venueState' => 'SC',
			'description' => 'Festival listing from an artist feed',
		) );
		$this->assertSame( $this->festival, $result['data']['post_id'] ?? 0, wp_json_encode( $result ) );
		$dates = EventDatesTable::get( $this->festival );
		$this->assertSame( '2027-10-31 19:00:00', $dates->start_datetime );
		$this->assertNull( $dates->end_datetime, 'The old 18:00 end must not follow the revised start into the updated listing.' );
	}

	public function test_festival_listing_matches_by_term_when_canonical_title_differs(): void {
		wp_update_post( array( 'ID' => $this->festival, 'post_title' => 'Halloween Celebration' ) );
		// Saving a post without an event-details block clears its date row by
		// design (event-dates-sync.php), so restore the fixture's schedule.
		EventDatesTable::upsert( $this->festival, '2027-10-31 13:00:00', '2027-10-31 18:00:00' );
		wp_set_object_terms( $this->festival, 'Boogieman Halloween Festival', 'festival' );
		$result = EventDuplicateStrategy::check( array(
			'title' => 'Boogieman Halloween Festival 2027',
			'context' => array( 'venue_term_id' => $this->venue, 'startDate' => '2027-10-31 19:00:00' ),
		) );
		$this->assertSame( $this->festival, $result['match']['post_id'] ?? 0 );
		$this->assertArrayNotHasKey( 'merge_mode', $result['match'] );
	}

	public function test_title_only_festival_listing_matches_without_taxonomy(): void {
		$result = EventDuplicateStrategy::check( array(
			'title' => 'Boogieman Halloween Festival 2027',
			'context' => array( 'venue_term_id' => $this->venue, 'startDate' => '2027-10-31 19:00:00' ),
		) );
		$this->assertSame( $this->festival, $result['match']['post_id'] ?? 0 );
		$this->assertArrayNotHasKey( 'merge_mode', $result['match'] );
	}

	public function test_festival_listing_requires_same_venue_and_date(): void {
		$other = (int) wp_insert_term( 'Another Venue', 'venue' )['term_id'];
		foreach ( array( array( $other, '2027-10-31' ), array( $this->venue, '2027-11-01' ) ) as $case ) {
			$this->assertNull( EventDuplicateStrategy::check( array(
				'title' => 'Boogieman Halloween Festival 2027',
				'context' => array( 'venue_term_id' => $case[0], 'startDate' => $case[1] . ' 19:00:00' ),
			) ) );
		}
	}

	public function test_festival_listing_reimport_is_not_a_lineup_merge(): void {
		foreach ( array( '6th Annual Boogieman Halloween Festival', 'Boogieman Halloween Festival 2027' ) as $title ) {
			$result = EventDuplicateStrategy::check( array(
				'title' => $title,
				'context' => array( 'venue_term_id' => $this->venue, 'venue' => 'The Royal American', 'startDate' => '2027-10-31 13:00:00' ),
			) );
			$this->assertNotSame( 'append_terms', $result['match']['merge_mode'] ?? '', $title );
		}
	}

	/** Create a venue with city and address, as imports store it. */
	private function make_venue( string $name, string $address, string $city = 'New York', string $state = 'NY' ): int {
		$id = (int) wp_insert_term( $name, 'venue' )['term_id'];
		update_term_meta( $id, '_venue_address', $address );
		update_term_meta( $id, '_venue_city', $city );
		update_term_meta( $id, '_venue_state', $state );
		return $id;
	}

	/** Create a published event with a festival term. */
	private function make_event( string $title, int $venue, string $festival, string $start = '2027-01-12 19:00:00' ): int {
		$id = self::factory()->post->create( array(
			'post_type' => Event_Post_Type::POST_TYPE,
			'post_status' => 'publish',
			'post_title' => $title,
		) );
		wp_set_object_terms( $id, array( $venue ), 'venue' );
		if ( '' !== $festival ) {
			wp_set_object_terms( $id, $festival, 'festival' );
		}
		EventDatesTable::upsert( $id, $start );
		return $id;
	}

	public function test_generic_festival_word_in_venue_name_creates_separate_event(): void {
		$lincoln  = $this->make_venue( 'Jazz At Lincoln Center', '10 Columbus Circle' );
		$blue     = $this->make_venue( 'Blue Note Jazz Club', '131 W. 3rd St' );
		$existing = $this->make_event( 'Ertegun Hall of Fame: Celebrating Nancy Wilson', $lincoln, 'Jazz', self::future_year() . '-01-12 19:00:00' );
		$result   = $this->invoke_upsert( array(
			'title' => 'INK & Ebony Riley: A Double Feature',
			'startDate' => self::future_year() . '-01-12',
			'startTime' => '20:00',
			'venue' => 'Blue Note Jazz Club',
			'venueAddress' => '131 W. 3rd St',
			'venueCity' => 'New York',
			'venueState' => 'NY',
			'performer' => 'INK',
		) );
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( 'created', $result['data']['action'] );
		$this->assertNotSame( $existing, $result['data']['post_id'] );
		$this->assertSame( array( $blue ), wp_get_post_terms( $result['data']['post_id'], 'venue', array( 'fields' => 'ids' ) ) );
		$this->assertSame( array(), wp_get_post_terms( $existing, 'artist', array( 'fields' => 'names' ) ) );
	}

	public function test_import_does_not_add_its_artists_to_an_event_tagged_with_a_venue_word(): void {
		$lincoln  = $this->make_venue( 'Jazz At Lincoln Center', '10 Columbus Circle' );
		$this->make_venue( 'Blue Note Jazz Club', '131 W. 3rd St' );
		$date     = self::future_year() . '-12-10';
		$existing = $this->make_event( 'Dan Nimmer Trio', $lincoln, 'Jazz', $date . ' 19:00:00' );
		wp_set_object_terms( $existing, array( 'Dan Nimmer', 'Ruben Fox' ), 'artist' );
		$before = wp_get_object_terms( $existing, 'artist', array( 'fields' => 'ids' ) );
		$result = $this->invoke_upsert(
			array(
				'title' => 'Chris Botti',
				'startDate' => $date,
				'startTime' => '20:00',
				'venue' => 'Blue Note Jazz Club',
				'venueAddress' => '131 W. 3rd St',
				'venueCity' => 'New York',
				'venueState' => 'NY',
				'artist' => 'Chris Botti',
			),
			array( 'taxonomy_artist_selection' => 'ai_decides' )
		);
		$this->assertSame( 'created', $result['data']['action'] ?? '', wp_json_encode( $result ) );
		$this->assertNotSame( $existing, $result['data']['post_id'] );
		$this->assertSame( array( 'Chris Botti' ), wp_get_post_terms( $result['data']['post_id'], 'artist', array( 'fields' => 'names' ) ) );
		$this->assertSame( $before, wp_get_object_terms( $existing, 'artist', array( 'fields' => 'ids' ) ) );
	}

	public function test_existing_venue_name_is_not_split_by_festival_term(): void {
		wp_insert_term( 'Jazz', 'festival' );
		$location = array( 'city' => 'New York', 'state' => 'NY' );
		$center   = $this->make_venue( 'Lincoln Center', '1 Lincoln Center Plaza' );
		// "at" is not a separator after an ordinary word, even for an unknown venue.
		$this->assertSame( '', Venue_Taxonomy::parse_festival_venue( 'Jazz At Lincoln Center', $location )['festival'] );

		$venue = $this->make_venue( 'Jazz At Lincoln Center', '10 Columbus Circle' );
		foreach ( array( 'Jazz At Lincoln Center', 'jazz at lincoln center', 'Jazz @ Lincoln Center' ) as $name ) {
			$this->assertSame( array( 'venue' => $name, 'festival' => '' ), Venue_Taxonomy::parse_festival_venue( $name, $location ) );
		}
		$this->assertSame( $venue, Venue_Taxonomy::resolve_venue_identity( 'Jazz At Lincoln Center', $location )['term_id'] );

		// The rule holds for distinctive prefixes too.
		$named = $this->make_venue( 'Winter Jazz Fest at Lincoln Center', '2 Lincoln Center Plaza' );
		$this->assertSame( '', Venue_Taxonomy::parse_festival_venue( 'Winter Jazz Fest at Lincoln Center', $location )['festival'] );
		$this->assertNotSame( $center, $named );
	}

	public function test_one_word_festival_merges_only_when_named_as_the_festival(): void {
		foreach ( array( 'SXSW', 'ADE', 'Ozzfest' ) as $index => $festival ) {
			$date    = '2027-03-1' . $index;
			$event   = $this->make_event( 'Official Showcase', $this->venue, $festival, $date . ' 13:00:00' );
			$context = array( 'startDate' => $date . ' 21:00:00', 'city' => 'Charleston', 'state' => 'SC' );
			$cases   = array( $context + array( 'venue_term_id' => $this->venue, 'festival' => $festival ) );
			foreach ( array( ' @ ', ' at ' ) as $separator ) {
				$cases[] = $context + array( 'venue' => $festival . $separator . 'The Royal American' );
			}
			foreach ( $cases as $case ) {
				$result = EventDuplicateStrategy::check( array( 'title' => 'The Saint Cecilia', 'context' => $case ) );
				$this->assertSame( $event, $result['match']['post_id'] ?? 0, wp_json_encode( $case ) );
				$this->assertSame( 'append_terms', $result['match']['merge_mode'] );
				$this->assertSame( array( 'festival' => array( $festival ) ), $result['match']['append_terms'] );
			}
		}
	}

	public function test_named_generic_festival_ignores_the_word_in_a_candidate_title(): void {
		$this->make_event( 'Early Jazz Quartet', $this->venue, '', '2027-03-20 13:00:00' );
		$check = fn() => EventDuplicateStrategy::check( array(
			'title' => 'The Saint Cecilia',
			'context' => array( 'venue_term_id' => $this->venue, 'festival' => 'Jazz', 'startDate' => '2027-03-20 21:00:00' ),
		) );
		$this->assertNull( $check() );
		// An untagged event titled as the festival itself still matches.
		$festival = $this->make_event( 'Jazz Festival 2027', $this->venue, '', '2027-03-20 12:00:00' );
		$this->assertSame( $festival, $check()['match']['post_id'] ?? 0 );
	}
}
