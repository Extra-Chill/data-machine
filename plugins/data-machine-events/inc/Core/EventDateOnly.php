<?php
/**
 * Event Date-Only Signal
 *
 * Canonical "this event has a date but no known start time" flag.
 *
 * The event_dates table stores a date-only event as `YYYY-MM-DD 00:00:00`,
 * which is indistinguishable from a real midnight show. Rather than infer
 * date-only from `00:00:00`, the save_post sync records an explicit post
 * meta flag whenever the Event Details block carries a startDate and no
 * startTime, and clears it as soon as a real time (including an explicit
 * "00:00") is supplied. Every render path asks `is_date_only()` instead of
 * formatting the stored midnight.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EventDateOnly {

	/**
	 * Post meta key holding the date-only flag ('1' when date-only).
	 */
	public const META_KEY = '_datamachine_event_date_only';

	/**
	 * Whether an event is date-only (start date known, start time unknown).
	 *
	 * @param int $post_id Event post ID.
	 * @return bool
	 */
	public static function is_date_only( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		return '1' === (string) get_post_meta( $post_id, self::META_KEY, true );
	}

	/**
	 * SQL predicate for an indexed event row (the canonical `ed` alias).
	 *
	 * Reads the `date_only` column mirrored from the meta flag, so the
	 * predicate stays a plain column test inside GROUP BY buckets on every
	 * database engine (no correlated subquery).
	 */
	public static function indexed_row_is_date_only_sql(): string {
		return '(ed.date_only = 1)';
	}

	/**
	 * SQL predicate for a timed indexed row (the complement of date-only).
	 */
	public static function indexed_row_is_timed_sql(): string {
		return '(ed.date_only = 0)';
	}

	/**
	 * SQL factor that is 1 for timed indexed rows and 0 for date-only rows.
	 */
	public static function indexed_row_timed_factor_sql(): string {
		return '(1 - ed.date_only)';
	}

	/**
	 * Whether Event Details block attributes describe a date-only event.
	 *
	 * A startDate with a missing/empty startTime is date-only. An explicit
	 * "00:00" is a real midnight start and is NOT date-only.
	 *
	 * @param array $attrs Event Details block attributes.
	 * @return bool
	 */
	public static function attrs_are_date_only( array $attrs ): bool {
		$start_date = trim( (string) ( $attrs['startDate'] ?? '' ) );
		$start_time = trim( (string) ( $attrs['startTime'] ?? '' ) );

		return '' !== $start_date && '' === $start_time;
	}

	/**
	 * Set or clear the flag from Event Details block attributes.
	 *
	 * @param int   $post_id Event post ID.
	 * @param array $attrs   Event Details block attributes.
	 * @return bool Whether the event is now flagged date-only.
	 */
	public static function sync_from_attrs( int $post_id, array $attrs ): bool {
		if ( self::attrs_are_date_only( $attrs ) ) {
			self::mark( $post_id );
			return true;
		}

		self::clear( $post_id );
		return false;
	}

	/**
	 * Clear the date-only flag.
	 *
	 * @param int $post_id Event post ID.
	 */
	public static function clear( int $post_id ): void {
		delete_post_meta( $post_id, self::META_KEY );
		EventDatesTable::set_date_only( $post_id, false );
	}

	/**
	 * Set the date-only flag and mirror it onto the indexed dates row.
	 *
	 * @param int $post_id Event post ID.
	 */
	public static function mark( int $post_id ): void {
		update_post_meta( $post_id, self::META_KEY, '1' );
		EventDatesTable::set_date_only( $post_id, true );
	}

	/**
	 * Read the Event Details block attributes from post content.
	 *
	 * @param string $content Post content.
	 * @return array|null Attributes, or null when there is no Event Details block.
	 */
	public static function event_details_attrs( string $content ): ?array {
		foreach ( parse_blocks( $content ) as $block ) {
			if ( Event_Post_Type::EVENT_DETAILS_BLOCK_NAME === $block['blockName'] ) {
				// Invalid block comment JSON parses as null attrs (#870).
				return (array) $block['attrs'];
			}
		}

		return null;
	}

	/**
	 * One-time backfill: flag existing events whose Event Details block has a
	 * startDate but no startTime, and clear stale flags on timed events.
	 *
	 * @param bool          $dry_run    When true, report without writing.
	 * @param int           $batch_size Posts per batch.
	 * @param callable|null $on_flag    Optional callback receiving each flagged post ID.
	 * @return array{scanned:int, flagged:int, cleared:int}
	 */
	public static function backfill( bool $dry_run = false, int $batch_size = 500, ?callable $on_flag = null ): array {
		global $wpdb;

		$stats   = array(
			'scanned' => 0,
			'flagged' => 0,
			'cleared' => 0,
		);
		$last_id = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time batched maintenance scan.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit') AND ID > %d ORDER BY ID ASC LIMIT %d",
					Event_Post_Type::POST_TYPE,
					$last_id,
					max( 1, $batch_size )
				)
			);

			$row_count = is_array( $rows ) ? count( $rows ) : 0;

			foreach ( (array) $rows as $row ) {
				$post_id = (int) $row->ID;
				$last_id = $post_id;
				++$stats['scanned'];

				$attrs       = self::event_details_attrs( (string) $row->post_content );
				$should_flag = null !== $attrs && self::attrs_are_date_only( $attrs );
				$is_flagged  = self::is_date_only( $post_id );

				if ( $should_flag && ! $is_flagged ) {
					++$stats['flagged'];
					if ( ! $dry_run ) {
						self::mark( $post_id );
					}
					if ( $on_flag ) {
						$on_flag( $post_id );
					}
				} elseif ( ! $should_flag && $is_flagged ) {
					++$stats['cleared'];
					if ( ! $dry_run ) {
						self::clear( $post_id );
					}
				}
			}
		} while ( $row_count > 0 && $row_count >= $batch_size );

		return $stats;
	}
}
