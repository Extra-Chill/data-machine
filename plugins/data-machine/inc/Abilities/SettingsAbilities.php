<?php
/**
 * Settings Abilities
 *
 * WordPress 6.9 Abilities API primitives for settings operations.
 * Centralizes plugin settings, scheduling intervals, tool config, and handler defaults.
 *
 * @package DataMachine\Abilities
 */

namespace DataMachine\Abilities;

use DataMachine\Abilities\PermissionHelper;

use DataMachine\Core\NetworkSettings;
use DataMachine\Core\PluginSettings;
use DataMachine\Engine\AI\WpAiClientProviderAdmin;
use DataMachine\Engine\Tasks\RecurringScheduleRegistry;

defined( 'ABSPATH' ) || exit;

class SettingsAbilities {

	/**
	 * Option name for handler defaults storage.
	 */
	const HANDLER_DEFAULTS_OPTION = 'datamachine_handler_defaults';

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
			$this->registerGetSettings();
			$this->registerUpdateSettings();
			$this->registerGetSchedulingIntervals();
			$this->registerGetAiProviders();
			$this->registerListTools();
			$this->registerGetToolConfig();
			$this->registerSaveToolConfig();
			$this->registerGetHandlerDefaults();
			$this->registerUpdateHandlerDefaults();
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	private function registerGetSettings(): void {
		wp_register_ability(
			'datamachine/get-settings',
			array(
				'label'               => __( 'Get Settings', 'data-machine' ),
				'description'         => __( 'Get all plugin settings including AI settings, enabled tools, and masked API keys.', 'data-machine' ),
				'category'            => 'datamachine-settings',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'          => array( 'type' => 'boolean' ),
						'settings'         => array( 'type' => 'object' ),
						'defaults'         => array( 'type' => 'object' ),
						'network_settings' => array( 'type' => 'object' ),
						'global_tools'     => array( 'type' => 'object' ),
						'error'            => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeGetSettings' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array( 'readonly' => true ),
				),
			)
		);
	}

	private function registerUpdateSettings(): void {
		wp_register_ability(
			'datamachine/update-settings',
			array(
				'label'               => __( 'Update Settings', 'data-machine' ),
				'description'         => __( 'Partial update of plugin settings. Only provided fields are updated. Also accepts, as a boolean, the enabled_setting key of any registered recurring schedule.', 'data-machine' ),
				'category'            => 'datamachine-settings',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'cleanup_job_data_on_failure'    => array( 'type' => 'boolean' ),
						'file_retention_days'            => array( 'type' => 'integer' ),
						'alt_text_auto_generate_enabled' => array( 'type' => 'boolean' ),
						'conversation_titles_enabled'    => array( 'type' => 'boolean' ),
						'problem_flow_threshold'         => array( 'type' => 'integer' ),
						'flows_per_page'                 => array( 'type' => 'integer' ),
						'jobs_per_page'                  => array( 'type' => 'integer' ),
						'daily_memory_enabled'           => array( 'type' => 'boolean' ),
						'wake_briefing_enabled'          => array( 'type' => 'boolean' ),
						'wake_briefing_scope'            => array( 'type' => 'string' ),
						'default_provider'               => array( 'type' => 'string' ),
						'default_model'                  => array( 'type' => 'string' ),
						'default_agent'                  => array(
							'type'        => 'string',
							'description' => 'Default agent slug or ID for authenticated human REST requests. Requires operator access. Empty disables the default; X-Datamachine-Agent overrides it.',
						),
						'system_agent_slug'              => array(
							'type'        => 'string',
							'description' => 'Explicit agent slug that owns attribution for system/ability-triggered tasks (alt text, meta descriptions, internal linking). Overrides the owner active-agent/single-agent fallback chain. Empty string clears the override.',
						),
						'mode_models'                    => array(
							'type'        => 'object',
							'description' => 'Per-mode provider/model overrides keyed by mode id',
						),
						'max_turns'                      => array( 'type' => 'integer' ),
						'wp_ai_client_connect_timeout'   => array(
							'type'        => 'number',
							'description' => 'Connection timeout in seconds for wp-ai-client provider requests.',
						),
						'wp_ai_client_request_timeout'   => array(
							'type'        => 'number',
							'description' => 'Full request timeout in seconds for wp-ai-client provider requests.',
						),
						'pipeline_ai_concurrency_limit'  => array(
							'type'        => 'integer',
							'description' => 'Site-wide maximum number of concurrent pipeline AI provider calls.',
						),
						'pipeline_ai_provider_concurrency_limits' => array(
							'type'        => 'object',
							'description' => 'Optional per-provider pipeline AI concurrency limits keyed by provider slug. Values above 0 add a provider-specific cap in addition to the site-wide cap.',
						),
						'pipeline_ai_throttle_delay'     => array(
							'type'        => 'integer',
							'description' => 'Seconds before a pipeline AI job retries after the AI concurrency limit is saturated.',
						),
						'disabled_tools'                 => array( 'type' => 'object' ),
						'ai_provider_keys'               => array( 'type' => 'object' ),
						'queue_tuning'                   => array(
							'type'        => 'object',
							'description' => 'Queue tuning — admission side (max_active_jobs caps how many in-flight jobs DM admits before deferring new scheduler runs), producer side (chunk_size/chunk_delay control how DM creates child jobs) and consumer side (concurrent_batches/batch_size/time_limit control how Action Scheduler drains them).',
							'properties'  => array(
								'max_active_jobs'    => array( 'type' => 'integer' ),
								'concurrent_batches' => array( 'type' => 'integer' ),
								'batch_size'         => array( 'type' => 'integer' ),
								'time_limit'         => array( 'type' => 'integer' ),
								'chunk_size'         => array( 'type' => 'integer' ),
								'chunk_delay'        => array( 'type' => 'integer' ),
							),
						),
						// GitHub settings moved to data-machine-code extension.
						'network_settings'               => array(
							'type'        => 'object',
							'description' => 'Network-wide defaults (multisite). Keys: default_provider, default_model, mode_models.',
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
				'execute_callback'    => array( $this, 'executeUpdateSettings' ),
				'permission_callback' => array( $this, 'checkSettingsWritePermission' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	private function registerGetSchedulingIntervals(): void {
		wp_register_ability(
			'datamachine/get-scheduling-intervals',
			array(
				'label'               => __( 'Get Scheduling Intervals', 'data-machine' ),
				'description'         => __( 'Get available scheduling intervals for flow scheduling.', 'data-machine' ),
				'category'            => 'datamachine-settings',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'   => array( 'type' => 'boolean' ),
						'intervals' => array( 'type' => 'array' ),
						'error'     => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeGetSchedulingIntervals' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array( 'readonly' => true ),
				),
			)
		);
	}

	private function registerGetAiProviders(): void {
		wp_register_ability(
			'datamachine/get-ai-providers',
			array(
				'label'               => __( 'Get AI Providers', 'data-machine' ),
				'description'         => __( 'List AI providers and their models from wp-ai-client. Takes no input. Returns providers, the default provider/model, agent modes, and per-mode model overrides.', 'data-machine' ),
				'category'            => 'datamachine-settings',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(),
					'default'    => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'     => array( 'type' => 'boolean' ),
						'providers'   => array( 'type' => 'object' ),
						'defaults'    => array( 'type' => 'object' ),
						'modes'       => array( 'type' => 'object' ),
						'mode_models' => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( $this, 'executeGetAiProviders' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
					'annotations'          => array( 'readonly' => true ),
				),
			)
		);
	}

	private function registerListTools(): void {
		wp_register_ability(
			'datamachine/list-tools',
			array(
				'label'               => __( 'List AI Tools', 'data-machine' ),
				'description'         => __( 'List registered AI tools keyed by tool ID. Optional input: mode, to return only tools available in that execution mode. Each tool reports label, description, requires_config, configured, globally_enabled, and modes.', 'data-machine' ),
				'category'            => 'datamachine-settings',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(
						'mode' => array(
							'type'        => 'string',
							'description' => __( 'Execution mode filter (e.g. pipeline, system).', 'data-machine' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'tools'   => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( $this, 'executeListTools' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
					'annotations'          => array( 'readonly' => true ),
				),
			)
		);
	}

	private function registerGetToolConfig(): void {
		wp_register_ability(
			'datamachine/get-tool-config',
			array(
				'label'               => __( 'Get Tool Config', 'data-machine' ),
				'description'         => __( 'Get configuration for a specific tool including fields and current config values.', 'data-machine' ),
				'category'            => 'datamachine-settings',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'tool_id' ),
					'properties' => array(
						'tool_id'      => array(
							'type'        => 'string',
							'description' => __( 'Tool identifier', 'data-machine' ),
						),
						'show_secrets' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Return unmasked configuration values. Requires settings management permission.', 'data-machine' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'                => array( 'type' => 'boolean' ),
						'tool_id'                => array( 'type' => 'string' ),
						'label'                  => array( 'type' => 'string' ),
						'description'            => array( 'type' => 'string' ),
						'requires_configuration' => array( 'type' => 'boolean' ),
						'is_configured'          => array( 'type' => 'boolean' ),
						'fields'                 => array( 'type' => 'object' ),
						'config'                 => array( 'type' => 'object' ),
						'error'                  => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeGetToolConfig' ),
				'permission_callback' => array( $this, 'checkToolConfigReadPermission' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
					'annotations'          => array( 'readonly' => true ),
				),
			)
		);
	}

	private function registerSaveToolConfig(): void {
		wp_register_ability(
			'datamachine/save-tool-config',
			array(
				'label'               => __( 'Save Tool Config', 'data-machine' ),
				'description'         => __( 'Save configuration for a specific tool. Fires tool-specific handler via action hook.', 'data-machine' ),
				'category'            => 'datamachine-settings',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'tool_id', 'config_data' ),
					'properties' => array(
						'tool_id'     => array(
							'type'        => 'string',
							'description' => __( 'Tool identifier', 'data-machine' ),
						),
						'config_data' => array(
							'type'        => 'object',
							'description' => __( 'Tool configuration data', 'data-machine' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'tool_id' => array( 'type' => 'string' ),
						'message' => array( 'type' => 'string' ),
						'error'   => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeSaveToolConfig' ),
				'permission_callback' => array( $this, 'checkSettingsWritePermission' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'datamachine_internal' => true,
				),
			)
		);
	}

	private function registerGetHandlerDefaults(): void {
		wp_register_ability(
			'datamachine/get-handler-defaults',
			array(
				'label'               => __( 'Get Handler Defaults', 'data-machine' ),
				'description'         => __( 'Get all handler defaults grouped by step type.', 'data-machine' ),
				'category'            => 'datamachine-settings',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'  => array( 'type' => 'boolean' ),
						'defaults' => array( 'type' => 'object' ),
						'error'    => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeGetHandlerDefaults' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest' => true,
				),
			)
		);
	}

	private function registerUpdateHandlerDefaults(): void {
		wp_register_ability(
			'datamachine/update-handler-defaults',
			array(
				'label'               => __( 'Update Handler Defaults', 'data-machine' ),
				'description'         => __( 'Update defaults for a specific handler.', 'data-machine' ),
				'category'            => 'datamachine-settings',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'handler_slug', 'defaults' ),
					'properties' => array(
						'handler_slug' => array(
							'type'        => 'string',
							'description' => __( 'Handler slug', 'data-machine' ),
						),
						'defaults'     => array(
							'type'        => 'object',
							'description' => __( 'Default configuration values', 'data-machine' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'      => array( 'type' => 'boolean' ),
						'handler_slug' => array( 'type' => 'string' ),
						'defaults'     => array( 'type' => 'object' ),
						'message'      => array( 'type' => 'string' ),
						'error'        => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'executeUpdateHandlerDefaults' ),
				'permission_callback' => array( $this, 'checkSettingsWritePermission' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	public function checkPermission(): bool {
		return PermissionHelper::can_manage();
	}

	/**
	 * Global settings, provider, system agent, and tool credential writes
	 * require the dedicated settings capability, not any management capability.
	 *
	 * @return bool
	 */
	public function checkSettingsWritePermission(): bool {
		return PermissionHelper::can_manage_settings();
	}

	/**
	 * Masked tool config is readable by managers; unmasked values require the
	 * settings capability.
	 *
	 * @param mixed $input Optional ability input.
	 * @return bool
	 */
	public function checkToolConfigReadPermission( $input = null ): bool {
		if ( is_array( $input ) && ! empty( $input['show_secrets'] ) ) {
			return PermissionHelper::can_manage_settings();
		}

		return PermissionHelper::can_manage();
	}

	public function executeGetSettings( array $input ): array {
		unset( $input );
		$settings = PluginSettings::all();
		$defaults = PluginSettings::getDefaults();

		$tool_manager = new \DataMachine\Engine\AI\Tools\ToolManager();
		$global_tools = $tool_manager->get_all_tools();
		$tools_keyed  = array();
		foreach ( $global_tools as $tool_name => $tool_config ) {
			$tools_keyed[ $tool_name ] = array(
				'label'                  => $tool_config['label'] ?? ucfirst( str_replace( '_', ' ', $tool_name ) ),
				'description'            => $tool_config['description'] ?? '',
				'is_configured'          => $tool_manager->is_tool_configured( $tool_name ),
				'requires_configuration' => $tool_manager->requires_configuration( $tool_name ),
				'is_enabled'             => ! isset( $settings['disabled_tools'][ $tool_name ] ),
			);
		}

		$masked_keys = WpAiClientProviderAdmin::getMaskedApiKeys();

		$network_defaults = NetworkSettings::all();

		return array(
			'success'          => true,
			'settings'         => array(
				'cleanup_job_data_on_failure'             => $settings['cleanup_job_data_on_failure'] ?? true,
				'file_retention_days'                     => $settings['file_retention_days'] ?? 7,
				'alt_text_auto_generate_enabled'          => $settings['alt_text_auto_generate_enabled'] ?? true,
				'conversation_titles_enabled'             => $settings['conversation_titles_enabled'] ?? true,
				'problem_flow_threshold'                  => $settings['problem_flow_threshold'] ?? 3,
				'flows_per_page'                          => $settings['flows_per_page'] ?? 20,
				'jobs_per_page'                           => $settings['jobs_per_page'] ?? 50,
				'daily_memory_enabled'                    => $settings['daily_memory_enabled'] ?? false,
				'wake_briefing_enabled'                   => $settings['wake_briefing_enabled'] ?? false,
				'wake_briefing_scope'                     => $settings['wake_briefing_scope'] ?? 'site',
				'default_provider'                        => $settings['default_provider'] ?? '',
				'default_model'                           => $settings['default_model'] ?? '',
				'default_agent'                           => $settings['default_agent'] ?? '',
				'system_agent_slug'                       => $settings['system_agent_slug'] ?? '',
				'mode_models'                             => $settings['mode_models'] ?? array(),
				'max_turns'                               => $settings['max_turns'] ?? $defaults['max_turns'],
				'wp_ai_client_connect_timeout'            => $settings['wp_ai_client_connect_timeout'] ?? $defaults['wp_ai_client_connect_timeout'],
				'wp_ai_client_request_timeout'            => $settings['wp_ai_client_request_timeout'] ?? $defaults['wp_ai_client_request_timeout'],
				'pipeline_ai_concurrency_limit'           => $settings['pipeline_ai_concurrency_limit'] ?? $defaults['pipeline_ai_concurrency_limit'],
				'pipeline_ai_provider_concurrency_limits' => $settings['pipeline_ai_provider_concurrency_limits'] ?? $defaults['pipeline_ai_provider_concurrency_limits'],
				'pipeline_ai_throttle_delay'              => $settings['pipeline_ai_throttle_delay'] ?? $defaults['pipeline_ai_throttle_delay'],
				'disabled_tools'                          => $settings['disabled_tools'] ?? array(),
				'ai_provider_keys'                        => $masked_keys,
				'queue_tuning'                            => wp_parse_args( $settings['queue_tuning'] ?? array(), $defaults['queue_tuning'] ),
			),
			'defaults'         => $defaults,
			'network_settings' => array(
				'default_provider' => $network_defaults['default_provider'] ?? '',
				'default_model'    => $network_defaults['default_model'] ?? '',
				'mode_models'      => $network_defaults['mode_models'] ?? array(),
			),
			'global_tools'     => $tools_keyed,
		);
	}

	public function executeUpdateSettings( array $input ): array|\WP_Error {
		$all_settings = get_option( 'datamachine_settings', array() );
		$handled_keys = array();

		// Schedule switches come from the registry. Validate them first, so a
		// bad value is refused before anything is written.
		foreach ( array_intersect( RecurringScheduleRegistry::enabledSettingKeys(), array_keys( $input ) ) as $key ) {
			if ( ! rest_is_boolean( $input[ $key ] ) ) {
				return new \WP_Error(
					'invalid_setting_value',
					sprintf(
						/* translators: %s: setting key */
						__( 'Setting "%s" must be true or false.', 'data-machine' ),
						$key
					),
					array( 'status' => 400 )
				);
			}

			$all_settings[ $key ] = filter_var( $input[ $key ], FILTER_VALIDATE_BOOLEAN );
			$handled_keys[]       = $key;
		}

		if ( isset( $input['cleanup_job_data_on_failure'] ) ) {
			$all_settings['cleanup_job_data_on_failure'] = (bool) $input['cleanup_job_data_on_failure'];
			$handled_keys[]                              = 'cleanup_job_data_on_failure';
		}

		if ( isset( $input['file_retention_days'] ) ) {
			$days                                = absint( $input['file_retention_days'] );
			$all_settings['file_retention_days'] = max( 1, min( 90, $days ) );
			$handled_keys[]                      = 'file_retention_days';
		}

		if ( isset( $input['alt_text_auto_generate_enabled'] ) ) {
			$all_settings['alt_text_auto_generate_enabled'] = (bool) $input['alt_text_auto_generate_enabled'];
			$handled_keys[]                                 = 'alt_text_auto_generate_enabled';
		}

		if ( isset( $input['conversation_titles_enabled'] ) ) {
			$all_settings['conversation_titles_enabled'] = (bool) $input['conversation_titles_enabled'];
			$handled_keys[]                              = 'conversation_titles_enabled';
		}

		if ( isset( $input['problem_flow_threshold'] ) ) {
			$threshold                              = absint( $input['problem_flow_threshold'] );
			$all_settings['problem_flow_threshold'] = max( 1, min( 10, $threshold ) );
			$handled_keys[]                         = 'problem_flow_threshold';
		}

		if ( isset( $input['flows_per_page'] ) ) {
			$flows_per_page                 = absint( $input['flows_per_page'] );
			$all_settings['flows_per_page'] = max( 5, min( 100, $flows_per_page ) );
			$handled_keys[]                 = 'flows_per_page';
		}

		if ( isset( $input['jobs_per_page'] ) ) {
			$jobs_per_page                 = absint( $input['jobs_per_page'] );
			$all_settings['jobs_per_page'] = max( 5, min( 100, $jobs_per_page ) );
			$handled_keys[]                = 'jobs_per_page';
		}

		if ( isset( $input['daily_memory_enabled'] ) ) {
			$all_settings['daily_memory_enabled'] = (bool) $input['daily_memory_enabled'];
			$handled_keys[]                       = 'daily_memory_enabled';
		}

		if ( isset( $input['wake_briefing_enabled'] ) ) {
			$all_settings['wake_briefing_enabled'] = (bool) $input['wake_briefing_enabled'];
			$handled_keys[]                        = 'wake_briefing_enabled';
		}

		if ( isset( $input['wake_briefing_scope'] ) ) {
			$scope                               = 'network' === $input['wake_briefing_scope'] ? 'network' : 'site';
			$all_settings['wake_briefing_scope'] = $scope;
			$handled_keys[]                      = 'wake_briefing_scope';
		}

		if ( isset( $input['default_provider'] ) ) {
			$all_settings['default_provider'] = sanitize_text_field( $input['default_provider'] );
			$handled_keys[]                   = 'default_provider';
		}

		if ( isset( $input['default_model'] ) ) {
			$all_settings['default_model'] = sanitize_text_field( $input['default_model'] );
			$handled_keys[]                = 'default_model';
		}

		if ( isset( $input['default_agent'] ) ) {
			$all_settings['default_agent'] = trim( sanitize_text_field( $input['default_agent'] ) );
			$handled_keys[]                = 'default_agent';
		}

		if ( isset( $input['system_agent_slug'] ) ) {
			$all_settings['system_agent_slug'] = sanitize_title( (string) $input['system_agent_slug'] );
			$handled_keys[]                    = 'system_agent_slug';
		}

		if ( isset( $input['mode_models'] ) && is_array( $input['mode_models'] ) ) {
			$valid_mode_ids = array_column( PluginSettings::getAgentModes(), 'id' );
			$mode_models    = array();
			foreach ( $input['mode_models'] as $mode => $config ) {
				if ( in_array( $mode, $valid_mode_ids, true ) && is_array( $config ) ) {
					$mode_models[ $mode ] = array(
						'provider' => sanitize_text_field( $config['provider'] ?? '' ),
						'model'    => sanitize_text_field( $config['model'] ?? '' ),
					);
				}
			}
			$all_settings['mode_models'] = $mode_models;
			$handled_keys[]              = 'mode_models';
		}

		if ( isset( $input['max_turns'] ) ) {
			$turns                     = absint( $input['max_turns'] );
			$all_settings['max_turns'] = max( 1, min( 50, $turns ) );
			$handled_keys[]            = 'max_turns';
		}

		if ( isset( $input['wp_ai_client_connect_timeout'] ) && is_numeric( $input['wp_ai_client_connect_timeout'] ) ) {
			$all_settings['wp_ai_client_connect_timeout'] = max(
				0.0,
				min( PluginSettings::MAX_WP_AI_CLIENT_CONNECT_TIMEOUT, (float) $input['wp_ai_client_connect_timeout'] )
			);
			$handled_keys[]                               = 'wp_ai_client_connect_timeout';
		}

		if ( isset( $input['wp_ai_client_request_timeout'] ) && is_numeric( $input['wp_ai_client_request_timeout'] ) ) {
			$all_settings['wp_ai_client_request_timeout'] = max(
				0.0,
				min( PluginSettings::MAX_WP_AI_CLIENT_REQUEST_TIMEOUT, (float) $input['wp_ai_client_request_timeout'] )
			);
			$handled_keys[]                               = 'wp_ai_client_request_timeout';
		}

		if ( isset( $input['pipeline_ai_concurrency_limit'] ) ) {
			$limit = absint( $input['pipeline_ai_concurrency_limit'] );
			$all_settings['pipeline_ai_concurrency_limit'] = max( 1, min( PluginSettings::MAX_PIPELINE_AI_CONCURRENCY_LIMIT, $limit ) );
			$handled_keys[]                                = 'pipeline_ai_concurrency_limit';
		}

		if ( isset( $input['pipeline_ai_provider_concurrency_limits'] ) && is_array( $input['pipeline_ai_provider_concurrency_limits'] ) ) {
			$provider_limits = array();
			foreach ( $input['pipeline_ai_provider_concurrency_limits'] as $provider => $limit ) {
				$provider = sanitize_key( (string) $provider );
				if ( '' === $provider ) {
					continue;
				}

				$limit = absint( $limit );
				if ( $limit <= 0 ) {
					continue;
				}

				$provider_limits[ $provider ] = min( PluginSettings::MAX_PIPELINE_AI_CONCURRENCY_LIMIT, $limit );
			}

			$all_settings['pipeline_ai_provider_concurrency_limits'] = $provider_limits;
			$handled_keys[] = 'pipeline_ai_provider_concurrency_limits';
		}

		if ( isset( $input['pipeline_ai_throttle_delay'] ) ) {
			$delay                                      = absint( $input['pipeline_ai_throttle_delay'] );
			$all_settings['pipeline_ai_throttle_delay'] = max( 1, min( PluginSettings::MAX_PIPELINE_AI_THROTTLE_DELAY, $delay ) );
			$handled_keys[]                             = 'pipeline_ai_throttle_delay';
		}

		if ( isset( $input['disabled_tools'] ) ) {
			$all_settings['disabled_tools'] = array();
			foreach ( $input['disabled_tools'] as $tool_id => $disabled ) {
				if ( $disabled ) {
					$all_settings['disabled_tools'][ sanitize_key( $tool_id ) ] = true;
				}
			}
			$handled_keys[] = 'disabled_tools';
		}

		if ( isset( $input['ai_provider_keys'] ) && is_array( $input['ai_provider_keys'] ) ) {
			WpAiClientProviderAdmin::updateApiKeys( $input['ai_provider_keys'] );
			$handled_keys[] = 'ai_provider_keys';
		}

		// Queue tuning settings for Action Scheduler
		if ( isset( $input['queue_tuning'] ) && is_array( $input['queue_tuning'] ) ) {
			$tuning = wp_parse_args( $all_settings['queue_tuning'] ?? array(), PluginSettings::getDefaultQueueTuning() );

			if ( isset( $input['queue_tuning']['max_active_jobs'] ) ) {
				// 0 disables admission throttling; otherwise clamp to a sane ceiling.
				$max_active                = absint( $input['queue_tuning']['max_active_jobs'] );
				$tuning['max_active_jobs'] = min( PluginSettings::MAX_QUEUE_MAX_ACTIVE_JOBS, $max_active );
			}

			if ( isset( $input['queue_tuning']['concurrent_batches'] ) ) {
				$batches                      = absint( $input['queue_tuning']['concurrent_batches'] );
				$tuning['concurrent_batches'] = max( 1, min( PluginSettings::MAX_QUEUE_CONCURRENT_BATCHES, $batches ) );
			}

			if ( isset( $input['queue_tuning']['batch_size'] ) ) {
				$size                 = absint( $input['queue_tuning']['batch_size'] );
				$tuning['batch_size'] = max( 10, min( PluginSettings::MAX_QUEUE_BATCH_SIZE, $size ) );
			}

			if ( isset( $input['queue_tuning']['time_limit'] ) ) {
				$limit                = absint( $input['queue_tuning']['time_limit'] );
				$tuning['time_limit'] = max( 15, min( PluginSettings::MAX_QUEUE_TIME_LIMIT, $limit ) );
			}

			if ( isset( $input['queue_tuning']['chunk_size'] ) ) {
				$chunk                = absint( $input['queue_tuning']['chunk_size'] );
				$tuning['chunk_size'] = max( 1, min( PluginSettings::MAX_QUEUE_CHUNK_SIZE, $chunk ) );
			}

			if ( isset( $input['queue_tuning']['chunk_delay'] ) ) {
				$delay                 = absint( $input['queue_tuning']['chunk_delay'] );
				$tuning['chunk_delay'] = max( 0, min( PluginSettings::MAX_QUEUE_CHUNK_DELAY, $delay ) );
			}

			$all_settings['queue_tuning'] = $tuning;
			$handled_keys[]               = 'queue_tuning';
		}

		// GitHub integration settings moved to data-machine-code extension.

		// Network-wide defaults (requires super admin on multisite).
		if ( isset( $input['network_settings'] ) && is_array( $input['network_settings'] ) ) {
			if ( ! is_multisite() || is_super_admin() ) {
				$network_values = array();

				if ( isset( $input['network_settings']['default_provider'] ) ) {
					$network_values['default_provider'] = sanitize_text_field( $input['network_settings']['default_provider'] );
				}

				if ( isset( $input['network_settings']['default_model'] ) ) {
					$network_values['default_model'] = sanitize_text_field( $input['network_settings']['default_model'] );
				}

				if ( isset( $input['network_settings']['mode_models'] ) && is_array( $input['network_settings']['mode_models'] ) ) {
					$valid_mode_ids      = array_column( PluginSettings::getAgentModes(), 'id' );
					$network_mode_models = array();
					foreach ( $input['network_settings']['mode_models'] as $mode => $config ) {
						if ( in_array( $mode, $valid_mode_ids, true ) && is_array( $config ) ) {
							$network_mode_models[ $mode ] = array(
								'provider' => sanitize_text_field( $config['provider'] ?? '' ),
								'model'    => sanitize_text_field( $config['model'] ?? '' ),
							);
						}
					}
					$network_values['mode_models'] = $network_mode_models;
				}

				if ( ! empty( $network_values ) ) {
					NetworkSettings::update( $network_values );
				}
			}
			$handled_keys[] = 'network_settings';
		}

		/**
		 * Filter to allow extensions to handle their own settings keys.
		 *
		 * Extensions can modify $all_settings for keys they own and add
		 * those keys to $handled_keys so the CLI knows they were processed.
		 *
		 * @since 0.40.0
		 *
		 * @param array $filtered Filter result with settings and handled keys.
		 * @param array $input    Raw input from the settings update request.
		 * @return array Associative array with 'settings' and 'handled_keys'.
		 */
		$filtered = apply_filters(
			'datamachine_update_settings',
			array(
				'settings'     => $all_settings,
				'handled_keys' => $handled_keys,
			),
			$input
		);

		$all_settings = $filtered['settings'] ?? $all_settings;
		$handled_keys = $filtered['handled_keys'] ?? $handled_keys;

		PluginSettings::update( $all_settings );

		// Identify unhandled keys so callers know if something was ignored.
		$input_keys = array_keys( $input );
		$unhandled  = array_diff( $input_keys, $handled_keys );

		$result = array(
			'success' => true,
			'message' => __( 'Settings saved successfully.', 'data-machine' ),
		);

		if ( ! empty( $unhandled ) ) {
			$result['unhandled_keys'] = array_values( $unhandled );
		}

		return $result;
	}

	public function executeGetAiProviders( array $input ): array|\WP_Error {
		unset( $input );

		try {
			$providers = WpAiClientProviderAdmin::getProviders();
		} catch ( \Exception $e ) {
			return new \WP_Error(
				'providers_unavailable',
				__( 'Failed to communicate with wp-ai-client.', 'data-machine' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'success'     => true,
			'providers'   => $providers,
			'defaults'    => array(
				'provider' => PluginSettings::get( 'default_provider', '' ),
				'model'    => PluginSettings::get( 'default_model', '' ),
			),
			'modes'       => PluginSettings::getAgentModes(),
			'mode_models' => PluginSettings::get( 'mode_models', array() ),
		);
	}

	public function executeListTools( array $input ): array {
		$mode = isset( $input['mode'] ) && '' !== $input['mode'] ? sanitize_key( (string) $input['mode'] ) : null;

		return array(
			'success' => true,
			'tools'   => ( new \DataMachine\Engine\AI\Tools\ToolManager() )->get_tools_for_api( $mode ),
		);
	}

	public function executeGetSchedulingIntervals( array $input ): array {
		unset( $input );
		$intervals = apply_filters( 'datamachine_scheduler_intervals', array() );

		$frontend_intervals = array();

		$frontend_intervals[] = array(
			'value' => 'manual',
			'label' => __( 'Manual only', 'data-machine' ),
		);

		$frontend_intervals[] = array(
			'value' => 'one_time',
			'label' => __( 'One Time (scheduled)', 'data-machine' ),
		);

		foreach ( $intervals as $key => $interval_data ) {
			$frontend_intervals[] = array(
				'value' => $key,
				'label' => $interval_data['label'],
			);
		}

		return array(
			'success'   => true,
			'intervals' => $frontend_intervals,
		);
	}

	public function executeGetToolConfig( array $input ): array|\WP_Error {
		$tool_id = $input['tool_id'] ?? '';

		if ( empty( $tool_id ) ) {
			return new \WP_Error( 'tool_id_required', __( 'Tool ID is required.', 'data-machine' ), array( 'status' => 400 ) );
		}

		$tool_manager    = new \DataMachine\Engine\AI\Tools\ToolManager();
		$global_tools    = $tool_manager->get_all_tools();
		$tool_definition = $global_tools[ $tool_id ] ?? null;

		if ( empty( $tool_definition ) || ! is_array( $tool_definition ) ) {
			return new \WP_Error( 'tool_not_found', sprintf(
					/* translators: %s: tool ID */
					__( 'Unknown tool: %s', 'data-machine' ),
					$tool_id
			), array( 'status' => 404 ) );
		}

		$requires_configuration = $tool_manager->requires_configuration( $tool_id );
		$is_configured          = $tool_manager->is_tool_configured( $tool_id );

		$fields       = array();
		$config       = array();
		$show_secrets = ! empty( $input['show_secrets'] ) && PermissionHelper::can_manage_settings() && ! PermissionHelper::is_limited_to_site();

		if ( $requires_configuration ) {
			$fields = apply_filters( 'datamachine_get_tool_config_fields', array(), $tool_id );
			$config = apply_filters( 'datamachine_get_tool_config', array(), $tool_id );

			if ( ! is_array( $fields ) ) {
				$fields = array();
			}
			if ( ! is_array( $config ) ) {
				$config = array();
			}

			foreach ( $fields as $field_key => $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}

				$field_type = $field['type'] ?? '';
				if ( ! $show_secrets && in_array( $field_type, array( 'password', 'secret' ), true ) && ! empty( $config[ $field_key ] ) ) {
					$value = (string) $config[ $field_key ];
					if ( strlen( $value ) > 12 ) {
						$config[ $field_key ] = substr( $value, 0, 4 ) . '****************' . substr( $value, -4 );
					} else {
						$config[ $field_key ] = '****************';
					}
				}
			}
		}

		return array(
			'success'                => true,
			'tool_id'                => $tool_id,
			'label'                  => $tool_definition['label'] ?? ucfirst( str_replace( '_', ' ', $tool_id ) ),
			'description'            => $tool_definition['description'] ?? '',
			'requires_configuration' => $requires_configuration,
			'is_configured'          => $is_configured,
			'fields'                 => $fields,
			'config'                 => $config,
		);
	}

	public function executeSaveToolConfig( array $input ): array|\WP_Error {
		$tool_id     = $input['tool_id'] ?? '';
		$config_data = $input['config_data'] ?? array();

		if ( empty( $tool_id ) ) {
			return new \WP_Error( 'tool_id_required', __( 'Tool ID is required.', 'data-machine' ), array( 'status' => 400 ) );
		}

		if ( empty( $config_data ) || ! is_array( $config_data ) ) {
			return new \WP_Error( 'tool_config_required', __( 'Valid configuration data is required.', 'data-machine' ), array( 'status' => 400 ) );
		}

		$tool_manager    = new \DataMachine\Engine\AI\Tools\ToolManager();
		$global_tools    = $tool_manager->get_all_tools();
		$tool_definition = $global_tools[ $tool_id ] ?? null;

		if ( empty( $tool_definition ) ) {
			return new \WP_Error( 'tool_not_found', sprintf(
					/* translators: %s: tool ID */
					__( 'Unknown tool: %s', 'data-machine' ),
					$tool_id
			), array( 'status' => 404 ) );
		}

		$sanitized_config = array();
		foreach ( $config_data as $key => $value ) {
			$sanitized_key                      = sanitize_text_field( $key );
			$sanitized_config[ $sanitized_key ] = is_array( $value )
				? array_map( 'sanitize_text_field', $value )
				: sanitize_text_field( $value );
		}

		/**
		 * Save tool configuration via registered handlers.
		 *
		 * Tools hook into this filter via BaseTool::registerConfigurationHandlers().
		 * Each handler checks if it owns the tool_id and returns a success array
		 * or WP_Error. Handlers that don't own
		 * the tool_id pass through the $result unchanged.
		 *
		 * @since 0.36.0
		 *
		 * @param array|\WP_Error|null $result Result from a previous handler, or null if none handled it yet.
		 * @param string     $tool_id        Tool identifier.
		 * @param array      $sanitized_config Sanitized configuration data.
		 */
		$result = apply_filters( 'datamachine_save_tool_config', null, $tool_id, $sanitized_config );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( is_array( $result ) && isset( $result['success'] ) ) {
			if ( $result['success'] ) {
				$result['tool_id'] = $tool_id;
				return $result;
			}

			// Third-party handlers may still use the pre-WP_Error filter contract.
			return new \WP_Error( 'tool_config_save_failed', $result['error'] ?? __( 'Failed to save tool configuration', 'data-machine' ), array( 'status' => 500 ) );
		}

		return new \WP_Error( 'tool_config_handler_missing', sprintf(
				/* translators: %s: tool ID */
				__( 'No configuration handler found for tool: %s', 'data-machine' ),
				$tool_id
		), array( 'status' => 503 ) );
	}

	public function executeGetHandlerDefaults( array $input ): array {
		unset( $input );
		$defaults = get_option( self::HANDLER_DEFAULTS_OPTION, null );

		if ( null === $defaults ) {
			$defaults = $this->buildInitialHandlerDefaults();
			update_option( self::HANDLER_DEFAULTS_OPTION, $defaults );
		}

		$handler_abilities   = new HandlerAbilities();
		$step_type_abilities = new StepTypeAbilities();
		$step_types          = $step_type_abilities->getAllStepTypes();

		$grouped = array();
		foreach ( $step_types as $step_type_slug => $step_type_config ) {
			$uses_handler = $step_type_config['uses_handler'] ?? true;
			if ( ! $uses_handler ) {
				$grouped[ $step_type_slug ] = array(
					'label'        => $step_type_config['label'] ?? $step_type_slug,
					'uses_handler' => false,
					'handlers'     => array(),
				);
				continue;
			}

			$handlers         = $handler_abilities->getAllHandlers( $step_type_slug );
			$handler_defaults = array();

			foreach ( $handlers as $handler_slug => $handler_info ) {
				$handler_defaults[ $handler_slug ] = array(
					'label'       => $handler_info['label'] ?? $handler_slug,
					'description' => $handler_info['description'] ?? '',
					'defaults'    => $defaults[ $handler_slug ] ?? array(),
					'fields'      => $handler_abilities->getConfigFields( $handler_slug ),
				);
			}

			$grouped[ $step_type_slug ] = array(
				'label'        => $step_type_config['label'] ?? $step_type_slug,
				'uses_handler' => true,
				'handlers'     => $handler_defaults,
			);
		}

		return array(
			'success'  => true,
			'defaults' => $grouped,
		);
	}

	public function executeUpdateHandlerDefaults( array $input ): array|\WP_Error {
		$handler_slug = $input['handler_slug'] ?? '';
		$new_defaults = $input['defaults'] ?? array();

		if ( empty( $handler_slug ) ) {
			return new \WP_Error( 'handler_slug_required', __( 'Handler slug is required.', 'data-machine' ), array( 'status' => 400 ) );
		}

		$handler_abilities = new HandlerAbilities();
		$handler_info      = $handler_abilities->getHandler( $handler_slug );

		if ( ! $handler_info ) {
			return new \WP_Error( 'handler_not_found', sprintf(
					/* translators: %s: handler slug */
					__( 'Handler "%s" not found.', 'data-machine' ),
					$handler_slug
			), array( 'status' => 404 ) );
		}

		$all_defaults = get_option( self::HANDLER_DEFAULTS_OPTION, array() );

		$sanitized_defaults            = $this->sanitizeSettingsArray( $new_defaults );
		$all_defaults[ $handler_slug ] = $sanitized_defaults;

		$updated = update_option( self::HANDLER_DEFAULTS_OPTION, $all_defaults );

		if ( ! $updated && get_option( self::HANDLER_DEFAULTS_OPTION ) !== $all_defaults ) {
			return new \WP_Error( 'handler_defaults_update_failed', __( 'Failed to update handler defaults.', 'data-machine' ), array( 'status' => 500 ) );
		}

		return array(
			'success'      => true,
			'handler_slug' => $handler_slug,
			'defaults'     => $sanitized_defaults,
			'message'      => sprintf(
				/* translators: %s: handler slug */
				__( 'Defaults updated for handler "%s".', 'data-machine' ),
				$handler_slug
			),
		);
	}

	private function buildInitialHandlerDefaults(): array {
		$handler_abilities   = new HandlerAbilities();
		$step_type_abilities = new StepTypeAbilities();

		$defaults   = array();
		$step_types = $step_type_abilities->getAllStepTypes();

		foreach ( $step_types as $step_type_slug => $step_type_config ) {
			$uses_handler = $step_type_config['uses_handler'] ?? true;
			if ( ! $uses_handler ) {
				continue;
			}

			$handlers = $handler_abilities->getAllHandlers( $step_type_slug );

			foreach ( $handlers as $handler_slug => $handler_info ) {
				$fields           = $handler_abilities->getConfigFields( $handler_slug );
				$handler_defaults = array();

				foreach ( $fields as $field_key => $field_config ) {
					if ( isset( $field_config['default'] ) ) {
						$handler_defaults[ $field_key ] = $field_config['default'];
					}
				}

				if ( ! empty( $handler_defaults ) ) {
					$defaults[ $handler_slug ] = $handler_defaults;
				}
			}
		}

		return $defaults;
	}

	private function sanitizeSettingsArray( array $settings ): array {
		$sanitized = array();

		foreach ( $settings as $key => $value ) {
			$sanitized_key = sanitize_text_field( $key );

			if ( is_array( $value ) ) {
				$sanitized[ $sanitized_key ] = $this->sanitizeSettingsArray( $value );
			} elseif ( is_bool( $value ) ) {
				$sanitized[ $sanitized_key ] = (bool) $value;
			} elseif ( is_numeric( $value ) ) {
				$sanitized[ $sanitized_key ] = is_float( $value ) ? (float) $value : (int) $value;
			} else {
				$sanitized[ $sanitized_key ] = sanitize_text_field( $value );
			}
		}

		return $sanitized;
	}
}
