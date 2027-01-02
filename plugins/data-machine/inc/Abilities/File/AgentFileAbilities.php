<?php
/**
 * Agent File Abilities
 *
 * Abilities API primitives for agent memory file operations.
 * Supports all three layers (shared, agent, user) with routing
 * driven by the MemoryFileRegistry for registered files.
 *
 * New files default to the agent layer. A `layer` parameter can
 * explicitly target shared or user layers.
 *
 * @package DataMachine\Abilities\File
 * @since   0.38.0
 * @since   0.42.0 Layer-aware CRUD via MemoryFileRegistry.
 */

namespace DataMachine\Abilities\File;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\FilesRepository\AgentMemory;
use DataMachine\Core\FilesRepository\DailyMemory;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FilesystemHelper;
use DataMachine\Engine\AI\MemoryFileRegistry;

defined( 'ABSPATH' ) || exit;

class AgentFileAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbilities();
		self::$registered = true;
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			$this->registerListAgentFiles();
			$this->registerGetAgentFile();
			$this->registerWriteAgentFile();
			$this->registerDeleteAgentFile();
			$this->registerUploadAgentFile();
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	// =========================================================================
	// Ability Registration
	// =========================================================================

	private function registerListAgentFiles(): void {
		wp_register_ability(
			'datamachine/list-agent-files',
			array(
				'label'               => __( 'List Agent Files', 'data-machine' ),
				'description'         => __( 'List memory files from all layers (shared, agent, user).', 'data-machine' ),
				'category'            => 'datamachine-memory',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(
						'user_id' => array(
							'type'        => 'integer',
							'description' => __( 'WordPress user ID for multi-agent scoping. Defaults to 0 (resolved to default agent).', 'data-machine' ),
							'default'     => 0,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'files'   => array( 'type' => 'array' ),
						'error'   => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeListAgentFiles' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
					'annotations'          => array( 'readonly' => true ),
				),
			)
		);
	}

	private function registerGetAgentFile(): void {
		wp_register_ability(
			'datamachine/get-agent-file',
			array(
				'label'               => __( 'Get Agent File', 'data-machine' ),
				'description'         => __( 'Get a single agent memory file with content.', 'data-machine' ),
				'category'            => 'datamachine-memory',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'filename' ),
					'properties' => array(
						'filename' => array(
							'type'        => 'string',
							'description' => __( 'Name of the file to retrieve', 'data-machine' ),
						),
						'user_id'  => array(
							'type'        => 'integer',
							'description' => __( 'WordPress user ID for multi-agent scoping.', 'data-machine' ),
							'default'     => 0,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'file'    => array( 'type' => 'object' ),
						'error'   => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeGetAgentFile' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
					'annotations'          => array( 'readonly' => true ),
				),
			)
		);
	}

	private function registerWriteAgentFile(): void {
		wp_register_ability(
			'datamachine/write-agent-file',
			array(
				'label'               => __( 'Write Agent File', 'data-machine' ),
				'description'         => __( 'Write or update content for a memory file. Layer is resolved from the registry, or can be explicitly specified.', 'data-machine' ),
				'category'            => 'datamachine-memory',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'filename', 'content' ),
					'properties' => array(
						'filename' => array(
							'type'        => 'string',
							'description' => __( 'Name of the memory file to write', 'data-machine' ),
						),
						'content'  => array(
							'type'        => 'string',
							'description' => __( 'Content to write to the file', 'data-machine' ),
						),
						'layer'    => array(
							'type'        => 'string',
							'description' => __( 'Target layer: shared, agent, or user. For registered files, defaults to the registered layer. For new files, defaults to agent.', 'data-machine' ),
							'enum'        => array( 'shared', 'agent', 'user' ),
						),
						'user_id'  => array(
							'type'        => 'integer',
							'description' => __( 'WordPress user ID for multi-agent scoping.', 'data-machine' ),
							'default'     => 0,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'  => array( 'type' => 'boolean' ),
						'filename' => array( 'type' => 'string' ),
						'layer'    => array( 'type' => 'string' ),
						'error'    => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeWriteAgentFile' ),
				'permission_callback' => array( $this, 'checkWritePermission' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
				),
			)
		);
	}

	private function registerDeleteAgentFile(): void {
		wp_register_ability(
			'datamachine/delete-agent-file',
			array(
				'label'               => __( 'Delete Agent File', 'data-machine' ),
				'description'         => __( 'Delete a memory file. Protected files cannot be deleted.', 'data-machine' ),
				'category'            => 'datamachine-memory',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'filename' ),
					'properties' => array(
						'filename' => array(
							'type'        => 'string',
							'description' => __( 'Name of the file to delete', 'data-machine' ),
						),
						'user_id'  => array(
							'type'        => 'integer',
							'description' => __( 'WordPress user ID for multi-agent scoping.', 'data-machine' ),
							'default'     => 0,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'message' => array( 'type' => 'string' ),
						'error'   => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeDeleteAgentFile' ),
				'permission_callback' => array( $this, 'checkWritePermission' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
				),
			)
		);
	}

	private function registerUploadAgentFile(): void {
		wp_register_ability(
			'datamachine/upload-agent-file',
			array(
				'label'               => __( 'Upload Agent File', 'data-machine' ),
				'description'         => __( 'Upload a file to a memory layer directory.', 'data-machine' ),
				'category'            => 'datamachine-memory',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'file_data' ),
					'properties' => array(
						'file_data' => array(
							'type'        => 'object',
							'description' => __( 'File data array with name, type, tmp_name, error, size', 'data-machine' ),
							'properties'  => array(
								'name'     => array( 'type' => 'string' ),
								'type'     => array( 'type' => 'string' ),
								'tmp_name' => array( 'type' => 'string' ),
								'error'    => array( 'type' => 'integer' ),
								'size'     => array( 'type' => 'integer' ),
							),
						),
						'layer'     => array(
							'type'        => 'string',
							'description' => __( 'Target layer for the uploaded file. Default agent.', 'data-machine' ),
							'enum'        => array( 'shared', 'agent', 'user' ),
						),
						'user_id'   => array(
							'type'        => 'integer',
							'description' => __( 'WordPress user ID for multi-agent scoping.', 'data-machine' ),
							'default'     => 0,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'files'   => array( 'type' => 'array' ),
						'error'   => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeUploadAgentFile' ),
				'permission_callback' => array( $this, 'checkWritePermission' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
				),
			)
		);
	}

	// =========================================================================
	// Permission
	// =========================================================================

	/**
	 * Read permission: management capability plus viewer access to the target agent and user.
	 *
	 * @param mixed $input Optional ability input.
	 * @return bool
	 */
	public function checkPermission( $input = null ): bool {
		return $this->canAccessTarget( $input, 'viewer' );
	}

	/**
	 * Write permission: management capability plus operator access to the target agent and user.
	 *
	 * @param mixed $input Optional ability input.
	 * @return bool
	 */
	public function checkWritePermission( $input = null ): bool {
		return $this->canAccessTarget( $input, 'operator' );
	}

	/**
	 * Check access to the agent and user whose memory files are addressed.
	 *
	 * A user other than the acting user requires privileged agent management
	 * (the same rule can_access_agent() applies to non-owned agents).
	 *
	 * @param mixed  $input        Ability input.
	 * @param string $minimum_role Minimum agent access role.
	 * @return bool
	 */
	private function canAccessTarget( $input, string $minimum_role ): bool {
		if ( ! PermissionHelper::can_manage() ) {
			return false;
		}

		$input    = is_array( $input ) ? $input : array();
		$agent_id = (int) ( $input['agent_id'] ?? 0 );
		if ( $agent_id > 0 && ! PermissionHelper::can_access_agent( $agent_id, $minimum_role ) ) {
			return false;
		}

		if ( PermissionHelper::has_privileged_resource_access( 'manage_agents' ) ) {
			return true;
		}

		return $this->resolveUserId( $input ) === PermissionHelper::acting_user_id();
	}

	/**
	 * Resolve the user whose memory layer is addressed.
	 *
	 * Without an explicit user_id, non-privileged callers address their own
	 * layer; privileged operators keep the default-agent-user fallback.
	 *
	 * @param array $input Ability input.
	 * @return int
	 */
	private function resolveUserId( array $input ): int {
		$requested = (int) ( $input['user_id'] ?? 0 );
		if ( $requested <= 0 && ! PermissionHelper::has_privileged_resource_access( 'manage_agents' ) ) {
			$acting = PermissionHelper::acting_user_id();
			if ( $acting > 0 ) {
				return $acting;
			}
		}

		return ( new DirectoryManager() )->get_effective_user_id( $requested );
	}

	// =========================================================================
	// Execute callbacks
	// =========================================================================

	/**
	 * List agent memory files from all layers.
	 *
	 * @param array $input Input parameters.
	 * @return array Result with files list.
	 */
	public function executeListAgentFiles( array $input ): array {
		DirectoryManager::ensure_agent_files();

		$user_id  = $this->resolveUserId( $input );
		$agent_id = (int) ( $input['agent_id'] ?? 0 );

		$files = array();
		$seen  = array();

		// First, include convention-path / registered files via AgentMemory.
		// Convention-path files (e.g. AGENTS.md at site root) live outside
		// the layer directories but should still appear in the file list.
		foreach ( MemoryFileRegistry::get_all() as $filename => $registry_meta ) {
			$layer = $registry_meta['layer'] ?? MemoryFileRegistry::LAYER_AGENT;
			if ( MemoryFileRegistry::LAYER_PRINCIPAL === $layer && ( $user_id <= 0 || $agent_id <= 0 ) ) {
				continue;
			}
			$memory = new AgentMemory( $user_id, $agent_id, $filename, $layer );
			$read   = $memory->read();

			if ( ! $read->exists ) {
				continue;
			}

			$files[]           = array(
				'filename'    => $filename,
				'size'        => $read->bytes,
				'modified'    => null !== $read->updated_at ? gmdate( 'c', $read->updated_at ) : '',
				'type'        => 'core',
				'layer'       => $layer,
				'protected'   => MemoryFileRegistry::is_protected( $filename ),
				'editable'    => MemoryFileRegistry::is_editable( $filename ),
				'modes'       => $registry_meta['modes'] ?? array( MemoryFileRegistry::MODE_ALL ),
				'registered'  => true,
				'label'       => $registry_meta['label'] ?? MemoryFileRegistry::filename_to_label( $filename ),
				'description' => $registry_meta['description'] ?? '',
			);
			$seen[ $filename ] = true;
		}

		// Enumerate each layer through the AgentMemory facade. Agent layer
		// wins on filename conflicts with user layer; shared layer is
		// always included.
		$layer_order = array(
			MemoryFileRegistry::LAYER_SHARED,
			MemoryFileRegistry::LAYER_AGENT,
			MemoryFileRegistry::LAYER_USER,
		);
		if ( $user_id > 0 && $agent_id > 0 ) {
			$layer_order[] = MemoryFileRegistry::LAYER_PRINCIPAL;
		}

		foreach ( $layer_order as $layer ) {
			foreach ( AgentMemory::list_layer( $layer, $user_id, $agent_id ) as $entry ) {
				if ( isset( $seen[ $entry->filename ] ) ) {
					continue;
				}

				$registry_meta            = MemoryFileRegistry::get( $entry->filename );
				$files[]                  = array(
					'filename'    => $entry->filename,
					'size'        => $entry->bytes,
					'modified'    => null !== $entry->updated_at ? gmdate( 'c', $entry->updated_at ) : '',
					'type'        => 'core',
					'layer'       => $registry_meta ? $registry_meta['layer'] : $layer,
					'protected'   => MemoryFileRegistry::is_protected( $entry->filename ),
					'editable'    => MemoryFileRegistry::is_editable( $entry->filename ),
					'modes'       => $registry_meta['modes'] ?? array( MemoryFileRegistry::MODE_ALL ),
					'registered'  => null !== $registry_meta,
					'label'       => $registry_meta['label'] ?? MemoryFileRegistry::filename_to_label( $entry->filename ),
					'description' => $registry_meta['description'] ?? '',
				);
				$seen[ $entry->filename ] = true;
			}
		}

		// Include daily memory summary.
		$daily        = new DailyMemory( $user_id, (int) ( $input['agent_id'] ?? 0 ) );
		$daily_result = $daily->list_all();

		if ( ! empty( $daily_result['months'] ) ) {
			$total_days = 0;
			foreach ( $daily_result['months'] as $days ) {
				$total_days += count( $days );
			}

			$files[] = array(
				'filename'    => 'daily',
				'type'        => 'daily_summary',
				'month_count' => count( $daily_result['months'] ),
				'day_count'   => $total_days,
				'months'      => $daily_result['months'],
			);
		}

		return array(
			'success' => true,
			'files'   => array_map( array( $this, 'sanitizeFileEntry' ), $files ),
		);
	}

	/**
	 * Get a single agent file with content.
	 *
	 * @param array $input Input parameters.
	 * @return array Result with file data.
	 */
	public function executeGetAgentFile( array $input ): array|\WP_Error {
		DirectoryManager::ensure_agent_files();

		$filename = sanitize_file_name( $input['filename'] ?? '' );
		$user_id  = $this->resolveUserId( $input );
		$agent_id = (int) ( $input['agent_id'] ?? 0 );

		$located = $this->locateMemory( $filename, $user_id, $agent_id );

		if ( null === $located ) {
			return new \WP_Error(
				'agent_file_not_found',
				sprintf( 'File %s not found in any layer', $filename ),
				array(
					'status'   => 404,
					'filename' => $filename,
				)
			);
		}

		[ $memory, $read ] = $located;
		unset( $memory );

		return array(
			'success' => true,
			'file'    => $this->sanitizeFileEntry(
				array(
					'filename' => $filename,
					'size'     => $read->bytes,
					'modified' => null !== $read->updated_at ? gmdate( 'c', $read->updated_at ) : '',
					'content'  => $read->content,
				)
			),
		);
	}

	/**
	 * Write content to a memory file.
	 *
	 * Layer resolution order:
	 * 1. Explicit `layer` parameter (if provided)
	 * 2. Registry layer (if file is registered)
	 * 3. Default: agent layer
	 *
	 * @param array $input Input parameters.
	 * @return array Result with write status.
	 */
	public function executeWriteAgentFile( array $input ): array|\WP_Error {
		$filename = sanitize_file_name( $input['filename'] ?? '' );
		$content  = $input['content'] ?? '';

		$invalid = $this->invalidFilenameError( $filename );
		if ( null !== $invalid ) {
			return $invalid;
		}

		// Editability gate: check before any write.
		$user_id_for_edit = (int) ( $input['user_id'] ?? 0 );
		if ( $user_id_for_edit <= 0 ) {
			$user_id_for_edit = PermissionHelper::acting_user_id();
		}

		if ( ! MemoryFileRegistry::is_editable( $filename, $user_id_for_edit ) ) {
			$edit_cap = MemoryFileRegistry::get_edit_capability( $filename );
			if ( false === $edit_cap ) {
				return new \WP_Error(
					'agent_file_read_only',
					sprintf( 'File %s is read-only and cannot be edited.', $filename ),
					array(
						'status'   => 403,
						'filename' => $filename,
					)
				);
			}
			return new \WP_Error(
				'agent_file_forbidden',
				sprintf( 'You do not have permission to edit %s. Required capability: %s', $filename, $edit_cap ),
				array(
					'status'     => 403,
					'filename'   => $filename,
					'capability' => $edit_cap,
				)
			);
		}

		if ( MemoryFileRegistry::is_protected( $filename ) && '' === trim( $content ) ) {
			return new \WP_Error(
				'agent_file_empty',
				sprintf( 'Cannot write empty content to protected file: %s', $filename ),
				array(
					'status'   => 400,
					'filename' => $filename,
				)
			);
		}

		// Resolve target layer.
		$explicit_layer = $input['layer'] ?? null;
		$registry_layer = MemoryFileRegistry::get_layer( $filename );
		$target_layer   = $explicit_layer ?? $registry_layer ?? MemoryFileRegistry::LAYER_AGENT;

		$user_id  = $this->resolveUserId( $input );
		$agent_id = (int) ( $input['agent_id'] ?? 0 );

		$memory = new AgentMemory( $user_id, $agent_id, $filename, $target_layer );
		$result = $memory->replace_all( $content );

		if ( empty( $result['success'] ) ) {
			return new \WP_Error(
				'agent_file_write_failed',
				$result['message'] ?? 'Failed to write file',
				array(
					'status'   => 500,
					'filename' => $filename,
				)
			);
		}

		do_action(
			'datamachine_log',
			'info',
			'Agent file written via ability',
			array(
				'filename' => $filename,
				'layer'    => $target_layer,
			)
		);

		return array(
			'success'  => true,
			'filename' => $filename,
			'layer'    => $target_layer,
		);
	}

	/**
	 * Delete a memory file.
	 *
	 * @param array $input Input parameters.
	 * @return array Result with deletion status.
	 */
	public function executeDeleteAgentFile( array $input ): array|\WP_Error {
		$filename = sanitize_file_name( $input['filename'] ?? '' );

		if ( MemoryFileRegistry::is_protected( $filename ) ) {
			return new \WP_Error(
				'agent_file_protected',
				sprintf( 'Cannot delete protected file: %s', $filename ),
				array(
					'status'   => 403,
					'filename' => $filename,
				)
			);
		}

		$user_id  = $this->resolveUserId( $input );
		$agent_id = (int) ( $input['agent_id'] ?? 0 );
		$located  = $this->locateMemory( $filename, $user_id, $agent_id );

		if ( null === $located ) {
			return new \WP_Error(
				'agent_file_not_found',
				sprintf( 'File %s not found in any layer', $filename ),
				array(
					'status'   => 404,
					'filename' => $filename,
				)
			);
		}

		[ $memory, $read ] = $located;
		unset( $read );

		$delete = $memory->delete();

		if ( empty( $delete['success'] ) ) {
			return new \WP_Error(
				'agent_file_delete_failed',
				$delete['message'] ?? 'Failed to delete file',
				array(
					'status'   => 500,
					'filename' => $filename,
				)
			);
		}

		do_action(
			'datamachine_log',
			'info',
			'Agent file deleted via ability',
			array(
				'filename' => $filename,
				'user_id'  => $user_id,
				'agent_id' => $agent_id,
			)
		);

		return array(
			'success' => true,
			'message' => sprintf( 'File %s deleted', $filename ),
		);
	}

	/**
	 * Upload a file to a memory layer.
	 *
	 * Reads the uploaded tmp file into memory and persists it through the
	 * configured store, so the upload path works on any backend (disk or
	 * DB) and not just on writable filesystems.
	 *
	 * @param array $input Input parameters.
	 * @return array Result with updated file list.
	 */
	public function executeUploadAgentFile( array $input ): array|\WP_Error {
		$file = $input['file_data'] ?? null;

		if ( ! $file || empty( $file['tmp_name'] ) || empty( $file['name'] ) ) {
			return new \WP_Error( 'agent_file_upload_missing', 'No file data provided', array( 'status' => 400 ) );
		}

		$user_id      = $this->resolveUserId( $input );
		$agent_id     = (int) ( $input['agent_id'] ?? 0 );
		$target_layer = $input['layer'] ?? MemoryFileRegistry::LAYER_AGENT;
		$filename     = sanitize_file_name( (string) $file['name'] );

		$invalid = $this->invalidFilenameError( $filename );
		if ( null !== $invalid ) {
			return $invalid;
		}

		if ( ! MemoryFileRegistry::is_editable( $filename, $user_id > 0 ? $user_id : PermissionHelper::acting_user_id() ) ) {
			return new \WP_Error(
				'agent_file_forbidden',
				sprintf( 'You do not have permission to edit %s.', $filename ),
				array(
					'status'   => 403,
					'filename' => $filename,
				)
			);
		}

		if ( ! $this->isAllowedUploadSource( (string) $file['tmp_name'] ) ) {
			return new \WP_Error( 'agent_file_upload_invalid_source', 'Uploaded file source is not an uploaded temporary file.', array( 'status' => 400 ) );
		}

		// Read tmp content via the WP filesystem helper. The uploaded
		// tmp_name lives on the local FS (PHP's upload mechanism); we then
		// hand bytes off to the store, which decides where they land.
		$fs = FilesystemHelper::get();
		if ( ! $fs ) {
			return new \WP_Error( 'agent_file_filesystem_unavailable', 'Filesystem not available', array( 'status' => 500 ) );
		}

		$content = $fs->get_contents( $file['tmp_name'] );
		if ( false === $content ) {
			return new \WP_Error(
				'agent_file_upload_read_failed',
				'Failed to read uploaded file',
				array(
					'status'   => 400,
					'filename' => $filename,
				)
			);
		}

		$memory = new AgentMemory( $user_id, $agent_id, $filename, $target_layer );
		$write  = $memory->replace_all( (string) $content );
		if ( empty( $write['success'] ) ) {
			return new \WP_Error(
				'agent_file_upload_write_failed',
				$write['message'] ?? 'Failed to store file',
				array(
					'status'   => 500,
					'filename' => $filename,
				)
			);
		}

		// Return updated file list.
		return $this->executeListAgentFiles(
			array(
				'user_id'  => $user_id,
				'agent_id' => $agent_id,
			)
		);
	}

	// =========================================================================
	// Helpers
	// =========================================================================

	/**
	 * Reject filenames that are not valid memory filenames.
	 *
	 * @param string $filename Sanitized filename.
	 * @return \WP_Error|null
	 */
	private function invalidFilenameError( string $filename ): ?\WP_Error {
		$error = AgentMemory::filename_error( $filename );
		if ( null === $error ) {
			return null;
		}

		return new \WP_Error(
			'agent_file_invalid_filename',
			$error,
			array(
				'status'   => 400,
				'filename' => $filename,
			)
		);
	}

	/**
	 * Whether an upload's tmp_name may be read.
	 *
	 * Only files received through PHP's upload mechanism qualify by default.
	 *
	 * @param string $tmp_name Path from the upload array.
	 * @return bool
	 */
	private function isAllowedUploadSource( string $tmp_name ): bool {
		$allowed = '' !== $tmp_name && is_uploaded_file( $tmp_name );

		/**
		 * Filter whether an agent file upload may read its source path.
		 *
		 * @since next
		 * @param bool   $allowed  Whether the path is a PHP upload.
		 * @param string $tmp_name Path from the upload array.
		 */
		return (bool) apply_filters( 'datamachine_agent_file_upload_source_allowed', $allowed, $tmp_name );
	}

	/**
	 * Locate a filename across layers and return the AgentMemory facade
	 * already bound to the layer where the file lives.
	 *
	 * Tries the registered layer first, then falls back agent → user →
	 * shared. Returns null if the file does not exist in any layer.
	 *
	 * @since next Replaces the store-direct resolveScope helper, routing
	 *             location through the AgentMemory facade so the React UI
	 *             surface shares one entry point with section-level callers.
	 *
	 * @param string $filename Filename to resolve.
	 * @param int    $user_id  Effective user ID.
	 * @param int    $agent_id Agent ID for direct resolution. 0 = resolve from user_id.
	 * @return array{0: AgentMemory, 1: \DataMachine\Core\FilesRepository\WP_Agent_Memory_Read_Result}|null
	 */
	private function locateMemory( string $filename, int $user_id, int $agent_id ): ?array {
		$layer_order = array();

		// If file is registered, check its canonical layer first.
		$registered_layer = MemoryFileRegistry::get_layer( $filename );
		if ( $registered_layer && ( MemoryFileRegistry::LAYER_PRINCIPAL !== $registered_layer || ( $user_id > 0 && $agent_id > 0 ) ) ) {
			$layer_order[] = $registered_layer;
		}

		// Fallback: check remaining layers (agent → user → shared) without dupes.
		foreach ( array( MemoryFileRegistry::LAYER_AGENT, MemoryFileRegistry::LAYER_PRINCIPAL, MemoryFileRegistry::LAYER_USER, MemoryFileRegistry::LAYER_SHARED ) as $layer ) {
			if ( MemoryFileRegistry::LAYER_PRINCIPAL === $layer && ( $user_id <= 0 || $agent_id <= 0 ) ) {
				continue;
			}
			if ( ! in_array( $layer, $layer_order, true ) ) {
				$layer_order[] = $layer;
			}
		}

		foreach ( $layer_order as $layer ) {
			$memory = new AgentMemory( $user_id, $agent_id, $filename, $layer );
			$read   = $memory->read();

			if ( $read->exists ) {
				return array( $memory, $read );
			}
		}

		return null;
	}

	/**
	 * Normalize and escape file response entry.
	 *
	 * @param array $file File data.
	 * @return array Sanitized file data.
	 */
	private function sanitizeFileEntry( array $file ): array {
		$sanitized = $file;

		if ( isset( $sanitized['filename'] ) ) {
			$sanitized['filename'] = sanitize_file_name( $sanitized['filename'] );
		}

		if ( isset( $sanitized['original_name'] ) ) {
			$sanitized['original_name'] = sanitize_file_name( $sanitized['original_name'] );
		}

		if ( isset( $sanitized['content'] ) ) {
			$sanitized['content'] = wp_kses_post( $sanitized['content'] );
		}

		return $sanitized;
	}
}
