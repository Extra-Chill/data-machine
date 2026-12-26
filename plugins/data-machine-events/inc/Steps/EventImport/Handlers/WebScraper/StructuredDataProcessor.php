<?php
/**
 * Structured data processor.
 *
 * Handles common processing for structured event data from any extractor:
 * venue config override, engine data storage, and DataPacket creation.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper;

use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Core\EventTimeLocalizer;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\VenueStreetName;
use DataMachineEvents\Steps\EventImport\EventEngineData;
use DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler;
use DataMachineEvents\Utilities\EventIdentifierGenerator;
use DataMachineEvents\Utilities\EventSourceIdentity;
use DataMachineEvents\Utilities\EventSourceUrl;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StructuredDataProcessor {

	private EventImportHandler $handler;

	public function __construct( EventImportHandler $handler ) {
		$this->handler = $handler;
	}

	/**
	 * Process structured events and return all eligible items as raw arrays.
	 *
	 * @param array            $events            Array of normalized event data from extractor
	 * @param string           $extraction_method Extraction method identifier
	 * @param string           $source_url        Source URL
	 * @param array            $config            Handler configuration
	 * @param ExecutionContext $context           Execution context
	 * @return array|null Array with 'items' key (possibly empty after a venue rejection), or null to allow fallback.
	 */
	public function process(
		array $events,
		string $extraction_method,
		string $source_url,
		array $config,
		ExecutionContext $context
	): ?array {
		$eligible_items = array();
		$venue_rejected = false;
		$url_counts     = array();
		$id_counts      = array();
		foreach ( $events as $event ) {
			$url = is_string( $event['url'] ?? null ) ? trim( $event['url'] ) : '';
			if ( '' !== $url ) {
				$url_counts[ $url ] = ( $url_counts[ $url ] ?? 0 ) + 1;
			}
			$id = is_string( $event['@id'] ?? null ) ? trim( $event['@id'] ) : '';
			if ( '' !== $id ) {
				$id_counts[ $id ] = ( $id_counts[ $id ] ?? 0 ) + 1;
			}
		}

		foreach ( $events as $raw_event ) {
			// Internal provenance: read it here, never store or identify by it.
			$venue_is_title_guess = ! empty( $raw_event[ PageVenueExtractor::TITLE_GUESS_KEY ] );
			unset( $raw_event[ PageVenueExtractor::TITLE_GUESS_KEY ] );

			// Count before filtering: an ineligible sibling still makes a URL shared.
			// A series @id repeated across occurrences is not an occurrence identity.
			if ( empty( $raw_event['source_item_id'] ) ) {
				$id  = is_string( $raw_event['@id'] ?? null ) ? trim( $raw_event['@id'] ) : '';
				$url = is_string( $raw_event['url'] ?? null ) ? trim( $raw_event['url'] ) : '';
				if ( '' !== $id && 1 === $id_counts[ $id ] ) {
					$raw_event['source_item_id'] = $id;
				} elseif ( '' !== $url && 1 === $url_counts[ $url ] && untrailingslashit( $url ) !== untrailingslashit( $source_url ) ) {
					$raw_event['source_item_id'] = $url;
				}
			}
			$event_config = $config;
			$event        = TitleVenuePrefixNormalizer::normalize( $raw_event, $event_config );
			// The AI also sees raw_source: do not reintroduce room names there.
			$raw_event = $event;

			if ( empty( $event['title'] ) ) {
				continue;
			}

			if ( $this->handler->shouldSkipEventTitle( $event['title'] ) ) {
				continue;
			}

			if ( ! empty( $event['startDate'] ) && $this->handler->isPastEvent( $event['startDate'] ) ) {
				continue;
			}

			$search_text = $event['title'] . ' ' . ( $event['description'] ?? '' );
			if ( ! $this->handler->applyKeywordSearch( $search_text, $config['search'] ?? '' ) ) {
				continue;
			}
			if ( $this->handler->applyExcludeKeywords( $search_text, $config['exclude_keywords'] ?? '' ) ) {
				continue;
			}

			if ( ! $this->applyVenueConfigOverride( $event, $event_config, $context, $venue_is_title_guess ) ) {
				$venue_rejected = true;
				continue;
			}
			$event = $this->handler->applyVenueSourceAliases( $event );
			$event = EventTimeLocalizer::localize( $event, EventTimeLocalizer::venueTimezone( $event, $event_config ) );

			$source_identity  = EventSourceIdentity::resolve( $event, $context );
			$event_identifier = $source_identity['event_identifier'];

			$venue_from_config = ! empty( $config['venue'] ) || ! empty( $config['venue_name'] );
			if ( ! $venue_from_config && empty( trim( (string) ( $event['venue'] ?? '' ) ) ) ) {
				$context->log(
					'warning',
					'Universal Web Scraper: Missing venue; configure venue override',
					array(
						'source_url'        => $source_url,
						'extraction_method' => $extraction_method,
						'title'             => $event['title'] ?? '',
						'startDate'         => $event['startDate'] ?? '',
					)
				);
			}

			// DoStuff also supplies rich performer metadata in `artists`.
			// Carry the names separately, so upsert doesn't rely on the AI step.
			if ( empty( $event['performers'] ) && ! empty( $event['artists'] ) && is_array( $event['artists'] ) ) {
				$performers = array();
				foreach ( $event['artists'] as $act ) {
					$name = trim( (string) ( is_array( $act ) ? ( $act['title'] ?? $act['name'] ?? '' ) : $act ) );
					if ( '' !== $name ) {
						$performers[] = $name;
					}
				}
				if ( ! empty( $performers ) ) {
					$event['performers'] = $performers;
				}
			}

			// Feed endpoints may carry private subscription tokens and are not listings.
			$listing_url = EventSourceUrl::sanitize( $event['source_url'] ?? $event['sourceUrl'] ?? '' );
			if ( '' === $listing_url ) {
				$listing_url = EventSourceUrl::sanitize( $event['url'] ?? '' );
			}
			if ( '' === $listing_url && 'ics_feed' !== $extraction_method ) {
				$listing_url = EventSourceUrl::sanitize( $source_url );
			}
			$event['source_url'] = $listing_url;

			$venue_metadata = $this->handler->extractVenueMetadata( $event );
			$engine_data    = EventEngineData::buildEngineData( $event, $venue_metadata );

			// Add scraper-specific fields to engine data.
			$scraper_fields = array_filter(
				array(
					'title'     => $event['title'] ?? '',
					'image_url' => $event['imageUrl'] ?? '',
				),
				static function ( $value ) {
					return '' !== $value;
				}
			);
			if ( ! empty( $scraper_fields ) ) {
				$engine_data = array_merge( $engine_data, $scraper_fields );
			}

			$this->handler->stripVenueMetadataFromEvent( $event );

			$eligible_items[] = array(
				'title'    => $event['title'],
				'content'  => wp_json_encode(
					array(
						'event'             => $event,
						'raw_source'        => $raw_event,
						'venue_metadata'    => $venue_metadata,
						'import_source'     => 'universal_web_scraper',
						'extraction_method' => $extraction_method,
					),
					JSON_PRETTY_PRINT
				),
				'metadata' => array(
					'source_type'       => 'universal_web_scraper',
					'extraction_method' => $extraction_method,
					'pipeline_id'       => $context->getPipelineId(),
					'flow_id'           => $context->getFlowId(),
					'original_title'    => $event['title'],
					'event_identifier'  => $event_identifier,
					'item_identifier'   => $source_identity['item_identifier'],
					'import_timestamp'  => time(),
					'_engine_data'      => $engine_data,
				),
			);
		}

		// Do not let a less precise extractor or AI fallback re-import rejected rows.
		if ( empty( $eligible_items ) && ! $venue_rejected ) {
			return null;
		}

		return array( 'items' => $eligible_items );
	}

	/**
	 * Apply static venue config override from handler settings.
	 *
	 * A name guessed from the page title is not evidence of a different venue,
	 * so it always yields to the configured one.
	 *
	 * @param array            &$event               Event data (modified in place).
	 * @param array            $config               Handler configuration.
	 * @param ExecutionContext $context              Execution context.
	 * @param bool             $venue_is_title_guess Whether the event's venue name is only the page-title guess.
	 * @return bool False when the source venue conflicts with the configured venue.
	 */
	private function applyVenueConfigOverride( array &$event, array $config, ExecutionContext $context, bool $venue_is_title_guess ): bool {
		$term       = null;
		$venue_name = '';
		$venue_meta = array();
		if ( ! empty( $config['venue'] ) && is_numeric( $config['venue'] ) ) {
			$term = get_term( (int) $config['venue'], 'venue' );
			if ( ! $term instanceof \WP_Term ) {
				return true;
			}
			$venue_name = $term->name;
			$venue_meta = Venue_Taxonomy::get_venue_data( $term->term_id );
		} elseif ( ! empty( $config['venue_name'] ) ) {
			$venue_name = sanitize_text_field( $config['venue_name'] );
		}

		$source_venue = trim( (string) ( $event['venue'] ?? '' ) );
		if ( ! $venue_is_title_guess && '' !== $venue_name && '' !== $source_venue && 0 !== strcasecmp( $source_venue, $venue_name ) && ! Venue_Taxonomy::venue_names_are_variants(
			$source_venue,
			$venue_name,
			$event['venueState'] ?? '',
			$venue_meta['state'] ?? $config['venue_state'] ?? '',
			$event['venueCity'] ?? '',
			$venue_meta['city'] ?? $config['venue_city'] ?? ''
		) && ! self::isRoomOfVenue(
			$source_venue,
			$venue_name,
			array( (string) ( $event['venueState'] ?? '' ), (string) ( $event['venueCountry'] ?? '' ) ),
			array( (string) ( $venue_meta['state'] ?? $config['venue_state'] ?? '' ), (string) ( $venue_meta['country'] ?? $config['venue_country'] ?? '' ) )
		) && ! VenueStreetName::is_address_of(
			$source_venue,
			array(
				'address' => (string) ( $event['venueAddress'] ?? '' ),
				'city'    => (string) ( $event['venueCity'] ?? '' ),
				'state'   => (string) ( $event['venueState'] ?? '' ),
				'country' => (string) ( $event['venueCountry'] ?? '' ),
			),
			array(
				'address' => (string) ( $venue_meta['address'] ?? $config['venue_address'] ?? '' ),
				'city'    => (string) ( $venue_meta['city'] ?? $config['venue_city'] ?? '' ),
				'state'   => (string) ( $venue_meta['state'] ?? $config['venue_state'] ?? '' ),
				'country' => (string) ( $venue_meta['country'] ?? $config['venue_country'] ?? '' ),
			)
		) ) {
			$context->log(
				'warning',
				'Universal Web Scraper: Skipping event at a different venue than configured',
				array(
					'title'            => $event['title'],
					'source_venue'     => $source_venue,
					'configured_venue' => $venue_name,
				)
			);
			return false;
		}

		if ( $term ) {
			$event['venue']         = $venue_name;
			$event['venue_term_id'] = (int) $term->term_id;
			$this->applyVenueMeta( $event, $venue_meta );
		} elseif ( ! empty( $config['venue_name'] ) ) {
			$event['venue'] = $venue_name;
			$this->applyVenueConfigFields( $event, $config );
		}
		return true;
	}

	/**
	 * Whether a source venue is a separated room label of the configured venue.
	 *
	 * Venue_Taxonomy::venue_names_are_variants() never accepts a one-word
	 * prefix, so "Pianos: Showroom" is not a variant of "Pianos". An explicit
	 * separator after the complete configured name is stronger evidence. A
	 * colon marks a room; a dash can also introduce a city ("Metro -
	 * Baltimore"), so it only counts when both states are known. Cities are not
	 * compared: Dice files Brooklyn rooms under "New York".
	 *
	 * @param string   $source_venue     Venue name from the source.
	 * @param string   $venue_name       Configured venue name.
	 * @param string[] $source_region    Source state and country.
	 * @param string[] $venue_region     Configured state and country.
	 */
	private static function isRoomOfVenue( string $source_venue, string $venue_name, array $source_region, array $venue_region ): bool {
		if ( Venue_Taxonomy::states_conflict( $source_region[0], $venue_region[0], $source_region[1], $venue_region[1] ) ) {
			return false;
		}

		$colon_as_dash = (string) preg_replace( '/\s*:\s+/u', ' - ', $source_venue, 1 );
		if ( $colon_as_dash === $source_venue && ( '' === $source_region[0] || '' === $venue_region[0] ) ) {
			return false;
		}

		return EventIdentifierGenerator::hasLeadingVenueName( $colon_as_dash, $venue_name );
	}

	/**
	 * Apply venue metadata from taxonomy term.
	 */
	private function applyVenueMeta( array &$event, array $venue_meta ): void {
		$field_map = array(
			'address'       => 'venueAddress',
			'city'          => 'venueCity',
			'state'         => 'venueState',
			'zip'           => 'venueZip',
			'country'       => 'venueCountry',
			'phone'         => 'venuePhone',
			'website'       => 'venueWebsite',
			'ticketing_url' => 'venueTicketingUrl',
			'coordinates'   => 'venueCoordinates',
		);

		foreach ( $field_map as $meta_key => $event_key ) {
			if ( ! empty( $venue_meta[ $meta_key ] ) ) {
				$event[ $event_key ] = $venue_meta[ $meta_key ];
			}
		}
	}

	/**
	 * Apply venue fields from handler config.
	 */
	private function applyVenueConfigFields( array &$event, array $config ): void {
		$field_map = array(
			'venue_address'       => 'venueAddress',
			'venue_city'          => 'venueCity',
			'venue_state'         => 'venueState',
			'venue_zip'           => 'venueZip',
			'venue_country'       => 'venueCountry',
			'venue_phone'         => 'venuePhone',
			'venue_website'       => 'venueWebsite',
			'venue_ticketing_url' => 'venueTicketingUrl',
		);

		foreach ( $field_map as $config_key => $event_key ) {
			if ( ! empty( $config[ $config_key ] ) ) {
				$value               = $config[ $config_key ];
				$event[ $event_key ] = in_array( $config_key, array( 'venue_website', 'venue_ticketing_url' ), true )
					? esc_url_raw( $value )
					: sanitize_text_field( $value );
			}
		}
	}
}
