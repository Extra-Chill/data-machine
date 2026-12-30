<?php
/**
 * A runtime outside WordPress gets the tools an agent's policy leaves it, and runs them as the agent.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Abilities;

// WP_CLI is immutable and the managed WordPress runner does not bootstrap
// isolated child processes. Stub only this constant lookup, scoped to the test.
function defined( string $name ): bool {
	return ( 'WP_CLI' === $name && \DataMachine\Tests\Unit\Abilities\AgentToolAbilitiesTest::$simulate_cli ) || \defined( $name );
}

function constant( string $name ): mixed {
	return 'WP_CLI' === $name && \DataMachine\Tests\Unit\Abilities\AgentToolAbilitiesTest::$simulate_cli ? true : \constant( $name );
}

namespace DataMachine\Tests\Unit\Abilities;

use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Store;
use DataMachine\Abilities\AgentToolAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Agents\AgentSkills;
use DataMachine\Core\Database\Agents\AgentAccess;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\AI\Tools\AgentSkillTool;
use WP_Abilities_Registry;
use WP_UnitTestCase;

class AgentToolAbilitiesTest extends WP_UnitTestCase {

	private const ABILITY = 'datamachine-test/who-runs-this';

	public static bool $simulate_cli = false;

	private int $owner_id;
	private int $agent_id;

	public function set_up(): void {
		parent::set_up();
		datamachine_register_capabilities();
		$this->owner_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$agents         = new Agents();
		$this->agent_id = $agents->create_if_missing( 'reviewer', 'Reviewer', $this->owner_id );
		$agents->update_agent(
			$this->agent_id,
			array( 'agent_config' => array( 'tool_policy' => array( 'mode' => 'allow', 'tools' => array( 'who_runs_this' ) ) ) )
		);

		WP_Abilities_Registry::get_instance()->register(
			self::ABILITY,
			array(
				'label'               => 'Who runs this',
				'description'         => 'Says who runs it.',
				'category'            => 'datamachine-agent',
				'input_schema'        => array( 'type' => 'object', 'properties' => array( 'note' => array( 'type' => 'string' ) ) ),
				'execute_callback'    => static fn( $input ): array => array(
					'agent' => PermissionHelper::get_acting_agent_id(),
					'user'  => get_current_user_id(),
					'as'    => PermissionHelper::get_execution_principal()->auth_source,
					'note'  => $input['note'] ?? '',
				),
				// Only the agent may, whatever the person calling it can do.
				'permission_callback' => fn(): bool => PermissionHelper::get_acting_agent_id() === $this->agent_id,
			)
		);
		add_filter( 'datamachine_ability_tool_projections', array( $this, 'project' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		self::$simulate_cli = false;
		remove_filter( 'datamachine_ability_tool_projections', array( $this, 'project' ) );
		$registry = WP_Abilities_Registry::get_instance();
		$registry->unregister( self::ABILITY );
		if ( $registry->is_registered( 'datamachine-test/site-change' ) ) {
			$registry->unregister( 'datamachine-test/site-change' );
		}
		parent::tear_down();
	}

	public function project( array $tools ): array {
		$projection = array( 'ability' => self::ABILITY, 'modes' => array( 'pipeline' ) );
		return $tools + array( 'who_runs_this' => $projection, 'not_for_the_reviewer' => $projection ) + ( wp_has_ability( 'datamachine-test/site-change' ) ? array(
			'site_change' => array( 'ability' => 'datamachine-test/site-change', 'modes' => array( 'pipeline' ), 'action_kind' => 'test_site_change' ),
		) : array() );
	}

	public function test_the_agent_has_exactly_the_tools_of_its_policy(): void {
		$tools = AgentToolAbilities::listTools( array( 'agent_slug' => 'reviewer' ) )['tools'];

		$this->assertSame( array( 'who_runs_this' ), array_column( $tools, 'name' ) );
		$this->assertArrayHasKey( 'note', (array) $tools[0]['parameters']['properties'] );
	}

	public function test_a_tool_runs_as_the_agent_and_the_caller_is_back_afterwards(): void {
		$caller = get_current_user_id();
		$result = AgentToolAbilities::runTool( array( 'agent_slug' => 'reviewer', 'tool' => 'who_runs_this', 'parameters' => array( 'note' => 'hi' ) ) );

		$this->assertStringContainsString( wp_json_encode( array( 'agent' => $this->agent_id, 'user' => $this->owner_id, 'as' => 'system', 'note' => 'hi' ) ), wp_json_encode( $result ) );
		$this->assertSame( $caller, get_current_user_id() );
		$this->assertNull( PermissionHelper::get_acting_agent_id() );
	}

	public function test_only_a_runtime_that_holds_a_turn_can_send_to_other_conversations(): void {
		( new Agents() )->update_agent( $this->agent_id, array( 'agent_config' => array() ) );
		$tools = array_column( AgentToolAbilities::listTools( array( 'agent_slug' => 'reviewer' ) )['tools'], null, 'name' );

		$this->assertArrayHasKey( 'list_send_targets', $tools );
		$this->assertArrayHasKey( 'message', (array) $tools['send_message']['parameters']['properties'] );
		$this->assertArrayNotHasKey( 'run_id', (array) $tools['send_message']['parameters']['properties'] );

		$result = AgentToolAbilities::runTool( array( 'agent_slug' => 'reviewer', 'tool' => 'send_message', 'parameters' => array( 'message' => 'hi', 'channel_id' => 1, 'idempotency_key' => 'one' ) ) );
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'Nothing was sent.', $result['error'] );
	}

	public function test_the_agent_can_read_its_skills_even_with_a_tool_allowlist(): void {
		$agents = new Agents();
		$config = $agents->get_agent( $this->agent_id )['agent_config'];
		$config['datamachine_subagent']['skill_policy'] = array( 'mode' => 'explicit', 'allowed' => array( 'checklist', 'unavailable' ) );
		$agents->update_agent( $this->agent_id, array( 'agent_config' => $config ) );
		$skills = new AgentSkills( $agents->get_agent( $this->agent_id ) );
		$shared = static fn( array $skills ): array => $skills + array(
			'checklist' => array( 'description' => 'Shared checklist.', 'read' => static fn(): string => 'Check each item.' ),
			'unpicked'  => array( 'description' => 'Unpicked checklist.', 'read' => static fn(): string => 'Do not show this.' ),
		);
		// Save skills inside the test case's transaction without committing its fixtures.
		$transaction = static fn( string $query ): string => match ( $query ) {
			'START TRANSACTION' => 'SAVEPOINT agent_tool_skills',
			'COMMIT'            => 'RELEASE SAVEPOINT agent_tool_skills',
			'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT agent_tool_skills',
			default             => $query,
		};
		add_filter( 'query', $transaction );
		add_filter( 'datamachine_shared_skills', $shared );
		try {
			$this->assertSame( array( 'name' => 'review-draft' ), $skills->save( 'review-draft', 'Review a draft.', 'Check the sources.' ) );
			$list  = wp_get_ability( 'datamachine/list-agent-tools' );
			$run   = wp_get_ability( 'datamachine/run-agent-tool' );
			$input = array( 'agent_slug' => 'reviewer' );
			$tools = array_column( $list->execute( $input )['tools'], null, 'name' );
			$this->assertSame( array( 'who_runs_this', 'get_agent_skill' ), array_keys( $tools ) );
			$tool = $tools['get_agent_skill'];
			$chat = AgentSkillTool::declarations( array(), new \WP_Agent( 'reviewer', array( 'label' => 'Reviewer' ) ) );
			$this->assertSame( $chat['datamachine/get-agent-skill']['description'], $tool['description'] );
			$this->assertStringContainsString( "review-draft: Review a draft.\nchecklist: Shared checklist.", $tool['description'] );
			$this->assertStringNotContainsString( 'unpicked', $tool['description'] );
			$this->assertStringNotContainsString( 'unavailable', $tool['description'] );
			$this->assertTrue( $tool['readonly'] );
			$this->assertFalse( $tool['deferred'] );
			$this->assertSame( array( 'name' => array( 'type' => 'string' ) ), (array) $tool['parameters']['properties'] );
			$this->assertSame( array( 'name' ), $tool['parameters']['required'] );

			$input['tool'] = 'get_agent_skill';
			foreach ( array( 'review-draft', 'checklist' ) as $name ) {
				$result = $run->execute( $input + array( 'parameters' => array( 'name' => $name ) ) );
				$this->assertTrue( $result['success'] );
				$this->assertSame( wp_get_ability( 'datamachine/get-agent-skill' )->execute( array( 'agent' => 'reviewer', 'name' => $name ) ), $result['result'] );
			}
			$agents->create_if_missing(
				'other-skill-reader',
				'Other',
				$this->owner_id,
				array( 'datamachine_subagent' => array( 'skill_policy' => array( 'mode' => 'explicit', 'allowed' => array( 'unpicked' ) ) ) )
			);
			foreach ( array( array(), array( 'agent' => 'other-skill-reader' ) ) as $extra ) {
				$result = $run->execute( $input + array( 'parameters' => array( 'name' => 'unpicked' ) + $extra ) );
				$this->assertFalse( $result['success'] );
				$this->assertSame( 'Skill is not available to this agent.', $result['error'] );
			}

			$config = $agents->get_agent( $this->agent_id )['agent_config'];
			unset( $config['tool_policy'] );
			$agents->update_agent( $this->agent_id, array( 'agent_config' => $config ) );
			$tools   = $list->execute( array( 'agent_slug' => 'reviewer', 'site_abilities' => true ) )['tools'];
			$readers = array_filter( $tools, static fn( array $tool ): bool => 'datamachine/get-agent-skill' === $tool['ability'] );
			$this->assertSame( array( 'get_agent_skill' ), array_column( $readers, 'name' ) );
		} finally {
			remove_filter( 'datamachine_shared_skills', $shared );
			try {
				$skills->delete( 'review-draft' );
			} finally {
				remove_filter( 'query', $transaction );
			}
		}
	}

	public function test_an_agent_without_skills_has_no_skill_reader(): void {
		( new Agents() )->update_agent( $this->agent_id, array( 'agent_config' => array() ) );
		$input = array( 'agent_slug' => 'reviewer' );
		$tools = wp_get_ability( 'datamachine/list-agent-tools' )->execute( $input + array( 'site_abilities' => true ) )['tools'];
		$this->assertNotContains( 'datamachine/get-agent-skill', array_column( $tools, 'ability' ) );
		$this->assertNotContains( 'get_agent_skill', array_column( $tools, 'name' ) );
		$error = wp_get_ability( 'datamachine/run-agent-tool' )->execute( $input + array( 'tool' => 'get_agent_skill', 'parameters' => array( 'name' => 'review-draft' ) ) );
		$this->assertWPError( $error );
		$this->assertSame( 'tool_not_available', $error->get_error_code() );
	}

	public function test_what_else_the_sites_plugins_offer_an_agent_follows_its_policy(): void {
		$registry = WP_Abilities_Registry::get_instance();
		foreach ( array( 'shop/list-orders' => true, 'shop/refund-order' => false ) as $name => $readonly ) {
			$registry->register(
				$name,
				array(
					'label'               => $name,
					'description'         => $name,
					'category'            => 'datamachine-agent',
					'execute_callback'    => static fn(): array => array( 'ran' => $name ),
					'permission_callback' => '__return_true',
					'meta'                => array( 'annotations' => array( 'readonly' => $readonly ) ),
				)
			);
		}
		$list   = 'wpab__shop__list-orders';
		$refund = 'wpab__shop__refund-order';
		$cases  = array(
			'no policy'     => array( null, array( $list, $refund ) ),
			'readonly'      => array( array( 'mode' => 'allow', 'categories' => array( 'readonly' ) ), array( $list ) ),
			'names only'    => array( array( 'mode' => 'allow', 'tools' => array( 'agent_memory' ) ), array() ),
			'denied by name' => array( array( 'mode' => 'deny', 'tools' => array( 'shop/refund-order' ) ), array( $list ) ),
			'denied by tool' => array( array( 'mode' => 'deny', 'tools' => array( 'refund' ) ), array( $list ) ),
			'denied reading' => array( array( 'mode' => 'deny', 'categories' => array( 'readonly' ) ), array( $refund ) ),
		);
		$input   = array( 'agent_slug' => 'reviewer' );
		$project = static fn( array $tools ): array => $tools + array( 'refund' => array( 'ability' => 'shop/refund-order', 'modes' => array( 'pipeline' ) ) );
		try {
			foreach ( $cases as $case => list( $policy, $expected ) ) {
				remove_filter( 'datamachine_ability_tool_projections', $project );
				if ( 'denied by tool' === $case ) {
					add_filter( 'datamachine_ability_tool_projections', $project );
				}
				( new Agents() )->update_agent( $this->agent_id, array( 'agent_config' => array_filter( array( 'tool_policy' => $policy ) ) ) );
				$tools = AgentToolAbilities::listTools( $input + array( 'site_abilities' => true ) )['tools'];
				$shop  = array_filter( $tools, static fn( array $tool ): bool => $tool['deferred'] && str_starts_with( $tool['ability'], 'shop/' ) );
				$this->assertSame( $expected, array_column( $shop, 'name' ), $case );
				$this->assertEmpty( preg_grep( '#^(agents|datamachine)/#', array_column( array_filter( $tools, static fn( array $tool ): bool => $tool['deferred'] ), 'ability' ) ), $case );
				$this->assertNotContains( $list, array_column( AgentToolAbilities::listTools( $input )['tools'], 'name' ), $case );
				foreach ( array( $list, $refund ) as $tool ) {
					$result = AgentToolAbilities::runTool( $input + array( 'tool' => $tool ) );
					$this->assertSame( in_array( $tool, $expected, true ), ! is_wp_error( $result ) && $result['success'], "$case: $tool" );
				}
			}
		} finally {
			remove_filter( 'datamachine_ability_tool_projections', $project );
			$registry->unregister( 'shop/list-orders' );
			$registry->unregister( 'shop/refund-order' );
		}
	}

	public function test_an_agent_changes_only_its_own_memory_files(): void {
		// Memory takes an administrator's agent.
		get_user_by( 'id', $this->owner_id )->set_role( 'administrator' );
		( new Agents() )->update_agent( $this->agent_id, array( 'agent_config' => array( 'tool_policy' => array( 'mode' => 'allow', 'tools' => array( 'agent_memory' ) ) ) ) );
		foreach ( array( 'MEMORY.md' => true, 'SOUL.md' => true, 'RULES.md' => false, 'USER.md' => false ) as $file => $saved ) {
			$result = AgentToolAbilities::runTool( array( 'agent_slug' => 'reviewer', 'tool' => 'agent_memory', 'parameters' => array( 'action' => 'update', 'file' => $file, 'section' => 'Notes', 'content' => 'Closed on Mondays.' ) ) );
			$this->assertSame( $saved, $result['success'], $file );
		}
	}

	public function test_person_id_outside_wp_cli_is_refused_by_both_abilities(): void {
		$this->assertFalse( defined( 'WP_CLI' ) && WP_CLI );
		$this->assert_person_input_refused( $this->owner_id );
	}

	public function test_person_id_in_rest_is_refused_even_in_wp_cli(): void {
		$this->enable_cli();
		$input = array( 'agent_slug' => 'reviewer', 'person_id' => $this->owner_id );
		$list  = new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/datamachine/list-agent-tools/run' );
		$list->set_query_params( array( 'input' => $input ) );
		$this->assertSame( 403, rest_do_request( $list )->get_status() );

		$run = new \WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/datamachine/run-agent-tool/run' );
		$run->set_header( 'Content-Type', 'application/json' );
		$run->set_body( wp_json_encode( array( 'input' => $input + array( 'tool' => 'who_runs_this' ) ) ) );
		$this->assertSame( 403, rest_do_request( $run )->get_status() );
	}

	public function test_a_person_without_chat_access_or_without_an_account_is_refused(): void {
		$this->enable_cli();
		$person = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assert_person_input_refused( $person );
		$this->assert_person_input_refused( 0 );
	}

	public function test_editor_edits_a_page_as_themselves_using_an_administrators_agent(): void {
		$this->enable_cli();
		$editor = $this->editor_with_agent_access();
		$page   = self::factory()->post->create( array( 'post_type' => 'page', 'post_author' => $this->owner_id ) );
		$this->register_site_change(
			static fn(): bool => current_user_can( 'edit_post', $page ) && PermissionHelper::can_wp_capability( 'edit_post', $page ),
			static function () use ( $page ): array {
				require_once ABSPATH . 'wp-admin/includes/post.php';
				edit_post( array( 'post_ID' => $page, 'post_title' => 'Reviewed' ) );
				return array( 'actor' => PermissionHelper::acting_user_id() );
			}
		);

		$result = $this->run_site_change( $editor );
		$this->assertTrue( $result['success'] );
		$this->assertSame( $editor, $result['result']['actor'] );
		$this->assertSame( $editor, (int) get_post_meta( $page, '_edit_last', true ) );
		$this->assertSame( 'Reviewed', get_post( $page )->post_title );
	}

	public function test_editor_cannot_change_an_option_or_stage_the_change(): void {
		$this->enable_cli();
		$editor = $this->editor_with_agent_access();
		$this->register_site_change(
			static fn(): bool => PermissionHelper::can_manage_settings(),
			static fn(): array => array( 'changed' => update_option( 'dm_agent_tool_test_option', 'changed' ) )
		);
		$this->assert_site_change_refused( $editor );

		$store = $this->createMock( WP_Agent_Pending_Action_Store::class );
		$store->expects( $this->never() )->method( 'store' );
		$this->with_preview( $store, fn() => $this->assert_site_change_refused( $editor ) );
		$this->assertFalse( get_option( 'dm_agent_tool_test_option' ) );
	}

	/** A tool that runs its own code is for administrators unless it says otherwise. */
	public function test_editor_cannot_use_a_tool_that_does_not_say_who_may(): void {
		$this->enable_cli();
		$editor = $this->editor_with_agent_access();
		$own    = new class() {
			public function run(): array {
				return array( 'success' => true, 'tool_name' => 'own_code' );
			}
		};
		$tool   = array( 'class' => $own::class, 'method' => 'run', 'description' => 'Runs its own code.', 'parameters' => array(), 'modes' => array( 'pipeline' ) );
		$tools  = static fn( array $tools ): array => $tools + array( 'undeclared' => $tool, 'for_everyone' => array( 'access_level' => 'public' ) + $tool );
		( new Agents() )->update_agent( $this->agent_id, array( 'agent_config' => array( 'tool_policy' => array( 'mode' => 'allow', 'tools' => array( 'undeclared', 'for_everyone' ) ) ) ) );
		add_filter( 'datamachine_tools', $tools );
		\DataMachine\Engine\AI\Tools\ToolManager::clearCache();
		try {
			$run = static fn( string $name ): array => wp_get_ability( 'datamachine/run-agent-tool' )->execute( array( 'agent_slug' => 'reviewer', 'person_id' => $editor, 'tool' => $name ) );
			$this->assertSame( array( false, "You don't have permission to do this on the site." ), array( $run( 'undeclared' )['success'], $run( 'undeclared' )['error'] ) );
			$this->assertTrue( $run( 'for_everyone' )['success'] );
		} finally {
			remove_filter( 'datamachine_tools', $tools );
			\DataMachine\Engine\AI\Tools\ToolManager::clearCache();
		}
	}

	public function test_administrator_is_bounded_by_the_editor_owner(): void {
		$this->enable_cli();
		$this->register_site_change( static fn(): bool => current_user_can( 'manage_options' ), static fn(): array => array( 'ran' => true ) );
		$this->assert_site_change_refused( get_current_user_id() );
	}

	public function test_owner_and_tool_listing_keep_existing_behavior(): void {
		$this->enable_cli();
		( new AgentAccess() )->bootstrap_owner_access( $this->agent_id, $this->owner_id );
		$list   = wp_get_ability( 'datamachine/list-agent-tools' );
		$run    = wp_get_ability( 'datamachine/run-agent-tool' );
		$input  = array( 'agent_slug' => 'reviewer' );
		$person = array( 'person_id' => $this->owner_id );
		$this->assertSame( $list->execute( $input ), $list->execute( $input + $person ) );
		$input['tool'] = 'who_runs_this';
		$this->assertSame( $run->execute( $input )['result'], $run->execute( $input + $person )['result'] );
	}

	public function test_approval_is_raised_for_the_person_without_running_the_tool(): void {
		$this->enable_cli();
		$editor = $this->editor_with_agent_access();
		$this->register_site_change(
			static fn(): bool => current_user_can( 'edit_pages' ),
			static fn() => throw new \RuntimeException( 'This tool must not run before approval.' )
		);
		$store = $this->createMock( WP_Agent_Pending_Action_Store::class );
		$store->expects( $this->once() )->method( 'store' )->with(
			$this->callback( static fn( WP_Agent_Pending_Action $action ): bool => 'user:' . $editor === $action->get_creator() && $editor === get_current_user_id() && 'site_change' === ( $action->get_metadata()['tool'] ?? null ) )
		)->willReturn( true );
		$this->with_preview(
			$store,
			function () use ( $editor ): void {
				$result = $this->run_site_change( $editor );
				$this->assertTrue( $result['staged'] ?? false, wp_json_encode( $result ) );
			}
		);
	}

	public function test_state_is_restored_after_a_tool_throws(): void {
		$this->enable_cli();
		$caller = get_current_user_id();
		$editor = $this->editor_with_agent_access();
		$this->register_site_change( '__return_true', static fn() => throw new \RuntimeException( 'Tool threw.' ) );
		$cap_filters       = $GLOBALS['wp_filter']['map_meta_cap']->callbacks ?? array();
		$principal_filters = $GLOBALS['wp_filter']['agents_api_execution_principal']->callbacks ?? array();
		$result            = $this->run_site_change( $editor );
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'Tool threw.', $result['error'] );
		$this->assertSame( $caller, get_current_user_id() );
		$this->assertNull( PermissionHelper::get_execution_principal() );
		$this->assertFalse( PermissionHelper::in_agent_context() );
		$this->assertSame( $cap_filters, $GLOBALS['wp_filter']['map_meta_cap']->callbacks ?? array() );
		$this->assertSame( $principal_filters, $GLOBALS['wp_filter']['agents_api_execution_principal']->callbacks ?? array() );
	}

	private function with_preview( WP_Agent_Pending_Action_Store $store, callable $callback ): void {
		$preview = static fn( string $policy, string $tool ): string => 'site_change' === $tool ? 'preview' : $policy;
		$pending = static fn(): WP_Agent_Pending_Action_Store => $store;
		add_filter( 'datamachine_tool_action_policy', $preview, 10, 2 );
		add_filter( 'wp_agent_pending_action_store', $pending, PHP_INT_MAX );
		try {
			$callback();
		} finally {
			remove_filter( 'wp_agent_pending_action_store', $pending, PHP_INT_MAX );
			remove_filter( 'datamachine_tool_action_policy', $preview, 10 );
		}
	}

	private function enable_cli(): void {
		self::$simulate_cli = true;
	}

	private function editor_with_agent_access(): int {
		get_user_by( 'id', $this->owner_id )->set_role( 'administrator' );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		( new AgentAccess() )->grant_access( new \WP_Agent_Access_Grant( (string) $this->agent_id, $editor, \WP_Agent_Access_Grant::ROLE_OPERATOR ) );
		return $editor;
	}

	private function register_site_change( callable $permission, callable $execute ): void {
		WP_Abilities_Registry::get_instance()->register(
			'datamachine-test/site-change',
			array(
				'label'               => 'Site change',
				'description'         => 'Change something on the site.',
				'category'            => 'datamachine-agent',
				'input_schema'        => array( 'type' => 'object', 'properties' => array( 'note' => array( 'type' => 'string' ) ) ),
				'permission_callback' => $permission,
				'execute_callback'    => $execute,
				'meta'                => array( 'annotations' => array( 'readonly' => false ) ),
			)
		);
		( new Agents() )->update_agent( $this->agent_id, array( 'agent_config' => array( 'tool_policy' => array( 'mode' => 'allow', 'tools' => array( 'site_change' ) ) ) ) );
	}

	private function run_site_change( int $person_id ): array {
		$result = wp_get_ability( 'datamachine/run-agent-tool' )->execute( array( 'agent_slug' => 'reviewer', 'person_id' => $person_id, 'tool' => 'site_change', 'parameters' => array( 'note' => 'Make the change' ) ) );
		$this->assertIsArray( $result );
		return $result;
	}

	private function assert_site_change_refused( int $person_id ): void {
		$result = $this->run_site_change( $person_id );
		$this->assertFalse( $result['success'] );
		$this->assertSame( "You don't have permission to do this on the site.", $result['error'] );
		$this->assertArrayNotHasKey( 'action_id', $result );
	}

	private function assert_person_input_refused( int $person_id ): void {
		$input = array( 'agent_slug' => 'reviewer', 'person_id' => $person_id );
		foreach ( array( 'list-agent-tools' => $input, 'run-agent-tool' => $input + array( 'tool' => 'who_runs_this' ) ) as $ability => $args ) {
			$error = wp_get_ability( 'datamachine/' . $ability )->execute( $args );
			$this->assertWPError( $error );
			$this->assertSame( 403, $error->get_error_data()['status'] ?? null, wp_json_encode( $error ) );
		}
	}

	public function test_what_it_refuses(): void {
		$cases = array(
			'tool_not_available' => array( 'agent_slug' => 'reviewer', 'tool' => 'not_for_the_reviewer' ),
			'agent_not_found'    => array( 'agent_slug' => 'missing', 'tool' => 'who_runs_this' ),
		);
		foreach ( $cases as $code => $input ) {
			$this->assertSame( $code, AgentToolAbilities::runTool( $input )->get_error_code() );
		}

		$input = array( 'agent_slug' => 'reviewer', 'tool' => 'who_runs_this' );
		$other = ( new Agents() )->create_if_missing( 'other', 'Other', $this->owner_id );
		$this->assertWPError( PermissionHelper::run_as_agent_context( $other, $this->owner_id, static fn() => wp_get_ability( 'datamachine/run-agent-tool' )->execute( $input ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 'operator_access_required', AgentToolAbilities::runTool( $input )->get_error_code() );
	}
}
