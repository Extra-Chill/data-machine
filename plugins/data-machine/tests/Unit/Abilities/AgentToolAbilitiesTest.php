<?php
/**
 * A runtime outside WordPress gets the tools an agent's policy leaves it, and runs them as the agent.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\AgentToolAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Agents\AgentSkills;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\AI\Tools\AgentSkillTool;
use WP_Abilities_Registry;
use WP_UnitTestCase;

class AgentToolAbilitiesTest extends WP_UnitTestCase {

	private const ABILITY = 'datamachine-test/who-runs-this';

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
		remove_filter( 'datamachine_ability_tool_projections', array( $this, 'project' ) );
		WP_Abilities_Registry::get_instance()->unregister( self::ABILITY );
		parent::tear_down();
	}

	public function project( array $tools ): array {
		$projection = array( 'ability' => self::ABILITY, 'modes' => array( 'pipeline' ) );
		return $tools + array( 'who_runs_this' => $projection, 'not_for_the_reviewer' => $projection );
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
