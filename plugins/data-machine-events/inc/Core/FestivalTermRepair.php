<?php
/**
 * Finds festival terms that were derived from ordinary words.
 *
 * Venue names such as "Jazz At Lincoln Center" used to be split into festival
 * "Jazz" at "Lincoln Center", and unrelated shows were then merged on that
 * word (#4527). This lists the affected events and can remove the term where
 * the event's own venue name shows it was derived.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachineEvents\Utilities\EventIdentifierGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Audit and repair of derived festival terms.
 */
class FestivalTermRepair {

	/** The event's venue name starts with the festival name and a separator. */
	public const REASON_VENUE_PREFIX = 'venue_prefix';

	/** The event sits at the second half of another venue's full name. */
	public const REASON_SPLIT_VENUE = 'split_venue';

	/** The festival name is a word in the event's venue name. */
	public const REASON_VENUE_WORD = 'venue_word';

	/** The festival name is a word in the event's title. */
	public const REASON_TITLE_WORD = 'title_word';

	/**
	 * Find events whose festival term may come from an ordinary word.
	 *
	 * Only single-word festival names qualify. A `venue_prefix` row on an
	 * import-owned event is `removable`; all other rows are for review, because
	 * a real festival event can also carry its festival's name.
	 *
	 * @param int   $festival_id Limit to one festival term ID (0 for all).
	 * @param int[] $event_ids   Limit to these events (empty for all).
	 * @return array<int, array{event_id:int, title:string, date:string, festival_id:int, festival:string, venue:string, artists:string, reason:string, removable:bool}>
	 */
	public static function find( int $festival_id = 0, array $event_ids = array() ): array {
		if ( ! taxonomy_exists( 'festival' ) ) {
			return array();
		}
		$festivals = get_terms(
			array(
				'taxonomy'   => 'festival',
				'hide_empty' => false,
				'include'    => $festival_id > 0 ? array( $festival_id ) : array(),
			)
		);
		if ( is_wp_error( $festivals ) ) {
			return array();
		}

		$venue_names = get_terms(
			array(
				'taxonomy'   => 'venue',
				'hide_empty' => false,
				'fields'     => 'names',
			)
		);
		$venue_keys  = array();
		foreach ( is_wp_error( $venue_names ) ? array() : $venue_names as $venue_name ) {
			$venue_keys[ Venue_Taxonomy::normalize_venue_name_for_matching( $venue_name ) ] = true;
		}

		$rows = array();
		foreach ( $festivals as $festival ) {
			if ( FestivalNames::is_distinctive( $festival->name ) ) {
				continue;
			}
			$post_ids = get_objects_in_term( (int) $festival->term_id, 'festival' );
			$post_ids = is_wp_error( $post_ids ) ? array() : array_map( 'intval', $post_ids );
			if ( $event_ids ) {
				$post_ids = array_intersect( $post_ids, $event_ids );
			}
			foreach ( $post_ids as $post_id ) {
				$post = get_post( $post_id );
				if ( ! $post || Event_Post_Type::POST_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
					continue;
				}
				$venues = self::term_names( $post_id, 'venue' );
				$reason = self::reason( $festival->name, $post->post_title, $venues, $venue_keys );
				if ( '' === $reason ) {
					continue;
				}
				$dates  = EventDatesTable::get( $post_id );
				$rows[] = array(
					'event_id'    => $post_id,
					'title'       => $post->post_title,
					'date'        => $dates ? substr( (string) $dates->start_datetime, 0, 10 ) : '',
					'festival_id' => (int) $festival->term_id,
					'festival'    => $festival->name,
					'venue'       => implode( ', ', $venues ),
					'artists'     => implode( ', ', self::term_names( $post_id, EventPerformers::taxonomy() ) ),
					'reason'      => $reason,
					'removable'   => self::REASON_VENUE_PREFIX === $reason
						&& ! FestivalNames::is_acronym( $festival->name )
						&& ! EventOwnership::isHumanOwned( $post_id ),
				);
			}
		}
		return $rows;
	}

	/**
	 * Remove the festival term from every removable row.
	 *
	 * @param array $rows Rows from find().
	 * @return array{removed:int, failed:int[]} Count removed and event IDs that failed.
	 */
	public static function apply( array $rows ): array {
		$result = array(
			'removed' => 0,
			'failed'  => array(),
		);
		foreach ( $rows as $row ) {
			if ( empty( $row['removable'] ) ) {
				continue;
			}
			if ( true === wp_remove_object_terms( $row['event_id'], array( $row['festival_id'] ), 'festival' ) ) {
				++$result['removed'];
			} else {
				$result['failed'][] = $row['event_id'];
			}
		}
		return $result;
	}

	/**
	 * Strongest sign that the festival name was derived from an ordinary word.
	 *
	 * @param string              $festival   Festival name.
	 * @param string              $title      Event title.
	 * @param string[]            $venues     Venue names of the event.
	 * @param array<string, bool> $venue_keys Normalized names of all venues.
	 * @return string Reason, or '' when there is none.
	 */
	private static function reason( string $festival, string $title, array $venues, array $venue_keys ): string {
		$word = preg_quote( EventIdentifierGenerator::normalizeBasic( $festival ), '/' );
		if ( '' === $word ) {
			return '';
		}
		$has_word = '/(?<![\p{L}\p{N}])' . $word . '(?![\p{L}\p{N}])/u';
		$found    = '';
		foreach ( $venues as $venue ) {
			$name = EventIdentifierGenerator::normalizeBasic( $venue );
			if ( preg_match( '/^' . $word . '\s+(?:@|at|-|—)\s+\S/u', $name ) ) {
				return self::REASON_VENUE_PREFIX;
			}
			if ( isset( $venue_keys[ Venue_Taxonomy::normalize_venue_name_for_matching( $festival . ' at ' . $venue ) ] )
				|| isset( $venue_keys[ Venue_Taxonomy::normalize_venue_name_for_matching( $festival . ' - ' . $venue ) ] ) ) {
				$found = self::REASON_SPLIT_VENUE;
			} elseif ( '' === $found && preg_match( $has_word, $name ) ) {
				$found = self::REASON_VENUE_WORD;
			}
		}
		if ( '' === $found && preg_match( $has_word, EventIdentifierGenerator::normalizeBasic( $title ) ) ) {
			$found = self::REASON_TITLE_WORD;
		}
		return $found;
	}

	/**
	 * Term names of an event in one taxonomy.
	 *
	 * @param int    $post_id  Event post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return string[]
	 */
	private static function term_names( int $post_id, string $taxonomy ): array {
		$names = wp_get_post_terms( $post_id, $taxonomy, array( 'fields' => 'names' ) );
		return is_wp_error( $names ) ? array() : $names;
	}
}
