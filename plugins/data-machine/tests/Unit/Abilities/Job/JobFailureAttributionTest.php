<?php
/**
 * Failure attribution for jobs ended by recovery or the worker deadline.
 *
 * @package DataMachine\Tests\Unit\Abilities\Job
 */

namespace DataMachine\Tests\Unit\Abilities\Job;

use DataMachine\Abilities\Job\RecoverStuckJobsAbility;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Jobs\InFlightStep;
use DataMachine\Core\Jobs\JobFailureRecord;
use DataMachine\Core\JobStatus;
use DataMachine\Core\RunMetrics;
use WP_UnitTestCase;

class JobFailureAttributionTest extends WP_UnitTestCase {

	private Jobs $jobs;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_site();
		$this->jobs = new Jobs();
		InFlightStep::reset();
	}

	public function tear_down(): void {
		InFlightStep::reset();
		parent::tear_down();
	}

	public function test_timeout_pass_records_reasoned_failure_and_terminalizes_system_children(): void {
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
		$this->assertSame( 1, $result['jobs'][0]['system_children_terminalized'] );

		$parent = $this->jobs->get_job( $parent_id );
		$this->assertSame( JobStatus::FAILED, $parent['status'] );
		$this->assertSame( JobFailureRecord::REASON_PROCESSING_TIMEOUT, $parent['status_reason'] );

		$engine = $parent['engine_data'];
		$this->assertNotEmpty( $engine['error'] );
		$this->assertSame( JobFailureRecord::REASON_PROCESSING_TIMEOUT, $engine['error_reason'] );
		$this->assertSame( 'job_reaper', $engine['error_detail']['failure_source'] );
		$this->assertSame( 'job_reaper', $engine['error_detail']['recovery_trigger'] );
		$this->assertSame( 2, $engine['error_detail']['timeout_hours'] );
		$this->assertSame( $action_id, $engine['error_detail']['scheduler_action']['action_id'] );
		$this->assertSame( 'failed', $engine['error_detail']['scheduler_action']['status'] );

		$run_result = RunMetrics::fromJob( $parent )['run_result'];
		$this->assertNotEmpty( $run_result['error'] );
		$this->assertSame( JobFailureRecord::REASON_PROCESSING_TIMEOUT, $run_result['error']['code'] );
		$this->assertSame( $engine['error'], $run_result['error']['message'] );

		$child = $this->jobs->get_job( $child_id );
		$this->assertSame( JobStatus::FAILED, $child['status'] );
		$this->assertSame( JobFailureRecord::REASON_PROCESSING_TIMEOUT, $child['status_reason'] );
		$this->assertSame( $parent_id, $child['engine_data']['error_detail']['parent_job_id'] );
	}

	public function test_timeout_dry_run_previews_reasoned_status_without_mutation(): void {
		$parent_id = $this->createProcessingJob( 'Dry run timeout' );
		$this->createProcessingJob( 'Dry run child', $parent_id, 'pipeline_system_task' );
		$this->backdate( $parent_id, 3 );

		$result = ( new RecoverStuckJobsAbility() )->execute(
			array(
				'job_id'        => $parent_id,
				'timeout_hours' => 2,
				'dry_run'       => true,
			)
		);

		$this->assertSame( 'would_timeout', $result['jobs'][0]['status'] );
		$this->assertSame( 'failed - processing_timeout', $result['jobs'][0]['target_status'] );
		$this->assertSame( 1, $result['jobs'][0]['system_children_to_terminate'] );
		$this->assertSame( JobStatus::PROCESSING, $this->jobs->get_job( $parent_id )['status'] );
	}

	public function test_worker_deadline_fails_in_flight_job_and_system_children(): void {
		$parent_id = $this->createProcessingJob( 'Deadline parent' );
		$child_id  = $this->createProcessingJob( 'Deadline child', $parent_id, 'pipeline_system_task' );

		InFlightStep::beginAction( 86619835 );
		InFlightStep::begin( $parent_id, 'step_venue_expansion' );

		$outcomes = InFlightStep::recordDeadlineFailure( 300 );

		$this->assertCount( 1, $outcomes );
		$this->assertTrue( $outcomes[0]['failed'] );
		$this->assertSame( 1, $outcomes[0]['children_failed'] );

		$parent = $this->jobs->get_job( $parent_id );
		$this->assertSame( JobStatus::FAILED, $parent['status'] );
		$this->assertSame( JobFailureRecord::REASON_WORKER_DEADLINE, $parent['status_reason'] );
		$this->assertSame( 300, $parent['engine_data']['error_detail']['deadline_seconds'] );
		$this->assertSame( 86619835, $parent['engine_data']['error_detail']['scheduler_action_id'] );
		$this->assertSame( 'step_venue_expansion', $parent['engine_data']['error_detail']['flow_step_id'] );
		$this->assertStringContainsString( '300 second', $parent['engine_data']['error'] );
		$this->assertSame( JobFailureRecord::REASON_WORKER_DEADLINE, RunMetrics::fromJob( $parent )['run_result']['error']['code'] );

		$child = $this->jobs->get_job( $child_id );
		$this->assertSame( JobStatus::FAILED, $child['status'] );
		$this->assertSame( JobFailureRecord::REASON_WORKER_DEADLINE, $child['status_reason'] );

		// Attribution runs once per process.
		$this->assertSame( array(), InFlightStep::recordDeadlineFailure( 300 ) );
	}

	public function test_worker_deadline_without_in_flight_step_records_nothing(): void {
		$job_id = $this->createProcessingJob( 'Idle worker' );
		InFlightStep::begin( $job_id, 'step_1' );
		InFlightStep::end( $job_id );

		$this->assertSame( array(), InFlightStep::recordDeadlineFailure( 300 ) );
		$this->assertSame( JobStatus::PROCESSING, $this->jobs->get_job( $job_id )['status'] );
	}

	public function test_worker_deadline_keeps_outcome_of_job_that_already_finished(): void {
		$job_id = $this->createProcessingJob( 'Finished before deadline' );
		InFlightStep::begin( $job_id, 'step_1' );
		$this->assertTrue( $this->jobs->complete_job( $job_id, JobStatus::COMPLETED ) );

		$outcomes = InFlightStep::recordDeadlineFailure( 300 );

		$this->assertFalse( $outcomes[0]['failed'] );
		$job = $this->jobs->get_job( $job_id );
		$this->assertSame( JobStatus::COMPLETED, $job['status'] );
		$this->assertArrayNotHasKey( 'error_detail', $job['engine_data'] );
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
		$wpdb->update(
			$wpdb->prefix . 'datamachine_jobs',
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS ) ),
			array( 'job_id' => $job_id ),
			array( '%s' ),
			array( '%d' )
		);
	}
}
