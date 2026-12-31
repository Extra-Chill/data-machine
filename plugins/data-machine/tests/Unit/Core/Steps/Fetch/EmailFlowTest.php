<?php
/**
 * A flow that reads email says so when it cannot, instead of looking like an empty inbox.
 *
 * @package DataMachine\Tests\Unit\Core\Steps\Fetch
 * @see https://github.com/Extra-Chill/data-machine/issues/4499
 */

namespace DataMachine\Tests\Unit\Core\Steps\Fetch;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Steps\Fetch\Handlers\Email\Email;
use WP_UnitTestCase;

class EmailFlowTest extends WP_UnitTestCase {

	private int $user_id;

	public function set_up(): void {
		parent::set_up();
		// Jobs commit their own transactions, which would end the test's, so run as a site does.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		self::commit_transaction();
		$GLOBALS['wpdb']->query( 'SET autocommit = 1' );
		datamachine_test_prepare_site();
		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user_id );
	}

	public function tear_down(): void {
		datamachine_test_prepare_site();
		self::delete_user( $this->user_id );
		parent::tear_down();
	}

	public function test_job_fails_when_its_mailbox_cannot_be_used(): void {
		$flow = $this->run_ability( 'datamachine/create-pipeline', array(
			'pipeline_name' => 'Mail',
			'workflow'      => array( 'steps' => array(
				array( 'step_type' => 'fetch', 'handler_slugs' => array( 'email' ), 'handler_configs' => array( 'email' => array( 'auth_ref' => 'email_imap:someone-else' ) ) ),
			) ),
			'flow_config'   => array( 'flow_name' => 'Mail', 'scheduling_config' => array( 'interval' => 'manual' ) ),
		) );
		$job  = $this->run_ability( 'datamachine/run-flow', array( 'flow_id' => $flow['flow_id'] ) )['job_id'];
		wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job ) );

		$ended = ( new Jobs() )->get_job( $job );
		$this->assertStringStartsWith( 'failed', $ended['status'], (string) wp_json_encode( $ended ) );
		$this->assertStringContainsString( 'auth_ref_resolution_failed', (string) wp_json_encode( $ended ) );
	}

	public function test_email_source_reports_why_it_could_not_read(): void {
		$this->assertWPError( ( new Email() )->get_fetch_data( 'direct', array( 'auth_ref' => 'email_imap:someone-else' ) ) );
	}

	private function run_ability( string $name, array $input ): array {
		$result = wp_get_ability( $name )->execute( $input );
		$this->assertNotWPError( $result );
		return $result;
	}
}
