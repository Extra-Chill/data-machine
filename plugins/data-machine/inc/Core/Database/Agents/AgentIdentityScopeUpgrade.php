<?php
/**
 * Upgrade edge for agents tables created before the identity scope schema.
 *
 * @package DataMachine\Core\Database\Agents
 */

namespace DataMachine\Core\Database\Agents;

use DataMachine\Core\Database\BaseRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Brings a legacy agents table to the identity scope shape.
 *
 * Releases before the identity scope schema keyed agents by a unique
 * `agent_slug` alone. dbDelta adds the scope columns to such a table but
 * cannot backfill them or drop the old unique index, so the legacy rows keep
 * an empty `instance_key_hash` that no scope lookup matches, and the old index
 * then rejects the replacement row materialization tries to insert.
 *
 * Schema convergence runs this after the tables are created. It is idempotent:
 * on a current table it reads the columns, the indexes and the rows with an
 * empty digest, and writes nothing.
 */
final class AgentIdentityScopeUpgrade {

	private const SCOPE_INDEX = 'agent_identity_scope_hash';

	private const SITE_INDEX = 'site_scope';

	private const DEFAULT_INSTANCE_KEY = 'default';

	/**
	 * Column definitions for a table dbDelta did not update.
	 *
	 * Agents::create_table() skips an existing table on SQLite. These are
	 * nullable because SQLite cannot add a NOT NULL column without a constant
	 * default to a table that has rows.
	 */
	private const COLUMNS = array(
		'instance_key'            => 'LONGTEXT NULL',
		'instance_key_hash'       => 'CHAR(64) NULL',
		'provisioning_token'      => "CHAR(64) NOT NULL DEFAULT ''",
		'provisioning_started_at' => 'DATETIME NULL DEFAULT NULL',
		'provisioned_at'          => 'DATETIME NULL DEFAULT NULL',
		'site_scope'              => 'BIGINT(20) UNSIGNED NULL DEFAULT NULL',
	);

	/**
	 * Unique keys that the identity scope index replaces.
	 */
	private const LEGACY_UNIQUE_KEYS = array(
		array( 'agent_slug' ),
		array( 'agent_slug', 'owner_id', 'instance_key' ),
	);

	/**
	 * Converge the network agents table on the identity scope shape.
	 *
	 * @throws \RuntimeException When a step fails or the table does not end in the expected shape.
	 */
	public static function run(): void {
		global $wpdb;

		$table = $wpdb->base_prefix . Agents::TABLE_NAME;
		if ( ! BaseRepository::database_table_exists( $table, $wpdb ) ) {
			return;
		}

		self::add_missing_columns( $wpdb, $table );
		self::backfill_legacy_rows( $wpdb, $table );

		$scope_columns = array( 'agent_slug', 'owner_id', 'instance_key_hash' );
		if ( ! self::has_unique_index( self::unique_indexes( $wpdb, $table ), $scope_columns ) ) {
			// Only reached for a table dbDelta did not update (SQLite).
			self::query( $wpdb, $wpdb->prepare( 'CREATE UNIQUE INDEX %i ON %i (agent_slug, owner_id, instance_key_hash)', self::SCOPE_INDEX, $table ), 'create the agent identity scope index' );
		}

		if ( ! self::has_index( $wpdb, $table, self::SITE_INDEX ) ) {
			// Schema validation requires it; dbDelta did not add it on SQLite.
			self::query( $wpdb, $wpdb->prepare( 'CREATE INDEX %i ON %i (site_scope)', self::SITE_INDEX, $table ), 'create the agent site scope index' );
		}

		// Drop the old uniqueness only once its replacement exists.
		foreach ( self::unique_indexes( $wpdb, $table ) as $name => $columns ) {
			if ( in_array( $columns, self::LEGACY_UNIQUE_KEYS, true ) ) {
				BaseRepository::drop_index( $table, $name, $wpdb );
			}
		}

		$indexes = self::unique_indexes( $wpdb, $table );
		if ( ! self::has_unique_index( $indexes, $scope_columns ) || self::has_unique_index( $indexes, array( 'agent_slug' ) ) ) {
			throw new \RuntimeException( 'The agents table did not reach the identity scope shape.' );
		}
	}

	private static function add_missing_columns( \wpdb $wpdb, string $table ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		$existing = array_map( static fn( array $row ): string => (string) ( $row['Field'] ?? $row['field'] ?? '' ), is_array( $rows ) ? $rows : array() );

		foreach ( array_diff_key( self::COLUMNS, array_flip( $existing ) ) as $column => $definition ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The definition is a private constant; the identifiers are prepared.
			self::query( $wpdb, $wpdb->prepare( "ALTER TABLE %i ADD COLUMN %i {$definition}", $table, $column ), "add agent column {$column}" ); // @phpstan-ignore argument.type (the definition is a private constant)
		}
	}

	/**
	 * Make each legacy row its owner's default instance.
	 *
	 * Legacy rows have an empty (or NULL) digest. The digest is computed in
	 * PHP so MySQL and SQLite store the same value Agents uses for lookups.
	 */
	private static function backfill_legacy_rows( \wpdb $wpdb, string $table ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT agent_id, instance_key, provisioned_at FROM %i WHERE instance_key_hash IS NULL OR instance_key_hash = ''", $table ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( sprintf( 'Failed to read legacy agent rows: %s', esc_html( (string) $wpdb->last_error ) ) );
		}

		foreach ( $rows as $row ) {
			$instance_key = (string) ( $row['instance_key'] ?? '' );
			if ( '' === $instance_key ) {
				$instance_key = self::DEFAULT_INSTANCE_KEY;
			}

			$data = array(
				'instance_key'      => $instance_key,
				'instance_key_hash' => hash( 'sha256', $instance_key ),
			);
			// A legacy agent was already in use; don't let materialization re-provision it.
			if ( empty( $row['provisioned_at'] ) ) {
				$data['provisioned_at'] = gmdate( 'Y-m-d H:i:s' );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $wpdb->update( $table, $data, array( 'agent_id' => (int) $row['agent_id'] ), null, array( '%d' ) ) ) {
				throw new \RuntimeException( sprintf( 'Failed to backfill the identity scope of agent %d: %s', (int) $row['agent_id'], esc_html( (string) $wpdb->last_error ) ) );
			}
		}
	}

	/** @return array<int,array<string,mixed>> SHOW INDEX rows. */
	private static function index_rows( \wpdb $wpdb, string $table ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( sprintf( 'Failed to inspect agent indexes: %s', esc_html( (string) $wpdb->last_error ) ) );
		}

		return $rows;
	}

	private static function has_index( \wpdb $wpdb, string $table, string $name ): bool {
		return in_array( $name, array_column( self::index_rows( $wpdb, $table ), 'Key_name' ), true );
	}

	/** @return array<string,string[]> Unique index name => ordered columns. */
	private static function unique_indexes( \wpdb $wpdb, string $table ): array {
		$indexes = array();
		foreach ( self::index_rows( $wpdb, $table ) as $row ) {
			$name = (string) ( $row['Key_name'] ?? '' );
			if ( '' === $name || 'PRIMARY' === $name || 0 !== (int) ( $row['Non_unique'] ?? 1 ) ) {
				continue;
			}
			$indexes[ $name ][ (int) ( $row['Seq_in_index'] ?? 0 ) ] = (string) ( $row['Column_name'] ?? '' );
		}

		foreach ( $indexes as $name => $columns ) {
			ksort( $columns );
			$indexes[ $name ] = array_values( $columns );
		}

		return $indexes;
	}

	/**
	 * @param array<string,string[]> $indexes Unique indexes.
	 * @param string[]               $columns Ordered columns.
	 */
	private static function has_unique_index( array $indexes, array $columns ): bool {
		return in_array( $columns, $indexes, true );
	}

	private static function query( \wpdb $wpdb, string $sql, string $operation ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller.
		if ( false === $wpdb->query( $sql ) ) {
			throw new \RuntimeException( sprintf( 'Failed to %s: %s', esc_html( $operation ), esc_html( (string) $wpdb->last_error ) ) );
		}
	}
}
