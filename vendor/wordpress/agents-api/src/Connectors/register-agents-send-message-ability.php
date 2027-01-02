<?php
/**
 * Send a message during a claimed agent turn.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;

use function AgentsAPI\Core\Database\Chat\agents_channel_object_schema;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_row_owner;

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', static function (): void {
	if ( wp_has_ability( 'agents/send-message' ) ) {
		return;
	}
	$string = array(
		'type'      => 'string',
		'minLength' => 1,
	);
	wp_register_ability( 'agents/send-message', array(
		'label'               => 'Send Message',
		'description'         => 'Post as the agent of the current turn in a native channel or thread, and optionally start a thread.',
		'category'            => 'agents-api',
		'input_schema'        => agents_channel_object_schema( array(
			'run_id'          => $string + array( 'description' => 'Bound by the runtime, not chosen by the agent.' ),
			'idempotency_key' => $string + array( 'maxLength' => 128 ),
			'message'         => $string,
			'mentions'        => agents_chat_mentions_schema(),
			'session_id'      => $string,
			'channel_id'      => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'start_thread'    => array( 'type' => 'boolean' ),
			'title'           => array(
				'type'      => 'string',
				'maxLength' => 255,
			),
		), array( 'idempotency_key', 'message' ) ) + array( 'additionalProperties' => false ),
		'output_schema'       => agents_channel_object_schema( array(
			'session_id'         => $string,
			'message_id'         => $string,
			'message_session_id' => $string,
			'responders'         => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
		), array( 'session_id', 'message_id', 'responders' ) ),
		'permission_callback' => __NAMESPACE__ . '\\agents_chat_send_permission',
		'execute_callback'    => __NAMESPACE__ . '\\agents_send_message',
		'meta'                => array( 'annotations' => array( 'idempotent' => true ) ),
	) );
} );

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_send_message( array $input ): array|\WP_Error {
	return agents_chat_with_send_source( static fn( array $source ) => agents_send_message_to_target( $input, $source ), $input );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @param array{sender:array{session_id:string,agent:string,hops:int,chain:string,source:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}},person:\AgentsAPI\AI\WP_Agent_Execution_Principal,claim:array{run_id:string,token:string,workspace:?\AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope},workspace:\AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope,store:\AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store,channels:WP_Agent_Channel_Store,origin_owner:array{type:string,key:string}} $source Trusted send context.
 * @return array<string,mixed>|\WP_Error
 */
function agents_send_message_to_target( array $input, array $source ): array|\WP_Error {
	list( 'sender' => $sender, 'person' => $person, 'claim' => $claim, 'workspace' => $workspace, 'store' => $store, 'channels' => $channels ) = $source;
	$id           = agents_chat_optional_string( $input['session_id'] ?? null );
	$channel_id   = $input['channel_id'] ?? null;
	$start_thread = true === ( $input['start_thread'] ?? false );
	$message      = agents_chat_optional_string( $input['message'] ?? null );
	$key          = agents_chat_optional_string( $input['idempotency_key'] ?? null );
	if ( ( null === $id ) === ( null === $channel_id ) || ( null !== $channel_id && ( ! is_int( $channel_id ) || $channel_id < 1 ) ) || ( $start_thread && null === $channel_id ) || null === $message || null === $key || strlen( $key ) > 128 ) {
		return new \WP_Error( 'agents_send_invalid_input', 'Send a message with an idempotency key to one session or channel. Only a channel target can start a thread.', array( 'status' => 400 ) );
	}
	$session = null === $id ? null : $store->get_session( $id, false );
	$owner   = null === $channel_id ? agents_conversation_sessions_row_owner( $session ?? array() ) : array(
		'type' => 'channel',
		'key'  => (string) $channel_id,
	);
	$channel = 'channel' === ( $owner['type'] ?? null ) ? $channels->get_channel( (int) $owner['key'] ) : null;
	if ( null === $owner || null === $channel ) {
		return agents_chat_send_invalid_target();
	}
	if ( null === $id ) {
		$id      = agents_chat_optional_string( $channel['main_session_id'] ?? null );
		$session = null === $id ? null : $store->get_session( $id, false );
	}
	$allowed = agents_chat_send_target( $person, $sender['agent'], $workspace, $owner, $channel, $id, $session );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}
	$routing_input = agents_chat_send_routing_input( $sender['source']['input'], $id );
	$mentions      = agents_chat_mentions( $input['mentions'] ?? null );
	foreach ( $mentions as $mention ) {
		if ( 'agent' === $mention['type'] && ! agents_chat_sender_can_chat( $mention['id'], $routing_input ) ) {
			return new \WP_Error( 'agents_send_mention_forbidden', 'You can only mention agents the asking person can chat with.', array( 'status' => 403 ) );
		}
	}
	$key     = hash( 'sha256', $key );
	$target  = null === $channel_id ? 'session:' . $id : 'channel:' . $channel_id;
	$receipt = WP_Agent_Chat_Run_Control::send_receipt( $claim['run_id'], $claim['token'], $sender['agent'], $claim['workspace'], $key, $target );
	if ( true !== $receipt ) {
		return $receipt;
	}
	$saved = array();
	try {
		if ( null === $session && null !== $channel_id ) {
			$session = $store->get_or_create_main_session( $workspace, $owner );
			$id      = agents_chat_optional_string( $session['session_id'] ?? null );
		}
		if ( null === $id ) {
			return new \WP_Error( 'agents_send_invalid_target', 'The target conversation could not be resolved.' );
		}
		$routing_input['session_id'] = $id;
		$routing_input['message']    = $message;
		$routing_input['mentions']   = $mentions;
		if ( null !== $claim['workspace'] ) {
			$routing_input['workspace'] = $workspace->to_array();
		}
		$context = array(
			'workspace'          => $claim['workspace'],
			'owner'              => $owner,
			'principal'          => $person,
			'conversation_store' => $store,
		);
		$routing = agents_chat_routing_context( $routing_input, $context, $start_thread );
		if ( ! is_array( $routing ) ) {
			return $routing ?? new \WP_Error( 'agents_send_invalid_target', 'The target conversation could not be routed.' );
		}
		$routing_input['principal']              = $person->to_array();
		$routing_input['_agents_send_as_person'] = true;
		$message_id                              = WP_Agent_Chat_Run_Control::generate_run_id( 'send_' );
		$result                                  = agents_chat_route_message( $routing_input, $context, $routing, array(
			'agent'        => $sender['agent'],
			'session_id'   => $sender['session_id'],
			'run_id'       => $claim['run_id'],
			'hops'         => $sender['hops'],
			'chain'        => $sender['chain'],
			'message_id'   => $message_id,
			'start_thread' => $start_thread,
			'title'        => trim( agents_chat_optional_string( $input['title'] ?? null ) ?? '' ),
		) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$receipt = array( 'message_id' => $message_id ) + array_intersect_key( $result, array(
			'session_id'         => true,
			'message_session_id' => true,
			'responders'         => true,
		) );
		$saved   = $receipt;
		$sent    = array(
			'session_id' => $receipt['session_id'],
			'message_id' => $message_id,
			'run_id'     => $claim['run_id'],
			'agent'      => $sender['agent'],
		);
		try {
			agents_chat_send_notice(
				$sender,
				$context,
				__( 'Sent a message to another conversation.', 'agents-api' ),
				array( '_agents_sent' => $sent ),
				authorized_owner: $source['origin_owner']
			);
		} catch ( \Throwable $error ) {
			// The target post succeeded; a failed notice must not invalidate its receipt.
			unset( $error );
		}
		return $receipt;
	} finally {
		WP_Agent_Chat_Run_Control::send_receipt( $claim['run_id'], $claim['token'], $sender['agent'], $claim['workspace'], $key, $target, $saved );
	}
}
