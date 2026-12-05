<?php
/**
 * Job storage writability preflight.
 *
 * CLI drain paths (worker run, drain, flows run) execute pipeline steps in the
 * current process. When that process runs as a different OS user than the web
 * server (for example a coding-agent user draining work that www-data cron
 * created with 0644/0755 modes), FileStorage cannot persist data packets and
 * every job it claims breaks. This preflight proves, cheaply and before any
 * work is claimed, that the running process can create and overwrite files in
 * the site's datamachine-files job storage.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

defined( 'ABSPATH' ) || exit;

class StorageWritabilityPreflight {

	/** Stable status reason / stop reason for unwritable storage. */
	public const REASON = 'storage_unwritable';

	/** Filter applied to the probe result (testing / platform overrides). */
	public const FILTER = 'datamachine_storage_writability_preflight';

	/** Maximum existing pipeline/flow directories sampled for writability. */
	private const MAX_SAMPLED_DIRECTORIES = 200;

	/**
	 * Run the preflight against the site's datamachine-files base directory.
	 *
	 * @param string|null $base_dir Optional base directory override.
	 * @return array{writable:bool,path:string,user:string,error:?string,message:?string,unwritable_paths:string[]}
	 */
	public static function check( ?string $base_dir = null ): array {
		$base_dir = null === $base_dir ? self::defaultBaseDir() : untrailingslashit( $base_dir );
		$result   = self::probe( $base_dir );

		$filtered = apply_filters( self::FILTER, $result, $base_dir );
		if ( is_array( $filtered ) ) {
			$result = array_merge( $result, $filtered );
		}

		$writable = (bool) ( $result['writable'] ?? false );
		$error    = $result['error'] ?? null;

		return array(
			'writable'         => $writable,
			'path'             => (string) ( $result['path'] ?? $base_dir ),
			'user'             => (string) ( $result['user'] ?? self::runningUser() ),
			'error'            => null === $error ? null : (string) $error,
			'message'          => $writable ? null : self::message( $result ),
			'unwritable_paths' => array_values( array_map( 'strval', (array) ( $result['unwritable_paths'] ?? array() ) ) ),
		);
	}

	/**
	 * Run work only when job storage is writable.
	 *
	 * @param callable    $work     Work that claims and executes jobs.
	 * @param string|null $base_dir Optional base directory override.
	 * @return array{refused:bool,preflight:array,result:mixed}
	 */
	public static function guard( callable $work, ?string $base_dir = null ): array {
		$preflight = self::check( $base_dir );
		if ( ! $preflight['writable'] ) {
			do_action(
				'datamachine_log',
				'error',
				'Refusing to claim work: job storage is not writable by this process',
				array(
					'path'             => $preflight['path'],
					'user'             => $preflight['user'],
					'error'            => $preflight['error'],
					'unwritable_paths' => $preflight['unwritable_paths'],
				)
			);

			return array(
				'refused'   => true,
				'preflight' => $preflight,
				'result'    => null,
			);
		}

		return array(
			'refused'   => false,
			'preflight' => $preflight,
			'result'    => $work(),
		);
	}

	/**
	 * Resolve the datamachine-files base directory for the current site.
	 */
	public static function defaultBaseDir(): string {
		$upload_dir = wp_upload_dir( null, false );
		return trailingslashit( (string) $upload_dir['basedir'] ) . 'datamachine-files';
	}

	/**
	 * Resolve the OS user running this process.
	 */
	public static function runningUser(): string {
		if ( function_exists( 'posix_geteuid' ) && function_exists( 'posix_getpwuid' ) ) {
			$info = posix_getpwuid( posix_geteuid() );
			if ( is_array( $info ) && ! empty( $info['name'] ) ) {
				return (string) $info['name'];
			}
		}

		$user = get_current_user();
		return '' !== $user ? $user : 'unknown';
	}

	/**
	 * Probe create + overwrite + existing-directory writability.
	 *
	 * @return array{writable:bool,path:string,user:string,error:?string,message:?string,unwritable_paths:string[]}
	 */
	private static function probe( string $base_dir ): array {
		$result = array(
			'writable'         => false,
			'path'             => $base_dir,
			'user'             => self::runningUser(),
			'error'            => null,
			'message'          => null,
			'unwritable_paths' => array(),
		);

		if ( '' === $base_dir ) {
			$result['error'] = 'Unable to resolve the datamachine-files directory.';
			return $result;
		}

		if ( ! is_dir( $base_dir ) && ! wp_mkdir_p( $base_dir ) ) {
			$result['error'] = 'Cannot create job storage directory.';
			return $result;
		}

		if ( ! wp_is_writable( $base_dir ) ) {
			$result['error']              = 'Job storage directory is not writable.';
			$result['unwritable_paths'][] = $base_dir;
			return $result;
		}

		$fs = FilesystemHelper::get();
		if ( ! $fs ) {
			$result['error'] = 'WordPress filesystem API is unavailable.';
			return $result;
		}

		$probe_file = trailingslashit( $base_dir ) . '.datamachine-write-probe-' . getmypid() . '-' . wp_generate_password( 8, false );
		if ( ! $fs->put_contents( $probe_file, 'create' ) ) {
			$result['error'] = 'Cannot create files in job storage.';
			return $result;
		}

		$overwritten = $fs->put_contents( $probe_file, 'overwrite' ) && 'overwrite' === $fs->get_contents( $probe_file );
		$fs->delete( $probe_file );
		if ( ! $overwritten ) {
			$result['error'] = 'Cannot overwrite files in job storage.';
			return $result;
		}

		// Existing pipeline/flow directories created by another user (e.g. the
		// web server with 0755) block job directory creation even when the base
		// directory itself is writable.
		$unwritable = self::unwritableExistingDirectories( $base_dir );
		if ( ! empty( $unwritable ) ) {
			$result['error']            = 'Existing job storage directories are not writable.';
			$result['unwritable_paths'] = $unwritable;
			return $result;
		}

		$result['writable'] = true;
		return $result;
	}

	/**
	 * Sample existing pipeline-* and flow-* directories for writability.
	 *
	 * @return string[] Unwritable directories (capped sample).
	 */
	private static function unwritableExistingDirectories( string $base_dir ): array {
		$unwritable = array();
		$sampled    = array();
		$pipelines  = glob( trailingslashit( $base_dir ) . 'pipeline-*', GLOB_ONLYDIR );

		foreach ( is_array( $pipelines ) ? $pipelines : array() as $pipeline_dir ) {
			if ( count( $sampled ) >= self::MAX_SAMPLED_DIRECTORIES ) {
				break;
			}
			$sampled[] = $pipeline_dir;
			if ( ! wp_is_writable( $pipeline_dir ) ) {
				$unwritable[] = $pipeline_dir;
				continue;
			}

			$flows = glob( trailingslashit( $pipeline_dir ) . 'flow-*', GLOB_ONLYDIR );
			foreach ( is_array( $flows ) ? $flows : array() as $flow_dir ) {
				if ( count( $sampled ) >= self::MAX_SAMPLED_DIRECTORIES ) {
					break 2;
				}
				$sampled[] = $flow_dir;
				if ( ! wp_is_writable( $flow_dir ) ) {
					$unwritable[] = $flow_dir;
				}
			}
		}

		return array_slice( $unwritable, 0, 10 );
	}

	/**
	 * Build the operator-facing refusal message.
	 *
	 * @param array $result Probe result.
	 */
	private static function message( array $result ): string {
		$paths = (array) ( $result['unwritable_paths'] ?? array() );
		$path  = ! empty( $paths ) ? (string) reset( $paths ) : (string) ( $result['path'] ?? '' );

		return sprintf(
			'Data Machine job storage is not writable by the running process (user: %1$s, path: %2$s): %3$s Refusing to claim work. Run this command as the web server / file-owner user (for example: sudo -u www-data wp ...).',
			(string) ( $result['user'] ?? 'unknown' ),
			$path,
			(string) ( $result['error'] ?? 'unknown error' )
		);
	}
}
