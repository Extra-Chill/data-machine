<?php
/**
 * Regression tests for internal-linking candidate discovery.
 *
 * @package DataMachine\Tests\Unit\Engine\AI\System\Tasks
 */

namespace DataMachine\Tests\Unit\Engine\AI\System\Tasks;

use DataMachine\Engine\AI\System\Tasks\InternalLinkingTask;
use DataMachine\Tests\Unit\Support\WpAiClientTestDouble;
use WP_UnitTestCase;

require_once dirname( __DIR__, 4 ) . '/Support/WpAiClientTestDoubles.php';

final class InternalLinkingCandidatesTest extends WP_UnitTestCase {

	private const POST_TYPE = 'dm_linking_test';
	private const TAXONOMY  = 'dm_linking_artist';
	private const FILTER    = 'datamachine_internal_linking_candidates';

	public function set_up(): void {
		parent::set_up();
		WpAiClientTestDouble::reset();
		register_post_type( self::POST_TYPE, array( 'public' => true ) );
		register_taxonomy( self::TAXONOMY, self::POST_TYPE );
	}

	public function tear_down(): void {
		WpAiClientTestDouble::reset();
		unregister_taxonomy( self::TAXONOMY );
		unregister_post_type( self::POST_TYPE );
		parent::tear_down();
	}

	public function test_custom_taxonomy_post_uses_filter_supplied_candidate(): void {
		$post_id = $this->create_source_post();
		$artist  = self::factory()->term->create( array( 'taxonomy' => self::TAXONOMY ) );
		wp_set_object_terms( $post_id, array( $artist ), self::TAXONOMY );

		$url = 'https://example.com/artist/';
		add_filter( self::FILTER, function ( $candidates, $source_id, $title, $categories, $tags, $limit ) use ( $post_id, $artist, $url ) {
			$this->assertSame( $post_id, $source_id );
			$this->assertSame( 'Festival news', $title );
			$this->assertSame( array(), $categories );
			$this->assertSame( array(), $tags );
			$this->assertSame( array(), $candidates );
			$this->assertSame( 3, $limit );
			$this->assertTrue( has_term( $artist, self::TAXONOMY, $source_id ) );

			return array(
				array(
					'url'   => $url,
					'title' => 'Festival artist',
				),
			);
		}, 10, 6 );

		WpAiClientTestDouble::set_response_callback( static function () use ( $url ): array {
			return array(
				'success' => true,
				'data'    => array( 'content' => '<p>Meet the <a href="' . $url . '">festival artist</a>.</p>' ),
			);
		} );

		$task = $this->create_task();
		$task->expects( $this->once() )->method( 'resolveSystemModel' )->willReturn( array(
			'provider' => 'openai',
			'model'    => 'gpt-4',
		) );
		$task->expects( $this->once() )->method( 'completeJob' )->with( 1, $this->callback( function ( array $result ) use ( $url ): bool {
			$this->assertSame( 1, $result['links_inserted'] );
			$this->assertSame( $url, $result['links'][0]['url'] );
			return true;
		} ) );

		$task->executeTask( 1, array( 'post_id' => $post_id ) );

		$this->assertStringContainsString( 'href="' . $url . '"', get_post_field( 'post_content', $post_id ) );
	}

	public function test_post_without_terms_or_filter_candidates_skips_cleanly(): void {
		$post_id = $this->create_source_post();
		$task    = $this->create_task();
		$task->expects( $this->never() )->method( 'resolveSystemModel' );
		$task->expects( $this->once() )->method( 'completeJob' )->with(
			1,
			array(
				'skipped' => true,
				'post_id' => $post_id,
				'reason'  => 'No related posts found',
			)
		);

		$task->executeTask( 1, array( 'post_id' => $post_id ) );
	}

	public function test_core_discovery_only_returns_candidates_of_the_source_post_type(): void {
		register_taxonomy_for_object_type( 'post_tag', self::POST_TYPE );
		$post_id = $this->create_source_post();
		$related = self::factory()->post->create( array( 'post_type' => self::POST_TYPE ) );
		$other   = self::factory()->post->create();
		$tag     = self::factory()->tag->create();
		foreach ( array( $post_id, $related, $other ) as $id ) {
			wp_set_object_terms( $id, array( $tag ), 'post_tag' );
		}

		add_filter( self::FILTER, function ( $candidates ) use ( $related ) {
			$this->assertSame( array( $related ), array_column( $candidates, 'id' ) );
			return array();
		} );

		$task = $this->create_task();
		$task->expects( $this->never() )->method( 'resolveSystemModel' );
		$task->expects( $this->once() )->method( 'completeJob' )->with( 1, array(
			'skipped' => true,
			'post_id' => $post_id,
			'reason'  => 'No related posts found',
		) );
		$task->executeTask( 1, array( 'post_id' => $post_id ) );
	}

	private function create_source_post(): int {
		return self::factory()->post->create( array(
			'post_type'    => self::POST_TYPE,
			'post_title'   => 'Festival news',
			'post_content' => '<!-- wp:paragraph --><p>Meet the festival artist.</p><!-- /wp:paragraph -->',
		) );
	}

	private function create_task(): InternalLinkingTask {
		$task = $this->createPartialMock( InternalLinkingTask::class, array( 'completeJob', 'failJob', 'resolveSystemModel' ) );
		$task->expects( $this->never() )->method( 'failJob' );
		return $task;
	}
}
