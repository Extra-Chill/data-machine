<?php
/**
 * A2A JSON-RPC chat transport.
 *
 * Serves the A2A 1.0 JSON-RPC binding (spec v1.0.1 §9) to requests that send
 * `A2A-Version: 1.0`. Requests without the header keep the A2A 0.3 methods and
 * shapes for released WordPress Studio builds; that legacy path is marked
 * "Legacy A2A 0.3" and is removed once those builds send `A2A-Version: 1.0`.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Message;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_working_agents;

defined( 'ABSPATH' ) || exit;

const AGENTS_CHAT_JSONRPC_NAMESPACE = 'agents-api/v1';
const AGENTS_CHAT_JSONRPC_ROUTE     = '/agent/(?P<agent_id>[A-Za-z0-9._-]+)';
const AGENTS_CHAT_JSONRPC_VERSION   = '2.0';

// A2A protocol versions (`Major.Minor`, spec §3.6).
const AGENTS_A2A_PROTOCOL_VERSION = '1.0';
// Legacy A2A 0.3: served only for requests without an A2A-Version header. Remove with the 0.3 path.
const AGENTS_A2A_LEGACY_PROTOCOL_VERSION = '0.3';

// A2A 1.0 JSON-RPC methods (spec §5.3).
const AGENTS_CHAT_JSONRPC_METHOD_SEND_MESSAGE           = 'SendMessage';
const AGENTS_CHAT_JSONRPC_METHOD_SEND_STREAMING_MESSAGE = 'SendStreamingMessage';
const AGENTS_CHAT_JSONRPC_METHOD_GET_TASK               = 'GetTask';
const AGENTS_CHAT_JSONRPC_METHOD_LIST_TASKS             = 'ListTasks';
const AGENTS_CHAT_JSONRPC_METHOD_CANCEL_TASK            = 'CancelTask';
const AGENTS_CHAT_JSONRPC_METHOD_SUBSCRIBE_TO_TASK      = 'SubscribeToTask';

// Legacy A2A 0.3 methods for header-less requests. Remove with the 0.3 path.
const AGENTS_CHAT_JSONRPC_METHOD_SEND      = 'message/send';
const AGENTS_CHAT_JSONRPC_METHOD_STREAM    = 'message/stream';
const AGENTS_CHAT_JSONRPC_METHOD_TASKS_GET = 'tasks/get';

// JSON-RPC 2.0 reserved error codes (see the spec + agenttic-client ErrorCodes).
const AGENTS_CHAT_JSONRPC_ERR_PARSE            = -32700;
const AGENTS_CHAT_JSONRPC_ERR_INVALID_REQUEST  = -32600;
const AGENTS_CHAT_JSONRPC_ERR_METHOD_NOT_FOUND = -32601;
const AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS   = -32602;
const AGENTS_CHAT_JSONRPC_ERR_INTERNAL         = -32603;

// A2A-specific error codes (spec §5.4).
const AGENTS_CHAT_JSONRPC_ERR_TASK_NOT_FOUND        = -32001;
const AGENTS_CHAT_JSONRPC_ERR_TASK_NOT_CANCELABLE   = -32002;
const AGENTS_CHAT_JSONRPC_ERR_UNSUPPORTED_OPERATION = -32004;
const AGENTS_CHAT_JSONRPC_ERR_VERSION_NOT_SUPPORTED = -32009;

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			AGENTS_CHAT_JSONRPC_NAMESPACE,
			AGENTS_CHAT_JSONRPC_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\\agents_chat_jsonrpc_dispatch',
				'permission_callback' => __NAMESPACE__ . '\\agents_chat_jsonrpc_permission',
				'args'                => array(
					'agent_id' => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'Agent slug this JSON-RPC endpoint is bound to.',
					),
				),
			)
		);
	}
);

/**
 * Register a streaming chat runtime.
 *
 * The streaming handler is the token-by-token sibling of the synchronous
 * `wp_agent_chat_handler`. It receives the canonical agents/chat input plus an
 * `$emit` callback and must:
 *   - call `$emit( $delta )` for each chunk as it arrives, where `$delta` is a
 *     canonical delta array (only content deltas are sent to A2A clients):
 *       array( 'type' => 'content',  'text' => '...' )
 *   - return the canonical agents/chat output array (or WP_Error) once complete.
 *
 * Equivalent to `add_filter( 'wp_agent_chat_stream_handler', ... )` but reads
 * more intentionally at the call site, mirroring register_chat_handler().
 *
 * @param callable $handler  Receives ( array $input, callable $emit ), returns
 *                           canonical output array or WP_Error.
 * @param int      $priority Filter priority. Default 10.
 */
function register_chat_stream_handler( callable $handler, int $priority = 10 ): void {
	add_filter(
		'wp_agent_chat_stream_handler',
		static function ( $existing, array $input ) use ( $handler ) {
			unset( $input );
			if ( null !== $existing ) {
				return $existing;
			}
			return $handler;
		},
		$priority,
		2
	);
}

/**
 * Permission gate. Mirrors the synchronous frontend chat route, keyed on the
 * agent slug carried in the URL.
 *
 * @param \WP_REST_Request $request REST request.
 */
function agents_chat_jsonrpc_permission( \WP_REST_Request $request ): bool|\WP_Error {
	$scope = agents_chat_jsonrpc_request_scope( $request );
	$agent = $scope['agent'];
	if ( '' === $agent ) {
		return new \WP_Error(
			'agents_chat_jsonrpc_forbidden',
			'A non-empty agent id is required.',
			array( 'status' => 403 )
		);
	}

	$body      = (array) $request->get_json_params();
	$version   = agents_chat_jsonrpc_protocol_version( $request );
	$method    = is_string( $body['method'] ?? null ) ? $body['method'] : '';
	$operation = null === $version ? null : agents_chat_jsonrpc_operation( $method, $version );
	$input     = in_array( $operation, array( 'send', 'stream' ), true ) ? agents_chat_jsonrpc_request_input( $request ) : $scope;
	if ( is_wp_error( $input ) ) {
		$input = $scope;
	}
	$allowed = agents_chat_permission( $input );

	/**
	 * Filter the JSON-RPC chat permission decision.
	 *
	 * @param bool             $allowed Default access decision.
	 * @param string           $agent   Agent slug from the URL.
	 * @param \WP_REST_Request $request REST request.
	 */
	$allowed = $allowed && (bool) apply_filters( 'agents_chat_jsonrpc_permission', $allowed, $agent, $request );

	if ( $allowed ) {
		return true;
	}

	return new \WP_Error(
		'agents_chat_jsonrpc_forbidden',
		'You are not allowed to chat with this agent.',
		array( 'status' => 403 )
	);
}

/**
 * Resolve the A2A protocol version requested by the `A2A-Version` header (spec §3.6).
 *
 * `1.0` (patch versions are ignored) selects the A2A 1.0 binding. `0.3` or an
 * empty header, which the spec defines as 0.3, selects the legacy binding the
 * Agent Card also advertises. Any other value is unsupported.
 *
 * @param \WP_REST_Request $request REST request.
 * @return string|null Supported `Major.Minor` version, or null when unsupported.
 */
function agents_chat_jsonrpc_protocol_version( \WP_REST_Request $request ): ?string {
	$requested = agents_chat_jsonrpc_requested_version( $request );
	if ( '' === $requested || 1 === preg_match( '/^0\.3(?:\.\d+)?$/D', $requested ) ) {
		// Legacy A2A 0.3 for released Studio builds. Remove with the 0.3 path.
		return AGENTS_A2A_LEGACY_PROTOCOL_VERSION;
	}

	return 1 === preg_match( '/^1\.0(?:\.\d+)?$/D', $requested ) ? AGENTS_A2A_PROTOCOL_VERSION : null;
}

/**
 * Read the raw `A2A-Version` header value.
 *
 * @param \WP_REST_Request $request REST request.
 */
function agents_chat_jsonrpc_requested_version( \WP_REST_Request $request ): string {
	$header = $request->get_header( 'A2A-Version' );
	return is_string( $header ) ? trim( $header ) : '';
}

/**
 * Map a JSON-RPC method to an operation for the negotiated protocol version.
 *
 * @param string $method  JSON-RPC method.
 * @param string $version Negotiated A2A version.
 * @return string|null One of send, stream, get, list, cancel, subscribe; null when unknown.
 */
function agents_chat_jsonrpc_operation( string $method, string $version ): ?string {
	$methods = AGENTS_A2A_PROTOCOL_VERSION === $version
		? array(
			'send'      => AGENTS_CHAT_JSONRPC_METHOD_SEND_MESSAGE,
			'stream'    => AGENTS_CHAT_JSONRPC_METHOD_SEND_STREAMING_MESSAGE,
			'get'       => AGENTS_CHAT_JSONRPC_METHOD_GET_TASK,
			'list'      => AGENTS_CHAT_JSONRPC_METHOD_LIST_TASKS,
			'cancel'    => AGENTS_CHAT_JSONRPC_METHOD_CANCEL_TASK,
			'subscribe' => AGENTS_CHAT_JSONRPC_METHOD_SUBSCRIBE_TO_TASK,
		)
		// Legacy A2A 0.3 methods. Remove with the 0.3 path.
		: array(
			'send'   => AGENTS_CHAT_JSONRPC_METHOD_SEND,
			'stream' => AGENTS_CHAT_JSONRPC_METHOD_STREAM,
			'get'    => AGENTS_CHAT_JSONRPC_METHOD_TASKS_GET,
			'list'   => AGENTS_CHAT_JSONRPC_METHOD_LIST_TASKS,
		);

	$operation = array_search( $method, $methods, true );
	return is_string( $operation ) ? $operation : null;
}

/**
 * REST callback. Streaming operations write SSE directly and end the request.
 *
 * @param \WP_REST_Request $request REST request.
 * @return \WP_REST_Response
 */
function agents_chat_jsonrpc_dispatch( \WP_REST_Request $request ): \WP_REST_Response {
	$response = agents_chat_jsonrpc_handle( $request );
	if ( null === $response ) {
		exit;
	}
	return $response;
}

/**
 * Handle one JSON-RPC request.
 *
 * @param \WP_REST_Request                        $request REST request.
 * @param (callable(array<string,mixed>):void)|null $write   Stream frame writer; null opens an SSE response.
 * @return \WP_REST_Response|null Null when the response was streamed.
 */
function agents_chat_jsonrpc_handle( \WP_REST_Request $request, ?callable $write = null ): ?\WP_REST_Response {
	$body   = (array) $request->get_json_params();
	$rpc_id = agents_chat_jsonrpc_request_id( $body );
	$method = isset( $body['method'] ) && is_string( $body['method'] ) ? $body['method'] : '';
	$params = isset( $body['params'] ) && is_array( $body['params'] ) ? $body['params'] : array();

	if ( AGENTS_CHAT_JSONRPC_VERSION !== ( $body['jsonrpc'] ?? null ) ) {
		return rest_ensure_response(
			agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INVALID_REQUEST, 'Request must be JSON-RPC 2.0.' )
		);
	}

	$version = agents_chat_jsonrpc_protocol_version( $request );
	if ( null === $version ) {
		$requested = agents_chat_jsonrpc_requested_version( $request );
		return rest_ensure_response(
			agents_chat_jsonrpc_error_frame(
				$rpc_id,
				AGENTS_CHAT_JSONRPC_ERR_VERSION_NOT_SUPPORTED,
				sprintf( 'A2A protocol version "%s" is not supported. Send A2A-Version: %s.', $requested, AGENTS_A2A_PROTOCOL_VERSION ),
				array(
					array(
						'@type'    => 'type.googleapis.com/google.rpc.ErrorInfo',
						'reason'   => 'VERSION_NOT_SUPPORTED',
						'domain'   => 'a2a-protocol.org',
						'metadata' => array(
							'requestedVersion'  => $requested,
							'supportedVersions' => AGENTS_A2A_PROTOCOL_VERSION,
						),
					),
				)
			)
		);
	}

	$v1        = AGENTS_A2A_PROTOCOL_VERSION === $version;
	$scope     = agents_chat_jsonrpc_request_scope( $request );
	$operation = agents_chat_jsonrpc_operation( $method, $version );

	if ( 'list' === $operation ) {
		return rest_ensure_response( agents_chat_jsonrpc_list_tasks( $rpc_id, array_key_exists( 'params', $body ) ? $body['params'] : array(), $scope, $version ) );
	}

	if ( in_array( $operation, array( 'get', 'cancel', 'subscribe' ), true ) ) {
		$task_id = $params['id'] ?? null;
		if ( ! is_string( $task_id ) || ! WP_Agent_Chat_Run_Control::is_valid_run_id( $task_id ) ) {
			return rest_ensure_response( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS, 'params.id must be a valid task id.' ) );
		}
		if ( 'cancel' === $operation ) {
			$task = agents_a2a_cancel_task( $task_id, $scope );
			if ( is_wp_error( $task ) ) {
				return rest_ensure_response( agents_chat_jsonrpc_wp_error_frame( $rpc_id, $task ) );
			}
			return rest_ensure_response( agents_chat_jsonrpc_success_frame( $rpc_id, agents_a2a_v1_task( $task ) ) );
		}
		$task = agents_a2a_get_task( $task_id, $scope );
		if ( null === $task ) {
			return rest_ensure_response( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_TASK_NOT_FOUND, 'Task not found.' ) );
		}
		if ( 'subscribe' === $operation ) {
			if ( agents_a2a_is_terminal_state( $task['status']['state'] ) ) {
				return rest_ensure_response( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_UNSUPPORTED_OPERATION, 'The task is in a terminal state; use GetTask.' ) );
			}
			$send = agents_chat_jsonrpc_stream_sender( $rpc_id, $write ?? agents_chat_jsonrpc_stream_writer(), $version );
			$send( $task );
			agents_a2a_stream_status( $task['id'], $task['contextId'], $task, $scope, $send );
			return null;
		}
		$history_length = $params['historyLength'] ?? null;
		if ( null !== $history_length && ( ! is_int( $history_length ) || $history_length < 0 ) ) {
			return rest_ensure_response( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS, 'params.historyLength must be a non-negative integer.' ) );
		}
		if ( isset( $task['history'] ) && null !== $history_length ) {
			$task['history'] = 0 === $history_length ? array() : array_slice( $task['history'], -$history_length );
		}
		if ( $v1 ) {
			if ( array() === ( $task['history'] ?? null ) ) {
				unset( $task['history'] ); // historyLength 0 omits history (spec §3.2.4).
			}
			return rest_ensure_response( agents_chat_jsonrpc_success_frame( $rpc_id, agents_a2a_v1_task( $task ) ) );
		}
		// Legacy A2A 0.3 tasks/get keeps the terminal frame filter. Remove with the 0.3 path.
		return rest_ensure_response( agents_chat_jsonrpc_result_frame( $rpc_id, $task ) );
	}

	if ( 'send' !== $operation && 'stream' !== $operation ) {
		return rest_ensure_response( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_METHOD_NOT_FOUND, sprintf( 'Unknown JSON-RPC method "%s".', $method ) ) );
	}

	$input = agents_chat_jsonrpc_request_input( $request );
	if ( $v1 && ! is_wp_error( $input ) ) {
		$input = agents_chat_jsonrpc_task_reference( $input, $params, $scope );
	}
	if ( ! is_wp_error( $input ) && isset( $input['question_id'] ) ) {
		$result = agents_chat_jsonrpc_queue_answer( $input, $scope );
		if ( is_wp_error( $result ) ) {
			return rest_ensure_response( agents_chat_jsonrpc_wp_error_frame( $rpc_id, $result, AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS ) );
		}
		if ( 'stream' === $operation ) {
			$send = agents_chat_jsonrpc_stream_sender( $rpc_id, $write ?? agents_chat_jsonrpc_stream_writer(), $version );
			$send( $result );
			$snapshot = agents_a2a_get_task( $result['id'], $scope );
			if ( null !== $snapshot ) {
				agents_a2a_stream_status( $snapshot['id'], $snapshot['contextId'], $snapshot, $scope, $send );
			}
			return null;
		}
		return new \WP_REST_Response( agents_chat_jsonrpc_result_frame( $rpc_id, $result, array(), $version ), 202 );
	}
	if ( ! is_wp_error( $input ) ) {
		$input = agents_a2a_prepare_turn( $input );
	}
	if ( is_wp_error( $input ) ) {
		return rest_ensure_response( agents_chat_jsonrpc_wp_error_frame( $rpc_id, $input, AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS ) );
	}

	if ( 'stream' === $operation ) {
		if ( null === $write ) {
			agents_chat_jsonrpc_stream( $rpc_id, $input, $version );
		} else {
			agents_chat_jsonrpc_stream_turn( $rpc_id, $input, $write, $version );
		}
		return null;
	}

	$output = agents_chat_jsonrpc_run_sync( $input );
	if ( is_wp_error( $output ) ) {
		$frame = agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INTERNAL, $output->get_error_message() );
		return 'agents_chat_run_session_busy' === $output->get_error_code() ? new \WP_REST_Response( $frame, 409 ) : rest_ensure_response( $frame );
	}

	$frame = agents_chat_jsonrpc_result_frame( $rpc_id, agents_chat_jsonrpc_task_from_output( $output, $input ), $output, $version );
	return true === ( $output['queued'] ?? false ) ? new \WP_REST_Response( $frame, 202 ) : rest_ensure_response( $frame );
}

/**
 * Resolve an A2A 1.0 `message.taskId` reference (spec §3.4.3).
 *
 * The referenced task must exist for this principal and agent, match any
 * `message.contextId`, and not be terminal. Interactive questions route to
 * the existing run; other messages continue the context as a new task.
 *
 * @param array<string,mixed> $input  Canonical chat input.
 * @param array<mixed>        $params SendMessageRequest params.
 * @param array<string,mixed> $scope  Canonical request scope.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_jsonrpc_task_reference( array $input, array $params, array $scope ) {
	$message = is_array( $params['message'] ?? null ) ? $params['message'] : array();
	$task_id = $message['taskId'] ?? null;
	if ( null === $task_id || '' === $task_id ) {
		return $input;
	}

	$task = is_string( $task_id ) && WP_Agent_Chat_Run_Control::is_valid_run_id( $task_id ) ? agents_a2a_get_task( $task_id, $scope ) : null;
	if ( null === $task ) {
		return new \WP_Error( 'agents_a2a_task_not_found', 'Task not found.' );
	}
	$context_id = agents_chat_optional_string( $input['session_id'] ?? null );
	if ( null !== $context_id && $context_id !== $task['contextId'] ) {
		return new \WP_Error( 'agents_chat_jsonrpc_invalid_params', 'message.contextId does not match the referenced task.' );
	}
	$input['session_id'] = $task['contextId'];
	$metadata            = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
	$answer_to           = $metadata['answer_to'] ?? null;
	$status_metadata     = (array) ( $task['status']['message']['metadata'] ?? array() );
	$approval_pending    = 'input-required' === $task['status']['state'] && ! isset( $status_metadata['input_required'] );
	foreach ( $approval_pending && null === $answer_to ? array() : array_reverse( $task['history'] ?? array() ) as $item ) {
		$details  = (array) ( $item['metadata'] ?? array() );
		$question = $details['input_required'] ?? null;
		if ( ! is_array( $question ) ) {
			continue;
		}
		if ( 'open' !== $question['state'] || ( null !== $answer_to && $answer_to !== $item['messageId'] ) ) {
			return WP_Agent_Chat_Run_Control::question_closed();
		}
		$input['run_id']      = $task['id'];
		$input['question_id'] = $item['messageId'];
		return $input;
	}
	if ( null !== $answer_to ) {
		return WP_Agent_Chat_Run_Control::question_closed();
	}
	if ( agents_a2a_is_terminal_state( $task['status']['state'] ) ) {
		return new \WP_Error( 'agents_a2a_task_terminal', 'The referenced task is in a terminal state and cannot accept further messages.' );
	}

	return $input;
}

/**
 * Queue an answer using the same permission and storage path as the ability.
 *
 * @param array<string,mixed> $input Canonical chat input.
 * @param array<string,mixed> $scope Canonical request scope.
 * @return array{kind:string,id:string,contextId:string,status:array{state:string,timestamp:string,message?:array<string,mixed>},history?:list<array<string,mixed>>}|\WP_Error
 */
function agents_chat_jsonrpc_queue_answer( array $input, array $scope ): array|\WP_Error {
	$context = agents_a2a_run_context( $input, true );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	$input['principal']     = $context['principal'];
	$input['session_owner'] = $context['owner'];
	if ( ! agents_chat_run_enqueue_permission( $input ) ) {
		return new \WP_Error( 'agents_chat_queue_forbidden', 'You are not allowed to answer in this conversation.', array( 'status' => 403 ) );
	}
	$result = agents_queue_chat_message( $input );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$run_id = \AgentsAPI\AI\agents_api_scalar_to_string( $input['run_id'] );
	return agents_a2a_get_task( $run_id, $scope ) ?? agents_chat_jsonrpc_task( $run_id, \AgentsAPI\AI\agents_api_scalar_to_string( $input['session_id'] ), 'working' );
}

/**
 * Wrap the shared ListTasks result without the turn response filter.
 *
 * @param string|int|null     $rpc_id  JSON-RPC request id.
 * @param mixed               $params  Decoded params.
 * @param array<string,mixed> $scope   Canonical request scope.
 * @param string              $version Negotiated A2A version.
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_list_tasks( $rpc_id, mixed $params, array $scope, string $version = AGENTS_A2A_LEGACY_PROTOCOL_VERSION ): array {
	$result = agents_a2a_list_tasks_from_params( $params, $scope, $version );
	if ( is_wp_error( $result ) ) {
		if ( 'agents_a2a_list_tasks_invalid_params' === $result->get_error_code() ) {
			return agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS, $result->get_error_message() );
		}
		return agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INTERNAL, 'Could not list conversation tasks.' );
	}
	if ( AGENTS_A2A_PROTOCOL_VERSION === $version && is_array( $result['tasks'] ?? null ) ) {
		$result['tasks'] = array_map(
			static fn( $task ): array => agents_a2a_v1_task( \AgentsAPI\AI\agents_api_string_keyed_array( is_array( $task ) ? $task : array() ) ),
			array_values( $result['tasks'] )
		);
	}
	return agents_chat_jsonrpc_success_frame( $rpc_id, $result );
}

/**
 * Build and cache the canonical JSON-RPC input for one REST request.
 *
 * Permission and dispatch must observe one filtered input so stateful host
 * filters cannot authorize one context and execute another.
 *
 * @param \WP_REST_Request $request REST request.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_jsonrpc_request_input( \WP_REST_Request $request ) {
	/** @var \WeakMap<\WP_REST_Request,array<string,mixed>|\WP_Error>|null $cache */
	static $cache = null;
	$cache      ??= new \WeakMap();
	if ( $cache->offsetExists( $request ) ) {
		$cached = $cache[ $request ];
		if ( is_array( $cached ) ) {
			return \AgentsAPI\AI\agents_api_string_keyed_array( $cached );
		}
		if ( is_wp_error( $cached ) ) {
			return $cached;
		}
		return new \WP_Error( 'agents_chat_jsonrpc_invalid_params', 'The cached JSON-RPC chat input is invalid.' );
	}

	$scope  = agents_chat_jsonrpc_request_scope( $request );
	$agent  = $scope['agent'];
	$body   = (array) $request->get_json_params();
	$params = isset( $body['params'] ) && is_array( $body['params'] ) ? $body['params'] : array();
	if ( AGENTS_A2A_PROTOCOL_VERSION === agents_chat_jsonrpc_protocol_version( $request ) ) {
		$params = agents_a2a_v1_send_params( $params );
	}
	$input = agents_chat_jsonrpc_input_from_params( $params, $agent, $body );
	if ( is_array( $input ) ) {
		$input['workspace_id'] = $scope['workspace_id'];
		$input['client_id']    = $scope['client_id'];
	}

	$cache[ $request ] = $input;
	return $input;
}

/**
 * Run one synchronous agents/chat turn.
 *
 * @param array<string,mixed> $input Canonical agents/chat input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_jsonrpc_run_sync( array $input ) {
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( AGENTS_CHAT_ABILITY ) : null;
	if ( ! $ability ) {
		return new \WP_Error( 'agents_chat_jsonrpc_ability_unavailable', 'The agents/chat ability is not available.' );
	}

	$result = $ability->execute( $input );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return \AgentsAPI\AI\agents_api_string_keyed_array( is_array( $result ) ? $result : array() );
}

/**
 * Open the SSE response and return a writer for JSON-RPC frames.
 *
 * @return callable(array<string,mixed>):void
 */
function agents_chat_jsonrpc_stream_writer(): callable {
	\AgentsAPI\AI\agents_api_open_sse_response();
	// A turn outlives its connection: a client that drops off resumes it with SubscribeToTask or GetTask.
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 660 );
	}
	return __NAMESPACE__ . '\\agents_chat_jsonrpc_write_sse_frame';
}

/**
 * Write one JSON-RPC frame as an SSE event; a queued turn answers 202.
 *
 * @param array<string,mixed> $frame JSON-RPC frame.
 */
function agents_chat_jsonrpc_write_sse_frame( array $frame ): void {
	$result   = is_array( $frame['result'] ?? null ) ? $frame['result'] : array();
	$task     = is_array( $result['task'] ?? null ) ? $result['task'] : $result;
	$metadata = is_array( $task['metadata'] ?? null ) ? $task['metadata'] : array();
	if ( true === ( $metadata['queued'] ?? false ) && ! headers_sent() ) {
		status_header( 202 );
	}
	\AgentsAPI\AI\agents_api_emit_sse_json_frame( $frame );
}

/**
 * Stream one prepared turn directly to the HTTP response.
 *
 * @param string|int|null     $rpc_id  JSON-RPC request id.
 * @param array<string,mixed> $input   Prepared chat input.
 * @param string              $version Negotiated A2A version.
 */
function agents_chat_jsonrpc_stream( $rpc_id, array $input, string $version = AGENTS_A2A_LEGACY_PROTOCOL_VERSION ): void {
	agents_chat_jsonrpc_stream_turn( $rpc_id, $input, agents_chat_jsonrpc_stream_writer(), $version );
}

/**
 * Build a stream result sender that projects legacy-shaped results for the negotiated version.
 *
 * A 1.0 stream delivers the reply as an artifact: when no chunk was streamed,
 * the completed status's reply is sent as one artifactUpdate before the status.
 *
 * @param string|int|null                    $rpc_id  JSON-RPC request id.
 * @param callable(array<string,mixed>):void $write   Frame writer.
 * @param string                             $version Negotiated A2A version.
 * @return \Closure(array<string,mixed>):void
 */
function agents_chat_jsonrpc_stream_sender( $rpc_id, callable $write, string $version ): \Closure {
	$has_artifact = false;
	return static function ( array $result ) use ( $rpc_id, $write, $version, &$has_artifact ): void {
		if ( AGENTS_A2A_PROTOCOL_VERSION !== $version ) {
			$write( agents_chat_jsonrpc_success_frame( $rpc_id, $result ) );
			return;
		}
		$kind = $result['kind'] ?? null;
		if ( 'artifact-update' === $kind ) {
			$has_artifact = true;
		} elseif ( 'status-update' === $kind ) {
			$status   = is_array( $result['status'] ?? null ) ? $result['status'] : array();
			$artifact = agents_a2a_reply_artifact( \AgentsAPI\AI\agents_api_scalar_to_string( $result['taskId'] ?? null ), $status );
			if ( null !== $artifact ) {
				if ( ! $has_artifact ) {
					$write( agents_chat_jsonrpc_success_frame( $rpc_id, agents_a2a_v1_stream_response( array(
						'kind'      => 'artifact-update',
						'taskId'    => $result['taskId'] ?? '',
						'contextId' => $result['contextId'] ?? '',
						'artifact'  => $artifact,
						'append'    => false,
						'lastChunk' => true,
					) ) ) );
					$has_artifact = true;
				}
				unset( $status['message'] );
				$result['status'] = $status;
			}
		}
		$write( agents_chat_jsonrpc_success_frame( $rpc_id, agents_a2a_v1_stream_response( $result ) ) );
	};
}

/**
 * Run one turn, emitting JSON-RPC frames for the SSE writer.
 *
 * @param string|int|null                  $rpc_id  JSON-RPC request id.
 * @param array<string,mixed>             $input   Prepared chat input.
 * @param callable(array<string,mixed>):void $write   Frame writer.
 * @param string                           $version Negotiated A2A version.
 */
function agents_chat_jsonrpc_stream_turn( $rpc_id, array $input, callable $write, string $version = AGENTS_A2A_LEGACY_PROTOCOL_VERSION ): void {
	$task_id                    = agents_chat_optional_string( $input['run_id'] ?? null ) ?? WP_Agent_Chat_Run_Control::generate_run_id();
	$context_id                 = agents_chat_optional_string( $input['session_id'] ?? null );
	$input['run_id']            = $task_id;
	$input['token_streaming'] ??= true;
	$send                       = agents_chat_jsonrpc_stream_sender( $rpc_id, $write, $version );
	// Hold back one chunk so the last artifact part can carry lastChunk.
	$stream   = new class() {
		public bool $started          = false;
		public ?string $pending_chunk = null;
		/** @var string[] */
		public array $buffer = array();
	};
	$append   = false;
	$artifact = static function ( string $text, bool $last ) use ( $task_id, &$context_id, &$append, $send ): void {
		$send( array(
			'kind'      => 'artifact-update',
			'taskId'    => $task_id,
			'contextId' => $context_id,
			'artifact'  => array(
				'artifactId' => $task_id . '-reply',
				'parts'      => array(
					array(
						'kind' => 'text',
						'text' => $text,
					),
				),
			),
			'append'    => $append,
			'lastChunk' => $last,
		) );
		$append = true;
	};
	$emit     = static function ( array $delta ) use ( $stream, $artifact ): void {
		if ( 'content' !== ( $delta['type'] ?? null ) || ! is_string( $delta['text'] ?? null ) || '' === $delta['text'] ) {
			return;
		}
		if ( ! $stream->started ) {
			$stream->buffer[] = $delta['text'];
			return;
		}
		if ( null !== $stream->pending_chunk ) {
			$artifact( $stream->pending_chunk, false );
		}
		$stream->pending_chunk = $delta['text'];
	};

	$context = agents_a2a_run_context( $input, true );
	$routing = is_wp_error( $context ) ? $context : agents_chat_routing_context( $input, $context );
	$handler = null === $routing ? apply_filters( 'wp_agent_chat_stream_handler', null, $input ) : null;
	try {
		$output = is_callable( $handler )
			? agents_chat_run_claimed(
				$input,
				static function ( array $claimed ) use ( $handler, $emit, $send, $task_id, $context_id, $stream ) {
					if ( null !== $context_id ) {
						$send( agents_chat_jsonrpc_task( $task_id, $context_id, 'working' ) );
						$stream->started = true;
					}
					return $handler( $claimed, $emit );
				},
				$context
			)
			: agents_chat_jsonrpc_run_sync( $input );
	} catch ( \Throwable $error ) {
		unset( $error );
		$output = new \WP_Error( 'agents_a2a_runtime_failed', 'The chat runtime failed.' );
	}
	if ( is_wp_error( $output ) && ! $stream->started ) {
		$write( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INTERNAL, $output->get_error_message() ) );
		return;
	}
	if ( is_array( $output ) && true === ( $output['queued'] ?? false ) ) {
		$write( agents_chat_jsonrpc_result_frame( $rpc_id, agents_chat_jsonrpc_task_from_output( $output, $input ), $output, $version ) );
		return;
	}
	$task       = is_wp_error( $output )
		? agents_chat_jsonrpc_task( $task_id, $context_id ?? $task_id, 'failed' )
		: agents_chat_jsonrpc_task_from_output( $output, $input );
	$context_id = $task['contextId'];
	if ( is_wp_error( $output ) && '' !== $output->get_error_message() ) {
		$task['status']['message'] = agents_chat_jsonrpc_agent_message( $output->get_error_message(), $task_id, $context_id, $task_id . '-status' );
	}
	if ( ! $stream->started ) {
		$send( agents_chat_jsonrpc_task( $task_id, $context_id, 'submitted' ) );
		$stream->started = true;
		foreach ( $stream->buffer as $text ) {
			$emit( array(
				'type' => 'content',
				'text' => $text,
			) );
		}
	}
	if ( null !== $stream->pending_chunk ) {
		$artifact( $stream->pending_chunk, true );
	}
	agents_a2a_stream_status( $task_id, $context_id, $task, $input, $send, is_wp_error( $output ) ? array() : agents_chat_jsonrpc_routing_metadata( $output ) );
}

/**
 * Build canonical agents/chat input from JSON-RPC MessageSendParams.
 *
 * @param array<mixed> $params JSON-RPC params (MessageSendParams).
 * @param string       $agent  Agent slug from the URL.
 * @param array<mixed> $body   Full JSON-RPC request body.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_jsonrpc_input_from_params( array $params, string $agent, array $body = array() ) {
	if ( '' === $agent ) {
		return new \WP_Error( 'agents_chat_jsonrpc_invalid_params', 'A non-empty agent id is required.' );
	}

	$message        = isset( $params['message'] ) && is_array( $params['message'] ) ? $params['message'] : array();
	$text           = agents_chat_jsonrpc_extract_text( $message );
	$input_messages = agents_chat_jsonrpc_input_messages( $message );
	if ( is_wp_error( $input_messages ) ) {
		return $input_messages;
	}

	$session_id = array_key_exists( 'contextId', $message ) ? $message['contextId'] : '';
	if ( array_key_exists( 'contextId', $message ) && ( ! is_string( $session_id ) || ! preg_match( '/^[A-Za-z0-9_.:-]{1,128}$/D', $session_id ) || str_starts_with( $session_id, 'pending:' ) ) ) {
		return new \WP_Error( 'agents_chat_jsonrpc_invalid_params', 'message.contextId must be a non-empty identifier of at most 128 letters, digits, underscores, dots, colons, or hyphens.' );
	}
	$run_id = \AgentsAPI\AI\agents_api_scalar_to_string( $params['id'] ?? null );
	if ( '' !== $run_id && ! WP_Agent_Chat_Run_Control::is_valid_run_id( $run_id ) ) {
		return new \WP_Error(
			'agents_chat_jsonrpc_invalid_params',
			sprintf( 'params.id must be at most %d characters of letters, digits, "_", ".", ":" or "-".', WP_Agent_Chat_Run_Control::MAX_RUN_ID_LENGTH )
		);
	}

	$client_context = agents_chat_strip_runtime_tool_declaration_fields( agents_chat_jsonrpc_client_context( $message ) );
	// The transport is a server fact; the client app (studio, editor, ...) is the caller's.
	$client_name                   = \AgentsAPI\AI\agents_api_scalar_to_string( $client_context['client_name'] ?? null );
	$client_context['source']      = 'jsonrpc';
	$client_context['client_name'] = '' !== trim( $client_name ) ? $client_name : 'jsonrpc-chat';
	if ( isset( $params['metadata'] ) && is_array( $params['metadata'] ) ) {
		$client_context['metadata'] = $params['metadata'];
	}

	$input = array(
		'agent'          => $agent,
		'message'        => $text,
		'history'        => agents_chat_jsonrpc_history( $message ),
		'session_id'     => '' !== $session_id ? $session_id : null,
		'run_id'         => '' !== $run_id ? $run_id : null,
		'attachments'    => agents_chat_jsonrpc_attachments( $message ),
		'client_context' => $client_context,
	);
	if ( array() !== $input_messages ) {
		$input['input_messages'] = $input_messages;
	}
	if ( ! agents_chat_turn_has_content( $input ) ) {
		return new \WP_Error( 'agents_chat_jsonrpc_invalid_params', 'params.message must contain non-empty text, valid files, or paired tool call/results.' );
	}
	$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
	if ( array_key_exists( 'mentions', $metadata ) ) {
		$input['mentions'] = agents_chat_mentions( $metadata['mentions'] );
	}

	if ( array_key_exists( 'tokenStreaming', $body ) ) {
		$input['token_streaming'] = (bool) $body['tokenStreaming'];
	}

	/**
	 * Filter the canonical agents/chat input built by the JSON-RPC adapter.
	 *
	 * @param array<string,mixed> $input  Canonical agents/chat input.
	 * @param array<mixed>        $params JSON-RPC params.
	 * @param string              $agent  Agent slug.
	 * @param array<mixed>        $body   Full JSON-RPC request body.
	 */
	/** @var mixed $filtered Hosts may return invalid values from this filter. */
	$filtered = apply_filters( 'agents_chat_jsonrpc_input', $input, $params, $agent, $body );

	if ( ! is_array( $filtered ) ) {
		return $input;
	}

	$input = \AgentsAPI\AI\agents_api_string_keyed_array( $filtered );
	if ( is_array( $input['client_context'] ?? null ) ) {
		$input['client_context'] = agents_chat_strip_runtime_tool_declaration_fields( \AgentsAPI\AI\agents_api_string_keyed_array( $input['client_context'] ) );
	}

	$filtered_run_id = \AgentsAPI\AI\agents_api_scalar_to_string( $input['run_id'] ?? null );
	if ( '' !== $filtered_run_id && ! WP_Agent_Chat_Run_Control::is_valid_run_id( $filtered_run_id ) ) {
		return new \WP_Error( 'agents_chat_jsonrpc_invalid_params', 'The filtered run_id is invalid.' );
	}

	return $input;
}

/**
 * Map paired A2A tool call/result data parts to canonical inbound messages.
 *
 * @param array<mixed> $message JSON-RPC Message.
 * @return array<int,array<string,mixed>>|\WP_Error
 */
function agents_chat_jsonrpc_input_messages( array $message ) {
	$parts   = is_array( $message['parts'] ?? null ) ? $message['parts'] : array();
	$calls   = array();
	$results = array();
	foreach ( $parts as $part ) {
		$data = is_array( $part ) && 'data' === ( $part['kind'] ?? $part['type'] ?? null ) && is_array( $part['data'] ?? null ) ? $part['data'] : array();
		$id   = \AgentsAPI\AI\agents_api_scalar_to_string( $data['toolCallId'] ?? null );
		if ( '' === $id ) {
			continue;
		}
		if ( array_key_exists( 'result', $data ) ) {
			if ( isset( $results[ $id ] ) ) {
				return new \WP_Error( 'agents_chat_jsonrpc_duplicate_tool_result', 'Inbound tool results must have unique toolCallId values.', array( 'status' => 400 ) );
			}
			$results[ $id ] = $data;
		} else {
			if ( isset( $calls[ $id ] ) ) {
				return new \WP_Error( 'agents_chat_jsonrpc_duplicate_tool_call', 'Inbound tool calls must have unique toolCallId values.', array( 'status' => 400 ) );
			}
			$calls[ $id ] = $data;
		}
	}

	if ( array() === $calls && array() === $results ) {
		return array();
	}
	if ( array_diff_key( $calls, $results ) || array_diff_key( $results, $calls ) ) {
		return new \WP_Error( 'agents_chat_jsonrpc_tool_call_mismatch', 'Every inbound tool call must have one matching result.', array( 'status' => 400 ) );
	}

	$messages = array();
	foreach ( $calls as $id => $call ) {
		$tool_name  = \AgentsAPI\AI\agents_api_scalar_to_string( $call['toolId'] ?? null );
		$parameters = is_array( $call['arguments'] ?? null ) ? $call['arguments'] : array();
		if ( '' === $tool_name ) {
			return new \WP_Error( 'agents_chat_jsonrpc_invalid_tool_call', 'Inbound tool calls require toolId.', array( 'status' => 400 ) );
		}
		$result_tool_name = \AgentsAPI\AI\agents_api_scalar_to_string( $results[ $id ]['toolId'] ?? null );
		if ( '' !== $result_tool_name && $result_tool_name !== $tool_name ) {
			return new \WP_Error( 'agents_chat_jsonrpc_tool_name_mismatch', 'Inbound tool call and result toolId values must match.', array( 'status' => 400 ) );
		}
		$messages[]  = \AgentsAPI\AI\WP_Agent_Message::toolCall( '', $tool_name, $parameters, 0, array( 'tool_call_id' => $id ) );
		$result_json = wp_json_encode( $results[ $id ]['result'] );
		$messages[]  = \AgentsAPI\AI\WP_Agent_Message::toolResult(
			false === $result_json ? '' : $result_json,
			$tool_name,
			array( 'result' => $results[ $id ]['result'] ),
			array( 'tool_call_id' => $id )
		);
	}

	return $messages;
}

/**
 * Map client-supplied text backscroll into canonical stateless chat history.
 *
 * @param array<mixed> $message JSON-RPC Message.
 * @return array<int,array{role:string,content:string}>
 */
function agents_chat_jsonrpc_history( array $message ): array {
	$parts   = is_array( $message['parts'] ?? null ) ? $message['parts'] : array();
	$history = array();
	$roles   = array(
		'user'  => 'user',
		'agent' => 'assistant',
	);

	foreach ( $parts as $part ) {
		if ( ! is_array( $part ) || 'data' !== ( $part['kind'] ?? $part['type'] ?? null ) || ! is_array( $part['data'] ?? null ) ) {
			continue;
		}

		$role    = is_string( $part['data']['role'] ?? null ) ? $part['data']['role'] : '';
		$content = is_string( $part['data']['text'] ?? null ) ? $part['data']['text'] : '';
		if ( ! isset( $roles[ $role ] ) || '' === trim( $content ) ) {
			continue;
		}

		$history[] = array(
			'role'    => $roles[ $role ],
			'content' => $content,
		);
	}

	return $history;
}

/**
 * Extract client context from the A2A client-context extension in message metadata.
 *
 * @param array<mixed> $message JSON-RPC Message.
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_client_context( array $message ): array {
	$metadata = isset( $message['metadata'] ) && is_array( $message['metadata'] ) ? $message['metadata'] : array();
	$context  = $metadata[ AGENTS_A2A_CLIENT_CONTEXT_EXTENSION ] ?? null;
	if ( ! is_array( $context ) ) {
		return array();
	}

	$context = \AgentsAPI\AI\agents_api_string_keyed_array( $context );
	$client  = is_array( $context['client'] ?? null ) ? $context['client'] : array();
	unset( $context['client'] );
	foreach ( array( 'name', 'label', 'version' ) as $field ) {
		$value = \AgentsAPI\AI\agents_api_scalar_to_string( $client[ $field ] ?? null );
		if ( '' !== trim( $value ) ) {
			$context[ 'client_' . $field ] = $value;
		}
	}

	return $context;
}

/**
 * Map canonical agents/chat output onto an A2A Task.
 *
 * @param array<string,mixed> $output Canonical output.
 * @param array<string,mixed> $input Prepared turn.
 * @return array{kind:string,id:string,contextId:string,status:array{state:string,timestamp:string,message?:array<string,mixed>},history?:list<array<string,mixed>>,metadata?:array<string,mixed>}
 */
function agents_chat_jsonrpc_task_from_output( array $output, array $input = array() ): array {
	$run_id     = agents_chat_optional_string( $input['run_id'] ?? $output['run_id'] ?? null ) ?? WP_Agent_Chat_Run_Control::generate_run_id();
	$context_id = agents_chat_optional_string( isset( $output['message_session_id'] ) ? ( $output['session_id'] ?? null ) : ( $input['session_id'] ?? $output['session_id'] ?? null ) ) ?? $run_id;
	$outcome    = \AgentsAPI\AI\WP_Agent_Run_Outcome::normalize( $output['run_outcome'] ?? null, $output );
	$state      = 'incomplete' === $outcome['status'] ? 'input-required' : agents_a2a_state( \AgentsAPI\AI\WP_Agent_Run_Outcome::run_control_status( $output ) );
	$task       = agents_chat_jsonrpc_task( $run_id, $context_id, ( $output['queued'] ?? false ) === true ? 'submitted' : $state );
	$read_owner = agents_a2a_shared_task_owner( $input );
	if ( null !== $read_owner( $context_id ) ) {
		$task['metadata'] = agents_a2a_working_metadata( agents_conversation_session_working_agents( $context_id, $input ) );
	}
	$reply = \AgentsAPI\AI\agents_api_scalar_to_string( $output['reply'] ?? null );
	if ( '' !== $reply ) {
		$task['status']['message'] = agents_chat_jsonrpc_agent_message( $reply, $run_id, $context_id );
	}
	return $task;
}

/** @return array{kind:string,id:string,contextId:string,status:array{state:string,timestamp:string,message?:array<string,mixed>},history?:list<array<string,mixed>>} */
function agents_chat_jsonrpc_task( string $run_id, string $context_id, string $state ): array {
	return array(
		'kind'      => 'task',
		'id'        => $run_id,
		'contextId' => $context_id,
		'status'    => array(
			'state'     => $state,
			'timestamp' => gmdate( DATE_ATOM ),
		),
	);
}

/** @return array<string,mixed> */
function agents_chat_jsonrpc_agent_message( string $text, string $run_id, string $context_id, string $message_id = '' ): array {
	return array(
		'kind'      => 'message',
		'role'      => 'agent',
		'parts'     => array(
			array(
				'kind' => 'text',
				'text' => $text,
			),
		),
		'messageId' => '' !== $message_id ? $message_id : $run_id . '-message',
		'taskId'    => $run_id,
		'contextId' => $context_id,
	);
}

/**
 * Task metadata saying who answered a routed message; empty when it wasn't routed.
 *
 * @param array<string,mixed> $output Canonical agents/chat output.
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_routing_metadata( array $output ): array {
	if ( ! isset( $output['responders'] ) ) {
		return array();
	}
	return array(
		'responders'       => $output['responders'],
		'message_appended' => $output['message_appended'] ?? false,
	) + array_filter(
		array(
			'queued'             => true === ( $output['queued'] ?? false ),
			'paused'             => true === ( $output['paused'] ?? false ),
			'message_session_id' => $output['message_session_id'] ?? null,
		)
	);
}

/**
 * Wrap a send result in a JSON-RPC success frame.
 *
 * A2A 1.0 wraps the Task as `{"task": Task}` (SendMessageResponse / StreamResponse);
 * legacy A2A 0.3 returns the Task itself.
 *
 * @param string|int|null     $rpc_id  JSON-RPC request id.
 * @param array<string,mixed> $task    Task object (internal 0.3 shape).
 * @param array<string,mixed> $output  Original canonical agents/chat output.
 * @param string              $version Negotiated A2A version.
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_result_frame( $rpc_id, array $task, array $output = array(), string $version = AGENTS_A2A_LEGACY_PROTOCOL_VERSION ): array {
	$routing = agents_chat_jsonrpc_routing_metadata( $output );
	if ( array() !== $routing ) {
		$task['metadata'] = $routing + ( is_array( $task['metadata'] ?? null ) ? $task['metadata'] : array() );
	}
	if ( AGENTS_A2A_PROTOCOL_VERSION === $version ) {
		$task  = agents_a2a_v1_task( $task );
		$frame = agents_chat_jsonrpc_success_frame( $rpc_id, array( 'task' => $task ) );
	} else {
		$frame = agents_chat_jsonrpc_success_frame( $rpc_id, $task );
	}

	/**
	 * Filters the complete terminal JSON-RPC frame.
	 *
	 * Hosts can preserve an established A2A envelope by projecting canonical
	 * output metadata without replacing input mapping, execution, or streaming.
	 * Invalid filter values retain the canonical default frame.
	 *
	 * @param array<string,mixed> $frame   Default terminal frame.
	 * @param array<string,mixed> $task    Default Task projection for the negotiated version.
	 * @param array<string,mixed> $output  Original canonical agents/chat output.
	 * @param string|int|null     $rpc_id  JSON-RPC request id.
	 * @param string              $version Negotiated A2A version (`1.0`, or `0.3` for header-less requests).
	 */
	/** @var mixed $filtered Hosts may return invalid values from this filter. */
	$filtered = apply_filters( 'agents_chat_jsonrpc_terminal_frame', $frame, $task, $output, $rpc_id, $version );

	return is_array( $filtered ) ? \AgentsAPI\AI\agents_api_string_keyed_array( $filtered ) : $frame;
}

/**
 * Build a JSON-RPC success frame.
 *
 * @param string|int|null $rpc_id JSON-RPC request id.
 * @param array<mixed>    $result Result object.
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_success_frame( $rpc_id, array $result ): array {
	return array(
		'jsonrpc' => AGENTS_CHAT_JSONRPC_VERSION,
		'id'      => $rpc_id,
		'result'  => $result,
	);
}

/**
 * Build a JSON-RPC error frame.
 *
 * @param string|int|null                $rpc_id  JSON-RPC request id.
 * @param int                            $code    JSON-RPC error code.
 * @param string                         $message Human-readable error message.
 * @param list<array<string,mixed>>|null $data    Optional error details (spec §9.5).
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_error_frame( $rpc_id, int $code, string $message, ?array $data = null ): array {
	$error = array(
		'code'    => $code,
		'message' => $message,
	);
	if ( null !== $data ) {
		$error['data'] = $data;
	}
	return array(
		'jsonrpc' => AGENTS_CHAT_JSONRPC_VERSION,
		'id'      => $rpc_id,
		'error'   => $error,
	);
}

/**
 * Map a WP_Error to a JSON-RPC error frame, using the A2A error code for A2A task errors.
 *
 * @param string|int|null $rpc_id        JSON-RPC request id.
 * @param \WP_Error       $error         Error.
 * @param int             $fallback_code Code used for other errors.
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_wp_error_frame( $rpc_id, \WP_Error $error, int $fallback_code = AGENTS_CHAT_JSONRPC_ERR_INTERNAL ): array {
	$code = match ( $error->get_error_code() ) {
		'agents_a2a_task_not_found' => AGENTS_CHAT_JSONRPC_ERR_TASK_NOT_FOUND,
		'agents_a2a_task_not_cancelable' => AGENTS_CHAT_JSONRPC_ERR_TASK_NOT_CANCELABLE,
		'agents_a2a_task_terminal', 'agents_chat_question_closed' => AGENTS_CHAT_JSONRPC_ERR_UNSUPPORTED_OPERATION,
		default => $fallback_code,
	};
	return agents_chat_jsonrpc_error_frame( $rpc_id, $code, $error->get_error_message() );
}

/**
 * Extract concatenated user text from a JSON-RPC Message's text parts.
 * Parts with contentType 'context' are excluded from the visible message.
 *
 * @param array<mixed> $message JSON-RPC Message.
 * @return string
 */
function agents_chat_jsonrpc_extract_text( array $message ): string {
	$parts = isset( $message['parts'] ) && is_array( $message['parts'] ) ? $message['parts'] : array();
	$texts = array();

	foreach ( $parts as $part ) {
		if ( ! is_array( $part ) || 'text' !== ( $part['kind'] ?? $part['type'] ?? null ) ) {
			continue;
		}
		if ( 'context' === ( $part['contentType'] ?? null ) ) {
			continue;
		}
		$texts[] = \AgentsAPI\AI\agents_api_scalar_to_string( $part['text'] ?? null );
	}

	return trim( implode( '', $texts ) );
}

/**
 * Extract file parts from a JSON-RPC Message into canonical attachments.
 *
 * @param array<mixed> $message JSON-RPC Message.
 * @return array<int,array<string,mixed>>
 */
function agents_chat_jsonrpc_attachments( array $message ): array {
	$parts       = isset( $message['parts'] ) && is_array( $message['parts'] ) ? $message['parts'] : array();
	$attachments = array();

	foreach ( $parts as $part ) {
		if ( ! is_array( $part ) || 'file' !== ( $part['kind'] ?? $part['type'] ?? null ) ) {
			continue;
		}
		$file = is_array( $part['file'] ?? null ) ? $part['file'] : array();
		if ( isset( $file['uri'] ) ) {
			$attachments = array_merge( $attachments, WP_Agent_Message::url_attachments( array( array( 'uri' => $file['uri'] ) + $file ) ) );
			continue;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Validate the wire encoding; pass the original bytes through.
		if ( is_string( $file['bytes'] ?? null ) && '' !== trim( $file['bytes'] ) && false !== base64_decode( $file['bytes'], true ) ) {
			$attachments[] = array( 'bytes' => $file['bytes'] ) + array_filter( array_intersect_key( $file, array(
				'name'     => true,
				'mimeType' => true,
			) ), 'is_string' );
		}
	}

	return $attachments;
}

/**
 * Read the JSON-RPC request id, preserving string or int, defaulting to null.
 *
 * @param array<mixed> $body Decoded request body.
 * @return string|int|null
 */
function agents_chat_jsonrpc_request_id( array $body ) {
	$id = $body['id'] ?? null;
	if ( is_string( $id ) || is_int( $id ) ) {
		return $id;
	}

	return null;
}

/**
 * Request context for principal/access helpers.
 *
 * @param \WP_REST_Request $request REST request.
 * @return array{agent:string,workspace_id:mixed,client_id:mixed}
 */
function agents_chat_jsonrpc_request_scope( \WP_REST_Request $request ): array {
	return array(
		'agent'        => sanitize_title( \AgentsAPI\AI\agents_api_scalar_to_string( $request->get_url_params()['agent_id'] ?? null ) ),
		'workspace_id' => $request->get_param( 'workspace_id' ),
		'client_id'    => $request->get_param( 'client_id' ),
	);
}
