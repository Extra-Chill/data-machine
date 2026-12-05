<?php
/**
 * Ticket URL Key Migration
 *
 * One-time, batched, version-gated recompute of the stored ticket dedup keys
 * after the #4264 normalizer change. Before #4264 the key dropped every query
 * parameter except `u`/`e`, so platforms that carry the event ID in the query
 * string (Wholly Ticket `?event_id=`, Showare `?evt=`, PatronManager) shared
 * one key across hundreds of unrelated events.
 *
 * The work itself is the `data-machine-events/resync-ticket-urls` ability in
 * batch mode; this class only owns the version gate, the resumable cursor, and
 * the Action Scheduler chain. Each batch enqueues the next one as an async
 * Action Scheduler action until the walk is done, then records the key
 * version so it never runs again. Because the follow-up is enqueued
 * immediately (no delay), a single Action Scheduler queue run keeps claiming
 * batches until it hits its time limit, so throughput no longer depends on how
 * often WP-Cron fires (#4270).
 *
 * The first release (v0.110.1) chained WP-Cron single events instead. Any
 * leftover legacy cron event is cleared on load; the stored cursor is reused
 * as-is, so an in-flight walk resumes where it stopped with no reset.
 *
 * Safety: the only write is `_datamachine_ticket_url`, recomputed from the
 * event's own Event Details `ticketUrl` attribute. Titles, content, dates,
 * venues, and every other meta key are untouched. Events with no ticketUrl
 * attribute are skipped (their stored key is left alone). Re-running is a
 * no-op once keys match the current normalizer, so the walk is idempotent
 * and safe to resume from the cursor after an interruption.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachineEvents\Abilities\TicketUrlResyncAbilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Version-gated batched backfill of ticket dedup keys.
 */
class TicketUrlKeyMigration {

	/** Ticket key shape version. Bump when datamachine_normalize_ticket_url() changes. */
	public const KEY_VERSION = 2;

	/** Option holding the completed key version. */
	public const VERSION_OPTION = 'datamachine_events_ticket_url_key_version';

	/** Option holding the resumable post-ID cursor. */
	public const CURSOR_OPTION = 'datamachine_events_ticket_url_key_cursor';

	/** Action Scheduler hook for one batch. */
	public const ACTION_HOOK = 'datamachine_events_ticket_url_key_migration_batch';

	/** Action Scheduler group. */
	public const ACTION_GROUP = 'data-machine-events';

	/** Legacy WP-Cron hook used by v0.110.1; cleared on load. */
	public const LEGACY_CRON_HOOK = 'datamachine_events_ticket_url_key_migration';

	/** Transient that throttles the per-request "is a batch queued?" check. */
	private const CHECK_THROTTLE_TRANSIENT = 'datamachine_events_ticket_url_key_check';

	/** Seconds between per-request queue checks while pending. */
	private const CHECK_THROTTLE_SECONDS = 60;

	/** @var bool Whether hooks are registered. */
	private static bool $registered = false;

	/**
	 * Register the batch handler and schedule the migration when pending.
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( self::ACTION_HOOK, array( __CLASS__, 'handleAction' ) );
		// A legacy cron event that still fires only hands off to Action Scheduler.
		add_action( self::LEGACY_CRON_HOOK, array( __CLASS__, 'maybeSchedule' ) );

		self::clearLegacyCron();

		if ( ! self::isPending() ) {
			return;
		}

		// Action Scheduler's data store is ready on `action_scheduler_init`.
		if ( did_action( 'action_scheduler_init' ) ) {
			self::maybeScheduleThrottled();
		} else {
			add_action( 'action_scheduler_init', array( __CLASS__, 'maybeScheduleThrottled' ) );
		}
	}

	/**
	 * Whether stored keys still predate the current key version.
	 *
	 * @return bool
	 */
	public static function isPending(): bool {
		return (int) get_option( self::VERSION_OPTION, 0 ) < self::KEY_VERSION;
	}

	/**
	 * Remove any leftover v0.110.1 WP-Cron batch event.
	 *
	 * The cursor option is untouched, so the Action Scheduler chain resumes
	 * from wherever the cron chain stopped.
	 */
	public static function clearLegacyCron(): void {
		if ( false !== wp_next_scheduled( self::LEGACY_CRON_HOOK ) ) {
			wp_clear_scheduled_hook( self::LEGACY_CRON_HOOK );
		}
	}

	/**
	 * Per-request entry point: check the queue at most once per throttle window.
	 */
	public static function maybeScheduleThrottled(): void {
		if ( ! self::isPending() || false !== get_transient( self::CHECK_THROTTLE_TRANSIENT ) ) {
			return;
		}
		set_transient( self::CHECK_THROTTLE_TRANSIENT, 1, self::CHECK_THROTTLE_SECONDS );
		self::maybeSchedule();
	}

	/**
	 * Enqueue a batch when the migration is pending and no batch is queued or running.
	 *
	 * @return bool Whether a new batch action was enqueued.
	 */
	public static function maybeSchedule(): bool {
		if ( ! self::isPending() || ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}
		// Covers pending and in-progress actions, so a running batch blocks a second chain.
		if ( as_has_scheduled_action( self::ACTION_HOOK, null, self::ACTION_GROUP ) ) {
			return false;
		}
		return self::enqueue( (int) get_option( self::CURSOR_OPTION, 0 ) );
	}

	/**
	 * Action Scheduler callback for one batch.
	 *
	 * The `after_id` argument only makes each queued action unique; the
	 * stored cursor option stays the source of truth for where to resume.
	 *
	 * @param int $after_id Cursor the action was enqueued for (advisory).
	 */
	public static function handleAction( $after_id = 0 ): void {
		unset( $after_id );
		self::runBatch();
	}

	/**
	 * Recompute one batch of stored keys and enqueue the next batch.
	 *
	 * @param int $batch_size Optional batch size override.
	 * @return array Batch result from the resync ability.
	 */
	public static function runBatch( int $batch_size = TicketUrlResyncAbilities::DEFAULT_BATCH_SIZE ): array {
		if ( ! self::isPending() ) {
			return array( 'done' => true );
		}

		$after_id = (int) get_option( self::CURSOR_OPTION, 0 );
		$result   = ( new TicketUrlResyncAbilities() )->resyncBatch( $after_id, $batch_size, false );
		$next_id  = (int) ( $result['next_id'] ?? 0 );

		if ( ! empty( $result['done'] ) ) {
			// Autoloaded: isPending() reads it on every request.
			update_option( self::VERSION_OPTION, self::KEY_VERSION, true );
			delete_option( self::CURSOR_OPTION );
			delete_transient( self::CHECK_THROTTLE_TRANSIENT );
		} else {
			update_option( self::CURSOR_OPTION, $next_id, false );
			self::enqueue( $next_id );
		}

		do_action(
			'datamachine_log',
			'info',
			'Ticket URL key migration batch processed',
			array(
				'after_id' => $after_id,
				'next_id'  => $next_id,
				'updated'  => (int) ( $result['updated'] ?? 0 ),
				'done'     => ! empty( $result['done'] ),
			)
		);

		return $result;
	}

	/**
	 * Enqueue one async batch action for the given cursor.
	 *
	 * Unique per hook + group + args, so concurrent schedulers that read the
	 * same cursor collapse onto one action.
	 *
	 * @param int $after_id Cursor the batch resumes after.
	 * @return bool Whether an action was enqueued.
	 */
	private static function enqueue( int $after_id ): bool {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		return (int) as_enqueue_async_action( self::ACTION_HOOK, array( $after_id ), self::ACTION_GROUP, true ) > 0;
	}
}
