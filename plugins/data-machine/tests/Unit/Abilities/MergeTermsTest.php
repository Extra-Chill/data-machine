<?php
/**
 * Integration coverage for merging literal taxonomy terms.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\Taxonomy\MergeTermsAbility;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\WordPress\TermAliases;
use WP_UnitTestCase;

class MergeTermsTest extends WP_UnitTestCase {
	private const TAXONOMY = 'merge_test_tax';

	private int $source;
	private int $target;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		register_post_type( 'merge_test_post' );
		register_taxonomy( self::TAXONOMY, array( 'post', 'merge_test_post' ), array( 'sort' => true, 'hierarchical' => true ) );
		$this->source = $this->term( 'Duplicate', array( 'description' => 'Original description' ) );
		$this->target = $this->term( 'Canonical' );
	}

	public function tear_down(): void {
		unregister_taxonomy( self::TAXONOMY );
		unregister_post_type( 'merge_test_post' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function term( string $name, array $args = array() ): int {
		$term = wp_insert_term( $name, self::TAXONOMY, $args );
		$this->assertNotWPError( $term );
		return (int) $term['term_id'];
	}

	private function merge( array $overrides = array() ): array {
		$ability = wp_get_ability( MergeTermsAbility::ABILITY_NAME );
		$this->assertNotNull( $ability );
		$result = $ability->execute( $overrides + array( 'taxonomy' => self::TAXONOMY, 'source_term_ids' => array( $this->source ), 'target_term_id' => $this->target ) );
		$this->assertNotWPError( $result );
		return $result;
	}

	private function orderedTerms( int $post ): array {
		return array_map( 'intval', wp_get_object_terms( $post, self::TAXONOMY, array( 'fields' => 'ids', 'orderby' => 'term_order' ) ) );
	}

	public function test_dry_run_then_merge_and_rerun(): void {
		$a = $this->term( 'First Neighbor' );
		$b = $this->term( 'Second Neighbor' );
		$relationships = array(
			array( array( $this->source, $b, $a ), array( $this->target, $b, $a ) ),
			array( array( $b, $this->source, $a ), array( $b, $this->target, $a ) ),
			array( array( $b, $a, $this->source ), array( $b, $a, $this->target ) ),
			array( array( $this->source, $a, $this->target, $b ), array( $this->target, $a, $b ) ),
			array( array( $this->target, $b, $this->source, $a ), array( $this->target, $b, $a ) ),
		);
		$posts = array();
		foreach ( $relationships as $index => list( $before, $after ) ) {
			$post = self::factory()->post->create( array( 'post_type' => $index % 2 ? 'merge_test_post' : 'post', 'post_status' => 'draft', 'post_content' => 'Original billing' ) );
			$this->assertNotWPError( wp_set_object_terms( $post, $before, self::TAXONOMY ) );
			$posts[ $post ] = array( $before, $after );
		}
		$this->assertNotWPError( TermAliases::add( self::TAXONOMY, $this->source, 'Former Spelling' ) );
		update_term_meta( $this->source, 'conflict', 'incoming' );
		update_term_meta( $this->target, 'conflict', '0' );
		update_term_meta( $this->target, 'details', '' );
		add_term_meta( $this->source, 'details', array( 'detail' => 'value' ) );
		add_term_meta( $this->source, 'details', 'second value' );
		$events = array();
		$listener = static function ( $source, $target, $url ) use ( &$events ): void {
			$events[] = array( $source, $target, $url, get_term( $source->term_id ) );
		};
		add_action( 'datamachine_term_merged', $listener, 10, 3 );
		try {
			$preview = $this->merge();
			$this->assertFalse( $preview['apply'] );
			$plan = $preview['sources'][0];
			$this->assertSame( 'planned', $plan['status'] );
			$this->assertSame( 'duplicate', $plan['slug'] );
			$this->assertSame( 'canonical', $preview['target']['slug'] );
			$this->assertSame( 5, $plan['object_count'] );
			$this->assertSame( 2, $plan['already_on_target_count'] );
			$this->assertSame( array( 'details' ), $plan['meta_to_fill'] );
			$this->assertSame( array( 'conflict' ), $plan['meta_conflicts'] );
			$this->assertSame( array( 'Former Spelling' ), $plan['aliases_to_move'] );
			$this->assertSame( '', get_term( $this->target )->description );
			$this->assertSame( array( '' ), get_term_meta( $this->target, 'details', false ) );
			$this->assertSame( array(), TermAliases::get( self::TAXONOMY, $this->target ) );
			$this->assertSame( array(), $events );
			foreach ( $posts as $post => list( $before ) ) {
				$this->assertSame( $before, $this->orderedTerms( $post ) );
			}

			$applied = $this->merge( array( 'apply' => true ) );
			$this->assertTrue( $applied['success'], wp_json_encode( $applied ) );
			$this->assertSame( 5, $applied['sources'][0]['objects_reassigned'] );
			$this->assertNull( get_term( $this->source ) );
			foreach ( $posts as $post => list( , $after ) ) {
				$this->assertSame( $after, $this->orderedTerms( $post ) );
				$this->assertSame( 'Original billing', get_post( $post )->post_content );
			}
			$this->assertSame( 'Original description', get_term( $this->target )->description );
			$this->assertSame( '0', get_term_meta( $this->target, 'conflict', true ) );
			$this->assertSame( array( array( 'detail' => 'value' ), 'second value' ), get_term_meta( $this->target, 'details', false ) );
			$this->assertSame( array( 'Duplicate', 'Former Spelling' ), TermAliases::get( self::TAXONOMY, $this->target ) );
			$this->assertSame( 'missing', $this->merge( array( 'apply' => true ) )['sources'][0]['status'] );
			$this->assertCount( 1, $events );
			$this->assertSame( 'Duplicate', $events[0][0]->name );
			$this->assertSame( $this->target, (int) $events[0][1]->term_id );
			$this->assertNotEmpty( $plan['url'] );
			$this->assertSame( $plan['url'], $events[0][2] );
			$this->assertNull( $events[0][3] );
		} finally {
			remove_action( 'datamachine_term_merged', $listener );
		}
	}

	public function test_failed_reassignment_keeps_source_and_can_resume(): void {
		$good = self::factory()->post->create();
		$bad  = self::factory()->post->create();
		wp_set_object_terms( $good, array( $this->source ), self::TAXONOMY );
		wp_set_object_terms( $bad, array( $this->source ), self::TAXONOMY );
		// WordPress can return success even when the relationship insert does not land.
		global $wpdb;
		$skip_insert = static fn( string $sql ): string => str_starts_with( $sql, 'INSERT INTO `' . $wpdb->term_relationships . '`' ) ? 'SELECT 1' : $sql;
		$arm = static function ( $object_id, $tt_id, $taxonomy ) use ( $bad, $skip_insert ): void {
			if ( $bad === (int) $object_id && self::TAXONOMY === $taxonomy ) {
				add_filter( 'query', $skip_insert );
			}
		};
		add_action( 'add_term_relationship', $arm, 10, 3 );
		try {
			$result = $this->merge( array( 'apply' => true ) );
			$this->assertFalse( $result['success'] );
			$this->assertSame( 'reassignment_failed', $result['sources'][0]['error']['code'] );
			$this->assertSame( 1, $result['sources'][0]['objects_reassigned'] );
			$this->assertInstanceOf( \WP_Term::class, get_term( $this->source ) );
			$this->assertSame( array( $this->source ), $this->orderedTerms( $bad ) );
			$this->assertSame( '', get_term( $this->target )->description );
		} finally {
			remove_action( 'add_term_relationship', $arm );
			remove_filter( 'query', $skip_insert );
		}
		$this->assertTrue( $this->merge( array( 'apply' => true ) )['success'] );
		$this->assertSame( array( $this->target ), $this->orderedTerms( $bad ) );
	}

	public function test_filter_and_children_block_dry_run_and_apply(): void {
		$this->term( 'Child', array( 'parent' => $this->source ) );
		$filter = static function ( array $blockers ): array {
			$blockers[] = array( 'code' => 'test_blocker', 'message' => 'Managed elsewhere.' );
			return $blockers;
		};
		add_filter( 'datamachine_term_merge_blockers', $filter );
		try {
			foreach ( array( false, true ) as $apply ) {
				$result = $this->merge( array( 'apply' => $apply ) );
				$this->assertSame( 'blocked', $result['sources'][0]['status'] );
				$this->assertSame( array( 'has_children', 'test_blocker' ), array_column( $result['sources'][0]['blockers'], 'code' ) );
			}
			$this->assertInstanceOf( \WP_Term::class, get_term( $this->source ) );
		} finally {
			remove_filter( 'datamachine_term_merge_blockers', $filter );
		}
	}

	public function test_saved_flow_and_pipeline_references_block_merges(): void {
		$key = 'taxonomy_' . self::TAXONOMY . '_selection';
		$pipeline = ( new Pipelines() )->create_pipeline( array( 'pipeline_name' => 'Editorial Template', 'pipeline_config' => array( array( $key => $this->source ) ) ) );
		$this->assertIsInt( $pipeline );
		$flow = ( new Flows() )->create_flow(
			array(
				'pipeline_id'       => $pipeline,
				'flow_name'         => 'Morning Import',
				'flow_config'       => array( array( 'handler_config' => array( 'fetch' => array( $key => (string) $this->source ) ) ) ),
				'scheduling_config' => array(),
			)
		);
		$this->assertIsInt( $flow );
		$result = $this->merge( array( 'apply' => true ) );
		$blockers = $result['sources'][0]['blockers'];
		$this->assertSame( array( 'flow_reference', 'pipeline_reference' ), array_column( $blockers, 'code' ) );
		$this->assertStringContainsString( 'Morning Import', $blockers[0]['message'] );
		$this->assertStringContainsString( 'Editorial Template', $blockers[1]['message'] );
		$this->assertInstanceOf( \WP_Term::class, get_term( $this->source ) );
	}
}
