<?php
/**
 * Per-site explicit conversation members, independent of observed participants.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Agents API owns this table.
final class WP_Agent_Conversation_Member_Store {
	public const TABLE_SUFFIX          = 'agents_api_conversation_members';
	public const SCHEMA_VERSION        = '3';
	public const SCHEMA_VERSION_OPTION = 'agents_api_conversation_members_schema_version';
	public const DEFAULT_POLICY_OPTION = 'agents_api_default_response_policy';

	private \wpdb $db;

	public function __construct( ?\wpdb $database = null ) {
		/** @var \wpdb $wpdb */
		global $wpdb;
		$this->db = $database ?? $wpdb;
	}

	/**
	 * Members are kept only on sites that use the table backend, like channels.
	 */
	public static function enabled(): bool {
		return 'table' === agents_api_default_conversation_store_backend();
	}

	public function table_name(): string {
		return $this->db->prefix . self::TABLE_SUFFIX;
	}

	public function maybe_install_schema(): bool {
		return self::SCHEMA_VERSION === get_option( self::SCHEMA_VERSION_OPTION ) || $this->install_schema();
	}

	public function install_schema(): bool {
		if ( ! function_exists( 'dbDelta' ) && is_file( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			return false;
		}

		$table   = $this->table_name();
		$collate = $this->db->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 scope_type varchar(7) NOT NULL,
 scope_id varchar(191) BINARY NOT NULL,
 member varchar(191) BINARY NOT NULL,
 policy longtext NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY scope_member (scope_type,scope_id,member),
 KEY member (member)
) {$collate};"
		);
		if ( $table !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) ) ) {
			return false;
		}
		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, true );
		return true;
	}

	public static function valid_scope( string $type, string $id ): bool {
		return match ( $type ) {
			'channel' => (int) $id > 0 && (string) (int) $id === $id,
			'session' => '' !== $id && trim( $id ) === $id && strlen( $id ) <= 191,
			default   => false,
		};
	}

	/**
	 * Add a member or replace its local overrides without changing member order.
	 * Null deletes only the explicit row at this scope.
	 *
	 * @param array<mixed>|null $policy Sparse response policy to validate, or null to remove.
	 * @param bool $preserve_existing Leave an existing row unchanged when automatically joining.
	 */
	public function update( string $type, string $id, string $member, ?array $policy, bool $preserve_existing = false ): bool {
		if ( ! self::valid_scope( $type, $id ) || ! WP_Agent_Response_Policy::is_member( $member ) ) {
			return false;
		}
		if ( null === $policy ) {
			$query = $this->db->prepare( 'DELETE FROM %i WHERE scope_type = %s AND scope_id = %s AND member = %s', $this->table_name(), $type, $id, $member );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
			return null !== $query && false !== $this->db->query( $query );
		}
		if ( ! WP_Agent_Response_Policy::is_valid( $policy ) || ( str_starts_with( $member, 'user:' ) && array() !== $policy ) ) {
			return false;
		}
		$json = wp_json_encode( (object) $policy );
		if ( ! is_string( $json ) ) {
			return false;
		}
		$query = $this->db->prepare(
			$preserve_existing
				? 'INSERT INTO %i (scope_type, scope_id, member, policy) VALUES (%s, %s, %s, %s) ON DUPLICATE KEY UPDATE policy = policy'
				: 'INSERT INTO %i (scope_type, scope_id, member, policy) VALUES (%s, %s, %s, %s) ON DUPLICATE KEY UPDATE policy = VALUES(policy)',
			$this->table_name(),
			$type,
			$id,
			$member,
			$json
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $query && false !== $this->db->query( $query );
	}

	/**
	 * Resolve scope precedence for membership reads, routing, and access checks.
	 *
	 * @param array{type:string,key:string} $owner Canonical conversation owner.
	 * @param string                      $session_id Session identifier, if applicable.
	 * @return list<array{type:string,id:string}>
	 */
	public static function scopes( array $owner, string $session_id = '' ): array {
		$scopes = '' === $session_id ? array() : array(
			array(
				'type' => 'session',
				'id'   => $session_id,
			),
		);
		if ( WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] ) {
			$id       = $owner['key'];
			$scopes[] = array(
				'type' => 'channel',
				'id'   => $id,
			);
			$channel  = WP_Agent_Channel_Owner_Access::store()?->get_channel( (int) $id );
			$parent   = agents_conversation_sessions_int_value( $channel['parent_id'] ?? 0 );
			if ( $parent > 0 && (string) $parent !== $id ) {
				$scopes[] = array(
					'type' => 'channel',
					'id'   => (string) $parent,
				);
			}
		}
		return $scopes;
	}

	/**
	 * Remove a person from every channel and conversation on this site.
	 *
	 * @param int $user_id User who was deleted or removed from the site.
	 */
	public function delete_user( int $user_id ): void {
		if ( false !== get_option( self::SCHEMA_VERSION_OPTION ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
			$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE member = %s', $this->table_name(), 'user:' . $user_id ) );
		}
	}

	/** @return list<int> Channels with an explicit row for this member (candidates, not an access grant). */
	public function channel_ids_for_member( string $member ): array {
		if ( ! self::enabled() ) {
			return array();
		}
		$ids = $this->db->get_col( $this->db->prepare( "SELECT scope_id FROM %i WHERE scope_type = 'channel' AND member = %s", $this->table_name(), $member ) );
		return array_values( array_map( __NAMESPACE__ . '\\agents_conversation_sessions_int_value', $ids ) );
	}

	/** @return array<string,array<string,mixed>>|null Ordered policies set at this scope, keyed by member, or null on read failure. */
	public function local_members( string $type, string $id ): ?array {
		if ( ! self::enabled() ) {
			return array();
		}
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT member, policy FROM %i WHERE scope_type = %s AND scope_id = %s ORDER BY id ASC', $this->table_name(), $type, $id ), ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			return null;
		}
		$members = array();
		foreach ( $rows ?? array() as $row ) {
			$policy = json_decode( agents_conversation_sessions_string_value( $row['policy'] ), true );
			if ( ! is_array( $policy ) || ! WP_Agent_Response_Policy::is_valid( $policy ) ) {
				return null;
			}
			$members[ agents_conversation_sessions_string_value( $row['member'] ) ] = $policy;
		}
		return $members;
	}

	/**
	 * Enumerate explicit member identities across the conversation scopes.
	 *
	 * @param list<array{type:string,id:string}> $scopes Conversation scopes.
	 * @return list<string>
	 */
	public function member_ids( array $scopes ): array {
		$members = array();
		foreach ( $scopes as $scope ) {
			$local = $this->local_members( $scope['type'], $scope['id'] );
			if ( null === $local ) {
				return array();
			}
			$members += $local;
		}
		return array_keys( $members );
	}

	/**
	 * Resolve who is in a conversation. A thread adds members to its channel's; a
	 * channel with its own members doesn't take in its parent's. Agent policies
	 * inherit field by field from matching rows at broader scopes.
	 *
	 * @param list<array{type:string,id:string}> $scopes Most specific first (session, thread, channel as applicable).
	 * @param string                             $starter Agent the session was started with. It is always a member, and answers every message unless a policy says otherwise.
	 * @param array{type:string,id:string}|null $roster_scope Receives the closest scope with explicit members.
	 * @return list<array{member:string,policy?:array<string,mixed>}>|null Null on read failure.
	 */
	public function resolve( array $scopes, string $starter = '', ?array &$roster_scope = null ): ?array {
		$channel = array();
		$thread  = array();
		$layers  = array();
		foreach ( $scopes as $scope ) {
			$local = $this->local_members( $scope['type'], $scope['id'] );
			if ( null === $local ) {
				return null;
			}
			if ( array() === $local ) {
				continue;
			}
			$roster_scope ??= $scope;
			$layers[]       = $local;
			if ( 'session' === $scope['type'] ) {
				$thread = array_keys( $local );
			} elseif ( array() === $channel ) {
				$channel = array_keys( $local );
			}
		}
		$starter = 'agent:' . $starter;
		$roster  = array_unique( array_merge( $channel, $thread ) );
		if ( WP_Agent_Response_Policy::is_member( $starter ) && ! in_array( $starter, $roster, true ) ) {
			array_unshift( $roster, $starter );
		}

		$default = self::site_policy();
		$members = array();
		foreach ( $roster as $member ) {
			$entry = array( 'member' => $member );
			if ( str_starts_with( $member, 'agent:' ) ) {
				$policy = array();
				foreach ( $layers as $layer ) {
					$policy += $layer[ $member ] ?? array();
				}
				if ( $starter === $member ) {
					$policy += array( 'respond' => 'always' );
				}
				$entry['policy'] = WP_Agent_Response_Policy::with_defaults( $policy + $default );
			}
			$members[] = $entry;
		}
		return $members;
	}

	/** @return array<string,mixed> Validated sparse defaults for this site. */
	public static function site_policy(): array {
		$option = get_option( self::DEFAULT_POLICY_OPTION, array() );
		/**
		 * Filter the site-wide base policy before applying conversation overrides.
		 *
		 * @param mixed $option Sparse response policy from the site option.
		 */
		$policy = apply_filters( 'agents_api_default_response_policy', $option );
		return is_array( $policy ) && WP_Agent_Response_Policy::is_valid( $policy ) ? $policy : array();
	}
}
