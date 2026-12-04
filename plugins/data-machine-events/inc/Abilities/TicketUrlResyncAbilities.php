<?php
/**
 * Ticket URL Resync Abilities
 *
 * Re-normalizes ticket URL meta from block content to recover from
 * the v0.8.39 bug that stripped identity parameters from affiliate URLs,
 * and from the pre-#4264 key shape that dropped every non-`u`/`e` query
 * param (collapsing e.g. every Wholly Ticket `?event_id=` onto one key).
 *
 * Two modes:
 * - Legacy: `limit` / `future_only` over the event-dates query (unchanged).
 * - Batch: pass `after_id` and/or `batch_size` to walk every event post by
 *   ascending ID with a resumable cursor. TicketUrlKeyMigration drives this
 *   mode once on upgrade; the CLI exposes it via `--after-id`/`--batch-size`.
 *
 * `EVENT_TICKET_URL_META_KEY` (`_datamachine_ticket_url`) is a DEDUP
 * COMPARISON KEY, not a redirect-safe URL — see the docblock on
 * `datamachine_normalize_ticket_url()` (event-dates-sync.php) and issue
 * #821. This class only ever recomputes/compares that meta; it must never
 * be read expecting the complete, as-authored ticket URL.
 *
 * Abilities API integration pattern:
 * - Registers ability via wp_register_ability() on wp_abilities_api_init hook
 * - Static $registered flag prevents duplicate registration when instantiated multiple times
 * - execute_callback receives validated input, returns structured result
 * - permission_callback enforces admin capability requirement
 *
 * @package DataMachineEvents\Abilities
 * @since 0.10.11
 */

namespace DataMachineEvents\Abilities;

use DataMachineEvents\Abilities\EventDateQueryAbilities;
use DataMachineEvents\Core\Event_Post_Type;
use function DataMachineEvents\Core\datamachine_normalize_ticket_url;
use const DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TicketUrlResyncAbilities {

	private const DEFAULT_LIMIT = -1;

	public const DEFAULT_BATCH_SIZE = 200;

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
				'data-machine-events/resync-ticket-urls',
				array(
					'label'               => __( 'Resync Ticket URLs', 'data-machine-events' ),
					'description'         => __( 'Re-normalize ticket URL meta from block content', 'data-machine-events' ),
					'category'            => 'datamachine-events-events',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'dry_run'     => array(
								'type'        => 'boolean',
								'description' => 'Preview changes without applying (default: true)',
								'default'     => true,
							),
							'limit'       => array(
								'type'        => 'integer',
								'description' => 'Maximum events to process (default: -1 for all)',
								'default'     => -1,
							),
							'future_only' => array(
								'type'        => 'boolean',
								'description' => 'Only process events with future start dates (default: false)',
								'default'     => false,
							),
							'after_id'    => array(
								'type'        => 'integer',
								'description' => 'Batch mode: process event posts with an ID greater than this cursor.',
							),
							'batch_size'  => array(
								'type'        => 'integer',
								'description' => 'Batch mode: maximum event posts to inspect in this call.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'dry_run' => array( 'type' => 'boolean' ),
							'updated' => array( 'type' => 'integer' ),
							'skipped' => array( 'type' => 'integer' ),
							'changes' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'post_id' => array( 'type' => 'integer' ),
										'title'   => array( 'type' => 'string' ),
										'old'     => array( 'type' => 'string' ),
										'new'     => array( 'type' => 'string' ),
									),
								),
							),
							'message' => array( 'type' => 'string' ),
							'next_id' => array( 'type' => 'integer' ),
							'done'    => array( 'type' => 'boolean' ),
						),
					),
					'execute_callback'    => array( $this, 'executeResync' ),
					'permission_callback' => AbilityPermissions::canWrite(),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/**
	 * Execute ticket URL resync.
	 *
	 * @param array $input Input parameters
	 * @return array Results with updated counts and change details
	 */
	public function executeResync( array $input ): array {
		if ( isset( $input['after_id'] ) || isset( $input['batch_size'] ) ) {
			return $this->resyncBatch(
				absint( $input['after_id'] ?? 0 ),
				absint( $input['batch_size'] ?? self::DEFAULT_BATCH_SIZE ),
				(bool) ( $input['dry_run'] ?? true )
			);
		}

		$dry_run     = $input['dry_run'] ?? true;
		$limit       = (int) ( $input['limit'] ?? self::DEFAULT_LIMIT );
		$future_only = $input['future_only'] ?? false;

		$event_query = new EventDateQueryAbilities();
		$query_input = array(
			'scope'    => $future_only ? 'upcoming' : 'all',
			'per_page' => $limit,
			'status'   => 'any',
			'order'    => 'DESC',
		);

		$result  = $event_query->executeQueryEvents( $query_input );
		$events  = $result['posts'];
		$updated = 0;
		$skipped = 0;
		$changes = array();

		foreach ( $events as $event ) {
			$change = $this->resyncEvent( $event, (bool) $dry_run );
			if ( null === $change ) {
				++$skipped;
				continue;
			}
			$changes[] = $change;
			++$updated;
		}

		$message = $this->buildSummaryMessage( $dry_run, $updated, $skipped );

		return array(
			'dry_run' => $dry_run,
			'updated' => $updated,
			'skipped' => $skipped,
			'changes' => $changes,
			'message' => $message,
		);
	}

	/**
	 * Recompute stored ticket keys for one batch of event posts.
	 *
	 * Walks every event post (any status except auto-draft/inherit) by
	 * ascending ID, so the cursor is stable while imports keep running.
	 *
	 * @param int  $after_id   Process posts with an ID greater than this.
	 * @param int  $batch_size Maximum posts to inspect (1-1000).
	 * @param bool $dry_run    Preview only.
	 * @return array Result with updated/skipped counts, changes, next_id, and done.
	 */
	public function resyncBatch( int $after_id, int $batch_size, bool $dry_run ): array {
		global $wpdb;

		$batch_size = max( 1, min( 1000, $batch_size > 0 ? $batch_size : self::DEFAULT_BATCH_SIZE ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor walk over IDs; WP_Query has no ID > cursor clause.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit') AND ID > %d ORDER BY ID ASC LIMIT %d",
				$wpdb->posts,
				Event_Post_Type::POST_TYPE,
				$after_id,
				$batch_size
			)
		);

		$updated = 0;
		$skipped = 0;
		$changes = array();
		$next_id = $after_id;
		foreach ( array_map( 'intval', (array) $ids ) as $post_id ) {
			$next_id = $post_id;
			$event   = get_post( $post_id );
			$change  = $event instanceof \WP_Post ? $this->resyncEvent( $event, $dry_run ) : null;
			if ( null === $change ) {
				++$skipped;
				continue;
			}
			$changes[] = $change;
			++$updated;
		}

		return array(
			'dry_run' => $dry_run,
			'updated' => $updated,
			'skipped' => $skipped,
			'changes' => $changes,
			'message' => $this->buildSummaryMessage( $dry_run, $updated, $skipped ),
			'next_id' => $next_id,
			'done'    => count( (array) $ids ) < $batch_size,
		);
	}

	/**
	 * Recompute one event's stored ticket key from its block attribute.
	 *
	 * @param \WP_Post $event   Event post.
	 * @param bool     $dry_run Preview only.
	 * @return array|null Change row, or null when nothing changes.
	 */
	private function resyncEvent( \WP_Post $event, bool $dry_run ): ?array {
		$ticket_url = $this->extractTicketUrl( $event->ID );
		if ( empty( $ticket_url ) ) {
			return null;
		}

		$new_normalized = datamachine_normalize_ticket_url( $ticket_url );
		$old_normalized = (string) get_post_meta( $event->ID, EVENT_TICKET_URL_META_KEY, true );
		if ( $new_normalized === $old_normalized ) {
			return null;
		}

		if ( ! $dry_run ) {
			update_post_meta( $event->ID, EVENT_TICKET_URL_META_KEY, $new_normalized );
		}

		return array(
			'post_id' => $event->ID,
			'title'   => $event->post_title,
			'old'     => '' !== $old_normalized ? $old_normalized : '(empty)',
			'new'     => $new_normalized,
		);
	}

	/**
	 * Extract ticket URL from Event Details block.
	 *
	 * @param int $post_id Post ID
	 * @return string Ticket URL or empty string
	 */
	private function extractTicketUrl( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}

		$blocks = parse_blocks( $post->post_content );
		return $this->findTicketUrlInBlocks( $blocks );
	}

	/**
	 * Recursively search blocks for ticket URL.
	 *
	 * @param array $blocks Block array
	 * @return string Ticket URL or empty string
	 */
	private function findTicketUrlInBlocks( array $blocks ): string {
		foreach ( $blocks as $block ) {
			if ( Event_Post_Type::EVENT_DETAILS_BLOCK_NAME === $block['blockName'] ) {
				return $block['attrs']['ticketUrl'] ?? '';
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$result = $this->findTicketUrlInBlocks( $block['innerBlocks'] );
				if ( $result ) {
					return $result;
				}
			}
		}
		return '';
	}

	/**
	 * Build summary message.
	 *
	 * @param bool $dry_run Whether this is a dry run
	 * @param int  $updated Updated count
	 * @param int  $skipped Skipped count
	 * @return string Summary message
	 */
	private function buildSummaryMessage( bool $dry_run, int $updated, int $skipped ): string {
		if ( $dry_run ) {
			return "{$updated} events would be updated, {$skipped} skipped. Run with --execute to apply.";
		}

		return "Updated: {$updated}, Skipped: {$skipped}";
	}
}
