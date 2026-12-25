<?php
/**
 * Resident Advisor Event Import Handler
 *
 * Imports electronic events from Resident Advisor (ra.co) through the public,
 * unauthenticated GraphQL endpoint (`https://ra.co/graphql`) that RA's own
 * listing pages call. RA's HTML pages sit behind a DataDome challenge, but the
 * GraphQL endpoint answers plain JSON POSTs without login or cookies.
 *
 * Listings are fetched per RA area inside a bounded date window, paginated by
 * page number, with a polite pause between requests. HTTP 429 backs off
 * (respecting Retry-After) a bounded number of times; HTTP 403 (DataDome) stops
 * immediately. Both record the block reason in run metrics.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\ResidentAdvisor
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\ResidentAdvisor;

use DataMachine\Core\ExecutionContext;
use DataMachine\Core\RunMetrics;
use DataMachine\Core\Steps\HandlerRegistrationTrait;
use DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler;
use DataMachineEvents\Utilities\EventSourceIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resident Advisor GraphQL event import handler.
 */
class ResidentAdvisor extends EventImportHandler {

	use HandlerRegistrationTrait;

	/** Handler slug. */
	const SLUG = 'resident_advisor';

	/** Public GraphQL endpoint used by ra.co's own frontend. */
	const GRAPHQL_URL = 'https://ra.co/graphql';

	/** Listings requested per page (RA accepts up to 100). */
	const PAGE_SIZE = 100;

	/** Hard ceiling on listing pages fetched in one run. */
	const MAX_PAGES = 20;

	/** Default per-run fan-out bound; backlogs drain nearest-first. */
	const DEFAULT_MAX_ITEMS = 100;

	/** Default listing window in days. */
	const DEFAULT_HORIZON_DAYS = 60;

	/** Polite pause between GraphQL requests, in seconds. */
	const REQUEST_DELAY_SECONDS = 1;

	/** Retries after HTTP 429 before giving up for this run. */
	const RATE_LIMIT_MAX_RETRIES = 2;

	/** Upper bound on one back-off sleep, in seconds. */
	const RATE_LIMIT_BACKOFF_MAX_SECONDS = 30;

	/** Browser-like UA; RA's edge scores obvious bot UAs more harshly. */
	const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

	const LISTINGS_QUERY = 'query GET_EVENT_LISTINGS($filters: FilterInputDtoInput, $sort: SortInputDtoInput, $page: Int, $pageSize: Int) { eventListings(filters: $filters, sort: $sort, page: $page, pageSize: $pageSize) { data { id listingDate event { id title date startTime endTime cost content contentUrl minimumAge isTicketed artists { id name } venue { id name address contentUrl location { latitude longitude } area { id name urlName ianaTimeZone country { name urlCode } } } } } totalResults } }';

	const AREAS_QUERY = 'query GET_AREAS($searchTerm: String, $limit: Int) { areas(searchTerm: $searchTerm, limit: $limit) { id name urlName country { name urlCode } } }';

	/**
	 * Last block observed during the current run, if any.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $block = null;

	/** Whether at least one request has been sent this run (for pacing). */
	private bool $has_requested = false;

	public function __construct() {
		parent::__construct( self::SLUG );

		self::registerHandler(
			self::SLUG,
			'event_import',
			self::class,
			__( 'Resident Advisor Events', 'data-machine-events' ),
			__( 'Import electronic events for a Resident Advisor area via RA\'s public GraphQL listings', 'data-machine-events' ),
			false,
			null,
			ResidentAdvisorSettings::class,
			null
		);
	}

	protected function getSourceInventoryCapabilities(): array {
		return array(
			'stable_ids'            => true,
			'supports_query_shards' => true,
			'bounded_by'            => array( 'area', 'date_window' ),
			'pagination'            => 'page',
			'max_pages'             => self::MAX_PAGES,
		);
	}

	protected function getDefaultMaxItems(): int {
		return self::DEFAULT_MAX_ITEMS;
	}

	/**
	 * Fetch RA listings for one area and return eligible event items.
	 *
	 * @param array            $config  Handler config.
	 * @param ExecutionContext $context Execution context.
	 * @return array|\WP_Error
	 */
	protected function executeFetch( array $config, ExecutionContext $context ): array|\WP_Error {
		$this->block         = null;
		$this->has_requested = false;

		$area_input = trim( (string) ( $config['area'] ?? '' ) );
		if ( '' === $area_input ) {
			$context->log( 'error', 'ResidentAdvisor: No area configured' );
			return array();
		}

		$area_id = $this->resolveAreaId( $area_input, (string) ( $config['country'] ?? '' ), $context );
		if ( null === $area_id ) {
			if ( $this->isBlocked() ) {
				return $this->blockedError();
			}
			$context->log( 'error', 'ResidentAdvisor: Could not resolve area', array( 'area' => $area_input ) );
			return array();
		}

		$horizon_days = (int) ( $config['horizon_days'] ?? self::DEFAULT_HORIZON_DAYS );
		$horizon_days = $horizon_days > 0 ? $horizon_days : self::DEFAULT_HORIZON_DAYS;

		$raw_events = $this->fetchListings( $area_id, $horizon_days, $context );

		if ( empty( $raw_events ) ) {
			if ( $this->isBlocked() ) {
				return $this->blockedError();
			}
			$context->log( 'info', 'ResidentAdvisor: No listings returned', array( 'area_id' => $area_id ) );
			return array();
		}

		$items = array();
		foreach ( $raw_events as $raw_event ) {
			$event = $this->applyVenueSourceAliases( $this->convertEvent( $raw_event ) );

			if ( '' === $event['title'] || '' === $event['startDate'] ) {
				continue;
			}
			if ( $this->isPastEvent( $event['startDate'] ) || $this->shouldSkipEventTitle( $event['title'] ) ) {
				continue;
			}

			$search_text = $event['title'] . ' ' . implode( ', ', $event['performers'] ) . ' ' . ( $event['description'] ?? '' );
			if ( ! $this->applyKeywordSearch( $search_text, $config['search'] ?? '' ) ) {
				continue;
			}
			if ( $this->applyExcludeKeywords( $search_text, $config['exclude_keywords'] ?? '' ) ) {
				continue;
			}

			$identity       = EventSourceIdentity::resolve( $event, $context );
			$venue_metadata = $this->extractVenueMetadata( $event );
			$engine_data    = $this->buildEventEngineData( $event, $venue_metadata );
			$this->stripVenueMetadataFromEvent( $event );

			$items[] = array(
				'title'    => $event['title'],
				'content'  => wp_json_encode(
					array(
						'event'          => $event,
						'venue_metadata' => $venue_metadata,
						'import_source'  => self::SLUG,
					),
					JSON_PRETTY_PRINT
				),
				'metadata' => array(
					'source_type'      => self::SLUG,
					'pipeline_id'      => $context->getPipelineId(),
					'flow_id'          => $context->getFlowId(),
					'original_title'   => $event['title'],
					'event_identifier' => $identity['event_identifier'],
					'item_identifier'  => $identity['item_identifier'],
					'source_url'       => $event['source_url'],
					'import_timestamp' => time(),
					'_engine_data'     => $engine_data,
				),
			);
		}

		if ( empty( $items ) ) {
			return array();
		}

		$context->log(
			'info',
			sprintf( 'ResidentAdvisor: Found %d eligible events', count( $items ) ),
			array(
				'area_id'      => $area_id,
				'raw_listings' => count( $raw_events ),
			)
		);

		return array( 'items' => self::sortItemsByStart( $items ) );
	}

	/**
	 * Page through area listings inside [today, today + horizon].
	 *
	 * Multi-day events appear once per listing date; they are collapsed to a
	 * single raw event keyed by RA event ID.
	 *
	 * @return array<int,array> Raw RA event arrays, unique by event ID.
	 */
	private function fetchListings( string $area_id, int $horizon_days, ExecutionContext $context ): array {
		$now     = time();
		$filters = array(
			'areas'       => array( 'eq' => (int) $area_id ),
			'listingDate' => array(
				'gte' => gmdate( 'Y-m-d', $now ) . 'T00:00:00.000Z',
				'lte' => gmdate( 'Y-m-d', $now + ( $horizon_days * DAY_IN_SECONDS ) ) . 'T23:59:59.999Z',
			),
		);

		$events  = array();
		$page    = 1;
		$fetched = 0;
		$total   = 0;

		while ( true ) {
			$data = $this->graphql(
				self::LISTINGS_QUERY,
				array(
					'filters'  => $filters,
					'sort'     => array( 'listingDate' => array( 'order' => 'ASCENDING' ) ),
					'page'     => $page,
					'pageSize' => self::PAGE_SIZE,
				),
				$context,
				array( 'page' => $page )
			);

			if ( null === $data || ! isset( $data['eventListings']['data'] ) || ! is_array( $data['eventListings']['data'] ) ) {
				// Keep earlier pages; later runs pick up the rest.
				break;
			}

			++$fetched;
			$listings = $data['eventListings']['data'];
			$total    = (int) ( $data['eventListings']['totalResults'] ?? 0 );

			foreach ( $listings as $listing ) {
				$event = $listing['event'] ?? null;
				if ( ! is_array( $event ) || empty( $event['id'] ) ) {
					continue;
				}
				$events[ (string) $event['id'] ] ??= $event;
			}

			$has_more = ! empty( $listings ) && ( $page * self::PAGE_SIZE ) < $total;
			if ( ! $has_more ) {
				break;
			}

			if ( $page >= self::MAX_PAGES ) {
				$context->log(
					'warning',
					'ResidentAdvisor: Query exceeds pagination cap; events will be truncated',
					array(
						'area_id'       => $area_id,
						'pages_fetched' => $page,
						'max_pages'     => self::MAX_PAGES,
						'total_results' => $total,
					)
				);
				break;
			}

			++$page;
		}

		$context->log(
			'info',
			'ResidentAdvisor: Pagination complete',
			array(
				'area_id'       => $area_id,
				'pages'         => $fetched,
				'total_results' => $total,
				'events'        => count( $events ),
			)
		);

		return array_values( $events );
	}

	/**
	 * Resolve a configured area (numeric ID or name) to an RA area ID.
	 */
	private function resolveAreaId( string $area, string $country, ExecutionContext $context ): ?string {
		if ( ctype_digit( $area ) ) {
			return $area;
		}

		$country       = strtoupper( trim( $country ) );
		$transient_key = 'dme_ra_area_' . md5( strtolower( $area ) . '|' . $country );
		$cached        = get_transient( $transient_key );
		if ( is_string( $cached ) && ctype_digit( $cached ) ) {
			return $cached;
		}

		$data = $this->graphql(
			self::AREAS_QUERY,
			array(
				'searchTerm' => $area,
				'limit'      => 10,
			),
			$context,
			array( 'lookup' => 'areas' )
		);

		$areas = is_array( $data['areas'] ?? null ) ? $data['areas'] : array();

		$candidates = array_values(
			array_filter(
				$areas,
				static fn( $row ): bool => is_array( $row ) && ! empty( $row['id'] )
					&& ( '' === $country || strtoupper( (string) ( $row['country']['urlCode'] ?? '' ) ) === $country )
			)
		);
		if ( empty( $candidates ) ) {
			return null;
		}

		$match = $candidates[0];
		foreach ( $candidates as $candidate ) {
			if ( 0 === strcasecmp( (string) ( $candidate['name'] ?? '' ), $area ) || 0 === strcasecmp( (string) ( $candidate['urlName'] ?? '' ), $area ) ) {
				$match = $candidate;
				break;
			}
		}

		$id = (string) $match['id'];
		set_transient( $transient_key, $id, WEEK_IN_SECONDS );
		$context->log(
			'info',
			'ResidentAdvisor: Resolved area',
			array(
				'area'    => $area,
				'area_id' => $id,
				'name'    => $match['name'] ?? '',
			)
		);

		return $id;
	}

	/**
	 * POST one GraphQL request with pacing, 429 back-off and 403 stop.
	 *
	 * @param string           $query     GraphQL query.
	 * @param array            $variables Query variables.
	 * @param ExecutionContext $context   Execution context.
	 * @param array            $log_ctx   Extra log context.
	 * @return array|null Decoded `data` object, or null on failure.
	 */
	private function graphql( string $query, array $variables, ExecutionContext $context, array $log_ctx = array() ): ?array {
		if ( null !== $this->block ) {
			return null;
		}

		$attempt = 0;
		while ( true ) {
			if ( $this->has_requested ) {
				$this->pause( self::REQUEST_DELAY_SECONDS );
			}
			$this->has_requested = true;

			$result = $this->httpPost(
				self::GRAPHQL_URL,
				array(
					'timeout'                   => 30,
					'log_response_body_preview' => false,
					'headers'                   => array(
						'Content-Type'    => 'application/json',
						'Accept'          => 'application/json',
						'Accept-Language' => 'en-GB,en;q=0.9',
						'Origin'          => 'https://ra.co',
						'Referer'         => 'https://ra.co/events',
						'User-Agent'      => self::USER_AGENT,
					),
					'body'                      => wp_json_encode(
						array(
							'query'     => $query,
							'variables' => (object) $variables,
						)
					),
				)
			);

			$status = (int) ( $result['status_code'] ?? 0 );

			if ( 429 === $status && $attempt < self::RATE_LIMIT_MAX_RETRIES ) {
				$delay = $this->backoffSeconds( $result, $attempt );
				$context->log(
					'warning',
					'ResidentAdvisor: rate limited (HTTP 429), backing off before retry',
					array_merge(
						$log_ctx,
						array(
							'attempt'       => $attempt + 1,
							'delay_seconds' => $delay,
						)
					)
				);
				$this->pause( $delay );
				++$attempt;
				continue;
			}

			if ( 429 === $status || 403 === $status ) {
				$this->recordBlock( $result, $status, $context, $log_ctx );
				return null;
			}

			if ( empty( $result['success'] ) ) {
				$context->log(
					'error',
					'ResidentAdvisor: GraphQL request failed',
					array_merge(
						$log_ctx,
						array(
							'status' => $status,
							'error'  => $result['error'] ?? 'Unknown error',
						)
					)
				);
				return null;
			}

			$body = json_decode( (string) ( $result['data'] ?? '' ), true );
			if ( ! is_array( $body ) || ! is_array( $body['data'] ?? null ) ) {
				$context->log(
					'error',
					'ResidentAdvisor: Invalid GraphQL response',
					array_merge(
						$log_ctx,
						array( 'errors' => is_array( $body['errors'] ?? null ) ? array_column( $body['errors'], 'message' ) : array() )
					)
				);
				return null;
			}

			return $body['data'];
		}
	}

	/**
	 * Record a 403/429 block in logs and run metrics, then stop this run.
	 */
	private function recordBlock( array $result, int $status, ExecutionContext $context, array $log_ctx ): void {
		$body   = (string) ( $result['data'] ?? '' );
		$reason = 429 === $status ? 'rate_limited' : 'http_403';
		if ( 403 === $status && ( $this->hasHeader( $result, 'x-datadome' ) || false !== stripos( $body, 'captcha-delivery.com' ) || false !== strpos( $body, 'var dd={' ) ) ) {
			$reason = 'datadome_challenge';
		}

		$this->block = array(
			'source'      => self::SLUG,
			'status_code' => $status,
			'reason'      => $reason,
			'retry_after' => $this->retryAfterSeconds( $result ),
		);

		$context->log( 'warning', 'ResidentAdvisor: blocked by source, stopping run', array_merge( $log_ctx, $this->block ) );

		$job_id       = (int) ( $context->getJobId() ?? 0 );
		$flow_step_id = (string) ( $context->getFlowStepId() ?? '' );
		if ( $job_id > 0 && '' !== $flow_step_id && class_exists( RunMetrics::class ) ) {
			RunMetrics::recordStepResult(
				$job_id,
				$flow_step_id,
				array(
					'source_block'      => $this->block,
					'diagnostic_reason' => sprintf( 'resident_advisor blocked: HTTP %d (%s)', $status, $reason ),
				)
			);
		}
	}

	/**
	 * Block observed during the most recent fetch, for tests and status tools.
	 *
	 * @return array<string,mixed>|null
	 */
	public function getLastBlock(): ?array {
		return $this->block;
	}

	private function blockedError(): \WP_Error {
		return new \WP_Error(
			'resident_advisor_blocked',
			sprintf(
				'Resident Advisor GraphQL returned HTTP %d (%s); stopping without retrying.',
				(int) $this->block['status_code'],
				(string) $this->block['reason']
			),
			$this->block
		);
	}

	/**
	 * Sleep between requests. Overridable so tests run without real delays.
	 *
	 * @param int $seconds Seconds to wait.
	 */
	protected function pause( int $seconds ): void {
		if ( $seconds > 0 ) {
			sleep( $seconds );
		}
	}

	/**
	 * Whether a source block was recorded during this run. A method call, so
	 * static analysis does not narrow the property after the reset in fetch.
	 */
	private function isBlocked(): bool {
		return null !== $this->block;
	}

	private function backoffSeconds( array $result, int $attempt ): int {
		$retry_after = $this->retryAfterSeconds( $result );
		if ( null !== $retry_after ) {
			return min( max( $retry_after, 1 ), self::RATE_LIMIT_BACKOFF_MAX_SECONDS );
		}
		return (int) min( 5 * ( 2 ** $attempt ), self::RATE_LIMIT_BACKOFF_MAX_SECONDS );
	}

	private function retryAfterSeconds( array $result ): ?int {
		$value = $this->headerValue( $result, 'retry-after' );
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}
		$timestamp = strtotime( $value );
		return false === $timestamp ? null : max( $timestamp - time(), 0 );
	}

	private function hasHeader( array $result, string $name ): bool {
		return null !== $this->headerValue( $result, $name );
	}

	private function headerValue( array $result, string $name ): ?string {
		$headers = $result['headers'] ?? null;
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}
		if ( ! is_array( $headers ) ) {
			return null;
		}
		foreach ( $headers as $key => $value ) {
			if ( 0 === strcasecmp( (string) $key, $name ) ) {
				return trim( (string) ( is_array( $value ) ? reset( $value ) : $value ) );
			}
		}
		return null;
	}

	/**
	 * Map one RA event to the standardized event schema.
	 *
	 * RA dates are venue-local wall-clock times without an offset; the area's
	 * IANA zone makes them timezone-aware.
	 *
	 * @param array $event Raw RA event.
	 * @return array Standardized event.
	 */
	public function convertEvent( array $event ): array {
		$venue    = is_array( $event['venue'] ?? null ) ? $event['venue'] : array();
		$area     = is_array( $venue['area'] ?? null ) ? $venue['area'] : array();
		$timezone = (string) ( $area['ianaTimeZone'] ?? '' );

		$start_raw  = (string) ( $event['startTime'] ?? $event['date'] ?? '' );
		$start_date = substr( '' !== $start_raw ? $start_raw : (string) ( $event['date'] ?? '' ), 0, 10 );
		$start_time = ! empty( $event['startTime'] ) ? substr( (string) $event['startTime'], 11, 5 ) : '';
		$end_raw    = (string) ( $event['endTime'] ?? '' );

		$start = $this->parseDateTimeLocal( $start_date, $start_time, $timezone );
		$end   = '' !== $end_raw ? $this->parseDateTimeLocal( substr( $end_raw, 0, 10 ), substr( $end_raw, 11, 5 ), $timezone ) : array(
			'date' => '',
			'time' => '',
		);

		list( $title, $status ) = self::splitStatusPrefix( html_entity_decode( (string) ( $event['title'] ?? '' ), ENT_QUOTES ) );

		$artists = array();
		foreach ( (array) ( $event['artists'] ?? array() ) as $artist ) {
			if ( is_array( $artist ) && ! empty( $artist['name'] ) ) {
				$artists[] = (string) $artist['name'];
			}
		}

		// RA rounds some venue locations (e.g. 41,-74); coarse points would
		// mislead venue matching, so keep only street-level precision and let
		// geocoding fill the rest from the address.
		$coordinates = '';
		$lat         = $venue['location']['latitude'] ?? null;
		$lng         = $venue['location']['longitude'] ?? null;
		if ( self::isPreciseCoordinate( $lat ) && self::isPreciseCoordinate( $lng ) ) {
			$coordinates = $lat . ',' . $lng;
		}

		$event_url = $this->absoluteUrl( (string) ( $event['contentUrl'] ?? '' ) );
		if ( '' === $event_url && ! empty( $event['id'] ) ) {
			$event_url = 'https://ra.co/events/' . rawurlencode( (string) $event['id'] );
		}

		$standardized = array(
			'source_item_id'   => trim( (string) ( $event['id'] ?? '' ) ),
			'title'            => $this->sanitizeText( $title ),
			'startDate'        => $start['date'],
			'endDate'          => $end['date'],
			'startTime'        => $start['time'],
			'endTime'          => $end['time'],
			'venue'            => $this->sanitizeText( html_entity_decode( (string) ( $venue['name'] ?? '' ), ENT_QUOTES ) ),
			'performers'       => array_values( array_filter( array_map( array( $this, 'sanitizeText' ), $artists ) ) ),
			'price'            => $this->sanitizeText( html_entity_decode( (string) ( $event['cost'] ?? '' ), ENT_QUOTES ) ),
			'ticketUrl'        => $event_url,
			'source_url'       => $event_url,
			'description'      => wp_kses_post( (string) ( $event['content'] ?? '' ) ),
			'venueAddress'     => $this->sanitizeText( (string) ( $venue['address'] ?? '' ) ),
			'venueCity'        => $this->sanitizeText( (string) ( $area['name'] ?? '' ) ),
			'venueState'       => '',
			'venueZip'         => '',
			'venueCountry'     => $this->sanitizeText( self::countryName( $area['country'] ?? array() ) ),
			'venueCoordinates' => $this->sanitizeText( $coordinates ),
			'venueTimezone'    => $this->sanitizeText( $timezone ),
		);

		if ( '' !== $status ) {
			$standardized['eventStatus'] = $status;
		}

		return $standardized;
	}

	/**
	 * RA has no cancellation field; promoters prefix the title instead
	 * ("CANCELLED: Night", "[POSTPONED] Night"). Strip the prefix so the
	 * identity matches the original listing and carry a schema.org status.
	 *
	 * @return array{0:string,1:string} Title without prefix, schema.org status.
	 */
	public static function splitStatusPrefix( string $title ): array {
		$title = trim( $title );
		// A prefix needs punctuation ("Cancelled: X", "[Cancelled] X") or shouting
		// ("CANCELLED X"), so a name like "Cancelled Plans Club" stays intact.
		$matched = preg_match( '/^[\s\[\(\*\-]*(cancell?ed|postponed|rescheduled)\s*[\]\)\*:\-–—|]+\s*/iu', $title, $match )
			|| ( preg_match( '/^[\s\[\(\*\-]*(CANCELL?ED|POSTPONED|RESCHEDULED)\s+/u', $title, $match ) );
		if ( $matched ) {
			$map    = array(
				'cancelled'   => 'EventCancelled',
				'canceled'    => 'EventCancelled',
				'postponed'   => 'EventPostponed',
				'rescheduled' => 'EventRescheduled',
			);
			$status = $map[ strtolower( $match[1] ) ] ?? '';
			$rest   = trim( substr( $title, strlen( $match[0] ) ) );
			if ( '' !== $rest ) {
				return array( $rest, $status );
			}
		}
		return array( $title, '' );
	}

	/**
	 * Whether a coordinate carries at least three decimal places (~100 m).
	 *
	 * @param mixed $value Raw coordinate.
	 */
	private static function isPreciseCoordinate( $value ): bool {
		if ( ! is_numeric( $value ) ) {
			return false;
		}
		$parts = explode( '.', (string) $value );
		return isset( $parts[1] ) && strlen( rtrim( $parts[1], '0' ) ) >= 3;
	}

	private static function countryName( $country ): string {
		if ( ! is_array( $country ) ) {
			return '';
		}
		if ( 'US' === strtoupper( (string) ( $country['urlCode'] ?? '' ) ) ) {
			return 'United States';
		}
		return (string) ( $country['name'] ?? '' );
	}

	private function absoluteUrl( string $path ): string {
		$path = trim( $path );
		if ( '' === $path ) {
			return '';
		}
		if ( ! preg_match( '#^https?://#i', $path ) ) {
			$path = 'https://ra.co/' . ltrim( $path, '/' );
		}
		return esc_url_raw( $path );
	}
}
