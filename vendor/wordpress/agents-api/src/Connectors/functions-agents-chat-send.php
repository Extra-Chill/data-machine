<?php
/**
 * Shared authorization for sending and discovering targets during a claimed turn.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Owner_Access;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

use function AgentsAPI\Core\Database\Chat\agents_conversation_session_owner_allowed;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_owner_forbidden;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_owner_resolver;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_row_owner;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_string_value;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_session_matches_owner;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_session_matches_workspace;

defined( 'ABSPATH' ) || exit;

function agents_chat_send_permission(): bool {
	return null !== WP_Agent_Ability_Dispatcher::current_chat_claim();
}

/**
 * Run under the asking person's identity and capability ceiling, with a verified origin.
 *
 * @param callable(array{sender:array{session_id:string,agent:string,hops:int,chain:string,source:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}},person:WP_Agent_Execution_Principal,claim:array{run_id:string,token:string,workspace:?WP_Agent_Workspace_Scope},workspace:WP_Agent_Workspace_Scope,store:WP_Agent_Table_Conversation_Store,channels:WP_Agent_Channel_Store,origin_owner:array{type:string,key:string}}): (array<string,mixed>|\WP_Error) $execute Send or discovery callback.
 * @param array<string,mixed>|null $run_bound_input Send input, when the ability has a runtime-bound run_id field.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_with_send_source( callable $execute, ?array $run_bound_input = null ): array|\WP_Error {
	$claim = WP_Agent_Ability_Dispatcher::current_chat_claim();
	$call  = WP_Agent_Ability_Dispatcher::current_model_call();
	if ( null === $claim || null === $call || ( null !== $run_bound_input && ( $run_bound_input['run_id'] ?? null ) !== $claim['run_id'] ) ) {
		return new \WP_Error( 'agents_send_run_forbidden', 'A runtime-bound turn is required.', array( 'status' => 403 ) );
	}
	$site      = agents_a2a_site_workspace();
	$workspace = $claim['workspace'] ?? $site;
	if ( $workspace->to_array() !== $site->to_array() ) {
		return new \WP_Error( 'agents_send_invalid_workspace', 'Send only supports the current site.' );
	}
	$sender = WP_Agent_Chat_Run_Control::send_source( $claim['run_id'], $claim['token'], $call['agent'], $claim['workspace'] );
	if ( is_wp_error( $sender ) ) {
		return $sender;
	}
	$previous_user = get_current_user_id();
	try {
		$context = agents_chat_restore_routing_source( $sender['source'] );
		$person  = $context['principal'] ?? null;
		if ( null === $person ) {
			return new \WP_Error( 'agents_send_no_person', 'This turn has no asking person who can read the site.' );
		}
		return \WP_Agent_Capability_Scope::run( $person->capability_ceiling, static function () use ( $person, $workspace, $sender, $claim, $execute ): array|\WP_Error {
			if ( ! WP_Agent_Channel_Owner_Access::is_site_user( $person ) ) {
				return new \WP_Error( 'agents_send_no_person', 'This turn has no asking person who can read the site.' );
			}
			$store    = WP_Agent_Conversation_Sessions::get_store( array( 'principal' => $person ) );
			$channels = WP_Agent_Channel_Owner_Access::store();
			if ( ! $store instanceof WP_Agent_Table_Conversation_Store || null === $channels || ! WP_Agent_Conversation_Member_Store::enabled() ) {
				return new \WP_Error( 'agents_send_store_unavailable', 'Send requires the built-in channel stores.' );
			}
			$origin       = $store->get_session( $sender['session_id'], false );
			$origin_owner = null === $origin ? null : agents_conversation_sessions_row_owner( $origin );
			if ( null === $origin || null === $origin_owner || ! agents_conversation_sessions_session_matches_workspace( $origin, $workspace ) || null === WP_Agent_Chat_Run_Control::get_run( $claim['run_id'], $claim['workspace'], $origin_owner ) ) {
				return new \WP_Error( 'agents_send_run_forbidden', 'The calling turn has no conversation on this site.', array( 'status' => 403 ) );
			}
			return $execute( compact( 'sender', 'person', 'claim', 'workspace', 'store', 'channels', 'origin_owner' ) );
		} );
	} finally {
		wp_set_current_user( $previous_user );
	}
}

/** @param array<string,mixed> $channel Channel row. */
function agents_chat_is_send_channel( array $channel ): bool {
	return '' === $channel['connector'] && array() === WP_Agent_Channel_Store::direct_pair( $channel );
}

function agents_chat_send_invalid_target(): \WP_Error {
	return new \WP_Error( 'agents_send_invalid_target', 'The target must be a native channel or channel conversation on this site.', array( 'status' => 400 ) );
}

/**
 * Authorize the same target for send and discovery. Discovery supplies batched
 * data for the built-in resolver; host resolvers still get the normal append check.
 *
 * @param array{type:string,key:string} $owner Target owner.
 * @param array<string,mixed> $channel Target channel.
 * @param array<string,mixed>|null $session Session summary, if the target exists.
 * @param array{scopes:list<array{type:string,id:string}>,rosters:array<string,array<int|string,array<string,array<string,mixed>>|null>>,participant:bool}|null $batch Preloaded authorization data.
 * @return list<array{member:string,policy?:array<string,mixed>}>|\WP_Error Effective roster or refusal.
 */
function agents_chat_send_target( WP_Agent_Execution_Principal $person, string $agent, WP_Agent_Workspace_Scope $workspace, array $owner, array $channel, ?string $id, ?array $session, ?array $batch = null ): array|\WP_Error {
	if ( ! agents_chat_is_send_channel( $channel ) || agents_conversation_sessions_string_value( $channel['id'] ) !== $owner['key'] || ( null !== $id && null === $session ) || ( null !== $session && ( ! agents_conversation_sessions_session_matches_owner( $session, $owner ) || ! agents_conversation_sessions_session_matches_workspace( $session, $workspace ) ) ) ) {
		return agents_chat_send_invalid_target();
	}
	$members      = new WP_Agent_Conversation_Member_Store();
	$scopes       = $batch['scopes'] ?? WP_Agent_Conversation_Member_Store::scopes( $owner, $id ?? '' );
	$roster_scope = null;
	$roster       = ( null !== $batch || $members->maybe_install_schema() ) ? $members->resolve( $scopes, agents_chat_optional_string( $session['agent_slug'] ?? null ) ?? '', $roster_scope, $batch['rosters'] ?? null ) : null;
	if ( null === $roster || ! in_array( 'agent:' . $agent, array_column( $roster, 'member' ), true ) ) {
		return agents_conversation_session_owner_forbidden( 'channel' );
	}
	$allowed = agents_conversation_session_owner_resolver( 'channel' ) instanceof WP_Agent_Channel_Owner_Access
		? WP_Agent_Channel_Owner_Access::can_read_channel(
			$person,
			$channel,
			$session,
			static fn(): bool => $batch['participant'] ?? ( WP_Agent_Channel_Owner_Access::store()?->has_participant( (int) $owner['key'], array( 'wp:' . $person->acting_user_id ) ) ?? false ),
			static fn(): bool => in_array( 'user:' . $person->acting_user_id, array_column( $roster, 'member' ), true ),
			static fn(): bool => false // Fixed direct channels were already excluded.
		)
		: agents_conversation_session_owner_allowed( $person, $owner, 'append', $session );
	return $allowed ? $roster : agents_conversation_session_owner_forbidden( 'channel' );
}

/**
 * @param array<mixed> $source Stored chat input.
 * @return array<mixed>
 */
function agents_chat_send_routing_input( array $source, ?string $id ): array {
	return array(
		'agent'      => '',
		'session_id' => $id,
	) + $source;
}
