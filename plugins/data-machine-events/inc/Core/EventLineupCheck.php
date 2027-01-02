<?php
/**
 * Daily check for wrong artists and wrong event terms (#4541).
 *
 * Reads events that changed since the last run from a stored cursor. It
 * fixes what the repair rules are certain about, queues unclear added artists
 * for agent review, and reports suspicious terms without changing them.
 * Automatic changes are limited to artists recorded in EventLineupGrowth and to
 * terms a registered EventTermCheck is certain about, unless the optional
 * performer maintenance pass is enabled.
 *
 * Filters:
 *   - `datamachine_events_lineup_check_limit` ( int $limit ): most events per run.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachineEvents\Steps\LineupReview\LineupReviewer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One instance performs one run.
 */
class EventLineupCheck {

	public const STATE_OPTION  = 'datamachine_events_lineup_check';
	public const DEFAULT_LIMIT = 10000;

	/** Flagged events of one flow in one run below which no jump is reported. */
	public const JUMP_MIN_EVENTS = 10;

	/** A jump is more than this many times the flow's recent average. */
	public const JUMP_FACTOR = 3;

	/** Earlier runs of a flow needed before a jump can be reported. */
	public const JUMP_MIN_RUNS = 3;

	private const RECENT_RUNS   = 7;
	private const FLOW_MAX_AGE  = 60 * DAY_IN_SECONDS;
	private const TIME_LIMIT    = 120;
	private const FLOW_META_KEY = '_datamachine_post_flow_id';

	/** Imports write terms after the post, so very recent changes wait for the next run. */
	private const SETTLE_SECONDS = 5 * MINUTE_IN_SECONDS;

	/** The first run starts this far back; working through the whole archive would keep new imports waiting. */
	private const FIRST_RUN_SECONDS = DAY_IN_SECONDS;

	/** Most other events re-checked because a changed event shares an artist. */
	private const RELATED_LIMIT = 50;

	private const TOTALS = array(
		'checked'          => 0,
		'flagged'          => 0,
		'artists_removed'  => 0,
		'terms_removed'    => array(),
		'terms_flagged'    => array(),
		'review_queued'    => 0,
		'already_reviewed' => 0,
		'failed'           => 0,
	);

	/** @var array{checked:int, flagged:int, artists_removed:int, terms_removed:array<string, int>, terms_flagged:array<string, int>, review_queued:int, already_reviewed:int, failed:int} Term totals are keyed by taxonomy. */
	private array $totals = self::TOTALS;

	/** @var array<int, int> Flagged events per flow; 0 for a flow with only clean events. */
	private array $flows = array();

	/** @var array<int, true> Events already checked in this run because a changed event shares an artist. */
	private array $related_checked = array();

	private EventLineupRepair $repair;

	private EventTermChecks $checks;

	private ?EventPerformerMaintenance $performer_maintenance;

	/**
	 * Check the next events and store how far the run got.
	 *
	 * Progress is saved during the run. If it dies, the next run repeats at
	 * most one chunk, and repeating is harmless because fixes are not redone.
	 *
	 * @param int|null $now Unix time of the run; defaults to time().
	 * @return array<string, mixed> Totals of the run.
	 */
	public function run( ?int $now = null ): array {
		$now   = $now ?? time();
		$state = self::state();
		if ( null === $state['cursor'] ) {
			$state['cursor'] = array(
				'changed_at' => gmdate( 'Y-m-d H:i:s', $now - self::FIRST_RUN_SECONDS ),
				'id'         => 0,
			);
		}
		$limit   = max( 1, (int) apply_filters( 'datamachine_events_lineup_check_limit', self::DEFAULT_LIMIT ) );
		$settled = gmdate( 'Y-m-d H:i:s', $now - self::SETTLE_SECONDS );
		$events  = $this->changed_events( $state['cursor'], $settled, $limit );

		// A run that died left its counts here; carry them on.
		$this->totals = array_merge( self::TOTALS, $state['run']['totals'] ?? array() );
		$this->flows  = $state['run']['flows'] ?? array();
		$this->checks = EventTermChecks::registered();
		$this->repair = new EventLineupRepair( $this->checks );

		$maintenance                 = new EventPerformerMaintenance();
		$this->performer_maintenance = $maintenance->active() ? $maintenance : null;

		$this->totals['failed'] += $this->checks->take_failures();
		foreach ( $this->checks->taxonomies() as $taxonomy ) {
			$this->totals['terms_removed'][ $taxonomy ] ??= 0;
			$this->totals['terms_flagged'][ $taxonomy ] ??= 0;
		}

		// An event listed twice is checked at its later change.
		$last = array_column( $events, null, 'ID' );

		$deadline = microtime( true ) + self::TIME_LIMIT;
		$timeout  = false;
		foreach ( array_chunk( $events, EventScanCache::CHUNK ) as $index => $chunk ) {
			if ( $index > 0 ) {
				EventScanCache::flush();
			}
			$ids = array_values( array_unique( array_column( $chunk, 'ID' ) ) ); // An event listed twice must not count twice.
			_prime_post_caches( $ids );
			$this->repair->forget_events(); // Keeps the text cache as small as one chunk.
			$removable = $this->checks->removable( $ids );
			// A failure is repeated, and counted, for the event that causes it.
			$this->checks->take_failures();
			foreach ( $chunk as $event ) {
				$event_id = $event['ID'];
				$flagged  = $last[ $event_id ] === $event && $this->check( $event_id, $removable );

				$this->totals['failed'] += $this->checks->take_failures();

				$state['cursor'] = array(
					'changed_at' => $event['changed_at'],
					'id'         => $event_id,
				);
				if ( $flagged ) {
					$this->save_progress( $state );
				}
				if ( microtime( true ) > $deadline ) {
					$timeout = true;
					break 2;
				}
			}
			$this->save_progress( $state );
		}

		$totals = array( 'finished_at' => gmdate( 'c', $now ) ) + $this->totals;
		if ( null !== $this->performer_maintenance ) {
			if ( ! $timeout ) {
				$state['performer_maintenance'] = $this->performer_maintenance->sweep( $state['performer_maintenance'], $now, $settled, $deadline );
			}
			$totals['performer_maintenance'] = $this->performer_maintenance->totals();
			$totals['failed']               += $totals['performer_maintenance']['failed'];
		}

		$totals['caught_up']  = ! $timeout && count( $events ) < $limit;
		$totals['flow_jumps'] = $this->close_run( $state, $totals, $now );
		return $totals;
	}

	/**
	 * Totals for reports.
	 *
	 * @return array{last_run:array|null, recent_runs:array<int, array>, reviews_pending:int, last_reviews:array|null}
	 */
	public static function summary(): array {
		$runs = self::state()['runs'];
		return array(
			'last_run'        => $runs ? end( $runs ) : null,
			'recent_runs'     => $runs,
			'reviews_pending' => LineupReviewer::pendingCount(),
			'last_reviews'    => LineupReviewer::lastTotals(),
		);
	}

	/**
	 * Check one changed event.
	 *
	 * Every term check is asked before anything is changed. If one fails, the
	 * event keeps its terms and its lineup.
	 *
	 * @param int                                     $event_id  Event post ID.
	 * @param array<string, array<int, array[]>>|null $removable Certain removals of the chunk by taxonomy and event ID, or null when they could not be read.
	 * @return bool Whether the event was flagged.
	 */
	private function check( int $event_id, ?array $removable ): bool {
		if ( Event_Post_Type::POST_TYPE !== get_post_type( $event_id ) || in_array( get_post_status( $event_id ), array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}
		++$this->totals['checked'];
		$flow_id                 = (int) get_post_meta( $event_id, self::FLOW_META_KEY, true );
		$this->flows[ $flow_id ] = $this->flows[ $flow_id ] ?? 0;
		if ( EventOwnership::isHumanOwned( $event_id ) ) {
			return false;
		}

		$removable  = $removable ?? $this->checks->removable( array( $event_id ) );
		$rows       = null === $removable ? null : array_filter( array_map( static fn( array $by_event ): array => $by_event[ $event_id ] ?? array(), $removable ) );
		$suspicious = null === $rows ? null : $this->checks->suspicious( $event_id, $rows );
		$protecting = null === $suspicious ? null : $this->protecting_taxonomies( $event_id );

		$flagged = false;
		if ( null !== $protecting ) {
			foreach ( array_keys( $suspicious ) as $taxonomy ) {
				++$this->totals['terms_flagged'][ $taxonomy ];
			}
			$flagged = $rows || $suspicious;
			if ( ! $this->remove_terms( $event_id, $rows ) ) {
				$protecting = null;
			}
		}
		if ( $flagged ) {
			++$this->flows[ $flow_id ];
		}

		$added_by = $this->check_lineup( $event_id, $protecting, $suspicious ?? array(), true );
		$this->performer_maintenance?->changedEvent( $event_id );
		if ( null !== $added_by ) {
			// Count the event once per flow, under the flow that added the artist.
			$added_by = $added_by > 0 ? $added_by : $flow_id;
			if ( ! $flagged || $added_by !== $flow_id ) {
				$this->flows[ $added_by ] = ( $this->flows[ $added_by ] ?? 0 ) + 1;
			}
			$flagged = true;
		}

		// This event may be the real show of an artist another event got by mistake.
		// One check per run is enough: it looks at all events, not just this one.
		foreach ( $this->related_events( $event_id ) as $other_id ) {
			if ( isset( $this->related_checked[ $other_id ] ) ) {
				continue;
			}
			$this->related_checked[ $other_id ] = true;
			$this->check_lineup( $other_id, $this->protecting_taxonomies( $other_id ), array(), false );
			$this->performer_maintenance?->changedEvent( $other_id );
		}

		if ( $flagged ) {
			++$this->totals['flagged'];
		}
		return $flagged;
	}

	/**
	 * Check the recorded additions of one event.
	 *
	 * @param int                               $event_id   Event post ID.
	 * @param string[]|null                     $protecting Taxonomies that protect the lineup, or null when a term check failed.
	 * @param array<string, array<int, string>> $suspicious Suspicious terms of the event by taxonomy.
	 * @param bool                              $review     Whether to queue unclear artists for review.
	 * @return int|null Flow that added a flagged artist (0 when unknown), or null when nothing is flagged.
	 */
	private function check_lineup( int $event_id, ?array $protecting, array $suspicious, bool $review ): ?int {
		$growth = EventLineupGrowth::by_artist( $event_id );
		if ( ! $growth || null === $protecting || '' !== $this->repair->fixed_skip_reason( $event_id ) || ! $this->has_only_suspicious_terms( $event_id, $protecting, $suspicious ) ) {
			return null;
		}
		$unnamed = $this->repair->unnamed_artists( $event_id, array_keys( $growth ) );
		if ( ! $unnamed ) {
			return null;
		}

		$reasons = array();
		foreach ( $this->repair->find( array( $event_id ), true, $unnamed ) as $row ) {
			if ( EventLineupRepair::SKIP_CHECK_FAILED === $row['reason'] ) {
				return null;
			}
			$reasons[ $row['artist_id'] ] = EventLineupRepair::ACTION_REMOVE === $row['action'] ? $row['reason'] : '';
		}
		$certain = array();
		$unclear = array();
		foreach ( $unnamed as $artist_id ) {
			$reason = $reasons[ $artist_id ] ?? '';
			if ( $this->repair->lineup_names_artist( $growth[ $artist_id ]['lineup'], $artist_id ) ) {
				// A normal update by the event's own source, unless the artist
				// also turns up on unrelated events. Not certain either way.
				if ( 'shared_stray' === $reason ) {
					$unclear[] = $artist_id;
				}
			} elseif ( '' !== $reason && ! $this->repair->is_part_of_other_artist( $event_id, $artist_id ) ) {
				$certain[] = $artist_id;
			} else {
				$unclear[] = $artist_id;
			}
		}

		$flagged = array();
		if ( $certain ) {
			$flagged = $certain;
			if ( $this->repair->remove_artists( $event_id, $certain ) ) {
				$this->totals['artists_removed'] += count( $certain );
			} else {
				++$this->totals['failed'];
			}
		}
		if ( $unclear && $review && 'publish' === get_post_status( $event_id ) ) {
			$outcome = LineupReviewer::queue( $event_id, $unclear, $this->repair );
			if ( LineupReviewer::DECIDED === $outcome ) {
				++$this->totals['already_reviewed'];
			} else {
				$flagged = array_merge( $flagged, $unclear );
			}
			if ( LineupReviewer::QUEUED === $outcome ) {
				++$this->totals['review_queued'];
			} elseif ( LineupReviewer::REMOVED === $outcome ) {
				$this->totals['artists_removed'] += count( array_diff( $unclear, $this->repair->unnamed_artists( $event_id, $unclear ) ) );
			}
		}
		return $flagged ? (int) $growth[ $flagged[0] ]['flow_id'] : null;
	}

	/**
	 * Remove certain terms of an event.
	 *
	 * @param int                    $event_id Event post ID.
	 * @param array<string, array[]> $rows     Certain removals by taxonomy.
	 * @return bool False when a check threw.
	 */
	private function remove_terms( int $event_id, array $rows ): bool {
		foreach ( $rows as $taxonomy => $removable ) {
			$result = $this->checks->apply( $taxonomy, $event_id, $removable );
			if ( null === $result ) {
				return false;
			}
			$this->totals['terms_removed'][ $taxonomy ] += $result['removed'];
			$this->totals['failed']                     += count( $result['failed'] );
		}
		return true;
	}

	/**
	 * Taxonomies that protect the lineup of an event with recorded additions.
	 *
	 * @param int $event_id Event post ID.
	 * @return string[]|null Null when a term check failed.
	 */
	private function protecting_taxonomies( int $event_id ): ?array {
		// Without additions, or on an event that is skipped anyway, the lineup is not checked.
		if ( ! EventLineupGrowth::has_later_additions( $event_id ) || '' !== $this->repair->fixed_skip_reason( $event_id ) ) {
			return array();
		}
		return $this->repair->protecting_taxonomies( $event_id );
	}

	/**
	 * Whether every taxonomy that protects the lineup has only suspicious terms on the event.
	 *
	 * True when nothing protects it. A taxonomy without terms on the event
	 * protects it for another reason, such as the title.
	 *
	 * @param int                               $event_id   Event post ID.
	 * @param string[]                          $protecting Taxonomies that protect the lineup.
	 * @param array<string, array<int, string>> $suspicious Suspicious terms by taxonomy.
	 */
	private function has_only_suspicious_terms( int $event_id, array $protecting, array $suspicious ): bool {
		foreach ( $protecting as $taxonomy ) {
			$ids = isset( $suspicious[ $taxonomy ] ) ? wp_get_post_terms( $event_id, $taxonomy, array( 'fields' => 'ids' ) ) : array();
			if ( is_wp_error( $ids ) || ! $ids || array_diff( array_map( 'intval', $ids ), array_keys( $suspicious[ $taxonomy ] ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Other events that got one of this event's artists from an import.
	 *
	 * @param int $event_id Event post ID.
	 * @return int[]
	 */
	private function related_events( int $event_id ): array {
		$taxonomy = EventPerformers::taxonomy();
		if ( '' === $taxonomy ) {
			return array();
		}
		$artists = wp_get_post_terms( $event_id, $taxonomy, array( 'fields' => 'ids' ) );
		$ids     = is_wp_error( $artists ) || ! $artists ? array() : get_objects_in_term( $artists, $taxonomy );
		$ids     = is_wp_error( $ids ) ? array() : array_diff( array_unique( array_map( 'intval', $ids ) ), array( $event_id ) );
		rsort( $ids );

		$related = array();
		foreach ( array_chunk( $ids, EventScanCache::CHUNK ) as $index => $chunk ) {
			if ( $index > 0 ) {
				EventScanCache::flush();
			}
			update_meta_cache( 'post', $chunk );
			foreach ( $chunk as $other_id ) {
				if ( EventLineupGrowth::has_later_additions( $other_id ) ) {
					$related[] = $other_id;
				}
			}
			if ( count( $related ) >= self::RELATED_LIMIT ) {
				break;
			}
		}
		return array_slice( $related, 0, self::RELATED_LIMIT );
	}

	/**
	 * Changes after the cursor, oldest first.
	 *
	 * A change is an edit of the event or a recorded import. An event with both
	 * is listed twice, which only means it is checked again.
	 *
	 * @param array{changed_at:string, id:int} $cursor Last checked change.
	 * @param string                           $until  Latest change to include (GMT).
	 * @param int                              $limit  Most changes to return.
	 * @return array<int, array{ID:int, changed_at:string}>
	 */
	private function changed_events( array $cursor, string $until, int $limit ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Two reads per daily run; WP_Query cannot page by date and ID.
		$edited   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_modified_gmt AS changed_at FROM {$wpdb->posts}
				WHERE post_type = %s AND ( post_modified_gmt > %s OR ( post_modified_gmt = %s AND ID > %d ) ) AND post_modified_gmt <= %s
				ORDER BY post_modified_gmt ASC, ID ASC LIMIT %d",
				array( Event_Post_Type::POST_TYPE, $cursor['changed_at'], $cursor['changed_at'], $cursor['id'], $until, $limit )
			)
		);
		$imported = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id AS ID, meta_value AS changed_at FROM {$wpdb->postmeta} WHERE meta_key = %s",
				EventLineupGrowth::CHANGED_META_KEY
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Meta values have no index, so filtering them in SQL would read the same rows.
		$after   = array( $cursor['changed_at'], $cursor['id'] );
		$changes = array();
		foreach ( array_merge( $edited, $imported ) as $row ) {
			$changed_at = (string) $row->changed_at;
			$event_id   = (int) $row->ID;
			if ( array( $changed_at, $event_id ) > $after && $changed_at <= $until ) {
				$changes[ $changed_at . ':' . $event_id ] = array(
					'ID'         => $event_id,
					'changed_at' => $changed_at,
				);
			}
		}
		usort( $changes, static fn( array $a, array $b ): int => array( $a['changed_at'], $a['ID'] ) <=> array( $b['changed_at'], $b['ID'] ) );
		return array_slice( $changes, 0, $limit );
	}

	/**
	 * Store the cursor and the counts so far.
	 *
	 * @param array $state Stored state.
	 */
	private function save_progress( array &$state ): void {
		$state['run'] = array(
			'totals' => $this->totals,
			'flows'  => $this->flows,
		);
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Store the finished run and warn about flows with a sudden jump.
	 *
	 * @param array $state  Stored state.
	 * @param array $totals Totals of the run.
	 * @param int   $now    Unix time of the run.
	 * @return int[] Flows with a jump.
	 */
	private function close_run( array $state, array $totals, int $now ): array {
		$jumps = array();
		foreach ( $this->flows as $flow_id => $flagged ) {
			$recent = $state['flows'][ $flow_id ]['flagged'] ?? array();
			if ( $flow_id > 0
				&& count( $recent ) >= self::JUMP_MIN_RUNS
				&& $flagged >= self::JUMP_MIN_EVENTS
				&& $flagged > self::JUMP_FACTOR * array_sum( $recent ) / count( $recent ) ) {
				$jumps[ $flow_id ] = array(
					'flow_id'     => $flow_id,
					'flagged'     => $flagged,
					'recent_runs' => $recent,
				);
			}
			$recent[] = $flagged;

			$state['flows'][ $flow_id ] = array(
				'flagged' => array_slice( $recent, -self::RECENT_RUNS ),
				'seen'    => $now,
			);
		}
		$state['flows'] = array_filter( $state['flows'], static fn( array $flow ): bool => $flow['seen'] > $now - self::FLOW_MAX_AGE );
		$state['runs']  = array_slice( array_merge( $state['runs'], array( $totals + array( 'flow_jumps' => array_keys( $jumps ) ) ) ), -self::RECENT_RUNS );
		$state['run']   = null;
		update_option( self::STATE_OPTION, $state, false );

		foreach ( $jumps as $jump ) {
			do_action( 'datamachine_log', 'warning', 'Sudden jump in flagged events from one flow. This may be a new import bug.', $jump );
		}
		return array_keys( $jumps );
	}

	/**
	 * @return array{cursor:array{changed_at:string, id:int}|null, run:array|null, runs:array[], flows:array<int, array{flagged:int[], seen:int}>, performer_maintenance:array}
	 */
	private static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'cursor'                => $state['cursor'] ?? null,
			'run'                   => $state['run'] ?? null,
			'runs'                  => $state['runs'] ?? array(),
			'flows'                 => $state['flows'] ?? array(),
			'performer_maintenance' => $state['performer_maintenance'] ?? array(),
		);
	}
}
