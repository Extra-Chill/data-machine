<?php
/**
 * Abilities for conversation channels and the site's organization.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use function AgentsAPI\AI\Connectors\agents_a2a_task_channel;

defined( 'ABSPATH' ) || exit;

const AGENTS_ORGANIZATION_OPTION = 'agents_api_organization';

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
		$instructions = array(
			'type'        => array( 'string', 'null' ),
			'maxLength'   => WP_Agent_Channel_Store::INSTRUCTIONS_MAX_LENGTH,
			'description' => 'Local instructions for agents in this channel and its threads. Null or an empty string clears them.',
		);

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
		$threads  = array(
			'type'        => array( 'string', 'null' ),
			'enum'        => array_merge( WP_Agent_Channel_Store::THREAD_MODES, array( null ) ),
			'description' => 'Where bots answer main-conversation messages: per-message in a new thread, none in place, existing-only in existing threads only. Null inherits.',
		);
		$member   = $string + array( 'pattern' => WP_Agent_Response_Policy::MEMBER_PATTERN );
		$channel  = agents_channel_object_schema(
			array(
				'id'                => $id,
				'connector'         => $string,
				'external_id'       => $string,
				'parent_id'         => array( 'type' => array( 'integer', 'null' ) ),
				'main_session_id'   => array( 'type' => array( 'string', 'null' ) ),
				'kind'              => $string,
				'visibility'        => $string + array( 'enum' => array( 'members', 'site' ) ),
				'created_by'        => array(
					'type'        => 'integer',
					'description' => 'WordPress user who created a native channel, or 0.',
				),
				'name'              => $string,
				'site_url'          => $site_url,
				'instructions'      => $instructions,
				'threads'           => $threads,
				'effective_threads' => array_replace( $threads, array( 'description' => 'Effective bot reply setting after inheritance, or null for connector channels.' ) ),
				'direct_member'     => array_replace(
					agents_channel_object_schema(
						array(
							'member'     => $member,
							'name'       => $string,
							'avatar_url' => $string,
						),
						array( 'member', 'name', 'avatar_url' )
					),
					array( 'type' => array( 'object', 'null' ) )
				),
				'viewer_access'     => array_replace(
					agents_channel_object_schema(
						array(
							'member'     => $member,
							'can_update' => array(
								'type'        => 'boolean',
								'description' => 'Whether the caller can change the members and settings.',
							),
							'can_delete' => array( 'type' => 'boolean' ),
							'can_leave'  => array(
								'type'        => 'boolean',
								'description' => 'Whether the caller can remove themselves as a member.',
							),
						),
						array( 'member', 'can_update', 'can_delete', 'can_leave' )
					),
					array(
						'type'        => array( 'object', 'null' ),
						'description' => 'What the signed-in caller can do with the channel. Null for agent tokens. Returned when listing, reading or opening a channel.',
					)
				),
				'metadata'          => $metadata,
				'last_activity_gmt' => array( 'type' => array( 'string', 'null' ) ),
				'main_activity_gmt' => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'When the main conversation last had a message (GMT), or null if it has none.',
				),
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

		$closed              = array( 'additionalProperties' => false );
		$organization_fields = array(
			'name'  => $string + array( 'minLength' => 1 ),
			'sites' => array(
				'type'     => 'array',
				'items'    => $string,
				'maxItems' => 100,
			),
		);
		$organization_output = agents_channel_object_schema(
			array(
				'organization' => array( 'type' => array( 'object', 'null' ) )
					+ agents_channel_object_schema( $organization_fields, array( 'name', 'sites' ) ) + $closed,
			),
			array( 'organization' )
		) + $closed;

		$abilities = array(
			'agents/get-organization'          => array(
				'label'         => 'Get Organization',
				'description'   => 'Read the organization this site is home to. Takes no fields and returns organization with its name and other site URLs, or null if not set. Listing a site gives nobody access to it.',
				'input_schema'  => array( 'type' => array( 'object', 'null' ) ) + agents_channel_object_schema( array() ) + $closed,
				'output_schema' => $organization_output,
				'callback'      => 'agents_get_organization',
				'permission'    => 'agents_get_organization_permission',
				'annotations'   => array( 'readonly' => true ),
				'write'         => false,
			),
			'agents/update-organization'       => array(
				'label'         => 'Update Organization',
				'description'   => 'Set the organization this site is home to. Send name and/or sites (up to 100 HTTP(S) URLs); omitted fields are kept and a name is required to create it. Send only organization: null to remove the setting. Returns organization with name and sites, or null. Listing a site gives nobody access to it.',
				'input_schema'  => agents_channel_object_schema( $organization_fields + array( 'organization' => array( 'type' => 'null' ) ) ) + $closed,
				'output_schema' => $organization_output,
				'callback'      => 'agents_update_organization',
				'permission'    => 'agents_update_organization_permission',
				'annotations'   => array( 'destructive' => true ),
				'write'         => true,
			),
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
				'description'   => 'Create a native channel as the current user. The creator becomes a member who can manage it. Accepts an optional default agent and bot reply setting; returns the channel.',
				'input_schema'  => agents_channel_object_schema(
					array(
						'name'         => $string + array(
							'minLength' => 1,
							'maxLength' => 255,
						),
						'agent'        => $string + array( 'description' => 'Registered agent with an always-respond policy.' ),
						'parent_id'    => $id + array( 'description' => 'Native parent channel the caller can read.' ),
						'kind'         => $string + array(
							'enum'    => array( 'channel', 'direct' ),
							'default' => 'channel',
						),
						'visibility'   => $string + array(
							'enum'        => array( 'members', 'site' ),
							'default'     => 'members',
							'description' => 'members: only members can read and post. site: anyone who can read the site.',
						),
						'site_url'     => $site_url,
						'instructions' => $instructions,
						'threads'      => $threads,
						'members'      => array(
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
			'agents/open-direct-channel'       => array(
				'label'         => 'Open Direct Channel',
				'description'   => 'Open or reuse a private channel between you and one site team member or agent you can chat with.',
				'input_schema'  => agents_channel_object_schema( array( 'member' => $member ), array( 'member' ) ),
				'output_schema' => $output,
				'callback'      => 'agents_open_direct_channel',
				'write'         => true,
				'permission'    => 'agents_open_direct_channel_permission',
				'annotations'   => array( 'idempotent' => true ),
			),
			'agents/update-channel'            => array(
				'label'         => 'Update Channel',
				'description'   => 'Change the fields given and keep the rest. Returns the updated channel. Only native channels can change name, visibility and the bot reply setting.',
				'input_schema'  => agents_channel_object_schema(
					array(
						'id'           => $id,
						'name'         => $string + array(
							'minLength' => 1,
							'maxLength' => 255,
						),
						'visibility'   => $string + array( 'enum' => array( 'members', 'site' ) ),
						'site_url'     => $site_url,
						'instructions' => $instructions,
						'threads'      => $threads,
					),
					array( 'id' )
				),
				'output_schema' => $output,
				'callback'      => 'agents_update_channel',
				'write'         => true,
				'permission'    => 'agents_update_channel_permission',
			),
			'agents/delete-channel'            => array(
				'label'         => 'Delete Channel',
				'description'   => 'Delete a native channel and its conversations by channel ID. Returns deleted: true on success.',
				'input_schema'  => agents_channel_object_schema( array( 'id' => $id ), array( 'id' ) ),
				'output_schema' => agents_channel_object_schema( array( 'deleted' => array( 'type' => 'boolean' ) ), array( 'deleted' ) ),
				'callback'      => 'agents_delete_channel',
				'write'         => true,
				'permission'    => 'agents_update_channel_permission',
				'annotations'   => array( 'destructive' => true ),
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
			'agents/list-mentions'             => array(
				'label'         => 'List Mentions',
				'description'   => 'List mentions of the signed-in person in conversations they can currently read.',
				'input_schema'  => agents_channel_object_schema(
					array(
						'after_gmt' => array( 'type' => 'string' ),
						'limit'     => $id + array(
							'default' => 20,
							'maximum' => 100,
						),
					)
				) + array( 'additionalProperties' => false ),
				'output_schema' => agents_mentions_output_schema(),
				'callback'      => 'agents_list_mentions',
				'permission'    => 'agents_list_mentions_permission',
				'annotations'   => array( 'readonly' => true ),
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
							'annotations'  => ( $args['annotations'] ?? array() ) + array( 'idempotent' => ! $args['write'] ),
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

/** @param array<string,mixed>|null $input Ability input. */
function agents_get_organization_permission( ?array $input = null ): bool {
	$principal = agents_conversation_sessions_principal( $input ?? array() );
	return null !== $principal && get_current_user_id() === $principal->acting_user_id && WP_Agent_Channel_Owner_Access::is_team_member( $principal );
}

/** @param array<string,mixed>|null $input Ability input. */
function agents_update_organization_permission( ?array $input = null ): bool {
	$principal = agents_conversation_sessions_principal( $input ?? array() );
	return null !== $principal
		&& get_current_user_id() === $principal->acting_user_id
		&& in_array( $principal->auth_source, array( WP_Agent_Execution_Principal::AUTH_SOURCE_USER, WP_Agent_Execution_Principal::AUTH_SOURCE_APPLICATION_PASSWORD ), true )
		&& current_user_can( 'manage_options' );
}

/** @return array{organization:array{name:string,sites:list<string>}|null} */
function agents_get_organization(): array {
	/** @var array{name:string,sites:list<string>}|null $organization */
	$organization = get_option( AGENTS_ORGANIZATION_OPTION, null );
	return array( 'organization' => $organization );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array{organization:array{name:string,sites:list<string>}|null}|\WP_Error
 */
function agents_update_organization( array $input ): array|\WP_Error {
	$saved = agents_get_organization()['organization'];
	if ( array_key_exists( 'organization', $input ) ) {
		if ( null !== $input['organization'] || array_key_exists( 'name', $input ) || array_key_exists( 'sites', $input ) ) {
			return new \WP_Error( 'agents_organization_invalid_removal', 'To remove the organization, send only organization: null.', array( 'status' => 400 ) );
		}
		if ( null !== $saved && ! delete_option( AGENTS_ORGANIZATION_OPTION ) ) {
			return new \WP_Error( 'agents_organization_delete_failed', 'The organization could not be removed.' );
		}
		return agents_get_organization();
	}

	$name = array_key_exists( 'name', $input ) ? $input['name'] : ( $saved['name'] ?? '' );
	if ( ! is_string( $name ) || '' === trim( $name ) ) {
		return new \WP_Error( 'agents_organization_invalid_name', 'An organization needs a non-empty name.', array( 'status' => 400 ) );
	}

	$sites = $saved['sites'] ?? array();
	if ( array_key_exists( 'sites', $input ) ) {
		if ( ! is_array( $input['sites'] ) || ! array_is_list( $input['sites'] ) || count( $input['sites'] ) > 100 ) {
			return new \WP_Error( 'agents_organization_invalid_sites', 'Sites must be a list of at most 100 URLs.', array( 'status' => 400 ) );
		}
		$home  = agents_channel_site_url( home_url() );
		$sites = array();
		foreach ( $input['sites'] as $value ) {
			$url = is_string( $value ) ? agents_channel_site_url( $value ) : '';
			if ( is_wp_error( $url ) || '' === $url ) {
				return new \WP_Error( 'agents_organization_invalid_site', 'Each site must be a valid HTTP(S) URL of at most 255 bytes, without a login, query or fragment.', array( 'status' => 400 ) );
			}
			if ( $url !== $home && ! in_array( $url, $sites, true ) ) {
				$sites[] = $url;
			}
		}
	}

	$organization = array(
		'name'  => trim( $name ),
		'sites' => $sites,
	);
	if ( $organization !== $saved && ! update_option( AGENTS_ORGANIZATION_OPTION, $organization, false ) ) {
		return new \WP_Error( 'agents_organization_save_failed', 'The organization could not be saved.' );
	}
	return agents_get_organization();
}

/** @param array<string,mixed> $input Ability input. */
function agents_channel_read_permission( array $input ): bool {
	$principal = agents_conversation_sessions_principal( $input );
	return null !== $principal && ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source
		? null !== WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal )
		: $principal->acting_user_id > 0 );
}

/** @param array<string,mixed>|null $input Ability input. */
function agents_list_mentions_permission( ?array $input = null ): bool {
	return null !== agents_mentions_principal( $input ?? array() );
}

/** @param array<string,mixed> $input Ability input. */
function agents_mentions_principal( array $input ): ?WP_Agent_Execution_Principal {
	$user_id   = get_current_user_id();
	$principal = agents_conversation_sessions_principal( array_intersect_key( $input, array( 'principal' => true ) ) );
	return null !== $principal && $user_id === $principal->acting_user_id && WP_Agent_Channel_Owner_Access::is_site_user( $principal ) ? $principal : null;
}

/** @return array<string,mixed> */
function agents_thread_detail_properties(): array {
	$author = array( 'type' => 'object' );
	return array(
		'last_message' => array(
			'type'       => array( 'object', 'null' ),
			'required'   => array( 'message_id', 'role', 'author', 'preview', 'created_gmt' ),
			'properties' => array(
				'message_id'  => array( 'type' => 'string' ),
				'role'        => array( 'type' => 'string' ),
				'author'      => $author,
				'preview'     => array(
					'type'      => 'string',
					'maxLength' => 200,
				),
				'created_gmt' => array( 'type' => 'string' ),
			),
		),
		'participants' => array(
			'type'     => 'array',
			'items'    => $author,
			'maxItems' => 5,
		),
	);
}

/** @return array<string,mixed> */
function agents_message_thread_schema(): array {
	return agents_channel_object_schema( array(
		'session_id'       => array( 'type' => 'string' ),
		'title'            => array( 'type' => 'string' ),
		'message_count'    => array( 'type' => 'integer' ),
		'last_activity_at' => array( 'type' => array( 'string', 'null' ) ),
	) + agents_thread_detail_properties(), array( 'session_id', 'title', 'message_count', 'last_activity_at' ) );
}

/** @param array<mixed> $metadata Stored message metadata. */
function agents_message_author( array $metadata ): object {
	return (object) array_intersect_key( $metadata, array_flip( array( 'author_id', 'author_display_name', 'author_is_bot', 'agent_slug' ) ) );
}

/** @return array<string,mixed> */
function agents_mentions_output_schema(): array {
	$fields            = array_fill_keys( array( 'session_id', 'session_title', 'message_id', 'preview', 'created_gmt' ), array( 'type' => 'string' ) );
	$fields['channel'] = array( 'type' => array( 'object', 'null' ) );
	$fields['author']  = array( 'type' => 'object' );
	return agents_channel_object_schema( array(
		'mentions' => array(
			'type'  => 'array',
			'items' => agents_channel_object_schema( $fields, array_keys( $fields ) ),
		),
	), array( 'mentions' ) );
}

/**
 * @param array<string,mixed>|null $input Ability input.
 * @return array{mentions:list<array<string,mixed>>}|\WP_Error
 */
function agents_list_mentions( ?array $input = null ): array|\WP_Error {
	$principal = agents_mentions_principal( $input ?? array() );
	if ( null === $principal ) {
		return new \WP_Error( 'agents_mentions_unauthenticated', 'Sign in as a WordPress user to list mentions.', array( 'status' => 401 ) );
	}

	$store = WP_Agent_Conversation_Sessions::get_store( array( 'principal' => $principal ) );
	if ( ! $store instanceof WP_Agent_Table_Conversation_Store ) {
		return array( 'mentions' => array() );
	}
	$workspace = agents_conversation_sessions_workspace( array() );
	if ( is_wp_error( $workspace ) ) {
		return $workspace;
	}
	$after = '1000-01-01 00:00:00';
	if ( isset( $input['after_gmt'] ) ) {
		$value = agents_conversation_sessions_string_value( $input['after_gmt'] );
		$date  = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) ) : false;
		if ( false === $date || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
			return new \WP_Error( 'agents_mentions_invalid_after', 'Use a GMT timestamp in Y-m-d H:i:s format.', array( 'status' => 400 ) );
		}
		$after = $value;
	}

	$limit    = max( 1, min( 100, agents_conversation_sessions_int_value( $input['limit'] ?? 20 ) ) );
	$mentions = array();
	foreach ( $store->mention_batches( $workspace, $principal->acting_user_id, $after ) as $rows ) {
		$channel_ids = array();
		$session_ids = array();
		foreach ( $rows as $row ) {
			$session_ids[] = agents_conversation_sessions_string_value( $row['session_id'] );
			if ( 'channel' === $row['owner_type'] ) {
				$channel_ids[] = agents_conversation_sessions_int_value( $row['owner_key'] );
			}
		}
		$channel_ids   = array_values( array_unique( $channel_ids ) );
		$session_ids   = array_values( array_unique( $session_ids ) );
		$channel_store = WP_Agent_Channel_Owner_Access::store();
		$channels      = $channel_store?->channel_rows_with_parents( $channel_ids ) ?? array();
		$participants  = array_fill_keys( $channel_store?->participant_channel_ids( WP_Agent_Channel_Owner_Access::identities( $principal ), $channel_ids ) ?? array(), true );
		$members       = new WP_Agent_Conversation_Member_Store();
		$rosters       = WP_Agent_Conversation_Member_Store::enabled() && $members->maybe_install_schema() ? array(
			'channel' => $members->local_members_batch( 'channel', array_map( 'strval', array_keys( $channels ) ) ),
			'session' => $members->local_members_batch( 'session', $session_ids ),
		) : null;

		// Use the built-in read rules with preloaded data. Host owner resolvers
		// still receive the same session summary as a direct session read.
		$resolver = agents_conversation_session_owner_resolver( 'channel' );
		$person   = 'user:' . $principal->acting_user_id;
		$readable = array();
		foreach ( $rows as $row ) {
			$id    = agents_conversation_sessions_string_value( $row['session_id'] );
			$owner = agents_conversation_sessions_row_owner( $row );
			if ( null === $owner ) {
				continue;
			}
			$is_member  = static function () use ( $owner, $id, $channels, $members, $rosters, $person ): bool {
				$roster_scope = null;
				return null !== $rosters && in_array( $person, array_column( $members->resolve( WP_Agent_Conversation_Member_Store::scopes( $owner, $id, $channels ), '', $roster_scope, $rosters ) ?? array(), 'member' ), true );
			};
			$channel_id = (int) $owner['key'];
			if ( 'channel' === $owner['type'] && $resolver instanceof WP_Agent_Channel_Owner_Access ) {
				$channel           = (string) $channel_id === $owner['key'] ? ( $channels[ $channel_id ] ?? null ) : null;
				$readable[ $id ] ??= null !== $channel && WP_Agent_Channel_Owner_Access::can_read_channel( $principal, $channel, $row, static fn (): bool => isset( $participants[ $channel_id ] ), $is_member, static fn (): bool => isset( $rosters['channel'][ $channel_id ][ $person ] ) );
			} elseif ( 'user' === $owner['type'] ) {
				$readable[ $id ] ??= $owner === $principal->conversation_owner() || $is_member();
			} else {
				$readable[ $id ] ??= agents_conversation_session_owner_allowed( $principal, $owner, 'read', $store->mention_session( $row ) );
			}
			if ( ! $readable[ $id ] ) {
				continue;
			}

			$stored_message = array(
				'type'     => $row['message_type'],
				'role'     => $row['message_role'],
				'content'  => json_decode( agents_conversation_sessions_string_value( $row['content'] ), true ),
				'metadata' => json_decode( agents_conversation_sessions_string_value( $row['message_metadata'] ), true ),
			);
			$message        = WP_Agent_Transcript_Visibility::project( array( $stored_message ), requester: 0 )[0];
			$metadata       = agents_conversation_sessions_array_value( $message['metadata'] ?? null );
			$mentions[]     = array(
				'session_id'    => $id,
				'session_title' => agents_conversation_sessions_string_value( $row['title'] ),
				'channel'       => agents_a2a_task_channel( $row, $channels ),
				'message_id'    => agents_conversation_sessions_string_value( $row['message_id'] ),
				'author'        => agents_message_author( $metadata ),
				'preview'       => WP_Agent_Conversation_Events::preview( $message['content'] ?? '' ),
				'created_gmt'   => agents_conversation_sessions_string_value( $row['mention_created_gmt'] ),
			);
			if ( count( $mentions ) >= $limit ) {
				break 2;
			}
		}
	}
	return array( 'mentions' => $mentions );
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
	$threads = agents_channel_threads( $input['threads'] ?? null );
	if ( is_wp_error( $threads ) ) {
		return $threads;
	}
	$instructions = agents_channel_instructions( $input['instructions'] ?? null );
	if ( is_wp_error( $instructions ) ) {
		return $instructions;
	}
	$visibility = agents_conversation_sessions_string_value( $input['visibility'] ?? WP_Agent_Channel_Store::VISIBILITY_MEMBERS );
	$kind       = agents_conversation_sessions_string_value( $input['kind'] ?? 'channel' );
	$channel    = $store->create_native_channel( agents_conversation_sessions_string_value( $input['name'] ?? '' ), $kind, $parent_id, $visibility, $principal->acting_user_id, $threads );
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
	if ( '' !== $instructions ) {
		if ( ! $store->set_instructions( (int) $id, $instructions ) ) {
			return new \WP_Error( 'agents_channel_record_failed', 'The channel was created without its instructions.' );
		}
		$channel['instructions'] = $instructions;
	}
	foreach ( array_unique( $members ) as $member ) {
		$roster->update( 'channel', $id, $member, array() );
	}
	if ( '' !== $agent ) {
		$roster->update( 'channel', $id, 'agent:' . $agent, array( 'respond' => 'always' ) );
	}
	return array( 'channel' => $channel );
}

/** @param array<string,mixed> $input Ability input. */
function agents_open_direct_channel_permission( array $input ): bool {
	$principal = agents_conversation_sessions_principal( $input );
	return null !== $principal && get_current_user_id() === $principal->acting_user_id && WP_Agent_Channel_Owner_Access::is_team_member( $principal );
}

/**
 * @param array<string,mixed> $input Ability input.
 * @return array{channel:array<string,mixed>}|\WP_Error
 */
function agents_open_direct_channel( array $input ): array|\WP_Error {
	$principal = agents_conversation_sessions_principal( $input );
	if ( null === $principal || ! agents_open_direct_channel_permission( $input ) ) {
		return agents_conversation_session_owner_forbidden( WP_Agent_Channel_Owner_Access::OWNER_TYPE );
	}
	$self   = 'user:' . get_current_user_id();
	$member = agents_conversation_sessions_string_value( $input['member'] ?? '' );
	if ( ! WP_Agent_Response_Policy::is_member( $member ) || $member === $self ) {
		return new \WP_Error( 'agents_direct_channel_invalid_member', 'Choose a person or agent other than yourself.', array( 'status' => 400 ) );
	}
	if ( str_starts_with( $member, 'user:' ) ) {
		$id = (int) substr( $member, 5 );
		if ( 'user:' . $id !== $member || ! user_can( $id, 'read' ) || ! user_can( $id, WP_Agent_Channel_Owner_Access::TEAM_CAPABILITY ) ) {
			return new \WP_Error( 'agents_direct_channel_unknown_member', 'The other person must be on the site team.', array( 'status' => 400 ) );
		}
	} else {
		$slug = substr( $member, 6 );
		if ( ! isset( wp_get_agents()[ $slug ] ) || ! \AgentsAPI\AI\Connectors\agents_chat_permission( array( 'agent' => $slug ) ) ) {
			return new \WP_Error( 'agents_channel_agent_forbidden', 'You can only open a direct channel with an agent you can chat with.', array( 'status' => 403 ) );
		}
	}
	$store = WP_Agent_Channel_Owner_Access::store();
	if ( null === $store ) {
		return agents_channel_store_unavailable();
	}
	$channel = $store->open_direct_channel( $self, $member );
	return null === $channel
		? new \WP_Error( 'agents_channel_record_failed', 'The direct channel and its members could not be saved.' )
		: array( 'channel' => agents_channel_display_rows( array( $channel ), $principal, $input )[0] );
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
 * Change a channel's name, visibility, site, instructions or bot reply setting.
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
	if ( array() !== WP_Agent_Channel_Store::direct_pair( $channel ) && ( null !== $name || isset( $input['visibility'] ) || array_key_exists( 'threads', $input ) ) ) {
		return new \WP_Error( 'agents_direct_channel_fixed_settings', 'A direct channel cannot change its name, visibility, or reply setting.', array( 'status' => 400 ) );
	}
	if ( '' === $name ) {
		return new \WP_Error( 'agents_channel_invalid_name', 'A channel needs a name.', array( 'status' => 400 ) );
	}
	if ( ( null !== $name || isset( $input['visibility'] ) || array_key_exists( 'threads', $input ) ) && '' !== ( $channel['connector'] ?? null ) ) {
		return new \WP_Error( 'agents_channel_bridged', 'A bridged channel takes its name and access from its platform.', array( 'status' => 400 ) );
	}
	$site_url = agents_channel_site_url( $input['site_url'] ?? null );
	if ( is_wp_error( $site_url ) ) {
		return $site_url;
	}
	$threads = agents_channel_threads( $input['threads'] ?? null );
	if ( is_wp_error( $threads ) ) {
		return $threads;
	}
	$instructions = agents_channel_instructions( $input['instructions'] ?? null );
	if ( is_wp_error( $instructions ) ) {
		return $instructions;
	}
	$saved   = ( null === $name || $store->set_name( $id, $name ) )
		&& ( ! array_key_exists( 'threads', $input ) || $store->set_threads( $id, $threads ) )
		&& ( ! isset( $input['visibility'] ) || $store->set_visibility( $id, agents_conversation_sessions_string_value( $input['visibility'] ) ) )
		&& ( ! array_key_exists( 'site_url', $input ) || $store->set_site_url( $id, $site_url ) )
		&& ( ! array_key_exists( 'instructions', $input ) || $store->set_instructions( $id, $instructions ) );
	$channel = $saved ? $store->get_channel( $id ) : null;
	return null === $channel ? new \WP_Error( 'agents_channel_record_failed', 'The channel could not be updated.' ) : array( 'channel' => $channel );
}

/**
 * Delete a native channel and its conversations.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{deleted:true}|\WP_Error
 */
function agents_delete_channel( array $input ): array|\WP_Error {
	$store = WP_Agent_Channel_Owner_Access::store();
	if ( null === $store ) {
		return agents_channel_store_unavailable();
	}
	if ( ! agents_update_channel_permission( $input ) ) {
		return agents_conversation_session_owner_forbidden( WP_Agent_Channel_Owner_Access::OWNER_TYPE );
	}
	$result = ( new WP_Agent_Table_Conversation_Store() )->delete_channel( agents_conversation_sessions_int_value( $input['id'] ?? 0 ) );
	return is_wp_error( $result ) ? $result : array( 'deleted' => true );
}

/** Validate the optional native channel bot reply setting. */
function agents_channel_threads( mixed $value ): string|\WP_Error|null {
	return null === $value || in_array( $value, WP_Agent_Channel_Store::THREAD_MODES, true )
		? $value
		: new \WP_Error( 'agents_channel_invalid_threads', 'Threads must be per-message, none, existing-only, or null.', array( 'status' => 400 ) );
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

/** Validate local channel instructions without changing their whitespace. */
function agents_channel_instructions( mixed $value ): string|\WP_Error {
	$value ??= '';
	return is_string( $value ) && mb_strlen( $value, 'UTF-8' ) <= WP_Agent_Channel_Store::INSTRUCTIONS_MAX_LENGTH
		? $value
		: new \WP_Error( 'agents_channel_invalid_instructions', 'Channel instructions must be text of at most ' . WP_Agent_Channel_Store::INSTRUCTIONS_MAX_LENGTH . ' characters.', array( 'status' => 400 ) );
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
	if ( '' === $connector && ( str_starts_with( $external, WP_Agent_Channel_Store::DIRECT_PREFIX ) || str_starts_with( agents_conversation_sessions_string_value( $parent['external_id'] ?? '' ), WP_Agent_Channel_Store::DIRECT_PREFIX ) ) ) {
		return new \WP_Error( 'agents_channel_reserved_id', 'This identifier is reserved for direct channels.', array( 'status' => 400 ) );
	}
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
		'channels'    => agents_channel_display_rows( array_slice( $rows, 0, $limit ), $principal, $input ),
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
	return null === $channel ? new \WP_Error( 'agents_channel_not_found', 'Channel not found.', array( 'status' => 404 ) ) : array(
		'channel' => agents_channel_display_rows( array( $channel ), $principal, $input )[0],
	);
}

/**
 * Add viewer-specific display details, loading user records in a batch for a page.
 *
 * @param list<array<string,mixed>>   $rows      Readable channels.
 * @param WP_Agent_Execution_Principal $principal Caller.
 * @param array<string,mixed>          $input     Ability input that identified the caller.
 * @return list<array<string,mixed>>
 */
function agents_channel_display_rows( array $rows, WP_Agent_Execution_Principal $principal, array $input ): array {
	$slug     = WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal );
	$viewer   = null === $slug ? 'user:' . $principal->acting_user_id : 'agent:' . $slug;
	$rows     = agents_channel_viewer_access( $rows, $principal, $input );
	$others   = array();
	$user_ids = array();
	foreach ( $rows as $index => $row ) {
		$pair = WP_Agent_Channel_Store::direct_pair( $row );
		if ( ! in_array( $viewer, $pair, true ) ) {
			continue;
		}
		$other            = $pair[0] === $viewer ? $pair[1] : $pair[0];
		$others[ $index ] = $other;
		if ( str_starts_with( $other, 'user:' ) ) {
			$user_ids[] = (int) substr( $other, 5 );
		}
	}
	$known_users = array();
	if ( array() !== $user_ids ) {
		// Unlike cache_users(), the IDs query also tells us which accounts no longer exist.
		$existing_ids = get_users(
			array(
				'blog_id' => 0,
				'include' => array_unique( $user_ids ),
				'fields'  => 'ID',
			)
		);
		$known_users  = array_fill_keys( array_map( __NAMESPACE__ . '\\agents_conversation_sessions_int_value', $existing_ids ), true );
		if ( array() !== $known_users ) {
			cache_users( array_keys( $known_users ) );
			update_meta_cache( 'user', array_keys( $known_users ) );
		}
	}
	foreach ( $others as $index => $other ) {
		$known = ! str_starts_with( $other, 'user:' ) || isset( $known_users[ (int) substr( $other, 5 ) ] );

		$rows[ $index ]['direct_member'] = array(
			'member'     => $other,
			'name'       => $known ? agents_member_name( $other ) : '',
			'avatar_url' => $known ? agents_member_avatar_url( $other ) : '',
		);
	}
	return $rows;
}

/**
 * Add what the signed-in caller can do with each channel, by the rules the write abilities apply.
 *
 * @param list<array<string,mixed>>   $rows      Readable channels.
 * @param WP_Agent_Execution_Principal $principal Caller.
 * @param array<string,mixed>          $input     Ability input that identified the caller.
 * @return list<array<string,mixed>>
 */
function agents_channel_viewer_access( array $rows, WP_Agent_Execution_Principal $principal, array $input ): array {
	$person = WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN !== $principal->auth_source && $principal->acting_user_id > 0;
	$member = 'user:' . $principal->acting_user_id;
	$store  = new WP_Agent_Conversation_Member_Store();
	$ready  = WP_Agent_Conversation_Member_Store::enabled() && $store->maybe_install_schema();
	$joined = $person && $ready ? $store->channel_ids_for_member( $member ) : array();
	foreach ( $rows as $index => $row ) {
		if ( ! $person ) {
			$rows[ $index ]['viewer_access'] = null;
			continue;
		}
		$id      = agents_conversation_sessions_int_value( $row['id'] ?? 0 );
		$allowed = agents_update_channel_permission( array( 'id' => $id ) + $input );
		$leave   = array(
			'scope'     => array(
				'type' => WP_Agent_Channel_Owner_Access::OWNER_TYPE,
				'id'   => $id,
			),
			'member'    => $member,
			'operation' => 'remove',
		);

		$leaving = in_array( $id, $joined, true ) ? agents_member_scope( $leave + $input, true, false, true ) : null;
		$pair    = WP_Agent_Channel_Store::direct_pair( $row );

		$rows[ $index ]['viewer_access'] = array(
			'member'     => $member,
			'can_update' => $allowed && $ready && array() === $pair,
			// A direct channel between two people can't be deleted. An agent sorts first in a pair.
			'can_delete' => $allowed && '' === ( $row['connector'] ?? null ) && ( array() === $pair || str_starts_with( $pair[0], 'agent:' ) ),
			'can_leave'  => is_array( $leaving ) && true === ( $leaving['leaving'] ?? false ),
		);
	}
	return $rows;
}

/**
 * Resolve the main conversation after the create ability has checked channel posting access.
 *
 * @param array<string,mixed>           $input     Ability input.
 * @param array{type:string,key:string} $owner     Canonical owner.
 * @return array<string,mixed>|\WP_Error
 */
function agents_create_channel_main_session( array $input, WP_Agent_Conversation_Store $store, WP_Agent_Workspace_Scope $workspace, array $owner, WP_Agent_Execution_Principal $principal ): array|\WP_Error {
	$channels = WP_Agent_Channel_Owner_Access::store();
	$channel  = WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] ? $channels?->get_channel( (int) $owner['key'] ) : null;
	if ( null === $channels || null === $channel || '' !== $channel['connector'] ) {
		return new \WP_Error( 'agents_channel_main_requires_native', 'A main conversation requires a native channel.', array( 'status' => 400 ) );
	}
	if ( ! $store instanceof WP_Agent_Table_Conversation_Store ) {
		return agents_channel_store_unavailable();
	}
	if ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
		return agents_conversation_session_owner_forbidden( $owner['type'] );
	}
	if ( isset( $input['session_id'] ) || isset( $input['parent_session_id'] ) || isset( $input['agent'] ) ) {
		return new \WP_Error( 'agents_channel_main_invalid_input', 'A main conversation has a generated ID and no assigned agent or parent session.', array( 'status' => 400 ) );
	}

	$session = $store->get_or_create_main_session( $workspace, $owner );
	if ( null === $session ) {
		return new \WP_Error( 'agents_conversation_session_create_failed', 'The channel’s main conversation could not be resolved.' );
	}
	if ( ! agents_conversation_sessions_session_matches_workspace( $session, $workspace ) || ! agents_conversation_sessions_session_matches_owner( $session, $owner ) ) {
		return new \WP_Error( 'agents_conversation_session_not_found', 'Conversation session not found in this workspace.', array( 'status' => 404 ) );
	}
	$session['is_main'] = true;
	return array( 'session' => agents_conversation_session_summary( $session ) );
}

/**
 * Start a thread from a message in an authorized main conversation.
 *
 * @param array<string,mixed> $input Ability input.
 * @param array<string,mixed> $main_session Authorized parent session.
 * @return array<string,mixed>|\WP_Error
 */
function agents_create_channel_message_thread( array $input, WP_Agent_Conversation_Store $store, WP_Agent_Workspace_Scope $workspace, array $main_session, WP_Agent_Execution_Principal $principal ): array|\WP_Error {
	$owner     = agents_conversation_sessions_row_owner( $main_session );
	$parent_id = agents_conversation_sessions_string_value( $main_session['session_id'] ?? '' );
	$main_id   = WP_Agent_Channel_Owner_Access::OWNER_TYPE === ( $owner['type'] ?? null ) ? WP_Agent_Channel_Owner_Access::store()?->main_session_id( (int) $owner['key'] ) : null;
	if ( null === $owner || $main_id !== $parent_id ) {
		return new \WP_Error( 'agents_channel_thread_requires_main', 'A message thread requires the main conversation of a native channel.', array( 'status' => 400 ) );
	}
	if ( ! agents_conversation_session_owner_allowed( $principal, $owner, 'append' ) ) {
		return agents_conversation_session_owner_forbidden( $owner['type'] );
	}
	if ( ! $store instanceof WP_Agent_Table_Conversation_Store ) {
		return agents_channel_store_unavailable();
	}
	$item_id = agents_conversation_sessions_string_value( $input['origin_item_id'] ?? '' );
	if ( '' === $item_id ) {
		return new \WP_Error( 'agents_channel_thread_invalid_input', 'A message thread requires a non-empty message ID.', array( 'status' => 400 ) );
	}
	$follower_id = WP_Agent_Channel_Owner_Access::is_site_user( $principal ) ? $principal->acting_user_id : 0;
	$thread      = $store->get_or_create_message_thread( $workspace, $owner, $parent_id, $item_id, trim( agents_conversation_sessions_string_value( $input['title'] ?? '' ) ), follower_id: $follower_id );
	return is_wp_error( $thread ) ? $thread : array( 'session' => agents_conversation_session_full( $thread, $principal, $store, $workspace ) );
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
	$channel_id  = agents_conversation_sessions_int_value( $input['channel_id'] ?? 0 );
	$destination = $channels->get_channel( $channel_id );
	if ( $channel_id <= 0 || null === $destination ) {
		return new \WP_Error( 'agents_channel_not_found', 'Destination channel not found.', array( 'status' => 404 ) );
	}
	if ( array() !== WP_Agent_Channel_Store::direct_pair( $destination ) ) {
		return new \WP_Error( 'agents_direct_channel_move_forbidden', 'A conversation cannot be moved into a direct channel.', array( 'status' => 400 ) );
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
	if ( ( $session['agent_slug'] ?? null ) !== $slug || null === $previous_owner || array() !== WP_Agent_Channel_Owner_Access::direct_pair_for_owner( $previous_owner ) ) {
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
