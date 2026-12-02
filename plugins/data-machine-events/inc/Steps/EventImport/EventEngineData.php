<?php
/**
 * Event Engine Data Helper
 *
 * Persists venue metadata via datamachine_merge_engine_data so EngineData snapshots remain
 * the single source of truth for downstream handlers.
 *
 * @package DataMachineEvents\Steps\EventImport
 */

namespace DataMachineEvents\Steps\EventImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helper class for managing event-specific engine data
 */
class EventEngineData {

	/**
	 * Build engine data payload from configured venue settings.
	 *
	 * This is used when a flow is venue-bound and the source payload is weak.
	 * It guarantees downstream steps can still rely on venue context.
	 *
	 * @param array $config Handler configuration.
	 * @return array Engine data payload.
	 */
	public static function buildConfiguredVenueEngineData( array $config ): array {
		$venue_name = sanitize_text_field( $config['venue_name'] ?? '' );
		$venue_meta = array(
			'address'       => sanitize_text_field( $config['venue_address'] ?? '' ),
			'city'          => sanitize_text_field( $config['venue_city'] ?? '' ),
			'state'         => sanitize_text_field( $config['venue_state'] ?? '' ),
			'zip'           => sanitize_text_field( $config['venue_zip'] ?? '' ),
			'country'       => sanitize_text_field( $config['venue_country'] ?? '' ),
			'phone'         => sanitize_text_field( $config['venue_phone'] ?? '' ),
			'website'       => esc_url_raw( $config['venue_website'] ?? '' ),
			'ticketing_url' => esc_url_raw( $config['venue_ticketing_url'] ?? '' ),
			'capacity'      => ! empty( $config['venue_capacity'] ) ? (string) absint( $config['venue_capacity'] ) : '',
			'coordinates'   => '',
			'timezone'      => '',
		);

		$venue_term_id = 0;
		if ( ! empty( $config['venue'] ) && is_numeric( $config['venue'] ) ) {
			$term = get_term( (int) $config['venue'], 'venue' );
			if ( $term && ! is_wp_error( $term ) ) {
				$venue_name    = $term->name;
				$venue_term_id = (int) $term->term_id;
			}

			$stored_meta = \DataMachineEvents\Core\Venue_Taxonomy::get_venue_data( (int) $config['venue'] );
			$venue_meta  = array_merge( $stored_meta, array_filter( $venue_meta ) );
		}

		if ( '' === $venue_name ) {
			return array();
		}

		// The pinned term travels as the authoritative venue so no later step
		// re-resolves it by name (#3887: a same-named venue elsewhere won).
		$event_data = array(
			'venue'         => $venue_name,
			'venue_term_id' => $venue_term_id,
			'room'          => sanitize_text_field( $config['event_room'] ?? '' ),
		);

		$camel_meta = array(
			'venueAddress'      => $venue_meta['address'] ?? '',
			'venueCity'         => $venue_meta['city'] ?? '',
			'venueState'        => $venue_meta['state'] ?? '',
			'venueZip'          => $venue_meta['zip'] ?? '',
			'venueCountry'      => $venue_meta['country'] ?? '',
			'venuePhone'        => $venue_meta['phone'] ?? '',
			'venueWebsite'      => $venue_meta['website'] ?? '',
			'venueTicketingUrl' => $venue_meta['ticketing_url'] ?? '',
			'venueCoordinates'  => $venue_meta['coordinates'] ?? '',
			'venueCapacity'     => $venue_meta['capacity'] ?? '',
			'venueTimezone'     => $venue_meta['timezone'] ?? '',
		);

		return self::buildEngineData( $event_data, $camel_meta );
	}

	/**
	 * Store venue context in engine data
	 *
	 * @param string $job_id Job ID
	 * @param array $event_data Standardized event data
	 * @param array $venue_metadata Venue metadata
	 */
	public static function storeVenueContext( ?string $job_id, array $event_data, array $venue_metadata ): void {
		$job_id = (int) $job_id;

		if ( $job_id <= 0 || ! function_exists( 'datamachine_merge_engine_data' ) ) {
			return;
		}

		$flattened = array(
			'venue'             => $event_data['venue'] ?? '',
			'venueAddress'      => $venue_metadata['venueAddress'] ?? '',
			'venueCity'         => $venue_metadata['venueCity'] ?? '',
			'venueState'        => $venue_metadata['venueState'] ?? '',
			'venueZip'          => $venue_metadata['venueZip'] ?? '',
			'venueCountry'      => $venue_metadata['venueCountry'] ?? '',
			'venuePhone'        => $venue_metadata['venuePhone'] ?? '',
			'venueWebsite'      => $venue_metadata['venueWebsite'] ?? '',
			'venueTicketingUrl' => $venue_metadata['venueTicketingUrl'] ?? '',
			'venueCoordinates'  => $venue_metadata['venueCoordinates'] ?? '',
			'venueCapacity'     => $venue_metadata['venueCapacity'] ?? '',
			'venueTimezone'     => $venue_metadata['venueTimezone'] ?? '',
		);

		$metadata = array(
			'name'          => $flattened['venue'],
			'address'       => $flattened['venueAddress'],
			'city'          => $flattened['venueCity'],
			'state'         => $flattened['venueState'],
			'zip'           => $flattened['venueZip'],
			'country'       => $flattened['venueCountry'],
			'phone'         => $flattened['venuePhone'],
			'website'       => $flattened['venueWebsite'],
			'ticketing_url' => $flattened['venueTicketingUrl'],
			'coordinates'   => $flattened['venueCoordinates'],
			'capacity'      => $flattened['venueCapacity'],
			'timezone'      => $flattened['venueTimezone'],
		);

		$payload = array_filter(
			$flattened,
			static function ( $value ) {
				return '' !== $value;
			}
		);

		$metadata_clean = array_filter(
			$metadata,
			static function ( $value ) {
				return '' !== $value;
			}
		);

		if ( ! empty( $metadata_clean ) ) {
			$payload['venue_context'] = $metadata_clean;
		}

		if ( empty( $payload ) ) {
			return;
		}

		datamachine_merge_engine_data( $job_id, $payload );
	}

	/**
	 * Store core event fields in engine data.
	 *
	 * When these fields exist in engine data, they are:
	 * 1. Excluded from AI tool parameters (AI can't override them)
	 * 2. Read directly by EventUpsert::buildEventData()
	 *
	 * @param string|int $job_id Job ID
	 * @param array $event_data Standardized event data
	 * @since 0.8.32
	 */
	public static function storeEventCoreFields( $job_id, array $event_data ): void {
		$job_id = (int) $job_id;

		if ( $job_id <= 0 || ! function_exists( 'datamachine_merge_engine_data' ) ) {
			return;
		}

		$core_fields = array(
			'startDate' => $event_data['startDate'] ?? '',
			'startTime' => $event_data['startTime'] ?? '',
			'endDate'   => $event_data['endDate'] ?? '',
			'endTime'   => $event_data['endTime'] ?? '',
			'ticketUrl' => $event_data['ticketUrl'] ?? '',
			'price'     => $event_data['price'] ?? '',
			'room'      => $event_data['room'] ?? '',
		);

		$payload = array_filter(
			$core_fields,
			static function ( $value ) {
				return '' !== $value;
			}
		);

		if ( ! empty( $payload ) ) {
			datamachine_merge_engine_data( $job_id, $payload );
		}
	}

	/**
	 * Build per-item engine data array for batch fan-out.
	 *
	 * Returns the combined venue context and core event fields as an array
	 * suitable for DataPacket metadata['_engine_data']. The
	 * PipelineBatchScheduler seeds this into each child job's engine data.
	 *
	 * @param array $event_data Standardized event data (with venue fields).
	 * @param array $venue_metadata Extracted venue metadata.
	 * @return array Engine data payload (may be empty if no data).
	 * @since 0.14.0
	 */
	public static function buildEngineData( array $event_data, array $venue_metadata ): array {
		$payload = array();

		// Venue fields (flattened).
		$venue_fields = array(
			'venue'             => $event_data['venue'] ?? '',
			'venueAddress'      => $venue_metadata['venueAddress'] ?? '',
			'venueCity'         => $venue_metadata['venueCity'] ?? '',
			'venueState'        => $venue_metadata['venueState'] ?? '',
			'venueZip'          => $venue_metadata['venueZip'] ?? '',
			'venueCountry'      => $venue_metadata['venueCountry'] ?? '',
			'venuePhone'        => $venue_metadata['venuePhone'] ?? '',
			'venueWebsite'      => $venue_metadata['venueWebsite'] ?? '',
			'venueTicketingUrl' => $venue_metadata['venueTicketingUrl'] ?? '',
			'venueCoordinates'  => $venue_metadata['venueCoordinates'] ?? '',
			'venueCapacity'     => $venue_metadata['venueCapacity'] ?? '',
			'venueTimezone'     => $venue_metadata['venueTimezone'] ?? '',
		);

		$venue_fields_clean = array_filter(
			$venue_fields,
			static function ( $value ) {
				return '' !== $value;
			}
		);

		if ( ! empty( $venue_fields_clean ) ) {
			$payload = array_merge( $payload, $venue_fields_clean );

			// Build venue_context sub-array.
			$context_map = array(
				'name'          => $venue_fields['venue'],
				'address'       => $venue_fields['venueAddress'],
				'city'          => $venue_fields['venueCity'],
				'state'         => $venue_fields['venueState'],
				'zip'           => $venue_fields['venueZip'],
				'country'       => $venue_fields['venueCountry'],
				'phone'         => $venue_fields['venuePhone'],
				'website'       => $venue_fields['venueWebsite'],
				'ticketing_url' => $venue_fields['venueTicketingUrl'],
				'coordinates'   => $venue_fields['venueCoordinates'],
				'capacity'      => $venue_fields['venueCapacity'],
				'timezone'      => $venue_fields['venueTimezone'],
			);

			$context_clean = array_filter(
				$context_map,
				static function ( $value ) {
					return '' !== $value;
				}
			);

			if ( ! empty( $context_clean ) ) {
				$payload['venue_context'] = $context_clean;
			}
		}

		// Source venue identity — routing metadata so upsert-time venue
		// resolution can honor venue source aliases (#878).
		$venue_source_identity = (string) ( $event_data[ \DataMachineEvents\Core\VenueSourceAliases::EVENT_FIELD ] ?? '' );
		if ( '' !== $venue_source_identity ) {
			$payload[ \DataMachineEvents\Core\VenueSourceAliases::EVENT_FIELD ] = $venue_source_identity;
		}

		// Venue term chosen by the flow (pinned venue). Authoritative for every
		// identity check via EventIdentity; never re-resolved by name (#3887).
		$venue_term_id = absint( $event_data['venue_term_id'] ?? 0 );
		if ( $venue_term_id > 0 ) {
			$payload['venue_term_id'] = $venue_term_id;
		}

		// Event title — stored in engine_data so the pre-AI dedup gate can
		// check for an existing event before burning AI tokens.
		$title = $event_data['title'] ?? '';
		if ( '' !== $title ) {
			$payload['title'] = $title;
		}

		// Source-provided bill (headliner + support acts). Upsert merges it into
		// the artist taxonomy so support acts never depend on the AI copying
		// them from the packet.
		if ( ! empty( $event_data['lineup'] ) && is_array( $event_data['lineup'] ) ) {
			$lineup = array_values( array_filter( array_map( 'strval', $event_data['lineup'] ), static fn( string $name ): bool => '' !== trim( $name ) ) );
			if ( ! empty( $lineup ) ) {
				$payload['lineup'] = $lineup;
			}
		}

		// Source lifecycle status. Carried as routing data so cancellations reach
		// the upsert without depending on the AI copying the field. Only schema
		// values pass; raw feed values (e.g. ICS CONFIRMED) stay out.
		$event_status = (string) ( $event_data['eventStatus'] ?? '' );
		if ( in_array( $event_status, \DataMachineEvents\Core\EventSchemaProvider::EVENT_STATUSES, true ) ) {
			$payload['eventStatus'] = $event_status;
		}

		// Original listing attribution stays in engine data, outside AI-generated fields.
		if ( ! empty( $event_data['source_url'] ) ) {
			$payload['source_url'] = $event_data['source_url'];
		}

		// Core event fields.
		$core_fields = array(
			'startDate' => $event_data['startDate'] ?? '',
			'startTime' => $event_data['startTime'] ?? '',
			'endDate'   => $event_data['endDate'] ?? '',
			'endTime'   => $event_data['endTime'] ?? '',
			'ticketUrl' => $event_data['ticketUrl'] ?? '',
			'price'     => $event_data['price'] ?? '',
			'room'      => $event_data['room'] ?? '',
		);

		$core_clean = array_filter(
			$core_fields,
			static function ( $value ) {
				return '' !== $value;
			}
		);

		if ( ! empty( $core_clean ) ) {
			$payload = array_merge( $payload, $core_clean );
		}

		return $payload;
	}

	/**
	 * Store item context in engine data for the fetch disposition tools.
	 *
	 * This enables reject_source to mark items as processed even when the AI
	 * decides to reject them. Without this, rejected items would be refetched
	 * on subsequent runs.
	 *
	 * @param int $job_id Job ID
	 * @param string $item_identifier Item identifier (event_identifier, uid, etc.)
	 * @param string $source_type Source type (universal_web_scraper, ics_calendar, etc.)
	 * @since 0.8.31
	 */
	public static function storeItemContext( int $job_id, string $item_identifier, string $source_type ): void {
		if ( $job_id <= 0 || ! function_exists( 'datamachine_merge_engine_data' ) ) {
			return;
		}

		datamachine_merge_engine_data(
			$job_id,
			array(
				'item_identifier' => $item_identifier,
				'source_type'     => $source_type,
			)
		);
	}
}
