<?php
/**
 * Ownership checks for the directory-backed private root.
 *
 * The private root may be an operator-supplied path
 * (DATAMACHINE_PRIVATE_FILES_DIR or the `datamachine_private_files_backend`
 * filter). Destructive operations such as uninstall must only remove a root
 * Data Machine owns: its own default `datamachine-private-<hash>` directory,
 * or a directory carrying the ownership marker written when Data Machine
 * created (or exclusively populated) it. Core, content, uploads and home
 * directories, and any of their ancestors, are never treated as owned.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

defined( 'ABSPATH' ) || exit;

class PrivateRootOwnership {

	/** Marker file written into private roots Data Machine owns. */
	public const MARKER_FILE = '.datamachine-private-root';

	/** Basename of the default detected private root ({@see PrivateFilesBackend::candidates()}). */
	private const DEFAULT_ROOT_PATTERN = '/^datamachine-private-[a-f0-9]{12}$/';

	/** Top-level entries Data Machine writes into a private root. */
	private const KNOWN_ENTRIES = array(
		self::MARKER_FILE,
		'index.php',
		'.htaccess',
		'agents',
		'users',
		'shared',
		'network',
		'sites',
		'data-packets',
		'email-attachments',
		DirectoryManager::JOB_ARTIFACTS_DIR,
	);

	/**
	 * Write the ownership marker when Data Machine owns the directory.
	 *
	 * A directory is claimed when Data Machine just created it, or when it
	 * holds nothing but Data Machine entries (an empty pre-created directory
	 * or a root populated before the marker existed). Protected paths are
	 * never claimed.
	 *
	 * @param string $root    Existing private root directory.
	 * @param bool   $created Whether Data Machine created the directory this request.
	 * @return bool Whether the directory carries the marker afterwards.
	 */
	public static function claim( string $root, bool $created = false ): bool {
		$root = PrivateFilesBackend::normalize( $root );
		if ( '' === $root || ! is_dir( $root ) ) {
			return false;
		}

		$marker = $root . '/' . self::MARKER_FILE;
		if ( file_exists( $marker ) ) {
			return true;
		}

		if ( self::is_protected_path( $root ) ) {
			return false;
		}

		if ( ! $created && ! self::holds_only_known_entries( $root ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- Bootstrap marker file; WP_Filesystem may not be initialized.
		return false !== @file_put_contents( $marker, "Data Machine private files root.\n" );
	}

	/**
	 * Whether Data Machine owns a private root and may remove it recursively.
	 *
	 * @param string $root Private root directory (site or network level).
	 */
	public static function is_owned( string $root ): bool {
		$root = PrivateFilesBackend::normalize( self::resolve( $root ) );
		if ( '' === $root || self::is_protected_path( $root ) ) {
			return false;
		}

		if ( self::is_marked_or_default( $root ) ) {
			return true;
		}

		// Subsite roots nest under `<network root>/sites/<blog_id>`.
		$parent = dirname( $root );
		if ( ctype_digit( basename( $root ) ) && 'sites' === basename( $parent ) ) {
			$network = dirname( $parent );
			return ! self::is_protected_path( $network ) && self::is_marked_or_default( $network );
		}

		return false;
	}

	/**
	 * Whether a path is, or contains, a directory that must never be removed.
	 *
	 * @param string $path Absolute path.
	 */
	public static function is_protected_path( string $path ): bool {
		$path = PrivateFilesBackend::normalize( self::resolve( $path ) );
		if ( '' === $path || '/' === $path || 1 === preg_match( '#^[A-Za-z]:/?$#', $path ) ) {
			return true;
		}

		// Any user's home directory (`/home/<user>`, `/Users/<user>`).
		if ( in_array( dirname( $path ), array( '/home', '/Users', '/var/home' ), true ) ) {
			return true;
		}

		foreach ( self::protected_paths() as $protected ) {
			if ( $path === $protected || str_starts_with( $protected . '/', $path . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Directories that must never be removed, nor any of their ancestors.
	 *
	 * @return string[] Normalized absolute paths.
	 */
	public static function protected_paths(): array {
		$paths = array( '/home', '/Users', '/root', '/var', '/srv', '/opt', '/tmp', '/usr', '/etc' );

		if ( defined( 'ABSPATH' ) ) {
			$paths[] = ABSPATH;
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$paths[] = WP_CONTENT_DIR;
		}
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$paths[] = WP_PLUGIN_DIR;
		}
		if ( function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir( null, false );
			if ( ! empty( $uploads['basedir'] ) ) {
				$paths[] = (string) $uploads['basedir'];
			}
		}
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared as a filesystem path only.
			$paths[] = wp_unslash( $_SERVER['DOCUMENT_ROOT'] );
		}

		$home = getenv( 'HOME' );
		if ( is_string( $home ) && '' !== $home ) {
			$paths[] = $home;
		}
		if ( function_exists( 'posix_getpwuid' ) && function_exists( 'posix_geteuid' ) ) {
			$info = posix_getpwuid( posix_geteuid() );
			if ( is_array( $info ) && ! empty( $info['dir'] ) ) {
				$paths[] = (string) $info['dir'];
			}
		}
		$paths[] = sys_get_temp_dir();

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filter directories Data Machine must never remove recursively.
			 *
			 * Ancestors of each path are protected as well.
			 *
			 * @param string[] $paths Absolute directory paths.
			 */
			$paths = (array) apply_filters( 'datamachine_private_root_protected_paths', $paths );
		}

		$normalized = array();
		foreach ( $paths as $candidate ) {
			$candidate = (string) $candidate;
			if ( '' === trim( $candidate ) ) {
				continue;
			}
			$normalized[] = PrivateFilesBackend::normalize( self::resolve( $candidate ) );
			$normalized[] = PrivateFilesBackend::normalize( $candidate );
		}

		return array_values( array_unique( array_filter( $normalized ) ) );
	}

	/**
	 * Marker present, or the default detected root name.
	 *
	 * @param string $root Normalized directory.
	 */
	private static function is_marked_or_default( string $root ): bool {
		if ( 1 === preg_match( self::DEFAULT_ROOT_PATTERN, basename( $root ) ) ) {
			return true;
		}

		return is_file( $root . '/' . self::MARKER_FILE );
	}

	/**
	 * Whether every top-level entry is one Data Machine writes.
	 *
	 * @param string $root Existing directory.
	 */
	private static function holds_only_known_entries( string $root ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable directories are simply not claimed.
		$entries = @scandir( $root );
		if ( false === $entries ) {
			return false;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || str_starts_with( $entry, '.datamachine-canary-' ) ) {
				continue;
			}
			if ( ! in_array( $entry, self::KNOWN_ENTRIES, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Resolve symlinks when the path exists.
	 *
	 * @param string $path Path.
	 */
	private static function resolve( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir.
		$real = @realpath( $path );
		return false === $real ? $path : str_replace( '\\', '/', $real );
	}
}
