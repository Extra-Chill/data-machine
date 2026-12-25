<?php
/**
 * See Tickets (UK/EU) Event Import Handler
 *
 * Imports public See Tickets listings (venue, promoter, tour, and location
 * search pages on seetickets.com, including the regional /nl, /fr, /es …
 * paths) by reading the schema.org Event JSON-LD those pages embed.
 *
 * See Tickets offers no open partner API; its listing pages are fronted by an
 * anti-bot interstitial ("Unusual Traffic Detected"). This handler never
 * tries to defeat it: it requests pages with ordinary browser headers at a
 * polite pace, and when it sees a block (403/429/503 or the interstitial
 * body) it stops the run and records an escalating cool-down that every
 * See Tickets flow honours until it expires.
 *
 * Modelled on DiceFm (pagination + nearest-first fan-out) and Ticketmaster
 * (horizon windowing + rate-limit back-off).
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\SeeTickets
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\SeeTickets;

use DataMachine\Core\ExecutionContext;
use DataMachine\Core\Steps\HandlerRegistrationTrait;
use DataMachineEvents\Core\VenueTimezoneResolver;
use DataMachineEvents\Steps\EventImport\Handlers\DiceFm\DiceFm;
use DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SeeTickets extends EventImportHandler {

	use HandlerRegistrationTrait;

	const HANDLER_SLUG = 'see_tickets';

	/** Hard ceiling on pages fetched per listing URL in one run. */
	const MAX_PAGES = 20;

	/** Hard ceiling on listing URLs per flow, to keep one run polite. */
	const MAX_LISTING_URLS = 25;

	/** Default per-run fan-out bound (nearest dates first). */
	const DEFAULT_MAX_ITEMS = 100;

	/** Seconds to wait between consecutive See Tickets requests in a run. */
	const REQUEST_DELAY_SECONDS = 3;

	/** First cool-down after a block; doubles per consecutive block. */
	const BACKOFF_BASE_SECONDS = HOUR_IN_SECONDS;

	/** Longest cool-down after repeated blocks. */
	const BACKOFF_MAX_SECONDS = DAY_IN_SECONDS;

	/** Option holding the shared cool-down state. */
	const BACKOFF_OPTION = 'data_machine_events_see_tickets_backoff';

	/** Hosts this handler will request. */
	const ALLOWED_HOSTS = array( 'seetickets.com', 'www.seetickets.com' );

	/** Primary IANA zone per See Tickets market (multi-zone countries need an explicit pick). */
	const MARKET_TIMEZONES = array(
		'GB' => 'Europe/London',
		'IE' => 'Europe/Dublin',
		'NL' => 'Europe/Amsterdam',
		'BE' => 'Europe/Brussels',
		'FR' => 'Europe/Paris',
		'DE' => 'Europe/Berlin',
		'ES' => 'Europe/Madrid',
		'PT' => 'Europe/Lisbon',
		'IT' => 'Europe/Rome',
		'AT' => 'Europe/Vienna',
		'CH' => 'Europe/Zurich',
		'DK' => 'Europe/Copenhagen',
		'SE' => 'Europe/Stockholm',
		'NO' => 'Europe/Oslo',
		'FI' => 'Europe/Helsinki',
		'PL' => 'Europe/Warsaw',
		'CZ' => 'Europe/Prague',
	);

	/** Display names for ISO codes, matching Dice/Ticketmaster venue country values. */
	const COUNTRY_NAMES = array(
		'GB' => 'United Kingdom',
		'IE' => 'Ireland',
		'NL' => 'Netherlands',
		'BE' => 'Belgium',
		'FR' => 'France',
		'DE' => 'Germany',
		'ES' => 'Spain',
		'PT' => 'Portugal',
		'IT' => 'Italy',
		'AT' => 'Austria',
		'CH' => 'Switzerland',
		'DK' => 'Denmark',
		'SE' => 'Sweden',
		'NO' => 'Norway',
		'FI' => 'Finland',
		'PL' => 'Poland',
		'CZ' => 'Czech Republic',
	);

	/** Regional path prefix → market country, for listings that omit addressCountry. */
	const REGION_PATHS = array(
		'nl' => 'NL',
		'fr' => 'FR',
		'es' => 'ES',
		'be' => 'BE',
		'de' => 'DE',
		'it' => 'IT',
	);

	/** Schema.org statuses carried through to the upsert step. */
	const STATUS_MAP = array(
		'EventCancelled'   => 'EventCancelled',
		'EventPostponed'   => 'EventPostponed',
		'EventRescheduled' => 'EventRescheduled',
	);

	/** Whether the current run has already sent a request (drives the polite delay). */
	private bool $has_requested = false;

	public function __construct() {
		parent::__construct( self::HANDLER_SLUG );

		self::registerHandler(
			self::HANDLER_SLUG,
			'event_import',
			self::class,
			__( 'See Tickets (UK/EU)', 'data-machine-events' ),
			__( 'Import public See Tickets venue, promoter, and search listings via their embedded schema.org event data', 'data-machine-events' ),
			false,
			null,
			SeeTicketsSettings::class,
			null
		);
	}

	protected function getSourceInventoryCapabilities(): array {
		return array(
			'stable_ids'            => true,
			'supports_query_shards' => true,
			'bounded_by'            => array( 'listing_url' ),
			'pagination'            => 'page',
			'max_pages'             => self::MAX_PAGES,
		);
	}

	protected function getDefaultMaxItems(): int {
		return self::DEFAULT_MAX_ITEMS;
	}

	protected function executeFetch( array $config, ExecutionContext $context ): array {
		$this->has_requested = false;

		$urls = self::parseListingUrls( (string) ( $config['listing_urls'] ?? '' ) );
		if ( empty( $urls ) ) {
			$context->log( 'error', 'SeeTickets: No valid seetickets.com listing URL configured' );
			return array();
		}

		$cooldown = self::cooldownRemaining();
		if ( $cooldown > 0 ) {
			$context->log(
				'warning',
				'SeeTickets: Skipping run while block cool-down is active',
				array( 'retry_in_seconds' => $cooldown )
			);
			return array();
		}

		$horizon_days = max( 0, (int) ( $config['horizon_days'] ?? 0 ) );
		$horizon_ts   = $horizon_days > 0 ? time() + ( $horizon_days * DAY_IN_SECONDS ) : 0;
		$country      = trim( (string) ( $config['country'] ?? '' ) );
		$country_code = self::countryCode( $country );

		$rows    = array();
		$blocked = false;
		foreach ( $urls as $url ) {
			$result = $this->fetchListing( $url, $horizon_ts, $context );
			foreach ( $result['rows'] as $row ) {
				$key          = '' !== $row['id'] ? $row['id'] : md5( $row['title'] . '|' . $row['start'] . '|' . $row['venue'] );
				$rows[ $key ] = $row + array( '_listing_url' => $url );
			}
			if ( $result['blocked'] ) {
				$blocked = true;
				break;
			}
		}

		if ( ! $blocked ) {
			self::clearBackoff();
		}

		$eligible = array();
		$skipped  = array(
			'country' => 0,
			'past'    => 0,
			'horizon' => 0,
		);

		foreach ( $rows as $row ) {
			$event = $this->applyVenueSourceAliases( $this->convertRow( $row, $config ) );

			if ( '' === $event['title'] || '' === $event['startDate'] || $this->shouldSkipEventTitle( $event['title'] ) ) {
				continue;
			}

			if ( '' !== $country_code && '' !== $event['venueCountry']
				&& self::countryCode( $event['venueCountry'] ) !== $country_code ) {
				++$skipped['country'];
				continue;
			}

			if ( $this->isPastEvent( $event['startDate'] ) ) {
				++$skipped['past'];
				continue;
			}

			if ( $horizon_ts > 0 && strtotime( $event['startDate'] ) > $horizon_ts ) {
				++$skipped['horizon'];
				continue;
			}

			$search_text = $event['title'] . ' ' . ( $event['performers'][0] ?? '' ) . ' ' . wp_strip_all_tags( $event['description'] );
			if ( ! $this->applyKeywordSearch( $search_text, $config['search'] ?? '' ) ) {
				continue;
			}
			if ( $this->applyExcludeKeywords( $search_text, $config['exclude_keywords'] ?? '' ) ) {
				continue;
			}

			$eligible[] = $this->buildItem( $event, $context );
		}

		$context->log(
			'info',
			sprintf( 'SeeTickets: Found %d eligible events', count( $eligible ) ),
			array(
				'listing_urls' => count( $urls ),
				'raw_events'   => count( $rows ),
				'skipped'      => $skipped,
				'blocked'      => $blocked,
			)
		);

		if ( empty( $eligible ) ) {
			return array();
		}

		return array( 'items' => DiceFm::sortItemsByStart( $eligible ) );
	}

	/**
	 * Fetch and parse every page of one listing URL.
	 *
	 * @return array{rows: array, blocked: bool}
	 */
	private function fetchListing( string $url, int $horizon_ts, ExecutionContext $context ): array {
		$rows    = array();
		$seen    = array();
		$page    = 1;
		$blocked = false;

		while ( $page <= self::MAX_PAGES ) {
			$page_url = 1 === $page ? $url : add_query_arg( 'page', $page, $url );
			$response = $this->requestPage( $page_url, $context );

			if ( 'blocked' === $response['state'] ) {
				$blocked = true;
				break;
			}
			if ( 'error' === $response['state'] ) {
				break;
			}

			$page_rows = SeeTicketsListingParser::parse( $response['body'] );
			$new       = 0;
			$in_window = 0;
			foreach ( $page_rows as $row ) {
				$key = '' !== $row['id'] ? $row['id'] : md5( $row['title'] . '|' . $row['start'] );
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$rows[]       = $row;
				++$new;
				$ts = strtotime( substr( $row['start'], 0, 10 ) );
				if ( 0 === $horizon_ts || ( false !== $ts && $ts <= $horizon_ts ) ) {
					++$in_window;
				}
			}

			if ( 0 === $new ) {
				break;
			}

			if ( $horizon_ts > 0 && 0 === $in_window ) {
				// Listings are date-sorted, so later pages are past the horizon too.
				$context->log(
					'info',
					'SeeTickets: Pagination stopped at configured horizon',
					array(
						'url'   => $url,
						'pages' => $page,
					)
				);
				break;
			}

			if ( ! SeeTicketsListingParser::hasNextPage( $response['body'], $page + 1 ) ) {
				break;
			}

			if ( $page >= self::MAX_PAGES ) {
				$context->log(
					'warning',
					'SeeTickets: Listing exceeds pagination cap; events will be truncated',
					array(
						'url'       => $url,
						'max_pages' => self::MAX_PAGES,
					)
				);
				break;
			}

			++$page;
		}

		return array(
			'rows'    => $rows,
			'blocked' => $blocked,
		);
	}

	/**
	 * Request one listing page politely.
	 *
	 * @return array{state: string, body: string} state is ok|blocked|error.
	 */
	private function requestPage( string $url, ExecutionContext $context ): array {
		if ( $this->has_requested ) {
			$delay = (int) apply_filters( 'data_machine_events_see_tickets_request_delay', self::REQUEST_DELAY_SECONDS );
			if ( $delay > 0 ) {
				sleep( $delay );
			}
		}
		$this->has_requested = true;

		$result = $this->httpGet(
			$url,
			array(
				'browser_mode' => true,
				'timeout'      => 30,
				'headers'      => array(
					'Accept'          => 'text/html,application/xhtml+xml',
					'Accept-Language' => 'en-GB,en;q=0.9',
				),
				'context'      => 'See Tickets listing',
			)
		);

		$status = (int) ( $result['status_code'] ?? 0 );
		$body   = (string) ( $result['data'] ?? '' );

		if ( in_array( $status, array( 403, 429, 503 ), true ) || ( '' !== $body && SeeTicketsListingParser::isBlockPage( $body ) ) ) {
			$wait = self::recordBlock( self::retryAfterSeconds( $result ) );
			$context->log(
				'warning',
				'SeeTickets: Blocked by See Tickets; backing off',
				array(
					'url'              => $url,
					'status'           => $status,
					'retry_in_seconds' => $wait,
				)
			);
			return array(
				'state' => 'blocked',
				'body'  => '',
			);
		}

		if ( empty( $result['success'] ) ) {
			$context->log(
				'error',
				'SeeTickets: Listing request failed',
				array(
					'url'   => $url,
					'error' => $result['error'] ?? 'Unknown error',
				)
			);
			return array(
				'state' => 'error',
				'body'  => '',
			);
		}

		return array(
			'state' => 'ok',
			'body'  => $body,
		);
	}

	/**
	 * Map one parsed row to the standardized event shape.
	 *
	 * @param array $row    Row from SeeTicketsListingParser::parse().
	 * @param array $config Handler config.
	 * @return array Standardized event data.
	 */
	public function convertRow( array $row, array $config = array() ): array {
		$country_code = self::countryCode( (string) ( $row['country'] ?? '' ) );
		if ( '' === $country_code ) {
			$country_code = self::marketFromUrl( (string) ( $row['_listing_url'] ?? $row['url'] ?? '' ) );
		}
		$timezone = self::resolveTimezone( $country_code, (string) ( $config['timezone'] ?? '' ) );

		$start = self::parseMoment( (string) ( $row['start'] ?? '' ), $timezone );
		$end   = self::parseMoment( (string) ( $row['end'] ?? '' ), $timezone );

		$performers = (array) ( $row['performers'] ?? array() );
		$url        = esc_url_raw( (string) ( $row['url'] ?? '' ) );

		$event = array(
			'source_item_id'   => (string) ( $row['id'] ?? '' ),
			'title'            => sanitize_text_field( (string) ( $row['title'] ?? '' ) ),
			'startDate'        => $start['date'],
			'startTime'        => $start['time'],
			'endDate'          => $end['date'],
			'endTime'          => $end['time'],
			'venue'            => sanitize_text_field( (string) ( $row['venue'] ?? '' ) ),
			'performers'       => array_values( array_filter( array_map( 'sanitize_text_field', $performers ) ) ),
			'price'            => $this->priceFromOffers( (array) ( $row['offers'] ?? array() ), $country_code ),
			'ticketUrl'        => $url,
			'source_url'       => $url,
			'imageUrl'         => esc_url_raw( (string) ( $row['image'] ?? '' ) ),
			'description'      => wp_kses_post( (string) ( $row['description'] ?? '' ) ),
			'venueAddress'     => sanitize_text_field( (string) ( $row['street'] ?? '' ) ),
			'venueCity'        => sanitize_text_field( (string) ( $row['city'] ?? '' ) ),
			'venueState'       => sanitize_text_field( (string) ( $row['region'] ?? '' ) ),
			'venueZip'         => sanitize_text_field( (string) ( $row['postcode'] ?? '' ) ),
			'venueCountry'     => self::COUNTRY_NAMES[ $country_code ] ?? sanitize_text_field( (string) ( $row['country'] ?? '' ) ),
			'venueCoordinates' => sanitize_text_field( (string) ( $row['coordinates'] ?? '' ) ),
			'venueTimezone'    => $timezone,
		);

		$status = (string) ( $row['status'] ?? '' );
		if ( isset( self::STATUS_MAP[ $status ] ) ) {
			$event['eventStatus'] = self::STATUS_MAP[ $status ];
		}

		return $event;
	}

	/**
	 * Build the fan-out item for one standardized event.
	 */
	private function buildItem( array $event, ExecutionContext $context ): array {
		$identity       = \DataMachineEvents\Utilities\EventSourceIdentity::resolve( $event, $context );
		$venue_metadata = $this->extractVenueMetadata( $event );
		$engine_data    = $this->buildEventEngineData( $event, $venue_metadata );
		$this->stripVenueMetadataFromEvent( $event );

		return array(
			'title'    => $event['title'],
			'content'  => wp_json_encode(
				array(
					'event'          => $event,
					'venue_metadata' => $venue_metadata,
					'import_source'  => self::HANDLER_SLUG,
				),
				JSON_PRETTY_PRINT
			),
			'metadata' => array(
				'source_type'      => self::HANDLER_SLUG,
				'pipeline_id'      => $context->getPipelineId(),
				'flow_id'          => $context->getFlowId(),
				'original_title'   => $event['title'],
				'event_identifier' => $identity['event_identifier'],
				'item_identifier'  => $identity['item_identifier'],
				'import_timestamp' => time(),
				'_engine_data'     => $engine_data,
			),
		);
	}

	/**
	 * Parse a JSON-LD date into venue-local date/time.
	 *
	 * Offset-bearing values are converted to the venue zone; naive values are
	 * already venue-local.
	 *
	 * @return array{date: string, time: string}
	 */
	private function parseMoment( string $value, string $timezone ): array {
		$value = trim( $value );
		if ( '' === $value ) {
			return array(
				'date' => '',
				'time' => '',
			);
		}

		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			$parsed = $this->parseDateTimeLocal( $value, '', $timezone );
		} elseif ( preg_match( '/(Z|[+-]\d{2}:?\d{2})$/i', $value ) ) {
			$parsed = $this->parseDateTimeUtc( $value, $timezone );
		} else {
			$parts  = preg_split( '/[T ]/', $value, 2 );
			$parts  = false === $parts ? array( $value ) : $parts;
			$parsed = $this->parseDateTimeLocal( $parts[0], substr( (string) ( $parts[1] ?? '' ), 0, 5 ), $timezone );
		}

		return array(
			'date' => (string) $parsed['date'],
			'time' => (string) $parsed['time'],
		);
	}

	/**
	 * Format a price string from schema.org offers.
	 */
	private function priceFromOffers( array $offers, string $country_code ): string {
		$values   = array();
		$currency = '';
		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}
			foreach ( array( 'price', 'lowPrice', 'highPrice' ) as $field ) {
				if ( isset( $offer[ $field ] ) && is_numeric( $offer[ $field ] ) ) {
					$values[] = (float) $offer[ $field ];
				}
			}
			if ( '' === $currency && ! empty( $offer['priceCurrency'] ) && is_string( $offer['priceCurrency'] ) ) {
				$currency = strtoupper( trim( $offer['priceCurrency'] ) );
			}
		}

		if ( empty( $values ) ) {
			return '';
		}

		if ( '' === $currency ) {
			$currency = 'GB' === $country_code || '' === $country_code ? 'GBP' : 'EUR';
		}

		return $this->formatStructuredPrice( min( $values ), max( $values ), $currency );
	}

	/**
	 * Parse and validate configured listing URLs (one per line or comma-separated).
	 *
	 * Only https seetickets.com URLs are accepted; duplicates are dropped.
	 *
	 * @return string[]
	 */
	public static function parseListingUrls( string $raw ): array {
		$urls       = array();
		$candidates = preg_split( '/[\s,]+/', $raw );
		foreach ( false === $candidates ? array() : $candidates as $candidate ) {
			$candidate = trim( $candidate );
			if ( '' === $candidate ) {
				continue;
			}
			$parts = wp_parse_url( $candidate );
			$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
			if ( 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || ! in_array( $host, self::ALLOWED_HOSTS, true ) ) {
				continue;
			}
			$urls[ $candidate ] = true;
			if ( count( $urls ) >= self::MAX_LISTING_URLS ) {
				break;
			}
		}
		return array_keys( $urls );
	}

	/**
	 * ISO alpha-2 code for a country name or code ('' when unknown).
	 */
	public static function countryCode( string $country ): string {
		$country = trim( $country );
		if ( '' === $country ) {
			return '';
		}
		$by_name = array_search( strtolower( $country ), array_map( 'strtolower', self::COUNTRY_NAMES ), true );
		if ( false !== $by_name ) {
			return (string) $by_name;
		}
		return VenueTimezoneResolver::normalizeCountry( $country );
	}

	/**
	 * Market country implied by a seetickets.com regional path (/nl/, /fr/ …).
	 */
	public static function marketFromUrl( string $url ): string {
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$head = strtolower( (string) strtok( $path, '/' ) );
		return self::REGION_PATHS[ $head ] ?? ( '' !== $url ? 'GB' : '' );
	}

	/**
	 * Venue timezone: explicit config override, then market zone, then region resolver.
	 */
	public static function resolveTimezone( string $country_code, string $override = '' ): string {
		if ( '' !== $override && in_array( $override, timezone_identifiers_list(), true ) ) {
			return $override;
		}
		if ( isset( self::MARKET_TIMEZONES[ $country_code ] ) ) {
			return self::MARKET_TIMEZONES[ $country_code ];
		}
		$resolved = VenueTimezoneResolver::resolveFromRegion( $country_code );
		return $resolved['timezone'] ?? 'Europe/London';
	}

	/**
	 * Seconds left on the shared block cool-down (0 = clear to fetch).
	 */
	public static function cooldownRemaining(): int {
		$state = get_option( self::BACKOFF_OPTION, array() );
		$until = is_array( $state ) ? (int) ( $state['until'] ?? 0 ) : 0;
		return max( 0, $until - time() );
	}

	/**
	 * Record a block and start an escalating cool-down.
	 *
	 * @param int|null $retry_after Server Retry-After hint in seconds.
	 * @return int Cool-down length in seconds.
	 */
	public static function recordBlock( ?int $retry_after = null ): int {
		$state   = get_option( self::BACKOFF_OPTION, array() );
		$strikes = ( is_array( $state ) ? (int) ( $state['strikes'] ?? 0 ) : 0 ) + 1;
		$wait    = (int) min( self::BACKOFF_MAX_SECONDS, self::BACKOFF_BASE_SECONDS * ( 2 ** min( $strikes - 1, 10 ) ) );
		if ( null !== $retry_after && $retry_after > $wait ) {
			$wait = (int) min( $retry_after, self::BACKOFF_MAX_SECONDS );
		}

		update_option(
			self::BACKOFF_OPTION,
			array(
				'strikes' => $strikes,
				'until'   => time() + $wait,
			),
			false
		);

		return $wait;
	}

	/**
	 * Reset the cool-down after a clean run.
	 */
	public static function clearBackoff(): void {
		if ( false !== get_option( self::BACKOFF_OPTION, false ) ) {
			delete_option( self::BACKOFF_OPTION );
		}
	}

	/**
	 * Retry-After header in seconds, when the client surfaced it.
	 */
	private static function retryAfterSeconds( array $result ): ?int {
		$headers = $result['headers'] ?? null;
		$value   = null;
		if ( is_array( $headers ) ) {
			foreach ( $headers as $name => $header_value ) {
				if ( 0 === strcasecmp( (string) $name, 'Retry-After' ) ) {
					$value = is_array( $header_value ) ? reset( $header_value ) : $header_value;
					break;
				}
			}
		} elseif ( $headers instanceof \ArrayAccess && isset( $headers['retry-after'] ) ) {
			$value = $headers['retry-after'];
		}

		if ( null === $value || '' === $value ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}
		$ts = strtotime( $value );
		return false === $ts ? null : max( 0, $ts - time() );
	}
}
