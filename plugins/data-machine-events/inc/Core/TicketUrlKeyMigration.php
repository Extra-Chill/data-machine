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
 * the WP-Cron chain. Each batch reschedules the next one until the walk is
 * done, then records the key version so it never runs again.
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

	/** WP-Cron hook for one batch. */
	public const CRON_HOOK = 'datamachine_events_ticket_url_key_migration';

	/** Seconds between batches. */
	private const BATCH_INTERVAL = 15;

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

		add_action( self::CRON_HOOK, array( __CLASS__, 'runBatch' ) );
		self::maybeSchedule();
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
	 * Schedule the next batch when the migration is pending and not queued.
	 */
	public static function maybeSchedule(): void {
		if ( ! self::isPending() || false !== wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + self::BATCH_INTERVAL, self::CRON_HOOK );
	}

	/**
	 * Recompute one batch of stored keys and chain the next batch.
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

		if ( ! empty( $result['done'] ) ) {
			// Autoloaded: isPending() reads it on every request.
			update_option( self::VERSION_OPTION, self::KEY_VERSION, true );
			delete_option( self::CURSOR_OPTION );
		} else {
			update_option( self::CURSOR_OPTION, (int) $result['next_id'], false );
			wp_schedule_single_event( time() + self::BATCH_INTERVAL, self::CRON_HOOK );
		}

		do_action(
			'datamachine_log',
			'info',
			'Ticket URL key migration batch processed',
			array(
				'after_id' => $after_id,
				'next_id'  => (int) ( $result['next_id'] ?? 0 ),
				'updated'  => (int) ( $result['updated'] ?? 0 ),
				'done'     => ! empty( $result['done'] ),
			)
		);

		return $result;
	}
}
