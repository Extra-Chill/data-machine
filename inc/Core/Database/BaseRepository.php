<?php
/**
 * Base Repository for shared database CRUD patterns.
 *
 * Provides common constructor logic (wpdb + table name), helper methods
 * for simple lookups, deletes, counts, and standardized error logging.
 *
 * @package DataMachine\Core\Database
 * @since   0.19.0
 */

namespace DataMachine\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abstract base class for database repository classes.
 *
 * Child classes must define a TABLE_NAME constant with the unprefixed table name.
 */
abstract class BaseRepository {

	/**
	 * WordPress database instance.
	 *
	 * @var \wpdb
	 */
	protected $wpdb;

	/**
	 * Full prefixed table name.
	 *
	 * @var string
	 */
	protected $table_name;

	/**
	 * Initialize wpdb and build the prefixed table name from the child's TABLE_NAME constant.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb       = $wpdb;
		$this->table_name = static::get_table_prefix() . static::TABLE_NAME;
	}

	/**
	 * Get the table prefix for this repository.
	 *
	 * Defaults to $wpdb->prefix (per-site). Network-scoped repositories
	 * (agents, tokens, access) override this to return $wpdb->base_prefix
	 * so their tables are shared across the multisite network, following
	 * the same pattern WordPress uses for wp_users and wp_usermeta.
	 *
	 * @return string Table prefix.
	 */
	protected static function get_table_prefix(): string {
		global $wpdb;
		return $wpdb->prefix;
	}

	/**
	 * Get the full prefixed table name.
	 *
	 * @return string
	 */
	public function get_table_name(): string {
		return $this->table_name;
	}

	/**
	 * Find a single row by primary key column.
	 *
	 * @param string     $id_column Column name.
	 * @param int|string $id        Value to match.
	 * @return array|null Row as associative array or null.
	 */
	protected function find_by_id( string $id_column, $id ): ?array {
		$wpdb = $this->wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Repository reads need the current custom-table row.
		$row = $this->wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE %i = %s',
				$this->table_name,
				$id_column,
				$id
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Fetch a row while distinguishing a failed SELECT from an empty result.
	 *
	 * @param string|null $sql Prepared SELECT statement, as returned by wpdb::prepare().
	 * @param bool   $check_error Whether to distinguish failure from a missing row.
	 * @return array|false|null Row, false on checked read failure, or null if not found.
	 */
	protected function read_row( $sql, bool $check_error ): array|false|null {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Callers supply prepared SELECT statements and need current results.
		if ( ! $check_error ) {
			return $this->wpdb->get_row( $sql, ARRAY_A );
		}

		if ( false === $this->wpdb->query( $sql ) ) {
			return false;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared

		// Read the row from this query's result without issuing another query.
		return isset( $this->wpdb->last_result[0] ) ? get_object_vars( $this->wpdb->last_result[0] ) : null;
	}

	/**
	 * Delete a single row by primary key column.
	 *
	 * @param string     $id_column Column name.
	 * @param int|string $id        Value to match.
	 * @return bool True on success, false on failure.
	 */
	protected function delete_by_id( string $id_column, $id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $this->wpdb->delete(
			$this->table_name,
			array( $id_column => $id ),
			array( is_int( $id ) ? '%d' : '%s' )
		);

		return false !== $result;
	}

	/**
	 * Count rows with an optional WHERE clause.
	 *
	 * @param string $where        SQL WHERE clause (without "WHERE" keyword). Default '1=1'.
	 * @param array  $prepare_args Values for wpdb::prepare placeholders.
	 * @return int Row count.
	 */
	protected function count_rows( string $where = '1=1', array $prepare_args = array() ): int {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = "SELECT COUNT(*) FROM {$this->table_name} WHERE {$where}";

		if ( ! empty( $prepare_args ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$sql = $this->wpdb->prepare( $sql, ...$prepare_args );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		return (int) $this->wpdb->get_var( $sql );
	}

	/**
	 * Check whether WordPress is running on SQLite (e.g. WordPress Studio).
	 *
	 * SQLite integrations identify the active driver through DB_ENGINE or the
	 * legacy DATABASE_TYPE constant.
	 *
	 * @since 0.45.0
	 *
	 * @return bool True when the active database driver is SQLite.
	 */
	public static function is_sqlite(): bool {
		return ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE )
			|| ( defined( 'DATABASE_TYPE' ) && 'sqlite' === DATABASE_TYPE );
	}

	/**
	 * Check whether a table exists.
	 *
	 * Uses SQLite's native schema table on Studio/SQLite and SHOW TABLES on MySQL.
	 *
	 * @since 0.149.1
	 *
	 * @param string     $table_name Fully-qualified table name.
	 * @param \wpdb|null $wpdb       Optional wpdb instance (defaults to global).
	 * @return bool
	 */
	public static function database_table_exists( string $table_name, ?\wpdb $wpdb = null ): bool {
		if ( null === $wpdb ) {
			global $wpdb;
		}

		if ( self::is_sqlite() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->get_var(
				$wpdb->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = %s", $table_name )
			);

			return $table_name === $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name )
		);

		return $table_name === $result;
	}

	/**
	 * Drop an existing index using the active database driver's supported syntax.
	 *
	 * A missing index is already the desired state. The SQLite integration
	 * accepts and persists `DROP INDEX <index> ON <table>` through wpdb.
	 *
	 * @param string     $table_name Fully-qualified table name.
	 * @param string     $index_name Index name.
	 * @param \wpdb|null $wpdb       Optional wpdb instance (defaults to global).
	 * @return bool True when the index was absent or was dropped.
	 * @throws \RuntimeException When introspection or the drop operation fails.
	 */
	public static function drop_index( string $table_name, string $index_name, ?\wpdb $wpdb = null ): bool {
		if ( null === $wpdb ) {
			global $wpdb;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table_name ), ARRAY_A );
		if ( ! is_array( $indexes ) || ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( sprintf( 'Failed to inspect indexes on %s: %s', esc_html( $table_name ), esc_html( (string) $wpdb->last_error ) ) );
		}

		$index_exists = false;
		foreach ( $indexes as $index ) {
			if ( (string) ( $index['Key_name'] ?? '' ) === $index_name ) {
				$index_exists = true;
				break;
			}
		}
		if ( ! $index_exists ) {
			return true;
		}

		if ( ! self::is_sqlite() ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- This explicit migration removes an obsolete custom-table index.
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table_name, $index_name ) ) ) {
				throw new \RuntimeException( sprintf( 'Failed to drop index %s: %s', esc_html( $index_name ), esc_html( (string) $wpdb->last_error ) ) );
			}
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- This explicit migration removes an obsolete SQLite custom-table index.
		if ( false === $wpdb->query( $wpdb->prepare( 'DROP INDEX %i ON %i', $index_name, $table_name ) ) ) {
			throw new \RuntimeException( sprintf( 'Failed to drop SQLite index %s: %s', esc_html( $index_name ), esc_html( (string) $wpdb->last_error ) ) );
		}

		return true;
	}

	/**
	 * Log a database error if one occurred on the last query.
	 *
	 * @param string $context Description of the operation that failed.
	 * @param array  $extra   Additional context to include in the log entry.
	 * @return void
	 */
	protected function log_db_error( string $context, array $extra = array() ): void {
		if ( ! empty( $this->wpdb->last_error ) ) {
			do_action(
				'datamachine_log',
				'error',
				"DB error: {$context}",
				array_merge(
					array(
						'db_error' => $this->wpdb->last_error,
						'table'    => $this->table_name,
					),
					$extra
				)
			);
		}
	}
}
