<?php
/**
 * Which local files may be attached to outgoing email.
 *
 * Attachment paths come from ability input, so they are resolved with
 * realpath() (following symlinks) and must land inside an allowed
 * directory: the site uploads directory (which holds the public Data
 * Machine files repository) or the Data Machine private files root when it
 * is a real directory. Code, configuration and dot files are refused even
 * inside those directories.
 *
 * @package DataMachine\Core\Email
 */

namespace DataMachine\Core\Email;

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

		foreach ( self::allowed_directories() as $directory ) {
			if ( str_starts_with( $real, $directory . DIRECTORY_SEPARATOR ) ) {
				return $real;
			}
		}

		return $refused;
	}
}
