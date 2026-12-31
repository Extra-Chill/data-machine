<?php
/**
 * Locate saved taxonomy selections before retiring a term.
 *
 * @package DataMachine\Core\WordPress
 */

namespace DataMachine\Core\WordPress;

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;

defined( 'ABSPATH' ) || exit;

final class TermMergeReferences {

	/** @return list<array{code:string,message:string}> */
	public static function blockers( \WP_Term $source ): array {
		global $wpdb;

		$blockers = array();
		foreach ( array(
			'flow'     => new Flows(),
			'pipeline' => new Pipelines(),
		) as $kind => $repository ) {
			$table = $repository->get_table_name();
			$id    = 0;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Destructive operations must check current saved configurations, including inactive flows.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS id, %i AS name, %i AS config FROM %i WHERE %i > %d ORDER BY %i LIMIT 100', $kind . '_id', $kind . '_name', $kind . '_config', $table, $kind . '_id', $id, $kind . '_id' ) );
				if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
					$blockers[] = array(
						'code'    => 'config_read_failed',
						'message' => "Could not inspect saved {$kind} configurations.",
					);
					break;
				}
				$has_more = 100 === count( $rows );
				foreach ( $rows as $row ) {
					$id     = (int) $row->id;
					$config = json_decode( $row->config, true );
					if ( JSON_ERROR_NONE !== json_last_error() ) {
						$blockers[] = array(
							'code'    => 'config_read_failed',
							'message' => sprintf( 'Could not inspect %s "%s" (#%d).', $kind, $row->name, $id ),
						);
					} elseif ( is_array( $config ) && self::references( $config, $source->taxonomy, (int) $source->term_id ) ) {
						$blockers[] = array(
							'code'    => $kind . '_reference',
							'message' => sprintf( 'Referenced by %s "%s" (#%d).', $kind, $row->name, $id ),
						);
					}
				}
			} while ( $has_more );
		}
		return $blockers;
	}

	private static function references( array $config, string $taxonomy, int $id ): bool {
		$keys                = array( $taxonomy, 'taxonomy_' . $taxonomy . '_selection', 'taxonomy_' . $taxonomy . '_filter' );
		$configured_taxonomy = $config['taxonomy'] ?? null;
		if ( $taxonomy === $configured_taxonomy ) {
			$keys = array_merge( $keys, array( 'term', 'terms', 'term_id', 'term_ids' ) );
		}
		foreach ( $config as $key => $value ) {
			if ( in_array( $key, $keys, true ) ) {
				foreach ( is_array( $value ) ? $value : array( $value ) as $candidate ) {
					if ( $id === $candidate || ( is_string( $candidate ) && ctype_digit( $candidate ) && $id === (int) $candidate ) ) {
						return true;
					}
				}
			}
			if ( is_array( $value ) && self::references( $value, $taxonomy, $id ) ) {
				return true;
			}
		}
		return false;
	}
}
