<?php
/**
 * Log Repository
 *
 * Database-backed log storage replacing Monolog file-based logging.
 * All operational logs are stored in a single table with agent_id scoping,
 * structured context as JSON, and proper SQL-based filtering/pagination.
 *
 * @package DataMachine\Core\Database\Logs
 * @since   0.43.0
 */

namespace DataMachine\Core\Database\Logs;

use DataMachine\Core\Database\BaseRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LogRepository extends BaseRepository {

	/**
	 * Table name (without prefix).
	 */
	const TABLE_NAME = 'datamachine_logs';

	/**
	 * Valid log levels.
	 */
	const VALID_LEVELS = array( 'debug', 'info', 'warning', 'error', 'critical' );

	/**
	 * Create the logs table.
	 *
	 * @return void
	 */
	public static function create_table(): void {
		global $wpdb;

		$table_name      = $wpdb->prefix . self::TABLE_NAME;
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			agent_id BIGINT(20) UNSIGNED DEFAULT NULL,
			user_id BIGINT(20) UNSIGNED DEFAULT NULL,
			level VARCHAR(20) NOT NULL DEFAULT 'info',
			message TEXT NOT NULL,
			context LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY idx_agent_time (agent_id, created_at),
			KEY idx_level_time (level, created_at),
			KEY idx_created_at (created_at)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Insert a log entry.
	 *
	 * @param string   $level    Log level (debug, info, warning, error, critical).
	 * @param string   $message  Log message.
	 * @param array    $context  Context data (stored as JSON).
	 * @param int|null $agent_id Agent ID (null for unscoped/system).
	 * @param int|null $user_id  Acting user ID.
	 * @return int|false Inserted row ID, or false on failure.
	 */
	public function log( string $level, string $message, array $context = array(), ?int $agent_id = null, ?int $user_id = null ) {
		if ( ! in_array( $level, self::VALID_LEVELS, true ) ) {
			$level = 'info';
		}

		$message = self::redact_url_secrets( $message );
		$context = self::redact_context_url_secrets( $context );

		$data = array(
			'level'      => $level,
			'message'    => $message,
			'created_at' => current_time( 'mysql', true ),
		);

		$formats = array( '%s', '%s', '%s' );

		if ( null !== $agent_id ) {
			$data['agent_id'] = $agent_id;
			$formats[]        = '%d';
		}

		if ( null !== $user_id && $user_id > 0 ) {
			$data['user_id'] = $user_id;
			$formats[]       = '%d';
		}

		if ( ! empty( $context ) ) {
			$data['context'] = wp_json_encode( $context );
			$formats[]       = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $this->wpdb->insert( $this->table_name, $data, $formats );

		if ( false === $inserted ) {
			// Cannot use log_db_error() here — would cause infinite recursion.
			return false;
		}

		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Redact credential-like query parameter values from URLs embedded in text.
	 *
	 * Matches query parameters whose names look like tokens, keys, secrets,
	 * signatures, passwords, or auth codes and replaces their values.
	 *
	 * @param string $text Text that may contain URLs.
	 * @return string
	 */
	public static function redact_url_secrets( string $text ): string {
		if ( false === strpos( $text, '=' ) ) {
			return $text;
		}

		$redacted = preg_replace(
			'/([?&;](?:[A-Za-z0-9_.\-\[\]]*(?:token|secret|passw|pwd|api[_\-]?key|apikey|access[_\-]?key|private[_\-]?key|signature|credential|session|auth)[A-Za-z0-9_.\-\[\]]*|key|sig|code|hash)=)[^&#\s"\'<>]+/i',
			'$1[redacted]',
			$text
		);

		return is_string( $redacted ) ? $redacted : $text;
	}

	/**
	 * Apply redact_url_secrets() to every string in a log context array.
	 *
	 * @param array $context Log context.
	 * @param int   $depth   Current recursion depth.
	 * @return array
	 */
	private static function redact_context_url_secrets( array $context, int $depth = 0 ): array {
		if ( $depth > 8 ) {
			return $context;
		}

		foreach ( $context as $key => $value ) {
			if ( is_string( $value ) ) {
				$context[ $key ] = self::redact_url_secrets( $value );
			} elseif ( is_array( $value ) ) {
				$context[ $key ] = self::redact_context_url_secrets( $value, $depth + 1 );
			}
		}

		return $context;
	}

	/**
	 * Get log entries with filters and pagination.
	 *
	 * @param array $filters {
	 *     Optional filters.
	 *
	 *     @type int|null $agent_id    Filter by agent ID. Null = all agents.
	 *     @type int[]    $agent_ids   Restrict to these agent IDs (empty = no rows).
	 *     @type string   $level       Filter by level (exact match).
	 *     @type string   $since       ISO datetime — entries after this time.
	 *     @type string   $before      ISO datetime — entries before this time.
	 *     @type int      $job_id      Filter by job_id in context JSON.
	 *     @type int      $flow_id     Filter by flow_id in context JSON.
	 *     @type int      $pipeline_id Filter by pipeline_id in context JSON.
	 *     @type string   $search      Free-text search in message.
	 *     @type int      $per_page    Items per page (default 50, max 500).
	 *     @type int      $page        Page number (1-indexed, default 1).
	 * }
	 * @return array {
	 *     @type array[] $items   Log entries.
	 *     @type int     $total   Total matching entries.
	 *     @type int     $page    Current page.
	 *     @type int     $pages   Total pages.
	 * }
	 */
	public function get_logs( array $filters = array() ): array {
		$where    = array( '1=1' );
		$params   = array();
		$per_page = min( max( (int) ( $filters['per_page'] ?? 50 ), 1 ), 500 );
		$page     = max( (int) ( $filters['page'] ?? 1 ), 1 );
		$offset   = ( $page - 1 ) * $per_page;

		if ( isset( $filters['agent_id'] ) ) {
			if ( null === $filters['agent_id'] ) {
				$where[] = 'agent_id IS NULL';
			} else {
				$where[]  = 'agent_id = %d';
				$params[] = (int) $filters['agent_id'];
			}
		}

		if ( isset( $filters['agent_ids'] ) && is_array( $filters['agent_ids'] ) ) {
			$where[] = $this->agent_ids_clause( $filters['agent_ids'], $params );
		}

		if ( ! empty( $filters['level'] ) && in_array( $filters['level'], self::VALID_LEVELS, true ) ) {
			$where[]  = 'level = %s';
			$params[] = $filters['level'];
		}

		if ( ! empty( $filters['since'] ) ) {
			$where[]  = 'created_at >= %s';
			$params[] = $filters['since'];
		}

		if ( ! empty( $filters['before'] ) ) {
			$where[]  = 'created_at <= %s';
			$params[] = $filters['before'];
		}

		if ( ! empty( $filters['search'] ) ) {
			$where[]  = 'message LIKE %s';
			$params[] = '%' . $this->wpdb->esc_like( $filters['search'] ) . '%';
		}

		// JSON context filters — use MySQL JSON_EXTRACT or LIKE fallback.
		foreach ( array( 'job_id', 'flow_id', 'pipeline_id' ) as $context_key ) {
			if ( ! empty( $filters[ $context_key ] ) ) {
				$where[]  = 'context LIKE %s';
				$params[] = '%"' . $context_key . '":' . (int) $filters[ $context_key ] . '%';
			}
		}

		$where_sql = implode( ' AND ', $where );

		// Count total.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! empty( $params ) ) {
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- Dynamic query construction with safe values.
			$total = (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE ' . $where_sql,
					...array_merge( array( $this->table_name ), $params )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		} else {
			$total = (int) $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $where_sql, $this->table_name ) );
		}

		// Fetch items.
		$query_params = array_merge( $params, array( $per_page, $offset ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- Dynamic query construction with safe values.
		$items = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE ' . $where_sql . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
				...array_merge( array( $this->table_name ), $query_params )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Decode context JSON.
		if ( $items ) {
			foreach ( $items as &$item ) {
				if ( ! empty( $item['context'] ) ) {
					$decoded         = json_decode( $item['context'], true );
					$item['context'] = is_array( $decoded ) ? $decoded : array();
				} else {
					$item['context'] = array();
				}
			}
			unset( $item );
		}

		return array(
			'items' => $items ? $items : array(),
			'total' => $total,
			'page'  => $page,
			'pages' => max( 1, (int) ceil( $total / $per_page ) ),
		);
	}

	/**
	 * Delete log entries older than a given datetime.
	 *
	 * @param string $before_datetime ISO datetime string (UTC).
	 * @return int|false Number of deleted rows, or false on error.
	 */
	public function prune_before( string $before_datetime ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		return $this->wpdb->query(
			$this->wpdb->prepare(
				'DELETE FROM %i WHERE created_at < %s',
				$this->table_name,
				$before_datetime
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL
	}

	/**
	 * Delete all log entries for a specific agent.
	 *
	 * @param int $agent_id Agent ID.
	 * @return int|false Number of deleted rows, or false on error.
	 */
	public function clear_for_agent( int $agent_id ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $this->wpdb->delete(
			$this->table_name,
			array( 'agent_id' => $agent_id ),
			array( '%d' )
		);
	}

	/**
	 * Delete all log entries.
	 *
	 * @return int|false Number of deleted rows, or false on error.
	 */
	public function clear_all() {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		return $this->wpdb->query( $this->wpdb->prepare( 'TRUNCATE TABLE %i', $this->table_name ) );
		// phpcs:enable WordPress.DB.PreparedSQL
	}

	/**
	 * Get log metadata (row counts and time range).
	 *
	 * @param int|null   $agent_id  Optional agent ID filter. Null = all.
	 * @param int[]|null $agent_ids Optional agent ID allow-list used when $agent_id is null.
	 * @return array {
	 *     @type int         $total_entries Total log entry count.
	 *     @type string|null $oldest        Oldest entry datetime (or null).
	 *     @type string|null $newest        Newest entry datetime (or null).
	 * }
	 */
	public function get_metadata( ?int $agent_id = null, ?array $agent_ids = null ): array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Table name from $wpdb->prefix, not user input.
		if ( null === $agent_id && null !== $agent_ids ) {
			$row = $this->wpdb->get_row(
				$this->wpdb->prepare(
					'SELECT COUNT(*) AS total_entries, MIN(created_at) AS oldest, MAX(created_at) AS newest FROM %i WHERE FIND_IN_SET(agent_id, %s) > 0',
					$this->table_name,
					$this->agent_ids_csv( $agent_ids )
				),
				ARRAY_A
			);
		} elseif ( null !== $agent_id ) {
			$row = $this->wpdb->get_row(
				$this->wpdb->prepare(
					'SELECT COUNT(*) AS total_entries, MIN(created_at) AS oldest, MAX(created_at) AS newest FROM %i WHERE agent_id = %d',
					$this->table_name,
					$agent_id
				),
				ARRAY_A
			);
		} else {
			$row = $this->wpdb->get_row(
				$this->wpdb->prepare(
					'SELECT COUNT(*) AS total_entries, MIN(created_at) AS oldest, MAX(created_at) AS newest FROM %i',
					$this->table_name
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		return array(
			'total_entries' => (int) ( $row['total_entries'] ?? 0 ),
			'oldest'        => $row['oldest'] ?? null,
			'newest'        => $row['newest'] ?? null,
		);
	}

	/**
	 * Get level distribution counts.
	 *
	 * @param int|null   $agent_id  Optional agent ID filter. Null = all.
	 * @param int[]|null $agent_ids Optional agent ID allow-list used when $agent_id is null.
	 * @return array<string, int> Level => count mapping.
	 */
	public function get_level_counts( ?int $agent_id = null, ?array $agent_ids = null ): array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Table name from $wpdb->prefix, not user input.
		if ( null === $agent_id && null !== $agent_ids ) {
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					'SELECT level, COUNT(*) AS cnt FROM %i WHERE FIND_IN_SET(agent_id, %s) > 0 GROUP BY level',
					$this->table_name,
					$this->agent_ids_csv( $agent_ids )
				),
				ARRAY_A
			);
		} elseif ( null !== $agent_id ) {
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					'SELECT level, COUNT(*) AS cnt FROM %i WHERE agent_id = %d GROUP BY level',
					$this->table_name,
					$agent_id
				),
				ARRAY_A
			);
		} else {
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					'SELECT level, COUNT(*) AS cnt FROM %i GROUP BY level',
					$this->table_name
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		$counts = array();
		if ( $rows ) {
			foreach ( $rows as $row ) {
				$counts[ $row['level'] ] = (int) $row['cnt'];
			}
		}

		return $counts;
	}

	/**
	 * Build an `agent_id IN (...)` clause, appending placeholders to $params.
	 *
	 * @param array $agent_ids Agent IDs; an empty list matches no rows.
	 * @param array $params    Prepared-statement parameters (by reference).
	 * @return string
	 */
	private function agent_ids_clause( array $agent_ids, array &$params ): string {
		$agent_ids = $this->normalize_agent_ids( $agent_ids );
		if ( empty( $agent_ids ) ) {
			return '1=0';
		}

		foreach ( $agent_ids as $id ) {
			$params[] = $id;
		}

		return 'agent_id IN (' . implode( ',', array_fill( 0, count( $agent_ids ), '%d' ) ) . ')';
	}

	/**
	 * Normalize an agent ID allow-list to unique positive integers.
	 *
	 * @param array $agent_ids Raw agent IDs.
	 * @return int[]
	 */
	private function normalize_agent_ids( array $agent_ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $agent_ids ), static fn( int $id ) => $id > 0 ) ) );
	}

	/**
	 * Comma-separated agent ID allow-list for FIND_IN_SET(); empty matches no rows.
	 *
	 * @param array $agent_ids Raw agent IDs.
	 * @return string
	 */
	private function agent_ids_csv( array $agent_ids ): string {
		return implode( ',', $this->normalize_agent_ids( $agent_ids ) );
	}
}
