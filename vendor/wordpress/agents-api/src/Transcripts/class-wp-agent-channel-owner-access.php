<?php
/**
 * Agent and participant authorization for channel-owned sessions.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;

final class WP_Agent_Channel_Owner_Access implements WP_Agent_Conversation_Owner_Access {
	public const OWNER_TYPE = 'channel';

	/** Capability of the people on this site's team, who can use its open channels. */
	public const TEAM_CAPABILITY = 'agents_team_member';

	public function owner_type(): string {
		return self::OWNER_TYPE;
	}

	/** @inheritDoc */
	public function can_read( WP_Agent_Execution_Principal $principal, array $owner, ?array $session = null ): bool {
		$store = self::store();
		$id    = (int) $owner['key'];
		if ( null === $store || $id < 1 || (string) $id !== $owner['key'] ) {
			return false;
		}
		$channel = $store->get_channel( $id );
		if ( null === $channel ) {
			return false;
		}
		return self::can_read_channel(
			$principal,
			$channel,
			$session,
			static fn (): bool => self::is_participant( $store, $channel, $id, $principal ),
			static fn (): bool => WP_Agent_Conversation_Sessions::has_user_member( $principal, $owner, agents_conversation_sessions_string_value( $session['session_id'] ?? '' ) ),
			static fn (): bool => isset( ( new WP_Agent_Conversation_Member_Store() )->local_members( 'channel', $owner['key'] )[ 'user:' . $principal->acting_user_id ] )
		);
	}

	/**
	 * Apply the same read rules with either lazy lookups or batch-loaded data.
	 *
	 * @param array<string,mixed> $channel Channel row.
	 * @param array<string,mixed>|null $session Session summary.
	 * @param callable():bool $participant Observed participant lookup.
	 * @param callable():bool $member Resolved membership lookup.
	 * @param callable():bool $direct_member Local direct-channel membership lookup.
	 */
	public static function can_read_channel( WP_Agent_Execution_Principal $principal, array $channel, ?array $session, callable $participant, callable $member, callable $direct_member ): bool {
		$pair = WP_Agent_Channel_Store::direct_pair( $channel );
		if ( array() !== $pair ) {
			if ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
				return in_array( 'agent:' . self::principal_agent_slug( $principal ), $pair, true );
			}
			return in_array( 'user:' . $principal->acting_user_id, $pair, true ) && self::is_site_user( $principal ) && $direct_member();
		}
		if ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
			$slug = self::principal_agent_slug( $principal );
			return null !== $slug && ( null === $session || in_array( $slug, WP_Agent_Conversation_Sessions::participating_agents( $session ), true ) );
		}
		return ( WP_Agent_Channel_Store::VISIBILITY_SITE === ( $channel['visibility'] ?? null ) && '' === ( $channel['connector'] ?? null ) && self::is_team_member( $principal ) )
			|| $participant() || $member();
	}

	/**
	 * Keep the append rule for agent tokens and for people in native channels.
	 * People cannot rename direct conversations, and external channels require participation.
	 *
	 * @param array{type:string,key:string} $owner Owner identity.
	 * @param array<string,mixed>|null $session Stored session.
	 */
	public function can_update_title( WP_Agent_Execution_Principal $principal, array $owner, ?array $session ): bool {
		if ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
			return $this->can_append( $principal, $owner, $session );
		}
		$store   = self::store();
		$id      = (int) $owner['key'];
		$channel = $id > 0 && (string) $id === $owner['key'] ? $store?->get_channel( $id ) : null;
		if ( null === $store || null === $channel || array() !== WP_Agent_Channel_Store::direct_pair( $channel ) ) {
			return false;
		}
		return '' === $channel['connector'] ? $this->can_append( $principal, $owner, $session ) : self::is_participant( $store, $channel, $id, $principal );
	}

	/**
	 * Channels a person can read: participation, explicit membership (including
	 * a parent channel's roster), and site-visible native channels.
	 *
	 * @return list<int>
	 */
	public static function readable_channel_ids( WP_Agent_Execution_Principal $principal ): array {
		$store = self::store();
		if ( null === $store || WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
			return array();
		}
		$ids  = $store->participant_channel_ids( self::identities( $principal ) );
		$site = $store->site_channel_ids();
		if ( array() !== $site && self::is_team_member( $principal ) ) {
			$ids = array_merge( $ids, $site );
		}
		$members = new WP_Agent_Conversation_Member_Store();
		if ( $principal->acting_user_id > 0 && WP_Agent_Conversation_Member_Store::enabled() && $members->maybe_install_schema() ) {
			$member     = $members->channel_ids_for_member( 'user:' . $principal->acting_user_id );
			$candidates = array_diff( array_unique( array_merge( $member, $store->child_channel_ids( $member ) ) ), $ids );
			$access     = new self();
			$rows       = $store->channel_rows_with_parents( array_values( $candidates ) );
			$site_user  = self::is_site_user( $principal );
			foreach ( $candidates as $id ) {
				$pair = WP_Agent_Channel_Store::direct_pair( $rows[ $id ] ?? null );
				if ( array() !== $pair ) {
					if ( $site_user && in_array( $id, $member, true ) && in_array( 'user:' . $principal->acting_user_id, $pair, true ) ) {
						$ids[] = $id;
					}
					continue;
				}
				$owner = array(
					'type' => self::OWNER_TYPE,
					'key'  => (string) $id,
				);
				if ( $access->can_read( $principal, $owner ) ) {
					$ids[] = $id;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The person who created a native channel can manage its members.
	 *
	 * @param WP_Agent_Execution_Principal  $principal Caller.
	 * @param array{type:string,key:string} $owner     Canonical owner.
	 */
	public static function is_creator( WP_Agent_Execution_Principal $principal, array $owner ): bool {
		if ( self::OWNER_TYPE !== $owner['type'] || $principal->acting_user_id <= 0 || WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
			return false;
		}
		$channel = self::store()?->get_channel( (int) $owner['key'] );
		return null !== $channel && '' === $channel['connector'] && agents_conversation_sessions_int_value( $channel['created_by'] ?? 0 ) === $principal->acting_user_id;
	}

	/** A logged-in person (not an agent token) who can read this site. */
	public static function is_site_user( WP_Agent_Execution_Principal $principal ): bool {
		return $principal->acting_user_id > 0
			&& in_array( $principal->auth_source, array( WP_Agent_Execution_Principal::AUTH_SOURCE_USER, WP_Agent_Execution_Principal::AUTH_SOURCE_APPLICATION_PASSWORD ), true )
			&& user_can( $principal->acting_user_id, 'read' );
	}

	/** A logged-in person on the site's team. An account alone, such as a customer's, is not enough. */
	public static function is_team_member( WP_Agent_Execution_Principal $principal ): bool {
		return self::is_site_user( $principal ) && user_can( $principal->acting_user_id, self::TEAM_CAPABILITY );
	}

	/**
	 * Find team members on this site in bounded batches. The capability query finds
	 * candidates; user_can() applies role overrides and the edit_posts fallback.
	 *
	 * @return \Generator<int,int>
	 */
	public static function team_user_ids(): \Generator {
		$batch_size = 100;
		for ( $offset = 0; ; $offset += $batch_size ) {
			$ids = get_users( array(
				'capability__in' => array( 'edit_posts', self::TEAM_CAPABILITY ),
				'fields'         => 'ID',
				'orderby'        => array(
					'display_name' => 'ASC',
					'ID'           => 'ASC',
				),
				'number'         => $batch_size,
				'offset'         => $offset,
			) );
			foreach ( $ids as $id ) {
				$id = agents_conversation_sessions_int_value( $id );
				if ( $id > 0 && user_can( $id, 'read' ) && user_can( $id, self::TEAM_CAPABILITY ) ) {
					yield $id;
				}
			}
			if ( count( $ids ) < $batch_size ) {
				return;
			}
		}
	}

	/**
	 * People who can edit posts are on the team unless the capability is set for them explicitly.
	 *
	 * @param array<string,bool> $allcaps Capabilities the user has.
	 * @return array<string,bool>
	 */
	public static function grant_team_capability( array $allcaps ): array {
		return ! empty( $allcaps['edit_posts'] ) ? $allcaps + array( self::TEAM_CAPABILITY => true ) : $allcaps;
	}

	/** @param array<string,mixed> $channel Channel row. */
	private static function is_participant( WP_Agent_Channel_Store $store, array $channel, int $id, WP_Agent_Execution_Principal $principal ): bool {
		$connector = agents_conversation_sessions_string_value( $channel['connector'] );
		return $store->has_participant( $id, self::identities( $principal )[ $connector ] ?? array() );
	}

	/** @inheritDoc */
	public function can_append( WP_Agent_Execution_Principal $principal, array $owner, ?array $session = null ): bool {
		if ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source && null !== $session ) {
			$slug = self::principal_agent_slug( $principal );
			return null !== $slug && ( $session['agent_slug'] ?? null ) === $slug && $this->can_read( $principal, $owner );
		}
		return $this->can_read( $principal, $owner, $session );
	}

	/**
	 * @param array{type:string,key:string} $owner Canonical owner.
	 * @return list<string>
	 */
	public static function direct_pair_for_owner( array $owner ): array {
		return self::OWNER_TYPE === $owner['type'] ? WP_Agent_Channel_Store::direct_pair( self::store()?->get_channel( (int) $owner['key'] ) ) : array();
	}

	public static function store(): ?WP_Agent_Channel_Store {
		return 'table' === agents_api_default_conversation_store_backend() && WP_Agent_Channel_Store::SCHEMA_VERSION === get_option( WP_Agent_Channel_Store::SCHEMA_VERSION_OPTION )
			? new WP_Agent_Channel_Store()
			: null;
	}

	/** Return the registered slug the authenticated agent token speaks for. */
	public static function principal_agent_slug( WP_Agent_Execution_Principal $principal ): ?string {
		if ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN !== $principal->auth_source || null === $principal->token_id ) {
			return null;
		}

		/**
		 * Map an authenticated principal's effective agent ID to a registered slug.
		 *
		 * @param mixed                        $slug      Effective agent ID string by default.
		 * @param WP_Agent_Execution_Principal $principal Authenticated agent-token principal.
		 */
		$slug = apply_filters( 'agents_api_principal_agent_slug', $principal->effective_agent_id, $principal );
		return is_string( $slug ) && '' !== $slug && isset( wp_get_agents()[ $slug ] ) ? $slug : null;
	}

	/** @return array<string,list<string>> IDs grouped by connector. */
	public static function identities( WP_Agent_Execution_Principal $principal ): array {
		$user_id = $principal->acting_user_id;
		if ( $user_id <= 0 ) {
			return array();
		}
		/**
		 * Filter the current linked external identities of a WordPress user.
		 *
		 * @param mixed $links List of arrays with string connector and external_user_id fields.
		 * @param int   $user_id WordPress user ID.
		 */
		$links = apply_filters( 'agents_api_identity_links', array(), $user_id );
		$ids   = array( '' => array( 'wp:' . $user_id ) );
		foreach ( is_array( $links ) ? $links : array() as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}
			$connector = $link['connector'] ?? null;
			$id        = $link['external_user_id'] ?? null;
			if ( is_string( $connector ) && '' !== $connector && trim( $connector ) === $connector && is_string( $id ) && '' !== $id && trim( $id ) === $id ) {
				$ids[ $connector ][] = $id;
			}
		}
		return $ids;
	}
}
