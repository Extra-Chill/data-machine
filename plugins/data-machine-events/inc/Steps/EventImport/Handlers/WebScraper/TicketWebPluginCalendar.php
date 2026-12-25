<?php
/**
 * TicketWeb "Event Discovery" plugin calendar view (admin-ajax source).
 *
 * The TicketWeb/Ticketmaster WordPress plugin's calendar view renders an
 * empty FullCalendar container (`.tw-plugin-calendar`) and loads events
 * client-side. Its inline script POSTs to the site's own admin-ajax:
 *
 *     jQuery.ajax({ type: 'POST', url: 'https://venue/wp-admin/admin-ajax.php',
 *         data: { action: 'get_events_for_calendar', nonce: '22d43364f0',
 *                 start: start_date, end: end_date, params: '{"id":...}', ... } });
 *
 * This helper discovers that config in the page HTML and builds the same
 * public front-end request for a forward window. The response is normalized
 * by TicketWebPluginExtractor::extractCalendarResponse().
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Discovers and requests the tw-plugin calendar admin-ajax feed.
 */
class TicketWebPluginCalendar {

	public const ACTION = 'get_events_for_calendar';

	/**
	 * Forward window requested from the calendar endpoint, in days.
	 */
	public const WINDOW_DAYS = 90;

	/**
	 * Find the inline get_events_for_calendar config.
	 *
	 * @param string $html     Page HTML.
	 * @param string $page_url URL the HTML was fetched from.
	 * @return array{ajax_url: string, nonce: string, params: string}|null
	 */
	public static function discover( string $html, string $page_url ): ?array {
		$pos = '' === $html ? false : strpos( $html, self::ACTION );
		if ( false === $pos ) {
			return null;
		}

		// The URL precedes the data block; nonce and params follow the action.
		$before = substr( $html, max( 0, $pos - 2000 ), min( $pos, 2000 ) );
		$after  = substr( $html, $pos, 30000 );

		if ( ! preg_match_all( '/\burl\s*:\s*([\'"])([^\'"]*admin-ajax\.php[^\'"]*)\1/', $before, $urls ) ) {
			return null;
		}
		$last_url = end( $urls[2] );
		if ( false === $last_url ) {
			return null;
		}
		$ajax_url = AdvertisedCalendarFeed::resolve( stripslashes( $last_url ), $page_url );
		if ( null === $ajax_url ) {
			return null;
		}

		if ( ! preg_match( '/\bnonce\s*:\s*([\'"])([A-Za-z0-9_-]+)\1/', $after, $nonce ) ) {
			return null;
		}

		// Quoted JS string, allowing escaped characters inside.
		if ( ! preg_match( '/\bparams\s*:\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/s', $after, $params ) ) {
			return null;
		}
		$params_json = '' !== $params[1] ? $params[1] : ( $params[2] ?? '' );
		if ( '' === $params_json ) {
			return null;
		}

		return array(
			'ajax_url' => $ajax_url,
			'nonce'    => $nonce[2],
			'params'   => $params_json,
		);
	}

	/**
	 * POST body for a forward window, mirroring the plugin's own request.
	 *
	 * The params JSON string is sent verbatim, exactly as embedded in the page.
	 *
	 * @param array                   $config Config from discover().
	 * @param \DateTimeImmutable|null $now    Window start (defaults to today, site timezone).
	 * @return array<string, string>
	 */
	public static function requestBody( array $config, ?\DateTimeImmutable $now = null ): array {
		$start = $now ?? new \DateTimeImmutable( 'now', wp_timezone() );

		return array(
			'action'   => self::ACTION,
			'nonce'    => (string) $config['nonce'],
			'start'    => $start->format( 'Y-m-d' ),
			'end'      => $start->modify( '+' . self::WINDOW_DAYS . ' days' )->format( 'Y-m-d' ),
			'params'   => (string) $config['params'],
			'calcount' => '1',
		);
	}

	/**
	 * Request the calendar feed.
	 *
	 * @param array  $config   Config from discover().
	 * @param string $page_url Calendar page URL (sent as Referer).
	 * @return array|null Decoded JSON response, or null on failure/error payload.
	 */
	public static function fetch( array $config, string $page_url ): ?array {
		if ( ! class_exists( '\\DataMachine\\Core\\HttpClient' ) ) {
			return null;
		}

		$result = \DataMachine\Core\HttpClient::post(
			$config['ajax_url'],
			array(
				'timeout'      => 30,
				// Browser user agent, with the XHR header profile the plugin's own
				// jQuery request sends (not a navigation).
				'browser_mode' => true,
				'headers'      => array(
					'Accept'           => 'application/json, text/javascript, */*; q=0.01',
					'X-Requested-With' => 'XMLHttpRequest',
					'Referer'          => $page_url,
					'Sec-Fetch-Dest'   => 'empty',
					'Sec-Fetch-Mode'   => 'cors',
					'Sec-Fetch-Site'   => 'same-origin',
				),
				'body'         => self::requestBody( $config ),
				'context'      => 'Universal Web Scraper (TicketWeb calendar)',
			)
		);

		if ( empty( $result['success'] ) ) {
			return null;
		}

		return self::decodeResponse( (string) ( $result['data'] ?? '' ) );
	}

	/**
	 * Decode a get_events_for_calendar response body.
	 *
	 * @param string $body Response body.
	 * @return array|null Decoded payload, or null when not a usable event payload.
	 */
	public static function decodeResponse( string $body ): ?array {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! empty( $data['error'] ) ) {
			return null;
		}
		if ( empty( $data['events'] ) && empty( $data['mobile_events'] ) ) {
			return null;
		}

		return $data;
	}
}
