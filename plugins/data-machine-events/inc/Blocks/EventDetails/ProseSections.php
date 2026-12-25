<?php
/**
 * Event Details prose sections (issue #830).
 *
 * Renders venue context and lets integrations supply additional sections.
 * The final HTML, including empty results, is cached against the calendar
 * cache generation so event, term, and venue edits invalidate the output.
 *
 * @package DataMachineEvents\Blocks\EventDetails
 * @since   0.63.0
 */

namespace DataMachineEvents\Blocks\EventDetails;

use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventVisibility;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ProseSections {

	private const CACHE_TTL        = HOUR_IN_SECONDS;
	private const VENUE_PAST_LIMIT = 2;

	/**
	 * Render prose for an event, or return an empty string when no sections render.
	 *
	 * @param int   $post_id Event post ID.
	 * @param array $context Optional pre-resolved venue_term_id, venue_data, and start_date.
	 * @return string Rendered HTML.
	 */
	public static function render( int $post_id, array $context = array() ): string {
		if ( $post_id < 1 || Event_Post_Type::POST_TYPE !== get_post_type( $post_id ) ) {
			return '';
		}

		$generation = CalendarCache::get_generation();
		$scope      = EventVisibility::cache_scope();
		// Partition by readable statuses so an owner's private rows never reach anonymous renders.
		$storage = 'data-machine-events-prose-' . $post_id . '_' . $generation . ( '' === $scope ? '' : '_' . $scope );
		$cached  = get_transient( $storage );
		if ( is_string( $cached ) ) {
			return $cached;
		}

		$context  = self::resolve_context( $post_id, $context, $generation );
		$venue    = self::render_venue( $post_id, $context['venue_term_id'], $context['venue_data'] );
		$sections = '' === $venue ? array() : array( 'venue' => $venue );

		/**
		 * Filter the ordered map of prose section keys to rendered HTML.
		 *
		 * Callbacks must escape their own markup. The map is filtered only on a
		 * cache miss, and the cache is shared by every visitor who can read the same post
		 * statuses, so sections may depend on that but on nothing else about the visitor.
		 * Return an empty string for a section that has nothing to render.
		 *
		 * @param array<string,string> $sections Section HTML keyed by section name.
		 * @param int                  $post_id  Event post ID.
		 * @param array                $context  Includes venue_term_id (int), venue_data (array),
		 *                                       start_date (Y-m-d or ''), and cache_generation (string).
		 */
		$sections = apply_filters( 'data_machine_events_prose_sections', $sections, $post_id, $context );
		$html     = implode( '', $sections );
		if ( '' !== $html ) {
			$html = '<div class="event-details-prose">' . $html . '</div>';
		}

		set_transient( $storage, $html, self::CACHE_TTL );

		return $html;
	}

	/**
	 * Fill the context even when called outside the block renderer.
	 */
	private static function resolve_context( int $post_id, array $context, string $generation ): array {
		$venue_term_id = (int) ( $context['venue_term_id'] ?? 0 );
		$venue_data    = is_array( $context['venue_data'] ?? null ) ? $context['venue_data'] : array();
		$start_date    = (string) ( $context['start_date'] ?? '' );

		if ( $venue_term_id < 1 ) {
			$venue_terms   = get_the_terms( $post_id, 'venue' );
			$venue_term_id = $venue_terms && ! is_wp_error( $venue_terms ) ? (int) $venue_terms[0]->term_id : 0;
		}

		if ( $venue_term_id > 0 && empty( $venue_data ) ) {
			$venue_data = Venue_Taxonomy::get_venue_data( $venue_term_id );
		}

		if ( '' === $start_date ) {
			$dates      = EventDatesTable::get( $post_id );
			$start_date = substr( (string) ( $dates->start_datetime ?? '' ), 0, 10 );
		}

		$context['venue_term_id']    = $venue_term_id;
		$context['venue_data']       = is_array( $venue_data ) ? $venue_data : array();
		$context['start_date']       = $start_date;
		$context['cache_generation'] = $generation;

		return $context;
	}

	/**
	 * Render the venue's location and recent events, when available.
	 */
	private static function render_venue( int $post_id, int $venue_term_id, array $venue_data ): string {
		$venue_name = (string) ( $venue_data['name'] ?? '' );
		if ( '' === $venue_name ) {
			return '';
		}

		$paragraphs = array();
		$city       = trim( (string) ( $venue_data['city'] ?? '' ) );
		$state      = trim( (string) ( $venue_data['state'] ?? '' ) );
		if ( '' !== $city ) {
			$paragraphs[] = sprintf(
				/* translators: 1: venue name, 2: city (and state). */
				__( '%1$s is located in %2$s.', 'data-machine-events' ),
				esc_html( $venue_name ),
				esc_html( '' !== $state ? $city . ', ' . $state : $city )
			);
		}

		$list = self::recent_event_links( $post_id, $venue_term_id );
		if ( '' !== $list ) {
			$paragraphs[] = sprintf(
				/* translators: 1: venue name, 2: linked recent event list. */
				__( 'Recent events at %1$s include %2$s.', 'data-machine-events' ),
				esc_html( $venue_name ),
				$list
			);
		}

		if ( empty( $paragraphs ) ) {
			return '';
		}

		$heading = sprintf(
			/* translators: %s: venue name. */
			__( 'About %s', 'data-machine-events' ),
			$venue_name
		);
		$html  = '<section class="event-prose-section event-prose--venue-context">';
		$html .= '<h2 class="event-prose-heading">' . esc_html( $heading ) . '</h2>';
		foreach ( $paragraphs as $paragraph ) {
			$html .= '<p>' . wp_kses_post( $paragraph ) . '</p>';
		}

		return $html . '</section>';
	}

	/**
	 * Query at most two recent events at the venue and link to rows the visitor can read.
	 */
	private static function recent_event_links( int $post_id, int $venue_term_id ): string {
		if ( $venue_term_id < 1 || ! function_exists( 'data_machine_events_query_events' ) ) {
			return '';
		}

		$result = data_machine_events_query_events(
			array(
				'scope'       => 'past',
				'tax_filters' => array( 'venue' => array( $venue_term_id ) ),
				'exclude'     => array( $post_id ),
				'per_page'    => self::VENUE_PAST_LIMIT,
				'fields'      => 'ids',
				'order'       => 'DESC',
				'status'      => EventVisibility::readable_status_arg(),
			)
		);

		$links    = array();
		$statuses = EventVisibility::readable_statuses();
		foreach ( $result['posts'] ?? array() as $event_id ) {
			$post = get_post( (int) $event_id );
			if ( ! $post instanceof \WP_Post || ! in_array( $post->post_status, $statuses, true ) ) {
				continue;
			}

			$title     = get_the_title( $post );
			$permalink = get_permalink( $post );
			$dates     = EventDatesTable::get( (int) $event_id );
			if ( '' === $title || ! $permalink || empty( $dates->start_datetime ) ) {
				continue;
			}

			$date    = date_i18n( get_option( 'date_format' ), strtotime( (string) $dates->start_datetime ) );
			$links[] = '<a href="' . esc_url( $permalink ) . '">' . esc_html( $title ) . '</a> (' . esc_html( $date ) . ')';
		}

		return implode( ' ' . __( 'and', 'data-machine-events' ) . ' ', $links );
	}
}
