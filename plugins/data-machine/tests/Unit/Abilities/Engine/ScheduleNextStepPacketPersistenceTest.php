<?php
/**
 * Packet persistence failures fail the job with their own reason (#4272).
 *
 * @package DataMachine\Tests\Unit\Abilities\Engine
 */

namespace DataMachine\Tests\Unit\Abilities\Engine;

use DataMachine\Abilities\Engine\ScheduleNextStepAbility;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FileStorage;
use DataMachine\Core\JobStatus;
use WP_UnitTestCase;

class ScheduleNextStepPacketPersistenceTest extends WP_UnitTestCase {

	private Jobs $jobs_db;
	private int $pipeline_id;
	private int $flow_id;
	private string $blocker = '';

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->jobs_db = new Jobs();

		$pipeline          = wp_get_ability( 'datamachine/create-pipeline' )->execute( array( 'pipeline_name' => 'Packet Persistence Pipeline' ) );
		$this->pipeline_id = (int) $pipeline['pipeline_id'];
		$flow              = wp_get_ability( 'datamachine/create-flow' )->execute(
			array(
				'pipeline_id' => $this->pipeline_id,
				'flow_name'   => 'Packet Persistence Flow',
			)
		);
		$this->flow_id     = (int) $flow['flow_id'];
	}

	public function tear_down(): void {
		if ( '' !== $this->blocker && is_file( $this->blocker ) ) {
			wp_delete_file( $this->blocker );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'datamachine_execute_step' );
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_file_storage_write_failure_reports_path_and_error(): void {
		$job_id   = $this->createRunningJob();
		$job_path = $this->blockJobDirectory( $job_id );

		$storage = new FileStorage();
		$result  = $storage->store_data_packet( array( $this->packet() ), $job_id, datamachine_get_file_context( $this->flow_id ) );

		$this->assertFalse( $result );
		$error = $storage->get_last_error();
		$this->assertIsArray( $error );
		$this->assertSame( $job_path . '/data.json', $error['path'] );
		$this->assertNotSame( '', $error['error'] );
	}

	public function test_persistence_failure_fails_job_with_explicit_reason_before_next_step(): void {
		$job_id   = $this->createRunningJob();
		$job_path = $this->blockJobDirectory( $job_id );

		$result = ( new ScheduleNextStepAbility( false ) )->execute(
			array(
				'job_id'       => $job_id,
				'flow_step_id' => 'upsert-step',
				'data_packets' => array( $this->packet() ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( ScheduleNextStepAbility::PACKET_PERSISTENCE_FAILED, $result->get_error_code() );
		$this->assertStringContainsString( $job_path . '/data.json', $result->get_error_message() );
		$this->assertSame( $job_path . '/data.json', $result->get_error_data()['path'] );
		$this->assertFalse( $result->get_error_data()['retryable'] );

		$job = $this->jobs_db->get_job( $job_id );
		$this->assertSame( JobStatus::FAILED, JobStatus::fromString( (string) $job['status'] )->getBaseStatus() );
		$engine = datamachine_get_engine_data( $job_id );
		$this->assertSame( 'packet_persistence_failed', $engine['job_status_reason'] ?? '' );
		$this->assertStringNotContainsString( 'required_handler_tool_not_called', (string) ( $engine['job_status_reason'] ?? '' ) );

		$this->assertSame( 'packet_persistence_failed', $engine['error_reason'] ?? '' );
		$this->assertStringContainsString( $job_path . '/data.json', (string) ( $engine['error_message'] ?? '' ) );
		$this->assertSame( $job_path . '/data.json', $engine['error_diagnostics']['path'] ?? '' );
		$this->assertNotSame( '', (string) ( $engine['error_diagnostics']['error'] ?? '' ) );

		$this->assertFalse(
			as_has_scheduled_action(
				'datamachine_execute_step',
				array(
					'job_id'       => $job_id,
					'flow_step_id' => 'upsert-step',
				),
				'data-machine'
			),
			'The next step must not be scheduled with empty input.'
		);
	}

	private function createRunningJob(): int {
		$job_id = $this->jobs_db->create_job(
			array(
				'pipeline_id' => $this->pipeline_id,
				'flow_id'     => $this->flow_id,
				'source'      => 'pipeline',
				'label'       => 'Packet Persistence Flow',
			)
		);
		$this->assertNotFalse( $job_id );
		$job_id = (int) $job_id;
		$this->jobs_db->start_job( $job_id );
		datamachine_set_engine_data(
			$job_id,
			array(
				'job'             => array(
					'job_id'      => $job_id,
					'flow_id'     => $this->flow_id,
					'pipeline_id' => $this->pipeline_id,
				),
				'flow_config'     => array(
					'upsert-step' => array(
						'step_type'       => 'upsert',
						'execution_order' => 1,
						'flow_id'         => $this->flow_id,
						'pipeline_id'     => $this->pipeline_id,
					),
				),
				'pipeline_config' => array(),
			)
		);

		return $job_id;
	}

	/**
	 * Put a regular file where the job directory belongs so data.json cannot be
	 * written regardless of the process user's privileges.
	 */
	private function blockJobDirectory( int $job_id ): string {
		$job_path = ( new DirectoryManager() )->get_job_directory( $this->pipeline_id, $this->flow_id, $job_id );
		wp_mkdir_p( dirname( $job_path ) );
		file_put_contents( $job_path, 'blocker' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->blocker = $job_path;

		return $job_path;
	}

	private function packet(): array {
		return array(
			'type'      => 'fetch',
			'timestamp' => time(),
			'data'      => array(
				'title' => 'Packet persistence',
				'body'  => 'content',
			),
			'metadata'  => array( 'source_type' => 'test' ),
		);
	}
}
