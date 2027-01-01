<?php
/**
 * Records which artists imports added to an event.
 *
 * Later additions are evidence for the daily lineup check (#4541). New records
 * can also identify the exact source event responsible for a relationship.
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
	 * GMT time an import last added an artist or a term of another multi-valued taxonomy.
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
	 *                        `identity` and `initial` distinguish proven source contributions
	 *                        and the bill recorded on creation.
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
				'identity' => (string) ( $origin['identity'] ?? '' ),
				'initial'  => ! empty( $origin['initial'] ),
			);
			update_post_meta( $event_id, self::META_KEY, wp_slash( array_slice( $entries, -self::MAX_ENTRIES ) ) );
		}
		if ( empty( $origin['initial'] ) ) {
			update_post_meta( $event_id, self::CHANGED_META_KEY, gmdate( 'Y-m-d H:i:s' ) );
		}
	}

	/**
	 * Recorded additions of an event, oldest first.
	 *
	 * @param int $event_id Event post ID.
	 * @return array<int, array{artists:int[], added_at:string, source:string, flow_id:int, job_id:int, lineup:string, identity?:string, initial?:bool}>
	 */
	public static function entries( int $event_id ): array {
		$entries = get_post_meta( $event_id, self::META_KEY, true );
		return is_array( $entries ) ? $entries : array();
	}

	/**
	 * Every recorded artist, with its latest addition.
	 *
	 * @param int $event_id Event post ID.
	 * @param bool $include_initial Include artists imported on creation.
	 * @return array<int, array{artists:int[], added_at:string, source:string, flow_id:int, job_id:int, lineup:string, identity?:string, initial?:bool}> Keyed by artist term ID.
	 */
	public static function by_artist( int $event_id, bool $include_initial = false ): array {
		$artists = array();
		foreach ( self::entries( $event_id ) as $entry ) {
			if ( ! $include_initial && ! empty( $entry['initial'] ) ) {
				continue;
			}
			foreach ( $entry['artists'] as $artist_id ) {
				$artists[ $artist_id ] = $entry;
			}
		}
		return $artists;
	}

	/** Whether there are later additions for the existing daily leaked-lineup checks. */
	public static function has_later_additions( int $event_id ): bool {
		foreach ( self::entries( $event_id ) as $entry ) {
			if ( empty( $entry['initial'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Do not transfer source ownership to a later relationship reusing the same term ID. */
	public static function on_relationships_deleted( int $event_id, array $tt_ids, string $taxonomy ): void {
		if ( EventOwnership::inPipelineWrite() || ! EventPerformers::isTaxonomy( $taxonomy ) || Event_Post_Type::POST_TYPE !== get_post_type( $event_id ) ) {
			return;
		}
		$owned  = self::by_artist( $event_id, true );
		$forget = array();
		foreach ( $tt_ids as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', (int) $tt_id, $taxonomy );
			if ( $term && ! empty( $owned[ $term->term_id ]['identity'] ) ) {
				$forget[] = $term->term_id;
			}
		}
		if ( $forget ) {
			self::forget( $event_id, $forget );
		}
	}

	/** A confirming import never claims a term that was already on the event. */
	public static function protect_shared( int $event_id, array $ids, string $identity, int $flow_id ): void {
		$forget = array();
		foreach ( array_intersect_key( self::by_artist( $event_id, true ), array_flip( $ids ) ) as $id => $entry ) {
			if ( ! empty( $entry['identity'] ) && ( $identity !== $entry['identity'] || $flow_id !== $entry['flow_id'] ) ) {
				$forget[] = $id;
			}
		}
		if ( $forget ) {
			self::forget( $event_id, $forget );
		}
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
