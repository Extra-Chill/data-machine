<?php
/**
 * Chooses where Data Machine private files live.
 *
 * Private data must not be reachable over HTTP on any host, with no host
 * configuration. Resolution order:
 *
 * 1. `DATAMACHINE_PRIVATE_FILES_DIR` (type `configured`).
 * 2. A writable directory outside every web root (type `directory`), detected
 *    once and remembered in a network option. Candidates are siblings of the
 *    WordPress install (`dirname( ABSPATH )`, then one level higher); one is
 *    only accepted when it is not under `$_SERVER['DOCUMENT_ROOT']`, ABSPATH,
 *    WP_CONTENT_DIR or the uploads directory.
 * 3. Otherwise the database (type `database`): the private root becomes the
 *    `dmprivate://` stream wrapper backed by {@see PrivateFilesTable}.
 *
 * A directory that the canary self-check ({@see PrivateFilesHealth}) fetched
 * over HTTP is recorded as exposed and never used again; resolution moves on
 * to the next candidate or the database, and PrivateFilesMigration drains
 * the exposed directory into the new root.
 *
 * Public job media (pipeline-*, standalone) is not affected and stays under
 * `uploads/datamachine-files/`.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

defined( 'ABSPATH' ) || exit;

class PrivateFilesBackend {

	public const TYPE_CONFIGURED = 'configured';
	public const TYPE_DIRECTORY  = 'directory';
	public const TYPE_DATABASE   = 'database';

	/** Network option remembering the detected backend. */
	public const BACKEND_OPTION = 'datamachine_private_files_backend';

	/** Network option listing private roots that were found web-served. */
	public const EXPOSED_OPTION = 'datamachine_private_files_exposed';

	/**
	 * Request-local resolved backend.
	 *
	 * @var array{type:string,path:string}|null
	 */
	private static ?array $resolved = null;

	/**
	 * Resolve the active backend for the network.
	 *
	 * @return array{type:string,path:string} `path` is the network-level root
	 *         for directory backends (subsites nest under `sites/<id>`), '' for
	 *         the database.
	 */
	public static function resolve(): array {
		if ( null !== self::$resolved ) {
			return self::$resolved;
		}

		$exposed  = self::exposed_paths();
		$backend  = self::detect( $exposed );
		$filtered = apply_filters( 'datamachine_private_files_backend', $backend );
		if ( is_array( $filtered ) && isset( $filtered['type'] ) ) {
			$backend = array(
				'type' => (string) $filtered['type'],
				'path' => rtrim( (string) ( $filtered['path'] ?? '' ), '/\\' ),
			);
		}

		if ( self::TYPE_DATABASE !== $backend['type'] && ( '' === $backend['path'] || in_array( self::normalize( $backend['path'] ), $exposed, true ) ) ) {
			$backend = self::database();
		}

		self::$resolved = $backend;
		return $backend;
	}

	/** Whether private files currently live in the database. */
	public static function uses_database(): bool {
		return self::TYPE_DATABASE === self::resolve()['type'];
	}

	/**
	 * Short fingerprint of the active backend, used to re-run the migration
	 * whenever the backend changes.
	 */
	public static function fingerprint(): string {
		$backend = self::resolve();
		return substr( md5( $backend['type'] . '|' . self::normalize( $backend['path'] ) ), 0, 12 );
	}

	/**
	 * Record a private root as web-served so it is never used again.
	 *
	 * @param string $path Network-level directory root.
	 */
	public static function mark_exposed( string $path ): void {
		$path = self::normalize( $path );
		if ( '' === $path ) {
			return;
		}

		$exposed = self::exposed_paths();
		if ( ! in_array( $path, $exposed, true ) ) {
			$exposed[] = $path;
			update_site_option( self::EXPOSED_OPTION, $exposed );
		}

		$stored = get_site_option( self::BACKEND_OPTION, array() );
		if ( is_array( $stored ) && self::normalize( (string) ( $stored['path'] ?? '' ) ) === $path ) {
			delete_site_option( self::BACKEND_OPTION );
		}

		self::reset();
	}

	/** @return string[] Normalized paths recorded as web-served. */
	public static function exposed_paths(): array {
		$stored = get_site_option( self::EXPOSED_OPTION, array() );
		return is_array( $stored ) ? array_values( array_filter( array_map( array( self::class, 'normalize' ), $stored ) ) ) : array();
	}

	/** Reset request-local caches. */
	public static function reset(): void {
		self::$resolved = null;
	}

	/**
	 * Whether a path sits outside every directory the web server may serve.
	 *
	 * @param string $path Absolute path (need not exist yet).
	 */
	public static function is_outside_web_roots( string $path ): bool {
		$path = self::normalize( self::real_or_self( $path ) );
		if ( '' === $path ) {
			return false;
		}

		foreach ( self::web_roots() as $root ) {
			if ( '/' === $root || $path === $root || str_starts_with( $path . '/', $root . '/' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Directories the web server may serve, normalized and resolved.
	 *
	 * @return string[]
	 */
	public static function web_roots(): array {
		$roots = array();

		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		if ( '' !== $document_root ) {
			$roots[] = $document_root;
		}

		$roots[] = ABSPATH;
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}

		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['basedir'] ) ) {
			$roots[] = (string) $uploads['basedir'];
		}

		// WordPress in its own subdirectory: the document root is its parent.
		if ( self::url_path( site_url( '/' ) ) !== self::url_path( home_url( '/' ) ) ) {
			$roots[] = dirname( rtrim( ABSPATH, '/\\' ) );
		}

		/**
		 * Filter the directories treated as web-served when choosing a private root.
		 *
		 * @param string[] $roots Absolute directory paths.
		 */
		$roots = (array) apply_filters( 'datamachine_private_files_web_roots', $roots );

		$normalized = array();
		foreach ( $roots as $root ) {
			$root = self::normalize( self::real_or_self( (string) $root ) );
			// Keep "/" (WordPress installed at the filesystem root): it means
			// every path is web-served, not that none is.
			if ( '' !== $root ) {
				$normalized[] = $root;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Candidate directories outside the web root, in preference order.
	 *
	 * @return string[]
	 */
	public static function candidates(): array {
		$install    = rtrim( ABSPATH, '/\\' );
		$suffix     = 'datamachine-private-' . substr( sha1( $install . '|' . self::table_prefix() ), 0, 12 );
		$candidates = array(
			dirname( $install ) . '/' . $suffix,
			dirname( $install, 2 ) . '/' . $suffix,
		);

		/**
		 * Filter candidate private-root directories (absolute paths).
		 *
		 * Each candidate is still checked against the web roots and for
		 * writability before it is used.
		 *
		 * @param string[] $candidates Absolute directory paths.
		 */
		$candidates = (array) apply_filters( 'datamachine_private_files_dir_candidates', $candidates );

		return array_values( array_unique( array_filter( array_map( 'strval', $candidates ) ) ) );
	}

	/**
	 * Detect the backend before filters.
	 *
	 * @param string[] $exposed Paths known to be web-served.
	 * @return array{type:string,path:string}
	 */
	private static function detect( array $exposed ): array {
		$configured = defined( DirectoryManager::PRIVATE_DIR_CONSTANT ) ? trim( (string) constant( DirectoryManager::PRIVATE_DIR_CONSTANT ) ) : '';
		if ( '' !== $configured ) {
			return array(
				'type' => self::TYPE_CONFIGURED,
				'path' => rtrim( $configured, '/\\' ),
			);
		}

		$stored = get_site_option( self::BACKEND_OPTION, array() );
		if ( is_array( $stored ) && self::TYPE_DIRECTORY === ( $stored['type'] ?? '' ) ) {
			$path = (string) ( $stored['path'] ?? '' );
			if ( '' !== $path && ! self::is_outside_web_roots( $path ) ) {
				// Detected from a context without DOCUMENT_ROOT (CLI) but a web
				// request shows it is served: drain it and never use it again.
				$exposed[] = self::normalize( $path );
				update_site_option( self::EXPOSED_OPTION, array_values( array_unique( $exposed ) ) );
			} elseif ( '' !== $path && ! in_array( self::normalize( $path ), $exposed, true ) ) {
				// Keep a stored directory even when this process can't write it
				// (a CLI user versus the web user). Falling through would store
				// the database backend and silently split memory across two
				// backends; a permission error is the honest failure.
				return array(
					'type' => self::TYPE_DIRECTORY,
					'path' => $path,
				);
			}
		} elseif ( is_array( $stored ) && self::TYPE_DATABASE === ( $stored['type'] ?? '' ) ) {
			return self::database();
		}

		foreach ( self::candidates() as $candidate ) {
			$candidate = rtrim( $candidate, '/\\' );
			if ( self::is_usable_directory( $candidate, $exposed, true ) ) {
				$backend = array(
					'type' => self::TYPE_DIRECTORY,
					'path' => $candidate,
				);
				update_site_option( self::BACKEND_OPTION, $backend );
				return $backend;
			}
		}

		$backend = self::database();
		update_site_option( self::BACKEND_OPTION, $backend );
		return $backend;
	}

	/**
	 * Whether a directory can hold private files.
	 *
	 * @param string   $path    Candidate directory.
	 * @param string[] $exposed Paths known to be web-served.
	 * @param bool     $create  Whether to create it when missing.
	 */
	private static function is_usable_directory( string $path, array $exposed, bool $create = false ): bool {
		if ( '' === $path || in_array( self::normalize( $path ), $exposed, true ) || ! self::is_outside_web_roots( $path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid the probe; that just rejects the candidate.
		if ( ! @is_dir( $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Same as above.
			if ( ! $create || ! @mkdir( $path, 02770, true ) ) {
				return false;
			}
			self::hand_to_web_user( $path );
			PrivateRootOwnership::claim( $path, true );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Same as above.
		return @is_writable( $path ) && self::web_user_can_write( $path );
	}

	/**
	 * Owner uid/gid of the uploads directory, which the web server writes.
	 *
	 * @return array{uid:int,gid:int}|null Null when it can't be determined.
	 */
	public static function web_user(): ?array {
		$uploads = wp_upload_dir( null, false );
		$basedir = (string) $uploads['basedir'];
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid the probe.
		$uid = '' !== $basedir ? @fileowner( $basedir ) : false;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Same as above.
		$gid = '' !== $basedir ? @filegroup( $basedir ) : false;
		if ( ! is_int( $uid ) || ! is_int( $gid ) ) {
			return null;
		}
		if ( function_exists( 'posix_getpwuid' ) ) {
			$info = posix_getpwuid( $uid );
			if ( is_array( $info ) ) {
				$gid = (int) $info['gid'];
			}
		}
		return array(
			'uid' => $uid,
			'gid' => $gid,
		);
	}

	/**
	 * Give a freshly created directory to the web user when running as root.
	 *
	 * A root CLI would otherwise create a root-owned 0770 directory the web
	 * server can never read, so every web request would lose its memory.
	 *
	 * @param string $path Directory just created.
	 */
	private static function hand_to_web_user( string $path ): void {
		if ( ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) {
			return;
		}
		$web = self::web_user();
		if ( null === $web || 0 === $web['uid'] ) {
			return;
		}
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chown,WordPress.WP.AlternativeFunctions.file_system_operations_chgrp,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best effort; web_user_can_write() decides.
		@chown( $path, $web['uid'] );
		@chgrp( $path, $web['gid'] );
		@chmod( $path, 02770 );
		// phpcs:enable
		clearstatcache( true, $path );
	}

	/**
	 * Whether the web server user can write a directory, not just this process.
	 *
	 * Detection may run in a CLI process as a different user. A directory only
	 * that user can write would hold private files the site itself can't read.
	 *
	 * @param string $path Directory.
	 */
	public static function web_user_can_write( string $path ): bool {
		$web = self::web_user();
		if ( null === $web ) {
			return true; // Can't tell (no uploads dir yet); fall back to this process's view.
		}
		if ( function_exists( 'posix_geteuid' ) && posix_geteuid() === $web['uid'] ) {
			return true;
		}
		clearstatcache( true, $path );
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid the probe.
		$owner = @fileowner( $path );
		$group = @filegroup( $path );
		$perms = @fileperms( $path );
		// phpcs:enable
		if ( ! is_int( $perms ) ) {
			return false;
		}
		if ( $owner === $web['uid'] ) {
			return ( $perms & 0300 ) === 0300;
		}
		return $group === $web['gid'] && ( $perms & 0030 ) === 0030;
	}

	/** @return array{type:string,path:string} */
	private static function database(): array {
		return array(
			'type' => self::TYPE_DATABASE,
			'path' => '',
		);
	}

	/**
	 * Resolve symlinks for the deepest existing ancestor of a path.
	 *
	 * @param string $path Absolute path.
	 */
	private static function real_or_self( string $path ): string {
		$raw  = str_replace( '\\', '/', $path );
		$path = rtrim( $raw, '/' );
		if ( '' === $path ) {
			return '' === $raw ? '' : '/';
		}

		$suffix = '';
		$cursor = $path;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir.
		while ( '' !== $cursor && ! @file_exists( $cursor ) ) {
			$parent = dirname( $cursor );
			if ( $parent === $cursor ) {
				break;
			}
			$suffix = '/' . basename( $cursor ) . $suffix;
			$cursor = $parent;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir.
		$real = @realpath( $cursor );
		return false === $real ? $path : rtrim( str_replace( '\\', '/', $real ), '/' ) . $suffix;
	}

	/**
	 * Normalize a path for comparison.
	 *
	 * @param mixed $path Path.
	 */
	public static function normalize( $path ): string {
		$path = str_replace( '\\', '/', (string) $path );
		return '/' === $path ? '/' : rtrim( $path, '/' );
	}

	/**
	 * Path component of a URL.
	 *
	 * @param string $url URL.
	 */
	private static function url_path( string $url ): string {
		return rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
	}

	/** Base table prefix, distinguishing installs that share a parent directory. */
	private static function table_prefix(): string {
		global $wpdb;
		return isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : '';
	}
}
