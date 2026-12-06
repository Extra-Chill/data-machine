<?php
/**
 * Remove redundant conflict copies written by the 0.229.2 private files migration.
 *
 * 0.229.2 ran the private files migration on every web request without a
 * lock. On the database backend each racing runner copied a file before any
 * of them deleted the source, found the destination occupied and wrote
 * `<file>.pre-private-migration[-N]`. Most of those rows are byte-identical
 * to their canonical row, or zero-byte / truncated partial copies of it.
 *
 * This migration (`files.private-conflict-dedupe`) walks the current site's
 * conflict-copy rows by id, a bounded batch at a time, and deletes a copy
 * when its canonical row exists and the copy is identical, empty, or a
 * strict prefix of it. Genuinely different content is kept.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

use DataMachine\Core\Database\BaseRepository;
use DataMachine\Core\Database\Migrations\Migration;

defined( 'ABSPATH' ) || exit;

class PrivateFilesConflictDedupeMigration extends Migration {

	/** Migration id. */
	public const ID = 'files.private-conflict-dedupe';

	/** Per-site option holding the id cursor and counters. */
	public const STATE_OPTION = 'datamachine_private_files_dedupe_state';

	/** Conflict suffix plus an optional numeric or content-hash counter. */
	private const COPY_PATTERN = '/\.pre-private-migration(?:-[0-9a-f]+)?$/';

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Delete redundant .pre-private-migration copies from the private files table.';
	}

	public function isComplete(): bool {
		return ! empty( $this->state()['complete'] );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function inspect(): array {
		$state = $this->state();

		return array(
			'status'    => $state['complete'] ? 'complete' : 'migration_required',
			'remaining' => $state['complete'] ? 0 : $this->count_remaining( $state['cursor'] ),
			'cursor'    => $state['cursor'],
			'deleted'   => $state['deleted'],
			'kept'      => $state['kept'],
		);
	}

	/**
	 * Inspect at most $limit conflict-copy rows after the cursor.
	 *
	 * @param int $limit Maximum rows this invocation may touch.
	 * @return array<string,mixed>
	 */
	public function apply( int $limit ): array {
		global $wpdb;

		$state   = $this->state();
		$limit   = max( 1, $limit );
		$blog_id = (int) get_current_blog_id();
		$deleted = 0;
		$kept    = 0;
		$rows    = array();

		if ( $this->table_exists() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, path FROM %i WHERE blog_id = %d AND type = %s AND id > %d AND name LIKE %s ORDER BY id ASC LIMIT %d',
					PrivateFilesTable::table_name(),
					$blog_id,
					PrivateFilesTable::TYPE_FILE,
					$state['cursor'],
					'%' . $wpdb->esc_like( PrivateFilesMigration::CONFLICT_SUFFIX ) . '%',
					$limit
				),
				ARRAY_A
			);
			$rows = is_array( $rows ) ? $rows : array();
		}

		foreach ( $rows as $row ) {
			$state['cursor'] = max( $state['cursor'], (int) $row['id'] );
			$path            = (string) $row['path'];
			$canonical_path  = (string) preg_replace( self::COPY_PATTERN, '', $path );
			if ( $canonical_path === $path || '' === $canonical_path ) {
				++$kept;
				continue;
			}

			$canonical = PrivateFilesTable::get( $blog_id, $canonical_path, true );
			$copy      = PrivateFilesTable::get( $blog_id, $path, true );
			if ( null === $canonical || null === $copy || PrivateFilesTable::TYPE_FILE !== $canonical['type'] ) {
				++$kept;
				continue;
			}

			if ( self::is_redundant( (string) $copy['content'], (string) $canonical['content'] ) && PrivateFilesTable::delete( $blog_id, $path ) ) {
				++$deleted;
				continue;
			}

			++$kept;
		}

		$state['deleted'] += $deleted;
		$state['kept']    += $kept;
		$state['complete'] = count( $rows ) < $limit;
		update_option( self::STATE_OPTION, $state, false );

		if ( $deleted > 0 ) {
			do_action(
				'datamachine_log',
				'info',
				'Deleted redundant private files migration conflict copies.',
				array(
					'deleted' => $deleted,
					'kept'    => $kept,
				)
			);
		}

		return array(
			'success'  => true,
			'complete' => $state['complete'],
			'status'   => $state['complete'] ? 'complete' : 'in_progress',
			'scanned'  => count( $rows ),
			'migrated' => $deleted,
			'deleted'  => $deleted,
			'kept'     => $kept,
			'progress' => count( $rows ),
			'cursor'   => $state['cursor'],
		);
	}

	/**
	 * Whether a conflict copy adds nothing over its canonical file.
	 *
	 * @param string $copy      Copy bytes.
	 * @param string $canonical Canonical bytes.
	 */
	public static function is_redundant( string $copy, string $canonical ): bool {
		if ( '' === $copy || $copy === $canonical ) {
			return true;
		}

		// A truncated partial write from a racing copy.
		return strlen( $copy ) < strlen( $canonical ) && str_starts_with( $canonical, $copy );
	}

	/**
	 * Conflict-copy rows after the cursor.
	 *
	 * @param int $cursor Last inspected id.
	 */
	private function count_remaining( int $cursor ): int {
		global $wpdb;

		if ( ! $this->table_exists() ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE blog_id = %d AND type = %s AND id > %d AND name LIKE %s',
				PrivateFilesTable::table_name(),
				(int) get_current_blog_id(),
				PrivateFilesTable::TYPE_FILE,
				$cursor,
				'%' . $wpdb->esc_like( PrivateFilesMigration::CONFLICT_SUFFIX ) . '%'
			)
		);
	}

	private function table_exists(): bool {
		return BaseRepository::database_table_exists( PrivateFilesTable::table_name() );
	}

	/**
	 * @return array{cursor:int,complete:bool,deleted:int,kept:int}
	 */
	private function state(): array {
		$stored = get_option( self::STATE_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'cursor'   => (int) ( $stored['cursor'] ?? 0 ),
			'complete' => ! empty( $stored['complete'] ),
			'deleted'  => (int) ( $stored['deleted'] ?? 0 ),
			'kept'     => (int) ( $stored['kept'] ?? 0 ),
		);
	}
}
