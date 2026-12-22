<?php
/**
 * WP-CLI command to review and remove derived festival terms (#4527).
 *
 * @package DataMachineEvents\Cli
 */

namespace DataMachineEvents\Cli;

use DataMachineEvents\Core\FestivalTermRepair;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists events tagged with a festival taken from an ordinary word.
 */
class FestivalTermRepairCommand {

	/**
	 * List events whose festival term was derived from an ordinary word.
	 *
	 * Dry run by default. Checks single-word festival terms and reports why
	 * each event is listed:
	 *
	 * - venue_prefix: the venue is named "<festival> at <place>".
	 * - split_venue: the event is at "<place>" and a venue named
	 *   "<festival> at <place>" exists.
	 * - venue_word / title_word: the word appears in the venue name or title.
	 *
	 * --apply removes the festival term from venue_prefix rows only. Other
	 * rows, acronym festivals, and human-owned events are listed for review.
	 * Artists are listed so wrongly merged lineups can be corrected by hand;
	 * they are never changed.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Remove the festival term from removable rows.
	 *
	 * [--restore]
	 * : Put back the festival terms removed from the events in --events. The
	 * daily lineup check does not remove a restored term again.
	 *
	 * [--festival=<term-id>]
	 * : Only check this festival term.
	 *
	 * [--events=<ids>]
	 * : Comma-separated event IDs to check.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp data-machine-events repair-festival-terms
	 *     wp data-machine-events repair-festival-terms --festival=123 --format=csv
	 *     wp data-machine-events repair-festival-terms --festival=123 --apply
	 *     wp data-machine-events repair-festival-terms --events=456 --restore
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		unset( $args );
		$apply       = ! empty( $assoc_args['apply'] );
		$format      = (string) ( $assoc_args['format'] ?? 'table' );
		$festival_id = absint( $assoc_args['festival'] ?? 0 );
		$event_ids   = wp_parse_id_list( $assoc_args['events'] ?? '' );
		$event_ids   = array_values( array_filter( $event_ids ) );

		// A mistyped filter must not widen --apply to every event.
		if ( ( isset( $assoc_args['festival'] ) && ! $festival_id ) || ( isset( $assoc_args['events'] ) && ! $event_ids ) ) {
			\WP_CLI::error( '--festival needs a term ID and --events needs event IDs.' );
		}

		if ( ! empty( $assoc_args['restore'] ) ) {
			if ( $apply || ! $event_ids ) {
				\WP_CLI::error( '--restore needs --events and cannot be used with --apply.' );
			}
			$results = FestivalTermRepair::restore( $event_ids );
			$display = array();
			foreach ( $results as $event_id => $result ) {
				$display[] = array(
					'event_id' => $event_id,
					'result'   => $result,
				);
			}
			\WP_CLI\Utils\format_items( $format, $display, array( 'event_id', 'result' ) );
			if ( in_array( 'failed', $results, true ) ) {
				\WP_CLI::error( 'Restore failed for event(s): ' . implode( ', ', array_keys( $results, 'failed', true ) ) );
			}
			return;
		}

		$rows      = FestivalTermRepair::find( $festival_id, $event_ids );
		$removable = count( array_filter( array_column( $rows, 'removable' ) ) );
		$display   = array_map(
			static function ( array $row ): array {
				$row['action'] = $row['removable'] ? 'remove' : 'review';
				return $row;
			},
			$rows
		);
		\WP_CLI\Utils\format_items( $format, $display, array( 'event_id', 'date', 'title', 'festival_id', 'festival', 'venue', 'reason', 'action', 'artists' ) );

		$result = $apply ? FestivalTermRepair::apply( $rows ) : array(
			'removed' => 0,
			'failed'  => array(),
		);
		if ( $result['failed'] ) {
			\WP_CLI::error( sprintf( 'Removed %d festival term(s); failed for event(s): %s', $result['removed'], implode( ', ', $result['failed'] ) ) );
		}
		if ( 'table' !== $format ) {
			return; // Keep machine-readable output clean.
		}
		\WP_CLI::success(
			$apply
				? sprintf( 'Removed %d festival term(s); %d event(s) left for review.', $result['removed'], count( $rows ) - $removable )
				: sprintf( 'Dry run: %d removable, %d for review. Pass --apply to remove.', $removable, count( $rows ) - $removable )
		);
	}
}
