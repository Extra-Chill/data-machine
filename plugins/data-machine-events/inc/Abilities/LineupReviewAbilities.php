<?php
/**
 * Lineup Review Abilities
 *
 * The two abilities behind a lineup review job (#4541):
 *
 *   - data-machine-events/lineup-review-inspect
 *     Read-only. Returns the event, the artists under review, and their other shows.
 *
 *   - data-machine-events/lineup-review-decide
 *     Stores a verdict. 'remove' takes artists off the event, with the undo
 *     record of `repair-festival-lineups`. 'keep' and 'unsure' change nothing.
 *
 * Both take the event from the review job, so a caller cannot name another one.
 *
 * @package DataMachineEvents\Abilities
 */

namespace DataMachineEvents\Abilities;

use DataMachine\Core\EngineData;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventLineupGrowth;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\EventPerformers;
use DataMachineEvents\Core\EventTermContributions;
use DataMachineEvents\Core\FestivalLineupRepair;
use DataMachineEvents\Steps\LineupReview\LineupReviewer;

defined( 'ABSPATH' ) || exit;

class LineupReviewAbilities {

	private const MAX_OTHER_SHOWS = 10;
	private const MAX_BODY_LENGTH = 5000;

	private static bool $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			add_action( 'wp_abilities_api_init', array( $this, 'registerAbilities' ) );
			self::$registered = true;
		}
	}

	/** Register both abilities. */
	public function registerAbilities(): void {
		$job_id = array(
			'type'        => 'integer',
			'description' => 'Review job the call belongs to. Selects the event that job was started for.',
		);

		wp_register_ability(
			'data-machine-events/lineup-review-inspect',
			array(
				'label'               => __( 'Inspect an event lineup under review', 'data-machine-events' ),
				'description'         => __( 'Return the event a lineup review job was started for, the artists added to it later that it does not name, and their other shows.', 'data-machine-events' ),
				'category'            => 'datamachine-events-events',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'job_id' ),
					'properties' => array( 'job_id' => $job_id ),
				),
				'execute_callback'    => array( $this, 'executeInspect' ),
				'permission_callback' => AbilityPermissions::canWrite(),
			)
		);

		wp_register_ability(
			'data-machine-events/lineup-review-decide',
			array(
				'label'               => __( 'Decide an event lineup under review', 'data-machine-events' ),
				'description'         => __( 'Store the verdict of a lineup review job. remove takes the given artists off the event and can be undone; keep and unsure change nothing.', 'data-machine-events' ),
				'category'            => 'datamachine-events-events',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'job_id', 'verdict' ),
					'properties' => array(
						'job_id'     => $job_id,
						'verdict'    => array(
							'type' => 'string',
							'enum' => array( LineupReviewer::VERDICT_REMOVE, LineupReviewer::VERDICT_KEEP, LineupReviewer::VERDICT_UNSURE ),
						),
						'artist_ids' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => 'Required for remove: artists under review to take off the event.',
						),
						'reason'     => array(
							'type'        => 'string',
							'description' => 'Free-form rationale for audit.',
						),
					),
				),
				'execute_callback'    => array( $this, 'executeDecide' ),
				'permission_callback' => AbilityPermissions::canWrite(),
			)
		);
	}

	/**
	 * Describe the event under review.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function executeInspect( array $input ): array|\WP_Error {
		$review = $this->loadReview( $input );
		if ( is_wp_error( $review ) ) {
			return $review;
		}
		$event_id = $review['event_id'];
		$detail   = ( new MergedBillDetectAbilities() )->loadEventDetail( $event_id );
		$growth   = EventLineupGrowth::by_artist( $event_id );
		$terms    = array();
		foreach ( EventTermContributions::multiValuedTermTaxonomies() as $taxonomy ) {
			$terms[ $taxonomy ] = $this->termNames( $event_id, $taxonomy );
		}
		$artists = array();
		foreach ( $review['artists'] as $artist_id ) {
			$artists[] = array(
				'artist_id'   => $artist_id,
				'name'        => $this->termName( $artist_id ),
				'added_at'    => $growth[ $artist_id ]['added_at'],
				'added_by'    => $growth[ $artist_id ]['source'],
				'other_shows' => $this->otherShows( $event_id, $artist_id, $review['repair'] ),
			);
		}

		return array(
			'event'                => $this->describe( $event_id ) + array(
				'body_text'  => mb_substr( $detail['body_text'], 0, self::MAX_BODY_LENGTH ),
				'performer'  => $detail['performer'],
				'ticket_url' => $detail['ticket_url'],
				'source_url' => $detail['source_url'],
				'created_at' => get_post( $event_id )->post_date_gmt ?? '',
				'artists'    => $this->termNames( $event_id, EventPerformers::taxonomy() ),
				'terms'      => $terms,
			),
			'artists_under_review' => $artists,
		);
	}

	/**
	 * Store a verdict and apply a removal.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function executeDecide( array $input ): array|\WP_Error {
		$verdict = (string) ( $input['verdict'] ?? '' );
		$reason  = trim( (string) ( $input['reason'] ?? '' ) );
		if ( ! in_array( $verdict, array( LineupReviewer::VERDICT_REMOVE, LineupReviewer::VERDICT_KEEP, LineupReviewer::VERDICT_UNSURE ), true ) ) {
			return new \WP_Error( 'invalid_verdict', 'verdict must be remove, keep, or unsure.', array( 'status' => 400 ) );
		}
		$review = $this->loadReview( $input );
		if ( is_wp_error( $review ) ) {
			return $review;
		}

		$remove = array();
		if ( LineupReviewer::VERDICT_REMOVE === $verdict ) {
			$remove = array_values( array_unique( array_map( 'intval', (array) ( $input['artist_ids'] ?? array() ) ) ) );
			if ( ! $remove || array_diff( $remove, $review['artists'] ) ) {
				return new \WP_Error( 'invalid_artists', 'artist_ids must list only artists from artists_under_review.', array( 'status' => 400 ) );
			}
			if ( ! $review['repair']->remove_artists( $review['event_id'], $remove ) ) {
				return new \WP_Error( 'not_removed', 'The artists could not be removed. An event keeps at least one artist. Decide keep or unsure instead.', array( 'status' => 409 ) );
			}
		}

		LineupReviewer::storeVerdict( $review['event_id'], $verdict, $remove, $reason, $review['pending'], array_values( array_diff( $review['artists'], $remove ) ) );
		return array(
			'event_id'        => $review['event_id'],
			'verdict'         => $verdict,
			'removed_artists' => $remove,
			'reason'          => $reason,
		);
	}

	/**
	 * Resolve the open review a job may act on.
	 *
	 * @param array $input Ability input with job_id.
	 * @return array{event_id:int, pending:array, artists:int[], repair:FestivalLineupRepair}|\WP_Error
	 */
	private function loadReview( array $input ): array|\WP_Error {
		$context  = EngineData::retrieve( (int) ( $input['job_id'] ?? 0 ) )[ LineupReviewer::JOB_CONTEXT_KEY ] ?? array();
		$event_id = is_array( $context ) ? (int) ( $context['event_id'] ?? 0 ) : 0;
		if ( $event_id <= 0 ) {
			return new \WP_Error( 'not_a_review_job', 'This job is not a lineup review.', array( 'status' => 403 ) );
		}
		$pending = LineupReviewer::pending( $event_id );
		if ( ! $pending || $pending['fingerprint'] !== $context['fingerprint'] ) {
			return new \WP_Error( 'not_found', 'This review is already decided or was replaced.', array( 'status' => 404 ) );
		}
		if ( 'publish' !== get_post_status( $event_id ) || EventOwnership::isHumanOwned( $event_id ) ) {
			return new \WP_Error( 'not_reviewable', 'This event may not be changed automatically.', array( 'status' => 409 ) );
		}
		// The verdict must rest on the facts the review was started with.
		if ( LineupReviewer::fingerprint( $event_id, $pending['artists'] ) !== $pending['fingerprint'] ) {
			return new \WP_Error( 'event_changed', 'The event changed since this review started. It will be reviewed again.', array( 'status' => 409 ) );
		}

		$repair   = new FestivalLineupRepair();
		$recorded = array_keys( EventLineupGrowth::by_artist( $event_id ) );
		return array(
			'event_id' => $event_id,
			'pending'  => $pending,
			'artists'  => $repair->unnamed_artists( $event_id, array_intersect( $pending['artists'], $recorded ) ),
			'repair'   => $repair,
		);
	}

	/**
	 * Other published shows of an artist, nearest in time first.
	 *
	 * @param int                  $event_id  Event under review.
	 * @param int                  $artist_id Artist term ID.
	 * @param FestivalLineupRepair $repair    Repair.
	 */
	private function otherShows( int $event_id, int $artist_id, FestivalLineupRepair $repair ): array {
		$dates = (array) EventDatesTable::get( $event_id );
		$start = strtotime( (string) ( $dates['start_datetime'] ?? '' ) );
		$ids   = get_objects_in_term( $artist_id, EventPerformers::taxonomy() );
		$shows = is_wp_error( $ids ) ? array() : EventDatesTable::published_starts( array_diff( array_map( 'intval', $ids ), array( $event_id ) ) );
		uasort( $shows, static fn( string $a, string $b ): int => abs( (int) strtotime( $a ) - (int) $start ) <=> abs( (int) strtotime( $b ) - (int) $start ) );

		return array_map(
			fn( int $show_id ): array => $this->describe( $show_id ) + array(
				'names_artist' => ! $repair->unnamed_artists( $show_id, array( $artist_id ) ),
				'artists'      => array_slice( $this->termNames( $show_id, EventPerformers::taxonomy() ), 0, 10 ),
			),
			array_slice( array_keys( $shows ), 0, self::MAX_OTHER_SHOWS )
		);
	}

	/**
	 * Title, dates, and venues of an event.
	 *
	 * @param int $event_id Event post ID.
	 */
	private function describe( int $event_id ): array {
		$dates = (array) EventDatesTable::get( $event_id );
		return array(
			'id'             => $event_id,
			'title'          => get_post( $event_id )->post_title ?? '',
			'start_datetime' => (string) ( $dates['start_datetime'] ?? '' ),
			'end_datetime'   => (string) ( $dates['end_datetime'] ?? '' ),
			'venues'         => $this->termNames( $event_id, 'venue' ),
		);
	}

	/**
	 * @param int    $event_id Event post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return string[]
	 */
	private function termNames( int $event_id, string $taxonomy ): array {
		$names = wp_get_post_terms( $event_id, $taxonomy, array( 'fields' => 'names' ) );
		return is_wp_error( $names ) ? array() : $names;
	}

	/** @param int $artist_id Artist term ID. */
	private function termName( int $artist_id ): string {
		$term = get_term( $artist_id, EventPerformers::taxonomy() );
		return $term instanceof \WP_Term ? $term->name : '';
	}
}
