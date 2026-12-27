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

	/** Events requested per Dice partner API page. */
	const PAGE_SIZE = DicePartnerApi::PAGE_SIZE;

	/**
	 * Hard ceiling on pages fetched in one run.
	 *
	 * London, the largest Dice city we import, is about 54 pages of 100.
	 * The cap keeps a runaway `links.next` chain from exploding a run.
	 */
	const MAX_PAGES = 80;

	/**
	 * Default per-run fan-out bound.
	 *
	 * Every Dice item goes through an AI step, so a big-city backlog
	 * (London is about 5k events) drains over several runs, nearest
	 * dates first, instead of in a single run.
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
	 * Bound each run's fan-out so big-city backlogs drain nearest-first.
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

		$horizon_days = max( 0, (int) ( $config['horizon_days'] ?? 0 ) );

		// Fetch events from API
		$raw_events = $this->fetch_dice_fm_events( $api_config['api_key'], $city, $partner_id, $context, $horizon_days );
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
				'debug',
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

		// Nearest dates first: the max_items throttle slices from the front, so
		// a large backlog fills the next few weeks before far-future dates.
		$eligible_items = self::sortItemsByStart( $eligible_items );

		$context->log(
			'info',
			sprintf( 'DiceFm: Found %d eligible events', count( $eligible_items ) ),
			array( 'raw_events_checked' => count( $raw_events ) )
		);

		return array( 'items' => $eligible_items );
	}

	/**
	 * Fetch every upcoming event for a city from the Dice.fm partner API.
	 *
	 * @param string           $api_key      Partner API key.
	 * @param string           $city         City filter.
	 * @param string           $partner_id   Optional partner ID.
	 * @param ExecutionContext $context      Execution context for logging.
	 * @param int              $horizon_days Only fetch events starting within this many days (0 = no horizon).
	 * @return array Raw Dice event arrays.
	 */
	private function fetch_dice_fm_events( $api_key, $city, $partner_id, ExecutionContext $context, int $horizon_days = 0 ): array {
		$api = new DicePartnerApi(
			(string) $api_key,
			trim( (string) $partner_id ),
			array( $context, 'log' ),
			'DiceFm',
			ucfirst( $this->handler_type )
		);

		return $api->fetchEvents(
			array( 'cities' => array( (string) $city ) ),
			self::MAX_PAGES,
			$horizon_days,
			array( 'city' => $city )
		)['events'];
	}

	/**
	 * Convert Dice.fm event format to Event Details schema
	 *
	 * @param array $event Raw Dice.fm event data
	 * @return array Standardized event data
	 */
	private function convert_dice_fm_event( $event ) {
		return DicePartnerApi::convertEvent( $event );
	}
}
