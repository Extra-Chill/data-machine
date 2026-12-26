<?php
/**
 * Ordered response-policy dispatch for chat conversations.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Message;
use AgentsAPI\AI\WP_Agent_Run_Outcome;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Owner_Access;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Events;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Pause_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use AgentsAPI\Core\Database\Chat\WP_Agent_Response_Policy;
use AgentsAPI\Core\Database\Chat\WP_Agent_Response_Router;

use function AgentsAPI\Core\Database\Chat\agents_conversation_session_owner_allowed;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_principal;
use function AgentsAPI\Core\Database\Chat\agents_member_scope;
use function AgentsAPI\Core\Database\Chat\agents_member_store_unavailable;
use function AgentsAPI\Core\Database\Chat\agents_pause_store_unavailable;

defined( 'ABSPATH' ) || exit;

/** @return array<string,mixed> */
function agents_chat_mentions_schema(): array {
	return array(
		'type'        => 'array',
		'description' => 'Structured addressees. Use a registered agent slug or a WordPress user ID.',
		'items'       => array(
			'type'       => 'object',
			'required'   => array( 'type', 'id' ),
			'properties' => array(
				'type' => array(
					'type' => 'string',
					'enum' => array( 'agent', 'user' ),
				),
				'id'   => array( 'type' => array( 'string', 'integer' ) ),
			),
		),
	);
}

/**
 * Normalize structured mentions; authored text is never parsed for addressees.
 *
 * @return list<array{type:string,id:string}>
 */
function agents_chat_mentions( mixed $value ): array {
	$mentions = array();
	foreach ( is_array( $value ) ? $value : array() as $entry ) {
		$type = is_array( $entry ) ? $entry['type'] ?? null : null;
		$id   = is_array( $entry ) ? $entry['id'] ?? null : null;
		if ( in_array( $type, array( 'agent', 'user' ), true ) && ( is_string( $id ) || is_int( $id ) ) && WP_Agent_Response_Policy::is_member( $type . ':' . $id ) ) {
			$mentions[] = array(
				'type' => $type,
				'id'   => (string) $id,
			);
		}
	}
	return $mentions;
}

/**
 * Whether a message mentions a registered agent, other than the addressed one, that its sender may chat with.
 *
 * @param array<mixed> $input Chat input.
 * @param string       $agent Addressed agent slug.
 */
function agents_chat_mentions_another_agent( array $input, string $agent ): bool {
	$agents = wp_get_agents();
	foreach ( agents_chat_mentions( $input['mentions'] ?? null ) as $mention ) {
		if ( 'agent' === $mention['type'] && $agent !== $mention['id'] && isset( $agents[ $mention['id'] ] ) && agents_chat_permission( array( 'agent' => $mention['id'] ) + $input ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether the current person may post in the channel thread this message is for.
 *
 * @param array<mixed> $input Chat input.
 */
function agents_chat_can_post_in_channel( array $input ): bool {
	$session_id = agents_chat_optional_string( $input['session_id'] ?? null );
	if ( null === $session_id || ! WP_Agent_Conversation_Member_Store::enabled() ) {
		return false;
	}
	$input     = agents_chat_string_keyed_array( $input );
	$principal = agents_conversation_sessions_principal( $input );
	if ( null === $principal || WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
		return false;
	}
	$context = agents_member_scope(
		array(
			'scope' => array(
				'type' => 'session',
				'id'   => $session_id,
			),
		) + $input,
		false
	);
	return ! is_wp_error( $context )
		&& WP_Agent_Channel_Owner_Access::OWNER_TYPE === $context['owner']['type']
		&& agents_conversation_session_owner_allowed( $principal, $context['owner'], 'append', $context['session'] );
}

/**
 * Resolve who may answer, only after verifying session access.
 *
 * Without explicit members the addressed agent handles the turn, unless the message mentions
 * another agent the sender may chat with. A paused conversation is always routed, so its messages are kept, and
 * so is a channel message without an agent, which may have nobody to answer it.
 *
 * @param array<mixed> $input Chat input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @return array{roster:list<array{member:string,policy?:array<string,mixed>}>,scope:array{type:string,id:string},members:WP_Agent_Conversation_Member_Store,messages:array<mixed>,paused:bool}|\WP_Error|null Null runs the addressed agent alone.
 */
function agents_chat_routing_context( array $input, array $context ) {
	$id    = agents_chat_optional_string( $input['session_id'] ?? null );
	$store = $context['conversation_store'];
	$owner = $context['owner'];
	if ( null === $id || null === $store || null === $owner || ! WP_Agent_Conversation_Member_Store::enabled() ) {
		return null;
	}
	$session = WP_Agent_Conversation_Sessions::get_owned_session( $store, $id, $context['workspace'] ?? agents_a2a_site_workspace(), $owner );
	if ( null === $session ) {
		return null; // The ordinary run claim will enforce ownership.
	}
	$members = new WP_Agent_Conversation_Member_Store();
	if ( ! $members->maybe_install_schema() ) {
		return agents_member_store_unavailable();
	}
	$agent  = agents_chat_optional_string( $input['agent'] ?? null ) ?? '';
	$scope  = null;
	$scopes = WP_Agent_Conversation_Member_Store::scopes( $owner, $id );
	$roster = $members->resolve( $scopes, agents_chat_optional_string( $session['agent_slug'] ?? null ) ?? '', $scope );
	if ( null === $roster ) {
		return agents_member_store_unavailable();
	}
	$pause = ( new WP_Agent_Conversation_Pause_Store() )->resolve( $scopes );
	if ( false === $pause ) {
		return agents_pause_store_unavailable();
	}
	$in_channel = '' === $agent && WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'];
	if ( null === $scope && null === $pause && ! $in_channel && ! agents_chat_mentions_another_agent( $input, $agent ) ) {
		return null;
	}
	if ( ! is_array( $session['messages'] ?? null ) ) {
		return new \WP_Error( 'agents_chat_run_session_unreadable', 'The conversation transcript could not be read.' );
	}
	return array(
		'roster'   => array() === $roster ? ( $members->resolve( $scopes, $agent ) ?? array() ) : $roster,
		'scope'    => $scope ?? array(
			'type' => 'session',
			'id'   => $id,
		),
		'members'  => $members,
		'messages' => $session['messages'],
		'paused'   => null !== $pause,
	);
}

/**
 * Derive prior speakers from server-attributed transcript metadata.
 *
 * @param array<mixed> $messages Transcript messages.
 * @return list<string>
 */
function agents_chat_transcript_authors( array $messages ): array {
	$authors = array();
	foreach ( $messages as $message ) {
		$metadata = is_array( $message ) && is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		$slug     = agents_chat_optional_string( $metadata['agent_slug'] ?? null );
		$id       = agents_chat_optional_string( $metadata['author_id'] ?? null );
		$author   = null !== $slug ? 'agent:' . $slug : 'user:' . $id;
		if ( WP_Agent_Response_Policy::is_member( $author ) ) {
			$authors[] = $author;
		}
	}
	return $authors;
}

/**
 * Decide which registered and authorized agents may answer a message.
 *
 * @param array<mixed> $input Original chat input.
 * @param array{roster:list<array{member:string,policy?:array<string,mixed>}>,messages:array<mixed>,paused:bool} $routing Resolved roster and transcript.
 * @param array{author:string,mentions:list<array{type:string,id:string}>,roles?:list<string>,is_owner?:bool,hops?:int,hop_limit?:int} $facts Trusted message facts.
 * @param int $depth Agent-triggered hops since the user message.
 * @return array{turns:list<array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int}>,add:list<array{member:string,policy:array{respond:string}}>}
 */
function agents_chat_response_plan( array $input, array $routing, array $facts, int $depth ): array {
	if ( $routing['paused'] ) {
		return array(
			'turns' => array(),
			'add'   => array(),
		);
	}
	$authors  = agents_chat_transcript_authors( $routing['messages'] );
	$decision = WP_Agent_Response_Router::decide( $routing['roster'], $facts + array( 'is_new_conversation' => array() === $routing['messages'] ), $authors, WP_Agent_Conversation_Member_Store::site_policy() );
	$turns    = array();
	$agents   = wp_get_agents();
	foreach ( $decision['responders'] as $slug ) {
		if ( ! isset( $agents[ $slug ] ) || ! agents_chat_permission( array( 'agent' => $slug ) + $input ) ) {
			continue;
		}
		$turns[] = array(
			'agent_slug' => $slug,
			'run_id'     => WP_Agent_Chat_Run_Control::generate_run_id(),
			'judge'      => true === ( $decision['decisions'][ $slug ]['judge'] ?? false ),
			'criteria'   => $decision['decisions'][ $slug ]['criteria'] ?? '',
			'depth'      => $depth,
		);
	}
	$allowed = array_column( $turns, 'agent_slug' );
	$add     = array_values( array_filter( $decision['to_add'], static fn( array $entry ): bool => in_array( substr( $entry['member'], 6 ), $allowed, true ) ) );
	return array(
		'turns' => $turns,
		'add'   => $add,
	);
}

/**
 * Claim the first run before appending the inbound message and any joins.
 *
 * @param array<mixed> $input Chat input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @param array{roster:list<array{member:string,policy?:array<string,mixed>}>,scope:array{type:string,id:string},members:WP_Agent_Conversation_Member_Store,messages:array<mixed>,paused:bool} $routing Resolved routing context.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_route_message( array $input, array $context, array $routing ) {
	$principal = $context['principal'];
	$is_agent  = $principal instanceof WP_Agent_Execution_Principal && WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source;
	$agent     = $is_agent ? WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal ) : null;
	$user_id   = $principal instanceof WP_Agent_Execution_Principal && ! $is_agent ? $principal->acting_user_id : 0;
	$user      = $user_id > 0 && function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
	$mentions  = agents_chat_mentions( $input['mentions'] ?? null );
	$facts     = array(
		'author'   => $is_agent ? 'agent:' . $agent : 'user:' . $user_id,
		'roles'    => $user instanceof \WP_User ? array_values( $user->roles ) : array(),
		'is_owner' => $principal instanceof WP_Agent_Execution_Principal && $principal->conversation_owner() === $context['owner'],
		'mentions' => $mentions,
	);

	$input['run_id'] = agents_chat_optional_string( $input['run_id'] ?? null ) ?? WP_Agent_Chat_Run_Control::generate_run_id();
	$plan            = $is_agent && null === $agent ? array(
		'turns' => array(),
		'add'   => array(),
	) : agents_chat_response_plan( $input, $routing, $facts, 0 );

	$messages = WP_Agent_Default_Chat_Handler::input_messages( agents_chat_string_keyed_array( $input ) );
	if ( is_wp_error( $messages ) ) {
		return $messages;
	}
	$ingress_id = WP_Agent_Chat_Run_Control::generate_run_id( 'ingress_' );
	foreach ( $messages as &$message ) {
		$message  = WP_Agent_Message::with_turn_author( $message, '', $user_id );
		$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		unset( $metadata['mentions'], $metadata['_agents_chat_run_id'] );
		$metadata['_agents_chat_ingress_id'] = $ingress_id;
		if ( null !== $agent ) {
			$metadata['agent_slug'] = $agent;
		}
		if ( array() !== $mentions ) {
			$metadata['mentions'] = $mentions;
		}
		$message['metadata'] = $metadata;
	}
	unset( $message );
	$store = $context['conversation_store'];
	$id    = agents_chat_optional_string( $input['session_id'] ?? null );
	if ( null === $store || null === $id ) {
		return new \WP_Error( 'agents_chat_run_session_unreadable', 'No conversation session is available.' );
	}
	$prepare = static fn() => agents_chat_add_members( $routing, $plan['add'] ) ? null : agents_member_store_unavailable();
	$pending = array(
		'append' => static fn( callable $defer ): bool => WP_Agent_Conversation_Events::append( $store, $id, array_values( $messages ), array( 'run_id' => $input['run_id'] ), $defer ),
		'entry'  => agents_chat_routing_source( $input, $principal ) + array(
			'facts'      => $facts,
			'route'      => ! $is_agent || null !== $agent,
			'ingress_id' => $ingress_id,
		),
	);
	if ( array() === $plan['turns'] ) {
		$result = agents_chat_run_claimed(
			$input,
			static fn() => $prepare() ?? array(
				'session_id'       => $input['session_id'],
				'reply'            => '',
				'responders'       => array(),
				'message_appended' => true,
			) + ( $routing['paused'] ? array( 'paused' => true ) : array() ),
			$context,
			$pending
		);
		if ( is_array( $result ) && empty( $result['queued'] ) ) {
			agents_chat_drain_pending( $input['run_id'], $context['workspace'] );
		}
		return $result;
	}

	$plan['turns'][0]['run_id'] = $input['run_id'];
	return agents_chat_run_responders( $input, $context, $plan['turns'], $prepare, $pending );
}

/**
 * Persist automatic joins in the scope that owns the effective roster.
 *
 * @param array{scope:array{type:string,id:string},members:WP_Agent_Conversation_Member_Store} $routing Routing context.
 * @param list<array{member:string,policy:array{respond:string}}>                                           $add New members.
 */
function agents_chat_add_members( array $routing, array $add ): bool {
	foreach ( $add as $entry ) {
		if ( ! $routing['members']->update( $routing['scope']['type'], $routing['scope']['id'], $entry['member'], $entry['policy'], true ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Run synchronous responders in order; park the remaining plan on a pending run.
 *
 * @param array<mixed> $input Original transport input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @param list<array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int,source?:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}}> $turns Ordered plan.
 * @param callable|null $prepare Write to execute when the first claim is held.
 * @param array{entry:array<string,mixed>,append:callable(callable(\Closure():void):void):bool}|null $pending_ingress Routed ingress.
 * @param string|null $previous Terminal or waiting run handing off its claim.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_run_responders( array $input, array $context, array $turns, ?callable $prepare = null, ?array $pending_ingress = null, ?string $previous = null ) {
	$previous_user = get_current_user_id();
	try {
		return agents_chat_run_responder_chain( $input, $context, $turns, $prepare, $pending_ingress, $previous );
	} finally {
		if ( function_exists( 'wp_set_current_user' ) && get_current_user_id() !== $previous_user ) {
			wp_set_current_user( $previous_user );
		}
	}
}

/**
 * Execute the chain inside a restorable WordPress user context.
 *
 * @param array<mixed> $input Original transport input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @param list<array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int,source?:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}}> $turns Ordered plan.
 * @param callable|null $prepare First-turn preparation.
 * @param array{entry:array<string,mixed>,append:callable(callable(\Closure():void):void):bool}|null $pending_ingress Routed ingress.
 * @param string|null $previous Terminal or waiting run holding the session claim.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_run_responder_chain( array $input, array $context, array $turns, ?callable $prepare, ?array $pending_ingress, ?string $previous ) {
	$output     = array(
		'session_id' => $input['session_id'],
		'reply'      => '',
	);
	$responders = array();
	while ( array() !== $turns ) {
		// Someone may have paused the conversation while an earlier turn ran.
		if ( null !== $previous ) {
			$routing = agents_chat_routing_context( $input, $context );
			if ( is_array( $routing ) && $routing['paused'] ) {
				break;
			}
		}
		$turn         = array_shift( $turns );
		$turn_input   = $input;
		$turn_context = $context;
		if ( isset( $turn['source'] ) ) {
			$turn_input   = $turn['source']['input'];
			$turn_context = agents_chat_restore_routing_source( $turn['source'] );
			if ( null === $turn_context || ! agents_chat_permission( array( 'agent' => $turn['agent_slug'] ) + $turn_input ) ) {
				continue;
			}
		}
		$runtime_input = array_replace( $turn_input, array(
			'agent'                  => $turn['agent_slug'],
			'run_id'                 => $turn['run_id'],
			'judge'                  => $turn['judge'],
			'judge_criteria'         => $turn['judge'] ? ( $turn['criteria'] ?? '' ) : '',
			'_agents_routed_turn'    => true,
			'_agents_reply_to_agent' => $turn['depth'] > 0,
			'_agents_hops'           => $turn['depth'],
			'_agents_original_agent' => $turn_input['agent'] ?? null,
		) );
		$result        = agents_chat_dispatch_turn( $runtime_input, $turn_context, $prepare, $pending_ingress, $previous );
		if ( is_wp_error( $result ) || true === ( $result['queued'] ?? false ) ) {
			if ( null !== $previous ) {
				agents_chat_drain_pending( $previous, $context['workspace'] );
			}
			return $result;
		}
		$previous        = $turn['run_id'];
		$pending_ingress = null;
		$prepare         = null;
		$status          = agents_chat_routed_status( $result );
		if ( WP_Agent_Chat_Run_Control::STATUS_QUEUED === $status ) {
			$result['status'] = WP_Agent_Run_Outcome::STATUS_PENDING;
		}
		$output       = array() === $responders ? $result + $output : $output;
		$responders[] = array(
			'agent_slug' => $turn['agent_slug'],
			'run_id'     => $turn['run_id'],
			'reply'      => $result['reply'] ?? '',
			'status'     => $status,
		);
		if ( ! WP_Agent_Chat_Run_Control::is_terminal_status( $status ) ) {
			$source  = agents_chat_routing_source( $turn_input, $turn_context['principal'] );
			$pending = WP_Agent_Chat_Run_Control::continue_after_run( $turn['run_id'], $context['workspace'], $source + array(
				'turns' => $turns,
				'turn'  => $turn,
			) );
			if ( is_wp_error( $pending ) ) {
				return $pending;
			}
			foreach ( $turns as $next ) {
				$responders[] = array(
					'agent_slug' => $next['agent_slug'],
					'run_id'     => $next['run_id'],
					'status'     => WP_Agent_Chat_Run_Control::STATUS_QUEUED,
				);
			}
			$previous = null; // The continuation now owns the handoff.
			break;
		}
		if ( true === ( $result['declined'] ?? false ) && $turn['judge'] ) {
			$responders[ array_key_last( $responders ) ]['declined'] = true;
		}
		if ( WP_Agent_Chat_Run_Control::STATUS_COMPLETED === $status && empty( $result['declined'] ) ) {
			$reply_turns = agents_chat_reply_turns( $turn_input, $turn_context, $turn );
			if ( isset( $turn['source'] ) ) {
				$reply_turns = array_map( static fn( array $reply ): array => $reply + array( 'source' => $turn['source'] ), $reply_turns );
			}
			$turns = agents_chat_queue_reply_turns( $turns, $reply_turns );
		}
		// Later turns consume the persisted transcript, not a second copy of the input.
		unset( $input['message'], $input['input_messages'], $input['history'], $input['attachments'], $input['mentions'] );
	}
	if ( null !== $previous ) {
		agents_chat_drain_pending( $previous, $context['workspace'] );
	}
	$output['session_id']       = $input['session_id'];
	$output['responders']       = $responders;
	$output['message_appended'] = true;
	return $output;
}

/** @param array<string,mixed> $result Runtime result. */
function agents_chat_routed_status( array $result ): string {
	return match ( $result['status'] ?? null ) {
		'queued', 'accepted' => WP_Agent_Chat_Run_Control::STATUS_QUEUED,
		default => WP_Agent_Run_Outcome::run_control_status( $result ),
	};
}

/**
 * Persist a reply-only handler's result before releasing the session claim.
 * Runtimes using claim-bound transcript writes already stamped their replies.
 *
 * @param array<mixed> $input Runtime input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @param array<string,mixed> $result Runtime result.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_record_reply( array $input, array $context, array $result ) {
	if ( true === ( $input['judge'] ?? false ) && true === ( $result['declined'] ?? false ) ) {
		unset( $result['run_outcome'] );
		return array_replace( $result, array(
			'reply'     => '',
			'status'    => 'completed',
			'completed' => true,
			'messages'  => array(),
		) );
	}
	$reply = agents_chat_optional_string( $result['reply'] ?? null ) ?? '';
	if ( WP_Agent_Chat_Run_Control::STATUS_COMPLETED !== agents_chat_routed_status( $result ) || '' === $reply ) {
		return $result;
	}
	$store  = $context['conversation_store'];
	$id     = agents_chat_optional_string( $input['session_id'] ?? null );
	$run_id = agents_chat_optional_string( $input['run_id'] ?? null );
	$token  = agents_chat_optional_string( $input['_agents_run_claim_token'] ?? null );
	if ( null === $store || null === $id || null === $run_id || null === $token ) {
		return new \WP_Error( 'agents_chat_run_session_unreadable', 'The reply has no claimed conversation session.' );
	}
	$session  = $store->get_session( $id );
	$messages = is_array( $session['messages'] ?? null ) ? $session['messages'] : array();
	foreach ( $messages as $message ) {
		$metadata = is_array( $message ) && is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		if ( is_array( $message ) && 'assistant' === ( $message['role'] ?? null ) && ( $metadata['_agents_chat_run_id'] ?? null ) === $run_id ) {
			return $result;
		}
	}
	$message = WP_Agent_Message::text( 'assistant', $reply, array( 'mentions' => agents_chat_mentions( $result['mentions'] ?? null ) ) );
	$write   = WP_Agent_Chat_Run_Control::append_run_messages( $run_id, $token, array( $message ), $context['workspace'], $store );
	return is_wp_error( $write ) ? $write : $result;
}

/**
 * Route structured mentions on assistant replies attributed to the completed run.
 *
 * @param array<mixed> $input Original chat input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @param array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int} $turn Previous turn.
 * @return list<array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int}>
 */
function agents_chat_reply_turns( array $input, array $context, array $turn ): array {
	/**
	 * Maximum number of agent-triggered hops after each user message.
	 *
	 * @param int          $hop_limit Hop limit.
	 * @param array<mixed> $input     Chat input, including session_id for per-conversation limits.
	 */
	$hop_limit = (int) apply_filters( 'agents_chat_mention_depth_limit', WP_Agent_Response_Router::DEFAULT_HOP_LIMIT, $input );
	$routing   = agents_chat_routing_context( $input, $context );
	if ( ! is_array( $routing ) ) {
		return array();
	}
	$mentions = array();
	foreach ( $routing['messages'] as $message ) {
		if ( ! is_array( $message ) ) {
			continue;
		}
		$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		if ( 'assistant' === ( $message['role'] ?? null ) && ( $metadata['_agents_chat_run_id'] ?? null ) === $turn['run_id'] && ( $metadata['agent_slug'] ?? null ) === $turn['agent_slug'] ) {
			$mentions = array_merge( $mentions, agents_chat_mentions( $metadata['mentions'] ?? null ) );
		}
	}
	// The router applies each member's `agents` policy and stops the chain at the hop limit.
	$plan = agents_chat_response_plan( $input, $routing, array(
		'author'    => 'agent:' . $turn['agent_slug'],
		'mentions'  => $mentions,
		'hops'      => $turn['depth'],
		'hop_limit' => max( 0, $hop_limit ),
	), $turn['depth'] + 1 );
	return agents_chat_add_members( $routing, $plan['add'] ) ? $plan['turns'] : array();
}

/**
 * Queue the turns a reply leads to. An agent that is already waiting keeps its one turn: by then
 * the reply is in the transcript it reads. Being called on means it can no longer decline.
 *
 * @param list<array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int,source?:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}}> $turns Waiting turns.
 * @param list<array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int,source?:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}}> $reply_turns Turns the reply leads to.
 * @return list<array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int,source?:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}}>
 */
function agents_chat_queue_reply_turns( array $turns, array $reply_turns ): array {
	foreach ( $reply_turns as $reply_turn ) {
		foreach ( $turns as $index => $turn ) {
			if ( $turn['agent_slug'] === $reply_turn['agent_slug'] ) {
				$turns[ $index ]['judge'] = $turn['judge'] && $reply_turn['judge'];
				continue 2;
			}
		}
		$turns[] = $reply_turn;
	}
	return $turns;
}

/**
 * Capture routing context without duplicating transcript content or persisting a store object.
 *
 * @param array<mixed> $input Original ingress input.
 * @return array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}
 */
function agents_chat_routing_source( array $input, ?WP_Agent_Execution_Principal $principal ): array {
	unset( $input['conversation_store'], $input['message'], $input['input_messages'], $input['history'], $input['attachments'], $input['mentions'] );
	return array(
		'input'     => $input,
		'principal' => $principal?->to_array(),
		'user_id'   => get_current_user_id(),
	);
}

/**
 * Restore the original sender, never the user completing the previous run.
 *
 * @param array{input:array<mixed>,principal:?array<string,mixed>,user_id:int} $source Stored routing context.
 * @return array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store}|null
 */
function agents_chat_restore_routing_source( array $source ): ?array {
	$principal = agents_chat_principal_from_input( array( 'principal' => $source['principal'] ) );
	if ( ! $principal instanceof WP_Agent_Execution_Principal ) {
		return null;
	}
	if ( function_exists( 'wp_set_current_user' ) ) {
		wp_set_current_user( $source['user_id'] );
	}
	$context = WP_Agent_Chat_Run_Control::context_from_input( array( 'principal' => $principal ) + $source['input'], true );
	return is_wp_error( $context ) ? null : $context;
}

/**
 * Route an accepted batch against the current conversation and roster.
 *
 * @param string $run_id Terminal or waiting run holding the session claim.
 * @param WP_Agent_Workspace_Scope|null $workspace Run workspace.
 */
function agents_chat_drain_pending( string $run_id, ?WP_Agent_Workspace_Scope $workspace ): void {
	$previous_user = get_current_user_id();
	try {
		while ( true ) {
			$items = WP_Agent_Chat_Run_Control::take_pending_messages( $run_id, $workspace );
			if ( is_wp_error( $items ) || array() === $items ) {
				return;
			}
			$turns = array();
			/** @var list<array{input:array<mixed>,principal:?array<string,mixed>,user_id:int,route:bool,ingress_id:string,facts:array{author:string,mentions:list<array{type:string,id:string}>,roles?:list<string>,is_owner?:bool}}> $items */
			foreach ( $items as $source ) {
				$input   = $source['input'];
				$context = agents_chat_restore_routing_source( $source );
				$routing = null === $context ? null : agents_chat_routing_context( array( 'mentions' => $source['facts']['mentions'] ) + $input, $context );
				if ( ! $source['route'] || ! is_array( $routing ) ) {
					continue;
				}
				// The router expects prior speakers, not the queued message itself or later arrivals.
				foreach ( $routing['messages'] as $offset => $message ) {
					$metadata = is_array( $message ) && is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
					if ( ( $metadata['_agents_chat_ingress_id'] ?? null ) === $source['ingress_id'] ) {
						$routing['messages'] = array_slice( $routing['messages'], 0, $offset );
						break;
					}
				}
				$facts             = $source['facts'];
				$facts['is_owner'] = $context['principal']?->conversation_owner() === $context['owner'];
				$plan              = agents_chat_response_plan( $input, $routing, $facts, 0 );
				if ( ! agents_chat_add_members( $routing, $plan['add'] ) ) {
					do_action( 'agents_chat_dispatch_failed', 'agents_member_store_unavailable', $input );
					continue;
				}
				foreach ( $plan['turns'] as $turn ) {
					$slug = $turn['agent_slug'];
					unset( $turns[ $slug ] );
					$turns[ $slug ] = $turn + array( 'source' => $source );
				}
			}
			if ( array() !== $turns ) {
				$source  = reset( $turns )['source'];
				$context = agents_chat_restore_routing_source( $source );
				if ( null !== $context ) {
					$result = agents_chat_run_responders( $source['input'], $context, array_values( $turns ), null, null, $run_id );
					if ( is_wp_error( $result ) ) {
						do_action( 'agents_chat_dispatch_failed', $result->get_error_code(), $source['input'] );
					}
					return;
				}
			}
		}
	} catch ( \Throwable $error ) {
		WP_Agent_Chat_Run_Control::take_pending_messages( $run_id, $workspace, true );
		do_action( 'agents_chat_dispatch_failed', 'pending_routing_failed', array() );
	} finally {
		if ( function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( $previous_user );
		}
	}
}

/**
 * Go on with the agents behind a run that ended or is waiting for its agent.
 *
 * @param array<string,mixed> $run Run that let go of the session.
 * @param WP_Agent_Workspace_Scope|null $workspace Run workspace.
 * @param array{input:array<mixed>,principal:?array<string,mixed>,turns:list<array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int,source?:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}}>,turn:array{agent_slug:string,run_id:string,judge:bool,criteria?:string,depth:int,source?:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}},user_id:int} $continuation Private continuation.
 */
function agents_chat_resume_responders( array $run, ?WP_Agent_Workspace_Scope $workspace, array $continuation ): void {
	$input         = $continuation['input'];
	$run_id        = agents_chat_optional_string( $run['run_id'] ?? null ) ?? '';
	$previous_user = get_current_user_id();
	try {
		$context = agents_chat_restore_routing_source( $continuation );
		if ( null === $context || ! is_array( agents_chat_routing_context( $input, $context ) ) ) {
			agents_chat_drain_pending( $run_id, $workspace );
			return;
		}
		$context['workspace'] = $workspace;
		$turns                = array_values( array_filter( $continuation['turns'], static fn( array $turn ): bool => isset( $turn['source'] ) || agents_chat_permission( array( 'agent' => $turn['agent_slug'] ) + $input ) ) );
		if ( WP_Agent_Chat_Run_Control::STATUS_COMPLETED === $run['status'] ) {
			$reply_turns = agents_chat_reply_turns( $input, $context, $continuation['turn'] );
			if ( isset( $continuation['turn']['source'] ) ) {
				$source      = $continuation['turn']['source'];
				$reply_turns = array_map( static fn( array $reply ): array => $reply + array( 'source' => $source ), $reply_turns );
			}
			$turns = agents_chat_queue_reply_turns( $turns, $reply_turns );
		}
		$result = agents_chat_run_responders( $input, $context, $turns, null, null, $run_id );
		if ( is_wp_error( $result ) ) {
			do_action( 'agents_chat_dispatch_failed', $result->get_error_code(), $input );
		}
	} catch ( \Throwable $error ) {
		agents_chat_drain_pending( $run_id, $workspace );
		do_action( 'agents_chat_dispatch_failed', 'continuation_failed', $input );
	} finally {
		if ( function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( $previous_user );
		}
	}
}

add_action( 'agents_chat_run_continue', __NAMESPACE__ . '\\agents_chat_resume_responders', 10, 3 );
add_action( 'agents_chat_pending_ready', __NAMESPACE__ . '\\agents_chat_drain_pending', 10, 2 );
