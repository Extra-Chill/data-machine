<?php
/**
 * A runtime outside WordPress gets the tools an agent's policy leaves it, and runs them as the agent.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\AgentToolAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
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
