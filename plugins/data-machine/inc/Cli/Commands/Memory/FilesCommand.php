<?php
/**
 * WP-CLI Memory Files Command
 *
 * Lists and checks agent memory files (SOUL.md, USER.md, MEMORY.md, etc.),
 * registered natively as `wp datamachine memory files <list|check>`.
 * For reading and writing file content, use `wp datamachine memory read`
 * and `wp datamachine memory write`.
 *
 * @package DataMachine\Cli\Commands\Memory
 */

namespace DataMachine\Cli\Commands\Memory;

use WP_CLI;
use DataMachine\Cli\AgentResolver;
use DataMachine\Cli\BaseCommand;
use DataMachine\Cli\UserResolver;
use DataMachine\Core\FilesRepository\DirectoryManager;

defined( 'ABSPATH' ) || exit;

/**
 * Agent files operations.
 */
class FilesCommand extends BaseCommand {

	/**
	 * List all agent files with timestamps and sizes.
	 *
	 * ## OPTIONS
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID. When provided, operates on that agent's
	 *   files instead of the current user's agent.
	 *
	 * [--days=<days>]
	 * : Ignored by list; accepted for compatibility with `files check`.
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
	 *     wp datamachine memory files list
	 *     wp datamachine memory files list --agent=studio
	 *
	 * @subcommand list
	 */
	public function list_( array $args, array $assoc_args ): void {
		$items = array();
		$now   = time();

		foreach ( $this->agentFiles( $assoc_args ) as $file ) {
			$mtime   = (int) filemtime( $file );
			$items[] = array(
				'file'     => basename( $file ),
				'size'     => size_format( (int) filesize( $file ) ),
				'modified' => wp_date( 'Y-m-d H:i:s', $mtime ),
				'age'      => floor( ( $now - $mtime ) / 86400 ) . 'd',
			);
		}

		if ( $items ) {
			$this->format_items( $items, array( 'file', 'size', 'modified', 'age' ), $assoc_args );
		}
	}

	/**
	 * Check agent files for staleness.
	 *
	 * ## OPTIONS
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID. When provided, operates on that agent's
	 *   files instead of the current user's agent.
	 *
	 * [--days=<days>]
	 * : Staleness threshold in days.
	 * ---
	 * default: 7
	 * ---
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
	 *     # Check for stale files (not updated in 7 days)
	 *     wp datamachine memory files check
	 *
	 *     # Check with custom threshold for a specific agent
	 *     wp datamachine memory files check --days=14 --agent=studio
	 *
	 * @subcommand check
	 */
	public function check( array $args, array $assoc_args ): void {
		$files          = $this->agentFiles( $assoc_args );
		$threshold_days = (int) ( $assoc_args['days'] ?? 7 );

		if ( ! $files ) {
			return;
		}

		$items     = array();
		$now       = time();
		$threshold = $now - ( $threshold_days * 86400 );
		$stale     = 0;

		foreach ( $files as $file ) {
			$mtime    = (int) filemtime( $file );
			$is_stale = $mtime < $threshold;
			$stale   += $is_stale ? 1 : 0;
			$items[]  = array(
				'file'     => basename( $file ),
				'modified' => wp_date( 'Y-m-d H:i:s', $mtime ),
				'age'      => floor( ( $now - $mtime ) / 86400 ) . 'd',
				'status'   => $is_stale ? 'STALE' : 'OK',
			);
		}

		$this->format_items( $items, array( 'file', 'modified', 'age', 'status' ), $assoc_args );

		if ( $stale > 0 ) {
			WP_CLI::warning( sprintf( '%d file(s) not updated in %d+ days. Review for accuracy.', $stale, $threshold_days ) );
		} else {
			WP_CLI::success( sprintf( 'All %d file(s) updated within the last %d days.', count( $files ), $threshold_days ) );
		}
	}

	/**
	 * Resolve the agent identity directory and return its markdown files.
	 *
	 * Errors when the directory is missing; logs and returns an empty list
	 * when it holds no files.
	 *
	 * @param array $assoc_args Associative arguments.
	 * @return string[] Absolute file paths.
	 */
	private function agentFiles( array $assoc_args ): array {
		$agent_id          = AgentResolver::resolve( $assoc_args );
		$user_id           = ( null === $agent_id ) ? UserResolver::resolve( $assoc_args ) : 0;
		$directory_manager = new DirectoryManager();

		if ( null !== $agent_id && $agent_id > 0 ) {
			$slug      = $directory_manager->resolve_agent_slug( array( 'agent_id' => $agent_id ) );
			$agent_dir = $directory_manager->get_agent_identity_directory( $slug );
		} else {
			$agent_dir = $directory_manager->get_agent_identity_directory_for_user( $user_id );
		}

		if ( ! is_dir( $agent_dir ) ) {
			WP_CLI::error( 'Agent directory does not exist.' );
		}

		$files = glob( $agent_dir . '/*.md' );
		if ( empty( $files ) ) {
			WP_CLI::log( 'No agent files found.' );
			return array();
		}

		return $files;
	}
}
