<?php
/**
 * Canonical chat ability registration.
 *
 * Registers `agents/chat` as the stable, runtime-agnostic entry point for any
 * caller (connector, bridge, REST surface, block) that wants to send one user
 * message to a registered agent and receive an assistant reply. The ability
 * itself is a dispatcher: it validates the canonical input/output shape from
 * https://github.com/Automattic/agents-api/issues/100 and routes execution
 * to whichever runtime registered itself via the `wp_agent_chat_handler` filter.
 * Agents API ships a provider-agnostic default runtime as a low-priority
 * fallback (see class-wp-agent-default-chat-handler.php), so a vanilla install
 * runs an agent loop natively. Consumers register their own runtime in their
 * bootstrap at the default priority to take over.
 *
 * Consumers register a runtime by hooking the filter:
 *
 *     add_filter(
 *         'wp_agent_chat_handler',
 *         function ( $handler, array $input ) {
 *             if ( null !== $handler ) {
 *                 return $handler; // earlier hook already won
 *             }
 *             return [ My_Plugin\Chat_Adapter::class, 'execute' ];
 *         },
 *         10,
 *         2
 *     );
 *
 * The handler receives the canonical input map and must return either an
 * array matching the canonical output shape or a `WP_Error`.
 *
 * Observability hooks fired by the dispatcher:
 *   `agents_chat_dispatch_failed` — fires once per failed dispatch with
 *     `( string $reason, array $input )`. Reasons: `no_handler`,
 *     `invalid_result`, or any `WP_Error::get_error_code()` from a handler.
 *
 * @package AgentsAPI
 * @since   0.103.0
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Run_Outcome;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Owner_Access;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Transcript_Visibility;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/functions-agents-chat-routing.php';

/**
 * The slug under which this ability is registered. Stable. Consumers and
	 * connectors should target this string rather than a runtime-specific slug.
 *
 * @since 0.103.0
 */
const AGENTS_CHAT_ABILITY = 'agents/chat';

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
		if ( wp_has_ability( AGENTS_CHAT_ABILITY ) ) {
			return;
		}

		wp_register_ability(
			AGENTS_CHAT_ABILITY,
			array(
				'label'               => 'Agents Chat',
				'description'         => 'Post a message to a conversation or chat with a registered agent. Returns the session, any replies, and the responder runs for routed messages.',
				'category'            => 'agents-api',
				'input_schema'        => agents_chat_input_schema(),
				'output_schema'       => agents_chat_output_schema(),
				'execute_callback'    => __NAMESPACE__ . '\\agents_chat_dispatch',
				'permission_callback' => __NAMESPACE__ . '\\agents_chat_permission',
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
);

// The core Abilities REST controller wraps successful ability output in a 200 response.
add_filter(
	'rest_post_dispatch',
	static function ( mixed $response, \WP_REST_Server $server, \WP_REST_Request $request ): mixed {
		if ( '/wp-abilities/v1/abilities/agents/chat/run' === $request->get_route() && $response instanceof \WP_REST_Response ) {
			$data = $response->get_data();
			if ( is_array( $data ) && true === ( $data['queued'] ?? false ) ) {
				$response->set_status( 202 );
			}
		}
		return $response;
	},
	10,
	3
);

/**
 * Dispatch a chat request to the registered runtime.
 *
 * @since  0.103.0
 *
 * @param  array<mixed> $input Canonical chat-ability input.
 * @return array<string,mixed>|\WP_Error Canonical output, or WP_Error if no runtime is registered.
 */
function agents_chat_dispatch( array $input ) {
	if ( ! agents_chat_turn_has_content( $input ) ) {
		do_action( 'agents_chat_dispatch_failed', 'agents_chat_empty_message', $input );
		return new \WP_Error( 'agents_chat_empty_message', 'Supply non-empty text, attachments, or paired tool call/results.', array( 'status' => 400 ) );
	}
	unset( $input['_agents_routed_turn'], $input['_agents_reply_to_agent'], $input['_agents_called_by'], $input['_agents_called_by_run'], $input['_agents_hops'], $input['_agents_next_agents'], $input['_agents_run_owner'], $input['_agents_called_by_session'], $input['_agents_send_as_person'], $input['_agents_send_untrusted_principal'], $input['_agents_original_agent'], $input['judge'], $input['judge_criteria'] );
	unset( $input['_agents_send_origin'], $input['_agents_send_chain'], $input['_agents_send_callback'], $input['_agents_send_callback_for'], $input['_agents_send_notice'] );
	$serialized_principal = is_array( $input['principal'] ?? null );
	$principal            = agents_chat_principal_from_input( $input );
	if ( is_wp_error( $principal ) ) {
		do_action( 'agents_chat_dispatch_failed', $principal->get_error_code(), $input );
		return $principal;
	}

	// The permission callback has already authorized this principal, so hand
	// the normalized object to run control; it ignores serialized principals.
	$run_context_input = $input;
	if ( $principal instanceof WP_Agent_Execution_Principal ) {
		$run_context_input['principal'] = $principal;
		$input['principal']             = $principal->to_array();
	}

	$trusted     = ! $serialized_principal || (bool) apply_filters( 'agents_chat_runtime_principal_permission', false, $principal, $input );
	$run_context = WP_Agent_Chat_Run_Control::context_from_input( $run_context_input, $trusted );
	if ( is_wp_error( $run_context ) ) {
		do_action( 'agents_chat_dispatch_failed', $run_context->get_error_code(), $input );
		return $run_context;
	}

	$routing = agents_chat_routing_context( $input, $run_context );
	if ( is_wp_error( $routing ) ) {
		return $routing;
	}
	if ( null === $routing ) {
		if ( null === agents_chat_optional_string( $input['agent'] ?? null ) ) {
			do_action( 'agents_chat_dispatch_failed', 'agents_chat_agent_required', $input );
			return new \WP_Error( 'agents_chat_agent_required', 'Name the agent to chat with. Only channel threads can leave it out.', array( 'status' => 400 ) );
		}
		if ( ! $trusted ) {
			// A serialized principal alone cannot delegate posting as another person.
			$input['_agents_send_untrusted_principal'] = true;
		}
		return agents_chat_dispatch_turn( $input, $run_context );
	}
	if ( ! $trusted ) {
		return new \WP_Error( 'agents_chat_untrusted_routing_principal', 'A host must attest a serialized chat principal before it can route a conversation.' );
	}
	return agents_chat_route_message( $input, $run_context, $routing );
}

/**
 * Check for turn content. Transports and runtimes validate their own part shapes.
 *
 * @param array<mixed> $input Canonical chat input.
 */
function agents_chat_turn_has_content( array $input ): bool {
	return ( is_string( $input['message'] ?? null ) && '' !== trim( $input['message'] ) )
		|| ( is_array( $input['attachments'] ?? null ) && array() !== $input['attachments'] )
		|| ( is_array( $input['input_messages'] ?? null ) && array() !== $input['input_messages'] );
}

/**
 * Select and execute one runtime, without routing the input again.
 *
 * @param array<mixed> $input Canonical runtime input.
 * @param array{workspace:?\AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?\AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store} $run_context Trusted run context.
 * @param callable|null $prepare Optional ingress write inside the run claim.
 * @param array{entry?:array<string,mixed>,append:callable(callable(\Closure():void):void):bool,target?:callable(callable(\Closure():void):void):(string|\WP_Error)}|null $pending Routed ingress.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_dispatch_turn( array $input, array $run_context, ?callable $prepare = null, ?array $pending = null ) {
	// Assign the run_id before handler selection so handlers registered on
	// wp_agent_chat_handler observe the same run_id the runtime receives.
	// agents_chat_run_claimed reuses this value rather than regenerating it.
	if ( null === agents_chat_optional_string( $input['run_id'] ?? null ) ) {
		$input['run_id'] = WP_Agent_Chat_Run_Control::generate_run_id();
	}

	/**
	 * Filter the chat runtime handler.
	 *
	 * Consumers register a callable that accepts the canonical input array
	 * and returns either the canonical output or WP_Error. The first hook
	 * to return a callable wins; later hooks should respect that decision
	 * unless they intentionally take over (e.g. an agent-specific override).
	 *
	 * @param callable|null $handler Currently registered handler. Null when
	 *                               no runtime has registered.
	 * @param array<mixed>         $input   The canonical input being dispatched. Use
	 *                               $input['agent'] to route per agent slug.
	 */
	$redirect = isset( $pending['target'] );
	$handler  = $redirect ? null : apply_filters( 'wp_agent_chat_handler', null, $input );

	if ( ! $redirect && ! is_callable( $handler ) ) {
		/**
		 * Fires when agents/chat dispatched but no handler was registered.
		 * Use for sysadmin-side observability — alerting, Site Health, logs.
		 *
		 * @since 0.103.0
		 *
		 * @param string $reason Dispatch failure reason. Always `'no_handler'`.
		 * @param array<mixed>  $input  The canonical input that was rejected.
		 */
		do_action( 'agents_chat_dispatch_failed', 'no_handler', $input );

		return new \WP_Error(
			'agents_chat_no_handler',
			'No agents/chat handler is registered. Install a consumer plugin that registers a runtime, or add a callable to the wp_agent_chat_handler filter.'
		);
	}

	return agents_chat_run_claimed(
		$input,
		static function ( array $claimed_input ) use ( $handler, $redirect, $prepare, $run_context ) {
			$handler = $redirect ? apply_filters( 'wp_agent_chat_handler', null, $claimed_input ) : $handler;
			if ( ! is_callable( $handler ) ) {
				return new \WP_Error( 'agents_chat_no_handler', 'No agents/chat handler is registered. Install a consumer plugin that registers a runtime, or add a callable to the wp_agent_chat_handler filter.' );
			}
			$error = null === $prepare ? null : $prepare( $claimed_input );
			if ( is_wp_error( $error ) ) {
				return $error;
			}
			$result = call_user_func( $handler, $claimed_input );
			return ! empty( $claimed_input['_agents_routed_turn'] ) && is_array( $result ) ? agents_chat_record_reply( $claimed_input, $run_context, agents_chat_string_keyed_array( $result ) ) : $result;
		},
		$run_context,
		$pending
	);
}

/**
 * Execute a runtime callable inside the canonical exact-once run boundary.
 *
 * Reserves the run before the runtime executes — `start_run()` for a turn that
 * continues a session, `claim_pending_run()` for a session-less turn — so a
 * replayed `run_id` fails closed with `agents_chat_run_already_started` instead
 * of repeating the runtime's tool/provider side effects. The runtime call is
 * bracketed by the active-claim window and the resulting run is finalized with
 * the outcome status.
 *
 * This is the single exact-once boundary shared by the synchronous agents/chat
 * dispatcher and the JSON-RPC streaming envelope, so both wire surfaces enforce
 * one replay guard rather than duplicating (or omitting) it. If the target is
 * already known, the runtime is selected before the run is reserved.
 *
 * @since 0.103.0
 *
 * @param array<mixed>                 $input Canonical chat input. The `run_id` and the internal
 *                                            claim token are injected before `$run` executes.
 * @param callable(array<mixed>):mixed $run   Runtime callable. Receives the claimed input and
 *                                            returns canonical output array or WP_Error.
	 * @param array{workspace:?\AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?\AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store}|null $run_context
 *                                            Pre-resolved context when the caller must validate before handler selection.
 * @param array{entry?:array<string,mixed>,append:callable(callable(\Closure():void):void):bool,target?:callable(callable(\Closure():void):void):(string|\WP_Error)}|null $pending_ingress Routed ingress.
 * @return array<string,mixed>|\WP_Error Canonical output, or WP_Error when the run cannot be claimed
 *                                       (e.g. a replayed run_id) or the runtime fails.
 */
function agents_chat_run_claimed( array $input, callable $run, ?array $run_context = null, ?array $pending_ingress = null ) {
	if ( null === $run_context ) {
		$principal = agents_chat_principal_from_input( $input );
		if ( is_wp_error( $principal ) ) {
			do_action( 'agents_chat_dispatch_failed', $principal->get_error_code(), $input );
			return $principal;
		}

		$run_context_input = $input;
		if ( $principal instanceof WP_Agent_Execution_Principal ) {
			$run_context_input['principal'] = $principal;
		}
		$run_context = WP_Agent_Chat_Run_Control::context_from_input( $run_context_input );
	}
	if ( is_wp_error( $run_context ) ) {
		do_action( 'agents_chat_dispatch_failed', $run_context->get_error_code(), $input );
		return $run_context;
	}

	$run_id = agents_chat_optional_string( $input['run_id'] ?? null );
	if ( null === $run_id ) {
		$input['run_id'] = WP_Agent_Chat_Run_Control::generate_run_id();
		$run_id          = $input['run_id'];
	}
	$invalid_run_id = WP_Agent_Chat_Run_Control::run_id_error( $run_id );
	if ( $invalid_run_id instanceof \WP_Error ) {
		do_action( 'agents_chat_dispatch_failed', $invalid_run_id->get_error_code(), $input );
		return $invalid_run_id;
	}
	$input['_agents_run_owner']       = $run_context['owner'];
	$run_claim_token                  = WP_Agent_Chat_Run_Control::generate_run_id( 'claim_' );
	$input['_agents_run_claim_token'] = $run_claim_token;

	$session_id = agents_chat_optional_string( $input['session_id'] ?? null );
	$agent      = agents_chat_optional_string( $input['agent'] ?? null ) ?? '';
	$metadata   = array( 'agent' => $agent );
	if ( ! empty( $input['_agents_routed_turn'] ) ) {
		$metadata['routed_turn'] = true;
		$metadata['judge']       = true === ( $input['judge'] ?? false );
		$metadata['next_agents'] = is_array( $input['_agents_next_agents'] ?? null ) ? $input['_agents_next_agents'] : array();
		$metadata['hops']        = is_int( $input['_agents_hops'] ?? null ) ? $input['_agents_hops'] : 0;
		if ( ! empty( $input['_agents_called_by'] ) ) {
			$metadata['called_by']     = $input['_agents_called_by'];
			$metadata['called_by_run'] = agents_chat_optional_string( $input['_agents_called_by_run'] ?? null ) ?? '';
			$origin                    = agents_chat_optional_string( $input['_agents_called_by_session'] ?? null );
			if ( null !== $origin ) {
				// Cross-conversation linkage is private, not run metadata exposed in the target.
				$metadata['_send_origin'] = array(
					'session_id' => $origin,
					'agent'      => $metadata['called_by'],
					'run_id'     => $metadata['called_by_run'],
				);
				unset( $metadata['called_by'], $metadata['called_by_run'] );
			}
		}
		if ( ! empty( $input['_agents_reply_to_agent'] ) ) {
			$metadata['reply_to_user_id'] = 0;
		}
	}
	foreach ( array( 'origin', 'chain', 'callback', 'callback_for' ) as $key ) {
		if ( isset( $input[ '_agents_send_' . $key ] ) ) {
			$metadata[ '_send_' . $key ] = $input[ '_agents_send_' . $key ];
		}
	}
	$metadata['_send_chain'] ??= $run_id;
	if ( ! empty( $input['_a2a_turn'] ) ) {
		$metadata['a2a_turn']      = true;
		$metadata['a2a_addressee'] = agents_chat_optional_string( $input['_agents_original_agent'] ?? null ) ?? $agent;
	}
	if ( $run_context['principal'] instanceof WP_Agent_Execution_Principal ) {
		$metadata['principal'] = $run_context['principal']->to_safe_metadata();
		if ( ! empty( $input['_agents_send_untrusted_principal'] ) ) {
			$metadata['_untrusted_tool_requester'] = true;
		}
		if ( '' !== $agent && empty( $input['_agents_send_untrusted_principal'] ) && $run_context['principal']->acting_user_id > 0 ) {
			$metadata['_send_source'] = array( 'user_id' => $run_context['principal']->acting_user_id ) + agents_chat_routing_source( array_intersect_key( $input, array(
				'allow_only'  => true,
				'tool_policy' => true,
				'workspace'   => true,
			) ), $run_context['principal'] );
		}
	}
	$message_session_id = null;
	if ( null !== $session_id ) {
		try {
			$started = WP_Agent_Chat_Run_Control::start_run( $run_id, $session_id, $metadata + array( '_claim_token' => $run_claim_token ), $run_context['workspace'], $run_context['owner'], $run_context['conversation_store'], $pending_ingress );
		} catch ( \RuntimeException $error ) {
			return new \WP_Error( 'agents_chat_run_workspace_unsupported', $error->getMessage() );
		}
		if ( is_wp_error( $started ) ) {
			do_action( 'agents_chat_dispatch_failed', $started->get_error_code(), $input );
			return $started;
		}
		if ( isset( $pending_ingress['target'] ) ) {
			$message_session_id = $session_id;

			$session_id          = agents_chat_optional_string( $started['session_id'] ?? null ) ?? $session_id;
			$input['session_id'] = $session_id;
			// The thread already contains the ingress; inline files are available only on this input.
			unset( $input['message'], $input['input_messages'], $input['history'], $input['mentions'] );
		}
		if ( true === ( $started['queued'] ?? false ) ) {
			return $started + ( null === $message_session_id ? array() : array( 'message_session_id' => $message_session_id ) );
		}
	} else {
		$pending = WP_Agent_Chat_Run_Control::claim_pending_run( $run_id, $run_claim_token, $run_context['workspace'], $run_context['owner'], $metadata );
		if ( is_wp_error( $pending ) ) {
			do_action( 'agents_chat_dispatch_failed', $pending->get_error_code(), $input );
			return $pending;
		}
	}

	$fail = static function ( ?\WP_Error $error = null ) use ( $run_id, $run_context ): void {
		$failure = null === $error ? array() : array(
			'failure' => array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
			),
		);
		WP_Agent_Chat_Run_Control::finish_run( $run_id, WP_Agent_Chat_Run_Control::STATUS_FAILED, $run_context['workspace'], $failure );
	};
	WP_Agent_Chat_Run_Control::activate_run_claim( $run_id, $run_claim_token );
	try {
		$session = null;
		$owner   = $run_context['owner'];
		if ( null !== $session_id && WP_Agent_Channel_Owner_Access::OWNER_TYPE === ( $owner['type'] ?? null ) && null !== $run_context['conversation_store'] ) {
			$workspace = $run_context['workspace'] ?? WP_Agent_Workspace_Scope::from_parts( 'site', function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : 'default' );
			$session   = WP_Agent_Conversation_Sessions::get_owned_session( $run_context['conversation_store'], $session_id, $workspace, $owner );
		}

		if ( is_array( $session['messages'] ?? null ) ) {
			$claim               = WP_Agent_Chat_Run_Control::transcript_read_claim( $session_id ?? '', $run_id, $run_claim_token, $run_context['workspace'] );
			$session['messages'] = WP_Agent_Transcript_Visibility::project( $session['messages'], requester: null === $claim ? 0 : WP_Agent_Transcript_Visibility::requester( $claim, $session ), claimed_run: $claim['run_id'] ?? null );
		}

		// This is prompt context for both native and external runtimes, not a
		// transcript message or a field callers may set. Always overwrite it.
		$input['context_sections'] = agents_chat_compose_context( $input, $session, false, $run_context );
		$result                    = call_user_func( $run, $input );
	} catch ( \Throwable $error ) {
		$fail();
		throw $error;
	} finally {
		WP_Agent_Chat_Run_Control::deactivate_run_claim( $run_id, $run_claim_token );
	}

	if ( is_wp_error( $result ) ) {
		$fail( $result );

		/** This action is documented on agents_chat_dispatch. */
		do_action( 'agents_chat_dispatch_failed', $result->get_error_code(), $input );

		return $result;
	}

	if ( ! is_array( $result ) ) {
		$fail();

		/** This action is documented on agents_chat_dispatch. */
		do_action( 'agents_chat_dispatch_failed', 'invalid_result', $input );

		return new \WP_Error(
			'agents_chat_invalid_result',
			'agents/chat handler returned an unexpected result type. Handlers must return an array matching the canonical output shape or a WP_Error.'
		);
	}

	$result           = agents_chat_string_keyed_array( $result );
	$result['run_id'] = $run_id;
	if ( null !== $message_session_id ) {
		$result['message_session_id'] = $message_session_id;
		$result['session_id']         = $session_id;
	}

	$resolved_session_id = agents_chat_optional_string( $result['session_id'] ?? null ) ?? $session_id;
	if ( ! empty( $input['_a2a_turn'] ) && null !== $session_id ) {
		$result['session_id'] = $session_id;
	}
	if ( null !== $resolved_session_id ) {
		if ( null === $session_id ) {
			$started = WP_Agent_Chat_Run_Control::start_run( $run_id, $resolved_session_id, $metadata + array( '_claim_token' => $run_claim_token ), $run_context['workspace'], $run_context['owner'], $run_context['conversation_store'] );
			if ( is_wp_error( $started ) ) {
				WP_Agent_Chat_Run_Control::finish_run( $run_id, WP_Agent_Chat_Run_Control::STATUS_FAILED, $run_context['workspace'] );
				do_action( 'agents_chat_dispatch_failed', $started->get_error_code(), $input );
				return $started;
			}
		}
	}

	$status = ! empty( $input['_agents_routed_turn'] ) ? agents_chat_routed_status( $result ) : WP_Agent_Run_Outcome::run_control_status( $result );
	if ( in_array( $status, array( WP_Agent_Chat_Run_Control::STATUS_RUNNING, WP_Agent_Chat_Run_Control::STATUS_QUEUED ), true ) && ( ! empty( $input['_agents_routed_turn'] ) || empty( $input['_a2a_turn'] ) || WP_Agent_Run_Outcome::STATUS_PENDING === WP_Agent_Run_Outcome::normalize( $result['run_outcome'] ?? null, $result )['status'] ) ) {
		// Accepted, pending: the handler handed the turn to an external runtime
		// that still holds the run claim. Leave the stored run open so the
		// runtime can append transcript/events and finalize status through the
		// claim-bound write abilities instead of terminalizing here.
		return $result;
	}

	$finish_metadata = array();
	if ( ! empty( $input['_a2a_turn'] ) ) {
		$finish_metadata['a2a_output_reply'] = is_string( $result['reply'] ?? null ) ? $result['reply'] : '';
		if ( WP_Agent_Chat_Run_Control::STATUS_RUNNING === $status ) {
			$status = WP_Agent_Chat_Run_Control::STATUS_RUNTIME_TOOL_PENDING;
		}
	}
	$finished = WP_Agent_Chat_Run_Control::finish_run( $run_id, $status, $run_context['workspace'], $finish_metadata, $run_context['conversation_store'] );
	if ( is_wp_error( $finished ) ) {
		do_action( 'agents_chat_dispatch_failed', $finished->get_error_code(), $input );
		return $finished;
	}

	return $result;
}

/**
 * Compose model context for both canonical dispatch and direct native execution.
 *
 * @param array<mixed>             $input   Canonical chat turn input.
 * @param array<string,mixed>|null $session Authorized session row from the store, when needed.
 * @param bool                    $from_cli Whether wp agents chat-context composed this turn.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?\AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store}|null $run_context Trusted callback context.
 */
function agents_chat_compose_context( array $input, ?array $session, bool $from_cli = false, ?array $run_context = null ): string {
	$sections = \WP_Agent_Context_Section_Registry::compose(
		'chat',
		array(
			'mode'           => 'chat',
			'agent_slug'     => $input['agent'] ?? null,
			'session_id'     => $input['session_id'] ?? null,
			'client_context' => $input['client_context'] ?? array(),
			'session'        => $session,
			'from_cli'       => $from_cli,
		)
	)->content;
	$replies  = null === $run_context ? '' : agents_chat_send_reply_context( $input, $run_context );
	return '' === $replies ? $sections : trim( $sections . "\n\n" . $replies );
}

function agents_chat_optional_string( mixed $value ): ?string {
	if ( ! is_scalar( $value ) && ! $value instanceof \Stringable ) {
		return null;
	}

	$value = trim( (string) $value );
	return '' === $value ? null : $value;
}

/**
 * @param array<mixed> $data
 * @return array<string,mixed>
 */
function agents_chat_string_keyed_array( array $data ): array {
	$result = array();
	foreach ( $data as $key => $value ) {
		if ( is_string( $key ) ) {
			$result[ $key ] = $value;
		}
	}
	return $result;
}

/**
 * Permission gate for `agents/chat`.
 *
 * Administrators and principals with an operator grant for the requested agent
 * can chat. Consumers with their own auth model (HMAC-signed webhook, OAuth
 * bearer, etc.) can widen the gate per-request via the filters below.
 *
 * @since 0.103.0
 *
 * @param array<mixed> $input Canonical input.
 * @return bool
 */
function agents_chat_permission( array $input ): bool {
	// Reserved pseudo-agent ids (for example the current-user effective agent)
	// are never chat targets; reject them before any access is resolved so the
	// effective-agent match cannot authorize them.
	$requested_agent = agents_chat_optional_string( $input['agent'] ?? null ) ?? '';
	if ( agents_chat_is_reserved_agent_id( strtolower( trim( $requested_agent ) ) ) || agents_chat_is_reserved_agent_id( sanitize_title( $requested_agent ) ) ) {
		return false;
	}

	$allowed   = current_user_can( 'manage_options' );
	$principal = agents_chat_principal_from_input( $input );
	if ( is_wp_error( $principal ) ) {
		return false;
	}

	if ( $principal instanceof WP_Agent_Execution_Principal ) {
		/**
		 * Filter permission for host-attested runtime principals.
		 *
		 * Hosts can authorize disposable runtimes here after validating their own
		 * runtime binding/session claims. Agents API normalizes the principal but
		 * does not trust arbitrary runtime principal input by default.
		 *
		 * @param bool                         $allowed   Current permission decision.
		 * @param WP_Agent_Execution_Principal $principal Normalized principal.
		 * @param array<mixed>                 $input     Canonical chat input.
		 */
		$allowed = (bool) apply_filters( 'agents_chat_runtime_principal_permission', $allowed, $principal, $input );
	}

	$agent = sanitize_title( agents_chat_optional_string( $input['agent'] ?? null ) ?? '' );
	// No agent is asked for, so channel access decides. Each agent that would answer is still checked.
	if ( '' === $agent && null === $principal && agents_chat_can_post_in_channel( $input ) ) {
		return true;
	}
	if ( ! $allowed && null === $principal && '' !== $agent && class_exists( '\WP_Agent_Access' ) && class_exists( '\WP_Agent_Access_Grant' ) ) {
		$allowed = \WP_Agent_Access::can_current_principal_access_agent(
			$agent,
			\WP_Agent_Access_Grant::ROLE_OPERATOR,
			agents_chat_access_scope( $input )
		);
	}

	/**
	 * Filter the permission decision for the canonical chat ability.
	 *
	 * @param bool  $allowed Administrator, operator-grant, or runtime-principal decision.
	 * @param array<mixed> $input   The canonical input being authorized.
	 */
	return (bool) apply_filters(
		'agents_chat_permission',
		$allowed,
		$input
	);
}

/**
 * The tools an agent may run when it answers the current user, for a runtime that runs tools with
 * its own access to the site instead of the user's.
 *
 * Such a runtime would otherwise lend its access to anyone who can chat with the agent. An
 * administrator already has that access, so nothing is limited. Anyone else gets no tools, whatever
 * grant lets them chat, unless the site allows some.
 *
 * This doesn't decide who can chat: see {@see agents_chat_permission()}.
 *
 * @param array<mixed> $input Canonical input.
 * @return string[]|null Tool names, empty for none, or null for no limit.
 */
function agents_chat_tools( array $input ): ?array {
	$tools = current_user_can( 'manage_options' ) ? null : array();

	/**
	 * Filter the tools an agent may run when it answers the current user.
	 *
	 * @param string[]|null $tools Tool names, empty for none, or null for no limit.
	 * @param array<mixed>  $input Canonical input.
	 */
	$filtered = apply_filters( 'agents_chat_tools', $tools, $input );
	return null === $filtered ? null : array_values( array_filter( (array) $filtered, 'is_string' ) );
}

/**
 * Whether an agent id is a reserved pseudo-agent id (`__name__`).
 *
 * @param string $agent Sanitized agent id.
 */
function agents_chat_is_reserved_agent_id( string $agent ): bool {
	return strlen( $agent ) > 4 && str_starts_with( $agent, '__' ) && str_ends_with( $agent, '__' );
}

/**
 * Build the canonical access scope used by every agents/chat transport.
 *
 * @param array<mixed> $input Canonical chat input.
 * @return array<string,mixed>
 */
function agents_chat_access_scope( array $input ): array {
	$input = agents_chat_string_keyed_array( $input );
	$scope = \AgentsAPI\AI\Auth\agents_access_request_scope( $input );
	if ( is_array( $input['client_context'] ?? null ) ) {
		$client_context            = agents_chat_strip_runtime_tool_declaration_fields( agents_chat_string_keyed_array( $input['client_context'] ) );
		$scope['client_context']   = $client_context;
		$scope['request_metadata'] = array( 'client_context' => $client_context );
	}

	return $scope;
}

/**
 * Normalize optional execution principal input for agents/chat.
 *
 * @param array<mixed> $input Canonical chat input.
 * @return WP_Agent_Execution_Principal|\WP_Error|null
 */
function agents_chat_principal_from_input( array $input ) {
	if ( ! array_key_exists( 'principal', $input ) || null === $input['principal'] ) {
		return null;
	}

	if ( $input['principal'] instanceof WP_Agent_Execution_Principal ) {
		return $input['principal'];
	}

	if ( ! is_array( $input['principal'] ) ) {
		return new \WP_Error( 'agents_chat_invalid_principal', 'agents/chat principal must be an object when provided.' );
	}

	try {
		return WP_Agent_Execution_Principal::from_array( agents_chat_string_keyed_array( $input['principal'] ) );
	} catch ( \Throwable $error ) {
		return new \WP_Error(
			'agents_chat_invalid_principal',
			'Invalid agents/chat execution principal.',
			array( 'reason' => $error->getMessage() )
		);
	}
}

/**
 * Canonical input JSON schema (per agents-api#100).
 *
 * @since  0.103.0
 *
 * @return array<mixed>
 * @return array<string, mixed>
 */
function agents_chat_input_schema(): array {
	return array(
		'type'       => 'object',
		'properties' => array(
			'workspace'             => agents_chat_workspace_schema(),
			'workspace_id'          => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Optional host access-scope identifier. This narrows agent grant resolution and does not replace the canonical conversation workspace.',
			),
			'client_id'             => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Optional host client identifier used when resolving scoped agent grants.',
			),
			'agent'                 => array(
				'type'        => 'string',
				'description' => 'Slug or ID of the registered agent that should handle this turn. Optional in a channel thread, where the members and the mentions decide who answers.',
			),
			'message'               => array(
				'type'        => 'string',
				'description' => 'User-side text shorthand for the agent to respond to. May be empty or omitted when the turn has attachments or paired tool call/results.',
			),
			'mentions'              => agents_chat_mentions_schema(),
			'input_messages'        => array(
				'type'        => 'array',
				'description' => 'Canonical inbound message envelopes. Used for typed continuations such as paired client tool call/results when no new user text exists.',
				'default'     => array(),
				'items'       => array( 'type' => 'object' ),
			),
			'history'               => array(
				'type'        => 'array',
				'description' => 'Optional caller-supplied text backscroll, used when session_id names no saved session. A saved session takes precedence.',
				'default'     => array(),
				'items'       => array(
					'type'       => 'object',
					'required'   => array( 'role', 'content' ),
					'properties' => array(
						'role'    => array(
							'type' => 'string',
							'enum' => array( 'user', 'assistant' ),
						),
						'content' => array( 'type' => 'string' ),
					),
				),
			),
			'session_id'            => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Existing session ID to continue, or null to start a new session.',
			),
			'run_id'                => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Optional client-supplied idempotency/run key (letters, digits, "_", ".", ":" or "-"). If omitted, the dispatcher provides an opaque run ID to the runtime and response.',
				'maxLength'   => WP_Agent_Chat_Run_Control::MAX_RUN_ID_LENGTH,
				'pattern'     => WP_Agent_Chat_Run_Control::RUN_ID_PATTERN,
			),
			'token_streaming'       => array(
				'type'        => 'boolean',
				'description' => 'Whether a streaming transport should expose provider-token deltas when the selected provider dispatcher supports them.',
				'default'     => false,
			),
			'structured_output'     => array(
				'type'        => array( 'object', 'null' ),
				'description' => 'Optional JSON Schema structured-output request. Structured turns run without tools or token streaming.',
				'properties'  => array(
					'format' => array(
						'type' => 'string',
						'enum' => array( 'json_schema' ),
					),
					'name'   => array( 'type' => array( 'string', 'null' ) ),
					'schema' => array( 'type' => 'object' ),
					'strict' => array( 'type' => 'boolean' ),
				),
			),
			'_a2a_turn'             => array( 'type' => 'boolean' ),
			'principal'             => agents_chat_principal_schema(),
			'session_owner'         => agents_chat_session_owner_schema(),
			'attachments'           => array(
				'type'        => 'array',
				'description' => 'Connector-side attachments. The default handler reads supported local Media Library files and live inline files, and describes attachments it cannot read. Only HTTP(S) file references are kept in the transcript.',
				'default'     => array(),
				'items'       => array( 'type' => 'object' ),
			),
			'tool_policy'           => array(
				'type'        => array( 'object', 'null' ),
				'description' => 'Optional caller-owned tool policy for this turn. Narrows the tools agent and host policy already allow; it never adds tools.',
				'properties'  => array(
					'mode'  => array(
						'type' => 'string',
						'enum' => array( 'allow', 'deny' ),
					),
					'tools' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			),
			'allow_only'            => array(
				'type'        => 'array',
				'description' => 'Optional per-turn allow-list of tool names. Runtimes may intersect this with agent policy and available tool declarations.',
				'default'     => array(),
				'items'       => array( 'type' => 'string' ),
			),
			'completion_assertions' => array(
				'type'        => array( 'object', 'null' ),
				'description' => 'Optional runtime-defined completion assertions for this turn, such as required tool names before natural completion is accepted.',
				'properties'  => array(
					'required_tool_names' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			),
			'client_context'        => array(
				'type'        => 'object',
				'description' => 'Optional transport-level context describing where this turn originated. Agents API uses client_name or source as a surface hint and carries other product-owned metadata opaquely.',
				'properties'  => array(
					'source'                   => array(
						'type'        => 'string',
						'enum'        => array( 'connector', 'bridge', 'rest', 'block', 'peer-agent', 'jsonrpc' ),
						'description' => 'How the request reached this dispatcher.',
					),
					'client_name'              => array(
						'type'        => 'string',
						'description' => 'Specific client identifier within the source (e.g. "cli-relay" or "messaging-bot").',
					),
					'connector_id'             => array(
						'type'        => 'string',
						'description' => 'Stable connector instance id used for settings, attribution, and external conversation session mapping.',
					),
					'external_provider'        => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'External network identifier defined by the consuming product; null if not applicable.',
					),
					'external_conversation_id' => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Opaque external conversation id (e.g. a conversation id, channel id, or thread root). Null if the source has no per-conversation isolation.',
					),
					'external_message_id'      => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Stable transport-side message id, used for reply threading / dedup / audit.',
					),
					'sender_id'                => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Opaque external sender id. In group rooms this identifies the human sender inside the conversation.',
					),
					'room_kind'                => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array( 'dm', 'group', 'channel', null ),
						'description' => 'Conversation kind: direct message, multi-participant group, broadcast channel. Null when the source has no notion of room kind.',
					),
					'caller_agent'             => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Agent slug that initiated this turn when source is peer-agent. Null when the source is not another agent.',
					),
					'caller_session_id'        => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Originating agent session id when source is peer-agent. Null when unavailable or not applicable.',
					),
					'peer_agent_call'          => array(
						'type'        => 'boolean',
						'description' => 'Whether this turn is an explicit agent-to-agent delegation call.',
					),
				),
			),
		),
	);
}

/** @return array<string,mixed> */
function agents_chat_workspace_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'workspace_type', 'workspace_id' ),
		'properties' => array(
			'workspace_type' => array( 'type' => 'string' ),
			'workspace_id'   => array( 'type' => 'string' ),
		),
	);
}

/**
 * Remove transport-controlled runtime declaration fields from client context.
 *
 * Runtime declaration overlays are server-only and arrive through
 * `agents_api_runtime_tool_declarations`, never a public request envelope.
 *
 * @param array<string,mixed> $client_context Client context from a transport.
 * @return array<string,mixed> Client context without runtime declaration fields.
 */
function agents_chat_strip_runtime_tool_declaration_fields( array $client_context ): array {
	unset(
		$client_context['runtime_tools'],
		$client_context['runtime_tool_declarations'],
		$client_context['tool_declarations'],
		$client_context['runtime_tool_callback'],
		$client_context['runtime_tool_timeout']
	);

	return $client_context;
}

/**
 * Canonical execution principal schema for agents/chat.
 *
 * @return array<string, mixed>
 */
function agents_chat_principal_schema(): array {
	return array(
		'type'        => array( 'object', 'null' ),
		'description' => 'Optional execution principal resolved by a trusted host/runtime. Disposable runtimes should use auth_source=runtime and request_context=runtime with opaque owner isolation.',
		'properties'  => array(
			'acting_user_id'     => array( 'type' => 'integer' ),
			'effective_agent_id' => array( 'type' => 'string' ),
			'auth_source'        => array( 'type' => 'string' ),
			'request_context'    => array( 'type' => 'string' ),
			'token_id'           => array( 'type' => array( 'integer', 'null' ) ),
			'request_metadata'   => array( 'type' => 'object' ),
			'workspace_id'       => array( 'type' => array( 'string', 'null' ) ),
			'client_id'          => array( 'type' => array( 'string', 'null' ) ),
			'audience_id'        => array( 'type' => array( 'string', 'null' ) ),
			'audience_claims'    => array( 'type' => 'object' ),
			'owner_type'         => array( 'type' => array( 'string', 'null' ) ),
			'owner_key'          => array( 'type' => array( 'string', 'null' ) ),
			'actor_type'         => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Optional opaque current-turn actor type supplied by a trusted connector integration. It is distinct from conversation ownership and audience.',
			),
			'actor_key'          => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Optional opaque current-turn actor key. Must be supplied with actor_type; Agents API does not expose it in safe metadata.',
			),
			'binding'            => array( 'type' => array( 'object', 'null' ) ),
		),
	);
}

/**
 * Canonical conversation-session owner schema.
 *
 * Session owners isolate persisted transcripts. They are intentionally separate
 * from access principals: `audience:public` can authorize a request, but a
 * stored transcript needs an owner such as `user:<id>`, `browser:<opaque id>`,
 * or a connector-specific conversation key.
 *
 * @since 0.103.0
 *
 * @return array<mixed>
 * @return array<string, mixed>
 */
function agents_chat_session_owner_schema(): array {
	return array(
		'type'        => array( 'object', 'null' ),
		'description' => 'Opaque, isolating owner for persisted conversation sessions. Use for anonymous browser chats or chats through an external connector when no logged-in user owns the transcript. Do not use a shared public audience as a session owner.',
		'properties'  => array(
			'type'  => array(
				'type'        => 'string',
				'description' => 'Owner namespace such as user, browser, channel, token, or system.',
			),
			'key'   => array(
				'type'        => 'string',
				'description' => 'Opaque owner key within the namespace. Runtimes should hash before storage.',
			),
			'label' => array(
				'type'        => 'string',
				'description' => 'Optional human-readable owner label for diagnostics.',
			),
		),
	);
}

/**
 * Canonical output JSON schema (per agents-api#100).
 *
 * @since  0.103.0
 *
 * @return array<mixed>
 * @return array<string, mixed>
 */
function agents_chat_output_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'session_id' ),
		'anyOf'      => array(
			array(
				'type'     => 'object',
				'required' => array( 'reply' ),
			),
			array(
				'type'       => 'object',
				'required'   => array( 'queued', 'message_appended', 'responders' ),
				'properties' => array(
					'queued' => array(
						'enum' => array( true ),
						'type' => 'boolean',
					),
				),
			),
		),
		'properties' => array(
			'session_id'           => array(
				'type'        => 'string',
				'description' => 'Session that received the turn or, if nobody answered, the posted message.',
			),
			'message_session_id'   => array(
				'type'        => 'string',
				'description' => 'Main conversation where the message was posted when the turn ran in its thread.',
			),
			'responders'           => array(
				'type'        => 'array',
				'description' => 'Ordered responder run results for a routed conversation. An empty list means no agent was selected.',
				'items'       => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug', 'run_id' ),
					'properties' => array(
						'agent_slug' => array( 'type' => 'string' ),
						'run_id'     => array( 'type' => 'string' ),
						'reply'      => array( 'type' => 'string' ),
						'status'     => array( 'type' => 'string' ),
						'declined'   => array( 'type' => 'boolean' ),
					),
				),
			),
			'queued'               => array(
				'type'        => 'boolean',
				'description' => 'The message was appended and will be routed after the active responder chain.',
			),
			'message_appended'     => array( 'type' => 'boolean' ),
			'paused'               => array(
				'type'        => 'boolean',
				'description' => 'The conversation is paused: the message was saved and no agent answers it.',
			),
			'reply'                => array(
				'type'        => 'string',
				'description' => 'Primary assistant text. Must be set even when the runtime supplies multi-message output via `messages`.',
			),
			'run_id'               => array(
				'type'        => 'string',
				'description' => 'Opaque ID for this accepted chat turn. Use with agents/get-chat-run, agents/cancel-chat-run, and agents/queue-chat-message for generic run control.',
			),
			'messages'             => array(
				'type'        => 'array',
				'description' => 'Optional multi-message expansion (e.g. assistant emitted multiple turns or split a long answer). When present, each entry is `{ role, content }`. The single-string `reply` is still required for clients that don\'t parse `messages`.',
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'role'    => array( 'type' => 'string' ),
						'content' => array( 'type' => 'string' ),
					),
				),
			),
			'completed'            => array(
				'type'        => 'boolean',
				'description' => 'Whether the agent considers this turn complete (true) or expects further work (false, e.g. tool approvals pending).',
			),
			'structured_output'    => array(
				'type'        => array( 'object', 'array', 'string', 'number', 'integer', 'boolean', 'null' ),
				'description' => 'Parsed JSON value returned for a structured-output request. The key is present even when the valid value is null.',
			),
			'status'               => agents_chat_status_schema(),
			'runtime_tool_pending' => agents_chat_runtime_tool_pending_schema(),
			'run_outcome'          => agents_chat_run_outcome_schema(),
			'metadata'             => array(
				'type'        => 'object',
				'description' => 'Runtime metadata. The default handler exposes `agents_api.tool_observability`, a content-redacted v1 tool lifecycle contract.',
				'properties'  => array(
					'agents_api' => array(
						'type'       => 'object',
						'properties' => array(
							'tool_observability' => array(
								'type'        => 'object',
								'description' => 'Additive content-redacted tool observability. Calls are globally ordered and expose no argument values, result content, hashes, raw errors, paths, or arbitrary runtime metadata.',
								'required'    => array( 'version', 'calls' ),
								'properties'  => array(
									'version' => array(
										'type' => 'integer',
										'enum' => array( 1 ),
									),
									'calls'   => array(
										'type'  => 'array',
										'items' => array(
											'type'       => 'object',
											'required'   => array( 'sequence', 'turn', 'tool_call_id', 'tool_name', 'status', 'arguments' ),
											'properties' => array(
												'sequence' => array( 'type' => 'integer' ),
												'turn'     => array( 'type' => 'integer' ),
												'tool_call_id' => array( 'type' => 'string' ),
												'tool_name' => array( 'type' => 'string' ),
												'status'   => array(
													'type' => 'string',
													'enum' => array( 'pending', 'succeeded', 'failed', 'rejected' ),
												),
												'arguments' => array(
													'type' => 'object',
													'required' => array( 'keys', 'count', 'redacted' ),
													'properties' => array(
														'keys'     => array(
															'type'  => 'array',
															'items' => array( 'type' => 'string' ),
														),
														'count'    => array( 'type' => 'integer' ),
														'redacted' => array(
															'type' => 'boolean',
															'enum' => array( true ),
														),
													),
												),
												'result'   => array(
													'type' => 'object',
													'description' => 'Optional result shape only: type plus count for containers or byte size for strings.',
												),
												'error'    => array(
													'type' => 'object',
													'description' => 'Agents API-owned normalized code and fixed safe message; never the executor or provider error.',
												),
											),
										),
									),
								),
							),
						),
					),
				),
			),
		),
	);
}

/**
 * Canonical terminal or suspended chat status.
 *
 * @return array<string,mixed>
 */
function agents_chat_status_schema(): array {
	return array(
		'type'        => 'string',
		'enum'        => \AgentsAPI\AI\WP_Agent_Run_Outcome::statuses(),
		'description' => 'Canonical result status. Omitted only when a legacy handler does not report a status.',
	);
}

/**
 * Canonical pending external runtime-tool request.
 *
 * @return array<string,mixed>
 */
function agents_chat_runtime_tool_pending_schema(): array {
	return array(
		'type'        => 'object',
		'description' => 'Present when status is runtime_tool_pending. The request is inline for stateless turns and may also be persisted by a host runtime-tool request store.',
		'required'    => array( 'status', 'request_id', 'tool_name', 'tool_call_id', 'parameters', 'run_id', 'timeout_at', 'runtime', 'metadata' ),
		'properties'  => array(
			'status'       => array(
				'type' => 'string',
				'enum' => array( \AgentsAPI\AI\WP_Agent_Runtime_Tool_Request::STATUS_PENDING ),
			),
			'request_id'   => array( 'type' => 'string' ),
			'tool_name'    => array( 'type' => 'string' ),
			'tool_call_id' => array( 'type' => 'string' ),
			'parameters'   => array( 'type' => 'object' ),
			'run_id'       => array( 'type' => 'string' ),
			'timeout_at'   => array( 'type' => 'string' ),
			'runtime'      => array( 'type' => 'object' ),
			'metadata'     => array( 'type' => 'object' ),
		),
	);
}

/**
 * Canonical outcome envelope for this chat run.
 *
 * @return array<string,mixed>
 */
function agents_chat_run_outcome_schema(): array {
	return array(
		'type'        => 'object',
		'description' => 'Versioned, runtime-neutral outcome envelope for the chat run.',
		'required'    => array( 'schema', 'version', 'status', 'completed', 'stop_reason', 'retryable' ),
		'properties'  => array(
			'schema'         => array(
				'type' => 'string',
				'enum' => array( \AgentsAPI\AI\WP_Agent_Run_Outcome::SCHEMA ),
			),
			'version'        => array(
				'type' => 'integer',
				'enum' => array( \AgentsAPI\AI\WP_Agent_Run_Outcome::VERSION ),
			),
			'status'         => agents_chat_status_schema(),
			'completed'      => array( 'type' => 'boolean' ),
			'stop_reason'    => array( 'type' => 'string' ),
			'retryable'      => array( 'type' => 'boolean' ),
			'failure'        => array( 'type' => 'object' ),
			'assertions'     => array( 'type' => 'object' ),
			'provider_error' => array( 'type' => 'object' ),
			'metadata'       => array( 'type' => 'object' ),
		),
	);
}

/**
 * Convenience helper for consumers: register a callable as the chat handler.
 *
 * Equivalent to `add_filter( 'wp_agent_chat_handler', ... )` but reads more
 * intentionally at the call site.
 *
 * Pass an `$agent_slug` to scope the handler to a single agent: it then claims
 * only turns whose `agent` matches and passes every other agent through to later
 * handlers, so multiple consumer plugins can register runtimes on the same site
 * without colliding. Without it (the default), the handler claims any turn not
 * already handled — the original behavior, fine for a single-consumer site.
 *
 * @since 0.103.0
 *
 * @param callable    $handler    Receives the canonical input array, returns the
 *                                canonical output array or WP_Error.
 * @param int         $priority   Filter priority. Default 10.
 * @param string|null $agent_slug Optional agent slug to scope this handler to. When
 *                                set, non-matching agents are passed through.
 */
function register_chat_handler( callable $handler, int $priority = 10, ?string $agent_slug = null ): void {
	add_filter(
		'wp_agent_chat_handler',
		static function ( $existing, array $input ) use ( $handler, $agent_slug ) {
			if ( null !== $existing ) {
				return $existing; // An earlier handler already claimed this turn.
			}
			if ( null !== $agent_slug && ( $input['agent'] ?? null ) !== $agent_slug ) {
				return $existing; // Scoped handler: not our agent, pass through.
			}
			return $handler;
		},
		$priority,
		2
	);
}

/** Priority for the native fallback, after consumer chat handlers. */
const DEFAULT_CHAT_HANDLER_PRIORITY = 1000;

/** Register the native chat fallback without loading the runtime class. */
function register_default_chat_handler(): void {
	foreach ( array(
		'wp_agent_chat_handler'        => 'execute',
		'wp_agent_chat_stream_handler' => 'execute_stream',
	) as $hook => $method ) {
		add_filter(
			$hook,
			static function ( $existing, array $input ) use ( $method ) {
				if ( 'execute_stream' === $method && null === $existing ) {
					$sync = apply_filters( 'wp_agent_chat_handler', null, $input );
					if ( array( WP_Agent_Default_Chat_Handler::class, 'execute' ) !== $sync ) {
						return null;
					}
				}
				return $existing ?? array( WP_Agent_Default_Chat_Handler::class, $method );
			},
			DEFAULT_CHAT_HANDLER_PRIORITY,
			2
		);
	}
}
