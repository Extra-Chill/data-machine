<?php
/**
 * Generic conversation session ability registrations.
 *
 * These abilities expose the host-provided WP_Agent_Conversation_Store to
 * frontend clients without coupling Agents API to a concrete table or product.
 *
 * Writers can use the agents_conversation_session_private_metadata_keys filter
 * (empty by default) to omit exact top-level string keys from ability output.
 * The keys remain available when writers read metadata directly from the store.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Message;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use function AgentsAPI\AI\Connectors\agents_a2a_cancel_task;
use function AgentsAPI\AI\Connectors\agents_a2a_get_task;
use function AgentsAPI\AI\Connectors\agents_a2a_list_tasks_from_params;
use function AgentsAPI\AI\Connectors\agents_a2a_v1_task;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_permission;
use const AgentsAPI\AI\Connectors\AGENTS_CHAT_JSONRPC_NAMESPACE;
use const AgentsAPI\AI\Connectors\AGENTS_CHAT_JSONRPC_VERSION;

defined( 'ABSPATH' ) || exit;

const AGENTS_LIST_TASKS_ABILITY                        = 'agents/list-tasks';
const AGENTS_GET_TASK_ABILITY                          = 'agents/get-task';
const AGENTS_CANCEL_TASK_ABILITY                       = 'agents/cancel-task';
const AGENTS_LIST_CONVERSATION_SESSIONS_ABILITY        = 'agents/list-conversation-sessions';
const AGENTS_SET_THREAD_FOLLOWING_ABILITY              = 'agents/set-thread-following';
const AGENTS_SEARCH_CONVERSATION_SESSIONS_ABILITY      = 'agents/search-conversation-sessions';
const AGENTS_GET_CONVERSATION_SESSION_ABILITY          = 'agents/get-conversation-session';
const AGENTS_APPEND_CONVERSATION_SESSION_ABILITY       = 'agents/append-conversation-session';
const AGENTS_CREATE_CONVERSATION_SESSION_ABILITY       = 'agents/create-conversation-session';
const AGENTS_UPDATE_CONVERSATION_SESSION_TITLE_ABILITY = 'agents/update-conversation-session-title';
const AGENTS_DELETE_CONVERSATION_SESSION_ABILITY       = 'agents/delete-conversation-session';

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
			AGENTS_LIST_TASKS_ABILITY                   => array(
				'label'               => 'List Tasks',
				'description'         => 'List readable conversations for an agent as A2A tasks, including channel information where available.',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'agent' ),
					'additionalProperties' => false,
					'properties'           => array(
						'agent'                => array(
							'type'    => 'string',
							'pattern' => '^[A-Za-z0-9._-]+$',
						),
						'workspace_id'         => array(
							'type'        => 'string',
							'description' => 'Optional host access scope, not the conversation workspace.',
						),
						'client_id'            => array(
							'type'        => 'string',
							'description' => 'Optional client identifier for scoped agent access.',
						),
						'contextId'            => array( 'type' => 'string' ),
						'pageSize'             => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
						),
						'pageToken'            => array( 'type' => 'string' ),
						'historyLength'        => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Number of recent messages to include, capped at 100.',
						),
						'statusTimestampAfter' => array(
							'type'        => 'string',
							'description' => 'ISO 8601 time. Only tasks whose status timestamp is at or after it.',
						),
						'protocolVersion'      => array(
							'type'        => 'string',
							'enum'        => array( '0.3', '1.0' ),
							'description' => 'A2A version of the result: 0.3, the default, lists conversations; 1.0 lists the caller\'s own turns.',
						),
						'status'               => array(
							'type'        => 'string',
							'description' => 'A2A 1.0 TaskState. Only tasks in that state.',
						),
						'includeArtifacts'     => array( 'type' => 'boolean' ),
						'tenant'               => array( 'type' => 'string' ),
					),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'required'             => array( 'tasks', 'nextPageToken', 'pageSize', 'totalSize' ),
					'additionalProperties' => false,
					'properties'           => array(
						'tasks'         => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'nextPageToken' => array( 'type' => 'string' ),
						'pageSize'      => array( 'type' => 'integer' ),
						'totalSize'     => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => __NAMESPACE__ . '\\agents_list_tasks',
				'permission_callback' => __NAMESPACE__ . '\\agents_list_tasks_permission',
				'annotations'         => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			AGENTS_GET_TASK_ABILITY                     => array(
				'label'               => 'Get Task',
				'description'         => 'Read one of the caller\'s turns with an agent as an A2A 1.0 Task.',
				'input_schema'        => agents_task_input_schema(),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => __NAMESPACE__ . '\\agents_get_task',
				'permission_callback' => __NAMESPACE__ . '\\agents_get_task_permission',
				'annotations'         => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			AGENTS_CANCEL_TASK_ABILITY                  => array(
				'label'               => 'Cancel Task',
				'description'         => 'Request cancellation of one of the caller\'s turns with an agent. Returns the updated A2A 1.0 Task.',
				'input_schema'        => agents_task_input_schema(),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => __NAMESPACE__ . '\\agents_cancel_task',
				'permission_callback' => __NAMESPACE__ . '\\agents_cancel_task_permission',
				'annotations'         => array(
					'destructive' => true,
					'idempotent'  => false,
				),
			),
			AGENTS_LIST_CONVERSATION_SESSIONS_ABILITY   => array(
				'label'            => 'List Conversation Sessions',
				'description'      => 'List conversation sessions in a workspace. Native channel threads report is_following for the caller. Set followed_only to return only followed threads in the selected channel, or include_main to include its main conversation in the full list.',
				'input_schema'     => agents_conversation_sessions_list_input_schema(),
				'output_schema'    => agents_conversation_sessions_list_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_list_conversation_sessions',
				'annotations'      => array( 'idempotent' => true ),
			),
			AGENTS_SET_THREAD_FOLLOWING_ABILITY         => array(
				'label'            => 'Set Thread Following',
				'description'      => 'Set whether the signed-in caller follows a readable native channel thread by session_id and return its is_following value.',
				'input_schema'     => agents_thread_following_input_schema(),
				'output_schema'    => array(
					'type'       => 'object',
					'required'   => array( 'is_following' ),
					'properties' => array( 'is_following' => array( 'type' => 'boolean' ) ),
				),
				'execute_callback' => __NAMESPACE__ . '\\agents_set_thread_following',
				'annotations'      => array( 'idempotent' => true ),
			),
			AGENTS_SEARCH_CONVERSATION_SESSIONS_ABILITY => array(
				'label'               => 'Search Conversation Sessions',
				'description'         => 'Search past messages and session titles across conversations the current principal can read.',
				'input_schema'        => agents_conversation_sessions_search_input_schema(),
				'output_schema'       => agents_conversation_sessions_search_output_schema(),
				'execute_callback'    => __NAMESPACE__ . '\\agents_search_conversation_sessions',
				'permission_callback' => __NAMESPACE__ . '\\agents_search_conversation_sessions_permission',
				'annotations'         => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			AGENTS_GET_CONVERSATION_SESSION_ABILITY     => array(
				'label'            => 'Get Conversation Session',
				'description'      => 'Read a page of messages from an accessible conversation session, including thread summaries on messages in a channel’s main conversation.',
				'input_schema'     => agents_conversation_session_page_input_schema(),
				'output_schema'    => agents_conversation_session_output_schema( true ),
				'execute_callback' => __NAMESPACE__ . '\\agents_get_conversation_session',
				'annotations'      => array( 'idempotent' => true ),
			),
			AGENTS_APPEND_CONVERSATION_SESSION_ABILITY  => array(
				'label'            => 'Append Conversation Session Messages',
				'description'      => 'Append a page of messages to a session owned by the current principal. Messages whose `id` already exists in the session are skipped, so replays are safe.',
				'input_schema'     => agents_conversation_session_append_input_schema(),
				'output_schema'    => agents_conversation_session_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_append_conversation_session',
				'annotations'      => array( 'idempotent' => false ),
			),
			AGENTS_CREATE_CONVERSATION_SESSION_ABILITY  => array(
				'label'            => 'Create Conversation Session',
				'description'      => 'Create an empty session in a workspace. With main set to true, return or create the native channel’s main conversation. With parent_session_id and origin_item_id, return or create the thread for a message in that main conversation.',
				'input_schema'     => agents_conversation_sessions_create_input_schema(),
				'output_schema'    => agents_conversation_session_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_create_conversation_session',
				'annotations'      => array(
					'destructive' => true,
					'idempotent'  => false,
				),
			),
			AGENTS_UPDATE_CONVERSATION_SESSION_TITLE_ABILITY => array(
				'label'            => 'Update Conversation Session Title',
				'description'      => 'Update the stored display title for a conversation session owned by the current principal.',
				'input_schema'     => agents_conversation_sessions_update_title_input_schema(),
				'output_schema'    => agents_conversation_session_output_schema(),
				'execute_callback' => __NAMESPACE__ . '\\agents_update_conversation_session_title',
				'annotations'      => array(
					'destructive' => true,
					'idempotent'  => false,
				),
			),
			AGENTS_DELETE_CONVERSATION_SESSION_ABILITY  => array(
				'label'            => 'Delete Conversation Session',
				'description'      => 'Delete a conversation session owned by the current principal.',
				'input_schema'     => agents_conversation_session_id_input_schema(),
				'output_schema'    => array(
					'type'       => 'object',
					'required'   => array( 'deleted' ),
					'properties' => array( 'deleted' => array( 'type' => 'boolean' ) ),
				),
				'execute_callback' => __NAMESPACE__ . '\\agents_delete_conversation_session',
				'annotations'      => array(
					'destructive' => true,
					'idempotent'  => true,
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
					'permission_callback' => $args['permission_callback'] ?? __NAMESPACE__ . '\\agents_conversation_sessions_permission',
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
 * Adapt a ListTasks ability call to the JSON-RPC permission contract, including
 * the route-specific filter and its request argument.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_list_tasks_permission( array $input ): bool|\WP_Error {
	return agents_task_permission( $input, 'ListTasks', agents_list_tasks_ability_params( $input ) );
}

/** @param array<string,mixed> $input Ability input. */
function agents_get_task_permission( array $input ): bool|\WP_Error {
	return agents_task_permission( $input, 'GetTask' );
}

/** @param array<string,mixed> $input Ability input. */
function agents_cancel_task_permission( array $input ): bool|\WP_Error {
	return agents_task_permission( $input, 'CancelTask' );
}

/**
 * Apply the JSON-RPC permission contract to a task ability call.
 *
 * @param array<string,mixed>      $input  Ability input.
 * @param string                   $method A2A method the ability stands for.
 * @param array<string,mixed>|null $params Method params; the task ID when null.
 */
function agents_task_permission( array $input, string $method, ?array $params = null ): bool|\WP_Error {
	$agent   = agents_conversation_sessions_string_value( $input['agent'] ?? null );
	$request = new \WP_REST_Request( 'POST', '/' . AGENTS_CHAT_JSONRPC_NAMESPACE . '/agent/' . $agent );
	$request->set_url_params( array( 'agent_id' => $agent ) );
	$request->set_query_params( array_intersect_key( $input, array_flip( array( 'workspace_id', 'client_id' ) ) ) );
	$request->set_header( 'Content-Type', 'application/json' );
	if ( 'ListTasks' !== $method || '1.0' === ( $input['protocolVersion'] ?? null ) ) {
		$request->set_header( 'A2A-Version', '1.0' );
	}
	$request->set_body( (string) wp_json_encode( array(
		'jsonrpc' => AGENTS_CHAT_JSONRPC_VERSION,
		'method'  => $method,
		'params'  => (object) ( $params ?? array( 'id' => $input['id'] ?? null ) ),
	) ) );
	return agents_chat_jsonrpc_permission( $request );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_list_tasks( array $input ): array|\WP_Error {
	$version = '1.0' === ( $input['protocolVersion'] ?? null ) ? '1.0' : '0.3';
	$result  = agents_a2a_list_tasks_from_params( agents_list_tasks_ability_params( $input ), agents_task_scope( $input ), $version );
	if ( '1.0' === $version && ! is_wp_error( $result ) ) {
		$result['tasks'] = array_map( static fn( $task ): array => agents_a2a_v1_task( is_array( $task ) ? $task : array() ), is_array( $result['tasks'] ?? null ) ? array_values( $result['tasks'] ) : array() );
	}
	if ( is_wp_error( $result ) && 'agents_a2a_list_tasks_invalid_params' !== $result->get_error_code() ) {
		return new \WP_Error( 'agents_a2a_list_tasks_failed', 'Could not list conversation tasks.', array( 'status' => 500 ) );
	}
	return $result;
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>
 */
function agents_task_scope( array $input ): array {
	return array(
		'agent'        => sanitize_title( agents_conversation_sessions_string_value( $input['agent'] ?? null ) ),
		'workspace_id' => $input['workspace_id'] ?? null,
		'client_id'    => $input['client_id'] ?? null,
	);
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<mixed>|\WP_Error
 */
function agents_get_task( array $input ): array|\WP_Error {
	$task = agents_a2a_get_task( agents_conversation_sessions_string_value( $input['id'] ?? null ), agents_task_scope( $input ) );
	return null === $task ? new \WP_Error( 'agents_a2a_task_not_found', 'Task not found.', array( 'status' => 404 ) ) : agents_a2a_v1_task( $task );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<mixed>|\WP_Error
 */
function agents_cancel_task( array $input ): array|\WP_Error {
	$task = agents_a2a_cancel_task( agents_conversation_sessions_string_value( $input['id'] ?? null ), agents_task_scope( $input ) );
	if ( ! is_wp_error( $task ) ) {
		return agents_a2a_v1_task( $task );
	}
	$status = array(
		'agents_a2a_task_not_found'      => 404,
		'agents_a2a_task_not_cancelable' => 409,
	)[ $task->get_error_code() ] ?? null;
	return null === $status ? $task : new \WP_Error( $task->get_error_code(), $task->get_error_message(), array( 'status' => $status ) );
}

/** @return array<string,mixed> */
function agents_task_input_schema(): array {
	return array(
		'type'                 => 'object',
		'required'             => array( 'agent', 'id' ),
		'additionalProperties' => false,
		'properties'           => array(
			'agent'        => array(
				'type'    => 'string',
				'pattern' => '^[A-Za-z0-9._-]+$',
			),
			'id'           => array( 'type' => 'string' ),
			'workspace_id' => array( 'type' => 'string' ),
			'client_id'    => array( 'type' => 'string' ),
		),
	);
}

/**
 * Decode GET query strings before applying the shared A2A params validation.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>
 */
function agents_list_tasks_ability_params( array $input ): array {
	unset( $input['agent'], $input['workspace_id'], $input['client_id'], $input['protocolVersion'] );
	if ( isset( $input['includeArtifacts'] ) && ! is_bool( $input['includeArtifacts'] ) ) {
		$input['includeArtifacts'] = in_array( $input['includeArtifacts'], array( 1, '1', 'true' ), true );
	}
	foreach ( array( 'pageSize', 'historyLength' ) as $field ) {
		$value = $input[ $field ] ?? null;
		if ( is_string( $value ) && (string) (int) $value === $value ) {
			$input[ $field ] = (int) $value;
		}
	}
	return $input;
}

/**
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|\WP_Error
 */
function agents_list_conversation_sessions( array $input ) {
	$added_only = true === ( $input['added_only'] ?? false );
	if ( $added_only ) {
		$principal = agents_conversation_sessions_principal( $input );
		if ( null === $principal || ! WP_Agent_Channel_Owner_Access::is_site_user( $principal ) ) {
			return array( 'sessions' => array() );
		}
		// This view is always across owners, for the authenticated caller.
		unset( $input['session_owner'] );
		if ( is_array( $input['client_context'] ?? null ) ) {
			unset( $input['client_context']['session_owner'] );
		}
		$input['principal'] = $principal;
	}
	$context = agents_conversation_sessions_context( $input );
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	$workspace = agents_conversation_sessions_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}

	$args = array(
		'limit'  => 50,
		'offset' => 0,
	);
	if ( isset( $input['limit'] ) ) {
		$args['limit'] = max( 1, min( 100, agents_conversation_sessions_int_value( $input['limit'] ) ) );
	}
	if ( isset( $input['offset'] ) ) {
		$args['offset'] = max( 0, agents_conversation_sessions_int_value( $input['offset'] ) );
	}
	if ( isset( $input['agent'] ) ) {
		$args['agent_slug'] = agents_conversation_sessions_string_value( $input['agent'] );
		// Set by ListTasks, which checks who is in the conversations that have no agent.
		$args['include_unassigned'] = true === ( $input['include_unassigned'] ?? false );
	}
	if ( isset( $input['context'] ) ) {
		$args['context'] = agents_conversation_sessions_string_value( $input['context'] );
	}

	foreach ( array( 'scope', 'parent_session_id' ) as $filter ) {
		if ( isset( $input[ $filter ] ) ) {
			$args[ $filter ] = agents_conversation_sessions_string_value( $input[ $filter ] );
		}
	}

	$args['include_main'] = true === ( $input['include_main'] ?? false );
	if ( $added_only ) {
		$args['followed_only'] = true === ( $input['followed_only'] ?? false );
		$store                 = $context['store'];
		$sessions              = $store instanceof WP_Agent_Table_Conversation_Store
			? $store->list_added_sessions( $workspace, $context['principal'], $args )
			: array();
		return array( 'sessions' => agents_conversation_sessions_viewer_access( agents_conversation_sessions_with_working_agents( $sessions, $input ), $context['principal'], $input ) );
	}
	if ( $context['store'] instanceof WP_Agent_Table_Conversation_Store && WP_Agent_Channel_Owner_Access::is_site_user( $context['principal'] ) ) {
		$args['following_user_id'] = $context['principal']->acting_user_id;
	}
	if ( true === ( $input['followed_only'] ?? false ) ) {
		if ( ! isset( $args['following_user_id'] ) || WP_Agent_Channel_Owner_Access::OWNER_TYPE !== $context['owner']['type'] ) {
			return array( 'sessions' => array() );
		}
		$args['followed_only'] = true;
	}

	$slug = WP_Agent_Channel_Owner_Access::OWNER_TYPE === $context['owner']['type'] ? WP_Agent_Channel_Owner_Access::principal_agent_slug( $context['principal'] ) : null;
	if ( null !== $slug ) {
		if ( isset( $args['agent_slug'] ) && $slug !== $args['agent_slug'] ) {
			return array( 'sessions' => array() );
		}
		$args['agent_slug']       = $slug;
		$args['exact_agent_slug'] = true;
	}
	$sessions = agents_conversation_sessions_list_for_owner( $context['store'], $workspace, $context['owner'], $args );
	if ( is_wp_error( $sessions ) ) {
		return $sessions;
	}

	if ( null !== $slug ) {
		$sessions = array_values( array_filter( $sessions, static fn( array $session ): bool => ( $session['agent_slug'] ?? null ) === $slug ) );
	}
	$sessions = agents_conversation_sessions_with_working_agents( $sessions, $input );
	if ( WP_Agent_Channel_Owner_Access::OWNER_TYPE === $context['owner']['type'] ) {
		$sessions = agents_conversation_sessions_viewer_access( $sessions, $context['principal'], $input );
	}
	return array( 'sessions' => $sessions );
}

/**
 * Add whether the signed-in caller can leave each channel conversation, by the rule removing a member applies.
 *
 * @param list<array<string,mixed>>    $sessions  Readable sessions.
 * @param WP_Agent_Execution_Principal $principal Caller.
 * @param array<string,mixed>          $input     Ability input that identified the caller.
 * @return list<array<string,mixed>>
 */
function agents_conversation_sessions_viewer_access( array $sessions, WP_Agent_Execution_Principal $principal, array $input ): array {
	$person = WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN !== $principal->auth_source && $principal->acting_user_id > 0;
	$member = 'user:' . $principal->acting_user_id;
	$store  = new WP_Agent_Conversation_Member_Store();
	$ids    = array_map( __NAMESPACE__ . '\\agents_conversation_sessions_string_value', array_column( $sessions, 'session_id' ) );
	$ready  = $person && array() !== $ids && WP_Agent_Conversation_Member_Store::enabled() && $store->maybe_install_schema();
	$local  = $ready ? $store->local_members_batch( 'session', $ids ) : array();
	foreach ( $sessions as $index => $session ) {
		$id    = agents_conversation_sessions_string_value( $session['session_id'] ?? '' );
		$leave = array(
			'scope'     => array(
				'type' => 'session',
				'id'   => $id,
			),
			'member'    => $member,
			'operation' => 'remove',
		);

		$leaving = isset( $local[ $id ][ $member ] ) ? agents_member_scope( $leave + $input, true, false, true ) : null;

		$sessions[ $index ]['viewer_access'] = $person ? array(
			'member'    => $member,
			'can_leave' => is_array( $leaving ) && true === ( $leaving['leaving'] ?? false ),
		) : null;
	}
	return $sessions;
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_set_thread_following( array $input ): array|\WP_Error {
	$context = agents_conversation_sessions_context( $input );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	if ( ! WP_Agent_Channel_Owner_Access::is_site_user( $context['principal'] ) ) {
		return new \WP_Error( 'agents_thread_following_user_required', 'Following requires a signed-in user.', array( 'status' => 403 ) );
	}
	$following = $input['following'] ?? null;
	if ( ! is_bool( $following ) ) {
		return new \WP_Error( 'agents_thread_following_invalid_input', 'Following must be true or false.', array( 'status' => 400 ) );
	}
	$session_id = agents_conversation_sessions_string_value( $input['session_id'] ?? '' );
	$session    = agents_conversation_sessions_owned_session( $session_id, $context );
	if ( is_wp_error( $session ) ) {
		return $session;
	}
	$owner   = agents_conversation_sessions_row_owner( $session );
	$channel = WP_Agent_Channel_Owner_Access::OWNER_TYPE === ( $owner['type'] ?? null ) ? WP_Agent_Channel_Owner_Access::store()?->get_channel( (int) $owner['key'] ) : null;
	if ( ! $context['store'] instanceof WP_Agent_Table_Conversation_Store || null === $owner || '' !== ( $channel['connector'] ?? null ) || $session['session_id'] === $channel['main_session_id'] ) {
		return new \WP_Error( 'agents_thread_following_requires_thread', 'Only native channel threads can be followed.', array( 'status' => 400 ) );
	}
	if ( ! $context['store']->set_thread_following( agents_conversation_sessions_string_value( $session['session_id'] ), $owner, $context['principal']->acting_user_id, $following ) ) {
		return new \WP_Error( 'agents_thread_following_failed', 'The conversation store did not update thread following.' );
	}
	return array( 'is_following' => $following );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_search_conversation_sessions( array $input ) {
	$input   = agents_conversation_search_input_with_principal( $input );
	$context = agents_conversation_sessions_context( $input );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	$workspace = agents_conversation_sessions_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}
	$query = trim( agents_conversation_sessions_string_value( $input['query'] ?? '' ) );
	if ( '' === $query ) {
		return new \WP_Error( 'agents_conversation_session_invalid_query', 'Search requires a non-empty query.', array( 'status' => 400 ) );
	}

	$args = array(
		'limit'  => max( 1, min( 100, agents_conversation_sessions_int_value( $input['limit'] ?? 20 ) ) ),
		'offset' => max( 0, agents_conversation_sessions_int_value( $input['offset'] ?? 0 ) ),
	);
	foreach ( array(
		'agent'      => 'agent_slug',
		'context'    => 'context',
		'since'      => 'since',
		'until'      => 'until',
		'connector'  => 'connector',
		'channel_id' => 'channel_id',
	) as $field => $filter ) {
		if ( isset( $input[ $field ] ) ) {
			$args[ $filter ] = agents_conversation_sessions_string_value( $input[ $field ] );
		}
	}

	$store = $context['store'];
	$owner = $context['owner'];
	if ( ! $context['explicit_owner'] && $store instanceof WP_Agent_Table_Conversation_Store ) {
		$principal = $context['principal'];
		$channels  = WP_Agent_Channel_Owner_Access::store();
		$owners    = array( $owner );
		$slug      = null;
		$ids       = array();
		if ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
			$slug = WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal );
			if ( null === $slug ) {
				return array( 'hits' => array() );
			}
			$ids = $channels?->channel_ids( $slug ) ?? array();
		} elseif ( WP_Agent_Execution_Principal::OWNER_TYPE_USER === $owner['type'] ) {
			$ids = WP_Agent_Channel_Owner_Access::readable_channel_ids( $principal );
		}
		foreach ( $ids as $id ) {
			$owners[] = array(
				'type' => WP_Agent_Channel_Owner_Access::OWNER_TYPE,
				'key'  => (string) $id,
			);
		}
		return array( 'hits' => $store->search_messages_for_owners( $workspace, $owners, $query, $args, $slug, $principal ) );
	}

	if ( ! $store instanceof WP_Agent_Table_Conversation_Store && ( isset( $args['connector'] ) || isset( $args['channel_id'] ) ) ) {
		return new \WP_Error( 'agents_conversation_session_search_unsupported', 'The registered conversation store does not support channel search filters.', array( 'status' => 501 ) );
	}
	if ( $store instanceof WP_Agent_Principal_Searchable_Conversation_Store ) {
		$slug = WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] ? WP_Agent_Channel_Owner_Access::principal_agent_slug( $context['principal'] ) : null;
		if ( null !== $slug ) {
			if ( isset( $args['agent_slug'] ) && $slug !== $args['agent_slug'] ) {
				return array( 'hits' => array() );
			}
			$args['agent_slug']       = $slug;
			$args['exact_agent_slug'] = true;
		}
		$hits = $store instanceof WP_Agent_Table_Conversation_Store
			? $store->search_messages_for_owners( $workspace, array( $owner ), $query, $args, null, $context['principal'] )
			: agents_conversation_search_visible_hits( $store, $store->search_messages_for_owner( $workspace, $owner, $query, $args ), $context['principal'] );
		return array( 'hits' => null === $slug ? $hits : array_values( array_filter( $hits, static fn( array $hit ): bool => $slug === $hit['agent_slug'] ) ) );
	}
	$user_id = (int) $owner['key'];
	if ( $store instanceof WP_Agent_Searchable_Conversation_Store && WP_Agent_Execution_Principal::OWNER_TYPE_USER === $owner['type'] && $user_id > 0 && (string) $user_id === $owner['key'] ) {
		return array( 'hits' => agents_conversation_search_visible_hits( $store, $store->search_messages( $workspace, $user_id, $query, $args ), $context['principal'] ) );
	}
	return new \WP_Error( 'agents_conversation_session_search_unsupported', 'The registered conversation store does not support search for this owner.', array( 'status' => 501 ) );
}

/**
 * Custom stores return hits without visibility information. Resolve each hit
 * against the transcript and fail closed if the item cannot be identified.
 *
 * @template T of array{session_id:string,item_id:string}
 * @param WP_Agent_Conversation_Store $store Search backend.
 * @param list<T> $hits Ranked hits.
 * @return list<T>
 */
function agents_conversation_search_visible_hits( WP_Agent_Conversation_Store $store, array $hits, WP_Agent_Execution_Principal $viewer ): array {
	$sessions = array();
	$visible  = array();
	foreach ( $hits as $hit ) {
		$id = $hit['session_id'];
		if ( ! isset( $sessions[ $id ] ) ) {
			$row             = $store->get_session( $id );
			$sessions[ $id ] = array();
			foreach ( WP_Agent_Transcript_Visibility::project( is_array( $row['messages'] ?? null ) ? $row['messages'] : array(), $viewer ) as $message ) {
				if ( is_array( $message ) && is_string( $message['id'] ?? null ) ) {
					$sessions[ $id ][ $message['id'] ] = ! WP_Agent_Transcript_Visibility::details_withheld( $message );
				}
			}
		}
		if ( ! empty( $sessions[ $id ][ $hit['item_id'] ] ) ) {
			$visible[] = $hit;
		}
	}
	return $visible;
}

/** @param array<string,mixed> $input Ability input. */
function agents_search_conversation_sessions_permission( array $input ): bool {
	return agents_conversation_sessions_permission( agents_conversation_search_input_with_principal( $input ) );
}

/**
 * Bind in-turn calls to the trusted execution principal, never a model argument.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>
 */
function agents_conversation_search_input_with_principal( array $input ): array {
	$principal = WP_Agent_Ability_Dispatcher::current_model_principal();
	return null === $principal ? $input : array( 'principal' => $principal ) + $input;
}

/**
 * The agents working on a conversation now, and those whose turn comes after.
 *
 * @param string              $session_id Conversation the caller may read.
 * @param array<string,mixed> $input      Canonical input.
 * @return array{active_agents:list<string>,next_agents:list<string>,activity:list<array{agent:string,run_id:string,label:string}>,waiting_agents:list<array<string,mixed>>}
 */
function agents_conversation_session_working_agents( string $session_id, array $input ): array {
	return agents_conversation_sessions_working_agents( array( $session_id ), $input )[ $session_id ];
}

/**
 * @param array<array<string,mixed>> $sessions Readable session rows.
 * @param array<string,mixed>        $input    Canonical input.
 * @return list<array<string,mixed>>
 */
function agents_conversation_sessions_with_working_agents( array $sessions, array $input ): array {
	$summaries = array_values( array_map( __NAMESPACE__ . '\\agents_conversation_session_summary', $sessions ) );
	$agents    = agents_conversation_sessions_working_agents( array_map( __NAMESPACE__ . '\\agents_conversation_sessions_string_value', array_column( $summaries, 'session_id' ) ), $input );
	foreach ( $summaries as &$session ) {
		$session = $agents[ agents_conversation_sessions_string_value( $session['session_id'] ) ] + $session;
	}
	return $summaries;
}

/**
 * @param list<string>        $session_ids Conversations the caller may read.
 * @param array<string,mixed> $input       Canonical input.
 * @return array<string,array{active_agents:list<string>,next_agents:list<string>,activity:list<array{agent:string,run_id:string,label:string}>,waiting_agents:list<array<string,mixed>>}> By session ID.
 */
function agents_conversation_sessions_working_agents( array $session_ids, array $input ): array {
	// Like a chat turn, use the site's runs unless the caller names a workspace.
	$workspace = isset( $input['workspace'] ) ? agents_conversation_sessions_workspace( $input ) : null;
	try {
		return WP_Agent_Chat_Run_Control::sessions_agents( $session_ids, $workspace instanceof WP_Agent_Workspace_Scope ? $workspace : null );
	} catch ( \RuntimeException $error ) {
		// The run store can't read this workspace. The conversations still can be.
		return array_fill_keys( $session_ids, array(
			'active_agents' => array(),
			'next_agents'   => array(),
			'waiting_agents' => array(),
			'activity'      => array(),
		) );
	}
}

/**
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|\WP_Error
 */
function agents_get_conversation_session( array $input ) {
	$input   = agents_conversation_search_input_with_principal( $input );
	$context = agents_conversation_sessions_context( $input );
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	$session = agents_conversation_sessions_owned_session( agents_conversation_sessions_string_value( $input['session_id'] ?? '' ), $context );
	if ( is_wp_error( $session ) ) {
		return $session;
	}

	$page = $context['store']->read_messages(
		agents_conversation_sessions_string_value( $session['session_id'] ?? '' ),
		max( 0, agents_conversation_sessions_int_value( $input['cursor'] ?? 0 ) ),
		max( 1, min( 100, agents_conversation_sessions_int_value( $input['limit'] ?? 50 ) ) )
	);
	if ( is_wp_error( $page ) ) {
		return $page;
	}
	if ( null === $page ) {
		return new \WP_Error( 'agents_conversation_session_not_found', 'Conversation session not found.', array( 'status' => 404 ) );
	}
	$session_id = agents_conversation_sessions_string_value( $session['session_id'] ?? '' );
	$questions  = null;
	foreach ( $page['messages'] as &$message ) {
		if ( ! is_array( $message ) ) {
			continue;
		}
		$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		if ( 'input_required' === ( $message['type'] ?? null ) ) {
			if ( null !== WP_Agent_Message::input_question( $message ) && null === $questions ) {
				$transcript = $context['store']->get_session( $session_id );
				$messages   = is_array( $transcript['messages'] ?? null ) ? $transcript['messages'] : array();
				$run_scope  = isset( $input['workspace'] ) ? agents_conversation_sessions_workspace( $input ) : null;
				try {
					$questions = WP_Agent_Chat_Run_Control::session_questions( $session_id, $messages, $run_scope instanceof WP_Agent_Workspace_Scope ? $run_scope : null );
				} catch ( \RuntimeException $error ) {
					// The transcript can still be read if this run store is unavailable.
					$questions = array();
				}
			}
			$id = agents_conversation_sessions_string_value( $message['id'] ?? '' );
			unset( $metadata['input_required'] );
			if ( isset( $questions[ $id ] ) ) {
				$metadata['input_required'] = $questions[ $id ];
			} else {
				$message['type'] = 'text';
			}
			if ( 'tool' === ( $message['role'] ?? null ) ) {
				$message['role'] = 'assistant';
			}
			$message['metadata'] = $metadata;
		}
		if ( 'user' === ( $message['role'] ?? null ) && is_string( $metadata['_agents_answer_to'] ?? null ) ) {
			$metadata['answer_to'] = $metadata['_agents_answer_to'];
			unset( $metadata['_agents_answer_to'] );
			$message['metadata'] = $metadata;
		}
	}
	unset( $message );
	$owner = agents_conversation_sessions_row_owner( $session );
	if ( WP_Agent_Channel_Owner_Access::OWNER_TYPE === ( $owner['type'] ?? null ) ) {
		$main_id = WP_Agent_Channel_Owner_Access::store()?->main_session_id( (int) $owner['key'] );
		if ( null !== $main_id && ( $session['session_id'] ?? null ) === $main_id ) {
			$session['is_main'] = true;
			if ( $context['store'] instanceof WP_Agent_Table_Conversation_Store ) {
				$page['messages'] = $context['store']->with_message_threads( $main_id, $page['messages'], $context['principal'] );
			}
		}
	}
	$principal = $context['principal'];
	$workspace = agents_conversation_sessions_workspace( $context['input'] );
	$binding   = WP_Agent_Ability_Dispatcher::current_chat_claim();
	$scope     = null !== $binding ? $binding['workspace'] : ( isset( $input['workspace'] ) && ! is_wp_error( $workspace ) ? $workspace : null );
	$claim     = WP_Agent_Chat_Run_Control::transcript_read_claim( $session_id, $binding['run_id'] ?? $input['run_id'] ?? null, $binding['token'] ?? $input['claim_token'] ?? null, $scope );
	$requester = null !== $claim ? WP_Agent_Transcript_Visibility::requester( $claim, $session ) : null;
	$run_id    = $claim['run_id'] ?? null;
	$session   = agents_conversation_session_full( $page + $session, $principal, $context['store'], is_wp_error( $workspace ) ? null : $workspace, $requester, $run_id );
	if ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
		$slug              = WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal );
		$session['viewer'] = null === $slug ? null : 'agent:' . $slug;
	} else {
		$session['viewer'] = $principal->acting_user_id > 0 ? 'user:' . $principal->acting_user_id : null;
	}
	$agents = agents_conversation_session_working_agents( agents_conversation_sessions_string_value( $session['session_id'] ), $input );
	return array( 'session' => $agents + $session );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_append_conversation_session( array $input ) {
	$context = agents_conversation_sessions_context( $input, 'append' );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	$session = agents_conversation_sessions_owned_session( agents_conversation_sessions_string_value( $input['session_id'] ?? '' ), $context );
	if ( is_wp_error( $session ) ) {
		return $session;
	}
	$messages = $input['messages'] ?? null;
	if ( ! is_array( $messages ) || ! array_is_list( $messages ) || count( $messages ) < 1 || count( $messages ) > 100 ) {
		return new \WP_Error( 'agents_conversation_session_invalid_page', 'Supply a page of 1 to 100 message objects.', array( 'status' => 400 ) );
	}
	$page = array();
	foreach ( $messages as $message ) {
		$item = agents_conversation_sessions_array_value( $message );
		if ( array() === $item ) {
			return new \WP_Error( 'agents_conversation_session_invalid_page', 'Supply a page of 1 to 100 message objects.', array( 'status' => 400 ) );
		}
		$page[] = $item;
	}
	$session_id = agents_conversation_sessions_string_value( $session['session_id'] ?? '' );
	$store      = $context['store'];
	$owner      = agents_conversation_sessions_row_owner( $session ) ?? $context['owner'];
	$slug       = WP_Agent_Channel_Owner_Access::principal_agent_slug( $context['principal'] );
	$trusted    = null !== $slug && ( $session['agent_slug'] ?? null ) === $slug;
	$site_user  = ! $trusted && $store instanceof WP_Agent_Table_Conversation_Store && WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] && WP_Agent_Channel_Owner_Access::is_site_user( $context['principal'] );
	foreach ( $page as &$item ) {
		if ( is_array( $item['metadata'] ?? null ) ) {
			unset( $item['metadata']['_agents_send_origin'], $item['metadata']['_agents_sent'], $item['metadata']['origin'], $item['metadata']['sent'] );
			// Recorder author claims may backfill people, but never grant access to another agent.
			if ( ! $trusted || ( $item['metadata']['agent_slug'] ?? null ) !== $slug ) {
				unset( $item['metadata']['agent_slug'] );
			}
			if ( ! $trusted ) {
				unset( $item['metadata']['author_id'], $item['metadata']['author_display_name'], $item['metadata']['author_is_bot'] );
			}
		}
		if ( $site_user && 'user' === ( $item['role'] ?? null ) ) {
			$metadata              = is_array( $item['metadata'] ?? null ) ? $item['metadata'] : array();
			$metadata['author_id'] = (string) $context['principal']->acting_user_id;
			$item['metadata']      = $metadata;
		}
	}
	unset( $item );
	$channels = $store instanceof WP_Agent_Table_Conversation_Store && $trusted && WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] ? WP_Agent_Channel_Owner_Access::store() : null;
	$appended = WP_Agent_Conversation_Events::append(
		$store,
		$session_id,
		$page,
		run: array( 'metadata' => array( 'message_author_user_id' => $trusted ? 0 : $context['principal']->acting_user_id ) ),
		owner: $owner,
		record_authors: null === $channels ? null : static fn( array $messages ): bool => $channels->record_message_authors( (int) $owner['key'], array_values( $messages ) )
	);
	if ( ! $appended ) {
		return new \WP_Error( 'agents_conversation_session_append_failed', 'The conversation session store did not append the messages.' );
	}
	return array( 'session' => agents_conversation_session_summary( $context['store']->get_session( $session_id, false ) ?? array( 'session_id' => $session_id ) ) );
}

/**
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|\WP_Error
 */
function agents_create_conversation_session( array $input ) {
	$context = agents_conversation_sessions_context( $input, 'append' );
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	$workspace = agents_conversation_sessions_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}

	if ( isset( $input['origin_item_id'] ) ) {
		if ( true === ( $input['main'] ?? false ) || isset( $input['session_id'] ) ) {
			return new \WP_Error( 'agents_channel_thread_invalid_input', 'A message thread has a generated ID and is not a main conversation.', array( 'status' => 400 ) );
		}
		$parent = agents_conversation_sessions_owned_session( agents_conversation_sessions_string_value( $input['parent_session_id'] ?? '' ), $context );
		return is_wp_error( $parent ) ? $parent : agents_create_channel_message_thread( $input, $context['store'], $workspace, $parent, $context['principal'] );
	}

	if ( true === ( $input['main'] ?? false ) ) {
		return agents_create_channel_main_session( $input, $context['store'], $workspace, $context['owner'], $context['principal'] );
	}

	$metadata   = agents_conversation_sessions_array_value( $input['metadata'] ?? array() );
	$in_channel = WP_Agent_Channel_Owner_Access::OWNER_TYPE === $context['owner']['type'];
	$slug       = $in_channel ? WP_Agent_Channel_Owner_Access::principal_agent_slug( $context['principal'] ) : null;
	$agent_slug = isset( $input['agent'] ) ? agents_conversation_sessions_string_value( $input['agent'] ) : ( $slug ?? ( $in_channel ? '' : $context['principal']->effective_agent_id ) );
	if ( null !== $slug && $slug !== $agent_slug ) {
		return agents_conversation_session_owner_forbidden( $context['owner']['type'] );
	}
	$pair = WP_Agent_Channel_Owner_Access::direct_pair_for_owner( $context['owner'] );
	if ( array() !== $pair && '' !== $agent_slug && ! in_array( 'agent:' . $agent_slug, $pair, true ) ) {
		return new \WP_Error( 'agents_direct_channel_fixed_members', 'The members of a direct channel and its conversations cannot change.', array( 'status' => 400 ) );
	}
	$mode      = isset( $input['context'] ) ? agents_conversation_sessions_string_value( $input['context'] ) : WP_Agent_Execution_Principal::REQUEST_CONTEXT_CHAT;
	$scope     = agents_conversation_sessions_string_value( $input['scope'] ?? '' );
	$parent_id = agents_conversation_sessions_string_value( $input['parent_session_id'] ?? '' );
	if ( '' !== $parent_id ) {
		$parent = agents_conversation_sessions_owned_session( $parent_id, $context, false );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
	}
	$parent_id   = '' === $parent_id ? null : $parent_id;
	$named_id    = agents_conversation_sessions_string_value( $input['session_id'] ?? '' );
	$follower_id = $in_channel && WP_Agent_Channel_Owner_Access::is_site_user( $context['principal'] ) ? $context['principal']->acting_user_id : 0;
	if ( '' === $named_id ) {
		$session_id = agents_conversation_sessions_create_for_owner( $context['store'], $workspace, $context['owner'], $agent_slug, $metadata, $mode, $scope, $parent_id, $follower_id );
	} elseif ( ! $context['store'] instanceof WP_Agent_Named_Conversation_Store || WP_Agent_Execution_Principal::REQUEST_CONTEXT_CHAT !== $mode ) {
		return new \WP_Error( 'agents_conversation_session_naming_unsupported', 'The conversation session store cannot create this session under a given ID.', array( 'status' => 501 ) );
	} else {
		$session_id = $context['store'] instanceof WP_Agent_Table_Conversation_Store
			? $context['store']->create_named_session( $named_id, $workspace, $context['owner'], $agent_slug, $metadata, $scope, $parent_id, $follower_id )
			: $context['store']->create_named_session( $named_id, $workspace, $context['owner'], $agent_slug, $metadata, $scope, $parent_id );
		if ( '' === $session_id ) {
			// Says no more than that, since the ID may be someone else's.
			return new \WP_Error( 'agents_conversation_session_id_taken', 'A conversation session with this ID could not be created.', array( 'status' => 409 ) );
		}
	}
	if ( is_wp_error( $session_id ) ) {
		return $session_id;
	}

	if ( '' === $session_id ) {
		return new \WP_Error( 'agents_conversation_session_create_failed', 'The conversation session store did not create a session.' );
	}

	$session = $context['store']->get_session( $session_id );
	return array( 'session' => agents_conversation_session_full( is_array( $session ) ? agents_conversation_sessions_array_value( $session ) : array( 'session_id' => $session_id ), $context['principal'] ) );
}

/**
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|\WP_Error
 */
function agents_update_conversation_session_title( array $input ) {
	$context = agents_conversation_sessions_context( $input, 'update_title' );
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	$session = agents_conversation_sessions_owned_session( agents_conversation_sessions_string_value( $input['session_id'] ?? '' ), $context );
	if ( is_wp_error( $session ) ) {
		return $session;
	}

	$title = trim( agents_conversation_sessions_string_value( $input['title'] ?? '' ) );
	if ( '' === $title ) {
		return new \WP_Error( 'agents_conversation_session_invalid_title', 'Conversation session title must be a non-empty string.' );
	}

	if ( ! $context['store']->update_title( agents_conversation_sessions_string_value( $session['session_id'] ?? '' ), $title ) ) {
		return new \WP_Error( 'agents_conversation_session_update_failed', 'The conversation session store did not update the title.' );
	}

	$session['title'] = $title;

	return array( 'session' => agents_conversation_session_summary( $context['store']->get_session( agents_conversation_sessions_string_value( $session['session_id'] ?? '' ), false ) ?? $session ) );
}

/**
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|\WP_Error
 */
function agents_delete_conversation_session( array $input ) {
	$context = agents_conversation_sessions_context( $input, 'delete' );
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	$session = agents_conversation_sessions_owned_session( agents_conversation_sessions_string_value( $input['session_id'] ?? '' ), $context );
	if ( is_wp_error( $session ) ) {
		return $session;
	}

	if ( ! $context['store']->delete_session( agents_conversation_sessions_string_value( $session['session_id'] ?? '' ) ) ) {
		return new \WP_Error( 'agents_conversation_session_delete_failed', 'The conversation session store did not delete the session.' );
	}

	return array( 'deleted' => true );
}

/** @param array<string,mixed> $input Ability input. */
function agents_conversation_sessions_permission( array $input ): bool {
	$allowed = function_exists( 'current_user_can' ) ? current_user_can( 'read' ) : false;
	if ( ! $allowed ) {
		$principal = agents_conversation_sessions_principal( $input );
		$allowed   = $principal instanceof WP_Agent_Execution_Principal && null !== $principal->conversation_owner();
	}

	return (bool) apply_filters( 'agents_conversation_sessions_permission', $allowed, $input );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @param string              $operation Owner access operation.
 * @return array{store:WP_Agent_Conversation_Store,principal:WP_Agent_Execution_Principal,owner:array{type:string,key:string},input:array<string,mixed>,operation:string,explicit_owner:bool}|\WP_Error
 */
function agents_conversation_sessions_context( array $input, string $operation = 'read' ) {
	$principal = agents_conversation_sessions_principal( $input );
	if ( ! $principal instanceof WP_Agent_Execution_Principal ) {
		return new \WP_Error( 'agents_conversation_session_unauthenticated', 'A conversation session principal could not be resolved.' );
	}

	$owner = agents_conversation_session_owner_from_input( $input, $principal, $operation );
	if ( is_wp_error( $owner ) ) {
		return $owner;
	}

	$explicit_owner = null !== $owner;
	$owner          = $owner ?? $principal->conversation_owner();
	if ( null === $owner ) {
		return new \WP_Error( 'agents_conversation_session_owner_required', 'The current principal does not provide a conversation session owner key.' );
	}

	// The title ability checks channel access after loading the stored session.
	if ( ! $explicit_owner && 'update_title' !== $operation && WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] && ! agents_conversation_session_owner_allowed( $principal, $owner, $operation ) ) {
		return agents_conversation_session_owner_forbidden( $owner['type'] );
	}

	$store_context = array( 'principal' => $principal ) + $input;
	$store         = WP_Agent_Conversation_Sessions::get_store( $store_context );
	if ( ! $store instanceof WP_Agent_Conversation_Store ) {
		return new \WP_Error( 'agents_conversation_session_no_store', 'No conversation store is registered. The built-in one is used when an agent is registered, unless the agents_api_enable_default_conversation_store filter turns it off. Register your own with the wp_agent_conversation_store filter.' );
	}

	if ( ! $store instanceof WP_Agent_Principal_Conversation_Store && WP_Agent_Execution_Principal::OWNER_TYPE_USER !== $owner['type'] ) {
		return new \WP_Error( 'agents_conversation_session_principal_store_required', 'The registered conversation session store does not support non-user principal owners.' );
	}

	return array(
		'store'          => $store,
		'principal'      => $principal,
		'owner'          => $owner,
		'input'          => $input,
		'operation'      => $operation,
		'explicit_owner' => $explicit_owner,
	);
}

/**
 * Resolve an explicit canonical session owner from ability input.
 *
 * @param array<string,mixed>           $input     Ability input.
 * @param WP_Agent_Execution_Principal $principal Authenticated execution principal.
 * @param string                      $operation Owner access operation.
 * @return array{type:string,key:string}|null|\WP_Error
 */
function agents_conversation_session_owner_from_input( array $input, WP_Agent_Execution_Principal $principal, string $operation = 'read' ) {
	$owner = is_array( $input['session_owner'] ?? null ) ? $input['session_owner'] : null;
	if ( null === $owner ) {
		$client_context = is_array( $input['client_context'] ?? null ) ? $input['client_context'] : array();
		$owner          = is_array( $client_context['session_owner'] ?? null ) ? $client_context['session_owner'] : null;
	}

	if ( null === $owner ) {
		return null;
	}

	$type = sanitize_key( agents_conversation_sessions_string_value( $owner['type'] ?? $owner['owner_type'] ?? '' ) );
	$key  = trim( agents_conversation_sessions_string_value( $owner['key'] ?? $owner['owner_key'] ?? '' ) );
	if ( '' === $type || '' === $key ) {
		return new \WP_Error( 'agents_conversation_session_invalid_owner', 'Conversation session owner type and key are required.' );
	}

	if ( WP_Agent_Execution_Principal::OWNER_TYPE_AUDIENCE === $type && in_array( $key, array( 'public', 'audience:public' ), true ) ) {
		return new \WP_Error( 'agents_conversation_session_non_isolating_owner', 'Public audience is not an isolating conversation session owner.' );
	}

	// Normalize user keys that clients may prefix with "user:" so the binding
	// check below compares against the canonical numeric key.
	if ( WP_Agent_Execution_Principal::OWNER_TYPE_USER === $type ) {
		$key = (string) preg_replace( '/^user:/', '', $key );
	}

	$owner = array(
		'type' => $type,
		'key'  => $key,
	);
	// Authorize channel title updates against the stored session, which may have its own members.
	if ( 'update_title' === $operation && WP_Agent_Channel_Owner_Access::OWNER_TYPE === $type ) {
		return $owner;
	}
	return agents_conversation_session_owner_allowed( $principal, $owner, $operation ) ? $owner : agents_conversation_session_owner_forbidden( $type );
}

/**
 * @param array{type:string,key:string} $owner   Canonical owner.
 * @param array<string,mixed>|null     $session Existing session row, when available.
 */
function agents_conversation_session_owner_allowed( WP_Agent_Execution_Principal $principal, array $owner, string $operation, ?array $session = null ): bool {
	$principal_owner = $principal->conversation_owner();
	if ( WP_Agent_Channel_Owner_Access::OWNER_TYPE !== $owner['type'] && null !== $principal_owner && $principal_owner['type'] === $owner['type'] && $principal_owner['key'] === $owner['key'] ) {
		return true;
	}
	if ( ! in_array( $operation, array( 'read', 'append', 'update_title' ), true ) ) {
		return false;
	}

	if ( WP_Agent_Execution_Principal::OWNER_TYPE_USER === $owner['type'] && null !== $session && WP_Agent_Conversation_Sessions::has_user_member( $principal, $owner, agents_conversation_sessions_string_value( $session['session_id'] ?? '' ) ) ) {
		return true;
	}

	$resolver = agents_conversation_session_owner_resolver( $owner['type'] );
	if ( null === $resolver ) {
		return false;
	}
	if ( 'update_title' === $operation && $resolver instanceof WP_Agent_Channel_Owner_Access ) {
		return $resolver->can_update_title( $principal, $owner, $session );
	}
	return 'read' === $operation ? $resolver->can_read( $principal, $owner, $session ) : $resolver->can_append( $principal, $owner, $session );
}

function agents_conversation_session_owner_resolver( string $type ): ?WP_Agent_Conversation_Owner_Access {
	/**
	 * Filter shared owner access resolvers, keyed by owner type.
	 *
	 * @param mixed $resolvers Map of owner types to WP_Agent_Conversation_Owner_Access instances.
	 */
	$resolvers = apply_filters( 'agents_api_conversation_owner_access', array() );
	$resolver  = is_array( $resolvers ) ? $resolvers[ $type ] ?? null : null;
	return $resolver instanceof WP_Agent_Conversation_Owner_Access && $resolver->owner_type() === $type ? $resolver : null;
}

function agents_conversation_session_owner_forbidden( string $type ): \WP_Error {
	$code = WP_Agent_Execution_Principal::OWNER_TYPE_USER === $type
		? 'agents_conversation_session_user_owner_forbidden'
		: 'agents_conversation_session_owner_forbidden';
	return new \WP_Error( $code, 'The authenticated principal cannot access this conversation session owner.', array( 'status' => 403 ) );
}

/**
 * @param array{type:string,key:string} $owner    Canonical principal owner.
 * @param array<string,mixed>           $metadata Session metadata.
 * @return string|\WP_Error
 */
function agents_conversation_sessions_create_for_owner( WP_Agent_Conversation_Store $store, WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null, int $follower_id = 0 ) {
	if ( $store instanceof WP_Agent_Table_Conversation_Store ) {
		return $store->create_session_for_owner( $workspace, $owner, $agent_slug, $metadata, $context, $scope, $parent_session_id, $follower_id );
	}
	if ( $store instanceof WP_Agent_Principal_Conversation_Store ) {
		return $store->create_session_for_owner( $workspace, $owner, $agent_slug, $metadata, $context, $scope, $parent_session_id );
	}

	if ( WP_Agent_Execution_Principal::OWNER_TYPE_USER !== $owner['type'] ) {
		return new \WP_Error( 'agents_conversation_session_principal_store_required', 'The registered conversation session store does not support non-user principal owners.' );
	}

	return $store->create_session( $workspace, (int) $owner['key'], $agent_slug, $metadata, $context, $scope, $parent_session_id );
}

/**
 * @param array{type:string,key:string} $owner Canonical principal owner.
 * @param array<string,mixed>           $args  List arguments.
 * @return array<int,array<string,mixed>>|\WP_Error
 */
function agents_conversation_sessions_list_for_owner( WP_Agent_Conversation_Store $store, WP_Agent_Workspace_Scope $workspace, array $owner, array $args = array() ) {
	if ( $store instanceof WP_Agent_Principal_Conversation_Store ) {
		return $store->list_sessions_for_owner( $workspace, $owner, $args );
	}

	if ( WP_Agent_Execution_Principal::OWNER_TYPE_USER !== $owner['type'] ) {
		return new \WP_Error( 'agents_conversation_session_principal_store_required', 'The registered conversation session store does not support non-user principal owners.' );
	}

	return $store->list_sessions( $workspace, (int) $owner['key'], $args );
}

/**
 * Resolve the conversation session principal from server-side state.
 *
 * Identity is never read from serializable ability input. Only an in-process
 * WP_Agent_Execution_Principal instance (which JSON/model input cannot
 * produce) is honored; array principals are ignored and resolution falls
 * through to the principal resolver chain and the current WordPress user.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_conversation_sessions_principal( array $input ): ?WP_Agent_Execution_Principal {
	if ( ( $input['principal'] ?? null ) instanceof WP_Agent_Execution_Principal ) {
		return $input['principal'];
	}
	unset( $input['principal'] );

	$request_context = array( 'request_context' => WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST ) + $input;
	$principal       = WP_Agent_Execution_Principal::resolve( $request_context );
	if ( $principal instanceof WP_Agent_Execution_Principal ) {
		return $principal;
	}

	$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	if ( $user_id <= 0 ) {
		return null;
	}

	return WP_Agent_Execution_Principal::user_session(
		$user_id,
		isset( $input['agent'] ) ? agents_conversation_sessions_string_value( $input['agent'] ) : '__wordpress_user__',
		WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST,
		array(),
		agents_conversation_sessions_workspace_key( $input )
	);
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return WP_Agent_Workspace_Scope|\WP_Error
 */
function agents_conversation_sessions_workspace( array $input ) {
	try {
		if ( isset( $input['workspace'] ) && is_array( $input['workspace'] ) ) {
			return WP_Agent_Workspace_Scope::from_array( $input['workspace'] );
		}

		return WP_Agent_Workspace_Scope::from_parts(
			agents_conversation_sessions_string_value( $input['workspace_type'] ?? 'site' ),
			agents_conversation_sessions_string_value( $input['workspace_id'] ?? agents_conversation_sessions_default_workspace_id() )
		);
	} catch ( \InvalidArgumentException $exception ) {
		return new \WP_Error( 'agents_conversation_session_invalid_workspace', $exception->getMessage() );
	}
}

/** @param array<string,mixed> $input Ability input. */
function agents_conversation_sessions_workspace_key( array $input ): ?string {
	$workspace = agents_conversation_sessions_workspace( $input );
	return $workspace instanceof WP_Agent_Workspace_Scope ? $workspace->key() : null;
}

function agents_conversation_sessions_default_workspace_id(): string {
	if ( function_exists( 'get_current_blog_id' ) ) {
		return (string) get_current_blog_id();
	}

	return 'default';
}

/**
 * @param array{store:WP_Agent_Conversation_Store,principal:WP_Agent_Execution_Principal,owner:array{type:string,key:string},input:array<string,mixed>,operation:string,explicit_owner:bool} $context Session context.
 * @param bool $allow_shared_lookup Whether a bare ID may resolve a shared owner.
 * @return array<string,mixed>|\WP_Error
 */
function agents_conversation_sessions_owned_session( string $session_id, array $context, bool $allow_shared_lookup = true ) {
	if ( '' === trim( $session_id ) ) {
		return new \WP_Error( 'agents_conversation_session_invalid_id', 'Conversation session ID must be a non-empty string.' );
	}

	$workspace = agents_conversation_sessions_workspace( $context['input'] );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}

	$scoped_reader = $context['store'] instanceof WP_Agent_Principal_Conversation_Session_Reader;
	if ( $scoped_reader ) {
		$session = $context['store']->get_session_for_owner( $workspace, $context['owner'], $session_id );
		if ( is_array( $session ) ) {
			$session = agents_conversation_sessions_array_value( $session );
			return agents_conversation_session_owner_allowed( $context['principal'], $context['owner'], $context['operation'], $session )
				? $session
				: agents_conversation_session_owner_forbidden( $context['owner']['type'] );
		}
		if ( $context['explicit_owner'] || ! $allow_shared_lookup || 'delete' === $context['operation'] ) {
			return new \WP_Error( 'agents_conversation_session_not_found', 'Conversation session not found.', array( 'status' => 404 ) );
		}
	}

	$session = $context['store']->get_session( $session_id, false );
	if ( ! is_array( $session ) ) {
		return new \WP_Error( 'agents_conversation_session_not_found', 'Conversation session not found.', array( 'status' => 404 ) );
	}

	$session = agents_conversation_sessions_array_value( $session );

	// A store that resolves rows by session id alone cannot prove workspace
	// isolation, so verify both the requested workspace and the owner before
	// treating the row as owned. This mirrors the canonical
	// WP_Agent_Conversation_Sessions::get_owned_session() fallback.
	$matches_workspace = agents_conversation_sessions_session_matches_workspace( $session, $workspace );
	$matches_owner     = agents_conversation_sessions_session_matches_owner( $session, $context['owner'] );
	$actual_owner      = agents_conversation_sessions_row_owner( $session );
	if ( $matches_workspace && WP_Agent_Channel_Owner_Access::OWNER_TYPE === ( $actual_owner['type'] ?? null ) && 'read' === $context['operation'] ) {
		$slug = WP_Agent_Channel_Owner_Access::principal_agent_slug( $context['principal'] );
		if ( null !== $slug && ( $session['agent_slug'] ?? null ) !== $slug ) {
			$transcript = $context['store']->get_session( $session_id );
			if ( is_array( $transcript ) && agents_conversation_sessions_row_owner( $transcript ) === $actual_owner && agents_conversation_sessions_session_matches_workspace( $transcript, $workspace ) ) {
				$session['messages'] = $transcript['messages'] ?? array();
			}
		}
	}
	if ( ! $matches_owner && null !== $actual_owner && $matches_workspace && $allow_shared_lookup && ! $context['explicit_owner'] && in_array( $context['operation'], array( 'read', 'append' ), true ) && WP_Agent_Execution_Principal::OWNER_TYPE_USER === $actual_owner['type'] && WP_Agent_Conversation_Sessions::has_user_member( $context['principal'], $actual_owner, $session_id ) ) {
		return $session;
	}
	if ( ! $matches_owner && null !== $actual_owner && WP_Agent_Execution_Principal::OWNER_TYPE_USER !== $actual_owner['type'] ) {
		if ( $matches_workspace && $allow_shared_lookup && ! $context['explicit_owner'] && agents_conversation_session_owner_allowed( $context['principal'], $actual_owner, $context['operation'], $session ) ) {
			return $session;
		}
		return $scoped_reader || ! $matches_workspace
			? new \WP_Error( 'agents_conversation_session_not_found', 'Conversation session not found.', array( 'status' => 404 ) )
			: agents_conversation_session_owner_forbidden( $actual_owner['type'] );
	}
	if ( $scoped_reader ) {
		return new \WP_Error( 'agents_conversation_session_not_found', 'Conversation session not found.', array( 'status' => 404 ) );
	}

	if ( ( ! $matches_workspace || ! $matches_owner ) && ( $context['store'] instanceof WP_Agent_Principal_Conversation_Store || ! $allow_shared_lookup || 'delete' === $context['operation'] || ! agents_conversation_sessions_can_manage_any() ) ) {
		return new \WP_Error( 'agents_conversation_session_forbidden', 'The current principal cannot access this conversation session.', array( 'status' => 403 ) );
	}

	if ( null !== $actual_owner && WP_Agent_Channel_Owner_Access::OWNER_TYPE === $actual_owner['type'] && ! agents_conversation_session_owner_allowed( $context['principal'], $actual_owner, $context['operation'], $session ) ) {
		return agents_conversation_session_owner_forbidden( $actual_owner['type'] );
	}

	return $session;
}

/**
 * @param array<string,mixed> $session Session row.
 * @return array{type:string,key:string}|null
 */
function agents_conversation_sessions_row_owner( array $session ): ?array {
	$type = agents_conversation_sessions_string_value( $session['owner_type'] ?? $session['principal_owner_type'] ?? '' );
	$key  = agents_conversation_sessions_string_value( $session['owner_key'] ?? $session['principal_owner_key'] ?? '' );
	return '' !== $type && '' !== $key ? array(
		'type' => $type,
		'key'  => $key,
	) : null;
}

/**
 * @param array<string,mixed>           $session Session row.
 * @param array{type:string,key:string} $owner   Canonical principal owner.
 */
function agents_conversation_sessions_session_matches_owner( array $session, array $owner ): bool {
	$session_owner_type = $session['owner_type'] ?? $session['principal_owner_type'] ?? null;
	$session_owner_key  = $session['owner_key'] ?? $session['principal_owner_key'] ?? null;

	if ( null !== $session_owner_type || null !== $session_owner_key ) {
		return agents_conversation_sessions_string_value( $session_owner_type ) === $owner['type'] && agents_conversation_sessions_string_value( $session_owner_key ) === $owner['key'];
	}

	return WP_Agent_Execution_Principal::OWNER_TYPE_USER === $owner['type'] && agents_conversation_sessions_int_value( $session['user_id'] ?? 0 ) === (int) $owner['key'];
}

/**
 * @param array<string,mixed>       $session   Session row.
 * @param WP_Agent_Workspace_Scope $workspace Requested workspace scope.
 */
function agents_conversation_sessions_session_matches_workspace( array $session, WP_Agent_Workspace_Scope $workspace ): bool {
	return agents_conversation_sessions_string_value( $session['workspace_type'] ?? null ) === $workspace->workspace_type
		&& agents_conversation_sessions_string_value( $session['workspace_id'] ?? null ) === $workspace->workspace_id;
}

function agents_conversation_sessions_can_manage_any(): bool {
	return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
}

/**
 * @param array<string,mixed> $session Session row.
 * @return array<string,mixed>
 */
function agents_conversation_session_summary( array $session ): array {
	unset( $session['messages'] );
	return agents_conversation_session_without_private_metadata( $session );
}

/**
 * @param array<string,mixed> $session Session row.
 * @return array<string,mixed>
 */
function agents_conversation_session_full( array $session, ?WP_Agent_Execution_Principal $viewer = null, ?WP_Agent_Conversation_Store $store = null, ?WP_Agent_Workspace_Scope $workspace = null, ?int $requester = null, ?string $claimed_run = null ): array {
	$references          = array(
		'_agents_send_origin' => 'origin',
		'_agents_sent'        => 'sent',
	);
	$readable            = array();
	$session['messages'] = WP_Agent_Transcript_Visibility::project( is_array( $session['messages'] ?? null ) ? $session['messages'] : array(), $viewer, $requester, $claimed_run );
	foreach ( $session['messages'] as &$message ) {
		if ( ! is_array( $message ) || ! is_array( $message['metadata'] ?? null ) ) {
			continue;
		}
		foreach ( $references as $private => $public ) {
			$reference = $message['metadata'][ $private ] ?? null;
			unset( $message['metadata'][ $private ], $message['metadata'][ $public ] );
			$id = is_array( $reference ) ? agents_conversation_sessions_string_value( $reference['session_id'] ?? '' ) : '';
			if ( '' === $id || null === $viewer || null === $store || null === $workspace ) {
				continue;
			}
			if ( ! isset( $readable[ $id ] ) ) {
				$linked          = $store->get_session( $id, false );
				$owner           = null === $linked ? null : agents_conversation_sessions_row_owner( $linked );
				$readable[ $id ] = null !== $linked && null !== $owner && agents_conversation_sessions_session_matches_workspace( $linked, $workspace )
					&& agents_conversation_session_owner_allowed( $viewer, $owner, 'read', $linked );
			}
			if ( $readable[ $id ] ) {
				$message['metadata'][ $public ] = $reference;
			}
		}
	}
	unset( $message );

	if ( ! isset( $session['metadata'] ) || ! is_array( $session['metadata'] ) ) {
		$session['metadata'] = array();
	}

	foreach ( array( 'session_id', 'workspace_type', 'workspace_id', 'owner_type', 'owner_key', 'agent_slug', 'title', 'provider', 'model', 'context' ) as $field ) {
		$session[ $field ] = isset( $session[ $field ] ) && is_scalar( $session[ $field ] ) ? (string) $session[ $field ] : '';
	}

	$session['user_id'] = isset( $session['user_id'] ) && is_numeric( $session['user_id'] ) ? (int) $session['user_id'] : 0;

	return agents_conversation_session_without_private_metadata( $session );
}

/**
 * @param array<string,mixed> $session Session row.
 * @return array<string,mixed>
 */
function agents_conversation_session_without_private_metadata( array $session ): array {
	if ( ! is_array( $session['metadata'] ?? null ) ) {
		return $session;
	}

	/**
	 * Filters the top-level metadata keys omitted from conversation session ability outputs.
	 *
	 * @param mixed $private_keys Array of exact top-level string keys. Defaults to an empty array;
	 *                            non-array values and non-string entries are ignored.
	 */
	$private_keys = apply_filters( 'agents_conversation_session_private_metadata_keys', array() );
	if ( is_array( $private_keys ) ) {
		foreach ( $private_keys as $key ) {
			if ( is_string( $key ) ) {
				unset( $session['metadata'][ $key ] );
			}
		}
	}

	return $session;
}

/** @return array<string,mixed> */
function agents_conversation_sessions_workspace_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'workspace_type', 'workspace_id' ),
		'properties' => array(
			'workspace_type' => array( 'type' => 'string' ),
			'workspace_id'   => array( 'type' => 'string' ),
		),
	);
}

/** @return array<string,mixed> */
function agents_conversation_sessions_list_input_schema(): array {
	return array(
		'type'       => 'object',
		'properties' => array(
			'workspace'         => agents_conversation_sessions_workspace_schema(),
			'session_owner'     => agents_conversation_session_owner_schema(),
			'limit'             => array( 'type' => 'integer' ),
			'offset'            => array( 'type' => 'integer' ),
			'include_main'      => array( 'type' => 'boolean' ),
			'followed_only'     => array( 'type' => 'boolean' ),
			'added_only'        => array(
				'type'        => 'boolean',
				'description' => 'List conversations the signed-in caller was added to directly, outside channels they can already read.',
			),
			'agent'             => array( 'type' => 'string' ),
			'context'           => array( 'type' => 'string' ),
			'scope'             => array(
				'type'      => 'string',
				'maxLength' => 191,
			),
			'parent_session_id' => array(
				'type'      => 'string',
				'maxLength' => 191,
			),
		),
	);
}

/** @return array<string,mixed> */
function agents_conversation_sessions_search_input_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'query' ),
		'properties' => array(
			'query'         => array(
				'type'      => 'string',
				'minLength' => 1,
			),
			'workspace'     => agents_conversation_sessions_workspace_schema(),
			'session_owner' => agents_conversation_session_owner_schema(),
			'agent'         => array( 'type' => 'string' ),
			'context'       => array( 'type' => 'string' ),
			'connector'     => array(
				'type'        => 'string',
				'description' => 'Restrict hits to channels of this connector. Use an empty string for native channels.',
			),
			'channel_id'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'since'         => array(
				'type'        => 'string',
				'description' => 'Inclusive message timestamp (GMT, Y-m-d H:i:s).',
			),
			'until'         => array(
				'type'        => 'string',
				'description' => 'Inclusive message timestamp (GMT, Y-m-d H:i:s).',
			),
			'limit'         => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			),
			'offset'        => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
		),
	);
}

/** @return array<string,mixed> */
function agents_conversation_sessions_search_output_schema(): array {
	$properties             = array_fill_keys( array( 'session_id', 'title', 'agent_slug', 'context', 'item_id', 'role', 'created_gmt', 'snippet' ), array( 'type' => 'string' ) );
	$properties['sequence'] = array(
		'type'        => 'integer',
		'description' => 'One-based message sequence. Subtract one to read starting at this message.',
	);
	$properties['score']    = array( 'type' => 'number' );
	$required               = array_keys( $properties );
	$properties['is_main']  = array( 'type' => 'boolean' );
	$properties['channel']  = array(
		'type'        => 'object',
		'description' => 'Channel display information in the ListTasks metadata.channel shape. Omitted for non-channel sessions.',
	);
	return array(
		'type'       => 'object',
		'required'   => array( 'hits' ),
		'properties' => array(
			'hits' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'required'   => $required,
					'properties' => $properties,
				),
			),
		),
	);
}

/** @return array<string,mixed> */
function agents_conversation_session_owner_schema(): array {
	return array(
		'type'        => array( 'object', 'null' ),
		'description' => 'Opaque, isolating owner for persisted conversation sessions. Use for anonymous browser or external-channel chats when no logged-in user owns the transcript. Do not use a shared public audience as a session owner. Runtime adapters may store this key hashed, but canonical abilities scope list/get/create/update-title/delete by the resolved owner tuple.',
		'properties'  => array(
			'type'  => array( 'type' => 'string' ),
			'key'   => array( 'type' => 'string' ),
			'label' => array( 'type' => 'string' ),
		),
	);
}

/** @return array<string,mixed> */
function agents_conversation_sessions_create_input_schema(): array {
	$schema = agents_conversation_sessions_list_input_schema();
	if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
		unset( $schema['properties']['include_main'] );
		$schema['properties']['main']           = array(
			'type'        => 'boolean',
			'description' => 'Return the native channel’s main conversation. Its ID is generated and it has no assigned agent or parent.',
		);
		$schema['properties']['metadata']       = array(
			'type'                 => 'object',
			'description'          => 'Optional JSON-serializable session metadata. Product-specific fields should live under namespaced keys so the generic session schema remains runtime-neutral.',
			'additionalProperties' => true,
		);
		$schema['properties']['origin_item_id'] = array(
			'type'        => 'string',
			'minLength'   => 1,
			'description' => 'ID of the message in parent_session_id from which to start a thread.',
		);
		$schema['properties']['title']          = array(
			'type'        => 'string',
			'description' => 'Optional display title for a new message thread.',
		);
		$schema['properties']['session_id']     = array(
			'type'        => 'string',
			'pattern'     => '^[A-Za-z0-9_.:-]{1,128}$',
			'description' => 'ID to create the session under. Fails when it is taken. Generated when left out.',
		);
	}
	return $schema;
}

/** @return array<string,mixed> */
function agents_conversation_session_id_input_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'session_id' ),
		'properties' => array(
			'session_id'    => array( 'type' => 'string' ),
			'workspace'     => agents_conversation_sessions_workspace_schema(),
			'session_owner' => agents_conversation_session_owner_schema(),
		),
	);
}

/** @return array<string,mixed> */
function agents_thread_following_input_schema(): array {
	$schema             = agents_conversation_session_id_input_schema();
	$schema['required'] = array( 'session_id', 'following' );
	if ( is_array( $schema['properties'] ) ) {
		$schema['properties']['following'] = array( 'type' => 'boolean' );
	}
	return $schema;
}

/** @return array<string,mixed> */
function agents_conversation_session_page_input_schema(): array {
	$schema = agents_conversation_session_id_input_schema();
	if ( is_array( $schema['properties'] ) ) {
		$schema['properties']['run_id']      = array( 'type' => 'string' );
		$schema['properties']['claim_token'] = array( 'type' => 'string' );
		$schema['properties']['cursor']      = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$schema['properties']['limit']       = array(
			'type'    => 'integer',
			'minimum' => 1,
			'maximum' => 100,
		);
	}
	return $schema;
}

/** @return array<string,mixed> */
function agents_conversation_session_append_input_schema(): array {
	$schema             = agents_conversation_session_id_input_schema();
	$schema['required'] = array( 'session_id', 'messages' );
	if ( is_array( $schema['properties'] ) ) {
		$schema['properties']['messages'] = array(
			'type'     => 'array',
			'minItems' => 1,
			'maxItems' => 100,
			'items'    => array(
				'type'                 => 'object',
				'additionalProperties' => true,
			),
		);
	}
	return $schema;
}

/** @return array<string,mixed> */
function agents_conversation_sessions_update_title_input_schema(): array {
	$schema = agents_conversation_session_id_input_schema();
	if ( isset( $schema['required'] ) && is_array( $schema['required'] ) ) {
		$schema['required'][] = 'title';
	}
	if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
		$schema['properties']['title'] = array( 'type' => 'string' );
	}
	return $schema;
}

/** @return array<string,mixed> */
function agents_conversation_sessions_list_output_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'sessions' ),
		'properties' => array(
			'sessions' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => agents_thread_detail_properties(),
				),
			),
		),
	);
}

/**
 * @param bool $include_viewer Whether this response identifies the authenticated reader.
 * @return array<string,mixed>
 */
function agents_conversation_session_output_schema( bool $include_viewer = false ): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'session' ),
		'properties' => array(
			'session' => agents_conversation_session_row_schema( $include_viewer ),
		),
	);
}

/**
 * @param bool $include_viewer Whether this response identifies the authenticated reader.
 * @return array<string,mixed>
 */
function agents_conversation_session_row_schema( bool $include_viewer = false ): array {
	$schema = array(
		'type'                 => 'object',
		'description'          => 'Canonical conversation session row. Unknown fields are optional runtime/product extensions; product-specific metadata should be namespaced inside metadata.',
		'additionalProperties' => true,
		'properties'           => array(
			'session_id'           => array( 'type' => 'string' ),
			'workspace_type'       => array( 'type' => 'string' ),
			'workspace_id'         => array( 'type' => 'string' ),
			'owner_type'           => array( 'type' => 'string' ),
			'owner_key'            => array( 'type' => 'string' ),
			'user_id'              => array( 'type' => 'integer' ),
			'agent_slug'           => array( 'type' => 'string' ),
			'title'                => array( 'type' => 'string' ),
			'messages'             => array(
				'type'  => 'array',
				'items' => array(
					// The table store also preserves legacy, non-object transcript items.
					'type'       => array( 'object', 'array', 'string', 'number', 'boolean', 'null' ),
					'properties' => array( 'thread' => agents_message_thread_schema() ),
				),
			),
			'next_cursor'          => array( 'type' => array( 'integer', 'null' ) ),
			'scope'                => array( 'type' => 'string' ),
			'parent_session_id'    => array( 'type' => array( 'string', 'null' ) ),
			'origin_item_id'       => array( 'type' => 'string' ),
			'is_following'         => array( 'type' => 'boolean' ),
			'is_main'              => array( 'type' => 'boolean' ),
			'viewer_access'        => array(
				'type'        => array( 'object', 'null' ),
				'description' => 'Whether the signed-in caller can remove themselves as a member. Null for agent tokens. Returned when listing channel conversations.',
				'properties'  => array(
					'member'    => array( 'type' => 'string' ),
					'can_leave' => array( 'type' => 'boolean' ),
				),
			),
			'message_count'        => array( 'type' => array( 'integer', 'null' ) ),
			'last_activity_at'     => array( 'type' => array( 'string', 'null' ) ),
			'metadata'             => array(
				'type'                 => 'object',
				'additionalProperties' => true,
			),
			'provider'             => array( 'type' => 'string' ),
			'model'                => array( 'type' => 'string' ),
			'provider_response_id' => array( 'type' => array( 'string', 'null' ) ),
			'context'              => array( 'type' => 'string' ),
			'created_at'           => array( 'type' => array( 'string', 'null' ) ),
			'updated_at'           => array( 'type' => array( 'string', 'null' ) ),
			'last_read_at'         => array( 'type' => array( 'string', 'null' ) ),
			'expires_at'           => array( 'type' => array( 'string', 'null' ) ),
			'waiting_agents'        => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'agent'  => array( 'type' => 'string' ),
						'wait_id' => array( 'type' => 'string' ),
						'wake_at' => array( 'type' => 'string' ),
						'reason' => array( 'type' => array( 'string', 'null' ) ),
					),
				),
			),
			'activity'             => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'agent'  => array( 'type' => 'string' ),
						'run_id' => array( 'type' => 'string' ),
						'label'  => array( 'type' => 'string' ),
					),
				),
			),
			'active_agents'        => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => 'Slugs of the agents working on a turn in this conversation now.',
			),
			'next_agents'          => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => 'Slugs of the agents whose turn comes after the active ones, in order.',
			),
		),
	);
	if ( $include_viewer ) {
		$schema['required']             = array( 'viewer' );
		$schema['properties']['viewer'] = array(
			'type'        => array( 'string', 'null' ),
			'description' => 'Authenticated reader as agent:<slug> or user:<id>, or null when neither identity is available.',
		);
	}
	return $schema;
}

function agents_conversation_sessions_int_value( mixed $value ): int {
	if ( is_int( $value ) ) {
		return $value;
	}

	if ( is_float( $value ) || is_string( $value ) || is_bool( $value ) ) {
		return (int) $value;
	}

	return 0;
}

function agents_conversation_sessions_string_value( mixed $value ): string {
	return is_scalar( $value ) ? (string) $value : '';
}

/** @return array<string,mixed> */
function agents_conversation_sessions_array_value( mixed $value ): array {
	if ( ! is_array( $value ) ) {
		return array();
	}

	$result = array();
	foreach ( $value as $key => $item ) {
		if ( is_string( $key ) ) {
			$result[ $key ] = $item;
		}
	}

	return $result;
}
