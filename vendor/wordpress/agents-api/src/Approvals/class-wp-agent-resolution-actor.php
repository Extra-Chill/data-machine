<?php
/**
 * Authenticated pending-action resolution provenance.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Approvals;

use AgentsAPI\AI\WP_Agent_Execution_Principal;

defined( 'ABSPATH' ) || exit;

/** Immutable audit snapshot of the execution principal at resolution time. */
final class WP_Agent_Resolution_Actor {

	public const WORDPRESS_USER_AGENT_ID = '__wordpress_user__';

	private function __construct(
		public readonly ?string $actor_type,
		public readonly ?string $actor_key,
		public readonly string $auth_source,
		public readonly int $acting_user_id,
		public readonly ?string $effective_agent_id,
		public readonly bool $autonomous,
		public readonly string $request_context,
		public readonly string $resolved_at,
		public readonly bool $automatic = false,
	) {}

	/**
	 * Snapshot a trusted execution principal, never a principal from ability input.
	 *
	 * The explicit turn actor takes precedence over the canonical owner. Do not
	 * use the implicit user turn actor for tokens: a represented user did not
	 * necessarily take the action. The type/key pair is null if neither an
	 * explicit actor nor a canonical owner is known.
	 *
	 * @param WP_Agent_Execution_Principal $principal Authenticated execution principal.
	 */
	public static function from_principal( WP_Agent_Execution_Principal $principal ): self {
		$identity = null !== $principal->actor_type ? $principal->turn_actor() : $principal->conversation_owner();

		return new self(
			$identity['type'] ?? null,
			$identity['key'] ?? null,
			$principal->auth_source,
			$principal->acting_user_id,
			self::WORDPRESS_USER_AGENT_ID === $principal->effective_agent_id ? null : $principal->effective_agent_id,
			$principal->is_autonomous_execution(),
			$principal->request_context,
			gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * A person whose approval mode decides for them.
	 *
	 * @param int $user_id Person.
	 */
	public static function automatic( int $user_id ): self {
		return new self(
			WP_Agent_Execution_Principal::OWNER_TYPE_USER,
			(string) $user_id,
			WP_Agent_Execution_Principal::AUTH_SOURCE_USER,
			$user_id,
			null,
			false,
			WP_Agent_Execution_Principal::REQUEST_CONTEXT_RUNTIME,
			gmdate( 'Y-m-d\TH:i:s\Z' ),
			true,
		);
	}

	/**
	 * Export provenance for private audit storage, not public display.
	 *
	 * @return array{actor_type:?string,actor_key:?string,auth_source:string,acting_user_id:int,effective_agent_id:?string,autonomous:bool,request_context:string,resolved_at:string,automatic:bool}
	 */
	public function to_array(): array {
		return array(
			'actor_type'         => $this->actor_type,
			'actor_key'          => $this->actor_key,
			'auth_source'        => $this->auth_source,
			'acting_user_id'     => $this->acting_user_id,
			'effective_agent_id' => $this->effective_agent_id,
			'autonomous'         => $this->autonomous,
			'request_context'    => $this->request_context,
			'resolved_at'        => $this->resolved_at,
			'automatic'          => $this->automatic,
		);
	}
}
