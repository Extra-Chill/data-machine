<?php
/**
 * Event Details "Also showing" occurrence filtering (issue #4175).
 *
 * Pure helper: decides which occurrence dates the Event Details block lists
 * under "Also showing". The event's own start date is never "also" showing,
 * and past dates are not worth advertising, so both are excluded. The
 * "+ more dates" flag is derived from the same filtered set so it only
 * appears when more future, non-start dates exist beyond the display limit.
 *
 * @package DataMachineEvents\Blocks\EventDetails
 */

namespace DataMachineEvents\Blocks\EventDetails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Occurrence date filtering for the Event Details block.
 */
class OccurrenceDisplay {

	/**
	 * Filter occurrence dates for the "Also showing" list.
	 *
	 * @param array  $occurrence_dates Raw occurrence dates (Y-m-d strings).
	 * @param string $start_date       Event start date (any strtotime-able or Y-m-d string).
	 * @param string $current_date     Today's date as Y-m-d.
	 * @param int    $max_display      Maximum number of dates to list.
	 * @return array{dates: string[], has_more: bool}
	 */
	public static function filter( array $occurrence_dates, string $start_date, string $current_date, int $max_display ): array {
		$start_ymd = '' !== $start_date ? substr( trim( $start_date ), 0, 10 ) : '';

		$eligible = array();
		foreach ( $occurrence_dates as $date ) {
			if ( ! is_string( $date ) ) {
				continue;
			}
			$ymd = substr( trim( $date ), 0, 10 );
			if ( '' === $ymd || $ymd < $current_date || $ymd === $start_ymd ) {
				continue;
			}
			$eligible[ $ymd ] = $ymd;
		}

		$eligible    = array_values( $eligible );
		$max_display = max( 0, $max_display );

		return array(
			'dates'    => array_slice( $eligible, 0, $max_display ),
			'has_more' => count( $eligible ) > $max_display,
		);
	}
}
