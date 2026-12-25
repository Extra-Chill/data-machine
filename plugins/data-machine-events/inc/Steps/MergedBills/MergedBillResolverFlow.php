<?php
/**
 * Merged-Bill Resolver Flow
 *
 * Action Scheduler wiring for the merged-bill resolver (issues #256, #4539).
 *
 *   1. A recurring action runs the detector daily, persisting candidate pairs
 *      as pending actions with kind 'merged_bill_resolve'.
 *   2. The same run hands the queue to MergedBillReviewer, which starts one
 *      agent review job per pair. The agent decides through the
 *      merged-bill-inspect and merged-bill-decide abilities.
 *   3. A follow-up action logs what those reviews decided.
 *
 * The scan itself never merges: the detector flags, the review decides.
 *
 * @package DataMachineEvents\Steps\MergedBills
 * @since   0.34.0
 */

namespace DataMachineEvents\Steps\MergedBills;

use DataMachineEvents\Abilities\MergedBillDetectAbilities;

defined( 'ABSPATH' ) || exit;

class MergedBillResolverFlow {

	public const SCAN_HOOK = 'datamachine_events_merged_bill_scan';

	private static bool $registered = false;

	/**
	 * Register hooks. Idempotent — safe to call multiple times.
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( self::SCAN_HOOK, array( __CLASS__, 'runDetector' ), 10, 0 );
		MergedBillReviewer::register();

		// Schedule the recurring detector run once Action Scheduler is ready.
		// We register on init so any caller can also unschedule via the
		// standard as_unschedule_action() API if they want to take over the
		// schedule themselves.
		add_action( 'init', array( __CLASS__, 'maybeScheduleRecurring' ), 50 );
	}

	/**
	 * Ensure the recurring detector run is scheduled.
	 *
	 * Runs once per day.
	 *
	 * If Action Scheduler is unavailable we silently no-op — the CLI
	 * surface (`wp data-machine-events check merged-bills`) is still
	 * usable, the detector just won't run on its own.
	 */
	public static function maybeScheduleRecurring(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		$interval = DAY_IN_SECONDS;

		// Cheap path: the schedule was confirmed recently. The transient lives
		// in the persistent object cache, so steady-state requests skip the
		// Action Scheduler lookup; a deleted action is recreated within an hour.
		$checked_key = 'datamachine_events_merged_bill_scan_checked';
		if ( (string) get_transient( $checked_key ) === (string) $interval ) {
			return;
		}

		if ( false !== as_next_scheduled_action( self::SCAN_HOOK ) ) {
			set_transient( $checked_key, (string) $interval, HOUR_IN_SECONDS );
			return;
		}

		set_transient( $checked_key, (string) $interval, HOUR_IN_SECONDS );

		as_schedule_recurring_action(
			time() + 5 * MINUTE_IN_SECONDS,
			$interval,
			self::SCAN_HOOK,
			array(),
			'data-machine-events'
		);
	}

	/**
	 * Run the detector, then start reviews for the queued pairs.
	 */
	public static function runDetector(): void {
		$params = array(
			'days_ahead' => MergedBillDetectAbilities::DEFAULT_DAYS_AHEAD,
			'threshold'  => MergedBillDetectAbilities::DEFAULT_THRESHOLD,
			'limit'      => MergedBillDetectAbilities::DEFAULT_LIMIT,
		);

		$ability = new MergedBillDetectAbilities();
		$result  = $ability->execute( $params );
		if ( is_wp_error( $result ) ) {
			do_action( 'datamachine_log', 'warning', 'Merged-bill detector scan skipped.', array( 'reason' => $result->get_error_message() ) );
			return;
		}

		do_action(
			'datamachine_log',
			'info',
			'Merged-bill detector scan complete.',
			array(
				'scanned_pairs'   => $result['scanned_pairs'] ?? 0,
				'queued'          => $result['queued'] ?? 0,
				'skipped_decided' => $result['skipped_decided'] ?? 0,
				'threshold'       => $result['threshold'] ?? 0,
			)
		);

		MergedBillReviewer::run( (int) ( $result['queued'] ?? 0 ) );
	}
}
