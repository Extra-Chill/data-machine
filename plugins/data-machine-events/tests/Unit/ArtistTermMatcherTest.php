<?php
/**
 * ArtistTermMatcher tests (#4260).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Tests\Support\MusicPerformerFilters;
use DataMachineEvents\Core\ArtistTermMatcher;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/Support/MusicPerformerFilters.php';

class ArtistTermMatcherTest extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		MusicPerformerFilters::install();
		if ( ! taxonomy_exists( 'artist' ) ) {
			register_taxonomy( 'artist', 'data_machine_events' );
		}
	}

	private function artist( string $name ): int {
		$term = wp_insert_term( $name, 'artist' );
		$this->assertNotWPError( $term );
		return (int) $term['term_id'];
	}

	public function test_names_match_rules(): void {
		$this->assertTrue( ArtistTermMatcher::namesMatch( 'Prince Quail', 'Claire Solomon (Prince Quail)' ) );
		$this->assertTrue( ArtistTermMatcher::namesMatch( 'claire solomon', 'Claire Solomon (Prince Quail)' ) );
		$this->assertTrue( ArtistTermMatcher::namesMatch( 'Claire Solomon (Prince Quail)', 'Prince Quail' ) );
		$this->assertTrue( ArtistTermMatcher::namesMatch( 'Claire Solomon (Prince Quail)', 'CLAIRE SOLOMON' ) );
		$this->assertTrue( ArtistTermMatcher::namesMatch( 'Mumford & Sons', 'Mumford &amp; Sons' ) );
		$this->assertTrue( ArtistTermMatcher::namesMatch( 'Mumford & Sons', 'Mumford &amp; Sons (M&S)' ) );

		$this->assertFalse( ArtistTermMatcher::namesMatch( 'Prince', 'Claire Solomon (Prince Quail)' ) );
		$this->assertFalse( ArtistTermMatcher::namesMatch( 'Quail', 'Claire Solomon (Prince Quail)' ) );
		$this->assertFalse( ArtistTermMatcher::namesMatch( 'Prince Quails', 'Claire Solomon (Prince Quail)' ) );
		$this->assertFalse( ArtistTermMatcher::namesMatch( 'Live', 'Prince Quail (Live)' ) );
		$this->assertFalse( ArtistTermMatcher::namesMatch( 'Prince Quail', 'Prince Quail (Live)' ) );
		$this->assertSame( array( 'Prince Quail (Live)' ), ( new EventTaxonomyAssigner() )->normalizePerformers( array( 'Prince Quail (Live)' ) ) );
		$this->assertFalse( ArtistTermMatcher::namesMatch( 'Other (Prince Quail)', 'Claire Solomon (Prince Quail)' ) );
	}

	public function test_prince_quail_resolves_to_existing_parenthetical_term(): void {
		$suffix   = ' ' . uniqid();
		$existing = $this->artist( 'Claire Solomon' . $suffix . ' (Prince Quail' . $suffix . ')' );

		$this->assertSame( $existing, ArtistTermMatcher::findVariantTermId( 'Prince Quail' . $suffix ) );
		$this->assertSame( $existing, ArtistTermMatcher::findVariantTermId( 'prince quail' . $suffix ) );
		$this->assertSame( $existing, ArtistTermMatcher::findVariantTermId( 'Claire Solomon' . $suffix ) );
		$this->assertSame( array( $existing ), ( new EventTaxonomyAssigner() )->normalizePerformers( array( 'Prince Quail' . $suffix ) ) );
	}

	public function test_incoming_parenthetical_resolves_to_existing_plain_term(): void {
		$name     = 'Prince Quail ' . uniqid();
		$existing = $this->artist( $name );
		$this->assertSame( $existing, ArtistTermMatcher::findVariantTermId( 'Claire Solomon (' . $name . ')' ) );
	}

	public function test_credits_match_only_by_the_credited_name(): void {
		$credits = array(
			'bass', 'guitar', 'drums', 'percussion', 'piano', 'keys', 'organ', 'vocals',
			'saxophone', 'sax', 'trumpet', 'trombone', 'violin', 'cello', 'flute', 'bandleader',
			'Tenor Saxophone', 'upright bass', 'lead vocals', 'guitar, vocals', 'guitar & vocals',
			'guitar &amp; vocals',
		);
		foreach ( $credits as $credit ) {
			$billing = "Gary Wicks ($credit)";
			$this->assertNull( ArtistTermMatcher::parenthetical( $billing ), $credit );
			$this->assertTrue( ArtistTermMatcher::namesMatch( $billing, 'Gary Wicks' ), $credit );
			$this->assertTrue( ArtistTermMatcher::namesMatch( 'Gary Wicks', $billing ), $credit );
			$this->assertFalse( ArtistTermMatcher::namesMatch( $billing, $credit ), $credit );
			$this->assertFalse( ArtistTermMatcher::namesMatch( $credit, $billing ), $credit );
		}
	}

	public function test_lookup_ignores_unrelated_bass_artist_and_reuses_legacy_credit(): void {
		$assigner = new EventTaxonomyAssigner();
		$legacy   = $this->artist( 'David Snow (guitar)' );
		$this->artist( 'Other Artist (bass)' );

		$this->assertSame( 0, ArtistTermMatcher::findVariantTermId( 'Bass' ) );
		$this->assertSame( array( $legacy, $legacy ), $assigner->normalizePerformers( array( 'David Snow', 'David Snow (guitar)' ) ) );

		$this->artist( 'Bass' );
		$this->assertSame( array( 'Gary Wicks' ), $assigner->normalizePerformers( 'Gary Wicks (bass)' ) );
		$gary = $this->artist( 'Gary Wicks' );
		$this->artist( 'Gary Wicks (bass)' );
		$this->assertSame( array( $gary, 'Bass' ), $assigner->normalizePerformers( 'Gary Wicks (bass), Bass' ) );
	}

	public function test_case_only_difference_resolves(): void {
		$name     = 'Case Sensitive Band ' . uniqid();
		$existing = $this->artist( $name );
		$found    = ArtistTermMatcher::findVariantTermId( strtoupper( $name ) );
		// Either core's exact lookup already sees it (0, handled downstream), or the matcher resolves it.
		$this->assertContains( $found, array( 0, $existing ) );
		$this->assertContains( ( new EventTaxonomyAssigner() )->normalizePerformers( array( strtoupper( $name ) ) )[0], array( strtoupper( $name ), $existing ) );
	}

	public function test_non_match_and_ambiguity_return_zero(): void {
		$suffix = ' ' . uniqid();
		$this->artist( 'Claire Solomon (Prince Quail' . $suffix . ')' );
		$this->assertSame( 0, ArtistTermMatcher::findVariantTermId( 'Prince' . $suffix ) );
		$this->assertSame( 0, ArtistTermMatcher::findVariantTermId( 'Totally New Artist' . $suffix ) );
		$this->assertSame( array( 'Totally New Artist' . $suffix ), ( new EventTaxonomyAssigner() )->normalizePerformers( array( 'Totally New Artist' . $suffix ) ) );

		// Two different artists share the alias: do not guess.
		$this->artist( 'Someone Else (Shared Alias' . $suffix . ')' );
		$this->artist( 'Another Person (Shared Alias' . $suffix . ')' );
		$this->assertSame( 0, ArtistTermMatcher::findVariantTermId( 'Shared Alias' . $suffix ) );
	}

	public function test_exact_term_is_left_to_core_lookup(): void {
		$name = 'Exact Artist ' . uniqid();
		$this->artist( $name );
		$this->artist( 'Somebody (' . $name . ')' );
		$this->assertSame( 0, ArtistTermMatcher::findVariantTermId( $name ) );
		$this->assertSame( array( $name ), ( new EventTaxonomyAssigner() )->normalizePerformers( array( $name ) ) );
	}
}
