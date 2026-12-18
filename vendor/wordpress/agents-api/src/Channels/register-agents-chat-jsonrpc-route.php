<?php
/**
 * A2A 0.3 JSON-RPC chat transport.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Channels;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;

defined( 'ABSPATH' ) || exit;

const AGENTS_CHAT_JSONRPC_NAMESPACE                   = 'agents-api/v1';
const AGENTS_CHAT_JSONRPC_ROUTE                       = '/agent/(?P<agent_id>[A-Za-z0-9._-]+)';
const AGENTS_CHAT_JSONRPC_VERSION                     = '2.0';
const AGENTS_CHAT_JSONRPC_METHOD_SEND                 = 'message/send';
const AGENTS_CHAT_JSONRPC_METHOD_STREAM               = 'message/stream';
const AGENTS_CHAT_JSONRPC_METHOD_TASKS_SEND           = 'tasks/send';
const AGENTS_CHAT_JSONRPC_METHOD_TASKS_SEND_SUBSCRIBE = 'tasks/sendSubscribe';

// JSON-RPC 2.0 reserved error codes (see the spec + agenttic-client ErrorCodes).
const AGENTS_CHAT_JSONRPC_ERR_PARSE            = -32700;
const AGENTS_CHAT_JSONRPC_ERR_INVALID_REQUEST  = -32600;
const AGENTS_CHAT_JSONRPC_ERR_METHOD_NOT_FOUND = -32601;
const AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS   = -32602;
const AGENTS_CHAT_JSONRPC_ERR_INTERNAL         = -32603;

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

	$body  = (array) $request->get_json_params();
	$input = 'tasks/get' === ( $body['method'] ?? null ) ? $scope : agents_chat_jsonrpc_request_input( $request );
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
 * Dispatch a JSON-RPC chat request. Branches on the JSON-RPC method:
 * `message/send` returns a JSON Task response; `message/stream` streams SSE.
 *
 * @param \WP_REST_Request $request REST request.
 * @return \WP_REST_Response
 */
function agents_chat_jsonrpc_dispatch( \WP_REST_Request $request ): \WP_REST_Response {
	$body   = (array) $request->get_json_params();
	$rpc_id = agents_chat_jsonrpc_request_id( $body );
	$method = isset( $body['method'] ) && is_string( $body['method'] ) ? $body['method'] : '';
	$params = isset( $body['params'] ) && is_array( $body['params'] ) ? $body['params'] : array();

	if ( AGENTS_CHAT_JSONRPC_VERSION !== ( $body['jsonrpc'] ?? null ) ) {
		return rest_ensure_response(
			agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INVALID_REQUEST, 'Request must be JSON-RPC 2.0.' )
		);
	}

	if ( 'tasks/get' === $method ) {
		$task_id = $params['id'] ?? null;
		if ( ! is_string( $task_id ) || ! WP_Agent_Chat_Run_Control::is_valid_run_id( $task_id ) ) {
			return rest_ensure_response( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS, 'params.id must be a valid task id.' ) );
		}
		$history_length = $params['historyLength'] ?? null;
		if ( null !== $history_length && ( ! is_int( $history_length ) || $history_length < 0 ) ) {
			return rest_ensure_response( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS, 'params.historyLength must be a non-negative integer.' ) );
		}
		$task = agents_a2a_get_task( $task_id, agents_chat_jsonrpc_request_scope( $request ) );
		if ( isset( $task['history'] ) && null !== $history_length ) {
			$task['history'] = 0 === $history_length ? array() : array_slice( $task['history'], -$history_length );
		}
		return rest_ensure_response( null === $task
			? agents_chat_jsonrpc_error_frame( $rpc_id, -32001, 'Task not found.' )
			: agents_chat_jsonrpc_result_frame( $rpc_id, $task ) );
	}

	if ( ! agents_chat_jsonrpc_method_sends( $method ) && ! agents_chat_jsonrpc_method_streams( $method ) ) {
		return rest_ensure_response( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_METHOD_NOT_FOUND, sprintf( 'Unknown JSON-RPC method "%s".', $method ) ) );
	}

	$input = agents_chat_jsonrpc_request_input( $request );
	if ( ! is_wp_error( $input ) ) {
		$input = agents_a2a_prepare_turn( $input );
	}
	if ( is_wp_error( $input ) ) {
		return rest_ensure_response( agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INVALID_PARAMS, $input->get_error_message() ) );
	}

	if ( agents_chat_jsonrpc_method_streams( $method ) ) {
		agents_chat_jsonrpc_stream( $rpc_id, $input );
		exit;
	}

	$output = agents_chat_jsonrpc_run_sync( $input );
	if ( is_wp_error( $output ) ) {
		return rest_ensure_response(
			agents_chat_jsonrpc_error_frame( $rpc_id, AGENTS_CHAT_JSONRPC_ERR_INTERNAL, $output->get_error_message() )
		);
	}

	return rest_ensure_response(
		agents_chat_jsonrpc_result_frame( $rpc_id, agents_chat_jsonrpc_task_from_output( $output, $input ), $output )
	);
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
	$input  = agents_chat_jsonrpc_input_from_params( $params, $agent, $body );
	if ( is_array( $input ) ) {
		$input['workspace_id'] = $scope['workspace_id'];
		$input['client_id']    = $scope['client_id'];
	}

	$cache[ $request ] = $input;
	return $input;
}

/**
 * Whether a JSON-RPC method maps to a synchronous send turn.
 *
 * @param string $method JSON-RPC method.
 */
function agents_chat_jsonrpc_method_sends( string $method ): bool {
	return in_array( $method, array( AGENTS_CHAT_JSONRPC_METHOD_SEND, AGENTS_CHAT_JSONRPC_METHOD_TASKS_SEND ), true );
}

/**
 * Whether a JSON-RPC method maps to a streaming turn.
 *
 * @param string $method JSON-RPC method.
 */
function agents_chat_jsonrpc_method_streams( string $method ): bool {
	return in_array( $method, array( AGENTS_CHAT_JSONRPC_METHOD_STREAM, AGENTS_CHAT_JSONRPC_METHOD_TASKS_SEND_SUBSCRIBE ), true );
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
 * Write the stream directly to the HTTP response.
 *
 * @param string|int|null     $rpc_id JSON-RPC request id.
 * @param array<string,mixed> $input Prepared chat input.
 */
function agents_chat_jsonrpc_stream( $rpc_id, array $input ): void {
	\AgentsAPI\AI\agents_api_open_sse_response();
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 660 );
	}
	agents_chat_jsonrpc_stream_turn( $rpc_id, $input, '\\AgentsAPI\\AI\\agents_api_emit_sse_json_frame' );
}

/**
 * Run one turn, emitting JSON-RPC frames for the SSE writer.
 *
 * @param string|int|null                  $rpc_id JSON-RPC request id.
 * @param array<string,mixed>             $input Prepared chat input.
 * @param callable(array<string,mixed>):void $write Frame writer.
 */
function agents_chat_jsonrpc_stream_turn( $rpc_id, array $input, callable $write ): void {
	$task_id                    = agents_chat_optional_string( $input['run_id'] ?? null ) ?? WP_Agent_Chat_Run_Control::generate_run_id();
	$context_id                 = agents_chat_optional_string( $input['session_id'] ?? null );
	$input['run_id']            = $task_id;
	$input['token_streaming'] ??= true;
	$send                       = static function ( array $result ) use ( $rpc_id, $write ): void {
		$write( array(
			'jsonrpc' => AGENTS_CHAT_JSONRPC_VERSION,
			'id'      => $rpc_id,
			'result'  => $result,
		) );
	};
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

	$handler = apply_filters( 'wp_agent_chat_stream_handler', null, $input );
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
				}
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
	$task       = is_wp_error( $output )
		? agents_chat_jsonrpc_task( $task_id, $context_id ?? $task_id, 'failed' )
		: agents_chat_jsonrpc_task_from_output( $output, $input );
	$context_id = $task['contextId'];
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
	agents_a2a_stream_status( $task_id, $context_id, $task, $input, $send );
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
	if ( '' === trim( $text ) && array() === $input_messages ) {
		return new \WP_Error( 'agents_chat_jsonrpc_invalid_params', 'params.message must contain non-empty text or paired tool call/results.' );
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
	$client_context = array_merge(
		$client_context,
		array(
			'source'      => 'jsonrpc',
			'client_name' => 'jsonrpc-chat',
		)
	);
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
 * Extract client context from Agent Protocol data parts.
 *
 * @param array<mixed> $message JSON-RPC Message.
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_client_context( array $message ): array {
	$parts          = isset( $message['parts'] ) && is_array( $message['parts'] ) ? $message['parts'] : array();
	$client_context = array();

	foreach ( $parts as $part ) {
		if ( ! is_array( $part ) || 'data' !== ( $part['kind'] ?? $part['type'] ?? null ) ) {
			continue;
		}

		$data = isset( $part['data'] ) && is_array( $part['data'] ) ? $part['data'] : array();
		if ( isset( $data['clientContext'] ) && is_array( $data['clientContext'] ) ) {
			$client_context = array_merge( $client_context, \AgentsAPI\AI\agents_api_string_keyed_array( $data['clientContext'] ) );
		}
	}

	return $client_context;
}

/**
 * Map canonical agents/chat output onto an A2A Task.
 *
 * @param array<string,mixed> $output Canonical output.
 * @param array<string,mixed> $input Prepared turn.
 * @return array{kind:string,id:string,contextId:string,status:array{state:string,timestamp:string,message?:array<string,mixed>},history?:list<array<string,mixed>>}
 */
function agents_chat_jsonrpc_task_from_output( array $output, array $input = array() ): array {
	$run_id     = agents_chat_optional_string( $input['run_id'] ?? $output['run_id'] ?? null ) ?? WP_Agent_Chat_Run_Control::generate_run_id();
	$context_id = agents_chat_optional_string( $input['session_id'] ?? $output['session_id'] ?? null ) ?? $run_id;
	$outcome    = \AgentsAPI\AI\WP_Agent_Run_Outcome::normalize( $output['run_outcome'] ?? null, $output );
	$state      = 'incomplete' === $outcome['status'] ? 'input-required' : agents_a2a_state( \AgentsAPI\AI\WP_Agent_Run_Outcome::run_control_status( $output ) );
	$task       = agents_chat_jsonrpc_task( $run_id, $context_id, $state );
	$reply      = \AgentsAPI\AI\agents_api_scalar_to_string( $output['reply'] ?? null );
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
 * Wrap a Task in a JSON-RPC success frame.
 *
 * @param string|int|null     $rpc_id JSON-RPC request id.
 * @param array<string,mixed> $task   Task object.
 * @param array<string,mixed> $output Original canonical agents/chat output.
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_result_frame( $rpc_id, array $task, array $output = array() ): array {
	$frame = array(
		'jsonrpc' => AGENTS_CHAT_JSONRPC_VERSION,
		'id'      => $rpc_id,
		'result'  => $task,
	);

	/**
	 * Filters the complete terminal JSON-RPC frame.
	 *
	 * Hosts can preserve an established A2A envelope by projecting canonical
	 * output metadata without replacing input mapping, execution, or streaming.
	 * Invalid filter values retain the canonical default frame.
	 *
	 * @param array<string,mixed> $frame  Default terminal frame.
	 * @param array<string,mixed> $task   Default Task projection.
	 * @param array<string,mixed> $output Original canonical agents/chat output.
	 * @param string|int|null     $rpc_id JSON-RPC request id.
	 */
	/** @var mixed $filtered Hosts may return invalid values from this filter. */
	$filtered = apply_filters( 'agents_chat_jsonrpc_terminal_frame', $frame, $task, $output, $rpc_id );

	return is_array( $filtered ) ? \AgentsAPI\AI\agents_api_string_keyed_array( $filtered ) : $frame;
}

/**
 * Build a JSON-RPC error frame.
 *
 * @param string|int|null $rpc_id  JSON-RPC request id.
 * @param int             $code    JSON-RPC error code.
 * @param string          $message Human-readable error message.
 * @return array<string,mixed>
 */
function agents_chat_jsonrpc_error_frame( $rpc_id, int $code, string $message ): array {
	return array(
		'jsonrpc' => AGENTS_CHAT_JSONRPC_VERSION,
		'id'      => $rpc_id,
		'error'   => array(
			'code'    => $code,
			'message' => $message,
		),
	);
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
		$file          = isset( $part['file'] ) && is_array( $part['file'] ) ? $part['file'] : array();
		$attachments[] = \AgentsAPI\AI\agents_api_string_keyed_array( $file );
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
