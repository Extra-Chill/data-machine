<?php
/**
 * Abilities for recording and discovering conversation channels.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;

defined( 'ABSPATH' ) || exit;

add_filter(
	'agents_api_conversation_owner_access',
	static function ( array $resolvers ): array {
		$resolvers[ WP_Agent_Channel_Owner_Access::OWNER_TYPE ] = new WP_Agent_Channel_Owner_Access();
		return $resolvers;
	}
);

add_filter( 'user_has_cap', array( WP_Agent_Channel_Owner_Access::class, 'grant_team_capability' ) );

add_action(
	'wp_abilities_api_init',
	static function (): void {
		$string   = array( 'type' => 'string' );
		$metadata = array(
			'type'                 => 'object',
			'additionalProperties' => true,
		);
		$id       = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$cursor   = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$external = $string + array( 'maxLength' => 191 );
		$site_url = array(
			'type'        => array( 'string', 'null' ),
			'maxLength'   => 255,
			'description' => 'URL of the site the channel is about, on this WordPress or elsewhere, or null. Gives nobody access to that site.',
		);
		$channel  = agents_channel_object_schema(
			array(
				'id'                => $id,
				'connector'         => $string,
				'external_id'       => $string,
				'parent_id'         => array( 'type' => array( 'integer', 'null' ) ),
				'kind'              => $string,
				'visibility'        => $string + array( 'enum' => array( 'members', 'site' ) ),
				'created_by'        => array(
					'type'        => 'integer',
					'description' => 'WordPress user who created a native channel, or 0.',
				),
				'name'              => $string,
				'site_url'          => $site_url,
				'metadata'          => $metadata,
				'last_activity_gmt' => array( 'type' => array( 'string', 'null' ) ),
			)
		);
		$output   = agents_channel_object_schema( array( 'channel' => $channel ), array( 'channel' ) );
		$move     = agents_channel_object_schema(
			array(
				'channel_id' => $id,
				'session_id' => $string,
				'workspace'  => agents_conversation_sessions_workspace_schema(),
			),
			array( 'channel_id', 'session_id' )
		);

		$abilities = array(
			'agents/record-channel'            => array(
				'label'         => 'Record Channel',
				'description'   => 'Record a client-defined channel and optional parent on the same connector using an agent token.',
				'input_schema'  => agents_channel_object_schema(
					array(
						'connector'   => $string + array( 'maxLength' => 64 ),
						'external_id' => $external,
						'name'        => $string + array(
							'maxLength'   => 255,
							'description' => 'Display name. An empty name keeps the existing name when re-recording a channel; a non-empty name replaces it.',
						),
						'kind'        => $string + array(
							'enum'    => array( 'channel', 'direct' ),
							'default' => 'channel',
						),
						'parent'      => agents_channel_object_schema( array( 'external_id' => $external + array( 'minLength' => 1 ) ), array( 'external_id' ) ) + array(
							'description' => 'Parent channel on the same connector. Omitting it keeps the existing parent when re-recording a channel; supplying it replaces the parent.',
						),
						'metadata'    => $metadata + array(
							'description' => 'Channel metadata. Omitted or empty metadata keeps the existing metadata when re-recording a channel; non-empty metadata replaces it.',
						),
					),
					array( 'connector', 'external_id' )
				),
				'output_schema' => $output,
				'callback'      => 'agents_record_channel',
				'write'         => true,
			),
			'agents/create-channel'            => array(
				'label'         => 'Create Channel',
				'description'   => 'Create a native channel as the current user. The creator becomes a member who can manage it. The given agent answers every message; without one, only mentioned agents answer.',
				'input_schema'  => agents_channel_object_schema(
					array(
						'name'       => $string + array(
							'minLength' => 1,
							'maxLength' => 255,
						),
						'agent'      => $string + array( 'description' => 'Registered agent that answers every message. Leave out for a channel without an agent.' ),
						'parent_id'  => $id + array( 'description' => 'Native parent channel the caller can read.' ),
						'kind'       => $string + array(
							'enum'    => array( 'channel', 'direct' ),
							'default' => 'channel',
						),
						'visibility' => $string + array(
							'enum'        => array( 'members', 'site' ),
							'default'     => 'members',
							'description' => 'members: only members can read and post. site: anyone who can read the site.',
						),
						'site_url'   => $site_url,
						'members'    => array(
							'type'        => 'array',
							'items'       => $string + array( 'pattern' => '^user:[1-9][0-9]*$' ),
							'maxItems'    => 100,
							'description' => 'Other people to add, as user:<id>.',
						),
					),
					array( 'name' )
				),
				'output_schema' => $output,
				'callback'      => 'agents_create_channel',
				'write'         => true,
				'permission'    => 'agents_create_channel_permission',
			),
			'agents/update-channel'            => array(
				'label'         => 'Update Channel',
				'description'   => 'Change the fields given and keep the rest. Only native channels can change name and visibility.',
				'input_schema'  => agents_channel_object_schema(
					array(
						'id'         => $id,
						'name'       => $string + array(
							'minLength' => 1,
							'maxLength' => 255,
						),
						'visibility' => $string + array( 'enum' => array( 'members', 'site' ) ),
						'site_url'   => $site_url,
					),
					array( 'id' )
				),
				'output_schema' => $output,
				'callback'      => 'agents_update_channel',
				'write'         => true,
				'permission'    => 'agents_update_channel_permission',
			),
			'agents/list-channels'             => array(
				'label'         => 'List Channels',
				'description'   => 'List readable channels in descending session activity order.',
				'input_schema'  => agents_channel_object_schema(
					array(
						'cursor' => $cursor,
						'limit'  => $id + array( 'maximum' => 100 ),
					)
				),
				'output_schema' => agents_channel_object_schema(
					array(
						'channels'    => array(
							'type'  => 'array',
							'items' => $channel,
						),
						'next_cursor' => array( 'type' => array( 'integer', 'null' ) ),
					),
					array( 'channels', 'next_cursor' )
				),
				'callback'      => 'agents_list_channels',
				'write'         => false,
			),
			'agents/get-channel'               => array(
				'label'         => 'Get Channel',
				'description'   => 'Read one conversation channel by its local ID.',
				'input_schema'  => agents_channel_object_schema( array( 'id' => $id ), array( 'id' ) ),
				'output_schema' => $output,
				'callback'      => 'agents_get_channel',
				'write'         => false,
			),
			'agents/move-conversation-session' => array(
				'label'         => 'Move Conversation Session',
				'description'   => 'Move a session for the authenticated agent to a recorded channel and record its existing authors as participants.',
				'input_schema'  => $move,
				'output_schema' => agents_conversation_session_output_schema(),
				'callback'      => 'agents_move_conversation_session',
				'write'         => true,
			),
		);
		foreach ( $abilities as $name => $args ) {
			if ( ! wp_has_ability( $name ) ) {
				wp_register_ability(
					$name,
					array(
						'label'               => $args['label'],
						'description'         => $args['description'],
						'category'            => 'agents-api',
						'input_schema'        => $args['input_schema'],
						'output_schema'       => $args['output_schema'],
						'execute_callback'    => __NAMESPACE__ . '\\' . $args['callback'],
						'permission_callback' => __NAMESPACE__ . '\\' . ( $args['permission'] ?? ( $args['write'] ? 'agents_channel_write_permission' : 'agents_channel_read_permission' ) ),
						'meta'                => array(
							'show_in_rest' => true,
							'annotations'  => array( 'idempotent' => ! $args['write'] ),
						),
					)
				);
			}
		}
	}
);

/**
 * @param array<string,mixed> $properties JSON Schema properties.
 * @param list<string>        $required   Required fields.
 * @return array<string,mixed>
 */
function agents_channel_object_schema( array $properties, array $required = array() ): array {
	return array(
		'type'       => 'object',
		'properties' => $properties,
		'required'   => $required,
	);
}

/** @param array<string,mixed> $input Ability input. */
function agents_channel_read_permission( array $input ): bool {
	$principal = agents_conversation_sessions_principal( $input );
	return null !== $principal && ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source
		? null !== WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal )
		: $principal->acting_user_id > 0 );
}

/** @param array<string,mixed> $input Ability input. */
function agents_channel_write_permission( array $input ): bool {
	$principal = agents_conversation_sessions_principal( $input );
	return null !== $principal && null !== WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal );
}

/**
 * People who can create native channels: by default, users who can edit posts.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_create_channel_permission( array $input ): bool {
	$principal = agents_conversation_sessions_principal( $input );
	$allowed   = null !== $principal && WP_Agent_Channel_Owner_Access::is_site_user( $principal ) && user_can( $principal->acting_user_id, 'edit_posts' );

	/**
	 * Filter whether the current person can create native channels.
	 *
	 * @param bool                $allowed Default: a logged-in user with edit_posts.
	 * @param array<string,mixed> $input   Ability input.
	 */
	return (bool) apply_filters( 'agents_api_can_create_channel', $allowed, $input );
}

/**
 * Create a native channel with the caller and the answering agent, if any, as members.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_create_channel( array $input ) {
	$principal = agents_conversation_sessions_principal( $input );
	if ( null === $principal || $principal->acting_user_id <= 0 || ! agents_create_channel_permission( $input ) ) {
		return agents_conversation_session_owner_forbidden( WP_Agent_Channel_Owner_Access::OWNER_TYPE );
	}
	$store = WP_Agent_Channel_Owner_Access::store();
	if ( null === $store || ! WP_Agent_Conversation_Member_Store::enabled() ) {
		return agents_channel_store_unavailable();
	}
	$agent = agents_conversation_sessions_string_value( $input['agent'] ?? '' );
	if ( '' !== $agent && ! isset( wp_get_agents()[ $agent ] ) ) {
		return new \WP_Error( 'agents_channel_unknown_agent', 'The channel agent must be a registered agent.', array( 'status' => 400 ) );
	}
	if ( '' !== $agent && ! \AgentsAPI\AI\Connectors\agents_chat_permission( array( 'agent' => $agent ) ) ) {
		return new \WP_Error( 'agents_channel_agent_forbidden', 'You can only add an agent you can chat with.', array( 'status' => 403 ) );
	}
	$members = array( 'user:' . $principal->acting_user_id );
	foreach ( is_array( $input['members'] ?? null ) ? $input['members'] : array() as $member ) {
		$member = agents_conversation_sessions_string_value( $member );
		if ( 1 !== preg_match( '/^user:[1-9][0-9]*$/', $member ) ) {
			return new \WP_Error( 'agents_channel_invalid_member', 'Members must be user:<id>.', array( 'status' => 400 ) );
		}
		$members[] = $member;
	}
	$parent_id = isset( $input['parent_id'] ) ? agents_conversation_sessions_int_value( $input['parent_id'] ) : null;
	if ( null !== $parent_id ) {
		$parent = $store->get_channel( $parent_id );
		$owner  = array(
			'type' => WP_Agent_Channel_Owner_Access::OWNER_TYPE,
			'key'  => (string) $parent_id,
		);
		if ( null === $parent || '' !== $parent['connector'] || ! ( new WP_Agent_Channel_Owner_Access() )->can_read( $principal, $owner ) ) {
			return new \WP_Error( 'agents_channel_invalid_parent', 'The parent must be a native channel you can read.', array( 'status' => 400 ) );
		}
	}
	$site_url = agents_channel_site_url( $input['site_url'] ?? null );
	if ( is_wp_error( $site_url ) ) {
		return $site_url;
	}
	$visibility = agents_conversation_sessions_string_value( $input['visibility'] ?? WP_Agent_Channel_Store::VISIBILITY_MEMBERS );
	$kind       = agents_conversation_sessions_string_value( $input['kind'] ?? 'channel' );
	$channel    = $store->create_native_channel( agents_conversation_sessions_string_value( $input['name'] ?? '' ), $kind, $parent_id, $visibility, $principal->acting_user_id );
	$roster     = new WP_Agent_Conversation_Member_Store();
	if ( null === $channel || ! $roster->maybe_install_schema() ) {
		return new \WP_Error( 'agents_channel_record_failed', 'The channel could not be created.' );
	}
	$id = (string) agents_conversation_sessions_int_value( $channel['id'] );
	if ( '' !== $site_url ) {
		if ( ! $store->set_site_url( (int) $id, $site_url ) ) {
			return new \WP_Error( 'agents_channel_record_failed', 'The channel was created without its site.' );
		}
		$channel['site_url'] = $site_url;
	}
	foreach ( array_unique( $members ) as $member ) {
		$roster->update( 'channel', $id, $member, array() );
	}
	if ( '' !== $agent ) {
		$roster->update( 'channel', $id, 'agent:' . $agent, array( 'respond' => 'always' ) );
	}
	return array( 'channel' => $channel );
}

/**
 * People who can manage a channel's members can update it. Agent tokens can't.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_update_channel_permission( array $input ): bool {
	$principal = agents_conversation_sessions_principal( $input );
	return null !== $principal && WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN !== $principal->auth_source && ! is_wp_error(
		agents_member_scope(
			array(
				'scope' => array(
					'type' => WP_Agent_Channel_Owner_Access::OWNER_TYPE,
					'id'   => $input['id'] ?? '',
				),
			) + $input,
			true
		)
	);
}

/**
 * Change a channel's name, visibility or site.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_update_channel( array $input ): array|\WP_Error {
	$store = WP_Agent_Channel_Owner_Access::store();
	if ( null === $store ) {
		return agents_channel_store_unavailable();
	}
	if ( ! agents_update_channel_permission( $input ) ) {
		return agents_conversation_session_owner_forbidden( WP_Agent_Channel_Owner_Access::OWNER_TYPE );
	}
	$id      = agents_conversation_sessions_int_value( $input['id'] );
	$channel = $store->get_channel( $id );
	$name    = isset( $input['name'] ) ? trim( agents_conversation_sessions_string_value( $input['name'] ) ) : null;
	if ( '' === $name ) {
		return new \WP_Error( 'agents_channel_invalid_name', 'A channel needs a name.', array( 'status' => 400 ) );
	}
	if ( ( null !== $name || isset( $input['visibility'] ) ) && '' !== ( $channel['connector'] ?? null ) ) {
		return new \WP_Error( 'agents_channel_bridged', 'A bridged channel takes its name and access from its platform.', array( 'status' => 400 ) );
	}
	$site_url = agents_channel_site_url( $input['site_url'] ?? null );
	if ( is_wp_error( $site_url ) ) {
		return $site_url;
	}
	$saved   = ( null === $name || $store->set_name( $id, $name ) )
		&& ( ! isset( $input['visibility'] ) || $store->set_visibility( $id, agents_conversation_sessions_string_value( $input['visibility'] ) ) )
		&& ( ! array_key_exists( 'site_url', $input ) || $store->set_site_url( $id, $site_url ) );
	$channel = $saved ? $store->get_channel( $id ) : null;
	return null === $channel ? new \WP_Error( 'agents_channel_record_failed', 'The channel could not be updated.' ) : array( 'channel' => $channel );
}

/**
 * Validate the address of the site a channel is about.
 *
 * @param mixed $value Submitted URL, or null for none.
 * @return string|\WP_Error URL without a trailing slash, or empty for none.
 */
function agents_channel_site_url( mixed $value ): string|\WP_Error {
	$url = rtrim( trim( agents_conversation_sessions_string_value( $value ) ), '/' );
	return '' === $url || ( strlen( $url ) <= 255 && 1 === preg_match( '~^https?://[^\s/?#@"<>]+(/[^\s?#"<>]*)?$~iu', $url ) )
		? $url
		: new \WP_Error( 'agents_channel_invalid_site', 'The site must be an http or https URL without a login, query or fragment.', array( 'status' => 400 ) );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_record_channel( array $input ) {
	if ( ! agents_channel_write_permission( $input ) ) {
		return agents_conversation_session_owner_forbidden( WP_Agent_Channel_Owner_Access::OWNER_TYPE );
	}
	$store = WP_Agent_Channel_Owner_Access::store();
	if ( null === $store ) {
		return agents_channel_store_unavailable();
	}
	$connector = agents_conversation_sessions_string_value( $input['connector'] ?? '' );
	$external  = agents_conversation_sessions_string_value( $input['external_id'] ?? '' );
	$parent    = agents_conversation_sessions_array_value( $input['parent'] ?? null );
	$parent_id = null;
	if ( isset( $parent['external_id'] ) ) {
		$parent_external = agents_conversation_sessions_string_value( $parent['external_id'] );
		if ( '' === $parent_external || $external === $parent_external ) {
			return new \WP_Error( 'agents_channel_invalid_parent', 'The parent must identify a different channel on the same connector.', array( 'status' => 400 ) );
		}
		$parent_row = $store->upsert_channel( $connector, $parent_external, only_create: true );
		if ( null === $parent_row ) {
			return new \WP_Error( 'agents_channel_record_failed', 'The channel parent could not be recorded.' );
		}
		$parent_id = agents_conversation_sessions_int_value( $parent_row['id'] );
	}
	$channel = $store->upsert_channel(
		$connector,
		$external,
		agents_conversation_sessions_string_value( $input['name'] ?? '' ),
		agents_conversation_sessions_string_value( $input['kind'] ?? 'channel' ),
		$parent_id,
		agents_conversation_sessions_array_value( $input['metadata'] ?? null )
	);
	return null === $channel ? new \WP_Error( 'agents_channel_record_failed', 'The channel could not be recorded.' ) : array( 'channel' => $channel );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_list_channels( array $input ) {
	$principal = agents_conversation_sessions_principal( $input );
	if ( ! $principal instanceof WP_Agent_Execution_Principal ) {
		return agents_conversation_session_owner_forbidden( WP_Agent_Channel_Owner_Access::OWNER_TYPE );
	}
	$store = WP_Agent_Channel_Owner_Access::store();
	if ( null === $store ) {
		return agents_channel_store_unavailable();
	}
	$slug = WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal );
	if ( null === $slug && WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
		return agents_conversation_session_owner_forbidden( WP_Agent_Channel_Owner_Access::OWNER_TYPE );
	}
	$ids    = null === $slug ? WP_Agent_Channel_Owner_Access::readable_channel_ids( $principal ) : null;
	$cursor = max( 0, agents_conversation_sessions_int_value( $input['cursor'] ?? 0 ) );
	$limit  = max( 1, min( 100, agents_conversation_sessions_int_value( $input['limit'] ?? 50 ) ) );
	$rows   = $store->list_channels( $ids, $cursor, $limit + 1, $slug );
	return array(
		'channels'    => array_slice( $rows, 0, $limit ),
		'next_cursor' => count( $rows ) > $limit ? $cursor + $limit : null,
	);
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_get_channel( array $input ) {
	$principal = agents_conversation_sessions_principal( $input );
	$owner     = array(
		'type' => WP_Agent_Channel_Owner_Access::OWNER_TYPE,
		'key'  => agents_conversation_sessions_string_value( $input['id'] ?? '' ),
	);
	if ( null === $principal || ! ( new WP_Agent_Channel_Owner_Access() )->can_read( $principal, $owner ) ) {
		return agents_conversation_session_owner_forbidden( $owner['type'] );
	}
	$channel = WP_Agent_Channel_Owner_Access::store()?->get_channel( (int) $owner['key'] );
	return null === $channel ? new \WP_Error( 'agents_channel_not_found', 'Channel not found.', array( 'status' => 404 ) ) : array( 'channel' => $channel );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_move_conversation_session( array $input ) {
	$principal = agents_conversation_sessions_principal( $input );
	$slug      = null !== $principal ? WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal ) : null;
	if ( null === $slug ) {
		return agents_conversation_session_owner_forbidden( WP_Agent_Channel_Owner_Access::OWNER_TYPE );
	}
	$workspace = agents_conversation_sessions_workspace( $input );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}
	$store    = WP_Agent_Conversation_Sessions::get_store( array( 'principal' => $principal ) + $input );
	$channels = WP_Agent_Channel_Owner_Access::store();
	if ( ! $store instanceof WP_Agent_Table_Conversation_Store || null === $channels ) {
		return agents_channel_store_unavailable();
	}
	$channel_id = agents_conversation_sessions_int_value( $input['channel_id'] ?? 0 );
	if ( $channel_id <= 0 || null === $channels->get_channel( $channel_id ) ) {
		return new \WP_Error( 'agents_channel_not_found', 'Destination channel not found.', array( 'status' => 404 ) );
	}
	$session_id = agents_conversation_sessions_string_value( $input['session_id'] ?? '' );
	if ( '' === trim( $session_id ) ) {
		return new \WP_Error( 'agents_conversation_session_invalid_id', 'Conversation session ID must be a non-empty string.', array( 'status' => 400 ) );
	}
	$session = $store->get_session( $session_id, false );
	if ( null === $session || ! agents_conversation_sessions_session_matches_workspace( $session, $workspace ) ) {
		return new \WP_Error( 'agents_conversation_session_not_found', 'Conversation session not found.', array( 'status' => 404 ) );
	}
	$previous_owner = agents_conversation_sessions_row_owner( $session );
	if ( ( $session['agent_slug'] ?? null ) !== $slug || null === $previous_owner ) {
		return agents_conversation_session_owner_forbidden( WP_Agent_Channel_Owner_Access::OWNER_TYPE );
	}

	$owner = array(
		'type' => WP_Agent_Channel_Owner_Access::OWNER_TYPE,
		'key'  => (string) $channel_id,
	);
	if ( ! $store->set_session_owner( $session_id, $owner, $previous_owner, static fn( array $messages ): bool => $channels->record_message_authors( $channel_id, $messages ) ) ) {
		return new \WP_Error( 'agents_conversation_session_move_failed', 'The session and its participants could not be moved.' );
	}
	$moved = $store->get_session( $session_id, false ) ?? array_merge(
		$session,
		array(
			'owner_type' => $owner['type'],
			'owner_key'  => $owner['key'],
			'user_id'    => 0,
		)
	);
	return array( 'session' => agents_conversation_session_summary( $moved ) );
}

function agents_channel_store_unavailable(): \WP_Error {
	return new \WP_Error( 'agents_channel_store_unavailable', 'Conversation channels require the built-in table backend.', array( 'status' => 501 ) );
}
