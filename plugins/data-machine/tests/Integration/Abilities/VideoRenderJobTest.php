<?php
/**
 * Video render ability and Action Scheduler worker integration.
 *
 * @package DataMachine\Tests\Integration\Abilities
 */

namespace DataMachine\Tests\Integration\Abilities;

use DataMachine\Abilities\Media\VideoRenderAbility;
use DataMachine\Abilities\Media\VideoRenderer;
use DataMachine\Core\ActionScheduler\GroupRegistrar;
use WP_UnitTestCase;

class VideoRenderJobTest extends WP_UnitTestCase {
	public function test_queued_edit_publishes_an_attachment_and_exposes_result(): void {
		$missing = VideoRenderer::unavailable_reason();
		if ( '' !== $missing ) {
			$this->markTestSkipped( $missing );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$source = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->assertIsInt( $source );
		$render = wp_get_ability( 'datamachine/render-video' );
		$status = wp_get_ability( 'datamachine/render-video-status' );
		$this->assertNotNull( $render );
		$this->assertNotNull( $status );
		$segment = array(
			'source'      => $source,
			'kind'        => 'image',
			'duration_ms' => 400,
		);
		$queued  = $render->execute( array(
			'segments' => array( $segment, $segment, $segment ),
			'output'   => array(
				'width'  => 180,
				'height' => 320,
				'fps'    => 10,
			),
			'title'    => 'Video render integration test',
		) );
		$this->assertNotWPError( $queued );
		$input = array( 'job_id' => $queued['job_id'] );
		try {
			$this->assertSame( $input + array( 'status' => 'pending' ), $status->execute( $input ) );
			$this->assertTrue( as_has_scheduled_action( VideoRenderAbility::HOOK, $input, GroupRegistrar::GROUP ) );
			// Dispatch the same worker hook as Action Scheduler, without draining unrelated actions.
			do_action( VideoRenderAbility::HOOK, $queued['job_id'] );
			$result = $status->execute( $input );
			$this->assertNotWPError( $result );
			$this->assertSame( 'completed', $result['status'] );
			$this->assertSame( 'video/mp4', get_post_mime_type( $result['attachment_id'] ) );
			$this->assertSame( wp_get_attachment_url( $result['attachment_id'] ), $result['url'] );
			$this->assertSame( 180, $result['width'] );
			$this->assertSame( 320, $result['height'] );
			$this->assertEqualsWithDelta( 1200, $result['duration_ms'], 100 );
			do_action( VideoRenderAbility::HOOK, $queued['job_id'] );
			$this->assertSame( $result, $status->execute( $input ), 'Replayed work must not create another attachment.' );
		} finally {
			as_unschedule_action( VideoRenderAbility::HOOK, $input, GroupRegistrar::GROUP );
			if ( isset( $result ) && is_array( $result ) && isset( $result['attachment_id'] ) ) {
				wp_delete_attachment( $result['attachment_id'], true );
			}
			wp_delete_attachment( $source, true );
		}
	}
}
