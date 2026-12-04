<?php
/**
 * Ticketmaster Discovery API integration with batch processing
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster;

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\Database\TrackedItems\TrackedItems;
use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Core\VenueSourceAliases;
use DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler;
use DataMachineEvents\Steps\EventImport\JunkPayloadFilter;
use DataMachine\Core\Steps\HandlerRegistrationTrait;
use function DataMachineEvents\Core\data_machine_events_is_affiliate_ticket_url;
use function DataMachineEvents\Core\datamachine_unwrap_affiliate_url_faithful;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Batch processing with Discovery API v2 integration.
 *
 * Returns all eligible events as DataPackets. The pipeline engine
 * fans each one out into its own child job automatically.
 */
class Ticketmaster extends EventImportHandler {

	use HandlerRegistrationTrait;

	const API_BASE = 'https://app.ticketmaster.com/discovery/v2/';

	const DEFAULT_PARAMS = array(
		'size' => 50,
		'sort' => 'date,asc',
		'page' => 0,
	);

	const MAX_PAGE = 19;

	/**
	 * Maximum consecutive date windows one geo query is split into when its
	 * totalElements exceeds the deep-paging reach (#4108).
	 */
	const MAX_DATE_WINDOWS = 12;

	/** First date-window span tried when splitting a geo query, in days. */
	const INITIAL_WINDOW_DAYS = 14;

	/** Maximum attraction IDs in one artist-mode Discovery query. */
	const ATTRACTION_IDS_PER_QUERY = 25;

	/**
	 * Bound the default child-job fan-out from one city flow run.
	 */
	const DEFAULT_MAX_ITEMS = 100;

	/**
	 * Maximum number of retry attempts when the Discovery API answers HTTP 429
	 * (spike-arrest). Ticketmaster's spike-arrest window is short (rate is
	 * expressed per-second/per-minute), so a few bounded retries reliably clear
	 * it without hard-failing the job or losing import volume.
	 */
	const RATE_LIMIT_MAX_RETRIES = 3;

	/**
	 * Base back-off in seconds for the first 429 retry. Subsequent retries grow
	 * exponentially (base, base*2, base*4, ...) with added jitter so that the
	 * many per-city geo-radius pipelines that tripped the limit together do not
	 * all wake up and re-fire on the same instant.
	 */
	const RATE_LIMIT_BACKOFF_BASE_SECONDS = 1;

	/**
	 * Upper bound on a single back-off sleep, in seconds. Keeps a job from
	 * parking on a sleep() longer than is useful inside one fetch run.
	 */
	const RATE_LIMIT_BACKOFF_MAX_SECONDS = 8;

	/**
	 * Junk / test-payload matcher. Vendor-agnostic; Ticketmaster's own junk
	 * patterns are seeded via register_junk_patterns() so no vendor string
	 * leaks into the generic filter.
	 *
	 * @var JunkPayloadFilter
	 */
	private JunkPayloadFilter $junk_filter;

	public function __construct() {
		parent::__construct( 'ticketmaster' );

		self::registerHandler(
			'ticketmaster',
			'event_import',
			self::class,
			__( 'Ticketmaster Events', 'data-machine-events' ),
			__( 'Import events from Ticketmaster Discovery API with venue data', 'data-machine-events' ),
			true,
			TicketmasterAuth::class,
			TicketmasterSettings::class,
			null
		);

		$this->junk_filter = new JunkPayloadFilter();
		add_filter( 'data_machine_events_junk_payload_patterns', array( $this, 'register_junk_patterns' ), 10, 2 );
	}

	/**
	 * Seed the junk/test-payload pattern table with Ticketmaster defaults.
	 *
	 * Layer purity: this is the only place Ticketmaster-specific junk strings
	 * live. The matcher (JunkPayloadFilter) stays vendor-agnostic and pattern
	 * buckets are filterable by site code via the same filter.
	 *
	 * @param array  $patterns    Existing pattern buckets.
	 * @param string $source_type Source handler slug.
	 * @return array
	 */
	public function register_junk_patterns( array $patterns, string $source_type ): array {
		if ( 'ticketmaster' !== $source_type ) {
			return $patterns;
		}

		$patterns['honor_test_flag'] = $patterns['honor_test_flag'] ?? true;

		$patterns['id'] = array_merge(
			(array) ( $patterns['id'] ?? array() ),
			array(
				// Ticketmaster internal QA / placeholder event IDs (e.g. CCPER-2756).
				'CCPER-',
			)
		);

		$patterns['title'] = array_merge(
			(array) ( $patterns['title'] ?? array() ),
			array(
				// Test ID frequently embedded in placeholder titles.
				'CCPER-',
				// Ticketmaster placeholder event title fragment.
				'Standalone Upsell',
				// Generic placeholder title.
				'Test Event',
			)
		);

		$patterns['title_prefix_no_artist'] = array_merge(
			(array) ( $patterns['title_prefix_no_artist'] ?? array() ),
			array(
				// Ticketmaster placeholder title prefix when no real attraction is attached.
				'Upcoming Event',
			)
		);

		return $patterns;
	}

	protected function getSourceInventoryCapabilities(): array {
		return array(
			'stable_ids'            => true,
			'has_total_count'       => true,
			'supports_time_windows' => true,
			'supports_query_shards' => true,
			'pagination'            => 'page',
			'max_pages'             => self::MAX_PAGE + 1,
		);
	}

	/**
	 * Keep one Ticketmaster run from creating an unbounded child-job batch.
	 */
	protected function getDefaultMaxItems(): int {
		return self::DEFAULT_MAX_ITEMS;
	}

	/**
	 * Execute fetch logic
	 */
	protected function executeFetch( array $config, ExecutionContext $context ): array {
		$context->log( 'info', 'Ticketmaster: Starting event import' );

		$auth = $this->getAuthProvider( 'ticketmaster' );
		if ( ! $auth || ! method_exists( $auth, 'get_account' ) ) {
			$context->log( 'error', 'Ticketmaster: Authentication provider not found' );
			return array();
		}

		$api_config = $auth->get_account();
		if ( empty( $api_config['api_key'] ) ) {
			$context->log( 'error', 'Ticketmaster: API key not configured' );
			return array();
		}

		try {
			$search_params = $this->build_search_params( $config, $api_config['api_key'], $context );
		} catch ( \Exception $e ) {
			$context->log( 'error', 'Ticketmaster: ' . $e->getMessage() );
			return array();
		}

		// Inventory query shards share eligibility and source identity state.
		$query_shards = array( $search_params );
		if ( isset( $search_params['attractionId'] ) ) {
			$query_shards = array();
			foreach ( array_chunk( explode( ',', $search_params['attractionId'] ), self::ATTRACTION_IDS_PER_QUERY ) as $ids ) {
				$shard                 = $search_params;
				$shard['attractionId'] = implode( ',', $ids );
				$query_shards[]        = $shard;
			}
		}

		$pages_searched        = 0;
		$eligible_items        = array();
		$seen_source_ids       = array();
		$fetched_count         = 0;
		$pre_fanout_deduped    = 0;
		$unchanged_count       = 0;
		$repeated_source_count = 0;
		$contended_count       = 0;

		$shard_queue    = $query_shards;
		$shards_fetched = 0;
		$windowed       = false;

		while ( ! empty( $shard_queue ) ) {
			$search_params = array_shift( $shard_queue );
			++$shards_fetched;
			$current_page = 0;
			do {
				$search_params['page'] = $current_page;
				$result                = $this->fetch_events( $search_params, $context );
				$raw_events            = $result['events'];
				$page_info             = $result['page'];
				++$pages_searched;

				$reachable_count = ( self::MAX_PAGE + 1 ) * (int) $search_params['size'];
				if ( 0 === $current_page && (int) ( $page_info['totalElements'] ?? 0 ) > $reachable_count ) {
					if ( ! $windowed && ! isset( $search_params['attractionId'] ) ) {
						// Geo mode: split into consecutive date windows that each
						// fit under the deep-paging reach, nearest dates first.
						$windowed = true;
						$windows  = $this->plan_date_windows( $search_params, $reachable_count, $context );
						if ( count( $windows ) > 1 ) {
							$context->log(
								'info',
								'Ticketmaster: Geo query exceeds pagination cap; splitting into date windows',
								array(
									'total_elements'  => (int) $page_info['totalElements'],
									'reachable_count' => $reachable_count,
									'windows'         => count( $windows ),
								)
							);
							--$shards_fetched;
							$shard_queue = array_merge( $windows, $shard_queue );
							break;
						}
					}

					$context->log(
						'warning',
						'Ticketmaster: Query exceeds pagination cap; events will be truncated',
						array(
							'total_elements'  => (int) $page_info['totalElements'],
							'reachable_count' => $reachable_count,
							'attraction_ids'  => $search_params['attractionId'] ?? '',
							'start_date_time' => $search_params['startDateTime'] ?? '',
							'end_date_time'   => $search_params['endDateTime'] ?? '',
						)
					);
				}

				if ( empty( $raw_events ) ) {
					if ( 0 === $current_page ) {
						$context->log( 'info', 'Ticketmaster: No events found from API' );
					}
					break;
				}

				$context->log(
					'info',
					'Ticketmaster: Processing events',
					array(
						'page'           => $current_page,
						'events_on_page' => count( $raw_events ),
						'total_pages'    => $page_info['totalPages'],
					)
				);

				foreach ( $raw_events as $raw_event ) {
					++$fetched_count;

					$event_status = $raw_event['dates']['status']['code'] ?? '';
					if ( ! in_array( $event_status, array( 'onsale', 'cancelled', 'postponed', 'rescheduled' ), true ) ) {
						continue;
					}

					$standardized_event = $this->map_ticketmaster_event( $raw_event, (string) ( $config['classification_type'] ?? 'music' ) );

					if ( empty( $standardized_event['title'] ) ) {
						continue;
					}

					$standardized_event = $this->applyVenueSourceAliases( $standardized_event );
					if ( $this->isOutsideConfiguredRadius( $standardized_event, $config, $context ) ) {
						continue;
					}

					if ( $this->is_junk_payload( $raw_event, $standardized_event, $context ) ) {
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

					$source_id = trim( (string) ( $raw_event['id'] ?? '' ) );
					if ( '' !== $source_id && isset( $seen_source_ids[ $source_id ] ) ) {
						++$pre_fanout_deduped;
						++$repeated_source_count;
						continue;
					}

					if ( '' !== $source_id ) {
						$seen_source_ids[ $source_id ] = true;
					}

					$event_identifier = \DataMachineEvents\Utilities\EventIdentifierGenerator::generate(
						$standardized_event['title'],
						$standardized_event['startDate'] ?? '',
						$standardized_event['venue'] ?? '',
						$standardized_event['startTime'] ?? '',
						$standardized_event['venueTimezone'] ?? ''
					);
					$item_identifier  = '' !== $source_id ? $source_id : $event_identifier;
					$source_revision  = TicketmasterSourceIdentity::revision( $standardized_event );
					$legacy_revision  = TicketmasterSourceIdentity::legacyRevision( $standardized_event );

					if ( TicketmasterSourceIdentity::shouldSkip( $item_identifier, $source_revision, $context, $legacy_revision ) ) {
							++$pre_fanout_deduped;
							++$unchanged_count;
							continue;
					}

					$context->log(
						'info',
						'Ticketmaster: Found eligible event',
						array(
							'title' => $standardized_event['title'],
							'date'  => $standardized_event['startDate'],
							'venue' => $standardized_event['venue'],
							'page'  => $current_page,
						)
					);

					$venue_metadata                 = $this->extractVenueMetadata( $standardized_event );
					$engine_data                    = $this->buildEventEngineData( $standardized_event, $venue_metadata );
					$engine_data['item_identifier'] = $item_identifier;
					$engine_data['source_type']     = 'ticketmaster';
					$this->stripVenueMetadataFromEvent( $standardized_event );

					$eligible_items[] = array(
						'legacy_revision' => $legacy_revision,
						'title'           => $standardized_event['title'],
						'content'         => wp_json_encode(
							array(
								'event'          => $standardized_event,
								'venue_metadata' => $venue_metadata,
								'import_source'  => 'ticketmaster',
							),
							JSON_PRETTY_PRINT
						),
						'metadata'        => array(
							'source_type'      => 'ticketmaster',
							'pipeline_id'      => $context->getPipelineId(),
							'flow_id'          => $context->getFlowId(),
							'original_title'   => $standardized_event['title'],
							'event_identifier' => $event_identifier,
							'source_item_id'   => $item_identifier,
							'source_revision'  => $source_revision,
							'import_timestamp' => time(),
							'_engine_data'     => $engine_data,
						),
					);
				}

				$has_more_pages = $page_info['number'] < ( $page_info['totalPages'] - 1 )
								&& $current_page < self::MAX_PAGE;

				++$current_page;

			} while ( $has_more_pages );
		}

		if ( $shards_fetched > 1 ) {
			// Merge API-sorted shards before bounding fan-out so later shards
			// are not starved by more distant events in the first shard.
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
		}

		$fanout_limit   = (int) ( $config['max_items'] ?? $this->getDefaultMaxItems() );
		$eligible_count = count( $eligible_items );
		if ( $fanout_limit > 0 && $eligible_count > $fanout_limit ) {
			$eligible_items = array_slice( $eligible_items, 0, $fanout_limit );
		}
		$overflow_count = $eligible_count - count( $eligible_items );
		$claimed_items  = array();

		foreach ( $eligible_items as $item ) {
			$item_id    = (string) $item['metadata']['source_item_id'];
			$revision   = (string) $item['metadata']['source_revision'];
			$source_ref = (string) ( $item['metadata']['_engine_data']['ticketUrl'] ?? '' );
			$claim      = $context->claimItemOwnership(
				TicketmasterSourceIdentity::CLAIM_SCOPE,
				$item_id,
				TicketmasterSourceIdentity::CLAIM_TTL,
				array(
					'handler'          => 'tracked_item',
					'retain_processed' => false,
					'payload'          => array(
						'item' => array(
							'namespace'       => TicketmasterSourceIdentity::TRACK_NAMESPACE,
							'item_id'         => $item_id,
							'item_type'       => 'event',
							'state'           => TrackedItems::STATE_GENERATED,
							'source_ref'      => $source_ref,
							'source_revision' => $revision,
						),
					),
				)
			);

			if ( false === $claim ) {
				++$pre_fanout_deduped;
				++$contended_count;
				continue;
			}

			// Recheck under ownership because another city may have committed the
			// revision after the pre-cap check but before this claim was acquired.
			if ( TicketmasterSourceIdentity::shouldSkip( $item_id, $revision, $context, $item['legacy_revision'] ) ) {
				if ( false !== ( $claim['persisted'] ?? true ) ) {
					$released = ( new ProcessedItems() )->release_owned_claim(
						$claim['identity_scope'],
						$claim['source_type'],
						$claim['item_identifier'],
						$claim['ownership_token']
					);
					if ( 1 !== $released ) {
						$context->log(
							'error',
							'Ticketmaster: Exact unchanged-revision claim release failed',
							array(
								'item_identifier' => $claim['item_identifier'],
								'disposition_id'  => $claim['disposition_id'],
							)
						);
						throw new \RuntimeException( 'Ticketmaster could not release the exact unchanged-revision claim.' );
					}
				}
				++$pre_fanout_deduped;
				++$unchanged_count;
				continue;
			}

			$item['metadata'][ ProcessedItems::CLAIM_METADATA_KEY ] = $claim;
			if ( isset( $claim['disposition_id'] ) ) {
				$item['metadata'][ ProcessedItems::DISPOSITION_ID_METADATA_KEY ] = $claim['disposition_id'];
			}
			$claimed_items[] = $item;
		}

		$eligible_items = $claimed_items;

		$context->log(
			'info',
			'Ticketmaster: Import fan-out summary',
			array(
				'fetched'               => $fetched_count,
				'pre_fanout_deduped'    => $pre_fanout_deduped,
				'unchanged_revisions'   => $unchanged_count,
				'repeated_source_ids'   => $repeated_source_count,
				'contended_claims'      => $contended_count,
				'eligible_before_bound' => $eligible_count,
				'overflow'              => $overflow_count,
				'fanout_limit'          => $fanout_limit,
				'source_claimed'        => count( $eligible_items ),
				'packets_ready'         => count( $eligible_items ),
				'pages_searched'        => $pages_searched,
			)
		);

		if ( empty( $eligible_items ) ) {
			$context->log(
				'info',
				'Ticketmaster: No eligible events found',
				array( 'pages_searched' => $pages_searched )
			);
			return array();
		}

		$context->log(
			'info',
			sprintf( 'Ticketmaster: Found %d eligible events', count( $eligible_items ) ),
			array( 'pages_searched' => $pages_searched )
		);

		return array( 'items' => $eligible_items );
	}

	/**
	 * Split a geo query into consecutive date windows under the paging reach.
	 *
	 * Walks forward from the query's startDateTime, nearest dates first. Each
	 * window is probed for totalElements (size=1) and halved until it fits or
	 * reaches one day; the span grows again after sparse windows. Once the
	 * remaining open-ended tail fits, it becomes the last window. A window that
	 * still exceeds the reach at one day, or a tail left over after
	 * MAX_DATE_WINDOWS, is paginated as far as the API allows and logged by the
	 * caller's pagination-cap warning.
	 *
	 * @param array            $params    Base geo search params (with startDateTime).
	 * @param int              $reachable Events reachable through deep paging.
	 * @param ExecutionContext $context   Execution context.
	 * @return array[] Search params per window, chronological.
	 */
	private function plan_date_windows( array $params, int $reachable, ExecutionContext $context ): array {
		$cursor = strtotime( (string) ( $params['startDateTime'] ?? '' ) );
		if ( false === $cursor ) {
			$cursor = time();
		}

		$span    = self::INITIAL_WINDOW_DAYS * DAY_IN_SECONDS;
		$windows = array();

		for ( $planned = 0; $planned < self::MAX_DATE_WINDOWS - 1; $planned++ ) {
			if ( $this->probe_total( $params, $cursor, null, $context ) <= $reachable ) {
				$windows[] = $this->window_params( $params, $cursor, null );
				return $windows;
			}

			do {
				$total = $this->probe_total( $params, $cursor, $cursor + $span - 1, $context );
				if ( $total <= $reachable || $span <= DAY_IN_SECONDS ) {
					break;
				}
				$span = max( DAY_IN_SECONDS, intdiv( $span, 2 ) );
			} while ( true );

			$windows[] = $this->window_params( $params, $cursor, $cursor + $span - 1 );
			$cursor   += $span;

			if ( $total * 2 < $reachable ) {
				$span *= 2;
			}
		}

		$context->log(
			'warning',
			'Ticketmaster: Date window cap reached; remaining dates use one open-ended window',
			array(
				'max_windows'     => self::MAX_DATE_WINDOWS,
				'start_date_time' => gmdate( 'Y-m-d\TH:i:s\Z', $cursor ),
			)
		);
		$windows[] = $this->window_params( $params, $cursor, null );

		return $windows;
	}

	/**
	 * Build search params for one date window.
	 */
	private function window_params( array $params, int $start, ?int $end ): array {
		$params['page']          = 0;
		$params['startDateTime'] = gmdate( 'Y-m-d\TH:i:s\Z', $start );
		unset( $params['endDateTime'] );
		if ( null !== $end ) {
			$params['endDateTime'] = gmdate( 'Y-m-d\TH:i:s\Z', $end );
		}
		return $params;
	}

	/**
	 * Read totalElements for a date window with a one-result request.
	 */
	private function probe_total( array $params, int $start, ?int $end, ExecutionContext $context ): int {
		$probe         = $this->window_params( $params, $start, $end );
		$probe['size'] = 1;
		$result        = $this->fetch_events( $probe, $context );
		return (int) ( $result['page']['totalElements'] ?? 0 );
	}

	/**
	 * Build search parameters for API request
	 */
	private function build_search_params( array $handler_config, string $api_key, ExecutionContext $context ): array {
		$params = array_merge(
			self::DEFAULT_PARAMS,
			array(
				'apikey' => $api_key,
			)
		);

		if ( empty( $handler_config['classification_type'] ) ) {
			throw new \Exception( 'Ticketmaster handler requires classification_type setting. Job failed.' );
		}

		$classifications     = self::get_classifications( $api_key );
		$classification_slug = strtolower( $handler_config['classification_type'] );

		if ( ! isset( $classifications[ $classification_slug ] ) ) {
			throw new \Exception( 'Invalid Ticketmaster classification_type: ' . esc_html( $classification_slug ) );
		}

		$params['segmentName'] = $classifications[ $classification_slug ];

		$context->log(
			'info',
			'Ticketmaster: Added segment filter',
			array(
				'slug'         => $classification_slug,
				'segment_name' => $classifications[ $classification_slug ],
			)
		);

		$attraction_ids = self::normalize_attraction_ids( (string) ( $handler_config['attraction_ids'] ?? '' ) );
		if ( '' !== $attraction_ids ) {
			// Artist mode: follow these artists wherever they play. A geo filter
			// would silently drop every show outside one metro, so it is skipped.
			$params['attractionId'] = $attraction_ids;
			$context->log( 'info', 'Ticketmaster: Artist mode', array( 'attraction_ids' => $attraction_ids ) );
		}

		$location    = $handler_config['location'] ?? '32.7765,-79.9311'; // Charleston, SC
		$coordinates = '' === $attraction_ids ? $this->parseCoordinates( $location ) : null;
		if ( $coordinates ) {
			$params['geoPoint'] = self::encodeGeohash( $coordinates['lat'], $coordinates['lng'] );
			$radius             = ! empty( $handler_config['radius'] ) ? $handler_config['radius'] : '50';
			$params['radius']   = $radius;
			$params['unit']     = 'miles';
		}

		$page           = ! empty( $handler_config['page'] ) ? intval( $handler_config['page'] ) : 0;
		$params['page'] = $page;

		$params['startDateTime'] = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '+1 hour' ) );

		if ( ! empty( $handler_config['genre'] ) ) {
			$params['genreId'] = $handler_config['genre'];
		}

		if ( ! empty( $handler_config['venue_id'] ) ) {
			$params['venueId'] = $handler_config['venue_id'];
		}

		return $params;
	}

	/** Encode coordinates using the geohash format required by Discovery API. */
	public static function encodeGeohash( float $latitude, float $longitude, int $precision = 6 ): string {
		$alphabet       = '0123456789bcdefghjkmnpqrstuvwxyz';
		$lat_range      = array( -90.0, 90.0 );
		$lng_range      = array( -180.0, 180.0 );
		$hash           = '';
		$bits           = 0;
		$bit            = 0;
		$longitude_turn = true;

		$length = 0;
		while ( $length < $precision ) {
			$range    = $longitude_turn ? $lng_range : $lat_range;
			$value    = $longitude_turn ? $longitude : $latitude;
			$midpoint = ( $range[0] + $range[1] ) / 2;
			$bits   <<= 1;
			if ( $value >= $midpoint ) {
				$bits    |= 1;
				$range[0] = $midpoint;
			} else {
				$range[1] = $midpoint;
			}
			if ( $longitude_turn ) {
				$lng_range = $range;
			} else {
				$lat_range = $range;
			}
			$longitude_turn = ! $longitude_turn;
			if ( 5 === ++$bit ) {
				$hash .= $alphabet[ $bits ];
				++$length;
				$bit  = 0;
				$bits = 0;
			}
		}

		return $hash;
	}

	private function isOutsideConfiguredRadius( array $event, array $config, ExecutionContext $context ): bool {
		$center = $this->parseCoordinates( (string) ( $config['location'] ?? '' ) );
		$venue  = $this->parseCoordinates( (string) ( $event['venueCoordinates'] ?? '' ) );
		if ( ! $center || ! $venue ) {
			return false;
		}

		$radius   = is_numeric( $config['radius'] ?? null ) && (float) $config['radius'] > 0 ? (float) $config['radius'] : 50.0;
		$distance = self::distanceMiles( $center, $venue );
		if ( $distance <= $radius ) {
			return false;
		}

		$context->log( 'debug', 'Ticketmaster: Skipped event outside configured radius', array(
			'title'          => $event['title'] ?? '',
			'distance_miles' => round( $distance, 1 ),
			'radius_miles'   => $radius,
		) );
		return true;
	}

	/** Return great-circle distance between two parsed points in miles. */
	public static function distanceMiles( array $first, array $second ): float {
		$lat1      = deg2rad( $first['lat'] );
		$lat2      = deg2rad( $second['lat'] );
		$delta_lat = $lat2 - $lat1;
		$delta_lng = deg2rad( $second['lng'] - $first['lng'] );
		$a         = sin( $delta_lat / 2 ) ** 2 + cos( $lat1 ) * cos( $lat2 ) * sin( $delta_lng / 2 ) ** 2;
		return 3958.7613 * 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );
	}

	/**
	 * Normalize a comma/whitespace-separated list of Ticketmaster attraction IDs.
	 *
	 * Keeps only ID-shaped tokens, de-duplicates, and joins with commas, which
	 * is the format the Discovery API accepts for `attractionId`.
	 *
	 * @param string $raw Raw setting value.
	 * @return string Comma-joined IDs, or '' when none are valid.
	 */
	public static function normalize_attraction_ids( string $raw ): string {
		$ids    = array();
		$tokens = preg_split( '/[\s,]+/', $raw );
		if ( false === $tokens ) {
			return '';
		}
		foreach ( $tokens as $token ) {
			if ( preg_match( '/^[A-Za-z0-9_-]{6,40}$/', $token ) ) {
				$ids[ $token ] = true;
			}
		}
		return implode( ',', array_keys( $ids ) );
	}

	/**
	 * Get event type classifications with 24-hour caching
	 */
	public static function get_classifications( $api_key = '' ) {
		$cache_key              = 'data_machine_events_ticketmaster_classifications';
		$cached_classifications = get_transient( $cache_key );

		if ( false !== $cached_classifications ) {
			return $cached_classifications;
		}

		if ( empty( $api_key ) ) {
			// We can't easily access the auth provider statically here without dependency injection or a service locator.
			// However, since we are moving away from global filters, we should rely on the caller passing the key.
			// If no key is passed, we can try to instantiate the auth class directly as a fallback,
			// or just return fallback classifications.
			// Given the architecture, instantiating the auth class is safe since it's a simple provider.
			$auth       = new TicketmasterAuth();
			$api_config = $auth->get_account();
			$api_key    = $api_config['api_key'] ?? '';
		}

		if ( empty( $api_key ) ) {
			return self::get_fallback_classifications();
		}

		$api_url = 'https://app.ticketmaster.com/discovery/v2/classifications.json?apikey=' . rawurlencode( $api_key );
		$result  = \DataMachine\Core\HttpClient::get(
			$api_url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept' => 'application/json',
				),
				'context' => 'Ticketmaster Classifications',
			)
		);

		if ( ! $result['success'] || 200 !== $result['status_code'] ) {
			return self::get_fallback_classifications();
		}

		$body = $result['data'];
		$data = json_decode( $body, true );

		if ( ! $data || ! isset( $data['_embedded']['classifications'] ) ) {
			return self::get_fallback_classifications();
		}

		$classifications = self::parse_classifications_response( $data );
		set_transient( $cache_key, $classifications, 24 * HOUR_IN_SECONDS );

		return $classifications;
	}

	private static function parse_classifications_response( $api_data ) {
		$classifications = array();
		$seen_segments   = array();

		foreach ( $api_data['_embedded']['classifications'] as $classification ) {
			if ( isset( $classification['segment'] ) ) {
				$segment      = $classification['segment'];
				$segment_name = $segment['name'] ?? '';

				if ( ! empty( $segment_name ) && ! isset( $seen_segments[ $segment_name ] ) ) {
					$slug = sanitize_key( strtolower( $segment_name ) );
					$slug = str_replace( '_', '-', $slug );

					$classifications[ $slug ]       = $segment_name;
					$seen_segments[ $segment_name ] = true;
				}
			}
		}

		return $classifications;
	}

	private static function get_fallback_classifications() {
		return array(
			'music'        => __( 'Music', 'data-machine-events' ),
			'sports'       => __( 'Sports', 'data-machine-events' ),
			'arts-theatre' => __( 'Arts & Theatre', 'data-machine-events' ),
			'film'         => __( 'Film', 'data-machine-events' ),
			'family'       => __( 'Family', 'data-machine-events' ),
		);
	}

	public static function get_classifications_for_dropdown( $current_config = array() ) {
		$auth       = new TicketmasterAuth();
		$api_config = $auth->get_account();
		$api_key    = $api_config['api_key'] ?? '';
		return self::get_classifications( $api_key );
	}

	protected function fetch_events( array $params, ExecutionContext $context ): array {
		$url = self::API_BASE . 'events.json?' . http_build_query( $params );

		$result = $this->request_events_page( $url, $context );

		if ( ! $result['success'] ) {
			// A 429 that survived every retry is a transient throttle, not a
			// Data-Machine-side fault — log it at warning so it stops flooding
			// the error log. Any other failure stays an error.
			$severity = $this->is_rate_limited( $result ) ? 'warning' : 'error';
			$context->log(
				$severity,
				'Ticketmaster: API request failed',
				array( 'error' => $result['error'] ?? 'Unknown error' )
			);
			return array(
				'events' => array(),
				'page'   => array(
					'number'     => 0,
					'totalPages' => 1,
				),
			);
		}

		$body = $result['data'];
		$data = json_decode( $body, true );

		return array(
			'events' => $data['_embedded']['events'] ?? array(),
			'page'   => $data['page'] ?? array(
				'number'     => 0,
				'totalPages' => 1,
			),
		);
	}

	/**
	 * GET an events page, retrying through Ticketmaster spike-arrest (HTTP 429).
	 *
	 * Multiple per-city geo-radius pipelines drain on the same heartbeat cron
	 * tick and collectively blow Ticketmaster's spike-arrest limit (5 messages
	 * per period). The window is short, so instead of hard-failing the job we
	 * back off and retry in-process. Events still import — just a beat later —
	 * so import volume is preserved and the error log stays quiet.
	 *
	 * The back-off respects the API's `Retry-After` header when present (and
	 * when the underlying client surfaces it), otherwise it grows exponentially
	 * with jitter to de-synchronise the pipelines that tripped the limit
	 * together.
	 *
	 * @param string           $url     Fully built Discovery API events URL.
	 * @param ExecutionContext $context Execution context for logging.
	 * @return array HttpClient-shaped result (success/data/error/...).
	 */
	private function request_events_page( string $url, ExecutionContext $context ): array {
		$attempt = 0;

		do {
			$result = $this->httpGet(
				$url,
				array(
					'timeout' => 30,
					'headers' => array(
						'Accept' => 'application/json',
					),
				)
			);

			if ( $result['success'] || ! $this->is_rate_limited( $result ) ) {
				return $result;
			}

			if ( $attempt >= self::RATE_LIMIT_MAX_RETRIES ) {
				return $result;
			}

			$delay = $this->rate_limit_backoff_seconds( $result, $attempt );

			$context->log(
				'warning',
				'Ticketmaster: spike-arrest (HTTP 429), backing off before retry',
				array(
					'attempt'       => $attempt + 1,
					'max_retries'   => self::RATE_LIMIT_MAX_RETRIES,
					'delay_seconds' => $delay,
				)
			);

			if ( $delay > 0 ) {
				sleep( $delay );
			}

			++$attempt;
		} while ( true );
	}

	/**
	 * Whether an HttpClient result represents a Ticketmaster spike-arrest (429).
	 *
	 * HttpClient collapses non-2xx responses to `{ success: false, error }` and
	 * does not surface the numeric status code on the failure path, so the 429
	 * is detected from the error message it builds
	 * (`"<context> GET returned HTTP 429: ..."`).
	 *
	 * @param array $result HttpClient-shaped result.
	 * @return bool
	 */
	private function is_rate_limited( array $result ): bool {
		if ( ! empty( $result['success'] ) ) {
			return false;
		}

		if ( isset( $result['status_code'] ) && 429 === (int) $result['status_code'] ) {
			return true;
		}

		$error = (string) ( $result['error'] ?? '' );

		return false !== stripos( $error, 'HTTP 429' );
	}

	/**
	 * Compute the back-off delay (seconds) before the next 429 retry.
	 *
	 * Prefers the server's `Retry-After` hint when the client surfaces response
	 * headers; otherwise falls back to exponential growth with jitter, clamped
	 * to a sane upper bound.
	 *
	 * @param array $result  HttpClient-shaped result for the throttled request.
	 * @param int   $attempt Zero-based retry attempt index.
	 * @return int Delay in whole seconds (>= 0).
	 */
	private function rate_limit_backoff_seconds( array $result, int $attempt ): int {
		$retry_after = $this->retry_after_seconds( $result );
		if ( null !== $retry_after ) {
			return (int) min( max( $retry_after, 0 ), self::RATE_LIMIT_BACKOFF_MAX_SECONDS );
		}

		$base   = self::RATE_LIMIT_BACKOFF_BASE_SECONDS * ( 2 ** $attempt );
		$base   = min( $base, self::RATE_LIMIT_BACKOFF_MAX_SECONDS );
		$jitter = wp_rand( 0, 1 );

		return (int) min( $base + $jitter, self::RATE_LIMIT_BACKOFF_MAX_SECONDS );
	}

	/**
	 * Extract a `Retry-After` delay in seconds from a result's response headers.
	 *
	 * Supports both delta-seconds (`Retry-After: 5`) and HTTP-date forms. When
	 * the client does not surface headers on the failure path (the common case
	 * today) this returns null and the caller falls back to exponential backoff.
	 *
	 * @param array $result HttpClient-shaped result.
	 * @return int|null Seconds to wait, or null when unavailable.
	 */
	private function retry_after_seconds( array $result ): ?int {
		$headers = $result['headers'] ?? null;

		$value = null;
		if ( is_array( $headers ) ) {
			foreach ( $headers as $name => $header_value ) {
				if ( 0 === strcasecmp( (string) $name, 'Retry-After' ) ) {
					$value = is_array( $header_value ) ? reset( $header_value ) : $header_value;
					break;
				}
			}
		} elseif ( is_object( $headers ) && method_exists( $headers, 'offsetGet' ) && method_exists( $headers, 'offsetExists' ) ) {
			// wp_remote_retrieve_headers() returns a Requests case-insensitive
			// dictionary implementing ArrayAccess.
			if ( $headers->offsetExists( 'retry-after' ) ) {
				$value = $headers->offsetGet( 'retry-after' );
			}
		}

		if ( null === $value || '' === $value ) {
			return null;
		}

		$value = trim( (string) $value );

		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}

		$timestamp = strtotime( $value );
		if ( false === $timestamp ) {
			return null;
		}

		return max( $timestamp - time(), 0 );
	}

	/**
	 * Drop known Ticketmaster test/placeholder payloads before they enter the
	 * pipeline, logging each dropped item so the pattern table can be tuned.
	 *
	 * @param array            $raw_event        Raw Ticketmaster Discovery API event.
	 * @param array            $standardized     Mapped standardized event data.
	 * @param ExecutionContext $context          Execution context for logging.
	 * @return bool True when the payload was dropped as junk.
	 */
	private function is_junk_payload( array $raw_event, array $standardized, ExecutionContext $context ): bool {
		$evidence = array(
			'source_id'        => (string) ( $raw_event['id'] ?? '' ),
			'title'            => (string) ( $standardized['title'] ?? '' ),
			'artist'           => (string) ( $standardized['artist'] ?? '' ),
			'is_explicit_test' => array_key_exists( 'test', $raw_event ) ? (bool) $raw_event['test'] : null,
		);

		if ( ! $this->junk_filter->is_junk( $evidence, 'ticketmaster' ) ) {
			return false;
		}

		$context->log(
			'info',
			'Ticketmaster: Dropped test/placeholder payload',
			array(
				'title'     => $evidence['title'],
				'source_id' => $evidence['source_id'],
				'artist'    => $evidence['artist'],
			)
		);

		return true;
	}

	private function map_ticketmaster_event( array $tm_event, string $classification = 'music' ): array {
		$title       = $tm_event['name'] ?? '';
		$description = $tm_event['info'] ?? $tm_event['pleaseNote'] ?? '';

		$start_parsed = $this->parseDateTimeLocal(
			$tm_event['dates']['start']['localDate'] ?? '',
			$tm_event['dates']['start']['localTime'] ?? '',
			$tm_event['_embedded']['venues'][0]['timezone'] ?? ''
		);

		$venue_name        = '';
		$venue_source_id   = '';
		$venue_address     = '';
		$venue_city        = '';
		$venue_state       = '';
		$venue_zip         = '';
		$venue_country     = '';
		$venue_phone       = '';
		$venue_website     = '';
		$venue_coordinates = '';
		$venue_timezone    = '';

		if ( ! empty( $tm_event['_embedded']['venues'][0] ) ) {
			$venue           = $tm_event['_embedded']['venues'][0];
			$venue_name      = $venue['name'] ?? '';
			$venue_source_id = VenueSourceAliases::source_identity( 'ticketmaster', (string) ( $venue['id'] ?? '' ) );
			$venue_timezone  = $venue['timezone'] ?? '';

			if ( ! empty( $venue['address'] ) ) {
				if ( ! empty( $venue['address']['line1'] ) ) {
					$venue_address = $venue['address']['line1'];
				}
				if ( ! empty( $venue['address']['line2'] ) ) {
					$venue_address .= ( ! empty( $venue_address ) ? ', ' : '' ) . $venue['address']['line2'];
				}
				if ( ! empty( $venue['address']['line3'] ) ) {
					$venue_address .= ( ! empty( $venue_address ) ? ', ' : '' ) . $venue['address']['line3'];
				}
			}

			$venue_city    = $venue['city']['name'] ?? '';
			$venue_state   = $venue['state']['stateCode'] ?? '';
			$venue_zip     = $venue['postalCode'] ?? '';
			$venue_country = $venue['country']['countryCode'] ?? '';
			// boxOfficeInfo.phoneNumberDetail is not the venue's phone. Ticketmaster
			// fills it with a regional market or promoter line, often as prose
			// ("To contact House of Blues, please call ..."), shared across every
			// venue in a market: 1,397 of 2,257 stored venue phones were shared by
			// 3+ venues, e.g. Austin's Scoot Inn number on 19 venues. Leave the
			// field empty rather than publish a wrong number on event pages and
			// in schema.org telephone.
			$venue_phone   = '';
			$venue_website = '';

			if ( ! empty( $venue['location']['latitude'] ) && ! empty( $venue['location']['longitude'] ) ) {
				$venue_coordinates = $venue['location']['latitude'] . ',' . $venue['location']['longitude'];
			}
		}

		$lineup = self::lineupFromEvent( $tm_event, $classification );
		$artist = $lineup[0] ?? ( $tm_event['_embedded']['attractions'][0]['name'] ?? '' );

		$organizer = '';
		if ( ! empty( $tm_event['promoter']['name'] ) ) {
			$organizer = $tm_event['promoter']['name'];
		} elseif ( ! empty( $tm_event['promoters'][0]['name'] ) ) {
			$organizer = $tm_event['promoters'][0]['name'];
		}

		$price = '';
		if ( ! empty( $tm_event['priceRanges'][0] ) ) {
			$price_range = $tm_event['priceRanges'][0];
			$price       = $this->formatPriceRange(
				$price_range['min'] ?? null,
				$price_range['max'] ?? null
			);
			do_action(
				'datamachine_log',
				'debug',
				'Ticketmaster price extracted',
				array(
					'title'     => $title,
					'price'     => $price,
					'price_min' => $price_range['min'] ?? null,
					'price_max' => $price_range['max'] ?? null,
				)
			);
		} else {
			do_action(
				'datamachine_log',
				'debug',
				'Ticketmaster event has no priceRanges',
				array( 'title' => $title )
			);
		}

		// Issue #818: the Discovery API returns an Impact Radius affiliate
		// wrapper (our API key is affiliate-linked). Store the CANONICAL
		// vendor URL — the affiliate ID, campaign ID, and ad ID must not be
		// frozen into post_content. The wrapper is re-assembled from config
		// at resolve time (see inc/Core/ticket-destination.php and
		// ResolveTicketDestinationAbilities). The existing FAITHFUL unwrapper
		// is reused (no second extractor); it is a no-op on an already-canonical
		// `url`, so this stays correct if the API key ever stops being
		// affiliate-linked. Faithful, not comparison-oriented: the stored
		// canonical URL is what a real visitor is eventually redirected to
		// (via resolve-time wrapper re-assembly), so its nested percent-
		// encoding must survive intact — see issue #824.
		$ticket_url = datamachine_unwrap_affiliate_url_faithful( (string) ( $tm_event['url'] ?? '' ) );

		if ( '' !== $ticket_url && data_machine_events_is_affiliate_ticket_url( $ticket_url ) ) {
			// Unwrapping failed (e.g. the v0.8.39-era mangled `u=httpswww...`
			// shape whose inner URL no longer validates). Storing the wrapper
			// is the safe fallback — every read path handles both shapes and
			// the compliance gate still routes it through the redirect — but
			// surface it so ops can see a fresh mangled row the day it lands.
			do_action(
				'datamachine_log',
				'warning',
				'Ticketmaster ticket URL remained affiliate-wrapped after unwrapping; storing as-is',
				array(
					'title'     => $title,
					'source_id' => (string) ( $tm_event['id'] ?? '' ),
				)
			);
		}

		$event = array(
			'title'                         => $this->sanitizeText( $title ),
			'startDate'                     => $start_parsed['date'],
			'endDate'                       => '',
			'startTime'                     => $start_parsed['time'],
			'endTime'                       => '',
			'venue'                         => $this->sanitizeText( $venue_name ),
			'artist'                        => $this->sanitizeText( $artist ),
			'organizer'                     => $this->sanitizeText( $organizer ),
			'price'                         => $this->sanitizeText( $price ),
			'ticketUrl'                     => $this->sanitizeUrl( $ticket_url ),
			'source_url'                    => $this->sanitizeUrl( $ticket_url ),
			'description'                   => $this->cleanHtml( $description ),
			'venueAddress'                  => $this->sanitizeText( $venue_address ),
			'venueCity'                     => $this->sanitizeText( $venue_city ),
			'venueState'                    => $this->sanitizeText( $venue_state ),
			'venueZip'                      => $this->sanitizeText( $venue_zip ),
			'venueCountry'                  => $this->sanitizeText( $venue_country ),
			'venuePhone'                    => $this->sanitizeText( $venue_phone ),
			'venueWebsite'                  => $this->sanitizeUrl( $venue_website ),
			'venueCoordinates'              => $this->sanitizeText( $venue_coordinates ),
			'venueTimezone'                 => $this->sanitizeText( $venue_timezone ),
			VenueSourceAliases::EVENT_FIELD => $venue_source_id,
		);

		$status_map = array(
			'cancelled'   => 'EventCancelled',
			'postponed'   => 'EventPostponed',
			'rescheduled' => 'EventRescheduled',
		);
		$status     = $tm_event['dates']['status']['code'] ?? '';
		if ( isset( $status_map[ $status ] ) ) {
			$event['eventStatus'] = $status_map[ $status ];
		}

		// Only multi-act bills carry a lineup. Single-act events keep their
		// existing payload, so their source revision (and import cost) is
		// unchanged; bills with support acts get a new revision once and are
		// re-upserted with the full lineup.
		if ( count( $lineup ) > 1 ) {
			$event['lineup'] = array_map( array( $this, 'sanitizeText' ), $lineup );
		}

		return $event;
	}

	/**
	 * Every performer on a Ticketmaster event, headliner first.
	 *
	 * The Discovery API lists the full bill in `_embedded.attractions`;
	 * support acts are not repeated in the event name. Attractions are kept
	 * when their segment is Music or matches the flow's configured
	 * classification (e.g. Arts & Theatre for comedy flows). Other classified
	 * attractions (parking passes, packages, tours) are skipped; unclassified
	 * attractions are kept.
	 *
	 * @param array  $tm_event       Raw Discovery API event.
	 * @param string $classification Flow classification slug or segment name. Defaults to music.
	 * @return array<int, string> Unique act names in billing order.
	 */
	public static function lineupFromEvent( array $tm_event, string $classification = 'music' ): array {
		$allowed_segments = array( 'music' => true );
		$configured       = self::normalize_segment( $classification );
		if ( '' !== $configured ) {
			$allowed_segments[ $configured ] = true;
		}

		$lineup = array();
		foreach ( (array) ( $tm_event['_embedded']['attractions'] ?? array() ) as $attraction ) {
			if ( ! is_array( $attraction ) ) {
				continue;
			}
			$name    = trim( (string) ( $attraction['name'] ?? '' ) );
			$segment = self::normalize_segment( (string) ( $attraction['classifications'][0]['segment']['name'] ?? '' ) );
			if ( '' === $name || ( '' !== $segment && ! isset( $allowed_segments[ $segment ] ) ) ) {
				continue;
			}
			$key = strtolower( $name );
			if ( ! isset( $lineup[ $key ] ) ) {
				$lineup[ $key ] = $name;
			}
		}
		return array_values( $lineup );
	}

	/**
	 * Normalize a segment name or classification slug for comparison.
	 *
	 * "Arts & Theatre", "arts-theatre" and "artstheatre" all normalize to
	 * "artstheatre".
	 *
	 * @param string $segment Segment name or slug.
	 * @return string Lowercase alphanumeric key.
	 */
	private static function normalize_segment( string $segment ): string {
		return (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $segment ) );
	}
}
