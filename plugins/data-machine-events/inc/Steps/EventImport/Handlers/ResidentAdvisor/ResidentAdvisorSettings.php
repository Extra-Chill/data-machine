<?php
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Settings callback contract.
/**
 * Resident Advisor Event Import Handler Settings
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\ResidentAdvisor
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\ResidentAdvisor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ResidentAdvisorSettings {

	/**
	 * Settings fields for the Resident Advisor handler.
	 *
	 * @param array $current_config Current configuration values.
	 * @return array
	 */
	public static function get_fields( array $current_config = array() ): array {
		return array(
			'area'             => array(
				'type'        => 'text',
				'label'       => __( 'RA Area', 'data-machine-events' ),
				'description' => __( 'Resident Advisor area ID (e.g. 13 = London, 8 = New York City) or area name. Names are resolved once through RA\'s area search and cached.', 'data-machine-events' ),
				'placeholder' => '13',
				'required'    => true,
			),
			'country'          => array(
				'type'        => 'text',
				'label'       => __( 'Country Code', 'data-machine-events' ),
				'description' => __( 'Optional RA country code (UK, US, DE, ...) used to disambiguate area names.', 'data-machine-events' ),
				'placeholder' => 'UK',
				'required'    => false,
			),
			'max_items'        => array(
				'type'        => 'number',
				'label'       => __( 'Max Events Per Run', 'data-machine-events' ),
				'description' => __( 'Maximum new events sent downstream per run, nearest dates first. 0 = unlimited.', 'data-machine-events' ),
				'default'     => ResidentAdvisor::DEFAULT_MAX_ITEMS,
				'min'         => 0,
				'required'    => false,
			),
			'horizon_days'     => array(
				'type'        => 'number',
				'label'       => __( 'Horizon (days)', 'data-machine-events' ),
				'description' => __( 'Listing window from today, in days.', 'data-machine-events' ),
				'default'     => ResidentAdvisor::DEFAULT_HORIZON_DAYS,
				'min'         => 1,
				'required'    => false,
			),
			'search'           => array(
				'type'        => 'text',
				'label'       => __( 'Include Keywords', 'data-machine-events' ),
				'description' => __( 'Only import events containing any of these keywords (comma-separated).', 'data-machine-events' ),
				'required'    => false,
			),
			'exclude_keywords' => array(
				'type'        => 'text',
				'label'       => __( 'Exclude Keywords', 'data-machine-events' ),
				'description' => __( 'Skip events containing any of these keywords (comma-separated).', 'data-machine-events' ),
				'required'    => false,
			),
		);
	}

	/**
	 * Sanitize handler settings.
	 *
	 * @param array $raw_settings Raw settings.
	 * @return array
	 */
	public static function sanitize( array $raw_settings ): array {
		$horizon = absint( $raw_settings['horizon_days'] ?? ResidentAdvisor::DEFAULT_HORIZON_DAYS );

		return array(
			'area'             => sanitize_text_field( $raw_settings['area'] ?? '' ),
			'country'          => strtoupper( sanitize_text_field( $raw_settings['country'] ?? '' ) ),
			'max_items'        => absint( $raw_settings['max_items'] ?? ResidentAdvisor::DEFAULT_MAX_ITEMS ),
			'horizon_days'     => $horizon > 0 ? $horizon : ResidentAdvisor::DEFAULT_HORIZON_DAYS,
			'search'           => sanitize_text_field( $raw_settings['search'] ?? '' ),
			'exclude_keywords' => sanitize_text_field( $raw_settings['exclude_keywords'] ?? '' ),
		);
	}

	/**
	 * RA's public GraphQL listings need no credentials.
	 *
	 * @param array $current_config Current configuration values.
	 * @return bool
	 */
	public static function requires_authentication( array $current_config = array() ): bool {
		return false;
	}

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function get_defaults(): array {
		return array(
			'area'             => '',
			'country'          => '',
			'max_items'        => ResidentAdvisor::DEFAULT_MAX_ITEMS,
			'horizon_days'     => ResidentAdvisor::DEFAULT_HORIZON_DAYS,
			'search'           => '',
			'exclude_keywords' => '',
		);
	}
}
