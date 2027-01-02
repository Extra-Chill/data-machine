<?php
/**
 * Agent Memory Abilities
 *
 * WordPress 6.9 Abilities API primitives for agent memory operations.
 * Provides section-level read/write access to any agent file.
 *
 * @package DataMachine\Abilities
 * @since 0.30.0
 * @since 0.45.0 Added file parameter to all abilities for any-file support.
 */

namespace DataMachine\Abilities;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\FilesRepository\AgentMemory;
use DataMachine\Core\Database\Agents\AgentAccess;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Engine\AI\DataMachineAgentConsentPolicy;
use DataMachine\Engine\AI\Memory\MemorySectionPendingAction;
use DataMachine\Engine\AI\Memory\SelfMemoryWritePolicy;

defined( 'ABSPATH' ) || exit;

class AgentMemoryAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbilities();
		MemorySectionPendingAction::register();
		self::$registered = true;
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/get-agent-memory',
				array(
					'label'               => 'Get Agent Memory',
					'description'         => 'Read agent file content — full file or a specific section. Supports any agent file (MEMORY.md, SOUL.md, USER.md, etc.).',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent_id' => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => 'Agent ID for agent-scoped memory. Takes priority over user_id when provided.',
							),
							'user_id'  => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
							'file'     => array(
								'type'        => 'string',
								'description' => 'Target file (e.g. MEMORY.md, SOUL.md, USER.md). Defaults to MEMORY.md.',
								'default'     => 'MEMORY.md',
							),
							'section'  => array(
								'type'        => 'string',
								'description' => 'Section name to read (without ##). If omitted, returns the full file.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'            => array( 'type' => 'boolean' ),
							'content'            => array( 'type' => 'string' ),
							'section'            => array( 'type' => 'string' ),
							'message'            => array( 'type' => 'string' ),
							'available_sections' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						),
					),
					'execute_callback'    => array( self::class, 'getMemory' ),
					'permission_callback' => array( self::class, 'checkMemoryPermission' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
						'annotations'          => array( 'readonly' => true ),
					),
				)
			);

			wp_register_ability(
				'datamachine/update-agent-memory',
				array(
					'label'               => 'Update Agent Memory',
					'description'         => 'Write to a specific section of an agent file — set (replace) or append. Supports any agent file.',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent_id' => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => 'Agent ID for agent-scoped memory. Takes priority over user_id when provided.',
							),
							'user_id'  => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
							'file'     => array(
								'type'        => 'string',
								'description' => 'Target file (e.g. MEMORY.md, SOUL.md, USER.md). Defaults to MEMORY.md.',
								'default'     => 'MEMORY.md',
							),
							'section'  => array(
								'type'        => 'string',
								'description' => 'Section name (without ##). Created if it does not exist.',
							),
							'content'  => array(
								'type'        => 'string',
								'description' => 'Content to write to the section.',
							),
							'mode'     => array(
								'type'        => 'string',
								'enum'        => array( 'set', 'append' ),
								'description' => 'Write mode: "set" replaces section content, "append" adds to end.',
							),
						),
						'required'   => array( 'section', 'content', 'mode' ),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'message' => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'updateMemory' ),
					'permission_callback' => array( self::class, 'checkMemoryPermission' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			wp_register_ability(
				'datamachine/write-self-memory',
				array(
					'label'               => 'Write Self Memory',
					'description'         => 'Policy-constrained write to the current agent\'s operational memory. Cross-agent writes and durable facts are denied by default.',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent_id'          => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => 'Optional target agent. Defaults to the current acting agent; other agents require explicit delegation.',
							),
							'file'              => array(
								'type'        => 'string',
								'description' => 'Target memory file. Defaults to MEMORY.md.',
								'default'     => 'MEMORY.md',
							),
							'section'           => array(
								'type'        => 'string',
								'description' => 'Section name to create or update.',
							),
							'section_type'      => array(
								'type'        => 'string',
								'description' => 'Operational section type, such as operating_note, source_quirk, run_lesson, or task_note.',
								'default'     => 'operating_note',
							),
							'content'           => array(
								'type'        => 'string',
								'description' => 'Operational memory content to write.',
							),
							'mode'              => array(
								'type'        => 'string',
								'enum'        => array( 'set', 'append' ),
								'description' => 'Write mode. Defaults to append.',
								'default'     => 'append',
							),
							'reason'            => array(
								'type'        => 'string',
								'description' => 'Why this operational note should be recorded.',
							),
							'requires_approval' => array(
								'type'        => 'boolean',
								'description' => 'Force PendingAction preview instead of direct write.',
								'default'     => false,
							),
						),
						'required'   => array( 'section', 'content' ),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'    => array( 'type' => 'boolean' ),
							'message'    => array( 'type' => 'string' ),
							'error'      => array( 'type' => 'string' ),
							'error_code' => array( 'type' => 'string' ),
							'staged'     => array( 'type' => 'boolean' ),
							'action_id'  => array( 'type' => 'string' ),
							'preview'    => array( 'type' => 'object' ),
						),
					),
					'execute_callback'    => array( self::class, 'writeSelfMemory' ),
					'permission_callback' => fn() => PermissionHelper::can( 'use_tools' ) || PermissionHelper::can( 'create_own_agent' ) || PermissionHelper::can_manage(),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			wp_register_ability(
				'datamachine/search-agent-memory',
				array(
					'label'               => 'Search Agent Memory',
					'description'         => 'Search across agent file content. Returns matching lines with context, grouped by section. Supports any agent file.',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'query' ),
						'properties' => array(
							'agent_id' => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => 'Agent ID for agent-scoped memory. Takes priority over user_id when provided.',
							),
							'user_id'  => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
							'file'     => array(
								'type'        => 'string',
								'description' => 'Target file to search (e.g. MEMORY.md, SOUL.md). Defaults to MEMORY.md.',
								'default'     => 'MEMORY.md',
							),
							'query'    => array(
								'type'        => 'string',
								'description' => 'Search term (case-insensitive substring match).',
							),
							'section'  => array(
								'type'        => 'string',
								'description' => 'Optional section name to limit search to (without ##).',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'     => array( 'type' => 'boolean' ),
							'query'       => array( 'type' => 'string' ),
							'match_count' => array( 'type' => 'integer' ),
							'matches'     => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'section' => array( 'type' => 'string' ),
										'line'    => array( 'type' => 'integer' ),
										'content' => array( 'type' => 'string' ),
										'context' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
					'execute_callback'    => array( self::class, 'searchMemory' ),
					'permission_callback' => array( self::class, 'checkMemoryPermission' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
						'annotations'          => array( 'readonly' => true ),
					),
				)
			);

			wp_register_ability(
				'datamachine/list-agent-memory-sections',
				array(
					'label'               => 'List Agent Memory Sections',
					'description'         => 'List all section headers in an agent file. Supports any agent file.',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent_id' => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => 'Agent ID for agent-scoped memory. Takes priority over user_id when provided.',
							),
							'user_id'  => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
							'file'     => array(
								'type'        => 'string',
								'description' => 'Target file (e.g. MEMORY.md, SOUL.md, USER.md). Defaults to MEMORY.md.',
								'default'     => 'MEMORY.md',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'  => array( 'type' => 'boolean' ),
							'sections' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'message'  => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'listSections' ),
					'permission_callback' => array( self::class, 'checkMemoryPermission' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
						'annotations'          => array( 'readonly' => true ),
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Permission callback for get/update/search/list agent memory.
	 *
	 * Management callers pass here; resolveMemory() then limits non-operators
	 * to their own user scope and to agents they can access. Team seats holding
	 * use_tools may additionally access their own user-scoped memory (see
	 * canAccessOwnUserMemory()).
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function checkMemoryPermission( $input = null ): bool {
		return PermissionHelper::can_manage() || self::canAccessOwnUserMemory( $input );
	}

	/**
	 * Whether the caller may access its own user-scoped memory file.
	 *
	 * Allowed when the target file resolves to the user or principal layer
	 * (e.g. USER_MEMORY.md), the requested user_id is absent/0 or equals the
	 * acting user, and the caller holds use_tools. Agent, shared, and network
	 * layer files (MEMORY.md, SOUL.md, ...) and other users' files still
	 * require can_manage().
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function canAccessOwnUserMemory( $input = null ): bool {
		$input    = is_array( $input ) ? $input : array();
		$filename = isset( $input['file'] ) && is_string( $input['file'] ) && '' !== $input['file'] ? $input['file'] : 'MEMORY.md';
		if ( ! AgentMemory::is_valid_filename( $filename ) ) {
			return false;
		}
		$layer = AgentMemory::resolve_layer_for( $filename );

		if ( ! in_array(
			$layer,
			array(
				\DataMachine\Engine\AI\MemoryFileRegistry::LAYER_USER,
				\DataMachine\Engine\AI\MemoryFileRegistry::LAYER_PRINCIPAL,
			),
			true
		) ) {
			return false;
		}

		$acting_user_id = PermissionHelper::acting_user_id();
		if ( $acting_user_id <= 0 ) {
			return false;
		}

		$requested_user_id = (int) ( $input['user_id'] ?? 0 );
		if ( $requested_user_id > 0 && $requested_user_id !== $acting_user_id ) {
			return false;
		}

		return PermissionHelper::can( 'use_tools' );
	}

	/**
	 * Read agent file — full file or a specific section.
	 *
	 * @param array $input Input parameters.
	 * @return array Result.
	 */
	public static function getMemory( array $input ): array|\WP_Error {
		$memory = self::resolveMemory( $input );
		if ( is_wp_error( $memory ) ) {
			return $memory;
		}
		$section = $input['section'] ?? null;

		if ( null === $section || '' === $section ) {
			return self::memoryResult( $memory->get_all(), 'agent_memory_read_failed' );
		}

		return self::memoryResult( $memory->get_section( $section ), 'agent_memory_read_failed' );
	}

	/**
	 * Update agent file — set or append to a section.
	 *
	 * @param array $input Input parameters.
	 * @return array Result.
	 */
	public static function updateMemory( array $input ): array|\WP_Error {
		$memory = self::resolveMemory( $input, true );
		if ( is_wp_error( $memory ) ) {
			return $memory;
		}
		$scope = $memory->get_scope();

		$consent_decision = DataMachineAgentConsentPolicy::get()->can_store_memory(
			array(
				'mode'               => 'ability',
				'interactive'        => true,
				'permission_granted' => self::checkMemoryPermission( $input ),
				'agent_id'           => $scope->agent_id,
				'user_id'            => $scope->user_id,
			)
		);
		if ( ! $consent_decision->is_allowed() ) {
			return new \WP_Error(
				'memory_consent_denied',
				'Memory write consent denied.',
				array(
					'status'           => 403,
					'consent_decision' => $consent_decision->to_array(),
					'agent_id'         => $scope->agent_id,
					'user_id'          => $scope->user_id,
				)
			);
		}

		$section = $input['section'];
		$content = $input['content'];
		$mode    = $input['mode'];

		// Check editability for non-MEMORY.md files.
		$filename = $scope->filename;
		if ( 'MEMORY.md' !== $filename ) {
			$editable = \DataMachine\Engine\AI\MemoryFileRegistry::is_editable( $filename );
			if ( ! $editable ) {
				$edit_cap = \DataMachine\Engine\AI\MemoryFileRegistry::get_edit_capability( $filename );
				if ( is_string( $edit_cap ) ) {
					return new \WP_Error(
						'memory_file_not_editable',
						sprintf(
							'File %s requires capability \'%s\' to edit. Pass --user=<admin-id> or run as an authenticated admin.',
							$filename,
							$edit_cap
						),
						array(
							'status'              => 403,
							'file'                => $filename,
							'required_capability' => $edit_cap,
						)
					);
				}
				return new \WP_Error(
					'memory_file_read_only',
					sprintf( 'File %s is read-only and cannot be edited via section write.', $filename ),
					array(
						'status' => 403,
						'file'   => $filename,
					)
				);
			}
		}

		if ( 'append' === $mode ) {
			return self::memoryResult( $memory->append_to_section( $section, $content ), 'agent_memory_write_failed' );
		}

		return self::memoryResult( $memory->set_section( $section, $content ), 'agent_memory_write_failed' );
	}

	/**
	 * Delete an agent file section.
	 *
	 * @param array $input Input parameters.
	 * @return array Result.
	 */
	public static function deleteMemorySection( array $input ): array|\WP_Error {
		$memory = self::resolveMemory( $input, true );
		if ( is_wp_error( $memory ) ) {
			return $memory;
		}
		$scope = $memory->get_scope();

		$consent_decision = DataMachineAgentConsentPolicy::get()->can_store_memory(
			array(
				'mode'               => 'ability',
				'interactive'        => true,
				'permission_granted' => PermissionHelper::can_manage(),
				'agent_id'           => $scope->agent_id,
				'user_id'            => $scope->user_id,
			)
		);
		if ( ! $consent_decision->is_allowed() ) {
			return new \WP_Error(
				'memory_consent_denied',
				'Memory delete consent denied.',
				array(
					'status'           => 403,
					'consent_decision' => $consent_decision->to_array(),
					'agent_id'         => $scope->agent_id,
					'user_id'          => $scope->user_id,
				)
			);
		}

		$filename = $scope->filename;
		if ( 'MEMORY.md' !== $filename && ! \DataMachine\Engine\AI\MemoryFileRegistry::is_editable( $filename ) ) {
			return new \WP_Error(
				'memory_file_read_only',
				sprintf( 'File %s is read-only and cannot be edited via section delete.', $filename ),
				array(
					'status' => 403,
					'file'   => $filename,
				)
			);
		}

		return self::memoryResult( $memory->delete_section( (string) $input['section'] ), 'agent_memory_delete_failed' );
	}

	/**
	 * Policy-constrained write to the current agent's own operational memory.
	 *
	 * @param array $input Input parameters.
	 * @return array Result.
	 */
	public static function writeSelfMemory( array $input ): array|\WP_Error {
		$result = SelfMemoryWritePolicy::execute( $input );
		if ( ! empty( $result['success'] ) ) {
			return $result;
		}

		$code   = sanitize_key( (string) ( $result['error_code'] ?? 'self_memory_write_failed' ) );
		$status = 'missing_required_input' === $code ? 400 : 403;
		if ( ! str_ends_with( $code, '_denied' ) && ! in_array( $code, array( 'missing_agent_context', 'cross_agent_denied', 'missing_required_input' ), true ) ) {
			$status = 500;
		}

		return new \WP_Error(
			$code,
			(string) ( $result['error'] ?? $result['message'] ?? 'Self-memory write failed.' ),
			array_merge( $result, array( 'status' => $status ) )
		);
	}

	/**
	 * Search agent file content.
	 *
	 * @param array $input Input parameters with 'query' and optional 'section'.
	 * @return array Search results.
	 */
	public static function searchMemory( array $input ): array|\WP_Error {
		$memory = self::resolveMemory( $input );
		if ( is_wp_error( $memory ) ) {
			return $memory;
		}
		$query   = $input['query'];
		$section = $input['section'] ?? null;

		return self::memoryResult( $memory->search( $query, $section ), 'agent_memory_search_failed' );
	}

	/**
	 * List all section headers in an agent file.
	 *
	 * @param array $input Input parameters.
	 * @return array Result.
	 */
	public static function listSections( array $input ): array|\WP_Error {
		$memory = self::resolveMemory( $input );
		if ( is_wp_error( $memory ) ) {
			return $memory;
		}
		return self::memoryResult( $memory->get_sections(), 'agent_memory_list_sections_failed' );
	}

	/** Convert the legacy memory service result at the registered callback boundary. */
	private static function memoryResult( array $result, string $code ): array|\WP_Error {
		if ( ! empty( $result['success'] ) ) {
			return $result;
		}

		$message = (string) ( $result['message'] ?? 'Agent memory operation failed.' );
		$status  = str_contains( strtolower( $message ), 'not found' ) || str_contains( strtolower( $message ), 'does not exist' ) ? 404 : 500;

		return new \WP_Error( $code, $message, array_merge( $result, array( 'status' => $status ) ) );
	}

	/**
	 * Resolve an AgentMemory instance from input parameters.
	 *
	 * Writes to user-scoped layers (user, principal) refuse rather than
	 * redirect when the requested user differs from the resolved one, so a
	 * caller can never silently clobber another person's private memory.
	 *
	 * @since 0.45.0
	 * @param array $input    Input parameters with optional user_id, agent_id, file.
	 * @param bool  $is_write Whether the caller intends to mutate the file.
	 * @return AgentMemory|\WP_Error
	 */
	private static function resolveMemory( array $input, bool $is_write = false ): AgentMemory|\WP_Error {
		$requested_user_id = (int) ( $input['user_id'] ?? 0 );
		$user_id           = $requested_user_id;
		$agent_id          = (int) ( $input['agent_id'] ?? 0 );
		$filename          = $input['file'] ?? 'MEMORY.md';
		$filename          = is_string( $filename ) && '' !== $filename ? $filename : 'MEMORY.md';
		$filename_error    = AgentMemory::filename_error( $filename );
		if ( null !== $filename_error ) {
			return new \WP_Error( 'invalid_memory_filename', $filename_error, array( 'status' => 400 ) );
		}

		$principal   = PermissionHelper::get_execution_principal();
		$layer       = AgentMemory::resolve_layer_for( $filename );
		$user_scoped = in_array(
			$layer,
			array(
				\DataMachine\Engine\AI\MemoryFileRegistry::LAYER_USER,
				\DataMachine\Engine\AI\MemoryFileRegistry::LAYER_PRINCIPAL,
			),
			true
		);

		if ( null !== $principal ) {
			if ( $is_write && $user_scoped && $requested_user_id > 0 && (int) $principal->acting_user_id !== $requested_user_id ) {
				return new \WP_Error(
					'memory_user_scope_mismatch',
					sprintf(
						'Refusing to write %s for user %d: the resolved acting user is %d.',
						$filename,
						$requested_user_id,
						(int) $principal->acting_user_id
					),
					array( 'status' => 403 )
				);
			}

			$user_id  = $principal->acting_user_id;
			$agent_id = self::resolvePrincipalAgentId( $principal->effective_agent_id );
		}

		// Principal scope was applied above; only principal-less callers are checked here.
		$is_restricted = null === $principal && ! MemoryScopeAccess::is_operator();
		if ( $is_restricted ) {
			$acting_user_id = PermissionHelper::acting_user_id();

			// Non-operators may only address their own user scope.
			if ( $requested_user_id > 0 && $requested_user_id !== $acting_user_id ) {
				return new \WP_Error(
					'memory_user_scope_mismatch',
					sprintf(
						'Refusing to access %s for user %d: the acting user is %d.',
						$filename,
						$requested_user_id,
						$acting_user_id
					),
					array( 'status' => 403 )
				);
			}

			// Agent-layer files belong to the named agent; writing needs a higher role.
			if (
				\DataMachine\Engine\AI\MemoryFileRegistry::LAYER_AGENT === $layer
				&& ! MemoryScopeAccess::can_access( 0, $agent_id, $is_write ? 'operator' : 'viewer' )
			) {
				return new \WP_Error(
					'memory_agent_access_denied',
					sprintf( 'User %d has no access to agent %d.', $acting_user_id, $agent_id ),
					array( 'status' => 403 )
				);
			}

			// Self-scoped callers that omit user_id target their own file.
			$user_id = $acting_user_id;
		}

		if ( null === $principal && \DataMachine\Engine\AI\MemoryFileRegistry::LAYER_PRINCIPAL === $layer && $user_id > 0 ) {
			if ( $agent_id <= 0 ) {
				// User-authenticated REST/MCP calls carry no principal; resolve the
				// agent the user works with instead of failing (#4263).
				$resolved_agent = self::resolveUserAgentId( $user_id );
				if ( is_wp_error( $resolved_agent ) ) {
					return $resolved_agent;
				}
				$agent_id = $resolved_agent;
			} elseif ( $is_restricted && ! self::userCanAccessAgent( $user_id, $agent_id ) ) {
				return new \WP_Error(
					'memory_agent_access_denied',
					sprintf( 'User %d has no access to agent %d.', $user_id, $agent_id ),
					array( 'status' => 403 )
				);
			}
		}

		if ( \DataMachine\Engine\AI\MemoryFileRegistry::LAYER_PRINCIPAL === $layer && ( $user_id <= 0 || $agent_id <= 0 ) ) {
			return new \WP_Error(
				'principal_memory_scope_unavailable',
				'Principal memory requires an authenticated user and effective agent.',
				array( 'status' => 403 )
			);
		}

		return new AgentMemory( $user_id, $agent_id, $filename );
	}

	/**
	 * Resolve the agent whose principal memory a user addresses when no agent is given.
	 *
	 * Order: the acting agent (agent token context), the single agent the user
	 * owns, the single agent the user owns or holds an access grant to, then
	 * the site's default agent when the user can access it. Never returns an
	 * agent the user cannot access.
	 *
	 * @param int $user_id WordPress user whose memory is addressed.
	 * @return int|\WP_Error Agent ID, or principal_memory_scope_unavailable when
	 *                       no single accessible agent can be chosen.
	 */
	public static function resolveUserAgentId( int $user_id ): int|\WP_Error {
		$acting_agent_id = (int) ( PermissionHelper::get_acting_agent_id() ?? 0 );
		if ( $acting_agent_id > 0 ) {
			return $acting_agent_id;
		}

		$accessible = array();
		if ( $user_id > 0 ) {
			$owned = array_map(
				static fn( array $agent ): int => (int) ( $agent['agent_id'] ?? 0 ),
				( new Agents() )->get_all_by_owner_id( $user_id )
			);
			$owned = array_values( array_unique( array_filter( $owned ) ) );
			if ( 1 === count( $owned ) ) {
				return $owned[0];
			}

			$granted    = array_map( 'intval', ( new AgentAccess() )->get_agent_ids_for_user( $user_id, 'viewer' ) );
			$accessible = array_values( array_unique( array_filter( array_merge( $owned, $granted ) ) ) );
			if ( 1 === count( $accessible ) ) {
				return $accessible[0];
			}

			$default_agent    = ( new Agents() )->get_by_owner_id( DirectoryManager::get_default_agent_user_id() );
			$default_agent_id = (int) ( $default_agent['agent_id'] ?? 0 );
			if ( $default_agent_id > 0 && in_array( $default_agent_id, $accessible, true ) ) {
				return $default_agent_id;
			}
		}

		$message = empty( $accessible )
			? sprintf( 'Principal memory requires an effective agent, and user %d has no accessible agent. Pass agent_id for an agent this user can access.', $user_id )
			: sprintf( 'Principal memory requires an effective agent, and user %d can access several agents (%s). Pass agent_id to choose one.', $user_id, implode( ', ', $accessible ) );

		return new \WP_Error(
			'principal_memory_scope_unavailable',
			$message,
			array(
				'status'               => 403,
				'accessible_agent_ids' => $accessible,
			)
		);
	}

	/** Whether a user owns or holds an access grant to an agent. */
	private static function userCanAccessAgent( int $user_id, int $agent_id ): bool {
		$agent = ( new Agents() )->get_agent( $agent_id );
		if ( null === $agent ) {
			return false;
		}

		return (int) ( $agent['owner_id'] ?? 0 ) === $user_id || ( new AgentAccess() )->user_can_access( $agent_id, $user_id );
	}

	/**
	 * Resolve the numeric Data Machine agent represented by an Agents API principal.
	 *
	 * Shared with DailyMemoryAbilities so both memory surfaces derive scope
	 * from the principal the same way.
	 *
	 * @param string $effective_agent_id Principal effective agent identifier.
	 * @return int
	 */
	public static function resolvePrincipalAgentId( string $effective_agent_id ): int {
		if ( str_starts_with( $effective_agent_id, 'agent:' ) ) {
			$effective_agent_id = substr( $effective_agent_id, 6 );
		}

		if ( ctype_digit( $effective_agent_id ) ) {
			return (int) $effective_agent_id;
		}

		$agent = ( new Agents() )->get_by_slug( sanitize_title( $effective_agent_id ) );
		if ( null !== $agent ) {
			return (int) $agent['agent_id'];
		}

		return (int) ( PermissionHelper::get_acting_agent_id() ?? 0 );
	}
}
