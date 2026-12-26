<?php
/**
 * WP_Agent_Table_Access_Store implementation.
 *
 * @package AgentsAPI
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Agents API owns this table, and every query is prepared where it is built.

if ( ! class_exists( 'WP_Agent_Table_Access_Store' ) ) {
	/**
	 * Default access store: one per-site table of grants keyed by agent slug.
	 *
	 * Each grant belongs to one user or one audience, in one workspace or in none.
	 * Lookups match the workspace exactly. The table is created by the first grant.
	 */
	final class WP_Agent_Table_Access_Store implements WP_Agent_Access_Store, WP_Agent_Principal_Access_Store {

		public const TABLE_SUFFIX          = 'agents_api_access_grants';
		public const SCHEMA_VERSION        = '1';
		public const SCHEMA_VERSION_OPTION = 'agents_api_access_grants_schema_version';

		/**
		 * Database connection.
		 *
		 * @var wpdb
		 */
		private wpdb $db;

		/**
		 * Use the site's database unless another is given.
		 *
		 * @param wpdb|null $database Database connection.
		 */
		public function __construct( ?wpdb $database = null ) {
			/**
			 * WordPress database.
			 *
			 * @var wpdb $wpdb
			 */
			global $wpdb;
			$this->db = $database ?? $wpdb;
		}

		/** Table name on this site. */
		public function table_name(): string {
			return $this->db->prefix . self::TABLE_SUFFIX;
		}

		/**
		 * Create a grant, or replace the one this principal has for the agent and workspace.
		 *
		 * @param WP_Agent_Access_Grant $grant Grant for one user or one audience.
		 * @throws InvalidArgumentException When the grant cannot be stored as given.
		 * @throws RuntimeException When the grant was not saved.
		 */
		public function grant_access( WP_Agent_Access_Grant $grant ): WP_Agent_Access_Grant {
			$audience_id = $grant->audience_id ?? '';
			if ( $grant->user_id > 0 && '' !== $audience_id ) {
				throw new InvalidArgumentException( 'An access grant must name either a user or an audience, not both.' );
			}
			// MySQL may shorten a longer value, which would grant access to something else.
			if ( max( strlen( $grant->agent_id ), strlen( $audience_id ), strlen( $grant->workspace_id ?? '' ) ) > 191 ) {
				throw new InvalidArgumentException( 'Agent, audience and workspace identifiers can be at most 191 bytes long.' );
			}
			$granted_at = new DateTimeImmutable( $grant->granted_at ?? 'now', new DateTimeZone( 'UTC' ) );
			if ( self::SCHEMA_VERSION !== get_option( self::SCHEMA_VERSION_OPTION ) && ! $this->install_schema() ) {
				throw new RuntimeException( 'The agent access table could not be created.' );
			}

			$this->write(
				$this->db->prepare(
					'INSERT INTO %i (agent_id, user_id, audience_id, workspace_id, role, granted_by, granted_at, metadata) VALUES (%s, %d, %s, %s, %s, %d, %s, %s) ON DUPLICATE KEY UPDATE role = VALUES(role), granted_by = VALUES(granted_by), granted_at = VALUES(granted_at), metadata = VALUES(metadata)',
					$this->table_name(),
					$grant->agent_id,
					$grant->user_id,
					$audience_id,
					$grant->workspace_id ?? '',
					$grant->role,
					$grant->granted_by_user_id ?? 0,
					$granted_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
					(string) wp_json_encode( $grant->metadata )
				)
			);
			$saved = $this->find( $grant->agent_id, $grant->user_id, $audience_id, $grant->workspace_id );
			if ( null === $saved ) {
				throw new RuntimeException( 'The agent access grant was not saved.' );
			}
			return $saved;
		}

		/**
		 * Revoke a user's grant.
		 *
		 * @param string      $agent_id     Agent slug.
		 * @param int         $user_id      User ID.
		 * @param string|null $workspace_id Workspace the grant is for.
		 * @return bool Whether there was a grant to revoke.
		 * @throws RuntimeException When the database refused the change.
		 */
		public function revoke_access( string $agent_id, int $user_id, ?string $workspace_id = null ): bool {
			return $this->revoke( $agent_id, $user_id, '', $workspace_id );
		}

		/**
		 * Revoke an audience's grant.
		 *
		 * @param string      $agent_id     Agent slug.
		 * @param string      $audience_id  Audience, such as `audience:public`.
		 * @param string|null $workspace_id Workspace the grant is for.
		 * @return bool Whether there was a grant to revoke.
		 * @throws RuntimeException When the database refused the change.
		 */
		public function revoke_audience_access( string $agent_id, string $audience_id, ?string $workspace_id = null ): bool {
			return $this->revoke( $agent_id, 0, $audience_id, $workspace_id );
		}

		/**
		 * Fetch a user's grant. A database error reads as no grant.
		 *
		 * @param string      $agent_id     Agent slug.
		 * @param int         $user_id      User ID.
		 * @param string|null $workspace_id Workspace the grant is for.
		 */
		public function get_access( string $agent_id, int $user_id, ?string $workspace_id = null ): ?WP_Agent_Access_Grant {
			return $this->find( $agent_id, $user_id, '', $workspace_id );
		}

		/**
		 * Fetch the grant of a principal's audience, or of its user when it has none.
		 *
		 * @param string                                    $agent_id     Agent slug.
		 * @param AgentsAPI\AI\WP_Agent_Execution_Principal $principal    Principal.
		 * @param string|null                               $workspace_id Workspace the grant is for.
		 */
		public function get_access_for_principal( string $agent_id, AgentsAPI\AI\WP_Agent_Execution_Principal $principal, ?string $workspace_id = null ): ?WP_Agent_Access_Grant {
			return null === $principal->audience_id
				? $this->find( $agent_id, $principal->acting_user_id, '', $workspace_id )
				: $this->find( $agent_id, 0, $principal->audience_id, $workspace_id );
		}

		/**
		 * List the agents a user can access.
		 *
		 * @param int         $user_id      User ID.
		 * @param string|null $minimum_role Lowest role to include.
		 * @param string|null $workspace_id Workspace the grants are for.
		 * @return string[]
		 */
		public function get_agent_ids_for_user( int $user_id, ?string $minimum_role = null, ?string $workspace_id = null ): array {
			return $this->agent_ids( $user_id, '', $minimum_role, $workspace_id );
		}

		/**
		 * List the agents a principal's audience can access, or its user when it has none.
		 *
		 * @param AgentsAPI\AI\WP_Agent_Execution_Principal $principal    Principal.
		 * @param string|null                               $minimum_role Lowest role to include.
		 * @param string|null                               $workspace_id Workspace the grants are for.
		 * @return string[]
		 */
		public function get_agent_ids_for_principal( AgentsAPI\AI\WP_Agent_Execution_Principal $principal, ?string $minimum_role = null, ?string $workspace_id = null ): array {
			return null === $principal->audience_id
				? $this->agent_ids( $principal->acting_user_id, '', $minimum_role, $workspace_id )
				: $this->agent_ids( 0, $principal->audience_id, $minimum_role, $workspace_id );
		}

		/**
		 * List users' grants for an agent, oldest first.
		 *
		 * @param string      $agent_id     Agent slug.
		 * @param string|null $workspace_id Workspace the grants are for.
		 * @return WP_Agent_Access_Grant[]
		 * @throws RuntimeException When the grants could not be read.
		 */
		public function get_users_for_agent( string $agent_id, ?string $workspace_id = null ): array {
			return $this->read( $this->db->prepare( 'SELECT * FROM %i WHERE agent_id = %s AND workspace_id = %s AND user_id > 0 ORDER BY id', $this->table_name(), $agent_id, $workspace_id ?? '' ) );
		}

		/**
		 * List audiences' grants for an agent, oldest first.
		 *
		 * @param string      $agent_id     Agent slug.
		 * @param string|null $workspace_id Workspace the grants are for.
		 * @return WP_Agent_Access_Grant[]
		 * @throws RuntimeException When the grants could not be read.
		 */
		public function get_audiences_for_agent( string $agent_id, ?string $workspace_id = null ): array {
			return $this->read( $this->db->prepare( 'SELECT * FROM %i WHERE agent_id = %s AND workspace_id = %s AND user_id = 0 ORDER BY id', $this->table_name(), $agent_id, $workspace_id ?? '' ) );
		}

		/**
		 * Delete a user's grants on this site, in every workspace.
		 *
		 * @param int $user_id User who was deleted or removed from the site.
		 */
		public function delete_user_grants( int $user_id ): void {
			if ( $this->installed() ) {
				$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE user_id = %d', $this->table_name(), $user_id ) );
			}
		}

		/**
		 * Delete a user's grants on every site of the network. This includes sites
		 * they were never a member of, which WordPress doesn't remove them from.
		 *
		 * @param int $user_id User being deleted from the network.
		 */
		public function delete_user_grants_on_network( int $user_id ): void {
			$tables  = $this->db->get_col( (string) $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $this->db->base_prefix ) . '%' . $this->db->esc_like( self::TABLE_SUFFIX ) ) );
			$pattern = '/^' . preg_quote( $this->db->base_prefix, '/' ) . '(\d+_)?' . self::TABLE_SUFFIX . '$/';
			foreach ( $tables as $table ) {
				// Another WordPress install in the same database can share the start of the prefix.
				if ( is_string( $table ) && 1 === preg_match( $pattern, $table ) ) {
					$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE user_id = %d', $table, $user_id ) );
				}
			}
		}

		/** Whether a grant was ever stored on this site. */
		private function installed(): bool {
			return false !== get_option( self::SCHEMA_VERSION_OPTION );
		}

		/** Create or update the table. */
		private function install_schema(): bool {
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
 agent_id varchar(191) BINARY NOT NULL,
 user_id bigint(20) unsigned NOT NULL DEFAULT 0,
 audience_id varchar(191) BINARY NOT NULL DEFAULT '',
 workspace_id varchar(191) BINARY NOT NULL DEFAULT '',
 role varchar(20) NOT NULL,
 granted_by bigint(20) unsigned NOT NULL DEFAULT 0,
 granted_at datetime NOT NULL,
 metadata longtext NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY agent_principal (agent_id,user_id,audience_id,workspace_id),
 KEY user_id (user_id),
 KEY audience_id (audience_id)
) {$collate};"
			);
			if ( $table !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) ) ) {
				return false;
			}
			update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, true );
			return true;
		}

		/**
		 * Fetch one principal's grant. A database error reads as no grant.
		 *
		 * @param string      $agent_id     Agent slug.
		 * @param int         $user_id      User ID, or 0 for an audience.
		 * @param string      $audience_id  Audience, or '' for a user.
		 * @param string|null $workspace_id Workspace the grant is for.
		 */
		private function find( string $agent_id, int $user_id, string $audience_id, ?string $workspace_id ): ?WP_Agent_Access_Grant {
			try {
				return $this->read( $this->db->prepare( 'SELECT * FROM %i WHERE agent_id = %s AND user_id = %d AND audience_id = %s AND workspace_id = %s', $this->table_name(), $agent_id, $user_id, $audience_id, $workspace_id ?? '' ) )[0] ?? null;
			} catch ( RuntimeException $error ) {
				return null;
			}
		}

		/**
		 * List the agents one principal can access. A database error reads as none.
		 *
		 * @param int         $user_id      User ID, or 0 for an audience.
		 * @param string      $audience_id  Audience, or '' for a user.
		 * @param string|null $minimum_role Lowest role to include.
		 * @param string|null $workspace_id Workspace the grants are for.
		 * @return string[]
		 */
		private function agent_ids( int $user_id, string $audience_id, ?string $minimum_role, ?string $workspace_id ): array {
			try {
				$grants = $this->read( $this->db->prepare( 'SELECT * FROM %i WHERE user_id = %d AND audience_id = %s AND workspace_id = %s ORDER BY id', $this->table_name(), $user_id, $audience_id, $workspace_id ?? '' ) );
			} catch ( RuntimeException $error ) {
				return array();
			}
			$agent_ids = array();
			foreach ( $grants as $grant ) {
				if ( null === $minimum_role || $grant->role_meets( $minimum_role ) ) {
					$agent_ids[] = $grant->agent_id;
				}
			}
			return $agent_ids;
		}

		/**
		 * Delete one principal's grant.
		 *
		 * @param string      $agent_id     Agent slug.
		 * @param int         $user_id      User ID, or 0 for an audience.
		 * @param string      $audience_id  Audience, or '' for a user.
		 * @param string|null $workspace_id Workspace the grant is for.
		 */
		private function revoke( string $agent_id, int $user_id, string $audience_id, ?string $workspace_id ): bool {
			return $this->installed()
				&& $this->write( $this->db->prepare( 'DELETE FROM %i WHERE agent_id = %s AND user_id = %d AND audience_id = %s AND workspace_id = %s', $this->table_name(), $agent_id, $user_id, $audience_id, $workspace_id ?? '' ) ) > 0;
		}

		/**
		 * Run a write and return how many rows it changed.
		 *
		 * @param string|null $query Prepared query.
		 * @throws RuntimeException When the write failed.
		 */
		private function write( ?string $query ): int {
			$changed = null === $query ? false : $this->db->query( $query );
			if ( false === $changed ) {
				throw new RuntimeException( 'The agent access change was not saved.' );
			}
			return (int) $changed;
		}

		/**
		 * Read grants. Without a table there are none.
		 *
		 * @param string|null $query Prepared query.
		 * @return list<WP_Agent_Access_Grant>
		 * @throws RuntimeException When the read failed.
		 */
		private function read( ?string $query ): array {
			if ( ! $this->installed() ) {
				return array();
			}
			$rows = null === $query ? null : $this->db->get_results( $query, ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
				throw new RuntimeException( 'Agent access grants could not be read.' );
			}

			$grants = array();
			foreach ( $rows as $row ) {
				$grants[] = WP_Agent_Access_Grant::from_array(
					array(
						'grant_id'           => $row['id'] ?? null,
						'agent_id'           => $row['agent_id'] ?? '',
						'user_id'            => $row['user_id'] ?? 0,
						'role'               => $row['role'] ?? '',
						'workspace_id'       => '' === ( $row['workspace_id'] ?? '' ) ? null : $row['workspace_id'],
						'granted_by_user_id' => empty( $row['granted_by'] ) ? null : $row['granted_by'],
						'granted_at'         => $row['granted_at'] ?? null,
						'metadata'           => is_string( $row['metadata'] ?? null ) ? json_decode( $row['metadata'], true ) : array(),
						'audience_id'        => '' === ( $row['audience_id'] ?? '' ) ? null : $row['audience_id'],
					)
				);
			}
			return $grants;
		}
	}
}
