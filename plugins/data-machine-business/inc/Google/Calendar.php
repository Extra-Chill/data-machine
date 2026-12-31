<?php
/** Read the connected user's primary calendar. @package DataMachineBusiness */

namespace DataMachineBusiness\Google;

use DataMachineBusiness\Calendar\CalendarRange;

defined( 'ABSPATH' ) || exit;

final class Calendar {

	public function __construct( private GoogleClient $client ) {}

	public function read( array $input, bool $availability ): array|\WP_Error {
		$range = CalendarRange::parse( $input, 'google' );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		$bounds = array(
			'timeMin'  => $range->start->format( DATE_ATOM ),
			'timeMax'  => $range->end->format( DATE_ATOM ),
			'timeZone' => $range->tz->getName(),
		);
		return $availability ? $this->availability( $range, $bounds ) : $this->events( $range, $bounds );
	}

	private function events( CalendarRange $range, array $bounds ): array|\WP_Error {
		$events = array();
		$result = $this->client->walk( GoogleClient::CALENDAR . '/calendars/primary/events', $bounds + array(
			'singleEvents' => 'true',
			'orderBy'      => 'startTime',
		), 'items', static function ( array $row ) use ( $range, &$events ): bool|\WP_Error {
			if ( 'cancelled' === ( $row['status'] ?? '' ) ) {
				return true;
			}
			$all_day = isset( $row['start']['date'] );
			$start   = CalendarRange::parse_bound( $row['start']['dateTime'] ?? $row['start']['date'] ?? '', $range->tz );
			$end     = CalendarRange::parse_bound( $row['end']['dateTime'] ?? $row['end']['date'] ?? '', $range->tz );
			if ( null === $start || null === $end || $end < $start ) {
				return GoogleClient::response_error();
			}
			if ( $end <= $range->start || $start >= $range->end ) {
				return true;
			}
			$show     = 'transparent' === ( $row['transparency'] ?? '' ) ? 'free' : ( 'tentative' === ( $row['status'] ?? '' ) ? 'tentative' : 'busy' );
			$events[] = $range->event( $row['id'] ?? '', $row['summary'] ?? '', $start, $end, $show, $all_day, isset( $row['recurringEventId'] ) ? 'occurrence' : 'singleInstance' );
			return true;
		} );
		return is_wp_error( $result ) ? $result : $range->events( $events );
	}

	private function availability( CalendarRange $range, array $bounds ): array|\WP_Error {
		$data = $this->client->request( 'POST', GoogleClient::CALENDAR . '/freeBusy', array(), $bounds + array( 'items' => array( array( 'id' => 'primary' ) ) ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		// The response key can be the resolved calendar ID rather than the alias.
		$calendars = $data['calendars'] ?? array();
		$calendar  = is_array( $calendars ) && 1 === count( $calendars ) ? reset( $calendars ) : null;
		if ( ! empty( $calendar['errors'] ) || ! is_array( $calendar['busy'] ?? null ) ) {
			return new \WP_Error( 'google_calendar_availability_failed', 'Google did not return availability for the primary calendar.', array( 'status' => 502 ) );
		}
		$busy = array();
		foreach ( $calendar['busy'] as $slot ) {
			$start = CalendarRange::parse_bound( $slot['start'] ?? '', $range->tz );
			$end   = CalendarRange::parse_bound( $slot['end'] ?? '', $range->tz );
			if ( null === $start || null === $end || $end < $start ) {
				return GoogleClient::response_error();
			}
			$busy[] = array( $start->getTimestamp(), $end->getTimestamp() );
		}
		return $range->availability( $busy );
	}
}
