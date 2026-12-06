<?php
/**
 * Regression coverage for #4313: AIStep must never send a provider request
 * without user content.
 *
 * @package DataMachine\Tests\Unit\Core\Steps\AI
 */

namespace DataMachine\Tests\Unit\Core\Steps\AI;

use DataMachine\Abilities\Engine\ExecuteStepAbility;
use DataMachine\Abilities\Engine\RunFlowAbility;
use DataMachine\Abilities\HandlerAbilities;
use DataMachine\Core\DataPacket;
use DataMachine\Core\DataPacketStore;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\PluginSettings;
use DataMachine\Core\Steps\FlowStepConfigFactory;
use DataMachine\Engine\AI\Tools\ToolManager;
use DataMachine\Tests\Unit\Support\WpAiClientTestDouble;
use WP_UnitTestCase;

require_once dirname( __DIR__, 4 ) . '/Unit/Support/WpAiClientTestDoubles.php';

class AIStepEmptyPromptGuardTest extends WP_UnitTestCase {

	private $handler_filter;
	private $tools_filter;
	private $log_capture;
	private array $captured_ai_requests = array();
	private array $captured_logs        = array();
	private array $original_settings    = array();
	private int $agent_id               = 0;

	public function set_up(): void {
		parent::set_up();

		datamachine_register_capabilities();

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$this->agent_id = ( new Agents() )->create_if_missing( 'empty-prompt-guard-agent', 'Empty Prompt Guard Agent', $user_id );

		$this->original_settings = get_option( 'datamachine_settings', array() );
		update_option(
			'datamachine_settings',
			array_merge(
				$this->original_settings,
				array(
					'mode_models' => array(
						'pipeline' => array(
							'provider' => 'fake_provider',
							'model'    => 'fake-model',
						),
					),
				)
			)
		);
		PluginSettings::clearCache();

		$this->captured_ai_requests = array();
		$this->captured_logs        = array();

		$this->handler_filter = function ( array $handlers, ?string $step_type = null ): array {
			if ( null === $step_type || 'fetch' === $step_type ) {
				$handlers['guard_fetch'] = array(
					'label' => 'Guard Fetch',
					'type'  => 'fetch',
					'class' => EmptyPromptGuardFetchHandler::class,
				);
			}
			if ( null === $step_type || 'publish' === $step_type ) {
				$handlers['guard_publish'] = array(
					'label' => 'Guard Publish',
					'type'  => 'publish',
					'class' => EmptyPromptGuardPublishHandler::class,
				);
			}
			return $handlers;
		};
		add_filter( 'datamachine_handlers', $this->handler_filter, 10, 2 );

		$this->tools_filter = function ( array $tools ): array {
			$tools['__handler_tools_guard_publish'] = array(
				'_handler_callable' => static function ( string $slug, array $config ): array {
					return array(
						'guard_publish_tool' => array(
							'description'    => 'Publish synthetic content for the empty prompt guard test.',
							'class'          => EmptyPromptGuardPublishTool::class,
							'method'         => 'handle',
							'handler'        => $slug,
							'handler_config' => $config,
							'parameters'     => array(
								'title' => array(
									'type'     => 'string',
									'required' => true,
								),
							),
						),
					);
				},
				'handler'           => 'guard_publish',
				'modes'             => array( 'pipeline' ),
				'access_level'      => 'admin',
			);
			return $tools;
		};
		add_filter( 'datamachine_tools', $this->tools_filter );

		WpAiClientTestDouble::reset();
		WpAiClientTestDouble::set_response_callback(
			function ( array $request, string $provider ): array {
				$this->captured_ai_requests[] = array(
					'provider' => $provider,
					'request'  => $request,
				);

				return array(
					'success' => true,
					'data'    => array(
						'content'    => '',
						'tool_calls' => array(
							array(
								'name'       => 'guard_publish_tool',
								'parameters' => array( 'title' => 'Guarded' ),
							),
						),
						'usage'      => array(
							'prompt_tokens'     => 1,
							'completion_tokens' => 1,
							'total_tokens'      => 2,
						),
					),
				);
			}
		);

		$this->log_capture = function ( string $level, string $message, array $context = array() ): void {
			$this->captured_logs[] = array(
				'level'   => $level,
				'message' => $message,
				'context' => $context,
			);
		};
		add_action( 'datamachine_log', $this->log_capture, 10, 3 );

		HandlerAbilities::clearCache();
		ToolManager::clearCache();
	}

	public function tear_down(): void {
		remove_filter( 'datamachine_handlers', $this->handler_filter, 10 );
		remove_filter( 'datamachine_tools', $this->tools_filter, 10 );
		remove_action( 'datamachine_log', $this->log_capture, 10 );
		WpAiClientTestDouble::reset();

		update_option( 'datamachine_settings', $this->original_settings );
		PluginSettings::clearCache();
		HandlerAbilities::clearCache();
		ToolManager::clearCache();
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_empty_packets_and_empty_user_message_fail_without_calling_provider(): void {
		list( $job_id ) = $this->startJob( false );

		( new ExecuteStepAbility() )->execute(
			array(
				'job_id'       => $job_id,
				'flow_step_id' => 'guard_ai',
			)
		);

		$this->assertCount( 0, $this->captured_ai_requests, 'Provider must not be called without prompt content.' );
		$this->assertJobFailedWith( $job_id, 'ai_prompt_input_missing' );

		$log = $this->findErrorLog();
		$this->assertNotNull( $log, 'Expected an error log for the missing prompt input.' );
		$this->assertSame( $job_id, $log['context']['job_id'] ?? null );
		$this->assertSame( 'guard_ai', $log['context']['flow_step_id'] ?? null );
	}

	public function test_unhydratable_packet_ref_fails_with_hydration_reason(): void {
		list( $job_id, $pipeline_id, $flow_id ) = $this->startJob( true );
		$executor                               = new ExecuteStepAbility();

		$fetch_result = $executor->execute(
			array(
				'job_id'       => $job_id,
				'flow_step_id' => 'guard_fetch',
			)
		);
		$this->assertTrue( $fetch_result['success'] ?? false );

		// Simulate the storage migration: packet refs remain, packet files vanish.
		$deleted_hashes = $this->deletePacketFiles( $job_id, $pipeline_id, $flow_id );
		$this->assertNotEmpty( $deleted_hashes, 'Fetch step should have stored packet refs.' );

		$executor->execute(
			array(
				'job_id'       => $job_id,
				'flow_step_id' => 'guard_ai',
			)
		);

		$this->assertCount( 0, $this->captured_ai_requests, 'Provider must not be called when packets fail to hydrate.' );
		$this->assertJobFailedWith( $job_id, 'missing_source_content' );

		$log = $this->findErrorLog();
		$this->assertNotNull( $log );
		$this->assertSame( 'missing_source_content', $log['context']['reason'] ?? null );
		$this->assertSame( $job_id, $log['context']['job_id'] ?? null );
		$this->assertSame( 'guard_ai', $log['context']['flow_step_id'] ?? null );
		foreach ( $deleted_hashes as $hash ) {
			$this->assertContains( $hash, $log['context']['unhydrated_content_hashes'] ?? array() );
		}

		$engine = datamachine_get_engine_data( $job_id );
		$this->assertContains( 'hydration_failed', array_keys( array_filter( $engine['run_metrics']['counts'] ?? array() ) ) );
	}

	public function test_hydrated_packets_still_invoke_conversation_runner(): void {
		list( $job_id ) = $this->startJob( true );
		$executor       = new ExecuteStepAbility();

		$executor->execute(
			array(
				'job_id'       => $job_id,
				'flow_step_id' => 'guard_fetch',
			)
		);
		$ai_result = $executor->execute(
			array(
				'job_id'       => $job_id,
				'flow_step_id' => 'guard_ai',
			)
		);

		$this->assertTrue( $ai_result['success'] ?? false );
		$this->assertCount( 1, $this->captured_ai_requests, 'Provider should be called once when packets hydrate.' );
		$this->assertStringContainsString(
			'Guard fetched body.',
			wp_json_encode( $this->captured_ai_requests[0]['request']['messages'] ?? array() )
		);
		$this->assertNull( $this->findErrorLog() );
	}

	/**
	 * Create pipeline/flow and start a job.
	 *
	 * @param bool $with_fetch Whether the flow starts with a fetch step.
	 * @return array{0:int,1:int,2:int} Job, pipeline and flow IDs.
	 */
	private function startJob( bool $with_fetch ): array {
		$pipeline_id = ( new Pipelines() )->create_pipeline(
			array(
				'pipeline_name'   => 'Empty Prompt Guard Pipeline',
				'pipeline_config' => array(),
				'user_id'         => get_current_user_id(),
				'agent_id'        => $this->agent_id,
			)
		);
		$this->assertIsInt( $pipeline_id );

		$flow_id = ( new Flows() )->create_flow(
			array(
				'pipeline_id'       => $pipeline_id,
				'flow_name'         => 'Empty Prompt Guard Flow',
				'flow_config'       => array(),
				'scheduling_config' => array( 'enabled' => true ),
				'user_id'           => get_current_user_id(),
				'agent_id'          => $this->agent_id,
			)
		);
		$this->assertIsInt( $flow_id );

		$order       = 0;
		$flow_config = array();
		if ( $with_fetch ) {
			$flow_config['guard_fetch'] = FlowStepConfigFactory::build(
				array(
					'flow_step_id'     => 'guard_fetch',
					'pipeline_step_id' => 'pipeline_guard_fetch',
					'step_type'        => 'fetch',
					'execution_order'  => $order++,
					'pipeline_id'      => $pipeline_id,
					'flow_id'          => $flow_id,
					'handler_slugs'    => array( 'guard_fetch' ),
					'handler_configs'  => array( 'guard_fetch' => array( 'source' => 'guard' ) ),
					'queue_mode'       => 'static',
				)
			);
		}
		// Empty flow user_message: static queue mode with no prompt queue.
		$flow_config['guard_ai']      = FlowStepConfigFactory::build(
			array(
				'flow_step_id'     => 'guard_ai',
				'pipeline_step_id' => 'pipeline_guard_ai',
				'step_type'        => 'ai',
				'execution_order'  => $order++,
				'pipeline_id'      => $pipeline_id,
				'flow_id'          => $flow_id,
				'queue_mode'       => 'static',
			)
		);
		$flow_config['guard_publish'] = FlowStepConfigFactory::build(
			array(
				'flow_step_id'     => 'guard_publish',
				'pipeline_step_id' => 'pipeline_guard_publish',
				'step_type'        => 'publish',
				'execution_order'  => $order++,
				'pipeline_id'      => $pipeline_id,
				'flow_id'          => $flow_id,
				'handler_slugs'    => array( 'guard_publish' ),
				'handler_configs'  => array( 'guard_publish' => array( 'destination' => 'guard' ) ),
			)
		);

		$this->assertTrue(
			( new Pipelines() )->update_pipeline(
				$pipeline_id,
				array(
					'pipeline_config' => array(
						'pipeline_guard_ai' => array( 'system_prompt' => 'Use the adjacent publish handler tool exactly once.' ),
					),
				)
			)
		);
		$this->assertTrue( ( new Flows() )->update_flow( $flow_id, array( 'flow_config' => $flow_config ) ) );

		$run_result = ( new RunFlowAbility() )->execute( array( 'flow_id' => $flow_id ) );
		$this->assertTrue( $run_result['success'] ?? false, wp_json_encode( $run_result ) );

		return array( (int) $run_result['job_id'], $pipeline_id, $flow_id );
	}

	/**
	 * Delete the content-addressed packet files referenced by a job's data.json.
	 *
	 * @return array<int,string> Deleted content hashes.
	 */
	private function deletePacketFiles( int $job_id, int $pipeline_id, int $flow_id ): array {
		$directory_manager = new DirectoryManager();
		$data_file         = $directory_manager->get_job_directory( $pipeline_id, $flow_id, $job_id ) . '/data.json';
		$this->assertFileExists( $data_file );

		$refs   = json_decode( (string) file_get_contents( $data_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$hashes = array();
		foreach ( is_array( $refs ) ? $refs : array() as $ref ) {
			if ( ! is_array( $ref ) || ! DataPacketStore::is_ref( $ref ) ) {
				continue;
			}
			$hash = (string) $ref['content_hash'];
			$path = $directory_manager->get_data_packet_store_directory( DataPacketStore::SCHEMA_VERSION, $hash ) . '/' . $hash . '.json';
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
			$hashes[] = $hash;
		}

		return $hashes;
	}

	private function assertJobFailedWith( int $job_id, string $reason ): void {
		$job    = ( new Jobs() )->get_job( $job_id );
		$status = (string) ( $job['status'] ?? '' );
		// The reason lives in status_reason on schemas that split it out of
		// the compound status string; accept either storage shape.
		$status_reason = (string) ( $job['status_reason'] ?? '' );
		$recorded      = trim( $status . ' ' . $status_reason );
		$this->assertStringStartsWith( 'failed', $status );
		$this->assertStringContainsString( $reason, $recorded );
		$this->assertStringNotContainsString( 'ai_processing_failed', $recorded );
	}

	private function findErrorLog(): ?array {
		foreach ( $this->captured_logs as $log ) {
			if ( 'error' === $log['level'] && str_starts_with( $log['message'], 'AIStep: AI step has no prompt content' ) ) {
				return $log;
			}
		}
		return null;
	}
}

/**
 * Fake fetch handler returning one packet.
 */
class EmptyPromptGuardFetchHandler {
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
	public function get_fetch_data( $pipeline_id, array $handler_settings, string $job_id ): array {
		unset( $pipeline_id, $handler_settings );
		return array(
			new DataPacket(
				array(
					'title' => 'Guard Fetch Source',
					'body'  => 'Guard fetched body.',
				),
				array(
					'source_type'     => 'guard_fetch',
					'item_identifier' => 'guard-item-' . $job_id,
				),
				'fetch'
			),
		);
	}
}

/**
 * Fake publish handler metadata target.
 */
class EmptyPromptGuardPublishHandler {
}

/**
 * Fake publish tool.
 */
class EmptyPromptGuardPublishTool {
	public function handle( array $parameters, array $tool_def ): array {
		unset( $tool_def );
		return array(
			'success' => true,
			'data'    => array( 'title' => $parameters['title'] ?? '' ),
		);
	}
}
