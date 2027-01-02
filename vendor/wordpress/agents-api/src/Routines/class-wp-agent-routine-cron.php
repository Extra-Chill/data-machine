<?php
/**
 * Next occurrence of a cron expression in a timezone.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Routines;

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates cron expressions on a timezone's own clock.
 *
 * Action Scheduler's bundled `CronExpression` is only given UTC dates: with a
 * local one it never reaches `:00` in zones offset by half an hour, and steps
 * back an hour when a clock change repeats one. The wall-clock time is passed
 * as if it were UTC and the match is converted back here.
 *
 * Clock changes follow cron's own convention. A job at set hours runs once per
 * matching date: one in the skipped hour runs an hour later on the clock, and
 * one in the repeated hour runs the first time only. A job whose hour field has
 * a `*` keeps running through the change.
 */
final class WP_Agent_Routine_Cron {

	private const HOUR_FIELD = 1;

	/** Lowest and highest number of each field: minute, hour, day, month, weekday, year. */
	private const RANGES = array( array( 0, 59 ), array( 0, 23 ), array( 1, 31 ), array( 1, 12 ), array( 0, 7 ), array( 1970, 2099 ) );

	private const NAMES = array(
		3 => array( 'JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC' ),
		4 => array( 'SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT' ),
	);

	/** What the parser reads besides numbers, ranges and steps, in the day and weekday fields. */
	private const SPECIAL = array(
		2 => '/^(\?|L|([1-9]|[12]\d|3[01])W)$/',
		4 => '/^([0-7]L|[1-5]#[1-5])$/',
	);

	/**
	 * Whether an expression can be read. The parser itself lets through a zero
	 * step, which makes it loop forever, and numbers that never match. True
	 * without a parser, when there is also no Action Scheduler to run it.
	 */
	public static function is_valid( string $expression ): bool {
		if ( ! class_exists( '\CronExpression' ) ) {
			return true;
		}
		try {
			$cron = \CronExpression::factory( $expression );
		} catch ( \InvalidArgumentException $error ) {
			unset( $error );
			return false;
		}

		foreach ( self::RANGES as $position => list( $min, $max ) ) {
			$field = $cron->getExpression( $position );
			if ( null === $field ) {
				continue; // Only the year can be left out.
			}
			$names = self::NAMES[ $position ] ?? array();
			$field = str_ireplace( $names, array_map( static fn( int $index ): string => (string) ( $index + $min ), array_keys( $names ) ), (string) $field );
			foreach ( explode( ',', $field ) as $part ) {
				if ( isset( self::SPECIAL[ $position ] ) && preg_match( self::SPECIAL[ $position ], $part ) ) {
					continue;
				}
				if ( ! preg_match( '~^(?:\*|(\d+)(?:-(\d+))?)(?:/0*[1-9]\d*)?$~', $part, $numbers ) ) {
					return false;
				}
				$low  = (int) ( $numbers[1] ?? $min );
				$high = (int) ( $numbers[2] ?? $low );
				if ( 4 === $position ) {
					// Sunday is 0 or 7, whichever end of a range it's on.
					$low  = 7 === $low && isset( $numbers[2] ) ? 0 : $low;
					$high = 0 === $high && isset( $numbers[2] ) ? 7 : $high;
				}
				if ( $low < $min || $high > $max || $low > $high ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * First occurrence strictly after a moment.
	 *
	 * @param string $expression Cron expression.
	 * @param string $timezone   Timezone name or offset, as `wp_timezone_string()` returns it.
	 * @param int    $after      Unix timestamp.
	 * @return int|null Unix timestamp, or null when the expression can't be read or never matches.
	 */
	public static function next( string $expression, string $timezone, int $after ): ?int {
		if ( ! class_exists( '\CronExpression' ) ) {
			return null;
		}

		try {
			$cron = \CronExpression::factory( $expression );
			$zone = new \DateTimeZone( $timezone );
			return str_contains( (string) $cron->getExpression( self::HOUR_FIELD ), '*' )
				? self::next_elapsed( $cron, $zone, $after )
				: self::next_on_clock( $cron, $zone, $after );
		} catch ( \Throwable $error ) {
			unset( $error );
			return null;
		}
	}

	/**
	 * Whether a moment is one of the expression's occurrences.
	 */
	public static function is_occurrence( string $expression, string $timezone, int $timestamp ): bool {
		return self::next( $expression, $timezone, $timestamp - 1 ) === $timestamp;
	}

	/**
	 * Set hours: walk the matching clock times and convert each to a moment.
	 */
	private static function next_on_clock( \CronExpression $cron, \DateTimeZone $zone, int $after ): int {
		// Start early enough to see a time that a clock change moved past $after.
		$wall = $after + self::offset( $zone, $after ) - HOUR_IN_SECONDS;
		do {
			$wall = self::match( $cron, $wall + MINUTE_IN_SECONDS );
			$next = self::from_clock( $zone, $wall );
		} while ( $next <= $after );

		return $next;
	}

	/**
	 * The moment of a wall-clock time given as a UTC timestamp: the first of a
	 * repeated one, and a skipped one moved forward. PHP's own choice between
	 * repeated times differs from zone to zone.
	 */
	private static function from_clock( \DateTimeZone $zone, int $wall ): int {
		$before = $wall - self::offset( $zone, $wall - DAY_IN_SECONDS );
		$after  = $wall - self::offset( $zone, $wall + DAY_IN_SECONDS );
		$passed = $before + self::offset( $zone, $before ) !== $wall && $after + self::offset( $zone, $after ) === $wall;
		return $passed ? $after : $before;
	}

	/**
	 * Any hour: follow elapsed time, one stretch of constant offset at a time.
	 */
	private static function next_elapsed( \CronExpression $cron, \DateTimeZone $zone, int $after ): int {
		$from = $after + MINUTE_IN_SECONDS;
		while ( true ) {
			$offset = self::offset( $zone, $from );
			$next   = self::match( $cron, $from + $offset ) - $offset;
			$change = self::next_change( $zone, $from, $next );
			if ( null === $change ) {
				return $next;
			}
			$from = $change;
		}
	}

	/**
	 * First match at or after the minute holding a wall-clock time given as a
	 * UTC timestamp.
	 */
	private static function match( \CronExpression $cron, int $wall ): int {
		return $cron->getNextRunDate( new \DateTime( '@' . $wall ), 0, true )->getTimestamp();
	}

	private static function offset( \DateTimeZone $zone, int $timestamp ): int {
		return $zone->getOffset( new \DateTimeImmutable( '@' . $timestamp ) );
	}

	/**
	 * First moment after $from, up to $until, when the zone's offset changes.
	 */
	private static function next_change( \DateTimeZone $zone, int $from, int $until ): ?int {
		if ( false === $zone->getLocation() ) {
			return null; // A fixed offset such as +05:30 never changes.
		}
		foreach ( $zone->getTransitions( $from, $until ) as $transition ) {
			if ( self::offset( $zone, $from ) !== $transition['offset'] ) {
				return $transition['ts'];
			}
		}
		return null;
	}
}
