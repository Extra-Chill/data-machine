<?php
/**
 * How a flow that reads a feed ends.
 *
 * @package DataMachine\Tests\Unit\Core\Steps\Fetch\Handlers
 */

namespace DataMachine\Tests\Unit\Core\Steps\Fetch\Handlers;

use DataMachine\Core\Database\Jobs\Jobs;
use WP_UnitTestCase;

class RssRunTest extends WP_UnitTestCase {

	/** @dataProvider feeds */
	public function test_run_fails_only_when_the_feed_cannot_be_read( int $code, string $body, string $status ): void {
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
		$flow = wp_get_ability( 'datamachine/create-pipeline' )->execute( array(
			'pipeline_name' => 'News',
			'workflow'      => array( 'steps' => array(
				array( 'step_type' => 'fetch', 'handler_slugs' => array( 'rss' ), 'handler_configs' => array( 'rss' => array( 'feed_url' => 'https://example.com/feed/' ) ) ),
			) ),
			'flow_config'   => array( 'flow_name' => 'News', 'scheduling_config' => array( 'interval' => 'manual' ) ),
		) );
		$job  = wp_get_ability( 'datamachine/run-flow' )->execute( array( 'flow_id' => $flow['flow_id'] ) )['job_id'];
		wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job ) );

		$this->assertStringStartsWith( $status, ( new Jobs() )->get_job( $job )['status'] );
	}

	public static function feeds(): array {
		return array(
			'gone'             => array( 404, '', 'failed' ),
			'not a feed'       => array( 200, '<html><body><p>Hi</p></body></html>', 'failed' ),
			'RSS, no posts'    => array( 200, '<rss version="2.0"><channel><title>News</title></channel></rss>', 'completed_no_items' ),
			'Atom, no posts'   => array( 200, '<feed xmlns="http://www.w3.org/2005/Atom"><title>News</title></feed>', 'completed_no_items' ),
		);
	}
}
