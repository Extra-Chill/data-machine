<?php
/**
 * Row sizing for analytics reports grouped only by date.
 *
 * @package DataMachineBusiness
 */

namespace DataMachineBusiness\Abilities\Analytics;

defined( 'ABSPATH' ) || exit;

final class DailyReportWindow {
	public const DEFAULT_MAX_ROWS = 1000;

	/**
	 * Count calendar days inclusively, or return null for an unresolved range.
	 *
	 * @param string $start_date First date (YYYY-MM-DD).
	 * @param string $end_date   Last date (YYYY-MM-DD).
	 */
	public static function countDays( string $start_date, string $end_date ): ?int {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $start_date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $end_date ) ) {
			return null;
		}

		$timezone = new \DateTimeZone( 'UTC' );
		$start    = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start_date, $timezone );
		$end      = \DateTimeImmutable::createFromFormat( '!Y-m-d', $end_date, $timezone );

		if ( ! $start || ! $end || $start->format( 'Y-m-d' ) !== $start_date || $end->format( 'Y-m-d' ) !== $end_date || $start > $end ) {
			return null;
		}

		return $start->diff( $end )->days + 1;
	}
}
