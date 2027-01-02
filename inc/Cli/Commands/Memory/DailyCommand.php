<?php
/**
 * WP-CLI Memory Daily Command
 *
 * Daily memory operations (YYYY/MM/DD.md), registered natively as
 * `wp datamachine memory daily <list|read|write|append|delete|search>`.
 *
 * @package DataMachine\Cli\Commands\Memory
 */

namespace DataMachine\Cli\Commands\Memory;

use WP_CLI;
use DataMachine\Cli\AgentResolver;
use DataMachine\Cli\BaseCommand;
use DataMachine\Cli\UserResolver;
use DataMachine\Core\FilesRepository\DailyMemory;

defined( 'ABSPATH' ) || exit;

/**
 * Daily memory operations.
 */
class DailyCommand extends BaseCommand {

	/**
	 * List all daily memory files.
	 *
	 * ## OPTIONS
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory daily list
	 *     wp datamachine memory daily list --agent=studio --format=json
	 *
	 * @subcommand list
	 */
	public function list_( array $args, array $assoc_args ): void {
		$months = $this->storage( $assoc_args )->list_all()['months'];

		if ( empty( $months ) ) {
			WP_CLI::log( 'No daily memory files found.' );
			return;
		}

		$items = array();
		foreach ( $months as $month_key => $days ) {
			foreach ( $days as $day ) {
				list( $year, $month ) = explode( '/', $month_key );
				$items[]              = array(
					'date'  => "{$year}-{$month}-{$day}",
					'month' => $month_key,
				);
			}
		}

		// Sort descending by date.
		usort( $items, static fn( $a, $b ) => strcmp( $b['date'], $a['date'] ) );

		$this->format_items( $items, array( 'date', 'month' ), $assoc_args );
		WP_CLI::log( sprintf( 'Total: %d daily memory file(s).', count( $items ) ) );
	}

	/**
	 * Read a daily memory file.
	 *
	 * ## OPTIONS
	 *
	 * [<date>]
	 * : Date in YYYY-MM-DD format. Defaults to today.
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory daily read
	 *     wp datamachine memory daily read 2026-02-24
	 *
	 * @subcommand read
	 */
	public function read( array $args, array $assoc_args ): void {
		$daily  = $this->storage( $assoc_args );
		$parts  = $this->parseDate( $args[0] ?? gmdate( 'Y-m-d' ) );
		$result = $daily->read( $parts['year'], $parts['month'], $parts['day'] );

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] ?? 'Daily memory file could not be read.' );
		}

		WP_CLI::log( $result['content'] ?? '' );
	}

	/**
	 * Write (replace) a daily memory file.
	 *
	 * ## OPTIONS
	 *
	 * [<date>]
	 * : Date in YYYY-MM-DD format. Defaults to today when only content is given.
	 *
	 * [<content>]
	 * : Content to write. Required.
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory daily write "## Session notes"
	 *     wp datamachine memory daily write 2026-02-24 "## Session notes"
	 *
	 * @subcommand write
	 */
	public function write( array $args, array $assoc_args ): void {
		$this->writeDaily( 'write', $args, $assoc_args );
	}

	/**
	 * Append to a daily memory file.
	 *
	 * ## OPTIONS
	 *
	 * [<date>]
	 * : Date in YYYY-MM-DD format. Defaults to today when only content is given.
	 *
	 * [<content>]
	 * : Content to append. Required.
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory daily append "- Additional discovery"
	 *     wp datamachine memory daily append 2026-02-24 "- Additional discovery"
	 *
	 * @subcommand append
	 */
	public function append( array $args, array $assoc_args ): void {
		$this->writeDaily( 'append', $args, $assoc_args );
	}

	/**
	 * Delete a daily memory file.
	 *
	 * ## OPTIONS
	 *
	 * [<date>]
	 * : Date in YYYY-MM-DD format. Required.
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory daily delete 2026-02-24
	 *
	 * @subcommand delete
	 */
	public function delete( array $args, array $assoc_args ): void {
		$daily = $this->storage( $assoc_args );
		$date  = $args[0] ?? null;
		if ( ! $date ) {
			WP_CLI::error( 'Date is required for delete. Usage: wp datamachine memory daily delete 2026-02-24' );
		}

		$parts = $this->parseDate( $date );
		$this->report( $daily->delete( $parts['year'], $parts['month'], $parts['day'] ) );
	}

	/**
	 * Search daily memory files.
	 *
	 * ## OPTIONS
	 *
	 * [<query>]
	 * : Search term (case-insensitive). Required.
	 *
	 * [--from=<date>]
	 * : Start date (YYYY-MM-DD, inclusive).
	 *
	 * [--to=<date>]
	 * : End date (YYYY-MM-DD, inclusive).
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory daily search "project"
	 *     wp datamachine memory daily search "deploy" --from=2026-02-01 --to=2026-02-28
	 *
	 * @subcommand search
	 */
	public function search( array $args, array $assoc_args ): void {
		$daily = $this->storage( $assoc_args );
		$query = $args[0] ?? null;
		if ( ! $query ) {
			WP_CLI::error( 'Search query is required. Usage: wp datamachine memory daily search "query" [--from=...] [--to=...]' );
		}

		$result = $daily->search( $query, $assoc_args['from'] ?? null, $assoc_args['to'] ?? null );

		if ( empty( $result['matches'] ) ) {
			WP_CLI::log( sprintf( 'No matches for "%s" in daily memory.', $query ) );
			return;
		}

		foreach ( $result['matches'] as $match ) {
			WP_CLI::log( sprintf( '--- [%s] line %d ---', $match['date'], $match['line'] ) );
			WP_CLI::log( $match['context'] );
			WP_CLI::log( '' );
		}

		WP_CLI::success( sprintf( '%d match(es) found.', $result['match_count'] ) );
	}

	/**
	 * Shared write/append implementation: `[date] <content>`, date defaults to today.
	 *
	 * @param string $mode       'write' or 'append'.
	 * @param array  $args       Positional arguments.
	 * @param array  $assoc_args Associative arguments.
	 */
	private function writeDaily( string $mode, array $args, array $assoc_args ): void {
		$daily = $this->storage( $assoc_args );
		if ( count( $args ) < 1 ) {
			WP_CLI::error( "Content is required. Usage: wp datamachine memory daily {$mode} [date] <content>" );
		}

		$date    = count( $args ) >= 2 ? $args[0] : gmdate( 'Y-m-d' );
		$content = count( $args ) >= 2 ? $args[1] : $args[0];
		$parts   = $this->parseDate( $date );

		$this->report(
			'append' === $mode
				? $daily->append( $parts['year'], $parts['month'], $parts['day'], $content )
				: $daily->write( $parts['year'], $parts['month'], $parts['day'], $content )
		);
	}

	/** Resolve the DailyMemory store for the --agent flag or current user. */
	private function storage( array $assoc_args ): DailyMemory {
		$agent_id = AgentResolver::resolve( $assoc_args );
		$user_id  = ( null === $agent_id ) ? UserResolver::resolve( $assoc_args ) : 0;
		return new DailyMemory( $user_id, $agent_id ?? 0 );
	}

	/** Parse a YYYY-MM-DD date or exit with an error. */
	private function parseDate( string $date ): array {
		$parts = DailyMemory::parse_date( $date );
		if ( ! $parts ) {
			WP_CLI::error( sprintf( 'Invalid date format: %s. Use YYYY-MM-DD.', $date ) );
		}
		return $parts;
	}

	/** Print a DailyMemory mutation result. */
	private function report( array $result ): void {
		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] );
		}
		WP_CLI::success( $result['message'] );
	}
}
