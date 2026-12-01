<?php
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Settings callback contract shared by every handler.
/**
 * AXS Event Import Handler Settings.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\Axs
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\Axs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings fields, sanitization and defaults for the AXS handler.
 */
class AxsSettings {

	public function __construct() {
	}

	/**
	 * Settings fields for the AXS handler.
	 *
	 * @param array $current_config Current configuration values.
	 * @return array Field definitions.
	 */
	public static function get_fields( array $current_config = array() ): array {
		return array(
			'venue_ids'         => array(
				'type'        => 'text',
				'label'       => __( 'AXS Venue IDs', 'data-machine-events' ),
				'description' => __( 'Comma-separated AXS venue IDs: the number in an axs.com/venues/<id>/... URL (e.g. 100811 for Bluebird Theater). Each venue is queried separately. Leave empty to search by location instead.', 'data-machine-events' ),
				'placeholder' => '100811, 101385',
				'required'    => false,
			),
			'location'          => array(
				'type'        => 'text',
				'label'       => __( 'Location (lat,lng)', 'data-machine-events' ),
				'description' => __( 'Center point for a geo search when no venue IDs are set, e.g. 40.7128,-74.0060.', 'data-machine-events' ),
				'placeholder' => '40.7128,-74.0060',
				'required'    => false,
			),
			'radius'            => array(
				'type'        => 'number',
				'label'       => __( 'Radius', 'data-machine-events' ),
				'description' => __( 'Geo search radius (AXS API units, miles). Ignored when venue IDs are set.', 'data-machine-events' ),
				'default'     => Axs::DEFAULT_RADIUS,
				'min'         => 1,
				'required'    => false,
			),
			'include_non_music' => array(
				'type'        => 'checkbox',
				'label'       => __( 'Include non-music events', 'data-machine-events' ),
				'description' => __( 'By default only events AXS files under the Music category are imported (theatre, sports and family shows are skipped).', 'data-machine-events' ),
				'default'     => false,
				'required'    => false,
			),
			'max_items'         => array(
				'type'        => 'number',
				'label'       => __( 'Max Events Per Run', 'data-machine-events' ),
				'description' => __( 'Maximum new or changed events sent downstream per run, nearest dates first. 0 = unlimited.', 'data-machine-events' ),
				'default'     => Axs::DEFAULT_MAX_ITEMS,
				'min'         => 0,
				'required'    => false,
			),
			'horizon_days'      => array(
				'type'        => 'number',
				'label'       => __( 'Horizon (days)', 'data-machine-events' ),
				'description' => __( 'Only import events starting within this many days. 0 = every upcoming event (bounded by the page cap).', 'data-machine-events' ),
				'default'     => 0,
				'min'         => 0,
				'required'    => false,
			),
			'search'            => array(
				'type'        => 'text',
				'label'       => __( 'Include Keywords', 'data-machine-events' ),
				'description' => __( 'Only import events containing any of these keywords (comma-separated).', 'data-machine-events' ),
				'required'    => false,
			),
			'exclude_keywords'  => array(
				'type'        => 'text',
				'label'       => __( 'Exclude Keywords', 'data-machine-events' ),
				'description' => __( 'Skip events containing any of these keywords (comma-separated).', 'data-machine-events' ),
				'required'    => false,
			),
		);
	}

	/**
	 * Sanitize AXS handler settings.
	 *
	 * @param array $raw_settings Raw settings input.
	 * @return array Sanitized settings.
	 */
	public static function sanitize( array $raw_settings ): array {
		return array(
			'venue_ids'         => implode( ',', self::parseVenueIds( (string) ( $raw_settings['venue_ids'] ?? '' ) ) ),
			'location'          => sanitize_text_field( $raw_settings['location'] ?? '' ),
			'radius'            => max( 1, absint( $raw_settings['radius'] ?? Axs::DEFAULT_RADIUS ) ),
			'include_non_music' => ! empty( $raw_settings['include_non_music'] ),
			'max_items'         => absint( $raw_settings['max_items'] ?? Axs::DEFAULT_MAX_ITEMS ),
			'horizon_days'      => absint( $raw_settings['horizon_days'] ?? 0 ),
			'search'            => sanitize_text_field( $raw_settings['search'] ?? '' ),
			'exclude_keywords'  => sanitize_text_field( $raw_settings['exclude_keywords'] ?? '' ),
		);
	}

	/**
	 * Parse a comma/space separated venue ID list into unique numeric IDs.
	 *
	 * Accepts full axs.com venue URLs as well as bare IDs.
	 *
	 * @param string $raw Raw list.
	 * @return string[] Unique numeric venue IDs, capped at Axs::MAX_VENUES.
	 */
	public static function parseVenueIds( string $raw ): array {
		$ids    = array();
		$tokens = preg_split( '/[\s,]+/', $raw );
		foreach ( is_array( $tokens ) ? $tokens : array() as $token ) {
			$token = trim( (string) $token );
			if ( '' === $token ) {
				continue;
			}
			if ( preg_match( '#/venues/(\d+)#', $token, $match ) ) {
				$token = $match[1];
			}
			if ( ctype_digit( $token ) ) {
				$ids[ $token ] = $token;
			}
		}

		return array_slice( array_values( $ids ), 0, Axs::MAX_VENUES );
	}

	/**
	 * The AXS public events endpoint needs no account credentials.
	 *
	 * @param array $current_config Current configuration values.
	 * @return bool False.
	 */
	public static function requires_authentication( array $current_config = array() ): bool {
		return false;
	}

	/**
	 * Default values for all settings.
	 *
	 * @return array Defaults.
	 */
	public static function get_defaults(): array {
		return array(
			'venue_ids'         => '',
			'location'          => '',
			'radius'            => Axs::DEFAULT_RADIUS,
			'include_non_music' => false,
			'max_items'         => Axs::DEFAULT_MAX_ITEMS,
			'horizon_days'      => 0,
			'search'            => '',
			'exclude_keywords'  => '',
		);
	}
}
