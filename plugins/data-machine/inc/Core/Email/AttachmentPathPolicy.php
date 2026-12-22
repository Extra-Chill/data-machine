<?php
/**
 * Which local files may be attached to outgoing email.
 *
 * Attachment paths come from ability input, so they are resolved with
 * realpath() (following symlinks) and must land inside an allowed
 * directory: the site uploads directory (which holds the public Data
 * Machine files repository) or the Data Machine private files root when it
 * is a real directory. Code, configuration and dot files, and agent and user
 * memory, are refused even inside those directories.
 *
 * Paths chosen by a model are narrowed further to the current job's files
 * with resolve_for_job().
 *
 * @package DataMachine\Core\Email
 */

namespace DataMachine\Core\Email;

use DataMachine\Core\EngineData;
use DataMachine\Core\FilesRepository\DirectoryManager;

defined( 'ABSPATH' ) || exit;

final class AttachmentPathPolicy {

	/**
	 * Extensions that are never attached.
	 */
	private const BLOCKED_EXTENSIONS = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps', 'ini', 'env', 'htaccess', 'htpasswd', 'sql', 'sqlite', 'key', 'pem' );

	/**
	 * Real paths of the directories attachments may come from.
	 *
	 * @return string[] Absolute directory paths without trailing slash.
	 */
	public static function allowed_directories(): array {
		$directories = array();

		if ( function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir( null, false );
			if ( ! empty( $uploads['basedir'] ) ) {
				$directories[] = (string) $uploads['basedir'];
			}
		}

		try {
			$private = ( new DirectoryManager() )->get_private_base_directory();
			if ( '' !== $private && false === strpos( $private, '://' ) ) {
				$directories[] = $private;
			}
		} catch ( \Throwable $error ) {
			unset( $error );
		}

		/**
		 * Filter the directories local email attachments may be read from.
		 *
		 * Paths are resolved with realpath(); files must resolve inside one
		 * of these directories.
		 *
		 * @param string[] $directories Absolute directory paths.
		 */
		/** @var mixed[] $directories Filter output is untrusted. */
		$directories = (array) apply_filters( 'datamachine_email_attachment_allowed_directories', $directories );

		$resolved = array();
		foreach ( $directories as $directory ) {
			if ( ! is_string( $directory ) || '' === $directory || false !== strpos( $directory, '://' ) ) {
				continue;
			}
			$real = realpath( $directory );
			if ( false !== $real && is_dir( $real ) ) {
				$resolved[] = rtrim( $real, '/\\' );
			}
		}

		return array_values( array_unique( $resolved ) );
	}

	/**
	 * Resolve an attachment path, or refuse it.
	 *
	 * Missing files and files outside the allowed directories get the same
	 * error so the check does not reveal whether a path exists.
	 *
	 * @param mixed $path Candidate path.
	 * @return string|\WP_Error Real path on success.
	 */
	public static function resolve( $path ) {
		$refused = new \WP_Error( 'email_attachment_not_allowed', 'Attachment is not available. Attach files from the uploads or Data Machine files directories.', array( 'status' => 403 ) );

		if ( ! is_string( $path ) || '' === trim( $path ) || false !== strpos( $path, "\0" ) || preg_match( '#^[a-z][a-z0-9+.-]*://#i', $path ) ) {
			return $refused;
		}

		$real = realpath( $path );
		if ( false === $real || ! is_file( $real ) || ! is_readable( $real ) ) {
			return $refused;
		}

		$basename  = strtolower( basename( $real ) );
		$extension = strtolower( (string) pathinfo( $real, PATHINFO_EXTENSION ) );
		if ( str_starts_with( $basename, '.' ) || str_starts_with( $basename, 'wp-config' ) || in_array( $extension, self::BLOCKED_EXTENSIONS, true ) ) {
			return $refused;
		}

		if ( self::is_memory_file( $real ) ) {
			return $refused;
		}

		foreach ( self::allowed_directories() as $directory ) {
			if ( str_starts_with( $real, $directory . DIRECTORY_SEPARATOR ) ) {
				return $real;
			}
		}

		return $refused;
	}

	/**
	 * Resolve an attachment path a model chose, or refuse it.
	 *
	 * On top of resolve(), the file must belong to the job: a media file the
	 * engine recorded, a file fetched into one of the job's packets, or a file
	 * in the directories the files repository assigns to the job.
	 *
	 * @param mixed      $path    Candidate path.
	 * @param int        $job_id  Current job ID.
	 * @param EngineData $engine  Current job's engine data.
	 * @param array      $packets Current job's data packets.
	 * @return string|\WP_Error Real path on success.
	 */
	public static function resolve_for_job( $path, int $job_id, EngineData $engine, array $packets = array() ) {
		$real = self::resolve( $path );
		if ( is_wp_error( $real ) ) {
			return $real;
		}

		$files = array( $engine->get( 'image_file_path' ), $engine->get( 'video_file_path' ) );
		foreach ( $packets as $packet ) {
			if ( is_array( $packet ) && 'fetch' === ( $packet['type'] ?? '' ) ) {
				$files[] = $packet['data']['file_info']['file_path'] ?? null;
			}
		}
		foreach ( $files as $file ) {
			if ( is_string( $file ) && '' !== $file && realpath( $file ) === $real ) {
				return $real;
			}
		}

		foreach ( self::job_directories( $job_id, $engine->getJobContext() ) as $directory ) {
			$directory = realpath( $directory );
			if ( false !== $directory && str_starts_with( $real, $directory . DIRECTORY_SEPARATOR ) ) {
				return $real;
			}
		}

		return new \WP_Error( 'email_attachment_not_allowed', 'Attachment is not available. Attach files that belong to the current job.', array( 'status' => 403 ) );
	}

	/**
	 * Directories holding a job's files.
	 *
	 * @param int   $job_id  Job ID.
	 * @param array $context Job context with pipeline_id and flow_id.
	 * @return string[]
	 */
	private static function job_directories( int $job_id, array $context ): array {
		$directories = array();
		if ( $job_id > 0 ) {
			$manager     = new DirectoryManager();
			$pipeline_id = $context['pipeline_id'] ?? null;
			$flow_id     = $context['flow_id'] ?? null;

			$directories[] = $manager->get_standalone_files_directory( $job_id );
			$directories[] = $manager->get_job_artifacts_directory() . '/' . $job_id;
			// Direct runs share one non-numeric flow, so only real flows map to
			// a files directory of their own.
			if ( is_numeric( $pipeline_id ) && is_numeric( $flow_id ) && (int) $pipeline_id > 0 && (int) $flow_id > 0 ) {
				$directories[] = $manager->get_flow_files_directory( (int) $pipeline_id, (int) $flow_id );
				$directories[] = $manager->get_job_directory( (int) $pipeline_id, (int) $flow_id, $job_id );
			}
		}

		/**
		 * Filter the directories a model may attach files from.
		 *
		 * Files must still pass the general attachment policy.
		 *
		 * @param string[] $directories Absolute directory paths.
		 * @param int      $job_id      Current job ID.
		 */
		$directories = (array) apply_filters( 'datamachine_email_job_attachment_directories', $directories, $job_id );

		return array_values( array_filter( array_filter( $directories, 'is_string' ), static fn( string $directory ): bool => '' !== $directory && ! str_contains( $directory, '://' ) ) );
	}

	/**
	 * Whether a real path is inside agent or user memory.
	 *
	 * @param string $real Real file path.
	 */
	private static function is_memory_file( string $real ): bool {
		$manager = new DirectoryManager();
		foreach ( array( 'get_private_base_directory', 'get_network_base_directory', 'get_legacy_private_directory' ) as $method ) {
			if ( ! method_exists( $manager, $method ) ) {
				continue;
			}
			try {
				$root = $manager->$method();
			} catch ( \Throwable $error ) {
				unset( $error );
				continue;
			}
			$root = is_string( $root ) && '' !== $root && ! str_contains( $root, '://' ) ? realpath( $root ) : false;
			if ( false === $root || 0 !== stripos( $real, $root . DIRECTORY_SEPARATOR ) ) {
				continue;
			}
			// Subsite roots live under `sites/<id>` of the network root.
			$relative = str_replace( '\\', '/', substr( $real, strlen( $root ) + 1 ) );
			if ( preg_match( '#^(?:sites/\d+/)?(?:agents|users)/#i', $relative ) ) {
				return true;
			}
		}

		return false;
	}
}
