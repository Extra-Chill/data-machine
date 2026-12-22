<?php
/**
 * Shared Instagram callback task routing tests.
 *
 * @package DataMachineSocials\Tests\Unit
 */

namespace DataMachineSocials\Tests\Unit\KeywordDm;

use DataMachine\Core\JobStatus;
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
