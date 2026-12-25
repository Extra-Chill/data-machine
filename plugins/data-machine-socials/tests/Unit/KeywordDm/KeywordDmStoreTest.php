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
