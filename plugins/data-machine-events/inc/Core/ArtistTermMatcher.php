<?php
/**
 * Artist term matcher.
 *
 * Resolves an incoming performer name to an existing term in the configured
 * performer taxonomy (EventPerformers::taxonomy(), e.g. `artist`) before a new
 * term would be created, so naming variants do not spawn duplicates (#4260).
 * An existing "Claire Solomon (Prince Quail)" must absorb an incoming
 * "Prince Quail" instead of a second "Prince Quail" term being created.
 *
 * Matching is deliberately conservative — exact equality on normalized keys
 * (case-, entity- and whitespace-insensitive), never substring or fuzzy
 * distance:
 *
 *  - Same name with different case/entities matches.
 *  - Existing "A (B)" matches incoming "A" or "B".
 *  - Incoming "A (B)" matches an existing "A" or "B".
 *
 * Parenthetical qualifiers such as "(Live)" or "(DJ Set)" are not treated as
 * alternate names. When more than one distinct term matches, nothing is
 * returned and the caller falls back to its normal behavior.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

defined( 'ABSPATH' ) || exit;

class ArtistTermMatcher {

	/** Maximum candidate terms inspected per lookup key. */
	private const CANDIDATE_LIMIT = 200;

	/** Parenthetical text that qualifies a billing rather than naming an artist. */
	private const QUALIFIERS = array(
		'live',
		'dj set',
		'dj',
		'acoustic',
		'solo',
		'full band',
		'band',
		'duo',
		'trio',
		'unplugged',
		'record release',
		'album release',
		'ep release',
		'release show',
		'farewell show',
		'reunion',
		'tribute',
		'early show',
		'late show',
		'matinee',
		'uk',
		'us',
		'usa',
	);

	/**
	 * Normalize a name for comparison: decoded entities, lowercase, single spaces.
	 */
	public static function key( string $name ): string {
		$name = TextNormalization::decode_entities( TextNormalization::decode_entities( $name ) );
		$name = (string) preg_replace( '/\s+/u', ' ', trim( $name ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
	}

	/**
	 * Split "A (B)" into its outer and parenthetical name keys.
	 *
	 * @return array{outer:string,inner:string}|null Null when the name has no usable parenthetical.
	 */
	public static function parenthetical( string $name ): ?array {
		$key = self::key( $name );
		if ( ! preg_match( '/^(.+?)\s*\(\s*([^()]+?)\s*\)$/u', $key, $m ) ) {
			return null;
		}
		$outer = trim( $m[1] );
		$inner = trim( $m[2] );
		if ( '' === $outer || mb_strlen( $inner ) < 2 || in_array( $inner, self::QUALIFIERS, true ) ) {
			return null;
		}
		return array(
			'outer' => $outer,
			'inner' => $inner,
		);
	}

	/**
	 * Whether an existing term name matches an incoming name under the rules above.
	 */
	public static function namesMatch( string $incoming, string $existing ): bool {
		$incoming_key = self::key( $incoming );
		$existing_key = self::key( $existing );
		if ( '' === $incoming_key || '' === $existing_key ) {
			return false;
		}
		if ( $incoming_key === $existing_key ) {
			return true;
		}

		$existing_parts = self::parenthetical( $existing );
		$incoming_parts = self::parenthetical( $incoming );

		// Existing "A (B)" absorbs incoming plain "A" or "B".
		if ( $existing_parts && ! $incoming_parts ) {
			return in_array( $incoming_key, array( $existing_parts['outer'], $existing_parts['inner'] ), true );
		}
		// Incoming "A (B)" resolves to an existing plain "A" or "B".
		if ( $incoming_parts && ! $existing_parts ) {
			return in_array( $existing_key, array( $incoming_parts['outer'], $incoming_parts['inner'] ), true );
		}
		return false;
	}

	/**
	 * Find the existing artist term an incoming name should resolve to, when it
	 * is not already an exact name match the term layer will find on its own.
	 *
	 * @param string $name Incoming artist name.
	 * @return int Term ID, or 0 when the name has an exact term, no match, or an ambiguous match.
	 */
	public static function findVariantTermId( string $name ): int {
		$name     = trim( $name );
		$taxonomy = EventPerformers::taxonomy();
		if ( '' === $name || '' === $taxonomy ) {
			return 0;
		}
		if ( get_term_by( 'name', $name, $taxonomy ) ) {
			return 0;
		}

		$needles = array( $name );
		$parts   = self::parenthetical( $name );
		if ( $parts ) {
			$needles[] = $parts['outer'];
			$needles[] = $parts['inner'];
		}

		$exact   = array();
		$variant = array();
		foreach ( $needles as $needle ) {
			foreach ( self::candidates( $needle, $taxonomy ) as $term ) {
				$term_id = (int) $term->term_id;
				if ( self::key( $term->name ) === self::key( $name ) ) {
					$exact[ $term_id ] = $term_id;
				} elseif ( self::namesMatch( $name, $term->name ) ) {
					$variant[ $term_id ] = $term_id;
				}
			}
		}

		$matches = $exact ? $exact : $variant;
		return 1 === count( $matches ) ? (int) reset( $matches ) : 0;
	}

	/**
	 * Artist terms whose name contains a needle (entity-encoded form included).
	 *
	 * @return \WP_Term[]
	 */
	private static function candidates( string $needle, string $taxonomy ): array {
		$needle = TextNormalization::decode_entities( trim( $needle ) );
		if ( '' === $needle ) {
			return array();
		}
		$likes = array( $needle );
		if ( false !== strpos( $needle, '&' ) ) {
			$likes[] = str_replace( '&', '&amp;', $needle );
		}

		$terms = array();
		foreach ( array_unique( $likes ) as $like ) {
			$found = get_terms(
				array(
					'taxonomy'               => $taxonomy,
					'hide_empty'             => false,
					'name__like'             => $like,
					'number'                 => self::CANDIDATE_LIMIT,
					'update_term_meta_cache' => false,
				)
			);
			if ( ! is_array( $found ) ) {
				continue;
			}
			foreach ( $found as $term ) {
				$terms[ (int) $term->term_id ] = $term;
			}
		}
		return array_values( $terms );
	}
}
