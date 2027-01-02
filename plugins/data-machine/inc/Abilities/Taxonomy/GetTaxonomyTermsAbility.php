<?php
/**
 * Get Taxonomy Terms Ability
 *
 * Handles retrieving taxonomy terms with filtering and pagination.
 *
 * @package DataMachine\Abilities\Taxonomy
 * @since 0.13.7
 */

namespace DataMachine\Abilities\Taxonomy;

use DataMachine\Core\WordPress\TaxonomyHandler;
use DataMachine\Abilities\PermissionHelper;

defined( 'ABSPATH' ) || exit;

class GetTaxonomyTermsAbility extends AbstractTaxonomyAbility {

	protected function isReadOnly(): bool {
		return true;
	}

	protected function getAbilityName(): string {
		return 'datamachine/get-taxonomy-terms';
	}

	protected function getAbilityArgs(): array {
		return array(
			'label'               => __( 'Get Taxonomy Terms', 'data-machine' ),
			'description'         => __( 'Retrieve taxonomy terms with optional filtering by taxonomy, search, and pagination.', 'data-machine' ),
			'category'            => 'datamachine-taxonomy',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'taxonomy'   => array(
						'type'        => 'string',
						'description' => __( 'Taxonomy slug (category, post_tag, custom taxonomy)', 'data-machine' ),
					),
					'search'     => array(
						'type'        => 'string',
						'description' => __( 'Search term to filter terms by name', 'data-machine' ),
					),
					'parent'     => array(
						'type'        => 'integer',
						'description' => __( 'Parent term ID to get child terms', 'data-machine' ),
					),
					'hide_empty' => array(
						'type'        => 'boolean',
						'description' => __( 'Hide terms with no posts (default: false)', 'data-machine' ),
					),
					'number'     => array(
						'type'        => 'integer',
						'description' => __( 'Maximum number of terms to return', 'data-machine' ),
					),
					'offset'     => array(
						'type'        => 'integer',
						'description' => __( 'Number of terms to skip', 'data-machine' ),
					),
					'orderby'    => array(
						'type'        => 'string',
						'enum'        => array( 'name', 'slug', 'term_id', 'count' ),
						'description' => __( 'Sort field (default: name)', 'data-machine' ),
					),
					'order'      => array(
						'type'        => 'string',
						'enum'        => array( 'ASC', 'DESC' ),
						'description' => __( 'Sort order (default: ASC)', 'data-machine' ),
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'terms'   => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'term_id'    => array( 'type' => 'integer' ),
								'name'       => array( 'type' => 'string' ),
								'slug'       => array( 'type' => 'string' ),
								'count'      => array( 'type' => 'integer' ),
								'parent'     => array( 'type' => 'integer' ),
								'term_group' => array( 'type' => 'integer' ),
							),
						),
					),
					'total'   => array( 'type' => 'integer' ),
					'error'   => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'checkPermission' ),
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}

	/**
	 * Execute get taxonomy terms ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error Result with taxonomy terms data or failure.
	 */
	public function execute( array $input ): array|\WP_Error {
		$taxonomy   = $input['taxonomy'] ?? null;
		$search     = $input['search'] ?? '';
		$parent     = $input['parent'] ?? null;
		$hide_empty = $input['hide_empty'] ?? false;
		$number     = $input['number'] ?? null;
		$offset     = $input['offset'] ?? null;
		$orderby    = $input['orderby'] ?? 'name';
		$order      = $input['order'] ?? 'ASC';

		// Validate taxonomy
		if ( ! empty( $taxonomy ) && ! taxonomy_exists( $taxonomy ) ) {
			return $this->abilityError( 'taxonomy_not_found', "Taxonomy '{$taxonomy}' does not exist", 404 );
		}

		if ( ! empty( $taxonomy ) && TaxonomyHandler::shouldSkipTaxonomy( $taxonomy ) ) {
			return $this->abilityError( 'taxonomy_not_accessible', "Taxonomy '{$taxonomy}' is a system taxonomy and cannot be accessed", 403 );
		}

		// An omitted taxonomy must not expose private or system taxonomies.
		if ( ! PermissionHelper::can_manage() ) {
			$public_taxonomies = array_values(
				array_filter(
					get_taxonomies( array( 'public' => true ) ),
					static fn( $name ) => ! TaxonomyHandler::shouldSkipTaxonomy( $name )
				)
			);
			if ( ! empty( $taxonomy ) && ! in_array( $taxonomy, $public_taxonomies, true ) ) {
				return $this->abilityError( 'taxonomy_read_forbidden', 'This taxonomy is not public.', 403 );
			}
			$taxonomy = empty( $taxonomy ) ? $public_taxonomies : $taxonomy;
			if ( empty( $taxonomy ) ) {
				return array(
					'success' => true,
					'terms'   => array(),
					'total'   => 0,
				);
			}
		}

		// Build get_terms arguments. Inputs are schema-validated; casts keep the
		// get_terms() argument shape explicit.
		$args = array(
			'hide_empty' => (bool) $hide_empty,
			'orderby'    => (string) $orderby,
			'order'      => (string) $order,
			'fields'     => 'all',
		);

		// Omitting taxonomy queries every taxonomy, as get_terms() does for null.
		if ( is_array( $taxonomy ) ) {
			$args['taxonomy'] = array_map( 'strval', $taxonomy );
		} elseif ( is_string( $taxonomy ) && '' !== $taxonomy ) {
			$args['taxonomy'] = $taxonomy;
		}

		if ( ! empty( $search ) ) {
			$args['search'] = (string) $search;
		}

		if ( null !== $parent ) {
			$args['parent'] = (int) $parent;
		}

		if ( null !== $number ) {
			$args['number'] = (int) $number;
		}

		if ( null !== $offset ) {
			$args['offset'] = (int) $offset;
		}

		$terms = get_terms( $args );

		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		// Format terms data
		$formatted_terms = array();
		foreach ( $terms as $term ) {
			$formatted_terms[] = array(
				'term_id'    => $term->term_id,
				'name'       => $term->name,
				'slug'       => $term->slug,
				'count'      => $term->count,
				'parent'     => $term->parent,
				'term_group' => $term->term_group,
			);
		}

		return array(
			'success' => true,
			'terms'   => $formatted_terms,
			'total'   => count( $formatted_terms ),
		);
	}
}
