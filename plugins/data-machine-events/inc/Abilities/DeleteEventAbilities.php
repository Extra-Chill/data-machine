<?php
/**
 * Delete Event Ability
 *
 * Soft-deletes (trashes) one or more event posts so they can be recovered
 * from the trash if the action was wrong. Designed for the agent flow:
 *
 *   1. data-machine-events/get-venue-events finds duplicates at the wrong venue
 *   2. data-machine-events/delete-event trashes the stale post
 *   3. (optional) data-machine-events/update-event corrects the kept one
 *
 * Uses wp_trash_post() — never wp_delete_post() — so the dedupe/upsert
 * system can still find the post if it reappears in a scrape, and so an
 * operator can restore from wp-admin if the agent picked the wrong one.
 *
 * @package DataMachineEvents\Abilities
 * @since   0.39.0
 */

namespace DataMachineEvents\Abilities;

use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventRevisions;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Utilities\EventIdentifierGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DeleteEventAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			$this->registerAbility();
			self::$registered = true;
		}
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'data-machine-events/delete-event',
				array(
					'label'               => __( 'Delete event', 'data-machine-events' ),
					'description'         => __( 'Soft-delete (trash) one or more event posts. Use reason_type=cancelled to protect cancelled events from re-import; duplicate/other keep ordinary trash behavior. Not a hard delete.', 'data-machine-events' ),
					'category'            => 'datamachine-events-events',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'event'       => array(
								'type'        => 'integer',
								'description' => 'Single event post ID to trash.',
							),
							'events'      => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'integer' ),
								'description' => 'Array of event post IDs to trash.',
							),
							'reason_type' => array(
								'type'        => 'string',
								'enum'        => array( 'cancelled', 'duplicate', 'other' ),
								'default'     => 'other',
								'description' => 'Use cancelled to prevent the importer from restoring or recreating the event.',
							),
							'reason'      => array(
								'type'        => 'string',
								'description' => 'Free-form reason recorded in the audit log and echoed back in the response.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'deleted'     => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'id'         => array( 'type' => 'integer' ),
										'title'      => array( 'type' => 'string' ),
										'venue_name' => array( 'type' => 'string' ),
										'start_date' => array( 'type' => 'string' ),
									),
								),
							),
							'skipped'     => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'id'     => array( 'type' => 'integer' ),
										'reason' => array( 'type' => 'string' ),
									),
								),
							),
							'reason_type' => array( 'type' => 'string' ),
							'reason'      => array( 'type' => 'string' ),
							'summary'     => array(
								'type'       => 'object',
								'properties' => array(
									'deleted' => array( 'type' => 'integer' ),
									'skipped' => array( 'type' => 'integer' ),
									'total'   => array( 'type' => 'integer' ),
								),
							),
							'message'     => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => AbilityPermissions::canWrite(),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/**
	 * Execute the trash operation.
	 *
	 * @param array $input {
	 *     @type int      $event  Single event post ID (alternative to events[]).
	 *     @type int[]    $events Array of event post IDs.
	 *     @type string   $reason Free-form audit reason.
	 *     @type string   $reason_type cancelled, duplicate, or other (default).
	 * }
	 * @return array|\WP_Error
	 */
	public function execute( array $input ): array|\WP_Error {
		$ids         = $this->normalizeIds( $input );
		$reason      = trim( (string) ( $input['reason'] ?? '' ) );
		$reason_type = (string) ( $input['reason_type'] ?? 'other' );

		if ( ! in_array( $reason_type, array( 'cancelled', 'duplicate', 'other' ), true ) ) {
			return new \WP_Error( 'invalid_reason_type', 'reason_type must be cancelled, duplicate, or other.', array( 'status' => 400 ) );
		}

		if ( empty( $ids ) ) {
			return new \WP_Error(
				'missing_event',
				'Either "event" (single post ID) or "events" (array of post IDs) is required.',
				array( 'status' => 400 )
			);
		}

		$deleted = array();
		$skipped = array();

		foreach ( $ids as $post_id ) {
			$result = $this->trashSingle( $post_id, $reason, $reason_type );
			if ( isset( $result['deleted'] ) ) {
				$deleted[] = $result['deleted'];
			} else {
				$skipped[] = $result['skipped'] ?? array();
			}
		}

		$summary = array(
			'deleted' => count( $deleted ),
			'skipped' => count( $skipped ),
			'total'   => count( $ids ),
		);

		return array(
			'deleted'     => $deleted,
			'skipped'     => $skipped,
			'reason_type' => $reason_type,
			'reason'      => $reason,
			'summary'     => $summary,
			'message'     => $this->buildSummaryMessage( $summary['deleted'], $summary['skipped'] ),
		);
	}

	/**
	 * Normalize input to a flat array of unique positive integer post IDs.
	 *
	 * @param array $input Raw input.
	 * @return int[]
	 */
	private function normalizeIds( array $input ): array {
		$ids = array();

		if ( ! empty( $input['events'] ) && is_array( $input['events'] ) ) {
			foreach ( $input['events'] as $value ) {
				$id = (int) $value;
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
		}

		if ( ! empty( $input['event'] ) ) {
			$id = (int) $input['event'];
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Trash a single event post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $reason  Audit reason.
	 * @param string $reason_type Deletion intent.
	 * @return array{deleted?: array, skipped?: array}
	 */
	private function trashSingle( int $post_id, string $reason, string $reason_type ): array {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return array(
				'skipped' => array(
					'id'     => $post_id,
					'reason' => 'Post not found.',
				),
			);
		}

		if ( Event_Post_Type::POST_TYPE !== $post->post_type ) {
			return array(
				'skipped' => array(
					'id'     => $post_id,
					'reason' => sprintf( 'Wrong post_type: expected "%s", got "%s".', Event_Post_Type::POST_TYPE, $post->post_type ),
				),
			);
		}

		if ( 'trash' === $post->post_status && 'cancelled' !== $reason_type ) {
			return array(
				'skipped' => array(
					'id'     => $post_id,
					'reason' => 'Already in trash.',
				),
			);
		}

		// Snapshot identity before trashing so the agent has something to confirm to the user.
		$title      = $post->post_title;
		$venue_name = $this->lookupVenueName( $post_id );
		$start_date = $this->lookupStartDate( $post );

		// An already-trashed event can still be upgraded to a protected cancellation.
		$trashed = 'trash' === $post->post_status ? $post : EventRevisions::trash_post( $post_id );

		if ( ! $trashed ) {
			return array(
				'skipped' => array(
					'id'     => $post_id,
					'reason' => 'wp_trash_post() returned false; nothing was changed.',
				),
			);
		}

		if ( 'cancelled' === $reason_type ) {
			$this->protectCancellation( $post, $venue_name );
		}

		// Mirror the audit pattern used by MergeEventPostsAbilities — emit a
		// datamachine_log entry and fire a dedicated action so future audit
		// primitives can subscribe without us having to invent storage here.
		do_action(
			'datamachine_log',
			'info',
			'Trashed event post.',
			array(
				'post_id'     => $post_id,
				'title'       => $title,
				'venue_name'  => $venue_name,
				'start_date'  => $start_date,
				'reason'      => $reason,
				'reason_type' => $reason_type,
				'source'      => 'delete-event-ability',
			)
		);

		/**
		 * Fires after an event post is trashed by the delete-event ability.
		 *
		 * Audit/logging consumers can listen here without us coupling to a
		 * specific storage primitive. Mirrors `datamachine_log` so existing
		 * subscribers stay valid.
		 *
		 * @since 0.39.0
		 *
		 * @param int    $post_id    Trashed post ID.
		 * @param string $title      Post title at trash time.
		 * @param string $venue_name Venue name at trash time (may be empty).
		 * @param string $start_date startDate block attribute (may be empty).
		 * @param string $reason     Operator-supplied reason (may be empty).
		 */
		do_action( 'data_machine_events_event_trashed', $post_id, $title, $venue_name, $start_date, $reason );

		return array(
			'deleted' => array(
				'id'         => $post_id,
				'title'      => $title,
				'venue_name' => $venue_name,
				'start_date' => $start_date,
			),
		);
	}

	/**
	 * Protect a cancellation using the existing fill-only trash guard.
	 *
	 * Historical imports have no source metadata. Link both identifier versions
	 * for each title/date/venue-based importer so they resolve even from trash.
	 * Primary and previously linked identities are deliberately left intact.
	 *
	 * @param \WP_Post $post Event snapshot before trashing.
	 * @param string   $venue_name Assigned venue name.
	 */
	private function protectCancellation( \WP_Post $post, string $venue_name ): void {
		EventOwnership::markHumanOwned( (int) $post->ID, get_current_user_id() );

		foreach ( parse_blocks( $post->post_content ) as $block ) {
			if ( Event_Post_Type::EVENT_DETAILS_BLOCK_NAME !== ( $block['blockName'] ?? '' ) ) {
				continue;
			}
			$attrs = $block['attrs'];
			$date  = (string) ( $attrs['startDate'] ?? '' );
			$venue = '' !== $venue_name ? $venue_name : (string) ( $attrs['venue'] ?? '' );
			if ( '' === $date || '' === $venue || '' === $post->post_title ) {
				return;
			}
			$identifiers = array_unique(
				array(
					EventIdentifierGenerator::generate( $post->post_title, $date, $venue, (string) ( $attrs['startTime'] ?? '' ), (string) ( $attrs['venueTimezone'] ?? '' ) ),
					EventIdentifierGenerator::generateLegacy( $post->post_title, $date, $venue ),
				)
			);
			foreach ( array( 'dice_fm', 'axs', 'see_tickets', 'universal_web_scraper', 'single_recurring', 'event_flyer', 'ticketmaster' ) as $source ) {
				foreach ( $identifiers as $identifier ) {
					EventOwnership::linkSourceIdentity( (int) $post->ID, hash( 'sha256', $source . "\0" . $identifier ) );
				}
			}
			return;
		}
	}

	/**
	 * Look up the first assigned venue term name for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string Venue name or empty string.
	 */
	private function lookupVenueName( int $post_id ): string {
		$terms = wp_get_post_terms( $post_id, 'venue', array( 'fields' => 'names' ) );
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return '';
		}
		return (string) $terms[0];
	}

	/**
	 * Pull startDate out of the event-details block.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string YYYY-MM-DD or empty string.
	 */
	private function lookupStartDate( \WP_Post $post ): string {
		$blocks = parse_blocks( $post->post_content );
		foreach ( $blocks as $block ) {
			if ( Event_Post_Type::EVENT_DETAILS_BLOCK_NAME === ( $block['blockName'] ?? '' ) ) {
				return (string) ( $block['attrs']['startDate'] ?? '' );
			}
		}
		return '';
	}

	/**
	 * Build a human-readable summary for the agent.
	 *
	 * @param int $deleted Count of trashed posts.
	 * @param int $skipped Count of skipped posts.
	 * @return string
	 */
	private function buildSummaryMessage( int $deleted, int $skipped ): string {
		$parts = array();

		if ( $deleted > 0 ) {
			$parts[] = sprintf( 'Trashed %d event%s', $deleted, 1 === $deleted ? '' : 's' );
		}

		if ( $skipped > 0 ) {
			$parts[] = sprintf( '%d skipped', $skipped );
		}

		if ( empty( $parts ) ) {
			return 'No events processed.';
		}

		return implode( ', ', $parts ) . '.';
	}
}
