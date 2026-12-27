<?php
/**
 * Run one batch of the legacy event revision migration.
 *
 * @package DataMachineEvents\Cli
 */

namespace DataMachineEvents\Cli;

use DataMachineEvents\Tasks\EventRevisionCleanup;

final class CleanupEventRevisionsCommand {

	/**
	 * Preview or delete one batch of legacy event revisions on the current site.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Preview without deleting anything (the default).
	 *
	 * [--apply]
	 * : Delete the batch. Requires the cutoff ID reported by the preview.
	 *
	 * [--after-id=<id>]
	 * : Resume after this revision ID. Default: 0.
	 *
	 * [--through-id=<id>]
	 * : Inclusive snapshot cutoff. Defaults to the current maximum post ID for a preview.
	 *
	 * [--limit=<n>]
	 * : Maximum revisions to process (1–2000). Default: 1000.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$apply   = isset( $assoc_args['apply'] );
		$options = array( 'min_range' => 0 );
		$after   = filter_var( $assoc_args['after-id'] ?? 0, FILTER_VALIDATE_INT, array( 'options' => $options ) );
		$through = filter_var( $assoc_args['through-id'] ?? 0, FILTER_VALIDATE_INT, array( 'options' => $options ) );
		$limit   = filter_var( $assoc_args['limit'] ?? 1000, FILTER_VALIDATE_INT );
		if ( ( $apply && ( isset( $assoc_args['dry-run'] ) || ! isset( $assoc_args['through-id'] ) ) )
			|| false === $after || false === $through || false === $limit || $limit < 1 || $limit > EventRevisionCleanup::MAX_BATCH_SIZE ) {
			\WP_CLI::error( 'Use a nonnegative ID range and a limit of 1–2000. Apply requires --through-id and cannot be combined with --dry-run.' );
			return;
		}

		if ( ! isset( $assoc_args['through-id'] ) ) {
			$through = EventRevisionCleanup::snapshot();
			if ( is_wp_error( $through ) ) {
				\WP_CLI::error( $through->get_error_message() );
				return;
			}
		}
		if ( $after > $through ) {
			\WP_CLI::error( '--after-id must not exceed --through-id.' );
			return;
		}
		\WP_CLI::log( sprintf( 'Batch: --after-id=%d --through-id=%d --limit=%d', $after, $through, $limit ) );

		$result = EventRevisionCleanup::run_batch( $after, $through, $limit, ! $apply );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
			return;
		}
		\WP_CLI::log( sprintf( 'Matched: %d; deleted: %d.', $result['matched'], $result['deleted'] ) );
		if ( $result['has_more'] ) {
			\WP_CLI::log( sprintf( 'Next batch: --after-id=%d --through-id=%d --limit=%d', $result['next_id'], $through, $limit ) );
		} else {
			\WP_CLI::log( 'Reached the end of this snapshot.' );
		}
		if ( ! $apply ) {
			\WP_CLI::log( 'Dry run only. Use --apply and the original batch arguments to delete this batch.' );
		}
	}
}
