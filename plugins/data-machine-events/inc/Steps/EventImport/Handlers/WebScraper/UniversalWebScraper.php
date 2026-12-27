<?php
/**
 * Universal Web Scraper Handler
 *
 * Prioritizes structured data extraction for accuracy.
 * Falls back to AI-enhanced HTML parsing when structured data is unavailable.
 *
 * Extraction Priority:
 * 1. AEG/AXS JSON (aegwebprod.blob.core.windows.net)
 * 2. Red Rocks (redrocksonline.com)
 * 3. Freshtix (*.freshtix.com)
 * 4. Showare/accesso ticketing (swApi.js → apiproxy.asp → /v1/performances)
 * 5. Firebase Realtime Database (firebaseio.com)
 * 6. ICS Feed (direct .ics files, Tockify, Google Calendar exports)
 * 7. Embedded Calendar (Google Calendar iframe → ICS feed)
 *    (after the chain finds nothing: advertised <link rel="alternate"
 *    type="text/calendar"> feed → ICS, see AdvertisedCalendarFeed)
 *    (likewise: TicketWeb plugin calendar view → admin-ajax
 *    get_events_for_calendar, see TicketWebPluginCalendar)
 *    (likewise: Dice event list widget → Dice partner API, see
 *    DiceEventListWidget)
 * 7b. PatronManager / Salesforce PatronTicket (ticket page remoting → fetchEvents)
 * 8. Squarespace context (Static.SQUARESPACE_CONTEXT)
 * 9. Craftpeak/Arryved (craft brewery CMS with Label theme)
 * 10. Dusk.fm/BeatGig venue calendar (data-beatgig-embed → __NEXT_DATA__)
 * 11. SpotHopper API (spothopperapp.com)
 * 12. VenuePilot GraphQL API (venuepilot.co widget → GraphQL)
 * 12b. Turntable Tickets (window.__pinia SSR state → /api/performance JSON)
 * 12c. Charles Towne Fermentory SPA (/api/events/upcoming JSON)
 * 13. Sofar Sounds GraphQL API (sofarsounds.com SPA → GetEventsForFan)
 * 14. Gigwell booking platform (gigwell-gigstream)
 * 13. DoStuff Media API (Waterloo Records, Do512)
 * 14. Nocodeflow calendar (Webflow + nocodeflow.net widget with data-date attributes)
 * 15. Webflow CMS (w-dyn-item dynamic collection lists)
 * 16. Showtime/Hybrid Framework (convention centers, arenas)
 * 17. Bandzoogle calendar
 * 18. GoDaddy website builder
 * 19. Timely Event Discovery (FullCalendar.js)
 * 20. Elfsight Events Calendar (shy.elfsight.com API)
 * 20b. Seated tour widget (cdn.seated.com/api/tour API — artist tour pages)
 * 21. Eventbrite (organizer pages, individual event pages)
 * 22. Schema.org JSON-LD
 * 22b. Semantic HTML event cards
 * 23. WordPress (Tribe Events, WP REST)
 * 24. WordPress Generic (non-Tribe WP: REST CPT discovery + theme listing fallback)
 * 25. Prekindle ticketing
 * 25. Wix Events JSON (wix-warmup-data)
 * 26. MusicItem CSS pattern (music__item/music__artist)
 * 27. RHP Events WordPress plugin HTML
 * 28. OpenDate.io JSON
 * 29. Schema.org microdata
 * 30. AI-enhanced HTML pattern matching (Fallback)
 * 31. AI Vision flyer extraction (Final Fallback)
 *     - Square Online (__BOOTSTRAP_STATE__ JSON images)
 *     - Standard HTML <img> tag detection
 *
 * After an extractor yields events, an opt-in Enrichers stage
 * (inc/.../WebScraper/Enrichers/) may follow per-event detail/ticket URLs
 * to fill missing fields (currently startTime for Bandzoogle tour pages).
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper;

use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Core\Fetch\ProbeLimits;
use DataMachineEvents\Core\Fetch\SiteDiscoveryCache;
use DataMachineEvents\Core\Fetch\TieredFetcher;
use DataMachine\Core\Steps\Fetch\FreshCandidateCollector;
use DataMachineEvents\Steps\EventImport\EventEngineData;
use DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\ExtractorInterface;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\WixEventsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\JsonLdExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\MicrodataExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\OpenDateExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\RhpEventsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\TicketWebPluginExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\AegAxsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\RedRocksExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\FreshtixExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\FirebaseExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\EmbeddedCalendarExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\PatronManagerExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\SquarespaceExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\SpotHopperExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\VenuePilotExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\TurntableTicketsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\ChsFermentoryExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\FirstAvenueShowsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\PrekindleExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\GoDaddyExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\BandzoogleExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\WordPressExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\WordPressGenericExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\TimelyExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\ElfsightEventsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\GigwellExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\MusicItemExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\CraftpeakExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\DuskFmExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\IcsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\DoStuffExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\WebflowExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\NocodeflowExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\ShowareExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\ShowtimeExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\EventbriteExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\GenericHtmlEventsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\PlainGigListExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\MonthHeadingGigListExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\SofarSoundsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\VisionExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\SquareOnlineExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\WeeblyExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\SeatedExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\BandsintownWidgetExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\VisionExtractionProcessor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Paginators\PaginatorInterface;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Paginators\JsonApiPaginator;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Paginators\HtmlLinkPaginator;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Enrichers\DetailPageEnricher;
use DataMachine\Core\Steps\HandlerRegistrationTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Universal web scraper handler with structured data extraction.
 */
class UniversalWebScraper extends EventImportHandler {

	use HandlerRegistrationTrait;

	const MAX_PAGES = 20;

	/**
	 * URL claim priority. Lower wins in Data Machine's HandlerUrlResolver, so
	 * this catch-all loses to any handler that claims a specific URL shape
	 * (e.g. an Instagram account handler at the default priority of 10).
	 */
	const URL_CLAIM_PRIORITY = 1000;

	private StructuredDataProcessor $processor;

	/** @var ExtractorInterface[] */
	private array $extractors;

	/** @var PaginatorInterface[] */
	private array $paginators;

	/**
	 * Second-hop enrichment stage, run for extractors that opt in via
	 * needsDetailEnrichment().
	 */
	private DetailPageEnricher $detail_enricher;

	private LinkedEventPages $linked_event_pages;

	/**
	 * Winning fetch tier per URL for the current run (recorded in engine data).
	 *
	 * @var array<string, string>
	 */
	private array $fetch_tiers = array();

	/**
	 * Whether each URL's final fetch went through the proxy (recorded in engine data).
	 *
	 * @var array<string, bool>
	 */
	private array $fetch_via_proxy = array();

	public function __construct() {
		parent::__construct( 'universal_web_scraper' );

		$this->processor          = new StructuredDataProcessor( $this );
		$this->extractors         = $this->getExtractors();
		$this->paginators         = $this->getPaginators();
		$this->detail_enricher    = new DetailPageEnricher();
		$this->linked_event_pages = new LinkedEventPages();

		self::registerHandler(
			'universal_web_scraper',
			'event_import',
			self::class,
			__( 'Universal Web Scraper', 'data-machine-events' ),
			__( 'AI-powered web scraping with Schema.org JSON-LD extraction', 'data-machine-events' ),
			false,
			null,
			UniversalWebScraperSettings::class,
			null,
			null,
			// Read by Data Machine's HandlerUrlResolver; older Data Machine
			// versions ignore unknown meta keys, so this is safe without it.
			array(
				'url_claim'          => array( self::class, 'claimUrl' ),
				'url_claim_priority' => self::URL_CLAIM_PRIORITY,
			)
		);
	}

	/**
	 * Catch-all URL claim: any http(s) web page can be scraped.
	 *
	 * Parses the URL only; never performs network I/O.
	 *
	 * @param string $url Source URL.
	 * @return array|null Handler config in the shape UniversalWebScraperSettings expects, or null.
	 */
	public static function claimUrl( string $url ): ?array {
		$url = trim( $url );
		if ( '' === $url || preg_match( '/\s/', $url ) ) {
			return null;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return null;
		}

		return array( 'source_url' => $url );
	}

	protected function getSourceInventoryCapabilities(): array {
		return array(
			'stable_ids'            => true,
			'supports_query_shards' => true,
			'supports_pagination'   => true,
			'pagination'            => 'url',
			'max_pages'             => self::MAX_PAGES,
		);
	}

	/**
	 * Get registered extractors in priority order.
	 *
	 * @return ExtractorInterface[]
	 */
	private function getExtractors(): array {
		return array(
			new AegAxsExtractor(),
			new RedRocksExtractor(),
			new FreshtixExtractor(),
			new ShowareExtractor(),
			new FirebaseExtractor(),
			new IcsExtractor(),
			new EmbeddedCalendarExtractor(),
			// Before Squarespace etc.: venue sites often show posters only and
			// link to the PatronManager ticket app, which has the real data.
			new PatronManagerExtractor(),
			new SquarespaceExtractor(),
			new CraftpeakExtractor(),
			new DuskFmExtractor(),
			new SpotHopperExtractor(),
			new VenuePilotExtractor(),
			new TurntableTicketsExtractor(),
			new ChsFermentoryExtractor(),
			// Before WordPressGenericExtractor: first-avenue.com's event CPT REST
			// payload has no dates or venues; its show cards do.
			new FirstAvenueShowsExtractor(),
			new SofarSoundsExtractor(),
			new GigwellExtractor(),
			new DoStuffExtractor(),
			new NocodeflowExtractor(),
			new WebflowExtractor(),
			new ShowtimeExtractor(),
			new BandzoogleExtractor(),
			new GoDaddyExtractor(),
			new TimelyExtractor(),
			new ElfsightEventsExtractor(),
			new SeatedExtractor(),
			new BandsintownWidgetExtractor(),
			new EventbriteExtractor(),
			new TicketWebPluginExtractor(),
			// Prefer RHP's per-row venue links to generic page-level structured data.
			new RhpEventsExtractor(),
			new JsonLdExtractor(),
			new GenericHtmlEventsExtractor(),
			new WordPressExtractor(),
			new WordPressGenericExtractor(),
			new PrekindleExtractor(),
			new WixEventsExtractor(),
			new WeeblyExtractor(),
			new MusicItemExtractor(),
			new OpenDateExtractor(),
			new MicrodataExtractor(),
			// Most generic heuristic: only after every platform extractor declines.
			new PlainGigListExtractor(),
			// Plain "M/D title time" lines under month headings: last resort before HTML fallback.
			new MonthHeadingGigListExtractor(),
		);
	}

	/**
	 * Get registered paginators in priority order.
	 *
	 * @return PaginatorInterface[]
	 */
	private function getPaginators(): array {
		return array(
			new JsonApiPaginator(),
			new HtmlLinkPaginator(),
		);
	}

	/**
	 * Execute web scraper with structured data extraction and AI fallback.
	 */
	protected function executeFetch( array $config, ExecutionContext $context ): array {
		$context->log(
			'debug',
			'Universal Web Scraper: Payload received',
			array(
				'config_keys' => array_keys( $config ),
			)
		);

		$url = $config['source_url'] ?? '';

		if ( empty( $url ) ) {
			$context->log(
				'error',
				'Universal Web Scraper: No URL configured',
				array(
					'config' => $config,
				)
			);
			return array();
		}

		// Optional probe limits (test-event-scraper): all null in production.
		$probe_max_pages    = ProbeLimits::maxPages();
		$probe_max_follows  = ProbeLimits::maxDetailFollows();
		$max_pages          = null === $probe_max_pages ? self::MAX_PAGES : min( self::MAX_PAGES, $probe_max_pages );
		$probe_limits_scope = ProbeLimits::current();
		if ( ! ProbeLimits::isEmpty( $probe_limits_scope ) ) {
			$context->log( 'info', 'Universal Web Scraper: Probe limits active', $probe_limits_scope );
		}

		// The detail-page enrichment budget spans the whole fetch cycle.
		$this->detail_enricher->resetBudget( $probe_max_follows );
		$this->linked_event_pages->resetBudget( $probe_max_follows );
		foreach ( $this->extractors as $extractor ) {
			if ( method_exists( $extractor, 'resetRunCache' ) ) {
				$extractor->resetRunCache();
			}
		}
		$this->fetch_tiers     = array();
		$this->fetch_via_proxy = array();

		$context->log(
			'info',
			'Universal Web Scraper: Starting event extraction',
			array(
				'url' => $url,
			)
		);

		// ICS feeds: single fetch, no pagination
		if ( preg_match( '/\.ics($|\?)/i', $url ) ) {
			$context->log(
				'info',
				'Universal Web Scraper: Direct ICS feed URL detected',
				array(
					'url' => $url,
				)
			);

			$content = $this->fetch_html( $url, $context );
			if ( ! empty( $content ) ) {
				$result = $this->tryStructuredDataExtraction(
					$content,
					$url,
					$config,
					$context
				);

				if ( null !== $result ) {
					return $result;
				}
			}
			return array();
		}

		// Unified pagination loop
		$current_url       = $url;
		$current_page      = 1;
		$visited_urls      = array();
		$accumulated_items = array();
		$accumulated_keys  = array();

		while ( $current_page <= $max_pages ) {
			// A passed probe deadline stops pagination; earlier pages are kept.
			if ( 1 < $current_page && ProbeLimits::deadlinePassed() ) {
				$context->log(
					'info',
					'Universal Web Scraper: Probe deadline passed, ending pagination',
					array(
						'url'  => $current_url,
						'page' => $current_page,
					)
				);
				break;
			}

			$url_hash = md5( $current_url );
			if ( isset( $visited_urls[ $url_hash ] ) ) {
				$context->log(
					'debug',
					'Universal Web Scraper: Already visited URL, ending pagination',
					array(
						'url' => $current_url,
					)
				);
				break;
			}
			$visited_urls[ $url_hash ] = true;

			$fetch_error = null;
			try {
				$html_content = $this->fetch_html( $current_url, $context );
			} catch ( \RuntimeException $e ) {
				if ( 1 < $current_page ) {
					// Keep events from earlier pages; a later page failing ends pagination.
					$context->log(
						'warning',
						'Universal Web Scraper: Pagination request failed, keeping earlier pages',
						array(
							'url'   => $current_url,
							'page'  => $current_page,
							'error' => $e->getMessage(),
						)
					);
					break;
				}
				$fetch_error  = $e;
				$html_content = '';
			}
			if ( empty( $html_content ) ) {
				if ( 1 === $current_page ) {
					// The REST API cannot honor the RHP venue-link filter.
					$discovered_api = null === RhpEventsExtractor::venueFilterFromUrl( $url )
						? $this->attemptWordPressApiDiscovery( $current_url, $context )
						: null;
					if ( $discovered_api ) {
						$context->log(
							'info',
							'Universal Web Scraper: Fallback API discovery successful',
							array(
								'api_url' => $discovered_api,
							)
						);
						$api_content = $this->fetch_html( $discovered_api, $context );
						if ( ! empty( $api_content ) ) {
							return $this->tryStructuredDataExtraction(
								$api_content,
								$discovered_api,
								$config,
								$context
							) ?? array();
						}
					}
					if ( null !== $fetch_error ) {
						throw $fetch_error;
					}
					return array();
				}
				break;
			}

			// Canva Sites render client-side; decode their document JSON into
			// plain HTML for the extractor chain and HTML-section/AI fallback.
			// The original page URL is kept for processing and provenance.
			$canva_html = ( new CanvaSiteResolver() )->resolve( $html_content, $current_url );
			$is_canva   = null !== $canva_html;
			if ( $is_canva ) {
				$context->log(
					'info',
					'Universal Web Scraper: Decoded Canva Site document',
					array(
						'source_url'     => $current_url,
						'decoded_length' => strlen( $canva_html ),
					)
				);
				$html_content = $canva_html;
			}

			// Try structured data extraction first
			$structured_result = $this->tryStructuredDataExtraction(
				$html_content,
				$current_url,
				$config,
				$context
			);

			// Client-rendered listing pages (e.g. City Winery's vivenu widget)
			// can still advertise an iCal feed via <link rel="alternate"
			// type="text/calendar">. Matching extractors already ran above, so
			// they keep precedence; the feed is only followed when they found nothing.
			if ( null === $structured_result && 1 === $current_page && ! $is_canva ) {
				// TicketWeb plugin calendar view: events only come from the
				// plugin's own admin-ajax `get_events_for_calendar` request.
				$calendar_result = $this->tryTicketWebPluginCalendar( $html_content, $current_url, $config, $context );
				if ( null !== $calendar_result ) {
					return $calendar_result;
				}

				// Dice event list widget: events only come from the Dice partner API.
				$dice_result = $this->tryDiceEventListWidget( $html_content, $current_url, $config, $context );
				if ( null !== $dice_result ) {
					return $dice_result;
				}

				$feed_result = $this->tryAdvertisedCalendarFeed( $html_content, $current_url, $config, $context );
				if ( null !== $feed_result ) {
					return $feed_result;
				}
			}

			// Structured extractors containing only past/filtered events return null.
			// Before AI fallbacks, look for Event JSON-LD on linked detail pages.
			// Decoded Canva Sites skip this: their links are mostly off-site ticket
			// or shop pages, and a single JSON-LD hit would short-circuit the
			// per-section AI fallback that reads every other event on the page.
			if ( null === $structured_result && ! $is_canva ) {
				$linked_events = $this->linked_event_pages->extract( $html_content, $current_url );
				if ( ! empty( $linked_events ) ) {
					$structured_result = $this->processor->process(
						$linked_events,
						'linked_event_pages+jsonld',
						$current_url,
						$config,
						$context
					);
				}
			}

			if ( null !== $structured_result ) {
				// Accumulate items from structured extraction and continue
				// pagination instead of returning immediately. This allows
				// multi-page APIs (e.g. Tribe Events with 9 pages) to be
				// fully scraped in a single fetch cycle.
				$page_items = isset( $structured_result['items'] ) ? $structured_result['items'] : array( $structured_result );
				$new_keys   = array();
				foreach ( $page_items as $page_item ) {
					$item_key = self::accumulationKey( $page_item );
					if ( ! isset( $accumulated_keys[ $item_key ] ) ) {
						$new_keys[ $item_key ] = true;
					}
				}

				// Repeated results end pagination, but an empty page produced by
				// venue filtering can still lead to a page with matching rows.
				if ( 1 < $current_page && ! empty( $page_items ) && empty( $new_keys ) ) {
					$context->log(
						'info',
						'Universal Web Scraper: Page added no new events, ending pagination',
						array(
							'page'       => $current_page,
							'page_items' => count( $page_items ),
							'source_url' => $current_url,
						)
					);
					break;
				}

				$accumulated_keys += $new_keys;

				$accumulated_items = array_merge( $accumulated_items, $page_items );

				$context->log(
					'info',
					'Universal Web Scraper: Accumulated structured items from page',
					array(
						'page'        => $current_page,
						'page_items'  => count( $page_items ),
						'total_items' => count( $accumulated_items ),
						'source_url'  => $current_url,
					)
				);

				// Check for next page — structured sources often have pagination
				$next_url = $this->findNextPage( $current_url, $html_content, $context );
				if ( null === $next_url ) {
					break;
				}

				$current_url = $next_url;
				++$current_page;

				$context->log(
					'info',
					'Universal Web Scraper: Moving to next page',
					array(
						'page'     => $current_page,
						'next_url' => $next_url,
					)
				);
				continue;
			}

			// If we already have accumulated items from prior pages but this
			// page has no structured data, stop accumulating.
			if ( ! empty( $accumulated_items ) ) {
				break;
			}

			// Fall back to HTML section extraction
			$html_result = $this->tryHtmlSectionExtraction(
				$html_content,
				$current_url,
				$config,
				$context,
				$current_page
			);

			if ( null !== $html_result ) {
				return $html_result;
			}

			// Final fallback: AI Vision flyer extraction
			$vision_result = $this->tryVisionExtraction(
				$html_content,
				$current_url,
				$config,
				$context
			);

			if ( null !== $vision_result ) {
				return $vision_result;
			}

			// Find next page via paginators
			$next_url = $this->findNextPage( $current_url, $html_content, $context );
			if ( null === $next_url ) {
				$context->log(
					'info',
					'Universal Web Scraper: No more pages to process',
					array(
						'pages_checked' => $current_page,
					)
				);
				break;
			}

			$current_url = $next_url;
			++$current_page;

			$context->log(
				'info',
				'Universal Web Scraper: Moving to next page',
				array(
					'page'     => $current_page,
					'next_url' => $next_url,
				)
			);
		}

		// Return accumulated items from structured extraction across all pages.
		if ( ! empty( $accumulated_items ) ) {
			$context->log(
				'info',
				'Universal Web Scraper: Returning accumulated items from all pages',
				array(
					'total_items'  => count( $accumulated_items ),
					'pages_loaded' => $current_page,
				)
			);
			return array( 'items' => $accumulated_items );
		}

		return array();
	}

	/**
	 * Stable key for one accumulated structured item (pagination progress check).
	 *
	 * @param mixed $item Structured item from StructuredDataProcessor.
	 */
	private static function accumulationKey( $item ): string {
		if ( is_array( $item ) ) {
			$identifier = (string) ( $item['metadata']['item_identifier'] ?? '' );
			if ( '' !== $identifier ) {
				return 'id:' . $identifier;
			}
			if ( isset( $item['content'] ) ) {
				return 'content:' . md5( (string) wp_json_encode( $item['content'] ) );
			}
		}

		return 'item:' . md5( (string) wp_json_encode( $item ) );
	}

	/**
	 * Follow an iCal feed advertised by the page and run it through the ICS path.
	 *
	 * @param string           $html_content Listing page HTML.
	 * @param string           $page_url     Listing page URL.
	 * @param array            $config       Handler config.
	 * @param ExecutionContext $context      Execution context.
	 * @return array|null Structured result, or null when no usable feed was found.
	 */
	private function tryAdvertisedCalendarFeed(
		string $html_content,
		string $page_url,
		array $config,
		ExecutionContext $context
	): ?array {
		$feed_url = AdvertisedCalendarFeed::discover( $html_content, $page_url );
		if ( null === $feed_url || $feed_url === $page_url ) {
			return null;
		}

		$context->log(
			'info',
			'Universal Web Scraper: Following advertised iCal feed',
			array(
				'source_url' => $page_url,
				'feed_url'   => $feed_url,
			)
		);

		try {
			$feed_content = $this->fetch_html( $feed_url, $context );
		} catch ( \RuntimeException $e ) {
			// The listing page itself loaded; keep the existing fallbacks.
			$context->log(
				'warning',
				'Universal Web Scraper: Advertised iCal feed fetch failed',
				array(
					'source_url' => $page_url,
					'feed_url'   => $feed_url,
					'error'      => $e->getMessage(),
				)
			);
			return null;
		}

		if ( '' === $feed_content ) {
			return null;
		}

		$ics = new IcsExtractor();
		if ( ! $ics->canExtract( $feed_content ) ) {
			return null;
		}

		return $this->tryStructuredDataExtraction( $feed_content, $feed_url, $config, $context, false );
	}

	/**
	 * Follow the TicketWeb plugin calendar's admin-ajax feed advertised inline.
	 *
	 * @param string           $html_content Calendar page HTML.
	 * @param string           $page_url     Calendar page URL.
	 * @param array            $config       Handler config.
	 * @param ExecutionContext $context      Execution context.
	 * @return array|null Structured result, or null when no usable feed was found.
	 */
	private function tryTicketWebPluginCalendar(
		string $html_content,
		string $page_url,
		array $config,
		ExecutionContext $context
	): ?array {
		$calendar = TicketWebPluginCalendar::discover( $html_content, $page_url );
		if ( null === $calendar ) {
			return null;
		}

		$context->log(
			'info',
			'Universal Web Scraper: Requesting TicketWeb plugin calendar events',
			array(
				'source_url' => $page_url,
				'ajax_url'   => $calendar['ajax_url'],
			)
		);

		$data = TicketWebPluginCalendar::fetch( $calendar, $page_url );
		if ( null === $data ) {
			$context->log(
				'warning',
				'Universal Web Scraper: TicketWeb plugin calendar request returned no events',
				array(
					'source_url' => $page_url,
					'ajax_url'   => $calendar['ajax_url'],
				)
			);
			return null;
		}

		$extractor = new TicketWebPluginExtractor();
		$events    = $extractor->extractCalendarResponse( $data, $page_url );
		if ( empty( $events ) ) {
			return null;
		}

		$context->log(
			'info',
			'Universal Web Scraper: Found structured data',
			array(
				'extractor'   => $extractor->getMethod(),
				'event_count' => count( $events ),
				'source_url'  => $page_url,
			)
		);

		return $this->processor->process( $events, $extractor->getMethod(), $page_url, $config, $context );
	}

	/**
	 * Import the events of Dice event list widgets configured inline.
	 *
	 * @param string           $html_content Page HTML.
	 * @param string           $page_url     Page URL.
	 * @param array            $config       Handler config.
	 * @param ExecutionContext $context      Execution context.
	 * @return array|null Structured result, or null when no widget returned events.
	 */
	private function tryDiceEventListWidget(
		string $html_content,
		string $page_url,
		array $config,
		ExecutionContext $context
	): ?array {
		$widgets = DiceEventListWidget::discover( $html_content );
		if ( empty( $widgets ) ) {
			return null;
		}

		$events = DiceEventListWidget::fetch( $widgets, $page_url, array( $context, 'log' ) );
		if ( empty( $events ) ) {
			return null;
		}

		$context->log(
			'info',
			'Universal Web Scraper: Found structured data',
			array(
				'extractor'   => DiceEventListWidget::METHOD,
				'event_count' => count( $events ),
				'source_url'  => $page_url,
			)
		);

		return $this->processor->process( $events, DiceEventListWidget::METHOD, $page_url, $config, $context );
	}

	/**
	 * Try structured data extraction using registered extractors.
	 */
	private function tryStructuredDataExtraction(
		string $html_content,
		string $current_url,
		array $config,
		ExecutionContext $context,
		bool $resolve_embeds = true
	): ?array {
		// Read the configured URL on every page, since next links can drop the filter.
		$rhp_filter  = RhpEventsExtractor::venueFilterFromUrl( $config['source_url'] ?? $current_url );
		$extractors  = null !== $rhp_filter ? array( new RhpEventsExtractor() ) : $this->extractors;
		$extract_url = null !== $rhp_filter
			? add_query_arg( RhpEventsExtractor::VENUE_QUERY_PARAM, rawurlencode( implode( ',', $rhp_filter ) ), $current_url )
			: $current_url;

		foreach ( $extractors as $extractor ) {
			if ( ! $extractor->canExtract( $html_content ) ) {
				continue;
			}

			$events = $extractor->extract( $html_content, $extract_url );
			if ( empty( $events ) ) {
				continue;
			}

			$context->log(
				'info',
				'Universal Web Scraper: Found structured data',
				array(
					'extractor'   => $extractor->getMethod(),
					'event_count' => count( $events ),
					'source_url'  => $current_url,
				)
			);

			$extraction_method = $extractor->getMethod();
			$events            = $this->runDetailEnrichers( $extractor, $events, $current_url, $context, $extraction_method );

			$result = $this->processor->process(
				$events,
				$extraction_method,
				$current_url,
				$config,
				$context
			);

			if ( null !== $result ) {
				return $result;
			}
		}

		// Only resolve after the top-level chain fails. Run the same chain on
		// each embed, retaining the original page URL for processing and provenance.
		if ( $resolve_embeds && null === $rhp_filter ) {
			$items = null;
			foreach ( ( new WixEmbedResolver() )->resolve( $html_content ) as $embed_html ) {
				$result = $this->tryStructuredDataExtraction( $embed_html, $current_url, $config, $context, false );
				if ( null !== $result ) {
					$items = array_merge( $items ?? array(), $result['items'] ?? array( $result ) );
				}
			}
			if ( null !== $items ) {
				return array( 'items' => $items );
			}
		}

		// A slug filter must never fall through to HTML, vision or linked events.
		return null !== $rhp_filter ? array( 'items' => array() ) : null;
	}

	/**
	 * Run the detail-page enrichment stage for extractors that opt in.
	 *
	 * Extractors declare the fields they want enriched via
	 * needsDetailEnrichment() (e.g. Bandzoogle declares startTime). When a
	 * source fills at least one field, the passed-by-reference
	 * extraction_method gains a provenance suffix:
	 * "bandzoogle+detail:time_text".
	 *
	 * @param object           $extractor         Extractor that produced the events.
	 * @param array            $events            Extracted events.
	 * @param string           $current_url       Listing page URL.
	 * @param ExecutionContext $context           Execution context.
	 * @param string           $extraction_method Extraction method (modified by reference).
	 * @return array Events after enrichment.
	 */
	private function runDetailEnrichers(
		object $extractor,
		array $events,
		string $current_url,
		ExecutionContext $context,
		string &$extraction_method
	): array {
		if ( ! method_exists( $extractor, 'needsDetailEnrichment' ) ) {
			return $events;
		}

		$fields = (array) $extractor->needsDetailEnrichment();
		if ( empty( $fields ) ) {
			return $events;
		}

		$events = $this->detail_enricher->run( $events, $fields, $current_url, $context );

		$detail_sources = $this->detail_enricher->getLastRunSources();
		if ( ! empty( $detail_sources ) ) {
			$extraction_method .= '+detail:' . implode( ',', $detail_sources );
		}

		return $events;
	}

	/**
	 * Try HTML section extraction (AI fallback).
	 */
	private function tryHtmlSectionExtraction(
		string $html_content,
		string $current_url,
		array $config,
		ExecutionContext $context,
		int $current_page
	): ?array {
		// Selection-time prefilter via Data Machine core primitive.
		// The collector skips processed/claimed/duplicate sections while this
		// method keeps event-specific filters (HTML validity, title keywords,
		// include/exclude keywords). FetchHandler remains authoritative after
		// executeFetch() returns.
		$section_collector = new FreshCandidateCollector( $context );

		while ( true ) {
			$event_section = $this->extract_event_sections( $html_content, $current_url, $context, $section_collector );

			if ( empty( $event_section ) ) {
				$section_collector->markExhausted();
				break;
			}

			$context->log(
				'info',
				'Universal Web Scraper: Processing event section',
				array(
					'section_identifier' => $event_section['identifier'],
					'page'               => $current_page,
				)
			);

			$raw_html_data = $this->extract_raw_html_section( $event_section['raw_html'], $current_url, $context, $config );

			if ( ! $raw_html_data ) {
				continue;
			}

			$section_title = $this->extract_section_title( $raw_html_data );
			if ( '' !== $section_title && $this->shouldSkipEventTitle( $section_title ) ) {
				continue;
			}

			$search_text = html_entity_decode( wp_strip_all_tags( $raw_html_data ) );

			if ( ! $this->applyKeywordSearch( $search_text, $config['search'] ?? '' ) ) {
				$context->log(
					'debug',
					'Universal Web Scraper: Skipping event section (include keywords)',
					array(
						'section_identifier' => $event_section['identifier'],
						'source_url'         => $current_url,
					)
				);
				continue;
			}

			if ( $this->applyExcludeKeywords( $search_text, $config['exclude_keywords'] ?? '' ) ) {
				$context->log(
					'debug',
					'Universal Web Scraper: Skipping event section (exclude keywords)',
					array(
						'section_identifier' => $event_section['identifier'],
						'source_url'         => $current_url,
					)
				);
				continue;
			}

			$context->log(
				'info',
				'Universal Web Scraper: Found eligible HTML section',
				array(
					'source_url'         => $current_url,
					'section_identifier' => $event_section['identifier'],
					'page'               => $current_page,
				)
			);

			$detail_data = array();
			if ( ! EventSectionDetails::hasDateAndTime( $raw_html_data ) ) {
				$dom = new \DOMDocument();
				libxml_use_internal_errors( true );
				$dom->loadHTML( '<html><body>' . $raw_html_data . '</body></html>' );
				libxml_clear_errors();
				$links = EventSectionDetails::links( $dom->documentElement, $current_url );
				if ( 1 === count( $links ) ) {
					$detail_url  = array_key_first( $links );
					$detail_html = $this->detail_enricher->fetchSectionDetail( $detail_url, $context );
					if ( ! empty( $detail_html ) ) {
						$detail_data = array(
							'detail_url'  => $detail_url,
							'detail_html' => $this->extract_raw_html_section( $detail_html, $detail_url, $context, $config ),
						);
					}
				}
			}

			return array(
				'title'    => 'Raw HTML Event Section',
				'content'  => wp_json_encode(
					array(
						'raw_html'           => $raw_html_data,
						'source_url'         => $current_url,
						'import_source'      => 'universal_web_scraper',
						'section_identifier' => $event_section['identifier'],
					) + $detail_data,
					JSON_PRETTY_PRINT
				),
				'metadata' => array(
					'source_type'      => 'universal_web_scraper',
					'pipeline_id'      => $context->getPipelineId(),
					'flow_id'          => $context->getFlowId(),
					'original_title'   => 'HTML Section from ' . wp_parse_url( $current_url, PHP_URL_HOST ),
					'_engine_data'     => array( 'source_url' => $detail_data['detail_url'] ?? $current_url ) + ( ! empty( $config['event_room'] ) ? EventEngineData::buildConfiguredVenueEngineData( $config ) : array() ),
					'event_identifier' => $event_section['identifier'],
					'item_identifier'  => $event_section['identifier'],
					'import_timestamp' => time(),
				),
			);
		}

		return null;
	}

	/**
	 * Try vision-based extraction from flyer images (final fallback).
	 *
	 * Analyzes potential event flyer images using AI vision when both
	 * structured data and HTML section extraction have failed.
	 *
	 * Checks for Square Online embedded images first (via SquareOnlineExtractor),
	 * then falls back to standard HTML image detection (via VisionExtractor).
	 *
	 * @since 0.9.18
	 * @since 0.9.19 Added Square Online support via SquareOnlineExtractor
	 */
	private function tryVisionExtraction(
		string $html_content,
		string $current_url,
		array $config,
		ExecutionContext $context
	): ?array {
		$candidates        = null;
		$extraction_method = 'vision';

		$squareExtractor = new SquareOnlineExtractor();
		if ( $squareExtractor->canExtract( $html_content ) ) {
			$candidates = $squareExtractor->getImageCandidates( $html_content, $current_url );
			if ( ! empty( $candidates ) ) {
				$extraction_method = $squareExtractor->getMethod();
				$context->log(
					'info',
					'Universal Web Scraper: Found Square Online embedded images',
					array(
						'url'             => $current_url,
						'candidate_count' => count( $candidates ),
					)
				);
			}
		}

		if ( empty( $candidates ) ) {
			$visionExtractor = new VisionExtractor();

			if ( ! $visionExtractor->canExtractWithUrl( $html_content, $current_url ) ) {
				$context->log(
					'debug',
					'Universal Web Scraper: Vision extraction skipped - no viable image candidates',
					array( 'url' => $current_url )
				);
				return null;
			}
		}

		$context->log(
			'info',
			'Universal Web Scraper: Attempting vision extraction fallback',
			array(
				'url'    => $current_url,
				'method' => $extraction_method,
			)
		);

		$visionProcessor = new VisionExtractionProcessor( $this );
		$result          = $visionProcessor->process( $html_content, $current_url, $config, $context, $candidates );

		if ( empty( $result ) ) {
			return null;
		}

		// VisionExtractionProcessor returns per-item engine data via _engine_data.
		$vision_data = $result[0];

		$metadata = array(
			'source_type'       => 'vision_flyer',
			'extraction_method' => $extraction_method,
			'pipeline_id'       => $context->getPipelineId(),
			'flow_id'           => $context->getFlowId(),
			'import_timestamp'  => time(),
		);

		// Pass through item_identifier from VisionExtractionProcessor.
		if ( ! empty( $vision_data['image_identifier'] ) ) {
			$metadata['item_identifier'] = $vision_data['image_identifier'];
		}

		// Pass through per-item engine data for batch fan-out.
		if ( ! empty( $vision_data['_engine_data'] ) ) {
			$metadata['_engine_data'] = $vision_data['_engine_data'];
		}

		return array(
			'title'    => 'Vision Flyer Analysis',
			'content'  => wp_json_encode(
				array(
					'source_type'       => 'vision_flyer',
					'image_url'         => $vision_data['image_url'] ?? '',
					'page_url'          => $vision_data['page_url'] ?? $current_url,
					'extraction_method' => $extraction_method,
					'venue_config'      => array(
						'venue'      => $config['venue'] ?? '',
						'venue_name' => $config['venue_name'] ?? '',
					),
				),
				JSON_PRETTY_PRINT
			),
			'metadata' => $metadata,
		);
	}

	/**
	 * Fetch HTML content from URL.
	 *
	 * Delegates to the shared TieredFetcher, which escalates plain fetch →
	 * browser headers → proxy → headless render until real content (not a
	 * bot challenge) comes back. The winning tier is logged and recorded in
	 * the job's engine data under `fetch_tiers`.
	 *
	 * @throws \RuntimeException When every tier fails.
	 */
	private function fetch_html( string $url, ExecutionContext $context ): string {
		$fetch = ( new TieredFetcher() )->fetch(
			null === RhpEventsExtractor::venueFilterFromUrl( $url ) ? $url : remove_query_arg( RhpEventsExtractor::VENUE_QUERY_PARAM, $url ),
			array(
				'timeout' => 30,
				'context' => 'Universal Web Scraper',
			)
		);

		$attempt_summary = implode(
			'; ',
			array_map(
				static fn( array $attempt ): string => sprintf( '%s=%s(%d)', $attempt['tier'], $attempt['outcome'], $attempt['status_code'] ),
				$fetch['attempts']
			)
		);

		$this->fetch_tiers[ $url ]     = $fetch['success'] ? (string) $fetch['tier'] : ( $fetch['blocked'] ? 'bot_blocked' : 'failed' );
		$this->fetch_via_proxy[ $url ] = ! empty( $fetch['via_proxy'] );
		$context->storeEngineData(
			array(
				'fetch_tiers'     => $this->fetch_tiers,
				'fetch_via_proxy' => $this->fetch_via_proxy,
			)
		);

		$context->log(
			$fetch['success'] ? 'info' : 'warning',
			'Universal Web Scraper: Tiered fetch ' . ( $fetch['success'] ? 'succeeded' : 'exhausted' ),
			array(
				'url'        => $url,
				'fetch_tier' => $fetch['tier'],
				'via_proxy'  => ! empty( $fetch['via_proxy'] ),
				'attempts'   => $attempt_summary,
				'challenge'  => $fetch['challenge'],
				'blocked'    => $fetch['blocked'],
			)
		);

		$result = array(
			'success' => $fetch['success'],
			'data'    => $fetch['data'],
			'error'   => '' === $attempt_summary ? $fetch['error'] : $fetch['error'] . ' [' . $attempt_summary . ']',
		);

		if ( ! $result['success'] ) {
			$error_message = '' !== $result['error'] ? $result['error'] : 'Unknown error';

			// Distinguish permanently-unreachable sources (DNS gone) from
			// transient transport failures. A dead-DNS venue site retries its
			// WP REST + Tribe Events fallbacks every cron cycle and would
			// otherwise log at `error` severity indefinitely, flooding the log.
			//
			// Downgrade unrecoverable-source failures to a single clear
			// `warning` signal. This mirrors the existing HttpClient policy of
			// treating expected external attrition (bot-blocks, moved pages,
			// origin-down) as `warning` rather than a Data-Machine-side fault.
			// Operators surface these via the venues tooling for re-qualify or
			// removal; the flow itself is left untouched here.
			if ( $this->isUnrecoverableSourceError( $error_message ) ) {
				$context->log(
					'warning',
					'Universal Web Scraper: Source permanently unreachable (DNS failure) — skipping',
					array(
						'url'    => $url,
						'error'  => $error_message,
						'reason' => 'dns_unresolvable',
					)
				);
			} else {
				$context->log(
					'error',
					'Universal Web Scraper: HTTP request failed',
					array(
						'url'   => $url,
						'error' => $error_message,
					)
				);
			}

			// FetchHandler only accepts array returns. FetchStep converts exceptions
			// to WP_Error so transport failures cannot become completed_no_items.
			throw new \RuntimeException(
				esc_html( sprintf( 'Universal Web Scraper: HTTP request failed for %s: %s', $url, $error_message ) )
			);
		}

		if ( empty( $result['data'] ) ) {
			$context->log(
				'error',
				'Universal Web Scraper: Empty response body',
				array(
					'url' => $url,
				)
			);
			return '';
		}

		return $result['data'];
	}

	/**
	 * Classify an HTTP failure message as an unrecoverable source error.
	 *
	 * Unrecoverable means the source host cannot be reached at all because its
	 * DNS no longer resolves (the domain is dead / gone, not rate-limited or
	 * temporarily down). These never succeed on retry, so they should not be
	 * logged at `error` severity on every cron cycle.
	 *
	 * Detection is signature-based against the cURL / resolver error strings
	 * that surface through WordPress' HTTP transport. It is intentionally
	 * generic — no hardcoded hostnames.
	 *
	 * Matched signatures:
	 * - `cURL error 6` — CURLE_COULDNT_RESOLVE_HOST
	 * - `Could not resolve host` — cURL human-readable message
	 * - `Could not resolve: ...` — alternate cURL resolver phrasing
	 * - `Name or service not known` / `nodename nor servname` — getaddrinfo
	 * - `NXDOMAIN` — non-existent domain from the resolver
	 *
	 * @param string $error_message The failure message from the HTTP result.
	 * @return bool True when the source is permanently unreachable.
	 */
	private function isUnrecoverableSourceError( string $error_message ): bool {
		if ( '' === $error_message ) {
			return false;
		}

		$signatures = array(
			'curl error 6',
			'could not resolve host',
			'could not resolve:',
			'name or service not known',
			'nodename nor servname',
			'nxdomain',
		);

		$haystack = strtolower( $error_message );

		foreach ( $signatures as $signature ) {
			if ( false !== strpos( $haystack, $signature ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract first fresh event HTML section from content.
	 */
	private function extract_event_sections( string $html_content, string $url, ExecutionContext $context, FreshCandidateCollector $section_collector ): ?array {
		$finder = new EventSectionFinder(
			$section_collector,
			fn ( string $html ): string => $this->clean_html_for_ai( $html ),
			fn ( string $ymd ): bool => $this->isPastEvent( $ymd )
		);

		$event_section = $finder->find_first_eligible_section( $html_content, $url, $context );
		if ( null !== $event_section ) {
			$context->log(
				'debug',
				'Universal Web Scraper: Matched event section selector',
				array(
					'selector' => $event_section['selector'],
					'url'      => $url,
				)
			);
		}

		return $event_section;
	}

	/**
	 * Attempt to discover WordPress API endpoint if initial fetch fails.
	 */
	private function attemptWordPressApiDiscovery( string $url, ExecutionContext $context ): ?string {
		$parsed = wp_parse_url( $url );
		if ( empty( $parsed['host'] ) ) {
			return null;
		}

		$base_url  = ( $parsed['scheme'] ?? 'https' ) . '://' . $parsed['host'];
		$endpoints = array(
			$base_url . '/wp-json/tribe/events/v1/events?per_page=100',
			$base_url . '/wp-json/wp/v2/events?per_page=100',
		);

		foreach ( $endpoints as $endpoint ) {
			// Site-level result (including negatives) is shared across
			// scraper calls in this process for a short TTL (issue #4351).
			$found = SiteDiscoveryCache::remember(
				'api_discovery:' . $endpoint,
				static fn(): bool => self::probeApiEndpoint( $endpoint )
			);
			if ( $found ) {
				return $endpoint;
			}
		}

		return null;
	}

	/**
	 * Whether a WP events API endpoint answers with an events payload.
	 *
	 * @param string $endpoint API endpoint URL.
	 */
	private static function probeApiEndpoint( string $endpoint ): bool {
		$result = \DataMachine\Core\HttpClient::get(
			$endpoint,
			array(
				'timeout'      => 10,
				'browser_mode' => true,
				'context'      => 'Universal Web Scraper (API Fallback)',
			)
		);

		if ( ! $result['success'] || empty( $result['data'] ) ) {
			return false;
		}

		$data = json_decode( $result['data'], true );
		return is_array( $data ) && ( isset( $data['events'] ) || ( isset( $data[0] ) && isset( $data[0]['id'] ) ) );
	}

	/**
	 * Find next page URL using registered paginators.
	 *
	 * @param string           $url     Current page URL.
	 * @param string           $content Current page content.
	 * @param ExecutionContext $context Execution context for logging.
	 * @return string|null Next page URL, or null if no more pages.
	 */
	private function findNextPage( string $url, string $content, ExecutionContext $context ): ?string {
		foreach ( $this->paginators as $paginator ) {
			if ( $paginator->canPaginate( $url, $content ) ) {
				$next = $paginator->getNextPageUrl( $url, $content );
				if ( null !== $next ) {
					$context->log(
						'debug',
						'Universal Web Scraper: Pagination via ' . $paginator->getMethod(),
						array(
							'next_url' => $next,
						)
					);
					return $next;
				}
			}
		}
		return null;
	}

	/**
	 * Clean HTML for AI processing.
	 */
	private function clean_html_for_ai( string $html ): string {
		$html = preg_replace( '/<script\b[^>]*>(.*?)<\/script>/is', '', $html );
		$html = preg_replace( '/<style\b[^>]*>(.*?)<\/style>/is', '', $html );
		$html = preg_replace( '/<!--.*?-->/s', '', $html );
		$html = preg_replace( '/\s+/', ' ', $html );
		return trim( $html );
	}

	/**
	 * Extract a potential title from HTML section for early filtering.
	 */
	private function extract_section_title( string $html ): string {
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();

		$xpath = new \DOMXPath( $dom );

		$queries = array(
			'//h1',
			'//h2',
			'//h3',
			"//*[contains(@class, 'title')]",
			"//*[contains(@class, 'event-name')]",
			"//*[contains(@class, 'EventLink')]//a",
			"//*[@itemprop='name']",
		);

		foreach ( $queries as $query ) {
			$nodes = $xpath->query( $query );
			if ( false !== $nodes && $nodes->length > 0 ) {
				$first = $nodes->item( 0 );
				if ( $first instanceof \DOMElement ) {
					$text = trim( $first->textContent );
					if ( ! empty( $text ) ) {
						return $text;
					}
				}
			}
		}

		return '';
	}

	/**
	 * Extract raw HTML section for AI processing.
	 */
	private function extract_raw_html_section( string $section_html, string $source_url, ExecutionContext $context, array $config = array() ): ?string {
		$cleaned = $this->clean_html_for_ai( $section_html );

		if ( empty( $cleaned ) || strlen( $cleaned ) < 50 ) {
			$context->log(
				'debug',
				'Universal Web Scraper: HTML section too short after cleaning',
				array(
					'source_url'     => $source_url,
					'cleaned_length' => strlen( $cleaned ),
				)
			);
			return null;
		}

		if ( strlen( $cleaned ) > 50000 ) {
			$cleaned = substr( $cleaned, 0, 50000 );
			$context->log(
				'debug',
				'Universal Web Scraper: Truncated HTML section to 50KB',
				array(
					'source_url' => $source_url,
				)
			);
		}

		return $cleaned;
	}
}
