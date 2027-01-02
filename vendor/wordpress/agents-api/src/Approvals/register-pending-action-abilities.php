<?php
/**
 * Canonical pending-action ability registrations.
 *
 * @package AgentsAPI
 * @since   next
 */

namespace AgentsAPI\AI\Approvals;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\WP_Agent_Execution_Principal;

use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_context;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_owned_session;

defined( 'ABSPATH' ) || exit;

const AGENTS_LIST_PENDING_ACTIONS_ABILITY    = 'agents/list-pending-actions';
const AGENTS_SUMMARY_PENDING_ACTIONS_ABILITY = 'agents/summary-pending-actions';
const AGENTS_GET_PENDING_ACTION_ABILITY      = 'agents/get-pending-action';
const AGENTS_RESOLVE_PENDING_ACTION_ABILITY  = 'agents/resolve-pending-action';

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
				'description' => 'Cross-cutting abilities provided by the Agents API substrate.',
			)
		);
	}
);

add_action(
	'wp_abilities_api_init',
	static function (): void {
		$abilities = array(
			AGENTS_LIST_PENDING_ACTIONS_ABILITY    => array(
				'label'            => 'List Pending Actions',
				'description'      => 'List pending action records from the pending action store.',
				'input_schema'     => agents_pending_action_filters_input_schema(),
				'output_schema'    => agents_list_pending_actions_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_list_pending_actions',
				'idempotent'       => true,
			),
			AGENTS_SUMMARY_PENDING_ACTIONS_ABILITY => array(
				'label'            => 'Summarize Pending Actions',
				'description'      => 'Summarize pending action records from the pending action store.',
				'input_schema'     => agents_pending_action_filters_input_schema(),
				'output_schema'    => array( 'type' => 'object' ),
				'execute_callback' => __NAMESPACE__ . '\\agents_summary_pending_actions',
				'idempotent'       => true,
			),
			AGENTS_GET_PENDING_ACTION_ABILITY      => array(
				'label'            => 'Get Pending Action',
				'description'      => 'Fetch one pending action record from the pending action store.',
				'input_schema'     => agents_get_pending_action_input_schema(),
				'output_schema'    => agents_get_pending_action_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_get_pending_action',
				'idempotent'       => true,
			),
			AGENTS_RESOLVE_PENDING_ACTION_ABILITY  => array(
				'label'            => 'Resolve Pending Action',
				'description'      => 'Accept or reject a pending action through the pending action resolver.',
				'input_schema'     => agents_resolve_pending_action_input_schema(),
				'output_schema'    => agents_resolve_pending_action_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_resolve_pending_action',
				'permission'       => __NAMESPACE__ . '\\agents_resolve_pending_action_permission',
				'idempotent'       => false,
			),
		);

		foreach ( $abilities as $name => $ability ) {
			if ( wp_has_ability( $name ) ) {
				continue;
			}

			wp_register_ability(
				$name,
				array(
					'label'               => $ability['label'],
					'description'         => $ability['description'],
					'category'            => 'agents-api',
					'input_schema'        => $ability['input_schema'],
					'output_schema'       => $ability['output_schema'],
					'execute_callback'    => $ability['execute_callback'],
					'permission_callback' => $ability['permission'] ?? __NAMESPACE__ . '\\agents_pending_action_permission',
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array(
							'destructive' => ! $ability['idempotent'],
							'idempotent'  => $ability['idempotent'],
						),
					),
				)
			);
		}
	}
);

/**
 * Discover the pending action store.
 *
 * @param array<string,mixed> $input Ability input.
 * @return WP_Agent_Pending_Action_Store|null
 */
function agents_get_pending_action_store( array $input = array() ): ?WP_Agent_Pending_Action_Store {
	$store = apply_filters( 'wp_agent_pending_action_store', null, $input );

	return $store instanceof WP_Agent_Pending_Action_Store ? $store : null;
}

/**
 * Discover the pending action resolver.
 *
 * @param array<string,mixed> $input Ability input.
 * @return WP_Agent_Pending_Action_Resolver|null
 */
function agents_get_pending_action_resolver( array $input = array() ): ?WP_Agent_Pending_Action_Resolver {
	$resolver = apply_filters( 'wp_agent_pending_action_resolver', null, $input );

	return $resolver instanceof WP_Agent_Pending_Action_Resolver ? $resolver : null;
}

/**
 * List pending actions through the discovered store.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_list_pending_actions( array $input ) {
	$store = agents_get_pending_action_store( $input );
	if ( null === $store ) {
		return agents_pending_action_no_store_error();
	}

	if ( $store instanceof WP_Agent_Table_Pending_Action_Store ) {
		return array( 'actions' => agents_pending_action_visible_list( $store, agents_pending_action_filters( $input ) ) );
	}

	$actions = array();
	foreach ( $store->list( agents_pending_action_filters( $input ) ) as $action ) {
		$actions[] = $action->to_array();
	}

	return array( 'actions' => $actions );
}

/**
 * Summarize pending actions through the discovered store.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_summary_pending_actions( array $input ) {
	$store = agents_get_pending_action_store( $input );
	if ( null === $store ) {
		return agents_pending_action_no_store_error();
	}

	$filters = agents_pending_action_filters( $input );
	if ( $store instanceof WP_Agent_Table_Pending_Action_Store ) {
		$viewer = agents_pending_action_viewer();
		if ( ! $viewer['manages'] && ! agents_pending_action_can_read_session( agents_pending_action_string_input( $filters, 'session_id' ), $viewer['person'] ) ) {
			$filters['user_id'] = $viewer['person'];
		}
	}

	return $store->summary( $filters );
}

/**
 * Get one pending action through the discovered store.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_get_pending_action( array $input ) {
	$action_id = agents_pending_action_string_input( $input, 'action_id' );
	if ( '' === $action_id ) {
		return new \WP_Error( 'agents_pending_action_missing_action_id', 'action_id is required.' );
	}

	$store = agents_get_pending_action_store( $input );
	if ( null === $store ) {
		return agents_pending_action_no_store_error();
	}

	$include_resolved = (bool) ( $input['include_resolved'] ?? false );
	if ( $store instanceof WP_Agent_Table_Pending_Action_Store ) {
		$record  = $store->find( $action_id );
		$viewer  = agents_pending_action_viewer();
		$visible = null !== $record
			&& ( $include_resolved || ! WP_Agent_Pending_Action_Status::is_terminal( $record['action']->get_status() ) )
			&& ( WP_Agent_Default_Pending_Action_Resolver::can_view( $record, $viewer['person'], $viewer['manages'] )
				|| agents_pending_action_can_read_session( (string) $record['action']->get_session_id(), $viewer['person'] ) );
		return array( 'action' => $visible ? agents_pending_action_public_array( $record ) : null );
	}

	$action = $store->get( $action_id, $include_resolved );

	return array( 'action' => null === $action ? null : $action->to_array() );
}

/**
 * Resolve one pending action through the discovered resolver.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_resolve_pending_action( array $input ) {
	$action_id = agents_pending_action_string_input( $input, 'action_id' );
	if ( '' === $action_id ) {
		return new \WP_Error( 'agents_pending_action_missing_action_id', 'action_id is required.' );
	}

	try {
		$decision = WP_Agent_Approval_Decision::from_string( agents_pending_action_string_input( $input, 'decision' ) );
	} catch ( \InvalidArgumentException $error ) {
		return new \WP_Error( 'agents_pending_action_invalid_decision', $error->getMessage() );
	}

	$principal = agents_pending_action_execution_principal();
	if ( null === $principal ) {
		return new \WP_Error( 'agents_pending_action_missing_principal', 'An authenticated execution principal is required to resolve a pending action.' );
	}

	$self_staged = agents_pending_action_model_self_resolution_error( $action_id, $input );
	if ( null !== $self_staged ) {
		return $self_staged;
	}

	$actor = WP_Agent_Resolution_Actor::from_principal( $principal );

	// Keep the actor separate from caller data, and drop reserved top-level keys.
	$reserved = $actor->to_array() + array_fill_keys( array( 'actor', 'resolution_actor', 'resolver', 'provenance', 'principal', 'owner_type', 'owner_key' ), true );
	$payload  = array_diff_key( agents_pending_action_array_input( $input, 'payload' ), $reserved );
	$context  = array_diff_key( agents_pending_action_array_input( $input, 'context' ), $reserved );
	$resolver = agents_get_pending_action_resolver(
		array(
			'action_id' => $action_id,
			'decision'  => $decision->value(),
			'payload'   => $payload,
			'context'   => $context,
		)
	);
	if ( null === $resolver ) {
		return new \WP_Error(
			'agents_pending_action_no_resolver',
			'No pending action resolver is registered. Add a WP_Agent_Pending_Action_Resolver to the wp_agent_pending_action_resolver filter.'
		);
	}

	$resolve = static fn() => $resolver->resolve_pending_action( $action_id, $decision, $actor, $payload, $context );
	// The built-in resolver checks and uses the person's capabilities, so keep the principal's limits.
	$result = $resolver instanceof WP_Agent_Default_Pending_Action_Resolver
		? \WP_Agent_Capability_Scope::run( $principal->capability_ceiling, $resolve )
		: $resolve();

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return array(
		'action_id' => $action_id,
		'decision'  => $decision->value(),
		'result'    => $result,
	);
}

/**
 * Resolve authentication from server-side state only, never ability input.
 */
function agents_pending_action_execution_principal(): ?WP_Agent_Execution_Principal {
	$request_context = 'web';
	if ( wp_is_serving_rest_request() ) {
		$request_context = WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST;
	} elseif ( defined( 'WP_CLI' ) && WP_CLI ) {
		$request_context = WP_Agent_Execution_Principal::REQUEST_CONTEXT_CLI;
	} elseif ( wp_doing_cron() ) {
		$request_context = WP_Agent_Execution_Principal::REQUEST_CONTEXT_CRON;
	}

	$principal = WP_Agent_Execution_Principal::resolve( array( 'request_context' => $request_context ) );
	if ( null !== $principal ) {
		return $principal;
	}

	$user_id = get_current_user_id();
	if ( $user_id <= 0 ) {
		return null;
	}

	if ( null !== rest_get_authenticated_app_password() ) {
		$auth_source = WP_Agent_Execution_Principal::AUTH_SOURCE_APPLICATION_PASSWORD;
	} elseif ( true === ( $GLOBALS['wp_rest_auth_cookie'] ?? null ) ) {
		// Core records successful cookie validation here. User ID alone is not proof of a session.
		$auth_source = WP_Agent_Execution_Principal::AUTH_SOURCE_USER;
	} else {
		return null;
	}

	return new WP_Agent_Execution_Principal( $user_id, WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID, $auth_source, $request_context );
}

/**
 * Who is reading the built-in store, from server-side state only.
 *
 * @return array{person:int,manages:bool} Person is 0 for agents, tokens, automation and visitors.
 */
function agents_pending_action_viewer(): array {
	$principal = agents_pending_action_execution_principal();
	$person    = null === $principal
		? get_current_user_id()
		: WP_Agent_Default_Pending_Action_Resolver::person_id( WP_Agent_Resolution_Actor::from_principal( $principal ) );

	return array(
		'person'  => $person,
		'manages' => $person > 0 && \WP_Agent_Capability_Scope::run( $principal?->capability_ceiling, static fn() => current_user_can( 'manage_options' ) ),
	);
}

/**
 * List the actions in the built-in store that the caller may decide or raised.
 *
 * Filtered to a conversation the caller may read, it lists all of that conversation's actions.
 *
 * @param WP_Agent_Table_Pending_Action_Store $store   Built-in store.
 * @param array<string,mixed>                 $filters Store filters.
 * @return list<array<string,mixed>>
 */
function agents_pending_action_visible_list( WP_Agent_Table_Pending_Action_Store $store, array $filters ): array {
	$viewer = agents_pending_action_viewer();
	$shared = agents_pending_action_can_read_session( agents_pending_action_string_input( $filters, 'session_id' ), $viewer['person'] );
	if ( $shared || ! $viewer['manages'] ) {
		if ( ! $shared ) {
			$filters['user_id'] = $viewer['person'];
		}
		return $viewer['person'] > 0 ? array_map( __NAMESPACE__ . '\\agents_pending_action_public_array', $store->find_all( $filters ) ) : array();
	}

	// A handler can hide actions from someone who manages the site, so page over what is left.
	$limit   = is_numeric( $filters['limit'] ?? null ) ? max( 1, min( WP_Agent_Table_Pending_Action_Store::MAX_LIST_LIMIT, (int) $filters['limit'] ) ) : 50;
	$skip    = is_numeric( $filters['offset'] ?? null ) ? max( 0, (int) $filters['offset'] ) : 0;
	$actions = array();
	$page    = array(
		'limit'  => WP_Agent_Table_Pending_Action_Store::MAX_LIST_LIMIT,
		'offset' => 0,
	);
	do {
		$records = $store->find_all( $page + $filters );
		$found   = count( $records );
		foreach ( $records as $record ) {
			if ( ! WP_Agent_Default_Pending_Action_Resolver::can_view( $record, $viewer['person'], true ) || $skip-- > 0 ) {
				continue;
			}
			$actions[] = agents_pending_action_public_array( $record );
			if ( count( $actions ) === $limit ) {
				return $actions;
			}
		}
		$page['offset'] += $page['limit'];
	} while ( $found === $page['limit'] );

	return $actions;
}

/**
 * Whether a signed-in person may read the conversation an action was raised in.
 *
 * @param string $session_id Conversation session ID.
 * @param int    $person     Person asking, or 0.
 */
function agents_pending_action_can_read_session( string $session_id, int $person ): bool {
	if ( '' === $session_id || $person <= 0 ) {
		return false;
	}
	$context = agents_conversation_sessions_context( array( 'principal' => agents_pending_action_execution_principal() ) );
	return ! is_wp_error( $context ) && ! is_wp_error( agents_conversation_sessions_owned_session( $session_id, $context ) );
}

/**
 * Export an action from the built-in store without its private audit data.
 *
 * `allowed_decisions` lists what the caller may decide now. `automatic` is true when the person's
 * approval mode decided, rather than the person.
 *
 * @param array{action:WP_Agent_Pending_Action,user_id:int,ability_name:string} $record Stored action.
 * @return array<string,mixed>
 */
function agents_pending_action_public_array( array $record ): array {
	$principal = agents_pending_action_execution_principal();
	$allowed   = null === $principal ? array() : \WP_Agent_Capability_Scope::run(
		$principal->capability_ceiling,
		static fn() => WP_Agent_Default_Pending_Action_Resolver::allowed_decisions( $record, WP_Agent_Resolution_Actor::from_principal( $principal ) )
	);
	$actor     = $record['action']->get_resolution_metadata()['actor'] ?? null;
	return array_replace(
		$record['action']->to_array(),
		array(
			'resolution_metadata' => array(),
			'allowed_decisions'   => $allowed,
			'automatic'           => is_array( $actor ) && true === ( $actor['automatic'] ?? null ),
		)
	);
}

/**
 * Permission gate for pending action abilities.
 *
 * People who can manage the site pass. With the built-in store, so does every
 * signed-in person, because each action is then checked against them.
 *
 * @param array<string,mixed> $input     Ability input.
 * @param bool                $resolving Whether the call decides an action.
 * @return bool
 */
function agents_pending_action_permission( array $input, bool $resolving = false ): bool {
	$allowed = current_user_can( 'manage_options' );
	if ( ! $allowed ) {
		$allowed = ( $resolving
				? agents_get_pending_action_resolver( $input ) instanceof WP_Agent_Default_Pending_Action_Resolver
				: agents_get_pending_action_store( $input ) instanceof WP_Agent_Table_Pending_Action_Store )
			&& agents_pending_action_viewer()['person'] > 0;
	}

	return (bool) apply_filters( 'agents_pending_action_permission', $allowed, $input );
}

/**
 * Permission gate for resolving a pending action.
 *
 * Resolution is a human decision. When the ability runs inside a model-driven
 * dispatch (the ability tool executor or agents/ability-call) it is refused
 * unless the host explicitly opts the driving agent in.
 *
 * @param array<string,mixed> $input Ability input.
 * @return bool
 */
function agents_resolve_pending_action_permission( array $input ): bool {
	if ( ! agents_pending_action_permission( $input, true ) ) {
		return false;
	}

	$caller = agents_pending_action_model_caller();
	if ( null === $caller ) {
		return true;
	}

	/**
	 * Filter whether a model-driven execution may resolve pending actions.
	 *
	 * Defaults to false: approvals staged for human review are not resolvable
	 * by agent tool calls unless the host opts the agent in.
	 *
	 * @param bool                              $allowed Whether to allow resolution. Default false.
	 * @param string                            $agent   Agent driving the tool call ('' when unknown).
	 * @param array<string,mixed>               $input   Ability input.
	 * @param array{source:string,agent:string} $caller  Model-driven dispatch frame.
	 */
	return (bool) apply_filters( 'agents_pending_action_model_resolution_allowed', false, $caller['agent'], $input, $caller );
}

/**
 * Return the active model-driven dispatch frame, if any.
 *
 * @return array{source:string,agent:string}|null
 */
function agents_pending_action_model_caller(): ?array {
	if ( ! class_exists( WP_Agent_Ability_Dispatcher::class ) ) {
		return null;
	}

	return WP_Agent_Ability_Dispatcher::current_model_call();
}

/**
 * Refuse a model-driven resolution of an action staged by the same agent.
 *
 * @param string              $action_id Pending action ID.
 * @param array<string,mixed> $input     Ability input.
 * @return \WP_Error|null Error when the resolution must be refused.
 */
function agents_pending_action_model_self_resolution_error( string $action_id, array $input ): ?\WP_Error {
	$caller = agents_pending_action_model_caller();
	if ( null === $caller ) {
		return null;
	}

	$store  = agents_get_pending_action_store( $input );
	$action = null === $store ? null : $store->get( $action_id, true );
	if ( '' !== $caller['agent'] && null !== $action && $action->get_agent() !== $caller['agent'] ) {
		return null;
	}

	return new \WP_Error( 'agents_pending_action_self_resolution_forbidden', 'A pending action cannot be resolved by the agent that staged it.' );
}

/**
 * Extract store filters from ability input.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>
 */
function agents_pending_action_filters( array $input ): array {
	return agents_pending_action_array_input( $input, 'filters' );
}

/**
 * Read a trimmed scalar string from ability input.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_pending_action_string_input( array $input, string $key ): string {
	$value = $input[ $key ] ?? '';

	return is_scalar( $value ) ? trim( (string) $value ) : '';
}

/**
 * Read a string-keyed array from ability input.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>
 */
function agents_pending_action_array_input( array $input, string $key ): array {
	$value = $input[ $key ] ?? array();
	if ( ! is_array( $value ) ) {
		return array();
	}

	$result = array();
	foreach ( $value as $item_key => $item ) {
		if ( is_string( $item_key ) ) {
			$result[ $item_key ] = $item;
		}
	}

	return $result;
}

/**
 * Standard no-store error.
 *
 * @return \WP_Error
 */
function agents_pending_action_no_store_error(): \WP_Error {
	return new \WP_Error(
		'agents_pending_action_no_store',
		'No pending action store is registered. Add a WP_Agent_Pending_Action_Store to the wp_agent_pending_action_store filter.'
	);
}

/** @return array<string,mixed> * @return array<string, mixed>
 */
function agents_pending_action_filters_input_schema(): array {
	return array(
		'type'       => 'object',
		'properties' => array(
			'filters' => array(
				'type'        => 'object',
				'description' => 'Store filters. The built-in store supports status, kind, workspace_type, workspace_id, agent, creator, session_id, resolver, created_after, created_before, limit (at most 200) and offset.',
				'default'     => array(),
			),
		),
	);
}

/** @return array<string,mixed> * @return array<string, mixed>
 */
function agents_get_pending_action_input_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'action_id' ),
		'properties' => array(
			'action_id'        => array( 'type' => 'string' ),
			'include_resolved' => array(
				'type'        => 'boolean',
				'description' => 'Whether terminal audit records may be returned.',
				'default'     => false,
			),
		),
	);
}

/** @return array<string,mixed> * @return array<string, mixed>
 */
function agents_resolve_pending_action_input_schema(): array {
	return array(
		'type'                 => 'object',
		'required'             => array( 'action_id', 'decision' ),
		'additionalProperties' => false,
		'properties'           => array(
			'action_id' => array( 'type' => 'string' ),
			'decision'  => array(
				'type' => 'string',
				'enum' => array( WP_Agent_Approval_Decision::ACCEPTED, WP_Agent_Approval_Decision::REJECTED ),
			),
			'payload'   => array(
				'type'        => 'object',
				'description' => 'Untrusted decision payload; not resolution provenance.',
				'default'     => array(),
			),
			'context'   => array(
				'type'        => 'object',
				'description' => 'Untrusted caller context; not resolution provenance.',
				'default'     => array(),
			),
		),
	);
}

/** @return array<string,mixed> * @return array<string, mixed>
 */
function agents_list_pending_actions_output_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'actions' ),
		'properties' => array(
			'actions' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
		),
	);
}

/** @return array<string,mixed> * @return array<string, mixed>
 */
function agents_get_pending_action_output_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'action' ),
		'properties' => array(
			'action' => array( 'type' => array( 'object', 'null' ) ),
		),
	);
}

/** @return array<string,mixed> * @return array<string, mixed>
 */
function agents_resolve_pending_action_output_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'action_id', 'decision', 'result' ),
		'properties' => array(
			'action_id' => array( 'type' => 'string' ),
			'decision'  => array( 'type' => 'string' ),
			'result'    => array( 'type' => array( 'object', 'array', 'string', 'number', 'integer', 'boolean', 'null' ) ),
		),
	);
}
