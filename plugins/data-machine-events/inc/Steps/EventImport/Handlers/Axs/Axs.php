<?php
/**
 * AXS Event Import Handler.
 *
 * Imports public AXS listings from the AXS events API (api.axs.com/v1/events),
 * the same endpoint family the axs.com frontend and AEG venue sites read. The
 * API accepts the public frontend token, but may deny access from a given
 * WordPress install. See docs/axs-handler.md for the request and backoff policy.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\Axs
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\Axs;

use DataMachine\Core\Database\TrackedItems\TrackedItems;
use DataMachine\Core\ExecutionContext;
use DataMachine\Core\RunMetrics;
use DataMachine\Core\Steps\HandlerRegistrationTrait;
use DataMachineEvents\Core\VenueSourceAliases;
use DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler;
use DataMachineEvents\Utilities\EventSourceIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AXS events API import handler with pagination, polite pacing and backoff.
 */
class Axs extends EventImportHandler {

	use HandlerRegistrationTrait;

	const HANDLER_SLUG = 'axs';

	const API_URL = 'https://api.axs.com/v1/events';

	/** Site ID the axs.com frontend uses; it covers US and UK venues alike. */
	const SITE_ID = 1;

	/**
	 * Public token the axs.com frontend embeds in every page (including the
	 * Cloudflare challenge page). Not an account credential; refreshed from
	 * the homepage when the API rejects it.
	 */
	const PUBLIC_ACCESS_TOKEN = '4f2be33d835e7197e245c54ff00e5fb4';

	const TOKEN_DISCOVERY_URL = 'https://www.axs.com/';

	const TOKEN_TRANSIENT = 'data_machine_events_axs_access_token';

	private const FORBIDDEN_COOLDOWN = DAY_IN_SECONDS;

	public const DEFERRED_ERROR = 'axs_forbidden_backoff';

	/** Events per API page. The API allows more; 100 keeps responses small. */
	const PAGE_SIZE = 100;

	/** Page cap per query shard (one venue, or one geo search). */
	const MAX_PAGES = 20;

	/** Venue shards per run. */
	const MAX_VENUES = 25;

	/** Additional dates expanded per AXS event (long theatre runs). */
	const MAX_OCCURRENCES = 30;

	const DEFAULT_MAX_ITEMS = 100;

	const DEFAULT_RADIUS = 10;

	/** Default pause between API requests, in milliseconds. */
	const DEFAULT_REQUEST_DELAY_MS = 1000;

	/** AXS major category ID for Music. */
	const MUSIC_CATEGORY_ID = '2';

	const BROWSER_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

	/**
	 * Identifiers whose source revision changed since they were processed,
	 * keyed by flow step ID. Read by the reprocess filter during this fetch.
	 *
	 * @var array<string,array<string,bool>>
	 */
	private static array $changed_identifiers = array();

	private static bool $reprocess_filter_registered = false;

	/**
	 * Revision input: hashed name => mapped event key, in hash order.
	 *
	 * The hashed names and their order are frozen, because every stored revision
	 * depends on them. When a payload key is renamed, change only the value on
	 * the right. Adding, removing, renaming or reordering a hashed name
	 * re-imports every tracked event unless legacyRevisions() also learns the
	 * outgoing shape. A field absent from the event is left out of the hash.
	 *
	 * Left out on purpose: the source venue identity and source_url are routing
	 * and attribution metadata, not content.
	 */
	private const REVISION_FIELDS = array(
		'source_item_id'    => 'source_item_id',
		'title'             => 'title',
		'startDate'         => 'startDate',
		'endDate'           => 'endDate',
		'startTime'         => 'startTime',
		'endTime'           => 'endTime',
		'venue'             => 'venue',
		'organizer'         => 'organizer',
		'price'             => 'price',
		'ticketUrl'         => 'ticketUrl',
		'description'       => 'description',
		'imageUrl'          => 'imageUrl',
		'ageRestriction'    => 'ageRestriction',
		'venueAddress'      => 'venueAddress',
		'venueCity'         => 'venueCity',
		'venueState'        => 'venueState',
		'venueZip'          => 'venueZip',
		'venueCountry'      => 'venueCountry',
		'venueWebsite'      => 'venueWebsite',
		'venueCoordinates'  => 'venueCoordinates',
		'venueTimezone'     => 'venueTimezone',
		// Only cancelled, postponed and rescheduled events.
		'eventStatus'       => 'eventStatus',
		// Only sold-out events.
		'offerAvailability' => 'offerAvailability',
		'performers'        => 'performers',
		// Only events whose venue was rewritten by VenueSourceAliases.
		'venuePhone'        => 'venuePhone',
		'venueTicketingUrl' => 'venueTicketingUrl',
		'venueCapacity'     => 'venueCapacity',
	);

	/** Requests sent in the current run (drives pacing). */
	private int $requests_sent = 0;

	/** Block evidence for the current run, or null. */
	private ?array $block = null;

	public function __construct() {
		parent::__construct( self::HANDLER_SLUG );

		self::registerHandler(
			self::HANDLER_SLUG,
			'event_import',
			self::class,
			__( 'AXS Events', 'data-machine-events' ),
			__( 'Import public AXS listings by venue ID or location', 'data-machine-events' ),
			false,
			null,
			AxsSettings::class,
			null
		);

		if ( ! self::$reprocess_filter_registered ) {
			add_filter( 'datamachine_should_reprocess_item', array( self::class, 'filterReprocessChanged' ), 10, 2 );
			self::$reprocess_filter_registered = true;
		}
	}

	protected function getSourceInventoryCapabilities(): array {
		return array(
			'stable_ids'            => true,
			'supports_query_shards' => true,
			'bounded_by'            => array( 'venue_ids', 'location' ),
			'pagination'            => 'page',
			'max_pages'             => self::MAX_PAGES,
			'tracks_revisions'      => true,
		);
	}

	protected function getDefaultMaxItems(): int {
		return self::DEFAULT_MAX_ITEMS;
	}

	/**
	 * Let processed items through again when their AXS revision changed.
	 *
	 * @param bool  $skip    Whether core would skip the processed item.
	 * @param mixed $context Reprocess context (flow_step_id, source_type, item_identifier).
	 * @return bool
	 */
	public static function filterReprocessChanged( $skip, $context ) {
		if ( ! $skip || ! is_array( $context ) || self::HANDLER_SLUG !== ( $context['source_type'] ?? '' ) ) {
			return $skip;
		}

		$step = (string) ( $context['flow_step_id'] ?? '' );
		$id   = (string) ( $context['item_identifier'] ?? '' );

		return empty( self::$changed_identifiers[ $step ][ $id ] );
	}

	protected function executeFetch( array $config, ExecutionContext $context ): array|\WP_Error {
		$this->requests_sent = 0;
		$this->block         = null;
		$flow_step_id        = (string) ( $context->getFlowStepId() ?? '' );
		unset( self::$changed_identifiers[ $flow_step_id ] );

		$shards = $this->buildShards( $config );
		if ( empty( $shards ) ) {
			$context->log( 'error', 'AXS: Configure venue IDs or a location (lat,lng) to search' );
			return array();
		}

		$cooldown_key = $context->isFlow() && '' !== $flow_step_id
			? 'dme_axs_forbidden_' . md5( $context->getFlowId() . ':' . $flow_step_id )
			: '';
		$cooldown     = '' !== $cooldown_key ? get_transient( $cooldown_key ) : false;
		if ( is_array( $cooldown ) && ( $cooldown['retry_at'] ?? 0 ) > time() ) {
			$this->block = $cooldown;
			$this->recordBlock( $context, 0 );
			return $this->deferredResult();
		}

		$horizon_days = max( 0, (int) ( $config['horizon_days'] ?? 0 ) );
		$horizon_ts   = $horizon_days > 0 ? time() + ( $horizon_days * DAY_IN_SECONDS ) : 0;

		$raw_events = array();
		foreach ( $shards as $shard ) {
			$raw_events = array_merge( $raw_events, $this->fetchShard( $shard, $context, $horizon_ts ) );
			if ( null !== $this->currentBlock() ) {
				break;
			}
		}

		$block = $this->currentBlock();
		if ( null !== $block ) {
			if ( 403 === $block['status_code'] && '' !== $cooldown_key ) {
				$this->block['retry_at'] = time() + self::FORBIDDEN_COOLDOWN;
				set_transient( $cooldown_key, $this->block, self::FORBIDDEN_COOLDOWN );
				$context->log( 'warning', 'AXS: API returned HTTP 403; pausing requests for 24 hours. Check access from this site before resuming regular imports.', $this->block );
			}
			$this->recordBlock( $context, count( $raw_events ) );
			if ( empty( $raw_events ) ) {
				if ( isset( $this->block['retry_at'] ) ) {
					return $this->deferredResult();
				}

				return new \WP_Error(
					'axs_source_blocked',
					sprintf(
						'AXS API returned HTTP %d (%s); backing off until the next scheduled run.',
						(int) $block['status_code'],
						$block['reason']
					),
					$block
				);
			}
		}

		$include_non_music = ! empty( $config['include_non_music'] );
		$events            = array();
		$skipped           = array(
			'non_music' => 0,
			'past'      => 0,
			'horizon'   => 0,
			'filtered'  => 0,
			'duplicate' => 0,
		);

		foreach ( $raw_events as $raw_event ) {
			if ( ! is_array( $raw_event ) ) {
				continue;
			}
			if ( ! $include_non_music && ! self::isMusicEvent( $raw_event ) ) {
				++$skipped['non_music'];
				continue;
			}

			foreach ( $this->convertEvent( $raw_event ) as $event ) {
				$event = $this->applyVenueSourceAliases( $event );
				$key   = $event['source_item_id'];

				if ( '' === $key || '' === $event['title'] || $this->shouldSkipEventTitle( $event['title'] ) ) {
					++$skipped['filtered'];
					continue;
				}
				if ( isset( $events[ $key ] ) ) {
					// Same AXS event reached through two shards (overlapping venues or pages).
					++$skipped['duplicate'];
					continue;
				}
				if ( $this->isPastEvent( $event['startDate'] ) ) {
					++$skipped['past'];
					continue;
				}
				if ( $horizon_ts > 0 && '' !== $event['startDate'] && strtotime( $event['startDate'] ) > $horizon_ts ) {
					++$skipped['horizon'];
					continue;
				}

				$search_text = $event['title'] . ' ' . ( $event['description'] ?? '' );
				if ( ! $this->applyKeywordSearch( $search_text, (string) ( $config['search'] ?? '' ) )
					|| $this->applyExcludeKeywords( $search_text, (string) ( $config['exclude_keywords'] ?? '' ) ) ) {
					++$skipped['filtered'];
					continue;
				}

				$events[ $key ] = $event;
			}
		}

		$context->log(
			'info',
			'AXS: Mapped events',
			array(
				'raw_events' => count( $raw_events ),
				'eligible'   => count( $events ),
				'skipped'    => $skipped,
			)
		);

		if ( empty( $events ) ) {
			return isset( $this->block['retry_at'] ) ? $this->deferredResult() : array();
		}

		$items = array();
		foreach ( $events as $event ) {
			$items[] = $this->buildItem( $event, $context );
		}

		$items = self::sortItemsByStart( $items );
		$items = $this->selectChangedOrNew( $items, $config, $context );

		if ( empty( $items ) && isset( $this->block['retry_at'] ) ) {
			return $this->deferredResult();
		}

		return empty( $items ) ? array() : array( 'items' => $items );
	}

	private function deferredResult(): \WP_Error {
		return new \WP_Error( self::DEFERRED_ERROR, 'AXS API returned HTTP 403; requests are on cooldown.', $this->block );
	}

	/**
	 * Block evidence recorded by the current run, or null.
	 *
	 * @return array|null
	 */
	private function currentBlock(): ?array {
		return $this->block;
	}

	/**
	 * Build query shards from settings: one per venue ID, else one geo search.
	 *
	 * @param array $config Handler config.
	 * @return array<int,array<string,string|int>> Query parameter sets.
	 */
	private function buildShards( array $config ): array {
		$venue_ids = AxsSettings::parseVenueIds( (string) ( $config['venue_ids'] ?? '' ) );
		if ( ! empty( $venue_ids ) ) {
			return array_map(
				static fn( string $venue_id ): array => array( 'venueId' => $venue_id ),
				$venue_ids
			);
		}

		$coords = $this->parseCoordinates( (string) ( $config['location'] ?? '' ) );
		if ( false === $coords ) {
			return array();
		}

		return array(
			array(
				'lat'    => (string) $coords['lat'],
				'long'   => (string) $coords['lng'],
				'radius' => max( 1, (int) ( $config['radius'] ?? self::DEFAULT_RADIUS ) ),
			),
		);
	}

	/**
	 * Page through one query shard.
	 *
	 * Stops at meta.total, an empty page, the page cap, a page entirely past
	 * the horizon, or a block response.
	 *
	 * @param array            $shard      Shard query parameters.
	 * @param ExecutionContext $context    Execution context.
	 * @param int              $horizon_ts Horizon timestamp (0 = none).
	 * @return array Raw AXS events.
	 */
	private function fetchShard( array $shard, ExecutionContext $context, int $horizon_ts ): array {
		$events = array();
		$page   = 1;

		while ( true ) {
			$data = $this->requestPage( $shard, $page, $context );
			if ( null === $data ) {
				break;
			}

			$page_events = $data['events'];
			$events      = array_merge( $events, $page_events );
			$total       = (int) ( $data['meta']['total'] ?? 0 );
			$has_more    = ! empty( $page_events ) && ( $page * self::PAGE_SIZE ) < $total;

			if ( $has_more && $horizon_ts > 0 && self::allPastHorizon( $page_events, $horizon_ts ) ) {
				$context->log( 'info', 'AXS: Pagination stopped at configured horizon', array_merge( $shard, array( 'page' => $page ) ) );
				break;
			}

			if ( $has_more && $page >= self::MAX_PAGES ) {
				$context->log(
					'warning',
					'AXS: Query exceeds pagination cap; events will be truncated',
					array_merge(
						$shard,
						array(
							'pages_fetched' => $page,
							'max_pages'     => self::MAX_PAGES,
							'total'         => $total,
						)
					)
				);
				break;
			}

			if ( ! $has_more ) {
				break;
			}
			++$page;
		}

		$context->log(
			'info',
			'AXS: Pagination complete',
			array_merge(
				$shard,
				array(
					'pages'  => $page,
					'events' => count( $events ),
				)
			)
		);

		return $events;
	}

	/**
	 * Whether every event on a page starts after the horizon.
	 *
	 * @param array $page_events Raw events.
	 * @param int   $horizon_ts  Horizon timestamp.
	 */
	private static function allPastHorizon( array $page_events, int $horizon_ts ): bool {
		foreach ( $page_events as $event ) {
			$ts = strtotime( (string) ( $event['eventDateTimeUTC'] ?? $event['eventDateTime'] ?? '' ) . ' UTC' );
			if ( false === $ts || $ts <= $horizon_ts ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Request and decode one API page, with token refresh and block detection.
	 *
	 * @param array            $shard   Shard parameters.
	 * @param int              $page    Page number (1-based).
	 * @param ExecutionContext $context Execution context.
	 * @return array|null Decoded body with `events` list, or null.
	 */
	private function requestPage( array $shard, int $page, ExecutionContext $context ): ?array {
		$token  = self::accessToken();
		$result = $this->apiGet( $shard, $page, $token );

		if ( 401 === (int) ( $result['status_code'] ?? 0 ) ) {
			$fresh = $this->discoverAccessToken( $context );
			if ( '' !== $fresh && $fresh !== $token ) {
				$result = $this->apiGet( $shard, $page, $fresh );
			}
			if ( 401 === (int) ( $result['status_code'] ?? 0 ) ) {
				$this->markBlocked( 401, 'access_token_rejected', $result, $page );
				$context->log( 'error', 'AXS: Public access token rejected and no fresh token found', array( 'page' => $page ) );
				return null;
			}
		}

		if ( empty( $result['success'] ) ) {
			$status = (int) ( $result['status_code'] ?? 0 );
			if ( 429 === $status || 403 === $status ) {
				$this->markBlocked( $status, 429 === $status ? 'rate_limited' : 'forbidden', $result, $page );
				if ( 429 === $status ) {
					$context->log( 'warning', 'AXS: Rate limited; backing off for this run', $this->block );
				}
				return null;
			}

			$context->log(
				'error',
				'AXS: API request failed',
				array(
					'status_code' => $status,
					'error'       => $result['error'] ?? 'Unknown error',
					'page'        => $page,
				)
			);
			return null;
		}

		$data = json_decode( (string) ( $result['data'] ?? '' ), true );
		if ( ! is_array( $data ) || ! isset( $data['events'] ) || ! is_array( $data['events'] ) ) {
			$context->log( 'error', 'AXS: Unexpected API response shape', array( 'page' => $page ) );
			return null;
		}

		return $data;
	}

	/**
	 * Paced GET against the events API.
	 *
	 * @param array  $shard Shard parameters.
	 * @param int    $page  Page number.
	 * @param string $token Access token.
	 * @return array HttpClient result.
	 */
	private function apiGet( array $shard, int $page, string $token ): array {
		$params = array_merge(
			array(
				'siteId' => self::SITE_ID,
				'rows'   => self::PAGE_SIZE,
				'page'   => $page,
			),
			$shard,
			array( 'access_token' => $token )
		);

		return $this->pacedGet(
			add_query_arg( $params, self::API_URL ),
			array(
				'Accept'          => 'application/json, text/plain, */*',
				'Accept-Language' => 'en-US,en;q=0.9',
				'Origin'          => 'https://www.axs.com',
				'Referer'         => 'https://www.axs.com/',
				'User-Agent'      => self::BROWSER_USER_AGENT,
			)
		);
	}

	/**
	 * GET with a polite pause before every request after the first.
	 *
	 * @param string $url     URL.
	 * @param array  $headers Request headers.
	 * @return array HttpClient result.
	 */
	private function pacedGet( string $url, array $headers ): array {
		if ( $this->requests_sent > 0 ) {
			/**
			 * Filter the pause between AXS requests, in milliseconds.
			 *
			 * @param int $delay_ms Delay in milliseconds.
			 */
			$delay_ms = max( 0, (int) apply_filters( 'data_machine_events_axs_request_delay_ms', self::DEFAULT_REQUEST_DELAY_MS ) );
			if ( $delay_ms > 0 ) {
				usleep( $delay_ms * 1000 );
			}
		}
		++$this->requests_sent;

		return $this->httpGet(
			$url,
			array(
				'headers'                   => $headers,
				'timeout'                   => 30,
				'log_response_body_preview' => false,
			)
		);
	}

	/**
	 * Current API access token (cached refresh, else the shipped public token).
	 */
	public static function accessToken(): string {
		$cached = get_transient( self::TOKEN_TRANSIENT );
		$token  = is_string( $cached ) && '' !== $cached ? $cached : self::PUBLIC_ACCESS_TOKEN;

		/**
		 * Filter the AXS API access token.
		 *
		 * @param string $token Access token.
		 */
		return (string) apply_filters( 'data_machine_events_axs_access_token', $token );
	}

	/**
	 * Re-read the public token from the axs.com homepage.
	 *
	 * The homepage answers bots with a Cloudflare challenge page (HTTP 403),
	 * but that page still embeds the frontend's api.axs.com token, so the body
	 * is read regardless of status. No challenge is solved.
	 *
	 * @param ExecutionContext $context Execution context.
	 * @return string Fresh token, or '' when none was found.
	 */
	private function discoverAccessToken( ExecutionContext $context ): string {
		$result = $this->pacedGet(
			self::TOKEN_DISCOVERY_URL,
			array(
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
				'Accept-Language' => 'en-US,en;q=0.9',
				'User-Agent'      => self::BROWSER_USER_AGENT,
			)
		);

		$token = self::extractAccessToken( (string) ( $result['data'] ?? '' ) );
		if ( '' !== $token ) {
			set_transient( self::TOKEN_TRANSIENT, $token, DAY_IN_SECONDS );
			$context->log( 'info', 'AXS: Refreshed public access token from axs.com' );
		}

		return $token;
	}

	/**
	 * Extract the api.axs.com access token from an axs.com page.
	 *
	 * @param string $html Page body.
	 * @return string Token or ''.
	 */
	public static function extractAccessToken( string $html ): string {
		if ( preg_match( '#api\.axs\.com/[^"\'\s]*[?&]access_token=([a-f0-9]{16,64})#i', $html, $match ) ) {
			return strtolower( $match[1] );
		}
		return '';
	}

	/**
	 * Remember why the run stopped requesting.
	 *
	 * @param int    $status_code HTTP status.
	 * @param string $reason      Block reason token.
	 * @param array  $result      HttpClient result.
	 * @param int    $page        Page that was blocked.
	 */
	private function markBlocked( int $status_code, string $reason, array $result, int $page ): void {
		$retry_after = '';
		$headers     = $result['headers'] ?? array();
		if ( is_object( $headers ) && method_exists( $headers, 'offsetGet' ) ) {
			$retry_after = (string) ( $headers->offsetGet( 'retry-after' ) ?? '' );
		} elseif ( is_array( $headers ) ) {
			$retry_after = (string) ( $headers['retry-after'] ?? $headers['Retry-After'] ?? '' );
		}

		$body      = (string) ( $result['data'] ?? '' );
		$challenge = ( false !== stripos( $body, '_cf_chl_opt' ) || false !== stripos( $body, 'cf_challenge' ) ) ? 'cloudflare_managed_challenge' : '';

		$this->block = array(
			'source'      => self::HANDLER_SLUG,
			'host'        => 'api.axs.com',
			'status_code' => $status_code,
			'reason'      => $reason,
			'challenge'   => $challenge,
			'retry_after' => $retry_after,
			'page'        => $page,
		);
	}

	/**
	 * Record block evidence in the run's step result.
	 *
	 * @param ExecutionContext $context        Execution context.
	 * @param int              $events_fetched Events fetched before the block.
	 */
	private function recordBlock( ExecutionContext $context, int $events_fetched ): void {
		$job_id       = (int) ( $context->getJobId() ?? 0 );
		$flow_step_id = (string) ( $context->getFlowStepId() ?? '' );
		if ( $job_id <= 0 || '' === $flow_step_id || null === $this->block ) {
			return;
		}

		RunMetrics::recordStepResult(
			$job_id,
			$flow_step_id,
			array(
				'diagnostic_reason' => sprintf( 'axs_%s: HTTP %d', $this->block['reason'], (int) $this->block['status_code'] ),
				'source_block'      => array_merge( $this->block, array( 'events_fetched' => $events_fetched ) ),
			)
		);
	}

	/**
	 * Whether AXS files the event under the Music major category.
	 *
	 * @param array $raw Raw AXS event.
	 */
	public static function isMusicEvent( array $raw ): bool {
		foreach ( array( 1, 2, 3 ) as $n ) {
			if ( self::MUSIC_CATEGORY_ID === (string) ( $raw[ "majorCategoryId{$n}" ] ?? '' ) ) {
				return true;
			}
			if ( 0 === strcasecmp( 'Music', (string) ( $raw[ "majorCategoryId{$n}Label" ] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Map one raw AXS event to standardized events, one per occurrence.
	 *
	 * The primary date keeps the AXS event ID as its stable identity;
	 * `additionalDates` occurrences get `<eventId>@<local start>`.
	 *
	 * @param array $raw Raw AXS event.
	 * @return array<int,array> Standardized events.
	 */
	public function convertEvent( array $raw ): array {
		$event_id = trim( (string) ( $raw['eventId'] ?? '' ) );
		$base     = $this->mapEventFields( $raw );
		$timezone = (string) ( $raw['eventDateTimeZone'] ?? '' );
		$no_time  = ! empty( $raw['dateOnly'] ) || ! empty( $raw['hideEventTime'] );

		$events = array();
		$seen   = array();

		$occurrences = array( (string) ( $raw['eventDateTime'] ?? '' ) );
		foreach ( array_slice( (array) ( $raw['additionalDates'] ?? array() ), 0, self::MAX_OCCURRENCES ) as $extra ) {
			if ( is_array( $extra ) && ! empty( $extra['eventDateTime'] ) ) {
				$occurrences[] = (string) $extra['eventDateTime'];
			}
		}

		foreach ( $occurrences as $index => $local ) {
			if ( isset( $seen[ $local ] ) ) {
				continue;
			}
			$seen[ $local ] = true;

			$parts  = explode( 'T', $local );
			$parsed = $this->parseDateTimeLocal( $parts[0], $no_time ? '' : substr( (string) ( $parts[1] ?? '' ), 0, 5 ), $timezone );

			$event              = $base;
			$event['startDate'] = $parsed['date'];
			$event['startTime'] = $parsed['time'];
			if ( '' !== $event_id ) {
				$event['source_item_id'] = 0 === $index ? $event_id : $event_id . '@' . substr( $local, 0, 16 );
			}
			$events[] = $event;
		}

		return $events;
	}

	/**
	 * Map the occurrence-independent fields of an AXS event.
	 *
	 * @param array $raw Raw AXS event.
	 * @return array Standardized event fields.
	 */
	private function mapEventFields( array $raw ): array {
		$title_data = is_array( $raw['title'] ?? null ) ? $raw['title'] : array();
		$headliner  = self::plainText( (string) ( $title_data['headlinersText'] ?? '' ) );
		$support    = self::plainText( (string) ( $title_data['supportingText'] ?? '' ) );
		$title      = self::plainText( (string) ( $title_data['eventTitleText'] ?? '' ) );
		if ( '' === $title ) {
			$title = trim( $headliner . ( '' !== $support ? ' with ' . $support : '' ) );
		}

		$venue    = is_array( $raw['venue'] ?? null ) ? $raw['venue'] : array();
		$venue_id = trim( (string) ( $venue['venueId'] ?? '' ) );
		$coords   = '';
		if ( is_numeric( $venue['latitude'] ?? null ) && is_numeric( $venue['longitude'] ?? null ) ) {
			$coords = $venue['latitude'] . ',' . $venue['longitude'];
		}

		$ticketing  = is_array( $raw['ticketing'] ?? null ) ? $raw['ticketing'] : array();
		$ticket_url = self::canonicalEventUrl( (string) ( $ticketing['url'] ?? $ticketing['eventUrl'] ?? '' ), (string) ( $raw['eventId'] ?? '' ) );
		$timezone   = (string) ( $raw['eventDateTimeZone'] ?? $venue['timezone'] ?? '' );

		$event = array(
			'source_item_id'                => '',
			'title'                         => $this->sanitizeText( $title ),
			'startDate'                     => '',
			'endDate'                       => '',
			'startTime'                     => '',
			'endTime'                       => '',
			'venue'                         => $this->sanitizeText( self::plainText( (string) ( $venue['title'] ?? '' ) ) ),
			'organizer'                     => $this->sanitizeText( self::plainText( (string) ( $title_data['presentedByText'] ?? '' ) ) ),
			'price'                         => $this->extractPrice( $raw ),
			'ticketUrl'                     => $ticket_url,
			'source_url'                    => $ticket_url,
			'description'                   => $this->cleanHtml( (string) ( $raw['description'] ?? $raw['bio'] ?? '' ) ),
			'imageUrl'                      => self::imageUrl( $raw ),
			'ageRestriction'                => $this->sanitizeText( (string) ( $raw['age'] ?? '' ) ),
			'venueAddress'                  => $this->sanitizeText( (string) ( $venue['address'] ?? '' ) ),
			'venueCity'                     => $this->sanitizeText( (string) ( $venue['city'] ?? '' ) ),
			'venueState'                    => $this->sanitizeText( (string) ( $venue['state'] ?? '' ) ),
			'venueZip'                      => $this->sanitizeText( (string) ( $venue['postalCode'] ?? '' ) ),
			'venueCountry'                  => $this->sanitizeText( (string) ( $venue['countryCode'] ?? '' ) ),
			'venueWebsite'                  => $this->sanitizeUrl( (string) ( $venue['venueUrl'] ?? '' ) ),
			'venueCoordinates'              => $this->sanitizeText( $coords ),
			'venueTimezone'                 => $this->sanitizeText( $timezone ),
			VenueSourceAliases::EVENT_FIELD => '' !== $venue_id ? VenueSourceAliases::source_identity( self::HANDLER_SLUG, $venue_id ) : '',
		);

		$status = self::eventStatus( $ticketing );
		if ( '' !== $status ) {
			$event['eventStatus'] = $status;
		}
		if ( 7 === (int) ( $ticketing['statusId'] ?? 0 ) ) {
			$event['offerAvailability'] = 'SoldOut';
		}

		$support_acts        = preg_split( '/\s*,\s*/', $support );
		$lineup              = array_merge( array( $headliner ), false === $support_acts ? array() : $support_acts );
		$event['performers'] = array_values( array_filter( array_map( array( $this, 'sanitizeText' ), $lineup ) ) );

		return $event;
	}

	/**
	 * Map AXS ticketing status to a schema.org event status.
	 *
	 * Observed statusId values: 1 Buy Tickets / Coming Soon, 2 Cancelled,
	 * 5 Postponed, 7 Sold Out.
	 *
	 * @param array $ticketing Raw ticketing block.
	 * @return string Schema status or ''.
	 */
	public static function eventStatus( array $ticketing ): string {
		$status_id = (int) ( $ticketing['statusId'] ?? 0 );
		$label     = strtolower( (string) ( $ticketing['status'] ?? '' ) );

		if ( 2 === $status_id || str_contains( $label, 'cancel' ) ) {
			return 'EventCancelled';
		}
		if ( str_contains( $label, 'reschedul' ) ) {
			return 'EventRescheduled';
		}
		if ( 5 === $status_id || str_contains( $label, 'postpone' ) ) {
			return 'EventPostponed';
		}
		return '';
	}

	/**
	 * Canonical https AXS event URL without query string or fragment.
	 *
	 * @param string $url      Raw ticketing URL.
	 * @param string $event_id AXS event ID (fallback).
	 * @return string Canonical URL or ''.
	 */
	public static function canonicalEventUrl( string $url, string $event_id ): string {
		$url = trim( $url );
		if ( '' !== $url && str_starts_with( $url, '/' ) ) {
			$url = 'https://www.axs.com' . $url;
		}

		$parts = '' !== $url ? wp_parse_url( $url ) : false;
		if ( is_array( $parts ) && ! empty( $parts['host'] ) ) {
			$host = strtolower( (string) $parts['host'] );
			if ( 'axs.com' === $host ) {
				$host = 'www.axs.com';
			}
			return esc_url_raw( 'https://' . $host . ( $parts['path'] ?? '/' ) );
		}

		$event_id = trim( $event_id );
		return ctype_digit( $event_id ) ? 'https://www.axs.com/events/' . $event_id : '';
	}

	/**
	 * Price range from AXS's string prices ("$25.00", "£0"). Zero means unknown.
	 *
	 * @param array $raw Raw AXS event.
	 */
	private function extractPrice( array $raw ): string {
		$low  = self::parseAmount( $raw['ticketPriceLow'] ?? null );
		$high = self::parseAmount( $raw['ticketPriceHigh'] ?? null );
		if ( null === $low && null === $high ) {
			return '';
		}
		$currency = strtoupper( trim( (string) ( $raw['currency'] ?? 'USD' ) ) );
		return $this->formatStructuredPrice( $low ?? $high, $high ?? $low, '' !== $currency ? $currency : 'USD' );
	}

	/**
	 * Parse a positive amount from an AXS price string.
	 *
	 * @param mixed $value Raw value.
	 * @return float|null Amount, or null when missing or zero.
	 */
	private static function parseAmount( $value ): ?float {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$number = preg_replace( '/[^0-9.]/', '', (string) $value );
		if ( '' === $number || ! is_numeric( $number ) || (float) $number <= 0 ) {
			return null;
		}
		return (float) $number;
	}

	/**
	 * Preferred image from the AXS media map.
	 *
	 * @param array $raw Raw AXS event.
	 */
	private static function imageUrl( array $raw ): string {
		$media = is_array( $raw['media'] ?? null ) ? $raw['media'] : array();
		foreach ( array( '17', '18', '86', '1' ) as $size ) {
			if ( ! empty( $media[ $size ]['file_name'] ) ) {
				return esc_url_raw( (string) $media[ $size ]['file_name'] );
			}
		}
		return '';
	}

	/**
	 * Strip tags and decode entities from AXS display strings.
	 *
	 * @param string $value Raw value.
	 */
	private static function plainText( string $value ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Build one fan-out item for a standardized event.
	 *
	 * @param array            $event   Standardized event.
	 * @param ExecutionContext $context Execution context.
	 * @return array Item.
	 */
	private function buildItem( array $event, ExecutionContext $context ): array {
		$revision        = self::revision( $event );
		$legacy          = self::legacyRevisions( $event );
		$source_identity = EventSourceIdentity::resolve( $event, $context );
		$venue_metadata  = $this->extractVenueMetadata( $event );
		$engine_data     = $this->buildEventEngineData( $event, $venue_metadata );
		$source_item_id  = $event['source_item_id'];
		$this->stripVenueMetadataFromEvent( $event );

		return array(
			'legacy_revisions' => $legacy,
			'title'            => $event['title'],
			'content'          => wp_json_encode(
				array(
					'event'          => $event,
					'venue_metadata' => $venue_metadata,
					'import_source'  => self::HANDLER_SLUG,
				),
				JSON_PRETTY_PRINT
			),
			'metadata'         => array(
				'source_type'      => self::HANDLER_SLUG,
				'pipeline_id'      => $context->getPipelineId(),
				'flow_id'          => $context->getFlowId(),
				'original_title'   => $event['title'],
				'event_identifier' => $source_identity['event_identifier'],
				'item_identifier'  => $source_identity['item_identifier'],
				'source_revision'  => $revision,
				'axs_event_id'     => $source_item_id,
				'import_timestamp' => time(),
				'_engine_data'     => $engine_data,
			),
		);
	}

	/**
	 * Content revision of a standardized event (routing metadata excluded).
	 *
	 * @param array $event Standardized event.
	 */
	public static function revision( array $event ): string {
		return self::hashContent( self::revisionContent( $event ) );
	}

	/**
	 * Revisions releases before #4514 stored for this same event content.
	 *
	 * That shape had `artist` (the headliner) after `venue`, and `lineup` where
	 * `performers` stands now, only when AXS sent supporting text. The mapped
	 * event no longer tells the headliner from the support acts, so this returns
	 * every split that yields the current performer list. A bill of several acts
	 * always had a lineup, so a stored headliner-only revision does not match
	 * once support acts are added.
	 *
	 * @param array $event Standardized event.
	 * @return string[] Accepted legacy revision hashes.
	 */
	public static function legacyRevisions( array $event ): array {
		$content    = self::revisionContent( $event );
		$performers = (array) ( $content['performers'] ?? array() );
		$headliner  = $performers[0] ?? '';

		$splits = array(
			array( $headliner, $performers ),
			array( '', $performers ),
		);
		if ( count( $performers ) < 2 ) {
			$splits[] = array( $headliner, null );
		}

		$revisions = array();
		foreach ( $splits as list( $artist, $lineup ) ) {
			$legacy = array();
			foreach ( $content as $name => $value ) {
				if ( 'performers' !== $name ) {
					$legacy[ $name ] = $value;
				} elseif ( null !== $lineup ) {
					$legacy['lineup'] = $lineup;
				}
				if ( 'venue' === $name ) {
					$legacy['artist'] = $artist;
				}
			}
			$revisions[] = self::hashContent( $legacy );
		}

		return array_values( array_unique( $revisions ) );
	}

	/**
	 * Select the revision fields from an event, keyed by hashed name.
	 *
	 * @param array $event Standardized event.
	 * @return array Revision input in hash order.
	 */
	private static function revisionContent( array $event ): array {
		$content = array();
		foreach ( self::REVISION_FIELDS as $name => $event_key ) {
			if ( array_key_exists( $event_key, $event ) ) {
				$content[ $name ] = $event[ $event_key ];
			}
		}

		return $content;
	}

	/**
	 * Hash revision input in its given order.
	 *
	 * @param array $content Revision input keyed by hashed name.
	 * @return string Revision hash.
	 */
	private static function hashContent( array $content ): string {
		return hash( 'sha256', (string) wp_json_encode( $content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Keep new items and processed items whose revision changed.
	 *
	 * Processed items with an unchanged revision drop out; changed ones are
	 * flagged for the reprocess filter so core dedup lets them through, and
	 * the upsert updates the existing post through the stable AXS identity.
	 * Revisions are recorded only for items this run emits (after the
	 * max_items cap), so an item cut by the cap keeps its old revision.
	 *
	 * @param array            $items   Items sorted nearest-first.
	 * @param array            $config  Handler config.
	 * @param ExecutionContext $context Execution context.
	 * @return array Items to emit.
	 */
	private function selectChangedOrNew( array $items, array $config, ExecutionContext $context ): array {
		$flow_step_id = (string) ( $context->getFlowStepId() ?? '' );
		if ( ! $context->isFlow() || '' === $flow_step_id ) {
			return $items;
		}

		$namespace = self::trackingNamespace( $flow_step_id );
		$stored    = $this->storedRevisions( $namespace );

		$changed = array();
		foreach ( $items as $item ) {
			$axs_id   = (string) $item['metadata']['axs_event_id'];
			$accepted = array_merge( array( (string) $item['metadata']['source_revision'] ), $item['legacy_revisions'] );
			if ( isset( $stored[ $axs_id ] ) && ! in_array( $stored[ $axs_id ], $accepted, true ) ) {
				$changed[ (string) $item['metadata']['item_identifier'] ] = true;
			}
		}
		self::$changed_identifiers[ $flow_step_id ] = $changed;

		$classification = $context->classifySourceItems( array_map( static fn( array $item ): string => (string) $item['metadata']['item_identifier'], $items ) );
		$decisions      = $classification['classifications'];
		$max_items      = max( 0, (int) ( $config['max_items'] ?? $this->getDefaultMaxItems() ) );
		$selected       = array();
		$tracker        = new TrackedItems();
		$unchanged      = 0;

		foreach ( $items as $index => $item ) {
			$decision = $decisions[ $index ] ?? array();
			$axs_id   = (string) $item['metadata']['axs_event_id'];
			$revision = (string) $item['metadata']['source_revision'];

			if ( empty( $decision['selected'] ) ) {
				if ( ! empty( $decision['processed'] ) && ! isset( $stored[ $axs_id ] ) ) {
					// Processed before revisions were tracked: baseline it.
					$this->trackRevision( $tracker, $namespace, $axs_id, $revision, $item );
				}
				++$unchanged;
				continue;
			}

			if ( $max_items > 0 && count( $selected ) >= $max_items ) {
				continue;
			}

			$selected[] = $item;
			$this->trackRevision( $tracker, $namespace, $axs_id, $revision, $item );
		}

		$context->log(
			'info',
			sprintf( 'AXS: %d new or changed events selected', count( $selected ) ),
			array(
				'changed'   => count( $changed ),
				'unchanged' => $unchanged,
			)
		);

		return $selected;
	}

	/**
	 * Tracked-items namespace for one flow step.
	 *
	 * @param string $flow_step_id Flow step ID.
	 */
	public static function trackingNamespace( string $flow_step_id ): string {
		$token = strtolower( 'event_import:axs:' . $flow_step_id );
		$token = (string) preg_replace( '/[^a-z0-9_:\/\.-]+/', '-', $token );
		return substr( trim( $token, '-' ), 0, 191 );
	}

	/**
	 * Load stored revisions for a namespace keyed by AXS item ID.
	 *
	 * @param string $item_namespace Tracking namespace.
	 * @return array<string,string>
	 */
	private function storedRevisions( string $item_namespace ): array {
		$tracker   = new TrackedItems();
		$revisions = array();
		for ( $offset = 0; $offset < 10000; $offset += 500 ) {
			$rows = $tracker->list(
				array(
					'namespace' => $item_namespace,
					'limit'     => 500,
					'offset'    => $offset,
				)
			);
			foreach ( $rows as $row ) {
				$revisions[ (string) $row['item_id'] ] = (string) ( $row['source_revision'] ?? '' );
			}
			if ( count( $rows ) < 500 ) {
				break;
			}
		}
		return $revisions;
	}

	/**
	 * Store the revision emitted for an AXS item.
	 *
	 * @param TrackedItems $tracker        Repository.
	 * @param string       $item_namespace Namespace.
	 * @param string       $axs_id         AXS item ID.
	 * @param string       $revision       Revision hash.
	 * @param array        $item           Item.
	 */
	private function trackRevision( TrackedItems $tracker, string $item_namespace, string $axs_id, string $revision, array $item ): void {
		$tracker->upsert(
			array(
				'namespace'       => $item_namespace,
				'item_id'         => $axs_id,
				'item_type'       => 'event',
				'state'           => TrackedItems::STATE_QUEUED,
				'source_ref'      => (string) ( $item['metadata']['_engine_data']['ticketUrl'] ?? '' ),
				'source_revision' => $revision,
			)
		);
	}

	/**
	 * Sort items by event start, nearest first (stable).
	 *
	 * @param array $items Items with `_engine_data` metadata.
	 * @return array Sorted items.
	 */
	public static function sortItemsByStart( array $items ): array {
		$keyed = array();
		foreach ( array_values( $items ) as $index => $item ) {
			$event   = $item['metadata']['_engine_data'] ?? array();
			$start   = trim( ( $event['startDate'] ?? '' ) . ' ' . ( $event['startTime'] ?? '' ) );
			$keyed[] = array(
				'key'   => '' !== $start ? $start : '9999-12-31',
				'index' => $index,
				'item'  => $item,
			);
		}

		usort(
			$keyed,
			static function ( array $a, array $b ): int {
				$cmp = strcmp( $a['key'], $b['key'] );
				return 0 !== $cmp ? $cmp : $a['index'] <=> $b['index'];
			}
		);

		return array_column( $keyed, 'item' );
	}
}
