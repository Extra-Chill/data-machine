<?php
/**
 * Festival name evidence rules.
 *
 * A festival term can be an ordinary word ("Jazz", "House", "Chicago"), so
 * finding its name inside a title or venue name does not show that an event
 * belongs to that festival (#4527). These rules separate names that identify a
 * festival wherever they appear from names that count only when the event
 * states them as its festival.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachineEvents\Utilities\EventIdentifierGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides how much a festival name proves on its own.
 */
class FestivalNames {

	/**
	 * Whether a name identifies a festival wherever it appears in text.
	 *
	 * True for names of two or more meaningful words ("Big Ears", "Jazz Fest")
	 * and single words built on "fest" ("Ozzfest"). Any other single word needs
	 * the event to name it as its festival.
	 *
	 * @param string $name Festival name.
	 * @return bool
	 */
	public static function is_distinctive( string $name ): bool {
		$name = self::without_edition( $name );
		if ( preg_match( '/^[\p{L}\p{N}]+fest(?:ival)?$/u', $name ) ) {
			return true;
		}
		$words = preg_split( '/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY );
		$words = array_filter(
			false === $words ? array() : $words,
			static fn( string $word ): bool => 1 === preg_match( '/[\p{L}\p{N}]/u', $word )
				&& ! in_array( $word, array( 'a', 'an', 'the', 'and', 'of', 'in', 'on', 'at', 'for' ), true )
		);
		return count( $words ) >= 2;
	}

	/**
	 * Whether a name is written as an acronym ("SXSW", "ADE").
	 *
	 * @param string $name Festival name.
	 * @return bool
	 */
	public static function is_acronym( string $name ): bool {
		return 1 === preg_match( '/^\p{Lu}{3,}$/u', trim( $name ) );
	}

	/**
	 * Comparison key: the name without year, ordinal, or trailing "festival".
	 *
	 * @param string $name Festival name or listing title.
	 * @return string Key, or '' when nothing identifying remains.
	 */
	public static function key( string $name ): string {
		$name = (string) preg_replace( '/(?:^|\s+)(?:festival|fest)$/u', '', self::without_edition( $name ) );
		return trim( $name );
	}

	/**
	 * Normalized name without its year or ordinal.
	 *
	 * @param string $name Festival name.
	 * @return string
	 */
	private static function without_edition( string $name ): string {
		$name = EventIdentifierGenerator::normalizeBasic( $name );
		$name = (string) preg_replace( '/^\d+(?:st|nd|rd|th)\s+(?:annual\s+)?|^annual\s+/u', '', $name );
		$name = (string) preg_replace( '/^(?:19|20)\d{2}\s+|\s+(?:19|20)\d{2}$/u', '', $name );
		return trim( $name );
	}
}
