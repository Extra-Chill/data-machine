<?php
/**
 * Conversation ownership and Task recovery for the A2A transport.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Message;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Owner_Access;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Cpt_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Named_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Transcript_Visibility;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use function AgentsAPI\AI\agents_api_numeric_to_int;
use function AgentsAPI\AI\agents_api_scalar_to_string;
use function AgentsAPI\Core\Database\Chat\agents_channel_read_permission;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_owner_allowed;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_summary;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_working_agents;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_working_agents;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_array_value;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_context;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_owned_session;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_permission;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_row_owner;
use function AgentsAPI\Core\Database\Chat\agents_get_conversation_session;
use function AgentsAPI\Core\Database\Chat\agents_list_channels;
use function AgentsAPI\Core\Database\Chat\agents_list_conversation_sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Resolve the same principal and store used to claim a chat run.
 *
 * @param array<string,mixed> $input Canonical input.
 * @return array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?\AgentsAPI\AI\WP_Agent_Execution_Principal,conversation_store:?\AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store}|\WP_Error
 */
function agents_a2a_run_context( array $input, bool $allow_member_append = false ) {
	$principal = agents_chat_principal_from_input( $input );
	if ( is_wp_error( $principal ) ) {
		return $principal;
	}
	$input['principal'] = $principal;
	return WP_Agent_Chat_Run_Control::context_from_input( $input, $allow_member_append );
}

/**
 * Prepare an owned context before handing a send to the runtime.
 *
 * @param array<string,mixed> $input Canonical input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_a2a_prepare_turn( array $input ) {
	$context = agents_a2a_run_context( $input, true );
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
		// The owner may bring any agent into a context they own; the session
		// records each turn's author (multi-agent sessions).
		if ( null === $session || ( $session['session_id'] ?? null ) !== $session_id ) {
			return new \WP_Error( 'agents_a2a_context_unavailable', 'The conversation context is unavailable to this principal.' );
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
 * Resolve a shared session with the same read rules as the session ability.
 *
 * @param array<string,mixed> $input Canonical route scope.
 * @return callable(string):(?array{type:string,key:string})
 */
function agents_a2a_shared_task_owner( array $input ): callable {
	$context = agents_conversation_sessions_context( array( 'workspace' => agents_a2a_site_workspace()->to_array() ) + $input );
	/** @var \ArrayObject<string,array{type:string,key:string}|null> $owners */
	$owners = new \ArrayObject();
	return static function ( string $session_id ) use ( $context, $owners ): ?array {
		if ( ! $owners->offsetExists( $session_id ) ) {
			$owners[ $session_id ] = null;
			if ( ! is_wp_error( $context ) ) {
				$session = agents_conversation_sessions_owned_session( $session_id, $context );
				$owner   = is_wp_error( $session ) ? null : agents_conversation_sessions_row_owner( $session );
				if ( null !== $owner && agents_conversation_session_owner_allowed( $context['principal'], $owner, 'read', $session ) ) {
					$owners[ $session_id ] = $owner;
				}
			}
		}
		return $owners[ $session_id ];
	};
}

/**
 * Read one Task, never falling back to the entire conversation's transcript.
 *
 * @param string              $run_id Run id.
 * @param array<string,mixed> $input  Canonical access and store scope.
 * @return array{kind:string,id:string,contextId:string,status:array{state:string,timestamp:string,message?:array<string,mixed>},history?:list<array<string,mixed>>,metadata?:array<string,mixed>}|null
 * @phpstan-impure Reads live run state, which changes between calls.
 */
function agents_a2a_get_task( string $run_id, array $input ): ?array {
	$context = agents_a2a_run_context( $input );
	if ( is_wp_error( $context ) || null === $context['owner'] ) {
		return null;
	}
	$shared_owner = agents_a2a_shared_task_owner( $input );
	$run          = WP_Agent_Chat_Run_Control::get_answering_run( $run_id, $context['workspace'], $context['owner'], $shared_owner );
	$metadata     = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
	if ( null === $run || ( $metadata['a2a_addressee'] ?? $metadata['agent'] ?? null ) !== ( $input['agent'] ?? null ) ) {
		return null;
	}
	$store      = $context['conversation_store'];
	$session_id = \AgentsAPI\AI\agents_api_scalar_to_string( $run['session_id'] );
	$owner      = $shared_owner( $session_id ) ?? $context['owner'];
	$session    = null === $store ? null : WP_Agent_Conversation_Sessions::get_owned_session( $store, $session_id, $context['workspace'] ?? agents_a2a_site_workspace(), $owner );
	if ( $owner !== $context['owner'] && null === WP_Agent_Chat_Run_Control::get_answering_run( $run_id, $context['workspace'], $owner ) ) {
		return null;
	}
	if ( null === $session ) {
		return null;
	}

	$task             = agents_chat_jsonrpc_task( $run_id, $session_id, agents_a2a_state( $run['status'] ) );
	$task['metadata'] = agents_a2a_working_metadata( agents_conversation_session_working_agents( $session_id, $input ) );
	$timestamp        = strtotime( \AgentsAPI\AI\agents_api_scalar_to_string( $run['updated_at'] ) );
	if ( false !== $timestamp ) {
		$task['status']['timestamp'] = gmdate( DATE_ATOM, $timestamp );
	}
	$history   = array();
	$reply     = null;
	$prompt    = null;
	$messages  = is_array( $session['messages'] ?? null ) ? $session['messages'] : array();
	$questions = WP_Agent_Chat_Run_Control::session_questions( $session_id, $messages, $context['workspace'] );
	foreach ( WP_Agent_Transcript_Visibility::project( $messages, $context['principal'] ) as $message ) {
		if ( ! is_array( $message ) || ! is_array( $message['metadata'] ?? null ) || ( $message['metadata']['_agents_chat_run_id'] ?? null ) !== $run['run_id'] ) {
			continue;
		}
		$role     = $message['role'] ?? null;
		$id       = agents_api_scalar_to_string( $message['id'] ?? null );
		$question = $questions[ $id ] ?? null;
		$details  = agents_a2a_interaction_metadata( $message['metadata'], $question );
		if ( WP_Agent_Transcript_Visibility::is_tool_step( $message ) ) {
			$history[] = array_replace( agents_chat_jsonrpc_agent_message( '', $run_id, $session_id, $id ), array( 'parts' => agents_a2a_message_parts( $message ) ) );
		} elseif ( 'user' === $role ) {
			$parts = agents_a2a_message_parts( $message );
			if ( isset( $details['answer_to'] ) || in_array( 'file', array_column( $parts, 'kind' ), true ) ) {
					$history[] = array_replace( agents_chat_jsonrpc_agent_message( '', $run_id, $session_id, $id ), array(
						'role'  => 'user',
						'parts' => $parts,
					) + ( array() === $details ? array() : array( 'metadata' => (object) $details ) ) );
			}
		} elseif ( null !== $question || ( 'assistant' === $role && in_array( $message['type'] ?? 'text', array( 'text', 'final_result', 'input_required', 'approval_required' ), true ) ) || ( 'tool' === $role && 'input_required' === ( $message['type'] ?? null ) ) ) {
			$text = agents_api_scalar_to_string( $message['content'] ?? null );
			$text = '' === $text ? agents_api_scalar_to_string( $question['text'] ?? null ) : $text;
			if ( '' === $text ) {
				continue;
			}
			$reply = agents_chat_jsonrpc_agent_message( $text, $run_id, $session_id, $id );
			if ( null !== $question ) {
				$reply['metadata'] = (object) $details;
				if ( 'open' === $question['state'] ) {
					$prompt = $reply;
				}
			}
			$history[] = $reply;
		}
	}
	if ( null === $reply && is_string( $metadata['a2a_output_reply'] ?? null ) && '' !== $metadata['a2a_output_reply'] ) {
		$reply     = agents_chat_jsonrpc_agent_message( $metadata['a2a_output_reply'], $run_id, $session_id );
		$history[] = $reply;
	}
	if ( array() !== $history ) {
		$task['history'] = $history;
	}
	if ( null !== $prompt ) {
		$task['status']['state']   = 'input-required';
		$task['status']['message'] = $prompt;
	} elseif ( null !== $reply ) {
		$task['status']['message'] = $reply;
	}
	$failure = is_array( $metadata['failure'] ?? null ) ? $metadata['failure'] : array();
	$notice  = '';
	if ( WP_Agent_Chat_Run_Control::STATUS_WAITING_FOR_AGENT === $run['status'] ) {
		$notice = 'The agent is offline. It will answer when it is back.';
	} elseif ( WP_Agent_Chat_Run_Control::STATUS_FAILED === $run['status'] ) {
		$failure_step = array(
			'role'    => 'tool',
			'content' => agents_api_scalar_to_string( $failure['message'] ?? null ),
		);
		$failure_view = WP_Agent_Transcript_Visibility::project( array( WP_Agent_Transcript_Visibility::stamp( $failure_step, $run, $session ) ), $context['principal'] )[0];
		$notice       = agents_api_scalar_to_string( $failure_view['content'] ?? '' );
	}
	if ( '' !== $notice ) {
		$task['status']['message'] = agents_chat_jsonrpc_agent_message( $notice, $run_id, $session_id, $run_id . '-status' );
	}
	return $task;
}

/**
 * Validate A2A ListTasks params and list session-backed tasks for either transport.
 *
 * @param mixed               $params Decoded ListTasks params.
 * @param array<string,mixed> $scope   Canonical request scope.
 * @param string              $version Negotiated A2A version; 1.0 lists runs, 0.3 lists conversations.
 * @return array<string,mixed>|\WP_Error
 */
function agents_a2a_list_tasks_from_params( mixed $params, array $scope, string $version = AGENTS_A2A_LEGACY_PROTOCOL_VERSION ): array|\WP_Error {
	$defaults = array(
		'contextId'            => null,
		'pageSize'             => 50,
		'pageToken'            => '',
		'historyLength'        => 0,
		'statusTimestampAfter' => null,
		// A2A 1.0 ListTasksRequest fields.
		'status'               => null,
		'includeArtifacts'     => false,
		'tenant'               => '',
	);
	if ( ! is_array( $params ) || array_diff_key( $params, $defaults ) || ( array_key_exists( 'contextId', $params ) && ! is_string( $params['contextId'] ) ) ) {
		return new \WP_Error( 'agents_a2a_list_tasks_invalid_params', 'Invalid ListTasks params.', array( 'status' => 400 ) );
	}
	$params        += $defaults;
	$page_size      = $params['pageSize'];
	$page_token     = $params['pageToken'];
	$history_length = $params['historyLength'];
	if ( ! is_int( $page_size ) || $page_size < 1 || $page_size > 100 || ! is_int( $history_length ) || $history_length < 0 || ! is_string( $page_token ) ) {
		return new \WP_Error( 'agents_a2a_list_tasks_invalid_params', 'Invalid ListTasks params.', array( 'status' => 400 ) );
	}

	$offset = 0;
	if ( '' !== $page_token ) {
		$digits = substr( $page_token, 7 );
		$offset = (int) $digits;
		if ( ! str_starts_with( $page_token, 'offset:' ) || $offset < 1 || (string) $offset !== $digits ) {
			return new \WP_Error( 'agents_a2a_list_tasks_invalid_params', 'Invalid ListTasks pageToken.', array( 'status' => 400 ) );
		}
	}

	$after = null;
	if ( null !== $params['statusTimestampAfter'] ) {
		$after = is_string( $params['statusTimestampAfter'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $params['statusTimestampAfter'] )
			? agents_a2a_utc_timestamp( $params['statusTimestampAfter'] )
			: null;
		if ( null === $after ) {
			return new \WP_Error( 'agents_a2a_list_tasks_invalid_params', 'Invalid ListTasks statusTimestampAfter.', array( 'status' => 400 ) );
		}
	}

	$status = $params['status'];
	$states = array( 'TASK_STATE_UNSPECIFIED', 'TASK_STATE_SUBMITTED', 'TASK_STATE_WORKING', 'TASK_STATE_COMPLETED', 'TASK_STATE_FAILED', 'TASK_STATE_CANCELED', 'TASK_STATE_INPUT_REQUIRED', 'TASK_STATE_REJECTED', 'TASK_STATE_AUTH_REQUIRED' );
	if ( null !== $status && ! in_array( $status, $states, true ) ) {
		return new \WP_Error( 'agents_a2a_list_tasks_invalid_params', 'Invalid ListTasks status.', array( 'status' => 400 ) );
	}
	if ( ! is_bool( $params['includeArtifacts'] ) || ! is_string( $params['tenant'] ) ) {
		return new \WP_Error( 'agents_a2a_list_tasks_invalid_params', 'Invalid ListTasks params.', array( 'status' => 400 ) );
	}

	$context_id = is_string( $params['contextId'] ) ? $params['contextId'] : null;
	if ( AGENTS_A2A_PROTOCOL_VERSION === $version ) {
		// Proto3 JSON treats an empty or unspecified filter as unset.
		return agents_a2a_list_run_tasks(
			$scope,
			'' === $context_id ? null : $context_id,
			'TASK_STATE_UNSPECIFIED' === $status ? null : $status,
			$page_size,
			$offset,
			min( 100, $history_length ),
			$after,
			$params['includeArtifacts']
		);
	}
	if ( null !== $status && ! in_array( $status, array( 'TASK_STATE_UNSPECIFIED', 'TASK_STATE_COMPLETED' ), true ) ) {
		// Listed conversation tasks are always completed.
		return array(
			'tasks'         => array(),
			'nextPageToken' => '',
			'pageSize'      => $page_size,
			'totalSize'     => 0,
		);
	}
	return agents_a2a_list_tasks( $scope, $context_id, $page_size, $offset, min( 100, $history_length ), $after );
}

/**
 * List the caller's own tasks on this agent, newest update first (A2A 1.0 ListTasks).
 *
 * Every id is readable with GetTask. Finished tasks stay listed as long as run
 * control retains them.
 *
 * @param array<string,mixed> $scope          Canonical route scope.
 * @param string|null         $context_id     Optional context filter.
 * @param mixed               $status         Optional 1.0 TaskState filter.
 * @param int                 $page_size      Requested page size.
 * @param int                 $offset         Offset into the matching tasks.
 * @param int                 $history_length Maximum number of history messages per task.
 * @param int|null            $after          Only tasks updated at or after this Unix time.
 * @param bool                $artifacts      Whether to include artifacts.
 * @return array<string,mixed>
 */
function agents_a2a_list_run_tasks( array $scope, ?string $context_id, mixed $status, int $page_size, int $offset, int $history_length, ?int $after, bool $artifacts ): array {
	$tasks   = array();
	$context = agents_a2a_run_context( $scope );
	$runs    = is_wp_error( $context ) || null === $context['owner'] ? array() : WP_Agent_Chat_Run_Control::list_runs( $context['workspace'], $context['owner'], agents_a2a_shared_task_owner( $scope ) );
	foreach ( $runs as $run ) {
		if ( ( null !== $context_id && $context_id !== $run['session_id'] )
			|| ( null !== $after && ( agents_a2a_utc_timestamp( $run['updated_at'] ) ?? 0 ) < $after )
		) {
			continue;
		}
		// Reads the same agent, ownership and session rules as GetTask.
		$task = agents_a2a_get_task( agents_api_scalar_to_string( $run['run_id'] ), $scope );
		if ( null !== $task && ( null === $status || agents_a2a_v1_state( $task['status']['state'] ) === $status ) ) {
			$tasks[] = $task;
		}
	}

	$total = count( $tasks );
	$page  = array();
	foreach ( array_slice( $tasks, $offset, $page_size ) as $task ) {
		$history = array_slice( $task['history'] ?? array(), -max( 1, $history_length ) );
		unset( $task['history'] );
		if ( $history_length > 0 && array() !== $history ) {
			$task['history'] = $history;
		}
		$task = agents_a2a_v1_task( $task );
		if ( ! $artifacts ) {
			unset( $task['artifacts'] );
		}
		$page[] = $task;
	}
	return array(
		'tasks'         => $page,
		'nextPageToken' => $offset + $page_size < $total ? 'offset:' . ( $offset + $page_size ) : '',
		'pageSize'      => $page_size,
		'totalSize'     => $total,
	);
}

/**
 * List session-backed tasks using the canonical session and channel read rules.
 *
 * @param array<string,mixed> $scope          Canonical route scope.
 * @param string|null         $context_id     Optional session id filter.
 * @param int                 $page_size      Requested page size.
 * @param int                 $offset         Offset into the matching sessions.
 * @param int                 $history_length Maximum number of recent transcript items to project.
 * @param int|null            $after          Only tasks whose status timestamp is at or after this Unix time.
 * @return array<string,mixed>|\WP_Error
 */
function agents_a2a_list_tasks( array $scope, ?string $context_id, int $page_size, int $offset, int $history_length, ?int $after = null ): array|\WP_Error {
	// A2A continuation uses the site's conversation workspace. The route's
	// workspace_id is an agent access-scope hint, not a conversation workspace.
	$input = array( 'workspace' => agents_a2a_site_workspace()->to_array() ) + $scope;
	if ( null !== $context_id ) {
		$input['session_id'] = $context_id;
	}
	$result = array(
		'tasks'         => array(),
		'nextPageToken' => '',
		'pageSize'      => $page_size,
		'totalSize'     => 0,
	);
	if ( ! agents_conversation_sessions_permission( $input ) ) {
		return $result;
	}
	$context = agents_conversation_sessions_context( $input );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	$input['principal'] = $context['principal'];
	$channels           = array();

	if ( null !== $context_id ) {
		$session = agents_conversation_sessions_owned_session( $context_id, $context );
		if ( is_wp_error( $session ) || ( $session['session_id'] ?? null ) !== $context_id ) {
			return $result;
		}
		$sessions = array( agents_conversation_session_summary( $session ) );
	} else {
		$sessions = agents_a2a_list_task_sessions( $input, $channels );
		if ( is_wp_error( $sessions ) ) {
			return $sessions;
		}
	}

	if ( null !== $after ) {
		$sessions = array_values( array_filter( $sessions, static fn( array $session ): bool => agents_a2a_session_activity( $session ) >= $after ) );
	}
	$result['totalSize'] = count( $sessions );
	$page                = array_slice( $sessions, $offset, $page_size );
	// The route's workspace is an access hint, so read the site's runs.
	$working_agents = agents_conversation_sessions_working_agents( array_map( 'AgentsAPI\\AI\\agents_api_scalar_to_string', array_column( $page, 'session_id' ) ), array() );
	foreach ( $page as $session ) {
		$id                          = agents_api_scalar_to_string( $session['session_id'] );
		$task                        = agents_chat_jsonrpc_task( $id, $id, 'completed' );
		$metadata                    = agents_conversation_sessions_array_value( $session['metadata'] ?? null );
		$task['status']['timestamp'] = gmdate( DATE_ATOM, agents_a2a_session_activity( $session ) );
		$task['metadata']            = array(
			'title'        => ( $session['title'] ?? '' ) === '' ? null : $session['title'],
			'source'       => $metadata['platform'] ?? null,
			'messageCount' => agents_api_numeric_to_int( $session['message_count'] ?? null ),
		);

		$task['metadata'] += agents_a2a_working_metadata( $working_agents[ $id ] );
		$channel           = agents_a2a_task_channel( $session, $channels );
		if ( null !== $channel ) {
			$task['metadata']['channel'] = $channel;
		}
		if ( $history_length > 0 ) {
			// Only the built-in stores guarantee that their message cursor is an index.
			$store           = $context['store'];
			$cursor          = $store instanceof WP_Agent_Table_Conversation_Store || $store instanceof WP_Agent_Cpt_Conversation_Store
				? max( 0, $task['metadata']['messageCount'] - $history_length )
				: 0;
			$history_input   = $input + array( 'session_id' => $id );
			$task['history'] = array();
			if ( agents_conversation_sessions_permission( $history_input ) ) {
				$tail = agents_a2a_task_history( $history_input, $cursor, $history_length );
				if ( is_wp_error( $tail ) ) {
					return $tail;
				}
				$task['history']                  = $tail['history'];
				$task['metadata']['messageCount'] = $tail['message_count'];
			}
		}
		$result['tasks'][] = $task;
	}
	if ( $offset < $result['totalSize'] && $page_size < $result['totalSize'] - $offset ) {
		$result['nextPageToken'] = 'offset:' . ( $offset + $page_size );
	}
	return $result;
}

/**
 * Collect summaries in the principal's own scope and in their readable channels.
 * The session list has no count query; scan its summary pages for exact totalSize.
 *
 * @param array<string,mixed>                $input    Canonical session ability input.
 * @param array<int,array<string,mixed>|null> $channels Request-local channel rows, populated during discovery.
 * @return list<array<string,mixed>>|\WP_Error
 */
function agents_a2a_list_task_sessions( array $input, array &$channels ): array|\WP_Error {
	$scopes = array( $input );
	if ( null !== WP_Agent_Channel_Owner_Access::store() && agents_channel_read_permission( $input ) ) {
		$cursor = 0;
		do {
			$page = agents_list_channels( $input + array(
				'cursor' => $cursor,
				'limit'  => 100,
			) );
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			foreach ( is_array( $page['channels'] ?? null ) ? $page['channels'] : array() as $row ) {
				$channel = agents_conversation_sessions_array_value( $row );
				$id      = agents_api_numeric_to_int( $channel['id'] ?? null );

				$channels[ $id ] = $channel;
				$scopes[]        = $input + array(
					'include_unassigned' => true,
					'session_owner'      => array(
						'type' => WP_Agent_Channel_Owner_Access::OWNER_TYPE,
						'key'  => (string) $id,
					),
				);
			}
			$next   = $page['next_cursor'] ?? null;
			$cursor = is_int( $next ) && $next > $cursor ? $next : null;
		} while ( null !== $cursor );
	}

	$sessions = array();
	$members  = array();
	foreach ( $scopes as $scope ) {
		if ( isset( $scope['session_owner'] ) && ! agents_conversation_sessions_permission( $scope ) ) {
			continue;
		}
		$offset = 0;
		do {
			$page = agents_list_conversation_sessions( $scope + array(
				'offset' => $offset,
				'limit'  => 100,
			) );
			if ( is_wp_error( $page ) ) {
				// Access to a channel may have been revoked since discovery.
				if ( isset( $scope['session_owner'] ) && 'agents_conversation_session_owner_forbidden' === $page->get_error_code() ) {
					break;
				}
				return $page;
			}
			$rows = is_array( $page['sessions'] ?? null ) ? $page['sessions'] : array();
			foreach ( $rows as $row ) {
				$session = agents_conversation_sessions_array_value( $row );
				$id      = $session['session_id'] ?? null;
				if ( ! is_string( $id ) || '' === $id ) {
					continue;
				}
				$slug = $session['agent_slug'] ?? '';
				if ( $slug === $input['agent'] || ( '' === $slug && agents_a2a_is_conversation_member( agents_api_scalar_to_string( $input['agent'] ), $session, $members ) ) ) {
					$sessions[ $id ] = $session;
				}
			}
			$count   = count( $rows );
			$offset += $count;
		} while ( 100 === $count );
	}

	$sessions = array_values( $sessions );
	usort( $sessions, static function ( array $a, array $b ): int {
		$order = agents_a2a_session_activity( $b ) <=> agents_a2a_session_activity( $a );
		return 0 !== $order ? $order : strcmp( agents_api_scalar_to_string( $b['session_id'] ), agents_api_scalar_to_string( $a['session_id'] ) );
	} );
	return $sessions;
}

/**
 * Whether an agent is a member of a channel conversation that wasn't started with an agent.
 *
 * @param string              $agent   Agent slug.
 * @param array<string,mixed> $session Canonical session summary.
 * @param array<string,bool>  $members Request-local answers by channel ID.
 */
function agents_a2a_is_conversation_member( string $agent, array $session, array &$members ): bool {
	$owner = agents_conversation_sessions_row_owner( $session );
	$store = new WP_Agent_Conversation_Member_Store();
	if ( null === $owner || WP_Agent_Channel_Owner_Access::OWNER_TYPE !== $owner['type'] || ! WP_Agent_Conversation_Member_Store::enabled() || ! $store->maybe_install_schema() ) {
		return false;
	}
	$member                     = 'agent:' . $agent;
	$members[ $owner['key'] ] ??= in_array( $member, array_column( $store->resolve( WP_Agent_Conversation_Member_Store::scopes( $owner ) ) ?? array(), 'member' ), true );
	// An agent can also be added to one conversation only.
	return $members[ $owner['key'] ] || isset( $store->local_members( 'session', agents_api_scalar_to_string( $session['session_id'] ) )[ $member ] );
}

/**
 * Project display fields for the channel of an already-authorized session.
 *
 * @param array<string,mixed>                $session  Canonical session summary.
 * @param array<int,array<string,mixed>|null> $channels Request-local channel rows.
 * @return array<string,mixed>|null
 */
function agents_a2a_task_channel( array $session, array &$channels ): ?array {
	$owner = agents_conversation_sessions_row_owner( $session );
	if ( WP_Agent_Channel_Owner_Access::OWNER_TYPE !== ( $owner['type'] ?? null ) ) {
		return null;
	}

	$channel = agents_a2a_task_channel_row( (int) $owner['key'], $channels );
	if ( null === $channel ) {
		return null;
	}

	$parent = agents_a2a_task_channel_row( agents_api_numeric_to_int( $channel['parent_id'] ?? null ), $channels );
	return agents_a2a_task_channel_identity( $channel ) + array(
		'kind'   => agents_api_scalar_to_string( $channel['kind'] ),
		'parent' => null === $parent ? null : agents_a2a_task_channel_identity( $parent ),
	);
}

/**
 * @param int                                $id       Channel ID.
 * @param array<int,array<string,mixed>|null> $channels Request-local channel rows, including misses.
 * @return array<string,mixed>|null
 */
function agents_a2a_task_channel_row( int $id, array &$channels ): ?array {
	if ( $id < 1 ) {
		return null;
	}
	if ( ! array_key_exists( $id, $channels ) ) {
		$channels[ $id ] = WP_Agent_Channel_Owner_Access::store()?->get_channel( $id );
	}
	return $channels[ $id ];
}

/**
 * @param array<string,mixed> $channel Channel store row.
 * @return array{id:string,connector:string,externalId:string,name:?string}
 */
function agents_a2a_task_channel_identity( array $channel ): array {
	$name = agents_api_scalar_to_string( $channel['name'] );
	return array(
		'id'         => agents_api_scalar_to_string( $channel['id'] ),
		'connector'  => agents_api_scalar_to_string( $channel['connector'] ),
		'externalId' => agents_api_scalar_to_string( $channel['external_id'] ),
		'name'       => '' === $name ? null : $name,
	);
}

/** @param array<string,mixed> $session Canonical session summary. */
function agents_a2a_session_activity( array $session ): int {
	return agents_a2a_utc_timestamp( $session['last_activity_at'] ?? null )
		?? agents_a2a_utc_timestamp( $session['updated_at'] ?? null )
		?? agents_a2a_utc_timestamp( $session['created_at'] ?? null )
		?? 0;
}

/** Interpret dates without an explicit timezone as UTC (WordPress GMT fields). */
function agents_a2a_utc_timestamp( mixed $date ): ?int {
	if ( ! is_string( $date ) || '' === trim( $date ) || '0000-00-00 00:00:00' === $date ) {
		return null;
	}
	try {
		return ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
	} catch ( \Exception ) {
		return null;
	}
}

/**
 * Read the transcript tail in chronological order, following opaque store cursors.
 *
 * @param array<string,mixed> $input Canonical get session input.
 * @param int                 $start Known starting message index, or zero.
 * @param int                 $limit Requested tail length, capped by dispatch.
 * @return array{history:list<array<string,mixed>>,message_count:int}|\WP_Error
 */
function agents_a2a_task_history( array $input, int $start, int $limit ): array|\WP_Error {
	$cursor = $start;
	$count  = $start;
	$tail   = array();
	// Legacy A2A always reads the current site's conversation and run stores.
	unset( $input['workspace'] );
	do {
		$result = agents_get_conversation_session( $input + array(
			'cursor' => $cursor,
			'limit'  => $start > 0 ? $limit : 100,
		) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$session = agents_conversation_sessions_array_value( $result['session'] ?? null );
		if ( $session['session_id'] !== $input['session_id'] ) {
			return new \WP_Error( 'agents_a2a_context_unavailable', 'The conversation context is unavailable.' );
		}
		$messages = is_array( $session['messages'] ?? null ) ? $session['messages'] : array();
		$count   += count( $messages );
		$tail     = array_slice( array_merge( $tail, $messages ), -$limit );
		$next     = $session['next_cursor'] ?? null;
		$cursor   = is_int( $next ) && $next > $cursor ? $next : null;
	} while ( null !== $cursor );

	$history = array();
	$index   = $count - count( $tail );
	foreach ( $tail as $item ) {
		$message = agents_conversation_sessions_array_value( $item );
		$id      = agents_api_scalar_to_string( $message['id'] ?? null );
		$id      = '' !== $id ? $id : (string) $index;
		++$index;
		$role = $message['role'] ?? null;
		if ( 'user' !== $role && 'assistant' !== $role && ! WP_Agent_Transcript_Visibility::is_tool_step( $message ) && ! ( 'tool' === $role && 'input_required' === ( $message['type'] ?? null ) ) ) {
			continue;
		}
		$metadata = agents_conversation_sessions_array_value( $message['metadata'] ?? null );
		$author   = $metadata['author_display_name'] ?? null;
		$created  = agents_a2a_utc_timestamp( $message['created_at'] ?? null );
		$details  = agents_a2a_interaction_metadata( $metadata, is_array( $metadata['input_required'] ?? null ) ? $metadata['input_required'] : null );
		if ( is_string( $author ) ) {
			$details['author'] = $author;
		}
		$agent = $metadata['agent_slug'] ?? $session['agent_slug'] ?? null;
		if ( 'assistant' === $role && is_string( $agent ) && '' !== $agent ) {
			$details['agent'] = $agent;
		}
		if ( null !== $created ) {
			$details['createdAt'] = gmdate( DATE_ATOM, $created );
		}
		$parts = agents_a2a_message_parts( $message );
		if ( array() === $parts ) {
			continue;
		}
		$history[] = array(
			'kind'      => 'message',
			'messageId' => $id,
			'role'      => 'user' === $role ? 'user' : 'agent',
			'contextId' => $input['session_id'],
			'taskId'    => $input['session_id'],
			'parts'     => $parts,
			'metadata'  => (object) $details,
		);
	}
	return array(
		'history'       => $history,
		'message_count' => $count,
	);
}

/**
 * @param array<mixed> $metadata Transcript message metadata.
 * @param array<mixed>|null $question Normalized question.
 * @return array<string,mixed>
 */
function agents_a2a_interaction_metadata( array $metadata, ?array $question ): array {
	if ( null !== $question ) {
		return array( 'input_required' => $question );
	}
	$answer_to = $metadata['answer_to'] ?? $metadata['_agents_answer_to'] ?? null;
	return is_string( $answer_to ) ? array(
		'answer_to' => $answer_to,
		'author_id' => $metadata['author_id'] ?? null,
		'author'    => $metadata['author_display_name'] ?? null,
	) : array();
}

/**
 * Project text and durable file references from a transcript item.
 *
 * @param array<mixed> $message Saved message.
 * @return list<array<string,mixed>>
 */
function agents_a2a_message_parts( array $message ): array {
	if ( WP_Agent_Transcript_Visibility::is_tool_step( $message ) ) {
		return array(
			array(
				'kind' => 'data',
				'data' => (object) $message,
			),
		);
	}
	$text  = agents_api_scalar_to_string( $message['content'] ?? null );
	$parts = '' === $text ? array() : array(
		array(
			'kind' => 'text',
			'text' => $text,
		),
	);
	foreach ( WP_Agent_Message::url_attachments( $message['attachments'] ?? null ) as $file ) {
		$parts[] = array(
			'kind' => 'file',
			'file' => array_filter( array(
				'uri'      => $file['uri'] ?? $file['url'] ?? null,
				'name'     => $file['name'] ?? $file['filename'] ?? null,
				'mimeType' => $file['mimeType'] ?? $file['mediaType'] ?? $file['mime_type'] ?? $file['mime'] ?? null,
			), static fn( $value ): bool => null !== $value ),
		);
	}
	return $parts;
}

/** Map the canonical run lifecycle to internal (A2A 0.3) TaskState values; see agents_a2a_v1_state(). */
function agents_a2a_state( mixed $status ): string {
	return match ( $status ) {
		'queued', 'waiting_for_agent' => 'submitted',
		'running', 'cancelling' => 'working',
		'completed' => 'completed',
		'approval_required', 'runtime_tool_pending' => 'input-required',
		'cancelled', 'interrupted' => 'canceled',
		default => 'failed',
	};
}

/**
 * Try to reserve one waiting-stream slot on this machine for the current site.
 *
 * @return resource|null Close the handle to release the slot. Never unlink a slot file.
 */
function agents_a2a_try_waiting_stream_slot( int $limit ) {
	if ( $limit <= 0 || ! function_exists( 'flock' ) ) {
		return null;
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Local flock requires native handles. Missing files and creation races are handled without writing warnings to SSE.
	$temp = @realpath( get_temp_dir() );
	if ( false === $temp ) {
		return null;
	}
	$site = hash( 'sha256', ABSPATH . ':' . agents_a2a_site_workspace()->workspace_id );
	$dir  = $temp . '/agents-a2a-wait-' . $site;
	clearstatcache( true, $dir );
	$directory = @lstat( $dir );
	if ( false === $directory ) {
		@mkdir( $dir, 0700 );
		clearstatcache( true, $dir );
		$directory = @lstat( $dir );
	}
	// Require a private directory, not a symlink, before opening any slot paths.
	if ( false === $directory || 040700 !== ( $directory['mode'] & 0170777 ) || ! is_writable( $dir ) || ( function_exists( 'posix_geteuid' ) && posix_geteuid() !== $directory['uid'] ) ) {
		return null;
	}

	for ( $index = 0; $index < $limit; ++$index ) {
		$path = $dir . '/' . $index . '.lock';
		clearstatcache( true, $path );
		$file = @lstat( $path );
		// Exclusive creation refuses symlinks, including dangling ones. If another
		// request created the file first, check it before opening without truncation.
		$slot = false === $file ? @fopen( $path, 'x+e' ) : false;
		if ( false === $slot ) {
			clearstatcache( true, $path );
			$file = @lstat( $path );
			if ( false === $file || 0100000 !== ( $file['mode'] & 0170000 ) || $directory['uid'] !== $file['uid'] || 1 !== $file['nlink'] ) {
				return null;
			}
			$slot = @fopen( $path, 'r+e' );
			if ( false === $slot ) {
				return null;
			}
		}
		if ( @flock( $slot, LOCK_EX | LOCK_NB, $would_block ) ) {
			return $slot;
		}
		fclose( $slot );
		if ( ! $would_block ) {
			return null;
		}
	}

	// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	return null;
}

/**
 * Watch a queued turn without changing its durable state when the stream closes.
 *
 * The caller must send a Task with its ID before calling this function.
 *
 * @param array{status:array{state:string,timestamp:string,message?:array<string,mixed>}} $task Task snapshot.
 * @param array<string,mixed> $input Canonical input.
 * @param callable(array<string,mixed>):void $send Result writer.
 * @param array<string,mixed> $metadata Who answered, for a routed message.
 */
function agents_a2a_stream_status( string $task_id, string $context_id, array $task, array $input, callable $send, array $metadata = array() ): void {
	$update = static function ( array $status, bool $is_final ) use ( $task_id, $context_id, $send, $metadata ): void {
		$send( array(
			'kind'      => 'status-update',
			'taskId'    => $task_id,
			'contextId' => $context_id,
			'status'    => $status,
			'final'     => $is_final,
		) + ( array() === $metadata ? array() : array( 'metadata' => $metadata ) ) );
	};
	$status = $task['status'];
	if ( ! in_array( $status['state'], array( 'submitted', 'working' ), true ) ) {
		$update( $status, true );
		return;
	}

	/**
	 * Filters the maximum number of A2A requests waiting for queued replies per site and machine.
	 *
	 * @param int                 $limit Maximum waiting streams. Zero disables waiting.
	 * @param array<string,mixed> $input Canonical input.
	 */
	$slot = agents_a2a_try_waiting_stream_slot( agents_api_numeric_to_int( apply_filters( 'agents_a2a_max_waiting_streams', 2, $input ) ) );
	if ( null === $slot ) {
		// The caller already sent a Task. The client can poll GetTask without a waiting worker.
		return;
	}

	try {
		$seconds        = max( 0, min( 600, agents_api_numeric_to_int( apply_filters( 'agents_a2a_stream_timeout_seconds', 600, $input ) ) ) );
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
				$id = agents_api_scalar_to_string( $message['messageId'] ?? null );
				if ( 'agent' !== ( $message['role'] ?? null ) || ( $final && ( $status['message']['messageId'] ?? null ) === $id ) ) {
					continue; // Ingress is history only; the final status already carries its reply.
				}
				$version = wp_json_encode( $message );
				if ( ( $seen[ $id ] ?? null ) !== $version ) {
					$update( array( 'message' => $message ) + $status, false );
					$seen[ $id ] = $version;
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
	} finally {
		fclose( $slot ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the native handle releases the flock.
	}

	// Timeout is not a task transition. Poll GetTask (0.3: tasks/get) to continue.
}

/**
 * @param array{active_agents:list<string>,next_agents:list<string>,activity:list<array{agent:string,run_id:string,label:string}>,waiting_agents:list<array<string,mixed>>} $agents Working state from a readable conversation.
 * @return array<string,mixed>
 */
function agents_a2a_working_metadata( array $agents ): array {
	return array(
		'activeAgents'  => $agents['active_agents'],
		'nextAgents'    => $agents['next_agents'],
		'waitingAgents' => $agents['waiting_agents'],
		'activity'      => $agents['activity'],
	);
}

/**
 * Whether a (legacy-shaped) task state is terminal (spec §3.1.1).
 *
 * @param string $state A2A 0.3 or 1.0 task state.
 */
function agents_a2a_is_terminal_state( string $state ): bool {
	return in_array( agents_a2a_v1_state( $state ), array( 'TASK_STATE_COMPLETED', 'TASK_STATE_FAILED', 'TASK_STATE_CANCELED', 'TASK_STATE_REJECTED' ), true );
}

/**
 * Request cancellation of a task this principal can read on this agent (A2A 1.0 CancelTask).
 *
 * @param string              $run_id Task (run) id.
 * @param array<string,mixed> $scope  Canonical request scope.
 * @return array{kind:string,id:string,contextId:string,status:array{state:string,timestamp:string,message?:array<string,mixed>},history?:list<array<string,mixed>>}|\WP_Error Updated Task.
 */
function agents_a2a_cancel_task( string $run_id, array $scope ): array|\WP_Error {
	$task = agents_a2a_get_task( $run_id, $scope );
	if ( null === $task ) {
		return new \WP_Error( 'agents_a2a_task_not_found', 'Task not found.' );
	}
	if ( agents_a2a_is_terminal_state( $task['status']['state'] ) ) {
		return new \WP_Error( 'agents_a2a_task_not_cancelable', 'The task is in a terminal state and cannot be canceled.' );
	}

	// The canonical cancel ability honors host cancel handlers and run ownership.
	$result = agents_cancel_chat_run(
		array(
			'run_id'     => $run_id,
			'session_id' => $task['contextId'],
		) + $scope
	);
	if ( is_wp_error( $result ) ) {
		return 'agents_chat_run_not_found' === $result->get_error_code()
			? new \WP_Error( 'agents_a2a_task_not_found', 'Task not found.' )
			: $result;
	}

	// Re-read so the Task reflects the cancel handler's state transition.
	$canceled = agents_a2a_get_task( $run_id, $scope );
	return null === $canceled ? new \WP_Error( 'agents_a2a_task_not_found', 'Task not found.' ) : $canceled;
}

/*
 * A2A 1.0 wire projection (spec v1.0.1 §5.5, a2a.proto).
 *
 * Task, Message and event producers build the internal A2A 0.3 shape; these
 * helpers project it onto the 1.0 JSON (no `kind` discriminators, TASK_STATE_*
 * and ROLE_* enums, oneof member names for parts and stream events). Requests
 * are normalized the other way. When the legacy 0.3 path is removed, the
 * producers can emit 1.0 directly.
 */

/**
 * Map a task state to the 1.0 TaskState enum. Already-mapped values pass through.
 *
 * @param string $state A2A 0.3 or 1.0 task state.
 */
function agents_a2a_v1_state( string $state ): string {
	if ( str_starts_with( $state, 'TASK_STATE_' ) ) {
		return $state;
	}
	return match ( $state ) {
		'submitted' => 'TASK_STATE_SUBMITTED',
		'working' => 'TASK_STATE_WORKING',
		'completed' => 'TASK_STATE_COMPLETED',
		'failed' => 'TASK_STATE_FAILED',
		'canceled' => 'TASK_STATE_CANCELED',
		'input-required' => 'TASK_STATE_INPUT_REQUIRED',
		'rejected' => 'TASK_STATE_REJECTED',
		'auth-required' => 'TASK_STATE_AUTH_REQUIRED',
		default => 'TASK_STATE_UNSPECIFIED',
	};
}

/**
 * Map a message role to the 1.0 Role enum. Already-mapped values pass through.
 *
 * @param mixed $role A2A 0.3 or 1.0 role.
 */
function agents_a2a_v1_role( mixed $role ): string {
	return match ( $role ) {
		'user', 'ROLE_USER' => 'ROLE_USER',
		'agent', 'ROLE_AGENT' => 'ROLE_AGENT',
		default => 'ROLE_UNSPECIFIED',
	};
}

/**
 * Format a timestamp as UTC with a `Z` suffix (spec §5.6.1).
 *
 * @param mixed $timestamp ISO 8601 timestamp.
 */
function agents_a2a_v1_timestamp( mixed $timestamp ): mixed {
	$time = agents_a2a_utc_timestamp( $timestamp );
	return null === $time ? $timestamp : gmdate( 'Y-m-d\TH:i:s\Z', $time );
}

/**
 * Project a 0.3 Part onto the 1.0 Part oneof (`text`, `raw`, `url`, `data`).
 *
 * @param array<mixed> $part Part.
 * @return array<mixed>
 */
function agents_a2a_v1_part( array $part ): array {
	$kind = $part['kind'] ?? null;
	unset( $part['kind'] );
	if ( 'file' !== $kind ) {
		return $part;
	}

	$file = is_array( $part['file'] ?? null ) ? $part['file'] : array();
	unset( $part['file'] );
	$v1 = array_filter(
		array(
			'url'       => $file['uri'] ?? null,
			'raw'       => isset( $file['uri'] ) ? null : ( $file['bytes'] ?? null ),
			'filename'  => $file['name'] ?? null,
			'mediaType' => $file['mimeType'] ?? null,
		),
		static fn( $value ): bool => null !== $value
	);
	return $v1 + $part;
}

/**
 * Project a 0.3 Message onto the 1.0 Message.
 *
 * @param array<mixed> $message Message.
 * @return array<mixed>
 */
function agents_a2a_v1_message( array $message ): array {
	unset( $message['kind'] );
	$message['role']  = agents_a2a_v1_role( $message['role'] ?? null );
	$message['parts'] = array_map(
		static fn( $part ) => is_array( $part ) ? agents_a2a_v1_part( $part ) : $part,
		is_array( $message['parts'] ?? null ) ? array_values( $message['parts'] ) : array()
	);
	return $message;
}

/**
 * Project a 0.3 TaskStatus onto the 1.0 TaskStatus.
 *
 * @param array<mixed> $status Task status.
 * @return array<mixed>
 */
function agents_a2a_v1_status( array $status ): array {
	$status['state'] = agents_a2a_v1_state( \AgentsAPI\AI\agents_api_scalar_to_string( $status['state'] ?? null ) );
	if ( isset( $status['timestamp'] ) ) {
		$status['timestamp'] = agents_a2a_v1_timestamp( $status['timestamp'] );
	}
	if ( is_array( $status['message'] ?? null ) ) {
		$status['message'] = agents_a2a_v1_message( $status['message'] );
	}
	return $status;
}

/**
 * Build the reply artifact of a completed task; other states keep their status message.
 *
 * A2A 1.0 returns results as artifacts, not messages (spec §3.7). Streams use
 * the same artifact id.
 *
 * @param string       $task_id Task id.
 * @param array<mixed> $status  Task status.
 * @return array<string,mixed>|null
 */
function agents_a2a_reply_artifact( string $task_id, array $status ): ?array {
	$state = agents_a2a_v1_state( agents_api_scalar_to_string( $status['state'] ?? null ) );
	$parts = is_array( $status['message'] ?? null ) ? ( $status['message']['parts'] ?? null ) : null;
	return 'TASK_STATE_COMPLETED' !== $state || ! is_array( $parts ) || array() === $parts
		? null
		: array(
			'artifactId' => $task_id . '-reply',
			'parts'      => $parts,
		);
}

/**
 * Project a 0.3 Task onto the 1.0 Task, moving a completed reply into an artifact.
 *
 * @param array<mixed> $task Task.
 * @return array<mixed>
 */
function agents_a2a_v1_task( array $task ): array {
	unset( $task['kind'] );
	$status = is_array( $task['status'] ?? null ) ? $task['status'] : array();
	$reply  = agents_a2a_reply_artifact( agents_api_scalar_to_string( $task['id'] ?? null ), $status );
	if ( null !== $reply ) {
		$task['artifacts'] = array_merge( is_array( $task['artifacts'] ?? null ) ? $task['artifacts'] : array(), array( $reply ) );
		unset( $status['message'] );
	}
	$task['status'] = agents_a2a_v1_status( $status );
	if ( is_array( $task['history'] ?? null ) ) {
		$task['history'] = array_map(
			static fn( $message ) => is_array( $message ) ? agents_a2a_v1_message( $message ) : $message,
			array_values( $task['history'] )
		);
	}
	if ( is_array( $task['artifacts'] ?? null ) ) {
		$task['artifacts'] = array_map(
			static fn( $artifact ) => is_array( $artifact ) ? agents_a2a_v1_artifact( $artifact ) : $artifact,
			array_values( $task['artifacts'] )
		);
	}
	return $task;
}

/**
 * @param array<mixed> $artifact Artifact.
 * @return array<mixed>
 */
function agents_a2a_v1_artifact( array $artifact ): array {
	$artifact['parts'] = array_map(
		static fn( $part ) => is_array( $part ) ? agents_a2a_v1_part( $part ) : $part,
		is_array( $artifact['parts'] ?? null ) ? array_values( $artifact['parts'] ) : array()
	);
	return $artifact;
}

/**
 * Project a 0.3 stream result (`kind`-discriminated) onto a 1.0 StreamResponse.
 *
 * @param array<mixed> $result Task, Message, status-update or artifact-update.
 * @return array<string,mixed> `{task}`, `{message}`, `{statusUpdate}` or `{artifactUpdate}`.
 */
function agents_a2a_v1_stream_response( array $result ): array {
	$kind = $result['kind'] ?? 'task';
	unset( $result['kind'] );
	switch ( $kind ) {
		case 'status-update':
			// 1.0 has no `final`; the stream closes after a terminal or interrupted state.
			unset( $result['final'] );
			$result['status'] = agents_a2a_v1_status( is_array( $result['status'] ?? null ) ? $result['status'] : array() );
			return array( 'statusUpdate' => $result );
		case 'artifact-update':
			$result['artifact'] = agents_a2a_v1_artifact( is_array( $result['artifact'] ?? null ) ? $result['artifact'] : array() );
			return array( 'artifactUpdate' => $result );
		case 'message':
			return array( 'message' => agents_a2a_v1_message( $result ) );
		default:
			return array( 'task' => agents_a2a_v1_task( $result ) );
	}
}

/**
 * Normalize 1.0 SendMessageRequest params onto the internal 0.3 MessageSendParams shape.
 *
 * Parts are discriminated by their oneof member (`text`, `data`, `url`, `raw`).
 * Task ids are server-generated in 1.0 (spec §3.4.2), so `params.id` is not read.
 *
 * @param array<mixed> $params SendMessageRequest params.
 * @return array<mixed>
 */
function agents_a2a_v1_send_params( array $params ): array {
	unset( $params['id'] );
	if ( is_array( $params['message'] ?? null ) && is_array( $params['message']['parts'] ?? null ) ) {
		$params['message']['parts'] = array_map( __NAMESPACE__ . '\\agents_a2a_v1_inbound_part', array_values( $params['message']['parts'] ) );
	}
	return $params;
}

/**
 * Map one 1.0 Part onto the internal 0.3 Part shape.
 *
 * @param mixed $part 1.0 Part.
 * @return mixed
 */
function agents_a2a_v1_inbound_part( mixed $part ): mixed {
	if ( ! is_array( $part ) || isset( $part['kind'] ) ) {
		return $part;
	}
	if ( array_key_exists( 'text', $part ) ) {
		return array( 'kind' => 'text' ) + $part;
	}
	if ( array_key_exists( 'data', $part ) ) {
		return array( 'kind' => 'data' ) + $part;
	}
	if ( array_key_exists( 'url', $part ) || array_key_exists( 'raw', $part ) ) {
		return array(
			'kind' => 'file',
			'file' => array_filter(
				array(
					'name'     => $part['filename'] ?? null,
					'mimeType' => $part['mediaType'] ?? null,
					'uri'      => $part['url'] ?? null,
					'bytes'    => $part['raw'] ?? null,
				),
				static fn( $value ): bool => null !== $value
			),
		);
	}
	return $part;
}
