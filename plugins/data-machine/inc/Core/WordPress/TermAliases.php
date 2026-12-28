<?php
/**
 * Curated taxonomy term names.
 *
 * @package DataMachine\Core\WordPress
 */

namespace DataMachine\Core\WordPress;

defined( 'ABSPATH' ) || exit;

final class TermAliases {

	private const META_PREFIX = '_datamachine_term_alias_';

	/** Look up a recorded name only; never match (or create) a literal term. */
	public static function find( string $name, string $taxonomy ): ?\WP_Term {
		$key = self::normalize( $name );
		if ( '' === $key || ! taxonomy_exists( $taxonomy ) || TaxonomyHandler::shouldSkipTaxonomy( $taxonomy ) ) {
			return null;
		}

		// Only a numeric identifier that actually resolves as an ID takes precedence.
		$name = trim( $name );
		if ( is_numeric( $name ) && get_term( absint( $name ), $taxonomy ) instanceof \WP_Term ) {
			return null;
		}

		$owners = self::owners( $taxonomy, $key );
		// Fail closed if conflicting data was written outside the normal add path.
		return is_array( $owners ) && 1 === count( $owners ) ? $owners[0] : null;
	}

	/** List the recorded spellings on a literal term. */
	public static function get( string $taxonomy, int $term_id ): array|\WP_Error {
		$term = self::target( $taxonomy, $term_id );
		if ( is_wp_error( $term ) ) {
			return $term;
		}

		$aliases = array();
		foreach ( get_term_meta( $term_id ) as $key => $values ) {
			if ( str_starts_with( $key, self::prefix( $taxonomy ) ) ) {
				$aliases[] = (string) $values[0];
			}
		}
		sort( $aliases, SORT_STRING );
		return $aliases;
	}

	/** Record a name, or return the existing spelling on an idempotent add. */
	public static function add( string $taxonomy, int $term_id, string $name ): string|\WP_Error {
		return self::store( $taxonomy, $term_id, $name );
	}

	/** Copy a source-owned alias before deletion without removing the original. */
	public static function copyForMerge( \WP_Term $source, \WP_Term $target, string $name ): string|\WP_Error {
		return self::store( $target->taxonomy, (int) $target->term_id, $name, $source );
	}

	private static function store( string $taxonomy, int $term_id, string $name, ?\WP_Term $source = null ): string|\WP_Error {
		$term = self::target( $taxonomy, $term_id );
		if ( is_wp_error( $term ) ) {
			return $term;
		}

		$key = self::normalize( $name );
		if ( '' === $key || self::normalize( $term->name ) === $key ) {
			return self::error( 'term_alias_invalid', 'An alias must be nonempty and different from the term name.', 400 );
		}

		$owners = self::owners( $taxonomy, $key );
		if ( is_wp_error( $owners ) ) {
			return $owners;
		}

		$meta_key      = self::meta_key( $taxonomy, $key );
		$already_saved = false;
		foreach ( $owners as $owner ) {
			if ( $term_id === (int) $owner->term_id ) {
				$already_saved = true;
			} elseif ( null === $source || $taxonomy !== $source->taxonomy || (int) $source->term_id !== (int) $owner->term_id ) {
				return self::error( 'term_alias_conflict', sprintf( 'This name already aliases term %d.', $owner->term_id ), 409 );
			}
		}
		if ( $already_saved ) {
			return (string) get_term_meta( $term_id, $meta_key, true );
		}

		$name = trim( $name );
		if ( ! is_int( add_term_meta( $term_id, $meta_key, wp_slash( $name ), true ) ) ) {
			return self::error( 'term_alias_write_failed', 'Could not save the term alias.', 500 );
		}
		return $name;
	}

	/** Remove a normalized name only from the specified term. */
	public static function remove( string $taxonomy, int $term_id, string $name ): bool|\WP_Error {
		$term = self::target( $taxonomy, $term_id );
		if ( is_wp_error( $term ) ) {
			return $term;
		}

		$key = self::normalize( $name );
		if ( '' === $key ) {
			return self::error( 'term_alias_invalid', 'An alias must be nonempty.', 400 );
		}

		$meta_key = self::meta_key( $taxonomy, $key );
		if ( ! metadata_exists( 'term', $term_id, $meta_key ) ) {
			return false;
		}
		if ( ! delete_term_meta( $term_id, $meta_key ) ) {
			return self::error( 'term_alias_write_failed', 'Could not remove the term alias.', 500 );
		}
		return true;
	}

	/** Whether a key belongs to the alias store rather than ordinary term meta. */
	public static function isAliasKey( string $key ): bool {
		return str_starts_with( $key, self::META_PREFIX );
	}

	/** Normalize names consistently for alias comparisons. */
	public static function normalize( string $name ): string {
		$name = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		return mb_strtolower( $name, 'UTF-8' );
	}

	private static function prefix( string $taxonomy ): string {
		return self::META_PREFIX . $taxonomy . ':';
	}

	private static function meta_key( string $taxonomy, string $key ): string {
		// ASCII digest avoids accent/punctuation equivalence under database collations.
		return self::prefix( $taxonomy ) . hash( 'sha256', $key );
	}

	private static function owners( string $taxonomy, string $key ): array|\WP_Error {
		return get_terms(
			array(
				'taxonomy'      => $taxonomy,
				'hide_empty'    => false,
				'number'        => 3, // Target, merge source, and any conflicting third owner.
				'meta_key'      => self::meta_key( $taxonomy, $key ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded lookup by indexed key.
				'cache_results' => false, // Term meta changes do not invalidate cached term queries.
			)
		);
	}

	private static function target( string $taxonomy, int $term_id ): \WP_Term|\WP_Error {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return self::error( 'taxonomy_not_found', 'Taxonomy does not exist.', 404 );
		}
		if ( TaxonomyHandler::shouldSkipTaxonomy( $taxonomy ) ) {
			return self::error( 'taxonomy_not_modifiable', 'Cannot manage aliases in a system taxonomy.', 403 );
		}
		$term = $term_id > 0 ? get_term( $term_id, $taxonomy ) : null;
		return $term instanceof \WP_Term ? $term : self::error( 'term_not_found', 'Target term does not exist in the taxonomy.', 404 );
	}

	private static function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
