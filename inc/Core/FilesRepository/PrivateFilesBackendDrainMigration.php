<?php
/**
 * Drain database-backed private files into a directory backend.
 *
 * The database backend stays a valid home for small, low-churn private
 * files. Once a private directory is in force (`DATAMACHINE_PRIVATE_FILES_DIR`
 * or a detected directory outside the web root), rows that reached the
 * `datamachine_private_files` table earlier would be stranded: nothing reads
 * them any more. This migration (`files.private-backend-drain`) moves the
 * current site's rows to the active private root in bounded batches. On the
 * main site that includes the network-global `users/` and `network/` rows,
 * which the database backend keys under the main site.
 *
 * Each file is written to a temporary name, verified (size plus hash),
 * renamed into place, and only then is its row deleted. Moves are
 * idempotent: identical content already at the destination just deletes the
 * row, and genuinely different content is preserved once beside it with a
 * `.pre-private-migration` suffix (or a content-hash suffix when that name
 * is taken). Directory rows are deleted once no file rows remain.
 *
 * Runs only through MigrationRunner (WP-CLI or the Action Scheduler driver,
 * under the shared lease). `files.private-conflict-dedupe` is registered
 * before it, so redundant conflict copies are deleted instead of copied out.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

use DataMachine\Core\Database\BaseRepository;
use DataMachine\Core\Database\Migrations\Migration;

defined( 'ABSPATH' ) || exit;

class PrivateFilesBackendDrainMigration extends Migration {

	/** Migration id. */
	public const ID = 'files.private-backend-drain';

	/** Bump to re-check the migration after changing what it drains. */
	public const VERSION = 1;

	/** Per-site option holding the id cursor and counters. */
	public const STATE_OPTION = 'datamachine_private_files_drain_state';

	/** Wall-clock seconds one batch may spend (well inside the runner lease). */
	public const TIME_BUDGET = 20.0;

	/** Suffix of the temporary copy written before an atomic rename into place. */
	private const TEMP_SUFFIX = '.dm-migrating';

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Move database-backed private files into the configured private directory.';
	}

	/**
	 * Completion marker: migration version plus the active backend, so a
	 * switch to a directory backend re-checks the table.
	 */
	public function marker(): string {
		return self::VERSION . ':' . PrivateFilesBackend::fingerprint();
	}

	/**
	 * Whether no row is left to drain for this site.
	 *
	 * Always true while the database backend is active: its rows are live data.
	 */
	public function isComplete(): bool {
		if ( PrivateFilesBackend::uses_database() || ! $this->table_exists() ) {
			return true;
		}

		return 0 === $this->count_rows( null );
	}

	/**
	 * Remaining rows and bytes for this site.
	 *
	 * @return array<string,mixed>
	 */
	public function inspect(): array {
		$state   = $this->state();
		$backend = PrivateFilesBackend::resolve()['type'];
		if ( PrivateFilesBackend::uses_database() || ! $this->table_exists() ) {
			return array(
				'status'          => 'complete',
				'remaining'       => 0,
				'remaining_bytes' => 0,
				'backend'         => $backend,
				'cursor'          => $state['cursor'],
			);
		}

		$sizing = self::remaining( (int) get_current_blog_id() );

		return array(
			'status'          => 0 === $sizing['files'] && 0 === $this->count_rows( null ) ? 'complete' : 'migration_required',
			'remaining'       => $sizing['files'],
			'remaining_bytes' => $sizing['bytes'],
			'backend'         => $backend,
			'cursor'          => $state['cursor'],
		);
	}

	/**
	 * Move at most $limit file rows after the cursor into the directory root.
	 *
	 * @param int $limit Maximum rows this invocation may touch.
	 * @return array<string,mixed>
	 */
	public function apply( int $limit ): array {
		$stats = array(
			'moved'     => 0,
			'deduped'   => 0,
			'conflicts' => 0,
			'removed'   => 0,
			'failed'    => 0,
		);

		if ( PrivateFilesBackend::uses_database() || ! $this->table_exists() ) {
			delete_option( self::STATE_OPTION );
			return $this->result( $stats, true, 0, 0 );
		}

		$state    = $this->state();
		$limit    = max( 1, $limit );
		$blog_id  = (int) get_current_blog_id();
		$root     = rtrim( ( new DirectoryManager() )->get_private_base_directory(), '/' );
		$deadline = microtime( true ) + self::TIME_BUDGET;
		$rows     = $this->file_rows( $blog_id, $state['cursor'], $limit );
		$scanned  = 0;
		$stopped  = false;

		foreach ( $rows as $row ) {
			if ( $scanned > 0 && microtime( true ) >= $deadline ) {
				$stopped = true;
				break;
			}
			++$scanned;
			$state['cursor'] = max( $state['cursor'], (int) $row['id'] );
			$this->drain_row( $blog_id, (string) $row['path'], $root, $stats );
		}

		if ( ! $stopped && count( $rows ) < $limit ) {
			// Pass finished. Failed rows stay and the next pass retries them.
			$state['cursor'] = 0;
			++$state['passes'];
			if ( 0 === $this->count_rows( PrivateFilesTable::TYPE_FILE ) ) {
				$stats['removed'] += $this->delete_directory_rows( $blog_id, $limit );
			}
		}

		foreach ( $stats as $field => $count ) {
			$state['totals'][ $field ] = (int) ( $state['totals'][ $field ] ?? 0 ) + $count;
		}

		$complete = 0 === $this->count_rows( null );
		if ( $complete ) {
			delete_option( self::STATE_OPTION );
		} else {
			update_option( self::STATE_OPTION, $state, false );
		}

		$progress = $stats['moved'] + $stats['deduped'] + $stats['conflicts'] + $stats['removed'];
		if ( $progress > 0 || $stats['failed'] > 0 ) {
			do_action(
				'datamachine_log',
				$stats['failed'] > 0 ? 'warning' : 'info',
				'Moved a batch of database-backed private files into the private directory.',
				array_merge( $stats, array( 'complete' => $complete ) )
			);
		}

		return $this->result( $stats, $complete, $scanned, $state['cursor'] );
	}

	/**
	 * Remaining file rows and bytes for a site, or every site.
	 *
	 * @param int|null $blog_id Site ID, or null for the whole table.
	 * @param string[] $layers  Top-level layers to count; empty counts every path.
	 * @return array{files:int,bytes:int}
	 */
	public static function remaining( ?int $blog_id, array $layers = array() ): array {
		global $wpdb;

		if ( ! BaseRepository::database_table_exists( PrivateFilesTable::table_name() ) ) {
			return array(
				'files' => 0,
				'bytes' => 0,
			);
		}

		$where = 'type = %s';
		$args  = array( PrivateFilesTable::table_name(), PrivateFilesTable::TYPE_FILE );
		if ( null !== $blog_id ) {
			$where .= ' AND blog_id = %d';
			$args[] = $blog_id;
		}
		if ( array() !== $layers ) {
			$where .= ' AND (' . implode( ' OR ', array_fill( 0, count( $layers ), 'path LIKE %s' ) ) . ')';
			foreach ( $layers as $layer ) {
				$args[] = $wpdb->esc_like( $layer . '/' ) . '%';
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds placeholders only.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS files, COALESCE(SUM(size), 0) AS bytes FROM %i WHERE {$where}", ...$args ), ARRAY_A );

		return array(
			'files' => (int) ( $row['files'] ?? 0 ),
			'bytes' => (int) ( $row['bytes'] ?? 0 ),
		);
	}

	/**
	 * Move one row to the directory root, idempotently.
	 *
	 * @param int               $blog_id Site ID.
	 * @param string            $path    Relative path of the row.
	 * @param string            $root    Directory private root.
	 * @param array<string,int> $stats   Counters, updated in place.
	 */
	private function drain_row( int $blog_id, string $path, string $root, array &$stats ): void {
		$row = PrivateFilesTable::get( $blog_id, $path, true );
		if ( null === $row || PrivateFilesTable::TYPE_FILE !== $row['type'] ) {
			// Another invocation already drained it.
			return;
		}

		$content = (string) $row['content'];
		$to      = $root . '/' . ltrim( $path, '/' );

		$conflict = false;
		if ( file_exists( $to ) || is_link( $to ) ) {
			if ( is_file( $to ) && self::file_matches( $to, $content ) ) {
				$this->delete_row( $blog_id, $path, $to, 'deduped', $stats );
				return;
			}

			$to = $this->conflict_target( $to, $content );
			if ( '' === $to ) {
				// The same content is already preserved beside the destination.
				$this->delete_row( $blog_id, $path, $root . '/' . $path, 'deduped', $stats );
				return;
			}
			$conflict = true;
		}

		if ( ! is_dir( dirname( $to ) ) && ! wp_mkdir_p( dirname( $to ) ) ) {
			++$stats['failed'];
			$this->log_failure( $path, $to );
			return;
		}

		// Write a temporary copy, verify it, then rename it into place. A crash
		// never leaves a partial file at the destination.
		$temp = $to . self::TEMP_SUFFIX;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is counted and retried.
		$written = @file_put_contents( $temp, $content );
		clearstatcache();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- Same-directory rename of the verified copy.
		if ( strlen( $content ) !== $written || ! self::file_matches( $temp, $content ) || ! @rename( $temp, $to ) ) {
			clearstatcache();
			if ( file_exists( $temp ) ) {
				wp_delete_file( $temp );
				clearstatcache();
			}
			++$stats['failed'];
			$this->log_failure( $path, $to );
			return;
		}

		clearstatcache();
		if ( ! self::file_matches( $to, $content ) ) {
			++$stats['failed'];
			$this->log_failure( $path, $to );
			return;
		}

		// The temp copy took this process's umask (usually 0644). Keep the file
		// writable by the CLI agent user in the shared group, like every other
		// private-files writer.
		FilesystemHelper::make_group_writable( $to );

		$this->delete_row( $blog_id, $path, $to, $conflict ? 'conflicts' : 'moved', $stats );
	}

	/**
	 * Delete a row whose content is safe on disk.
	 *
	 * @param int               $blog_id Site ID.
	 * @param string            $path    Relative path of the row.
	 * @param string            $to      Destination (for the failure log).
	 * @param string            $counter Counter to bump on success.
	 * @param array<string,int> $stats   Counters, updated in place.
	 */
	private function delete_row( int $blog_id, string $path, string $to, string $counter, array &$stats ): void {
		if ( ! PrivateFilesTable::delete( $blog_id, $path ) ) {
			++$stats['failed'];
			$this->log_failure( $path, $to );
			return;
		}

		++$stats[ $counter ];
	}

	/**
	 * Free sibling path for different content at an occupied destination.
	 *
	 * Constant time: the plain suffix first, then a content-addressed suffix.
	 *
	 * @param string $to      Occupied destination.
	 * @param string $content Row content.
	 * @return string Path to write, or '' when an identical copy already exists.
	 */
	private function conflict_target( string $to, string $content ): string {
		$candidate = $to . PrivateFilesMigration::CONFLICT_SUFFIX;
		if ( ! file_exists( $candidate ) && ! is_link( $candidate ) ) {
			return $candidate;
		}
		if ( is_file( $candidate ) && self::file_matches( $candidate, $content ) ) {
			return '';
		}

		$candidate = $to . PrivateFilesMigration::CONFLICT_SUFFIX . '-' . substr( hash( 'sha256', $content ), 0, 12 );
		if ( ! file_exists( $candidate ) && ! is_link( $candidate ) ) {
			return $candidate;
		}

		return '';
	}

	/**
	 * Whether a file holds exactly the given bytes (size, then hash).
	 *
	 * @param string $file    File path.
	 * @param string $content Expected bytes.
	 */
	private static function file_matches( string $file, string $content ): bool {
		clearstatcache( true, $file );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable files compare as different.
		$size = @filesize( $file );
		if ( false === $size || strlen( $content ) !== $size ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Same as above.
		$hash = @hash_file( 'sha256', $file );

		return false !== $hash && hash( 'sha256', $content ) === $hash;
	}

	/**
	 * File rows after the cursor, in id order.
	 *
	 * @param int $blog_id Site ID.
	 * @param int $cursor  Last processed id.
	 * @param int $limit   Maximum rows.
	 * @return list<array{id:string,path:string}>
	 */
	private function file_rows( int $blog_id, int $cursor, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, path FROM %i WHERE blog_id = %d AND type = %s AND id > %d ORDER BY id ASC LIMIT %d',
				PrivateFilesTable::table_name(),
				$blog_id,
				PrivateFilesTable::TYPE_FILE,
				$cursor,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Delete up to $limit directory rows once every file row is gone.
	 *
	 * @param int $blog_id Site ID.
	 * @param int $limit   Maximum rows.
	 * @return int Rows deleted.
	 */
	private function delete_directory_rows( int $blog_id, int $limit ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE blog_id = %d AND type = %s ORDER BY id ASC LIMIT %d',
				PrivateFilesTable::table_name(),
				$blog_id,
				PrivateFilesTable::TYPE_DIR,
				$limit
			)
		);
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );
		if ( array() === $ids ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders holds %d placeholders only.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE blog_id = %d AND id IN ({$placeholders})", PrivateFilesTable::table_name(), $blog_id, ...$ids ) );
		clearstatcache();

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Rows for the current site.
	 *
	 * @param string|null $type Row type, or null for every row.
	 */
	private function count_rows( ?string $type ): int {
		global $wpdb;

		if ( null === $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE blog_id = %d', PrivateFilesTable::table_name(), (int) get_current_blog_id() ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE blog_id = %d AND type = %s', PrivateFilesTable::table_name(), (int) get_current_blog_id(), $type ) );
	}

	private function table_exists(): bool {
		return BaseRepository::database_table_exists( PrivateFilesTable::table_name() );
	}

	/**
	 * Batch result.
	 *
	 * @param array<string,int> $stats    Counters.
	 * @param bool              $complete Whether nothing remains.
	 * @param int               $scanned  Rows inspected.
	 * @param int               $cursor   Cursor after the batch.
	 * @return array<string,mixed>
	 */
	private function result( array $stats, bool $complete, int $scanned, int $cursor ): array {
		return array_merge(
			$stats,
			array(
				'success'  => true,
				'complete' => $complete,
				'status'   => $complete ? 'complete' : 'in_progress',
				'scanned'  => $scanned,
				'progress' => $stats['moved'] + $stats['deduped'] + $stats['conflicts'] + $stats['removed'],
				'migrated' => $stats['moved'] + $stats['deduped'] + $stats['conflicts'],
				'cursor'   => $cursor,
			)
		);
	}

	/**
	 * Log a failed move. The next pass retries it.
	 *
	 * @param string $path Relative path of the row.
	 * @param string $to   Destination path.
	 */
	private function log_failure( string $path, string $to ): void {
		do_action(
			'datamachine_log',
			'error',
			'Failed to move a database-backed private file into the private directory; the migration retries it on its next pass.',
			array(
				'path' => $path,
				'to'   => $to,
			)
		);
	}

	/**
	 * @return array{cursor:int,passes:int,totals:array<string,int>}
	 */
	private function state(): array {
		$stored = get_option( self::STATE_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'cursor' => (int) ( $stored['cursor'] ?? 0 ),
			'passes' => (int) ( $stored['passes'] ?? 0 ),
			'totals' => is_array( $stored['totals'] ?? null ) ? array_map( 'intval', $stored['totals'] ) : array(),
		);
	}
}
