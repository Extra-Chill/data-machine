<?php
/**
 * Shared input contract for explicit promoter assignments on event abilities.
 *
 * @package DataMachineEvents\Abilities
 */

namespace DataMachineEvents\Abilities;

defined( 'ABSPATH' ) || exit;

final class PromoterTerms {

	/** Describe the replacement list accepted by both event abilities. */
	public static function inputSchema(): array {
		return array(
			'type'        => 'array',
			'items'       => array( 'type' => array( 'string', 'integer' ) ),
			'description' => 'Existing promoter term IDs or slugs, replacing all assigned promoters; an empty array clears them.',
		);
	}

	/** Resolve existing promoter IDs without creating terms or changing the event. */
	public static function resolve( $promoters ): array|\WP_Error {
		$error = new \WP_Error( 'invalid_promoters', 'Promoters must be an array of existing promoter term IDs or slugs.', array( 'status' => 400 ) );
		if ( ! is_array( $promoters ) || ! array_is_list( $promoters ) ) {
			return $error;
		}

		$ids = array();
		foreach ( $promoters as $promoter ) {
			if ( is_int( $promoter ) && $promoter > 0 ) {
				$term = get_term( $promoter, 'promoter' );
			} elseif ( is_string( $promoter ) && '' !== $promoter ) {
				$term = get_term_by( 'slug', $promoter, 'promoter' );
			} else {
				return $error;
			}

			if ( ! $term instanceof \WP_Term ) {
				return $error;
			}
			$ids[] = (int) $term->term_id;
		}

		return array_values( array_unique( $ids ) );
	}
}
