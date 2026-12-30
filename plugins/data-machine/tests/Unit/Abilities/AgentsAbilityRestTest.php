<?php
/**
 * Agents family ability REST-runner tests.
 *
 * Covers the agent CRUD and token abilities the admin consumes
 * after the datamachine/v1 wrapper routes were deleted for #3456.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Auth\AgentTokenRequestScope;
use DataMachine\Core\Database\Agents\AgentTokens;
use WP_REST_Request;
use WP_UnitTestCase;

class AgentsAbilityRestTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		datamachine_register_capabilities();
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
	}

	public function tear_down(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "DELETE FROM {$wpdb->base_prefix}datamachine_agents" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "DELETE FROM {$wpdb->base_prefix}datamachine_agent_access" );

		parent::tear_down();
	}

	private function run_ability( string $slug, array $input = array(), string $method = 'POST' ): array {
		$request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/datamachine/' . $slug . '/run' );
		$this->set_input( $request, $input, $method );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), 'Ability run failed: ' . wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	private function run_ability_status( string $slug, array $input = array(), string $method = 'POST' ): int {
		$request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/datamachine/' . $slug . '/run' );
		$this->set_input( $request, $input, $method );

		return rest_do_request( $request )->get_status();
	}

	/**
	 * Abilities annotated readonly require GET, which carries input as the
	 * `input` query parameter per the core run-controller contract.
	 */
	private function set_input( WP_REST_Request $request, array $input, string $method ): void {
		if ( 'GET' === $method ) {
			$request->set_query_params( array( 'input' => $input ) );
			return;
		}

		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'input' => $input ) ) );
	}

	public function test_rest_visible_agent_crud_round_trip(): void {
		// Create without owner_id — the ability defaults the owner to the
		// acting user (default moved from the retired POST /agents route).
		$created = $this->run_ability(
			'create-agent',
			array(
				'agent_slug' => 'agents-ability-rest-bot',
				'agent_name' => 'Agents Ability Rest Bot',
			)
		);
		$this->assertTrue( $created['success'] );
		$this->assertNotEmpty( $created['agent_id'] );
		$this->assertSame( get_current_user_id(), $created['owner_id'] );
		$agent_id = (int) $created['agent_id'];

		$single = $this->run_ability( 'get-agent', array( 'agent_id' => $agent_id ), 'GET' );
		$this->assertTrue( $single['success'] );
		$this->assertSame( 'agents-ability-rest-bot', $single['agent']['agent_slug'] );
		$this->assertArrayHasKey( 'access', $single['agent'] );

		$updated = $this->run_ability(
			'update-agent',
			array(
				'agent_id'     => $agent_id,
				'agent_name'   => 'Renamed Bot',
				'agent_config' => array( 'description' => 'Updated by ability test' ),
			)
		);
		$this->assertTrue( $updated['success'] );
		$this->assertSame( 'Renamed Bot', $updated['agent']['agent_name'] );
		$this->assertSame( 'Updated by ability test', $updated['agent']['agent_config']['description'] );

		$listed = $this->run_ability( 'list-agents', array( 'include_role' => true ) );
		$this->assertTrue( $listed['success'] );
		$this->assertNotEmpty( $listed['agents'] );
		$mine = null;
		foreach ( $listed['agents'] as $agent ) {
			if ( (int) $agent['agent_id'] === $agent_id ) {
				$mine = $agent;
			}
		}
		$this->assertNotNull( $mine );
		$this->assertSame( 'admin', $mine['user_role'] );
		$this->assertTrue( $mine['is_owner'] );

		$deleted = $this->run_ability(
			'delete-agent',
			array(
				'agent_id'     => $agent_id,
				'delete_files' => true,
			)
		);
		$this->assertTrue( $deleted['success'] );
		$this->assertTrue( $deleted['files_deleted'] );

		$this->assertSame( 404, $this->run_ability_status( 'get-agent', array( 'agent_id' => $agent_id ), 'GET' ) );
	}

	public function test_rest_visible_get_agent_me_resolves_owner_default_and_site(): void {
		$created = $this->run_ability( 'create-agent', array( 'agent_slug' => 'agents-ability-me-bot' ) );
		$this->assertTrue( $created['success'] );

		$me = $this->run_ability( 'get-agent', array( 'me' => true ), 'GET' );
		$this->assertTrue( $me['success'] );
		$this->assertSame( 'agents-ability-me-bot', $me['agent']['agent_slug'] );
		$this->assertArrayHasKey( 'site', $me );
		$this->assertNotEmpty( $me['site']['site_url'] );
		$this->assertNotEmpty( $me['site']['site_name'] );
	}

	public function test_token_updates_keep_the_secret_and_preserve_the_rest_of_the_scope(): void {
		$agent = $this->run_ability( 'create-agent', array( 'agent_slug' => 'token-update-bot' ) );
		$scope = array(
			'scope'              => 'custom',
			'label'              => 'Read scope',
			'ability_categories' => array( 'datamachine-agent' ),
			'ability_allow'      => array( 'datamachine/get-flow' ),
			'ability_deny'       => array( 'datamachine/delete-agent' ),
			'capabilities'       => array( 'read' ),
		);
		$repo  = new AgentTokens();
		$token = $repo->create_bearer_token( $agent['agent_id'], 'token-update-bot', 'Runtime client', $scope, '2099-01-01 00:00:00' );
		$this->assertNotNull( $token );
		$input    = array( 'agent_id' => $agent['agent_id'], 'token_id' => $token['token_id'] );
		$original = $repo->get_token( $token['token_id'] );

		$added = $this->run_ability( 'update-agent-token', $input + array( 'allow' => array( 'datamachine/list-flows' ) ) );
		$this->assertSame( $scope['ability_allow'], $added['before'] );
		$this->assertSame( array( 'datamachine/get-flow', 'datamachine/list-flows' ), $added['after'] );
		$this->with_bearer_token(
			$token['raw_token'],
			function (): void {
				$this->assertTrue( PermissionHelper::token_explicitly_allows_ability( 'datamachine/list-flows' ) );
			}
		);

		$repeated = $this->run_ability( 'update-agent-token', $input + array( 'allow' => array( 'datamachine/list-flows' ) ) );
		$this->assertSame( $added['after'], $repeated['before'] );
		$this->assertSame( $added['after'], $repeated['after'] );

		$removed = $this->run_ability( 'update-agent-token', $input + array( 'remove' => array( 'datamachine/get-flow' ) ) );
		$this->assertSame( $added['after'], $removed['before'] );
		$this->assertSame( array( 'datamachine/list-flows' ), $removed['after'] );
		$this->with_bearer_token(
			$token['raw_token'],
			function (): void {
				$this->assertFalse( PermissionHelper::can_use_ability( 'datamachine/get-flow', 'datamachine-flow' ) );
				$this->assertTrue( PermissionHelper::can_use_ability( 'datamachine/list-flows', 'datamachine-flow' ) );
			}
		);

		$scope['ability_allow'] = $removed['after'];
		$updated                = $repo->get_token( $token['token_id'] );
		$this->assertSame( $scope, $updated->metadata['datamachine_scope'] );
		foreach ( array( 'agent_id', 'owner_user_id', 'token_hash', 'token_prefix', 'label', 'expires_at', 'created_at' ) as $field ) {
			$this->assertSame( $original->$field, $updated->$field, $field );
		}
	}

	public function test_token_context_cannot_update_its_own_or_another_token(): void {
		$agent = $this->run_ability( 'create-agent', array( 'agent_slug' => 'token-update-guard-bot' ) );
		$input = array( 'agent_id' => $agent['agent_id'] );
		$scope = array(
			'ability_categories' => array( 'datamachine-agent' ),
			'ability_allow'      => array( 'datamachine/update-agent-token' ),
			'capabilities'       => array( 'datamachine_manage_agents', 'manage_options' ),
		);
		$repo  = new AgentTokens();
		$first = $repo->create_bearer_token( $agent['agent_id'], 'token-update-guard-bot', '', $scope );
		$other = $repo->create_bearer_token( $agent['agent_id'], 'token-update-guard-bot', '', $scope );
		$this->assertNotNull( $first );
		$this->assertNotNull( $other );

		$this->with_bearer_token(
			$first['raw_token'],
			function () use ( $input, $first, $other ): void {
				$this->assertTrue( PermissionHelper::can( 'manage_agents' ) );
				foreach ( array( $first, $other ) as $target ) {
					$update = $input + array( 'token_id' => $target['token_id'], 'allow' => array( 'datamachine/get-flow' ) );
					$this->assertSame( 403, $this->run_ability_status( 'update-agent-token', $update ) );
				}
			}
		);

		foreach ( array( $first, $other ) as $target ) {
			$this->assertSame( $scope['ability_allow'], $repo->get_token( $target['token_id'] )->metadata['datamachine_scope']['ability_allow'] );
		}
	}

	public function test_agent_context_without_a_token_cannot_update_token_scope(): void {
		$agent = $this->run_ability( 'create-agent', array( 'agent_slug' => 'token-update-runtime-bot' ) );
		$scope = array(
			'ability_allow' => array( 'datamachine/get-flow' ),
			'capabilities'  => array( 'read' ),
		);
		$repo  = new AgentTokens();
		$token = $repo->create_bearer_token( $agent['agent_id'], 'token-update-runtime-bot', '', $scope );
		$this->assertNotNull( $token );
		$before = $repo->get_token( $token['token_id'] );
		$input  = array(
			'agent_id' => $agent['agent_id'],
			'token_id' => $token['token_id'],
			'allow'    => array( 'datamachine/list-flows' ),
		);

		PermissionHelper::run_as_agent_context(
			$agent['agent_id'],
			get_current_user_id(),
			function () use ( $input ): void {
				$this->assertNull( PermissionHelper::get_acting_token_id() );
				$this->assertTrue( PermissionHelper::can( 'manage_agents' ) );
				$this->assertSame( 403, $this->run_ability_status( 'update-agent-token', $input ) );
			}
		);

		$this->assertEquals( $before, $repo->get_token( $token['token_id'] ) );
	}

	public function test_wrong_agent_cannot_update_token(): void {
		$owner     = $this->run_ability( 'create-agent', array( 'agent_slug' => 'token-owner-bot' ) );
		$other     = $this->run_ability( 'create-agent', array( 'agent_slug' => 'token-other-bot' ) );
		$token     = $this->run_ability( 'create-agent-token', array( 'agent_id' => $owner['agent_id'] ) );
		$repo      = new AgentTokens();
		$before    = $repo->get_token( $token['token_id'] );
		$wrong_ids = array( 'agent_id' => $other['agent_id'], 'token_id' => $token['token_id'] );

		$this->assertSame( 404, $this->run_ability_status( 'update-agent-token', $wrong_ids + array( 'capabilities' => array( 'read' ) ) ) );
		$this->assertFalse( $repo->update_token_capabilities( $token['token_id'], $other['agent_id'], array( 'read' ) ) );
		$this->assertEquals( $before, $repo->get_token( $token['token_id'] ) );
	}

	public function test_scope_update_modes_and_payload_shapes(): void {
		$agent = $this->run_ability( 'create-agent', array( 'agent_slug' => 'token-update-modes-bot' ) );
		$token = $this->run_ability( 'create-agent-token', array( 'agent_id' => $agent['agent_id'] ) );
		$input = array( 'agent_id' => $agent['agent_id'], 'token_id' => $token['token_id'] );
		$repo  = new AgentTokens();

		$this->assertSame( 400, $this->run_ability_status( 'update-agent-token', $input ) );
		$this->assertSame( 400, $this->run_ability_status( 'update-agent-token', $input + array( 'remove' => array(), 'capabilities' => array( 'read' ) ) ) );
		foreach ( array( 'allow', 'remove' ) as $mode ) {
			$error = wp_get_ability( 'datamachine/update-agent-token' )->execute( $input + array( $mode => array( 'datamachine/get-flow' ) ) );
			$this->assertWPError( $error );
			$this->assertSame( 'agent_token_unrestricted', $error->get_error_code() );
			$this->assertNull( $repo->get_token( $token['token_id'] )->allowed_capabilities );
		}

		foreach ( array( array( 'read' ), array() ) as $plain_list ) {
			$this->run_ability( 'update-agent-token', $input + array( 'capabilities' => $plain_list ) );
			$error = wp_get_ability( 'datamachine/update-agent-token' )->execute( $input + array( 'allow' => array( 'datamachine/get-flow' ) ) );
			$this->assertWPError( $error );
			$this->assertSame( 'agent_token_legacy_scope', $error->get_error_code() );
			$this->assertSame( $plain_list, $repo->get_token( $token['token_id'] )->metadata['datamachine_scope'] );
		}

		$replaced = $this->run_ability( 'update-agent-token', $input + array( 'capabilities' => array( 'ability_allow' => array( 'datamachine/get-flow' ) ) ) );
		$this->assertSame( array(), $replaced['before'] );
		$this->assertSame( array( 'datamachine/get-flow' ), $replaced['after'] );

		$cleared = $this->run_ability( 'update-agent-token', $input + array( 'capabilities' => null ) );
		$this->assertSame( $replaced['after'], $cleared['before'] );
		$this->assertSame( array(), $cleared['after'] );
		$this->assertNull( $repo->get_token( $token['token_id'] )->allowed_capabilities );
	}

	private function with_bearer_token( string $secret, callable $callback ): void {
		global $wp;

		$server     = $_SERVER;
		$query_vars = $wp->query_vars;
		$user_id    = get_current_user_id();

		try {
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $secret;
			$_SERVER['REQUEST_METHOD']     = 'POST';
			$wp->query_vars['rest_route']  = '/wp-abilities/v1/abilities/datamachine/update-agent-token/run';
			wp_set_current_user( 0 );
			$this->assertTrue( apply_filters( 'rest_authentication_errors', null ) );
			$callback();
		} finally {
			PermissionHelper::clear_agent_context();
			AgentTokenRequestScope::deactivate();
			wp_set_current_user( $user_id );
			$wp->query_vars = $query_vars;
			$_SERVER        = $server;
		}
	}

	public function test_rest_visible_token_create_list_revoke_round_trip(): void {
		$created  = $this->run_ability( 'create-agent', array( 'agent_slug' => 'agents-ability-token-bot' ) );
		$agent_id = (int) $created['agent_id'];

		$token = $this->run_ability(
			'create-agent-token',
			array(
				'agent_id' => $agent_id,
				'label'    => 'ability-rest-client',
			)
		);
		$this->assertTrue( $token['success'] );
		$this->assertNotEmpty( $token['raw_token'] );
		$this->assertNotEmpty( $token['token_prefix'] );
		$token_id = (int) $token['token_id'];

		$listed = $this->run_ability( 'list-agent-tokens', array( 'agent_id' => $agent_id ) );
		$this->assertTrue( $listed['success'] );
		$this->assertCount( 1, $listed['tokens'] );
		$this->assertSame( 'ability-rest-client', $listed['tokens'][0]['label'] );

		$revoke_input = array(
			'agent_id' => $agent_id,
			'token_id' => $token_id,
		);

		$revoked = $this->run_ability( 'revoke-agent-token', $revoke_input );
		$this->assertTrue( $revoked['success'] );

		// Second revoke of the same token is a 404, not a silent no-op.
		$this->assertSame( 404, $this->run_ability_status( 'revoke-agent-token', $revoke_input ) );
	}
}
