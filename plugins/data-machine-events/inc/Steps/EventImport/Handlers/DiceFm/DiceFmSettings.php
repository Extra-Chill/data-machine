<?php
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
/**
 * Dice.fm Event Import Handler Settings
 *
 * Defines settings fields and sanitization for Dice.fm event import handler.
 * Part of the modular handler architecture for Data Machine integration.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\DiceFm
 * @since 1.0.0
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\DiceFm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiceFmSettings {

	public function __construct() {
	}

	/**
	 * Get settings fields for Dice.fm event import handler
	 *
	 * @param array $current_config Current configuration values for this handler
	 * @return array Associative array defining the settings fields
	 */
	public static function get_fields( array $current_config = array() ): array {
		$handler_fields = array(
			'city'    => array(
				'type'        => 'text',
				'label'       => __( 'City', 'data-machine-events' ),
				'description' => __( 'City name to search for events (required). This is the primary filter for Dice.fm API.', 'data-machine-events' ),
				'placeholder' => __( 'Charleston', 'data-machine-events' ),
				'required'    => true,
			),
			'country' => array(
				'type'        => 'text',
				'label'       => __( 'Country', 'data-machine-events' ),
				'description' => __( 'Filter results to this country. Dice.fm returns events globally for ambiguous city names (e.g. Manchester UK vs NH). Defaults to "United States".', 'data-machine-events' ),
				'placeholder' => __( 'United States', 'data-machine-events' ),
				'required'    => false,
			),
		);

		$filter_fields = array(
			'search'           => array(
				'type'        => 'text',
				'label'       => __( 'Include Keywords', 'data-machine-events' ),
				'description' => __( 'Only import events containing any of these keywords (comma-separated). Leave empty to import all.', 'data-machine-events' ),
				'placeholder' => __( 'concert, live music, band', 'data-machine-events' ),
				'required'    => false,
			),
			'exclude_keywords' => array(
				'type'        => 'text',
				'label'       => __( 'Exclude Keywords', 'data-machine-events' ),
				'description' => __( 'Skip events containing any of these keywords (comma-separated).', 'data-machine-events' ),
				'placeholder' => __( 'trivia, karaoke, brunch, bingo', 'data-machine-events' ),
				'required'    => false,
			),
			'horizon_days'     => array(
				'type'        => 'number',
				'label'       => __( 'Horizon (days)', 'data-machine-events' ),
				'description' => __( 'Only fetch events starting within this many days. 0 fetches every page Dice.fm offers (up to the page cap).', 'data-machine-events' ),
				'default'     => DiceFm::DEFAULT_HORIZON_DAYS,
				'min'         => 0,
			),
			'max_items'        => array(
				'type'        => 'number',
				'label'       => __( 'Max Items Per Run', 'data-machine-events' ),
				'description' => __( 'Maximum new Dice.fm events selected per run, nearest dates first. Items beyond the bound remain eligible for later runs.', 'data-machine-events' ),
				'default'     => DiceFm::DEFAULT_MAX_ITEMS,
				'min'         => 1,
			),
		);

		return array_merge( $handler_fields, $filter_fields );
	}

	/**
	 * Sanitize Dice.fm handler settings.
	 *
	 * @param array $raw_settings Raw settings input.
	 * @return array Sanitized settings.
	 */
	public static function sanitize( array $raw_settings ): array {
		return array(
			'city'             => sanitize_text_field( $raw_settings['city'] ?? '' ),
			'country'          => sanitize_text_field( $raw_settings['country'] ?? '' ),
			'search'           => sanitize_text_field( $raw_settings['search'] ?? '' ),
			'exclude_keywords' => sanitize_text_field( $raw_settings['exclude_keywords'] ?? '' ),
			'horizon_days'     => absint( $raw_settings['horizon_days'] ?? DiceFm::DEFAULT_HORIZON_DAYS ),
			'max_items'        => max( 1, absint( $raw_settings['max_items'] ?? DiceFm::DEFAULT_MAX_ITEMS ) ),
		);
	}

	/**
	 * Determine if authentication is required.
	 *
	 * @param array $current_config Current configuration values.
	 * @return bool True if authentication is required.
	 */
	public static function requires_authentication( array $current_config = array() ): bool {
		return true;
	}

	/**
	 * Get default values for all settings.
	 *
	 * @return array Default values.
	 */
	public static function get_defaults(): array {
		return array(
			'city'             => '',
			'country'          => 'United States',
			'search'           => '',
			'exclude_keywords' => '',
			'horizon_days'     => DiceFm::DEFAULT_HORIZON_DAYS,
			'max_items'        => DiceFm::DEFAULT_MAX_ITEMS,
		);
	}
}
