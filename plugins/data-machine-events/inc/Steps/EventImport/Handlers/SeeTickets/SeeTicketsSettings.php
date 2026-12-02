<?php
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Handler settings callback contract.
/**
 * See Tickets Event Import Handler Settings
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\SeeTickets
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\SeeTickets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SeeTicketsSettings {

	/**
	 * Settings fields for the See Tickets handler.
	 *
	 * @param array $current_config Current configuration values.
	 * @return array
	 */
	public static function get_fields( array $current_config = array() ): array {
		return array(
			'listing_urls'     => array(
				'type'        => 'textarea',
				'label'       => __( 'Listing URLs', 'data-machine-events' ),
				'description' => __( 'Public seetickets.com venue, promoter, tour, or location search URLs, one per line (regional paths such as /nl/ and /fr/ are supported). Up to 25 per flow.', 'data-machine-events' ),
				'placeholder' => 'https://www.seetickets.com/venue/the-lexington/12345',
				'required'    => true,
			),
			'country'          => array(
				'type'        => 'text',
				'label'       => __( 'Country', 'data-machine-events' ),
				'description' => __( 'Only keep events whose venue is in this country (name or ISO code). Leave empty to keep all.', 'data-machine-events' ),
				'placeholder' => __( 'United Kingdom', 'data-machine-events' ),
				'required'    => false,
			),
			'timezone'         => array(
				'type'        => 'text',
				'label'       => __( 'Venue Timezone Override', 'data-machine-events' ),
				'description' => __( 'IANA timezone used for venue-local times. Leave empty to derive it from the venue country.', 'data-machine-events' ),
				'placeholder' => 'Europe/London',
				'required'    => false,
			),
			'max_items'        => array(
				'type'        => 'number',
				'label'       => __( 'Max Events Per Run', 'data-machine-events' ),
				'description' => __( 'Maximum new events sent downstream per run, nearest dates first. 0 = unlimited.', 'data-machine-events' ),
				'default'     => SeeTickets::DEFAULT_MAX_ITEMS,
				'min'         => 0,
				'required'    => false,
			),
			'horizon_days'     => array(
				'type'        => 'number',
				'label'       => __( 'Horizon (days)', 'data-machine-events' ),
				'description' => __( 'Only import events starting within this many days. 0 = every upcoming event (bounded by the page cap).', 'data-machine-events' ),
				'default'     => 0,
				'min'         => 0,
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
	 * Sanitize See Tickets handler settings.
	 *
	 * @param array $raw_settings Raw settings input.
	 * @return array
	 */
	public static function sanitize( array $raw_settings ): array {
		return array(
			'listing_urls'     => implode( "\n", SeeTickets::parseListingUrls( (string) ( $raw_settings['listing_urls'] ?? '' ) ) ),
			'country'          => sanitize_text_field( $raw_settings['country'] ?? '' ),
			'timezone'         => sanitize_text_field( $raw_settings['timezone'] ?? '' ),
			'max_items'        => absint( $raw_settings['max_items'] ?? SeeTickets::DEFAULT_MAX_ITEMS ),
			'horizon_days'     => absint( $raw_settings['horizon_days'] ?? 0 ),
			'search'           => sanitize_text_field( $raw_settings['search'] ?? '' ),
			'exclude_keywords' => sanitize_text_field( $raw_settings['exclude_keywords'] ?? '' ),
		);
	}

	/**
	 * Public listings need no credentials.
	 *
	 * @param array $current_config Current configuration values.
	 */
	public static function requires_authentication( array $current_config = array() ): bool {
		return false;
	}

	/**
	 * Default values for all settings.
	 */
	public static function get_defaults(): array {
		return array(
			'listing_urls'     => '',
			'country'          => '',
			'timezone'         => '',
			'max_items'        => SeeTickets::DEFAULT_MAX_ITEMS,
			'horizon_days'     => 0,
			'search'           => '',
			'exclude_keywords' => '',
		);
	}
}
