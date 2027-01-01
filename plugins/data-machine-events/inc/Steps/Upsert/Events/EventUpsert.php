<?php
// phpcs:disable PSR12.Files.FileHeader.IncorrectOrder,PSR12.Files.FileHeader.IncorrectGrouping,Universal.Operators.DisallowShortTernary.Found -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
/**
 * Event Upsert Handler
 *
 * Intelligently creates or updates event posts based on event identity.
 * Searches for existing events by (title, venue, startDate) and updates if found,
 * creates if new, or skips if data unchanged.
 *
 * Thin orchestrator: fetch normalized data → validate → dedup (via
 * EventDuplicateStrategy) → build content → assign taxonomy → write.
 * Validation, block-content assembly, and venue/promoter taxonomy assignment
 * are delegated to focused collaborators (see #425):
 *  - EventUpsertValidator       — pre-publish validation gate.
 *  - EventBlockContentBuilder   — event-details block / description assembly.
 *  - EventTaxonomyAssigner      — venue/promoter/location taxonomy assignment.
 *
 * @package DataMachineEvents\Steps\Upsert\Events
 * @since   0.2.0
 */

namespace DataMachineEvents\Steps\Upsert\Events;

use DataMachine\Abilities\Content\UpsertPostAbility;
use DataMachine\Core\EngineData;
use DataMachine\Core\PluginSettings;
use DataMachineEvents\Core\DuplicateDetection\EventDuplicateStrategy;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\TextNormalization;
use DataMachineEvents\Core\EventTitleCleaner;
use DataMachineEvents\Steps\EventImport\JunkPayloadFilter;
use DataMachineEvents\Blocks\Calendar\Cache\CacheInvalidator;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventLineupGrowth;
use DataMachineEvents\Core\EventLineupRepair;
use DataMachineEvents\Core\EventPerformers;
use DataMachineEvents\Core\EventTermContributions;
use DataMachineEvents\Core\EventRevisions;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\EventSourceTitle;
use DataMachineEvents\Core\PrivateCalendar;
use DataMachineEvents\Core\DuplicateDetection\EventMergeHelper;
use DataMachineEvents\Core\VenueParameterProvider;
use DataMachineEvents\Core\EventSchemaProvider;
use function DataMachineEvents\Core\datamachine_normalize_ticket_url;
use function DataMachineEvents\Core\datamachine_extract_ticket_identity;
use DataMachine\Core\Steps\Upsert\Handlers\UpsertHandler;
use DataMachine\Core\WordPress\TaxonomyHandler;
use DataMachine\Core\WordPress\WordPressSettingsResolver;
use DataMachine\Core\WordPress\WordPressPublishHelper;
use DataMachineEvents\Utilities\EventIdentifierGenerator;
use DataMachineEvents\Utilities\EventSourceUrl;
use DataMachineEvents\Tasks\CalendarGenerationPublisher;

defined( 'ABSPATH' ) || exit;

class EventUpsert extends UpsertHandler {

	public const SOURCE_IDENTITY_META_KEY = '_datamachine_event_source_identity';
	public const SOURCE_NAME_META_KEY     = '_datamachine_event_source';
	public const SOURCE_ID_META_KEY       = '_datamachine_event_source_id';
	public const SOURCE_URL_META_KEY      = EventSourceUrl::META_KEY;

	protected TaxonomyHandler $taxonomy_handler;

	/**
	 * Pre-publish validation gate (title, junk markers, dates, junk payload).
	 *
	 * @var EventUpsertValidator
	 */
	private EventUpsertValidator $validator;

	/**
	 * Event-details block / description content assembly.
	 *
	 * @var EventBlockContentBuilder
	 */
	private EventBlockContentBuilder $content_builder;

	/**
	 * Venue/promoter/location taxonomy assignment.
	 *
	 * @var EventTaxonomyAssigner
	 */
	private EventTaxonomyAssigner $taxonomy_assigner;

	public function __construct() {
		$this->taxonomy_handler = new TaxonomyHandler();

		$this->validator         = new EventUpsertValidator( new JunkPayloadFilter(), static::class );
		$this->content_builder   = new EventBlockContentBuilder();
		$this->taxonomy_assigner = new EventTaxonomyAssigner();

		// Register custom handler for venue taxonomy
		TaxonomyHandler::addCustomHandler( 'venue', array( $this->taxonomy_assigner, 'assignVenueTaxonomy' ) );
		// Register custom handler for promoter taxonomy
		TaxonomyHandler::addCustomHandler( 'promoter', array( $this->taxonomy_assigner, 'assignPromoterTaxonomy' ) );
	}

	/**
	 * Run the canonical event upsert without workflow/job context.
	 *
	 * This is the supported entry point for the public event upsert ability.
	 * Workflow handlers continue to use handle_tool_call() and executeUpsert().
	 *
	 * @param array $event          Canonical event fields.
	 * @param array $handler_config Post and taxonomy settings.
	 * @return array Canonical handler result.
	 */
	public function upsertCanonicalEvent( array $event, array $handler_config = array() ): array {
		$event['engine'] = new EngineData( $event, 0 );
		$event['job_id'] = 0;

		return $this->executeUpsert( $event, $handler_config );
	}

	/**
	 * Execute event upsert (create or update)
	 *
	 * @param array $parameters Event data from AI tool call
	 * @param array $handler_config Handler configuration
	 * @return array Tool call result with action: created|updated|no_change
	 */
	protected function executeUpsert( array $parameters, array $handler_config ): array {
		// Get engine data FIRST (before validation)
		$job_id = (int) ( $parameters['job_id'] ?? 0 );
		$engine = $parameters['engine'] ?? null;
		if ( ! $engine instanceof EngineData ) {
			$engine_snapshot = $job_id ? $this->getEngineData( $job_id ) : array();
			$engine          = new EngineData( $engine_snapshot, $job_id );
		}

		// Extract event identity fields (AI title takes precedence, engine data fallback for other fields)
		// The title is decoded BEFORE sanitization (issue #844): source feeds
		// deliver HTML-entity-encoded titles ("Foo &amp; Bar"), and storing
		// them verbatim pushes entities onto every non-HTML consumer. Decoding
		// first also exposes markup hidden behind entities so the sanitizer
		// strips it. The decoded title is written back onto $parameters so
		// every downstream consumer (validation gate, advisory-lock keys,
		// duplicate detection, buildEventData) keys on the same canonical form.
		$title               = sanitize_text_field( TextNormalization::decode_entities( (string) ( $parameters['title'] ?? $engine->get( 'title' ) ?? '' ) ) );
		$title               = $this->cleanTitleNoise( $title, $parameters, $engine );
		$parameters['title'] = $title;

		// Workflow imports carry source context in engine data, while direct
		// ability callers provide these canonical fields explicitly. Normalize
		// both paths before locking and matching so stable upstream IDs own the
		// event across revisions instead of falling back to fuzzy identity.
		// Items that can list several events resolve to one ID per event.
		$reference = EventIdentity::sourceReference( $parameters, $engine );
		if ( '' !== $reference['source'] && '' !== $reference['source_id'] ) {
			$parameters['source']    = $reference['source'];
			$parameters['source_id'] = $reference['source_id'];
			if ( empty( $parameters['source_identity'] ) ) {
				$parameters['source_identity'] = EventIdentity::sourceIdentity( $reference, $engine );
			}
		}

		$venue     = VenueParameterProvider::resolveField( 'venue', $parameters, $engine->all() );
		$startDate = $engine->get( 'startDate' ) ?? $parameters['startDate'] ?? '';
		$ticketUrl = $engine->get( 'ticketUrl' ) ?? $parameters['ticketUrl'] ?? '';

		// Run the consolidated pre-publish validation gate before any write.
		//
		// Every fetch handler (web scraper, Ticketmaster, Dice, …) funnels
		// through this single boundary, so a minimum quality bar is enforced
		// uniformly regardless of source. Rejected items are SKIP + LOG:
		// nothing is published, nothing is drafted, and each rejection is
		// logged so upstream parsers and the junk pattern table can be tuned.
		// The gate consolidates the prior scattered guards (empty startDate
		// #415, junk-marker title #349/#367, junk/test payload #416) instead
		// of duplicating them. See issue #417.
		$start_time  = trim( (string) ( $engine->get( 'startTime' ) ?? $parameters['startTime'] ?? '' ) );
		$source_type = (string) ( $engine->get( 'source_type' ) ?? $parameters['source_type'] ?? '' );
		$performers  = array_merge(
			EventPerformers::fromPayload( $parameters ),
			EventPerformers::fromPayload( EventPerformers::enginePayload( $engine ) ),
			array( (string) ( $engine->get( 'performer' ) ?? $parameters['performer'] ?? '' ) )
		);
		$performers  = array_map( static fn( string $name ): string => sanitize_text_field( TextNormalization::decode_entities( $name ) ), $performers );

		$rejection = $this->validateForPublish(
			array(
				'title'       => $title,
				'venue'       => $venue,
				'startDate'   => $startDate,
				'startTime'   => $start_time,
				'source_type' => $source_type,
				'performers'  => $performers,
			),
			$parameters,
			$engine
		);

		if ( null !== $rejection ) {
			return $rejection;
		}

		do_action(
			'datamachine_log',
			'debug',
			'Event Upsert: Processing event',
			array(
				'title'     => $title,
				'venue'     => $venue,
				'startDate' => $startDate,
				'ticketUrl' => $ticketUrl,
			)
		);

		$identity_start = self::composeIdentityStart( $startDate, $start_time );
		// Lock on the same venue answer the gate and duplicate detection get
		// (EventIdentity): an explicit or source-aliased term wins over a name.
		$identity_venue = EventIdentity::resolveVenue( $parameters, $engine, array( 'handler_config' => $handler_config ) );
		// A container item's show can match at any time of the day (#4528), so it
		// takes every venue/day bucket, like an event with an unknown time. So does
		// a midnight start, which may be a placeholder for any time (#4743).
		$lock_start = EventIdentity::itemIsSingleEvent( $engine ) && ! EventDuplicateStrategy::isMidnight( $identity_start )
			? $identity_start
			: self::extractDateForQuery( $identity_start );
		$lock_keys  = $this->acquireUpsertLocks(
			$title,
			$venue,
			$lock_start,
			(string) ( $parameters['source_identity'] ?? '' ),
			array(
				'address' => VenueParameterProvider::resolveField( 'venueAddress', $parameters, $engine->all() ),
				'city'    => VenueParameterProvider::resolveField( 'venueCity', $parameters, $engine->all() ),
				'state'   => VenueParameterProvider::resolveField( 'venueState', $parameters, $engine->all() ),
				'country' => VenueParameterProvider::resolveField( 'venueCountry', $parameters, $engine->all() ),
			),
			absint( $parameters['event_id'] ?? 0 ),
			$identity_venue['venue_term_id']
		);
		if ( null === $lock_keys ) {
			return array(
				'success'    => false,
				'error'      => 'Event upsert lock unavailable; retry the event.',
				'error_code' => 'event_upsert_lock_unavailable',
				'retryable'  => true,
				'tool_name'  => static::class,
			);
		}

		$job_context        = $engine->get( 'job' );
		$batch_parent_id    = is_array( $job_context ) ? absint( $job_context['parent_job_id'] ?? 0 ) : 0;
		$defer_invalidation = CalendarGenerationPublisher::deferBatch( $batch_parent_id );
		if ( $defer_invalidation ) {
			CacheInvalidator::defer();
		}

		// Everything this import writes is pipeline-owned: no hook it triggers
		// may record the event as human-edited (#3910).
		EventOwnership::enterPipelineWrite();
		try {
			return $this->executeUpsertWithinLock( $title, $venue, $identity_start, $ticketUrl, $parameters, $handler_config, $engine );
		} finally {
			EventOwnership::exitPipelineWrite();
			if ( $defer_invalidation ) {
				CacheInvalidator::resume();
			}
			$this->releaseUpsertLocks( $lock_keys );
		}
	}

	/**
	 * Pre-publish validation gate. Delegates to EventUpsertValidator.
	 *
	 * Kept as a thin delegator so the upsert path and existing reflection-based
	 * tests resolve against EventUpsert; the gate logic lives in
	 * EventUpsertValidator (extracted in #425).
	 *
	 * @param array      $evidence Pre-extracted event fields.
	 * @param array      $parameters Full tool parameters.
	 * @param EngineData $engine Engine data.
	 * @return array|null Null on pass; rejection array on fail.
	 */
	private function validateForPublish( array $evidence, array $parameters, EngineData $engine ): ?array {
		return $this->validator->validateForPublish( $evidence, $parameters, $engine );
	}

	/** Resolve the bill before passing it to the performer taxonomy logic. */
	private function resolvePerformerBilling( array $parameters, EngineData $engine, string $performer, bool $terms_only = false ): array {
		$input      = EventPerformers::billing( $parameters );
		$stored     = EventPerformers::billing( EventPerformers::enginePayload( $engine ) );
		$additional = array_merge( $input['additional'], $stored['additional'] );

		// The source's structured bill leads. Legacy jobs retain their original
		// primary selection and append the source's additional names.
		if ( $stored['canonical'] ) {
			$primary     = is_array( $stored['primary'] ) ? $stored['primary'] : $this->taxonomy_assigner->splitPerformers( $stored['primary'] );
			$input_names = is_array( $input['primary'] )
				? $input['primary']
				: $this->taxonomy_assigner->splitPerformers( $input['primary'], array_merge( $primary, $additional ) );
			$additional  = array_merge( $input_names, $additional );
		} elseif ( $input['canonical'] ) {
			$primary = $input['primary'];
		} else {
			$primary = $terms_only
				? ( $stored['primary'] ?: $input['primary'] ?: $performer )
				: ( $input['primary'] ?: $performer ?: $stored['primary'] );
		}

		return $this->taxonomy_assigner->mergeLineup( $primary, $additional );
	}

	/**
	 * Junk-marker title check. Delegates to EventUpsertValidator.
	 *
	 * @param string $title Event title.
	 * @return bool True if the title is a junk-marker leak.
	 */
	protected function isJunkTitle( string $title ): bool {
		return $this->validator->isJunkTitle( $title );
	}

	/**
	 * Datetime confidence. Delegates to EventUpsertValidator.
	 *
	 * @param array $parameters Event parameters.
	 * @param EngineData $engine Engine data helper.
	 * @return string One of full|date_only|none.
	 */
	protected function getDateTimeConfidence( array $parameters, EngineData $engine ): string {
		return $this->validator->getDateTimeConfidence( $parameters, $engine );
	}

	/**
	 * Execute the find-or-create logic within an advisory lock.
	 *
	 * Separated from executeUpsert() so the lock boundary is clear:
	 * the lock is held from before EventIdentity::resolve() through the
	 * completion of the DM core upsert and post-processing.
	 *
	 * Domain-specific identity resolution (fuzzy title/venue/date matching,
	 * ticket URL canonical matching) is kept here. The actual create/update/no_change
	 * decision is delegated to datamachine/upsert-post, which handles content hash
	 * comparison and provenance stamping.
	 *
	 * @param string     $title         Event title.
	 * @param string     $venue         Venue name.
	 * @param string     $startDate     Start date.
	 * @param string     $ticketUrl     Ticket URL.
	 * @param array      $parameters    Full tool parameters.
	 * @param array      $handler_config Handler configuration.
	 * @param EngineData $engine        Engine data.
	 * @return array Tool call result.
	 */
	private function executeUpsertWithinLock(
		string $title,
		string $venue,
		string $startDate,
		string $ticketUrl,
		array $parameters,
		array $handler_config,
		EngineData $engine
	): array {
		// 1. Find existing event via domain-specific duplicate detection.
		// Pass complete venue geography so dedup can resolve the incoming venue
		// via the same address-first cascade the upsert path uses
		// (Venue_Taxonomy::find_or_create_venue). Without this, dupes slip
		// through whenever the incoming venue string differs from the
		// canonical taxonomy term name. See issue #252.
		// A missing duplicate contract is retryable; it must never become a create.
		$venueAddress     = VenueParameterProvider::resolveField( 'venueAddress', $parameters, $engine->all() );
		$venueCity        = VenueParameterProvider::resolveField( 'venueCity', $parameters, $engine->all() );
		$venueState       = VenueParameterProvider::resolveField( 'venueState', $parameters, $engine->all() );
		$venueCountry     = VenueParameterProvider::resolveField( 'venueCountry', $parameters, $engine->all() );
		$source_identity  = (string) ( $parameters['source_identity'] ?? '' );
		$explicit_terms   = self::explicitTerms( $handler_config );
		$parsed_venue     = array(
			'venue' => $venue,
			'terms' => array(),
		);
		$venue_resolution = array(
			'term_id' => 0,
			'action'  => 'skip',
		);
		// One canonical identity answer (#4012): the source claim (linked
		// identities and merge winner included), the venue persistence will
		// assign, and domain duplicate detection keyed on that venue term.
		// Resolving the venue before duplicate detection matters: name-only
		// re-resolution is ambiguous whenever two venue terms share a name,
		// which returned "clear" and created duplicate events on re-import (#883).
		$identity = EventIdentity::resolve(
			array_merge(
				$parameters,
				array(
					'title'     => $title,
					'venue'     => $venue,
					'startDate' => $startDate,
					'ticketUrl' => $ticketUrl,
				)
			),
			$engine,
			array(
				'handler_config' => $handler_config,
				'source_claim'   => fn( string $identity_key ) => $this->resolveExistingEventCandidate(
					$identity_key,
					absint( $parameters['event_id'] ?? 0 ),
					(string) ( $parameters['source'] ?? '' ),
					(string) ( $parameters['source_id'] ?? '' )
				),
				'persist_venue'  => function () use ( &$venue_resolution, &$parsed_venue, &$parameters, $engine, $handler_config, $explicit_terms, $venue, $venueAddress, $venueCity, $venueState, $venueCountry ): array {
					$venue_resolution = $this->taxonomy_assigner->resolveVenue( $parameters, $engine, $handler_config );
					$parsed_venue     = EventTermContributions::parseVenueName( $venue, array(
						'address' => $venueAddress,
						'city'    => $venueCity,
						'state'   => $venueState,
						'country' => $venueCountry,
					) );
					foreach ( $parsed_venue['terms'] as $taxonomy => $names ) {
						// The venue and the bill have their own resolution above
						// and below; a venue name never overrides either.
						if ( 'venue' !== $taxonomy && taxonomy_exists( $taxonomy ) && ! EventPerformers::isTaxonomy( $taxonomy ) ) {
							$parameters[ TaxonomyHandler::getParameterName( $taxonomy ) ] = 1 === count( $names ) ? $names[0] : $names;
						}
					}
					foreach ( $explicit_terms as $taxonomy => $names ) {
						$parameters[ TaxonomyHandler::getParameterName( $taxonomy ) ] = 1 === count( $names ) ? $names[0] : $names;
					}
					return array_merge(
						$venue_resolution,
						array( 'terms' => EventTermContributions::incomingTerms( static fn( string $parameter ) => $parameters[ $parameter ] ?? null ) )
					);
				},
			)
		);
		if ( $identity['error'] instanceof \WP_Error ) {
			return $this->lifecycleErrorResponse( $identity['error'], $title );
		}
		// A source whose event was merged into another canonical event must
		// not republish the trashed duplicate. Ordinary trash still restores
		// on re-import (#591); only merge losers carry a winner pointer.
		if ( 'merged_winner' === $identity['strategy'] ) {
			return $this->successResponse(
				array(
					'post_id'     => $identity['post_id'],
					'post_url'    => get_permalink( $identity['post_id'] ),
					'action'      => 'no_change',
					'merged_from' => $identity['merged_from'],
				)
			);
		}
		$existing_post_id = (int) $identity['post_id'];
		// The merge winner itself was trashed: restore this source's own post,
		// so take back the claim the merge handed to the now-trashed winner.
		if ( $existing_post_id > 0 && 'source_identity' === $identity['strategy'] && 'trash' === get_post_status( $existing_post_id ) ) {
			EventMergeHelper::reclaimFromTrashedWinner( $existing_post_id );
		}
		$authoritative_venue_id = (int) $venue_resolution['term_id'];

		if ( $existing_post_id > 0 && EventIdentity::MERGE_APPEND_TERMS === ( $identity['match']['merge_mode'] ?? '' ) ) {
			// This import contributes terms only, such as one act of a larger bill.
			// Never persist its event fields, source identity, or ticket data
			// over the matched event.
			$performer_taxonomy = EventPerformers::taxonomy();
			$performers         = $this->resolvePerformerBilling( $parameters, $engine, (string) ( $engine->get( 'performer' ) ?: ( $parameters['performer'] ?? '' ) ), true );
			$selection          = EventPerformers::selection( $handler_config );
			if ( is_numeric( $selection ) ) {
				$performers[] = (int) $selection;
			}
			$prior_performers = $this->taxonomy_assigner->orderedPerformerIds( $existing_post_id )['ids'];
			$set_performers   = array();
			// The matched event keeps its venue, and a taxonomy that is not
			// registered on this site is ignored.
			$append_terms = array_filter(
				EventTermContributions::terms( $identity['match']['append_terms'] ?? array() ) ?? array(),
				static fn( string $taxonomy ): bool => 'venue' !== $taxonomy && taxonomy_exists( $taxonomy ),
				ARRAY_FILTER_USE_KEY
			);
			if ( '' !== $performer_taxonomy ) {
				$performers = $this->taxonomy_assigner->resolvePerformerTerms( array_merge( $performers, $append_terms[ $performer_taxonomy ] ?? array() ) );
				if ( is_wp_error( $performers ) ) {
					return $this->lifecycleErrorResponse( $performers, $title );
				}
				$append_terms = array( $performer_taxonomy => $performers ) + $append_terms;
			}
			foreach ( $append_terms as $taxonomy => $names ) {
				$result = wp_set_object_terms( $existing_post_id, $names, $taxonomy, true );
				if ( is_wp_error( $result ) ) {
					return $this->lifecycleErrorResponse( $result, $title );
				}
				if ( $performer_taxonomy === $taxonomy ) {
					foreach ( $result as $tt_id ) {
						$term = get_term_by( 'term_taxonomy_id', (int) $tt_id, $performer_taxonomy );
						if ( $term instanceof \WP_Term ) {
							$set_performers[] = (int) $term->term_id;
						}
					}
				}
			}
			// The matched event keeps its billing; the incoming performers follow.
			$order_error = $this->taxonomy_assigner->persistPerformerOrder( $existing_post_id, $prior_performers, $set_performers );
			if ( $order_error ) {
				return $this->lifecycleErrorResponse( $order_error, $title );
			}
			EventLineupGrowth::protect_shared( $existing_post_id, $set_performers, '', 0 );
			do_action( 'datamachine_event_taxonomy_processed', $existing_post_id );
			return $this->successResponse( array(
				'post_id'  => $existing_post_id,
				'post_url' => get_permalink( $existing_post_id ),
				'action'   => 'updated',
			) );
		}

		// A match against a human-owned event (#3910), or from an item that
		// lists several events (#4528), runs fill-only: the existing title,
		// content, image, and single-valued terms are kept and only empty
		// fields are filled. The import is recorded as a linked source so
		// re-imports keep resolving to this post.
		$fill_only = $existing_post_id > 0 && $this->isFillOnlyMatch( $existing_post_id, $source_identity, $engine );
		if ( $fill_only && 'trash' === get_post_status( $existing_post_id ) ) {
			// This event was trashed; a fill-only import must not resurrect it.
			EventOwnership::linkSourceIdentity( $existing_post_id, $source_identity );
			return $this->successResponse(
				array(
					'post_id'   => $existing_post_id,
					'post_url'  => get_permalink( $existing_post_id ),
					'action'    => 'no_change',
					'fill_only' => true,
				)
			);
		}

		// Only unmatched events are creates. Keep corrections to past events
		// allowed, including matches found through domain duplicate detection.
		if ( $existing_post_id <= 0 ) {
			$event_status = $engine->get( 'eventStatus' );
			if ( null === $event_status || '' === $event_status ) {
				$event_status = $parameters['eventStatus'] ?? '';
			}
			$rejection = $this->validator->validateForCreate(
				$startDate,
				(string) $event_status,
				! empty( $handler_config['allow_past_create'] )
			);
			if ( null !== $rejection ) {
				return $rejection;
			}
		}

		// 2. Build event data.
		// Fill-only candidates come from the import alone, never from values
		// hydrated back out of the human event's own date index.
		$event_data = $this->buildEventData( $parameters, $handler_config, $engine, $fill_only ? 0 : $existing_post_id );
		$event_data = $this->validator->normalizeEventRange( $event_data );
		if ( is_wp_error( $event_data ) ) {
			return $this->lifecycleErrorResponse( $event_data, $title );
		}
		if ( ( $parsed_venue['venue'] !== $venue || in_array( $venue_resolution['matched_via'] ?? '', array( 'source_alias', 'street_name' ), true ) ) && $authoritative_venue_id > 0 ) {
			// Import handlers canonicalize these venues before the AI step;
			// this covers items queued before the alias existed (#878).
			$canonical_venue = \DataMachineEvents\Core\Venue_Taxonomy::get_venue_data( $authoritative_venue_id );
			if ( ! empty( $canonical_venue['name'] ) ) {
				$event_data['venue']        = (string) $canonical_venue['name'];
				$event_data['venueAddress'] = (string) ( $canonical_venue['address'] ?? '' );
				$parameters['venue']        = $event_data['venue'];
				$parameters['venueAddress'] = $event_data['venueAddress'];
			}
		}
		if ( 'skip' === $venue_resolution['action'] && $existing_post_id > 0 ) {
			$existing_venues = wp_get_object_terms( $existing_post_id, 'venue', array( 'fields' => 'ids' ) );
			if ( is_wp_error( $existing_venues ) ) {
				return $this->lifecycleErrorResponse(
					new \WP_Error(
						'event_retained_venue_read_failed',
						'The existing event venue could not be read safely.',
						array(
							'status'    => 503,
							'retryable' => true,
						)
					),
					$title
				);
			}
			$existing_venues = array_values( array_unique( array_filter( array_map( 'absint', $existing_venues ) ) ) );
			if ( count( $existing_venues ) > 1 ) {
				return $this->lifecycleErrorResponse(
					new \WP_Error(
						'event_retained_venue_ambiguous',
						'The existing event has multiple venue assignments and cannot be updated safely.',
						array(
							'status'    => 409,
							'venue_ids' => $existing_venues,
						)
					),
					$title
				);
			}
			if ( 1 === count( $existing_venues ) ) {
				$authoritative_venue_id = (int) reset( $existing_venues );
			}
		}

		// 3. Generate block content and compute hash for idempotency.
		$block_content = $this->content_builder->generate_event_block_content( $event_data, $parameters );
		$content_hash  = md5( $block_content );
		$post_title    = $event_data['title'];
		$fill_merge    = null;
		if ( $fill_only ) {
			// Keep the existing content; fill only empty event-details fields.
			// No content hash: the hash is import provenance, and the stored
			// one describes the importer's last write, not this content.
			$human_post    = get_post( $existing_post_id );
			$fill_merge    = HumanOwnedEventMerge::merge( $human_post ? $human_post->post_content : '', $block_content, $event_data, $this->fillOnlySkippedAttributes( $existing_post_id, $startDate, $engine ) );
			$block_content = $fill_merge['content'];
			$content_hash  = '';
			$post_title    = $human_post ? $human_post->post_title : $post_title;
		}

		// 4. Resolve post author and status.
		$post_author = $this->resolvePostAuthor( $handler_config, $engine );
		$post_status = WordPressSettingsResolver::getPostStatus( $handler_config );
		if ( $existing_post_id > 0 ) {
			$existing_status = get_post_status( $existing_post_id );
			// Import settings must not demote an already visible or scheduled event.
			// Drafts may still be promoted; ordinary trash uses the configured status.
			if ( $fill_only || in_array( $existing_status, array( 'publish', 'future', 'private' ), true ) ) {
				// A person's draft or pending event is never published by an import.
				$post_status = $existing_status;
			}
		}
		// A private calendar never stores a published event (#4340).
		$post_status = PrivateCalendar::constrain_status( (string) $post_status );

		// 5. Build meta input. Fill-only writes stamp no import provenance.
		$meta_input       = $fill_only ? array() : $this->buildEventMetaInput( $event_data, $parameters, $engine );
		$primary_identity = $existing_post_id > 0 ? (string) get_post_meta( $existing_post_id, self::SOURCE_IDENTITY_META_KEY, true ) : '';
		$link_identity    = $fill_only || ( '' !== $primary_identity && $primary_identity !== $source_identity );
		if ( $link_identity ) {
			// Core's single-valued identity contract must not replace another
			// source's primary claim when this source matched an existing event.
			unset( $meta_input[ self::SOURCE_IDENTITY_META_KEY ], $meta_input[ self::SOURCE_NAME_META_KEY ], $meta_input[ self::SOURCE_ID_META_KEY ] );
		}

		// Only the event's primary source may change or remember the title, and
		// only when the title it sends differs from the last one it sent. Any
		// other title on the post is a correction and stays (#4542).
		$owns_title       = '' !== $source_identity && ! $link_identity;
		$source_title     = $owns_title ? EventSourceTitle::incoming( $engine ) : '';
		$remembered_title = $owns_title ? EventSourceTitle::remembered( $existing_post_id ) : '';
		$title_changed    = '' !== $source_title && '' !== $remembered_title && $source_title !== $remembered_title;
		if ( $existing_post_id > 0 && ! $title_changed && ( $link_identity || '' !== $remembered_title ) ) {
			$current_post  = get_post( $existing_post_id );
			$current_title = $current_post ? $current_post->post_title : '';
			$post_title    = '' !== trim( $current_title ) ? $current_title : $post_title;
		}
		if ( $title_changed ) {
			// The hash excludes the title, so a matching hash would skip this
			// write. Without a content_hash input core always writes; the hash
			// is still stored through meta_input. When only the title changed,
			// the stored content is written back untouched.
			$current_post = get_post( $existing_post_id );
			if ( $current_post && (string) get_post_meta( $existing_post_id, UpsertPostAbility::META_CONTENT_HASH, true ) === $content_hash ) {
				$block_content = $current_post->post_content;
			}
			$meta_input[ UpsertPostAbility::META_CONTENT_HASH ] = $content_hash;
			$content_hash                                       = '';
		}

		// 6. Delegate to DM core upsert ability.
		// DME's sorted lock set is acquired before Data Machine's identity lock.
		// Both waits are bounded, so any cross-layer inversion fails retryably
		// rather than deadlocking; changing that ownership belongs upstream.
		$upsert_input = array(
			'post_type'    => Event_Post_Type::POST_TYPE,
			'title'        => $post_title,
			'content'      => $block_content,
			'content_hash' => $content_hash,
			'post_status'  => $post_status,
			'meta_input'   => $meta_input,
		);

		if ( '' !== $source_identity && ! $link_identity ) {
			$upsert_input['identity_meta'] = array(
				'key'   => self::SOURCE_IDENTITY_META_KEY,
				'value' => $source_identity,
			);
		}

		if ( $existing_post_id > 0 ) {
			$upsert_input['post_id'] = $existing_post_id;
		} else {
			$upsert_input['post_author'] = $post_author;
		}

		$ability = wp_get_ability( 'datamachine/upsert-post' );
		if ( ! $ability ) {
			return $this->errorResponse( 'datamachine/upsert-post ability not available' );
		}

		$context          = array(
			'invocation_id'    => wp_generate_uuid4(),
			'venue_term_id'    => $authoritative_venue_id,
			'event'            => $event_data,
			'post_status'      => $post_status,
			'existing_post_id' => $existing_post_id,
			'source'           => (string) ( $parameters['source'] ?? '' ),
			'source_id'        => (string) ( $parameters['source_id'] ?? '' ),
			'source_identity'  => $source_identity,
			'fill_only'        => $fill_only,
		);
		$post_id          = 0;
		$lifecycle_result = null;
		$warnings         = array();

		try {
			/**
			 * Filters whether an event may cross the canonical persistence boundary.
			 *
			 * @param bool|\WP_Error $preflight True to continue, or an error to abort.
			 * @param array          $context   Normalized event persistence context.
			 */
			$preflight = apply_filters( 'datamachine_events_before_event_upsert_persistence', true, $context );
			if ( false === $preflight ) {
				$preflight = new \WP_Error(
					'event_upsert_persistence_denied',
					'Event persistence was denied.',
					array( 'status' => 403 )
				);
			}
			if ( is_wp_error( $preflight ) ) {
				$lifecycle_result = $preflight;
				return $this->lifecycleErrorResponse( $preflight, $title );
			}

			// The kses save filters re-encode every bare "&" to "&amp;" for
			// writing contexts without unfiltered_html (multisite authors,
			// wp-cron with no user), which would re-create the #844 defect on
			// the way into the database. Ingestion titles are already
			// tag-free (sanitized above), so suspending kses on this bounded
			// write removes a re-encoding side effect, not a sanitization
			// layer; the exact prior filter state is restored afterwards.
			$result = $fill_only && ! $fill_merge['changed']
				? array(
					'success' => true,
					'post_id' => $existing_post_id,
					'action'  => 'no_change',
				)
				: TextNormalization::with_kses_suspended(
					static fn() => EventRevisions::without_revisions(
						$existing_post_id,
						static fn() => $ability->execute( $upsert_input )
					)
				);

			if ( is_wp_error( $result ) ) {
				$lifecycle_result = $result;
				return $this->lifecycleErrorResponse( $result, $title );
			}

			$post_id = (int) $result['post_id'];
			$action  = $result['action'];
			// The write that carries this title succeeded. A failed one returned
			// above, so the next run sees the same change and retries it.
			EventSourceTitle::remember( $post_id, $source_title );
			if ( $link_identity ) {
				// A replay that already holds the primary claim needs no link.
				if ( $primary_identity !== $source_identity ) {
					EventOwnership::linkSourceIdentity( $post_id, $source_identity );
				}
			} elseif ( '' !== $source_identity ) {
				update_post_meta( $post_id, self::SOURCE_IDENTITY_META_KEY, $source_identity );
				update_post_meta( $post_id, self::SOURCE_NAME_META_KEY, sanitize_text_field( (string) ( $parameters['source'] ?? '' ) ) );
				update_post_meta( $post_id, self::SOURCE_ID_META_KEY, sanitize_text_field( (string) ( $parameters['source_id'] ?? '' ) ) );
			}

			EventIdentity::recordItemShow( $post_id, $startDate, $engine );

			// Core skips meta_input on unchanged content. Reconcile attribution
			// here without replacing another source's provenance or erasing a
			// previously known URL when an import omits it.
			if ( ! $link_identity ) {
				$source_url = EventSourceUrl::sanitize( $engine->get( 'source_url' ) ?? $parameters['source_url'] ?? '' );
				if ( '' !== $source_url && update_post_meta( $post_id, self::SOURCE_URL_META_KEY, $source_url ) ) {
					CacheInvalidator::invalidate_event( $post_id );
				}
			}

			// Room lives outside block content, so reconcile it on no-change imports too.
			$room = sanitize_text_field( (string) ( $engine->get( 'room' ) ?? $parameters['room'] ?? '' ) );
			// An explicitly cleared room still counts as set for fill-only imports.
			$can_fill_room = ! $fill_only || ! metadata_exists( 'post', $post_id, '_event_room' );
			if ( '' !== $room && $can_fill_room ) {
				update_post_meta( $post_id, '_event_room', wp_slash( $room ) );
			}
			// A same-address venue match whose name adds a qualifier ("Off The
			// Rails Outdoors" at the "Off the Rails" address) is that venue's
			// room (#4292). It only fills an event that has no room yet.
			$derived_room = sanitize_text_field( (string) ( $venue_resolution['room'] ?? '' ) );
			if ( '' === $room && '' !== $derived_room && $can_fill_room && '' === get_post_meta( $post_id, '_event_room', true ) ) {
				update_post_meta( $post_id, '_event_room', wp_slash( $derived_room ) );
			}

			// 7. Content idempotency does not imply taxonomy or identity integrity.
			// Skip image work for unchanged content, but always reconcile indexed state.
			// Fill-only: a person's featured image and single-valued terms stay;
			// they are only set when currently empty. An image from an item that
			// lists several events is not evidence of any one of them.
			if ( $fill_only ? EventIdentity::itemIsSingleEvent( $engine ) && ! has_post_thumbnail( $post_id ) : 'no_change' !== $action ) {
				$this->processEventFeaturedImage( $post_id, $handler_config, $engine );
			}
			$keep_terms       = static fn( string $taxonomy ): bool => $fill_only && taxonomy_exists( $taxonomy ) && ! empty( wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) ) );
			$venue_assignment = $keep_terms( 'venue' ) ? array( 'success' => true ) : $this->taxonomy_assigner->processVenue( $post_id, $parameters, $engine, $handler_config, $venue_resolution );
			if ( empty( $venue_assignment['success'] ) ) {
				$warnings[] = (string) ( $venue_assignment['error'] ?? 'Venue assignment failed.' );
				do_action(
					'datamachine_log',
					'warning',
					'Event upsert completed without venue assignment',
					array(
						'post_id' => $post_id,
						'warning' => end( $warnings ),
					)
				);
			}
			if ( ! isset( $handler_config['explicit_promoter_ids'] ) && ! $keep_terms( 'promoter' ) ) {
				$this->taxonomy_assigner->processPromoter( $post_id, $parameters, $engine, $handler_config );
			}

			// Derive location from the event's actual venue city rather than the
			// pipeline's ingest center. processLocation returns true when it took
			// ownership of the location term (PRE_SELECTED mode), in which case the
			// generic taxonomy pass below must skip location so it doesn't
			// re-stamp the pipeline-center term. See data-machine-events#379.
			$location_handled = $keep_terms( 'location' ) || $this->taxonomy_assigner->processLocation( $post_id, $parameters, $engine, $handler_config );

			// Resolve the canonical eventType against the closed `event_type`
			// vocabulary. This owns the assignment; the generic taxonomy pass
			// below is always blocked for event_type. See #761, #792.
			if ( ! $keep_terms( \DataMachineEvents\Core\Event_Type_Taxonomy::TAXONOMY ) ) {
				$this->taxonomy_assigner->processEventType( $post_id, $parameters, $engine );
			}

			$handler_config_for_tax                                = $handler_config;
			$handler_config_for_tax['taxonomy_venue_selection']    = 'skip';
			$handler_config_for_tax['taxonomy_promoter_selection'] = 'skip';
			if ( $location_handled ) {
				$handler_config_for_tax['taxonomy_location_selection'] = 'skip';
			}
			// event_type is owned by the eventType parameter (processEventType
			// above), never by the generic pass — regardless of whether a value
			// was declared. See #792.
			$handler_config_for_tax[ 'taxonomy_' . \DataMachineEvents\Core\Event_Type_Taxonomy::TAXONOMY . '_selection' ] = 'skip';
			// Lineups accumulate across venue imports, artist feeds, and manual edits.
			// Core replaces terms, so retain these multi-valued event taxonomies on
			// updates and no_change repairs without changing fresh-create semantics.
			// Fill-only imports are append-only for every taxonomy.
			$performer_taxonomy = EventPerformers::taxonomy();
			$retained_terms     = array();
			$prior_performers   = 'created' !== $action ? $this->taxonomy_assigner->orderedPerformerIds( $post_id ) : array(
				'ids'     => array(),
				'ordered' => false,
			);
			if ( 'created' !== $action ) {
				foreach ( $fill_only ? get_object_taxonomies( Event_Post_Type::POST_TYPE ) : EventTermContributions::multiValuedTaxonomies() as $taxonomy ) {
					if ( ! taxonomy_exists( $taxonomy ) ) {
						continue;
					}
					$term_ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
					if ( is_wp_error( $term_ids ) ) {
						$lifecycle_result = $term_ids;
						return $this->lifecycleErrorResponse( $term_ids, $title );
					}
					$retained_terms[ $taxonomy ] = array_map( 'intval', $term_ids );
				}
			}

			$engine_data_array = $engine->all();
			// Normalize the actual generic-pass input, including its engine fallback.
			$performers    = $this->resolvePerformerBilling( $parameters, $engine, (string) ( $event_data['performer'] ?? '' ) );
			$is_own_source = '' !== $source_identity && ! $fill_only && ( 'created' === $action || $primary_identity === $source_identity );
			// An inferred or supplemented bill can add terms, but is not evidence of a withdrawal.
			$source_bill         = $is_own_source && $performers && $performers === $this->resolvePerformerBilling( array(), $engine, (string) ( $engine->get( 'performer' ) ?? '' ) );
			$performer_selection = 'skip';
			if ( '' !== $performer_taxonomy ) {
				$selection_key       = EventPerformers::selectionKey();
				$performer_selection = $handler_config_for_tax[ $selection_key ] ?? 'skip';
				if ( ! is_numeric( $performer_selection ) && ! in_array( $performer_selection, array( 'skip', 'ai_decides' ), true ) ) {
					$performer_selection = $this->taxonomy_assigner->normalizePerformers( array( $performer_selection ) )[0];
				}
				// Every billed performer is a performer of the event, so the
				// lineup is assigned below regardless of the flow's performer
				// selection (#3934); the generic pass must not replace it.
				$handler_config_for_tax[ $selection_key ] = 'skip';
			}
			$this->taxonomy_handler->processTaxonomies( $post_id, $parameters, $handler_config_for_tax, $engine_data_array );
			$performer_result = $this->taxonomy_assigner->assignPerformers( $post_id, $performers, $performer_selection, $this->taxonomy_handler );
			// The lineup was just written non-append, so core stored its billing
			// order; a pre-selected performer appended after it carries order 0.
			$incoming_performers = $this->taxonomy_assigner->orderedPerformerIds( $post_id )['ids'];
			if ( is_array( $performer_result ) && empty( $performer_result['success'] ) ) {
				do_action(
					'datamachine_log',
					'warning',
					'Event upsert performer assignment failed',
					array(
						'post_id' => $post_id,
						'error'   => $performer_result['error'] ?? '',
					)
				);
			}

			foreach ( array_filter( $explicit_terms, 'taxonomy_exists', ARRAY_FILTER_USE_KEY ) as $taxonomy => $names ) {
				$explicit_result = wp_set_object_terms( $post_id, $names, $taxonomy, true );
				if ( is_wp_error( $explicit_result ) ) {
					$lifecycle_result = $explicit_result;
					return $this->lifecycleErrorResponse( $explicit_result, $title );
				}
			}

			foreach ( $retained_terms as $taxonomy => $term_ids ) {
				if ( empty( $term_ids ) ) {
					continue;
				}
				$term_result = wp_set_object_terms( $post_id, $term_ids, $taxonomy, true );
				if ( is_wp_error( $term_result ) ) {
					$lifecycle_result = $term_result;
					return $this->lifecycleErrorResponse( $term_result, $title );
				}
			}

			// Explicit assignments replace organizer-derived and retained terms,
			// even when content is unchanged or the caller wants to clear the list.
			if ( isset( $handler_config['explicit_promoter_ids'] ) ) {
				$promoter_result = wp_set_object_terms( $post_id, $handler_config['explicit_promoter_ids'], 'promoter', false );
				if ( is_wp_error( $promoter_result ) ) {
					$lifecycle_result = $promoter_result;
					return $this->lifecycleErrorResponse( $promoter_result, $title );
				}
			}

			// Billing order: an existing ordered lineup keeps its order and new
			// performers follow; a legacy (unordered) lineup is led by the incoming
			// billing. Appended re-adds above otherwise land with term_order 0.
			$order_groups = $prior_performers['ordered']
				? array( $prior_performers['ids'], $incoming_performers )
				: array( $incoming_performers, $prior_performers['ids'] );
			$order_error  = $this->taxonomy_assigner->persistPerformerOrder( $post_id, ...$order_groups );
			if ( $order_error ) {
				$lifecycle_result = $order_error;
				return $this->lifecycleErrorResponse( $order_error, $title );
			}

			$flow_id   = (int) ( $engine->getJobContext()['flow_id'] ?? 0 );
			$bill_ids  = ! empty( $performer_result['success'] ) ? ( $performer_result['term_ids'] ?? array() ) : array();
			$selected  = $performer_result['selected_id'] ?? 0;
			$origin    = $is_own_source ? $source_identity : '';
			$confirmed = array_merge( $bill_ids, $selected ? array( $selected ) : array() );
			EventLineupGrowth::protect_shared( $post_id, array_intersect( $prior_performers['ids'], $bill_ids ), $origin, $flow_id );
			if ( $selected ) {
				EventLineupGrowth::protect_shared( $post_id, array( $selected ), '', 0 );
			}
			if ( $source_bill && ! empty( $performer_result['complete_bill'] ) && 'created' !== $action ) {
				$repair = new EventLineupRepair();
				$stale  = $repair->withdrawn_artists( $post_id, $origin, $flow_id, $confirmed, $bill_ids );
				if ( $stale ) {
					if ( $repair->remove_artists( $post_id, $stale ) ) {
						EventLineupGrowth::forget( $post_id, $stale );
					} else {
						$warnings[] = 'Event upsert could not remove withdrawn performers.';
					}
				}
			}
			if ( 'created' !== $action || '' !== $origin ) {
				$this->recordLineupGrowth( $post_id, $prior_performers['ids'], $retained_terms, $parameters, $engine, $origin, $source_bill && ! empty( $performer_result['complete_bill'] ) ? array_diff( $bill_ids, array( $selected ) ) : array(), 'created' === $action );
			}

			do_action( 'datamachine_event_taxonomy_processed', $post_id );

			if ( 'no_change' === $action ) {
				$lifecycle_result             = $this->successResponse(
					array(
						'post_id'  => $post_id,
						'post_url' => get_permalink( $post_id ),
						'action'   => 'no_change',
					) + ( $fill_only ? array( 'fill_only' => true ) : array() )
				);
				$lifecycle_result['warnings'] = $warnings;
				return $lifecycle_result;
			}

			// 9. Sync engine data for pipeline continuation (create path only).
			$job_id = (int) ( $parameters['job_id'] ?? 0 );
			if ( 'created' === $action && $job_id ) {
				datamachine_merge_engine_data(
					$job_id,
					array(
						'event_id'  => $post_id,
						'event_url' => get_permalink( $post_id ),
					)
				);
			}

			// 10. Log and return.
			$log_level = 'created' === $action ? 'info' : 'info';
			$log_msg   = 'created' === $action ? 'Created new event' : 'Updated existing event';
			do_action(
				'datamachine_log',
				$log_level,
				"Event Upsert: {$log_msg}",
				array(
					'post_id' => $post_id,
					'title'   => $title,
				)
			);

			$lifecycle_result             = $this->successResponse(
				array(
					'post_id'  => $post_id,
					'post_url' => get_permalink( $post_id ),
					'action'   => $action,
				) + ( $fill_only ? array(
					'fill_only'     => true,
					'filled_fields' => $fill_merge['filled'],
				) : array() )
			);
			$lifecycle_result['warnings'] = $warnings;
			return $lifecycle_result;
		} catch ( \Throwable $throwable ) {
			$lifecycle_result = new \WP_Error( 'event_upsert_persistence_exception', 'Event persistence failed unexpectedly.', array( 'exception' => get_class( $throwable ) ) );
			throw $throwable;
		} finally {
			/**
			 * Fires after the canonical event persistence lifecycle completes.
			 *
			 * @param array                $context Event persistence context.
			 * @param int                  $post_id Persisted post ID, or zero before persistence.
			 * @param array|\WP_Error|null $result  Success response, failure, or null on an unexpected abort.
			 */
			do_action( 'datamachine_events_after_event_upsert_persistence', $context, $post_id, $lifecycle_result );
		}
	}

	/**
	 * Record the artists this import added to an event.
	 *
	 * Bookkeeping for the daily lineup check (#4541): a failure is logged and
	 * never changes the import or its result.
	 *
	 * @param int                  $post_id       Event post ID.
	 * @param int[]                $prior_artists Artist term IDs before the import.
	 * @param array<string, int[]> $prior_terms   Term IDs before the import by taxonomy.
	 * @param array                $parameters    Event parameters.
	 * @param EngineData           $engine        Engine data.
	 * @param string               $identity      Proven primary source identity, or empty.
	 * @param int[]                $billed        Added IDs attributable to the bill, not configuration.
	 * @param bool                 $initial       Whether this import created the event.
	 */
	private function recordLineupGrowth( int $post_id, array $prior_artists, array $prior_terms, array $parameters, EngineData $engine, string $identity, array $billed, bool $initial ): void {
		try {
			$added = array_diff( $this->taxonomy_assigner->orderedPerformerIds( $post_id )['ids'], $prior_artists );
			if ( ! $added && ! $this->hasAddedTerms( $post_id, $prior_terms ) ) {
				return;
			}
			$lineup     = '' !== $identity ? EventPerformers::fromPayload( EventPerformers::enginePayload( $engine ) ) : array();
			$owned      = '' !== $identity && ! EventOwnership::isHumanOwned( $post_id ) ? array_intersect( $added, $billed ) : array();
			$provenance = array(
				'source'  => sanitize_text_field( (string) ( $parameters['source'] ?? '' ) ),
				'flow_id' => (int) ( $engine->getJobContext()['flow_id'] ?? 0 ),
				'job_id'  => (int) ( $parameters['job_id'] ?? 0 ),
				'lineup'  => implode( ' | ', array_filter( $lineup, 'is_string' ) ),
				'initial' => $initial,
			);
			if ( $owned ) {
				EventLineupGrowth::record( $post_id, $owned, $provenance + array( 'identity' => $identity ) );
			}
			if ( ! $owned || array_diff( $added, $owned ) ) {
				EventLineupGrowth::record( $post_id, array_diff( $added, $owned ), $provenance );
			}
		} catch ( \Throwable $throwable ) {
			do_action(
				'datamachine_log',
				'warning',
				'Event upsert could not record added artists',
				array(
					'post_id' => $post_id,
					'error'   => $throwable->getMessage(),
				)
			);
		}
	}

	/**
	 * Whether an event has multi-valued terms, other than performers, that it did not have before.
	 *
	 * @param int                  $post_id     Event post ID.
	 * @param array<string, int[]> $prior_terms Term IDs before the import by taxonomy.
	 */
	private function hasAddedTerms( int $post_id, array $prior_terms ): bool {
		foreach ( EventTermContributions::multiValuedTermTaxonomies() as $taxonomy ) {
			$term_ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $term_ids ) && array_diff( array_map( 'intval', $term_ids ), $prior_terms[ $taxonomy ] ?? array() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Terms the handler config assigns whatever the import says.
	 *
	 * `explicit_terms` maps taxonomies to term names; a malformed map is
	 * ignored. Taxonomies the upsert resolves by its own rules are left out.
	 *
	 * @param array $handler_config Handler configuration.
	 * @return array<string, string[]>
	 */
	private static function explicitTerms( array $handler_config ): array {
		$terms = EventTermContributions::terms( $handler_config['explicit_terms'] ?? array() ) ?? array();
		return array_diff_key( $terms, array_flip( self::resolvedTaxonomies() ) );
	}

	/**
	 * Taxonomies the upsert resolves by its own rules; `explicit_terms` ignores them.
	 *
	 * @return string[]
	 */
	public static function resolvedTaxonomies(): array {
		return array( 'venue', 'promoter', 'location', \DataMachineEvents\Core\Event_Type_Taxonomy::TAXONOMY, EventPerformers::taxonomy() );
	}

	/** Preserve a lifecycle WP_Error while retaining the handler array contract. */
	private function lifecycleErrorResponse( \WP_Error $error, string $title ): array {
		$response               = $this->errorResponse( $error->get_error_message(), array( 'title' => $title ) );
		$data                   = $error->get_error_data();
		$data                   = is_array( $data ) ? $data : array();
		$response['error_code'] = $error->get_error_code();
		$response['error_data'] = $data;
		$response['status']     = (int) ( $data['status'] ?? 400 );
		$response['retryable']  = ! empty( $data['retryable'] ) || ! empty( $data['transient'] ) || $response['status'] >= 500;
		$response['transient']  = ! empty( $data['transient'] ) || $response['retryable'];
		$response['rule']       = $data['rule'] ?? null;
		return $response;
	}

	/**
	 * Resolve a caller-supplied source identity before domain deduplication.
	 *
	 * @param string $source_identity Stable hashed source identity.
	 * @return int|\WP_Error Matching event ID, zero, or an ambiguous claimant conflict.
	 */
	public static function findExistingEventBySourceIdentity( string $source_identity ): int|\WP_Error {
		if ( '' === $source_identity ) {
			return 0;
		}

		// Primary claims, plus secondary links recorded by fill-only imports of
		// human-owned events (#3910). Separate queries keep each lookup on a
		// single meta key.
		$posts = array();
		foreach ( array( self::SOURCE_IDENTITY_META_KEY, EventOwnership::LINKED_SOURCE_IDENTITY_META_KEY ) as $meta_key ) {
			$query = new \WP_Query(
				array(
					'post_type'      => Event_Post_Type::POST_TYPE,
					'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_query'     => array(
						array(
							'key'   => $meta_key,
							'value' => $source_identity,
						),
					),
				)
			);
			$posts = array_merge( $posts, $query->posts );
		}

		if ( empty( $posts ) ) {
			return 0;
		}

		$claimant_ids = array_values(
			array_unique(
				array_map(
					static fn( $post ): int => absint( $post instanceof \WP_Post ? $post->ID : $post ),
					$posts
				)
			)
		);
		// A merged loser and its winner are one claim, not competing owners.
		// Keep the loser as the lookup result while it exists so the existing
		// merge-following path retains its no-write replay behavior.
		// If the winner was subsequently trashed, retain the original source
		// post's existing restore-on-reimport behavior, not the inherited link.
		foreach ( $claimant_ids as $claimant_id ) {
			$target_id = (int) get_post_meta( $claimant_id, EventMergeHelper::MERGED_INTO_META_KEY, true );
			if ( $target_id && 'trash' === get_post_status( $target_id )
				&& ! EventMergeHelper::resolveMergedWinner( $claimant_id )
				&& (string) get_post_meta( $target_id, self::SOURCE_IDENTITY_META_KEY, true ) !== $source_identity ) {
				$claimant_ids = array_values( array_diff( $claimant_ids, array( $target_id ) ) );
			}
		}
		$canonical_claims = array();
		foreach ( $claimant_ids as $claimant_id ) {
			$winner_id    = EventMergeHelper::resolveMergedWinner( $claimant_id );
			$canonical_id = $winner_id ?: $claimant_id;
			if ( ! isset( $canonical_claims[ $canonical_id ] ) || $canonical_id !== $claimant_id ) {
				$canonical_claims[ $canonical_id ] = $claimant_id;
			}
		}
		$claimant_ids = array_values( $canonical_claims );
		if ( count( $claimant_ids ) > 1 ) {
			sort( $claimant_ids, SORT_NUMERIC );
			return new \WP_Error(
				'event_source_claimant_ambiguous',
				'Multiple canonical events claim the source identity.',
				array(
					'status'       => 409,
					'claimant_ids' => $claimant_ids,
				)
			);
		}

		return (int) reset( $claimant_ids );
	}

	/**
	 * Reconcile an explicit event candidate with the stable source claimant.
	 *
	 * This runs under the source advisory lock, immediately before canonical
	 * duplicate detection and persistence.
	 *
	 * @param string $source_identity Stable hashed source identity.
	 * @param int    $candidate_id    Existing canonical event candidate.
	 * @param string $source          Stable source namespace.
	 * @param string $source_id       Stable item ID within the source.
	 * @return int|\WP_Error Resolved event ID, zero, or a typed conflict.
	 */
	private function resolveExistingEventCandidate( string $source_identity, int $candidate_id, string $source, string $source_id ): int|\WP_Error {
		$claimant_id = $this->findExistingEventBySourceIdentity( $source_identity );
		if ( is_wp_error( $claimant_id ) ) {
			return $claimant_id;
		}
		if ( $candidate_id <= 0 ) {
			return $claimant_id;
		}

		$candidate = get_post( $candidate_id );
		if ( ! $candidate instanceof \WP_Post ) {
			return new \WP_Error(
				'event_candidate_not_found',
				'The existing event candidate was not found.',
				array( 'status' => 404 )
			);
		}
		if ( Event_Post_Type::POST_TYPE !== $candidate->post_type ) {
			return new \WP_Error(
				'event_candidate_wrong_post_type',
				'The existing event candidate has the wrong post type.',
				array( 'status' => 409 )
			);
		}
		if ( $claimant_id > 0 && $claimant_id !== $candidate_id ) {
			return new \WP_Error(
				'event_source_claimant_conflict',
				'The source identity is already claimed by a different canonical event.',
				array(
					'status'       => 409,
					'claimant_id'  => $claimant_id,
					'candidate_id' => $candidate_id,
				)
			);
		}

		// A human-owned candidate keeps its own primary source fields; the
		// import only links to it, so a differing primary source is no conflict.
		if ( EventOwnership::linksSourceIdentity( $candidate_id, $source_identity ) || EventOwnership::isHumanOwned( $candidate_id ) ) {
			return $candidate_id;
		}

		$expected_meta = array(
			self::SOURCE_IDENTITY_META_KEY => $source_identity,
			self::SOURCE_NAME_META_KEY     => $source,
			self::SOURCE_ID_META_KEY       => $source_id,
		);
		foreach ( $expected_meta as $meta_key => $expected_value ) {
			foreach ( get_post_meta( $candidate_id, $meta_key, false ) as $stored_value ) {
				$stored_value = (string) $stored_value;
				if ( '' !== $stored_value && $stored_value !== $expected_value ) {
					return new \WP_Error(
						'event_candidate_source_metadata_conflict',
						'The existing event candidate has conflicting canonical source metadata.',
						array(
							'status'   => 409,
							'meta_key' => $meta_key,
						)
					);
				}
			}
		}

		return $candidate_id;
	}

	/**
	 * Whether an import matching an existing event must run fill-only.
	 *
	 * An item that can list several events is a secondary mention of each show,
	 * so it never replaces values on any existing event, including one an
	 * earlier run of the same item created (#4528).
	 *
	 * Human-owned events are fill-only, except a submitter's own resubmission:
	 * an upsert carrying submission context that resolved through the event's
	 * own primary source identity keeps full-update semantics so a person can
	 * correct what they submitted.
	 *
	 * @param int        $post_id         Matched event ID.
	 * @param string     $source_identity Incoming source identity.
	 * @param EngineData $engine          Engine data.
	 * @return bool
	 */
	private function isFillOnlyMatch( int $post_id, string $source_identity, EngineData $engine ): bool {
		if ( ! EventIdentity::itemIsSingleEvent( $engine ) ) {
			return true;
		}

		if ( ! EventOwnership::isHumanOwned( $post_id ) ) {
			return false;
		}

		return ! ( is_array( $engine->get( 'submission' ) )
			&& '' !== $source_identity
			&& (string) get_post_meta( $post_id, self::SOURCE_IDENTITY_META_KEY, true ) === $source_identity );
	}

	/**
	 * Event-details attributes a fill-only import must not fill.
	 *
	 * A container item's show can match an event that starts at another time.
	 * Its schedule then describes a different clock than the stored start, so
	 * pairing its end time with that start would be wrong (#4528).
	 *
	 * @param int        $post_id Matched event ID.
	 * @param string     $start   Incoming start date or datetime.
	 * @param EngineData $engine  Engine data.
	 * @return string[] Attribute names.
	 */
	private function fillOnlySkippedAttributes( int $post_id, string $start, EngineData $engine ): array {
		if ( EventIdentity::itemIsSingleEvent( $engine ) ) {
			return array();
		}

		$dates    = \DataMachineEvents\Core\EventDatesTable::get( $post_id );
		$stored   = $dates ? (string) $dates->start_datetime : '';
		$incoming = strtotime( $start );
		if ( '' === $stored || str_ends_with( $stored, ' 00:00:00' ) || ( false !== $incoming && strtotime( $stored ) === $incoming ) ) {
			return array();
		}

		return array( 'startTime', 'endDate', 'endTime', 'occurrenceDates', 'previousStartDate' );
	}

	/**
	 * Acquire deterministic MySQL advisory locks for an event identity.
	 *
	 * A concrete source lock serializes updates even when source data changes its
	 * title, date, or venue. Canonical venue/time locks serialize different feeds
	 * whose fuzzy titles can resolve to the same event. Keys are globally sorted
	 * before acquisition so overlapping key sets cannot deadlock each other.
	 *
	 * MySQL advisory locks are:
	 * - Per-connection (each PHP-FPM worker has its own connection)
	 * - Automatically released on connection close (no leak risk)
	 * - Non-blocking for unrelated events (different lock keys)
	 *
	 * @since 0.17.3
	 * @param string $title           Event title.
	 * @param string $venue           Event venue.
	 * @param string $startDate       Event start date or datetime.
	 * @param string $source_identity Optional stable source identity.
	 * @param array  $venue_context   Venue address geography.
	 * @param int    $candidate_id    Existing canonical event candidate.
	 * @param int    $venue_term_id   Venue term from EventIdentity (0 when unresolved).
	 * @return array|null The acquired lock keys, or null on timeout/error.
	 */
	private function acquireUpsertLocks( string $title, string $venue, string $startDate, string $source_identity = '', array $venue_context = array(), int $candidate_id = 0, int $venue_term_id = 0 ): ?array {
		global $wpdb;

		$lock_keys = $this->buildUpsertLockKeys( $title, $venue, $startDate, $source_identity, $venue_context, $candidate_id, $venue_term_id );
		$acquired  = array();
		$deadline  = microtime( true ) + 10;
		$complete  = false;

		try {
			foreach ( $lock_keys as $lock_key ) {
				$timeout = max( 0, (int) ceil( $deadline - microtime( true ) ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_key, $timeout ) );

				if ( '1' === (string) $result ) {
					$acquired[] = $lock_key;
					continue;
				}

				do_action(
					'datamachine_log',
					'warning',
					'Event Upsert: Advisory lock unavailable; returning retryable failure',
					array(
						'lock_key'  => $lock_key,
						'lock_keys' => $lock_keys,
						'title'     => $title,
						'startDate' => $startDate,
						'result'    => null === $result ? 'error' : 'timeout',
					)
				);

				return null;
			}

			$complete = true;

			return $acquired;
		} catch ( \Throwable $throwable ) {
			do_action(
				'datamachine_log',
				'warning',
				'Event Upsert: Advisory lock acquisition failed; returning retryable failure',
				array(
					'lock_keys' => $lock_keys,
					'acquired'  => $acquired,
					'title'     => $title,
					'startDate' => $startDate,
					'exception' => $throwable->getMessage(),
				)
			);

			return null;
		} finally {
			if ( ! $complete ) {
				$this->releaseUpsertLocks( $acquired );
			}
		}
	}

	/**
	 * Build globally ordered source and canonical collision-domain lock keys.
	 *
	 * Known times acquire their own two-hour bucket and its predecessor. This is a
	 * conservative adjacent-bucket collision domain, not an exact two-hour range:
	 * starts beyond 120 minutes can briefly serialize when their bucket sets overlap.
	 * Fuzzy equivalence has no exact narrow key, so that bounded false contention is
	 * the correctness tradeoff. Different venue/geography scopes and distant bucket
	 * sets remain parallel. An unknown time acquires 12 venue/day buckets so it
	 * overlaps any time-aware equivalent. Unknown venues include a stable title
	 * prefix fingerprint so venue-less events remain bounded.
	 *
	 * @param string $title           Event title.
	 * @param string $venue           Event venue.
	 * @param string $startDate       Event start date or datetime.
	 * @param string $source_identity Optional stable source identity.
	 * @param array  $venue_context   Venue address geography.
	 * @param int    $candidate_id    Existing canonical event candidate.
	 * @param int    $venue_term_id   Venue term from EventIdentity. When set it
	 *                                is the venue scope; the name is not re-resolved.
	 * @return array Ordered advisory lock keys.
	 */
	private function buildUpsertLockKeys( string $title, string $venue, string $startDate, string $source_identity = '', array $venue_context = array(), int $candidate_id = 0, int $venue_term_id = 0 ): array {
		$blog_id   = get_current_blog_id();
		$date_only = self::extractDateForQuery( $startDate );
		$identity  = $venue_term_id > 0
			? array( 'term_id' => $venue_term_id )
			: \DataMachineEvents\Core\Venue_Taxonomy::resolve_venue_identity( $venue, $venue_context );

		if ( ! empty( $identity['term_id'] ) ) {
			$venue_scopes = array( 'term:' . (int) $identity['term_id'] );
		} elseif ( '' !== trim( $venue ) ) {
			$venue_scopes = array( 'name:' . EventIdentifierGenerator::normalizeBasic( $venue ) );
		} else {
			$normalized_title = EventIdentifierGenerator::normalizeTitle( $title );
			$title_tokens     = array_slice( array_filter( explode( ' ', $normalized_title ) ), 0, 3 );
			$venue_scopes     = array( 'unknown:' . implode( ' ', $title_tokens ) );
		}

		$normalized_address = \DataMachineEvents\Core\Venue_Taxonomy::normalize_address_for_matching(
			(string) ( $venue_context['address'] ?? '' )
		);
		if ( '' !== $normalized_address ) {
			// Address is intentionally independent of optional city/state/country.
			// Partial source geography must still converge on the same physical key.
			$venue_scopes[] = 'geo:address:' . $normalized_address;
		}
		$venue_scopes = array_values( array_unique( $venue_scopes ) );

		$domains = array();
		if ( '' !== $source_identity ) {
			$domains[] = 'source|' . $blog_id . '|' . $source_identity;
		}
		if ( $candidate_id > 0 ) {
			$domains[] = 'candidate|' . $blog_id . '|' . $candidate_id;
		}

		if ( preg_match( '/\b(\d{1,2}):(\d{2})/', $startDate, $matches ) ) {
			$minutes = ( (int) $matches[1] * 60 ) + (int) $matches[2];
			$bucket  = (int) floor( $minutes / 120 );
			foreach ( $venue_scopes as $venue_scope ) {
				foreach ( array( $bucket - 1, $bucket ) as $time_bucket ) {
					$domains[] = 'canonical|' . $blog_id . '|' . $date_only . '|' . $venue_scope . '|time:' . $time_bucket;
				}
			}
		} else {
			foreach ( $venue_scopes as $venue_scope ) {
				foreach ( range( 0, 11 ) as $time_bucket ) {
					$domains[] = 'canonical|' . $blog_id . '|' . $date_only . '|' . $venue_scope . '|time:' . $time_bucket;
				}
			}
		}

		$lock_keys = array_map(
			static fn( string $domain ): string => 'dme:' . md5( $domain ),
			array_unique( $domains )
		);
		sort( $lock_keys, SORT_STRING );

		return $lock_keys;
	}

	/**
	 * Release acquired MySQL advisory locks.
	 *
	 * @since 0.17.3
	 * @param array $lock_keys Lock keys to release.
	 */
	private function releaseUpsertLocks( array $lock_keys ): void {
		global $wpdb;

		foreach ( array_reverse( $lock_keys ) as $lock_key ) {
			try {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_key ) );
			} catch ( \Throwable $throwable ) {
				do_action(
					'datamachine_log',
					'warning',
					'Event Upsert: Advisory lock release failed',
					array(
						'lock_key'  => $lock_key,
						'exception' => $throwable->getMessage(),
					)
				);
			}
		}
	}

	/**
	 * Extract just the date portion (YYYY-MM-DD) from a datetime string.
	 *
	 * Used for date-scoped queries and advisory-lock key derivation.
	 *
	 * @param string $datetime Datetime or date string.
	 * @return string Date portion only (YYYY-MM-DD).
	 */
	private static function extractDateForQuery( string $datetime ): string {
		// Handle both "2026-03-20" and "2026-03-20 21:00:00" and "2026-03-20T21:00:00"
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2})/', $datetime, $matches ) ) {
			return $matches[1];
		}
		return $datetime;
	}

	/**
	 * Compose the time-aware identity used by duplicate detection.
	 *
	 * @param string $start_date Event start date or datetime.
	 * @param string $start_time Event start time when stored separately.
	 * @return string Date or datetime suitable for duplicate comparison.
	 */
	private static function composeIdentityStart( string $start_date, string $start_time ): string {
		if ( '' === $start_time || preg_match( '/\d{2}:\d{2}/', $start_date ) ) {
			return $start_date;
		}

		return trim( $start_date ) . ' ' . trim( $start_time );
	}

	/**
	 * Resolve post author for event creation.
	 *
	 * When an event is submitted by a user, their user_id is stored in
	 * initial_data['submission']['user_id'] and takes priority over handler
	 * config defaults so submitted events are attributed to the submitter.
	 *
	 * For genuine automation (no submission context), the author resolves to:
	 *   1. An explicitly-configured author (system-wide default_author_id, then
	 *      per-handler post_author) — respected when set.
	 *   2. A consumer-provided fallback author via
	 *      `data_machine_events_fallback_author_id`.
	 *   3. WordPressSettingsResolver (logged-in user / first admin) — last
	 *      resort when no fallback policy provides an author.
	 *
	 * @param array      $handler_config Handler configuration.
	 * @param EngineData $engine         Engine snapshot helper.
	 * @return int Post author ID.
	 */
	private function resolvePostAuthor( array $handler_config, EngineData $engine ): int {
		// 1. Submission user_id (human submitter) — highest priority.
		$submission = $engine->get( 'submission' );

		if ( is_array( $submission ) && ! empty( $submission['user_id'] ) ) {
			$submitter_id = (int) $submission['user_id'];
			if ( $submitter_id > 0 && get_userdata( $submitter_id ) ) {
				return $submitter_id;
			}
		}

		// 2. Explicit author configuration (system default, then handler
		//    override). Per-flow post_author wins over the bot default so an
		//    operator can still pin a specific author on a flow.
		$explicit = $this->resolve_explicit_author_id( $handler_config );
		if ( $explicit > 0 ) {
			return $explicit;
		}

		/**
		 * Filter the fallback post author for automated event imports.
		 *
		 * Return a positive user ID to apply a consumer-specific authorship
		 * policy. The default of 0 leaves WordPress to resolve its usual
		 * logged-in-user or first-administrator fallback.
		 *
		 * @param int        $author_id     Fallback author ID. Default 0.
		 * @param array      $handler_config Handler configuration.
		 * @param EngineData $engine        Engine snapshot helper.
		 */
		$fallback_author_id = (int) apply_filters( 'data_machine_events_fallback_author_id', 0, $handler_config, $engine );
		if ( $fallback_author_id > 0 ) {
			return $fallback_author_id;
		}

		// 4. Last resort: generic resolver (logged-in user / first admin).
		return WordPressSettingsResolver::getPostAuthor( $handler_config );
	}

	/**
	 * Resolve an explicitly-configured author id, if any.
	 *
	 * Mirrors the config-first portion of WordPressSettingsResolver::getPostAuthor():
	 * system-wide default_author_id, then handler-specific post_author. Returns 0
	 * when neither is set. Extracted so resolvePostAuthor() can apply a fallback
	 * policy without re-running the resolver's first-admin fallback.
	 *
	 * @param array $handler_config Handler configuration.
	 * @return int Explicitly-configured author id, or 0 if none.
	 */
	private function resolve_explicit_author_id( array $handler_config ): int {
		$wp_settings = PluginSettings::get( 'wordpress_settings', array() );
		$default     = (int) ( $wp_settings['default_author_id'] ?? 0 );
		if ( $default > 0 ) {
			return $default;
		}

		return (int) ( $handler_config['post_author'] ?? 0 );
	}

	/**
	 * Build meta_input array for the DM core upsert ability.
	 *
	 * Currently handles submission metadata only. Event-specific meta
	 * (datetimes, ticket URL) is managed by event-dates-sync hooks.
	 *
	 * @param array      $event_data Event data.
	 * @param array      $parameters Tool parameters.
	 * @param EngineData $engine     Engine data.
	 * @return array Meta key/value pairs.
	 */
	private function buildEventMetaInput( array $event_data, array $parameters, EngineData $engine ): array {
		$meta_input      = array();
		$source_identity = (string) ( $parameters['source_identity'] ?? '' );

		if ( '' !== $source_identity ) {
			$meta_input[ self::SOURCE_IDENTITY_META_KEY ] = $source_identity;
			$meta_input[ self::SOURCE_NAME_META_KEY ]     = sanitize_text_field( (string) ( $parameters['source'] ?? '' ) );
			$meta_input[ self::SOURCE_ID_META_KEY ]       = sanitize_text_field( (string) ( $parameters['source_id'] ?? '' ) );
		}

		$submission = $engine->get( 'submission' );
		if ( is_array( $submission ) ) {
			if ( ! empty( $submission['user_id'] ) ) {
				$meta_input['_datamachine_submitted_by'] = (int) $submission['user_id'];
			}
			if ( ! empty( $submission['contact_name'] ) ) {
				$meta_input['_datamachine_submitter_name'] = sanitize_text_field( $submission['contact_name'] );
			}
			if ( ! empty( $submission['contact_email'] ) ) {
				$meta_input['_datamachine_submitter_email'] = sanitize_email( $submission['contact_email'] );
			}
		}

		return $meta_input;
	}

	/**
	 * Strip schedule/price noise from a title and keep what it carried.
	 *
	 * "Sean Smith 6-9pm" becomes "Sean Smith" with endTime 21:00. "David
	 * Peterson $20" becomes "David Peterson" with price $20. Recovered values
	 * only fill fields the source left empty. An end time is only used when
	 * it falls later on the same day as a known start time, because a
	 * "10pm-1am" range has no endDate to carry the rollover. Runs before
	 * identity, locking, and duplicate detection so every consumer keys on
	 * the clean title. See issue #932.
	 *
	 * @param string     $title      Decoded, sanitized title.
	 * @param array      $parameters AI parameters (filled by reference).
	 * @param EngineData $engine     Engine data.
	 * @return string Clean title.
	 */
	private function cleanTitleNoise( string $title, array &$parameters, EngineData $engine ): string {
		$cleaned = EventTitleCleaner::clean( $title );
		if ( ! $cleaned['changed'] ) {
			return $title;
		}

		$has_value = static function ( string $field ) use ( $parameters, $engine ): bool {
			$value = $engine->get( $field ) ?? $parameters[ $field ] ?? '';
			return '' !== trim( (string) $value );
		};

		if ( '' !== $cleaned['price'] && ! $has_value( 'price' ) ) {
			$parameters['price'] = $cleaned['price'];
		}

		$start_time = trim( (string) ( $engine->get( 'startTime' ) ?? $parameters['startTime'] ?? '' ) );
		$end_date   = trim( (string) ( $engine->get( 'endDate' ) ?? $parameters['endDate'] ?? '' ) );
		if ( '' !== $cleaned['end_time'] && '' !== $start_time && '' === $end_date && ! $has_value( 'endTime' )
			&& strtotime( '1970-01-01 ' . $cleaned['end_time'] ) > strtotime( '1970-01-01 ' . $start_time ) ) {
			$parameters['endTime'] = $cleaned['end_time'];
		}

		do_action(
			'datamachine_log',
			'debug',
			'Event title schedule/price noise removed',
			array(
				'original' => $title,
				'cleaned'  => $cleaned['title'],
				'end_time' => $parameters['endTime'] ?? '',
				'price'    => $parameters['price'] ?? '',
			)
		);

		return $cleaned['title'];
	}

	/**
	 * Build event data by merging engine data with AI parameters.
	 *
	 * Engine data takes precedence since AI only received parameters
	 * for fields not already in engine data (filtered at definition time).
	 *
	 * @param array $parameters AI-provided parameters
	 * @param array $handler_config Handler configuration
	 * @param EngineData $engine Engine data helper
	 * @return array Merged event data
	 */
	private function buildEventData( array $parameters, array $handler_config, EngineData $engine, int $existing_post_id = 0 ): array {
		$event_data = array(
			'title'       => sanitize_text_field( TextNormalization::decode_entities( (string) ( $parameters['title'] ?? $engine->get( 'title' ) ?? '' ) ) ),
			'description' => $parameters['description'] ?? '',
		);

		// Engine data takes precedence - use schema providers as single source of truth
		$schema_fields     = EventSchemaProvider::getFieldKeys();
		$venue_fields      = VenueParameterProvider::getParameterKeys();
		$all_engine_fields = array_unique( array_merge( $schema_fields, $venue_fields ) );

		foreach ( $all_engine_fields as $field ) {
			// The AI-written title is the one identity and dedup were keyed
			// on; the raw source title only fills in when the AI gave none.
			if ( 'title' === $field && '' !== $event_data['title'] ) {
				continue;
			}
			$value = $engine->get( $field );
			if ( null !== $value && '' !== $value ) {
				// Free-text fields carry the same entity-encoding risk as the
				// title (issue #844); dates, enums, and URLs must not be
				// decoded.
				$event_data[ $field ] = self::is_decodable_text_field( $field )
					? TextNormalization::decode_entities( (string) $value )
					: $value;
			}
		}

		// AI parameters fill in remaining fields
		$array_fields = EventSchemaProvider::getArrayFieldKeys();
		foreach ( $schema_fields as $field ) {
			if ( ! isset( $event_data[ $field ] ) && ! empty( $parameters[ $field ] ) ) {
				if ( 'ticketUrl' === $field ) {
					$event_data[ $field ] = trim( $parameters[ $field ] );
				} elseif ( in_array( $field, $array_fields, true ) ) {
					// Array-typed schema fields must never reach the scalar
					// path below: `(string) array( '2026-01-01' )` yields the
					// literal "Array", so the value was destroyed before it
					// was ever stored. Sanitise each member instead.
					$value                = $parameters[ $field ];
					$event_data[ $field ] = is_array( $value )
						? array_values(
							array_filter(
								array_map(
									static fn( $item ) => sanitize_text_field( TextNormalization::decode_entities( (string) $item ) ),
									$value
								),
								static fn( $item ) => '' !== $item
							)
						)
						: array();
				} else {
					// Decode before sanitizing so entity-hidden markup is
					// stripped rather than stored (issue #844).
					$event_data[ $field ] = sanitize_text_field( TextNormalization::decode_entities( (string) $parameters[ $field ] ) );
				}
			}
		}

		// The engine loop above can overwrite the title with the raw source
		// value. Re-apply the same sanitize + noise cleaning executeUpsert()
		// used for identity, so the stored title matches the deduped one
		// (issue #932).
		if ( isset( $event_data['title'] ) ) {
			$event_data['title'] = EventTitleCleaner::clean( sanitize_text_field( TextNormalization::decode_entities( (string) $event_data['title'] ) ) )['title'];
		}

		// Handler config venue override (highest priority)
		if ( ! empty( $handler_config['venue'] ) ) {
			$event_data['venue'] = $handler_config['venue'];
		}

		// Persist datetime values from meta as system-level fallbacks
		// The job's post_id describes this event only when the item is one event;
		// otherwise an earlier call for a different event may have written it.
		$engine_post_id   = EventIdentity::itemIsSingleEvent( $engine ) ? $engine->get( 'post_id' ) : null;
		$resolved_post_id = $existing_post_id > 0 ? $existing_post_id : ( $engine_post_id ?? $parameters['post_id'] ?? 0 );
		if ( ! empty( $resolved_post_id ) ) {
			$this->preserveKnownTimes( (int) $resolved_post_id, $event_data );
			$this->hydrateStartDateFromMeta( (int) $resolved_post_id, $event_data );
			$this->hydrateEndDateFromMeta( (int) $resolved_post_id, $event_data );
		}

		return $event_data;
	}

	/**
	 * Whether an event field is free text that may carry HTML entities.
	 *
	 * Deliberately excludes URLs (decoding "&amp;" in a query string changes
	 * the URL), dates/times (digits only), enums and closed vocabularies
	 * (eventStatus, performerType, eventType, …), arrays (occurrenceDates),
	 * and coordinate/timezone identifiers. Decoding is a byte-level no-op for
	 * entity-free text, but the allowlist documents intent and keeps future
	 * fields from being silently decoded.
	 *
	 * @param string $field Event or venue field key.
	 * @return bool True when the field is decodable free text.
	 */
	private static function is_decodable_text_field( string $field ): bool {
		return in_array(
			$field,
			array(
				'title',
				'venue',
				'venueAddress',
				'venueCity',
				'venueState',
				'venueZip',
				'venueCountry',
				'venuePhone',
				'venueCapacity',
				'performer',
				'organizer',
				'price',
			),
			true
		);
	}

	/** Keep a known occurrence's schedule when a reimport has no reliable start. */
	private function preserveKnownTimes( int $post_id, array &$event_data ): void {
		$dates = \DataMachineEvents\Core\EventDatesTable::get( $post_id );
		if ( ! $dates || empty( $event_data['startDate'] ) ) {
			return;
		}
		$start    = self::composeIdentityStart( $event_data['startDate'], (string) ( $event_data['startTime'] ?? '' ) );
		$midnight = EventDuplicateStrategy::isMidnight( $start );
		if ( self::extractDateForQuery( $start ) !== substr( $dates->start_datetime, 0, 10 )
			|| ( preg_match( '/\d{2}:\d{2}/', $start ) && ! $midnight )
			|| str_ends_with( $dates->start_datetime, ' 00:00:00' ) ) {
			return;
		}

		$event_data['startDate'] = substr( $dates->start_datetime, 0, 10 );
		$event_data['startTime'] = substr( $dates->start_datetime, 11 );
		// Keep the known start and end together rather than splicing the end
		// from a placeholder midnight range onto a known start.
		$end_time = (string) ( $event_data['endTime'] ?? '' );
		if ( '' !== (string) $dates->end_datetime && ( $midnight || in_array( $end_time, array( '', '23:59', '23:59:59' ), true ) ) ) {
			$event_data['endDate'] = substr( $dates->end_datetime, 0, 10 );
			$event_data['endTime'] = substr( $dates->end_datetime, 11 );
		}
	}

	private function hydrateStartDateFromMeta( int $post_id, array &$event_data ): void {
		if ( ! empty( $event_data['startDate'] ) && array_key_exists( 'startTime', $event_data ) ) {
			return;
		}

		$dates          = \DataMachineEvents\Core\EventDatesTable::get( $post_id );
		$start_datetime = $dates ? $dates->start_datetime : '';
		if ( empty( $start_datetime ) ) {
			return;
		}

		$date_obj = date_create( $start_datetime );
		if ( ! $date_obj ) {
			return;
		}

		if ( empty( $event_data['startDate'] ) ) {
			$event_data['startDate'] = $date_obj->format( 'Y-m-d' );
		}

		if ( ! array_key_exists( 'startTime', $event_data ) ) {
			$time = $date_obj->format( 'H:i:s' );
			if ( '00:00:00' !== $time ) {
				$event_data['startTime'] = $time;
			}
		}
	}

	private function hydrateEndDateFromMeta( int $post_id, array &$event_data ): void {
		// An incoming end time without a date belongs to the incoming start,
		// not the previously indexed end date (which may be from a reschedule).
		if ( array_key_exists( 'endTime', $event_data )
			&& ( ! empty( $event_data['endDate'] ) || '' !== trim( (string) $event_data['endTime'] ) ) ) {
			return;
		}

		$dates        = \DataMachineEvents\Core\EventDatesTable::get( $post_id );
		$end_datetime = $dates ? $dates->end_datetime : '';
		if ( empty( $end_datetime ) ) {
			return;
		}

		$date_obj = date_create( $end_datetime );
		if ( ! $date_obj ) {
			return;
		}

		if ( empty( $event_data['endDate'] ) ) {
			$start = self::composeIdentityStart( trim( (string) ( $event_data['startDate'] ?? '' ) ), trim( (string) ( $event_data['startTime'] ?? '' ) ) );
			// A revised start can make the previous end stale even on the same day.
			if ( $date_obj->format( 'Y-m-d H:i:s' ) < $start ) {
				return;
			}
			$event_data['endDate'] = $date_obj->format( 'Y-m-d' );
		}

		if ( ! array_key_exists( 'endTime', $event_data ) ) {
			$time = $date_obj->format( 'H:i:s' );
			if ( '00:00:00' !== $time && ( $event_data['startTime'] ?? '' ) !== $time ) {
				$event_data['endTime'] = $time;
			}
		}
	}

	/**
	 * Process featured image with EngineData context and handler fallbacks.
	 */
	private function processEventFeaturedImage( int $post_id, array $handler_config, EngineData $engine ): void {
		if ( empty( $handler_config['include_images'] ) ) {
			return;
		}

		$image_path = $engine->getImagePath();

		if ( ! empty( $image_path ) ) {
			WordPressPublishHelper::attachImageToPost( $post_id, $image_path, $handler_config );
		} elseif ( ! empty( $handler_config['eventImage'] ) ) {
			WordPressPublishHelper::attachImageToPost( $post_id, $handler_config['eventImage'], $handler_config );
		}
	}

	/**
	 * Success response wrapper
	 */
	protected function successResponse( array $data ): array {
		return array(
			'success'   => true,
			'data'      => $data,
			'tool_name' => 'data_machine_events',
		);
	}
}
