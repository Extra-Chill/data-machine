<?php
/**
 * PostBlocksPermission — object-capability gate for the block-content abilities.
 *
 * `datamachine/get-post-blocks`, `datamachine/edit-post-blocks` and
 * `datamachine/replace-post-blocks` operate on a single post. Operators
 * (PermissionHelper::can_manage()) keep blanket access; everyone else is
 * authorized by WordPress's own `edit_post` meta-capability on the target
 * post. Both checks run on the blog that owns the post when `blog_id` is
 * supplied, so a capability held on one site never authorizes another.
 *
 * @package DataMachine\Abilities\Content
 */

namespace DataMachine\Abilities\Content;

use DataMachine\Abilities\PermissionHelper;

defined( 'ABSPATH' ) || exit;

final class PostBlocksPermission {

	/**
	 * Ability permission callback.
	 *
	 * Missing/invalid post_id, an invalid blog, or a nonexistent post return
	 * true so the ability's input validation reports the problem (mirrors
	 * UpsertPostAbility::check_permission()). The ability itself performs no
	 * read or write in those cases.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function check( $input = null ): bool {
		$input = is_array( $input ) ? $input : array();

		// Enter the target blog first so every capability below, including the
		// operator shortcut, is evaluated against the site that owns the post.
		$ctx = BlogContext::enter( $input );
		if ( is_wp_error( $ctx ) ) {
			// Invalid blog: execute() returns the datamachine_invalid_blog error.
			return true;
		}

		try {
			if ( PermissionHelper::can_manage() ) {
				return true;
			}

			$post_id = absint( $input['post_id'] ?? 0 );
			if ( $post_id <= 0 ) {
				return true;
			}

			if ( ! get_post( $post_id ) instanceof \WP_Post ) {
				return true;
			}

			return PermissionHelper::can_wp_capability( 'edit_post', $post_id );
		} finally {
			BlogContext::leave( $ctx );
		}
	}

	/**
	 * Re-check `edit_post` for the acting principal immediately before a
	 * deferred (pending-action) apply writes the post.
	 *
	 * Unlike check(), a missing or nonexistent target is a hard failure here:
	 * the write path must never proceed without a verified authorization.
	 *
	 * @param array $input Stored apply input (post_id, optional blog_id).
	 * @return true|\WP_Error
	 */
	public static function authorize_apply( array $input ): true|\WP_Error {
		$post_id = absint( $input['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return new \WP_Error(
				'datamachine_invalid_pending_action',
				__( 'Stored pending action is missing a target post.', 'data-machine' ),
				array( 'status' => 400 )
			);
		}

		$ctx = BlogContext::enter( $input );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}

		try {
			if ( PermissionHelper::can_manage() || PermissionHelper::can_wp_capability( 'edit_post', $post_id ) ) {
				return true;
			}
		} finally {
			BlogContext::leave( $ctx );
		}

		return new \WP_Error(
			'datamachine_forbidden',
			__( 'You do not have permission to edit this post.', 'data-machine' ),
			array( 'status' => 403 )
		);
	}
}
