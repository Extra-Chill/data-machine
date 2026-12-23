<?php
/**
 * Merged-Bill Decision Abilities
 *
 * Two abilities that drive the agent decision step of the merged-bill
 * resolver (issues #256 and #4539):
 *
 *   - data-machine-events/merged-bill-inspect
 *     Read-only. Returns both posts' titles, body text, performer, price,
 *     ticket and source URLs, start/end datetimes and ownership, plus the
 *     detector's signals and the evidence a merge would be checked against.
 *
 *   - data-machine-events/merged-bill-decide
 *     Commits a verdict. 'merge' executes 'data-machine-events/merge-event-posts'
 *     and is refused unless the live posts show they are the same show.
 *     'distinct' and 'uncertain' change no event. 'uncertain' is stored with a
 *     fingerprint of the pair's facts, and the detector queues the pair again
 *     only once those facts change.
 *
 * Callers name a pair by pair_id (the pending action ID). A review job passes
 * job_id instead, bound by the runtime, and can only reach its own pair.
 *
 * @package DataMachineEvents\Abilities
 * @since   0.34.0
 */

namespace DataMachineEvents\Abilities;

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use DataMachine\Core\Database\Migrations\LegacyPendingActionsMigration;
use DataMachine\Core\EngineData;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use DataMachineEvents\Core\EventOwnership;

defined( 'ABSPATH' ) || exit;

class MergedBillDecideAbilities {

	public const VERDICT_MERGE     = 'merge';
	public const VERDICT_DISTINCT  = 'distinct';
	public const VERDICT_UNCERTAIN = 'uncertain';

	/** Not a verdict: the pair closed because a post is no longer published. */
	public const OUTCOME_STALE = 'stale';

	/** Engine data key naming the pair a review job was started for. */
	public const JOB_CONTEXT_KEY = 'merged_bill_review';

	private const RESOLVER = 'agent:merged_bill_decide';

	private static bool $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			$this->registerAbilities();
			self::$registered = true;
		}
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'data-machine-events/merged-bill-inspect',
				array(
					'label'               => __( 'Inspect a merged-bill candidate pair', 'data-machine-events' ),
					'description'         => __( 'Return both posts\' titles, body text, performer, price, source URL, and start/end datetimes for an agent to reason about a merged-bill candidate pair queued as a pending action.', 'data-machine-events' ),
					'category'            => 'datamachine-events-events',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'pair_id' => array(
								'type'        => 'string',
								'description' => 'The pending_action action_id for the candidate pair.',
							),
							'job_id'  => array(
								'type'        => 'integer',
								'description' => 'Review job the call belongs to. Selects the pair that job was started for.',
							),
						),
					),
					'execute_callback'    => array( $this, 'executeInspect' ),
					'permission_callback' => AbilityPermissions::canWrite(),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);

			wp_register_ability(
				'data-machine-events/merged-bill-decide',
				array(
					'label'               => __( 'Decide a merged-bill candidate pair', 'data-machine-events' ),
					'description'         => __( 'Commit a verdict for a merged-bill candidate pair. verdict=merge trashes the loser, forward-merges the ticket URL, and adds its artists that the listings name. A merge needs evidence that both posts are the same show. verdict=distinct or uncertain changes no event; an uncertain pair is reviewed again only when its facts change.', 'data-machine-events' ),
					'category'            => 'datamachine-events-events',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'verdict' ),
						'properties' => array(
							'pair_id'        => array(
								'type'        => 'string',
								'description' => 'The pending_action action_id for the candidate pair.',
							),
							'job_id'         => array(
								'type'        => 'integer',
								'description' => 'Review job the call belongs to. Selects the pair that job was started for.',
							),
							'verdict'        => array(
								'type'        => 'string',
								'enum'        => array( self::VERDICT_MERGE, self::VERDICT_DISTINCT, self::VERDICT_UNCERTAIN ),
								'description' => 'merge | distinct | uncertain',
							),
							'winner_post_id' => array(
								'type'        => 'integer',
								'description' => 'Required when verdict=merge. Must be one of the two posts in the pair.',
							),
							'reason'         => array(
								'type'        => 'string',
								'description' => 'Free-form rationale for audit.',
							),
						),
					),
					'execute_callback'    => array( $this, 'executeDecide' ),
					'permission_callback' => AbilityPermissions::canWrite(),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/**
	 * Inspect a pair: load both posts' lineups and the detector signals.
	 *
	 * @param array $input
	 * @return array|\WP_Error
	 */
	public function executeInspect( array $input ): array|\WP_Error {
		$pair = $this->loadPair( $input );
		if ( is_wp_error( $pair ) ) {
			return $pair;
		}
		$action    = $pair['action'];
		$pair_id   = $pair['pair_id'];
		$post_a_id = $pair['post_a_id'];
		$post_b_id = $pair['post_b_id'];

		$detector = new MergedBillDetectAbilities();
		$post_a   = $this->describePost( $post_a_id, $detector );
		$post_b   = $this->describePost( $post_b_id, $detector );

		$preview = (array) $action->get_preview();

		return array(
			'pair_id'        => $pair_id,
			'pair_key'       => ( (array) $action->get_apply_input() )['pair_key'] ?? null,
			'venue_term_id'  => (int) ( $preview['venue_term_id'] ?? 0 ),
			'start_datetime' => (string) ( $preview['start_datetime'] ?? '' ),
			'score'          => (int) ( $preview['score'] ?? 0 ),
			'signals'        => $preview['signals'] ?? array(),
			'evidence'       => $detector->mergeEvidence( $post_a_id, $post_b_id ),
			'post_a'         => $post_a,
			'post_b'         => $post_b,
		);
	}

	/**
	 * Apply a verdict to a pair.
	 *
	 * @param array $input
	 * @return array|\WP_Error
	 */
	public function executeDecide( array $input ): array|\WP_Error {
		$verdict = trim( (string) ( $input['verdict'] ?? '' ) );
		$reason  = trim( (string) ( $input['reason'] ?? '' ) );
		$winner  = (int) ( $input['winner_post_id'] ?? 0 );

		$valid_verdicts = array( self::VERDICT_MERGE, self::VERDICT_DISTINCT, self::VERDICT_UNCERTAIN );
		if ( ! in_array( $verdict, $valid_verdicts, true ) ) {
			return new \WP_Error(
				'invalid_verdict',
				'verdict must be one of: ' . implode( ', ', $valid_verdicts ),
				array( 'status' => 400 )
			);
		}

		$pair = $this->loadPair( $input );
		if ( is_wp_error( $pair ) ) {
			return $pair;
		}
		$pair_id   = $pair['pair_id'];
		$post_a_id = $pair['post_a_id'];
		$post_b_id = $pair['post_b_id'];

		$result = array(
			'pair_id' => $pair_id,
			'verdict' => $verdict,
			'reason'  => $reason,
		);

		// Another merge or an editor may have removed a post since the scan.
		if ( 'publish' !== get_post_status( $post_a_id ) || 'publish' !== get_post_status( $post_b_id ) ) {
			self::closeStale( $pair_id );
			$result['verdict'] = self::OUTCOME_STALE;
			return $result;
		}

		$metadata = array(
			'verdict' => $verdict,
			'reason'  => $reason,
		);

		if ( self::VERDICT_MERGE === $verdict ) {
			return $this->merge( $pair_id, $post_a_id, $post_b_id, $winner, $result, $metadata );
		}

		// No event changes. An uncertain verdict holds until the facts change.
		if ( self::VERDICT_UNCERTAIN === $verdict ) {
			$metadata['fingerprint'] = ( new MergedBillDetectAbilities() )->pairFingerprint( $post_a_id, $post_b_id );
		}

		$recorded = self::record(
			$pair_id,
			WP_Agent_Approval_Decision::rejected(),
			$metadata,
			null,
			self::VERDICT_DISTINCT === $verdict ? 'Verdict: distinct shows at same venue/time.' : 'Verdict: uncertain. No event was changed.'
		);

		return $recorded ? $result : new \WP_Error( 'record_failed', 'The verdict could not be stored.', array( 'status' => 500 ) );
	}

	/**
	 * Merge a pair after checking the live posts support it.
	 *
	 * A refused or failed merge leaves the pair pending, so it can be decided
	 * again.
	 */
	private function merge( string $pair_id, int $post_a_id, int $post_b_id, int $winner, array $result, array $metadata ): array|\WP_Error {
		if ( $winner !== $post_a_id && $winner !== $post_b_id ) {
			return new \WP_Error(
				'invalid_winner',
				'winner_post_id is required for verdict=merge and must equal one of the pair post IDs.',
				array( 'status' => 400 )
			);
		}

		$evidence = ( new MergedBillDetectAbilities() )->mergeEvidence( $post_a_id, $post_b_id );
		if ( ! $evidence['same_show'] ) {
			return new \WP_Error(
				'insufficient_evidence',
				'These posts do not show they are the same show. A merge needs the same venue and start time, no separate ticket pages, and either one shared ticket page or each post naming the other headliner. Decide distinct or uncertain instead.',
				array(
					'status'   => 422,
					'evidence' => $evidence,
				)
			);
		}

		$loser = ( $winner === $post_a_id ) ? $post_b_id : $post_a_id;
		if ( EventOwnership::isHumanOwned( $loser ) ) {
			if ( EventOwnership::isHumanOwned( $winner ) ) {
				return new \WP_Error(
					'human_owned',
					'Both events are human-owned, so neither can be trashed. Decide uncertain instead.',
					array( 'status' => 409 )
				);
			}

			// Same show either way: keep the event a person owns.
			list( $winner, $loser )    = array( $loser, $winner );
			$result['winner_adjusted'] = true;
		}

		$merge_ability = wp_get_ability( 'data-machine-events/merge-event-posts' );
		if ( ! $merge_ability ) {
			return new \WP_Error(
				'ability_missing',
				'data-machine-events/merge-event-posts ability is not registered.',
				array( 'status' => 500 )
			);
		}

		$merge_result = $merge_ability->execute(
			array(
				'winner_post_id' => $winner,
				'loser_post_id'  => $loser,
				'reason'         => $metadata['reason'],
			)
		);
		if ( is_wp_error( $merge_result ) ) {
			return $merge_result;
		}

		$metadata['winner_id'] = $winner;
		$metadata['loser_id']  = $loser;
		$metadata['evidence']  = $evidence;
		self::record( $pair_id, WP_Agent_Approval_Decision::accepted(), $metadata, $merge_result );

		$result['winner_post_id']    = $winner;
		$result['loser_post_id']     = $loser;
		$result['trashed']           = $merge_result['trashed'] ?? false;
		$result['ticket_url_merged'] = $merge_result['ticket_url_merged'] ?? false;
		$result['added_artist_ids']  = $merge_result['added_artist_ids'] ?? array();

		return $result;
	}

	/**
	 * Close a pair that no longer has two published posts.
	 *
	 * The row is rejected with the verdict `stale`, which decides nothing about
	 * the pair, so a restored post can be queued again.
	 */
	public static function closeStale( string $pair_id ): void {
		self::record(
			$pair_id,
			WP_Agent_Approval_Decision::rejected(),
			array( 'verdict' => self::OUTCOME_STALE ),
			null,
			'Closed: a post in the pair is no longer published.'
		);
	}

	/**
	 * Store the outcome of a pair that is still pending.
	 *
	 * @param string                     $pair_id  Pending action ID.
	 * @param WP_Agent_Approval_Decision $decision Decision.
	 * @param array                      $metadata Verdict and what it rests on.
	 * @param mixed                      $result   Merge result.
	 * @param string|null                $note     Why nothing was merged.
	 */
	private static function record( string $pair_id, WP_Agent_Approval_Decision $decision, array $metadata, $result = null, ?string $note = null ): bool {
		return true === PendingActionHelper::store()?->record_resolution( $pair_id, $decision, self::RESOLVER, $result, $note, $metadata );
	}

	/**
	 * Resolve the pair a call may act on.
	 *
	 * @param array $input Ability input with pair_id or job_id.
	 * @return array{pair_id: string, action: WP_Agent_Pending_Action, post_a_id: int, post_b_id: int}|\WP_Error
	 */
	private function loadPair( array $input ): array|\WP_Error {
		$pair_id = trim( (string) ( $input['pair_id'] ?? '' ) );

		if ( isset( $input['job_id'] ) ) {
			$context  = EngineData::retrieve( (int) $input['job_id'] )[ self::JOB_CONTEXT_KEY ] ?? array();
			$job_pair = is_array( $context ) ? (string) ( $context['pair_id'] ?? '' ) : '';
			if ( '' === $job_pair || ( '' !== $pair_id && $pair_id !== $job_pair ) ) {
				return new \WP_Error( 'pair_not_allowed', 'This job may only act on the pair it was started for.', array( 'status' => 403 ) );
			}
			$pair_id = $job_pair;
		}

		if ( '' === $pair_id ) {
			return new \WP_Error( 'invalid_input', 'pair_id is required.', array( 'status' => 400 ) );
		}

		LegacyPendingActionsMigration::import_one( $pair_id );
		$action = PendingActionHelper::store()?->get( $pair_id );
		if ( null === $action || MergedBillDetectAbilities::PENDING_ACTION_KIND !== $action->get_kind() ) {
			return new \WP_Error( 'not_found', 'Pending action not found or already resolved.', array( 'status' => 404 ) );
		}

		$apply     = (array) $action->get_apply_input();
		$post_a_id = (int) ( $apply['post_a_id'] ?? 0 );
		$post_b_id = (int) ( $apply['post_b_id'] ?? 0 );
		if ( $post_a_id <= 0 || $post_b_id <= 0 ) {
			return new \WP_Error( 'corrupt_action', 'Pending action does not contain both post IDs.', array( 'status' => 500 ) );
		}

		return array(
			'pair_id'   => $pair_id,
			'action'    => $action,
			'post_a_id' => $post_a_id,
			'post_b_id' => $post_b_id,
		);
	}

	/**
	 * Describe a post for the agent: title, body, performer, price, source URL,
	 * and start/end datetimes.
	 */
	private function describePost( int $post_id, MergedBillDetectAbilities $detector ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array(
				'id'      => $post_id,
				'missing' => true,
			);
		}

		$detail = $detector->loadEventDetail( $post_id );
		$dates  = \DataMachineEvents\Core\EventDatesTable::get( $post_id );

		return array(
			'id'             => $post_id,
			'title'          => $post->post_title,
			'body_text'      => $detail['body_text'],
			'performer'      => $detail['performer'],
			'price'          => $detail['price'],
			'start_datetime' => $dates ? $dates->start_datetime : '',
			'end_datetime'   => $dates ? $dates->end_datetime : '',
			'post_date'      => $post->post_date,
			'has_thumbnail'  => has_post_thumbnail( $post_id ),
			'ticket_url'     => $detail['ticket_url'],
			'source_url'     => $detail['source_url'],
			'human_owned'    => EventOwnership::isHumanOwned( $post_id ),
		);
	}
}
