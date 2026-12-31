<?php
/**
 * Shared Instagram callback task routing tests.
 *
 * @package DataMachineSocials\Tests\Unit
 */

namespace DataMachineSocials\Tests\Unit\KeywordDm;

use DataMachine\Core\JobStatus;
use DataMachineSocials\KeywordDm\MediaKeywordDmConfig;
use DataMachineSocials\Tasks\InstagramKeywordDmTask;
use WP_UnitTestCase;

class InstagramKeywordDmTaskRoutingTest extends WP_UnitTestCase {

	public function test_shared_flow_stops_before_import_when_there_is_no_messaging_attachment(): void {
		$this->assertSame(
			JobStatus::COMPLETED,
			$this->run_task( array(
				'changes'   => array(),
				'messaging' => array( array( 'message' => array( 'text' => 'hello' ) ) ),
			), true )['job_status']
		);
	}

	public function test_shared_flow_continues_to_messaging_fetch_for_attachments(): void {
		$this->assertArrayNotHasKey(
			'job_status',
			$this->run_task( array( 'messaging' => array( array( 'message' => array( 'attachments' => array( array( 'payload' => array( 'url' => 'https://example.org/flyer.jpg' ) ) ) ) ) ) ), true )
		);
	}

	public function test_default_does_not_override_downstream_routing(): void {
		$this->assertArrayNotHasKey( 'job_status', $this->run_task( array( 'changes' => array() ), false ) );
	}

	public function test_snapshot_drops_unneeded_messages_but_keeps_story_and_flyer_inputs(): void {
		update_option( MediaKeywordDmConfig::OPTION, array( '123' => array( 'enabled' => true, 'is_story' => true ) ) );
		$story = array(
			'sender'    => array( 'id' => 'fan', 'username' => 'private' ),
			'recipient' => array( 'id' => 'account' ),
			'message'   => array( 'mid' => 'story-mid', 'text' => 'LINK', 'reply_to' => array( 'story' => array( 'id' => '123', 'url' => 'https://example.com/cdn' ) ) ),
		);
		$flyer = array(
			'sender'  => array( 'id' => 'sender' ),
			'message' => array( 'mid' => 'flyer-mid', 'attachments' => array( array( 'type' => 'ig_post', 'payload' => array( 'url' => 'https://example.com/flyer.jpg', 'title' => 'A show' ) ) ) ),
		);
		$entry    = array(
			'changes'   => array( array( 'field' => 'comments' ) ),
			'messaging' => array( array( 'sender' => array( 'id' => 'ignored' ), 'message' => array( 'text' => 'private DM' ) ), $story, $flyer ),
		);
		$entry['messaging'][2]['message']['text'] = 'unneeded caption';
		$snapshot = array( 'webhook_trigger' => array( 'payload' => array( 'object' => 'instagram', 'entry' => array( $entry ) ) ) );
		$this->assertSame( $snapshot, apply_filters( 'datamachine_engine_snapshot', $snapshot ) );

		$snapshot['flow_config'] = array( 'step' => array(
			'step_type'          => 'system_task',
			'flow_step_settings' => array( 'task_type' => InstagramKeywordDmTask::TASK_TYPE, 'params' => array( 'forward_to_messaging' => true ) ),
		) );
		$reduced = apply_filters( 'datamachine_engine_snapshot', $snapshot )['webhook_trigger']['payload']['entry'][0];
		unset( $story['recipient'], $story['sender']['username'], $story['message']['reply_to']['story']['url'] );
		$this->assertSame( $entry['changes'], $reduced['changes'] );
		$this->assertEquals( array( $story, $flyer ), $reduced['messaging'] );
		$this->assertArrayNotHasKey( 'job_status', $this->run_task( array( 'messaging' => array( $reduced['messaging'][1] ) ), true ) );
	}

	private function run_task( array $entry, bool $forward ): array {
		$task = new class() extends InstagramKeywordDmTask {
			public array $result = array();

			protected function completeJob( int $jobId, array $data ): void {
				$this->result = $data;
			}
		};
		$task->executeTask(
			42,
			array(
				'forward_to_messaging' => $forward,
				'webhook_trigger'      => array(
					'payload' => array(
						'object' => 'instagram',
						'entry'  => array( $entry ),
					),
				),
			)
		);
		return $task->result;
	}
}
