<?php
// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited,Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.I18n.MissingTranslatorsComment -- Reviewed legacy SQL identifiers and trusted renderer output; dynamic values remain prepared and fields escaped.
/**
 * Event Details Block Server-Side Render Template
 *
 * Displays event information with venue integration and structured data.
 *
 * @var array $attributes Block attributes
 * @var string $content InnerBlocks content
 * @var WP_Block $block Block instance
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Promoter_Taxonomy;
use DataMachineEvents\Core\EventSchemaProvider;
use DataMachineEvents\Blocks\Calendar\Display\DisplayVars;
use DataMachineEvents\Blocks\Calendar\Grouping\MultiDayResolver;
use function DataMachineEvents\Core\data_machine_events_is_gated_ticket_url;
use DataMachineEvents\Blocks\EventDetails\ProseSections;
use DataMachineEvents\Blocks\EventDetails\OccurrenceDisplay;
use DataMachineEvents\Core\PrivateCalendar;

// A private calendar shows nothing to visitors who cannot read private events.
if ( ! PrivateCalendar::current_user_can_view() ) {
	return '';
}

$decode_unicode = function ( $str ) {
	return html_entity_decode( preg_replace( '/\\\\u([0-9a-fA-F]{4})/', '&#x$1;', $str ), ENT_NOQUOTES, 'UTF-8' );
};

$start_date       = $attributes['startDate'] ?? '';
$end_date         = $attributes['endDate'] ?? '';
$start_time       = $attributes['startTime'] ?? '';
$end_time         = $attributes['endTime'] ?? '';
$venue            = $decode_unicode( $attributes['venue'] ?? '' );
$address          = $decode_unicode( $attributes['address'] ?? '' );
$price            = $decode_unicode( $attributes['price'] ?? '' );
$ticket_url       = $attributes['ticketUrl'] ?? '';
// block.json declares occurrenceDates as an array of strings, but 132 stored
// posts hold a bare string there. `??` only substitutes the default for null,
// so that string reached count() below and fatalled the whole request, making
// those event pages return HTTP 500. The guard further down already treats a
// non-array as "no occurrences"; normalising here makes every later use agree
// with that instead of only some of them.
$occurrence_dates = $attributes['occurrenceDates'] ?? array();
if ( ! is_array( $occurrence_dates ) ) {
	$occurrence_dates = array();
}
$post_id = (int) get_the_ID();

/*
 * Event timing state: 'upcoming' | 'ongoing' | 'past'.
 *
 * Derived from the authoritative event-dates table via the canonical
 * public helper (same source-of-truth logic as the calendar's
 * upcoming/past SQL filters), so consumers and this block share one
 * definition of tense instead of each re-deriving it. Falls back to
 * 'upcoming' if the helper is somehow unavailable, so a missing helper
 * never suppresses live CTAs on a genuinely upcoming event.
 */
$event_timing = function_exists( 'data_machine_events_get_timing' )
	? data_machine_events_get_timing( (int) $post_id )
	: 'upcoming';
$is_past      = ( 'past' === $event_timing );

$venue_data  = null;
$venue_terms = get_the_terms( $post_id, 'venue' );
if ( $venue_terms && ! is_wp_error( $venue_terms ) ) {
	$venue_term = $venue_terms[0];
	$venue_data = Venue_Taxonomy::get_venue_data( $venue_term->term_id );
	$venue      = $venue_data['name'];
	$address    = Venue_Taxonomy::get_formatted_address( $venue_term->term_id, $venue_data );
}

// Promoter taxonomy maps to Schema.org organizer property
$organizer_data = null;
$venue_label    = Event_Post_Type::venue_display_name( $post_id, $venue );
$promoter_terms = get_the_terms( $post_id, 'promoter' );
if ( $promoter_terms && ! is_wp_error( $promoter_terms ) ) {
	$promoter_term  = $promoter_terms[0];
	$organizer_data = Promoter_Taxonomy::get_promoter_data( $promoter_term->term_id );
}

$start_datetime = '';
$end_datetime   = '';
if ( $start_date ) {
	$start_datetime = $start_time ? $start_date . ' ' . $start_time : $start_date;
}
if ( $end_date ) {
	$end_datetime = $end_time ? $end_date . ' ' . $end_time : $end_date;
}

/*
 * Issue #860: endDate/endTime are real block attributes — already fed into
 * EventSchemaProvider for the JSON-LD `endDate` — but nothing here ever
 * rendered them to a visitor. $time_display reuses
 * DisplayVars::format_time_range(), the tested source of truth the
 * calendar card already uses for its own range rendering (same-night
 * cutoff, sentinel-end-time, and "identical start/end means no real end"
 * handling all live there once; see RULES.md "check what already exists").
 * $multi_day_ends covers the one case that helper deliberately doesn't
 * surface: a genuinely multi-day span (a continuous festival/run, not a
 * same-night bar show) keeps that helper's start-time-only return, so its
 * end date would otherwise stay just as invisible as before this fix.
 * MultiDayResolver::is_multi_day() is the same classification the calendar
 * already relies on, so the two surfaces can't disagree on what counts as
 * "multi-day".
 */
$time_display   = '';
$multi_day_ends = '';
// Date-only events (#4315): the start time is unknown, so the stored
// 00:00:00 placeholder must never render as "12:00 AM". Say so instead.
$is_date_only = \DataMachineEvents\Core\EventDateOnly::is_date_only( $post_id )
	|| \DataMachineEvents\Core\EventDateOnly::attrs_are_date_only( $attributes );
if ( $is_date_only ) {
	$start_time     = '';
	$start_datetime = $start_date;
	if ( $start_date && ! ( $end_date && MultiDayResolver::is_multi_day( $attributes ) ) ) {
		$time_display = __( 'Time TBA', 'data-machine-events' );
	}
}
if ( $start_datetime && $start_time ) {
	$start_datetime_obj = date_create( $start_datetime, wp_timezone() );
	if ( $start_datetime_obj ) {
		$time_display = DisplayVars::format_time_range( $start_datetime_obj, $end_date, $end_time, wp_timezone(), true, get_option( 'time_format' ) );
	} else {
		// date_create() couldn't parse it; fall back to the pre-#860
		// strtotime()-based rendering exactly, so a string shape that
		// strtotime() historically tolerated never regresses.
		$time_display = date_i18n( get_option( 'time_format' ), strtotime( $start_datetime ) );
	}
}
if ( $end_date && MultiDayResolver::is_multi_day( $attributes ) ) {
	$multi_day_ends = $end_time
		? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $end_datetime ) )
		: date_i18n( get_option( 'date_format' ), strtotime( $end_datetime ) );
}

// Filter and limit occurrence dates for display (issue #4175): the event's
// own start date and past dates are excluded, and "+ more dates" is derived
// from that same filtered set.
$upcoming_occurrences = array();
$has_more_occurrences = false;
if ( count( $occurrence_dates ) > 0 ) {
	$occurrence_display   = OccurrenceDisplay::filter(
		$occurrence_dates,
		(string) $start_date,
		current_time( 'Y-m-d' ),
		(int) apply_filters( 'data_machine_events_max_occurrence_display', 5 )
	);
	$upcoming_occurrences = $occurrence_display['dates'];
	$has_more_occurrences = $occurrence_display['has_more'];
}

$block_classes = array( 'data-machine-event-details' );
if ( ! empty( $attributes['align'] ) ) {
	$block_classes[] = 'align' . $attributes['align'];
}
$block_class = implode( ' ', $block_classes );

$non_ticket_patterns = apply_filters( 'data_machine_events_non_ticket_price_patterns', array( 'free', 'tbd', 'no cover' ) );
$price_lower         = strtolower( trim( $price ) );
$is_non_ticket_price = empty( $price ) || array_reduce(
	$non_ticket_patterns,
	function ( $carry, $pattern ) use ( $price_lower ) {
		return $carry || str_contains( $price_lower, strtolower( $pattern ) );
	},
	false
);
$ticket_button_text  = $is_non_ticket_price
	? __( 'Event Link', 'data-machine-events' )
	: __( 'Get Tickets', 'data-machine-events' );


$event_schema = null;

/**
 * Filters whether the Event Details block prints its own Event JSON-LD.
 *
 * The block emits a standalone schema.org Event so the plugin works on its
 * own. A site that builds a consolidated structured-data graph can return
 * false here so each page carries exactly one Event entity (#880).
 *
 * @param bool $output  Whether to print the block's Event JSON-LD. Default true.
 * @param int  $post_id Event post ID.
 */
if ( apply_filters( 'data_machine_events_output_event_schema', true, (int) $post_id ) ) {
	$description_text = ! empty( $content ) ? wp_strip_all_tags( $content ) : '';
	$event_data       = array_merge(
		$attributes,
		array(
			'description' => $description_text,
		)
	);
	$event_schema     = EventSchemaProvider::generateSchemaOrg( $event_data, $venue_data ?? array(), $organizer_data ?? array(), $post_id );
}
?>

<?php if ( $event_schema ) : ?>
	<script type="application/ld+json">
	<?php echo wp_json_encode( $event_schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ); ?>
	</script>
<?php endif; ?>

<div class="<?php echo esc_attr( $block_class ); ?>">
	<?php
	/**
	 * Filters whether the Event Details description appears before the event info.
	 *
	 * By default, event information and action buttons render before the
	 * description. Return true to restore the legacy description-first order.
	 *
	 * @param bool $description_first Whether to render the description first. Default false.
	 * @param int  $post_id           Event post ID.
	 */
	$description_first = apply_filters( 'data_machine_events_details_description_first', false, (int) $post_id );
	?>
	<?php if ( $description_first && ! empty( $content ) ) : ?>
		<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- InnerBlocks content is rendered and escaped by WordPress blocks. ?>
	<?php endif; ?>
	
	<div class="event-info-grid">
		<?php if ( $start_datetime ) : ?>
			<div class="event-date-time">
				<?php // Date-neutral dashicon (dashicons is a dependency of data-machine-events-root). A calendar emoji renders as a page reading "JUL 17" (#890). ?>
				<span class="icon dashicons dashicons-calendar-alt" aria-hidden="true"></span>
				<span class="text">
					<?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $start_datetime ) ) ); ?>
					<?php if ( $time_display ) : ?>
						<br><small><?php echo esc_html( $time_display ); ?></small>
					<?php endif; ?>
					<?php if ( $multi_day_ends ) : ?>
						<br><small><?php printf( __( 'through %s', 'data-machine-events' ), esc_html( $multi_day_ends ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.I18n.MissingTranslatorsComment -- The value is escaped and the placeholder meaning is evident from the label. ?></small>
					<?php endif; ?>
					<?php if ( ! empty( $upcoming_occurrences ) ) : ?>
						<?php // Nested in .text (phrasing content, so spans not ul/li) so it stacks under the date/time instead of becoming a flex column (#4175). ?>
						<span class="occurrence-dates">
							<span class="occurrence-dates-label"><?php esc_html_e( 'Also showing:', 'data-machine-events' ); ?></span>
							<span class="occurrence-dates-list">
								<?php foreach ( $upcoming_occurrences as $occ_date ) : ?>
									<span class="occurrence-date"><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $occ_date ) ) ); ?></span>
								<?php endforeach; ?>
							</span>
							<?php if ( $has_more_occurrences ) : ?>
								<span class="more-dates"><?php esc_html_e( '+ more dates', 'data-machine-events' ); ?></span>
							<?php endif; ?>
						</span>
					<?php endif; ?>
				</span>
			</div>
		<?php endif; ?>

		<?php if ( $venue ) : ?>
			<div class="event-venue">
				<span class="icon dashicons dashicons-location" aria-hidden="true"></span>
				<span class="text">
					<?php echo esc_html( $venue_label ); ?>
					<?php if ( $address ) : ?>
						<br><small><?php echo esc_html( $address ); ?></small>
					<?php endif; ?>
					<?php if ( $venue_data && ! empty( $venue_data['phone'] ) ) : ?>
						<br><small><?php printf( __( 'Phone: %s', 'data-machine-events' ), esc_html( $venue_data['phone'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.I18n.MissingTranslatorsComment -- The value is escaped and the placeholder meaning is evident from the label. ?></small>
					<?php endif; ?>
					<?php if ( $venue_data && ! empty( $venue_data['website'] ) ) : ?>
						<br><small><a href="<?php echo esc_url( $venue_data['website'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Venue Website', 'data-machine-events' ); ?></a></small>
					<?php endif; ?>
				</span>
			</div>
		<?php endif; ?>

		<?php
		// Buffer the price slot so the wrapper is only emitted when it has
		// content; a whitespace-only wrapper defeats :empty and steals a grid
		// column from date/venue (#4175).
		ob_start();
		?>
			<?php if ( $price ) : ?>
				<span class="icon dashicons dashicons-tickets-alt" aria-hidden="true"></span>
				<span class="text"><?php echo esc_html( $price ); ?></span>
			<?php endif; ?>
			<?php
			/**
			 * Fires after price text, inside .event-price container.
			 *
			 * Always fires to support promotional content (e.g., membership badges)
			 * even when no price is set.
			 *
			 * @param int    $post_id Current event post ID.
			 * @param string $price   Event price string (may be empty).
			 * @param string $timing  Event timing state: 'upcoming' | 'ongoing' | 'past'.
			 *                        Added in 0.46.0; consumers hooking with fewer
			 *                        params keep working (extra args are ignored).
			 */
			do_action( 'data_machine_events_after_price_display', $post_id, $price, $event_timing );
			$price_markup = trim( (string) ob_get_clean() );
			?>
		<?php if ( '' !== $price_markup ) : ?>
			<div class="event-price"><?php echo $price_markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Price text is escaped above; hook output is trusted renderer output. ?></div>
		<?php endif; ?>
	</div>

	<div class="event-action-buttons">
		<?php
		/**
		 * Whether to render the block's own ticket / event-link button.
		 *
		 * Defaults to true for upcoming and ongoing events and false for past
		 * events — buying tickets to a show that already happened is a dead CTA,
		 * so the generically-correct default is to suppress it once the event is
		 * over. Sites that still want the link on past events (e.g. to point at
		 * an archived listing) can force it back on via this filter.
		 *
		 * @since 0.46.0
		 *
		 * @param bool   $show    Whether to show the ticket button. Default: false on past, true otherwise.
		 * @param int    $post_id Current event post ID.
		 * @param string $timing  Event timing state: 'upcoming' | 'ongoing' | 'past'.
		 */
		$show_ticket_button = apply_filters(
			'data_machine_events_show_ticket_button',
			! $is_past,
			$post_id,
			$event_timing
		);
		?>
		<?php if ( $ticket_url && $show_ticket_button ) : ?>
			<?php
			/*
			 * De-emphasis class hook for past-but-still-shown ticket buttons.
			 * The default filter above suppresses the button on past events, but
			 * when a site overrides that to keep it visible, tag it with a
			 * modifier class so themes can visually de-emphasize it.
			 */
			$ticket_classes = apply_filters( 'data_machine_events_ticket_button_classes', array( 'ticket-button' ), $post_id, $event_timing );
			if ( $is_past ) {
				$ticket_classes[] = 'ticket-button--past';
			}
			// Issue #818: gate on "routes through the first-party redirect",
			// not on the stored shape — a canonical-stored monetized URL only
			// becomes a wrapper at resolve time, so the gate is also what
			// preserves monetization through the 302 endpoint after the
			// backfill migrates rows to canonical storage.
			$is_affiliate_ticket = data_machine_events_is_gated_ticket_url( $ticket_url );
			?>
			<?php if ( $is_affiliate_ticket ) : ?>
				<?php
				/**
				 * Ticketmaster compliance (issue #816): affiliate ticket URLs must
				 * never appear in raw HTML. This anchor has NO href — the ticket-
				 * link-gate.js script assembles the first-party redirect href
				 * (`/wp-json/extrachill/v1/events/tickets/<post_id>/go`) only in
				 * response to a genuine pointer or keyboard interaction. The
				 * affiliate URL and affiliate ID never ship in page source or in
				 * any JS bundle.
				 */
				wp_enqueue_script( 'data-machine-events-ticket-link-gate' );
				?>
				<a class="<?php echo esc_attr( implode( ' ', $ticket_classes ) ); ?>" data-ticket-ref="<?php echo esc_attr( (string) $post_id ); ?>" role="button" tabindex="0" target="_blank" rel="noopener nofollow">
					<?php echo esc_html( $ticket_button_text ); ?>
				</a>
				<?php
				/*
				 * No-JS fallback (issue #4360): link straight to the plain,
				 * non-affiliate ticket URL — never the `/go` redirect, never an
				 * affiliate wrapper, never the event permalink (that loops the
				 * visitor back to this page). No clean URL means no fallback.
				 */
				$plain_ticket_url = function_exists( 'data_machine_events_plain_ticket_url' )
					? data_machine_events_plain_ticket_url( (string) $ticket_url )
					: '';
				?>
				<?php if ( '' !== $plain_ticket_url ) : ?>
				<noscript>
					<a href="<?php echo esc_url( $plain_ticket_url ); ?>" class="<?php echo esc_attr( implode( ' ', $ticket_classes ) ); ?> ticket-button--noscript" target="_blank" rel="nofollow noopener">
						<?php echo esc_html( $ticket_button_text ); ?>
					</a>
				</noscript>
				<?php endif; ?>
			<?php else : ?>
				<a href="<?php echo esc_url( $ticket_url ); ?>" class="<?php echo esc_attr( implode( ' ', $ticket_classes ) ); ?>" target="_blank" rel="noopener">
					<?php echo esc_html( $ticket_button_text ); ?>
				</a>
			<?php endif; ?>
		<?php endif; ?>

		<?php
		/**
		 * Action hook for additional event action buttons.
		 *
		 * Allows themes and plugins to add buttons (share, RSVP, etc.) alongside the ticket button.
		 *
		 * @param int    $post_id    Current event post ID
		 * @param string $ticket_url Ticket URL if available (empty string if not)
		 * @param string $timing     Event timing state: 'upcoming' | 'ongoing' | 'past'.
		 *                           Added in 0.46.0; consumers hooking with fewer
		 *                           params keep working (extra args are ignored).
		 */
		do_action( 'data_machine_events_action_buttons', $post_id, $ticket_url, $event_timing );
		?>
	</div>

	<?php if ( ! $description_first && ! empty( $content ) ) : ?>
		<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- InnerBlocks content is rendered and escaped by WordPress blocks. ?>
	<?php endif; ?>

	<?php
	// Display venue map if coordinates are available.
	// Venue-map JS is registered in register_blocks() and enqueued here when needed.
	if ( $venue_data && ! empty( $venue_data['coordinates'] ) ) {
		wp_enqueue_script( 'data-machine-events-venue-map' );
		$coords = explode( ',', $venue_data['coordinates'] );
		if ( count( $coords ) === 2 ) {
			$lat = trim( $coords[0] );
			$lon = trim( $coords[1] );

			// Validate coordinates are numeric
			if ( is_numeric( $lat ) && is_numeric( $lon ) ) {
				// Get map display type from settings
				$map_display_type = 'osm-standard';
				if ( class_exists( 'DataMachineEvents\\Admin\\Settings_Page' ) ) {
					$map_display_type = \DataMachineEvents\Admin\Settings_Page::get_map_display_type();
				}
				$openstreetmap_url = sprintf(
					'https://www.openstreetmap.org/?mlat=%1$s&mlon=%2$s#map=15/%1$s/%2$s',
					rawurlencode( $lat ),
					rawurlencode( $lon )
				);
				?>
				<div class="data-machine-venue-map-section">
					<h3 class="venue-map-title"><?php echo esc_html__( 'Venue Location', 'data-machine-events' ); ?></h3>
					<div
						id="venue-map-<?php echo esc_attr( (string) $post_id ); ?>"
						class="data-machine-venue-map"
						data-lat="<?php echo esc_attr( $lat ); ?>"
						data-lon="<?php echo esc_attr( $lon ); ?>"
						data-venue-name="<?php echo esc_attr( $venue ); ?>"
						data-venue-address="<?php echo esc_attr( $address ); ?>"
						data-map-type="<?php echo esc_attr( $map_display_type ); ?>"
					></div>
					<div class="venue-map-fallback">
						<strong><?php echo esc_html( $venue_label ); ?></strong>
						<?php if ( $address ) : ?>
							<span><?php echo esc_html( $address ); ?></span>
						<?php endif; ?>
						<a href="<?php echo esc_url( $openstreetmap_url ); ?>" target="_blank" rel="noopener">
							<?php esc_html_e( 'View venue on OpenStreetMap', 'data-machine-events' ); ?>
						</a>
					</div>
					<div class="venue-map-attribution">
						<small>
							<?php
							printf(
								esc_html__( 'Map data © %s contributors', 'data-machine-events' ),
								'<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>'
							);
							?>
						</small>
					</div>
				</div>
				<?php
			}
		}
	}
	?>
	<?php
	// Issue #830: derivable in-content prose sections (ad-insertion <p> slots).
	// Each section degrades to zero bytes when its data is missing, and the
	// whole render is served from a generation-keyed transient on cache hits.
	echo ProseSections::render(
		(int) $post_id,
		array(
			'venue_term_id' => ( ! is_wp_error( $venue_terms ) && ! empty( $venue_terms[0]->term_id ) ) ? (int) $venue_terms[0]->term_id : 0,
			'venue_data'    => is_array( $venue_data ) ? $venue_data : array(),
			'start_date'    => (string) $start_date,
		)
	); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ProseSections and its extensions provide escaped HTML.
	?>

</div>
