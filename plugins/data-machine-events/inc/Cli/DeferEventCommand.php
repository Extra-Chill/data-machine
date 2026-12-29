<?php
/**
 * Explicitly defer an imported event until its source lists it again.
 *
 * @package DataMachineEvents\Cli
 */

namespace DataMachineEvents\Cli;

use DataMachineEvents\Core\EventImportDraft;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DeferEventCommand {
	/**
	 * Draft a published import and allow the original flow to republish it on re-import.
	 *
	 * Use only for intentional import deferrals, not editorial removals.
	 * Existing drafts are not eligible for retroactive marking.
	 *
	 * ## OPTIONS
	 *
	 * <event-id>
	 * : Published event post ID.
	 */
	public function __invoke( array $args ): void {
		if ( ! EventImportDraft::defer( absint( $args[0] ) ) ) {
			\WP_CLI::error( 'Could not record an import deferral. Verify the event status and import provenance.' );
		}
		\WP_CLI::success( 'Recorded import deferral.' );
	}
}
