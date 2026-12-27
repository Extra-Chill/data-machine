<?php
/**
 * Keyword DM send store tests.
 *
 * @package DataMachineSocials\Tests\Unit\KeywordDm
 */

namespace DataMachineSocials\Tests\Unit\KeywordDm;

use DataMachineSocials\KeywordDm\KeywordDmStore;
use WP_UnitTestCase;
use wpdb;

class KeywordDmStoreTest extends WP_UnitTestCase {

	public function test_comment_reservation_has_only_one_owner(): void {
		$this->assertTrue( KeywordDmStore::claimComment( 'instagram', 'c1' ) );
		$this->assertFalse( KeywordDmStore::claimComment( 'instagram', 'c1' ) );
		KeywordDmStore::releaseComment( 'instagram', 'c1' );
		$this->assertTrue( KeywordDmStore::claimComment( 'instagram', 'c1' ) );
		KeywordDmStore::markCommentSent( 'instagram', 'c1', 'm1' );
		$this->assertFalse( KeywordDmStore::claimComment( 'instagram', 'c1' ) );
	}

	public function test_upgrades_v2_table_and_preserves_flat_rows(): void {
		global $wpdb;
		$prefix = $wpdb->prefix;
		// Use a disposable table, since MariaDB DDL is not rolled back by PHPUnit.
		$wpdb->prefix .= 'legacy_';
		$table         = KeywordDmStore::tableName();
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Disposable test table.
			$wpdb->query( "CREATE TABLE {$table} (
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
				PRIMARY KEY (id),
				UNIQUE KEY media_commenter (platform,media_id,commenter_key)
			) {$wpdb->get_charset_collate()}" );
			$this->assertSame( 1, $wpdb->insert( $table, array(
				'platform'      => 'instagram',
				'media_id'      => 'media',
				'commenter_key' => 'fan',
				'comment_id'    => 'old',
				'status'        => 'sent',
				'created_at'    => 1,
				'updated_at'    => 1,
			) ) );
			update_option( 'datamachine_socials_keyword_dm_db_version', '2' );
			KeywordDmStore::install();

			$this->assertSame( '3', get_option( 'datamachine_socials_keyword_dm_db_version' ) );
			$this->assertEmpty( $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'media_commenter' ) ) );
			$this->assertSame( '', KeywordDmStore::find( 'instagram', 'media', 'fan' )['rule_key'] );
			$this->assertFalse( KeywordDmStore::claimComment( 'instagram', 'old' ) );
			$this->assertFalse( KeywordDmStore::claim( 'instagram', 'media', 'fan', 'new', 0 ) );
			$this->assertTrue( KeywordDmStore::claim( 'instagram', 'media', 'fan', 'new', 0, 'rule-one' ) );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			$wpdb->prefix = $prefix;
		}
	}

	public function test_mark_sent_stores_full_instagram_message_id(): void {
		$message_id = 'aWdfZAG1faXRlbToxOklHTWVzc2FnZAUlEOjE3ODQxNDAwNzkzNzEwMTEzOjM0MDI4MjM2Njg0MTcxMDMwMTI0NDI1ODcwNDI2Mzg4MjIxNjczMTozMzE0NzUyMTc2OTc1MzU1NzczODE0NjcxNzg1MzgxMDY4OAZDZD';

		$this->assertTrue( KeywordDmStore::claim( 'instagram', 'media_1', 'id:fan_1', 'comment_1', 0 ) );
		$this->assertTrue( KeywordDmStore::markSent( 'instagram', 'media_1', 'id:fan_1', $message_id ) );

		$row = KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1' );
		$this->assertNotNull( $row );
		$this->assertSame( KeywordDmStore::STATUS_SENT, $row['status'] );
		$this->assertSame( $message_id, $row['message_id'] );
	}

	public function test_mark_sent_logs_database_error_and_zero_rows_updated(): void {
		global $wpdb;

		$original_wpdb     = $wpdb;
		$test_wpdb         = $this->createMock( wpdb::class );
		$test_wpdb->prefix = $original_wpdb->prefix;
		$test_wpdb->expects( $this->exactly( 2 ) )->method( 'update' )->willReturn( false, 0 );

		$logs    = array();
		$capture = static function ( $level, $message, $context ) use ( &$logs ): void {
			$logs[] = array( $level, $context );
		};
		add_action( 'datamachine_log', $capture, 10, 3 );

		try {
			$wpdb             = $test_wpdb;
			$wpdb->last_error = 'Database update failed';
			$this->assertFalse( KeywordDmStore::markSent( 'instagram', 'media_1', 'id:fan_1', 'mid_1' ) );

			$wpdb->last_error = '';
			$this->assertFalse( KeywordDmStore::markSent( 'instagram', 'media_2', 'id:fan_2', 'mid_2' ) );
		} finally {
			$wpdb = $original_wpdb;
			remove_action( 'datamachine_log', $capture, 10 );
		}

		$this->assertSame(
			array(
				array(
					'error',
					array(
						'platform'      => 'instagram',
						'media_id'      => 'media_1',
						'commenter_key' => 'id:fan_1',
						'last_error'    => 'Database update failed',
					),
				),
				array(
					'error',
					array(
						'platform'      => 'instagram',
						'media_id'      => 'media_2',
						'commenter_key' => 'id:fan_2',
						'last_error'    => '',
					),
				),
			),
			$logs
		);
	}
}
