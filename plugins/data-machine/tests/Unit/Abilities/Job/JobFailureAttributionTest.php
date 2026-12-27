<?php
/**
 * Failure attribution for jobs ended by stuck-job recovery.
 *
 * @package DataMachine\Tests\Unit\Abilities\Job
 */

namespace DataMachine\Tests\Unit\Abilities\Job;

use DataMachine\Abilities\Job\RecoverStuckJobsAbility;
use DataMachine\Core\ChildJobRecoveryPolicy;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\JobStatus;
use DataMachine\Core\RunMetrics;
use WP_UnitTestCase;

class JobFailureAttributionTest extends WP_UnitTestCase {

	private Jobs $jobs;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_site();
		$this->jobs = new Jobs();
	}

	public function test_timeout_pass_records_failure_cause_and_terminalizes_children(): void {
		global $wpdb;
		$parent_id = $this->createProcessingJob( 'Venue expansion city' );
		$child_id  = $this->createProcessingJob( 'Interrupted system task', $parent_id, 'pipeline_system_task' );
		$this->backdate( $parent_id, 3 );

		$action_id = (int) as_schedule_single_action(
			time() - 3 * HOUR_IN_SECONDS,
			'datamachine_execute_step',
			array(
				'job_id'       => $parent_id,
				'flow_step_id' => 'step_1',
			),
			'data-machine'
		);
		$this->assertGreaterThan( 0, $action_id );
		$wpdb->update( $wpdb->prefix . 'actionscheduler_actions', array( 'status' => 'failed' ), array( 'action_id' => $action_id ), array( '%s' ), array( '%d' ) );

		$result = ( new RecoverStuckJobsAbility() )->execute(
			array(
				'job_id'           => $parent_id,
				'timeout_hours'    => 2,
				'recovery_trigger' => 'job_reaper',
			)
		);

		$this->assertSame( 1, $result['timed_out'] );
		$this->assertSame( 1, $result['jobs'][0]['children_terminalized'] );

		$parent = $this->jobs->get_job( $parent_id );
		$this->assertSame( JobStatus::FAILED, $parent['status'] );
		$this->assertSame( RecoverStuckJobsAbility::JOB_TIMEOUT_REASON, $parent['status_reason'] );

		$engine = $parent['engine_data'];
		$this->assertNotEmpty( $engine['error'] );
		$this->assertSame( RecoverStuckJobsAbility::JOB_TIMEOUT_REASON, $engine['error_reason'] );
		$this->assertSame( 'job_reaper', $engine['error_detail']['failure_source'] );
		$this->assertSame( 'job_reaper', $engine['error_detail']['recovery_trigger'] );
		$this->assertSame( 2, $engine['error_detail']['timeout_hours'] );
		$this->assertSame( $action_id, $engine['error_detail']['scheduler_action']['action_id'] );
		$this->assertSame( 'failed', $engine['error_detail']['scheduler_action']['status'] );

		$run_result = RunMetrics::fromJob( $parent )['run_result'];
		$this->assertNotEmpty( $run_result['error'] );
		$this->assertSame( RecoverStuckJobsAbility::JOB_TIMEOUT_REASON, $run_result['error']['code'] );
		$this->assertSame( $engine['error'], $run_result['error']['message'] );

		$child = $this->jobs->get_job( $child_id );
		$this->assertSame( JobStatus::FAILED, $child['status'] );
		$this->assertSame( ChildJobRecoveryPolicy::PARENT_TIMED_OUT_REASON, $child['status_reason'] );
	}

	public function test_timeout_dry_run_previews_reasoned_status_without_mutation(): void {
		$parent_id = $this->createProcessingJob( 'Dry run timeout' );
		$child_id  = $this->createProcessingJob( 'Dry run child', $parent_id, 'pipeline_system_task' );
		$this->backdate( $parent_id, 3 );
		$parent_before = $this->jobs->get_job( $parent_id );
		$child_before  = $this->jobs->get_job( $child_id );
		$this->assertSame( JobStatus::PROCESSING, $parent_before['status'] ?? null );
		$this->assertSame( JobStatus::PROCESSING, $child_before['status'] ?? null );

		$result = ( new RecoverStuckJobsAbility() )->execute(
			array(
				'job_id'        => $parent_id,
				'timeout_hours' => 2,
				'dry_run'       => true,
			)
		);

		$this->assertSame( 1, $result['timed_out'] );
		$this->assertSame( 0, $result['mutations'] );
		$this->assertSame( $parent_id, $result['jobs'][0]['job_id'] );
		$this->assertSame( 'would_timeout', $result['jobs'][0]['status'] );
		$this->assertSame( 'failed - job_timeout', $result['jobs'][0]['target_status'] );
		$this->assertSame( 1, $result['jobs'][0]['children_to_fail'] );
		$this->assertSame( $parent_before, $this->jobs->get_job( $parent_id ) );
		$this->assertSame( $child_before, $this->jobs->get_job( $child_id ) );
	}

	private function createProcessingJob( string $label, int $parent_job_id = 0, string $source = 'pipeline' ): int {
		$args = array(
			'pipeline_id' => 1,
			'flow_id'     => 1,
			'source'      => $source,
			'label'       => $label,
		);
		if ( $parent_job_id > 0 ) {
			$args['parent_job_id'] = $parent_job_id;
		}
		$job_id = (int) $this->jobs->create_job( $args );
		$this->assertGreaterThan( 0, $job_id );
		$this->assertTrue( $this->jobs->start_job( $job_id ) );
		return $job_id;
	}

	private function backdate( int $job_id, int $hours ): void {
		global $wpdb;
		$updated = $wpdb->update(
			$wpdb->prefix . 'datamachine_jobs',
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS ) ),
			array( 'job_id' => $job_id ),
			array( '%s' ),
			array( '%d' )
		);
		$this->assertSame( 1, $updated, $wpdb->last_error );
	}
}
