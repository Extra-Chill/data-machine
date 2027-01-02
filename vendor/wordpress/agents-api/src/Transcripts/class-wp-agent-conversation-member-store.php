<?php
/**
 * Per-site explicit conversation members and agent response defaults.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Agents API owns this table.
final class WP_Agent_Conversation_Member_Store {
	public const TABLE_SUFFIX           = 'agents_api_conversation_members';
	public const SCHEMA_VERSION         = '3';
	public const SCHEMA_VERSION_OPTION  = 'agents_api_conversation_members_schema_version';
	public const DEFAULT_POLICY_OPTION  = 'agents_api_default_response_policy';
	public const DEFAULT_THREADS_OPTION = 'agents_api_default_threads';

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
	 * Null deletes only the explicit row at this scope. The site scope stores
	 * policy only, under ('site', '', 'agent:<slug>'), never membership.
	 *
	 * @param array<mixed>|null $policy Sparse response policy to validate, or null to remove.
	 * @param bool $preserve_existing Leave an existing row unchanged when automatically joining.
	 */
	public function update( string $type, string $id, string $member, ?array $policy, bool $preserve_existing = false ): bool {
		$valid = 'site' === $type ? '' === $id && str_starts_with( $member, 'agent:' ) : self::valid_scope( $type, $id );
		if ( ! $valid || ! WP_Agent_Response_Policy::is_member( $member ) ) {
			return false;
		}
		if ( null === $policy || ( 'site' === $type && array() === $policy ) ) {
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
	 * @param array<int,array<string,mixed>|null>|null $channels Preloaded channel rows.
	 * @return list<array{type:string,id:string}>
	 */
	public static function scopes( array $owner, string $session_id = '', ?array $channels = null ): array {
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
			$channel  = null === $channels ? WP_Agent_Channel_Owner_Access::store()?->get_channel( (int) $id ) : ( $channels[ (int) $id ] ?? null );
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

	/** Remove all membership rows at one exact scope. */
	public function delete_scope( string $type, string $id ): bool {
		$query = $this->db->prepare( 'DELETE FROM %i WHERE scope_type = %s AND scope_id = %s', $this->table_name(), $type, $id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $query && false !== $this->db->query( $query );
	}

	/** Remove a person's direct conversation memberships within one channel. */
	public function delete_channel_session_memberships( int $channel_id, string $member ): bool {
		$query = $this->db->prepare(
			"DELETE FROM %i WHERE member = %s AND scope_type = 'session' AND HEX(scope_id) IN (SELECT HEX(session_id) FROM %i WHERE owner_type = 'channel' AND HEX(owner_key) = HEX(%s))",
			$this->table_name(),
			$member,
			$this->db->prefix . WP_Agent_Table_Conversation_Store::TABLE_SUFFIX,
			(string) $channel_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $query && false !== $this->db->query( $query );
	}

	/**
	 * Remove a person from every channel and conversation on this site.
	 *
	 * @param int $user_id User who was deleted or removed from the site.
	 */
	public function delete_user( int $user_id ): void {
		$this->delete_member( 'user:' . $user_id );
	}

	/**
	 * Remove an agent's memberships and response default on this site.
	 *
	 * @param string $slug Agent that was deleted.
	 */
	public function delete_agent( string $slug ): void {
		$this->delete_member( 'agent:' . $slug );
	}

	private function delete_member( string $member ): void {
		if ( false !== get_option( self::SCHEMA_VERSION_OPTION ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
			$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE member = %s', $this->table_name(), $member ) );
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
		if ( ! self::enabled() || ! self::valid_scope( $type, $id ) ) {
			return array();
		}
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT member, policy FROM %i WHERE scope_type = %s AND scope_id = %s ORDER BY id ASC', $this->table_name(), $type, $id ), ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			return null;
		}
		return self::decode_members( $rows ?? array() );
	}

	/**
	 * Load local rosters for a batch of scopes, preserving local member order.
	 *
	 * @param list<string> $ids Scope IDs.
	 * @return array<int|string,array<string,array<string,mixed>>|null> Null rosters failed to load.
	 */
	public function local_members_batch( string $type, array $ids ): array {
		if ( array() === $ids || ! in_array( $type, array( 'channel', 'session' ), true ) ) {
			return array();
		}
		$grouped = array_fill_keys( $ids, array() );
		$sql     = 'SELECT scope_id, member, policy FROM %i WHERE scope_type = %s AND scope_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%s' ) ) . ') ORDER BY id ASC';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are appended.
		$rows = $this->db->get_results( $this->db->prepare( $sql, $this->table_name(), $type, ...$ids ), ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			return array_fill_keys( $ids, null );
		}
		foreach ( $rows ?? array() as $row ) {
			$id = agents_conversation_sessions_string_value( $row['scope_id'] );
			if ( isset( $grouped[ $id ] ) ) {
				$grouped[ $id ][] = $row;
			}
		}
		return array_map( self::decode_members( ... ), $grouped );
	}

	/**
	 * Load the site defaults of these agents, in one query.
	 *
	 * @param list<string> $members Agent member keys.
	 * @return array<string,array<string,mixed>>|null
	 */
	public function agent_defaults( array $members ): ?array {
		if ( array() === $members || ! self::enabled() ) {
			return array();
		}
		$sql = "SELECT member, policy FROM %i WHERE scope_type = 'site' AND scope_id = '' AND member IN (" . implode( ', ', array_fill( 0, count( $members ), '%s' ) ) . ')';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are appended.
		$rows = $this->db->get_results( $this->db->prepare( $sql, $this->table_name(), ...$members ), ARRAY_A );
		return '' !== $this->db->last_error ? null : self::decode_members( $rows ?? array() );
	}

	/**
	 * @param list<array<mixed>> $rows Stored member rows.
	 * @return array<string,array<string,mixed>>|null
	 */
	private static function decode_members( array $rows ): ?array {
		$members = array();
		foreach ( $rows as $row ) {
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
	 * @param array<string,array<int|string,array<string,array<string,mixed>>|null>>|null $rosters Preloaded local rosters by scope type and ID.
	 * @param bool $direct Whether this is a fixed direct channel, which does not use agent defaults.
	 * @return list<array{member:string,policy?:array<string,mixed>,policy_source?:array<string,string>}>|null Null on read failure.
	 */
	public function resolve( array $scopes, string $starter = '', ?array &$roster_scope = null, ?array $rosters = null, bool $direct = false ): ?array {
		$channel  = array();
		$thread   = array();
		$layers   = array();
		$channels = array_keys( array_column( $scopes, 'type' ), 'channel', true );
		foreach ( $scopes as $index => $scope ) {
			if ( ! self::valid_scope( $scope['type'], $scope['id'] ) ) {
				continue;
			}
			$local = null === $rosters ? $this->local_members( $scope['type'], $scope['id'] ) : ( $rosters[ $scope['type'] ][ $scope['id'] ] ?? null );
			if ( null === $local ) {
				return null;
			}
			if ( array() === $local ) {
				continue;
			}
			$roster_scope ??= $scope;
			$source         = count( $channels ) > 1 && $channels[0] === $index ? 'thread' : $scope['type'];
			$layers[]       = array( $source, $local );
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

		$defaults = $direct ? array() : $this->agent_defaults( array_values( array_filter( $roster, static fn ( string $member ): bool => $starter !== $member && str_starts_with( $member, 'agent:' ) ) ) );
		if ( null === $defaults ) {
			return null;
		}
		$site_policy = self::site_policy();
		$members     = array();
		foreach ( $roster as $member ) {
			$entry = array( 'member' => $member );
			if ( str_starts_with( $member, 'agent:' ) ) {
				$policy  = array();
				$sources = array();
				foreach ( $layers as list( $source, $local ) ) {
					$fields   = $local[ $member ] ?? array();
					$policy  += $fields;
					$sources += array_fill_keys( array_keys( $fields ), $source );
				}
				if ( $starter === $member ) {
					$policy  += array( 'respond' => 'always' );
					$sources += array( 'respond' => 'starter' );
				}
				$site_default           = $defaults[ $member ] ?? array();
				$entry['policy']        = WP_Agent_Response_Policy::with_defaults( $policy + $site_default + $site_policy );
				$entry['policy_source'] = $sources + array_fill_keys( array_keys( $site_default ), 'site' )
					+ array_fill_keys( array_keys( $site_policy ), 'site_policy' ) + array_fill_keys( array_keys( $entry['policy'] ), 'builtin' );
			}
			$members[] = $entry;
		}
		return $members;
	}

	/**
	 * Resolve where bots answer in a native channel's main conversation.
	 *
	 * @param array<string,mixed> $channel Channel row.
	 * @param array<string,mixed>|null $parent_channel Parent channel row, if any.
	 */
	public static function channel_threads( array $channel, ?array $parent_channel ): ?string {
		if ( '' !== $channel['connector'] ) {
			return null;
		}
		foreach ( array( $channel['threads'] ?? null, $parent_channel['threads'] ?? null, get_option( self::DEFAULT_THREADS_OPTION ) ) as $mode ) {
			if ( in_array( $mode, WP_Agent_Channel_Store::THREAD_MODES, true ) ) {
				return $mode;
			}
		}
		return 'none';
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
