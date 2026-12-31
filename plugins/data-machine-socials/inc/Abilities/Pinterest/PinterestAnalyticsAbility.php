<?php
/**
 * Pinterest Analytics Ability
 *
 * Abilities API primitive for fetching Pinterest analytics metrics.
 * Supports user account analytics, pin analytics, and top pins.
 *
 * @package    DataMachineSocials
 * @subpackage Abilities\Pinterest
 * @since      0.3.0
 */

namespace DataMachineSocials\Abilities\Pinterest;

use DataMachine\Core\HttpClient;
use DataMachineSocials\Handlers\Pinterest\PinterestAuth;
use DataMachineSocials\Abilities\AbstractSocialAbility;
use DataMachineSocials\PublishAuthorization;

defined( 'ABSPATH' ) || exit;

class PinterestAnalyticsAbility extends AbstractSocialAbility {

	const API_URL = 'https://api.pinterest.com/v5';

	/**
	 * Metric types the account and top pins endpoints accept.
	 */
	const ACCOUNT_METRICS = array(
		'ENGAGEMENT',
		'ENGAGEMENT_RATE',
		'IMPRESSION',
		'OUTBOUND_CLICK',
		'OUTBOUND_CLICK_RATE',
		'PIN_CLICK',
		'PIN_CLICK_RATE',
		'SAVE',
		'SAVE_RATE',
	);

	/**
	 * Metric types the single pin endpoint returns when asked.
	 *
	 * Pinterest answers 200 for anything else and ignores the request, so
	 * unsupported names have to be caught here.
	 */
	const PIN_METRICS = array(
		'IMPRESSION',
		'OUTBOUND_CLICK',
		'PIN_CLICK',
		'SAVE',
		'SAVE_RATE',
	);

	/**
	 * Metrics fetched when the caller does not choose any.
	 */
	const DEFAULT_METRICS = array( 'IMPRESSION', 'SAVE', 'PIN_CLICK', 'OUTBOUND_CLICK' );

	/**
	 * Metrics the top pins endpoint can sort by.
	 */
	const TOP_PINS_SORTS = array( 'ENGAGEMENT', 'IMPRESSION', 'OUTBOUND_CLICK', 'PIN_CLICK', 'SAVE' );

	/**
	 * Most pins the top pins endpoint returns.
	 */
	const TOP_PINS_MAX = 50;

	public function __construct() {
		$this->registerAbility( $this->registerCallback(), true );
	}

	private function registerCallback(): callable {
		return function () {
			wp_register_ability(
				'datamachine/pinterest-analytics',
				array(
					'label'               => __( 'Pinterest Analytics', 'data-machine-socials' ),
					'description'         => __( 'Get analytics metrics for user account, pins, or boards. Includes impressions, saves, clicks, and engagement data.', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'action'     => array(
								'type'        => 'string',
								'enum'        => array( 'user', 'pin', 'top_pins' ),
								'default'     => 'user',
								'description' => __( 'Analytics type: user (account-wide), pin (single pin), top_pins (best pins by sort_by)', 'data-machine-socials' ),
							),
							'pin_id'     => array(
								'type'        => 'string',
								'description' => __( 'Pinterest pin ID (required for pin action)', 'data-machine-socials' ),
							),
							'sort_by'    => array(
								'type'        => 'string',
								'enum'        => self::TOP_PINS_SORTS,
								'default'     => 'OUTBOUND_CLICK',
								'description' => __( 'Metric that ranks the pins (top_pins action)', 'data-machine-socials' ),
							),
							'limit'      => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => self::TOP_PINS_MAX,
								'default'     => 10,
								'description' => __( 'Number of pins to return (top_pins action)', 'data-machine-socials' ),
							),
							'start_date' => array(
								'type'        => 'string',
								'description' => __( 'Start date in YYYY-MM-DD format (default: 30 days ago)', 'data-machine-socials' ),
							),
							'end_date'   => array(
								'type'        => 'string',
								'description' => __( 'End date in YYYY-MM-DD format (default: today)', 'data-machine-socials' ),
							),
							'metrics'    => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'string' ),
								'description' => __( 'Metric types to fetch (default: IMPRESSION, SAVE, PIN_CLICK, OUTBOUND_CLICK). PIN_CLICK mostly counts closeups; OUTBOUND_CLICK counts visits to the linked page. SAVE_RATE works everywhere; ENGAGEMENT, ENGAGEMENT_RATE, OUTBOUND_CLICK_RATE and PIN_CLICK_RATE work for user and top_pins only.', 'data-machine-socials' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'data'    => array( 'type' => 'object' ),
							'summary' => array( 'type' => 'object' ),
							'error'   => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};
	}

	public function checkPermission(): bool {
		return PublishAuthorization::can_edit();
	}

	public function execute( array $input ): array|\WP_Error {
		$action = $input['action'] ?? 'user';

		if ( ! in_array( $action, array( 'user', 'pin', 'top_pins' ), true ) ) {
			return new \WP_Error( 'invalid_param', "Unknown action: {$action}. Use user, pin, or top_pins.", array( 'status' => 400 ) );
		}

		if ( 'pin' === $action && empty( $input['pin_id'] ) ) {
			return new \WP_Error( 'missing_param', 'pin_id is required for the pin action', array( 'status' => 400 ) );
		}

		$metrics = $this->resolveMetrics( $input['metrics'] ?? array(), 'pin' === $action ? self::PIN_METRICS : self::ACCOUNT_METRICS );
		if ( is_wp_error( $metrics ) ) {
			return $metrics;
		}

		$credentials = $this->resolveCredentials( 'pinterest', 'Pinterest', false, PinterestAuth::class );
		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		$token = $credentials['token'];

		// Parse date range
		$start_date = $input['start_date'] ?? gmdate( 'Y-m-d', strtotime( '-30 days' ) );
		$end_date   = $input['end_date'] ?? gmdate( 'Y-m-d' );

		// Validate date format
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) ) {
			return new \WP_Error( 'missing_param', 'Invalid date format. Use YYYY-MM-DD.', array( 'status' => 400 ) );
		}

		$params = array(
			'start_date'   => $start_date,
			'end_date'     => $end_date,
			'metric_types' => implode( ',', $metrics ),
		);

		if ( 'pin' === $action ) {
			return $this->getPinAnalytics( $token, $input['pin_id'], $params );
		}

		if ( 'top_pins' === $action ) {
			return $this->getTopPins( $token, $input['sort_by'] ?? 'OUTBOUND_CLICK', (int) ( $input['limit'] ?? 10 ), $params );
		}

		return $this->getUserAnalytics( $token, $params );
	}

	/**
	 * Normalize requested metrics, rejecting any the endpoint does not support.
	 *
	 * @param array $requested Metric names from the caller. Empty uses the defaults.
	 * @param array $supported Metric names the endpoint supports.
	 * @return array|\WP_Error Metric names, or an error naming the unsupported ones.
	 */
	private function resolveMetrics( array $requested, array $supported ): array|\WP_Error {
		if ( empty( $requested ) ) {
			return self::DEFAULT_METRICS;
		}

		$metrics     = array_values( array_unique( array_map( 'strtoupper', array_map( 'strval', $requested ) ) ) );
		$unsupported = array_diff( $metrics, $supported );

		if ( ! empty( $unsupported ) ) {
			return new \WP_Error(
				'invalid_param',
				sprintf( 'Unsupported metrics: %s. Use %s.', implode( ', ', $unsupported ), implode( ', ', $supported ) ),
				array( 'status' => 400 )
			);
		}

		return $metrics;
	}

	/**
	 * Get user account analytics.
	 *
	 * @param string $token  Bearer token.
	 * @param array  $params Date range and metric query parameters.
	 * @return array|\WP_Error
	 */
	private function getUserAnalytics( string $token, array $params ): array|\WP_Error {
		$params['split_field']          = 'NO_SPLIT';
		$params['from_claimed_content'] = 'BOTH';

		$data = $this->request( $token, '/user_account/analytics', $params );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		return array(
			'success' => true,
			'data'    => $data,
			'summary' => $this->buildSummary( $data['all']['summary_metrics'] ?? array() ),
		);
	}

	/**
	 * Get analytics for a specific pin.
	 *
	 * @param string $token  Bearer token.
	 * @param string $pin_id Pinterest pin ID.
	 * @param array  $params Date range and metric query parameters.
	 * @return array|\WP_Error
	 */
	private function getPinAnalytics( string $token, string $pin_id, array $params ): array|\WP_Error {
		$data = $this->request( $token, '/pins/' . rawurlencode( $pin_id ) . '/analytics', $params );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$summary           = $this->buildSummary( $data['all']['summary_metrics'] ?? array() );
		$summary['pin_id'] = $pin_id;

		return array(
			'success' => true,
			'data'    => $data,
			'summary' => $summary,
		);
	}

	/**
	 * Get the account's best pins, ranked by one metric.
	 *
	 * @param string $token   Bearer token.
	 * @param string $sort_by Metric to rank by.
	 * @param int    $limit   Number of pins to return.
	 * @param array  $params  Date range and metric query parameters.
	 * @return array|\WP_Error
	 */
	private function getTopPins( string $token, string $sort_by, int $limit, array $params ): array|\WP_Error {
		$sort_by = strtoupper( $sort_by );
		if ( ! in_array( $sort_by, self::TOP_PINS_SORTS, true ) ) {
			return new \WP_Error(
				'invalid_param',
				sprintf( 'Unsupported sort_by: %s. Use %s.', $sort_by, implode( ', ', self::TOP_PINS_SORTS ) ),
				array( 'status' => 400 )
			);
		}

		$params['sort_by']     = $sort_by;
		$params['num_of_pins'] = max( 1, min( self::TOP_PINS_MAX, $limit ) );

		$data = $this->request( $token, '/user_account/analytics/top_pins', $params );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$pins = array();
		foreach ( $data['pins'] ?? array() as $pin ) {
			$pins[] = array( 'pin_id' => $pin['pin_id'] ?? '' ) + $this->buildSummary( $pin['metrics'] ?? array() );
		}

		return array(
			'success' => true,
			'data'    => $data,
			'summary' => array(
				'sort_by' => $sort_by,
				'pins'    => $pins,
			),
		);
	}

	/**
	 * Call a Pinterest analytics endpoint.
	 *
	 * @param string $token  Bearer token.
	 * @param string $path   API path.
	 * @param array  $params Query parameters.
	 * @return array|\WP_Error Decoded response body.
	 */
	private function request( string $token, string $path, array $params ): array|\WP_Error {
		$result = HttpClient::get(
			self::API_URL . $path . '?' . http_build_query( $params ),
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
				'context' => 'Pinterest Analytics',
			)
		);

		if ( ! $result['success'] ) {
			return $this->apiError( 'Pinterest API request failed: ' . ( $result['error'] ?? 'unknown' ) );
		}

		$data = json_decode( $result['data'], true );

		if ( ! is_array( $data ) || 200 !== $result['status_code'] || isset( $data['code'] ) ) {
			return $this->apiError( $data['message'] ?? 'Failed to fetch Pinterest analytics' );
		}

		return $data;
	}

	/**
	 * Summarize metric totals, adding rates as percentages of impressions.
	 *
	 * @param array $totals Metric totals keyed by Pinterest metric name.
	 * @return array Totals keyed by lowercase metric name, plus derived rates.
	 */
	private function buildSummary( array $totals ): array {
		$summary = array();

		foreach ( self::ACCOUNT_METRICS as $metric ) {
			// Pinterest reports rates as fractions; the derived ones below are percentages.
			if ( isset( $totals[ $metric ] ) && ! str_ends_with( $metric, '_RATE' ) ) {
				$summary[ strtolower( $metric ) ] = (int) $totals[ $metric ];
			}
		}

		$rates = array(
			'save'           => 'save_rate',
			'pin_click'      => 'click_rate',
			'outbound_click' => 'outbound_click_rate',
		);

		foreach ( $rates as $metric => $rate ) {
			if ( isset( $summary[ $metric ] ) && ! empty( $summary['impression'] ) ) {
				$summary[ $rate ] = round( ( $summary[ $metric ] / $summary['impression'] ) * 100, 4 );
			}
		}

		return $summary;
	}
}
