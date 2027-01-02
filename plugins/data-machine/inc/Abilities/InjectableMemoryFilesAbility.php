<?php
/**
 * Injectable Memory Files Ability
 *
 * Exposes — as a queryable list — the memory files registered for injection
 * for a given agent, resolved to absolute on-disk paths plus metadata. This is
 * the same "which registered files should be in agent context?" answer that
 * CoreMemoryFilesDirective computes internally for Data Machine's own AI calls,
 * surfaced so other consumers can ask for it.
 *
 * AGNOSTIC BY CONTRACT: this ability answers only a question about Data
 * Machine's OWN registry state. It knows nothing about how the list is
 * consumed — no session host, runtime, or config-file format. It emits generic
 * resolved paths + metadata; the consumer decides what to do with them.
 *
 * @package DataMachine\Abilities
 * @see https://github.com/Extra-Chill/data-machine/issues/2568
 */

namespace DataMachine\Abilities;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\PluginSettings;
use DataMachine\Core\FilesRepository\AgentMemory;
use DataMachine\Engine\AI\MemoryFileRegistry;
use DataMachine\Engine\Agents\PersistedAgentProjector;

defined( 'ABSPATH' ) || exit;

class InjectableMemoryFilesAbility {

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbility();
		self::$registered = true;
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/list-injectable-memory-files',
				array(
					'label'               => 'List Injectable Memory Files',
					'description'         => 'List the memory files registered for injection for an agent that exist in the active memory store, with layer metadata and each file\'s on-disk path, optionally with each file\'s content. A file supplied by a plugin\'s memory store may have no copy at that path. The agent comes with its avatar URL (empty when it has none) and the provider and model it runs on in the agent mode. Agnostic to how the list is consumed.',
					'category'            => 'datamachine-memory',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent_id'        => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => 'Agent ID. Takes priority over user_id when provided. Without agent_id, agent_slug or user_id, the calling user\'s active agent.',
							),
							'agent_slug'      => array(
								'type'        => 'string',
								'description' => 'Agent slug, instead of agent_id. Files are scoped to the agent\'s owner unless user_id is provided. A slug no agent has is an error.',
							),
							'user_id'         => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID for multi-agent scoping. Defaults to 0 (shared agent).',
								'default'     => 0,
							),
							'include_content' => array(
								'type'        => 'boolean',
								'description' => 'Include each file\'s content, as datamachine/get-agent-memory returns it for the same scope.',
								'default'     => false,
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'agent'   => array(
								'anyOf' => array(
									array(
										'type'       => 'object',
										'properties' => array(
											'agent_id'   => array( 'type' => 'integer' ),
											'agent_slug' => array( 'type' => 'string' ),
											'agent_name' => array( 'type' => 'string' ),
											'icon_url'   => array( 'type' => 'string' ),
											'model'      => array(
												'type' => 'object',
												'properties' => array(
													'provider' => array( 'type' => 'string' ),
													'model'    => array( 'type' => 'string' ),
												),
											),
										),
									),
									array( 'type' => 'null' ),
								),
							),
							'files'   => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'filename' => array( 'type' => 'string' ),
										'layer'    => array( 'type' => 'string' ),
										'path'     => array( 'type' => 'string' ),
										'priority' => array( 'type' => 'integer' ),
										'content'  => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
					'execute_callback'    => array( self::class, 'listInjectableFiles' ),
					'permission_callback' => fn() => PermissionHelper::can_manage(),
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
	 * Resolve the agent's injectable memory files to absolute paths.
	 *
	 * Queries the registry for files marked always-injected across the
	 * interactive injection contexts (agent identity, agent memory, user
	 * profile) plus all-mode shared/network files — the same union
	 * CoreMemoryFilesDirective would inject — then resolves each to an
	 * absolute path and keeps only those that exist on disk.
	 *
	 * With include_content, each entry also carries the file's content, read
	 * the same way as AgentMemoryAbilities::getMemory for the same scope, so a
	 * consumer gets the whole context in one call.
	 *
	 * Without agent_id, agent_slug or user_id, the scope is the calling user's
	 * active agent, as datamachine/get-active-agent resolves it. A named agent
	 * never falls back to the active one, so a runtime starting one of a site's
	 * agents can't be given another's memory. The result's agent
	 * is the agent the files were resolved for, or null when there is none.
	 *
	 * @param array $input Input parameters.
	 * @return array{success: bool, agent: array{agent_id: int, agent_slug: string, agent_name: string, icon_url: string, model: mixed}|null, files: array<int, array{filename: string, layer: string, path: string, priority: int, content?: string}>}|\WP_Error
	 */
	public static function listInjectableFiles( array $input ): array|\WP_Error {
		$agent_id = (int) ( $input['agent_id'] ?? 0 );
		$user_id  = (int) ( $input['user_id'] ?? 0 );

		// The user the caller named; an owner filled in below is not a request for that user.
		$named_user_id = $user_id;
		if ( isset( $input['agent_slug'] ) ) {
			$named = ( new Agents() )->get_by_slug( (string) $input['agent_slug'] );
			if ( ! $named ) {
				return new \WP_Error( 'agent_not_found', 'No agent has this slug.', array( 'status' => 404 ) );
			}
			if ( 0 !== $agent_id && (int) $named['agent_id'] !== $agent_id ) {
				return new \WP_Error( 'agent_mismatch', 'agent_id and agent_slug name different agents.', array( 'status' => 400 ) );
			}
			$agent_id = (int) $named['agent_id'];
			$user_id  = 0 !== $user_id ? $user_id : (int) $named['owner_id'];
		}
		if ( 0 === $agent_id && 0 === $user_id ) {
			$active = AgentAbilities::getActiveAgent( array() );
			if ( is_wp_error( $active ) ) {
				return $active;
			}
			if ( is_array( $active['agent'] ?? null ) ) {
				$agent_id = (int) $active['agent']['agent_id'];
				$user_id  = (int) $active['agent']['owner_id'];
			}
		} elseif ( ! MemoryScopeAccess::can_access( $named_user_id, $agent_id ) ) {
			return new \WP_Error(
				'memory_scope_denied',
				'You do not have permission to access memory for this user or agent.',
				array( 'status' => 403 )
			);
		}

		// Non-operators only ever see their own user layer.
		if ( ! MemoryScopeAccess::is_operator() ) {
			$user_id = PermissionHelper::acting_user_id();
		}

		$agent = null;
		$row   = $agent_id > 0 ? ( new Agents() )->get_agent( $agent_id ) : null;
		if ( $row ) {
			$agent = array(
				'agent_id'   => (int) $row['agent_id'],
				'agent_slug' => (string) $row['agent_slug'],
				'agent_name' => (string) $row['agent_name'],
				'icon_url'   => PersistedAgentProjector::definition_from_row( $row )['icon_url'],
				'model'      => PluginSettings::resolveModelForAgentMode( (int) $row['agent_id'], 'agent' ),
			);
		}

		$injection_contexts = array(
			MemoryFileRegistry::INJECTION_AGENT_IDENTITY,
			MemoryFileRegistry::INJECTION_AGENT_MEMORY,
			MemoryFileRegistry::INJECTION_USER_PROFILE,
		);

		// Pass the all-mode marker so shared/network files registered with
		// modes => array( MODE_ALL ) are included alongside the
		// injection-context-gated agent/user files.
		$registered = MemoryFileRegistry::get_for_modes(
			array( MemoryFileRegistry::MODE_ALL ),
			$injection_contexts
		);

		$include_content = ! empty( $input['include_content'] );
		$files           = array();
		foreach ( $registered as $filename => $meta ) {
			$layer  = $meta['layer'] ?? MemoryFileRegistry::LAYER_AGENT;
			$memory = new AgentMemory( $user_id, $agent_id, $filename, $layer );

			// The active memory store decides what exists, as it does for every read, so a
			// file a plugin's store supplies is listed even with no copy on disk.
			if ( ! $memory->exists() ) {
				continue;
			}

			$file = array(
				'filename' => $filename,
				'layer'    => $layer,
				'path'     => $memory->get_file_path(),
				'priority' => (int) ( $meta['priority'] ?? 50 ),
			);

			if ( $include_content ) {
				$read = AgentMemoryAbilities::getMemory(
					array(
						'file'     => $filename,
						'agent_id' => $agent_id > 0 ? $agent_id : null,
						'user_id'  => $user_id,
					)
				);
				if ( is_wp_error( $read ) ) {
					return $read;
				}
				$file['content'] = (string) ( $read['content'] ?? '' );
			}

			$files[] = $file;
		}

		// Stable order by registry priority (lower loads first), matching
		// the directive's load order.
		usort(
			$files,
			static fn( array $a, array $b ): int => $a['priority'] <=> $b['priority']
		);

		return array(
			'success' => true,
			'agent'   => $agent,
			'files'   => $files,
		);
	}
}
