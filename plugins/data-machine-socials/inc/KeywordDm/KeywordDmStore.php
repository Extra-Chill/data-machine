<?php
/**
 * Dedupe + send log for comment-keyword DMs.
 *
 * One row per (platform, media, commenter, rule), plus a reserved row per
 * answered comment. The unique key also serializes webhook and poll attempts
 * for the same comment, even if their commenter identity or rules differ.
 *
 * Lifecycle: claim() inserts a `pending` row (INSERT IGNORE); on a successful
 * send the row becomes `sent`; on a failed send the claim is released so a
 * later delivery may retry.
 *
 * @package    DataMachineSocials
 * @subpackage KeywordDm
 */

namespace DataMachineSocials\KeywordDm;

defined( 'ABSPATH' ) || exit;

final class KeywordDmStore {

	private const DB_VERSION        = '3';
	private const DB_VERSION_OPTION = 'datamachine_socials_keyword_dm_db_version';

	// Empty media ID is never used for real media; comment ID occupies commenter_key.
	private const COMMENT_CLAIM = '!';

	public const STATUS_PENDING = 'pending';
	public const STATUS_SENT    = 'sent';

	/** Register lazy table install. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'install' ) );
	}

	/** Fully-qualified table name for the current site. */
	public static function tableName(): string {
		global $wpdb;

		return $wpdb->prefix . 'datamachine_keyword_dm_sends';
	}

	/** Create or update the dedupe table. */
	public static function install(): void {
		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::tableName();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				platform varchar(32) NOT NULL,
				media_id varchar(64) NOT NULL,
				commenter_key varchar(128) NOT NULL,
				rule_key varchar(64) NOT NULL DEFAULT '',
				comment_id varchar(64) NOT NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(16) NOT NULL,
				message_id varchar(255) NOT NULL DEFAULT '',
				created_at bigint(20) unsigned NOT NULL,
				updated_at bigint(20) unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY media_commenter_rule (platform,media_id,commenter_key,rule_key),
				KEY comment_id (comment_id),
				KEY post_id (post_id)
			) {$charset};"
		);
		// dbDelta adds indexes, but never drops the obsolete uniqueness constraint.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Plugin-owned schema migration.
		$index   = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'media_commenter_rule' ), ARRAY_A );
		$columns = array_column( $index, 'Column_name', 'Seq_in_index' );
		ksort( $columns );
		if ( array( 'platform', 'media_id', 'commenter_key', 'rule_key' ) !== array_values( $columns ) || array_filter( $index, static fn( $row ) => (int) $row['Non_unique'] || null !== $row['Sub_part'] ) ) {
			return;
		}
		$old_index = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'media_commenter' ), ARRAY_A );
		if ( $wpdb->last_error || ( $old_index && false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX media_commenter', $table ) ) ) ) {
			return;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/** Check for a current reservation or a pre-upgrade send, including pending sends. */
	public static function hasComment( string $platform, string $comment_id, bool $include_reservation = true ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned table; do not cache claims.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE platform = %s AND comment_id = %s AND ( %d = 1 OR media_id <> %s ) LIMIT 1', self::tableName(), $platform, $comment_id, (int) $include_reservation, '' ) );

		return null !== $found || '' !== $wpdb->last_error;
	}

	/** Take the per-comment reservation before acquiring any per-rule claims. */
	public static function claimComment( string $platform, string $comment_id ): bool {
		if ( ! self::claim( $platform, '', $comment_id, $comment_id, 0, self::COMMENT_CLAIM ) ) {
			return false;
		}
		if ( self::hasComment( $platform, $comment_id, false ) ) {
			self::releaseComment( $platform, $comment_id );
			return false;
		}

		return true;
	}

	/** Keep the comment reservation permanently once the reply has been sent. */
	public static function markCommentSent( string $platform, string $comment_id, string $message_id ): void {
		self::markSent( $platform, '', $comment_id, $message_id, self::COMMENT_CLAIM );
	}

	/** Release the reservation last, after any per-rule claims have been released. */
	public static function releaseComment( string $platform, string $comment_id ): void {
		self::release( $platform, '', $comment_id, self::COMMENT_CLAIM );
	}

	/**
	 * Atomically claim the right to send one rule to a commenter.
	 *
	 * @return bool True when this caller owns the claim; false when a DM was already sent or is in flight.
	 */
	public static function claim( string $platform, string $media_id, string $commenter_key, string $comment_id, int $post_id, string $rule_key = '' ): bool {
		global $wpdb;
		self::install();
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			return false;
		}

		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic dedupe claim on a plugin-owned table.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::tableName() . ' (platform, media_id, commenter_key, rule_key, comment_id, post_id, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s, %d, %s, %d, %d)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is plugin-owned.
				$platform,
				$media_id,
				$commenter_key,
				$rule_key,
				$comment_id,
				$post_id,
				self::STATUS_PENDING,
				$now,
				$now
			)
		);

		return 1 === (int) $inserted;
	}

	/** Mark a claimed row as sent and return whether the row was updated. */
	public static function markSent( string $platform, string $media_id, string $commenter_key, string $message_id = '', string $rule_key = '' ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned table.
		$updated = $wpdb->update(
			self::tableName(),
			array(
				'status'     => self::STATUS_SENT,
				'message_id' => $message_id,
				'updated_at' => time(),
			),
			array(
				'platform'      => $platform,
				'media_id'      => $media_id,
				'commenter_key' => $commenter_key,
				'rule_key'      => $rule_key,
			)
		);

		if ( false === $updated || 0 === $updated ) {
			do_action(
				'datamachine_log',
				'error',
				false === $updated ? 'Keyword DM: Failed to mark send as sent' : 'Keyword DM: No rows updated when marking send as sent',
				array(
					'platform'      => $platform,
					'media_id'      => $media_id,
					'commenter_key' => $commenter_key,
					'last_error'    => $wpdb->last_error,
				)
			);

			return false;
		}

		return true;
	}

	/** Release a claim after a failed send so a later delivery may retry. */
	public static function release( string $platform, string $media_id, string $commenter_key, string $rule_key = '' ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned table.
		$wpdb->delete(
			self::tableName(),
			array(
				'platform'      => $platform,
				'media_id'      => $media_id,
				'commenter_key' => $commenter_key,
				'rule_key'      => $rule_key,
				'status'        => self::STATUS_PENDING,
			)
		);
	}

	/**
	 * Fetch the dedupe row for one commenter + media, if any.
	 *
	 * @return array|null
	 */
	public static function find( string $platform, string $media_id, string $commenter_key, string $rule_key = '' ): ?array {
		global $wpdb;
		self::install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::tableName() . ' WHERE platform = %s AND media_id = %s AND commenter_key = %s AND rule_key = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is plugin-owned.
				$platform,
				$media_id,
				$commenter_key,
				$rule_key
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}
}
