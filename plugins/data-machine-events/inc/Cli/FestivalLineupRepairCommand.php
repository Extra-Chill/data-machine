<?php
/**
 * WP-CLI command to remove artists added by a false festival match (#4536).
 *
 * @package DataMachineEvents\Cli
 */

namespace DataMachineEvents\Cli;

use DataMachineEvents\Core\FestivalLineupRepair;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes wrongly merged artists from events, and can put them back.
 */
class FestivalLineupRepairCommand {

	/**
	 * Remove artists that a false festival match added to events.
	 *
	 * Dry run by default. An artist is removed only when the event does not
	 * name it (title, content, performer field, or stored source lineup) and a
	 * different published event at another venue on the same date does. An event
	 * that also names this event's headliner may be the same show, so it does
	 * not count. Every other artist is kept:
	 *
	 * - keep: the event names the artist.
	 * - unclear: not named here, but no other event claims the artist, only
	 *   the same show does (same_show), the job that created the event could
	 *   not be found but may still exist (source_unknown), or removing it would
	 *   leave the event without artists.
	 * - skip: the whole event is left alone (human-owned, a festival, or its
	 *   terms could not be checked).
	 *
	 * Only artist terms change. --apply stores the previous ordered list on
	 * each event, and --restore puts it back.
	 *
	 * ## OPTIONS
	 *
	 * --events=<ids>
	 * : Comma-separated event IDs to check.
	 *
	 * [--shared-strays]
	 * : Also remove artists with no show of their own that date, when at least
	 * three unrelated events of the same source flow list them without naming
	 * them. Reported with the reason "shared_stray". Not for club nights.
	 *
	 * [--apply]
	 * : Remove the artists marked "remove".
	 *
	 * [--restore]
	 * : Put back the artists from before the latest --apply. Events whose
	 * artists changed since then are left alone.
	 *
	 * [--force]
	 * : With --restore, also restore events whose artists changed since.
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
	 *     wp data-machine-events repair-festival-lineups --events=796636,796642
	 *     wp data-machine-events repair-festival-lineups --events=796636,796642 --apply
	 *     wp data-machine-events repair-festival-lineups --events=508881 --shared-strays
	 *     wp data-machine-events repair-festival-lineups --events=796636 --restore
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		unset( $args );
		$apply     = ! empty( $assoc_args['apply'] );
		$restore   = ! empty( $assoc_args['restore'] );
		$strays    = ! empty( $assoc_args['shared-strays'] );
		$format    = (string) ( $assoc_args['format'] ?? 'table' );
		$event_ids = array_values( array_filter( wp_parse_id_list( $assoc_args['events'] ?? '' ) ) );
		if ( ! $event_ids ) {
			\WP_CLI::error( '--events needs event IDs.' );
		}
		if ( $apply && $restore ) {
			\WP_CLI::error( 'Use either --apply or --restore.' );
		}

		$repair = new FestivalLineupRepair();
		if ( $restore ) {
			$this->restore( $repair, $event_ids, ! empty( $assoc_args['force'] ), $format );
			return;
		}

		$result = $apply ? $repair->apply( $event_ids, $strays ) : array(
			'rows'    => $repair->find( $event_ids, $strays ),
			'removed' => 0,
			'failed'  => array(),
		);
		\WP_CLI\Utils\format_items( $format, $result['rows'], array( 'event_id', 'title', 'artist_id', 'artist', 'action', 'reason', 'evidence_event' ) );
		if ( $result['failed'] ) {
			\WP_CLI::error( sprintf( 'Removed %d artist(s); failed for event(s): %s', $result['removed'], implode( ', ', $result['failed'] ) ) );
		}
		if ( 'table' !== $format ) {
			return; // Keep machine-readable output clean.
		}
		$counts  = array_count_values( array_column( $result['rows'], 'action' ) );
		$unclear = $counts[ FestivalLineupRepair::ACTION_UNCLEAR ] ?? 0;
		\WP_CLI::success(
			$apply
				? sprintf( 'Removed %d artist(s); %d unclear and kept.', $result['removed'], $unclear )
				: sprintf( 'Dry run: %d removable, %d unclear. Pass --apply to remove.', $counts[ FestivalLineupRepair::ACTION_REMOVE ] ?? 0, $unclear )
		);
	}

	/**
	 * Restore events and report the outcome of each.
	 *
	 * @param FestivalLineupRepair $repair    Repair.
	 * @param int[]                $event_ids Event post IDs.
	 * @param bool                 $force     Whether to overwrite later changes.
	 * @param string               $format    Output format.
	 */
	private function restore( FestivalLineupRepair $repair, array $event_ids, bool $force, string $format ): void {
		$results = $repair->restore( $event_ids, $force );
		$rows    = array();
		foreach ( $results as $event_id => $result ) {
			$rows[] = array(
				'event_id' => $event_id,
				'result'   => $result,
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'event_id', 'result' ) );
		$failed = array_keys( $results, 'failed', true );
		if ( $failed ) {
			\WP_CLI::error( 'Restore failed for event(s): ' . implode( ', ', $failed ) );
		}
		if ( 'table' === $format ) {
			\WP_CLI::success( sprintf( 'Restored %d of %d event(s).', count( array_keys( $results, 'restored', true ) ), count( $results ) ) );
		}
	}
}
