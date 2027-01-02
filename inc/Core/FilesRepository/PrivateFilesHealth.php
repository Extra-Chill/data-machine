<?php
/**
 * Canary self-check: is the private root reachable over HTTP?
 *
 * Writes a canary file into the active private root, maps the root to every
 * URL a web server could serve it from (ABSPATH, wp-content, uploads,
 * DOCUMENT_ROOT, and the install's parent when WordPress lives in a
 * subdirectory) and fetches the canary over loopback HTTP. The check
 * reports what it observed, never an assumption:
 *
 * - `database`  — private files live in the database; nothing to serve.
 * - `protected` — the canary was requested and not served.
 * - `unmapped`  — the root is outside every known web root, so no URL maps to it.
 * - `exposed`   — the canary was served. With $apply the root is recorded as
 *                 exposed, the backend falls back to the next safe directory
 *                 or the database, and the background `files.private-root`
 *                 migration is scheduled to drain the old root.
 *
 * - `unverified`— the root maps to a URL but loopback requests failed.
 *
 * The result also carries `migration_warning` when the last measurement shows
 * a large legacy tree that still has to move into the database backend, and
 * `database_warning` when the database backend already holds more than
 * DATABASE_VOLUME_BYTES of data packets and job artifacts.
 *
 * Runs on activation, once after each upgrade (cron), from Site Health and
 * from `wp datamachine system private-files`. An exposed or unverified result
 * raises an admin notice.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

use DataMachine\Core\Database\Migrations\MigrationRunner;

defined( 'ABSPATH' ) || exit;

class PrivateFilesHealth {

	/** Network option holding the last result. */
	public const RESULT_OPTION = 'datamachine_private_files_health';

	/** Cron hook for the post-upgrade check. */
	public const CRON_HOOK = 'datamachine_private_files_self_check';

	public const STATUS_DATABASE   = 'database';
	public const STATUS_PROTECTED  = 'protected';
	public const STATUS_UNMAPPED   = 'unmapped';
	public const STATUS_EXPOSED    = 'exposed';
	public const STATUS_UNVERIFIED = 'unverified';

	/** High-churn layers that belong on disk once they grow. */
	public const HIGH_VOLUME_LAYERS = array( 'data-packets', DirectoryManager::JOB_ARTIFACTS_DIR );

	/** Packet and artifact bytes in the database backend above which health warns (filterable). */
	public const DATABASE_VOLUME_BYTES = 268435456;

	/** Wire hooks. */
	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run_scheduled' ) );
		add_filter( 'site_status_tests', array( self::class, 'register_site_health_test' ) );
		add_action( 'admin_notices', array( self::class, 'render_admin_notice' ) );
		add_action( 'network_admin_notices', array( self::class, 'render_admin_notice' ) );
	}

	/**
	 * Schedule one check when the last result predates the current backend
	 * or plugin version (activation and upgrades).
	 */
	public static function maybe_schedule(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		$last = get_site_option( self::RESULT_OPTION, array() );
		if ( is_array( $last ) && ( $last['marker'] ?? '' ) === self::marker() ) {
			return;
		}

		wp_schedule_single_event( time(), self::CRON_HOOK );
	}

	/** Cron callback. */
	public static function run_scheduled(): void {
		// Background context: measuring the legacy tree here keeps the
		// sizing warning current before the migration moves it.
		PrivateFilesMigration::measure();
		self::check( true );
	}

	/**
	 * Warning when a large legacy tree still has to move into the database backend.
	 *
	 * Reads the last measurement only; never walks the tree.
	 */
	public static function migration_warning(): ?string {
		$sizing = PrivateFilesMigration::sizing();
		if ( null === $sizing || 0 === $sizing['files'] || ! PrivateFilesMigration::is_large_for_database( $sizing ) ) {
			return null;
		}

		return sprintf(
			'%1$d private files (%2$s) still have to move from public uploads into the database backend. Define DATAMACHINE_PRIVATE_FILES_DIR to a directory outside the web root to keep them on disk.',
			$sizing['files'],
			size_format( $sizing['bytes'] )
		);
	}

	/**
	 * Warning when the database backend holds a large volume of packets and artifacts.
	 *
	 * One aggregate query over the private files table; runs from the
	 * health check (cron, Site Health, CLI), never on page requests.
	 */
	public static function database_volume_warning(): ?string {
		if ( ! PrivateFilesBackend::uses_database() ) {
			return null;
		}

		/**
		 * Filter the packet and artifact bytes the database backend may hold before health warns.
		 *
		 * @param int $threshold Bytes.
		 */
		$threshold = (int) apply_filters( 'datamachine_private_files_database_volume_threshold', self::DATABASE_VOLUME_BYTES );
		$volume    = PrivateFilesBackendDrainMigration::remaining( null, self::HIGH_VOLUME_LAYERS );
		if ( $threshold <= 0 || $volume['bytes'] <= $threshold ) {
			return null;
		}

		return sprintf(
			'The database backend holds %1$s in %2$d data packet and job artifact files. Define DATAMACHINE_PRIVATE_FILES_DIR to a directory outside the web root; the files.private-backend-drain migration then moves them to disk.',
			size_format( $volume['bytes'] ),
			$volume['files']
		);
	}

	/**
	 * Run the canary check.
	 *
	 * @param bool $apply Whether to fall back and migrate when exposed.
	 * @return array{status:string,backend:string,checked_urls:int,served_urls:int,fell_back:bool,message:string,checked_at:int,status_after?:string,message_after?:string,new_backend?:string,marker?:string,migration_warning?:string,database_warning?:string}
	 */
	public static function check( bool $apply = true ): array {
		$backend = PrivateFilesBackend::resolve();
		$result  = self::probe( $backend );

		if ( self::STATUS_EXPOSED === $result['status'] && $apply ) {
			PrivateFilesBackend::mark_exposed( $backend['path'] );
			DirectoryManager::reset_private_base_cache();
			// The new backend changes the files.private-root marker; the
			// background migration drains the exposed root. Never inline.
			MigrationRunner::schedule();
			$after = PrivateFilesBackend::resolve();

			$result['fell_back']   = true;
			$result['new_backend'] = $after['type'];
			$result['message']     = sprintf(
				'The private files root was served over HTTP. Switched private files to the %s backend; a background migration moves the existing files.',
				$after['type']
			);

			// Report the state now in force, keeping the evidence of the exposure.
			$recheck                 = self::probe( $after );
			$result['status_after']  = $recheck['status'];
			$result['message_after'] = $recheck['message'];
			$result['served_urls']   = max( $result['served_urls'], $recheck['served_urls'] );
			$result['checked_urls'] += $recheck['checked_urls'];
		}

		$warning = self::migration_warning();
		if ( null !== $warning ) {
			$result['migration_warning'] = $warning;
		}

		$database_warning = self::database_volume_warning();
		if ( null !== $database_warning ) {
			$result['database_warning'] = $database_warning;
		}

		$result['marker'] = self::marker();
		update_site_option( self::RESULT_OPTION, $result );

		return $result;
	}

	/**
	 * Whether the last stored result needs operator attention.
	 *
	 * @return array<string,mixed>|null The stored result, or null when fine.
	 */
	public static function attention_needed(): ?array {
		$last = get_site_option( self::RESULT_OPTION, array() );
		if ( ! is_array( $last ) || empty( $last['status'] ) ) {
			return null;
		}

		$effective = (string) ( $last['status_after'] ?? $last['status'] );
		return in_array( $effective, array( self::STATUS_EXPOSED, self::STATUS_UNVERIFIED ), true ) || ! empty( $last['migration_warning'] ) || ! empty( $last['database_warning'] ) ? $last : null;
	}

	/** Admin notice for an exposed or unverifiable private root. */
	public static function render_admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$last = self::attention_needed();
		if ( null === $last ) {
			return;
		}

		$effective = (string) ( $last['status_after'] ?? $last['status'] );
		$message   = in_array( $effective, array( self::STATUS_EXPOSED, self::STATUS_UNVERIFIED ), true )
			? (string) ( $last['message_after'] ?? $last['message'] ?? '' )
			: '';
		$message   = trim( $message . ' ' . (string) ( $last['migration_warning'] ?? '' ) . ' ' . (string) ( $last['database_warning'] ?? '' ) );

		printf(
			'<div class="notice notice-%1$s"><p><strong>%2$s</strong> %3$s</p></div>',
			esc_attr( self::STATUS_EXPOSED === $effective ? 'error' : 'warning' ),
			esc_html__( 'Data Machine private files:', 'data-machine' ),
			esc_html( $message )
		);
	}

	/**
	 * Register the Site Health test.
	 *
	 * @param mixed $tests Site Health tests.
	 * @return array<string,mixed>
	 */
	public static function register_site_health_test( $tests ): array {
		$tests                                        = is_array( $tests ) ? $tests : array();
		$tests['direct']['datamachine_private_files'] = array(
			'label' => __( 'Data Machine private files are not web-served', 'data-machine' ),
			'test'  => array( self::class, 'site_health_test' ),
		);
		return $tests;
	}

	/** @return array<string,mixed> Site Health result. */
	public static function site_health_test(): array {
		$result    = self::check( true );
		$effective = (string) ( $result['status_after'] ?? $result['status'] );
		$status    = 'good';
		if ( self::STATUS_EXPOSED === $effective ) {
			$status = 'critical';
		} elseif ( self::STATUS_UNVERIFIED === $effective || ! empty( $result['fell_back'] ) || ! empty( $result['migration_warning'] ) || ! empty( $result['database_warning'] ) ) {
			$status = 'recommended';
		}
		$description = trim( (string) ( $result['message_after'] ?? $result['message'] ) . ' ' . (string) ( $result['migration_warning'] ?? '' ) . ' ' . (string) ( $result['database_warning'] ?? '' ) );

		return array(
			'label'       => 'good' === $status
				? __( 'Data Machine private files are not web-served', 'data-machine' )
				: __( 'Data Machine private files need attention', 'data-machine' ),
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'data-machine' ),
				'color' => 'good' === $status ? 'blue' : 'red',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'test'        => 'datamachine_private_files',
		);
	}

	/**
	 * Probe one backend.
	 *
	 * @param array{type:string,path:string} $backend Backend.
	 * @return array{status:string,backend:string,checked_urls:int,served_urls:int,fell_back:bool,message:string,checked_at:int,status_after?:string,message_after?:string,new_backend?:string,marker?:string}
	 */
	private static function probe( array $backend ): array {
		$result = array(
			'status'       => self::STATUS_DATABASE,
			'backend'      => $backend['type'],
			'checked_urls' => 0,
			'served_urls'  => 0,
			'fell_back'    => false,
			'message'      => 'Private files are stored in the database and cannot be fetched over HTTP.',
			'checked_at'   => time(),
		);

		if ( PrivateFilesBackend::TYPE_DATABASE === $backend['type'] ) {
			return $result;
		}

		$root = ( new DirectoryManager() )->get_private_base_directory();
		$urls = self::urls_for( $root );
		if ( array() === $urls ) {
			$result['status']  = self::STATUS_UNMAPPED;
			$result['message'] = 'The private files directory is outside every web root; no URL maps to it.';
			return $result;
		}

		$token  = wp_generate_password( 32, false, false );
		$name   = '.datamachine-canary-' . wp_generate_password( 12, false, false ) . '.txt';
		$canary = $root . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Short-lived canary file in the private root.
		if ( false === file_put_contents( $canary, $token ) ) {
			$result['status']  = self::STATUS_UNVERIFIED;
			$result['message'] = 'Could not write a canary file to the private files directory.';
			return $result;
		}

		$reachable = 0;
		try {
			foreach ( $urls as $url ) {
				++$result['checked_urls'];
				$response = wp_remote_get(
					$url . '/' . rawurlencode( $name ),
					array(
						'timeout'     => 5,
						'redirection' => 0,
						'sslverify'   => false,
						'headers'     => array( 'Cache-Control' => 'no-cache' ),
					)
				);
				if ( is_wp_error( $response ) ) {
					continue;
				}
				++$reachable;
				if ( 200 === (int) wp_remote_retrieve_response_code( $response ) && str_contains( (string) wp_remote_retrieve_body( $response ), $token ) ) {
					++$result['served_urls'];
				}
			}
		} finally {
			wp_delete_file( $canary );
		}

		if ( $result['served_urls'] > 0 ) {
			$result['status']  = self::STATUS_EXPOSED;
			$result['message'] = 'A canary file in the private files directory was served over HTTP.';
		} elseif ( 0 === $reachable ) {
			$result['status']  = self::STATUS_UNVERIFIED;
			$result['message'] = 'The private files directory maps to a web URL but loopback requests failed, so exposure could not be ruled out.';
		} else {
			$result['status']  = self::STATUS_PROTECTED;
			$result['message'] = 'A canary file in the private files directory was requested over HTTP and not served.';
		}

		return $result;
	}

	/**
	 * URLs a web server could serve a directory from.
	 *
	 * @param string $directory Absolute directory.
	 * @return string[] URLs without trailing slash.
	 */
	public static function urls_for( string $directory ): array {
		$directory = PrivateFilesBackend::normalize( wp_normalize_path( $directory ) );
		$uploads   = wp_upload_dir( null, false );
		$pairs     = array( array( ABSPATH, site_url( '/' ) ) );
		// WordPress in its own subdirectory: its parent is served at home_url().
		$site_path = rtrim( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ), '/' );
		$home_path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( $site_path !== $home_path && str_ends_with( $site_path, '/' . basename( rtrim( ABSPATH, '/\\' ) ) ) ) {
			$pairs[] = array( dirname( rtrim( ABSPATH, '/\\' ) ), home_url( '/' ) );
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$pairs[] = array( WP_CONTENT_DIR, content_url( '/' ) );
		}
		if ( ! empty( $uploads['basedir'] ) && ! empty( $uploads['baseurl'] ) ) {
			$pairs[] = array( $uploads['basedir'], $uploads['baseurl'] );
		}
		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		if ( '' !== $document_root ) {
			$home    = wp_parse_url( home_url( '/' ) );
			$pairs[] = array( $document_root, ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? 'localhost' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . '/' );
		}

		$urls = array();
		foreach ( $pairs as $pair ) {
			$base = PrivateFilesBackend::normalize( wp_normalize_path( (string) $pair[0] ) );
			if ( '' === $base || '/' === $base || ( $directory !== $base && ! str_starts_with( $directory . '/', $base . '/' ) ) ) {
				continue;
			}
			$relative = ltrim( substr( $directory, strlen( $base ) ), '/' );
			$segments = '' === $relative ? array() : array_map( 'rawurlencode', explode( '/', $relative ) );
			$urls[]   = rtrim( rtrim( (string) $pair[1], '/' ) . '/' . implode( '/', $segments ), '/' );
		}

		return array_values( array_unique( $urls ) );
	}

	/** Marker tying a stored result to the backend and plugin version. */
	private static function marker(): string {
		return ( defined( 'DATAMACHINE_VERSION' ) ? DATAMACHINE_VERSION : '' ) . ':' . PrivateFilesBackend::fingerprint();
	}
}
