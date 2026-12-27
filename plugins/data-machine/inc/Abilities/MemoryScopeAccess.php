<?php
/**
 * Memory scope access checks.
 *
 * Shared by the agent-memory, daily-memory, and injectable-memory abilities so
 * every memory surface applies the same user/agent rules as the agent-file
 * abilities.
 *
 * @package DataMachine\Abilities
 */

namespace DataMachine\Abilities;

defined( 'ABSPATH' ) || exit;

final class MemoryScopeAccess {

	/**
	 * Whether the acting principal may address any user's or agent's memory.
	 *
	 * True for administrators, trusted runtimes, and agents acting for an
	 * administrator whose token carries agent management.
	 *
	 * @return bool
	 */
	public static function is_operator(): bool {
		if ( PermissionHelper::has_privileged_resource_access( 'manage_agents' ) ) {
			return true;
		}

		if ( ! PermissionHelper::in_agent_context() || ! PermissionHelper::can( 'manage_agents' ) ) {
			return false;
		}

		$user_id = PermissionHelper::acting_user_id();
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}

	/**
	 * Whether the acting principal may address a user/agent memory scope.
	 *
	 * @param int    $user_id      Addressed user, or 0 when none was named.
	 * @param int    $agent_id     Addressed agent, or 0 when none was named.
	 * @param string $minimum_role Minimum agent access role.
	 * @return bool
	 */
	public static function can_access( int $user_id, int $agent_id, string $minimum_role = 'viewer' ): bool {
		if ( self::is_operator() ) {
			return true;
		}

		if ( $user_id > 0 && PermissionHelper::acting_user_id() !== $user_id ) {
			return false;
		}

		return $agent_id <= 0 || PermissionHelper::can_access_agent( $agent_id, $minimum_role );
	}
}
