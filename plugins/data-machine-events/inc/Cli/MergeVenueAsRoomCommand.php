<?php
/**
 * Venue merge CLI transport.
 *
 * @package DataMachineEvents\Cli
 */

namespace DataMachineEvents\Cli;

defined( 'ABSPATH' ) || exit;

/** CLI adapter for the merge-venue-as-room ability. */
class MergeVenueAsRoomCommand {
	/**
	 * Preview or apply a duplicate venue merge.
	 *
	 * ## OPTIONS
	 *
	 * <source-term-id>
	 * : Venue term to remove.
	 *
	 * <target-term-id>
	 * : Canonical venue term to keep.
	 *
	 * [--room=<name>]
	 * : Room to assign to moved events that don't already have one.
	 *
	 * [--apply]
	 * : Write changes. Without this flag the command only previews the merge.
	 *
	 * @param array $args Source and target venue term IDs.
	 * @param array $assoc_args Optional room and apply flag.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$ability = wp_get_ability( 'data-machine-events/merge-venue-as-room' );
		if ( ! $ability ) {
			\WP_CLI::error( 'Venue merge ability unavailable.' );
		}
		$result = $ability->execute(
			array(
				'source_term_id' => (int) $args[0],
				'target_term_id' => (int) $args[1],
				'room'           => $assoc_args['room'] ?? '',
				'dry_run'        => true !== ( $assoc_args['apply'] ?? false ),
			)
		);
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::line( (string) wp_json_encode( $result ) );
	}
}
