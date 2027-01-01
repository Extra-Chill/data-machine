<?php
/**
 * Removes artists that a false duplicate match added to an event.
 *
 * A terms-only merge appends the incoming performers to the matched event. If
 * the match was wrong, they stay on it (#4536). An artist is removed only with
 * evidence on both sides: this event never names it, and a different published
 * event at another venue on the same date does. An event that also names this
 * event's headliner may be the same show, so it is not evidence (#4540).
 *
 * The opt-in shared-stray rule covers artists that leaked through an import
 * batch (#3962) and have no show of their own on that date.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\WordPress\TermAliases;
use DataMachineEvents\Blocks\Calendar\Grouping\MultiDayResolver;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Audit, repair, and restore of wrongly merged lineups.
 */
class EventLineupRepair {

	/** Applied repairs, oldest first; each holds the ordered term IDs before and after. */
	public const RECORD_META_KEY = '_datamachine_event_lineup_repair';

	private const RESTORED_FRAGMENTS_META_KEY = '_datamachine_event_restored_fragments';

	public const ACTION_REMOVE  = 'remove';
	public const ACTION_KEEP    = 'keep';
	public const ACTION_UNCLEAR = 'unclear';
	public const ACTION_SKIP    = 'skip';

	/** Skip reason of an event whose term checks could not be read. */
	public const SKIP_CHECK_FAILED = 'check_failed';

	/**
	 * Unrelated events that must carry an artist unnamed before it is a shared stray.
	 *
	 * One or two can be a real opener whose listings name only the headliner.
	 * Three, each with another headliner and away from this venue, plus the
	 * event under repair make four bills with nothing else in common.
	 */
	public const SHARED_STRAY_MIN_EVENTS = 3;

	/** Most repairs kept per event; the oldest are dropped first. */
	private const MAX_RECORDS = 20;

	/** Most events read per lookup of the shared-stray rule. */
	private const SHARED_STRAY_SCAN_LIMIT = 50;

	/** Size of the cached source lineups above which the cache starts over. */
	private const MAX_LINEUP_BYTES = 8 * MB_IN_BYTES;

	/** Approximate memory of one cache entry besides its text. */
	private const LINEUP_ENTRY_BYTES = 100;

	private const FLOW_META_KEY = '_datamachine_post_flow_id';

	private EventTaxonomyAssigner $assigner;

	private EventCreatingJobs $creating_jobs;

	/** @var array<int, array{own:string, title:string, billing:string, body:string}> Normalized text per event. */
	private array $texts = array();

	/** @var array<int, string|null> Normalized stored source lineup per event; null when it is unknown. */
	private array $lineups = array();

	/** Approximate size of the cached source lineups. */
	private int $lineup_bytes = 0;

	/** @var array<int, array{id:int, name:string, in_title:bool}> Headliner per event. */
	private array $headliners = array();

	/** @var array<int, int[]> Events of the same flow, venue, and date per event. */
	private array $siblings = array();

	/**
	 * @param EventTermChecks|null $checks Term checks that may protect a lineup; defaults to the registered ones.
	 */
	public function __construct( private ?EventTermChecks $checks = null ) {
		$this->assigner      = new EventTaxonomyAssigner();
		$this->creating_jobs = new EventCreatingJobs();
	}

	/**
	 * Free the event texts read so far. Source lineups stay cached, because
	 * they are small, slow to find, and never change.
	 */
	public function forget_events(): void {
		$this->texts      = array();
		$this->headliners = array();
		$this->siblings   = array();
	}

	/**
	 * Classify every artist of the given events. Writes nothing.
	 *
	 * @param int[] $event_ids     Event post IDs.
	 * @param bool  $shared_strays Also apply the shared-stray rule.
	 * @param int[] $artist_ids    Classify only these artists (empty for all).
	 * @return array<int, array{event_id:int, title:string, artist_id:int, artist:string, action:string, reason:string, evidence_event:int}>
	 */
	public function find( array $event_ids, bool $shared_strays = false, array $artist_ids = array() ): array {
		$rows = array();
		foreach ( array_unique( array_map( 'intval', $event_ids ) ) as $event_id ) {
			$skip = $this->skip_reason( $event_id );
			if ( '' !== $skip ) {
				$rows[] = $this->row( $event_id, 0, self::ACTION_SKIP, $skip );
				continue;
			}
			array_push( $rows, ...$this->classify( $event_id, $shared_strays, $artist_ids ) );
		}
		return $rows;
	}

	/**
	 * Remove the artists that find() marks for removal, recording the old order.
	 *
	 * @param int[] $event_ids     Event post IDs.
	 * @param bool  $shared_strays Also apply the shared-stray rule.
	 * @return array{rows:array<int, array{event_id:int, title:string, artist_id:int, artist:string, action:string, reason:string, evidence_event:int}>, removed:int, failed:int[]} Rows as classified, artists removed, and event IDs that failed.
	 */
	public function apply( array $event_ids, bool $shared_strays = false ): array {
		$result   = array(
			'rows'    => $this->find( $event_ids, $shared_strays ),
			'removed' => 0,
			'failed'  => array(),
		);
		$removals = array();
		foreach ( $result['rows'] as $row ) {
			if ( self::ACTION_REMOVE === $row['action'] ) {
				$removals[ $row['event_id'] ][] = $row['artist_id'];
			}
		}

		foreach ( $removals as $event_id => $artist_ids ) {
			if ( $this->remove_artists( $event_id, $artist_ids ) ) {
				$result['removed'] += count( $artist_ids );
			} else {
				$result['failed'][] = $event_id;
			}
		}
		return $result;
	}

	/** Find omissions from a complete bill, only among this exact source's additions. */
	public function withdrawn_artists( int $event_id, string $identity, int $flow_id, array $confirmed, array $bill ): array {
		if ( '' === $identity || ! $bill ) {
			return array();
		}
		$current = $this->assigner->orderedPerformerIds( $event_id )['ids'];
		if ( array_diff( $bill, $current ) ) {
			return array();
		}
		$growth    = EventLineupGrowth::by_artist( $event_id, true );
		$withdrawn = array();
		foreach ( array_diff( $current, $confirmed ) as $id ) {
			$entry = $growth[ $id ] ?? array();
			if ( ( $entry['identity'] ?? '' ) === $identity && $flow_id === $entry['flow_id'] ) {
				$withdrawn[] = $id;
			}
		}
		return $withdrawn && '' === $this->skip_reason( $event_id ) ? $withdrawn : array();
	}

	/**
	 * A fragment must cross a boundary in an explicit event-details bill.
	 * Resolve every bill entry literally to a distinct attached term first.
	 * An overlap within one name cannot distinguish a fragment from a real act.
	 *
	 * @return int[] Redundant artist relationships on this event only.
	 */
	public function billing_fragments( int $event_id ): array {
		if ( 'publish' !== get_post_status( $event_id ) || '' !== $this->fixed_skip_reason( $event_id ) ) {
			return array();
		}
		$bill = array();
		foreach ( parse_blocks( $this->field( $event_id, 'post_content' ) ) as $block ) {
			if ( Event_Post_Type::EVENT_DETAILS_BLOCK_NAME === $block['blockName'] ) {
				$raw = $block['attrs']['performer'] ?? '';
				if ( $bill || ! is_string( $raw ) || '' === trim( $raw ) ) {
					return array();
				}
				$bill = EventPerformers::split( $raw );
			}
		}
		if ( count( $bill ) < 2 || count( $bill ) > 50 || '' !== $this->skip_reason( $event_id ) ) {
			return array();
		}

		$taxonomy = EventPerformers::taxonomy();
		$by_name  = array();
		foreach ( $this->assigner->orderedPerformerIds( $event_id )['ids'] as $id ) {
			$term = get_term( $id, $taxonomy );
			if ( ! $term instanceof \WP_Term ) {
				return array();
			}
			$by_name[ JoinedPerformerBilling::key( $term->name ) ][] = $term;
		}
		// Billings often add punctuation that the stored name lacks ("Act!!!").
		$unpunctuated = array();
		foreach ( array_keys( $by_name ) as $key ) {
			$unpunctuated[ rtrim( (string) $key, '!?. ' ) ][] = (string) $key;
		}
		$kept = array();
		foreach ( $bill as $act ) {
			$key = JoinedPerformerBilling::key( $act );
			if ( ! isset( $by_name[ $key ] ) ) {
				$similar = $unpunctuated[ rtrim( $key, '!?. ' ) ] ?? array();
				$key     = 1 === count( $similar ) ? $similar[0] : $key;
			}
			if ( isset( $kept[ $key ] ) || 1 !== count( $by_name[ $key ] ?? array() ) ) {
				return array();
			}
			$kept[ $key ] = $by_name[ $key ][0]->term_id;
		}

		$title     = JoinedPerformerBilling::key( $this->field( $event_id, 'post_title' ) );
		$restored  = (array) get_post_meta( $event_id, self::RESTORED_FRAGMENTS_META_KEY, true );
		$fragments = array();
		foreach ( array_diff_key( $by_name, $kept ) as $key => $terms ) {
			if ( 1 !== count( $terms ) || $this->contains( $title, (string) $key ) || ! JoinedPerformerBilling::crossesBoundary( (string) $key, array_keys( $kept ) ) ) {
				continue;
			}
			$term = $terms[0];
			if ( in_array( $term->term_id, $restored, true ) || ( class_exists( TermAliases::class ) && ( TermAliases::get( $taxonomy, $term->term_id ) || TermAliases::find( $term->name, $taxonomy ) ) ) ) {
				continue;
			}
			if ( $this->performs_without( $term->term_id, $event_id, array_values( $kept ), $taxonomy ) ) {
				continue;
			}
			$fragments[] = $term->term_id;
		}
		return $fragments;
	}

	/**
	 * Whether an artist has another published event with none of these acts.
	 *
	 * Such an artist is a real act. A billing that was split inside its name
	 * ("North and South" into "North" and "South") must not remove it.
	 */
	private function performs_without( int $artist_id, int $event_id, array $act_ids, string $taxonomy ): bool {
		$others = get_objects_in_term( $artist_id, $taxonomy );
		if ( is_wp_error( $others ) ) {
			return true;
		}
		foreach ( array_diff( array_map( 'intval', $others ), array( $event_id ) ) as $other_id ) {
			if ( Event_Post_Type::POST_TYPE === get_post_type( $other_id ) && 'publish' === get_post_status( $other_id )
				&& ! array_intersect( $act_ids, $this->assigner->orderedPerformerIds( $other_id )['ids'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove artists from an event, recording the old order for restore().
	 *
	 * Refuses a human-owned event and never removes the last artist.
	 *
	 * @param int   $event_id   Event post ID.
	 * @param int[] $artist_ids Artist term IDs.
	 * @param bool  $fragments Whether this was a fragment repair (also exempt on restore).
	 * @return bool Whether exactly these artists were removed.
	 */
	public function remove_artists( int $event_id, array $artist_ids, bool $fragments = false ): bool {
		$taxonomy = EventPerformers::taxonomy();
		$previous = $this->assigner->orderedPerformerIds( $event_id )['ids'];
		$after    = array_values( array_diff( $previous, $artist_ids ) );
		if ( '' === $taxonomy || ! $after || $after === $previous || EventOwnership::isHumanOwned( $event_id ) ) {
			return false;
		}
		// The list is about to change; a later find() must read it again.
		$this->headliners = array();

		$records = $this->records( $event_id );
		$entry   = array(
			'taxonomy'   => $taxonomy,
			'previous'   => $previous,
			'after'      => $after,
			'applied_at' => gmdate( 'c' ),
			'fragments'  => $fragments,
		);
		// No removal without a stored way back.
		if ( ! update_post_meta( $event_id, self::RECORD_META_KEY, array_slice( array_merge( $records, array( $entry ) ), -self::MAX_RECORDS ) ) ) {
			return false;
		}
		// Removing rows leaves term_order of the others, and so their order, as it was.
		$removed = wp_remove_object_terms( $event_id, $artist_ids, $taxonomy );
		if ( true !== $removed || $this->assigner->orderedPerformerIds( $event_id )['ids'] !== $after ) {
			$this->set_performers( $event_id, $previous, $taxonomy );
			$this->save_records( $event_id, $records );
			return false;
		}
		return true;
	}

	/**
	 * The given artists that are on the event but not named by it.
	 *
	 * @param int   $event_id   Event post ID.
	 * @param int[] $artist_ids Artist term IDs.
	 * @return int[]
	 */
	public function unnamed_artists( int $event_id, array $artist_ids ): array {
		return array_values(
			array_filter(
				array_intersect( $this->assigner->orderedPerformerIds( $event_id )['ids'], $artist_ids ),
				fn( int $artist_id ): bool => ! $this->names_own_artist( $event_id, $this->artist_name( $artist_id ) )
			)
		);
	}

	/**
	 * Whether another artist of the event is billed with this one in its name,
	 * like "Cedar Foxes feat. Maple Owl" and "Maple Owl".
	 *
	 * @param int $event_id  Event post ID.
	 * @param int $artist_id Artist term ID.
	 */
	public function is_part_of_other_artist( int $event_id, int $artist_id ): bool {
		$name = $this->artist_name( $artist_id );
		foreach ( array_diff( $this->assigner->orderedPerformerIds( $event_id )['ids'], array( $artist_id ) ) as $other_id ) {
			if ( $this->contains( $this->artist_name( $other_id ), $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a source's lineup text names an artist. Loose, like the event's own text.
	 *
	 * @param string $lineup    Lineup text.
	 * @param int    $artist_id Artist term ID.
	 */
	public function lineup_names_artist( string $lineup, int $artist_id ): bool {
		return $this->contains( $this->normalize( $lineup ), $this->short_name( $this->artist_name( $artist_id ) ) );
	}

	/**
	 * Put back the exact artist list from before the latest applied repair.
	 *
	 * An event whose artists changed since the repair is left alone unless
	 * forced, because restoring would drop that later change. The daily check
	 * does not remove a restored artist again.
	 *
	 * @param int[] $event_ids Event post IDs.
	 * @param bool  $force     Restore even when the artists changed since.
	 * @return array<int, string> `restored`, `no_record`, `changed_since`, or `failed` by event ID.
	 */
	public function restore( array $event_ids, bool $force = false ): array {
		$taxonomy = EventPerformers::taxonomy();
		$results  = array();

		$this->headliners = array();
		foreach ( array_unique( array_map( 'intval', $event_ids ) ) as $event_id ) {
			$records = $this->records( $event_id );
			$entry   = array_pop( $records );
			if ( ! $entry ) {
				$results[ $event_id ] = 'no_record';
				continue;
			}
			if ( '' === $taxonomy || $entry['taxonomy'] !== $taxonomy ) {
				$results[ $event_id ] = 'failed';
				continue;
			}
			if ( ! $force && $this->assigner->orderedPerformerIds( $event_id )['ids'] !== $entry['after'] ) {
				$results[ $event_id ] = 'changed_since';
				continue;
			}
			if ( ! $this->set_performers( $event_id, $entry['previous'], $taxonomy ) ) {
				$results[ $event_id ] = 'failed'; // Keep the record for another try.
				continue;
			}
			$this->save_records( $event_id, $records );
			$restored = array_diff( $entry['previous'], $entry['after'] );
			EventLineupGrowth::forget( $event_id, $restored );
			if ( ! empty( $entry['fragments'] ) ) {
				$excluded = get_post_meta( $event_id, self::RESTORED_FRAGMENTS_META_KEY, true );
				update_post_meta( $event_id, self::RESTORED_FRAGMENTS_META_KEY, array_values( array_unique( array_merge( is_array( $excluded ) ? $excluded : array(), $restored ) ) ) );
			}
			$results[ $event_id ] = 'restored';
		}
		return $results;
	}

	/**
	 * Why an event must not be touched, or ''.
	 *
	 * For a lineup merged on purpose this is the taxonomy whose check says so.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function skip_reason( int $event_id ): string {
		$reason = $this->fixed_skip_reason( $event_id );
		if ( '' !== $reason ) {
			return $reason;
		}
		$protecting = $this->protecting_taxonomies( $event_id );
		return null === $protecting ? self::SKIP_CHECK_FAILED : ( $protecting[0] ?? '' );
	}

	/**
	 * Taxonomies whose check says the lineup is merged on purpose.
	 *
	 * @param int $event_id Event post ID.
	 * @return string[]|null Null when a check failed.
	 */
	public function protecting_taxonomies( int $event_id ): ?array {
		$this->checks = $this->checks ?? EventTermChecks::registered();
		return $this->checks->protecting( $event_id );
	}

	/**
	 * Why an event must not be touched whatever its terms say, or ''.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function fixed_skip_reason( int $event_id ): string {
		$post = get_post( $event_id );
		if ( ! $post || Event_Post_Type::POST_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return 'not_an_event';
		}
		if ( '' === EventPerformers::taxonomy() ) {
			return 'no_performer_taxonomy';
		}
		if ( EventOwnership::isHumanOwned( $event_id ) ) {
			return 'human_owned';
		}
		return '';
	}

	/**
	 * Classify the artists of one event in billing order.
	 *
	 * @param int   $event_id      Event post ID.
	 * @param bool  $shared_strays Also apply the shared-stray rule.
	 * @param int[] $only          Classify only these artists (empty for all).
	 * @return array<int, array{event_id:int, title:string, artist_id:int, artist:string, action:string, reason:string, evidence_event:int}>
	 */
	private function classify( int $event_id, bool $shared_strays, array $only ): array {
		$rows    = array();
		$remove  = 0;
		$artists = $this->assigner->orderedPerformerIds( $event_id )['ids'];
		foreach ( $only ? array_intersect( $artists, $only ) : $artists as $artist_id ) {
			$name = $this->artist_name( $artist_id );
			if ( $this->names_own_artist( $event_id, $name ) ) {
				$rows[] = $this->row( $event_id, $artist_id, self::ACTION_KEEP, 'named_here' );
				continue;
			}
			if ( null === $this->source_lineup( $event_id ) ) {
				// The import may have named the artist, so nothing is certain.
				$rows[] = $this->row( $event_id, $artist_id, self::ACTION_UNCLEAR, 'source_unknown' );
				continue;
			}
			$found = $this->find_other_event( $event_id, $artist_id, $name );
			if ( $found['evidence'] ) {
				$rows[] = $this->row( $event_id, $artist_id, self::ACTION_REMOVE, 'named_at_other_event', $found['evidence'] );
				++$remove;
				continue;
			}
			if ( $found['same_show'] ) {
				$rows[] = $this->row( $event_id, $artist_id, self::ACTION_UNCLEAR, 'same_show', $found['same_show'] );
				continue;
			}
			$stray = $shared_strays ? $this->find_shared_stray( $event_id, $artist_id, $name ) : 0;
			if ( $stray ) {
				$rows[] = $this->row( $event_id, $artist_id, self::ACTION_REMOVE, 'shared_stray', $stray );
				++$remove;
				continue;
			}
			$rows[] = $this->row( $event_id, $artist_id, self::ACTION_UNCLEAR, 'no_other_event' );
		}

		// Never empty the lineup: leaked artists were appended, so keep the first.
		if ( isset( $rows[0] ) && $remove > 0 && count( $artists ) === $remove ) {
			$rows[0]['action'] = self::ACTION_UNCLEAR;
			$rows[0]['reason'] = 'last_artist';
		}
		return $rows;
	}

	/**
	 * Another published event on the same date, at a different venue, that names the artist.
	 *
	 * One that also names this event's headliner may be the same show under
	 * another venue name, or the same tour. It is reported apart and proves nothing.
	 *
	 * @param int    $event_id  Event post ID.
	 * @param int    $artist_id Artist term ID.
	 * @param string $name      Normalized artist name.
	 * @return array{evidence:int, same_show:int} Event IDs, or 0.
	 */
	private function find_other_event( int $event_id, int $artist_id, string $name ): array {
		$same_show = 0;
		$headliner = $this->headliner( $event_id );
		$ids       = get_objects_in_term( $artist_id, EventPerformers::taxonomy() );
		foreach ( is_wp_error( $ids ) ? array() : array_map( 'intval', $ids ) as $other_id ) {
			if ( $other_id !== $event_id
				&& Event_Post_Type::POST_TYPE === get_post_type( $other_id )
				&& 'publish' === get_post_status( $other_id )
				&& $this->dates_overlap( $event_id, $other_id )
				&& $this->venues_differ( $event_id, $other_id )
				&& $this->text( $event_id )['title'] !== $this->text( $other_id )['title']
				&& $this->names_other_artist( $other_id, $name ) ) {
				if ( $headliner['id'] !== $artist_id && '' !== $headliner['name'] && $this->may_name_artist( $other_id, $headliner['name'] ) ) {
					$same_show = $other_id;
					continue;
				}
				return array(
					'evidence'  => $other_id,
					'same_show' => 0,
				);
			}
		}
		return array(
			'evidence'  => 0,
			'same_show' => $same_show,
		);
	}

	/**
	 * The artist an event is billed under.
	 *
	 * The first one in the title; else the first one the event names; else the
	 * first in the list, because leaked artists were appended.
	 *
	 * @param int $event_id Event post ID.
	 * @return array{id:int, name:string, in_title:bool} ID 0 when the event has no artists.
	 */
	private function headliner( int $event_id ): array {
		if ( isset( $this->headliners[ $event_id ] ) ) {
			return $this->headliners[ $event_id ];
		}
		$artists = array();
		foreach ( $this->assigner->orderedPerformerIds( $event_id )['ids'] as $artist_id ) {
			$name = $this->artist_name( $artist_id );
			if ( '' !== $name ) {
				$artists[ $artist_id ] = $name;
			}
		}

		$title    = $this->text( $event_id )['title'];
		$id       = 0;
		$position = PHP_INT_MAX;
		foreach ( $artists as $artist_id => $name ) {
			$short = $this->short_name( $name );
			$at    = $this->contains( $title, $short ) ? (int) strpos( ' ' . $title, ' ' . $short ) : PHP_INT_MAX;
			if ( $at < $position ) {
				$id       = $artist_id;
				$position = $at;
			}
		}
		$in_title = 0 !== $id;
		if ( ! $in_title ) {
			$id = (int) array_key_first( $artists );
			foreach ( $artists as $artist_id => $name ) {
				if ( $this->names_own_artist( $event_id, $name ) ) {
					$id = $artist_id;
					break;
				}
			}
		}

		$this->headliners[ $event_id ] = array(
			'id'       => $id,
			'name'     => $artists[ $id ] ?? '',
			'in_title' => $in_title,
		);
		return $this->headliners[ $event_id ];
	}

	/**
	 * Whether an artist this event does not name is a shared stray of its flow.
	 *
	 * True when enough unrelated events of the flow also list the artist without
	 * naming it. Unrelated means another headliner and another venue, so house
	 * bands and resident DJs do not count. Events whose title names none of
	 * their artists (club nights, multi-DJ bills) are never used or changed.
	 *
	 * @param int    $event_id  Event post ID.
	 * @param int    $artist_id Artist term ID.
	 * @param string $name      Normalized artist name.
	 * @return int The first such event, or 0 when the artist stays.
	 */
	private function find_shared_stray( int $event_id, int $artist_id, string $name ): int {
		$flow_id   = (int) get_post_meta( $event_id, self::FLOW_META_KEY, true );
		$headliner = $this->headliner( $event_id );
		if ( $flow_id <= 0 || ! $headliner['in_title'] ) {
			return 0;
		}

		$unrelated = array();
		foreach ( $this->flow_events_with_artist( $flow_id, $artist_id, $event_id ) as $other_id ) {
			if ( $this->headliner( $other_id )['in_title']
				&& $this->venues_differ( $event_id, $other_id )
				&& ! $this->may_name_artist( $other_id, $name )
				&& $this->is_unrelated( $other_id, array_merge( array( $event_id ), $unrelated ) )
				&& '' === $this->skip_reason( $other_id ) ) {
				$unrelated[] = $other_id;
				if ( count( $unrelated ) >= self::SHARED_STRAY_MIN_EVENTS ) {
					break;
				}
			}
		}
		if ( count( $unrelated ) < self::SHARED_STRAY_MIN_EVENTS
			|| $this->shares_a_bill( $artist_id, $name, $headliner )
			|| $this->is_named_by_sibling( $event_id, $flow_id, $name ) ) {
			return 0;
		}
		return $unrelated[0];
	}

	/**
	 * Whether an event and each of the others do not name each other's headliner.
	 *
	 * @param int   $event_id  Event post ID.
	 * @param int[] $other_ids Other event post IDs.
	 */
	private function is_unrelated( int $event_id, array $other_ids ): bool {
		$headliner = $this->headliner( $event_id )['name'];
		foreach ( $other_ids as $other_id ) {
			if ( $this->may_name_artist( $event_id, $this->headliner( $other_id )['name'] )
				|| $this->may_name_artist( $other_id, $headliner ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Published events of a flow that list an artist, newest first.
	 *
	 * Capped: events beyond the cap can only add to the count, so missing them
	 * keeps the artist.
	 *
	 * @param int $flow_id   Flow ID.
	 * @param int $artist_id Artist term ID.
	 * @param int $event_id  Event to leave out.
	 * @return int[]
	 */
	private function flow_events_with_artist( int $flow_id, int $artist_id, int $event_id ): array {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off repair; starts from the artist's few events instead of the whole flow.
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
				WHERE tt.term_id = %d AND tt.taxonomy = %s AND p.post_type = %s AND p.post_status = 'publish'
				AND m.meta_key = %s AND m.meta_value = %s AND p.ID <> %d
				ORDER BY p.ID DESC LIMIT %d",
				$artist_id,
				EventPerformers::taxonomy(),
				Event_Post_Type::POST_TYPE,
				self::FLOW_META_KEY,
				(string) $flow_id,
				$event_id,
				self::SHARED_STRAY_SCAN_LIMIT
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Whether any published event, on any date, bills the artist with the headliner.
	 *
	 * That makes the artist likely real support on this tour. More shared events
	 * than the scan limit also count as true, because they cannot all be read.
	 *
	 * @param int                                       $artist_id Artist term ID.
	 * @param string                                    $name      Normalized artist name.
	 * @param array{id:int, name:string, in_title:bool} $headliner Headliner of the event under repair.
	 */
	private function shares_a_bill( int $artist_id, string $name, array $headliner ): bool {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off repair; the term APIs cannot intersect two terms with a limit.
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->term_relationships} tr2 ON tr2.object_id = tr.object_id
				INNER JOIN {$wpdb->term_taxonomy} tt2 ON tt2.term_taxonomy_id = tr2.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				WHERE tt.term_id = %d AND tt.taxonomy = %s AND tt2.term_id = %d AND tt2.taxonomy = %s
				AND p.post_type = %s AND p.post_status = 'publish'
				LIMIT %d",
				$artist_id,
				EventPerformers::taxonomy(),
				$headliner['id'],
				EventPerformers::taxonomy(),
				Event_Post_Type::POST_TYPE,
				self::SHARED_STRAY_SCAN_LIMIT + 1
			)
		);
		if ( count( $ids ) > self::SHARED_STRAY_SCAN_LIMIT ) {
			return true;
		}
		foreach ( array_map( 'intval', $ids ) as $other_id ) {
			if ( $this->may_name_artist( $other_id, $name ) && $this->may_name_artist( $other_id, $headliner['name'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether another event of the flow at the same venue and date names the artist.
	 *
	 * It need not list the artist, so this looks up the events by date.
	 *
	 * @param int    $event_id Event post ID.
	 * @param int    $flow_id  Flow ID.
	 * @param string $name     Normalized artist name.
	 */
	private function is_named_by_sibling( int $event_id, int $flow_id, string $name ): bool {
		$dates = $this->dates( $event_id );
		if ( ! $dates ) {
			return true; // The date is unknown, so this cannot be ruled out.
		}
		if ( ! isset( $this->siblings[ $event_id ] ) ) {
			global $wpdb;
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off repair; one indexed date lookup per event.
				$wpdb->prepare(
					"SELECT DISTINCT p.ID FROM %i d
					INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id
					INNER JOIN {$wpdb->postmeta} m ON m.post_id = d.post_id
					WHERE d.start_datetime <= %s AND d.effective_end >= %s AND p.post_type = %s
					AND p.post_status NOT IN ( 'trash', 'auto-draft' ) AND m.meta_key = %s AND m.meta_value = %s AND p.ID <> %d",
					EventDatesTable::table_name(),
					$dates['end'] . ' 23:59:59',
					$dates['start'] . ' 00:00:00',
					Event_Post_Type::POST_TYPE,
					self::FLOW_META_KEY,
					(string) $flow_id,
					$event_id
				)
			);

			$this->siblings[ $event_id ] = array_values(
				array_filter(
					array_map( 'intval', $ids ),
					fn( int $other_id ): bool => $this->dates_overlap( $event_id, $other_id ) && ! $this->venues_differ( $event_id, $other_id )
				)
			);
		}
		foreach ( $this->siblings[ $event_id ] as $other_id ) {
			if ( $this->may_name_artist( $other_id, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the event's own listing names the artist, for callers outside the repair.
	 *
	 * An artist without a usable name is never named.
	 *
	 * @param int $event_id  Event post ID.
	 * @param int $artist_id Artist term ID.
	 */
	public function names_artist( int $event_id, int $artist_id ): bool {
		$name = $this->artist_name( $artist_id );
		return '' !== $name && $this->names_own_artist( $event_id, $name );
	}

	/**
	 * Whether the event itself names the artist. Loose, because a match keeps it.
	 *
	 * The first two words are enough, so "Dan Nimmer" covers the term "Dan
	 * Nimmer Trio".
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $name     Normalized artist name.
	 */
	private function names_own_artist( int $event_id, string $name ): bool {
		if ( '' === $name ) {
			return true; // Nothing to compare, so no evidence for removal.
		}
		$short = $this->short_name( $name );
		return $this->contains( $this->text( $event_id )['own'], $short )
			|| $this->contains( (string) $this->source_lineup( $event_id ), $short );
	}

	/**
	 * Whether the event names the artist or its source lineup is unknown.
	 *
	 * For checks where an event that does not name the artist supports a removal.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $name     Normalized artist name.
	 */
	private function may_name_artist( int $event_id, string $name ): bool {
		return $this->names_own_artist( $event_id, $name ) || null === $this->source_lineup( $event_id );
	}

	/**
	 * First two words of a normalized name, enough for a loose match.
	 *
	 * @param string $name Normalized artist name.
	 */
	private function short_name( string $name ): string {
		return implode( ' ', array_slice( explode( ' ', $name ), 0, 2 ) );
	}

	/**
	 * Whether another event names the artist. Strict, because a match removes it.
	 *
	 * A one-word name in running text may be an ordinary word, so it must be in
	 * the title or the billing.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $name     Normalized artist name.
	 */
	private function names_other_artist( int $event_id, string $name ): bool {
		$text = $this->text( $event_id );
		return $this->contains( $text['title'], $name )
			|| $this->contains( $text['billing'], $name )
			|| ( str_contains( $name, ' ' ) && $this->contains( $text['body'], $name ) )
			|| $this->contains( (string) $this->source_lineup( $event_id ), $name );
	}

	/**
	 * Normalized text of an event.
	 *
	 * @param int $event_id Event post ID.
	 * @return array{own:string, title:string, billing:string, body:string} `own` covers every field, including block attributes.
	 */
	private function text( int $event_id ): array {
		if ( isset( $this->texts[ $event_id ] ) ) {
			return $this->texts[ $event_id ];
		}
		$title   = $this->field( $event_id, 'post_title' );
		$content = $this->field( $event_id, 'post_content' );
		// Keep words of neighboring elements apart.
		$body    = wp_strip_all_tags( str_replace( '<', ' <', $content ) );
		$billing = '';
		$strings = array();
		$blocks  = parse_blocks( $content );
		while ( $blocks ) {
			$block = array_shift( $blocks );
			array_push( $blocks, ...$block['innerBlocks'] );
			if ( Event_Post_Type::EVENT_DETAILS_BLOCK_NAME === $block['blockName'] ) {
				$performer = $block['attrs']['performer'] ?? '';
				$billing  .= ' | ' . ( is_string( $performer ) ? $performer : '' );
			}
			$attrs = $block['attrs'];
			array_walk_recursive(
				$attrs,
				static function ( $value ) use ( &$strings ): void {
					if ( is_string( $value ) ) {
						$strings[] = $value;
					}
				}
			);
		}
		$excerpt = $this->field( $event_id, 'post_excerpt' );

		$this->texts[ $event_id ] = array(
			'own'     => $this->normalize( implode( ' | ', array_merge( array( $title, $excerpt, $body ), $strings ) ) ),
			'title'   => $this->normalize( $title ),
			'billing' => $this->normalize( $billing ),
			'body'    => $this->normalize( $body ),
		);
		return $this->texts[ $event_id ];
	}

	/**
	 * Performers in the source data of the import that created the event.
	 *
	 * Only the creating job stores the event ID, so a show that was merged into
	 * the event never counts. The lineup is gone when the job was deleted.
	 *
	 * @param int $event_id Event post ID.
	 * @return string|null Normalized names, '' when there are none, or null when the job may exist but was not found.
	 */
	private function source_lineup( int $event_id ): ?string {
		if ( array_key_exists( $event_id, $this->lineups ) ) {
			return $this->lineups[ $event_id ];
		}
		$jobs   = $this->creating_jobs->engine_data( $event_id );
		$lineup = null;
		if ( null !== $jobs ) {
			$names = array();
			foreach ( $jobs as $data ) {
				$names   = array_merge( $names, array_filter( EventPerformers::fromPayload( $data ), 'is_string' ) );
				$names[] = is_string( $data['performer'] ?? null ) ? $data['performer'] : '';
			}
			$lineup = $this->normalize( implode( ' | ', $names ) );
		}

		$bytes = strlen( (string) $lineup ) + self::LINEUP_ENTRY_BYTES;
		if ( $this->lineup_bytes + $bytes > self::MAX_LINEUP_BYTES ) {
			$this->lineups      = array();
			$this->lineup_bytes = 0;
		}
		$this->lineups[ $event_id ] = $lineup;
		$this->lineup_bytes        += $bytes;
		return $lineup;
	}

	/**
	 * Whether two events share a calendar date.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $other_id Other event post ID.
	 */
	private function dates_overlap( int $event_id, int $other_id ): bool {
		$first  = $this->dates( $event_id );
		$second = $this->dates( $other_id );
		if ( ! $first || ! $second || $first['start'] > $second['end'] || $second['start'] > $first['end'] ) {
			return false;
		}
		if ( $first['days'] && $second['days'] ) {
			return array() !== array_intersect( $first['days'], $second['days'] );
		}
		$range = $first['days'] ? $second : $first;
		$days  = $first['days'] ? $first['days'] : $second['days'];
		foreach ( $days as $day ) {
			if ( $day >= $range['start'] && $day <= $range['end'] ) {
				return true;
			}
		}
		return ! $days;
	}

	/**
	 * First and last date of an event, and its listed days when it has them.
	 *
	 * @param int $event_id Event post ID.
	 * @return array{start:string, end:string, days:string[]}|null
	 */
	private function dates( int $event_id ): ?array {
		$row = EventDatesTable::get( $event_id );
		if ( ! $row ) {
			return null;
		}
		$start = substr( (string) $row->start_datetime, 0, 10 );
		$end   = substr( (string) $row->end_datetime, 0, 10 );
		// A show that ends after midnight belongs to the evening it started.
		if ( $end < $start || MultiDayResolver::is_same_night_end( $start, $end, substr( (string) $row->end_datetime, 11 ) ) ) {
			$end = $start;
		}
		$days = array();
		foreach ( parse_blocks( $this->field( $event_id, 'post_content' ) ) as $block ) {
			if ( Event_Post_Type::EVENT_DETAILS_BLOCK_NAME === $block['blockName'] ) {
				$days = array_values( array_filter( (array) ( $block['attrs']['occurrenceDates'] ?? array() ), 'is_string' ) );
				break;
			}
		}
		return array(
			'start' => $days ? min( $start, min( $days ) ) : $start,
			'end'   => $days ? max( $end, max( $days ) ) : $end,
			'days'  => $days,
		);
	}

	/**
	 * Whether two events are at clearly different venues.
	 *
	 * Two terms for one place (a spelling variant or the same street address)
	 * may hold the same show twice, so they do not count as different.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $other_id Other event post ID.
	 */
	private function venues_differ( int $event_id, int $other_id ): bool {
		$first  = $this->term_ids( $event_id, 'venue' );
		$second = $this->term_ids( $other_id, 'venue' );
		if ( ! $first || ! $second || array_intersect( $first, $second ) ) {
			return false;
		}
		foreach ( $first as $a ) {
			foreach ( $second as $b ) {
				$one = $this->venue_keys( $a );
				$two = $this->venue_keys( $b );
				if ( $one['name'] === $two['name'] || ( '' !== $one['street'] && $one['street'] === $two['street'] ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Comparison keys of a venue.
	 *
	 * @param int $venue_id Venue term ID.
	 * @return array{name:string, street:string}
	 */
	private function venue_keys( int $venue_id ): array {
		$venue = get_term( $venue_id, 'venue' );
		return array(
			'name'   => Venue_Taxonomy::venue_variant_key(
				$venue instanceof \WP_Term ? $venue->name : '',
				(string) get_term_meta( $venue_id, '_venue_state', true ),
				(string) get_term_meta( $venue_id, '_venue_city', true )
			),
			'street' => Venue_Taxonomy::street_identity_key( (string) get_term_meta( $venue_id, '_venue_address', true ) ),
		);
	}

	/**
	 * Lowercase words separated by single spaces, without accents or punctuation.
	 *
	 * @param string $text Text.
	 */
	private function normalize( string $text ): string {
		$text = TextNormalization::decode_entities( TextNormalization::decode_entities( $text ) );
		$text = mb_strtolower( remove_accents( $text ), 'UTF-8' );
		$text = (string) preg_replace( "/['`\x{B4}\x{2018}\x{2019}\x{201B}\x{2BB}\x{2BC}\x{2032}\x{FF07}]/u", '', $text );
		$text = (string) preg_replace( '/&|(?<=\s)\+(?=\s)/u', ' and ', $text );
		return trim( (string) preg_replace( '/[^\p{L}\p{M}\p{N}]+/u', ' ', $text ) );
	}

	/**
	 * Whether normalized text contains a whole normalized phrase.
	 *
	 * A possessive ("Marcus Printup's") also counts.
	 *
	 * @param string $text   Normalized text.
	 * @param string $phrase Normalized phrase.
	 */
	private function contains( string $text, string $phrase ): bool {
		return '' !== $phrase
			&& ( str_contains( ' ' . $text . ' ', ' ' . $phrase . ' ' ) || str_contains( ' ' . $text . ' ', ' ' . $phrase . 's ' ) );
	}

	/**
	 * Normalized artist name without a leading article.
	 *
	 * @param int $artist_id Artist term ID.
	 */
	private function artist_name( int $artist_id ): string {
		$term = get_term( $artist_id, EventPerformers::taxonomy() );
		$name = $this->normalize( $term instanceof \WP_Term ? $term->name : '' );
		return (string) preg_replace( '/^the (?=\S)/', '', $name );
	}

	/**
	 * Replace the artists with an ordered list.
	 *
	 * @param int    $event_id Event post ID.
	 * @param int[]  $ids      Ordered term IDs.
	 * @param string $taxonomy Performer taxonomy.
	 * @return bool Whether the event now has exactly this list.
	 */
	private function set_performers( int $event_id, array $ids, string $taxonomy ): bool {
		$result = wp_set_object_terms( $event_id, $ids, $taxonomy, false );
		return ! is_wp_error( $result ) && $this->assigner->orderedPerformerIds( $event_id )['ids'] === $ids;
	}

	/**
	 * Stored repairs of an event, oldest first.
	 *
	 * @param int $event_id Event post ID.
	 * @return array<int, array{taxonomy:string, previous:int[], after:int[], applied_at:string, fragments?:bool}>
	 */
	private function records( int $event_id ): array {
		$records = get_post_meta( $event_id, self::RECORD_META_KEY, true );
		return is_array( $records ) ? $records : array();
	}

	/**
	 * Store the repairs of an event, or drop the meta when none are left.
	 *
	 * @param int   $event_id Event post ID.
	 * @param array $records  Repairs, oldest first.
	 */
	private function save_records( int $event_id, array $records ): void {
		if ( $records ) {
			update_post_meta( $event_id, self::RECORD_META_KEY, $records );
		} else {
			delete_post_meta( $event_id, self::RECORD_META_KEY );
		}
	}

	/**
	 * Unfiltered post field of an event.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $field    Post field.
	 */
	private function field( int $event_id, string $field ): string {
		$value = get_post_field( $field, $event_id, 'raw' );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Term IDs of an event in one taxonomy.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return int[]
	 */
	private function term_ids( int $event_id, string $taxonomy ): array {
		$ids = wp_get_post_terms( $event_id, $taxonomy, array( 'fields' => 'ids' ) );
		return is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
	}

	/**
	 * Build one report row.
	 *
	 * @param int    $event_id  Event post ID.
	 * @param int    $artist_id Artist term ID (0 for a skipped event).
	 * @param string $action    One of the ACTION_* values.
	 * @param string $reason    Why.
	 * @param int    $other_id  Event that names the artist, or for a shared stray another event that lists it unnamed.
	 * @return array{event_id:int, title:string, artist_id:int, artist:string, action:string, reason:string, evidence_event:int}
	 */
	private function row( int $event_id, int $artist_id, string $action, string $reason, int $other_id = 0 ): array {
		$artist = $artist_id ? get_term( $artist_id, EventPerformers::taxonomy() ) : null;
		return array(
			'event_id'       => $event_id,
			'title'          => $this->field( $event_id, 'post_title' ),
			'artist_id'      => $artist_id,
			'artist'         => $artist instanceof \WP_Term ? $artist->name : '',
			'action'         => $action,
			'reason'         => $reason,
			'evidence_event' => $other_id,
		);
	}
}
