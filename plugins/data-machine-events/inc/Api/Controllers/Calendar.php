<?php
/**
 * Calendar REST API Controller
 *
 * Thin wrapper around CalendarAbilities for REST API access.
 * All business logic delegated to CalendarAbilities.
 *
 * Wraps the response in a top-level full-response cache to mitigate
 * crawler-driven DOS on `?past=1` historical archive variants. See
 * Extra-Chill/data-machine-events#246 — Pinterestbot iterating every
 * venue/artist archive with distinct geo params produced one expensive
 * query per request because the underlying bucket cache was keyed
 * without geo params.
 *
 * Returns structured events, date grouping, pagination, counter and
 * navigation data. PHP templates are used only outside this REST path.
 *
 * @package DataMachineEvents\Api\Controllers
 */

namespace DataMachineEvents\Api\Controllers;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use DataMachineEvents\Abilities\CalendarAbilities;
use DataMachineEvents\Api\BrowserNavigationGuard;
use DataMachineEvents\Api\Serializers\CalendarOccurrence;
use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
use DataMachineEvents\Blocks\Calendar\Display\DisplayVars;
use DataMachineEvents\Blocks\Calendar\Query\CalendarRequest;
use DataMachineEvents\Blocks\Calendar\Query\EmptyStateFallback;
use DataMachineEvents\Blocks\Calendar\Taxonomy\Badges;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Utilities\EventSourceUrl;
use function DataMachineEvents\Core\data_machine_events_is_gated_ticket_url;

/**
 * Calendar API controller
 */
class Calendar {

	/**
	 * Schema version of the calendar response envelope.
	 *
	 * Bump this whenever the data-envelope SHAPE changes in a way the client
	 * renderer depends on. It is folded into the full-response cache key so a
	 * deploy that changes the shape can never serve a stale older-shape
	 * envelope to the newer client (and vice-versa) for the cache TTL window.
	 *
	 * v2 (#381): per-occurrence `display` block added to `grouping.by_date`.
	 * v3 (#465): server-rendered empty-state fragment added (removed in v7).
	 * v4 (#507): complete performer, status, and venue context added.
	 * v5 (#786): venue `tier` added to the serialized venue object.
	 * v6 (#816): `ticket.is_affiliate` added; `ticket.url` is emptied when
	 * the ticket URL is an affiliate/redirect wrapper (JS-gated ticket
	 * links — the client uses `event.id` as the gated ref instead).
	 * v7 (#3859): data is the only envelope, with structured badges and no empty-state markup.
	 * v8 (#4073): original listing attribution in `event.source`.
	 * v9 (#4190): `search` block with zero-result `fallback`, `notice`, and `prelude`.
	 * v10 (#4188): exact matched terms and ranking for the flat event list.
	 * v11 (#4307): `empty_fallback` block (scope ladder + consumer filter).
	 */
	const DATA_SCHEMA_VERSION = 11;

	/**
	 * Calendar endpoint implementation
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function calendar( WP_REST_Request $request ) {
		// Browser-direct navigations (address-bar paste, middle-click on
		// stale anchors, share-link) must never receive raw JSON. The
		// guard redirects to the canonical archive URL when possible
		// and falls back to a 404 otherwise. JS callers are passed
		// through because they identify themselves via
		// `X-Requested-With: XMLHttpRequest` and/or an Accept header
		// that prefers application/json. See issue #297.
		$guarded = BrowserNavigationGuard::guard( $request );
		if ( null !== $guarded ) {
			return $guarded;
		}

		$calendar_request = CalendarRequest::fromRestRequest( $request );
		$envelope         = $calendar_request->toAbilitiesArgs();

		$envelope['include_html']        = false;
		$envelope['progressive']         = false;
		$envelope['rank_exact_search']   = $request->get_param( 'rank_exact_search' ) ?? true;
		$envelope['data_schema_version'] = self::DATA_SCHEMA_VERSION;

		// Editors with `manage_options` always bypass the cache so they
		// see fresh data immediately after publishing / editing events.
		// Anonymous traffic (the DOS-vector path) uses the cache.
		$bypass_cache = current_user_can( 'manage_options' );

		$cache_key = CalendarCache::generate_full_response_key( $envelope );

		if ( ! $bypass_cache ) {
			$cached = CalendarCache::get_full_response( $cache_key );
			if ( false !== $cached && is_array( $cached ) ) {
				return rest_ensure_response( $cached );
			}
		}

		$abilities = new CalendarAbilities();
		$result    = $abilities->executeGetCalendarPage( $envelope );

		$response_body                   = $this->build_data_response( $result, $calendar_request );
		$response_body['empty_fallback'] = $this->build_empty_fallback( $abilities, $envelope, $result, $calendar_request );

		if ( ! $bypass_cache ) {
			CalendarCache::set_full_response(
				$cache_key,
				$response_body,
				CalendarCache::ttl_for_envelope( $envelope )
			);
		}

		return rest_ensure_response( $response_body );
	}

	/**
	 * Resolve the empty-state fallback for the REST envelope (#4307).
	 *
	 * Re-runs wider scopes through the same ability path and serializes the
	 * winning window with the same data serializer as the main response.
	 *
	 * @param CalendarAbilities $abilities Ability instance.
	 * @param array             $envelope  Requested ability args.
	 * @param array             $result    Requested ability result.
	 * @param CalendarRequest   $req       Sanitized request.
	 * @return array<string,mixed>
	 */
	private function build_empty_fallback( CalendarAbilities $abilities, array $envelope, array $result, CalendarRequest $req ): array {
		$archive_context = array(
			'taxonomy'  => $req->archiveTaxonomy(),
			'term_id'   => $req->archiveTermId(),
			'term_name' => '',
		);
		if ( '' !== $archive_context['taxonomy'] && $archive_context['term_id'] > 0 ) {
			$term = get_term( $archive_context['term_id'], $archive_context['taxonomy'] );
			if ( $term instanceof \WP_Term ) {
				$archive_context['term_name'] = $term->name;
			}
		}

		$fallback = EmptyStateFallback::resolve(
			$envelope,
			(int) ( $result['total_event_count'] ?? 0 ),
			static function ( array $args ) use ( $abilities ): array {
				return $abilities->executeGetCalendarPage( $args );
			},
			$archive_context
		);

		if ( is_array( $fallback['result'] ) ) {
			$wider = $this->build_data_response( $fallback['result'], $req );
			return EmptyStateFallback::to_response( $fallback, $wider['events'], $wider['grouping'] );
		}

		return EmptyStateFallback::to_response( $fallback );
	}

	/**
	 * Build the data-only response envelope without calling PHP templates.
	 *
	 * Schema: see `docs/calendar-data-schema.md`.
	 *
	 * @param array           $result   CalendarAbilities::executeGetCalendarPage() output (no HTML).
	 * @param CalendarRequest $req      Sanitized request, used for navigation context (`past`) and schema versioning.
	 * @return array<string,mixed>
	 */
	private function build_data_response( array $result, CalendarRequest $req ): array {
		$paged_date_groups = $result['paged_date_groups'] ?? array();
		$gaps_detected     = $result['gaps_detected'] ?? array();

		// Flatten paged_date_groups (already serialized by
		// CalendarAbilities::serializeDateGroups()) into:
		// - `events`: a deduplicated array of structured event objects.
		// - `grouping.by_date`: a `Y-m-d => [post_id, ...]` index that
		// preserves the day-bucket ordering AND multi-day expansion
		// produced by DateGrouper (a multi-day event appears under
		// every spanned date, in order).
		//
		// Deduplication is keyed on post_id so a multi-day event ships
		// once in `events` but reappears as needed in `grouping.by_date`.
		// The display_context (is_continuation / is_start_day / day_number)
		// lives on the grouping entry, not on the event itself, because
		// the same post can be a "start day" on one date and a
		// "continuation" on the next.
		//
		// The per-occurrence `display` block (server-computed via
		// DisplayVars::build()) ALSO lives on the grouping entry, not the
		// event, for the same reason: the formatted time string differs by
		// occurrence (a multi-day event reads "7:30 PM" on its start day
		// and "Ongoing · ends Mar 22" on continuation days). Shipping it
		// here keeps DisplayVars the single source of truth for all render
		// paths (PHP template, lazy-render hydration, and the client-side
		// event-renderer) — the client never re-derives time/date strings.
		// See #381.
		$events_by_id  = array();
		$grouping      = array();
		$ordered_dates = array();

		foreach ( $paged_date_groups as $date_group ) {
			$date_key = $date_group['date'] ?? '';
			if ( '' === $date_key ) {
				continue;
			}

			$ordered_dates[]       = $date_key;
			$grouping[ $date_key ] = array();

			foreach ( $date_group['events'] as $event_entry ) {
				$serialized = $this->serialize_occurrence( $event_entry );
				$post_id    = (int) ( $serialized['event']['id'] ?? 0 );
				if ( $post_id <= 0 ) {
					continue;
				}

				if ( ! isset( $events_by_id[ $post_id ] ) ) {
					$events_by_id[ $post_id ] = $serialized['event'];
				}

				$grouping[ $date_key ][] = $serialized['occurrence'];
			}
		}

		if ( isset( $result['ranked_events'] ) ) {
			$ranked_events = array();
			foreach ( $result['ranked_events'] as $entry ) {
				$ranked_events[] = $events_by_id[ $entry['post_id'] ] ?? $this->serialize_occurrence( $entry )['event'];
			}
			$events_by_id = $ranked_events;
		}

		$show_past = $req->past();

		return array(
			'success'       => true,
			'schema'        => array(
				'name'    => 'calendar-data',
				// v2 (#381): each `grouping.by_date` occurrence now carries a
				// server-computed `display` block (DisplayVars::build()) so the
				// client renderer never re-derives time/date strings. The cache
				// key folds in this version so stale v1 buckets (which lack the
				// `display` block) are never served to the v2 client.
				'version' => self::DATA_SCHEMA_VERSION,
				'phase'   => 1,
				'issue'   => 298,
			),
			'events'        => array_values( $events_by_id ),
			'grouping'      => array(
				'ordered_dates' => $ordered_dates,
				'by_date'       => $grouping,
				'gaps'          => $gaps_detected,
			),
			'pagination'    => array(
				'current_page' => (int) ( $result['current_page'] ?? 1 ),
				'total_pages'  => (int) ( $result['max_pages'] ?? 1 ),
				'total_items'  => (int) ( $result['total_event_count'] ?? 0 ),
				'page_items'   => (int) ( $result['event_count'] ?? 0 ),
			),
			'counter'       => array(
				'showing_count'   => (int) ( $result['event_count'] ?? 0 ),
				'total_count'     => (int) ( $result['total_event_count'] ?? 0 ),
				'page_start_date' => (string) ( $result['date_boundaries']['start_date'] ?? '' ),
				'page_end_date'   => (string) ( $result['date_boundaries']['end_date'] ?? '' ),
			),
			'navigation'    => array(
				'show_past'    => $show_past,
				'past_count'   => (int) ( $result['event_counts']['past'] ?? 0 ),
				'future_count' => (int) ( $result['event_counts']['future'] ?? 0 ),
				'has_past'     => (int) ( $result['event_counts']['past'] ?? 0 ) > 0,
				'has_future'   => (int) ( $result['event_counts']['future'] ?? 0 ) > 0,
			),
			'matched_terms' => $result['matched_terms'] ?? array(),
			'search'        => array(
				'fallback'        => (bool) ( $result['fallback'] ?? false ),
				'corrected_query' => (string) ( $result['corrected_query'] ?? '' ),
				'notice'          => (string) ( $result['search_notice'] ?? '' ),
				'prelude'         => (string) ( $result['search_prelude'] ?? '' ),
			),
		);
	}

	/**
	 * Serialize one canonical calendar event occurrence.
	 *
	 * This is the shared producer boundary for the REST data response and the
	 * pinned calendar occurrence contract artifact. Consumers should adapt this
	 * output rather than reconstructing event, taxonomy, venue, or occurrence
	 * fields independently.
	 *
	 * @param array $event_entry Serialized CalendarAbilities event entry.
	 * @return array{event: array<string,mixed>, occurrence: array<string,mixed>}
	 */
	public function serialize_occurrence( array $event_entry ): array {
		$post_id         = (int) ( $event_entry['post_id'] ?? 0 );
		$event_data      = $event_entry['event_data'] ?? array();
		$display_context = $event_entry['display_context'] ?? array();

		$event   = $this->serialize_event( $post_id, $event_entry );
		$display = $this->serialize_display( $event_data, $display_context, $post_id );
		if ( ! $display['show_ticket_link'] ) {
			// A hidden ticket link carries no URL or gated ref either.
			if ( EventSourceUrl::sanitize( $event_data['ticketUrl'] ?? '' ) === $event['source']['url'] ) {
				$event['source'] = array(
					'url'  => '',
					'name' => '',
				);
			}
			$event['ticket'] = array(
				'url'          => '',
				'is_affiliate' => false,
			);
		}

		return array(
			'event'      => $event,
			'occurrence' => array(
				'post_id'         => $post_id,
				'display_context' => $display_context,
				'display'         => $display,
			),
		);
	}

	/**
	 * Serialize the pinned, presentation-neutral occurrence contract.
	 *
	 * The REST producer carries additional display and URL fields.
	 * This artifact surface selects only canonical event, taxonomy, venue, and
	 * occurrence data while still deriving every value through the same
	 * serializer used by the REST response.
	 *
	 * @param array $event_entry Serialized CalendarAbilities event entry.
	 * @return array{event: array<string,mixed>, occurrence: array<string,mixed>}
	 */
	public function serialize_contract_occurrence( array $event_entry ): array {
		return CalendarOccurrence::serialize( $this->serialize_occurrence( $event_entry ) );
	}

	/**
	 * Build the structured event object for the data envelope.
	 *
	 * Pulls authoritative data from `EventHydrator::parse_event_data()` (already
	 * baked into `event_entry['event_data']` by the ability) and supplements
	 * with permalink, post title, venue term metadata, and taxonomy term lists.
	 *
	 * Field choices mirror what the HTML templates render server-side so the
	 * client can produce the same surface without a second round-trip.
	 *
	 * Schema notes:
	 * - `taxonomies` is a flat `slug => [term_summary, ...]` map, NOT a nested
	 *   structure. Mirrors the shape used by FilterAbilities and keeps the
	 *   client free to render badges / facets without a second mapping pass.
	 * - `venue` is denormalized out of taxonomies into its own field because
	 *   it's a first-class display attribute (every event has at most one
	 *   venue, the templates render it in a fixed slot, the geo system keys
	 *   off it).
	 * - `badges` preserves the server's badge filtering and class customization
	 *   without sending markup. The `taxonomies` map is unfiltered event data.
	 * - `button_classes` ships the server-filtered "More Info" button class
	 *   list (via the `data_machine_events_more_info_button_classes` filter)
	 *   for the same client-render parity reason. See #381.
	 *
	 * @param int   $post_id     Event post ID.
	 * @param array $event_entry The serialized entry from `paged_date_groups`.
	 * @return array<string,mixed>
	 */
	private function serialize_event( int $post_id, array $event_entry ): array {
		$event_data = $event_entry['event_data'] ?? array();
		$title      = wp_specialchars_decode( (string) ( $event_entry['title'] ?? get_the_title( $post_id ) ), ENT_QUOTES );

		// Ticketmaster compliance (issue #816): `ticket.url` is emptied when
		// the URL routes through the first-party redirect. Clients gate a
		// `data-ticket-ref` button on `ticket.is_affiliate` instead, using
		// the event's own `id` (already top-level on this object) as the
		// ref — no separate ref field needed.
		//
		// Issue #818: that includes canonical-stored monetized URLs (wrapper
		// assembled at resolve time), not just stored wrappers.
		$ticket_url          = (string) ( $event_data['ticketUrl'] ?? '' );
		$is_affiliate_ticket = data_machine_events_is_gated_ticket_url( $ticket_url );
		$venue               = $this->serialize_venue( $post_id, $event_data );
		$organizer           = $this->serialize_organizer( $event_data );
		$source_url          = EventSourceUrl::sanitize( get_post_meta( $post_id, EventSourceUrl::META_KEY, true ) );
		$source_name         = '';
		if ( '' !== $source_url ) {
			if ( ! empty( $organizer['name'] ) ) {
				$source_name = $organizer['name'];
			} elseif ( ! empty( $venue['name'] ) ) {
				$source_name = $venue['name'];
			} else {
				$source_name = (string) wp_parse_url( $source_url, PHP_URL_HOST );
			}
		}

		return array(
			'id'             => $post_id,
			'title'          => $title,
			'permalink'      => esc_url_raw( (string) get_permalink( $post_id ) ),
			'date'           => array(
				'start_date'     => (string) ( $event_data['startDate'] ?? '' ),
				'start_time'     => (string) ( $event_data['startTime'] ?? '' ),
				'end_date'       => (string) ( $event_data['endDate'] ?? '' ),
				'end_time'       => (string) ( $event_data['endTime'] ?? '' ),
				'venue_timezone' => (string) ( $event_data['venueTimezone'] ?? '' ),
			),
			'venue'          => $venue,
			'organizer'      => $organizer,
			'source'         => array(
				'url'  => $source_url,
				'name' => $source_name,
			),
			'ticket'         => array(
				'url'          => $is_affiliate_ticket ? '' : esc_url_raw( $ticket_url, array( 'http', 'https' ) ),
				'is_affiliate' => $is_affiliate_ticket,
			),
			'performer'      => array(
				'name' => (string) ( $event_data['performer'] ?? '' ),
				'type' => (string) ( $event_data['performerType'] ?? '' ),
			),
			'status'         => (string) ( $event_data['eventStatus'] ?? '' ),
			'address'        => (string) ( $event_data['address'] ?? '' ),
			'taxonomies'     => $this->serialize_taxonomies( $post_id ),
			'badges'         => Badges::get_display_data( $post_id ),
			// Server-filtered "More Info" button class list so client-rendered
			// (Load More) cards honor the
			// `data_machine_events_more_info_button_classes` filter, mirroring
			// the badge-class parity fix above and the lazy-render path in
			// EventRenderer.php. See #381.
			'button_classes' => implode(
				' ',
				apply_filters(
					'data_machine_events_more_info_button_classes',
					array( 'data-machine-more-info-button' )
				)
			),
		);
	}

	/**
	 * Serialize the per-occurrence display block for the data envelope.
	 *
	 * Thin pass-through over `DisplayVars::build()` — the single source of
	 * truth for every render path's display strings (formatted time range,
	 * multi-day "through"/"Ongoing · ends" labels, ISO start date, decoded
	 * venue/performer names, and the show_* flags). The client-side
	 * `event-renderer.ts` consumes these verbatim instead of re-deriving
	 * time/date/unicode logic in JavaScript, which is what let badge and
	 * time formatting drift between server- and client-rendered cards. See #381.
	 *
	 * Lives per-occurrence (on the `grouping.by_date` entry) rather than on
	 * the event because the formatted time string varies by occurrence for
	 * multi-day events — the same post reads as a timed range on its start
	 * day and "Ongoing · ends X" on continuation days.
	 *
	 * @param array $event_data      Hydrated event_data array for the event.
	 * @param array $display_context Per-occurrence context (is_multi_day / is_continuation / ...).
	 * @param int   $post_id         Event post ID.
	 * @return array<string,mixed>
	 */
	private function serialize_display( array $event_data, array $display_context, int $post_id = 0 ): array {
		$vars = DisplayVars::build( $event_data, $display_context, $post_id );

		return array(
			'formatted_time_display' => (string) ( $vars['formatted_time_display'] ?? '' ),
			'multi_day_label'        => (string) ( $vars['multi_day_label'] ?? '' ),
			'iso_start_date'         => (string) ( $vars['iso_start_date'] ?? '' ),
			'venue_name'             => (string) ( $vars['venue_name'] ?? '' ),
			'performer_name'         => (string) ( $vars['performer_name'] ?? '' ),
			'show_performer'         => (bool) ( $vars['show_performer'] ?? false ),
			'show_ticket_link'       => (bool) ( $vars['show_ticket_link'] ?? true ),
			'is_continuation'        => (bool) ( $vars['is_continuation'] ?? false ),
			'is_multi_day'           => (bool) ( $vars['is_multi_day'] ?? false ),
		);
	}

	/**
	 * Serialize the venue term attached to an event, when present.
	 *
	 * Returns null when the event has no venue term, mirroring the optional
	 * nature of the venue slot in the HTML templates.
	 *
	 * @param int   $post_id    Event post ID.
	 * @param array $event_data Already-hydrated event_data array.
	 * @return array<string,mixed>|null
	 */
	private function serialize_venue( int $post_id, array $event_data ): ?array {
		$venue_terms = get_the_terms( $post_id, 'venue' );
		if ( ! $venue_terms || is_wp_error( $venue_terms ) ) {
			return null;
		}
		$term       = $venue_terms[0];
		$venue_data = \DataMachineEvents\Core\Venue_Taxonomy::get_venue_data( $term->term_id );

		return array(
			'term_id'           => (int) $term->term_id,
			'name'              => (string) ( $event_data['venue'] ?? $term->name ),
			'slug'              => (string) $term->slug,
			'address'           => (string) ( $venue_data['address'] ?? '' ),
			'formatted_address' => (string) ( $event_data['address'] ?? '' ),
			'city'              => (string) ( $venue_data['city'] ?? '' ),
			'state'             => (string) ( $venue_data['state'] ?? '' ),
			'zip'               => (string) ( $venue_data['zip'] ?? '' ),
			'country'           => (string) ( $venue_data['country'] ?? '' ),
			'coordinates'       => (string) ( $venue_data['coordinates'] ?? '' ),
			'timezone'          => (string) ( $venue_data['timezone'] ?? $event_data['venueTimezone'] ?? '' ),
			'website'           => (string) ( $venue_data['website'] ?? '' ),
			'tier'              => (string) ( $venue_data['tier'] ?? '' ),
		);
	}

	/**
	 * Serialize organizer (promoter) data from the hydrated event_data.
	 *
	 * Returns null when no organizer is attached. Promoter data already
	 * lives on the hydrated event_data via
	 * `EventHydrator::hydrate_promoter_from_taxonomy()`.
	 *
	 * @param array $event_data Hydrated event_data array.
	 * @return array<string,mixed>|null
	 */
	private function serialize_organizer( array $event_data ): ?array {
		if ( empty( $event_data['organizer'] ) ) {
			return null;
		}
		return array(
			'name' => (string) $event_data['organizer'],
			'url'  => (string) ( $event_data['organizerUrl'] ?? '' ),
			'type' => (string) ( $event_data['organizerType'] ?? '' ),
		);
	}

	/**
	 * Serialize taxonomy term assignments for an event.
	 *
	 * This is event data, not presentation: every taxonomy on the event post
	 * type is included regardless of the `data_machine_events_excluded_taxonomies`
	 * badge filter (filtered display data ships separately in `badges`). Terms of
	 * sort-enabled taxonomies (core `'sort' => true`, e.g. a lineup) keep their
	 * stored per-object order. Returns a `slug => [{term_id, name, slug, link}, ...]` map.
	 *
	 * @param int $post_id Event post ID.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function serialize_taxonomies( int $post_id ): array {
		$out = array();

		foreach ( get_object_taxonomies( Event_Post_Type::POST_TYPE, 'objects' ) as $taxonomy_slug => $taxonomy ) {
			$terms = ! empty( $taxonomy->sort )
				? wp_get_object_terms( $post_id, $taxonomy_slug, array( 'orderby' => 'term_order' ) )
				: get_the_terms( $post_id, $taxonomy_slug );
			if ( ! is_array( $terms ) || empty( $terms ) ) {
				continue;
			}

			$list = array();
			foreach ( $terms as $term ) {
				$link   = get_term_link( $term, $taxonomy_slug );
				$list[] = array(
					'term_id' => (int) $term->term_id,
					'name'    => (string) $term->name,
					'slug'    => (string) $term->slug,
					'link'    => is_wp_error( $link ) ? '' : (string) $link,
				);
			}
			$out[ $taxonomy_slug ] = $list;
		}

		return $out;
	}
}
