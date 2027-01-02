<?php
/**
 * Scaffold Abilities
 *
 * Core primitive for memory file scaffolding. ALL business logic for
 * creating missing memory files lives here — directory resolution,
 * content generation, file writing, permission checks.
 *
 * External callers use the ability directly:
 *   wp_get_ability( 'datamachine/scaffold-memory-file' )->execute( $input )
 * Trusted domain bootstrap may invoke execute() without re-entering the public
 * permission boundary.
 *
 * Content generators register on the `datamachine_scaffold_content`
 * filter, keyed by filename. The ability never overwrites existing files.
 *
 * @package DataMachine\Abilities\File
 * @since   0.50.0
 */

namespace DataMachine\Abilities\File;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FilesystemHelper;
use DataMachine\Engine\AI\ComposableFileGenerator;
use DataMachine\Engine\AI\MemoryFileRegistry;

defined( 'ABSPATH' ) || exit;

class ScaffoldAbilities {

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
			$this->registerScaffoldMemoryFile();
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	private function registerScaffoldMemoryFile(): void {
		wp_register_ability(
			'datamachine/scaffold-memory-file',
			array(
				'label'               => __( 'Scaffold Memory File', 'data-machine' ),
				'description'         => __( 'Create a missing memory file with default content generated from context. Never overwrites existing files. Supports registered files (USER.md, SOUL.md, etc.) and dynamic files (daily memory).', 'data-machine' ),
				'category'            => 'datamachine-memory',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'filename'   => array(
							'type'        => 'string',
							'description' => __( 'Filename to scaffold. For registered files: USER.md, SOUL.md, MEMORY.md, etc. For daily memory: daily/YYYY/MM/DD.md.', 'data-machine' ),
						),
						'user_id'    => array(
							'type'        => 'integer',
							'description' => __( 'WordPress user ID. Required for user-layer files (USER.md). Also used as fallback for agent-layer resolution.', 'data-machine' ),
							'default'     => 0,
						),
						'agent_slug' => array(
							'type'        => 'string',
							'description' => __( 'Agent slug. Used for agent-layer files (SOUL.md, MEMORY.md). Takes priority over user_id for agent directory resolution.', 'data-machine' ),
						),
						'agent_id'   => array(
							'type'        => 'integer',
							'description' => __( 'Agent ID. Alternative to agent_slug for agent-layer files. Resolved to slug internally.', 'data-machine' ),
							'default'     => 0,
						),
						'filepath'   => array(
							'type'        => 'string',
							'description' => __( 'Explicit filesystem path. For dynamic files not in the registry (daily memory). When provided, filename is the logical name for content generation only.', 'data-machine' ),
						),
						'date'       => array(
							'type'        => 'string',
							'description' => __( 'Date in YYYY-MM-DD format. Used by the daily memory content generator for the date header.', 'data-machine' ),
						),
						'layer'      => array(
							'type'        => 'string',
							'description' => __( 'Target layer when scaffolding all files in a layer at once. One of: shared, agent, user, network. When set, filename is ignored and all registered files for this layer are scaffolded.', 'data-machine' ),
						),
					),
				),
				'permission_callback' => function () {
					return PermissionHelper::can( 'use_tools' ) || PermissionHelper::can( 'create_own_agent' ) || PermissionHelper::can_manage();
				},
				'execute_callback'    => array( __CLASS__, 'execute' ),
				'meta'                => array( 'datamachine_internal' => true ),
			)
		);
	}

	/**
	 * Get the scaffold ability safely, without triggering _doing_it_wrong.
	 *
	 * Returns null if the Abilities API hasn't loaded yet (e.g. in test
	 * environments or very early execution contexts). All callers should
	 * use this instead of wp_get_ability() directly.
	 *
	 * @since 0.50.0
	 *
	 * @return \WP_Ability|null The scaffold ability, or null if not available.
	 */
	public static function get_ability(): ?\WP_Ability {
		if ( ! did_action( 'init' ) ) {
			return null;
		}

		return wp_get_ability( 'datamachine/scaffold-memory-file' );
	}

	// =========================================================================
	// Execution
	// =========================================================================

	/**
	 * Execute the scaffold ability.
	 *
	 * Handles three modes:
	 * 1. Single registered file: filename + context → resolve from registry
	 * 2. Single dynamic file: filename + filepath + context → explicit path
	 * 3. Layer batch: layer + context → all registered files for that layer
	 *
	 * @param array $input Ability input.
	 * @return array Result with success, message, filename(s), created count.
	 */
	public static function execute( array $input ): array|\WP_Error {
		$layer = $input['layer'] ?? '';

		// Mode 3: scaffold all registered files in a layer.
		if ( ! empty( $layer ) ) {
			return self::scaffold_layer( $layer, $input );
		}

		$filename = $input['filename'] ?? '';
		if ( empty( $filename ) ) {
			return new \WP_Error( 'scaffold_target_required', 'Either filename or layer is required.', array( 'status' => 400 ) );
		}

		// Mode 2: explicit filepath for dynamic files.
		$explicit_path = $input['filepath'] ?? '';
		if ( ! empty( $explicit_path ) ) {
			return self::scaffold_at_path( $explicit_path, $filename, $input );
		}

		// Mode 1: registered file.
		return self::scaffold_registered( $filename, $input );
	}

	// =========================================================================
	// Mode 1: Registered file
	// =========================================================================

	/**
	 * Scaffold a single registered memory file.
	 *
	 * @param string $filename Registered filename (e.g. USER.md).
	 * @param array  $input    Full ability input as context.
	 * @return array Result.
	 */
	private static function scaffold_registered( string $filename, array $input ): array|\WP_Error {
		$meta = MemoryFileRegistry::get( $filename );
		if ( ! $meta ) {
			return new \WP_Error( 'scaffold_file_not_registered', sprintf( 'File "%s" is not registered in the MemoryFileRegistry.', $filename ), array( 'status' => 404 ) );
		}

		// Composable files delegate to ComposableFileGenerator.
		if ( ! empty( $meta['composable'] ) ) {
			$result = ComposableFileGenerator::regenerate( $filename, $input );
			if ( ! $result['success'] ) {
				return new \WP_Error(
					$result['error_code'] ?? 'scaffold_composition_failed',
					$result['message'],
					array(
						'status'  => 500,
						'blocker' => $result['blocker'] ?? null,
					)
				);
			}
			return array_merge(
				$result,
				array(
					'filename' => $filename,
					'created'  => $result['success'],
				)
			);
		}

		$directory = self::resolve_directory( $meta['layer'], $input );
		if ( ! $directory ) {
			return new \WP_Error( 'scaffold_context_required', sprintf( 'Could not resolve directory for layer "%s". Check that required context (user_id, agent_slug, etc.) is provided.', $meta['layer'] ), array( 'status' => 400 ) );
		}

		$filepath = trailingslashit( $directory ) . $filename;

		if ( file_exists( $filepath ) ) {
			return array(
				'success'  => true,
				'message'  => sprintf( '%s already exists.', $filename ),
				'filename' => $filename,
				'filepath' => $filepath,
				'created'  => false,
			);
		}

		$content = self::generate_content( $filename, $input );
		if ( '' === $content ) {
			return new \WP_Error( 'scaffold_content_unavailable', sprintf( 'No content generator returned content for "%s".', $filename ), array( 'status' => 500 ) );
		}

		$written = self::write_file( $filepath, $directory, $content, $filename, $input );
		if ( ! $written ) {
			return new \WP_Error( 'scaffold_write_failed', sprintf( 'Failed to write %s to disk.', $filename ), array( 'status' => 500 ) );
		}

		return array(
			'success'  => true,
			'message'  => sprintf( 'Scaffolded %s.', $filename ),
			'filename' => $filename,
			'filepath' => $filepath,
			'created'  => true,
		);
	}

	// =========================================================================
	// Mode 2: Dynamic file at explicit path
	// =========================================================================

	/**
	 * Scaffold a file at an explicit filesystem path.
	 *
	 * For dynamic files not in the MemoryFileRegistry (e.g. daily memory
	 * at agent/daily/YYYY/MM/DD.md). Content generation uses the logical
	 * filename via the same filter chain.
	 *
	 * @param string $filepath         Full filesystem path.
	 * @param string $logical_filename Logical name for the content filter.
	 * @param array  $input            Full ability input as context.
	 * @return array Result.
	 */
	private static function scaffold_at_path( string $filepath, string $logical_filename, array $input ): array|\WP_Error {
		if ( file_exists( $filepath ) ) {
			return array(
				'success'  => true,
				'message'  => sprintf( '%s already exists.', $logical_filename ),
				'filename' => $logical_filename,
				'filepath' => $filepath,
				'created'  => false,
			);
		}

		$content = self::generate_content( $logical_filename, $input );
		if ( '' === $content ) {
			return new \WP_Error( 'scaffold_content_unavailable', sprintf( 'No content generator returned content for "%s".', $logical_filename ), array( 'status' => 500 ) );
		}

		$directory = dirname( $filepath );
		$written   = self::write_file( $filepath, $directory, $content, $logical_filename, $input );
		if ( ! $written ) {
			return new \WP_Error( 'scaffold_write_failed', sprintf( 'Failed to write %s to disk.', $logical_filename ), array( 'status' => 500 ) );
		}

		return array(
			'success'  => true,
			'message'  => sprintf( 'Scaffolded %s.', $logical_filename ),
			'filename' => $logical_filename,
			'filepath' => $filepath,
			'created'  => true,
		);
	}

	// =========================================================================
	// Mode 3: Scaffold all files in a layer
	// =========================================================================

	/**
	 * Scaffold all registered files for a layer.
	 *
	 * @param string $layer Layer identifier.
	 * @param array  $input Full ability input as context.
	 * @return array Result with created count and file details.
	 */
	private static function scaffold_layer( string $layer, array $input ): array|\WP_Error {
		$valid_layers = array(
			MemoryFileRegistry::LAYER_SHARED,
			MemoryFileRegistry::LAYER_AGENT,
			MemoryFileRegistry::LAYER_USER,
			MemoryFileRegistry::LAYER_PRINCIPAL,
			MemoryFileRegistry::LAYER_NETWORK,
		);

		if ( ! in_array( $layer, $valid_layers, true ) ) {
			return new \WP_Error( 'scaffold_invalid_layer', sprintf( 'Invalid layer "%s". Must be one of: %s', $layer, implode( ', ', $valid_layers ) ), array( 'status' => 400 ) );
		}

		$files    = MemoryFileRegistry::get_by_layer( $layer );
		$results  = array();
		$created  = 0;
		$failures = array();

		foreach ( $files as $filename => $meta ) {
			$input['filename'] = $filename;
			if ( false === $meta['editable'] && empty( $meta['composable'] ) ) {
				$result = array(
					'success'  => true,
					'message'  => sprintf( '%s is managed by its owning process.', $filename ),
					'filename' => $filename,
					'created'  => false,
					'skipped'  => true,
				);
			} else {
				$result = self::scaffold_registered( $filename, $input );
			}
			if ( is_wp_error( $result ) ) {
				$result     = array(
					'filename' => $filename,
					'code'     => $result->get_error_code(),
					'error'    => $result->get_error_message(),
				);
				$failures[] = $result;
			}
			$results[] = $result;

			if ( ! empty( $result['created'] ) ) {
				++$created;
			}
		}

		if ( ! empty( $failures ) ) {
			return new \WP_Error(
				'scaffold_layer_failed',
				sprintf( 'Failed to scaffold %d of %d %s-layer file(s).', count( $failures ), count( $files ), $layer ),
				array(
					'status'   => 500,
					'layer'    => $layer,
					'created'  => $created,
					'failed'   => count( $failures ),
					'total'    => count( $files ),
					'files'    => $results,
					'failures' => $failures,
				)
			);
		}

		return array(
			'success' => true,
			'message' => sprintf( 'Scaffolded %d of %d %s-layer file(s).', $created, count( $files ), $layer ),
			'layer'   => $layer,
			'created' => $created,
			'total'   => count( $files ),
			'files'   => $results,
		);
	}

	// =========================================================================
	// Business Logic
	// =========================================================================

	/**
	 * Generate default content for a file via the filter chain.
	 *
	 * @param string $filename Filename or logical path.
	 * @param array  $context  Input context.
	 * @return string Generated content, or empty string if no generator produced content.
	 */
	public static function generate_content( string $filename, array $context = array() ): string {
		/**
		 * Filter the scaffold content for a memory file.
		 *
		 * Content generators register on this filter and return content
		 * when the filename matches their responsibility. Return empty
		 * string to skip file creation.
		 *
		 * @since 0.50.0
		 *
		 * @param string $content  Default content (empty string).
		 * @param string $filename The filename being scaffolded (e.g. 'USER.md',
		 *                         'SOUL.md', or 'daily/2026/03/20.md').
		 * @param array  $context  Full ability input (user_id, agent_slug, date, etc.).
		 */
		$content = apply_filters( 'datamachine_scaffold_content', '', $filename, $context );

		return trim( $content );
	}

	/**
	 * Resolve the target directory for a layer + context combination.
	 *
	 * @param string $layer   Layer identifier.
	 * @param array  $context Input context.
	 * @return string|null Directory path, or null if unresolvable.
	 */
	public static function resolve_directory( string $layer, array $context ): ?string {
		$dm = new DirectoryManager();

		switch ( $layer ) {
			case MemoryFileRegistry::LAYER_SHARED:
				return $dm->get_shared_directory();

			case MemoryFileRegistry::LAYER_NETWORK:
				return $dm->get_network_directory();

			case MemoryFileRegistry::LAYER_USER:
				$user_id = (int) ( $context['user_id'] ?? 0 );
				if ( $user_id <= 0 ) {
					return null;
				}
				return $dm->get_user_directory( $user_id );

			case MemoryFileRegistry::LAYER_PRINCIPAL:
				$user_id  = (int) ( $context['user_id'] ?? 0 );
				$agent_id = (int) ( $context['agent_id'] ?? 0 );
				if ( $user_id <= 0 || $agent_id <= 0 ) {
					return null;
				}
				return $dm->get_principal_directory( $user_id, $agent_id );

			case MemoryFileRegistry::LAYER_AGENT:
				if ( ! empty( $context['agent_slug'] ) || (int) ( $context['agent_id'] ?? 0 ) > 0 ) {
					return $dm->resolve_agent_directory( $context );
				}
				$user_id = (int) ( $context['user_id'] ?? 0 );
				return $dm->get_agent_identity_directory_for_user( $user_id );

			default:
				return null;
		}
	}

	/**
	 * Write a scaffolded file to disk.
	 *
	 * Creates directory structure, writes content with trailing newline,
	 * sets group-writable permissions, and protects directory from listing.
	 *
	 * @param string $filepath  Full file path.
	 * @param string $directory Parent directory.
	 * @param string $content   File content.
	 * @param string $filename  Filename for logging.
	 * @param array  $context   Input context for logging.
	 * @return bool True on success.
	 */
	private static function write_file( string $filepath, string $directory, string $content, string $filename, array $context ): bool {
		$dm = new DirectoryManager();
		if ( ! $dm->ensure_directory_exists( $directory ) ) {
			return false;
		}

		$fs = FilesystemHelper::get();
		if ( ! $fs ) {
			return false;
		}

		// Protect directory from listing.
		$index_path = trailingslashit( $directory ) . 'index.php';
		if ( ! file_exists( $index_path ) ) {
			if ( ! $fs->put_contents( $index_path, "<?php\n// Silence is golden.\n", FS_CHMOD_FILE ) ) {
				return false;
			}
			FilesystemHelper::make_group_writable( $index_path );
		}

		if ( ! $fs->put_contents( $filepath, $content . "\n", FS_CHMOD_FILE ) ) {
			return false;
		}
		FilesystemHelper::make_group_writable( $filepath );

		// Log only meaningful context keys.
		$log_context = array_filter(
			array(
				'user_id'    => $context['user_id'] ?? null,
				'agent_slug' => $context['agent_slug'] ?? null,
				'agent_id'   => $context['agent_id'] ?? null,
				'date'       => $context['date'] ?? null,
			),
			function ( $v ) {
				return null !== $v && '' !== $v && 0 !== $v;
			}
		);

		do_action(
			'datamachine_log',
			'info',
			sprintf( 'Scaffolded %s.', $filename ),
			array(
				'filename' => $filename,
				'filepath' => $filepath,
				'context'  => $log_context,
			)
		);

		return true;
	}
}
