<?php
// phpcs:disable Universal.Operators.StrictComparisons.LooseEqual,PSR2.Files.EndFileNewline.TooMany -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reviewed legacy SQL identifiers and trusted renderer output; dynamic values remain prepared and fields escaped.
/**
 * Filter Abilities
 *
 * Provides filter/taxonomy data via WordPress Abilities API.
 * Single source of truth for filter options with geo-filtering,
 * cross-filtering, and archive context support.
 *
 * Consumers: Filters REST controller, render.php (filter-bar visibility),
 * CLI, REST, MCP — anything that needs to know "what filter options exist?"
 *
 * @package DataMachineEvents\Abilities
 */

namespace DataMachineEvents\Abilities;

use DataMachineEvents\Blocks\Calendar\Geo_Query;
use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
use DataMachineEvents\Blocks\Calendar\Query\ScopeResolver;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventPerformers;
use DataMachineEvents\Core\EventVisibility;
use DataMachineEvents\Core\TermLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FilterAbilities {

	private static bool $registered          = false;
	private bool $grouped_term_counts_failed = false;

	/**
	 * Matched-ID chunk size for fallback term counting.
	 *
	 * A static property rather than a constant so tests can exercise the
	 * chunk boundary without seeding a thousand events (#3901).
	 *
	 * @var int<1, max>
	 */
	private static $fallback_chunk_size = 1000;

	public function __construct() {
		if ( ! self::$registered ) {
			$this->registerAbilities();
			self::$registered = true;
		}
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'data-machine-events/get-filter-options',
				array(
					'label'               => __( 'Get Filter Options', 'data-machine-events' ),
					'description'         => __( 'Get available taxonomy filter options with event counts, supporting geo-filtering, cross-filtering, and archive context', 'data-machine-events' ),
					'category'            => 'datamachine-events-events',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'active_filters'   => array(
								'type'        => 'object',
								'description' => 'Active filter selections keyed by taxonomy slug [taxonomy => [term_ids]]',
							),
							'date_context'     => array(
								'type'       => 'object',
								'properties' => array(
									'date_start' => array( 'type' => 'string' ),
									'date_end'   => array( 'type' => 'string' ),
									'past'       => array( 'type' => 'string' ),
								),
							),
							'archive_taxonomy' => array(
								'type'        => 'string',
								'description' => 'Archive constraint taxonomy slug',
							),
							'archive_term_id'  => array(
								'type'        => 'integer',
								'description' => 'Archive constraint term ID',
							),
							'geo_lat'          => array(
								'type'        => 'number',
								'description' => 'Latitude for geo-filtering',
							),
							'geo_lng'          => array(
								'type'        => 'number',
								'description' => 'Longitude for geo-filtering',
							),
							'geo_radius'       => array(
								'type'        => 'number',
								'description' => 'Search radius (default: 25)',
							),
							'geo_radius_unit'  => array(
								'type'        => 'string',
								'description' => 'Radius unit: mi or km (default: mi)',
							),
							'context'          => array(
								'type'        => 'string',
								'description' => 'Filter context: modal, inline, badge (default: modal)',
							),
							'event_search'     => array(
								'type'        => 'string',
								'description' => 'Search query string',
							),
							'scope'            => array(
								'type'        => 'string',
								'description' => 'Time scope: today, tonight, this-weekend, this-week',
							),
							'scope_token'      => array(
								'type'        => 'string',
								'description' => 'Opaque consumer-minted scope token passed to the authoritative event query',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'         => array( 'type' => 'boolean' ),
							'taxonomies'      => array(
								'type'        => 'object',
								'description' => 'Taxonomy data with hierarchy and event counts, keyed by taxonomy slug',
							),
							'archive_context' => array(
								'type'       => 'object',
								'properties' => array(
									'taxonomy'  => array( 'type' => 'string' ),
									'term_id'   => array( 'type' => 'integer' ),
									'term_name' => array( 'type' => 'string' ),
								),
							),
							'geo_context'     => array(
								'type'       => 'object',
								'properties' => array(
									'active'      => array( 'type' => 'boolean' ),
									'venue_count' => array( 'type' => 'integer' ),
									'lat'         => array( 'type' => 'number' ),
									'lng'         => array( 'type' => 'number' ),
									'radius'      => array( 'type' => 'number' ),
									'radius_unit' => array( 'type' => 'string' ),
								),
							),
							'meta'            => array(
								'type'       => 'object',
								'properties' => array(
									'context'        => array( 'type' => 'string' ),
									'active_filters' => array( 'type' => 'object' ),
									'date_context'   => array( 'type' => 'object' ),
								),
							),
						),
					),
					'execute_callback'    => array( $this, 'executeGetFilterOptions' ),
					'permission_callback' => '__return_true',
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/**
	 * Execute get-filter-options ability
	 *
	 * Builds taxonomy filter options with event counts, applying:
	 * - Archive context constraint (taxonomy archive pages)
	 * - Geo constraint (nearby venues via haversine)
	 * - Cross-filtering (selecting one taxonomy recalculates others)
	 * - Date context (future/past/date range)
	 *
	 * @param array $input Input parameters.
	 * @return array Filter options data.
	 */
	public function executeGetFilterOptions( array $input ): array {
		$active_filters = is_array( $input['active_filters'] ?? null ) ? $input['active_filters'] : array();
		$context        = $input['context'] ?? 'modal';

		$date_context = array(
			'date_start' => $input['date_context']['date_start'] ?? '',
			'date_end'   => $input['date_context']['date_end'] ?? '',
			'past'       => $input['date_context']['past'] ?? '',
		);

		$scope          = sanitize_key( $input['scope'] ?? '' );
		$scope_resolved = ScopeResolver::is_valid( $scope ) ? ScopeResolver::resolve( $scope ) : null;
		$date_bounds    = ScopeResolver::intersect_date_bounds( array( $date_context, $scope_resolved ) );

		$date_context['date_start'] = $date_bounds['date_start'];
		$date_context['date_end']   = $date_bounds['date_end'];
		$date_context['time_start'] = $scope_resolved && ( $scope_resolved['date_start'] ?? '' ) === $date_bounds['date_start']
			? ( $scope_resolved['time_start'] ?? '' )
			: '';
		$date_context['time_end']   = $scope_resolved && ( $scope_resolved['date_end'] ?? '' ) === $date_bounds['date_end']
			? ( $scope_resolved['time_end'] ?? '' )
			: '';

		// Build archive constraint.
		$archive_taxonomy = sanitize_key( $input['archive_taxonomy'] ?? '' );
		$archive_term_id  = absint( $input['archive_term_id'] ?? 0 );

		$archive_context    = array();
		$tax_query_override = null;

		if ( $archive_taxonomy && $archive_term_id ) {
			$tax_query_override = array(
				array(
					'taxonomy' => $archive_taxonomy,
					'field'    => 'term_id',
					'terms'    => $archive_term_id,
				),
			);

			$term            = get_term( $archive_term_id, $archive_taxonomy );
			$archive_context = array(
				'taxonomy'  => $archive_taxonomy,
				'term_id'   => $archive_term_id,
				'term_name' => $term && ! is_wp_error( $term ) ? $term->name : '',
			);
		}

		// Build geo constraint.
		$geo_lat    = $input['geo_lat'] ?? '';
		$geo_lng    = $input['geo_lng'] ?? '';
		$geo_radius = $input['geo_radius'] ?? 25;
		$geo_unit   = $input['geo_radius_unit'] ?? 'mi';

		$geo_context = array(
			'active'      => false,
			'venue_count' => 0,
			'lat'         => 0,
			'lng'         => 0,
			'radius'      => (float) $geo_radius,
			'radius_unit' => $geo_unit,
		);

		// Skip the haversine sweep when the request is already scoped to a
		// single venue archive — a venue is one point, the radius cannot
		// further filter what's already a one-venue result. Only `venue`
		// short-circuits because archives of other taxonomies can span
		// multiple coordinates and still benefit from proximity filtering.
		$skip_geo = 'venue' === $archive_taxonomy && $archive_term_id;

		if ( ! $skip_geo && ! empty( $geo_lat ) && ! empty( $geo_lng ) ) {
			$geo_lat    = (float) $geo_lat;
			$geo_lng    = (float) $geo_lng;
			$geo_radius = (float) $geo_radius;

			if ( Geo_Query::validate_params( $geo_lat, $geo_lng, $geo_radius ) ) {
				$nearby_venue_ids = Geo_Query::get_venue_ids_within_radius( $geo_lat, $geo_lng, $geo_radius, $geo_unit );

				// Only constrain by venue proximity when the haversine actually
				// found venues in radius. An empty match means "no additional
				// geo signal" — drop the geo constraint and fall back to the
				// other constraints instead of forcing terms => [0], which would
				// guarantee an empty result even when the active filters (e.g. a
				// location term) have events. See #378.
				if ( ! empty( $nearby_venue_ids ) ) {
					$geo_context = array(
						'active'      => true,
						'venue_count' => count( $nearby_venue_ids ),
						'lat'         => $geo_lat,
						'lng'         => $geo_lng,
						'radius'      => $geo_radius,
						'radius_unit' => $geo_unit,
					);
				}
			}
		}

		$query_context = array(
			'event_search' => sanitize_text_field( $input['event_search'] ?? '' ),
			'scope_token'  => sanitize_text_field( $input['scope_token'] ?? '' ),
			'geo'          => $geo_context['active'] ? array(
				'lat'    => $geo_context['lat'],
				'lng'    => $geo_context['lng'],
				'radius' => $geo_context['radius'],
				'unit'   => $geo_context['radius_unit'],
			) : array(),
		);

		$taxonomies_data = $this->get_all_taxonomies_with_counts( $active_filters, $date_context, $tax_query_override, $query_context );

		return array(
			'success'         => true,
			'taxonomies'      => $taxonomies_data,
			'archive_context' => $archive_context,
			'geo_context'     => $geo_context,
			'meta'            => array(
				'context'        => $context,
				'active_filters' => $active_filters,
				'date_context'   => $date_context,
				'event_search'   => $query_context['event_search'],
				'scope'          => $scope,
			),
		);
	}

	/**
	 * Get all taxonomies with event counts using real-time cross-filtering.
	 *
	 * @param array      $active_filters    Active filter selections keyed by taxonomy slug.
	 * @param array      $date_context      Optional date filtering context (date_start, date_end, past).
	 * @param array|null $tax_query_override Optional taxonomy query override.
	 * @param array      $query_context     Search, geo, and opaque scope-token context.
	 * @return array Structured taxonomy data with hierarchy and event counts.
	 */
	private function get_all_taxonomies_with_counts( $active_filters = array(), $date_context = array(), $tax_query_override = null, $query_context = array() ) {
		$taxonomies_data = array();

		$taxonomies = get_object_taxonomies( Event_Post_Type::POST_TYPE, 'objects' );

		if ( ! $taxonomies ) {
			return $taxonomies_data;
		}

		$excluded_taxonomies = apply_filters( 'data_machine_events_excluded_taxonomies', array(), 'modal' );

		$included_taxonomies = array();
		foreach ( $taxonomies as $taxonomy ) {
			if ( in_array( $taxonomy->name, $excluded_taxonomies, true ) || ! $taxonomy->public ) {
				continue;
			}
			$included_taxonomies[ $taxonomy->name ] = $taxonomy;
		}

		$shared_counts = empty( $active_filters )
			? $this->get_grouped_term_counts( array_keys( $included_taxonomies ), $date_context, array(), $tax_query_override, $query_context )
			: false;

		foreach ( $included_taxonomies as $taxonomy ) {
			$taxonomy_counts = is_array( $shared_counts ) ? ( $shared_counts[ $taxonomy->name ] ?? array() ) : null;

			$terms_hierarchy = $this->get_taxonomy_hierarchy( $taxonomy->name, null, $date_context, $active_filters, $tax_query_override, $query_context, $taxonomy_counts );

			if ( ! empty( $terms_hierarchy ) ) {
				$taxonomies_data[ $taxonomy->name ] = array(
					'label'        => $taxonomy->label,
					'name'         => $taxonomy->name,
					'hierarchical' => $taxonomy->hierarchical,
					'terms'        => $terms_hierarchy,
				);
			}
		}

		return $taxonomies_data;
	}

	/**
	 * Get terms in a taxonomy filtered by allowed term IDs.
	 *
	 * @param string     $taxonomy_slug   Taxonomy to get terms for.
	 * @param array|null $allowed_term_ids Limit to these term IDs, or null for all.
	 * @param array      $date_context    Optional date filtering context.
	 * @param array      $active_filters  Optional active taxonomy filters for cross-filtering.
	 * @param array|null $tax_query_override Optional taxonomy query override.
	 * @param array      $query_context   Search, geo, and opaque scope-token context.
	 * @return array Hierarchical term structure with event counts.
	 */
	private function get_taxonomy_hierarchy( $taxonomy_slug, $allowed_term_ids = null, $date_context = array(), $active_filters = array(), $tax_query_override = null, $query_context = array(), ?array $term_counts = null ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy_slug,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return array();
		}

		if ( null !== $allowed_term_ids && empty( $allowed_term_ids ) ) {
			return array();
		}

		$term_counts = $term_counts ?? $this->get_batch_term_counts( $taxonomy_slug, $date_context, $active_filters, $tax_query_override, $query_context );

		$terms_with_events = array();
		foreach ( $terms as $term ) {
			if ( null !== $allowed_term_ids && ! in_array( $term->term_id, $allowed_term_ids, true ) ) {
				continue;
			}

			$event_count = $term_counts[ $term->term_id ] ?? 0;
			if ( $event_count > 0 ) {
				$terms_with_events[] = array(
					'term'        => $term,
					'event_count' => $event_count,
				);
			}
		}

		if ( empty( $terms_with_events ) ) {
			return array();
		}

		$taxonomy_obj = get_taxonomy( $taxonomy_slug );
		if ( $taxonomy_obj && $taxonomy_obj->hierarchical ) {
			return self::build_hierarchy_tree( $terms_with_events );
		}

		return array_map(
			function ( $term_count ) {
				$term      = $term_count['term'];
				$term_data = array(
					'term_id'     => $term->term_id,
					'name'        => $term->name,
					'slug'        => $term->slug,
					'event_count' => $term_count['event_count'],
					'level'       => 0,
					'children'    => array(),
				);
				return self::withTermLinks( $term, $term_data );
			},
			$terms_with_events
		);
	}

	/**
	 * Get event counts for all terms in a taxonomy.
	 *
	 * Queries matching event IDs through EventDateQueryAbilities, the same
	 * primitive used by calendar results, then tallies their terms.
	 *
	 * @param string     $taxonomy_slug     Taxonomy to count events for.
	 * @param array      $date_context      Optional date filtering context.
	 * @param array      $active_filters    Optional active taxonomy filters for cross-filtering.
	 * @param array|null $tax_query_override Optional taxonomy query override.
	 * @param array      $query_context     Search, geo, and opaque scope-token context.
	 * @return array Term ID => event count mapping.
	 */
	private function get_batch_term_counts( $taxonomy_slug, $date_context = array(), $active_filters = array(), $tax_query_override = null, $query_context = array() ) {
		$tax_filters = array_diff_key( $active_filters, array( $taxonomy_slug => true ) );
		$grouped     = $this->get_grouped_term_counts( array( $taxonomy_slug ), $date_context, $tax_filters, $tax_query_override, $query_context );
		if ( is_array( $grouped ) ) {
			return $grouped[ $taxonomy_slug ] ?? array();
		}

		foreach ( (array) $tax_query_override as $clause ) {
			$taxonomy = sanitize_key( $clause['taxonomy'] ?? '' );
			$terms    = array_map( 'absint', (array) ( $clause['terms'] ?? array() ) );
			if ( $taxonomy && $terms ) {
				$tax_filters[ $taxonomy ] = $terms;
			}
		}

		$query_input = array(
			'scope'       => ! empty( $date_context['past'] ) && '1' === $date_context['past'] ? 'past' : 'upcoming',
			'date_start'  => $date_context['date_start'] ?? '',
			'date_end'    => $date_context['date_end'] ?? '',
			'time_start'  => $date_context['time_start'] ?? '',
			'time_end'    => $date_context['time_end'] ?? '',
			'tax_filters' => $tax_filters,
			'search'      => $query_context['event_search'] ?? '',
			'geo'         => $query_context['geo'] ?? array(),
			'scope_token' => $query_context['scope_token'] ?? '',
			'fields'      => 'ids',
			'per_page'    => -1,
			'status'      => EventVisibility::readable_status_arg(),
		);

		$result   = ( new EventDateQueryAbilities() )->executeQueryEvents( $query_input );
		$post_ids = array_map( 'absint', $result['posts'] );
		$counts   = array();
		if ( empty( $post_ids ) ) {
			return $counts;
		}

		if ( ! $this->grouped_term_counts_failed && ! $this->has_unsupported_term_customization( array( $taxonomy_slug ) ) ) {
			$direct = $this->count_assignments_for_ids( $post_ids, $taxonomy_slug );
			if ( is_array( $direct ) ) {
				return $direct;
			}
		}

		return $this->count_object_terms_for_ids( $post_ids, $taxonomy_slug );
	}

	/**
	 * Tally direct term assignments for matched IDs without loading term objects.
	 *
	 * Used when the matched ID set comes from a query the grouped SQL cannot
	 * express (geo, search, scope token) but no term-query customization is
	 * registered, so assignment rows equal what wp_get_object_terms() returns.
	 * Memory stays bounded by the number of distinct terms, not assignments.
	 *
	 * @param int[]  $post_ids      Matched event IDs.
	 * @param string $taxonomy_slug Taxonomy to count.
	 * @return array<int,int>|false Term ID => event count, or false on SQL failure.
	 */
	private function count_assignments_for_ids( array $post_ids, string $taxonomy_slug ) {
		global $wpdb;

		if ( true !== $wpdb->is_mysql ) {
			return false;
		}

		$counts = array();
		foreach ( array_chunk( $post_ids, self::$fallback_chunk_size ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$wpdb->flush();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded aggregate; callers cache the resulting inventory.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder list built above.
					"SELECT tt.term_id, COUNT(*) AS assignment_count FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s AND tr.object_id IN ({$placeholders}) GROUP BY tt.term_id",
					array_merge( array( $taxonomy_slug ), $chunk )
				)
			);
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				return false;
			}
			foreach ( $rows as $row ) {
				$term_id            = (int) $row->term_id;
				$counts[ $term_id ] = ( $counts[ $term_id ] ?? 0 ) + (int) $row->assignment_count;
			}
		}

		return $counts;
	}

	/**
	 * Tally terms through wp_get_object_terms() so term customizations apply.
	 *
	 * Chunked so each term query stays bounded; the full assignment set is
	 * never materialized in one call.
	 *
	 * @param int[]  $post_ids      Matched event IDs.
	 * @param string $taxonomy_slug Taxonomy to count.
	 * @return array<int,int> Term ID => event count; empty when any chunk fails.
	 */
	private function count_object_terms_for_ids( array $post_ids, string $taxonomy_slug ): array {
		$counts = array();
		for ( $offset = 0, $total = count( $post_ids ); $offset < $total; $offset += self::$fallback_chunk_size ) {
			$terms = wp_get_object_terms(
				array_slice( $post_ids, $offset, self::$fallback_chunk_size ),
				$taxonomy_slug,
				array(
					'fields'                 => 'all_with_object_id',
					'update_term_meta_cache' => false,
				)
			);
			if ( is_wp_error( $terms ) ) {
				// Do not expose partial counts if any chunk fails.
				return array();
			}
			foreach ( $terms as $term ) {
				$term_id            = (int) $term->term_id;
				$counts[ $term_id ] = ( $counts[ $term_id ] ?? 0 ) + 1;
			}
			unset( $term, $terms );
		}

		return $counts;
	}

	/**
	 * Return request-safe grouped assignment counts, or false for fallback.
	 *
	 * @param string[]   $taxonomy_slugs    Taxonomies whose direct assignments are counted.
	 * @param array      $date_context      Date filtering context.
	 * @param array      $tax_filters       Canonical cross-filter constraints.
	 * @param array|null $tax_query_override Archive taxonomy constraint.
	 * @param array      $query_context     Search, geo, and scope-token context.
	 * @return array<string,array<int,int>>|false
	 */
	private function get_grouped_term_counts( array $taxonomy_slugs, array $date_context, array $tax_filters, $tax_query_override, array $query_context ) {
		global $wpdb;

		if ( ! $this->can_use_grouped_term_counts( $taxonomy_slugs, $query_context ) ) {
			return false;
		}

		foreach ( (array) $tax_query_override as $clause ) {
			$taxonomy = sanitize_key( $clause['taxonomy'] ?? '' );
			$terms    = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $clause['terms'] ?? array() ) ) ) ) );
			if ( $taxonomy && $terms ) {
				$tax_filters[ $taxonomy ] = $terms;
			}
		}

		$taxonomy_slugs = array_values( array_unique( array_map( 'sanitize_key', $taxonomy_slugs ) ) );
		sort( $taxonomy_slugs, SORT_STRING );
		ksort( $tax_filters, SORT_STRING );
		foreach ( $tax_filters as &$term_ids ) {
			$term_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $term_ids ) ) ) );
			sort( $term_ids, SORT_NUMERIC );
		}
		unset( $term_ids );

		$query_input = array(
			'scope'       => ! empty( $date_context['past'] ) && '1' === $date_context['past'] ? 'past' : 'upcoming',
			'date_start'  => $date_context['date_start'] ?? '',
			'date_end'    => $date_context['date_end'] ?? '',
			'time_start'  => $date_context['time_start'] ?? '',
			'time_end'    => $date_context['time_end'] ?? '',
			'tax_filters' => $tax_filters,
			'status'      => EventVisibility::readable_status_arg(),
		);
		$is_past     = 'past' === $query_input['scope'];
		$generation  = $is_past ? CalendarCache::get_past_generation() : CalendarCache::get_generation();
		$cache_key   = ( $is_past ? CalendarCache::PAST_PREFIX : CalendarCache::PREFIX ) . 'filter_inventory_' . md5(
			(string) wp_json_encode(
				array(
					'taxonomies'      => $taxonomy_slugs,
					'query'           => $query_input,
					'past_bucket'     => $is_past ? CalendarCache::past_time_bucket() : '',
					'next_transition' => ! $is_past && empty( $query_input['date_start'] ) && empty( $query_input['date_end'] )
						? CalendarCache::next_upcoming_transition() : '',
				)
			)
		);
		$sql         = ( new EventDateQueryAbilities() )->buildMatchingTermCountSql( $query_input, $taxonomy_slugs );
		if ( '' === $sql ) {
			return false;
		}
		$cached = CalendarCache::get( $cache_key, $generation );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$wpdb->flush();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared bounded grouped aggregate cached below.
		$rows      = $wpdb->get_results( $sql );
		$new_error = (string) $wpdb->last_error;
		if ( ! is_array( $rows ) || '' !== $new_error ) {
			$this->grouped_term_counts_failed = true;
			return false;
		}

		$counts = array();
		foreach ( $rows as $row ) {
			$taxonomy = sanitize_key( (string) $row->taxonomy );
			if ( ! in_array( $taxonomy, $taxonomy_slugs, true ) ) {
				continue;
			}
			$counts[ $taxonomy ][ (int) $row->term_id ] = (int) $row->event_count;
		}

		$ttl = 'upcoming' === $query_input['scope'] && empty( $query_input['date_start'] ) && empty( $query_input['date_end'] )
			? CalendarCache::ttl_for_upcoming_transition( CalendarCache::TTL_COUNTS )
			: CalendarCache::TTL_COUNTS;
		CalendarCache::set( $cache_key, $counts, $ttl, $generation );

		return $counts;
	}

	/** Determine whether direct grouped rows preserve the canonical term path. */
	private function can_use_grouped_term_counts( array $taxonomy_slugs, array $query_context ): bool {
		if (
			$this->grouped_term_counts_failed
			|| ! empty( $query_context['scope_token'] )
			|| ! empty( $query_context['event_search'] )
			|| ! empty( $query_context['geo'] )
		) {
			return false;
		}

		return ! $this->has_unsupported_term_customization( $taxonomy_slugs );
	}

	/**
	 * Detect term callbacks bypassed by direct assignment rows.
	 *
	 * WordPress's post-format callbacks are identity callbacks for every other
	 * taxonomy and therefore do not exclude the normal production path.
	 */
	private function has_unsupported_term_customization( array $taxonomy_slugs ): bool {
		global $wp_filter;

		$hooks = array(
			'wp_get_object_terms_args',
			'get_object_terms',
			'wp_get_object_terms',
			'get_terms_defaults',
			'get_terms_args',
			'pre_get_terms',
			'list_terms_exclusions',
			'get_terms_fields',
			'terms_clauses',
			'terms_pre_query',
			'get_terms_orderby',
			'get_terms',
			'get_term',
			'parse_term_query',
		);
		foreach ( $taxonomy_slugs as $taxonomy ) {
			$hooks[] = 'get_' . sanitize_key( $taxonomy );
			$object  = get_taxonomy( $taxonomy );
			if ( $object && ! empty( $object->args ) ) {
				return true;
			}
		}

		$core_callbacks = array(
			'wp_get_object_terms' => '_post_format_wp_get_object_terms',
			'get_terms'           => '_post_format_get_terms',
		);
		foreach ( array_unique( $hooks ) as $hook ) {
			if ( empty( $wp_filter[ $hook ]->callbacks ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$allowed = ! in_array( 'post_format', $taxonomy_slugs, true )
						&& ( $core_callbacks[ $hook ] ?? null ) === $callback['function'];
					if ( ! $allowed ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Build a nested hierarchy tree from a flat array of terms.
	 *
	 * @param array $terms     Flat array of term/count pairs.
	 * @param int   $parent_id Parent term ID for current level.
	 * @param int   $level     Current nesting level.
	 * @return array Nested tree structure.
	 */
	private static function build_hierarchy_tree( $terms, $parent_id = 0, $level = 0 ) {
		$tree = array();

		$term_ids = array_map(
			function ( $term_count ) {
				return $term_count['term']->term_id;
			},
			$terms
		);

		foreach ( $terms as $term_count ) {
			$term             = $term_count['term'];
			$effective_parent = $term->parent;
			while ( 0 !== $effective_parent && ! in_array( $effective_parent, $term_ids, true ) ) {
				$parent_term      = get_term( $effective_parent );
				$effective_parent = $parent_term && ! is_wp_error( $parent_term ) ? $parent_term->parent : 0;
			}
			if ( $effective_parent == $parent_id ) {
				$term_data = array(
					'term_id'     => $term->term_id,
					'name'        => $term->name,
					'slug'        => $term->slug,
					'event_count' => $term_count['event_count'],
					'level'       => $level,
					'children'    => array(),
				);

				$term_data = self::withTermLinks( $term, $term_data );

				$children = self::build_hierarchy_tree( $terms, $term->term_id, $level + 1 );
				if ( ! empty( $children ) ) {
					$term_data['children'] = $children;
				}

				$tree[] = $term_data;
			}
		}

		return $tree;
	}

	private static function withTermLinks( \WP_Term $term, array $term_data ): array {
		if ( 'venue' === $term->taxonomy || EventPerformers::isTaxonomy( $term->taxonomy ) ) {
			$term_data['instagram'] = \DataMachineEvents\Core\InstagramHandle::read( (int) $term->term_id, $term->taxonomy );
			$term_data['links']     = (object) TermLinks::readForTerm( (int) $term->term_id, $term->taxonomy );
		}
		return $term_data;
	}

	/**
	 * Flatten a nested term hierarchy into a flat array, preserving level information.
	 *
	 * @param array $terms_hierarchy Nested term structure.
	 * @return array Flattened term array maintaining level information.
	 */
	public static function flatten_hierarchy( $terms_hierarchy ) {
		$flattened = array();

		foreach ( $terms_hierarchy as $term ) {
			$flattened[] = $term;

			if ( ! empty( $term['children'] ) ) {
				$flattened = array_merge( $flattened, self::flatten_hierarchy( $term['children'] ) );
			}
		}

		return $flattened;
	}
}
