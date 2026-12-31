<?php
/**
 * Event Visibility
 *
 * Resolves which WordPress post statuses the current user may read. Published
 * events are readable by everyone; WordPress native `private` events are
 * readable only by users holding the event post type's `read_private_posts`
 * capability.
 *
 * Every raw-SQL reader of the denormalized event_dates table goes through
 * this class instead of a literal `post_status = 'publish'`, so private
 * events reach their owner and never reach anyone else. Caches holding
 * reader output must be partitioned by cache_scope(): an owner's render
 * includes private events and must never be served to an anonymous visitor.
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
	 * Statuses the indexed readers know how to serve, in canonical order.
	 */
	const INDEXED_STATUSES = array( 'publish', 'private' );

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

	/**
	 * Readable statuses shaped as a query `status` / WP_Query `post_status` argument.
	 *
	 * Publish-only readers get the scalar `publish`, exactly what the query
	 * path received before private events existed, so public query args (and
	 * the consumer filters that inspect them) are unchanged.
	 *
	 * @return string|string[] `publish`, or the list of readable statuses.
	 */
	public static function readable_status_arg() {
		$statuses = self::readable_statuses();

		return array( 'publish' ) === $statuses ? 'publish' : $statuses;
	}

	/**
	 * Normalize a requested status to the list the indexed readers can serve.
	 *
	 * The fast paths read the denormalized event_dates.post_status column, so
	 * they can only serve `publish` and `private`. Anything else (drafts,
	 * `any`, unknown values) returns null and stays on WP_Query.
	 *
	 * @param mixed $status A status string or list of statuses.
	 * @return string[]|null Canonically ordered statuses, or null when not indexable.
	 */
	public static function indexed_statuses( $status ): ?array {
		$requested = is_array( $status ) ? $status : array( $status );
		if ( empty( $requested ) ) {
			return null;
		}

		foreach ( $requested as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, self::INDEXED_STATUSES, true ) ) {
				return null;
			}
		}

		return array_values( array_intersect( self::INDEXED_STATUSES, $requested ) );
	}

	/**
	 * Build a SQL predicate restricting a status column to the given statuses.
	 *
	 * A publish-only list renders exactly `<column> = 'publish'`, so public
	 * sites run byte-identical queries. Statuses are whitelisted against
	 * INDEXED_STATUSES; anything else fails closed to publish-only.
	 *
	 * @param string   $column   Trusted SQL column reference, e.g. `ed.post_status`.
	 * @param string[] $statuses Statuses to allow.
	 * @return string SQL predicate.
	 */
	public static function status_sql( string $column, array $statuses ): string {
		$statuses = self::indexed_statuses( $statuses ) ?? array( 'publish' );
		if ( array( 'publish' ) === $statuses ) {
			return "{$column} = 'publish'";
		}

		return "{$column} IN ('" . implode( "', '", $statuses ) . "')";
	}

	/**
	 * SQL predicate restricting a status column to what the current user can read.
	 *
	 * @param string $column Trusted SQL column reference.
	 * @return string SQL predicate.
	 */
	public static function readable_status_sql( string $column ): string {
		return self::status_sql( $column, self::readable_statuses() );
	}

	/**
	 * Cache partition for output built from the current user's readable statuses.
	 *
	 * Empty for publish-only readers, so public cache keys are unchanged.
	 * Otherwise a stable token derived from the status set: every user who can
	 * read private events can read all of them, so they share one partition.
	 *
	 * @return string '' or a short partition token.
	 */
	public static function cache_scope(): string {
		$statuses = self::readable_statuses();
		if ( array( 'publish' ) === $statuses ) {
			return '';
		}

		return 'st_' . implode( '-', $statuses );
	}
}
