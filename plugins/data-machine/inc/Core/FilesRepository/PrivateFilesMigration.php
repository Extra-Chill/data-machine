<?php
/**
 * Move private Data Machine files into the active private root.
 *
 * Older releases wrote agent memory, user profiles, network/shared context,
 * email attachments, the DataPacket store and job artifacts under
 * `wp-content/uploads/`, which the web server serves. 0.229.x moved them to
 * `uploads/datamachine-files/private-<key>/`, which is still served on hosts
 * that ignore .htaccess. This migration moves every one of those locations,
 * plus any private root the canary self-check found web-served, into the
 * private root (DirectoryManager::get_private_base_directory(), see
 * PrivateFilesBackend) and leaves nothing at the old paths. The private root
 * may be a directory outside the web root or the database.
 *
 * Registered on the migrations API as `files.private-root`, so it never runs
 * in a web request: MigrationRunner drives it from `wp datamachine migrate
 * run` or its Action Scheduler action, one bounded batch at a time, under a
 * lease. apply() walks the remaining source paths lazily in a stable order
 * and stores a durable cursor, so a batch resumes where the last one stopped.
 *
 * Moves are idempotent: when the destination already holds identical content
 * (size plus hash) the source is deleted. Only genuinely different content is
 * preserved beside the destination with a `.pre-private-migration` suffix, so
 * no data is lost and nothing stays public.
 *
 * isComplete() holds once every legacy source root is gone. MigrationRunner
 * records that against marker(), which includes the backend fingerprint, so
 * the migration is checked again whenever the backend changes.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

use DataMachine\Core\Database\Migrations\Migration;

defined( 'ABSPATH' ) || exit;

class PrivateFilesMigration extends Migration {

	/** Migration id. */
	public const ID = 'files.private-root';

	/** Bump to re-check the migration after adding layers. */
	public const VERSION = 3;

	/** Per-site option holding the durable cursor. */
	public const STATE_OPTION = 'datamachine_private_files_migration_state';

	/** Per-site option holding the last measured remaining file count and bytes. */
	public const SIZING_OPTION = 'datamachine_private_files_migration_sizing';

	/** Suffix for an old file whose destination already holds different content. */
	public const CONFLICT_SUFFIX = '.pre-private-migration';

	/** Site-scoped private layers under `uploads/datamachine-files/`. */
	public const SITE_LAYERS = array( 'agents', 'shared', 'data-packets', 'email-attachments' );

	/** Network-scoped private layers under the main site's `uploads/datamachine-files/`. */
	public const NETWORK_LAYERS = array( 'users', 'network' );

	/** Remaining files above which a database-backed migration warns. */
	public const LARGE_TREE_FILES = 10000;

	/** Remaining bytes above which a database-backed migration warns. */
	public const LARGE_TREE_BYTES = 104857600;

	/** Wall-clock seconds one batch may spend (well inside the runner lease). */
	public const TIME_BUDGET = 20.0;

	/** Protection files dropped (not moved) when draining an old private root. */
	private const PROTECTION_FILES = array( 'index.php', '.htaccess', PrivateRootOwnership::MARKER_FILE );

	/** Suffix of the temporary copy written before an atomic rename into place. */
	private const TEMP_SUFFIX = '.dm-migrating';

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Move private Data Machine files out of public uploads into the private root.';
	}

	/**
	 * Completion marker: migration version plus the active backend.
	 */
	public function marker(): string {
		return self::VERSION . ':' . PrivateFilesBackend::fingerprint();
	}

	/**
	 * Whether every legacy source root is gone.
	 */
	public function isComplete(): bool {
		foreach ( $this->sources() as $source ) {
			if ( ! $this->source_drained( $source ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Remaining work, measured from disk.
	 *
	 * @return array<string,mixed>
	 */
	public function inspect(): array {
		$sizing = self::measure();
		$state  = $this->state();

		return array(
			'status'          => 0 === $sizing['files'] && $this->isComplete() ? 'complete' : 'migration_required',
			'remaining'       => $sizing['files'],
			'remaining_bytes' => $sizing['bytes'],
			'backend'         => PrivateFilesBackend::resolve()['type'],
			'cursor'          => $this->describe_cursor( $state ),
		);
	}

	/**
	 * Move at most $limit entries, resuming from the durable cursor.
	 *
	 * @param int $limit Maximum entries this invocation may touch.
	 * @return array<string,mixed>
	 */
	public function apply( int $limit ): array {
		$state    = $this->state();
		$stats    = array(
			'moved'     => 0,
			'deduped'   => 0,
			'conflicts' => 0,
			'removed'   => 0,
			'failed'    => 0,
		);
		$budget   = max( 1, $limit );
		$deadline = microtime( true ) + $this->time_budget();
		$before   = self::position_snapshot( $state );

		if ( array() === $state['cursors'] && array() === $state['done'] ) {
			$this->warn_when_large( self::measure() );
		}

		$stopped = false;
		foreach ( $this->sources() as $source ) {
			$key = $source['from'];
			if ( ! empty( $state['done'][ $key ] ) ) {
				continue;
			}
			if ( ! file_exists( $key ) && ! is_link( $key ) ) {
				$state['done'][ $key ] = true;
				continue;
			}
			if ( $budget <= 0 || microtime( true ) >= $deadline ) {
				$stopped = true;
				break;
			}

			if ( ! is_dir( $key ) || is_link( $key ) ) {
				$this->move_file( $key, $source['to'], $stats );
				--$budget;
				$state['done'][ $key ] = true;
				continue;
			}

			$cursor = (string) ( $state['cursors'][ $key ] ?? '' );
			if ( '' === $cursor && ! $source['drain'] && $this->rename_directory( $key, $source['to'] ) ) {
				++$stats['moved'];
				--$budget;
				$state['done'][ $key ] = true;
				continue;
			}

			$target = $this->directory_target( $source['to'] );
			if ( null === $target ) {
				++$stats['failed'];
				$this->log_failure( $key, $source['to'] );
				$state['done'][ $key ] = true;
				continue;
			}

			$finished                 = $this->walk( $source, '', $target, $cursor, $budget, $deadline, $stats );
			$state['cursors'][ $key ] = $cursor;
			if ( ! $finished ) {
				$stopped = true;
				break;
			}

			$this->finish_source( $source, $stats );
			$state['done'][ $key ] = true;
		}

		if ( ! $stopped ) {
			// Pass finished. Anything left failed to move; the next batch starts a fresh pass.
			$state['cursors'] = array();
			$state['done']    = array();
			++$state['passes'];
		}

		foreach ( $stats as $field => $count ) {
			$state['totals'][ $field ] = (int) ( $state['totals'][ $field ] ?? 0 ) + $count;
		}

		$complete = ! $stopped && $this->isComplete();
		if ( $complete ) {
			delete_option( self::STATE_OPTION );
			update_option(
				self::SIZING_OPTION,
				array(
					'files'       => 0,
					'bytes'       => 0,
					'measured_at' => time(),
				),
				false
			);
		} else {
			update_option( self::STATE_OPTION, $state, false );
		}

		$changed  = $stats['moved'] + $stats['deduped'] + $stats['conflicts'] + $stats['removed'];
		$advanced = self::position_snapshot( $state ) !== $before;
		// A batch that only did bookkeeping (a source marked done, the cursor
		// moved, a pass finished) still advanced: report it so the runner does
		// not back off. Only a batch whose persisted state is unchanged reports 0.
		$progress = $changed > 0 ? $changed : (int) $advanced;
		if ( $changed > 0 || $stats['failed'] > 0 ) {
			do_action(
				'datamachine_log',
				$stats['failed'] > 0 ? 'warning' : 'info',
				'Moved a batch of private Data Machine files out of public uploads.',
				array_merge( $stats, array( 'complete' => $complete ) )
			);
		}

		return array_merge(
			$stats,
			array(
				'success'  => true,
				'complete' => $complete,
				'progress' => $progress,
				'status'   => $complete ? 'complete' : 'in_progress',
				'cursor'   => $this->describe_cursor( $state ),
				'migrated' => $stats['moved'] + $stats['deduped'] + $stats['conflicts'],
			)
		);
	}

	/**
	 * Wall-clock seconds one batch may spend.
	 */
	protected function time_budget(): float {
		return self::TIME_BUDGET;
	}

	/**
	 * The part of the durable state that records where the walk stands.
	 *
	 * Empty cursors carry no position, so they are dropped; keys are sorted so
	 * snapshots compare strictly.
	 *
	 * @param array{cursors:array<string,string>,done:array<string,bool>} $state State.
	 * @return array{cursors:array<string,string>,done:array<string,bool>}
	 */
	private static function position_snapshot( array $state ): array {
		$cursors = array_filter( $state['cursors'], static fn( string $cursor ): bool => '' !== $cursor );
		$done    = array_filter( $state['done'], static fn( bool $finished ): bool => $finished );
		ksort( $cursors, SORT_STRING );
		ksort( $done, SORT_STRING );

		return array(
			'cursors' => $cursors,
			'done'    => $done,
		);
	}

	/**
	 * Last measured remaining files and bytes, without touching the disk.
	 *
	 * @return array{files:int,bytes:int,measured_at:int}|null Null before the first measurement.
	 */
	public static function sizing(): ?array {
		$stored = get_option( self::SIZING_OPTION, null );
		if ( ! is_array( $stored ) ) {
			return null;
		}

		return array(
			'files'       => (int) ( $stored['files'] ?? 0 ),
			'bytes'       => (int) ( $stored['bytes'] ?? 0 ),
			'measured_at' => (int) ( $stored['measured_at'] ?? 0 ),
		);
	}

	/**
	 * Count the remaining files and bytes in every source root and store the result.
	 *
	 * Walks the legacy trees: operator and background contexts only.
	 *
	 * @return array{files:int,bytes:int,measured_at:int}
	 */
	public static function measure(): array {
		$files     = 0;
		$bytes     = 0;
		$migration = new self();

		foreach ( $migration->sources() as $source ) {
			$from = $source['from'];
			if ( ! is_dir( $from ) || is_link( $from ) ) {
				if ( is_file( $from ) ) {
					++$files;
					$bytes += (int) filesize( $from );
				}
				continue;
			}

			$entries = scandir( $from );
			foreach ( false === $entries ? array() : array_diff( $entries, array( '.', '..' ) ) as $entry ) {
				if ( $migration->skipped_root_entry( $source, (string) $entry ) ) {
					continue;
				}
				$path = $from . '/' . $entry;
				if ( ! is_dir( $path ) || is_link( $path ) ) {
					++$files;
					$bytes += (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Dangling links have no size.
					continue;
				}
				try {
					$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ) );
					foreach ( $iterator as $file ) {
						if ( $file->isFile() ) {
							++$files;
							$bytes += (int) $file->getSize();
						}
					}
				} catch ( \UnexpectedValueException $e ) {
					unset( $e );
				}
			}
		}

		$sizing = array(
			'files'       => $files,
			'bytes'       => $bytes,
			'measured_at' => time(),
		);
		update_option( self::SIZING_OPTION, $sizing, false );

		return $sizing;
	}

	/**
	 * Whether moving the remaining tree into the database is large enough to warn about.
	 *
	 * @param array{files:int,bytes:int}|null $sizing Remaining files and bytes.
	 */
	public static function is_large_for_database( ?array $sizing ): bool {
		return null !== $sizing
			&& PrivateFilesBackend::uses_database()
			&& ( $sizing['files'] >= self::LARGE_TREE_FILES || $sizing['bytes'] >= self::LARGE_TREE_BYTES );
	}

	/**
	 * Every legacy location for the current site, in a stable order.
	 *
	 * @return list<array{from:string,to:string,skip:string[],drain:bool}>
	 */
	public function sources(): array {
		$directories  = new DirectoryManager();
		$public_base  = $directories->get_public_base_directory();
		$private_base = $directories->get_private_base_directory();
		$sources      = array();

		foreach ( self::SITE_LAYERS as $layer ) {
			$sources[] = self::source( $public_base . '/' . $layer, $private_base . '/' . $layer );
		}

		// Job artifacts lived beside the repository, at uploads/datamachine-artifacts.
		$sources[] = self::source( dirname( $public_base ) . '/' . DirectoryManager::JOB_ARTIFACTS_DIR, $private_base . '/' . DirectoryManager::JOB_ARTIFACTS_DIR );

		// Network layers live in the main site's uploads and move into the network root.
		if ( ! is_multisite() || is_main_site() ) {
			$network_base = $directories->get_network_base_directory();
			foreach ( self::NETWORK_LAYERS as $layer ) {
				$sources[] = self::source( $public_base . '/' . $layer, $network_base . '/' . $layer );
			}
		}

		// 0.229.x keyed root under uploads (web-served where .htaccess is ignored).
		$legacy = $directories->get_legacy_private_directory();
		if ( null !== $legacy ) {
			$sources[] = self::source( $legacy, $private_base, array(), true );
		}

		// Directory roots the canary self-check fetched over HTTP.
		foreach ( PrivateFilesBackend::exposed_paths() as $exposed_root ) {
			$site_root = DirectoryManager::site_root_for( $exposed_root );
			$skip      = is_multisite() && rtrim( $exposed_root, '/' ) === $site_root ? array( 'sites' ) : array();
			$sources[] = self::source( $site_root, $private_base, $skip, true );
		}

		return array_values(
			array_filter(
				$sources,
				static fn( array $source ): bool => rtrim( $source['from'], '/' ) !== rtrim( $source['to'], '/' )
			)
		);
	}

	/**
	 * Build one source entry.
	 *
	 * @param string   $from  Old path.
	 * @param string   $to    Private destination.
	 * @param string[] $skip  Top-level entries to leave in place.
	 * @param bool     $drain Whether `from` is an old root whose entries merge into `to`.
	 * @return array{from:string,to:string,skip:string[],drain:bool}
	 */
	private static function source( string $from, string $to, array $skip = array(), bool $drain = false ): array {
		return array(
			'from'  => rtrim( $from, '/' ),
			'to'    => rtrim( $to, '/' ),
			'skip'  => $skip,
			'drain' => $drain,
		);
	}

	/**
	 * Whether a source has nothing left to move.
	 *
	 * @param array{from:string,to:string,skip:string[],drain:bool} $source Source.
	 */
	private function source_drained( array $source ): bool {
		$from = $source['from'];
		if ( ! file_exists( $from ) && ! is_link( $from ) ) {
			return true;
		}

		if ( ! $source['drain'] || array() === $source['skip'] || ! is_dir( $from ) ) {
			return false;
		}

		// A root that keeps skipped entries (a multisite `sites/` tree) is drained
		// once only those and its protection files remain.
		$entries = scandir( $from );
		if ( false === $entries ) {
			return false;
		}
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			if ( ! $this->skipped_root_entry( $source, (string) $entry ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a top-level entry of a source stays where it is.
	 *
	 * @param array{from:string,to:string,skip:string[],drain:bool} $source Source.
	 * @param string                                                $entry  Entry name.
	 */
	private function skipped_root_entry( array $source, string $entry ): bool {
		return in_array( $entry, $source['skip'], true )
			|| ( $source['drain'] && in_array( $entry, self::PROTECTION_FILES, true ) );
	}

	/**
	 * Move the entries of one directory, in sorted order, after the cursor.
	 *
	 * The cursor is the relative path of the last completed entry. Directories
	 * complete after their children (post-order), so a directory equal to the
	 * cursor is finished and one containing it is resumed.
	 *
	 * @param array{from:string,to:string,skip:string[],drain:bool} $source   Source.
	 * @param string                                                $relative Directory relative to the source ('' for the root).
	 * @param string                                                $target   Destination directory.
	 * @param string                                                $cursor   Durable cursor, advanced in place.
	 * @param int                                                   $budget   Remaining entries, decremented in place.
	 * @param float                                                 $deadline microtime() deadline.
	 * @param array<string,int>                                     $stats    Counters, updated in place.
	 * @return bool Whether the directory was walked to its end.
	 */
	private function walk( array $source, string $relative, string $target, string &$cursor, int &$budget, float $deadline, array &$stats ): bool {
		// Scanning a large directory is slow: stop before it, not only per entry.
		if ( microtime( true ) >= $deadline ) {
			return false;
		}

		$directory = '' === $relative ? $source['from'] : $source['from'] . '/' . $relative;
		$entries   = scandir( $directory );
		if ( false === $entries ) {
			++$stats['failed'];
			return true;
		}

		$entries = array_map( 'strval', array_values( array_diff( $entries, array( '.', '..' ) ) ) );
		sort( $entries, SORT_STRING );

		foreach ( $entries as $name ) {
			if ( '' === $relative && $this->skipped_root_entry( $source, $name ) ) {
				continue;
			}

			$child    = '' === $relative ? $name : $relative . '/' . $name;
			$position = self::position( $child, $cursor );
			if ( 'done' === $position ) {
				continue;
			}
			if ( $budget <= 0 || microtime( true ) >= $deadline ) {
				return false;
			}

			$from = $directory . '/' . $name;
			$to   = $target . '/' . $name;

			if ( ! is_dir( $from ) || is_link( $from ) ) {
				$this->move_file( $from, $to, $stats );
				--$budget;
				$cursor = $child;
				continue;
			}

			if ( 'ancestor' !== $position && $this->rename_directory( $from, $to ) ) {
				++$stats['moved'];
				--$budget;
				$cursor = $child;
				continue;
			}

			$child_target = $this->directory_target( $to );
			if ( null === $child_target ) {
				++$stats['failed'];
				$this->log_failure( $from, $to );
				--$budget;
				$cursor = $child;
				continue;
			}

			if ( ! $this->walk( $source, $child, $child_target, $cursor, $budget, $deadline, $stats ) ) {
				return false;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.PHP.NoSilencedErrors.Discouraged -- Empty once every child moved; a failed child keeps it.
			if ( @rmdir( $from ) ) {
				++$stats['removed'];
			}
			clearstatcache( true, $from );
			$cursor = $child;
		}

		return true;
	}

	/**
	 * Where an entry sits relative to the cursor in the walk order.
	 *
	 * @param string $child  Relative path of the entry.
	 * @param string $cursor Relative path of the last completed entry.
	 * @return string `done`, `ancestor` (contains the cursor) or `todo`.
	 */
	private static function position( string $child, string $cursor ): string {
		if ( '' === $cursor ) {
			return 'todo';
		}
		if ( $child === $cursor || str_starts_with( $child, $cursor . '/' ) ) {
			return 'done';
		}
		if ( str_starts_with( $cursor, $child . '/' ) ) {
			return 'ancestor';
		}

		$child_segments  = explode( '/', $child );
		$cursor_segments = explode( '/', $cursor );
		$depth           = min( count( $child_segments ), count( $cursor_segments ) );
		for ( $i = 0; $i < $depth; $i++ ) {
			if ( $child_segments[ $i ] !== $cursor_segments[ $i ] ) {
				return strcmp( $child_segments[ $i ], $cursor_segments[ $i ] ) < 0 ? 'done' : 'todo';
			}
		}

		return 'todo';
	}

	/**
	 * Clean up an old root once every entry moved.
	 *
	 * Protection files are dropped rather than moved; the emptied root is removed.
	 *
	 * @param array{from:string,to:string,skip:string[],drain:bool} $source Source.
	 * @param array<string,int>                                     $stats  Counters.
	 */
	private function finish_source( array $source, array &$stats ): void {
		$from = $source['from'];
		if ( array() !== $source['skip'] ) {
			return;
		}

		if ( $source['drain'] ) {
			foreach ( self::PROTECTION_FILES as $protection_file ) {
				if ( file_exists( $from . '/' . $protection_file ) ) {
					wp_delete_file( $from . '/' . $protection_file );
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.PHP.NoSilencedErrors.Discouraged -- Old root is empty once every entry moved.
		if ( @rmdir( $from ) ) {
			++$stats['removed'];
		}
		clearstatcache( true, $from );
	}

	/**
	 * Rename a whole directory when its destination is free (same filesystem).
	 *
	 * Fails (and the caller merges entry by entry) across filesystems or into
	 * the database backend.
	 *
	 * @param string $from Source directory.
	 * @param string $to   Destination path.
	 */
	private function rename_directory( string $from, string $to ): bool {
		if ( file_exists( $to ) || is_link( $to ) ) {
			return false;
		}
		if ( ! is_dir( dirname( $to ) ) && ! wp_mkdir_p( dirname( $to ) ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- Falls back to an entry-by-entry merge.
		$renamed = @rename( $from, $to );
		clearstatcache();

		return $renamed;
	}

	/**
	 * Destination directory for a source directory, created when missing.
	 *
	 * A file in the way keeps its place; the directory merges into a
	 * `.pre-private-migration` sibling instead.
	 *
	 * @param string $to Destination path.
	 * @return string|null Directory to merge into, or null when none can be created.
	 */
	private function directory_target( string $to ): ?string {
		if ( is_dir( $to ) ) {
			return $to;
		}
		if ( ! file_exists( $to ) && ! is_link( $to ) ) {
			return wp_mkdir_p( $to ) ? $to : null;
		}

		$conflict = $to . self::CONFLICT_SUFFIX;
		if ( is_dir( $conflict ) || ( ! file_exists( $conflict ) && wp_mkdir_p( $conflict ) ) ) {
			return $conflict;
		}

		return null;
	}

	/**
	 * Move one file idempotently.
	 *
	 * An identical destination means the file already landed: the source is
	 * deleted. Different content is preserved beside the destination.
	 *
	 * @param string            $from  Existing source file.
	 * @param string            $to    Destination path.
	 * @param array<string,int> $stats Counters, updated in place.
	 */
	private function move_file( string $from, string $to, array &$stats ): void {
		$conflict = false;
		if ( file_exists( $to ) || is_link( $to ) ) {
			if ( is_file( $to ) && self::same_content( $from, $to ) ) {
				$this->delete_source( $from, $to, 'deduped', $stats );
				return;
			}

			$to = $this->conflict_target( $to, $from );
			if ( '' === $to ) {
				// The same content is already preserved beside the destination.
				$this->delete_source( $from, $to, 'deduped', $stats );
				return;
			}
			$conflict = true;
		}

		if ( ! is_dir( dirname( $to ) ) && ! wp_mkdir_p( dirname( $to ) ) ) {
			++$stats['failed'];
			$this->log_failure( $from, $to );
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- Atomic same-filesystem move; falls back to copy below.
		if ( @rename( $from, $to ) ) {
			clearstatcache();
			// A rename keeps the source mode, often 0644 from the web umask.
			FilesystemHelper::make_group_writable( $to );
			++$stats[ $conflict ? 'conflicts' : 'moved' ];
			return;
		}

		// Across filesystems or into the database backend: copy to a temporary
		// name, verify, rename into place, then delete the source. A crash never
		// leaves a partial file at the destination.
		$temp = $to . self::TEMP_SUFFIX;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy,WordPress.PHP.NoSilencedErrors.Discouraged -- Stream-aware copy; failure is counted.
		$copied = @copy( $from, $temp );
		clearstatcache();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- Same-backend rename of the verified copy.
		if ( ! $copied || ! self::same_content( $from, $temp ) || ! @rename( $temp, $to ) ) {
			clearstatcache();
			if ( file_exists( $temp ) ) {
				wp_delete_file( $temp );
				clearstatcache();
			}
			++$stats['failed'];
			$this->log_failure( $from, $to );
			return;
		}

		clearstatcache();
		// The copy took this process's umask; keep it writable by the shared group.
		FilesystemHelper::make_group_writable( $to );
		$this->delete_source( $from, $to, $conflict ? 'conflicts' : 'moved', $stats );
	}

	/**
	 * Delete a source whose content is safe at the destination.
	 *
	 * @param string            $from    Source file.
	 * @param string            $to      Destination (for the failure log).
	 * @param string            $counter Counter to bump on success.
	 * @param array<string,int> $stats   Counters, updated in place.
	 */
	private function delete_source( string $from, string $to, string $counter, array &$stats ): void {
		wp_delete_file( $from );
		clearstatcache( true, $from );
		if ( file_exists( $from ) || is_link( $from ) ) {
			++$stats['failed'];
			$this->log_failure( $from, $to );
			return;
		}

		++$stats[ $counter ];
	}

	/**
	 * Free sibling path for different content at an occupied destination.
	 *
	 * Constant time: the plain suffix first, then a content-addressed suffix.
	 *
	 * @param string $to   Occupied destination.
	 * @param string $from Source file.
	 * @return string Path to write, or '' when an identical copy already exists.
	 */
	private function conflict_target( string $to, string $from ): string {
		$candidate = $to . self::CONFLICT_SUFFIX;
		if ( ! file_exists( $candidate ) && ! is_link( $candidate ) ) {
			return $candidate;
		}
		if ( is_file( $candidate ) && self::same_content( $from, $candidate ) ) {
			return '';
		}

		$hash      = (string) hash_file( 'sha256', $from );
		$candidate = $to . self::CONFLICT_SUFFIX . '-' . substr( $hash, 0, 12 );
		if ( ! file_exists( $candidate ) && ! is_link( $candidate ) ) {
			return $candidate;
		}

		return '';
	}

	/**
	 * Whether two files hold identical bytes (size, then hash).
	 *
	 * @param string $a File path.
	 * @param string $b File path.
	 */
	private static function same_content( string $a, string $b ): bool {
		clearstatcache();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable files compare as different.
		$size_a = @filesize( $a );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Same as above.
		$size_b = @filesize( $b );
		if ( false === $size_a || $size_a !== $size_b ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Same as above.
		$hash_a = @hash_file( 'sha256', $a );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Same as above.
		$hash_b = @hash_file( 'sha256', $b );

		return false !== $hash_a && $hash_a === $hash_b;
	}

	/**
	 * Log a warning when a large tree is about to move into the database.
	 *
	 * @param array{files:int,bytes:int,measured_at:int} $sizing Remaining files and bytes.
	 */
	private function warn_when_large( array $sizing ): void {
		if ( ! self::is_large_for_database( $sizing ) ) {
			return;
		}

		do_action(
			'datamachine_log',
			'warning',
			'Moving a large private files tree into the database backend. Define DATAMACHINE_PRIVATE_FILES_DIR to keep private files on disk.',
			array(
				'files' => $sizing['files'],
				'bytes' => $sizing['bytes'],
			)
		);
	}

	/**
	 * Log a failed move. The next pass retries it.
	 *
	 * @param string $from Source path.
	 * @param string $to   Destination path.
	 */
	private function log_failure( string $from, string $to ): void {
		do_action(
			'datamachine_log',
			'error',
			'Failed to move private Data Machine files out of public uploads; the migration retries it on its next pass.',
			array(
				'from' => $from,
				'to'   => $to,
			)
		);
	}

	/**
	 * Durable cursor state for the current marker.
	 *
	 * @return array{marker:string,cursors:array<string,string>,done:array<string,bool>,passes:int,totals:array<string,int>}
	 */
	private function state(): array {
		$marker = $this->marker();
		$stored = get_option( self::STATE_OPTION, array() );
		$fresh  = array(
			'marker'  => $marker,
			'cursors' => array(),
			'done'    => array(),
			'passes'  => 0,
			'totals'  => array(),
		);

		if ( ! is_array( $stored ) || ( $stored['marker'] ?? '' ) !== $marker ) {
			return $fresh;
		}

		return array(
			'marker'  => $marker,
			'cursors' => is_array( $stored['cursors'] ?? null ) ? array_map( 'strval', $stored['cursors'] ) : array(),
			'done'    => is_array( $stored['done'] ?? null ) ? array_map( 'boolval', $stored['done'] ) : array(),
			'passes'  => (int) ( $stored['passes'] ?? 0 ),
			'totals'  => is_array( $stored['totals'] ?? null ) ? array_map( 'intval', $stored['totals'] ) : array(),
		);
	}

	/**
	 * One-line cursor description for operators.
	 *
	 * @param array{cursors:array<string,string>,done:array<string,bool>} $state State.
	 */
	private function describe_cursor( array $state ): string {
		foreach ( $state['cursors'] as $source => $cursor ) {
			if ( empty( $state['done'][ $source ] ) && '' !== $cursor ) {
				return $source . '/' . $cursor;
			}
		}

		return '';
	}
}
