<?php
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Handler settings callback contract.
/**
 * Songkick Event Import Handler Settings
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\Songkick
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\Songkick;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SongkickSettings {

	public function __construct() {
	}

	/**
	 * Settings fields for the Songkick handler.
	 *
	 * @param array $current_config Current configuration values.
	 * @return array Field definitions.
	 */
	public static function get_fields( array $current_config = array() ): array {
		return array(
			'source_url'       => array(
				'type'        => 'text',
				'label'       => __( 'Songkick Listing URL', 'data-machine-events' ),
				'description' => __( 'A songkick.com metro-area, artist or venue URL, e.g. https://www.songkick.com/metro-areas/24426-uk-london or https://www.songkick.com/artists/12345-artist-name. Artist and venue URLs are read from their /calendar view.', 'data-machine-events' ),
				'placeholder' => 'https://www.songkick.com/metro-areas/24426-uk-london',
				'required'    => true,
			),
			'max_items'        => array(
				'type'        => 'number',
				'label'       => __( 'Max Events Per Run', 'data-machine-events' ),
				'description' => __( 'Maximum new events sent downstream per run, nearest dates first. 0 = unlimited.', 'data-machine-events' ),
				'default'     => Songkick::DEFAULT_MAX_ITEMS,
				'min'         => 0,
				'required'    => false,
			),
			'max_pages'        => array(
				'type'        => 'number',
				'label'       => __( 'Max Pages Per Run', 'data-machine-events' ),
				'description' => sprintf(
					/* translators: %d: hard page cap */
					__( 'Listing pages (about 50 events each) fetched per run. Capped at %d.', 'data-machine-events' ),
					Songkick::MAX_PAGES
				),
				'default'     => Songkick::DEFAULT_MAX_PAGES,
				'min'         => 1,
				'max'         => Songkick::MAX_PAGES,
				'required'    => false,
			),
			'request_delay_ms' => array(
				'type'        => 'number',
				'label'       => __( 'Delay Between Pages (ms)', 'data-machine-events' ),
				'description' => sprintf(
					/* translators: %d: minimum delay in milliseconds */
					__( 'Pause between page requests. Minimum %d ms.', 'data-machine-events' ),
					Songkick::MIN_DELAY_MS
				),
				'default'     => Songkick::DEFAULT_DELAY_MS,
				'min'         => Songkick::MIN_DELAY_MS,
				'required'    => false,
			),
			'horizon_days'     => array(
				'type'        => 'number',
				'label'       => __( 'Horizon (days)', 'data-machine-events' ),
				'description' => __( 'Only import events starting within this many days. 0 = no horizon (bounded by the page cap).', 'data-machine-events' ),
				'default'     => 0,
				'min'         => 0,
				'required'    => false,
			),
			'search'           => array(
				'type'        => 'text',
				'label'       => __( 'Include Keywords', 'data-machine-events' ),
				'description' => __( 'Only import events whose title or lineup contains any of these keywords (comma-separated).', 'data-machine-events' ),
				'required'    => false,
			),
			'exclude_keywords' => array(
				'type'        => 'text',
				'label'       => __( 'Exclude Keywords', 'data-machine-events' ),
				'description' => __( 'Skip events whose title or lineup contains any of these keywords (comma-separated).', 'data-machine-events' ),
				'required'    => false,
			),
		);
	}

	/**
	 * Sanitize Songkick handler settings.
	 *
	 * @param array $raw_settings Raw settings input.
	 * @return array Sanitized settings.
	 */
	public static function sanitize( array $raw_settings ): array {
		$listing = SongkickListingParser::normalizeListingUrl( (string) ( $raw_settings['source_url'] ?? '' ) );

		return array(
			'source_url'       => null !== $listing ? $listing['url'] : esc_url_raw( (string) ( $raw_settings['source_url'] ?? '' ) ),
			'max_items'        => absint( $raw_settings['max_items'] ?? Songkick::DEFAULT_MAX_ITEMS ),
			'max_pages'        => min( Songkick::MAX_PAGES, max( 1, absint( $raw_settings['max_pages'] ?? Songkick::DEFAULT_MAX_PAGES ) ) ),
			'request_delay_ms' => max( Songkick::MIN_DELAY_MS, absint( $raw_settings['request_delay_ms'] ?? Songkick::DEFAULT_DELAY_MS ) ),
			'horizon_days'     => absint( $raw_settings['horizon_days'] ?? 0 ),
			'search'           => sanitize_text_field( $raw_settings['search'] ?? '' ),
			'exclude_keywords' => sanitize_text_field( $raw_settings['exclude_keywords'] ?? '' ),
		);
	}

	/**
	 * Songkick listing pages are public; no credentials.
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
			'source_url'       => '',
			'max_items'        => Songkick::DEFAULT_MAX_ITEMS,
			'max_pages'        => Songkick::DEFAULT_MAX_PAGES,
			'request_delay_ms' => Songkick::DEFAULT_DELAY_MS,
			'horizon_days'     => 0,
			'search'           => '',
			'exclude_keywords' => '',
		);
	}
}
