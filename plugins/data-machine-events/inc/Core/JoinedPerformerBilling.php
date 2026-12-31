<?php
/**
 * Detect redundant joined names using only performers on the incoming bill.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\Similarity\SimilarityEngine;

defined( 'ABSPATH' ) || exit;

final class JoinedPerformerBilling {

	/** Symbol separators can touch a name; word separators must stand alone. */
	private const SEPARATOR = '~(\s+(?:and|with|x|vs|b2b|ft\.|feat\.|featuring)\s+|\s+w/\s*|\s*,\s*(?:(?:and|[&+])\s+)?|\s*[;/|+&]\s*)~u';

	/** @return array<string, true> Comparison keys for the other names on this bill. */
	public static function nameKeys( array $performers, string $taxonomy ): array {
		$keys = array();
		foreach ( $performers as $performer ) {
			if ( is_numeric( $performer ) ) {
				// Look up only IDs supplied on this bill, never possible names from the taxonomy.
				$term      = '' !== $taxonomy ? get_term( (int) $performer, $taxonomy ) : null;
				$performer = $term instanceof \WP_Term ? $term->name : ( is_string( $performer ) ? $performer : '' );
			}
			$key = self::key( (string) $performer );
			if ( '' !== $key ) {
				$keys[ $key ] = true;
			}
		}
		return $keys;
	}

	/** Does a complete partition of this name use at least two distinct billed names? */
	public static function isRedundant( string $name, array $keys ): bool {
		if ( count( $keys ) < 2 ) {
			return false;
		}
		$parts = preg_split( self::SEPARATOR, self::key( $name ), -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) || count( $parts ) < 3 ) {
			return false;
		}

		// A separator may belong inside an act's name (AC/DC, Hall & Oates).
		// Try spans of parts, retaining the separators inside each span. Each
		// covered suffix records possible single-act covers. Track covers using
		// at least two distinct acts separately.
		$last        = count( $parts ) - 1;
		$covered     = array();
		$multi_cover = array();
		for ( $start = $last; $start >= 0; $start -= 2 ) {
			$span = $parts[ $start ];
			for ( $end = $start; $end <= $last; $end += 2 ) {
				if ( $end > $start ) {
					$span .= $parts[ $end - 1 ] . $parts[ $end ];
				}
				if ( ! isset( $keys[ $span ] ) || ( 0 === $start && $last === $end ) ) {
					continue;
				}
				$suffix = $covered[ $end + 2 ] ?? null;
				if ( isset( $multi_cover[ $end + 2 ] ) || ( null !== $suffix && ( count( $suffix ) > 1 || ! isset( $suffix[ $span ] ) ) ) ) {
					$multi_cover[ $start ] = true;
					break;
				}
				if ( $last === $end || null !== $suffix ) {
					$covered[ $start ][ $span ] = true;
				}
			}
		}
		return isset( $multi_cover[0] );
	}

	/** Match the spelling key used by core's ResolveTermAbility::normalize_spelling(). */
	private static function key( string $name ): string {
		$name = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$name = str_replace( "\u{2212}", '-', SimilarityEngine::normalizeDashes( $name ) );
		$name = (string) preg_replace( '/[`\x{B4}\x{2018}\x{2019}\x{201B}\x{2BB}\x{2BC}\x{2032}\x{FF07}]/u', "'", $name );
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		$name = (string) preg_replace( '/(?<=\S )(?:&|\+|and)(?= \S)/iu', 'and', $name );
		return mb_strtolower( $name, 'UTF-8' );
	}
}
