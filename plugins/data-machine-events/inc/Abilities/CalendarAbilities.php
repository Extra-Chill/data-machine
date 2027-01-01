<?php
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
/**
 * Calendar Abilities
 *
 * Provides calendar data and HTML rendering via WordPress Abilities API.
 * Single source of truth for calendar page data used by render.php and CLI/MCP consumers.
 *
 * @package DataMachineEvents\Abilities
 */

namespace DataMachineEvents\Abilities;

use DateTime;
use DataMachineEvents\Blocks\Calendar\Query\ScopeResolver;
use DataMachineEvents\Blocks\Calendar\Data\EventHydrator;
use DataMachineEvents\Blocks\Calendar\Grouping\DateGrouper;
use DataMachineEvents\Blocks\Calendar\Grouping\LateNightCutoff;
use DataMachineEvents\Blocks\Calendar\Grouping\MultiDayResolver;
use DataMachineEvents\Blocks\Calendar\Query\UpcomingFilter;
use DataMachineEvents\Blocks\Calendar\Display\EventRenderer;
use DataMachineEvents\Blocks\Calendar\Pagination\Renderer as PaginationRenderer;
use DataMachineEvents\Blocks\Calendar\Pagination\PageBoundary;
use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
use DataMachineEvents\Blocks\Calendar\Template_Loader;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventSearchTerms;
use DataMachineEvents\Core\EventVisibility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CalendarAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			$this->registerAbility();
			self::$registered = true;
		}
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'data-machine-events/get-calendar-page',
				array(
					'label'               => __( 'Get Calendar Page', 'data-machine-events' ),
					'description'         => __( 'Query paginated calendar events with optional filtering and HTML rendering', 'data-machine-events' ),
					'category'            => 'datamachine-events-events',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'paged'             => array(
								'type'        => 'integer',
								'description' => 'Page number (default: 1)',
							),
							'past'              => array(
								'type'        => 'boolean',
								'description' => 'Show past events (default: false)',
							),
							'event_search'      => array(
								'type'        => 'string',
								'description' => 'Search query string',
							),
							'date_start'        => array(
								'type'        => 'string',
								'description' => 'Start date filter (Y-m-d format)',
							),
							'date_end'          => array(
								'type'        => 'string',
								'description' => 'End date filter (Y-m-d format)',
							),
							'tax_filter'        => array(
								'type'        => 'object',
								'description' => 'Taxonomy filters [taxonomy => [term_ids]]',
							),
							'venue_tier'        => array(
								'type'        => 'string',
								'description' => 'Venue tier slug. Resolves to the venue terms carrying that tier and constrains events through the venue taxonomy filter path. Unknown values fail closed.',
							),
							'archive_taxonomy'  => array(
								'type'        => 'string',
								'description' => 'Archive constraint taxonomy slug',
							),
							'archive_term_id'   => array(
								'type'        => 'integer',
								'description' => 'Archive constraint term ID',
							),
							'include_html'      => array(
								'type'        => 'boolean',
								'description' => 'Return rendered HTML (default: true)',
							),
							'rank_exact_search' => array(
								'type'        => 'boolean',
								'description' => 'Rank exact artist/venue hits first in the data-only event list (default: true).',
							),
							'include_gaps'      => array(
								'type'        => 'boolean',
								'description' => 'Include time-gap separators (default: true)',
							),
							'scope'             => array(
								'type'        => 'string',
								'description' => 'Time scope: today, tonight, this-weekend, this-week (intersects date_start/date_end and month when set)',
							),
							'month'             => array(
								'type'        => 'string',
								'description' => 'Visible month for month-grid display (YYYY-MM). When set, the ability scopes events to the full month regardless of past/upcoming, and pagination is collapsed to one page.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'paged_date_groups' => array(
								'type'        => 'array',
								'description' => 'Date-grouped event data',
							),
							'ranked_events'     => array(
								'type'        => 'array',
								'description' => 'Flat event list in ranked order for an exact-term search; absent in chronological mode.',
							),
							'matched_terms'     => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'taxonomy' => array( 'type' => 'string' ),
										'term_id'  => array( 'type' => 'integer' ),
										'name'     => array( 'type' => 'string' ),
										'slug'     => array( 'type' => 'string' ),
									),
								),
							),
							'gaps_detected'     => array(
								'type'        => 'object',
								'description' => 'Time gaps between dates [date_key => gap_days]',
							),
							'current_page'      => array( 'type' => 'integer' ),
							'max_pages'         => array( 'type' => 'integer' ),
							'total_event_count' => array( 'type' => 'integer' ),
							'event_count'       => array( 'type' => 'integer' ),
							'date_boundaries'   => array(
								'type'       => 'object',
								'properties' => array(
									'start_date' => array( 'type' => 'string' ),
									'end_date'   => array( 'type' => 'string' ),
								),
							),
							'event_counts'      => array(
								'type'       => 'object',
								'properties' => array(
									'past'   => array( 'type' => 'integer' ),
									'future' => array( 'type' => 'integer' ),
								),
							),
							'fallback'          => array(
								'type'        => 'boolean',
								'description' => 'True when a zero-result search was answered by the data_machine_events_search_corrected_query or data_machine_events_search_fallback_term_ids filter.',
							),
							'corrected_query'   => array(
								'type'        => 'string',
								'description' => 'Host-corrected search string whose full search answered a zero-result search (empty otherwise).',
							),
							'search_notice'     => array(
								'type'        => 'string',
								'description' => 'Plain-text notice shown above fallback results (empty unless fallback).',
							),
							'search_prelude'    => array(
								'type'        => 'string',
								'description' => 'Sanitized HTML from the data_machine_events_search_prelude filter (empty without a search).',
							),
							'html'              => array(
								'type'       => 'object',
								'properties' => array(
									'events'     => array( 'type' => 'string' ),
									'pagination' => array( 'type' => 'string' ),
									'counter'    => array( 'type' => 'string' ),
									'navigation' => array( 'type' => 'string' ),
								),
							),
						),
					),
					'execute_callback'    => array( $this, 'executeGetCalendarPage' ),
					'permission_callback' => '__return_true',
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/**
	 * Execute get-calendar-page ability
	 *
	 * @param array $input Input parameters
	 * @return array Calendar page data with optional HTML
	 */
	public function executeGetCalendarPage( array $input ): array {
		$current_page = max( 1, (int) ( $input['paged'] ?? 1 ) );
		$include_html = $input['include_html'] ?? true;
		$include_gaps = $input['include_gaps'] ?? true;

		$search_query    = is_scalar( $input['event_search'] ?? '' ) ? trim( (string) ( $input['event_search'] ?? '' ) ) : '';
		$user_date_start = $input['date_start'] ?? '';
		$user_date_end   = $input['date_end'] ?? '';
		$tax_filters     = is_array( $input['tax_filter'] ?? null ) ? $input['tax_filter'] : array();
		$venue_tier      = sanitize_key( (string) ( $input['venue_tier'] ?? '' ) );

		// Month-grid displays past and future dates inside one visible month.
		// Month, explicit date, and resolved scope windows are independent
		// constraints, so compose them by intersection instead of allowing one
		// input to overwrite another.
		$month_input = '';
		if ( isset( $input['month'] ) && is_string( $input['month'] ) ) {
			$month_input = self::normalize_month_input( $input['month'] );
		}
		$month_bounds = '' !== $month_input ? self::month_to_date_bounds( $month_input ) : null;

		$scope          = $input['scope'] ?? '';
		$scope_resolved = $scope ? ScopeResolver::resolve( $scope ) : null;
		$date_bounds    = ScopeResolver::intersect_date_bounds(
			array(
				array(
					'date_start' => $user_date_start,
					'date_end'   => $user_date_end,
				),
				$month_bounds,
				$scope_resolved,
			)
		);

		$user_date_start  = $date_bounds['date_start'];
		$user_date_end    = $date_bounds['date_end'];
		$scope_time_start = $scope_resolved && ( $scope_resolved['date_start'] ?? '' ) === $user_date_start
			? ( $scope_resolved['time_start'] ?? '' )
			: '';
		$scope_time_end   = $scope_resolved && ( $scope_resolved['date_end'] ?? '' ) === $user_date_end
			? ( $scope_resolved['time_end'] ?? '' )
			: '';

		// A bounded view includes completed events without becoming a past-events view.
		$user_date_range    = '' !== $user_date_start || '' !== $user_date_end;
		$past_view          = ! $user_date_range && ! empty( $input['past'] );
		$include_past_dates = $user_date_range || $past_view;

		$archive_taxonomy = sanitize_key( $input['archive_taxonomy'] ?? '' );
		$archive_term_id  = absint( $input['archive_term_id'] ?? 0 );

		$tax_query_override = null;
		if ( $archive_taxonomy && $archive_term_id ) {
			$tax_query_override = array(
				array(
					'taxonomy' => $archive_taxonomy,
					'field'    => 'term_id',
					'terms'    => $archive_term_id,
				),
			);
		}

		$base_params = array(
			'show_past'          => $past_view,
			'search_query'       => $search_query,
			'date_start'         => $user_date_start,
			'date_end'           => $user_date_end,
			'time_start'         => $scope_time_start,
			'time_end'           => $scope_time_end,
			'tax_filters'        => $tax_filters,
			'venue_tier'         => $venue_tier,
			'tax_query_override' => $tax_query_override,
			'archive_taxonomy'   => $archive_taxonomy,
			'archive_term_id'    => $archive_term_id,
			'source'             => 'ability',
			'user_date_range'    => $user_date_range,
			'geo_lat'            => $input['geo_lat'] ?? '',
			'geo_lng'            => $input['geo_lng'] ?? '',
			'geo_radius'         => $input['geo_radius'] ?? 25,
			'geo_radius_unit'    => $input['geo_radius_unit'] ?? 'mi',
			'scope_token'        => sanitize_text_field( $input['scope_token'] ?? '' ),
		);

		$search_context  = array();
		$matched_terms   = array();
		$fallback        = false;
		$corrected_query = '';
		if ( '' !== $search_query ) {
			$search_context = array(
				'scope'            => is_string( $scope ) ? $scope : '',
				'past'             => $past_view,
				'date_start'       => (string) $user_date_start,
				'date_end'         => (string) $user_date_end,
				'month'            => $month_input,
				'tax_filters'      => $tax_filters,
				'venue_tier'       => $venue_tier,
				'archive_taxonomy' => $archive_taxonomy,
				'archive_term_id'  => $archive_term_id,
				'geo'              => ( ! empty( $base_params['geo_lat'] ) && ! empty( $base_params['geo_lng'] ) )
					? array(
						'lat'    => (float) $base_params['geo_lat'],
						'lng'    => (float) $base_params['geo_lng'],
						'radius' => (float) $base_params['geo_radius'],
						'unit'   => (string) $base_params['geo_radius_unit'],
					)
					: array(),
				'scope_token'      => $base_params['scope_token'],
			);

			$exact         = self::exact_search_terms( $search_query, $search_context );
			$matched_terms = $exact['matched_terms'];
			$base_params   = self::with_exact_search_terms( $base_params, $exact['tt_ids'] );
		}

		$date_data = self::get_unique_event_dates( $base_params );

		// A host-corrected query re-runs the full search (titles, content, terms) once.
		if ( '' !== $search_query && 0 === (int) $date_data['total_events'] ) {
			/**
			 * Replace a zero-result calendar search with a corrected query.
			 *
			 * Fires once per calendar request, only when the search is
			 * non-empty and matched no events, before the term-ID fallback.
			 * Return a different non-empty string (for example a spelling
			 * correction) to re-run the full search once with it; all other
			 * filters still apply. Return an empty string, or the search
			 * unchanged, to keep the default behavior. Return values must be
			 * deterministic for a given search and context because calendar
			 * responses are cached.
			 *
			 * @param string $corrected Corrected query. Default empty (no correction).
			 * @param string $search    The search string.
			 * @param array  $context   Same active query args as data_machine_events_search_fallback_term_ids.
			 */
			$candidate = trim( (string) apply_filters( 'data_machine_events_search_corrected_query', '', $search_query, $search_context ) );

			if ( '' !== $candidate && $candidate !== $search_query ) {
				$corrected_exact                  = self::exact_search_terms( $candidate, $search_context );
				$corrected_params                 = $base_params;
				$corrected_params['search_query'] = $candidate;
				$corrected_params                 = self::with_exact_search_terms( $corrected_params, $corrected_exact['tt_ids'] );
				$corrected_data                   = self::get_unique_event_dates( $corrected_params );
				if ( $corrected_data['total_events'] > 0 ) {
					$base_params     = $corrected_params;
					$date_data       = $corrected_data;
					$matched_terms   = $corrected_exact['matched_terms'];
					$fallback        = true;
					$corrected_query = $candidate;
				}
			}
		}

		// A zero-result fallback replaces only the free-text/term search.
		if ( '' !== $search_query && 0 === (int) $date_data['total_events'] ) {
			/**
			 * Resolve a zero-result calendar search to fallback terms.
			 *
			 * Fires once per calendar request, only when the search is
			 * non-empty and matched no events. Returned term_taxonomy_ids
			 * replace the free-text match; all other filters still apply.
			 * Return values must be deterministic for a given search and
			 * context because calendar responses are cached.
			 *
			 * Hosts supply corrections; no fallback terms are provided by default.
			 *
			 * @param int[]  $tt_ids  Fallback term_taxonomy_ids (empty by default).
			 * @param string $search  The search string.
			 * @param array  $context Other active query args: scope, past, date_start,
			 *                        date_end, month, tax_filters, venue_tier,
			 *                        archive_taxonomy, archive_term_id, geo, scope_token.
			 */
			$fallback_tt_ids = (array) apply_filters( 'data_machine_events_search_fallback_term_ids', array(), $search_query, $search_context );
			$fallback_tt_ids = array_values( array_unique( array_filter( array_map( 'absint', $fallback_tt_ids ) ) ) );
			sort( $fallback_tt_ids, SORT_NUMERIC );

			if ( ! empty( $fallback_tt_ids ) ) {
				$fallback_params                             = $base_params;
				$fallback_params['search_term_taxonomy_ids'] = $fallback_tt_ids;
				unset( $fallback_params['exact_search_term_taxonomy_ids'] );
				$fallback_data = self::get_unique_event_dates( $fallback_params );
				if ( $fallback_data['total_events'] > 0 ) {
					$base_params = $fallback_params;
					$date_data   = $fallback_data;
					$fallback    = true;
				}
			}
		}

		$ranked = ! $include_html && '' === $month_input && ! $fallback
			&& ! empty( $matched_terms ) && ( $input['rank_exact_search'] ?? true );

		$unique_dates      = $date_data['dates'];
		$total_event_count = $date_data['total_events'];
		$events_per_date   = $date_data['events_per_date'];

		$query_params   = $base_params;
		$range_start    = '';
		$range_end      = '';
		$progressive    = $input['progressive'] ?? false;
		$deferred_dates = array();

		// Range the grouping step expands into. Defaults to the queried page
		// range; the progressive branch narrows it to the first day (#834).
		$grouping_range_start = '';
		$grouping_range_end   = '';

		if ( $ranked ) {
			// Date windows cannot express a page that straddles the two ranks.
			// Page unique events in SQL instead; date buckets are for display only.
			$max_pages            = max( 1, (int) ceil( $total_event_count / PageBoundary::MIN_EVENTS_FOR_PAGINATION ) );
			$current_page         = min( $current_page, $max_pages );
			$grouping_range_start = $user_date_start;
			$grouping_range_end   = $user_date_end;
			// Filled from the ranked page's date groups below.
			$date_boundaries = array(
				'start_date' => '',
				'end_date'   => '',
				'max_pages'  => $max_pages,
			);
		} elseif ( $user_date_range ) {
			// Caller passed an explicit date_start/date_end (e.g. progressive
			// day-loader requesting a single deferred day). Honor the caller's
			// range as authoritative — skip pagination boundary computation
			// and the progressive branch entirely, and scope the counter /
			// pagination metadata to the requested range. When only one of
			// date_start/date_end is provided, use the populated value for
			// both bounds so the counter still reflects a sensible window.
			$effective_lower = '' !== $user_date_start ? $user_date_start : $user_date_end;
			$effective_upper = '' !== $user_date_end ? $user_date_end : $user_date_start;

			$range_start = $effective_lower;
			$range_end   = $effective_upper;

			$grouping_range_start = $range_start;
			$grouping_range_end   = $range_end;

			$query_params['date_start'] = $user_date_start;
			$query_params['date_end']   = $user_date_end;

			// Restrict events_per_date and total_event_count to the requested
			// range so the counter ("Viewing X – Y (N of M Events)") reflects
			// what was actually asked for, not the full upcoming universe.
			$filtered_per_date = array();
			$filtered_total    = 0;
			foreach ( $events_per_date as $date_key => $count ) {
				if (
					( '' === $effective_lower || $date_key >= $effective_lower )
					&& ( '' === $effective_upper || $date_key <= $effective_upper )
				) {
					$filtered_per_date[ $date_key ] = $count;
					$filtered_total                += $count;
				}
			}
			$events_per_date   = $filtered_per_date;
			$total_event_count = $filtered_total;

			$max_pages       = 1;
			$current_page    = 1;
			$date_boundaries = array(
				'start_date' => $effective_lower,
				'end_date'   => $effective_upper,
				'max_pages'  => 1,
			);
		} else {
			$date_boundaries = PageBoundary::get_date_boundaries_for_page(
				$unique_dates,
				$current_page,
				$total_event_count,
				$events_per_date
			);

			$max_pages    = $date_boundaries['max_pages'];
			$current_page = max( 1, min( $current_page, max( 1, $max_pages ) ) );

			if ( ! empty( $date_boundaries['start_date'] ) && ! empty( $date_boundaries['end_date'] ) ) {
				$range_start = $past_view ? $date_boundaries['end_date'] : $date_boundaries['start_date'];
				$range_end   = $past_view ? $date_boundaries['start_date'] : $date_boundaries['end_date'];

				$grouping_range_start = $range_start;
				$grouping_range_end   = $range_end;

				$query_params = array_merge(
					$query_params,
					self::query_bounds_for_display_range( $range_start, $range_end, $include_past_dates )
				);
			}

			// Determine progressive rendering: only query the first day's events
			// when the page has enough events to benefit from deferred loading.
			// Gated on ! $user_date_range because a single-day request from the
			// day-loader has nothing to defer.
			$grouping_range_start = $range_start;
			$grouping_range_end   = $range_end;

			if ( $progressive && $range_start ) {
				// Get the dates within this page's range.
				$page_dates = array_filter(
					$unique_dates,
					function ( $d ) use ( $range_start, $range_end ) {
						return $d >= $range_start && $d <= $range_end;
					}
				);
				$page_dates = array_values( $page_dates );

				// Only go progressive if enough events on this page.
				$page_event_total = 0;
				foreach ( $page_dates as $d ) {
					$page_event_total += $events_per_date[ $d ] ?? 0;
				}

				if ( $page_event_total >= EventRenderer::PROGRESSIVE_THRESHOLD && count( $page_dates ) > 1 ) {
					// Query only the first day.
					$first_date     = $page_dates[0];
					$query_params   = array_merge( $query_params, self::query_bounds_for_display_range( $first_date, $first_date, $include_past_dates ) );
					$deferred_dates = array_slice( $page_dates, 1 );

					// Group over the queried range only (#834). The rows in
					// hand belong to the first day; expanding them across the
					// full page range would emit standalone continuation
					// groups for later dates that ALSO exist as deferred
					// shells — a duplicate heading, out of order. Events
					// ongoing into a deferred day re-match that day's own
					// REST fetch and land in its group then.
					$grouping_range_start = $first_date;
					$grouping_range_end   = $first_date;
				}
			}
		}

		$ability_input             = self::build_event_query_input( $query_params );
		$ability_input['per_page'] = 500; // Safety cap — prevents loading 17K+ posts when date boundaries are empty.
		if ( $ranked ) {
			$ability_input['rank_exact_search'] = true;
			$ability_input['per_page']          = PageBoundary::MIN_EVENTS_FOR_PAGINATION;
			$ability_input['page']              = $current_page;
		}

		$event_date_query = new \DataMachineEvents\Abilities\EventDateQueryAbilities();
		$query_result     = $event_date_query->executeQueryEvents( $ability_input );

		$event_counts = self::compute_event_counts_via_ability();

		// Build paged_events from ability result posts (replaces DateGrouper::build_paged_events
		// which requires a WP_Query object — we have raw WP_Post objects from the ability).
		$paged_events      = self::build_paged_events_from_posts( $query_result['posts'] );
		$paged_date_groups = DateGrouper::group_events_by_date(
			$paged_events,
			$past_view,
			$grouping_range_start,
			$grouping_range_end,
			$include_past_dates
		);

		$gaps_detected = array();
		if ( $include_gaps && ! empty( $paged_date_groups ) ) {
			$gaps_detected = DateGrouper::detect_time_gaps( $paged_date_groups );
		}

		if ( $ranked ) {
			$date_boundaries = array(
				'start_date' => array_key_first( $paged_date_groups ) ?? '',
				'end_date'   => array_key_last( $paged_date_groups ) ?? '',
			);
		}

		$search_notice  = '';
		$search_prelude = '';
		if ( '' !== $search_query ) {
			$search_context['total']           = (int) $total_event_count;
			$search_context['fallback']        = $fallback;
			$search_context['corrected_query'] = $corrected_query;

			if ( $fallback ) {
				/**
				 * Filter the plain-text notice shown above fallback search results.
				 *
				 * @param string $notice  Notice text. Escaped on output.
				 * @param string $search  The search string.
				 * @param array  $context Search context, including total and fallback.
				 */
				$search_notice = (string) apply_filters(
					'data_machine_events_search_fallback_notice',
					__( 'No exact matches, showing close results.', 'data-machine-events' ),
					$search_query,
					$search_context
				);
			}

			/**
			 * Filter HTML rendered with every non-empty calendar search.
			 *
			 * Output appears above the results, or inside the empty state
			 * when nothing matched, and is sanitized with wp_kses_post().
			 *
			 * @param string $html    Prelude HTML. Default empty.
			 * @param string $search  The search string.
			 * @param array  $context Search context plus total (int) and fallback (bool).
			 */
			$search_prelude = wp_kses_post( (string) apply_filters( 'data_machine_events_search_prelude', '', $search_query, $search_context ) );
		}

		$result = array(
			'paged_date_groups' => $this->serializeDateGroups( $paged_date_groups ),
			// #318: raw (un-serialized) date groups exposed for in-process
			// consumers that need WP_Post handles — notably the server-side
			// month-grid template (MonthGridBuilder) which derives permalinks
			// and titles from the post objects. This field is intentionally
			// NOT part of the REST response (the data-only envelope flattens
			// to post IDs and the HTML envelope renders to strings) — REST
			// callers see `paged_date_groups` only.
			'raw_date_groups'   => $paged_date_groups,
			'gaps_detected'     => $gaps_detected,
			'current_page'      => $current_page,
			'max_pages'         => $max_pages,
			'total_event_count' => $total_event_count,
			'event_count'       => $query_result['post_count'],
			'date_boundaries'   => array(
				'start_date' => $date_boundaries['start_date'],
				'end_date'   => $date_boundaries['end_date'],
			),
			'event_counts'      => array(
				'past'   => $event_counts['past'],
				'future' => $event_counts['future'],
			),
			'deferred_dates'    => $deferred_dates,
			'fallback'          => $fallback,
			'corrected_query'   => $corrected_query,
			'search_notice'     => $search_notice,
			'search_prelude'    => $search_prelude,
			'matched_terms'     => $matched_terms,
		);

		if ( $ranked ) {
			$result['ranked_events'] = array_map( array( $this, 'serializeEvent' ), $paged_events );
		}

		if ( $include_html ) {
			Template_Loader::init();
			$result['html'] = $this->renderHtml(
				$paged_date_groups,
				$gaps_detected,
				$include_gaps,
				$current_page,
				$max_pages,
				$past_view,
				$date_boundaries,
				$query_result['post_count'],
				$total_event_count,
				$event_counts,
				$deferred_dates,
				$events_per_date,
				$search_notice,
				$search_prelude
			);
		}

		wp_reset_postdata();

		return $result;
	}

	/**
	 * Build paged events array from raw WP_Post objects.
	 *
	 * Mirrors DateGrouper::build_paged_events() but operates on a plain
	 * array of WP_Post objects instead of requiring a WP_Query instance.
	 *
	 * @param array $posts Array of WP_Post objects.
	 * @return array Array of event items with post, datetime, and event_data.
	 */
	private static function build_paged_events_from_posts( array $posts ): array {
		$paged_events = array();

		foreach ( $posts as $event_post ) {
			$event_data = EventHydrator::parse_event_data( $event_post );

			if ( $event_data ) {
				$start_time     = $event_data['startTime'] ?? '00:00:00';
				$event_tz       = DateGrouper::get_event_timezone( $event_data );
				$event_datetime = new DateTime(
					$event_data['startDate'] . ' ' . $start_time,
					$event_tz
				);

				$paged_events[] = array(
					'post'       => $event_post,
					'datetime'   => $event_datetime,
					'event_data' => $event_data,
				);
			}
		}

		return $paged_events;
	}

	/**
	 * Compute past/future event counts via the query-events ability (cached).
	 *
	 * @return array ['past' => int, 'future' => int]
	 */
	private static function compute_event_counts_via_ability(): array {
		$cache_key = 'data-machine_cal_counts';
		$cached    = CalendarCache::get( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		$ability = new \DataMachineEvents\Abilities\EventDateQueryAbilities();

		$future = $ability->executeQueryEvents( array(
			'scope'  => 'upcoming',
			'fields' => 'count',
			'status' => EventVisibility::readable_status_arg(),
		) );
		$past   = $ability->executeQueryEvents( array(
			'scope'  => 'past',
			'fields' => 'count',
			'status' => EventVisibility::readable_status_arg(),
		) );

		$result = array(
			'past'   => $past['total'],
			'future' => $future['total'],
		);

		CalendarCache::set( $cache_key, $result, 10 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Serialize date groups for JSON output
	 *
	 * @param array $paged_date_groups Date-grouped events
	 * @return array Serialized date groups
	 */
	private function serializeDateGroups( array $paged_date_groups ): array {
		$serialized = array();

		foreach ( $paged_date_groups as $date_key => $date_group ) {
			$serialized[] = array(
				'date'   => $date_key,
				'events' => array_values( array_map( array( $this, 'serializeEvent' ), $date_group['events'] ) ),
			);
		}

		return $serialized;
	}

	/**
	 * Serialize a calendar event or one of its date occurrences.
	 *
	 * @param array $event_item Hydrated event with optional display context.
	 * @return array Serialized event.
	 */
	private function serializeEvent( array $event_item ): array {
		return array(
			'post_id'         => $event_item['post']->ID,
			'title'           => $event_item['post']->post_title,
			'event_data'      => $event_item['event_data'],
			'display_context' => $event_item['display_context'] ?? array(),
		);
	}

	/**
	 * Render HTML for calendar components
	 *
	 * @param array $paged_date_groups Date-grouped events
	 * @param array $gaps_detected Time gaps
	 * @param bool  $include_gaps Whether to include gap separators
	 * @param int   $current_page Current page number
	 * @param int   $max_pages Maximum pages
	 * @param bool  $show_past Whether showing past events
	 * @param array $date_boundaries Date boundary data
	 * @param int   $event_count Events on this page
	 * @param int   $total_event_count Total events across all pages
	 * @param array $event_counts Past/future counts
	 * @param array $deferred_dates Dates to render as deferred shells
	 * @param array  $events_per_date Event counts per date for deferred shells
	 * @param string $search_notice   Plain-text fallback notice (empty when none)
	 * @param string $search_prelude  Sanitized search prelude HTML (empty when none)
	 * @return array HTML strings for each component
	 */
	private function renderHtml(
		array $paged_date_groups,
		array $gaps_detected,
		bool $include_gaps,
		int $current_page,
		int $max_pages,
		bool $show_past,
		array $date_boundaries,
		int $event_count,
		int $total_event_count,
		array $event_counts,
		array $deferred_dates = array(),
		array $events_per_date = array(),
		string $search_notice = '',
		string $search_prelude = ''
	): array {
		$events_html = EventRenderer::render_date_groups(
			$paged_date_groups,
			$gaps_detected,
			$include_gaps,
			$deferred_dates,
			$events_per_date,
			$search_notice,
			$search_prelude
		);

		$pagination_html = PaginationRenderer::render_pagination( $current_page, $max_pages, $show_past );

		ob_start();
		Template_Loader::include_template(
			'results-counter',
			array(
				'page_start_date' => $date_boundaries['start_date'],
				'page_end_date'   => $date_boundaries['end_date'],
				'event_count'     => $event_count,
				'total_events'    => $total_event_count,
			)
		);
		$counter_html = ob_get_clean();

		ob_start();
		Template_Loader::include_template(
			'navigation',
			array(
				'show_past'           => $show_past,
				'past_events_count'   => $event_counts['past'],
				'future_events_count' => $event_counts['future'],
			)
		);
		$navigation_html = ob_get_clean();

		return array(
			'events'     => $events_html,
			'pagination' => $pagination_html,
			'counter'    => $counter_html,
			'navigation' => $navigation_html,
		);
	}

	/**
	 * Get unique event dates for pagination calculations (cached).
	 *
	 * Multi-day events are expanded to count on each spanned date.
	 *
	 * @param array $params Query parameters.
	 * @return array {
	 *     @type array $dates           Ordered array of unique date strings (Y-m-d).
	 *     @type int   $total_events    Total number of matching events.
	 *     @type array $events_per_date Event counts keyed by date.
	 * }
	 */
	private static function get_unique_event_dates( array $params ): array {
		$cache_key = CalendarCache::generate_key( $params, 'dates' );
		$cached    = CalendarCache::get( $cache_key );

		if ( false !== $cached ) {
			return $cached;
		}

		$result = self::compute_unique_event_dates( $params );

		$ttl = empty( $params['show_past'] ) && empty( $params['user_date_range'] )
			? CalendarCache::ttl_for_upcoming_transition( CalendarCache::TTL_DATES )
			: CalendarCache::TTL_DATES;
		CalendarCache::set( $cache_key, $result, $ttl );

		return $result;
	}

	/**
	 * Compute unique event dates (uncached).
	 *
	 * Aggregates at the DB layer via GROUP BY DATE() to collapse tens of
	 * thousands of event rows down to a few hundred unique (start_date,
	 * end_date) buckets. This eliminates the historical "unbounded query"
	 * scan where every event row was transferred to PHP just to be bucketed.
	 *
	 * Multi-day events are expanded to count on each spanned date in PHP
	 * using the aggregated count per bucket.
	 *
	 * @param array $params Query parameters.
	 * @return array Event dates data.
	 */
	private static function compute_unique_event_dates( array $params ): array {
		global $wpdb;

		$past_view          = ! empty( $params['show_past'] );
		$include_past_dates = $past_view || ! empty( $params['user_date_range'] );
		$current_date       = current_time( 'Y-m-d' );
		$current_time       = current_time( 'mysql' );
		$ed_table           = EventDatesTable::table_name();

		$temporal_where_clauses = array();
		if ( ! empty( $params['user_date_range'] ) ) {
			if ( ! empty( $params['date_start'] ) ) {
				$start_dt                 = ! empty( $params['time_start'] )
					? $params['date_start'] . ' ' . $params['time_start']
					: $params['date_start'] . ' 00:00:00';
				$temporal_where_clauses[] = UpcomingFilter::range_start_where( $start_dt );
			}

			if ( ! empty( $params['date_end'] ) ) {
				$end_dt                   = ! empty( $params['time_end'] )
					? $params['date_end'] . ' ' . $params['time_end']
					: $params['date_end'] . ' 23:59:59';
				$temporal_where_clauses[] = $wpdb->prepare( 'ed.start_datetime <= %s', $end_dt );
			}
		} elseif ( $past_view ) {
			$temporal_where_clauses[] = UpcomingFilter::past_where( $current_time );
		} else {
			$temporal_where_clauses[] = UpcomingFilter::upcoming_where( $current_time );
		}

		// SQL fragment that buckets start_datetime by display date (with
		// late-night cutoff applied). Identical semantics to
		// LateNightCutoff::display_date_from_strings() at the PHP layer.
		$start_bucket_sql = LateNightCutoff::sql_display_date_expression( 'ed.start_datetime' );

		// Search, geo, and consumer scopes are implemented canonically by the
		// event query ability. Aggregate directly on that query so arbitrary
		// WP_Query constraints remain authoritative without a derived ID query
		// and second event-date join.
		if ( self::requires_canonical_boundary_query( $params ) ) {
			$event_query = new EventDateQueryAbilities();
			$sql         = $event_query->buildMatchingEventDateAggregateSql(
				self::build_event_query_input( $params ),
				$start_bucket_sql,
				'DATE(ed.end_datetime)'
			);
			if ( '' === $sql ) {
				return self::expand_date_buckets( array(), $past_view, $include_past_dates, $current_date );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $sql );

			return self::expand_date_buckets( $rows, $past_view, $include_past_dates, $current_date );
		}

		// Fast path: no taxonomy constraint → skip posts/term joins entirely.
		// event_dates already carries post_status, so we can aggregate against
		// the single table + its status_start composite index. Statuses are
		// the ones the current user can read; CalendarCache partitions by them.
		if ( empty( $params['archive_taxonomy'] ) && ! self::has_active_tax_filter( $params['tax_filters'] ?? array() ) ) {
			$where_clauses = array_merge( array( EventVisibility::readable_status_sql( 'ed.post_status' ) ), $temporal_where_clauses );

			$where = implode( ' AND ', $where_clauses );
			$sql   = "SELECT {$start_bucket_sql} AS start_date, DATE(ed.end_datetime) AS end_date, COUNT(*) AS bucket_count
					FROM {$ed_table} ed
					WHERE {$where}
					GROUP BY {$start_bucket_sql}, DATE(ed.end_datetime)";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $sql );

			return self::expand_date_buckets( $rows, $past_view, $include_past_dates, $current_date );
		}

		return self::expand_date_buckets( array(), $past_view, $include_past_dates, $current_date );
	}

	/**
	 * Build the canonical event-query constraints shared by buckets and rows.
	 *
	 * @param array $params Calendar query parameters.
	 * @return array EventDateQueryAbilities input.
	 */
	private static function build_event_query_input( array $params ): array {
		$past_view     = ! empty( $params['show_past'] );
		$ability_input = array(
			'scope'       => ! empty( $params['user_date_range'] ) ? 'all' : ( $past_view ? 'past' : 'upcoming' ),
			'tax_filters' => is_array( $params['tax_filters'] ?? null ) ? $params['tax_filters'] : array(),
			'venue_tier'  => $params['venue_tier'] ?? '',
			'search'      => $params['search_query'] ?? '',
			'order'       => $past_view ? 'DESC' : 'ASC',
			'scope_token' => $params['scope_token'] ?? '',
			'status'      => EventVisibility::readable_status_arg(),
		);

		if ( ! empty( $params['search_term_taxonomy_ids'] ) ) {
			$ability_input['search_term_taxonomy_ids'] = $params['search_term_taxonomy_ids'];
		} elseif ( ! empty( $params['exact_search_term_taxonomy_ids'] ) ) {
			$ability_input['exact_search_term_taxonomy_ids'] = $params['exact_search_term_taxonomy_ids'];
		}

		if ( ! empty( $params['date_start'] ) || ! empty( $params['date_end'] ) ) {
			$ability_input['date_start'] = $params['date_start'] ?? '';
			$ability_input['date_end']   = $params['date_end'] ?? '';
			$ability_input['time_start'] = $params['time_start'] ?? '';
			$ability_input['time_end']   = $params['time_end'] ?? '';
			if ( isset( $params['calendar_floating_dates'] ) ) {
				$ability_input['calendar_floating_dates'] = $params['calendar_floating_dates'];
			}
		}

		if ( ! empty( $params['archive_taxonomy'] ) && ! empty( $params['archive_term_id'] ) ) {
			$ability_input['tax_filters'][ $params['archive_taxonomy'] ] = array( (int) $params['archive_term_id'] );
		}

		$tax_query_override = apply_filters(
			'data_machine_events_calendar_base_query',
			null,
			array(
				'archive_taxonomy' => $params['archive_taxonomy'] ?? '',
				'archive_term_id'  => $params['archive_term_id'] ?? 0,
				'source'           => 'ability',
			)
		);
		if ( $tax_query_override ) {
			foreach ( $tax_query_override as $clause ) {
				if ( isset( $clause['taxonomy'] ) && isset( $clause['terms'] ) ) {
					$ability_input['tax_filters'][ $clause['taxonomy'] ] = (array) $clause['terms'];
				}
			}
		}

		// A venue archive already identifies one point, so proximity cannot
		// narrow it and should not trigger the haversine venue lookup.
		$skip_geo = ! empty( $params['archive_taxonomy'] )
			&& 'venue' === $params['archive_taxonomy']
			&& ! empty( $params['archive_term_id'] );

		if ( ! $skip_geo && ! empty( $params['geo_lat'] ) && ! empty( $params['geo_lng'] ) ) {
			$ability_input['geo'] = array(
				'lat'    => (float) $params['geo_lat'],
				'lng'    => (float) $params['geo_lng'],
				'radius' => (float) ( $params['geo_radius'] ?? 25 ),
				'unit'   => $params['geo_radius_unit'] ?? 'mi',
			);
		}

		return $ability_input;
	}

	/**
	 * Resolve exact artist/venue name matches for a search string.
	 *
	 * @param string $search  Search string.
	 * @param array  $context Active calendar constraints.
	 * @return array{tt_ids: int[], matched_terms: array<int, array<string, mixed>>}
	 */
	private static function exact_search_terms( string $search, array $context ): array {
		$exact_terms   = EventSearchTerms::exactTerms( $search, $context );
		$matched_terms = array();
		foreach ( $exact_terms as $term ) {
			$matched_terms[] = array(
				'taxonomy' => $term->taxonomy,
				'term_id'  => (int) $term->term_id,
				'name'     => $term->name,
				'slug'     => $term->slug,
			);
		}

		return array(
			'tt_ids'        => array_keys( $exact_terms ),
			'matched_terms' => $matched_terms,
		);
	}

	/**
	 * Apply (or clear) exact search term IDs on calendar query params.
	 *
	 * @param array $params Calendar query parameters.
	 * @param int[] $tt_ids Exact term_taxonomy_ids.
	 * @return array
	 */
	private static function with_exact_search_terms( array $params, array $tt_ids ): array {
		unset( $params['exact_search_term_taxonomy_ids'] );
		if ( ! empty( $tt_ids ) ) {
			$params['exact_search_term_taxonomy_ids'] = $tt_ids;
		}

		return $params;
	}

	/**
	 * Determine whether boundary buckets need canonical query selection.
	 *
	 * @param array $params Calendar query parameters.
	 * @return bool
	 */
	private static function requires_canonical_boundary_query( array $params ): bool {
		if (
			'' !== ( $params['search_query'] ?? '' )
			|| ! empty( $params['scope_token'] )
			|| ! empty( $params['archive_taxonomy'] )
			|| ! empty( $params['venue_tier'] )
			|| self::has_active_tax_filter( $params['tax_filters'] ?? array() )
		) {
			return true;
		}

		$skip_geo = ! empty( $params['archive_taxonomy'] )
			&& 'venue' === $params['archive_taxonomy']
			&& ! empty( $params['archive_term_id'] );

		$has_geo = ! $skip_geo && ! empty( $params['geo_lat'] ) && ! empty( $params['geo_lng'] );

		return $has_geo || false !== has_filter( 'data_machine_events_calendar_query_args' );
	}

	/**
	 * Determine whether any tax filter entry carries real term constraints.
	 *
	 * @param array $tax_filters Taxonomy filter map [slug => term_ids[]].
	 * @return bool True when at least one filter has terms.
	 */
	private static function has_active_tax_filter( array $tax_filters ): bool {
		foreach ( $tax_filters as $term_ids ) {
			if ( ! empty( $term_ids ) && is_array( $term_ids ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Expand aggregated date buckets into a per-date event count map.
	 *
	 * Each bucket row represents COUNT(*) events sharing the same
	 * (start_date, end_date) pair. Multi-day events contribute to every
	 * spanned date after their start.
	 *
	 * @param array  $rows               Rows with start_date, end_date, bucket_count.
	 * @param bool   $sort_descending    Whether to sort result descending.
	 * @param bool   $include_past_dates Whether an explicit or past scope retains dates before today.
	 * @param string $current_date      Today (Y-m-d) for past-date filtering.
	 * @return array { dates, total_events, events_per_date }
	 */
	private static function expand_date_buckets( array $rows, bool $sort_descending, bool $include_past_dates, string $current_date ): array {
		$total_events    = 0;
		$events_per_date = array();

		foreach ( $rows as $row ) {
			$count = (int) $row->bucket_count;
			if ( $count <= 0 ) {
				continue;
			}
			$total_events += $count;

			if ( $include_past_dates || $row->start_date >= $current_date ) {
				$events_per_date[ $row->start_date ] = ( $events_per_date[ $row->start_date ] ?? 0 ) + $count;
			}

			// Multi-day: each spanned date after the start also gets +$count.
			// The span policy is the resolver's (#199): continuous within the
			// window, weekly occurrences for long same-weekday spans, and a
			// bounded leading window otherwise — mirroring DateGrouper so
			// pagination boundaries and deferred-shell counts never fabricate
			// dates the calendar will not render.
			if ( $row->end_date && $row->end_date > $row->start_date ) {
				$spanned_dates = MultiDayResolver::get_display_dates( $row->start_date, $row->end_date, wp_timezone() );

				// Index 0 is the start bucket, already counted above.
				$continuation_dates = array_slice( $spanned_dates, 1 );

				foreach ( $continuation_dates as $date ) {
					if ( ! $include_past_dates && $date < $current_date ) {
						continue;
					}

					$events_per_date[ $date ] = ( $events_per_date[ $date ] ?? 0 ) + $count;
				}
			}
		}

		if ( $sort_descending ) {
			krsort( $events_per_date );
		} else {
			ksort( $events_per_date );
		}

		return array(
			'dates'           => array_keys( $events_per_date ),
			'total_events'    => $total_events,
			'events_per_date' => $events_per_date,
		);
	}

	/** Convert display dates to raw bounds while retaining currently ongoing events. */
	private static function query_bounds_for_display_range( string $start_date, string $end_date, bool $include_past_dates ): array {
		$bounds = LateNightCutoff::query_bounds_for_display_range( $start_date, $end_date );
		if ( ! $include_past_dates && current_time( 'Y-m-d' ) === $start_date ) {
			$now                  = current_datetime();
			$bounds['date_start'] = $now->format( 'Y-m-d' );
			$bounds['time_start'] = $now->format( 'H:i:s' );
		}

		// Always set the key so a narrower range (the progressive first day)
		// replaces any wider window merged in earlier.
		$bounds['calendar_floating_dates'] = null;
		if ( $bounds['date_end'] !== $end_date || '00:00:00' !== $bounds['time_start'] ) {
			$bounds['calendar_floating_dates'] = array(
				'start' => $start_date,
				'end'   => $end_date,
			);
		}

		return $bounds;
	}

	/**
	 * Normalize a `month` ability input to a strict `YYYY-MM` string, or
	 * return `''` when the input is malformed. Mirrors the sanitizer in
	 * {@see \DataMachineEvents\Blocks\Calendar\Query\CalendarRequest} so
	 * the ability is safe even when called directly (CLI, MCP, tests)
	 * with un-sanitized input.
	 *
	 * @param mixed $raw
	 */
	private static function normalize_month_input( $raw ): string {
		$str = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' === $str ) {
			return '';
		}
		if ( ! preg_match( '/^(\d{4})-(\d{2})$/', $str, $matches ) ) {
			return '';
		}
		$year  = (int) $matches[1];
		$month = (int) $matches[2];
		if ( $year < 1970 || $year > 2999 || $month < 1 || $month > 12 ) {
			return '';
		}
		return sprintf( '%04d-%02d', $year, $month );
	}

	/**
	 * Expand a `YYYY-MM` string into `[date_start, date_end]` covering the
	 * full month (first day → last day inclusive). Returns `null` when the
	 * month is invalid.
	 *
	 * @param string $month YYYY-MM
	 * @return array{date_start:string,date_end:string}|null
	 */
	private static function month_to_date_bounds( string $month ): ?array {
		try {
			$first = new \DateTimeImmutable( $month . '-01' );
		} catch ( \Exception $e ) {
			return null;
		}
		$last = $first->modify( 'last day of this month' );
		return array(
			'date_start' => $first->format( 'Y-m-d' ),
			'date_end'   => $last->format( 'Y-m-d' ),
		);
	}
}
