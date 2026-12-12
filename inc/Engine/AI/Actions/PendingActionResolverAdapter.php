<?php
/**
 * Agents API adapter for Data Machine pending-action resolution.
 *
 * @package DataMachine\Engine\AI\Actions
 */

namespace DataMachine\Engine\AI\Actions;

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Resolver;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;

defined( 'ABSPATH' ) || exit;

/**
 * Implements the generic Agents API resolver contract through Data Machine's
 * concrete resolver implementation.
 */
final class PendingActionResolverAdapter implements WP_Agent_Pending_Action_Resolver {

	/**
	 * Resolve a pending action by identifier.
	 *
	 * @param string           $pending_action_id Stable pending-action identifier.
	 * @param WP_Agent_Approval_Decision $decision          Accepted/rejected decision.
	 * @param WP_Agent_Resolution_Actor $actor Authenticated resolver provenance.
	 * @param array            $payload           Fresh resolver payload.
	 * @param array            $context           Optional caller context.
	 * @return mixed
	 */
	public function resolve_pending_action( string $pending_action_id, WP_Agent_Approval_Decision $decision, WP_Agent_Resolution_Actor $actor, array $payload = array(), array $context = array() ): mixed {
		$result = ResolvePendingActionAbility::resolve_with_datamachine_handlers(
			array(
				'action_id' => $pending_action_id,
				'decision'  => $decision->value(),
				'payload'   => $payload,
				'context'   => $context,
			),
			$actor
		);

		if ( false === ( $result['success'] ?? null ) ) {
			$data = array_filter(
				array(
					'status'    => 400,
					'action_id' => $result['action_id'] ?? $pending_action_id,
					'kind'      => $result['kind'] ?? null,
				),
				static fn( $value ): bool => null !== $value
			);

			return new \WP_Error(
				'pending_action_resolution_failed',
				(string) ( $result['error'] ?? 'Pending action resolution failed.' ),
				$data
			);
		}

		return $result;
	}
}
