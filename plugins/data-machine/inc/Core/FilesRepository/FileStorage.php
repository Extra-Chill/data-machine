<?php
/**
 * Local file storage operations for Data Machine.
 *
 * Handles file CRUD operations, data packet persistence, and public URL generation.
 * All methods use WordPress native functions (wp_delete_file, wp_json_encode, sanitize_file_name).
 *
 * @package DataMachine\Core\FilesRepository
 * @since 0.2.1
 */

namespace DataMachine\Core\FilesRepository;

use DataMachine\Core\DataPacketStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FileStorage {

	/**
	 * Repository directory name
	 */
	private const REPOSITORY_DIR = 'datamachine-files';

	/**
	 * Directory manager instance
	 *
	 * @var DirectoryManager
	 */
	private $directory_manager;

	/**
	 * Last data-packet persistence failure (path + error), if any.
	 *
	 * @var array{path:string,error:string}|null
	 */
	private ?array $last_error = null;

	public function __construct() {
		$this->directory_manager = new DirectoryManager();
	}

	/**
	 * Store file in flow files directory
	 *
	 * @param string $source_path Source file path
	 * @param string $filename Original filename
	 * @param array  $context Context array with pipeline/flow metadata
	 * @return string|false Repository file path on success, false on failure
	 */
	public function store_file( string $source_path, string $filename, array $context ): string|false {
		$directory = $this->directory_manager->get_files_directory_for_context( $context );

		if ( ! $this->directory_manager->ensure_directory_exists( $directory ) ) {
			return false;
		}

		if ( ! file_exists( $source_path ) ) {
			do_action(
				'datamachine_log',
				'error',
				'FileStorage: Source file not found.',
				array(
					'source_path' => $source_path,
				)
			);
			return false;
		}

		$safe_filename = sanitize_file_name( $filename );
		$destination   = "{$directory}/{$safe_filename}";

		$fs = FilesystemHelper::get();
		if ( ! $fs || ! $fs->copy( $source_path, $destination, true ) ) {
			do_action(
				'datamachine_log',
				'error',
				'FileStorage: Failed to copy file.',
				array(
					'source'      => $source_path,
					'destination' => $destination,
				)
			);
			return false;
		}

		return $destination;
	}

	/**
	 * Get all files in flow files directory
	 *
	 * @param array $context Context array with pipeline/flow metadata
	 * @return array Array of file information
	 */
	public function get_all_files( array $context ): array {
		$directory = $this->directory_manager->get_files_directory_for_context( $context );

		if ( ! is_dir( $directory ) ) {
			return array();
		}

		$files     = glob( "{$directory}/*" );
		$file_list = array();

		foreach ( $files as $file_path ) {
			if ( is_file( $file_path ) ) {
				$filename = basename( $file_path );

				if ( 'index.php' === $filename ) {
					continue;
				}

				$file_list[] = array(
					'filename' => $filename,
					'path'     => $file_path,
					'size'     => filesize( $file_path ),
					'modified' => gmdate( 'c', filemtime( $file_path ) ),
				);
			}
		}

		return $file_list;
	}

	/**
	 * Delete file from flow files directory
	 *
	 * @param string $filename Filename to delete
	 * @param array  $context Context array with pipeline/flow metadata
	 * @return bool True on success, false on failure
	 */
	public function delete_file( string $filename, array $context ): bool {
		$directory = $this->directory_manager->get_files_directory_for_context( $context );

		$safe_filename = sanitize_file_name( $filename );
		$file_path     = "{$directory}/{$safe_filename}";

		if ( ! file_exists( $file_path ) ) {
			return false;
		}

		return wp_delete_file( $file_path );
	}

	/**
	 * Generate public URL for repository file
	 *
	 * @param string $file_path Full filesystem path to file
	 * @return string Public URL to file
	 */
	public function get_public_url( string $file_path ): string {
		$upload_dir    = wp_upload_dir();
		$base_url      = trailingslashit( $upload_dir['baseurl'] ) . self::REPOSITORY_DIR;
		$relative_path = str_replace(
			trailingslashit( $upload_dir['basedir'] ) . self::REPOSITORY_DIR,
			'',
			$file_path
		);
		return $base_url . $relative_path;
	}

	/**
	 * Store data packet as JSON file
	 *
	 * @param array $data Data packet array
	 * @param int   $job_id Job ID
	 * @param array $context Context array with pipeline/flow metadata
	 * @return array|false Reference object on success, false on failure
	 */
	public function store_data_packet( array $data, int $job_id, array $context ): array|false {
		$this->last_error = null;

		$directory = $this->directory_manager->get_job_directory(
			$context['pipeline_id'],
			$context['flow_id'],
			$job_id
		);

		if ( ! $this->directory_manager->ensure_directory_exists( $directory ) ) {
			do_action(
				'datamachine_log',
				'error',
				'FileStorage: Failed to create job directory.',
				array(
					'job_id' => $job_id,
					'path'   => $directory,
				)
			);
			$this->setLastError( $directory, 'Failed to create job directory.' );
			return false;
		}

		$file_path = "{$directory}/data.json";

		// Load existing data for accumulation
		$accumulated_data = array();
		$fs               = FilesystemHelper::get();
		if ( $fs && file_exists( $file_path ) ) {
			$existing_json = $fs->get_contents( $file_path );
			if ( false !== $existing_json ) {
				$accumulated_data = json_decode( $existing_json, true );
				if ( ! is_array( $accumulated_data ) ) {
					$accumulated_data = array();
				}
			}
		}

		$packet_refs = DataPacketStore::store_many( $data );
		if ( false === $packet_refs ) {
			do_action(
				'datamachine_log',
				'error',
				'FileStorage: Failed to store content-addressed data packets.',
				array(
					'job_id' => $job_id,
				)
			);
			$this->setLastError( $directory, 'Failed to store content-addressed data packets.' );
			return false;
		}

		// Merge new data (newest first). New writes store refs; retrieval hydrates them.
		if ( ! empty( $data ) ) {
			$accumulated_data = array_merge( $packet_refs, $accumulated_data );
		}

		// Serialize and write
		$json_data = wp_json_encode( $accumulated_data, JSON_UNESCAPED_UNICODE );
		if ( false === $json_data ) {
			do_action(
				'datamachine_log',
				'error',
				'FileStorage: Failed to encode data packet.',
				array(
					'job_id' => $job_id,
				)
			);
			$this->setLastError( $file_path, 'Failed to encode data packet as JSON.' );
			return false;
		}

		if ( ! $fs || ! FilesystemHelper::put_private_contents( $file_path, $json_data ) ) {
			$error = ! $fs
				? 'WordPress filesystem API is unavailable.'
				: self::describeWriteFailure( $file_path );
			do_action(
				'datamachine_log',
				'error',
				'FileStorage: Failed to write data packet.',
				array(
					'job_id'    => $job_id,
					'file_path' => $file_path,
					'error'     => $error,
				)
			);
			$this->setLastError( $file_path, $error );
			return false;
		}

		return array(
			'is_data_reference' => true,
			'job_id'            => $job_id,
			'file_path'         => $file_path,
			'packet_refs'       => $packet_refs,
		);
	}

	/**
	 * Return the last data-packet persistence failure.
	 *
	 * @return array{path:string,error:string}|null
	 */
	public function get_last_error(): ?array {
		return $this->last_error;
	}

	/**
	 * Record a persistence failure.
	 */
	private function setLastError( string $path, string $error ): void {
		$this->last_error = array(
			'path'  => $path,
			'error' => $error,
		);
	}

	/**
	 * Describe why a data packet file could not be written.
	 */
	private static function describeWriteFailure( string $file_path ): string {
		$user = StorageWritabilityPreflight::runningUser();
		if ( file_exists( $file_path ) && ! wp_is_writable( $file_path ) ) {
			return sprintf( 'Existing data packet file is not writable by process user %s.', $user );
		}
		if ( ! wp_is_writable( dirname( $file_path ) ) ) {
			return sprintf( 'Job directory is not writable by process user %s.', $user );
		}
		return 'Failed to write data packet file.';
	}
}
