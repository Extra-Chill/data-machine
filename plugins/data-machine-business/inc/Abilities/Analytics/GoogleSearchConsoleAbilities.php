<?php
/**
 * Google Search Console Abilities
 *
 * Primitive ability for Google Search Console Search Analytics API.
 * All GSC data — tools, CLI, REST, chat — flows through this ability.
 *
 * @package DataMachineBusiness\Abilities\Analytics
 * @since 0.25.0
 */

namespace DataMachineBusiness\Abilities\Analytics;

use DataMachineBusiness\OAuth\Providers\GoogleServiceAccountAuth;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\HttpClient;

defined( 'ABSPATH' ) || exit;

class GoogleSearchConsoleAbilities {

	/**
	 * Option key for storing GSC configuration.
	 *
	 * @var string
	 */
	const CONFIG_OPTION = 'datamachine_gsc_config';

	/** OAuth scope this ability requests. */
	const SCOPE = 'https://www.googleapis.com/auth/webmasters';


	/**
	 * Action-to-dimensions mapping.
	 *
	 * @var array
	 */
	const ACTION_DIMENSIONS = array(
		'query_stats'      => array( 'query' ),
		'page_stats'       => array( 'page' ),
		'query_page_stats' => array( 'query', 'page' ),
		'date_stats'       => array( 'date' ),
	);

	/**
	 * Search types accepted by the Search Analytics API.
	 *
	 * @var string[]
	 */
	const SEARCH_TYPES = array( 'web', 'image', 'video', 'news', 'discover', 'googleNews' );

	/**
	 * Device filter values accepted by the Search Analytics API.
	 *
	 * @var string[]
	 */
	const DEVICES = array( 'DESKTOP', 'MOBILE', 'TABLET' );

	/**
	 * Default result limit.
	 *
	 * @var int
	 */
	const DEFAULT_LIMIT = 25;

	/**
	 * Maximum result limit.
	 *
	 * @var int
	 */
	const MAX_LIMIT = 25000;

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbilities();
		self::$registered = true;
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/google-search-console',
				array(
					'label'               => __( 'Google Search Console', 'data-machine-business' ),
					'description'         => __( 'Fetch search analytics data from Google Search Console API', 'data-machine-business' ),
					'category'            => 'datamachine-analytics',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'action' ),
						'properties' => array(
							'action'            => array(
								'type'        => 'string',
								'description' => 'Action to perform: query_stats, page_stats, query_page_stats, date_stats, inspect_url, list_sitemaps, get_sitemap, submit_sitemap.',
							),
							'url'               => array(
								'type'        => 'string',
								'description' => 'Full URL to inspect (required for inspect_url action).',
							),
							'sitemap_url'       => array(
								'type'        => 'string',
								'description' => 'Sitemap URL (required for get_sitemap and submit_sitemap actions).',
							),
							'site_url'          => array(
								'type'        => 'string',
								'description' => 'Site URL (sc-domain: or https://). Defaults to configured site URL.',
							),
							'start_date'        => array(
								'type'        => 'string',
								'description' => 'Start date in YYYY-MM-DD format (defaults to 28 days ago).',
							),
							'end_date'          => array(
								'type'        => 'string',
								'description' => 'End date in YYYY-MM-DD format (defaults to 3 days ago for final data).',
							),
							'limit'             => array(
								'type'        => 'integer',
								'description' => 'Row limit (default: 25, or the number of days up to 1000 for date_stats; max: 25000).',
							),
							'url_filter'        => array(
								'type'        => 'string',
								'description' => 'Filter results to URLs containing this string.',
							),
							'query_filter'      => array(
								'type'        => 'string',
								'description' => 'Filter results to queries containing this string.',
							),
							'search_type'       => array(
								'type'        => 'string',
								'enum'        => self::SEARCH_TYPES,
								'description' => 'Search result type: web, image, video, news, discover, or googleNews. Defaults to web.',
							),
							'country'           => array(
								'type'        => 'string',
								'pattern'     => '^[A-Za-z]{3}$',
								'description' => 'Filter by ISO 3166-1 alpha-3 country code, such as USA or GBR.',
							),
							'device'            => array(
								'type'        => 'string',
								'enum'        => self::DEVICES,
								'description' => 'Filter by device: DESKTOP, MOBILE, or TABLET.',
							),
							'search_appearance' => array(
								'type'        => 'string',
								'pattern'     => '^[A-Za-z][A-Za-z0-9_]*$',
								'description' => 'Filter by a Search Console search appearance value, such as AMP_BLUE_LINK.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'       => array( 'type' => 'boolean' ),
							'action'        => array( 'type' => 'string' ),
							'results_count' => array( 'type' => 'integer' ),
							'results'       => array( 'type' => 'array' ),
							'metadata'      => array( 'type' => 'object' ),
							'pagination'    => array( 'type' => 'object' ),
							'error'         => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'fetchStats' ),
					'permission_callback' => fn() => PermissionHelper::can_manage(),
					'meta'                => array( 'show_in_rest' => false ),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Fetch stats from Google Search Console API.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error Ability response.
	 */
	public static function fetchStats( array $input ): array|\WP_Error {
		$action = sanitize_text_field( $input['action'] ?? '' );

		$valid_actions = array_merge(
			array_keys( self::ACTION_DIMENSIONS ),
			array( 'inspect_url', 'list_sitemaps', 'get_sitemap', 'submit_sitemap' )
		);
		if ( empty( $action ) || ! in_array( $action, $valid_actions, true ) ) {
			return new \WP_Error( 'gsc_invalid_action', 'Invalid action. Must be one of: ' . implode( ', ', $valid_actions ), array( 'status' => 400 ) );
		}

		$access_token = ( new GoogleServiceAccountAuth( self::CONFIG_OPTION ) )->get_access_token( self::SCOPE );

		if ( is_wp_error( $access_token ) ) {
			return new \WP_Error( 'gsc_authentication_failed', 'Failed to authenticate: ' . $access_token->get_error_message(), array( 'status' => 401 ) );
		}

		$config   = self::get_config();
		$site_url = self::resolve_site_url( $input, $config );

		if ( is_wp_error( $site_url ) ) {
			return new \WP_Error( $site_url->get_error_code(), $site_url->get_error_message(), array( 'status' => 400 ) );
		}

		// Auto-scope analytics queries to the current subsite when running on a
		// genuine subdomain of the configured sc-domain: property and the caller
		// supplied neither an explicit site_url nor an explicit url_filter.
		if ( empty( $input['site_url'] ) && empty( $input['url_filter'] ) ) {
			$auto_prefix = self::computeSubsiteUrlPrefix( $site_url, home_url() );
			if ( '' !== $auto_prefix ) {
				$input['url_filter'] = $auto_prefix;
			}
		}

		// Route to specialized handlers for non-analytics actions.
		if ( 'inspect_url' === $action ) {
			return self::inspectUrl( $input, $access_token, $site_url );
		}
		if ( 'list_sitemaps' === $action ) {
			return self::listSitemaps( $access_token, $site_url );
		}
		if ( 'get_sitemap' === $action ) {
			return self::getSitemap( $input, $access_token, $site_url );
		}
		if ( 'submit_sitemap' === $action ) {
			return self::submitSitemap( $input, $access_token, $site_url );
		}

		$start_date = ! empty( $input['start_date'] ) ? sanitize_text_field( $input['start_date'] ) : gmdate( 'Y-m-d', strtotime( '-28 days' ) );
		$end_date   = ! empty( $input['end_date'] ) ? sanitize_text_field( $input['end_date'] ) : gmdate( 'Y-m-d', strtotime( '-3 days' ) );

		$dimensions = self::ACTION_DIMENSIONS[ $action ];
		$is_daily   = array( 'date' ) === $dimensions;
		$days       = $is_daily ? DailyReportWindow::countDays( $start_date, $end_date ) : null;
		$cap        = DailyReportWindow::DEFAULT_MAX_ROWS;
		$default    = $is_daily ? min( $days ?? $cap, $cap ) : self::DEFAULT_LIMIT;
		$limit      = ! empty( $input['limit'] ) ? max( 1, min( (int) $input['limit'], self::MAX_LIMIT ) ) : $default;

		// GSC doesn't provide a total row count and omits dates without data.
		// Fetch one extra row when possible to detect truncation without counting missing dates.
		$can_truncate = $is_daily && ( null === $days || $limit < $days );
		$fetch_limit  = $can_truncate ? min( $limit + 1, self::MAX_LIMIT ) : $limit;

		if ( empty( $site_url ) ) {
			return new \WP_Error( 'gsc_site_url_required', 'No site URL configured or provided.', array( 'status' => 400 ) );
		}

		$request_body = self::buildSearchAnalyticsRequest( $input, $start_date, $end_date, $dimensions, $fetch_limit );

		if ( is_wp_error( $request_body ) ) {
			return new \WP_Error( $request_body->get_error_code(), $request_body->get_error_message(), array( 'status' => 400 ) );
		}

		$encoded_site_url = rawurlencode( $site_url );
		$api_url          = "https://www.googleapis.com/webmasters/v3/sites/{$encoded_site_url}/searchAnalytics/query";

		$result = HttpClient::post(
			$api_url,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $request_body ),
				'context' => 'Google Search Console Ability',
			)
		);

		if ( ! $result['success'] ) {
			$upstream_status = (int) ( $result['status_code'] ?? 0 );
			$status          = match ( $upstream_status ) {
				401, 403, 404 => $upstream_status,
				429, 503 => 503,
				default => 502,
			};
			return new \WP_Error( 'gsc_report_request_failed', self::describe_request_error( $result['error'] ?? 'Unknown error', $site_url ), array( 'status' => $status ) );
		}

		$data = json_decode( $result['data'], true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			return new \WP_Error( 'gsc_report_response_invalid', 'Failed to parse Google Search Console API response.', array( 'status' => 502 ) );
		}

		if ( ! empty( $data['error'] ) ) {
			$error_message = $data['error']['message'] ?? 'Unknown API error';
			return new \WP_Error( 'gsc_report_api_error', 'GSC API error: ' . $error_message, array( 'status' => 502 ) );
		}

		$rows = $data['rows'] ?? array();
		if ( $is_daily ) {
			usort( $rows, static fn( array $left, array $right ) => strcmp( $left['keys'][0], $right['keys'][0] ) );
		}

		// At the API maximum, a full response may be truncated; no lookahead fits.
		$truncated = $can_truncate && count( $rows ) >= $fetch_limit;
		if ( $can_truncate ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		$response = array(
			'success'       => true,
			'action'        => $action,
			'results_count' => count( $rows ),
			'results'       => $rows,
			'metadata'      => array(
				'dimensions'  => $dimensions,
				'search_type' => $request_body['type'],
				'filters'     => $request_body['dimensionFilterGroups'][0]['filters'] ?? array(),
			),
		);

		if ( $is_daily ) {
			$response['pagination'] = array(
				'limit'         => $limit,
				'returned_rows' => count( $rows ),
				'truncated'     => $truncated,
			);
		}

		return $response;
	}

	/**
	 * Build and validate a bounded Search Analytics request body.
	 *
	 * Audience inputs are filters only; they never alter the dimensions returned
	 * by the named report action.
	 *
	 * @param array    $input      Ability input.
	 * @param string   $start_date Start date.
	 * @param string   $end_date   End date.
	 * @param string[] $dimensions Report dimensions.
	 * @param int      $limit      Row limit.
	 * @return array|\WP_Error
	 */
	private static function buildSearchAnalyticsRequest( array $input, string $start_date, string $end_date, array $dimensions, int $limit ) {
		$search_type = ! empty( $input['search_type'] ) ? sanitize_text_field( $input['search_type'] ) : 'web';
		if ( ! in_array( $search_type, self::SEARCH_TYPES, true ) ) {
			return new \WP_Error( 'invalid_gsc_search_type', 'Invalid search_type. Must be one of: ' . implode( ', ', self::SEARCH_TYPES ) );
		}

		$request_body = array(
			'startDate'  => $start_date,
			'endDate'    => $end_date,
			'dimensions' => $dimensions,
			'rowLimit'   => $limit,
			'dataState'  => 'final',
			'type'       => $search_type,
		);
		$filters      = array();

		if ( ! empty( $input['url_filter'] ) ) {
			$filters[] = array(
				'dimension'  => 'page',
				'operator'   => 'contains',
				'expression' => sanitize_text_field( $input['url_filter'] ),
			);
		}

		if ( ! empty( $input['query_filter'] ) ) {
			$filters[] = array(
				'dimension'  => 'query',
				'operator'   => 'contains',
				'expression' => sanitize_text_field( $input['query_filter'] ),
			);
		}

		if ( ! empty( $input['country'] ) ) {
			$country = strtolower( sanitize_text_field( $input['country'] ) );
			if ( 1 !== preg_match( '/^[a-z]{3}$/', $country ) ) {
				return new \WP_Error( 'invalid_gsc_country', 'Invalid country. Use an ISO 3166-1 alpha-3 country code such as USA or GBR.' );
			}
			$filters[] = array(
				'dimension'  => 'country',
				'operator'   => 'equals',
				'expression' => $country,
			);
		}

		if ( ! empty( $input['device'] ) ) {
			$device = strtoupper( sanitize_text_field( $input['device'] ) );
			if ( ! in_array( $device, self::DEVICES, true ) ) {
				return new \WP_Error( 'invalid_gsc_device', 'Invalid device. Must be one of: ' . implode( ', ', self::DEVICES ) );
			}
			$filters[] = array(
				'dimension'  => 'device',
				'operator'   => 'equals',
				'expression' => $device,
			);
		}

		if ( ! empty( $input['search_appearance'] ) ) {
			$search_appearance = strtoupper( sanitize_text_field( $input['search_appearance'] ) );
			if ( 1 !== preg_match( '/^[A-Z][A-Z0-9_]*$/', $search_appearance ) ) {
				return new \WP_Error( 'invalid_gsc_search_appearance', 'Invalid search_appearance. Use a Search Console appearance value such as AMP_BLUE_LINK.' );
			}
			$filters[] = array(
				'dimension'  => 'searchAppearance',
				'operator'   => 'equals',
				'expression' => $search_appearance,
			);
		}

		if ( ! empty( $filters ) ) {
			$request_body['dimensionFilterGroups'] = array(
				array(
					'groupType' => 'and',
					'filters'   => $filters,
				),
			);
		}

		return $request_body;
	}

	/**
	 * Resolve the GSC property to query, constraining any model-supplied site_url
	 * to the configured property.
	 *
	 * The service account is verified on exactly one GSC property (the configured
	 * `site_url`). Forwarding an arbitrary model-supplied property to Google produces
	 * an opaque HTTP 403 that reads like an auth outage. To prevent that, a supplied
	 * site_url is only honoured when it matches the configured property; anything else
	 * is rejected up front with an actionable error, before any Google request.
	 *
	 * Behaviour preserved: with no site_url in the input, the configured property is
	 * used (the CLI default path that works today).
	 *
	 * @param array $input  Ability input.
	 * @param array $config GSC configuration.
	 * @return string|\WP_Error Resolved property URL, or WP_Error when the supplied
	 *                          property is not the configured/verified one.
	 */
	private static function resolve_site_url( array $input, array $config ) {
		$configured = isset( $config['site_url'] ) ? (string) $config['site_url'] : '';
		$supplied   = ! empty( $input['site_url'] ) ? sanitize_text_field( $input['site_url'] ) : '';

		if ( '' === $supplied ) {
			return $configured;
		}

		if ( '' === $configured ) {
			// Nothing to validate against — honour the supplied value as before.
			return $supplied;
		}

		if ( self::normalize_property( $supplied ) === self::normalize_property( $configured ) ) {
			return $configured;
		}

		return new \WP_Error(
			'gsc_property_not_verified',
			sprintf(
				'Requested GSC property "%1$s" is not verified for the configured service account. This install is scoped to "%2$s". Omit site_url to query the configured property, or verify "%1$s" for the service account in Google Search Console.',
				$supplied,
				$configured
			)
		);
	}

	/**
	 * Normalize a GSC property URL for comparison.
	 *
	 * Treats `https://example.com/`, `https://example.com`, and `sc-domain:example.com`
	 * as equivalent host-level references so a model-supplied URL-prefix property can
	 * match a configured domain property (and vice versa).
	 *
	 * @param string $property Property string.
	 * @return string Normalized host key.
	 */
	private static function normalize_property( string $property ): string {
		$property = strtolower( trim( $property ) );

		if ( 0 === strpos( $property, 'sc-domain:' ) ) {
			$host = substr( $property, strlen( 'sc-domain:' ) );
		} else {
			$parsed = wp_parse_url( $property );
			$host   = $parsed['host'] ?? $property;
			$path   = isset( $parsed['path'] ) ? trim( $parsed['path'], '/' ) : '';
			if ( '' !== $path ) {
				// URL-prefix property with a path is distinct from a domain property.
				return $host . '/' . $path;
			}
		}

		return ltrim( rtrim( $host, '/' ), '/' );
	}

	/**
	 * Turn a raw HttpClient error string into an actionable message.
	 *
	 * A Google 403 on the searchAnalytics endpoint means the service account is not
	 * verified for the requested property — not that Data Machine's credential or the
	 * WP capability gate failed. Surfacing that distinction stops operators from
	 * misreading a property-scope problem as an auth outage.
	 *
	 * @param string $error    Raw error from HttpClient.
	 * @param string $site_url Property the request targeted.
	 * @return string Actionable error message.
	 */
	private static function describe_request_error( string $error, string $site_url ): string {
		if ( false !== strpos( $error, 'HTTP 403' ) ) {
			return sprintf(
				'Google Search Console returned HTTP 403 for property "%s": the configured service account is not verified for this property. This is a property-authorization issue, not a Data Machine credential or WordPress permission failure. Verify the property for the service account in Google Search Console, or target a verified property. (Raw: %s)',
				$site_url,
				$error
			);
		}

		return 'Failed to connect to Google Search Console API: ' . $error;
	}

	/**
	 * Inspect a URL via the URL Inspection API.
	 *
	 * @param array  $input        Ability input containing 'url'.
	 * @param string $access_token OAuth2 access token.
	 * @param string $site_url     GSC property URL.
	 * @return array|\WP_Error
	 */
	private static function inspectUrl( array $input, string $access_token, string $site_url ): array|\WP_Error {
		$url = sanitize_text_field( $input['url'] ?? '' );
		if ( empty( $url ) ) {
			return new \WP_Error( 'gsc_inspection_url_required', 'URL is required for inspect_url action.', array( 'status' => 400 ) );
		}

		$api_url = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

		$result = HttpClient::post(
			$api_url,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array(
					'inspectionUrl' => $url,
					'siteUrl'       => $site_url,
					'languageCode'  => 'en-US',
				) ),
				'context' => 'Google Search Console URL Inspection',
			)
		);

		if ( ! $result['success'] ) {
			return new \WP_Error( 'gsc_inspection_request_failed', 'URL Inspection API failed: ' . ( $result['error'] ?? 'Unknown error' ), array( 'status' => 502 ) );
		}

		$data = json_decode( $result['data'], true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			return new \WP_Error( 'gsc_inspection_response_invalid', 'Failed to parse URL Inspection response.', array( 'status' => 502 ) );
		}

		if ( ! empty( $data['error'] ) ) {
			return new \WP_Error( 'gsc_inspection_api_error', 'GSC API error: ' . ( $data['error']['message'] ?? 'Unknown' ), array( 'status' => 502 ) );
		}

		$inspection   = $data['inspectionResult'] ?? array();
		$index_status = $inspection['indexStatusResult'] ?? array();
		$mobile       = $inspection['mobileUsabilityResult'] ?? array();
		$rich_results = $inspection['richResultsResult'] ?? array();

		return array(
			'success'          => true,
			'action'           => 'inspect_url',
			'url'              => $url,
			'index_status'     => array(
				'verdict'          => $index_status['verdict'] ?? 'UNKNOWN',
				'coverage_state'   => $index_status['coverageState'] ?? '',
				'indexing_state'   => $index_status['indexingState'] ?? '',
				'last_crawl_time'  => $index_status['lastCrawlTime'] ?? '',
				'page_fetch_state' => $index_status['pageFetchState'] ?? '',
				'google_canonical' => $index_status['googleCanonical'] ?? '',
				'user_canonical'   => $index_status['userCanonical'] ?? '',
				'crawled_as'       => $index_status['crawledAs'] ?? '',
				'robots_txt_state' => $index_status['robotsTxtState'] ?? '',
				'referring_urls'   => $index_status['referringUrls'] ?? array(),
				'sitemap'          => $index_status['sitemap'] ?? array(),
			),
			'mobile_usability' => array(
				'verdict' => $mobile['verdict'] ?? 'UNKNOWN',
				'issues'  => $mobile['issues'] ?? array(),
			),
			'rich_results'     => array(
				'verdict'        => $rich_results['verdict'] ?? 'UNKNOWN',
				'detected_items' => $rich_results['detectedItems'] ?? array(),
			),
		);
	}

	/**
	 * List all sitemaps for the configured site.
	 *
	 * @param string $access_token OAuth2 access token.
	 * @param string $site_url     GSC property URL.
	 * @return array|\WP_Error
	 */
	private static function listSitemaps( string $access_token, string $site_url ): array|\WP_Error {
		$encoded = rawurlencode( $site_url );
		$api_url = "https://www.googleapis.com/webmasters/v3/sites/{$encoded}/sitemaps";

		$result = HttpClient::get(
			$api_url,
			array(
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $access_token ),
				'context' => 'Google Search Console Sitemaps List',
			)
		);

		if ( ! $result['success'] ) {
			return new \WP_Error( 'gsc_sitemaps_request_failed', 'Sitemaps API failed: ' . ( $result['error'] ?? 'Unknown error' ), array( 'status' => 502 ) );
		}

		$data = json_decode( $result['data'], true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			return new \WP_Error( 'gsc_sitemaps_response_invalid', 'Failed to parse Sitemaps response.', array( 'status' => 502 ) );
		}

		if ( ! empty( $data['error'] ) ) {
			return new \WP_Error( 'gsc_sitemaps_api_error', 'GSC API error: ' . ( $data['error']['message'] ?? 'Unknown' ), array( 'status' => 502 ) );
		}

		$sitemaps = array();
		foreach ( ( $data['sitemap'] ?? array() ) as $sm ) {
			$sitemaps[] = array(
				'path'            => $sm['path'] ?? '',
				'last_submitted'  => $sm['lastSubmitted'] ?? '',
				'last_downloaded' => $sm['lastDownloaded'] ?? '',
				'is_pending'      => $sm['isPending'] ?? false,
				'warnings'        => $sm['warnings'] ?? 0,
				'errors'          => $sm['errors'] ?? 0,
				'contents'        => $sm['contents'] ?? array(),
			);
		}

		return array(
			'success'        => true,
			'action'         => 'list_sitemaps',
			'sitemaps_count' => count( $sitemaps ),
			'sitemaps'       => $sitemaps,
		);
	}

	/**
	 * Get details for a specific sitemap.
	 *
	 * @param array  $input        Ability input containing 'sitemap_url'.
	 * @param string $access_token OAuth2 access token.
	 * @param string $site_url     GSC property URL.
	 * @return array|\WP_Error
	 */
	private static function getSitemap( array $input, string $access_token, string $site_url ): array|\WP_Error {
		$sitemap_url = sanitize_text_field( $input['sitemap_url'] ?? '' );
		if ( empty( $sitemap_url ) ) {
			return new \WP_Error( 'gsc_sitemap_url_required', 'sitemap_url is required for get_sitemap action.', array( 'status' => 400 ) );
		}

		$encoded_site    = rawurlencode( $site_url );
		$encoded_sitemap = rawurlencode( $sitemap_url );
		$api_url         = "https://www.googleapis.com/webmasters/v3/sites/{$encoded_site}/sitemaps/{$encoded_sitemap}";

		$result = HttpClient::get(
			$api_url,
			array(
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $access_token ),
				'context' => 'Google Search Console Sitemap Detail',
			)
		);

		if ( ! $result['success'] ) {
			return new \WP_Error( 'gsc_sitemap_request_failed', 'Sitemap API failed: ' . ( $result['error'] ?? 'Unknown error' ), array( 'status' => 502 ) );
		}

		$data = json_decode( $result['data'], true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			return new \WP_Error( 'gsc_sitemap_response_invalid', 'Failed to parse Sitemap response.', array( 'status' => 502 ) );
		}

		if ( ! empty( $data['error'] ) ) {
			return new \WP_Error( 'gsc_sitemap_api_error', 'GSC API error: ' . ( $data['error']['message'] ?? 'Unknown' ), array( 'status' => 502 ) );
		}

		return array(
			'success'         => true,
			'action'          => 'get_sitemap',
			'path'            => $data['path'] ?? '',
			'last_submitted'  => $data['lastSubmitted'] ?? '',
			'last_downloaded' => $data['lastDownloaded'] ?? '',
			'is_pending'      => $data['isPending'] ?? false,
			'warnings'        => $data['warnings'] ?? 0,
			'errors'          => $data['errors'] ?? 0,
			'contents'        => $data['contents'] ?? array(),
		);
	}

	/**
	 * Submit a sitemap to Google Search Console.
	 *
	 * @param array  $input        Ability input containing 'sitemap_url'.
	 * @param string $access_token OAuth2 access token.
	 * @param string $site_url     GSC property URL.
	 * @return array|\WP_Error
	 */
	private static function submitSitemap( array $input, string $access_token, string $site_url ): array|\WP_Error {
		$sitemap_url = sanitize_text_field( $input['sitemap_url'] ?? '' );
		if ( empty( $sitemap_url ) ) {
			return new \WP_Error( 'gsc_sitemap_url_required', 'sitemap_url is required for submit_sitemap action.', array( 'status' => 400 ) );
		}

		$encoded_site    = rawurlencode( $site_url );
		$encoded_sitemap = rawurlencode( $sitemap_url );
		$api_url         = "https://www.googleapis.com/webmasters/v3/sites/{$encoded_site}/sitemaps/{$encoded_sitemap}";

		// Submit uses PUT with empty body.
		$response = wp_remote_request(
			$api_url,
			array(
				'method'  => 'PUT',
				'timeout' => 30,
				'headers' => array(
					'Authorization'  => 'Bearer ' . $access_token,
					'Content-Type'   => 'application/json',
					'Content-Length' => '0',
				),
				'body'    => '',
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'gsc_sitemap_submit_request_failed', 'Sitemap submit failed: ' . $response->get_error_message(), array( 'status' => 502 ) );
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			return new \WP_Error( 'gsc_sitemap_submit_api_error', 'Sitemap submit returned HTTP ' . $code . ': ' . ( $body['error']['message'] ?? '' ), array( 'status' => 502 ) );
		}

		return array(
			'success'     => true,
			'action'      => 'submit_sitemap',
			'sitemap_url' => $sitemap_url,
			'message'     => 'Sitemap submitted successfully.',
		);
	}



	/**
	 * Check if Google Search Console is configured.
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		$config = self::get_config();
		return ! empty( $config['service_account_json'] );
	}

	/**
	 * Compute an auto url_filter prefix that scopes GSC analytics to the current
	 * subsite when it is a genuine subdomain of the configured domain property.
	 *
	 * Returns the current blog's URL prefix (e.g. https://studio.extrachill.com/)
	 * only when ALL of the following hold:
	 *  - the configured property is a domain property (sc-domain:...);
	 *  - the current blog's home host is a genuine subdomain of the
	 *    domain-property host (host !== domain host, but ends with .domain host).
	 *
	 * The main site (blog whose host equals the domain-property host, with or
	 * without a leading www) and any non-subdomain context return '' so the
	 * whole-domain rollup is preserved. A URL-prefix property (https://...) also
	 * returns '' — it already scopes itself and needs no page filter.
	 *
	 * Pure function (no WP state) so it is unit-testable; callers pass home_url().
	 *
	 * @param string $site_url The resolved GSC property URL (sc-domain: or https://).
	 * @param string $home_url The current blog's home URL (from home_url()).
	 * @return string URL prefix to filter on, or '' to leave the query unscoped.
	 */
	public static function computeSubsiteUrlPrefix( string $site_url, string $home_url ): string {
		// Only domain properties (sc-domain:) support page-level subsite scoping.
		if ( 0 !== strpos( $site_url, 'sc-domain:' ) ) {
			return '';
		}

		$domain_host = strtolower( trim( substr( $site_url, strlen( 'sc-domain:' ) ) ) );
		if ( '' === $domain_host ) {
			return '';
		}

		$home_host = strtolower( (string) wp_parse_url( $home_url, PHP_URL_HOST ) );
		if ( '' === $home_host ) {
			return '';
		}

		// Main site / property root: host matches the domain property exactly
		// (with or without a leading www). Preserve the rollup — no filter.
		if ( $home_host === $domain_host || 'www.' . $domain_host === $home_host ) {
			return '';
		}

		// Genuine subdomain: host ends with ".{$domain_host}".
		if ( substr( $home_host, -strlen( '.' . $domain_host ) ) !== '.' . $domain_host ) {
			return '';
		}

		// Scope to this subsite's URL prefix. trailingslashit keeps the filter
		// tight to this host's pages under a GSC "page contains" match.
		return trailingslashit( $home_url );
	}

	/**
	 * Get stored configuration.
	 *
	 * @return array
	 */
	public static function get_config(): array {
		return get_site_option( self::CONFIG_OPTION, array() );
	}
}
