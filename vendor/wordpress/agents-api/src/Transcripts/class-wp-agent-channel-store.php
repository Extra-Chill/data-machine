<?php
/**
 * Per-site conversation channel and participant storage.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

/** Direct SQL is used because these tables are owned by Agents API. */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
final class WP_Agent_Channel_Store {
	public const TABLE_SUFFIX              = 'agents_api_channels';
	public const PARTICIPANTS_TABLE_SUFFIX = 'agents_api_channel_participants';
	public const SCHEMA_VERSION            = '7';
	public const THREAD_MODES              = array( 'per-message', 'none', 'existing-only' );
	public const VISIBILITY_MEMBERS        = 'members';
	public const VISIBILITY_SITE           = 'site';
	public const SCHEMA_VERSION_OPTION     = 'agents_api_channels_schema_version';

	public const DIRECT_PREFIX = 'native-direct:';

	/** Allow room in a 64 KB event for both the parent and channel text after JSON escaping. */
	public const INSTRUCTIONS_MAX_LENGTH = 2048;

	private \wpdb $db;

	public function __construct( ?\wpdb $database = null ) {
		/** @var \wpdb $wpdb */
		global $wpdb;
		$this->db = $database ?? $wpdb;
	}

	public function table_name(): string {
		return $this->db->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Create a native channel on behalf of a person, who can then manage it.
	 *
	 * @param string   $name       Display name.
	 * @param string   $kind       Channel kind.
	 * @param int|null $parent_id  Native parent channel ID.
	 * @param string   $visibility VISIBILITY_MEMBERS or VISIBILITY_SITE.
	 * @param int      $created_by WordPress user ID of the creator.
	 * @param string|null $threads Bot reply mode, or null to inherit.
	 * @return array<string,mixed>|null
	 */
	public function create_native_channel( string $name, string $kind, ?int $parent_id, string $visibility, int $created_by, ?string $threads = null ): ?array {
		if ( null === $parent_id ) {
			$channel = $this->upsert_channel( '', '', $name, $kind );
		} else {
			// Serialize child creation with deletion of the parent.
			if ( false === $this->db->query( 'START TRANSACTION' ) ) {
				return null;
			}
			$committed = false;
			try {
				$channel   = $this->lock_channel( $parent_id ) ? $this->upsert_channel( '', '', $name, $kind, $parent_id ) : null;
				$committed = null !== $channel && false !== $this->db->query( 'COMMIT' );
			} finally {
				if ( ! $committed ) {
					$this->db->query( 'ROLLBACK' );
				}
			}
			if ( ! $committed ) {
				return null;
			}
		}
		if ( null === $channel ) {
			return null;
		}
		$id       = agents_conversation_sessions_int_value( $channel['id'] );
		$prepared = $this->db->prepare( 'UPDATE %i SET created_by = %d WHERE id = %d', $this->table_name(), $created_by, $id );
		if ( null === $prepared || false === $this->db->query( $prepared ) || ( self::VISIBILITY_MEMBERS !== $visibility && ! $this->set_visibility( $id, $visibility ) ) || ( null !== $threads && ! $this->set_threads( $id, $threads ) ) ) {
			return null;
		}
		return $this->get_channel( $id );
	}

	/**
	 * Open the same channel from either side and repair a partially written roster.
	 *
	 * @return array<string,mixed>|null
	 */
	public function open_direct_channel( string $first, string $second ): ?array {
		if ( $first === $second || ! WP_Agent_Response_Policy::is_member( $first ) || ! WP_Agent_Response_Policy::is_member( $second ) ) {
			return null;
		}
		$pair = array( $first, $second );
		sort( $pair, SORT_STRING );
		// The digest fits the existing unique key even for the longest agent slug.
		$external = self::DIRECT_PREFIX . hash( 'sha256', implode( '|', $pair ) );
		$members  = new WP_Agent_Conversation_Member_Store( $this->db );
		if ( ! $members->maybe_install_schema() ) {
			return null;
		}
		$channel = $this->upsert_channel( '', $external, kind: 'direct', metadata: array( 'direct_pair' => $pair ), only_create: true );
		if ( null === $channel || self::direct_pair( $channel ) !== $pair ) {
			return null;
		}
		foreach ( $pair as $member ) {
			$policy = str_starts_with( $member, 'agent:' ) ? array( 'respond' => 'always' ) : array();
			if ( ! $members->update( 'channel', agents_conversation_sessions_string_value( $channel['id'] ), $member, $policy ) ) {
				return null;
			}
		}
		return $channel;
	}

	/**
	 * The fixed pair lives on the channel so it survives a deleted member's roster cleanup.
	 *
	 * @param array<string,mixed>|null $channel Channel row.
	 * @return list<string>
	 */
	public static function direct_pair( ?array $channel ): array {
		if ( '' !== ( $channel['connector'] ?? null ) || 'direct' !== ( $channel['kind'] ?? null ) || ! str_starts_with( agents_conversation_sessions_string_value( $channel['external_id'] ?? '' ), self::DIRECT_PREFIX ) ) {
			return array();
		}
		$metadata = agents_conversation_sessions_array_value( $channel['metadata'] ?? null );
		$pair     = $metadata['direct_pair'] ?? null;
		return is_array( $pair ) && array_is_list( $pair ) && 2 === count( $pair ) && is_string( $pair[0] ) && is_string( $pair[1] ) ? $pair : array();
	}

	/**
	 * Set who can read a native channel. Bridged channels keep their platform's access.
	 *
	 * @param int    $id         Channel ID.
	 * @param string $visibility VISIBILITY_MEMBERS or VISIBILITY_SITE.
	 */
	public function set_visibility( int $id, string $visibility ): bool {
		if ( ! in_array( $visibility, array( self::VISIBILITY_MEMBERS, self::VISIBILITY_SITE ), true ) ) {
			return false;
		}
		$prepared = $this->db->prepare( "UPDATE %i SET visibility = %s, updated_gmt = %s WHERE id = %d AND connector = ''", $this->table_name(), $visibility, gmdate( 'Y-m-d H:i:s' ), $id );
		$updated  = null === $prepared ? false : $this->db->query( $prepared );
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Rename a native channel. Bridged channels take their name from their platform.
	 *
	 * @param int    $id   Channel ID.
	 * @param string $name Display name.
	 */
	public function set_name( int $id, string $name ): bool {
		$prepared = $this->db->prepare( "UPDATE %i SET name = %s, updated_gmt = %s WHERE id = %d AND connector = ''", $this->table_name(), $name, gmdate( 'Y-m-d H:i:s' ), $id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $prepared && false !== $this->db->query( $prepared );
	}

	/**
	 * Set the site a channel is about. It gives nobody access to that site.
	 *
	 * @param int    $id       Channel ID.
	 * @param string $site_url Site URL, or empty for none.
	 */
	public function set_site_url( int $id, string $site_url ): bool {
		$prepared = $this->db->prepare( 'UPDATE %i SET site_url = %s, updated_gmt = %s WHERE id = %d', $this->table_name(), $site_url, gmdate( 'Y-m-d H:i:s' ), $id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $prepared && false !== $this->db->query( $prepared );
	}

	/** Set this site's instructions for a channel, or clear them with an empty string. */
	public function set_instructions( int $id, string $instructions ): bool {
		$prepared = $this->db->prepare( 'UPDATE %i SET instructions = %s, updated_gmt = %s WHERE id = %d', $this->table_name(), $instructions, gmdate( 'Y-m-d H:i:s' ), $id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $prepared && false !== $this->db->query( $prepared );
	}

	/** @return list<int> Native channels every site user can read. */
	public function site_channel_ids(): array {
		return array_values( array_map( __NAMESPACE__ . '\\agents_conversation_sessions_int_value', $this->db->get_col( $this->db->prepare( "SELECT id FROM %i WHERE connector = '' AND visibility = %s", $this->table_name(), self::VISIBILITY_SITE ) ) ) );
	}

	/**
	 * @param list<int> $ids Parent channel IDs.
	 * @return list<int> Direct child channel IDs.
	 */
	public function child_channel_ids( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		$sql = 'SELECT id FROM %i WHERE parent_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are appended.
		return array_values( array_map( __NAMESPACE__ . '\\agents_conversation_sessions_int_value', $this->db->get_col( $this->db->prepare( $sql, $this->table_name(), ...$ids ) ) ) );
	}

	/** Lock an existing channel until the caller's transaction ends. */
	public function lock_channel( int $id ): bool {
		if ( ! defined( 'DB_ENGINE' ) || 'sqlite' !== DB_ENGINE ) {
			return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $this->table_name(), $id ) );
		}
		$lock = $this->db->prepare( 'UPDATE %i SET updated_gmt = updated_gmt WHERE id = %d', $this->table_name(), $id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $lock && false !== $this->db->query( $lock )
			&& null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE id = %d', $this->table_name(), $id ) );
	}

	/** Return null on a read error. */
	public function has_children( int $id ): ?bool {
		$child = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE parent_id = %d LIMIT 1', $this->table_name(), $id ) );
		return '' === $this->db->last_error ? null !== $child : null;
	}

	/** Remove a native channel and its participants under the caller's lock. */
	public function delete_native_channel( int $id ): bool {
		$participants = $this->db->prepare( 'DELETE FROM %i WHERE channel_id = %d', $this->participants_table_name(), $id );
		$channel      = $this->db->prepare( "DELETE FROM %i WHERE id = %d AND connector = ''", $this->table_name(), $id );
		if ( null === $participants || null === $channel ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both queries are prepared above.
		return false !== $this->db->query( $participants ) && 1 === $this->db->query( $channel );
	}

	/** @return list<int> Recorded channel IDs an agent can search, before transcript checks. */
	public function channel_ids( ?string $agent_slug = null ): array {
		$sql  = 'SELECT c.id FROM %i c';
		$args = array( $this->table_name() );
		if ( null !== $agent_slug ) {
			$args[] = self::DIRECT_PREFIX . '%';
			$sql   .= ' WHERE (NOT ' . self::DIRECT_SQL . ' OR ' . $this->agent_direct_access_sql( $agent_slug, $args ) . ')';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Static query fragments only.
		return array_values( array_map( __NAMESPACE__ . '\\agents_conversation_sessions_int_value', $this->db->get_col( $this->db->prepare( $sql, ...$args ) ) ) );
	}

	private const DIRECT_SQL = "(c.connector = '' AND c.kind = 'direct' AND c.external_id LIKE %s)";

	/**
	 * @param list<mixed> $args Prepared query arguments.
	 * @return literal-string
	 */
	private function agent_direct_access_sql( string $slug, array &$args ): string {
		if ( WP_Agent_Conversation_Member_Store::SCHEMA_VERSION !== get_option( WP_Agent_Conversation_Member_Store::SCHEMA_VERSION_OPTION ) ) {
			return '1 = 0';
		}
		array_push( $args, ( new WP_Agent_Conversation_Member_Store( $this->db ) )->table_name(), 'agent:' . $slug );
		return "EXISTS (SELECT 1 FROM %i m WHERE m.scope_type = 'channel' AND m.scope_id = CAST(c.id AS CHAR) AND HEX(m.member) = HEX(%s))";
	}

	/**
	 * @param list<int> $ids Authorized channel IDs to filter.
	 * @return array<int,true> Matching IDs keyed for lookup.
	 */
	public function channel_ids_for_connector( array $ids, string $connector ): array {
		if ( array() === $ids ) {
			return array();
		}
		$sql = 'SELECT id FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND HEX(connector) = HEX(%s)';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are appended.
		$matches = $this->db->get_col( $this->db->prepare( $sql, ...array_merge( array( $this->table_name() ), $ids, array( $connector ) ) ) );
		return array_fill_keys( array_map( __NAMESPACE__ . '\\agents_conversation_sessions_int_value', $matches ), true );
	}

	/**
	 * Prime a display cache for a bounded page of hits, including misses.
	 *
	 * @param list<int> $ids Channel IDs on the page.
	 * @return array<int,array<string,mixed>|null>
	 */
	public function channel_rows_with_parents( array $ids ): array {
		$rows    = $this->channel_rows( $ids );
		$parents = array();
		foreach ( $rows as $row ) {
			$parent_id = agents_conversation_sessions_int_value( $row['parent_id'] ?? 0 );
			if ( $parent_id > 0 && ! array_key_exists( $parent_id, $rows ) ) {
				$parents[] = $parent_id;
			}
		}
		return $rows + $this->channel_rows( $parents );
	}

	/**
	 * @param list<int> $ids Channel IDs.
	 * @return array<int,array<string,mixed>|null>
	 */
	private function channel_rows( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		$rows = array_fill_keys( $ids, null );
		$sql  = 'SELECT id, connector, external_id, name, kind, parent_id, main_session_id, threads, visibility, metadata FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $rows ), '%d' ) ) . ')';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are appended.
		foreach ( $this->db->get_results( $this->db->prepare( $sql, $this->table_name(), ...array_keys( $rows ) ), ARRAY_A ) ?? array() as $row ) {
			$row['metadata'] = json_decode( agents_conversation_sessions_string_value( $row['metadata'] ), true );
			$rows[ agents_conversation_sessions_int_value( $row['id'] ) ] = agents_conversation_sessions_array_value( $row );
		}
		return $rows;
	}

	public function participants_table_name(): string {
		return $this->db->prefix . self::PARTICIPANTS_TABLE_SUFFIX;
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

		$table        = $this->table_name();
		$participants = $this->participants_table_name();
		$collate      = $this->db->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 connector varchar(64) BINARY NOT NULL DEFAULT '',
 external_id varchar(191) BINARY NOT NULL DEFAULT '',
 parent_id bigint(20) unsigned DEFAULT NULL,
 main_session_id varchar(191) DEFAULT NULL,
 threads varchar(13) NOT NULL DEFAULT '',
 kind varchar(20) NOT NULL DEFAULT 'channel',
 visibility varchar(10) NOT NULL DEFAULT 'members',
 created_by bigint(20) unsigned NOT NULL DEFAULT 0,
 name varchar(255) NOT NULL DEFAULT '',
 site_url varchar(255) NOT NULL DEFAULT '',
 instructions text NULL,
 metadata longtext NOT NULL,
 created_gmt datetime NOT NULL,
 updated_gmt datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY connector_external (connector,external_id),
 KEY connector_visibility (connector,visibility)
) {$collate};"
		);
		dbDelta(
			"CREATE TABLE {$participants} (
 channel_id bigint(20) unsigned NOT NULL,
 external_user_id varchar(191) BINARY NOT NULL,
 display_name varchar(255) NOT NULL DEFAULT '',
 is_bot tinyint(1) NOT NULL DEFAULT 0,
 last_seen_gmt datetime NOT NULL,
 UNIQUE KEY channel_user (channel_id,external_user_id),
 KEY external_user (external_user_id)
) {$collate};"
		);
		foreach ( array( $table, $participants ) as $name ) {
			if ( $name !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $name ) ) ) ) {
				return false;
			}
		}
		foreach ( array( 'main_session_id', 'threads', 'instructions' ) as $column ) {
			if ( ! $this->db->get_results( $this->db->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ), ARRAY_A ) ) {
				return false;
			}
		}
		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, true );
		return true;
	}

	/**
	 * Upsert a mirrored channel. A blank native external ID creates a new
	 * channel with a generated native UUID, keeping the same unique key.
	 *
	 * @param string              $connector   Connector slug, or empty for native.
	 * @param string              $external_id Connector channel identifier.
	 * @param string              $name        Display name.
	 * @param string              $kind        Channel kind.
	 * @param int|null            $parent_id   Local parent channel ID.
	 * @param array<string,mixed> $metadata    Channel metadata.
	 * @param bool                $only_create Leave an existing row untouched (for bare parents).
	 * @return array<string,mixed>|null
	 */
	public function upsert_channel( string $connector, string $external_id, string $name = '', string $kind = 'channel', ?int $parent_id = null, array $metadata = array(), bool $only_create = false ): ?array {
		if ( '' === $connector && '' === $external_id ) {
			$external_id = 'native:' . wp_generate_uuid4();
		}
		$json = wp_json_encode( (object) $metadata );
		if ( '' === $external_id || trim( $external_id ) !== $external_id || trim( $connector ) !== $connector || ! is_string( $json ) || ! in_array( $kind, array( 'channel', 'direct' ), true ) ) {
			return null;
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		$sql = $only_create
			? 'INSERT INTO %i (connector, external_id, name, kind, parent_id, metadata, created_gmt, updated_gmt) VALUES (%s, %s, %s, %s, NULLIF(%d, 0), %s, %s, %s) ON DUPLICATE KEY UPDATE id = id'
			: "INSERT INTO %i (connector, external_id, name, kind, parent_id, metadata, created_gmt, updated_gmt) VALUES (%s, %s, %s, %s, NULLIF(%d, 0), %s, %s, %s) ON DUPLICATE KEY UPDATE
				name = CASE WHEN LENGTH(VALUES(name)) = 0 THEN name ELSE VALUES(name) END,
				kind = VALUES(kind),
				parent_id = COALESCE(VALUES(parent_id), parent_id),
				metadata = COALESCE(NULLIF(VALUES(metadata), '{}'), metadata),
				updated_gmt = VALUES(updated_gmt)";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both query variants are static.
		$prepared = $this->db->prepare( $sql, $this->table_name(), $connector, $external_id, $name, $kind, $parent_id ?? 0, $json, $now, $now );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		if ( null === $prepared || false === $this->db->query( $prepared ) ) {
			return null;
		}
		return $this->find_channel( $connector, $external_id );
	}

	/** Set where bots answer in a native channel, or null to inherit. */
	public function set_threads( int $id, ?string $threads ): bool {
		if ( null !== $threads && ! in_array( $threads, self::THREAD_MODES, true ) ) {
			return false;
		}
		$prepared = $this->db->prepare( "UPDATE %i SET threads = %s, updated_gmt = %s WHERE id = %d AND connector = ''", $this->table_name(), $threads ?? '', gmdate( 'Y-m-d H:i:s' ), $id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $prepared && false !== $this->db->query( $prepared );
	}

	/** Read the native channel's claim, including a claim whose session was deleted. */
	public function main_session_id( int $id ): ?string {
		return $this->db->get_var( $this->db->prepare( "SELECT main_session_id FROM %i WHERE id = %d AND connector = ''", $this->table_name(), $id ) );
	}

	/** Replace only the claim the caller observed. */
	public function claim_main_session( int $id, string $session_id, ?string $previous ): bool {
		$prepared = $this->db->prepare( "UPDATE %i SET main_session_id = %s WHERE id = %d AND connector = '' AND COALESCE(main_session_id, '') = %s", $this->table_name(), $session_id, $id, $previous ?? '' );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $prepared && 1 === $this->db->query( $prepared );
	}

	/** @return array<string,mixed>|null */
	public function get_channel( int $id ): ?array {
		$rows = $this->list_channels( array( $id ), 0, 1 );
		return $rows[0] ?? null;
	}

	/** @return array<string,mixed>|null */
	public function find_channel( string $connector, string $external_id ): ?array {
		$id = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE connector = %s AND external_id = %s', $this->table_name(), $connector, $external_id ) );
		return null === $id ? null : $this->get_channel( (int) $id );
	}

	/**
	 * @param list<int>|null $ids        Authorized channel IDs, or null for all.
	 * @param int           $cursor     Zero-based offset in activity order.
	 * @param int           $limit      Page size (internal callers may fetch one extra row).
	 * @param string|null   $agent_slug If set, require a session for this exact agent slug.
	 * @return list<array<string,mixed>>
	 */
	public function list_channels( ?array $ids = null, int $cursor = 0, int $limit = 50, ?string $agent_slug = null ): array {
		if ( array() === $ids ) {
			return array();
		}
		$sessions = $this->db->prefix . WP_Agent_Table_Conversation_Store::TABLE_SUFFIX;
		$query    = "SELECT c.*, ms.session_id AS live_main_session_id, CASE WHEN ms.message_count > 0 THEN ms.last_activity_gmt ELSE NULL END AS main_activity_gmt, (SELECT MAX(s.last_activity_gmt) FROM %i s WHERE s.owner_type = 'channel' AND s.owner_key = CAST(c.id AS CHAR)) AS last_activity_gmt FROM %i c LEFT JOIN %i ms ON ms.session_id = c.main_session_id AND ms.owner_type = 'channel' AND ms.owner_key = CAST(c.id AS CHAR)";
		$args     = array( $sessions, $this->table_name(), $sessions );
		$where    = array();
		if ( null !== $ids ) {
			$where[] = 'c.id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$args    = array_merge( $args, $ids );
		}
		if ( null !== $agent_slug ) {
			// Compare bytes as well to avoid collation aliases.
			$ordinary = "EXISTS (SELECT 1 FROM %i s WHERE s.owner_type = 'channel' AND s.owner_key = CAST(c.id AS CHAR) AND s.agent_slug = %s AND HEX(s.agent_slug) = HEX(%s))";
			$args[]   = self::DIRECT_PREFIX . '%';
			$direct   = $this->agent_direct_access_sql( $agent_slug, $args );
			$where[]  = '(CASE WHEN ' . self::DIRECT_SQL . " THEN {$direct} ELSE {$ordinary} END)";
			array_push( $args, $sessions, $agent_slug, $agent_slug );
		}
		if ( array() !== $where ) {
			$query .= ' WHERE ' . implode( ' AND ', $where );
		}
		$query .= ' ORDER BY last_activity_gmt DESC, c.id DESC LIMIT %d OFFSET %d';
		$args[] = max( 1, min( 101, $limit ) );
		$args[] = max( 0, $cursor );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are appended.
		$rows     = $this->db->get_results( $this->db->prepare( $query, ...$args ), ARRAY_A );
		$channels = array_map( self::channel_row( ... ), $rows ?? array() );
		$parents  = $this->channel_rows( array_values( array_unique( array_column( array_filter( $channels, static fn( array $channel ): bool => is_int( $channel['parent_id'] ) && '' === $channel['connector'] ), 'parent_id' ) ) ) );
		foreach ( $channels as &$channel ) {
			$channel['effective_threads'] = array() !== self::direct_pair( $channel ) ? 'none' : WP_Agent_Conversation_Member_Store::channel_threads( $channel, is_int( $channel['parent_id'] ) ? ( $parents[ $channel['parent_id'] ] ?? null ) : null );
		}
		return $channels;
	}

	/**
	 * @param array<mixed> $row Raw channel row.
	 * @return array<string,mixed>
	 */
	private static function channel_row( array $row ): array {
		$row['id']              = agents_conversation_sessions_int_value( $row['id'] );
		$row['parent_id']       = null === $row['parent_id'] ? null : agents_conversation_sessions_int_value( $row['parent_id'] );
		$row['created_by']      = agents_conversation_sessions_int_value( $row['created_by'] ?? 0 );
		$site_url               = agents_conversation_sessions_string_value( $row['site_url'] ?? '' );
		$row['site_url']        = '' === $site_url ? null : $site_url;
		$instructions           = agents_conversation_sessions_string_value( $row['instructions'] ?? '' );
		$row['instructions']    = '' === $instructions ? null : $instructions;
		$row['main_session_id'] = $row['live_main_session_id'];
		$row['direct_member']   = null;
		$row['threads']         = '' !== $row['connector'] || ! in_array( $row['threads'] ?? null, self::THREAD_MODES, true ) ? null : $row['threads'];
		unset( $row['live_main_session_id'] );
		$metadata        = json_decode( agents_conversation_sessions_string_value( $row['metadata'] ), true );
		$row['metadata'] = is_array( $metadata ) ? $metadata : array();
		return agents_conversation_sessions_array_value( $row );
	}

	/** Record the latest observation of a participant, including during backfill. */
	public function record_participant( int $channel_id, string $external_user_id, string $display_name = '', bool $is_bot = false, ?string $last_seen_gmt = null ): bool {
		if ( '' === $external_user_id || trim( $external_user_id ) !== $external_user_id ) {
			return false;
		}
		$prepared = $this->db->prepare(
				'INSERT INTO %i (channel_id, external_user_id, display_name, is_bot, last_seen_gmt) VALUES (%d, %s, %s, %d, %s) ON DUPLICATE KEY UPDATE display_name = CASE WHEN VALUES(last_seen_gmt) >= last_seen_gmt THEN VALUES(display_name) ELSE display_name END, is_bot = CASE WHEN VALUES(last_seen_gmt) >= last_seen_gmt THEN VALUES(is_bot) ELSE is_bot END, last_seen_gmt = GREATEST(last_seen_gmt, VALUES(last_seen_gmt))',
				$this->participants_table_name(),
				$channel_id,
				$external_user_id,
				$display_name,
				(int) $is_bot,
				$last_seen_gmt ?? gmdate( 'Y-m-d H:i:s' )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $prepared && false !== $this->db->query( $prepared );
	}

	/** Forget the native participant grant when a person leaves their channel. */
	public function delete_native_participant( int $channel_id, int $user_id ): bool {
		$query = $this->db->prepare( 'DELETE FROM %i WHERE channel_id = %d AND external_user_id = %s', $this->participants_table_name(), $channel_id, 'wp:' . $user_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return null !== $query && false !== $this->db->query( $query );
	}

	/** @param list<string> $external_user_ids Candidate participant IDs. */
	public function has_participant( int $channel_id, array $external_user_ids, bool $exclude_bots = true ): bool {
		if ( array() === $external_user_ids ) {
			return false;
		}
		$query = 'SELECT 1 FROM %i WHERE channel_id = %d AND external_user_id IN (' . implode( ', ', array_fill( 0, count( $external_user_ids ), '%s' ) ) . ') AND (%d = 0 OR is_bot = 0) LIMIT 1';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are interpolated.
		return '1' === (string) $this->db->get_var( $this->db->prepare( $query, ...array_merge( array( $this->participants_table_name(), $channel_id ), $external_user_ids, array( (int) $exclude_bots ) ) ) );
	}

	/**
	 * @param array<string,list<string>> $identities Linked IDs grouped by connector.
	 * @param list<int>|null $channel_ids Limit the lookup to these channels, when supplied.
	 * @return list<int>
	 */
	public function participant_channel_ids( array $identities, ?array $channel_ids = null ): array {
		if ( array() === $channel_ids ) {
			return array();
		}
		$ids = array();
		foreach ( $identities as $connector => $user_ids ) {
			if ( array() === $user_ids ) {
				continue;
			}
			$query = 'SELECT DISTINCT c.id FROM %i c INNER JOIN %i p ON c.id = p.channel_id WHERE c.connector = %s';
			$args  = array( $this->table_name(), $this->participants_table_name(), (string) $connector );
			if ( null === $channel_ids ) {
				$query .= ' AND NOT ' . self::DIRECT_SQL;
				$args[] = self::DIRECT_PREFIX . '%';
			}
			$query .= ' AND p.is_bot = 0 AND p.external_user_id IN (' . implode( ', ', array_fill( 0, count( $user_ids ), '%s' ) ) . ')';
			$args   = array_merge( $args, $user_ids );
			if ( null !== $channel_ids ) {
				$query .= ' AND c.id IN (' . implode( ', ', array_fill( 0, count( $channel_ids ), '%d' ) ) . ')';
				$args   = array_merge( $args, $channel_ids );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only static SQL and generated placeholders are interpolated.
			$rows = $this->db->get_col( $this->db->prepare( $query, ...$args ) );
			$ids  = array_merge( $ids, array_map( __NAMESPACE__ . '\\agents_conversation_sessions_int_value', $rows ) );
		}
		return array_values( $ids );
	}

	/**
	 * Forget that a person created or posted in this site's own channels. Creating
	 * one lets them read and manage it, and posting lets them read it.
	 *
	 * @param int $user_id User who was deleted or removed from the site.
	 */
	public function delete_user( int $user_id ): void {
		( new WP_Agent_Table_Conversation_Store( $this->db ) )->delete_user_follows( $user_id );
		if ( false !== get_option( self::SCHEMA_VERSION_OPTION ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
			$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE external_user_id = %s', $this->participants_table_name(), 'wp:' . $user_id ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
			$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET created_by = 0 WHERE created_by = %d', $this->table_name(), $user_id ) );
		}
	}

	/**
	 * Extract observed authors from a trusted message page.
	 *
	 * @param int         $channel_id Channel being recorded.
	 * @param list<mixed> $messages   Stored or newly appended messages.
	 */
	public function record_message_authors( int $channel_id, array $messages ): bool {
		foreach ( $messages as $message ) {
			$metadata = is_array( $message ) ? $message['metadata'] ?? null : null;
			$author   = is_array( $metadata ) ? $metadata['author_id'] ?? null : null;
			if ( ( ! is_string( $author ) && ! is_int( $author ) ) || '' === (string) $author || trim( (string) $author ) !== (string) $author ) {
				continue;
			}
			$created = is_string( $message['created_at'] ?? null ) ? strtotime( $message['created_at'], 0 ) : false;
			$name    = is_string( $metadata['author_display_name'] ?? null ) ? $metadata['author_display_name'] : '';
			if ( ! $this->record_participant( $channel_id, (string) $author, $name, ! empty( $metadata['author_is_bot'] ), false === $created ? null : gmdate( 'Y-m-d H:i:s', $created ) ) ) {
				return false;
			}
		}
		return true;
	}
}
