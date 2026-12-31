<?php
/**
 * Conversation titles, from the saved-messages event to the stored title.
 *
 * @package DataMachine\Tests\Unit\Engine\AI\System
 */

namespace DataMachine\Tests\Unit\Engine\AI\System;

use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Events;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use DataMachine\Abilities\Engine\DrainJobAbility;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\PluginSettings;
use DataMachine\Engine\AI\System\Tasks\ConversationTitleTask;
use DataMachine\Engine\AI\TranscriptStore;
use DataMachine\Tests\Unit\Support\WpAiClientTestDouble;
use WP_UnitTestCase;

require_once dirname( __DIR__, 3 ) . '/Support/WpAiClientTestDoubles.php';

final class ConversationTitleTest extends WP_UnitTestCase {

	private const FIRST_MESSAGE = "How do I repot a  fern\nwithout damaging its roots?";
	private const REPLY         = 'Water it the day before, then loosen the root ball gently.';

	/** @var array<int,string> Everything logged during a test, as JSON. */
	private array $logged = array();

	private int $owner_id      = 0;
	private string $session_id = '';

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		// The table store commits its own transactions, which would end the one the
		// suite holds open. Run with autocommit, as a site does; tear_down() cleans up.
		self::commit_transaction();
		$wpdb->query( 'SET autocommit = 1' );
		datamachine_test_prepare_site();
		WpAiClientTestDouble::reset();

		$this->owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->owner_id );
		( new Agents() )->create_if_missing( 'title-writer', 'Title Writer', $this->owner_id );

		add_filter( 'agents_api_enable_default_conversation_store', array( $this, 'useTableStore' ) );
		// No agent is registered at boot, so the store's tables are not installed yet. Its
		// installer checks for them with SHOW TABLES, which does not list temporary tables.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		( new WP_Agent_Table_Conversation_Store() )->maybe_install_schema();
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		add_action( 'datamachine_log', array( $this, 'recordLog' ), 1, 3 );
	}

	public function tear_down(): void {
		if ( '' !== $this->session_id ) {
			TranscriptStore::get()?->delete_session( $this->session_id );
		}
		remove_filter( 'agents_api_enable_default_conversation_store', array( $this, 'useTableStore' ) );
		remove_action( 'datamachine_log', array( $this, 'recordLog' ), 1 );
		WpAiClientTestDouble::reset();
		delete_option( 'datamachine_settings' );
		PluginSettings::clearCache();
		datamachine_test_clear_runtime_rows();
		datamachine_test_reset_scheduler();
		wp_set_current_user( 0 );
		self::delete_user( $this->owner_id );
		parent::tear_down();
	}

	public function useTableStore(): string {
		return 'table';
	}

	public function recordLog( $level, $message, $context = array() ): void {
		$this->logged[] = (string) wp_json_encode( array( $level, $message, $context ) );
	}

	/**
	 * @dataProvider conversations
	 *
	 * @param array $case Overrides for the defaults below.
	 */
	public function test_title_after_reply( array $case ): void {
		$case += array(
			'context'       => 'chat',
			'title'         => '',
			'enabled'       => true,
			'disable_later' => false,
			'model'         => 'Repotting a Fern Safely',
			'renamed_to'    => null,
			'replies'       => 1,
			'jobs'          => 1,
			'model_calls'   => 1,
			'expected'      => 'Repotting a Fern Safely',
		);

		$this->saveSettings( $case['enabled'] );
		$store = TranscriptStore::get();
		$this->assertInstanceOf( WP_Agent_Conversation_Store::class, $store );

		$session_id = $store->create_session(
			WP_Agent_Workspace_Scope::from_parts( 'site', '1' ),
			get_current_user_id(),
			'title-writer',
			array(),
			$case['context']
		);

		$this->session_id = $session_id;
		if ( '' !== $case['title'] ) {
			$this->assertTrue( $store->update_title( $session_id, $case['title'] ) );
		}

		$model_calls = 0;
		WpAiClientTestDouble::set_response_callback(
			static function () use ( &$model_calls, $case, $store, $session_id ): array {
				++$model_calls;
				if ( null !== $case['renamed_to'] ) {
					$store->update_title( $session_id, $case['renamed_to'] );
				}
				return null === $case['model']
					? array(
						'success' => false,
						'error'   => 'Rejected prompt: ' . self::FIRST_MESSAGE,
					)
					: array(
						'success' => true,
						'data'    => array( 'content' => $case['model'] ),
					);
			}
		);

		$this->assertTrue( WP_Agent_Conversation_Events::append( $store, $session_id, array( $this->message( 'user', self::FIRST_MESSAGE ) ) ) );
		$this->assertSame( array(), $this->titleJobs(), 'A user message alone queues nothing.' );

		for ( $reply = 1; $reply <= $case['replies']; $reply++ ) {
			$this->assertTrue( WP_Agent_Conversation_Events::append( $store, $session_id, array( $this->message( 'assistant', self::REPLY ) ) ) );
			$this->assertSame( min( $reply - 1, $case['model_calls'] ), $model_calls, 'Saving a reply never calls the model.' );
			if ( $case['disable_later'] ) {
				$this->saveSettings( false );
			}
			$this->runQueuedJobs();
		}

		$this->assertSame( $case['expected'], (string) ( $store->get_session( $session_id, false )['title'] ?? '' ) );
		$this->assertSame( $case['model_calls'], $model_calls );
		$this->assertCount( $case['jobs'], $this->titleJobs() );

		$records = wp_json_encode( $this->allJobs() ) . implode( "\n", $this->logged );
		$this->assertStringNotContainsString( 'without damaging', $records );
		$this->assertStringNotContainsString( 'root ball', $records );
	}

	/**
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function conversations(): array {
		return array(
			'no title'                        => array( array() ),
			'model output is cleaned'         => array( array( 'model' => "\"Repotting a Fern Safely.\"\nHere is why" ) ),
			'title repeats the first message' => array( array( 'title' => 'How do I repot a fern without damaging its roots?' ) ),
			'title is a shortened opening'    => array( array( 'title' => 'How do I repot a fern wit…' ) ),
			'title chosen by a client'        => array(
				array(
					'title'       => 'Plant care',
					'model_calls' => 0,
					'expected'    => 'Plant care',
				),
			),
			'title changed while model runs'  => array(
				array(
					'renamed_to' => 'My ferns',
					'expected'   => 'My ferns',
				),
			),
			'setting off'                     => array(
				array(
					'enabled'     => false,
					'jobs'        => 0,
					'model_calls' => 0,
					'expected'    => '',
				),
			),
			'setting turned off after queuing' => array(
				array(
					'disable_later' => true,
					'model_calls'   => 0,
					'expected'      => '',
				),
			),
			'model failure, then more replies' => array(
				array(
					'model'    => null,
					'replies'  => 3,
					'expected' => '',
				),
			),
			'second reply'                    => array( array( 'replies' => 2 ) ),
			'pipeline transcript'             => array(
				array(
					'context'     => 'pipeline',
					'jobs'        => 0,
					'model_calls' => 0,
					'expected'    => '',
				),
			),
		);
	}

	private function saveSettings( bool $enabled ): void {
		update_option(
			'datamachine_settings',
			array(
				'default_provider'            => 'openai',
				'default_model'               => 'gpt-test',
				'system_agent_slug'           => 'title-writer',
				'conversation_titles_enabled' => $enabled,
			)
		);
		PluginSettings::clearCache();
	}

	/**
	 * @return array{role:string,content:string}
	 */
	private function message( string $role, string $text ): array {
		return array(
			'role'    => $role,
			'content' => $text,
		);
	}

	private function runQueuedJobs(): void {
		foreach ( $this->titleJobs() as $job ) {
			( new DrainJobAbility() )->execute( array( 'job_id' => (int) $job['job_id'] ) );
		}
	}

	/**
	 * Queued title jobs, without the child job each one runs.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function titleJobs(): array {
		return array_values(
			array_filter(
				$this->allJobs(),
				static fn( array $job ): bool => empty( $job['parent_job_id'] )
					&& str_contains( (string) wp_json_encode( $job['engine_data'] ?? array() ), ConversationTitleTask::TASK_TYPE )
			)
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function allJobs(): array {
		global $wpdb;

		$jobs = new Jobs();
		$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM %i ORDER BY job_id', $wpdb->prefix . 'datamachine_jobs' ) );
		return array_map( static fn( $id ): array => (array) $jobs->get_job( (int) $id ), $ids );
	}
}
