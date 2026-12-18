<?php
/**
 * Remote file download operations using WordPress native functions.
 *
 * Replaces manual wp_remote_get() + file_put_contents() with WordPress's
 * download_url() function for better integration and automatic temp file handling.
 *
 * Every download is type-checked before it is written into the repository:
 * the stored extension must be an allowed media type that matches the
 * downloaded content ({@see self::validate_file_type()}). Script and markup
 * extensions are never stored.
 *
 * @package DataMachine\Core\FilesRepository
 * @since 0.2.1
 */

namespace DataMachine\Core\FilesRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RemoteFileDownloader {

	/**
	 * Extensions that are never written into the repository, whatever the
	 * allowed-mime filter says.
	 */
	public const BLOCKED_EXTENSIONS = array(
		'php',
		'php2',
		'php3',
		'php4',
		'php5',
		'php6',
		'php7',
		'php8',
		'phtml',
		'pht',
		'phar',
		'phps',
		'html',
		'htm',
		'shtml',
		'xhtml',
		'xht',
		'svg',
		'svgz',
		'xml',
		'js',
		'mjs',
		'cgi',
		'pl',
		'py',
		'sh',
		'asp',
		'aspx',
		'jsp',
		'swf',
		'exe',
		'htaccess',
	);

	/**
	 * Directory manager instance
	 *
	 * @var DirectoryManager
	 */
	private $directory_manager;

	/**
	 * File storage instance
	 *
	 * @var FileStorage
	 */
	private $file_storage;

	public function __construct() {
		$this->directory_manager = new DirectoryManager();
		$this->file_storage      = new FileStorage();
	}

	/**
	 * Download and store remote file using WordPress native download_url()
	 *
	 * @param string $url Remote file URL
	 * @param string $filename Desired filename
	 * @param array  $context Context array with pipeline/flow metadata
	 * @param array  $options Additional options (timeout)
	 * @return array|null File information on success, null on failure
	 */
	public function download_remote_file( string $url, string $filename, array $context, array $options = array() ): ?array {
		if ( empty( $url ) || empty( $filename ) ) {
			do_action(
				'datamachine_log',
				'error',
				'RemoteFileDownloader: Missing required parameters.',
				array(
					'has_url'      => ! empty( $url ),
					'has_filename' => ! empty( $filename ),
				)
			);
			return null;
		}

		$timeout = $options['timeout'] ?? 30;

		// Ensure directory exists
		$directory = $this->directory_manager->get_files_directory_for_context( $context );

		if ( ! $this->directory_manager->ensure_directory_exists( $directory ) ) {
			return null;
		}

		// Use WordPress native download function
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$temp_file = download_url( $url, $timeout );

		if ( is_wp_error( $temp_file ) ) {
			do_action(
				'datamachine_log',
				'error',
				'RemoteFileDownloader: Failed to download remote file.',
				array(
					'url'   => esc_url_raw( $url ),
					'error' => $temp_file->get_error_message(),
				)
			);
			return null;
		}

		$validated = self::validate_file_type( $temp_file, sanitize_file_name( $filename ) );
		if ( is_wp_error( $validated ) ) {
			wp_delete_file( $temp_file );
			do_action(
				'datamachine_log',
				'error',
				'RemoteFileDownloader: Downloaded file type is not allowed.',
				array(
					'url'   => esc_url_raw( $url ),
					'error' => $validated->get_error_message(),
				)
			);
			return null;
		}

		// Move to final destination
		$safe_filename = $validated['filename'];
		$destination   = "{$directory}/{$safe_filename}";
		$this->directory_manager->protect_public_root();

		$fs = FilesystemHelper::get();
		if ( ! $fs ) {
			wp_delete_file( $temp_file );
			do_action(
				'datamachine_log',
				'error',
				'RemoteFileDownloader: Filesystem not available.',
				array(
					'url' => esc_url_raw( $url ),
				)
			);
			return null;
		}

		$copied = $fs->copy( $temp_file, $destination, true );

		if ( ! $copied ) {
			wp_delete_file( $temp_file );
			do_action(
				'datamachine_log',
				'error',
				'RemoteFileDownloader: Failed to move downloaded file.',
				array(
					'url'         => esc_url_raw( $url ),
					'destination' => $destination,
				)
			);
			return null;
		}

		wp_delete_file( $temp_file );

		// Generate public URL using FileStorage utility
		$file_url = $this->file_storage->get_public_url( $destination );

		return array(
			'path'       => $destination,
			'filename'   => $safe_filename,
			'size'       => filesize( $destination ),
			'url'        => $file_url,
			'source_url' => $url,
			'mime_type'  => $validated['type'],
		);
	}

	/**
	 * Media types a download may be stored as.
	 *
	 * Images, video, audio and PDF from core's mime map, minus anything with
	 * a blocked extension or a script/markup type. Filterable through
	 * `datamachine_remote_file_allowed_mimes`; blocked extensions are removed
	 * again after the filter.
	 *
	 * @return array<string,string> Extension pattern => mime type.
	 */
	public static function allowed_mime_types(): array {
		$mimes = array();
		foreach ( wp_get_mime_types() as $extensions => $mime ) {
			if ( preg_match( '#^(image|video|audio)/#', $mime ) || 'application/pdf' === $mime ) {
				$mimes[ $extensions ] = $mime;
			}
		}

		/**
		 * Filter the media types remote downloads may be stored as.
		 *
		 * @param array<string,string> $mimes Extension pattern => mime type.
		 */
		$mimes = apply_filters( 'datamachine_remote_file_allowed_mimes', $mimes );

		$allowed = array();
		foreach ( (array) $mimes as $extensions => $mime ) {
			$list = explode( '|', strtolower( (string) $extensions ) );
			if ( array_intersect( $list, self::BLOCKED_EXTENSIONS ) || preg_match( '#(html|xml|svg|javascript|ecmascript|php|x-sh|x-httpd)#i', (string) $mime ) ) {
				continue;
			}
			$allowed[ $extensions ] = (string) $mime;
		}

		return $allowed;
	}

	/**
	 * Validate a downloaded file and choose the filename it may be stored as.
	 *
	 * The filename extension must be an allowed media type and must match
	 * the file content (core's wp_check_filetype_and_ext(), which also
	 * corrects image extensions to the real image type). A filename without
	 * an extension gets one from the sniffed image type. Anything else is
	 * refused.
	 *
	 * @param string $file     Path to the downloaded file.
	 * @param string $filename Sanitized desired filename.
	 * @return array{filename:string,type:string}|\WP_Error
	 */
	public static function validate_file_type( string $file, string $filename ) {
		$mimes     = self::allowed_mime_types();
		$filename  = ltrim( $filename, '.' );
		$extension = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );

		if ( '' === $filename ) {
			return new \WP_Error( 'remote_file_name_invalid', 'Downloaded file has no usable name.' );
		}

		if ( '' === $extension ) {
			$real_mime = function_exists( 'wp_get_image_mime' ) ? wp_get_image_mime( $file ) : false;
			$extension = is_string( $real_mime ) ? self::extension_for_mime( $real_mime, $mimes ) : '';
			if ( '' === $extension ) {
				return new \WP_Error( 'remote_file_type_unknown', 'Downloaded file is not a recognized media type.' );
			}
			$filename .= '.' . $extension;
		}

		$check = wp_check_filetype_and_ext( $file, $filename, $mimes );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			$known = wp_check_filetype( $filename, $mimes );
			return empty( $known['ext'] )
				? new \WP_Error( 'remote_file_extension_not_allowed', sprintf( 'Files with the .%s extension cannot be stored.', $extension ) )
				: new \WP_Error( 'remote_file_type_mismatch', 'Downloaded content does not match its file type.' );
		}

		$final     = ! empty( $check['proper_filename'] ) ? (string) $check['proper_filename'] : $filename;
		$final_ext = strtolower( (string) pathinfo( $final, PATHINFO_EXTENSION ) );
		if ( '' === $final_ext || in_array( $final_ext, self::BLOCKED_EXTENSIONS, true ) ) {
			return new \WP_Error( 'remote_file_extension_not_allowed', 'Downloaded file type cannot be stored.' );
		}
		// Only the final extension may carry a type (no "name.php.gif").
		$stem  = trim( str_replace( '.', '-', (string) pathinfo( $final, PATHINFO_FILENAME ) ), '-' );
		$final = ( '' !== $stem ? $stem : 'file' ) . '.' . $final_ext;

		return array(
			'filename' => $final,
			'type'     => (string) $check['type'],
		);
	}

	/**
	 * First allowed extension for a mime type.
	 *
	 * @param string               $mime  Mime type.
	 * @param array<string,string> $mimes Allowed mimes.
	 * @return string Extension, or empty string.
	 */
	private static function extension_for_mime( string $mime, array $mimes ): string {
		foreach ( $mimes as $extensions => $candidate ) {
			if ( $candidate === $mime ) {
				return explode( '|', (string) $extensions )[0];
			}
		}
		return '';
	}
}
