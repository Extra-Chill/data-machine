<?php
/**
 * Dedupe + send log for comment-keyword DMs.
 *
 * One row per (platform, media, commenter). The unique key makes the claim
 * atomic, so a webhook delivery, a Meta retry and the polling fallback racing
 * on the same commenter can only ever produce one DM.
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

	private const DB_VERSION        = '2';
	private const DB_VERSION_OPTION = 'datamachine_socials_keyword_dm_db_version';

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
				comment_id varchar(64) NOT NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(16) NOT NULL,
				message_id varchar(255) NOT NULL DEFAULT '',
				created_at bigint(20) unsigned NOT NULL,
				updated_at bigint(20) unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY media_commenter (platform,media_id,commenter_key),
				KEY comment_id (comment_id),
				KEY post_id (post_id)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Atomically claim the right to DM one commenter about one media item.
	 *
	 * @return bool True when this caller owns the claim; false when a DM was already sent or is in flight.
	 */
	public static function claim( string $platform, string $media_id, string $commenter_key, string $comment_id, int $post_id ): bool {
		global $wpdb;
		self::install();

		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic dedupe claim on a plugin-owned table.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::tableName() . ' (platform, media_id, commenter_key, comment_id, post_id, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %d, %s, %d, %d)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is plugin-owned.
				$platform,
				$media_id,
				$commenter_key,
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
	public static function markSent( string $platform, string $media_id, string $commenter_key, string $message_id = '' ): bool {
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
	public static function release( string $platform, string $media_id, string $commenter_key ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned table.
		$wpdb->delete(
			self::tableName(),
			array(
				'platform'      => $platform,
				'media_id'      => $media_id,
				'commenter_key' => $commenter_key,
			)
		);
	}

	/**
	 * Fetch the dedupe row for one commenter + media, if any.
	 *
	 * @return array|null
	 */
	public static function find( string $platform, string $media_id, string $commenter_key ): ?array {
		global $wpdb;
		self::install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::tableName() . ' WHERE platform = %s AND media_id = %s AND commenter_key = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is plugin-owned.
				$platform,
				$media_id,
				$commenter_key
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}
}
