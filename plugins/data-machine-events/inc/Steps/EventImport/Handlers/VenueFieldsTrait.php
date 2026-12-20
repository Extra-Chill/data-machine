<?php
/**
 * Venue Fields Trait
 *
 * Provides standardized venue field definitions, sanitization, and taxonomy integration
 * for event import handlers. Ensures consistent venue handling across all handlers
 * with venue configuration capabilities.
 *
 * Field naming convention:
 * - Handler settings (forms, config): snake_case (venue_address)
 * - AI tool parameters: camelCase (venueAddress)
 * - Term meta keys: snake_case with prefix (_venue_address)
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers
 */

namespace DataMachineEvents\Steps\EventImport\Handlers;

use DataMachineEvents\Core\Venue_Taxonomy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait VenueFieldsTrait {

	/**
	 * Get venue selector and all venue field definitions.
	 *
	 * @return array Associative array of venue field definitions
	 */
	protected static function get_venue_fields(): array {
		$all_venues = Venue_Taxonomy::get_all_venues();

		usort(
			$all_venues,
			function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		$venue_options = array( '' => __( '-- Create New Venue --', 'data-machine-events' ) );
		foreach ( $all_venues as $venue ) {
			$venue_options[ $venue['term_id'] ] = $venue['name'];
		}

		return array(
			'venue'               => array(
				'type'        => 'select',
				'label'       => __( 'Venue', 'data-machine-events' ),
				'description' => __( 'Select an existing venue or choose "Create New Venue" to add a new one.', 'data-machine-events' ),
				'options'     => $venue_options,
				'required'    => false,
			),
			'venue_name'          => array(
				'type'        => 'text',
				'label'       => __( 'Venue Name', 'data-machine-events' ),
				'description' => __( 'Required when creating a new venue.', 'data-machine-events' ),
				'placeholder' => __( 'The Royal American', 'data-machine-events' ),
				'required'    => false,
			),
			'venue_address'       => array(
				'type'        => 'address-autocomplete',
				'label'       => __( 'Venue Address', 'data-machine-events' ),
				'description' => __( 'Start typing to search. Auto-fills city, state, zip, country.', 'data-machine-events' ),
				'placeholder' => __( '970 Morrison Drive', 'data-machine-events' ),
				'required'    => false,
			),
			'venue_city'          => array(
				'type'        => 'text',
				'label'       => __( 'City', 'data-machine-events' ),
				'description' => __( 'Auto-filled from address selection.', 'data-machine-events' ),
				'placeholder' => __( 'Charleston', 'data-machine-events' ),
				'required'    => false,
			),
			'venue_state'         => array(
				'type'        => 'text',
				'label'       => __( 'State', 'data-machine-events' ),
				'description' => __( 'Auto-filled from address selection.', 'data-machine-events' ),
				'placeholder' => __( 'South Carolina', 'data-machine-events' ),
				'required'    => false,
			),
			'venue_zip'           => array(
				'type'        => 'text',
				'label'       => __( 'ZIP Code', 'data-machine-events' ),
				'description' => __( 'Auto-filled from address selection.', 'data-machine-events' ),
				'placeholder' => __( '29403', 'data-machine-events' ),
				'required'    => false,
			),
			'venue_country'       => array(
				'type'        => 'text',
				'label'       => __( 'Country', 'data-machine-events' ),
				'description' => __( 'Auto-filled from address selection. Two-letter country code.', 'data-machine-events' ),
				'placeholder' => __( 'US', 'data-machine-events' ),
				'required'    => false,
			),
			'venue_phone'         => array(
				'type'        => 'text',
				'label'       => __( 'Phone', 'data-machine-events' ),
				'description' => __( 'Venue phone number.', 'data-machine-events' ),
				'placeholder' => __( '(843) 817-6925', 'data-machine-events' ),
				'required'    => false,
			),
			'venue_website'       => array(
				'type'        => 'url',
				'label'       => __( 'Official Website', 'data-machine-events' ),
				'description' => __( 'Official venue website URL.', 'data-machine-events' ),
				'placeholder' => __( 'https://www.theroyalamerican.com', 'data-machine-events' ),
				'required'    => false,
			),
			'venue_ticketing_url' => array(
				'type'        => 'url',
				'label'       => __( 'Ticketing URL', 'data-machine-events' ),
				'description' => __( 'Public venue ticketing destination URL.', 'data-machine-events' ),
				'placeholder' => __( 'https://www.eventbrite.com/o/example', 'data-machine-events' ),
				'required'    => false,
			),
			'venue_capacity'      => array(
				'type'        => 'number',
				'label'       => __( 'Capacity', 'data-machine-events' ),
				'description' => __( 'Maximum venue capacity.', 'data-machine-events' ),
				'placeholder' => __( '500', 'data-machine-events' ),
				'required'    => false,
			),
		);
	}

	/**
	 * Get default values for all venue fields.
	 *
	 * @return array Default values keyed by field name
	 */
	protected static function get_venue_field_defaults(): array {
		return array(
			'venue'               => '',
			'venue_name'          => '',
			'venue_address'       => '',
			'venue_city'          => '',
			'venue_state'         => '',
			'venue_zip'           => '',
			'venue_country'       => '',
			'venue_phone'         => '',
			'venue_website'       => '',
			'venue_ticketing_url' => '',
			'venue_capacity'      => '',
		);
	}

	/**
	 * Sanitize venue fields from raw settings input.
	 *
	 * Only keys present in $raw_settings are included in the returned array.
	 * Handler config patches are sparse (see Data Machine's
	 * prepareHandlerConfigPatch), so absent keys must not be defaulted to
	 * empty strings here — save_venue_on_settings_save() would otherwise
	 * diff those empties against stored venue meta and wipe it. Full-object
	 * input (admin settings form) contains every key and is unaffected.
	 *
	 * @param array $raw_settings Raw settings input
	 * @return array Sanitized venue field values
	 */
	protected static function sanitize_venue_fields( array $raw_settings ): array {
		$sanitized = array();

		foreach ( self::get_venue_field_keys() as $key ) {
			if ( ! array_key_exists( $key, $raw_settings ) ) {
				continue;
			}

			switch ( $key ) {
				case 'venue_website':
				case 'venue_ticketing_url':
					$sanitized[ $key ] = esc_url_raw( $raw_settings[ $key ] );
					break;
				case 'venue_capacity':
					$sanitized[ $key ] = ! empty( $raw_settings[ $key ] ) ? absint( $raw_settings[ $key ] ) : '';
					break;
				default:
					$sanitized[ $key ] = sanitize_text_field( $raw_settings[ $key ] );
			}
		}

		return $sanitized;
	}

	/**
	 * Process venue data on settings save.
	 *
	 * Creates new venue term if venue is empty and venue_name is provided.
	 * Updates existing venue term meta if venue has a term_id, writing only
	 * the venue fields actually present in $settings. Sparse handler-config
	 * patches that only touch e.g. `venue` (or non-venue keys) therefore
	 * leave stored venue meta untouched instead of overwriting it with
	 * sanitizer defaults. A conflicting venue identity leaves the pinned
	 * term and the flow settings unchanged.
	 * Stores both term_id AND venue fields in handler_config for dual storage.
	 *
	 * @param array $settings Sanitized settings array (modified in place)
	 * @return array Modified settings with venue term_id set
	 */
	protected static function save_venue_on_settings_save( array $settings ): array {
		$venue_term_id = $settings['venue'] ?? '';

		$venue_data = array();

		if ( array_key_exists( 'venue_address', $settings ) ) {
			$venue_data['address'] = $settings['venue_address'];
		}
		if ( array_key_exists( 'venue_city', $settings ) ) {
			$venue_data['city'] = $settings['venue_city'];
		}
		if ( array_key_exists( 'venue_state', $settings ) ) {
			$venue_data['state'] = $settings['venue_state'];
		}
		if ( array_key_exists( 'venue_zip', $settings ) ) {
			$venue_data['zip'] = $settings['venue_zip'];
		}
		if ( array_key_exists( 'venue_country', $settings ) ) {
			$venue_data['country'] = $settings['venue_country'];
		}
		if ( array_key_exists( 'venue_phone', $settings ) ) {
			$venue_data['phone'] = $settings['venue_phone'];
		}
		if ( array_key_exists( 'venue_website', $settings ) ) {
			$venue_data['website'] = $settings['venue_website'];
		}
		if ( array_key_exists( 'venue_ticketing_url', $settings ) ) {
			$venue_data['ticketing_url'] = $settings['venue_ticketing_url'];
		}
		if ( array_key_exists( 'venue_capacity', $settings ) ) {
			$venue_data['capacity'] = $settings['venue_capacity'];
		}

		if ( empty( $venue_term_id ) ) {
			$venue_name = $settings['venue_name'] ?? '';

			if ( ! empty( $venue_name ) ) {
				$result        = Venue_Taxonomy::find_or_create_venue( $venue_name, $venue_data );
				$venue_term_id = $result['term_id'] ?? '';
			}
		} elseif ( ! empty( $venue_data ) ) {
			$original_data  = Venue_Taxonomy::get_venue_data( $venue_term_id );
			$changed_fields = array();

			foreach ( $venue_data as $key => $value ) {
				$original_value = $original_data[ $key ] ?? '';
				if ( trim( (string) $original_value ) !== trim( (string) $value ) ) {
					$changed_fields[ $key ] = $value;
				}
			}

			if ( ! empty( $changed_fields ) ) {
				$conflict = self::pinned_venue_conflict( $original_data, $venue_data, $settings['venue_name'] ?? '' );
				if ( '' !== $conflict ) {
					do_action(
						'datamachine_log',
						'warning',
						'Skipped pinned venue meta update on flow settings save: venue identity conflict.',
						array(
							'venue_term_id' => $venue_term_id,
							'conflict'      => $conflict,
						)
					);
					return $settings;
				}

				// Keep submitted context for the writer's city/state split, even if
				// unchanged. Dropping it could make a city suffix supply a new state.
				if ( isset( $changed_fields['city'] ) && str_contains( $changed_fields['city'], ',' ) ) {
					$changed_fields += array_intersect_key(
						$venue_data,
						array(
							'state'   => true,
							'country' => true,
						)
					);
				}
				Venue_Taxonomy::update_venue_meta( $venue_term_id, $changed_fields );
			}
		}

		if ( array_key_exists( 'venue', $settings ) || ! empty( $venue_term_id ) ) {
			$settings['venue'] = $venue_term_id;
		}

		return $settings;
	}

	/**
	 * Compare identity evidence before a flow writes shared venue metadata.
	 * Missing fields are not contradictions; a street correction in the same
	 * city or a city correction at the same street can still be saved.
	 *
	 * @param array  $stored   Pinned term data.
	 * @param array  $incoming Submitted venue metadata (possibly sparse).
	 * @param string $name     Submitted venue name, if present.
	 * @return string Conflict reason, or an empty string when compatible.
	 */
	private static function pinned_venue_conflict( array $stored, array $incoming, string $name ): string {
		$incoming_country = $incoming['country'] ?? '';
		$stored_country   = (string) ( $stored['country'] ?? '' );
		$incoming_geo     = Venue_Taxonomy::split_city_state( $incoming['city'] ?? '', $incoming['state'] ?? '', $incoming_country );
		$stored_geo       = Venue_Taxonomy::split_city_state( (string) ( $stored['city'] ?? '' ), (string) ( $stored['state'] ?? '' ), $stored_country );

		$incoming_country = Venue_Taxonomy::normalize_geographic_value( $incoming_country, 'country' );
		$stored_country   = Venue_Taxonomy::normalize_geographic_value( $stored_country, 'country' );
		if ( '' !== $incoming_country && '' !== $stored_country && $incoming_country !== $stored_country ) {
			return 'country';
		}
		if ( Venue_Taxonomy::states_conflict( $incoming_geo['state'], $stored_geo['state'], $incoming_country, $stored_country ) ) {
			return 'state';
		}

		$incoming_city = Venue_Taxonomy::normalize_geographic_value( $incoming_geo['city'], 'city' );
		$stored_city   = Venue_Taxonomy::normalize_geographic_value( $stored_geo['city'], 'city' );
		if ( '' !== $incoming_city && '' !== $stored_city && $incoming_city !== $stored_city ) {
			$incoming_street = Venue_Taxonomy::street_identity_key( $incoming['address'] ?? '' );
			$stored_street   = Venue_Taxonomy::street_identity_key( (string) ( $stored['address'] ?? '' ) );
			if ( '' !== $incoming_street && '' !== $stored_street && $incoming_street !== $stored_street ) {
				return 'city_and_street';
			}
		}

		$name        = trim( $name );
		$stored_name = trim( $stored['name'] ?? '' );
		if ( '' !== $name && '' !== $stored_name && 0 !== strcasecmp( $name, $stored_name )
			&& ! Venue_Taxonomy::venue_names_are_variants(
				$name,
				$stored_name,
				! empty( $incoming_geo['state'] ) ? $incoming_geo['state'] : $stored_geo['state'],
				$stored_geo['state'],
				! empty( $incoming_geo['city'] ) ? $incoming_geo['city'] : $stored_geo['city'],
				$stored_geo['city']
			) ) {
			return 'name';
		}

		return '';
	}

	/**
	 * Config keys this trait's sanitizer derives without the caller passing them.
	 *
	 * save_venue_on_settings_save() resolves venue_name + address into a venue
	 * term ID and stores it under `venue`. Data Machine's sparse-patch write
	 * path drops sanitizer output keys the caller did not send unless the
	 * settings class declares them here (see data-machine #3449).
	 *
	 * @return string[] Derived config keys.
	 */
	public static function derived_fields(): array {
		return array( 'venue' );
	}

	/**
	 * Get venue field keys for settings operations.
	 *
	 * @return array List of venue field keys (snake_case)
	 */
	protected static function get_venue_field_keys(): array {
		return array(
			'venue',
			'venue_name',
			'venue_address',
			'venue_city',
			'venue_state',
			'venue_zip',
			'venue_country',
			'venue_phone',
			'venue_website',
			'venue_ticketing_url',
			'venue_capacity',
		);
	}

	/**
	 * Map handler config venue fields (snake_case) to event data format (camelCase).
	 *
	 * Used by handlers when building standardized event data from config.
	 *
	 * @param array $config Handler configuration
	 * @return array Venue data in camelCase format for event processing
	 */
	protected static function map_venue_config_to_event_data( array $config ): array {
		return array(
			'room'              => $config['event_room'] ?? '',
			'venue'             => $config['venue_name'] ?? '',
			'venueAddress'      => $config['venue_address'] ?? '',
			'venueCity'         => $config['venue_city'] ?? '',
			'venueState'        => $config['venue_state'] ?? '',
			'venueZip'          => $config['venue_zip'] ?? '',
			'venueCountry'      => $config['venue_country'] ?? '',
			'venuePhone'        => $config['venue_phone'] ?? '',
			'venueWebsite'      => $config['venue_website'] ?? '',
			'venueTicketingUrl' => $config['venue_ticketing_url'] ?? '',
			'venueCapacity'     => $config['venue_capacity'] ?? '',
		);
	}
}
