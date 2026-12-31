<?php
/**
 * How a flow that reads a source on the web ends.
 *
 * @package DataMachine\Tests\Unit\Core\Steps\Fetch\Handlers
 */

namespace DataMachine\Tests\Unit\Core\Steps\Fetch\Handlers;

use DataMachine\Core\Database\Jobs\Jobs;
use WP_UnitTestCase;

class SourceRunTest extends WP_UnitTestCase {

	/** @dataProvider answers */
	public function test_run_fails_only_when_the_source_cannot_be_read( array $source, int $code, string $body, string $status ): void {
		$this->answer( $code, $body );

		$this->assertStringStartsWith( $status, $this->run_flow( $this->create_flow( $source ) ) );
	}

	public function test_a_second_run_skips_what_the_first_one_handled(): void {
		$this->answer( 200, '[{"id":7,"title":{"rendered":"Rye"},"content":{"rendered":"Bread"}}]' );
		$file = wp_upload_bits( 'rye.jpg', null, 'image' )['file'];
		self::factory()->attachment->create_object( $file, self::factory()->post->create(), array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Rye' ) );

		foreach ( array(
			array( 'wordpress_api' => array( 'endpoint_url' => 'https://example.com/wp-json/wp/v2/posts' ) ),
			array( 'wordpress_media' => array() ),
		) as $source ) {
			$flow = $this->create_flow( $source );
			$this->assertSame( array( 'completed', 'completed_no_items' ), array( $this->run_flow( $flow ), $this->run_flow( $flow ) ), key( $source ) );
		}
	}

	private function answer( int $code, string $body ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'response' => array( 'code' => $code, 'message' => '' ),
				'cookies'  => array(),
				'body'     => $body,
			)
		);
	}

	private function create_flow( array $source ): int {
		return wp_get_ability( 'datamachine/create-pipeline' )->execute( array(
			'pipeline_name' => 'News',
			'workflow'      => array( 'steps' => array(
				array( 'step_type' => 'fetch', 'handler_slugs' => array_keys( $source ), 'handler_configs' => $source ),
			) ),
			'flow_config'   => array( 'flow_name' => 'News', 'scheduling_config' => array( 'interval' => 'manual' ) ),
		) )['flow_id'];
	}

	private function run_flow( int $flow ): string {
		$job = wp_get_ability( 'datamachine/run-flow' )->execute( array( 'flow_id' => $flow ) )['job_id'];
		wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job ) );
		return ( new Jobs() )->get_job( $job )['status'];
	}

	public static function answers(): array {
		$rss  = array( 'rss' => array( 'feed_url' => 'https://example.com/feed/' ) );
		$site = array( 'wordpress_api' => array( 'endpoint_url' => 'https://example.com/wp-json/wp/v2/posts' ) );
		return array(
			'gone'             => array( $rss, 404, '', 'failed' ),
			'not a feed'       => array( $rss, 200, '<html><body><p>Hi</p></body></html>', 'failed' ),
			'RSS, no posts'    => array( $rss, 200, '<rss version="2.0"><channel><title>News</title></channel></rss>', 'completed_no_items' ),
			'Atom, no posts'   => array( $rss, 200, '<feed xmlns="http://www.w3.org/2005/Atom"><title>News</title></feed>', 'completed_no_items' ),
			'site gone'        => array( $site, 404, '', 'failed' ),
			'not posts'        => array( $site, 200, '{"name":"Example"}', 'failed' ),
			'site, no posts'   => array( $site, 200, '[]', 'completed_no_items' ),
		);
	}
}
