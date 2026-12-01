<?php
/**
 * Songkick Event Import Handler
 *
 * Imports upcoming events from Songkick's public listing pages: metro-area
 * calendars (city coverage), artist calendars (tour coverage) and venue
 * calendars. Songkick's official API no longer issues keys, so the handler
 * reads the schema.org MusicEvent JSON-LD Songkick embeds in each listing
 * row, follows `?page=N` pagination politely and stops on the first block
 * response, recording the reason in run metrics.
 *
 * See docs/songkick-handler.md for the reachability decision record.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\Songkick
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\Songkick;

use DataMachine\Core\ExecutionContext;
use DataMachine\Core\RunMetrics;
use DataMachine\Core\Steps\HandlerRegistrationTrait;
use DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler;
use DataMachineEvents\Utilities\EventSourceIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Songkick extends EventImportHandler {

	use HandlerRegistrationTrait;

	/** Handler slug. */
	const HANDLER = 'songkick';

	/** Default listing pages fetched per run (Songkick lists 50 events per page). */
	const DEFAULT_MAX_PAGES = 5;

	/** Hard ceiling on listing pages per run, whatever the flow config says. */
	const MAX_PAGES = 20;

	/** Default per-run fan-out bound; every item goes through an AI step. */
	const DEFAULT_MAX_ITEMS = 50;

	/** Default delay between page requests, in milliseconds. */
	const DEFAULT_DELAY_MS = 2000;

	/** Minimum delay between page requests, in milliseconds. */
	const MIN_DELAY_MS = 1000;

	/** Statuses treated as rate limiting or bot blocking. */
	const BLOCK_STATUSES = array( 403, 406, 429, 503 );

	/** Default backoff after a 429 without Retry-After, in seconds. */
	const RATE_LIMIT_BACKOFF = 3600;

	/** Backoff after a 403/406/503 block on one listing, in seconds. */
	const BLOCK_BACKOFF = 1800;

	/** Transient prefix for backoff windows. */
	const BACKOFF_TRANSIENT = 'dme_songkick_backoff_';

	/** Browser-like user agent; Songkick returns empty 406s to non-browser agents on uncached pages. */
	const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

	public function __construct() {
		parent::__construct( self::HANDLER );

		self::registerHandler(
			self::HANDLER,
			'event_import',
			self::class,
			__( 'Songkick Listings', 'data-machine-events' ),
			__( 'Import upcoming events from a public Songkick metro-area, artist or venue calendar', 'data-machine-events' ),
			false,
			null,
			SongkickSettings::class,
			null
		);
	}

	protected function getSourceInventoryCapabilities(): array {
		return array(
			'stable_ids'            => true,
			'supports_query_shards' => false,
			'bounded_by'            => array( 'metro_area', 'artist', 'venue' ),
			'pagination'            => 'page',
			'max_pages'             => self::MAX_PAGES,
		);
	}

	protected function getDefaultMaxItems(): int {
		return self::DEFAULT_MAX_ITEMS;
	}

	protected function executeFetch( array $config, ExecutionContext $context ): array|\WP_Error {
		$listing = SongkickListingParser::normalizeListingUrl( (string) ( $config['source_url'] ?? '' ) );
		if ( null === $listing ) {
			$context->log( 'error', 'Songkick: source_url is not a Songkick metro-area, artist or venue URL', array( 'source_url' => $config['source_url'] ?? '' ) );
			return new \WP_Error( 'songkick_invalid_source_url', 'Songkick source_url must be a songkick.com metro-areas, artists or venues URL.' );
		}

		$backoff = $this->activeBackoff( $listing['url'] );
		if ( null !== $backoff ) {
			$metrics = array(
				'listing_kind'  => $listing['kind'],
				'listing_url'   => $listing['url'],
				'pages_fetched' => 0,
				'blocked'       => true,
				'block_status'  => (int) $backoff['status'],
				'block_reason'  => 'backoff_active: ' . $backoff['reason'],
				'backoff_until' => gmdate( 'c', (int) $backoff['until'] ),
			);
			$this->recordSourceMetrics( $context, $metrics );
			$context->log( 'warning', 'Songkick: Skipping fetch while backoff is active', $metrics );
			return new \WP_Error( 'songkick_backoff', 'Songkick backoff active until ' . $metrics['backoff_until'] . ' (' . $backoff['reason'] . ').' );
		}

		$max_pages  = min( self::MAX_PAGES, max( 1, (int) ( $config['max_pages'] ?? self::DEFAULT_MAX_PAGES ) ) );
		$delay_ms   = max( self::MIN_DELAY_MS, (int) ( $config['request_delay_ms'] ?? self::DEFAULT_DELAY_MS ) );
		$horizon    = max( 0, (int) ( $config['horizon_days'] ?? 0 ) );
		$horizon_ts = $horizon > 0 ? strtotime( 'today' ) + ( $horizon * DAY_IN_SECONDS ) : 0;

		$metrics = array(
			'listing_kind'      => $listing['kind'],
			'listing_url'       => $listing['url'],
			'pages_fetched'     => 0,
			'raw_events'        => 0,
			'unmappable_events' => 0,
			'duplicate_events'  => 0,
			'past_events'       => 0,
			'beyond_horizon'    => 0,
			'stop_reason'       => '',
			'blocked'           => false,
			'block_status'      => 0,
			'block_reason'      => '',
			'max_pages'         => $max_pages,
			'request_delay_ms'  => $delay_ms,
		);

		$events  = array();
		$seen    = array();
		$referer = 'https://' . SongkickListingParser::HOST . '/';
		$page    = 1;

		while ( true ) {
			if ( $page > 1 ) {
				$this->pause( $delay_ms );
			}

			$url    = SongkickListingParser::pageUrl( $listing['url'], $page );
			$result = $this->httpGet(
				$url,
				array(
					'timeout' => 30,
					'headers' => array(
						'User-Agent'      => self::USER_AGENT,
						'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
						'Accept-Language' => 'en-GB,en;q=0.9',
						'Referer'         => $referer,
					),
					'context' => 'Songkick',
				)
			);

			$status = (int) ( $result['status_code'] ?? 0 );
			if ( empty( $result['success'] ) || 200 !== $status ) {
				if ( in_array( $status, self::BLOCK_STATUSES, true ) ) {
					$reason                  = self::blockReason( $status, $result );
					$metrics['blocked']      = true;
					$metrics['block_status'] = $status;
					$metrics['block_reason'] = $reason;
					$metrics['stop_reason']  = 'blocked';
					$this->startBackoff( $listing['url'], $status, $reason, $result );
					$context->log( 'warning', 'Songkick: Listing request blocked; backing off', array(
						'page'   => $page,
						'status' => $status,
						'reason' => $reason,
						'url'    => $url,
					) );
				} else {
					$metrics['stop_reason'] = 'http_error';
					$context->log( 'error', 'Songkick: Listing request failed', array(
						'page'   => $page,
						'status' => $status,
						'error'  => $result['error'] ?? '',
						'url'    => $url,
					) );
				}
				break;
			}

			++$metrics['pages_fetched'];
			$parsed                        = SongkickListingParser::parsePage( (string) ( $result['data'] ?? '' ) );
			$metrics['raw_events']        += $parsed['raw_count'];
			$metrics['unmappable_events'] += $parsed['unmappable'];

			if ( 0 === $parsed['raw_count'] ) {
				$metrics['stop_reason'] = 'empty_page';
				break;
			}

			$page_in_horizon = 0;
			foreach ( $parsed['events'] as $event ) {
				$id = $event['source_item_id'];
				if ( isset( $seen[ $id ] ) ) {
					++$metrics['duplicate_events'];
					continue;
				}
				$seen[ $id ] = true;

				$last_day = '' !== $event['endDate'] ? $event['endDate'] : $event['startDate'];
				if ( $this->isPastEvent( $last_day ) ) {
					++$metrics['past_events'];
					continue;
				}

				if ( $horizon_ts > 0 && strtotime( $event['startDate'] ) > $horizon_ts ) {
					++$metrics['beyond_horizon'];
					continue;
				}

				++$page_in_horizon;
				$events[] = $event;
			}

			if ( $horizon_ts > 0 && 0 === $page_in_horizon && ! empty( $parsed['events'] ) ) {
				// Listings are date-ordered, so later pages are past the horizon too.
				$metrics['stop_reason'] = 'horizon';
				break;
			}

			if ( ! $parsed['has_next'] ) {
				$metrics['stop_reason'] = 'last_page';
				break;
			}

			if ( $page >= $max_pages ) {
				$metrics['stop_reason'] = 'page_cap';
				$context->log( 'info', 'Songkick: Page cap reached; later pages wait for a later run or a higher cap', array( 'max_pages' => $max_pages ) );
				break;
			}

			$referer = $url;
			++$page;
		}

		$items = $this->buildItems( $events, $config, $context );

		$metrics['eligible_events'] = count( $items );
		$this->recordSourceMetrics( $context, $metrics );
		$context->log( 'info', 'Songkick: Fetch complete', $metrics );

		if ( empty( $items ) && $metrics['blocked'] && 0 === $metrics['pages_fetched'] ) {
			return new \WP_Error(
				'songkick_blocked',
				sprintf( 'Songkick blocked the listing request (HTTP %d: %s).', $metrics['block_status'], $metrics['block_reason'] )
			);
		}

		if ( empty( $items ) ) {
			return array();
		}

		return array( 'items' => \DataMachineEvents\Steps\EventImport\Handlers\DiceFm\DiceFm::sortItemsByStart( $items ) );
	}

	/**
	 * Turn standardized events into fetch items with deterministic identity.
	 *
	 * @param array            $events  Standardized events.
	 * @param array            $config  Handler config.
	 * @param ExecutionContext $context Execution context.
	 * @return array Fetch items.
	 */
	private function buildItems( array $events, array $config, ExecutionContext $context ): array {
		$items = array();
		foreach ( $events as $event ) {
			$event = $this->applyVenueSourceAliases( $event );

			if ( '' === $event['title'] || $this->shouldSkipEventTitle( $event['title'] ) ) {
				continue;
			}

			$search_text = $event['title'] . ' ' . implode( ' ', (array) ( $event['lineup'] ?? array() ) );
			if ( ! $this->applyKeywordSearch( $search_text, (string) ( $config['search'] ?? '' ) ) ) {
				continue;
			}
			if ( $this->applyExcludeKeywords( $search_text, (string) ( $config['exclude_keywords'] ?? '' ) ) ) {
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
						'import_source'  => self::HANDLER,
					),
					JSON_PRETTY_PRINT
				),
				'metadata' => array(
					'source_type'      => self::HANDLER,
					'pipeline_id'      => $context->getPipelineId(),
					'flow_id'          => $context->getFlowId(),
					'original_title'   => $event['title'],
					'source_url'       => $event['source_url'],
					'event_identifier' => $identity['event_identifier'],
					'item_identifier'  => $identity['item_identifier'],
					'import_timestamp' => time(),
					'_engine_data'     => $engine_data,
				),
			);
		}
		return $items;
	}

	/**
	 * Human-readable block reason for run metrics.
	 *
	 * @param int   $status HTTP status.
	 * @param array $result HttpClient result.
	 */
	public static function blockReason( int $status, array $result ): string {
		$server = self::header( $result, 'x-served-by' );
		$edge   = '' !== $server ? ' via ' . $server : '';
		switch ( $status ) {
			case 429:
				return 'rate_limited' . $edge;
			case 406:
				return 'cdn_bot_filter_406_empty_body' . $edge;
			case 403:
				return 'forbidden' . $edge;
			default:
				return 'service_unavailable' . $edge;
		}
	}

	/**
	 * Active backoff for this listing or the whole host, if any.
	 *
	 * @param string $listing_url Normalized listing URL.
	 * @return array{until: int, status: int, reason: string}|null
	 */
	private function activeBackoff( string $listing_url ): ?array {
		foreach ( array( 'host', md5( $listing_url ) ) as $key ) {
			$backoff = get_transient( self::BACKOFF_TRANSIENT . $key );
			if ( is_array( $backoff ) && (int) ( $backoff['until'] ?? 0 ) > time() ) {
				return array(
					'until'  => (int) $backoff['until'],
					'status' => (int) ( $backoff['status'] ?? 0 ),
					'reason' => (string) ( $backoff['reason'] ?? '' ),
				);
			}
		}
		return null;
	}

	/**
	 * Start a backoff window. 429s pause every Songkick flow (host-wide);
	 * 403/406/503 pause only the listing that was refused.
	 *
	 * @param string $listing_url Normalized listing URL.
	 * @param int    $status      HTTP status.
	 * @param string $reason      Block reason.
	 * @param array  $result      HttpClient result.
	 */
	private function startBackoff( string $listing_url, int $status, string $reason, array $result ): void {
		$seconds = self::BLOCK_BACKOFF;
		$key     = md5( $listing_url );
		if ( 429 === $status ) {
			$key         = 'host';
			$retry_after = self::header( $result, 'retry-after' );
			$seconds     = is_numeric( $retry_after ) ? max( 60, min( DAY_IN_SECONDS, (int) $retry_after ) ) : self::RATE_LIMIT_BACKOFF;
		}
		set_transient(
			self::BACKOFF_TRANSIENT . $key,
			array(
				'until'  => time() + $seconds,
				'status' => $status,
				'reason' => $reason,
			),
			$seconds
		);
	}

	/**
	 * Read a response header from an HttpClient result.
	 *
	 * @param array  $result HttpClient result.
	 * @param string $name   Lowercase header name.
	 */
	private static function header( array $result, string $name ): string {
		$headers = $result['headers'] ?? array();
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}
		if ( $headers instanceof \ArrayAccess ) {
			$value = $headers[ $name ] ?? '';
		} else {
			$headers = array_change_key_case( (array) $headers, CASE_LOWER );
			$value   = $headers[ $name ] ?? '';
		}
		return is_array( $value ) ? (string) reset( $value ) : (string) $value;
	}

	/**
	 * Record Songkick fetch metrics on the job's step result.
	 *
	 * @param ExecutionContext $context Execution context.
	 * @param array            $metrics Metrics.
	 */
	protected function recordSourceMetrics( ExecutionContext $context, array $metrics ): void {
		$job_id       = (int) ( $context->getJobId() ?? 0 );
		$flow_step_id = (string) ( $context->getFlowStepId() ?? '' );
		if ( $job_id <= 0 || '' === $flow_step_id ) {
			return;
		}
		RunMetrics::recordStepResult( $job_id, $flow_step_id, array( 'songkick' => $metrics ) );
	}

	/**
	 * Polite delay between listing page requests.
	 *
	 * @param int $milliseconds Delay.
	 */
	protected function pause( int $milliseconds ): void {
		usleep( $milliseconds * 1000 );
	}
}
