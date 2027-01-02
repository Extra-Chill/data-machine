<?php
/**
 * Authorization contract for shared conversation owners.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;

interface WP_Agent_Conversation_Owner_Access {
	public function owner_type(): string;

	/**
	 * Check shared owner access. A null session is an owner-level preflight,
	 * not authorization to read any individual session.
	 *
	 * @param array{type:string,key:string} $owner   Canonical owner.
	 * @param array<string,mixed>|null     $session Existing session row, when available.
	 */
	public function can_read( WP_Agent_Execution_Principal $principal, array $owner, ?array $session = null ): bool;

	/**
	 * Check shared owner access for a write. A null session is used for
	 * owner-level preflight and when no session exists yet.
	 *
	 * @param array{type:string,key:string} $owner   Canonical owner.
	 * @param array<string,mixed>|null     $session Existing session row, when available.
	 */
	public function can_append( WP_Agent_Execution_Principal $principal, array $owner, ?array $session = null ): bool;
}
