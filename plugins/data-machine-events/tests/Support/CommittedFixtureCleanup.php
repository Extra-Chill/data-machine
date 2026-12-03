<?php
/**
 * Removes fixtures that a test committed past the WordPress test transaction.
 *
 * Tests that run in autocommit mode, or that exercise code issuing its own
 * START TRANSACTION/COMMIT, persist their posts and terms beyond the per-test
 * ROLLBACK. Left behind, those rows inflate global counts in later tests.
 *
 * @package DataMachineEvents\Tests\Support
 */

namespace DataMachineEvents\Tests\Support;

trait CommittedFixtureCleanup {

	/** @var array<int,int> */
	private array $committed_cleanup_posts = array();

	/** @var array<int,string> Term ID => taxonomy. */
	private array $committed_cleanup_terms = array();

	/** Record every post and term created during the test. Call from setUp(). */
	protected function trackCommittedFixtures(): void {
		$this->committed_cleanup_posts = array();
		$this->committed_cleanup_terms = array();
		add_action( 'wp_insert_post', array( $this, 'recordCommittedPost' ) );
		add_action( 'created_term', array( $this, 'recordCommittedTerm' ), 10, 3 );
	}

	/** @internal Hook callback. */
	public function recordCommittedPost( int $post_id ): void {
		$this->committed_cleanup_posts[ $post_id ] = $post_id;
	}

	/** @internal Hook callback. */
	public function recordCommittedTerm( int $term_id, int $tt_id, string $taxonomy ): void {
		$this->committed_cleanup_terms[ $term_id ] = $taxonomy;
	}

	/**
	 * Roll back the open transaction, then delete and commit whatever survived.
	 * Call from tearDown() before parent::tearDown(), while taxonomies are registered.
	 */
	protected function deleteCommittedFixtures(): void {
		global $wpdb;
		remove_action( 'wp_insert_post', array( $this, 'recordCommittedPost' ) );
		remove_action( 'created_term', array( $this, 'recordCommittedTerm' ), 10 );

		$wpdb->query( 'ROLLBACK' );
		foreach ( $this->committed_cleanup_posts as $post_id ) {
			clean_post_cache( $post_id );
			if ( get_post( $post_id ) ) {
				wp_delete_post( $post_id, true );
			}
		}
		foreach ( array_reverse( $this->committed_cleanup_terms, true ) as $term_id => $taxonomy ) {
			clean_term_cache( $term_id, $taxonomy );
			if ( taxonomy_exists( $taxonomy ) && term_exists( (int) $term_id, $taxonomy ) ) {
				wp_delete_term( (int) $term_id, $taxonomy );
			}
		}
		$wpdb->query( 'COMMIT' );
	}
}
