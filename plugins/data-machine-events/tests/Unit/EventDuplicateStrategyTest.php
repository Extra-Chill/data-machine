<?php
/**
 * EventDuplicateStrategy Tests
 *
 * Covers the address-aware venue resolution introduced for issue #252
 * and the 2-hour time-window guard added to the Strategy 3 term-id
 * short-circuit so early/late shows at multi-room venues are not
 * falsely merged.
 *
 * The bug: when an incoming venue string differs from the canonical
 * taxonomy term name but the address matches (e.g. "Monks Jazz" vs
 * term "Monks", "Humphreys Backstage Live" vs term "Humphreys Concerts
 * By the Bay"), the old name-only cascade in resolveVenueTerm() failed
 * to find the venue term and Strategy 3's venue-name string compare
 * then vetoed the duplicate match — producing a new dupe post.
 *
 * @package DataMachineEvents\Tests\Unit
 * @since 0.32.3
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Tests\Support\MusicPerformerFilters;
use DataMachine\Core\EngineData;
use WP_UnitTestCase;
use DataMachineEvents\Core\DuplicateDetection\EventDuplicateStrategy;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\DuplicateDetection\PreAIEventDedupGate;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Venue_Taxonomy;
use function DataMachineEvents\Core\datamachine_normalize_ticket_url;
use const DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY;

require_once dirname( __DIR__ ) . '/Support/MusicPerformerFilters.php';

class EventDuplicateStrategyTest extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		MusicPerformerFilters::install();

		if ( ! post_type_exists( 'data_machine_events' ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}

		// Ensure the event-owned date table exists for end-to-end queries.
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_date_only_and_timed_same_title_and_venue_match_in_both_directions(): void {
		[ $venue_id, $post_id ] = $this->seedVenueWithEvent( 'Boogieman VI Kick-Off Party w/ The Saint Cecilia', '2026-10-30 21:00:00', 'The Royal American' );
		$input = array(
			'title' => 'Boogieman VI Kick-Off Party w/ The Saint Cecilia',
			'context' => array( 'venue_term_id' => $venue_id, 'startDate' => '2026-10-30' ),
		);
		foreach ( array( '2026-10-30', '2026-10-30T00:00:00' ) as $start ) {
			$input['context']['startDate'] = $start;
			$this->assertSame( $post_id, EventDuplicateStrategy::check( $input )['match']['post_id'] );
		}
		EventDatesTable::upsert( $post_id, '2026-10-30 00:00:00', '2026-10-30 23:59:59' );
		$input['context']['startDate'] = '2026-10-30T21:00:00';
		$this->assertSame( $post_id, EventDuplicateStrategy::check( $input )['match']['post_id'] );
		$input['context']['startDate'] = '2026-10-31';
		$this->assertNull( EventDuplicateStrategy::check( $input ) );
	}

	public static function midnight_ranges(): array {
		return array(
			'multi-day with different ends' => array( '22:00', 2, '05:00', 2, '04:00', true ),
			'same-day shared end'           => array( '16:00', 0, '23:00', 0, '23:00', true ),
			'next-day shared end'           => array( '21:00', 1, '02:00', 1, '02:00', true ),
			'genuine midnight set'          => array( '23:30', 0, '05:00', 1, '05:00', false ),
			'genuine midnight to morning'   => array( '22:00', 0, '08:00', 1, '03:00', false ),
		);
	}

	/** @dataProvider midnight_ranges */
	public function test_midnight_range_matching_in_both_directions( string $time, int $midnight_day, string $midnight_end, int $timed_day, string $timed_end, bool $matches ): void {
		$title                 = 'Fixture Midnight Range Show';
		[ $venue_id, $post_id ] = $this->seedVenueWithEvent( $title, '2027-01-29 00:00:00' );
		$ranges                = array(
			array( '2027-01-29 00:00', '2027-01-' . ( 29 + $midnight_day ), $midnight_end ),
			array( '2027-01-29 ' . $time, '2027-01-' . ( 29 + $timed_day ), $timed_end ),
		);
		foreach ( $ranges as $i => [ $start, $end_date, $end_time ] ) {
			EventDatesTable::upsert( $post_id, $start . ':00', $end_date . ' ' . $end_time . ':00' );
			[ $incoming_start, $incoming_end_date, $incoming_end_time ] = $ranges[ 1 - $i ];
			$result = EventDuplicateStrategy::check(
				array(
					'title'   => strtolower( $title ),
					'context' => array(
						'venue_term_id' => $venue_id,
						'startDate'     => $incoming_start,
						'endDate'       => $incoming_end_date,
						'endTime'       => $incoming_end_time,
					),
				)
			);
			if ( $matches ) {
				$this->assertSame( $post_id, $result['match']['post_id'] ?? 0 );
				$this->assertTrue( $result['match'][ EventDuplicateStrategy::MATCH_UNKNOWN_START ] ?? false );
			} else {
				$this->assertNull( $result );
			}
		}
		$this->cleanup( $venue_id, $post_id );
	}

	public function test_midnight_placeholder_does_not_choose_between_exact_candidates(): void {
		$title                = 'Fixture Midnight Double Bill';
		[ $venue_id, $first ]  = $this->seedVenueWithEvent( $title, '2027-01-29 00:00:00' );
		$second               = self::factory()->post->create( array( 'post_title' => $title, 'post_type' => Event_Post_Type::POST_TYPE ) );
		wp_set_object_terms( $second, array( $venue_id ), 'venue' );
		EventDatesTable::upsert( $first, '2027-01-29 00:00:00', '2027-01-29 23:00:00' );
		EventDatesTable::upsert( $second, '2027-01-29 12:00:00', '2027-01-29 23:00:00' );

		$this->assertNull( EventDuplicateStrategy::check( array(
			'title'   => $title,
			'context' => array( 'venue_term_id' => $venue_id, 'startDate' => '2027-01-29 16:00' ),
		) ) );
	}

	public function test_date_only_update_preserves_known_overnight_times(): void {
		[ , $post_id ] = $this->seedVenueWithEvent( 'Boogieman VI Kick-Off Party', '2026-10-30 21:00:00' );
		EventDatesTable::upsert( $post_id, '2026-10-30 21:00:00', '2026-10-31 02:00:00' );
		$handler = new \DataMachineEvents\Steps\Upsert\Events\EventUpsert();
		$method = new \ReflectionMethod( $handler, 'preserveKnownTimes' );
		$method->setAccessible( true );
		foreach ( array( '', '00:00' ) as $time ) {
			$data = array( 'startDate' => '2026-10-30', 'startTime' => $time, 'endDate' => '2026-10-30', 'endTime' => '23:59:59' );
			$method->invokeArgs( $handler, array( $post_id, &$data ) );
			$this->assertSame( '21:00:00', $data['startTime'] );
			$this->assertSame( '2026-10-31', $data['endDate'] );
			$this->assertSame( '02:00:00', $data['endTime'] );
		}
	}

	public function test_barn_jam_venue_rename_matches_only_identical_start_and_city(): void {
		[ $venue_id, $post_id ] = $this->seedVenueWithEvent( 'Barn Jam', '2026-10-28 17:50:00', 'Awendaw Green' );
		update_term_meta( $venue_id, '_venue_city', 'Awendaw' );
		$input = array(
			'title'   => 'Barn Jam at Sewee Outpost',
			'context' => array(
				'venue'     => 'Sewee Outpost',
				'city'      => 'Awendaw',
				'startDate' => '2026-10-28 17:50',
			),
		);
		$match = EventDuplicateStrategy::check( $input );
		$this->assertSame( $post_id, $match['match']['post_id'] );
		$input['context']['startDate'] = '2026-10-28 18:00';
		$this->assertNull( EventDuplicateStrategy::check( $input ) );
		$input['context']['startDate'] = '2026-10-28 17:50';
		$input['context']['city']      = 'Charleston';
		$this->assertNull( EventDuplicateStrategy::check( $input ) );
		$input['context']['city'] = 'Awendaw';
		$input['title']           = 'Other show at Sewee Outpost';
		$this->assertNull( EventDuplicateStrategy::check( $input ) );
	}

	public static function performer_identity_payloads(): array {
		return array(
			'schema.org performer' => array( array( 'performer' => 'Jenna Desmond' ) ),
			'canonical bill'      => array( array( 'performers' => array( 'Jenna Desmond' ) ) ),
			'queued headliner'    => array( array( 'metadata' => array( 'headliner' => 'Jenna Desmond' ) ) ),
		);
	}

	/** @dataProvider performer_identity_payloads */
	public function test_performer_rename_reuses_existing_event_through_import_identity( array $billing ): void {
		[ $term_id, $post_id ] = $this->seedVenueWithEvent(
			'Extra Chill Presents - An evening with Jenna Desmond (Babe Club)',
			'2026-12-02 20:00:00'
		);
		$event  = array(
			'title'     => 'Extra Chill Wednesdays ft. Jenna Desmond from Babe Club',
			'startDate' => '2026-12-02T20:00',
		);
		$engine = new EngineData( array_merge( array( 'venue_term_id' => $term_id ), $billing ), null );
		$result = EventIdentity::resolve( $event, $engine );

		$this->assertNull( $result['error'] );
		$this->assertSame( $post_id, $result['post_id'] );
		$this->assertStringContainsString( 'exact_start_venue_performer', $result['reason'] );
		$this->cleanup( $term_id, $post_id );
	}

	/** Identity reads "&", "+" and "and" as one spelling, like performer terms (#4690). */
	public function test_performer_connector_spelling_matches_existing_event(): void {
		[ $term_id, $post_id ] = $this->seedVenueWithEvent( 'Extra Chill Presents - An evening with Salt & Stone (Babe Club)', '2026-12-02 20:00:00' );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Extra Chill Wednesdays ft. Salt and Stone from Babe Club',
				'context' => array(
					'venue_term_id' => $term_id,
					'startDate'     => '2026-12-02 20:00',
					'performer'     => 'Salt + Stone',
				),
			)
		);
		$this->assertSame( $post_id, $result['match']['post_id'] ?? 0 );
		$this->assertStringContainsString( 'exact_start_venue_performer', $result['reason'] );
		$this->cleanup( $term_id, $post_id );
	}

	public function test_performer_rename_matches_candidate_artist_term(): void {
		$register_artist = ! taxonomy_exists( 'artist' );
		if ( $register_artist ) {
			register_taxonomy( 'artist', Event_Post_Type::POST_TYPE );
		}
		[ $term_id, $post_id ] = $this->seedVenueWithEvent(
			'Extra Chill Presents - An evening with Jenna Desmond (Babe Club)',
			'2026-12-02 20:00:00'
		);
		try {
			$this->assertNotWPError( wp_set_object_terms( $post_id, 'Jenna Desmond', 'artist' ) );
			$result = EventDuplicateStrategy::check(
				array(
					'title'   => 'Extra Chill Wednesdays ft. (Jenna Desmond) from Babe Club',
					'context' => array( 'venue_term_id' => $term_id, 'startDate' => '2026-12-02 20:00' ),
				)
			);
			$this->assertSame( $post_id, $result['match']['post_id'] ?? 0 );
			$this->assertStringContainsString( 'exact_start_venue_performer', $result['reason'] );
		} finally {
			$this->cleanup( $term_id, $post_id );
			if ( $register_artist ) {
				unregister_taxonomy( 'artist' );
			}
		}
	}

	public static function performer_rename_clear_provider(): array {
		return array(
			'different performer' => array( 'Molly Nova', '2026-12-02T20:00', '' ),
			'different date'      => array( 'Jenna Desmond', '2026-12-03T20:00', '' ),
			'different minute'    => array( 'Jenna Desmond', '2026-12-02T20:01', '' ),
			'different second'    => array( 'Jenna Desmond', '2026-12-02T20:00:01', '' ),
			'missing time'        => array( 'Jenna Desmond', '2026-12-02', '' ),
			'different room'      => array( 'Jenna Desmond', '2026-12-02T20:00', 'Side Room' ),
			'partial word'        => array( 'Jenna Desmon', '2026-12-02T20:00', '' ),
			'single word'         => array( 'Desmond', '2026-12-02T20:00', '' ),
			'short name'          => array( 'Jo Li', '2026-12-02T20:00', '' ),
			'filler word'         => array( 'with Jenna', '2026-12-02T20:00', '' ),
		);
	}

	/** @dataProvider performer_rename_clear_provider */
	public function test_performer_rename_stays_clear_without_unique_exact_evidence( string $performer, string $start, string $room ): void {
		[ $term_id, $post_id ] = $this->seedVenueWithEvent( 'Extra Chill Presents - An evening with Jenna Desmond and Jo Li', '2026-12-02 20:00:00' );
		update_post_meta( $post_id, '_event_room', 'Main Room' );
		$this->assertNull(
			EventDuplicateStrategy::check(
				array(
					'title'   => 'Wednesday Concert ft. ' . $performer,
					'context' => array( 'venue_term_id' => $term_id, 'startDate' => $start, 'performer' => $performer, 'room' => $room ),
				)
			)
		);
		$this->cleanup( $term_id, $post_id );
	}

	public function test_performer_rename_stays_clear_when_two_candidates_match(): void {
		[ $term_id, $first ]   = $this->seedVenueWithEvent( 'An evening with Jenna Desmond', '2026-12-02 20:00:00' );
		[ $other_id, $second ] = $this->seedVenueWithEvent( 'A conversation with Jenna Desmond', '2026-12-02 20:00:00' );
		$input                 = array(
			'title'   => 'Wednesday Concert ft. Jenna Desmond',
			'context' => array( 'venue_term_id' => $term_id, 'startDate' => '2026-12-02T20:00', 'performer' => 'Jenna Desmond' ),
		);

		$this->assertSame( $first, EventDuplicateStrategy::check( $input )['match']['post_id'] ?? 0 );
		wp_set_object_terms( $second, array( $term_id ), 'venue' );
		$this->assertNull( EventDuplicateStrategy::check( $input ) );
		$this->cleanup( $term_id, $first );
		$this->cleanup( $other_id, $second );
	}

	public function test_barn_jam_address_and_geo_reuse_existing_venue(): void {
		[ $venue_id ] = $this->seedVenueWithEvent( 'Barn Jam', '2026-10-28 17:50:00', 'Awendaw Green' );
		update_term_meta( $venue_id, '_venue_city', 'Awendaw' );
		update_term_meta( $venue_id, '_venue_address', '4853 Highway 17, Awendaw, SC 29429' );
		update_term_meta( $venue_id, '_venue_coordinates', '32.99,-79.66' );
		$before = wp_count_terms( array(
			'taxonomy'   => 'venue',
			'hide_empty' => false,
		) );
		$result = Venue_Taxonomy::find_or_create_venue( 'Sewee Outpost', array(
			'address' => '4853 Highway 17',
			'city'    => 'Awendaw',
		) );
		$this->assertSame( $venue_id, $result['term_id'] );
		$this->assertFalse( $result['was_created'] );
		$this->assertSame( $before, wp_count_terms( array(
			'taxonomy'   => 'venue',
			'hide_empty' => false,
		) ) );
		$geo = Venue_Taxonomy::resolve_venue_identity( 'Sewee Outpost', array( 'coordinates' => '32.99001,-79.66' ) );
		$this->assertSame( $venue_id, $geo['term_id'] );
		$far = Venue_Taxonomy::resolve_venue_identity( 'Different Place', array( 'coordinates' => '33.0,-79.66' ) );
		$this->assertNull( $far['term_id'] );
		$second = wp_insert_term( 'Adjacent Room', 'venue' );
		update_term_meta( $second['term_id'], '_venue_coordinates', '32.99,-79.66' );
		$this->assertNull( Venue_Taxonomy::resolve_venue_identity( 'Sewee Outpost', array( 'coordinates' => '32.99,-79.66' ) )['term_id'] );
	}

	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	// ---------------------------------------------------------------------
	// resolveVenueTerm() — address-first cascade
	// ---------------------------------------------------------------------

	/**
	 * Regression guard: pure name-only resolution still works when no
	 * address is supplied (the legacy path).
	 */
	public function test_name_only_resolution_still_works(): void {
		$method = new \ReflectionMethod( EventDuplicateStrategy::class, 'resolveVenueTerm' );
		$method->setAccessible( true );

		$venue_name = 'NameOnly Venue ' . uniqid();
		$term       = wp_insert_term( $venue_name, 'venue' );
		$this->assertNotWPError( $term );

		$resolved = $method->invoke( null, $venue_name, '', '' );

		$this->assertInstanceOf( \WP_Term::class, $resolved );
		$this->assertSame( $term['term_id'], $resolved->term_id );

		wp_delete_term( $term['term_id'], 'venue' );
	}

	/**
	 * Address-first resolution: when the incoming venue string does NOT
	 * match the canonical term name but the address does match, the
	 * resolver returns the term anyway. This is the core fix for #252.
	 */
	public function test_address_match_resolves_venue_when_name_does_not(): void {
		$method = new \ReflectionMethod( EventDuplicateStrategy::class, 'resolveVenueTerm' );
		$method->setAccessible( true );

		// Canonical term: "Monks"
		$term = wp_insert_term( 'Monks ' . uniqid(), 'venue' );
		$this->assertNotWPError( $term );
		$term_id = $term['term_id'];

		update_term_meta( $term_id, '_venue_address', '123 Main St' );
		update_term_meta( $term_id, '_venue_city', 'Athens' );

		// Incoming venue string differs from the canonical term name —
		// no name/slug/normalized-name lookup should succeed.
		$incoming_venue = 'Monks Jazz';

		// Without address: resolver should fail (name doesn't match).
		$resolved_no_addr = $method->invoke( null, $incoming_venue, '', '' );
		$this->assertNull(
			$resolved_no_addr,
			'Name-only cascade must NOT match when the incoming venue string differs from the canonical term name.'
		);

		// With matching address: resolver should return the canonical term.
		$resolved_with_addr = $method->invoke( null, $incoming_venue, '123 Main St', 'Athens' );
		$this->assertInstanceOf( \WP_Term::class, $resolved_with_addr );
		$this->assertSame(
			$term_id,
			$resolved_with_addr->term_id,
			'Address+city must resolve to the canonical venue term even when the incoming venue string differs from the term name.'
		);

		wp_delete_term( $term_id, 'venue' );
	}

	/**
	 * Public accessor on Venue_Taxonomy returns the WP_Term (not just an
	 * ID), mirroring find_venue_by_normalized_name_public so callers can
	 * use the two interchangeably.
	 */
	public function test_find_venue_by_address_public_returns_wp_term(): void {
		$term = wp_insert_term( 'Humphreys ' . uniqid(), 'venue' );
		$this->assertNotWPError( $term );
		$term_id = $term['term_id'];

		update_term_meta( $term_id, '_venue_address', '2241 Shelter Island Dr' );
		update_term_meta( $term_id, '_venue_city', 'San Diego' );

		$result = Venue_Taxonomy::find_venue_by_address_public( '2241 Shelter Island Dr', 'San Diego' );

		$this->assertInstanceOf( \WP_Term::class, $result );
		$this->assertSame( $term_id, $result->term_id );

		// Missing address → null.
		$missing = Venue_Taxonomy::find_venue_by_address_public( '', '' );
		$this->assertNull( $missing );

		// Non-matching address → null.
		$miss = Venue_Taxonomy::find_venue_by_address_public( 'nowhere', 'nope' );
		$this->assertNull( $miss );

		wp_delete_term( $term_id, 'venue' );
	}

	public function test_geographic_conflict_cannot_fall_through_to_name_only_duplicate_match(): void {
		$venue_name                     = 'Cross City Duplicate Guard ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Same Night Show',
			'2026-08-15 20:00:00',
			$venue_name
		);
		update_term_meta( $term_id, '_venue_address', '100 Main Street' );
		update_term_meta( $term_id, '_venue_city', 'Charleston' );
		update_term_meta( $term_id, '_venue_state', 'SC' );
		update_term_meta( $term_id, '_venue_country', 'US' );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Same Night Show',
				'context' => array(
					'venue'     => $venue_name,
					'startDate' => '2026-08-15T20:30:00',
					'ticketUrl' => '',
					'address'   => '200 Main Street',
					'city'      => 'Atlanta',
					'state'     => 'GA',
					'country'   => 'US',
				),
			)
		);

		$this->assertNull( $result, 'Conflicting geography must block all name-only duplicate fallbacks.' );
		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * An alt-name ("The X" ↔ "X") candidate rejected by supplied geography is
	 * a distinct venue (#806), never a duplicate by name. The duplicate gate
	 * must treat `conflict` exactly like `ambiguous`.
	 */
	public function test_alt_name_geographic_conflict_is_not_a_duplicate(): void {
		$stored_name                    = 'Intersection Duplicate Guard ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Same Night Show',
			'2026-08-15 20:00:00',
			$stored_name
		);

		$incoming = array(
			'address' => '',
			'city'    => 'Grand Rapids',
			'state'   => 'MI',
			'country' => 'US',
		);

		$identity = Venue_Taxonomy::resolve_venue_identity( 'The ' . $stored_name, $incoming );
		$this->assertSame( 'conflict', $identity['match_status'] );
		$this->assertSame( array( $term_id ), $identity['conflicting_term_ids'] );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Same Night Show',
				'context' => array_merge(
					array(
						'venue'     => 'The ' . $stored_name,
						'startDate' => '2026-08-15T20:30:00',
						'ticketUrl' => '',
					),
					$incoming
				),
			)
		);

		$this->assertNull( $result, 'An alt-name candidate rejected by geography is a distinct venue, never a duplicate.' );
		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * Two venue terms share a name (e.g. "The Dinghy" 3609 / 96682 in
	 * production). Name-only resolution is ambiguous, which used to return
	 * "clear" and let re-imports create duplicate events. The upsert path
	 * resolves the venue authoritatively and passes the term ID (#883).
	 */
	public function test_authoritative_venue_term_dedups_when_name_is_ambiguous(): void {
		$venue_name                     = 'Ambiguous Twin Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Someday Maybes 7-10pm',
			'2026-10-02 19:00:00',
			$venue_name
		);
		$twin_id                        = $this->insertSameNamedVenue( $venue_name, 'Isle of Palms' );

		$identity = Venue_Taxonomy::resolve_venue_identity( $venue_name, array() );
		$this->assertSame( 'ambiguous', $identity['match_status'], 'Fixture must reproduce the ambiguous name-only resolution.' );

		$base_context = array(
			'venue'     => $venue_name,
			'startDate' => '2026-10-02T19:00:00',
			'ticketUrl' => '',
		);

		$this->assertNull(
			EventDuplicateStrategy::check(
				array(
					'title'   => 'Someday Maybes 7-10pm',
					'context' => $base_context,
				)
			),
			'Without an authoritative term the #806 ambiguity guard still applies.'
		);

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Someday Maybes 7-10pm',
				'context' => array_merge( $base_context, array( 'venue_term_id' => $term_id ) ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, (int) $result['match']['post_id'] );

		wp_delete_term( $twin_id, 'venue' );
		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * An authoritative term for the *other* same-named venue must never be
	 * confirmed by venue name (#806 protection survives #883).
	 */
	public function test_authoritative_venue_term_never_matches_same_named_other_venue(): void {
		$venue_name                     = 'Ambiguous Twin Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Same Night Show',
			'2026-10-02 20:00:00',
			$venue_name
		);
		$twin_id                        = $this->insertSameNamedVenue( $venue_name, 'Isle of Palms' );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Same Night Show',
				'context' => array(
					'venue'         => $venue_name,
					'startDate'     => '2026-10-02T20:00:00',
					'ticketUrl'     => '',
					'venue_term_id' => $twin_id,
				),
			)
		);

		$this->assertNull( $result, 'A distinct venue term is never a duplicate by name.' );

		wp_delete_term( $twin_id, 'venue' );
		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * An invalid or missing venue_term_id falls back to name resolution.
	 */
	public function test_invalid_venue_term_id_falls_back_to_name_resolution(): void {
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent( 'Fallback Show', '2026-10-02 20:00:00' );
		$venue_name                     = get_term( $term_id, 'venue' )->name;

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Fallback Show',
				'context' => array(
					'venue'         => $venue_name,
					'startDate'     => '2026-10-02T20:00:00',
					'ticketUrl'     => '',
					'venue_term_id' => 999999999,
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( $existing_post_id, (int) $result['match']['post_id'] );
		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_equivalent_geography_forms_still_allow_duplicate_match(): void {
		$venue_name                     = 'Equivalent Geography Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Equivalent Geography Show',
			'2026-08-16 20:00:00',
			$venue_name
		);
		update_term_meta( $term_id, '_venue_address', '300 King Street' );
		update_term_meta( $term_id, '_venue_city', 'Charleston' );
		update_term_meta( $term_id, '_venue_state', 'SC' );
		update_term_meta( $term_id, '_venue_country', 'US' );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Equivalent Geography Show',
				'context' => array(
					'venue'     => $venue_name,
					'startDate' => '2026-08-16T20:30:00',
					'ticketUrl' => '',
					'address'   => '300 King St.',
					'city'      => 'Charleston',
					'state'     => 'South Carolina',
					'country'   => 'USA',
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, $result['match']['post_id'] );
		$this->cleanup( $term_id, $existing_post_id );
	}

	// ---------------------------------------------------------------------
	// findByExactTitle() — term-id short-circuit + 2-hour time-window guard
	// ---------------------------------------------------------------------

	/**
	 * Happy path: same title hash, same venue term, same date, times
	 * within the 2-hour window → term_id short-circuit fires and returns
	 * a duplicate via the new `exact_title_venue_term_id_match` reason.
	 *
	 * This is the K Flatt & Friends prod repro from #252 in test form:
	 * incoming venue string ("Monk's Jazz") differs from canonical term
	 * ("Monks") but address matches, and the candidate post is tagged
	 * with that canonical term.
	 */
	public function test_strategy3_term_id_match_returns_duplicate_within_time_window(): void {
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'K Flatt & Friends',
			'2026-05-19 21:00:00'
		);

		$venue_term = get_term( $term_id, 'venue' );
		$this->assertInstanceOf( \WP_Term::class, $venue_term );

		$method = new \ReflectionMethod( EventDuplicateStrategy::class, 'findByExactTitle' );
		$method->setAccessible( true );

		// Incoming: same title, same date, time within 2 hours (21:30).
		$result = $method->invoke(
			null,
			'K Flatt & Friends',
			"Monk's Jazz", // differs from canonical term name "Monks"
			'2026-05-19',
			'high',
			$venue_term,
			'2026-05-19T21:30:00'
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, $result['match']['post_id'] );
		$this->assertStringContainsString( 'exact_title_venue_term_id_match', $result['reason'] );

		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * Time-window guard: same title hash, same venue term, same date,
	 * but start times 3+ hours apart (e.g. early/late shows at a
	 * multi-room venue) → term_id short-circuit does NOT fire, and
	 * because the incoming venue string differs from the candidate's
	 * stored venue name, the fallback name-compare also fails. Result:
	 * null (treated as a distinct event).
	 *
	 * This is the regression the orchestrator flagged: without the
	 * guard, Strategy 3's widened specificity could falsely merge two
	 * genuinely distinct shows that happen to share a title hash at the
	 * same venue complex on the same day.
	 */
	public function test_strategy3_term_id_match_skipped_outside_time_window(): void {
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Early Show', // same title hash will be used for the "late" lookup
			'2026-05-19 18:00:00' // 6pm early show
		);

		$venue_term = get_term( $term_id, 'venue' );
		$this->assertInstanceOf( \WP_Term::class, $venue_term );

		$method = new \ReflectionMethod( EventDuplicateStrategy::class, 'findByExactTitle' );
		$method->setAccessible( true );

		// Incoming: same title, same date, but late show at 22:00 —
		// 4 hours apart, outside the 2-hour window. The bypass must
		// skip; the name-compare fallback can't match because the
		// incoming venue string ("Different Venue Name") doesn't
		// normalize-match the candidate's term name. Expect null.
		$result = $method->invoke(
			null,
			'Early Show',
			'Different Venue Name', // wouldn't venuesMatch the seeded term
			'2026-05-19',
			'high',
			$venue_term,
			'2026-05-19T22:00:00' // 4 hours after the seeded 18:00
		);

		$this->assertNull(
			$result,
			'Strategy 3 term_id bypass must NOT fire when the two events are outside the 2-hour window — early/late shows at a multi-room venue are distinct events.'
		);

		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_exact_same_venue_name_matches_within_time_window(): void {
		$venue_name                     = 'Exact Venue Within Window ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Showcase',
			'2026-05-20 18:00:00',
			$venue_name
		);

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Showcase',
				'context' => array(
					'venue'     => $venue_name,
					'startDate' => '2026-05-20 19:30:00',
					'ticketUrl' => '',
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, $result['match']['post_id'] );
		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_exact_same_venue_name_is_distinct_outside_time_window(): void {
		$venue_name                     = 'Exact Venue Outside Window ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Showcase',
			'2026-05-21 13:30:00',
			$venue_name
		);

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Showcase',
				'context' => array(
					'venue'     => $venue_name,
					'startDate' => '2026-05-21 21:30:00',
					'ticketUrl' => '',
				),
			)
		);

		$this->assertNull( $result, 'Exact title and venue names must not merge known start times more than two hours apart.' );
		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * Belt-and-suspenders: when no $startDate is passed (legacy
	 * call shape), the time-window guard is skipped and the term_id
	 * bypass still fires. Documents the back-compat behavior so future
	 * refactors don't accidentally start failing legacy callers.
	 */
	public function test_strategy3_term_id_match_fires_when_no_start_date_provided(): void {
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Legacy Caller Title',
			'2026-05-19 18:00:00'
		);

		$venue_term = get_term( $term_id, 'venue' );

		$method = new \ReflectionMethod( EventDuplicateStrategy::class, 'findByExactTitle' );
		$method->setAccessible( true );

		// Omit $startDate (defaults to '').
		$result = $method->invoke(
			null,
			'Legacy Caller Title',
			'Some Other Spelling',
			'2026-05-19',
			'high',
			$venue_term
			// no $startDate
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, $result['match']['post_id'] );

		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_low_confidence_replay_scans_all_same_day_exact_title_candidates(): void {
		$venue_name                  = 'Multiple Showcase Venue ' . uniqid();
		[ $term_id, $early_post_id ] = $this->seedVenueWithEvent( 'Showcase', '2026-05-22 13:00:00', $venue_name );

		$late_post_id = wp_insert_post(
			array(
				'post_title'  => 'Showcase',
				'post_type'   => Event_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$this->assertGreaterThan( 0, $late_post_id );
		wp_set_object_terms( $late_post_id, array( $term_id ), 'venue' );
		EventDatesTable::upsert( $late_post_id, '2026-05-22 21:00:00' );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Showcase',
				'context' => array(
					'venue'     => $venue_name,
					'startDate' => '2026-05-22 21:30:00',
					'ticketUrl' => '',
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( $late_post_id, $result['match']['post_id'], 'Replay must skip the arbitrary early candidate and reuse the in-window late show.' );

		global $wpdb;
		foreach ( array( $early_post_id, $late_post_id ) as $post_id ) {
			$wpdb->delete( EventDatesTable::table_name(), array( 'post_id' => $post_id ), array( '%d' ) );
			wp_delete_post( $post_id, true );
		}
		wp_delete_term( $term_id, 'venue' );
	}

	public function test_large_same_date_corpus_uses_bounded_pages_and_finds_later_exact_match(): void {
		$date     = '2026-05-24';
		$post_ids = array();
		for ( $index = 0; $index < 105; ++$index ) {
			$post_id = wp_insert_post(
				array(
					'post_title'  => 'Unrelated Same Day Event ' . $index,
					'post_type'   => Event_Post_Type::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			$this->assertGreaterThan( 0, $post_id );
			EventDatesTable::upsert( $post_id, $date . ' 12:00:00' );
			$post_ids[] = $post_id;
		}

		$match_id = wp_insert_post(
			array(
				'post_title'  => 'Needle Beyond First Page',
				'post_type'   => Event_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		EventDatesTable::upsert( $match_id, $date . ' 20:00:00' );
		$post_ids[] = $match_id;

		$queries  = array();
		$observer = static function ( string $sql ) use ( &$queries ): string {
			if ( false !== strpos( $sql, EventDatesTable::table_name() ) && false !== strpos( $sql, 'LIMIT' ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $observer );
		try {
			$result = EventDuplicateStrategy::check(
				array(
					'title'   => 'Needle Beyond First Page',
					'context' => array(
						'startDate' => $date . ' 20:30:00',
					),
				)
			);
		} finally {
			remove_filter( 'query', $observer );
		}

		$this->assertIsArray( $result );
		$this->assertSame( $match_id, $result['match']['post_id'] );
		$this->assertGreaterThanOrEqual( 2, count( $queries ), 'The match must be retrieved from a later bounded page.' );
		foreach ( $queries as $query ) {
			$this->assertMatchesRegularExpression( '/LIMIT\s+(?:\d+\s*,\s*)?100\b/i', $query );
			$this->assertStringContainsString( 'start_datetime >=', $query );
			$this->assertStringContainsString( 'start_datetime <', $query );
			$this->assertStringNotContainsString( 'DATE(', $query );
			$this->assertMatchesRegularExpression( '/ORDER BY\s+ed\.start_datetime ASC,\s*[^\s]+\.ID ASC/i', $query );
		}

		global $wpdb;
		foreach ( $post_ids as $post_id ) {
			$wpdb->delete( EventDatesTable::table_name(), array( 'post_id' => $post_id ), array( '%d' ) );
			wp_delete_post( $post_id, true );
		}
	}

	// ---------------------------------------------------------------------
	// check() — date-aware end-to-end cascade tests (#423)
	// ---------------------------------------------------------------------

	/**
	 * Recurring series: same title, same venue, DIFFERENT date → NOT a
	 * duplicate. The indexed strategy scopes every query by date_only,
	 * so an event on 2026-04-22 is invisible to a lookup for 2026-05-06.
	 *
	 * This is the core behavior the legacy findExistingEvent() cascade
	 * provided and that the indexed strategy must preserve now that the
	 * legacy path is deleted. See #423, #1108.
	 */
	public function test_recurring_series_same_title_different_date_not_duplicate(): void {
		$venue_name                     = 'Recurring Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Barn Jam',
			'2026-04-22 21:00:00',
			$venue_name
		);

		// Same title, same venue, different date.
		$result = EventDuplicateStrategy::check( array(
			'title'   => 'Barn Jam',
			'context' => array(
				'venue'     => $venue_name,
				'startDate' => '2026-05-06',
				'ticketUrl' => '',
			),
		) );

		$this->assertNull(
			$result,
			'Recurring series (same title, different date) must NOT be a duplicate.'
		);

		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_trashed_event_is_not_recovered_by_broad_duplicate_matching(): void {
		$venue_name            = 'Cancelled Event Venue ' . uniqid();
		[ $term_id, $post_id ] = $this->seedVenueWithEvent(
			'Cancelled Event',
			'2026-04-22 21:00:00',
			$venue_name
		);
		wp_trash_post( $post_id );
		EventDatesTable::upsert( $post_id, '2026-04-22 21:00:00' );

		$this->assertNotNull( EventDatesTable::get( $post_id ), 'The stale date row remains but trashed posts must be excluded.' );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Cancelled Event',
				'context' => array(
					'venue'     => $venue_name,
					'startDate' => '2026-04-22T21:30:00',
					'ticketUrl' => '',
				),
			)
		);

		$this->assertNull( $result );
		$this->assertSame( 'trash', get_post_status( $post_id ) );
		$this->cleanup( $term_id, $post_id );
	}

	/**
	 * `isValidPost()` allow-lists 'future' to match the candidate query
	 * (see EventDuplicateStrategy::isValidPost()). No 'future' events exist
	 * in production today (measured blog 7: publish 132,942 / draft 14,450 /
	 * trash 266 / pending 1 / future 0), but the allow-list is a correctness
	 * contract, not a data-driven one — a scheduled event fetched by the
	 * candidate query must not be silently discarded by isValidPost().
	 */
	public function test_future_status_event_is_still_a_duplicate(): void {
		$venue_name            = 'Scheduled Event Venue ' . uniqid();
		[ $term_id, $post_id ] = $this->seedVenueWithEvent(
			'Scheduled Showcase',
			'2027-04-22 21:00:00',
			$venue_name
		);
		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_status'   => 'future',
				'post_date'     => '2027-04-22 21:00:00',
				// WP core's post_status coercion (wp-includes/post.php,
				// wp_insert_post()) keys off post_date_gmt, not post_date.
				// Without this, WP sees a non-future GMT date and flips
				// the status back to 'publish' before this test runs.
				'post_date_gmt' => get_gmt_from_date( '2027-04-22 21:00:00' ),
			)
		);
		EventDatesTable::upsert( $post_id, '2027-04-22 21:00:00' );
		$this->assertSame( 'future', get_post_status( $post_id ) );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Scheduled Showcase',
				'context' => array(
					'venue'     => $venue_name,
					'startDate' => '2027-04-22T21:00:00',
					'ticketUrl' => '',
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $post_id, $result['match']['post_id'] );
		$this->cleanup( $term_id, $post_id );
	}

	/**
	 * Same title + same venue + same date, start times within the 2-hour
	 * window → IS a duplicate.
	 *
	 * The seeded event starts at 21:00; the incoming event starts at
	 * 22:30 — 1.5 hours apart, well within the 2-hour tolerance.
	 */
	public function test_same_title_venue_date_within_2h_is_duplicate(): void {
		$venue_name                     = 'Dupe Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Barn Jam',
			'2026-04-22 21:00:00',
			$venue_name
		);

		$result = EventDuplicateStrategy::check( array(
			'title'   => 'Barn Jam',
			'context' => array(
				'venue'     => $venue_name,
				'startDate' => '2026-04-22T22:30:00',
				'ticketUrl' => '',
			),
		) );

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, $result['match']['post_id'] );

		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * Exact ticket-URL match on the same date → IS a duplicate.
	 * Same ticket URL on a different date → NOT a duplicate.
	 *
	 * Ticket URLs are stable platform identifiers; same URL + same date
	 * is definitively the same event. A different date means it's a
	 * different occurrence (e.g. a multi-night run using the same
	 * ticketing link).
	 */
	public function test_exact_ticket_url_match_dedups_same_date_only(): void {
		$venue_name = 'Ticket Venue ' . uniqid();
		$ticket_url = 'https://www.ticketmaster.com/event/12345ABCD';

		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Concert Night',
			'2026-04-22 20:00:00',
			$venue_name,
			$ticket_url
		);

		// Same ticket URL + same date → duplicate.
		$result_same = EventDuplicateStrategy::check( array(
			'title'   => 'Concert Night',
			'context' => array(
				'venue'     => $venue_name,
				'startDate' => '2026-04-22',
				'ticketUrl' => $ticket_url,
			),
		) );

		$this->assertIsArray( $result_same );
		$this->assertSame( 'duplicate', $result_same['verdict'] );
		$this->assertSame( $existing_post_id, $result_same['match']['post_id'] );

		// Same ticket URL + DIFFERENT date → NOT a duplicate.
		$result_diff = EventDuplicateStrategy::check( array(
			'title'   => 'Concert Night',
			'context' => array(
				'venue'     => $venue_name,
				'startDate' => '2026-04-23',
				'ticketUrl' => $ticket_url,
			),
		) );

		$this->assertNull(
			$result_diff,
			'Same ticket URL on a different date must NOT be a duplicate.'
		);

		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * #4264: a shared ticket key on the same date at a different venue term is
	 * not a duplicate. This is the SUSTO / "Hardwired" overwrite: a Windjammer
	 * import matched a Royal American event through a collapsed ticket key.
	 */
	public function test_same_ticket_key_same_date_different_venue_terms_is_not_duplicate(): void {
		$ticket_url                     = 'https://whollyticket.com/paymentpage/payment.php?event_id=85262';
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'SUSTO Residency (Ever Since I Lost My Mind)',
			'2026-12-17 20:00:00',
			'Royal American ' . uniqid(),
			$ticket_url
		);

		$other = wp_insert_term( 'The Windjammer ' . uniqid(), 'venue' );
		$this->assertNotWPError( $other );
		$other_id = (int) $other['term_id'];
		update_term_meta( $other_id, '_venue_address', '1008 Ocean Blvd' );
		update_term_meta( $other_id, '_venue_city', 'Isle of Palms' );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Hardwired: A Tribute to Metallica',
				'context' => array(
					'venue'         => get_term( $other_id, 'venue' )->name,
					'venue_term_id' => $other_id,
					'startDate'     => '2026-12-17 20:00:00',
					'ticketUrl'     => $ticket_url,
				),
			)
		);

		$this->assertNull( $result, 'A ticket key shared across venues must not merge events.' );

		// Same venue term + same date + same ticket key still deduplicates.
		$same_venue = EventDuplicateStrategy::check(
			array(
				'title'   => 'Different Source Title',
				'context' => array(
					'venue'         => get_term( $term_id, 'venue' )->name,
					'venue_term_id' => $term_id,
					'startDate'     => '2026-12-17 20:00:00',
					'ticketUrl'     => $ticket_url,
				),
			)
		);
		$this->assertIsArray( $same_venue );
		$this->assertSame( $existing_post_id, $same_venue['match']['post_id'] );
		$this->assertStringContainsString( 'ticket_url_exact', $same_venue['reason'] );

		wp_delete_term( $other_id, 'venue' );
		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * #4264: query-string event IDs keep same-venue, same-date shows apart, and
	 * a legacy collapsed key (query stripped) never matches a real identity.
	 */
	public function test_query_string_event_ids_are_distinct_ticket_identities(): void {
		$venue_name                     = 'Wholly Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Early Residency Show',
			'2026-12-18 18:00:00',
			$venue_name,
			'https://whollyticket.com/paymentpage/payment.php?event_id=85212'
		);

		$late = EventDuplicateStrategy::check(
			array(
				'title'   => 'Late Night Metal Tribute',
				'context' => array(
					'venue'         => $venue_name,
					'venue_term_id' => $term_id,
					'startDate'     => '2026-12-18 23:00:00',
					'ticketUrl'     => 'https://whollyticket.com/paymentpage/payment.php?event_id=85262',
				),
			)
		);
		$this->assertNull( $late, 'Different event_id query params are different events.' );

		// Pre-backfill rows still carry the collapsed key.
		update_post_meta( $existing_post_id, EVENT_TICKET_URL_META_KEY, 'https://whollyticket.com/paymentpage/payment.php' );
		$legacy = EventDuplicateStrategy::check(
			array(
				'title'   => 'Late Night Metal Tribute',
				'context' => array(
					'venue'         => $venue_name,
					'venue_term_id' => $term_id,
					'startDate'     => '2026-12-18 23:00:00',
					'ticketUrl'     => 'https://whollyticket.com/paymentpage/payment.php?event_id=85262',
				),
			)
		);
		$this->assertNull( $legacy, 'A collapsed legacy key must not match a real query-string identity.' );

		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_exact_ticket_identity_remains_authoritative_across_same_day_times(): void {
		$venue_name                     = 'Authoritative Ticket Venue ' . uniqid();
		$ticket_url                     = 'https://tickets.example.com/event/stable-' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Authoritative Ticket Show',
			'2026-04-24 13:30:00',
			$venue_name,
			$ticket_url
		);

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Different Source Title',
				'context' => array(
					'venue'     => $venue_name,
					'startDate' => '2026-04-24 21:30:00',
					'ticketUrl' => $ticket_url,
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, $result['match']['post_id'] );
		$this->assertStringContainsString( 'ticket_url_exact', $result['reason'], 'Stable ticket identity is intentionally authoritative over time-window heuristics.' );
		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_pre_ai_gate_allows_exact_venue_late_show(): void {
		$venue_name                     = 'Pre AI Exact Venue Late ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Pre AI Showcase',
			'2026-05-22 13:30:00',
			$venue_name
		);

		$result = PreAIEventDedupGate::check(
			null,
			$this->preAIEngine( 'Pre AI Showcase', $venue_name, '2026-05-22', '21:30' ),
			array(),
			219
		);

		$this->assertNull( $result, 'The pre-AI gate must compose split time fields and allow a distinct late show.' );
		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_pre_ai_gate_skips_unchanged_duplicate(): void {
		$venue_name                     = 'Pre AI Exact Venue Within ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Pre AI Showcase',
			'2026-05-23 15:00:00',
			$venue_name
		);

		$result = PreAIEventDedupGate::check(
			null,
			$this->preAIEngine( 'Pre AI Showcase', $venue_name, '2026-05-23', '15:00' ),
			array(),
			220
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['skip'] );
		$this->assertStringContainsString(
			(string) $existing_post_id,
			$result['reason'],
			'The skip reason must report the concrete matched post id (#497).'
		);
		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * Venue + date + fuzzy title match → IS a duplicate.
	 *
	 * The incoming title is a close variant of the stored title; the
	 * The public titles-match contract should accept it. Both share the
	 * same venue and date.
	 */
	public function test_venue_date_fuzzy_title_dedups(): void {
		$venue_name                     = 'Fuzzy Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Phish at the Pour House',
			'2026-07-04 20:00:00',
			$venue_name
		);

		// Incoming title is a fuzzy variant — same core identity.
		$result = EventDuplicateStrategy::check( array(
			'title'   => 'Phish at The Pour House',
			'context' => array(
				'venue'     => $venue_name,
				'startDate' => '2026-07-04T21:00:00',
				'ticketUrl' => '',
			),
		) );

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, $result['match']['post_id'] );

		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * Data provider: short headliner titles a ticketing source lists two ways.
	 *
	 * Shapes taken from live duplicates created after #884 (issue #931).
	 *
	 * @return array<string, array{0:string,1:string,2:string,3:string}>
	 */
	public function short_title_same_show_provider(): array {
		return array(
			'support act appended'   => array( 'The Aces w/ Gatlin', 'The Aces', '2026-10-20 20:00:00', '2026-10-20T20:00:00' ),
			'co-bill listed'         => array( 'Riff Raff, Jordypurp', 'Riff Raff', '2026-10-21 21:00:00', '2026-10-21T21:00:00' ),
			'tour name, doors/show'  => array( 'The Army, The Navy', 'THE ARMY, THE NAVY - THE FAKE BRAVE TOUR', '2026-10-22 19:00:00', '2026-10-22T20:00:00' ),
			'full bill vs headliner' => array( 'LIONEER, White Hot Velvet, Alandria , Town of Trees', 'Lioneer', '2026-10-23 19:30:00', '2026-10-23T20:00:00' ),
		);
	}

	/**
	 * Short (low-confidence) titles at the same resolved venue, date, and a
	 * start time within an hour are the same show (#931).
	 *
	 * @dataProvider short_title_same_show_provider
	 */
	public function test_short_title_same_venue_and_time_is_duplicate( string $stored_title, string $incoming_title, string $stored_start, string $incoming_start ): void {
		$venue_name                     = 'Short Title Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent( $stored_title, $stored_start, $venue_name );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => $incoming_title,
				'context' => array(
					'venue'         => $venue_name,
					'startDate'     => $incoming_start,
					'ticketUrl'     => '',
					'venue_term_id' => $term_id,
				),
			)
		);

		$this->assertIsArray( $result, "{$incoming_title} should match stored {$stored_title}." );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, (int) $result['match']['post_id'] );

		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * Early and late sets of a short-titled act stay distinct: the
	 * low-confidence path needs start times within an hour.
	 */
	public function test_short_title_early_and_late_sets_are_distinct(): void {
		$venue_name                     = 'Two Set Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent( 'Cyrille Aimee', '2026-11-04 19:00:00', $venue_name );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Cyrille Aimee - Late Show',
				'context' => array(
					'venue'         => $venue_name,
					'startDate'     => '2026-11-04T21:30:00',
					'ticketUrl'     => '',
					'venue_term_id' => $term_id,
				),
			)
		);

		$this->assertNull( $result );

		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * Without an incoming start time a short title is not enough evidence.
	 */
	public function test_short_title_without_start_time_is_not_fuzzy_matched(): void {
		$venue_name                     = 'No Time Venue ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent( 'The Aces w/ Gatlin', '2026-10-20 20:00:00', $venue_name );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'The Aces',
				'context' => array(
					'venue'         => $venue_name,
					'startDate'     => '2026-10-20',
					'ticketUrl'     => '',
					'venue_term_id' => $term_id,
				),
			)
		);

		$this->assertNull( $result );

		$this->cleanup( $term_id, $existing_post_id );
	}

	/**
	 * A short title at a different venue on the same night stays distinct.
	 */
	public function test_short_title_at_other_venue_is_distinct(): void {
		$venue_name                     = 'Short Title Home ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent( 'The Aces w/ Gatlin', '2026-10-20 20:00:00', $venue_name );

		$other = wp_insert_term( 'Short Title Elsewhere ' . uniqid(), 'venue' );
		$this->assertNotWPError( $other );

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'The Aces',
				'context' => array(
					'venue'         => get_term( $other['term_id'], 'venue' )->name,
					'startDate'     => '2026-10-20T20:00:00',
					'ticketUrl'     => '',
					'venue_term_id' => (int) $other['term_id'],
				),
			)
		);

		$this->assertNull( $result );

		wp_delete_term( (int) $other['term_id'], 'venue' );
		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_venue_phrase_title_dedups_against_bare_title_at_same_venue(): void {
		$venue_name                     = 'Soundwell ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Stop Light Observations (21+ Event)',
			'2026-10-30 20:00:00',
			$venue_name
		);

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Stop Light Observations at ' . $venue_name . ' — Salt Lake City',
				'context' => array(
					'venue'         => $venue_name,
					'startDate'     => '2026-10-30T19:00:00',
					'ticketUrl'     => '',
					'venue_term_id' => $term_id,
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, $result['match']['post_id'] );

		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_strip_venue_phrase_only_removes_the_confirmed_venue(): void {
		$this->assertSame( 'Little Stranger', EventDuplicateStrategy::stripVenuePhrase( 'Little Stranger at The Royal American — Charleston', 'The Royal American' ) );
		$this->assertSame( 'Artist', EventDuplicateStrategy::stripVenuePhrase( 'Artist @ Soundwell, Salt Lake City, UT', 'Soundwell' ) );
		$this->assertSame( 'Artist', EventDuplicateStrategy::stripVenuePhrase( 'Artist at Soundwell (21+)', 'Soundwell' ) );
		$this->assertSame( 'Dinner at Soundwell Party', EventDuplicateStrategy::stripVenuePhrase( 'Dinner at Soundwell Party', 'Soundwell' ) );
		$this->assertSame( 'Night at the Museum', EventDuplicateStrategy::stripVenuePhrase( 'Night at the Museum', 'Museum Bar' ) );
	}

	public function test_support_act_title_dedups_against_tour_page_title_at_same_venue(): void {
		$venue_name                     = 'Fremont Theater ' . uniqid();
		[ $term_id, $existing_post_id ] = $this->seedVenueWithEvent(
			'Little Stranger at ' . $venue_name . ' — San Luis Obispo',
			'2027-02-04 20:00:00',
			$venue_name
		);

		$result = EventDuplicateStrategy::check(
			array(
				'title'   => 'Little Stranger w/ Shwayze',
				'context' => array(
					'venue'         => $venue_name,
					'startDate'     => '2027-02-04T20:00:00',
					'ticketUrl'     => '',
					'venue_term_id' => $term_id,
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'duplicate', $result['verdict'] );
		$this->assertSame( $existing_post_id, $result['match']['post_id'] );

		$this->cleanup( $term_id, $existing_post_id );
	}

	public function test_strip_support_clause_only_removes_explicit_support_markers(): void {
		$this->assertSame( 'Little Stranger', EventDuplicateStrategy::stripSupportClause( 'Little Stranger w/ Shwayze' ) );
		$this->assertSame( 'Robert Glasper', EventDuplicateStrategy::stripSupportClause( 'Robert Glasper feat. Derrick Hodge, Isaiah Sharkey, & Chris Dave' ) );
		$this->assertSame( 'Band', EventDuplicateStrategy::stripSupportClause( 'Band with special guest Y' ) );
		$this->assertSame( 'An Evening with Bob', EventDuplicateStrategy::stripSupportClause( 'An Evening with Bob' ) );
		$this->assertSame( 'Ft. Lauderdale Jam', EventDuplicateStrategy::stripSupportClause( 'Ft. Lauderdale Jam' ) );
		$this->assertSame( 'Featuring Nobody', EventDuplicateStrategy::stripSupportClause( 'Featuring Nobody' ) );
	}

	public function test_venue_phrase_does_not_merge_different_acts(): void {
		$this->assertFalse( EventDuplicateStrategy::titlesMatchAtVenue( 'Goose at Soundwell — Salt Lake City', 'Stop Light Observations', 'Soundwell' ) );
	}

	private function crossSourceCheck( string $venue_name, int $term_id, string $start, string $source ): ?array {
		return EventDuplicateStrategy::check(
			array(
				'title'   => 'Little Stranger at ' . $venue_name . ' — Cleveland',
				'context' => array(
					'venue'         => $venue_name,
					'startDate'     => $start,
					'ticketUrl'     => '',
					'venue_term_id' => $term_id,
					'source'        => $source,
				),
			)
		);
	}

	public function test_cross_source_show_dedups_outside_time_window(): void {
		$venue_name            = 'Agora ' . uniqid();
		[ $term_id, $post_id ] = $this->seedVenueWithEvent( 'Little Stranger w/ Jarv', '2026-12-31 21:30:00', $venue_name );
		update_post_meta( $post_id, '_datamachine_event_source', 'ticketmaster' );

		$result = $this->crossSourceCheck( $venue_name, $term_id, '2026-12-31T19:00:00', 'universal_web_scraper' );

		$this->assertIsArray( $result );
		$this->assertSame( $post_id, $result['match']['post_id'] );
		$this->assertStringContainsString( 'cross_source', $result['reason'] );

		$this->cleanup( $term_id, $post_id );
	}

	public function test_same_source_outside_time_window_stays_distinct(): void {
		$venue_name            = 'Agora ' . uniqid();
		[ $term_id, $post_id ] = $this->seedVenueWithEvent( 'Little Stranger', '2026-12-31 21:30:00', $venue_name );
		update_post_meta( $post_id, '_datamachine_event_source', 'ticketmaster' );

		$this->assertNull( $this->crossSourceCheck( $venue_name, $term_id, '2026-12-31T19:00:00', 'ticketmaster' ) );
		$this->assertNull( $this->crossSourceCheck( $venue_name, $term_id, '2026-12-31T19:00:00', '' ) );

		$this->cleanup( $term_id, $post_id );
	}

	public function test_two_cross_source_sets_outside_window_stay_distinct(): void {
		$venue_name          = 'Agora ' . uniqid();
		[ $term_id, $early ] = $this->seedVenueWithEvent( 'Little Stranger', '2026-12-31 15:00:00', $venue_name );
		$late                = wp_insert_post(
			array(
				'post_title'  => 'Little Stranger',
				'post_type'   => 'data_machine_events',
				'post_status' => 'publish',
			)
		);
		wp_set_object_terms( $late, array( $term_id ), 'venue' );
		EventDatesTable::upsert( $late, '2026-12-31 23:00:00' );
		update_post_meta( $early, '_datamachine_event_source', 'ticketmaster' );
		update_post_meta( $late, '_datamachine_event_source', 'ticketmaster' );

		$this->assertNull( $this->crossSourceCheck( $venue_name, $term_id, '2026-12-31T19:00:00', 'universal_web_scraper' ) );

		wp_delete_post( $late, true );
		$this->cleanup( $term_id, $early );
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	private function preAIEngine( string $title, string $venue, string $start_date, string $start_time ): EngineData {
		return new EngineData(
			array(
				'title'       => $title,
				'venue'       => $venue,
				'startDate'   => $start_date,
				'startTime'   => $start_time,
				'flow_config' => array(
					'upsert' => array( 'handler_slugs' => array( 'upsert_event' ) ),
				),
			),
			null
		);
	}

	/**
	 * Create a venue term (with address meta) + an event post tagged
	 * with that term + event dates row. Returns
	 * [ $term_id, $post_id ] for use + cleanup.
	 *
	 * @param string $title          Event title.
	 * @param string $start_datetime MySQL datetime (e.g. '2026-05-19 21:00:00').
	 * @param string $venue_name     Optional venue term name (defaults to 'Monks <uniqid>').
	 * @param string $ticket_url     Optional ticket URL to seed in postmeta.
	 * @return array{0:int,1:int}
	 */
	private function seedVenueWithEvent( string $title, string $start_datetime, string $venue_name = '', string $ticket_url = '' ): array {
		if ( '' === $venue_name ) {
			$venue_name = 'Monks ' . uniqid();
		}
		$term = wp_insert_term( $venue_name, 'venue' );
		$this->assertNotWPError( $term );
		$term_id = (int) $term['term_id'];

		update_term_meta( $term_id, '_venue_address', '123 Main St' );
		update_term_meta( $term_id, '_venue_city', 'Athens' );

		$post_id = wp_insert_post(
			array(
				'post_title'  => $title,
				'post_type'   => 'data_machine_events',
				'post_status' => 'publish',
			)
		);
		$this->assertGreaterThan( 0, $post_id );
		wp_set_object_terms( $post_id, array( $term_id ), 'venue' );

		// Seed the event-dates row so the time-window guard has a
		// candidate datetime to compare against.
		EventDatesTable::upsert( $post_id, $start_datetime );

		// Seed ticket URL in postmeta (normalized, matching production
		// event-dates-sync behavior) so canonical-identity comparison
		// works in the ticket-URL strategy.
		$normalized_ticket_url = '';
		if ( '' !== $ticket_url ) {
			$normalized_ticket_url = datamachine_normalize_ticket_url( $ticket_url );
			update_post_meta( $post_id, EVENT_TICKET_URL_META_KEY, $normalized_ticket_url );
		}

		return array( $term_id, $post_id );
	}

	/**
	 * Insert a second venue term with the same name but a distinct slug and city.
	 *
	 * @param string $venue_name Shared venue name.
	 * @param string $city       City for the twin term.
	 * @return int Twin term ID.
	 */
	private function insertSameNamedVenue( string $venue_name, string $city ): int {
		$twin = wp_insert_term( $venue_name, 'venue', array( 'slug' => sanitize_title( $venue_name ) . '-twin' ) );
		$this->assertNotWPError( $twin );
		$twin_id = (int) $twin['term_id'];
		update_term_meta( $twin_id, '_venue_address', '8 Other Boulevard' );
		update_term_meta( $twin_id, '_venue_city', $city );

		return $twin_id;
	}

	/**
	 * Clean up seeded fixtures.
	 *
	 * @param int $term_id Venue term ID.
	 * @param int $post_id Event post ID.
	 */
	private function cleanup( int $term_id, int $post_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$wpdb->delete( EventDatesTable::table_name(), array( 'post_id' => $post_id ), array( '%d' ) );

		wp_delete_post( $post_id, true );
		wp_delete_term( $term_id, 'venue' );
	}
}
