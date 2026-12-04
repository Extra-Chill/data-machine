<?php
/**
 * Coverage for #4263: a team seat writing its own principal memory
 * (USER_MEMORY.md) through a user-authenticated call, with no execution
 * principal and no agent_id, resolves the agent it can access instead of
 * failing with principal_memory_scope_unavailable.
 *
 * @package DataMachine\Tests\Unit\Abilities
 * @see https://github.com/Extra-Chill/data-machine/issues/4263
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\AgentMemoryAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\AgentAccess;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\FilesRepository\DirectoryManager;
use WP_UnitTestCase;

class PrincipalMemoryAgentResolutionTest extends WP_UnitTestCase {

	private int $operator_id;
	private int $seat_id;
	private int $other_user_id;

	/** @var int[] */
	private array $agent_ids = array();

	public function set_up(): void {
		parent::set_up();
		PermissionHelper::clear_agent_context();
		DirectoryManager::reset_default_agent_user_id_cache();

		$this->operator_id   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->seat_id       = $this->makeSeat();
		$this->other_user_id = $this->makeSeat();
	}

	public function tear_down(): void {
		$dm = new DirectoryManager();
		foreach ( array( $this->seat_id, $this->other_user_id ) as $user_id ) {
			foreach ( $this->agent_ids as $agent_id ) {
				$file = trailingslashit( $dm->get_principal_directory( $user_id, $agent_id ) ) . 'USER_MEMORY.md';
				if ( file_exists( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}

		PermissionHelper::clear_agent_context();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_team_seat_writes_own_user_memory_without_agent_id(): void {
		$agent_id = $this->makeAgent( 'seat-shared-' . wp_generate_password( 6, false ), $this->operator_id );
		$this->grant( $agent_id, $this->seat_id );
		wp_set_current_user( $this->seat_id );

		$input = array(
			'user_id' => $this->seat_id,
			'file'    => 'USER_MEMORY.md',
			'section' => 'Preferences',
			'content' => 'Prefers short answers.',
			'mode'    => 'set',
		);

		$this->assertTrue( AgentMemoryAbilities::checkMemoryPermission( $input ) );
		$this->assertSame( $agent_id, AgentMemoryAbilities::resolveUserAgentId( $this->seat_id ) );

		$written = AgentMemoryAbilities::updateMemory( $input );
		$this->assertIsArray( $written, is_wp_error( $written ) ? $written->get_error_code() . ': ' . $written->get_error_message() : '' );
		$this->assertTrue( $written['success'] );

		$read = AgentMemoryAbilities::getMemory(
			array(
				'file'    => 'USER_MEMORY.md',
				'section' => 'Preferences',
			)
		);
		$this->assertIsArray( $read );
		$this->assertStringContainsString( 'Prefers short answers.', (string) wp_json_encode( $read ) );

		$file = trailingslashit( ( new DirectoryManager() )->get_principal_directory( $this->seat_id, $agent_id ) ) . 'USER_MEMORY.md';
		$this->assertFileExists( $file );
	}

	public function test_team_seat_cannot_write_another_users_memory(): void {
		$agent_id = $this->makeAgent( 'seat-shared-' . wp_generate_password( 6, false ), $this->operator_id );
		$this->grant( $agent_id, $this->seat_id );
		$this->grant( $agent_id, $this->other_user_id );
		wp_set_current_user( $this->seat_id );

		$input = array(
			'user_id' => $this->other_user_id,
			'file'    => 'USER_MEMORY.md',
			'section' => 'Preferences',
			'content' => 'Not yours.',
			'mode'    => 'set',
		);

		$this->assertFalse( AgentMemoryAbilities::checkMemoryPermission( $input ) );
		$result = AgentMemoryAbilities::updateMemory( $input );
		$this->assertWPError( $result );
		$this->assertSame( 'memory_user_scope_mismatch', $result->get_error_code() );
	}

	public function test_seat_without_accessible_agent_still_gets_scope_error(): void {
		$this->makeAgent( 'not-granted-' . wp_generate_password( 6, false ), $this->operator_id );
		wp_set_current_user( $this->seat_id );

		$result = AgentMemoryAbilities::updateMemory(
			array(
				'file'    => 'USER_MEMORY.md',
				'section' => 'Preferences',
				'content' => 'x',
				'mode'    => 'set',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'principal_memory_scope_unavailable', $result->get_error_code() );
		$this->assertStringContainsString( 'agent_id', $result->get_error_message() );
	}

	public function test_seat_cannot_name_an_agent_it_cannot_access(): void {
		$granted     = $this->makeAgent( 'granted-' . wp_generate_password( 6, false ), $this->operator_id );
		$not_granted = $this->makeAgent( 'not-granted-' . wp_generate_password( 6, false ), $this->operator_id );
		$this->grant( $granted, $this->seat_id );
		wp_set_current_user( $this->seat_id );

		$result = AgentMemoryAbilities::updateMemory(
			array(
				'agent_id' => $not_granted,
				'file'     => 'USER_MEMORY.md',
				'section'  => 'Preferences',
				'content'  => 'x',
				'mode'     => 'set',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'memory_agent_access_denied', $result->get_error_code() );
	}

	public function test_several_accessible_agents_prefer_the_default_agent(): void {
		$default_owner = DirectoryManager::get_default_agent_user_id();
		$default_agent = ( new Agents() )->get_by_owner_id( $default_owner );
		$default_id    = null !== $default_agent
			? (int) $default_agent['agent_id']
			: $this->makeAgent( 'default-' . wp_generate_password( 6, false ), $default_owner );
		$this->agent_ids[] = $default_id;
		$other_id          = $this->makeAgent( 'zz-other-' . wp_generate_password( 6, false ), $this->operator_id );
		$this->grant( $other_id, $this->seat_id );
		$this->grant( $default_id, $this->seat_id );

		$this->assertSame( $default_id, AgentMemoryAbilities::resolveUserAgentId( $this->seat_id ) );

		// Without access to the default agent, several grants are ambiguous.
		( new AgentAccess() )->revoke_access( (string) $default_id, $this->seat_id );
		$extra_id = $this->makeAgent( 'zz-extra-' . wp_generate_password( 6, false ), $this->operator_id );
		$this->grant( $extra_id, $this->seat_id );

		$ambiguous = AgentMemoryAbilities::resolveUserAgentId( $this->seat_id );
		$this->assertWPError( $ambiguous );
		$this->assertSame( 'principal_memory_scope_unavailable', $ambiguous->get_error_code() );
		$this->assertStringContainsString( 'Pass agent_id', $ambiguous->get_error_message() );
	}

	private function makeSeat(): int {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $user_id )->add_cap( 'datamachine_use_tools' );
		return $user_id;
	}

	private function makeAgent( string $slug, int $owner_id ): int {
		$agent_id = ( new Agents() )->create_if_missing( $slug, $slug, $owner_id );
		$this->assertGreaterThan( 0, $agent_id );
		$this->agent_ids[] = $agent_id;
		return $agent_id;
	}

	private function grant( int $agent_id, int $user_id ): void {
		( new AgentAccess() )->grant_access( new \WP_Agent_Access_Grant( (string) $agent_id, $user_id, \WP_Agent_Access_Grant::ROLE_OPERATOR ) );
	}
}
