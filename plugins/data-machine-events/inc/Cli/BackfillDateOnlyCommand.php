<?php
/**
 * WP-CLI command to backfill the date-only event flag.
 *
 * One-time backfill for #4315: flags existing events whose Event Details
 * block has a startDate but no startTime so render paths stop printing the
 * stored 00:00:00 placeholder as a real midnight start. Events with an
 * explicit "00:00" start time are real midnight shows and are not flagged.
 *
 * @package DataMachineEvents\Cli
 */

namespace DataMachineEvents\Cli;

use DataMachineEvents\Blocks\Calendar\Cache\CacheInvalidator;
use DataMachineEvents\Core\EventDateOnly;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backfill the `_datamachine_event_date_only` flag.
 */
class BackfillDateOnlyCommand {

	/**
	 * Flag existing date-only events (startDate set, no startTime).
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would change without writing.
	 *
	 * [--batch-size=<n>]
	 * : Posts scanned per batch.
	 * ---
	 * default: 500
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp data-machine-events backfill-date-only --dry-run
	 *     wp data-machine-events backfill-date-only
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		unset( $args );
		$dry_run    = ! empty( $assoc_args['dry-run'] );
		$batch_size = max( 1, (int) ( $assoc_args['batch-size'] ?? 500 ) );

		$stats = EventDateOnly::backfill(
			$dry_run,
			$batch_size,
			function ( int $post_id ) use ( $dry_run ): void {
				\WP_CLI::log( ( $dry_run ? 'Would flag' : 'Flagged' ) . " event {$post_id} as date-only." );
			}
		);

		if ( ! $dry_run && ( $stats['flagged'] > 0 || $stats['cleared'] > 0 ) && class_exists( CacheInvalidator::class ) ) {
			CacheInvalidator::invalidate_all();
		}

		\WP_CLI::success(
			sprintf(
				'%s %d event(s) date-only, cleared %d stale flag(s), scanned %d.',
				$dry_run ? 'Dry run: would flag' : 'Flagged',
				$stats['flagged'],
				$stats['cleared'],
				$stats['scanned']
			)
		);
	}
}
