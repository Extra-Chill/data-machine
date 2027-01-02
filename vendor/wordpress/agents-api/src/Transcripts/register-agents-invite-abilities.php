<?php
/**
 * Abilities for inviting people to a channel and the agents named with it.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;

defined( 'ABSPATH' ) || exit;

add_action(
	'wp_abilities_api_init',
	static function (): void {
		$id        = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$string    = array( 'type' => 'string' );
		$agents    = array(
			'type'     => 'array',
			'items'    => $string,
			'maxItems' => 20,
		);
		$invite    = agents_channel_object_schema(
			array(
				'id'          => $id,
				'channel_id'  => $id,
				'agents'      => $agents,
				'role'        => $string + array( 'description' => 'WordPress role for people new to the site. Empty when only people already on the site can accept.' ),
				'email'       => $string + array( 'description' => 'The only address that can accept, or empty.' ),
				'invited_by'  => array( 'type' => 'integer' ),
				'created_gmt' => $string,
				'expires_gmt' => $string,
			)
		);
		$abilities = array(
			'agents/create-invite' => array(
				'label'            => 'Create Invite',
				'description'      => 'Create an invite to a native channel. People who accept it join the channel and can chat with the named agents. Without an email address it is a link anyone can use until it expires or is cancelled; with one it works once, for that address. Returns the token and its link once.',
				'input_schema'     => agents_channel_object_schema(
					array(
						'channel_id'      => $id,
						'agents'          => $agents + array( 'description' => 'Agents the person will be able to chat with. `*` means every agent people can chat with on the site, including agents added later, and requires a site administrator. An empty list gives access to the channel only.' ),
						'email'           => $string + array(
							'format'      => 'email',
							'maxLength'   => 100,
							'description' => 'Only the person with this email address can accept, once. Leave out for a link anyone can use.',
						),
						'send_email'      => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'Email the link to the invited address. Requires email.',
						),
						'role'            => $string + array( 'description' => 'WordPress role for a person who is new to the site. Requires promote_users, and defaults to subscriber for callers who have it. People already on the site keep their role. Any role other than subscriber requires email.' ),
						'expires_in_days' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 30,
							'default' => 7,
						),
					),
					array( 'channel_id', 'agents' )
				),
				'output_schema'    => agents_channel_object_schema(
					array(
						'invite'     => $invite,
						'token'      => $string,
						'url'        => $string + array( 'description' => 'Page on this site where the person accepts. Empty when the host sent its own invite, which the person accepts there.' ),
						'email_sent' => array( 'type' => 'boolean' ),
					),
					array( 'invite', 'token', 'url', 'email_sent' )
				),
				'execute_callback' => __NAMESPACE__ . '\\agents_create_invite',
			),
			'agents/list-invites'  => array(
				'label'            => 'List Invites',
				'description'      => 'List the invites and links to a channel that can still be accepted.',
				'input_schema'     => agents_channel_object_schema( array( 'channel_id' => $id ), array( 'channel_id' ) ),
				'output_schema'    => agents_channel_object_schema(
					array(
						'invites' => array(
							'type'  => 'array',
							'items' => $invite,
						),
					),
					array( 'invites' )
				),
				'execute_callback' => __NAMESPACE__ . '\\agents_list_invites',
			),
			'agents/cancel-invite' => array(
				'label'            => 'Cancel Invite',
				'description'      => 'Cancel an invite that has not been accepted, or stop a link from working. People who already joined keep their access.',
				'input_schema'     => agents_channel_object_schema( array( 'id' => $id ), array( 'id' ) ),
				'output_schema'    => agents_channel_object_schema( array( 'success' => array( 'type' => 'boolean' ) ), array( 'success' ) ),
				'execute_callback' => __NAMESPACE__ . '\\agents_cancel_invite',
			),
			'agents/accept-invite' => array(
				'label'            => 'Accept Invite',
				'description'      => 'Accept an invite as the current user. Joins the channel, gives access to the invited agents, and adds a person who is new to the site with the invited role.',
				'input_schema'     => agents_channel_object_schema(
					array(
						'token' => $string + array(
							'minLength' => 1,
							'maxLength' => 191,
						),
					),
					array( 'token' )
				),
				'output_schema'    => agents_channel_object_schema(
					array(
						'channel_id' => $id,
						'agents'     => $agents,
					),
					array( 'channel_id', 'agents' )
				),
				'execute_callback' => __NAMESPACE__ . '\\agents_accept_invite',
			),
		);
		foreach ( $abilities as $name => $args ) {
			if ( ! wp_has_ability( $name ) ) {
				$readonly = 'agents/list-invites' === $name;
				wp_register_ability(
					$name,
					$args + array(
						'category'            => 'agents-api',
						'permission_callback' => __NAMESPACE__ . '\\agents_invite_permission',
						'meta'                => array(
							'show_in_rest' => true,
							'annotations'  => array(
								'readonly'   => $readonly,
								'idempotent' => $readonly,
							),
						),
					)
				);
			}
		}
	}
);

/**
 * Invites are between people. Each callback then checks the channel and agents.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_invite_permission( array $input ): bool {
	return agents_invite_user_id( $input ) > 0;
}

/**
 * The signed-in person making the request, or 0 for agents and visitors.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_invite_user_id( array $input ): int {
	$principal = agents_conversation_sessions_principal( $input );
	return null !== $principal
		&& in_array( $principal->auth_source, array( WP_Agent_Execution_Principal::AUTH_SOURCE_USER, WP_Agent_Execution_Principal::AUTH_SOURCE_APPLICATION_PASSWORD ), true )
		&& get_current_user_id() === $principal->acting_user_id
			? $principal->acting_user_id
			: 0;
}

/**
 * Whether a person may give away what an invite offers: they manage its channel,
 * can give access to each agent, and can add people when it carries a role.
 *
 * @param int      $user_id    Inviting user ID.
 * @param int      $channel_id Native channel ID.
 * @param string[] $agents     Invited agents, or `*` for all.
 * @param string   $role       WordPress role for people new to the site, or ''.
 */
function agents_user_can_invite( int $user_id, int $channel_id, array $agents, string $role ): bool {
	$channel = WP_Agent_Channel_Owner_Access::store()?->get_channel( $channel_id );
	if ( array() !== WP_Agent_Channel_Store::direct_pair( $channel ) ) {
		return false;
	}
	$manager = user_can( $user_id, 'manage_options' );
	$allowed = null !== $channel && '' === $channel['connector']
		&& ( $manager || ( user_can( $user_id, 'read' ) && agents_conversation_sessions_int_value( $channel['created_by'] ?? 0 ) === $user_id ) )
		&& ( '' === $role || user_can( $user_id, 'promote_users' ) );

	if ( $allowed && ! $manager ) {
		$principal = WP_Agent_Execution_Principal::user_session( $user_id, '__wordpress_user__', WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST );
		foreach ( $agents as $agent ) {
			// Only people who manage the site can give access to every agent, including later ones.
			$allowed = $allowed && \WP_Agent_Access::ALL_AGENTS !== $agent && \WP_Agent_Access::can_principal_access_agent( $principal, $agent, \WP_Agent_Access_Grant::ROLE_ADMIN );
		}
	}

	/**
	 * Filter whether a person can invite others to a channel and its agents.
	 *
	 * Runs when an invite is created or managed, and again when it is accepted.
	 *
	 * @param bool         $allowed    Default decision.
	 * @param int          $user_id    Inviting user ID.
	 * @param int          $channel_id Native channel ID.
	 * @param string[]     $agents     Invited agents.
	 * @param string       $role       WordPress role for people new to the site, or ''.
	 */
	return (bool) apply_filters( 'agents_api_can_invite', $allowed, $user_id, $channel_id, $agents, $role );
}

/**
 * Roles an invite may carry: any that cannot manage the site or its users.
 *
 * @param string $role WordPress role.
 */
function agents_invite_role_allowed( string $role ): bool {
	$object = get_role( $role );
	return null !== $object && ! $object->has_cap( 'manage_options' ) && ! $object->has_cap( 'promote_users' ) && ! $object->has_cap( 'create_users' ) && ! $object->has_cap( 'edit_users' );
}

/** The invite store, when this site uses the table conversation store. */
function agents_invite_store(): ?WP_Agent_Channel_Invite_Store {
	$store = new WP_Agent_Channel_Invite_Store();
	return WP_Agent_Conversation_Member_Store::enabled() && $store->maybe_install_schema() ? $store : null;
}

/** Error for a site without the table conversation store. */
function agents_invite_store_unavailable(): \WP_Error {
	return new \WP_Error( 'agents_invite_store_unavailable', 'Invites need the table conversation store.', array( 'status' => 503 ) );
}

/** Error for a person who may not give away what an invite offers. */
function agents_invite_forbidden(): \WP_Error {
	return new \WP_Error( 'agents_invite_forbidden', 'You cannot invite people to this channel with this access.', array( 'status' => 403 ) );
}

/**
 * Create an invite and return its token once.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_create_invite( array $input ): array|\WP_Error {
	$store = agents_invite_store();
	if ( null === $store ) {
		return agents_invite_store_unavailable();
	}
	$user_id    = agents_invite_user_id( $input );
	$channel_id = agents_conversation_sessions_int_value( $input['channel_id'] ?? 0 );
	$agents     = array();
	foreach ( is_array( $input['agents'] ?? null ) ? $input['agents'] : array() as $agent ) {
		$agents[] = agents_conversation_sessions_string_value( $agent );
	}
	$agents = in_array( \WP_Agent_Access::ALL_AGENTS, $agents, true ) ? array( \WP_Agent_Access::ALL_AGENTS ) : array_values( array_unique( $agents ) );
	if ( array( \WP_Agent_Access::ALL_AGENTS ) !== $agents && array() !== array_diff( $agents, array_map( 'strval', array_keys( wp_get_agents() ) ) ) ) {
		return new \WP_Error( 'agents_invite_unknown_agent', 'Every invited agent must be registered.', array( 'status' => 400 ) );
	}
	$role = isset( $input['role'] )
		? agents_conversation_sessions_string_value( $input['role'] )
		: ( user_can( $user_id, 'promote_users' ) ? 'subscriber' : '' );
	if ( '' !== $role && ! agents_invite_role_allowed( $role ) ) {
		return new \WP_Error( 'agents_invite_invalid_role', 'The role must exist and cannot manage the site or its users.', array( 'status' => 400 ) );
	}
	$email = agents_conversation_sessions_string_value( $input['email'] ?? '' );
	if ( '' !== $email && ! is_email( $email ) ) {
		return new \WP_Error( 'agents_invite_invalid_email', 'The email address is not valid.', array( 'status' => 400 ) );
	}
	if ( '' === $email && ! empty( $input['send_email'] ) ) {
		return new \WP_Error( 'agents_invite_email_required', 'Sending an invite needs an email address.', array( 'status' => 400 ) );
	}
	if ( '' === $email && ! in_array( $role, array( '', 'subscriber' ), true ) ) {
		return new \WP_Error( 'agents_invite_role_needs_email', 'A link anyone can use only adds subscribers. Name an email address to give another role.', array( 'status' => 400 ) );
	}
	if ( ! agents_user_can_invite( $user_id, $channel_id, $agents, $role ) ) {
		return agents_invite_forbidden();
	}
	if ( ! in_array( $agents, array( array(), array( \WP_Agent_Access::ALL_AGENTS ) ), true ) && ! \WP_Agent_Access::get_store() instanceof \WP_Agent_Access_Store ) {
		return new \WP_Error( 'agents_access_store_missing', 'No agent access store is available for this request.', array( 'status' => 501 ) );
	}
	$days    = min( 30, max( 1, agents_conversation_sessions_int_value( $input['expires_in_days'] ?? 7 ) ) );
	$created = $store->create( $channel_id, $agents, $role, $email, $user_id, time() + $days * DAY_IN_SECONDS );
	if ( null === $created ) {
		return agents_invite_store_unavailable();
	}
	$invite    = agents_invite_output( $created['invite'] );
	$delivered = null;
	if ( ! empty( $input['send_email'] ) ) {
		/**
		 * Filter how an invite reaches the person, for hosts that send their own invites.
		 *
		 * A host that sends one returns true, and calls agents_accept_invites_by_email()
		 * once the person has joined the site. An error withdraws the invite and is
		 * returned to the inviter. Null sends the email with this site's link.
		 *
		 * @param true|\WP_Error|null $delivered Whether the host sent its own invite.
		 * @param array<string,mixed> $invite    Invite, without its token.
		 */
		$delivered = apply_filters( 'agents_api_deliver_invite', null, $invite );
		if ( is_wp_error( $delivered ) ) {
			$store->cancel( $created['invite']['id'] );
			return $delivered;
		}
	}
	return array(
		'invite'     => $invite,
		'token'      => $created['token'],
		'url'        => true === $delivered ? '' : agents_invite_url( $created['token'] ),
		'email_sent' => true === $delivered || ( ! empty( $input['send_email'] ) && agents_send_invite_email( $created['invite'], $created['token'] ) ),
	);
}

/**
 * Shape a stored invite for callers.
 *
 * @param array<string,mixed> $invite Stored invite.
 * @return array<string,mixed>
 */
function agents_invite_output( array $invite ): array {
	unset( $invite['accepted_by'], $invite['parent_id'] );
	return $invite;
}

/**
 * List the pending invites to a channel.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_list_invites( array $input ): array|\WP_Error {
	$store = agents_invite_store();
	if ( null === $store ) {
		return agents_invite_store_unavailable();
	}
	$channel_id = agents_conversation_sessions_int_value( $input['channel_id'] ?? 0 );
	return agents_user_can_invite( agents_invite_user_id( $input ), $channel_id, array(), '' )
		? array( 'invites' => array_map( __NAMESPACE__ . '\\agents_invite_output', $store->pending( $channel_id ) ) )
		: agents_invite_forbidden();
}

/**
 * Cancel a pending invite.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{success:true}|\WP_Error
 */
function agents_cancel_invite( array $input ): array|\WP_Error {
	$store = agents_invite_store();
	if ( null === $store ) {
		return agents_invite_store_unavailable();
	}
	$invite = $store->get( agents_conversation_sessions_int_value( $input['id'] ?? 0 ) );
	if ( null === $invite || ! agents_user_can_invite( agents_invite_user_id( $input ), $invite['channel_id'], array(), '' ) ) {
		return agents_invite_forbidden();
	}
	if ( ! $store->cancel( $invite['id'] ) ) {
		return new \WP_Error( 'agents_invite_not_pending', 'The invite was already accepted.', array( 'status' => 409 ) );
	}

	/**
	 * Fires after an invite is cancelled, so a host can withdraw the one it sent.
	 *
	 * @param array<string,mixed> $invite Cancelled invite, without its token.
	 */
	do_action( 'agents_api_invite_cancelled', agents_invite_output( $invite ) );
	return array( 'success' => true );
}

/**
 * Accept an invite as the signed-in person.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{channel_id:int,agents:list<string>}|\WP_Error
 */
function agents_accept_invite( array $input ): array|\WP_Error {
	$user = get_userdata( agents_invite_user_id( $input ) );
	return $user instanceof \WP_User
		? agents_accept_invite_as( $user, agents_conversation_sessions_string_value( $input['token'] ?? '' ) )
		: agents_invite_invalid();
}

/** Error for a link that no longer works. The reason stays private. */
function agents_invite_invalid(): \WP_Error {
	return new \WP_Error( 'agents_invite_invalid', 'This invite is not valid. It may have expired, been cancelled or already been used.', array( 'status' => 404 ) );
}

/**
 * Whether an invite's sender may still give away what it offers.
 *
 * @param array<string,mixed> $invite Stored invite.
 * @phpstan-param AgentsChannelInvite $invite
 */
function agents_invite_stands( array $invite ): bool {
	return agents_user_can_invite( $invite['invited_by'], $invite['channel_id'], $invite['agents'], $invite['role'] )
		&& ( '' === $invite['role'] || agents_invite_role_allowed( $invite['role'] ) )
		&& ( '' !== $invite['email'] || in_array( $invite['role'], array( '', 'subscriber' ), true ) );
}

/**
 * Accept an invite for one person.
 *
 * @param \WP_User $user  Person accepting.
 * @param string   $token Invite token.
 * @return array{channel_id:int,agents:list<string>}|\WP_Error
 */
function agents_accept_invite_as( \WP_User $user, string $token ): array|\WP_Error {
	$store = agents_invite_store();
	if ( null === $store ) {
		return agents_invite_store_unavailable();
	}
	$invite = $store->find_by_token( $token );
	return null === $invite ? agents_invite_invalid() : agents_accept_stored_invite( $user, $invite, $store );
}

/**
 * Accept every open invite sent to a person's email address.
 *
 * For hosts that send their own invites. The caller vouches that the person
 * controls the address on their account.
 *
 * @param \WP_User $user Person who joined the site.
 * @return int Number of invites accepted.
 */
function agents_accept_invites_by_email( \WP_User $user ): int {
	$store = agents_invite_store();
	if ( null === $store ) {
		return 0;
	}
	$accepted = 0;
	foreach ( $store->pending_for_email( $user->user_email ) as $invite ) {
		$accepted += is_wp_error( agents_accept_stored_invite( $user, $invite, $store ) ) ? 0 : 1;
	}
	return $accepted;
}

/**
 * Accept a stored invite for one person.
 *
 * @param \WP_User                      $user   Person accepting.
 * @param array<string,mixed>           $invite Stored invite.
 * @param WP_Agent_Channel_Invite_Store $store  Invite store.
 * @phpstan-param AgentsChannelInvite $invite
 * @return array{channel_id:int,agents:list<string>}|\WP_Error
 */
function agents_accept_stored_invite( \WP_User $user, array $invite, WP_Agent_Channel_Invite_Store $store ): array|\WP_Error {
	$id         = $invite['id'];
	$channel_id = $invite['channel_id'];
	$invited_by = $invite['invited_by'];
	$role       = $invite['role'];
	$email      = $invite['email'];
	$agents     = $invite['agents'];
	$result     = array(
		'channel_id' => $channel_id,
		'agents'     => $agents,
	);

	// Joining with an emailed confirmation counts as using the link it came from.
	$link_id = '' === $email ? $id : $invite['parent_id'];
	$used    = $user->ID === $invite['accepted_by'] || ( $link_id > 0 && $store->has_used( $link_id, $user->ID ) );
	if ( $used || 0 !== $invite['accepted_by'] ) {
		// A repeated request succeeds while its effect stands. A used invite never restores removed access.
		$owner  = array(
			'type' => WP_Agent_Channel_Owner_Access::OWNER_TYPE,
			'key'  => (string) $channel_id,
		);
		$member = in_array( 'user:' . $user->ID, ( new WP_Agent_Conversation_Member_Store() )->member_ids( WP_Agent_Conversation_Member_Store::scopes( $owner ) ), true );
		return $used && $member ? $result : agents_invite_invalid();
	}
	if ( '' !== $email && 0 !== strcasecmp( $email, $user->user_email ) ) {
		return new \WP_Error( 'agents_invite_wrong_account', 'This invite is for a different email address.', array( 'status' => 403 ) );
	}
	if ( ! agents_invite_stands( $invite ) ) {
		return agents_invite_invalid();
	}
	$is_new = ! is_user_member_of_blog( $user->ID ) || ! user_can( $user, 'read' );
	if ( $is_new && '' === $role ) {
		return new \WP_Error( 'agents_invite_needs_site_account', 'This invite is for people who already have access to the site.', array( 'status' => 403 ) );
	}
	if ( '' !== $email && ! $store->claim( $id, $user->ID ) ) {
		return agents_invite_invalid();
	}
	if ( $link_id > 0 && ! $store->record_use( $link_id, $user->ID ) ) {
		$store->release( $id, $user->ID );
		return agents_invite_store_unavailable();
	}
	$failed = agents_apply_invite( $user, $id, $channel_id, $agents, $is_new ? $role : '', $invited_by, '' !== $role );
	if ( null !== $failed ) {
		$store->release( $id, $user->ID );
		$store->forget_use( $link_id, $user->ID );
		return $failed;
	}

	/**
	 * Fires after a person accepts an invite and has its access.
	 *
	 * @param int                 $user_id Person who accepted.
	 * @param array<string,mixed> $invite  Accepted invite, without its token.
	 */
	do_action( 'agents_api_invite_accepted', $user->ID, agents_invite_output( $invite ) );
	return $result;
}

/**
 * Add the person to the site, give access to each agent, then join the channel.
 * Joining comes last, so a member always has the access the invite promised.
 *
 * @param \WP_User $user       Person accepting.
 * @param int      $invite_id  Invite ID.
 * @param int      $channel_id Native channel ID.
 * @param string[] $agents     Invited agents.
 * @param string   $role       Role to add the person with, or '' when they are already on the site.
 * @param int      $invited_by Inviting user ID.
 * @param bool     $team       Whether the inviter may add people to the site's team.
 */
function agents_apply_invite( \WP_User $user, int $invite_id, int $channel_id, array $agents, string $role, int $invited_by, bool $team ): ?\WP_Error {
	if ( '' !== $role ) {
		if ( is_multisite() ) {
			$added = add_user_to_blog( get_current_blog_id(), $user->ID, $role );
			if ( is_wp_error( $added ) ) {
				return $added;
			}
		} else {
			$user->set_role( $role );
		}
	}
	$access = \WP_Agent_Access::get_store();
	if ( ! in_array( $agents, array( array(), array( \WP_Agent_Access::ALL_AGENTS ) ), true ) && ! $access instanceof \WP_Agent_Access_Store ) {
		return new \WP_Error( 'agents_access_store_missing', 'No agent access store is available for this request.', array( 'status' => 501 ) );
	}
	foreach ( $agents as $agent ) {
		if ( \WP_Agent_Access::ALL_AGENTS === $agent ) {
			( new \WP_User( $user->ID ) )->add_cap( \WP_Agent_Access::ALL_AGENTS_CAPABILITY );
			continue;
		}
		if ( true === $access->get_access( $agent, $user->ID )?->role_meets( \WP_Agent_Access_Grant::ROLE_OPERATOR ) ) {
			continue;
		}
		try {
			$access->grant_access(
				\WP_Agent_Access_Grant::from_array(
					array(
						'agent_id'           => $agent,
						'user_id'            => $user->ID,
						'role'               => \WP_Agent_Access_Grant::ROLE_OPERATOR,
						'granted_by_user_id' => $invited_by,
						'metadata'           => array( 'invite_id' => $invite_id ),
					)
				)
			);
		} catch ( \RuntimeException $error ) {
			return \AgentsAPI\AI\Auth\agents_access_store_failed();
		}
	}
	$members = new WP_Agent_Conversation_Member_Store();
	if ( ! $members->maybe_install_schema() || ! $members->update( 'channel', (string) $channel_id, 'user:' . $user->ID, array() ) ) {
		return agents_member_store_unavailable();
	}
	if ( $team && ! user_can( $user->ID, WP_Agent_Channel_Owner_Access::TEAM_CAPABILITY ) ) {
		// Load the person again: adding them to the site changed their stored capabilities.
		( new \WP_User( $user->ID ) )->add_cap( WP_Agent_Channel_Owner_Access::TEAM_CAPABILITY );
	}
	return null;
}
