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
 * The completion markers include the backend fingerprint, so the migration
 * re-runs on every site whenever the backend changes.
 *
 * Idempotent: a source that is gone is skipped, so re-running
 * is a no-op. When a file already exists at the destination, the private copy
 * is kept and the old file is preserved beside it with a
 * `.pre-private-migration` suffix, so no data is lost and nothing stays public.
 *
 * Per-site layers migrate on each site's first request (like the schema
 * gate). Network layers (users/, network/) migrate once from the main site's
 * uploads into the network private root.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

defined( 'ABSPATH' ) || exit;

class PrivateFilesMigration {

	/** Per-site option recording a completed migration. */
	public const SITE_OPTION = 'datamachine_private_files_migrated';

	/** Network option recording a completed network-layer migration. */
	public const NETWORK_OPTION = 'datamachine_private_files_network_migrated';

	/** Bump to re-run the migration after adding layers. */
	public const VERSION = 2;

	/** Protection files dropped (not moved) when draining an old private root. */
	private const PROTECTION_FILES = array( 'index.php', '.htaccess' );

	/** Suffix for an old file whose destination already exists. */
	public const CONFLICT_SUFFIX = '.pre-private-migration';

	/** Site-scoped private layers under `uploads/datamachine-files/`. */
	public const SITE_LAYERS = array( 'agents', 'shared', 'data-packets', 'email-attachments' );

	/** Network-scoped private layers under the main site's `uploads/datamachine-files/`. */
	public const NETWORK_LAYERS = array( 'users', 'network' );

	/**
	 * Run the migration unless this site already completed it.
	 *
	 * Cheap path: one autoloaded option read.
	 */
	public static function maybe_run(): void {
		if ( self::marker() === (string) get_option( self::SITE_OPTION, '' ) ) {
			return;
		}

		self::run();
	}

	/**
	 * Completion marker: migration version plus the active backend.
	 */
	public static function marker(): string {
		return self::VERSION . ':' . PrivateFilesBackend::fingerprint();
	}

	/**
	 * Migrate the current site's layers and, once, the network layers.
	 *
	 * @return bool Whether every old private directory is gone.
	 */
	public static function run(): bool {
		$directories = new DirectoryManager();

		$marker       = self::marker();
		$network_done = (string) get_site_option( self::NETWORK_OPTION, '' ) === $marker;
		if ( ! $network_done ) {
			$network_done = self::migrate_network( $directories );
			if ( $network_done ) {
				update_site_option( self::NETWORK_OPTION, $marker );
				self::migrate_other_sites();
			}
		}

		$site_done = self::migrate_site( $directories );
		if ( $site_done && $network_done ) {
			update_option( self::SITE_OPTION, $marker, true );
		}

		return $site_done && $network_done;
	}

	/**
	 * Sweep every other site on the network once, right after the network pass.
	 *
	 * Each site's own maybe_run() still covers anything this misses: large
	 * networks, sites created later, or a failed move.
	 */
	private static function migrate_other_sites(): void {
		if ( ! is_multisite() || ! function_exists( 'get_sites' ) || wp_is_large_network( 'sites' ) ) {
			return;
		}

		$current  = get_current_blog_id();
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			$site_id = (int) $site_id;
			if ( $site_id === $current ) {
				continue;
			}

			switch_to_blog( $site_id );
			try {
				if ( self::marker() !== (string) get_option( self::SITE_OPTION, '' ) && self::migrate_site( new DirectoryManager() ) ) {
					update_option( self::SITE_OPTION, self::marker(), true );
				}
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Move the current site's private layers into its private root.
	 *
	 * @param DirectoryManager $directories Path resolver.
	 */
	private static function migrate_site( DirectoryManager $directories ): bool {
		$public_base  = $directories->get_public_base_directory();
		$private_base = $directories->get_private_base_directory();
		$moves        = array();

		foreach ( self::SITE_LAYERS as $layer ) {
			$moves[ $public_base . '/' . $layer ] = $private_base . '/' . $layer;
		}

		// Job artifacts lived beside the repository, at uploads/datamachine-artifacts.
		$moves[ dirname( $public_base ) . '/' . DirectoryManager::JOB_ARTIFACTS_DIR ] = $private_base . '/' . DirectoryManager::JOB_ARTIFACTS_DIR;

		$complete = self::apply_moves( $moves );

		// 0.229.x keyed root under uploads (web-served where .htaccess is ignored).
		$legacy = $directories->get_legacy_private_directory();
		if ( null !== $legacy ) {
			$complete = self::drain( $legacy, $private_base ) && $complete;
		}

		// Directory roots the canary self-check fetched over HTTP.
		foreach ( PrivateFilesBackend::exposed_paths() as $exposed_root ) {
			$site_root = DirectoryManager::site_root_for( $exposed_root );
			$skip      = is_multisite() && rtrim( $exposed_root, '/' ) === $site_root ? array( 'sites' ) : array();
			$complete  = self::drain( $site_root, $private_base, $skip ) && $complete;
		}

		return $complete;
	}

	/**
	 * Move every entry of an old private root into the active one.
	 *
	 * Protection files are dropped rather than moved. The old root is removed
	 * once empty.
	 *
	 * @param string   $source Old root.
	 * @param string   $target Active private root.
	 * @param string[] $skip   Top-level entries to leave in place.
	 * @return bool Whether every entry left the old root.
	 */
	private static function drain( string $source, string $target, array $skip = array() ): bool {
		if ( ! is_dir( $source ) || rtrim( $source, '/' ) === rtrim( $target, '/' ) ) {
			return true;
		}

		$entries = scandir( $source );
		if ( false === $entries ) {
			return false;
		}

		$moves = array();
		foreach ( array_diff( $entries, array( '.', '..' ), $skip ) as $entry ) {
			if ( in_array( $entry, self::PROTECTION_FILES, true ) ) {
				continue;
			}
			$moves[ $source . '/' . $entry ] = $target . '/' . $entry;
		}

		$complete = self::apply_moves( $moves );
		if ( ! $complete || array() !== $skip ) {
			return $complete;
		}

		foreach ( self::PROTECTION_FILES as $protection_file ) {
			if ( file_exists( $source . '/' . $protection_file ) ) {
				wp_delete_file( $source . '/' . $protection_file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.PHP.NoSilencedErrors.Discouraged -- Old root is empty once every entry moved.
		@rmdir( $source );
		clearstatcache( true, $source );

		return ! file_exists( $source );
	}

	/**
	 * Move network layers from the main site's uploads into the network private root.
	 *
	 * @param DirectoryManager $directories Path resolver.
	 */
	private static function migrate_network( DirectoryManager $directories ): bool {
		$switched = is_multisite() && get_current_blog_id() !== get_main_site_id();
		if ( $switched ) {
			switch_to_blog( get_main_site_id() );
		}

		try {
			$public_base  = $directories->get_public_base_directory();
			$private_base = $directories->get_network_base_directory();
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}

		$moves = array();
		foreach ( self::NETWORK_LAYERS as $layer ) {
			$moves[ $public_base . '/' . $layer ] = $private_base . '/' . $layer;
		}

		return self::apply_moves( $moves );
	}

	/**
	 * Apply source => destination directory moves.
	 *
	 * @param array<string,string> $moves Old path => private path.
	 * @return bool Whether every source is gone afterwards.
	 */
	private static function apply_moves( array $moves ): bool {
		$complete = true;

		foreach ( $moves as $source => $target ) {
			if ( ! file_exists( $source ) || $source === $target ) {
				continue;
			}

			if ( self::move( $source, $target ) ) {
				do_action(
					'datamachine_log',
					'info',
					'Moved private Data Machine files out of public uploads.',
					array(
						'from' => $source,
						'to'   => $target,
					)
				);
				continue;
			}

			$complete = false;
			do_action(
				'datamachine_log',
				'error',
				'Failed to move private Data Machine files out of public uploads; will retry on the next request.',
				array(
					'from' => $source,
					'to'   => $target,
				)
			);
		}

		return $complete;
	}

	/**
	 * Move a file or directory tree, merging into an existing destination.
	 *
	 * @param string $source Existing source path.
	 * @param string $target Destination path.
	 * @return bool Whether the source is gone afterwards.
	 */
	private static function move( string $source, string $target ): bool {
		if ( is_dir( $source ) && ! is_link( $source ) ) {
			return self::move_directory( $source, $target );
		}

		if ( file_exists( $target ) || is_link( $target ) ) {
			$target = self::conflict_path( $target );
		}

		if ( ! is_dir( dirname( $target ) ) && ! wp_mkdir_p( dirname( $target ) ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- Atomic same-filesystem move; failure is reported by the caller.
		if ( @rename( $source, $target ) || ! file_exists( $source ) ) {
			return true;
		}

		// Across filesystems or into the database backend: copy, verify, delete.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy,WordPress.PHP.NoSilencedErrors.Discouraged -- Stream-aware copy; failure is reported by the caller.
		if ( ! @copy( $source, $target ) || filesize( $source ) !== filesize( $target ) ) {
			return false;
		}

		wp_delete_file( $source );
		clearstatcache( true, $source );
		return ! is_file( $source );
	}

	/**
	 * Move a directory tree.
	 *
	 * Renames the whole directory when the destination is free; otherwise
	 * merges entry by entry and removes the emptied source.
	 *
	 * @param string $source Source directory.
	 * @param string $target Destination path.
	 */
	private static function move_directory( string $source, string $target ): bool {
		if ( file_exists( $target ) && ! is_dir( $target ) ) {
			$target = self::conflict_path( $target );
		}

		if ( ! file_exists( $target ) ) {
			if ( ! is_dir( dirname( $target ) ) && ! wp_mkdir_p( dirname( $target ) ) ) {
				return false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- Falls back to an entry-by-entry merge (e.g. across filesystems).
			if ( @rename( $source, $target ) ) {
				return true;
			}
			if ( ! wp_mkdir_p( $target ) ) {
				return false;
			}
		}

		$entries = scandir( $source );
		if ( false === $entries ) {
			return false;
		}

		$complete = true;
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			$complete = self::move( $source . '/' . $entry, $target . '/' . $entry ) && $complete;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.PHP.NoSilencedErrors.Discouraged -- Source is empty once every entry moved.
		return $complete && ( @rmdir( $source ) || ! file_exists( $source ) );
	}

	/**
	 * First free sibling path for a conflicting destination.
	 *
	 * @param string $target Occupied destination.
	 */
	private static function conflict_path( string $target ): string {
		$candidate = $target . self::CONFLICT_SUFFIX;
		$counter   = 2;
		while ( file_exists( $candidate ) || is_link( $candidate ) ) {
			$candidate = $target . self::CONFLICT_SUFFIX . '-' . $counter;
			++$counter;
		}

		return $candidate;
	}
}
