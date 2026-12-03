<?php
/**
 * System Task Abilities
 *
 * Abilities API primitives for the system task registry and system task
 * prompt overrides: list tasks with run history, list editable prompts, and
 * set or reset a prompt override.
 *
 * @package DataMachine\Abilities
 * @since   0.208.0
 */

namespace DataMachine\Abilities;

use DataMachine\Engine\AI\System\SystemTaskPromptRegistry;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachine\Engine\Tasks\TaskRegistry;

defined( 'ABSPATH' ) || exit;

class SystemTaskAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		AbilityRegistration::on_abilities_api_init(
			function (): void {
				$this->registerListTasks();
				$this->registerListPrompts();
				$this->registerSetPrompt();
				$this->registerResetPrompt();
			}
		);
		self::$registered = true;
	}

	/**
	 * Permission callback shared by all system task abilities.
	 *
	 * @return bool
	 */
	public static function checkPermission(): bool {
		return PermissionHelper::can( 'manage_settings' );
	}

	private function registerListTasks(): void {
		wp_register_ability(
			'datamachine/list-system-tasks',
			array(
				'label'               => __( 'List System Tasks', 'data-machine' ),
				'description'         => __( 'List registered system tasks. Takes no input. Returns each task\'s registry metadata plus last_run_at, last_status, and run_count.', 'data-machine' ),
				'category'            => 'datamachine-system',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'tasks'   => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( self::class, 'listTasks' ),
				'permission_callback' => array( self::class, 'checkPermission' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	private function registerListPrompts(): void {
		wp_register_ability(
			'datamachine/list-system-task-prompts',
			array(
				'label'               => __( 'List System Task Prompts', 'data-machine' ),
				'description'         => __( 'List editable system task prompts. Takes no input. Returns each prompt\'s task_type, prompt_key, default text, variables, current override, effective text, and artifact version metadata.', 'data-machine' ),
				'category'            => 'datamachine-system',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'prompts' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( self::class, 'listPrompts' ),
				'permission_callback' => array( self::class, 'checkPermission' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	private function registerSetPrompt(): void {
		wp_register_ability(
			'datamachine/set-system-task-prompt',
			array(
				'label'               => __( 'Set System Task Prompt', 'data-machine' ),
				'description'         => __( 'Save a prompt override for a system task prompt. Input: task_type, prompt_key, and non-empty prompt text. Returns task_type, prompt_key, and the saved override.', 'data-machine' ),
				'category'            => 'datamachine-system',
				'input_schema'        => self::promptInputSchema( true ),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'    => array( 'type' => 'boolean' ),
						'task_type'  => array( 'type' => 'string' ),
						'prompt_key' => array( 'type' => 'string' ),
						'override'   => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( self::class, 'setPrompt' ),
				'permission_callback' => array( self::class, 'checkPermission' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	private function registerResetPrompt(): void {
		wp_register_ability(
			'datamachine/reset-system-task-prompt',
			array(
				'label'               => __( 'Reset System Task Prompt', 'data-machine' ),
				'description'         => __( 'Remove the override for a system task prompt. Input: task_type and prompt_key. Returns task_type, prompt_key, and the default prompt text now in effect.', 'data-machine' ),
				'category'            => 'datamachine-system',
				'input_schema'        => self::promptInputSchema( false ),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'    => array( 'type' => 'boolean' ),
						'task_type'  => array( 'type' => 'string' ),
						'prompt_key' => array( 'type' => 'string' ),
						'default'    => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( self::class, 'resetPrompt' ),
				'permission_callback' => array( self::class, 'checkPermission' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	/**
	 * Input schema for prompt override abilities.
	 *
	 * @param bool $with_prompt Whether the prompt text is required.
	 * @return array<string,mixed>
	 */
	private static function promptInputSchema( bool $with_prompt ): array {
		$properties = array(
			'task_type'  => array(
				'type'        => 'string',
				'description' => __( 'Registered system task type (e.g. daily_memory_generation).', 'data-machine' ),
			),
			'prompt_key' => array(
				'type'        => 'string',
				'description' => __( 'Prompt key within the task.', 'data-machine' ),
			),
		);
		$required   = array( 'task_type', 'prompt_key' );

		if ( $with_prompt ) {
			$properties['prompt'] = array(
				'type'        => 'string',
				'description' => __( 'The prompt override text.', 'data-machine' ),
			);

			$required[] = 'prompt';
		}

		return array(
			'type'       => 'object',
			'required'   => $required,
			'properties' => $properties,
		);
	}

	/**
	 * List registered system tasks with last-run info.
	 *
	 * @param array $input Ability input (unused).
	 * @return array{success:true,tasks:array<int,array>}
	 */
	public static function listTasks( array $input = array() ): array {
		unset( $input );
		$registry  = TaskRegistry::getRegistry();
		$last_runs = self::getLastRuns( array_keys( $registry ) );

		$tasks = array();
		foreach ( $registry as $task_type => $meta ) {
			$last_run = $last_runs[ $task_type ] ?? null;

			$tasks[] = array_merge(
				$meta,
				array(
					'last_run_at' => $last_run ? $last_run['completed_at'] : null,
					'last_status' => $last_run ? $last_run['status'] : null,
					'run_count'   => $last_run ? ( $last_run['run_count'] ?? 0 ) : 0,
				)
			);
		}

		return array(
			'success' => true,
			'tasks'   => $tasks,
		);
	}

	/**
	 * List all editable prompt definitions across system tasks.
	 *
	 * @param array $input Ability input (unused).
	 * @return array{success:true,prompts:array<int,array>}
	 */
	public static function listPrompts( array $input = array() ): array {
		unset( $input );
		$overrides = SystemTask::getAllPromptOverrides();
		$prompts   = array();

		foreach ( TaskRegistry::getHandlers() as $task_type => $handler_class ) {
			if ( ! class_exists( $handler_class ) ) {
				continue;
			}

			$task = new $handler_class();
			if ( ! $task instanceof SystemTask ) {
				continue;
			}

			foreach ( $task->getPromptDefinitions() as $prompt_key => $definition ) {
				/**
				 * Filter prompt variable definitions for the admin UI.
				 *
				 * Allows site code that registers runtime variables via
				 * `datamachine_task_prompt_variables` to also declare them
				 * here so the UI shows them as available placeholders.
				 *
				 * @since 0.44.0
				 * @param array  $variables  Variable name => description map.
				 * @param string $task_type  The system task type.
				 * @param string $prompt_key The prompt key within the task.
				 */
				$variables = apply_filters(
					'datamachine_task_prompt_variable_definitions',
					$definition['variables'],
					$task_type,
					$prompt_key
				);

				$prompts[] = self::formatPrompt(
					$task_type,
					$prompt_key,
					array_merge( $definition, array( 'variables' => $variables ) ),
					self::overrideFor( $overrides, $task_type, $prompt_key )
				);
			}
		}

		return array(
			'success' => true,
			'prompts' => $prompts,
		);
	}

	/**
	 * Save a prompt override.
	 *
	 * @param array $input { task_type, prompt_key, prompt }.
	 * @return array|\WP_Error
	 */
	public static function setPrompt( array $input ): array|\WP_Error {
		$task_type  = sanitize_key( (string) ( $input['task_type'] ?? '' ) );
		$prompt_key = sanitize_key( (string) ( $input['prompt_key'] ?? '' ) );
		$prompt     = (string) ( $input['prompt'] ?? '' );

		$definition = self::resolvePromptDefinition( $task_type, $prompt_key );
		if ( $definition instanceof \WP_Error ) {
			return $definition;
		}

		if ( '' === trim( $prompt ) ) {
			return new \WP_Error(
				'empty_prompt',
				__( 'Prompt text cannot be empty. Use reset-system-task-prompt to restore the default.', 'data-machine' ),
				array( 'status' => 400 )
			);
		}

		return array(
			'success'    => SystemTask::setPromptOverride( $task_type, $prompt_key, $prompt ),
			'task_type'  => $task_type,
			'prompt_key' => $prompt_key,
			'override'   => $prompt,
		);
	}

	/**
	 * Remove a prompt override, restoring the default.
	 *
	 * @param array $input { task_type, prompt_key }.
	 * @return array|\WP_Error
	 */
	public static function resetPrompt( array $input ): array|\WP_Error {
		$task_type  = sanitize_key( (string) ( $input['task_type'] ?? '' ) );
		$prompt_key = sanitize_key( (string) ( $input['prompt_key'] ?? '' ) );

		$definition = self::resolvePromptDefinition( $task_type, $prompt_key );
		if ( $definition instanceof \WP_Error ) {
			return $definition;
		}

		return array(
			'success'    => SystemTask::setPromptOverride( $task_type, $prompt_key, '' ),
			'task_type'  => $task_type,
			'prompt_key' => $prompt_key,
			'default'    => (string) $definition['default'],
		);
	}

	/**
	 * Return a non-empty override for a prompt, or null.
	 *
	 * @param array  $overrides  All overrides keyed by task type then prompt key.
	 * @param string $task_type  Task type.
	 * @param string $prompt_key Prompt key.
	 * @return string|null
	 */
	private static function overrideFor( array $overrides, string $task_type, string $prompt_key ): ?string {
		$override = $overrides[ $task_type ][ $prompt_key ] ?? null;
		return ( is_string( $override ) && '' !== $override ) ? $override : null;
	}

	/**
	 * Format a system task prompt with versioned artifact metadata.
	 *
	 * @param string      $task_type  Task type identifier.
	 * @param string      $prompt_key Prompt key within the task.
	 * @param array       $definition Prompt definition.
	 * @param string|null $override   Local override content.
	 * @return array<string,mixed>
	 */
	private static function formatPrompt( string $task_type, string $prompt_key, array $definition, ?string $override ): array {
		$artifact = SystemTaskPromptRegistry::artifact_from_definition( $task_type, $prompt_key, $definition );
		$resolved = SystemTaskPromptRegistry::resolve_effective_prompt( $task_type, $prompt_key, $artifact, $override );

		return array(
			'task_type'            => $task_type,
			'prompt_key'           => $prompt_key,
			'label'                => $definition['label'],
			'description'          => $definition['description'],
			'default'              => $definition['default'],
			'variables'            => $definition['variables'],
			'has_override'         => null !== $override,
			'override'             => $override,
			'effective'            => $resolved['content'],
			'effective_source'     => $resolved['source'],
			'effective_hash'       => $resolved['content_hash'],
			'artifact_id'          => $resolved['artifact_id'],
			'artifact_type'        => $artifact ? $artifact->artifact_type() : 'prompt',
			'artifact_version'     => $resolved['version'],
			'artifact_source_path' => $artifact ? $artifact->source_path() : '',
			'artifact_hash'        => $artifact ? $artifact->content_hash() : '',
			'artifact_changelog'   => $artifact ? $artifact->version_metadata()['changelog'] : '',
		);
	}

	/**
	 * Resolve and validate a prompt definition by task_type and prompt_key.
	 *
	 * @param string $task_type  Task type identifier.
	 * @param string $prompt_key Prompt key within the task.
	 * @return array|\WP_Error The prompt definition or error.
	 */
	private static function resolvePromptDefinition( string $task_type, string $prompt_key ): array|\WP_Error {
		$handlers = TaskRegistry::getHandlers();

		if ( ! isset( $handlers[ $task_type ] ) ) {
			return new \WP_Error(
				'invalid_task_type',
				// translators: %s: task type identifier.
				sprintf( __( 'Unknown task type: %s', 'data-machine' ), $task_type ),
				array( 'status' => 404 )
			);
		}

		$handler_class = $handlers[ $task_type ];
		$task          = class_exists( $handler_class ) ? new $handler_class() : null;

		if ( ! $task instanceof SystemTask ) {
			return new \WP_Error(
				'invalid_task_class',
				// translators: %s: fully-qualified task handler class name.
				sprintf( __( 'Task handler class is not a SystemTask: %s', 'data-machine' ), $handler_class ),
				array( 'status' => 500 )
			);
		}

		$definitions = $task->getPromptDefinitions();

		if ( ! isset( $definitions[ $prompt_key ] ) ) {
			return new \WP_Error(
				'invalid_prompt_key',
				// translators: 1: prompt key name, 2: task type identifier.
				sprintf( __( 'Unknown prompt key "%1$s" for task type "%2$s".', 'data-machine' ), $prompt_key, $task_type ),
				array( 'status' => 404 )
			);
		}

		return $definitions[ $prompt_key ];
	}

	/**
	 * Get the most recent job and total run count for each task type.
	 *
	 * Queries both system and pipeline_system_task sources so the result
	 * reflects all task executions regardless of trigger path.
	 *
	 * @param array $task_types List of task type identifiers.
	 * @return array<string, array> Task type => { last job row + run_count }.
	 */
	private static function getLastRuns( array $task_types ): array {
		if ( empty( $task_types ) ) {
			return array();
		}

		global $wpdb;
		$table   = $wpdb->prefix . 'datamachine_jobs';
		$results = array();

		foreach ( $task_types as $task_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The system task list requires current job-run state.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT job_id, status, created_at, completed_at
					 FROM %i
					 WHERE source IN ('system', 'pipeline_system_task')
					 AND task_type = %s
					 ORDER BY job_id DESC
					 LIMIT 1",
					$table,
					$task_type
				),
				ARRAY_A
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The system task list requires current job-run state.
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*)
					 FROM %i
					 WHERE source IN ('system', 'pipeline_system_task')
					 AND task_type = %s",
					$table,
					$task_type
				)
			);

			if ( $row ) {
				$row['run_count']      = $count;
				$results[ $task_type ] = $row;
			} elseif ( $count > 0 ) {
				$results[ $task_type ] = array(
					'job_id'       => null,
					'status'       => null,
					'created_at'   => null,
					'completed_at' => null,
					'run_count'    => $count,
				);
			}
		}

		return $results;
	}
}
