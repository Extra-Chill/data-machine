<?php
/**
 * Self-Service Agent Creation Tests
 *
 * Coverage for the non-admin self-service `createAgent` code path introduced
 * by #919 Phase 1. These tests lock in the behavior every downstream
 * subsystem depends on:
 *
 * - `datamachine_create_own_agent` gate: non-admins can create, but only
 *   for themselves (owner_id is force-rewritten to the acting user).
 * - Per-user limit of 1 agent for non-admins.
 * - Owner access is bootstrapped on the access table.
 *
 * @package DataMachine\Tests\Unit\Abilities
 * @since 0.70.x
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\AgentAbilities;
use DataMachine\Core\Database\Agents\AgentAccess;
use WP_UnitTestCase;

class SelfServiceAgentCreationTest extends WP_UnitTestCase {

	private int $admin_id;
	private int $subscriber_id;
	private int $author_id;
	private int $other_user_id;

	public function set_up(): void {
		parent::set_up();
		datamachine_register_capabilities();

		$this->admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->author_id     = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->other_user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	public function tear_down(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "DELETE FROM {$wpdb->base_prefix}datamachine_agents" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "DELETE FROM {$wpdb->base_prefix}datamachine_agent_access" );

		parent::tear_down();
	}

	// ---------------------------------------------------------------
	// Self-only ownership enforcement
	// ---------------------------------------------------------------

	/**
	 * Non-admin explicit owner_id input must be ignored; acting user wins.
	 * Prevents a subscriber from provisioning an agent owned by someone else.
	 */
	public function test_non_admin_cannot_create_agent_for_another_user(): void {
		wp_set_current_user( $this->subscriber_id );

		$result = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'sneaky-bot',
				'owner_id'   => $this->other_user_id, // Attempt to impersonate.
			)
		);

		$this->assertTrue( $result['success'], 'Creation should succeed — just owner override.' );
		$this->assertSame(
			$this->subscriber_id,
			(int) $result['owner_id'],
			'owner_id must be force-rewritten to the acting user for non-admins'
		);
	}

	public function test_non_admin_agent_is_not_publicly_listed(): void {
		wp_set_current_user( $this->subscriber_id );

		AgentAbilities::createAgent( array( 'agent_slug' => 'member-bot', 'config' => array( 'human_facing' => true ) ) );

		$this->assertFalse( ( new \WP_Agent( 'member-bot', array( 'label' => 'Member' ) ) )->is_human_facing() );
	}

	public function test_admin_can_create_agent_for_another_user(): void {
		wp_set_current_user( $this->admin_id );

		$result = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'admin-provisioned',
				'owner_id'   => $this->other_user_id,
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame(
			$this->other_user_id,
			(int) $result['owner_id'],
			'Admin-provisioned agents retain the specified owner'
		);
	}

	// ---------------------------------------------------------------
	// Per-user agent limit
	// ---------------------------------------------------------------

	/**
	 * Default limit is 1 agent per non-admin user. The second creation
	 * attempt must be rejected with a descriptive error that surfaces the
	 * existing agent's name.
	 */
	public function test_non_admin_default_limit_is_one_agent(): void {
		wp_set_current_user( $this->subscriber_id );

		$first = AgentAbilities::createAgent( array( 'agent_slug' => 'first-bot' ) );
		$this->assertTrue( $first['success'] );

		$second = AgentAbilities::createAgent( array( 'agent_slug' => 'second-bot' ) );
		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertStringContainsString( 'already have an agent', $second->get_error_message() );
		$this->assertStringContainsString( 'first-bot', $second->get_error_message() );
	}

	/**
	 * Admins are not subject to the per-user limit and can create
	 * unlimited agents.
	 */
	public function test_admin_not_subject_to_per_user_limit(): void {
		wp_set_current_user( $this->admin_id );

		for ( $i = 0; $i < 5; $i++ ) {
			$result = AgentAbilities::createAgent(
				array(
					'agent_slug' => "admin-bot-{$i}",
					'owner_id'   => $this->admin_id,
				)
			);
			$this->assertTrue( $result['success'], "Admin creation #{$i} should succeed" );
		}
	}

	// ---------------------------------------------------------------
	// Owner access bootstrap
	// ---------------------------------------------------------------

	/**
	 * On successful self-service creation the owner receives an explicit
	 * 'admin' access grant. Downstream code that walks `agent_access` (e.g.
	 * multi-agent UI, permission helpers) can rely on this row existing
	 * without needing a fallback to `datamachine_agents.owner_id`.
	 */
	public function test_self_service_creation_bootstraps_owner_access(): void {
		wp_set_current_user( $this->subscriber_id );

		$result = AgentAbilities::createAgent( array( 'agent_slug' => 'my-bot' ) );
		$this->assertTrue( $result['success'] );

		$access_repo = new AgentAccess();
		$grant       = $access_repo->get_access( (string) (int) $result['agent_id'], $this->subscriber_id );

		$this->assertNotNull( $grant, 'Owner access row must exist after self-service creation' );
		$this->assertSame( 'admin', $grant->role );
	}

	// ---------------------------------------------------------------
	// Action hook contract
	// ---------------------------------------------------------------

	// ---------------------------------------------------------------
	// Author role (has create_own_agent) — sanity check
	// ---------------------------------------------------------------

	public function test_author_can_create_own_agent(): void {
		wp_set_current_user( $this->author_id );

		$result = AgentAbilities::createAgent( array( 'agent_slug' => 'author-bot' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( $this->author_id, (int) $result['owner_id'] );
	}
}
