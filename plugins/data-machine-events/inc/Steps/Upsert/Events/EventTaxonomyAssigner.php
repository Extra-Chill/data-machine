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
use DataMachine\Core\WordPress\TermAliases;
use DataMachineEvents\Steps\Upsert\Events\Venue;
use DataMachineEvents\Steps\Upsert\Events\Promoter;
use DataMachineEvents\Core\VenueParameterProvider;
use DataMachineEvents\Core\Promoter_Taxonomy;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\ArtistTermMatcher;
use DataMachineEvents\Core\EventPerformers;
use DataMachineEvents\Core\JoinedPerformerBilling;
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
	 * Normalize performer identifiers before lookup or creation.
	 *
	 * Explicit term IDs are preserved, including in merged lineups.
	 *
	 * A string is treated as a billing and checked for a whole-name alias before
	 * splitting. Array elements are already individual performers and are not split.
	 *
	 * Recorded aliases win before `data_machine_events_normalize_performer_name`
	 * or variant matching can change the name. A name with no exact term that matches
	 * an existing performer term by case, entities, or parenthetical alias
	 * ("Prince Quail" vs "Claire Solomon (Prince Quail)") resolves to that
	 * term's ID, so no duplicate is created (see ArtistTermMatcher). So does a name
	 * that differs only by "&"/"+"/"and" or by apostrophe or dash style.
	 *
	 * @param string|array $performers Performer names or term IDs.
	 * @return array Normalized performer identifiers.
	 */
	public function normalizePerformers( $performers ): array {
		$performers = is_array( $performers ) ? $performers : $this->splitPerformers( (string) $performers );
		$taxonomy   = EventPerformers::taxonomy();

		return array_map(
			static function ( $performer ) use ( $taxonomy ) {
				if ( is_int( $performer ) ) {
					return $performer;
				}

				$alias = self::findPerformerAlias( (string) $performer, $taxonomy );
				if ( $alias ) {
					return (int) $alias->term_id;
				}

				$name = sanitize_text_field( TextNormalization::decode_entities( (string) $performer ) );
				$name = sanitize_text_field( EventPerformers::normalizeName( $name, $taxonomy ) );

				$variant_id = ArtistTermMatcher::findVariantTermId( $name );
				if ( $variant_id > 0 ) {
					return $variant_id;
				}

				$name     = ArtistTermMatcher::stripCredit( $name );
				$resolved = '' !== $taxonomy && self::canResolveSpelling() ? TaxonomyHandler::resolveSpelling( $name, $taxonomy ) : array();
				return ! is_wp_error( $resolved ) && ! empty( $resolved['spelling_used'] ) ? (int) $resolved['term_id'] : $name;
			},
			$performers
		);
	}

	/**
	 * Resolve a whole-billing alias, otherwise split into performer names.
	 *
	 * Delegates unaliased bills to EventPerformers::split(): `,`, `|`, and `;` by default, plus any
	 * vertical separators added via `data_machine_events_split_performers`.
	 *
	 * @param string $billing Billing string, e.g. "A | B; C".
	 * @param array  $other_performers Names and IDs already supplied for this event.
	 * @return array<int, string|int> Performer names or the recorded target ID.
	 */
	public function splitPerformers( string $billing, array $other_performers = array() ): array {
		$taxonomy = EventPerformers::taxonomy();
		$alias    = self::findPerformerAlias( $billing, $taxonomy );
		if ( $alias ) {
			return array( (int) $alias->term_id );
		}
		// Test the whole string before splitting can produce stray fragments.
		if ( JoinedPerformerBilling::isRedundant( $billing, JoinedPerformerBilling::nameKeys( $other_performers, $taxonomy ) ) ) {
			return array();
		}
		return EventPerformers::split( $billing );
	}

	/** Older core versions do not match spelling variants. */
	private static function canResolveSpelling(): bool {
		// @phpstan-ignore function.alreadyNarrowedType (Monorepo analysis sees current core, but events can run with older core.)
		return method_exists( TaxonomyHandler::class, 'resolveSpelling' );
	}

	/**
	 * Resolve or create performer terms one by one, so two spellings of a new name share a term.
	 *
	 * Term IDs pass through. So do numeric names ("311"), which would resolve as IDs.
	 *
	 * @param array $performers Performer names or term IDs.
	 * @return array|\WP_Error Identifiers for wp_set_object_terms(), or the first error.
	 */
	public function resolvePerformerTerms( array $performers ): array|\WP_Error {
		if ( ! self::canResolveSpelling() ) {
			return $performers;
		}

		$taxonomy = EventPerformers::taxonomy();
		$terms    = array();
		foreach ( $performers as $performer ) {
			if ( is_numeric( $performer ) || '' === trim( (string) $performer ) ) {
				$terms[] = $performer;
				continue;
			}
			$resolved = TaxonomyHandler::resolveSpelling( (string) $performer, $taxonomy, true );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$terms[] = (int) $resolved['term_id'];
		}
		return $terms;
	}

	private static function findPerformerAlias( string $name, string $taxonomy ): ?\WP_Term {
		// Older core versions do not provide curated aliases.
		return '' !== $taxonomy && class_exists( TermAliases::class ) ? TermAliases::find( $name, $taxonomy ) : null;
	}

	/**
	 * Assign every billed performer to an event, merged with any pre-selection.
	 *
	 * The payload performers are assigned whatever the flow's performer
	 * selection is, including unset or `skip`: a billed performer is always a
	 * performer of the event. A pre-selected term (ID, name, or slug) is added
	 * on top. Core resolves IDs and aliases before literal names and slugs.
	 * Without performers or pre-selection the existing terms are left untouched.
	 * Nothing is assigned when no performer taxonomy resolves.
	 *
	 * @param int             $post_id          Event post ID.
	 * @param array           $performers       Normalized performer names or term IDs.
	 * @param mixed           $selection        Flow `taxonomy_{performer_taxonomy}_selection` value.
	 * @param TaxonomyHandler $taxonomy_handler Core taxonomy handler.
	 * @return array|null Assignment result, or null when nothing was assigned.
	 */
	public function assignPerformers( int $post_id, array $performers, $selection, TaxonomyHandler $taxonomy_handler ): ?array {
		$taxonomy  = EventPerformers::taxonomy();
		$post_type = get_post_type( $post_id );
		if ( '' === $taxonomy || ! $post_type || ! is_object_in_taxonomy( $post_type, $taxonomy ) ) {
			return null;
		}

		$performers = array_values( array_filter( $performers, static fn( $performer ) => is_int( $performer ) || '' !== trim( (string) $performer ) ) );
		$result     = null;
		if ( ! empty( $performers ) ) {
			$result = $taxonomy_handler->assignTaxonomy( $post_id, $taxonomy, $performers, true );
		}

		if ( null !== $result ) {
			// Resolved IDs alone do not prove that every billed name was accepted.
			$result['complete_bill'] = ! empty( $result['success'] ) && empty( $result['errors'] )
				&& ( $result['terms'] ?? null ) === $performers && count( $performers ) === count( $result['term_ids'] ?? array() );
		}
		if ( ! SelectionMode::isPreSelected( $selection ) ) {
			return $result;
		}

		$term = $this->resolvePerformerSelectionTerm( $selection, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return $result;
		}

		$set = wp_set_object_terms( $post_id, array( (int) $term->term_id ), $taxonomy, null !== $result );
		if ( is_wp_error( $set ) ) {
			return array(
				'success' => false,
				'error'   => $set->get_error_message(),
			);
		}

		return array( 'selected_id' => (int) $term->term_id ) + ( $result ?? array(
			'success'  => true,
			'taxonomy' => $taxonomy,
			'terms'    => array( $term->name ),
		) );
	}

	/**
	 * Resolve a pre-selected performer term by ID, name, then slug.
	 *
	 * @param mixed  $selection Selection value.
	 * @param string $taxonomy  Performer taxonomy slug.
	 * @return \WP_Term|null
	 */
	private function resolvePerformerSelectionTerm( $selection, string $taxonomy ): ?\WP_Term {
		if ( '' === $taxonomy || ! is_scalar( $selection ) ) {
			return null;
		}

		if ( is_numeric( $selection ) ) {
			$term = get_term( (int) $selection, $taxonomy );
			return $term instanceof \WP_Term ? $term : null;
		}

		$term = get_term_by( 'name', (string) $selection, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			$term = get_term_by( 'slug', (string) $selection, $taxonomy );
		}

		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * Merge and normalize a primary bill and source lineup in first-seen order.
	 *
	 * Check joined names before variant lookup can turn them into term IDs.
	 *
	 * @param array|string $performers Primary names/IDs or a legacy billing string.
	 * @param mixed        $lineup     Source lineup (array of names); anything else is ignored.
	 * @return array Merged performer identifiers.
	 */
	public function mergeLineup( array|string $performers, $lineup ): array {
		$lineup   = is_array( $lineup ) ? $lineup : array();
		$taxonomy = EventPerformers::taxonomy();
		if ( is_string( $performers ) ) {
			$performers = $this->splitPerformers( $performers, $lineup );
		}

		$bill   = array_merge( $performers, $lineup );
		$keys   = JoinedPerformerBilling::nameKeys( $bill, $taxonomy );
		$bill   = array_filter(
			$bill,
			static fn( $name ) => is_numeric( $name ) || ! JoinedPerformerBilling::isRedundant( (string) $name, $keys ) || self::findPerformerAlias( (string) $name, $taxonomy )
		);
		$merged = array();
		foreach ( $this->normalizePerformers( $bill ) as $performer ) {
			if ( is_int( $performer ) ) {
				$merged[ 'id:' . $performer ] = $performer;
				continue;
			}
			$name = trim( (string) $performer );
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
	 * @param bool       $log            Whether to log the performer-name collision.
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

		if ( $this->isVenueNameMatchingPerformer( $venue_name, $handler_config ) ) {
			if ( $log ) {
				do_action(
					'datamachine_log',
					'warning',
					'Venue candidate matches pre-selected performer name; leaving venue unassigned',
					array(
						'post_id'        => $post_id,
						'venue_name'     => $venue_name,
						'performer_name' => $this->getPreSelectedPerformerName( $handler_config ),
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

		if ( $this->isVenueNameMatchingPerformer( $venue_name, $handler_config ) ) {
			do_action(
				'datamachine_log',
				'warning',
				'Venue candidate matches pre-selected performer name; leaving venue unassigned',
				array(
					'post_id'        => $post_id,
					'venue_name'     => $venue_name,
					'performer_name' => $this->getPreSelectedPerformerName( $handler_config ),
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
	 * Resolve the pre-selected performer term name from handler config, if any.
	 *
	 * Reads `taxonomy_{performer_taxonomy}_selection` (for example the stored
	 * `taxonomy_artist_selection` when the performer taxonomy is `artist`).
	 * Only returns a name for a pre-selected value (numeric term ID, term
	 * name, or slug). AI_DECIDES or SKIP modes, or no performer taxonomy,
	 * return null so the guardrail does not apply.
	 *
	 * @param array $handler_config Handler configuration with taxonomy selections.
	 * @return string|null Performer term name, or null if not pre-selected / not found.
	 */
	private function getPreSelectedPerformerName( array $handler_config ): ?string {
		$selection = EventPerformers::selection( $handler_config );

		if ( ! SelectionMode::isPreSelected( $selection ) ) {
			return null;
		}

		$term = $this->resolvePerformerSelectionTerm( $selection, EventPerformers::taxonomy() );

		return $term ? $term->name : null;
	}

	/**
	 * Check whether a venue candidate matches the pre-selected performer name.
	 *
	 * Uses the same normalization as the venue matcher so variants like
	 * "The X" / "X" or punctuation differences are caught. When no performer
	 * is pre-selected, this always returns false.
	 *
	 * @param string $venue_name Venue candidate name.
	 * @param array  $handler_config Handler configuration with taxonomy selections.
	 * @return bool True when the venue candidate matches the pre-selected performer.
	 */
	private function isVenueNameMatchingPerformer( string $venue_name, array $handler_config ): bool {
		$performer_name = $this->getPreSelectedPerformerName( $handler_config );

		if ( empty( $performer_name ) || empty( $venue_name ) ) {
			return false;
		}

		$normalized_venue     = Venue_Taxonomy::normalize_venue_name_for_matching( $venue_name );
		$normalized_performer = Venue_Taxonomy::normalize_venue_name_for_matching( $performer_name );

		if ( empty( $normalized_venue ) || empty( $normalized_performer ) ) {
			return false;
		}

		return $normalized_venue === $normalized_performer;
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
	 * Performer term IDs in stored billing order.
	 *
	 * When the performer taxonomy is registered with core `'sort' => true`, non-append
	 * wp_set_object_terms() persists term_relationships.term_order. Ordered
	 * terms lead; terms without an order (0: appended or legacy) follow.
	 *
	 * @param int $post_id Event post ID.
	 * @return array{ids: int[], ordered: bool} Term IDs, and whether any stored order exists.
	 */
	public function orderedPerformerIds( int $post_id ): array {
		global $wpdb;

		$taxonomy = EventPerformers::taxonomy();
		if ( '' === $taxonomy ) {
			return array(
				'ids'     => array(),
				'ordered' => false,
			);
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- term_order is not exposed by the term APIs and must be read fresh during the upsert.
			$wpdb->prepare(
				"SELECT tt.term_id, tr.term_order FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s",
				$post_id,
				$taxonomy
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
	 * Persist performer billing order with one non-append set.
	 *
	 * Groups are concatenated in priority order and de-duplicated; any
	 * performer still attached but not listed is kept at the end, so no
	 * performer is ever removed. A no-op unless the performer taxonomy is
	 * sort-enabled.
	 *
	 * @param int   $post_id Event post ID.
	 * @param int[] ...$groups Term ID lists in priority order.
	 * @return \WP_Error|null Error from core, or null.
	 */
	public function persistPerformerOrder( int $post_id, array ...$groups ): ?\WP_Error {
		$taxonomy_slug = EventPerformers::taxonomy();
		$taxonomy      = '' === $taxonomy_slug ? null : get_taxonomy( $taxonomy_slug );
		if ( ! $taxonomy || empty( $taxonomy->sort ) ) {
			return null;
		}

		$groups[] = $this->orderedPerformerIds( $post_id )['ids'];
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

		$result = wp_set_object_terms( $post_id, $ordered, $taxonomy_slug, false );
		return is_wp_error( $result ) ? $result : null;
	}
}
