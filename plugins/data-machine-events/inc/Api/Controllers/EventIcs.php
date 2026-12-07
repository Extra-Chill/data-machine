<?php
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
/**
 * EventIcs REST controller.
 *
 * Serves a single event as an iCalendar (.ics) download. This endpoint
 * EXPECTS to be hit as a top-level browser navigation (the "Apple Calendar /
 * Download (.ics)" item in the Add-to-Calendar dropdown is a plain `<a download>`
 * link). The BrowserNavigationGuard pattern used by /events/calendar does
 * NOT apply here.
 *
 * Returns raw `text/calendar` (not JSON), so we short-circuit the REST
 * serializer via `rest_pre_serve_request`.
 *
 * @package DataMachineEvents\Api\Controllers
 * @since   0.40.0
 */

namespace DataMachineEvents\Api\Controllers;

defined( 'ABSPATH' ) || exit;

use DataMachineEvents\EventActions\IcsBuilder;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

class EventIcs {

	/**
	 * GET /datamachine/v1/events/{id}/ics
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function download( WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'id' );
		if ( $post_id <= 0 ) {
			return new WP_Error(
				'invalid_event_id',
				__( 'Invalid event ID.', 'data-machine-events' ),
				array( 'status' => 404 )
			);
		}

		$post = get_post( $post_id );
		// Private events download only for callers who may read them.
		if ( ! $post || ! ( 'publish' === $post->post_status || ( 'private' === $post->post_status && current_user_can( 'read_post', $post_id ) ) ) ) {
			return new WP_Error(
				'event_not_found',
				__( 'Event not found.', 'data-machine-events' ),
				array( 'status' => 404 )
			);
		}

		if ( defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) && DATA_MACHINE_EVENTS_POST_TYPE !== $post->post_type ) {
			return new WP_Error(
				'event_not_found',
				__( 'Event not found.', 'data-machine-events' ),
				array( 'status' => 404 )
			);
		}

		$body = IcsBuilder::build( $post_id );
		if ( '' === $body ) {
			return new WP_Error(
				'event_ics_unavailable',
				__( 'Could not build .ics for this event.', 'data-machine-events' ),
				array( 'status' => 404 )
			);
		}

		$slug          = $post->post_name ? $post->post_name : ( 'event-' . $post_id );
		$filename      = sanitize_file_name( $slug . '.ics' );
		$cache_control = self::cache_control( $post );

		// Short-circuit the JSON serializer: emit text/calendar directly.
		add_filter(
			'rest_pre_serve_request',
			static function ( $served, $response ) use ( $body, $filename, $cache_control ) {
				if ( $served ) {
					return $served;
				}
				if ( ! headers_sent() ) {
					header( 'Content-Type: text/calendar; charset=utf-8' );
					header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
					header( 'Cache-Control: ' . $cache_control );
				}
				echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				return true;
			},
			10,
			2
		);

		// The body of this response is ignored because the filter above
		// already echoed the real payload; it just needs to be a 200.
		return new WP_REST_Response( null, 200 );
	}

	/**
	 * Cache-Control for an event's calendar file.
	 *
	 * A private event's file must never land in a shared cache.
	 *
	 * @param \WP_Post $post Event post.
	 * @return string Cache-Control header value.
	 */
	public static function cache_control( \WP_Post $post ): string {
		return 'publish' === $post->post_status ? 'public, max-age=300' : 'private, no-store';
	}
}
