<?php
/**
 * One-time cleanup of legacy event revisions.
 *
 * @package DataMachineEvents\Tasks
 */

namespace DataMachineEvents\Tasks;

use DataMachineEvents\Core\Event_Post_Type;

final class EventRevisionCleanup {

	public const MAX_BATCH_SIZE = 2000;

	/** Get a high-water mark so later editor saves are outside the migration. */
	public static function snapshot(): int|\WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read the current primary-key high-water mark, never a cached value.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i ORDER BY ID DESC LIMIT 1', $wpdb->posts ) );
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'event_revision_snapshot_failed', 'Could not read the revision cleanup snapshot.' );
		}

		// No rows is a valid empty snapshot.
		return (int) $id;
	}

	/**
	 * Process one batch in ascending revision ID order. Only advance the cursor
	 * past a revision after it was handled; retry from the last successful batch
	 * if this call fails (previously deleted rows will no longer match).
	 *
	 * @return array{matched: int, deleted: int, next_id: int, has_more: bool}|\WP_Error
	 */
	public static function run_batch( int $after_id, int $through_id, int $limit, bool $dry_run ): array|\WP_Error {
		global $wpdb;

		$limit = min( self::MAX_BATCH_SIZE, max( 1, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP_Query cannot filter revisions by parent type and a primary-key range.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT revision.ID FROM %i AS revision
				 INNER JOIN %i AS parent ON parent.ID = revision.post_parent
				 WHERE revision.ID > %d AND revision.ID <= %d
				 AND revision.post_type = %s AND parent.post_type = %s
				 ORDER BY revision.ID ASC LIMIT %d',
				$wpdb->posts,
				$wpdb->posts,
				$after_id,
				$through_id,
				'revision',
				Event_Post_Type::POST_TYPE,
				$limit + 1
			)
		);
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'event_revision_query_failed', 'Could not select the event revision batch.' );
		}

		$has_more = count( $ids ) > $limit;
		$ids      = array_slice( $ids, 0, $limit );
		$deleted  = 0;
		$next_id  = $after_id;
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( ! $dry_run ) {
				// Recheck in case a selected row was removed or reparented.
				$parent_id = wp_is_post_revision( $id );
				if ( $parent_id && Event_Post_Type::POST_TYPE === get_post_type( $parent_id ) ) {
					if ( ! wp_delete_post_revision( $id ) ) {
						return new \WP_Error( 'event_revision_delete_failed', sprintf( 'Could not delete revision %d. Retry from --after-id=%d.', $id, $next_id ) );
					}
					++$deleted;
				}
			}
			$next_id = $id;
		}

		return array(
			'matched'  => count( $ids ),
			'deleted'  => $deleted,
			'next_id'  => $next_id,
			'has_more' => $has_more,
		);
	}
}
