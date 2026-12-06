<?php
/**
 * Centralized WP_Filesystem initialization and access.
 *
 * Provides a single point of access for the WordPress Filesystem API
 * across all file operations in the FilesRepository module.
 *
 * @package DataMachine\Core\FilesRepository
 * @since 0.11.5
 */

namespace DataMachine\Core\FilesRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FilesystemHelper {

	/**
	 * Group-writable file permissions for agent files.
	 *
	 * Agent files live under the private files root (see DirectoryManager::get_private_base_directory()) and are
	 * written by PHP (www-data) but also need to be writable by the coding
	 * agent user (e.g. opencode) which runs in the www-data group.
	 *
	 * Using 0664 (owner rw, group rw, other r) instead of the default 0644
	 * ensures both users can read and write agent memory files.
	 *
	 * @since 0.32.0
	 * @var int
	 */
	const AGENT_FILE_PERMISSIONS = 0664;

	/**
	 * Group-writable directory permissions for agent directories.
	 *
	 * @since 0.32.0
	 * @var int
	 */
	const AGENT_DIR_PERMISSIONS = 0775;

	/** Group-readable permissions for shared runtime artifact files. */
	const SHARED_FILE_PERMISSIONS = 0664;

	/** Group-accessible permissions for shared runtime artifact directories. */
	const SHARED_DIR_PERMISSIONS = 0775;

	/**
	 * Cached initialization result
	 *
	 * @var bool|null
	 */
	private static ?bool $initialized = null;

	/**
	 * Initialize the WordPress Filesystem API.
	 *
	 * @return bool True if initialization succeeded
	 */
	public static function init(): bool {
		if ( null !== self::$initialized ) {
			return self::$initialized;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		self::$initialized = WP_Filesystem();
		return self::$initialized;
	}

	/**
	 * Get the WP_Filesystem instance.
	 *
	 * @return \WP_Filesystem_Base|null Filesystem instance or null if unavailable
	 */
	public static function get(): ?\WP_Filesystem_Base {
		if ( ! self::init() ) {
			return null;
		}
		global $wp_filesystem;
		return $wp_filesystem;
	}

	/**
	 * Set group-writable permissions on an agent file.
	 *
	 * Call this after writing any file in the agent directory to ensure
	 * both the web server user (www-data) and the coding agent user
	 * (e.g. opencode) can read and write the file.
	 *
	 * Best-effort: the group-writable bit is a convenience, not a correctness
	 * requirement. On multisite installs the target file is frequently owned by
	 * www-data while the CLI runs as a different user in the www-data group, so
	 * an unconditional chmod() on a non-owned file fails with EPERM and PHP
	 * raises a Warning — even though setgid directories usually mean the file is
	 * already group-writable. We therefore skip the chmod when the bit is
	 * already set or when the process does not own the file, and suppress any
	 * residual warning so a failed chmod never surfaces in CLI stderr or the
	 * production error log.
	 *
	 * @since 0.32.0
	 * @param string $filepath Absolute path to the file.
	 * @return bool True if the file is (or was made) group-writable, false otherwise.
	 */
	public static function make_group_writable( string $filepath, int $permissions = self::AGENT_FILE_PERMISSIONS ): bool {
		// Atomic replacement or another process may have changed the inode or mode.
		// Permission and ownership decisions must describe the current file.
		clearstatcache( true, $filepath );

		if ( ! file_exists( $filepath ) ) {
			return false;
		}

		// Already group-writable (commonly via setgid dirs) — nothing to do.
		$perms = fileperms( $filepath );
		if ( false !== $perms && ( $perms & 0060 ) === 0060 ) {
			return true;
		}

		// chmod() only succeeds for the file owner (or root). On non-owned
		// files it fails with EPERM, so skip it rather than emit a Warning.
		if ( function_exists( 'posix_getuid' ) ) {
			$owner = fileowner( $filepath );
			if ( false !== $owner && posix_getuid() !== $owner ) {
				return false;
			}
		}

		// Suppress any residual warning — a failed chmod is non-fatal here.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged
		$result = @chmod( $filepath, $permissions );
		// PHP 8.2 can retain the pre-chmod mode for subsequent stat calls.
		clearstatcache( true, $filepath );
		return $result;
	}

	/**
	 * Write a file under the private root and leave it group-writable.
	 *
	 * The canonical writer for everything below
	 * DirectoryManager::get_private_base_directory(). WP_Filesystem_Direct's
	 * put_contents() chmods to FS_CHMOD_FILE, which production commonly defines
	 * as `0664 & ~umask()`: under the web/cron umask 022 that yields 0644 and the
	 * CLI agent user (a member of the web group) can no longer overwrite the
	 * file. It also calls chmod() unsuppressed, which warns with EPERM when the
	 * file belongs to another user. This helper writes natively and then applies
	 * an explicit group-writable mode through make_group_writable(), which skips
	 * non-owned files instead of warning.
	 *
	 * `dmprivate://` paths are written through the stream wrapper; permissions
	 * do not apply there, so no mode handling happens.
	 *
	 * @since 0.231.2
	 *
	 * @param string $path    Absolute file path or `dmprivate://` URL.
	 * @param string $content Full file content.
	 * @return bool True when the full content was written.
	 */
	public static function put_private_contents( string $path, string $content ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported via the return value; mode is applied explicitly below.
		$written = @file_put_contents( $path, $content );
		if ( strlen( $content ) !== $written ) {
			return false;
		}

		if ( ! PrivateFilesStreamWrapper::owns( $path ) ) {
			self::make_group_writable( $path, self::AGENT_FILE_PERMISSIONS );
		}

		return true;
	}

	/**
	 * Put a file in the group that shares the directory holding it.
	 *
	 * 0664 only means "writable by both runtime users" when both are in the
	 * file's group, and nothing guarantees that. A new file takes the creating
	 * process's primary group unless the parent carries setgid, so a file
	 * written by root lands `root:root` and the 0664 is worthless to the
	 * service user — it is group-writable by a group that user is not in.
	 *
	 * The containing directory is the authority on which group shares the tree,
	 * being the thing already maintained group-accessible for exactly that
	 * reason.
	 *
	 * @since 0.176.15
	 *
	 * @param string $filepath  Absolute path to the file to reassign.
	 * @param string $directory Absolute path to the directory it belongs to.
	 * @return bool True when the file ends up in the directory's group.
	 */
	public static function inherit_shared_group( string $filepath, string $directory ): bool {
		if ( ! file_exists( $filepath ) || ! is_dir( $directory ) ) {
			return false;
		}

		$group = @filegroup( $directory ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_int( $group ) ) {
			return false;
		}
		if ( @filegroup( $filepath ) === $group ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return true;
		}

		// chgrp() only succeeds for the owner (and only into a group they
		// belong to) or for root. Failure here is non-fatal: it leaves the
		// previous behavior rather than making anything worse.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chgrp, WordPress.PHP.NoSilencedErrors.Discouraged
		return (bool) @chgrp( $filepath, $group );
	}

	/**
	 * Make a shared directory accessible to both runtime users.
	 *
	 * @param string $directory Absolute directory path.
	 * @return bool True if the directory is (or was made) group-accessible.
	 */
	public static function make_directory_group_accessible( string $directory ): bool {
		if ( ! is_dir( $directory ) ) {
			return false;
		}

		$perms = fileperms( $directory );
		if ( false !== $perms && ( $perms & 0030 ) === 0030 ) {
			return true;
		}

		if ( function_exists( 'posix_getuid' ) ) {
			$owner = fileowner( $directory );
			if ( false !== $owner && posix_getuid() !== $owner ) {
				return false;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged
		return @chmod( $directory, self::SHARED_DIR_PERMISSIONS );
	}

	/**
	 * Reset the cached initialization state.
	 *
	 * Useful for testing or when filesystem credentials change.
	 */
	public static function reset(): void {
		self::$initialized = null;
	}

	/**
	 * glob() that also works on the database-backed private root.
	 *
	 * glob() ignores stream wrappers, so `dmprivate://` paths are listed with
	 * scandir() and matched with fnmatch() against the final path segment.
	 *
	 * @param string $directory  Directory to list.
	 * @param string $pattern    Shell pattern for entry names (e.g. `*.json`).
	 * @param bool   $only_dirs  Return only directories.
	 * @return string[] Matching paths, sorted.
	 */
	public static function glob_in( string $directory, string $pattern, bool $only_dirs = false ): array {
		$directory = rtrim( $directory, '/' );
		if ( ! PrivateFilesStreamWrapper::owns( $directory ) ) {
			$matches = glob( $directory . '/' . $pattern, $only_dirs ? GLOB_ONLYDIR : 0 );
			return is_array( $matches ) ? $matches : array();
		}

		$entries = is_dir( $directory ) ? scandir( $directory ) : false;
		$matches = array();
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || ! fnmatch( $pattern, $entry, FNM_PERIOD ) ) {
				continue;
			}
			$path = $directory . '/' . $entry;
			if ( $only_dirs && ! is_dir( $path ) ) {
				continue;
			}
			$matches[] = $path;
		}
		sort( $matches );
		return $matches;
	}
}
