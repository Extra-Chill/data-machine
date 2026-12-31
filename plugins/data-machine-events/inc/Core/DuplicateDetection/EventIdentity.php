<?php
/**
 * Canonical event identity resolution.
 *
 * One read-only seam answers "which venue is this event at?" and "which
 * existing event is this?" for every pre-write check: the pre-AI dedup gate,
 * source-identity hash migration, upsert advisory locks, the upsert itself,
 * the public upsert ability's venue validation, and the find-duplicate-event
 * ability. Before this seam each caller resolved the venue on its own, with
 * different inputs, so the answers disagreed and re-imports created duplicate
 * events (#3800, #3887, #883).
 *
 * Resolution order:
 *
 * 1. Source claim — a stable source identity (`source` + `source_id`, or an
 *    explicit `source_identity`) that already claims an event, including
 *    linked identities recorded by fill-only imports. A claimant that was
 *    merged into another event resolves to the merge winner. The engine's
 *    `item_identifier` is that identity only when the item is one event; a
 *    container item (a message or article listing several events) gets one
 *    identity per event it contains (see sourceReference()).
 * 2. Venue — an explicit `venue_term_id` (engine data or the write path's
 *    persisted term) is authoritative and never re-resolved by name.
 *    Otherwise Venue_Taxonomy::resolve_venue_identity() runs with the same
 *    metadata, source venue alias and unverified-field context that
 *    persistence uses. An ambiguous name on an already-claimed event keeps
 *    that event's venue.
 * 3. Duplicate — EventDuplicateStrategy (via datamachine/check-duplicate)
 *    with that venue term, followed by the recurring-series date guard. A show
 *    from a container item also matches its headliner's only event at that
 *    venue and date whatever the start time, unless the item itself lists
 *    several shows by that act there that day (#4528).
 *
 * The seam is read-only. Venue creation (find_or_create_venue) only happens
 * when the write path injects its persisting resolver via `persist_venue`.
 *
 * @package DataMachineEvents\Core\DuplicateDetection
 */

namespace DataMachineEvents\Core\DuplicateDetection;

use DataMachineEvents\Core\EventPerformers;
use DataMachineEvents\Core\EventTermContributions;

use DataMachine\Core\EngineData;
use DataMachine\Core\WordPress\TaxonomyHandler;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\VenueParameterProvider;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;
use DataMachineEvents\Steps\Upsert\Events\EventUpsert;
use DataMachineEvents\Utilities\EventIdentifierGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EventIdentity {

	/**
	 * Engine data key a source sets to declare whether its item is one event.
	 *
	 * Optional boolean, seeded per item through packet `_engine_data`. Only
	 * needed when itemIsSingleEvent() cannot tell from the item itself.
	 */
	public const ITEM_IS_EVENT_KEY = 'item_is_event';

	/**
	 * Event field in which a container item's extractor lists the start times
	 * (HH:MM) of the act's other shows at the same venue and date.
	 */
	public const OTHER_SHOW_TIMES_KEY = 'otherShowTimes';

	/**
	 * Which show of a container item an event stands for. Multi-valued:
	 * "<item key>|<Y-m-d H:i start as the item listed it>".
	 */
	public const ITEM_SHOW_META_KEY = '_datamachine_event_item_show';

	/**
	 * `merge_mode` of a match that only adds terms to the matched event.
	 *
	 * The match carries `append_terms`, a map of taxonomy => term names. The
	 * upsert adds those terms and the incoming performers and writes nothing
	 * else, so a difference in date or start time does not void the match.
	 */
	public const MERGE_APPEND_TERMS = 'append_terms';

	/**
	 * Resolve the canonical identity of an incoming event.
	 *
	 * Event fields read from `$event` (engine data wins for venue fields, the
	 * same precedence persistence uses):
	 * - `title`, `startDate` (caller-normalized identity start), `ticketUrl`
	 * - `venue`, `venueAddress`, `venueCity`, `venueState`, `venueCountry`, …
	 * - `source`, `source_id`, `source_identity`
	 * - the parameter of every multi-valued taxonomy (EventTermContributions)
	 * - `otherShowTimes` (container items only, see OTHER_SHOW_TIMES_KEY)
	 *
	 * Supported `$config` keys:
	 * - `handler_config` (array) Handler configuration (artist collision guard).
	 * - `venue_term_id` (int) Venue term the caller already knows (authoritative).
	 * - `source_claim` (callable|false) `fn( string $source_identity ): int|\WP_Error`.
	 *   Defaults to the upsert's source-claim lookup; `false` skips the step.
	 * - `persist_venue` (callable) Write-path resolver returning
	 *   `array{term_id:int, action:string, matched_via?:string, terms?:array}`.
	 *   `terms` maps taxonomies to the terms persistence will assign.
	 *   Only the upsert passes this; it runs after the source claim step.
	 * - `duplicates` (bool) Run duplicate detection when no claim matched. Default true.
	 *
	 * @param array      $event  Event fields.
	 * @param EngineData $engine Engine data.
	 * @param array      $config Resolution options.
	 * @return array{post_id:int, venue_term_id:int, venue_match:array, strategy:string, source_identity:string, match:array, merged_from:int, reason:string, error:?\WP_Error}
	 */
	public static function resolve( array $event, EngineData $engine, array $config = array() ): array {
		$source_identity = self::sourceIdentity( $event, $engine );
		$result          = array(
			'post_id'         => 0,
			'venue_term_id'   => 0,
			'venue_match'     => self::venueMatch( 'none' ),
			'strategy'        => '',
			'source_identity' => $source_identity,
			'match'           => array(),
			'merged_from'     => 0,
			'reason'          => '',
			'error'           => null,
		);

		// 1. Source claim, including linked identities and the merge winner.
		$source_claim = $config['source_claim'] ?? null;
		if ( false !== $source_claim ) {
			$claim = self::sourceClaim( $source_identity, is_callable( $source_claim ) ? $source_claim : null );
			if ( $claim['error'] instanceof \WP_Error ) {
				$result['error'] = $claim['error'];
				return $result;
			}
			if ( $claim['post_id'] > 0 ) {
				$result['post_id']     = $claim['post_id'];
				$result['strategy']    = $claim['strategy'];
				$result['merged_from'] = $claim['merged_from'];
				if ( 'merged_winner' === $claim['strategy'] ) {
					return $result;
				}
			}
		}

		// 2. One venue answer.
		if ( isset( $config['persist_venue'] ) && is_callable( $config['persist_venue'] ) ) {
			$persisted = (array) call_user_func( $config['persist_venue'] );
			$action    = (string) ( $persisted['action'] ?? 'skip' );
			$term_id   = 'assign' === $action ? absint( $persisted['term_id'] ?? 0 ) : 0;
			$status    = 'clear' === $action ? 'none' : ( $term_id > 0 ? 'matched' : 'unresolved' );
			foreach ( (array) ( $persisted['terms'] ?? array() ) as $taxonomy => $terms ) {
				if ( ! empty( $terms ) ) {
					$event[ TaxonomyHandler::getParameterName( $taxonomy ) ] = $terms;
				}
			}
			$venue = array(
				'venue_term_id' => $term_id,
				'venue_match'   => self::venueMatch( $status, (string) ( $persisted['matched_via'] ?? '' ), array(), $action ),
			);
		} else {
			$venue = self::resolveVenue( $event, $engine, $config );
		}

		if ( $venue['venue_term_id'] <= 0 && $result['post_id'] > 0 && 'ambiguous' === $venue['venue_match']['status'] ) {
			// An ambiguous name never moves an already-claimed event: persistence
			// keeps the event's single assigned venue, so identity answers the same.
			$existing = wp_get_object_terms( $result['post_id'], 'venue', array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $existing ) && 1 === count( $existing ) ) {
				$venue['venue_term_id']        = (int) reset( $existing );
				$venue['venue_match']['tier']  = 'existing_event';
				$venue['venue_match']['claim'] = true;
			}
		}

		$result['venue_term_id'] = $venue['venue_term_id'];
		$result['venue_match']   = $venue['venue_match'];

		// 3. Duplicate detection with the authoritative venue term.
		if ( $result['post_id'] > 0 || false === ( $config['duplicates'] ?? true ) ) {
			return $result;
		}

		$duplicate = self::findDuplicate(
			array(
				'title'         => (string) ( $event['title'] ?? '' ),
				'venue'         => VenueParameterProvider::resolveField( 'venue', $event, $engine->all() ),
				'startDate'     => (string) ( $event['startDate'] ?? '' ),
				'endDate'       => (string) ( $engine->get( 'endDate' ) ?? $event['endDate'] ?? '' ),
				'endTime'       => (string) ( $engine->get( 'endTime' ) ?? $event['endTime'] ?? '' ),
				'ticketUrl'     => (string) ( $engine->get( 'ticketUrl' ) ?? $event['ticketUrl'] ?? '' ),
				'address'       => VenueParameterProvider::resolveField( 'venueAddress', $event, $engine->all() ),
				'city'          => VenueParameterProvider::resolveField( 'venueCity', $event, $engine->all() ),
				'state'         => VenueParameterProvider::resolveField( 'venueState', $event, $engine->all() ),
				'country'       => VenueParameterProvider::resolveField( 'venueCountry', $event, $engine->all() ),
				'venue_term_id' => $result['venue_term_id'],
				'source'        => (string) ( $event['source'] ?? '' ),
				'performer'     => $engine->get( 'performer' ) ?? $event['performer'] ?? '',
				'performers'    => array_merge( EventPerformers::fromPayload( $event ), EventPerformers::fromPayload( EventPerformers::enginePayload( $engine ) ) ),
				'room'          => $engine->get( 'room' ) ?? $event['room'] ?? $event['_event_room'] ?? '',
			) + EventTermContributions::incomingTerms( static fn( string $parameter ) => $engine->get( $parameter ) ?? $event[ $parameter ] ?? null )
		);
		if ( is_wp_error( $duplicate ) ) {
			$result['error'] = $duplicate;
			return $result;
		}
		if ( ! self::itemIsSingleEvent( $engine ) ) {
			$duplicate = self::matchItemShow( $duplicate, $event, $engine, $result['venue_term_id'] );
		}

		$result['post_id']  = $duplicate['post_id'];
		$result['strategy'] = $duplicate['strategy'];
		$result['match']    = $duplicate['match'];
		$result['reason']   = (string) ( $duplicate['reason'] ?? '' );

		return $result;
	}

	/**
	 * Resolve only the source claim (step 1 of resolve()), never the venue.
	 *
	 * Callers that only need "does this stable source identity already claim
	 * an event?" (fetch-phase source identity) use this instead of resolve()
	 * so they never pay for venue identity resolution (#4117). Semantics match
	 * resolve(): linked identities count, a claimant merged into another event
	 * resolves to the merge winner, and ordinary trash keeps the claim.
	 *
	 * @param string        $source_identity Source identity hash (see sourceIdentity()).
	 * @param callable|null $source_claim    Optional `fn( string ): int|\WP_Error` lookup override.
	 * @return array{post_id:int, strategy:string, merged_from:int, error:?\WP_Error}
	 */
	public static function sourceClaim( string $source_identity, ?callable $source_claim = null ): array {
		$result = array(
			'post_id'     => 0,
			'strategy'    => '',
			'merged_from' => 0,
			'error'       => null,
		);

		$claim_id = null !== $source_claim
			? call_user_func( $source_claim, $source_identity )
			: EventUpsert::findExistingEventBySourceIdentity( $source_identity );
		if ( is_wp_error( $claim_id ) ) {
			$result['error'] = $claim_id;
			return $result;
		}

		$claim_id = (int) $claim_id;
		if ( $claim_id <= 0 ) {
			return $result;
		}

		$result['post_id']  = $claim_id;
		$result['strategy'] = 'source_identity';
		if ( 'trash' === get_post_status( $claim_id ) ) {
			// A source merged into another canonical event resolves to the
			// winner; ordinary trash keeps the claim so re-import restores it.
			$winner_id = EventMergeHelper::resolveMergedWinner( $claim_id );
			if ( $winner_id > 0 ) {
				$result['post_id']     = $winner_id;
				$result['strategy']    = 'merged_winner';
				$result['merged_from'] = $claim_id;
			}
		}

		return $result;
	}

	/**
	 * Resolve the venue of an incoming event without writing anything.
	 *
	 * @param array      $event  Event fields (see resolve()).
	 * @param EngineData $engine Engine data.
	 * @param array      $config Resolution options (see resolve()).
	 * @return array{venue_term_id:int, venue_match:array}
	 */
	public static function resolveVenue( array $event, EngineData $engine, array $config = array() ): array {
		$explicit = absint( $config['venue_term_id'] ?? 0 );
		$explicit = $explicit > 0 && get_term( $explicit, 'venue' ) instanceof \WP_Term ? $explicit : self::explicitVenueTermId( $engine );
		if ( $explicit > 0 ) {
			return array(
				'venue_term_id' => $explicit,
				'venue_match'   => self::venueMatch( 'explicit', 'explicit_term' ),
			);
		}

		$lookup = ( new EventTaxonomyAssigner() )->venueLookup( $event, $engine, (array) ( $config['handler_config'] ?? array() ), 0, false );
		if ( 'resolve' !== $lookup['action'] ) {
			return array(
				'venue_term_id' => 0,
				'venue_match'   => self::venueMatch( 'clear' === $lookup['action'] ? 'none' : 'skipped', '', array(), $lookup['action'] ),
			);
		}

		$identity = Venue_Taxonomy::resolve_venue_identity( $lookup['name'], $lookup['metadata'] );
		$term_id  = 'matched' === $identity['match_status'] ? absint( $identity['term_id'] ?? 0 ) : 0;

		return array(
			'venue_term_id' => $term_id,
			'venue_match'   => self::venueMatch(
				(string) $identity['match_status'],
				(string) $identity['matched_via'],
				array_map( 'intval', (array) $identity['conflicting_term_ids'] )
			),
		);
	}

	/**
	 * Venue term the caller explicitly chose for this event, if any.
	 *
	 * Engine data is set by the workflow's caller (a submission form, or a
	 * flow pinned to one venue), never by AI tool parameters, so the model
	 * cannot redirect an event through this key. An ID that is not an existing
	 * venue term is ignored and resolution falls back to the venue name.
	 *
	 * @param EngineData $engine  Engine data.
	 * @param int        $post_id Event post ID for log context.
	 * @return int Venue term ID, or 0.
	 */
	public static function explicitVenueTermId( EngineData $engine, int $post_id = 0 ): int {
		$term_id = absint( $engine->get( 'venue_term_id' ) ?? 0 );
		if ( $term_id <= 0 ) {
			return 0;
		}

		$term = get_term( $term_id, 'venue' );
		if ( $term instanceof \WP_Term ) {
			return (int) $term->term_id;
		}

		do_action(
			'datamachine_log',
			'warning',
			'Explicit venue_term_id is not an existing venue term; falling back to venue name resolution',
			array(
				'post_id'       => $post_id,
				'venue_term_id' => $term_id,
			)
		);

		return 0;
	}

	/**
	 * Stable source identity for an event, matching the upsert's derivation.
	 *
	 * @param array      $event  Event fields.
	 * @param EngineData $engine Engine data.
	 * @return string Source identity hash, or '' when the source is unknown.
	 */
	public static function sourceIdentity( array $event, EngineData $engine ): string {
		$explicit = trim( (string) ( $event['source_identity'] ?? '' ) );
		if ( '' !== $explicit ) {
			return $explicit;
		}

		$reference = self::sourceReference( $event, $engine );

		return '' !== $reference['source'] && '' !== $reference['source_id']
			? hash( 'sha256', $reference['source'] . "\0" . $reference['source_id'] )
			: '';
	}

	/**
	 * Source name and stable per-event source ID for an incoming event.
	 *
	 * An explicit `source_id` is used verbatim. Otherwise the engine's
	 * `item_identifier` identifies the fetched item: that is the event's ID
	 * when the item is one event, but only a namespace when the item can list
	 * several. Container items therefore qualify it with the event's own
	 * title, start and venue, so events from one item never share a claim
	 * while a replay of the same item still finds each of them (#4522).
	 *
	 * @param array      $event  Event fields.
	 * @param EngineData $engine Engine data.
	 * @return array{source:string, source_id:string} Empty strings when unknown.
	 */
	public static function sourceReference( array $event, EngineData $engine ): array {
		$source = trim( (string) ( $event['source'] ?? $engine->get( 'source_type' ) ?? '' ) );
		if ( isset( $event['source_id'] ) ) {
			return array(
				'source'    => $source,
				'source_id' => trim( (string) $event['source_id'] ),
			);
		}

		$source_id = trim( (string) ( $engine->get( 'item_identifier' ) ?? '' ) );
		if ( '' !== $source_id && ! self::itemIsSingleEvent( $engine ) ) {
			$title      = trim( (string) ( $event['title'] ?? '' ) );
			$start_date = trim( (string) ( $event['startDate'] ?? '' ) );
			$source_id  = '' === $title || '' === $start_date ? '' : $source_id . '#' . EventIdentifierGenerator::generate(
				$title,
				$start_date,
				(string) ( $engine->get( 'venue' ) ?? $event['venue'] ?? '' ),
				(string) ( $event['startTime'] ?? '' ),
				(string) ( $engine->get( 'venueTimezone' ) ?? $event['venueTimezone'] ?? '' )
			);
		}

		return array(
			'source'    => $source,
			'source_id' => $source_id,
		);
	}

	/**
	 * Whether the job's source item represents exactly one event.
	 *
	 * True when the source says so (ITEM_IS_EVENT_KEY), when it supplied the
	 * event's start date itself, when the job is one person's event
	 * submission, or when the item came from a registered event import
	 * handler. Anything else is a generic item that may list several events.
	 *
	 * @param EngineData $engine Engine data.
	 * @return bool
	 */
	public static function itemIsSingleEvent( EngineData $engine ): bool {
		$declared = $engine->get( self::ITEM_IS_EVENT_KEY );
		if ( null !== $declared ) {
			return (bool) $declared;
		}

		if ( '' !== trim( (string) ( $engine->get( 'startDate' ) ?? '' ) ) || is_array( $engine->get( 'submission' ) ) ) {
			return true;
		}

		// Event import steps can also run generic fetch handlers, so check the
		// type the handler registered with, not merely that it is listed.
		$source_type = trim( (string) ( $engine->get( 'source_type' ) ?? '' ) );
		$handlers    = '' === $source_type ? array() : (array) apply_filters( 'datamachine_handlers', array(), 'event_import' );

		return 'event_import' === ( $handlers[ $source_type ]['type'] ?? '' );
	}

	/**
	 * Key of the source item behind a job, or '' when the job has none.
	 *
	 * @param EngineData $engine Engine data.
	 * @return string
	 */
	private static function itemKey( EngineData $engine ): string {
		$source = trim( (string) ( $engine->get( 'source_type' ) ?? '' ) );
		$item   = trim( (string) ( $engine->get( 'item_identifier' ) ?? '' ) );

		return '' === $source || '' === $item ? '' : hash( 'sha256', $source . "\0" . $item );
	}

	/**
	 * Record which of a container item's shows an event stands for.
	 *
	 * An event can start at another time than the item says, so its own start
	 * does not tell a replay of that show from the item's second set.
	 *
	 * @param int        $post_id Event post ID.
	 * @param string     $start   Start as the item listed it.
	 * @param EngineData $engine  Engine data.
	 */
	public static function recordItemShow( int $post_id, string $start, EngineData $engine ): void {
		$item_key  = self::itemKey( $engine );
		$timestamp = strtotime( $start );
		if ( '' === $item_key || self::itemIsSingleEvent( $engine ) || false === $timestamp || ! preg_match( '/\d{2}:\d{2}/', $start ) ) {
			return;
		}

		$value = $item_key . '|' . gmdate( 'Y-m-d H:i', $timestamp );
		if ( ! in_array( $value, get_post_meta( $post_id, self::ITEM_SHOW_META_KEY, false ), true ) ) {
			add_post_meta( $post_id, self::ITEM_SHOW_META_KEY, $value );
		}
	}

	/**
	 * Settle the duplicate answer for one show of a container item.
	 *
	 * Drops an ordinary match that is really another show the item lists, then
	 * looks for the headliner's event at the same venue and date.
	 *
	 * @param array      $duplicate     Result of findDuplicate().
	 * @param array      $event         Event fields.
	 * @param EngineData $engine        Engine data.
	 * @param int        $venue_term_id Resolved venue term, or 0.
	 * @return array Same shape as findDuplicate().
	 */
	private static function matchItemShow( array $duplicate, array $event, EngineData $engine, int $venue_term_id ): array {
		$item_key = self::itemKey( $engine );
		$start    = (string) ( $event['startDate'] ?? '' );
		if ( '' === $item_key || '' === $start || self::MERGE_APPEND_TERMS === ( $duplicate['match']['merge_mode'] ?? '' ) ) {
			return $duplicate;
		}

		$other_starts = array();
		foreach ( (array) ( $event[ self::OTHER_SHOW_TIMES_KEY ] ?? array() ) as $time ) {
			$other = is_string( $time ) && '' !== trim( $time ) ? strtotime( self::dateOnly( $start ) . ' ' . trim( $time ) ) : false;
			if ( false !== $other && strtotime( $start ) !== $other ) {
				$other_starts[] = $other;
			}
		}

		if ( $duplicate['post_id'] > 0 && ! EventDuplicateStrategy::isOtherItemShow( $duplicate['post_id'], $start, $other_starts, $item_key ) ) {
			return $duplicate;
		}

		$performers = array_merge(
			EventPerformers::fromPayload( $event ),
			EventPerformers::fromPayload( EventPerformers::enginePayload( $engine ) ),
			array( $engine->get( 'performer' ) ?? $event['performer'] ?? '' )
		);
		$headliners = array_filter( $performers, static fn( $name ): bool => is_string( $name ) && '' !== trim( $name ) );
		$post_id    = $venue_term_id > 0
			? EventDuplicateStrategy::findItemShow( (string) ( $event['title'] ?? '' ), (string) reset( $headliners ), $start, $venue_term_id, $other_starts, $item_key )
			: 0;

		return array(
			'post_id'  => $post_id,
			'strategy' => $post_id > 0 ? 'item_show_headliner_venue_date' : '',
			'match'    => $post_id > 0 ? array(
				'post_id' => $post_id,
				'title'   => get_the_title( $post_id ),
				'url'     => get_permalink( $post_id ),
			) : array(),
			'reason'   => $post_id > 0 ? sprintf( 'Matched existing event %d by headliner, venue and date.', $post_id ) : '',
		);
	}

	/**
	 * Run event duplicate detection through the canonical contract.
	 *
	 * Only event strategies count: the plugin's own, and one registered by
	 * another plugin that builds its result with
	 * EventDuplicateStrategy::duplicateResult() or asks for a terms-only merge.
	 * Title-only core strategies are ignored. A match on a different calendar
	 * date, or more than two hours apart when both sides carry a time, is a
	 * distinct occurrence of a recurring series (#1108), unless it only adds
	 * terms.
	 *
	 * @param array $context check-duplicate context, plus `title`.
	 * @return array{post_id:int, strategy:string, match:array, reason?:string}|\WP_Error
	 */
	public static function findDuplicate( array $context ): array|\WP_Error {
		$clear = array(
			'post_id'  => 0,
			'strategy' => '',
			'match'    => array(),
		);

		$duplicate_check = function_exists( 'wp_has_ability' ) && wp_has_ability( 'datamachine/check-duplicate' )
			? wp_get_ability( 'datamachine/check-duplicate' )
			: null;
		if ( ! $duplicate_check ) {
			return new \WP_Error(
				'datamachine_duplicate_contract_unavailable',
				'Data Machine 0.39.0 or newer is required: datamachine/check-duplicate is unavailable.',
				array(
					'status'    => 503,
					'retryable' => true,
				)
			);
		}

		$title     = (string) ( $context['title'] ?? '' );
		$startDate = (string) ( $context['startDate'] ?? '' );
		unset( $context['title'] );

		$result = $duplicate_check->execute(
			array(
				'title'     => $title,
				'post_type' => Event_Post_Type::POST_TYPE,
				'scope'     => 'published',
				'context'   => $context,
			)
		);

		if ( ! is_array( $result ) || 'duplicate' !== ( $result['verdict'] ?? '' ) ) {
			return $clear;
		}
		if ( 'event_identity_index' !== ( $result['strategy'] ?? '' )
			&& EventDuplicateStrategy::RESULT_SOURCE !== ( $result['source'] ?? '' )
			&& self::MERGE_APPEND_TERMS !== ( $result['match']['merge_mode'] ?? '' )
		) {
			return $clear;
		}

		$post_id = (int) ( $result['match']['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return $clear;
		}

		$match = array(
			'post_id'  => $post_id,
			'strategy' => (string) $result['strategy'],
			'match'    => is_array( $result['match'] ) ? $result['match'] : array(),
			'reason'   => (string) ( $result['reason'] ?? '' ),
		);

		if ( self::MERGE_APPEND_TERMS === ( $match['match']['merge_mode'] ?? '' ) || '' === $startDate ) {
			return $match;
		}

		$existing           = self::eventDetailsAttributes( $post_id );
		$existing_startDate = (string) ( $existing['startDate'] ?? '' );
		if ( '' === $existing_startDate ) {
			return $match;
		}

		$incoming_date_only = self::dateOnly( $startDate );
		$existing_date_only = self::dateOnly( $existing_startDate );
		if ( $existing_date_only !== $incoming_date_only ) {
			do_action(
				'datamachine_log',
				'info',
				'Event Upsert: Ability matched title but date differs — treating as new event (recurring series)',
				array(
					'title'            => $title,
					'venue'            => (string) ( $context['venue'] ?? '' ),
					'incoming_date'    => $incoming_date_only,
					'existing_date'    => $existing_date_only,
					'existing_post_id' => $post_id,
				)
			);

			return $clear;
		}

		// Only the exact-title/venue/date strategy can establish that a clock
		// value is a placeholder. The recurring-series date guard still applies.
		if ( EventDuplicateStrategy::RESULT_SOURCE === ( $result['source'] ?? '' )
			&& true === ( $match['match'][ EventDuplicateStrategy::MATCH_UNKNOWN_START ] ?? false ) ) {
			return $match;
		}

		$existing_time  = trim( (string) ( $existing['startTime'] ?? '' ) );
		$existing_start = ( '' === $existing_time || preg_match( '/\d{2}:\d{2}/', $existing_startDate ) )
			? $existing_startDate
			: trim( $existing_startDate ) . ' ' . $existing_time;
		$existing_ts    = strtotime( $existing_start );
		$incoming_ts    = strtotime( $startDate );
		if ( preg_match( '/\d{2}:\d{2}/', $existing_start )
			&& preg_match( '/\d{2}:\d{2}/', $startDate )
			&& false !== $existing_ts
			&& false !== $incoming_ts
			&& abs( $existing_ts - $incoming_ts ) > 7200
		) {
			return $clear;
		}

		return $match;
	}

	/**
	 * Build a venue match descriptor.
	 *
	 * @param string $status     explicit|matched|ambiguous|conflict|no_match|none|skipped|unresolved.
	 * @param string $tier       Rule that produced the match (source_alias, address, name, explicit_term, …).
	 * @param int[]  $candidates Candidate term IDs rejected by geography.
	 * @param string $action     Persistence action when known.
	 * @return array{status:string, tier:string, candidates:int[], action:string}
	 */
	private static function venueMatch( string $status, string $tier = '', array $candidates = array(), string $action = '' ): array {
		return array(
			'status'     => $status,
			'tier'       => $tier,
			'candidates' => $candidates,
			'action'     => $action,
		);
	}

	/**
	 * Event-details block attributes of an existing event.
	 *
	 * @param int $post_id Event post ID.
	 * @return array Block attributes.
	 */
	private static function eventDetailsAttributes( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		foreach ( parse_blocks( $post->post_content ) as $block ) {
			if ( Event_Post_Type::EVENT_DETAILS_BLOCK_NAME === $block['blockName'] ) {
				return $block['attrs'];
			}
		}

		return array();
	}

	/**
	 * Date portion (YYYY-MM-DD) of a date or datetime.
	 *
	 * @param string $datetime Date or datetime.
	 * @return string Date portion.
	 */
	private static function dateOnly( string $datetime ): string {
		return preg_match( '/^(\d{4}-\d{2}-\d{2})/', $datetime, $matches ) ? $matches[1] : $datetime;
	}
}
