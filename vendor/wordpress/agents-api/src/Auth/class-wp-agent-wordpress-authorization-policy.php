<?php
/**
 * WP_Agent_WordPress_Authorization_Policy implementation.
 *
 * @package AgentsAPI
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_Agent_WordPress_Authorization_Policy' ) ) {
	/**
	 * Default authorization policy that composes token ceilings with WordPress caps.
	 */
	final class WP_Agent_WordPress_Authorization_Policy implements WP_Agent_Authorization_Policy {

		/**
		 * @param WP_Agent_Access_Store|null $access_store     Optional access-grant store.
		 * @param callable|null                       $user_can_callback Optional user capability checker for tests/hosts.
		 */
		public function __construct(
			private readonly ?WP_Agent_Access_Store $access_store = null,
			private $user_can_callback = null,
		) {}

		/**
		 * Check whether a principal can use a WordPress capability.
		 *
		 * @param AgentsAPI\AI\WP_Agent_Execution_Principal $principal  Execution principal.
		 * @param string                               $capability Required WordPress capability.
		 * @param array<string,mixed>                  $context    Host-owned authorization context.
		 */
		public function can( AgentsAPI\AI\WP_Agent_Execution_Principal $principal, string $capability, array $context = array() ): bool {
			$capability = trim( $capability );
			if ( '' === $capability ) {
				return false;
			}

			$ceiling = $context['capability_ceiling'] ?? $principal->capability_ceiling;
			if ( is_array( $ceiling ) ) {
				$ceiling = WP_Agent_Capability_Ceiling::from_array( $this->string_keyed_array( $ceiling ) );
			}

			// When the ceiling is derived from the principal (no explicit host
			// override in context), resolve it through the autonomous capability
			// policy so the documented deny-by-default ceiling for autonomous
			// principals is actually enforced at this shared boundary.
			// resolve_ceiling fails closed: it returns any host-shaped ceiling
			// untouched and only substitutes the read-only safe-default ceiling for
			// autonomous principals lacking explicit shaping — mirroring the
			// class_exists guard in WP_Agent_Execution_Principal::is_autonomous_execution().
			if (
				( ! array_key_exists( 'capability_ceiling', $context ) || null === $context['capability_ceiling'] )
				&& class_exists( 'WP_Agent_Autonomous_Capability_Policy' )
			) {
				$ceiling = WP_Agent_Autonomous_Capability_Policy::resolve_ceiling( $principal );
			}

			if ( $ceiling instanceof WP_Agent_Capability_Ceiling && ! $ceiling->allows_capability( $capability ) ) {
				return false;
			}

			$user_id = $ceiling instanceof WP_Agent_Capability_Ceiling ? $ceiling->user_id : $principal->acting_user_id;
			if ( $user_id <= 0 ) {
				return false;
			}

			return $this->user_can( $user_id, $capability );
		}

		/**
		 * Check whether a principal can access an agent at a minimum role.
		 *
		 * The store-derived decision — including the effective-agent
		 * short-circuit — is wrapped in the {@see 'wp_agent_can_access_agent'}
		 * filter so hosts can tighten as well as widen access without
		 * materializing grant rows.
		 *
		 * @param AgentsAPI\AI\WP_Agent_Execution_Principal $principal    Execution principal.
		 * @param string                               $agent_id     Agent identifier.
		 * @param string                               $minimum_role Minimum access role.
		 * @param array<string,mixed>                  $context      Host-owned authorization context.
		 */
		public function can_access_agent( AgentsAPI\AI\WP_Agent_Execution_Principal $principal, string $agent_id, string $minimum_role = WP_Agent_Access_Grant::ROLE_VIEWER, array $context = array() ): bool {
			if ( '' === trim( $agent_id ) || ! WP_Agent_Access_Grant::is_valid_role( $minimum_role ) ) {
				return false;
			}

			$allowed = $this->resolve_default_access_decision( $principal, $agent_id, $minimum_role, $context );

			if ( function_exists( 'apply_filters' ) ) {
				/**
				 * Filters the final agent access decision.
				 *
				 * Hosts that derive access from live state (capabilities, roles,
				 * memberships) can grant or deny access without materializing
				 * grant rows. The filter wraps the store-derived decision —
				 * including the effective-agent short-circuit — so hosts can
				 * tighten as well as widen access.
				 *
				 * @param bool                                       $allowed      Default store-derived decision.
				 * @param AgentsAPI\AI\WP_Agent_Execution_Principal  $principal    Execution principal.
				 * @param string                                     $agent_id     Agent identifier.
				 * @param string                                     $minimum_role Minimum access role.
				 * @param array<string,mixed>                        $context      Host-owned authorization context.
				 */
				$allowed = (bool) apply_filters( 'wp_agent_can_access_agent', $allowed, $principal, $agent_id, $minimum_role, $context );
			}

			return $allowed;
		}

		/**
		 * Resolve the default (store-derived) access decision before host filtering.
		 *
		 * Includes the effective-agent short-circuit so the host filter can
		 * tighten as well as widen the decision. Pass `include_effective_agent`
		 * as false in the context to skip it, so an agent needs a grant on itself.
		 *
		 * @param AgentsAPI\AI\WP_Agent_Execution_Principal $principal    Execution principal.
		 * @param string                                     $agent_id     Agent identifier.
		 * @param string                                     $minimum_role Minimum access role.
		 * @param array<string,mixed>                        $context      Host-owned authorization context.
		 */
		private function resolve_default_access_decision( AgentsAPI\AI\WP_Agent_Execution_Principal $principal, string $agent_id, string $minimum_role, array $context ): bool {
			if ( $principal->effective_agent_id === $agent_id && false !== ( $context['include_effective_agent'] ?? true ) ) {
				return true;
			}

			if ( $this->has_access_to_all_agents( $principal, $agent_id, $minimum_role ) ) {
				return true;
			}

			$access_store = $context['access_store'] ?? $this->access_store;
			if ( ! $access_store instanceof WP_Agent_Access_Store ) {
				return false;
			}

			if ( $principal->acting_user_id > 0 ) {
				$grant = $access_store->get_access( $agent_id, $principal->acting_user_id, $principal->workspace_id );
				if ( $grant instanceof WP_Agent_Access_Grant && $grant->role_meets( $minimum_role ) ) {
					return true;
				}
			}

			if ( $access_store instanceof WP_Agent_Principal_Access_Store ) {
				foreach ( WP_Agent_Access::access_principals_for( $principal, $context ) as $access_principal ) {
					$grant = $access_store->get_access_for_principal( $agent_id, $access_principal, $principal->workspace_id );
					if ( $grant instanceof WP_Agent_Access_Grant && $grant->role_meets( $minimum_role ) ) {
						return true;
					}
				}
			}

			return false;
		}

		/**
		 * Whether access to all agents covers this one. It gives the operator role on
		 * agents people can chat with, and like a grant without a workspace, applies outside workspaces.
		 *
		 * @param AgentsAPI\AI\WP_Agent_Execution_Principal $principal    Execution principal.
		 * @param string                                     $agent_id     Agent identifier.
		 * @param string                                     $minimum_role Minimum access role.
		 */
		private function has_access_to_all_agents( AgentsAPI\AI\WP_Agent_Execution_Principal $principal, string $agent_id, string $minimum_role ): bool {
			return WP_Agent_Access_Grant::ROLE_ADMIN !== $minimum_role
				&& null === $principal->workspace_id
				&& WP_Agent_Access::has_all_agents( $principal->acting_user_id )
				&& true === wp_get_agent( $agent_id )?->is_human_facing();
		}

		/**
		 * Run the configured WordPress capability check.
		 */
		private function user_can( int $user_id, string $capability ): bool {
			if ( null !== $this->user_can_callback ) {
				return (bool) call_user_func( $this->user_can_callback, $user_id, $capability );
			}

			return function_exists( 'user_can' ) && user_can( $user_id, $capability );
		}

		/**
		 * @param array<mixed,mixed> $value Raw array.
		 * @return array<string,mixed>
		 */
		private function string_keyed_array( array $value ): array {
			$result = array();
			foreach ( $value as $key => $item ) {
				if ( is_string( $key ) ) {
					$result[ $key ] = $item;
				}
			}

			return $result;
		}
	}
}
