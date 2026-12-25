<?php
/**
 * Flow Step Helpers Trait
 *
 * Shared helper methods used across all FlowStep ability classes.
 * Provides database access, validation, and update operations.
 *
 * @package DataMachine\Abilities\FlowStep
 * @since 0.15.3
 */

namespace DataMachine\Abilities\FlowStep;

use DataMachine\Abilities\PermissionHelper;

use DataMachine\Abilities\HandlerAbilities;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\Steps\AI\HandlerCallLimit;
use DataMachine\Core\Steps\FlowStepConfig;

defined( 'ABSPATH' ) || exit;

trait FlowStepHelpers {

	protected Flows $db_flows;
	protected Pipelines $db_pipelines;
	protected HandlerAbilities $handler_abilities;

	protected function initDatabases(): void {
		$this->db_flows          = new Flows();
		$this->db_pipelines      = new Pipelines();
		$this->handler_abilities = new HandlerAbilities();
	}

	/**
	 * Permission callback for abilities.
	 *
	 * Requires a management capability plus access to every flow, pipeline,
	 * and agent referenced by the input.
	 *
	 * @param mixed $input Optional ability input.
	 * @return bool True if user has permission.
	 */
	public function checkPermission( $input = null ): bool {
		return PermissionHelper::can_manage_workflow_input( $input );
	}

	/**
	 * Validate a flow_step_id and return diagnostic context if invalid.
	 *
	 * @param string $flow_step_id Flow step ID to validate.
	 * @return array{valid: bool, step_config?: array, error_response?: array}
	 */
	protected function validateFlowStepId( string $flow_step_id ): array {
		$parts = apply_filters( 'datamachine_split_flow_step_id', null, $flow_step_id );

		if ( ! $parts || empty( $parts['flow_id'] ) ) {
			return array(
				'valid'          => false,
				'error_response' => array(
					'success'     => false,
					'error'       => 'Invalid flow_step_id format',
					'error_type'  => 'validation',
					'diagnostic'  => array(
						'flow_step_id'    => $flow_step_id,
						'expected_format' => '{pipeline_step_id}_{flow_id}',
					),
					'remediation' => array(
						'action'    => 'get_valid_step_ids',
						'message'   => 'Use get_flow_steps with flow_id to retrieve valid flow_step_ids.',
						'tool_hint' => 'api_query',
					),
				),
			);
		}

		$flow_id = (int) $parts['flow_id'];
		$flow    = $this->db_flows->get_flow( $flow_id );

		if ( ! $flow ) {
			return array(
				'valid'          => false,
				'error_response' => array(
					'success'     => false,
					'error'       => 'Flow not found',
					'error_type'  => 'not_found',
					'diagnostic'  => array(
						'flow_step_id' => $flow_step_id,
						'flow_id'      => $flow_id,
					),
					'remediation' => array(
						'action'    => 'verify_flow_id',
						'message'   => sprintf( 'Flow %d does not exist. Use list_flows to find valid flow IDs.', $flow_id ),
						'tool_hint' => 'list_flows',
					),
				),
			);
		}

		$flow_config = $flow['flow_config'] ?? array();

		if ( ! isset( $flow_config[ $flow_step_id ] ) ) {
			$available_step_ids = array_keys( $flow_config );

			return array(
				'valid'          => false,
				'error_response' => array(
					'success'     => false,
					'error'       => 'Flow step not found in flow configuration',
					'error_type'  => 'not_found',
					'diagnostic'  => array(
						'flow_step_id'       => $flow_step_id,
						'flow_id'            => $flow_id,
						'flow_name'          => $flow['flow_name'] ?? '',
						'pipeline_id'        => $flow['pipeline_id'] ?? null,
						'available_step_ids' => $available_step_ids,
						'step_count'         => count( $available_step_ids ),
					),
					'remediation' => array(
						'action'    => 'use_available_step_id',
						'message'   => empty( $available_step_ids )
							? 'Flow has no steps configured. The flow may need pipeline step synchronization.'
							: sprintf( 'Use one of the available step IDs: %s', implode( ', ', $available_step_ids ) ),
						'tool_hint' => 'configure_flow_steps',
					),
				),
			);
		}

		return array(
			'valid'       => true,
			'step_config' => $flow_config[ $flow_step_id ],
		);
	}

	/**
	 * Sanitize handler configuration values via the handler's settings class.
	 *
	 * Delegates to the handler's SettingsClass::sanitize() method, which performs
	 * type coercion, term ID resolution, and value validation. This ensures all
	 * write paths (REST, CLI, abilities API) produce consistent data.
	 *
	 * A sanitizer that synthesizes keys the caller did not pass (e.g. resolving
	 * a venue name into a venue term ID) must declare those keys via
	 * SettingsClass::derived_fields() so patch-based write paths keep them (#3449).
	 *
	 * @since 0.38.0
	 * @param string $handler_slug Handler slug.
	 * @param array  $handler_config Raw configuration values to sanitize.
	 * @param bool   $log_errors Whether sanitizer failures may be logged.
	 * @return array Sanitized configuration values.
	 */
	protected function sanitizeHandlerConfig( string $handler_slug, array $handler_config, bool $log_errors = true ): array {
		$settings_class = $this->handler_abilities->getSettingsClass( $handler_slug );

		if ( ! $settings_class || ! method_exists( $settings_class, 'sanitize' ) ) {
			return $handler_config;
		}

		try {
			return $settings_class->sanitize( $handler_config );
		} catch ( \Exception $e ) {
			if ( $log_errors ) {
				do_action(
					'datamachine_log',
					'warning',
					'Handler config sanitization failed, using raw values',
					array(
						'handler_slug' => $handler_slug,
						'error'        => $e->getMessage(),
					)
				);
			}
			return $handler_config;
		}
	}

	/**
	 * Validate and merge a sparse handler configuration patch.
	 *
	 * Sanitizers commonly return complete objects containing defaults. Only
	 * explicitly patched top-level fields are merged so omitted stored values
	 * retain their value and type.
	 *
	 * Keys a sanitizer synthesizes that the caller did not pass (term ID
	 * resolution and similar derivations) are kept when the settings class
	 * declares them via derived_fields(); the sparse-patch intersect cannot
	 * tell "declared derived key" from "untouched default" on its own (#3449).
	 *
	 * @param string $handler_slug Handler slug.
	 * @param array  $existing_config Stored configuration.
	 * @param array  $handler_patch Sparse configuration patch.
	 * @param bool   $log_errors Whether sanitizer failures may be logged.
	 * @return array{valid: bool, config?: array, error?: array}
	 */
	protected function prepareHandlerConfigPatch( string $handler_slug, array $existing_config, array $handler_patch, bool $log_errors = true ): array {
		$validation = $this->validateHandlerConfig( $handler_slug, $handler_patch );
		if ( true !== $validation ) {
			return array(
				'valid' => false,
				'error' => $validation,
			);
		}

		$sanitized = $this->sanitizeHandlerConfig( $handler_slug, $handler_patch, $log_errors );
		$sanitized = array_intersect_key( $sanitized, $handler_patch + $this->getDerivedHandlerConfigFields( $handler_slug ) );
		$merged    = self::deepMergeConfig( $existing_config, $sanitized );

		return array(
			'valid'  => true,
			'config' => $this->handler_abilities->applyDefaults( $handler_slug, $merged ),
		);
	}

	/**
	 * Get the sanitizer-declared derived config field keys for a handler.
	 *
	 * A settings class whose sanitize() synthesizes keys the caller did not
	 * pass (e.g. resolving venue_name plus an address into a venue term ID)
	 * declares those keys via `public static function derived_fields(): array`.
	 * prepareHandlerConfigPatch() keeps declared keys through the sparse-patch
	 * intersect so derived values are stored rather than discarded (#3449).
	 *
	 * A declared key should also be a declared config field; applyDefaults()
	 * drops stored keys that are absent from the field schema.
	 *
	 * @param string $handler_slug Handler slug.
	 * @return array Derived field names as array keys.
	 */
	protected function getDerivedHandlerConfigFields( string $handler_slug ): array {
		$settings_class = $this->handler_abilities->getSettingsClass( $handler_slug );

		if ( ! $settings_class || ! method_exists( $settings_class, 'derived_fields' ) ) {
			return array();
		}

		$derived_fields = $settings_class::derived_fields();

		return is_array( $derived_fields ) ? array_flip( $derived_fields ) : array();
	}

	/**
	 * Validate handler_config fields against handler schema.
	 *
	 * Returns structured error data with field specs when validation fails,
	 * enabling AI agents to self-correct without trial-and-error.
	 *
	 * @param string $handler_slug Handler slug.
	 * @param array  $handler_config Configuration to validate.
	 * @return true|array True if valid, structured error array if invalid.
	 */
	protected function validateHandlerConfig( string $handler_slug, array $handler_config ): true|array {
		$config_fields = $this->handler_abilities->getConfigFields( $handler_slug );
		$valid_fields  = array_keys( $config_fields );

		if ( empty( $valid_fields ) ) {
			return true;
		}

		$unknown_fields = array_diff( array_keys( $handler_config ), $valid_fields );

		if ( ! empty( $unknown_fields ) ) {
			$field_specs = array();
			foreach ( $config_fields as $key => $field ) {
				$spec = array(
					'type'        => $field['type'] ?? 'text',
					'required'    => $field['required'] ?? false,
					'description' => $field['description'] ?? '',
				);
				if ( isset( $field['options'] ) ) {
					$spec['options'] = array_keys( $field['options'] );
				}
				if ( isset( $field['default'] ) ) {
					$spec['default'] = $field['default'];
				}
				$field_specs[ $key ] = $spec;
			}

			return array(
				'error'          => sprintf(
					'Unknown handler_config fields for %s: %s. Valid fields: %s',
					$handler_slug,
					implode( ', ', $unknown_fields ),
					implode( ', ', $valid_fields )
				),
				'unknown_fields' => $unknown_fields,
				'field_specs'    => $field_specs,
			);
		}

		return true;
	}

	/**
	 * Map handler config fields when switching handlers.
	 *
	 * @param array  $existing_config Current handler_config.
	 * @param string $target_handler Target handler slug.
	 * @param array  $explicit_map Explicit field mappings (old_field => new_field).
	 * @return array Mapped config with only valid target handler fields.
	 */
	protected function mapHandlerConfig( array $existing_config, string $target_handler, array $explicit_map ): array {
		$target_fields = array_keys( $this->handler_abilities->getConfigFields( $target_handler ) );

		if ( empty( $target_fields ) ) {
			return array();
		}

		$mapped_config = array();

		foreach ( $existing_config as $field => $value ) {
			if ( isset( $explicit_map[ $field ] ) ) {
				$mapped_field = $explicit_map[ $field ];
				if ( in_array( $mapped_field, $target_fields, true ) ) {
					$mapped_config[ $mapped_field ] = $value;
				}
				continue;
			}

			if ( in_array( $field, $target_fields, true ) ) {
				$mapped_config[ $field ] = $value;
			}
		}

		return $mapped_config;
	}

	/**
	 * Update handler configuration for a flow step.
	 *
	 * @param string $flow_step_id Flow step ID (format: pipeline_step_id_flow_id).
	 * @param string $handler_slug Handler slug to set (uses existing if empty).
	 * @param array  $handler_settings Handler configuration settings.
	 * @param bool   $validate_only Build and return the effective config without persisting.
	 * @param bool   $allow_handler_switch Whether this operation selects handlers or only patches config.
	 * @return bool|array Success status, or the effective update during validation.
	 */
	protected function updateHandler( string $flow_step_id, string $handler_slug = '', array $handler_settings = array(), bool $validate_only = false, bool $allow_handler_switch = false ): bool|array {
		$parts = apply_filters( 'datamachine_split_flow_step_id', null, $flow_step_id );
		if ( ! $parts ) {
			return $this->handlerUpdateError( $validate_only, 'Invalid flow_step_id format for handler update', array( 'flow_step_id' => $flow_step_id ) );
		}
		$flow_id = $parts['flow_id'];

		$flow = $this->db_flows->get_flow( $flow_id );
		if ( ! $flow ) {
			return $this->handlerUpdateError(
				$validate_only,
				'Flow handler update failed - flow not found',
				array(
					'flow_id'      => $flow_id,
					'flow_step_id' => $flow_step_id,
				)
			);
		}

		$flow_config = $flow['flow_config'] ?? array();

		if ( ! isset( $flow_config[ $flow_step_id ] ) ) {
			if ( ! isset( $parts['pipeline_step_id'] ) || empty( $parts['pipeline_step_id'] ) ) {
				return $this->handlerUpdateError(
					$validate_only,
					'Pipeline step ID is required for flow handler update',
					array(
						'flow_step_id' => $flow_step_id,
						'parts'        => $parts,
					)
				);
			}
			$pipeline_step_id             = $parts['pipeline_step_id'];
			$flow_config[ $flow_step_id ] = array(
				'flow_step_id'     => $flow_step_id,
				'pipeline_step_id' => $pipeline_step_id,
				'pipeline_id'      => $flow['pipeline_id'],
				'flow_id'          => $flow_id,
			);
		}

		$step = &$flow_config[ $flow_step_id ];

		$uses_handler   = FlowStepConfig::usesHandler( $step );
		$effective_slug = $uses_handler
			? FlowStepConfig::getEffectiveSlug( $step, $handler_slug )
			: ( $step['step_type'] ?? '' );

		if ( empty( $effective_slug ) ) {
			unset( $step );
			return $this->handlerUpdateError( $validate_only, 'No handler slug or step_type available for flow step update', array( 'flow_step_id' => $flow_step_id ) );
		}

		$current_slugs = FlowStepConfig::getHandlerSlugs( $step );
		if ( $uses_handler && ! $allow_handler_switch && ! in_array( $effective_slug, $current_slugs, true ) ) {
			return false;
		}

		$existing_handler_config = FlowStepConfig::getHandlerConfigForSlug( $step, $effective_slug );

		// If switching handlers, strip legacy config fields that don't belong to the new handler.
		if ( $uses_handler && $allow_handler_switch && ( $current_slugs[0] ?? '' ) !== $effective_slug ) {
			$valid_fields = array_keys( $this->handler_abilities->getConfigFields( $effective_slug ) );
			if ( ! empty( $valid_fields ) ) {
				$existing_handler_config = array_intersect_key( $existing_handler_config, array_flip( $valid_fields ) );
			} else {
				$existing_handler_config = array();
			}
		}

		$prepared = $this->prepareHandlerConfigPatch( $effective_slug, $existing_handler_config, $handler_settings, ! $validate_only );
		if ( ! $prepared['valid'] ) {
			return false;
		}
		$stored_config = $prepared['config'];

		if ( ! $uses_handler ) {
			$step['flow_step_settings'] = $stored_config;
			unset( $step['handler_slug'], $step['handler_slugs'], $step['handler_config'], $step['handler_configs'] );
		} else {
			if ( ! in_array( $effective_slug, $current_slugs, true ) ) {
				$current_slugs = array( $effective_slug );
			} elseif ( $allow_handler_switch && $current_slugs[0] !== $effective_slug ) {
				$current_slugs = array_values( array_diff( $current_slugs, array( $effective_slug ) ) );
				array_unshift( $current_slugs, $effective_slug );
			}

			$handler_configs                    = FlowStepConfig::getHandlerConfigs( $step );
			$handler_configs[ $effective_slug ] = $stored_config;
			$step['handler_slugs']              = $current_slugs;
			$step['handler_configs']            = $handler_configs;
			unset( $step['handler_slug'], $step['handler_config'] );
		}

		$step['enabled'] = true;
		unset( $step );

		if ( $validate_only ) {
			return array(
				'handler_slug'   => $effective_slug,
				'handler_config' => $stored_config,
			);
		}

		$success = $this->db_flows->update_flow(
			$flow_id,
			array(
				'flow_config' => $flow_config,
			)
		);

		if ( ! $success ) {
			do_action(
				'datamachine_log',
				'error',
				'Flow handler update failed - database update failed',
				array(
					'flow_id'      => $flow_id,
					'flow_step_id' => $flow_step_id,
					'handler_slug' => $handler_slug,
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Return an update failure without writing preview-mode logs.
	 *
	 * @param bool   $validate_only Whether the update is a non-persisting preview.
	 * @param string $message Log message.
	 * @param array  $context Log context.
	 * @return false
	 */
	private function handlerUpdateError( bool $validate_only, string $message, array $context ): false {
		if ( ! $validate_only ) {
			do_action( 'datamachine_log', 'error', $message, $context );
		}

		return false;
	}

	/**
	 * Add an additional handler to a flow step (multi-handler support).
	 *
	 * Adds handler_slug to handler_slugs array and stores its config in handler_configs.
	 *
	 * @param string $flow_step_id Flow step ID.
	 * @param string $handler_slug Handler slug to add.
	 * @param array  $handler_config Handler configuration for this handler.
	 * @return bool Success status.
	 */
	protected function addHandler( string $flow_step_id, string $handler_slug, array $handler_config = array() ): bool {
		$parts = apply_filters( 'datamachine_split_flow_step_id', null, $flow_step_id );
		if ( ! $parts ) {
			do_action( 'datamachine_log', 'error', 'Invalid flow_step_id format for add handler', array( 'flow_step_id' => $flow_step_id ) );
			return false;
		}
		$flow_id = $parts['flow_id'];

		$flow = $this->db_flows->get_flow( $flow_id );
		if ( ! $flow ) {
			do_action( 'datamachine_log', 'error', 'Flow not found for add handler', array(
				'flow_id'      => $flow_id,
				'flow_step_id' => $flow_step_id,
			) );
			return false;
		}

		$flow_config = $flow['flow_config'] ?? array();
		if ( ! isset( $flow_config[ $flow_step_id ] ) ) {
			do_action( 'datamachine_log', 'error', 'Flow step not found for add handler', array( 'flow_step_id' => $flow_step_id ) );
			return false;
		}

		$step = &$flow_config[ $flow_step_id ];

		if ( ! FlowStepConfig::isMultiHandler( $step ) ) {
			do_action( 'datamachine_log', 'error', 'Cannot add multiple handlers to single-handler step', array(
				'flow_step_id' => $flow_step_id,
				'step_type'    => $step['step_type'] ?? '',
			) );
			unset( $step );
			return false;
		}

		$existing_slugs = FlowStepConfig::getHandlerSlugs( $step );

		// Don't add duplicates.
		if ( in_array( $handler_slug, $existing_slugs, true ) ) {
			do_action( 'datamachine_log', 'warning', 'Handler already exists on step', array(
				'flow_step_id' => $flow_step_id,
				'handler_slug' => $handler_slug,
			) );
			return true;
		}

		$existing_slugs[]      = $handler_slug;
		$step['handler_slugs'] = $existing_slugs;

		// Sanitize and store per-handler config.
		$handler_configs = $step['handler_configs'] ?? array();

		if ( ! empty( $handler_config ) ) {
			$sanitized_config                 = $this->sanitizeHandlerConfig( $handler_slug, $handler_config );
			$validated_config                 = $this->handler_abilities->applyDefaults( $handler_slug, $sanitized_config );
			$handler_configs[ $handler_slug ] = $validated_config;
		} else {
			$handler_configs[ $handler_slug ] = $this->handler_abilities->applyDefaults( $handler_slug, array() );
		}

		$step['handler_configs'] = $handler_configs;
		$step['enabled']         = true;

		unset( $step );

		$success = $this->db_flows->update_flow( $flow_id, array( 'flow_config' => $flow_config ) );

		if ( ! $success ) {
			do_action( 'datamachine_log', 'error', 'Failed to add handler to flow step', array(
				'flow_step_id' => $flow_step_id,
				'handler_slug' => $handler_slug,
			) );
			return false;
		}

		do_action(
			'datamachine_log',
			'info',
			'Handler added to flow step',
			array(
				'flow_step_id'   => $flow_step_id,
				'handler_slug'   => $handler_slug,
				'total_handlers' => count( $existing_slugs ),
			)
		);

		return true;
	}

	/**
	 * Remove a handler from a multi-handler flow step.
	 *
	 * @param string $flow_step_id Flow step ID.
	 * @param string $handler_slug Handler slug to remove.
	 * @return bool Success status.
	 */
	protected function removeHandler( string $flow_step_id, string $handler_slug ): bool {
		$parts = apply_filters( 'datamachine_split_flow_step_id', null, $flow_step_id );
		if ( ! $parts ) {
			return false;
		}
		$flow_id = $parts['flow_id'];

		$flow = $this->db_flows->get_flow( $flow_id );
		if ( ! $flow ) {
			return false;
		}

		$flow_config = $flow['flow_config'] ?? array();
		if ( ! isset( $flow_config[ $flow_step_id ] ) ) {
			return false;
		}

		$step = &$flow_config[ $flow_step_id ];
		if ( ! FlowStepConfig::isMultiHandler( $step ) ) {
			unset( $step );
			return false;
		}

		$existing_slugs = FlowStepConfig::getHandlerSlugs( $step );
		$existing_slugs = array_values( array_filter( $existing_slugs, fn( $s ) => $s !== $handler_slug ) );

		$step['handler_slugs'] = $existing_slugs;

		$handler_configs = $step['handler_configs'] ?? array();
		unset( $handler_configs[ $handler_slug ] );
		$step['handler_configs'] = $handler_configs;

		unset( $step );

		return $this->db_flows->update_flow( $flow_id, array( 'flow_config' => $flow_config ) );
	}

	/**
	 * Recursively merge an incoming config patch onto an existing config.
	 *
	 * Behaves like array_merge() for top-level scalar keys, but when both the
	 * existing and incoming value for a key are associative arrays it recurses
	 * so a partial nested patch keeps the existing sibling keys it didn't
	 * restate. Numeric-keyed (list) arrays are replaced wholesale because
	 * positional list merging has no unambiguous meaning.
	 *
	 * This is what makes a `{"params":{"message":"..."}}` handler-config update
	 * atomic for the rest of the `params` object: channel/recipient survive
	 * even though they weren't included in the patch (#2673).
	 *
	 * @param array $existing Existing stored config.
	 * @param array $patch    Incoming patch values.
	 * @return array Deep-merged config.
	 */
	protected static function deepMergeConfig( array $existing, array $patch ): array {
		foreach ( $patch as $key => $value ) {
			if (
				is_string( $key )
				&& isset( $existing[ $key ] )
				&& is_array( $existing[ $key ] )
				&& is_array( $value )
				&& self::isAssociativeArray( $existing[ $key ] )
				&& self::isAssociativeArray( $value )
			) {
				$existing[ $key ] = self::deepMergeConfig( $existing[ $key ], $value );
				continue;
			}

			$existing[ $key ] = $value;
		}

		return $existing;
	}

	/**
	 * Determine whether an array is associative (string keys) vs a list.
	 *
	 * An empty array is treated as associative so an empty incoming patch
	 * object doesn't clobber an existing nested map.
	 *
	 * @param array $value Array to inspect.
	 * @return bool True when the array has no sequential integer keys.
	 */
	private static function isAssociativeArray( array $value ): bool {
		if ( array() === $value ) {
			return true;
		}

		return array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}

	/**
	 * Update the per-flow user message for an AI step.
	 *
	 * Post-#1291 the dedicated `user_message` slot is gone. This helper
	 * is the public-facing shim that lets existing callers (CLI's
	 * `--set-user-message`, ConfigureFlowSteps, the CreateFlow ability,
	 * the React UI's save path) keep their input contract while we
	 * route the write through the unified `prompt_queue` storage:
	 *
	 *   - Replace the entire prompt_queue with a single `{prompt, added_at}`
	 *     entry containing the new user message.
	 *   - Set queue_mode to "static" so the entry is peeked (not popped)
	 *     every tick — this is the direct equivalent of the legacy
	 *     "single user_message that runs every tick" semantic.
	 *
	 * Empty input (`""`) clears the queue entirely. The seeded entry's
	 * shape mirrors `QueueAbility::executeQueueAdd`'s output so any
	 * subsequent `flow queue list` rendering looks identical to a
	 * manually-added prompt.
	 *
	 * @param string $flow_step_id Flow step ID (format: pipeline_step_id_flow_id).
	 * @param string $user_message User message content.
	 * @return bool Success status.
	 */
	protected function updateUserMessage( string $flow_step_id, string $user_message ): bool {
		$parts = apply_filters( 'datamachine_split_flow_step_id', null, $flow_step_id );
		if ( ! $parts ) {
			do_action( 'datamachine_log', 'error', 'Invalid flow_step_id format for user message update', array( 'flow_step_id' => $flow_step_id ) );
			return false;
		}
		$flow_id = $parts['flow_id'];

		$flow = $this->db_flows->get_flow( $flow_id );
		if ( ! $flow ) {
			do_action(
				'datamachine_log',
				'error',
				'Flow user message update failed - flow not found',
				array(
					'flow_id'      => $flow_id,
					'flow_step_id' => $flow_step_id,
				)
			);
			return false;
		}

		$flow_config = $flow['flow_config'] ?? array();

		if ( ! isset( $flow_config[ $flow_step_id ] ) ) {
			do_action(
				'datamachine_log',
				'error',
				'Flow user message update failed - flow step not found',
				array(
					'flow_id'      => $flow_id,
					'flow_step_id' => $flow_step_id,
				)
			);
			return false;
		}

		$sanitized = wp_unslash( sanitize_textarea_field( $user_message ) );

		// Empty input clears the queue entirely (matches the pre-#1291
		// behaviour of unsetting user_message via empty string).
		if ( '' === trim( $sanitized ) ) {
			$flow_config[ $flow_step_id ]['prompt_queue'] = array();
		} else {
			$flow_config[ $flow_step_id ]['prompt_queue'] = array(
				array(
					'prompt'   => $sanitized,
					'added_at' => gmdate( 'c' ),
				),
			);
		}
		$flow_config[ $flow_step_id ]['queue_mode'] = 'static';

		$success = $this->db_flows->update_flow(
			$flow_id,
			array(
				'flow_config' => $flow_config,
			)
		);

		if ( ! $success ) {
			do_action(
				'datamachine_log',
				'error',
				'Flow user message update failed - database update error',
				array(
					'flow_id'      => $flow_id,
					'flow_step_id' => $flow_step_id,
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Persist the opt-in AI step handler call limit (`max_handler_calls`).
	 *
	 * A value of 1 removes the field so the step returns to the default
	 * single-handler-call behavior.
	 *
	 * @param string $flow_step_id      Flow step ID.
	 * @param int    $max_handler_calls Normalized limit.
	 * @return bool
	 */
	protected function updateMaxHandlerCalls( string $flow_step_id, int $max_handler_calls ): bool {
		$parts = apply_filters( 'datamachine_split_flow_step_id', null, $flow_step_id );
		if ( ! $parts ) {
			return false;
		}
		$flow_id = $parts['flow_id'];

		$flow = $this->db_flows->get_flow( $flow_id );
		if ( ! $flow ) {
			return false;
		}

		$flow_config = $flow['flow_config'] ?? array();
		if ( ! isset( $flow_config[ $flow_step_id ] ) ) {
			return false;
		}

		if ( $max_handler_calls > HandlerCallLimit::DEFAULT_LIMIT ) {
			$flow_config[ $flow_step_id ][ HandlerCallLimit::FIELD ] = $max_handler_calls;
		} else {
			unset( $flow_config[ $flow_step_id ][ HandlerCallLimit::FIELD ] );
		}

		return (bool) $this->db_flows->update_flow(
			$flow_id,
			array(
				'flow_config' => $flow_config,
			)
		);
	}
}
