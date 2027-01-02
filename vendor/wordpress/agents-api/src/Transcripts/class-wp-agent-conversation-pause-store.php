<?php
/**
 * Per-site pauses: while one covers a conversation, no agent answers in it.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Agents API owns this table.
/** Stores at most one pause per session or channel. */
final class WP_Agent_Conversation_Pause_Store {
	public const TABLE_SUFFIX          = 'agents_api_conversation_pauses';
	public const SCHEMA_VERSION        = '1';
	public const SCHEMA_VERSION_OPTION = 'agents_api_conversation_pauses_schema_version';

	/**
	 * Database connection.
	 *
	 * @var \wpdb
	 */
	private \wpdb $db;

	/**
	 * Use this site's database unless given another.
	 *
	 * @param \wpdb|null $database Database connection.
	 */
	public function __construct( ?\wpdb $database = null ) {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$this->db = $database ?? $wpdb;
	}

	/** Site table name. */
	public function table_name(): string {
		return $this->db->prefix . self::TABLE_SUFFIX;
	}

	/** Create the table once. */
	public function maybe_install_schema(): bool {
		if ( self::SCHEMA_VERSION === get_option( self::SCHEMA_VERSION_OPTION ) ) {
			return true;
		}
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
 paused_by bigint(20) unsigned NOT NULL DEFAULT 0,
 paused_gmt datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY scope (scope_type,scope_id)
) {$collate};"
		);
		if ( $table !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) ) ) {
			return false;
		}
		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, true );
		return true;
	}

	/**
	 * Pause a scope. Pausing it again keeps the first pause.
	 *
	 * @param array{type:string,id:string} $scope   Session or channel.
	 * @param int                          $user_id Who paused it, or 0 when they have no account.
	 */
	public function pause( array $scope, int $user_id ): bool {
		return $this->write(
			$this->db->prepare(
				'INSERT INTO %i (scope_type, scope_id, paused_by, paused_gmt) VALUES (%s, %s, %d, %s) ON DUPLICATE KEY UPDATE paused_by = paused_by',
				$this->table_name(),
				$scope['type'],
				$scope['id'],
				$user_id,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}

	/**
	 * End the pause set on this exact scope.
	 *
	 * @param array{type:string,id:string} $scope Session or channel.
	 */
	public function resume( array $scope ): bool {
		return $this->write( $this->db->prepare( 'DELETE FROM %i WHERE scope_type = %s AND scope_id = %s', $this->table_name(), $scope['type'], $scope['id'] ) );
	}

	/**
	 * The most specific pause covering a conversation.
	 *
	 * @param list<array{type:string,id:string}> $scopes Most specific first, from WP_Agent_Conversation_Member_Store::scopes().
	 * @return array{scope:array{type:string,id:string},paused_by:int,paused_at:string}|false|null Null when nothing is paused, false when the store can't be read.
	 */
	public function resolve( array $scopes ): array|false|null {
		if ( ! WP_Agent_Conversation_Member_Store::enabled() ) {
			return null;
		}
		if ( ! $this->maybe_install_schema() ) {
			return false;
		}
		foreach ( $scopes as $scope ) {
			$rows = $this->db->get_results( $this->db->prepare( 'SELECT paused_by, paused_gmt FROM %i WHERE scope_type = %s AND scope_id = %s', $this->table_name(), $scope['type'], $scope['id'] ), ARRAY_A );
			if ( '' !== $this->db->last_error ) {
				return false;
			}
			$row = $rows[0] ?? null;
			if ( is_array( $row ) ) {
				return array(
					'scope'     => $scope,
					'paused_by' => agents_conversation_sessions_int_value( $row['paused_by'] ),
					'paused_at' => str_replace( ' ', 'T', agents_conversation_sessions_string_value( $row['paused_gmt'] ) ) . 'Z',
				);
			}
		}
		return null;
	}

	/**
	 * Read paused IDs for one batch of channel or session scopes.
	 *
	 * @param list<string> $ids Scope IDs.
	 * @return array<int|string,true>|false False on read failure.
	 */
	public function paused_ids( string $type, array $ids ): array|false {
		if ( array() === $ids || self::SCHEMA_VERSION !== get_option( self::SCHEMA_VERSION_OPTION ) ) {
			return array();
		}
		$sql = 'SELECT scope_id FROM %i WHERE scope_type = %s AND scope_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%s' ) ) . ')';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are appended.
		$paused = $this->db->get_col( $this->db->prepare( $sql, $this->table_name(), $type, ...$ids ) );
		return '' === $this->db->last_error ? array_fill_keys( array_map( __NAMESPACE__ . '\\agents_conversation_sessions_string_value', $paused ), true ) : false;
	}

	/**
	 * Run a write.
	 *
	 * @param string|null $query Prepared statement.
	 */
	private function write( ?string $query ): bool {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the callers.
		return null !== $query && false !== $this->db->query( $query );
	}
}
