<?php
/**
 * Revision policy for automated event writes.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

/** Keep revision support available for ordinary editor saves. */
final class EventRevisions {

	/**
	 * Suppress revisions during a synchronous event write. WordPress checks
	 * the retention count before saving or pruning any revisions.
	 *
	 * @template T
	 * @param int $post_id Existing event ID, or zero when core resolves or allocates it.
	 * @param callable(): T $write The synchronous write operation.
	 * @return T
	 */
	public static function without_revisions( int $post_id, callable $write ) {
		$filter = static function ( int $keep, \WP_Post $post ) use ( $post_id ): int {
			// Core may allocate and then update a post before returning its ID.
			return Event_Post_Type::POST_TYPE === $post->post_type && ( 0 === $post_id || $post_id === (int) $post->ID ) ? 0 : $keep;
		};

		// Run after the event post type's normal editor retention limit.
		$hook = 'wp_' . Event_Post_Type::POST_TYPE . '_revisions_to_keep';
		add_filter( $hook, $filter, PHP_INT_MAX, 2 );
		try {
			return $write();
		} finally {
			remove_filter( $hook, $filter, PHP_INT_MAX );
		}
	}

	/** Update an event from an automated maintenance path. */
	public static function update_post( array $post_data, bool $wp_error = false ): int|\WP_Error {
		return self::without_revisions( (int) $post_data['ID'], static fn() => wp_update_post( $post_data, $wp_error ) );
	}

	/** Trash an event from an automated maintenance path. */
	public static function trash_post( int $post_id ): \WP_Post|false|null {
		return self::without_revisions( $post_id, static fn() => wp_trash_post( $post_id ) );
	}
}
