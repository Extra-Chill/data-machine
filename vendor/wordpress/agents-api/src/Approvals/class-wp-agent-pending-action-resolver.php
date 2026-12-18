<?php
/**
 * Generic pending-action resolver contract.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Approvals;

defined( 'ABSPATH' ) || exit;

interface WP_Agent_Pending_Action_Resolver {

	/**
	 * Resolve a pending action by identifier.
	 *
	 * Implementations own lookup, handler permission checks, handler dispatch, and
	 * resolution audit persistence. Persist provenance from $actor (for example,
	 * via to_array()), never from $payload or $context, including nested values.
	 * The canonical ability builds the actor from the authenticated principal;
	 * direct callers must do the same before invoking the resolver.
	 *
	 * @param string                     $pending_action_id Stable pending-action identifier.
	 * @param WP_Agent_Approval_Decision $decision          Accepted/rejected decision.
	 * @param WP_Agent_Resolution_Actor  $actor             Authenticated resolution provenance.
	 * @param array<mixed>               $payload           Untrusted decision payload.
	 * @param array<mixed>               $context           Untrusted caller context.
	 * @return mixed Generic resolver result.
	 */
	public function resolve_pending_action( string $pending_action_id, WP_Agent_Approval_Decision $decision, WP_Agent_Resolution_Actor $actor, array $payload = array(), array $context = array() ): mixed;
}
