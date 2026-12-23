<?php
/**
 * Records which artists imports added to an event after it was created.
 *
 * Imports only ever add artists to an existing event, so a wrong match leaves
 * artists behind that nothing else can trace (#4541). The record says which
 * artists came later, when, and from which source, flow, and job. Automatic
 * repairs are limited to artists in this record.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bounded per-event record of lineup growth.
 */
class EventLineupGrowth {

	/** Additions, oldest first. */
	public const META_KEY = '_datamachine_event_lineup_growth';

	/**
	 * GMT time an import last added an artist or another multi-valued term, such as a festival.
	 *
	 * Such an import may leave the post itself, and so its modified date, as it was.
	 */
	public const CHANGED_META_KEY = '_datamachine_event_lineup_changed_at';

	/** Oldest additions are dropped first; a dropped artist is never repaired automatically. */
	public const MAX_ENTRIES = 20;

	private const MAX_ARTISTS       = 50;
	private const MAX_LINEUP_LENGTH = 1000;

	/**
	 * Store the artists one import added.
	 *
	 * @param int   $event_id Event post ID.
	 * @param int[] $added    Artist term IDs, in billing order.
	 * @param array $origin   `source`, `flow_id`, `job_id`, and `lineup`: the names in the
	 *                        source data when the event's own source ran the import, else ''.
	 */
	public static function record( int $event_id, array $added, array $origin ): void {
		$added = array_slice( array_values( array_unique( array_map( 'intval', $added ) ) ), 0, self::MAX_ARTISTS );
		if ( $added ) {
			$entries   = self::entries( $event_id );
			$entries[] = array(
				'artists'  => $added,
				'added_at' => gmdate( 'c' ),
				'source'   => mb_substr( (string) ( $origin['source'] ?? '' ), 0, 200 ),
				'flow_id'  => (int) ( $origin['flow_id'] ?? 0 ),
				'job_id'   => (int) ( $origin['job_id'] ?? 0 ),
				'lineup'   => mb_substr( (string) ( $origin['lineup'] ?? '' ), 0, self::MAX_LINEUP_LENGTH ),
			);
			update_post_meta( $event_id, self::META_KEY, wp_slash( array_slice( $entries, -self::MAX_ENTRIES ) ) );
		}
		update_post_meta( $event_id, self::CHANGED_META_KEY, gmdate( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Recorded additions of an event, oldest first.
	 *
	 * @param int $event_id Event post ID.
	 * @return array<int, array{artists:int[], added_at:string, source:string, flow_id:int, job_id:int, lineup:string}>
	 */
	public static function entries( int $event_id ): array {
		$entries = get_post_meta( $event_id, self::META_KEY, true );
		return is_array( $entries ) ? $entries : array();
	}

	/**
	 * Every recorded artist, with its latest addition.
	 *
	 * @param int $event_id Event post ID.
	 * @return array<int, array{artists:int[], added_at:string, source:string, flow_id:int, job_id:int, lineup:string}> Keyed by artist term ID.
	 */
	public static function by_artist( int $event_id ): array {
		$artists = array();
		foreach ( self::entries( $event_id ) as $entry ) {
			foreach ( $entry['artists'] as $artist_id ) {
				$artists[ $artist_id ] = $entry;
			}
		}
		return $artists;
	}

	/**
	 * Drop artists from the record, so no automatic repair touches them again.
	 *
	 * @param int   $event_id   Event post ID.
	 * @param int[] $artist_ids Artist term IDs.
	 */
	public static function forget( int $event_id, array $artist_ids ): void {
		$entries = array();
		foreach ( self::entries( $event_id ) as $entry ) {
			$entry['artists'] = array_values( array_diff( $entry['artists'], $artist_ids ) );
			if ( $entry['artists'] ) {
				$entries[] = $entry;
			}
		}
		if ( $entries ) {
			update_post_meta( $event_id, self::META_KEY, wp_slash( $entries ) );
		} else {
			delete_post_meta( $event_id, self::META_KEY );
		}
	}
}
