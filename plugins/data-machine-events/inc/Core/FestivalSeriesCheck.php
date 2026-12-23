<?php
/**
 * Flags festival terms that look like a venue or a recurring series (#4541).
 *
 * A date spread alone proves nothing, because real tours run for months. A
 * tour plays each venue once or twice, though, while a series keeps returning
 * to one venue. Changes nothing.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One instance caches the dates of each festival it reads.
 */
class FestivalSeriesCheck {

	public const REASON_VENUE_NAME   = 'venue_name';
	public const REASON_VENUE_SERIES = 'venue_series';

	/** Separate dates at one venue, within one yearly edition, that make a series. */
	public const MIN_DATES = 5;

	/** Those dates must also spread over more days than this; real festivals fit in two or three weekends. */
	public const MAX_FESTIVAL_DAYS = 21;

	/** @var array<int, array<string, array<string, true>>> Dates per festival, keyed by "year:venue". */
	private array $dates = array();

	/**
	 * Suspicious festival terms of an event.
	 *
	 * @param int   $event_id Event post ID.
	 * @param int[] $skip     Festival term IDs to leave out.
	 * @return array<int, string> Reason by festival term ID.
	 */
	public function find( int $event_id, array $skip = array() ): array {
		if ( ! taxonomy_exists( 'festival' ) ) {
			return array();
		}
		$festivals = wp_get_post_terms( $event_id, 'festival' );
		$venues    = wp_get_post_terms( $event_id, 'venue' );
		if ( is_wp_error( $festivals ) || is_wp_error( $venues ) ) {
			return array();
		}
		$row    = EventDatesTable::get( $event_id );
		$year   = $row ? substr( (string) $row->start_datetime, 0, 4 ) : '';
		$skip   = array_merge( $skip, FestivalTermRepair::kept( $event_id ) );
		$result = array();
		foreach ( $festivals as $festival ) {
			$festival_id = (int) $festival->term_id;
			if ( in_array( $festival_id, $skip, true ) ) {
				continue;
			}
			foreach ( $venues as $venue ) {
				if ( $this->is_venue_name( $festival->name, $venue->name ) ) {
					$result[ $festival_id ] = self::REASON_VENUE_NAME;
				} elseif ( '' !== $year && $this->is_series( $festival_id, $year . ':' . (int) $venue->term_id ) ) {
					$result[ $festival_id ] = $result[ $festival_id ] ?? self::REASON_VENUE_SERIES;
				}
			}
		}
		return $result;
	}

	/**
	 * Whether the festival is named like the venue, ignoring what follows a comma or bracket.
	 *
	 * @param string $festival Festival name.
	 * @param string $venue    Venue name.
	 */
	private function is_venue_name( string $festival, string $venue ): bool {
		$name = Venue_Taxonomy::normalize_venue_name_for_matching( $festival );
		$base = (string) preg_replace( '/\s*[,(].*$/su', '', $venue );
		return '' !== $name && in_array(
			$name,
			array(
				Venue_Taxonomy::normalize_venue_name_for_matching( $venue ),
				Venue_Taxonomy::normalize_venue_name_for_matching( $base ),
			),
			true
		);
	}

	/**
	 * Whether a festival keeps returning to one venue within one year.
	 *
	 * @param int    $festival_id Festival term ID.
	 * @param string $edition     "year:venue".
	 */
	private function is_series( int $festival_id, string $edition ): bool {
		if ( ! isset( $this->dates[ $festival_id ] ) ) {
			$this->dates[ $festival_id ] = $this->load_dates( $festival_id );
		}
		$dates = array_keys( $this->dates[ $festival_id ][ $edition ] ?? array() );
		if ( count( $dates ) < self::MIN_DATES ) {
			return false;
		}
		return strtotime( max( $dates ) ) - strtotime( min( $dates ) ) > self::MAX_FESTIVAL_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Start dates of a festival's published events.
	 *
	 * @param int $festival_id Festival term ID.
	 * @return array<string, array<string, true>>
	 */
	private function load_dates( int $festival_id ): array {
		$event_ids = get_objects_in_term( $festival_id, 'festival' );
		$starts    = EventDatesTable::published_starts( is_wp_error( $event_ids ) ? array() : array_map( 'intval', $event_ids ) );
		$dates     = array();
		update_object_term_cache( array_keys( $starts ), Event_Post_Type::POST_TYPE );
		foreach ( $starts as $event_id => $start ) {
			$date   = substr( $start, 0, 10 );
			$venues = get_the_terms( $event_id, 'venue' );
			foreach ( is_array( $venues ) ? $venues : array() as $venue ) {
				$dates[ substr( $date, 0, 4 ) . ':' . (int) $venue->term_id ][ $date ] = true;
			}
		}
		return $dates;
	}
}
