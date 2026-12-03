<?php
/**
 * Event search term matching.
 *
 * WordPress post search only looks at an event's title, excerpt and content.
 * Event identity also lives in taxonomy terms (venue, artist, location, ...),
 * so a search for "lofi" never finds events at the "Lo-Fi Brewing" venue
 * unless the post body happens to spell the name the same way.
 *
 * This resolves a search string to the term_taxonomy_ids of event taxonomy
 * terms whose names match it, ignoring case, accents, spacing and punctuation.
 * A term matches when the normalized search starts at a word boundary of the
 * normalized name ("lofi" matches "Lo-Fi Brewing" and "Hest Lofi", but not
 * "Pablo Fierro", where the letters only line up across a word break).
 * Venue name matches can also include events on co-located venue terms.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

defined( 'ABSPATH' ) || exit;

class EventSearchTerms {

	/** Shortest normalized search that may match term names. */
	public const MIN_NEEDLE_LENGTH = 3;

	/** Typo matching is limited to normalized needles of 5–64 characters. */
	private const MIN_FUZZY_LENGTH = 5;
	private const MAX_FUZZY_LENGTH = 64;

	/** Candidate row cap for strict search and for the shared fuzzy pool. */
	public const MAX_CANDIDATES = 5000;

	/** Matched terms applied to one search, most-used first. */
	public const MAX_MATCHES = 200;

	/** Maximum extra venue terms added by location, within MAX_MATCHES. */
	private const MAX_COLOCATED_VENUES = 25;

	private const CACHE_GROUP = 'data_machine_events_search_terms';

	/**
	 * Split text into lowercase ASCII alphanumeric words.
	 *
	 * @param string $text Raw text.
	 * @return string[] Words, in order.
	 */
	public static function words( string $text ): array {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( function_exists( 'remove_accents' ) ) {
			$text = remove_accents( $text );
		}
		$text = strtolower( $text );

		$parts = preg_split( '/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $parts ) ? $parts : array();
	}

	/**
	 * Collapse text to one normalized needle ("Lo-Fi" and "lo fi" become "lofi").
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function needle( string $text ): string {
		return implode( '', self::words( $text ) );
	}

	/**
	 * Whether the needle starts at a word boundary of the name.
	 *
	 * @param string $name   Term name.
	 * @param string $needle Normalized needle from needle().
	 * @return bool
	 */
	public static function nameMatches( string $name, string $needle ): bool {
		if ( '' === $needle ) {
			return false;
		}

		$words = self::words( $name );
		$count = count( $words );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( str_starts_with( implode( '', array_slice( $words, $i ) ), $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Portable LIKE prefilter: the needle's characters in order ("%l%o%f%i%").
	 *
	 * Accent- and case-insensitive collations make this a superset of
	 * nameMatches(); the exact rule is applied in PHP afterwards.
	 *
	 * @param string $needle Normalized needle.
	 * @return string
	 */
	public static function likePattern( string $needle ): string {
		return '%' . implode( '%', str_split( $needle ) ) . '%';
	}

	/**
	 * Taxonomies whose term names are searched.
	 *
	 * @return string[]
	 */
	public static function taxonomies(): array {
		$taxonomies = array_values(
			array_filter(
				get_object_taxonomies( Event_Post_Type::POST_TYPE, 'objects' ),
				static fn( $taxonomy ) => ! empty( $taxonomy->public )
			)
		);
		$names      = array_map( static fn( $taxonomy ) => $taxonomy->name, $taxonomies );

		/**
		 * Filter the event taxonomies whose term names match calendar searches.
		 *
		 * @param string[] $names Public taxonomies registered for events.
		 */
		$names = (array) apply_filters( 'data_machine_events_search_taxonomies', $names );

		return array_values( array_filter( array_map( 'sanitize_key', $names ), 'taxonomy_exists' ) );
	}

	/**
	 * Resolve exact name matches separately from the capped substring lookup.
	 *
	 * @param string $search Calendar search string.
	 * @param array  $context Active calendar constraints.
	 * @return \WP_Term[] Matched terms keyed by term_taxonomy_id.
	 */
	public static function exactTerms( string $search, array $context ): array {
		$search = trim( $search );
		if ( '' === $search ) {
			return array();
		}

		$taxonomies = array_values( array_intersect( array( 'artist', 'venue' ), self::taxonomies() ) );
		$terms      = empty( $taxonomies ) ? array() : get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'hide_empty' => false,
				'name'       => $search,
			)
		);
		$exact      = array();
		$needle     = self::caseFold( $search );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				// WP's DB collation can also ignore accents; exact means case alone.
				if ( self::caseFold( trim( $term->name ) ) === $needle ) {
					$exact[ (int) $term->term_taxonomy_id ] = $term;
				}
			}
		}

		/**
		 * Filter exact artist/venue matches before calendar search and fallback.
		 *
		 * @param int[]  $ids     Exact term_taxonomy_ids, not term_ids.
		 * @param string $search  Trimmed search string.
		 * @param array  $context Same active constraints as the search fallback filter.
		 */
		$ids = (array) apply_filters( 'data_machine_events_search_exact_term_ids', array_keys( $exact ), $search, $context );
		$ids = array_unique( array_filter( array_map( 'absint', $ids ) ) );
		sort( $ids, SORT_NUMERIC );

		$matched = array();
		foreach ( $ids as $id ) {
			$term = $exact[ $id ] ?? get_term_by( 'term_taxonomy_id', $id );
			if ( $term && in_array( $term->taxonomy, $taxonomies, true ) ) {
				$matched[ $id ] = $term;
			}
		}

		return $matched;
	}

	/**
	 * Lowercase a term name without removing accents or punctuation.
	 *
	 * @param string $name Name to fold.
	 * @return string
	 */
	private static function caseFold( string $name ): string {
		return mb_convert_case( $name, MB_CASE_FOLD, 'UTF-8' );
	}

	/**
	 * Resolve a search string to matching term_taxonomy_ids.
	 *
	 * @param string $search Raw search string.
	 * @return int[] Direct term_taxonomy_ids first, then co-located venues.
	 */
	public static function matchingTermTaxonomyIds( string $search ): array {
		global $wpdb;

		$needle = self::needle( $search );
		if ( strlen( $needle ) < self::MIN_NEEDLE_LENGTH ) {
			return array();
		}

		$taxonomies = self::taxonomies();
		if ( empty( $taxonomies ) ) {
			return array();
		}

		$cache_key = md5( 'v2|' . $needle . '|' . implode( ',', $taxonomies ) . '|' . wp_cache_get_last_changed( 'terms' ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// Scan names first (no taxonomy join), then narrow in PHP: the join-first
		// plan walks every term_taxonomy row and is several times slower.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT term_id, name FROM {$wpdb->terms} WHERE name LIKE %s LIMIT %d",
				self::likePattern( $needle ),
				self::MAX_CANDIDATES
			)
		);

		$term_ids = array();
		foreach ( (array) $rows as $row ) {
			if ( self::nameMatches( (string) $row->name, $needle ) ) {
				$term_ids[] = (int) $row->term_id;
			}
		}

		$ids = array();
		if ( ! empty( $term_ids ) ) {
			$term_placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
			$tax_placeholders  = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$matches = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT term_taxonomy_id, term_id, taxonomy, count FROM {$wpdb->term_taxonomy}
					WHERE term_id IN ({$term_placeholders}) AND taxonomy IN ({$tax_placeholders})
					AND ( count > 0 OR taxonomy = 'venue' )
					ORDER BY count DESC, term_taxonomy_id ASC LIMIT %d",
					array_merge( $term_ids, $taxonomies, array( self::MAX_MATCHES ) )
				)
			);
			// phpcs:enable

			$venue_ids = array();
			foreach ( (array) $matches as $match ) {
				if ( (int) $match->count > 0 ) {
					$ids[] = (int) $match->term_taxonomy_id;
				}
				// An empty venue can still point to rooms with events.
				if ( 'venue' === $match->taxonomy ) {
					$venue_ids[] = (int) $match->term_id;
				}
			}

			$limit = min( self::MAX_COLOCATED_VENUES, self::MAX_MATCHES - count( $ids ) );
			if ( $venue_ids && $limit > 0 ) {
				$ids = array_merge( $ids, Venue_Taxonomy::colocated_venue_taxonomy_ids( $venue_ids, $limit ) );
			}
		}

		wp_cache_set( $cache_key, $ids, self::CACHE_GROUP, 10 * MINUTE_IN_SECONDS );

		return $ids;
	}

	/**
	 * Resolve a zero-result search to close event term names, best matches first.
	 *
	 * @param string $search Raw search string.
	 * @return int[] term_taxonomy_ids.
	 */
	public static function fuzzyTermTaxonomyIds( string $search ): array {
		$needle = self::needle( $search );
		$length = strlen( $needle );
		if ( $length < self::MIN_FUZZY_LENGTH || $length > self::MAX_FUZZY_LENGTH ) {
			return array();
		}

		$taxonomies = array_values( array_unique( self::taxonomies() ) );
		if ( empty( $taxonomies ) ) {
			return array();
		}
		sort( $taxonomies, SORT_STRING );
		$pool_key   = 'fuzzy-pool-v2-' . md5( implode( ',', $taxonomies ) . '|' . wp_cache_get_last_changed( 'terms' ) );
		$result_key = $pool_key . '-' . md5( $needle );
		$cached     = wp_cache_get( $result_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$matches = array();
		foreach ( self::fuzzyCandidates( $taxonomies, $pool_key ) as list( $id, $name, $count ) ) {
			$distance = self::typoDistance( $name, $needle );
			if ( null !== $distance ) {
				$matches[] = array( $distance, -1 * (int) $count, (int) $id );
			}
		}
		sort( $matches ); // Distance, then usage (descending), then ID for stable ties.
		$ids = array_column( array_slice( $matches, 0, self::MAX_MATCHES ), 2 );
		wp_cache_set( $result_key, $ids, self::CACHE_GROUP, 10 * MINUTE_IN_SECONDS );

		return $ids;
	}

	/**
	 * Share one bounded pool across misspellings, independent of the needle.
	 *
	 * Use the taxonomy index rather than a leading-wildcard scan of all term
	 * names. Take the most-used terms per taxonomy, dividing the budget evenly
	 * and passing unused slots from smaller taxonomies to larger ones.
	 *
	 * @param string[] $taxonomies Sorted taxonomy names.
	 * @param string   $cache_key   Pool key including the terms cache generation.
	 * @return array Candidate rows: term taxonomy ID, name, and usage count.
	 */
	private static function fuzzyCandidates( array $taxonomies, string $cache_key ): array {
		global $wpdb;

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$placeholders = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );
		// Order by the alias for SQL backends that only support column names in ORDER BY.
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Pool is cached by taxonomy set and terms generation.
		$sizes = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT taxonomy, COUNT(*) AS term_total FROM {$wpdb->term_taxonomy}
				WHERE taxonomy IN ({$placeholders}) AND count > 0
				GROUP BY taxonomy ORDER BY term_total ASC, taxonomy ASC",
				$taxonomies
			),
			ARRAY_N
		);
		// phpcs:enable

		$rows      = array();
		$remaining = count( $sizes );
		foreach ( $sizes as list( $taxonomy, $size ) ) {
			// Allocate smallest first so any shortfall increases every remaining share.
			$budget = self::MAX_CANDIDATES - count( $rows );
			if ( 0 === $budget ) {
				break;
			}
			$limit = min( (int) $size, intdiv( $budget + $remaining - 1, $remaining ) );
			--$remaining;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Pool is cached by taxonomy set and terms generation.
			$candidates = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT tt.term_taxonomy_id, t.name, tt.count
					FROM ( SELECT term_taxonomy_id, term_id, count FROM {$wpdb->term_taxonomy}
						WHERE taxonomy = %s AND count > 0 ORDER BY count DESC, term_taxonomy_id ASC LIMIT %d ) tt
					INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id",
					$taxonomy,
					$limit
				),
				ARRAY_N
			);
			$rows       = array_merge( $rows, (array) $candidates );
		}

		wp_cache_set( $cache_key, $rows, self::CACHE_GROUP, 10 * MINUTE_IN_SECONDS );

		return $rows;
	}

	/**
	 * Score complete, contiguous word windows; do not fuzz arbitrary substrings.
	 *
	 * @param string $name   Term name.
	 * @param string $needle Normalized search (within fuzzy length bounds).
	 * @return int|null Distance within the budget, or null if no close match.
	 */
	private static function typoDistance( string $name, string $needle ): ?int {
		$words     = self::words( $name );
		$length    = strlen( $needle );
		$budget    = $length >= 8 ? 2 : 1;
		$best      = $budget + 1;
		$phonetic  = str_replace( 'ight', 'ite', $needle );
		$num_words = count( $words );
		for ( $start = 0; $start < $num_words; ++$start ) {
			$window = '';
			for ( $end = $start; $end < $num_words; ++$end ) {
				$window .= $words[ $end ];
				$delta   = strlen( $window ) - $length;
				if ( $delta > $budget ) {
					break;
				}
				if ( $delta < -$budget ) {
					continue;
				}
				$distance = levenshtein( $needle, $window );
				if ( 0 === $distance ) {
					return 0;
				}
				if ( str_replace( 'ight', 'ite', $window ) === $phonetic || ( 2 === $distance && 0 === $delta && self::isAdjacentSwap( $needle, $window ) ) ) {
					$distance = 1;
				}
				$best = min( $best, $distance );
			}
		}

		return $best <= $budget ? $best : null;
	}

	/**
	 * Test whether swapping the first mismatching byte with its neighbor fixes the word.
	 *
	 * @param string $needle Normalized search.
	 * @param string $window Different candidate of the same length.
	 * @return bool
	 */
	private static function isAdjacentSwap( string $needle, string $window ): bool {
		$length = strlen( $needle );
		for ( $i = 0; $i < $length - 1; ++$i ) {
			if ( $needle[ $i ] !== $window[ $i ] ) {
				return substr_replace( $window, $window[ $i + 1 ] . $window[ $i ], $i, 2 ) === $needle;
			}
		}

		return false;
	}

	/**
	 * Widen WordPress search SQL so term- and room-matched events also qualify.
	 *
	 * @param string $search_sql The WHERE fragment produced by WP_Query::parse_search().
	 * @param int[]  $tt_ids     Matching term_taxonomy_ids.
	 * @param string $posts      Posts table name.
	 * @param string $relations  Term relationships table name.
	 * @param string $room_search Optional literal room substring to match.
	 * @return string
	 */
	public static function widenSearchSql( string $search_sql, array $tt_ids, string $posts, string $relations, string $room_search = '' ): string {
		$tt_ids = array_values( array_unique( array_filter( array_map( 'intval', $tt_ids ) ) ) );
		if ( empty( $tt_ids ) && '' === $room_search ) {
			return $search_sql;
		}

		$password = '';
		if ( preg_match( '/\s+AND\s+\(' . preg_quote( $posts, '/' ) . "\.post_password = ''\)\s*$/", $search_sql, $m ) ) {
			$password   = $m[0];
			$search_sql = substr( $search_sql, 0, -strlen( $m[0] ) );
		}

		$text = preg_replace( '/^\s*AND\s+/', '', $search_sql, 1 );
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return $search_sql . $password;
		}

		if ( ! empty( $tt_ids ) ) {
			$in    = implode( ',', $tt_ids );
			$text .= " OR {$posts}.ID IN ( SELECT object_id FROM {$relations} WHERE term_taxonomy_id IN ({$in}) )";
		}
		if ( '' !== $room_search ) {
			global $wpdb;
			$text .= $wpdb->prepare(
				' OR EXISTS ( SELECT 1 FROM %i AS room_meta WHERE room_meta.post_id = %i.ID AND room_meta.meta_key = %s AND room_meta.meta_value LIKE %s )',
				$wpdb->postmeta,
				$posts,
				'_event_room',
				'%' . $wpdb->esc_like( $room_search ) . '%'
			);
		}

		return " AND ( {$text} ) {$password}";
	}

	/**
	 * Replace WordPress search SQL with a term-membership match.
	 *
	 * Used by the zero-result search fallback: events qualify by belonging to
	 * one of the given terms instead of matching the free text. The anonymous
	 * post-password guard WordPress appends to search SQL is preserved.
	 *
	 * @param string $search_sql The WHERE fragment produced by WP_Query::parse_search().
	 * @param int[]  $tt_ids     term_taxonomy_ids events must belong to.
	 * @param string $posts      Posts table name.
	 * @param string $relations  Term relationships table name.
	 * @return string
	 */
	public static function restrictSearchSql( string $search_sql, array $tt_ids, string $posts, string $relations ): string {
		$tt_ids = array_values( array_unique( array_filter( array_map( 'intval', $tt_ids ) ) ) );
		if ( empty( $tt_ids ) ) {
			return $search_sql;
		}

		$password = '';
		if ( preg_match( '/\s+AND\s+\(' . preg_quote( $posts, '/' ) . "\.post_password = ''\)\s*$/", $search_sql, $m ) ) {
			$password = $m[0];
		}

		$in = implode( ',', $tt_ids );

		return " AND {$posts}.ID IN ( SELECT object_id FROM {$relations} WHERE term_taxonomy_id IN ({$in}) ) {$password}";
	}
}
