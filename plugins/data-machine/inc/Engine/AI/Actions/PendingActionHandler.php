<?php
/**
 * Pending-action handler built from callbacks.
 *
 * @package DataMachine\Engine\AI\Actions
 */

namespace DataMachine\Engine\AI\Actions;

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Handler;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt;

defined( 'ABSPATH' ) || exit;

/**
 * Handler for one action kind, registered on `wp_agent_pending_action_handlers`.
 *
 * Accepting an action uses its receipt before anything else, so the apply
 * callback only ever runs with the approved input, once. Rejecting does nothing.
 */
final class PendingActionHandler implements WP_Agent_Pending_Action_Handler {

	/** @var callable(array<string,mixed>,WP_Agent_Pending_Action,string):mixed */
	private $apply;

	/** @var (callable(WP_Agent_Pending_Action,WP_Agent_Approval_Decision):bool)|null */
	private $can_resolve;

	/**
	 * @param callable      $apply       Receives the approved input, the action, and the resolver principal.
	 * @param callable|null $can_resolve Receives the action and the decision. Returns whether the caller may make it. Null adds no check.
	 */
	public function __construct( callable $apply, ?callable $can_resolve = null ) {
		$this->apply       = $apply;
		$this->can_resolve = $can_resolve;
	}

	/** {@inheritDoc} */
	public function can_resolve_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): bool {
		unset( $payload, $context );
		return null === $this->can_resolve || true === ( $this->can_resolve )( $action, $decision );
	}

	/** {@inheritDoc} */
	public function handle_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): mixed {
		unset( $payload );
		if ( ! $decision->is_accepted() ) {
			return null;
		}

		$input   = $action->get_apply_input();
		$receipt = $context['receipt'] ?? null;
		if ( ! is_array( $input ) || ! $receipt instanceof WP_Agent_Pending_Action_Receipt || ! $receipt->consume( $action->get_kind(), $input ) ) {
			return new \WP_Error( 'datamachine_pending_action_not_approved', 'This operation needs an unused approval for exactly this input.', array( 'status' => 403 ) );
		}

		return ( $this->apply )( $input, $action, $receipt->resolver );
	}
}
