<?php
// phpcs:disable Universal.Operators.DisallowShortTernary.Found -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
/**
 * Event Taxonomy Assigner
 *
 * Event-specific venue and promoter taxonomy assignment, extracted from
 * EventUpsert in #425. Owns the upsert-path venue/promoter assignment
 * (processVenue / processPromoter) and the custom TaxonomyHandler callbacks
 * (assignVenueTaxonomy / assignPromoterTaxonomy) registered for the generic
 * taxonomy pass. Pure refactor — no behavior change.
 *
 * @package DataMachineEvents\Steps\Upsert\Events
 */

namespace DataMachineEvents\Steps\Upsert\Events;

use DataMachine\Core\EngineData;
use DataMachine\Core\Selection\SelectionMode;
use DataMachine\Core\WordPress\TaxonomyHandler;
use DataMachineEvents\Steps\Upsert\Events\Venue;
use DataMachineEvents\Steps\Upsert\Events\Promoter;
use DataMachineEvents\Core\VenueParameterProvider;
use DataMachineEvents\Core\Promoter_Taxonomy;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\ArtistTermMatcher;
use DataMachineEvents\Core\VenueSourceAliases;
use DataMachineEvents\Core\Event_Type_Taxonomy;
use DataMachineEvents\Core\TextNormalization;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;

defined( 'ABSPATH' ) || exit;

/**
 * Assigns venue and promoter taxonomy terms to event posts.
 *
 * Venue creation/update is delegated to Venue_Taxonomy::find_or_create_venue;
 * promoter creation/update to Promoter_Taxonomy::find_or_create_promoter.
 * The assigner itself only resolves the term and assigns it to the post.
 */
class EventTaxonomyAssigner {

	/**
	 * Normalize artist identifiers before lookup or creation.
	 *
	 * Billing suffixes are aliases only when the base artist already exists.
	 * Explicit term IDs are preserved, including in festival lineups.
	 *
	 * A string is treated as a billed lineup and split with splitLineup().
	 * Array elements are already individual artists and are not split.
	 *
	 * A name with no exact term that matches an existing artist by case,
	 * entities, or parenthetical alias ("Prince Quail" vs "Claire Solomon
	 * (Prince Quail)") resolves to that term's ID, so no duplicate is created
	 * (see ArtistTermMatcher).
	 *
	 * @param string|array $artists Artist names or term IDs.
	 * @return array Normalized artist identifiers.
	 */
	public function normalizeArtists( $artists ): array {
		$artists = is_array( $artists ) ? $artists : $this->splitLineup( (string) $artists );

		return array_map(
			function ( $artist ) {
				if ( is_int( $artist ) ) {
					return $artist;
				}

				$name = sanitize_text_field( TextNormalization::decode_entities( (string) $artist ) );
				$base = trim( preg_replace( '/\s+(?:&|and)\s+(?:friends|(?:his|her|the)\s+band)\s*$/iu', '', $name ) );
				if ( '' !== $base && $base !== $name ) {
					$term = get_term_by( 'name', $base, 'artist' );
					if ( $term ) {
						return $term->name;
					}
				}

				$variant_id = ArtistTermMatcher::findVariantTermId( $name );
				return $variant_id > 0 ? $variant_id : $name;
			},
			$artists
		);
	}

	/**
	 * Split a billed lineup string into individual artist names.
	 *
	 * Splits on the separators real lineups use: `,`, `|`, ` / `, ` w/ `,
	 * `feat.` / `ft.` / `featuring`, and ` + ` (except `+ The ...`, as in
	 * "Florence + The Machine"). `&` and `and` never split, so names such as
	 * "Fitz and the Tantrums" or "Richy Mitch & The Coal Miners" stay whole.
	 * Parts are trimmed, empties dropped, and duplicates removed
	 * case-insensitively in billing order.
	 *
	 * @param string $lineup Lineup string, e.g. "A | B, C".
	 * @return string[] Artist names.
	 */
	public function splitLineup( string $lineup ): array {
		$lineup = TextNormalization::decode_entities( $lineup );
		$parts  = preg_split(
			'~\s*[,|]\s*|\s+/\s+|\s+w/\s*|(?:\s+|\s*\()(?:feat\.?|ft\.|featuring)\s+|\s+\+\s+(?!the\b)~iu',
			$lineup
		);

		$names = array();
		foreach ( false === $parts ? array( $lineup ) : $parts as $part ) {
			$part = trim( $part );
			// A trailing ")" left over from "(feat. X)" is not part of the name.
			if ( str_ends_with( $part, ')' ) && ! str_contains( $part, '(' ) ) {
				$part = rtrim( $part, ') ' );
			}
			if ( '' === $part ) {
				continue;
			}
			$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $part ) : strtolower( $part );
			if ( ! isset( $names[ $key ] ) ) {
				$names[ $key ] = $part;
			}
		}

		return array_values( $names );
	}

	/**
	 * Assign every lineup artist to an event, merged with any pre-selection.
	 *
	 * The payload lineup is assigned whatever the flow's artist selection is,
	 * including unset or `skip`: a billed performer is always an artist of
	 * the event. A pre-selected term (ID, name, or slug) is added on top.
	 * Terms are resolved by ID, name, then slug before any is created.
	 * Without lineup or pre-selection the existing terms are left untouched.
	 *
	 * @param int             $post_id          Event post ID.
	 * @param array           $artists          Normalized artist names or term IDs.
	 * @param mixed           $selection        Flow `taxonomy_artist_selection` value.
	 * @param TaxonomyHandler $taxonomy_handler Core taxonomy handler.
	 * @return array|null Assignment result, or null when nothing was assigned.
	 */
	public function assignArtists( int $post_id, array $artists, $selection, TaxonomyHandler $taxonomy_handler ): ?array {
		$post_type = get_post_type( $post_id );
		if ( ! taxonomy_exists( 'artist' ) || ! $post_type || ! is_object_in_taxonomy( $post_type, 'artist' ) ) {
			return null;
		}

		$artists = array_values( array_filter( $artists, static fn( $artist ) => is_int( $artist ) || '' !== trim( (string) $artist ) ) );
		$result  = null;
		if ( ! empty( $artists ) ) {
			$result = $taxonomy_handler->assignTaxonomy( $post_id, 'artist', $artists );
		}

		if ( ! SelectionMode::isPreSelected( $selection ) ) {
			return $result;
		}

		$term = is_numeric( $selection ) ? get_term( (int) $selection, 'artist' ) : get_term_by( 'name', (string) $selection, 'artist' );
		if ( ! $term instanceof \WP_Term && ! is_numeric( $selection ) ) {
			$term = get_term_by( 'slug', (string) $selection, 'artist' );
		}
		if ( ! $term instanceof \WP_Term ) {
			return $result;
		}

		$set = wp_set_object_terms( $post_id, array( (int) $term->term_id ), 'artist', null !== $result );
		if ( is_wp_error( $set ) ) {
			return array(
				'success' => false,
				'error'   => $set->get_error_message(),
			);
		}

		return $result ?? array(
			'success'  => true,
			'taxonomy' => 'artist',
			'terms'    => array( $term->name ),
		);
	}

	/**
	 * Merge a source-provided lineup into normalized artists.
	 *
	 * Order is preserved (existing artists first), duplicates are dropped
	 * case-insensitively, and term IDs pass through untouched.
	 *
	 * @param array $artists Normalized artist identifiers.
	 * @param mixed $lineup  Source lineup (array of names); anything else is ignored.
	 * @return array Merged artist identifiers.
	 */
	public function mergeLineup( array $artists, $lineup ): array {
		if ( ! is_array( $lineup ) || empty( $lineup ) ) {
			return $artists;
		}

		$merged = array();
		foreach ( array_merge( $artists, $this->normalizeArtists( array_values( $lineup ) ) ) as $artist ) {
			if ( is_int( $artist ) ) {
				$merged[ 'id:' . $artist ] = $artist;
				continue;
			}
			$name = trim( (string) $artist );
			if ( '' === $name ) {
				continue;
			}
			$key = 'name:' . strtolower( $name );
			if ( ! isset( $merged[ $key ] ) ) {
				$merged[ $key ] = $name;
			}
		}

		return array_values( $merged );
	}

	/**
	 * Process venue taxonomy assignment.
	 * Engine data takes precedence over AI-provided values.
	 *
	 * @param int $post_id Post ID
	 * @param array $parameters Event parameters
	 * @param EngineData $engine Engine data helper
	 * @param array $handler_config Handler configuration with taxonomy selections
	 * @param array|null $resolution Previously resolved venue operation.
	 * @return array Assignment result.
	 */
	public function processVenue( int $post_id, array $parameters, EngineData $engine, array $handler_config = array(), ?array $resolution = null ): array {
		$resolution = $resolution ?? $this->resolveVenue( $parameters, $engine, $handler_config, $post_id );

		if ( 'clear' === $resolution['action'] ) {
			$result = wp_set_post_terms( $post_id, array(), 'venue' );
			return is_wp_error( $result )
				? array(
					'success' => false,
					'error'   => $result->get_error_message(),
				)
				: array(
					'success' => true,
					'error'   => null,
				);
		}

		if ( 'assign' !== $resolution['action'] || empty( $resolution['term_id'] ) ) {
			return array(
				'success' => true,
				'error'   => null,
				'skipped' => true,
			);
		}

		return Venue::assign_venue_to_event(
			$post_id,
			array( 'venue' => (int) $resolution['term_id'] )
		);
	}

	/**
	 * Resolve the exact venue operation once for persistence and assignment.
	 *
	 * @param array      $parameters     Event parameters.
	 * @param EngineData $engine         Engine data helper.
	 * @param array      $handler_config Handler configuration.
	 * @param int        $post_id        Event post ID for log context.
	 * A same-address match may also hand back `room`: the qualifier the
	 * incoming venue name adds to the matched term ("Outdoors"), which the
	 * upsert uses as the event room when the event has none (#4292).
	 *
	 * @return array{term_id:int, action:string, matched_via?:string, room?:string} Venue resolution.
	 */
	public function resolveVenue( array $parameters, EngineData $engine, array $handler_config = array(), int $post_id = 0 ): array {
		$explicit_term_id = $this->resolveExplicitVenueTermId( $engine, $post_id );
		if ( $explicit_term_id > 0 ) {
			return array(
				'term_id'     => $explicit_term_id,
				'action'      => 'assign',
				'matched_via' => 'explicit_term',
			);
		}

		$lookup = $this->venueLookup( $parameters, $engine, $handler_config, $post_id );
		if ( 'resolve' !== $lookup['action'] ) {
			return array(
				'term_id' => 0,
				'action'  => $lookup['action'],
			);
		}

		$venue_result = Venue_Taxonomy::find_or_create_venue( $lookup['name'], $lookup['metadata'], array( 'post_id' => $post_id ) );

		return array(
			'term_id'     => absint( $venue_result['term_id'] ?? 0 ),
			'action'      => ! empty( $venue_result['term_id'] ) ? 'assign' : 'skip',
			'matched_via' => (string) ( $venue_result['matched_via'] ?? '' ),
			'room'        => (string) ( $venue_result['room'] ?? '' ),
		);
	}

	/**
	 * Build the venue name and metadata every venue resolution uses.
	 *
	 * Shared by the persisting resolver (resolveVenue) and the read-only
	 * identity seam (EventIdentity::resolveVenue) so both see the same name,
	 * merged geography, source venue alias, and unverified-field flags.
	 *
	 * @param array      $parameters     Event parameters.
	 * @param EngineData $engine         Engine data helper.
	 * @param array      $handler_config Handler configuration.
	 * @param int        $post_id        Event post ID for log context.
	 * @param bool       $log            Whether to log the artist-name collision.
	 * @return array{action:string, name:string, metadata:array} `resolve`, `clear`, or `skip`.
	 */
	public function venueLookup( array $parameters, EngineData $engine, array $handler_config = array(), int $post_id = 0, bool $log = true ): array {
		$venue_name = VenueParameterProvider::resolveField( 'venue', $parameters, $engine->all() );

		if ( empty( $venue_name ) ) {
			$venue_context = $engine->get( 'venue_context' );
			if ( is_array( $venue_context ) && ! empty( $venue_context['name'] ) ) {
				$venue_name = $venue_context['name'];
			}
		}

		if ( empty( $venue_name ) ) {
			return array(
				'action'   => 'clear',
				'name'     => '',
				'metadata' => array(),
			);
		}

		if ( $this->isVenueNameMatchingArtist( $venue_name, $handler_config ) ) {
			if ( $log ) {
				do_action(
					'datamachine_log',
					'warning',
					'Venue candidate matches pre-selected artist name; leaving venue unassigned',
					array(
						'post_id'     => $post_id,
						'venue_name'  => $venue_name,
						'artist_name' => $this->getPreSelectedArtistName( $handler_config ),
					)
				);
			}
			return array(
				'action'   => 'skip',
				'name'     => (string) $venue_name,
				'metadata' => array(),
			);
		}

		// Scraper data wins when it found a value; an empty scraper field must
		// not erase what the AI step supplied (#782).
		$merged_params  = VenueParameterProvider::mergeEngineOverParameters( $parameters, $engine->all() );
		$venue_metadata = VenueParameterProvider::extractFromParameters( $merged_params );
		$venue_metadata = $this->withVenueSourceIdentity( $venue_metadata, $engine );
		$venue_metadata = $this->withUnverifiedLocationFields( $venue_metadata, $engine );

		return array(
			'action'   => 'resolve',
			'name'     => (string) $venue_name,
			'metadata' => $venue_metadata,
		);
	}

	/**
	 * Venue term a human explicitly chose for this event, if any.
	 *
	 * A caller that already knows the exact venue (for example a submission
	 * form where the submitter picked an existing venue, or a flow pinned to
	 * one venue) seeds `venue_term_id` into engine data. That choice is
	 * authoritative: the term is assigned as-is and name/address resolution,
	 * which can be thrown off by a typo or an AI rewrite, never runs. See
	 * EventIdentity::explicitVenueTermId().
	 *
	 * @param EngineData $engine  Engine data helper.
	 * @param int        $post_id Event post ID for log context.
	 * @return int Venue term ID, or 0 when none was chosen or it is invalid.
	 */
	private function resolveExplicitVenueTermId( EngineData $engine, int $post_id ): int {
		return EventIdentity::explicitVenueTermId( $engine, $post_id );
	}

	/**
	 * Process promoter taxonomy assignment.
	 * Engine data takes precedence over AI-provided values.
	 * Maps to Schema.org "organizer" property.
	 *
	 * @param int $post_id Post ID
	 * @param array $parameters Event parameters
	 * @param EngineData $engine Engine data helper
	 * @param array $handler_config Handler configuration
	 */
	public function processPromoter( int $post_id, array $parameters, EngineData $engine, array $handler_config = array() ): void {
		// Ability-only flag: explicit organizer bypasses the selection gate (#849).
		if ( ! empty( $handler_config['promoter_explicit_organizer'] ) ) {
			$this->assignPromoterFromOrganizer( $post_id, $engine, $parameters );
			return;
		}

		$selection = $this->getPromoterSelection( $handler_config );

		if ( 'skip' === $selection ) {
			return;
		}

		if ( $this->isPromoterTermSelection( $selection ) ) {
			$this->assignConfiguredPromoter( $post_id, (int) $selection );
			return;
		}

		if ( ! $this->isPromoterAiSelection( $selection ) ) {
			return;
		}

		$this->assignPromoterFromOrganizer( $post_id, $engine, $parameters );
	}

	/**
	 * Create or find the promoter term for organizer data and assign it.
	 *
	 * Maps the Schema.org "organizer" fields to the promoter taxonomy.
	 * Shared by the explicit caller-supplied path and the AI_DECIDES
	 * selection mode.
	 *
	 * @param int        $post_id    Post ID.
	 * @param EngineData $engine     Engine data helper.
	 * @param array      $parameters Event parameters.
	 */
	private function assignPromoterFromOrganizer( int $post_id, EngineData $engine, array $parameters ): void {
		// Organizer field name maps to promoter taxonomy
		$promoter_name = $engine->get( 'organizer' ) ?? $parameters['organizer'] ?? '';

		if ( empty( $promoter_name ) ) {
			return;
		}

		$promoter_metadata = array(
			'url'  => $engine->get( 'organizerUrl' ) ?? $parameters['organizerUrl'] ?? '',
			'type' => $engine->get( 'organizerType' ) ?? $parameters['organizerType'] ?? 'Organization',
		);

		$promoter_result = Promoter_Taxonomy::find_or_create_promoter( $promoter_name, $promoter_metadata );

		if ( $promoter_result['term_id'] ) {
			Promoter::assign_promoter_to_event(
				$post_id,
				array(
					'promoter' => $promoter_result['term_id'],
				)
			);
		}
	}

	/**
	 * Attach the import's source venue identity for alias resolution (#878).
	 *
	 * Only engine data carries it; the AI step cannot supply one.
	 *
	 * @param array      $venue_metadata Venue metadata for find_or_create_venue().
	 * @param EngineData $engine         Engine data.
	 * @return array
	 */
	private function withVenueSourceIdentity( array $venue_metadata, EngineData $engine ): array {
		$identity = trim( (string) ( $engine->get( VenueSourceAliases::EVENT_FIELD ) ?? '' ) );
		if ( '' !== $identity ) {
			$venue_metadata['source_identity'] = $identity;
		}

		return $venue_metadata;
	}

	/**
	 * Flag location fields the import source did not supply.
	 *
	 * A structured feed that omits a venue's street (Dice.fm sends none for
	 * many London rooms) leaves the AI step free to fill venueAddress, and it
	 * guesses: one invented street ended up on Rough Trade East, Colours
	 * Hoxton and Morocco Bound at once. A guessed street must not split a
	 * venue on a "different street" conflict, nor attach an event to another
	 * venue that happens to own that street. A value is source-verified only
	 * when it equals what the import's engine data carried.
	 *
	 * @param array      $venue_metadata Venue metadata for find_or_create_venue().
	 * @param EngineData $engine         Engine data.
	 * @return array
	 */
	private function withUnverifiedLocationFields( array $venue_metadata, EngineData $engine ): array {
		$fields = array(
			'address' => 'venueAddress',
			'city'    => 'venueCity',
			'state'   => 'venueState',
			'country' => 'venueCountry',
		);

		$unverified = array();
		foreach ( $fields as $field => $engine_key ) {
			$value = trim( html_entity_decode( (string) ( $venue_metadata[ $field ] ?? '' ), ENT_QUOTES ) );
			if ( '' === $value ) {
				continue;
			}
			$source_value = trim( html_entity_decode( (string) ( $engine->get( $engine_key ) ?? '' ), ENT_QUOTES ) );
			if ( $value !== $source_value ) {
				$unverified[] = $field;
			}
		}

		if ( ! empty( $unverified ) ) {
			$venue_metadata[ Venue_Taxonomy::UNVERIFIED_FIELDS_KEY ] = $unverified;
		}

		return $venue_metadata;
	}

	/**
	 * Custom taxonomy handler for venue
	 *
	 * @param int $post_id Post ID
	 * @param array $parameters Event parameters
	 * @param array $handler_config Handler configuration
	 * @param mixed $engine_context Engine context (EngineData|array|null)
	 * @return array|null Assignment result
	 */
	public function assignVenueTaxonomy( int $post_id, array $parameters, array $handler_config, $engine_context = null ): ?array {
		$engine     = $this->resolveEngineContext( $engine_context, $parameters );
		$venue_name = $parameters['venue'] ?? $engine->get( 'venue' ) ?? '';

		if ( empty( $venue_name ) ) {
			return null;
		}

		if ( $this->isVenueNameMatchingArtist( $venue_name, $handler_config ) ) {
			do_action(
				'datamachine_log',
				'warning',
				'Venue candidate matches pre-selected artist name; leaving venue unassigned',
				array(
					'post_id'     => $post_id,
					'venue_name'  => $venue_name,
					'artist_name' => $this->getPreSelectedArtistName( $handler_config ),
				)
			);
			return null;
		}

		$website       = $this->getParameterValue( $parameters, 'venueWebsite' ) ?: ( $engine->get( 'venueWebsite' ) ?? '' );
		$ticketing_url = $this->getParameterValue( $parameters, 'venueTicketingUrl' ) ?: ( $engine->get( 'venueTicketingUrl' ) ?? '' );
		if ( \DataMachineEvents\Core\VenueService::is_ticketing_url( $website ) ) {
			$ticketing_url = $ticketing_url ?: $website;
			$website       = '';
		}

		$venue_metadata = array(
			'address'       => $this->getParameterValue( $parameters, 'venueAddress' ) ?: ( $engine->get( 'venueAddress' ) ?? '' ),
			'city'          => $this->getParameterValue( $parameters, 'venueCity' ) ?: ( $engine->get( 'venueCity' ) ?? '' ),
			'state'         => $this->getParameterValue( $parameters, 'venueState' ) ?: ( $engine->get( 'venueState' ) ?? '' ),
			'zip'           => $this->getParameterValue( $parameters, 'venueZip' ) ?: ( $engine->get( 'venueZip' ) ?? '' ),
			'country'       => $this->getParameterValue( $parameters, 'venueCountry' ) ?: ( $engine->get( 'venueCountry' ) ?? '' ),
			'phone'         => $this->getParameterValue( $parameters, 'venuePhone' ) ?: ( $engine->get( 'venuePhone' ) ?? '' ),
			'website'       => $website,
			'ticketing_url' => $ticketing_url,
			'coordinates'   => $this->getParameterValue( $parameters, 'venueCoordinates' ) ?: ( $engine->get( 'venueCoordinates' ) ?? '' ),
			'capacity'      => $this->getParameterValue( $parameters, 'venueCapacity' ) ?: ( $engine->get( 'venueCapacity' ) ?? '' ),
		);
		$venue_metadata = $this->withVenueSourceIdentity( $venue_metadata, $engine );
		$venue_metadata = $this->withUnverifiedLocationFields( $venue_metadata, $engine );

		$venue_result = Venue_Taxonomy::find_or_create_venue( $venue_name, $venue_metadata, array( 'post_id' => $post_id ) );

		if ( ! empty( $venue_result['term_id'] ) ) {
			$assignment_result = Venue::assign_venue_to_event( $post_id, array( 'venue' => $venue_result['term_id'] ) );

			if ( ! empty( $assignment_result ) ) {
				return array(
					'success'   => true,
					'taxonomy'  => 'venue',
					'term_id'   => $venue_result['term_id'],
					'term_name' => $venue_name,
					'source'    => 'event_venue_handler',
				);
			}

			return array(
				'success' => false,
				'error'   => 'Failed to assign venue term',
			);
		}

		return array(
			'success' => false,
			'error'   => 'Failed to create or find venue',
		);
	}

	/**
	 * Custom taxonomy handler for promoter
	 * Maps Schema.org "organizer" field to promoter taxonomy
	 *
	 * @param int $post_id Post ID
	 * @param array $parameters Event parameters
	 * @param array $handler_config Handler configuration
	 * @param mixed $engine_context Engine context (EngineData|array|null)
	 * @return array|null Assignment result
	 */
	public function assignPromoterTaxonomy( int $post_id, array $parameters, array $handler_config, $engine_context = null ): ?array {
		$selection = $this->getPromoterSelection( $handler_config );

		if ( 'skip' === $selection ) {
			return null;
		}

		if ( $this->isPromoterTermSelection( $selection ) ) {
			$result = $this->assignConfiguredPromoter( $post_id, (int) $selection );
			if ( $result ) {
				return $result;
			}
			return array(
				'success' => false,
				'error'   => 'Failed to assign configured promoter',
			);
		}

		if ( ! $this->isPromoterAiSelection( $selection ) ) {
			return null;
		}

		$engine        = $this->resolveEngineContext( $engine_context, $parameters );
		$promoter_name = $parameters['organizer'] ?? $engine->get( 'organizer' ) ?? '';

		if ( empty( $promoter_name ) ) {
			return null;
		}

		$promoter_metadata = array(
			'url'  => $this->getParameterValue( $parameters, 'organizerUrl' ) ?: ( $engine->get( 'organizerUrl' ) ?? '' ),
			'type' => $this->getParameterValue( $parameters, 'organizerType' ) ?: ( $engine->get( 'organizerType' ) ?? 'Organization' ),
		);

		$promoter_result = Promoter_Taxonomy::find_or_create_promoter( $promoter_name, $promoter_metadata );

		if ( ! empty( $promoter_result['term_id'] ) ) {
			$assignment_result = Promoter::assign_promoter_to_event( $post_id, array( 'promoter' => $promoter_result['term_id'] ) );

			if ( ! empty( $assignment_result ) ) {
				return array(
					'success'   => true,
					'taxonomy'  => 'promoter',
					'term_id'   => $promoter_result['term_id'],
					'term_name' => $promoter_name,
					'source'    => 'event_promoter_handler',
				);
			}

			return array(
				'success' => false,
				'error'   => 'Failed to assign promoter term',
			);
		}

		return array(
			'success' => false,
			'error'   => 'Failed to create or find promoter',
		);
	}

	/**
	 * Process the closed-vocabulary `event_type` taxonomy assignment.
	 *
	 * The canonical `eventType` field carried by an upsert (from the AI tool,
	 * an extractor, or a direct ability caller) is resolved against the
	 * `event_type` vocabulary and assigned as an existing term. Unrecognized
	 * values never create a term — they resolve to the vocabulary's declared
	 * default. See data-machine-events#761.
	 *
	 * @param int        $post_id    Event post ID.
	 * @param array      $parameters Event parameters.
	 * @param EngineData $engine     Engine data helper.
	 * @return bool True when this method owned the assignment (the generic
	 *              taxonomy pass should skip `event_type`); false otherwise.
	 */
	public function processEventType( int $post_id, array $parameters, EngineData $engine ): bool {
		if ( ! taxonomy_exists( Event_Type_Taxonomy::TAXONOMY ) ) {
			return false;
		}

		$value = $parameters['eventType'] ?? $engine->get( 'eventType' ) ?? '';
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
			// Nothing declared for this event — leave whatever the generic
			// taxonomy pass (or a previous assignment) decided in place.
			return false;
		}

		$term_id = Event_Type_Taxonomy::resolve_term_id( $value );
		if ( $term_id <= 0 ) {
			return false;
		}

		$result = wp_set_object_terms( $post_id, array( $term_id ), Event_Type_Taxonomy::TAXONOMY );
		if ( is_wp_error( $result ) ) {
			do_action(
				'datamachine_log',
				'warning',
				'Event type assignment failed',
				array(
					'post_id' => $post_id,
					'term_id' => $term_id,
					'error'   => $result->get_error_message(),
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Process location taxonomy assignment for an event.
	 *
	 * City `location` pipelines fetch events within a discovery radius (e.g. a
	 * 50-mile Ticketmaster/Dice sweep) but, when location is PRE_SELECTED, the
	 * generic taxonomy pass stamps EVERY fetched event with the pipeline's
	 * single city term — so a city archive absorbs the whole surrounding metro.
	 * A Galveston-centered sweep tagged Houston, Sugar Land, Dallas, and even
	 * Reno events as "Galveston". See data-machine-events#379.
	 *
	 * This intercepts the PRE_SELECTED location path and derives the term from
	 * the event's actual venue city instead of the ingest center. When the
	 * venue city resolves to a location term, that term wins. When it cannot be
	 * resolved, the pipeline's configured term is kept as a conservative
	 * fallback so the event stays discoverable by location. AI_DECIDES and SKIP
	 * modes are left to the generic taxonomy pass (this returns false to signal
	 * "not handled here").
	 *
	 * @param int $post_id Post ID.
	 * @param array $parameters Event parameters.
	 * @param EngineData $engine Engine data helper.
	 * @param array $handler_config Handler configuration.
	 * @return bool True when location was assigned here (caller should skip the
	 *              generic pass for location); false when left to the generic pass.
	 */
	public function processLocation( int $post_id, array $parameters, EngineData $engine, array $handler_config = array() ): bool {
		$selection = (string) ( $handler_config['taxonomy_location_selection'] ?? 'skip' );

		// Only intercept PRE_SELECTED. AI_DECIDES is handled by the generic
		// taxonomy pass (the AI picks from event data); SKIP needs no work.
		if ( ! SelectionMode::isPreSelected( $selection ) ) {
			return false;
		}

		if ( ! taxonomy_exists( 'location' ) ) {
			return false;
		}

		// Resolve the pipeline-configured ingest-center term as the fallback.
		$fallback_term_id = $this->resolveLocationSelectionTermId( $selection );

		// Determine the event's actual venue city/state.
		$venue_location = $this->getVenueLocationContext( $post_id, $parameters, $engine );

		/**
		 * Resolve the event location term from the venue's city.
		 *
		 * Lets a consumer layer that owns market knowledge (e.g. suburb→market
		 * rollups like Cambridge→Boston, or state-abbreviation disambiguation)
		 * supply a richer resolver than the substrate's generic city-name match.
		 * Returning a WP_Term overrides the default resolution; returning null
		 * lets the substrate fall back to its own name match, then to the
		 * pipeline's configured term.
		 *
		 * @param \WP_Term|null $term    Resolved term so far (null by default).
		 * @param string        $city    Venue city.
		 * @param string        $state   Venue state (abbreviation or full name).
		 * @param string        $zip     Venue zip code.
		 * @param int           $post_id Event post ID.
		 */
		$resolved = apply_filters( 'data_machine_events_resolve_event_location_term', null, $venue_location['city'], $venue_location['state'], $venue_location['zip'], $post_id );

		if ( ! $resolved instanceof \WP_Term ) {
			$resolved = $this->resolveLocationTermForVenueCity( $venue_location['city'], $venue_location['state'] );
		}

		$term_id = $resolved instanceof \WP_Term ? (int) $resolved->term_id : $fallback_term_id;

		if ( $term_id <= 0 ) {
			// Neither the venue city nor the pipeline selection resolved to a
			// usable term — nothing to assign. Still report handled so the
			// generic pass does not re-stamp a dead selection value.
			return true;
		}

		$result = wp_set_object_terms( $post_id, array( $term_id ), 'location' );

		if ( is_wp_error( $result ) ) {
			do_action(
				'datamachine_log',
				'warning',
				'Event location assignment failed',
				array(
					'post_id' => $post_id,
					'term_id' => $term_id,
					'error'   => $result->get_error_message(),
				)
			);
		} elseif ( $resolved instanceof \WP_Term && $fallback_term_id > 0 && (int) $resolved->term_id !== $fallback_term_id ) {
			// Log when the venue city overrode the pipeline-center term — the
			// exact metro-sweep mis-tag this method exists to correct.
			do_action(
				'datamachine_log',
				'info',
				'Event location derived from venue city (overrode pipeline center)',
				array(
					'post_id'          => $post_id,
					'venue_city'       => $venue_location['city'],
					'assigned_term'    => $resolved->name,
					'pipeline_term_id' => $fallback_term_id,
				)
			);
		}

		return true;
	}

	/**
	 * Resolve a PRE_SELECTED location selection to a term ID.
	 *
	 * @param string $selection Term ID, name, or slug.
	 * @return int Term ID, or 0 when unresolvable.
	 */
	private function resolveLocationSelectionTermId( string $selection ): int {
		if ( is_numeric( $selection ) ) {
			$term = get_term( (int) $selection, 'location' );
			return $term instanceof \WP_Term ? (int) $term->term_id : 0;
		}

		$term = get_term_by( 'name', $selection, 'location' );
		if ( ! $term ) {
			$term = get_term_by( 'slug', $selection, 'location' );
		}

		return $term instanceof \WP_Term ? (int) $term->term_id : 0;
	}

	/**
	 * Gather the venue city/state/zip for an event.
	 *
	 * Reads from the venue term attached to the post (canonical, set earlier
	 * in the upsert pass by processVenue), falling back to the engine/parameter
	 * values when the venue term carries no city meta.
	 *
	 * @param int $post_id Post ID.
	 * @param array $parameters Event parameters.
	 * @param EngineData $engine Engine data helper.
	 * @return array{city:string, state:string, zip:string}
	 */
	private function getVenueLocationContext( int $post_id, array $parameters, EngineData $engine ): array {
		$venue_terms = wp_get_object_terms( $post_id, 'venue' );

		if ( ! is_wp_error( $venue_terms ) && ! empty( $venue_terms ) ) {
			$venue = $venue_terms[0];
			$city  = trim( (string) get_term_meta( $venue->term_id, '_venue_city', true ) );

			if ( '' !== $city ) {
				return array(
					'city'  => $city,
					'state' => trim( (string) get_term_meta( $venue->term_id, '_venue_state', true ) ),
					'zip'   => trim( (string) get_term_meta( $venue->term_id, '_venue_zip', true ) ),
				);
			}
		}

		return array(
			'city'  => trim( VenueParameterProvider::resolveField( 'venueCity', $parameters, $engine->all() ) ),
			'state' => trim( VenueParameterProvider::resolveField( 'venueState', $parameters, $engine->all() ) ),
			'zip'   => trim( VenueParameterProvider::resolveField( 'venueZip', $parameters, $engine->all() ) ),
		);
	}

	/**
	 * Resolve a city name to a `location` taxonomy term.
	 *
	 * Generic, consumer-agnostic resolution: exact (case-insensitive) city-name
	 * match, with best-effort state disambiguation when multiple location terms
	 * share a city name (e.g. Portland, OR vs Portland, ME — location is
	 * hierarchical Country > State > City). No market mapping (suburb→city
	 * rollups like Cambridge→Boston live in the consumer layer via the
	 * data_machine_events_resolve_event_location_term filter).
	 *
	 * @param string $city  Venue city.
	 * @param string $state Venue state (abbreviation or full name).
	 * @return \WP_Term|null Resolved term, or null when unresolved.
	 */
	private function resolveLocationTermForVenueCity( string $city, string $state ): ?\WP_Term {
		$city = trim( $city );
		if ( '' === $city ) {
			return null;
		}

		$matches = $this->getLocationTermsByName()[ strtolower( $city ) ] ?? array();

		if ( 1 === count( $matches ) ) {
			return reset( $matches );
		}

		if ( count( $matches ) > 1 ) {
			return $this->disambiguateLocationByState( $matches, $state );
		}

		return null;
	}

	/**
	 * Get all location terms grouped by lowercased name (request-cached).
	 *
	 * @return array<string, array<int, \WP_Term>>
	 */
	private function getLocationTermsByName(): array {
		static $by_name = null;

		if ( null !== $by_name ) {
			return $by_name;
		}

		$by_name = array();

		if ( ! taxonomy_exists( 'location' ) ) {
			return $by_name;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'location',
				'hide_empty' => false,
				'number'     => 0,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return $by_name;
		}

		foreach ( $terms as $term ) {
			$key = strtolower( $term->name );
			if ( ! isset( $by_name[ $key ] ) ) {
				$by_name[ $key ] = array();
			}
			$by_name[ $key ][] = $term;
		}

		return $by_name;
	}

	/**
	 * Disambiguate same-named location terms using the venue's state.
	 *
	 * Location terms are hierarchical (Country > State > City). Compares the
	 * venue's state against each candidate's parent (state-level) term name,
	 * case-insensitively. Best-effort: state-abbreviation → full-name mapping
	 * (e.g. "SC" → "South Carolina") is intentionally NOT owned by this
	 * substrate layer — consumers with locale knowledge should hook
	 * data_machine_events_resolve_event_location_term for robust disambiguation.
	 *
	 * @param array<int, \WP_Term> $matches Location terms sharing a city name.
	 * @param string               $state   Venue state.
	 * @return \WP_Term|null Matched term, or null when state doesn't resolve it.
	 */
	private function disambiguateLocationByState( array $matches, string $state ): ?\WP_Term {
		$state = trim( $state );
		if ( '' === $state ) {
			return null;
		}

		$state_lower = strtolower( $state );

		foreach ( $matches as $match ) {
			if ( $match->parent <= 0 ) {
				continue;
			}

			$parent = get_term( $match->parent, 'location' );
			if ( ! $parent instanceof \WP_Term ) {
				continue;
			}

			if ( strtolower( $parent->name ) === $state_lower ) {
				return $match;
			}
		}

		return null;
	}

	/**
	 * Resolve the pre-selected artist term name from handler config, if any.
	 *
	 * Only returns a name when `taxonomy_artist_selection` is a pre-selected
	 * value (numeric term ID, term name, or slug). AI_DECIDES or SKIP modes
	 * return null so the guardrail does not apply.
	 *
	 * @param array $handler_config Handler configuration with taxonomy selections.
	 * @return string|null Artist term name, or null if not pre-selected / not found.
	 */
	private function getPreSelectedArtistName( array $handler_config ): ?string {
		$selection = $handler_config['taxonomy_artist_selection'] ?? 'skip';

		if ( ! SelectionMode::isPreSelected( $selection ) ) {
			return null;
		}

		$term = null;
		if ( is_numeric( $selection ) ) {
			$term = get_term( (int) $selection, 'artist' );
		} else {
			$term = get_term_by( 'name', $selection, 'artist' );
			if ( ! $term ) {
				$term = get_term_by( 'slug', $selection, 'artist' );
			}
		}

		if ( ! $term || is_wp_error( $term ) ) {
			return null;
		}

		return $term->name;
	}

	/**
	 * Check whether a venue candidate matches the pre-selected artist name.
	 *
	 * Uses the same normalization as the venue matcher so variants like
	 * "The X" / "X" or punctuation differences are caught. When the artist
	 * is not pre-selected, this always returns false.
	 *
	 * @param string $venue_name Venue candidate name.
	 * @param array  $handler_config Handler configuration with taxonomy selections.
	 * @return bool True when the venue candidate matches the pre-selected artist.
	 */
	private function isVenueNameMatchingArtist( string $venue_name, array $handler_config ): bool {
		$artist_name = $this->getPreSelectedArtistName( $handler_config );

		if ( empty( $artist_name ) || empty( $venue_name ) ) {
			return false;
		}

		$normalized_venue  = Venue_Taxonomy::normalize_venue_name_for_matching( $venue_name );
		$normalized_artist = Venue_Taxonomy::normalize_venue_name_for_matching( $artist_name );

		if ( empty( $normalized_venue ) || empty( $normalized_artist ) ) {
			return false;
		}

		return $normalized_venue === $normalized_artist;
	}

	private function getPromoterSelection( array $handler_config ): string {
		$selection = $handler_config['taxonomy_promoter_selection'] ?? 'skip';
		if ( is_numeric( $selection ) ) {
			return (string) absint( $selection );
		}
		return $selection;
	}

	private function isPromoterTermSelection( string $selection ): bool {
		return is_numeric( $selection ) && (int) $selection > 0;
	}

	private function isPromoterAiSelection( string $selection ): bool {
		return 'ai_decides' === $selection;
	}

	private function assignConfiguredPromoter( int $post_id, int $term_id ): ?array {
		if ( $term_id <= 0 ) {
			return null;
		}

		if ( ! term_exists( $term_id, 'promoter' ) ) {
			return null;
		}

		$assignment_result = Promoter::assign_promoter_to_event( $post_id, array( 'promoter' => $term_id ) );

		if ( ! empty( $assignment_result ) ) {
			$term      = get_term( $term_id, 'promoter' );
			$term_name = ( ! is_wp_error( $term ) && $term ) ? $term->name : '';

			return array(
				'success'   => true,
				'taxonomy'  => 'promoter',
				'term_id'   => $term_id,
				'term_name' => $term_name,
				'source'    => 'event_promoter_handler',
			);
		}

		return null;
	}

	/**
	 * Get parameter value (camelCase only)
	 *
	 * @param array $parameters Parameters array
	 * @param string $camelKey CamelCase parameter key
	 * @return string Parameter value or empty string
	 */
	private function getParameterValue( array $parameters, string $camelKey ): string {
		if ( ! empty( $parameters[ $camelKey ] ) ) {
			return (string) $parameters[ $camelKey ];
		}
		return '';
	}

	/**
	 * Normalize arbitrary engine context input into an EngineData instance.
	 *
	 * @param mixed $engine_context Engine context (EngineData|array|null)
	 * @param array $parameters Parameters array
	 * @return EngineData EngineData instance
	 */
	private function resolveEngineContext( $engine_context = null, array $parameters = array() ): EngineData {
		if ( $engine_context instanceof EngineData ) {
			return $engine_context;
		}

		$job_id = (int) ( $parameters['job_id'] ?? null );

		if ( null === $engine_context ) {
			$engine_context = $parameters['engine'] ?? ( $parameters['engine_data'] ?? array() );
		}

		if ( $engine_context instanceof EngineData ) {
			return $engine_context;
		}

		if ( ! is_array( $engine_context ) ) {
			$engine_context = is_string( $engine_context ) ? array( 'image_url' => $engine_context ) : array();
		}

		return new EngineData( $engine_context, $job_id );
	}

	/**
	 * Artist term IDs in stored billing order.
	 *
	 * When `artist` is registered with core `'sort' => true`, non-append
	 * wp_set_object_terms() persists term_relationships.term_order. Ordered
	 * terms lead; terms without an order (0: appended or legacy) follow.
	 *
	 * @param int $post_id Event post ID.
	 * @return array{ids: int[], ordered: bool} Term IDs, and whether any stored order exists.
	 */
	public function orderedArtistIds( int $post_id ): array {
		global $wpdb;

		if ( ! taxonomy_exists( 'artist' ) ) {
			return array(
				'ids'     => array(),
				'ordered' => false,
			);
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- term_order is not exposed by the term APIs and must be read fresh during the upsert.
			$wpdb->prepare(
				"SELECT tt.term_id, tr.term_order FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s",
				$post_id,
				'artist'
			)
		);

		// Sort in PHP: ordered terms (term_order > 0) ascending, then unordered
		// ones by term ID, so the result is deterministic on every DB engine.
		$rows = array_map(
			static fn( $row ) => array(
				'id'    => (int) $row->term_id,
				'order' => (int) $row->term_order,
			),
			(array) $rows
		);
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$order_a = $a['order'] > 0 ? $a['order'] : PHP_INT_MAX;
				$order_b = $b['order'] > 0 ? $b['order'] : PHP_INT_MAX;
				return array( $order_a, $a['id'] ) <=> array( $order_b, $b['id'] );
			}
		);

		$ids     = array_column( $rows, 'id' );
		$ordered = false;
		foreach ( $rows as $row ) {
			$ordered = $ordered || $row['order'] > 0;
		}

		return array(
			'ids'     => $ids,
			'ordered' => $ordered,
		);
	}

	/**
	 * Persist artist billing order with one non-append set.
	 *
	 * Groups are concatenated in priority order and de-duplicated; any artist
	 * still attached but not listed is kept at the end, so no artist is ever
	 * removed. A no-op unless `artist` is sort-enabled.
	 *
	 * @param int   $post_id Event post ID.
	 * @param int[] ...$groups Term ID lists in priority order.
	 * @return \WP_Error|null Error from core, or null.
	 */
	public function persistArtistOrder( int $post_id, array ...$groups ): ?\WP_Error {
		$taxonomy = get_taxonomy( 'artist' );
		if ( ! $taxonomy || empty( $taxonomy->sort ) ) {
			return null;
		}

		$groups[] = $this->orderedArtistIds( $post_id )['ids'];
		$ordered  = array();
		foreach ( $groups as $group ) {
			foreach ( $group as $term_id ) {
				$term_id = (int) $term_id;
				if ( $term_id > 0 && ! in_array( $term_id, $ordered, true ) ) {
					$ordered[] = $term_id;
				}
			}
		}
		if ( empty( $ordered ) ) {
			return null;
		}

		$result = wp_set_object_terms( $post_id, $ordered, 'artist', false );
		return is_wp_error( $result ) ? $result : null;
	}
}
