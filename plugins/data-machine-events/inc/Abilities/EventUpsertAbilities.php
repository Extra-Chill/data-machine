<?php
/**
 * Public canonical event upsert ability.
 *
 * @package DataMachineEvents\Abilities
 */

namespace DataMachineEvents\Abilities;

use DataMachine\Core\EngineData;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\EventTermContributions;
use DataMachineEvents\Core\Event_Type_Taxonomy;
use DataMachineEvents\Core\EventReminders;
use DataMachineEvents\Core\PrivateCalendar;
use DataMachineEvents\Steps\Upsert\Events\EventUpsert;

defined( 'ABSPATH' ) || exit;

class EventUpsertAbilities {

	public const ABILITY_NAME = 'data-machine-events/upsert-event';

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		add_action( 'wp_abilities_api_init', array( $this, 'registerAbility' ) );
		self::$registered = true;
	}

	/**
	 * Register the public ability contract.
	 */
	public function registerAbility(): void {
		wp_register_ability(
			self::ABILITY_NAME,
			array(
				'label'               => __( 'Upsert Event', 'data-machine-events' ),
				'description'         => __( 'Deterministically create or update a canonical event from a stable caller-supplied source identity. For Instagram post links, call datamachine-socials/instagram-post-image (with `slide` for carousels) to read the flyer before asking the user for screenshots.', 'data-machine-events' ),
				'category'            => AbilityCategories::EVENTS,
				'input_schema'        => $this->getInputSchema(),
				'output_schema'       => $this->getOutputSchema(),
				'execute_callback'    => array( $this, 'executeUpsertEvent' ),
				'permission_callback' => array( $this, 'canUpsertEvent' ),
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Check access to the canonical event upsert boundary.
	 *
	 * The ability keeps the shared write gate as its default. Consumers may
	 * narrowly grant or deny this one operation from the validated ability
	 * input without changing permissions for unrelated event mutations.
	 *
	 * @param array $input Validated ability input.
	 * @return bool
	 */
	public function canUpsertEvent( array $input = array() ): bool {
		$can_write = AbilityPermissions::canWrite();
		$allowed   = (bool) $can_write();

		/**
		 * Filter permission for the canonical event upsert ability only.
		 *
		 * @param bool  $allowed Shared DME write-gate decision.
		 * @param array $input   Validated event-upsert input.
		 */
		return (bool) apply_filters( 'datamachine_events_upsert_event_permission', $allowed, $input );
	}

	/**
	 * Execute a canonical event upsert.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error Normalized event result or validation failure.
	 */
	public function executeUpsertEvent( array $input ): array|\WP_Error {
		$source    = trim( sanitize_text_field( (string) ( $input['source'] ?? '' ) ) );
		$source_id = trim( sanitize_text_field( (string) ( $input['source_id'] ?? '' ) ) );
		$event     = is_array( $input['event'] ?? null ) ? $input['event'] : array();
		$event_id  = is_int( $input['event_id'] ?? null ) ? $input['event_id'] : 0;

		if ( '' === $source || '' === $source_id ) {
			return new \WP_Error( 'missing_source_identity', 'Both source and source_id are required.', array( 'status' => 400 ) );
		}

		if ( empty( $event ) ) {
			return new \WP_Error( 'missing_event', 'The event object is required.', array( 'status' => 400 ) );
		}

		if ( array_key_exists( 'event_id', $input ) && ( ! is_int( $input['event_id'] ) || $event_id <= 0 ) ) {
			return new \WP_Error( 'invalid_event_candidate', 'event_id must be a positive event ID.', array( 'status' => 400 ) );
		}

		if ( array_key_exists( 'venue_term_id', $event ) ) {
			$event['venue_term_id'] = absint( $event['venue_term_id'] );
			if ( 0 === $event['venue_term_id'] ) {
				unset( $event['venue_term_id'] );
			}
		}

		// Validate reminders before writing anything, so bad input never half-applies.
		$reminders = null;
		if ( array_key_exists( 'reminders', $input ) ) {
			$reminders = EventReminders::normalize( is_array( $input['reminders'] ) ? $input['reminders'] : array( $input['reminders'] ) );
			if ( is_wp_error( $reminders ) ) {
				return $reminders;
			}
			$allowed = EventReminders::authorize( $reminders );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}

		$venue_error = $this->validateVenueIdentity( $event, $source, $source_id );
		if ( $venue_error ) {
			return $venue_error;
		}

		$event['source']          = $source;
		$event['source_id']       = $source_id;
		$event['source_identity'] = hash( 'sha256', $source . "\0" . $source_id );
		if ( $event_id > 0 ) {
			$event['event_id'] = $event_id;
		}

		$config = array(
			'post_status'    => sanitize_key( (string) ( $input['post_status'] ?? PrivateCalendar::default_create_status() ) ),
			'post_author'    => absint( $input['post_author'] ?? 0 ),
			'include_images' => false,
		);

		// Deliberate backfills of past events are explicit caller intent; imports
		// and pipelines never set this, so their stale-create guard is unchanged.
		if ( true === ( $input['allow_past_create'] ?? false ) ) {
			$config['allow_past_create'] = true;
		}

		// A term input is caller intent; it is assigned even when no pipeline
		// selection for its taxonomy exists (#3982).
		foreach ( self::termInputTaxonomies() as $taxonomy ) {
			$term = trim( sanitize_text_field( (string) ( $event[ $taxonomy ] ?? '' ) ) );
			unset( $event[ $taxonomy ] );
			if ( '' !== $term ) {
				$config['explicit_terms'][ $taxonomy ] = array( $term );
			}
		}

		if ( array_key_exists( 'promoters', $event ) ) {
			$promoter_ids = PromoterTerms::resolve( $event['promoters'] );
			if ( is_wp_error( $promoter_ids ) ) {
				return $promoter_ids;
			}
			$config['explicit_promoter_ids'] = $promoter_ids;
			unset( $event['promoters'] );
		} elseif ( '' !== trim( (string) ( $event['organizer'] ?? '' ) ) ) {
			// Explicit organizer is caller intent, not an AI guess (#849).
			$config['promoter_explicit_organizer'] = true;
		}
		if ( ! in_array( $config['post_status'], array( 'draft', 'publish', 'pending', 'private' ), true ) ) {
			return new \WP_Error( 'invalid_post_status', 'post_status must be draft, publish, pending, or private.', array( 'status' => 400 ) );
		}

		$result = ( new EventUpsert() )->upsertCanonicalEvent( $event, $config );
		if ( empty( $result['success'] ) ) {
			$retryable               = ! empty( $result['retryable'] );
			$error_code              = (string) ( $result['error_code'] ?? $result['rule'] ?? 'event_upsert_failed' );
			$status                  = (int) ( $result['status'] ?? ( $retryable ? 503 : 400 ) );
			$error_data              = is_array( $result['error_data'] ?? null ) ? $result['error_data'] : array();
			$error_data['status']    = $status;
			$error_data['rule']      = $result['rule'] ?? ( $error_data['rule'] ?? null );
			$error_data['retryable'] = $retryable;
			$error_data['transient'] = ! empty( $result['transient'] ) || $retryable;
			return new \WP_Error(
				$error_code,
				(string) ( $result['error'] ?? 'Event upsert failed.' ),
				$error_data
			);
		}

		$post_id = (int) $result['data']['post_id'];

		// Omitted reminders leave the event's reminders alone; an unchanged
		// list is a no-op, so re-running the same upsert never duplicates them.
		if ( null !== $reminders ) {
			$reminders = EventReminders::set( $post_id, $reminders );
			if ( is_wp_error( $reminders ) ) {
				return $reminders;
			}
		}

		$venue_terms = wp_get_object_terms( $post_id, 'venue' );
		$venue_term  = ! is_wp_error( $venue_terms ) && ! empty( $venue_terms ) ? $venue_terms[0] : null;
		$post        = get_post( $post_id );
		$dates       = \DataMachineEvents\Core\EventDatesTable::get( $post_id );
		$fingerprint = EventUpdateAbilities::fingerprintForEvent( $post_id, $source, $source_id, $event['source_identity'] );
		if ( is_wp_error( $fingerprint ) ) {
			return $fingerprint;
		}

		$response = array(
			'success'     => true,
			'event_id'    => $post_id,
			'event_url'   => (string) ( $result['data']['post_url'] ?? get_permalink( $post_id ) ),
			'action'      => (string) $result['data']['action'],
			'fingerprint' => $fingerprint,
			'source'      => array(
				'name'     => $source,
				'id'       => $source_id,
				'identity' => $event['source_identity'],
			),
			'normalized'  => array(
				'title'          => $post instanceof \WP_Post ? $post->post_title : (string) ( $event['title'] ?? '' ),
				'post_status'    => $post instanceof \WP_Post ? $post->post_status : $config['post_status'],
				'start_datetime' => $dates ? (string) $dates->start_datetime : '',
				'end_datetime'   => $dates ? (string) $dates->end_datetime : '',
				'venue'          => $venue_term instanceof \WP_Term ? $venue_term->name : '',
				'venue_id'       => $venue_term instanceof \WP_Term ? (int) $venue_term->term_id : 0,
			),
		);

		if ( null !== $reminders ) {
			$response['reminders'] = EventReminders::upcoming( $post_id, EventReminders::MAX_REMINDERS );
		}

		return $response;
	}

	/**
	 * Reject geographically ambiguous existing venue identities before writes.
	 *
	 * Uses the canonical EventIdentity seam, so an explicit `venue_term_id`
	 * or a curated source alias is never second-guessed by a name match, and a
	 * re-import of an event this source already claims keeps that event's
	 * venue instead of failing on an ambiguous name (#4012).
	 *
	 * @param array  $event     Canonical event fields.
	 * @param string $source    Stable source namespace.
	 * @param string $source_id Stable item ID within the source.
	 * @return \WP_Error|null Venue conflict error, or null when safe.
	 */
	private function validateVenueIdentity( array $event, string $source = '', string $source_id = '' ): ?\WP_Error {
		$venue_name = trim( (string) ( $event['venue'] ?? '' ) );
		if ( '' === $venue_name ) {
			return null;
		}

		$identity = EventIdentity::resolve(
			array_merge(
				$event,
				array(
					'source'    => $source,
					'source_id' => $source_id,
				)
			),
			new EngineData( $event, 0 ),
			array( 'duplicates' => false )
		);
		// Source claim conflicts are reported by the upsert with their own codes.
		if ( $identity['error'] instanceof \WP_Error || $identity['venue_term_id'] > 0 || 'ambiguous' !== $identity['venue_match']['status'] ) {
			return null;
		}

		return new \WP_Error(
			'ambiguous_venue',
			'The venue name conflicts with existing geographic identity and cannot be resolved safely.',
			array(
				'status' => 409,
				'venue'  => $venue_name,
			)
		);
	}

	private function getInputSchema(): array {
		$string = array( 'type' => 'string' );

		return array(
			'type'       => 'object',
			'required'   => array( 'source', 'source_id', 'event' ),
			'properties' => array(
				'source'            => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => 'Stable caller/source namespace.',
				),
				'source_id'         => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => 'Stable item ID within the source namespace.',
				),
				'post_status'       => array(
					'type'        => 'string',
					'enum'        => array( 'draft', 'publish', 'pending', 'private' ),
					'description' => 'Defaults to publish, or private when the site has a private calendar. A private calendar stores publish as private.',
				),
				'post_author'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'allow_past_create' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Allow creating an event whose start date has passed (deliberate backfill). Cancelled and postponed creates are still refused.',
				),
				'event_id'          => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'Existing canonical event candidate to adopt for this source identity.',
				),
				'reminders'         => EventReminderAbilities::reminderSchema(),
				'event'             => array(
					'type'       => 'object',
					'required'   => array( 'title', 'startDate' ),
					'properties' => self::eventProperties() + self::termInputs(),
				),
			),
		);
	}

	/**
	 * Schema of the event fields every site accepts.
	 *
	 * @return array<string, array>
	 */
	private static function eventProperties(): array {
		$string = array( 'type' => 'string' );

		return array(
			'title'             => $string,
			'description'       => $string,
			'startDate'         => $string,
			'startTime'         => $string,
			'endDate'           => $string,
			'endTime'           => $string,
			'occurrenceDates'   => array(
				'type'  => 'array',
				'items' => $string,
			),
			'venue'             => $string,
			'venue_term_id'     => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Existing venue term ID chosen by the caller. Authoritative over the venue name; a non-existent ID falls back to name resolution.',
			),
			'venueAddress'      => $string,
			'venueCity'         => $string,
			'venueState'        => $string,
			'venueZip'          => $string,
			'venueCountry'      => $string,
			'venuePhone'        => $string,
			'venueWebsite'      => $string,
			'venueTicketingUrl' => $string,
			'venueCoordinates'  => $string,
			'venueCapacity'     => $string,
			'venueTimezone'     => $string,
			'price'             => $string,
			'priceCurrency'     => $string,
			'ticketUrl'         => array(
				'type'   => 'string',
				'format' => 'uri',
			),
			'source_url'        => array(
				'type'        => 'string',
				'format'      => 'uri',
				'description' => 'Public original listing URL, if known.',
			),
			'offerAvailability' => $string,
			'validFrom'         => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
			'performer'         => $string,
			'performers'        => array(
				'type'        => 'array',
				'items'       => $string,
				'description' => 'Performer names in billing order, top-billed first.',
			),
			'artist'            => array(
				'type'        => array( 'string', 'array' ),
				'items'       => array( 'type' => array( 'string', 'integer' ) ),
				'description' => 'Deprecated alias for performers. Accepts a billing string or an array of names or artist term IDs.',
			),
			'performerType'     => $string,
			'promoters'         => PromoterTerms::inputSchema(),
			'organizer'         => array(
				'type'        => 'string',
				'description' => 'Organizer name. Creates and assigns a promoter term when promoters is omitted.',
			),
			'organizerType'     => array(
				'type'        => 'string',
				'description' => 'Schema.org organizer type, stored as promoter term meta when organizer is supplied.',
			),
			'organizerUrl'      => array(
				'type'        => 'string',
				'format'      => 'uri',
				'description' => 'Organizer URL, stored as promoter term meta when organizer is supplied.',
			),
			'eventStatus'       => $string,
			'previousStartDate' => $string,
			'eventType'         => array(
				'type' => 'string',
				'enum' => Event_Type_Taxonomy::get_vocabulary_names(),
			),
		);
	}

	/**
	 * Multi-valued taxonomies that get an event input of their own name.
	 *
	 * Leaves out names that are event fields already and taxonomies the upsert
	 * resolves by its own rules.
	 *
	 * @return string[] Taxonomy slugs.
	 */
	private static function termInputTaxonomies(): array {
		return array_values(
			array_diff(
				EventTermContributions::multiValuedTaxonomies(),
				array_keys( self::eventProperties() ),
				EventUpsert::resolvedTaxonomies()
			)
		);
	}

	/**
	 * Schema of the inputs termInputTaxonomies() adds.
	 *
	 * @return array<string, array>
	 */
	private static function termInputs(): array {
		$inputs = array();
		foreach ( self::termInputTaxonomies() as $taxonomy ) {
			$inputs[ $taxonomy ] = array(
				'type'        => 'string',
				'description' => sprintf( 'Name of a %s term. Assigned to the event (appended on updates) and takes precedence over one parsed from the venue string.', $taxonomy ),
			);
		}
		return $inputs;
	}

	private function getOutputSchema(): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'success', 'event_id', 'event_url', 'action', 'fingerprint', 'source', 'normalized' ),
			'properties' => array(
				'success'     => array( 'type' => 'boolean' ),
				'event_id'    => array( 'type' => 'integer' ),
				'event_url'   => array( 'type' => 'string' ),
				'action'      => array(
					'type' => 'string',
					'enum' => array( 'created', 'updated', 'no_change' ),
				),
				'fingerprint' => array( 'type' => 'string' ),
				'source'      => array(
					'type'       => 'object',
					'required'   => array( 'name', 'id', 'identity' ),
					'properties' => array(
						'name'     => array( 'type' => 'string' ),
						'id'       => array( 'type' => 'string' ),
						'identity' => array( 'type' => 'string' ),
					),
				),
				'normalized'  => array(
					'type'       => 'object',
					'required'   => array( 'title', 'post_status', 'start_datetime', 'end_datetime', 'venue', 'venue_id' ),
					'properties' => array(
						'title'          => array( 'type' => 'string' ),
						'post_status'    => array( 'type' => 'string' ),
						'start_datetime' => array( 'type' => 'string' ),
						'end_datetime'   => array( 'type' => 'string' ),
						'venue'          => array( 'type' => 'string' ),
						'venue_id'       => array( 'type' => 'integer' ),
					),
				),
				'reminders'   => array(
					'type'        => 'array',
					'description' => 'Scheduled reminders, returned when the request set reminders.',
				),
			),
		);
	}
}
