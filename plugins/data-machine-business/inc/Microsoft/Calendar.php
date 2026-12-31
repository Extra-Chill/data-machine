<?php
/** Read-only calendar view and free/busy calculation. @package DataMachineBusiness */

namespace DataMachineBusiness\Microsoft;

use DataMachineBusiness\Calendar\CalendarRange;

defined( 'ABSPATH' ) || exit;

final class Calendar {

	public function __construct( private GraphClient $graph ) {}

	public function read( array $input, bool $availability ): array|\WP_Error {
		$range = CalendarRange::parse( $input, 'microsoft' );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		$start   = $range->start;
		$end     = $range->end;
		$tz      = $range->tz;
		$events  = array();
		$busy    = array();
		$invalid = false;
		// All-day events are dates stored as midnight UTC, so look a day either side and place them in the requested zone.
		$result = $this->graph->walk( '/me/calendarView', array(
			'startDateTime' => $start->modify( '-1 day' )->format( DATE_ATOM ),
			'endDateTime'   => $end->modify( '+1 day' )->format( DATE_ATOM ),
			'$select'       => 'id,subject,start,end,showAs,isCancelled,isAllDay,type',
			'$top'          => 100,
		), static function ( array $row ) use ( $availability, &$events, &$busy, &$invalid, $range, $start, $end, $tz ): bool {
			if ( ! empty( $row['isCancelled'] ) || ( $availability && 'free' === ( $row['showAs'] ?? '' ) ) ) {
				return true;
			}
			// calendarView returns UTC by default when no outlook.timezone preference is sent.
			$utc = new \DateTimeZone( 'UTC' );
			$day = ! empty( $row['isAllDay'] );
			$a   = CalendarRange::parse_bound( $day ? substr( $row['start']['dateTime'] ?? '', 0, 10 ) : ( $row['start']['dateTime'] ?? '' ), $day ? $tz : $utc );
			$b   = CalendarRange::parse_bound( $day ? substr( $row['end']['dateTime'] ?? '', 0, 10 ) : ( $row['end']['dateTime'] ?? '' ), $day ? $tz : $utc );
			if ( null === $a || null === $b ) {
				$invalid = true;
				return false;
			}
			if ( $b <= $start || $a >= $end ) {
				return true;
			}
			if ( $availability ) {
				$busy[] = array( $a->getTimestamp(), $b->getTimestamp() );
			} else {
				$events[] = $range->event( $row['id'] ?? '', $row['subject'] ?? '', $a, $b, $row['showAs'] ?? 'unknown', $day, $row['type'] ?? '' );
			}
			return true;
		} );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $invalid ) {
			return new \WP_Error( 'microsoft_calendar_response', 'Microsoft Graph returned an invalid event time.' );
		}
		return $availability ? $range->availability( $busy ) : $range->events( $events );
	}
}
