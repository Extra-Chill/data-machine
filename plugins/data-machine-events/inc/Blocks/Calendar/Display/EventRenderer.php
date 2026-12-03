<?php
/**
 * Event Renderer
 *
 * Renders date groups and individual events as HTML using templates.
 * Supports two modes:
 * - Full: renders all events inline (with lazy placeholders after threshold).
 * - Progressive: renders first day fully, subsequent days as deferred shells
 *   that load via REST on scroll (see day-loader.ts).
 *
 * @package DataMachineEvents\Blocks\Calendar\Display
 * @since   0.14.0
 */

namespace DataMachineEvents\Blocks\Calendar\Display;

use DataMachineEvents\Blocks\Calendar\Template_Loader;
use DataMachineEvents\Blocks\Calendar\Taxonomy\Badges as TaxonomyBadges;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EventRenderer {

	/**
	 * Number of events to fully render before switching to placeholders.
	 */
	const LAZY_RENDER_THRESHOLD = 5;

	/**
	 * Minimum event count on the page to enable progressive rendering.
	 * Pages with fewer events than this render fully (no deferred days).
	 */
	const PROGRESSIVE_THRESHOLD = 50;

	/**
	 * Render date groups as HTML.
	 *
	 * Iterates through date groups, rendering time-gap separators
	 * and event items using templates.
	 *
	 * @param array  $paged_date_groups Date-grouped events from DateGrouper.
	 * @param array  $gaps_detected     Time gaps from DateGrouper::detect_time_gaps().
	 * @param bool   $include_gaps      Whether to render time-gap separators.
	 * @param array  $deferred_dates    Dates to render as deferred shells (progressive mode).
	 * @param array  $events_per_date   Event counts per date for deferred shell labels.
	 * @param string $search_notice     Plain-text search fallback notice, rendered above results.
	 * @param string $search_prelude    Sanitized search prelude HTML, rendered above results
	 *                                  or inside the empty state.
	 * @return string Rendered HTML.
	 */
	public static function render_date_groups(
		array $paged_date_groups,
		array $gaps_detected = array(),
		bool $include_gaps = true,
		array $deferred_dates = array(),
		array $events_per_date = array(),
		string $search_notice = '',
		string $search_prelude = ''
	): string {
		if ( empty( $paged_date_groups ) && empty( $deferred_dates ) ) {
			ob_start();
			Template_Loader::include_template(
				'no-events',
				array(
					'search_prelude' => $search_prelude,
				)
			);
			$html = ob_get_clean();
			return is_string( $html ) ? $html : '';
		}

		ob_start();

		echo self::render_search_header( $search_notice, $search_prelude ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice is escaped and prelude is kses-sanitized in render_search_header().

		// Render date groups that have event data (first day in progressive mode, or all in full mode).
		foreach ( $paged_date_groups as $date_key => $date_group ) {
			$date_obj        = $date_group['date_obj'];
			$events_for_date = $date_group['events'];

			if ( $include_gaps && isset( $gaps_detected[ $date_key ] ) ) {
				Template_Loader::include_template(
					'time-gap-separator',
					array(
						'gap_days' => $gaps_detected[ $date_key ],
					)
				);
			}

			$day_of_week          = strtolower( $date_obj->format( 'l' ) );
			$formatted_date_label = $date_obj->format( 'l, F jS' );

			Template_Loader::include_template(
				'date-group',
				array(
					'date_obj'             => $date_obj,
					'day_of_week'          => $day_of_week,
					'formatted_date_label' => $formatted_date_label,
					'events_count'         => count( $events_for_date ),
				)
			);
			?>

			<div class="data-machine-events-wrapper">
				<?php
				$event_index = 0;
				foreach ( $events_for_date as $event_item ) {
					$event_post      = $event_item['post'];
					$event_data      = $event_item['event_data'];
					$display_context = $event_item['display_context'] ?? array();

					global $post;
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required for setup_postdata()
					$post = $event_post;
					setup_postdata( $post );

					$display_vars = DisplayVars::build( $event_data, $display_context, (int) $event_post->ID );

					if ( $event_index < self::LAZY_RENDER_THRESHOLD ) {
						Template_Loader::include_template(
							'event-item',
							array(
								'event_post'   => $event_post,
								'event_data'   => $event_data,
								'display_vars' => $display_vars,
							)
						);
					} else {
						self::render_event_placeholder( $event_post, $event_data, $display_vars, $display_context );
					}
					++$event_index;
				}
				?>
			</div><!-- .data-machine-events-wrapper -->
			<?php
			echo '</div><!-- .data-machine-date-group -->';
		}

		// Render deferred date groups (progressive mode — shells only, loaded via REST on scroll).
		foreach ( $deferred_dates as $date_string ) {
			// Defensive (#834): a date that already rendered as a full group
			// must never get a second shell — that is exactly the duplicate
			// day heading the progressive path existed to avoid.
			if ( isset( $paged_date_groups[ $date_string ] ) ) {
				continue;
			}

			$date_obj = date_create( $date_string, wp_timezone() );
			if ( ! $date_obj ) {
				continue;
			}
			$day_of_week          = strtolower( $date_obj->format( 'l' ) );
			$formatted_date_label = $date_obj->format( 'l, F jS' );
			$event_count          = $events_per_date[ $date_string ] ?? 0;

			Template_Loader::include_template(
				'date-group',
				array(
					'date_obj'             => $date_obj,
					'day_of_week'          => $day_of_week,
					'formatted_date_label' => $formatted_date_label,
					'events_count'         => $event_count,
				)
			);

			self::render_deferred_day_container( $event_count );

			echo '</div><!-- .data-machine-date-group -->';
		}

		$html = ob_get_clean();
		return is_string( $html ) ? $html : '';
	}

	/**
	 * Render the search fallback notice and prelude shown above results.
	 *
	 * @param string $search_notice  Plain-text fallback notice (empty when none).
	 * @param string $search_prelude Search prelude HTML (empty when none).
	 * @return string HTML, or an empty string when there is nothing to show.
	 */
	public static function render_search_header( string $search_notice, string $search_prelude ): string {
		$html = '';
		if ( '' !== $search_notice ) {
			$html .= '<div class="data-machine-events-search-notice" role="status"><p>' . esc_html( $search_notice ) . '</p></div>';
		}
		if ( '' !== $search_prelude ) {
			$html .= '<div class="data-machine-events-search-prelude">' . wp_kses_post( $search_prelude ) . '</div>';
		}

		return $html;
	}

	/**
	 * Render a deferred day container with skeleton placeholders.
	 *
	 * Outputs an empty events wrapper marked with data-deferred="true"
	 * for the client-side day-loader to populate via REST.
	 *
	 * @param int $event_count Number of events for skeleton count hint.
	 */
	private static function render_deferred_day_container( int $event_count ): void {
		$skeleton_count = min( $event_count, self::LAZY_RENDER_THRESHOLD );
		?>
		<div class="data-machine-events-wrapper" data-deferred="true">
			<?php for ( $i = 0; $i < $skeleton_count; $i++ ) : ?>
				<div class="data-machine-event-item data-machine-event-placeholder">
					<div class="data-machine-placeholder-skeleton">
						<div class="data-machine-skeleton-badges"></div>
						<div class="data-machine-skeleton-title"></div>
						<div class="data-machine-skeleton-meta"></div>
						<div class="data-machine-skeleton-button"></div>
					</div>
				</div>
			<?php endfor; ?>
		</div><!-- .data-machine-events-wrapper -->
		<?php
	}

	/**
	 * Render an event placeholder for lazy loading.
	 *
	 * Outputs a skeleton placeholder with JSON data for client-side hydration.
	 *
	 * @param \WP_Post $event_post     Event post object.
	 * @param array    $event_data     Event data from block attributes.
	 * @param array    $display_vars   Processed display variables.
	 * @param array    $display_context Display context for multi-day events.
	 */
	private static function render_event_placeholder(
		\WP_Post $event_post,
		array $event_data,
		array $display_vars,
		array $display_context
	): void {
		// Ticketmaster compliance (issue #816): `$event_data` is the raw
		// Event Details block attribute payload and is embedded verbatim
		// into `data-event-json` below. Strip the affiliate ticket URL from
		// it the same way `$display_vars['ticket_url']` was already
		// emptied by `DisplayVars::build()` — otherwise the raw block
		// attributes would leak it right back into page source through
		// this second copy.
		if ( ! empty( $display_vars['is_affiliate_ticket'] ) ) {
			unset( $event_data['ticketUrl'] );
			wp_enqueue_script( 'data-machine-events-ticket-link-gate' );
		}
		if ( isset( $display_vars['show_ticket_link'] ) && ! $display_vars['show_ticket_link'] ) {
			// A filtered-off ticket link must not survive in the raw payload.
			unset( $event_data['ticketUrl'] );
		}

		$placeholder_data = array(
			'id'              => $event_post->ID,
			'title'           => wp_specialchars_decode( get_the_title( $event_post ), ENT_QUOTES ),
			'permalink'       => get_the_permalink( $event_post ),
			'event_data'      => $event_data,
			'display_vars'    => $display_vars,
			'display_context' => $display_context,
			'badges'          => TaxonomyBadges::get_display_data( $event_post->ID ),
			'button_classes'  => implode( ' ', apply_filters( 'data_machine_events_more_info_button_classes', array( 'data-machine-more-info-button' ) ) ),
		);

		$item_classes = array( 'data-machine-event-item', 'data-machine-event-placeholder' );
		if ( ! empty( $display_vars['is_continuation'] ) ) {
			$item_classes[] = 'data-machine-event-continuation';
		}
		if ( ! empty( $display_vars['is_multi_day'] ) ) {
			$item_classes[] = 'data-machine-event-multi-day';
		}

		printf(
			'<div class="%s" data-event-json="%s">
				<div class="data-machine-placeholder-skeleton">
					<div class="data-machine-skeleton-badges"></div>
					<div class="data-machine-skeleton-title"></div>
					<div class="data-machine-skeleton-meta"></div>
					<div class="data-machine-skeleton-button"></div>
				</div>
			</div>',
			esc_attr( implode( ' ', $item_classes ) ),
			esc_attr( (string) wp_json_encode( $placeholder_data ) )
		);
	}
}
