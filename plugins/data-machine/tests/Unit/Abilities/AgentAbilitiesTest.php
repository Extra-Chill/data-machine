<?php
/**
 * AgentAbilities Tests
 *
 * Tests for agent CRUD operations via the Abilities API.
 *
 * @package DataMachine\Tests\Unit\Abilities
 * @since 0.40.0
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\AgentAbilities;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Engine\Scheduling\FlowRoutines;
use WP_UnitTestCase;

class AgentAbilitiesTest extends WP_UnitTestCase {

	/**
	 * Admin user ID for tests.
	 */
	private int $admin_id;

	public function set_up(): void {
		parent::set_up();

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
	}

	public function test_createAgent_success(): void {
		$result = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'test-bot',
				'agent_name' => 'Test Bot',
				'owner_id'   => $this->admin_id,
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'test-bot', $result['agent_slug'] );
		$this->assertSame( 'Test Bot', $result['agent_name'] );
		$this->assertGreaterThan( 0, $result['agent_id'] );
	}

	public function test_people_can_chat_with_agents_admins_create_until_turned_off(): void {
		$is_human_facing = static fn( string $slug, bool $registered = false ): bool =>
			( new \WP_Agent( $slug, array( 'label' => $slug, 'human_facing' => $registered ) ) )->is_human_facing();

		AgentAbilities::createAgent( array( 'agent_slug' => 'ledger', 'config' => array( 'icon_url' => 'https://example.test/l.png' ) ) );
		AgentAbilities::createAgent( array( 'agent_slug' => 'cron-bot', 'config' => array( 'human_facing' => false ) ) );
		( new \DataMachine\Core\Database\Agents\Agents() )->create_if_missing( 'older-bot', 'Older', $this->admin_id );
		$this->assertTrue( $is_human_facing( 'ledger' ) );
		$this->assertFalse( $is_human_facing( 'cron-bot' ) );

		// An agent without a saved choice keeps the one it was registered with.
		$this->assertFalse( $is_human_facing( 'older-bot' ) );
		$this->assertTrue( $is_human_facing( 'older-bot', true ) );

		$updated = AgentAbilities::updateAgent( array( 'agent' => 'ledger', 'human_facing' => false ) );
		$this->assertFalse( $updated['agent']['human_facing'] );
		$this->assertSame( 'https://example.test/l.png', $updated['agent']['agent_config']['icon_url'] );
		$this->assertFalse( $is_human_facing( 'ledger', true ) );
	}

	public function test_a_second_agent_leaves_the_first_active(): void {
		AgentAbilities::createAgent( array( 'agent_slug' => 'first-bot' ) );
		$this->assertSame( 'first-bot', AgentAbilities::getActiveAgent( array() )['agent_slug'] );

		AgentAbilities::createAgent( array( 'agent_slug' => 'second-bot' ) );
		$this->assertSame( 'first-bot', AgentAbilities::getActiveAgent( array() )['agent_slug'] );

		AgentAbilities::setActiveAgent( array( 'agent' => 'second-bot' ) );
		AgentAbilities::createAgent( array( 'agent_slug' => 'third-bot' ) );
		$this->assertSame( 'second-bot', AgentAbilities::getActiveAgent( array() )['agent_slug'] );
	}

	public function test_createAgent_requires_slug(): void {
		$result = AgentAbilities::createAgent(
			array(
				'agent_slug' => '',
				'owner_id'   => $this->admin_id,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'slug', $result->get_error_message() );
	}

	public function test_createAgent_requires_owner(): void {
		// Owner defaults to the acting user, so the owner requirement only
		// fails when no user can be resolved at all (e.g. logged-out CLI/REST).
		wp_set_current_user( 0 );

		$result = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'orphan-bot',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'agent_owner_unresolved', $result->get_error_code() );
	}

	public function test_createAgent_defaults_owner_to_acting_user(): void {
		$result = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'default-owner-bot',
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( $this->admin_id, $result['owner_id'] );
	}

	public function test_createAgent_rejects_duplicate_slug(): void {
		AgentAbilities::createAgent(
			array(
				'agent_slug' => 'dupe-bot',
				'agent_name' => 'First',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'dupe-bot',
				'agent_name' => 'Second',
				'owner_id'   => $this->admin_id,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'already exists', $result->get_error_message() );
	}

	public function test_createAgent_rejects_invalid_owner(): void {
		$result = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'bad-owner-bot',
				'owner_id'   => 999999,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'not found', $result->get_error_message() );
	}

	public function test_getAgent_by_slug(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'lookup-bot',
				'agent_name' => 'Lookup Bot',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::getAgent( array( 'agent_slug' => 'lookup-bot' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'lookup-bot', $result['agent']['agent_slug'] );
		$this->assertSame( 'Lookup Bot', $result['agent']['agent_name'] );
		$this->assertSame( $created['agent_id'], $result['agent']['agent_id'] );
		$this->assertArrayHasKey( 'access', $result['agent'] );
	}

	public function test_getAgent_by_id(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'id-lookup-bot',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::getAgent( array( 'agent_id' => $created['agent_id'] ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'id-lookup-bot', $result['agent']['agent_slug'] );
	}

	public function test_getAgent_by_generic_agent_slug(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'generic-lookup-bot',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::getAgent( array( 'agent' => 'generic-lookup-bot' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( $created['agent_id'], $result['agent']['agent_id'] );
		$this->assertSame( 'generic-lookup-bot', $result['agent']['agent_slug'] );
	}

	public function test_getAgent_not_found(): void {
		$result = AgentAbilities::getAgent( array( 'agent_slug' => 'nonexistent-bot' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'not found', $result->get_error_message() );
	}

	public function test_deleteAgent_success(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'delete-me-bot',
				'owner_id'   => $this->admin_id,
			)
		);

		// Agents API removes the agent from its conversations on this hook.
		$told = array();
		add_action(
			'wp_agent_deleted',
			static function ( string $slug ) use ( &$told ): void {
				$told[] = $slug;
			}
		);

		$result = AgentAbilities::deleteAgent( array( 'agent_slug' => 'delete-me-bot' ) );

		$this->assertSame( array( 'delete-me-bot' ), $told );
		$this->assertTrue( $result['success'] );
		$this->assertSame( $created['agent_id'], $result['agent_id'] );

		// Verify it's gone.
		$lookup = AgentAbilities::getAgent( array( 'agent_slug' => 'delete-me-bot' ) );
		$this->assertInstanceOf( \WP_Error::class, $lookup );
	}

	public function test_deleting_an_agent_stops_its_scheduled_flows_only(): void {
		$flow_of = function ( string $slug ): int {
			$agent_id = (int) AgentAbilities::createAgent( array( 'agent_slug' => $slug, 'owner_id' => $this->admin_id ) )['agent_id'];
			$pipeline = wp_get_ability( 'datamachine/create-pipeline' )->execute( array( 'pipeline_name' => $slug, 'agent_id' => $agent_id ) );
			$flow_id  = (int) ( new Flows() )->create_flow(
				array(
					'pipeline_id'       => (int) $pipeline['pipeline_id'],
					'flow_name'         => $slug,
					'flow_config'       => array(),
					'scheduling_config' => array( 'interval' => 'manual' ),
					'agent_id'          => $agent_id,
				)
			);
			$this->assertTrue( FlowRoutines::sync( $flow_id, array( 'interval' => 'daily' ) ) );
			$this->assertNotNull( FlowRoutines::next_run( $flow_id ) );
			return $flow_id;
		};
		$deleted = $flow_of( 'leaving-bot' );
		$kept    = $flow_of( 'staying-bot' );

		AgentAbilities::deleteAgent( array( 'agent_slug' => 'leaving-bot' ) );

		$this->assertNull( FlowRoutines::next_run( $deleted ) );
		$this->assertFalse( ( new Flows() )->get_flow_scheduling( $deleted )['enabled'] );
		$this->assertNotNull( FlowRoutines::next_run( $kept ) );
	}

	public function test_deleteAgent_not_found(): void {
		$result = AgentAbilities::deleteAgent( array( 'agent_slug' => 'ghost-bot' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'not found', $result->get_error_message() );
	}

	public function test_createAgent_bootstraps_owner_access(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'access-bot',
				'owner_id'   => $this->admin_id,
			)
		);

		$access_repo = new \DataMachine\Core\Database\Agents\AgentAccess();
		$has_access  = $access_repo->user_can_access( $created['agent_id'], $this->admin_id, 'admin' );

		$this->assertTrue( $has_access );
	}

	public function test_listAgents_returns_all(): void {
		AgentAbilities::createAgent(
			array(
				'agent_slug' => 'list-test-a',
				'owner_id'   => $this->admin_id,
			)
		);
		AgentAbilities::createAgent(
			array(
				'agent_slug' => 'list-test-b',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::listAgents( array() );

		$this->assertTrue( $result['success'] );
		$slugs = array_column( $result['agents'], 'agent_slug' );
		$this->assertContains( 'list-test-a', $slugs );
		$this->assertContains( 'list-test-b', $slugs );
	}

	public function test_createAgent_name_defaults_to_slug(): void {
		$result = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'no-name-bot',
				'owner_id'   => $this->admin_id,
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'no-name-bot', $result['agent_name'] );
	}

	// --- updateAgent tests ---

	public function test_updateAgent_name(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'rename-me',
				'agent_name' => 'Old Name',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::updateAgent(
			array(
				'agent_id'   => $created['agent_id'],
				'agent_name' => 'New Name',
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'New Name', $result['agent']['agent_name'] );
	}

	public function test_updateAgent_accepts_agent_slug_alias(): void {
		AgentAbilities::createAgent(
			array(
				'agent_slug' => 'slug-update-bot',
				'agent_name' => 'Old Slug Name',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::updateAgent(
			array(
				'agent'      => 'slug-update-bot',
				'agent_name' => 'New Slug Name',
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'New Slug Name', $result['agent']['agent_name'] );
	}

	public function test_updateAgent_config(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'config-bot',
				'owner_id'   => $this->admin_id,
				'config'     => array( 'default_provider' => 'anthropic' ),
			)
		);

		$result = AgentAbilities::updateAgent(
			array(
				'agent_id'     => $created['agent_id'],
				'agent_config' => array( 'default_provider' => 'openai', 'default_model' => 'gpt-4o' ),
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'openai', $result['agent']['agent_config']['default_provider'] );
		$this->assertSame( 'gpt-4o', $result['agent']['agent_config']['default_model'] );
	}

	public function test_updateAgent_changes_only_the_tool_limits(): void {
		$kept = array( 'model' => 'x', 'datamachine_subagent' => array( 'tool_policy' => array( 'mode' => 'deny', 'tools' => array( 'old' ) ) ) );
		AgentAbilities::createAgent( array( 'agent_slug' => 'limited', 'owner_id' => $this->admin_id, 'config' => $kept ) );
		$set  = static fn( $policy ) => AgentAbilities::updateAgent( array( 'agent' => 'limited', 'tool_policy' => $policy ) );
		$read = array( 'mode' => 'allow', 'tools' => array( 'read' ), 'categories' => array( 'readonly' ) );

		$config = $set( $read )['agent']['agent_config'];
		$this->assertSame( array( 'x', $read, $read ), array( $config['model'], $config['tool_policy'], $config['datamachine_subagent']['tool_policy'] ) );

		// A limit that can't be read would leave the agent without any.
		foreach ( array( 'read', array( 'tools' => array( 'read' ) ), array( 'mode' => 'allow', 'tools' => 'read' ) ) as $invalid ) {
			$this->assertSame( 'invalid_agent_tool_policy', $set( $invalid )->get_error_code() );
		}
		$this->assertSame( $read, AgentAbilities::getAgent( array( 'agent' => 'limited' ) )['agent']['agent_config']['tool_policy'] );

		$config = $set( array() )['agent']['agent_config'];
		$this->assertSame( 'x', $config['model'] );
		$this->assertArrayNotHasKey( 'tool_policy', $config );
	}

	public function test_updateAgent_multiple_fields(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'multi-update-bot',
				'agent_name' => 'Before',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::updateAgent(
			array(
				'agent_id'     => $created['agent_id'],
				'agent_name'   => 'After',
				'agent_config' => array( 'default_provider' => 'anthropic' ),
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'After', $result['agent']['agent_name'] );
		$this->assertSame( 'anthropic', $result['agent']['agent_config']['default_provider'] );
	}

	public function test_updateAgent_requires_agent_identity(): void {
		$result = AgentAbilities::updateAgent( array( 'agent_name' => 'Orphan' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'Agent identity', $result->get_error_message() );
	}

	public function test_exportAgent_accepts_agent_slug_alias(): void {
		AgentAbilities::createAgent(
			array(
				'agent_slug' => 'slug-export-bot',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::exportAgent(
			array(
				'agent'       => 'slug-export-bot',
				'destination' => sys_get_temp_dir() . '/datamachine-slug-export-bot-' . wp_generate_uuid4(),
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'slug-export-bot', $result['agent_slug'] );
	}

	public function test_updateAgent_rejects_not_found(): void {
		$result = AgentAbilities::updateAgent(
			array(
				'agent_id'   => 999999,
				'agent_name' => 'Ghost',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'not found', $result->get_error_message() );
	}

	public function test_updateAgent_rejects_empty_name(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'empty-name-bot',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::updateAgent(
			array(
				'agent_id'   => $created['agent_id'],
				'agent_name' => '',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'empty', $result->get_error_message() );
	}

	public function test_updateAgent_rejects_no_fields(): void {
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'no-fields-bot',
				'owner_id'   => $this->admin_id,
			)
		);

		$result = AgentAbilities::updateAgent(
			array( 'agent_id' => $created['agent_id'] )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'No fields', $result->get_error_message() );
	}
}
