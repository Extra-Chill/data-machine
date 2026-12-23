<?php
/**
 * Pending-action handlers for the content abilities.
 *
 * The three content abilities (edit_post_blocks, replace_post_blocks,
 * insert_content) stage their previews via PendingActionHelper::stage().
 * Accepting one runs the same code path that produced the preview.
 *
 * @package DataMachine\Abilities\Content
 * @since   0.79.0
 */

namespace DataMachine\Abilities\Content;

use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use DataMachine\Engine\AI\Actions\PendingActionHandler;

defined( 'ABSPATH' ) || exit;

add_filter(
	'wp_agent_pending_action_handlers',
	static function ( array $handlers ): array {
		$can_resolve = array( ContentActionHandlers::class, 'can_resolve_post_edit' );

		$handlers['edit_post_blocks']    = new PendingActionHandler( array( EditPostBlocksAbility::class, 'apply_approved' ), $can_resolve );
		$handlers['replace_post_blocks'] = new PendingActionHandler( array( ReplacePostBlocksAbility::class, 'apply_approved' ), $can_resolve );
		$handlers['insert_content']      = new PendingActionHandler( array( InsertContentAbility::class, 'apply_approved' ), $can_resolve );

		return $handlers;
	}
);

/**
 * Shared permission check for staged content edits.
 */
class ContentActionHandlers {

	/**
	 * Whether the current user may edit the post a staged edit targets.
	 */
	public static function can_resolve_post_edit( WP_Agent_Pending_Action $action ): bool {
		$apply_input = $action->get_apply_input();
		$apply_input = is_array( $apply_input ) ? $apply_input : array();
		$post_id     = absint( $apply_input['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return false;
		}

		// On multisite the staged post may live on another blog than the one
		// the action is decided on. `edit_post` is mapped against the post (and
		// its author), so the check runs on the blog stamped into apply_input
		// at staging time.
		$ctx = BlogContext::enter( $apply_input );
		if ( is_wp_error( $ctx ) ) {
			return false;
		}

		try {
			return current_user_can( 'edit_post', $post_id );
		} finally {
			BlogContext::leave( $ctx );
		}
	}
}
