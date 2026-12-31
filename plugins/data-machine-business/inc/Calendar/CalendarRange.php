<?php
/** Shared date-range input and calendar result formatting. @package DataMachineBusiness */

namespace DataMachineBusiness\Calendar;

defined( 'ABSPATH' ) || exit;

final class CalendarRange {

	public static function schema( array $name ): array {
		return array(
			'connection' => $name,
			'start'      => array(
				'type'        => 'string',
				'description' => 'Inclusive ISO 8601 date or date/time.',
			),
			'end'        => array(
				'type'        => 'string',
				'description' => 'Exclusive ISO 8601 date or date/time.',
			),
			'time_zone'  => array(
				'type'        => 'string',
				'description' => 'IANA time zone for local inputs and rendered results, e.g. America/New_York.',
			),
		);
	}

	public static function parse( array $input, string $provider ): self|\WP_Error {
		$zone = (string) $input['time_zone'];
		if ( ! in_array( $zone, \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true ) ) {
			return new \WP_Error( $provider . '_calendar_zone', 'Use an IANA time zone such as America/New_York.', array( 'status' => 400 ) );
		}
		$tz    = new \DateTimeZone( $zone );
		$start = self::parse_bound( $input['start'], $tz );
		$end   = self::parse_bound( $input['end'], $tz );
		if ( null === $start || null === $end || $end <= $start || $end->getTimestamp() - $start->getTimestamp() > 366 * DAY_IN_SECONDS ) {
			return new \WP_Error( $provider . '_calendar_range', 'Provide an increasing ISO 8601 date/time range of at most 366 days.', array( 'status' => 400 ) );
		}
		return new self( $start, $end, $tz, $zone );
	}

	private function __construct( public readonly \DateTimeImmutable $start, public readonly \DateTimeImmutable $end, public readonly \DateTimeZone $tz, private string $zone ) {}

	public function format( int $time ): string {
		return ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( $this->tz )->format( DATE_ATOM );
	}

	public function event( string $id, string $subject, \DateTimeImmutable $start, \DateTimeImmutable $end, string $show_as, bool $all_day, string $type ): array {
		return array(
			'id'         => $id,
			'subject'    => $subject,
			'start'      => $this->format( $start->getTimestamp() ),
			'end'        => $this->format( $end->getTimestamp() ),
			'show_as'    => $show_as,
			'is_all_day' => $all_day,
			'type'       => $type,
		);
	}

	public function events( array $events ): array {
		usort( $events, static fn( array $a, array $b ): int => strtotime( $a['start'] ) <=> strtotime( $b['start'] ) );
		return $this->bounds() + array( 'events' => $events );
	}

	/** Clip and merge busy intervals, then take their complement. */
	public function availability( array $busy ): array {
		$start = $this->start->getTimestamp();
		$end   = $this->end->getTimestamp();
		$slots = array();
		foreach ( $busy as [ $a, $b ] ) {
			$from = max( $start, $a );
			$to   = min( $end, $b );
			if ( $from < $to ) {
				$slots[] = array( $from, $to );
			}
		}
		return $this->bounds() + self::windows( $slots, $start, $end, $this->format( ... ) );
	}

	private function bounds(): array {
		return array(
			'time_zone' => $this->zone,
			'start'     => $this->format( $this->start->getTimestamp() ),
			'end'       => $this->format( $this->end->getTimestamp() ),
		);
	}

	public static function parse_bound( string $value, \DateTimeZone $tz ): ?\DateTimeImmutable {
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
