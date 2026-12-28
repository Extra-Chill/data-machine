<?php
/**
 * A flow that reads email says so when it cannot, instead of looking like an empty inbox.
 *
 * @package DataMachine\Tests\Unit\Core\Steps\Fetch
 * @see https://github.com/Extra-Chill/data-machine/issues/4499
 */

namespace DataMachine\Tests\Unit\Core\Steps\Fetch;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Email\ImapMailbox;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;
use WP_UnitTestCase;

require_once dirname( __DIR__, 4 ) . '/fixtures/in-memory-imap.php';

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
		( new EmailAuth() )->save_config( array( 'imap_host' => 'imap.example.test', 'imap_user' => 'me@example.test', 'imap_password' => 'secret' ) );
	}

	public function tear_down(): void {
		ImapMailbox::$client_factory = null;
		datamachine_test_prepare_site();
		self::delete_user( $this->user_id );
		parent::tear_down();
	}

	/** @dataProvider mailboxes */
	public function test_job_tells_an_unreadable_mailbox_from_an_empty_one( string $auth_ref, string $error, array $messages, string $status, string $reason ): void {
		if ( '' === $error ) {
			\InMemoryImap::install()->messages = $messages;
		} else {
			ImapMailbox::$client_factory = static fn() => throw new \Horde_Imap_Client_Exception( $error );
		}
		$flow = $this->run_ability( 'datamachine/create-pipeline', array(
			'pipeline_name' => 'Mail',
			'workflow'      => array( 'steps' => array(
				array( 'step_type' => 'fetch', 'handler_slugs' => array( 'email' ), 'handler_configs' => array( 'email' => array( 'auth_ref' => $auth_ref ) ) ),
			) ),
			'flow_config'   => array( 'flow_name' => 'Mail', 'scheduling_config' => array( 'interval' => 'manual' ) ),
		) );
		$job  = $this->run_ability( 'datamachine/run-flow', array( 'flow_id' => $flow['flow_id'] ) )['job_id'];
		wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job ) );

		$ended = ( new Jobs() )->get_job( $job );
		$this->assertStringStartsWith( $status, $ended['status'], (string) wp_json_encode( $ended ) );
		$this->assertStringContainsString( $reason, (string) wp_json_encode( $ended ) );
	}

	public static function mailboxes(): array {
		$mail = array( 7 => "From: Jo <jo@example.test>\r\nSubject: Invoice 55\r\nMessage-ID: <55@example.test>\r\n\r\nDue Friday.\r\n" );
		return array(
			'new mail'                    => array( 'email_imap:default', '', $mail, 'completed', 'completed' ),
			'nothing new'                 => array( 'email_imap:default', '', array(), 'completed_no_items', 'completed_no_items' ),
			'server down, tried again'    => array( 'email_imap:default', 'Connection refused', array(), 'pending', 'next_retry_at' ),
			'wrong password'              => array( 'email_imap:default', 'Authentication failed.', array(), 'failed', 'IMAP connection failed: Authentication failed.' ),
			'mailbox not available'       => array( 'email_imap:someone-else', '', $mail, 'failed', 'auth_ref_resolution_failed' ),
		);
	}

	private function run_ability( string $name, array $input ): array {
		$result = wp_get_ability( $name )->execute( $input );
		$this->assertNotWPError( $result );
		return $result;
	}
}
