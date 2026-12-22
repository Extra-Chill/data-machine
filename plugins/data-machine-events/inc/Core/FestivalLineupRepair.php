<?php
/**
 * Removes artists that a false festival match added to an event.
 *
 * Shows used to merge on an ordinary word such as "Jazz" (#4527). The merge
 * appended the incoming performers to the matched event, and they stayed after
 * the festival term was removed (#4536). An artist is removed only with
 * evidence on both sides: this event never names it, and a different published
 * event at another venue on the same date does.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachineEvents\Blocks\Calendar\Grouping\MultiDayResolver;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Audit, repair, and restore of wrongly merged lineups.
 */
class FestivalLineupRepair {

	/** Applied repairs, oldest first; each holds the ordered term IDs before and after. */
	public const RECORD_META_KEY = '_datamachine_event_lineup_repair';

	public const ACTION_REMOVE  = 'remove';
	public const ACTION_KEEP    = 'keep';
	public const ACTION_UNCLEAR = 'unclear';
	public const ACTION_SKIP    = 'skip';

	private EventTaxonomyAssigner $assigner;

	/** @var array<int, array{own:string, title:string, billing:string, body:string}> Normalized text per event. */
	private array $texts = array();

	/** @var array<int, string> Normalized stored source lineup per event. */
	private array $lineups = array();

	public function __construct() {
		$this->assigner = new EventTaxonomyAssigner();
	}

	/**
	 * Classify every artist of the given events. Writes nothing.
	 *
	 * @param int[] $event_ids Event post IDs.
	 * @return array<int, array{event_id:int, title:string, artist_id:int, artist:string, action:string, reason:string, evidence_event:int}>
	 */
	public function find( array $event_ids ): array {
		$rows = array();
		foreach ( array_unique( array_map( 'intval', $event_ids ) ) as $event_id ) {
			$skip = $this->skip_reason( $event_id );
			if ( '' !== $skip ) {
				$rows[] = $this->row( $event_id, 0, self::ACTION_SKIP, $skip );
				continue;
			}
			array_push( $rows, ...$this->classify( $event_id ) );
		}
		return $rows;
	}

	/**
	 * Remove the artists that find() marks for removal, recording the old order.
	 *
	 * @param int[] $event_ids Event post IDs.
	 * @return array{rows:array<int, array{event_id:int, title:string, artist_id:int, artist:string, action:string, reason:string, evidence_event:int}>, removed:int, failed:int[]} Rows as classified, artists removed, and event IDs that failed.
	 */
	public function apply( array $event_ids ): array {
		$result   = array(
			'rows'    => $this->find( $event_ids ),
			'removed' => 0,
			'failed'  => array(),
		);
		$taxonomy = EventPerformers::taxonomy();
		$removals = array();
		foreach ( $result['rows'] as $row ) {
			if ( self::ACTION_REMOVE === $row['action'] ) {
				$removals[ $row['event_id'] ][] = $row['artist_id'];
			}
		}

		foreach ( $removals as $event_id => $artist_ids ) {
			$previous = $this->assigner->orderedPerformerIds( $event_id )['ids'];
			$after    = array_values( array_diff( $previous, $artist_ids ) );
			$records  = $this->records( $event_id );
			$entry    = array(
				'taxonomy'   => $taxonomy,
				'previous'   => $previous,
				'after'      => $after,
				'applied_at' => gmdate( 'c' ),
			);
			// No removal without a stored way back.
			if ( ! $after || ! update_post_meta( $event_id, self::RECORD_META_KEY, array_merge( $records, array( $entry ) ) ) ) {
				$result['failed'][] = $event_id;
				continue;
			}
			// Removing rows leaves term_order of the others, and so their order, as it was.
			$removed = wp_remove_object_terms( $event_id, $artist_ids, $taxonomy );
			if ( true !== $removed || $this->assigner->orderedPerformerIds( $event_id )['ids'] !== $after ) {
				$this->set_performers( $event_id, $previous, $taxonomy );
				$this->save_records( $event_id, $records );
				$result['failed'][] = $event_id;
				continue;
			}
			$result['removed'] += count( $artist_ids );
		}
		return $result;
	}

	/**
	 * Put back the exact artist list from before the latest applied repair.
	 *
	 * An event whose artists changed since the repair is left alone unless
	 * forced, because restoring would drop that later change.
	 *
	 * @param int[] $event_ids Event post IDs.
	 * @param bool  $force     Restore even when the artists changed since.
	 * @return array<int, string> `restored`, `no_record`, `changed_since`, or `failed` by event ID.
	 */
	public function restore( array $event_ids, bool $force = false ): array {
		$taxonomy = EventPerformers::taxonomy();
		$results  = array();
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
			$results[ $event_id ] = 'restored';
		}
		return $results;
	}

	/**
	 * Why an event must not be touched, or ''.
	 *
	 * @param int $event_id Event post ID.
	 */
	private function skip_reason( int $event_id ): string {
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
		return $this->has_festival( $post ) ? 'festival' : '';
	}

	/**
	 * Whether the event may be a real festival, whose lineup is merged on purpose.
	 *
	 * Only a term the festival-term repair would remove by itself is known to
	 * be false. Any other festival term, or a festival title, counts as real.
	 *
	 * @param \WP_Post $post Event.
	 */
	private function has_festival( \WP_Post $post ): bool {
		if ( preg_match( '/(?<!\p{L})\p{L}*fest(?:ival)?(?!\p{L})/iu', $post->post_title ) ) {
			return true;
		}
		if ( ! taxonomy_exists( 'festival' ) ) {
			return false;
		}
		$festivals = $this->term_ids( $post->ID, 'festival' );
		if ( ! $festivals ) {
			return false;
		}
		$derived = array();
		foreach ( FestivalTermRepair::find( 0, array( $post->ID ) ) as $row ) {
			if ( $row['removable'] ) {
				$derived[] = $row['festival_id'];
			}
		}
		return array() !== array_diff( $festivals, $derived );
	}

	/**
	 * Classify the artists of one event in billing order.
	 *
	 * @param int $event_id Event post ID.
	 * @return array<int, array{event_id:int, title:string, artist_id:int, artist:string, action:string, reason:string, evidence_event:int}>
	 */
	private function classify( int $event_id ): array {
		$rows   = array();
		$remove = 0;
		foreach ( $this->assigner->orderedPerformerIds( $event_id )['ids'] as $artist_id ) {
			$name = $this->artist_name( $artist_id );
			if ( $this->names_own_artist( $event_id, $name ) ) {
				$rows[] = $this->row( $event_id, $artist_id, self::ACTION_KEEP, 'named_here' );
				continue;
			}
			$other = $this->find_other_event( $event_id, $artist_id, $name );
			if ( ! $other ) {
				$rows[] = $this->row( $event_id, $artist_id, self::ACTION_UNCLEAR, 'no_other_event' );
				continue;
			}
			$rows[] = $this->row( $event_id, $artist_id, self::ACTION_REMOVE, 'named_at_other_event', $other );
			++$remove;
		}

		// Never empty the lineup: leaked artists were appended, so keep the first.
		if ( $remove > 0 && count( $rows ) === $remove ) {
			$rows[0]['action'] = self::ACTION_UNCLEAR;
			$rows[0]['reason'] = 'last_artist';
		}
		return $rows;
	}

	/**
	 * Another published event on the same date, at a different venue, that names the artist.
	 *
	 * @param int    $event_id  Event post ID.
	 * @param int    $artist_id Artist term ID.
	 * @param string $name      Normalized artist name.
	 * @return int Event ID, or 0.
	 */
	private function find_other_event( int $event_id, int $artist_id, string $name ): int {
		$ids = get_objects_in_term( $artist_id, EventPerformers::taxonomy() );
		foreach ( is_wp_error( $ids ) ? array() : array_map( 'intval', $ids ) as $other_id ) {
			if ( $other_id !== $event_id
				&& Event_Post_Type::POST_TYPE === get_post_type( $other_id )
				&& 'publish' === get_post_status( $other_id )
				&& $this->dates_overlap( $event_id, $other_id )
				&& $this->venues_differ( $event_id, $other_id )
				&& $this->text( $event_id )['title'] !== $this->text( $other_id )['title']
				&& $this->names_other_artist( $other_id, $name ) ) {
				return $other_id;
			}
		}
		return 0;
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
		$short = implode( ' ', array_slice( explode( ' ', $name ), 0, 2 ) );
		return $this->contains( $this->text( $event_id )['own'], $short )
			|| $this->contains( $this->source_lineup( $event_id ), $short );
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
			|| $this->contains( $this->source_lineup( $event_id ), $name );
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
	 * @return string Normalized names, or ''.
	 */
	private function source_lineup( int $event_id ): string {
		if ( isset( $this->lineups[ $event_id ] ) ) {
			return $this->lineups[ $event_id ];
		}
		$this->lineups[ $event_id ] = '';

		$created = strtotime( $this->field( $event_id, 'post_date_gmt' ) . ' UTC' );
		if ( ! class_exists( Jobs::class ) || ! $created || $created < 0 ) {
			return '';
		}
		global $wpdb;
		// The post is created while its job runs; the date range keeps this on an index.
		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off repair; the jobs API has no lookup by event.
			$wpdb->prepare(
				'SELECT engine_data FROM %i WHERE created_at BETWEEN %s AND %s AND engine_data LIKE %s',
				( new Jobs() )->get_table_name(),
				gmdate( 'Y-m-d H:i:s', $created - WEEK_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', $created + DAY_IN_SECONDS ),
				'%' . $wpdb->esc_like( '"event_id":' . $event_id ) . '%'
			)
		);

		$names = array();
		foreach ( $rows as $json ) {
			$data = json_decode( (string) $json, true );
			if ( ! is_array( $data ) || (int) ( $data['event_id'] ?? 0 ) !== $event_id ) {
				continue;
			}
			$names   = array_merge( $names, array_filter( EventPerformers::fromPayload( $data ), 'is_string' ) );
			$names[] = is_string( $data['performer'] ?? null ) ? $data['performer'] : '';
		}
		$this->lineups[ $event_id ] = $this->normalize( implode( ' | ', $names ) );
		return $this->lineups[ $event_id ];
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
		$text = (string) preg_replace( "/['\x{2018}\x{2019}]/u", '', $text );
		$text = str_replace( '&', ' and ', $text );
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
	 * @return array<int, array{taxonomy:string, previous:int[], after:int[], applied_at:string}>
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
	 * @param int    $other_id  Event that names the artist.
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
