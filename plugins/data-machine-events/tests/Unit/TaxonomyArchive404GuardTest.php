<?php
/**
 * prevent_taxonomy_archive_404 guard tests (issue #927).
 *
 * The 404-prevention rewrite (post_type=events, fields=ids, paged=1) is for
 * real event taxonomy archives only. A singular request that also carries a
 * taxonomy query var (e.g. /submit/?venue=Foo) must keep resolving as the
 * page with a WP_Post, never as a fields=ids archive whose $wp_query->post
 * is an int.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\Event_Post_Type;
use WP_Post;
use WP_Query;
use WP_UnitTestCase;

class TaxonomyArchive404GuardTest extends WP_UnitTestCase {

	/**
	 * Run a main query for the given vars with the guard attached.
	 */
	private function main_query( array $query_vars ): WP_Query {
		global $wp_the_query, $wp_query;

		// Start from a clean post-loop context regardless of what earlier
		// test classes left behind.
		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test isolation.
		wp_cache_flush();

		$wp_the_query = new WP_Query();
		$wp_query     = $wp_the_query;
		$wp_query->query( $query_vars );

		return $wp_query;
	}

	public function set_up(): void {
		parent::set_up();

		// Pin reading settings: a static front page / posts page would make
		// core treat the requested page specially.
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );
		update_option( 'page_for_posts', 0 );

		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}

		if ( ! has_action( 'pre_get_posts', array( Event_Post_Type::class, 'prevent_taxonomy_archive_404' ) ) ) {
			add_action( 'pre_get_posts', array( Event_Post_Type::class, 'prevent_taxonomy_archive_404' ) );
		}
	}

	public function test_page_request_with_venue_query_var_stays_a_page(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'submit',
				'post_status' => 'publish',
			)
		);
		$venue   = self::factory()->term->create_and_get( array( 'taxonomy' => 'venue', 'name' => 'The Pour House' ) );

		// Request the slug the page actually got: if any earlier test left a
		// 'submit' post behind, wp_unique_post_slug() suffixes ours, and a
		// hard-coded 'submit' would resolve to the wrong (or a stale) row.
		$slug = get_post_field( 'post_name', $page_id );
		$this->assertNotEmpty( $slug );

		$query = $this->main_query(
			array(
				'pagename' => $slug,
				'venue'    => $venue->slug,
			)
		);

		$this->assertTrue( $query->is_page() );
		$this->assertNotSame( 'ids', $query->get( 'fields' ) );
		$this->assertInstanceOf( WP_Post::class, $query->post );
		$this->assertSame( $page_id, $query->post->ID );
	}

	public function test_venue_archive_still_gets_minimal_events_query(): void {
		$venue = self::factory()->term->create_and_get( array( 'taxonomy' => 'venue', 'name' => 'Royal American' ) );

		$query = $this->main_query(
			array(
				'venue' => $venue->slug,
				'paged' => 3,
			)
		);

		$this->assertTrue( $query->is_tax( 'venue' ) );
		$this->assertSame( Event_Post_Type::POST_TYPE, $query->get( 'post_type' ) );
		$this->assertSame( 1, (int) $query->get( 'posts_per_page' ) );
		$this->assertSame( 'ids', $query->get( 'fields' ) );
		$this->assertTrue( $query->get( 'no_found_rows' ) );
		$this->assertSame( 'none', $query->get( 'orderby' ) );
		$this->assertSame( 1, (int) $query->get( 'paged' ) );
		$this->assertStringNotContainsString( 'ORDER BY', $query->request );
	}
}
