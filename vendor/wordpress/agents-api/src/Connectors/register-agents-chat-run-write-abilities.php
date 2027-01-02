<?php
/**
 * Claim-bound chat run write ability registration.
 *
 * `agents/chat` can route a turn to an out-of-process runtime through the
 * `wp_agent_chat_handler` filter. These abilities are the canonical write
 * surface for that runtime: they let the holder of a run claim append
 * assistant/tool/notice messages to the session transcript, edit a message it
 * already emitted (streamed text gets edited in place), append lifecycle
 * events, transition run status, and drain queued user answers for
 * interactive (`input_required` / `approval_required`) turns — all through the
 * same stores the in-process conversation loop uses.
 *
 * Authorization is bound to the run claim. When `agents/chat` reserves a run
 * it injects the opaque `_agents_run_claim_token` into the handler input; the
 * handler hands that token to its runtime, and the runtime presents it back
 * as `claim_token`. The runtime can only write runs it claimed, for sessions
 * it was handed. A client-supplied principal never grants write access: these
 * permission callbacks never consult the current user, capabilities, or any
 * `principal`/`session_owner` input.
 *
 * A host that runs a turn without `agents/chat` reserves its run, and gets the
 * claim, from `agents/start-chat-run`, which is authorized like `agents/chat`.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_context;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_owned_session;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_permission;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_row_owner;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_owner_allowed;

defined( 'ABSPATH' ) || exit;

const AGENTS_START_CHAT_RUN_ABILITY           = 'agents/start-chat-run';
const AGENTS_APPEND_CHAT_RUN_MESSAGES_ABILITY = 'agents/append-chat-run-messages';
const AGENTS_UPDATE_CHAT_RUN_MESSAGE_ABILITY  = 'agents/update-chat-run-message';
const AGENTS_APPEND_CHAT_RUN_EVENTS_ABILITY   = 'agents/append-chat-run-events';
const AGENTS_SET_CHAT_RUN_STATUS_ABILITY      = 'agents/set-chat-run-status';
const AGENTS_CLAIM_CHAT_RUN_INPUT_ABILITY     = 'agents/claim-chat-run-input';

add_action(
	'wp_abilities_api_init',
	static function (): void {
		$abilities = array(
			AGENTS_START_CHAT_RUN_ABILITY           => array(
				'label'            => 'Start Chat Run',
				'description'      => 'Reserve a run for a turn the caller executes outside agents/chat, creating the session when it is new. Returns the run and the claim token that authorizes writes to it. The run ends as interrupted when its lease lapses.',
				'input_schema'     => agents_start_chat_run_input_schema(),
				'output_schema'    => agents_chat_run_write_extend_schema(
					array( 'claim_token' ),
					array( 'claim_token' => array( 'type' => 'string' ) ),
					agents_chat_run_write_run_output_schema()
				),
				'execute_callback' => __NAMESPACE__ . '\\agents_start_chat_run',
				'permission'       => __NAMESPACE__ . '\\agents_start_chat_run_permission',
				'annotations'      => array(
					'destructive' => true,
					'idempotent'  => false,
				),
			),
			AGENTS_APPEND_CHAT_RUN_MESSAGES_ABILITY => array(
				'label'            => 'Append Chat Run Messages',
				'description'      => 'Append canonical message envelopes to the transcript of a chat run the caller holds the run claim for.',
				'input_schema'     => agents_append_chat_run_messages_input_schema(),
				'output_schema'    => agents_chat_run_write_messages_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_append_chat_run_messages',
				'annotations'      => array(
					'destructive' => true,
					'idempotent'  => false,
				),
			),
			AGENTS_UPDATE_CHAT_RUN_MESSAGE_ABILITY  => array(
				'label'            => 'Update Chat Run Message',
				'description'      => 'Replace one transcript message previously appended to a claimed chat run, addressed by its stable message id.',
				'input_schema'     => agents_update_chat_run_message_input_schema(),
				'output_schema'    => agents_chat_run_write_message_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_update_chat_run_message',
				'annotations'      => array(
					// Not destructive: REST would then take these as DELETE, with the claim token and text in the URL.
					'destructive' => false,
					'idempotent'  => true,
				),
			),
			AGENTS_APPEND_CHAT_RUN_EVENTS_ABILITY   => array(
				'label'            => 'Append Chat Run Events',
				'description'      => 'Append canonical lifecycle events to a chat run the caller holds the run claim for.',
				'input_schema'     => agents_append_chat_run_events_input_schema(),
				'output_schema'    => agents_chat_run_write_events_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_append_chat_run_events',
				'annotations'      => array(
					'destructive' => true,
					'idempotent'  => false,
				),
			),
			AGENTS_SET_CHAT_RUN_STATUS_ABILITY      => array(
				'label'            => 'Set Chat Run Status',
				'description'      => 'Transition the status of a claimed chat run (running to completed/failed/cancelled or a suspended status). waiting_for_agent lets the rest of the chat go on while the agent cannot be reached; running takes the turn back, or returns agents_chat_run_session_busy while another run is active. The response carries cancellation visibility.',
				'input_schema'     => agents_set_chat_run_status_input_schema(),
				'output_schema'    => agents_chat_run_write_run_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_set_chat_run_status',
				'annotations'      => array(
					// Not destructive: REST would then take these as DELETE, with the claim token and text in the URL.
					'destructive' => false,
					'idempotent'  => true,
				),
			),
			'agents/set-chat-run-activity'          => array(
				'label'            => 'Set Chat Run Activity',
				'description'      => 'Replace the public activity label on a running claimed turn, without writing a message.',
				'input_schema'     => agents_chat_run_write_extend_schema( array( 'label' ), array( 'label' => array( 'type' => array( 'string', 'null' ) ) ), agents_chat_run_write_base_input_schema() ),
				'output_schema'    => array( 'type' => 'boolean' ),
				'execute_callback' => __NAMESPACE__ . '\\agents_set_chat_run_activity',
				'annotations'      => array(
					'destructive' => false,
					'idempotent'  => true,
				),
			),
			'agents/set-chat-wait'                  => array(
				'label'            => 'Set Chat Wait',
				'description'      => 'Set a conversation wait from a run claim, or change or clear it with its private wait credential.',
				'input_schema'     => agents_chat_wait_credential_schema( true ),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'wait_id'     => array( 'type' => array( 'string', 'null' ) ),
						'wait_token' => array( 'type' => array( 'string', 'null' ) ),
					),
				),
				'execute_callback' => __NAMESPACE__ . '\\agents_set_chat_wait',
				'permission'       => __NAMESPACE__ . '\\agents_chat_wait_write_permission',
				'annotations'      => array(
					'destructive' => false,
					'idempotent'  => false,
				),
			),
			'agents/request-chat-wait'              => array(
				'label'            => 'Request Chat Wait Action',
				'description'      => 'Request wake_now or cancel from the runtime that set the wait, without sending a message.',
				'input_schema'     => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'session_id', 'agent', 'wait_id', 'action', 'request_id' ),
					'properties'           => array(
						'workspace'  => agents_chat_workspace_schema(),
						'session_id' => array( 'type' => 'string' ),
						'agent'      => array( 'type' => 'string' ),
						'wait_id'     => array( 'type' => 'string' ),
						'action'     => array(
							'type' => 'string',
							'enum' => array( 'wake_now', 'cancel' ),
						),
						'request_id' => array( 'type' => 'string' ),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array( 'accepted' => array( 'type' => 'boolean' ) ),
				),
				'execute_callback' => __NAMESPACE__ . '\\agents_request_chat_wait',
				'permission'       => __NAMESPACE__ . '\\agents_chat_wait_request_permission',
				'annotations'      => array(
					'destructive' => false,
					'idempotent'  => true,
				),
			),
			AGENTS_CLAIM_CHAT_RUN_INPUT_ABILITY     => array(
				'label'            => 'Claim Chat Run Input',
				'description'      => 'Claim queued answers and routed user messages waiting for the chat run whose claim the caller holds.',
				'input_schema'     => agents_chat_run_claim_input_schema(),
				'output_schema'    => agents_chat_run_claim_input_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_claim_chat_run_input',
				'permission'       => __NAMESPACE__ . '\\agents_chat_wait_write_permission',
				'annotations'      => array(
					'destructive' => true,
					'idempotent'  => false,
				),
			),
		);

		foreach ( $abilities as $ability => $args ) {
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
					'permission_callback' => $args['permission'] ?? __NAMESPACE__ . '\\agents_chat_run_write_claim_permission',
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
 * The caller's scope for starting a run. Identity comes from the request, so a
 * principal or owner in the input is dropped.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>
 */
function agents_start_chat_run_scope( array $input ): array {
	$scope          = array_intersect_key( $input, array_flip( array( 'session_id', 'run_id', 'workspace_id', 'client_id' ) ) );
	$scope['agent'] = sanitize_title( agents_chat_run_control_string( $input['agent'] ?? '' ) );
	return $scope;
}

/** @param array<string,mixed> $input Ability input. */
function agents_start_chat_run_permission( array $input ): bool {
	return agents_chat_permission( agents_start_chat_run_scope( $input ) );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_start_chat_run( array $input ) {
	$scope   = agents_start_chat_run_scope( $input );
	$context = agents_a2a_run_context( $scope, true );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	$session_id = agents_chat_run_control_string( $scope['session_id'] ?? '' );
	$store      = $context['conversation_store'];
	if ( '' === $session_id || null === $store || null === $context['owner'] ) {
		return new \WP_Error( 'agents_a2a_context_unavailable', 'An authenticated conversation store and a session_id are required.' );
	}
	$new  = null === $store->get_session( $session_id, false );
	$turn = agents_a2a_prepare_turn( $scope );
	if ( is_wp_error( $turn ) ) {
		return $turn;
	}
	$title = agents_chat_run_control_string( $input['title'] ?? '' );
	if ( $new && '' !== $title ) {
		$store->update_title( $session_id, $title );
	}

	$metadata = array(
		'agent'          => $scope['agent'],
		'a2a_turn'       => true,
		'a2a_addressee'  => $scope['agent'],
		'_claim_token'   => WP_Agent_Chat_Run_Control::generate_run_id( 'claim_' ),
		'_lease_seconds' => max( 30, min( 86400, agents_chat_run_control_int( $input['lease_seconds'] ?? 900 ) ) ),
	);
	if ( null !== $context['principal'] ) {
		$metadata['principal'] = $context['principal']->to_safe_metadata();
	}
	$run = WP_Agent_Chat_Run_Control::start_run( agents_chat_run_control_string( $turn['run_id'] ), $session_id, $metadata, $context['workspace'], $context['owner'], $store );
	return is_wp_error( $run ) ? $run : $run + array(
		'cancelled'   => false,
		'claim_token' => $metadata['_claim_token'],
	);
}

/** @return array<string,mixed> */
function agents_start_chat_run_input_schema(): array {
	return array(
		'type'                 => 'object',
		'required'             => array( 'agent', 'session_id' ),
		'additionalProperties' => false,
		'properties'           => array(
			'agent'         => array( 'type' => 'string' ),
			'session_id'    => array( 'type' => 'string' ),
			'run_id'        => array(
				'type'        => 'string',
				'description' => 'Run ID, also the A2A task ID. Generated when omitted. The ID of a run this ability started that is paused on a tool result or approval resumes it.',
			),
			'title'         => array(
				'type'        => 'string',
				'description' => 'Title for the session when this run creates it.',
			),
			'lease_seconds' => array(
				'type'        => 'integer',
				'minimum'     => 30,
				'maximum'     => 86400,
				'description' => 'How long the run may stay running without a status write. Each agents/set-chat-run-status call renews it. Default 900.',
			),
			'workspace_id'  => array( 'type' => 'string' ),
			'client_id'     => array( 'type' => 'string' ),
		),
	);
}

/**
 * Claim-bound permission gate for chat run write abilities.
 *
 * The presented `claim_token` is the only credential. Client-supplied
 * principals, session-owner claims, and the current user's capabilities are
 * intentionally never consulted: possession of the run claim authorizes writes
 * to exactly the run it was minted for.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_chat_run_write_claim_permission( array $input ): bool {
	$workspace = agents_chat_run_write_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return false;
	}

	try {
		$verified = WP_Agent_Chat_Run_Control::verify_run_claim(
			agents_chat_run_control_string( $input['run_id'] ?? '' ),
			agents_chat_run_control_string( $input['claim_token'] ?? '' ),
			$workspace
		);
	} catch ( \RuntimeException $error ) {
		unset( $error );
		return false;
	}

	$allowed = ! is_wp_error( $verified );

	/**
	 * Filter permission for claim-bound chat run write abilities.
	 *
	 * Hosts can only narrow the decision for a valid claim or veto writes
	 * entirely; granting access without a valid run claim remains unsupported
	 * because the execute callbacks re-verify the claim.
	 *
	 * @param bool                 $allowed Claim verification result.
	 * @param array<string,mixed>  $input   Ability input.
	 */
	$allowed = (bool) apply_filters( 'agents_chat_run_write_claim_permission', $allowed, $input );
	return (bool) apply_filters( 'agents_chat_run_control_permission', $allowed, $input );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_append_chat_run_messages( array $input ) {
	$workspace = agents_chat_run_write_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}

	$messages = is_array( $input['messages'] ?? null ) ? array_values( $input['messages'] ) : array();

	try {
		return WP_Agent_Chat_Run_Control::append_run_messages(
			agents_chat_run_control_string( $input['run_id'] ?? '' ),
			agents_chat_run_control_string( $input['claim_token'] ?? '' ),
			$messages,
			$workspace,
			WP_Agent_Conversation_Sessions::get_store( agents_chat_run_control_string_keyed_array( $input ) )
		);
	} catch ( \RuntimeException $error ) {
		return new \WP_Error( 'agents_chat_run_workspace_unsupported', $error->getMessage() );
	}
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_update_chat_run_message( array $input ) {
	$workspace = agents_chat_run_write_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}

	try {
		return WP_Agent_Chat_Run_Control::update_run_message(
			agents_chat_run_control_string( $input['run_id'] ?? '' ),
			agents_chat_run_control_string( $input['claim_token'] ?? '' ),
			agents_chat_run_control_string( $input['message_id'] ?? '' ),
			is_array( $input['message'] ?? null ) ? $input['message'] : array(),
			$workspace,
			WP_Agent_Conversation_Sessions::get_store( agents_chat_run_control_string_keyed_array( $input ) )
		);
	} catch ( \RuntimeException $error ) {
		return new \WP_Error( 'agents_chat_run_workspace_unsupported', $error->getMessage() );
	}
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_append_chat_run_events( array $input ) {
	$workspace = agents_chat_run_write_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}

	try {
		return WP_Agent_Chat_Run_Control::append_run_events(
			agents_chat_run_control_string( $input['run_id'] ?? '' ),
			agents_chat_run_control_string( $input['claim_token'] ?? '' ),
			is_array( $input['events'] ?? null ) ? array_values( $input['events'] ) : array(),
			$workspace
		);
	} catch ( \RuntimeException $error ) {
		return new \WP_Error( 'agents_chat_run_workspace_unsupported', $error->getMessage() );
	}
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_set_chat_run_status( array $input ) {
	$workspace = agents_chat_run_write_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}

	try {
		return WP_Agent_Chat_Run_Control::set_run_status(
			agents_chat_run_control_string( $input['run_id'] ?? '' ),
			agents_chat_run_control_string( $input['claim_token'] ?? '' ),
			agents_chat_run_control_string( $input['status'] ?? '' ),
			$workspace,
			is_string( $input['reply'] ?? null ) ? $input['reply'] : null
		);
	} catch ( \RuntimeException $error ) {
		return new \WP_Error( 'agents_chat_run_workspace_unsupported', $error->getMessage() );
	}
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_claim_chat_run_input( array $input ) {
	$workspace = agents_chat_run_write_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}

	if ( isset( $input['wait_token'] ) ) {
		return WP_Agent_Chat_Run_Control::claim_wait_input(
			agents_chat_run_control_string( $input['session_id'] ?? '' ),
			agents_chat_run_control_string( $input['agent'] ?? '' ),
			agents_chat_run_control_string( $input['wait_token'] ),
			$workspace
		);
	}

	try {
		return WP_Agent_Chat_Run_Control::claim_run_input(
			agents_chat_run_control_string( $input['run_id'] ?? '' ),
			agents_chat_run_control_string( $input['claim_token'] ?? '' ),
			$workspace
		);
	} catch ( \RuntimeException $error ) {
		return new \WP_Error( 'agents_chat_run_workspace_unsupported', $error->getMessage() );
	}
}

/**
 * Set the label from a platform turn-step update.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_set_chat_run_activity( array $input ): true|\WP_Error {
	$workspace = agents_chat_run_write_workspace( $input );
	return is_wp_error( $workspace ) ? $workspace : WP_Agent_Chat_Run_Control::set_activity(
		agents_chat_run_control_string( $input['run_id'] ?? '' ),
		agents_chat_run_control_string( $input['claim_token'] ?? '' ),
		is_string( $input['label'] ?? null ) ? $input['label'] : null,
		$workspace
	);
}

/** @param array<string,mixed> $input Ability input. */
function agents_chat_wait_write_permission( array $input ): bool {
	if ( ! isset( $input['wait_token'] ) ) {
		return agents_chat_run_write_claim_permission( $input );
	}
	$workspace = agents_chat_run_write_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return false;
	}
	try {
		return WP_Agent_Chat_Run_Control::verify_wait_claim(
			agents_chat_run_control_string( $input['session_id'] ?? '' ),
			agents_chat_run_control_string( $input['agent'] ?? '' ),
			agents_chat_run_control_string( $input['wait_token'] ),
			$workspace
		) && (bool) apply_filters( 'agents_chat_run_control_permission', true, $input );
	} catch ( \RuntimeException $error ) {
		return false;
	}
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array{wait_id:?string,wait_token:?string}|\WP_Error
 */
function agents_set_chat_wait( array $input ): array|\WP_Error {
	$workspace = agents_chat_run_write_workspace( $input );
	return is_wp_error( $workspace ) ? $workspace : WP_Agent_Chat_Run_Control::set_wait( $input, $workspace );
}

/** @param array<string,mixed> $input Ability input. */
function agents_chat_wait_request_permission( array $input ): bool {
	return null !== agents_chat_wait_request_owner( $input );
}

/**
 * Authorize against the conversation and the addressed agent, not the wait.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{type:string,key:string}|null
 */
function agents_chat_wait_request_owner( array $input ): ?array {
	$scope = array_intersect_key( $input, array_flip( array( 'session_id', 'agent', 'workspace' ) ) );
	if ( ! agents_conversation_sessions_permission( $scope ) ) {
		return null;
	}
	$context = agents_conversation_sessions_context( $scope );
	if ( is_wp_error( $context ) ) {
		return null;
	}
	$session = agents_conversation_sessions_owned_session( agents_chat_run_control_string( $scope['session_id'] ?? '' ), $context );
	$owner   = is_wp_error( $session ) ? null : agents_conversation_sessions_row_owner( $session );
	if ( is_wp_error( $session ) || null === $owner || ! agents_conversation_session_owner_allowed( $context['principal'], $owner, 'append', $session ) || ! agents_chat_sender_can_chat( agents_chat_run_control_string( $scope['agent'] ?? '' ), $scope ) ) {
		return null;
	}
	return $owner;
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array{accepted:bool}|\WP_Error
 */
function agents_request_chat_wait( array $input ): array|\WP_Error {
	$owner = agents_chat_wait_request_owner( $input );
	if ( null === $owner ) {
		return new \WP_Error( 'agents_chat_wait_request_forbidden', 'You cannot send to this agent in this conversation.', array( 'status' => 403 ) );
	}
	$workspace = agents_chat_run_write_workspace( $input );
	return is_wp_error( $workspace ) ? $workspace : WP_Agent_Chat_Run_Control::request_wait_control(
		agents_chat_run_control_string( $input['session_id'] ?? '' ),
		agents_chat_run_control_string( $input['agent'] ?? '' ),
		agents_chat_run_control_string( $input['wait_id'] ?? '' ),
		agents_chat_run_control_string( $input['action'] ?? '' ),
		agents_chat_run_control_string( $input['request_id'] ?? '' ),
		$owner,
		$workspace
	);
}

/**
 * Parse the optional canonical workspace scope for claim-bound writes.
 *
 * @param array<string,mixed> $input Ability input.
 * @return WP_Agent_Workspace_Scope|null|\WP_Error
 */
function agents_chat_run_write_workspace( array $input ) {
	if ( ! array_key_exists( 'workspace', $input ) || null === $input['workspace'] ) {
		return null;
	}
	if ( ! is_array( $input['workspace'] ) ) {
		return new \WP_Error( 'agents_chat_run_invalid_workspace', 'workspace must be a canonical workspace object.' );
	}

	try {
		return WP_Agent_Workspace_Scope::from_array( agents_chat_run_control_string_keyed_array( $input['workspace'] ) );
	} catch ( \InvalidArgumentException $error ) {
		return new \WP_Error( 'agents_chat_run_invalid_workspace', $error->getMessage() );
	}
}

/** @return array<string,mixed> */
function agents_chat_run_write_base_input_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'run_id', 'claim_token' ),
		'properties' => array(
			'workspace'   => agents_chat_workspace_schema(),
			'run_id'      => array( 'type' => 'string' ),
			'claim_token' => array(
				'type'        => 'string',
				'description' => 'Opaque run claim token handed to the chat handler as _agents_run_claim_token when agents/chat reserved this run.',
			),
		),
	);
}

/** @return array<string,mixed> */
function agents_chat_run_write_message_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'role', 'content' ),
		'properties' => array(
			'schema'   => array( 'type' => 'string' ),
			'version'  => array( 'type' => 'integer' ),
			'id'       => array(
				'type'        => 'string',
				'description' => 'Stable message id. Assigned on append when omitted; required to address updates.',
			),
			'type'     => array(
				'type' => 'string',
				'enum' => \AgentsAPI\AI\WP_Agent_Message::supported_types(),
			),
			'role'     => array( 'type' => 'string' ),
			'content'  => array( 'type' => array( 'string', 'array' ) ),
			'payload'  => array( 'type' => 'object' ),
			'metadata' => array( 'type' => 'object' ),
		),
	);
}

/**
 * Extend the base claim-bound input schema with ability-specific fields.
 *
 * @param array<int,string>          $required   Extra required property names.
 * @param array<string,array<mixed>> $properties Extra property schemas.
 * @param array<string,mixed>        $schema     Base schema to extend.
 * @return array<string,mixed>
 */
function agents_chat_run_write_extend_schema( array $required, array $properties, array $schema ): array {
	$base_required   = is_array( $schema['required'] ?? null ) ? array_values( $schema['required'] ) : array();
	$base_properties = is_array( $schema['properties'] ?? null ) ? agents_chat_run_control_string_keyed_array( $schema['properties'] ) : array();

	$schema['required']   = array_merge( $base_required, $required );
	$schema['properties'] = array_merge( $base_properties, $properties );

	return $schema;
}

/** @return array<string,mixed> */
function agents_append_chat_run_messages_input_schema(): array {
	return agents_chat_run_write_extend_schema(
		array( 'messages' ),
		array(
			'messages' => array(
				'type'     => 'array',
				'minItems' => 1,
				'items'    => agents_chat_run_write_message_schema(),
			),
		),
		agents_chat_run_write_base_input_schema()
	);
}

/** @return array<string,mixed> */
function agents_update_chat_run_message_input_schema(): array {
	return agents_chat_run_write_extend_schema(
		array( 'message_id', 'message' ),
		array(
			'message_id' => array( 'type' => 'string' ),
			'message'    => agents_chat_run_write_message_schema(),
		),
		agents_chat_run_write_base_input_schema()
	);
}

/** @return array<string,mixed> */
function agents_append_chat_run_events_input_schema(): array {
	return agents_chat_run_write_extend_schema(
		array( 'events' ),
		array(
			'events' => array(
				'type'     => 'array',
				'minItems' => 1,
				'items'    => array(
					'type'       => 'object',
					'required'   => array( 'type' ),
					'properties' => array(
						'type'     => array( 'type' => 'string' ),
						'message'  => array( 'type' => 'string' ),
						'metadata' => array( 'type' => 'object' ),
					),
				),
			),
		),
		agents_chat_run_write_base_input_schema()
	);
}

/** @return array<string,mixed> */
function agents_set_chat_run_status_input_schema(): array {
	return agents_chat_run_write_extend_schema(
		array( 'status' ),
		array(
			'status' => array(
				'type' => 'string',
				'enum' => array_values( array_diff( WP_Agent_Chat_Run_Control::statuses(), array( WP_Agent_Chat_Run_Control::STATUS_QUEUED ) ) ),
			),
			'reply'  => array(
				'type'        => 'string',
				'description' => 'Reply text of the turn, returned by its task.',
			),
		),
		agents_chat_run_write_base_input_schema()
	);
}

/** @return array<string,mixed> */
function agents_chat_run_claim_input_schema(): array {
	return agents_chat_wait_credential_schema( false );
}

/** @return array<string,mixed> */
function agents_chat_wait_credential_schema( bool $write ): array {
	$run  = agents_chat_run_write_base_input_schema();
	$wait = array(
		'type'       => 'object',
		'required'   => array( 'session_id', 'agent', 'wait_token' ),
		'properties' => array(
			'workspace'  => agents_chat_workspace_schema(),
			'session_id' => array( 'type' => 'string' ),
			'agent'      => array( 'type' => 'string' ),
			'wait_token' => array( 'type' => 'string' ),
		),
	);
	if ( $write ) {
		$fields                       = array(
			'wake_at' => array( 'type' => array( 'string', 'null' ) ),
			'reason' => array( 'type' => array( 'string', 'null' ) ),
		);
		$run                          = agents_chat_run_write_extend_schema( array( 'wake_at' ), $fields, $run );
		$wait                         = agents_chat_run_write_extend_schema( array( 'wake_at' ), $fields, $wait );
		$run['additionalProperties']  = false;
		$wait['additionalProperties'] = false;
	}
	return array(
		'type'  => 'object',
		'anyOf' => array( $run, $wait ),
	);
}

/** @return array<string,mixed> */
function agents_chat_run_write_run_output_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'run_id', 'session_id', 'status', 'cancelled' ),
		'properties' => array(
			'run_id'     => array( 'type' => 'string' ),
			'session_id' => array( 'type' => 'string' ),
			'status'     => array(
				'type' => 'string',
				'enum' => WP_Agent_Chat_Run_Control::statuses(),
			),
			'cancelled'  => array(
				'type'        => 'boolean',
				'description' => 'True when cancellation was requested via agents/cancel-chat-run; the runtime should stop and finalize as cancelled.',
			),
			'started_at' => array( 'type' => 'string' ),
			'updated_at' => array( 'type' => 'string' ),
			'metadata'   => array( 'type' => 'object' ),
		),
	);
}

/** @return array<string,mixed> */
function agents_chat_run_write_messages_output_schema(): array {
	return agents_chat_run_write_extend_schema(
		array( 'messages', 'count' ),
		array(
			'messages' => array(
				'type'  => 'array',
				'items' => agents_chat_run_write_message_schema(),
			),
			'count'    => array( 'type' => 'integer' ),
		),
		agents_chat_run_write_run_output_schema()
	);
}

/** @return array<string,mixed> */
function agents_chat_run_write_message_output_schema(): array {
	return agents_chat_run_write_extend_schema(
		array( 'message' ),
		array( 'message' => agents_chat_run_write_message_schema() ),
		agents_chat_run_write_run_output_schema()
	);
}

/** @return array<string,mixed> */
function agents_chat_run_write_events_output_schema(): array {
	return agents_chat_run_write_extend_schema(
		array( 'events', 'count' ),
		array(
			'events' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'required'   => array( 'id', 'type', 'created_at', 'metadata' ),
					'properties' => array(
						'id'         => array( 'type' => 'string' ),
						'type'       => array( 'type' => 'string' ),
						'message'    => array( 'type' => 'string' ),
						'created_at' => array( 'type' => 'string' ),
						'metadata'   => array( 'type' => 'object' ),
					),
				),
			),
			'count'  => array( 'type' => 'integer' ),
		),
		agents_chat_run_write_run_output_schema()
	);
}

/** @return array<string,mixed> */
function agents_chat_run_claim_input_output_schema(): array {
	$messages = agents_chat_run_write_extend_schema(
		array( 'messages', 'count' ),
		array(
			'messages' => array(
				'type'        => 'array',
				'description' => 'Queued user answers, followed by routed user messages taken from waiting turns in arrival order.',
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'queued_message_id'   => array( 'type' => 'string' ),
						'message_id'          => array(
							'type'        => 'string',
							'description' => 'Transcript ID for a routed user message already saved in the session.',
						),
						'author_id'           => array( 'type' => 'string' ),
						'author_display_name' => array( 'type' => 'string' ),
						'question_id'         => array(
							'type'        => 'string',
							'description' => 'Transcript ID of the question this answer addresses, when applicable.',
						),
						'session_id'          => array( 'type' => 'string' ),
						'run_id'              => array( 'type' => 'string' ),
						'agent'               => array( 'type' => 'string' ),
						'message'             => array( 'type' => 'string' ),
						'attachments'         => array( 'type' => 'array' ),
						'client_context'      => array( 'type' => 'object' ),
						'created_at'          => array( 'type' => 'string' ),
					),
				),
			),
			'count'    => array( 'type' => 'integer' ),
		),
		agents_chat_run_write_run_output_schema()
	);
	$events   = array(
		'type'       => 'object',
		'required'   => array( 'events', 'count' ),
		'properties' => array(
			'events' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'count'  => array( 'type' => 'integer' ),
		),
	);
	return array(
		'type'  => 'object',
		'anyOf' => array( $messages, $events ),
	);
}
