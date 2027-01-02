<?php
/**
 * Make existing private files group-writable.
 *
 * Releases up to 0.230.3 moved private files with raw writes and renames
 * that kept the web user's umask, so the files landed `0644`. The CLI agent
 * user shares the web user's group and can create files in the setgid `02775`
 * private directories, but it cannot overwrite a `0644` file, so agent memory
 * writes from WP-CLI failed with `io`.
 *
 * This migration (`files.private-group-writable`) walks the current site's
 * directory private root (DirectoryManager::get_private_base_directory()) in
 * a stable sorted order, one bounded batch at a time, and adds group
 * read/write to every file that lacks it. It only changes files this process
 * owns (FilesystemHelper::make_group_writable() skips the rest), which is why
 * it runs from MigrationRunner: the Action Scheduler driver runs as the web
 * user that owns the files. A durable cursor (the relative path of the last
 * file handled) lets a batch resume where the previous one stopped.
 *
 * The `dmprivate://` database backend has no file modes, so the migration is
 * complete there without doing anything. On a multisite main site the
 * `sites/` tree is left to each site's own run.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

use DataMachine\Core\Database\Migrations\Migration;

defined( 'ABSPATH' ) || exit;

class PrivateFilesGroupWritableMigration extends Migration {

	/** Migration id. */
	public const ID = 'files.private-group-writable';

	/** Bump to run the repair again. */
	public const VERSION = 2;

	/** Per-site option holding the cursor, counters and completion marker. */
	public const STATE_OPTION = 'datamachine_private_files_group_writable_state';

	/** Wall-clock seconds one batch may spend (well inside the runner lease). */
	public const TIME_BUDGET = 20.0;

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Make existing private files group-writable so the CLI agent user can update them.';
	}

	/**
	 * Completion marker: migration version plus the active backend, so a
	 * switch to another directory backend repairs that root too.
	 */
	public function marker(): string {
		return self::VERSION . ':' . PrivateFilesBackend::fingerprint();
	}

	/**
	 * Whether the current root was fully walked for this marker.
	 */
	public function isComplete(): bool {
		$root = $this->root();
		if ( null === $root ) {
			return true;
		}

		return $this->state()['completed'];
	}

	/**
	 * Durable progress, without touching the files.
	 *
	 * @return array<string,mixed>
	 */
	public function inspect(): array {
		$state = $this->state();
		$root  = $this->root();

		return array(
			'status'  => null === $root || $state['completed'] ? 'complete' : 'migration_required',
			'backend' => PrivateFilesBackend::resolve()['type'],
			'cursor'  => $state['cursor'],
			'totals'  => $state['totals'],
		);
	}

	/**
	 * Visit at most $limit files after the cursor and add group read/write.
	 *
	 * @param int $limit Maximum files this invocation may visit.
	 * @return array<string,mixed>
	 */
	public function apply( int $limit ): array {
		$stats = array(
			'scanned'  => 0,
			'repaired' => 0,
			'skipped'  => 0,
		);

		$root = $this->root();
		if ( null === $root ) {
			return $this->result( $stats, true, '' );
		}

		$state    = $this->state();
		$budget   = max( 1, $limit );
		$deadline = microtime( true ) + $this->time_budget();
		$cursor   = $state['cursor'];
		$finished = $this->walk( $root, '', $cursor, $budget, $deadline, $stats );

		$state['cursor'] = $finished ? '' : $cursor;
		foreach ( $stats as $field => $count ) {
			$state['totals'][ $field ] = (int) ( $state['totals'][ $field ] ?? 0 ) + $count;
		}
		$state['completed'] = $finished;
		update_option( self::STATE_OPTION, $state, false );

		if ( $stats['repaired'] > 0 || $stats['skipped'] > 0 ) {
			do_action(
				'datamachine_log',
				$stats['skipped'] > 0 ? 'warning' : 'info',
				'Made a batch of private files group-writable.',
				array_merge( $stats, array( 'complete' => $finished ) )
			);
		}

		return $this->result( $stats, $finished, $state['cursor'] );
	}

	/**
	 * Wall-clock seconds one batch may spend.
	 */
	protected function time_budget(): float {
		return self::TIME_BUDGET;
	}

	/**
	 * The current site's directory private root, or null when there is nothing to repair.
	 */
	private function root(): ?string {
		if ( PrivateFilesBackend::uses_database() ) {
			return null;
		}

		$root = rtrim( ( new DirectoryManager() )->get_private_base_directory(), '/' );
		if ( '' === $root || PrivateFilesStreamWrapper::owns( $root ) || ! is_dir( $root ) ) {
			return null;
		}

		return $root;
	}

	/**
	 * Visit the files of one directory, in sorted order, after the cursor.
	 *
	 * @param string            $root     Private root.
	 * @param string            $relative Directory relative to the root ('' for the root).
	 * @param string            $cursor   Relative path of the last visited file, advanced in place.
	 * @param int               $budget   Remaining files, decremented in place.
	 * @param float             $deadline microtime() deadline.
	 * @param array<string,int> $stats    Counters, updated in place.
	 * @return bool Whether the directory was walked to its end.
	 */
	private function walk( string $root, string $relative, string &$cursor, int &$budget, float $deadline, array &$stats ): bool {
		if ( microtime( true ) >= $deadline ) {
			return false;
		}

		$directory = '' === $relative ? $root : $root . '/' . $relative;
		$entries   = @scandir( $directory ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable directories are skipped.
		if ( false === $entries ) {
			return true;
		}

		$entries = array_map( 'strval', array_values( array_diff( $entries, array( '.', '..' ) ) ) );
		sort( $entries, SORT_STRING );

		foreach ( $entries as $name ) {
			if ( '' === $relative && 'sites' === $name && is_multisite() && is_main_site() ) {
				continue;
			}

			$child    = '' === $relative ? $name : $relative . '/' . $name;
			$position = self::position( $child, $cursor );
			if ( 'done' === $position ) {
				continue;
			}

			$path = $directory . '/' . $name;
			if ( is_link( $path ) ) {
				continue;
			}

			if ( is_dir( $path ) ) {
				if ( ! $this->walk( $root, $child, $cursor, $budget, $deadline, $stats ) ) {
					return false;
				}
				continue;
			}

			if ( $budget <= 0 || microtime( true ) >= $deadline ) {
				return false;
			}

			$this->repair_file( $path, $stats );
			--$budget;
			$cursor = $child;
		}

		return true;
	}

	/**
	 * Add group read/write to one file, keeping its other mode bits.
	 *
	 * @param string            $path  File.
	 * @param array<string,int> $stats Counters, updated in place.
	 */
	private function repair_file( string $path, array &$stats ): void {
		++$stats['scanned'];

		clearstatcache( true, $path );
		$perms = @fileperms( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A vanished file is skipped.
		if ( false === $perms || ( $perms & 0060 ) === 0060 ) {
			return;
		}

		if ( FilesystemHelper::make_group_writable( $path, ( $perms & 07777 ) | 0060 ) ) {
			++$stats['repaired'];
			return;
		}

		// Not owned by this process (or chmod failed): leave it for the owner.
		++$stats['skipped'];
	}

	/**
	 * Where an entry sits relative to the cursor in the walk order.
	 *
	 * @param string $child  Relative path of the entry.
	 * @param string $cursor Relative path of the last visited file.
	 * @return string `done`, `ancestor` (contains the cursor) or `todo`.
	 */
	private static function position( string $child, string $cursor ): string {
		if ( '' === $cursor ) {
			return 'todo';
		}
		if ( $child === $cursor ) {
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
	 * Batch result.
	 *
	 * @param array<string,int> $stats    Counters.
	 * @param bool              $complete Whether the walk finished.
	 * @param string            $cursor   Cursor after the batch.
	 * @return array<string,mixed>
	 */
	private function result( array $stats, bool $complete, string $cursor ): array {
		return array_merge(
			$stats,
			array(
				'success'  => true,
				'complete' => $complete,
				'status'   => $complete ? 'complete' : 'in_progress',
				'progress' => max( $stats['scanned'], $complete ? 1 : 0 ),
				'cursor'   => $cursor,
			)
		);
	}

	/**
	 * Durable state for the current marker.
	 *
	 * @return array{marker:string,cursor:string,completed:bool,totals:array<string,int>}
	 */
	private function state(): array {
		$marker = $this->marker();
		$stored = get_option( self::STATE_OPTION, array() );

		if ( ! is_array( $stored ) || ( $stored['marker'] ?? '' ) !== $marker ) {
			return array(
				'marker'    => $marker,
				'cursor'    => '',
				'completed' => false,
				'totals'    => array(),
			);
		}

		return array(
			'marker'    => $marker,
			'cursor'    => (string) ( $stored['cursor'] ?? '' ),
			'completed' => ! empty( $stored['completed'] ),
			'totals'    => is_array( $stored['totals'] ?? null ) ? array_map( 'intval', $stored['totals'] ) : array(),
		);
	}
}
