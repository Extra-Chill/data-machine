<?php
/**
 * Conversation ownership and Task recovery for the A2A transport.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Channels;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Named_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Resolve the same principal and store used to claim a chat run.
 *
 * @param array<string,mixed> $input Canonical input.
 * @return array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?\AgentsAPI\AI\WP_Agent_Execution_Principal,conversation_store:?\AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store}|\WP_Error
 */
function agents_a2a_run_context( array $input ) {
	$principal = agents_chat_principal_from_input( $input );
	if ( is_wp_error( $principal ) ) {
		return $principal;
	}
	$input['principal'] = $principal;
	return WP_Agent_Chat_Run_Control::context_from_input( $input );
}

/**
 * Prepare an owned context before handing a send to the runtime.
 *
 * @param array<string,mixed> $input Canonical input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_a2a_prepare_turn( array $input ) {
	$context = agents_a2a_run_context( $input );
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	$session_id = agents_chat_optional_string( $input['session_id'] ?? null );
	$store      = $context['conversation_store'];
	$owner      = $context['owner'];
	$workspace  = $context['workspace'] ?? agents_a2a_site_workspace();
	$agent      = \AgentsAPI\AI\agents_api_scalar_to_string( $input['agent'] ?? null );
	if ( null === $session_id && $store instanceof WP_Agent_Named_Conversation_Store && null !== $owner ) {
		$session_id = WP_Agent_Chat_Run_Control::generate_run_id( 'ctx_' );
	}
	if ( null !== $session_id ) {
		if ( null === $store || null === $owner ) {
			return new \WP_Error( 'agents_a2a_context_unavailable', 'An authenticated conversation store is required for this context.' );
		}
		$session = $store->get_session( $session_id );
		if ( null === $session && $store instanceof WP_Agent_Named_Conversation_Store ) {
			$store->create_named_session( $session_id, $workspace, $owner, $agent, array( 'source' => 'a2a' ) );
		}
		// Re-read after inserting: duplicate requests may have raced to create it.
		$session = WP_Agent_Conversation_Sessions::get_owned_session( $store, $session_id, $workspace, $owner );
		if ( null === $session || ( $session['session_id'] ?? null ) !== $session_id || ( $session['agent_slug'] ?? null ) !== $agent ) {
			return new \WP_Error( 'agents_a2a_context_unavailable', 'The conversation context is unavailable to this principal and agent.' );
		}
		$input['session_id'] = $session_id;
	}
	$input['run_id']    = agents_chat_optional_string( $input['run_id'] ?? null ) ?? WP_Agent_Chat_Run_Control::generate_run_id();
	$input['_a2a_turn'] = true;
	return $input;
}

/** Resolve the same site scope as the canonical run claim. */
function agents_a2a_site_workspace(): WP_Agent_Workspace_Scope {
	return WP_Agent_Workspace_Scope::from_parts( 'site', function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : 'default' );
}

/**
 * Read one Task, never falling back to the entire conversation's transcript.
 *
 * @param string              $run_id Run id.
 * @param array<string,mixed> $input  Canonical access and store scope.
 * @return array{kind:string,id:string,contextId:string,status:array{state:string,timestamp:string,message?:array<string,mixed>},history?:list<array<string,mixed>>}|null
 */
function agents_a2a_get_task( string $run_id, array $input ): ?array {
	$context = agents_a2a_run_context( $input );
	if ( is_wp_error( $context ) || null === $context['owner'] ) {
		return null;
	}
	$run      = WP_Agent_Chat_Run_Control::get_run( $run_id, $context['workspace'], $context['owner'] );
	$metadata = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
	if ( null === $run || ( $metadata['agent'] ?? null ) !== ( $input['agent'] ?? null ) ) {
		return null;
	}
	$store      = $context['conversation_store'];
	$session_id = \AgentsAPI\AI\agents_api_scalar_to_string( $run['session_id'] );
	$session    = null === $store ? null : WP_Agent_Conversation_Sessions::get_owned_session( $store, $session_id, $context['workspace'] ?? agents_a2a_site_workspace(), $context['owner'] );
	if ( null === $session || ( $session['agent_slug'] ?? null ) !== ( $input['agent'] ?? null ) ) {
		return null;
	}

	$task      = agents_chat_jsonrpc_task( $run_id, $session_id, agents_a2a_state( $run['status'] ) );
	$timestamp = strtotime( \AgentsAPI\AI\agents_api_scalar_to_string( $run['updated_at'] ) );
	if ( false !== $timestamp ) {
		$task['status']['timestamp'] = gmdate( DATE_ATOM, $timestamp );
	}
	$history = array();
	foreach ( is_array( $session['messages'] ?? null ) ? $session['messages'] : array() as $message ) {
		if ( ! is_array( $message ) || ! is_array( $message['metadata'] ?? null ) || ( $message['metadata']['_agents_chat_run_id'] ?? null ) !== $run_id || 'assistant' !== ( $message['role'] ?? null ) ) {
			continue;
		}
		if ( ! in_array( $message['type'] ?? 'text', array( 'text', 'final_result', 'input_required', 'approval_required' ), true ) || ! is_string( $message['content'] ?? null ) || '' === $message['content'] ) {
			continue;
		}
		$history[] = agents_chat_jsonrpc_agent_message( $message['content'], $run_id, $session_id, \AgentsAPI\AI\agents_api_scalar_to_string( $message['id'] ?? null ) );
	}
	if ( array() === $history && is_string( $metadata['a2a_output_reply'] ?? null ) && '' !== $metadata['a2a_output_reply'] ) {
		$history[] = agents_chat_jsonrpc_agent_message( $metadata['a2a_output_reply'], $run_id, $session_id );
	}
	if ( array() !== $history ) {
		$task['history']           = $history;
		$task['status']['message'] = $history[ count( $history ) - 1 ];
	}
	return $task;
}

/** Map the canonical run lifecycle to A2A 0.3 TaskState values. */
function agents_a2a_state( mixed $status ): string {
	return match ( $status ) {
		'queued' => 'submitted',
		'running', 'cancelling' => 'working',
		'completed' => 'completed',
		'approval_required', 'runtime_tool_pending' => 'input-required',
		'cancelled', 'interrupted' => 'canceled',
		default => 'failed',
	};
}

/**
 * Watch a queued turn without changing its durable state on stream timeout.
 *
 * @param array{status:array{state:string,timestamp:string,message?:array<string,mixed>}} $task Task snapshot.
 * @param array<string,mixed> $input Canonical input.
 * @param callable(array<string,mixed>):void $send Result writer.
 */
function agents_a2a_stream_status( string $task_id, string $context_id, array $task, array $input, callable $send ): void {
	$update = static function ( array $status, bool $is_final ) use ( $task_id, $context_id, $send ): void {
		$send( array(
			'kind'      => 'status-update',
			'taskId'    => $task_id,
			'contextId' => $context_id,
			'status'    => $status,
			'final'     => $is_final,
		) );
	};
	$status = $task['status'];
	if ( ! in_array( $status['state'], array( 'submitted', 'working' ), true ) ) {
		$update( $status, true );
		return;
	}

	$seconds        = max( 0, min( 600, \AgentsAPI\AI\agents_api_numeric_to_int( apply_filters( 'agents_a2a_stream_timeout_seconds', 600, $input ) ) ) );
	$deadline       = microtime( true ) + $seconds;
	$seen           = array();
	$state          = '';
	$last_status_at = 0.0;
	// Queued runs are written by another request. Avoid stale per-request caches.
	// The production SSE wrapper raises the PHP execution limit separately.
	do {
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		$snapshot = agents_a2a_get_task( $task_id, $input );
		if ( null === $snapshot || $snapshot['contextId'] !== $context_id ) {
			break;
		}
		$status = $snapshot['status'];
		$final  = ! in_array( $status['state'], array( 'submitted', 'working' ), true );
		foreach ( $snapshot['history'] ?? array() as $message ) {
			$id = \AgentsAPI\AI\agents_api_scalar_to_string( $message['messageId'] ?? null );
			if ( $final && ( $status['message'] ?? null ) === $message ) {
				continue; // The final status already carries this reply.
			}
			if ( ( $seen[ $id ] ?? null ) !== $message ) {
				$update( array( 'message' => $message ) + $status, false );
				$seen[ $id ] = $message;
			}
		}
		// Periodic status updates keep idle connections alive through proxies.
		if ( $final || $state !== $status['state'] || microtime( true ) - $last_status_at >= 15 ) {
			$update( $status, $final );
			$state          = $status['state'];
			$last_status_at = microtime( true );
		}
		if ( $final || connection_aborted() ) {
			return;
		}
		$remaining = $deadline - microtime( true );
		if ( $remaining <= 0 ) {
			break;
		}
		usleep( (int) min( 250000, $remaining * 1000000 ) );
	} while ( microtime( true ) <= $deadline );

	// Timeout is not a task transition. Reconnect with tasks/get.
}
