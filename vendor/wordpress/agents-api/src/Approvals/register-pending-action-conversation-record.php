<?php
/**
 * Records decisions on pending actions in the conversation they were raised in.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Approvals;

use AgentsAPI\AI\WP_Agent_Message;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Events;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_row_owner;

defined( 'ABSPATH' ) || exit;

const AGENTS_PENDING_ACTION_RECORD_HOOK = 'agents_api_record_pending_action_decision';

add_action(
	'wp_agent_pending_action_resolved',
	static fn( WP_Agent_Pending_Action $action ) => agents_pending_action_record_decision( $action->get_action_id() )
);
add_action( AGENTS_PENDING_ACTION_RECORD_HOOK, __NAMESPACE__ . '\\agents_pending_action_record_decision', 10, 2 );

/**
 * Save a decision as a message from the person who made it, so everyone in the conversation, and
 * the agent on its next turn, reads what was decided and by whom. It starts no turn.
 *
 * A conversation can't be written to while an agent is answering in it, so this tries again later.
 *
 * @param string $action_id Decided action.
 * @param int    $attempt   Which try this is.
 */
function agents_pending_action_record_decision( string $action_id, int $attempt = 1 ): void {
	$store  = agents_get_pending_action_store();
	$action = $store instanceof WP_Agent_Table_Pending_Action_Store ? $store->get( $action_id, true ) : null;
	if ( null === $action || ! preg_match( '/^user:([1-9]\d*)$/D', (string) $action->get_resolver(), $person ) ) {
		return;
	}
	// Nobody was asked, and the agent already has the result.
	$actor = $action->get_resolution_metadata()['actor'] ?? null;
	if ( is_array( $actor ) && true === ( $actor['automatic'] ?? null ) ) {
		return;
	}
	$session_id = (string) $action->get_session_id();
	$sessions   = '' === $session_id ? null : WP_Agent_Conversation_Sessions::get_store();
	$session    = $sessions?->get_session( $session_id, false );
	if ( null === $sessions || null === $session ) {
		return;
	}

	$status = $action->get_status();
	if ( WP_Agent_Pending_Action_Status::REJECTED === $status ) {
		/* translators: %s: what an agent asked to do. */
		$text = sprintf( __( 'Declined: %s', 'agents-api' ), $action->get_summary() );
	} elseif ( WP_Agent_Pending_Action_Status::FAILED === $status ) {
		/* translators: 1: what an agent asked to do. 2: why it failed. */
		$text = sprintf( __( 'Approved, but it failed: %1$s (%2$s)', 'agents-api' ), $action->get_summary(), (string) $action->get_resolution_error() );
	} else {
		/* translators: %s: what an agent asked to do. */
		$text = sprintf( __( 'Approved: %s', 'agents-api' ), $action->get_summary() );
	}
	$message       = WP_Agent_Message::with_turn_author( WP_Agent_Message::text( 'user', $text, array( 'pending_action_id' => $action_id ) ), '', (int) $person[1] );
	$message['id'] = 'decision-' . $action_id; // Saved once, however often this runs.

	$saved = WP_Agent_Conversation_Events::append( $sessions, $session_id, array( $message ), owner: agents_conversation_sessions_row_owner( $session ) );
	if ( ! $saved && $attempt < 10 ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, AGENTS_PENDING_ACTION_RECORD_HOOK, array( $action_id, $attempt + 1 ) );
	}
}
