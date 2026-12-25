<?php
/**
 * Dice.fm partner API client.
 *
 * Request, paging and event conversion shared by the DiceFm handler (site
 * credentials, city filter) and the universal scraper's Dice event list
 * widget support (credentials and filters published in the page).
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\DiceFm
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\DiceFm;

use DataMachine\Core\HttpClient;
use DataMachineEvents\Core\DateTimeParser;
use DataMachineEvents\Core\Fetch\ProbeLimits;
use DataMachineEvents\Core\PriceFormatter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches and normalizes events from the Dice.fm partner API.
 */
class DicePartnerApi {

	public const ENDPOINT = 'https://partners-endpoint.dice.fm/api/v2/events';

	/** Events requested per API page. */
	public const PAGE_SIZE = 100;

	/** Filter names the API accepts as `filter[<name>][]`. */
	public const FILTERS = array( 'venues', 'promoters', 'cities', 'tags' );

	private const TIMEOUT = 30;

	/**
	 * Logger with the ExecutionContext::log() signature.
	 *
	 * @var callable(string, string, array): void
	 */
	private $log;

	/**
	 * @param string   $api_key       Partner API key. Never logged.
	 * @param string   $partner_id    Optional partner ID ('' to omit the header).
	 * @param callable $log           Logger: (level, message, context).
	 * @param string   $label         Log message prefix.
	 * @param string   $http_context  HttpClient context label.
	 * @param string   $failure_level Log level for failed or malformed responses.
	 */
	public function __construct(
		private string $api_key,
		private string $partner_id,
		callable $log,
		private string $label,
		private string $http_context,
		private string $failure_level = 'error'
	) {
		$this->log = $log;
	}

	/**
	 * Fetch every upcoming event matching the filters.
	 *
	 * Follows `links.next` by incrementing `page[number]` until the API stops
	 * returning a next link, the page cap is reached, a probe deadline passes,
	 * or (when a horizon is configured) the date-sorted results move past the
	 * horizon. A failed page keeps the events from earlier pages.
	 *
	 * @param array<string, string[]> $filters      Filter values keyed by self::FILTERS names.
	 * @param int                     $max_pages    Hard ceiling on pages fetched.
	 * @param int                     $horizon_days Only fetch events starting within this many days (0 = no horizon).
	 * @param array                   $log_context  Context added to paging log entries.
	 * @return array{events: array<int, array>, pages: int} Raw Dice events and the number of requests made.
	 */
	public function fetchEvents( array $filters, int $max_pages, int $horizon_days = 0, array $log_context = array() ): array {
		$horizon_ts = $horizon_days > 0 ? time() + ( $horizon_days * DAY_IN_SECONDS ) : 0;
		$events     = array();
		$page       = 1;
		$requested  = 0;
		$fetched    = 0;

		do {
			if ( ProbeLimits::deadlinePassed() ) {
				$this->log( 'info', 'Probe deadline passed, ending pagination', $log_context + array( 'page' => $page ) );
				break;
			}

			++$requested;
			$data = $this->requestPage( self::buildUrl( $filters, $page ), $page );
			if ( null === $data ) {
				// Keep whatever earlier pages returned; later runs pick up the rest.
				break;
			}

			++$fetched;
			$page_events = $data['data'];
			$has_next    = ! empty( $data['links']['next'] ) && ! empty( $page_events );

			$past_horizon = false;
			foreach ( $page_events as $event ) {
				if ( ! is_array( $event ) ) {
					continue;
				}
				if ( $horizon_ts > 0 && ! empty( $event['date'] ) ) {
					$event_ts = strtotime( (string) $event['date'] );
					if ( false !== $event_ts && $event_ts > $horizon_ts ) {
						$past_horizon = true;
						continue;
					}
				}
				$events[] = $event;
			}

			if ( $past_horizon && $has_next ) {
				// Dice sorts by date, so every later page is past the horizon too.
				$this->log(
					'info',
					'Pagination stopped at configured horizon',
					$log_context + array(
						'pages'        => $page,
						'horizon_days' => $horizon_days,
					)
				);
				break;
			}

			if ( $has_next && $page >= $max_pages ) {
				$this->log(
					'warning',
					'Query exceeds pagination cap; events will be truncated',
					$log_context + array(
						'pages_fetched' => $page,
						'max_pages'     => $max_pages,
						'events'        => count( $events ),
					)
				);
				break;
			}

			++$page;
		} while ( $has_next );

		$this->log(
			'info',
			'Pagination complete',
			$log_context + array(
				'pages'  => $fetched,
				'events' => count( $events ),
			)
		);

		return array(
			'events' => $events,
			'pages'  => $requested,
		);
	}

	/**
	 * Build the request URL for one page.
	 *
	 * Assembled by hand because add_query_arg() cannot repeat a `filter[x][]` key.
	 *
	 * @param array<string, string[]> $filters Filter values keyed by self::FILTERS names.
	 * @param int                     $page    1-based page number.
	 */
	private static function buildUrl( array $filters, int $page ): string {
		$query = array(
			'page[size]=' . self::PAGE_SIZE,
			'page[number]=' . $page,
			'types=linkout,event',
		);
		foreach ( self::FILTERS as $name ) {
			foreach ( $filters[ $name ] ?? array() as $value ) {
				$query[] = 'filter[' . $name . '][]=' . rawurlencode( $value );
			}
		}

		return self::ENDPOINT . '?' . implode( '&', $query );
	}

	/**
	 * Request and decode one API page.
	 *
	 * @return array|null Decoded body with a `data` list, or null on failure.
	 */
	private function requestPage( string $url, int $page ): ?array {
		$headers = array( 'Accept' => 'application/json' );
		if ( '' !== $this->partner_id ) {
			$headers['X-Partner-Id'] = $this->partner_id;
		}

		// HttpClient logs its request headers when a connection fails and does
		// not redact x-api-key, so the key is attached below that layer.
		$add_key = function ( $args, $request_url ) use ( $url ) {
			if ( $request_url === $url ) {
				$args['headers']['x-api-key'] = $this->api_key;
			}
			return $args;
		};

		$remaining = ProbeLimits::remaining();
		add_filter( 'http_request_args', $add_key, 10, 2 );
		try {
			$result = HttpClient::get(
				$url,
				array(
					'headers'                   => $headers,
					'timeout'                   => null === $remaining ? self::TIMEOUT : max( 1, min( self::TIMEOUT, (int) ceil( $remaining ) ) ),
					'context'                   => $this->http_context,
					// An auth error body may echo the key.
					'log_response_body_preview' => false,
				)
			);
		} finally {
			remove_filter( 'http_request_args', $add_key, 10 );
		}

		if ( ! $result['success'] ) {
			$this->log(
				$this->failure_level,
				'API request failed',
				array(
					'error' => str_replace( $this->api_key, '[redacted]', (string) $result['error'] ),
					'page'  => $page,
				)
			);
			return null;
		}

		if ( 200 !== $result['status_code'] ) {
			$this->log( $this->failure_level, 'API returned status ' . $result['status_code'], array( 'page' => $page ) );
			return null;
		}

		$data = json_decode( $result['data'], true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			$this->log( $this->failure_level, 'Invalid JSON response from API', array( 'page' => $page ) );
			return null;
		}

		if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
			$this->log( $this->failure_level, 'No events data in response', array( 'page' => $page ) );
			return null;
		}

		return $data;
	}

	private function log( string $level, string $message, array $context ): void {
		( $this->log )( $level, $this->label . ': ' . $message, $context );
	}

	/**
	 * Convert a raw Dice event to the Event Details schema.
	 *
	 * Dice sends UTC instants plus the event's IANA timezone; dates and times
	 * are returned in that timezone.
	 *
	 * @param array $event Raw Dice event.
	 * @return array Standardized event data.
	 */
	public static function convertEvent( array $event ): array {
		$venue_data = self::extractVenueData( $event );
		$timezone   = (string) ( $event['timezone'] ?? '' );

		$start_parsed = DateTimeParser::parseUtc( (string) ( $event['date'] ?? '' ), $timezone );
		$end_parsed   = DateTimeParser::parseUtc( (string) ( $event['date_end'] ?? '' ), $timezone );

		return array(
			'source_item_id'   => trim( (string) ( $event['id'] ?? $event['_id'] ?? '' ) ),
			'title'            => sanitize_text_field( $event['name'] ?? '' ),
			'startDate'        => $start_parsed['date'],
			'endDate'          => $end_parsed['date'],
			'startTime'        => $start_parsed['time'],
			'endTime'          => $end_parsed['time'],
			'venue'            => sanitize_text_field( $venue_data['venue_name'] ),
			'performers'       => array(),
			'price'            => self::extractPrice( $event ),
			'ticketUrl'        => esc_url_raw( $event['url'] ?? '' ),
			'source_url'       => esc_url_raw( $event['url'] ?? '' ),
			'description'      => wp_kses_post( $event['description'] ?? '' ),
			'venueAddress'     => sanitize_text_field( $venue_data['venue_address'] ),
			'venueCity'        => sanitize_text_field( $venue_data['venue_city'] ),
			'venueState'       => sanitize_text_field( $venue_data['venue_state'] ),
			'venueZip'         => sanitize_text_field( $venue_data['venue_zip'] ),
			'venueCountry'     => sanitize_text_field( $venue_data['venue_country'] ),
			'venueCoordinates' => sanitize_text_field( $venue_data['venue_coordinates'] ),
			'venueTimezone'    => sanitize_text_field( $timezone ),
		);
	}

	/**
	 * Extract and format event pricing.
	 *
	 * Supports both top-level cent amount (`price`) and per-ticket pricing
	 * (`ticket_types[].price`).
	 *
	 * @param array $event Raw Dice event.
	 * @return string Formatted price string for event-details block.
	 */
	private static function extractPrice( array $event ): string {
		$currency = strtoupper( trim( (string) ( $event['currency'] ?? 'USD' ) ) );

		if ( isset( $event['price'] ) && is_numeric( $event['price'] ) ) {
			$top_level_price = (float) $event['price'] / 100;
			return PriceFormatter::formatStructured( $top_level_price, $top_level_price, $currency );
		}

		$ticket_types = $event['ticket_types'] ?? array();
		if ( ! is_array( $ticket_types ) || empty( $ticket_types ) ) {
			return '';
		}

		$face_values  = array();
		$total_values = array();

		foreach ( $ticket_types as $ticket_type ) {
			if ( ! is_array( $ticket_type ) || empty( $ticket_type['price'] ) || ! is_array( $ticket_type['price'] ) ) {
				continue;
			}

			$price_data = $ticket_type['price'];

			if ( isset( $price_data['face_value'] ) && is_numeric( $price_data['face_value'] ) ) {
				$face_values[] = (float) $price_data['face_value'] / 100;
			}

			if ( isset( $price_data['total'] ) && is_numeric( $price_data['total'] ) ) {
				$total_values[] = (float) $price_data['total'] / 100;
			}
		}

		if ( ! empty( $face_values ) ) {
			return PriceFormatter::formatStructured( min( $face_values ), max( $face_values ), $currency );
		}

		if ( ! empty( $total_values ) ) {
			return PriceFormatter::formatStructured( min( $total_values ), max( $total_values ), $currency );
		}

		return '';
	}

	/**
	 * Extract venue data from a raw Dice event.
	 *
	 * @param array $event Raw Dice event.
	 * @return array Venue data with all location fields.
	 */
	private static function extractVenueData( array $event ): array {
		$venue_data = array(
			'venue_name'        => '',
			'venue_address'     => '',
			'venue_city'        => '',
			'venue_state'       => '',
			'venue_zip'         => '',
			'venue_country'     => '',
			'venue_coordinates' => '',
		);

		if ( ! empty( $event['venue'] ) ) {
			$venue_data['venue_name'] = $event['venue'];
		} elseif ( ! empty( $event['venues'] ) && is_array( $event['venues'] ) && ! empty( $event['venues'][0]['name'] ) ) {
			$venue_data['venue_name'] = $event['venues'][0]['name'];
		}

		$location = $event['location'] ?? array();
		if ( ! empty( $location ) && is_array( $location ) ) {
			$venue_data['venue_address'] = $location['street'] ?? '';
			$venue_data['venue_city']    = $location['city'] ?? '';
			$venue_data['venue_state']   = $location['state'] ?? '';
			$venue_data['venue_zip']     = $location['zip'] ?? '';
			$venue_data['venue_country'] = $location['country'] ?? '';

			if ( ! empty( $location['lat'] ) && ! empty( $location['lng'] ) ) {
				$venue_data['venue_coordinates'] = $location['lat'] . ',' . $location['lng'];
			}
		}

		return $venue_data;
	}
}
