<?php
/**
 * Discover native destinations for the current agent turn.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Pause_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

use function AgentsAPI\Core\Database\Chat\agents_channel_object_schema;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_owner_allowed;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_int_value;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_string_value;
use function AgentsAPI\Core\Database\Chat\agents_pause_store_unavailable;

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', static function (): void {
	if ( wp_has_ability( 'agents/list-send-targets' ) ) {
		return;
	}
	$string = array( 'type' => 'string' );
	$id     = array(
		'type'    => 'integer',
		'minimum' => 1,
	);
	$bool   = array( 'type' => 'boolean' );
	$parent = agents_channel_object_schema( array(
		'channel_id' => $id,
		'name'       => $string,
	), array( 'channel_id' ) );
	$agent  = agents_channel_object_schema( array(
		'slug'  => $string,
		'label' => $string,
	), array( 'slug', 'label' ) );
	$thread = agents_channel_object_schema( array(
		'session_id'    => $string,
		'title'         => $string,
		'last_activity' => $string,
		'paused'        => $bool,
	), array( 'session_id', 'title', 'last_activity', 'paused' ) );
	$fields = array(
		'channel_id'       => $id,
		'name'             => $string,
		'parent'           => array( 'type' => array( 'object', 'null' ) ) + $parent,
		'channel_target'   => $bool + array( 'description' => 'Whether the channel itself accepts a send; otherwise only its listed threads do.' ),
		'session_id'       => array( 'type' => array( 'string', 'null' ) ),
		'paused'           => $bool,
		'agents'           => array(
			'type'  => 'array',
			'items' => $agent,
		),
		'threads'          => array(
			'type'  => 'array',
			'items' => $thread,
		),
		'has_more_threads' => $bool,
	);
	wp_register_ability( 'agents/list-send-targets', array(
		'label'               => 'List Send Targets',
		'description'         => 'Return the native channels and recent threads where the current agent can post for the asking person, and the agents that person can chat with in each channel.',
		'category'            => 'agents-api',
		'input_schema'        => agents_channel_object_schema( array(
			'search'  => $string,
			'limit'   => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 50,
			),
			'threads' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => 50,
				'default' => 10,
			),
			'cursor'  => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
		) ) + array( 'additionalProperties' => false ),
		'output_schema'       => agents_channel_object_schema( array(
			'channels'    => array(
				'type'  => 'array',
				'items' => agents_channel_object_schema( $fields, array_keys( $fields ) ),
			),
			'has_more'    => $bool,
			'next_cursor' => array( 'type' => array( 'integer', 'null' ) ),
		), array( 'channels', 'has_more', 'next_cursor' ) ),
		'permission_callback' => __NAMESPACE__ . '\\agents_chat_send_permission',
		'execute_callback'    => __NAMESPACE__ . '\\agents_list_send_targets',
		'meta'                => array( 'annotations' => array( 'readonly' => true ) ),
	) );
} );

/**
 * @param array<string,mixed>|null $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_list_send_targets( ?array $input = null ): array|\WP_Error {
	return agents_chat_with_send_source( static fn( array $source ) => agents_chat_list_send_targets( $input ?? array(), $source['person'], $source['sender']['agent'], $source['sender']['source']['input'], $source['workspace'], $source['store'], $source['channels'] ) );
}

/**
 * Page across channel groups, counting only results visible to this turn.
 *
 * @param array<string,mixed> $input Ability input.
 * @param array<mixed> $chat_input Stored chat input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_list_send_targets( array $input, WP_Agent_Execution_Principal $person, string $agent, array $chat_input, WP_Agent_Workspace_Scope $workspace, WP_Agent_Table_Conversation_Store $store, WP_Agent_Channel_Store $channels ): array|\WP_Error {
	$limit        = max( 1, min( 100, agents_conversation_sessions_int_value( $input['limit'] ?? 50 ) ) );
	$thread_limit = max( 0, min( 50, agents_conversation_sessions_int_value( $input['threads'] ?? 10 ) ) );
	$cursor       = max( 0, agents_conversation_sessions_int_value( $input['cursor'] ?? 0 ) );
	$search       = trim( agents_conversation_sessions_string_value( $input['search'] ?? '' ) );
	$results      = array();
	$skipped      = 0;
	$members      = new WP_Agent_Conversation_Member_Store();
	$pauses       = new WP_Agent_Conversation_Pause_Store();

	// An uninstalled roster table has no explicit members. Discovery does not create it.
	$has_rosters = false !== get_option( WP_Agent_Conversation_Member_Store::SCHEMA_VERSION_OPTION );
	for ( $offset = 0; ; $offset += 100 ) {
		$page      = $channels->list_channels( null, $offset, 100 );
		$native    = array_filter( $page, agents_chat_is_send_channel( ... ) );
		$rows      = array();
		$scope_ids = array();
		$main_ids  = array();
		foreach ( $native as $channel ) {
			$id               = agents_conversation_sessions_int_value( $channel['id'] );
			$rows[ $id ]      = $channel;
			$scope_ids[ $id ] = (string) $id;
			$main_id          = agents_chat_optional_string( $channel['main_session_id'] );
			if ( null !== $main_id ) {
				$main_ids[] = $main_id;
			}
			if ( is_int( $channel['parent_id'] ) ) {
				$scope_ids[ $channel['parent_id'] ] = (string) $channel['parent_id'];
			}
		}
		$ids           = array_keys( $rows );
		$scope_ids     = array_values( $scope_ids );
		$rosters       = $has_rosters ? $members->local_members_batch( 'channel', $scope_ids ) : array_fill_keys( $scope_ids, array() );
		$main_rosters  = $has_rosters ? $members->local_members_batch( 'session', $main_ids ) : array_fill_keys( $main_ids, array() );
		$channel_pause = $pauses->paused_ids( 'channel', $scope_ids );
		$main_pauses   = $pauses->paused_ids( 'session', $main_ids );
		if ( false === $channel_pause || false === $main_pauses ) {
			return agents_pause_store_unavailable();
		}
		$participants = array_fill_keys( $channels->participant_channel_ids( array( '' => array( 'wp:' . $person->acting_user_id ) ), $ids ), true );
		foreach ( $native as $channel ) {
			$id         = agents_conversation_sessions_int_value( $channel['id'] );
			$owner      = array(
				'type' => 'channel',
				'key'  => (string) $id,
			);
			$main       = agents_chat_optional_string( $channel['main_session_id'] );
			$name       = agents_conversation_sessions_string_value( $channel['name'] );
			$named      = agents_chat_send_target_matches( $name, $search );
			$batch      = array(
				'scopes'      => WP_Agent_Conversation_Member_Store::scopes( $owner, '', $rows ),
				'rosters'     => array( 'channel' => $rosters ),
				'participant' => isset( $participants[ $id ] ),
			);
			$main_batch = $batch;
			if ( null !== $main ) {
				array_unshift( $main_batch['scopes'], array(
					'type' => 'session',
					'id'   => $main,
				) );
				$main_batch['rosters']['session'] = $main_rosters;
			}
			$roster   = agents_chat_send_target( $person, $agent, $workspace, $owner, $channel, $main, null === $main ? null : $store->get_session( $main, false ), $main_batch );
			$can_send = ! is_wp_error( $roster );
			$paused   = agents_chat_send_target_paused( $batch['scopes'], array( 'channel' => $channel_pause ) );
			$threads  = agents_chat_send_target_threads( $thread_limit, $named ? '' : $search, $person, $agent, $workspace, $store, $owner, $channel, $batch, $channel_pause, $has_rosters );
			if ( is_wp_error( $threads ) ) {
				return $threads;
			}
			if ( ! ( $can_send && $named ) && array() === $threads ) {
				continue;
			}
			if ( $skipped < $cursor ) {
				++$skipped;
				continue;
			}
			if ( count( $results ) === $limit ) {
				return array(
					'channels'    => $results,
					'has_more'    => true,
					'next_cursor' => $skipped + $limit,
				);
			}
			$parent = null;
			if ( is_int( $channel['parent_id'] ) ) {
				$parent_id = $channel['parent_id'];
				$parent    = array( 'channel_id' => $parent_id );
				if ( agents_conversation_session_owner_allowed( $person, array(
					'type' => 'channel',
					'key'  => (string) $parent_id,
				), 'read' ) ) {
					$parent_row     = $rows[ $parent_id ] ?? $channels->get_channel( $parent_id );
					$parent['name'] = agents_conversation_sessions_string_value( $parent_row['name'] ?? '' );
				}
			}
			if ( null !== $main && $can_send ) {
				$paused = $paused || isset( $main_pauses[ $main ] );
			}
			$agent_roster = $roster;
			if ( is_wp_error( $agent_roster ) ) {
				$scope        = null;
				$agent_roster = $members->resolve( $batch['scopes'], $agent, $scope, $batch['rosters'] ) ?? array();
			}
			$results[] = array(
				'channel_id'       => $id,
				'name'             => $name,
				'parent'           => $parent,
				'channel_target'   => $can_send,
				'session_id'       => $can_send ? $main : null,
				'paused'           => $paused,
				'agents'           => agents_chat_send_target_agents( $agent_roster, agents_chat_send_routing_input( $chat_input, $can_send ? $main : agents_chat_optional_string( $threads[0]['session_id'] ?? null ) ) ),
				'threads'          => array_slice( $threads, 0, $thread_limit ),
				'has_more_threads' => count( $threads ) > $thread_limit,
			);
		}
		if ( count( $page ) < 100 ) {
			return array(
				'channels'    => $results,
				'has_more'    => false,
				'next_cursor' => null,
			);
		}
	}
}

/**
 * @param array{type:string,key:string} $owner Channel owner.
 * @param array<string,mixed> $channel Channel row.
 * @param array{scopes:list<array{type:string,id:string}>,rosters:array<string,array<int|string,array<string,array<string,mixed>>|null>>,participant:bool} $batch Channel access data.
 * @param array<int|string,true> $channel_pause Channel pauses by scope ID.
 * @param bool $has_rosters Whether the membership table exists.
 * @return list<array<string,mixed>>|\WP_Error
 */
function agents_chat_send_target_threads( int $limit, string $search, WP_Agent_Execution_Principal $person, string $agent, WP_Agent_Workspace_Scope $workspace, WP_Agent_Table_Conversation_Store $store, array $owner, array $channel, array $batch, array $channel_pause, bool $has_rosters ): array|\WP_Error {
	if ( 0 === $limit ) {
		return array();
	}
	$threads = array();
	$members = new WP_Agent_Conversation_Member_Store();
	$pauses  = new WP_Agent_Conversation_Pause_Store();
	for ( $offset = 0; ; $offset += 100 ) {
		$page                        = $store->list_sessions_for_owner( $workspace, $owner, array(
			'include_main' => false,
			'summary_only' => true,
			'limit'        => 100,
			'offset'       => $offset,
		) );
		$matches                     = array_filter( $page, static fn( array $session ): bool => agents_chat_send_target_matches( agents_conversation_sessions_string_value( $session['title'] ), $search ) );
		$ids                         = array_map( agents_conversation_sessions_string_value( ... ), array_column( $matches, 'session_id' ) );
		$batch['rosters']['session'] = $has_rosters ? $members->local_members_batch( 'session', $ids ) : array_fill_keys( $ids, array() );
		$session_pauses              = $pauses->paused_ids( 'session', $ids );
		if ( false === $session_pauses ) {
			return agents_pause_store_unavailable();
		}
		foreach ( $matches as $session ) {
			$id     = agents_conversation_sessions_string_value( $session['session_id'] );
			$target = $batch;
			array_unshift( $target['scopes'], array(
				'type' => 'session',
				'id'   => $id,
			) );
			if ( is_wp_error( agents_chat_send_target( $person, $agent, $workspace, $owner, $channel, $id, $session, $target ) ) ) {
				continue;
			}
			$threads[] = array(
				'session_id'    => $id,
				'title'         => $session['title'],
				'last_activity' => $session['last_activity_at'] ?? $session['created_at'],
				'paused'        => agents_chat_send_target_paused( $target['scopes'], array(
					'channel' => $channel_pause,
					'session' => $session_pauses,
				) ),
			);
			if ( count( $threads ) > $limit ) {
				return $threads;
			}
		}
		if ( count( $page ) < 100 ) {
			return $threads;
		}
	}
}

function agents_chat_send_target_matches( string $value, string $search ): bool {
	return '' === $search || ( function_exists( 'mb_stripos' ) ? false !== mb_stripos( $value, $search, 0, 'UTF-8' ) : false !== stripos( $value, $search ) );
}

/**
 * @param list<array{type:string,id:string}> $scopes Target scopes.
 * @param array<string,array<int|string,true>> $paused Pauses by scope type and ID.
 */
function agents_chat_send_target_paused( array $scopes, array $paused ): bool {
	foreach ( $scopes as $scope ) {
		if ( isset( $paused[ $scope['type'] ][ $scope['id'] ] ) ) {
			return true;
		}
	}
	return false;
}

/**
 * @param list<array{member:string,policy?:array<string,mixed>}> $roster Effective channel roster.
 * @param array<mixed> $chat_input Chat authorization input.
 * @return list<array{slug:string,label:string}>
 */
function agents_chat_send_target_agents( array $roster, array $chat_input ): array {
	$agents = array();
	foreach ( $roster as $entry ) {
		$slug = substr( $entry['member'], 6 );
		if ( str_starts_with( $entry['member'], 'agent:' ) && agents_chat_sender_can_chat( $slug, $chat_input ) ) {
			$agents[] = array(
				'slug'  => $slug,
				'label' => wp_get_agents()[ $slug ]->get_label(),
			);
		}
	}
	return $agents;
}
