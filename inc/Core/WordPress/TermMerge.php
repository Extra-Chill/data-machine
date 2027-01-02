<?php
/**
 * Merge literal taxonomy terms without changing object content.
 *
 * @package DataMachine\Core\WordPress
 */

namespace DataMachine\Core\WordPress;

use WP_Error;
use WP_Term;

defined( 'ABSPATH' ) || exit;

final class TermMerge {

	private const SAMPLE_SIZE = 25;

	/** @param int[] $source_ids Source term IDs, processed in request order. */
	public static function run( string $taxonomy, array $source_ids, int $target_id, bool $apply = false ): array|WP_Error {
		if ( ! taxonomy_exists( $taxonomy ) || TaxonomyHandler::shouldSkipTaxonomy( $taxonomy ) ) {
			return new WP_Error( 'invalid_merge_taxonomy', 'The taxonomy does not exist or is a system taxonomy.' );
		}
		$target = $target_id > 0 ? get_term( $target_id, $taxonomy ) : null;
		if ( ! $target instanceof WP_Term ) {
			return new WP_Error( 'invalid_merge_target', 'The target does not exist in the specified taxonomy.' );
		}
		$result = array(
			'success' => true,
			'apply'   => $apply,
			'target'  => self::identity( $target ),
			'sources' => array(),
		);
		foreach ( array_unique( $source_ids ) as $source_id ) {
			// Reload between sources because an earlier merge may have filled the target.
			$target = get_term( $target_id, $taxonomy );
			if ( ! $target instanceof WP_Term ) {
				$result['sources'][] = array( 'term_id' => $source_id ) + self::failure( 'target_missing', 'The target is no longer available.' );
				$result['success']   = false;
				break;
			}
			$source_result       = self::mergeSource( $source_id, $target, $apply );
			$result['sources'][] = $source_result;
			$result['success']   = $result['success'] && ! empty( $source_result['success'] );
		}
		return $result;
	}

	private static function identity( WP_Term $term ): array {
		$url = get_term_link( $term );
		return array(
			'term_id'  => (int) $term->term_id,
			'taxonomy' => $term->taxonomy,
			'name'     => $term->name,
			'slug'     => $term->slug,
			'url'      => is_wp_error( $url ) ? '' : $url,
		);
	}

	private static function mergeSource( int $id, WP_Term $target, bool $apply ): array {
		$taxonomy  = $target->taxonomy;
		$target_id = (int) $target->term_id;
		$source    = $id > 0 ? get_term( $id ) : false;
		if ( null === $source ) {
			return array(
				'term_id'  => $id,
				'success'  => true,
				'status'   => 'missing',
				'blockers' => array(),
			);
		}
		if ( ! $source instanceof WP_Term || $taxonomy !== $source->taxonomy ) {
			return array( 'term_id' => $id ) + self::blocked( array( self::issue( 'invalid_source', 'The source is not a term in the specified taxonomy.' ) ) );
		}

		$result         = self::identity( $source );
		$blockers       = self::blockers( $source, $target );
		$objects        = get_objects_in_term( $id, $taxonomy );
		$objects_failed = self::databaseFailed();
		$targets        = get_objects_in_term( $target_id, $taxonomy );
		$targets_failed = self::databaseFailed();
		$aliases        = TermAliases::get( $taxonomy, $id );
		if ( $objects_failed || $targets_failed || is_wp_error( $objects ) || is_wp_error( $targets ) || is_wp_error( $aliases ) || self::databaseFailed() ) {
			$blockers[] = self::issue( 'source_read_failed', 'Could not inspect relationships or aliases.' );
			return $result + self::blocked( $blockers );
		}
		$aliases = array_values( array_filter( $aliases, static fn( string $name ): bool => TermAliases::normalize( $name ) !== TermAliases::normalize( $target->name ) ) );
		$both    = array_values( array_intersect( $objects, $targets ) );
		$meta    = self::metaPlan( $id, $target_id );
		$result += array(
			'object_count'             => count( $objects ),
			'object_sample'            => array_map( 'intval', array_slice( $objects, 0, self::SAMPLE_SIZE ) ),
			'already_on_target_count'  => count( $both ),
			'already_on_target_sample' => array_map( 'intval', array_slice( $both, 0, self::SAMPLE_SIZE ) ),
			'meta_to_fill'             => array_keys( $meta['fill'] ),
			'meta_conflicts'           => $meta['conflicts'],
			'will_fill_description'    => '' === $target->description && '' !== $source->description,
			'aliases_to_move'          => $aliases,
			'source_name_alias_needed' => TermAliases::normalize( $source->name ) !== TermAliases::normalize( $target->name ),
		);
		if ( $blockers ) {
			return $result + self::blocked( $blockers );
		}
		$result['blockers'] = array();
		if ( ! $apply ) {
			return $result + array(
				'success' => true,
				'status'  => 'planned',
			);
		}

		$result['objects_reassigned']  = 0;
		$result['description_filled']  = false;
		$result['meta_filled']         = array();
		$result['aliases_moved']       = array();
		$result['deleted']             = false;
		$result['source_name_aliased'] = false;
		foreach ( $objects as $object_id ) {
			if ( ! self::reassign( (int) $object_id, $source, $target ) ) {
				return $result + self::failure( 'reassignment_failed', sprintf( 'Could not verify reassignment of object %d.', $object_id ) );
			}
			++$result['objects_reassigned'];
		}
		if ( ! self::sourceIsEmpty( $source ) ) {
			return $result + self::failure( 'source_not_empty', 'Could not confirm that the source has no remaining objects.' );
		}

		$current = get_term( $target_id, $taxonomy );
		if ( ! $current instanceof WP_Term ) {
			return $result + self::failure( 'target_missing', 'The target is no longer available.' );
		}
		if ( '' === $current->description && '' !== $source->description ) {
			$saved   = wp_update_term( $target_id, $taxonomy, array( 'description' => wp_slash( $source->description ) ) );
			$current = get_term( $target_id, $taxonomy );
			if ( is_wp_error( $saved ) || ! $current instanceof WP_Term || $source->description !== $current->description ) {
				return $result + self::failure( 'description_failed', 'Could not copy the source description.' );
			}
			$result['description_filled'] = true;
		}
		foreach ( self::metaPlan( $id, $target_id )['fill'] as $key => $values ) {
			if ( ! self::fillMeta( $target_id, (string) $key, $values ) ) {
				return $result + self::failure( 'meta_failed', sprintf( 'Could not fill term meta "%s".', $key ) );
			}
			$result['meta_filled'][] = (string) $key;
		}
		foreach ( $aliases as $alias ) {
			$copied = TermAliases::copyForMerge( $source, $current, $alias );
			if ( is_wp_error( $copied ) ) {
				return $result + self::failure( 'alias_move_failed', $copied->get_error_message() );
			}
			$removed = TermAliases::remove( $taxonomy, $id, $alias );
			if ( is_wp_error( $removed ) ) {
				return $result + self::failure( 'alias_move_failed', $removed->get_error_message() );
			}
			$result['aliases_moved'][] = $alias;
		}

		// Hooks on writes may have added relationships or new configuration references.
		$blockers = self::blockers( $source, $current );
		if ( $blockers ) {
			$result['blockers'] = $blockers;
			return $result + self::failure( 'source_blocked', 'The source became blocked during the merge.' );
		}
		if ( ! self::sourceIsEmpty( $source ) ) {
			return $result + self::failure( 'source_not_empty', 'Could not confirm that the source is still empty.' );
		}
		$deleted = wp_delete_term( $id, $taxonomy );
		if ( true !== $deleted || term_exists( $id, $taxonomy ) ) {
			return $result + self::failure( 'delete_failed', is_wp_error( $deleted ) ? $deleted->get_error_message() : 'Could not confirm source deletion.' );
		}
		$result['deleted'] = true;

		$alias_error = null;
		if ( $result['source_name_alias_needed'] ) {
			$added = TermAliases::add( $taxonomy, $target_id, $source->name );
			if ( is_wp_error( $added ) ) {
				$alias_error = $added;
			} else {
				$result['source_name_aliased'] = true;
			}
		}

		/** Fires once after a duplicate term is retired, even if its final name alias could not be saved. */
		do_action( 'datamachine_term_merged', $source, $current, $result['url'] );
		if ( $alias_error ) {
			return $result + self::failure( 'source_name_alias_failed', 'The source was deleted, but its name was not saved as an alias: ' . $alias_error->get_error_message() );
		}
		return $result + array(
			'success' => true,
			'status'  => 'merged',
		);
	}

	private static function blockers( WP_Term $source, WP_Term $target ): array {
		$taxonomy = $source->taxonomy;
		$id       = (int) $source->term_id;
		$blockers = array();
		if ( $id === (int) $target->term_id ) {
			$blockers[] = self::issue( 'same_term', 'The source and target are the same term.' );
		}
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			$children = get_terms( array(
				'taxonomy'   => $taxonomy,
				'parent'     => $id,
				'hide_empty' => false,
				'fields'     => 'ids',
				'number'     => 1,
			) );
			if ( is_wp_error( $children ) || self::databaseFailed() ) {
				$blockers[] = self::issue( 'children_read_failed', 'Could not confirm that the source has no child terms.' );
			} elseif ( $children ) {
				$blockers[] = self::issue( 'has_children', 'The source has child terms.' );
			}
		}
		$tax = get_taxonomy( $taxonomy );
		if ( ( 'category' === $taxonomy && (int) get_option( 'default_category' ) === $id ) || ( $tax && ! empty( $tax->default_term ) && (int) get_option( 'default_term_' . $taxonomy ) === $id ) ) {
			$blockers[] = self::issue( 'default_term', 'The source is the default term for this taxonomy.' );
		}
		$core_blockers = array_merge( $blockers, TermMergeReferences::blockers( $source ) );
		/** Plugins may add reasons to refuse the merge, but cannot bypass core safety checks. */
		$filtered = apply_filters( 'datamachine_term_merge_blockers', $core_blockers, $source, $target );
		return array_values( array_unique( array_merge( $core_blockers, $filtered ), SORT_REGULAR ) );
	}

	private static function issue( string $code, string $message ): array {
		return array(
			'code'    => $code,
			'message' => $message,
		);
	}

	private static function blocked( array $blockers ): array {
		return array(
			'success'  => false,
			'status'   => 'blocked',
			'blockers' => $blockers,
		);
	}

	private static function failure( string $code, string $message ): array {
		return array(
			'success' => false,
			'status'  => 'failed',
			'error'   => self::issue( $code, $message ),
		);
	}

	/** @phpstan-impure */
	private static function databaseFailed(): bool {
		global $wpdb;
		return '' !== $wpdb->last_error;
	}

	/** @phpstan-impure */
	private static function sourceIsEmpty( WP_Term $source ): bool {
		return array() === get_objects_in_term( (int) $source->term_id, $source->taxonomy ) && ! self::databaseFailed();
	}

	/** @return int[]|null Null on read failure. */
	private static function orderedIds( int $object_id, string $taxonomy ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The taxonomy API does not expose stored relationship order.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY CASE WHEN tr.term_order > 0 THEN 0 ELSE 1 END, tr.term_order, tt.term_id', $wpdb->term_relationships, $wpdb->term_taxonomy, $object_id, $taxonomy ) );
		return self::databaseFailed() ? null : array_map( 'intval', $ids );
	}

	private static function reassign( int $object_id, WP_Term $source, WP_Term $target ): bool {
		$taxonomy = $source->taxonomy;
		$existing = self::orderedIds( $object_id, $taxonomy );
		if ( null === $existing ) {
			return false;
		}
		$source_id = (int) $source->term_id;
		$target_id = (int) $target->term_id;
		if ( ! in_array( $source_id, $existing, true ) ) {
			return in_array( $target_id, $existing, true );
		}
		// WordPress can silently skip a failed relationship insert. Verify the
		// target exists before asking WordPress to remove the source relationship.
		if ( ! in_array( $target_id, $existing, true ) ) {
			$added = wp_set_object_terms( $object_id, array( $target_id ), $taxonomy, true );
			if ( is_wp_error( $added ) || ! in_array( $target_id, self::orderedIds( $object_id, $taxonomy ) ?? array(), true ) ) {
				return false;
			}
		}
		$next   = array_values( array_unique( array_map( static fn( int $id ): int => $source_id === $id ? $target_id : $id, $existing ) ) );
		$saved  = wp_set_object_terms( $object_id, $next, $taxonomy, false );
		$actual = self::orderedIds( $object_id, $taxonomy );
		$tax    = get_taxonomy( $taxonomy );
		if ( ! is_wp_error( $saved ) && null !== $actual && ( ! empty( $tax->sort ) ? $next === $actual : count( $actual ) === count( $next ) && ! array_diff( $next, $actual ) ) ) {
			return true;
		}
		// Best effort: restore the original relationship list so a retry can
		// recalculate the replacement position if WordPress partially wrote it.
		wp_set_object_terms( $object_id, $existing, $taxonomy, false );
		return false;
	}

	/** Same emptiness rules as merge-term-meta, applied to every stored row. */
	private static function nonEmpty( array $values ): array {
		return array_values( array_filter( $values, static fn( $value ): bool => null !== $value && '' !== $value && array() !== $value ) );
	}

	private static function metaPlan( int $source_id, int $target_id ): array {
		$plan = array(
			'fill'      => array(),
			'conflicts' => array(),
		);
		foreach ( array_keys( get_term_meta( $source_id ) ) as $key ) {
			$key = (string) $key;
			if ( TermAliases::isAliasKey( $key ) ) {
				continue;
			}
			$incoming = self::nonEmpty( get_term_meta( $source_id, $key, false ) );
			$existing = self::nonEmpty( get_term_meta( $target_id, $key, false ) );
			if ( $incoming && ! $existing ) {
				$plan['fill'][ $key ] = $incoming;
			} elseif ( $incoming && $existing !== $incoming ) {
				$plan['conflicts'][] = $key;
			}
		}
		return $plan;
	}

	private static function fillMeta( int $id, string $key, array $values ): bool {
		$current = get_term_meta( $id, $key, false );
		if ( self::nonEmpty( $current ) ) {
			return false;
		}
		if ( $current && ! delete_term_meta( $id, $key ) ) {
			return false;
		}
		$added = array();
		foreach ( $values as $value ) {
			$mid = add_term_meta( $id, $key, wp_slash( $value ) );
			if ( ! is_int( $mid ) ) {
				break;
			}
			$added[] = $mid;
		}
		if ( count( $added ) === count( $values ) && get_term_meta( $id, $key, false ) === $values ) {
			return true;
		}
		foreach ( $added as $mid ) {
			delete_metadata_by_mid( 'term', $mid );
		}
		return false;
	}
}
