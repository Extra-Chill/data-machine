<?php
/**
 * Opt-in spelling match of the resolve-term ability (#4690).
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\Taxonomy\ResolveTermAbility;
use DataMachine\Core\WordPress\TaxonomyHandler;
use DataMachine\Core\WordPress\TermAliases;
use WP_UnitTestCase;

class ResolveTermSpellingTest extends WP_UnitTestCase {

	/** The slug is unrelated to the name, so only the name can match. */
	private function term( string $name ): int {
		$result = wp_insert_term( $name, 'post_tag', array( 'slug' => 'term-' . wp_generate_uuid4() ) );
		$this->assertNotWPError( $result );
		return (int) $result['term_id'];
	}

	private function resolve( string $name, bool $create = false ): array|\WP_Error {
		return ResolveTermAbility::resolve( $name, 'post_tag', $create, match_spelling: true );
	}

	/** @dataProvider reused_spellings */
	public function test_reuses_the_only_term_with_another_spelling( string $existing, string $incoming ): void {
		foreach ( array( array( $existing, $incoming ), array( $incoming, $existing ) ) as list( $stored, $name ) ) {
			$id     = $this->term( $stored );
			$result = $this->resolve( $name, true );

			$this->assertNotWPError( $result );
			$this->assertSame( $id, $result['term_id'], "$name should reuse $stored" );
			$this->assertFalse( $result['created'] );
			$this->assertTrue( $result['spelling_used'] );
			wp_delete_term( $id, 'post_tag' );
		}
	}

	public function reused_spellings(): array {
		return array(
			'ampersand and word'  => array( 'Max Goldschmid & the Century Room house band', 'Max Goldschmid and the Century Room house band' ),
			'plus and ampersand'  => array( 'Florence + The Machine', 'Florence & The Machine' ),
			'plus and word'       => array( 'Florence + The Machine', 'Florence AND the Machine' ),
			'mixed connectors'    => array( 'Red & Blue and Green', 'Red + Blue & Green' ),
			'one-letter names'    => array( 'A & B & C', 'A and B and C' ),
			'apostrophe'          => array( "Guns N' Roses", 'Guns N’ Roses' ),
			'leading apostrophe'  => array( "'Til Tuesday", '‘Til Tuesday' ),
			'dash'                => array( 'Jay-Z', 'Jay–Z' ),
			'encoded ampersand'   => array( 'R&B Kings & Queens', 'R&amp;B Kings and Queens' ),
			'like wildcards kept' => array( '100% Fun_Time & Co', '100% Fun_Time and Co' ),
		);
	}

	/** @dataProvider separate_names */
	public function test_other_differences_create_a_separate_term( string $existing, string $incoming ): void {
		$id     = $this->term( $existing );
		$result = $this->resolve( $incoming, true );

		$this->assertNotWPError( $result );
		$this->assertTrue( $result['created'] );
		$this->assertNotSame( $id, $result['term_id'] );
	}

	public function separate_names(): array {
		return array(
			'article'             => array( 'The Haunt', 'Haunt' ),
			'dots'                => array( 'moe.', 'M.O.E' ),
			'initials'            => array( 'SiM', 'S.I.M' ),
			'initials with dots'  => array( 'M.C. Eric Lemons', 'MC Eric Lemons' ),
			'connector left out'  => array( 'Hall & Oates', 'Hall Oates' ),
			'and inside a word'   => array( 'Brandy Lane', 'Br&y Lane' ),
			'dash left out'       => array( 'Jay-Z', 'JayZ' ),
			'apostrophe left out' => array( "D'Angelo", 'DAngelo' ),
			'article and joiner'  => array( 'The Bell & Whistle', 'Bell and Whistle' ),
			'longer name'         => array( 'Max & the Big Band', 'Max and the Band' ),
		);
	}

	public function test_several_matches_create_a_term_as_before(): void {
		$ids    = array( $this->term( 'Salt & Stone' ), $this->term( 'Salt and Stone' ) );
		$result = $this->resolve( 'Salt + Stone', true );

		$this->assertNotWPError( $result );
		$this->assertTrue( $result['created'] );
		$this->assertNotContains( $result['term_id'], $ids );
	}

	public function test_aliases_names_and_slugs_win(): void {
		$variant = $this->term( 'Salt & Stone' );
		$alias   = $this->term( 'Curated Target' );
		$this->assertNotWPError( TermAliases::add( 'post_tag', $alias, 'Salt and Stone' ) );
		$this->assertSame( $alias, $this->resolve( 'Salt and Stone' )['term_id'] );

		$exact = $this->term( 'Salt + Stone' );
		$this->assertSame( $exact, $this->resolve( 'Salt + Stone' )['term_id'] );
		$this->assertSame( $variant, $this->resolve( 'Salt & Stone' )['term_id'] );

		$this->term( 'Oak & Ash' );
		$slug = wp_insert_term( 'Renamed Act', 'post_tag', array( 'slug' => 'oak-and-ash' ) );
		$this->assertSame( (int) $slug['term_id'], $this->resolve( 'Oak and Ash' )['term_id'] );
	}

	public function test_match_is_opt_in_and_scoped_to_the_taxonomy(): void {
		$this->term( 'Salt & Stone' );
		$this->assertWPError( ResolveTermAbility::resolve( 'Salt and Stone', 'post_tag' ) );
		$this->assertWPError( ResolveTermAbility::resolve( 'Salt and Stone', 'category', match_spelling: true ) );

		$post    = self::factory()->post->create();
		$handler = new TaxonomyHandler();
		$this->assertCount( 2, $handler->assignTaxonomy( $post, 'post_tag', array( 'Salt & Stone', 'Salt and Stone' ) )['term_ids'] );
		$this->assertCount( 1, $handler->assignTaxonomy( $post, 'post_tag', array( 'New & Act', 'New and Act' ), true )['term_ids'] );
	}

	public function test_lookup_reads_a_bounded_number_of_rows(): void {
		global $wpdb;
		$this->term( 'Salt & Stone' );
		$queries = array();
		$watch   = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $watch );
		$this->resolve( 'Salt and Stone' );
		remove_filter( 'query', $watch );

		$lookups = array_filter( $queries, static fn( string $query ): bool => str_contains( $query, 't.name LIKE' ) );
		$this->assertCount( 1, $lookups );
		$this->assertStringContainsString( 'LIMIT 201', $wpdb->remove_placeholder_escape( reset( $lookups ) ) );
		$this->assertStringContainsString( "LIKE 'Salt % Stone'", $wpdb->remove_placeholder_escape( reset( $lookups ) ) );
	}
}
