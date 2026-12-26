<?php
/**
 * Canonical workflow ability registrations.
 *
 * Three abilities, all dispatchers — agents-api itself ships no runner;
 * consumers register a runtime via `register_workflow_runtime_handler()`
 * (the `wp_agent_workflow_runtime_handlers` filter):
 *
 *   - `agents/run-workflow`      — execute a workflow by id (or inline spec).
 *   - `agents/validate-workflow` — structural validate (no DB / runtime touch).
 *   - `agents/describe-workflow` — return the registered spec + input schema.
 *
 * The dispatcher mirrors `agents/chat` (#100) so the two contracts are
 * familiar to consumers: validate input, look up a registered handler,
 * call it, fire observability hooks on failure.
 *
 * @package AgentsAPI
 * @since   0.103.0
 */

namespace AgentsAPI\AI\Workflows;

defined( 'ABSPATH' ) || exit;

const AGENTS_RUN_WORKFLOW_ABILITY             = 'agents/run-workflow';
const AGENTS_VALIDATE_WORKFLOW_ABILITY        = 'agents/validate-workflow';
const AGENTS_DESCRIBE_WORKFLOW_ABILITY        = 'agents/describe-workflow';
const AGENTS_GET_WORKFLOW_RUN_ABILITY         = 'agents/get-workflow-run';
const AGENTS_CANCEL_WORKFLOW_RUN_ABILITY      = 'agents/cancel-workflow-run';
const AGENTS_LIST_WORKFLOW_RUN_EVENTS_ABILITY = 'agents/list-workflow-run-events';

add_action(
	'wp_abilities_api_categories_init',
	static function (): void {
		if ( wp_has_ability_category( 'agents-api' ) ) {
			return;
		}

		wp_register_ability_category(
			'agents-api',
			array(
				'label'       => 'Agents API',
				'description' => 'Cross-cutting abilities provided by the Agents API substrate (connector dispatch, canonical chat contract, and workflow dispatch).',
			)
		);
	}
);

add_action(
	'wp_abilities_api_init',
	static function (): void {
		if ( ! wp_has_ability( AGENTS_RUN_WORKFLOW_ABILITY ) ) {
			wp_register_ability(
				AGENTS_RUN_WORKFLOW_ABILITY,
				array(
					'label'               => 'Run Workflow',
					'description'         => 'Canonical entry point for running a registered workflow. Routes to the runtime that owns the target workflow via the wp_agent_workflow_runtime_handlers map. When no runtime is identifiable, dispatches to the single registered handler if exactly one is registered; zero or more than one is an error.',
					'category'            => 'agents-api',
					'input_schema'        => agents_run_workflow_input_schema(),
					'output_schema'       => agents_run_workflow_output_schema(),
					'execute_callback'    => __NAMESPACE__ . '\\agents_run_workflow_dispatch',
					'permission_callback' => __NAMESPACE__ . '\\agents_run_workflow_permission',
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array(
							'destructive' => true,
							'idempotent'  => false,
						),
					),
				)
			);
		}

		if ( ! wp_has_ability( AGENTS_VALIDATE_WORKFLOW_ABILITY ) ) {
			wp_register_ability(
				AGENTS_VALIDATE_WORKFLOW_ABILITY,
				array(
					'label'               => 'Validate Workflow Spec',
					'description'         => 'Structural validation of a workflow spec. Returns a list of structured errors (or an empty list when valid). Does not touch any runtime or storage.',
					'category'            => 'agents-api',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'spec' ),
						'properties' => array(
							'spec' => array(
								'type'        => 'object',
								'description' => 'Raw workflow spec to validate.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'required'   => array( 'valid', 'errors' ),
						'properties' => array(
							'valid'  => array( 'type' => 'boolean' ),
							'errors' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'path'    => array( 'type' => 'string' ),
										'code'    => array( 'type' => 'string' ),
										'message' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
					'execute_callback'    => __NAMESPACE__ . '\\agents_validate_workflow',
					'permission_callback' => __NAMESPACE__ . '\\agents_validate_workflow_permission',
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array( 'idempotent' => true ),
					),
				)
			);
		}

		if ( ! wp_has_ability( AGENTS_DESCRIBE_WORKFLOW_ABILITY ) ) {
			wp_register_ability(
				AGENTS_DESCRIBE_WORKFLOW_ABILITY,
				array(
					'label'               => 'Describe Workflow',
					'description'         => 'Return a registered workflow spec along with its input declarations. Useful for callers that want to enumerate or render workflows without executing them.',
					'category'            => 'agents-api',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'workflow_id' ),
						'properties' => array(
							'workflow_id' => array( 'type' => 'string' ),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'spec'   => array( 'type' => array( 'object', 'null' ) ),
							'inputs' => array( 'type' => array( 'object', 'null' ) ),
						),
					),
					'execute_callback'    => __NAMESPACE__ . '\\agents_describe_workflow',
					'permission_callback' => __NAMESPACE__ . '\\agents_run_workflow_permission',
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array( 'idempotent' => true ),
					),
				)
			);
		}

		$run_control_abilities = array(
			AGENTS_GET_WORKFLOW_RUN_ABILITY         => array(
				'label'            => 'Get Workflow Run',
				'description'      => 'Read the canonical status envelope for an addressable workflow run.',
				'input_schema'     => agents_workflow_run_id_input_schema(),
				'output_schema'    => agents_workflow_run_control_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_get_workflow_run',
				'permission'       => __NAMESPACE__ . '\\agents_workflow_run_read_permission',
				'annotations'      => array( 'idempotent' => true ),
			),
			AGENTS_CANCEL_WORKFLOW_RUN_ABILITY      => array(
				'label'            => 'Cancel Workflow Run',
				'description'      => 'Request best-effort cancellation for an addressable workflow run.',
				'input_schema'     => agents_workflow_run_id_input_schema(),
				'output_schema'    => agents_workflow_run_control_output_schema( true ),
				'execute_callback' => __NAMESPACE__ . '\\agents_cancel_workflow_run',
				'permission'       => __NAMESPACE__ . '\\agents_workflow_run_cancel_permission',
				'annotations'      => array(
					'destructive' => true,
					'idempotent'  => true,
				),
			),
			AGENTS_LIST_WORKFLOW_RUN_EVENTS_ABILITY => array(
				'label'            => 'List Workflow Run Events',
				'description'      => 'List canonical lifecycle events for an addressable workflow run.',
				'input_schema'     => agents_workflow_run_events_input_schema(),
				'output_schema'    => agents_workflow_run_events_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_list_workflow_run_events',
				'permission'       => __NAMESPACE__ . '\\agents_workflow_run_read_permission',
				'annotations'      => array( 'idempotent' => true ),
			),
		);

		foreach ( $run_control_abilities as $ability => $args ) {
			if ( wp_has_ability( $ability ) ) {
				continue;
			}

			wp_register_ability(
				$ability,
				array(
					'label'               => $args['label'],
					'description'         => $args['description'],
					'category'            => 'agents-api',
					'input_schema'        => $args['input_schema'],
					'output_schema'       => $args['output_schema'],
					'execute_callback'    => $args['execute_callback'],
					'permission_callback' => $args['permission'],
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => $args['annotations'],
					),
				)
			);
		}
	}
);

/**
 * Resolve the owning runtime key that should route a `agents/run-workflow`
 * dispatch (#567).
 *
 * Resolution order:
 *
 *   1. Explicit `runtime` input — the caller targets a runtime directly. This
 *      is the only way to route an inline `spec` or a store-owned workflow
 *      that is not in the in-memory registry.
 *   2. The registered workflow's spec `meta['runtime']` — a spec declares its
 *      owning runtime key in its free-form `meta` map when it is registered,
 *      so dispatches by `workflow_id` route to the registering runtime.
 *   3. Empty string — no runtime is identifiable. The dispatcher then applies
 *      the unattributed-dispatch rule: {@see agents_run_workflow_dispatch()}.
 *
 * @since 0.13.0
 *
 * @param array<mixed> $input Canonical run-workflow input.
 * @return string The owning runtime key, or '' when unidentifiable.
 */
function agents_workflow_resolve_dispatch_runtime( array $input ): string {
	$explicit = is_string( $input['runtime'] ?? null ) ? trim( $input['runtime'] ) : '';
	if ( '' !== $explicit ) {
		return $explicit;
	}

	$workflow_id = is_string( $input['workflow_id'] ?? null ) ? $input['workflow_id'] : '';
	if ( '' === $workflow_id ) {
		return '';
	}

	$spec = WP_Agent_Workflow_Registry::find( $workflow_id );
	if ( null === $spec ) {
		return '';
	}

	$meta = $spec->get_meta();
	return is_string( $meta['runtime'] ?? null ) ? trim( $meta['runtime'] ) : '';
}

/**
 * Dispatch a workflow run to the runtime that owns the target workflow.
 *
 * Routing is scoped by the run's owning runtime key (#567): when a runtime is
 * identifiable (explicit `runtime` input, or the target workflow's registered
 * spec `meta['runtime']`), the dispatcher looks it up in the runtime-scoped
 * handler map ({@see 'wp_agent_workflow_runtime_handlers'}) and calls ONLY the
 * handler registered under that key. Two consumers on one site can each
 * register a handler and neither receives the other's dispatches. An
 * attributed runtime with no matching entry is a `no_handler` error — there is
 * no fallback to any other registered handler.
 *
 * When no runtime is identifiable (no explicit `runtime` input and no
 * registered spec `meta['runtime']`), the unattributed-dispatch rule applies:
 * exactly one registered handler dispatches unambiguously; zero registered
 * handlers is the same `no_handler` error; more than one registered handler
 * is `agents_run_workflow_ambiguous_runtime` — the dispatcher can't guess
 * which of several runtimes should own an unattributed run, so the caller
 * must supply an explicit `runtime` input.
 *
 * @since  0.103.0
 * @since  0.13.0 Routes by owning runtime key via `wp_agent_workflow_runtime_handlers`.
 * @since  0.16.0 Removed the first-callable-wins fallback (#572). Unattributed
 *                dispatch now requires exactly one registered handler.
 *
 * @param  array<mixed> $input Canonical run-workflow input.
 * @return array<mixed>|\WP_Error Canonical output, or WP_Error if the handler can't be resolved unambiguously.
 */
function agents_run_workflow_dispatch( array $input ) {
	$runtime = agents_workflow_resolve_dispatch_runtime( $input );

	/**
	 * Filter the runtime-scoped workflow handler map (#567).
	 *
	 * Consumers register their handler keyed by the opaque runtime key they
	 * own: array<string runtime, callable handler>. A handler receives the
	 * canonical input array and returns either the canonical output or
	 * WP_Error.
	 *
	 * Use {@see register_workflow_runtime_handler()} to add an entry.
	 *
	 * @since 0.13.0
	 *
	 * @param array<string,callable> $handlers Runtime key → handler map. Empty by default.
	 * @param string                 $runtime  The resolved owning runtime key ('' when unattributed).
	 * @param array<mixed>           $input    The canonical input being dispatched.
	 */
	$handlers = (array) apply_filters( 'wp_agent_workflow_runtime_handlers', array(), $runtime, $input );

	if ( '' !== $runtime ) {
		// Attributed dispatch: exactly the entry matching the target
		// workflow's owning runtime, or `no_handler` — no fallback to any
		// other registered handler.
		$handler = $handlers[ $runtime ] ?? null;
	} elseif ( 1 === count( $handlers ) ) {
		// Unattributed dispatch: unambiguous only when exactly one runtime
		// is registered on the site.
		$handler = reset( $handlers );
	} elseif ( count( $handlers ) > 1 ) {
		$ambiguous_keys = array_keys( $handlers );
		sort( $ambiguous_keys );

		/** This action is documented below. */
		do_action( 'agents_run_workflow_dispatch_failed', 'agents_run_workflow_ambiguous_runtime', $input );

		return new \WP_Error(
			'agents_run_workflow_ambiguous_runtime',
			sprintf(
				'agents/run-workflow could not identify an owning runtime and more than one runtime is registered (%s). Pass an explicit `runtime` input, or register the target workflow\'s spec with meta.runtime.',
				implode( ', ', $ambiguous_keys )
			)
		);
	} else {
		$handler = null;
	}

	if ( ! is_callable( $handler ) ) {
		/**
		 * Fires when agents/run-workflow dispatched but no handler was
		 * registered. Use for sysadmin-side observability.
		 *
		 * @since 0.103.0
		 *
		 * @param string $reason Always `'no_handler'` for this branch (or
		 *                       `'agents_run_workflow_ambiguous_runtime'` for
		 *                       the ambiguous-runtime branch above).
		 * @param array<mixed>  $input  The canonical input that was rejected.
		 */
		do_action( 'agents_run_workflow_dispatch_failed', 'no_handler', $input );

		return new \WP_Error(
			'agents_run_workflow_no_handler',
			'No agents/run-workflow handler is registered for this dispatch. Install a consumer plugin that registers a runtime via register_workflow_runtime_handler(), or pass a `runtime` input matching a registered handler.'
		);
	}

	$result = call_user_func( $handler, $input );

	if ( is_wp_error( $result ) ) {
		/** This action is documented above. */
		do_action( 'agents_run_workflow_dispatch_failed', $result->get_error_code(), $input );
		return $result;
	}

	if ( ! is_array( $result ) ) {
		/** This action is documented above. */
		do_action( 'agents_run_workflow_dispatch_failed', 'invalid_result', $input );
		return new \WP_Error(
			'agents_run_workflow_invalid_result',
			'agents/run-workflow handler returned an unexpected result type. Handlers must return an array matching the canonical output shape or a WP_Error.'
		);
	}

	return $result;
}

/**
 * `agents/validate-workflow` execute callback. Pure substrate — no
 * runtime hookup needed.
 *
 * @since  0.103.0
 *
 * @param  array<mixed> $input
 * @return array<mixed>
 */
function agents_validate_workflow( array $input ): array {
	$errors = WP_Agent_Workflow_Spec_Validator::validate( (array) ( $input['spec'] ?? array() ) );
	return array(
		'valid'  => empty( $errors ),
		'errors' => $errors,
	);
}

/**
 * `agents/describe-workflow` execute callback. Reads the in-memory
 * registry only — Store-backed workflows are described by their consumer.
 *
 * @since  0.103.0
 *
 * @param  array<mixed> $input
 * @return array<mixed>
 */
function agents_describe_workflow( array $input ): array {
	$workflow_id = is_string( $input['workflow_id'] ?? null ) ? $input['workflow_id'] : '';
	$spec        = WP_Agent_Workflow_Registry::find( $workflow_id );
	if ( null === $spec ) {
		return array(
			'spec'   => null,
			'inputs' => null,
		);
	}
	return array(
		'spec'   => $spec->to_array(),
		'inputs' => $spec->get_inputs(),
	);
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_get_workflow_run( array $input ) {
	$handler = apply_filters( 'wp_agent_workflow_run_status_handler', null, $input );
	if ( is_callable( $handler ) ) {
		$result = \AgentsAPI\AI\WP_Agent_Run_Control::normalize_run_result( call_user_func( $handler, $input ), 'agents_workflow_run_invalid_status' );
		return is_wp_error( $result ) ? $result : agents_workflow_run_observer_payload( $result, $input );
	}

	$run = \AgentsAPI\AI\WP_Agent_Run_Control::get_run( WP_Agent_Workflow_Runner::RUN_CONTROL_STORE, agents_workflow_string( $input['run_id'] ?? '' ) );
	if ( null === $run ) {
		return new \WP_Error( 'agents_workflow_run_not_found', 'No workflow run was found for the requested run_id.' );
	}

	return agents_workflow_run_observer_payload( $run, $input );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_cancel_workflow_run( array $input ) {
	$handler = apply_filters( 'wp_agent_workflow_run_cancel_handler', null, $input );
	if ( is_callable( $handler ) ) {
		$result = \AgentsAPI\AI\WP_Agent_Run_Control::normalize_cancel_result( call_user_func( $handler, $input ), 'agents_workflow_run_invalid_cancel_result' );
	} else {
		$result = \AgentsAPI\AI\WP_Agent_Run_Control::request_cancel( WP_Agent_Workflow_Runner::RUN_CONTROL_STORE, agents_workflow_string( $input['run_id'] ?? '' ) );
		if ( null === $result ) {
			return new \WP_Error( 'agents_workflow_run_not_found', 'No workflow run was found for the requested run_id.' );
		}
		$result = \AgentsAPI\AI\WP_Agent_Run_Control::normalize_cancel_result( $result, 'agents_workflow_run_invalid_cancel_result' );
	}

	return $result;
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_list_workflow_run_events( array $input ) {
	$handler = apply_filters( 'wp_agent_workflow_run_events_handler', null, $input );
	if ( is_callable( $handler ) ) {
		$result = \AgentsAPI\AI\WP_Agent_Run_Control::normalize_events_result( call_user_func( $handler, $input ), 'agents_workflow_run_invalid_events_result' );
		return is_wp_error( $result ) ? $result : agents_workflow_run_observer_payload( $result, $input );
	}

	$result = \AgentsAPI\AI\WP_Agent_Run_Control::list_events(
		WP_Agent_Workflow_Runner::RUN_CONTROL_STORE,
		agents_workflow_string( $input['run_id'] ?? '' ),
		agents_workflow_string( $input['cursor'] ?? '' ),
		'' !== agents_workflow_string( $input['limit'] ?? '' ) ? (int) agents_workflow_string( $input['limit'] ?? '' ) : 100
	);

	if ( null === $result ) {
		return new \WP_Error( 'agents_workflow_run_not_found', 'No workflow run was found for the requested run_id.' );
	}

	return agents_workflow_run_observer_payload( $result, $input );
}

/**
 * Permission gate for the workflow abilities. Same default as
 * `agents/chat`: `manage_options`. Consumers with their own auth model
 * (HMAC-signed webhook, OAuth bearer, scheduled action) widen via the
 * `agents_run_workflow_permission` filter.
 *
 * @since 0.103.0
 *
 * @param array<mixed> $input Canonical input.
 * @return bool
 */
function agents_run_workflow_permission( array $input ): bool {
	/**
	 * Filter the permission decision for the canonical workflow abilities.
	 *
	 * @since 0.103.0
	 *
	 * @param bool  $allowed Default: current_user_can( 'manage_options' ).
	 * @param array<mixed> $input   The canonical input being authorized.
	 */
	return (bool) apply_filters(
		'agents_run_workflow_permission',
		current_user_can( 'manage_options' ),
		$input
	);
}

/**
 * Permission gate for `agents/validate-workflow`. Validation has no side
 * effects and exposes no information beyond what the caller already
 * supplied, so the default is more permissive than `agents/run-workflow`:
 * any logged-in user can lint a spec they're authoring. Anonymous callers
 * are still rejected unless the filter widens the gate.
 *
 * @since 0.103.0
 *
 * @param array<mixed> $input
 * @return bool
 */
function agents_validate_workflow_permission( array $input ): bool {
	/**
	 * Filter the permission decision for `agents/validate-workflow`.
	 *
	 * @since 0.103.0
	 *
	 * @param bool  $allowed Default: any logged-in user.
	 * @param array<mixed> $input
	 */
	return (bool) apply_filters(
		'agents_validate_workflow_permission',
		is_user_logged_in(),
		$input
	);
}

/** @param array<string,mixed> $input Ability input. */
function agents_workflow_run_read_permission( array $input ): bool {
	$allowed = function_exists( 'current_user_can' ) ? current_user_can( 'read' ) : false;
	return (bool) apply_filters( 'agents_workflow_run_read_permission', $allowed, $input );
}

/**
 * Gate for whether a reader may see unredacted workflow run metadata. The
 * read gate above stays permissive (any `read`-capable user can poll a run
 * they know the id of), but sensitive run metadata is only exposed to
 * managers by default — mirroring the chat/task/runtime-package abilities.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_workflow_run_unredacted_read_permission( array $input ): bool {
	$allowed = function_exists( 'current_user_can' ) ? current_user_can( 'manage_options' ) : false;
	return (bool) apply_filters( 'agents_workflow_run_unredacted_read_permission', $allowed, $input );
}

/**
 * Project a run/event-page payload for the current reader: full fidelity for
 * privileged callers, redacted metadata for everyone else. Fails closed —
 * non-managers never receive raw run metadata.
 *
 * @param array<string,mixed> $payload Run or event-page payload.
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>
 */
function agents_workflow_run_observer_payload( array $payload, array $input ): array {
	return agents_workflow_run_unredacted_read_permission( $input ) ? $payload : \AgentsAPI\AI\WP_Agent_Run_Control::redacted_observer_payload( $payload );
}

/** @param array<string,mixed> $input Ability input. */
function agents_workflow_run_cancel_permission( array $input ): bool {
	$allowed = function_exists( 'current_user_can' ) ? current_user_can( 'manage_options' ) : false;
	return (bool) apply_filters( 'agents_workflow_run_cancel_permission', $allowed, $input );
}

/**
 * Canonical input schema for `agents/run-workflow`.
 *
 * @since  0.103.0
 *
 * @return array<mixed>
 * @return array<string, mixed>
 */
function agents_run_workflow_input_schema(): array {
	return array(
		'type'       => 'object',
		'properties' => array(
			'workflow_id' => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Id of a registered or stored workflow to run. Pass `null` to run an inline `spec` instead.',
			),
			'runtime'     => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Owning runtime key to route the dispatch to (#567). Opaque, consumer-chosen. Overrides the registered workflow spec\'s meta.runtime; omit to route by the spec, or when exactly one runtime handler is registered on the site. Required when more than one runtime handler is registered and the spec has no meta.runtime.',
			),
			'spec'        => array(
				'type'        => array( 'object', 'null' ),
				'description' => 'Inline workflow spec to run. Use when the workflow is not (yet) persisted. Either `workflow_id` or `spec` must be provided.',
			),
			'inputs'      => array(
				'type'        => 'object',
				'description' => 'Map of input_name => value supplied to the workflow. Required inputs missing here cause an early failure.',
				'default'     => array(),
			),
			'options'     => array(
				'type'        => 'object',
				'description' => 'Runtime options forwarded to the runner. Recognized keys: run_id, continue_on_error, metadata, evidence_refs, artifacts, logs.',
				'default'     => array(),
			),
		),
	);
}

/**
 * Canonical output schema for `agents/run-workflow`.
 *
 * @since  0.103.0
 *
 * @return array<mixed>
 * @return array<string, mixed>
 */
function agents_run_workflow_output_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'run_id', 'workflow_id', 'status' ),
		'properties' => array(
			'run_id'        => array( 'type' => 'string' ),
			'workflow_id'   => array( 'type' => 'string' ),
			'status'        => array(
				'type' => 'string',
				'enum' => array( 'pending', 'running', 'succeeded', 'failed', 'skipped', 'suspended' ),
			),
			'output'        => array( 'type' => 'object' ),
			'steps'         => array( 'type' => 'array' ),
			'error'         => array( 'type' => array( 'object', 'null' ) ),
			'started_at'    => array( 'type' => 'integer' ),
			'ended_at'      => array( 'type' => 'integer' ),
			'metadata'      => array( 'type' => 'object' ),
			'evidence_refs' => array(
				'type'        => 'array',
				'description' => 'Neutral JSON-serializable artifact/log references owned by the host runtime.',
			),
			'artifacts'     => array(
				'type'        => 'array',
				'description' => 'Normalized artifact descriptors produced by the workflow run.',
			),
			'logs'          => array(
				'type'        => 'array',
				'description' => 'Normalized log entries produced by the workflow run.',
			),
			'replay'        => array(
				'type'       => 'object',
				'properties' => array(
					'run_record_schema_version' => array( 'type' => 'integer' ),
					'workflow_spec_version'     => array( 'type' => 'string' ),
					'workflow_spec_hash'        => array( 'type' => 'string' ),
					'workflow_spec_snapshot'    => array( 'type' => 'object' ),
				),
			),
		),
	);
}

/** @return array<string,mixed> */
function agents_workflow_run_id_input_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'run_id' ),
		'properties' => array(
			'run_id' => array( 'type' => 'string' ),
		),
	);
}

/** @return array<string,mixed> */
function agents_workflow_run_events_input_schema(): array {
	$schema               = agents_workflow_run_id_input_schema();
	$properties           = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();
	$properties['cursor'] = array( 'type' => 'string' );
	$properties['limit']  = array( 'type' => 'integer' );
	$schema['properties'] = $properties;
	return $schema;
}

/** @return array<string,mixed> */
function agents_workflow_run_control_output_schema( bool $include_cancelled = false ): array {
	$properties = array(
		'run_id'      => array( 'type' => 'string' ),
		'status'      => array(
			'type' => 'string',
			'enum' => \AgentsAPI\AI\WP_Agent_Run_Control::statuses(),
		),
		'started_at'  => array( 'type' => 'string' ),
		'updated_at'  => array( 'type' => 'string' ),
		'workflow_id' => array( 'type' => 'string' ),
		'metadata'    => array( 'type' => 'object' ),
	);
	$required   = array( 'run_id', 'status', 'started_at', 'updated_at', 'metadata' );
	if ( $include_cancelled ) {
		$required[]              = 'cancelled';
		$properties['cancelled'] = array( 'type' => 'boolean' );
	}

	return array(
		'type'       => 'object',
		'required'   => $required,
		'properties' => $properties,
	);
}

/** @return array<string,mixed> */
function agents_workflow_run_events_output_schema(): array {
	$schema                 = agents_workflow_run_control_output_schema();
	$required               = is_array( $schema['required'] ?? null ) ? array_values( $schema['required'] ) : array();
	$properties             = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();
	$required[]             = 'events';
	$required[]             = 'cursor';
	$required[]             = 'has_more';
	$properties['events']   = array(
		'type'  => 'array',
		'items' => array( 'type' => 'object' ),
	);
	$properties['cursor']   = array( 'type' => 'string' );
	$properties['has_more'] = array( 'type' => 'boolean' );
	$schema['required']     = $required;
	$schema['properties']   = $properties;
	return $schema;
}

function agents_workflow_string( mixed $value ): string {
	return is_scalar( $value ) ? trim( (string) $value ) : '';
}

/**
 * Convenience helper for consumers: register a callable as the handler for ONE
 * runtime key (#567). The dispatcher routes only dispatches whose owning
 * runtime matches `$runtime` to this handler — registering here never captures
 * another runtime's dispatches.
 *
 * @since 0.13.0
 *
 * @param string   $runtime  Opaque runtime key this handler owns.
 * @param callable $handler  Receives the canonical input array, returns the
 *                           canonical output array or WP_Error.
 * @param int      $priority Filter priority. Default 10.
 */
function register_workflow_runtime_handler( string $runtime, callable $handler, int $priority = 10 ): void {
	add_filter(
		'wp_agent_workflow_runtime_handlers',
		static function ( array $handlers, string $resolved, array $input ) use ( $runtime, $handler ) {
			unset( $resolved, $input );
			$handlers[ $runtime ] = $handler;
			return $handlers;
		},
		$priority,
		3
	);
}
