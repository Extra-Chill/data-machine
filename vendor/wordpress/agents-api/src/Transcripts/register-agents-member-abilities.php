<?php
/**
 * Abilities for viewing and managing explicit conversation members.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use function AgentsAPI\AI\Connectors\agents_chat_permission;
use function AgentsAPI\AI\Connectors\agents_chat_sender_can_chat;

defined( 'ABSPATH' ) || exit;

// Runs even while the table backend is off, so turning it back on can't restore what a person had.
$agents_api_delete_user_channels = static function ( int $user_id ): void {
	( new WP_Agent_Conversation_Member_Store() )->delete_user( $user_id );
	( new WP_Agent_Channel_Store() )->delete_user( $user_id );
	( new WP_Agent_Table_Conversation_Store() )->delete_user_mentions( $user_id );
};
add_action( 'deleted_user', $agents_api_delete_user_channels );
// WordPress switches to the site before this action.
add_action( 'remove_user_from_blog', $agents_api_delete_user_channels );

// A plugin that stores agents fires `wp_agent_deleted` with the slug once one is gone for good. Being
// unregistered isn't enough, as an agent can be missing for a single request.
add_action(
	'wp_agent_deleted',
	static function ( string $slug ): void {
		( new WP_Agent_Conversation_Member_Store() )->delete_agent( $slug );
	}
);

add_action(
	'wp_abilities_api_init',
	static function (): void {
		$scope     = array(
			'oneOf' => array(
				agents_member_scope_schema(),
				agents_channel_object_schema( array(
					'type' => array(
						'type' => 'string',
						'enum' => array( 'site' ),
					),
				), array( 'type' ) ),
			),
		);
		$member    = array(
			'type'    => 'string',
			'pattern' => WP_Agent_Response_Policy::MEMBER_PATTERN,
		);
		$policy    = WP_Agent_Response_Policy::schema();
		$base      = array(
			'scope'     => $scope,
			'workspace' => agents_conversation_sessions_workspace_schema(),
		);
		$list      = array(
			'type'  => 'array',
			'items' => agents_channel_object_schema( array(
				'member'        => $member,
				'name'          => array( 'type' => 'string' ),
				'avatar_url'    => array( 'type' => 'string' ),
				'can_chat'      => array(
					'type'        => 'boolean',
					'description' => 'Whether the caller can chat with this agent. Only present for agents in channel and session rosters.',
				),
				'policy'        => $policy,
				'policy_source' => array(
					'type'                 => 'object',
					'description'          => 'Source of each effective policy field for agents in conversation rosters.',
					'additionalProperties' => array(
						'type' => 'string',
						'enum' => array( 'session', 'thread', 'channel', 'site', 'site_policy', 'starter', 'builtin' ),
					),
				),
				'overrides'     => $policy,
				'inherited'     => array( 'type' => 'boolean' ),
			), array( 'member' ) ),
		);
		$abilities = array(
			'agents/list-members'  => array(
				'label'            => 'List Members',
				'description'      => 'List conversation members and their response policies, or page through the site team and agents the caller can chat with.',
				'input_schema'     => agents_channel_object_schema(
					array(
						'limit'  => array(
							'type'        => 'integer',
							'description' => 'Site roster page size, from 1 to 100 (default 50).',
						),
						'offset' => array(
							'type'        => 'integer',
							'description' => 'Site roster entries to skip (default 0).',
						),
					) + $base,
					array( 'scope' )
				),
				'output_schema'    => agents_channel_object_schema(
					array(
						'members'    => $list,
						'pause'      => agents_pause_schema(),
						'can_update' => array( 'type' => 'boolean' ),
						'has_more'   => array(
							'type'        => 'boolean',
							'description' => 'Whether another site roster page is available.',
						),
					),
					array( 'members', 'pause', 'can_update' )
				),
				'execute_callback' => __NAMESPACE__ . '\\agents_list_members',
			),
			'agents/update-member' => array(
				'label'            => 'Update Conversation Member',
				'description'      => 'Add a member, replace its local policy overrides, or remove explicit membership. Site scope sets or clears an agent response default without changing membership.',
				'input_schema'     => agents_channel_object_schema(
					$base + array(
						'member'    => $member,
						'operation' => array(
							'type' => 'string',
							'enum' => array( 'set', 'remove' ),
						),
						'policy'    => $policy,
					),
					array( 'scope', 'member', 'operation' )
				),
				'output_schema'    => agents_channel_object_schema( array( 'success' => array( 'type' => 'boolean' ) ), array( 'success' ) ),
				'execute_callback' => __NAMESPACE__ . '\\agents_update_member',
			),
		);
		foreach ( $abilities as $name => $args ) {
			if ( ! wp_has_ability( $name ) ) {
				wp_register_ability(
					$name,
					$args + array(
						'category'            => 'agents-api',
						'permission_callback' => __NAMESPACE__ . ( 'agents/list-members' === $name ? '\\agents_member_read_permission' : '\\agents_member_write_permission' ),
						'meta'                => array(
							'show_in_rest' => true,
							'annotations'  => array(
								'readonly'   => 'agents/list-members' === $name,
								'idempotent' => true,
							),
						),
					)
				);
			}
		}
	}
);

/**
 * Schema naming a session or channel.
 *
 * @return array<string,mixed>
 */
function agents_member_scope_schema(): array {
	return agents_channel_object_schema(
		array(
			'type' => array(
				'type' => 'string',
				'enum' => array( 'session', 'channel' ),
			),
			'id'   => array(
				'type'      => array( 'string', 'integer' ),
				'minLength' => 1,
				'maxLength' => 191,
			),
		),
		array( 'type', 'id' )
	);
}

/** @param array<string,mixed> $input Ability input. */
function agents_member_read_permission( array $input ): bool {
	return ! is_wp_error( agents_member_scope( $input, false, true ) );
}

/** @param array<string,mixed> $input Ability input. */
function agents_member_write_permission( array $input ): bool {
	return ! is_wp_error( agents_member_scope( $input, true, allow_site: true, allow_leave: true ) );
}

/**
 * Resolve the real scope and owner before allowing either operation.
 *
 * @param array<string,mixed> $input Ability input.
 * @param bool                $write Require ownership or site management capability.
 * @param bool                $allow_site Allow site roster reads or agent default writes.
 * @param bool                $allow_leave Allow update-member to remove the caller's own row.
 * @return array{scope:array{type:string,id:string},session:?array<string,mixed>,owner:array{type:string,key:string},direct?:list<string>,leaving?:bool}|\WP_Error
 */
function agents_member_scope( array $input, bool $write, bool $allow_site = false, bool $allow_leave = false ): array|\WP_Error {
	$scope_input = agents_conversation_sessions_array_value( $input['scope'] ?? null );
	$type        = agents_conversation_sessions_string_value( $scope_input['type'] ?? '' );
	$id          = agents_conversation_sessions_string_value( $scope_input['id'] ?? '' );
	if ( 'site' === $type && $allow_site && ! array_key_exists( 'id', $scope_input ) ) {
		$principal = agents_conversation_sessions_principal( $input );
		// Capability and chat permission checks use the current WordPress user.
		$current = null !== $principal && get_current_user_id() === $principal->acting_user_id;
		if ( $write ) {
			if ( ! $current || ! WP_Agent_Channel_Owner_Access::is_site_user( $principal ) || ! \WP_Agent_Capability_Scope::run( $principal->capability_ceiling, __NAMESPACE__ . '\\agents_conversation_sessions_can_manage_any' ) ) {
				return new \WP_Error( 'agents_site_policy_forbidden', 'Only site managers can change agent response defaults.', array( 'status' => 403 ) );
			}
		} elseif ( ! $current || ! WP_Agent_Channel_Owner_Access::is_team_member( $principal ) ) {
			return new \WP_Error( 'agents_site_roster_forbidden', 'Only site team members can read the site roster.', array( 'status' => 403 ) );
		}
		return array(
			'scope'   => array(
				'type' => 'site',
				'id'   => '',
			),
			'session' => null,
			'owner'   => array(
				'type' => 'site',
				'key'  => '',
			),
		);
	}
	if ( ! WP_Agent_Conversation_Member_Store::valid_scope( $type, $id ) ) {
		return new \WP_Error( 'agents_member_invalid_scope', 'A valid conversation scope is required.', array( 'status' => 400 ) );
	}
	$principal = agents_conversation_sessions_principal( $input );
	if ( null === $principal ) {
		return agents_conversation_session_owner_forbidden( $type );
	}

	$session = null;
	if ( 'session' === $type ) {
		$workspace = agents_conversation_sessions_workspace( $input );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		$store   = WP_Agent_Conversation_Sessions::get_store( array( 'principal' => $principal ) + $input );
		$session = $store?->get_session( $id, false );
		if ( null === $session || ( $session['session_id'] ?? null ) !== $id || ! agents_conversation_sessions_session_matches_workspace( $session, $workspace ) ) {
			return new \WP_Error( 'agents_conversation_session_not_found', 'Conversation session not found.', array( 'status' => 404 ) );
		}
		$owner = agents_conversation_sessions_row_owner( $session );
		if ( null === $owner && agents_conversation_sessions_int_value( $session['user_id'] ?? 0 ) > 0 ) {
			$owner = array(
				'type' => 'user',
				'key'  => agents_conversation_sessions_string_value( $session['user_id'] ),
			);
		}
		if ( null === $owner ) {
			return agents_conversation_session_owner_forbidden( $type );
		}
		if ( ! $write && WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] && WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source && ( $session['agent_slug'] ?? null ) !== WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal ) ) {
			$loaded = $store->get_session( $id );
			if ( null !== $loaded && ( $loaded['session_id'] ?? null ) === $id && agents_conversation_sessions_row_owner( $loaded ) === $owner && agents_conversation_sessions_session_matches_workspace( $loaded, $workspace ) ) {
				$session['messages'] = $loaded['messages'] ?? array();
			}
		}
	} else {
		$owner = array(
			'type' => WP_Agent_Channel_Owner_Access::OWNER_TYPE,
			'key'  => $id,
		);
	}

	$channel = WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] ? WP_Agent_Channel_Owner_Access::store()?->get_channel( (int) $owner['key'] ) : null;
	if ( 'channel' === $type && null === $channel ) {
		return new \WP_Error( 'agents_channel_not_found', 'Channel not found.', array( 'status' => 404 ) );
	}
	$pair    = WP_Agent_Channel_Store::direct_pair( $channel );
	$member  = $input['member'] ?? null;
	$leaving = $write && $allow_leave && 'remove' === ( $input['operation'] ?? null ) && 'user:' . $principal->acting_user_id === $member
		&& get_current_user_id() === $principal->acting_user_id && WP_Agent_Channel_Owner_Access::is_site_user( $principal );
	if ( $leaving && array() !== $pair ) {
		return agents_direct_channel_fixed_members();
	}
	$leaving = $leaving && ( ( '' === ( $channel['connector'] ?? null ) && 'channel' === $channel['kind'] ) || 'user' === $owner['type'] );
	if ( $leaving ) {
		$members = new WP_Agent_Conversation_Member_Store();
		$allowed = agents_conversation_session_owner_allowed( $principal, $owner, 'read', $session )
			&& WP_Agent_Conversation_Member_Store::enabled() && $members->maybe_install_schema()
			&& isset( $members->local_members( $type, $id )[ 'user:' . $principal->acting_user_id ] );
		if ( $allowed && array_key_exists( 'policy', $input ) && array() !== $input['policy'] ) {
			return agents_member_invalid_policy();
		}
	} elseif ( $write && array() !== $pair ) {
		$allowed = WP_Agent_Channel_Owner_Access::is_site_user( $principal ) && agents_conversation_session_owner_allowed( $principal, $owner, 'read', $session );
	} elseif ( $write ) {
		$principal_owner = $principal->conversation_owner();
		$can_manage      = WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN !== $principal->auth_source
			&& $principal->acting_user_id > 0 && get_current_user_id() === $principal->acting_user_id
			&& agents_conversation_sessions_can_manage_any();
		$allowed         = $principal_owner === $owner || $can_manage || WP_Agent_Channel_Owner_Access::is_creator( $principal, $owner );
	} else {
		$allowed = agents_conversation_session_owner_allowed( $principal, $owner, 'read', $session );
	}
	return $allowed
		? array(
			'scope'   => array(
				'type' => $type,
				'id'   => $id,
			),
			'session' => $session,
			'owner'   => $owner,
			'direct'  => $pair,
			'leaving' => $leaving,
		)
		: agents_conversation_session_owner_forbidden( $owner['type'] );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_list_members( array $input ): array|\WP_Error {
	$context = agents_member_scope( $input, false, true );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	if ( 'site' === $context['scope']['type'] ) {
		return agents_list_site_members( $input );
	}
	// Without the opt-in store, no conversation has local members; resolution still yields the 1:1 default.
	$store = new WP_Agent_Conversation_Member_Store();
	if ( WP_Agent_Conversation_Member_Store::enabled() && ! $store->maybe_install_schema() ) {
		return agents_member_store_unavailable();
	}

	$scopes  = agents_member_context_scopes( $context );
	$members = $store->resolve( $scopes, agents_conversation_sessions_string_value( $context['session']['agent_slug'] ?? '' ), direct: ! empty( $context['direct'] ) );
	if ( null === $members ) {
		return agents_member_store_unavailable();
	}
	$local = $store->local_members( $context['scope']['type'], $context['scope']['id'] );
	if ( null === $local ) {
		return agents_member_store_unavailable();
	}
	// Match routed chat's input: implicit callers use request auth, and only a trusted
	// principal object from this ability may supply an explicit chat principal.
	$chat_input = $input;
	unset( $chat_input['scope'], $chat_input['principal'] );
	if ( ( $input['principal'] ?? null ) instanceof WP_Agent_Execution_Principal ) {
		$chat_input['principal'] = $input['principal']->to_array();
	}
	if ( 'session' === $context['scope']['type'] ) {
		$chat_input['session_id'] = $context['scope']['id'];
	}
	foreach ( $members as $index => $entry ) {
		if ( str_starts_with( $entry['member'], 'agent:' ) ) {
			$members[ $index ]['can_chat'] = agents_chat_sender_can_chat( substr( $entry['member'], 6 ), $chat_input );
		}
		$name = agents_member_name( $entry['member'] );
		if ( '' !== $name ) {
			$members[ $index ]['name'] = $name;
		}
		$avatar_url = agents_member_avatar_url( $entry['member'] );
		if ( '' !== $avatar_url ) {
			$members[ $index ]['avatar_url'] = $avatar_url;
		}
		$members[ $index ]['inherited'] = ! isset( $local[ $entry['member'] ] );
		if ( ! empty( $local[ $entry['member'] ] ) ) {
			$members[ $index ]['overrides'] = $local[ $entry['member'] ];
		}
	}
	$pause = ( new WP_Agent_Conversation_Pause_Store() )->resolve( $scopes );
	return false === $pause ? agents_pause_store_unavailable() : array(
		'members'    => $members,
		'pause'      => $pause,
		'can_update' => WP_Agent_Conversation_Member_Store::enabled() && empty( $context['direct'] ) && ! is_wp_error( agents_member_scope( $input, true ) ),
	);
}

/**
 * Page through the site roster, using one extra eligible member to detect another page.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{members:list<array<string,mixed>>,pause:null,can_update:bool,has_more:bool}|\WP_Error
 */
function agents_list_site_members( array $input ): array|\WP_Error {
	$limit    = max( 1, min( 100, agents_conversation_sessions_int_value( $input['limit'] ?? 50 ) ) );
	$offset   = max( 0, agents_conversation_sessions_int_value( $input['offset'] ?? 0 ) );
	$members  = array();
	$has_more = false;
	foreach ( agents_site_member_keys() as $member ) {
		if ( $offset > 0 ) {
			--$offset;
			continue;
		}
		if ( count( $members ) === $limit ) {
			$has_more = true;
			break;
		}
		$entry     = array( 'member' => $member ) + array_filter( array(
			'name'       => agents_member_name( $member ),
			'avatar_url' => agents_member_avatar_url( $member ),
		), static fn( string $value ): bool => '' !== $value );
		$members[] = $entry;
	}
	// Only people who can change the defaults see them.
	$can_update = WP_Agent_Conversation_Member_Store::enabled() && ! is_wp_error( agents_member_scope( $input, true, true ) );
	if ( $can_update ) {
		$store    = new WP_Agent_Conversation_Member_Store();
		$agents   = array_values( array_filter( array_column( $members, 'member' ), static fn ( string $member ): bool => str_starts_with( $member, 'agent:' ) ) );
		$defaults = $store->maybe_install_schema() ? $store->agent_defaults( $agents ) : null;
		if ( null === $defaults ) {
			return agents_member_store_unavailable();
		}
		foreach ( $members as $index => $entry ) {
			if ( ! empty( $defaults[ $entry['member'] ] ) ) {
				$members[ $index ]['overrides'] = $defaults[ $entry['member'] ];
			}
		}
	}
	return array(
		'members'    => $members,
		'pause'      => null,
		'can_update' => $can_update,
		'has_more'   => $has_more,
	);
}

/** @return \Generator<int,string> People by display name, then chat-accessible agents by label. */
function agents_site_member_keys(): \Generator {
	foreach ( WP_Agent_Channel_Owner_Access::team_user_ids() as $id ) {
		yield 'user:' . $id;
	}
	$agents = wp_get_agents();
	ksort( $agents, SORT_STRING );
	uasort( $agents, static fn( \WP_Agent $a, \WP_Agent $b ): int => strcasecmp( $a->get_label(), $b->get_label() ) );
	foreach ( $agents as $slug => $agent ) {
		if ( agents_chat_permission( array( 'agent' => $slug ) ) ) {
			yield 'agent:' . $slug;
		}
	}
}

/** The name people see for a member, or an empty string when the site doesn't know it. */
function agents_member_name( string $member ): string {
	list( $type, $id ) = explode( ':', $member, 2 );
	if ( 'user' === $type ) {
		$user = get_userdata( (int) $id );
		return $user ? $user->display_name : '';
	}
	$agent = wp_get_agent( $id );
	return $agent ? $agent->get_label() : '';
}

/** A member's avatar, or an empty string when there is none or the site hides people's avatars. */
function agents_member_avatar_url( string $member ): string {
	list( $type, $id ) = explode( ':', $member, 2 );
	if ( 'user' === $type ) {
		return get_option( 'show_avatars' ) ? (string) get_avatar_url( (int) $id ) : '';
	}
	$agent = wp_get_agent( $id );
	return $agent ? $agent->get_icon_url() : '';
}

/**
 * Every scope that applies to an authorized session or channel, most specific first.
 *
 * @param array{scope:array{type:string,id:string},owner:array{type:string,key:string}} $context Resolved by agents_member_scope().
 * @return list<array{type:string,id:string}>
 */
function agents_member_context_scopes( array $context ): array {
	return WP_Agent_Conversation_Member_Store::scopes( $context['owner'], 'session' === $context['scope']['type'] ? $context['scope']['id'] : '' );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array{success:true}|\WP_Error
 */
function agents_update_member( array $input ): array|\WP_Error {
	if ( ! WP_Agent_Conversation_Member_Store::enabled() ) {
		return new \WP_Error( 'agents_member_store_disabled', 'Conversation members need the table conversation store (agents_api_enable_default_conversation_store).', array( 'status' => 501 ) );
	}
	$context = agents_member_scope( $input, true, allow_site: true, allow_leave: true );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	if ( ! empty( $context['direct'] ) ) {
		return agents_direct_channel_fixed_members();
	}
	$member    = agents_conversation_sessions_string_value( $input['member'] ?? '' );
	$operation = $input['operation'] ?? null;
	$policy    = array_key_exists( 'policy', $input ) ? $input['policy'] : array();
	if ( ! WP_Agent_Response_Policy::is_member( $member ) || ! in_array( $operation, array( 'set', 'remove' ), true ) || ( 'site' === $context['scope']['type'] && ! str_starts_with( $member, 'agent:' ) ) ) {
		return new \WP_Error( 'agents_member_invalid_update', 'A valid member and operation are required.', array( 'status' => 400 ) );
	}
	if ( ! is_array( $policy ) || ! WP_Agent_Response_Policy::is_valid( $policy ) || ( array() !== $policy && ( 'remove' === $operation || str_starts_with( $member, 'user:' ) ) ) ) {
		return agents_member_invalid_policy();
	}
	$store = new WP_Agent_Conversation_Member_Store();
	$type  = $context['scope']['type'];
	$id    = $context['scope']['id'];
	$saved = ! empty( $context['leaving'] ) && 'channel' === $type
		? ( new WP_Agent_Table_Conversation_Store() )->leave_native_channel( (int) $id, (int) substr( $member, 5 ) )
		: $store->maybe_install_schema() && $store->update( $type, $id, $member, 'remove' === $operation ? null : $policy );
	return $saved ? array( 'success' => true ) : agents_member_store_unavailable();
}

function agents_member_invalid_policy(): \WP_Error {
	return new \WP_Error( 'agents_member_invalid_policy', 'Only agent members can be set with a valid response policy.', array( 'status' => 400 ) );
}

function agents_direct_channel_fixed_members(): \WP_Error {
	return new \WP_Error( 'agents_direct_channel_fixed_members', 'The members of a direct channel and its conversations cannot change.', array( 'status' => 400 ) );
}

function agents_member_store_unavailable(): \WP_Error {
	return new \WP_Error( 'agents_member_store_unavailable', 'The conversation members store is unavailable.', array( 'status' => 503 ) );
}
