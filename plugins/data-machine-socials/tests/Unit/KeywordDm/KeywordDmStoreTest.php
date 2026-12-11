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

	public function test_mark_sent_stores_full_instagram_message_id(): void {
		$message_id = 'aWdfZAG1faXRlbToxOklHTWVzc2FnZAUlEOjE3ODQxNDAwNzkzNzEwMTEzOjM0MDI4MjM2Njg0MTcxMDMwMTI0NDI1ODcwNDI2Mzg4MjIxNjczMTozMzE0NzUyMTc2OTc1MzU1NzczODE0NjcxNzg1MzgxMDY4OAZDZD';

		$this->assertTrue( KeywordDmStore::claim( 'instagram', 'media_1', 'id:fan_1', 'comment_1', 0 ) );
		$this->assertTrue( KeywordDmStore::markSent( 'instagram', 'media_1', 'id:fan_1', $message_id ) );

		$row = KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1' );
		$this->assertNotNull( $row );
		$this->assertSame( KeywordDmStore::STATUS_SENT, $row['status'] );
		$this->assertSame( $message_id, $row['message_id'] );
	}

	public function test_upgrade_preserves_site_claims_and_scopes_new_claims_by_account(): void {
		global $wpdb;
		$prefix  = $wpdb->prefix;
		$version = 'datamachine_socials_keyword_dm_db_version';
		$saved   = get_option( $version );
		$wpdb->prefix .= 'legacy_';
		$table = KeywordDmStore::tableName();
		try {
			$wpdb->query( $wpdb->prepare(
				"CREATE TABLE %i (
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
				)",
				$table
			) );
			$this->assertSame( 1, $wpdb->insert( $table, array(
				'platform'      => 'instagram',
				'media_id'      => '18156940360540724',
				'commenter_key' => 'id:fan',
				'comment_id'    => 'legacy_comment',
				'status'        => 'sent',
				'created_at'    => time(),
				'updated_at'    => time(),
			) ) );
			update_option( $version, '2' );
			$this->assertTrue( KeywordDmStore::install() );
			$this->assertSame( 'legacy_comment', KeywordDmStore::find( 'instagram', '18156940360540724', 'id:fan' )['comment_id'] );
			$this->assertFalse( KeywordDmStore::claim( 'instagram', '18156940360540724', 'id:fan', 'another_comment', 0 ) );
			foreach ( array( 'site:0:stage', 'site:0:venue' ) as $ref ) {
				$this->assertTrue( KeywordDmStore::claim( 'instagram', '18156940360540724', 'id:fan', 'new_comment', 0, $ref ) );
				$this->assertFalse( KeywordDmStore::claim( 'instagram', '18156940360540724', 'id:fan', 'repeat_comment', 0, $ref ) );
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			$wpdb->prefix = $prefix;
			update_option( $version, $saved );
		}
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
		$quiet_logger = static fn() => 'critical';
		add_filter( 'pre_option_datamachine_log_level', $quiet_logger );

		try {
			$wpdb             = $test_wpdb;
			$wpdb->last_error = 'Database update failed';
			$this->assertFalse( KeywordDmStore::markSent( 'instagram', 'media_1', 'id:fan_1', 'mid_1' ) );

			$wpdb->last_error = '';
			$this->assertFalse( KeywordDmStore::markSent( 'instagram', 'media_2', 'id:fan_2', 'mid_2' ) );
		} finally {
			$wpdb = $original_wpdb;
			remove_action( 'datamachine_log', $capture, 10 );
			remove_filter( 'pre_option_datamachine_log_level', $quiet_logger );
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
