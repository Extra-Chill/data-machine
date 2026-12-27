<?php
/**
 * Integration coverage for curated term aliases.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\Taxonomy\DeleteTaxonomyTermAbility;
use DataMachine\Abilities\Taxonomy\ResolveTermAbility;
use DataMachine\Abilities\Taxonomy\TermAliasAbility;
use DataMachine\Abilities\Taxonomy\UpdateTaxonomyTermAbility;
use DataMachine\Core\WordPress\TaxonomyHandler;
use DataMachine\Core\WordPress\TermAliases;
use WP_UnitTestCase;

class TermAliasTest extends WP_UnitTestCase {

	private function term( string $name, string $taxonomy = 'post_tag', array $args = array() ): int {
		$result = wp_insert_term( $name, $taxonomy, $args );
		$this->assertNotWPError( $result );
		return (int) $result['term_id'];
	}

	public function test_alias_resolution_precedes_literal_name_and_slug_but_not_ids(): void {
		$target    = $this->term( 'Canonical' );
		$duplicate = $this->term( 'Café & Co.' );
		$this->term( 'Old Term', 'post_tag', array( 'slug' => 'retired-slug' ) );

		foreach ( array( 'Café & Co.', 'retired-slug', (string) $duplicate ) as $alias ) {
			$this->assertNotWPError( TermAliases::add( 'post_tag', $target, $alias ) );
		}
		foreach ( array( 'Café & Co.', '  CAFÉ&nbsp;&amp;   CO. ', 'retired-slug' ) as $name ) {
			$result = ResolveTermAbility::resolve( $name, 'post_tag' );
			$this->assertNotWPError( $result );
			$this->assertSame( $target, $result['term_id'] );
			$this->assertTrue( $result['alias_used'] );
		}
		foreach ( array( $duplicate, (string) $duplicate, '0' . $duplicate ) as $identifier ) {
			$result = ResolveTermAbility::resolve( $identifier, 'post_tag' );
			$this->assertNotWPError( $result );
			$this->assertSame( $duplicate, $result['term_id'] );
			$this->assertFalse( $result['alias_used'] );
		}
		$this->assertNull( TermAliases::find( 'Cafe & Co!', 'post_tag' ) );
	}

	public function test_taxonomy_scope_and_deleted_target(): void {
		$tag      = $this->term( 'Tag Target' );
		$category = $this->term( 'Category Target', 'category' );
		$literal  = $this->term( 'Shared Name' );
		$this->assertNotWPError( TermAliases::add( 'post_tag', $tag, 'Shared Name' ) );
		$this->assertNotWPError( TermAliases::add( 'category', $category, 'Shared Name' ) );
		$this->assertSame( $tag, ResolveTermAbility::resolve( 'Shared Name', 'post_tag' )['term_id'] );
		$this->assertSame( $category, ResolveTermAbility::resolve( 'Shared Name', 'category' )['term_id'] );

		$this->assertTrue( wp_delete_term( $tag, 'post_tag' ) );
		$result = ResolveTermAbility::resolve( 'Shared Name', 'post_tag' );
		$this->assertSame( $literal, $result['term_id'] );
		$this->assertFalse( $result['alias_used'] );
	}

	public function test_alias_never_creates_a_term_and_assignment_deduplicates_in_order(): void {
		$target = $this->term( 'Canonical' );
		$other  = $this->term( 'Another Term' );
		$this->assertNotWPError( TermAliases::add( 'post_tag', $target, 'Another Name' ) );
		$this->assertNotWPError( TermAliases::add( 'post_tag', $target, '999999' ) );
		$this->assertWPError( ResolveTermAbility::resolve( 999999, 'post_tag', true ) );
		$result = ResolveTermAbility::resolve( 'Another Name', 'post_tag', true );
		$this->assertSame( $target, $result['term_id'] );
		$this->assertFalse( $result['created'] );
		$this->assertNull( term_exists( 'Another Name', 'post_tag' ) );

		$post   = self::factory()->post->create();
		$result = ( new TaxonomyHandler() )->assignTaxonomy( $post, 'post_tag', array( 'Another Term', 'Another Name', 'Canonical', 999999 ) );
		$this->assertSame( array( $other, $target ), $result['term_ids'] );
		$this->assertSame( 2, $result['term_count'] );
		$this->assertSame( 'term_not_found', $result['errors'][0]['code'] );
		$this->assertEqualsCanonicalizing( array( $other, $target ), wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) ) );
	}

	public function test_update_and_delete_only_address_the_literal_term(): void {
		$target    = $this->term( 'Canonical' );
		$duplicate = $this->term( 'Leftover' );
		$this->assertNotWPError( TermAliases::add( 'post_tag', $target, 'Leftover' ) );
		$input  = array(
			'taxonomy' => 'post_tag',
			'term'     => 'Leftover',
		);
		$update = new UpdateTaxonomyTermAbility();
		$delete = new DeleteTaxonomyTermAbility();
		$this->assertNotWPError( $update->execute( $input + array( 'description' => 'Changed' ) ) );
		$this->assertSame( 'Changed', get_term( $duplicate )->description );
		$this->assertSame( '', get_term( $target )->description );
		$this->assertNotWPError( $delete->execute( $input ) );
		$this->assertNull( get_term( $duplicate ) );
		$this->assertWPError( $delete->execute( $input ) );
		$this->assertSame( $target, ResolveTermAbility::resolve( 'Leftover', 'post_tag' )['term_id'] );
	}

	public function test_registered_alias_abilities_validate_and_are_idempotent(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$target = $this->term( 'Canonical' );
		$other  = $this->term( 'Other' );
		$add    = wp_get_ability( TermAliasAbility::ADD );
		$list   = wp_get_ability( TermAliasAbility::LIST_ALIASES );
		$remove = wp_get_ability( TermAliasAbility::REMOVE );
		$this->assertNotNull( $add );
		$this->assertNotNull( $list );
		$this->assertNotNull( $remove );

		$input = array(
			'taxonomy' => 'post_tag',
			'term_id'  => $target,
		);
		$alias = array( 'alias' => 'Alternate &amp; Name' );
		$this->assertWPError( $add->execute( array( 'taxonomy' => 'missing' ) + $input + $alias ) );
		$this->assertWPError( $add->execute( array( 'taxonomy' => 'category' ) + $input + $alias ) );
		$this->assertWPError( $add->execute( $input + array( 'alias' => ' CANONICAL ' ) ) );
		$this->assertWPError( $add->execute( $input + array( 'alias' => '&nbsp;' ) ) );
		$this->assertWPError( $list->execute( array( 'term_id' => 999999 ) + $input ) );
		$this->assertWPError( $remove->execute( array( 'term_id' => 999999 ) + $input + $alias ) );
		$this->assertSame( array(), $list->execute( $input )['aliases'] );
		$this->assertSame( $alias['alias'], $add->execute( $input + $alias )['alias'] );
		$this->assertSame( $alias['alias'], $add->execute( $input + array( 'alias' => ' alternate  & NAME ' ) )['alias'] );
		$this->assertSame( array( $alias['alias'] ), $list->execute( $input )['aliases'] );
		$this->assertWPError( $add->execute( array( 'term_id' => $other ) + $input + $alias ) );
		$this->assertFalse( $remove->execute( array( 'term_id' => $other ) + $input + $alias )['removed'] );
		$this->assertTrue( $remove->execute( $input + array( 'alias' => 'Alternate & Name' ) )['removed'] );
		$this->assertFalse( $remove->execute( $input + $alias )['removed'] );
		$this->assertSame( array(), $list->execute( $input )['aliases'] );
		$this->assertWPError( ResolveTermAbility::resolve( 'Alternate & Name', 'post_tag' ) );
	}

	public function test_unaliased_resolution_still_uses_name_slug_fuzzy_and_create(): void {
		$id = $this->term( 'Local News', 'post_tag', array( 'slug' => 'local-beat' ) );
		foreach ( array( 'Local News', 'local-beat', 'The Local News!' ) as $name ) {
			$result = ResolveTermAbility::resolve( $name, 'post_tag', fuzzy: true );
			$this->assertSame( $id, $result['term_id'] );
			$this->assertFalse( $result['alias_used'] );
		}
		$result = ResolveTermAbility::resolve( 'Fresh Term', 'post_tag', true );
		$this->assertTrue( $result['created'] );
		$this->assertFalse( $result['alias_used'] );
	}
}
