<?php
/** Read-only calendar view and free/busy calculation. @package DataMachineBusiness */

namespace DataMachineBusiness\Microsoft;

defined( 'ABSPATH' ) || exit;

final class Calendar {

	public function __construct( private GraphClient $graph ) {}

	public function read( array $input, bool $availability ): array|\WP_Error {
		$zone = (string) $input['time_zone'];
		if ( ! in_array( $zone, \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true ) ) {
			return new \WP_Error( 'microsoft_calendar_zone', 'Use an IANA time zone such as America/New_York.', array( 'status' => 400 ) );
		}
		$tz    = new \DateTimeZone( $zone );
		$start = self::parse_bound( $input['start'], $tz );
		$end   = self::parse_bound( $input['end'], $tz );
		if ( null === $start || null === $end || $end <= $start || $end->getTimestamp() - $start->getTimestamp() > 366 * DAY_IN_SECONDS ) {
			return new \WP_Error( 'microsoft_calendar_range', 'Provide an increasing ISO 8601 date/time range of at most 366 days.', array( 'status' => 400 ) );
		}
		$format  = static fn( int $time ): string => ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( $tz )->format( DATE_ATOM );
		$events  = array();
		$busy    = array();
		$invalid = false;
		// All-day events are dates stored as midnight UTC, so look a day either side and place them in the requested zone.
		$result  = $this->graph->walk( '/me/calendarView', array(
			'startDateTime' => $start->modify( '-1 day' )->format( DATE_ATOM ),
			'endDateTime'   => $end->modify( '+1 day' )->format( DATE_ATOM ),
			'$select'       => 'id,subject,start,end,showAs,isCancelled,isAllDay,type',
			'$top'          => 100,
		), static function ( array $row ) use ( $availability, &$events, &$busy, &$invalid, $format, $start, $end, $tz ): bool {
			if ( ! empty( $row['isCancelled'] ) || ( $availability && 'free' === ( $row['showAs'] ?? '' ) ) ) {
				return true;
			}
			// calendarView returns UTC by default when no outlook.timezone preference is sent.
			$utc = new \DateTimeZone( 'UTC' );
			$day = ! empty( $row['isAllDay'] );
			$a   = self::parse_bound( $day ? substr( $row['start']['dateTime'] ?? '', 0, 10 ) : ( $row['start']['dateTime'] ?? '' ), $day ? $tz : $utc );
			$b   = self::parse_bound( $day ? substr( $row['end']['dateTime'] ?? '', 0, 10 ) : ( $row['end']['dateTime'] ?? '' ), $day ? $tz : $utc );
			if ( null === $a || null === $b ) {
				$invalid = true;
				return false;
			}
			if ( $b <= $start || $a >= $end ) {
				return true;
			}
			if ( $availability ) {
				$from = max( $start->getTimestamp(), $a->getTimestamp() );
				$to   = min( $end->getTimestamp(), $b->getTimestamp() );
				if ( $from < $to ) {
					$busy[] = array( $from, $to );
				}
			} else {
				$events[] = array(
					'id'         => $row['id'] ?? '',
					'subject'    => $row['subject'] ?? '',
					'start'      => $format( $a->getTimestamp() ),
					'end'        => $format( $b->getTimestamp() ),
					'show_as'    => $row['showAs'] ?? 'unknown',
					'is_all_day' => $day,
					'type'       => $row['type'] ?? '',
				);
			}
			return true;
		} );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $invalid ) {
			return new \WP_Error( 'microsoft_calendar_response', 'Microsoft Graph returned an invalid event time.' );
		}
		$range = array(
			'time_zone' => $zone,
			'start'     => $format( $start->getTimestamp() ),
			'end'       => $format( $end->getTimestamp() ),
		);
		if ( ! $availability ) {
			usort( $events, static fn( array $a, array $b ): int => strtotime( $a['start'] ) <=> strtotime( $b['start'] ) );
			return $range + array( 'events' => $events );
		}
		return $range + self::windows( $busy, $start->getTimestamp(), $end->getTimestamp(), $format );
	}

	private static function parse_bound( string $value, \DateTimeZone $tz ): ?\DateTimeImmutable {
		if ( ! preg_match( '/\A\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,7})?)?(?:Z|[+-]\d{2}:\d{2})?)?\z/', $value ) ) {
			return null;
		}
		try {
			$parsed = new \DateTimeImmutable( $value, $tz );
			return false === \DateTimeImmutable::getLastErrors() ? $parsed : null;
		} catch ( \Exception $error ) {
			return null;
		}
	}

	private static function windows( array $busy, int $start, int $end, callable $format ): array {
		usort( $busy, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		$merged = array();
		foreach ( $busy as [ $from, $to ] ) {
			$last = count( $merged ) - 1;
			if ( $last >= 0 && $from <= $merged[ $last ][1] ) {
				$merged[ $last ][1] = max( $to, $merged[ $last ][1] );
			} else {
				$merged[] = array( $from, $to );
			}
		}
		$result = array(
			'busy' => array(),
			'free' => array(),
		);
		$slot   = static fn( int $a, int $b ): array => array(
			'start' => $format( $a ),
			'end'   => $format( $b ),
		);
		foreach ( $merged as [ $from, $to ] ) {
			if ( $start < $from ) {
				$result['free'][] = $slot( $start, $from );
			}
			$result['busy'][] = $slot( $from, $to );
			$start            = $to;
		}
		if ( $start < $end ) {
			$result['free'][] = $slot( $start, $end );
		}
		return $result;
	}
}
