<?php
/**
 * System task, provider, tool, auth, and bundle ability REST-runner tests.
 *
 * Covers the ability routes the admin consumes after the datamachine/v1
 * system, providers, tools, auth, and agent-bundles wrapper routes were
 * deleted for #3456.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use WP_REST_Request;
use WP_UnitTestCase;

class SystemProvidersToolsAbilityRestTest extends WP_UnitTestCase {

	private function act_as_admin(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
	}

	private function run_ability( string $slug, array $input = array(), string $method = 'POST' ): array {
		$request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/datamachine/' . $slug . '/run' );
		if ( 'GET' === $method ) {
			if ( $input ) {
				$request->set_query_params( array( 'input' => $input ) );
			}
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( array( 'input' => (object) $input ) ) );
		}

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), 'Ability run failed: ' . wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	public function test_system_task_list_and_prompt_round_trip(): void {
		$this->act_as_admin();

		$tasks = $this->run_ability( 'list-system-tasks', array(), 'GET' );
		$this->assertTrue( $tasks['success'] );
		$this->assertIsArray( $tasks['tasks'] );
		foreach ( $tasks['tasks'] as $task ) {
			$this->assertArrayHasKey( 'last_run_at', $task );
			$this->assertArrayHasKey( 'last_status', $task );
			$this->assertArrayHasKey( 'run_count', $task );
		}

		$prompts = $this->run_ability( 'list-system-task-prompts', array(), 'GET' );
		$this->assertTrue( $prompts['success'] );
		$this->assertIsArray( $prompts['prompts'] );

		if ( empty( $prompts['prompts'] ) ) {
			return;
		}

		$prompt = $prompts['prompts'][0];
		$saved  = $this->run_ability(
			'set-system-task-prompt',
			array(
				'task_type'  => $prompt['task_type'],
				'prompt_key' => $prompt['prompt_key'],
				'prompt'     => 'Override prompt text.',
			)
		);
		$this->assertSame( 'Override prompt text.', $saved['override'] );

		$reset = $this->run_ability(
			'reset-system-task-prompt',
			array(
				'task_type'  => $prompt['task_type'],
				'prompt_key' => $prompt['prompt_key'],
			)
		);
		$this->assertSame( $prompt['default'], $reset['default'] );
	}

	public function test_set_system_task_prompt_rejects_unknown_task(): void {
		$this->act_as_admin();

		$request = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/datamachine/set-system-task-prompt/run' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'input' => array(
						'task_type'  => 'not_a_task',
						'prompt_key' => 'nope',
						'prompt'     => 'x',
					),
				)
			)
		);

		$this->assertSame( 404, rest_do_request( $request )->get_status() );
	}

	public function test_providers_and_tools_are_rest_visible(): void {
		$this->act_as_admin();

		$providers = $this->run_ability( 'get-ai-providers', array(), 'GET' );
		$this->assertTrue( $providers['success'] );
		$this->assertArrayHasKey( 'providers', $providers );
		$this->assertArrayHasKey( 'defaults', $providers );
		$this->assertArrayHasKey( 'modes', $providers );
		$this->assertArrayHasKey( 'mode_models', $providers );

		$tools = $this->run_ability( 'list-tools', array( 'mode' => 'pipeline' ), 'GET' );
		$this->assertTrue( $tools['success'] );
		$this->assertArrayHasKey( 'tools', $tools );
	}

	public function test_auth_provider_list_is_rest_visible(): void {
		$this->act_as_admin();

		$providers = $this->run_ability( 'list-auth-providers', array(), 'GET' );
		$this->assertTrue( $providers['success'] );
		$this->assertIsArray( $providers['providers'] );
	}

	public function test_agent_bundle_list_runs_with_get_and_no_input(): void {
		$this->act_as_admin();

		$request  = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/datamachine/list-agent-bundles/run' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), 'Bundle list failed: ' . wp_json_encode( $response->get_data() ) );
	}

	public function test_retired_wrapper_routes_are_gone(): void {
		$routes = rest_get_server()->get_routes();

		foreach ( array( '/datamachine/v1/providers', '/datamachine/v1/tools', '/datamachine/v1/system/tasks', '/datamachine/v1/auth/providers', '/datamachine/v1/agent-bundles' ) as $route ) {
			$this->assertArrayNotHasKey( $route, $routes, "{$route} should be retired" );
		}
	}
}
