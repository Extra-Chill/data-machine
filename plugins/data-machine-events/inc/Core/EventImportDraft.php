<?php
/**
 * Provenance and publication policy for import-managed event drafts.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\EngineData;
use DataMachine\Core\WordPress\PostTracking;
use DataMachineEvents\Core\DuplicateDetection\EventDuplicateStrategy;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Core\DuplicateDetection\EventMergeHelper;
use DataMachineEvents\Steps\Upsert\Events\EventUpsert;
use DataMachineEvents\Steps\Upsert\Events\EventUpsertValidator;
use DataMachineEvents\Utilities\EventIdentifierGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EventImportDraft {

	public const META_KEY = '_datamachine_event_import_draft';

	public static function register(): void {
		add_action( 'save_post_' . Event_Post_Type::POST_TYPE, array( self::class, 'clearOnSave' ) );
		add_filter( 'datamachine_should_reprocess_item', array( self::class, 'filterProcessedItem' ), 10, 2 );
	}

	/** Any save outside the import lifecycle invalidates prior draft provenance. */
	public static function clearOnSave( int $post_id ): void {
		if ( ! EventOwnership::inPipelineWrite() || 'draft' !== get_post_status( $post_id ) ) {
			delete_post_meta( $post_id, self::META_KEY );
		}
	}

	/** Record a new import-created draft, never infer provenance on an existing draft. */
	public static function recordCreated( int $post_id, EngineData $engine ): void {
		$flow_id = (int) ( $engine->getJobContext()['flow_id'] ?? 0 );
		$source  = self::incomingIdentity( $engine );
		if ( $flow_id > 0 && '' !== $source && self::isSafeEvent( $post_id, $source ) && 'draft' === get_post_status( $post_id ) ) {
			update_post_meta( $post_id, self::META_KEY, self::scope( $flow_id, $source ) );
		}
	}

	/** Draft a known imported event for a future cleanup, recording why it is safe to revisit. */
	public static function defer( int $post_id ): bool {
		$flow_id = (int) get_post_meta( $post_id, PostTracking::FLOW_ID_META_KEY, true );
		$source  = (string) get_post_meta( $post_id, EventUpsert::SOURCE_IDENTITY_META_KEY, true );
		if ( $flow_id <= 0 || '' === $source || 'publish' !== get_post_status( $post_id ) || ! self::isSafeEvent( $post_id, $source ) ) {
			return false;
		}

		if ( ! self::writeStatus( $post_id, 'draft' ) ) {
			return false;
		}

		return (bool) update_post_meta( $post_id, self::META_KEY, self::scope( $flow_id, $source ) );
	}

	/** Publish in place without replacing content or terms. */
	public static function publish( int $post_id ): void {
		EventOwnership::enterPipelineWrite();
		try {
			if ( ! self::writeStatus( $post_id, 'publish' ) ) {
				throw new \RuntimeException( 'Could not publish the import draft.' );
			}
		} finally {
			EventOwnership::exitPipelineWrite();
		}
	}

	/** Use the normal WordPress save path so new drafts get a public slug. */
	private static function writeStatus( int $post_id, string $status ): bool {
		$updated = wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			),
			true
		);
		return $post_id === $updated && get_post_status( $post_id ) === $status;
	}

	/** Let only the marked occurrence bypass history; core still enforces active claims. */
	public static function filterProcessedItem( bool $skip, array $context ): bool {
		$source = (string) ( $context['source_type'] ?? '' );
		$item   = (string) ( $context['item_identifier'] ?? '' );
		$job_id = (int) ( $context['job_id'] ?? 0 );
		if ( ! $skip || $job_id <= 0 || '' === $source || '' === $item ) {
			return $skip;
		}

		$engine  = EngineData::forJob( $job_id );
		$flow_id = (int) ( $engine->getJobContext()['flow_id'] ?? 0 );
		if ( $flow_id <= 0 || 'publish' !== ( self::upsertConfig( $engine )['post_status'] ?? '' ) ) {
			return $skip;
		}

		$identity = EventIdentity::sourceIdentity(
			array(
				'source'    => $source,
				'source_id' => $item,
			),
			$engine
		);
		// Look up only marked drafts, not every published claimant and linked source.
		// The downstream identity resolver still enforces uniqueness of the claim.
		$drafts   = new \WP_Query(
			array(
				'post_type'      => Event_Post_Type::POST_TYPE,
				'post_status'    => 'draft',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'posts_per_page' => 2,
				'meta_query'     => array(
					array(
						'key'   => self::META_KEY,
						'value' => self::scope( $flow_id, $identity ),
					),
				),
			)
		);
		$draft_id = $drafts->posts[0] ?? null;
		return 1 !== count( $drafts->posts ) || ! is_int( $draft_id ) || ! self::isMarkedDraft( $draft_id, $flow_id, $identity );
	}

	/** Resolve the event upsert settings from the current flow snapshot. */
	public static function upsertConfig( EngineData $engine ): array {
		foreach ( (array) $engine->get( 'flow_config' ) as $step ) {
			if ( is_array( $step ) && in_array( 'upsert_event', (array) ( $step['handler_slugs'] ?? array() ), true ) ) {
				return (array) ( $step['handler_configs']['upsert_event'] ?? array() );
			}
		}
		return array();
	}

	/** Publication is allowed only on fresh, occurrence-specific source evidence. */
	public static function canPublish( int $post_id, EngineData $engine, array $config ): bool {
		if ( 'publish' !== ( $config['post_status'] ?? '' ) ) {
			return false;
		}
		$flow_id = (int) ( $engine->getJobContext()['flow_id'] ?? 0 );
		$source  = self::incomingIdentity( $engine );
		if ( ! self::isMarkedDraft( $post_id, $flow_id, $source ) || ! self::isActiveStatus( (string) $engine->get( 'eventStatus' ) ) ) {
			return false;
		}

		$dates    = EventDatesTable::get( $post_id );
		$stored   = $dates ? EventIdentifierGenerator::normalizeStartDateTime( (string) $dates->start_datetime ) : '';
		$timezone = (string) $engine->get( 'venueTimezone' );
		$incoming = EventIdentifierGenerator::normalizeStartDateTime( (string) $engine->get( 'startDate' ), (string) $engine->get( 'startTime' ), $timezone );
		if ( '' === $stored || $incoming !== $stored ) {
			return false;
		}

		try {
			$zone  = '' !== $timezone ? new \DateTimeZone( $timezone ) : wp_timezone();
			$start = new \DateTimeImmutable( $stored, $zone );
			if ( $start <= new \DateTimeImmutable( 'now', $zone ) ) {
				return false;
			}
		} catch ( \Exception $e ) {
			return false;
		}

		$venue = EventIdentity::resolveVenue( array(), $engine, array( 'handler_config' => $config ) );
		$terms = get_the_terms( $post_id, 'venue' );
		$term  = is_array( $terms ) && 1 === count( $terms ) ? reset( $terms ) : null;
		if ( ! $term instanceof \WP_Term || (int) $term->term_id !== $venue['venue_term_id'] ) {
			return false;
		}

		$title = get_post_field( 'post_title', $post_id );
		if ( ! is_string( $title ) ) {
			return false;
		}
		foreach ( EventDuplicateStrategy::candidatePagesByDate( substr( $stored, 0, 10 ), $term->term_id ) as $posts ) {
			foreach ( $posts as $post ) {
				if ( (int) $post->ID !== $post_id && EventDuplicateStrategy::titlesMatchAtVenue( $title, $post->post_title, $term->name ) ) {
					$other = EventDatesTable::get( $post->ID );
					if ( $other && EventIdentifierGenerator::normalizeStartDateTime( (string) $other->start_datetime ) === $stored ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	private static function isMarkedDraft( int $post_id, int $flow_id, string $source ): bool {
		return $post_id > 0 && $flow_id > 0 && '' !== $source && 'draft' === get_post_status( $post_id )
			&& self::scope( $flow_id, $source ) === get_post_meta( $post_id, self::META_KEY, true )
			&& self::isSafeEvent( $post_id, $source );
	}

	private static function isSafeEvent( int $post_id, string $source ): bool {
		$post = get_post( $post_id );
		if ( ! $post || Event_Post_Type::POST_TYPE !== $post->post_type || EventOwnership::isHumanOwned( $post_id )
			|| get_post_meta( $post_id, EventUpsert::SOURCE_IDENTITY_META_KEY, true ) !== $source
			|| metadata_exists( 'post', $post_id, EventMergeHelper::MERGED_INTO_META_KEY )
			|| EventUpsertValidator::isJunkTitle( $post->post_title ) ) {
			return false;
		}
		$attrs = EventDateOnly::event_details_attrs( $post->post_content );
		return self::isActiveStatus( (string) ( $attrs['eventStatus'] ?? '' ) );
	}

	private static function isActiveStatus( string $status ): bool {
		return in_array( $status, array( '', 'EventScheduled', 'EventRescheduled', 'EventMovedOnline' ), true );
	}

	private static function incomingIdentity( EngineData $engine ): string {
		return EventIdentity::itemIsSingleEvent( $engine ) ? EventIdentity::sourceIdentity( array(), $engine ) : '';
	}

	private static function scope( int $flow_id, string $source ): string {
		return $flow_id . ':' . $source;
	}
}
