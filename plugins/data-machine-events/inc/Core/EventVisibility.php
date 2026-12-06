<?php
/**
 * Event Visibility
 *
 * Resolves which WordPress post statuses the current user may read through
 * the agent-facing event abilities. Published events are readable by
 * everyone; WordPress native `private` events are readable only by users
 * holding the event post type's `read_private_posts` capability.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Event post status visibility for the current user.
 */
class EventVisibility {

	/**
	 * Post statuses the current user may read.
	 *
	 * @return string[] Always includes `publish`; includes `private` for authorized users.
	 */
	public static function readable_statuses(): array {
		$statuses         = array( 'publish' );
		$post_type_object = get_post_type_object( Event_Post_Type::POST_TYPE );

		if ( $post_type_object && ! empty( $post_type_object->cap->read_private_posts ) && current_user_can( $post_type_object->cap->read_private_posts ) ) {
			$statuses[] = 'private';
		}

		return $statuses;
	}
}
