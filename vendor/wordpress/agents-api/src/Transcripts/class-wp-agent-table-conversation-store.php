<?php
/**
 * Opt-in table-backed conversation transcript store + lock primitive.
 *
 * A second WordPress-native default implementation of the conversation-session
 * contracts, backed by per-site session and message tables
 * instead of `wp_posts` + `wp_postmeta`. Behavior mirrors
 * `WP_Agent_Cpt_Conversation_Store`: same return shapes, owner handling,
 * pending-session and title semantics, and undecodable-transcript result.
 *
 * Dormant by default: it is only constructed (and its schema only installed)
 * when a consumer selects it with
 * `add_filter( 'agents_api_enable_default_conversation_store', fn() => 'table' )`.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Message;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use function AgentsAPI\AI\Connectors\agents_a2a_task_channel;

defined( 'ABSPATH' ) || exit;

/**
 * Default table-backed conversation transcript store.
 *
 * Ownership is keyed by `(owner_type, owner_key)`; the int-user methods
 * delegate to the `_for_owner` variants. List and pending lookups filter on
 * `owner_scope`, a SHA-256 of the workspace + owner tuple, so the one index
 * those queries use stays short regardless of identifier lengths. The lock is
 * a single conditional UPDATE on the session row.
 */
final class WP_Agent_Table_Conversation_Store implements WP_Agent_Named_Conversation_Store, WP_Agent_Principal_Searchable_Conversation_Store, WP_Agent_Conversation_Lock, WP_Agent_Conversation_Summary_Store {

	public const TABLE_SUFFIX = 'agents_api_sessions';

	public const MESSAGES_TABLE_SUFFIX = 'agents_api_session_messages';

	public const SCHEMA_VERSION = '4';

	private const CONTENT_INDEX = 'message_content';

	/** @var array<string,bool> FULLTEXT availability by message table. */
	private array $content_indexes = array();

	public const ROW_MIGRATION_HOOK = 'agents_api_migrate_session_messages';

	private const ROW_MIGRATION_OPTION = 'agents_api_session_messages_migration';

	private const ROW_MIGRATION_LEASE = 'agents_api_session_messages_migration_lease';

	private const SESSION_COLUMNS = 'id, session_id, source_post_id, owner_scope, workspace_type, workspace_id, owner_type, owner_key, agent_slug, context, title, scope, parent_session_id, message_count, last_activity_gmt, metadata, provider, model, provider_response_id, token_id, lock_token, lock_expires_at, last_read_at, expires_at, created_gmt, updated_gmt';

	public const SCHEMA_VERSION_OPTION = 'agents_api_sessions_schema_version';

	/** Posts-to-table migration state: the last migrated post ID, or 'done'. */
	public const MIGRATION_OPTION = 'agents_api_sessions_migration';

	public const MIGRATION_BATCH_SIZE = 20;

	public const OWNER_TYPE_USER = 'user';

	/** @var array<string,true> Tables whose schema was verified during this request. */
	private static array $schema_checked = array();

	private ?\wpdb $database;

	/**
	 * @param \wpdb|null $database Database connection. Defaults to the global `$wpdb`.
	 */
	public function __construct( ?\wpdb $database = null ) {
		$this->database = $database;
	}

	/* ------------------------------- Schema -------------------------------- */

	/**
	 * Fully-qualified per-site table name.
	 */
	public function table_name(): string {
		return $this->db()->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * dbDelta-formatted CREATE TABLE statement.
	 *
	 * Kept free of engine and COMMENT clauses so the SQLite database
	 * integration can translate it.
	 */
	public function schema_sql(): string {
		$db      = $this->db();
		$table   = $this->table_name();
		$collate = $db->get_charset_collate();

		return "CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
session_id varchar(191) NOT NULL,
source_post_id bigint(20) unsigned DEFAULT NULL,
owner_scope char(64) NOT NULL,
workspace_type varchar(191) NOT NULL DEFAULT '',
workspace_id text NOT NULL,
owner_type varchar(191) NOT NULL DEFAULT 'user',
owner_key text NOT NULL,
agent_slug varchar(191) NOT NULL DEFAULT '',
context varchar(191) NOT NULL DEFAULT 'chat',
title text NOT NULL,
scope varchar(191) NOT NULL DEFAULT '',
parent_session_id varchar(191) DEFAULT NULL,
message_count bigint(20) unsigned DEFAULT 0,
last_activity_gmt datetime DEFAULT NULL,
metadata longtext NOT NULL,
provider varchar(191) NOT NULL DEFAULT '',
model varchar(191) NOT NULL DEFAULT '',
provider_response_id varchar(255) DEFAULT NULL,
token_id bigint(20) DEFAULT NULL,
lock_token varchar(64) NOT NULL DEFAULT '',
lock_expires_at bigint(20) NOT NULL DEFAULT 0,
last_read_at varchar(32) DEFAULT NULL,
expires_at varchar(32) DEFAULT NULL,
created_gmt datetime NOT NULL,
updated_gmt datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY session_id (session_id),
UNIQUE KEY source_post_id (source_post_id),
KEY owner_scope_created (owner_scope,created_gmt),
KEY owner_scope_updated (owner_scope,updated_gmt,id),
KEY agent_scope_updated (agent_slug,scope,updated_gmt,id),
KEY owner_agent_scope_updated (owner_scope,agent_slug,scope,updated_gmt,id),
KEY parent_session_id (parent_session_id)
) {$collate};";
	}

	public function messages_table_name(): string {
		return $this->db()->prefix . self::MESSAGES_TABLE_SUFFIX;
	}

	public function messages_schema_sql(): string {
		$table   = $this->messages_table_name();
		$collate = $this->db()->get_charset_collate();

		return "CREATE TABLE {$table} (
row_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
session_id bigint(20) unsigned NOT NULL,
sequence bigint(20) unsigned NOT NULL,
item_id text NOT NULL,
role text NOT NULL,
type text NOT NULL,
content longtext NOT NULL,
payload longtext NOT NULL,
metadata longtext NOT NULL,
envelope longtext NOT NULL,
created_gmt datetime NOT NULL,
PRIMARY KEY  (row_id),
UNIQUE KEY session_sequence (session_id,sequence)
) {$collate};";
	}

	/**
	 * Install or upgrade the tables when the stored schema version differs.
	 *
	 * Memoized per request, so callers can invoke it on every resolution.
	 */
	public function maybe_install_schema(): bool {
		$table = $this->table_name();
		if ( isset( self::$schema_checked[ $table ] ) ) {
			return true;
		}
		if ( function_exists( 'get_option' ) && self::SCHEMA_VERSION === get_option( self::SCHEMA_VERSION_OPTION ) ) {
			self::$schema_checked[ $table ] = true;
			return true;
		}

		return $this->install_schema();
	}

	/**
	 * Run dbDelta for the table and record the schema version.
	 */
	public function install_schema(): bool {
		$legacy = $this->table_exists() ? $this->legacy_column() : null;
		if ( ! $this->install_tables() ) {
			return false;
		}
		if ( null !== $legacy && '' !== ( $legacy['Default'] ?? null ) ) {
			// Parenthesized defaults support TEXT on MySQL as well as SQLite.
			if ( false === $this->execute( $this->db()->prepare( "ALTER TABLE %i ALTER COLUMN messages SET DEFAULT ('')", $this->table_name() ) ) && null !== $this->legacy_column() ) {
				return false;
			}
		}
		if ( null !== $legacy ) {
			// Keep selecting the legacy value until the runner drops the column.
			update_option( self::ROW_MIGRATION_OPTION, 0, false );
		}
		$this->install_content_index();
		return $this->record_schema_version();
	}

	/** Add FULLTEXT outside dbDelta so other engines can use the same schema. */
	private function install_content_index(): void {
		$table = $this->messages_table_name();
		unset( $this->content_indexes[ $table ] );
		if ( ! $this->can_check_fulltext() || $this->has_content_index() ) {
			return;
		}

		$db     = $this->db();
		$status = $this->fetch_row( $db->prepare( 'SHOW TABLE STATUS LIKE %s', $db->esc_like( $table ) ) );
		if ( ! in_array( strtolower( self::string_value( $status['Engine'] ?? '' ) ), array( 'innodb', 'myisam', 'aria' ), true ) ) {
			return;
		}

		// Some configurations (e.g. partitioned tables) still reject FULLTEXT.
		// Another request can also create the index between the check and ALTER.
		$previous = $db->suppress_errors( true );
		try {
			$this->execute( $db->prepare( 'ALTER TABLE %i ADD FULLTEXT KEY %i (content)', $table, self::CONTENT_INDEX ) );
		} finally {
			$db->suppress_errors( $previous );
			unset( $this->content_indexes[ $table ] );
		}
	}

	private function can_check_fulltext(): bool {
		return ! defined( 'DB_ENGINE' ) || 'sqlite' !== DB_ENGINE;
	}

	private function has_content_index(): bool {
		$table = $this->messages_table_name();
		if ( ! isset( $this->content_indexes[ $table ] ) ) {
			$this->content_indexes[ $table ] = false;
			if ( ! $this->can_check_fulltext() ) {
				return false;
			}
			foreach ( $this->fetch_rows( $this->db()->prepare( 'SHOW INDEX FROM %i', $table ) ) as $index ) {
				if ( self::CONTENT_INDEX === ( $index['Key_name'] ?? null ) && 'FULLTEXT' === ( $index['Index_type'] ?? null ) && 'content' === ( $index['Column_name'] ?? null ) ) {
					$this->content_indexes[ $table ] = true;
					break;
				}
			}
		}
		return $this->content_indexes[ $table ];
	}

	/** @return array<string,mixed>|null */
	private function legacy_column(): ?array {
		return $this->fetch_row( $this->db()->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $this->table_name(), 'messages' ) );
	}

	/** Whether Agents API owns the automatic transcript drain. */
	public static function owns_legacy_transcript_migration(): bool {
		return 'agents-api' === apply_filters( 'agents_api_conversation_store_migration_owner', 'agents-api' );
	}

	/** Queue the next background batch without draining any backlog here. */
	public function schedule_legacy_transcript_migration(): void {
		if ( self::owns_legacy_transcript_migration() && false !== get_option( self::ROW_MIGRATION_OPTION ) && function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::ROW_MIGRATION_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::ROW_MIGRATION_HOOK );
		}
	}

	private function install_tables(): bool {
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && is_file( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			return false;
		}

		dbDelta( $this->schema_sql() );
		dbDelta( $this->messages_schema_sql() );

		return $this->table_exists() && $this->table_exists( $this->messages_table_name() );
	}

	private function record_schema_version(): bool {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, true );
		}
		self::$schema_checked[ $this->table_name() ] = true;
		return true;
	}

	/**
	 * Whether the sessions table exists.
	 */
	public function table_exists( ?string $table = null ): bool {
		$db    = $this->db();
		$table = $table ?? $this->table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $table === $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) );
	}

	/**
	 * Canonical owner shape for a WordPress user ID.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{type:string,key:string}
	 */
	public static function user_owner( int $user_id ): array {
		return array(
			'type' => self::OWNER_TYPE_USER,
			'key'  => (string) $user_id,
		);
	}

	/* --------------------- Conversation store contract -------------------- */

	public function create_session( WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		return $this->create_session_for_owner( $workspace, self::user_owner( $user_id ), $agent_slug, $metadata, $context, $scope, $parent_session_id );
	}

	/** @return array<int,array<string,mixed>> */
	public function list_sessions( WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array {
		return $this->list_sessions_for_owner( $workspace, self::user_owner( $user_id ), $args );
	}

	/** @inheritdoc */
	public function search_messages( WP_Agent_Workspace_Scope $workspace, int $user_id, string $query, array $args = array() ): array {
		return $this->search_messages_for_owner( $workspace, self::user_owner( $user_id ), $query, $args );
	}

	/** @return array<string,mixed>|null */
	public function get_recent_pending_session( WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		return $this->get_recent_pending_session_for_owner( $workspace, self::user_owner( $user_id ), $seconds, $context, $token_id );
	}

	/**
	 * @phpstan-impure
	 * @return array<string,mixed>|null
	 */
	public function get_session( string $session_id, bool $include_messages = true ): ?array {
		$row = $this->find_row( $session_id, $include_messages );
		return null === $row ? null : $this->session_array( $row, $include_messages );
	}

	/** @inheritdoc */
	public function read_messages( string $session_id, int $cursor = 0, int $limit = 50 ): array|\WP_Error|null {
		$row = $this->find_row( $session_id, true );
		return null === $row ? null : $this->message_page( $row, max( 0, $cursor ), max( 1, min( 100, $limit ) ) );
	}

	/** @inheritdoc */
	public function append_messages( string $session_id, array $messages ): bool {
		return $this->append_messages_with_owner( $session_id, $messages );
	}

	/**
	 * Append under the same row lock used for ownership changes.
	 *
	 * @param list<array<string,mixed>>        $messages Items to append.
	 * @param array{type:string,key:string}|null $owner Expected owner, when authorized by an ability.
	 * @param callable(list<mixed>):bool|null $record_authors Optional trusted participant write.
	 * @param list<array<string,mixed>>|null $appended Items accepted by the committed append.
	 * @param-out list<array<string,mixed>> $appended
	 */
	public function append_messages_with_owner( string $session_id, array $messages, ?array $owner = null, ?callable $record_authors = null, ?array &$appended = null ): bool {
		$appended = array();
		if ( count( $messages ) > 100 ) {
			return false;
		}
		if ( array() === $messages ) {
			return null !== $this->find_row( $session_id );
		}

		$inserted = array();
		$written  = $this->transaction(
			function () use ( $session_id, $messages, $owner, $record_authors, &$inserted ): bool {
				$row = $this->lock_transcript_row( $session_id );
				if ( null === $row || self::int_value( $row['lock_expires_at'] ) > time()
					|| ( null !== $owner && ( $row['owner_type'] !== $owner['type'] || $row['owner_key'] !== $owner['key'] ) ) ) {
					return false;
				}

				$id      = self::int_value( $row['id'] );
				$count   = $row['message_count'];
				$raw     = self::string_value( $row['messages'] ?? '' );
				$migrate = '' !== $raw && false !== get_option( self::ROW_MIGRATION_OPTION );
				$legacy  = array();
				if ( $migrate ) {
					// Inspect legacy items without converting an all-duplicate page.
					$legacy = $this->decode_messages( $raw );
					if ( is_wp_error( $legacy ) ) {
						return false;
					}
					$legacy = $this->with_legacy_item_ids( self::string_value( $row['session_id'] ), $legacy );
					$count  = count( $legacy );
				}
				if ( null === $count ) {
					return false;
				}

				$messages = $this->unseen_messages( $id, $messages, $legacy );
				if ( null === $messages ) {
					return false;
				}
				if ( array() === $messages ) {
					return true;
				}
				if ( $migrate && ! $this->convert_legacy_row( $row ) ) {
					return false;
				}

				$db  = $this->db();
				$now = self::now();
				if ( 1 !== $this->execute( $db->prepare( 'UPDATE %i SET message_count = message_count + %d, updated_gmt = %s, last_activity_gmt = %s WHERE id = %d', $this->table_name(), count( $messages ), $now, $now, $id ) ) ) {
					return false;
				}
				$inserted = $messages;
				foreach ( $inserted as &$message ) {
					if ( ! is_string( $message['id'] ?? null ) || '' === $message['id'] ) {
						$message['id'] = self::uuid4();
					}
				}
				unset( $message );
				return $this->insert_message_tail( $id, self::int_value( $count ), $inserted, $now )
					&& ( null === $record_authors || $record_authors( $messages ) );
			}
		);
		$appended = $written ? $inserted : array();
		return $written;
	}

	/**
	 * Update session summary fields without touching the transcript.
	 *
	 * @param array<mixed> $metadata Session metadata.
	 */
	public function update_session_summary( string $session_id, array $metadata, string $provider, string $model ): bool {
		return $this->write_session_summary( $session_id, $metadata, $provider, $model, null, self::now() );
	}

	/** @param array<mixed> $metadata Session metadata. */
	private function write_session_summary( string $session_id, array $metadata, string $provider, string $model, ?string $provider_response_id, string $now ): bool {
		$metadata_json = wp_json_encode( $metadata );
		if ( ! is_string( $metadata_json ) ) {
			return false;
		}

		$sql    = 'UPDATE %i SET metadata = %s, updated_gmt = %s, last_activity_gmt = %s';
		$values = array( $this->table_name(), $metadata_json, $now, $now );
		if ( '' !== $provider ) {
			$sql     .= ', provider = %s';
			$values[] = $provider;
		}
		if ( '' !== $model ) {
			$sql     .= ', model = %s';
			$values[] = $model;
		}
		if ( null !== $provider_response_id ) {
			$sql     .= ', provider_response_id = %s';
			$values[] = $provider_response_id;
		}
		$sql     .= ' WHERE session_id = %s';
		$values[] = $session_id;
		return false !== $this->execute( $this->db()->prepare( $sql, ...$values ) );
	}

	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool {
		$messages = array_values( $messages );
		$now      = self::now();
		return $this->transaction(
			function () use ( $session_id, $messages, $metadata, $provider, $model, $provider_response_id, $now ): bool {
				if ( ! $this->write_session_summary( $session_id, $metadata, $provider, $model, $provider_response_id, $now ) ) {
					return false;
				}
				// The summary update holds the session row lock. Replace a
				// legacy transcript directly, without loading the old blob.
				$row = $this->find_row( $session_id );
				if ( null === $row ) {
					return false;
				}
				$id = self::int_value( $row['id'] );
				if ( false !== get_option( self::ROW_MIGRATION_OPTION ) ) {
					$legacy = null !== $this->legacy_column();
					if ( $this->query_failed() ) {
						return false;
					}
					if ( $legacy ) {
						$cleared = $this->execute( $this->db()->prepare( "UPDATE %i SET messages = '', message_count = %d WHERE id = %d AND LENGTH(messages) > 0", $this->table_name(), count( $messages ), $id ) );
						if ( false === $cleared ) {
							return false;
						}
						if ( 1 === $cleared ) {
							return $this->replace_messages( $id, $this->with_legacy_item_ids( self::string_value( $row['session_id'] ), $messages ), $now );
						}
					}
				}
				$count = max( 0, self::int_value( $row['message_count'] ) );
				if ( null !== $row['message_count'] && count( $messages ) > $count && ( 0 === $count || $this->matches_transcript_boundary( $id, $count, $messages[ $count - 1 ] ?? null ) ) ) {
					$written = $this->insert_message_tail( $id, $count, array_slice( $messages, $count ), $now );
				} else {
					$written = $this->replace_messages( $id, $messages, $now );
				}
				return $written && false !== $this->execute( $this->db()->prepare( 'UPDATE %i SET message_count = %d WHERE id = %d', $this->table_name(), count( $messages ), $id ) );
			}
		);
	}

	public function delete_session( string $session_id ): bool {
		return $this->transaction(
			function () use ( $session_id ): bool {
				$db  = $this->db();
				$row = $this->find_row( $session_id );
				return null === $row || (
					false !== $this->execute( $db->prepare( 'DELETE FROM %i WHERE id = %d', $this->table_name(), self::int_value( $row['id'] ) ) )
					&& false !== $this->execute( $db->prepare( 'DELETE FROM %i WHERE session_id = %d', $this->messages_table_name(), self::int_value( $row['id'] ) ) )
				);
			}
		);
	}

	public function update_title( string $session_id, string $title ): bool {
		if ( null === $this->find_row( $session_id ) ) {
			return false;
		}
		return false !== $this->execute( $this->db()->prepare( 'UPDATE %i SET title = %s, updated_gmt = %s WHERE session_id = %s', $this->table_name(), $title, self::now(), $session_id ) );
	}

	/* ---------------- Principal conversation store contract --------------- */

	/**
	 * Change ownership without changing the workspace or transcript.
	 * When adopting a session, run the participant backfill in the same transaction.
	 *
	 * @param array{type:string,key:string}      $owner New owner.
	 * @param array{type:string,key:string}|null $expected_owner Previously authorized owner.
	 * @param callable(list<mixed>):bool|null   $record_authors Optional trusted participant write.
	 */
	public function set_session_owner( string $session_id, array $owner, ?array $expected_owner = null, ?callable $record_authors = null ): bool {
		return $this->transaction(
			function () use ( $session_id, $owner, $expected_owner, $record_authors ): bool {
				$row = $this->lock_transcript_row( $session_id );
				if ( null === $row || self::int_value( $row['lock_expires_at'] ) > time()
					|| ( null !== $expected_owner && ( $row['owner_type'] !== $expected_owner['type'] || $row['owner_key'] !== $expected_owner['key'] ) ) ) {
					return false;
				}
				if ( null !== $record_authors ) {
					$cursor = 0;
					do {
						$page = $this->message_page( $row, $cursor, 100 );
						if ( is_wp_error( $page ) || ! $record_authors( $page['messages'] ) ) {
							return false;
						}
						$cursor = $page['next_cursor'];
					} while ( null !== $cursor );
				}

				$workspace = WP_Agent_Workspace_Scope::from_parts( self::string_value( $row['workspace_type'] ), self::string_value( $row['workspace_id'] ) );
				return false !== $this->execute( $this->db()->prepare( 'UPDATE %i SET owner_type = %s, owner_key = %s, owner_scope = %s, updated_gmt = %s WHERE id = %d', $this->table_name(), $owner['type'], $owner['key'], self::owner_scope( $workspace, $owner ), self::now(), self::int_value( $row['id'] ) ) );
			}
		);
	}

	public function create_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		return $this->insert_session( self::uuid4(), $workspace, $owner, $agent_slug, $metadata, $context, $scope, $parent_session_id );
	}

	/** @inheritdoc */
	public function create_named_session( string $session_id, WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $scope = '', ?string $parent_session_id = null ): string {
		return $this->insert_session( $session_id, $workspace, $owner, $agent_slug, $metadata, 'chat', $scope, $parent_session_id );
	}

	/**
	 * @param array{type:string,key:string} $owner Conversation owner.
	 * @param array<mixed> $metadata Session metadata.
	 */
	private function insert_session( string $session_id, WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug, array $metadata, string $context, string $scope = '', ?string $parent_session_id = null ): string {
		$owner         = $this->normalize_owner( $owner );
		$metadata_json = wp_json_encode( $metadata );
		if ( ! is_string( $metadata_json ) ) {
			return '';
		}
		$now = self::now();

		$inserted = $this->insert_row(
			array(
				'session_id'           => $session_id,
				'source_post_id'       => null,
				'owner_scope'          => self::owner_scope( $workspace, $owner ),
				'workspace_type'       => $workspace->workspace_type,
				'workspace_id'         => $workspace->workspace_id,
				'owner_type'           => $owner['type'],
				'owner_key'            => $owner['key'],
				'agent_slug'           => $agent_slug,
				'context'              => $context,
				'title'                => '',
				'scope'                => $scope,
				'parent_session_id'    => $parent_session_id,
				'metadata'             => $metadata_json,
				'provider'             => '',
				'model'                => '',
				'provider_response_id' => null,
				'token_id'             => isset( $metadata['token_id'] ) ? self::int_value( $metadata['token_id'] ) : null,
				'last_read_at'         => null,
				'expires_at'           => null,
				'created_gmt'          => $now,
				'updated_gmt'          => $now,
			)
		);

		return $inserted ? $session_id : '';
	}

	/** @return array<int,array<string,mixed>> */
	public function list_sessions_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, array $args = array() ): array {
		$owner  = $this->normalize_owner( $owner );
		$limit  = isset( $args['limit'] ) ? max( 1, self::int_value( $args['limit'] ) ) : 50;
		$offset = isset( $args['offset'] ) ? max( 0, self::int_value( $args['offset'] ) ) : 0;

		$sql    = 'SELECT ' . self::SESSION_COLUMNS . ' FROM %i WHERE owner_scope = %s';
		$values = array( $this->table_name(), self::owner_scope( $workspace, $owner ) );

		if ( isset( $args['agent_slug'] ) && '' !== $args['agent_slug'] ) {
			$sql     .= true === ( $args['include_unassigned'] ?? false ) ? " AND agent_slug IN (%s, '')" : ' AND agent_slug = %s';
			$values[] = self::string_value( $args['agent_slug'] );
			if ( true === ( $args['exact_agent_slug'] ?? false ) ) {
				$sql     .= ' AND HEX(agent_slug) = HEX(%s)';
				$values[] = self::string_value( $args['agent_slug'] );
			}
		}

		if ( isset( $args['context'] ) && '' !== $args['context'] ) {
			$sql     .= ' AND context = %s';
			$values[] = self::string_value( $args['context'] );
		}

		if ( isset( $args['scope'] ) ) {
			$sql     .= ' AND scope = %s';
			$values[] = self::string_value( $args['scope'] );
		}
		if ( isset( $args['parent_session_id'] ) ) {
			$sql     .= ' AND parent_session_id = %s';
			$values[] = self::string_value( $args['parent_session_id'] );
		}

		$sql     .= ' ORDER BY updated_gmt DESC, id DESC LIMIT %d OFFSET %d';
		$values[] = $limit;
		$values[] = $offset;

		$sessions = array();
		foreach ( $this->fetch_rows( $this->db()->prepare( $sql, ...$values ) ) as $row ) {
			$sessions[] = $this->session_array( $row, false );
		}

		return $sessions;
	}

	/** @inheritdoc */
	public function search_messages_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, string $query, array $args = array() ): array {
		return $this->search_messages_for_owners( $workspace, array( $owner ), $query, $args );
	}

	/**
	 * Search authorized owner scopes with a single ranked page across them.
	 *
	 * @param list<array{type:string,key:string}> $owners Authorized owners.
	 * @param array<string,mixed>                $args Search filters and pagination.
	 * @param string|null                        $participant Require this agent to have started the session or appear in its transcript.
	 * @return list<array{session_id:string,title:string,agent_slug:string,context:string,sequence:int,item_id:string,role:string,created_gmt:string,snippet:string,score:float,channel?:array<string,mixed>}>
	 */
	public function search_messages_for_owners( WP_Agent_Workspace_Scope $workspace, array $owners, string $query, array $args = array(), ?string $participant = null ): array {
		$query = trim( $query );
		if ( '' === $query || array() === $owners ) {
			return array();
		}

		$fulltext = $this->has_content_index();
		$score    = 'MATCH(m.content) AGAINST (%s IN NATURAL LANGUAGE MODE)';
		$needle   = $query;
		if ( ! $fulltext ) {
			// The v3+ content column stores JSON, including JSON string escapes.
			$encoded = wp_json_encode( $query );
			$needle  = $this->search_like( is_string( $encoded ) ? substr( $encoded, 1, -1 ) : $query );
			$score   = "CASE WHEN m.content LIKE %s ESCAPE '!' THEN 1 ELSE 0 END";
		}

		$channel_id    = self::string_value( $args['channel_id'] ?? '' );
		$connector     = $args['connector'] ?? null;
		$channel_store = WP_Agent_Channel_Owner_Access::store();
		$owners        = $this->filter_search_owners( $owners, $channel_id, $connector, $channel_store );
		$scopes        = array();
		foreach ( $owners as $owner ) {
			$scopes[] = self::owner_scope( $workspace, $this->normalize_owner( $owner ) );
		}
		if ( array() === $scopes ) {
			return array();
		}

		$sql    = "SELECT s.session_id, s.title, s.agent_slug, s.context, s.owner_type, s.owner_key,
			m.sequence, m.item_id, m.role, m.created_gmt, m.content, {$score} AS content_score
			FROM %i AS s INNER JOIN %i AS m ON s.id = m.session_id";
		$values = array( $needle, $this->table_name(), $this->messages_table_name() );
		$sql   .= ' WHERE s.owner_scope IN (' . implode( ', ', array_fill( 0, count( $scopes ), '%s' ) ) . ") AND ({$score} > 0 OR s.title LIKE %s ESCAPE '!')";
		$values = array_merge( $values, $scopes, array( $needle, $this->search_like( $query ) ) );
		if ( null !== $participant ) {
			// Mirror participating_agents(): the starter or any string metadata.agent_slug
			// in the transcript. The subquery uses the message session_sequence index.
			$attributed = defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE
				? "JSON_TYPE(p.metadata, '$.agent_slug') = 'text' AND HEX(JSON_EXTRACT(p.metadata, '$.agent_slug')) = HEX(%s)"
				: "JSON_TYPE(JSON_EXTRACT(p.metadata, '$.agent_slug')) = 'STRING' AND HEX(JSON_UNQUOTE(JSON_EXTRACT(p.metadata, '$.agent_slug'))) = HEX(%s)";
			$sql       .= " AND (HEX(s.agent_slug) = HEX(%s) OR EXISTS (SELECT 1 FROM %i AS p WHERE p.session_id = s.id AND {$attributed}))";
			array_push( $values, $participant, $this->messages_table_name(), $participant );
		}

		foreach ( array( 'agent_slug', 'context' ) as $filter ) {
			$value = self::string_value( $args[ $filter ] ?? '' );
			if ( '' !== $value ) {
				$sql     .= ' AND s.%i = %s';
				$values[] = $filter;
				$values[] = $value;
			}
		}
		$agent_slug = self::string_value( $args['agent_slug'] ?? '' );
		if ( '' !== $agent_slug && true === ( $args['exact_agent_slug'] ?? false ) ) {
			$sql     .= ' AND HEX(s.agent_slug) = HEX(%s)';
			$values[] = $agent_slug;
		}
		$since = self::string_value( $args['since'] ?? '' );
		if ( '' !== $since ) {
			$sql     .= ' AND m.created_gmt >= %s';
			$values[] = $since;
		}
		$until = self::string_value( $args['until'] ?? '' );
		if ( '' !== $until ) {
			$sql     .= ' AND m.created_gmt <= %s';
			$values[] = $until;
		}

		$sql     .= ' ORDER BY content_score DESC, m.created_gmt DESC, m.row_id DESC LIMIT %d OFFSET %d';
		$values[] = max( 1, min( 100, self::int_value( $args['limit'] ?? 20 ) ) );
		$values[] = max( 0, self::int_value( $args['offset'] ?? 0 ) );

		$rows        = $this->fetch_rows( $this->db()->prepare( $sql, ...$values ) );
		$channel_ids = array();
		foreach ( $rows as $row ) {
			if ( WP_Agent_Channel_Owner_Access::OWNER_TYPE === $row['owner_type'] ) {
				$channel_ids[] = self::int_value( $row['owner_key'] );
			}
		}
		$channels = $channel_store?->channel_rows_with_parents( $channel_ids ) ?? array();
		$hits     = array();
		foreach ( $rows as $row ) {
			$score_value = (float) self::string_value( $row['content_score'] );
			$title       = self::string_value( $row['title'] );
			$content     = self::string_value( $row['content'] );
			$decoded     = json_decode( $content, true );
			$text        = $score_value > 0 ? ( is_string( $decoded ) ? $decoded : $content ) : $title;
			$hit         = array(
				'session_id'  => self::string_value( $row['session_id'] ),
				'title'       => $title,
				'agent_slug'  => self::string_value( $row['agent_slug'] ),
				'context'     => self::string_value( $row['context'] ),
				'sequence'    => self::int_value( $row['sequence'] ),
				'item_id'     => self::string_value( $row['item_id'] ),
				'role'        => self::string_value( $row['role'] ),
				'created_gmt' => self::string_value( $row['created_gmt'] ),
				'snippet'     => self::search_snippet( $text, $query, $fulltext ),
				'score'       => $score_value,
			);

			$channel = agents_a2a_task_channel( $row, $channels );
			if ( null !== $channel ) {
				$hit['channel'] = $channel;
			}
			$hits[] = $hit;
		}
		return $hits;
	}

	/**
	 * Narrow authorized channel owners before the ranked query so it can still
	 * use the owner_scope index, without joining via an unindexed owner_key.
	 *
	 * @param list<array{type:string,key:string}> $owners Authorized owners.
	 * @return list<array{type:string,key:string}>
	 */
	private function filter_search_owners( array $owners, string $channel_id, mixed $connector, ?WP_Agent_Channel_Store $channel_store ): array {
		if ( '' === $channel_id && null === $connector ) {
			return $owners;
		}

		$channels = array();
		foreach ( $owners as $owner ) {
			if ( WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] && ( '' === $channel_id || $channel_id === $owner['key'] ) ) {
				$id = self::int_value( $owner['key'] );
				if ( $id > 0 && (string) $id === $owner['key'] ) {
					$channels[ $id ] = $owner;
				}
			}
		}
		if ( null !== $connector ) {
			$matches  = $channel_store?->channel_ids_for_connector( array_keys( $channels ), self::string_value( $connector ) ) ?? array();
			$channels = array_intersect_key( $channels, $matches );
		}
		return array_values( $channels );
	}

	private function search_like( string $query ): string {
		// Use an explicit escape character that works on both MySQL and SQLite.
		return '%' . strtr(
			$this->db()->esc_like( $query ),
			array(
				'\\\\' => '!\\',
				'\\%'  => '!%',
				'\\_'  => '!_',
				'!'    => '!!',
			)
		) . '%';
	}

	private static function search_snippet( string $text, string $query, bool $fulltext ): string {
		$pattern = preg_quote( $query, '/' );
		if ( ! preg_match( '/' . $pattern . '/iu', $text, $match, PREG_OFFSET_CAPTURE ) && $fulltext ) {
			// Natural language mode can match words instead of the whole query.
			$words = preg_split( '/[^\p{L}\p{N}_]+/u', $query, -1, PREG_SPLIT_NO_EMPTY );
			$words = false === $words ? array() : $words;
			if ( array() !== $words ) {
				$pattern = implode( '|', array_map( static fn( string $word ): string => preg_quote( $word, '/' ), $words ) );
				preg_match( '/' . $pattern . '/iu', $text, $match, PREG_OFFSET_CAPTURE );
			}
		}
		$position = mb_strlen( substr( $text, 0, $match[0][1] ?? 0 ), 'UTF-8' );
		$start    = max( 0, $position - 60 );
		return ( $start > 0 ? '…' : '' ) . mb_substr( $text, $start, 200, 'UTF-8' ) . ( mb_strlen( $text, 'UTF-8' ) > $start + 200 ? '…' : '' );
	}

	/** @return array<string,mixed>|null */
	public function get_recent_pending_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		$owner  = $this->normalize_owner( $owner );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $seconds ) );

		$columns = false === get_option( self::ROW_MIGRATION_OPTION ) ? self::SESSION_COLUMNS : '*';
		$sql     = 'SELECT ' . $columns . ' FROM %i WHERE owner_scope = %s AND context = %s AND created_gmt >= %s';
		$values  = array( $this->table_name(), self::owner_scope( $workspace, $owner ), $context, $cutoff );
		if ( null !== $token_id ) {
			$sql     .= ' AND token_id = %d';
			$values[] = $token_id;
		}
		$sql .= ' ORDER BY created_gmt DESC, id DESC LIMIT 1';

		$row = $this->fetch_row( $this->db()->prepare( $sql, ...$values ) );
		if ( null === $row ) {
			return null;
		}

		if ( '' !== self::string_value( $row['messages'] ?? '' ) ) {
			$session = $this->session_array( $row );
			return 0 === $session['message_count'] || $this->lock_active( $row ) ? $session : null;
		}

		// A null count represents an unreadable transcript, not an empty one.
		if ( ( null !== $row['message_count'] && 0 === self::int_value( $row['message_count'] ) ) || $this->lock_active( $row ) ) {
			return $this->session_array( $row );
		}

		return null;
	}

	/* ---------------------------- Lock contract --------------------------- */

	public function acquire_session_lock( string $session_id, int $ttl_seconds = 300 ): ?string {
		if ( '' === trim( $session_id ) ) {
			return null;
		}

		$token = self::uuid4();
		$now   = time();

		// One conditional UPDATE: it takes a free or expired lock and touches
		// nothing when an unexpired lock exists. Concurrent callers race here
		// and only one sees one affected row.
		$rows = $this->execute(
			$this->db()->prepare(
				'UPDATE %i SET lock_token = %s, lock_expires_at = %d WHERE session_id = %s AND lock_expires_at <= %d',
				$this->table_name(),
				$token,
				$now + max( 1, $ttl_seconds ),
				$session_id,
				$now
			)
		);

		return 1 === $rows ? $token : null;
	}

	public function release_session_lock( string $session_id, string $lock_token ): bool {
		if ( '' === $lock_token ) {
			return false;
		}
		$rows = $this->execute(
			$this->db()->prepare(
				"UPDATE %i SET lock_token = '', lock_expires_at = 0 WHERE session_id = %s AND lock_token = %s",
				$this->table_name(),
				$session_id,
				$lock_token
			)
		);

		return 1 === $rows;
	}

	/* ------------------------------ Migration ------------------------------ */

	/**
	 * Read the session copied from a given source post, if any.
	 *
	 * @phpstan-impure
	 * @param int $source_post_id Source `agents_api_session` post ID.
	 * @return array<string,mixed>|null
	 */
	public function get_session_by_source_post_id( int $source_post_id ): ?array {
		$row = $this->fetch_row( $this->db()->prepare( 'SELECT * FROM %i WHERE source_post_id = %d', $this->table_name(), $source_post_id ) );
		return null === $row ? null : $this->session_array( $row );
	}

	/**
	 * Insert an existing session verbatim, preserving its id and timestamps.
	 *
	 * Used by the posts-to-table migration. The raw stored transcript is copied
	 * byte-for-byte so an undecodable transcript stays undecodable rather than
	 * being turned into an empty history.
	 *
	 * @param array<string,mixed> $session        Session in the contract shape.
	 * @param string              $raw_messages   Stored transcript bytes.
	 * @param int|null            $token_id       Pending-dedup token id, if any.
	 * @param int                 $source_post_id Source post ID recorded for idempotency.
	 */
	public function import_session( array $session, string $raw_messages, ?int $token_id, int $source_post_id ): bool {
		$session_id = self::string_value( $session['session_id'] ?? '' );
		if ( '' === $session_id ) {
			return false;
		}
		$workspace     = WP_Agent_Workspace_Scope::from_parts( self::string_value( $session['workspace_type'] ?? '' ), self::string_value( $session['workspace_id'] ?? '' ) );
		$owner         = $this->normalize_owner(
			array(
				'type' => $session['owner_type'] ?? '',
				'key'  => $session['owner_key'] ?? '',
			)
		);
		$metadata_json = wp_json_encode( is_array( $session['metadata'] ?? null ) ? $session['metadata'] : array() );
		if ( ! is_string( $metadata_json ) ) {
			return false;
		}

		$provider_response_id = $session['provider_response_id'] ?? null;
		$last_read_at         = $session['last_read_at'] ?? null;
		$expires_at           = $session['expires_at'] ?? null;
		$now                  = self::now();
		$created              = self::string_value( $session['created_at'] ?? '' );
		$updated              = self::string_value( $session['updated_at'] ?? '' );

		$row = array(
			'session_id'           => $session_id,
			'source_post_id'       => $source_post_id > 0 ? $source_post_id : null,
			'owner_scope'          => self::owner_scope( $workspace, $owner ),
			'workspace_type'       => $workspace->workspace_type,
			'workspace_id'         => $workspace->workspace_id,
			'owner_type'           => $owner['type'],
			'owner_key'            => $owner['key'],
			'agent_slug'           => self::string_value( $session['agent_slug'] ?? '' ),
			'context'              => self::string_value( $session['context'] ?? 'chat' ),
			'title'                => self::string_value( $session['title'] ?? '' ),
			'scope'                => self::string_value( $session['scope'] ?? '' ),
			'parent_session_id'    => self::nullable_string( $session['parent_session_id'] ?? null ),
			'metadata'             => $metadata_json,
			'provider'             => self::string_value( $session['provider'] ?? '' ),
			'model'                => self::string_value( $session['model'] ?? '' ),
			'provider_response_id' => is_scalar( $provider_response_id ) ? (string) $provider_response_id : null,
			'token_id'             => $token_id,
			'last_read_at'         => is_scalar( $last_read_at ) ? (string) $last_read_at : null,
			'expires_at'           => is_scalar( $expires_at ) ? (string) $expires_at : null,
			'created_gmt'          => '' !== $created ? $created : $now,
			'updated_gmt'          => '' !== $updated ? $updated : $now,
		);

		return $this->transaction(
			function () use ( $row, $session_id, $raw_messages, $session ): bool {
				if ( ! $this->insert_row( $row ) ) {
					return false;
				}
				$stored = $this->find_row( $session_id );
				return null !== $stored && $this->import_messages( $stored, $raw_messages, self::nullable_string( $session['last_activity_at'] ?? null ) );
			}
		);
	}

	/**
	 * Inspect this site's legacy backlog without installing the schema or writing data.
	 *
	 * @return array{remaining:int,legacy_column:bool}
	 * @throws \RuntimeException If the database cannot report the backlog.
	 */
	public function legacy_transcript_status(): array {
		$status = $this->inspect_legacy_transcripts();
		if ( is_wp_error( $status ) ) {
			throw new \RuntimeException( 'Could not inspect the legacy transcript backlog.' );
		}
		return $status;
	}

	/** @return array{remaining:int,legacy_column:bool}|\WP_Error */
	private function inspect_legacy_transcripts(): array|\WP_Error {
		$exists = $this->table_exists();
		$legacy = $exists && null !== $this->legacy_column();
		if ( $this->query_failed() ) {
			return new \WP_Error( 'agents_session_migration_failed', 'Could not inspect the session schema.' );
		}
		$remaining = 0;
		if ( $legacy ) {
			$row = $this->fetch_row( $this->db()->prepare( 'SELECT COUNT(*) AS remaining FROM %i WHERE LENGTH(messages) > 0', $this->table_name() ) );
			if ( null === $row ) {
				return new \WP_Error( 'agents_session_migration_failed', 'Could not verify the legacy backlog.' );
			}
			$remaining = self::int_value( $row['remaining'] );
		}
		return array(
			'remaining'     => $remaining,
			'legacy_column' => $legacy,
		);
	}

	/**
	 * Run one migration batch under a shared lease. Call from a background runner or CLI.
	 *
	 * @param int $limit Maximum sessions to migrate in this invocation (capped at 100).
	 * @return array{migrated:int,remaining:int,complete:bool}|\WP_Error Progress or the first failure.
	 */
	public function migrate_legacy_transcripts( int $limit ): array|\WP_Error {
		if ( ! $this->maybe_install_schema() ) {
			return new \WP_Error( 'agents_session_schema', 'Could not upgrade the session schema.' );
		}

		$db    = $this->db();
		$lease = ( time() + 900 ) . ':' . self::uuid4();
		// Compare-and-set directly against the options table, not the object cache.
		$sql = 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = CASE WHEN CAST(SUBSTR(option_value, 1, 10) AS UNSIGNED) <= %d THEN %s ELSE option_value END';
		if ( false === $this->execute( $db->prepare( $sql, $db->options, self::ROW_MIGRATION_LEASE, $lease, 'no', time(), $lease ) ) ) {
			return new \WP_Error( 'agents_session_migration_failed', 'Could not acquire the message migration lease.' );
		}
		$held = $this->fetch_row( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $db->options, self::ROW_MIGRATION_LEASE ) );
		if ( $this->query_failed() ) {
			return new \WP_Error( 'agents_session_migration_failed', 'Could not verify the message migration lease.' );
		}
		if ( ( $held['option_value'] ?? null ) !== $lease ) {
			$status = $this->inspect_legacy_transcripts();
			return is_wp_error( $status ) ? $status : array(
				'migrated'  => 0,
				'remaining' => $status['remaining'],
				'complete'  => ! $status['legacy_column'],
			);
		}
		try {
			return $this->drain_legacy_transcripts( max( 0, min( 100, $limit ) ) );
		} finally {
			$this->execute( $db->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $db->options, self::ROW_MIGRATION_LEASE, $lease ) );
		}
	}

	/** @return array{migrated:int,remaining:int,complete:bool}|\WP_Error */
	private function drain_legacy_transcripts( int $limit ): array|\WP_Error {
		$db     = $this->db();
		$legacy = null !== $this->legacy_column();
		if ( $this->query_failed() ) {
			return new \WP_Error( 'agents_session_migration_failed', 'Could not inspect the session schema.' );
		}
		$migrated  = 0;
		$remaining = 0;
		if ( $legacy ) {
			// The nonempty source values are the durable backlog. Every committed
			// conversion removes one, including conversions by normal writes.
			$rows = $this->fetch_rows( $db->prepare( 'SELECT id, session_id FROM %i WHERE LENGTH(messages) > 0 ORDER BY id LIMIT %d', $this->table_name(), $limit ) );
			if ( $this->query_failed() ) {
				return new \WP_Error( 'agents_session_migration_failed', 'Could not enumerate legacy sessions.' );
			}
			$deadline = time() + 20;
			foreach ( $rows as $candidate ) {
				$converted = false;
				$success   = $this->transaction(
					function () use ( $candidate, &$converted ): bool {
						$row = $this->lock_transcript_row( self::string_value( $candidate['session_id'] ) );
						if ( null === $row || $candidate['id'] !== $row['id'] || '' === self::string_value( $row['messages'] ?? '' ) ) {
							return ! $this->query_failed();
						}
						$converted = $this->convert_legacy_row( $row );
						return $converted;
					}
				);
				if ( ! $success ) {
					return new \WP_Error( 'agents_session_migration_failed', sprintf( 'Could not migrate session row %d. The legacy column was retained.', self::int_value( $candidate['id'] ) ) );
				}
				$migrated += $converted ? 1 : 0;
				if ( time() >= $deadline ) {
					break;
				}
			}
			$status = $this->inspect_legacy_transcripts();
			if ( is_wp_error( $status ) ) {
				return $status;
			}
			$remaining = $status['remaining'];
			if ( 0 === $remaining && $status['legacy_column'] && false === $this->execute( $db->prepare( 'ALTER TABLE %i DROP COLUMN messages', $this->table_name() ) ) ) {
				return new \WP_Error( 'agents_session_migration_failed', 'Could not drop the migrated legacy column.' );
			}
		}
		if ( 0 === $remaining ) {
			delete_option( self::ROW_MIGRATION_OPTION );
		}
		return array(
			'migrated'  => $migrated,
			'remaining' => $remaining,
			'complete'  => 0 === $remaining,
		);
	}

	/** @param array<string,mixed> $row Session row locked by the caller's transaction. */
	private function convert_legacy_row( array $row ): bool {
		$raw = self::string_value( $row['messages'] ?? '' );
		return '' === $raw || (
			$this->import_messages( $row, $raw, self::string_value( $row['updated_gmt'] ) )
			&& 1 === $this->execute( $this->db()->prepare( "UPDATE %i SET messages = '' WHERE id = %d", $this->table_name(), self::int_value( $row['id'] ) ) )
		);
	}

	/**
	 * @param string      $session_id Session identifier.
	 * @param list<mixed> $messages Legacy items in transcript order.
	 * @param int         $offset   Position of the first item in the transcript.
	 * @return list<mixed>
	 */
	private function with_legacy_item_ids( string $session_id, array $messages, int $offset = 0 ): array {
		foreach ( $messages as $index => &$message ) {
			if ( is_array( $message ) && ! ( is_string( $message['id'] ?? null ) && '' !== $message['id'] ) ) {
				$message['id'] = hash( 'sha256', $session_id . ':' . ( $offset + $index ) );
			}
		}
		return $messages;
	}

	/** @param array<string,mixed> $row Session row being imported. */
	private function import_messages( array $row, string $raw, ?string $activity ): bool {
		$messages = $this->decode_messages( $raw );
		$id       = self::int_value( $row['id'] );
		$db       = $this->db();
		$created  = self::string_value( $row['created_gmt'] );
		if ( is_wp_error( $messages ) ) {
			// Preserve malformed bytes in a reserved row, never expose them as an item.
			if ( ! $this->replace_messages( $id, array(), $created ) || 1 !== $this->execute( $db->prepare( "INSERT INTO %i (session_id, sequence, item_id, role, type, content, payload, metadata, envelope, created_gmt) VALUES (%d, 0, '', '', '', '', '', '', %s, %s)", $this->messages_table_name(), $id, $raw, $created ) ) ) {
				return false;
			}
			$count = -1;
		} else {
			if ( ! $this->replace_messages( $id, $this->with_legacy_item_ids( self::string_value( $row['session_id'] ), $messages ), $created ) ) {
				return false;
			}
			$count = count( $messages );
		}
		return false !== $this->execute( $db->prepare( "UPDATE %i SET message_count = NULLIF(%d, -1), last_activity_gmt = NULLIF(%s, '') WHERE id = %d", $this->table_name(), $count, 0 === $count ? '' : ( $activity ?? '' ), $id ) );
	}

	/* ----------------------------- Internals ------------------------------ */

	private function db(): \wpdb {
		if ( $this->database instanceof \wpdb ) {
			return $this->database;
		}
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			throw new \RuntimeException( 'The table conversation store requires a WordPress database connection.' );
		}
		return $wpdb;
	}

	/**
	 * Insert one session row.
	 *
	 * Nullable text columns are written through NULLIF so an empty value is
	 * stored as SQL NULL; the nullable integers use a presence flag.
	 *
	 * @param array{session_id:string,source_post_id:int|null,owner_scope:string,workspace_type:string,workspace_id:string,owner_type:string,owner_key:string,agent_slug:string,context:string,title:string,scope:string,parent_session_id:string|null,metadata:string,provider:string,model:string,provider_response_id:string|null,token_id:int|null,last_read_at:string|null,expires_at:string|null,created_gmt:string,updated_gmt:string} $row Row values.
	 */
	private function insert_row( array $row ): bool {
		$sql = 'INSERT INTO %i (session_id, source_post_id, owner_scope, workspace_type, workspace_id, owner_type, owner_key, agent_slug, context, title, scope, parent_session_id, metadata, provider, model, provider_response_id, token_id, last_read_at, expires_at, created_gmt, updated_gmt)'
			. " VALUES (%s, NULLIF(%d, 0), %s, %s, %s, %s, %s, %s, %s, %s, %s, NULLIF(%s, ''), %s, %s, %s, NULLIF(%s, ''), CASE WHEN %d = 1 THEN %d ELSE NULL END, NULLIF(%s, ''), NULLIF(%s, ''), %s, %s)";

		$result = $this->execute(
			$this->db()->prepare(
				$sql,
				$this->table_name(),
				$row['session_id'],
				$row['source_post_id'] ?? 0,
				$row['owner_scope'],
				$row['workspace_type'],
				$row['workspace_id'],
				$row['owner_type'],
				$row['owner_key'],
				$row['agent_slug'],
				$row['context'],
				$row['title'],
				$row['scope'],
				$row['parent_session_id'] ?? '',
				$row['metadata'],
				$row['provider'],
				$row['model'],
				$row['provider_response_id'] ?? '',
				null === $row['token_id'] ? 0 : 1,
				$row['token_id'] ?? 0,
				$row['last_read_at'] ?? '',
				$row['expires_at'] ?? '',
				$row['created_gmt'],
				$row['updated_gmt']
			)
		);
		return 1 === $result;
	}

	/** @param callable():bool $write Atomic group of table writes. */
	private function transaction( callable $write ): bool {
		if ( false === $this->execute( 'START TRANSACTION' ) ) {
			return false;
		}
		$committed = false;
		try {
			$committed = $write() && false !== $this->execute( 'COMMIT' );
			return $committed;
		} finally {
			if ( ! $committed ) {
				$this->execute( 'ROLLBACK' );
			}
		}
	}

	/**
	 * Filter a page while the session row is locked. IDs are opaque strings.
	 *
	 * @param int                      $id       Session row ID.
	 * @param list<array<string,mixed>> $messages Incoming page.
	 * @param list<mixed>              $legacy   Items not yet migrated to message rows.
	 * @return list<array<string,mixed>>|null Filtered page, or null on lookup failure.
	 */
	private function unseen_messages( int $id, array $messages, array $legacy ): ?array {
		$ids = array();
		foreach ( $messages as $message ) {
			$item_id = $message['id'] ?? null;
			if ( is_string( $item_id ) && '' !== $item_id ) {
				$ids[] = $item_id;
			}
		}
		if ( array() === $ids ) {
			return $messages;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only the placeholders are generated.
		$sql = $this->db()->prepare( "SELECT item_id FROM %i WHERE session_id = %d AND item_id IN ({$placeholders})", $this->messages_table_name(), $id, ...$ids );
		if ( null === $sql || '' === $sql ) {
			return null;
		}
		$rows = $this->fetch_rows( $sql );
		if ( $this->query_failed() ) {
			return null;
		}

		$seen = array();
		foreach ( array_merge( array_column( $rows, 'item_id' ), array_column( $legacy, 'id' ) ) as $item_id ) {
			if ( is_string( $item_id ) ) {
				$seen[ $item_id ] = true;
			}
		}

		$page = array();
		foreach ( $messages as $message ) {
			$item_id = $message['id'] ?? null;
			if ( is_string( $item_id ) && '' !== $item_id ) {
				if ( isset( $seen[ $item_id ] ) ) {
					continue;
				}
				$seen[ $item_id ] = true;
			}
			$page[] = $message;
		}
		return $page;
	}

	/** @param list<mixed> $messages Full transcript. */
	private function replace_messages( int $id, array $messages, string $now ): bool {
		if ( false === $this->execute( $this->db()->prepare( 'DELETE FROM %i WHERE session_id = %d', $this->messages_table_name(), $id ) ) ) {
			return false;
		}
		return $this->insert_message_tail( $id, 0, $messages, $now, 20 );
	}

	/**
	 * @param array<mixed> $messages   New items in transcript order.
	 * @param positive-int $batch_size Maximum items per INSERT.
	 */
	private function insert_message_tail( int $id, int $offset, array $messages, string $now, int $batch_size = 100 ): bool {
		foreach ( array_chunk( $messages, $batch_size ) as $batch ) {
			if ( ! $this->insert_messages( $id, $offset, $batch, $now ) ) {
				return false;
			}
			$offset += count( $batch );
		}
		return true;
	}

	/** Check the old boundary for the growing whole-transcript path with one indexed lookup. */
	private function matches_transcript_boundary( int $id, int $count, mixed $incoming ): bool {
		$db  = $this->db();
		$row = $this->fetch_row( $db->prepare( 'SELECT item_id, envelope FROM %i WHERE session_id = %d AND sequence = %d', $this->messages_table_name(), $id, $count ) );
		if ( null === $row ) {
			return false;
		}
		$incoming_id = is_array( $incoming ) ? $incoming['id'] ?? null : null;
		$has_id      = is_string( $incoming_id ) && '' !== $incoming_id;
		if ( $has_id && $incoming_id !== $row['item_id'] ) {
			return false;
		}
		$stored = json_decode( self::string_value( $row['envelope'] ), true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return false;
		}
		if ( ! is_array( $incoming ) || ! is_array( $stored ) ) {
			return $incoming === $stored;
		}
		if ( ! $has_id ) {
			unset( $incoming['id'], $stored['id'] );
		}
		if ( $incoming === $stored ) {
			return true;
		}
		try {
			// The loop normalizes old plain messages before persisting the turn.
			return WP_Agent_Message::normalize( $stored ) === $incoming;
		} catch ( \InvalidArgumentException $error ) {
			return false;
		}
	}

	/** @param array<mixed> $messages Items to insert in transcript order. */
	private function insert_messages( int $id, int $offset, array $messages, string $now ): bool {
		$values = array( $this->messages_table_name() );
		$tuples = array();
		foreach ( $messages as $message ) {
			$item    = is_array( $message ) ? $message : array();
			$item_id = is_string( $item['id'] ?? null ) && '' !== $item['id'] ? $item['id'] : self::uuid4();
			if ( is_array( $message ) ) {
				$message['id'] = $item_id;
			}
			// Keep the original envelope (including unknown fields and field presence)
			// while materializing the canonical parts for row-oriented consumers.
			$envelope = wp_json_encode( $message, JSON_PRESERVE_ZERO_FRACTION );
			$content  = wp_json_encode( $item['content'] ?? null, JSON_PRESERVE_ZERO_FRACTION );
			$payload  = wp_json_encode( $item['payload'] ?? null, JSON_PRESERVE_ZERO_FRACTION );
			$metadata = wp_json_encode( $item['metadata'] ?? null, JSON_PRESERVE_ZERO_FRACTION );
			if ( ! is_string( $envelope ) || ! is_string( $content ) || ! is_string( $payload ) || ! is_string( $metadata ) ) {
				return false;
			}
			$created  = is_string( $item['created_at'] ?? null ) ? strtotime( $item['created_at'], 0 ) : false;
			$tuples[] = '(%d, %d, %s, %s, %s, %s, %s, %s, %s, %s)';
			array_push( $values, $id, ++$offset, $item_id, self::string_value( $item['role'] ?? '' ), self::string_value( $item['type'] ?? '' ), $content, $payload, $metadata, $envelope, false === $created ? $now : gmdate( 'Y-m-d H:i:s', $created ) );
		}
		$sql = 'INSERT INTO %i (session_id, sequence, item_id, role, type, content, payload, metadata, envelope, created_gmt) VALUES ' . implode( ', ', $tuples );
		return count( $messages ) === $this->execute( $this->db()->prepare( $sql, ...$values ) );
	}

	/**
	 * @param array<string,mixed> $row Session summary.
	 * @return array{messages:list<mixed>,next_cursor:int|null}|\WP_Error
	 */
	private function message_page( array $row, int $cursor, int $limit ): array|\WP_Error {
		$error  = new \WP_Error( 'agents_conversation_transcript_undecodable', 'The stored conversation transcript could not be decoded.' );
		$legacy = self::string_value( $row['messages'] ?? '' );
		if ( '' !== $legacy ) {
			$messages = $this->decode_messages( $legacy );
			if ( is_wp_error( $messages ) ) {
				return $messages;
			}
			return array(
				'messages'    => $this->with_legacy_item_ids( self::string_value( $row['session_id'] ), array_slice( $messages, $cursor, $limit ), $cursor ),
				'next_cursor' => $limit < count( $messages ) - $cursor ? $cursor + $limit : null,
			);
		}
		if ( null === $row['message_count'] ) {
			return $error;
		}
		$db       = $this->db();
		$count    = self::int_value( $row['message_count'] );
		$messages = array();
		$next     = null;
		if ( $cursor < $count ) {
			$rows = $this->fetch_rows( $db->prepare( 'SELECT sequence, envelope FROM %i WHERE session_id = %d AND sequence > %d AND sequence <= %d ORDER BY sequence LIMIT %d', $this->messages_table_name(), self::int_value( $row['id'] ), $cursor, $count, $limit ) );
			if ( count( $rows ) !== min( $limit, $count - $cursor ) ) {
				return $error;
			}
			foreach ( $rows as $message ) {
				$messages[] = json_decode( self::string_value( $message['envelope'] ), true );
				if ( JSON_ERROR_NONE !== json_last_error() ) {
					return $error;
				}
			}
			$next = $cursor + count( $messages );
		}
		return array(
			'messages'    => $messages,
			'next_cursor' => null !== $next && $next < $count ? $next : null,
		);
	}

	/**
	 * Run a prepared write.
	 *
	 * @param string|null $sql Prepared statement, or null when preparation failed.
	 * @return int|bool Rows affected, or false on failure.
	 */
	private function execute( ?string $sql ): int|bool {
		if ( null === $sql || '' === $sql ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Callers pass $wpdb->prepare() output.
		return $this->db()->query( $sql );
	}

	/**
	 * Whether the last query on this connection reported an error.
	 *
	 * @phpstan-impure
	 */
	private function query_failed(): bool {
		return '' !== $this->db()->last_error;
	}

	/**
	 * Fetch one row of a prepared SELECT.
	 *
	 * @param string|null $sql Prepared statement.
	 * @return array<string,mixed>|null
	 */
	private function fetch_row( ?string $sql ): ?array {
		$rows = $this->fetch_rows( $sql );
		return $rows[0] ?? null;
	}

	/**
	 * Fetch the rows of a prepared SELECT.
	 *
	 * @param string|null $sql Prepared statement.
	 * @return array<int,array<string,mixed>>
	 */
	private function fetch_rows( ?string $sql ): array {
		if ( null === $sql || '' === $sql ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Callers pass $wpdb->prepare() output.
		$results = $this->db()->get_results( $sql, ARRAY_A );

		$rows = array();
		foreach ( is_array( $results ) ? $results : array() as $result ) {
			$row = array();
			foreach ( $result as $column => $value ) {
				$row[ (string) $column ] = $value;
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/** @return array<string,mixed>|null */
	private function find_row( string $session_id, bool $load_transcript = false ): ?array {
		if ( '' === trim( $session_id ) ) {
			return null;
		}
		$legacy = $load_transcript && false !== get_option( self::ROW_MIGRATION_OPTION );
		$sql    = 'SELECT ' . ( $legacy ? '*' : self::SESSION_COLUMNS ) . ' FROM %i WHERE session_id = %s';
		return $this->fetch_row( $this->db()->prepare( $sql, $this->table_name(), $session_id ) );
	}

	/** @return array<string,mixed>|null Session row locked until the current transaction ends. */
	private function lock_transcript_row( string $session_id ): ?array {
		// A no-op UPDATE takes the lock on both MySQL and SQLite without changing
		// the summary. SELECT * also works if the worker dropped the legacy column.
		if ( false === $this->execute( $this->db()->prepare( 'UPDATE %i SET message_count = message_count WHERE session_id = %s', $this->table_name(), $session_id ) ) ) {
			return null;
		}
		return $this->fetch_row( $this->db()->prepare( 'SELECT * FROM %i WHERE session_id = %s', $this->table_name(), $session_id ) );
	}

	/**
	 * Export a session row in the contract shape shared with the CPT store.
	 *
	 * @param array<string,mixed> $row Raw table row.
	 * @return array<string,mixed>
	 */
	private function session_array( array $row, bool $include_messages = true ): array {
		$metadata_raw = self::string_value( $row['metadata'] ?? '' );
		$metadata     = '' !== $metadata_raw ? json_decode( $metadata_raw, true ) : array();
		if ( ! is_array( $metadata ) ) {
			$metadata = array();
		}

		$owner_type = self::string_value( $row['owner_type'] ?? '' );
		if ( '' === $owner_type ) {
			$owner_type = self::OWNER_TYPE_USER;
		}
		$owner_key = self::string_value( $row['owner_key'] ?? '' );

		$context = self::string_value( $row['context'] ?? '' );
		if ( '' === $context ) {
			$context = 'chat';
		}

		$session = array(
			'session_id'           => self::string_value( $row['session_id'] ?? '' ),
			'workspace_type'       => self::string_value( $row['workspace_type'] ?? '' ),
			'workspace_id'         => self::string_value( $row['workspace_id'] ?? '' ),
			'owner_type'           => $owner_type,
			'owner_key'            => $owner_key,
			'user_id'              => self::OWNER_TYPE_USER === $owner_type ? (int) $owner_key : 0,
			'agent_slug'           => self::string_value( $row['agent_slug'] ?? '' ),
			'title'                => self::string_value( $row['title'] ?? '' ),
			'scope'                => self::string_value( $row['scope'] ?? '' ),
			'parent_session_id'    => self::nullable_string( $row['parent_session_id'] ?? null ),
			'message_count'        => null === $row['message_count'] ? null : self::int_value( $row['message_count'] ),
			'last_activity_at'     => self::nullable_string( $row['last_activity_gmt'] ?? null ),
			'metadata'             => $metadata,
			'provider'             => self::string_value( $row['provider'] ?? '' ),
			'model'                => self::string_value( $row['model'] ?? '' ),
			'provider_response_id' => self::nullable_string( $row['provider_response_id'] ?? null ),
			'context'              => $context,
			'mode'                 => $context,
			'created_at'           => self::string_value( $row['created_gmt'] ?? '' ),
			'updated_at'           => self::string_value( $row['updated_gmt'] ?? '' ),
			'last_read_at'         => self::nullable_string( $row['last_read_at'] ?? null ),
			'expires_at'           => self::nullable_string( $row['expires_at'] ?? null ),
		);

		if ( ! $include_messages ) {
			return $session;
		}

		$legacy = self::string_value( $row['messages'] ?? '' );
		if ( '' !== $legacy ) {
			$messages                    = $this->decode_messages( $legacy );
			$session['message_count']    = is_wp_error( $messages ) ? null : count( $messages );
			$session['last_activity_at'] = 0 === $session['message_count'] ? null : $session['updated_at'];
			$session['messages']         = is_wp_error( $messages ) ? null : $this->with_legacy_item_ids( self::string_value( $row['session_id'] ), $messages );
			if ( is_wp_error( $messages ) ) {
				$session['messages_error'] = $messages->get_error_code();
			}
			return $session;
		}

		$messages = array();
		$cursor   = 0;
		do {
			$page = $this->message_page( $row, $cursor, 100 );
			if ( is_wp_error( $page ) ) {
				$session['messages']       = null;
				$session['messages_error'] = $page->get_error_code();
				return $session;
			}
			foreach ( $page['messages'] as $message ) {
				$messages[] = $message;
			}
			$cursor = $page['next_cursor'];
		} while ( null !== $cursor );
		$session['messages'] = $messages;
		return $session;
	}

	/**
	 * Decode a stored transcript.
	 *
	 * @return list<mixed>|\WP_Error Messages, or an error when the stored
	 *                                    content is not a JSON array.
	 */
	private function decode_messages( string $raw ): array|\WP_Error {
		if ( '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return new \WP_Error( 'agents_conversation_transcript_undecodable', 'The stored conversation transcript could not be decoded.' );
		}

		return array_values( $decoded );
	}

	/** @param array<string,mixed> $row Raw table row. */
	private function lock_active( array $row ): bool {
		return '' !== self::string_value( $row['lock_token'] ?? '' ) && self::int_value( $row['lock_expires_at'] ?? 0 ) > time();
	}

	/**
	 * Coerce a caller-supplied owner into the canonical shape.
	 *
	 * @param array<string,mixed> $owner Raw owner.
	 * @return array{type:string,key:string}
	 */
	private function normalize_owner( array $owner ): array {
		$type = isset( $owner['type'] ) ? self::string_value( $owner['type'] ) : '';
		$type = '' !== $type ? $type : self::OWNER_TYPE_USER;
		$key  = isset( $owner['key'] ) ? self::string_value( $owner['key'] ) : '0';
		return array(
			'type' => $type,
			'key'  => $key,
		);
	}

	/**
	 * Fixed-length lookup key for one workspace + owner tuple.
	 *
	 * @param WP_Agent_Workspace_Scope      $workspace Workspace scope.
	 * @param array{type:string,key:string} $owner     Normalized owner.
	 */
	private static function owner_scope( WP_Agent_Workspace_Scope $workspace, array $owner ): string {
		return hash( 'sha256', (string) wp_json_encode( array( $workspace->workspace_type, $workspace->workspace_id, $owner['type'], $owner['key'] ) ) );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function nullable_string( mixed $value ): ?string {
		if ( null === $value || '' === $value || ! is_scalar( $value ) ) {
			return null;
		}
		return (string) $value;
	}

	private static function int_value( mixed $value ): int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_float( $value ) || is_string( $value ) || is_bool( $value ) ) {
			return (int) $value;
		}

		return 0;
	}

	private static function string_value( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function uuid4(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}
		$data    = random_bytes( 16 );
		$data[6] = chr( ( ord( $data[6] ) & 0x0f ) | 0x40 );
		$data[8] = chr( ( ord( $data[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
	}
}
