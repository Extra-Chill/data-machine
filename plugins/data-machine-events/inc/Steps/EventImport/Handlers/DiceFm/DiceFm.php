<?php
/**
 * Dice.fm Event Import Handler
 *
 * Integrates with Dice.fm API for event imports using Data Machine's
 * single-item processing model with deduplication tracking.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\DiceFm
 * @since 1.0.0
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\DiceFm;

use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler;
use DataMachine\Core\Steps\HandlerRegistrationTrait;

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dice.fm API event import handler with batch processing.
 *
 * Returns all eligible events as raw arrays for batch fan-out.
 */
class DiceFm extends EventImportHandler {

	use HandlerRegistrationTrait;

	const API_URL = 'https://partners-endpoint.dice.fm/api/v2/events';

	/** Events requested per Dice partner API page. */
	const PAGE_SIZE = 100;

	/** Hard ceiling on pages fetched per run (London needs about 54). */
	const MAX_PAGES = 80;

	/** Default horizon in days; events starting later are not fetched. 0 = no horizon. */
	const DEFAULT_HORIZON_DAYS = 365;

	/**
	 * Bound the default child-job fan-out from one city flow run. Every Dice
	 * item goes through an AI step, so a large first backfill must drain over
	 * several runs, nearest dates first.
	 */
	const DEFAULT_MAX_ITEMS = 100;

	public function __construct() {
		parent::__construct( 'dice_fm' );

		self::registerHandler(
			'dice_fm',
			'event_import',
			self::class,
			__( 'Dice.fm Events', 'data-machine-events' ),
			__( 'Import events from Dice.fm API with venue data', 'data-machine-events' ),
			true,
			DiceFmAuth::class,
			DiceFmSettings::class,
			null
		);
	}

	protected function getSourceInventoryCapabilities(): array {
		return array(
			'stable_ids'            => true,
			'supports_query_shards' => true,
			'bounded_by'            => array( 'city', 'country' ),
			'pagination'            => 'page',
			'max_pages'             => self::MAX_PAGES,
		);
	}

	/**
	 * Keep one Dice run from creating an unbounded child-job batch.
	 */
	protected function getDefaultMaxItems(): int {
		return self::DEFAULT_MAX_ITEMS;
	}

	/**
	 * Execute Dice FM event import with flat parameter structure
	 */
	protected function executeFetch( array $config, ExecutionContext $context ): array {
		$context->log( 'info', 'DiceFm: Starting event import' );

		// Get API configuration from Data Machine auth system
		$auth = $this->getAuthProvider( 'dice_fm' );
		if ( ! $auth || ! method_exists( $auth, 'get_account' ) ) {
			$context->log( 'error', 'DiceFm: Authentication provider not found' );
			return array();
		}

		$api_config = $auth->get_account();
		if ( empty( $api_config['api_key'] ) ) {
			$context->log( 'error', 'DiceFm: API key not configured' );
			return array();
		}

		// Get required city parameter
		$city = isset( $config['city'] ) ? trim( $config['city'] ) : '';
		if ( empty( $city ) ) {
			$context->log( 'error', 'DiceFm: No city specified for search', $config );
			return array();
		}

		// Get optional country filter (defaults to United States)
		$country = isset( $config['country'] ) ? trim( $config['country'] ) : 'United States';

		// Build configuration
		$partner_id = ! empty( $api_config['partner_id'] ) ? trim( $api_config['partner_id'] ) : '';

		// Fetch events from API
		$horizon_days = isset( $config['horizon_days'] ) && '' !== $config['horizon_days'] ? absint( $config['horizon_days'] ) : self::DEFAULT_HORIZON_DAYS;
		$raw_events   = $this->fetch_dice_fm_events( $api_config['api_key'], $city, $partner_id, $context, $horizon_days );
		if ( empty( $raw_events ) ) {
			$context->log( 'info', 'DiceFm: No events found from API' );
			return array();
		}

		$context->log(
			'info',
			'DiceFm: Processing events',
			array( 'raw_events_available' => count( $raw_events ) )
		);

		$eligible_items  = array();
		$country_skipped = 0;

		foreach ( $raw_events as $raw_event ) {
			$standardized_event = $this->applyVenueSourceAliases( $this->convert_dice_fm_event( $raw_event ) );

			// Filter by country — Dice.fm returns events from all countries matching the city name.
			// e.g. "Manchester" returns Manchester UK + Manchester NH.
			if ( ! empty( $country ) && ! empty( $standardized_event['venueCountry'] ) ) {
				if ( strcasecmp( $standardized_event['venueCountry'], $country ) !== 0 ) {
					++$country_skipped;
					continue;
				}
			}

			if ( empty( $standardized_event['title'] ) ) {
				continue;
			}

			if ( $this->shouldSkipEventTitle( $standardized_event['title'] ) ) {
				continue;
			}

			$search_text = $standardized_event['title'] . ' ' . ( $standardized_event['description'] ?? '' );

			if ( ! $this->applyKeywordSearch( $search_text, $config['search'] ?? '' ) ) {
				continue;
			}

			if ( $this->applyExcludeKeywords( $search_text, $config['exclude_keywords'] ?? '' ) ) {
				continue;
			}

			$source_identity  = \DataMachineEvents\Utilities\EventSourceIdentity::resolve( $standardized_event, $context );
			$event_identifier = $source_identity['event_identifier'];

			$context->log(
				'info',
				'DiceFm: Found eligible event',
				array(
					'title' => $standardized_event['title'],
					'date'  => $standardized_event['startDate'],
					'venue' => $standardized_event['venue'],
				)
			);

			$venue_metadata = $this->extractVenueMetadata( $standardized_event );
			$engine_data    = $this->buildEventEngineData( $standardized_event, $venue_metadata );
			$this->stripVenueMetadataFromEvent( $standardized_event );

			$eligible_items[] = array(
				'title'    => $standardized_event['title'],
				'content'  => wp_json_encode(
					array(
						'event'          => $standardized_event,
						'venue_metadata' => $venue_metadata,
						'import_source'  => 'dice_fm',
					),
					JSON_PRETTY_PRINT
				),
				'metadata' => array(
					'source_type'      => 'dice_fm',
					'pipeline_id'      => $context->getPipelineId(),
					'flow_id'          => $context->getFlowId(),
					'original_title'   => $standardized_event['title'],
					'event_identifier' => $event_identifier,
					'item_identifier'  => $source_identity['item_identifier'],
					'import_timestamp' => time(),
					'_engine_data'     => $engine_data,
				),
			);
		}

		if ( $country_skipped > 0 ) {
			$context->log(
				'info',
				sprintf( 'DiceFm: Skipped %d events from wrong country (expected: %s)', $country_skipped, $country )
			);
		}

		if ( empty( $eligible_items ) ) {
			$context->log(
				'info',
				'DiceFm: No eligible events found',
				array( 'raw_events_checked' => count( $raw_events ) )
			);
			return array();
		}

		// Nearest dates first, so the per-run max_items bound (applied after
		// processed-item skips) drains a backlog from the soonest shows out.
		usort(
			$eligible_items,
			static function ( array $a, array $b ): int {
				$a_event = $a['metadata']['_engine_data'];
				$b_event = $b['metadata']['_engine_data'];
				return strcmp(
					( $a_event['startDate'] ?? '' ) . ' ' . ( $a_event['startTime'] ?? '' ),
					( $b_event['startDate'] ?? '' ) . ' ' . ( $b_event['startTime'] ?? '' )
				);
			}
		);

		$context->log(
			'info',
			sprintf( 'DiceFm: Found %d eligible events', count( $eligible_items ) ),
			array( 'raw_events_checked' => count( $raw_events ) )
		);

		return array( 'items' => $eligible_items );
	}

	/**
	 * Fetch every page of upcoming Dice.fm events for a city.
	 *
	 * Follows `links.next` by incrementing `page[number]` until the API
	 * reports no next page, the horizon is passed, or MAX_PAGES is hit.
	 *
	 * @param string           $api_key      Partner API key.
	 * @param string           $city         City filter.
	 * @param string           $partner_id   Optional partner ID.
	 * @param ExecutionContext $context      Execution context for logging.
	 * @param int              $horizon_days Days ahead to fetch; 0 = no horizon.
	 * @return array Raw Dice events across all fetched pages.
	 */
	private function fetch_dice_fm_events( $api_key, $city, $partner_id, ExecutionContext $context, int $horizon_days = self::DEFAULT_HORIZON_DAYS ): array {
		$headers = array(
			'Accept'    => 'application/json',
			'x-api-key' => $api_key,
		);

		if ( ! empty( $partner_id ) ) {
			$headers['X-Partner-Id'] = trim( $partner_id );
		}

		$horizon_ts    = $horizon_days > 0 ? time() + $horizon_days * DAY_IN_SECONDS : 0;
		$events        = array();
		$page_number   = 1;
		$pages_fetched = 0;
		$past_horizon  = 0;

		do {
			$url = add_query_arg(
				array(
					'page[size]'       => self::PAGE_SIZE,
					'page[number]'     => $page_number,
					'types'            => 'linkout,event',
					'filter[cities][]' => $city,
				),
				self::API_URL
			);

			$page = $this->fetch_dice_fm_page( $url, $headers, $context );
			if ( null === $page ) {
				if ( $page_number > 1 ) {
					$context->log(
						'warning',
						'DiceFm: Pagination stopped by a failed page; keeping events fetched so far',
						array(
							'page'           => $page_number,
							'events_fetched' => count( $events ),
						)
					);
				}
				break;
			}
			++$pages_fetched;

			$reached_horizon = false;
			foreach ( $page['data'] as $event ) {
				if ( $horizon_ts > 0 ) {
					$start = is_array( $event ) ? strtotime( (string) ( $event['date'] ?? '' ) ) : false;
					if ( false !== $start && $start > $horizon_ts ) {
						++$past_horizon;
						$reached_horizon = true;
						continue;
					}
				}
				$events[] = $event;
			}

			$has_next = ! empty( $page['links']['next'] ) && ! empty( $page['data'] );

			// Dice sorts by date, so once a page crosses the horizon every later
			// page is past it too.
			if ( $reached_horizon && $has_next ) {
				$context->log(
					'info',
					'DiceFm: Stopped pagination at configured horizon',
					array(
						'horizon_days'   => $horizon_days,
						'pages_fetched'  => $pages_fetched,
						'events_fetched' => count( $events ),
					)
				);
				break;
			}

			if ( $has_next && $page_number >= self::MAX_PAGES ) {
				$context->log(
					'warning',
					'DiceFm: Query exceeds pagination cap; events will be truncated',
					array(
						'max_pages'      => self::MAX_PAGES,
						'page_size'      => self::PAGE_SIZE,
						'events_fetched' => count( $events ),
						'city'           => $city,
					)
				);
				break;
			}

			++$page_number;
		} while ( $has_next );

		$context->log(
			'info',
			'DiceFm: Pagination complete',
			array(
				'pages_fetched'         => $pages_fetched,
				'events_fetched'        => count( $events ),
				'skipped_after_horizon' => $past_horizon,
			)
		);

		return $events;
	}

	/**
	 * Fetch and decode one Dice.fm API page.
	 *
	 * @param string           $url     Fully built page URL.
	 * @param array            $headers Request headers.
	 * @param ExecutionContext $context Execution context for logging.
	 * @return array|null Decoded body with a `data` list, or null on failure.
	 */
	private function fetch_dice_fm_page( string $url, array $headers, ExecutionContext $context ): ?array {
		$result = $this->httpGet(
			$url,
			array(
				'headers' => $headers,
				'timeout' => 30,
			)
		);

		if ( ! $result['success'] ) {
			$context->log( 'error', 'DiceFm: API request failed', array( 'error' => $result['error'] ?? 'Unknown error' ) );
			return null;
		}

		$response_code = $result['status_code'];
		if ( 200 !== $response_code ) {
			$context->log( 'error', 'DiceFm: API returned status ' . $response_code );
			return null;
		}

		$data = json_decode( $result['data'], true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			$context->log( 'error', 'DiceFm: Invalid JSON response from API' );
			return null;
		}

		if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
			$context->log( 'error', 'DiceFm: No events data in response' );
			return null;
		}

		return $data;
	}

	/**
	 * Convert Dice.fm event format to Event Details schema
	 *
	 * @param array $event Raw Dice.fm event data
	 * @return array Standardized event data
	 */
	private function convert_dice_fm_event( $event ) {
		$venue_data = $this->extract_venue_data( $event );
		$timezone   = $event['timezone'] ?? '';
		$price      = $this->extractPrice( $event );

		$start_parsed = $this->parseDateTimeUtc( $event['date'] ?? '', $timezone );
		$end_parsed   = $this->parseDateTimeUtc( $event['date_end'] ?? '', $timezone );

		return array(
			'source_item_id'   => trim( (string) ( $event['id'] ?? $event['_id'] ?? '' ) ),
			'title'            => sanitize_text_field( $event['name'] ?? '' ),
			'startDate'        => $start_parsed['date'],
			'endDate'          => $end_parsed['date'],
			'startTime'        => $start_parsed['time'],
			'endTime'          => $end_parsed['time'],
			'venue'            => sanitize_text_field( $venue_data['venue_name'] ),
			'artist'           => '',
			'price'            => $price,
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
	 * Extract and format Dice.fm event pricing.
	 *
	 * Supports both top-level cent amount (`price`) and per-ticket pricing
	 * (`ticket_types[].price`).
	 *
	 * @param array $event Raw Dice.fm event data.
	 * @return string Formatted price string for event-details block.
	 */
	private function extractPrice( array $event ): string {
		$currency = strtoupper( trim( (string) ( $event['currency'] ?? 'USD' ) ) );

		if ( isset( $event['price'] ) && is_numeric( $event['price'] ) ) {
			$top_level_price = (float) $event['price'] / 100;
			return $this->formatStructuredPrice( $top_level_price, $top_level_price, $currency );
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
			return $this->formatStructuredPrice( min( $face_values ), max( $face_values ), $currency );
		}

		if ( ! empty( $total_values ) ) {
			return $this->formatStructuredPrice( min( $total_values ), max( $total_values ), $currency );
		}

		return '';
	}

	/**
	 * Extract venue data from Dice.fm event
	 *
	 * @param array $event Raw event data
	 * @return array Venue data with all location fields
	 */
	private function extract_venue_data( $event ) {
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
		if ( ! empty( $location ) ) {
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
